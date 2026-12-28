<?php
// =========================================================
// sebo_esleme.php — SEBO Eşleme (Faz 1). YALNIZ GET; yazmalar sebo_esleme_kaydet.php'de.
//   ?sekme=ozet|cari|stok|ambalaj|palet|sube|kullanici|kopru  ?suzgec=kullanilan_eslesmemis|eslesmemis|eslesmis|hepsi  ?q=
//   ?sekme=ozet&oto=kullanilan|hepsi → Otomatik eşleme önizlemesi (yalnız sebo_oto_esle_can(): eşleme yazma + ui.sebo.oto_esle)
//   ?sekme=palet_gecis[&g[]=beyanname…] → Palet Fişleri'nin SEBO'ya geçişi: temiz geçiş önizlemesi + ilk yükleme + eşleşmeyen fişler / eksik kartlar (yalnız yönetici)
//   ?sekme=kopru&paket=1 → köprü ajanı paketi (zip; SIR İÇERMEZ; yalnız yönetici)
// SEBO kartları köprü ajanının gönderdiği anlık görüntüdür (SEBO'daki gibi). Eşleme İNSAN işidir: öneri gösterilir; Özet'teki "Otomatik eşleme" kartı onayla toplu eşler (v659).
// Kapılar: sayfa sebo_esleme_can() (Roller › muhasebe.sebo_esleme.read; VARSAYILAN KAPALI, yönetici her zaman) ·
//          eşleme yaz sebo_esleme_yaz_can() (muhasebe.sebo_esleme.edit) · Köprü sekmesi sebo_kopru_yonet_can() (yalnız yönetici).
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/sebo_kopru_core.php';
require_once __DIR__ . '/config/sebo_oto_esleme.php';
require_once __DIR__ . '/config/sebo_ana_esleme.php';
require_once __DIR__ . '/config/sebo_palet_gecis.php';
$auth_user = require_login();
if (!muhasebe_sayfa_can('sebo_esleme')) { forbidden(); }
header('Cache-Control: no-store');
$pdo = db();

$turler = sebo_kart_turleri();
$yonetici = sebo_kopru_yonet_can();
$yaz = sebo_esleme_yaz_can();
$sekmeler = ['ozet' => 'Özet'] + array_map(static fn(array $t): string => $t[0], $turler) + ($yonetici ? ['kopru' => 'Köprü', 'palet_gecis' => 'Palet geçişi'] : []);
$sekme = isset($sekmeler[(string)($_GET['sekme'] ?? '')]) ? (string)$_GET['sekme'] : 'ozet';
$suzgecler = sebo_esleme_suzgecleri();
$suzgec = isset($suzgecler[(string)($_GET['suzgec'] ?? '')]) ? (string)$_GET['suzgec'] : 'kullanilan_eslesmemis';
$q = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 60);

if ($sekme === 'kopru' && ($_GET['paket'] ?? '') === '1' && sebo_kopru_hazir($pdo)) {
    $zip = sebo_ajan_paket_olustur(sebo_kopru_uc_url($_SERVER));
    audit_log_event('export', 'sebo_kopru', 1, null, ['paket' => 'ajan', 'surum' => APP_SURUM]);
    while (ob_get_level() > 0) @ob_end_clean();
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="SeboKopru_ajan.zip"');
    header('Content-Length: ' . (string)filesize($zip));
    readfile($zip);
    @unlink($zip);
    exit;
}

render_header('SEBO Eşleme');
echo '<link rel="stylesheet" href="assets/sebo_esleme.css?v=' . h(APP_SURUM) . '">';
echo '<div class="sebo-sayfa">';
render_flash();
echo '<div class="sebo-baslik"><h1>SEBO Eşleme</h1><p class="muted">SEBO kartları ↔ bizim kartlar. SEBO\'ya hiçbir şey yazılmaz; eşleşmeyen kart ileride SEBO\'ya gönderilemez.</p></div>';

if (!sebo_kopru_hazir($pdo)) {
    echo '<div class="card"><h2>Kurulum gerekli</h2><p>SEBO köprüsü tabloları kurulmamış. Yönetici: Şema Migrasyon › <b>SEBO Köprüsü</b> kartı.</p>'
        . (is_admin() ? '<p><a class="btn btn-primary" href="migrate.php#sebo-kopru">Şema Migrasyon › SEBO Köprüsü</a></p>' : '') . '</div></div>';
    render_footer();
    exit;
}

$url = static fn(array $p): string => 'sebo_esleme.php?' . http_build_query($p);
echo '<nav class="sebo-sekmeler" aria-label="SEBO Eşleme sekmeleri">';
foreach ($sekmeler as $k => $et) {
    echo '<a href="' . h($url(['sekme' => $k])) . '"' . ($k === $sekme ? ' class="aktif" aria-current="page"' : '') . '>' . h($et) . '</a>';
}
echo '</nav>';

$kopru = sebo_kopru_satir($pdo) ?? [];
$canli = sebo_kopru_ajan_canli($kopru);
$canliEt = ['cevrimici' => 'Çevrimiçi', 'gecikmeli' => 'Nabız gecikmeli', 'yok' => 'Hiç bağlanmadı'][$canli];
$tarih = static fn(?string $t): string => ($t ?? '') === '' ? '—' : date('d.m.Y H:i', (int)strtotime((string)$t));

if ($sekme === 'ozet') {
    $ozet = sebo_esleme_ozet($pdo);
    echo '<div class="card"><h2>Köprü</h2><p><span class="sebo-rozet sebo-' . h($canli) . '">' . h($canliEt) . '</span> · Son nabız: ' . h($tarih($kopru['son_nabiz'] ?? null))
        . ' · İstek: <b>' . (($kopru['durum_istek'] ?? 'dur') === 'calis' ? 'Çalış' : 'Durdurulmuş') . '</b></p></div>';
    // SEBO ana sistem (config/sebo_ana_esleme.php): eşleşmeyenin karşılığı köprü çalışırken kendiliğinden açılır
    sebo_oto_cekirdekleri_yukle();
    $ana = sebo_ana_durum($pdo);
    $as = $ana['sinif'];
    $anaForm = static fn(string $islem, string $etiket, string $sinif, string $onay = ''): string => '<form method="post" action="sebo_esleme_kaydet.php" class="sebo-satir-form"'
        . ($onay !== '' ? ' onsubmit="return confirm(' . h(json_encode($onay, JSON_UNESCAPED_UNICODE)) . ')"' : '') . '><input type="hidden" name="csrf" value="' . h(csrf_token()) . '">'
        . '<input type="hidden" name="islem" value="' . h($islem) . '"><button type="submit" class="' . h($sinif) . '">' . h($etiket) . '</button></form>';
    $anaListe = static function (string $baslik, array $l, callable $satir, bool $acik = false): string {
        $o = '<details class="sebo-detay"' . ($acik ? ' open' : '') . '><summary>' . h($baslik) . ' (' . count($l) . ')</summary><ul>';
        foreach (array_slice($l, 0, 100) as $x) $o .= '<li>' . h($satir($x)) . '</li>';
        return $o . '</ul>' . (count($l) > 100 ? '<p class="muted">İlk 100 kart gösteriliyor.</p>' : '') . '</details>';
    };
    $anaKart = static fn(array $k): string => $turler[$k['tur']][0] . ' · ' . (sebo_oto_ad($k) ?: 'SEBO ' . $k['sebo_anahtar']) . ((int)$k['silindi'] === 1 ? ' (SEBO\'da silinmiş)' : '');
    [$anaEt, $anaSinif] = match (true) {
        !$ana['acik'] => ['Durduruldu', 'sebo-gecikmeli'],
        $ana['ikiz'] => ['Tam eşleşti: ikiz çalışıyor', 'sebo-cevrimici'],
        default => ['SEBO ana sistem', 'sebo-gecikmeli'],
    };
    echo '<div class="card" id="ana-sistem"><h2>Eşleşme durumu</h2><p><span class="sebo-rozet ' . $anaSinif . '">' . h($anaEt) . '</span></p>'
        . '<p class="muted">Köprü çalışırken SEBO\'daki her kartın bizdeki karşılığı kendiliğinden bulunur; yoksa SEBO\'daki adı ve birimiyle açılır, onay istenmez. '
        . 'Yalnız bağlantı kopup yeniden kurulduğunda, o sırada açılmış kartlar burada tek listede sorulur. SEBO kullanıcısı yalnız ad olarak açılır, giriş yapamaz.</p>';
    if ($as['sorulur']) {
        echo '<p class="sebo-uyari-metin">Bağlantı koptuğu sırada SEBO\'da açılmış ' . count($as['sorulur']) . ' kart bizde yok. Hepsi SEBO\'daki gibi açılsın mı?</p>'
            . $anaListe('Açılacak kartlar', $as['sorulur'], $anaKart, true)
            . ($yonetici && $yaz ? '<div class="sebo-dugmeler">' . $anaForm('ana_onay', 'Hepsini aç (' . count($as['sorulur']) . ')', 'btn btn-primary') . '</div>' : '<p class="muted">Yönetici onaylar.</p>');
    }
    if ($as['islenir']) echo '<p>Sırada <b>' . count($as['islenir']) . '</b> kart var' . (!$ana['acik'] ? '; kendiliğinden açma durdurulduğu için bekliyor.' : (($kopru['durum_istek'] ?? 'dur') === 'calis' ? '; köprünün sonraki turlarında işlenir.' : '; köprü çalıştırılınca işlenir.')) . '</p>';
    if ($as['hata']) echo $anaListe('Açılamayan', $as['hata'], static fn(array $k): string => $anaKart($k) . ': ' . $k['sinif_neden']);
    if ($as['adsiz']) echo $anaListe('SEBO\'da adı okunamayan', $as['adsiz'], static fn(array $k): string => $turler[$k['tur']][0] . ' · SEBO ' . $k['sebo_anahtar']);
    if ($ana['birim']) {
        echo $anaListe('Birimi SEBO\'dakinden farklı stok kartı', $ana['birim'], static fn(array $b): string => $b['kod'] . ' ' . $b['ad'] . ': bizde ' . $b['birim'] . ', SEBO\'da ' . $b['sebo_birim'] . ($b['neden'] !== '' ? ' (' . $b['neden'] . ')' : ''))
            . '<p class="muted">Hiç kullanılmamış kartın birimi kendiliğinden SEBO\'dakine çevrilir. Hareketi olan karta dokunulmaz.</p>';
    }
    if ($as['haric']) {
        echo $anaListe('Eşlemesini kaldırdığınız', $as['haric'], $anaKart)
            . ($yonetici && $yaz ? $anaForm('ana_haric_temizle', 'Onları da kendiliğinden aç', 'btn btn-sm') : '');
    }
    if ($yonetici && $yaz) {
        echo '<div class="sebo-dugmeler">' . ($ana['acik'] ? $anaForm('ana_kapat', 'Kendiliğinden açmayı durdur', 'btn', 'SEBO\'daki yeni kartların karşılığı bizde kendiliğinden açılmayacak. Devam?') : $anaForm('ana_ac', 'Kendiliğinden açmayı başlat', 'btn btn-primary')) . '</div>';
    }
    echo '<p class="muted">Kendiliğinden açılan kart: ' . $ana['acilan'] . '. Her türün sekmesinde "Kendiliğinden açılan / eşlenen" süzgeciyle görülür.</p></div>';
    if (sebo_oto_esle_can()) {
        $kapsamlar = sebo_oto_kapsamlar();
        $oto = (string)($_GET['oto'] ?? '');
        $okap = isset($kapsamlar[$oto]) ? $oto : 'kullanilan';
        echo '<div class="card" id="oto-esleme"><h2>Otomatik eşleme</h2>'
            . '<p class="muted">Eşlemesi olmayan SEBO kartı aynı adlı kartımıza bağlanır; bulunamazsa bizde yeni cari / stok kartı açılıp bağlanır. Şube, depo ve kullanıcı bu düğmeyle açılmaz, yalnız eşlenir. Köprü çalışırken bu iş kendiliğinden yapılır; düğme beklemek istemeyenler içindir. «Kullanılan kartlar» = palet fişlerinde geçenler.</p>'
            . '<form method="get" class="sebo-suzgec"><input type="hidden" name="sekme" value="ozet"><label>Kapsam <select name="oto">';
        foreach ($kapsamlar as $k => $et) echo '<option value="' . h($k) . '"' . ($k === $okap ? ' selected' : '') . '>' . h($et) . '</option>';
        echo '</select></label><button class="btn" type="submit">Önizle</button></form>';
        if (isset($kapsamlar[$oto])) {   // önizleme yalnız istenince (büyük veride Özet her açılışta yavaşlamasın)
            $on = sebo_oto_esle($pdo, $okap, false, 0, sebo_oto_izin());
            echo '<div class="table-wrap"><table class="data-table sebo-tablo tablo-kart"><thead><tr><th>Tür</th><th class="sayi">Mevcut karta eşlenecek</th><th class="sayi">Yeni kart açılacak</th><th class="sayi">Atlanacak</th><th>Not</th></tr></thead><tbody>';
            foreach ($on['turler'] as $t => $o) {
                if ($o['esle'] + $o['yeni'] + $o['atla'] + $o['hata'] === 0) continue;   // işi olmayan tür gösterilmez
                $not = trim($o['neden'] . ($o['hata'] > 0 ? ' ' . $o['hata'] . ' kart işlenemez: ' . implode(' · ', $o['hatalar']) : ''));
                echo '<tr><td>' . h($turler[$t][0]) . '</td><td class="sayi">' . $o['esle'] . '</td><td class="sayi">' . $o['yeni'] . '</td><td class="sayi">' . ($o['atla'] + $o['hata']) . '</td><td>' . h($not) . '</td></tr>';
            }
            $ot = $on['toplam'];
            if ($ot['esle'] + $ot['yeni'] + $ot['atla'] + $ot['hata'] === 0) echo '<tr><td colspan="5">Bu kapsamda eşlemesi olmayan SEBO kartı yok.</td></tr>';
            echo '</tbody></table></div>';
            if ($ot['esle'] + $ot['yeni'] > 0) {
                $onay = $ot['esle'] . ' kart mevcut karta eşlenecek, ' . $ot['yeni'] . ' yeni kart açılacak. Devam?';
                echo '<form method="post" action="sebo_esleme_kaydet.php" class="sebo-satir-form" onsubmit="return confirm(' . h(json_encode($onay, JSON_UNESCAPED_UNICODE)) . ')">'
                    . '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="islem" value="oto_esle"><input type="hidden" name="kapsam" value="' . h($okap) . '">'
                    . '<button type="submit" class="btn btn-primary">Otomatik eşle (' . ($ot['esle'] + $ot['yeni']) . ' kart)</button></form>';
            } else {
                echo '<p class="muted">Bu kapsamda otomatik eşlenecek kart yok.</p>';
            }
        }
        echo '</div>';
    }
    echo '<div class="card"><h2>Eşleşme raporu</h2><div class="table-wrap"><table class="data-table sebo-tablo tablo-kart"><thead><tr><th>Tür</th><th class="sayi">SEBO kartı</th><th class="sayi">Palet fişinde kullanılan</th><th class="sayi">Eşleşen</th><th class="sayi">Kullanılan ama eşleşmeyen</th><th class="sayi">SEBO\'da kaybolan</th></tr></thead><tbody>';
    foreach ($turler as $t => $tn) {
        $o = $ozet[$t];
        echo '<tr><td><a href="' . h($url(['sekme' => $t])) . '">' . h($tn[0]) . '</a></td><td class="sayi">' . $o['toplam'] . '</td><td class="sayi">' . $o['kullanilan'] . '</td><td class="sayi">' . $o['eslesen'] . '</td>'
            . '<td class="sayi">' . ($o['kullanilan_eslesmeyen'] > 0 ? '<a class="sebo-eksik" href="' . h($url(['sekme' => $t, 'suzgec' => 'kullanilan_eslesmemis'])) . '">' . $o['kullanilan_eslesmeyen'] . '</a>' : '0') . '</td>'
            . '<td class="sayi">' . $o['silinmis'] . '</td></tr>';
    }
    echo '</tbody></table></div><p class="muted">Kullanım = SEBO palet fişlerinde geçme sayısı (cari: müşteri + müstahsil). Eşleşmeyen kartlı belgeler SEBO\'ya gönderime kapalıdır.</p></div>';
} elseif ($sekme === 'palet_gecis') {
    $form = static function (string $islem, string $etiket, string $sinif = 'btn', string $onay = '', string $ek = ''): string {
        return '<form method="post" action="sebo_esleme_kaydet.php" class="sebo-satir-form"' . ($onay !== '' ? ' onsubmit="return confirm(' . h(json_encode($onay, JSON_UNESCAPED_UNICODE)) . ')"' : '') . '>'
            . '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="islem" value="' . h($islem) . '">' . $ek
            . '<button type="submit" class="' . h($sinif) . '">' . h($etiket) . '</button></form>';
    };
    if (!sebo_pe_hazir($pdo) || !sebo_palet_hazir($pdo)) {
        echo '<div class="card"><h2>Kurulum gerekli</h2><p>Palet eşleme tabloları kurulmamış. Yönetici: Şema Migrasyon › <b>SEBO Palet Eşleme</b> kartı.</p>'
            . '<p><a class="btn btn-primary" href="migrate.php#sebo-palet-esleme">Şema Migrasyon › SEBO Palet Eşleme</a></p></div>';
    } else {
        $acik = sebo_pe_acik($pdo);
        $durumSay = [];
        foreach ($pdo->query('SELECT durum, COUNT(*) AS n FROM sebo_palet_bag GROUP BY durum')->fetchAll(PDO::FETCH_ASSOC) as $r) $durumSay[(string)$r['durum']] = (int)$r['n'];
        $stAyna = $pdo->prepare('SELECT COUNT(*) FROM sebo_palet_fisleri WHERE silindi = 0 AND tarih >= ?');
        $stAyna->execute([sebo_pe_baslangic($pdo)]);
        $aynaSay = (int)$stAyna->fetchColumn();
        $yerelSay = sebo_gecis_tablo_var($pdo, 'loading_records')
            ? (int)$pdo->query('SELECT COUNT(*) FROM loading_records r WHERE NOT EXISTS (SELECT 1 FROM sebo_palet_bag b WHERE b.loading_record_id = r.id)'
                . (function_exists('syk_haric_sql') ? syk_haric_sql($pdo, 'r') : ''))->fetchColumn() : 0;   // v686: Yükleme Planı başlık kayıtları SEBO dışı sayılmaz
        $yedek = sebo_gecis_son_yedek($pdo);
        $bekleyen = $acik ? count(sebo_pe_bekleyenler($pdo, 5000)) : null;
        echo '<div class="card"><h2>Durum</h2><dl class="sebo-dl">'
            . '<dt>SEBO\'dan eşleme</dt><dd><span class="sebo-rozet ' . ($acik ? 'sebo-cevrimici' : 'sebo-yok') . '">' . ($acik ? 'AÇIK' : 'KAPALI') . '</span></dd>'
            . '<dt>Bizden SEBO\'ya yazma</dt><dd><span class="sebo-rozet sebo-yok">KAPALI</span> <span class="muted">tam eşleşmeden sonra ayrıca açılır</span></dd>'
            . '<dt>Kapsam</dt><dd>' . h(date('d.m.Y', (int)strtotime(sebo_pe_baslangic($pdo)))) . ' ve sonrası · SEBO\'da ' . $aynaSay . ' palet fişi</dd>'
            . '<dt>Bizdeki SEBO dışı kayıt</dt><dd>' . $yerelSay . '</dd>'
            . '<dt>Son tam yedek</dt><dd>' . ($yedek ? h($tarih($yedek['created_at'])) . (sebo_gecis_yedek_taze($pdo) ? '' : ' <span class="muted">(' . SEBO_GECIS_YEDEK_SAAT . ' saatten eski)</span>') : '—') . '</dd>'
            . '</dl>';
        if ($durumSay) {
            echo '<div class="table-wrap"><table class="data-table sebo-tablo tablo-kart"><thead><tr><th>Eşleme durumu</th><th class="sayi">Fiş</th></tr></thead><tbody>';
            foreach (sebo_pe_durumlar() as $k => [$et]) if (isset($durumSay[$k])) echo '<tr><td>' . h($et) . '</td><td class="sayi">' . $durumSay[$k] . '</td></tr>';
            echo '</tbody></table></div>';
        }
        echo '</div>';

        // 1 · Temiz geçiş (önizleme GET, çalıştırma POST)
        $gruplar = sebo_gecis_gruplar();
        $secili = isset($_GET['g']) && is_array($_GET['g']) ? array_values(array_intersect(array_map('strval', $_GET['g']), array_keys($gruplar))) : array_values(array_diff(array_keys($gruplar), ['stok_giris']));
        echo '<div class="card" id="temiz-gecis"><h2>1 · Temiz geçiş</h2><p>Bizdeki test verisini siler; kartlar, OGL, FruGro, HKS verisi ve gönderim raporları durur. Önce önizleyin; hiçbir şey silinmez.</p>'
            . '<form method="get" action="sebo_esleme.php#temiz-gecis"><input type="hidden" name="sekme" value="palet_gecis"><div class="sebo-secimler">';
        foreach ($gruplar as $k => $g) {
            echo '<label class="sebo-secim"><input type="checkbox" name="g[]" value="' . h($k) . '"' . (in_array($k, $secili, true) ? ' checked' : '') . '> <span><b>' . h($g['ad']) . '</b><br><span class="muted">' . h($g['aciklama']) . '</span></span></label>';
        }
        echo '</div><p class="muted">Hiç dokunulmayan: ' . h(implode(' · ', sebo_gecis_korunan_veri())) . '.</p><p><button type="submit" class="btn">Önizle</button></p></form>';
        if (isset($_GET['g'])) {
            $on = sebo_gecis_onizle($pdo, $secili);
            echo '<div class="table-wrap"><table class="data-table sebo-tablo tablo-kart"><thead><tr><th>Ne olacak</th><th>Veri</th><th class="sayi">Satır</th></tr></thead><tbody>';
            $bos = true;
            foreach (['silinecek' => 'Silinir', 'iptal' => 'İptal edilir', 'korunacak' => 'Korunur'] as $kk => $et) {
                foreach ($on[$kk] as $ad => $n) { $bos = false; echo '<tr><td>' . h($et) . '</td><td>' . h($ad) . '</td><td class="sayi">' . (int)$n . '</td></tr>'; }
            }
            if ($bos) echo '<tr><td colspan="3">Seçilen gruplarda silinecek veri yok.</td></tr>';
            echo '</tbody></table></div>';
            if ($on['engel']) {
                echo '<div class="flash flash-error">' . implode('<br>', array_map('h', $on['engel'])) . '</div>';
            } elseif (!$bos) {
                $ek = '';
                foreach ($secili as $k) $ek .= '<input type="hidden" name="g[]" value="' . h($k) . '">';
                $ek .= '<input type="hidden" name="imza" value="' . h($on['imza']) . '">';
                $ek .= '<label class="sebo-onay">Onay için <b>' . h(SEBO_GECIS_ONAY) . '</b> yazın: <input type="text" name="onay" required autocomplete="off" data-buyuk-harf="hayir"></label> ';
                echo $form('palet_gecis', 'Temiz geçişi çalıştır', 'btn btn-danger', 'Seçilen veri kalıcı olarak silinecek (yedekten geri dönülebilir). Devam?', $ek);
            }
        }
        echo '</div>';

        // 2 · SEBO'dan ilk yükleme ve canlı eşleme
        echo '<div class="card" id="ilk-yukleme"><h2>2 · SEBO\'dan ilk yükleme</h2>';
        if (!$acik) {
            echo '<p>Açınca SEBO\'daki palet fişleri Palet Fişleri\'nde açılır ve bundan sonra SEBO\'daki her değişiklik (yeni, düzeltme, iptal, silme) buraya yansır. Bizden SEBO\'ya hiçbir şey gitmez.</p>'
                . ($yerelSay > 0 ? '<p class="sebo-uyari-metin">Bizde SEBO dışı ' . $yerelSay . ' kayıt var; çift kayıt olmaması için önce temiz geçişi yapın.</p>' : '')
                . '<div class="sebo-dugmeler">' . $form('palet_esleme_ac', 'Eşlemeyi aç ve ilk yüklemeyi başlat', 'btn btn-primary', 'SEBO\'daki palet fişleri Palet Fişleri\'nde açılacak. Devam?') . '</div>';
        } else {
            echo '<p>Eşleme açık. Bekleyen fiş: <b>' . (int)$bekleyen . '</b>. Köprü her dakika bir kısmını kendiliğinden işler; beklemeden işlemek için Toplu eşle.</p><div class="sebo-dugmeler">'
                . $form('palet_toplu_esle', 'Toplu eşle', 'btn btn-primary')
                . $form('palet_esleme_kapat', 'Eşlemeyi kapat', 'btn', 'Kapatınca SEBO\'daki değişiklikler Palet Fişleri\'ne yansımaz (köprü aynası çalışmaya devam eder). Devam?')
                . '</div>';
        }
        echo '</div>';

        // 3 · Eşleşmeyen fişler: hangi kart eksik, kaç fişi bekletiyor; eşleyince o fişler hemen yeniden denenir
        $ee = sebo_pe_eslesmeyenler($pdo);
        echo '<div class="card" id="eslesmeyen"><h2>3 · Eşleşmeyen fişler</h2>';
        if ($ee['fis_say'] === 0) {
            echo '<p class="muted">Kart eşlemesi bekleyen fiş yok.</p>';
        } else {
            echo '<p><b>' . $ee['fis_say'] . '</b> SEBO fişi, kartı bizde eşlenmediği için Palet Fişleri\'nde açılmadı. Adı okunmuş kartların karşılığı köprü çalışırken kendiliğinden açılır ve fişleri gelir; '
                . 'burada kalanı (SEBO\'da silinmiş ve adı hiç okunmamış kart) elle eşleyin. SEBO\'ya bir şey yazılmaz.</p>';
            if (sebo_oto_esle_can()) {
                echo '<p><a class="btn" href="' . h($url(['sekme' => 'ozet', 'oto' => 'kullanilan'])) . '#oto-esleme">Otomatik eşleme önizlemesi</a> '
                    . '<span class="muted">Aynı adlı kartlarımızı bulur, bulamazsa yeni kart açmayı önerir. Önce ne yapacağını gösterir; onaylamadan hiçbir şey değişmez.</span></p>';
            }
            if ($ee['bos_musteri'] > 0) {
                echo '<p class="sebo-uyari-metin">' . $ee['bos_musteri'] . ' fişte SEBO\'da müşteri boş. Bunlar kart eşlemesiyle çözülmez; SEBO\'da fişe müşteri girilince kendiliğinden gelir.</p>';
            }
            if ($ee['kartlar']) {
                $secenekler = [];
                // Onaylı yeni kart: eşlemesi ve önerisi olmayan, adı okunmuş kart işaretlenebilir; "Seçilenleri aç" onay penceresinde listeyi gösterir
                $ykIzin = $yaz && $yonetici ? sebo_oto_izin() : [];
                $ykOnbellek = [];
                $ykSay = 0;
                $oneriForm = static function (string $tur, int $ref, int $yerelId): string {
                    return '<form method="post" action="sebo_esleme_kaydet.php" class="sebo-satir-form"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '">'
                        . '<input type="hidden" name="islem" value="esle"><input type="hidden" name="don" value="palet_gecis"><input type="hidden" name="tur" value="' . h($tur) . '">'
                        . '<input type="hidden" name="anahtar" value="' . $ref . '"><input type="hidden" name="yerel_id" value="' . $yerelId . '">'
                        . '<button class="btn btn-sm" type="submit">Öneriyi onayla</button></form>';
                };
                $yerelEt = static fn(array $y): string => ($y['kod'] !== '' && $y['kod'] !== $y['ad'] ? $y['kod'] . ' — ' : '') . $y['ad'];
                $dlBasildi = [];
                if ($yaz) {
                    foreach ($ee['kartlar'] as $k) {
                        $tDl = (string)$k['tur'];
                        if (!empty($k['esli']) || !sebo_kart_tur_gecerli($tDl) || isset($dlBasildi[$tDl])) continue;
                        $secenekler[$tDl] ??= sebo_yerel_secenekler($pdo, $tDl);
                        $dlBasildi[$tDl] = true;
                        echo '<datalist id="seboPgYerel_' . h($tDl) . '">';
                        foreach ($secenekler[$tDl] as $y) if ($y['aktif']) echo '<option value="' . h($yerelEt($y) . ' #' . $y['id']) . '"></option>';
                        echo '</datalist>';
                    }
                }
                echo '<div class="table-wrap"><table class="data-table sebo-tablo tablo-kart"><thead><tr><th>Kart</th><th>SEBO kartı</th><th class="sayi">Bekleyen fiş</th><th>Bizim kart</th></tr></thead><tbody>';
                foreach ($ee['kartlar'] as $k) {
                    $tur = (string)$k['tur'];
                    $turGecerli = sebo_kart_tur_gecerli($tur);
                    $partiNot = !empty($k['partiler']) ? '<br><span class="muted">Parti: ' . h(implode(' · ', (array)$k['partiler'])) . '</span>' : '';
                    echo '<tr><td>' . h($turGecerli ? $turler[$tur][0] : (string)$k['etiket']) . '</td>'
                        . '<td>' . h($k['ad'] !== '' ? (string)$k['ad'] : '—') . '<br><span class="muted">SEBO ' . (int)$k['sebo_ref'] . ($k['kod'] !== '' && $k['kod'] !== (string)$k['sebo_ref'] ? ' · ' . h((string)$k['kod']) : '') . '</span>' . $partiNot . '</td>'
                        . '<td class="sayi">' . (int)$k['fis_say'] . '</td><td>';
                    if ($k['esli']) {
                        echo '<span class="sebo-rozet sebo-cevrimici">eşlendi</span> <span class="muted">Fişler Toplu eşle ile yeniden denenir.</span>';
                    } else {
                        $satirIci = false;
                        if ($k['oneri'] !== null && $turGecerli) {
                            $secenekler[$tur] ??= sebo_yerel_secenekler($pdo, $tur);
                            $y = $secenekler[$tur][(int)$k['oneri']] ?? null;
                            if ($y !== null) {
                                echo '<span class="sebo-oneri">Öneri: ' . h($yerelEt($y)) . '</span>';
                                if ($yaz) echo $oneriForm($tur, (int)$k['sebo_ref'], (int)$y['id']);
                                echo '<br>';
                            }
                        } elseif ($yaz && $yonetici && $turGecerli) {
                            $on = sebo_yeni_kart_on($pdo, $tur, (string)$k['sebo_ref'], $ykOnbellek, $ykIzin);
                            if ($on['acilir']) {
                                $ykSay++;
                                $ykAd = trim((string)$on['kart']['ad']);
                                $ykEt = $turler[$tur][0] . ' · ' . $ykAd . ' · ' . $on['tip_etiket'] . ' · kod ' . $on['yerel_kod'];
                                echo '<label class="sebo-yeni-kart"><input type="checkbox" name="sec[]" form="yeniKartForm" value="' . h($tur . '|' . (int)$k['sebo_ref']) . '" data-etiket="' . h($ykEt) . '"> Bizde yeni kart aç</label>'
                                    . '<br><span class="muted">' . h($on['tip_etiket']) . ' · bizdeki kod: ' . h($on['yerel_kod']) . '</span><br>';
                            } elseif ($on['benzer'] !== null && $on['benzer_esle']) {
                                $y = sebo_yerel_secenekler($pdo, $tur, (int)$on['benzer'])[(int)$on['benzer']] ?? null;
                                echo '<span class="sebo-oneri">' . h($on['neden']) . ($y !== null ? ' Öneri: ' . h($yerelEt($y)) : '') . '</span>';
                                if ($y !== null) echo $oneriForm($tur, (int)$k['sebo_ref'], (int)$y['id']);
                                echo '<br>';
                            } elseif ($on['neden'] !== '' && $on['neden'] !== 'Zaten eşli.') {
                                echo '<span class="muted">' . h($on['neden']) . '</span><br>';
                                $satirIci = true;
                            }
                        }
                        if ($turGecerli) {
                            if ($yaz && ($satirIci || $k['ad'] === '')) {
                                echo '<form method="post" action="sebo_esleme_kaydet.php" class="sebo-esle-form">'
                                    . '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">'
                                    . '<input type="hidden" name="islem" value="esle"><input type="hidden" name="don" value="palet_gecis">'
                                    . '<input type="hidden" name="tur" value="' . h($tur) . '"><input type="hidden" name="anahtar" value="' . (int)$k['sebo_ref'] . '">'
                                    . '<input type="text" name="yerel" list="seboPgYerel_' . h($tur) . '" placeholder="Bizim kart ara…" aria-label="Bizim kart" autocomplete="off" required>'
                                    . '<button class="btn btn-sm btn-primary" type="submit">Eşle</button></form>';
                            } else {
                                echo '<a class="btn btn-sm" href="' . h($url(['sekme' => $tur, 'suzgec' => 'kullanilan_eslesmemis', 'q' => $k['ad'] !== '' ? mb_substr((string)$k['ad'], 0, 60) : (string)$k['sebo_ref']])) . '">Elle eşle</a>';
                            }
                        }
                    }
                    echo '</td></tr>';
                }
                echo '</tbody></table></div>';
                if ($ykSay > 0) {
                    // Onay penceresi: işaretli kartları tek tek listeler; onaylanınca onay=1 gider (uç onaysız isteği reddeder)
                    $ykJs = "var l=Array.prototype.map.call(document.querySelectorAll('input[form=yeniKartForm]:checked'),function(c){return '- '+c.getAttribute('data-etiket');});"
                        . "if(!l.length){alert('Önce açılacak kartları işaretleyin.');return false;}"
                        . "if(!confirm('Şu '+l.length+' kart bizde yeni kart olarak açılıp SEBO kartına bağlanacak:\\n\\n'+l.join('\\n')+'\\n\\nSEBO\\'ya bir şey yazılmaz. Onaylıyor musunuz?'))return false;"
                        . "this.querySelector('input[name=onay]').value='1';return true;";
                    echo '<form method="post" action="sebo_esleme_kaydet.php" id="yeniKartForm" class="sebo-dugmeler" onsubmit="' . h($ykJs) . '">'
                        . '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="islem" value="yeni_kart_ac"><input type="hidden" name="onay" value="">'
                        . '<button class="btn btn-primary" type="submit">Seçilenleri aç</button> <span class="muted">Yalnız işaretlediğiniz kartlar açılır; açmadan önce liste onayınıza gelir. Bekleyen fişler hemen yeniden denenir.</span></form>';
                }
            }
            echo '<details class="sebo-detay"><summary>Fiş listesi' . ($ee['fis_say'] > count($ee['fisler']) ? ' (ilk ' . count($ee['fisler']) . ')' : '') . '</summary>'
                . '<div class="table-wrap"><table class="data-table sebo-tablo tablo-kart"><thead><tr><th>Belge no</th><th>Tarih</th><th>Parti</th><th>Eksik kart</th></tr></thead><tbody>';
            foreach ($ee['fisler'] as $f) {
                echo '<tr><td>' . h($f['belge_no'] === null ? '—' : (string)$f['belge_no']) . '<br><span class="muted">Ref ' . (int)$f['sebo_ref'] . '</span></td>'
                    . '<td>' . h($f['tarih'] ? date('d.m.Y', (int)strtotime((string)$f['tarih'])) : '—') . '</td><td>' . h((string)$f['parti_no']) . '</td><td>' . h((string)$f['eksik']) . '</td></tr>';
            }
            echo '</tbody></table></div></details>';
        }
        echo '</div>';
    }
} elseif ($sekme === 'kopru') {
    app_session_start();
    $yeniAnahtar = is_string($_SESSION['sebo_kopru_yeni_anahtar'] ?? null) ? (string)$_SESSION['sebo_kopru_yeni_anahtar'] : '';
    unset($_SESSION['sebo_kopru_yeni_anahtar']);
    $calis = ($kopru['durum_istek'] ?? 'dur') === 'calis';
    $form = static function (string $islem, string $etiket, string $sinif = 'btn', string $onay = ''): string {
        return '<form method="post" action="sebo_esleme_kaydet.php" class="sebo-satir-form"' . ($onay !== '' ? ' onsubmit="return confirm(' . h(json_encode($onay, JSON_UNESCAPED_UNICODE)) . ')"' : '') . '>'
            . '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="islem" value="' . h($islem) . '">'
            . '<button type="submit" class="' . h($sinif) . '">' . h($etiket) . '</button></form>';
    };
    $ajan = json_decode((string)($kopru['ajan_durum'] ?? ''), true) ?: [];
    echo '<div class="card"><h2>Ajan</h2><dl class="sebo-dl">'
        . '<dt>Durum</dt><dd><span class="sebo-rozet sebo-' . h($canli) . '">' . h($canliEt) . '</span></dd>'
        . '<dt>Son nabız</dt><dd>' . h($tarih($kopru['son_nabiz'] ?? null)) . ($kopru['son_ip'] ?? '' ? ' · ' . h((string)$kopru['son_ip']) : '') . '</dd>'
        . '<dt>Ajan sürümü</dt><dd>' . h((string)($kopru['ajan_surum'] ?? '—') ?: '—') . '</dd>'
        . '<dt>Firebird</dt><dd>' . h((string)($ajan['fb'] ?? '—')) . (isset($ajan['tur_ms']) ? ' · son tur ' . (int)$ajan['tur_ms'] . ' ms' : '') . '</dd>'
        . '<dt>Son hata</dt><dd>' . h((string)($kopru['son_hata'] ?? '') ?: '—') . (($kopru['son_hata_zaman'] ?? '') ? ' (' . h($tarih($kopru['son_hata_zaman'])) . ')' : '') . '</dd>'
        . (!empty($ajan['alis_okunmayan']) ? '<dt>Alış faturasında okunmayan alanlar</dt><dd style="overflow-wrap:anywhere">' . h((string)$ajan['alis_okunmayan']) . '</dd>' : '')
        . '</dl></div>';
    echo '<div class="card"><h2>Çalıştır / durdur</h2><p>Şu an: <b>' . ($calis ? 'ÇALIŞ' : 'DURDURULMUŞ') . '</b>. Durdurulmuşken ajan Firebird\'e bağlanmaz, yalnız nabız atar (komut ≤ 2 dk içinde uygulanır). Bu ayarı yalnız yönetici değiştirir.</p><div class="sebo-dugmeler">'
        . ($calis ? $form('kopru_dur', 'Durdur', 'btn btn-danger') : $form('kopru_calis', 'Çalıştır', 'btn btn-primary'))
        . $form('kopru_tam', 'Tam yeniden oku', 'btn', 'Ajan bir sonraki turda tüm kartları baştan gönderecek. Devam?')
        . '</div>' . ((int)($kopru['tam_iste'] ?? 0) === 1 ? '<p class="muted">Tam okuma isteği bekliyor.</p>' : '') . '</div>';
    $kaynak = sebo_kopru_anahtar_kaynak($pdo);
    $kaynakEt = ['sabit' => 'Sunucu yapılandırmasında sabit (SEBO_KOPRU_ANAHTAR)', 'turetilmis' => 'Üretildi: ' . $tarih($kopru['anahtar_tarih'] ?? null),
                 'uretilmedi' => 'Henüz üretilmedi', 'ana_anahtar_yok' => 'Sunucu ana anahtarı (HKS_CRED_KEY) yok — üretilemez'][$kaynak];
    echo '<div class="card"><h2>Anahtar</h2><p>' . h($kaynakEt) . '</p>';
    if ($yeniAnahtar !== '') {
        echo '<div class="sebo-anahtar"><label for="seboAnahtar">Yeni anahtar — <b>yalnız şimdi gösterilir</b>; SEBO Köprü programında <b>2 · Ayarlar › Köprü anahtarı</b> kutusuna yapıştırıp Kaydet\'e basın:</label>'
            . '<input id="seboAnahtar" type="text" readonly value="' . h($yeniAnahtar) . '" data-buyuk-harf="hayir" autocomplete="off" spellcheck="false" onclick="this.select()"></div>';
    }
    if (in_array($kaynak, ['turetilmis', 'uretilmedi'], true)) {
        echo $form('anahtar_uret', $kaynak === 'uretilmedi' ? 'Anahtar üret' : 'Yeni anahtar üret', 'btn', 'Eski anahtar hemen geçersiz olur; ajan yeni anahtar girilene dek bağlanamaz. Devam?');
    }
    echo '</div>';
    echo '<div class="card"><h2>Ajan paketi</h2><p>SEBO veritabanının bulunduğu makinede çalışacak <b>SEBO Köprü</b> programı (Windows; yönetici hakkı gerekmez). Paket sır içermez.</p>'
        . '<ol class="sebo-adimlar"><li>Zip\'i bir klasöre açın (sağ tık › Tümünü ayıkla).</li><li><b>SeboKopru</b> dosyasına çift tıklayın, bir program şifresi belirleyin.</li>'
        . '<li>Program içinde: <b>1 · Kurulum</b> (Otomatik bul + İndir ve kur) → <b>2 · Ayarlar</b> (anahtar + Firebird bilgileri, “Kaydet ve bağlantıyı dene”) → <b>3 · Çalıştır</b> (Başlat, sonra “Arka plana al”).</li></ol>'
        . '<p class="muted">Güncellemek için yeni paketi indirip aynı şekilde açın; ayarlar korunur.</p>'
        . '<p><a class="btn" href="' . h($url(['sekme' => 'kopru', 'paket' => '1'])) . '">SEBO Köprü programını indir (zip)</a></p>'
        . '<p class="muted">Köprü adresi: <code>' . h(sebo_kopru_uc_url($_SERVER) ?: '(https ile açın)') . '</code></p></div>';
    $durumlar = sebo_sync_state_hepsi($pdo);
    echo '<div class="card"><h2>Son senkronlar</h2>';
    if (!$durumlar) echo '<p class="muted">Henüz veri gelmedi.</p>';
    else {
        echo '<div class="table-wrap"><table class="data-table sebo-tablo tablo-kart"><thead><tr><th>Kapsam</th><th class="sayi">Kayıt</th><th>Son</th><th>Son tam</th><th>Özet</th></tr></thead><tbody>';
        foreach ($durumlar as $k => $d) {
            echo '<tr><td>' . h($k) . '</td><td class="sayi">' . (int)$d['kayit_say'] . '</td><td>' . h($tarih($d['son_damga'] ?? null)) . '</td><td>' . h($tarih($d['son_uzlastirma'] ?? null)) . '</td><td>' . h((string)($d['ozet'] ?? '')) . '</td></tr>';
        }
        echo '</tbody></table></div>';
    }
    echo '</div>';
} else {
    $tur = $sekme;
    $liste = sebo_esleme_liste($pdo, $tur, $suzgec, $q);
    $secenek = sebo_yerel_secenekler($pdo, $tur);
    $yerelEt = static fn(array $y): string => ($y['kod'] !== '' && $y['kod'] !== $y['ad'] ? $y['kod'] . ' — ' : '') . $y['ad'];
    echo '<form method="get" class="sebo-suzgec card"><input type="hidden" name="sekme" value="' . h($tur) . '">'
        . '<label>Göster <select name="suzgec" onchange="this.form.submit()">';
    foreach ($suzgecler as $k => $et) echo '<option value="' . h($k) . '"' . ($k === $suzgec ? ' selected' : '') . '>' . h($et) . '</option>';
    echo '</select></label><label>Ara <input type="search" name="q" value="' . h($q) . '" maxlength="60"></label><button class="btn" type="submit">Süz</button>'
        . '<span class="muted">' . count($liste) . ' kart</span></form>';
    if (!$secenek) {
        echo '<div class="card sebo-uyari">Bu tür için seçilebilir yerel kart yok (' . h($turler[$tur][2]) . ').'
            . ($tur === 'ambalaj' || $tur === 'palet' ? ' Ambalaj/palet = ambalaj tipi Kasa/Palet olan stok kartları.' : '') . '</div>';
    } elseif ($yaz) {
        echo '<datalist id="seboYerel">';
        foreach ($secenek as $y) if ($y['aktif']) echo '<option value="' . h($yerelEt($y) . ' #' . $y['id']) . '"></option>';
        echo '</datalist>';
    }
    if (!$liste) {
        echo '<div class="card"><p class="muted">' . ($suzgec === 'kullanilan_eslesmemis' ? 'Palet fişlerinde kullanılıp eşleşmeyen kart yok.' : 'Kayıt yok.')
            . (sebo_sync_state_hepsi($pdo) ? '' : ' Köprü ajanı henüz veri göndermedi.') . '</p></div>';
    } else {
        echo '<div class="card"><div class="table-wrap"><table class="data-table sebo-tablo tablo-kart"><thead><tr><th>SEBO</th><th>Ad</th><th class="sayi">Kullanım</th><th>Son</th><th>Bizim kart</th>' . ($yaz ? '<th>İşlem</th>' : '') . '</tr></thead><tbody>';
        foreach ($liste as $r) {
            $rol = $r['kullanim_rol'];
            $kulEt = (int)$r['kullanim_say'] . ($tur === 'cari' && $rol ? ' <span class="muted">(' . h(implode(' · ', array_map(static fn($k, $v) => ($k === 'musteri' ? 'müşteri ' : ($k === 'mustahsil' ? 'müstahsil ' : '')) . $v, array_keys($rol), $rol))) . ')</span>' : '');
            $bas = '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="tur" value="' . h($tur) . '"><input type="hidden" name="anahtar" value="' . h((string)$r['sebo_anahtar']) . '">'
                . '<input type="hidden" name="suzgec" value="' . h($suzgec) . '"><input type="hidden" name="q" value="' . h($q) . '">';
            echo '<tr class="' . ((int)$r['silindi'] === 1 ? 'sebo-silindi' : '') . '">'
                . '<td><code>' . h((string)$r['sebo_anahtar']) . '</code>' . ($r['kod'] !== '' && $r['kod'] !== $r['sebo_anahtar'] ? '<br><span class="muted">' . h((string)$r['kod']) . '</span>' : '') . '</td>'
                . '<td>' . h((string)$r['ad']) . ((int)$r['pasif'] === 1 ? ' <span class="sebo-rozet">pasif</span>' : '') . ((int)$r['silindi'] === 1 ? ' <span class="sebo-rozet sebo-gecikmeli">SEBO\'da yok</span>' : '')
                . ($r['agirlik'] !== null ? '<br><span class="muted">' . h(rtrim(rtrim((string)$r['agirlik'], '0'), '.')) . ' kg</span>' : '') . '</td>'
                . '<td class="sayi">' . $kulEt . '</td><td>' . h(($r['son_kullanim'] ?? '') ? date('d.m.Y', (int)strtotime((string)$r['son_kullanim'])) : '—') . '</td><td>';
            if ($r['yerel'] !== null) {
                echo h($yerelEt($r['yerel'])) . ((int)$r['birincil'] === 1 ? ' <span class="sebo-rozet sebo-cevrimici" title="SEBO\'ya gönderimde bu SEBO kartı kullanılır">birincil</span>' : '') . (!$r['yerel']['aktif'] ? ' <span class="sebo-rozet">pasif</span>' : '')
                    . (($r['notu'] ?? '') !== '' ? '<br><span class="muted">' . h((string)$r['notu']) . '</span>' : '');
            } elseif ($r['yerel_kayip']) {
                echo '<span class="sebo-eksik">Bağlı kart bulunamadı (#' . (int)$r['yerel_id'] . ')</span>';
            } else {
                echo '<span class="muted">—</span>';
                if ($r['oneri'] !== null && isset($secenek[$r['oneri']])) {
                    echo '<br><span class="sebo-oneri">Öneri: ' . h($yerelEt($secenek[$r['oneri']])) . '</span>';
                    if ($yaz) echo '<form method="post" action="sebo_esleme_kaydet.php" class="sebo-satir-form">' . $bas . '<input type="hidden" name="islem" value="esle"><input type="hidden" name="yerel_id" value="' . (int)$r['oneri'] . '"><button class="btn btn-sm" type="submit">Öneriyi onayla</button></form>';
                }
            }
            echo '</td>';
            if ($yaz) {
                echo '<td><form method="post" action="sebo_esleme_kaydet.php" class="sebo-esle-form">' . $bas . '<input type="hidden" name="islem" value="esle">'
                    . '<input type="text" name="yerel" list="seboYerel" placeholder="Bizim kart ara…" aria-label="Bizim kart" autocomplete="off" required>'
                    . ($r['yerel'] !== null ? '<label class="sebo-kucuk"><input type="checkbox" name="birincil" value="1"' . ((int)$r['birincil'] === 1 ? ' checked' : '') . '> birincil</label>' : '')
                    . '<button class="btn btn-sm btn-primary" type="submit">' . ($r['yerel'] !== null || $r['yerel_kayip'] ? 'Değiştir' : 'Eşle') . '</button></form>';
                if ($r['yerel'] !== null || $r['yerel_kayip']) {
                    echo '<form method="post" action="sebo_esleme_kaydet.php" class="sebo-satir-form" onsubmit="return confirm(\'Eşleme kaldırılsın mı?\')">' . $bas . '<input type="hidden" name="islem" value="kaldir"><button class="btn btn-sm btn-danger" type="submit">Kaldır</button></form>';
                    if ($r['yerel'] !== null && (int)$r['birincil'] !== 1) {
                        echo '<form method="post" action="sebo_esleme_kaydet.php" class="sebo-satir-form">' . $bas . '<input type="hidden" name="islem" value="esle"><input type="hidden" name="yerel_id" value="' . (int)$r['yerel_id'] . '"><input type="hidden" name="birincil" value="1"><button class="btn btn-sm" type="submit">Birincil yap</button></form>';
                    }
                }
                echo '</td>';
            }
            echo '</tr>';
        }
        echo '</tbody></table></div></div>';
    }
    if ($tur === 'cari') echo '<p class="muted">SEBO\'daki tekrarlı/düzensiz cariler aynı bizim cariye bağlanabilir; SEBO\'ya gönderimde o carinin <b>birincil</b> SEBO kartı kullanılır.</p>';
    if ($tur === 'kullanici') echo '<p class="muted">SEBO\'ya yazılan kayıtta işlemi yapan web kullanıcısının SEBO karşılığı (birincil) görünür; eşlemesi olmayan kullanıcı gönderim yapamaz.</p>';
}
echo '</div>';
render_footer();
