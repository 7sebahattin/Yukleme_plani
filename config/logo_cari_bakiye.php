<?php
// =========================================================
// config/logo_cari_bakiye.php — Logo Aktarım 5. aşama: cari BAKİYELERİ → cari_hareketler (include-only)
//
// Kurallar (sahip kararı, 05.12.2026 — "A ile devam"):
//  - Geçiş tarihi: 31.08.2026 kapanış bakiyesi AÇILIŞ olur, 01.09.2026 ve sonrası Logo muhasebe fişi satırları TEK TEK hareket olur.
//    Hepsi alınır: fatura, banka, çek, cari fişleri ve ELLE mahsup fişleri (konkordato aktarımının cari hesap bacağı dahil);
//    böylece her carinin bakiyesi Logo'daki güncel bakiyeyle aynı olur.
//  - Kaynak: muhasebe fişlerinin (gl_fis) satırları; satırın hesap kodu bir Logo cari kartının muhasebe koduysa (GL_CODE, yoksa
//    kart kodu) ve o kart bizde bir cari karta bağlıysa (logo_eslesme tur='cari'). Aynı cariye bağlı Logo kartları TOPLANIR.
//  - 420/421 (konkordato borcu) bizim sisteme GELMEZ (cari hesap değil; ayrıca açıkça dışlanır).
//  - Yalnız TL (Logo satırının TL karşılığı). Döviz bilgisi bu adımda gelmez.
//  - Açılış: tur=acilis, tarih 31.08.2026, yön bakiyenin işaretinden (B = cari bize borçlu). Hareketler: borç → borc_dekont,
//    alacak → alacak_dekont; tarih = fiş tarihi, evrak no = Logo fiş no, açıklama = satır açıklaması.
//  - Yazma YALNIZ cari_hareket_ekle() / cari_kaynakli_iptal() ile (cari_core). Ledger değişmez: düzeltme = iptal + yeni satır.
//  - Tekrar çalıştırmak güvenlidir: her satırın istek anahtarı Logo fiş ref + satır sırası + fiş özetinden gelir. Logo'da fiş
//    değişip yeniden yüklenirse eski satırları iptal edilir, yenileri yazılır. Açılış tutarı değişirse eski açılış iptal edilir.
//  - Pasif cariye satır yazılamaz → atlanır, mutabakatta görünür.
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

require_once __DIR__ . '/logo_cari.php';

const LOGO_BAKIYE_KESIM = '2026-08-31';   // bu tarih DAHİL olanlar açılışa toplanır
const LOGO_BAKIYE_PARTI = 1500;           // bir "Aktar" basışında en çok yazılan satır (paylaşımlı sunucu süre sınırı)
const LOGO_BAKIYE_MODUL_ACILIS = 'logo_acilis';   // kaynak: cari_id
const LOGO_BAKIYE_MODUL_FIS = 'logo_fis';         // kaynak: logo_ham.id (muhasebe fişi)

/** Kapı (TEK yer): Logo Aktarım sayfası "Ekle" + cari hareket ekleme. Yönetici her zaman. */
function logo_bakiye_can(): bool
{
    return muhasebe_sayfa_islem_can('cari_logo_aktarim', 'create') && cari_can('create');
}

/** Konkordato borç hesapları (420/421) — cari hesap değildir, asla aktarılmaz. */
function logo_bakiye_dislanan(string $gl): bool
{
    return (bool)preg_match('/^42[01]([.\s-]|$)/', $gl);
}

/**
 * Logo cari kartlarının muhasebe kodu → bizdeki cari id.
 * @return array{harita:array<string,int>, eslesmemis:array<string,string>, cakisan:array<string,true>}
 *   eslesmemis: muhasebe kodu → Logo kart kodu (kart bizde hiçbir cariye bağlı değil: pasif/atlanmış/aktarılmamış)
 *   cakisan: aynı muhasebe kodu bizde FARKLI carilere bağlı (satırları atlanır)
 */
function logo_bakiye_hesap_haritasi(PDO $pdo, int $firma, int $donem): array
{
    $esl = [];
    $st = $pdo->prepare("SELECT logo_ref, hedef_id FROM logo_eslesme WHERE firma_no = ? AND tur = 'cari' AND hedef_tablo = 'cari_kartlar' AND hedef_id IS NOT NULL");
    $st->execute([$firma]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $esl[(int)$r['logo_ref']] = (int)$r['hedef_id'];
    $harita = []; $eslesmemis = []; $cakisan = []; $sonId = 0;
    $st = $pdo->prepare("SELECT id, logo_ref, kod, veri FROM logo_ham WHERE firma_no = ? AND donem_no = ? AND tur = 'cari' AND id > ? ORDER BY id LIMIT 500");
    do {
        $st->execute([$firma, $donem, $sonId]);
        $satirlar = $st->fetchAll(PDO::FETCH_ASSOC);
        foreach ($satirlar as $r) {
            $sonId = (int)$r['id'];
            $v = json_decode((string)$r['veri'], true);
            if (!is_array($v)) continue;
            $kod = logo_metin($v['CODE'] ?? ($r['kod'] ?? ''));
            $gl = logo_metin($v['GL_CODE'] ?? '');
            if ($gl === '') $gl = $kod;
            if ($gl === '' || logo_bakiye_dislanan($gl)) continue;
            $hedef = $esl[(int)$r['logo_ref']] ?? null;
            if ($hedef === null) { if (!isset($harita[$gl])) $eslesmemis[$gl] = $kod; continue; }
            unset($eslesmemis[$gl]);
            if (isset($harita[$gl]) && $harita[$gl] !== $hedef) { $cakisan[$gl] = true; continue; }
            $harita[$gl] = $hedef;
        }
    } while (count($satirlar) === 500);
    foreach (array_keys($cakisan) as $gl) unset($harita[$gl]);
    return ['harita' => $harita, 'eslesmemis' => $eslesmemis, 'cakisan' => $cakisan];
}

/** Logo satırının net tutarı (kuruş): + borç, − alacak. */
function logo_bakiye_satir_kurus(array $t): int
{
    return cari_kurus(is_string($t['DEBIT'] ?? null) ? $t['DEBIT'] : null) - cari_kurus(is_string($t['CREDIT'] ?? null) ? $t['CREDIT'] : null);
}

/**
 * Bütün muhasebe fişlerini tarar: cari başına açılış (kesim dahil) + kesimden sonraki satırlar + eşleşmeyen hesapların bakiyesi.
 * @return array{acilis:array<int,int>, satirlar:list<array>, logo:array<int,int>, eslesmemis:array<string,array{kod:string,bakiye:int,satir:int}>, cakisan:array<string,array{bakiye:int,satir:int}>, kartsiz:array<string,array{bakiye:int,satir:int,acilis?:int}>, fis_var:bool, kart_var:bool}
 *   kartsiz: Logo'da cari KARTI olmayan, ama cari ana hesabı (120/320 …) altındaki hesaplar — aktarılmaz, yalnız bilgi.
 */
function logo_bakiye_tara(PDO $pdo, int $firma, int $donem, string $kesim = LOGO_BAKIYE_KESIM): array
{
    $H = logo_bakiye_hesap_haritasi($pdo, $firma, $donem);
    $harita = $H['harita'];
    $acilis = []; $satirlar = []; $logo = []; $esz = []; $cak = []; $kartsiz = []; $fisVar = false;
    $onek = [];   // bizde cariye bağlı hesapların 3 haneli ana hesapları (120, 320 …): kartı olmayan alt hesapları bilgi için toplanır
    foreach (array_keys($harita) as $g) $onek[substr((string)$g, 0, 3)] = true;
    $st = $pdo->prepare("SELECT id, logo_ref, kod, tarih, ozet_hash, veri FROM logo_ham WHERE firma_no = ? AND donem_no = ? AND tur = 'gl_fis' AND id > ? ORDER BY id LIMIT 500");
    $sonId = 0;
    do {
        $st->execute([$firma, $donem, $sonId]);
        $fisler = $st->fetchAll(PDO::FETCH_ASSOC);
        foreach ($fisler as $r) {
            $sonId = (int)$r['id']; $fisVar = true;
            $tarih = (string)($r['tarih'] ?? '');
            if ($tarih === '') continue;
            $v = json_decode((string)$r['veri'], true);
            if (!is_array($v)) continue;
            $tl = $v['TRANSACTIONS'] ?? [];
            if (is_array($tl) && array_key_exists('TRANSACTION', $tl)) $tl = $tl['TRANSACTION'];
            if (!is_array($tl)) continue;
            if (!array_is_list($tl)) $tl = [$tl];
            $fisNo = logo_metin($v['NUMBER'] ?? ($r['kod'] ?? ''));
            $fisAc = logo_metin($v['NOTES1'] ?? '');
            foreach ($tl as $i => $t) {
                if (!is_array($t)) continue;
                $gl = logo_metin($t['GL_CODE'] ?? '');
                if ($gl === '' || logo_bakiye_dislanan($gl)) continue;
                $k = logo_bakiye_satir_kurus($t);
                if (isset($H['cakisan'][$gl])) { $cak[$gl]['bakiye'] = ($cak[$gl]['bakiye'] ?? 0) + $k; $cak[$gl]['satir'] = ($cak[$gl]['satir'] ?? 0) + 1; continue; }
                $cari = $harita[$gl] ?? null;
                if ($cari === null) {
                    if (isset($H['eslesmemis'][$gl])) {
                        $esz[$gl]['kod'] = $H['eslesmemis'][$gl];
                        $esz[$gl]['bakiye'] = ($esz[$gl]['bakiye'] ?? 0) + $k;
                        $esz[$gl]['satir'] = ($esz[$gl]['satir'] ?? 0) + 1;
                    } elseif (isset($onek[substr($gl, 0, 3)])) {
                        $kartsiz[$gl]['bakiye'] = ($kartsiz[$gl]['bakiye'] ?? 0) + $k;
                        $kartsiz[$gl]['satir'] = ($kartsiz[$gl]['satir'] ?? 0) + 1;
                        if ($tarih <= $kesim) $kartsiz[$gl]['acilis'] = ($kartsiz[$gl]['acilis'] ?? 0) + $k;
                    }
                    continue;
                }
                $logo[$cari] = ($logo[$cari] ?? 0) + $k;
                if ($tarih <= $kesim) { $acilis[$cari] = ($acilis[$cari] ?? 0) + $k; continue; }
                if ($k === 0) continue;
                $ac = logo_metin($t['DESCRIPTION'] ?? '');
                if ($ac === '') $ac = $fisAc;
                $fat = logo_metin($t['INVOICE_NO'] ?? '');
                if ($fat !== '' && mb_stripos($ac, $fat) === false) $ac = trim($ac . ' (BELGE: ' . $fat . ')');
                if (mb_strlen($ac) < 3) $ac = 'LOGO MUHASEBE FİŞİ ' . $fisNo;
                $satirlar[] = [
                    'ham_id' => (int)$r['id'], 'ref' => (int)$r['logo_ref'], 'sira' => (int)$i, 'hash' => substr((string)$r['ozet_hash'], 0, 8),
                    'cari_id' => $cari, 'tarih' => $tarih, 'kurus' => $k, 'evrak' => mb_substr($fisNo, 0, 60), 'aciklama' => mb_substr($ac, 0, 500), 'gl' => $gl,
                ];
            }
        }
    } while (count($fisler) === 500);
    usort($satirlar, static fn(array $a, array $b): int => [$a['tarih'], $a['ref'], $a['sira']] <=> [$b['tarih'], $b['ref'], $b['sira']]);
    ksort($esz, SORT_STRING); ksort($cak, SORT_STRING); ksort($kartsiz, SORT_STRING);
    return ['acilis' => $acilis, 'satirlar' => $satirlar, 'logo' => $logo, 'eslesmemis' => $esz, 'cakisan' => $cak, 'kartsiz' => $kartsiz, 'fis_var' => $fisVar, 'kart_var' => $harita !== [] || $H['eslesmemis'] !== []];
}

/** İstek anahtarları (≤40, ^[A-Za-z0-9_-]+$). Taban anahtar; iptal edilmiş aynı anahtar varsa sonuna R2, R3… eklenir (UNIQUE iptalleri de kapsar). */
function logo_bakiye_anahtar_acilis(int $firma, int $donem, int $cari, int $kurus): string
{
    return 'LA' . $firma . '-' . ($donem % 100) . '-' . $cari . '-' . ($kurus < 0 ? 'A' : 'B') . abs($kurus);
}
function logo_bakiye_anahtar_satir(int $firma, int $donem, array $s): string
{
    return 'LF' . $firma . '-' . ($donem % 100) . '-' . $s['ref'] . '-' . $s['sira'] . '-' . $s['hash'];
}
function logo_bakiye_taban(string $ik): string { return (string)preg_replace('/R\d+$/', '', $ik); }

/**
 * Bu firma/dönemin Logo kaynaklı cari satırları (iptaller dahil).
 * @return array{gecerli:array<string,array{id:int,modul:string,kaynak:int,ik:string}>, tum:array<string,true>}  gecerli: TABAN anahtar → satır
 */
function logo_bakiye_mevcut(PDO $pdo, int $firma, int $donem): array
{
    $on = ['LA' . $firma . '-' . ($donem % 100) . '-', 'LF' . $firma . '-' . ($donem % 100) . '-'];
    $st = $pdo->prepare('SELECT id, istek_anahtari, kaynak_modul, kaynak_id, durum FROM cari_hareketler WHERE kaynak_modul IN (?, ?) AND (istek_anahtari LIKE ? OR istek_anahtari LIKE ?)');
    $st->execute([LOGO_BAKIYE_MODUL_ACILIS, LOGO_BAKIYE_MODUL_FIS, $on[0] . '%', $on[1] . '%']);
    $gecerli = []; $tum = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $ik = (string)$r['istek_anahtari'];
        $tum[$ik] = true;
        if ($r['durum'] === 'gecerli') $gecerli[logo_bakiye_taban($ik)] = ['id' => (int)$r['id'], 'modul' => (string)$r['kaynak_modul'], 'kaynak' => (int)$r['kaynak_id'], 'ik' => $ik];
    }
    return ['gecerli' => $gecerli, 'tum' => $tum];
}

/** Kullanılmamış anahtar: taban, taban R2, R3 … */
function logo_bakiye_bos_anahtar(string $taban, array $tum): string
{
    if (!isset($tum[$taban])) return $taban;
    for ($n = 2; $n < 1000; $n++) if (!isset($tum[$taban . 'R' . $n])) return $taban . 'R' . $n;
    return $taban . 'R' . random_int(1000, 9999);
}

/** Pasif / bulunmayan cari id'leri (bunlara satır yazılamaz). */
function logo_bakiye_yazilamaz(PDO $pdo, array $cariIdler): array
{
    $cariIdler = array_values(array_unique(array_map('intval', $cariIdler)));
    $out = [];
    foreach (array_chunk($cariIdler, 500) as $parca) {
        $st = $pdo->prepare('SELECT id FROM cari_kartlar WHERE aktif = 1 AND id IN (' . implode(',', array_fill(0, count($parca), '?')) . ')');
        $st->execute($parca);
        $aktif = array_flip(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)));
        foreach ($parca as $id) if (!isset($aktif[$id])) $out[$id] = true;
    }
    return $out;
}

/**
 * Plan (HİÇBİR ŞEY YAZMAZ): yazılacak satırlar + iptal edilecek kaynaklar (Logo'da değişmiş fiş / tutarı değişmiş açılış).
 * Fiş içeriği değişince bütün satır anahtarları değişir (özet parçası) → eski satırların tamamı kaynağıyla iptal, yenileri yazılır.
 * @return array{ozet:array, isler:list<array>, iptal:list<array{modul:string,id:int}>, pasif:array<int,true>, tara:array}
 */
function logo_bakiye_plan(PDO $pdo, int $firma, int $donem, string $kesim = LOGO_BAKIYE_KESIM): array
{
    $T = logo_bakiye_tara($pdo, $firma, $donem, $kesim);
    $M = logo_bakiye_mevcut($pdo, $firma, $donem);
    $yazilamaz = logo_bakiye_yazilamaz($pdo, array_keys($T['logo']));
    $isler = []; $gerekli = [];
    $oz = ['cari' => count($T['logo']), 'acilis' => 0, 'acilis_borc' => 0, 'acilis_alacak' => 0, 'satir' => count($T['satirlar']), 'fis' => 0,
        'satir_borc' => 0, 'satir_alacak' => 0, 'yeni' => 0, 'zaten' => 0, 'iptal_fis' => 0, 'iptal_acilis' => 0, 'pasif_cari' => count($yazilamaz), 'pasif_satir' => 0,
        'eslesmemis' => count($T['eslesmemis']), 'eslesmemis_bakiye' => array_sum(array_column($T['eslesmemis'], 'bakiye')), 'cakisan' => count($T['cakisan']), 'kesim' => $kesim,
        'kartsiz' => count($T['kartsiz']), 'kartsiz_bakiye' => array_sum(array_column($T['kartsiz'], 'bakiye')), 'kartsiz_acilis' => array_sum(array_map(static fn(array $x): int => $x['acilis'] ?? 0, $T['kartsiz']))];
    $ekle = static function (string $taban, array $is) use (&$isler, &$gerekli, &$oz, $M, $yazilamaz): void {
        $gerekli[$taban] = true;
        if (isset($M['gecerli'][$taban])) { $oz['zaten']++; return; }
        if (isset($yazilamaz[$is['cari_id']])) { $oz['pasif_satir']++; return; }
        $isler[] = ['ik' => logo_bakiye_bos_anahtar($taban, $M['tum'])] + $is;
    };
    $devirAc = 'LOGO ' . date('d.m.Y', (int)strtotime($kesim)) . ' DEVİR BAKİYESİ';
    foreach ($T['acilis'] as $cari => $k) {
        if ($k === 0) continue;
        $oz['acilis']++;
        if ($k > 0) $oz['acilis_borc'] += $k; else $oz['acilis_alacak'] -= $k;
        $ekle(logo_bakiye_anahtar_acilis($firma, $donem, $cari, $k), ['tur' => 'acilis', 'yon' => $k > 0 ? 'B' : 'A', 'cari_id' => $cari, 'kurus' => abs($k), 'tarih' => $kesim,
            'evrak' => 'LOGO DEVİR', 'aciklama' => $devirAc, 'kaynak' => ['modul' => LOGO_BAKIYE_MODUL_ACILIS, 'id' => $cari]]);
    }
    $fisler = [];
    foreach ($T['satirlar'] as $s) {
        $fisler[$s['ham_id']] = true;
        if ($s['kurus'] > 0) $oz['satir_borc'] += $s['kurus']; else $oz['satir_alacak'] -= $s['kurus'];
        $ekle(logo_bakiye_anahtar_satir($firma, $donem, $s), ['tur' => $s['kurus'] > 0 ? 'borc_dekont' : 'alacak_dekont', 'yon' => null, 'cari_id' => $s['cari_id'],
            'kurus' => abs($s['kurus']), 'tarih' => $s['tarih'], 'evrak' => $s['evrak'], 'aciklama' => $s['aciklama'], 'kaynak' => ['modul' => LOGO_BAKIYE_MODUL_FIS, 'id' => $s['ham_id']]]);
    }
    $oz['fis'] = count($fisler);
    $iptal = [];
    foreach ($M['gecerli'] as $taban => $m) {
        if (isset($gerekli[$taban])) continue;
        $iptal[$m['modul'] . ':' . $m['kaynak']] = ['modul' => $m['modul'], 'id' => $m['kaynak']];
    }
    foreach ($iptal as $x) $oz[$x['modul'] === LOGO_BAKIYE_MODUL_FIS ? 'iptal_fis' : 'iptal_acilis']++;
    $oz['yeni'] = count($isler);
    return ['ozet' => $oz, 'isler' => $isler, 'iptal' => array_values($iptal), 'pasif' => $yazilamaz, 'tara' => $T];
}

/**
 * Aktar: önce iptaller (değişmiş kaynaklar), sonra en çok $enCok satır yazılır. Tekrar basmak güvenlidir; "kalan" > 0 ise yeniden basılır.
 * @return array{ok:bool, yeni:int, zaten:int, iptal:int, pasif:int, hata:int, kalan:int, mesaj:string, hatalar:list<string>}
 */
function logo_bakiye_aktar(PDO $pdo, int $firma, int $donem, int $uid, int $enCok = LOGO_BAKIYE_PARTI): array
{
    $P = logo_bakiye_plan($pdo, $firma, $donem);
    $s = ['ok' => true, 'yeni' => 0, 'zaten' => $P['ozet']['zaten'], 'iptal' => 0, 'pasif' => $P['ozet']['pasif_satir'], 'hata' => 0, 'kalan' => 0, 'mesaj' => '', 'hatalar' => []];
    foreach ($P['iptal'] as $x) {
        $r = cari_kaynakli_iptal($pdo, $x['modul'], $x['id'], $x['modul'] === LOGO_BAKIYE_MODUL_FIS ? 'LOGO FİŞİ DEĞİŞTİ: YENİDEN AKTARILDI' : 'LOGO DEVİR BAKİYESİ DEĞİŞTİ', $uid);
        if (empty($r['ok'])) { $s['hata']++; $s['hatalar'][] = (string)$r['hata']; continue; }
        $s['iptal'] += count($r['iptal_idler']);
    }
    if ($s['iptal'] > 0) $P = logo_bakiye_plan($pdo, $firma, $donem);   // iptal edilen fişlerin güncel satırları artık "yeni"
    $tutar = 0;
    foreach ($P['isler'] as $i => $is) {
        if ($i >= $enCok) { $s['kalan'] = count($P['isler']) - $enCok; break; }
        $g = ['tur' => $is['tur'], 'cari_id' => $is['cari_id'], 'tutar' => number_format($is['kurus'] / 100, 2, ',', ''), 'para_birimi' => 'TRY', 'kur' => '',
            'tarih' => $is['tarih'], 'aciklama' => $is['aciklama'], 'evrak_no' => $is['evrak'], 'istek_anahtari' => $is['ik']];
        if ($is['yon'] !== null) $g['yon'] = $is['yon'];
        $r = cari_hareket_ekle($pdo, $g, $uid, $is['kaynak']);
        if (empty($r['ok'])) { $s['hata']++; if (count($s['hatalar']) < 20) $s['hatalar'][] = (string)$r['hata']; continue; }
        if (!empty($r['tekrar'])) { $s['zaten']++; continue; }
        $s['yeni']++; $tutar += $is['tur'] === 'alacak_dekont' || $is['yon'] === 'A' ? -$is['kurus'] : $is['kurus'];
    }
    $s['ok'] = $s['hata'] === 0;
    $s['mesaj'] = $s['yeni'] . ' cari hareketi yazıldı'
        . ($s['iptal'] ? ', Logo\'da değişen ' . $s['iptal'] . ' eski satır iptal edildi' : '')
        . ($s['zaten'] ? ', ' . $s['zaten'] . ' satır zaten vardı' : '')
        . ($s['pasif'] ? ', pasif cariye ait ' . $s['pasif'] . ' satır atlandı' : '')
        . ($s['hata'] ? ', ' . $s['hata'] . ' satırda hata' : '')
        . ($s['kalan'] ? '. ' . $s['kalan'] . ' satır kaldı: yeniden "Aktar"a basın.' : '.');
    audit_log_event('import', 'logo_bakiye', $firma, null, ['firma' => $firma, 'donem' => $donem, 'yeni' => $s['yeni'], 'iptal' => $s['iptal'], 'zaten' => $s['zaten'],
        'pasif' => $s['pasif'], 'hata' => $s['hata'], 'kalan' => $s['kalan'], 'net_tutar' => $tutar / 100]);
    return $s;
}

/**
 * Mutabakat: cari başına Logo bakiyesi (bütün satırlar) ↔ bizdeki Logo kaynaklı geçerli satırların bakiyesi ↔ carinin genel TL bakiyesi.
 * @return array{satirlar:list<array{cari_id:int,kod:string,unvan:string,aktif:bool,logo:int,bizde:int,genel:int,fark:int}>, ozet:array}
 */
function logo_bakiye_mutabakat(PDO $pdo, int $firma, int $donem, ?array $tara = null): array
{
    $T = $tara ?? logo_bakiye_tara($pdo, $firma, $donem);
    $on = ['LA' . $firma . '-' . ($donem % 100) . '-%', 'LF' . $firma . '-' . ($donem % 100) . '-%'];
    $st = $pdo->prepare("SELECT cari_id, SUM(CASE WHEN yon = 'B' THEN tutar ELSE -tutar END) b FROM cari_hareketler WHERE durum = 'gecerli' AND para_birimi = 'TRY'
        AND kaynak_modul IN (?, ?) AND (istek_anahtari LIKE ? OR istek_anahtari LIKE ?) GROUP BY cari_id");
    $st->execute([LOGO_BAKIYE_MODUL_ACILIS, LOGO_BAKIYE_MODUL_FIS, $on[0], $on[1]]);
    $bizde = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $bizde[(int)$r['cari_id']] = cari_kurus((string)$r['b']);
    $idler = array_values(array_unique(array_merge(array_keys($T['logo']), array_keys($bizde))));
    $genel = []; $kart = [];
    foreach (array_chunk($idler, 500) as $parca) {
        $in = implode(',', array_fill(0, count($parca), '?'));
        $st = $pdo->prepare("SELECT cari_id, SUM(CASE WHEN yon = 'B' THEN tutar ELSE -tutar END) b FROM cari_hareketler WHERE durum = 'gecerli' AND para_birimi = 'TRY' AND cari_id IN ($in) GROUP BY cari_id");
        $st->execute($parca);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $genel[(int)$r['cari_id']] = cari_kurus((string)$r['b']);
        $st = $pdo->prepare("SELECT id, kod, unvan, aktif FROM cari_kartlar WHERE id IN ($in)");
        $st->execute($parca);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $kart[(int)$r['id']] = $r;
    }
    $satirlar = [];
    $oz = ['cari' => 0, 'tutan' => 0, 'tutmayan' => 0, 'logo_borc' => 0, 'logo_alacak' => 0, 'bizde_borc' => 0, 'bizde_alacak' => 0, 'fark_toplam' => 0];
    foreach ($idler as $id) {
        $l = $T['logo'][$id] ?? 0; $b = $bizde[$id] ?? 0;
        if ($l === 0 && $b === 0) continue;
        $k = $kart[$id] ?? null;
        $satirlar[] = ['cari_id' => $id, 'kod' => (string)($k['kod'] ?? ''), 'unvan' => (string)($k['unvan'] ?? ''), 'aktif' => (int)($k['aktif'] ?? 0) === 1,
            'logo' => $l, 'bizde' => $b, 'genel' => $genel[$id] ?? 0, 'fark' => $b - $l];
        $oz['cari']++;
        $oz[$b === $l ? 'tutan' : 'tutmayan']++;
        if ($l > 0) $oz['logo_borc'] += $l; else $oz['logo_alacak'] -= $l;
        if ($b > 0) $oz['bizde_borc'] += $b; else $oz['bizde_alacak'] -= $b;
        $oz['fark_toplam'] += $b - $l;
    }
    usort($satirlar, static fn(array $a, array $b): int => [(int)($a['fark'] === 0), $a['kod']] <=> [(int)($b['fark'] === 0), $b['kod']]);
    return ['satirlar' => $satirlar, 'ozet' => $oz];
}
