<?php
// =========================================================
// sebo_izleme.php — SEBO İzleme (Faz 4: Palet Fişleri kullanıcı kabul testi ve izleme). YALNIZ GET; yazmalar sebo_izleme_kaydet.php'de.
//   ?gun=1|7|30|90   dönem (gönderim göstergeleri)
// Bölümler: kabul ölçütü · köprü / içe alma · gönderim · fark raporu (SEBO aynası ↔ gönderilen yük) · açık sorunlar · son işler.
// Kapılar: sayfa muhasebe_sayfa_can('sebo_izleme') = sebo_izleme_can() (muhasebe.sebo_izleme.read) ·
//          fark açıkla / uzlaştır sebo_izleme_yaz_can() (muhasebe.sebo_izleme.edit). Hepsi VARSAYILAN KAPALI.
// SEBO'ya ve Firebird'e dokunmaz; göstergeler mevcut tablolardan okunur.
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/sebo_izleme_core.php';
$auth_user = require_login();
if (!muhasebe_sayfa_can('sebo_izleme')) { forbidden(); }   // = sebo_izleme_can()
header('Cache-Control: no-store');
$pdo = db();

render_header('SEBO İzleme');
echo '<link rel="stylesheet" href="assets/sebo_esleme.css?v=' . h(APP_SURUM) . '">';
echo '<div class="sebo-sayfa">';
render_flash();
echo '<div class="sebo-baslik"><h1>SEBO İzleme</h1><p class="muted">Palet fişi pilotunun kabul testi: köprü sağlığı, gönderim başarısı ve SEBO ile buradaki kayıtların farkı. '
    . 'SEBO her zaman esastır; fark otomatik düzeltilmez, incelenip açıklanır.</p></div>';

if (!sebo_kopru_hazir($pdo) || !sebo_gonderim_hazir($pdo) || !sebo_palet_hazir($pdo)) {
    echo '<div class="card"><h2>Kurulum gerekli</h2><p>SEBO köprüsü tabloları eksik. Yönetici: Şema Migrasyon › <b>SEBO Köprüsü</b> kartını çalıştırın.</p>'
        . (is_admin() ? '<p><a class="btn btn-primary" href="migrate.php#sebo-kopru">Şema Migrasyon › SEBO Köprüsü</a></p>' : '') . '</div></div>';
    render_footer();
    exit;
}

$yazCan = sebo_izleme_yaz_can();
$izHazir = sebo_izleme_hazir($pdo);
$gun = sebo_izleme_donem($_GET['gun'] ?? 7);
$g = sebo_izleme_gostergeler($pdo, $gun);
$csrf = '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
$tarih = static fn(?string $t): string => ($t ?? '') === '' ? '—' : date('d.m.Y H:i', (int)strtotime((string)$t));
$sayi = static fn(mixed $v): string => $v === null ? '—' : (string)$v;

if (!$izHazir) {
    echo '<div class="card sebo-uyari">Fark açıklama tablosu (Faz 4) kurulmamış: rapor görünür ama farklar açıklanamaz.'
        . (is_admin() ? ' <a href="migrate.php#sebo-kopru">Şema Migrasyon › SEBO Köprüsü</a> kartını yeniden çalıştırın.' : '') . '</div>';
}

// --- dönem seçici ---------------------------------------------------------------
echo '<form method="get" class="card sebo-suzgec"><label>Dönem <select name="gun" onchange="this.form.submit()">';
foreach (SEBO_IZLEME_DONEMLER as $d) echo '<option value="' . $d . '"' . ($d === $gun ? ' selected' : '') . '>Son ' . $d . ' gün</option>';
echo '</select></label><span class="muted">Gönderim sayıları bu dönemde kuyruğa alınan işlerdir; fark raporu ve sorunlar dönemden bağımsızdır.</span></form>';

// --- kabul ölçütü ---------------------------------------------------------------
$kabul = $g['kabul'];
echo '<div class="card sebo-kabul ' . ($kabul['karsilaniyor'] ? 'sebo-kabul-tamam' : 'sebo-kabul-eksik') . '">'
    . '<h2>Kabul ölçütü: ' . ($kabul['karsilaniyor'] ? '✓ karşılanıyor' : '✗ henüz karşılanmıyor') . '</h2>'
    . '<p>' . h($kabul['neden']) . '</p>'
    . '<p class="muted">Yol haritası: bir dönem boyunca fark raporu sıfır ya da tamamı açıklanmış kalmadan sonraki modülün canlı gönderimi açılmaz.</p></div>';

// --- köprü / içe alma -----------------------------------------------------------
$k = $g['kopru'];
$o = $g['okuma'];
$canliEt = ['cevrimici' => 'Çevrimiçi', 'gecikmeli' => 'Nabız gecikmeli', 'yok' => 'Hiç bağlanmadı'][$k['canli']] ?? $k['canli'];
echo '<div class="sebo-izleme-izgara">';
echo '<div class="card"><h2>Köprü ve içe alma</h2><dl class="sebo-dl">'
    . '<dt>Ajan</dt><dd><span class="sebo-rozet sebo-' . h($k['canli']) . '">' . h($canliEt) . '</span>' . ($k['calis'] ? '' : ' <span class="muted">(durdurulmuş)</span>')
    . ($k['ajan_surum'] !== '' ? ' · sürüm ' . h($k['ajan_surum']) : '') . '</dd>'
    . '<dt>Son nabız</dt><dd>' . h($tarih($k['son_nabiz'])) . ($k['nabiz_yas_sn'] !== null ? ' <span class="muted">(' . h(sebo_izleme_sure($k['nabiz_yas_sn'])) . ' önce)</span>' : '') . '</dd>'
    . '<dt>Bağlı veritabanı</dt><dd>' . h($k['ajan_db'] !== '' ? $k['ajan_db'] : '—') . '</dd>'
    . '<dt>Son palet okuması</dt><dd>' . h($tarih($o['son_damga'] ?? null)) . (isset($o['damga_yas_sn']) && $o['damga_yas_sn'] !== null ? ' <span class="muted">(' . h(sebo_izleme_sure($o['damga_yas_sn'])) . ' önce)</span>' : '') . '</dd>'
    . '<dt>Son tam okuma</dt><dd>' . h($tarih($o['son_tam'] ?? null)) . '</dd>'
    . '<dt>Ayna</dt><dd>' . (int)($o['aktif'] ?? 0) . ' fiş · SEBO\'da silinen ' . (int)($o['silinen'] ?? 0) . '</dd>'
    . '<dt>Dönemde</dt><dd>yeni ' . (int)($o['donem_yeni'] ?? 0) . ' · değişen ' . (int)($o['donem_degisen'] ?? 0) . '</dd>'
    . '<dt>Son okuma özeti</dt><dd class="muted">' . h((string)($o['ozet'] ?? '') !== '' ? (string)$o['ozet'] : '—') . '</dd>'
    . '<dt>Son hata</dt><dd>' . ($k['son_hata'] !== '' ? '<span class="sebo-eksik">' . h($k['son_hata']) . '</span> <span class="muted">' . h($tarih($k['son_hata_zaman'])) . '</span>' : '—') . '</dd>'
    . '</dl></div>';

// --- gönderim -------------------------------------------------------------------
$s = $g['gonderim'];
$id = $s['is_durum'];
echo '<div class="card"><h2>Gönderim (son ' . $gun . ' gün)</h2><dl class="sebo-dl">'
    . '<dt>Anahtar</dt><dd>' . ($s['acik'] ? '<span class="sebo-rozet sebo-cevrimici">AÇIK</span> hedef <b>' . h($s['hedef_db']) . '</b>' : '<span class="sebo-rozet sebo-yok">KAPALI</span>') . '</dd>'
    . '<dt>Pilot sınırı</dt><dd>' . ($s['gunluk_sinir'] > 0 ? 'günde en çok ' . $s['gunluk_sinir'] . ' · bugün ' . $s['bugun'] : 'sınırsız · bugün ' . $s['bugun']) . '</dd>'
    . '<dt>İş</dt><dd><b>' . $s['is_toplam'] . '</b> · başarılı ' . $id[SeboIsDurumu::BASARILI] . ' · kalıcı hata ' . $id[SeboIsDurumu::KALICI_HATA]
    . ' · belirsiz ' . $id[SeboIsDurumu::BELIRSIZ] . ' · bekleyen ' . ($id[SeboIsDurumu::KUYRUKTA] + $id[SeboIsDurumu::TEKRAR_DENE] + $id[SeboIsDurumu::CALISIYOR]) . ' · geri alınan ' . $id[SeboIsDurumu::IPTAL] . '</dd>'
    . '<dt>Başarı oranı</dt><dd>' . ($s['basari_orani'] !== null ? '%' . h(number_format((float)$s['basari_orani'], 1, ',', '')) : '—') . ' <span class="muted">(başarılı ÷ biten)</span></dd>'
    . '<dt>Tekrar deneme</dt><dd>' . $s['tekrarli'] . ' iş birden çok denendi · toplam deneme ' . $s['deneme_toplam'] . '</dd>'
    . '<dt>Ortalama süre</dt><dd>' . h(sebo_izleme_sure($s['ort_sure_sn'])) . ' <span class="muted">(kuyruk → eşitlendi)</span></dd>'
    . '<dt>Çakışma oranı</dt><dd>' . ($s['cakisma_orani'] !== null ? '%' . h(number_format((float)$s['cakisma_orani'], 1, ',', '')) : '—') . '</dd>'
    . '</dl><h3>Fiş durumları (tümü)</h3><p class="sebo-durum-ozet">';
foreach ($s['fis_durum'] as $d => $n) if ($n > 0) echo '<span class="sebo-rozet">' . h(sebo_gonderim_durum_etiket((string)$d)) . ': ' . (int)$n . '</span> ';
if (!array_filter($s['fis_durum'])) echo '<span class="muted">Henüz fiş yok.</span>';
echo '</p>' . (muhasebe_sayfa_can('sebo_gonderim') ? '<p><a href="sebo_gonderim.php">SEBO Gönderim →</a></p>' : '') . '</div>';
echo '</div>';

// --- fark raporu ----------------------------------------------------------------
$farklar = sebo_izleme_farklar($pdo);
$fk = $g['fark'];
echo '<div class="card"><h2>Fark raporu <small class="muted">' . $fk['toplam'] . ' fark · açıklanmamış ' . $fk['acik'] . ' · açıklanmış ' . $fk['aciklanmis'] . '</small></h2>'
    . '<p class="muted">SEBO\'ya gönderilen her fiş, ajanın SEBO\'dan okuduğu ayna ile gönderilen yük üzerinden karşılaştırılır (belge no, başlık alanları, her satırın kart REF\'leri, adet ve ağırlıklar). '
    . 'Yeni gönderilen fiş ' . (int)(SEBO_IZLEME_AYNA_BEKLEME_SN / 60) . ' dakika boyunca aynada beklenir.</p>';
if ($yazCan) {
    echo '<form method="post" action="sebo_izleme_kaydet.php" class="sebo-satir-form">' . $csrf . '<input type="hidden" name="islem" value="uzlastir"><input type="hidden" name="gun" value="' . $gun . '">'
        . '<button type="submit" class="btn">Durumları uzlaştır</button> <span class="muted">SEBO\'da silinen fiş → «SEBO\'da silindi»; yeniden görülüp eşit olan → «eşit». Alan farkında durum değişmez.</span></form>';
}
if (!$farklar) {
    echo '<p class="sebo-yerel">✓ Fark yok.</p>';
} else {
    echo '<div class="table-wrap"><table class="data-table sebo-tablo tablo-kart sebo-fark-tablo"><thead><tr><th class="sayi">#</th><th>Tarih</th><th>Parti No</th><th class="sayi">SEBO Belge No</th><th class="sayi">REF</th>'
        . '<th>Durum</th><th>Fark</th><th>Ayrıntı</th><th>Açıklama</th></tr></thead><tbody>';
    foreach ($farklar as $f) {
        $acik = $f['aciklama'] === null;
        echo '<tr class="' . ($acik ? 'sebo-fark-acik' : 'sebo-fark-aciklanmis') . '">'
            . '<td class="sayi">' . (muhasebe_sayfa_can('sebo_gonderim') ? '<a href="sebo_gonderim.php?' . h(http_build_query(['sekme' => 'form', 'id' => $f['fis_id']])) . '">' . $f['fis_id'] . '</a>' : $f['fis_id']) . '</td>'
            . '<td>' . h(date('d.m.Y', (int)strtotime($f['tarih']))) . '</td><td>' . h($f['parti_no']) . '</td>'
            . '<td class="sayi">' . h($sayi($f['sebo_belge_no'])) . '</td><td class="sayi"><code>' . $f['sebo_ref'] . '</code></td>'
            . '<td>' . h(sebo_gonderim_durum_etiket($f['durum'])) . '</td>'
            . '<td><span class="sebo-rozet ' . ($acik ? 'sebo-yok' : 'sebo-gecikmeli') . '">' . h(sebo_izleme_tur_etiket($f['tur'])) . '</span></td>'
            . '<td><ul class="sebo-fark-liste">';
        foreach ($f['farklar'] as $x) echo '<li>' . h($x) . '</li>';
        echo '</ul></td><td>';
        if (!$acik) {
            echo '<div>' . h((string)$f['aciklama']['aciklama']) . '</div><small class="muted">' . h($tarih((string)($f['aciklama']['updated_at'] ?: $f['aciklama']['created_at']))) . '</small>';
        }
        if ($yazCan && $izHazir) {
            echo '<form method="post" action="sebo_izleme_kaydet.php" class="sebo-aciklama-form">' . $csrf
                . '<input type="hidden" name="islem" value="aciklama"><input type="hidden" name="gun" value="' . $gun . '">'
                . '<input type="hidden" name="fis_id" value="' . $f['fis_id'] . '"><input type="hidden" name="imza" value="' . h($f['imza']) . '">'
                . '<input type="text" name="aciklama" maxlength="400" value="' . h($acik ? '' : (string)$f['aciklama']['aciklama']) . '" placeholder="Neden fark var?" aria-label="Fark açıklaması">'
                . '<button type="submit" class="btn btn-sm">' . ($acik ? 'Açıkla' : 'Güncelle') . '</button></form>';
        } elseif ($acik) {
            echo '<span class="muted">—</span>';
        }
        echo '</td></tr>';
    }
    echo '</tbody></table></div>';
}
echo '</div>';

// --- açık sorunlar ----------------------------------------------------------------
$sorunlar = sebo_izleme_sorunlar($pdo);
echo '<div class="card"><h2>Açık sorunlar <small class="muted">' . count($sorunlar) . '</small></h2>';
if (!$sorunlar) {
    echo '<p class="sebo-yerel">✓ İnceleme, çakışma ya da takılı gönderim yok.</p>';
} else {
    echo '<div class="table-wrap"><table class="data-table sebo-tablo tablo-kart"><thead><tr><th class="sayi">#</th><th>Tarih</th><th>Parti No</th><th>Durum</th><th>İş</th><th class="sayi">Deneme</th><th>Mesaj</th></tr></thead><tbody>';
    foreach ($sorunlar as $r) {
        echo '<tr><td class="sayi">' . (muhasebe_sayfa_can('sebo_gonderim') ? '<a href="sebo_gonderim.php?' . h(http_build_query(['sekme' => 'form', 'id' => $r['fis_id']])) . '">' . $r['fis_id'] . '</a>' : $r['fis_id']) . '</td>'
            . '<td>' . h(date('d.m.Y', (int)strtotime($r['tarih']))) . '</td><td>' . h($r['parti_no']) . '</td>'
            . '<td><span class="sebo-rozet sebo-yok">' . h(sebo_gonderim_durum_etiket($r['durum'])) . '</span></td>'
            . '<td>' . h((string)($r['is_durum'] ?? '—')) . '</td><td class="sayi">' . $r['deneme'] . '</td>'
            . '<td class="muted">' . h(mb_substr(trim($r['mesaj'] . ($r['hata'] !== '' && $r['hata'] !== $r['mesaj'] ? ' · ' . $r['hata'] : '')), 0, 200)) . '</td></tr>';
    }
    echo '</tbody></table></div>';
}
echo '</div>';

// --- son işler --------------------------------------------------------------------
$isler = sebo_izleme_son_isler($pdo);
echo '<div class="card"><h2>Son gönderim işleri <small class="muted">en yeni ' . SEBO_IZLEME_IS_LISTE . '</small></h2>';
if (!$isler) {
    echo '<p class="muted">Henüz gönderim işi yok.</p>';
} else {
    echo '<div class="table-wrap"><table class="data-table sebo-tablo tablo-kart"><thead><tr><th class="sayi">İş</th><th class="sayi">Fiş</th><th>Parti No</th><th>Durum</th><th class="sayi">Deneme</th>'
        . '<th class="sayi">Belge No</th><th class="sayi">REF</th><th>Kuyruk</th><th>Son değişiklik</th><th>Hata</th></tr></thead><tbody>';
    foreach ($isler as $j) {
        echo '<tr><td class="sayi">' . (int)$j['id'] . '</td><td class="sayi">' . (int)$j['yerel_id'] . '</td><td>' . h((string)($j['parti_no'] ?? '')) . '</td>'
            . '<td>' . h((string)$j['durum']) . '</td><td class="sayi">' . (int)$j['deneme'] . '</td>'
            . '<td class="sayi">' . h((string)($j['sebo_belge_no'] ?? '—')) . '</td><td class="sayi">' . h((string)($j['sebo_ref'] ?? '—')) . '</td>'
            . '<td>' . h($tarih((string)$j['olusturma'])) . '</td><td>' . h($tarih((string)$j['guncelleme'])) . '</td>'
            . '<td class="muted">' . h(mb_substr(trim((string)($j['hata_kategori'] ?? '') . ' ' . (string)($j['hata_ozet'] ?? '')), 0, 160)) . '</td></tr>';
    }
    echo '</tbody></table></div>';
}
echo '</div>';
echo '</div>';
render_footer();
