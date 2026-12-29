<?php
// =========================================================
// yukleme_palet_pencere.php — v767: Yükleme Planları ▸ alt palet listesinde satıra tıklayınca açılan palet düzenleme penceresi.
//   ?sebo=REF&satir=SATIR     SEBO araç yüklemesinin satırı (record_view.php?sebo=REF ile aynı kapılar)
//   ?yukleme=KAYIT&palet=ID   bizde açılan araç yüklemesinin paleti
// Sayfa, records.php'nin üstünde saydam çerçevede (assets/records-liste.js) yalnız pencereyi çizer: _palet_pencere.php + app.js.
// Kaydet → yukleme_palet_kaydet.php. Palet düzenlenemiyorsa aynı pencerede nedeni yazar (sessiz kalmaz).
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
$auth_user = require_login();
if (!function_exists('muhasebe_sayfa_can') || !muhasebe_sayfa_can('arac_yukleme_fisleri')) { require_perm('records.read'); }
require_perm('records.edit');
require_perm('records.loading.edit');
require_once __DIR__ . '/config/sebo_yukleme_kayit.php';
require_once __DIR__ . '/config/sebo_yukleme_palet.php';
require_once __DIR__ . '/config/yukleme_sebo_gorunum.php';
require_once __DIR__ . '/config/yp_sebo_form.php';
require_once __DIR__ . '/config/yp_baslik_kart.php';
require_once __DIR__ . '/config/sebo_kopru_core.php';

$ref = (int)($_GET['sebo'] ?? 0);
$id = (int)($_GET['yukleme'] ?? 0);
$palet = 0;
$neden = '';
$baslik = 'Palet';
$git = null;   // [adres, düğme adı] — düzenlemenin yapıldığı başka sayfa varsa
$kilitli = static function (int $rid): bool {
    $st = db()->prepare('SELECT durum, locked_at FROM loading_records WHERE id = ?');
    $st->execute([$rid]);
    $k = $st->fetch() ?: [];
    return (!empty($k['locked_at']) || ($k['durum'] ?? '') === 'yuklendi') && !can('records.unlock');
};
const YPP_KILITLI = 'Bu yükleme kilitli. Düzenlemek için kilit açma yetkisi gerekir.';

if ($ref > 0) {
    if (!syk_kayit_gorebilir(db(), (int)syk_kayit_id(db(), $ref))) forbidden('SEBO araç yüklemelerini görme yetkiniz yok.');
    $satirNo = (int)($_GET['satir'] ?? 0);
    $bul = static function (array $b) use ($satirNo): ?array {
        foreach ($b['satirlar'] as $s) if ($satirNo > 0 && (int)($s['sebo_ref'] ?? 0) === $satirNo) return $s;
        return null;
    };
    $b = ysg_veri(db(), $ref);
    // v759: palet fişi var ama bizde kaydı açılmamışsa hemen eşlenir ki düzenlenebilsin
    if ($b !== null && sebo_pe_yukleme_esle(db(), $ref)) $b = ysg_veri(db(), $ref) ?? $b;
    $s = $b !== null ? $bul($b) : null;
    if ($s === null) {
        $neden = 'Bu palet yüklemede bulunamadı; liste değişmiş olabilir. Pencereyi kapatıp alt listeyi yeniden açın.';
    } else {
        $fis = (int)($s['paletfisi_ref'] ?? 0);
        $baslik = $fis > 0 ? 'Palet Fişi ' . (string)($s['pf_belge_no'] ?? ('ref ' . $fis)) : 'Fişsiz Palet ' . (string)($s['satir_no'] ?? '');
        $id = (int)(syk_kayit_hazirla(db(), $b) ?? 0);
        if ($id > 0) role_require_record_access($id, 'edit');
        if (($kilit = ypsf_fatura_kilidi($b)) !== '') {
            $neden = $kilit;
            require_once __DIR__ . '/config/ihracat_maliyet_core.php';
            if (im_fatura_can()) $git = ['ihracat_maliyet.php?ref=' . (int)$b['ftr_ref'], 'Faturayı aç'];
        } elseif (($kapali = sebo_ypl_kapali($b)) !== '') {
            $neden = $kapali;
        } elseif ($id <= 0) {
            $neden = 'Düzenleme için tablolar henüz kurulmamış. Yönetici "Veritabanı Güncelle" sayfasında SEBO Palet Eşleme kartını çalıştırmalı.';
        } elseif ($kilitli($id)) {
            $neden = YPP_KILITLI;
        } elseif ($fis === 0) {
            $acik = sebo_ypl_can() && sebo_ypl_acik(db());
            $neden = 'Bu satır palet fişinden gelmiyor. ' . ($acik ? 'Paletleri Değiştir sayfasında düzenlenir.' : 'Düzenlemek için "Paletleri Değiştir" yetkisi gerekir.');
            if ($acik) $git = ['sebo_yukleme_palet.php?ref=' . $ref . '&satir=' . $satirNo, 'Paletleri Değiştir'];
        } elseif ((int)($s['palet_id'] ?? 0) > 0) {
            $palet = (int)$s['palet_id'];
        } elseif (in_array((string)($s['pf_bag_durum'] ?? ''), ['iptal', 'silindi'], true)) {
            $neden = 'Bu palet fişi ' . ($s['pf_bag_durum'] === 'iptal' ? 'iptal edilmiş.' : 'silinmiş.');
        } else {   // Kayıt Görünümü'ndeki "Düzenlenemeyen palet fişleri" kutusuyla aynı neden
            $neden = (string)(array_key_first(ysg_tiklanmayanlar(db(), ['satirlar' => [$s]] + $b)) ?? 'Bu palet fişi henüz düzenlemeye hazır değil; biraz sonra yeniden deneyin.');
        }
    }
} elseif ($id > 0 && yy_baslik_mi(db(), $id)) {
    role_require_record_access($id, 'edit');
    $istenen = (int)($_GET['palet'] ?? 0);
    $st = db()->prepare('SELECT loading_record_id, palet_no FROM loading_pallets WHERE id = ?');
    $st->execute([$istenen]);
    $p = $st->fetch();
    if (!$p || !in_array((int)$p['loading_record_id'], [...yy_palet_kayitlari(db(), $id), $id], true)) {
        $neden = 'Bu palet yüklemede bulunamadı; liste değişmiş olabilir. Pencereyi kapatıp alt listeyi yeniden açın.';
    } else {
        $baslik = 'Palet ' . (string)$p['palet_no'];
        if (($engel = sebo_yn_engel(db(), $id)) !== null) $neden = $engel;
        elseif ($kilitli($id)) $neden = YPP_KILITLI;
        elseif (sebo_yn_acik(db()) && (int)$p['loading_record_id'] !== $id) {   // record_edit.php'nin yerel formundaki kural
            $neden = 'Bu paletin değerleri Palet Fişleri\'nden düzeltilir.';
            if (function_exists('muhasebe_sayfa_can') && muhasebe_sayfa_can('palet_fisleri')) $git = ['palet_fisleri.php', 'Palet Fişleri\'ni aç'];
        } else $palet = $istenen;
    }
} else {
    http_response_code(404);
    $neden = 'Araç yüklemesi bulunamadı.';
}

render_header('Palet Düzenle', true);
// Pencere sitenin temasında çizilir (print-mode her temada açık kalır); arka plan saydamdır, altta liste görünür.
echo '<script>document.documentElement.classList.add("rec-cercevede");document.body.className="";</script>';
require __DIR__ . '/config/yukleme_pencere_css.php';
if ($palet > 0) {
    ypsf_pencere_formu(db(), $id, $ref > 0 ? 'baslik' : 'yerel', $palet);
    echo '<script src="' . base_url() . 'assets/app.js?v=' . filemtime(__DIR__ . '/assets/app.js') . '"></script>';
} else { ?>
<div id="pmOverlay" class="pm-overlay" role="dialog" aria-modal="true" aria-labelledby="pmTitle">
  <div class="pm-dialog pm-palet pt" data-palet-neden>
    <div class="pm-header">
      <h2 class="pm-title" id="pmTitle"><?= h($baslik) ?></h2>
      <button type="button" class="pm-close" data-kapat aria-label="Kapat">✕</button>
    </div>
    <div class="pm-body"><p class="rec-pencere-neden"><?= h($neden) ?></p></div>
    <div class="pm-footer">
      <button type="button" class="btn <?= $git === null ? 'btn-primary' : 'btn-ghost' ?>" data-kapat>Kapat</button>
      <?php if ($git !== null): ?><a class="btn btn-primary" href="<?= h($git[0]) ?>" target="_top"><?= h($git[1]) ?></a><?php endif; ?>
    </div>
  </div>
</div>
<script>
(function () {
    const kapat = () => { if (parent !== window) parent.postMessage({ paletPencere: 'kapandi' }, location.origin); else location.href = 'records.php'; };
    document.addEventListener('click', e => { if (e.target.id === 'pmOverlay' || e.target.closest('[data-kapat]')) kapat(); });
    document.addEventListener('keydown', e => { if (e.key === 'Escape') kapat(); });
    document.querySelector('.pm-footer [data-kapat]').focus();
})();
</script>
<?php }
render_footer(true);
