<?php
// =========================================================
// config/operasyon_tanim_ui.php — Operasyon Tanımları ekranı (include-only; yalnız fonksiyon bildirir; sorgu yok, yazma yok)
// Görünüm Stok Tanımları ile AYNI: assets/stok.css (kök `.stok`, `st-*` sınıfları) + assets/stok.js (data-st-ajax, sekme, satır içi düzenleme).
// Yazma düğmeleri işlem başına op_tanim_yaz_can(create|edit|delete) için basılır (v613); yazma ucu operasyon_tanim_kaydet.php.
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

function op_tanim_assets(): void
{
    echo '<link rel="stylesheet" href="assets/stok.css?v=' . (int)@filemtime(dirname(__DIR__) . '/assets/stok.css') . '">' . "\n";
    echo '<link rel="stylesheet" href="assets/operasyon_tanim.css?v=' . (int)@filemtime(dirname(__DIR__) . '/assets/operasyon_tanim.css') . '">' . "\n";
}

function op_tanim_scripts(): void
{
    echo '<script src="assets/stok.js?v=' . (int)@filemtime(dirname(__DIR__) . '/assets/stok.js') . '"></script>' . "\n";
}

/** Tablo kurulu değilken gösterilen not (yönetici migrate bağlantısını görür). */
function op_tanim_sema_uyari(): string
{
    $h = '<div class="stok pt" id="stok"><div class="st-uyari" role="alert"><span class="st-uyari-ikon" aria-hidden="true">&#9888;</span><div>'
        . '<h2>Operasyon Tanımları kurulmadı</h2>'
        . '<p>Bu bölümün veritabanı tablosu bu sunucuda henüz oluşturulmadı.</p>';
    if (function_exists('is_admin') && is_admin()) {
        $h .= '<p>Yönetici: Şema Migrasyon sayfasındaki <b>Operasyon Tanımları</b> kartını çalıştırın.</p>'
            . '<a class="btn btn-primary" href="migrate.php#operasyon-tanim">Şema Migrasyon &rsaquo; Operasyon Tanımları</a>';
    } else {
        $h .= '<p>Lütfen yöneticiye bildirin.</p>';
    }
    return $h . '</div></div></div>';
}

function op_tanim_panel(PDO $pdo, string $tur, string $panelId, string $tabId, bool $gizli, array $yaz): string
{
    // v613: $yaz = ['create'=>bool,'edit'=>bool,'delete'=>bool] (Roller › Operasyon Tanımları)
    $yE = !empty($yaz['create']); $yD = !empty($yaz['edit']); $yS = !empty($yaz['delete']);
    $liste = op_tanim_listesi($pdo, $tur, false);
    $csrf = h(csrf_token());
    $geri = 'ihracat_tanimlari.php?sekme=' . $tur;
    $ad = op_tanim_turleri()[$tur];
    $max = 0; foreach ($liste as $t) $max = max($max, (int)$t['sira']);
    $oneri = $max + 10;
    $h = '<section class="st-tanim-govde" id="' . $panelId . '" role="tabpanel" aria-labelledby="' . $tabId . '"' . ($gizli ? ' hidden' : '') . '><h2>' . h($ad) . '</h2>'
        . '<p>Operasyon formlarında öneri listesi olarak kullanılır; seçilen ad kayda metin olarak kopyalanır. Pasif tanım listede görünmez, silmek kayıtları etkilemez.</p>';
    if ($yE) {
        $h .= '<form class="st-tanim-ekle" method="post" action="operasyon_tanim_kaydet.php" data-st-ajax data-ok="Tanım eklendi" novalidate><input type="hidden" name="csrf" value="' . $csrf . '">'
            . '<input type="hidden" name="islem" value="tanim_kaydet"><input type="hidden" name="tur" value="' . h($tur) . '"><input type="hidden" name="geri" value="' . h($geri) . '">'
            . '<label class="pm-label"><span>Yeni ' . h(mb_strtolower($ad)) . '</span><input type="text" name="ad" maxlength="150" autocomplete="off" required></label>'
            . '<label class="pm-label st-tanim-sira"><span>Sıra</span><input type="number" name="sira" value="' . $oneri . '" min="0" max="99999" inputmode="numeric"></label>'
            . '<button type="submit" class="btn btn-primary">+ Ekle</button></form>';
    }
    if (!$liste) return $h . '<div class="st-bos"><h3>Henüz tanım yok</h3><p>' . ($yE ? 'Yukarıdan ilk kaydı ekleyin.' : 'Yetkili kullanıcı ilk kaydı ekleyebilir.') . '</p></div></section>';
    $h .= '<ul class="st-tanim-liste">';
    foreach ($liste as $t) {
        $id = (int)$t['id']; $aktif = (int)$t['aktif'] === 1;
        $h .= '<li class="st-tanim-satir' . ($aktif ? '' : ' st-tanim-satir--pasif') . '" data-id="' . $id . '"><div class="st-tanim-isim">' . h($t['ad']) . '<small>Sıra ' . (int)$t['sira'] . '</small></div><div class="st-tanim-eylem">';
        if ($yD || $yS) {
            if ($yD) {
                $h .= '<form method="post" action="operasyon_tanim_kaydet.php" data-st-ajax data-ok="Tanım güncellendi" class="st-icerik"><input type="hidden" name="csrf" value="' . $csrf . '"><input type="hidden" name="islem" value="tanim_durum">'
                    . '<input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="geri" value="' . h($geri) . '">'
                    . '<label class="st-aktif"><input type="checkbox" role="switch" data-id="' . $id . '" name="aktif" value="1"' . ($aktif ? ' checked' : '') . ' aria-label="' . h($t['ad']) . ' aktif"><span>Aktif</span></label>'
                    . '<noscript><button type="submit" class="btn btn-sm">Uygula</button></noscript></form>'
                    . '<button type="button" class="btn btn-sm" data-tanim-duzen aria-label="' . h($t['ad']) . ' düzenle">Düzenle</button>';
            } else {
                $h .= '<span class="st-rozet ' . ($aktif ? 'st-rozet--aktif' : 'st-rozet--pasif') . '">' . ($aktif ? 'Aktif' : 'Pasif') . '</span>';
            }
            if ($yS) {
                $h .= '<form method="post" action="operasyon_tanim_kaydet.php" data-st-ajax data-ok="Tanım silindi" data-onay="Bu tanım silinecek. Emin misiniz?" class="st-icerik"><input type="hidden" name="csrf" value="' . $csrf . '"><input type="hidden" name="islem" value="tanim_sil">'
                    . '<input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="geri" value="' . h($geri) . '">'
                    . '<button type="submit" class="btn btn-sm st-tehlike" aria-label="' . h($t['ad']) . ' sil">Sil</button></form>';
            }
        } else {
            $h .= '<span class="st-rozet ' . ($aktif ? 'st-rozet--aktif' : 'st-rozet--pasif') . '">' . ($aktif ? 'Aktif' : 'Pasif') . '</span>';
        }
        $h .= '</div></li>';
        if ($yD) {
            $h .= '<li class="st-tanim-satir st-tanim-satir--duzen" hidden><form method="post" action="operasyon_tanim_kaydet.php" data-st-ajax data-ok="Tanım güncellendi" class="st-tanim-duzen-form" novalidate>'
                . '<input type="hidden" name="csrf" value="' . $csrf . '"><input type="hidden" name="islem" value="tanim_kaydet"><input type="hidden" name="tur" value="' . h($tur) . '"><input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="geri" value="' . h($geri) . '">'
                . '<label class="pm-label"><span>Ad</span><input type="text" name="ad" value="' . h($t['ad']) . '" maxlength="150" required></label>'
                . '<label class="pm-label st-tanim-sira"><span>Sıra</span><input type="number" name="sira" value="' . (int)$t['sira'] . '" min="0" max="99999" inputmode="numeric"></label>'
                . '<div class="st-tanim-eylem"><button type="button" class="btn" data-tanim-vazgec>Vazgeç</button><button type="submit" class="btn btn-primary">Kaydet</button></div></form></li>';
        }
    }
    return $h . '</ul></section>';
}

/** Sayfa gövdesi. ?sekme=<tur>. Tablo yoksa kurulum notu. */
function op_tanim_govde(PDO $pdo): string
{
    if (!op_tanim_hazir($pdo)) return op_tanim_sema_uyari();
    $yaz = ['create' => op_tanim_yaz_can('create'), 'edit' => op_tanim_yaz_can('edit'), 'delete' => op_tanim_yaz_can('delete')];
    $sekme = (string)($_GET['sekme'] ?? 'bolge');
    if (!isset(op_tanim_turleri()[$sekme])) $sekme = 'bolge';
    $nav = ''; $paneller = '';
    foreach (op_tanim_turleri() as $k => $ad) {
        $tab = 'opTab' . $k; $panel = 'opPanel' . $k;
        $say = count(op_tanim_listesi($pdo, $k, false));
        $nav .= '<a class="st-tanim-nav-oge" role="tab" id="' . $tab . '" href="ihracat_tanimlari.php?sekme=' . $k . '" data-sekme="' . $k . '" aria-selected="' . ($sekme === $k ? 'true' : 'false') . '" aria-controls="' . $panel . '">' . h($ad) . ' <small>' . $say . '</small></a>';
        $paneller .= op_tanim_panel($pdo, $k, $panel, $tab, $sekme !== $k, $yaz);
    }
    return '<div class="stok pt" id="stok"><div class="st-ustsatir"><h1>Operasyon Tanımları</h1></div><div class="st-tanim">'
        . '<div class="st-tanim-nav" role="tablist" aria-label="Tanım türleri">' . $nav . '</div><div class="st-tanim-icerik">' . $paneller . '</div></div></div>';
}
