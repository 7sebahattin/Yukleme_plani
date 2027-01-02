<?php
// =========================================================
// config/sebo_firebird.php — SEBO Firebird SALT-OKUNUR adaptörü (Faz 0)
//
// YÖN: SEBO → Yukleme_plani (okuma / içe alma). Bu dosyada Firebird'e YAZAN hiçbir yol YOKTUR.
//      Ters yön (Yukleme_plani → SEBO, yetkili "SEBO'ya gönder") ayrı dosyadadır: config/sebo_senkron.php
//      (Faz 0'da yalnız arayüz + KAPALI gerçekleme).
//
// - config/db.php'ye DOKUNMAZ; MySQL bağlantısını kullanmaz, MySQL'e yazmaz.
// - Hiçbir sayfa bu dosyayı require ETMEZ (Faz 0); yalnız scripts/sebo_* CLI komutları kullanır.
// - Bağlantı bilgisi YALNIZ ortam değişkeninden ya da repo DIŞINDAKİ yerel yapılandırma dosyasından okunur
//   (SEBO_CONFIG). Repo içinde duran yapılandırma / FDB yolu REDDEDİLİR (yanlışlıkla commit'e girmesin).
// - Salt-okunurluk katmanları: (1) alan arayüzü yalnız okuma metodu taşır, (2) her SQL SeboSqlBekcisi'nden geçer
//   (yalnız SELECT/WITH, beyaz listeli tablo, yazma/üreteç/prosedür sözcükleri yasak), (3) PHP ≥ 8.4'te sürücü
//   düzeyinde READ ONLY transaction, (4) önerilen: yalnız SELECT yetkili Firebird kullanıcısı ya da
//   `gfix -mode read_only` ile salt-okunur yapılmış KOPYA (bkz. docs/SEBO_FAZ0_TEKNIK.md).
// Test: php scripts/sebo_adaptor_smoke.php · php scripts/sebo_firebird_sentetik_smoke.php
// Komut: php scripts/sebo_palet_oku.php --belge=11726 --dogrula
// =========================================================
declare(strict_types=1);

/** Adaptörün okumasına izin verilen SEBO işletme tabloları (Faz 0 okuma sözleşmesi). */
const SEBO_OKUNABILIR_TABLOLAR = [
    'CARIKART', 'STOKKART', 'AMBALAJTANIM', 'PALETTANIM', 'SUBELER', 'DEPOLAR',
    'IHRACATPALET', 'IHRACATPALETDETAY',
    'IHRACATYUKLEME', 'IHRACATYUKLEMEDETAY',
    'IHRACATFATURASI', 'IHRACATFATURADETAY', 'IHRACATFATURAMALIYET', 'DOVIZTANIM',   // ihracat faturası aynası
    'ALISFATURASI', 'ALISFATURADETAY', 'BIRIMLER',   // alış faturası aynası (birim kodu BIRIMLER'den alt sorguyla)
    'STOKGIRISFISI', 'STOKGIRISFISIDETAY',            // stok giriş fişi aynası (alış faturasıyla aynı kolonlar)
    'KASAHAREKET', 'KASATANIM', 'KASAHAREKETTIP',    // kasa fişi aynası (kasa + hareket tipi adı alt sorguyla)
    'CARIHAREKET',                                   // cari hareketleri aynası (tüm belgelerin cari kaydı; ekstre/bakiye)
    'SATISFATURASI', 'SATISFATURADETAY',             // satış faturası aynası (alış faturasıyla aynı kolonlar; v658)
    'CEKDEKONT', 'CEKDEKONTDETAY', 'CARIDEKONT', 'CARIDEKONTDETAY', 'DOVIZLIFISHAREKET', 'STOKDONUSUM', 'STOKDONUSUMDETAY', 'TRANSFERFISI', 'TRANSFERFISIDETAY',   // ek aynalar (v658)
    'GUNCE',   // Faz 1: SEBO değişiklik günlüğü (kullanıcı adları; Faz 2'de artımlı senkron)
    'AMBALAJSTOK', 'PALETSTOK', 'ORTAKMALIYETTANIM',   // maliyet tanımları aynası (reçeteler + ortak maliyet; docs/SEBO_MALIYET_COZUMLEME.md)
];

/**
 * Çağrılabilen SEBO seçilebilir yordamları (YALNIZ bunlar; başka her `FROM X(` bekçide reddedilir). Her çağrıdan önce
 * okuyucu yordamın ve çağırdığı alt yordamların kaynağında yazma olmadığını doğrular (SeboPdoOkuyucu::maliyetYordamiDenetle).
 * MALIYETFIYATIGETIR(SREF, KDVDAHIL, SONTARIH, MTIPI) → MALIYETFIYATI: SEBO'nun ihracat faturası maliyetinde "hesaplanan fiyat".
 */
const SEBO_OKUNABILIR_YORDAMLAR = ['MALIYETFIYATIGETIR'];

/** Yordam kaynağında görülürse yordam GÜVENSİZ sayılır (yazma, üreteç, olay, dinamik SQL, bağımsız işlem, DDL). */
const SEBO_YORDAM_YAZMA_DESENI = '/\b(INSERT|UPDATE|DELETE|MERGE|EXECUTE\s+STATEMENT|EXECUTE\s+PROCEDURE|IN\s+AUTONOMOUS|GEN_ID|NEXT\s+VALUE|'
    . 'POST_EVENT|RDB\$SET_CONTEXT|ALTER|CREATE|DROP|RECREATE|GRANT|REVOKE)\b/i';

/**
 * IHRACATPALETDETAY → IHRACATPALET bağ kolonu: SEBO şemasında FOREIGN KEY olarak TANIMLI DEĞİL; SEBO'nun kendi
 * tetikleyicisinden doğrulandı (2026-12-12, ASYAFRESH.FDB kopyası): IHRACATPALET_AD0 ve IHRACATPALET_AU0 (İptal) →
 * `delete from ihracatpaletdetay where belge_ref=old.ref`. 11726 → REF 12073 → detay 12110 bu kolonla eşleşti.
 */
const SEBO_PALET_DETAY_BAG_DOGRULANMIS = 'BELGE_REF';

/** Şema keşfi için okunabilen Firebird sistem tabloları (yalnız meta veri). */
const SEBO_SISTEM_TABLOLARI = [
    'RDB$DATABASE', 'RDB$RELATIONS', 'RDB$RELATION_FIELDS', 'RDB$FIELDS', 'RDB$CHARACTER_SETS',
    'RDB$RELATION_CONSTRAINTS', 'RDB$REF_CONSTRAINTS', 'RDB$INDEX_SEGMENTS', 'RDB$TRIGGERS',
    'RDB$PROCEDURES', 'RDB$DEPENDENCIES',   // yordam güvenlik denetimi (kaynak + bağımlılık)
];

// ---------------------------------------------------------------------------
// Hata modeli
// ---------------------------------------------------------------------------

/**
 * Adaptörün tek hata türü. Mesaj GÜVENLİDİR (parola / kullanıcı adı / tam dosya yolu içermez);
 * ham sürücü istisnası zincire EKLENMEZ (yığın izinde DSN/parola sızmasın).
 */
final class SeboHata extends RuntimeException
{
    public const AYAR     = 'ayar';      // yapılandırma eksik/hatalı (ortam)
    public const SURUCU   = 'surucu';    // pdo_firebird / fbclient yok
    public const BAGLANTI = 'baglanti';  // ağ, sunucu kapalı, dosya açılamadı
    public const KIMLIK   = 'kimlik';    // kullanıcı/parola tanımsız
    public const YETKI    = 'yetki';     // nesneye SELECT izni yok
    public const KILIT    = 'kilit';     // kilit çatışması / deadlock
    public const KARAKTER = 'karakter';  // karakter seti dönüştürülemedi
    public const SEMA     = 'sema';      // tablo/kolon yok, bağ kolonu belirsiz
    public const SORGU    = 'sorgu';     // diğer SQL hataları
    public const BEKCI    = 'bekci';     // salt-okunur bekçisi sorguyu reddetti
    public const YAZMA    = 'yazma';     // Firebird yazmayı reddetti (salt-okunur kopya / tx)
    public const BILINMEYEN = 'bilinmeyen';

    /** Tekrar denemesi anlamlı kategoriler (geçici hatalar). */
    private const GECICI = [self::BAGLANTI, self::KILIT];

    public function __construct(
        public readonly string $kategori,
        string $mesaj,
        public readonly ?int $iscKodu = null,
        public readonly bool $yenidenDenenebilir = false,
        public readonly ?int $sqlKodu = null,
    ) {
        parent::__construct($mesaj);
    }

    public static function kategoriGecici(string $kategori): bool
    {
        return in_array($kategori, self::GECICI, true);
    }
}

/**
 * Firebird ISC hata kodunu kategoriye çevirir. Kodlar Firebird 2.5/3/4/5 ortak gds kodlarıdır.
 * @return array{0:string,1:bool} [kategori, yeniden_denenebilir]
 */
function sebo_isc_kategori(?int $kod): array
{
    static $harita = [
        335544721 => SeboHata::BAGLANTI, // Unable to complete network request to host
        335544726 => SeboHata::BAGLANTI, // Error reading data from the connection
        335544727 => SeboHata::BAGLANTI, // Error writing data to the connection
        335544856 => SeboHata::BAGLANTI, // connection shutdown
        335544528 => SeboHata::BAGLANTI, // database shutdown
        335544375 => SeboHata::BAGLANTI, // unavailable database
        335544344 => SeboHata::BAGLANTI, // I/O error during "open" (dosya yok / erişilemez)
        335544472 => SeboHata::KIMLIK,   // Your user name and password are not defined
        335544352 => SeboHata::YETKI,    // no permission for ... access
        335544345 => SeboHata::KILIT,    // lock conflict on no wait transaction
        335544336 => SeboHata::KILIT,    // deadlock
        335544565 => SeboHata::KARAKTER, // Cannot transliterate character between character sets
        335544580 => SeboHata::SEMA,     // Table unknown
        335544578 => SeboHata::SEMA,     // Column unknown
        335544569 => SeboHata::SORGU,    // Dynamic SQL Error
        335544321 => SeboHata::SORGU,    // arithmetic exception, numeric overflow, or string truncation
        335544361 => SeboHata::YAZMA,    // attempted update during read-only transaction
        335544765 => SeboHata::YAZMA,    // attempted update on read-only database
    ];
    $kat = ($kod !== null && isset($harita[$kod])) ? $harita[$kod] : SeboHata::BILINMEYEN;
    // 335544344 (dosya açılamadı) yol/izin hatasıdır; tekrar denemek düzeltmez.
    $gecici = SeboHata::kategoriGecici($kat) && $kod !== 335544344;
    return [$kat, $gecici];
}

/** Sürücü mesajından parola, kullanıcı adı ve tam yolu ayıklar; tek satıra indirir. */
function sebo_mesaj_temizle(string $mesaj, array $ayar = []): string
{
    foreach (['pass', 'user'] as $k) {
        $v = (string)($ayar[$k] ?? '');
        if ($v !== '' && strlen($v) >= 2) $mesaj = str_replace($v, '***', $mesaj);
    }
    $db = (string)($ayar['db'] ?? '');
    if ($db !== '') $mesaj = str_replace($db, '…/' . basename(str_replace('\\', '/', $db)), $mesaj);
    $mesaj = preg_replace('/\s+/', ' ', $mesaj) ?? $mesaj;
    return mb_substr(trim($mesaj), 0, 400);
}

/**
 * SQLCODE (negatif) → kategori. pdo_firebird DEYİM hatalarında errorInfo[1]'e ISC kodu değil SQLCODE koyar
 * (ör. -817 salt-okunur, -204 tablo yok); bağlantı hatalarında ise mesajda "[3355…]" ISC kodu bulunur.
 * Aynı SQLCODE'u paylaşan hatalar mesaj metniyle ayrılır.
 * @return array{0:string,1:bool}
 */
function sebo_sqlcode_kategori(int $sqlKodu, string $mesaj): array
{
    $m = strtolower($mesaj);
    if (str_contains($m, 'transliterate')) return [SeboHata::KARAKTER, false];
    if (str_contains($m, 'lock conflict') || str_contains($m, 'deadlock')) return [SeboHata::KILIT, true];
    return match (true) {
        $sqlKodu === -817                          => [SeboHata::YAZMA, false],
        in_array($sqlKodu, [-551, -552], true)     => [SeboHata::YETKI, false],
        in_array($sqlKodu, [-204, -205, -206], true) => [SeboHata::SEMA, false],
        $sqlKodu === -913                          => [SeboHata::KILIT, true],
        $sqlKodu === -902 && (str_contains($m, 'password') || str_contains($m, 'user name')) => [SeboHata::KIMLIK, false],
        $sqlKodu === -902 && str_contains($m, 'i/o error') => [SeboHata::BAGLANTI, false],
        $sqlKodu === -902                          => [SeboHata::BAGLANTI, true],
        default                                    => [SeboHata::SORGU, false],
    };
}

/** PDOException → SeboHata (ham istisna zincirlenmez). */
function sebo_pdo_hatasi(PDOException $e, array $ayar, string $baglam): SeboHata
{
    $isc = null;
    $sql = null;
    if (preg_match('/\[(3355\d{5})\]/', $e->getMessage(), $mm)) $isc = (int)$mm[1];
    if ($isc === null && is_int($e->getCode()) && $e->getCode() > 335544000) $isc = $e->getCode();
    $ei = $e->errorInfo ?? null;
    if (is_array($ei) && isset($ei[1]) && is_numeric($ei[1])) {
        $n = (int)$ei[1];
        if ($n > 335544000) $isc ??= $n; elseif ($n < 0) $sql = $n;
    }
    if ($isc !== null) {
        [$kat, $gecici] = sebo_isc_kategori($isc);
    } elseif ($sql !== null) {
        [$kat, $gecici] = sebo_sqlcode_kategori($sql, $e->getMessage());
    } else {
        [$kat, $gecici] = [SeboHata::BILINMEYEN, false];
    }
    if ($kat === SeboHata::BILINMEYEN && $baglam === 'baglanti') $kat = SeboHata::BAGLANTI;
    return new SeboHata($kat, $baglam . ': ' . sebo_mesaj_temizle($e->getMessage(), $ayar), $isc, $gecici, $sql);
}

// ---------------------------------------------------------------------------
// Yapılandırma (sırlar repoda DEĞİL)
// ---------------------------------------------------------------------------

/** Deponun kök dizini (repo içi yolları reddetmek için). Köprü ajanı paketinde (lib/ altında; depo yok) ''. */
function sebo_repo_kok(): string
{
    $kok = (string)(realpath(__DIR__ . '/..') ?: dirname(__DIR__));
    return (is_dir($kok . '/.git') || is_file($kok . '/config/db.php')) ? $kok : '';
}

/** $yol repo kökünün içinde mi? (yoksa / çözülemezse false) */
function sebo_yol_repo_icinde(string $yol): bool
{
    if (sebo_repo_kok() === '') return false;
    $gercek = realpath($yol);
    if ($gercek === false) {
        $ust = realpath(dirname($yol));
        if ($ust === false) return false;
        $gercek = $ust . DIRECTORY_SEPARATOR . basename($yol);
    }
    $kok = rtrim(sebo_repo_kok(), '/\\') . DIRECTORY_SEPARATOR;
    $norm = static fn(string $p): string => strtolower(str_replace('\\', '/', $p));
    return str_starts_with($norm($gercek . DIRECTORY_SEPARATOR), $norm($kok));
}

/**
 * Bağlantı ayarını okur. Öncelik: ortam değişkeni > SEBO_CONFIG dosyası.
 *   SEBO_CONFIG            repo DIŞINDA, `return [...]` döndüren PHP dosyası (anahtarlar aşağıdaki gibi)
 *   SEBO_FB_HOST           boş = yerel/gömülü bağlantı (dosya yolu doğrudan açılır)
 *   SEBO_FB_PORT           varsayılan 3050
 *   SEBO_FB_DB             FDB yolu ya da sunucudaki takma ad (alias)
 *   SEBO_FB_USER / SEBO_FB_PASS / SEBO_FB_ROLE
 *   SEBO_FB_CHARSET        bağlantı karakter seti, varsayılan UTF8 (Firebird kolon setinden çevirir)
 *   SEBO_FB_KAYNAK_CHARSET NONE karakter setli kolonlar için kaynak kodlama (ör. WIN1254); boş = çevirme yok
 *   SEBO_PALET_DETAY_BAG   IHRACATPALETDETAY → IHRACATPALET bağ kolonu (yalnız şemada FK tanımlı DEĞİLSE)
 * @param array<string,string|false>|null $ortam  test için ortam yerine geçer (null = getenv)
 * @return array<string,string>
 * @throws SeboHata AYAR
 */
function sebo_ayar_yukle(?array $ortam = null): array
{
    $al = static function (string $ad) use ($ortam): string {
        $v = $ortam === null ? getenv($ad) : ($ortam[$ad] ?? false);
        return $v === false ? '' : trim((string)$v);
    };
    $dosyaAyar = [];
    $dosya = $al('SEBO_CONFIG');
    if ($dosya !== '') {
        if (!is_file($dosya) || !is_readable($dosya)) throw new SeboHata(SeboHata::AYAR, 'SEBO_CONFIG dosyası okunamıyor.');
        if (sebo_yol_repo_icinde($dosya)) {
            throw new SeboHata(SeboHata::AYAR, 'SEBO_CONFIG repo içinde olamaz (sır commit\'e girebilir); dosyayı repo dışına taşıyın.');
        }
        $d = (static fn(string $f): mixed => require $f)($dosya);
        if (!is_array($d)) throw new SeboHata(SeboHata::AYAR, 'SEBO_CONFIG bir dizi döndürmeli (return [...]).');
        $dosyaAyar = $d;
    }
    $alanlar = [
        'host' => 'SEBO_FB_HOST', 'port' => 'SEBO_FB_PORT', 'db' => 'SEBO_FB_DB',
        'user' => 'SEBO_FB_USER', 'pass' => 'SEBO_FB_PASS', 'role' => 'SEBO_FB_ROLE',
        'charset' => 'SEBO_FB_CHARSET', 'kaynak_charset' => 'SEBO_FB_KAYNAK_CHARSET',
        'palet_detay_bag' => 'SEBO_PALET_DETAY_BAG',
    ];
    $ayar = [];
    foreach ($alanlar as $k => $env) {
        $v = $al($env);
        $ayar[$k] = $v !== '' ? $v : trim((string)($dosyaAyar[$k] ?? ''));
    }
    if ($ayar['port'] === '') $ayar['port'] = '3050';
    if ($ayar['charset'] === '') $ayar['charset'] = 'UTF8';

    $eksik = array_keys(array_filter(['SEBO_FB_DB' => $ayar['db'], 'SEBO_FB_USER' => $ayar['user']], static fn($v) => $v === ''));
    if ($eksik) throw new SeboHata(SeboHata::AYAR, 'SEBO bağlantısı tanımlı değil (eksik: ' . implode(', ', $eksik) . ').');
    if (!ctype_digit($ayar['port']) || (int)$ayar['port'] < 1 || (int)$ayar['port'] > 65535) {
        throw new SeboHata(SeboHata::AYAR, 'SEBO_FB_PORT geçersiz.');
    }
    foreach (['charset', 'kaynak_charset'] as $k) {
        if ($ayar[$k] !== '' && !preg_match('/^[A-Za-z0-9_\-]{2,20}$/', $ayar[$k])) throw new SeboHata(SeboHata::AYAR, "Karakter seti adı geçersiz ($k).");
    }
    if ($ayar['role'] !== '' && !preg_match('/^[A-Za-z][A-Za-z0-9_$]{0,62}$/', $ayar['role'])) throw new SeboHata(SeboHata::AYAR, 'SEBO_FB_ROLE geçersiz.');
    if ($ayar['palet_detay_bag'] !== '' && !sebo_tanimlayici_gecerli(strtoupper($ayar['palet_detay_bag']))) {
        throw new SeboHata(SeboHata::AYAR, 'SEBO_PALET_DETAY_BAG geçersiz kolon adı.');
    }
    $ayar['palet_detay_bag'] = strtoupper($ayar['palet_detay_bag']);
    if (preg_match('/[;=]/', $ayar['db'] . $ayar['host'])) throw new SeboHata(SeboHata::AYAR, 'SEBO_FB_DB / SEBO_FB_HOST ";" ya da "=" içeremez.');
    // Yerel dosya yolu repo içindeyse reddet (FDB repoya girmesin).
    if ($ayar['host'] === '' && preg_match('/\.(fdb|gdb|fbk)$/i', $ayar['db']) && sebo_yol_repo_icinde($ayar['db'])) {
        throw new SeboHata(SeboHata::AYAR, 'FDB dosyası repo içinde olamaz; repo dışındaki bir kopyayı gösterin.');
    }
    return $ayar;
}

/** Günlüğe/ekrana yazılabilir ayar özeti — parola ASLA, kullanıcı adı maskeli. */
function sebo_ayar_ozet(array $ayar): array
{
    $u = (string)($ayar['user'] ?? '');
    return [
        'mod'            => ($ayar['host'] ?? '') === '' ? 'yerel/gomulu' : 'sunucu',
        'host'           => (string)($ayar['host'] ?? ''),
        'port'           => (string)($ayar['port'] ?? ''),
        'db'             => ($ayar['db'] ?? '') === '' ? '' : '…/' . basename(str_replace('\\', '/', (string)$ayar['db'])),
        'user'           => $u === '' ? '' : mb_substr($u, 0, 1) . '***',
        'pass'           => ($ayar['pass'] ?? '') === '' ? '(yok)' : '(tanımlı)',
        'role'           => (string)($ayar['role'] ?? ''),
        'charset'        => (string)($ayar['charset'] ?? ''),
        'kaynak_charset' => (string)($ayar['kaynak_charset'] ?? ''),
    ];
}

/** PDO DSN'i (parola DSN'e girmez; PDO'ya ayrı parametre olarak verilir). */
function sebo_dsn(array $ayar): string
{
    $db = $ayar['host'] === '' ? $ayar['db'] : $ayar['host'] . '/' . $ayar['port'] . ':' . $ayar['db'];
    $dsn = 'firebird:dbname=' . $db . ';charset=' . $ayar['charset'];
    if (($ayar['role'] ?? '') !== '') $dsn .= ';role=' . $ayar['role'];
    return $dsn;
}

// ---------------------------------------------------------------------------
// Salt-okunur SQL bekçisi
// ---------------------------------------------------------------------------

function sebo_tanimlayici_gecerli(string $ad): bool
{
    return (bool)preg_match('/^[A-Z][A-Z0-9_$]{0,62}$/', $ad);
}

final class SeboSqlBekcisi
{
    /** Okumada bile yan etkisi olan ya da yazan sözcükler. */
    private const YASAK = '/\b(INSERT|UPDATE|DELETE|MERGE|UPSERT|EXECUTE|EXEC|ALTER|CREATE|DROP|RECREATE|GRANT|REVOKE|'
        . 'COMMIT|ROLLBACK|SAVEPOINT|RELEASE|SET|DECLARE|TRUNCATE|COMMENT|RETURNING|GEN_ID|NEXT\s+VALUE|'
        . 'FOR\s+UPDATE|WITH\s+LOCK|RDB\$SET_CONTEXT|POST_EVENT|IN\s+AUTONOMOUS)\b/i';

    /** @throws SeboHata BEKCI */
    public static function dogrula(string $sql): void
    {
        $s = trim($sql);
        if (!preg_match('/^(SELECT|WITH)\b/i', $s)) self::red('yalnız SELECT/WITH');
        if (str_contains($s, ';')) self::red('birden çok deyim (;)');
        if (str_contains($s, '--') || str_contains($s, '/*')) self::red('yorum');
        // Dize sabitlerini ayıkla (içeriği sözcük denetimine girmesin), sonra sözcükleri denetle.
        $ciplak = preg_replace("/'(?:[^']|'')*'/", "''", $s) ?? $s;
        if (preg_match(self::YASAK, $ciplak, $m)) self::red('yasak sözcük: ' . strtoupper($m[1]));
        if (str_contains($ciplak, '"')) self::red('tırnaklı tanımlayıcı');
        // FROM/JOIN hedefleri beyaz listede olmalı. Seçilebilir yordam çağrısı (`FROM X(`) YALNIZ SEBO_OKUNABILIR_YORDAMLAR için;
        // tablo adı yordam gibi, yordam adı tablo gibi kullanılamaz.
        $izinli = array_merge(SEBO_OKUNABILIR_TABLOLAR, SEBO_SISTEM_TABLOLARI);
        preg_match_all('/\b(?:FROM|JOIN)\s+([A-Za-z0-9_$]+)(\s*\()?/i', $ciplak, $mm, PREG_SET_ORDER);
        if (!$mm) self::red('FROM yok');
        foreach ($mm as $m) {
            $ad = strtoupper($m[1]);
            if (!empty($m[2])) {
                if (!in_array($ad, SEBO_OKUNABILIR_YORDAMLAR, true)) self::red('prosedür çağrısı: ' . $ad);
                continue;
            }
            if (!in_array($ad, $izinli, true)) self::red('izinsiz tablo: ' . $ad);
        }
    }

    private static function red(string $neden): never
    {
        throw new SeboHata(SeboHata::BEKCI, 'Salt-okunur bekçisi sorguyu reddetti (' . $neden . ').');
    }
}

// ---------------------------------------------------------------------------
// Karakter seti
// ---------------------------------------------------------------------------

/**
 * Firebird'den gelen metni UTF-8'e getirir. Geçerli UTF-8 ise dokunmaz (UTF8 bağlantısında Firebird kolon
 * setinden çevirmiştir). Değilse (NONE setli kolon ham bayt döndürür) yalnız AÇIKÇA verilen kaynak kodlama
 * ile çevirir; kaynak verilmemişse TAHMİN ETMEZ → SeboHata KARAKTER.
 */
function sebo_metin_utf8(string $v, string $kaynak, string $alan = ''): string
{
    if (mb_check_encoding($v, 'UTF-8')) return $v;
    if ($kaynak === '' || strtoupper($kaynak) === 'UTF8' || strtoupper($kaynak) === 'UTF-8') {
        throw new SeboHata(SeboHata::KARAKTER, 'Geçersiz UTF-8 metin' . ($alan !== '' ? " ($alan)" : '')
            . '; NONE karakter setli kolon olabilir — SEBO_FB_KAYNAK_CHARSET (ör. WIN1254) tanımlayın.');
    }
    $iconvAd = preg_replace('/^WIN(\d{4})$/i', 'CP$1', $kaynak) ?? $kaynak;
    $c = @iconv($iconvAd, 'UTF-8', $v);
    if ($c === false || !mb_check_encoding($c, 'UTF-8')) {
        throw new SeboHata(SeboHata::KARAKTER, "Metin $kaynak → UTF-8 çevrilemedi" . ($alan !== '' ? " ($alan)" : '') . '.');
    }
    return $c;
}

/** Bir satırın tüm metin değerlerini UTF-8'e getirir. @param array<string,mixed> $satir */
function sebo_satir_utf8(array $satir, string $kaynak): array
{
    foreach ($satir as $k => $v) {
        if (is_string($v)) $satir[$k] = sebo_metin_utf8($v, $kaynak, (string)$k);
    }
    return $satir;
}

// ---------------------------------------------------------------------------
// Okuma arayüzü (SEBO → Yukleme_plani). YAZMA METODU YOKTUR.
// ---------------------------------------------------------------------------

interface SeboOkumaAdaptoru
{
    /** Motor sürümü, veritabanı karakter seti, sürücü düzeyi salt-okunurluk vb. */
    public function baglantiBilgisi(): array;

    /** @return list<array{ad:string,tip:string,charset:?string,bos_olabilir:bool}> tablo yoksa [] */
    public function tabloKolonlari(string $tablo): array;

    /** @return list<array{ad:string,tip:string,aktif:bool}> */
    public function tabloTetikleyicileri(string $tablo): array;

    /** Şemada tanımlı tek kolonlu FK: $cocuk.$kolon → $ebeveyn (yoksa / birden çoksa null). */
    public function yabanciAnahtarKolonu(string $cocuk, string $ebeveyn): ?string;

    /** IHRACATPALET başlıkları (aynı BELGE_NO birden çok olabilir). @return list<array<string,mixed>> */
    public function paletFisleri(string $belgeNo): array;

    /** IHRACATPALETDETAY satırları ($bagKolon = başlık REF'i). @return list<array<string,mixed>> */
    public function paletFisiDetaylari(string $bagKolon, string $baslikRef): array;

    /** Keşif: $tablo içinde $kolon = $deger olan satır sayısı (yalnız sayım). */
    public function satirSay(string $tablo, string $kolon, string $deger): int;
}

/** PDO_Firebird ile salt-okunur gerçekleme. */
/**
 * Faz 1 köprü ajanı: referans kartları ve palet fişlerindeki kullanım sayıları (ham satırlar; normalleştirme ajanda).
 * Sorgular SABİT metindir (kullanıcı girdisi yok); hepsi bekçili tek okuma kapısından geçer.
 */
interface SeboKartKaynagi
{
    /** @return list<array<string,mixed>> tür: cari|stok|ambalaj|palet|sube|kullanici (büyük harfli kolon adları) */
    public function kartHam(string $tur): array;

    /** @return list<array{TUR:string,ROL:string,REF:mixed,SAY:mixed,SON:mixed}> palet fişlerinde kullanım */
    public function kullanimHam(): array;
}

/**
 * Faz 2 köprü ajanı: palet fişi aynası (IHRACATPALET + IHRACATPALETDETAY) ve GUNCE değişiklik günlüğü.
 * Kolon listeleri SABİT (2026-12-12 gerçek şemadan doğrulandı); hepsi bekçili tek okuma kapısından geçer. YAZMA YOK.
 */
/**
 * Anlık görüntüsü yenilenebilen kaynak. PHP 8.3 pdo_firebird otomatik commit'te "commit retaining" kullanır: bağlantının
 * transaction bağlamı (SNAPSHOT) ilk sorgudaki hâlinde KALIR ve başka bağlantıların sonradan commit ettiği kayıtları GÖRMEZ.
 * Sürekli çalışan ajan her turun başında ve gönderim sonrası tekrar okumadan önce tazele() çağırır (bağlantı kapanır,
 * bir sonraki sorgu yeni bağlantı = yeni anlık görüntü açar). PHP ≥ 8.4'te READ COMMITTED ayarlanır; tazele yine zararsızdır.
 */
interface SeboTazelenebilir
{
    public function tazele(): void;
}

interface SeboPaletKaynagi
{
    /** GUNCE'deki en büyük REF (günlük boşsa 0). */
    public function gunceSonRef(): int;

    /** @return list<array{REF:mixed,BELGE_REF:mixed,USER_ACT:mixed}> palet fişi (BELGE_TIPI = 'PF') günlük kayıtları, REF > $sonra, REF sırasıyla */
    public function paletGunce(int $sonra, int $limit): array;

    /** @return list<array<string,mixed>> başlıklar, REF > $sonra, REF sırasıyla, en çok $limit */
    public function paletBasliklarAralik(int $sonra, int $limit): array;

    /** @param list<int> $refler @return list<array<string,mixed>> bu REF'lerin başlıkları (olmayan dönmez) */
    public function paletBasliklarRef(array $refler): array;

    /** @param list<int> $belgeRefler @return list<array<string,mixed>> bu başlıkların detayları (BAG = başlık REF'i) */
    public function paletDetaylar(array $belgeRefler): array;
}

/**
 * Araç Yükleme aynası (IHRACATYUKLEME + IHRACATYUKLEMEDETAY) ve GUNCE ('AY'). Kolon listeleri SABİT (2026-12-13 gerçek
 * şemadan doğrulandı; detay → başlık bağı BELGE_REF: SEBO tetikleyicisi IHRACATYUKLEME_AD0 / _AU0 (İptal) →
 * `delete from ihracatyuklemedetay where belge_ref=old.ref`). YAZMA YOK.
 */
interface SeboYuklemeKaynagi
{
    /** GUNCE'deki en büyük REF (günlük boşsa 0). */
    public function gunceSonRef(): int;

    /** @return list<array{REF:mixed,BELGE_REF:mixed,USER_ACT:mixed}> araç yükleme (BELGE_TIPI = 'AY') günlük kayıtları, REF > $sonra */
    public function yuklemeGunce(int $sonra, int $limit): array;

    /** @return list<array<string,mixed>> başlıklar, REF > $sonra, REF sırasıyla, en çok $limit */
    public function yuklemeBasliklarAralik(int $sonra, int $limit): array;

    /** @param list<int> $refler @return list<array<string,mixed>> */
    public function yuklemeBasliklarRef(array $refler): array;

    /** @param list<int> $belgeRefler @return list<array<string,mixed>> detaylar (BAG = başlık REF'i) */
    public function yuklemeDetaylar(array $belgeRefler): array;
}

/**
 * İhracat faturası aynası (IHRACATFATURASI + IHRACATFATURADETAY + IHRACATFATURAMALIYET) ve GUNCE ('İF'). Kolon listeleri
 * SABİT (2026-12-14 gerçek şemadan doğrulandı; detay/maliyet → başlık bağı BELGE_REF: SEBO tetikleyicisi IHRACATFATURASI_AD0 /
 * _AU0 (İptal) → `delete from ihracatfaturadetay / ihracatfaturamaliyet where belge_ref=old.ref`). YAZMA YOK.
 */
interface SeboFaturaKaynagi
{
    /** GUNCE'deki en büyük REF (günlük boşsa 0). */
    public function gunceSonRef(): int;

    /** @return list<array{REF:mixed,BELGE_REF:mixed,USER_ACT:mixed}> ihracat faturası (BELGE_TIPI = 'İF') günlük kayıtları, REF > $sonra */
    public function faturaGunce(int $sonra, int $limit): array;

    /** @return list<array<string,mixed>> başlıklar, REF > $sonra, REF sırasıyla, en çok $limit */
    public function faturaBasliklarAralik(int $sonra, int $limit): array;

    /** @param list<int> $refler @return list<array<string,mixed>> */
    public function faturaBasliklarRef(array $refler): array;

    /** @param list<int> $belgeRefler @return list<array<string,mixed>> satırlar (BAG = başlık REF'i) */
    public function faturaDetaylar(array $belgeRefler): array;

    /** @param list<int> $belgeRefler @return list<array<string,mixed>> maliyet satırları (BAG = başlık REF'i) */
    public function faturaMaliyetler(array $belgeRefler): array;
}

/**
 * Alış faturası aynası (ALISFATURASI + ALISFATURADETAY) ve GUNCE ('AF'). Kolon listeleri SABİT (2026-12-15 gerçek şemadan doğrulandı;
 * detay → başlık bağı BELGE_REF: SEBO tetikleyicisi ALISFATURASI_AD0 / _AU0 (İptal) → `delete from AlisFaturaDetay where belge_ref=old.ref`).
 * YAZMA YOK. Şoför / plaka / TC / telefon / not (kişisel veri) ve NOTLAR (BLOB) bilerek OKUNMAZ.
 */
interface SeboAlisKaynagi
{
    /** GUNCE'deki en büyük REF (günlük boşsa 0). */
    public function gunceSonRef(): int;

    /** @return list<array{REF:mixed,BELGE_REF:mixed,USER_ACT:mixed}> alış faturası (BELGE_TIPI = 'AF') günlük kayıtları, REF > $sonra */
    public function alisGunce(int $sonra, int $limit): array;

    /** @return list<array<string,mixed>> başlıklar, REF > $sonra, REF sırasıyla, en çok $limit */
    public function alisBasliklarAralik(int $sonra, int $limit): array;

    /** @param list<int> $refler @return list<array<string,mixed>> */
    public function alisBasliklarRef(array $refler): array;

    /** @param list<int> $belgeRefler @return list<array<string,mixed>> satırlar (BAG = başlık REF'i) */
    public function alisDetaylar(array $belgeRefler): array;
}

/** Tek transfer fişi (yazdıktan sonra / belirsiz işte tekrar okuma; ayna SeboEkAynaKaynagi ile gelir). */
interface SeboTransferKaynagi
{
    /** @return array{baslik:array<string,mixed>,satirlar:list<array<string,mixed>>}|null null = SEBO'da yok */
    public function transferOku(int $ref): ?array;
}

/** Tek dövizli cari fişi / tek cari dekontu (yazdıktan sonra / belirsiz işte tekrar okuma; ayna SeboEkAynaKaynagi ile gelir). */
interface SeboCariFisKaynagi
{
    /** @return array<string,mixed>|null null = SEBO'da yok */
    public function dovizliOku(int $ref): ?array;
    /** @return array{baslik:array<string,mixed>,satirlar:list<array<string,mixed>>}|null */
    public function cariDekontOku(int $ref): ?array;
}

/** Tek çek dekontu + hareketleri (yazdıktan sonra / belirsiz işte tekrar okuma; ayna SeboEkAynaKaynagi ile gelir). */
interface SeboCekKaynagi
{
    /** @return array{baslik:array<string,mixed>,satirlar:list<array<string,mixed>>}|null null = SEBO'da yok */
    public function cekDekontOku(int $ref): ?array;
}

/**
 * Stok giriş fişi aynası (STOKGIRISFISI + STOKGIRISFISIDETAY) ve GUNCE ('SG'). Başlık ve satır kolonları alış faturasıyla AYNI
 * (SEBO_ALIS_BASLIK_KOLON / SEBO_ALIS_DETAY_KOLON; 2026-12-15 gerçek şemadan doğrulandı; detay → başlık bağı BELGE_REF). YAZMA YOK.
 */
interface SeboStokGirisKaynagi
{
    public function gunceSonRef(): int;
    /** @return list<array{REF:mixed,BELGE_REF:mixed,USER_ACT:mixed}> */
    public function stokGirisGunce(int $sonra, int $limit): array;
    public function stokGirisBasliklarAralik(int $sonra, int $limit): array;
    /** @param list<int> $refler */
    public function stokGirisBasliklarRef(array $refler): array;
    /** @param list<int> $belgeRefler */
    public function stokGirisDetaylar(array $belgeRefler): array;
}

/**
 * Kasa fişi aynası (KASAHAREKET; her hareket bir kayıt, satırı yok) ve GUNCE ('KF'; GUNCE.BELGE_REF = KASAHAREKET.REF). YAZMA YOK.
 */
interface SeboKasaKaynagi
{
    public function gunceSonRef(): int;
    /** @return list<array{REF:mixed,BELGE_REF:mixed,USER_ACT:mixed}> */
    public function kasaGunce(int $sonra, int $limit): array;
    public function kasaHareketleriAralik(int $sonra, int $limit): array;
    /** @param list<int> $refler */
    public function kasaHareketleriRef(array $refler): array;
}

/**
 * Cari hareketleri aynası (CARIHAREKET): her belgenin cari kaydı (alış/ihracat/satış faturası, stok giriş, kasa, çek, dövizli fiş).
 * Kendi GUNCE tipi YOK (satırlar belgeyle birlikte yeniden yazılır, REF değişir) → ajan, cariyi etkileyebilen belgelerin GUNCE sonu
 * (cariGunceSonRef: palet fişi / araç yükleme / stok dönüşüm / transfer HARİÇ) ilerleyince TAMAMINI okur.
 */
interface SeboCariHareketKaynagi
{
    public function cariGunceSonRef(): int;
    /** @return list<array<string,mixed>> REF > $sonra, REF sırasıyla, en çok $limit */
    public function cariHareketleriAralik(int $sonra, int $limit): array;
}

/**
 * Satış faturası aynası (SATISFATURASI + SATISFATURADETAY) ve GUNCE ('SF'). Kolonlar alış faturasıyla AYNI (SEBO_ALIS_BASLIK_KOLON /
 * SEBO_ALIS_DETAY_KOLON; 2026-12-15 gerçek şemadan doğrulandı; detay → başlık bağı BELGE_REF). YAZMA YOK.
 */
interface SeboSatisKaynagi
{
    public function gunceSonRef(): int;
    /** @return list<array{REF:mixed,BELGE_REF:mixed,USER_ACT:mixed}> */
    public function satisGunce(int $sonra, int $limit): array;
    public function satisBasliklarAralik(int $sonra, int $limit): array;
    /** @param list<int> $refler */
    public function satisBasliklarRef(array $refler): array;
    /** @param list<int> $belgeRefler */
    public function satisDetaylar(array $belgeRefler): array;
}

/**
 * Ek aynalar (v658; docs/SEBO_EK_AYNALAR.md): çek dekontu, dövizli cari fiş, stok dönüşüm, transfer. SEBO'da bu tabloların değişikliği
 * GUNCE'ye eksik düşer → ajan modülün değişiklik imzasını (sayı, en büyük REF, son işlem zamanı, tutar toplamları) karşılaştırır,
 * farklıysa modülün tüm kümelerini REF sırasıyla okur. YAZMA YOK.
 */
interface SeboEkAynaKaynagi
{
    /** Modülün değişiklik imzası (sha1). */
    public function ekAynaImza(string $modul): string;
    /** @return list<array<string,mixed>> kümenin REF > $sonra satırları, REF sırasıyla, en çok $limit */
    public function ekAynaSatirlar(string $kume, int $sonra, int $limit): array;
}

/**
 * Maliyet tanımları aynası (docs/SEBO_MALIYET_COZUMLEME.md): ambalaj/palet reçeteleri, ortak maliyet tanımları, stok kartının
 * maliyet referansı ve SEBO yordamıyla güncel maliyet fiyatı. YAZMA YOK; yordam yalnız güvenlik denetimi geçerse çağrılır.
 */
interface SeboMaliyetKaynagi
{
    /** @return array{ambalaj:list<array<string,mixed>>,palet:list<array<string,mixed>>} REF, TANIM_REF, STOK_REF, MIKTAR */
    public function maliyetReceteleri(): array;

    /** @return list<array<string,mixed>> REF, ADI, STOK_REF, MIKTAR_YERI, PASIF, GRUP_KODU, YABANCI_ADI */
    public function ortakMaliyetTanimlari(): array;

    /** @return list<array{REF:mixed,MALIYET_REFERANSI:mixed}> kolon yoksa boş liste */
    public function maliyetReferanslari(): array;

    /** @return array{guvenli:bool,neden:string,yordamlar:list<string>} MALIYETFIYATIGETIR ve alt yordamları yazmıyor mu? */
    public function maliyetYordamiDenetle(): array;

    /** SEBO'nun hesapladığı maliyet fiyatı (KDV hariç, $tarih itibarıyla; hesap yoksa null). Denetim geçmezse SeboHata BEKCI. */
    public function maliyetFiyati(int $stokRef, string $tarih): ?float;
}

/** GUNCE.BELGE_TIPI: ihracat faturası (SEBO tetikleyicisi gunce_kayit('İF', …)). Parametre olarak bağlanır. */
const SEBO_FATURA_GUNCE_TIPI = 'İF';

/**
 * İhracat faturası başlığı sabit kolon listesi (IHRACATFATURASI). NOTLAR (BLOB), NET_TUTAR ve MASRAF_TUTAR burada DEĞİL:
 * hata-toleranslı ayrı sorguyla eklenir (faturaEkAlanlariEkle, ajan 1.30.0).
 * Döviz kodu DOVIZTANIM'dan alt sorguyla (salt okuma) gelir.
 */
const SEBO_FATURA_BASLIK_KOLON = 'F.REF, F.TARIH, F.BELGE_NO, F.FATURA_NO, F.CARI_REF, F.PALET, F.ADET, F.DARALI, F.DARA, F.SAFI, F.FIRE, F.NET, F.TUTAR, '
    . 'F.MALIYET_TUTAR, F.DOV_REF, (SELECT D.KODU FROM DOVIZTANIM D WHERE D.REF = F.DOV_REF) AS DOV_KODU, F.DOV_KURU, F.GONDERIM_SEKLI, F.TESLIM_KODU, '
    . 'F.TESLIM_YERI, F.CIKIS_YERI, F.ACIKLAMA, F.SUBE_REF, F.AVANS, F.GCB_NO, F.GONDERICI, F.TAKIP_NO, F.KDV_ORANI, F.KDV_TUTARI, '
    . 'F.USER_NAME, F.USER_ACT, F.USER_TIME';

/** İhracat faturası satırı sabit kolon listesi (IHRACATFATURADETAY; PALET_REFLERI (BLOB) ayrı okunur: faturaEkAlanlariEkle). */
const SEBO_FATURA_DETAY_KOLON = 'REF, BELGE_REF AS BAG, SATIR_NO, STOK_REF, AMBALAJ_REF, PALET, ADET, DARALI, DARA, SAFI, FIRE, NET, FIYAT, TUTAR, MALIYET_FIYAT, YUKLEME_REF';

/** İhracat faturası maliyet satırı sabit kolon listesi (IHRACATFATURAMALIYET). */
const SEBO_FATURA_MALIYET_KOLON = 'REF, BELGE_REF AS BAG, GRUBU, TANIM_REF, STOK_REF, URUN_REF, MIKTAR, FIYAT, TUTAR, HESAPLANAN_FIYAT';

/** GUNCE.BELGE_TIPI: alış faturası (SEBO tetikleyicisi gunce_kayit('AF', …)). Parametre olarak bağlanır. */
const SEBO_ALIS_GUNCE_TIPI = 'AF';

/**
 * Alış faturası başlığı sabit kolon listesi (ALISFATURASI; stok giriş fişi ve satış faturası da bunu kullanır → alış faturasına özgü
 * alanlar buraya EKLENMEZ, SEBO_ALIS_EK_BASLIK / SEBO_ALIS_EK_DETAY ile ayrı sorguda okunur). Şoförün TC'si (SOFOR_TC) HİÇ okunmaz.
 */
const SEBO_ALIS_BASLIK_KOLON = 'F.REF, F.TARIH, F.BELGE_NO, F.SAYFA, F.CARI_REF, F.FATURA_TIPI, F.E_FATURA_REF, F.E_PROFIL, F.E_BELGETIPI, F.IRSALIYE_NO, '
    . 'F.IRSALIYE_TARIHI, F.BURUT_TOPLAM, F.INDIRIM_TOPLAMI, F.ARA_TOPLAM, F.RUSUM_TOPLAMI, F.MATRAH_TOPLAMI, F.KDV_TOPLAMI, F.KDV_TEV_TOPLAMI, '
    . 'F.NET_TOPLAM, F.FATURA_TOPLAMI, F.BELGE_TOPLAMI, F.ILK_TAHSILAT, F.TAHSIL_KASA_REF, F.TAHSIL_POS_REF, F.DOVIZ_KURU, F.ACIKLAMA, F.DEPO_REF, '
    . 'F.SUBE_REF, F.IADE, F.IADE_BELGE_NO, F.IADE_BELGE_TARIHI, F.VADE, F.USER_NAME, F.USER_ACT, F.USER_TIME';

/** Alış faturası satırı sabit kolon listesi (ALISFATURADETAY; birim kodu BIRIMLER'den alt sorguyla). */
const SEBO_ALIS_DETAY_KOLON = 'D.REF, D.BELGE_REF AS BAG, D.SATIR_NO, D.STOK_REF, D.MUSTAHSIL_REF, D.KAP_REF, D.ADET, D.BIRIM_REF, '
    . '(SELECT B.KODU FROM BIRIMLER B WHERE B.REF = D.BIRIM_REF) AS BIRIM_KODU, D.MIKTAR, D.BRM_CARPAN, D.ILK_FIYAT, D.FIYAT, '
    . 'D.INDIRIM_ORANI1, D.INDIRIM_ORANI2, D.INDIRIM_ORANI3, D.INDIRIM_TUTARI1, D.INDIRIM_TUTARI2, D.INDIRIM_TUTARI3, D.RUSUM_ORANI, D.RUSUM_TUTARI, '
    . 'D.KDV_ORANI, D.KDV_TUTARI, D.KDV_TEV_ORANI, D.KDV_TEV_TUTARI, D.BURUT_TUTAR, D.NET_TUTAR, D.MARKA, D.PARTI_NO, D.ACIKLAMA, D.GTN';

/**
 * Alış ve satış faturasının ek alanları (ALISFATURASI ajan 1.31.0, SATISFATURASI 1.34.0): alan → [aday kolonlar, en çok karakter (0 = sayı)].
 * Kolon adı SEBO sürümüne göre değişebilir: tabloda bulunan ilk aday okunur; hiçbiri yoksa alan gönderilmez (ekranda "henüz okunmuyor").
 * CARI_SUBE_REF … SIGORTA adları SEBO'nun kendi kaydından biliniyor; SERI, CIKIS_YERI ve TESLIM_YERI adları tahmini adaylardır.
 * Şoförün TC'si listede YOKTUR ve eklenmez.
 */
const SEBO_ALIS_EK_BASLIK = [
    'CARI_SUBE_REF' => [['CARI_SUBE_REF'], 0], 'PLASIYER_REF' => [['PLASIYER_REF'], 0], 'MH_FIS_REF' => [['MH_FIS_REF'], 0],
    'HKS_BILDIRIM_TURU' => [['HKS_BILDIRIM_TURU'], 0], 'HKS_ISYERI_ID' => [['HKS_ISYERI_ID'], 0], 'HKS_SIFAT' => [['HKS_SIFAT'], 0], 'HKS_IHRACAT' => [['HKS_IHRACAT'], 0],
    'GONDERIM_SEKLI' => [['GONDERIM_SEKLI'], 0], 'TESLIM_KODU' => [['TESLIM_KODU'], 20], 'NAVLUN' => [['NAVLUN'], 0], 'SIGORTA' => [['SIGORTA'], 0],
    'PLAKA' => [['PLAKA'], 20], 'SOFOR' => [['SOFOR'], 60], 'SOFOR_TEL' => [['SOFOR_TEL'], 40], 'SOFOR_NOT' => [['SOFOR_NOT'], 160], 'NAKLIYATCI' => [['NAKLIYATCI', 'NAKLIYATCI_REF'], 80],
    'SERI' => [['SERI', 'SERI_NO', 'BELGE_SERI', 'BELGE_SERINO', 'FATURA_SERI'], 10], 'CIKIS_YERI' => [['CIKIS_YERI'], 120], 'TESLIM_YERI' => [['TESLIM_YERI'], 120],
    'NOTLAR' => [['NOTLAR'], 2000],
];

/** Alış faturası satırının ek alanları (ALISFATURADETAY; aynı kural). Künye adları tahmini adaylardır. */
const SEBO_ALIS_EK_DETAY = [
    'KAR_ORANI' => [['KAR_ORANI'], 0], 'KDV_TEV_REF' => [['KDV_TEV_REF'], 0],
    'A_KUNYE' => [['A_KUNYE', 'ALIS_KUNYE', 'ALIS_KUNYE_NO', 'AKUNYE'], 40], 'S_KUNYE' => [['S_KUNYE', 'SATIS_KUNYE', 'SATIS_KUNYE_NO', 'SKUNYE'], 40],
];

/** GUNCE.BELGE_TIPI: stok giriş fişi ('SG') ve kasa fişi ('KF'). Parametre olarak bağlanır. */
const SEBO_STOK_GIRIS_GUNCE_TIPI = 'SG';
const SEBO_KASA_GUNCE_TIPI = 'KF';
/** Cari hareketi doğurmayan belge tipleri (GUNCE): palet fişi, araç yükleme, stok dönüşüm, transfer. Bunlar değişince cari aynası yeniden okunmaz. */
const SEBO_CARI_ETKISIZ_GUNCE_TIPLERI = ['PF', 'AY', 'SD', 'TR'];

/** GUNCE.BELGE_TIPI: satış faturası ('SF'). */
const SEBO_SATIS_GUNCE_TIPI = 'SF';

/**
 * Ek ayna kümeleri: küme → [SEBO tablosu, sabit kolon listesi (takma ad X)]. Kolon adları sitedeki sözleşmeyle (sebo_ek_ayna_kumeler) AYNI.
 * Bilerek OKUNMAYANLAR: muhasebe fişi bağları (MH_FIS_REF, TANIM_MH_REF), TERS_REF/ILGI_*, TRANSFERFISI.NOTLAR (BLOB).
 */
const SEBO_EK_AYNA_SQL = [
    'cek' => ['CEKDEKONT', 'X.REF, X.TARIH, X.BELGE_NO, X.BELGE_TIPI, X.CARI_REF, X.GIREN, X.CIKAN, X.BANKA_REF, X.VADE, X.EVRAK_NO, X.SUBE_REF, '
        . 'X.ACIKLAMA, X.ACIKLAMA2, X.DEVIR, X.USER_NAME, X.USER_ACT, X.USER_TIME'],
    'cek_hareket' => ['CEKDEKONTDETAY', 'X.REF, X.BELGE_REF, X.TARIH, X.ISLEM_TIPI, X.CARI_REF, X.KASA_REF, X.ILKDEKONT, X.ACIKLAMA, X.SUBE_REF, '
        . 'X.USER_NAME, X.USER_ACT, X.USER_TIME'],
    'cari_dekont' => ['CARIDEKONT', 'X.REF, X.TARIH, X.BELGE_NO, X.TIP_REF, X.OZEL_KODU, X.ACIKLAMA, X.BORC, X.ALACAK, X.SUBE_REF, X.USER_NAME, X.USER_ACT, X.USER_TIME'],
    'cari_dekont_detay' => ['CARIDEKONTDETAY', 'X.REF, X.BELGE_REF, X.SATIR_NO, X.CARI_REF, (SELECT C.DOVIZ_REF FROM CARIKART C WHERE C.REF = X.CARI_REF) AS CARI_DOV_REF, '
        . 'X.EVRAK_NO, X.BORC, X.ALACAK, X.ACIKLAMA'],
    'dovizli_fis' => ['DOVIZLIFISHAREKET', 'X.REF, X.TARIH, X.BELGE_NO, X.BELGE_TIPI, X.CARI_REF, X.GIREN, X.CIKAN, X.OZEL_KODU, X.TANIM_REF, X.SUBE_REF, '
        . 'X.ACIKLAMA, X.ACIKLAMA2, X.HAREKET_SINIFI, X.ETKISIZ, X.DOV_REF, (SELECT V.ADI FROM DOVIZTANIM V WHERE V.REF = X.DOV_REF) AS DOV_KODU, '
        . 'X.DOV_KURU, X.DOV_GIREN, X.DOV_CIKAN, X.USER_NAME, X.USER_ACT, X.USER_TIME'],
    'stok_donusum' => ['STOKDONUSUM', 'X.REF, X.TARIH, X.BELGE_NO, X.STOK_REF, X.CARI_REF, X.ACIKLAMA, X.ACIKLAMA2, X.SUBE_REF, X.ADET, X.DARALI, X.DARA, '
        . 'X.SAFI, X.FIYAT, X.TUTAR, X.USER_NAME, X.USER_ACT, X.USER_TIME'],
    'stok_donusum_detay' => ['STOKDONUSUMDETAY', 'X.REF, X.BELGE_REF, X.CARI_REF, X.STOK_REF, X.AMBALAJ_REF, X.AMB_DARA, X.ADET, X.DARALI, X.DARA, X.SAFI, X.FIYAT, X.TUTAR'],
    'transfer' => ['TRANSFERFISI', 'X.REF, X.TARIH, X.BELGE_NO, X.BELGE_TOPLAMI, X.GONDEREN_SUBE_REF, X.GONDEREN_DEPO_REF, X.ALAN_SUBE_REF, X.ALAN_DEPO_REF, '
        . 'X.ACIKLAMA, X.SUBE_REF, X.USER_NAME, X.USER_ACT, X.USER_TIME'],
    'transfer_detay' => ['TRANSFERFISIDETAY', 'X.REF, X.BELGE_REF, X.SATIR_NO, X.STOK_REF, X.ADET, X.MIKTAR, X.ILK_FIYAT, X.FIYAT, X.NET_TUTAR, X.PARTI_NO, X.ACIKLAMA'],
];

/**
 * Ek ayna değişiklik imzası: modül → [[tablo, toplanacak ifadeler], …] + GUNCE tipleri. Detay ekleme GUNCE'ye düşmeyebilir (çek hareketi
 * hiç yazılmaz; stok dönüşüm eklemesi 'PF' yazar) — sayı + en büyük REF + tutar toplamları bunu yakalar. Tek öğeli liste = GUNCE tipleri.
 * Her ifadenin takma adı olmalı (adsız SUM/MAX aynı adı alır, satır dizisinde birbirini ezer).
 */
const SEBO_EK_AYNA_IMZA = [
    'cek' => [['CEKDEKONT', 'MAX(USER_TIME) AS A1, SUM(GIREN) AS A2, SUM(CIKAN) AS A3, SUM(VADE - CAST(\'2000-01-01\' AS DATE)) AS A4'],
              ['CEKDEKONTDETAY', 'MAX(USER_TIME) AS A1, SUM(ISLEM_TIPI) AS A2, SUM(CARI_REF) AS A3, SUM(KASA_REF) AS A4, SUM(TARIH - CAST(\'2000-01-01\' AS DATE)) AS A5'], ['CK']],
    'cari_dekont' => [['CARIDEKONT', 'MAX(USER_TIME) AS A1, SUM(BORC) AS A2, SUM(ALACAK) AS A3'],
                      ['CARIDEKONTDETAY', 'SUM(BORC) AS A1, SUM(ALACAK) AS A2, SUM(CARI_REF) AS A3'], ['CD']],
    'dovizli_fis' => [['DOVIZLIFISHAREKET', 'MAX(USER_TIME) AS A1, SUM(GIREN) AS A2, SUM(CIKAN) AS A3, SUM(DOV_GIREN) AS A4, SUM(DOV_CIKAN) AS A5, SUM(ETKISIZ) AS A6'], ['DC']],
    'stok_donusum' => [['STOKDONUSUM', 'MAX(USER_TIME) AS A1, SUM(ADET) AS A2, SUM(SAFI) AS A3, SUM(TUTAR) AS A4'],
                       ['STOKDONUSUMDETAY', 'SUM(ADET) AS A1, SUM(SAFI) AS A2, SUM(TUTAR) AS A3, SUM(STOK_REF) AS A4, SUM(DARALI) AS A5, SUM(DARA) AS A6, SUM(FIYAT) AS A7, SUM(AMBALAJ_REF) AS A8'], ['SD']],
    'transfer' => [['TRANSFERFISI', 'MAX(USER_TIME) AS A1, SUM(BELGE_TOPLAMI) AS A2'], ['TRANSFERFISIDETAY', 'SUM(MIKTAR) AS A1, SUM(NET_TUTAR) AS A2, SUM(STOK_REF) AS A3, SUM(ADET) AS A4, SUM(FIYAT) AS A5'], ['TR']],
];

/** Kasa hareketi sabit kolon listesi (KASAHAREKET; kasa, hareket tipi adı ve MF_OLUSTUR alt sorguyla). */
const SEBO_KASA_KOLON = 'K.REF, K.TARIH, K.BELGE_NO, K.BELGE_TIPI, K.BELGE_REF, K.KASA_REF, (SELECT T.ADI FROM KASATANIM T WHERE T.REF = K.KASA_REF) AS KASA_ADI, '
    . 'K.CARI_REF, K.HAREKET_TIPI_REF, (SELECT H.ADI FROM KASAHAREKETTIP H WHERE H.REF = K.HAREKET_TIPI_REF) AS HAREKET_TIPI_ADI, '
    . '(SELECT H.MF_OLUSTUR FROM KASAHAREKETTIP H WHERE H.REF = K.HAREKET_TIPI_REF) AS MF_OLUSTUR, K.GIREN, K.CIKAN, '
    . 'K.VIRMAN_KASA_REF, K.TERS_REF, K.OZEL_KODU, K.ACIKLAMA, K.ACIKLAMA2, K.SUBE_REF, K.ETKISIZ, K.ILGI_BT, K.ILGI_REF, K.MH_FIS_REF, K.HAREKET_SINIFI, '
    . 'K.USER_NAME, K.USER_ACT, K.USER_TIME';

/** Cari hareketi sabit kolon listesi (CARIHAREKET; döviz kodu DOVIZTANIM'dan alt sorguyla). */
const SEBO_CARI_HAREKET_KOLON = 'C.REF, C.BELGE_TIPI, C.BELGE_REF, C.SATIR_REF, C.TARIH, C.CARI_REF, C.BORC, C.ALACAK, C.ACIKLAMA, C.SISTEM_ACIKLAMA, '
    . 'C.HAREKET_SINIFI, C.SUBE_REF, C.DOV_REF, (SELECT V.ADI FROM DOVIZTANIM V WHERE V.REF = C.DOV_REF) AS DOV_KODU, C.DOV_KURU, C.DOV_BORC, C.DOV_ALACAK';

/** Ödemeyi belgeye bağlayan ILGI_BT / ILGI_REF'in arandığı yerler: [tablo, cari hareketinin belge tipi ('' = hepsi), tablo REF'ini tutan alan]. */
const SEBO_CARI_ILGI_KAYNAK = [['CARIHAREKET', '', 'REF'], ['KASAHAREKET', 'KF', 'BELGE_REF'], ['DOVIZLIFISHAREKET', 'DC', 'BELGE_REF'], ['CARIDEKONTDETAY', 'CD', 'SATIR_REF'],
    ['CEKDEKONTDETAY', 'CK', 'SATIR_REF']];

/**
 * Araç yükleme başlığı sabit kolon listesi (IHRACATYUKLEME). Bilerek OKUNMAYAN: SOFOR_TC (kişisel veri).
 * Ajan 1.12.0 (sahip isteği): SOFOR_TEL, SOFOR_NOT, NOTLAR (BLOB) bu listede DEĞİL — ayrı, HATA-TOLERANSLI sorguyla eklenir
 * (SeboPdoOkuyucu::yuklemeEkAlanlariEkle): bozuk bayt / RTF / okuma hatası eşitlemeyi durdurmaz; okunamayan alanın anahtarı hiç konmaz.
 */
const SEBO_YUKLEME_BASLIK_KOLON = 'REF, TARIH, BELGE_NO, PARTI_NO, CARI_REF, PALET, ADET, DARALI, DARA, SAFI, NAKLIYATCI_REF, PLAKA, DORSE, SOFOR, '
    . 'ACIKLAMA, ACIKLAMA2, DEPO_REF, DOV_REF, DOV_KURU, FTR_REF, SUBE_REF, BEK_REF, USER_NAME, USER_ACT, USER_TIME';

/** Not metni üst sınırı (karakter; site de 2000'de keser). */
const SEBO_NOT_AZAMI = 2000;

/**
 * SEBO not (BLOB) değeri → düz UTF-8 metin. Hiçbir durumda istisna atmaz: çevrilemeyen bayt atlanır,
 * RTF ise düz metne indirilir, satır sonları \n, en çok SEBO_NOT_AZAMI karakter. Boş / okunamaz → null.
 */
function sebo_not_metni(mixed $v, string $kaynak, int $azami = SEBO_NOT_AZAMI): ?string
{
    if (is_resource($v)) $v = @stream_get_contents($v);
    if (!is_string($v) || $v === '') return null;
    $cp = preg_replace('/^WIN(\d{4})$/i', 'CP$1', $kaynak) ?? $kaynak;
    $rtf = str_starts_with(ltrim($v), '{\\rtf');
    if ($rtf) $v = sebo_rtf_duz($v, $cp);
    elseif (!mb_check_encoding($v, 'UTF-8') && $cp !== '' && !in_array(strtoupper($cp), ['UTF8', 'UTF-8', 'NONE'], true)) {
        $c = @iconv($cp, 'UTF-8//IGNORE', $v);
        if (is_string($c)) $v = $c;
    }
    $v = mb_scrub($v, 'UTF-8');
    $v = str_replace(["\r\n", "\r"], "\n", $v);
    $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $v) ?? $v;
    $v = preg_replace("/\n{3,}/", "\n\n", $v) ?? $v;
    $v = trim(mb_substr(trim($v), 0, max(1, $azami)));
    return $v === '' ? null : $v;
}

/**
 * Basit RTF → düz metin (Delphi RichEdit notları için). Başlık grupları (font/renk/stil tablosu, {\\* …}, resim) atlanır;
 * \\par/\\line → satır sonu, \\tab → sekme, \\'xx → kod sayfası (\\ansicpgN, yoksa $cp, yoksa CP1254) baytı, \\uN → Unicode.
 */
function sebo_rtf_duz(string $rtf, string $cp = ''): string
{
    if (preg_match('/\\\\ansicpg(\d{3,5})/', $rtf, $m)) $cp = 'CP' . $m[1];
    if ($cp === '' || in_array(strtoupper($cp), ['UTF8', 'UTF-8', 'NONE'], true)) $cp = 'CP1254';
    $atla = ['fonttbl', 'colortbl', 'stylesheet', 'info', 'pict', 'object', 'header', 'footer', 'generator', 'listtable', 'listoverridetable', 'rsidtbl', 'themedata', 'datastore', 'latentstyles'];
    $out = '';
    $yigin = [];
    $skip = false;
    $uc = 1;          // \uN'den sonra atlanacak yedek karakter sayısı
    $atlaSay = 0;
    $n = strlen($rtf);
    for ($i = 0; $i < $n; $i++) {
        $ch = $rtf[$i];
        if ($ch === '{') { $yigin[] = [$skip, $uc]; continue; }
        if ($ch === '}') { [$skip, $uc] = array_pop($yigin) ?? [false, 1]; continue; }
        if ($ch === "\r" || $ch === "\n") continue;
        if ($ch === '\\') {
            $c = $rtf[$i + 1] ?? '';
            if ($c === "'") {                                   // \'xx
                $hex = substr($rtf, $i + 2, 2);
                $i += 3;
                if ($atlaSay > 0) { $atlaSay--; continue; }
                if (!$skip && ctype_xdigit($hex)) { $u = @iconv($cp, 'UTF-8//IGNORE', chr((int)hexdec($hex))); if (is_string($u)) $out .= $u; }
                continue;
            }
            if (preg_match('/\G\\\\([a-zA-Z]+)(-?\d+)? ?/', $rtf, $m, 0, $i)) {
                $i += strlen($m[0]) - 1;
                $w = strtolower($m[1]);
                $arg = isset($m[2]) && $m[2] !== '' ? (int)$m[2] : null;
                if (in_array($w, $atla, true)) { $skip = true; continue; }
                if ($skip) continue;
                if ($w === 'par' || $w === 'line') $out .= "\n";
                elseif ($w === 'tab') $out .= "\t";
                elseif ($w === 'uc' && $arg !== null) $uc = max(0, $arg);
                elseif ($w === 'u' && $arg !== null) { $cpN = $arg < 0 ? $arg + 65536 : $arg; $out .= mb_chr($cpN, 'UTF-8') ?: ''; $atlaSay = $uc; }
                continue;
            }
            $i++;                                               // denetim simgesi: \* \~ \- \{ \} \\
            if ($c === '*') { $skip = true; continue; }
            if ($skip) continue;
            if ($c === '~') $out .= ' ';
            elseif ($c === '{' || $c === '}' || $c === '\\') $out .= $c;
            continue;
        }
        if ($atlaSay > 0) { $atlaSay--; continue; }
        if (!$skip) $out .= $ch;
    }
    return $out;
}

/** Araç yükleme detayı sabit kolon listesi (IHRACATYUKLEMEDETAY; BELGE_REF ayrıca BAG olarak seçilir). */
const SEBO_YUKLEME_DETAY_KOLON = 'REF, BELGE_REF AS BAG, SATIR_NO, STOK_REF, AMBALAJ_REF, PALET_REF, PALETFISI_REF, ADET, DARALI, DARA, PLT_DARA, AMB_DARA, SAFI, ACIKLAMA';

/** Palet başlığı sabit kolon listesi (IHRACATPALET, 15 kolon). */
const SEBO_PALET_BASLIK_KOLON = 'REF, TARIH, BELGE_NO, PARTI_NO, CARI_REF, PALET_REF, PLT_DARA, ACIKLAMA, ACIKLAMA2, YUKLEME_REF, SUBE_REF, TRN_SUBE_REF, USER_NAME, USER_ACT, USER_TIME';

final class SeboPdoOkuyucu implements SeboOkumaAdaptoru, SeboKartKaynagi, SeboPaletKaynagi, SeboYuklemeKaynagi, SeboFaturaKaynagi, SeboAlisKaynagi, SeboStokGirisKaynagi, SeboTransferKaynagi, SeboCariFisKaynagi, SeboCekKaynagi, SeboKasaKaynagi, SeboCariHareketKaynagi, SeboSatisKaynagi, SeboEkAynaKaynagi, SeboMaliyetKaynagi, SeboTazelenebilir
{
    private ?PDO $pdo = null;
    private bool $surucuSaltOkunur = false;
    /** @var array<string,list<array>> */
    private array $kolonOnbellek = [];
    private ?string $bagOnbellek = null;   // Faz 2: palet detay bağ kolonu (bağlantı başına bir kez çözülür)
    /** @var array{guvenli:bool,neden:string,yordamlar:list<string>}|null yordam güvenlik denetimi (bağlantı başına bir kez) */
    private ?array $yordamDenetim = null;

    /** @param array<string,string> $ayar sebo_ayar_yukle() çıktısı */
    public function __construct(#[\SensitiveParameter] private readonly array $ayar) {}

    public static function surucuVar(): bool
    {
        return extension_loaded('pdo_firebird') && in_array('firebird', PDO::getAvailableDrivers(), true);
    }

    /** Bağlantıyı bırakır; bir sonraki okuma yeni bağlantı (yeni anlık görüntü) açar. Önbellekler (kolon, bağ kolonu) şema bilgisidir, kalır. */
    public function tazele(): void
    {
        $this->pdo = null;
    }

    private function pdo(): PDO
    {
        if ($this->pdo !== null) return $this->pdo;
        if (!self::surucuVar()) {
            throw new SeboHata(SeboHata::SURUCU, 'pdo_firebird eklentisi yüklü değil (PHP: php-interbase / php_pdo_firebird.dll + fbclient).');
        }
        $secenek = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_CASE               => PDO::CASE_UPPER,
        ];
        // PHP ≥ 8.4: sürücü düzeyinde READ ONLY + READ COMMITTED transaction (8.3'te bu sabitler yok).
        if (defined('Pdo\\Firebird::WRITABLE_TRANSACTION')) {
            $secenek[constant('Pdo\\Firebird::WRITABLE_TRANSACTION')] = false;
            if (defined('Pdo\\Firebird::TRANSACTION_ISOLATION_LEVEL') && defined('Pdo\\Firebird::READ_COMMITTED')) {
                $secenek[constant('Pdo\\Firebird::TRANSACTION_ISOLATION_LEVEL')] = constant('Pdo\\Firebird::READ_COMMITTED');
            }
            $this->surucuSaltOkunur = true;
        }
        try {
            $p = new PDO(sebo_dsn($this->ayar), $this->ayar['user'], $this->ayar['pass'], $secenek);
            $p->setAttribute(PDO::FB_ATTR_DATE_FORMAT, '%Y-%m-%d');
            $p->setAttribute(PDO::FB_ATTR_TIME_FORMAT, '%H:%M:%S');
            $p->setAttribute(PDO::FB_ATTR_TIMESTAMP_FORMAT, '%Y-%m-%d %H:%M:%S');
        } catch (PDOException $e) {
            throw sebo_pdo_hatasi($e, $this->ayar, 'baglanti');
        }
        return $this->pdo = $p;
    }

    /** Tek okuma kapısı: bekçi + parametreli SELECT. @return list<array<string,mixed>> */
    private function sec(string $sql, array $param = []): array
    {
        $kaynak = (string)($this->ayar['kaynak_charset'] ?? '');
        return array_map(static fn(array $r): array => sebo_satir_utf8($r, $kaynak), $this->secHam($sql, $param));
    }

    /** Bekçili TEK sorgu kapısı; metin çevirisi yapmaz (sec() ve hata-toleranslı NOTLAR okuması kullanır). */
    private function secHam(string $sql, array $param = []): array
    {
        SeboSqlBekcisi::dogrula($sql);
        try {
            $st = $this->pdo()->prepare($sql);
            $st->execute(array_values($param));
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            $st->closeCursor();
        } catch (PDOException $e) {
            throw sebo_pdo_hatasi($e, $this->ayar, 'sorgu');
        }
        return $rows;
    }

    private static function tabloAdi(string $t): string
    {
        $t = strtoupper($t);
        if (!sebo_tanimlayici_gecerli($t) || !in_array($t, SEBO_OKUNABILIR_TABLOLAR, true)) {
            throw new SeboHata(SeboHata::BEKCI, 'Okuma sözleşmesinde olmayan tablo: ' . $t);
        }
        return $t;
    }

    public function baglantiBilgisi(): array
    {
        $r = $this->sec("SELECT TRIM(RDB\$CHARACTER_SET_NAME) AS DB_CHARSET, RDB\$GET_CONTEXT('SYSTEM', 'ENGINE_VERSION') AS MOTOR FROM RDB\$DATABASE")[0] ?? [];
        return [
            'motor_surumu'        => (string)($r['MOTOR'] ?? ''),
            'db_karakter_seti'    => (string)($r['DB_CHARSET'] ?? ''),
            'baglanti_charset'    => (string)$this->ayar['charset'],
            'kaynak_charset'      => (string)($this->ayar['kaynak_charset'] ?? ''),
            'surucu_salt_okunur'  => $this->surucuSaltOkunur,
            'php'                 => PHP_VERSION,
        ];
    }

    public function tabloKolonlari(string $tablo): array
    {
        $t = self::tabloAdi($tablo);
        if (isset($this->kolonOnbellek[$t])) return $this->kolonOnbellek[$t];
        $rows = $this->sec(
            'SELECT TRIM(RF.RDB$FIELD_NAME) AS AD, F.RDB$FIELD_TYPE AS FT, F.RDB$FIELD_SUB_TYPE AS ST, F.RDB$FIELD_LENGTH AS UZ,'
            . ' F.RDB$CHARACTER_LENGTH AS KUZ, F.RDB$FIELD_SCALE AS SC, F.RDB$FIELD_PRECISION AS PR, TRIM(CS.RDB$CHARACTER_SET_NAME) AS CS,'
            . ' COALESCE(RF.RDB$NULL_FLAG, F.RDB$NULL_FLAG, 0) AS NN'
            . ' FROM RDB$RELATION_FIELDS RF JOIN RDB$FIELDS F ON F.RDB$FIELD_NAME = RF.RDB$FIELD_SOURCE'
            . ' LEFT JOIN RDB$CHARACTER_SETS CS ON CS.RDB$CHARACTER_SET_ID = F.RDB$CHARACTER_SET_ID'
            . ' WHERE RF.RDB$RELATION_NAME = ? ORDER BY RF.RDB$FIELD_POSITION',
            [$t]
        );
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'ad'           => (string)$r['AD'],
                'tip'          => sebo_fb_tip_adi((int)$r['FT'], (int)($r['ST'] ?? 0), (int)($r['SC'] ?? 0), (int)($r['PR'] ?? 0), (int)($r['KUZ'] ?? $r['UZ'] ?? 0)),
                'charset'      => ($r['CS'] ?? null) !== null && $r['CS'] !== '' ? (string)$r['CS'] : null,
                'bos_olabilir' => (int)$r['NN'] === 0,
            ];
        }
        return $this->kolonOnbellek[$t] = $out;
    }

    public function tabloTetikleyicileri(string $tablo): array
    {
        $t = self::tabloAdi($tablo);
        $rows = $this->sec(
            'SELECT TRIM(RDB$TRIGGER_NAME) AS AD, RDB$TRIGGER_TYPE AS TIP, COALESCE(RDB$TRIGGER_INACTIVE, 0) AS PASIF'
            . ' FROM RDB$TRIGGERS WHERE RDB$RELATION_NAME = ? AND COALESCE(RDB$SYSTEM_FLAG, 0) = 0 ORDER BY RDB$TRIGGER_SEQUENCE, RDB$TRIGGER_NAME',
            [$t]
        );
        return array_map(static fn(array $r): array => [
            'ad' => (string)$r['AD'], 'tip' => sebo_fb_tetik_tipi((int)$r['TIP']), 'aktif' => (int)$r['PASIF'] === 0,
        ], $rows);
    }

    public function yabanciAnahtarKolonu(string $cocuk, string $ebeveyn): ?string
    {
        $c = self::tabloAdi($cocuk);
        $e = self::tabloAdi($ebeveyn);
        $rows = $this->sec(
            'SELECT TRIM(RC.RDB$CONSTRAINT_NAME) AS KISIT, TRIM(SEG.RDB$FIELD_NAME) AS KOLON'
            . ' FROM RDB$RELATION_CONSTRAINTS RC'
            . ' JOIN RDB$REF_CONSTRAINTS RFC ON RFC.RDB$CONSTRAINT_NAME = RC.RDB$CONSTRAINT_NAME'
            . ' JOIN RDB$RELATION_CONSTRAINTS RC2 ON RC2.RDB$CONSTRAINT_NAME = RFC.RDB$CONST_NAME_UQ'
            . ' JOIN RDB$INDEX_SEGMENTS SEG ON SEG.RDB$INDEX_NAME = RC.RDB$INDEX_NAME'
            . " WHERE RC.RDB\$CONSTRAINT_TYPE = 'FOREIGN KEY' AND RC.RDB\$RELATION_NAME = ? AND RC2.RDB\$RELATION_NAME = ?",
            [$c, $e]
        );
        $kisitlar = [];
        foreach ($rows as $r) $kisitlar[(string)$r['KISIT']][] = (string)$r['KOLON'];
        if (count($kisitlar) !== 1) return null;           // hiç yok ya da birden çok FK → tahmin etme
        $kolonlar = array_values($kisitlar)[0];
        return count($kolonlar) === 1 ? $kolonlar[0] : null; // çok kolonlu FK → belirsiz
    }

    /** Başlık/detay için açık kolon listesi (ikili BLOB'lar dışarıda; adları geri döner). */
    private function secimListesi(string $tablo, array &$atlanan): string
    {
        $kolonlar = $this->tabloKolonlari($tablo);
        if (!$kolonlar) throw new SeboHata(SeboHata::SEMA, "SEBO'da $tablo tablosu bulunamadı.");
        $sec = [];
        foreach ($kolonlar as $k) {
            if (!sebo_tanimlayici_gecerli($k['ad'])) { $atlanan[] = $k['ad']; continue; }
            if ($k['tip'] === 'BLOB') { $atlanan[] = $k['ad']; continue; } // ikili BLOB: metne çevrilmez
            $sec[] = $k['ad'];
        }
        return implode(', ', $sec);
    }

    private function kolonVar(string $tablo, string $kolon): bool
    {
        foreach ($this->tabloKolonlari($tablo) as $k) if ($k['ad'] === $kolon) return true;
        return false;
    }

    public function paletFisleri(string $belgeNo): array
    {
        if (!$this->kolonVar('IHRACATPALET', 'BELGE_NO')) throw new SeboHata(SeboHata::SEMA, 'IHRACATPALET.BELGE_NO kolonu yok.');
        $atlanan = [];
        $liste = $this->secimListesi('IHRACATPALET', $atlanan);
        $sirala = $this->kolonVar('IHRACATPALET', 'REF') ? ' ORDER BY REF' : '';
        return $this->sec("SELECT $liste FROM IHRACATPALET WHERE BELGE_NO = ?$sirala", [$belgeNo]);
    }

    public function paletFisiDetaylari(string $bagKolon, string $baslikRef): array
    {
        $bag = strtoupper($bagKolon);
        if (!sebo_tanimlayici_gecerli($bag) || !$this->kolonVar('IHRACATPALETDETAY', $bag)) {
            throw new SeboHata(SeboHata::SEMA, "IHRACATPALETDETAY.$bag kolonu yok.");
        }
        $atlanan = [];
        $liste = $this->secimListesi('IHRACATPALETDETAY', $atlanan);
        $sirala = $this->kolonVar('IHRACATPALETDETAY', 'REF') ? ' ORDER BY REF' : '';
        return $this->sec("SELECT $liste FROM IHRACATPALETDETAY WHERE $bag = ?$sirala", [$baslikRef]);
    }

    public function satirSay(string $tablo, string $kolon, string $deger): int
    {
        $t = self::tabloAdi($tablo);
        $k = strtoupper($kolon);
        if (!sebo_tanimlayici_gecerli($k) || !$this->kolonVar($t, $k)) throw new SeboHata(SeboHata::SEMA, "$t.$k kolonu yok.");
        $r = $this->sec("SELECT COUNT(*) AS N FROM $t WHERE $k = ?", [$deger]);
        return (int)($r[0]['N'] ?? 0);
    }
    /** Cari kartında şehir / ülke metnini taşıyabilecek kolonlar (öncelik sırasıyla). */
    private const CARI_YER_KOLONLARI = ['SEHIR' => ['SEHIR', 'SEHIR_ADI', 'IL', 'IL_ADI'], 'ULKE' => ['ULKE', 'ULKE_ADI'], 'ILCE' => ['ILCE', 'ILCE_ADI']];

    public function kartHam(string $tur): array
    {
        $sql = match ($tur) {
            'cari'      => 'SELECT REF, KODU, UNVANI AS ADI, TIP_REF, PASIF, GRUP_KODU, OZEL_KODU FROM CARIKART ORDER BY REF',
            'stok'      => 'SELECT REF, KODU, ADI, TIP_REF, PASIF, GRUP_KODU, YABANCI_ADI FROM STOKKART ORDER BY REF',
            'ambalaj'   => 'SELECT REF, ADI, AGIRLIK, STOK_REF, PASIF, GRUP_KODU, YABANCI_ADI FROM AMBALAJTANIM ORDER BY REF',
            'palet'     => 'SELECT REF, ADI, AGIRLIK, STOK_REF, PASIF, GRUP_KODU, YABANCI_ADI FROM PALETTANIM ORDER BY REF',
            'sube'      => 'SELECT REF, ADI FROM SUBELER ORDER BY REF',
            'depo'      => 'SELECT REF, ADI FROM DEPOLAR ORDER BY REF',
            // SEBO kullanıcı tablosu bu veritabanında yok: kullanıcı adları değişiklik günlüğünden + palet fişlerinden toplanır.
            'kullanici' => null,
            default     => throw new SeboHata(SeboHata::BEKCI, 'Bilinmeyen kart türü: ' . $tur),
        };
        // Kart eşitleme alanları (ajan 1.19.0). Okunamazsa (kolon yok / bozuk metin) kart listesi eskisi gibi, bu alanlar olmadan gelir.
        $ek = ['cari' => ', VTCK_NO, VERGI_DAIRESI, GSM, E_POSTA, ADRES1, ADRES2', 'stok' => ', GTIP_NO, KDV_ORANI, BIRIM_REF'][$tur] ?? '';
        if ($ek !== '') {
            // 1.30.0: Şehir / Ülke; 1.31.0: İlçe. Kolon adı SEBO sürümüne göre değişebilir: tabloda bulunan ilk aday okunur, yoksa alan hiç gönderilmez.
            if ($tur === 'cari') {
                try {
                    foreach (self::CARI_YER_KOLONLARI as $ad => $adaylar) {
                        foreach ($adaylar as $k) if ($this->kolonVar('CARIKART', $k)) { $yer = ($yer ?? '') . ", $k AS $ad"; break; }
                    }
                    if (isset($yer)) return $this->sec(str_replace(' FROM ', $ek . $yer . ' FROM ', (string)$sql));
                } catch (SeboHata $e) {
                    if (in_array($e->kategori, [SeboHata::BAGLANTI, SeboHata::SURUCU], true)) throw $e;
                }
            }
            try {
                return $this->sec(str_replace(' FROM ', $ek . ' FROM ', (string)$sql));
            } catch (SeboHata $e) {
                if (in_array($e->kategori, [SeboHata::BAGLANTI, SeboHata::SURUCU], true)) throw $e;
            }
        }
        if ($sql !== null) return $this->sec($sql);
        $ad = [];
        foreach (['SELECT USER_NAME, COUNT(*) AS SAY FROM GUNCE GROUP BY USER_NAME', 'SELECT USER_NAME, COUNT(*) AS SAY FROM IHRACATPALET GROUP BY USER_NAME'] as $q) {
            foreach ($this->sec($q) as $r) {
                $u = trim((string)($r['USER_NAME'] ?? ''));
                if ($u !== '') $ad[$u] = ($ad[$u] ?? 0) + (int)$r['SAY'];
            }
        }
        ksort($ad);
        $o = [];
        foreach ($ad as $u => $say) $o[] = ['USER_NAME' => $u, 'SAY' => $say];
        return $o;
    }

    public function kullanimHam(): array
    {
        $bag = sebo_palet_detay_bag($this, (string)($this->ayar['palet_detay_bag'] ?? ''))['kolon'];   // doğrulanmış tanımlayıcı
        $baslik = [
            ['cari', 'musteri', 'CARI_REF'], ['palet', 'palet_fisi', 'PALET_REF'], ['sube', 'palet_fisi', 'SUBE_REF'], ['kullanici', 'palet_fisi', 'USER_NAME'],
        ];
        $detay = [['cari', 'mustahsil', 'CARI_REF'], ['stok', 'palet_fisi', 'STOK_REF'], ['ambalaj', 'palet_fisi', 'AMBALAJ_REF']];
        $o = [];
        foreach ($baslik as [$tur, $rol, $kolon]) {
            foreach ($this->sec("SELECT $kolon AS REF, COUNT(*) AS SAY, MAX(TARIH) AS SON FROM IHRACATPALET GROUP BY $kolon") as $r) {
                $o[] = ['TUR' => $tur, 'ROL' => $rol] + $r;
            }
        }
        foreach ($detay as [$tur, $rol, $kolon]) {
            foreach ($this->sec("SELECT D.$kolon AS REF, COUNT(*) AS SAY, MAX(H.TARIH) AS SON FROM IHRACATPALETDETAY D JOIN IHRACATPALET H ON H.REF = D.$bag GROUP BY D.$kolon") as $r) {
                $o[] = ['TUR' => $tur, 'ROL' => $rol] + $r;
            }
        }
        return $o;
    }

    // --- Faz 2: palet fişi aynası ---------------------------------------------------------------

    /** @param list<mixed> $refler → doğrulanmış pozitif tam sayılar (en çok 500; Firebird parametre sınırı altında) */
    private static function refListesi(array $refler): array
    {
        $o = [];
        foreach ($refler as $r) {
            if (is_int($r) || (is_string($r) && ctype_digit($r))) { $r = (int)$r; if ($r > 0) $o[$r] = $r; }
        }
        if (count($o) > 500) throw new SeboHata(SeboHata::BEKCI, 'Tek sorguda en çok 500 REF.');
        return array_values($o);
    }

    public function gunceSonRef(): int
    {
        return (int)($this->sec('SELECT MAX(REF) AS M FROM GUNCE')[0]['M'] ?? 0);
    }

    public function paletGunce(int $sonra, int $limit): array
    {
        $limit = max(1, min(5000, $limit));
        return $this->sec("SELECT FIRST $limit REF, BELGE_REF, USER_ACT FROM GUNCE WHERE BELGE_TIPI = 'PF' AND REF > ? ORDER BY REF", [max(0, $sonra)]);
    }

    public function paletBasliklarAralik(int $sonra, int $limit): array
    {
        $limit = max(1, min(5000, $limit));
        return $this->sec('SELECT FIRST ' . $limit . ' ' . SEBO_PALET_BASLIK_KOLON . ' FROM IHRACATPALET WHERE REF > ? ORDER BY REF', [max(0, $sonra)]);
    }

    public function paletBasliklarRef(array $refler): array
    {
        $r = self::refListesi($refler);
        if (!$r) return [];
        return $this->sec('SELECT ' . SEBO_PALET_BASLIK_KOLON . ' FROM IHRACATPALET WHERE REF IN (' . implode(',', array_fill(0, count($r), '?')) . ') ORDER BY REF', $r);
    }

    public function paletDetaylar(array $belgeRefler): array
    {
        $r = self::refListesi($belgeRefler);
        if (!$r) return [];
        $bag = $this->bagOnbellek ??= sebo_palet_detay_bag($this, (string)($this->ayar['palet_detay_bag'] ?? ''))['kolon'];   // doğrulanmış tanımlayıcı
        return $this->sec("SELECT REF, $bag AS BAG, CARI_REF, STOK_REF, AMBALAJ_REF, AMB_DARA, ADET, DARALI, DARA, SAFI FROM IHRACATPALETDETAY WHERE $bag IN ("
            . implode(',', array_fill(0, count($r), '?')) . ") ORDER BY $bag, REF", $r);
    }

    // --- Araç yükleme aynası (Faz 2 deseni; GUNCE 'AY') ------------------------------------------

    public function yuklemeGunce(int $sonra, int $limit): array
    {
        $limit = max(1, min(5000, $limit));
        return $this->sec("SELECT FIRST $limit REF, BELGE_REF, USER_ACT FROM GUNCE WHERE BELGE_TIPI = 'AY' AND REF > ? ORDER BY REF", [max(0, $sonra)]);
    }

    public function yuklemeBasliklarAralik(int $sonra, int $limit): array
    {
        $limit = max(1, min(5000, $limit));
        return $this->yuklemeEkAlanlariEkle($this->sec('SELECT FIRST ' . $limit . ' ' . SEBO_YUKLEME_BASLIK_KOLON . ' FROM IHRACATYUKLEME WHERE REF > ? ORDER BY REF', [max(0, $sonra)]));
    }

    public function yuklemeBasliklarRef(array $refler): array
    {
        $r = self::refListesi($refler);
        if (!$r) return [];
        return $this->yuklemeEkAlanlariEkle($this->sec('SELECT ' . SEBO_YUKLEME_BASLIK_KOLON . ' FROM IHRACATYUKLEME WHERE REF IN (' . implode(',', array_fill(0, count($r), '?')) . ') ORDER BY REF', $r));
    }

    /**
     * Ajan 1.12.0: SOFOR_TEL, SOFOR_NOT, NOTLAR (BLOB) ayrı sorguyla, HATA-TOLERANSLI eklenir (bozuk bayt atlanır, RTF düz metne iner).
     * Önce üçü birden; o düşerse NOTLAR'sız yeniden denenir. Okunamayan alanın ANAHTARI KONMAZ (null değil) → ajan göndermez,
     * site kayıtlı değeri korur. Başlık satırları her durumda döner. @param list<array<string,mixed>> $rows
     */
    private function yuklemeEkAlanlariEkle(array $rows): array
    {
        if (!$rows) return $rows;
        $kaynak = (string)($this->ayar['kaynak_charset'] ?? '');
        $ek = [];
        $tum = array_values(array_unique(array_filter(array_map(static fn(array $b): int => (int)($b['REF'] ?? 0), $rows), static fn(int $r): bool => $r > 0)));
        foreach (array_chunk($tum, 500) as $parca) {
            $yer = implode(',', array_fill(0, count($parca), '?'));
            foreach (['SOFOR_TEL, SOFOR_NOT, NOTLAR', 'SOFOR_TEL, SOFOR_NOT'] as $kolon) {
                try {
                    $oku = [];
                    foreach ($this->secHam("SELECT REF, $kolon FROM IHRACATYUKLEME WHERE REF IN ($yer)", $parca) as $x) {
                        $e = ['SOFOR_TEL' => sebo_not_metni($x['SOFOR_TEL'] ?? null, $kaynak, 40), 'SOFOR_NOT' => sebo_not_metni($x['SOFOR_NOT'] ?? null, $kaynak, 160)];
                        if (array_key_exists('NOTLAR', $x)) $e['NOTLAR'] = sebo_not_metni($x['NOTLAR'], $kaynak);
                        $oku[(int)$x['REF']] = $e;
                    }
                    $ek += $oku;
                    break;
                } catch (Throwable $e) {
                    // bu biçim okunamadı: daha dar sorguyla dene; o da düşerse bu parçanın ek alanları gönderilmez (site eskisini korur)
                }
            }
        }
        foreach ($rows as &$b) $b += $ek[(int)($b['REF'] ?? 0)] ?? [];
        unset($b);
        return $rows;
    }

    public function yuklemeDetaylar(array $belgeRefler): array
    {
        $r = self::refListesi($belgeRefler);
        if (!$r) return [];
        return $this->sec('SELECT ' . SEBO_YUKLEME_DETAY_KOLON . ' FROM IHRACATYUKLEMEDETAY WHERE BELGE_REF IN ('
            . implode(',', array_fill(0, count($r), '?')) . ') ORDER BY BELGE_REF, REF', $r);
    }

    // --- İhracat faturası aynası (aynı desen; GUNCE 'İF') -------------------------------------------

    public function faturaGunce(int $sonra, int $limit): array
    {
        $limit = max(1, min(5000, $limit));
        return $this->sec("SELECT FIRST $limit REF, BELGE_REF, USER_ACT FROM GUNCE WHERE BELGE_TIPI = ? AND REF > ? ORDER BY REF", [SEBO_FATURA_GUNCE_TIPI, max(0, $sonra)]);
    }

    public function faturaBasliklarAralik(int $sonra, int $limit): array
    {
        $limit = max(1, min(5000, $limit));
        return $this->faturaEkAlanlariEkle($this->sec('SELECT FIRST ' . $limit . ' ' . SEBO_FATURA_BASLIK_KOLON . ' FROM IHRACATFATURASI F WHERE F.REF > ? ORDER BY F.REF', [max(0, $sonra)]));
    }

    public function faturaBasliklarRef(array $refler): array
    {
        $r = self::refListesi($refler);
        if (!$r) return [];
        return $this->faturaEkAlanlariEkle($this->sec('SELECT ' . SEBO_FATURA_BASLIK_KOLON . ' FROM IHRACATFATURASI F WHERE F.REF IN (' . implode(',', array_fill(0, count($r), '?')) . ') ORDER BY F.REF', $r));
    }

    /**
     * Ajan 1.30.0: NET_TUTAR, MASRAF_TUTAR, NOTLAR (BLOB) ve satırların PALET_REFLERI'si (BLOB; "tanım;palet|tanım;palet") ayrı
     * sorgularla, HATA-TOLERANSLI eklenir (yuklemeEkAlanlariEkle ile aynı kural): önce hepsi, düşerse NOTLAR'sız. Okunamayan alanın
     * ANAHTARI KONMAZ → ajan göndermez, site kayıtlı değeri korur. PALET_REFLERI anahtarı: [satır REF => metin].
     * @param list<array<string,mixed>> $rows
     */
    private function faturaEkAlanlariEkle(array $rows): array
    {
        if (!$rows) return $rows;
        $kaynak = (string)($this->ayar['kaynak_charset'] ?? '');
        $ek = [];
        $tum = array_values(array_unique(array_filter(array_map(static fn(array $b): int => (int)($b['REF'] ?? 0), $rows), static fn(int $r): bool => $r > 0)));
        foreach (array_chunk($tum, 500) as $parca) {
            $yer = implode(',', array_fill(0, count($parca), '?'));
            foreach (['NET_TUTAR, MASRAF_TUTAR, NOTLAR', 'NET_TUTAR, MASRAF_TUTAR'] as $kolon) {
                try {
                    $oku = [];
                    foreach ($this->secHam("SELECT REF, $kolon FROM IHRACATFATURASI WHERE REF IN ($yer)", $parca) as $x) {
                        $e = ['NET_TUTAR' => $x['NET_TUTAR'] ?? null, 'MASRAF_TUTAR' => $x['MASRAF_TUTAR'] ?? null];
                        if (array_key_exists('NOTLAR', $x)) $e['NOTLAR'] = sebo_not_metni($x['NOTLAR'], $kaynak);
                        $oku[(int)$x['REF']] = $e;
                    }
                    $ek += $oku;
                    break;
                } catch (Throwable $e) {
                    // bu biçim okunamadı: daha dar sorguyla dene
                }
            }
            try {
                $plt = array_fill_keys($parca, []);
                foreach ($this->secHam("SELECT REF, BELGE_REF, PALET_REFLERI FROM IHRACATFATURADETAY WHERE BELGE_REF IN ($yer)", $parca) as $x) {
                    $plt[(int)$x['BELGE_REF']][(int)$x['REF']] = (string)sebo_not_metni($x['PALET_REFLERI'] ?? null, $kaynak, 4000);
                }
                foreach ($plt as $ref => $l) $ek[$ref] = ($ek[$ref] ?? []) + ['PALET_REFLERI' => $l];
            } catch (Throwable $e) {
                // palet bağları okunamadı: anahtar konmaz
            }
        }
        foreach ($rows as &$b) $b += $ek[(int)($b['REF'] ?? 0)] ?? [];
        unset($b);
        return $rows;
    }

    public function faturaDetaylar(array $belgeRefler): array
    {
        $r = self::refListesi($belgeRefler);
        if (!$r) return [];
        return $this->sec('SELECT ' . SEBO_FATURA_DETAY_KOLON . ' FROM IHRACATFATURADETAY WHERE BELGE_REF IN ('
            . implode(',', array_fill(0, count($r), '?')) . ') ORDER BY BELGE_REF, REF', $r);
    }

    public function faturaMaliyetler(array $belgeRefler): array
    {
        $r = self::refListesi($belgeRefler);
        if (!$r) return [];
        return $this->sec('SELECT ' . SEBO_FATURA_MALIYET_KOLON . ' FROM IHRACATFATURAMALIYET WHERE BELGE_REF IN ('
            . implode(',', array_fill(0, count($r), '?')) . ') ORDER BY BELGE_REF, REF', $r);
    }

    // --- Alış faturası aynası (aynı desen; GUNCE 'AF') ---------------------------------------------

    public function alisGunce(int $sonra, int $limit): array
    {
        $limit = max(1, min(5000, $limit));
        return $this->sec("SELECT FIRST $limit REF, BELGE_REF, USER_ACT FROM GUNCE WHERE BELGE_TIPI = ? AND REF > ? ORDER BY REF", [SEBO_ALIS_GUNCE_TIPI, max(0, $sonra)]);
    }

    public function alisBasliklarAralik(int $sonra, int $limit): array
    {
        $limit = max(1, min(5000, $limit));
        return $this->alisEkEkle($this->sec('SELECT FIRST ' . $limit . ' ' . SEBO_ALIS_BASLIK_KOLON . ' FROM ALISFATURASI F WHERE F.REF > ? ORDER BY F.REF', [max(0, $sonra)]), 'ALISFATURASI', SEBO_ALIS_EK_BASLIK);
    }

    public function alisBasliklarRef(array $refler): array
    {
        $r = self::refListesi($refler);
        if (!$r) return [];
        return $this->alisEkEkle($this->sec('SELECT ' . SEBO_ALIS_BASLIK_KOLON . ' FROM ALISFATURASI F WHERE F.REF IN (' . implode(',', array_fill(0, count($r), '?')) . ') ORDER BY F.REF', $r), 'ALISFATURASI', SEBO_ALIS_EK_BASLIK);
    }

    /**
     * Ajan 1.31.0: alış faturasının ek alanlarını ayrı sorguyla, HATA-TOLERANSLI ekler (yuklemeEkAlanlariEkle ile aynı kural): yalnız tabloda
     * bulunan kolonlar okunur; sorgu düşerse NOTLAR'sız yeniden denenir. Okunamayan alanın ANAHTARI KONMAZ → ajan göndermez, site kayıtlı değeri
     * korur. Boş metin '' ve boş sayı 0 olarak döner ("okundu, boş" ile "okunamadı" karışmasın diye).
     * @param list<array<string,mixed>> $rows @param array<string,array{0:list<string>,1:int}> $alanlar
     */
    private function alisEkEkle(array $rows, string $tablo, array $alanlar): array
    {
        if (!$rows) return $rows;
        $kaynak = (string)($this->ayar['kaynak_charset'] ?? '');
        $sec = [];
        try {
            foreach ($alanlar as $ad => [$adaylar]) foreach ($adaylar as $k) if ($this->kolonVar($tablo, $k)) { $sec[$ad] = $k === $ad ? $k : "$k AS $ad"; break; }
        } catch (Throwable $e) {
            return $rows;   // kolon listesi okunamadı: faturalar ek alansız gider
        }
        if (!$sec) return $rows;
        $ek = [];
        $tum = array_values(array_unique(array_filter(array_map(static fn(array $b): int => (int)($b['REF'] ?? 0), $rows), static fn(int $r): bool => $r > 0)));
        foreach (array_chunk($tum, 500) as $parca) {
            $yer = implode(',', array_fill(0, count($parca), '?'));
            foreach (isset($sec['NOTLAR']) ? [$sec, array_diff_key($sec, ['NOTLAR' => 1])] : [$sec] as $s) {
                if (!$s) continue;
                try {
                    $oku = [];
                    foreach ($this->secHam('SELECT REF, ' . implode(', ', $s) . " FROM $tablo WHERE REF IN ($yer)", $parca) as $x) {
                        $e = [];
                        foreach (array_keys($s) as $ad) $e[$ad] = $alanlar[$ad][1] === 0 ? ($x[$ad] ?? 0) : (string)sebo_not_metni(isset($x[$ad]) && is_scalar($x[$ad]) ? (string)$x[$ad] : ($x[$ad] ?? null), $kaynak, $alanlar[$ad][1]);
                        $oku[(int)$x['REF']] = $e;
                    }
                    $ek += $oku;
                    break;
                } catch (Throwable $e) {
                    // bu biçim okunamadı: daha dar sorguyla dene; o da düşerse bu parçanın ek alanları gönderilmez
                }
            }
        }
        foreach ($rows as &$b) $b += $ek[(int)($b['REF'] ?? 0)] ?? [];
        unset($b);
        return $rows;
    }

    /**
     * Alış faturası tablolarında bulunup okunmayan kolonların ADLARI (veri değil): eksik kalan alanın SEBO'daki adı buradan öğrenilir
     * (sitede SEBO Eşleme › Köprü › "Okunmayan alanlar"). Başa ödeme / eşleştirme adı taşıyan TABLOLARIN adları eklenir (1.32.0). Okunamazsa boş.
     */
    public function alisOkunmayanKolonlar(): string
    {
        $o = [];
        try {
            foreach (['ALISFATURASI' => [SEBO_ALIS_BASLIK_KOLON, SEBO_ALIS_EK_BASLIK], 'ALISFATURADETAY' => [SEBO_ALIS_DETAY_KOLON, SEBO_ALIS_EK_DETAY]] as $t => [$sabit, $ek]) {
                preg_match_all('/\b[A-Z][A-Z0-9_]*\b/', $sabit, $m);
                $bilinen = array_merge($m[0], ['SOFOR_TC'], ...array_map(static fn(array $a): array => $a[0], array_values($ek)));
                $o[] = $t . ': ' . (implode(', ', array_values(array_diff(array_column($this->tabloKolonlari($t), 'ad'), $bilinen))) ?: '-');
            }
        } catch (Throwable $e) {
            return '';
        }
        try {
            $ad = array_map(static fn(array $r): string => trim((string)$r['AD']), $this->sec('SELECT RDB$RELATION_NAME AS AD FROM RDB$RELATIONS WHERE RDB$SYSTEM_FLAG = 0'));
            $ad = array_values(array_filter($ad, static fn(string $t): bool => (bool)preg_match('/ODEME|TAHSIL|TEDIYE|KAPA|ESLES|ILGI/', $t)));
            if ($ad) array_unshift($o, 'ODEME TABLOLARI: ' . implode(', ', array_slice($ad, 0, 20)));
        } catch (Throwable $e) {
            // tablo adları okunamadı: yalnız kolon adları gider
        }
        return implode(' | ', $o);
    }

    public function alisDetaylar(array $belgeRefler): array
    {
        $r = self::refListesi($belgeRefler);
        if (!$r) return [];
        return $this->alisEkEkle($this->sec('SELECT ' . SEBO_ALIS_DETAY_KOLON . ' FROM ALISFATURADETAY D WHERE D.BELGE_REF IN ('
            . implode(',', array_fill(0, count($r), '?')) . ') ORDER BY D.BELGE_REF, D.REF', $r), 'ALISFATURADETAY', SEBO_ALIS_EK_DETAY);
    }

    // --- Stok giriş fişi aynası (alış faturasıyla aynı kolonlar; GUNCE 'SG') ----------------------------

    public function stokGirisGunce(int $sonra, int $limit): array
    {
        $limit = max(1, min(5000, $limit));
        return $this->sec("SELECT FIRST $limit REF, BELGE_REF, USER_ACT FROM GUNCE WHERE BELGE_TIPI = ? AND REF > ? ORDER BY REF", [SEBO_STOK_GIRIS_GUNCE_TIPI, max(0, $sonra)]);
    }

    public function stokGirisBasliklarAralik(int $sonra, int $limit): array
    {
        $limit = max(1, min(5000, $limit));
        return $this->sec('SELECT FIRST ' . $limit . ' ' . SEBO_ALIS_BASLIK_KOLON . ' FROM STOKGIRISFISI F WHERE F.REF > ? ORDER BY F.REF', [max(0, $sonra)]);
    }

    public function stokGirisBasliklarRef(array $refler): array
    {
        $r = self::refListesi($refler);
        if (!$r) return [];
        return $this->sec('SELECT ' . SEBO_ALIS_BASLIK_KOLON . ' FROM STOKGIRISFISI F WHERE F.REF IN (' . implode(',', array_fill(0, count($r), '?')) . ') ORDER BY F.REF', $r);
    }

    public function stokGirisDetaylar(array $belgeRefler): array
    {
        $r = self::refListesi($belgeRefler);
        if (!$r) return [];
        return $this->sec('SELECT ' . SEBO_ALIS_DETAY_KOLON . ' FROM STOKGIRISFISIDETAY D WHERE D.BELGE_REF IN ('
            . implode(',', array_fill(0, count($r), '?')) . ') ORDER BY D.BELGE_REF, D.REF', $r);
    }

    // --- Satış faturası aynası (alış faturasıyla aynı kolonlar; GUNCE 'SF') -----------------------------

    public function satisGunce(int $sonra, int $limit): array
    {
        $limit = max(1, min(5000, $limit));
        return $this->sec("SELECT FIRST $limit REF, BELGE_REF, USER_ACT FROM GUNCE WHERE BELGE_TIPI = ? AND REF > ? ORDER BY REF", [SEBO_SATIS_GUNCE_TIPI, max(0, $sonra)]);
    }

    public function satisBasliklarAralik(int $sonra, int $limit): array
    {
        $limit = max(1, min(5000, $limit));
        return $this->alisEkEkle($this->sec('SELECT FIRST ' . $limit . ' ' . SEBO_ALIS_BASLIK_KOLON . ' FROM SATISFATURASI F WHERE F.REF > ? ORDER BY F.REF', [max(0, $sonra)]), 'SATISFATURASI', SEBO_ALIS_EK_BASLIK);
    }

    public function satisBasliklarRef(array $refler): array
    {
        $r = self::refListesi($refler);
        if (!$r) return [];
        return $this->alisEkEkle($this->sec('SELECT ' . SEBO_ALIS_BASLIK_KOLON . ' FROM SATISFATURASI F WHERE F.REF IN (' . implode(',', array_fill(0, count($r), '?')) . ') ORDER BY F.REF', $r), 'SATISFATURASI', SEBO_ALIS_EK_BASLIK);
    }

    public function satisDetaylar(array $belgeRefler): array
    {
        $r = self::refListesi($belgeRefler);
        if (!$r) return [];
        return $this->alisEkEkle($this->sec('SELECT ' . SEBO_ALIS_DETAY_KOLON . ' FROM SATISFATURADETAY D WHERE D.BELGE_REF IN ('
            . implode(',', array_fill(0, count($r), '?')) . ') ORDER BY D.BELGE_REF, D.REF', $r), 'SATISFATURADETAY', SEBO_ALIS_EK_DETAY);
    }

    // --- Ek aynalar (çek, dövizli fiş, stok dönüşüm, transfer; imza + tam okuma) ------------------------

    public function ekAynaImza(string $modul): string
    {
        $tanim = SEBO_EK_AYNA_IMZA[$modul] ?? throw new SeboHata(SeboHata::BEKCI, 'Bilinmeyen ek ayna modülü: ' . $modul);
        $parca = [];
        foreach ($tanim as $t) {
            if (count($t) === 1) {   // GUNCE tipleri
                $tipler = $t;
                $parca[] = $this->sec('SELECT COUNT(*) AS N, MAX(REF) AS M FROM GUNCE WHERE BELGE_TIPI IN (' . implode(', ', array_fill(0, count($tipler), '?')) . ')', $tipler)[0] ?? [];
                continue;
            }
            $tablo = self::tabloAdi($t[0]);
            $parca[] = $this->sec("SELECT COUNT(*) AS N, MAX(REF) AS M, {$t[1]} FROM $tablo")[0] ?? [];
        }
        // Sayısal değerler biçimden bağımsız olsun (sürücü '12.5000' ya da 12.5 döndürebilir).
        $norm = array_map(static fn(array $r): array => array_map(static fn($v) => is_numeric($v) ? rtrim(rtrim(number_format((float)$v, 4, '.', ''), '0'), '.') : (string)$v, array_values($r)), $parca);
        return sha1($modul . '|' . json_encode($norm));
    }

    public function ekAynaSatirlar(string $kume, int $sonra, int $limit): array
    {
        [$tablo, $kolon] = SEBO_EK_AYNA_SQL[$kume] ?? throw new SeboHata(SeboHata::BEKCI, 'Bilinmeyen ek ayna kümesi: ' . $kume);
        $tablo = self::tabloAdi($tablo);
        $limit = max(1, min(5000, $limit));
        return $this->sec("SELECT FIRST $limit $kolon FROM $tablo X WHERE X.REF > ? ORDER BY X.REF", [max(0, $sonra)]);
    }

    public function transferOku(int $ref): ?array
    {
        [, $kolon] = SEBO_EK_AYNA_SQL['transfer'];
        $b = $this->sec("SELECT $kolon FROM TRANSFERFISI X WHERE X.REF = ?", [$ref])[0] ?? null;
        if ($b === null) return null;
        [, $kolon] = SEBO_EK_AYNA_SQL['transfer_detay'];
        return ['baslik' => $b, 'satirlar' => $this->sec("SELECT $kolon FROM TRANSFERFISIDETAY X WHERE X.BELGE_REF = ? ORDER BY X.SATIR_NO, X.REF", [$ref])];
    }

    public function dovizliOku(int $ref): ?array
    {
        [, $kolon] = SEBO_EK_AYNA_SQL['dovizli_fis'];
        return $this->sec("SELECT $kolon FROM DOVIZLIFISHAREKET X WHERE X.REF = ?", [$ref])[0] ?? null;
    }

    public function cekDekontOku(int $ref): ?array
    {
        [, $kolon] = SEBO_EK_AYNA_SQL['cek'];
        $b = $this->sec("SELECT $kolon FROM CEKDEKONT X WHERE X.REF = ?", [$ref])[0] ?? null;
        if ($b === null) return null;
        [, $kolon] = SEBO_EK_AYNA_SQL['cek_hareket'];
        return ['baslik' => $b, 'satirlar' => $this->sec("SELECT $kolon FROM CEKDEKONTDETAY X WHERE X.BELGE_REF = ? ORDER BY X.REF", [$ref])];
    }

    public function cariDekontOku(int $ref): ?array
    {
        [, $kolon] = SEBO_EK_AYNA_SQL['cari_dekont'];
        $b = $this->sec("SELECT $kolon FROM CARIDEKONT X WHERE X.REF = ?", [$ref])[0] ?? null;
        if ($b === null) return null;
        [, $kolon] = SEBO_EK_AYNA_SQL['cari_dekont_detay'];
        return ['baslik' => $b, 'satirlar' => $this->sec("SELECT $kolon FROM CARIDEKONTDETAY X WHERE X.BELGE_REF = ? ORDER BY X.SATIR_NO, X.REF", [$ref])];
    }

    // --- Kasa fişi aynası (KASAHAREKET; GUNCE 'KF') ------------------------------------------------------

    public function kasaGunce(int $sonra, int $limit): array
    {
        $limit = max(1, min(5000, $limit));
        return $this->sec("SELECT FIRST $limit REF, BELGE_REF, USER_ACT FROM GUNCE WHERE BELGE_TIPI = ? AND REF > ? ORDER BY REF", [SEBO_KASA_GUNCE_TIPI, max(0, $sonra)]);
    }

    public function kasaHareketleriAralik(int $sonra, int $limit): array
    {
        $limit = max(1, min(5000, $limit));
        return $this->sec('SELECT FIRST ' . $limit . ' ' . SEBO_KASA_KOLON . ' FROM KASAHAREKET K WHERE K.REF > ? ORDER BY K.REF', [max(0, $sonra)]);
    }

    public function kasaHareketleriRef(array $refler): array
    {
        $r = self::refListesi($refler);
        if (!$r) return [];
        return $this->sec('SELECT ' . SEBO_KASA_KOLON . ' FROM KASAHAREKET K WHERE K.REF IN (' . implode(',', array_fill(0, count($r), '?')) . ') ORDER BY K.REF', $r);
    }

    // --- Cari hareketleri aynası (CARIHAREKET; yalnız tam okuma) -----------------------------------------

    public function cariGunceSonRef(): int
    {
        $haric = implode(', ', array_map(static fn(string $t): string => "'$t'", SEBO_CARI_ETKISIZ_GUNCE_TIPLERI));
        return (int)($this->sec("SELECT MAX(REF) AS M FROM GUNCE WHERE BELGE_TIPI NOT IN ($haric)")[0]['M'] ?? 0);
    }

    public function cariHareketleriAralik(int $sonra, int $limit): array
    {
        $limit = max(1, min(5000, $limit));
        return $this->cariIlgiEkle($this->sec('SELECT FIRST ' . $limit . ' ' . SEBO_CARI_HAREKET_KOLON . ' FROM CARIHAREKET C WHERE C.REF > ? ORDER BY C.REF', [max(0, $sonra)]));
    }

    /**
     * Ajan 1.32.0: ödemenin bağlı olduğu belge (ILGI_BT + ILGI_REF; AF = alış faturası). Bağ cari hareketinin kendisinde ya da onu yazan fişte
     * durur (SEBO_CARI_ILGI_KAYNAK). Bulunan bağ yazılır, bağsız satır 0 olur ("okundu, bağlı değil"). HATA-TOLERANSLI: kolon hiçbir tabloda
     * yoksa ya da bir okuma düşerse sayfanın HİÇBİR satırına anahtar konmaz → ajan göndermez, site eksik ödemeyle yanlış Kalan hesaplamaz.
     * @param list<array<string,mixed>> $rows
     */
    private function cariIlgiEkle(array $rows): array
    {
        if (!$rows) return $rows;
        $bag = []; $okunan = 0;
        try {
            foreach (SEBO_CARI_ILGI_KAYNAK as [$tablo, $tip, $alan]) {
                if (!$this->kolonVar($tablo, 'ILGI_BT') || !$this->kolonVar($tablo, 'ILGI_REF')) continue;
                $okunan++;
                $sira = [];   // kaynak REF → satır sıraları
                foreach ($rows as $i => $r) if (($tip === '' || trim((string)($r['BELGE_TIPI'] ?? '')) === $tip) && (int)($r[$alan] ?? 0) > 0) $sira[(int)$r[$alan]][] = $i;
                foreach (array_chunk(array_keys($sira), 500) as $parca) {
                    foreach ($this->sec("SELECT REF, ILGI_BT, ILGI_REF FROM $tablo WHERE ILGI_REF > 0 AND REF IN (" . implode(',', array_fill(0, count($parca), '?')) . ')', $parca) as $x) {
                        $bt = trim((string)$x['ILGI_BT']);
                        foreach ($sira[(int)$x['REF']] ?? [] as $i) if ($bt !== trim((string)($rows[$i]['BELGE_TIPI'] ?? ''))) $bag[$i] ??= [$bt, (int)$x['ILGI_REF']];   // kendi türünü gösteren kayıt bağ değildir
                    }
                }
            }
        } catch (Throwable $e) {
            return $rows;
        }
        if ($okunan === 0) return $rows;
        foreach ($rows as $i => &$r) [$r['ILGI_BT'], $r['ILGI_REF']] = $bag[$i] ?? ['', 0];
        unset($r);
        return $rows;
    }

    // --- Maliyet tanımları aynası -----------------------------------------------------------------

    public function maliyetReceteleri(): array
    {
        return [
            'ambalaj' => $this->sec('SELECT REF, TANIM_REF, STOK_REF, MIKTAR FROM AMBALAJSTOK ORDER BY REF'),
            'palet'   => $this->sec('SELECT REF, TANIM_REF, STOK_REF, MIKTAR FROM PALETSTOK ORDER BY REF'),
        ];
    }

    public function ortakMaliyetTanimlari(): array
    {
        return $this->sec('SELECT REF, ADI, STOK_REF, MIKTAR_YERI, PASIF, GRUP_KODU, YABANCI_ADI FROM ORTAKMALIYETTANIM ORDER BY REF');
    }

    public function maliyetReferanslari(): array
    {
        if (!$this->kolonVar('STOKKART', 'MALIYET_REFERANSI')) return [];
        return $this->sec('SELECT REF, MALIYET_REFERANSI FROM STOKKART ORDER BY REF');
    }

    public function maliyetYordamiDenetle(): array
    {
        if ($this->yordamDenetim !== null) return $this->yordamDenetim;
        $red = fn(string $neden, array $gorulen): array => $this->yordamDenetim = ['guvenli' => false, 'neden' => $neden, 'yordamlar' => array_keys($gorulen)];
        $kuyruk = SEBO_OKUNABILIR_YORDAMLAR;
        $gorulen = [];
        while ($kuyruk) {
            $ad = strtoupper(trim((string)array_shift($kuyruk)));
            if (isset($gorulen[$ad])) continue;
            if (!sebo_tanimlayici_gecerli($ad)) return $red('geçersiz yordam adı', $gorulen);
            $gorulen[$ad] = true;
            if (count($gorulen) > 40) return $red('bağımlılık zinciri çok uzun', $gorulen);
            $r = $this->sec('SELECT RDB$PROCEDURE_SOURCE AS KAYNAK FROM RDB$PROCEDURES WHERE RDB$PROCEDURE_NAME = ?', [$ad]);
            if (!$r) return $red('yordam yok: ' . $ad, $gorulen);
            $kaynak = (string)($r[0]['KAYNAK'] ?? '');
            if (trim($kaynak) === '') return $red('yordam kaynağı okunamadı (gizli): ' . $ad, $gorulen);
            if ($k = sebo_yordam_yazma_sozcugu($kaynak)) return $red($ad . ' yordamında "' . $k . '" var', $gorulen);
            foreach ($this->sec('SELECT DISTINCT RDB$DEPENDED_ON_NAME AS AD FROM RDB$DEPENDENCIES WHERE RDB$DEPENDENT_NAME = ? AND RDB$DEPENDED_ON_TYPE = 5', [$ad]) as $d) {
                $kuyruk[] = (string)$d['AD'];
            }
        }
        return $this->yordamDenetim = ['guvenli' => true, 'neden' => '', 'yordamlar' => array_keys($gorulen)];
    }

    public function maliyetFiyati(int $stokRef, string $tarih): ?float
    {
        $d = $this->maliyetYordamiDenetle();
        if (!$d['guvenli']) throw new SeboHata(SeboHata::BEKCI, 'Maliyet fiyatı yordamı güvenlik denetimini geçmedi: ' . $d['neden']);
        if ($stokRef <= 0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $tarih)) throw new SeboHata(SeboHata::BEKCI, 'Geçersiz maliyet fiyatı isteği.');
        $r = $this->sec('SELECT MALIYETFIYATI FROM MALIYETFIYATIGETIR(?, 0, ?, 0)', [$stokRef, $tarih]);
        $v = $r[0]['MALIYETFIYATI'] ?? null;
        return $v === null || !is_numeric($v) ? null : round((float)$v, 4);
    }
}

/**
 * Yordam kaynağında yazma/yan etki sözcüğü var mı? Yorumlar ve dize sabitleri ayıklanır (içlerindeki sözcük çalışmaz);
 * ayıklanamayan (kapanmamış) yorum/dize kaynağı güvensiz sayılır. @return string bulunan sözcük ('' = temiz)
 */
function sebo_yordam_yazma_sozcugu(string $kaynak): string
{
    $s = preg_replace('~/\*.*?\*/~s', ' ', $kaynak) ?? '';
    if (str_contains($s, '/*')) return 'kapanmamış yorum';
    $s = preg_replace('/--[^\n]*/', ' ', $s) ?? '';
    $s = preg_replace("/'(?:[^']|'')*'/", "''", $s) ?? '';
    if (substr_count($s, "'") % 2 === 1) return 'kapanmamış dize';
    return preg_match(SEBO_YORDAM_YAZMA_DESENI, $s, $m) ? strtoupper((string)preg_replace('/\s+/', ' ', $m[1])) : '';
}

/** RDB$FIELDS tip kodu → okunur ad. */
function sebo_fb_tip_adi(int $tip, int $alt, int $olcek, int $hassas, int $uzunluk): string
{
    if (in_array($tip, [7, 8, 16, 26], true) && ($olcek < 0 || $alt > 0)) {
        return ($alt === 2 ? 'DECIMAL' : 'NUMERIC') . '(' . ($hassas ?: 18) . ',' . (-$olcek) . ')';
    }
    return match ($tip) {
        7 => 'SMALLINT', 8 => 'INTEGER', 16 => 'BIGINT', 26 => 'INT128',
        10 => 'FLOAT', 27 => 'DOUBLE PRECISION', 23 => 'BOOLEAN',
        12 => 'DATE', 13 => 'TIME', 35 => 'TIMESTAMP', 28 => 'TIME WITH TIME ZONE', 29 => 'TIMESTAMP WITH TIME ZONE',
        14 => "CHAR($uzunluk)", 37 => "VARCHAR($uzunluk)",
        261 => $alt === 1 ? 'BLOB SUB_TYPE TEXT' : 'BLOB',
        default => "TIP#$tip",
    };
}

/** RDB$TRIGGER_TYPE → okunur ad (tekli tipler; çoklu olaylı tetikleyiciler kod olarak döner). */
function sebo_fb_tetik_tipi(int $t): string
{
    return match ($t) {
        1 => 'BEFORE INSERT', 2 => 'AFTER INSERT', 3 => 'BEFORE UPDATE', 4 => 'AFTER UPDATE',
        5 => 'BEFORE DELETE', 6 => 'AFTER DELETE',
        default => "COKLU#$t",
    };
}

// ---------------------------------------------------------------------------
// Palet fişi okuma + doğrulama (adaptörden bağımsız; test ikamesi ile de çalışır)
// ---------------------------------------------------------------------------

/**
 * IHRACATPALETDETAY → IHRACATPALET bağ kolonunu çözer. Öncelik: şemadaki tek FK; yoksa ayardaki
 * SEBO_PALET_DETAY_BAG (detayda gerçekten var olmalı); yoksa doğrulanmış sözleşme SEBO_PALET_DETAY_BAG_DOGRULANMIS
 * (kolon tabloda varsa). Hiçbiri yoksa TAHMİN ETMEZ → SeboHata SEMA.
 * @return array{kolon:string,kaynak:string}
 */
function sebo_palet_detay_bag(SeboOkumaAdaptoru $a, string $ayarKolon = ''): array
{
    $fk = $a->yabanciAnahtarKolonu('IHRACATPALETDETAY', 'IHRACATPALET');
    $ayarKolon = strtoupper(trim($ayarKolon));
    if ($fk !== null) {
        if ($ayarKolon !== '' && $ayarKolon !== $fk) {
            throw new SeboHata(SeboHata::SEMA, "SEBO_PALET_DETAY_BAG ($ayarKolon) şemadaki yabancı anahtarla ($fk) çelişiyor.");
        }
        return ['kolon' => $fk, 'kaynak' => 'sema_fk'];
    }
    if ($ayarKolon !== '') {
        $var = false;
        foreach ($a->tabloKolonlari('IHRACATPALETDETAY') as $k) if ($k['ad'] === $ayarKolon) $var = true;
        if (!$var) throw new SeboHata(SeboHata::SEMA, "SEBO_PALET_DETAY_BAG kolonu ($ayarKolon) IHRACATPALETDETAY'da yok.");
        return ['kolon' => $ayarKolon, 'kaynak' => 'ayar'];
    }
    // Doğrulanmış sözleşme (SEBO tetikleyicisinden); yalnız kolon gerçekten varsa kullanılır.
    foreach ($a->tabloKolonlari('IHRACATPALETDETAY') as $k) {
        if ($k['ad'] === SEBO_PALET_DETAY_BAG_DOGRULANMIS) return ['kolon' => SEBO_PALET_DETAY_BAG_DOGRULANMIS, 'kaynak' => 'dogrulanmis_sozlesme'];
    }
    throw new SeboHata(SeboHata::SEMA, 'IHRACATPALETDETAY → IHRACATPALET bağ kolonu şemada tanımlı değil; '
        . '`php scripts/sebo_palet_oku.php --kesif` ile adayları görün ve SEBO_PALET_DETAY_BAG ile açıkça belirtin.');
}

/**
 * Belge numarasıyla palet fişini (başlık + detay) okur.
 * @return array{belge_no:string,bag:array,basliklar:list<array>,detaylar:array<string,list<array>>}
 */
function sebo_palet_fisi_oku(SeboOkumaAdaptoru $a, string $belgeNo, string $ayarBag = ''): array
{
    $belgeNo = trim($belgeNo);
    if ($belgeNo === '' || mb_strlen($belgeNo) > 40) throw new SeboHata(SeboHata::AYAR, 'Belge no geçersiz.');
    $bag = sebo_palet_detay_bag($a, $ayarBag);
    $basliklar = $a->paletFisleri($belgeNo);
    $detaylar = [];
    foreach ($basliklar as $b) {
        if (!array_key_exists('REF', $b)) throw new SeboHata(SeboHata::SEMA, 'IHRACATPALET.REF kolonu yok.');
        $detaylar[(string)$b['REF']] = $a->paletFisiDetaylari($bag['kolon'], (string)$b['REF']);
    }
    return ['belge_no' => $belgeNo, 'bag' => $bag, 'basliklar' => $basliklar, 'detaylar' => $detaylar];
}

/** Sayısal karşılaştırma ("643.00" == 643); sayısal değilse dize eşitliği. */
function sebo_deger_esit(mixed $gercek, mixed $beklenen): bool
{
    if ($gercek === null) return $beklenen === null;
    if (is_numeric($gercek) && is_numeric($beklenen)) return abs((float)$gercek - (float)$beklenen) < 1e-9;
    return trim((string)$gercek) === trim((string)$beklenen);
}

/**
 * Okunan fişi beklenen değerlerle karşılaştırır.
 * $beklenen = ['baslik_ref'=>'12073', 'detaylar'=>['12110'=>['ADET'=>160,'DARALI'=>643,'DARA'=>69,'SAFI'=>574]]]
 * @return list<array{kontrol:string,beklenen:string,gercek:string,ok:bool}>
 */
function sebo_palet_dogrula(array $fis, array $beklenen): array
{
    $sonuc = [];
    $ekle = static function (string $k, mixed $b, mixed $g, bool $ok) use (&$sonuc): void {
        $sonuc[] = ['kontrol' => $k, 'beklenen' => (string)$b, 'gercek' => $g === null ? '(yok)' : (string)$g, 'ok' => $ok];
    };
    $refler = array_map(static fn(array $b): string => (string)($b['REF'] ?? ''), $fis['basliklar']);
    $ekle('baslik_sayisi', 1, count($refler), count($refler) === 1);
    $ekle('baslik_REF', $beklenen['baslik_ref'], implode(',', $refler), $refler === [(string)$beklenen['baslik_ref']]);
    $detaylar = $fis['detaylar'][(string)$beklenen['baslik_ref']] ?? [];
    $beklenenDetay = $beklenen['detaylar'];
    $dRefler = array_map(static fn(array $d): string => (string)($d['REF'] ?? ''), $detaylar);
    $ekle('detay_REF', implode(',', array_keys($beklenenDetay)), implode(',', $dRefler),
        $dRefler === array_map('strval', array_keys($beklenenDetay)));
    foreach ($beklenenDetay as $dref => $alanlar) {
        $satir = null;
        foreach ($detaylar as $d) if ((string)($d['REF'] ?? '') === (string)$dref) $satir = $d;
        foreach ($alanlar as $alan => $deger) {
            $g = $satir[$alan] ?? null;
            $ekle("detay[$dref].$alan", $deger, $g, $satir !== null && sebo_deger_esit($g, $deger));
        }
    }
    return $sonuc;
}
