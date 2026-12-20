<?php
// =============================================================================
// config/beyan_kalem.php — KALEMLİ BEYAN çekirdeği (v644)
// =============================================================================
// Bir beyanda birden çok ürün (= KALEM) tutulabilir. Kurallar:
//  • Tablo `customs_declaration_items` YALNIZ migrate.php › "Beyan Kalemleri" kartıyla
//    kurulur (beyan_kalem_migrate). Burada hiçbir yerde otomatik CREATE/ALTER YOK.
//  • Kalemli beyan = tabloda ≥2 satırı olan beyan. Tek ürünlü beyan ve TÜM eski beyanlar
//    tablosuz kalır (1 ürün = ana satırın kendi kolonları). Tablo yoksa sistem eskisi gibi çalışır.
//  • OKUMA tek kapı: beyan_kalemleri() — kalemli beyanda tablo satırları, değilse ana satırdan
//    sentetik TEK kalem. Bu dosya dışında kimse customs_declaration_items'e doğrudan SELECT atmaz.
//  • YAZMA tek kapı: beyan_kalem_kaydet() — ≥2 kalem tabloyu yeniden yazar + ana satır özetini
//    (toplamlar) günceller; ≤1 kalem tablo satırlarını siler + ana satırı kalemle günceller.
//  • Ana satır = TOPLAM/ÖZET (liste/rapor/yazdır eskisi gibi çalışsın); hks_urun_id/hks_urun_ad
//    kalemli beyanda NULL (kalem başına tutulur).
// Include-only: doğrudan erişim 404.
// =============================================================================
declare(strict_types=1);

if (isset($_SERVER['SCRIPT_FILENAME']) && realpath((string)$_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(404);
    exit;
}

const BEYAN_KALEM_MAX = 20;

/** Kalem alanları (sıra = tablo/çıktı sırası). */
function beyan_kalem_alanlari(): array {
    return ['product_name', 'product_variety', 'hks_urun_id', 'hks_urun_ad',
            'pallet_count', 'crate_count', 'crate_type', 'gross_kg', 'net_kg'];
}

// ── Şema ────────────────────────────────────────────────────────────────────
function beyan_kalem_ddl(PDO $pdo): string {
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        return "CREATE TABLE IF NOT EXISTS customs_declaration_items (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            declaration_id INT NOT NULL,
            sira SMALLINT NOT NULL,
            product_name VARCHAR(150) NULL,
            product_variety VARCHAR(150) NULL,
            hks_urun_id VARCHAR(40) NULL,
            hks_urun_ad VARCHAR(150) NULL,
            pallet_count INT NULL,
            crate_count INT NULL,
            crate_type VARCHAR(100) NULL,
            gross_kg DECIMAL(12,3) NULL,
            net_kg DECIMAL(12,3) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NULL
        )";
    }
    return "CREATE TABLE IF NOT EXISTS `customs_declaration_items` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `declaration_id` INT NOT NULL,
        `sira` SMALLINT NOT NULL,
        `product_name` VARCHAR(150) NULL,
        `product_variety` VARCHAR(150) NULL,
        `hks_urun_id` VARCHAR(40) NULL,
        `hks_urun_ad` VARCHAR(150) NULL,
        `pallet_count` INT NULL,
        `crate_count` INT NULL,
        `crate_type` VARCHAR(100) NULL,
        `gross_kg` DECIMAL(12,3) NULL,
        `net_kg` DECIMAL(12,3) NULL,
        `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `updated_at` DATETIME NULL,
        KEY `idx_cdi_decl` (`declaration_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
}

function beyan_kalem_sorgu_var(PDO $pdo, string $sql): bool {
    try { $pdo->query($sql); return true; } catch (Throwable $e) { return false; }
}

/** Kalem tablosu var mı? (olumlu sonuç PDO başına önbelleklenir; olumsuz önbelleklenmez.) */
function beyan_kalem_hazir(?PDO $pdo = null): bool {
    static $ok = [];
    if ($pdo === null) {
        if (!function_exists('db')) return false;
        try { $pdo = db(); } catch (Throwable $e) { return false; }
    }
    $k = spl_object_id($pdo);
    if (!empty($ok[$k])) return true;
    $var = beyan_kalem_sorgu_var($pdo, 'SELECT id, declaration_id, sira, product_name, product_variety, hks_urun_id, hks_urun_ad,'
        . ' pallet_count, crate_count, crate_type, gross_kg, net_kg FROM customs_declaration_items WHERE 1 = 0');
    if ($var) $ok[$k] = true;
    return $var;
}

/** beyan_hks_bildirim.kalem_id kolonu var mı? (HKS tarafı kalem başına bağ için kullanır.) */
function beyan_kalem_bag_kolonu_var(?PDO $pdo = null): bool {
    if ($pdo === null) {
        if (!function_exists('db')) return false;
        try { $pdo = db(); } catch (Throwable $e) { return false; }
    }
    return beyan_kalem_sorgu_var($pdo, 'SELECT kalem_id FROM beyan_hks_bildirim WHERE 1 = 0');
}

/**
 * Idempotent. Dönüş: [['tablo'=>..., 'durum'=>'olusturuldu|mevcut|eklendi|atlandi|hata', 'mesaj'=>...], ...]
 * YALNIZ migrate.php kartından çağrılır.
 */
function beyan_kalem_migrate(PDO $pdo): array {
    $sonuc = [];
    $sqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';

    // 1) Kalem tablosu
    if (beyan_kalem_sorgu_var($pdo, 'SELECT 1 FROM customs_declaration_items LIMIT 1')) {
        $sonuc[] = ['tablo' => 'customs_declaration_items', 'durum' => 'mevcut', 'mesaj' => 'Tablo zaten kurulu.'];
    } else {
        try {
            $pdo->exec(beyan_kalem_ddl($pdo));
            if ($sqlite) $pdo->exec('CREATE INDEX IF NOT EXISTS idx_cdi_decl ON customs_declaration_items(declaration_id)');
            $sonuc[] = ['tablo' => 'customs_declaration_items', 'durum' => 'olusturuldu', 'mesaj' => 'Tablo oluşturuldu.'];
        } catch (Throwable $e) {
            error_log('[beyan_kalem] migrate tablo: ' . get_class($e));
            $sonuc[] = ['tablo' => 'customs_declaration_items', 'durum' => 'hata', 'mesaj' => 'Tablo oluşturulamadı: ' . $e->getMessage()];
        }
    }

    // 2) beyan_hks_bildirim.kalem_id (nullable) + index
    if (!beyan_kalem_sorgu_var($pdo, 'SELECT 1 FROM beyan_hks_bildirim LIMIT 1')) {
        $sonuc[] = ['tablo' => 'beyan_hks_bildirim.kalem_id', 'durum' => 'atlandi',
                    'mesaj' => 'beyan_hks_bildirim tablosu yok (önce Beyan–HKS köprüsü şeması kurulmalı).'];
    } elseif (beyan_kalem_sorgu_var($pdo, 'SELECT kalem_id FROM beyan_hks_bildirim WHERE 1 = 0')) {
        $sonuc[] = ['tablo' => 'beyan_hks_bildirim.kalem_id', 'durum' => 'mevcut', 'mesaj' => 'Kolon zaten var.'];
    } else {
        try {
            if ($sqlite) {
                $pdo->exec('ALTER TABLE beyan_hks_bildirim ADD COLUMN kalem_id INT NULL');
                $pdo->exec('CREATE INDEX IF NOT EXISTS idx_bhb_kalem ON beyan_hks_bildirim(kalem_id)');
            } else {
                $pdo->exec('ALTER TABLE `beyan_hks_bildirim` ADD COLUMN `kalem_id` INT NULL DEFAULT NULL, ADD INDEX `idx_bhb_kalem` (`kalem_id`)');
            }
            $sonuc[] = ['tablo' => 'beyan_hks_bildirim.kalem_id', 'durum' => 'eklendi', 'mesaj' => 'Kolon ve index eklendi.'];
        } catch (Throwable $e) {
            error_log('[beyan_kalem] migrate kalem_id: ' . get_class($e));
            $sonuc[] = ['tablo' => 'beyan_hks_bildirim.kalem_id', 'durum' => 'hata', 'mesaj' => 'Kolon eklenemedi: ' . $e->getMessage()];
        }
    }
    return $sonuc;
}

// ── Küçük yardımcılar (saf) ─────────────────────────────────────────────────
/** Anahtar sözcük / karşılaştırma için Türkçe-duyarsız katlama: İ/I/ı→i, ş→s, ğ→g, ü→u, ö→o, ç→c, küçük harf. */
function beyan_kalem_fold(string $s): string {
    $s = str_replace(['İ', 'I', 'ı'], ['i', 'i', 'i'], $s);
    return strtr(mb_strtolower($s, 'UTF-8'), ['ş' => 's', 'ğ' => 'g', 'ü' => 'u', 'ö' => 'o', 'ç' => 'c', 'â' => 'a', 'î' => 'i', 'û' => 'u']);
}

/** DB/ham satır → standart kalem dizisi. */
function beyan_kalem_normalle(array $r, ?int $id, int $sira): array {
    $s = fn($k) => ($r[$k] ?? null) === null || trim((string)$r[$k]) === '' ? '' : trim((string)$r[$k]);
    $i = fn($k) => ($r[$k] ?? null) === null || $r[$k] === '' ? null : (int)round((float)$r[$k]);
    $f = fn($k) => ($r[$k] ?? null) === null || $r[$k] === '' ? null : round((float)$r[$k], 3);
    return [
        'id' => $id, 'sira' => $sira,
        'product_name' => $s('product_name'), 'product_variety' => $s('product_variety'),
        'hks_urun_id' => $s('hks_urun_id'), 'hks_urun_ad' => $s('hks_urun_ad'),
        'pallet_count' => $i('pallet_count'), 'crate_count' => $i('crate_count'),
        'crate_type' => $s('crate_type'),
        'gross_kg' => $f('gross_kg'), 'net_kg' => $f('net_kg'),
    ];
}

// ── OKUMA (tek kapı) ────────────────────────────────────────────────────────
function beyan_kalem_pdo(?PDO $pdo): ?PDO {
    if ($pdo !== null) return $pdo;
    if (!function_exists('db')) return null;
    try { return db(); } catch (Throwable $e) { return null; }
}

/** Tablo satırları (sira sıralı) — YALNIZ bu dosyada. Hata/tablo yok → []. */
function beyan_kalem_tablo_satirlari(int $beyanId, ?PDO $pdo = null): array {
    $pdo = beyan_kalem_pdo($pdo);
    if ($beyanId <= 0 || !$pdo || !beyan_kalem_hazir($pdo)) return [];
    try {
        $st = $pdo->prepare('SELECT * FROM customs_declaration_items WHERE declaration_id = ? ORDER BY sira ASC, id ASC');
        $st->execute([$beyanId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * HER ZAMAN kalem listesi döner: kalemli beyanda (tabloda ≥2 satır) tablo satırları (sira sıralı),
 * değilse ana satırdan sentetik TEK kalem (id=null, sira=1).
 * $beyan = customs_declarations satırı (dizi) ya da beyan id'si.
 */
function beyan_kalemleri(array|int $beyan, ?PDO $pdo = null): array {
    $pdo = beyan_kalem_pdo($pdo);
    if (is_int($beyan)) {
        $row = null;
        if ($pdo) {
            try {
                $st = $pdo->prepare('SELECT * FROM customs_declarations WHERE id = ?');
                $st->execute([$beyan]);
                $row = $st->fetch(PDO::FETCH_ASSOC) ?: null;
            } catch (Throwable $e) { $row = null; }
        }
        if (!$row) return [];
        $beyan = $row;
    }
    $id = (int)($beyan['id'] ?? 0);
    $satirlar = $id > 0 ? beyan_kalem_tablo_satirlari($id, $pdo) : [];
    if (count($satirlar) >= 2) {
        $out = [];
        $n = 0;
        foreach ($satirlar as $r) $out[] = beyan_kalem_normalle($r, (int)$r['id'], ++$n);
        return $out;
    }
    return [beyan_kalem_normalle($beyan, null, 1)];
}

/**
 * Liste sayfaları için toplu okuma: [beyan_id => kalem listesi] (her beyan için en az 1 sentetik kalem).
 * $satirlar = customs_declarations satırları. Tek sorgu.
 */
function beyan_kalemleri_toplu(array $satirlar, ?PDO $pdo = null): array {
    $pdo = beyan_kalem_pdo($pdo);
    $ids = [];
    foreach ($satirlar as $r) { $i = (int)($r['id'] ?? 0); if ($i > 0) $ids[$i] = true; }
    $gruplar = [];
    if ($ids && $pdo && beyan_kalem_hazir($pdo)) {
        try {
            foreach (array_chunk(array_keys($ids), 500) as $parca) {
                $in = implode(',', array_fill(0, count($parca), '?'));
                $st = $pdo->prepare("SELECT * FROM customs_declaration_items WHERE declaration_id IN ($in) ORDER BY declaration_id ASC, sira ASC, id ASC");
                $st->execute($parca);
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $gruplar[(int)$r['declaration_id']][] = $r;
            }
        } catch (Throwable $e) { $gruplar = []; }
    }
    $out = [];
    foreach ($satirlar as $r) {
        $id = (int)($r['id'] ?? 0);
        $g = $gruplar[$id] ?? [];
        if (count($g) >= 2) {
            $liste = [];
            $n = 0;
            foreach ($g as $k) $liste[] = beyan_kalem_normalle($k, (int)$k['id'], ++$n);
            $out[$id] = $liste;
        } else {
            $out[$id] = [beyan_kalem_normalle($r, null, 1)];
        }
    }
    return $out;
}

/** Kalemli beyan mı (tabloda ≥2 satır)? */
function beyan_kalemli_mi(array|int $beyan, ?PDO $pdo = null): bool {
    return count(beyan_kalemleri($beyan, $pdo)) >= 2;
}

/**
 * Düzenleme belirteci (beyan_edit_token) için kalem özeti. Kalemli değilse / tablo yoksa '' döner
 * (böylece token ESKİSİYLE BİREBİR AYNI kalır). Kimlikler değil içerik özetlenir.
 */
function beyan_kalem_ozet_digest(array|int $beyan, ?PDO $pdo = null): string {
    $id = is_int($beyan) ? $beyan : (int)($beyan['id'] ?? 0);
    $satirlar = $id > 0 ? beyan_kalem_tablo_satirlari($id, $pdo) : [];
    if (count($satirlar) < 2) return '';
    $ozet = [];
    foreach ($satirlar as $r) {
        $k = beyan_kalem_normalle($r, null, (int)$r['sira']);
        unset($k['id']);
        $ozet[] = $k;
    }
    return hash('sha256', json_encode($ozet, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION));
}

// ── ÖZET / TOPLAM (saf) ─────────────────────────────────────────────────────
function beyan_kalem_ayrik_birlestir(array $degerler, int $max): ?string {
    $gorulen = [];
    $out = [];
    foreach ($degerler as $d) {
        $d = trim((string)$d);
        if ($d === '') continue;
        $k = beyan_kalem_fold($d);
        if (isset($gorulen[$k])) continue;
        $gorulen[$k] = true;
        $out[] = $d;
    }
    if (!$out) return null;
    $s = implode(' + ', $out);
    if (mb_strlen($s, 'UTF-8') > $max) $s = rtrim(mb_substr($s, 0, $max, 'UTF-8'), ' +');
    return $s;
}

/**
 * Kalem listesinden ana satır özeti (saf). 1 kalem → kalemin kendisi; ≥2 → toplamlar,
 * ayrık adlar " + " ile, hks_urun_id/hks_urun_ad NULL.
 * Dönüş: pallet_count, crate_count (int|null), gross_kg, net_kg (float|null), product_name, product_variety,
 * crate_type, hks_urun_id, hks_urun_ad (string|null), kalem_sayisi (int).
 */
function beyan_kalem_toplam(array $kalemler): array {
    $kalemler = array_values($kalemler);
    $n = count($kalemler);
    $bosNull = fn($v) => ($v === null || trim((string)$v) === '') ? null : trim((string)$v);
    if ($n <= 1) {
        $k = $kalemler[0] ?? [];
        return [
            'pallet_count' => isset($k['pallet_count']) && $k['pallet_count'] !== '' ? (int)$k['pallet_count'] : null,
            'crate_count'  => isset($k['crate_count']) && $k['crate_count'] !== '' ? (int)$k['crate_count'] : null,
            'gross_kg'     => isset($k['gross_kg']) && $k['gross_kg'] !== '' ? round((float)$k['gross_kg'], 3) : null,
            'net_kg'       => isset($k['net_kg']) && $k['net_kg'] !== '' ? round((float)$k['net_kg'], 3) : null,
            'product_name'    => $bosNull($k['product_name'] ?? null),
            'product_variety' => $bosNull($k['product_variety'] ?? null),
            'crate_type'      => $bosNull($k['crate_type'] ?? null),
            'hks_urun_id'     => $bosNull($k['hks_urun_id'] ?? null),
            'hks_urun_ad'     => $bosNull($k['hks_urun_ad'] ?? null),
            'kalem_sayisi'    => $n,
        ];
    }
    $topla = function (string $alan, bool $tam) use ($kalemler) {
        $var = false;
        $t = 0.0;
        foreach ($kalemler as $k) {
            if (!isset($k[$alan]) || $k[$alan] === '') continue;
            $var = true;
            $t += (float)$k[$alan];
        }
        if (!$var) return null;
        return $tam ? (int)round($t) : round($t, 3);
    };
    $col = fn(string $alan) => array_map(fn($k) => (string)($k[$alan] ?? ''), $kalemler);
    return [
        'pallet_count' => $topla('pallet_count', true),
        'crate_count'  => $topla('crate_count', true),
        'gross_kg'     => $topla('gross_kg', false),
        'net_kg'       => $topla('net_kg', false),
        'product_name'    => beyan_kalem_ayrik_birlestir($col('product_name'), 150),
        'product_variety' => beyan_kalem_ayrik_birlestir($col('product_variety'), 150),
        'crate_type'      => beyan_kalem_ayrik_birlestir($col('crate_type'), 100),
        'hks_urun_id'     => null,
        'hks_urun_ad'     => null,
        'kalem_sayisi'    => $n,
    ];
}

// ── DOĞRULAMA ───────────────────────────────────────────────────────────────
/**
 * Tek kalemi doğrular. $katalogUrunler = [['id'=>..,'ad'=>..], ...] (bb_katalog()['urunler']).
 * Dönüş: ['values'=>[9 alan] , 'errors'=>[...], 'bos'=>bool]. Tamamen boş kalemde bos=true (atılır).
 * HKS ürün kuralı (v349 ilkesi — SUNUCU karar verir): ürün adı katalogla OTOMATİK eşleşiyorsa o id kazanır;
 * eşleşmiyorsa gönderilen hks_urun_id KATALOGDA bulunmalı (yoksa hata, id uydurulamaz). Katalog boşsa
 * doğrulanamayan HKS alanları temizlenir (fail-closed).
 */
function beyan_kalem_dogrula(array $kalem, array $katalogUrunler): array {
    $errors = [];
    $m = function (string $k, int $max, string $etiket) use ($kalem, &$errors): string {
        $v = tr_buyuk((string)($kalem[$k] ?? ''));
        if (mb_strlen($v, 'UTF-8') > $max) $errors[] = $etiket . ': en fazla ' . $max . ' karakter olabilir.';
        return $v;
    };
    $values = [];
    $values['product_name']    = $m('product_name', 150, 'Ürün adı');
    $values['product_variety'] = $m('product_variety', 150, 'Çeşit');
    $values['crate_type']      = $m('crate_type', 100, 'Kasa cinsi');

    foreach (['gross_kg' => 'Brüt KG', 'net_kg' => 'Net KG', 'pallet_count' => 'Palet adedi', 'crate_count' => 'Kasa adedi'] as $k => $etiket) {
        try {
            $values[$k] = in_array($k, ['pallet_count', 'crate_count'], true)
                ? beyan_int_or_null($kalem[$k] ?? null) : beyan_num_or_null($kalem[$k] ?? null);
        } catch (InvalidArgumentException $e) {
            $values[$k] = null;
            $errors[] = $etiket . ': ' . $e->getMessage();
        }
    }
    if ($values['gross_kg'] !== null && $values['net_kg'] !== null && $values['net_kg'] > $values['gross_kg']) {
        $errors[] = 'Net KG, Brüt KG değerinden büyük olamaz.';
    }

    // HKS ürün
    $gelenId = trim((string)($kalem['hks_urun_id'] ?? ''));
    $hid = '';
    $had = '';
    if (mb_strlen($gelenId, 'UTF-8') > 40) {
        $errors[] = 'HKS ürün kimliği geçersiz.';
        $gelenId = '';
    }
    if ($katalogUrunler) {
        $oto = ['id' => ''];
        if ($values['product_name'] !== '' && function_exists('beyan_hks_urun_otomatik')) {
            $oto = beyan_hks_urun_otomatik($values['product_name'], $katalogUrunler);
        }
        if (($oto['id'] ?? '') !== '') {
            $hid = (string)$oto['id'];
            $had = (string)$oto['ad'];
        } elseif ($gelenId !== '') {
            foreach ($katalogUrunler as $u) {
                if ((string)($u['id'] ?? '') === $gelenId) { $hid = $gelenId; $had = (string)($u['ad'] ?? ''); break; }
            }
            if ($hid === '') $errors[] = 'HKS ürün kataloğunda olmayan bir ürün seçilemez.';
        }
    }
    $values['hks_urun_id'] = $hid;
    $values['hks_urun_ad'] = mb_substr($had, 0, 150, 'UTF-8');

    $bos = $values['product_name'] === '' && $values['product_variety'] === '' && $values['crate_type'] === ''
        && $values['gross_kg'] === null && $values['net_kg'] === null
        && $values['pallet_count'] === null && $values['crate_count'] === null && $gelenId === '';
    if ($bos) return ['values' => $values, 'errors' => [], 'bos' => true];

    $sirali = [];
    foreach (beyan_kalem_alanlari() as $a) $sirali[$a] = $values[$a];
    return ['values' => $sirali, 'errors' => $errors, 'bos' => false];
}

/**
 * Kalem LİSTESİNİ doğrular: boşları atar, en çok 20 kalem, en az bir kalemde ürün adı VEYA kg.
 * Dönüş: ['items'=>[doğrulanmış kalem değerleri...], 'errors'=>['N. ürün: ...', ...]].
 * UI/köprü, beyan satırını yazmadan ÖNCE bunu çağırır; kaydet de içeride yine çağırır.
 */
function beyan_kalem_listesi_dogrula(array $kalemler, array $katalogUrunler): array {
    $items = [];
    $errors = [];
    $n = 0;
    foreach (array_values($kalemler) as $ham) {
        $n++;
        if (!is_array($ham)) continue;
        $r = beyan_kalem_dogrula($ham, $katalogUrunler);
        if ($r['bos']) continue;
        foreach ($r['errors'] as $e) $errors[] = $n . '. ürün: ' . $e;
        $items[] = $r['values'];
    }
    if (count($items) > BEYAN_KALEM_MAX) {
        $errors[] = 'En fazla ' . BEYAN_KALEM_MAX . ' ürün (kalem) girilebilir.';
    }
    if ($items) {
        $dolu = false;
        foreach ($items as $k) {
            if ($k['product_name'] !== '' || $k['gross_kg'] !== null || $k['net_kg'] !== null) { $dolu = true; break; }
        }
        if (!$dolu) $errors[] = 'En az bir ürün için ürün adı veya KG girilmelidir.';
    }
    return ['items' => $items, 'errors' => $errors];
}

// ── YAZMA (tek kapı) ────────────────────────────────────────────────────────
/**
 * Kalemleri yazar ve ana satır özetini günceller. Çağıran transaction açtıysa ona katılır, açmadıysa
 * kendi transaction'ını açar. Doğrulama hatasında InvalidArgumentException. Tablo yokken ≥2 kalem
 * RuntimeException; ≤1 kalem tabloya hiç dokunmadan ana satırı günceller (eski davranış).
 * Kalem listesi (boşlar atıldıktan sonra) boşsa HİÇBİR ŞEY değişmez.
 * $katalogUrunler null ise bb_katalog()['urunler'] kullanılır.
 * Dönüş: ['kalem_sayisi'=>int, 'kalemli'=>bool, 'ozet'=>beyan_kalem_toplam çıktısı|null].
 */
function beyan_kalem_kaydet(PDO $pdo, int $beyanId, array $kalemler, int $userId, ?array $katalogUrunler = null): array {
    if ($katalogUrunler === null) {
        $katalogUrunler = [];
        if (function_exists('bb_katalog')) {
            try { $katalogUrunler = (array)(bb_katalog()['urunler'] ?? []); } catch (Throwable $e) { $katalogUrunler = []; }
        }
    }
    $d = beyan_kalem_listesi_dogrula($kalemler, $katalogUrunler);
    if ($d['errors']) throw new InvalidArgumentException(implode(' ', $d['errors']));
    $items = $d['items'];
    if (!$items) return ['kalem_sayisi' => 0, 'kalemli' => false, 'ozet' => null];
    $kalemli = count($items) >= 2;
    if ($kalemli && !beyan_kalem_hazir($pdo)) {
        throw new RuntimeException('Beyan kalem tablosu kurulu değil (migrate.php › Beyan Kalemleri).');
    }

    $kendi = !$pdo->inTransaction();
    if ($kendi) $pdo->beginTransaction();
    try {
        $lock = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE';
        $st = $pdo->prepare('SELECT id FROM customs_declarations WHERE id = ? AND deleted_at IS NULL' . $lock);
        $st->execute([$beyanId]);
        if (!$st->fetchColumn()) throw new InvalidArgumentException('Beyan bulunamadı veya silinmiş.');

        $simdi = date('Y-m-d H:i:s');
        if (beyan_kalem_hazir($pdo)) {
            $pdo->prepare('DELETE FROM customs_declaration_items WHERE declaration_id = ?')->execute([$beyanId]);
        }
        if ($kalemli) {
            $ins = $pdo->prepare('INSERT INTO customs_declaration_items
                (declaration_id, sira, product_name, product_variety, hks_urun_id, hks_urun_ad, pallet_count, crate_count,
                 crate_type, gross_kg, net_kg, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
            foreach ($items as $i => $k) {
                $ins->execute([
                    $beyanId, $i + 1,
                    $k['product_name'] ?: null, $k['product_variety'] ?: null,
                    $k['hks_urun_id'] ?: null, $k['hks_urun_ad'] ?: null,
                    $k['pallet_count'], $k['crate_count'], $k['crate_type'] ?: null,
                    $k['gross_kg'], $k['net_kg'], $simdi, $simdi,
                ]);
            }
        }
        $ozet = beyan_kalem_toplam($items);
        $pdo->prepare('UPDATE customs_declarations SET pallet_count = ?, crate_count = ?, gross_kg = ?, net_kg = ?,
                product_name = ?, product_variety = ?, crate_type = ?, hks_urun_id = ?, hks_urun_ad = ?,
                updated_by = ?, updated_at = ? WHERE id = ?')
            ->execute([
                $ozet['pallet_count'], $ozet['crate_count'], $ozet['gross_kg'], $ozet['net_kg'],
                $ozet['product_name'], $ozet['product_variety'], $ozet['crate_type'],
                $ozet['hks_urun_id'], $ozet['hks_urun_ad'],
                $userId > 0 ? $userId : null, $simdi, $beyanId,
            ]);
        if ($kendi) $pdo->commit();
        return ['kalem_sayisi' => count($items), 'kalemli' => $kalemli, 'ozet' => $ozet];
    } catch (Throwable $e) {
        if ($kendi && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

// ── METİNDEN KALEM ÇIKARMA (saf, DB yok) ────────────────────────────────────
/** Başlıkta ürün olarak tanınan adlar (çok sözcüklü olanlar ürün adının BÜTÜNÜ sayılır). */
function beyan_kalem_bilinen_urunler(): array {
    return [
        'NAR', 'ELMA', 'ARMUT', 'LİMON', 'PORTAKAL', 'MANDALİNA', 'GREYFURT', 'ÜZÜM', 'KİRAZ', 'VİŞNE', 'ŞEFTALİ',
        'KAYISI', 'ERİK', 'İNCİR', 'HURMA', 'MUZ', 'KİVİ', 'AVOKADO', 'ÇİLEK', 'KARPUZ', 'KAVUN', 'NEKTARİN',
        'BİBER', 'DOMATES', 'SALATALIK', 'PATLICAN', 'KABAK', 'HIYAR', 'MARUL', 'PIRASA', 'HAVUÇ', 'SOĞAN',
        'SARIMSAK', 'PATATES', 'BROKOLİ', 'KARNABAHAR', 'LAHANA', 'ISPANAK', 'MAYDANOZ', 'ENGİNAR', 'ŞALGAM',
        'KAPYA BİBER', 'SİVRİ BİBER', 'DOLMA BİBER', 'DOLMALIK BİBER', 'SALÇALIK BİBER', 'ÇARLİSTON BİBER',
        'KIRMIZI BİBER', 'YEŞİL BİBER', 'KIRMIZI ELMA', 'YEŞİL ELMA', 'SARI ELMA',
    ];
}

/** Türkçe sayı: nokta binlik, virgül ondalık ("3.716" → 3716; "1.936" → 1936; "12,5" → 12.5). Okunamazsa null. */
function beyan_kalem_sayi_oku(string $s): ?float {
    $s = trim($s, " \t.,");
    if ($s === '' || !preg_match('/^\d[\d.,]*$/', $s)) return null;
    if (preg_match('/^\d{1,3}(?:\.\d{3})+(?:,\d+)?$/', $s)) {
        $s = str_replace('.', '', $s);
    } elseif (preg_match('/^\d+(?:,\d+)?$/', $s) || preg_match('/^\d+\.\d+$/', $s)) {
        // virgül ondalık; tek noktalı (üçlü olmayan) ondalık kabul
    } else {
        return null;
    }
    return (float)str_replace(',', '.', $s);
}

function beyan_kalem_sayi_cikti(?float $v): int|float|null {
    if ($v === null) return null;
    return $v == floor($v) ? (int)$v : round($v, 3);
}

/**
 * WhatsApp beyan metninden "<N> PALET <ÜRÜN> [<ÇEŞİT>]" bloklarını kalemlere ayırır.
 * ≥2 blok yoksa [] (tek ürünlü mesaj eski ayrıştırıcıda kalır). Blok içi: BRÜT/BÜRÜT/BRUT, NET,
 * "<CİNS> : <N> KASA"; blok sonu: sonraki "N PALET" başlığı veya ALICI/İLGİLİ/ÇIKIŞ/NUMUNE satırı.
 * Ürün/çeşit ayrımı: bilinen ürün adı (yerleşik liste + isteğe bağlı $katalogUrunler) başlıkta sözcük
 * öneki ise ürün odur, kalan çeşit; emin değilse tüm başlık kalıntısı product_name olur (tahmin yok).
 * Kalem: product_name, product_variety, pallet_count, crate_count, crate_type, gross_kg, net_kg
 * (kg tam sayıysa int, aksi halde float; bulunamayan null).
 */
function beyan_kalem_metinden(string $metin, array $katalogUrunler = []): array {
    $out = beyan_kalem_metin_bloklari($metin, $katalogUrunler);
    return count($out) >= 2 ? $out : [];
}

/**
 * v685: beyan_kalem_metinden'in blok sayısı sınırı OLMAYAN hâli — tek "<N> PALET <ÜRÜN>" bloğu da döner
 * (beyan kalıbı tek ürünlü mesajın ürününü buradan alır). Kalem biçimi beyan_kalem_metinden ile aynı.
 */
function beyan_kalem_metin_bloklari(string $metin, array $katalogUrunler = []): array {
    $satirlar = preg_split('/\R/u', $metin) ?: [];
    $bloklar = [];
    $cur = null;
    // Bir satırdaki (ya da başlığın devamındaki) brüt / net / "<CİNS> <N> KASA" bilgilerini bloğa işler.
    // Tek satıra sığmış ("4 PALET NAR HİCAZ TAHTA 576 KASA BRÜT 3.716 NET 3.328") biçimi de kapsar.
    $isle = function (string $s, array &$blok): void {
        $f = beyan_kalem_fold($s);
        if (preg_match('/\b(?:brut|burut|burt)\b[^\d]*?(\d[\d.,]*)/', $f, $m)) {
            $blok['brut'] = beyan_kalem_sayi_oku($m[1]);
        }
        if (preg_match('/\bnet\b[^\d]*?(\d[\d.,]*)/', $f, $m)) {
            $blok['net'] = beyan_kalem_sayi_oku($m[1]);
        }
        $k = (string)preg_replace('/\b(?:b[uü]?r[uü]?t|net)\b\s*[:=\-]?\s*\d[\d.,]*/iu', ' ', $s);
        $ekle = function (string $cins, $adetHam) use (&$blok): void {
            $adet = beyan_kalem_sayi_oku((string)$adetHam);
            if ($adet === null) return;
            $blok['kasa'] = ($blok['kasa'] ?? 0) + (int)$adet;
            $c = tr_buyuk(trim($cins));
            if ($c !== '' && !in_array($c, $blok['cins'], true)) $blok['cins'][] = $c;
        };
        // "TAHTA : 576 KASA" / "PLASTİK 288 KASA"
        if (preg_match_all('/([^\d:=\-,;]*?)\s*[:=\-]?\s*(\d[\d.,]*)\s*kasa\b/iu', $k, $mm, PREG_SET_ORDER)) {
            foreach ($mm as $x) {
                $cins = trim($x[1]);
                if ($cins !== '' && preg_match('/\p{L}/u', $cins)) { $ekle($cins, $x[2]); continue; }
                // "576 TAHTA KASA" biçiminde cins sayıdan sonra gelir; yukarıdaki eşleşme cinssiz kaldı
            }
        }
        // "576 TAHTA KASA" / "288 PLASTİK KASA"
        if (preg_match_all('/(\d[\d.,]*)\s+([\p{L}]+)\s+kasa\b/iu', $k, $mm, PREG_SET_ORDER)) {
            foreach ($mm as $x) $ekle($x[2], $x[1]);
        }
    };
    foreach ($satirlar as $ham) {
        $s = trim((string)$ham);
        $s = trim((string)preg_replace('/^[^\p{L}\p{N}]+/u', '', $s));   // madde imi, yıldız, emoji, LRM vb.
        if ($s === '') continue;
        if (preg_match('/^(\d+)\s*palet\b\s*[:\-]?\s*(\S.*)$/iu', $s, $m)) {
            if ($cur !== null) $bloklar[] = $cur;
            $baslik = trim((string)preg_replace('/[^\p{L}\p{N}\)]+$/u', '', trim($m[2])));
            $kalan = '';
            if (preg_match('/\b(?:b[uü]?r[uü]?t|net)\b|\b(?:tahta|plastik|plastic|karton)\b|\d[\d.,]*\s*(?:\p{L}+\s+)?kasa\b/iu', $baslik, $pm, PREG_OFFSET_CAPTURE)
                && $pm[0][1] > 0) {
                $kalan = substr($baslik, $pm[0][1]);
                $baslik = trim(substr($baslik, 0, $pm[0][1]));
            }
            $baslik = trim((string)preg_replace('/[^\p{L}\p{N}\)]+$/u', '', $baslik));
            $cur = ['palet' => (int)$m[1], 'baslik' => $baslik, 'brut' => null, 'net' => null, 'kasa' => null, 'cins' => []];
            if ($kalan !== '') $isle($kalan, $cur);
            continue;
        }
        if ($cur === null) continue;
        $f = beyan_kalem_fold($s);
        if (preg_match('/^(alici|ilgili|cikis|numune)\b/', $f)) {
            $bloklar[] = $cur;
            $cur = null;
            continue;
        }
        $isle($s, $cur);
    }
    if ($cur !== null) $bloklar[] = $cur;
    if (!$bloklar) return [];

    // Bilinen ürünler: yerleşik + katalog (sözcük dizisi, uzun olan önce)
    $bilinen = [];
    $ekle = function (string $ad) use (&$bilinen) {
        $tok = array_values(array_filter(preg_split('/[^\p{L}\p{N}]+/u', beyan_kalem_fold($ad)) ?: [], fn($t) => $t !== ''));
        if ($tok) $bilinen[implode(' ', $tok)] = $tok;
    };
    foreach (beyan_kalem_bilinen_urunler() as $a) $ekle($a);
    foreach ($katalogUrunler as $u) $ekle((string)($u['ad'] ?? ''));
    uasort($bilinen, fn($a, $b) => count($b) <=> count($a));

    $out = [];
    foreach ($bloklar as $b) {
        $orjTok = array_values(array_filter(preg_split('/\s+/u', $b['baslik']) ?: [], fn($t) => $t !== ''));
        $foldTok = array_map(fn($t) => implode('', array_filter(preg_split('/[^\p{L}\p{N}]+/u', beyan_kalem_fold($t)) ?: [])), $orjTok);
        $urunTok = count($orjTok);   // varsayılan: tüm kalıntı ürün adı, çeşit boş (tahmin yok)
        foreach ($bilinen as $tok) {
            $k = count($tok);
            if ($k > count($foldTok)) continue;
            if (array_slice($foldTok, 0, $k) === $tok) { $urunTok = $k; break; }
        }
        $out[] = [
            'product_name'    => tr_buyuk(implode(' ', array_slice($orjTok, 0, $urunTok))),
            'product_variety' => tr_buyuk(implode(' ', array_slice($orjTok, $urunTok))),
            'pallet_count'    => $b['palet'],
            'crate_count'     => $b['kasa'],
            'crate_type'      => implode(' + ', $b['cins']),
            'gross_kg'        => beyan_kalem_sayi_cikti($b['brut']),
            'net_kg'          => beyan_kalem_sayi_cikti($b['net']),
        ];
    }
    return $out;
}
