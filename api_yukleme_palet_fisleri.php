<?php
// =========================================================
// api_yukleme_palet_fisleri.php — v693 "Palet Fişinden Yükle" penceresi (salt okunur JSON)
//   GET ?baslangic=YYYY-MM-DD&ara=…&yukleme_id=N  → yüklemeye alınabilir palet fişleri (fiş başına bir satır)
//   GET ?paletler=1,2,3&yukleme_id=N               → seçilen fişlerin paletleri (form kartları için) + eksik kasa / palet kartları
// Hiçbir şey yazmaz; bağlama ve kilitleme Kaydet'te record_create / record_edit içinde yeniden doğrulanarak yapılır.
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/sebo_yukleme_kayit.php';
require_once __DIR__ . '/config/yp_sebo_form.php';
$auth_user = require_login();
if (!can('records.loading.create') && !can('records.edit')) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'hata' => 'Yetkiniz yok.'], JSON_UNESCAPED_UNICODE);
    exit;
}
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$pdo = db();
if (!yy_hazir($pdo)) {
    echo json_encode(['ok' => false, 'hata' => 'Araç yükleme tabloları henüz kurulmadı (migrate.php › SEBO Palet Eşleme).'], JSON_UNESCAPED_UNICODE);
    exit;
}
$yukleme = max(0, (int)($_GET['yukleme_id'] ?? 0));
if ($yukleme > 0) role_require_record_access($yukleme, 'edit');

try {
    if (isset($_GET['paletler'])) {
        $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', (string)$_GET['paletler'])), static fn(int $x): bool => $x > 0)));
        $ids = array_slice($ids, 0, YY_SECIM_AZAMI);
        $red = yy_uygun_olmayanlar($pdo, $ids, $yukleme);
        $ok = array_values(array_diff($ids, $red));
        $paletler = ypsf_paletler_kayitlardan($pdo, $ok);
        // Depo kısıtlı kullanıcı başka deponun paletini alamaz
        $izin = user_allowed_depots();
        if ($izin !== null) {
            $kotu = [];
            foreach ($paletler as $p) {
                $d = trim((string)($p['depo'] ?? ''));
                if ($d !== '' && !depo_in_allowed($d, $izin)) $kotu[(int)$p['loading_record_id']] = true;
            }
            if ($kotu) {
                $paletler = array_values(array_filter($paletler, static fn($p) => !isset($kotu[(int)$p['loading_record_id']])));
                $red = array_values(array_unique(array_merge($red, array_keys($kotu))));
            }
        }
        $l = ypsf_listeler($pdo, $paletler);
        $out = [];
        foreach ($paletler as $p) {
            $out[] = array_merge($p, [
                'brut_kg' => (float)($p['brut_kg'] ?? 0), 'dara_kg' => (float)($p['dara_kg'] ?? 0), 'net_kg' => (float)($p['net_kg'] ?? 0),
                'kasa_adeti' => (int)($p['kasa_adeti'] ?? 0), 'urun_cesidi' => (string)($p['urun_cesidi'] ?? ''),
                'islendi' => !empty($p['islendi']),
                'materials' => array_map(static fn($m) => ['material_id' => (int)($m['material_id'] ?? 0), 'quantity' => (float)($m['quantity'] ?? 0)], $p['materials'] ?? []),
            ]);
        }
        echo json_encode(['ok' => true, 'paletler' => $out, 'alinamayan' => $red, 'kasa' => $l['kasa'], 'palet' => $l['palet']], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $bas = (string)($_GET['baslangic'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $bas)) $bas = date('Y-m-d', strtotime('-30 days'));
    $ara = mb_substr(trim((string)($_GET['ara'] ?? '')), 0, 60, 'UTF-8');
    $rows = yy_adaylar($pdo, $bas, $ara, $yukleme, 500);
    echo json_encode(['ok' => true, 'fisler' => $rows, 'sinir' => count($rows) >= 500], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log('api_yukleme_palet_fisleri: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'hata' => 'Palet fişleri okunamadı.'], JSON_UNESCAPED_UNICODE);
}
