<?php
// =========================================================
// kasa_fisleri.php — Kasa Fişleri (v783): Palet Fişleri sayfa düzeni, 23 sütunlu tek liste; kayıt pencerede açılır (YALNIZ GET; yazmalar kasa_kaydet.php'de).
//   ?kasa=ID (0 = tüm kasalar, yoksa ilk açık kasa) · ?bas=YYYY-AA-GG (yoksa 30 gün) · ?belge=… · ?id=N penceresi açık gelir · ?yeni=1|virman boş pencere
//   ?parca=pencere&id=|kopya=|tur=fis|virman|ozet|ekstre · ?parca=canli&iz= (SEBO eşitlemesi açıkken; değişmediyse 204) kısmi yanıt (header/footer YOK)
//   ?cikti=yazdir|xlsx|ozet: listenin çıktısı ve Kasa Özetleri (Excel reports.export ister)
// Kapı: muhasebe_sayfa_can (Roller; varsayılan kapalı, yönetici her zaman) → kasa_kapi('read'); tablo yoksa şema uyarı kartı. Gövde config/kasa_ui.php kasa_fisleri_govde() → config/kasa_fis_liste.php.
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/kasa_core.php';
require_once __DIR__ . '/config/stok_core.php';
require_once __DIR__ . '/config/sebo_stok_giris.php';   // v719: SEBO durumu ve bekleyen SEBO fişleri
require_once __DIR__ . '/config/kasa_ui.php';
require_once __DIR__ . '/config/kasa_fis_liste.php';     // v783: liste ve çıktılar
require_once __DIR__ . '/config/kasa_fis_pencere.php';   // v783: Kasa Fişi, Virman, Özetler, Ekstre
require_once __DIR__ . '/config/hizli_kart.php';
require_once __DIR__ . '/config/hizli_kart_ui.php';
$auth_user = require_login();
if (!muhasebe_sayfa_can('kasa_fisleri')) { forbidden(); }
kasa_kapi('read');
kasa_no_store();
$pdo = db();
kasa_sayfa_kapisi($pdo);

if (kasa_parca($pdo)) exit;   // kısmi yanıt ya da çıktı

render_header('Kasa Fişleri');
kasa_assets();
require __DIR__ . '/config/kasa_pencere_css.php';
kasa_fis_css();
render_flash();
echo kasa_fisleri_govde($pdo);
kasa_scripts('kasa-fisleri.js');
render_footer();
