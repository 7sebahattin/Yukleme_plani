<?php
// =========================================================
// records.php - Yükleme Planları listesi (v680: tablo Palet Fişleri ile aynı yapıda; sütunlar SEBO araç yüklemesi alanları)
// Üstte Başlangıç Tarihi + araç çubuğu (Yazdır · Excel · Düzelt · Bul · F2-Ekle), hücre seçimi, Bul penceresi, alt toplam kartları.
// En soldaki ▸ alt palet listesini açar; liste tıklanınca istenir (?detay=…), sayfayla birlikte basılmaz.
// Yalnız okur; SEBO'ya yazmaz, veri silmez.
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/kullanici_tercih.php';
require_once __DIR__ . '/config/xlsx_export.php';     // v680: Excel düğmesi (Palet Fişleri gibi)
require_once __DIR__ . '/config/sebo_yukleme_core.php';   // v676: SEBO araç yüklemesi satırları (eşleme açıkken)
require_once __DIR__ . '/config/yukleme_plani_liste.php'; // v680: satır eşlemesi + ▸ detayları
require_once __DIR__ . '/config/sebo_yukleme_kayit.php';  // v686: başlık kayıtları SEBO dışı listeye girmez
require_once __DIR__ . '/config/yukleme_sebo_gorunum.php'; // v700: bizde düzeltilen paletler listede de düzeltilmiş görünür
$auth_user = require_login();
if (!function_exists('muhasebe_sayfa_can') || !muhasebe_sayfa_can('arac_yukleme_fisleri')) { require_perm('records.loading.read'); }

// Sütun genişliği/sırası/gizli: KULLANICI BAZINDA (kullanici_tercihleri). Tablo kurulu değilse istemci tarayıcıya düşer.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'tercih_kaydet') {
    header('Content-Type: application/json; charset=utf-8');
    csrf_check($_POST['csrf'] ?? null);
    $anahtar = (string)($_POST['anahtar'] ?? '');
    $deger   = json_decode((string)($_POST['deger'] ?? ''), true);
    if (!kt_hazir(db())) { echo json_encode(['ok' => true, 'sunucu' => false]); exit; }
    $ok = $anahtar === 'records.tablo.v3' && kt_yaz(db(), (int)($auth_user['id'] ?? 0), $anahtar, $deger);
    if (!$ok) http_response_code(400);
    echo json_encode(['ok' => $ok, 'sunucu' => true, 'hata' => $ok ? '' : 'Tercih kaydedilemedi.'], JSON_UNESCAPED_UNICODE);
    exit;
}

const REC_PER_PAGE = 250;

// v676 (sahip kararı "Araç yüklemesi başına"): SEBO palet eşlemesi açıkken her canlı SEBO araç yüklemesi tek satırdır;
// palet fişine bağlı (her palet fişi için açılmış) kayıtlar ayrı satır olmaz. SEBO dışı kayıtlar aynen listelenir.
$rec_sebo    = sebo_ye_ekran_modu(db()) && sebo_ye_gorebilir();   // SEBO satırları yalnız SEBO görünüm yetkisi olana; diğerleri SEBO dışı listeyi görür
$rec_yn      = !$rec_sebo && sebo_yn_acik(db());   // v708: SEBO görünümü olmayan kullanıcı da kendi açtığı yüklemenin SEBO'ya yazılıp yazılmadığını görür
$can_create  = can('records.loading.create');
$can_edit    = can('records.edit');

// ── ▸ alt detay (tıklanınca): SEBO araç yüklemesinin palet listesi ya da bizdeki planın ek alanları ──
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['detay'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $d = (string)$_GET['detay'];
    $html = null;
    if (preg_match('/^s(\d{1,18})$/', $d, $m) && $rec_sebo) {
        $_dr = sebo_ye_plan_satirlari(db(), [(int)$m[1]]);
        ysg_liste_uygula(db(), $_dr);
        $b = $_dr[(int)$m[1]] ?? null;
        if ($b !== null) $html = ypl_detay_sebo($b);
    } elseif (preg_match('/^r(\d{1,10})$/', $d, $m)) {
        $html = ypl_detay_yerel(db(), (int)$m[1]);
    }
    if ($html === null) { http_response_code(404); echo json_encode(['ok' => false, 'hata' => 'Kayıt bulunamadı.'], JSON_UNESCAPED_UNICODE); exit; }
    echo json_encode(['ok' => true, 'html' => $html], JSON_UNESCAPED_UNICODE);
    exit;
}

// ── Süzgeç: Başlangıç Tarihi (Palet Fişleri gibi; varsayılan son 90 gün, değişince liste kendiliğinden yenilenir) ──
$f_baslangic = (string)($_GET['baslangic'] ?? '');
$_bd = DateTimeImmutable::createFromFormat('!Y-m-d', $f_baslangic);
if ($_bd === false || $_bd->format('Y-m-d') !== $f_baslangic) $f_baslangic = date('Y-m-d', strtotime('-90 days'));
$export = (string)($_GET['export'] ?? '');
$disa   = $export === 'csv' || $export === 'xlsx';
if ($disa) require_perm('reports.export');   // tüm satır sorgusundan ÖNCE
$page   = max(1, (int)($_GET['sayfa'] ?? $_GET['page'] ?? 1));

$_depoFn = static fn(string $a, string $pfx): array => depo_sql_records($a, $pfx);
$_limit  = $disa ? 1000000 : REC_PER_PAGE;

/** Bu sayfanın satır anahtarları [['k'=>'S'|'R','id'=>…], …] (sıralı) + toplam. */
$rec_anahtar = static function (int $limit, int $offset) use ($rec_sebo, $f_baslangic, $_depoFn): array {
    if ($rec_sebo) return sebo_ye_plan_anahtarlari(db(), $limit, $offset, $_depoFn, $f_baslangic);
    [$dSql, $dPar] = depo_sql_records('r');
    // v686: SEBO araç yüklemesi başlık kayıtları (sebo_yukleme_kayit) SEBO dışı listede ayrı satır olmaz.
    $w = "WHERE r.type = 'yukleme' AND (r.tarih >= :bas OR r.tarih IS NULL)" . (function_exists('syk_haric_sql') ? syk_haric_sql(db(), 'r') : '') . " $dSql";
    // v693: araç yükleme fişi tablosu kurulu → yalnız bizde açılan araç yükleme fişleri (eski paletsiz planlar gizli, silinmez);
    // eşleştirici kapalıyken de (yeni yükleme yalnız bu yolla açılır, listeden düşmesin).
    if (yy_hazir(db())) $w = "WHERE r.type = 'yukleme' AND (r.tarih >= :bas OR r.tarih IS NULL) AND (" . yy_plan_kosul(db(), 'r')
        . (sebo_yn_hazir(db()) ? " OR EXISTS (SELECT 1 FROM sebo_yukleme_yeni _yn JOIN sebo_yukleme_kayit _ys ON _ys.loading_record_id = _yn.loading_record_id
            JOIN sebo_yukleme_fisleri _yf ON _yf.sebo_ref = _ys.sebo_ref AND _yf.silindi = 0 AND _yf.iptal = 0 WHERE _yn.loading_record_id = r.id)" : '') . ") $dSql";   // v708: bizde açılıp SEBO'ya yazılan yükleme de
    $p = array_merge([':bas' => $f_baslangic], $dPar);
    $st = db()->prepare("SELECT COUNT(*) FROM loading_records r $w");
    $st->execute($p);
    $toplam = (int)$st->fetchColumn();
    $st = db()->prepare("SELECT r.id FROM loading_records r $w ORDER BY COALESCE(r.tarih,'0000-00-00') DESC, r.id DESC LIMIT :lim OFFSET :off");
    foreach ($p as $k => $v) $st->bindValue($k, $v);
    $st->bindValue(':lim', $limit, PDO::PARAM_INT);
    $st->bindValue(':off', $offset, PDO::PARAM_INT);
    $st->execute();
    return ['anahtarlar' => array_map(static fn($id) => ['k' => 'R', 'id' => (int)$id], $st->fetchAll(PDO::FETCH_COLUMN)), 'toplam' => $toplam];
};

$_anh        = $rec_anahtar($_limit, $disa ? 0 : ($page - 1) * REC_PER_PAGE);
$total       = $_anh['toplam'];
$total_pages = $disa ? 1 : max(1, (int)ceil($total / REC_PER_PAGE));
if (!$disa && $page > $total_pages) { $page = $total_pages; $_anh = $rec_anahtar(REC_PER_PAGE, ($page - 1) * REC_PER_PAGE); }
$rec_liste = $_anh['anahtarlar'];

// ── SEBO araç yüklemeleri (başlık + palet sayıları; palet satırları ekrana basılmaz) ──
$sebo_rows = $rec_sebo ? sebo_ye_plan_satirlari(db(), array_column(array_filter($rec_liste, static fn($x) => $x['k'] === 'S'), 'id')) : [];
ysg_liste_uygula(db(), $sebo_rows);
$kul_ad    = ypl_kullanici_adlari(db(), array_map(static fn($b) => (string)($b['user_name'] ?? ''), array_values($sebo_rows)));

// ── SEBO dışı yükleme planları — JOIN + GROUP BY (N+1 yok, açık kolon listesi) ──
$_rids = array_map('intval', array_column(array_filter($rec_liste, static fn($x) => $x['k'] === 'R'), 'id'));
$_rec_cols = ['r.id', 'r.tarih', 'r.firma', 'r.parti_no', 'r.urun', 'r.sofor_adi', 'r.on_plaka', 'r.arka_plaka', 'r.nakliye_sirketi'];
if (db_has_column('loading_records', 'urun_cesidi')) $_rec_cols[] = 'r.urun_cesidi';
foreach (['telefon', 'etiket'] as $_c) if (db_has_column('loading_records', $_c)) $_rec_cols[] = 'r.' . $_c;   // v682: Tel / Notlar sütunları
$_rec_sel = implode(', ', $_rec_cols);
$rec_by_id = [];
if ($_rids) {
    $st = db()->prepare("SELECT {$_rec_sel},
                   COUNT(p.id)                   AS toplam_palet,
                   COALESCE(SUM(p.kasa_adeti),0) AS toplam_kasa,
                   COALESCE(SUM(p.brut_kg),0)    AS toplam_brut,
                   COALESCE(SUM(p.dara_kg),0)    AS toplam_dara,
                   COALESCE(SUM(p.net_kg),0)     AS toplam_net
            FROM loading_records r
            LEFT JOIN loading_pallets p ON p.loading_record_id = r.id
            WHERE r.type = 'yukleme' AND r.id IN (" . implode(',', $_rids) . ")
            GROUP BY r.id");
    $st->execute();
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $_r) $rec_by_id[(int)$_r['id']] = $_r;
    foreach (ypl_yerel_islemler(db(), $_rids) as $_id => $_a) if (isset($rec_by_id[$_id])) $rec_by_id[$_id] += $_a;
    // v693: bizde açılan araç yükleme fişinin kendi paleti yok; toplamlar bağlı palet fişlerinden.
    if (yy_hazir(db())) {
        $st = db()->prepare("SELECT k.loading_record_id AS id, COUNT(p.id) AS toplam_palet, COALESCE(SUM(p.kasa_adeti),0) AS toplam_kasa,
                COALESCE(SUM(p.brut_kg),0) AS toplam_brut, COALESCE(SUM(p.dara_kg),0) AS toplam_dara, COALESCE(SUM(p.net_kg),0) AS toplam_net
            FROM yerel_yukleme_kayit k
            LEFT JOIN yerel_yukleme_palet b ON b.yukleme_record_id = k.loading_record_id
            LEFT JOIN loading_pallets p ON p.loading_record_id = b.palet_record_id
            WHERE k.loading_record_id IN (" . implode(',', $_rids) . ")
            GROUP BY k.loading_record_id");
        $st->execute();
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $_t) if (isset($rec_by_id[(int)$_t['id']])) $rec_by_id[(int)$_t['id']] = ['yy' => true] + $_t + $rec_by_id[(int)$_t['id']];
    }
}

// v708: bizde açılıp SEBO'ya yazılmış yükleme (yalnız SEBO görünümü olmayan listede ayrı satır): toplamlar SEBO'daki palet fişlerinden.
if (!$rec_sebo && sebo_yn_hazir(db())) foreach ($_rids as $_id) {
    if (!isset($rec_by_id[$_id]) || syk_sebo_ref(db(), $_id) === null || !($_pk = syk_palet_kayitlari(db(), $_id))) continue;
    [$_w, $_par] = syk_in($_pk, 'loading_record_id');
    $st = db()->prepare("SELECT COUNT(*) AS toplam_palet, COALESCE(SUM(kasa_adeti),0) AS toplam_kasa, COALESCE(SUM(brut_kg),0) AS toplam_brut, COALESCE(SUM(dara_kg),0) AS toplam_dara,
        COALESCE(SUM(net_kg),0) AS toplam_net FROM loading_pallets WHERE $_w");
    $st->execute($_par);
    $rec_by_id[$_id] = $st->fetch(PDO::FETCH_ASSOC) + $rec_by_id[$_id];
}
if ($rec_sebo || $rec_yn) foreach (sebo_yn_rozetler(db(), $_rids) as $_id => $_b) if (isset($rec_by_id[$_id])) $rec_by_id[$_id]['sebo_durum'] = $_b;   // v708

// ── Ekran satırları (birleşik sıra) ──
$rec_satirlar = [];
foreach ($rec_liste as $_x) {
    if ($_x['k'] === 'S' && isset($sebo_rows[$_x['id']])) $rec_satirlar[] = ypl_satir_sebo($sebo_rows[$_x['id']], $kul_ad);
    elseif ($_x['k'] === 'R' && isset($rec_by_id[$_x['id']])) $rec_satirlar[] = ypl_satir_yerel($rec_by_id[$_x['id']], $can_edit);
}
$REC_KOLONLAR = ypl_kolonlar($rec_sebo, $rec_yn);
$rec_satir_say = count($rec_satirlar);

// ── Excel / CSV (aynı süzgeç, tüm sayfalar). Ortak kapı: reports.export; her iki kolda export_audit. ──
if ($disa) {
    $bas = array_map(static fn($k) => $k[1], $REC_KOLONLAR);
    $satirlar = [];
    foreach ($rec_satirlar as $s) {
        $x = [];
        foreach ($REC_KOLONLAR as [$ck, , $num]) $x[] = $ck === 'sebo' ? $s['sebo'][0] : ($num ? (float)$s['v'][$ck] : (string)$s['v'][$ck]);
        $satirlar[] = $x;
    }
    export_audit('records', 'yukleme_planlari', $export, count($satirlar), ['baslangic' => $f_baslangic]);
    $dosya = 'yukleme_planlari_' . date('Y-m-d');
    $csvUrl = 'records.php?' . http_build_query(['baslangic' => $f_baslangic, 'export' => 'csv']);
    if ($export === 'csv') {
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $dosya . '.csv"');
        header('Cache-Control: no-cache');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, $bas, ';', '"', '\\');
        foreach ($satirlar as $x) {
            foreach ($REC_KOLONLAR as $i => [, , $num]) if ($num) $x[$i] = number_format((float)$x[$i], 3, ',', '');   // binlik ayraçsız — aktarımda güvenli
            fputcsv($out, $x, ';', '"', '\\');
        }
        fclose($out);
        exit;
    }
    $tip = ['Palet' => 'tamsayi', 'Adet' => 'tamsayi', 'BRÜT' => 'kg', 'Dara' => 'kg', 'NET' => 'kg'];
    xlsx_indir($dosya . '.xlsx', [
        ['ad' => 'Yükleme Planları', 'baslik' => 'Asya Fresh — Yükleme Planları',
         'aciklama' => 'Başlangıç: ' . date('d.m.Y', strtotime($f_baslangic)) . ' · ' . count($satirlar) . ' kayıt',
         'sutunlar' => array_map(fn($b) => ['baslik' => $b, 'tip' => $tip[$b] ?? 'metin'] + (isset($tip[$b]) ? ['topla' => true] : []), $bas),
         'satirlar' => $satirlar, 'toplam' => true],
    ], $csvUrl);
}

// İlk alt toplamlar (Bul süzgeci uygulandıkça istemci günceller)
$sum = ['palet' => 0.0, 'adet' => 0.0, 'brut' => 0.0, 'dara' => 0.0, 'net' => 0.0];
foreach ($rec_satirlar as $_s) foreach ($sum as $_k => $_v) $sum[$_k] += (float)$_s['v'][$_k];
$_n0 = static fn(float $v): string => number_format($v, 0, ',', '.');
$rec_colspan = count($REC_KOLONLAR) + 1;
$_pg_url = static fn(int $p): string => 'records.php?' . http_build_query(array_filter(['baslangic' => $f_baslangic, 'sayfa' => $p > 1 ? (string)$p : ''], static fn($v) => $v !== ''));

// v707: satırlar önce üretilir; ?canli=<iz> isteği burada yanıtlanıp biter (assets/canli-liste.js)
require_once __DIR__ . '/config/ihracat_maliyet_core.php';
$_recFaturaCan = im_fatura_can();
$_recTaslakCan = sfh_can();
$_recTaslakMap = $_recTaslakCan
    ? im_yukleme_taslak_haritasi(db(), array_map(static fn(array $s): int => $s['tur'] === 'S' ? (int)($s['v']['sebo_ref'] ?? 0) : 0, $rec_satirlar))
    : [];
ob_start(); ?>
            <?php foreach ($rec_satirlar as $s): ?>
                <tr class="rec-main-row<?= $s['tur'] === 'S' ? ' rec-sebo-row' : '' ?>" data-record-id="<?= h($s['anahtar']) ?>"<?= $s['href'] !== '' ? ' data-href="' . h($s['href']) . '"' : '' ?><?= $s['duzelt'] !== '' ? ' data-duzelt="' . h($s['duzelt']) . '"' : '' ?> data-tur="<?= $s['tur'] ?>">
                    <td class="rec-exp-td" data-col="_detay"><button type="button" class="rec-exp-btn" aria-expanded="false" aria-label="Alt palet listesini aç/kapat" title="Alt palet listesini aç/kapat">▸</button></td>
                    <?php foreach ($REC_KOLONLAR as [$ck, , $num]):
                        if ($ck === 'sebo'): [$_km, $_ks, $_kb] = $s['sebo']; ?>
                    <td class="pf-cell" data-col="sebo" data-value="<?= h($_km) ?>"><span class="sebo-rozet<?= $_ks !== '' ? ' ' . $_ks : '' ?>" title="<?= h($_kb) ?>"><?= h($_km) ?></span></td>
                        <?php elseif ($ck === 'belge_no' && $s['href'] !== '' && ($_t = ypl_hucre_metin($s, $ck)) !== ''): /* v681: Belge No'ya tek tık Kayıt Görünümü'nü açar (boş Belge No düz hücre; satıra çift tık yine açar) */ ?>
                    <td class="pf-cell" data-col="belge_no" data-value="<?= h($_t) ?>"><a class="rec-ac" href="<?= h($s['href']) ?>" title="Kayıt görünümünde aç"><?= h($_t) ?></a></td>
                        <?php elseif ($ck === 'ftr_ref'): $_t = ypl_hucre_metin($s, $ck); $_tid = ($s['tur'] === 'S' && $_t === '') ? ($_recTaslakMap[(int)($s['v']['sebo_ref'] ?? 0)] ?? 0) : 0; ?>
                            <?php if ($_t !== '' && ctype_digit($_t) && $_recFaturaCan): ?>
                    <td class="pf-cell" data-col="ftr_ref" data-value="<?= h($_t) ?>"><a class="rec-ac" href="ihracat_maliyet.php?ref=<?= (int)$_t ?>" title="İhracat faturasını aç"><?= h($_t) ?></a></td>
                            <?php elseif ($_tid > 0 && $_recTaslakCan): ?>
                    <td class="pf-cell" data-col="ftr_ref" data-value="Taslak #<?= $_tid ?>"><a class="rec-ac" href="ihracat_maliyet.php?taslak=<?= $_tid ?>" title="Fatura taslağını aç">Taslak #<?= $_tid ?></a></td>
                            <?php else: ?>
                    <td class="pf-cell" data-col="ftr_ref" data-value="<?= h($_t) ?>"><?= h($_t) ?></td>
                            <?php endif; ?>
                        <?php else: $_t = ypl_hucre_metin($s, $ck); ?>
                    <td class="pf-cell<?= $num ? ' pf-num' : '' ?>" data-col="<?= $ck ?>" data-value="<?= h($num ? (string)$s['v'][$ck] : $_t) ?>"><?= h($_t) ?></td>
                    <?php endif; endforeach; ?>
                </tr>
            <?php endforeach; ?>
<?php
$rec_govde = (string)ob_get_clean();
ob_start(); ?><?= $total > $rec_satir_say ? ' / ' . $total : '' ?><?php if ($total_pages > 1): ?><span class="pf-sayfalama" style="display:inline-flex;align-items:center;gap:6px;margin-left:8px">
        <?php if ($page > 1): ?><a class="btn btn-sm btn-ghost" href="<?= h($_pg_url($page - 1)) ?>" aria-label="Önceki sayfa">‹ Önceki</a><?php endif; ?>
        <span>Sayfa <?= $page ?> / <?= $total_pages ?></span>
        <?php if ($page < $total_pages): ?><a class="btn btn-sm btn-ghost" href="<?= h($_pg_url($page + 1)) ?>" aria-label="Sonraki sayfa">Sonraki ›</a><?php endif; ?></span><?php endif; ?><?php
$rec_govde_alt = (string)ob_get_clean();
$rec_govde_canli = pf_canli_yanit($rec_govde, $rec_govde_alt);

// v763: sayfa kullanıcının KAYITLI sütun düzeniyle gelir (sıra, genişlik, gizli); önce varsayılan görünüp sonra kaymaz (palet_fisleri.php v722 ile aynı).
// Canlı yanıt ve izi yukarıda varsayılan sırayla üretildi, değişmez (istemci hücreleri data-col ile eşler).
ob_start(); ?><tr id="recHead">
                <th class="rec-exp-th" data-col="_detay" title="Alt palet listesini aç/kapat" aria-label="Alt palet listesi">▾</th>
                <?php foreach ($REC_KOLONLAR as [$ck, $cl, $num]): ?><th data-col="<?= $ck ?>"<?= $num ? ' data-tip="sayi"' : '' ?>><?= h($cl) ?></th><?php endforeach; ?>
            </tr><?php
$rec_baslik = (string)ob_get_clean();
$rec_varsayilan_gen = ['_detay' => 34, 'belge_no' => 80, 'sebo_ref' => 70, 'tarih' => 90, 'parti_no' => 120, 'firma' => 200, 'nakliyeci' => 160, 'plaka' => 95, 'dorse' => 95, 'sofor' => 130, 'sofor_tel' => 115, 'urun' => 160,
    'palet' => 60, 'adet' => 70, 'brut' => 85, 'dara' => 75, 'net' => 85, 'depo' => 120, 'ftr_ref' => 70, 'bek_ref' => 70, 'doviz' => 100, 'aciklama' => 150, 'aciklama2' => 150, 'notlar' => 180, 'islem' => 90, 'islem_zaman' => 130,
    'kullanici' => 120, 'sube' => 120, 'sebo' => 160];
$rec_tercih_sunucu = kt_hazir(db());
$rec_tercih = $rec_tercih_sunucu ? kt_oku(db(), (int)($auth_user['id'] ?? 0), 'records.tablo.v3') : null;
$rec_sutunlar = array_column($REC_KOLONLAR, 0);
$rec_duzen = kt_tablo_duzen($rec_sutunlar, $rec_tercih, true);
$rec_baslik_sirali = kt_satir_sirala($rec_baslik, 'th', ['_detay', ...$rec_sutunlar], ['_detay', ...$rec_duzen['sira']]);
$rec_govde_sirali = kt_satir_sirala($rec_govde, 'td', ['_detay', ...$rec_sutunlar], ['_detay', ...$rec_duzen['sira']]);
if ($rec_baslik_sirali !== null && $rec_govde_sirali !== null) { $rec_baslik = $rec_baslik_sirali; $rec_govde = $rec_govde_sirali; }   // uymazsa sırayı eskisi gibi JS uygular

render_header('Yükleme Planları');
render_flash();
foreach (sebo_yn_hatalar(db(), (int)($auth_user['id'] ?? 0)) as $_m) echo '<div class="flash flash-error">' . h($_m) . '</div>';   // v708
?>
<link rel="stylesheet" href="assets/palet-fisleri.css?v=<?= (int)@filemtime(__DIR__ . '/assets/palet-fisleri.css') ?>">
<?php if ($rec_sebo || $rec_yn): ?><link rel="stylesheet" href="assets/sebo_esleme.css?v=<?= h(APP_SURUM) ?>"><?php endif; ?>
<section class="pf-page" id="recPage" <?= $rec_govde_canli ?> data-csrf="<?= h(csrf_token()) ?>">
<?= pf_sayfa_ilk_boy('recPage') ?>
    <div class="pf-top">
        <form class="pf-filtre" id="recFiltre" method="get" action="records.php">
            <h1 class="rec-baslik">Yükleme Planları</h1>
            <label class="pf-f-alan">Başlangıç Tarihi <input type="date" name="baslangic" value="<?= h($f_baslangic) ?>" required></label>
            <div class="pf-tb-grup" role="toolbar" aria-label="Yükleme planı araçları">
                <button type="button" class="pf-tb" data-rec="yazdir" title="Listeyi yazdırır">⎙ Yazdır</button>
                <?php if (can('reports.export')): ?><?= export_menu('records.php?' . http_build_query(['baslangic' => $f_baslangic, 'export' => 'csv']), 'records.php?' . http_build_query(['baslangic' => $f_baslangic, 'export' => 'xlsx']), 'Excel', 'pf-tb pf-tb-xl') ?><?php endif; ?>
                <button type="button" class="pf-tb" data-rec="duzelt" title="Seçili yükleme planını düzenler (F4). SEBO'dan gelen araç yüklemeleri SEBO'da düzeltilir.">✎ Düzelt</button>
                <button type="button" class="pf-tb" data-rec="bul" title="Seçili sütunda ara (Boşluk)">⌕ Bul</button>
                <?php if ($can_create): ?><a href="record_create.php" id="recAddBtn" class="pf-tb pf-tb-ekle rec-btn-yeni" title="Yeni yükleme planı (F2)">＋ F2 - Ekle</a><?php endif; ?>
            </div>
        </form>
    </div>

    <?php /* v681: özet kartları ve alt satır tablodan ÖNCE yazılır (CSS order ile altta görünür); büyük tablo akarken kartlar baştan yerinde durur, sayfa zıplamaz */ ?>
    <div class="pf-bottom rec-bottom" id="recOzet">
        <div class="pf-kart"><i aria-hidden="true">▤</i><div><span><em class="pf-u">PLAN</em><em class="pf-k">PLAN</em></span><strong data-sum="plan"><?= $_n0((float)$rec_satir_say) ?></strong></div></div>
        <div class="pf-kart"><i aria-hidden="true">▥</i><div><span><em class="pf-u">PALET TOPLAMI</em><em class="pf-k">PALET</em></span><strong data-sum="palet"><?= $_n0($sum['palet']) ?></strong></div></div>
        <div class="pf-kart"><i aria-hidden="true">▢</i><div><span><em class="pf-u">AMBALAJ TOPLAMI</em><em class="pf-k">AMB.</em></span><strong data-sum="adet"><?= $_n0($sum['adet']) ?></strong></div></div>
        <div class="pf-kart"><i aria-hidden="true">⚖</i><div><span><em class="pf-u">BRÜT</em><em class="pf-k">BRÜT</em></span><strong data-sum="brut"><?= $_n0($sum['brut']) ?></strong></div></div>
        <div class="pf-kart"><i aria-hidden="true">⚖</i><div><span><em class="pf-u">DARA</em><em class="pf-k">DARA</em></span><strong data-sum="dara"><?= $_n0($sum['dara']) ?></strong></div></div>
        <div class="pf-kart"><i aria-hidden="true">⚖</i><div><span><em class="pf-u">NET</em><em class="pf-k">NET</em></span><strong data-sum="net"><?= $_n0($sum['net']) ?></strong></div></div>
        <div class="pf-kart"><i aria-hidden="true">▮</i><div><span><em class="pf-u">AMB. ORTALAMA</em><em class="pf-k">ORT.</em></span><strong data-sum="ort"><?= $sum['adet'] > 0 ? number_format($sum['brut'] / $sum['adet'], 2, ',', '.') : '0' ?></strong></div></div>
    </div>

    <div class="pf-foot"><span>T.Kayıt: <strong id="recCount"><?= $rec_satir_say ?></strong><span id="recAlt"><?= $rec_govde_alt ?></span></span><span class="pf-filtreler" id="recFiltreler" hidden></span><span class="pf-status" id="recStatus" role="status" aria-live="polite"></span></div>
    <?php if ($rec_duzen['gizli']): ?><style id="recGizliStil"><?= implode('', array_map(static fn(string $c): string => '#recTable [data-col="' . $c . '"]{display:none}', $rec_duzen['gizli'])) ?></style><?php endif; ?>

    <div class="pf-table-wrap" id="recWrap" tabindex="0" aria-label="Yükleme planları tablosu">
        <table class="pf-table rec-table" id="recTable">
            <thead><?= $rec_baslik ?></thead><?= $rec_tercih_sunucu ? kt_genislik_betigi('recTable', $rec_duzen, $rec_varsayilan_gen, '', '_detay') : '' ?>

            <tbody id="recBody">
            <?= $rec_govde ?>
            </tbody>
        </table>
        <div class="pf-empty" id="recEmpty" <?= $rec_satir_say ? 'hidden' : '' ?>><?= $rec_satir_say ? 'Aramanızla eşleşen kayıt yok.' : 'Seçilen tarihten sonra yükleme planı yok. Başlangıç tarihini geri alın' . ($can_create ? ' ya da F2 - Ekle ile başlayın.' : '.') ?></div>
    </div>

</section>

<dialog class="pf-dialog pf-bul-dialog" id="recBulDialog">
    <form id="recBulForm" method="dialog" autocomplete="off">
        <div class="pf-bul-baslik" id="recBulBaslik">Parti No</div>
        <select id="recBulMod" aria-label="Arama biçimi">
            <option value="basla">Başlayan</option><option value="icinde">İçinde geçen</option><option value="esit">Eşit Olan</option>
            <option value="basla_degil">İle Başlamayan</option><option value="icinde_degil">İçinde Geçmeyen</option><option value="akilli" selected>Akıllı arama</option>
            <option value="bos">Boş Olan</option><option value="dolu">Dolu Olan</option><option value="esit_degil">Eşit Olmayan</option>
        </select>
        <input id="recBulMetin" type="text" aria-label="Aranacak değer" placeholder="Aranacak değer">
        <div class="pf-bul-dugme"><button type="submit" class="pf-bul-tamam" id="recBulTamam" title="Uygula (Enter)" aria-label="Uygula">✔</button><button type="button" class="pf-bul-iptal" id="recBulIptal" title="Vazgeç (Esc)" aria-label="Vazgeç">✖</button></div>
    </form>
</dialog>
<dialog class="pf-dialog pf-sutun-dialog" id="recSutunDialog">
    <div class="pf-dialog-head"><div><h2>Sütunlar</h2></div><button type="button" class="pf-close" id="recSutunKapat" aria-label="Kapat">×</button></div>
    <div class="pf-sutun-liste" id="recSutunListe"></div>
    <div class="pf-dialog-foot"><button type="button" class="btn btn-ghost" id="recSutunHepsi" style="margin-right:auto">Tümünü göster</button><button type="button" class="btn btn-primary" id="recSutunTamam">Tamam</button></div>
</dialog>

<script>window.RECORDS_LISTE = <?= json_encode([
    'tercihSunucu' => $rec_tercih_sunucu,
    'tercih'       => $rec_tercih,
    'varsayilanGen' => $rec_varsayilan_gen,
    'anahtar'      => 'records.tablo.v3',
    'canCreate'    => $can_create,
    'baslangic'    => $f_baslangic,
    'kolonSayisi'  => $rec_colspan,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?>;</script>
<script src="assets/canli-liste.js?v=<?= (int)@filemtime(__DIR__ . '/assets/canli-liste.js') ?>"></script>
<script src="assets/records-liste.js?v=<?= (int)@filemtime(__DIR__ . '/assets/records-liste.js') ?>"></script>
<?php render_footer(); ?>
