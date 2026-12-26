<?php
// =========================================================
// config/kantar_alanlari_core.php — Mal Kabul Fişi ek alanları (v548)
//
// kantar_fisleri'ne EK kolonlar. YALNIZ migrate.php "Mal Kabul Alanları" kartından çağrılır (açık GO ile);
// sayfalar (kantar_create/edit/kantar.php/kantar_view) kolon yoksa ilgili alanı pasif/gizli gösterir, ALTER ATMAZ.
//   sofor       — şoför (Genel Bilgiler)
//   mal_sahibi  — malın sahibi (Malzeme ve Depo)
//   mustahsil   — müstahsil (Malzeme ve Depo; serbest ad)
//   bahce       — bahçe (Malzeme ve Depo)
//   urun_fiyati — ürün fiyatı (₺/kg; DECIMAL(12,2) NULL)
//   grup_dagitim — Gruplandırma: brüt neye göre bölünür, 'kasa' (varsayılan; eski fişler) | 'palet' (v731; hesap: kantar_grup_dist)
// Yalnız ekleyici: mevcut veriye dokunmaz, yabancı anahtar YOK.
// =========================================================
declare(strict_types=1);

/** @return array<string,string> kolon adı → ALTER parçası */
function kantar_alanlari_kolonlar(): array
{
    return [
        'sofor'       => "ADD COLUMN `sofor` VARCHAR(150) NOT NULL DEFAULT ''",
        'mal_sahibi'  => "ADD COLUMN `mal_sahibi` VARCHAR(150) NOT NULL DEFAULT ''",
        'mustahsil'   => "ADD COLUMN `mustahsil` VARCHAR(150) NOT NULL DEFAULT ''",
        'bahce'       => "ADD COLUMN `bahce` VARCHAR(150) NOT NULL DEFAULT ''",
        'urun_fiyati' => "ADD COLUMN `urun_fiyati` DECIMAL(12,2) NULL DEFAULT NULL",
        'grup_dagitim' => "ADD COLUMN `grup_dagitim` VARCHAR(10) NOT NULL DEFAULT 'kasa'",
    ];
}

/** Kolonu eksik alanların ekrandaki adları (formdaki "veritabanı güncellemesi gerekli" notu). @return list<string> */
function kantar_alanlari_eksik_adlar(PDO $pdo): array
{
    $adlar = ['sofor' => 'Şoför', 'mal_sahibi' => 'Malın Sahibi', 'mustahsil' => 'Müstahsil', 'bahce' => 'Bahçe',
              'urun_fiyati' => 'Ürün Fiyatı', 'grup_dagitim' => 'Kasaya / palete göre dağıtım seçimi'];
    return array_values(array_intersect_key($adlar, array_filter(kantar_alanlari_durum($pdo), static fn($v) => !$v)));
}

/**
 * stok.php SQL'i: bir grubun net kilosu (kantar_fisleri takma adı $f, kantar_gruplar = kg, toplamlar = tot).
 * Fişte "palete göre" seçiliyse palet sayısıyla, aksi hâlde eskisi gibi kasa sayısıyla böler. $secim = grup_dagitim kolonu var mı.
 */
function kantar_stok_grup_net_sql(string $f, bool $secim): string
{
    $net = static fn(string $say, string $top): string => "GREATEST(0,
            COALESCE($f.net_kg,0)*kg.$say/tot.$top
            - COALESCE(NULLIF(kg.kasa_dara_kg,0),COALESCE($f.kasa_dara,0))*kg.kasa_adedi
            - COALESCE(NULLIF(kg.palet_dara_kg,0),COALESCE($f.palet_dara,0))*kg.palet_sayisi)";
    return 'CASE ' . ($secim ? "WHEN $f.grup_dagitim = 'palet' AND tot.total_palet > 0 THEN " . $net('palet_sayisi', 'total_palet') . ' ' : '')
         . 'WHEN tot.total_kasa > 0 THEN ' . $net('kasa_adedi', 'total_kasa') . ' ELSE 0 END';
}

/** Mevcut kolon adları (istek başına bir kez okunur; migrasyon sonrası sıfırlanabilir). */
function kantar_alanlari_mevcut(PDO $pdo, bool $yenile = false): array
{
    static $onbellek = null;
    if ($onbellek === null || $yenile) {
        try {
            $onbellek = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'   // yalnız testler
                ? array_column($pdo->query('PRAGMA table_info(`kantar_fisleri`)')->fetchAll(PDO::FETCH_ASSOC), 'name')
                : $pdo->query('SHOW COLUMNS FROM `kantar_fisleri`')->fetchAll(PDO::FETCH_COLUMN);
        }
        catch (PDOException $e) { $onbellek = []; }
    }
    return $onbellek;
}

/** @return array<string,bool> kolon adı → var mı */
function kantar_alanlari_durum(PDO $pdo): array
{
    $mevcut = kantar_alanlari_mevcut($pdo);
    $d = [];
    foreach (array_keys(kantar_alanlari_kolonlar()) as $k) $d[$k] = in_array($k, $mevcut, true);
    return $d;
}

function kantar_alanlari_hazir(PDO $pdo): bool
{
    return !in_array(false, kantar_alanlari_durum($pdo), true);
}

/**
 * Formdan gelen ek alanları fişe yazar. Yalnız VAR olan kolonlar güncellenir (kolon yoksa sessizce atlanır).
 * Metin değerleri TR-büyük harfe çevrilir, kolon uzunluğuna (150) göre kırpılır.
 * Sayısal kolonlar (urun_fiyati) boşsa NULL, doluysa >=0 ve 2 ondalığa yuvarlanarak yazılır.
 * @param array<string,mixed> $post
 */
function kantar_alanlari_yaz(PDO $pdo, int $fis_id, array $post): void
{
    $durum = kantar_alanlari_durum($pdo);
    $set = []; $par = [];
    foreach ($durum as $kolon => $var) {
        if (!$var || !array_key_exists($kolon, $post)) continue;
        if ($kolon === 'urun_fiyati') {
            $raw = trim((string)$post[$kolon]);
            if ($raw === '') {
                $v = null;
            } else {
                $s = str_replace([' ', "\xc2\xa0"], '', $raw);
                if (str_contains($s, ',')) {
                    $s = str_replace(',', '.', str_replace('.', '', $s));
                }
                $v = is_numeric($s) ? round(max(0.0, (float)$s), 2) : null;
            }
            $set[] = "`$kolon` = ?"; $par[] = $v;
            continue;
        }
        if ($kolon === 'grup_dagitim') {
            $set[] = "`$kolon` = ?"; $par[] = kantar_dagitim($post);
            continue;
        }
        $v = trim((string)preg_replace('/\s+/u', ' ', (string)$post[$kolon]));
        $v = $v === '' ? '' : mb_substr(tr_upper($v), 0, 150, 'UTF-8');
        $set[] = "`$kolon` = ?"; $par[] = $v;
    }
    if (!$set) return;
    $par[] = $fis_id;
    $pdo->prepare('UPDATE `kantar_fisleri` SET ' . implode(', ', $set) . ' WHERE id = ?')->execute($par);
}

/**
 * Eksik kolonları ekler (idempotent). Yalnız migrate.php kartından çağrılır.
 * @return list<array{tablo:string,durum:string,mesaj:string}>
 */
function kantar_alanlari_migrate(PDO $pdo): array
{
    try { $pdo->query('SELECT 1 FROM `kantar_fisleri` LIMIT 0'); }
    catch (PDOException $e) { return [['tablo' => 'kantar_fisleri', 'durum' => 'hata', 'mesaj' => 'kantar_fisleri tablosu yok.']]; }
    $rapor = [];
    $mevcut = kantar_alanlari_mevcut($pdo, true);
    foreach (kantar_alanlari_kolonlar() as $kolon => $parca) {
        if (in_array($kolon, $mevcut, true)) { $rapor[] = ['tablo' => "kantar_fisleri.$kolon", 'durum' => 'var', 'mesaj' => 'Kolon zaten mevcut.']; continue; }
        try {
            $pdo->exec("ALTER TABLE `kantar_fisleri` $parca");
            $rapor[] = ['tablo' => "kantar_fisleri.$kolon", 'durum' => 'olusturuldu', 'mesaj' => 'Kolon eklendi.'];
        } catch (PDOException $e) {
            error_log('[kantar_alanlari_migrate] ' . $kolon . ': ' . $e->getMessage());
            $rapor[] = ['tablo' => "kantar_fisleri.$kolon", 'durum' => 'hata', 'mesaj' => 'Kolon eklenemedi (DB kullanıcısında ALTER yetkisi olmayabilir; ayrıntı sunucu günlüğünde).'];
        }
    }
    kantar_alanlari_mevcut($pdo, true);
    return $rapor;
}
