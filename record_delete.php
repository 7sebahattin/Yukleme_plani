<?php
// =========================================================
// record_delete.php - Kayıt sil (FK CASCADE ile palet/materyaller de silinir)
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/sebo_yukleme_kayit.php';   // v693: yerel araç yükleme bağı (config/yerel_yukleme.php)
require_once __DIR__ . '/config/sebo_kopru_core.php';       // v706: SEBO'ya yazılmayı bekleyen yeni fiş
$auth_user = require_login();
require_perm('records.delete');

$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
role_require_record_access($id, 'delete');
if ($id <= 0) {
    set_flash('error', 'Geçersiz kayıt.');
    header('Location: records.php'); exit;
}

// v693: yüklemeye alınmış palet fişi silinmez. Araç yükleme fişinin kendisi silinince paletleri serbest kalır (v708; önceden silinemiyordu: Düzenle en az bir fiş ister).
if (yy_hazir(db())) {
    $_yy_ust = yy_fis_yuklemesi(db(), $id);
    if ($_yy_ust !== null) {
        set_flash('error', 'Bu palet fişi #' . $_yy_ust . ' numaralı araç yükleme fişine alınmış. Silmeden önce o yüklemeden çıkarın.');
        header('Location: records.php'); exit;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check($_POST['csrf'] ?? null);
    // Type, durum ve kilit bilgisini al
    $st_t = db()->prepare("SELECT type, durum, locked_at FROM loading_records WHERE id=:id");
    $st_t->execute([':id' => $id]);
    $st_t_row = $st_t->fetch();
    $rec_type = ($st_t_row['type'] ?? 'yukleme');
    $list_url = $rec_type === 'cikma' ? 'cikmalar.php' : 'records.php';

    // Kilitli kayıt kontrolü (POST)
    if ($st_t_row && (!empty($st_t_row['locked_at']) || $st_t_row['durum'] === 'yuklendi')) {
        if (!can('records.unlock')) {
            forbidden('Kilitli kayıtlar silinemez. Silmek için kilit açma yetkisi gereklidir. (records.unlock)');
        }
    }

    try {
        // Audit için silmeden önce kayıt detayını çek
        $_del_row = db()->prepare("SELECT firma, tarih, urun, alici, parti_no FROM loading_records WHERE id=:id");
        $_del_row->execute([':id' => $id]);
        $_audit_del = $_del_row->fetch() ?: null;

        db()->beginTransaction();   // kuyruktan alma, paletlerin serbest kalması ve silme birlikte olur ya da hiç olmaz
        if (yy_baslik_mi(db(), $id)) {   // v708: bekleyen SEBO işi kalkar, paletler yüklemeden önceki durumuna döner
            sebo_yn_vazgec(db(), $id, (int)($auth_user['id'] ?? 0));
            yy_cikar(db(), $id, yy_palet_kayitlari(db(), $id));
        }
        if (sebo_py_fis(db(), $id) !== null) sebo_py_vazgec(db(), $id, (int)($auth_user['id'] ?? 0));   // v706: kuyruktaki iş kalkar; yazılmaktaysa silinmez

        // v717: Bağlı Stok Kartları sarf çıkış fişlerini iptal et (eski material_stock_movements kaldırıldı)
        require_once __DIR__ . '/config/yukleme_stok_kopru.php';
        yukleme_stok_iptal(db(), $id, (int)($auth_user['id'] ?? 0), 'YÜKLEME KAYDI SİLİNDİ');
        db()->prepare("DELETE FROM loading_records WHERE id=:id")->execute([':id' => $id]);
        // v693: silinen boş araç yükleme fişinin işaret satırı ve kalmış bağ satırları da kalkar (aynı numara yeni kayda geçmesin).
        if (yy_hazir(db())) {
            db()->prepare('DELETE FROM `' . YY_PALET . '` WHERE yukleme_record_id = ?')->execute([$id]);
            db()->prepare('DELETE FROM `' . YY_KAYIT . '` WHERE loading_record_id = ?')->execute([$id]);
        }
        db()->commit();
        audit_log_event('delete', 'records', $id, $_audit_del ?: null);
        set_flash('success', 'Kayıt silindi (#' . $id . ').');
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        set_flash('error', 'Silme hatası: ' . $e->getMessage());
    }
    header('Location: ' . $list_url); exit;
}

// GET: onay ekranı (JS confirm zaten çıkar; bu sayfa fallback olarak da çalışır)
$st = db()->prepare("SELECT id, type, firma, alici, parti_no, created_at, durum, locked_at FROM loading_records WHERE id=:id");
$st->execute([':id' => $id]);
$rec = $st->fetch();
if (!$rec) { set_flash('error', 'Kayıt bulunamadı.'); header('Location: records.php'); exit; }

// Kilitli kayıt kontrolü (GET)
if (!empty($rec['locked_at']) || ($rec['durum'] ?? '') === 'yuklendi') {
    if (!can('records.unlock')) {
        forbidden('Kilitli kayıtlar silinemez. Silmek için kilit açma yetkisi gereklidir. (records.unlock)');
    }
}

$list_url = ($rec['type'] ?? 'yukleme') === 'cikma' ? 'cikmalar.php' : 'records.php';
$tot = record_totals($id);

render_header('Kaydı Sil');
?>
<div class="page-head"><h1>Kaydı Sil</h1></div>
<div class="card">
    <?php if (yy_baslik_mi(db(), $id)): ?>
    <p class="warn">Bu araç yükleme fişi kalıcı olarak silinecek. İçindeki <strong><?= count(yy_palet_kayitlari(db(), $id)) ?></strong> palet fişi silinmez, yeniden yüklenebilir hâle gelir.<?php
        $_fz_say = db()->prepare('SELECT COUNT(*) FROM loading_pallets WHERE loading_record_id = ?'); $_fz_say->execute([$id]); $_fz_say = (int)$_fz_say->fetchColumn();
        if ($_fz_say > 0): /* v748: palet fişsiz paletler yüklemenin kendisindedir, yüklemeyle silinir */ ?> Yüklemedeki <strong><?= $_fz_say ?></strong> palet fişsiz palet yüklemeyle birlikte silinir.<?php endif; ?></p>
    <?php else: ?>
    <p class="warn">Aşağıdaki kayıt ve <strong><?= (int)$tot['palet_count'] ?></strong> palet satırı kalıcı olarak silinecek. Bu işlem geri alınamaz.</p>
    <?php endif; ?>
    <ul class="info-list">
        <li><strong>ID:</strong> #<?= (int)$rec['id'] ?></li>
        <li><strong>Firma:</strong> <?= h($rec['firma']) ?></li>
        <li><strong>Alıcı:</strong> <?= h($rec['alici']) ?></li>
        <li><strong>Parti No:</strong> <?= h($rec['parti_no']) ?></li>
        <li><strong>Oluşturulma:</strong> <?= h(fmt_datetime($rec['created_at'])) ?></li>
    </ul>
    <form method="post" class="form-foot">
        <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
        <input type="hidden" name="id" value="<?= (int)$id ?>">
        <a class="btn btn-ghost" href="<?= h($list_url) ?>">Vazgeç</a>
        <button class="btn btn-danger btn-lg" type="submit">Evet, Sil</button>
    </form>
</div>
<?php render_footer(); ?>
