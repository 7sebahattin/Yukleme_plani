<?php
// =========================================================
// mail_hesaplar.php — Mail hesapları
//  • ŞİRKET İÇİ model (sahip kararı 2026-12-20): YALNIZ yönetici (can_mail('admin')) açar; tüm hesapları ekler / düzenler /
//    test eder / pasifleştirir. Roller'de mail.read olan HERKES tüm AKTİF hesapları görür — hesap başına kullanıcı ataması YOK.
//  • v2 şeması kuruluysa (mail_hesap_v2_mi): "Sipariş taramasına aç" (siparis_tara; OGL/Frugro işaretli kutuları otomatik tarar)
//    + "İmza" (signature) alanları.
// Şifreler yalnız yazılır: forma ASLA geri basılmaz, boş bırakmak = değiştirme.
// Kimlik bilgisi AES-256-GCM ile şifrelenir (config/mail_core.php).
// Başarılı POST → PRG (set_flash + yönlendirme): yenileme işlemi tekrarlamaz. Doğrulama hatasında yönlendirme YOK
// (girilen değerler formda kalır, şifreler hariç).
// Çeviri (DeepSeek vb.) bölümü KALDIRILDI (sahip kararı 2026-12-19).
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/mail_core.php';
require_once __DIR__ . '/config/mail_imap.php';
require_once __DIR__ . '/config/mail_mime.php';
require_once __DIR__ . '/config/mail_sync.php';
require_once __DIR__ . '/config/mail_view.php';
require_once __DIR__ . '/config/siparis_mail.php';
$auth_user = require_login();
$pdo     = db();
$v2 = mail_hesap_v2_mi($pdo);   // siparis_tara + imza kolonları
require_mail('admin');
mail_no_store();

$uid      = (int)$auth_user['id'];
$hazir    = mail_sema_hazir($pdo);
$imzaVar  = mail_hesap_kolon_var($pdo, 'signature');
$hatalar  = [];
// v696: hiç işaret yokken eski seçimle taranan kutular (config/siparis_mail.php)
$eskiKutular = $v2 && $hazir && siparis_mail_eski_secim_mi($pdo) ? siparis_mail_kutu_idleri($pdo) : [];

$duzenleId = isset($_GET['duzenle']) ? (int)$_GET['duzenle'] : 0;
$geriDon = 'mail_hesaplar.php' . ($duzenleId > 0 ? '?duzenle=' . $duzenleId : '');   // PRG hedefi: aynı düzenleme bağlamı

if ($hazir && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check($_POST['csrf'] ?? null);
    $islem = (string)($_POST['islem'] ?? '');
    $id = isset($_POST['id']) && $_POST['id'] !== '' ? (int)$_POST['id'] : null;

    if ($islem === 'kaydet') {
        $eski = $id !== null ? mail_hesap_goster($id, $pdo) : null;
        try {
            $r = mail_hesap_kaydet($_POST, $id, $uid, $pdo);
        } catch (Throwable $e) {
            error_log('[mail_hesaplar kaydet] ' . mail_redact($e->getMessage()));
            $r = ['ok' => false, 'id' => 0, 'hatalar' => ['Hesap kaydedilemedi.']];
        }
        if ($r['ok']) {
            // Audit: değişen ŞİFRESİZ alanlar eski→yeni, şifre için yalnız "hangi alan değişti" (değer YOK). İmza METNİ yazılmaz: yalnız değişti bayrağı.
            $yeniSatir = mail_hesap_goster($r['id'], $pdo);
            $fark = mail_hesap_audit_fark($eski, $yeniSatir);
            $yeniDeg = $fark['yeni'];
            $yeniDeg['sifre_degisti'] = array_values(array_filter(MAIL_SIFRE_ALANLARI, static fn($a) => ($_POST[$a] ?? '') !== ''));
            if ($imzaVar && (string)($eski['signature'] ?? '') !== (string)($yeniSatir['signature'] ?? '')) $yeniDeg['imza_degisti'] = 1;
            audit_log_event($id === null ? 'mail_account_create' : 'mail_account_update', 'mail_accounts', $r['id'], $eski === null ? null : $fark['eski'], $yeniDeg);
            set_flash('success', $id === null ? 'Hesap eklendi.' : 'Hesap güncellendi.');
            mail_yonlendir($id === null ? 'mail_hesaplar.php' : 'mail_hesaplar.php?duzenle=' . (int)$r['id']);
        }
        $hatalar = $r['hatalar'];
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
    }
}

$duzenle = null;
if ($hazir && $duzenleId > 0) $duzenle = mail_hesap_goster($duzenleId, $pdo);
if ($hazir && $hatalar && $duzenle === null && ($_POST['islem'] ?? '') === 'kaydet' && ($_POST['id'] ?? '') !== '') $duzenle = mail_hesap_goster((int)$_POST['id'], $pdo);   // hatalı düzenleme gönderimi düzenleme modunda kalır
$liste = $hazir ? $pdo->query('SELECT id, label, email, is_active' . ($v2 ? ', siparis_tara' : '') . ' FROM mail_accounts ORDER BY label')->fetchAll(PDO::FETCH_ASSOC) : [];
$f = $duzenle ?? ['label'=>'','email'=>'','display_name'=>'','imap_host'=>'','imap_port'=>993,'imap_security'=>'ssl','imap_user'=>'',
    'smtp_host'=>'','smtp_port'=>465,'smtp_security'=>'ssl','smtp_user'=>'','reply_to'=>'','sync_folder'=>'INBOX','sent_folder'=>'',
    'append_sent'=>0,'initial_days'=>30,'siparis_tara'=>0,'signature'=>'','imap_pass_var'=>0,'smtp_pass_var'=>0];
if ($hatalar && ($_POST['islem'] ?? '') === 'kaydet') {
    // Doğrulama hatasında yazılanlar kaybolmasın — ŞİFRELER hariç (forma ASLA geri basılmaz).
    $f = array_merge($f, array_diff_key($_POST, array_flip(['imap_pass', 'smtp_pass', 'csrf'])));
    // İşaretlenmemiş kutu POST'ta HİÇ gelmez → DB değeri geri dolardı; kutuları gönderilen forma göre doldur.
    $f['append_sent'] = !empty($_POST['append_sent']) ? 1 : 0;
    $f['siparis_tara'] = !empty($_POST['siparis_tara']) ? 1 : 0;
}
$v = static fn(string $k) => h((string)($f[$k] ?? ''));

render_header('Mail Hesapları');
mail_assets();   // mail.css: hesap satırı mobil kart düzeni, durum rozetleri (.mail-durum) ve bilgi kutuları
?>
<div class="mail-kap">
    <p><a class="btn btn-geri" href="mail.php">← Mail Merkezi</a></p>
    <div class="page-head">
        <h1 style="margin:0">Mail Hesapları</h1>
        <p class="muted" style="margin:4px 0 0">Buraya eklenen AKTİF posta kutularını Roller'de Mail Merkezi izni olan tüm kullanıcılar görür.</p>
    </div>
    <?php render_flash(); ?>

    <?php if (!$hazir): ?>

    <div class="card" style="padding:16px"><p>Önce <a href="migrate.php">migrate.php</a> üzerinden Mail tablolarını kurun.</p></div>
    <?php else: ?>
    <?php if (!mail_crypto_hazir()): ?>
    <div class="card" style="padding:12px;border-left:4px solid var(--warn);margin-bottom:12px">
        <strong>MAIL_MASTER_KEY tanımlı/geçerli değil.</strong> Hesap kaydedilemez. Anahtarı üretmek için sunucuda:
        <code>php -r 'echo base64_encode(random_bytes(32)),"\n";'</code> ve çıktıyı <code>config/local.php</code> içine
        <code>define('MAIL_MASTER_KEY', '…');</code> olarak yazın. Anahtar git'e girmez.
    </div>
    <?php endif; ?>
    <?php foreach (mail_yapilandirma_uyarilari($pdo) as $uy): if ($uy['mesaj'] === '' || ($uy['seviye'] === 'hata' && !mail_crypto_hazir())) continue; ?>
    <div class="card" style="padding:10px;margin-bottom:8px;border-left:4px solid <?= $uy['seviye'] === 'hata' ? 'var(--danger)' : ($uy['seviye'] === 'uyari' ? 'var(--warn)' : 'var(--primary)') ?>;overflow-wrap:anywhere"><?= h($uy['mesaj']) ?><?php if (!empty($uy['komut'])): ?><code class="mail-komut"><?= h($uy['komut']) ?></code><?php endif; ?></div>
    <?php endforeach; ?>
    <?php foreach ($hatalar as $e): ?><div class="card" style="padding:10px;margin-bottom:8px;border-left:4px solid var(--danger)"><?= h($e) ?></div><?php endforeach; ?>

    <div class="table-wrap" style="margin-bottom:16px">
        <table class="data-table mail-hesap-tablo">
            <thead><tr><th>Etiket</th><th>Adres</th><th>Durum</th><?php if ($v2): ?><th>Sipariş taraması</th><?php endif; ?><th></th></tr></thead>
            <tbody>
            <?php foreach ($liste as $a): ?>
                <tr>
                    <td><?= h($a['label']) ?></td><td><?= h($a['email']) ?></td>
                    <td><?= (int)$a['is_active'] === 1 ? 'Aktif' : 'Pasif' ?></td>
                    <?php if ($v2): ?><td><?= (int)($a['siparis_tara'] ?? 0) === 1 ? 'Sipariş taramasına açık' : (in_array((int)$a['id'], $eskiKutular, true) ? 'İşaretsiz — önceki ayarla taranıyor' : 'Sipariş taramasına kapalı') ?></td><?php endif; ?>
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
                            <button class="btn" type="submit"<?= (int)$a['is_active'] === 1 ? ' data-onay="Hesap pasifleştirilsin mi? Senkron, mail gönderimi ve sipariş taraması durur; kullanıcılar hesabı göremez."' : '' ?>><?= (int)$a['is_active'] === 1 ? 'Pasifleştir' : 'Aktifleştir' ?></button>
                        </form>
                    </div></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$liste): ?><tr><td colspan="<?= $v2 ? 5 : 4 ?>">Henüz hesap yok. Aşağıdaki formdan şirket posta kutusunu ekleyin.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>

    <?php
    $sg = mail_sync_gunluk_getir($pdo, 20);
    ?>
    <details class="card" style="padding:12px 16px;margin-bottom:16px" id="mail-sync-gunluk">
        <summary><strong>Senkron durumu ve günlüğü</strong>
            <?php $sorunlu = count(array_filter($sg['durum'], fn($d) => (int)$d['is_active'] === 1 && (int)($d['consecutive_failures'] ?? 0) > 0)); ?>
            <?php if ($sorunlu > 0): ?><span class="mail-durum mail-durum--failed"><?= $sorunlu ?> hesapta hata</span><?php endif; ?></summary>
        <div class="table-wrap" style="margin-top:10px"><table class="data-table tablo-kart">
            <thead><tr><th>Hesap</th><th>Son başarılı</th><th>Art arda hata</th><th>Sonraki deneme</th><th>Son hata</th></tr></thead><tbody>
            <?php foreach ($sg['durum'] as $d): $n = (int)($d['consecutive_failures'] ?? 0); ?>
                <tr><td><?= h($d['label']) ?></td><td><?= h($d['last_ok_at'] ?? '—') ?></td><td><?= $n ?></td>
                    <td><?= $n >= 3 && $d['last_sync_at'] ? h(date('Y-m-d H:i', strtotime((string)$d['last_sync_at']) + (int)$d['bekleme_sn'])) : '—' ?></td>
                    <td><?= h($d['last_error'] ?? '—') ?><?php if (!empty($d['sent_error'])): ?><br>Gönderilenler klasörü: <?= h($d['sent_error']) ?><?php endif; ?></td></tr>
            <?php endforeach; ?>
            <?php if (!$sg['durum']): ?><tr><td colspan="5">Hesap yok.</td></tr><?php endif; ?>
            </tbody></table></div>
        <div class="table-wrap" style="margin-top:10px"><table class="data-table tablo-kart">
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
            <?php if ($duzenle): ?><input type="hidden" name="id" value="<?= (int)$duzenle['id'] ?>"><?php endif; ?>

            <div class="form-group"><label>Etiket</label><input type="text" name="label" maxlength="100" required value="<?= $v('label') ?>"></div>
            <div class="form-group"><label>E-posta adresi (From)</label><input type="email" name="email" maxlength="190" required value="<?= $v('email') ?>"></div>
            <div class="form-group"><label>Gönderen adı</label><input type="text" name="display_name" maxlength="150" data-buyuk-harf="hayir" value="<?= $v('display_name') ?>"></div>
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

            <?php if ($v2): ?>
            <h3>Sipariş ve imza</h3>
            <div class="form-group"><label><input type="checkbox" name="siparis_tara" value="1"<?= !empty($f['siparis_tara']) ? ' checked' : '' ?>> Sipariş taramasına aç</label>
                <p class="mail-ince" style="margin:4px 0 0">OGL / Frugro siparişleri bu kutudaki PDF / Excel eklerini otomatik okur (sipariş ayarlarında ayrıca kutu seçilmez).<?php if ($eskiKutular): ?> Şu an hiçbir kutu işaretli değil, önceki ayarda seçili kutular taranıyor; bir kutuyu işaretlediğinizde yalnız işaretli kutular taranır.<?php endif; ?></p></div>
            <?php if ($imzaVar): ?>
            <div class="form-group"><label>İmza</label><textarea name="signature" rows="4" maxlength="<?= MAIL_IMZA_MAX ?>" data-buyuk-harf="hayir"><?= $v('signature') ?></textarea></div>
            <?php endif; ?>
            <?php endif; ?>

            <button class="btn btn-primary" type="submit">Kaydet</button>
        </form>
    </div>
    <?php endif; ?>
</div>
<?php mail_scripts(); render_footer(); ?>
