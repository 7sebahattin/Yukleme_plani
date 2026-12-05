<?php
// =========================================================
// config/logo_aktarim_ui.php — Logo Aktarım ekranının işaretlemesi (include-only; SQL YAZMAZ, yalnız çekirdek okuyucularını çağırır)
// Sekmeler: yukle (dosya yükleme + hazırlık alanı + aktarım günlüğü) · cari (2. aşama: önizleme + aktar) · kontrol (kontrol listesi).
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

function logo_ui_url(array $q): string
{
    $q = array_filter($q, static fn($v) => $v !== null && $v !== '');
    return 'cari_logo_aktarim.php' . ($q ? '?' . http_build_query($q) : '');
}

function logo_ui_sayi(int $n): string { return number_format($n, 0, ',', '.'); }

function logo_ui_sekmeler(string $aktif, int $firma, int $donem): string
{
    $s = ['yukle' => 'Dosya yükleme', 'cari' => 'Cari kartlar', 'kontrol' => 'Kontrol listesi'];
    $o = '<nav class="cari-sekmeler" aria-label="Logo Aktarım">';
    foreach ($s as $k => $ad) {
        $o .= '<a class="cari-sekme" href="' . h(logo_ui_url(['sekme' => $k, 'firma' => $firma, 'donem' => $donem])) . '"' . ($k === $aktif ? ' aria-current="page"' : '') . '>' . h($ad) . '</a>';
    }
    return $o . '</nav>';
}

/** Firma / dönem bilgisi (şimdilik yalnız gösterim; firma seçimi ileride). */
function logo_ui_baslik(int $firma, int $donem): string
{
    return '<div class="logo-baslik"><h1>Logo Aktarım</h1><p class="logo-ipucu">Logo firma <b>' . (int)$firma . '</b> · dönem <b>' . (int)$donem
        . '</b>. Her kayıt Logo firma no ve dönemiyle saklanır. Aktarım önce test sitesinde yapılır.</p></div>';
}

function logo_ui_gizli(int $firma, int $donem, string $islem): string
{
    return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="islem" value="' . h($islem) . '">'
        . '<input type="hidden" name="firma" value="' . (int)$firma . '"><input type="hidden" name="donem" value="' . (int)$donem . '">';
}

/** Son yüklemenin dosya dosya sonucu (oturumdan bir kez). */
function logo_ui_sonuc_tablosu(array $sonuclar): string
{
    if (!$sonuclar) return '';
    $o = '<div class="card logo-kart"><h2>Son yükleme</h2><div class="table-wrap"><table class="logo-tablo"><thead><tr><th>Dosya</th><th>Tür</th><th>Kodlama</th><th class="sag">Kayıt</th><th class="sag">Yeni</th><th class="sag">Değişen</th><th class="sag">Aynı</th><th>Sonuç</th></tr></thead><tbody>';
    foreach ($sonuclar as $r) {
        $o .= '<tr class="' . (!empty($r['ok']) ? '' : 'logo-satir-hata') . '"><td>' . h((string)$r['dosya']) . '</td><td>' . h((string)($r['tur_ad'] ?: '—')) . '</td><td>' . h((string)($r['kodlama'] ?? ''))
            . '</td><td class="sag">' . logo_ui_sayi((int)$r['kayit']) . '</td><td class="sag">' . logo_ui_sayi((int)$r['yeni']) . '</td><td class="sag">' . logo_ui_sayi((int)$r['degisen'])
            . '</td><td class="sag">' . logo_ui_sayi((int)$r['ayni']) . '</td><td>' . h((string)$r['mesaj']) . '</td></tr>';
    }
    return $o . '</tbody></table></div></div>';
}

function logo_ui_yukle_govde(PDO $pdo, int $firma, int $donem, bool $yukleyebilir, array $sonuclar): string
{
    $o = logo_ui_sonuc_tablosu($sonuclar);
    if ($yukleyebilir) {
        $o .= '<div class="card logo-kart"><h2>Dosya yükle</h2>'
            . '<p class="logo-ipucu">Logo\'dan dışa aktarılan <b>.xml</b> dosyalarını ya da hepsini içeren tek bir <b>.zip</b> dosyasını seçin. Dosya türü içeriğinden tanınır. '
            . 'Türkçe karakterler otomatik çevrilir; bozuk harf bulunursa dosya yazılmaz. Aynı dosyayı yeniden yüklemek kayıt çoğaltmaz.</p>'
            . '<form method="post" action="cari_logo_kaydet.php" enctype="multipart/form-data" class="logo-form">' . logo_ui_gizli($firma, $donem, 'yukle')
            . '<label class="pm-label"><span>Dosyalar (.xml / .zip)</span><input type="file" name="dosya[]" accept=".xml,.XML,.zip,.ZIP" multiple required></label>'
            . '<button type="submit" class="btn btn-primary">Yükle ve hazırlık alanına al</button></form>'
            . '<p class="logo-ipucu">Sunucu sınırı: dosya başına ' . h((string)ini_get('upload_max_filesize')) . ', toplam ' . h((string)ini_get('post_max_size'))
            . '. Büyük muhasebe fişi dosyası için zip kullanın.</p></div>';
    }
    $oz = logo_ham_ozet($pdo, $firma, $donem);
    $o .= '<div class="card logo-kart"><h2>Hazırlık alanı</h2>';
    if (!$oz) $o .= '<p class="logo-ipucu">Henüz dosya yüklenmedi.</p>';
    else {
        $o .= '<div class="table-wrap"><table class="logo-tablo"><thead><tr><th>Tür</th><th class="sag">Kayıt</th><th>Son yükleme</th></tr></thead><tbody>';
        foreach ($oz as $r) $o .= '<tr><td>' . h($r['tur_ad']) . '</td><td class="sag">' . logo_ui_sayi((int)$r['kayit']) . '</td><td>' . h($r['son'] !== null ? date('d.m.Y H:i', strtotime($r['son'])) : '—') . '</td></tr>';
        $o .= '</tbody></table></div>';
    }
    $o .= '</div>';
    $parti = logo_partiler_liste($pdo, $firma, $donem);
    $o .= '<div class="card logo-kart"><h2>Aktarım günlüğü</h2>';
    if (!$parti) $o .= '<p class="logo-ipucu">Kayıt yok.</p>';
    else {
        $durumAd = ['tamam' => 'Tamam', 'bos' => 'Boş dosya', 'hata' => 'Hata', 'isleniyor' => 'Yarım kaldı'];
        $o .= '<div class="table-wrap"><table class="logo-tablo"><thead><tr><th>#</th><th>Zaman</th><th>Dosya</th><th>Tür</th><th class="sag">Kayıt</th><th class="sag">Yeni</th><th class="sag">Değişen</th><th>Durum</th><th>Kullanıcı</th></tr></thead><tbody>';
        foreach ($parti as $p) {
            $oz2 = json_decode((string)($p['ozet'] ?? ''), true) ?: [];
            $d = (string)$p['durum'];
            $o .= '<tr class="' . ($d === 'hata' ? 'logo-satir-hata' : '') . '"><td>' . (int)$p['id'] . '</td><td>' . h(date('d.m.Y H:i', strtotime((string)$p['created_at']))) . '</td><td>' . h((string)$p['dosya_adi'])
                . '</td><td>' . h(logo_tur_adi((string)$p['tur'])) . '</td><td class="sag">' . logo_ui_sayi((int)$p['kayit_say']) . '</td><td class="sag">' . logo_ui_sayi((int)$p['yeni_say'])
                . '</td><td class="sag">' . logo_ui_sayi((int)$p['degisen_say']) . '</td><td>' . h($durumAd[$d] ?? $d) . (!empty($oz2['mesaj']) ? '<br><small>' . h((string)$oz2['mesaj']) . '</small>' : '')
                . '</td><td>' . h((string)($p['kullanici'] ?? '')) . '</td></tr>';
        }
        $o .= '</tbody></table></div>';
    }
    return $o . '</div>';
}

/** 2. aşama ön koşulları: eksik olanların listesi. */
function logo_ui_on_kosul(PDO $pdo): array
{
    $e = [];
    if (!cari_ek_hazir($pdo)) $e[] = 'Şema Migrasyon › "Cari — Tipler · TCKN/Doğum tarihi · Hızlı ekleme" kartı çalıştırılmalı.';
    return $e;
}

function logo_ui_cari_govde(PDO $pdo, int $firma, int $donem, bool $onizle, bool $aktarabilir): string
{
    $notAd = logo_cari_not_adlari();
    $o = '';
    $eksik = logo_ui_on_kosul($pdo);
    if ($eksik) {
        $o .= '<div class="flash flash-error">' . implode('<br>', array_map('h', $eksik)) . '</div>';
    }
    $d = logo_cari_defter_ozet($pdo, $firma);
    $o .= '<div class="card logo-kart"><h2>Eşleme defteri</h2><p class="logo-ipucu">Aktarılan cari: <b>' . logo_ui_sayi($d['_cari'] ?? 0) . '</b> · yeni açılan Logo kartı: '
        . logo_ui_sayi($d['aktarildi'] ?? 0) . ' · bizdeki karta bağlanan: ' . logo_ui_sayi($d['baglandi'] ?? 0) . ' · birleşen kopya: ' . logo_ui_sayi($d['birlesti'] ?? 0)
        . ' · pasif (atlandı): ' . logo_ui_sayi($d['atlandi'] ?? 0) . (!empty($d['hata']) ? ' · <b class="logo-kirmizi">hata: ' . logo_ui_sayi($d['hata']) . '</b>' : '') . '</p>'
        . '<ul class="logo-kurallar"><li>Yalnız <b>aktif</b> Logo kartları aktarılır.</li>'
        . '<li>Aynı vergi no / T.C. kimlik no taşıyan Logo kartları (konkordato kopyaları, aynı kişinin müşteri ve tedarikçi hesabı) <b>tek cari kart</b> olur; bütün Logo kodları o carinin altında görünür.</li>'
        . '<li>Kart bilgisi, kopyalardan <b>son işlem</b> yapılan karttan alınır (fatura, banka, çek, cari fişi; açılış ve konkordato aktarım fişleri sayılmaz). Hareket yoksa KONK\'lu kart, o da yoksa en son değiştirilen kart.</li>'
        . '<li>Bizde aynı kimlikli kart varsa yeni kart açılmaz; ona bağlanır ve yalnız boş alanları doldurulur.</li></ul>'
        . ($onizle ? '' : '<p><a class="btn btn-primary" href="' . h(logo_ui_url(['sekme' => 'cari', 'onizle' => 1, 'firma' => $firma, 'donem' => $donem])) . '">Önizle (hiçbir şey yazılmaz)</a></p>')
        . '</div>';
    if (!$onizle) return $o;

    $plan = logo_cari_plan($pdo, $firma, $donem);
    if (!$plan['kart_var']) return $o . '<div class="card logo-kart"><p>Hazırlık alanında Logo cari kartı yok. Önce <b>Dosya yükleme</b> sekmesinden cari dosyasını yükleyin.</p></div>';
    $z = $plan['ozet'];
    $tipAd = cari_tipler($pdo, true);
    $kuralAd = ['tek' => 'Tek kart', 'son_islem' => 'Son işlem', 'konk' => 'KONK\'lu kart', 'degisiklik' => 'Son değişiklik', 'referans' => 'Son kayıt'];
    $o .= '<div class="card logo-kart"><h2>Önizleme</h2>';
    if (!$plan['son_islem_var']) $o .= '<p class="flash flash-error">Muhasebe fişleri (masraf fişleri) yüklenmemiş: "son işlem" seçimi yapılamaz, kopyalarda yedek kural kullanılır. Önce muhasebe fişleri dosyasını yükleyin.</p>';
    $o .= '<div class="logo-ozet">'
        . '<div><span>Aktif Logo kartı</span><b>' . logo_ui_sayi($z['aktif']) . '</b></div>'
        . '<div><span>Oluşacak cari</span><b>' . logo_ui_sayi($z['kart']) . '</b></div>'
        . '<div><span>Yeni açılacak</span><b>' . logo_ui_sayi($z['yeni']) . '</b></div>'
        . '<div><span>Bizdeki karta bağlanacak</span><b>' . logo_ui_sayi($z['bagla']) . '</b></div>'
        . '<div><span>Daha önce aktarılmış</span><b>' . logo_ui_sayi($z['zaten']) . '</b></div>'
        . '<div><span>Pasif (atlanır)</span><b>' . logo_ui_sayi($z['pasif']) . '</b></div>'
        . '<div><span>Birleşen grup / kart</span><b>' . logo_ui_sayi($z['birlesen_grup']) . ' / ' . logo_ui_sayi($z['birlesen_kart']) . '</b></div>'
        . '</div>';
    $o .= '<div class="logo-iki"><div><h3>Seçim kuralı</h3><ul class="logo-liste">';
    foreach ($z['kural'] as $k => $n) if ($n) $o .= '<li>' . h($kuralAd[$k] ?? $k) . ': <b>' . logo_ui_sayi($n) . '</b></li>';
    $o .= '</ul></div><div><h3>Cari tipi</h3><ul class="logo-liste">';
    foreach ($z['tip'] as $k => $n) $o .= '<li>' . h($tipAd[$k] ?? $k) . ': <b>' . logo_ui_sayi($n) . '</b></li>';
    $o .= '</ul></div><div><h3>Kontrol notları</h3><ul class="logo-liste">';
    ksort($z['not']);
    foreach ($z['not'] as $k => $n) $o .= '<li>' . h($notAd[$k] ?? $k) . ': <b>' . logo_ui_sayi($n) . '</b></li>';
    if (!$z['not']) $o .= '<li>Not yok.</li>';
    $o .= '</ul></div></div>';
    if ($aktarabilir && !$eksik && ($z['bekleyen_grup'] > 0 || $z['bekleyen_pasif'] > 0)) {
        $o .= '<form method="post" action="cari_logo_kaydet.php" class="logo-form" data-logo-aktar>' . logo_ui_gizli($firma, $donem, 'cari_aktar')
            . '<p class="logo-ipucu">Bekleyen grup: <b>' . logo_ui_sayi($z['bekleyen_grup']) . '</b>. Bir basışta en çok ' . LOGO_CARI_PARTI_GRUP . ' grup işlenir; kalan için "Devam et" görünür. Tekrar basmak güvenlidir.</p>'
            . '<button type="submit" class="btn btn-primary">Cari kartlara aktar</button></form>';
    } elseif ($z['bekleyen_grup'] === 0) {
        $o .= '<p class="logo-yesil">Bütün aktif Logo kartları aktarılmış.</p>';
    }
    $o .= '</div>';

    // Dikkat isteyen gruplar: birleşenler (en çok 300)
    $birlesen = array_values(array_filter($plan['gruplar'], static fn(array $g): bool => count($g['uyeler']) > 1));
    if ($birlesen) {
        $o .= '<div class="card logo-kart"><h2>Birleşecek kartlar (' . logo_ui_sayi(count($birlesen)) . ' grup)</h2><p class="logo-ipucu">Kalın yazılan kod, bilgisi alınacak karttır. Seçimi kontrol edin.</p>'
            . '<div class="table-wrap"><table class="logo-tablo"><thead><tr><th>Seçilen (temsilci)</th><th>Diğer Logo kodları</th><th>Kural</th><th>Tip</th><th>Durum</th></tr></thead><tbody>';
        foreach (array_slice($birlesen, 0, 300) as $g) {
            $diger = array_map(static fn(array $u): string => $u['kod'] . ($u['son'] ? ' (' . date('d.m.Y', strtotime($u['son']['tarih'])) . ')' : ''),
                array_values(array_filter($g['uyeler'], static fn(array $u): bool => $u['ref'] !== $g['temsilci']['ref'])));
            $tem = $g['temsilci'];
            $o .= '<tr><td><b>' . h($tem['kod']) . '</b>' . ($tem['son'] ? ' <small>(' . h(date('d.m.Y', strtotime($tem['son']['tarih']))) . ')</small>' : '') . '<br><small>' . h($tem['g']['unvan']) . '</small></td>'
                . '<td>' . h(implode(', ', $diger)) . '</td><td>' . h($kuralAd[$g['kural']] ?? $g['kural']) . '</td><td>' . h($tipAd[$g['tip']] ?? $g['tip'])
                . '</td><td>' . h(['yeni' => 'Yeni', 'bagla' => 'Bizdeki karta', 'zaten' => 'Aktarılmış'][$g['durum']] ?? $g['durum']) . '</td></tr>';
        }
        $o .= '</tbody></table></div>' . (count($birlesen) > 300 ? '<p class="logo-ipucu">İlk 300 grup gösterildi.</p>' : '') . '</div>';
    }
    return $o;
}

function logo_ui_kontrol_govde(PDO $pdo, int $firma, int $donem, string $not, int $sayfa): string
{
    $notAd = logo_cari_not_adlari() + ['hata' => 'Aktarılamadı (hata)'];
    $limit = 200;
    $k = logo_cari_kontrol_listesi($pdo, $firma, $not, $limit, max(0, $sayfa - 1) * $limit);
    $o = '<div class="card logo-kart"><h2>Kontrol listesi</h2><p class="logo-ipucu">Aktarımda düzeltilen ya da boş bırakılan alanlar. Kartı açıp eksik bilgiyi tamamlayabilirsiniz.</p>'
        . '<form method="get" action="cari_logo_aktarim.php" class="logo-form logo-satir"><input type="hidden" name="sekme" value="kontrol"><input type="hidden" name="firma" value="' . (int)$firma . '"><input type="hidden" name="donem" value="' . (int)$donem . '">'
        . '<label class="pm-label"><span>Not</span><select name="not"><option value="">Hepsi</option>';
    foreach ($notAd as $kod => $ad) $o .= '<option value="' . h($kod) . '"' . ($kod === $not ? ' selected' : '') . '>' . h($ad) . '</option>';
    $o .= '</select></label><button type="submit" class="btn">Süz</button></form>';
    $o .= '<p class="logo-ipucu">Toplam: <b>' . logo_ui_sayi($k['toplam']) . '</b></p>';
    if (!$k['satirlar']) return $o . '<p>Kayıt yok.</p></div>';
    $o .= '<div class="table-wrap"><table class="logo-tablo"><thead><tr><th>Logo kodu</th><th>Cari</th><th>Durum</th><th>Notlar</th></tr></thead><tbody>';
    $durumAd = ['aktarildi' => 'Yeni kart', 'baglandi' => 'Bizdeki karta', 'birlesti' => 'Birleşti', 'atlandi' => 'Atlandı', 'hata' => 'Hata'];
    foreach ($k['satirlar'] as $r) {
        $notlar = [];
        foreach ($r['notlar'] as $n) {
            $m = $notAd[$n['kod'] ?? ''] ?? (string)($n['kod'] ?? '');
            if (($n['kod'] ?? '') === 'birlesti' && isset($n['deger'])) $m .= ' (' . (int)$n['deger'] . ' kart)';
            elseif (($n['kod'] ?? '') === 'alan_birakildi') $m .= ': ' . ($n['alan'] ?? '') . (isset($n['deger']) ? ' — ' . $n['deger'] : '');
            elseif (isset($n['deger']) && $n['deger'] !== '') $m .= ' — Logo: ' . $n['deger'];
            $notlar[] = $m;
        }
        if ($r['durum'] === 'hata' && !empty($r['neden'])) $notlar[] = (string)$r['neden'];
        $cari = $r['cari_kod'] !== null
            ? '<a href="cari_kartlari.php?id=' . (int)$r['hedef_id'] . '">' . h(cari_logo_kod_metni((string)$r['cari_kod'], [(string)$r['logo_kod']])) . '</a><br><small>' . h((string)$r['cari_unvan']) . '</small>'
            : '—';
        $o .= '<tr class="' . ($r['durum'] === 'hata' ? 'logo-satir-hata' : '') . '"><td>' . h((string)$r['logo_kod']) . '</td><td>' . $cari . '</td><td>' . h($durumAd[$r['durum']] ?? $r['durum'])
            . '</td><td><ul class="logo-notlar">' . implode('', array_map(static fn(string $x): string => '<li>' . h($x) . '</li>', $notlar)) . '</ul></td></tr>';
    }
    $o .= '</tbody></table></div>';
    $sayfaSay = (int)ceil($k['toplam'] / $limit);
    if ($sayfaSay > 1) {
        $o .= '<nav class="logo-sayfalar" aria-label="Sayfalar">';
        for ($i = 1; $i <= $sayfaSay; $i++) {
            $o .= $i === $sayfa ? '<span aria-current="page">' . $i . '</span>' : '<a href="' . h(logo_ui_url(['sekme' => 'kontrol', 'not' => $not, 'sayfa' => $i, 'firma' => $firma, 'donem' => $donem])) . '">' . $i . '</a>';
        }
        $o .= '</nav>';
    }
    return $o . '</div>';
}
