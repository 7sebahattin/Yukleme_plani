<?php
// =========================================================
// config/puantaj_giris_excel.php — Puantaj Girişi › Kişiler › "Excel'den ekle" (v555)
//
// Kişi listesini .xlsx / .csv dosyasından TOPLU ekler. Önizleme (kaydetmez) ve ekleme iki ayrı eylemdir
// (puantaj_giris_kaydet.php › excel_onizle / excel_ekle); ekleme dosyayı YENİDEN okuyup YENİDEN ayrıştırır
// (sunucuda oturumda/diskte tutulmaz). Güvenlik (Fiş Excel kurallarıyla aynı çizgi):
//   · yüklenen dosya DİSKE KAYDEDİLMEZ — yalnız PHP'nin geçici yükleme dosyasından okunur (move_uploaded_file / file_put_contents YOK)
//   · boyut ≤ 2 MB, en çok 500 veri satırı; xlsx: PK + zip denetimi (makro / dış bağlantı / gömülü nesne / zip bombası RED)
//   · okuma ReadDataOnly, YALNIZ ilk sayfa, satır + sütun süzgeci; formül ASLA hesaplanmaz (önbellek değeri varsa o, yoksa boş sayılır)
//   · serbest metin pg_metin_temizle() (denetim karakteri atılır, kırpılır); "=+-@" ile başlayan metin düz metin kalır
//     (ekranda h() ile, dışa aktarımda metin hücresi / CSV öneki ile korunur)
//   · kişiler yalnız puantaj_giris_kisiler'e eklenir (aktif depo damgası); başka tabloya dokunulmaz
// v620 GÜNCELLEME: «ID» sütunu dolu satır = mevcut kişiyi GÜNCELLER (ID görünür depo kuralındaki bir kişi olmalı; yoksa satır atlanır —
// ASLA yeni kayıt açılmaz), ID boş satır = YENİ kişi (eski kurallar: aynı ad varsa atlanır). Dosyada OLMAYAN sütun değişmez;
// sütun var + hücre boş = o alan temizlenir (Ad Soyad hariç: boşsa satır atlanır); hatalı değer (IBAN/TC/tarih/…) = o alan DEĞİŞMEZ + uyarı.
// Kimlik (tc/dogum_tarihi/cinsiyet/medeni_hal) ve IBAN sütunları yalnız kolon kurulu + izin varsa okunur. Güncelleme listesi:
// pge_guncelleme_listesi_uret (kayıtlı AKTİF kişiler + ID; aynı dosya geri yüklenebilir).
// Saf ayrıştırıcılar DB bilmez → scripts/puantaj_cizelgesi_smoke.php.
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/xlsx_export.php';

const PGE_MAX_BAYT = 2097152;        // 2 MB
const PGE_MAX_SATIR = 500;           // en çok veri satırı
const PGE_ONIZLEME_SATIR = 20;       // önizlemede gösterilen satır
const PGE_MAX_SUTUN = 16;            // yalnız ilk 16 sütun okunur (v620: ID + kimlik sütunları)
const PGE_BASLIK_ARAMA = 5;          // başlık satırı ilk kaç satırda aranır

/** Başlık takma adları (pc_fold + noktalama atılmış). */
function pge_ad_basliklari(): array
{
    return ['ad', 'adi', 'ad soyad', 'adi soyadi', 'ad soyadi', 'adsoyad', 'isim', 'isim soyisim', 'isim soyad', 'adi soyad', 'personel', 'personel adi', 'kisi', 'kisi adi', 'name', 'full name'];
}
function pge_gorev_basliklari(): array
{
    return ['gorev', 'gorevi', 'unvan', 'unvani', 'pozisyon', 'meslek', 'title', 'not', 'aciklama'];
}

/** v562: «bağlı çavuş» sütun başlığı takma adları. */
/** v619: IBAN sütunu başlıkları (katlanmış). */
function pge_iban_basliklari(): array
{
    return ['iban', 'iban no', 'iban numarasi', 'ibanno'];
}

/** v620: ID ve kimlik sütunu başlıkları (katlanmış). */
function pge_id_basliklari(): array
{
    return ['id', 'kisi id', 'sistem id', 'kayit id', 'kisi no', 'sistem no'];
}
function pge_kimlik_basliklari(): array
{
    return [
        'tc' => ['tc', 'tc no', 'tckn', 'tc kimlik', 'tc kimlik no', 'tc kimlik numarasi', 't c kimlik no', 't c', 't c no', 'kimlik no', 'kimlik numarasi', 'tc kimlik nosu'],
        'dogum_tarihi' => ['dogum tarihi', 'dogum', 'dogum t', 'd tarihi', 'dogum tarih', 'birth date', 'date of birth'],
        'cinsiyet' => ['cinsiyet', 'cinsiyeti', 'cins', 'gender'],
        'medeni_hal' => ['medeni hal', 'medeni hali', 'medeni durum', 'medeni durumu', 'medeni'],
    ];
}

function pge_cavus_basliklari(): array
{
    return ['cavus', 'cavusu', 'bagli cavus', 'bagli cavusu', 'cavus adi', 'cavus ad', 'foreman'];
}

/**
 * v562: aktif çavuşlar → [katlanmış ad => id] (YALNIZ OKUNUR). Aynı katlanmış ada iki çavuş varsa o ad belirsizdir → eşleşmez.
 * @return array<string,int>
 */
function pge_cavus_harita(PDO $pdo): array
{
    $h = []; $cift = [];
    foreach (pg_cavuslar_oku($pdo) as $c) {
        if ($c['aktif'] !== 1) continue;
        $k = pc_fold($c['ad']);
        if ($k === '') continue;
        if (isset($h[$k])) $cift[$k] = true; else $h[$k] = $c['id'];
    }
    foreach ($cift as $k => $_) unset($h[$k]);
    return $h;
}

/** Başlık karşılaştırması için katlama: TR duyarsız, noktalama → boşluk, tek boşluk. */
function pge_baslik_kat(string $s): string
{
    $s = pc_fold($s);
    $s = preg_replace('/[^a-z0-9]+/', ' ', $s) ?? '';
    return trim(preg_replace('/\s+/', ' ', $s) ?? '');
}

/** Hücre değerini metne çevirir (formül/başlangıç karakteri DEĞİŞTİRİLMEZ; denetim karakterleri atılır). Skaler değilse ''. */
function pge_hucre_metin($v): string
{
    if (is_bool($v) || !is_scalar($v)) return '';
    if (is_float($v)) $v = (floor($v) === $v && abs($v) < 1e15) ? (string)(int)$v : rtrim(rtrim(sprintf('%.10F', $v), '0'), '.');
    return pg_metin_temizle((string)$v);
}

// ── Dosya doğrulama (PhpSpreadsheet'e girmeden) ─────────────

/**
 * Yüklenen dosyayı doğrular. Test kancası: $yuklemeDenetimi (tmp yolunu alır, gerçek HTTP yüklemesi mi?) — varsayılan is_uploaded_file.
 * @return array{ok:bool,hata?:string,yol?:string,tur?:string,bayt?:int}
 */
function pge_dosya_dogrula(array $dosya, ?callable $yuklemeDenetimi = null): array
{
    $err = (int)($dosya['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err !== UPLOAD_ERR_OK) {
        $m = match ($err) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Dosya çok büyük (en çok 2 MB).',
            UPLOAD_ERR_PARTIAL => 'Dosya yarım yüklendi — yeniden deneyin.',
            UPLOAD_ERR_NO_FILE => 'Dosya seçilmedi.',
            UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE => 'Sunucu dosyayı geçici olarak kaydedemedi.',
            UPLOAD_ERR_EXTENSION => 'Dosya sunucu tarafından engellendi.',
            default => 'Dosya yüklenemedi.',
        };
        return ['ok' => false, 'hata' => $m];
    }
    $tmp = (string)($dosya['tmp_name'] ?? '');
    $denetim = $yuklemeDenetimi ?? 'is_uploaded_file';
    if ($tmp === '' || !is_file($tmp) || !$denetim($tmp)) return ['ok' => false, 'hata' => 'Dosya yükleme isteğiyle gelmedi ya da okunamadı — yeniden yükleyin.'];
    $bayt = (int)@filesize($tmp);
    if ($bayt < 1) return ['ok' => false, 'hata' => 'Dosya boş.'];
    if ($bayt > PGE_MAX_BAYT) return ['ok' => false, 'hata' => 'Dosya çok büyük (en çok 2 MB).'];
    $ext = strtolower(pathinfo((string)($dosya['name'] ?? ''), PATHINFO_EXTENSION));
    if ($ext === 'csv') {
        $bas = (string)@file_get_contents($tmp, false, null, 0, 4096);
        if (str_contains($bas, "\0") || strncmp($bas, "PK\x03\x04", 4) === 0) return ['ok' => false, 'hata' => 'Bu dosya CSV değil. Excel dosyasıysa .xlsx olarak kaydedin.'];
        return ['ok' => true, 'yol' => $tmp, 'tur' => 'csv', 'bayt' => $bayt];
    }
    if ($ext !== 'xlsx') return ['ok' => false, 'hata' => 'Yalnız .xlsx ya da .csv kabul edilir (.xls / .xlsm değil). Excel\'de Farklı Kaydet › Excel Çalışma Kitabı (.xlsx) seçin.'];
    $bas = (string)@file_get_contents($tmp, false, null, 0, 4);
    if (strncmp($bas, "PK\x03\x04", 4) !== 0 || !class_exists('ZipArchive')) return ['ok' => false, 'hata' => 'Geçerli bir Excel (xlsx) dosyası değil.'];
    if (class_exists('finfo')) {
        $mime = (string)(new finfo(FILEINFO_MIME_TYPE))->file($tmp);
        if (!in_array($mime, ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream', 'application/x-zip-compressed'], true)) {
            return ['ok' => false, 'hata' => 'Dosya içeriği Excel (xlsx) ile uyuşmuyor.'];
        }
    }
    $z = new ZipArchive();
    if ($z->open($tmp, ZipArchive::RDONLY) !== true) return ['ok' => false, 'hata' => 'Excel dosyası açılamadı (bozuk olabilir).'];
    $sorun = null;
    if ($z->numFiles > 100) $sorun = 'Excel dosyası beklenmedik sayıda parça içeriyor.';
    else {
        $toplam = 0;
        for ($i = 0; $i < $z->numFiles && $sorun === null; $i++) {
            $st = $z->statIndex($i);
            if ($st === false) { $sorun = 'Excel dosyası okunamadı (bozuk olabilir).'; break; }
            $ad = (string)$st['name'];
            $kucuk = strtolower($ad);
            if (str_contains($ad, '..') || str_starts_with($ad, '/') || str_contains($ad, '\\')) { $sorun = 'Excel dosyası geçersiz parça yolu içeriyor.'; break; }
            if ($kucuk === 'xl/vbaproject.bin' || str_starts_with($kucuk, 'xl/externallinks/') || str_starts_with($kucuk, 'xl/embeddings/') || str_starts_with($kucuk, 'xl/activex/')) {
                $sorun = 'Makro, dış bağlantı ya da gömülü nesne içeren dosya kabul edilmez — değerleri yapıştırıp temiz bir .xlsx olarak kaydedin.'; break;
            }
            $boy = (int)$st['size']; $sik = (int)$st['comp_size'];
            if ($boy > 20 * 1048576) { $sorun = 'Excel dosyasındaki bir parça çok büyük.'; break; }
            if ($sik > 0 && $boy / $sik > 200 && $boy > 1048576) { $sorun = 'Excel dosyası olağandışı sıkıştırılmış (zip bombası şüphesi).'; break; }
            $toplam += $boy;
        }
        if ($sorun === null && $toplam > 50 * 1048576) $sorun = 'Excel dosyası açıldığında çok büyük.';
        if ($sorun === null && ($z->locateName('[Content_Types].xml') === false || $z->locateName('xl/workbook.xml') === false)) $sorun = 'Geçerli bir Excel (xlsx) dosyası değil.';
    }
    $z->close();
    if ($sorun !== null) return ['ok' => false, 'hata' => $sorun];
    return ['ok' => true, 'yol' => $tmp, 'tur' => 'xlsx', 'bayt' => $bayt];
}

// ── Okuma ───────────────────────────────────────────────────

/**
 * CSV içeriğini dizi satırlarına çevirir: UTF-8 (BOM'lu/BOM'suz) ya da Windows-1254; ayraç ; , ya da sekme (ilk dolu satırdan sezilir).
 * Bellekte işlenir (disk yok). Dönüş: list<list<string>> — her satır en çok PGE_MAX_SUTUN hücre; tamamen boş satırlar atılır.
 * @return list<list<string>>
 */
function pge_csv_coz(string $icerik): array
{
    if (strncmp($icerik, "\xEF\xBB\xBF", 3) === 0) $icerik = substr($icerik, 3);
    if (!mb_check_encoding($icerik, 'UTF-8')) $icerik = (string)mb_convert_encoding($icerik, 'UTF-8', 'Windows-1254');
    $ilk = '';
    foreach (preg_split('/\r\n|\r|\n/', $icerik) ?: [] as $satir) { if (trim($satir) !== '') { $ilk = $satir; break; } }
    $ayrac = ';';
    $say = [';' => substr_count($ilk, ';'), ',' => substr_count($ilk, ','), "\t" => substr_count($ilk, "\t")];
    arsort($say);
    if ((int)reset($say) > 0) $ayrac = (string)array_key_first($say);
    $h = fopen('php://memory', 'r+');
    if ($h === false) return [];
    fwrite($h, $icerik);
    rewind($h);
    $out = [];
    $okunan = 0;
    while (($r = fgetcsv($h, 0, $ayrac, '"', '\\')) !== false) {
        if (++$okunan > PGE_MAX_SATIR + PGE_BASLIK_ARAMA + 20) break;   // aşırı büyük dosya: sınır denetimi pge_satirlari_coz'de
        $r = array_slice(array_map(static fn($v) => pge_hucre_metin($v), $r), 0, PGE_MAX_SUTUN);
        if (implode('', $r) === '') continue;
        $out[] = $r;
    }
    fclose($h);
    return $out;
}

/**
 * XLSX'in İLK sayfasını güvenle okur (ReadDataOnly, satır/sütun süzgeci, formül HESAPLANMAZ). Dönüş: list<list<string>>.
 * Hata: ['hata' => mesaj] (satır dizisi yerine).
 * @return array{hata?:string}|list<list<string>>
 */
function pge_xlsx_oku(string $yol): array
{
    xlsx_motor_yukle();
    $lim = ini_get('memory_limit');
    if ($lim !== false && $lim !== '-1' && xlsx_bayt((string)$lim) < 256 * 1048576) @ini_set('memory_limit', '256M');
    @set_time_limit(60);
    $ss = null;
    try {
        $r = \PhpOffice\PhpSpreadsheet\IOFactory::createReader('Xlsx');
        $r->setReadDataOnly(true);
        $r->setReadEmptyCells(false);
        $adlar = $r->listWorksheetNames($yol);
        if (!$adlar) return ['hata' => 'Excel dosyasında sayfa bulunamadı.'];
        $r->setLoadSheetsOnly([(string)$adlar[0]]);
        $enSatir = PGE_MAX_SATIR + PGE_BASLIK_ARAMA + 20;
        $r->setReadFilter(new class($enSatir) implements \PhpOffice\PhpSpreadsheet\Reader\IReadFilter {
            public function __construct(private int $enSatir) {}
            public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
            {
                return $row <= $this->enSatir && \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($columnAddress) <= PGE_MAX_SUTUN;
            }
        });
        $ss = $r->load($yol);
        $ws = $ss->getActiveSheet();
        $hucre = [];
        foreach ($ws->getCoordinates() as $koor) {
            $c = $ws->getCell($koor);
            [$harf, $satir] = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::coordinateFromString($koor);
            $sutun = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($harf) - 1;
            if ($c->getDataType() === \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_FORMULA) {
                $onbellek = $c->getOldCalculatedValue();   // HESAPLANMAZ; yalnız dosyadaki önbellek değeri
                $hucre[(int)$satir][$sutun] = ($onbellek !== null && is_scalar($onbellek)) ? pge_hucre_metin($onbellek) : '';
                continue;
            }
            $v = $c->getValue();
            if (is_object($v)) $v = method_exists($v, 'getPlainText') ? $v->getPlainText() : '';
            $hucre[(int)$satir][$sutun] = pge_hucre_metin($v);
        }
        ksort($hucre);
        $out = [];
        foreach ($hucre as $sutunlar) {
            $satir = [];
            for ($i = 0; $i < PGE_MAX_SUTUN; $i++) $satir[] = $sutunlar[$i] ?? '';
            if (implode('', $satir) === '') continue;
            $out[] = $satir;
        }
        return $out;
    } catch (Throwable $e) {
        error_log('[puantaj_giris_excel] oku: ' . $e->getMessage());
        return ['hata' => 'Excel dosyası okunamadı (bozuk ya da desteklenmeyen biçim).'];
    } finally {
        if ($ss !== null) $ss->disconnectWorksheets();
    }
}

/** Doğrulanmış dosyadan ham satırlar. @return array{hata?:string}|list<list<string>> */
function pge_dosya_oku(array $dogrulanmis): array
{
    if (($dogrulanmis['tur'] ?? '') === 'csv') {
        $icerik = @file_get_contents((string)$dogrulanmis['yol']);
        if ($icerik === false) return ['hata' => 'Dosya okunamadı.'];
        return pge_csv_coz($icerik);
    }
    return pge_xlsx_oku((string)$dogrulanmis['yol']);
}

// ── Ayrıştırma (saf) ────────────────────────────────────────

/**
 * Ham satırlardan başlık satırını bulur (ilk PGE_BASLIK_ARAMA satırda "Ad / Ad Soyad / İsim" + isteğe bağlı diğerleri);
 * bulunamazsa başlıksız: 1. sütun ad, 2. sütun görev, ilk satırdan itibaren veri.
 * @return array{baslik:bool,ad:int,gorev:int,cavus:int,iban:int,id:int,tc:int,dogum_tarihi:int,cinsiyet:int,medeni_hal:int,bas:int}
 *   bas = ilk veri satırının dizin numarası; bulunmayan sütun -1 (v619 iban, v620 id + kimlik)
 */
function pge_baslik_bul(array $satirlar): array
{
    $esler = ['ad' => pge_ad_basliklari(), 'gorev' => pge_gorev_basliklari(), 'cavus' => pge_cavus_basliklari(), 'iban' => pge_iban_basliklari(), 'id' => pge_id_basliklari()] + pge_kimlik_basliklari();
    $harita = [];
    foreach ($esler as $alan => $adlar) foreach ($adlar as $a) $harita[$a] ??= $alan;
    $bos = ['ad' => -1, 'gorev' => -1, 'cavus' => -1, 'iban' => -1, 'id' => -1, 'tc' => -1, 'dogum_tarihi' => -1, 'cinsiyet' => -1, 'medeni_hal' => -1];
    for ($i = 0, $n = min(count($satirlar), PGE_BASLIK_ARAMA); $i < $n; $i++) {
        $b = $bos;
        foreach ($satirlar[$i] as $j => $v) {
            $k = pge_baslik_kat((string)$v);
            if ($k === '' || !isset($harita[$k])) continue;
            $alan = $harita[$k];
            if ($b[$alan] < 0) $b[$alan] = (int)$j;
        }
        if ($b['ad'] >= 0) return ['baslik' => true] + $b + ['bas' => $i + 1];
    }
    return ['baslik' => false] + ['ad' => 0, 'gorev' => 1] + $bos + ['bas' => 0];
}

/**
 * Ham satırları kişi satırlarına çevirir ve sınıflar.
 * durum: gecerli (YENİ kişi) | guncelle (v620: ID'li, değişiklik var) | degismedi (ID'li, değişiklik yok) | id_yok (ID bulunamadı / geçersiz)
 *        | bos (ad yok) | uzun (ad > 120 ya da görev > 80) | mukerrer_mevcut | mukerrer_dosya (aynı ad ya da aynı ID iki kez).
 * Yeni satır mükerrer anahtarı: TR duyarsız katlanmış ad (aynı depoda zaten görünen kişilerle + dosya içinde). İlk geçerli satır kalır.
 * $mevcutAdlar: katlanmış ad listesi. v562: $cavusHarita (pge_cavus_harita; null = «bağlı çavuş» kurulu değil) verilirse «Çavuş» sütunu
 * adla eşlenir: eşleşirse bağlanır ('cavus_durum'=eslesti), eşleşmezse yeni kişi çavuşsuz eklenir / güncellenen kişinin çavuşu DEĞİŞMEZ ('eslesmedi').
 * v619: $iban true (kolon + pg_iban_can) ise «IBAN» okunur; geçersizse yeni kişi IBAN'sız eklenir / güncellenen kişide IBAN değişmez ('hatali').
 * v620: $kimlik true (kolon + pg_kimlik_can) ise TC / Doğum Tarihi / Cinsiyet / Medeni Hal okunur (hatalı alan aynı kuralla atlanır).
 * v620: $mevcutKisiler [id => kişi] (görünür depo kuralı; pasifler dahil) verilirse «ID» sütunu okunur (null → ID sütunu yok sayılır).
 * Güncellemede: sütunu dosyada OLMAYAN alan değişmez; sütun var + hücre boş = alan temizlenir. 'yeni' = [alan => hedef değer] (yalnız değişenler).
 * Tamamen boş satırlar sayılmaz. 500'den çok veri satırı → ['hata'].
 * @return array{hata?:string,satirlar?:list<array>,ozet?:array,baslik?:bool}
 */
function pge_satirlari_coz(array $ham, array $mevcutAdlar, ?array $cavusHarita = null, bool $iban = false, bool $kimlik = false, ?array $mevcutKisiler = null, ?string $bugun = null): array
{
    $b = pge_baslik_bul($ham);
    $veri = array_values(array_filter(array_slice($ham, $b['bas']), static fn($r) => implode('', array_map('strval', $r)) !== ''));   // tamamen boş satırlar sayılmaz
    if (count($veri) > PGE_MAX_SATIR) return ['hata' => 'Dosyada en çok ' . PGE_MAX_SATIR . ' satır olabilir (' . count($veri) . ' satır bulundu). Dosyayı bölüp ayrı ayrı yükleyin.'];
    $mevcut = array_flip($mevcutAdlar);
    $goruldu = [];
    $idGoruldu = [];
    $satirlar = [];
    $ozet = ['toplam' => 0, 'gecerli' => 0, 'guncelle' => 0, 'degismedi' => 0, 'id_yok' => 0, 'bos' => 0, 'uzun' => 0, 'mukerrer' => 0, 'mukerrer_mevcut' => 0, 'mukerrer_dosya' => 0, 'cavus_eslesmedi' => 0, 'iban_hatali' => 0, 'kimlik_hatali' => 0];
    $idVar = $mevcutKisiler !== null && $b['id'] >= 0;
    $gorevVar = $b['gorev'] >= 0;
    $cavusVar = $cavusHarita !== null && $b['cavus'] >= 0;
    $ibanVar = $iban && $b['iban'] >= 0;
    $kimlikSut = [];
    if ($kimlik) foreach (array_keys(pg_kimlik_kolonlari()) as $alan) if ($b[$alan] >= 0) $kimlikSut[$alan] = $b[$alan];
    $etiket = ['ad' => 'ad', 'gorev' => 'görev', 'cavus_id' => 'çavuş', 'iban' => 'IBAN', 'tc' => 'TC', 'dogum_tarihi' => 'doğum tarihi', 'cinsiyet' => 'cinsiyet', 'medeni_hal' => 'medeni hal'];
    foreach ($veri as $i => $r) {
        $ad = pge_hucre_metin($r[$b['ad']] ?? '');
        $gorev = $gorevVar ? pge_hucre_metin($r[$b['gorev']] ?? '') : '';
        $idHam = $idVar ? pge_hucre_metin($r[$b['id']] ?? '') : '';
        $cavusMetin = $cavusVar ? pge_hucre_metin($r[$b['cavus']] ?? '') : '';
        $cavusId = null; $cavusDurum = '';
        if ($cavusMetin !== '') {
            $cavusId = $cavusHarita[pc_fold($cavusMetin)] ?? null;
            $cavusDurum = $cavusId !== null ? 'eslesti' : 'eslesmedi';
        }
        $ibanHam = $ibanVar ? pge_hucre_metin($r[$b['iban']] ?? '') : '';
        $ibanDeger = ''; $ibanDurum = '';
        if ($ibanHam !== '') {
            $iv = pg_iban_dogrula($ibanHam);
            $ibanDeger = $iv['ok'] ? $iv['deger'] : '';
            $ibanDurum = $iv['ok'] ? 'gecerli' : 'hatali';
        }
        $kimlikDeger = []; $kimlikHatali = [];
        foreach ($kimlikSut as $alan => $j) {
            $kh = pge_hucre_metin($r[$j] ?? '');
            $kd = pg_kimlik_alan_dogrula($alan, $kh, $bugun);
            if ($kd['ok']) $kimlikDeger[$alan] = $kd['deger']; else $kimlikHatali[] = $alan;
        }
        $satir = $b['bas'] + $i + 1;   // boş satırlar atlandığı için dosyadaki satır no'ya YAKLAŞIK sıra no; yalnız gösterim
        $id = null; $yeni = [];
        $uzun = mb_strlen($ad, 'UTF-8') > PG_AD_MAX || mb_strlen($gorev, 'UTF-8') > PG_GOREV_MAX;
        if ($idHam !== '') {
            $idNo = (ctype_digit($idHam) && (int)$idHam > 0) ? (int)$idHam : 0;
            $k = $idNo > 0 ? ($mevcutKisiler[$idNo] ?? null) : null;
            if ($k === null) $durum = 'id_yok';
            elseif (isset($idGoruldu[$idNo])) { $durum = 'mukerrer_dosya'; $id = $idNo; }
            elseif ($ad === '') { $durum = 'bos'; $id = $idNo; }
            elseif ($uzun) { $durum = 'uzun'; $id = $idNo; }
            else {
                $id = $idNo; $idGoruldu[$idNo] = true;
                if ($ad !== (string)$k['ad']) $yeni['ad'] = $ad;
                if ($gorevVar && $gorev !== (string)($k['gorev'] ?? '')) $yeni['gorev'] = $gorev;
                if ($cavusVar && $cavusDurum !== 'eslesmedi' && $cavusId !== ($k['cavus_id'] ?? null)) $yeni['cavus_id'] = $cavusId;
                if ($ibanVar && $ibanDurum !== 'hatali' && $ibanDeger !== (string)($k['iban'] ?? '')) $yeni['iban'] = $ibanDeger;
                foreach ($kimlikDeger as $alan => $v) if ($v !== (string)($k[$alan] ?? '')) $yeni[$alan] = $v;
                $durum = $yeni ? 'guncelle' : 'degismedi';
                $goruldu[pc_fold($ad)] = true;
            }
        } elseif ($ad === '') $durum = 'bos';
        elseif ($uzun) $durum = 'uzun';
        else {
            $anahtar = pc_fold($ad);
            if (isset($mevcut[$anahtar])) $durum = 'mukerrer_mevcut';
            elseif (isset($goruldu[$anahtar])) $durum = 'mukerrer_dosya';
            else { $durum = 'gecerli'; $goruldu[$anahtar] = true; }
        }
        $ozet['toplam']++;
        if (in_array($durum, ['gecerli', 'guncelle', 'degismedi'], true)) {
            $ozet[$durum]++;
            if ($cavusDurum === 'eslesmedi') $ozet['cavus_eslesmedi']++;
            if ($ibanDurum === 'hatali') $ozet['iban_hatali']++;
            if ($kimlikHatali) $ozet['kimlik_hatali']++;
        } elseif (in_array($durum, ['bos', 'uzun', 'id_yok'], true)) $ozet[$durum]++;
        else { $ozet['mukerrer']++; $ozet[$durum]++; }
        $satirlar[] = ['satir' => $satir, 'id' => $id, 'id_ham' => mb_substr($idHam, 0, 20, 'UTF-8'), 'ad' => $ad, 'gorev' => $gorev, 'durum' => $durum,
            'cavus' => mb_substr($cavusMetin, 0, 150, 'UTF-8'), 'cavus_id' => $cavusId, 'cavus_durum' => $cavusDurum, 'iban' => $ibanDeger, 'iban_durum' => $ibanDurum,
            'kimlik' => $kimlikDeger, 'kimlik_hatali' => $kimlikHatali, 'yeni' => $yeni, 'degisen' => array_values(array_map(static fn($a) => $etiket[$a] ?? $a, array_keys($yeni)))];
    }
    return ['satirlar' => $satirlar, 'ozet' => $ozet, 'baslik' => $b['baslik'], 'kimlik_sutun' => array_keys($kimlikSut)];
}

/** Önizleme yanıtı: özet + ilk PGE_ONIZLEME_SATIR satır (uzun metinler 150 karaktere kırpılır; istemci textContent ile basar). */
function pge_onizleme_yaniti(array $cozum): array
{
    $ilk = [];
    $kb = pg_kimlik_basliklari();
    foreach (array_slice($cozum['satirlar'], 0, PGE_ONIZLEME_SATIR) as $s) {
        $kimlik = [];
        foreach (($s['kimlik'] ?? []) as $alan => $v) if ($v !== '') $kimlik[] = pg_kimlik_goster($alan, $v);
        $ilk[] = ['satir' => $s['satir'], 'id' => $s['id'] ?? null, 'id_ham' => (string)($s['id_ham'] ?? ''), 'ad' => mb_substr($s['ad'], 0, 150, 'UTF-8'), 'gorev' => mb_substr($s['gorev'], 0, 150, 'UTF-8'), 'durum' => $s['durum'],
            'cavus' => (string)($s['cavus'] ?? ''), 'cavus_durum' => (string)($s['cavus_durum'] ?? ''), 'iban' => pg_iban_goster((string)($s['iban'] ?? '')), 'iban_durum' => (string)($s['iban_durum'] ?? ''),
            'kimlik' => implode(' · ', $kimlik), 'kimlik_hatali' => array_values(array_map(static fn($a) => $kb[$a] ?? $a, $s['kimlik_hatali'] ?? [])), 'degisen' => $s['degisen'] ?? []];
    }
    return ['ozet' => $cozum['ozet'], 'baslik_bulundu' => (bool)$cozum['baslik'], 'ilk' => $ilk, 'gosterilen' => count($ilk)];
}

/** v620: görünür depo kuralındaki TÜM kişiler (pasifler dahil) → [id => kişi] (ID'li güncelleme eşlemesi için). */
function pge_mevcut_kisiler(PDO $pdo): array
{
    $out = [];
    foreach (pg_kisiler_oku($pdo, true) as $k) $out[(int)$k['id']] = $k;
    return $out;
}

/** Mevcut kişi adları (görünür depo kuralı; pasifler dahil) → katlanmış ad listesi. */
function pge_mevcut_adlar(PDO $pdo): array
{
    return array_values(array_unique(array_map(static fn($k) => pc_fold($k['ad']), pg_kisiler_oku($pdo, true))));
}

// ── Yazma ───────────────────────────────────────────────────

/**
 * Geçerli satırları TEK transaction'da uygular (hepsi ya da hiçbiri): 'gecerli' = yeni kişi (aktif depo damgası), v620 'guncelle' = ID'li kişide
 * yalnız 'yeni' içindeki alanlar. Her değer YENİDEN doğrulanır (kemer + askı); kolon kurulu değilse o alan atlanır.
 * Dönüş: ['ok','hata','eklenen','guncellenen','iban' (IBAN yazılan kişi),'kimlik' (kimlik alanı yazılan kişi)]. Çağıran audit'i tek özet yazar (ad/IBAN/kimlik YOK).
 */
function pge_kisileri_ekle(PDO $pdo, array $satirlar, string $depo, ?int $userId): array
{
    $tx = !$pdo->inTransaction();
    $eklenen = 0; $guncellenen = 0; $ibanSay = 0; $kimlikSay = 0;
    $hata = static fn(string $m): array => ['ok' => false, 'hata' => $m, 'eklenen' => 0, 'guncellenen' => 0, 'iban' => 0, 'kimlik' => 0];
    try {
        if ($tx) $pdo->beginTransaction();
        $simdi = date('Y-m-d H:i:s');
        $kolonVar = pg_cavus_kolon_var($pdo);
        $ibanKolon = pg_iban_kolon_var($pdo);
        $kimlikKolon = pg_kimlik_kolon_var($pdo);
        $kol = ['ad', 'gorev', 'depo', 'aktif', 'sira', 'created_by', 'created_at', 'updated_at'];
        if ($kolonVar) $kol[] = 'cavus_id';
        if ($ibanKolon) $kol[] = 'iban';
        if ($kimlikKolon) foreach (array_keys(pg_kimlik_kolonlari()) as $alan) $kol[] = $alan;
        $ekle = $pdo->prepare('INSERT INTO puantaj_giris_kisiler (' . implode(', ', $kol) . ') VALUES (' . implode(', ', array_fill(0, count($kol), '?')) . ')');
        foreach ($satirlar as $s) {
            $durum = $s['durum'] ?? '';
            if ($durum === 'gecerli') {
                $ad = pg_ad_dogrula($s['ad']); $gorev = pg_gorev_dogrula($s['gorev']);
                if ($ad === null || $gorev === null) continue;   // ayrıştırıcı zaten eler; kemer + askı
                $deg = [$ad, $gorev === '' ? null : $gorev, $depo, 1, 0, $userId, $simdi, $simdi];
                if ($kolonVar) $deg[] = isset($s['cavus_id']) && (int)$s['cavus_id'] > 0 ? (int)$s['cavus_id'] : null;
                if ($ibanKolon) {
                    $iv = pg_iban_dogrula((string)($s['iban'] ?? ''));
                    $deg[] = $iv['ok'] && $iv['deger'] !== '' ? $iv['deger'] : null;
                    if ($iv['ok'] && $iv['deger'] !== '') $ibanSay++;
                }
                if ($kimlikKolon) {
                    $dolu = false;
                    foreach (array_keys(pg_kimlik_kolonlari()) as $alan) {
                        $kd = pg_kimlik_alan_dogrula($alan, (string)($s['kimlik'][$alan] ?? ''));
                        $deg[] = $kd['ok'] && $kd['deger'] !== '' ? $kd['deger'] : null;
                        if ($kd['ok'] && $kd['deger'] !== '') $dolu = true;
                    }
                    if ($dolu) $kimlikSay++;
                }
                $ekle->execute($deg);
                $eklenen++;
                continue;
            }
            if ($durum !== 'guncelle' || empty($s['id']) || empty($s['yeni'])) continue;
            $set = []; $deg = []; $ibanYaz = false; $kimlikYaz = false;
            foreach ($s['yeni'] as $alan => $v) {
                if ($alan === 'ad') { $a = pg_ad_dogrula($v); if ($a === null) continue; $set[] = 'ad = ?'; $deg[] = $a; }
                elseif ($alan === 'gorev') { $g = pg_gorev_dogrula($v); if ($g === null) continue; $set[] = 'gorev = ?'; $deg[] = $g === '' ? null : $g; }
                elseif ($alan === 'cavus_id') { if (!$kolonVar) continue; $set[] = 'cavus_id = ?'; $deg[] = $v !== null && (int)$v > 0 ? (int)$v : null; }
                elseif ($alan === 'iban') { if (!$ibanKolon) continue; $iv = pg_iban_dogrula((string)$v); if (!$iv['ok']) continue; $set[] = 'iban = ?'; $deg[] = $iv['deger'] === '' ? null : $iv['deger']; $ibanYaz = true; }
                elseif (isset(pg_kimlik_kolonlari()[$alan])) { if (!$kimlikKolon) continue; $kd = pg_kimlik_alan_dogrula($alan, (string)$v); if (!$kd['ok']) continue; $set[] = $alan . ' = ?'; $deg[] = $kd['deger'] === '' ? null : $kd['deger']; $kimlikYaz = true; }
            }
            if (!$set) continue;
            $set[] = 'updated_at = ?'; $deg[] = $simdi; $deg[] = (int)$s['id'];
            $pdo->prepare('UPDATE puantaj_giris_kisiler SET ' . implode(', ', $set) . ' WHERE id = ?')->execute($deg);
            $guncellenen++;
            if ($ibanYaz) $ibanSay++;
            if ($kimlikYaz) $kimlikSay++;
        }
        if ($tx) $pdo->commit();
        return ['ok' => true, 'hata' => null, 'eklenen' => $eklenen, 'guncellenen' => $guncellenen, 'iban' => $ibanSay, 'kimlik' => $kimlikSay];
    } catch (Throwable $e) {
        if ($tx && $pdo->inTransaction()) $pdo->rollBack();
        error_log('[puantaj_giris_excel] ekle: ' . $e->getMessage());
        return $hata('Kişiler kaydedilemedi.');
    }
}

// ── Şablon + güncelleme listesi ─────────────────────────────

/**
 * Ortak çalışma kitabı: "Kişiler" sayfası (başlık + satırlar, HEPSİ metin hücresi) + "Açıklama" sayfası (okunmaz).
 * $sutunlar: list<array{baslik:string,genislik:int,liste?:list<string>}> — 'liste' verilirse o sütuna açılır liste (veri doğrulama) eklenir.
 */
function pge_kitap(array $sutunlar, array $satirlar, array $aciklama, bool $idSutunu = false): \PhpOffice\PhpSpreadsheet\Spreadsheet
{
    xlsx_motor_yukle();
    $ss = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
    $ws = $ss->getActiveSheet();
    $ws->setTitle('Kişiler');
    $metin = \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING;
    $harf = static fn(int $i): string => \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i);
    foreach ($sutunlar as $j => $s) $ws->setCellValueExplicit([$j + 1, 1], (string)$s['baslik'], $metin);
    foreach ($satirlar as $i => $satir) {
        foreach (array_values($satir) as $j => $v) {
            if ((string)$v === '') continue;
            $ws->setCellValueExplicit([$j + 1, $i + 2], (string)$v, $metin);   // formül enjeksiyonu YOK: hep düz metin
        }
    }
    $son = $harf(count($sutunlar));
    $ws->getStyle('A1:' . $son . '1')->getFont()->setBold(true);
    $ws->getStyle('A1:' . $son . '1')->getFill()->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setARGB(XLSX_RENK_BASLIK_DOLGU);
    $sonSatir = max(count($satirlar) + 1, 2) + 300;
    foreach ($sutunlar as $j => $s) {
        $h = $harf($j + 1);
        $ws->getColumnDimension($h)->setWidth((float)($s['genislik'] ?? 20));
        $ws->getStyle($h . '2:' . $h . $sonSatir)->getNumberFormat()->setFormatCode(\PhpOffice\PhpSpreadsheet\Style\NumberFormat::FORMAT_TEXT);   // TC / IBAN / tarih metin kalsın
        if (!empty($s['liste'])) {
            $dv = new \PhpOffice\PhpSpreadsheet\Cell\DataValidation();
            $dv->setType(\PhpOffice\PhpSpreadsheet\Cell\DataValidation::TYPE_LIST)->setAllowBlank(true)->setShowDropDown(true)
                ->setShowErrorMessage(false)->setFormula1('"' . implode(',', $s['liste']) . '"');
            $ws->setDataValidation($h . '2:' . $h . $sonSatir, $dv);
        }
    }
    if ($idSutunu) {
        $ws->getStyle('A1:A' . $sonSatir)->getFill()->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setARGB('FFEDEDED');
        $ws->getStyle('A2:A' . $sonSatir)->getFont()->getColor()->setARGB('FF555555');
    }
    $ws->freezePane($idSutunu ? 'C2' : 'B2');
    $ac = $ss->createSheet();
    $ac->setTitle('Açıklama');
    foreach (array_values($aciklama) as $i => $m) $ac->setCellValueExplicit([1, $i + 1], (string)$m, $metin);
    $ac->getColumnDimension('A')->setWidth(130);
    $ac->getStyle('A1')->getFont()->setBold(true);
    $ss->setActiveSheetIndex(0);
    return $ss;
}

/** v620: dosya sütunları (ID hariç): Ad Soyad · [kimlik ×4] · Görev · [IBAN] · [Çavuş]. */
function pge_dosya_sutunlari(bool $cavus, bool $iban, bool $kimlik): array
{
    $s = [['k' => 'ad', 'baslik' => 'Ad Soyad', 'genislik' => 34]];
    if ($kimlik) {
        $s[] = ['k' => 'tc', 'baslik' => 'TC Kimlik No', 'genislik' => 16];
        $s[] = ['k' => 'dogum_tarihi', 'baslik' => 'Doğum Tarihi', 'genislik' => 14];
        $s[] = ['k' => 'cinsiyet', 'baslik' => 'Cinsiyet', 'genislik' => 11, 'liste' => array_values(pg_cinsiyetler())];
        $s[] = ['k' => 'medeni_hal', 'baslik' => 'Medeni Hal', 'genislik' => 13, 'liste' => array_values(pg_medeni_haller())];
    }
    $s[] = ['k' => 'gorev', 'baslik' => 'Görev', 'genislik' => 26];
    if ($iban) $s[] = ['k' => 'iban', 'baslik' => 'IBAN', 'genislik' => 34];
    if ($cavus) $s[] = ['k' => 'cavus', 'baslik' => 'Çavuş', 'genislik' => 24];
    return $s;
}

/** Açıklama satırları (şablon ve güncelleme listesi ortak). */
function pge_aciklama(bool $cavus, bool $iban, bool $kimlik, bool $guncelleme): array
{
    $m = [$guncelleme ? 'Puantaj Girişi — Excel güncelleme listesi' : 'Puantaj Girişi — Excel\'den kişi ekleme (boş şablon)'];
    $n = 1;
    if ($guncelleme) {
        $m[] = ($n++) . ') Bu dosya kayıtlı AKTİF kişilerinizi ID numaralarıyla içerir. ID sütununu DEĞİŞTİRMEYİN: sistem kişiyi ID ile bulur.';
        $m[] = ($n++) . ') Bir satırı düzeltip yüklerseniz o kişi GÜNCELLENİR. Yeni kişi eklemek için en alta ID sütununu BOŞ bırakarak satır ekleyin.';
        $m[] = ($n++) . ') Hücreyi boşaltırsanız o bilgi silinir (Ad Soyad hariç). Sütunu dosyadan tamamen silerseniz o bilgi hiç değişmez.';
        $m[] = ($n++) . ') ID\'si sistemde bulunamayan satır atlanır (yeni kayıt açılmaz). ID\'siz satırda aynı ad zaten varsa satır atlanır.';
    } else {
        $m[] = ($n++) . ') "Kişiler" sayfasındaki örnek satırları silin, kendi kişilerinizi yazın: Ad Soyad zorunlu, diğer sütunlar isteğe bağlı.';
        $m[] = ($n++) . ') Başlık satırı kalabilir; olmasa da ilk sütun ad, ikinci sütun görev kabul edilir. Aynı ad zaten varsa satır atlanır.';
    }
    $m[] = ($n++) . ') Dosyayı .xlsx (ya da .csv) kaydedip Kişiler › "Excel\'den ekle / güncelle" ile yükleyin; önce önizleme gösterilir, onaylarsanız kaydedilir.';
    $m[] = ($n++) . ') En çok 500 satır ve 2 MB. Ad en çok 120, görev en çok 80 karakter. Formüller hesaplanmaz; hücreler düz metin olarak okunur.';
    if ($kimlik) $m[] = ($n++) . ') TC Kimlik No 11 rakam; Doğum Tarihi GG.AA.YYYY (ör. 31.12.1990); Cinsiyet Kadın / Erkek; Medeni Hal Bekâr / Evli / Boşanmış / Dul. Hatalı bilgi kaydedilmez (önizlemede gösterilir), kişinin diğer bilgileri yine işlenir.';
    if ($iban) $m[] = ($n++) . ') IBAN isteğe bağlıdır (ör. TR ile başlayan 26 karakter; boşluk olabilir). Hatalı IBAN kaydedilmez; önizlemede gösterilir.';
    if ($cavus) $m[] = ($n++) . ') Çavuş: Personel Takibi\'ndeki AKTİF bir çavuşun adını yazın (büyük/küçük harf ve Türkçe harf farkı gözetilmez); eşleşmezse çavuş bağı kurulmaz/değişmez.';
    return $m;
}

/** Boş şablon: "Kişiler" sayfası (başlık + 2 sentetik örnek satır) + "Açıklama". v619 IBAN, v620 kimlik sütunları (izin + kolon varsa). */
function pge_sablon_uret(bool $cavus = false, bool $iban = false, bool $kimlik = false): \PhpOffice\PhpSpreadsheet\Spreadsheet
{
    $sut = pge_dosya_sutunlari($cavus, $iban, $kimlik);
    $ornek = [];
    foreach ([['Örnek Kişi A', 'Paketçi'], ['Örnek Kişi B', '']] as [$ad, $gorev]) {
        $r = [];
        foreach ($sut as $s) $r[] = $s['k'] === 'ad' ? $ad : ($s['k'] === 'gorev' ? $gorev : '');
        $ornek[] = $r;
    }
    return pge_kitap($sut, $ornek, pge_aciklama($cavus, $iban, $kimlik, false));
}

/**
 * v620 Excel GÜNCELLEME LİSTESİ: kayıtlı AKTİF kişiler (görünür depo kuralı) + ID sütunu (A). Aynı dosya düzeltilip geri yüklenince
 * ID'li satırlar güncellenir, ID'siz satırlar yeni kişi olarak eklenir. Değerler ekranla aynı biçimde (tarih GG.AA.YYYY, IBAN 4'lü, ad ile cinsiyet/medeni hal).
 */
function pge_guncelleme_listesi_uret(array $kisiler, bool $cavus = false, bool $iban = false, bool $kimlik = false): \PhpOffice\PhpSpreadsheet\Spreadsheet
{
    $sut = array_merge([['k' => 'id', 'baslik' => 'ID', 'genislik' => 8]], pge_dosya_sutunlari($cavus, $iban, $kimlik));
    $satirlar = [];
    foreach ($kisiler as $k) {
        if ((int)($k['aktif'] ?? 1) !== 1) continue;
        $r = [];
        foreach ($sut as $s) $r[] = (string)pg_kisi_deger($k, $s['k']);
        $satirlar[] = $r;
    }
    return pge_kitap($sut, $satirlar, pge_aciklama($cavus, $iban, $kimlik, true), true);
}
