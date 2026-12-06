<?php
// =========================================================
// scripts/_kantar_test_lib.php — Mal Kabul (v612 veri kaynakları) testlerinin ORTAK yardımcıları (include-only; CLI).
// scripts/_stok_test_lib.php'den SONRA yüklenir (dosya SQLite, stub auth). Canlı DB'ye dokunmaz.
//   kk_istek($spec)        alt süreçte tek istek (scripts/_kantar_istek.php; stok_t_istek aynası)
//   kk_json($html, $id)    <script id="…" type="application/json"> gövdesi
//   kk_fis_tablolari($pdo) kantar_fisleri / kantar_gruplar / kantar_kasa_palet_satir (SQLite; config/helpers.php şemasının aynası)
//   kk_kur($pdo)           örnek veri: stok + cari (+ müstahsil, pasif cari) + operasyon tanımları + önceki fiş + eski Tanımlar satırları
// =========================================================
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require_once dirname(__DIR__) . '/config/operasyon_tanim.php';
require_once dirname(__DIR__) . '/config/kantar_kaynak.php';

/** Alt süreçte tek Mal Kabul isteği. @return array{govde:string,kod:int,basliklar:list<string>,flash:?array,hata:?string} */
function kk_istek(array $spec): array
{
    global $STOK_T_DB, $ROOT;
    $spec += ['get' => [], 'post' => [], 'server' => [], 'admin' => true, 'perms' => ['kantar.read', 'kantar.create', 'kantar.edit'], 'uid' => 1];
    $spec['db'] = $spec['db'] ?? $STOK_T_DB;
    $cmd = 'STOK_T_SPEC=' . escapeshellarg(base64_encode((string)json_encode($spec, JSON_UNESCAPED_UNICODE))) . ' php ' . escapeshellarg($ROOT . '/scripts/_kantar_istek.php') . ' 2>&1';
    $cikti = (string)shell_exec($cmd);
    $p = strrpos($cikti, "\n@@STOK@@");
    if ($p === false) return ['govde' => $cikti, 'kod' => 0, 'basliklar' => [], 'flash' => null, 'hata' => 'alt süreç çıktısı çözülemedi'];
    $r = json_decode(substr($cikti, $p + 9), true);
    if (!is_array($r)) return ['govde' => $cikti, 'kod' => 0, 'basliklar' => [], 'flash' => null, 'hata' => 'alt süreç JSON bozuk'];
    $r['govde'] = substr($cikti, 0, $p) . (string)$r['govde'];
    return $r;
}

/** HTML içindeki <script id="…" type="application/json"> gövdesi. */
function kk_json(string $html, string $id): mixed
{
    if (!preg_match('#<script id="' . preg_quote($id, '#') . '"[^>]*>(.*?)</script>#s', $html, $m)) return null;
    return json_decode($m[1], true);
}

function kk_fis_tablolari(PDO $p): void
{
    $p->exec("CREATE TABLE IF NOT EXISTS kantar_fisleri (id INTEGER PRIMARY KEY AUTOINCREMENT, fis_no TEXT NOT NULL DEFAULT '', giris_tarih TEXT NOT NULL DEFAULT '', cikis_tarih TEXT NOT NULL DEFAULT '',
        plaka TEXT NOT NULL DEFAULT '', firma_adi TEXT NOT NULL DEFAULT '', malin_cinsi TEXT NOT NULL DEFAULT '', geldigi_yer TEXT NOT NULL DEFAULT '', gittigi_yer TEXT NOT NULL DEFAULT '',
        aciklama TEXT, operator_adi TEXT NOT NULL DEFAULT '', tartim1 REAL NOT NULL DEFAULT 0, alibi1 TEXT NOT NULL DEFAULT '', tartim2 REAL NOT NULL DEFAULT 0, alibi2 TEXT NOT NULL DEFAULT '',
        net_kg REAL NOT NULL DEFAULT 0, toplam_palet INT NOT NULL DEFAULT 0, kasa_dara REAL NOT NULL DEFAULT 0, palet_dara REAL NOT NULL DEFAULT 0, palet_sayisi INT NOT NULL DEFAULT 0,
        kasa_cinsi TEXT NOT NULL DEFAULT '', kasa_sayisi INT NOT NULL DEFAULT 0, palet_cinsi TEXT NOT NULL DEFAULT '', foto_data TEXT NULL, depo TEXT NOT NULL DEFAULT '', parti_no TEXT NOT NULL DEFAULT '',
        kasa_dara_total REAL NOT NULL DEFAULT 0, palet_dara_total REAL NOT NULL DEFAULT 0, created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP)");
    $p->exec("CREATE TABLE IF NOT EXISTS kantar_gruplar (id INTEGER PRIMARY KEY AUTOINCREMENT, fis_id INT NOT NULL, sira INT NOT NULL DEFAULT 0, grup_adi TEXT NOT NULL DEFAULT '',
        palet_sayisi INT NOT NULL DEFAULT 0, kasa_adedi INT NOT NULL DEFAULT 0, kasa_dara_kg REAL NOT NULL DEFAULT 0, palet_dara_kg REAL NOT NULL DEFAULT 0, brut_kg REAL NOT NULL DEFAULT 0)");
    $p->exec("CREATE TABLE IF NOT EXISTS kantar_kasa_palet_satir (id INTEGER PRIMARY KEY AUTOINCREMENT, fis_id INT NOT NULL, tip TEXT NOT NULL DEFAULT 'kasa', cinsi TEXT NOT NULL DEFAULT '', sayisi INT NOT NULL DEFAULT 0, birim_dara_kg REAL NOT NULL DEFAULT 0)");
}

/**
 * Örnek veri (uydurma adlar). stok_t_ornek_veri: Kasa 6'lı Plastik 1,8 kg (ambalaj kasa) · Euro Palet 25 kg (palet) · Domates/Biber/Patlıcan ürün · Limon pasif · 3 cari.
 * + müstahsil cari, pasif cari, operasyon tanımları (lokasyon/bölge/şoför/plaka + pasif lokasyon), eski Tanımlar satırları (önerilmemeli), en yeni önceki fiş (serbest depo adıyla).
 * @return array{eski_fis:int,md_sayi:int,mustahsil_ok:bool}
 */
function kk_kur(PDO $db): array
{
    kk_fis_tablolari($db);                       // stok_t_kantar_kur IF NOT EXISTS: tam şema korunur
    stok_t_sema_kur($db);
    stok_t_ornek_veri($db);
    $rm = cari_kart_kaydet($db, ['unvan' => 'Örnek Müstahsil Kooperatifi', 'tip' => 'mustahsil', 'para_birimi' => 'TRY', 'aktif' => '1'], 1);
    $rp = cari_kart_kaydet($db, ['unvan' => 'Pasif Cari Ltd.', 'tip' => 'tedarikci', 'para_birimi' => 'TRY', 'aktif' => '1'], 1);
    if (!empty($rp['ok'])) $db->prepare('UPDATE cari_kartlar SET aktif = 0 WHERE id = ?')->execute([(int)$rp['id']]);
    cari_tipler_onbellek_sifirla();
    $GLOBALS['_op_tanim_ddl_calistir'] = function (PDO $p, string $ad, string $ddl): void { [$c, $ix] = siparis_ddl_sqlite($ddl); $p->exec($c); foreach ($ix as $x) $p->exec($x); };
    op_tanim_migrate($db);
    foreach ([['lokasyon', 'ANTALYA HAL'], ['bolge', 'AKDENİZ'], ['sofor', 'örnek  şoför'], ['plaka', '07 ÖRN 001'], ['lokasyon', 'PASİF LOKASYON', 0]] as $t) {
        $db->prepare('INSERT INTO operasyon_tanimlar (tur, ad, sira, aktif) VALUES (?, ?, 10, ?)')->execute([$t[0], $t[1], $t[2] ?? 1]);
    }
    $db->exec('ALTER TABLE material_definitions ADD COLUMN unit_dara_kg REAL DEFAULT 0');
    foreach ([['firma', 'ESKİ TANIM FİRMA', 0], ['urun', 'ESKİ TANIM ÜRÜN', 0], ['lokasyon', 'ESKİ TANIM YER', 0], ['depo', 'ESKİ TANIM DEPO', 0], ['sofor', 'ESKİ TANIM ŞOFÖR', 0],
              ['tedarikci', 'ESKİ TANIM MÜSTAHSİL', 0], ['kasa_cinsi', 'ESKİ TANIM KASA', 3.5], ['palet_tipi', 'ESKİ TANIM PALET', 30], ['kasa_cinsi', "Kasa 6'lı Plastik", 1.8], ['palet_tipi', 'Euro Palet', 25]] as $m) {
        $db->prepare('INSERT INTO material_definitions (type, name, is_active, unit_dara_kg) VALUES (?, ?, 1, ?)')->execute([$m[0], $m[1], $m[2]]);
    }
    $db->exec("INSERT INTO kantar_fisleri (fis_no, giris_tarih, plaka, firma_adi, malin_cinsi, geldigi_yer, depo, tartim1, tartim2, net_kg) VALUES ('900', '2026-11-01T08:00', '34 GEÇ 99', 'GEÇMİŞ FİRMA', 'GEÇMİŞ ÜRÜN', 'GEÇMİŞ YER', 'ESKİ SERBEST DEPO', 1000, 100, 900)");
    $fisEski = (int)$db->lastInsertId();
    $db->prepare("INSERT INTO kantar_kasa_palet_satir (fis_id, tip, cinsi, sayisi, birim_dara_kg) VALUES (?, 'kasa', 'GEÇMİŞ KASA', 5, 2)")->execute([$fisEski]);
    return ['eski_fis' => $fisEski, 'md_sayi' => (int)$db->query('SELECT COUNT(*) FROM material_definitions')->fetchColumn(), 'mustahsil_ok' => !empty($rm['ok']) && !empty($rp['ok'])];
}
