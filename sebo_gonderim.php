<?php
// =========================================================
// sebo_gonderim.php — SEBO Gönderim (Faz 3). YALNIZ GET; yazmalar sebo_gonderim_kaydet.php'de.
//   ?sekme=liste&durum=        yerel taslaklar + SEBO durumu (en yeniden)
//   ?sekme=form[&id=N]         yeni taslak / taslak düzelt (gönderim sürecindeki fiş salt okunur) + "Gönderime hazırlık" denetimi
//   ?sekme=yukleme / yukleme_form[&id=N]  araç yükleme taslakları (SEBO'daki palet fişlerinden; config/sebo_yukleme_gonderim_ui.php) — tablolar kuruluysa
//   ?sekme=ayar                gönderim anahtarı, hedef veritabanı, USER_ACT, belge no kapsamı (YALNIZ yönetici)
// Taslak bizim kartlarla (cari, stok, palet/ambalaj stok kartı, depo) yazılır; SEBO'ya giderken birincil SEBO eşlemesine çevrilir.
// SEBO'ya yazmayı köprü ajanı yapar (sitede Firebird yok); gönderim anahtarı VARSAYILAN KAPALI.
// Kapılar: sayfa muhasebe_sayfa_can('sebo_gonderim') = sebo_gonderim_can() (muhasebe.sebo_gonderim.read) · taslak sebo_gonderim_islem_can(create|edit|delete) ·
//          gönder sebo_gonderim_gonder_can() (ui.sebo.gonder) · araç yükleme gönder sebo_yukleme_gonder_can() (ui.sebo.yukleme_gonder) · ayar sebo_gonderim_ayar_can() (yönetici). Hepsi VARSAYILAN KAPALI.
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/sebo_kopru_core.php';
require_once __DIR__ . '/config/sebo_yukleme_gonderim_ui.php';
$auth_user = require_login();
if (!muhasebe_sayfa_can('sebo_gonderim')) { forbidden(); }   // = sebo_gonderim_can()
header('Cache-Control: no-store');
$pdo = db();
$uid = (int)($auth_user['id'] ?? 0);

render_header('SEBO Gönderim');
echo '<link rel="stylesheet" href="assets/sebo_esleme.css?v=' . h(APP_SURUM) . '">';
echo '<div class="sebo-sayfa">';
render_flash();
echo '<div class="sebo-baslik"><h1>SEBO Gönderim</h1><p class="muted">Burada hazırlanan palet fişleri, yetkili kullanıcı onaylayınca köprü ajanı ile SEBO\'ya yazılır. SEBO her zaman esastır; gönderilen kayıt SEBO\'dan tekrar okunarak doğrulanır.</p></div>';

if (!sebo_kopru_hazir($pdo) || !sebo_gonderim_hazir($pdo)) {
    echo '<div class="card"><h2>Kurulum gerekli</h2><p>SEBO gönderim tabloları kurulmamış. Yönetici: Şema Migrasyon › <b>SEBO Köprüsü</b> kartını çalıştırın (gönderim anahtarı kapalı başlar).</p>'
        . (is_admin() ? '<p><a class="btn btn-primary" href="migrate.php#sebo-kopru">Şema Migrasyon › SEBO Köprüsü</a></p>' : '') . '</div></div>';
    render_footer();
    exit;
}

$ayarCan = sebo_gonderim_ayar_can();
$gonderCan = sebo_gonderim_gonder_can();
$yukHazir = sebo_yukleme_gonderim_hazir($pdo);
$sekmeler = ['liste' => 'Fişler', 'form' => 'Yeni / Düzelt'] + ($yukHazir ? ['yukleme' => 'Araç yüklemeleri', 'yukleme_form' => 'Yükleme taslağı'] : []) + ($ayarCan ? ['ayar' => 'Ayarlar'] : []);
$sekme = isset($sekmeler[(string)($_GET['sekme'] ?? '')]) ? (string)$_GET['sekme'] : 'liste';
$url = static fn(array $p): string => 'sebo_gonderim.php?' . http_build_query($p);
$csrf = '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
$tarih = static fn(?string $t): string => ($t ?? '') === '' ? '—' : date('d.m.Y H:i', (int)strtotime((string)$t));
$kg = static fn(mixed $v): string => $v === null || $v === '' ? '' : number_format((float)$v, 0, ',', '');

// --- durum şeridi --------------------------------------------------------------
$ayar = sebo_gonderim_ayar($pdo);
$acik = $ayar['acik'] === '1' && $ayar['hedef_db'] !== '';
$kopru = sebo_kopru_satir($pdo) ?? [];
$canli = sebo_kopru_ajan_canli($kopru);
$ajanDb = sebo_gonderim_ajan_db($pdo);
$dbAyni = $ayar['hedef_db'] !== '' && sebo_gonderim_db_ayni($ajanDb, $ayar['hedef_db']);
$seboKullanici = sebo_gonderim_kullanici($pdo, $uid);
echo '<div class="card sebo-palet-durum">'
    . '<span>Gönderim: ' . ($acik ? '<span class="sebo-rozet sebo-cevrimici">AÇIK</span>' : '<span class="sebo-rozet sebo-yok">KAPALI</span>') . '</span>'
    . ($yukHazir ? '<span>Araç yükleme: ' . ($ayar['yukleme_acik'] === '1' && $ayar['hedef_db'] !== '' ? '<span class="sebo-rozet sebo-cevrimici">AÇIK</span>' : '<span class="sebo-rozet sebo-yok">KAPALI</span>') . '</span>' : '')
    . (sebo_duzeltme_hazir($pdo) ? '<span>Kayıt düzeltme: ' . ($ayar['duzeltme_acik'] === '1' && $ayar['hedef_db'] !== '' ? '<span class="sebo-rozet sebo-cevrimici">AÇIK</span>' : '<span class="sebo-rozet sebo-yok">KAPALI</span>') . '</span>' : '')
    . '<span>Hedef veritabanı: <b>' . h($ayar['hedef_db'] !== '' ? $ayar['hedef_db'] : '—') . '</b></span>'
    . '<span>Ajan: <span class="sebo-rozet sebo-' . h($canli) . '">' . h(['cevrimici' => 'Çevrimiçi', 'gecikmeli' => 'Nabız gecikmeli', 'yok' => 'Hiç bağlanmadı'][$canli]) . '</span>'
    . ($ajanDb !== '' ? ' · bağlı: <b>' . h($ajanDb) . '</b> ' . ($ayar['hedef_db'] === '' ? '' : ($dbAyni ? '✓' : '<span class="sebo-eksik">✗ hedefle aynı değil</span>')) : '') . '</span>'
    . '<span>SEBO kullanıcınız: ' . ($seboKullanici !== null ? '<b>' . h($seboKullanici) . '</b>' : '<span class="sebo-eksik">eşlenmemiş</span>') . '</span>'
    . (muhasebe_sayfa_can('sebo_esleme') ? '<a href="sebo_esleme.php">SEBO Eşleme →</a>' : '') . '</div>';
if (!$acik) echo '<div class="card sebo-uyari">Gönderim kapalı: taslak hazırlanabilir, SEBO\'ya hiçbir şey gönderilmez.' . ($ayarCan ? ' Açmak için <a href="' . h($url(['sekme' => 'ayar'])) . '">Ayarlar</a>.' : '') . '</div>';

echo '<nav class="sebo-sekmeler" aria-label="SEBO Gönderim sekmeleri">';
foreach ($sekmeler as $k => $et) {
    echo '<a href="' . h($url(['sekme' => $k])) . '"' . ($k === $sekme ? ' class="aktif" aria-current="page"' : '') . '>' . h($et) . '</a>';
}
echo '</nav>';

$rozet = static function (string $d): string {
    $sinif = match ($d) {
        SeboKayitDurumu::ESITLENDI => 'sebo-cevrimici',
        SeboKayitDurumu::GONDERIM_HATASI, SeboKayitDurumu::INCELEME_GEREKLI, SeboKayitDurumu::CAKISMA => 'sebo-yok',
        SeboKayitDurumu::GONDERIM_BEKLIYOR, SeboKayitDurumu::GONDERILIYOR, SeboKayitDurumu::DOGRULANIYOR => 'sebo-gecikmeli',
        default => '',
    };
    return '<span class="sebo-rozet ' . $sinif . '">' . h(sebo_gonderim_durum_etiket($d)) . '</span>';
};
$islemForm = static function (string $islem, int $id, string $etiket, string $sinif, string $onay = '') use ($csrf): string {
    return '<form method="post" action="sebo_gonderim_kaydet.php" class="sebo-satir-form"' . ($onay !== '' ? ' onsubmit="return confirm(' . h(json_encode($onay, JSON_UNESCAPED_UNICODE)) . ')"' : '') . '>'
        . $csrf . '<input type="hidden" name="islem" value="' . h($islem) . '"><input type="hidden" name="id" value="' . $id . '">'
        . '<button type="submit" class="' . h($sinif) . '">' . h($etiket) . '</button></form>';
};
$gonderOnay = 'Bu fiş köprü ajanı ile SEBO veritabanına (' . $ayar['hedef_db'] . ') YAZILACAK. SEBO yeni belge numarası verecek. Devam?';

if ($sekme === 'ayar' && $ayarCan) {
    // --- Ayarlar (yalnız yönetici) ---------------------------------------------
    sebo_oto_cekirdekleri_yukle();
    $kasaAyar = '';
    if (sebo_kf_hazir($pdo)) {   // v719
        $ks = sebo_kasa_secenekler($pdo)['kasa'];
        $esli = sebo_kf_esleme($pdo);
        $bizde = array_filter(kasa_kart_listesi($pdo)['satirlar'], static fn(array $k): bool => $k['para_birimi'] === 'TRY' && ((int)$k['aktif'] === 1 || in_array((int)$k['id'], $esli, true)));
        $kasaAyar = '<label><input type="checkbox" name="kasa_oto" value="1"' . ($ayar['kasa_oto'] === '1' ? ' checked' : '') . '> <b>Kasa Fişleri iki yönlü eşitlensin</b> <small class="muted">(SEBO\'daki tahsil ve tediyeler bizim Kasa Fişleri\'nde açılır, bizde kaydedilen ve iptal edilen fiş SEBO\'ya işlenir; virman ve açılış eşitlenmez; köprü ' . SEBO_STOK_FIS['kasa']['ajan'] . '. Düzeltme de açık olmalı; gelir ve gider için Kasa Tanımları\'nda kalemin carisi seçilmeli; kullanıcıda «Kasa fişini SEBO\'ya yaz» izni ve SEBO karşılığı gerekir)</small></label>'
            . '<label>Kasa eşitleme başlangıcı <input type="date" name="kasa_bas" value="' . h($ayar['kasa_bas']) . '"> <small class="muted">Bu tarihten önceki fişler eşitlenmez. SEBO\'dan gelen her fiş cariye de işlenir: Logo\'dan aktarılmış cari hareketlerinin kapsadığı günleri seçerseniz bakiye iki kez işlenir.</small></label>';
        foreach ($ks as $ref => $kad) {
            $kasaAyar .= '<label>SEBO kasası: ' . h($kad) . ' <select name="kasa_esleme[' . (int)$ref . ']"><option value="">Eşitlenmesin</option>';
            foreach ($bizde as $k) $kasaAyar .= '<option value="' . (int)$k['id'] . '"' . (($esli[(int)$ref] ?? 0) === (int)$k['id'] ? ' selected' : '') . '>' . h($k['ad'] . ' (' . $k['kod'] . ')') . '</option>';
            $kasaAyar .= '</select></label>';
        }
        if (!$ks) $kasaAyar .= '<p class="muted">SEBO kasaları köprü ilk kasa fişlerini okuyunca burada listelenir.</p>';
        if ($tipler = sebo_kf_tipler($pdo)) {
            $kasaAyar .= '<label>SEBO kasa hareket tipi (varsayılan) <select name="kasa_tip">';
            foreach ($tipler as $ref => $tad) $kasaAyar .= '<option value="' . (int)$ref . '"' . ((int)$ayar['kasa_tip'] === (int)$ref ? ' selected' : '') . '>' . h($tad) . '</option>';
            $kasaAyar .= '</select></label>';
        }
    }
    $cariAyar = '';
    foreach (['dovizli' => ['Cari Fişler (dövizli)', 'SEBO\'daki dövizli cari fişler bizim Cari Fişler\'de açılır, bizde kaydedilen ve iptal edilen tahsilat / ödeme (TL dahil; kasadan geçen parayı ayrıca Kasa Fişi olarak da girmeyin, cariye iki kez işlenir) SEBO\'ya işlenir', 'Dövizli cari fiş'],
              'dekont' => ['Cari Dekontlar', 'SEBO\'daki cari dekontlar bizim Cari Dekontlar\'ında açılır, bizde kaydedilen ve iptal edilen dekont ve virman SEBO\'ya işlenir', 'Cari dekont'],
              'alis_fatura' => ['Alış Faturaları', 'SEBO\'daki alış faturaları bizim Alış Faturaları\'nda açılır, bizde kaydedilen ve iptal edilen fatura SEBO\'ya işlenir; yalnız TL ve kağıt fatura, iade eşitlenmez', 'Alış faturası'],
              'satis_fatura' => ['Satış Faturaları', 'SEBO\'daki satış faturaları bizim Satış Faturaları\'nda açılır, bizde kaydedilen ve iptal edilen fatura SEBO\'ya işlenir; yalnız TL ve kağıt fatura, iade eşitlenmez', 'Satış faturası']] as $m => [$baslik, $anlatim, $kisa]) {
        if (!sebo_duzeltme_hazir($pdo) || !stok_giris_sebo_bag_hazir($pdo, true, SEBO_STOK_FIS[$m]['bag'])) continue;
        $cariAyar .= '<label><input type="checkbox" name="' . $m . '_oto" value="1"' . ($ayar[$m . '_oto'] === '1' ? ' checked' : '') . '> <b>' . $baslik . ' iki yönlü eşitlensin</b> <small class="muted">(' . $anlatim . '; köprü ' . SEBO_STOK_FIS[$m]['ajan'] . '. Düzeltme de açık olmalı; kullanıcıda «' . $kisa . ' SEBO\'ya yaz» izni ve SEBO karşılığı gerekir)</small></label>'
            . '<label>' . $kisa . ' eşitleme başlangıcı <input type="date" name="' . $m . '_bas" value="' . h($ayar[$m . '_bas']) . '"> <small class="muted">Bu tarihten önceki fişler eşitlenmez. SEBO\'dan gelen her fiş cariye işlenir: Logo\'dan aktarılmış cari hareketlerinin kapsadığı günleri seçerseniz bakiye iki kez işlenir.</small></label>';
    }
    if (sebo_duzeltme_hazir($pdo)) {
        $cariAyar .= '<label><input type="checkbox" name="ihracat_fatura_oto" value="1"' . ($ayar['ihracat_fatura_oto'] === '1' ? ' checked' : '') . '> <b>İhracat faturası SEBO\'ya yazılabilsin</b> <small class="muted">(İhracat ve Maliyet\'te kaydedilen fatura kendiliğinden yazılır, düzeltme ve iptal de; köprü 1.26.0. Düzeltme de açık olmalı; kullanıcıda «İhracat faturasını SEBO\'ya yaz» izni ve SEBO karşılığı gerekir)</small></label>';
    }
    if (stok_giris_sebo_bag_hazir($pdo, true, 'sebo_cek_bag')) {
        $cariAyar .= '<label><input type="checkbox" name="cek_oto" value="1"' . ($ayar['cek_oto'] === '1' ? ' checked' : '') . '> <b>SEBO çekleri bizim Çek ekranında açılsın</b> <small class="muted">(giriş, çıkış, ciro ve iptal SEBO\'dan bize gelir; SEBO\'ya yazma açıksa bizde girilen çek, ciro ve iptal de SEBO\'ya gider)</small></label>'
            . '<label>Çeklerin cariye işleneceği ilk tarih <input type="date" name="cek_bas" value="' . h($ayar['cek_bas']) . '"> <small class="muted">Daha eski çekler de listeye alınır ama cariye yazılmaz (bakiyede zaten vardır).</small></label>';
    }
    echo '<form method="post" action="sebo_gonderim_kaydet.php" class="card"><h2>Gönderim ayarları</h2>' . $csrf . '<input type="hidden" name="islem" value="ayar">'
        . '<p class="muted">Gönderim yalnız (1) anahtar AÇIK, (2) hedef veritabanı adı dolu ve (3) köprü ajanının bağlı olduğu Firebird dosyasının adı hedefle AYNI ise çalışır. Test günü hedefi test kopyasının adı yapın; canlı veritabanına yanlışlıkla yazılmaz.</p>'
        . '<div class="sebo-form-izgara">'
        . '<label><input type="checkbox" name="acik" value="1"' . ($ayar['acik'] === '1' ? ' checked' : '') . '> <b>SEBO\'ya gönderim açık</b> <small class="muted">(palet fişi)</small></label>'
        . (sebo_py_hazir($pdo) ? '<label><input type="checkbox" name="palet_oto" value="1"' . ($ayar['palet_oto'] === '1' ? ' checked' : '') . '> <b>Palet Fişleri\'nde eklenen ve çoğaltılan fiş SEBO\'ya kendiliğinden yazılsın</b> <small class="muted">(gönderim ve düzeltme de açık olmalı; kullanıcıda «SEBO\'ya gönder» izni ve SEBO karşılığı gerekir)</small></label>' : '')
        . ($yukHazir ? '<label><input type="checkbox" name="yukleme_acik" value="1"' . ($ayar['yukleme_acik'] === '1' ? ' checked' : '') . '> <b>Araç yükleme gönderimi açık</b> <small class="muted">(palet pilotu kabul edildikten sonra)</small></label>' : '')
        . (sebo_yn_hazir($pdo) ? '<label><input type="checkbox" name="yukleme_oto" value="1"' . ($ayar['yukleme_oto'] === '1' ? ' checked' : '') . '> <b>Yükleme Planları\'nda açılan araç yükleme fişi SEBO\'ya kendiliğinden yazılsın</b> <small class="muted">(araç yükleme gönderimi ve düzeltme de açık olmalı; kullanıcıda «Araç yüklemesini SEBO\'ya gönder» izni ve SEBO karşılığı gerekir)</small></label>' : '')
        . (sebo_duzeltme_hazir($pdo) ? '<label><input type="checkbox" name="duzeltme_acik" value="1"' . ($ayar['duzeltme_acik'] === '1' ? ' checked' : '') . '> <b>SEBO kayıtlarını buradan düzeltme açık</b> <small class="muted">(araç yüklemesi: Kayıt Düzenle\'de kaydedilen değişiklik, köprü 1.16.0 · palet fişi: Palet Fişleri\'nde Düzelt ve Sil, köprü 1.17.0; SEBO\'ya kendiliğinden yazılır)</small></label>' : '')
        . (sebo_duzeltme_hazir($pdo) ? '<label><input type="checkbox" name="kart_oto" value="1"' . ($ayar['kart_oto'] === '1' ? ' checked' : '') . '> <b>Cari ve stok kartları iki yönlü eşitlensin</b> <small class="muted">(bizde açılan ve değişen kart SEBO\'ya, SEBO\'da değişen kart bize işlenir; köprü 1.19.0. Düzeltme de açık olmalı; kullanıcıda «Cari ve stok kartlarını SEBO\'ya yaz» izni ve SEBO karşılığı gerekir)</small></label>' : '')
        . (sebo_duzeltme_hazir($pdo) && stok_giris_sebo_bag_hazir($pdo)
            ? '<label><input type="checkbox" name="stok_giris_oto" value="1"' . ($ayar['stok_giris_oto'] === '1' ? ' checked' : '') . '> <b>Stok Giriş Fişleri iki yönlü eşitlensin</b> <small class="muted">(SEBO\'daki fişler bizim Stok Giriş Fişleri\'nde açılır, bizde kaydedilen ve iptal edilen fiş SEBO\'ya işlenir; köprü ' . SEBO_STOK_FIS['stok_giris']['ajan'] . '. Düzeltme de açık olmalı; kullanıcıda «Stok giriş fişini SEBO\'ya yaz» izni ve SEBO karşılığı gerekir)</small></label>'
                . '<label>Stok giriş eşitleme başlangıcı <input type="date" name="stok_giris_bas" value="' . h($ayar['stok_giris_bas']) . '"> <small class="muted">Bu tarihten önceki fişler eşitlenmez. SEBO\'dan gelen her fiş cariye alacak yazar: Logo\'dan aktarılmış cari hareketlerinin kapsadığı günleri seçerseniz bakiye iki kez işlenir.</small></label>' : '')
        . (sebo_duzeltme_hazir($pdo) && stok_giris_sebo_bag_hazir($pdo, true, 'sebo_transfer_bag')
            ? '<label><input type="checkbox" name="transfer_oto" value="1"' . ($ayar['transfer_oto'] === '1' ? ' checked' : '') . '> <b>Transfer Fişleri iki yönlü eşitlensin</b> <small class="muted">(SEBO\'daki transferler bizim Transfer Fişleri\'nde açılır, bizde kaydedilen ve iptal edilen fiş SEBO\'ya işlenir; köprü ' . SEBO_STOK_FIS['transfer']['ajan'] . '. Düzeltme de açık olmalı; depolar SEBO Eşleme\'de eşlenmeli; kullanıcıda «Transfer fişini SEBO\'ya yaz» izni ve SEBO karşılığı gerekir)</small></label>'
                . '<label>Transfer eşitleme başlangıcı <input type="date" name="transfer_bas" value="' . h($ayar['transfer_bas']) . '"> <small class="muted">Bu tarihten önceki transferler eşitlenmez.</small></label>' : '')
        . $kasaAyar
        . $cariAyar
        . '<label>Hedef veritabanı (dosya adı) <input type="text" name="hedef_db" value="' . h($ayar['hedef_db']) . '" maxlength="80" placeholder="ASYAFRESH_TEST.FDB" data-buyuk-harf="hayir" autocomplete="off"></label>'
        . '<label>Ekleme kaydı USER_ACT <select name="user_act" data-buyuk-harf="hayir">';
    foreach (SEBO_YAZMA_USER_ACT_IZINLI as $ua) echo '<option value="' . h($ua) . '"' . ($ua === $ayar['user_act'] ? ' selected' : '') . '>' . h($ua) . '</option>';
    echo '</select></label><label>Belge no <select name="belge_kapsam">'
        . '<option value="sube"' . ($ayar['belge_kapsam'] === 'sube' ? ' selected' : '') . '>Şubenin SEBO sayacından</option>'
        . '<option value="tum"' . ($ayar['belge_kapsam'] === 'tum' ? ' selected' : '') . '>Tüm fişlerin en büyüğünden sonra</option></select></label>'
        . '<label>Pilot: günlük en çok gönderim <input type="number" name="gunluk_sinir" min="0" max="1000" step="1" value="' . h($ayar['gunluk_sinir']) . '" data-buyuk-harf="hayir"> <small class="muted">0 = sınırsız; palet fişi ve araç yükleme ayrı sayılır · bugün ' . sebo_gonderim_bugun_sayisi($pdo) . ($yukHazir ? ' / ' . sebo_gonderim_bugun_sayisi($pdo, SEBO_GONDERIM_MODUL_YUKLEME) : '') . '</small></label>'
        . '</div><p class="muted">Ajanın şu an bildirdiği veritabanı: <b>' . h($ajanDb !== '' ? $ajanDb : '(henüz bildirmedi)') . '</b>. SEBO\'ya yazmak için köprü programı ' . h(SEBO_GONDERIM_ASGARI_AJAN) . ' ya da üstü olmalı' . (sebo_gonderim_ajan_eski($pdo) ? '; <b>bağlı olan daha eski, güncelleyin</b>' : '') . '.</p>'
        . '<button class="btn btn-primary" type="submit">Kaydet</button></form>';
} elseif ($sekme === 'yukleme' || $sekme === 'yukleme_form') {
    // --- Araç yüklemeleri (config/sebo_yukleme_gonderim_ui.php) ---------------------
    $c = ['url' => $url, 'csrf' => $csrf, 'rozet' => $rozet, 'islemForm' => $islemForm, 'tarih' => $tarih, 'kg' => $kg, 'ayar' => $ayar, 'uid' => $uid];
    if ($sekme === 'yukleme') sebo_yukleme_liste_ciz($pdo, $c); else sebo_yukleme_form_ciz($pdo, $c);
} elseif ($sekme === 'form') {
    // --- Yeni / düzelt ------------------------------------------------------------
    $id = (int)($_GET['id'] ?? 0);
    $kayit = $id > 0 ? sebo_gonderim_fis_getir($pdo, $id) : null;
    if ($id > 0 && $kayit === null) {
        echo '<div class="card"><p>Fiş bulunamadı.</p></div></div>';
        render_footer();
        exit;
    }
    $f = $kayit['fis'] ?? ['tarih' => date('Y-m-d'), 'parti_no' => '', 'cari_id' => null, 'palet_id' => null, 'plt_dara' => null, 'sube_id' => null, 'aciklama' => '', 'aciklama2' => '', 'durum' => SeboKayitDurumu::YEREL_TASLAK, 'sebo_ref' => null];
    $satirlar = $kayit['satirlar'] ?? [];
    app_session_start();
    $geri = $_SESSION['sebo_gonderim_girdi'] ?? null;
    unset($_SESSION['sebo_gonderim_girdi']);
    if (is_array($geri) && (int)($geri['id'] ?? -1) === $id && is_array($geri['g'] ?? null)) {
        // Önceki kayıt denemesi doğrulamadan geçemedi: kullanıcının yazdıkları geri gelir (kaydedilmedi).
        foreach (['tarih', 'parti_no', 'cari_id', 'palet_id', 'plt_dara', 'sube_id', 'aciklama', 'aciklama2'] as $__k) {
            if (isset($geri['g'][$__k]) && is_string($geri['g'][$__k])) $f[$__k] = $geri['g'][$__k] === '' && str_ends_with($__k, '_id') ? null : $geri['g'][$__k];
        }
        $satirlar = [];
        foreach ((array)($geri['g']['satir'] ?? []) as $__s) if (is_array($__s)) $satirlar[] = array_map(static fn($v) => is_string($v) && $v !== '' ? $v : null, $__s);
    }
    $duzenlenir = $kayit === null ? sebo_gonderim_islem_can('create') : (sebo_gonderim_islem_can('edit') && sebo_gonderim_duzenlenebilir($f));
    $sec = [];
    foreach (['cari', 'stok', 'ambalaj', 'palet', 'sube'] as $t) $sec[$t] = sebo_gonderim_secenekler($pdo, $t);
    if ($kayit === null && $f['sube_id'] === null) {
        // varsayılan şube: aktif deponun eşlenmiş karşılığı (varsa)
        $aktif = function_exists('active_depot') ? (string)active_depot() : '';
        foreach ($sec['sube'] as $s) if ($aktif !== '' && sebo_fold($s['ad']) === sebo_fold($aktif)) $f['sube_id'] = $s['yerel_id'];
    }
    $secim = static function (string $ad, array $liste, mixed $secili, bool $kapali, string $bos = 'Seçin…') : string {
        $o = '<select name="' . h($ad) . '"' . ($kapali ? ' disabled' : '') . '><option value="">' . h($bos) . '</option>';
        $var = false;
        foreach ($liste as $s) {
            $sel = (int)$secili === $s['yerel_id'];
            $var = $var || $sel;
            $o .= '<option value="' . $s['yerel_id'] . '"' . ($sel ? ' selected' : '') . ($s['agirlik'] !== null ? ' data-agirlik="' . h((string)(float)$s['agirlik']) . '"' : '')
                . '>' . h($s['ad'] . ' — SEBO: ' . $s['sebo_ad'] . ($s['pasif'] ? ' (pasif)' : '')) . '</option>';
        }
        if ($secili !== null && $secili !== '' && !$var) $o .= '<option value="' . (int)$secili . '" selected>#' . (int)$secili . ' (SEBO eşlemesi yok)</option>';
        return $o . '</select>';
    };
    $bosTur = array_keys(array_filter($sec, static fn(array $l): bool => !$l));
    if ($bosTur && $duzenlenir) {
        $ad = array_map(static fn(string $t): string => sebo_kart_turleri()[$t][0], $bosTur);
        echo '<div class="card sebo-uyari">Şu türlerde birincil SEBO eşlemesi olan kart yok: <b>' . h(implode(', ', $ad)) . '</b>. Önce SEBO Eşleme ekranından eşleyin; yalnız eşlenmiş kartlar seçilebilir.</div>';
    }
    $k = !$duzenlenir;
    // Salt okunur görünümde (yetki yok / fiş gönderim sürecinde) POST formu HİÇ çizilmez.
    echo ($k ? '<div class="card sebo-gonderim-form">'
            : '<form method="post" action="sebo_gonderim_kaydet.php" class="card sebo-gonderim-form" id="seboGonderimForm">' . $csrf
              . '<input type="hidden" name="islem" value="kaydet"><input type="hidden" name="id" value="' . (int)$id . '">')
        . '<h2>' . ($kayit === null ? 'Yeni palet fişi (taslak)' : 'Palet fişi taslağı #' . (int)$id . ' ' . $rozet((string)$f['durum'])) . '</h2>'
        . '<div class="sebo-form-izgara">'
        . '<label>Tarih <input type="date" name="tarih" value="' . h((string)$f['tarih']) . '" required' . ($k ? ' disabled' : '') . '></label>'
        . '<label>Parti no <input type="text" name="parti_no" value="' . h((string)$f['parti_no']) . '" maxlength="20" required' . ($k ? ' disabled' : '') . '></label>'
        . '<label>Müşteri ' . $secim('cari_id', $sec['cari'], $f['cari_id'], $k) . '</label>'
        . '<label>Palet ' . $secim('palet_id', $sec['palet'], $f['palet_id'], $k) . '</label>'
        . '<label>Palet darası (kg) <input type="text" name="plt_dara" inputmode="decimal" value="' . h($f['plt_dara'] !== null ? rtrim(rtrim((string)$f['plt_dara'], '0'), '.') : '') . '" data-buyuk-harf="hayir"' . ($k ? ' disabled' : '') . '></label>'
        . '<label>Şube ' . $secim('sube_id', $sec['sube'], $f['sube_id'], $k) . '</label>'
        . '<label class="sebo-genis">Açıklama <input type="text" name="aciklama" value="' . h((string)$f['aciklama']) . '" maxlength="80"' . ($k ? ' disabled' : '') . '></label>'
        . '<label class="sebo-genis">Açıklama 2 <input type="text" name="aciklama2" value="' . h((string)$f['aciklama2']) . '" maxlength="80"' . ($k ? ' disabled' : '') . '></label>'
        . '</div>';
    echo '<div class="table-wrap"><table class="data-table sebo-tablo tablo-kart sebo-gonderim-satirlar"><thead><tr><th>#</th><th>Müstahsil</th><th>Ürün</th><th>Ambalaj</th>'
        . '<th class="sayi">Amb. dara</th><th class="sayi">Adet</th><th class="sayi">Daralı</th><th class="sayi">Dara</th><th class="sayi">Safi</th><th></th></tr></thead><tbody id="seboSatirlar">';
    $satirHtml = static function (string $n, array $s) use ($secim, $sec, $k): string {
        $sayi = static fn(mixed $v): string => $v === null || $v === '' ? '' : rtrim(rtrim((string)$v, '0'), '.');
        $inp = static fn(string $ad, mixed $v, string $sinif = '') => '<input type="text" inputmode="decimal" name="satir[' . $n . '][' . $ad . ']" value="' . h($sayi($v)) . '" class="' . $sinif . '" data-buyuk-harf="hayir"' . ($k ? ' disabled' : '') . '>';
        return '<tr class="sebo-satir"><td class="sebo-sira"></td>'
            . '<td>' . $secim("satir[$n][mustahsil_id]", $sec['cari'], $s['mustahsil_id'] ?? null, $k) . '</td>'
            . '<td>' . $secim("satir[$n][stok_id]", $sec['stok'], $s['stok_id'] ?? null, $k) . '</td>'
            . '<td>' . $secim("satir[$n][ambalaj_id]", $sec['ambalaj'], $s['ambalaj_id'] ?? null, $k) . '</td>'
            . '<td class="sayi">' . $inp('amb_dara', $s['amb_dara'] ?? null, 'sg-amb') . '</td>'
            . '<td class="sayi">' . $inp('adet', $s['adet'] ?? null, 'sg-adet') . '</td>'
            . '<td class="sayi">' . $inp('darali', $s['darali'] ?? null, 'sg-darali') . '</td>'
            . '<td class="sayi">' . $inp('dara', $s['dara'] ?? null, 'sg-dara') . '</td>'
            . '<td class="sayi"><output class="sg-safi">' . h($sayi($s['safi'] ?? null)) . '</output></td>'
            . '<td>' . ($k ? '' : '<button type="button" class="btn btn-sm btn-danger sg-sil" aria-label="Satırı sil">×</button>') . '</td></tr>';
    };
    foreach ($satirlar ?: ($k ? [] : [[]]) as $i => $s) echo $satirHtml((string)$i, $s);
    echo '</tbody></table></div>';
    if (!$k) {
        echo '<template id="seboSatirSablon">' . $satirHtml('__N__', []) . '</template>'
            . '<p class="sebo-dugmeler"><button type="button" class="btn" id="seboSatirEkle">+ Satır</button>'
            . '<span class="muted">Dara önerisi = adet × ambalaj darası (ilk satıra palet darası eklenir); değiştirilebilir. Safi = daralı − dara.</span></p>'
            . '<p class="sebo-dugmeler"><button class="btn btn-primary" type="submit">Taslağı kaydet</button></p>';
    }
    echo $k ? '</div>' : '</form>';
    if ($kayit !== null) {
        // --- Gönderime hazırlık + işlemler ---
        $hz = sebo_gonderim_hazirla($pdo, $kayit, $uid, $ayar);
        $is = sebo_gonderim_son_is($pdo, $f['son_is_id'] !== null ? (int)$f['son_is_id'] : null);
        echo '<div class="card"><h2>SEBO durumu</h2><dl class="sebo-dl">'
            . '<dt>Durum</dt><dd>' . $rozet((string)$f['durum']) . '</dd>'
            . '<dt>SEBO belge no / REF</dt><dd>' . ($f['sebo_belge_no'] !== null ? '<b>' . (int)$f['sebo_belge_no'] . '</b>' : '—') . ' / ' . ($f['sebo_ref'] !== null ? '<code>' . (int)$f['sebo_ref'] . '</code>' : '—') . '</dd>'
            . '<dt>Son gönderim</dt><dd>' . h($tarih($f['gonderim_zamani'])) . ($is ? ' · iş #' . (int)$is['id'] . ' (' . h((string)$is['durum']) . ', deneme ' . (int)$is['deneme'] . ')' : '') . '</dd>'
            . '<dt>Son mesaj</dt><dd>' . h((string)($f['son_mesaj'] ?? '—')) . '</dd></dl>';
        if (sebo_gonderim_duzenlenebilir($f)) {
            if ($hz['hatalar']) {
                echo '<h3>Gönderime hazır değil</h3><ul class="sebo-eksik-liste">';
                foreach ($hz['hatalar'] as $hh) echo '<li>' . h($hh) . '</li>';
                echo '</ul>';
            } else {
                echo '<p class="sebo-yerel">✓ Denetim tamam: tüm kartlar ve kullanıcı eşlenmiş, hesaplar tutarlı.</p>';
            }
        }
        echo '<p class="sebo-dugmeler">';
        if ($gonderCan && sebo_gonderim_duzenlenebilir($f)) {
            echo (!$acik || $hz['hatalar']) ? '<button class="btn" type="button" disabled title="' . h(!$acik ? 'Gönderim kapalı' : 'Önce eksikleri giderin') . '">Gönder</button>'
                : $islemForm('gonder', $id, 'Gönder', 'btn btn-primary', $gonderOnay);
        }
        if ($gonderCan && in_array((string)$f['durum'], [SeboKayitDurumu::GONDERIM_BEKLIYOR, SeboKayitDurumu::GONDERIM_HATASI], true) && $is && in_array((string)$is['durum'], [SeboIsDurumu::KUYRUKTA, SeboIsDurumu::TEKRAR_DENE], true)) {
            echo $islemForm('geri_al', $id, 'Kuyruktan geri al', 'btn', 'Gönderim iptal edilsin ve fiş taslağa dönsün mü?');
        }
        if ($gonderCan && (string)$f['durum'] === SeboKayitDurumu::INCELEME_GEREKLI) {
            echo $islemForm('incelendi', $id, $f['sebo_ref'] !== null ? 'SEBO\'daki kaydı kontrol ettim — eşit kabul et' : 'Taslağa al', 'btn',
                $f['sebo_ref'] !== null ? 'SEBO\'daki REF ' . (int)$f['sebo_ref'] . ' kaydını kontrol ettiniz mi? Fiş eşitlendi sayılacak.' : 'Fiş taslağa dönsün mü?');
        }
        if (sebo_gonderim_islem_can('delete') && sebo_gonderim_duzenlenebilir($f)) echo $islemForm('sil', $id, 'Taslağı sil', 'btn btn-danger', 'Taslak kalıcı olarak silinsin mi? (SEBO\'ya dokunulmaz)');
        echo '</p></div>';
    }
    if (!$k) echo '<script src="assets/sebo_gonderim.js?v=' . h(APP_SURUM) . '" defer></script>';
} else {
    // --- Liste ------------------------------------------------------------------------
    $durum = (string)($_GET['durum'] ?? '');
    $liste = sebo_gonderim_liste($pdo, $durum);
    $cari = sebo_yerel_secenekler($pdo, 'cari');
    echo '<form method="get" class="card sebo-suzgec"><input type="hidden" name="sekme" value="liste"><label>Durum <select name="durum" onchange="this.form.submit()"><option value="">Tümü</option>';
    foreach (array_keys(SeboKayitDurumu::GECISLER) as $d) echo '<option value="' . h($d) . '"' . ($d === $durum ? ' selected' : '') . '>' . h(sebo_gonderim_durum_etiket($d)) . '</option>';
    echo '</select></label><span class="muted">' . count($liste) . ' fiş</span>'
        . (sebo_gonderim_islem_can('create') && !(function_exists('sebo_py_acik') && sebo_py_acik($pdo)) ? '<a class="btn btn-primary" href="' . h($url(['sekme' => 'form'])) . '">+ Yeni taslak</a>' : '') . '</form>';
    echo '<div class="card">';
    if (!$liste) {
        echo '<p class="muted">Henüz taslak yok.</p>';
    } else {
        echo '<div class="table-wrap"><table class="data-table sebo-tablo tablo-kart"><thead><tr><th class="sayi">#</th><th>Tarih</th><th>Parti No</th><th>Müşteri</th><th class="sayi">Satır</th><th class="sayi">Adet</th><th class="sayi">Safi</th>'
            . '<th>Durum</th><th class="sayi">SEBO Belge No</th><th>Son mesaj</th><th></th></tr></thead><tbody>';
        foreach ($liste as $r) {
            $fid = (int)$r['id'];
            echo '<tr><td class="sayi"><a href="' . h($url(['sekme' => 'form', 'id' => $fid])) . '">' . $fid . '</a></td>'
                . '<td>' . h(date('d.m.Y', (int)strtotime((string)$r['tarih']))) . '</td><td>' . h((string)$r['parti_no']) . '</td>'
                . '<td>' . h($r['cari_id'] !== null ? (string)($cari[(int)$r['cari_id']]['ad'] ?? '#' . (int)$r['cari_id']) : '—') . '</td>'
                . '<td class="sayi">' . (int)$r['satir_say'] . '</td><td class="sayi">' . h($kg($r['adet_top'])) . '</td><td class="sayi"><b>' . h($kg($r['safi_top'])) . '</b></td>'
                . '<td>' . $rozet((string)$r['durum']) . '</td>'
                . '<td class="sayi">' . ($r['sebo_belge_no'] !== null ? (int)$r['sebo_belge_no'] : '—') . '</td>'
                . '<td class="muted">' . h(mb_substr((string)($r['son_mesaj'] ?? ''), 0, 90)) . '</td>'
                . '<td><a class="btn btn-sm" href="' . h($url(['sekme' => 'form', 'id' => $fid])) . '">Aç</a></td></tr>';
        }
        echo '</tbody></table></div>';
    }
    echo '<p class="muted">En yeni ' . SEBO_GONDERIM_LISTE_AZAMI . ' taslak. SEBO\'ya gönderilip eşitlenen fişler SEBO Palet Fişleri aynasında da görünür (ajanın bir sonraki okumasında).</p></div>';
}
echo '</div>';
render_footer();
