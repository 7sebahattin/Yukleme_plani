<?php
// =========================================================
// config/logo_aktarim_ui.php — Logo Aktarım ekranının işaretlemesi (include-only; SQL YAZMAZ, yalnız çekirdek okuyucularını çağırır)
// Sekmeler: yukle (dosya yükleme + hazırlık alanı + aktarım günlüğü) · cari (2. aşama: önizleme + aktar) · kasa (3. aşama: banka hesapları + kasalar;
//   config/logo_kasa.php yüklüyken) · stok (4. aşama) · bakiye (5. aşama: cari bakiyeleri + mutabakat; config/logo_cari_bakiye.php yüklüyken)
//   · kontrol (kontrol listesi).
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
    $s = ['yukle' => 'Dosya yükleme', 'cari' => 'Cari kartlar', 'kasa' => 'Kasa / Banka', 'stok' => 'Stok kartları', 'bakiye' => 'Cari bakiye', 'kontrol' => 'Kontrol listesi'];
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

/** Kasa / Banka sekmesi (config/logo_kasa.php yüklü olmalı). Plan küçük (yüzlerce satır): önizleme ayrı adım değil. */
function logo_ui_kasa_govde(PDO $pdo, int $firma, int $donem, bool $aktarabilir): string
{
    if (!kasa_hazir($pdo)) {
        return '<div class="card logo-kart"><h2>Kasa modülü kurulu değil</h2><p>Önce Şema Migrasyon › <b>Kasa</b> kartı çalıştırılmalı.</p>'
            . (is_admin() ? '<p><a class="btn btn-primary" href="migrate.php#kasa">Şema Migrasyon › Kasa</a></p>' : '') . '</div>';
    }
    $plan = logo_kasa_plan($pdo, $firma, $donem);
    $o = '<div class="card logo-kart"><h2>Banka hesapları ve kasalar</h2>'
        . '<ul class="logo-kurallar"><li>Her Logo banka hesabı bir <b>banka</b> kartı, her Logo kasası bir <b>nakit kasa</b> kartı olur (Kasa modülü). Bakiye ve hareket bu adımda <b>gelmez</b>.</li>'
        . '<li>Kasa kodu Logo kodundan alınır; Logo\'da aynı kodlu birden çok hesap varsa sonuna -2, -3 eklenir. Logo kodu açıklamada da yazar.</li>'
        . '<li>Kredi, döviz kredi ve kredi kartı hesapları eksi bakiyeye izinli açılır.</li>'
        . '<li>Para birimi Döviz Tanımları\'nda tanımlı değilse hesap atlanır; tanımı ekleyip yeniden aktarabilirsiniz.</li>'
        . '<li>Bizde aynı IBAN\'lı banka kartı varsa yeni kart açılmaz, ona bağlanır. Tekrar aktarmak güvenlidir.</li></ul></div>';
    if (!$plan['var']) return $o . '<div class="card logo-kart"><p>Hazırlık alanında Logo banka hesabı ya da kasa yok. Önce <b>Dosya yükleme</b> sekmesinden banka hesapları ve kasa dosyalarını yükleyin.</p></div>';
    $z = $plan['ozet'];
    $o .= '<div class="card logo-kart"><h2>Önizleme</h2><div class="logo-ozet">'
        . '<div><span>Logo kaydı</span><b>' . logo_ui_sayi($z['toplam']) . '</b></div>'
        . '<div><span>Aktarılmayı bekleyen</span><b>' . logo_ui_sayi($z['yeni']) . '</b></div>'
        . '<div><span>Daha önce aktarılmış</span><b>' . logo_ui_sayi($z['zaten']) . '</b></div>'
        . '<div><span>Para birimi tanımsız</span><b>' . logo_ui_sayi(array_sum($z['pb_yok'])) . '</b></div></div>';
    if ($z['pb_yok']) {
        $pbMetin = implode(', ', array_map(static fn(string $pb, int $n): string => ltrim($pb, '?') . ' (' . $n . ')', array_keys($z['pb_yok']), $z['pb_yok']));
        $o .= '<p class="flash flash-error">Tanımsız para birimi: ' . h($pbMetin) . '. Bu hesaplar atlanır; Kasa › Döviz Tanımları\'ndan ekleyip yeniden aktarın.</p>';
    }
    $form = $aktarabilir && $z['yeni'] + array_sum($z['pb_yok']) > 0;
    $sec = logo_kasa_varsayilan_gruplar();
    if ($form) $o .= '<form method="post" action="cari_logo_kaydet.php" class="logo-form" data-logo-aktar>' . logo_ui_gizli($firma, $donem, 'kasa_aktar');
    $o .= '<div class="table-wrap"><table class="logo-tablo"><thead><tr>' . ($form ? '<th>Aktar</th>' : '') . '<th>Grup</th><th class="sag">Toplam</th><th class="sag">Aktif</th><th class="sag">Pasif</th>'
        . '<th>Para birimi</th><th class="sag">Bekleyen</th><th class="sag">Aktarılmış</th></tr></thead><tbody>';
    foreach (logo_kasa_gruplari() as $k => $ad) {
        $G = $z['grup'][$k];
        if ($G['toplam'] === 0) continue;
        ksort($G['pb']);
        $pb = implode(', ', array_map(static fn(string $p, int $n): string => ltrim($p, '?') . ' ' . logo_ui_sayi($n), array_keys($G['pb']), $G['pb']));
        $bekleyen = $G['yeni'] + $G['pb_yok'];
        $o .= '<tr>' . ($form ? '<td><input type="checkbox" name="grup[]" value="' . h($k) . '" aria-label="' . h($ad) . ' aktar"' . (in_array($k, $sec, true) && $bekleyen > 0 ? ' checked' : '') . ($bekleyen > 0 ? '' : ' disabled') . '></td>' : '')
            . '<td>' . h($ad) . ($k === 'konk' ? ' <small>(varsayılan seçili değil)</small>' : '') . '</td><td class="sag">' . logo_ui_sayi($G['toplam']) . '</td><td class="sag">' . logo_ui_sayi($G['aktif'])
            . '</td><td class="sag">' . logo_ui_sayi($G['pasif']) . '</td><td>' . h($pb) . '</td><td class="sag">' . logo_ui_sayi($bekleyen) . '</td><td class="sag">' . logo_ui_sayi($G['zaten']) . '</td></tr>';
    }
    $o .= '</tbody></table></div>';
    if ($form) {
        $o .= '<p><label class="logo-onay"><input type="checkbox" name="pasif" value="1" checked> Pasif Logo hesaplarını da aktar (pasif kart olarak)</label></p>'
            . '<button type="submit" class="btn btn-primary">Kasa / banka kartlarına aktar</button></form>';
    } elseif ($z['yeni'] === 0 && !$z['pb_yok']) {
        $o .= '<p class="logo-yesil">Bütün Logo banka hesapları ve kasalar aktarılmış.</p>';
    }
    return $o . '</div>';
}

/** Stok kartları sekmesi (config/logo_stok.php yüklü olmalı). Dönemde kullanılan kartlar (onlarca): önizleme ayrı adım değil. */
function logo_ui_stok_govde(PDO $pdo, int $firma, int $donem, bool $aktarabilir): string
{
    if (!stok_hazir($pdo)) {
        return '<div class="card logo-kart"><h2>Stok modülü kurulu değil</h2><p>Önce Şema Migrasyon › <b>Stok (muhasebe)</b> kartı çalıştırılmalı.</p>'
            . (is_admin() ? '<p><a class="btn btn-primary" href="migrate.php#stok">Şema Migrasyon › Stok</a></p>' : '') . '</div>';
    }
    $plan = logo_stok_plan($pdo, $firma, $donem);
    $o = '<div class="card logo-kart"><h2>Malzeme kartları → Stok kartları</h2>'
        . '<ul class="logo-kurallar"><li>Yalnız bu dönemin <b>faturalarında kullanılan</b> Logo malzeme kartları gelir (satış, satınalma, ihracat kayıtlı ve vade farkı faturaları). Kullanılmayan kartlar ve sabit kıymet kartları gelmez.</li>'
        . '<li>Kart tipi: GTİP\'li ya da 153.01 kodlu = <b>Ürün</b> · 153.02 kodlu = <b>Malzeme</b> · diğerleri = <b>Diğer</b> (gider/yatırım kalemi; varsayılan seçili değil).</li>'
        . '<li>Yalnız kart açılır: miktar, maliyet ve hareket bu adımda <b>gelmez</b>. Stok kodu Logo kodudur (bizde doluysa sonuna -2 eklenir); Logo kodu notlarda da yazar.</li>'
        . '<li>Birim ve KDV Logo\'dan; ürünlerde GTİP ve addaki İngilizce ad da alınır. Ambalaj tipi, birim dara ve HKS ürünü sonra Stok Kartları\'ndan girilir.</li>'
        . '<li>Bizde aynı adlı ve aynı tipte tek kart varsa yeni kart açılmaz, ona bağlanır. Tekrar aktarmak güvenlidir.</li></ul></div>';
    if (!$plan['kart_var'] || !$plan['fatura_var']) {
        return $o . '<div class="card logo-kart"><p>Hazırlık alanında ' . (!$plan['kart_var'] ? 'Logo malzeme kartı' : 'fatura') . ' yok. Önce <b>Dosya yükleme</b> sekmesinden malzeme kartları ve fatura dosyalarını (satış / satınalma) yükleyin.</p></div>';
    }
    $z = $plan['ozet'];
    $birimYok = array_sum($z['birim_yok']);
    $o .= '<div class="card logo-kart"><h2>Önizleme</h2><div class="logo-ozet">'
        . '<div><span>Logo malzeme kartı</span><b>' . logo_ui_sayi($z['logo_kart']) . '</b></div>'
        . '<div><span>Faturalarda kullanılan</span><b>' . logo_ui_sayi($z['toplam']) . '</b></div>'
        . '<div><span>Aktarılmayı bekleyen</span><b>' . logo_ui_sayi($z['yeni']) . '</b></div>'
        . '<div><span>Daha önce aktarılmış</span><b>' . logo_ui_sayi($z['zaten']) . '</b></div>'
        . '<div><span>Kullanılmayan (gelmez)</span><b>' . logo_ui_sayi($z['kullanilmayan']) . '</b></div></div>';
    if ($birimYok) {
        $bm = implode(', ', array_map(static fn(string $b, int $n): string => $b . ' (' . $n . ')', array_keys($z['birim_yok']), $z['birim_yok']));
        $o .= '<p class="flash flash-error">Birimi tanınmayan kart: ' . h($bm) . '. Bu kartlar atlanır.</p>';
    }
    if ($z['kartsiz_kod']) $o .= '<p class="logo-ipucu">Faturada geçip malzeme kartı dosyasında bulunmayan kod: ' . logo_ui_sayi($z['kartsiz_kod']) . '.</p>';
    $form = $aktarabilir && $z['yeni'] > 0;
    $sec = logo_stok_varsayilan_gruplar();
    if ($form) $o .= '<form method="post" action="cari_logo_kaydet.php" class="logo-form" data-logo-aktar>' . logo_ui_gizli($firma, $donem, 'stok_aktar');
    $o .= '<div class="table-wrap"><table class="logo-tablo"><thead><tr>' . ($form ? '<th>Aktar</th>' : '') . '<th>Tip</th><th class="sag">Kart</th><th class="sag">Bekleyen</th>'
        . '<th class="sag">Bağlanacak</th><th class="sag">Aktarılmış</th><th class="sag">Birim yok</th></tr></thead><tbody>';
    foreach (logo_stok_gruplari() as $k => $ad) {
        $G = $z['grup'][$k];
        if ($G['toplam'] === 0) continue;
        $o .= '<tr>' . ($form ? '<td><input type="checkbox" name="grup[]" value="' . h($k) . '" aria-label="' . h($ad) . ' aktar"' . (in_array($k, $sec, true) && $G['yeni'] > 0 ? ' checked' : '') . ($G['yeni'] > 0 ? '' : ' disabled') . '></td>' : '')
            . '<td>' . h($ad) . ($k === 'diger' ? ' <small>(varsayılan seçili değil)</small>' : '') . '</td><td class="sag">' . logo_ui_sayi($G['toplam']) . '</td><td class="sag">' . logo_ui_sayi($G['yeni'])
            . '</td><td class="sag">' . logo_ui_sayi($G['bagla']) . '</td><td class="sag">' . logo_ui_sayi($G['zaten']) . '</td><td class="sag">' . logo_ui_sayi($G['birim_yok']) . '</td></tr>';
    }
    $o .= '</tbody></table></div>';
    if ($form) $o .= '<button type="submit" class="btn btn-primary">Stok kartlarına aktar</button></form>';
    elseif ($z['yeni'] === 0 && !$birimYok) $o .= '<p class="logo-yesil">Faturalarda kullanılan bütün Logo malzeme kartları aktarılmış.</p>';

    $durumAd = ['yeni' => 'Bekliyor', 'zaten' => 'Aktarılmış', 'birim_yok' => 'Birim yok'];
    $tipAd = stok_kart_tipleri();
    $o .= '<details class="logo-detay"><summary>Kart listesi (' . logo_ui_sayi($z['toplam']) . ')</summary><div class="table-wrap"><table class="logo-tablo"><thead><tr>'
        . '<th>Logo kodu</th><th>Ad</th><th>Tip</th><th>Birim</th><th class="sag">KDV</th><th>GTİP</th><th class="sag">Fatura satırı</th><th>Durum</th></tr></thead><tbody>';
    foreach ($plan['satirlar'] as $s) {
        $d = $s['durum'] === 'yeni' && $s['bagla'] !== null ? 'Bağlanacak (#' . $s['bagla'] . ')' : ($durumAd[$s['durum']] ?? $s['durum']);
        $o .= '<tr><td>' . h($s['kod']) . '</td><td>' . h($s['g']['ad']) . '</td><td>' . h($tipAd[$s['grup']] ?? $s['grup']) . '</td><td>' . h($s['g']['ana_birim'] !== '' ? $s['g']['ana_birim'] : $s['birim_ham'])
            . '</td><td class="sag">%' . h($s['g']['kdv_orani']) . '</td><td>' . h((string)($s['g']['gtip'] ?? '')) . '</td><td class="sag">' . logo_ui_sayi($s['kullanim']) . '</td><td>' . h($d) . '</td></tr>';
    }
    return $o . '</tbody></table></div></details></div>';
}

/** 5. aşama: cari bakiyeleri (açılış + kesimden sonraki fiş satırları) ve mutabakat. config/logo_cari_bakiye.php yüklü olmalı. */
function logo_ui_bakiye_govde(PDO $pdo, int $firma, int $donem, bool $aktarabilir, bool $tumu): string
{
    $tl = static fn(int $k): string => h(cari_tutar_bicim($k, 'TRY'));
    $kesimTr = date('d.m.Y', (int)strtotime(LOGO_BAKIYE_KESIM));
    $sonrakiTr = date('d.m.Y', (int)strtotime(LOGO_BAKIYE_KESIM . ' +1 day'));
    $o = '<div class="card logo-kart"><h2>Cari bakiyeleri</h2>'
        . '<ul class="logo-kurallar"><li><b>' . $kesimTr . '</b> tarihindeki bakiye her cariye tek <b>açılış (devir)</b> satırı olarak yazılır.</li>'
        . '<li><b>' . $sonrakiTr . '</b> ve sonrasındaki Logo muhasebe fişi satırları tek tek gelir: faturalar, banka, çek, cari fişleri ve elle mahsup fişleri (konkordato aktarımının cari bacağı dahil). Böylece her carinin bakiyesi Logo\'daki güncel bakiyeyle aynı olur.</li>'
        . '<li>Konkordato borç hesapları (420/421) gelmez. Yalnız TL tutarlar gelir.</li>'
        . '<li>Logo kartı bizde bir cariye bağlı olmalı (önce <b>Cari kartlar</b> sekmesi). Aynı cariye bağlı Logo kartlarının bakiyeleri toplanır.</li>'
        . '<li>Tekrar basmak güvenlidir. Logo\'da fiş değişip dosya yeniden yüklenirse eski satırlar iptal edilir, yenileri yazılır.</li></ul></div>';
    $P = logo_bakiye_plan($pdo, $firma, $donem);
    $z = $P['ozet'];
    if (!$P['tara']['fis_var'] || !$P['tara']['kart_var']) {
        return $o . '<div class="card logo-kart"><p>Hazırlık alanında ' . (!$P['tara']['fis_var'] ? 'muhasebe fişi' : 'Logo cari kartı') . ' yok. Önce <b>Dosya yükleme</b> sekmesinden cari kartları ve muhasebe fişlerini yükleyin.</p></div>';
    }
    $o .= '<div class="card logo-kart"><h2>Önizleme</h2><div class="logo-ozet">'
        . '<div><span>Bakiyeli / hareketli cari</span><b>' . logo_ui_sayi($z['cari']) . '</b></div>'
        . '<div><span>Açılış satırı</span><b>' . logo_ui_sayi($z['acilis']) . '</b></div>'
        . '<div><span>Açılış borç</span><b>' . $tl($z['acilis_borc']) . '</b></div>'
        . '<div><span>Açılış alacak</span><b>' . $tl($z['acilis_alacak']) . '</b></div>'
        . '<div><span>' . $sonrakiTr . ' sonrası fiş / satır</span><b>' . logo_ui_sayi($z['fis']) . ' / ' . logo_ui_sayi($z['satir']) . '</b></div>'
        . '<div><span>Aktarılmayı bekleyen</span><b>' . logo_ui_sayi($z['yeni']) . '</b></div>'
        . '<div><span>Daha önce aktarılmış</span><b>' . logo_ui_sayi($z['zaten']) . '</b></div></div>';
    if ($z['iptal_fis'] || $z['iptal_acilis']) $o .= '<p class="flash flash-error">Logo\'da değişmiş: ' . logo_ui_sayi($z['iptal_fis']) . ' fiş, ' . logo_ui_sayi($z['iptal_acilis']) . ' açılış. Aktar\'a basınca eski satırları iptal edilip yenileri yazılır.</p>';
    if ($z['pasif_satir']) $o .= '<p class="flash flash-error">Pasif cariye ait ' . logo_ui_sayi($z['pasif_satir']) . ' satır yazılamaz (' . logo_ui_sayi($z['pasif_cari']) . ' cari). Cariyi aktifleştirip yeniden aktarın.</p>';
    if ($z['eslesmemis']) $o .= '<p class="flash flash-error">Bizde bir cariye bağlı olmayan ' . logo_ui_sayi($z['eslesmemis']) . ' Logo cari hesabı var (toplam bakiye ' . $tl($z['eslesmemis_bakiye']) . '). Bu hesapların satırları gelmez — liste aşağıda.</p>';
    if ($z['kartsiz']) $o .= '<p class="logo-ipucu">Logo\'da cari kartı olmayan ' . logo_ui_sayi($z['kartsiz']) . ' muhasebe alt hesabı gelmez (cari kartı olan ana hesapların altında; ör. senet, personel, gider hesapları). Ana hesap bazında liste aşağıda.</p>';
    if ($z['cakisan']) $o .= '<p class="flash flash-error">Aynı muhasebe kodu bizde farklı carilere bağlı: ' . logo_ui_sayi($z['cakisan']) . ' hesap. Bu hesapların satırları gelmez.</p>';
    if ($aktarabilir && ($z['yeni'] > 0 || $z['iptal_fis'] || $z['iptal_acilis'])) {
        $o .= '<form method="post" action="cari_logo_kaydet.php" class="logo-form" data-logo-aktar>' . logo_ui_gizli($firma, $donem, 'bakiye_aktar')
            . '<p><label class="logo-onay"><input type="checkbox" name="onay" value="1" required> Açılış ve hareket satırlarının cari hesaplara yazılacağını onaylıyorum</label></p>'
            . '<button type="submit" class="btn btn-primary">Bakiyeleri aktar</button></form>';
    } elseif ($z['yeni'] === 0) {
        $o .= '<p class="logo-yesil">Aktarılacak satır kalmadı.</p>';
    }
    $o .= '</div>';

    $M = logo_bakiye_mutabakat($pdo, $firma, $donem, $P['tara']);
    $m = $M['ozet'];
    $o .= '<div class="card logo-kart"><h2>Mutabakat (Logo ↔ bizde)</h2><div class="logo-ozet">'
        . '<div><span>Cari</span><b>' . logo_ui_sayi($m['cari']) . '</b></div>'
        . '<div><span>Tutan</span><b>' . logo_ui_sayi($m['tutan']) . '</b></div>'
        . '<div><span>Tutmayan</span><b>' . logo_ui_sayi($m['tutmayan']) . '</b></div>'
        . '<div><span>Logo borç / alacak</span><b>' . $tl($m['logo_borc']) . ' / ' . $tl($m['logo_alacak']) . '</b></div>'
        . '<div><span>Bizde borç / alacak</span><b>' . $tl($m['bizde_borc']) . ' / ' . $tl($m['bizde_alacak']) . '</b></div></div>'
        . '<p class="logo-ipucu">Bakiye = Borç − Alacak (+ cari bize borçlu). "Bizde" yalnız Logo\'dan gelen satırlardır; "Genel" carinin bütün TL hareketleridir (elle girilenler dahil).</p>';
    $goster = $tumu ? $M['satirlar'] : array_values(array_filter($M['satirlar'], static fn(array $s): bool => $s['fark'] !== 0));
    $o .= '<p><a href="' . h(logo_ui_url(['sekme' => 'bakiye', 'firma' => $firma, 'donem' => $donem, 'tumu' => $tumu ? null : '1'])) . '">'
        . ($tumu ? 'Yalnız tutmayanları göster' : 'Bütün carileri göster (' . logo_ui_sayi($m['cari']) . ')') . '</a></p>';
    if (!$goster) {
        $o .= $m['tutmayan'] === 0 && $m['cari'] > 0 && $z['yeni'] === 0 ? '<p class="logo-yesil">Bütün carilerin bakiyesi Logo ile aynı.</p>' : '<p class="logo-ipucu">Gösterilecek satır yok.</p>';
    } else {
        $sinir = 1000;
        $o .= '<div class="table-wrap"><table class="logo-tablo"><thead><tr><th>Cari kodu</th><th>Ünvan</th><th class="sag">Logo bakiyesi</th><th class="sag">Bizde (Logo\'dan)</th><th class="sag">Fark</th><th class="sag">Genel bakiye</th></tr></thead><tbody>';
        foreach (array_slice($goster, 0, $sinir) as $s) {
            $o .= '<tr><td><a href="cari_kartlari.php?id=' . (int)$s['cari_id'] . '">' . h($s['kod']) . '</a></td><td>' . h($s['unvan']) . (!$s['aktif'] ? ' <small>(pasif)</small>' : '')
                . '</td><td class="sag">' . $tl($s['logo']) . '</td><td class="sag">' . $tl($s['bizde']) . '</td><td class="sag">' . ($s['fark'] !== 0 ? '<b>' . $tl($s['fark']) . '</b>' : '—')
                . '</td><td class="sag">' . $tl($s['genel']) . '</td></tr>';
        }
        $o .= '</tbody></table></div>';
        if (count($goster) > $sinir) $o .= '<p class="logo-ipucu">İlk ' . logo_ui_sayi($sinir) . ' satır gösteriliyor.</p>';
    }
    if ($P['tara']['kartsiz']) {
        $ana = [];
        foreach ($P['tara']['kartsiz'] as $gl => $x) {
            $k = substr((string)$gl, 0, 3);
            $ana[$k]['n'] = ($ana[$k]['n'] ?? 0) + 1;
            $ana[$k]['acilis'] = ($ana[$k]['acilis'] ?? 0) + ($x['acilis'] ?? 0);
            $ana[$k]['bakiye'] = ($ana[$k]['bakiye'] ?? 0) + $x['bakiye'];
        }
        ksort($ana, SORT_STRING);
        $o .= '<details class="logo-detay"><summary>Cari kartı olmayan alt hesaplar (' . logo_ui_sayi(count($P['tara']['kartsiz'])) . ')</summary><div class="table-wrap"><table class="logo-tablo"><thead><tr>'
            . '<th>Ana hesap</th><th class="sag">Alt hesap</th><th class="sag">' . $kesimTr . ' bakiyesi</th><th class="sag">Bugünkü bakiye</th></tr></thead><tbody>';
        foreach ($ana as $k => $x) $o .= '<tr><td>' . h((string)$k) . '</td><td class="sag">' . logo_ui_sayi($x['n']) . '</td><td class="sag">' . $tl($x['acilis']) . '</td><td class="sag">' . $tl($x['bakiye']) . '</td></tr>';
        $o .= '</tbody></table></div></details>';
    }
    if ($P['tara']['eslesmemis']) {
        $o .= '<details class="logo-detay"><summary>Bize bağlı olmayan Logo cari hesapları (' . logo_ui_sayi(count($P['tara']['eslesmemis'])) . ')</summary><div class="table-wrap"><table class="logo-tablo"><thead><tr>'
            . '<th>Muhasebe kodu</th><th>Logo kart kodu</th><th class="sag">Satır</th><th class="sag">Bakiye</th></tr></thead><tbody>';
        foreach ($P['tara']['eslesmemis'] as $gl => $x) {
            $o .= '<tr><td>' . h((string)$gl) . '</td><td>' . h($x['kod']) . '</td><td class="sag">' . logo_ui_sayi($x['satir']) . '</td><td class="sag">' . $tl($x['bakiye']) . '</td></tr>';
        }
        $o .= '</tbody></table></div></details>';
    }
    return $o . '</div>';
}
