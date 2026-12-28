<?php
// =========================================================
// config/sebo_ana_esleme.php — SEBO ANA SİSTEM: eşleşmeyenin karşılığı bizde kendiliğinden açılır (include-only)
//
// Sahip kararı 28.12.2026: «eğer eşleşmiyorsa sebo yu ana sistem alsın ona göre bizim sistemde karşılığını oto oluştursun.
//   sistem tümüyle eşleştikten sonra ikiz varsayıma dönsün» · «olası köprü bağlantı hatası olursa ve sonraki bağlantıda
//   ancak ozaman sorsun eşleşmeyenleri».
//
// Köprü her nabızda sebo_ana_tetik() çağırır (belge eşitlemelerinden ÖNCE; ≤ SEBO_ANA_SN saniye; hata fırlatmaz):
//   1) Birim: eşli stok kartının ana birimi SEBO'dakinden farklıysa ve karta hiç hareket / belge işlenmemişse SEBO'nun birimi yazılır.
//      Hareketi olan kartta DOKUNULMAZ (eski miktarların anlamı değişir); o kart sebo_ana_durum()['birim'] listesinde görünür.
//   2) Eşleme: bağı olmayan her SEBO kartı (yedi türün hepsi) için
//        KESİN eşleşme = aynı ADLI (TR harf-duyarsız), başka SEBO kartına bağlı OLMAYAN TEK yerel kart → bağlanır (pasifse
//          ve kart SEBO'da aktifse aktif edilir). Vergi numarası çelişen cari eş sayılmaz; birden çok eş varsa seçilmez;
//        yoksa yerel karşılık AÇILIR ve bağlanır. SEBO'da pasif / silinmiş kartın karşılığı PASİF açılır (eski belgeler açılabilsin).
//      Benzer kayıt (aynı kod / vergi no / aynı adlı ama başka karta bağlı) SORULMAZ, birleştirilmez: bağın notuna yazılır.
//   Şube / depo → Depo Tanımları'na açılır (atama yapılmaz; ataması olmayan kullanıcı bütün depolar gibi bunu da görür). Kullanıcı → yalnız ADI olan kayıt: pasif, rolsüz, parolasız; GİRİŞ YAPAMAZ.
//   SEBO kullanıcısı yönetici rolündeki bir hesaba hiçbir zaman kendiliğinden bağlanmaz.
//   Açılmayan: adı hiç okunmamış kart (ad uydurulmaz), silinmiş ve hiçbir belgede geçmeyen kart, kullanıcının eşlemesini kaldırdığı kart.
// Soru YALNIZ kopmadan sonra: nabız beklenenden uzun kesildiyse ya da ajan Firebird bağlantı hatası bildirdiyse, kopma aralığında ilk kez
//   görülen kartlar (adı kesin eşleşenler hariç) açılmaz; SEBO Eşleme › Özet'te TEK listede, TEK düğmeyle sorulur. Eşleşmeyen yoksa soru da yok.
// "İkiz": bekleyen kalmayınca kendiliğinden döner, ayrıca bir anahtar yoktur (durum türetilir). Sonradan SEBO'da açılan kart yine kendiliğinden açılır.
// Bizden SEBO'ya yazma anahtarlarının HİÇBİRİNE dokunmaz; SEBO'ya (Firebird) hiçbir şey yazmaz (kart çekirdekleri doğrudan çağrılır, v710 kancası çalışmaz).
//
// Durum satırları sebo_sync_state'te (yeni tablo YOK), kapsam öneki 'oto:' (Köprü sekmesindeki okuma listesinde gösterilmez):
//   oto:kapali                 → yönetici durdurdu
//   oto:kopma                  → soru aralığı: son_damga = başlangıç, son_uzlastirma = bitiş
//   oto:haric:<tur>:<anahtar>  → kullanıcı eşlemeyi kaldırdı; kendiliğinden açılmaz
//   oto:hata:<tur>:<anahtar>   → açılamadı (ozet = neden); SEBO_ANA_HATA_SN sonra yeniden denenir
//   oto:birim:<kart id>        → birimi çevrilemedi (ozet = neden); SEBO_ANA_HATA_SN sonra yeniden bakılır
//   oto:yarim:<tur>:<anahtar>  → kart açıldı, bağı yazılamadı (ozet = yerel id); sonraki deneme onu bağlar
//   oto:calis                  → köprünün "Çalıştır"a geçtiği an (öncesindeki sessizlik kopma değildir)
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

require_once __DIR__ . '/sebo_oto_esleme.php';
require_once __DIR__ . '/sebo_kart_yaz.php';

const SEBO_ANA_ACILDI = 'KENDİLİĞİNDEN AÇILDI';
const SEBO_ANA_ESLENDI = 'KENDİLİĞİNDEN EŞLENDİ';
const SEBO_ANA_SN = 3.0;               // bir nabızda en çok bu kadar saniye; kalanı sonraki nabızda
const SEBO_ANA_HATA_SN = 3600;         // açılamayan kart bu aralıkla yeniden denenir
const SEBO_ANA_KOPMA_PAY_SN = 1200;    // yeniden bağlanınca ilk turda okunan kartlar da soru aralığına girsin

// ---------------------------------------------------------------------------
// Durum satırları
// ---------------------------------------------------------------------------

/** @return array<string,array<string,mixed>> önekten sonraki ad → satır */
function sebo_ana_satirlar(PDO $pdo, string $onek): array
{
    $st = $pdo->prepare("SELECT * FROM sebo_sync_state WHERE kapsam LIKE ?");
    $st->execute(['oto:' . $onek . '%']);
    $o = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $o[substr((string)$r['kapsam'], strlen('oto:' . $onek))] = $r;
    return $o;
}

function sebo_ana_yaz(PDO $pdo, string $ad, string $ozet = '', ?string $bas = null, ?string $son = null): void
{
    $simdi = date('Y-m-d H:i:s');
    $ozet = mb_substr($ozet, 0, 255);
    $st = $pdo->prepare('SELECT 1 FROM sebo_sync_state WHERE kapsam = ?');
    $st->execute(['oto:' . $ad]);
    if ($st->fetchColumn() !== false) {
        $pdo->prepare('UPDATE sebo_sync_state SET son_damga = ?, son_uzlastirma = ?, ozet = ?, guncelleme = ? WHERE kapsam = ?')->execute([$bas, $son, $ozet, $simdi, 'oto:' . $ad]);
    } else {
        $pdo->prepare('INSERT INTO sebo_sync_state (kapsam, son_damga, son_uzlastirma, kayit_say, ozet, guncelleme) VALUES (?, ?, ?, 0, ?, ?)')->execute(['oto:' . $ad, $bas, $son, $ozet, $simdi]);
    }
}

function sebo_ana_sil(PDO $pdo, string $ad): void
{
    $pdo->prepare('DELETE FROM sebo_sync_state WHERE kapsam = ?')->execute(['oto:' . $ad]);
}

/** Kendiliğinden açma çalışıyor mu? (varsayılan açık; yönetici Özet sekmesinden durdurabilir) */
function sebo_ana_acik(PDO $pdo): bool
{
    return sebo_ana_satirlar($pdo, 'kapali') === [];
}

function sebo_ana_ac_kapat(PDO $pdo, bool $ac, int $uid): void
{
    $eski = sebo_ana_acik($pdo);
    if ($ac) sebo_ana_sil($pdo, 'kapali'); else sebo_ana_yaz($pdo, 'kapali');
    if (function_exists('audit_log_event')) audit_log_event('update', 'sebo_ana_esleme', 0, ['acik' => $eski], ['acik' => $ac, 'kullanici' => $uid]);
}

/** Kullanıcı bir eşlemeyi kaldırdı: kart kendiliğinden yeniden bağlanmaz. Elle eşlenince kalkar. */
function sebo_ana_haric(PDO $pdo, string $tur, string $anahtar, bool $haric): void
{
    $ad = 'haric:' . $tur . ':' . trim($anahtar);
    if ($haric) sebo_ana_yaz($pdo, $ad); else sebo_ana_sil($pdo, $ad);
}

// ---------------------------------------------------------------------------
// Kopma aralığı
// ---------------------------------------------------------------------------

/** @return array{bas:string,son:string}|null */
function sebo_ana_kopma(PDO $pdo): ?array
{
    $r = sebo_ana_satirlar($pdo, 'kopma')[''] ?? null;
    return $r !== null && $r['son_damga'] !== null && $r['son_uzlastirma'] !== null ? ['bas' => (string)$r['son_damga'], 'son' => (string)$r['son_uzlastirma']] : null;
}

/** Kopma aralığını açar ya da genişletir (cevaplanmamış önceki aralıkla birleşir). */
function sebo_ana_kopma_ac(PDO $pdo, string $bas, string $neden, ?int $simdi = null): void
{
    $son = date('Y-m-d H:i:s', ($simdi ?? time()) + SEBO_ANA_KOPMA_PAY_SN);
    $e = sebo_ana_kopma($pdo);
    sebo_ana_yaz($pdo, 'kopma', $neden, $e !== null && $e['bas'] < $bas ? $e['bas'] : $bas, $e !== null && $e['son'] > $son ? $e['son'] : $son);
}

/**
 * Yeni nabız geldiğinde, son_nabiz ÜZERİNE YAZILMADAN önce çağrılır: köprü çalışırken haber beklenenden uzun kesildiyse kopma sayılır.
 * Uzun süren tur kopma değildir: ajanın gönderdiği son paket (sebo_sync_state) de haberdir. "Durdur" kopma değildir.
 */
function sebo_ana_nabiz_denetle(PDO $pdo, ?array $satir, ?int $simdi = null): void
{
    try {
        $n = (string)($satir['son_nabiz'] ?? '');
        if ($n === '' || ($satir['durum_istek'] ?? 'dur') !== 'calis') return;
        if ($n < (string)(sebo_ana_satirlar($pdo, 'calis')['']['son_damga'] ?? '')) return;   // "Çalıştır"dan beri hiç bağlanmamıştı
        $p = (string)$pdo->query("SELECT MAX(guncelleme) FROM sebo_sync_state WHERE kapsam NOT LIKE 'oto:%'")->fetchColumn();
        $haber = $p > $n ? $p : $n;
        if (sebo_kopru_ajan_canli(['son_nabiz' => $haber] + $satir, $simdi) === 'gecikmeli') sebo_ana_kopma_ac($pdo, $haber, 'KÖPRÜDEN HABER ALINAMADI', $simdi);
    } catch (Throwable $e) {
        error_log('[sebo_ana] nabız: ' . $e->getMessage());
    }
}

/** Köprü "Durdur"dan "Çalıştır"a geçti: önceki sessizlik kullanıcının isteğiydi, kopma sayılmaz. */
function sebo_ana_calistirildi(PDO $pdo): void
{
    sebo_ana_yaz($pdo, 'calis', '', date('Y-m-d H:i:s'));
}

/** Ajan SEBO veritabanına bağlanamadığını bildirdi. */
function sebo_ana_hata_denetle(PDO $pdo, string $kategori, ?int $simdi = null): void
{
    if ($kategori !== 'baglanti') return;
    try {
        sebo_ana_kopma_ac($pdo, date('Y-m-d H:i:s', $simdi ?? time()), 'SEBO VERİTABANINA BAĞLANILAMADI', $simdi);
    } catch (Throwable $e) {
        error_log('[sebo_ana] hata: ' . $e->getMessage());
    }
}

// ---------------------------------------------------------------------------
// Bekleyenler
// ---------------------------------------------------------------------------

/** Belgesi kart yüzünden bekleyen SEBO REF'leri ('tur|ref' → true): silinmiş kartın karşılığı yalnız gerekiyorsa açılır. @return array<string,true> */
function sebo_ana_gereken(PDO $pdo): array
{
    $o = [];
    $dene = static function (string $sql, callable $f) use ($pdo): void {
        try { foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $r) $f($r); } catch (PDOException) { /* ayna kurulu değil */ }
    };
    $dene("SELECT hata_alanlari FROM sebo_palet_bag WHERE durum = 'eslesmedi'", static function (array $r) use (&$o): void {
        foreach ((array)json_decode((string)$r['hata_alanlari'], true) as $x) if (is_array($x)) $o[($x['tur'] ?? '') . '|' . (int)($x['sebo_ref'] ?? 0)] = true;
    });
    // modül => [başlıktaki kolon => tür, detaydaki kolon => tür]
    $kolon = [
        'stok_giris'   => [['cari_ref' => 'cari', 'depo_ref' => 'depo', 'sube_ref' => 'sube'], ['stok_ref' => 'stok']],
        'alis_fatura'  => [['cari_ref' => 'cari', 'depo_ref' => 'depo', 'sube_ref' => 'sube'], ['stok_ref' => 'stok']],
        'satis_fatura' => [['cari_ref' => 'cari', 'depo_ref' => 'depo', 'sube_ref' => 'sube'], ['stok_ref' => 'stok']],
        'transfer'     => [['gonderen_depo_ref' => 'depo', 'alan_depo_ref' => 'depo', 'gonderen_sube_ref' => 'sube', 'alan_sube_ref' => 'sube'], ['stok_ref' => 'stok']],
        'kasa'         => [['cari_ref' => 'cari'], []],
        'dovizli'      => [['cari_ref' => 'cari'], []],
        'dekont'       => [[], ['cari_ref' => 'cari']],
    ];
    foreach ($kolon as $m => [$bas, $det]) {
        $t = SEBO_STOK_FIS[$m];
        foreach ($bas as $k => $tur) $dene("SELECT DISTINCT h.$k AS r FROM {$t['bag']} b JOIN {$t['ayna']} h ON h.sebo_ref = b.sebo_ref WHERE b.durum = 'bekliyor'", static function (array $r) use (&$o, $tur): void { $o[$tur . '|' . (int)$r['r']] = true; });
        foreach ($det as $k => $tur) $dene("SELECT DISTINCT d.$k AS r FROM {$t['bag']} b JOIN {$t['detay']} d ON d.belge_ref = b.sebo_ref WHERE b.durum = 'bekliyor'", static function (array $r) use (&$o, $tur): void { $o[$tur . '|' . (int)$r['r']] = true; });
    }
    $dene("SELECT DISTINCT h.cari_ref AS r FROM sebo_cek_bag b JOIN sebo_cek_dekontlari h ON h.sebo_ref = b.sebo_ref WHERE b.durum = 'bekliyor'", static function (array $r) use (&$o): void { $o['cari|' . (int)$r['r']] = true; });
    // Ciro edilen cari yalnız çek hareketinde yazar.
    $dene("SELECT DISTINCT x.cari_ref AS r FROM sebo_cek_bag b JOIN sebo_cek_hareketleri x ON x.belge_ref = b.sebo_ref WHERE b.durum = 'bekliyor' AND x.cari_ref > 0", static function (array $r) use (&$o): void { $o['cari|' . (int)$r['r']] = true; });
    return $o;
}

/**
 * Bağı olmayan SEBO kartları, sınıfıyla: islenir | sorulur (kopma aralığında görüldü) | hata (son denemede açılamadı) | haric | adsiz.
 * Silinmiş kart yalnız bir belgede geçiyorsa listelenir. Çok kullanılan önce.
 * @return list<array<string,mixed>> sebo_kartlar satırı + sinif + sinif_neden
 */
function sebo_ana_bekleyenler(PDO $pdo, ?int $simdi = null): array
{
    $l = $pdo->query('SELECT k.* FROM sebo_kartlar k LEFT JOIN sebo_esleme e ON e.tur = k.tur AND e.sebo_anahtar = k.sebo_anahtar
        WHERE e.id IS NULL ORDER BY k.silindi, k.kullanim_say DESC, k.id')->fetchAll(PDO::FETCH_ASSOC);
    if (!$l) return [];
    $haric = sebo_ana_satirlar($pdo, 'haric:');
    $hata = sebo_ana_satirlar($pdo, 'hata:');
    $kopma = sebo_ana_kopma($pdo);
    $gereken = null;
    $o = [];
    foreach ($l as $k) {
        $a = $k['tur'] . ':' . $k['sebo_anahtar'];
        if ((int)$k['silindi'] === 1 && (int)$k['kullanim_say'] === 0) {
            $gereken ??= sebo_ana_gereken($pdo);
            if (!isset($gereken[$k['tur'] . '|' . (int)$k['sebo_ref']])) continue;
        }
        $g = (string)$k['ilk_gorulme'];
        [$k['sinif'], $k['sinif_neden']] = match (true) {
            isset($haric[$a]) => ['haric', 'Eşlemesini siz kaldırdınız'],
            trim((string)$k['ad']) === '' && !($k['tur'] === 'kullanici' && sebo_oto_ad($k) !== '') => ['adsiz', 'SEBO\'da adı yok'],
            $kopma !== null && $g > $kopma['bas'] && $g <= $kopma['son'] => ['sorulur', 'Bağlantı koptuğu sırada açılmış'],
            isset($hata[$a]) && strtotime((string)$hata[$a]['guncelleme']) > ($simdi ?? time()) - SEBO_ANA_HATA_SN => ['hata', (string)$hata[$a]['ozet']],
            default => ['islenir', ''],
        };
        $o[] = $k;
    }
    return $o;
}

/** Ana birimi SEBO'dakinden farklı eşli stok kartları. @return list<array{tur:string,id:int,ad:string,kod:string,birim:string,sebo_birim:string,birim_ref:int}> */
function sebo_ana_birim_farklari(PDO $pdo): array
{
    $o = [];
    $l = $pdo->query("SELECT e.tur, s.id, s.ad, s.kod, s.ana_birim, k.ek FROM sebo_esleme e JOIN sebo_kartlar k ON k.tur = e.tur AND k.sebo_anahtar = e.sebo_anahtar
        JOIN stok_kartlar s ON s.id = e.yerel_id WHERE e.tur IN ('stok', 'ambalaj', 'palet') AND e.birincil = 1 ORDER BY s.id")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($l as $r) {
        $b = (int)((json_decode((string)($r['ek'] ?? ''), true) ?: [])['birim_ref'] ?? 0);
        $ad = array_search($b, SEBO_KART_BIRIM, true);
        if ($ad === false || $ad === (string)$r['ana_birim']) continue;   // SEBO birimi okunmadı ya da bizde karşılığı yok
        $o[] = ['tur' => (string)$r['tur'], 'id' => (int)$r['id'], 'ad' => (string)$r['ad'], 'kod' => (string)$r['kod'], 'birim' => (string)$r['ana_birim'], 'sebo_birim' => $ad, 'birim_ref' => $b];
    }
    return $o;
}

/** Karta fiş, defter ya da belge satırı işlenmiş mi? (birim yalnız işlenmemiş kartta değişir) */
function sebo_ana_kart_islenmis(PDO $pdo, int $id): bool
{
    require_once __DIR__ . '/muhasebe_referans.php';
    return stok_kart_hareket_say($pdo, $id) > 0 || muhasebe_kart_referans_kontrol($pdo, 'stok', $id) !== null;
}

// ---------------------------------------------------------------------------
// Eşleme / açma
// ---------------------------------------------------------------------------

/** Yönetici rolündeki kullanıcılar (id → true); okunamazsa null (o zaman hiçbir hesaba bağlanılmaz). @return array<int,true>|null */
function sebo_ana_yoneticiler(PDO $pdo): ?array
{
    try {
        return array_fill_keys(array_map('intval', $pdo->query("SELECT ur.user_id FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE r.slug = 'admin'")->fetchAll(PDO::FETCH_COLUMN)), true);
    } catch (PDOException) {
        return null;
    }
}

/** Türün yerel dizini. @return array{ad:array<string,list<int>>,kod:array<string,int>,aktif:array<int,bool>,bagli:array<int,true>,vergi:array<string,int>,vergi_id:array<int,list<string>>,ad_metin:array<int,string>} */
function sebo_ana_dizin(PDO $pdo, string $tur): array
{
    $d = ['ad' => [], 'kod' => [], 'aktif' => [], 'bagli' => [], 'vergi' => [], 'vergi_id' => [], 'ad_metin' => []];
    $sec = sebo_yerel_secenekler($pdo, $tur, null, 1_000_000);
    ksort($sec);
    $yon = $tur === 'kullanici' ? sebo_ana_yoneticiler($pdo) : [];
    if ($yon === null) $sec = [];
    foreach ($sec as $id => $s) {
        if (isset($yon[$id])) continue;
        $d['aktif'][$id] = $s['aktif'];
        $d['ad_metin'][$id] = $s['kod'] . ' ' . $s['ad'];
        foreach ($tur === 'kullanici' ? [$s['ad'], $s['kod']] : [$s['ad']] as $x) if (($f = sebo_fold((string)$x)) !== '' && !in_array($id, $d['ad'][$f] ?? [], true)) $d['ad'][$f][] = $id;
        if (($f = sebo_fold((string)$s['kod'])) !== '') $d['kod'][$f] ??= $id;
    }
    $st = $pdo->prepare('SELECT DISTINCT yerel_id FROM sebo_esleme WHERE tur = ?');
    $st->execute([$tur]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) $d['bagli'][(int)$id] = true;
    if ($tur === 'cari') {
        try {
            foreach ($pdo->query('SELECT * FROM cari_kartlar ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $r) {
                foreach (['vergi_no', 'tckn'] as $a) if (($v = preg_replace('/\D+/', '', (string)($r[$a] ?? ''))) !== '') { $d['vergi'][$v] ??= (int)$r['id']; $d['vergi_id'][(int)$r['id']][] = $v; }
            }
        } catch (PDOException) { /* yalnız "benzer" notu eksik kalır */ }
    }
    return $d;
}

function sebo_ana_vtck(array $kart): string
{
    return (string)preg_replace('/\D+/', '', (string)((json_decode((string)($kart['ek'] ?? ''), true) ?: [])['vtck'] ?? ''));
}

/**
 * Kesin eşleşme: aynı adlı, başka SEBO kartına bağlı olmayan TEK yerel kart (vergi numarası ya da kodu da tutan önce, sonra aktif olan).
 * Vergi numarası çelişen cari başka kişidir. Birden çok eş varsa seçim yapılmaz (yeni kart açılır, notunda BENZER yazar).
 */
function sebo_ana_bul(string $tur, array $kart, array $d): ?int
{
    $f = sebo_fold(sebo_oto_ad($kart));
    $aday = $f === '' ? [] : ($d['ad'][$f] ?? []);
    $bos = array_values(array_filter($aday, static fn(int $id): bool => !isset($d['bagli'][$id])));
    // Aynı adlı iki SEBO deposu / kullanıcısı bizde tek kayıttır (bu kayıtların adı tekildir); cari ve stokta her SEBO kartının kendi karşılığı olur.
    if (!$bos && in_array($tur, ['sube', 'depo', 'kullanici'], true)) $bos = $aday;
    $v = $tur === 'cari' ? sebo_ana_vtck($kart) : '';
    if ($v !== '') $bos = array_values(array_filter($bos, static fn(int $id): bool => empty($d['vergi_id'][$id]) || in_array($v, $d['vergi_id'][$id], true)));
    $kod = sebo_fold((string)($kart['kod'] ?? ''));
    foreach ([
        static fn(int $id): bool => $v !== '' && in_array($v, $d['vergi_id'][$id] ?? [], true),
        static fn(int $id): bool => $kod !== '' && ($d['kod'][$kod] ?? null) === $id,
        static fn(int $id): bool => $d['aktif'][$id],
    ] as $olcut) if (count($bos) > 1 && ($x = array_values(array_filter($bos, $olcut)))) $bos = $x;
    return count($bos) === 1 ? $bos[0] : null;
}

/** Bağın notuna yazılacak "benzer kayıt" (sorulmaz, yalnız iz). */
function sebo_ana_benzer(string $tur, array $kart, array $d, ?int $secilen): string
{
    $f = sebo_fold(sebo_oto_ad($kart));
    $o = array_diff($d['ad'][$f] ?? [], [$secilen]);
    if (!$o && $tur === 'cari') {
        $v = sebo_ana_vtck($kart);
        $id = ($v !== '' ? $d['vergi'][$v] ?? null : null) ?? $d['kod'][sebo_fold((string)($kart['kod'] ?? ''))] ?? null;
        if ($id !== null && $id !== $secilen) $o = [$id];
    }
    return $o ? ' · BENZER: ' . mb_substr($d['ad_metin'][reset($o)] ?? '', 0, 80) : '';
}

/** Adı olan, giriş yapamayan kullanıcı kaydı (pasif, rolsüz, parolasız). @return array{id:?int,hata:string} */
function sebo_ana_kullanici_ac(PDO $pdo, string $ad): array
{
    $kok = mb_substr('sebo.' . (str_replace(' ', '.', sebo_fold($ad)) ?: 'kullanici'), 0, 50);
    $st = $pdo->prepare('SELECT 1 FROM users WHERE username = ?');
    for ($i = 1; $i < 100; $i++) {
        $u = $kok . ($i > 1 ? ".$i" : '');
        $st->execute([$u]);
        if ($st->fetchColumn() === false) break;
    }
    $gorunen = mb_substr(tr_buyuk($ad), 0, 100);
    $pdo->prepare('INSERT INTO users (username, email, display_name, password_hash, is_active) VALUES (?, ?, ?, ?, 0)')->execute([$u, '', $gorunen, '!']);
    $id = (int)$pdo->lastInsertId();
    if (function_exists('audit_log_event')) audit_log_event('create', 'users', $id, null, ['username' => $u, 'display_name' => $gorunen, 'is_active' => 0, 'kaynak' => 'sebo', 'giris' => 'yok']);
    return ['id' => $id, 'hata' => ''];
}

/** SEBO kartının yerel karşılığını AKTİF açar (pasifleştirme bağdan sonra). @return array{id:?int,hata:string} */
function sebo_ana_yerel_ac(PDO $pdo, string $tur, array $kart): array
{
    $ad = sebo_oto_ad($kart);
    if ($tur === 'kullanici') return sebo_ana_kullanici_ac($pdo, $ad);
    if ($tur === 'sube' || $tur === 'depo') {
        if (!depo_hazir($pdo)) return ['id' => null, 'hata' => 'Depo Tanımları kurulmamış.'];
        $r = depo_ekle($pdo, ['ad' => $ad, 'aktif' => 1]);
        return $r['ok'] ? ['id' => (int)$r['id'], 'hata' => ''] : ['id' => null, 'hata' => (string)$r['hata']];
    }
    if (($engel = sebo_oto_modul_engel($pdo, (string)sebo_oto_modul($tur), $tur)) !== '') return ['id' => null, 'hata' => $engel];
    return sebo_oto_kart_ac($pdo, $tur, $kart, 0);
}

function sebo_ana_aktiflik(PDO $pdo, string $tur, int $id, bool $aktif): void
{
    match ($tur) {
        'cari' => cari_kart_durum($pdo, $id, $aktif, 0),
        'stok', 'ambalaj', 'palet' => stok_kart_durum($pdo, $id, $aktif, 0),
        'sube', 'depo' => depo_guncelle($pdo, $id, ['aktif' => $aktif ? 1 : 0]),
        default => null,   // kullanıcının aktifliği yalnız Kullanıcılar sayfasından değişir
    };
}

/**
 * Kullanılmamış stok kartlarının birimini SEBO'dakine çevirir. Çevrilemeyen kartın nedeni 'birim:<id>' satırında durur ve saatte bir yeniden bakılır.
 * @return int çevrilen kart
 */
function sebo_ana_birim_duzelt(PDO $pdo, float $sure): int
{
    if (!stok_hazir($pdo)) return 0;
    $son = microtime(true) + $sure;
    $eski = sebo_ana_satirlar($pdo, 'birim:');
    $n = 0;
    foreach (sebo_ana_birim_farklari($pdo) as $b) {
        $id = $b['id'];
        $e = $eski[(string)$id] ?? null;
        unset($eski[(string)$id]);
        if ($e !== null && strtotime((string)$e['guncelleme']) > time() - SEBO_ANA_HATA_SN) continue;
        if (microtime(true) > $son) break;
        $neden = 'Hareketi var; eski miktarların anlamı değişirdi';
        if (!sebo_ana_kart_islenmis($pdo, $id)) {
            $r = sebo_kart_uygula($pdo, $b['tur'], $id, ['birim_ref' => $b['birim_ref']], 0);
            $neden = $r['islenen'] ? '' : ((string)($r['kalan']['birim_ref'] ?? '') ?: 'Kaydedilemedi');
        }
        if ($neden === '') { $n++; sebo_ana_sil($pdo, "birim:$id"); } else sebo_ana_yaz($pdo, "birim:$id", $neden);
    }
    if (microtime(true) <= $son) foreach (array_keys($eski) as $id) sebo_ana_sil($pdo, "birim:$id");   // farkı kalmamış
    return $n;
}

/**
 * Bekleyenleri işler. $sorulanlar=true yalnız kullanıcının "Hepsini aç" cevabında: YALNIZ kopma aralığındakiler açılır, gerisi köprü turuna kalır.
 * @return array{eslenen:int,acilan:int,birim:int,hata:int,kalan:bool,kartlar:array<string,true>}
 */
function sebo_ana_isle(PDO $pdo, float $sure = SEBO_ANA_SN, bool $sorulanlar = false, int $uid = 0): array
{
    $o = ['eslenen' => 0, 'acilan' => 0, 'birim' => 0, 'hata' => 0, 'kalan' => false, 'kartlar' => []];
    $son = microtime(true) + $sure;
    sebo_oto_cekirdekleri_yukle();
    $yarim = sebo_ana_satirlar($pdo, 'yarim:');   // kart açıldı ama bağı yazılamadı: sonraki deneme ikinci kart açmaz
    $dizin = [];
    foreach (sebo_ana_bekleyenler($pdo) as $k) {
        if (!in_array($k['sinif'], $sorulanlar ? ['sorulur'] : ['islenir', 'sorulur'], true)) continue;
        if (microtime(true) > $son) { $o['kalan'] = true; break; }
        $tur = (string)$k['tur']; $anahtar = (string)$k['sebo_anahtar'];
        $dizin[$tur] ??= sebo_ana_dizin($pdo, $tur);
        $d = &$dizin[$tur];
        $yrm = (int)($yarim["$tur:$anahtar"]['ozet'] ?? 0);
        if (!isset($d['aktif'][$yrm]) || isset($d['bagli'][$yrm])) $yrm = 0;
        $yid = $yrm ?: sebo_ana_bul($tur, $k, $d);
        $yeni = $yrm > 0 || $yid === null;
        if ($yeni && $k['sinif'] === 'sorulur' && !$sorulanlar) { unset($d); continue; }
        $seboAktif = (int)$k['pasif'] === 0 && (int)$k['silindi'] === 0;
        $hata = '';
        try {
            if ($yid === null) {
                $ac = sebo_ana_yerel_ac($pdo, $tur, $k);
                if ($ac['id'] === null) throw new InvalidArgumentException($ac['hata']);
                $yid = $ac['id'];
                sebo_ana_yaz($pdo, "yarim:$tur:$anahtar", (string)$yid);
                $d['aktif'][$yid] = $tur !== 'kullanici';
                $d['ad_metin'][$yid] = sebo_oto_ad($k);
                if (($f = sebo_fold(sebo_oto_ad($k))) !== '') $d['ad'][$f][] = $yid;
            }
            sebo_esleme_kaydet($pdo, $tur, $anahtar, $yid, false, ($yeni ? SEBO_ANA_ACILDI : SEBO_ANA_ESLENDI) . sebo_ana_benzer($tur, $k, $d, $yid), $uid, true);
            $d['bagli'][$yid] = true;
            if ($yeni) sebo_ana_sil($pdo, "yarim:$tur:$anahtar");
            if ($yeni && !$seboAktif) { sebo_ana_aktiflik($pdo, $tur, $yid, false); $d['aktif'][$yid] = false; }
            elseif (!$yeni && $seboAktif && !$d['aktif'][$yid] && $tur !== 'kullanici') { sebo_ana_aktiflik($pdo, $tur, $yid, true); $d['aktif'][$yid] = true; }
            $o[$yeni ? 'acilan' : 'eslenen']++;
            $o['kartlar'][$tur . '|' . $anahtar] = true;
            sebo_ana_sil($pdo, "hata:$tur:$anahtar");
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $hata = $e instanceof InvalidArgumentException ? $e->getMessage() : 'Kaydedilemedi.';
            if (!$e instanceof InvalidArgumentException) error_log("[sebo_ana] $tur $anahtar: " . $e->getMessage());
        }
        unset($d);
        if ($hata !== '') { $o['hata']++; sebo_ana_yaz($pdo, "hata:$tur:$anahtar", $hata); }
    }
    if (!$sorulanlar) $o['birim'] = sebo_ana_birim_duzelt($pdo, 1.0);
    if ($o['eslenen'] + $o['acilan'] + $o['birim'] > 0 && function_exists('audit_log_event')) {
        audit_log_event('oto_esle', 'sebo_esleme', 0, null, ['kapsam' => $sorulanlar ? 'kopma sonrası onay' : 'kendiliğinden', 'eslenen' => $o['eslenen'], 'acilan' => $o['acilan'], 'birim' => $o['birim'], 'hata' => $o['hata'], 'onaylayan' => $uid ?: null]);
    }
    return $o;
}

/** Köprü nabzından çağrılır; hata fırlatmaz. @return int işlenen kart */
function sebo_ana_tetik(PDO $pdo): int
{
    $kilit = false;
    try {
        if ($pdo->inTransaction() || !sebo_ana_acik($pdo) || !($kilit = sebo_ana_kilit($pdo))) return 0;
        $o = sebo_ana_isle($pdo);
        $n = $o['eslenen'] + $o['acilan'];
        // Cevap bekleyen kart kalmadıysa ve ilk turun payı dolduysa soru aralığı kapanır.
        if (($k = sebo_ana_kopma($pdo)) !== null && $k['son'] < date('Y-m-d H:i:s') && !array_filter(sebo_ana_bekleyenler($pdo), static fn(array $x): bool => $x['sinif'] === 'sorulur')) sebo_ana_sil($pdo, 'kopma');
        if ($o['kartlar']) sebo_pe_eslesmeyen_tekrar($pdo, null, 4.0);   // o kartı bekleyen palet fişleri hemen denenir
        return $n;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('[sebo_ana_tetik] ' . $e->getMessage());
        return 0;
    } finally {
        if ($kilit) sebo_ana_kilit_birak($pdo);
    }
}

function sebo_ana_kilit(PDO $pdo, int $sn = 0): bool
{
    return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql' || (int)$pdo->query("SELECT GET_LOCK('asya_sebo_ana_esleme', $sn)")->fetchColumn() === 1;
}

function sebo_ana_kilit_birak(PDO $pdo): void
{
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') $pdo->query("SELECT RELEASE_LOCK('asya_sebo_ana_esleme')")->fetchColumn();
}

/** Kullanıcının tek düğmeli cevabı: kopma sırasında açılmış kartların hepsi açılır ve aralık kapanır. */
function sebo_ana_soru_onayla(PDO $pdo, int $uid): array
{
    if (!sebo_ana_kilit($pdo, 5)) throw new InvalidArgumentException('Köprü şu an kart açıyor; birkaç saniye sonra yeniden deneyin.');
    try {
        $o = sebo_ana_isle($pdo, 20.0, true, $uid);
        if (!$o['kalan']) sebo_ana_sil($pdo, 'kopma');
    } finally {
        sebo_ana_kilit_birak($pdo);
    }
    if ($o['kartlar']) sebo_pe_eslesmeyen_tekrar($pdo, null, 8.0);
    return $o;
}

/** Kullanıcının kaldırdığı eşlemeler yeniden kendiliğinden işlensin. @return int */
function sebo_ana_haric_temizle(PDO $pdo, int $uid): int
{
    $l = array_keys(sebo_ana_satirlar($pdo, 'haric:'));
    foreach ($l as $a) sebo_ana_sil($pdo, 'haric:' . $a);
    if ($l && function_exists('audit_log_event')) audit_log_event('update', 'sebo_ana_esleme', 0, ['haric' => $l], ['haric' => [], 'kullanici' => $uid]);
    return count($l);
}

/**
 * Özet sekmesi: hangi dönemdeyiz, ne bekliyor. ikiz = açılacak / sorulacak / açılamayan kart kalmadı.
 * @return array{acik:bool,ikiz:bool,sinif:array<string,list<array<string,mixed>>>,birim:list<array<string,mixed>>,acilan:int,kopma:?array{bas:string,son:string}}
 */
function sebo_ana_durum(PDO $pdo): array
{
    $s = ['islenir' => [], 'sorulur' => [], 'hata' => [], 'haric' => [], 'adsiz' => []];
    foreach (sebo_ana_bekleyenler($pdo) as $k) $s[$k['sinif']][] = $k;
    $bn = sebo_ana_satirlar($pdo, 'birim:');
    $birim = array_map(static fn(array $b): array => $b + ['neden' => (string)($bn[(string)$b['id']]['ozet'] ?? '')], stok_hazir($pdo) ? sebo_ana_birim_farklari($pdo) : []);
    $st = $pdo->prepare('SELECT COUNT(*) FROM sebo_esleme WHERE notu LIKE ?');
    $st->execute([SEBO_ANA_ACILDI . '%']);
    return ['acik' => sebo_ana_acik($pdo), 'ikiz' => !$s['islenir'] && !$s['sorulur'] && !$s['hata'], 'sinif' => $s,
        'birim' => $birim, 'acilan' => (int)$st->fetchColumn(), 'kopma' => sebo_ana_kopma($pdo)];
}
