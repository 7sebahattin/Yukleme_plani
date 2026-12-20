<?php
// =========================================================
// mail.php — Mail Merkezi (webmail): hesap sekmeleri · klasörler · liste · okuyucu · yazma
//
// Kapı: can_mail('read') — sidebar / alt çubuk / index kartı / first_allowed_page ile AYNI fonksiyon.
// Her sorgu mail_gorunur_hesap_idleri() ile sınırlıdır (yönetici: tümü · mail.read: tüm aktif hesaplar; fail-closed).
// Sayfa sunucuda çizilir; JS yalnız kolaylıktır. HTML mail sandbox'lı iframe'de (script yok, same-origin yok).
// Durum değişiklikleri POST + CSRF + PRG; GET hiçbir şeyi değiştirmez.
// Okundu / yıldız / taşı / sil SUNUCUYA (IMAP) yansır (config/mail_klasor.php); yazma/gönderme config/mail_yaz.php
// üzerinden mail_outbox_gonder()'e gider (SMTP'ye tek yol). Webmail şeması (migrate.php kartı) yoksa eski görünüm
// (Gelen / Okunmamış / Cevap Bekleyen / Gönderilmiş / Giden Kutusu) çalışır, taşı/sil gizlenir.
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/mail_core.php';
require_once __DIR__ . '/config/mail_imap.php';
require_once __DIR__ . '/config/mail_mime.php';
require_once __DIR__ . '/config/mail_sync.php';
require_once __DIR__ . '/config/mail_view.php';
require_once __DIR__ . '/config/mail_smtp.php';
require_once __DIR__ . '/config/mail_outbox.php';
require_once __DIR__ . '/config/mail_yaz.php';
require_once __DIR__ . '/config/mail_webmail.php';
$auth_user = require_login();
require_mail('read');
mail_no_store();

$pdo        = db();
$uid        = (int)$auth_user['id'];
$hazir      = mail_sema_hazir($pdo);
$yonetici   = can_mail('admin');
$cevapYetki = can_mail('reply');
$sendYetki  = can_mail('send');
$yazYetki   = $cevapYetki || $sendYetki;
$v2         = $hazir && mail_klasor_hazir($pdo);
$hesapIds   = $hazir ? mail_gorunur_hesap_idleri($uid, $pdo) : [];
$hesapYonet = $hazir && mail_web_hesap_yonetebilir($pdo, $yonetici);

// ── Parametreler (hepsi doğrulanır; yabancı hesap/klasör id'si SESSİZCE yok sayılır) ──
$aSecili = (int)($_GET['a'] ?? $_POST['a'] ?? 0);
if ($aSecili !== 0 && !in_array($aSecili, $hesapIds, true)) $aSecili = 0;
$kapsam  = $aSecili ? [$aSecili] : $hesapIds;
$klasor  = $v2 ? mail_web_klasor_getir($pdo, (int)($_GET['k'] ?? $_POST['k'] ?? 0), $kapsam) : null;
$filtre  = $klasor ? 'klasor' : mail_web_gorunum_gecerli((string)($_GET['f'] ?? $_POST['f'] ?? 'gelen'), $v2);
$q       = mb_substr(trim((string)($_GET['q'] ?? $_POST['q'] ?? '')), 0, 100);
$sayfa   = max(1, (int)($_GET['p'] ?? $_POST['p'] ?? 1));
$mId     = (int)($_GET['m'] ?? $_POST['m'] ?? 0);
$oId     = (int)($_GET['o'] ?? $_POST['o'] ?? 0);   // giden kaydı (durum paneli)
$yazTur  = (string)($_GET['yaz'] ?? '');
$yazTur  = $yazYetki && in_array($yazTur, mail_yaz_turleri(), true) ? $yazTur : '';
$taslakId = $yazYetki ? (int)($_GET['taslak'] ?? 0) : 0;
$uzakGorsel = ($_GET['img'] ?? '') === '1';

// 'o' / 'yaz' / 'taslak' varsayılan TAŞINMAZ: panel her bağlantıda yapışmasın. $sayfa referansla (son sayfaya kıstırma).
$url = static function (array $ek = []) use ($aSecili, $filtre, $klasor, $q, &$sayfa, $mId): string {
    $p = array_merge(['a' => $aSecili ?: null, 'f' => ($filtre !== 'gelen' && $filtre !== 'klasor') ? $filtre : null, 'k' => $klasor ? (int)$klasor['id'] : null,
        'q' => $q !== '' ? $q : null, 'p' => $sayfa > 1 ? $sayfa : null, 'm' => $mId ?: null], $ek);
    $p = array_filter($p, static fn($v) => $v !== null && $v !== '' && $v !== 0);
    return 'mail.php' . ($p ? '?' . http_build_query($p) : '');
};

// ── POST (CSRF + yetki; sonra PRG) ──
if ($hazir && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check($_POST['csrf'] ?? null);
    $islem = (string)($_POST['islem'] ?? '');
    $ajax  = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest';
    $dosyalar = in_array($islem, ['yaz_gonder', 'yaz_taslak'], true) ? mail_yaz_dosyalar_normalize($_FILES['ekler'] ?? null) : [];
    $sn = mail_web_post_isle($pdo, ['uid' => $uid, 'hesapIds' => $hesapIds, 'yonetici' => $yonetici, 'cevap' => $cevapYetki, 'send' => $sendYetki,
        'a' => $aSecili, 'm' => $mId, 'o' => $oId], $islem, $_POST, $dosyalar);
    if ($sn['yasak'] !== null) forbidden($sn['yasak']);
    $ok = $sn['ok']; $mesaj = $sn['mesaj'];
    if ($ajax) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => $ok, 'mesaj' => $mesaj], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if ($mesaj !== '') set_flash($ok ? 'success' : 'error', $mesaj);
    $silindi = $ok && in_array($islem, ['sil', 'sil_kalici', 'tasi'], true) && empty($_POST['ids']);   // okuyucudaki mail gitti → listeye dön
    if (!empty($sn['o'])) {
        $hedef = $url(['o' => (int)$sn['o'], 'm' => null]);
    } elseif (!empty($sn['yaz'])) {
        // Gönderim/taslak başarısız: yazılan metin kaybolmasın, yazma penceresine geri dön.
        mail_web_yaz_sakla($_POST);
        $tid = (int)($_POST['taslak_id'] ?? 0);
        $hedef = $tid > 0 ? $url(['taslak' => $tid, 'm' => null]) : $url(['yaz' => (string)($_POST['tur'] ?? 'new'), 'm' => (int)($_POST['msg_id'] ?? 0) ?: null]);
    } elseif (in_array($islem, ['yaz_gonder', 'yaz_taslak', 'taslak_sil'], true)) {
        $hedef = $islem === 'yaz_gonder' && (int)($_POST['msg_id'] ?? 0) > 0 && ($_POST['tur'] ?? '') !== 'forward'
            ? $url(['m' => (int)$_POST['msg_id']]) : ($islem === 'yaz_gonder' ? $url(['m' => null]) : $url(['f' => 'giden', 'k' => null, 'm' => null, 'p' => null]));
    } elseif (!empty($sn['onay']) && $mId > 0) {
        $hedef = $url(['kalici' => 1]);
    } else {
        $hedef = $url($silindi ? ['m' => null] : []);
    }
    mail_yonlendir($hedef);
}

// ── Veri ──
$liste = ['satirlar' => [], 'toplam' => 0];
$hesapSatirlari = []; $okunmamis = []; $durumlar = []; $m = null; $thread = []; $oPanel = null; $yaz = null; $cevapSebep = '';
$sayac = ['gelen' => 0, 'okunmamis' => 0, 'cevap' => 0, 'yildiz' => 0, 'giden' => 0, 'giden_hata' => 0, 'klasor' => [], 'rol' => []];
$agac = ['roller' => [], 'ozel' => []]; $hedefler = []; $mRol = 'inbox';
if ($hazir && $hesapIds) {
    $in = implode(',', array_fill(0, count($hesapIds), '?'));
    $st = $pdo->prepare("SELECT id, label, email, is_active FROM mail_accounts WHERE id IN ($in) ORDER BY label");
    $st->execute($hesapIds);
    $hesapSatirlari = $st->fetchAll(PDO::FETCH_ASSOC);
    $okunmamis = mail_okunmamis_sayilari($uid, $pdo);
    $durumlar  = mail_senkron_durumlari($pdo, $hesapIds);
    $sayac     = mail_web_sayaclar($pdo, $kapsam);
    $agac      = mail_web_agac($pdo, $hesapSatirlari, $aSecili, $sayac);
    $hedefler  = mail_web_tasima_hedefleri($pdo, $kapsam);
    for ($tur = 0; $tur < 2; $tur++) {   // ?p= son sayfayı aşıyorsa son sayfaya kıstırılır
        $liste = $filtre === 'giden' ? mail_web_giden_listele($pdo, $kapsam, $q, $sayfa) : mail_web_listele($pdo, $kapsam, $filtre, $klasor, $q, $sayfa);
        $son = max(1, (int)ceil($liste['toplam'] / MAIL_SAYFA_BOYUTU));
        if ($sayfa <= $son) break;
        $sayfa = $son;
    }
    if ($mId > 0) {
        $m = mail_mesaj_getir($pdo, $mId, $hesapIds);   // ACL: görünür değilse null
        if ($m && $v2 && !empty($m['deleted_at'])) $m = null;
        if ($m) { $thread = mail_thread_mesajlari($pdo, $m); $mRol = mail_web_mesaj_rolu($pdo, $m); }
        if ($m && $cevapYetki) $cevapSebep = mail_cevap_engeli($pdo, $m);
    }
    if ($oId > 0) {
        mail_outbox_takili_isaretle($pdo);               // 'sending'de takılı kalanlar → 'unknown' (otomatik tekrar YOK)
        $oPanel = mail_outbox_getir($pdo, $oId, $hesapIds);
        if ($oPanel && $oPanel['status'] === 'draft' && $yazYetki) { $taslakId = (int)$oPanel['id']; $oPanel = null; }   // taslak = düzenle
    }
    if ($taslakId > 0) {
        $yaz = mail_yaz_taslak_ac($pdo, $taslakId, $hesapIds);
        if (!$yaz['ok']) { set_flash('error', $yaz['mesaj']); $yaz = null; }
    } elseif ($yazTur !== '' && ($yazTur !== 'reply' && $yazTur !== 'replyall' || $cevapYetki)) {
        $yaz = mail_yaz_hazirla($pdo, $yazTur === 'new' ? 0 : $mId, $yazTur, $hesapIds, $uid);
        if (!$yaz['ok']) { set_flash('error', $yaz['mesaj'] ?: 'Yazma penceresi açılamadı.'); $yaz = null; }
        elseif ($yazTur === 'new' && $aSecili) {
            foreach ($yaz['hesaplar'] as $gh) if ((int)$gh['id'] === $aSecili) { $yaz['account_id'] = $aSecili; $yaz['govde'] = mail_yaz_govde_sablonu($pdo, $aSecili); }
        }
    }
    if ($yaz !== null && ($geri = mail_web_yaz_al()) !== null) {
        // Başarısız gönderimden dönüş: kullanıcının yazdıkları (aynı form anahtarı → çift gönderim yine engellenir)
        foreach (['to' => 'to_metin', 'cc' => 'cc_metin', 'bcc' => 'bcc_metin', 'konu' => 'konu', 'govde' => 'govde', 'idem' => 'idem'] as $gk => $yk) {
            if (isset($geri[$gk])) $yaz[$yk] = (string)$geri[$gk];
        }
        if (isset($geri['account_id'])) $yaz['account_id'] = (int)$geri['account_id'];
        if (array_key_exists('alinti', $geri)) $yaz['alinti_ekle'] = $geri['alinti'] === '1';
    }
}
$etiketler = [];
foreach ($hesapSatirlari as $h) $etiketler[(int)$h['id']] = $h['label'];
$sayfaSayisi = max(1, (int)ceil($liste['toplam'] / MAIL_SAYFA_BOYUTU));
$gidenModu   = $filtre === 'giden';
$durumEtiket = mail_outbox_durumlari();
$detay       = $m || $oPanel || $yaz;
$copte       = $v2 && ($filtre === 'rol:trash' || ($klasor && $klasor['role'] === 'trash'));
$gorunumAd   = $klasor ? mail_klasor_gorunen_ad($klasor) : (mail_web_gorunumler($v2)[$filtre] ?? (mail_klasor_rolleri()[substr($filtre, 4)] ?? 'Gelen'));

/** Taşı açılır listesi: tek hesapta o hesabın klasörleri, "Tümü"de ortak roller + hesap başına özel klasörler. */
$tasiSecenekleri = static function () use ($hedefler, $etiketler, $aSecili): string {
    $o = '<option value="">Taşı…</option>';
    $rolAd = mail_klasor_rolleri();
    if (!$aSecili && count($hedefler) > 1) {
        foreach (['inbox', 'archive', 'junk'] as $r) $o .= '<option value="rol:' . $r . '">' . h($rolAd[$r]) . '</option>';
        foreach ($hedefler as $hid => $ks) {
            $oz = array_filter($ks, static fn($k) => $k['role'] === 'custom');
            if (!$oz) continue;
            $o .= '<optgroup label="' . h($etiketler[$hid] ?? '') . '">';
            foreach ($oz as $k) $o .= '<option value="' . h('h' . $hid . ':' . $k['name']) . '">' . h($k['ad']) . '</option>';
            $o .= '</optgroup>';
        }
        return $o;
    }
    foreach ($hedefler as $hid => $ks) {
        foreach ($ks as $k) if ($k['role'] !== 'trash' && $k['role'] !== 'drafts') $o .= '<option value="' . h('h' . $hid . ':' . $k['name']) . '">' . h($k['ad']) . '</option>';
    }
    return $o;
};
$gizliAlanlar = static function () use ($aSecili, $filtre, $klasor, $q, &$sayfa): string {
    return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="a" value="' . $aSecili . '">'
        . '<input type="hidden" name="f" value="' . h($filtre === 'klasor' ? 'gelen' : $filtre) . '">' . ($klasor ? '<input type="hidden" name="k" value="' . (int)$klasor['id'] . '">' : '')
        . '<input type="hidden" name="q" value="' . h($q) . '"><input type="hidden" name="p" value="' . (int)$sayfa . '">';
};
$adresler = static fn(array $l): string => implode(', ', array_map(static fn($a) => trim(((string)($a['name'] ?? '') !== '' ? $a['name'] . ' ' : '') . '<' . ($a['email'] ?? '') . '>'), $l));

render_header('Mail Merkezi');
mail_assets();
?>
<div class="mail-kap">
<?php render_flash(); ?>
<div class="mail <?= $detay ? 'mail--detay' : 'mail--liste' ?>" data-mail>

<?php if (!$hazir): ?>
    <div class="card mail-kurulum">
        <p><strong>Mail Merkezi henüz kurulmadı.</strong> Veritabanı tabloları oluşturulmamış.</p>
        <?php if (is_admin()): ?><p><a class="btn btn-primary" href="migrate.php">Şema Migrasyonu (migrate.php)</a></p>
        <?php else: ?><p>Sistem yöneticisinden kurulumu istemeniz gerekir.</p><?php endif; ?>
    </div>
<?php elseif (!$hesapIds): ?>
    <div class="card mail-kurulum">
        <?php if ($hesapYonet): ?>
            <p><strong>Henüz mail hesabı yok.</strong> Eklediğiniz aktif hesabı Mail Merkezi izni olan tüm kullanıcılar görür.</p>
            <p><a class="btn btn-primary" href="mail_hesaplar.php">Hesap Ekle</a></p>
        <?php else: ?>
            <p>Henüz aktif bir şirket mail hesabı yok. Sistem yöneticisinden hesap eklemesini isteyin.</p>
        <?php endif; ?>
    </div>
<?php else: ?>

    <?php if (!mail_crypto_hazir() && $yonetici): ?>
    <div class="mail-uyari"><strong>Şifreleme anahtarı tanımlı değil.</strong> Senkron çalışmaz. <code>config/local.php</code> içine <code>MAIL_MASTER_KEY</code> ekleyin.</div>
    <?php endif; ?>
    <?php if (!$v2 && is_admin()): ?>
    <div class="mail-bilgi">Klasörler, taşıma ve silme için veritabanı güncellemesi gerekli: <a href="migrate.php#mail-webmail">migrate.php › "Mail Merkezi — Webmail (v2)"</a>.</div>
    <?php endif; ?>

    <header class="mail-ust">
        <h1 class="mail-baslik">📧 Mail Merkezi</h1>
        <nav class="mail-sekmeler-hesap" aria-label="Hesaplar">
            <a class="mail-hsekme<?= $aSecili === 0 ? ' aktif' : '' ?>" data-hesap="0" href="mail.php<?= $filtre !== 'gelen' && $filtre !== 'klasor' ? '?f=' . h(rawurlencode($filtre)) : '' ?>"<?= $aSecili === 0 ? ' aria-current="page"' : '' ?>>Tümü
                <?php if (array_sum($okunmamis) > 0): ?><span class="mail-rozet"><?= (int)array_sum($okunmamis) ?></span><?php endif; ?></a>
            <?php foreach ($hesapSatirlari as $h): $hid = (int)$h['id']; $du = $durumlar[$hid] ?? null; ?>
            <a class="mail-hsekme<?= $aSecili === $hid ? ' aktif' : '' ?><?= (int)$h['is_active'] !== 1 ? ' pasif' : '' ?>" data-hesap="<?= $hid ?>"
               href="mail.php?a=<?= $hid ?><?= $filtre !== 'gelen' && $filtre !== 'klasor' ? '&amp;f=' . h(rawurlencode($filtre)) : '' ?>" title="<?= h($h['email']) ?>"<?= $aSecili === $hid ? ' aria-current="page"' : '' ?>>
                <?= h($h['label']) ?>
                <?php if (!empty($okunmamis[$hid])): ?><span class="mail-rozet"><?= (int)$okunmamis[$hid] ?></span><?php endif; ?>
                <?php if ($du && !empty($du['last_error'])): ?><span class="mail-hata-nokta" title="Son senkron hatası: <?= h($du['last_error']) ?>" aria-hidden="true">!</span><span class="mail-gizli">Son senkron hatası: <?= h($du['last_error']) ?></span><?php endif; ?>
            </a>
            <?php endforeach; ?>
        </nav>
        <div class="mail-ust-eylem">
            <?php if ($yazYetki): ?><a class="btn btn-primary mail-yeni" href="<?= h($url(['yaz' => 'new', 'm' => null])) ?>">✏ Yeni mail</a><?php endif; ?>
            <?php if ($aSecili): ?>
            <form method="post" class="mail-satir-form">
                <?= $gizliAlanlar() ?><input type="hidden" name="islem" value="senkron">
                <button class="btn" type="submit" title="Bu hesabı şimdi senkronla">⟳<span class="mail-gizli-dar"> Senkronla</span></button>
            </form>
            <?php endif; ?>
            <?php if ($hesapYonet): ?><a class="btn" href="mail_hesaplar.php" title="Mail hesapları">⚙<span class="mail-gizli-dar"> Hesaplar</span></a><?php endif; ?>
        </div>
    </header>
    <?php if ($aSecili && isset($durumlar[$aSecili])): $du = $durumlar[$aSecili]; ?>
    <div class="mail-senkron-not">Son başarılı senkron: <?= $du['last_ok_at'] ? h(mail_zaman_fmt($du['last_ok_at'])) : 'henüz yok' ?>
        <?php if (!empty($du['last_error'])): ?> · <span class="mail-hata-metin">Hata: <?= h($du['last_error']) ?></span><?php endif; ?></div>
    <?php endif; ?>

    <div class="mail-govde-izgara">
    <nav class="mail-klasorler" aria-label="Klasörler" data-klasorler>
        <button class="mail-klasor-ac" type="button" data-klasor-ac aria-expanded="false">📁 <?= h($gorunumAd) ?> <span aria-hidden="true">▾</span></button>
        <div class="mail-k-liste">
        <?php
        $klasorBag = static function (string $anahtar, string $ad, int $say, string $ikon, bool $aktif, string $href, string $ek = '') {
            return '<a class="mail-k' . ($aktif ? ' aktif' : '') . $ek . '" data-filtre="' . h($anahtar) . '" href="' . h($href) . '"' . ($aktif ? ' aria-current="page"' : '') . '>'
                . '<span class="mail-k-ikon" aria-hidden="true">' . $ikon . '</span><span class="mail-k-ad">' . h($ad) . '</span>'
                . ($say > 0 ? '<span class="mail-say">' . $say . '</span>' : '') . '</a>';
        };
        $ikonlar = ['gelen' => '📥', 'okunmamis' => '●', 'yildiz' => '★', 'cevap' => '↩', 'giden' => '📤',
            'rol:drafts' => '📝', 'rol:sent' => '📨', 'rol:archive' => '🗄', 'rol:junk' => '⚠', 'rol:trash' => '🗑'];
        $sayilar = ['gelen' => $sayac['gelen'], 'okunmamis' => $sayac['okunmamis'], 'yildiz' => 0, 'cevap' => $sayac['cevap'], 'giden' => $sayac['giden']];
        foreach (mail_web_gorunumler($v2) as $fk => $fe) {
            if ($fk === 'giden') continue;
            echo $klasorBag($fk, $fe, (int)($sayilar[$fk] ?? 0), $ikonlar[$fk], $filtre === $fk, $url(['f' => $fk !== 'gelen' ? $fk : null, 'k' => null, 'p' => null, 'm' => null]));
        }
        if ($agac['roller']) echo '<div class="mail-k-ayrac" role="separator"></div>';
        foreach ($agac['roller'] as $r) {
            echo $klasorBag($r['anahtar'], $r['ad'], (int)$r['say'], $ikonlar[$r['anahtar']] ?? '📁', $filtre === $r['anahtar'], $url(['f' => $r['anahtar'], 'k' => null, 'p' => null, 'm' => null]));
        }
        echo $klasorBag('giden', 'Giden Kutusu', (int)$sayac['giden'], $ikonlar['giden'], $gidenModu, $url(['f' => 'giden', 'k' => null, 'p' => null, 'm' => null]), $sayac['giden_hata'] > 0 ? ' mail-k--hata' : '');
        foreach ($agac['ozel'] as $grup): ?>
            <div class="mail-k-baslik"><?= h(count($hesapSatirlari) > 1 && !$aSecili ? $grup['hesap'] : 'Klasörler') ?></div>
            <?php foreach ($grup['klasorler'] as $k) {
                $derin = $k['delimiter'] !== '' ? substr_count((string)$k['name'], (string)$k['delimiter']) : 0;
                echo str_replace('class="mail-k', 'style="--derin:' . min(4, $derin) . '" class="mail-k', $klasorBag('k' . (int)$k['id'], $k['ad'], (int)$k['say'], '📁', $klasor && (int)$klasor['id'] === (int)$k['id'],
                    $url(['k' => (int)$k['id'], 'f' => null, 'a' => $aSecili ?: null, 'p' => null, 'm' => null])));
            } ?>
        <?php endforeach; ?>
        </div>
    </nav>

    <section class="mail-liste" aria-label="Mesajlar">
        <div class="mail-liste-ust">
            <h2 class="mail-liste-baslik"><?= h($gorunumAd) ?><?php if ($liste['toplam'] > 0): ?> <span class="muted">· <?= (int)$liste['toplam'] ?></span><?php endif; ?></h2>
            <form class="mail-ara" method="get" action="mail.php" role="search">
                <?php if ($aSecili): ?><input type="hidden" name="a" value="<?= $aSecili ?>"><?php endif; ?>
                <?php if ($klasor): ?><input type="hidden" name="k" value="<?= (int)$klasor['id'] ?>"><?php elseif ($filtre !== 'gelen'): ?><input type="hidden" name="f" value="<?= h($filtre) ?>"><?php endif; ?>
                <input type="search" name="q" value="<?= h($q) ?>" maxlength="100" placeholder="Bu klasörde ara" aria-label="Ara" data-buyuk-harf="hayir">
                <button class="btn" type="submit" aria-label="Ara">🔍</button>
                <?php if ($q !== ''): ?><a class="btn" href="<?= h($url(['q' => null, 'p' => null])) ?>">Temizle</a><?php endif; ?>
            </form>
        </div>
    <?php if ($gidenModu): ?>
        <p class="mail-ince mail-liste-not">Taslaklar, gönderilemeyenler ve son 7 günde gönderilenler.</p>
        <?php foreach ($liste['satirlar'] as $o): $al = function_exists('mail_outbox_alicilar') ? mail_outbox_alicilar($o) : ['to' => [['name' => '', 'email' => (string)$o['to_addr']]]]; ?>
        <a class="mail-oge mail-oge--giden<?= $oPanel && (int)$oPanel['id'] === (int)$o['id'] ? ' secili' : '' ?>" href="<?= h($url($o['status'] === 'draft' ? ['taslak' => (int)$o['id'], 'm' => null] : ['o' => (int)$o['id'], 'm' => null])) ?>">
            <div class="mail-oge-ust"><span class="mail-kim">→ <?= h(implode(', ', array_map(static fn($a) => $a['email'], $al['to'])) ?: '(alıcı yok)') ?></span><span class="mail-zaman"><?= h(mail_zaman_fmt($o['zaman'])) ?></span></div>
            <div class="mail-konu"><?= h($o['subject'] ?: '(konu yok)') ?></div>
            <div class="mail-oz"><span class="mail-durum mail-durum--<?= h($o['status']) ?>"><?= h($o['status'] === 'draft' ? 'Taslak' : ($durumEtiket[$o['status']] ?? $o['status'])) ?></span>
                <?php if (!empty($o['last_error']) && in_array($o['status'], ['failed', 'unknown'], true)): ?> <span class="mail-hata-metin"><?= h($o['last_error']) ?></span><?php endif; ?>
                <?php if (count($etiketler) > 1): ?><span class="mail-hesap-etiket"><?= h($etiketler[(int)$o['account_id']] ?? '') ?></span><?php endif; ?></div>
        </a>
        <?php endforeach; ?>
        <?php if (!$liste['satirlar']): ?><p class="mail-bos">Giden kutusu boş.<?= $yazYetki ? ' Yeni mail için “✏ Yeni mail”.' : '' ?></p><?php endif; ?>
    <?php else: ?>
        <?php if ($liste['satirlar']): ?>
        <form method="post" id="mail-toplu-form" class="mail-toplu" aria-label="Seçili maillere işlem">
            <?= $gizliAlanlar() ?>
            <label class="mail-toplu-tumu" title="Sayfadakilerin tümünü seç"><input type="checkbox" data-toplu-tumu aria-label="Tümünü seç"></label>
            <button class="btn btn-sm" type="submit" name="islem" value="okundu" data-gerek-secim title="Okundu yap">✉<span class="mail-gizli-dar"> Okundu</span></button>
            <button class="btn btn-sm" type="submit" name="islem" value="okunmadi" data-gerek-secim title="Okunmadı yap">●<span class="mail-gizli-dar"> Okunmadı</span></button>
            <?php if ($v2): ?>
            <button class="btn btn-sm" type="submit" name="islem" value="yildiz" data-gerek-secim title="Yıldızla">★</button>
            <span class="mail-tasi"><select name="hedef" aria-label="Taşınacak klasör"><?= $tasiSecenekleri() ?></select>
                <button class="btn btn-sm" type="submit" name="islem" value="tasi" data-gerek-secim>Taşı</button></span>
            <?php if ($copte): ?>
            <button class="btn btn-sm mail-sil" type="submit" name="islem" value="sil_kalici" data-gerek-secim data-onay="Seçili mailler sunucudan KALICI olarak silinsin mi? Bu işlem geri alınamaz.">🗑<span class="mail-gizli-dar"> Kalıcı sil</span></button>
            <?php else: ?>
            <button class="btn btn-sm mail-sil" type="submit" name="islem" value="sil" data-gerek-secim title="Çöp kutusuna taşı">🗑<span class="mail-gizli-dar"> Sil</span></button>
            <?php endif; ?>
            <?php endif; ?>
            <?php if ($cevapYetki && $filtre === 'cevap'): ?>
            <button class="btn btn-sm" type="submit" name="islem" value="cevaplandi_toplu" data-gerek-secim data-onay="Seçili mailler cevaplandı olarak işaretlensin mi? Cevap Bekleyen listesinden kalkarlar.">✔ Cevaplandı say</button>
            <?php endif; ?>
        </form>
        <?php endif; ?>
        <?php foreach ($liste['satirlar'] as $r): $secili = $m && (int)$m['id'] === (int)$r['id']; ?>
        <div class="mail-oge-sar<?= (int)$r['is_read'] === 0 ? ' okunmamis' : '' ?><?= $secili ? ' secili' : '' ?>">
            <label class="mail-sec"><input type="checkbox" name="ids[]" value="<?= (int)$r['id'] ?>" form="mail-toplu-form" aria-label="Seç: <?= h($r['subject'] ?: '(konu yok)') ?>"></label>
            <a class="mail-oge" href="<?= h($url(['m' => (int)$r['id']])) ?>"<?= $secili ? ' aria-current="true"' : '' ?>>
                <div class="mail-oge-ust">
                    <span class="mail-kim"><?php if ((int)$r['is_read'] === 0): ?><i class="mail-nokta" aria-hidden="true"></i><span class="mail-gizli">Okunmamış: </span><?php endif; ?><?= h(str_starts_with($filtre, 'rol:sent') || str_starts_with($filtre, 'rol:drafts') ? '→ ' . (implode(', ', array_map(static fn($a) => ($a['name'] ?? '') ?: ($a['email'] ?? ''), json_decode((string)$r['to_addrs'], true) ?: [])) ?: '(alıcı yok)') : mail_gonderen_adi($r)) ?></span>
                    <span class="mail-zaman"><?php if ((int)$r['flagged'] === 1): ?><span class="mail-yildiz" title="Yıldızlı">★</span> <?php endif; ?><?= h(mail_zaman_fmt($r['received_at'])) ?></span>
                </div>
                <div class="mail-konu"><?= h($r['subject'] ?: '(konu yok)') ?><?php if ((int)$r['has_attachments'] === 1): ?> <span class="mail-ek-ikon" title="Ek var">📎</span><?php endif; ?></div>
                <div class="mail-oz"><?= h(mail_oz($r['ozet'])) ?>
                    <?php if (count($etiketler) > 1 && !$aSecili): ?><span class="mail-hesap-etiket"><?= h($etiketler[(int)$r['account_id']] ?? '') ?></span><?php endif; ?></div>
            </a>
        </div>
        <?php endforeach; ?>
        <?php if (!$liste['satirlar']): ?><p class="mail-bos"><?= $q !== '' ? 'Aramayla eşleşen mail yok.' : 'Bu klasörde mail yok.' ?></p><?php endif; ?>
    <?php endif; ?>
    <?php if ($sayfaSayisi > 1): ?>
        <nav class="mail-sayfalar" aria-label="Sayfalar">
            <?php if ($sayfa > 1): ?><a class="btn btn-sm" href="<?= h($url(['p' => $sayfa - 1, 'm' => null])) ?>">‹ Yeni</a><?php endif; ?>
            <span><?= $sayfa ?> / <?= $sayfaSayisi ?></span>
            <?php if ($sayfa < $sayfaSayisi): ?><a class="btn btn-sm" href="<?= h($url(['p' => $sayfa + 1, 'm' => null])) ?>">Eski ›</a><?php endif; ?>
        </nav>
    <?php endif; ?>
    </section>

    <section class="mail-okuyucu" aria-label="<?= $yaz ? 'Mail yaz' : 'Mesaj' ?>"<?= $m && !$yaz && !$oPanel && (int)$m['is_read'] === 0 ? ' data-okundu-gonder="' . (int)$m['id'] . '" data-okundu-hesap="' . (int)$m['account_id'] . '"' : '' ?>>
    <?php if ($yaz): ?>
        <?php
        $yTur = (string)$yaz['tur'];
        $yBaslik = ['new' => 'Yeni mail', 'reply' => 'Yanıtla', 'replyall' => 'Tümünü yanıtla', 'forward' => 'İlet'][$yTur] ?? 'Mail yaz';
        $ccAcik = trim((string)$yaz['cc_metin']) !== '' || trim((string)$yaz['bcc_metin']) !== '';
        $geriUrl = $m ? $url(['yaz' => null]) : $url(['m' => null]);
        // Yanıtlanan mailin Reply-To'su gönderenden farklıysa uyar (yanıt başka adrese gider — oltalama koruması)
        $kaynakM = ($yTur === 'reply' || $yTur === 'replyall') && (int)$yaz['msg_id'] > 0 ? ($m && (int)$m['id'] === (int)$yaz['msg_id'] ? $m : mail_mesaj_getir($pdo, (int)$yaz['msg_id'], $hesapIds)) : null;
        $rtFarkli = $kaynakM && trim((string)$kaynakM['reply_to_addr']) !== '' && strcasecmp(trim((string)$kaynakM['reply_to_addr']), trim((string)$kaynakM['from_addr'])) !== 0;
        ?>
        <div class="mail-okuyucu-arac"><a class="btn btn-geri" href="<?= h($geriUrl) ?>" data-yaz-vazgec>← Vazgeç</a></div>
        <h2 class="mail-okuyucu-konu"><?= h($yBaslik) ?><?= !empty($yaz['taslak_id']) ? ' <span class="mail-durum mail-durum--draft">Taslak</span>' : '' ?></h2>
        <?php if ($yaz['uyari'] !== ''): ?><div class="mail-uyari"><?= h($yaz['uyari']) ?></div><?php endif; ?>
        <?php if ($rtFarkli): ?><div class="mail-uyari"><strong>Dikkat — Reply-To farklı:</strong> mail <code><?= h($kaynakM['from_addr']) ?></code> adresinden geldi ama yanıt adresi <code><?= h($kaynakM['reply_to_addr']) ?></code>. Göndermeden önce Kime alanındaki adresin doğru kişiye ait olduğundan emin olun.</div><?php endif; ?>
        <?php if (!$yaz['hesaplar']): ?>
            <div class="mail-uyari"><strong>Gönderim yapılabilecek hesap yok.</strong> Hesabın etkin ve SMTP şifresinin tanımlı olması gerekir<?= $hesapYonet ? ' (<a href="mail_hesaplar.php">Hesaplar</a>)' : '' ?>.</div>
        <?php else: ?>
        <form method="post" class="mail-yaz" enctype="multipart/form-data" data-buyuk-harf="hayir" data-tek-gonderim data-taslak-anahtar="<?= h($yTur . ':' . (int)$yaz['msg_id'] . ':' . (int)($yaz['taslak_id'] ?? 0)) ?>">
            <?= $gizliAlanlar() ?>
            <input type="hidden" name="idem" value="<?= h((string)$yaz['idem']) ?>"><input type="hidden" name="tur" value="<?= h($yTur) ?>">
            <input type="hidden" name="msg_id" value="<?= (int)$yaz['msg_id'] ?>"><input type="hidden" name="m" value="<?= (int)$yaz['msg_id'] ?>">
            <?php if (!empty($yaz['taslak_id'])): ?><input type="hidden" name="taslak_id" value="<?= (int)$yaz['taslak_id'] ?>"><?php endif; ?>
            <div class="mail-yaz-alan">
                <label for="mail-kimden">Kimden</label>
                <select id="mail-kimden" name="account_id"<?= $yTur !== 'new' ? ' disabled' : '' ?>>
                    <?php foreach ($yaz['hesaplar'] as $gh): ?><option value="<?= (int)$gh['id'] ?>"<?= (int)$gh['id'] === (int)$yaz['account_id'] ? ' selected' : '' ?>><?= h(trim(($gh['display_name'] ?: $gh['label']) . ' <' . $gh['email'] . '>')) ?></option><?php endforeach; ?>
                </select>
                <?php if ($yTur !== 'new'): ?><input type="hidden" name="account_id" value="<?= (int)$yaz['account_id'] ?>"><?php endif; ?>
            </div>
            <div class="mail-yaz-alan">
                <label for="mail-kime">Kime</label>
                <input id="mail-kime" name="to" type="text" value="<?= h((string)$yaz['to_metin']) ?>" required autocomplete="email" inputmode="email" data-buyuk-harf="hayir" placeholder="ornek@firma.com, Ad Soyad &lt;adres@firma.com&gt;"<?= $yTur === 'new' || $yTur === 'forward' ? ' autofocus' : '' ?>>
            </div>
            <?php if ($yaz['v2']): ?>
            <details class="mail-yaz-cc"<?= $ccAcik ? ' open' : '' ?>><summary>Bilgi (Cc) / Gizli (Bcc)</summary>
                <div class="mail-yaz-alan"><label for="mail-cc">Cc</label><input id="mail-cc" name="cc" type="text" value="<?= h((string)$yaz['cc_metin']) ?>" autocomplete="email" data-buyuk-harf="hayir"></div>
                <div class="mail-yaz-alan"><label for="mail-bcc">Bcc</label><input id="mail-bcc" name="bcc" type="text" value="<?= h((string)$yaz['bcc_metin']) ?>" autocomplete="email" data-buyuk-harf="hayir"></div>
            </details>
            <?php endif; ?>
            <div class="mail-yaz-alan">
                <label for="mail-konu">Konu</label>
                <input id="mail-konu" name="konu" type="text" value="<?= h((string)$yaz['konu']) ?>" maxlength="<?= MAIL_YAZ_KONU_MAX ?>" data-buyuk-harf="hayir">
            </div>
            <label for="mail-govde-yaz" class="mail-gizli">Mesaj</label>
            <textarea id="mail-govde-yaz" name="govde" rows="12" maxlength="<?= MAIL_CEVAP_MAX ?>" data-buyuk-harf="hayir"<?= $yTur === 'reply' || $yTur === 'replyall' ? ' autofocus' : '' ?>><?= h((string)$yaz['govde']) ?></textarea>
            <?php if ($yaz['alinti'] !== null && trim((string)$yaz['alinti']) !== ''): ?>
            <input type="hidden" name="alinti" value="0">
            <label class="mail-onay-secenek"><input type="checkbox" name="alinti" value="1"<?= $yaz['alinti_ekle'] ? ' checked' : '' ?>> <?= $yTur === 'forward' ? 'İletilen maili altına ekle' : 'Önceki yazışmayı alıntı olarak ekle' ?></label>
            <details class="mail-thread"><summary><?= $yTur === 'forward' ? 'İletilen mail' : 'Alıntı' ?></summary><pre class="mail-metin mail-metin--ham"><?= h((string)$yaz['alinti']) ?></pre></details>
            <?php endif; ?>
            <?php if ($yaz['ilet_ekler']): ?>
            <fieldset class="mail-yaz-ekler"><legend>İletilecek ekler</legend><input type="hidden" name="ilet_ekler_form" value="1">
                <?php foreach ($yaz['ilet_ekler'] as $ie): ?>
                <label><input type="checkbox" name="ilet_ekler[]" value="<?= h((string)$ie['part']) ?>" checked> 📎 <?= h((string)$ie['filename']) ?> <span class="mail-ek-boyut"><?= h(mail_boyut_fmt((int)$ie['size'])) ?></span></label>
                <?php endforeach; ?>
            </fieldset>
            <?php endif; ?>
            <?php if (!empty($yaz['mevcut_ekler'])): ?>
            <fieldset class="mail-yaz-ekler"><legend>Ekler</legend>
                <?php foreach ($yaz['mevcut_ekler'] as $me): ?>
                <label>📎 <?= h($me['ad']) ?> <span class="mail-ek-boyut"><?= h(mail_boyut_fmt((int)$me['boyut'])) ?></span> <span class="mail-yaz-ek-sil"><input type="checkbox" name="ek_sil[]" value="<?= (int)$me['id'] ?>"> kaldır</span></label>
                <?php endforeach; ?>
            </fieldset>
            <?php endif; ?>
            <?php if ($yaz['v2']): ?>
            <div class="mail-yaz-alan mail-yaz-dosya"><label for="mail-ek">Dosya ekle</label><input id="mail-ek" type="file" name="ekler[]" multiple>
                <span class="mail-ince">En çok <?= MAIL_YAZ_EK_ADET_MAX ?> dosya, toplam <?= (int)(MAIL_YAZ_EK_TOPLAM_MAX / 1048576) ?> MB.</span></div>
            <?php endif; ?>
            <div class="mail-yaz-alt">
                <?php if ($sendYetki): ?><button class="btn btn-primary" type="submit" name="islem" value="yaz_gonder">➤ Gönder</button>
                <?php else: ?><span class="mail-ince">Göndermek için mail.send yetkisi gerekir; taslak olarak kaydedebilirsiniz.</span><?php endif; ?>
                <button class="btn" type="submit" name="islem" value="yaz_taslak" formnovalidate>Taslak kaydet</button>
                <?php if (!empty($yaz['taslak_id'])): ?><button class="btn mail-sil" type="submit" name="islem" value="taslak_sil" formnovalidate data-onay="Bu taslak silinsin mi?">Taslağı sil</button><?php endif; ?>
                <a class="btn" href="<?= h($geriUrl) ?>" data-yaz-vazgec>Vazgeç</a>
            </div>
        </form>
        <?php endif; ?>
    <?php elseif ($oPanel): ?>
        <?php
        $os = (string)$oPanel['status'];
        $al = function_exists('mail_outbox_alicilar') ? mail_outbox_alicilar($oPanel) : ['to' => [['name' => '', 'email' => (string)$oPanel['to_addr']]], 'cc' => [], 'bcc' => []];
        $gKimlik = mail_outbox_hesap_kimligi($pdo, (int)$oPanel['account_id']);
        $ortakAlan = $gizliAlanlar() . '<input type="hidden" name="o" value="' . (int)$oPanel['id'] . '">';
        $ebeveynId = (int)($oPanel['in_reply_to_msg_id'] ?? 0);
        ?>
        <div class="mail-okuyucu-arac"><a class="btn btn-geri mail-geri" href="<?= h($url(['o' => null, 'm' => null])) ?>">← Liste</a>
            <?php if ($ebeveynId && mail_mesaj_getir($pdo, $ebeveynId, $hesapIds)): ?><a class="btn" href="<?= h($url(['o' => null, 'm' => $ebeveynId])) ?>">Cevaplanan maili aç</a><?php endif; ?></div>
        <h2 class="mail-okuyucu-konu"><?= h($oPanel['subject'] ?: '(konu yok)') ?></h2>
        <p><span class="mail-durum mail-durum--<?= h($os) ?>"><?= h($durumEtiket[$os] ?? $os) ?></span></p>
        <dl class="mail-meta">
            <dt>Kimden</dt><dd><?= h(trim(($gKimlik['display_name'] !== '' ? $gKimlik['display_name'] . ' ' : '') . '<' . $gKimlik['email'] . '>')) ?></dd>
            <dt>Kime</dt><dd><?= h($adresler($al['to'])) ?></dd>
            <?php if ($al['cc']): ?><dt>Cc</dt><dd><?= h($adresler($al['cc'])) ?></dd><?php endif; ?>
            <?php if ($al['bcc']): ?><dt>Bcc</dt><dd><?= h($adresler($al['bcc'])) ?></dd><?php endif; ?>
            <?php if ($oPanel['out_message_id'] && in_array($os, ['sent', 'unknown', 'sending', 'approved'], true)): ?><dt>Message-ID</dt><dd><code><?= h($oPanel['out_message_id']) ?></code></dd><?php endif; ?>
        </dl>
        <?php if (!empty($oPanel['last_error']) && in_array($os, ['failed', 'unknown'], true)): ?><div class="mail-uyari"><?= h($oPanel['last_error']) ?></div><?php endif; ?>
        <div class="mail-metin"><?= nl2br(h((string)(($oPanel['body_out'] ?? '') !== '' ? $oPanel['body_out'] : $oPanel['body_tr']))) ?></div>
        <?php if ($os === 'approved' && $sendYetki): ?>
            <form method="post" class="mail-satir-form" data-tek-gonderim><?= $ortakAlan ?>
                <p class="mail-onay-not">Gönderim tamamlanmamış. Gönder'e basmak güvenlidir (en fazla bir kez gider).</p>
                <button class="btn btn-primary" name="islem" value="cevap_gonder_onayli" type="submit">Gönder</button></form>
        <?php elseif ($os === 'failed' && $sendYetki): ?>
            <form method="post" class="mail-satir-form" data-tek-gonderim><?= $ortakAlan ?>
                <p class="mail-onay-not">Mesaj sunucu tarafından kabul EDİLMEDİ; aynı içerikle yeniden denenebilir.</p>
                <button class="btn btn-primary" name="islem" value="cevap_tekrar" type="submit">Tekrar dene</button></form>
        <?php elseif ($os === 'unknown'): ?>
            <div class="mail-uyari"><strong>Belirsiz durum:</strong> mesaj sunucuya iletilmiş olabilir. Sistem OTOMATİK TEKRAR GÖNDERMEZ. Gönderilmiş klasörünü ya da alıcıyı kontrol edip karar verin.</div>
            <?php if ($sendYetki): ?>
            <form method="post" class="mail-satir-form"><?= $ortakAlan ?>
                <button class="btn" name="islem" value="cevap_belirsiz_gonderildi" type="submit" data-onay="Mesajın alıcıya ULAŞTIĞINI doğruladınız mı? Kayıt &quot;gönderildi&quot; olarak kapanır.">Gönderildi (doğruladım)</button>
                <button class="btn" name="islem" value="cevap_belirsiz_gonderilmedi" type="submit" data-onay="Mesajın GÖNDERİLMEDİĞİNİ doğruladınız mı? Mesaj aslında gittiyse alıcıya ikinci kez ulaşır.">Gönderilmedi — tekrar denemeye izin ver</button></form>
            <?php endif; ?>
        <?php endif; ?>
        <?php if (in_array($os, ['translated', 'approved', 'failed'], true) && $yazYetki): ?>
        <form method="post" class="mail-satir-form mail-ara-bosluk"><?= $ortakAlan ?><button class="btn" name="islem" value="cevap_iptal" type="submit" data-onay="Bu ileti iptal edilsin mi? İptal edilen ileti gönderilemez.">İletiyi iptal et</button></form>
        <?php endif; ?>
    <?php elseif (!$m): ?>
        <div class="mail-okuyucu-bos"><p>Okumak için bir mail seçin.</p><?php if ($yazYetki): ?><p><a class="btn" href="<?= h($url(['yaz' => 'new', 'm' => null])) ?>">✏ Yeni mail</a></p><?php endif; ?></div>
    <?php else:
        $uzakVar = $m['body_html_safe'] !== null && str_contains((string)$m['body_html_safe'], 'data-blocked-src');
        $cevapAcik = $cevapYetki && $cevapSebep === '';
        $kaliciSor = ($_GET['kalici'] ?? '') === '1';
    ?>
        <div class="mail-okuyucu-arac">
            <a class="btn btn-geri mail-geri" href="<?= h($url(['m' => null])) ?>">← Liste</a>
            <?php if ($cevapAcik): ?>
            <a class="btn btn-primary" href="<?= h($url(['yaz' => 'reply'])) ?>">↩ Yanıtla</a>
            <a class="btn" href="<?= h($url(['yaz' => 'replyall'])) ?>" title="Tümünü yanıtla" aria-label="Tümünü yanıtla">↩↩<span class="mail-gizli-dar"> Tümünü yanıtla</span></a>
            <?php endif; ?>
            <?php if ($yazYetki): ?><a class="btn" href="<?= h($url(['yaz' => 'forward'])) ?>" title="İlet" aria-label="İlet">➥<span class="mail-gizli-dar"> İlet</span></a><?php endif; ?>
            <form method="post" class="mail-satir-form mail-arac-form">
                <?= $gizliAlanlar() ?><input type="hidden" name="m" value="<?= (int)$m['id'] ?>">
                <button class="btn" name="islem" value="<?= (int)$m['is_read'] === 1 ? 'okunmadi' : 'okundu' ?>" type="submit" title="<?= (int)$m['is_read'] === 1 ? 'Okunmadı yap' : 'Okundu yap' ?>" aria-label="<?= (int)$m['is_read'] === 1 ? 'Okunmadı yap' : 'Okundu yap' ?>"><?= (int)$m['is_read'] === 1 ? '●' : '✉' ?><span class="mail-gizli-dar"> <?= (int)$m['is_read'] === 1 ? 'Okunmadı yap' : 'Okundu yap' ?></span></button>
                <?php if ($v2): ?>
                <button class="btn" name="islem" value="<?= (int)$m['flagged'] === 1 ? 'yildiz_kaldir' : 'yildiz' ?>" type="submit" title="<?= (int)$m['flagged'] === 1 ? 'Yıldızı kaldır' : 'Yıldızla' ?>" aria-pressed="<?= (int)$m['flagged'] === 1 ? 'true' : 'false' ?>"><?= (int)$m['flagged'] === 1 ? '★' : '☆' ?></button>
                <span class="mail-tasi"><select name="hedef" aria-label="Taşınacak klasör"><option value="">Taşı…</option><?php
                    foreach ($hedefler[(int)$m['account_id']] ?? [] as $k) {
                        if ($k['name'] === $m['folder'] || $k['role'] === 'trash' || $k['role'] === 'drafts') continue;
                        echo '<option value="' . h('h' . (int)$m['account_id'] . ':' . $k['name']) . '">' . h($k['ad']) . '</option>';
                    } ?></select><button class="btn" name="islem" value="tasi" type="submit">Taşı</button></span>
                <?php if ($mRol === 'trash' || $kaliciSor): ?>
                <button class="btn mail-sil" name="islem" value="sil_kalici" type="submit" aria-label="Kalıcı sil" data-onay="Bu mail sunucudan KALICI olarak silinsin mi? Bu işlem geri alınamaz.">🗑<span class="mail-gizli-dar"> Kalıcı sil</span></button>
                <?php else: ?>
                <button class="btn mail-sil" name="islem" value="sil" type="submit" title="Çöp kutusuna taşı" aria-label="Sil">🗑<span class="mail-gizli-dar"> Sil</span></button>
                <?php endif; ?>
                <?php endif; ?>
                <?php if ($cevapYetki && $mRol === 'inbox'): ?>
                <?php $cvEt = $m['replied_at'] === null && (int)$m['needs_reply'] === 1 ? 'Cevaplandı say' : 'Cevap bekliyor say'; ?>
                <button class="btn" name="islem" value="<?= $m['replied_at'] === null && (int)$m['needs_reply'] === 1 ? 'cevaplandi' : 'cevap_bekliyor' ?>" type="submit" title="<?= h($cvEt) ?>" aria-label="<?= h($cvEt) ?>">
                    <?= $m['replied_at'] === null && (int)$m['needs_reply'] === 1 ? '✔' : '↺' ?><span class="mail-gizli-dar"> <?= h($cvEt) ?></span></button>
                <?php endif; ?>
            </form>
            <?php if (can_beyan('create') && can_beyan('source.write')): /* Dalga 3A: mail_beyan_taslak_yetkisi() ile AYNI kapı; yalnız mail id'si POST edilir, kaydetmez */ ?>
            <form method="post" action="mail_beyan_taslak.php" class="mail-satir-form">
                <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>"><input type="hidden" name="m" value="<?= (int)$m['id'] ?>">
                <button class="btn" id="mailBeyanTaslak" type="submit" title="Mail metniyle yeni beyan formu açar; hiçbir şey kaydedilmez, kaydetmeden önce gözden geçirirsiniz">📝 Beyan Taslağı Oluştur</button>
            </form>
            <?php endif; ?>
        </div>

        <h2 class="mail-okuyucu-konu"><?= h($m['subject'] ?: '(konu yok)') ?></h2>
        <dl class="mail-meta">
            <dt>Kimden</dt><dd><?= h(mail_gonderen_adi($m)) ?><?php if ($m['from_name'] !== '' && $m['from_addr'] !== ''): ?> &lt;<?= h($m['from_addr']) ?>&gt;<?php endif; ?></dd>
            <dt>Kime</dt><dd><?= h($adresler($m['to_list'])) ?></dd>
            <?php if ($m['cc_list']): ?><dt>Cc</dt><dd><?= h($adresler($m['cc_list'])) ?></dd><?php endif; ?>
            <dt>Tarih</dt><dd><?= h(date('d.m.Y H:i', strtotime((string)$m['received_at']))) ?> · <?= h($etiketler[(int)$m['account_id']] ?? '') ?><?= $mRol !== 'inbox' ? ' · ' . h(mail_klasor_rolleri()[$mRol] ?? (string)$m['folder']) : '' ?></dd>
        </dl>
        <?php if ($cevapYetki && $cevapSebep !== ''): ?><p class="mail-ince mail-cevap-yok">Yanıt yazılamıyor: <?= h($cevapSebep) ?></p><?php endif; ?>

        <?php if ($m['ekler']): ?>
        <ul class="mail-ekler" aria-label="Ekler">
            <?php foreach ($m['ekler'] as $e): $teh = mail_ek_tehlikeli((string)$e['filename'], (string)$e['mime']); ?>
            <li>📎 <a href="mail_ek.php?m=<?= (int)$m['id'] ?>&amp;p=<?= h((string)$e['part']) ?>"<?= $teh ? ' data-tehlikeli="1"' : '' ?>><?= h($e['filename']) ?></a>
                <span class="mail-ek-boyut"><?= h(mail_boyut_fmt((int)$e['size'])) ?></span>
                <?php if ($teh): ?><span class="mail-durum mail-durum--failed" title="Çalıştırılabilir ya da aktif içerik olabilir">⚠ riskli tür</span><?php endif; ?></li>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>

        <?php if ((int)$m['body_truncated'] === 1): ?><div class="mail-uyari">Bu mail çok büyük olduğu için içeriğin yalnız bir kısmı alındı.</div><?php endif; ?>
        <?php if ($m['body_html_safe'] !== null && $m['body_html_safe'] !== ''): ?>
            <?php if ($uzakVar && !$uzakGorsel): ?>
            <div class="mail-bilgi">Uzak görseller engellendi (izleme pikseli olabilir). <a class="btn btn-sm" href="<?= h($url(['img' => 1])) ?>">Görselleri göster</a></div>
            <?php endif; ?>
            <iframe class="mail-govde" sandbox="allow-popups allow-popups-to-escape-sandbox" referrerpolicy="no-referrer" loading="lazy"
                    title="Mail içeriği" srcdoc="<?= h(mail_html_iframe_srcdoc((string)$m['body_html_safe'], $uzakGorsel)) ?>"></iframe>
        <?php else: ?>
            <pre class="mail-metin mail-metin--ham"><?= h($m['body_text']) ?></pre>
        <?php endif; ?>

        <?php if ($thread): ?>
        <details class="mail-thread"><summary>Konuşmadaki diğer mailler (<?= count($thread) ?>)</summary>
            <ul><?php foreach ($thread as $t): ?>
                <li><a href="<?= h($url(['m' => (int)$t['id']])) ?>"><?= h(mail_gonderen_adi($t)) ?> — <?= h($t['subject'] ?: '(konu yok)') ?></a>
                    <span class="mail-zaman"><?= h(mail_zaman_fmt($t['received_at'])) ?></span></li>
            <?php endforeach; ?></ul>
        </details>
        <?php endif; ?>
    <?php endif; ?>
    </section>
    </div>
<?php endif; ?>

</div>
</div>
<?php mail_scripts(); render_footer(); ?>
