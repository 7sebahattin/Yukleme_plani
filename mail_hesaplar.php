<?php
// =========================================================
// mail_hesaplar.php — Mail hesapları (yalnız can_mail('admin'))
// Şifreler yalnız yazılır: forma ASLA geri basılmaz, boş bırakmak = değiştirme.
// Kimlik bilgisi AES-256-GCM ile şifrelenir (config/mail_core.php).
// Başarılı POST → PRG (set_flash + yönlendirme): yenileme işlemi tekrarlamaz. Doğrulama hatasında yönlendirme YOK
// (girilen değerler formda kalır, şifreler hariç).
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/mail_core.php';
require_once __DIR__ . '/config/mail_imap.php';
require_once __DIR__ . '/config/mail_mime.php';
require_once __DIR__ . '/config/mail_sync.php';
require_once __DIR__ . '/config/mail_view.php';
require_once __DIR__ . '/config/mail_translate.php';
$auth_user = require_login();
require_mail('admin');
mail_no_store();

$pdo   = db();
$uid   = (int)$auth_user['id'];
$hazir = mail_sema_hazir($pdo);
$hatalar = [];

$kullanicilar = [];
try {
    $kullanicilar = $pdo->query("SELECT id, username, display_name FROM users WHERE is_active = 1 ORDER BY username")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) { $kullanicilar = []; }

$duzenleId = isset($_GET['duzenle']) ? (int)$_GET['duzenle'] : 0;
$geriDon = 'mail_hesaplar.php' . ($duzenleId > 0 ? '?duzenle=' . $duzenleId : '');   // PRG hedefi: aynı düzenleme bağlamı
$postAtanan = null;   // doğrulama hatasında kullanıcının işaretlediği erişim listesi (DB'den DEĞİL, POST'tan doldurulur)

if ($hazir && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check($_POST['csrf'] ?? null);
    $islem = (string)($_POST['islem'] ?? '');
    $id = isset($_POST['id']) && $_POST['id'] !== '' ? (int)$_POST['id'] : null;

    if ($islem === 'kaydet') {
        $eski = $id !== null ? mail_hesap_goster($id, $pdo) : null;
        $eskiAtanan = $id !== null ? mail_hesap_kullanicilari($id, $pdo) : [];
        $atamaGonderildi = !empty($_POST['kullanicilar_gonderildi']);
        $yeniAtanan = $eskiAtanan;
        // Kayıt + erişim ataması TEK transaction: biri başarısızsa hiçbiri yazılmaz (hesap var, atama yok yarı hâli oluşmaz).
        try {
            $pdo->beginTransaction();
            $r = mail_hesap_kaydet($_POST, $id, $uid, $pdo);
            if ($r['ok'] && $atamaGonderildi) {
                $secili = array_map('intval', (array)($_POST['kullanicilar'] ?? []));
                $gorunen = array_map('intval', array_column($kullanicilar, 'id'));
                // Formda görünmeyen (pasif) kullanıcıların mevcut ataması sessizce silinmez.
                $yeniAtanan = array_values(array_unique(array_merge(array_intersect($secili, $gorunen), array_diff($eskiAtanan, $gorunen))));
                sort($yeniAtanan);
                mail_hesap_kullanici_ata($r['id'], $yeniAtanan, $pdo);
            }
            if ($r['ok']) $pdo->commit(); elseif ($pdo->inTransaction()) $pdo->rollBack();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('[mail_hesaplar kaydet] ' . mail_redact($e->getMessage()));
            $r = ['ok' => false, 'id' => 0, 'hatalar' => ['Hesap kaydedilemedi.']];
        }
        if ($r['ok']) {
            // Audit: değişen ŞİFRESİZ alanlar eski→yeni, erişim değişimi (kullanıcı id), şifre için yalnız "hangi alan değişti" (değer YOK).
            $fark = mail_hesap_audit_fark($eski, mail_hesap_goster($r['id'], $pdo));
            $yeniDeg = $fark['yeni'];
            $yeniDeg['sifre_degisti'] = array_values(array_filter(MAIL_SIFRE_ALANLARI, static fn($a) => ($_POST[$a] ?? '') !== ''));
            $eklenen = array_values(array_diff($yeniAtanan, $eskiAtanan)); $cikarilan = array_values(array_diff($eskiAtanan, $yeniAtanan));
            if ($eklenen || $cikarilan) $yeniDeg['erisim'] = ['eklenen' => $eklenen, 'cikarilan' => $cikarilan];
            audit_log_event($id === null ? 'mail_account_create' : 'mail_account_update', 'mail_accounts', $r['id'], $eski === null ? null : $fark['eski'], $yeniDeg);
            set_flash('success', $id === null ? 'Hesap eklendi.' : 'Hesap güncellendi.');
            mail_yonlendir($id === null ? 'mail_hesaplar.php' : 'mail_hesaplar.php?duzenle=' . (int)$r['id']);
        }
        $hatalar = $r['hatalar'];
        if ($atamaGonderildi) $postAtanan = array_map('intval', (array)($_POST['kullanicilar'] ?? []));
    } elseif ($islem === 'test' && $id !== null) {
        // Salt okunur: bağlan + giriş + klasörü aç (EXAMINE). Sunucuda hiçbir şey değişmez.
        $t = mail_imap_test($pdo, $id);
        audit_log_event('mail_account_test', 'mail_accounts', $id, null, ['sonuc' => $t['ok'] ? 'ok' : 'hata']);
        set_flash($t['ok'] ? 'success' : 'error', $t['ok'] ? $t['mesaj'] : 'IMAP testi başarısız: ' . $t['mesaj']);
        mail_yonlendir($geriDon);
    } elseif ($islem === 'durum' && $id !== null) {
        // Hedef durum istekle GELİR (1 - is_active çevirmesi değil): sayfa yenilenip POST tekrarlansa da sonuç aynı kalır.
        $hedef = (string)($_POST['hedef'] ?? '');
        $mevcut = mail_hesap_goster($id, $pdo);
        if (!in_array($hedef, ['0', '1'], true) || $mevcut === null) {
            set_flash('error', $mevcut === null ? 'Hesap bulunamadı.' : 'Geçersiz istek.');
        } elseif ((int)$mevcut['is_active'] === (int)$hedef) {
            set_flash('success', 'Hesap zaten ' . ($hedef === '1' ? 'aktif' : 'pasif') . '.');
        } else {
            $pdo->prepare('UPDATE mail_accounts SET is_active = ?, updated_at = ? WHERE id = ?')->execute([(int)$hedef, date('Y-m-d H:i:s'), $id]);
            audit_log_event('mail_account_toggle', 'mail_accounts', $id, ['is_active' => (int)$mevcut['is_active']], ['is_active' => (int)$hedef]);
            set_flash('success', $hedef === '1' ? 'Hesap aktifleştirildi.' : 'Hesap pasifleştirildi.');
        }
        mail_yonlendir($geriDon);
    } elseif ($islem === 'deepseek_test') {
        // Yalnız mail.admin + CSRF. GERÇEK MÜŞTERİ VERİSİ gönderilmez; sabit örnek.
        $p = mail_ceviri_saglayici();
        if ($p === null || $p->ad() !== 'deepseek') {
            set_flash('error', 'DeepSeek anahtarı/sağlayıcısı henüz yapılandırılmamış.');
        } else {
            try {
                $r = $p->cevir('Good morning.', 'en', 'tr');
                set_flash('success', 'DeepSeek bağlantısı başarılı. Örnek çeviri: ' . mb_substr(mail_redact((string)$r['metin']), 0, 120));
                audit_log_event('mail_translation_test', 'mail_translate', null, null, ['saglayici' => 'deepseek', 'sonuc' => 'ok']);
            } catch (MailTranslateException $e) {
                set_flash('error', 'DeepSeek testi başarısız: ' . mb_substr(mail_redact($e->getMessage()), 0, 180));
                audit_log_event('mail_translation_test', 'mail_translate', null, null, ['saglayici' => 'deepseek', 'sonuc' => 'hata', 'tur' => $e->kind]);
            }
        }
        mail_yonlendir($geriDon);
    }
}

$duzenle = null;
if ($hazir && $duzenleId > 0) $duzenle = mail_hesap_goster($duzenleId, $pdo);
if ($hazir && $hatalar && $duzenle === null && ($_POST['islem'] ?? '') === 'kaydet' && ($_POST['id'] ?? '') !== '') $duzenle = mail_hesap_goster((int)$_POST['id'], $pdo);   // hatalı düzenleme gönderimi düzenleme modunda kalır
$liste = $hazir ? $pdo->query("SELECT id, label, email, is_active FROM mail_accounts ORDER BY label")->fetchAll(PDO::FETCH_ASSOC) : [];
$atananlar = $duzenle ? mail_hesap_kullanicilari((int)$duzenle['id'], $pdo) : [];
$f = $duzenle ?? ['label'=>'','email'=>'','display_name'=>'','imap_host'=>'','imap_port'=>993,'imap_security'=>'ssl','imap_user'=>'',
    'smtp_host'=>'','smtp_port'=>465,'smtp_security'=>'ssl','smtp_user'=>'','reply_to'=>'','sync_folder'=>'INBOX','sent_folder'=>'',
    'append_sent'=>0,'initial_days'=>30,'translate_enabled'=>0,'target_lang'=>'tr','imap_pass_var'=>0,'smtp_pass_var'=>0];
if ($hatalar && ($_POST['islem'] ?? '') === 'kaydet') {
    // Doğrulama hatasında yazılanlar kaybolmasın — ŞİFRELER hariç (forma ASLA geri basılmaz).
    $f = array_merge($f, array_diff_key($_POST, array_flip(['imap_pass', 'smtp_pass', 'csrf'])));
    // İşaretlenmemiş kutu POST'ta HİÇ gelmez → DB değeri geri dolardı; kutuları ve erişim listesini gönderilen forma göre doldur.
    $f['append_sent'] = !empty($_POST['append_sent']) ? 1 : 0;
    $f['translate_enabled'] = !empty($_POST['translate_enabled']) ? 1 : 0;
    if ($postAtanan !== null) $atananlar = $postAtanan;
}
$v = static fn(string $k) => h((string)($f[$k] ?? ''));

render_header('Mail Hesapları');
mail_assets();   // mail.css: hesap satırı mobil kart düzeni, durum rozetleri (.mail-durum) ve bilgi kutuları
?>
<div class="mail-kap">
    <p><a class="btn btn-geri" href="mail.php">← Mail Merkezi</a></p>
    <h1 style="margin:0 0 12px">Mail Hesapları</h1>
    <?php render_flash(); ?>

    <?php if (!$hazir): ?>

    <div class="card" style="padding:16px"><p>Önce <a href="migrate.php">migrate.php</a> üzerinden Mail tablolarını kurun.</p></div>
    <?php else: ?>
    <?php if (!mail_crypto_hazir()): ?>
    <div class="card" style="padding:12px;border-left:4px solid var(--warn,#d97706);margin-bottom:12px">
        <strong>MAIL_MASTER_KEY tanımlı/geçerli değil.</strong> Hesap kaydedilemez. Anahtarı üretmek için sunucuda:
        <code>php -r 'echo base64_encode(random_bytes(32)),"\n";'</code> ve çıktıyı <code>config/local.php</code> içine
        <code>define('MAIL_MASTER_KEY', '…');</code> olarak yazın. Anahtar git'e girmez.
    </div>
    <?php endif; ?>
    <?php foreach (mail_yapilandirma_uyarilari($pdo) as $uy): if ($uy['mesaj'] === '' || ($uy['seviye'] === 'hata' && !mail_crypto_hazir())) continue; ?>
    <div class="card" style="padding:10px;margin-bottom:8px;border-left:4px solid <?= $uy['seviye'] === 'hata' ? '#dc2626' : ($uy['seviye'] === 'uyari' ? '#d97706' : '#2563eb') ?>;overflow-wrap:anywhere"><?= h($uy['mesaj']) ?><?php if (!empty($uy['komut'])): ?><code class="mail-komut"><?= h($uy['komut']) ?></code><?php endif; ?></div>
    <?php endforeach; ?>
    <?php foreach ($hatalar as $e): ?><div class="card" style="padding:10px;margin-bottom:8px;border-left:4px solid #dc2626"><?= h($e) ?></div><?php endforeach; ?>

    <div class="table-wrap" style="margin-bottom:16px">
        <table class="table mail-hesap-tablo">
            <thead><tr><th>Etiket</th><th>Adres</th><th>Durum</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($liste as $a): ?>
                <tr>
                    <td><?= h($a['label']) ?></td><td><?= h($a['email']) ?></td>
                    <td><?= (int)$a['is_active'] === 1 ? 'Aktif' : 'Pasif' ?></td>
                    <td><div class="mail-hesap-eylem">
                        <a class="btn" href="mail_hesaplar.php?duzenle=<?= (int)$a['id'] ?>">Düzenle</a>
                        <form method="post">
                            <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
                            <input type="hidden" name="islem" value="test">
                            <input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
                            <button class="btn" type="submit">Bağlantıyı Test Et</button>
                        </form>
                        <form method="post">
                            <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
                            <input type="hidden" name="islem" value="durum">
                            <input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
                            <input type="hidden" name="hedef" value="<?= (int)$a['is_active'] === 1 ? '0' : '1' ?>">
                            <button class="btn" type="submit"<?= (int)$a['is_active'] === 1 ? ' data-onay="Hesap pasifleştirilsin mi? Senkron ve cevap gönderimi durur; atanmış kullanıcılar hesabı göremez."' : '' ?>><?= (int)$a['is_active'] === 1 ? 'Pasifleştir' : 'Aktifleştir' ?></button>
                        </form>
                    </div></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$liste): ?><tr><td colspan="4">Henüz hesap yok.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>

    <?php if (mail_ceviri_saglayici()?->ad() === 'deepseek'): ?>
    <div class="card" style="padding:12px 16px;margin-bottom:16px">
        <strong>DeepSeek Çeviri Bağlantı Testi</strong>
        <p class="mail-bilgi" style="margin:8px 0">Yalnız "Good morning." adlı örnek metin DeepSeek'e gönderilir; gerçek mail içeriği veya şifre gönderilmez. Küçük miktarda API token ücreti oluşabilir.</p>
        <form method="post">
            <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
            <input type="hidden" name="islem" value="deepseek_test">
            <button class="btn" type="submit">DeepSeek Bağlantısını Test Et</button>
        </form>
    </div>
    <?php endif; ?>

    <?php $sg = mail_sync_gunluk_getir($pdo, 20); ?>
    <details class="card" style="padding:12px 16px;margin-bottom:16px" id="mail-sync-gunluk">
        <summary><strong>Senkron durumu ve günlüğü</strong>
            <?php $sorunlu = count(array_filter($sg['durum'], fn($d) => (int)$d['is_active'] === 1 && (int)($d['consecutive_failures'] ?? 0) > 0)); ?>
            <?php if ($sorunlu > 0): ?><span class="mail-durum mail-durum--failed"><?= $sorunlu ?> hesapta hata</span><?php endif; ?></summary>
        <div class="table-wrap" style="margin-top:10px"><table class="table">
            <thead><tr><th>Hesap</th><th>Son başarılı</th><th>Art arda hata</th><th>Sonraki deneme</th><th>Son hata</th></tr></thead><tbody>
            <?php foreach ($sg['durum'] as $d): $n = (int)($d['consecutive_failures'] ?? 0); ?>
                <tr><td><?= h($d['label']) ?></td><td><?= h($d['last_ok_at'] ?? '—') ?></td><td><?= $n ?></td>
                    <td><?= $n >= 3 && $d['last_sync_at'] ? h(date('Y-m-d H:i', strtotime((string)$d['last_sync_at']) + (int)$d['bekleme_sn'])) : '—' ?></td>
                    <td><?= h($d['last_error'] ?? '—') ?><?php if (!empty($d['sent_error'])): ?><br>Gönderilenler klasörü: <?= h($d['sent_error']) ?><?php endif; ?></td></tr>
            <?php endforeach; ?>
            <?php if (!$sg['durum']): ?><tr><td colspan="5">Hesap yok.</td></tr><?php endif; ?>
            </tbody></table></div>
        <div class="table-wrap" style="margin-top:10px"><table class="table">
            <thead><tr><th>Başlangıç</th><th>Hesap</th><th>Durum</th><th>Çekilen</th><th>Eklenen</th><th>Atlanan</th><th>Hata</th></tr></thead><tbody>
            <?php foreach ($sg['gunluk'] as $g): ?>
                <tr><td><?= h($g['started_at']) ?></td><td><?= h($g['label'] ?? '—') ?></td><td><?= h($g['status']) ?></td>
                    <td><?= (int)$g['fetched'] ?></td><td><?= (int)$g['inserted'] ?></td><td><?= (int)$g['skipped'] ?></td><td><?= h($g['error'] ?? '') ?></td></tr>
            <?php endforeach; ?>
            <?php if (!$sg['gunluk']): ?><tr><td colspan="7">Henüz senkron çalışmadı.</td></tr><?php endif; ?>
            </tbody></table></div>
        <p class="mail-bilgi" style="margin:8px 0 0">Art arda 3+ hatada otomatik geri çekilme uygulanır (5 dk → en çok 6 sa); "Şimdi senkronla" bunu atlar. Günlük 30 gün saklanır.</p>
    </details>

    <div class="card" style="padding:16px">
        <h2 style="margin-top:0"><?= $duzenle ? 'Hesabı Düzenle' : 'Yeni Hesap' ?></h2>
        <form method="post" autocomplete="off">
            <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
            <input type="hidden" name="islem" value="kaydet">
            <input type="hidden" name="kullanicilar_gonderildi" value="1">
            <?php if ($duzenle): ?><input type="hidden" name="id" value="<?= (int)$duzenle['id'] ?>"><?php endif; ?>

            <div class="form-group"><label>Etiket</label><input type="text" name="label" maxlength="100" required value="<?= $v('label') ?>"></div>
            <div class="form-group"><label>E-posta adresi (From)</label><input type="email" name="email" maxlength="190" required value="<?= $v('email') ?>"></div>
            <div class="form-group"><label>Gönderen adı</label><input type="text" name="display_name" maxlength="150" value="<?= $v('display_name') ?>"></div>
            <div class="form-group"><label>Reply-To (isteğe bağlı)</label><input type="email" name="reply_to" maxlength="190" value="<?= $v('reply_to') ?>"></div>

            <h3>Gelen (IMAP)</h3>
            <div class="form-group"><label>Sunucu</label><input type="text" name="imap_host" data-buyuk-harf="hayir" required value="<?= $v('imap_host') ?>"></div>
            <div class="form-group"><label>Port</label><input type="number" name="imap_port" value="<?= $v('imap_port') ?>"></div>
            <div class="form-group"><label>Güvenlik</label>
                <select name="imap_security"><?php foreach (mail_guvenlik_modlari() as $m): ?><option value="<?= h($m) ?>"<?= $f['imap_security'] === $m ? ' selected' : '' ?>><?= h($m) ?></option><?php endforeach; ?></select></div>
            <div class="form-group"><label>Kullanıcı adı</label><input type="text" name="imap_user" data-buyuk-harf="hayir" required autocomplete="off" value="<?= $v('imap_user') ?>"></div>
            <div class="form-group"><label>Şifre <?= !empty($f['imap_pass_var']) ? '(kayıtlı — değiştirmek için yazın)' : '' ?></label>
                <input type="password" name="imap_pass" autocomplete="new-password" value=""></div>
            <div class="form-group"><label>Senkron klasörü</label><input type="text" name="sync_folder" data-buyuk-harf="hayir" value="<?= $v('sync_folder') ?>"></div>
            <div class="form-group"><label>İlk senkronda kaç gün geriye</label><input type="number" name="initial_days" min="1" max="365" value="<?= $v('initial_days') ?>"></div>

            <h3>Giden (SMTP)</h3>
            <div class="form-group"><label>Sunucu</label><input type="text" name="smtp_host" data-buyuk-harf="hayir" required value="<?= $v('smtp_host') ?>"></div>
            <div class="form-group"><label>Port</label><input type="number" name="smtp_port" value="<?= $v('smtp_port') ?>"></div>
            <div class="form-group"><label>Güvenlik</label>
                <select name="smtp_security"><?php foreach (mail_guvenlik_modlari() as $m): ?><option value="<?= h($m) ?>"<?= $f['smtp_security'] === $m ? ' selected' : '' ?>><?= h($m) ?></option><?php endforeach; ?></select></div>
            <div class="form-group"><label>Kullanıcı adı</label><input type="text" name="smtp_user" data-buyuk-harf="hayir" required autocomplete="off" value="<?= $v('smtp_user') ?>"></div>
            <div class="form-group"><label>Şifre <?= !empty($f['smtp_pass_var']) ? '(kayıtlı — değiştirmek için yazın)' : '' ?></label>
                <input type="password" name="smtp_pass" autocomplete="new-password" value=""></div>
            <div class="form-group"><label>Gönderilenler klasörü (isteğe bağlı)</label><input type="text" name="sent_folder" data-buyuk-harf="hayir" value="<?= $v('sent_folder') ?>"></div>
            <div class="form-group"><label><input type="checkbox" name="append_sent" value="1"<?= !empty($f['append_sent']) ? ' checked' : '' ?>> Gönderilen kopyayı IMAP Gönderilenler'e yaz</label></div>

            <h3>Çeviri</h3>
            <p class="mail-ince"><strong>Sağlayıcı (sunucu ayarı):</strong> <?= h(mail_ceviri_yapilandirma_ozeti()) ?>
                <?php $cd = mail_ceviri_durum_oku(); if ($cd): ?><br>Son kuyruk çalışması: <?= h((string)$cd['zaman']) ?> — durum: <?= h((string)$cd['durum']) ?><?= !empty($cd['mesaj']) ? ' (' . h((string)$cd['mesaj']) . ')' : '' ?><?php endif; ?>
                <?php $ku = mail_ceviri_kullanim_ozeti(); $kf = static fn(array $c): string => number_format($c['karakter'], 0, ',', '.') . ' karakter · ' . number_format($c['giris'] + $c['cikis'], 0, ',', '.') . ' token · ' . $c['cagri'] . ' çağrı' . ($c['hata'] > 0 ? ' (' . $c['hata'] . ' hatalı)' : ''); ?>
                <br><strong>Çeviri kullanımı</strong> — bugün: <?= h($kf($ku['bugun'])) ?> · bu ay: <?= h($kf($ku['ay'])) ?> · günlük sınır: <?= $ku['limit'] > 0 ? h(number_format($ku['limit'], 0, ',', '.')) . ' karakter (kalan ' . h(number_format((int)$ku['kalan'], 0, ',', '.')) . ')' : 'yok' ?>
                <br>Sağlayıcı <code>config/local.php</code> içinden seçilir (bkz. docs/MAIL_CENTER_AGENT_BRIDGE.md); anahtar buraya yazılmaz. Günlük sınır: <code>MAIL_TRANSLATE_GUNLUK_LIMIT</code> (karakter; token yalnız DeepSeek bildirir).</p>
            <div class="form-group"><label><input type="checkbox" name="translate_enabled" value="1"<?= !empty($f['translate_enabled']) ? ' checked' : '' ?>> Bu hesapta çeviriye izin ver — mail yalnız "Türkçeye çevir"e basınca (otomatik değil) üçüncü taraf çeviri servisine gönderilir (adres/başlık/ek hariç); sağlayıcı ayrıca sunucu ayarından açılmalıdır</label></div>
            <div class="form-group"><label>Hedef dil</label><input type="text" name="target_lang" data-buyuk-harf="hayir" maxlength="10" value="<?= $v('target_lang') ?>"></div>

            <h3>Erişebilecek kullanıcılar</h3>
            <p class="mail-ince">Seçilmeyen kullanıcılar bu hesabı GÖRMEZ (yöneticiler hariç).</p>
            <?php foreach ($kullanicilar as $k): $okur = mail_kullanici_okuyabilir_mi((int)$k['id'], $pdo); ?>
            <div class="form-group"><label><input type="checkbox" name="kullanicilar[]" value="<?= (int)$k['id'] ?>"<?= in_array((int)$k['id'], $atananlar, true) ? ' checked' : '' ?>>
                <?= h($k['display_name'] ?: $k['username']) ?>
                <?php if ($okur === false): ?><span class="mail-durum mail-durum--failed" title="Bu kullanıcının rolünde mail.read yetkisi yok: hesap atansa bile Mail Merkezi'ni açamaz">mail.read yok</span><?php endif; ?></label></div>
            <?php endforeach; ?>

            <button class="btn btn-primary" type="submit">Kaydet</button>
        </form>
    </div>
    <?php endif; ?>
</div>
<?php mail_scripts(); render_footer(); ?>
