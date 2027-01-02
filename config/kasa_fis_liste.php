<?php
// =========================================================
// config/kasa_fis_liste.php — v783: Kasa Fişleri listesi, SEBO kasa fişi listesinin ikizi (include-only; tek yazması kfl_ikinci_sil'dir)
//
// Satırlar bizim defterdendir (kasa_hareketler); SEBO'ya bağlı fişte Belge No, Ref, Hareket Tipi, Şube ve son işlem bilgisi SEBO aynasından gelir.
// Düzeltilen fişin eski sürümü SEBO'daki gibi ayrı satır değildir; kayıt durur, fişin penceresinde "Önceki hâlleri" altında görünür.
// Köprünün henüz getirmediği sütunlar (M!, İlgi, İ.Ref, MuhFişNo) ve karşılığı bilinmeyen "x" BOŞTUR; tahmin yazılmaz.
// Devir, yürüyen bakiye ve çıktı config/kasa_core.php kasa_defter() + kasa_cikti.php'dedir; burada ikinci bir hesap yoktur.
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }
require_once __DIR__ . '/kasa_fis_sema.php';

const KFL_SATIR_AZAMI = 3000;

/** SEBO sırasıyla 23 sütun: anahtar → [başlık, genişlik, sayısal]. */
function kfl_kolonlar(): array
{
    return [
        'tarih'     => ['Tarih', 74, false],
        'belge_no'  => ['Belge No', 76, true],
        'kod'       => ['Kodu', 62, false],
        'unvan'     => ['Ünvanı', 210, false],
        'islem_tipi'=> ['İşlem Tipi', 74, false],
        'giren'     => ['Giren', 92, true],
        'cikan'     => ['Çıkan', 92, true],
        'aciklama'  => ['Açıklama', 230, false],
        'ozel_kodu' => ['Özel Kodu', 70, false],
        'cari_tipi' => ['Cari Tipi', 74, false],
        'hareket_tipi' => ['Hareket Tipi', 92, false],
        'm'         => ['M!', 26, false],
        'bt'        => ['BT', 30, false],
        'ref'       => ['Ref', 52, true],
        'ilgi'      => ['İlgi', 34, false],
        'i_ref'     => ['İ.Ref', 42, true],
        'tc_ref'    => ['T.Ç. Ref', 56, true],
        'muh_fis'   => ['MuhFişNo', 64, true],
        'sube'      => ['Şube', 70, false],
        'x'         => ['x', 22, false],
        'islem'     => ['İşlem', 78, false],
        'kullanici' => ['Kullanıcı', 78, false],
        'zaman'     => ['İ.Zamanı', 108, false],
    ];
}

/** Gizli doğan sütunlar ("x"in SEBO'daki karşılığı bilinmiyor). */
const KFL_GIZLI = ['x'];

/** Köprü (b) adımına kadar boş kalan sütunlar. */
const KFL_BOS = ['m', 'ilgi', 'i_ref', 'muh_fis'];

/** SEBO hareket tipleri; ayna daha okunmadıysa bilinen altı ad. @return array<int,string> */
function kfl_hareket_tipleri(PDO $pdo): array
{
    $o = [];
    if (function_exists('sebo_kasa_secenekler')) { try { $o = sebo_kasa_secenekler($pdo)['tip']; } catch (PDOException $e) { $o = []; } }
    return $o + [1 => 'GENEL', 2 => 'ŞAHIS', 3 => 'AGRONATURAL', 4 => 'ASYA FRESH', 5 => 'VİRMAN', 6 => 'ÖZEL'];
}

/** Kasanın SEBO'da eşi var mı? (eşi olan kasada yalnız Tahsilat, Tediye ve Virman seçilir) */
function kfl_kasa_esli(PDO $pdo, int $kasaId): bool
{
    try { return function_exists('sebo_kf_esleme') && in_array($kasaId, sebo_kf_esleme($pdo), true); } catch (PDOException $e) { return false; }
}

/** İkinci Sil'le listeden kalkan kayıt mı? */
function kfl_silinmis(PDO $pdo, array $h): bool { return !empty(kf_ek_oku($pdo, kf_ek_sahibi($h))['silindi_at']); }

/** @param list<array> $kasalar @return array{kasa:int,bas:string,belge:string} */
function kfl_suzgec(array $get, array $kasalar, ?array $acik = null): array
{
    $idler = array_map(static fn(array $k): int => (int)$k['id'], $kasalar);
    $kasa = isset($get['kasa']) ? (int)$get['kasa'] : ($acik !== null ? (int)$acik['kasa_id'] : -1);
    if ($kasa !== 0 && !in_array($kasa, $idler, true)) {
        $kasa = 0;
        foreach ($kasalar as $k) if ((int)$k['aktif'] === 1) { $kasa = (int)$k['id']; break; }
    }
    $bas = kasa_tarih_coz($get['bas'] ?? '') ?? date('Y-m-d', strtotime('-30 days'));
    if ($acik !== null && substr((string)$acik['tarih'], 0, 10) < $bas) $bas = substr((string)$acik['tarih'], 0, 10);
    return ['kasa' => $kasa, 'bas' => $bas, 'belge' => is_string($get['belge'] ?? null) ? mb_substr(trim($get['belge']), 0, 30) : ''];
}

/** Anahtar listesine göre tablo satırları. @param list<int> $degerler @return list<array<string,mixed>> */
function kfl_coklu(PDO $pdo, string $sql, array $degerler, array $on = []): array
{
    $o = [];
    foreach (array_chunk(array_values(array_unique(array_filter(array_map('intval', $degerler)))), 500) as $p) {
        $st = $pdo->prepare(str_replace('(?*)', '(' . implode(',', array_fill(0, count($p), '?')) . ')', $sql));
        $st->execute(array_merge($on, $p));
        array_push($o, ...$st->fetchAll(PDO::FETCH_ASSOC));
    }
    return $o;
}

/**
 * Kasa hareketleri → SEBO düzeninde hücreler.
 * @param list<array<string,mixed>> $ham kasa_hareketler satırları (kasa_ad + karsi_kasa_ad + cari_unvan/cari_kod zengin)
 * @return list<array<string,mixed>>
 */
function kfl_hucreler(PDO $pdo, array $ham): array
{
    $es = [];   // defter satırında karşı kasanın adı yoktur
    foreach (kfl_coklu($pdo, 'SELECT h.id, k.ad FROM kasa_hareketler h JOIN kasa_kartlar k ON k.id = h.kasa_id WHERE h.id IN (?*)', array_map(static fn(array $r): int => $r['tur'] === 'virman' && !isset($r['karsi_kasa_ad']) ? (int)$r['bagli_id'] : 0, $ham)) as $k) $es[(int)$k['id']] = (string)$k['ad'];
    $sahip = [];
    foreach ($ham as $r) $sahip[(int)$r['id']] = kf_ek_sahibi($r);
    $ek = kf_ek_toplu($pdo, array_values($sahip));
    $bag = $ayna = $karsi = $rozet = $sube = [];
    if (function_exists('sebo_kf_hazir') && sebo_kf_hazir($pdo)) {
        foreach (kfl_coklu($pdo, 'SELECT fis_id, sebo_ref, belge_no, durum FROM sebo_kasa_bag WHERE fis_id IN (?*)', array_values($sahip)) as $b) $bag[(int)$b['fis_id']] = $b;
        $refler = array_column($bag, 'sebo_ref');
        foreach (kfl_coklu($pdo, 'SELECT * FROM sebo_kasa_hareketleri WHERE sebo_ref IN (?*)', $refler) as $a) $ayna[(int)$a['sebo_ref']] = $a;
        foreach (kfl_coklu($pdo, "SELECT * FROM sebo_kasa_hareketleri WHERE belge_tipi = 'KV' AND etkisiz = 1 AND belge_ref IN (?*)", $refler) as $a) $karsi[(int)$a['belge_ref']] = $a;
        foreach (array_chunk(array_values(array_unique($sahip)), 500) as $p) $rozet += sebo_sg_rozetler($pdo, 'kasa', $p);
        try { foreach ($pdo->query("SELECT sebo_anahtar, ad FROM sebo_kartlar WHERE tur = 'sube'") as $s) $sube[(int)$s['sebo_anahtar']] = (string)$s['ad']; } catch (PDOException $e) { $sube = []; }
    }
    $tipler = kfl_hareket_tipleri($pdo);

    $kalem = [];
    if (kasa_tanim_cari_hazir($pdo)) foreach (kfl_coklu($pdo, 'SELECT id, cari_id FROM kasa_tanimlar WHERE id IN (?*)', array_column($ham, 'kalem_id')) as $k) $kalem[(int)$k['id']] = (int)($k['cari_id'] ?? 0);
    $cariTip = [];
    foreach (kfl_coklu($pdo, 'SELECT id, tip FROM cari_kartlar WHERE id IN (?*)', array_merge(array_column($ham, 'cari_id'), array_values($kalem))) as $c) $cariTip[(int)$c['id']] = (string)$c['tip'];
    $cariTipAd = ['musteri' => 'MÜŞTERİ', 'mustahsil' => 'ÜRETİCİ', 'diger' => 'DİĞER', 'tedarikci' => 'SATICI', 'personel' => 'PERSONEL'] + cari_tipler($pdo, true);
    $kul = [];
    try { foreach (kfl_coklu($pdo, 'SELECT id, username FROM users WHERE id IN (?*)', array_merge(array_column($ham, 'created_by'), array_column($ham, 'iptal_by'))) as $u) $kul[(int)$u['id']] = (string)$u['username']; } catch (PDOException $e) { $kul = []; }
    $zaman = static fn(?string $z): string => $z !== null && preg_match('/^(\d{4})-(\d\d)-(\d\d)[ T](\d\d:\d\d)/', $z, $m) ? "$m[3].$m[2].$m[1] $m[4]" : '';

    $o = [];
    foreach ($ham as $r) {
        $id = (int)$r['id']; $sid = $sahip[$id]; $iptal = $r['durum'] === 'iptal'; $virman = $r['tur'] === 'virman';
        $b = $bag[$sid] ?? null; $e = $ek[$sid] ?? null;
        $a = $b !== null && $b['sebo_ref'] !== null ? ($ayna[(int)$b['sebo_ref']] ?? null) : null;
        if ($a !== null && $sid !== $id) $a = $karsi[(int)$b['sebo_ref']] ?? ['sebo_ref' => null] + $a;   // virmanın karşı kasadaki satırı
        $cariId = (int)($r['cari_id'] ?? 0) ?: ($kalem[(int)($r['kalem_id'] ?? 0)] ?? 0);
        $cari = $cariId > 0 ? kasa_cari_ad($pdo, $cariId) : null;
        $tip = match (true) {
            $virman => 'VİRMAN',
            in_array($r['tur'], ['gelir', 'gider'], true) && $cari === null => $r['tur'] === 'gelir' ? 'GELİR' : 'GİDER',
            $r['tur'] === 'acilis' => 'AÇILIŞ',
            default => $r['yon'] === 'G' ? 'TAHSİL' : 'TEDİYE',
        };
        $para = number_format(cari_kurus($r['tutar']) / 100, 2, ',', '.') . ($r['para_birimi'] !== 'TRY' ? ' ' . $r['para_birimi'] : '');
        $tipRef = (int)($e['hareket_tipi_ref'] ?? 0) ?: (int)($a['hareket_tipi_ref'] ?? 0);
        $duzeltildi = (int)($b['durum'] ?? 0) === 0 && $a !== null && !$iptal;   // son işlem SEBO'dan okunur
        $acik2 = (string)($e['aciklama2'] ?? $a['aciklama2'] ?? $r['evrak_no'] ?? '');
        $rz = $rozet[$sid] ?? null;
        $mf = $a['mf_olustur'] ?? null;
        $ozel = $e !== null && $e['ozel_kodu'] !== null ? (string)$e['ozel_kodu'] : (string)($a['ozel_kodu'] ?? '');
        $o[] = [
            'id' => $id, 'iptal' => $iptal, 'yon' => (string)$r['yon'], 'tur' => $virman ? 'KV' : 'KF', 'virman' => $virman,
            'kurus' => cari_kurus($r['tutar']), 'pb' => (string)$r['para_birimi'],
            'yerel_no' => (string)$r['belge_no'], 'aciklama2' => $acik2, 'kasa_ad' => (string)($r['kasa_ad'] ?? ''),
            'kaynakli' => !empty($r['kaynak_modul']),
            'rozet' => $rz !== null && $rz['sinif'] !== 'st-rozet--sebo' ? $rz : null,
            'hucre' => [
                'tarih' => kasa_tarih_tr((string)$r['tarih']),
                'belge_no' => $b !== null && $b['belge_no'] !== null ? (string)(int)$b['belge_no'] : (string)$r['belge_no'],
                'kod' => (string)($cari['kod'] ?? ''),
                'unvan' => $virman ? (string)($r['karsi_kasa_ad'] ?? $es[(int)$r['bagli_id']] ?? '') : (string)($cari['unvan'] ?? $r['kalem_ad'] ?? ''),
                'islem_tipi' => $tip,
                'giren' => $r['yon'] === 'G' ? $para : '', 'cikan' => $r['yon'] === 'C' ? $para : '',
                'aciklama' => (string)$r['aciklama'],
                'ozel_kodu' => $ozel,
                'cari_tipi' => $cariId > 0 ? tr_buyuk((string)($cariTipAd[$cariTip[$cariId] ?? ''] ?? '')) : '',
                'hareket_tipi' => $tipRef > 0 ? (string)($tipler[$tipRef] ?? '') : ($virman ? 'VİRMAN' : ''),
                'm' => $mf === null ? '' : ((int)$mf !== 0 ? '+' : '-'),
                'bt' => $virman ? 'KV' : 'KF',
                'ref' => (int)($a['sebo_ref'] ?? 0) > 0 ? (string)(int)$a['sebo_ref'] : '',
                'ilgi' => trim((string)($a['ilgi_bt'] ?? '')),
                'i_ref' => (int)($a['ilgi_ref'] ?? 0) > 0 ? (string)(int)$a['ilgi_ref'] : '',
                'tc_ref' => (int)($a['ters_ref'] ?? 0) > 0 ? (string)(int)$a['ters_ref'] : '',
                'muh_fis' => (int)($a['mh_fis_ref'] ?? 0) > 0 ? (string)(int)$a['mh_fis_ref'] : '',
                'sube' => (int)($a['sube_ref'] ?? 0) > 0 ? (string)($sube[(int)$a['sube_ref']] ?? (int)$a['sube_ref']) : '',
                'x' => '',
                'islem' => $iptal ? 'İPTAL' : ($duzeltildi ? (string)$a['user_act'] : 'YENİ KAYIT'),
                'kullanici' => $duzeltildi ? (string)$a['user_name'] : (string)($kul[(int)($iptal ? $r['iptal_by'] : $r['created_by'])] ?? ''),
                'zaman' => $zaman($duzeltildi ? (string)$a['user_time'] : (string)($iptal ? $r['iptal_at'] : $r['created_at'])),
            ],
        ];
    }
    return $o;
}

/**
 * Liste (en yeni üstte). Kasa + başlangıç tarihi; Belge No yazıldıysa tarihe bakılmaz. Düzeltilmiş eski sürümler ve ikinci Sil'le kalkanlar listelenmez.
 * @param array{kasa:int,bas:string,belge:string} $F
 * @return array{satirlar:list<array<string,mixed>>,toplam:int,kesildi:bool}
 */
function kfl_satirlar(PDO $pdo, array $F): array
{
    $sf = ['kasa_id' => $F['kasa']];
    if ($F['belge'] === '') $sf += ['donem' => 'ozel', 'bas' => $F['bas'], 'bit' => ''];
    [$w, $p] = kasa_hareket_where($pdo, $sf, 'tumu');
    $w .= " AND NOT (h.durum = 'iptal' AND COALESCE(h.iptal_neden, '') IN (?, ?))";
    array_push($p, KASA_DUZELTILDI, defined('STOK_FIS_ESKI_SURUM') ? STOK_FIS_ESKI_SURUM : KASA_DUZELTILDI);
    if ($F['belge'] !== '') {
        $w .= " AND (h.belge_no LIKE ? ESCAPE '!'";
        $p[] = '%' . strtr(tr_buyuk($F['belge']), ['!' => '!!', '%' => '!%', '_' => '!_']) . (ctype_digit($F['belge']) ? '' : '%');   // yalnız rakamsa numaranın SONU, değilse içinde geçen
        if (ctype_digit($F['belge']) && function_exists('sebo_kf_hazir') && sebo_kf_hazir($pdo)) {
            $w .= ' OR EXISTS (SELECT 1 FROM sebo_kasa_bag sb WHERE sb.belge_no = ? AND (sb.fis_id = h.id OR sb.fis_id = h.bagli_id))';
            $p[] = (int)$F['belge'];
        }
        $w .= ')';
    }
    if (kf_ek_hazir($pdo)) $w .= " AND NOT EXISTS (SELECT 1 FROM kasa_hareket_ek se WHERE se.silindi_at IS NOT NULL AND (se.hareket_id = h.id OR (h.tur = 'virman' AND se.hareket_id = h.bagli_id)))";
    $st = $pdo->prepare("SELECT h.*, k.kod AS kasa_kod, k.ad AS kasa_ad, k.tip AS kasa_tip, bk.ad AS karsi_kasa_ad FROM kasa_hareketler h JOIN kasa_kartlar k ON k.id = h.kasa_id
        LEFT JOIN kasa_hareketler b ON b.id = h.bagli_id LEFT JOIN kasa_kartlar bk ON bk.id = b.kasa_id WHERE $w ORDER BY h.tarih DESC, h.id DESC LIMIT " . (KFL_SATIR_AZAMI + 1));
    $st->execute($p);
    $ham = $st->fetchAll(PDO::FETCH_ASSOC);
    $kesildi = count($ham) > KFL_SATIR_AZAMI;
    $L = kfl_hucreler($pdo, array_slice($ham, 0, KFL_SATIR_AZAMI));
    return ['satirlar' => $L, 'toplam' => count($L), 'kesildi' => $kesildi];
}

/** Fişin düzeltilmeden önceki hâlleri (aynı kasa türü ve belge no, yeniden eskiye). @return list<array<string,mixed>> */
function kfl_onceki_halleri(PDO $pdo, array $h): array
{
    if ((string)$h['belge_no'] === '') return [];
    $st = $pdo->prepare("SELECT id, tarih, tutar, yon, para_birimi, aciklama, iptal_at FROM kasa_hareketler WHERE belge_no = ? AND id <> ? AND yon = CASE WHEN tur = 'virman' THEN ? ELSE yon END AND durum = 'iptal' AND iptal_neden IN (?, ?) ORDER BY id DESC LIMIT 20");
    $st->execute([(string)$h['belge_no'], (int)$h['id'], (string)$h['yon'], KASA_DUZELTILDI, defined('STOK_FIS_ESKI_SURUM') ? STOK_FIS_ESKI_SURUM : KASA_DUZELTILDI]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** SEBO satır sayacı / belge etiketi: "KF | 184210" (SEBO'da yoksa bizim numaramız). */
function kfl_bag(PDO $pdo, int $fisId): ?array
{
    if (!function_exists('sebo_kf_hazir') || !sebo_kf_hazir($pdo)) return null;
    $b = sebo_sg_bag($pdo, 'kasa', $fisId);
    return $b !== null && $b['sebo_ref'] !== null ? $b + ['ayna' => sebo_sg_ayna($pdo, 'kasa', (int)$b['sebo_ref'])] : null;
}

// ── İkinci Sil ──────────────────────────────────────────────────────────────

/** İkinci Sil neden yapılamaz? null = yapılabilir. Yalnız İptal edilmiş ve engel taşımayan fişte. */
function kfl_ikinci_sil_engeli(PDO $pdo, ?array $h): ?string
{
    if ($h === null || kfl_silinmis($pdo, $h)) return 'Hareket bulunamadı.';
    if (!kasa_gorunur(kasa_kart_oku($pdo, (int)$h['kasa_id']))) return 'Bu kasa aktif deponuzda görünmüyor.';
    if ($h['durum'] !== 'iptal') return 'Fiş önce iptal edilir; ikinci Sil iptal edilmiş fişi listeden kaldırır.';
    if (!empty($h['kaynak_modul'])) return 'Bu hareket başka bir belgeye bağlı; o belgeden silinir.';
    if (!kf_ek_hazir($pdo)) return 'Önce Veritabanı Güncelleme sayfasındaki "Kasa Fişi Ek Alanları" kartı çalıştırılmalı.';
    $b = kfl_bag($pdo, kf_ek_sahibi($h));
    if ($b !== null) {
        $a = $b['ayna'];
        if ($a !== null && (int)$a['silindi'] === 1) return null;   // SEBO'da zaten silinmiş: yerelde listeden kaldırılır
        if ($a !== null && (int)($a['ters_ref'] ?? 0) > 0) return 'Fişin ters kaydı var, silinemez.';
        if ($a !== null && (int)($a['mh_fis_ref'] ?? 0) > 0) return 'Fiş SEBO\'da muhasebeleştirilmiş, silinemez.';
        $tip = trim((string)($a['belge_tipi'] ?? ''));
        $ilgi = trim((string)($a['ilgi_bt'] ?? ''));
        if ($a !== null && $ilgi !== '' && $ilgi !== $tip) return 'Fiş SEBO\'da başka bir belgeye bağlı (' . $ilgi . '), silinemez.';
        if ($a !== null && (int)($a['etkisiz'] ?? 0) !== 0) return 'Virmanın karşı satırı doğrudan silinemez.';
        if (!function_exists('sebo_sg_acik') || sebo_sg_acik($pdo, 'kasa') === null) {
            return 'Bu fiş SEBO\'da iptal edilmiş; kalıcı silmek için SEBO eşitlemesi açık olmalı (ya da SEBO programından silin).';
        }
        $enAz = defined('SEBO_KASA_EK_AJAN') ? SEBO_KASA_EK_AJAN : '1.36.0';
        $s = trim((string)$pdo->query('SELECT ajan_surum FROM sebo_kopru WHERE id = 1')->fetchColumn());
        if ($s !== '' && version_compare($s, $enAz, '<')) {
            return 'Kalıcı silme için köprü programı ' . $enAz . ' ya da yenisi gerekli (şu an ' . $s . '). Yönetici SEBO Eşleme › Köprü sekmesinden yeni paketi kurmalı.';
        }
    }
    return null;
}

/** İkinci Sil: SEBO'ya bağlıysa SEBO'dan silme işi kuyruğa konur (doğrulanınca listeden kalkar); değilse hemen listeden kalkar. Kayıt veritabanında durur. */
function kfl_ikinci_sil(PDO $pdo, int $id, int $uid): array
{
    $h = kasa_hareket_oku($pdo, $id);
    if (($e = kfl_ikinci_sil_engeli($pdo, $h)) !== null) return kasa_hata($e);
    $sahip = kf_ek_sahibi($h);
    $b = kfl_bag($pdo, $sahip);
    if ($b !== null && ($b['ayna'] === null || (int)$b['ayna']['silindi'] !== 1)) {
        return sebo_sg_kasa_sil($pdo, $sahip, $uid);
    }
    kf_ek_yaz($pdo, $sahip, ['silindi_at' => date('Y-m-d H:i:s'), 'silindi_by' => $uid], $uid);
    if (function_exists('audit_log_event')) audit_log_event('delete', 'kasa', $id, null, ['kayit' => 'hareket', 'belge_no' => (string)$h['belge_no'], 'listeden_kaldirildi' => true], $uid);
    return ['ok' => true, 'hata' => null, 'id' => $id, 'belge_no' => (string)$h['belge_no']];
}

// ── Kaydet öncesi ───────────────────────────────────────────────────────────

/**
 * Pencereden gelen kasa fişi girdisini defter girdisine çevirir. Kaleme bağlı fiş (gelir/gider) SEBO'da ve pencerede cari fişi görünür:
 * cari aynı kalırsa kalem korunur, yön dönerse aynı carinin öbür yöndeki kalemi aranır; yoksa fiş düz Tahsilat/Tediye olur.
 */
function kfl_kayit_girdisi(PDO $pdo, array $P, int $id = 0): array
{
    $ekAcik = kf_ek_hazir($pdo);
    $r = $id > 0 ? kasa_hareket_oku($pdo, $id) : null;
    if (is_string($P['aciklama2'] ?? null)) {
        $a2 = trim($P['aciklama2']);
        $kopya = mb_strlen($a2) <= 60 ? $a2 : '';   // SEBO'dan okunan fişte evrak no da böyle dolar (sebo_kf_cevir)
        if (!$ekAcik) $P['evrak_no'] = mb_substr($a2, 0, 60);   // migrate kartı çalışana kadar bugünkü yeri
        elseif ($r === null) $P['evrak_no'] = trim((string)($P['evrak_no'] ?? '')) ?: $kopya;
        else {   // evrak no Açıklama-2'nin kopyasıysa metni izler; elle girilmiş evrak no'ya dokunulmaz
            $e = kf_ek_oku($pdo, kf_ek_sahibi($r));
            $P['evrak_no'] = ($e['aciklama2'] ?? null) !== null && $e['aciklama2'] === (string)$r['evrak_no'] ? $kopya : (string)$r['evrak_no'];
        }
    }
    if ($r === null) return $P;
    $tur = (string)($P['tur'] ?? '');
    if (empty($P['kf_pencere']) || empty($r['kalem_id']) || !in_array($tur, ['cari_tahsilat', 'cari_odeme'], true)) return $P;
    $kalemCari = (int)(kasa_tanim_bul($pdo, (int)$r['kalem_id'])['cari_id'] ?? 0);
    if ($kalemCari <= 0 || (int)($P['cari_id'] ?? 0) !== $kalemCari) return $P;
    $yeni = $tur === 'cari_tahsilat' ? 'gelir' : 'gider';
    $kalem = $yeni === $r['tur'] ? (int)$r['kalem_id'] : sebo_kf_kalem($pdo, $yeni, $kalemCari, 0);
    return $kalem > 0 ? ['tur' => $yeni, 'kalem_id' => (string)$kalem, 'cari_id' => '', 'cari_ara' => ''] + $P : $P;
}

/** SEBO'da eşi olan kasada yalnız Tahsilat, Tediye ve Virman girilir. null = engel yok. */
function kfl_tur_engeli(PDO $pdo, array $P, int $id = 0): ?string
{
    $tur = (string)($P['tur'] ?? '');
    if (!in_array($tur, ['gelir', 'gider', 'acilis'], true) || !kfl_kasa_esli($pdo, (int)($P['kasa_id'] ?? 0))) return null;
    if ($id > 0 && ($r = kasa_hareket_oku($pdo, $id)) !== null && in_array($r['tur'], ['gelir', 'gider', 'acilis'], true)) return null;   // eski kayıt kendi türünde düzeltilebilir
    return 'Bu kasada yalnız Tahsilat, Tediye ve Virman girilir.';
}

// ── Çıktı ───────────────────────────────────────────────────────────────────

/** Ekrandaki liste: ?cikti=yazdir | xlsx */
function kfl_cikti(PDO $pdo, string $tur, array $F, string $kasaAd): never
{
    $kol = array_diff_key(kfl_kolonlar(), array_flip(KFL_GIZLI));
    $L = kfl_satirlar($pdo, $F);
    if ($tur === 'xlsx') {
        require_perm('reports.export');
        export_audit('kasa', 'fis_listesi', 'xlsx', $L['toplam'], ['kasa' => $F['kasa'], 'bas' => $F['bas'], 'belge' => $F['belge']]);
        require_once __DIR__ . '/xlsx_export.php';
        $satirlar = [];
        foreach ($L['satirlar'] as $s) {
            $r = [];
            foreach (array_keys($kol) as $k) $r[] = $k === 'giren' || $k === 'cikan' ? ($s['hucre'][$k] === '' ? '' : $s['kurus'] / 100) : (string)$s['hucre'][$k];
            $satirlar[] = $r;
        }
        $sutun = [];
        foreach ($kol as $k => [$ad]) $sutun[] = ['baslik' => $ad, 'tip' => in_array($k, ['giren', 'cikan'], true) ? 'tutar' : 'metin'];
        xlsx_indir('kasa_fisleri_' . date('Ymd_Hi') . '.xlsx', [['ad' => 'Kasa Fişleri', 'baslik' => 'Kasa Fişleri: ' . $kasaAd, 'aciklama' => $L['toplam'] . ' kayıt', 'sutunlar' => $sutun, 'satirlar' => $satirlar]]);
        exit;
    }
    require_once __DIR__ . '/print_helpers.php';
    render_print_page_start('Kasa Fişleri ' . $kasaAd, 'kasa', 'detail', 'landscape', ['kasa.css']);
    echo '<div class="no-print kasa-yz-arac"><button type="button" onclick="window.print()">Yazdır</button> <button type="button" onclick="window.close()">Kapat</button></div><h2>Kasa Fişleri: ' . h($kasaAd) . '</h2><table class="print-table"><thead><tr>';
    $kol = array_diff_key($kol, array_flip([...KFL_BOS, 'bt', 'tc_ref', 'zaman']));   // A4'e sığan sütunlar
    foreach ($kol as [$ad]) echo '<th>' . h($ad) . '</th>';
    echo '</tr></thead><tbody>';
    foreach ($L['satirlar'] as $s) {
        echo '<tr' . ($s['iptal'] ? ' style="color:#b91c1c"' : '') . '>';
        foreach ($kol as $k => [, , $sayi]) echo '<td' . ($sayi ? ' style="text-align:right"' : '') . '>' . h((string)$s['hucre'][$k]) . '</td>';
        echo '</tr>';
    }
    echo '</tbody></table><p>T.Kayıt: ' . $L['toplam'] . '</p>';
    render_print_page_end(false);
    exit;
}

/**
 * Kasa Özetleri: kasa başına giren, çıkan, kalan (yalnız geçerli hareketler; kasa kartındaki bakiyeyle aynı kural).
 * @param list<array> $kasalar @return array<string,array<string,array{giren:int,cikan:int,kasalar:list<array>}>> para birimi → sınıf
 */
function kfl_ozet(PDO $pdo, array $kasalar): array
{
    $t = [];
    foreach ($pdo->query("SELECT kasa_id, SUM(CASE WHEN yon = 'G' THEN tutar ELSE 0 END) AS g, SUM(CASE WHEN yon = 'C' THEN tutar ELSE 0 END) AS c FROM kasa_hareketler WHERE durum = 'gecerli' GROUP BY kasa_id") as $r) $t[(int)$r['kasa_id']] = [cari_kurus($r['g']), cari_kurus($r['c'])];
    $o = [];
    foreach ($kasalar as $k) {
        [$g, $c] = $t[(int)$k['id']] ?? [0, 0];
        $sinif = $k['tip'] === 'banka' ? 'Banka Hesapları' : 'Ticari Kasa';
        $s = &$o[(string)$k['para_birimi']][$sinif];
        $s ??= ['giren' => 0, 'cikan' => 0, 'kasalar' => []];
        $s['giren'] += $g; $s['cikan'] += $c;
        $s['kasalar'][] = ['ad' => (string)$k['ad'], 'giren' => $g, 'cikan' => $c];
        unset($s);
    }
    foreach ($o as &$p) krsort($p);
    unset($p);
    return cari_pb_sirala($o);
}

/** ?cikti=ozet */
function kfl_ozet_xlsx(PDO $pdo, array $kasalar): never
{
    require_perm('reports.export');
    require_once __DIR__ . '/xlsx_export.php';
    $satir = [];
    foreach (kfl_ozet($pdo, $kasalar) as $pb => $siniflar) {
        $tg = $tc = 0;
        foreach ($siniflar as $ad => $s) {
            $tg += $s['giren']; $tc += $s['cikan'];
            $satir[] = [$ad, $pb, $s['giren'] / 100, $s['cikan'] / 100, ($s['giren'] - $s['cikan']) / 100];
            foreach ($s['kasalar'] as $k) $satir[] = ['   ' . $k['ad'], $pb, $k['giren'] / 100, $k['cikan'] / 100, ($k['giren'] - $k['cikan']) / 100];
        }
        $satir[] = ['GENEL TOPLAM', $pb, $tg / 100, $tc / 100, ($tg - $tc) / 100];
    }
    export_audit('kasa', 'kasa_ozetleri', 'xlsx', count($satir));
    $tutar = static fn(string $b): array => ['baslik' => $b, 'tip' => 'tutar'];
    xlsx_indir('kasa_ozetleri_' . date('Ymd_Hi') . '.xlsx', [['ad' => 'Kasa Özetleri', 'baslik' => 'Kasa Özetleri', 'sutunlar' => [['baslik' => 'Kasa Sınıfı', 'tip' => 'metin'], ['baslik' => 'Döviz', 'tip' => 'metin'], $tutar('Giren'), $tutar('Çıkan'), $tutar('Kalan')], 'satirlar' => $satir]]);
    exit;
}

// ── HTML ────────────────────────────────────────────────────────────────────

function kfl_satir_html(array $s, array $sira, array $gizli, bool $sec): string
{
    $kol = kfl_kolonlar();
    $sinif = array_filter([$s['iptal'] ? 'kf-satir--iptal' : '', $s['virman'] ? 'kf-satir--virman' : ($s['yon'] === 'G' ? 'kf-satir--giris' : 'kf-satir--cikis'), $sec ? 'kf-row-selected' : '']);
    $o = '<tr data-id="' . $s['id'] . '" data-tur="' . h($s['tur']) . '" data-iptal="' . ($s['iptal'] ? '1' : '0') . '" data-kaynakli="' . ($s['kaynakli'] ? '1' : '0') . '" data-belge="' . h($s['hucre']['belge_no']) . '" data-aciklama="'
        . h(trim($s['hucre']['aciklama'] . ($s['aciklama2'] !== '' && $s['aciklama2'] !== $s['hucre']['aciklama'] ? ' · ' . $s['aciklama2'] : ''))) . '" aria-selected="' . ($sec ? 'true' : 'false') . '" class="' . implode(' ', $sinif) . '">';
    foreach ($sira as $k) {
        $v = (string)$s['hucre'][$k];
        $ic = $k === 'islem_tipi' ? '<span class="kf-tip">' . h($v) . '</span>' : h($v);
        if ($k === 'belge_no') {
            if ($s['rozet'] !== null) $ic = '<span class="kf-nokta ' . ($s['rozet']['sinif'] === 'st-rozet--yon' ? 'kf-nokta--yon' : 'kf-nokta--uyari') . '" title="' . h($s['rozet']['metin']) . '" aria-label="' . h($s['rozet']['metin']) . '">●</span> ' . $ic;
        }
        $td = array_filter([$kol[$k][2] ? 'kf-num' : '', $sec && $k === 'tarih' ? 'kf-cell-selected' : '']);
        $o .= '<td data-col="' . h($k) . '"' . ($td ? ' class="' . implode(' ', $td) . '"' : '') . (isset($gizli[$k]) ? ' hidden' : '') . ' data-val="' . h($v) . '">' . $ic . '</td>';
    }
    return $o . '</tr>';
}

/** Tablo gövdesi (canlı yenilemede de bu döner). */
function kfl_govde_html(array $L, array $sira, array $gizli, int $seciliId = 0): string
{
    $o = '';
    foreach ($L['satirlar'] as $i => $s) $o .= kfl_satir_html($s, $sira, $gizli, $seciliId > 0 ? $s['id'] === $seciliId : $i === 0);
    return $o !== '' ? $o : '<tr class="kf-bos-satir"><td colspan="' . count($sira) . '">Kayıt bulunamadı.</td></tr>';
}

/** Ekranın tüm gövdesi. @param list<array> $kasalar */
function kfl_sayfa_html(PDO $pdo, array $F, array $kasalar, array $L, int $seciliId, string $not, string $pencere, string $pencereBaslik, string $hkDugme = ''): string
{
    $kol = kfl_kolonlar(); $sira = array_keys($kol); $gizli = array_flip(KFL_GIZLI);
    $q = ['kasa' => $F['kasa'], 'bas' => $F['bas']] + ($F['belge'] !== '' ? ['belge' => $F['belge']] : []);
    $ekle = kasa_can('create') && array_filter($kasalar, static fn(array $k): bool => (int)$k['aktif'] === 1);
    $sil = kasa_can('delete'); $xls = can('reports.export');
    $kasaOpt = '';
    foreach ($kasalar as $k) $kasaOpt .= '<option value="' . (int)$k['id'] . '"' . ((int)$k['id'] === $F['kasa'] ? ' selected' : '') . '>' . h($k['ad'] . ((int)$k['aktif'] === 1 ? '' : ' (pasif)')) . '</option>';
    $cols = $ths = $bul = $sut = '';
    foreach ($kol as $k => [$ad, $w]) {
        $g = isset($gizli[$k]) ? ' hidden' : '';
        $cols .= '<col data-col="' . $k . '" data-def-w="' . $w . '" style="width:' . $w . 'px"' . $g . '>';
        $ths .= '<th data-col="' . $k . '" title="Sütunları seçmek için çift tıklayın"' . $g . '>' . h($ad) . '<span class="kf-rs" data-rs="' . $k . '"></span></th>';
        $bul .= '<option value="' . $k . '">' . h($ad) . '</option>';
        $sut .= '<label class="kf-sutun-oge"><input type="checkbox" value="' . $k . '"' . ($g === '' ? ' checked' : '') . '><span>' . h($ad) . '</span></label>';
    }
    $dis = static fn(bool $acik): string => $acik ? '' : ' disabled';
    $ilk = $L['satirlar'][0] ?? null;
    foreach ($L['satirlar'] as $s) if ($s['id'] === $seciliId) { $ilk = $s; break; }
    $tarih = static fn(string $ad, string $v, string $id): string => '<input type="date" name="' . $ad . '" id="' . $id . '" value="' . h($v) . '">';
    ob_start(); ?>
<div class="kf-page pt" id="kfPage" data-csrf="<?= h(csrf_token()) ?>" data-can-create="<?= $ekle ? '1' : '0' ?>" data-can-delete="<?= $sil ? '1' : '0' ?>" data-gizli="<?= h(implode(',', KFL_GIZLI)) ?>"<?= kasa_canli($pdo) ? ' data-canli' : '' ?>>
  <?= $not !== '' ? '<div class="flash flash-error" role="alert">' . h($not) . '</div>' : '' ?>
  <div class="kf-top">
    <form class="kf-filtre" id="kfFiltreForm" method="get" action="kasa_fisleri.php">
      <h1 class="kf-baslik">Kasa Fişleri</h1>
      <label class="kf-f-alan"><span>Kasa</span><select name="kasa" id="kfKasa"><?= $kasaOpt ?><option value="0"<?= $F['kasa'] === 0 ? ' selected' : '' ?>>-TÜM KASALAR-</option></select></label>
      <label class="kf-f-alan"><span>Başlangıç Tarihi</span><?= $tarih('bas', $F['bas'], 'kfBas') ?></label>
      <label class="kf-f-alan"><span>Belge No</span><input type="text" name="belge" id="kfBelge" value="<?= h($F['belge']) ?>" maxlength="30" autocomplete="off"></label>
      <button type="submit" class="kf-tb kf-tb-getir">Getir</button>
      <div class="kf-tb-grup" role="toolbar" aria-label="Kasa işlemleri">
        <button type="button" class="kf-tb kf-tb-ekle" data-kf="ekle"<?= $dis((bool)$ekle) ?>>＋ F2 - Ekle</button>
        <button type="button" class="kf-tb" data-kf="cogalt"<?= $dis((bool)$ekle) ?>>📋 Çoğalt</button>
        <button type="button" class="kf-tb kf-tb-sil" data-kf="sil"<?= $dis($sil) ?>>🗑 F3 - Sil</button>
        <button type="button" class="kf-tb" data-kf="bul">🔍 Bul</button>
        <button type="button" class="kf-tb" data-kf="duzelt">✏ Düzelt</button>
        <button type="button" class="kf-tb" data-kf="virman"<?= $dis($ekle && count($kasalar) > 1) ?>>⇄ Virman Fişi</button>
        <button type="button" class="kf-tb" data-kf="ozet">Kasa Özetleri</button>
        <button type="button" class="kf-tb" data-kf="ekstre">Kasa Ekstresi</button>
        <a class="kf-tb" data-kf-cikti href="kasa_fisleri.php?<?= h(http_build_query($q + ['cikti' => 'yazdir'])) ?>" target="_blank" rel="noopener">🖨 Yazdır</a>
        <?php if ($xls): ?><a class="kf-tb kf-tb-xl" data-kf-cikti href="kasa_fisleri.php?<?= h(http_build_query($q + ['cikti' => 'xlsx'])) ?>">📊 Excel</a><?php endif; ?>
      </div>
    </form>
  </div>
  <div id="kfBekleyen"><?= function_exists('sebo_sg_bekleyen_html') ? sebo_sg_bekleyen_html($pdo, 'kasa') : '' ?></div>
  <div class="kf-table-wrap" id="kfListeKol" tabindex="0">
    <table class="kf-table" id="kfListe" aria-label="Kasa fişleri"><colgroup><?= $cols ?></colgroup><thead><tr><?= $ths ?></tr></thead>
      <tbody id="kfGovde"><?= kfl_govde_html($L, $sira, $gizli, $seciliId) ?></tbody></table>
  </div>
  <div class="kf-alt-bar" aria-live="polite"><span class="kf-alt-aciklama">Açıklama: <b id="kfAltAciklama"><?= h($ilk !== null ? trim($ilk['hucre']['aciklama'] . ($ilk['aciklama2'] !== '' && $ilk['aciklama2'] !== $ilk['hucre']['aciklama'] ? ' · ' . $ilk['aciklama2'] : '')) : '') ?></b></span></div>
  <div class="kf-foot"><span>T.Kayıt: <strong id="kfToplam"><?= (int)$L['toplam'] ?></strong><?= $L['kesildi'] ? ' (en yeni ' . KFL_SATIR_AZAMI . ' kayıt)' : '' ?></span><span class="kf-filtreler" id="kfCipler"></span>
    <span class="kf-ipucu-kisa">Çift tık / Enter: Aç · Boşluk: Bul · Sağ tık: İşlemler · Başlığa çift tık: Sütunlar</span></div>

  <div class="kf-ortu" id="kfPencere"<?= $pencere !== '' ? '' : ' hidden' ?>>
    <div class="kf-pencere pm-dialog pt" role="dialog" aria-modal="true" aria-labelledby="kfPencereBaslik">
      <div class="pm-header" id="kfSurukle"><h2 class="pm-title" id="kfPencereBaslik"><?= h($pencereBaslik) ?></h2>
        <div class="mk-win-ctrl"><button type="button" class="mk-win-btn" data-pencere="buyut" title="Büyüt / Küçült" aria-label="Büyüt">□</button><button type="button" class="pm-close" data-pencere="kapat" title="Kapat (Esc)" aria-label="Kapat">✕</button></div></div>
      <div class="pm-body" id="kfPencereGovde"><?= $pencere ?></div>
    </div>
  </div>

  <dialog class="pf-bul-dialog pt" id="kfBulDialog" aria-label="Bul"><form method="dialog" id="kfBulForm">
    <div class="pf-bul-baslik">Bul</div>
    <select id="kfBulKolon" aria-label="Sütun"><?= $bul ?></select>
    <select id="kfBulMod" aria-label="Koşul"><option value="icerir">İçerir</option><option value="esit">Eşittir</option><option value="baslar">İle başlar</option><option value="dolu">Dolu olanlar</option><option value="bos">Boş olanlar</option></select>
    <input type="text" id="kfBulMetin" autocomplete="off" placeholder="Aranacak metin…">
    <div class="pf-bul-dugme"><button type="button" class="btn btn-sm" id="kfBulTemizle">Temizle</button><button type="submit" class="pf-bul-tamam" title="Ara (Enter)">✓</button><button type="button" class="pf-bul-iptal" id="kfBulKapat" title="Vazgeç (Esc)">✕</button></div>
  </form></dialog>

  <dialog class="kf-sutun-dialog pt" id="kfSutunDialog" aria-label="Sütunlar">
    <div class="pm-header"><h3 class="pm-title">Görünür Sütunlar</h3><button type="button" class="pm-close" id="kfSutunKapat" aria-label="Kapat">✕</button></div>
    <div class="kf-sutun-liste" id="kfSutunListe"><?= $sut ?></div>
    <div class="pm-footer"><button type="button" class="btn btn-sm" id="kfSutunSifirla">Varsayılana Dön</button><button type="button" class="btn btn-primary btn-sm" id="kfSutunUygula">Uygula</button></div>
  </dialog>

  <dialog class="kf-sil-dialog pt" id="kfSilDialog" aria-label="Sil"><form method="dialog" id="kfSilForm">
    <div class="pm-header"><h3 class="pm-title">Fişi Sil</h3><button type="button" class="pm-close" id="kfSilKapat" aria-label="Kapat">✕</button></div>
    <div class="kf-sil-govde"><p id="kfSilMetin"></p><p class="kf-hata" id="kfSilHata" role="alert" hidden></p></div>
    <div class="pm-footer"><button type="button" class="btn btn-sm" id="kfSilVazgec">Vazgeç</button><button type="submit" class="btn btn-danger btn-sm" id="kfSilOnay">Sil</button></div>
  </form></dialog>

  <ul class="kf-baglam" id="kfBaglam" role="menu" hidden>
    <li><button type="button" role="menuitem" data-kf="duzelt">✏ Aç / Düzelt</button></li>
    <?php if ($ekle): ?><li><button type="button" role="menuitem" data-kf="cogalt">📋 Çoğalt</button></li><li><button type="button" role="menuitem" data-kf="ekle">＋ Ekle</button></li><?php endif; ?>
    <li><button type="button" role="menuitem" data-kf="bul">🔍 Bul</button></li>
    <li><button type="button" role="menuitem" data-kf="ekstre">Kasa Ekstresi</button></li>
    <?php if ($sil): ?><li class="kf-ayrac" role="separator"></li><li><button type="button" role="menuitem" class="kf-tehlike" data-kf="sil">🗑 Sil</button></li><?php endif; ?>
  </ul>
  <?= $hkDugme ?>
</div>
<?php
    return (string)ob_get_clean();
}

/** Ekranın ortak girdisi: süzgeç, açık hareket (?id=) ve listenin kendisi. */
function kfl_durum(PDO $pdo, array $kasalar): array
{
    $id = max(0, (int)($_GET['id'] ?? 0));
    $acik = $id > 0 ? kasa_hareket_gorunur_oku($pdo, $id) : null;
    if ($acik !== null && kfl_silinmis($pdo, $acik)) $acik = null;
    return [kfl_suzgec($_GET, $kasalar, $acik), $acik, $id > 0 && $acik === null];
}

/** ?parca=pencere · ?parca=canli · ?cikti=yazdir|xlsx|ozet */
function kfl_parca(PDO $pdo): bool
{
    $parca = (string)($_GET['parca'] ?? ''); $cikti = (string)($_GET['cikti'] ?? '');
    if ($parca === '' && $cikti === '') return false;
    $kasalar = kasa_kart_listesi($pdo)['satirlar'];
    if ($parca === 'pencere') {
        $p = kfp_html($pdo, $kasalar, $_GET);
        if ($p === null) { http_response_code(404); echo '<div class="flash flash-error" role="alert">Hareket bulunamadı ya da bu işlem için yetkiniz yok.</div>'; return true; }
        if (!headers_sent()) header('X-Pencere-Baslik: ' . rawurlencode($p[0]));
        echo $p[1];
        return true;
    }
    if ($parca === 'canli' && kasa_canli($pdo)) {
        [$F] = kfl_durum($pdo, $kasalar);
        $html = '<table><tbody>' . kfl_govde_html(kfl_satirlar($pdo, $F), array_keys(kfl_kolonlar()), array_flip(KFL_GIZLI)) . '</tbody></table><div data-bekleyen>' . sebo_sg_bekleyen_html($pdo, 'kasa') . '</div>';
        $iz = md5($html);
        if (!headers_sent()) header('X-Canli-Iz: ' . $iz);
        if (hash_equals($iz, (string)($_GET['iz'] ?? ''))) http_response_code(204); else echo $html;
        return true;
    }
    if ($parca === '' && ($cikti === 'yazdir' || (in_array($cikti, ['xlsx', 'ozet'], true) && can('reports.export')))) {
        require_once __DIR__ . '/xlsx_export.php';
        require_once __DIR__ . '/print_helpers.php';
        if ($cikti === 'ozet') kfl_ozet_xlsx($pdo, $kasalar);
        [$F] = kfl_durum($pdo, $kasalar);
        $ad = 'TÜM KASALAR';
        foreach ($kasalar as $k) if ((int)$k['id'] === $F['kasa']) $ad = (string)$k['ad'];
        kfl_cikti($pdo, $cikti, $F, $ad);
    }
    http_response_code($parca === '' ? 403 : 400);
    return true;
}

/** Sayfa gövdesi (tek dönüş noktası): liste, pencereler ve formların verisi. */
function kfl_ekran(PDO $pdo): string
{
    $kasalar = kasa_kart_listesi($pdo)['satirlar'];
    if (!$kasalar) {
        return '<div class="kasa pt" id="kasa" data-sayfa="fis" data-bos="1">' . kasa_ust_menu('fisler')
            . kasa_bos('Henüz kasa yok', 'Hareket girmek için önce bir kasa ya da banka hesabı tanımlayın.', '<a class="btn btn-primary" href="kasa_tanimlari.php?sekme=kasa&amp;yeni=1">İlk kasanızı ekleyin</a>') . '</div>';
    }
    [$F, $acik, $yok] = kfl_durum($pdo, $kasalar);
    $idler = array_map(static fn(array $k): int => (int)$k['id'], $kasalar);
    $not = $yok ? 'Hareket bulunamadı ya da aktif deponuzda görünmüyor.' : ((int)($_GET['kasa'] ?? 0) > 0 && !in_array((int)$_GET['kasa'], $idler, true) ? 'Bu kasa bulunamadı ya da aktif deponuzda görünmüyor.' : '');

    $p = null;
    if ($acik !== null) $p = kfp_html($pdo, $kasalar, ['id' => (int)$acik['id']]);
    elseif (!empty($_GET['yeni'])) $p = kfp_html($pdo, $kasalar, ['tur' => $_GET['yeni'] === 'virman' ? 'virman' : 'fis', 'kasa' => $F['kasa']]);

    $yaz = kasa_can('create');
    $kv = $cariler = [];
    foreach ($kasalar as $k) if ((int)$k['aktif'] === 1) $kv[] = ['id' => (int)$k['id'], 'ad' => (string)$k['ad'], 'pb' => (string)$k['para_birimi'], 'tip' => (string)$k['tip'], 'bakiye' => (int)$k['bakiye']];
    if ($yaz && cari_hazir($pdo)) foreach (cari_kart_listesi($pdo, ['aktif' => 1])['satirlar'] as $c) $cariler[] = ['id' => (int)$c['id'], 'kod' => (string)$c['kod'], 'unvan' => (string)$c['unvan']];
    $dl = '';
    foreach ($cariler as $c) $dl .= '<option value="' . h($c['kod'] . ' — ' . $c['unvan']) . '"></option>';
    $ek = '<datalist id="kfCariListe">' . $dl . '</datalist>' . kasa_json_script('kfVeri', ['kasalar' => $kv, 'cariler' => $cariler, 'tevsik' => KASA_TEVSIK_SINIRI_KURUS]);
    return kfl_sayfa_html($pdo, $F, $kasalar, kfl_satirlar($pdo, $F), $acik !== null ? (int)$acik['id'] : 0, $not, $p[1] ?? '', $p[0] ?? 'Kasa Fişi', $ek)
        . ($yaz ? hizli_kart_bilesen_html(hizli_kart_secenekler($pdo, ['cari'])) : '');
}
