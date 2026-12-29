<?php
// =========================================================
// yukleme_palet_kaydet.php — v700: palet penceresinden TEK palet kaydı (POST → JSON). Pencere: Kayıt Görünümü (record_view.php?sebo=REF)
//   ve v767 Yükleme Planları ▸ listesi (yukleme_palet_pencere.php; cerceve=1 → bildirim listede yazar, oturuma mesaj bırakılmaz).
// record_edit.php'nin SEBO formuyla aynı kapılar ve aynı yazma yolu (ypsf_hazirla → ypsf_yaz): bağlı satır yerinde güncellenir,
// palet eklenmez / silinmez, SEBO'ya hiçbir şey yazılmaz. Başlık alanlarına dokunmaz.
// v767: bizde açılan araç yüklemesinin (yerel) paleti de kaydedilir: record_edit.php'nin yerel formuyla aynı kurallar.
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/calc.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/sebo_yukleme_kayit.php';
require_once __DIR__ . '/config/yp_sebo_form.php';
require_once __DIR__ . '/config/yp_baslik_kart.php';
require_once __DIR__ . '/config/sebo_yukleme_palet.php';
require_once __DIR__ . '/config/sebo_kopru_core.php';
require_login();
require_perm('records.edit');

header('Content-Type: application/json; charset=utf-8');
$yanit = static function (int $kod, array $v): never {
    http_response_code($kod);
    echo json_encode($v, JSON_UNESCAPED_UNICODE);
    exit;
};
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') $yanit(405, ['ok' => false, 'hata' => 'Yalnız kayıt isteği kabul edilir.']);
csrf_check($_POST['csrf'] ?? null);
session_write_close();   // oturum kilidi kayıt boyunca tutulmaz; set_flash() mesajı yazmak için oturumu kendisi yeniden açar

$pdo = db();
$id = (int)($_POST['id'] ?? 0);
$sebo = $id > 0 && syk_sebo_ref($pdo, $id) !== null;
$yerel = $id > 0 && !$sebo && yy_baslik_mi($pdo, $id);
if (!$sebo && !$yerel) $yanit(404, ['ok' => false, 'hata' => 'Araç yüklemesi bulunamadı.']);
role_require_record_access($id, 'edit');
$st = $pdo->prepare('SELECT durum, locked_at FROM loading_records WHERE id = ?');
$st->execute([$id]);
$kayit = $st->fetch() ?: [];
if ((!empty($kayit['locked_at']) || ($kayit['durum'] ?? '') === 'yuklendi') && !can('records.unlock')) {
    $yanit(403, ['ok' => false, 'hata' => 'Bu yükleme kilitli. Düzenlemek için kilit açma yetkisi gerekir.']);
}
// v761: faturalı SEBO yüklemesinde paletler de kapalıdır
if ($sebo && ($kilit = ypsf_fatura_kilidi(sebo_ypl_baslik($pdo, (int)syk_sebo_ref($pdo, $id)))) !== '') $yanit(409, ['ok' => false, 'hata' => $kilit]);
if ($yerel && ($kilit = sebo_yn_engel($pdo, $id)) !== null) $yanit(409, ['ok' => false, 'hata' => $kilit]);

$ham = is_array($_POST['pallets'] ?? null) ? array_values($_POST['pallets']) : [];
if (count($ham) !== 1 || !is_array($ham[0])) $yanit(422, ['ok' => false, 'hata' => 'Kaydedilecek palet bulunamadı.']);
$rp = $ham[0];
// Pencerede olmayan alanlar istemciden alınmaz, kayıttaki değer kalır (ypsf_hazirla palet bu yüklemeye ait değilse reddeder).
$st = $pdo->prepare('SELECT * FROM loading_pallets WHERE id = ?');
$st->execute([(int)($rp['sebo_pid'] ?? 0)]);
$eski = $st->fetch(PDO::FETCH_ASSOC) ?: [];
foreach (['size', 'urun_cesidi', 'islendi'] as $k) $rp[$k] = $eski[$k] ?? '';

if ($yerel) {   // yalnız gönderilen palet yazılır: yüklemenin kendi (palet fişsiz) paletinde numara ve sıra kayıttaki gibi kalır
    if ($eski) $rp['palet_no'] = (string)($eski['palet_no'] ?? '');
    [$satirlar, $hatalar] = $eski ? ypsf_hazirla($pdo, $id, 'yerel', [$rp], ['urun' => '', 'urun_cesidi' => '']) : [[], ['Palet yüklemede bulunamadı (sayfayı yenileyip yeniden deneyin).']];
    $satirlar = array_values(array_filter($satirlar, static fn(array $x): bool => empty($x['sil']) && empty($x['yeni']) && (int)$x['id'] === (int)$eski['id']));
    foreach ($satirlar as &$_s) $_s['sira_no'] = (int)($eski['sira_no'] ?? 0);
    unset($_s);
    if (!$hatalar && sebo_yn_acik($pdo) && array_filter($satirlar, static fn(array $x): bool => !empty($x['sebo_degisti']) && empty($x['kendi']))) $hatalar[] = 'Palet değerleri buradan değiştirilemez; Palet Fişleri\'nden düzeltin.';
} else {
    [$satirlar, $hatalar] = ypsf_hazirla($pdo, $id, 'baslik', [$rp], ['urun' => '', 'urun_cesidi' => '']);
}
if ($hatalar) $yanit(422, ['ok' => false, 'hata' => implode(' ', array_map(static fn(string $x): string => (string)preg_replace('/^Palet 1: /u', '', $x), $hatalar))]);
$degisen = array_values(array_filter($satirlar, static fn(array $x): bool => !empty($x['degisti'])));
$cerceve = !empty($_POST['cerceve']);
if (!$degisen) {
    if (!$cerceve) set_flash('info', 'Palette değişiklik yok.');
    $yanit(200, ['ok' => true, 'degisti' => false]);
}
$s = $degisen[0];
role_require_pallet_depots(array_map(static fn(string $d): array => ['depo' => $d], array_values(array_unique([$s['depo'], $s['eski_depo']]))));
$kilit = ypsf_kilit_hatasi($pdo, [(int)$s['loading_record_id']]);
if ($kilit !== null) $yanit(403, ['ok' => false, 'hata' => $kilit]);

try {
    $pdo->beginTransaction();
    if ($yerel && sebo_yn_acik($pdo)) sebo_yn_sirala($pdo);
    $kayitlar = ypsf_yaz($pdo, $degisen);
    if ($yerel) {   // record_edit.php gibi: yüklemenin son hâli kuyruğa girer; kendiliğinden gönderim kapalıysa bekleyen iş kalkar
        if (sebo_yn_acik($pdo)) sebo_yn_gonder($pdo, $id, (int)(current_user()['id'] ?? 0)); else sebo_yn_vazgec($pdo, $id, (int)(current_user()['id'] ?? 0));
    }
    $pdo->commit();
} catch (InvalidArgumentException $e) {   // gönderim kuralı: neden kullanıcıya söylenir, hiçbir şey yazılmaz
    if ($pdo->inTransaction()) $pdo->rollBack();
    $yanit(422, ['ok' => false, 'hata' => $e->getMessage()]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('[yukleme_palet_kaydet] ' . $e->getMessage());
    $yanit(500, ['ok' => false, 'hata' => 'Palet kaydedilemedi. Yeniden deneyin.']);
}
foreach ($kayitlar as $k) sync_malzeme_kullanim($k);
$oz = static fn(array $x): array => array_intersect_key($x, array_flip(['kasa_adeti', 'brut_kg', 'dara_kg', 'net_kg', 'kasa_stok_id', 'palet_stok_id', 'urun_cinsi', 'depo']));
audit_log_event('update', 'records', $id, ['palet_id' => (int)$s['id']] + $oz($eski), ['sebo_palet_guncellenen' => 1, 'palet_id' => (int)$s['id']] + $oz($s));
if (!$cerceve) set_flash('success', 'Palet güncellendi.');
$yanit(200, ['ok' => true, 'degisti' => true]);
