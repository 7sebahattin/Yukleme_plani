<?php
// =========================================================
// config/stok_giris_liste.php — Stok Giriş Fişleri: SEBO ikizi tek liste, süzgeç, sütun düzeni, yazdırma ve Excel/CSV çıktısı.
// Birleşik liste: yerel stok_fisler (tur='giris') + henüz bizde açılmamış sebo_stok_giris_fisleri aynası (tekil, çift kayıt yok).
// Eşitleme başlangıç tarihinden eski / eşitleme dışı SEBO fişleri YALNIZ OKUNURDUR: stok_hareketler / cari_hareketler'e asla yazılmaz.
// İkinci Sil ile kaldırılan fişler (stok_giris_kayitlari.durum='silindi') hem fis_id hem sebo_ref üzerinden gizlenir; SEBO'da iptal duran fiş geri gelmez.
// Yalnız GET ve okuma sorguları; yazmalar stok_kaydet.php üzerindendir.
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

require_once __DIR__ . '/stok_giris_kayit.php';
require_once __DIR__ . '/stok_giris_form.php';
require_once __DIR__ . '/kullanici_tercih.php';

const SGL_SAYFA_BOYU = 200;
const SGL_TERCIH_ANAHTAR = 'stok_giris_fisleri.tablo';

/** Bul penceresindeki arama biçimleri (Palet Fişleri / Alış Faturaları ile aynı). */
const SGL_BUL_MOD = [
    'akilli' => 'Akıllı', 'esit' => 'Eşit', 'baslar' => 'İle başlayan', 'biter' => 'İle biten',
    'icerir' => 'İçeren', 'bos' => 'Boş', 'dolu' => 'Dolu',
];

/** SEBO belge tipleri (STOKGIRISFISI.FATURA_TIPI). */
const SGL_BELGE_TIPLERI = [
    '1' => 'Normal', '2' => 'İade', '3' => 'Özel',
];

/**
 * Sütun tanımları (SEBO sırasıyla). varsayilan=false olanlar ilk açılışta Sütunlar menüsünde gizli durur.
 * @return array<string,array{ad:string,tip:string,varsayilan:bool,gen:int}>
 */
function sgl_kolonlar(): array
{
    return [
        'zaman'           => ['ad' => 'İşlem Tarihi',    'tip' => 'zaman', 'varsayilan' => true,  'gen' => 126],
        'belge_no'        => ['ad' => 'Belge No',        'tip' => 'metin', 'varsayilan' => true,  'gen' => 136],
        'ref'             => ['ad' => 'Ref',             'tip' => 'metin', 'varsayilan' => true,  'gen' => 68],
        'cari_unvan'      => ['ad' => 'Cari Ünvanı',     'tip' => 'metin', 'varsayilan' => true,  'gen' => 230],
        'islem'           => ['ad' => 'İşlem',           'tip' => 'metin', 'varsayilan' => true,  'gen' => 82],
        'tarih'           => ['ad' => 'Tarih',           'tip' => 'tarih', 'varsayilan' => true,  'gen' => 92],
        'kullanici'       => ['ad' => 'Kullanıcı',       'tip' => 'metin', 'varsayilan' => true,  'gen' => 104],
        'cari_kod'        => ['ad' => 'Cari Kodu',       'tip' => 'metin', 'varsayilan' => true,  'gen' => 98],
        'fatura_toplami'  => ['ad' => 'Fatura Toplamı',  'tip' => 'tutar', 'varsayilan' => true,  'gen' => 120],
        'odenecek'        => ['ad' => 'Ödenecek Top.',   'tip' => 'tutar', 'varsayilan' => true,  'gen' => 120],
        'brut'            => ['ad' => 'Brüt Toplam',     'tip' => 'tutar', 'varsayilan' => true,  'gen' => 112],
        'indirim'         => ['ad' => 'İndirim',         'tip' => 'tutar', 'varsayilan' => true,  'gen' => 100],
        'matrah'          => ['ad' => 'Matrah',          'tip' => 'tutar', 'varsayilan' => true,  'gen' => 112],
        'kdv'             => ['ad' => 'KDV',             'tip' => 'tutar', 'varsayilan' => true,  'gen' => 96],
        'net'             => ['ad' => 'Net Toplam',      'tip' => 'tutar', 'varsayilan' => true,  'gen' => 116],
        'kalan'           => ['ad' => 'Kalan',           'tip' => 'tutar', 'varsayilan' => true,  'gen' => 112],
        'vade'            => ['ad' => 'Vade',            'tip' => 'tarih', 'varsayilan' => true,  'gen' => 92],
        'sube'            => ['ad' => 'Şube',            'tip' => 'metin', 'varsayilan' => true,  'gen' => 114],
        'aciklama'        => ['ad' => 'Açıklama',        'tip' => 'metin', 'varsayilan' => true,  'gen' => 170],
        'plaka'           => ['ad' => 'Plaka',           'tip' => 'metin', 'varsayilan' => true,  'gen' => 96],
        'irsaliye_no'     => ['ad' => 'İrsaliye No',     'tip' => 'metin', 'varsayilan' => false, 'gen' => 108],
        'irsaliye_tarihi' => ['ad' => 'İrsaliye Tarihi', 'tip' => 'tarih', 'varsayilan' => false, 'gen' => 100],
        'neden'           => ['ad' => 'Giriş Nedeni',    'tip' => 'metin', 'varsayilan' => false, 'gen' => 112],
        'depo'            => ['ad' => 'Depo',            'tip' => 'metin', 'varsayilan' => false, 'gen' => 118],
        'seri'            => ['ad' => 'Seri',            'tip' => 'metin', 'varsayilan' => false, 'gen' => 60],
        'sayfa'           => ['ad' => 'Sayfa',           'tip' => 'metin', 'varsayilan' => false, 'gen' => 64],
        'fatura_tipi'     => ['ad' => 'Belge Tipi',      'tip' => 'metin', 'varsayilan' => false, 'gen' => 86],
        'iade'            => ['ad' => 'İade',            'tip' => 'metin', 'varsayilan' => false, 'gen' => 64],
        'rusum'           => ['ad' => 'Rüsum',           'tip' => 'tutar', 'varsayilan' => false, 'gen' => 96],
        'kdv_tev'         => ['ad' => 'KDV Tev.',        'tip' => 'tutar', 'varsayilan' => false, 'gen' => 96],
        'navlun'          => ['ad' => 'Navlun',          'tip' => 'tutar', 'varsayilan' => false, 'gen' => 96],
        'sigorta'         => ['ad' => 'Sigorta',         'tip' => 'tutar', 'varsayilan' => false, 'gen' => 96],
        'belge_odemesi'   => ['ad' => 'Belge Ödemesi',   'tip' => 'tutar', 'varsayilan' => false, 'gen' => 112],
        'toplam_odeme'    => ['ad' => 'Toplam Ödeme',    'tip' => 'tutar', 'varsayilan' => false, 'gen' => 112],
        'cari_sube'       => ['ad' => 'Cari Şube',       'tip' => 'metin', 'varsayilan' => false, 'gen' => 96],
        'plasiyer'        => ['ad' => 'Plasiyer',        'tip' => 'metin', 'varsayilan' => false, 'gen' => 110],
        'muh_fis'         => ['ad' => 'Muhasebe Fişi',   'tip' => 'metin', 'varsayilan' => false, 'gen' => 96],
        'teslim_yeri'     => ['ad' => 'Teslim Yeri',     'tip' => 'metin', 'varsayilan' => false, 'gen' => 140],
    ];
}

/** İlk açılışta gizli gelen sütunlar (Sütunlar penceresinden açılabilir). @return list<string> */
function sgl_varsayilan_gizli(): array
{
    $o = [];
    foreach (sgl_kolonlar() as $k => $v) if (!$v['varsayilan']) $o[] = $k;
    return $o;
}

/** Sütun genişlikleri (px). @return array<string,int> */
function sgl_varsayilan_gen(): array
{
    $o = [];
    foreach (sgl_kolonlar() as $k => $v) $o[$k] = $v['gen'];
    return $o;
}

/** Kullanıcının sütun düzeni (kayıtlı tercih yoksa varsayılan gizliler uygulanır). @return array{hazir:bool,duzen:array{sira:list<string>,gizli:list<string>,genislik:array<string,int>}} */
function sgl_duzen(PDO $pdo): array
{
    $kollar = array_keys(sgl_kolonlar());
    $uid = (int)((function_exists('current_user') ? current_user() : null)['id'] ?? 0);
    $hazir = $uid > 0 && kt_hazir($pdo);
    $kayitli = $hazir ? kt_oku($pdo, $uid, SGL_TERCIH_ANAHTAR) : null;
    if ($kayitli === null) {
        return ['hazir' => $hazir, 'duzen' => ['sira' => $kollar, 'gizli' => sgl_varsayilan_gizli(), 'genislik' => []]];
    }
    return ['hazir' => $hazir, 'duzen' => kt_tablo_duzen($kollar, $kayitli)];
}

// ── Biçimlendirme ───────────────────────────────────────────────────────────

function sgl_kurus(mixed $v): ?int
{
    return $v === null || $v === '' ? null : (int)round((float)$v * 100);
}

function sgl_gun(?string $t): string
{
    $t = substr(trim((string)$t), 0, 10);
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $t, $m)) return '';
    return $m[3] . '.' . $m[2] . '.' . $m[1];
}

function sgl_zaman(?string $t): string
{
    $t = trim((string)$t);
    if ($t === '') return '';
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/', $t, $m)) return "{$m[3]}.{$m[2]}.{$m[1]} {$m[4]}:{$m[5]}";
    return sgl_gun($t);
}

function sgl_para(?int $kurus, string $pb = 'TRY'): string
{
    if ($kurus === null) return '';
    $simge = ['TRY' => '₺', 'USD' => '$', 'EUR' => '€', 'GBP' => '£'][$pb] ?? ($pb . ' ');
    $s = number_format(abs($kurus) / 100, 2, ',', '.');
    $eksi = $kurus < 0 ? '−' : '';
    return $pb === 'TRY' ? $eksi . $s . ' ' . $simge : $eksi . $simge . $s;
}

function sgl_islem(?string $act, bool $iptal = false): string
{
    if ($iptal) return 'İptal';
    $a = trim((string)$act);
    if ($a === '') return 'Eklendi';
    $f = cari_fold($a);
    if (str_contains($f, 'iptal')) return 'İptal';
    if (str_contains($f, 'degis') || str_contains($f, 'değiş')) return 'Değişti';
    if (str_contains($f, 'eklen')) return 'Eklendi';
    return $a;
}

function sgl_hucre(array $s, string $k, string $tip): string
{
    $v = $s['d'][$k] ?? null;
    if ($v === null || $v === '') return '';
    return match ($tip) {
        'tutar' => sgl_para(is_int($v) ? $v : sgl_kurus($v), (string)($s['pb'] ?? 'TRY')),
        'tarih' => sgl_gun((string)$v),
        'zaman' => sgl_zaman((string)$v),
        default => (string)$v,
    };
}

// ── GET Süzgeç ──────────────────────────────────────────────────────────────

/** @return array{bas:string,bit:string,ara:string,durum:string,neden:int,kol:array<string,array{mod:string,metin:string}>} */
function sgl_filtre(?array $G = null): array
{
    $G ??= $_GET;
    $basRaw = trim((string)($G['bas'] ?? $G['baslangic'] ?? ''));
    $bitRaw = trim((string)($G['bit'] ?? ''));
    $bas = $basRaw !== '' ? (stok_tarih_coz($basRaw) ?? '') : '';
    $bit = $bitRaw !== '' ? (stok_tarih_coz($bitRaw) ?? '') : '';
    $durum = (string)($G['durum'] ?? 'tumu');
    if (!in_array($durum, ['tumu', 'gecerli', 'iptal'], true)) $durum = 'tumu';
    $kollar = sgl_kolonlar();
    $kol = [];
    if (is_array($G['k'] ?? null)) {
        foreach ($G['k'] as $k => $v) {
            if (!is_string($k) || !isset($kollar[$k]) || !is_string($v)) continue;
            $p = explode(':', $v, 2);
            $mod = $p[0] ?? 'akilli';
            $metin = trim($p[1] ?? '');
            if (!isset(SGL_BUL_MOD[$mod])) $mod = 'akilli';
            if ($mod === 'bos' || $mod === 'dolu' || $metin !== '') $kol[$k] = ['mod' => $mod, 'metin' => $metin];
        }
    }
    return [
        'bas' => $bas, 'bit' => $bit,
        'ara' => mb_substr(trim((string)($G['ara'] ?? '')), 0, 100),
        'durum' => $durum, 'neden' => max(0, (int)($G['neden'] ?? 0)), 'kol' => $kol,
    ];
}

/** @return array<string,mixed> */
function sgl_sorgu(array $F, array $ek = []): array
{
    $q = [];
    if (($F['bas'] ?? '') !== '') $q['bas'] = $F['bas'];
    if (($F['bit'] ?? '') !== '') $q['bit'] = $F['bit'];
    if (($F['ara'] ?? '') !== '') $q['ara'] = $F['ara'];
    if (($F['durum'] ?? 'tumu') !== 'tumu') $q['durum'] = $F['durum'];
    if ((int)($F['neden'] ?? 0) > 0) $q['neden'] = (string)(int)$F['neden'];
    if (!empty($F['kol'])) {
        foreach ($F['kol'] as $k => $f) $q['k'][$k] = $f['mod'] . ':' . $f['metin'];
    }
    foreach ($ek as $k => $v) {
        if ($v === '' || $v === null || $v === []) unset($q[$k]);
        else $q[$k] = $v;
    }
    return $q;
}

/** Satır, sütun Bul süzgecine uyuyor mu? */
function sgl_kol_uyar(array $s, array $kol): bool
{
    $tanim = sgl_kolonlar();
    foreach ($kol as $k => $f) {
        $metin = trim(sgl_hucre($s, $k, $tanim[$k]['tip'] ?? 'metin'));
        $mod = $f['mod'];
        $aranan = $f['metin'];
        if ($mod === 'bos') { if ($metin !== '') return false; continue; }
        if ($mod === 'dolu') { if ($metin === '') return false; continue; }
        $m = cari_fold($metin);
        $a = cari_fold($aranan);
        if ($a === '') continue;
        $uy = match ($mod) {
            'esit'   => $m === $a,
            'baslar' => str_starts_with($m, $a),
            'biter'  => str_ends_with($m, $a),
            'icerir' => str_contains($m, $a),
            default  => array_reduce(preg_split('/\s+/u', $a, -1, PREG_SPLIT_NO_EMPTY) ?: [], static fn(bool $ok, string $p): bool => $ok && str_contains($m, $p), true),
        };
        if (!$uy) return false;
    }
    return true;
}

/** Genel ?ara= süzgeci (belge no, cari, açıklama, plaka, irsaliye, ref). */
function sgl_ara_uyar(array $s, string $ara): bool
{
    $a = cari_fold($ara);
    if ($a === '') return true;
    $d = $s['d'];
    $hay = cari_fold(implode(' ', [
        (string)($d['belge_no'] ?? ''), (string)($d['cari_kod'] ?? ''), (string)($d['cari_unvan'] ?? ''),
        (string)($d['aciklama'] ?? ''), (string)($d['plaka'] ?? ''), (string)($d['irsaliye_no'] ?? ''),
        (string)($d['ref'] ?? ''), (string)($d['sube'] ?? ''), (string)($d['depo'] ?? ''), (string)($d['kullanici'] ?? ''),
    ]));
    foreach (preg_split('/\s+/u', $a, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $p) {
        if (!str_contains($hay, $p)) return false;
    }
    return true;
}

// ── Veri Okuma (Birleşik Liste) ─────────────────────────────────────────────

/** sebo_stok_giris_fisleri ayna tablosu kurulu mu? */
function sgl_ayna_hazir(PDO $pdo): bool
{
    return stok_giris_sebo_var($pdo, 'SELECT sebo_ref, tarih, belge_no, cari_ref, fatura_toplami, iptal, silindi FROM sebo_stok_giris_fisleri LIMIT 0');
}

/** Kullanıcı adları (id → ad). @return array<int,string> */
function sgl_kullanicilar(PDO $pdo, array $idler): array
{
    $idler = array_values(array_unique(array_filter(array_map('intval', $idler), static fn(int $i): bool => $i > 0)));
    if (!$idler) return [];
    try {
        $st = $pdo->prepare('SELECT id, username, display_name FROM users WHERE id IN (' . implode(',', array_fill(0, count($idler), '?')) . ')');
        $st->execute($idler);
        $o = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $o[(int)$r['id']] = trim((string)$r['display_name']) !== '' ? (string)$r['display_name'] : (string)$r['username'];
        return $o;
    } catch (PDOException $e) {
        return [];
    }
}

/** SEBO kart adları (cari / sube / depo / stok / ambalaj). @return array<string,array<string,array{kod:string,ad:string}>> */
function sgl_sebo_kartlar(PDO $pdo, array $turler, array $refler): array
{
    $o = [];
    if (!$turler || !$refler || !stok_giris_sebo_var($pdo, 'SELECT tur, sebo_anahtar, kod, ad FROM sebo_kartlar LIMIT 0')) return $o;
    $refStr = array_values(array_unique(array_filter(array_map(static fn($x): string => (int)$x > 0 ? (string)(int)$x : '', $refler))));
    if (!$refStr) return $o;
    $turPl = implode(',', array_fill(0, count($turler), '?'));
    foreach (array_chunk($refStr, 500) as $g) {
        $st = $pdo->prepare("SELECT tur, sebo_anahtar, kod, ad FROM sebo_kartlar WHERE tur IN ($turPl) AND sebo_anahtar IN (" . implode(',', array_fill(0, count($g), '?')) . ')');
        $st->execute([...$turler, ...$g]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $o[(string)$r['tur']][(string)$r['sebo_anahtar']] = ['kod' => trim((string)$r['kod']), 'ad' => trim((string)$r['ad'])];
        }
    }
    return $o;
}

/** SEBO şube ref → yerel depo adı (eşleme varsa). @return array<int,string> */
function sgl_sube_depolari(PDO $pdo): array
{
    if (!stok_giris_sebo_var($pdo, 'SELECT sebo_anahtar, yerel_id FROM sebo_esleme LIMIT 0')) return [];
    try {
        $st = $pdo->query("SELECT e.sebo_anahtar, d.ad FROM sebo_esleme e JOIN depolar d ON d.id = e.yerel_id WHERE e.tur = 'sube'");
        $o = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $o[(int)$r['sebo_anahtar']] = (string)$r['ad'];
        return $o;
    } catch (PDOException $e) {
        return [];
    }
}

/** Depo kısıtlı kullanıcı bu SEBO ayna başlığını görebilir mi? Şubesi yerel depoya eşlenmemiş fişler kısıtlı kullanıcıya görünmez. */
function sgl_ayna_depo_izinli(PDO $pdo, array $baslik, ?array $subeDepo = null): bool
{
    if (user_allowed_depots() === null) return true;
    $subeRef = (int)($baslik['sube_ref'] ?? 0);
    if ($subeRef <= 0) return false;
    $subeDepo ??= sgl_sube_depolari($pdo);
    $depAd = $subeDepo[$subeRef] ?? '';
    return $depAd !== '' && depot_visible_to_user($depAd);
}

/**
 * Birleşik liste: yerel stok giriş fişleri + eşitlemeye girmemiş (tarih öncesi / salt okunur) SEBO aynası fişleri.
 * Bağlı fişler yalnızca bir kez (yerel fiş + SEBO bilgisi zenginleştirilmiş olarak) görünür.
 * @return array{satirlar:list<array<string,mixed>>,toplam_satir:int,sayfa:int,sayfa_say:int,toplamlar:array<string,array{adet:int,brut:int,indirim:int,matrah:int,kdv:int,net:int}>}
 */
function sgl_liste(PDO $pdo, array $F, int $sayfa = 1, int $boy = SGL_SAYFA_BOYU): array
{
    $silinen = sgk_silinenler($pdo);
    $bagHazir = stok_giris_sebo_bag_hazir($pdo);
    $aynaHazir = sgl_ayna_hazir($pdo);

    // 1. Bağlı tüm sebo_ref'ler (çift görünmeyi önler — tarih/süzgeçten bağımsız olarak bağlı ref'ler yerel satırda temsil edilir)
    $bagliRef = [];
    if ($bagHazir) {
        foreach ($pdo->query('SELECT sebo_ref, fis_id FROM sebo_stok_giris_bag WHERE sebo_ref IS NOT NULL AND fis_id IS NOT NULL')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $bagliRef[(int)$r['sebo_ref']] = (int)$r['fis_id'];
        }
    }

    // 2. Yerel stok giriş fişleri
    $w = ["f.tur = 'giris'", "NOT (f.durum = 'iptal' AND f.iptal_neden IN (?, ?))"];
    $p = [STOK_FIS_ESKI_SURUM, STOK_FIS_DUZELTILDI];
    [$dSql, $dPar] = depo_sql_in('f.depo');
    if ($dSql !== '') { $w[] = $dSql; array_push($p, ...$dPar); }
    if ($F['bas'] !== '') { $w[] = 'f.tarih >= ?'; $p[] = $F['bas']; }
    if ($F['bit'] !== '') { $w[] = 'f.tarih <= ?'; $p[] = $F['bit']; }
    if ($F['durum'] !== 'tumu') { $w[] = 'f.durum = ?'; $p[] = $F['durum']; }
    if ($F['neden'] > 0) { $w[] = 'f.neden_id = ?'; $p[] = $F['neden']; }

    $bagSel = $bagHazir ? ', b.sebo_ref AS bag_sebo_ref, b.belge_no AS bag_belge_no' : ', NULL AS bag_sebo_ref, NULL AS bag_belge_no';
    $bagJoin = $bagHazir ? ' LEFT JOIN sebo_stok_giris_bag b ON b.fis_id = f.id' : '';
    $st = $pdo->prepare("SELECT f.id, f.tarih, f.durum, f.para_birimi, f.toplam_tutar, f.toplam_kdv, f.fis_no$bagSel FROM stok_fisler f$bagJoin WHERE " . implode(' AND ', $w));
    $st->execute($p);

    $anahtar = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $fid = (int)$r['id'];
        $sref = $r['bag_sebo_ref'] !== null ? (int)$r['bag_sebo_ref'] : 0;
        if (isset($silinen['fis'][$fid])) continue;
        if ($sref > 0 && isset($silinen['ref'][$sref]) && $r['durum'] === 'iptal') continue;
        $anahtar[] = [
            'kaynak' => 'yerel', 'id' => $fid, 'sebo_ref' => $sref,
            'bag_belge_no' => $r['bag_belge_no'] !== null ? (int)$r['bag_belge_no'] : 0,
            'gun' => substr((string)$r['tarih'], 0, 10),
            'sira_no' => $r['bag_belge_no'] !== null ? (int)$r['bag_belge_no'] : PHP_INT_MAX,
            'iptal' => $r['durum'] === 'iptal', 'pb' => (string)$r['para_birimi'],
        ];
    }

    // 3. Eşitleme dışı / tarih öncesi SEBO ayna fişleri (yalnız okunur; stok/cari yazmaz)
    if ($aynaHazir && $F['neden'] === 0) {
        $aw = ['h.silindi = 0'];
        $ap = [];
        if ($F['bas'] !== '') { $aw[] = 'h.tarih >= ?'; $ap[] = $F['bas']; }
        if ($F['bit'] !== '') { $aw[] = 'h.tarih <= ?'; $ap[] = $F['bit']; }
        if ($F['durum'] === 'gecerli') $aw[] = 'h.iptal = 0';
        elseif ($F['durum'] === 'iptal') $aw[] = 'h.iptal = 1';

        $subeDepo = sgl_sube_depolari($pdo);
        $stA = $pdo->prepare('SELECT h.sebo_ref, h.tarih, h.belge_no, h.sube_ref, h.iptal FROM sebo_stok_giris_fisleri h WHERE ' . implode(' AND ', $aw));
        $stA->execute($ap);
        foreach ($stA->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $ref = (int)$r['sebo_ref'];
            if (isset($bagliRef[$ref]) || isset($silinen['ref'][$ref])) continue;
            if (!sgl_ayna_depo_izinli($pdo, $r, $subeDepo)) continue;
            $anahtar[] = [
                'kaynak' => 'ayna', 'id' => $ref, 'sebo_ref' => $ref,
                'gun' => substr((string)$r['tarih'], 0, 10),
                'sira_no' => (int)($r['belge_no'] ?? 0),
                'iptal' => (int)$r['iptal'] === 1, 'pb' => 'TRY',
            ];
        }
    }

    usort($anahtar, static fn(array $a, array $b): int => [$b['gun'], $b['sira_no'], $b['id']] <=> [$a['gun'], $a['sira_no'], $a['id']]);

    // 4. Bul / Ara süzgeci varsa satırları doldurup süz
    $suzulur = !empty($F['kol']) || $F['ara'] !== '';
    $tam = null;
    if ($suzulur) {
        $tam = [];
        foreach (sgl_satirlar($pdo, $anahtar) as $s) {
            if (!empty($F['kol']) && !sgl_kol_uyar($s, $F['kol'])) continue;
            if ($F['ara'] !== '' && !sgl_ara_uyar($s, $F['ara'])) continue;
            $tam[] = $s;
        }
        $n = count($tam);
    } else {
        $n = count($anahtar);
    }

    $sayfaSay = $boy > 0 ? max(1, (int)ceil($n / $boy)) : 1;
    $sayfa = max(1, min($sayfa, $sayfaSay));
    $satirlar = $tam !== null
        ? ($boy > 0 ? array_slice($tam, ($sayfa - 1) * $boy, $boy) : $tam)
        : sgl_satirlar($pdo, $boy > 0 ? array_slice($anahtar, ($sayfa - 1) * $boy, $boy) : $anahtar);

    $top = [];
    foreach (($tam ?? $satirlar) as $s) {
        if ($s['iptal']) continue;
        $pb = $s['pb'];
        $x = $top[$pb] ?? ['adet' => 0, 'brut' => 0, 'indirim' => 0, 'matrah' => 0, 'kdv' => 0, 'net' => 0];
        $top[$pb] = [
            'adet' => $x['adet'] + 1,
            'brut' => $x['brut'] + (int)($s['d']['brut'] ?? 0),
            'indirim' => $x['indirim'] + (int)($s['d']['indirim'] ?? 0),
            'matrah' => $x['matrah'] + (int)($s['d']['matrah'] ?? 0),
            'kdv' => $x['kdv'] + (int)($s['d']['kdv'] ?? 0),
            'net' => $x['net'] + (int)($s['d']['net'] ?? 0),
        ];
    }
    return ['satirlar' => $satirlar, 'toplam_satir' => $n, 'sayfa' => $sayfa, 'sayfa_say' => $sayfaSay, 'toplamlar' => $top];
}

/** Seçilen anahtar diliminin tam satırlarını doldurur. @return list<array<string,mixed>> */
function sgl_satirlar(PDO $pdo, array $anahtarlar): array
{
    if (!$anahtarlar) return [];
    $yid = []; $aid = []; $bagRef = [];
    foreach ($anahtarlar as $a) {
        if ($a['kaynak'] === 'yerel') {
            $yid[] = (int)$a['id'];
            if ((int)$a['sebo_ref'] > 0) $bagRef[(int)$a['id']] = (int)$a['sebo_ref'];
        } else {
            $aid[] = (int)$a['id'];
        }
    }

    // Yerel fişler
    $yerel = []; $satirTop = []; $cariIdler = [];
    if ($yid) {
        $indVar = stok_indirim_hazir($pdo);
        foreach (array_chunk($yid, 500) as $g) {
            $pl = implode(',', array_fill(0, count($g), '?'));
            $st = $pdo->prepare("SELECT * FROM stok_fisler WHERE id IN ($pl)");
            $st->execute($g);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $yerel[(int)$r['id']] = $r;
                if ($r['cari_id'] !== null && (int)$r['cari_id'] > 0) $cariIdler[] = (int)$r['cari_id'];
            }
            $indSql = $indVar ? ', indirim_orani' : ', NULL AS indirim_orani';
            $stS = $pdo->prepare("SELECT fis_id, miktar, birim_fiyat, tutar, kdv_tutar$indSql FROM stok_fis_satirlar WHERE fis_id IN ($pl)");
            $stS->execute($g);
            foreach ($stS->fetchAll(PDO::FETCH_ASSOC) as $sr) {
                $fid = (int)$sr['fis_id'];
                $br = $sr['birim_fiyat'] !== null ? (int)round((float)$sr['miktar'] * (float)$sr['birim_fiyat'] * 100) : 0;
                $mat = $sr['tutar'] !== null ? cari_kurus($sr['tutar']) : 0;
                $isk = max(0, $br - $mat);
                $kdv = $sr['kdv_tutar'] !== null ? cari_kurus($sr['kdv_tutar']) : 0;
                $x = $satirTop[$fid] ?? ['brut' => 0, 'indirim' => 0, 'matrah' => 0, 'kdv' => 0];
                $satirTop[$fid] = ['brut' => $x['brut'] + $br, 'indirim' => $x['indirim'] + $isk, 'matrah' => $x['matrah'] + $mat, 'kdv' => $x['kdv'] + $kdv];
            }
        }
    }

    // Yerel cariler (cari_core üzerinden)
    $cariler = [];
    if ($cariIdler && function_exists('cari_hazir') && cari_hazir($pdo)) {
        foreach ((cari_kart_listesi($pdo, ['durum' => 'tumu'])['satirlar'] ?? []) as $c) $cariler[(int)$c['id']] = $c;
    }

    // Yerel ek kayıtlar (stok_giris_kayitlari)
    $ekler = $yid ? sgk_kayitlar($pdo, $yid) : [];

    // SEBO ayna başlıkları (hem unlinked hem bağlı yerel fişler için tek sorguda)
    $tumRef = array_values(array_unique([...$aid, ...array_values($bagRef)]));
    $ayna = [];
    if ($tumRef && sgl_ayna_hazir($pdo)) {
        foreach (array_chunk($tumRef, 500) as $g) {
            $st = $pdo->prepare('SELECT * FROM sebo_stok_giris_fisleri WHERE sebo_ref IN (' . implode(',', array_fill(0, count($g), '?')) . ')');
            $st->execute($g);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $ayna[(int)$r['sebo_ref']] = $r;
        }
    }

    // SEBO kart adları
    $kartRefler = [];
    foreach ($ayna as $h) {
        if ((int)($h['cari_ref'] ?? 0) > 0) $kartRefler[] = (int)$h['cari_ref'];
        if ((int)($h['sube_ref'] ?? 0) > 0) $kartRefler[] = (int)$h['sube_ref'];
        if ((int)($h['depo_ref'] ?? 0) > 0) $kartRefler[] = (int)$h['depo_ref'];
    }
    $seboKart = $kartRefler ? sgl_sebo_kartlar($pdo, ['cari', 'sube', 'depo'], $kartRefler) : [];
    $kul = sgl_kullanicilar($pdo, [...array_column($yerel, 'created_by'), ...array_column($yerel, 'iptal_by')]);
    $seboRozet = [];
    if ($yid && function_exists('sebo_sg_rozetler')) {
        foreach (array_chunk($yid, 500) as $g) $seboRozet += sebo_sg_rozetler($pdo, 'giris', $g);
    }

    $o = [];
    foreach ($anahtarlar as $a) {
        if ($a['kaynak'] === 'yerel') {
            $f = $yerel[$a['id']] ?? null;
            if ($f === null) continue;
            $sref = $bagRef[$a['id']] ?? 0;
            $bagNo = (int)($a['bag_belge_no'] ?? 0);
            $h = $sref > 0 ? ($ayna[$sref] ?? null) : null;
            $rz = $seboRozet[$a['id']] ?? null;
            $seboRoz = $rz !== null && ($rz['sinif'] ?? '') !== 'st-rozet--sebo' ? $rz : null;
            $o[] = sgl_satir_yerel($f, $satirTop[$a['id']] ?? null, $cariler[(int)($f['cari_id'] ?? 0)] ?? null, $ekler[$a['id']] ?? null, $h, $seboKart, $kul, $sref, $bagNo, $seboRoz);
        } else {
            $h = $ayna[$a['id']] ?? null;
            if ($h === null) continue;
            $o[] = sgl_satir_ayna($h, $seboKart);
        }
    }
    return $o;
}

function sgl_satir_yerel(array $f, ?array $st, ?array $cari, ?array $ek, ?array $h, array $seboKart, array $kul, int $bagSeboRef = 0, int $bagBelgeNo = 0, ?array $seboRozet = null): array
{
    $iptal = $f['durum'] === 'iptal';
    $ekB = $ek['icerik']['b'] ?? [];
    $matrah = $f['toplam_tutar'] !== null ? cari_kurus($f['toplam_tutar']) : ($st['matrah'] ?? 0);
    $kdv = $f['toplam_kdv'] !== null ? cari_kurus($f['toplam_kdv']) : ($st['kdv'] ?? 0);
    $brut = $st !== null ? $st['brut'] : $matrah;
    $indirim = $st !== null ? $st['indirim'] : 0;
    $net = $matrah + $kdv;
    $odenecek = $net;
    $rusum = 0; $kdvTev = 0; $belgeOdemesi = 0;

    $belgeNo = $bagBelgeNo > 0 ? (string)$bagBelgeNo : (string)$f['fis_no'];
    $ref = $bagSeboRef > 0 ? (string)$bagSeboRef : '';
    $vade = (string)($ekB['vade'] ?? '');
    $irsTarih = (string)($ekB['irsaliye_tarihi'] ?? '');
    $sube = (string)$f['depo'];
    $by = (int)(($iptal ? ($f['iptal_by'] ?? 0) : 0) ?: ($f['created_by'] ?? 0));
    $kullanici = $kul[$by] ?? '';
    $zaman = (string)($iptal ? ($f['iptal_at'] ?? $f['created_at']) : $f['created_at']);
    $islem = $iptal ? 'İptal' : ($ek !== null && !empty($ek['onceki_id']) ? 'Değişti' : 'Eklendi');
    $plaka = (string)($ekB['plaka'] ?? '');
    $teslimYeri = (string)($ekB['teslim_yeri'] ?? '');
    $seri = (string)($ekB['seri'] ?? '');
    $sayfa = (string)($ekB['sayfa'] ?? '');
    $faturaTipi = isset($ekB['fatura_tipi']) ? (SGL_BELGE_TIPLERI[(string)$ekB['fatura_tipi']] ?? (string)$ekB['fatura_tipi']) : '';
    $iade = !empty($ekB['iade']) ? 'İade' : '';
    $navlun = isset($ekB['navlun']) ? sgl_kurus($ekB['navlun']) : null;
    $sigorta = isset($ekB['sigorta']) ? sgl_kurus($ekB['sigorta']) : null;
    $cariSube = (string)($ekB['cari_sube'] ?? '');
    $plasiyer = (string)($ekB['plasiyer'] ?? '');
    $muhFis = '';

    // Bağlı SEBO aynası varsa SEBO'daki okunan alanlar (Belge No, Ref, Vade, İrsaliye Tarihi, Şube, İşlem, Kullanıcı, Zaman) aynadan gelir
    if ($h !== null) {
        $ref = (string)(int)$h['sebo_ref'];
        if ($h['belge_no'] !== null && (int)$h['belge_no'] > 0) $belgeNo = (string)(int)$h['belge_no'];
        if (!empty($h['vade'])) $vade = substr((string)$h['vade'], 0, 10);
        if (!empty($h['irsaliye_tarihi'])) $irsTarih = substr((string)$h['irsaliye_tarihi'], 0, 10);
        if (trim((string)($h['user_name'] ?? '')) !== '') $kullanici = trim((string)$h['user_name']);
        if (!empty($h['user_time'])) $zaman = (string)$h['user_time'];
        if (!$iptal && trim((string)($h['user_act'] ?? '')) !== '') $islem = sgl_islem((string)$h['user_act'], false);
        $sb = $seboKart['sube'][(string)(int)($h['sube_ref'] ?? 0)] ?? null;
        if ($sb !== null && ($sb['ad'] !== '' || $sb['kod'] !== '')) $sube = $sb['ad'] !== '' ? $sb['ad'] : $sb['kod'];
        if ($h['burut_toplam'] !== null) $brut = (int)sgl_kurus($h['burut_toplam']);
        if ($h['indirim_toplami'] !== null) $indirim = (int)sgl_kurus($h['indirim_toplami']);
        if ($h['rusum_toplami'] !== null) $rusum = (int)sgl_kurus($h['rusum_toplami']);
        if ($h['kdv_tev_toplami'] !== null) $kdvTev = (int)sgl_kurus($h['kdv_tev_toplami']);
        if ($h['ilk_tahsilat'] !== null) $belgeOdemesi = (int)sgl_kurus($h['ilk_tahsilat']);
        if ($h['sayfa'] !== null && (string)$h['sayfa'] !== '' && (int)$h['sayfa'] !== 0) $sayfa = (string)$h['sayfa'];
        if ($h['fatura_tipi'] !== null) $faturaTipi = SGL_BELGE_TIPLERI[(string)(int)$h['fatura_tipi']] ?? (string)(int)$h['fatura_tipi'];
        if ((int)($h['iade'] ?? 0) === 1) $iade = 'İade';
    }

    $kalan = $iptal ? 0 : max(0, $odenecek - $belgeOdemesi);
    $veresiye = !$iptal && $odenecek > 0 && $kalan > 0;
    return [
        'kaynak' => 'yerel', 'id' => (int)$f['id'], 'sebo_ref' => $h !== null ? (int)$h['sebo_ref'] : $bagSeboRef,
        'salt_okunur' => false, 'iptal' => $iptal, 'pb' => (string)$f['para_birimi'],
        'aciklama' => trim((string)($f['aciklama'] ?? '')), 'veresiye' => $veresiye,
        'uyari' => !$iptal ? trim((string)($f['uyari'] ?? '')) : '',
        'sebo_rozet' => $seboRozet,
        'd' => [
            'zaman' => $zaman, 'belge_no' => $belgeNo, 'cari_unvan' => (string)($cari['unvan'] ?? ''),
            'islem' => $islem, 'tarih' => substr((string)$f['tarih'], 0, 10), 'kullanici' => $kullanici,
            'cari_kod' => (string)($cari['kod'] ?? ''), 'fatura_toplami' => $net, 'odenecek' => $odenecek,
            'brut' => $brut, 'indirim' => $indirim, 'matrah' => $matrah, 'kdv' => $kdv, 'net' => $net,
            'kalan' => $kalan, 'ref' => $ref, 'vade' => $vade, 'sube' => $sube,
            'aciklama' => trim((string)($f['aciklama'] ?? '')), 'plaka' => $plaka,
            'irsaliye_no' => trim((string)($f['evrak_no'] ?? '')), 'irsaliye_tarihi' => $irsTarih,
            'neden' => (string)($f['neden_ad'] ?? ''), 'depo' => (string)$f['depo'],
            'seri' => $seri, 'sayfa' => $sayfa, 'fatura_tipi' => $faturaTipi, 'iade' => $iade,
            'rusum' => $rusum, 'kdv_tev' => $kdvTev, 'navlun' => $navlun, 'sigorta' => $sigorta,
            'belge_odemesi' => $belgeOdemesi, 'toplam_odeme' => $belgeOdemesi,
            'cari_sube' => $cariSube, 'plasiyer' => $plasiyer, 'muh_fis' => $muhFis, 'teslim_yeri' => $teslimYeri,
        ],
    ];
}

function sgl_satir_ayna(array $h, array $seboKart): array
{
    $iptal = (int)($h['iptal'] ?? 0) === 1;
    $c = $seboKart['cari'][(string)(int)($h['cari_ref'] ?? 0)] ?? null;
    $sb = $seboKart['sube'][(string)(int)($h['sube_ref'] ?? 0)] ?? null;
    $dp = $seboKart['depo'][(string)(int)($h['depo_ref'] ?? 0)] ?? null;
    $ft = sgl_kurus($h['fatura_toplami'] ?? null);
    $od = sgl_kurus($h['belge_toplami'] ?? $h['fatura_toplami'] ?? null);
    $bo = sgl_kurus($h['ilk_tahsilat'] ?? 0) ?? 0;
    $kalan = $iptal ? 0 : ($od !== null ? max(0, $od - $bo) : 0);
    $veresiye = !$iptal && $od !== null && $od > 0 && $kalan > 0;
    return [
        'kaynak' => 'ayna', 'id' => (int)$h['sebo_ref'], 'sebo_ref' => (int)$h['sebo_ref'],
        'salt_okunur' => true, 'iptal' => $iptal, 'pb' => 'TRY',
        'aciklama' => trim((string)($h['aciklama'] ?? '')), 'veresiye' => $veresiye, 'uyari' => '', 'sebo_rozet' => null,
        'd' => [
            'zaman' => (string)($h['user_time'] ?? ''),
            'belge_no' => $h['belge_no'] !== null ? (string)(int)$h['belge_no'] : '',
            'cari_unvan' => $c !== null && $c['ad'] !== '' ? $c['ad'] : ((int)($h['cari_ref'] ?? 0) > 0 ? '#' . (int)$h['cari_ref'] : ''),
            'islem' => sgl_islem((string)($h['user_act'] ?? ''), $iptal),
            'tarih' => substr((string)($h['tarih'] ?? ''), 0, 10),
            'kullanici' => trim((string)($h['user_name'] ?? '')),
            'cari_kod' => (string)($c['kod'] ?? ''),
            'fatura_toplami' => $ft, 'odenecek' => $od,
            'brut' => sgl_kurus($h['burut_toplam'] ?? null),
            'indirim' => sgl_kurus($h['indirim_toplami'] ?? null),
            'matrah' => sgl_kurus($h['matrah_toplami'] ?? null),
            'kdv' => sgl_kurus($h['kdv_toplami'] ?? null),
            'net' => sgl_kurus($h['net_toplam'] ?? null),
            'kalan' => $kalan,
            'ref' => (string)(int)$h['sebo_ref'],
            'vade' => substr((string)($h['vade'] ?? ''), 0, 10),
            'sube' => $sb !== null ? ($sb['ad'] !== '' ? $sb['ad'] : $sb['kod']) : '',
            'aciklama' => trim((string)($h['aciklama'] ?? '')),
            'plaka' => null,   // henüz okunmuyor (köprü adımında gelecek)
            'irsaliye_no' => trim((string)($h['irsaliye_no'] ?? '')),
            'irsaliye_tarihi' => substr((string)($h['irsaliye_tarihi'] ?? ''), 0, 10),
            'neden' => '', 'depo' => $dp !== null ? ($dp['ad'] !== '' ? $dp['ad'] : $dp['kod']) : '',
            'seri' => null, 'sayfa' => (int)($h['sayfa'] ?? 0) > 0 ? (string)(int)$h['sayfa'] : '',
            'fatura_tipi' => $h['fatura_tipi'] !== null ? (SGL_BELGE_TIPLERI[(string)(int)$h['fatura_tipi']] ?? (string)(int)$h['fatura_tipi']) : '',
            'iade' => (int)($h['iade'] ?? 0) === 1 ? 'İade' : '',
            'rusum' => sgl_kurus($h['rusum_toplami'] ?? null),
            'kdv_tev' => sgl_kurus($h['kdv_tev_toplami'] ?? null),
            'navlun' => null, 'sigorta' => null,
            'belge_odemesi' => $bo, 'toplam_odeme' => $bo,
            'cari_sube' => null, 'plasiyer' => null, 'muh_fis' => null, 'teslim_yeri' => null,
        ],
    ];
}

// ── Kısmi Yanıtlar & Çıktılar (?parca= / ?cikti=) ───────────────────────────

/** stok_fis_parca($pdo, 'giris') karşılığı: kısmi yanıt veya çıktı ürettiyse true döner. */
function sgl_parca(PDO $pdo): bool
{
    $cikti = (string)($_GET['cikti'] ?? '');
    if ($cikti !== '') {
        sgl_cikti($pdo, $cikti);
        return true;
    }
    $parca = (string)($_GET['parca'] ?? '');
    if ($parca === '') return false;

    if ($parca === 'kantar_oneri') {
        header('Content-Type: application/json; charset=utf-8');
        $k = stok_kantar_oneri($pdo, max(0, (int)($_GET['kantar_id'] ?? 0)));
        if ($k === null) { http_response_code(404); echo json_encode(['ok' => false, 'hata' => 'Mal kabul fişi bulunamadı.'], JSON_UNESCAPED_UNICODE); return true; }
        echo json_encode(['ok' => true, 'oneri' => $k], JSON_UNESCAPED_UNICODE);
        return true;
    }
    if ($parca === 'liste') {
        header('Content-Type: text/html; charset=utf-8');
        echo sgl_liste_bolumu_html($pdo, sgl_filtre(), []);
        return true;
    }
    if ($parca === 'detay') {
        header('Content-Type: text/html; charset=utf-8');
        echo sgf_pencere_icerik_html($pdo);
        return true;
    }
    if ($parca === 'canli') {
        $F = sgl_filtre();
        $listeHtml = sgl_liste_bolumu_html($pdo, $F, []);
        $detayHtml = ((int)($_GET['id'] ?? 0) > 0 || (int)($_GET['sebo'] ?? 0) > 0) ? sgf_pencere_icerik_html($pdo) : '';
        $iz = substr(hash('sha256', $listeHtml . "\n" . $detayHtml), 0, 16);
        if ((string)($_GET['iz'] ?? '') === $iz) { http_response_code(204); return true; }
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => true, 'iz' => $iz, 'liste' => $listeHtml, 'detay' => $detayHtml], JSON_UNESCAPED_UNICODE);
        return true;
    }
    return false;
}

/** Yazdırma ve Excel / CSV çıktısı (?cikti=liste|csv|xlsx|fis). */
function sgl_cikti(PDO $pdo, string $bicim): void
{
    $F = sgl_filtre();
    if ($bicim === 'csv' || $bicim === 'xlsx') {
        if (!function_exists('can') || !can('reports.export')) forbidden('Dışa aktarma yetkiniz yok.');
        require_once __DIR__ . '/xlsx_export.php';
        $L = sgl_liste($pdo, $F, 1, 0);
        ['duzen' => $duzen] = sgl_duzen($pdo);
        $kollar = sgl_kolonlar();
        $gor = array_values(array_filter($duzen['sira'], static fn(string $k): bool => !in_array($k, $duzen['gizli'], true)));
        if (!$gor) $gor = array_keys($kollar);
        $baslik = array_map(static fn(string $k): string => $kollar[$k]['ad'], $gor);
        $satirlar = [];
        foreach ($L['satirlar'] as $s) {
            if ($s['iptal']) continue;
            $r = [];
            foreach ($gor as $k) {
                $tip = $kollar[$k]['tip'];
                $v = $s['d'][$k] ?? null;
                $r[] = $tip === 'tutar' && $v !== null ? round((int)$v / 100, 2) : sgl_hucre($s, $k, $tip);
            }
            $satirlar[] = $r;
        }
        $ad = 'stok-giris-fisleri-' . date('Y-m-d');
        if (function_exists('export_audit')) export_audit('stok', 'stok_giris_fisleri', $bicim, count($satirlar));
        if ($bicim === 'xlsx') {
            $sutunlar = array_map(static fn(string $k): array => [
                'baslik' => $kollar[$k]['ad'],
                'tip' => match ($kollar[$k]['tip']) { 'tutar' => 'tutar', 'tarih' => 'tarih', default => 'metin' },
            ], $gor);
            xlsx_indir($ad . '.xlsx', [[
                'ad' => 'Stok Giriş Fişleri', 'baslik' => 'Asya Fresh — Stok Giriş Fişleri',
                'aciklama' => count($satirlar) . ' kayıt' . ($F['bas'] !== '' ? ' · Başlangıç: ' . sgl_gun($F['bas']) : ''),
                'sutunlar' => $sutunlar, 'satirlar' => $satirlar,
            ]], 'stok_giris_fisleri.php?' . http_build_query(sgl_sorgu($F, ['cikti' => 'csv'])));
        }
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $ad . '.csv"');
        $out = fopen('php://output', 'wb');
        if ($out !== false) {
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $baslik, ';');
            foreach ($satirlar as $r) fputcsv($out, $r, ';');
            fclose($out);
        }
        return;
    }
    if ($bicim === 'fis') {
        echo sgf_yazdir_html($pdo);
        return;
    }
    // Liste yazdırma (A4 yatay)
    $L = sgl_liste($pdo, $F, 1, 0);
    ['duzen' => $duzen] = sgl_duzen($pdo);
    $kollar = sgl_kolonlar();
    $gor = array_values(array_filter($duzen['sira'], static fn(string $k): bool => !in_array($k, $duzen['gizli'], true)));
    $th = '';
    foreach ($gor as $k) $th .= '<th>' . h($kollar[$k]['ad']) . '</th>';
    $tr = '';
    foreach ($L['satirlar'] as $s) {
        $tr .= '<tr' . ($s['iptal'] ? ' class="iptal"' : '') . '>';
        foreach ($gor as $k) {
            $cls = $kollar[$k]['tip'] === 'tutar' ? ' class="r"' : '';
            $tr .= '<td' . $cls . '>' . h(sgl_hucre($s, $k, $kollar[$k]['tip'])) . '</td>';
        }
        $tr .= '</tr>';
    }
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="tr"><head><meta charset="utf-8"><title>Stok Giriş Fişleri</title><style>'
        . '@page{size:A4 landscape;margin:10mm}body{font:11px/1.35 system-ui,sans-serif;color:#111;margin:0}'
        . '.ust{display:flex;justify-content:space-between;align-items:center;margin-bottom:8px}.ust h1{margin:0;font-size:15px}'
        . '.btn{padding:5px 12px;border:1px solid #0e477c;background:#0e477c;color:#fff;border-radius:4px;cursor:pointer}'
        . 'table{width:100%;border-collapse:collapse}th,td{border:1px solid #cbd5e1;padding:3px 5px;text-align:left;white-space:nowrap}'
        . 'th{background:#0e477c;color:#fff}.r{text-align:right;font-variant-numeric:tabular-nums}.iptal td{background:#c0261c;color:#fff;font-weight:700}'
        . '@media print{.btn{display:none}}</style></head><body>'
        . '<div class="ust"><h1>Stok Giriş Fişleri (' . $L['toplam_satir'] . ' kayıt' . ($F['bas'] !== '' ? ' · ' . h(sgl_gun($F['bas'])) . ' ve sonrası' : '') . ')</h1>'
        . '<button class="btn" onclick="window.print()">Yazdır</button></div>'
        . '<table><thead><tr>' . $th . '</tr></thead><tbody>' . $tr . '</tbody></table></body></html>';
}

// ── Ekran HTML ──────────────────────────────────────────────────────────────

function sgl_url(array $s, array $q = []): string
{
    $p = $s['kaynak'] === 'yerel' ? ['id' => (string)$s['id']] : ['sebo' => (string)$s['id']];
    return 'stok_giris_fisleri.php?' . http_build_query($p + $q);
}

function sgl_satir_html(array $s, array $q, bool $secili, array $sira): string
{
    static $kol = null;
    $kol ??= sgl_kolonlar();
    $url = sgl_url($s, $q);
    $odeme = implode('|', [
        sgl_para($s['d']['belge_odemesi'] ?? 0, $s['pb']),
        sgl_para(0, $s['pb']),
        sgl_para($s['d']['toplam_odeme'] ?? 0, $s['pb']),
        sgl_para($s['d']['kalan'] ?? 0, $s['pb']),
    ]);
    $cls = $s['iptal'] ? 'sg-iptal' : '';
    $o = '<tr data-sg-satir data-url="' . h($url) . '" data-kaynak="' . h($s['kaynak']) . '" data-durum="' . ($s['iptal'] ? 'iptal' : 'gecerli') . '"'
        . ($s['kaynak'] === 'yerel' ? ' data-id="' . (int)$s['id'] . '"' : ' data-sebo-ref="' . (int)$s['id'] . '"')
        . ($s['salt_okunur'] ? ' data-salt-okunur="1"' : '')
        . ' data-belge-no="' . h((string)$s['d']['belge_no']) . '"'
        . ' data-aciklama="' . h($s['aciklama']) . '" data-odeme="' . h($odeme) . '"'
        . ($s['veresiye'] ? ' data-veresiye="1"' : '')
        . ($cls !== '' ? ' class="' . $cls . '"' : '')
        . ' aria-selected="' . ($secili ? 'true' : 'false') . '">';
    foreach ($sira as $k) {
        $v = h(sgl_hucre($s, $k, $kol[$k]['tip']));
        $ek = '';
        if ($k === 'belge_no') {
            $rzHtml = '';
            if (!empty($s['sebo_rozet']) && is_array($s['sebo_rozet'])) {
                $rzCls = ($s['sebo_rozet']['sinif'] ?? '') === 'st-rozet--yon' ? 'sg-rozet--sebo-yon' : 'sg-rozet--sebo-uyari';
                $rzHtml = ' <span class="sg-rozet ' . $rzCls . '">' . h((string)$s['sebo_rozet']['metin']) . '</span>';
            }
            $v = '<a href="' . h($url) . '">' . ($v !== '' ? $v : '—') . '</a>'
                . $rzHtml
                . ($s['uyari'] !== '' ? ' <span class="sg-rozet sg-rozet--uyari" title="' . h($s['uyari']) . '">Eksi stok</span>' : '');
        } elseif ($k === 'cari_unvan' || $k === 'aciklama' || $k === 'teslim_yeri') {
            $ek = ' title="' . $v . '"';
        } elseif ($k === 'odenecek' && $s['d']['odenecek'] === $s['d']['fatura_toplami']) {
            $ek = ' class="sg-ayni"';
        }
        $o .= '<td data-col="' . $k . '"' . $ek . '>' . $v . '</td>';
    }
    return $o . '</tr>';
}

function sgl_cipler_html(array $F): string
{
    $l = [];
    if ($F['bas'] !== '') $l[] = ['Başlangıç: ' . sgl_gun($F['bas']), ['bas' => '']];
    if ($F['bit'] !== '') $l[] = ['Bitiş: ' . sgl_gun($F['bit']), ['bit' => '']];
    if ($F['ara'] !== '') $l[] = ['Ara: “' . $F['ara'] . '”', ['ara' => '']];
    if ($F['durum'] !== 'tumu') $l[] = [$F['durum'] === 'iptal' ? 'Yalnız iptaller' : 'Yalnız geçerliler', ['durum' => '']];
    $kollar = sgl_kolonlar();
    foreach ($F['kol'] as $k => $f) {
        $kalan = array_diff_key($F['kol'], [$k => 1]);
        $kSorgu = [];
        foreach ($kalan as $ck => $cf) $kSorgu[$ck] = $cf['mod'] . ':' . $cf['metin'];
        $l[] = [$kollar[$k]['ad'] . ': ' . SGL_BUL_MOD[$f['mod']] . ($f['metin'] !== '' ? ' “' . $f['metin'] . '”' : ''), ['k' => $kSorgu]];
    }
    if (!$l) return '';
    $o = '';
    foreach ($l as [$m, $ek]) {
        $q = http_build_query(sgl_sorgu($F, $ek));
        $o .= '<span class="pf-filtre-chip">' . h($m) . ' <a href="stok_giris_fisleri.php' . ($q !== '' ? '?' . h($q) : '') . '" aria-label="' . h($m) . ' süzgecini kaldır" title="Süzgeci kaldır">×</a></span>';
    }
    return '<span class="sg-suzulen" id="sgSuzgecler">' . $o . '</span>';
}

function sgl_bul_html(array $F): string
{
    $sorgu = sgl_sorgu($F);
    $kol = '';
    foreach (sgl_kolonlar() as $k => $x) $kol .= '<option value="' . $k . '" data-tip="' . $x['tip'] . '"' . ($k === 'cari_unvan' ? ' selected' : '') . '>' . h($x['ad']) . '</option>';
    $mod = '';
    foreach (SGL_BUL_MOD as $m => $ad) $mod .= '<option value="' . $m . '"' . ($m === 'akilli' ? ' selected' : '') . '>' . h($ad) . '</option>';
    return '<dialog class="pf-dialog pf-bul-dialog sg-bul" id="sgBul" aria-label="Sütunda ara" data-sorgu="' . h((string)json_encode((object)$sorgu, JSON_UNESCAPED_UNICODE)) . '">'
        . '<form method="dialog" autocomplete="off">'
        . '<div class="pf-bul-baslik"><select data-bul-kol aria-label="Aranacak sütun">' . $kol . '<option value="*" data-tip="metin">Her yerde</option></select></div>'
        . '<select data-bul-mod aria-label="Arama biçimi">' . $mod . '<option value="itibaren" data-yalniz="tarih" hidden disabled>Bu tarihten itibaren</option><option value="kadar" data-yalniz="tarih" hidden disabled>Bu tarihe kadar</option></select>'
        . '<input data-bul-metin type="text" maxlength="100" placeholder="Aranacak değer" aria-label="Aranacak değer" enterkeyhint="search">'
        . '<div class="pf-bul-dugme"><button type="submit" class="pf-bul-tamam" aria-label="Uygula">✔</button><button type="button" class="pf-bul-iptal" data-bul-iptal aria-label="Vazgeç">✖</button></div>'
        . '</form></dialog>';
}

/** Üst mavi çubuk (Palet Fişleri ile aynı düzen, renk ve yükseklik). */
function sgl_ust_bar_html(array $F): string
{
    $disa = '';
    $yazUrl = 'stok_giris_fisleri.php?' . http_build_query(sgl_sorgu($F, ['cikti' => 'liste']));
    $disa .= '<a class="pf-tb" href="' . h($yazUrl) . '" target="_blank" rel="noopener" data-sg-arac="yazdir" title="Ekrandaki listeyi yazdırır">⎙ Yazdır</a>';
    if (function_exists('can') && can('reports.export')) {
        require_once __DIR__ . '/xlsx_export.php';
        $csvUrl = 'stok_giris_fisleri.php?' . http_build_query(sgl_sorgu($F, ['cikti' => 'csv']));
        $xlsxUrl = 'stok_giris_fisleri.php?' . http_build_query(sgl_sorgu($F, ['cikti' => 'xlsx']));
        $disa .= export_menu($csvUrl, $xlsxUrl, 'Excel', 'pf-tb pf-tb-xl');
    }
    $ekle = stok_can('create');
    $sil = stok_can('delete');
    $duzelt = $ekle && $sil;
    $kG = '';
    foreach ($F['kol'] as $ck => $cf) $kG .= '<input type="hidden" name="k[' . h($ck) . ']" value="' . h($cf['mod'] . ':' . $cf['metin']) . '">';
    return '<div class="pf-top sg-top"><form class="pf-filtre sg-filtre" id="sgFiltre" method="get" action="stok_giris_fisleri.php">'
        . '<h1 class="sg-baslik">Stok Giriş Fişleri</h1>'
        . '<label class="pf-f-alan">Başlangıç Tarihi <input type="date" name="bas" id="sgBasTarih" value="' . h($F['bas']) . '"></label>'
        . ($F['bit'] !== '' ? '<input type="hidden" name="bit" value="' . h($F['bit']) . '">' : '')
        . ($F['ara'] !== '' ? '<input type="hidden" name="ara" value="' . h($F['ara']) . '">' : '')
        . ($F['durum'] !== 'tumu' ? '<input type="hidden" name="durum" value="' . h($F['durum']) . '">' : '')
        . $kG
        . '<div class="pf-tb-grup" role="toolbar" aria-label="Stok giriş fişi araçları">'
        . $disa
        . ($ekle ? '<button type="button" class="pf-tb" data-sg-arac="cogalt" title="Seçili fişi kopyalar (Ctrl+Shift+D)">⧉ Çoğalt</button>' : '')
        . ($sil ? '<button type="button" class="pf-tb pf-tb-sil" data-sg-arac="sil" title="İlk basış iptal eder, ikinci basış listeden kaldırır (F3)">🗑 F3 - Sil</button>' : '')
        . ($duzelt ? '<button type="button" class="pf-tb" data-sg-arac="duzelt" title="Seçili fişi düzeltir (F4 / çift tık)">✎ Düzelt</button>' : '')
        . '<button type="button" class="pf-tb" data-sg-arac="bul" title="Seçili sütunda arar (Boşluk tuşu)">⌕ Bul</button>'
        . ($ekle ? '<a class="pf-tb pf-tb-ekle" href="stok_giris_fisleri.php?yeni=1" data-sg-arac="ekle" title="Yeni stok giriş fişi (F2)">＋ F2 - Ekle</a>' : '')
        . '</div></form></div>';
}

/** Tablo + alt mavi şerit + sayfalama bölümü (hem ilk çizim hem ?parca=liste için). */
function sgl_liste_bolumu_html(PDO $pdo, array $F, array $acik = []): string
{
    $L = sgl_liste($pdo, $F, max(1, (int)($_GET['s'] ?? 1)));
    $q = sgl_sorgu($F, ['s' => $L['sayfa'] > 1 ? (string)$L['sayfa'] : '']);
    ['hazir' => $kayitli, 'duzen' => $duzen] = sgl_duzen($pdo);
    $kol = sgl_kolonlar();
    $th = '';
    foreach ($duzen['sira'] as $k) {
        $th .= '<th scope="col" data-col="' . $k . '"' . (isset($F['kol'][$k]) ? ' data-suzulu title="Bu sütunda süzgeç var"' : '') . '>' . h($kol[$k]['ad']) . '</th>';
    }
    $gizliStil = implode('', array_map(static fn(string $k): string => '#sgListe [data-col="' . $k . '"]{display:none}', $duzen['gizli']));
    $tr = '';
    $secSatir = null;
    foreach ($L['satirlar'] as $i => $s) {
        $sec = $acik !== []
            ? (($acik['id'] ?? 0) > 0 && $s['kaynak'] === 'yerel' && (int)$s['id'] === (int)$acik['id'])
              || (($acik['sebo'] ?? 0) > 0 && $s['kaynak'] === 'ayna' && (int)$s['id'] === (int)$acik['sebo'])
            : ($i === 0);
        if ($sec) $secSatir = $s;
        $tr .= sgl_satir_html($s, $q, $sec, $duzen['sira']);
    }
    $filtreli = sgl_sorgu($F) !== [];
    $bos = $tr !== '' ? '' : '<div class="sg-bos" id="sgSonucYok">'
        . ($filtreli ? 'Seçilen süzgece uyan stok giriş fişi yok. <a href="stok_giris_fisleri.php">Süzgeçleri temizle</a>'
            : 'Henüz stok giriş fişi yok. Üstteki <b>F2 - Ekle</b> düğmesiyle ilk fişi oluşturabilirsiniz.')
        . '</div>';

    $sayfalar = '';
    if ($L['sayfa_say'] > 1) {
        $say = static fn(int $p, string $et, bool $var): string => $var
            ? '<a class="btn btn-sm" href="' . h('stok_giris_fisleri.php?' . http_build_query(sgl_sorgu($F, ['s' => $p > 1 ? (string)$p : '']))) . '">' . $et . '</a>'
            : '<span class="btn btn-sm" aria-disabled="true">' . $et . '</span>';
        $sayfalar = '<nav class="sg-sayfalar" aria-label="Sayfalar">' . $say($L['sayfa'] - 1, '&#8249; Önceki', $L['sayfa'] > 1) . '<span>' . $L['sayfa'] . ' / ' . $L['sayfa_say'] . '</span>' . $say($L['sayfa'] + 1, 'Sonraki &#8250;', $L['sayfa'] < $L['sayfa_say']) . '</nav>';
    }

    $duzenJson = h((string)json_encode([
        'sunucu' => $kayitli, 'anahtar' => SGL_TERCIH_ANAHTAR, 'yerel' => 'sgTabloDuzen.v1',
        'gen' => sgl_varsayilan_gen(), 'tercih' => $duzen, 'varsayilanGizli' => sgl_varsayilan_gizli(),
    ], JSON_UNESCAPED_UNICODE));

    $aciklama = $secSatir !== null && $secSatir['aciklama'] !== '' ? $secSatir['aciklama'] : '—';
    $pb = $secSatir['pb'] ?? 'TRY';
    $bo = $secSatir !== null ? sgl_para($secSatir['d']['belge_odemesi'] ?? 0, $pb) : '—';
    $do = $secSatir !== null ? sgl_para(0, $pb) : '—';
    $to = $secSatir !== null ? sgl_para($secSatir['d']['toplam_odeme'] ?? 0, $pb) : '—';
    $ka = $secSatir !== null ? sgl_para($secSatir['d']['kalan'] ?? 0, $pb) : '—';
    $veresiye = $secSatir !== null && $secSatir['veresiye'];

    $bekleyen = function_exists('sebo_sg_bekleyen_html') ? sebo_sg_bekleyen_html($pdo, 'giris') : '';

    return '<div class="sg-liste-kol" id="sgListeKol">'
        . sgl_ust_bar_html($F)
        . ($bekleyen !== '' ? '<div class="sg-bekleyen-kap">' . $bekleyen . '</div>' : '')
        . '<style id="sgGizliStil">' . $gizliStil . '</style>'
        . '<div class="sg-kaydir table-wrap" id="sgTabloKap" tabindex="0" aria-label="Stok giriş fişleri listesi"' . ($tr === '' ? ' hidden' : '') . '>'
        . '<table class="sg-tablo tablo-kart" id="sgListe" data-duzen="' . $duzenJson . '">'
        . '<thead><tr>' . $th . '</tr></thead>'
        . kt_genislik_betigi('sgListe', $duzen, sgl_varsayilan_gen())
        . '<tbody>' . $tr . '</tbody></table></div>'
        . $bos
        . '<div class="sg-serit" aria-label="Seçili fiş özeti">'
        . '<span class="sg-serit-aciklama"><b>Açıklama:</b> <span data-sg-aciklama>' . h($aciklama) . '</span></span>'
        . '<span class="sg-serit-odeme">'
        . '<span><b>Belge Ödemesi</b> <span data-sg-odeme="0">' . h($bo) . '</span></span>'
        . '<span><b>Diğer Ödemeler</b> <span data-sg-odeme="1">' . h($do) . '</span></span>'
        . '<span><b>Toplam Ödeme</b> <span data-sg-odeme="2">' . h($to) . '</span></span>'
        . '<span><b>Kalan</b> <span data-sg-odeme="3">' . h($ka) . '</span></span>'
        . '<span class="sg-veresiye" data-sg-veresiye' . ($veresiye ? '' : ' hidden') . '>Veresiye</span>'
        . '</span></div>'
        . '<div class="sg-alt">'
        . '<span>T.Kayıt: <b id="sgSayi">' . $L['toplam_satir'] . '</b></span>'
        . sgl_cipler_html($F)
        . $sayfalar
        . '<span class="sg-durum-mesaj" id="sgDurumMesaj" role="status" aria-live="polite"></span>'
        . '</div>'
        . sgl_bul_html($F)
        . '</div>';
}

/** Tam sayfa gövdesi (stok_fis_sayfa_govde($pdo, 'giris') burayı çağırır). */
function sgl_sayfa_html(PDO $pdo): string
{
    $F = sgl_filtre();
    $id = max(0, (int)($_GET['id'] ?? 0));
    $duzelt = max(0, (int)($_GET['duzelt'] ?? 0));
    $sebo = max(0, (int)($_GET['sebo'] ?? 0));
    $kopya = max(0, (int)($_GET['kopya'] ?? 0));
    $yeni = ($_GET['yeni'] ?? '') === '1';
    $acik = [];
    if ($duzelt > 0) $acik = ['id' => $duzelt];
    elseif ($id > 0) $acik = ['id' => $id];
    elseif ($sebo > 0) $acik = ['sebo' => $sebo];
    $pencereAcik = $acik !== [] || $yeni || $kopya > 0;
    $listeUrl = 'stok_giris_fisleri.php' . (($q = http_build_query(sgl_sorgu($F))) !== '' ? '?' . $q : '');
    $pencereIcerik = $pencereAcik ? sgf_pencere_icerik_html($pdo) : '';

    $sutunDialog = '<dialog class="pf-dialog pf-sutun-dialog" id="sgSutunDialog" aria-label="Görünecek sütunlar">'
        . '<div class="pf-dialog-head"><div><h2>Sütunlar</h2></div><button type="button" class="pf-close" data-sutun="kapat" aria-label="Kapat">&#10005;</button></div>'
        . '<div class="pf-sutun-liste"></div>'
        . '<div class="pf-dialog-foot"><button type="button" class="btn btn-sm" data-sutun="varsayilan">Varsayılan</button><button type="button" class="btn btn-sm" data-sutun="hepsi" style="margin-right:auto">Hepsini Göster</button><button type="button" class="btn btn-sm btn-primary" data-sutun="kapat">Tamam</button></div>'
        . '</dialog>';

    $ilkBoy = function_exists('pf_sayfa_ilk_boy') ? pf_sayfa_ilk_boy('sgPage') : '';
    $canli = function_exists('sebo_sg_acik') && sebo_sg_acik($pdo, 'stok_giris') !== null ? ' data-canli="1"' : '';

    return '<section class="pf-page sg-page" id="sgPage" data-csrf="' . h(csrf_token()) . '" data-liste-url="' . h($listeUrl) . '"'
        . ' data-izin-ekle="' . (stok_can('create') ? '1' : '0') . '" data-izin-sil="' . (stok_can('delete') ? '1' : '0') . '"'
        . ' data-izin-duzelt="' . (stok_can('create') && stok_can('delete') ? '1' : '0') . '"'
        . ' data-kayit-hazir="' . (stok_giris_kayit_hazir($pdo) ? '1' : '0') . '"' . $canli . '>'
        . $ilkBoy
        . sgl_liste_bolumu_html($pdo, $F, $acik)
        . '<div class="pm-overlay sg-ortu" id="sgPencere"' . ($pencereAcik ? '' : ' hidden') . '>'
        . '<div class="pm-dialog sg-pencere pt" role="dialog" aria-modal="false" aria-labelledby="sgPencereBaslik" tabindex="-1">'
        . '<div class="pm-header"><h2 class="pm-title" id="sgPencereBaslik">Stok Giriş Fişi</h2>'
        . '<div class="mk-win-ctrl">'
        . '<button type="button" class="mk-win-btn" data-pencere="kucult" title="Küçült" aria-label="Küçült">—</button>'
        . '<button type="button" class="mk-win-btn" data-pencere="buyut" title="Tam ekran" aria-label="Tam ekran">□</button>'
        . '<a class="pm-close" href="' . h($listeUrl) . '" data-pencere="kapat" aria-label="Kapat">&#10005;</a>'
        . '</div></div>'
        . '<div class="pm-body" data-sg-govde>' . $pencereIcerik . '</div>'
        . '<i class="mk-win-rh mk-win-rh--n" data-dir="n"></i><i class="mk-win-rh mk-win-rh--s" data-dir="s"></i>'
        . '<i class="mk-win-rh mk-win-rh--e" data-dir="e"></i><i class="mk-win-rh mk-win-rh--w" data-dir="w"></i>'
        . '<i class="mk-win-rh mk-win-rh--ne" data-dir="ne"></i><i class="mk-win-rh mk-win-rh--nw" data-dir="nw"></i>'
        . '<i class="mk-win-rh mk-win-rh--se" data-dir="se"></i><i class="mk-win-rh mk-win-rh--sw" data-dir="sw"></i>'
        . '</div></div>'
        . '<div class="sg-dok" id="sgDok" hidden><button type="button" data-pencere="ac">Stok Giriş Fişi</button><button type="button" data-pencere="kapat" aria-label="Kapat">&#10005;</button></div>'
        . $sutunDialog
        . (stok_can('delete') ? sgf_modal_iptal_html($listeUrl) : '')
        . (stok_can('create') ? sgf_modal_kantar_html($pdo) : '')
        . '</section>';
}

function sgl_assets(): void
{
    $vPf = (int)@filemtime(__DIR__ . '/../assets/palet-fisleri.css');
    $vPt = (int)@filemtime(__DIR__ . '/../assets/pencere-tasarim.css');
    $vSg = (int)@filemtime(__DIR__ . '/../assets/stok-giris.css');
    echo '<link rel="stylesheet" href="assets/palet-fisleri.css?v=' . $vPf . '">'
        . '<link rel="stylesheet" media="screen" href="assets/pencere-tasarim.css?v=' . $vPt . '">'
        . '<link rel="stylesheet" href="assets/stok-giris.css?v=' . $vSg . '">';
}

function sgl_scripts(): void
{
    $vD = (int)@filemtime(__DIR__ . '/../assets/stok-giris-duzen.js');
    $vJ = (int)@filemtime(__DIR__ . '/../assets/stok-giris.js');
    echo '<script src="assets/stok-giris-duzen.js?v=' . $vD . '" defer></script>'
        . '<script src="assets/stok-giris.js?v=' . $vJ . '" defer></script>';
}
