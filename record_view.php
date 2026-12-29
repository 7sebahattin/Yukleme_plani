<?php
// =========================================================
// record_view.php (v3; v681: ?sebo=REF → SEBO araç yüklemesi, config/yukleme_sebo_gorunum.php)
// - Yazdırma modu (?print=1 veya yazdırma): ASYA FRESH şablonu
// - Ekran modu: mobil uyumlu kart + PC tablo
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
$auth_user = require_login();
if (!function_exists('muhasebe_sayfa_can') || !muhasebe_sayfa_can('arac_yukleme_fisleri')) { require_perm('records.read'); }

// v681: SEBO araç yüklemesi (Yükleme Planları'ndaki SEBO satırı) aynı düzende açılır — record_view.php?sebo=REF.
// v686: her SEBO araç yüklemesine bir yerel başlık kaydı (sebo_yukleme_kayit) açılır; eski düğmeler
// (Düzenle, Yazdır, Özet Yazdır, Excel İndir, Malzeme Çıkışı, Kalan Palet) bu kayıtla, paletler bağlı palet fişlerinden okunarak çalışır.
// Bağ tablosu henüz kurulmamışsa eski salt okunur sayfa açılır. SEBO'ya hiçbir şey yazılmaz.
require_once __DIR__ . '/config/sebo_yukleme_kayit.php';
require_once __DIR__ . '/config/sebo_yukleme_palet.php';
$_ysg = null;
if (isset($_GET['sebo'])) {
    require_once __DIR__ . '/config/yukleme_sebo_gorunum.php';
    if (!syk_kayit_gorebilir(db(), (int)syk_kayit_id(db(), (int)$_GET['sebo']))) forbidden('SEBO araç yüklemelerini görme yetkiniz yok.');
    $_ysg = ysg_veri(db(), (int)$_GET['sebo']);
    if ($_ysg === null) { set_flash('error', 'SEBO araç yüklemesi bulunamadı.'); header('Location: records.php'); exit; }
    // v759: palet fişi var ama bizde kaydı açılmamış satırlar düzenleme yetkisiyle açılınca hemen eşlenir ki tıklanabilsin
    if (can('records.edit') && can('records.loading.edit') && sebo_pe_yukleme_esle(db(), (int)$_GET['sebo'])) $_ysg = ysg_veri(db(), (int)$_GET['sebo']) ?? $_ysg;
    $_syk_id = syk_kayit_hazirla(db(), $_ysg);
    if ($_syk_id === null) { ysg_sayfa($_ysg); exit; }
    // v766: listedeki Düzelt — kayıt hazırlanınca doğrudan form; faturalı / kapalı yüklemede bu sayfa nedeni gösterir
    if (!empty($_GET['duzelt']) && can('records.edit') && can('records.loading.edit')) {
        require_once __DIR__ . '/config/yp_baslik_kart.php';
        if (ypsf_fatura_kilidi($_ysg) === '') { header('Location: record_edit.php?id=' . $_syk_id); exit; }
    }
    $_GET['id'] = (string)$_syk_id;
}
require_once __DIR__ . '/config/cost_calc.php';   // v681: SEBO görünümünden sonra (o yol maliyet çekirdeğine gerek duymaz)

$id = (int)($_GET['id'] ?? 0);
// v686: başlık kaydı ?id= ile açılırsa (Düzenle'den dönüş, liste bağlantısı) ekran SEBO görünümüne yönlenir; yazdırma ?id= ile kalır.
$_syk_ref = syk_sebo_ref(db(), $id);
$_yy_baslik = yy_baslik_mi(db(), $id);   // v693: bizde palet fişlerinden açılan araç yükleme fişi
role_require_record_access($id, 'read');   // başlıkta SEBO araç yüklemesi görünümü kapısını da uygular (role_data_scope)
if ($_syk_ref !== null && $_ysg === null && empty($_GET['print'])) {
    header('Location: record_view.php?sebo=' . $_syk_ref);
    exit;
}
$print = !empty($_GET['print']);
if ($id <= 0) { set_flash('error', 'Geçersiz kayıt.'); header('Location: records.php'); exit; }

$st = db()->prepare("SELECT * FROM loading_records WHERE id=:id");
$st->execute([':id' => $id]);
$record = $st->fetch();
if (!$record) { set_flash('error', 'Kayıt bulunamadı.'); header('Location: records.php'); exit; }

$list_url = ($record['type'] ?? 'yukleme') === 'cikma' ? 'cikmalar.php' : 'records.php';

// Ürün Sahibi adı (urun_sahibi_id → material_definitions.name) — görüntülemede göstermek için
$_urun_sahibi_adi = '';
if (!empty($record['urun_sahibi_id'])) {
    $_us_st = db()->prepare("SELECT name FROM material_definitions WHERE id = ?");
    $_us_st->execute([(int)$record['urun_sahibi_id']]);
    $_urun_sahibi_adi = (string)($_us_st->fetchColumn() ?: '');
}

$pallets = syk_form_paletleri(db(), $id);   // v686/v691: başlık → bağlı palet fişlerinin paletleri; SEBO palet fişi → stok kartı adları
$_sebo_pal = $pallets !== null;
$_kayitsiz = count(array_filter($pallets ?? [], static fn(array $p): bool => !empty($p['kayitsiz'])));   // v761: bizde paleti olmayan SEBO satırları (palet fişsiz)
if ($pallets === null) {
$st = db()->prepare("
    SELECT p.*,
           kc.name AS kasa_cinsi_adi,
           kc.unit_dara_kg AS kasa_cinsi_kg,
           pt.name AS palet_tipi_adi,
           pt.unit_dara_kg AS palet_tipi_kg
    FROM loading_pallets p
    LEFT JOIN material_definitions kc ON kc.id = p.kasa_cinsi_id
    LEFT JOIN material_definitions pt ON pt.id = p.palet_tipi_id
    WHERE p.loading_record_id = :r
    ORDER BY p.sira_no, p.id
");
$st->execute([':r' => $id]);
$pallets = $st->fetchAll();
}

// Depo sorumluluğu: aktif depo kapsamı dışındaki kayda doğrudan URL ile girilemez.
// Deposu boş (henüz atanmamış) kayıtlar her depoda görünür — taşıma öncesi erişilebilir kalır.
$_allowed_depots = function_exists('user_allowed_depots') ? user_allowed_depots() : null;
if ($_allowed_depots !== null) {
    $_match = false;
    $_rec_depots = [];
    foreach ($pallets as $_pp) {
        $_d = trim((string)($_pp['depo'] ?? ''));
        if ($_d === '') continue;
        $_rec_depots[$_d] = true;
        if (depo_in_allowed($_d, $_allowed_depots)) { $_match = true; break; }
    }
    if (!$_match && !empty($_rec_depots)) {
        forbidden('Bu kayıt başka depoya ait (' . h(implode(', ', array_keys($_rec_depots)))
            . '). Görüntülemek için üstteki depo rozetinden o depoya geçin.');
    }
}

$_malzemeler = syk_palet_malzemeleri(db(), array_column($pallets, 'id'), true);
foreach ($pallets as &$p) $p['materials'] = $_malzemeler[(int)$p['id']] ?? [];
unset($p);

$tot = $_sebo_pal ? syk_toplamlar($pallets) : record_totals($id);
$type_labels = definition_types();

// Kasa cinsi dağılımı (toplam kasa yanında göstermek için)
$kasa_breakdown = [];
foreach ($pallets as $p) {
    if (!(int)$p['kasa_adeti']) continue;
    $name = trim((string)($p['kasa_cinsi_adi'] ?? '')) ?: '—';
    $kasa_breakdown[$name] = ($kasa_breakdown[$name] ?? 0) + (int)$p['kasa_adeti'];
}

// Palet tipi dağılımı (çıkma yazdır için)
$palet_tipi_breakdown = [];
foreach ($pallets as $p) {
    if (empty($p['palet_tipi_id'])) continue;
    $name = trim((string)($p['palet_tipi_adi'] ?? '')) ?: '—';
    $palet_tipi_breakdown[$name] = ($palet_tipi_breakdown[$name] ?? 0) + 1;
}

function kasa_label(?string $name, $kg): string {
    if (!$name) return '—';
    return $name . ' (' . fmt_unit_kg($kg) . ' kg)';
}

// ====== Stok çıkışları (yazdırma şablonu için) ======
// Tüm tanımları çek, yazdırmada görünecek malzeme adetlerini hesapla
$all_defs = db()->query("SELECT id, type, name, unit_dara_kg FROM material_definitions
                         ORDER BY type, name")->fetchAll();
$defs_by_id = [];
foreach ($all_defs as $d) $defs_by_id[(int)$d['id']] = $d;
if ($_sebo_pal) $defs_by_id += syk_tanimlar($pallets);   // v686: stok kartı kasa/palet (negatif sözde id)

// stok_use[def_id] = ['adet'=>x, 'kg'=>y]
$stok_use = [];

// 1) Kasa cinsi: her palette kasa_adeti kadar kullanılır
foreach ($pallets as $p) {
    if ($p['kasa_cinsi_id']) {
        $kid = (int)$p['kasa_cinsi_id'];
        if (!isset($stok_use[$kid])) $stok_use[$kid] = ['adet' => 0, 'kg' => 0];
        $stok_use[$kid]['adet'] += (int)$p['kasa_adeti'];
        $stok_use[$kid]['kg']   += (int)$p['kasa_adeti'] * (float)($defs_by_id[$kid]['unit_dara_kg'] ?? 0);
    }
    // 2) Palet tipi: her palette 1 adet
    if ($p['palet_tipi_id']) {
        $kid = (int)$p['palet_tipi_id'];
        if (!isset($stok_use[$kid])) $stok_use[$kid] = ['adet' => 0, 'kg' => 0];
        $stok_use[$kid]['adet'] += 1;
        $stok_use[$kid]['kg']   += (float)($defs_by_id[$kid]['unit_dara_kg'] ?? 0);
    }
    // 3) Ek malzemeler — kasa bazlı: quantity × kasa_adeti; palet bazlı: quantity
    foreach ($p['materials'] as $m) {
        $kid   = (int)$m['def_id'];
        $basis = material_calc_basis($m['material_type'], $m['material_name']);
        $eff   = ($basis === 'kasa')
            ? (float)$m['quantity'] * (int)$p['kasa_adeti']
            : (float)$m['quantity'];
        if (!isset($stok_use[$kid])) $stok_use[$kid] = ['adet' => 0, 'kg' => 0];
        $stok_use[$kid]['adet'] += $eff;
        $stok_use[$kid]['kg']   += (float)$m['material_unit'] * $eff;
    }
}

// Türkçe harfleri sadeleştirip küçültür — stok satırlarını ad ile eşleştirmek için (stok_satir_topla)
function tr_norm(string $s): string {
    $s = mb_strtolower($s, 'UTF-8');
    // Türkçe büyük İ → mb_strtolower ile "i̇" (i + combining dot above U+0307) olur, dot'u temizle
    $s = str_replace("\xCC\x87", '', $s);
    // i ↔ ı, ş→s, ç→c, ğ→g, ü→u, ö→o farkını da yumuşat
    $s = strtr($s, ['ı'=>'i','ş'=>'s','ç'=>'c','ğ'=>'g','ü'=>'u','ö'=>'o']);
    return str_replace([' ', '-', '.', ','], '', $s);
}

// Palet+Şapka+Köşebent dara toplamı
$palet_sapka_kose_dara = 0.0;
foreach ($pallets as $p) {
    if ($p['palet_tipi_id']) {
        $palet_sapka_kose_dara += (float)($defs_by_id[(int)$p['palet_tipi_id']]['unit_dara_kg'] ?? 0);
    }
    // Malzeme daraları artık net hesabına dahil edilmez
}

// Alt blok: palet tipi adını ve adetini dinamik oluştur
$palet_tipi_names = [];
$palet_tipi_total_adet = 0;
foreach ($stok_use as $def_id => $u) {
    $d = $defs_by_id[$def_id] ?? null;
    if ($d && $d['type'] === 'palet_tipi') {
        $unit_kg = (float)($d['unit_dara_kg'] ?? 0);
        $name_str = mb_strtoupper($d['name'], 'UTF-8');
        if ($unit_kg > 0) $name_str .= ' (' . fmt_unit_kg($unit_kg) . ' KG)';
        $palet_tipi_names[] = h($name_str);
        $palet_tipi_total_adet += (int)$u['adet'];
    }
}
$palet_bottom_label = !empty($palet_tipi_names)
    ? implode(' / ', array_unique($palet_tipi_names)) . '<br><small style="font-size:6pt;font-weight:normal">' . $palet_tipi_total_adet . ' ADET</small>'
    : 'PALET';

// 26 satır için pallets'i doldur (boş satırlar için null bırak)
$grid_rows = max(26, count($pallets));   // v761: 26'dan çok palet varsa tablo uzar, satır düşmez
$pallets_grid = [];
for ($i = 0; $i < $grid_rows; $i++) {
    $pallets_grid[$i] = $pallets[$i] ?? null;
}

// ====== Stok çıkışları satırları (yazdırma şablonundaki sıraya göre) ======
$stok_rows = [
    ['ihracat_paleti',  'İHRACAT PALETİ',  ['palet_tipi'], 'ihracat'],
    ['sapka',           'ŞAPKA',           ['sapka'], null],
    ['kosebent',        'KÖŞEBENT',        ['kosebent'], null],
    ['serit',           'ŞERİT',           ['serit'], null],
    ['casus',           'CASUS',           ['casus'], null],
    // Plastik kasalar — kasa cinsi adına göre eşleşir
    ['kasa_h9_yesil',   'PLS KASA H-9 YEŞİL',   ['kasa_cinsi'], 'h-9 yeşil'],
    ['kasa_h9_mavi',    'PLS KASA H-9 MAVİ',    ['kasa_cinsi'], 'h-9 mavi'],
    ['kasa_h5_siyah',   'PLS KASA H-5 SİYAH',   ['kasa_cinsi'], 'h-5 siyah'],
    ['kasa_h5_mavi',    'PLS KASA H-5 MAVİ',    ['kasa_cinsi'], 'h-5 mavi'],
    ['kasa_h85_mavi',   'PLS KASA H-8,5 MAVİ',  ['kasa_cinsi'], 'h-8,5 mavi'],
    ['kasa_h85_yesil',  'PLS KASA H-8,5 YEŞİL', ['kasa_cinsi'], 'h-8,5 yeşil'],
    ['kasa_h10_beyaz',  'PLS KASA H-10 BEYAZ',  ['kasa_cinsi'], 'h-10 beyaz'],
    ['kasa_h95_mavi',   'PLS KASA H-9,5 MAVİ',  ['kasa_cinsi'], 'h-9,5 mavi'],
    ['kasa_h95_yesil',  'PLS KASA H-9,5 YEŞİL', ['kasa_cinsi'], 'h-9,5 yeşil'],
    ['kasa_etiketi',    'KASA ETİKETİ',    ['kasa_etiketi'], null],
    ['minti',           'MİNTİ',           ['minti'], null],
    ['kenar_kartonu',   'KENAR KARTONU',   ['kenar_kartonu'], null],
    ['taban_kagidi',    'TABAN KAĞIDI',    ['taban_kagidi'], null],
    ['sale',            'ŞALE',            ['sale'], null],
    ['viyol',           'VİYOL',           ['viyol'], null],
    ['kose_karton',     'KÖŞE KARTON',     ['kose_karton'], null],
    ['kraf_kagit',      'KRAF KAĞIT',      ['kraft_kagit'], null],
    ['file',            'FİLE',            ['file'], null],
];

// Bir stok satırı için adet/kg hesapla
function stok_satir_topla(array $stok_use, array $defs_by_id, array $allowed_types, ?string $name_match): array {
    $adet = 0.0; $kg = 0.0;
    foreach ($stok_use as $def_id => $u) {
        $d = $defs_by_id[$def_id] ?? null;
        if (!$d) continue;
        if (!in_array($d['type'], $allowed_types)) continue;
        if ($name_match) {
            $nm_norm = tr_norm($d['name']);
            $needle_norm = tr_norm($name_match);
            if (strpos($nm_norm, $needle_norm) === false) continue;
        }
        $adet += $u['adet'];
        $kg   += $u['kg'];
    }
    return ['adet' => $adet, 'kg' => $kg];
}

// Dinamik kasa cinsi dara dağılımı — yazdırma alt bloku için
$kasa_dara_breakdown = [];
foreach ($stok_use as $def_id => $u) {
    $d = $defs_by_id[$def_id] ?? null;
    if (!$d || $d['type'] !== 'kasa_cinsi') continue;
    $kasa_dara_breakdown[] = [
        'name'    => $d['name'],
        'adet'    => (int)$u['adet'],
        'kg'      => (float)$u['kg'],
        'unit_kg' => (float)($d['unit_dara_kg'] ?? 0),
    ];
}

// Palet+Şapka+Köşebent dara toplamı (sabit sütun, korunuyor)
$urun_groups = [];
foreach ($pallets as $p) {
    $u = trim($p['urun_cinsi'] ?? '');
    if ($u === '') $u = '—';
    if (!isset($urun_groups[$u])) $urun_groups[$u] = ['kasa'=>0,'brut'=>0,'dara'=>0,'net'=>0];
    $urun_groups[$u]['kasa'] += (int)$p['kasa_adeti'];
    $urun_groups[$u]['brut'] += (float)$p['brut_kg'];
    $urun_groups[$u]['dara'] += (float)$p['dara_kg'];
    $urun_groups[$u]['net']  += (float)$p['net_kg'];
}
$urun_keys = array_slice(array_keys($urun_groups), 0, 4);

// Toplu malzeme ekleme modalı için aktif malzemeleri çek
$bm_materials = get_all_active_materials();
// Yalnız palete giydirilen sarf malzemeler listelenir — ticari/yapısal tipler hariç.
// TEK KAYNAK: config/helpers.php → pallet_material_types(). Önceden burada
// sabit bir liste vardı ve yeni lookup türleri (alıcı, telefon, şoför, plaka…)
// eklendikçe listeye SIZIYORDU.
$bm_allowed_types = pallet_material_types();

// "Eklenenleri Sil" sekmesi — bu kayda eklenmiş sarf/giydirme malzemeleri (pallet_materials)
$extra_materials = [];
foreach ($pallets as $p) {
    foreach (($p['materials'] ?? []) as $m) {
        $extra_materials[] = [
            'pm_id'    => (int)$m['id'],
            'name'     => $m['material_name'],
            'type'     => $type_labels[$m['material_type']] ?? $m['material_type'],
            'qty'      => (float)$m['quantity'],
            'depo'     => $p['depo'] ?? '',
            'palet_no' => $p['palet_no'] ?? '',
        ];
    }
}

$depo_values = array_unique(array_filter(array_map('trim', array_column($pallets, 'depo'))));
$depo_str = !empty($depo_values) ? implode(', ', $depo_values) : '—';

// Ek malzemeleri material_id'ye göre grupla (sağ sidebar için)
// Kasa bazlı malzemelerde quantity × kasa_adeti uygulanır (stok_use ile aynı mantık)
$em_groups = [];
foreach ($pallets as $p) {
    foreach (($p['materials'] ?? []) as $m) {
        $kid = (int)$m['def_id'];
        $basis = material_calc_basis($m['material_type'], $m['material_name']);
        $eff   = ($basis === 'kasa')
            ? (float)$m['quantity'] * (int)$p['kasa_adeti']
            : (float)$m['quantity'];
        if (!isset($em_groups[$kid])) {
            $em_groups[$kid] = ['name' => $m['material_name'], 'palet_count' => 0, 'total_qty' => 0.0];
        }
        $em_groups[$kid]['palet_count']++;
        $em_groups[$kid]['total_qty'] += $eff;
    }
}

// Maliyet bağlantısı — salt gösterim/yönlendirme, hiçbir veri senkronize
// edilmez (bkz. config/cost_link.php). cost_migrate() BİLEREK çağrılmaz —
// bu sayfa maliyet modülünden bağımsız çalışmalı; tablo yoksa (modül hiç
// açılmamış) sorgu sessizce boş sonuç kabul edilir, sayfa çökmez.
$maliyet_links = [];
// v686: SEBO araç yüklemesi başlığında maliyet düğmeleri gizlenir (Maliyet Oluştur'a ayrı bir iş yapılacak).
if ($_is_maliyet_eligible = (($record['type'] ?? 'yukleme') === 'yukleme' && $_syk_ref === null && !$_yy_baslik && can_maliyet('read'))) {
    try {
        $st_ml = db()->prepare("SELECT id, sheet_no, status FROM cost_sheets
                                WHERE record_id = ? AND deleted_at IS NULL ORDER BY id DESC");
        $st_ml->execute([$id]);
        $maliyet_links = $st_ml->fetchAll();
    } catch (PDOException $e) { /* cost_sheets yoksa — sessizce geç */ }
}

// Çıkma kaydı: gezinmede "Çıkmalar" aktif olsun (sidebar + mobil alt çubuk,
// nav_aktif_anahtar()). render_header()'dan ÖNCE kurulmalı — sidebar orada çizilir.
if (($record['type'] ?? 'yukleme') === 'cikma') {
    $GLOBALS['_nav_cikma_hint'] = true;
}
render_header(h($record['firma'] ?? 'Kayıt'), $print);
?>
<?php if ($print): ?>
<style>@page { size: A4 portrait; margin: 3mm; }</style>
<?php
    // PDF dosya adı: "PartiNo · Firma - Tarih"
    $_pdf_head = array_filter([
        trim((string)($record['parti_no'] ?? '')),
        trim((string)($record['firma']   ?? '')),
    ]);
    $_pdf_title = implode(' · ', $_pdf_head);
    if ($record['tarih']) { $_pdf_title .= ' - ' . fmt_date($record['tarih']); }
?>
<script>document.title = <?= json_encode($_pdf_title ?: ($record['firma'] ?? 'Kayıt')) ?>;</script>
<?php endif; ?>
<?php if (!$print): ?>
<?php if (($record['type'] ?? 'yukleme') !== 'cikma') require __DIR__ . '/config/yukleme_pencere_css.php';   // v769: pencere tasarımı, yalnız ekranda ?>
<?php render_flash(); ?>
<?php $_dz = !$print && $_ysg !== null && function_exists('sebo_duzeltme_durumu') ? sebo_duzeltme_durumu(db(), SEBO_DUZELTME_YUKLEME, (int)$_ysg['sebo_ref']) : null;   // v701: Kaydet'ten sonra SEBO'ya yazılamayan düzeltme burada da görünür
if ($_dz !== null): ?><div class="flash flash-<?= h($_dz['tur']) ?>" data-sebo-durum><?= h($_dz['metin']) ?></div><?php endif; ?>
<?php $_yp = $_ysg !== null ? sebo_ypl_durumu(db(), (int)$_ysg['sebo_ref']) : null;   // v709: palet ekleme / çıkarma / iptal SEBO'ya yazılıyor mu?
if ($_yp !== null): ?><div class="flash flash-<?= h($_yp['tur']) ?>" data-sebo-palet-durum><?= h($_yp['metin']) ?></div><?php endif; ?>
<?php
$_is_locked   = !empty($record['locked_at']);
$_can_unlock  = function_exists('can') && can('records.unlock');
?>
<?php if ($_is_locked): ?>
<div class="lock-banner">
    <span class="lock-banner-icon">🔒</span>
    <div class="lock-banner-body">
        <strong>Kayıt kilitlidir</strong>
        <span class="lock-banner-detail">
            <?= h(fmt_datetime($record['locked_at'])) ?>
            <?php
            if (!empty($record['locked_by'])) {
                try {
                    $st_lkr = db()->prepare("SELECT display_name, username FROM users WHERE id=?");
                    $st_lkr->execute([(int)$record['locked_by']]);
                    $_lkr = $st_lkr->fetch();
                    if ($_lkr) echo ' · ' . h($_lkr['display_name'] ?: $_lkr['username']);
                } catch (Throwable $_e) {}
            }
            ?>
        </span>
        <?php if (!empty($record['revision_reason'])): ?>
        <span class="lock-banner-reason">Son revizyon: <?= h($record['revision_reason']) ?></span>
        <?php endif; ?>
    </div>
    <?php if ($_can_unlock): ?>
    <button type="button" class="btn btn-sm btn-ghost" id="rvUnlockBtn">Kilidi Aç</button>
    <?php endif; ?>
</div>
<?php endif; ?>
<div class="page-head rv-head">
    <?php $_lpage = (strpos($list_url, 'cikmalar') !== false) ? 'cikmalar' : 'records'; ?>
    <a href="<?= h($list_url) ?>" class="btn btn-geri rv-back"
       data-list-back="<?= $_lpage ?>" data-record-id="<?= $_syk_ref !== null ? 's' . (int)$_syk_ref : (int)$id ?>">← Liste</a>
    <div class="rv-actions">
        <?php if ((!$_is_locked || $_can_unlock) && can('records.' . (($record['type'] ?? '') === 'cikma' ? 'pallet' : 'loading') . '.edit')): ?>
        <a href="record_edit.php?id=<?= (int)$id ?>" class="btn rv-act-btn">
            <svg class="rv-ico" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 20h9"/><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z"/></svg>
            <span>Düzenle</span>
        </a>
        <?php endif; ?>
        <?php if ($_ysg !== null && (!$_is_locked || $_can_unlock) && sebo_ypl_can() && sebo_ypl_acik(db()) && sebo_ypl_kapali($_ysg) === ''): ?>
        <a href="sebo_yukleme_palet.php?ref=<?= (int)$_ysg['sebo_ref'] ?>" class="btn rv-act-btn">
            <svg class="rv-ico" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 5v14"/><path d="M5 12h14"/><rect x="2" y="2" width="20" height="20" rx="3"/></svg>
            <span>Paletleri Değiştir</span>
        </a>
        <?php endif; ?>
        <?php if ($_yy_baslik && can('records.delete') && can('records.loading.delete') && (!$_is_locked || $_can_unlock)): ?>
        <a href="record_delete.php?id=<?= (int)$id ?>" class="btn rv-act-btn">
            <svg class="rv-ico" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14H6L5 6"/><path d="M10 11v6"/><path d="M14 11v6"/><path d="M9 6V4h6v2"/></svg>
            <span>Sil</span>
        </a>
        <?php endif; ?>
        <a href="record_view.php?id=<?= (int)$id ?>&print=1" class="btn btn-primary rv-act-btn" target="_blank">
            <svg class="rv-ico" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="6 9 6 2 18 2 18 9"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/></svg>
            <span>Yazdır</span>
        </a>
        <?php if (($record['type'] ?? 'yukleme') === 'yukleme'): ?>
        <a href="print_loading.php?id=<?= (int)$id ?>&mode=summary" class="btn rv-act-btn" target="_blank">
            <svg class="rv-ico" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/><polyline points="10 9 9 9 8 9"/></svg>
            <span>Özet Yazdır</span>
        </a>
        <?php endif; ?>
        <?php if (can('reports.export')): ?>
        <a href="record_excel_template.php?id=<?= (int)$id ?>" class="btn rv-act-btn">
            <svg class="rv-ico" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><path d="M8 13h2"/><path d="M8 17h2"/><path d="M14 13h2"/><path d="M14 17h2"/></svg>
            <span>Excel İndir</span>
        </a>
        <?php endif; ?>
        <button type="button" id="bmOpenBtn" class="btn rv-act-btn">
            <svg class="rv-ico" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/><polyline points="3.27 6.96 12 12.01 20.73 6.96"/><line x1="12" y1="22.08" x2="12" y2="12"/></svg>
            <span>Malzeme Çıkışı</span>
        </button>
        <button type="button" id="kalanOpenBtn" class="btn rv-act-btn">
            <svg class="rv-ico" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polygon points="12 2 2 7 12 12 22 7 12 2"/><polyline points="2 17 12 22 22 17"/><polyline points="2 12 12 17 22 12"/></svg>
            <span>Kalan Palet Hesapla</span>
        </button>
        <?php if ($maliyet_links): ?>
        <a href="maliyet_view.php?id=<?= (int)$maliyet_links[0]['id'] ?>" class="btn rv-act-btn">
            <svg class="rv-ico" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="2" width="16" height="20" rx="2"/><line x1="8" y1="6" x2="16" y2="6"/><line x1="8" y1="10" x2="8" y2="10.01"/><line x1="12" y1="10" x2="12" y2="10.01"/><line x1="16" y1="10" x2="16" y2="10.01"/><line x1="8" y1="14" x2="8" y2="14.01"/><line x1="12" y1="14" x2="12" y2="14.01"/><line x1="16" y1="14" x2="16" y2="14.01"/><line x1="8" y1="18" x2="8" y2="18.01"/><line x1="12" y1="18" x2="16" y2="18"/></svg>
            <span>Maliyet<?= count($maliyet_links) > 1 ? ' (' . count($maliyet_links) . ')' : '' ?></span>
        </a>
        <?php elseif ($_is_maliyet_eligible && can_maliyet('create')): ?>
        <a href="maliyet_form.php?record=<?= (int)$id ?>" class="btn rv-act-btn">
            <svg class="rv-ico" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="2" width="16" height="20" rx="2"/><line x1="8" y1="6" x2="16" y2="6"/><line x1="8" y1="10" x2="8" y2="10.01"/><line x1="12" y1="10" x2="12" y2="10.01"/><line x1="16" y1="10" x2="16" y2="10.01"/><line x1="8" y1="14" x2="8" y2="14.01"/><line x1="12" y1="14" x2="12" y2="14.01"/><line x1="16" y1="14" x2="16" y2="14.01"/><line x1="8" y1="18" x2="8" y2="18.01"/><line x1="12" y1="18" x2="16" y2="18"/></svg>
            <span>Maliyet Oluştur</span>
        </a>
        <?php endif; ?>
    </div>
</div>
<?php else: ?>
<div class="print-actions no-print">
    <button onclick="window.print()" class="btn btn-primary">Yazdır</button>
    <a href="record_view.php?id=<?= (int)$id ?>" class="btn btn-ghost">Geri</a>
</div>
<?php endif; ?>

<?php if (!$print && $_ysg !== null): ?>
<?php
    // v700: palet fişi satırı tıklanınca düzenleme penceresi — Düzenle düğmesiyle aynı kapı
    require_once __DIR__ . '/config/yp_baslik_kart.php';
    echo ypsf_fatura_kilidi_kutusu($_ysg);   // v761: faturalı yükleme SEBO'daki gibi kapalı; nedeni burada yazar
    $_ysg_duzenle = ypsf_fatura_kilidi($_ysg) === '' && (!$_is_locked || $_can_unlock) && can('records.edit') && can('records.loading.edit');
    ysg_govde($_ysg, $_ysg_duzenle, $_ysg_duzenle ? ysg_tiklanmayan_kutusu(ysg_tiklanmayanlar(db(), $_ysg)) : '');
    if ($_ysg_duzenle) { require_once __DIR__ . '/config/yp_sebo_form.php'; ypsf_pencere_formu(db(), $id); }
    /* v686: SEBO araç yüklemesi gövdesi; düğmeler ve modallar eski kayıt sayfasınınki */ ?>
<?php elseif (!$print): ?>
<!-- ============================================================
     EKRAN MODU: mobil uyumlu özet (yazdırma değil)
     ============================================================ -->
<section class="print-sheet view-sheet<?= ($record['type'] ?? 'yukleme') === 'cikma' ? '' : ' pt pt-sayfa' ?>">

<div class="view-hdr-card">
    <div class="view-hdr-main">
        <div class="view-hdr-firma"><?= h($record['firma'] ?: '—') ?></div>
        <?php if (($record['type'] ?? 'yukleme') === 'cikma'): ?>
        <div class="view-hdr-parti">
            <?php if (!empty($record['cikis_nedeni'])): ?>
            <span class="cikis-nedeni-badge"><?= h($record['cikis_nedeni']) ?></span>
            <?php else: ?>
            <span class="muted" style="font-size:.85rem">Çıkış Nedeni: —</span>
            <?php endif; ?>
        </div>
        <?php else: ?>
        <div class="view-hdr-parti">Parti No: <strong><?= h($record['parti_no'] ?: '—') ?></strong></div>
        <?php endif; ?>
    </div>
    <div class="view-hdr-meta">
        <div><span>Oluşturulma:</span> <?= h(fmt_datetime($record['created_at'])) ?></div>
        <?php if (!empty($record['updated_at']) && $record['updated_at'] !== $record['created_at']): ?>
        <div><span>Son düzenleme:</span> <?= h(fmt_datetime($record['updated_at'])) ?></div>
        <?php endif; ?>
    </div>
</div>

<?php
$_rv_is_yukleme = ($record['type'] ?? 'yukleme') === 'yukleme';
$_rv_has_nakliye = !empty($record['on_plaka']) || !empty($record['arka_plaka']) ||
                   !empty($record['nakliye_sirketi']) || !empty($record['sofor_adi']) ||
                   !empty($record['telefon']) || !empty($record['ulasim']) || !empty($record['gidecek_ulke']);
$_rv_show_nakliye = $_rv_is_yukleme && $_rv_has_nakliye;
?>
<div class="view-info-cols<?= $_rv_show_nakliye ? '' : ' view-info-cols-single' ?>">
    <div class="view-info-col">
        <h3 class="section-title">Genel Bilgiler</h3>
        <div class="info-grid">
            <div><span class="lbl">Tarih</span><strong><?= h(fmt_date($record['tarih'])) ?></strong></div>
            <div><span class="lbl">Ürün</span><strong><?= h($record['urun'] ?: '—') ?></strong></div>
            <?php if (!empty($record['urun_cesidi'])): ?>
            <div><span class="lbl">Cinsi</span><strong><?= h($record['urun_cesidi']) ?></strong></div>
            <?php endif; ?>
            <div><span class="lbl">Depo</span><strong><?= h($depo_str ?: '—') ?></strong></div>
            <div><span class="lbl">Bölge</span><strong><?= h($record['bolge'] ?: '—') ?></strong></div>
            <?php if ($_rv_is_yukleme): ?>
            <div><span class="lbl">Alıcı</span><strong><?= h($record['alici'] ?: '—') ?></strong></div>
            <?php if (!empty($record['gumruk'])): ?>
            <div><span class="lbl">Gümrük</span><strong><?= h($record['gumruk']) ?></strong></div>
            <?php endif; ?>
            <?php if ($_urun_sahibi_adi !== ''): ?>
            <div><span class="lbl">Ürün Sahibi</span><strong><?= h($_urun_sahibi_adi) ?></strong></div>
            <?php endif; ?>
            <?php if (!empty($record['brand'])): ?>
            <div><span class="lbl">Marka</span><strong><?= h($record['brand']) ?></strong></div>
            <?php endif; ?>
            <div><span class="lbl">Casus No</span><strong><?= h($record['casus_no'] ?: '—') ?></strong></div>
            <?php if (!empty($record['etiket'])): ?>
            <div class="span-2"><span class="lbl">Not</span><strong><?= h($record['etiket']) ?></strong></div>
            <?php endif; ?>
            <?php endif; ?>
            <?php if (!$_rv_is_yukleme && !empty($record['cikis_nedeni'])): ?>
            <div><span class="lbl">Çıkış Nedeni</span><strong><span class="cikis-nedeni-badge"><?= h($record['cikis_nedeni']) ?></span></strong></div>
            <?php endif; ?>
        </div>
    </div>
    <?php if ($_rv_show_nakliye): ?>
    <div class="view-info-col">
        <h3 class="section-title">Nakliye Bilgileri</h3>
        <div class="info-grid">
            <?php if (!empty($record['on_plaka'])): ?>
            <div><span class="lbl">Ön Plaka</span><strong><?= h($record['on_plaka']) ?></strong></div>
            <?php endif; ?>
            <?php if (!empty($record['arka_plaka'])): ?>
            <div><span class="lbl">Arka Plaka</span><strong><?= h($record['arka_plaka']) ?></strong></div>
            <?php endif; ?>
            <?php if (!empty($record['nakliye_sirketi'])): ?>
            <div><span class="lbl">Nakliye Şirketi</span><strong><?= h($record['nakliye_sirketi']) ?></strong></div>
            <?php endif; ?>
            <?php if (!empty($record['sofor_adi'])): ?>
            <div><span class="lbl">Şoför Adı</span><strong><?= h($record['sofor_adi']) ?></strong></div>
            <?php endif; ?>
            <?php if (!empty($record['telefon'])): ?>
            <div><span class="lbl">Telefon</span><strong><?= h($record['telefon']) ?></strong></div>
            <?php endif; ?>
            <?php if (!empty($record['ulasim'])): ?>
            <div><span class="lbl">Ulaşım</span><strong><?= h($record['ulasim']) ?></strong></div>
            <?php endif; ?>
            <?php if (!empty($record['gidecek_ulke'])): ?>
            <div><span class="lbl">Gideceği Ülke</span><strong><?= h($record['gidecek_ulke']) ?></strong></div>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>
</div>

<?php if (!$_rv_is_yukleme): ?>
<h3 class="section-title">Palet Listesi</h3>
<?php else: ?>
<h3 class="section-title">Yükleme Planı</h3>
<?php endif; ?>

<div class="rv-layout">
<div class="rv-pallet-col">

<!-- PC tablo -->
<div class="view-table-wrap">
    <table class="print-table view-table">
        <thead>
        <tr>
            <th>Palet No</th>
            <th>Size</th>
            <th>Kasa Cinsi</th>
            <th>Palet Tipi</th>
            <th>Ürün</th>
            <th>Cinsi</th>
            <th>Depo</th>
            <th class="num">Kasa</th>
            <th class="num">Brüt KG</th>
            <th class="num">Dara KG</th>
            <th class="num">Net KG</th>
        </tr>
        </thead>
        <tbody>
        <?php if (empty($pallets)): ?>
            <tr><td colspan="11" class="muted center">Palet kaydı yok.</td></tr>
        <?php endif; ?>
        <?php foreach ($pallets as $p): ?>
            <tr>
                <td><?= h($p['palet_no']) ?></td>
                <td><?= h($p['size']) ?></td>
                <td><?= h(kasa_label($p['kasa_cinsi_adi'], $p['kasa_cinsi_kg'])) ?></td>
                <td><?= h(kasa_label($p['palet_tipi_adi'], $p['palet_tipi_kg'])) ?></td>
                <td><?= h($p['urun_cinsi']) ?></td>
                <td><?= h(($p['urun_cesidi'] ?? '') !== '' ? $p['urun_cesidi'] : '—') ?></td>
                <td><?= h($p['depo']) ?></td>
                <td class="num"><?= (int)$p['kasa_adeti'] ?></td>
                <td class="num"><?= h(fmt_kg($p['brut_kg'])) ?></td>
                <td class="num"><?= h(fmt_kg($p['dara_kg'])) ?></td>
                <td class="num strong"><?= h(fmt_kg($p['net_kg'])) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot>
        <tr class="totals-row">
            <td colspan="7" class="right strong">TOPLAM</td>
            <td class="num strong"><?= (int)$tot['toplam_kasa'] ?></td>
            <td class="num strong"><?= h(fmt_kg($tot['toplam_brut'])) ?></td>
            <td class="num strong tot-orange"><?= h(fmt_kg(round((float)$tot['toplam_dara']))) ?></td>
            <td class="num strong tot-orange"><?= h(fmt_kg(round((float)$tot['toplam_net']))) ?></td>
        </tr>
        </tfoot>
    </table>
</div>

<!-- Mobil kart -->
<div class="view-cards mobile-only">
    <?php if (empty($pallets)): ?>
        <p class="muted">Palet kaydı yok.</p>
    <?php endif; ?>
    <?php foreach ($pallets as $p): ?>
        <div class="view-card">
            <div class="vc-head">
                <div class="vc-no">Palet <?= h($p['palet_no']) ?></div>
            </div>
            <div class="vc-grid">
                <div><span>Ürün</span><strong><?= h($p['urun_cinsi'] ?: '—') ?></strong></div>
                <?php if (!empty($p['urun_cesidi'])): ?>
                <div><span>Cinsi</span><strong><?= h($p['urun_cesidi']) ?></strong></div>
                <?php endif; ?>
                <div><span>Depo</span><strong><?= h($p['depo'] ?: '—') ?></strong></div>
                <div><span>Kasa Cinsi</span><strong><?= h(kasa_label($p['kasa_cinsi_adi'], $p['kasa_cinsi_kg'])) ?></strong></div>
                <div><span>Palet Tipi</span><strong><?= h(kasa_label($p['palet_tipi_adi'], $p['palet_tipi_kg'])) ?></strong></div>
                <?php if ($p['size']): ?><div class="span-2"><span>Size</span><strong><?= h($p['size']) ?></strong></div><?php endif; ?>
            </div>
            <?php if (!empty($p['materials'])): ?>
                <div class="vc-materials">
                    <div class="vc-mat-title">Malzemeler</div>
                    <?php foreach ($p['materials'] as $m): ?>
                        <div class="vc-mat">
                            <span><?= h(($type_labels[$m['material_type']] ?? '') . ' / ' . $m['material_name']) ?>
                                  × <?= h(fmt_kg($m['quantity'])) ?></span>
                            <?php if (!$print): ?>
                            <button type="button" class="vc-mat-del" data-pmid="<?= (int)$m['id'] ?>" title="Malzemeyi sil">✕</button>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <div class="vc-totals">
                <div class="vc-tot-kasa"><span>Kasa</span><strong><?= (int)$p['kasa_adeti'] ?></strong></div>
                <div class="vc-tot-brut"><span>Brüt</span><strong><?= h(fmt_kg($p['brut_kg'])) ?></strong></div>
                <div><span>Dara</span><strong><?= h(fmt_kg($p['dara_kg'])) ?></strong></div>
                <div><span>Net</span><strong class="strong"><?= h(fmt_kg($p['net_kg'])) ?></strong></div>
            </div>
        </div>
    <?php endforeach; ?>
    <div class="totals view-totals-mobile">
        <div><span>Toplam Kasa</span><strong><?= (int)$tot['toplam_kasa'] ?></strong></div>
        <div><span>Toplam Brüt</span><strong><?= h(fmt_kg($tot['toplam_brut'])) ?></strong></div>
        <div class="tot-orange"><span>Toplam Dara</span><strong><?= h(fmt_kg(round((float)$tot['toplam_dara']))) ?></strong></div>
        <div class="tot-orange"><span>Toplam Net</span><strong class="strong"><?= h(fmt_kg(round((float)$tot['toplam_net']))) ?></strong></div>
    </div>
</div>
</div><!-- /.rv-pallet-col -->

<!-- Sağ: Kasa dağılımı + Ek malzemeler -->
<div class="rv-materials-col">
    <?php if ($_yy_baslik && !empty($pallets)):
        // v693: SEBO araç yüklemesi görünümündeki gibi ürün / kasa cinsi özeti + toplamlar (bağlı palet fişlerinden)
        $_yo = []; $_yfis = [];
        foreach ($pallets as $_p) {
            $_ka = trim((string)($_p['kasa_cinsi_adi'] ?? ''));
            $_k = mb_strtolower((string)($_p['urun_cinsi'] ?? ''), 'UTF-8') . '|' . mb_strtolower($_ka, 'UTF-8');
            $_yo[$_k] ??= ['urun' => (string)($_p['urun_cinsi'] ?? ''), 'kasa' => $_ka, 'palet' => 0, 'adet' => 0, 'brut' => 0.0, 'dara' => 0.0, 'net' => 0.0];
            $_yo[$_k]['palet']++; $_yo[$_k]['adet'] += (int)$_p['kasa_adeti'];
            $_yo[$_k]['brut'] += (float)$_p['brut_kg']; $_yo[$_k]['dara'] += (float)$_p['dara_kg']; $_yo[$_k]['net'] += (float)$_p['net_kg'];
            if (!empty($_p['loading_record_id'])) $_yfis[(int)$_p['loading_record_id']] = true;
        }
    ?>
    <div class="rv-mat-section">
        <div class="rv-mat-section-title">Ürün / Kasa Cinsi Özeti</div>
        <?php foreach ($_yo as $_o): ?>
        <div class="rv-mat-item">
            <div class="rv-mat-name"><?= h($_o['urun'] !== '' ? $_o['urun'] : '—') ?><?= $_o['kasa'] !== '' ? ' · ' . h($_o['kasa']) : '' ?></div>
            <div class="rv-mat-meta"><?= (int)$_o['palet'] ?> palet · <?= h(fmt_kg($_o['adet'])) ?> kasa · brüt <?= h(fmt_kg(round($_o['brut']))) ?> · dara <?= h(fmt_kg(round($_o['dara']))) ?> · net <?= h(fmt_kg(round($_o['net']))) ?></div>
        </div>
        <?php endforeach; ?>
    </div>
    <div class="rv-mat-section">
        <div class="rv-mat-section-title">Toplam</div>
        <div class="rv-mat-row"><span>Palet Fişi</span><strong><?= count($_yfis) ?></strong></div>
        <div class="rv-mat-row"><span>Palet Sayısı</span><strong><?= count($pallets) ?></strong></div>
        <div class="rv-mat-row"><span>Kasa Adeti</span><strong><?= (int)$tot['toplam_kasa'] ?></strong></div>
        <div class="rv-mat-row"><span>Brüt KG</span><strong><?= h(fmt_kg($tot['toplam_brut'])) ?></strong></div>
        <div class="rv-mat-row"><span>Dara KG</span><strong><?= h(fmt_kg(round((float)$tot['toplam_dara']))) ?></strong></div>
        <div class="rv-mat-row rv-mat-total"><span>Net KG</span><strong><?= h(fmt_kg(round((float)$tot['toplam_net']))) ?></strong></div>
    </div>
    <?php endif; ?>
    <?php if (!empty($kasa_breakdown)): ?>
    <div class="rv-mat-section">
        <div class="rv-mat-section-title">Kasa Dağılımı</div>
        <?php foreach ($kasa_breakdown as $name => $adet): ?>
        <div class="rv-mat-row">
            <span><?= h($name) ?></span>
            <strong><?= $adet ?></strong>
        </div>
        <?php endforeach; ?>
        <div class="rv-mat-row rv-mat-total">
            <span>Toplam</span>
            <strong><?= (int)$tot['toplam_kasa'] ?></strong>
        </div>
    </div>
    <?php endif; ?>
    <?php if (!empty($em_groups)): ?>
    <div class="rv-mat-section">
        <div class="rv-mat-section-title">Ek Malzemeler</div>
        <?php foreach ($em_groups as $eg): ?>
        <div class="rv-mat-item">
            <div class="rv-mat-name"><?= h($eg['name']) ?></div>
            <div class="rv-mat-meta"><?= $eg['palet_count'] ?> palet · <?= h(fmt_kg($eg['total_qty'])) ?> adet</div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?php if (empty($kasa_breakdown) && empty($em_groups)): ?>
    <p class="muted" style="font-size:.85rem;margin:0">Malzeme bilgisi yok.</p>
    <?php endif; ?>
</div><!-- /.rv-materials-col -->
</div><!-- /.rv-layout -->
</section>

<?php else: ?>
<!-- ============================================================
     YAZDIRMA MODU
     ============================================================ -->
<?php if (($record['type'] ?? 'yukleme') === 'cikma'): ?>
<!-- ── ÇIKMA YAZDIRMA ŞABLONU ── -->
<div class="cikma-sheet">

    <div class="cikma-print-header">
        <?php $cikis_nedeni_upper = mb_strtoupper(trim((string)($record['cikis_nedeni'] ?? '')), 'UTF-8'); ?>
        <div class="cikma-print-title"><?= $cikis_nedeni_upper !== '' ? h($cikis_nedeni_upper) : 'ÇIKMA' ?></div>
        <div class="cikma-print-subtitle">ÇIKMA RAPORU</div>
    </div>

    <table class="cikma-info-table">
        <tr>
            <th>FİRMA</th><td><?= h($record['firma'] ?? '—') ?></td>
            <th>ÜRÜN</th><td><?= h($record['urun'] ?? '—') ?><?php if (!empty($record['urun_cesidi'])): ?> / <?= h($record['urun_cesidi']) ?><?php endif; ?></td>
            <th>DEPO</th><td><?= h($depo_str) ?></td>
            <th>TARİH</th><td><?= h(fmt_date($record['tarih'])) ?></td>
        </tr>
    </table>

    <table class="cikma-pallets-table">
        <thead>
        <tr>
            <th>Palet No</th>
            <th>Size</th>
            <th>Kasa Cinsi</th>
            <th>Palet Tipi</th>
            <th>Ürün</th>
            <th>Depo</th>
            <th class="num">Kasa Sayısı</th>
            <th class="num">Brüt KG</th>
            <th class="num">Dara KG</th>
            <th class="num">Net KG</th>
        </tr>
        </thead>
        <tbody>
        <?php if (empty($pallets)): ?>
            <tr><td colspan="10" style="text-align:center;color:#999">Palet kaydı yok.</td></tr>
        <?php endif; ?>
        <?php foreach ($pallets as $p):
            $_ck_u1 = trim((string)($p['urun_cinsi'] ?? ''));
            $_ck_u2 = trim((string)($p['urun_cesidi'] ?? ''));
            $_ck_ud = ($_ck_u1 !== '' && $_ck_u2 !== '') ? ($_ck_u1 . ' / ' . $_ck_u2) : ($_ck_u1 !== '' ? $_ck_u1 : ($_ck_u2 !== '' ? $_ck_u2 : '—'));
        ?>
            <tr>
                <td><?= h($p['palet_no'] ?? '—') ?></td>
                <td><?= h($p['size'] ?: '—') ?></td>
                <td><?= h($p['kasa_cinsi_adi'] ?: '—') ?></td>
                <td><?= h($p['palet_tipi_adi'] ?: '—') ?></td>
                <td><?= h($_ck_ud) ?></td>
                <td><?= h($p['depo'] ?: '—') ?></td>
                <td class="num"><?= (int)$p['kasa_adeti'] ?></td>
                <td class="num"><?= h(fmt_kg($p['brut_kg'])) ?></td>
                <td class="num"><?= h(fmt_kg($p['dara_kg'])) ?></td>
                <td class="num cikma-net-kg"><?= h(fmt_kg($p['net_kg'])) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot>
        <tr>
            <td colspan="6">TOPLAM</td>
            <td class="num"><?= (int)$tot['toplam_kasa'] ?></td>
            <td class="num"><?= h(fmt_kg($tot['toplam_brut'])) ?></td>
            <td class="num"><?= h(fmt_kg(round((float)$tot['toplam_dara']))) ?></td>
            <td class="num cikma-net-kg"><?= h(fmt_kg(round((float)$tot['toplam_net']))) ?></td>
        </tr>
        </tfoot>
    </table>

    <table class="cikma-summary-table">
        <thead><tr><th colspan="2">ÖZET</th></tr></thead>
        <tbody>
        <tr><th>Palet Sayısı</th><td><?= count($pallets) ?></td></tr>
        <?php if (!empty($kasa_breakdown)): ?>
        <tr><th>Kasa Cinsi</th><td>
            <?php foreach ($kasa_breakdown as $_kn => $_ka): ?>
            <div><?= h($_kn) ?>: <strong><?= (int)$_ka ?></strong></div>
            <?php endforeach; ?>
        </td></tr>
        <?php endif; ?>
        <?php if (!empty($palet_tipi_breakdown)): ?>
        <tr><th>Palet Cinsi</th><td>
            <?php foreach ($palet_tipi_breakdown as $_ptn => $_pta): ?>
            <div><?= h($_ptn) ?>: <strong><?= (int)$_pta ?></strong></div>
            <?php endforeach; ?>
        </td></tr>
        <?php endif; ?>
        <?php if (!empty($urun_groups)): ?>
        <tr><th>Ürün Cinsi</th><td>
            <?php foreach ($urun_groups as $_uk => $_ug): ?>
            <div><?= h($_uk) ?>: <strong><?= (int)$_ug['kasa'] ?> kasa / <?= h(fmt_kg(round((float)$_ug['net']))) ?> kg</strong></div>
            <?php endforeach; ?>
        </td></tr>
        <?php endif; ?>
        <tr><th>Kasa Toplamı</th><td><strong><?= (int)$tot['toplam_kasa'] ?></strong></td></tr>
        <tr><th>Brüt KG Toplamı</th><td><?= h(fmt_kg($tot['toplam_brut'])) ?></td></tr>
        <tr><th>Dara KG Toplamı</th><td><?= h(fmt_kg(round((float)$tot['toplam_dara']))) ?></td></tr>
        <tr class="cikma-summary-net"><th>Net KG Toplamı</th><td><?= h(fmt_kg(round((float)$tot['toplam_net']))) ?></td></tr>
        </tbody>
    </table>

</div>
<?php else: ?>
<?php
$_b = strtoupper(trim((string)($record['brand'] ?? '')));
// Eski kısa kodlar için geriye dönük uyumluluk; yeni markalar doğrudan ad olarak saklanır
$_brand_names = ['ASYA' => 'ASYA FRESH', 'URAL' => 'URAL', 'URAS' => 'URAS ENERGY', 'AGRO' => 'AGRONATURAL'];
$brand_label = $_b !== '' ? ($_brand_names[$_b] ?? $_b) : 'ASYA FRESH';
?>
<!-- ── YÜKLEME ŞABLONU ── -->
<div class="asya-sheet">

    <!-- ============= ÜST BLOK: Genel bilgiler + ETİKET + Marka ============= -->
    <div class="asya-top">
        <div class="asya-brand-full"><?= h($brand_label) ?></div>
        <div class="asya-top-body">
            <!-- Sol: Genel bilgi alanları -->
            <table class="asya-info">
                <tr><th>FİRMA</th><td colspan="3"><?= h($record['firma']) ?></td></tr>
                <tr><th>BÖLGE</th><td colspan="3"><?= h($record['bolge']) ?></td></tr>
                <tr><th>PARTİ NO</th><td class="parti-no-val" colspan="3"><?= h($record['parti_no']) ?></td></tr>
                <tr><th>GÜMRÜK</th><td colspan="3"><?= h($record['gumruk']) ?></td></tr>
                <tr><th>ŞOFÖR ADI</th><td colspan="3"><?= h($record['sofor_adi']) ?></td></tr>
                <tr><th>CASUS NO</th><td colspan="3" class="ai-casus"><?= h($record['casus_no']) ?></td></tr>
                <tr><th>ÖN PLAKA NO</th><td colspan="3" class="ai-emph"><?= h($record['on_plaka']) ?></td></tr>
                <tr><th>ARKA PLAKA NO</th><td colspan="3" class="ai-emph"><?= h($record['arka_plaka']) ?></td></tr>
                <tr><th>NAKLİYE ŞİRKETİ</th><td colspan="3"><?= h($record['nakliye_sirketi']) ?></td></tr>
                <tr><th>ULAŞIM</th><td colspan="3"><?= h($record['ulasim'] ?? '') ?></td></tr>
                <tr><th>GİDECEĞİ ÜLKE</th><td colspan="3"><?= h($record['gidecek_ulke'] ?? '') ?></td></tr>
                <tr><th>TELEFON</th><td colspan="3"><?= h($record['telefon']) ?></td></tr>
                <tr><th>TARİH</th><td colspan="3" class="ai-emph"><?= h(fmt_date($record['tarih'])) ?></td></tr>
            </table>

            <!-- Sağ: ALICI + ÜRÜN + ETİKET -->
            <div class="asya-right-top">
                <div class="asya-alici-urun-row">
                    <div class="cell-pair asya-alici-cell">
                        <span>ALICI</span>
                        <strong><?= h($record['alici']) ?></strong>
                    </div>
                    <div class="cell-pair asya-urun-cell">
                        <span>ÜRÜN</span>
                        <strong><?= h($record['urun']) ?><?php if (!empty($record['urun_cesidi'])): ?> / <?= h($record['urun_cesidi']) ?><?php endif; ?></strong>
                    </div>
                </div>
                <?php $_etiket_foto = trim((string)($record['etiket_foto'] ?? '')); ?>
                <?php $_etiket_note = trim((string)($record['etiket'] ?? '')); ?>
                <div class="asya-etiket">
                    <img id="etiketImg" class="etiket-img" alt=""
                         <?= $_etiket_foto !== '' ? 'src="' . h($_etiket_foto) . '"' : 'style="display:none"' ?>>
                    <?php if (!($print && $_etiket_foto === '')): ?>
                    <div id="etiketPlaceholder" class="etiket-placeholder"<?= $_etiket_foto !== '' ? ' style="display:none"' : '' ?>>ETİKET</div>
                    <?php endif; ?>
                    <div class="etiket-actions no-print">
                        <label class="etiket-upload-btn">
                            📷 Kamera
                            <input type="file" id="etiketInput" accept="image/*" capture="environment" style="display:none">
                        </label>
                        <label class="etiket-upload-btn">
                            🖼️ Galeri
                            <input type="file" id="etiketGaleri" accept="image/*" style="display:none">
                        </label>
                        <button id="etiketClear" class="etiket-clear-btn"<?= $_etiket_foto !== '' ? '' : ' style="display:none"' ?>>✕ Kaldır</button>
                    </div>
                </div>
            </div>
        </div><!-- .asya-top-body -->
    </div><!-- .asya-top -->

    <!-- ============= ORTA BLOK: Yükleme planı tablosu + Stok çıkışları ============= -->
    <div class="asya-middle">
        <!-- Sol: 26 satırlık palet tablosu -->
        <table class="asya-pallets">
            <thead>
            <tr>
                <th class="th-banner" colspan="9">YÜKLEME PLANI</th>
            </tr>
            <tr>
                <th class="w-no">PALET<br>NO</th>
                <th class="w-kasa">KASA<br>ADETİ</th>
                <th class="w-size">SIZE</th>
                <th class="w-brut">BRÜT<br>KG</th>
                <th class="w-dara">DARA<br>KG</th>
                <th class="w-net">NET<br>KG</th>
                <th class="w-kc">KASA CİNSİ</th>
                <th class="w-uc">ÜRÜN</th>
                <th class="w-depo">DEPO</th>
            </tr>
            </thead>
            <tbody>
            <?php for ($i = 0; $i < $grid_rows; $i++): $p = $pallets_grid[$i];
                $_asya_urun = '';
                if ($p) {
                    $_au1 = trim((string)($p['urun_cinsi'] ?? ''));
                    $_au2 = trim((string)($p['urun_cesidi'] ?? ''));
                    $_asya_urun = ($_au1 !== '' && $_au2 !== '') ? ($_au1 . ' / ' . $_au2) : ($_au1 !== '' ? $_au1 : $_au2);
                }
            ?>
                <tr>
                    <td class="row-no"><?= $i + 1 ?></td>
                    <td class="num"><?= $p ? (int)$p['kasa_adeti'] : '' ?></td>
                    <td><?= $p ? h($p['size']) : '' ?></td>
                    <td class="num"><?= $p ? h(fmt_kg($p['brut_kg'])) : '' ?></td>
                    <td class="num"><?= $p ? h(fmt_kg($p['dara_kg'])) : '' ?></td>
                    <td class="num"><?= $p ? h(fmt_kg($p['net_kg'])) : '' ?></td>
                    <td class="small"><?= $p ? h($p['kasa_cinsi_adi']) : '' ?></td>
                    <td class="small"><?= h($_asya_urun) ?></td>
                    <td class="small"><?= $p ? h($p['depo']) : '' ?></td>
                </tr>
            <?php endfor; ?>
            </tbody>
        </table>

        <!-- Sağ sütun: Stok Çıkışları üstte + Genel Toplam altta -->
        <div class="asya-right-col">

        <table class="asya-stok"<?= $print ? ' style="height:auto;align-self:start"' : '' ?>>
            <thead>
            <tr><th class="th-banner" colspan="2">STOK ÇIKIŞLARI</th></tr>
            <tr>
                <th class="stok-name">MALZEME</th>
                <th class="stok-adet">ADET</th>
            </tr>
            </thead>
            <tbody>
            <?php $stok_shown = 0; foreach ($stok_rows as $sr):
                [$key, $label, $allowed, $match] = $sr;
                $r = stok_satir_topla($stok_use, $defs_by_id, $allowed, $match);
                if ($r['adet'] <= 0) continue;
                $stok_shown++;
                $adet_str = rtrim(rtrim(number_format($r['adet'], 3, ',', '.'), '0'), ',');
            ?>
                <tr>
                    <td class="stok-name"><?= h($label) ?></td>
                    <td class="stok-val"><?= h($adet_str) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>

        <!-- Genel Toplam + Ürün/1..4 -->
        <table class="asya-totals">
            <tr><th class="th-banner" colspan="2">GENEL TOPLAM</th></tr>
            <tr><th>KASA</th><td class="num"><?= (int)$tot['toplam_kasa'] ?></td></tr>
            <tr><th>BRÜT</th><td class="num"><?= h(fmt_kg($tot['toplam_brut'])) ?></td></tr>
            <tr><th>DARA</th><td class="num"><?= h(fmt_kg(round((float)$tot['toplam_dara']))) ?></td></tr>
            <tr><th>NET</th><td class="num strong"><?= h(fmt_kg(round((float)$tot['toplam_net']))) ?></td></tr>

            <?php foreach ($urun_keys as $key):
                $g = $urun_groups[$key] ?? null;
            ?>
                <tr><th class="urun-banner" colspan="2"><?= h(mb_strtoupper($key, 'UTF-8')) ?></th></tr>
                <tr><th>KASA</th><td class="num"><?= $g ? (int)$g['kasa'] : '' ?></td></tr>
                <tr><th>BRÜT</th><td class="num"><?= $g ? h(fmt_kg($g['brut'])) : '' ?></td></tr>
                <tr><th>DARA</th><td class="num"><?= $g ? h(fmt_kg(round($g['dara']))) : '' ?></td></tr>
                <tr><th>NET</th> <td class="num"><?= $g ? h(fmt_kg(round((float)$g['net']))) : '' ?></td></tr>
            <?php endforeach; ?>
        </table>

        <?php
            $_note_val = trim((string)($record['etiket'] ?? ''));
            if ($_note_val !== ''):
        ?>
        <div class="print-note-box">
            <div class="print-note-title">NOT</div>
            <div class="print-note-text"><?= nl2br(h($_note_val)) ?></div>
        </div>
        <?php endif; ?>

        </div><!-- /.asya-right-col -->
    </div>

    <!-- ============= ALT BLOK: Toplam dara satırı ============= -->
    <table class="asya-bottom" style="table-layout:auto">
        <tr>
            <th class="bot-label">TOPLAM</th>
            <th><?= $palet_bottom_label ?></th>
            <?php foreach ($kasa_dara_breakdown as $k): ?>
            <th><?= h(mb_strtoupper($k['name'], 'UTF-8')) ?> KASA<?= $k['unit_kg'] > 0 ? ' (' . h(fmt_unit_kg($k['unit_kg'])) . ' KG)' : '' ?><br>
                <small style="font-size:6pt;font-weight:normal"><?= (int)$k['adet'] ?> ADET</small></th>
            <?php endforeach; ?>
        </tr>
        <tr>
            <td class="bot-label" style="font-weight:700;text-align:center">DARA</td>
            <td class="num"><?= h(fmt_kg(round($palet_sapka_kose_dara))) ?></td>
            <?php foreach ($kasa_dara_breakdown as $k): ?>
            <td class="num"><?= h(fmt_kg(round((float)$k['kg']))) ?></td>
            <?php endforeach; ?>
        </tr>
    </table>

    <!-- Teslim eden / Teslim alan -->
    <div class="asya-signatures">
        <div><span>TESLİM EDEN</span><div class="line"></div></div>
        <div><span>TESLİM ALAN</span><div class="line"></div></div>
    </div>

</div>
<?php endif; /* cikma / yukleme print template */ ?>
<?php endif; /* print / screen */ ?>

<?php if (!$print): ?>
<!-- ============================================================
     KALAN PALET HESAPLAMA MODAL
     ============================================================ -->
<script>window.KALAN_RECORD_ID = <?= (int)$id ?>;</script>

<div id="kalanModal" hidden role="dialog" aria-modal="true" aria-labelledby="kalanModalTitle">
  <div class="kalan-panel">

    <div class="kalan-header">
      <h2 id="kalanModalTitle">Kalan Palet Hesaplama</h2>
      <button class="kalan-close" aria-label="Kapat">✕</button>
    </div>

    <!-- 1) Hedef -->
    <div class="kalan-section">
      <p class="kalan-section-title">Hedef</p>
      <div class="kalan-target-row">
        <div class="kalan-field">
          <label for="kalanTargetKg">Hedef Toplam Kilo (kg)</label>
          <input id="kalanTargetKg" class="kalan-input" type="number" step="0.001" min="0" placeholder="örn. 25000">
        </div>
        <div class="kalan-field">
          <label for="kalanTargetPc">Hedef Palet Sayısı</label>
          <input id="kalanTargetPc" class="kalan-input" type="number" min="0" step="1" placeholder="örn. 26">
        </div>
        <div>
          <button id="kalanSaveTarget" class="kalan-btn kalan-btn-ghost">Kaydet</button>
        </div>
      </div>
    </div>

    <!-- 2) Mevcut Durum -->
    <div class="kalan-section">
      <p class="kalan-section-title">Mevcut Durum</p>
      <div id="kalanStatus" class="kalan-stat-grid">
        <div class="kalan-stat"><span>Yükleniyor…</span></div>
      </div>
    </div>

    <!-- 3) Kasa Tipi Ortalamaları -->
    <div class="kalan-section">
      <p class="kalan-section-title">Kasa Tipi Ortalamaları</p>
      <div class="kalan-table-wrap">
        <table class="kalan-table">
          <thead>
            <tr>
              <th>Kasa Adeti</th>
              <th>Ort. kg / Palet</th>
              <th>Kaynak</th>
              <th></th>
            </tr>
          </thead>
          <tbody id="kalanCrateRows">
            <tr><td colspan="4" class="muted center" style="padding:12px">Yükleniyor…</td></tr>
          </tbody>
        </table>
      </div>

      <!-- Yeni kasa ekle formu -->
      <div id="kalanCrateAdd" hidden class="kalan-add-form">
        <div class="kalan-field">
          <label for="kalanNewCount">Kasa Adeti</label>
          <input id="kalanNewCount" class="kalan-input" type="number" min="1" step="1" placeholder="örn. 90">
        </div>
        <div class="kalan-field">
          <label for="kalanNewAvg">Ort. kg / Palet</label>
          <input id="kalanNewAvg" class="kalan-input" type="number" step="0.1" min="1" placeholder="örn. 970">
        </div>
        <button id="kalanConfirmAdd" class="kalan-btn kalan-btn-primary">Ekle</button>
        <button id="kalanCancelAdd" class="kalan-btn kalan-btn-ghost">İptal</button>
      </div>

      <div class="kalan-actions">
        <button id="kalanAddCrate" class="kalan-btn kalan-btn-ghost">+ Kasa Tipi Ekle</button>
        <button id="kalanAutoAll" class="kalan-btn kalan-btn-ghost">⟳ Tümünü Otomatik Hesapla</button>
      </div>
    </div>

    <!-- 4) Hesapla -->
    <div class="kalan-section">
      <p class="kalan-section-title">Kombinasyon Hesapla</p>
      <button id="kalanCalcBtn" class="kalan-btn kalan-btn-primary" style="width:100%">Hesapla</button>
    </div>

    <!-- 5) Sonuçlar -->
    <div id="kalanResults" hidden class="kalan-section">
      <p class="kalan-section-title">Önerilen Plan</p>
      <div id="kalanBestPlan"></div>

      <p class="kalan-section-title" style="margin-top:18px">Tüm Kombinasyonlar</p>
      <div class="kalan-table-wrap">
        <table class="kalan-table kalan-combos-table">
          <thead>
            <tr>
              <th class="combo-cell">Kombinasyon</th>
              <th class="num">Tahmini kg</th>
              <th class="num">Final kg</th>
              <th class="num">Fark</th>
              <th>Durum</th>
            </tr>
          </thead>
          <tbody id="kalanCombosBody"></tbody>
        </table>
      </div>
    </div>

  </div><!-- .kalan-panel -->
</div><!-- #kalanModal -->

<script src="assets/kalan.js"></script>

<!-- ============================================================
     TOPLU MALZEME ÇIKIŞI MODAL
     ============================================================ -->
<div id="bmOverlay" class="pm-overlay" style="display:none" role="dialog" aria-modal="true" aria-labelledby="bmTitle">
  <div class="pm-dialog">
    <div class="pm-header">
      <h2 class="pm-title" id="bmTitle">Malzeme Çıkışı Ekle</h2>
      <button type="button" class="pm-close" id="bmClose" aria-label="Kapat">✕</button>
    </div>

    <!-- Tab bar -->
    <div class="bm-tabs">
      <button type="button" class="bm-tab-btn active" data-tab="single">Malzeme Ekle</button>
      <button type="button" class="bm-tab-btn" data-tab="tpl">Şablonlar</button>
      <button type="button" class="bm-tab-btn" data-tab="remove">Eklenenleri Sil<span id="bmRmCount"><?= !empty($extra_materials) ? ' (' . count($extra_materials) . ')' : '' ?></span></button>
    </div>

    <div class="pm-body">

      <!-- ── Çoklu malzeme tablo paneli ── -->
      <div class="bm-panel" id="bmPanelSingle" style="margin-bottom:10px">
        <div class="mat-table-wrap table-wrap">
          <table class="mat-pick-table" id="bmMatTable">
            <thead>
              <tr>
                <th>Malzeme Cinsi</th>
                <th>Malzeme Adı</th>
                <th>Adet</th>
                <th class="mat-col-act"></th>
              </tr>
            </thead>
            <tbody id="bmMatTbody"></tbody>
          </table>
          <div class="mat-table-foot">
            <button type="button" class="btn btn-sm btn-ghost mat-add-extra-row" id="bmAddRowBtn">+ Satır Ekle</button>
            <span id="bmSelInfo" class="muted" style="font-size:.8rem"></span>
          </div>
        </div>
        <div id="bmSelectedList" class="mat-selected-list"></div>
      </div>

      <!-- ── Şablonlar paneli ── -->
      <div class="bm-panel" id="bmPanelTpl" hidden>
        <div id="bmTplList" class="bm-tpl-list"></div>
        <button type="button" class="btn btn-sm" id="bmTplNewBtn">+ Yeni Şablon Oluştur</button>

        <div id="bmTplForm" class="bm-create-form" hidden>
          <h4 id="bmTplFormTitle">Yeni Şablon</h4>
          <label class="pm-label" style="margin-bottom:10px">
            <span>Şablon Adı *</span>
            <input type="text" id="bmTplName" placeholder="Ör: İhracat Seti">
          </label>
          <div id="bmTplMatRows" class="bm-tpl-mat-rows"></div>
          <button type="button" class="btn btn-sm btn-ghost" id="bmTplAddRow" style="margin-bottom:12px">+ Satır Ekle</button>
          <div style="display:flex;gap:8px;align-items:center">
            <button type="button" class="btn btn-sm btn-primary" id="bmTplSaveBtn">Kaydet</button>
            <button type="button" class="btn btn-sm btn-ghost"   id="bmTplCancelBtn">Vazgeç</button>
            <button type="button" class="btn btn-sm btn-danger"  id="bmTplDeleteBtn" hidden style="margin-left:auto">Sil</button>
          </div>
          <p id="bmTplStatus" class="bm-status" style="margin-top:6px"></p>
        </div>
      </div>

      <!-- ── Eklenenleri Sil paneli — JS tarafından accordion olarak doldurulur ── -->
      <div class="bm-panel" id="bmPanelRemove" hidden>
        <div id="bmRmAccordion"></div>
        <p id="bmRmStatus" class="bm-status"></p>
      </div>

      <!-- ── Palet seçimi (her iki modda ortak) ── -->
      <div class="bm-pallets-head">
        <div class="bm-pallets-title" style="font-size:.78rem;font-weight:700;text-transform:uppercase;letter-spacing:.04em;color:var(--muted);padding:0 12px 2px">Uygulanacak Paletler</div>
        <label class="bm-check-label">
          <input type="checkbox" id="bmAll" checked>
          <strong>Tüm Paletler</strong>
          <span class="muted">(<?= count($pallets) - $_kayitsiz ?> palet seçildi)</span>
        </label>
        <?php if ($_kayitsiz): ?><p class="muted" style="font-size:.8rem;margin:0;padding:0 12px 6px"><?= $_kayitsiz ?> palet seçilemez: bizde palet kaydı yok, malzeme bağlanamaz.</p><?php endif; ?>
      </div>
      <div class="bm-pallet-list">
        <?php foreach ($pallets as $p): ?>
        <label class="bm-check-label"<?= !empty($p['kayitsiz']) ? ' data-kayitsiz="1"' : '' ?>>
          <?php if (!empty($p['kayitsiz'])): /* v761: bizde palet kaydı yok, malzeme bağlanacak yer yok; listede görünür, seçilemez */ ?>
          <input type="checkbox" disabled>
          <?php else: ?>
          <input type="checkbox" class="bm-pallet-cb" value="<?= (int)$p['id'] ?>" checked>
          <?php endif; ?>
          <span>Palet <?= h($p['palet_no']) ?></span>
          <span class="muted"><?php if (!empty($p['kasa_cinsi_adi'])): ?><?= h($p['kasa_cinsi_adi']) ?><?php if (!empty($p['size'])): ?> (<?= h($p['size']) ?>)<?php endif; ?> · <?php endif; ?><?= (int)$p['kasa_adeti'] ?> kasa · <?= h(fmt_kg($p['brut_kg'])) ?> kg</span>
        </label>
        <?php endforeach; ?>
      </div>

      <p id="bmStatus" class="bm-status"></p>
    </div>

    <div class="pm-footer">
      <button type="button" class="btn btn-ghost" id="bmCancel">İptal</button>
      <button type="button" class="btn btn-primary" id="bmApply">Uygula</button>
    </div>
  </div>
</div>
<?php endif; ?>

<?php if (!$print): ?>
<script>
/* ── Toplu Malzeme Çıkışı Modal ── */
(function () {
    var CSRF     = document.querySelector('meta[name="csrf-token"]').content;
    var REC_ID   = <?= (int)$id ?>;

    var overlay  = document.getElementById('bmOverlay');
    var openBtn  = document.getElementById('bmOpenBtn');
    var statusEl = document.getElementById('bmStatus');
    var allCb    = document.getElementById('bmAll');
    var applyBtn = document.getElementById('bmApply');

    /* ── PHP malzeme ve tür listesi ── */
    <?php
    $bm_types_list = [];
    foreach ($bm_allowed_types as $tkey) {
        $bm_types_list[] = [
            'key'   => $tkey,
            'label' => $type_labels[$tkey] ?? $tkey,
        ];
    }
    $bm_mat_list = [];
    foreach ($bm_materials as $m) {
        if (!in_array($m['type'], $bm_allowed_types, true)) continue;
        $bm_mat_list[] = [
            'id'       => (int)$m['id'],
            'name'     => $m['name'],
            'type'     => $type_labels[$m['type']] ?? $m['type'],
            'type_key' => $m['type'],
            'unit'     => (float)$m['unit_dara_kg'],
        ];
    }
    ?>
    var BM_TYPES = <?= json_encode($bm_types_list, JSON_UNESCAPED_UNICODE) ?>;
    var BM_MATS  = <?= json_encode($bm_mat_list, JSON_UNESCAPED_UNICODE) ?>;
    var bmNeedsReload = false;

    /* ── Yardımcılar ── */
    /* Türkçe/İngilizce sayı formatını güvenli çöz: "1.234,5"→1234.5, "1,234.5"→1234.5,
       "8"→8, "8,5"→8.5. Çıplak nokta binlik ayracı sayılır (ör. "1.000"→1000) —
       num()/parse_decimal ile aynı mantık; "nokta" yanlış hesabını önler. */
    function parseN(v) {
        if (v === null || v === undefined || v === '') return 0;
        if (typeof v === 'number') return isFinite(v) ? v : 0;
        var s = String(v).replace(/\s/g, '');
        var hasComma = s.indexOf(',') !== -1, hasDot = s.indexOf('.') !== -1;
        if (hasComma && hasDot) {
            if (s.lastIndexOf('.') > s.lastIndexOf(',')) s = s.split(',').join('');
            else { s = s.split('.').join(''); s = s.replace(',', '.'); }
        } else if (hasComma) {
            s = s.replace(',', '.');
        } else if (hasDot) {
            s = s.split('.').join('');   // çıplak nokta = binlik ayracı
        }
        var n = parseFloat(s);
        return isFinite(n) ? n : 0;
    }
    function fmtN(n)   {
        var s = n.toLocaleString('tr-TR', {minimumFractionDigits:0, maximumFractionDigits:3});
        return s;
    }
    function esc(s)    { var d = document.createElement('div'); d.textContent = s; return d.innerHTML; }
    function getSelectedPalletIds() {
        var ids = [];
        document.querySelectorAll('.bm-pallet-cb:checked').forEach(function(cb) { ids.push(parseInt(cb.value)); });
        return ids;
    }

    /* ── Tab yönetimi ── */
    var activeTab = 'single';
    document.querySelectorAll('.bm-tab-btn').forEach(function(btn) {
        btn.addEventListener('click', function() {
            activeTab = btn.dataset.tab;
            document.querySelectorAll('.bm-tab-btn').forEach(function(b) { b.classList.remove('active'); });
            btn.classList.add('active');
            document.getElementById('bmPanelSingle').hidden = (activeTab !== 'single');
            document.getElementById('bmPanelTpl').hidden    = (activeTab !== 'tpl');
            var rmPanel = document.getElementById('bmPanelRemove');
            if (rmPanel) rmPanel.hidden = (activeTab !== 'remove');
            applyBtn.style.display = (activeTab === 'single') ? '' : 'none';
            // Palet seçimi "Eklenenleri Sil" modunda gereksiz → gizle
            var palHead = document.querySelector('.bm-pallets-head');
            var palList = document.querySelector('.bm-pallet-list');
            var showPal = (activeTab !== 'remove');
            if (palHead) palHead.style.display = showPal ? '' : 'none';
            if (palList) palList.style.display = showPal ? '' : 'none';
            if (activeTab === 'tpl') loadTemplates();
            if (activeTab === 'remove') loadExtraMaterials();
        });
    });

    /* ── Malzeme tablo UI ── */
    var bmTbody    = document.getElementById('bmMatTbody');
    var bmAddRowBtn = document.getElementById('bmAddRowBtn');
    var bmSelInfo  = document.getElementById('bmSelInfo');
    var bmSelList  = document.getElementById('bmSelectedList');

    var activeTypes = BM_TYPES.filter(function(t) {
        return BM_MATS.some(function(m) { return m.type_key === t.key; });
    });

    function populateMatNames(nameSel, typeKey) {
        nameSel.innerHTML = '';
        var emptyOpt = document.createElement('option');
        emptyOpt.value = '';
        emptyOpt.textContent = '-- seçiniz --';
        nameSel.appendChild(emptyOpt);
        BM_MATS.forEach(function(m) {
            if (m.type_key !== typeKey) return;
            var opt = document.createElement('option');
            opt.value = m.id;
            opt.textContent = m.name;
            nameSel.appendChild(opt);
        });
    }

    function syncBmSelection() {
        if (!bmTbody) return;
        var selected = [];
        bmTbody.querySelectorAll('tr').forEach(function(tr) {
            var nameSel = tr.querySelector('.mat-pick-name');
            var qtyInp  = tr.querySelector('.mat-pick-qty');
            if (!nameSel || !qtyInp) return;
            var mid = parseInt(nameSel.value, 10) || 0;
            var qty = parseN(qtyInp.value);
            var isSel = (mid > 0 && qty > 0);
            tr.classList.toggle('is-selected', isSel);
            if (isSel) {
                var opt = nameSel.options[nameSel.selectedIndex];
                selected.push({
                    tr: tr,
                    nameSel: nameSel,
                    qtyInp: qtyInp,
                    mid: mid,
                    name: opt ? opt.textContent : '',
                    qty: qty
                });
            }
        });

        if (bmSelInfo) {
            bmSelInfo.textContent = selected.length > 0 ? (selected.length + ' malzeme seçildi') : '';
        }
        if (bmSelList) {
            bmSelList.innerHTML = '';
            selected.forEach(function(item) {
                var chip = document.createElement('span');
                chip.className = 'mat-chip';
                chip.innerHTML = '<span>' + esc(item.name) + ' × ' + esc(fmtN(item.qty)) + '</span>';
                var del = document.createElement('button');
                del.type = 'button';
                del.className = 'mat-chip-rm';
                del.title = 'Seçimi kaldır';
                del.textContent = '×';
                del.addEventListener('click', function() {
                    item.nameSel.value = '';
                    item.qtyInp.value = '';
                    syncBmSelection();
                });
                chip.appendChild(del);
                bmSelList.appendChild(chip);
            });
        }
    }

    function createBmRow(typeKey, isExtra) {
        var tr = document.createElement('tr');
        tr.className = 'mat-pick-row';
        var chosenKey = typeKey || (activeTypes[0] ? activeTypes[0].key : '');

        var tdType = document.createElement('td');
        var typeSel = document.createElement('select');
        typeSel.className = 'mat-pick-type';
        activeTypes.forEach(function(t) {
            var opt = document.createElement('option');
            opt.value = t.key;
            opt.textContent = t.label;
            if (t.key === chosenKey) opt.selected = true;
            typeSel.appendChild(opt);
        });
        tdType.appendChild(typeSel);

        var tdName = document.createElement('td');
        var nameSel = document.createElement('select');
        nameSel.className = 'mat-pick-name';
        populateMatNames(nameSel, chosenKey);
        tdName.appendChild(nameSel);

        var tdQty = document.createElement('td');
        var qtyInp = document.createElement('input');
        qtyInp.type = 'text';
        qtyInp.inputMode = 'decimal';
        qtyInp.className = 'num mat-pick-qty';
        qtyInp.placeholder = '0';
        tdQty.appendChild(qtyInp);

        var tdAct = document.createElement('td');
        tdAct.className = 'mat-col-act';
        if (isExtra) {
            var delBtn = document.createElement('button');
            delBtn.type = 'button';
            delBtn.className = 'mat-row-del';
            delBtn.title = 'Satırı kaldır';
            delBtn.textContent = '×';
            delBtn.addEventListener('click', function() {
                tr.remove();
                syncBmSelection();
            });
            tdAct.appendChild(delBtn);
        }

        typeSel.addEventListener('change', function() {
            populateMatNames(nameSel, typeSel.value);
            qtyInp.value = '';
            syncBmSelection();
        });
        nameSel.addEventListener('change', function() {
            if (nameSel.value !== '') {
                if (parseN(qtyInp.value) <= 0) qtyInp.value = '1';
            } else {
                qtyInp.value = '';
            }
            syncBmSelection();
        });
        qtyInp.addEventListener('input', syncBmSelection);

        tr.appendChild(tdType);
        tr.appendChild(tdName);
        tr.appendChild(tdQty);
        tr.appendChild(tdAct);
        return tr;
    }

    function initBmTable() {
        if (!bmTbody) return;
        bmTbody.innerHTML = '';
        activeTypes.forEach(function(t) {
            bmTbody.appendChild(createBmRow(t.key, false));
        });
        syncBmSelection();
    }

    if (bmAddRowBtn) {
        bmAddRowBtn.addEventListener('click', function() {
            if (!activeTypes.length) return;
            var row = createBmRow(activeTypes[0].key, true);
            bmTbody.appendChild(row);
            var sel = row.querySelector('.mat-pick-name');
            if (sel) sel.focus();
        });
    }

    initBmTable();

    /* ── Açma/Kapama ── */
    function openModal() {
        overlay.style.display = 'flex';
        document.body.style.overflow = 'hidden';
        statusEl.textContent = '';
        if (bmTbody && !bmTbody.children.length) initBmTable();
        if (activeTab === 'tpl') loadTemplates();
        if (activeTab === 'remove') loadExtraMaterials();
    }
    function closeModal() {
        overlay.style.display = 'none';
        document.body.style.overflow = '';
        if (bmNeedsReload) {
            location.reload();
        }
    }
    if (openBtn) openBtn.addEventListener('click', openModal);
    document.getElementById('bmClose').addEventListener('click', closeModal);
    document.getElementById('bmCancel').addEventListener('click', closeModal);
    overlay.addEventListener('click', function(e) { if (e.target === overlay) closeModal(); });
    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape' && overlay.style.display !== 'none') closeModal();
    });

    /* ── Palet seçimi ── */
    allCb.addEventListener('change', function() {
        document.querySelectorAll('.bm-pallet-cb').forEach(function(cb) { cb.checked = allCb.checked; });
        updateCount();
    });
    function updateCount() {
        var total   = document.querySelectorAll('.bm-pallet-cb').length;
        var checked = document.querySelectorAll('.bm-pallet-cb:checked').length;
        allCb.checked       = (total === checked);
        allCb.indeterminate = (checked > 0 && checked < total);
        allCb.closest('label').querySelector('span.muted').textContent = '(' + checked + ' palet seçildi)';
    }
    document.querySelectorAll('.bm-pallet-cb').forEach(function(cb) { cb.addEventListener('change', updateCount); });

    /* ── Çoklu malzeme: Uygula ── */
    applyBtn.addEventListener('click', function() {
        var materials = [];
        if (bmTbody) {
            bmTbody.querySelectorAll('tr').forEach(function(tr) {
                var nameSel = tr.querySelector('.mat-pick-name');
                var qtyInp  = tr.querySelector('.mat-pick-qty');
                if (!nameSel || !qtyInp) return;
                var mid = parseInt(nameSel.value, 10) || 0;
                var qty = parseN(qtyInp.value);
                if (mid > 0 && qty > 0) {
                    materials.push({material_id: mid, quantity: qty});
                }
            });
        }
        if (!materials.length) {
            statusEl.textContent = 'En az bir malzeme ve adet seçiniz.';
            statusEl.style.color = 'var(--danger)';
            return;
        }
        var ids = getSelectedPalletIds();
        if (!ids.length) {
            statusEl.textContent = 'En az bir palet seçiniz.';
            statusEl.style.color = 'var(--danger)';
            return;
        }
        sendMaterials(materials, ids, applyBtn);
    });

    /* ── API: malzeme gönder ── */
    function sendMaterials(materials, palletIds, triggerBtn) {
        if (triggerBtn) triggerBtn.disabled = true;
        statusEl.textContent = 'Uygulanıyor…';
        statusEl.style.color = 'var(--muted)';

        fetch('api_bulk_material.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({csrf: CSRF, record_id: REC_ID, materials: materials, pallet_ids: palletIds})
        })
        .then(function(r) { return r.json(); })
        .then(function(data) {
            if (triggerBtn) triggerBtn.disabled = false;
            if (data.ok) {
                bmNeedsReload = true;
                initBmTable();
                statusEl.textContent = '✓ ' + materials.length + ' malzeme ' + data.updated + ' palete eklendi ve stoktan düşüldü.';
                statusEl.style.color = 'var(--success)';
                loadExtraMaterials();
            } else {
                statusEl.textContent = 'Hata: ' + (data.error || 'Bilinmeyen hata');
                statusEl.style.color = 'var(--danger)';
            }
        })
        .catch(function() {
            if (triggerBtn) triggerBtn.disabled = false;
            statusEl.textContent = 'Bağlantı hatası.';
            statusEl.style.color = 'var(--danger)';
        });
    }

    /* ════════════════════════════════════
       ŞABLONLAR
    ════════════════════════════════════ */
    var tplListEl   = document.getElementById('bmTplList');
    var tplNewBtn   = document.getElementById('bmTplNewBtn');
    var tplForm     = document.getElementById('bmTplForm');
    var tplNameInp  = document.getElementById('bmTplName');
    var tplRowsCont = document.getElementById('bmTplMatRows');
    var tplAddRow   = document.getElementById('bmTplAddRow');
    var tplSaveBtn  = document.getElementById('bmTplSaveBtn');
    var tplCancelBtn= document.getElementById('bmTplCancelBtn');
    var tplStatus   = document.getElementById('bmTplStatus');
    var tplFormTitle= document.getElementById('bmTplFormTitle');
    var tplDeleteBtn= document.getElementById('bmTplDeleteBtn');
    var editingTplId = null;   // null → yeni; sayı → düzenleme

    /* Malzeme select seçeneği oluştur */
    function buildMatSelect(selectedId) {
        var sel = document.createElement('select');
        sel.className = 'tpl-mat-sel';
        var emptyOpt = document.createElement('option');
        emptyOpt.value = ''; emptyOpt.textContent = '-- seçiniz --';
        sel.appendChild(emptyOpt);

        // Gruplanmış
        var groups = {};
        BM_MATS.forEach(function(m) {
            if (!groups[m.type]) groups[m.type] = [];
            groups[m.type].push(m);
        });
        Object.keys(groups).forEach(function(gname) {
            var og = document.createElement('optgroup');
            og.label = gname;
            groups[gname].forEach(function(m) {
                var opt = document.createElement('option');
                opt.value = m.id;
                opt.dataset.unit = m.unit;
                opt.textContent = m.name + ' (' + fmtN(m.unit) + ' kg)';
                if (String(m.id) === String(selectedId)) opt.selected = true;
                og.appendChild(opt);
            });
            sel.appendChild(og);
        });
        return sel;
    }

    /* Şablon satırı ekle */
    function addTplRow(matId, qty) {
        var row = document.createElement('div');
        row.className = 'bm-tpl-mat-row';
        var sel = buildMatSelect(matId || '');
        var qtyInpR = document.createElement('input');
        qtyInpR.type = 'text'; qtyInpR.inputMode = 'decimal';
        qtyInpR.className = 'tpl-mat-qty num'; qtyInpR.value = qty || 1; qtyInpR.placeholder = 'Adet';
        var delBtn = document.createElement('button');
        delBtn.type = 'button'; delBtn.className = 'btn btn-sm btn-ghost tpl-row-del'; delBtn.textContent = '✕';
        delBtn.addEventListener('click', function() { row.remove(); });
        row.appendChild(sel); row.appendChild(qtyInpR); row.appendChild(delBtn);
        tplRowsCont.appendChild(row);
    }

    tplAddRow.addEventListener('click', function() { addTplRow(); });

    /* Yeni şablon formunu aç */
    tplNewBtn.addEventListener('click', function() {
        editingTplId = null;
        tplFormTitle.textContent = 'Yeni Şablon';
        tplDeleteBtn.hidden = true;
        tplForm.hidden = false;
        tplNewBtn.hidden = true;
        tplNameInp.value = '';
        tplRowsCont.innerHTML = '';
        tplStatus.textContent = '';
        addTplRow(); // Başlangıçta 1 boş satır
        tplNameInp.focus();
    });
    /* Mevcut şablonu düzenlemek için formu doldur */
    function openTplEdit(tpl) {
        editingTplId = tpl.id;
        tplFormTitle.textContent = 'Şablon Düzenle';
        tplDeleteBtn.hidden = false;
        tplForm.hidden = false;
        tplNewBtn.hidden = true;
        tplNameInp.value = tpl.name || '';
        tplRowsCont.innerHTML = '';
        tplStatus.textContent = '';
        (tpl.items || []).forEach(function(it) { addTplRow(it.material_id, parseN(it.quantity)); });
        if (!(tpl.items || []).length) addTplRow();
        tplNameInp.focus();
    }
    tplCancelBtn.addEventListener('click', function() {
        tplForm.hidden = true;
        tplNewBtn.hidden = false;
        editingTplId = null;
    });
    /* Düzenleme alanı içinde Sil */
    tplDeleteBtn.addEventListener('click', function() {
        if (!editingTplId) return;
        if (!confirm('Bu şablonu silmek istediğinize emin misiniz?')) return;
        tplDeleteBtn.disabled = true;
        fetch('api_templates.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({csrf: CSRF, action: 'delete', id: editingTplId})
        })
        .then(function(r) { return r.json(); })
        .then(function(data) {
            tplDeleteBtn.disabled = false;
            if (data.ok) {
                tplForm.hidden = true; tplNewBtn.hidden = false; editingTplId = null;
                loadTemplates();
            } else {
                tplStatus.textContent = 'Hata: ' + (data.error || 'Bilinmeyen hata');
                tplStatus.style.color = 'var(--danger)';
            }
        })
        .catch(function() { tplDeleteBtn.disabled = false; tplStatus.textContent = 'Bağlantı hatası.'; tplStatus.style.color = 'var(--danger)'; });
    });

    /* Şablon kaydet */
    tplSaveBtn.addEventListener('click', function() {
        var name = tplNameInp.value.trim();
        if (!name) { tplStatus.textContent = 'Şablon adı gerekli.'; tplStatus.style.color = 'var(--danger)'; return; }
        var items = [];
        tplRowsCont.querySelectorAll('.bm-tpl-mat-row').forEach(function(row) {
            var mid = parseInt(row.querySelector('.tpl-mat-sel').value);
            var qty = parseN(row.querySelector('.tpl-mat-qty').value);
            if (mid && qty > 0) items.push({material_id: mid, quantity: qty});
        });
        if (!items.length) { tplStatus.textContent = 'En az bir malzeme ekleyin.'; tplStatus.style.color = 'var(--danger)'; return; }

        tplSaveBtn.disabled = true;
        tplStatus.textContent = 'Kaydediliyor…'; tplStatus.style.color = 'var(--muted)';

        var payload = editingTplId
            ? {csrf: CSRF, action: 'update', id: editingTplId, name: name, items: items}
            : {csrf: CSRF, action: 'save', name: name, items: items};
        fetch('api_templates.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify(payload)
        })
        .then(function(r) { return r.json(); })
        .then(function(data) {
            tplSaveBtn.disabled = false;
            if (data.ok) {
                tplForm.hidden = true; tplNewBtn.hidden = false; editingTplId = null;
                tplStatus.textContent = '';
                loadTemplates();
            } else {
                tplStatus.textContent = 'Hata: ' + (data.error || 'Bilinmeyen hata');
                tplStatus.style.color = 'var(--danger)';
            }
        })
        .catch(function() {
            tplSaveBtn.disabled = false;
            tplStatus.textContent = 'Bağlantı hatası.'; tplStatus.style.color = 'var(--danger)';
        });
    });

    /* Şablon listesini yükle */
    function loadTemplates() {
        tplListEl.innerHTML = '<div class="bm-tpl-empty">Yükleniyor…</div>';
        fetch('api_templates.php')
        .then(function(r) { return r.json(); })
        .then(function(list) { renderTemplates(list); })
        .catch(function() { tplListEl.innerHTML = '<div class="bm-tpl-empty">Yüklenemedi.</div>'; });
    }

    /* Şablon listesini render et */
    function renderTemplates(list) {
        if (!list.length) {
            tplListEl.innerHTML = '<div class="bm-tpl-empty">Henüz şablon yok. "Yeni Şablon Oluştur" ile başlayın.</div>';
            return;
        }
        tplListEl.innerHTML = '';
        list.forEach(function(tpl) {
            var itemsText = tpl.items.map(function(it) {
                return esc(it.material_name) + ' ×' + fmtN(parseN(it.quantity));
            }).join(', ');

            var card = document.createElement('div');
            card.className = 'bm-tpl-card';
            card.innerHTML =
                '<div class="bm-tpl-info">' +
                  '<div class="bm-tpl-name">' + esc(tpl.name) + '</div>' +
                  '<div class="bm-tpl-items">' + (itemsText || '<em>—</em>') + '</div>' +
                '</div>' +
                '<div class="bm-tpl-actions">' +
                  '<button class="btn btn-sm btn-primary" data-apply="' + tpl.id + '">Uygula</button>' +
                  '<button class="btn btn-sm btn-ghost tpl-edit-btn" data-edit="' + tpl.id + '">Düzenle</button>' +
                '</div>';

            card.querySelector('[data-apply]').addEventListener('click', function() {
                var ids = getSelectedPalletIds();
                if (!ids.length) { alert('En az bir palet seçiniz.'); return; }
                var materials = tpl.items.map(function(it) {
                    return {material_id: parseInt(it.material_id), quantity: parseN(it.quantity)};
                });
                sendMaterials(materials, ids, this);
            });

            card.querySelector('[data-edit]').addEventListener('click', function() {
                openTplEdit(tpl);
            });

            tplListEl.appendChild(card);
        });
    }

    /* ── Malzeme sil (palet görünümündeki bireysel butonlar) ── */
    document.querySelectorAll('.vc-mat-del').forEach(function(btn) {
        btn.addEventListener('click', function() {
            if (!confirm('Bu malzemeyi paletden silmek istediğinizden emin misiniz?')) return;
            btn.disabled = true;
            fetch('api_bulk_material.php', {
                method: 'POST',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({csrf: CSRF, record_id: REC_ID, action: 'delete', pm_id: parseInt(btn.dataset.pmid)})
            })
            .then(function(r) { return r.json(); })
            .then(function(data) {
                if (data.ok) { location.reload(); }
                else { alert('Hata: ' + (data.error || 'Bilinmeyen hata')); btn.disabled = false; }
            })
            .catch(function() { alert('Bağlantı hatası.'); btn.disabled = false; });
        });
    });

    /* ── Eklenenleri Sil — accordion tabanlı ── */
    var rmStatus = document.getElementById('bmRmStatus');

    function bmRemove(payload, btn, confirmMsg) {
        if (confirmMsg && !confirm(confirmMsg)) return;
        if (btn) btn.disabled = true;
        if (rmStatus) { rmStatus.textContent = 'Siliniyor…'; rmStatus.style.color = 'var(--muted)'; }
        fetch('api_bulk_material.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify(Object.assign({csrf: CSRF, record_id: REC_ID}, payload))
        })
        .then(function(r) { return r.json(); })
        .then(function(data) {
            if (btn) btn.disabled = false;
            if (data.ok) {
                bmNeedsReload = true;
                if (rmStatus) { rmStatus.textContent = '✓ ' + data.deleted + ' malzeme silindi.'; rmStatus.style.color = 'var(--success)'; }
                loadExtraMaterials();
            } else {
                if (rmStatus) { rmStatus.textContent = 'Hata: ' + (data.error || 'Bilinmeyen hata'); rmStatus.style.color = 'var(--danger)'; }
            }
        })
        .catch(function() {
            if (btn) btn.disabled = false;
            if (rmStatus) { rmStatus.textContent = 'Bağlantı hatası.'; rmStatus.style.color = 'var(--danger)'; }
        });
    }

    function updateRemoveTabCount(total) {
        var el = document.getElementById('bmRmCount');
        if (el) el.textContent = total > 0 ? ' (' + total + ')' : '';
    }

    function renderAccordion(groups) {
        var accordion = document.getElementById('bmRmAccordion');
        if (!accordion) return;
        accordion.innerHTML = '';

        var allWrap = document.createElement('div');
        allWrap.className = 'bm-rm-all-wrap';
        var allBtn = document.createElement('button');
        allBtn.type = 'button'; allBtn.className = 'btn btn-sm btn-ghost';
        allBtn.textContent = 'Tüm Giydirme Malzemelerini Kaldır';
        allBtn.addEventListener('click', function() {
            bmRemove({action: 'delete_all_extra_materials'}, allBtn,
                'Bu kayda eklenmiş TÜM giydirme/sarf malzemeleri kaldırılsın mı? (Kasa/palet bilgileri korunur.)');
        });
        allWrap.appendChild(allBtn);
        accordion.appendChild(allWrap);

        groups.forEach(function(group) {
            var item = document.createElement('div');
            item.className = 'bm-acc-item';

            var header = document.createElement('div');
            header.className = 'bm-acc-header';
            var arrow = document.createElement('span');
            arrow.className = 'bm-acc-arrow'; arrow.textContent = '▸';
            var nameEl = document.createElement('span');
            nameEl.className = 'bm-acc-name'; nameEl.textContent = group.material_name;
            var metaEl = document.createElement('span');
            metaEl.className = 'bm-acc-meta muted';
            metaEl.textContent = group.pallet_count + ' palete · toplam ' + fmtN(group.total_quantity) + ' adet';
            header.appendChild(arrow); header.appendChild(nameEl); header.appendChild(metaEl);

            var body = document.createElement('div');
            body.className = 'bm-acc-body'; body.hidden = true;

            var palletList = document.createElement('div');
            palletList.className = 'bm-acc-pallets';
            group.pallets.forEach(function(pallet) {
                var lbl = document.createElement('label');
                lbl.className = 'bm-check-label';
                var cb = document.createElement('input');
                cb.type = 'checkbox'; cb.className = 'bm-acc-pallet-cb'; cb.value = pallet.pm_id;
                var sp1 = document.createElement('span');
                sp1.textContent = 'Palet ' + pallet.pallet_no;
                var sp2 = document.createElement('span');
                sp2.className = 'muted';
                var infoBits = [];
                if (pallet.kasa_cinsi_adi) infoBits.push(pallet.kasa_cinsi_adi + (pallet.size ? ' (' + pallet.size + ')' : ''));
                infoBits.push(fmtN(pallet.kasa_adeti) + ' kasa');
                infoBits.push(fmtN(pallet.brut_kg) + ' kg');
                infoBits.push(fmtN(pallet.quantity) + ' adet');
                sp2.textContent = infoBits.join(' · ');
                lbl.appendChild(cb); lbl.appendChild(sp1); lbl.appendChild(sp2);
                palletList.appendChild(lbl);
            });

            var selAllWrap = document.createElement('div');
            selAllWrap.className = 'bm-acc-selall';
            var selAllBtn = document.createElement('button');
            selAllBtn.type = 'button'; selAllBtn.className = 'btn btn-sm btn-ghost';
            selAllBtn.textContent = 'Tümünü Seç';
            selAllBtn.addEventListener('click', function() {
                var boxes = palletList.querySelectorAll('.bm-acc-pallet-cb');
                var allChecked = Array.from(boxes).every(function(b) { return b.checked; });
                boxes.forEach(function(b) { b.checked = !allChecked; });
                selAllBtn.textContent = allChecked ? 'Tümünü Seç' : 'Seçimi Kaldır';
            });
            selAllWrap.appendChild(selAllBtn);

            var actions = document.createElement('div');
            actions.className = 'bm-acc-actions';

            var selBtn = document.createElement('button');
            selBtn.type = 'button'; selBtn.className = 'btn btn-sm btn-danger';
            selBtn.textContent = 'Seçilenleri Sil';
            (function(g, b, bl) {
                b.addEventListener('click', function() {
                    var ids = [];
                    bl.querySelectorAll('.bm-acc-pallet-cb:checked').forEach(function(cb) { ids.push(parseInt(cb.value)); });
                    if (!ids.length) { alert('Silinecek palet seçiniz.'); return; }
                    bmRemove({action: 'delete_selected_materials', pm_ids: ids}, b, ids.length + ' malzeme kaydı silinsin mi?');
                });
            })(group, selBtn, body);

            var allMatBtn = document.createElement('button');
            allMatBtn.type = 'button'; allMatBtn.className = 'btn btn-sm btn-ghost';
            allMatBtn.textContent = 'Bu Malzemeyi Tüm Paletlerden Sil';
            (function(g, b) {
                b.addEventListener('click', function() {
                    bmRemove({action: 'delete_material_all_pallets', material_id: g.material_id}, b,
                        '"' + g.material_name + '" tüm paletlerden silinsin mi?');
                });
            })(group, allMatBtn);

            actions.appendChild(selBtn); actions.appendChild(allMatBtn);
            body.appendChild(selAllWrap); body.appendChild(palletList); body.appendChild(actions);

            header.addEventListener('click', function() {
                var open = !body.hidden;
                body.hidden = open;
                arrow.textContent = open ? '▸' : '▾';
            });

            item.appendChild(header); item.appendChild(body);
            accordion.appendChild(item);
        });
    }

    function loadExtraMaterials() {
        var accordion = document.getElementById('bmRmAccordion');
        if (!accordion) return;
        accordion.innerHTML = '<div class="bm-tpl-empty">Yükleniyor…</div>';
        fetch('api_bulk_material.php?record_id=' + REC_ID)
        .then(function(r) { return r.json(); })
        .then(function(data) {
            if (!data.ok) { accordion.innerHTML = '<div class="bm-tpl-empty">Yüklenemedi.</div>'; return; }
            if (!data.groups || !data.groups.length) {
                accordion.innerHTML = '<div class="bm-tpl-empty">Bu kayda eklenmiş giydirme/sarf malzeme yok.</div>';
                updateRemoveTabCount(0);
                return;
            }
            renderAccordion(data.groups);
            var total = data.groups.reduce(function(s, g) { return s + g.pallet_count; }, 0);
            updateRemoveTabCount(total);
        })
        .catch(function() {
            accordion.innerHTML = '<div class="bm-tpl-empty">Yüklenemedi.</div>';
        });
    }
})();
</script>
<?php endif; ?>

<!-- ETİKET CROP OVERLAY — her iki modda da DOM'da olmalı (JS erişimi için) -->
<div id="etiketCropOverlay" style="display:none">
  <div class="crop-img-area">
    <div class="crop-img-wrap" id="cropWrap">
      <img id="cropSrc" class="crop-src-img" alt="">
      <div id="cropBox" class="crop-box">
        <div class="crop-handle" data-c="tl"></div>
        <div class="crop-handle" data-c="tr"></div>
        <div class="crop-handle" data-c="bl"></div>
        <div class="crop-handle" data-c="br"></div>
      </div>
    </div>
  </div>
  <div class="crop-footer">
    <button id="cropConfirm" class="crop-btn crop-btn-ok">✓ Onayla</button>
    <button id="cropCancel"  class="crop-btn crop-btn-no">İptal</button>
  </div>
</div>

<script>
(function () {
    /* ─── Etiket alanı ─── */
    var KEY    = 'etiket_<?= (int)$id ?>';
    var imgEl  = document.getElementById('etiketImg');
    var ph     = document.getElementById('etiketPlaceholder');
    var inp    = document.getElementById('etiketInput');
    var clrBtn = document.getElementById('etiketClear');

    var REC_ID = <?= (int)$id ?>;
    var CSRF   = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';

    function saveToServer(payload) {
        return fetch('api_etiket_foto.php', {
            method: 'POST', headers: {'Content-Type': 'application/json'},
            body: JSON.stringify(Object.assign({csrf: CSRF, id: REC_ID}, payload))
        }).then(function (r) { return r.json(); }).then(function (d) {
            if (!d.ok) alert('Fotoğraf kaydedilemedi: ' + (d.error || 'hata'));
            return !!d.ok;
        }).catch(function () { alert('Bağlantı hatası.'); return false; });
    }

    function showPhoto(src) {
        if (!imgEl) return;
        imgEl.src = src; imgEl.style.display = 'block';
        if (ph)     ph.style.display     = 'none';
        if (clrBtn) clrBtn.style.display = 'inline-block';
    }
    function clearPhoto() {
        if (imgEl) { imgEl.removeAttribute('src'); imgEl.style.display = 'none'; }
        if (ph)     ph.style.display     = 'flex';
        if (clrBtn) clrBtn.style.display = 'none';
        saveToServer({clear: 1});                 // SUNUCUDAN da sil
        try { localStorage.removeItem(KEY); } catch(e) {}
    }

    /* Foto SUNUCUDA ise HTML zaten img src'yi bastı (her cihazda görünür).
       Yoksa eski localStorage fotoğrafını TEK SEFER sunucuya taşı. */
    if (imgEl && !imgEl.getAttribute('src')) {
        try {
            var raw = localStorage.getItem(KEY) || localStorage.getItem('etiket_img_<?= (int)$id ?>');
            if (raw) {
                var src = (raw.charAt(0) === '{') ? JSON.parse(raw).src : raw;
                if (src && src.indexOf('data:') === 0) { showPhoto(src); saveToServer({data: src}); }
            }
        } catch(e) {}
    }

    if (clrBtn) clrBtn.addEventListener('click', clearPhoto);

    /* ─── Crop overlay ─── */
    var overlay  = document.getElementById('etiketCropOverlay');
    var cropSrc  = document.getElementById('cropSrc');
    var cropBox  = document.getElementById('cropBox');
    var btnOk    = document.getElementById('cropConfirm');
    var btnNo    = document.getElementById('cropCancel');
    var cs       = { x:0, y:0, w:0, h:0 }; /* px relative to cropSrc */
    var MIN      = 30;

    function renderBox() {
        if (!cropBox) return;
        cropBox.style.left   = cs.x + 'px';
        cropBox.style.top    = cs.y + 'px';
        cropBox.style.width  = cs.w + 'px';
        cropBox.style.height = cs.h + 'px';
    }
    function initBox() {
        var pad = 24;
        var w = cropSrc.offsetWidth, h = cropSrc.offsetHeight;
        cs = { x: pad, y: pad, w: w - pad*2, h: h - pad*2 };
        renderBox();
    }

    function openCrop(dataUrl) {
        if (!overlay) return;
        overlay.style.display = 'flex';
        document.body.style.overflow = 'hidden';
        cropSrc.onload = function () {
            requestAnimationFrame(initBox);
        };
        cropSrc.src = dataUrl;
    }
    function closeCrop() {
        if (!overlay) return;
        overlay.style.display = 'none';
        document.body.style.overflow = '';
    }

    /* Sürükleme */
    var active = null, sx, sy, sc;
    function xy(e) {
        var t = e.touches ? e.touches[0] : e;
        return { x: t.clientX, y: t.clientY };
    }
    function imgRect() { return cropSrc.getBoundingClientRect(); }

    function pointerDown(e) {
        var c = (e.target.dataset || {}).c;
        active = c || null;
        var p = xy(e);
        sx = p.x; sy = p.y;
        sc = { x: cs.x, y: cs.y, w: cs.w, h: cs.h };
        e.preventDefault();
    }
    function pointerMove(e) {
        if (!active && active !== '') return;
        var p = xy(e), r = imgRect();
        var dx = p.x - sx, dy = p.y - sy;
        var c = Object.assign({}, sc);
        var iw = cropSrc.offsetWidth, ih = cropSrc.offsetHeight;

        if (!active) { /* no handle – shouldn't happen but guard */ return; }

        if (active.indexOf('l') >= 0) {
            var nx = Math.max(0, Math.min(c.x + c.w - MIN, c.x + dx));
            c.w = c.x + c.w - nx; c.x = nx;
        }
        if (active.indexOf('r') >= 0) {
            c.w = Math.max(MIN, Math.min(iw - c.x, c.w + dx));
        }
        if (active.indexOf('t') >= 0) {
            var ny = Math.max(0, Math.min(c.y + c.h - MIN, c.y + dy));
            c.h = c.y + c.h - ny; c.y = ny;
        }
        if (active.indexOf('b') >= 0) {
            c.h = Math.max(MIN, Math.min(ih - c.y, c.h + dy));
        }
        cs = c; renderBox();
        e.preventDefault();
    }
    function pointerUp() { active = null; }

    if (cropBox) {
        cropBox.addEventListener('mousedown',  pointerDown);
        cropBox.addEventListener('touchstart', pointerDown, { passive: false });
    }
    document.addEventListener('mousemove',  pointerMove);
    document.addEventListener('mouseup',    pointerUp);
    document.addEventListener('touchmove',  pointerMove, { passive: false });
    document.addEventListener('touchend',   pointerUp);

    /* Onayla → canvas crop */
    if (btnOk) btnOk.addEventListener('click', function () {
        var iw = cropSrc.offsetWidth,  ih = cropSrc.offsetHeight;
        var nw = cropSrc.naturalWidth, nh = cropSrc.naturalHeight;
        var sx = cs.x / iw * nw, sy = cs.y / ih * nh;
        var sw = cs.w / iw * nw, sh = cs.h / ih * nh;
        /* Sunucu POST limiti aşılmasın: max 1400 px uzun kenar */
        var MAX_PX = 1400;
        var outW = Math.round(sw), outH = Math.round(sh);
        if (outW > MAX_PX || outH > MAX_PX) {
            var ratio = Math.min(MAX_PX / outW, MAX_PX / outH);
            outW = Math.round(outW * ratio);
            outH = Math.round(outH * ratio);
        }
        var cv = document.createElement('canvas');
        cv.width = outW; cv.height = outH;
        cv.getContext('2d').drawImage(cropSrc, sx, sy, sw, sh, 0, 0, cv.width, cv.height);
        var out = cv.toDataURL('image/jpeg', 0.82);
        showPhoto(out);
        saveToServer({data: out});               // SUNUCUYA kaydet → masaüstü/print görür
        try { localStorage.setItem(KEY, out); } catch(e) {}
        closeCrop();
    });
    if (btnNo) btnNo.addEventListener('click', closeCrop);

    /* Dosya seçilince crop aç (kamera veya galeri) */
    function onFileChange() {
        var file = this.files[0];
        if (!file) return;
        var rd = new FileReader();
        rd.onload = function (ev) { openCrop(ev.target.result); };
        rd.readAsDataURL(file);
        this.value = ''; /* tekrar aynı dosya seçilebilsin */
    }
    if (inp) inp.addEventListener('change', onFileChange);
    var galeri = document.getElementById('etiketGaleri');
    if (galeri) galeri.addEventListener('change', onFileChange);
})();
</script>

<?php if (!$print && $_can_unlock && $_is_locked): ?>
<script>
(function () {
    var btn = document.getElementById('rvUnlockBtn');
    if (!btn) return;
    var csrf = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
    btn.addEventListener('click', function () {
        var reason = prompt('Revizyon nedeni (zorunlu):');
        if (reason === null) return;
        reason = reason.trim();
        if (!reason) { alert('Revizyon nedeni boş bırakılamaz.'); return; }
        btn.disabled = true;
        fetch('record_durum.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: 'id=<?= (int)$id ?>&durum=islendi&revision_reason=' + encodeURIComponent(reason) + '&csrf=' + encodeURIComponent(csrf)
        })
        .then(function (r) { return r.json(); })
        .then(function (d) {
            if (!d.ok) { btn.disabled = false; alert(d.msg || 'Hata'); return; }
            location.reload();
        })
        .catch(function () { btn.disabled = false; alert('Bağlantı hatası.'); });
    });
})();
</script>
<?php endif; ?>

<?php render_footer($print); ?>
