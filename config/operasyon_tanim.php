<?php
// =========================================================
// config/operasyon_tanim.php — Operasyon Tanımları (v612; sayfa: ihracat_tanimlari.php, TEK yazma ucu: operasyon_tanim_kaydet.php)
//   Bölge · Lokasyon · Şoför · Plaka · Ülke · Gümrük Kapısı · Hat/Ulaşım · Marka · Ürün Çeşidi — düz ad listeleri (tohum YOK).
//   Kayıtlar başka tablolara BAĞLANMAZ: seçilen ad serbest metin olarak kopyalanır (kullanım sayacı / FK yok), bu yüzden silme serbesttir.
//   Şema YALNIZ migrate.php › "Operasyon Tanımları" kartından (op_tanim_migrate); tablo yokken okuyucular [] döner, sayfa "kurulmadı" der.
// Include-only: yalnız fonksiyon/sabit bildirir.
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/buyuk_harf.php';
require_once __DIR__ . '/muhasebe_roller.php';   // v613: op_tanim_yaz_can → muhasebe_sayfa_islem_can (Roller, varsayılan kapalı; yan etkisiz)

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

/** tur => görünen ad (sekme sırası). */
function op_tanim_turleri(): array
{
    return ['bolge' => 'Bölge', 'lokasyon' => 'Lokasyon', 'sofor' => 'Şoför', 'plaka' => 'Plaka', 'ulke' => 'Ülke',
        'gumruk_kapisi' => 'Gümrük Kapısı', 'hat' => 'Hat/Ulaşım', 'marka' => 'Marka', 'urun_cesidi' => 'Ürün Çeşidi'];
}

function op_tanim_tablolar(): array
{
    return ['operasyon_tanimlar' => "CREATE TABLE IF NOT EXISTS `operasyon_tanimlar` (
  `id`         INT AUTO_INCREMENT PRIMARY KEY,
  `tur`        VARCHAR(20)  NOT NULL,
  `ad`         VARCHAR(150) NOT NULL,
  `kod`        VARCHAR(20)  NULL DEFAULT NULL,
  `sira`       INT          NOT NULL DEFAULT 0,
  `aktif`      TINYINT(1)   NOT NULL DEFAULT 1,
  `created_at` DATETIME     NULL DEFAULT NULL,
  `created_by` INT          NULL DEFAULT NULL,
  `updated_at` DATETIME     NULL DEFAULT NULL,
  `updated_by` INT          NULL DEFAULT NULL,
  UNIQUE KEY `uq_op_tanim_tur_ad` (`tur`, `ad`),
  KEY `idx_op_tanim_tur` (`tur`, `aktif`, `sira`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"];
}

/** Tablo var mı? (istek içi yalnız olumlu sonuç önbelleklenir.) */
function op_tanim_hazir(PDO $pdo): bool
{
    static $var = [];
    $k = spl_object_id($pdo);
    if (isset($var[$k])) return true;
    try { $pdo->query('SELECT 1 FROM `operasyon_tanimlar` LIMIT 0'); return $var[$k] = true; } catch (PDOException $e) { return false; }
}

/**
 * Yalnız CREATE TABLE IF NOT EXISTS (ALTER/tohum yok); yalnız migrate.php kartından çağrılır.
 * TEST KANCASI: $GLOBALS['_op_tanim_ddl_calistir'] = fn(PDO,string $ad,string $ddl): void.
 * @return list<array{tablo:string,durum:string,mesaj:string}>
 */
function op_tanim_migrate(PDO $pdo): array
{
    $rapor = [];
    $kanca = $GLOBALS['_op_tanim_ddl_calistir'] ?? null;
    foreach (op_tanim_tablolar() as $ad => $ddl) {
        try { $pdo->query("SELECT 1 FROM `$ad` LIMIT 0"); $rapor[] = ['tablo' => $ad, 'durum' => 'var', 'mesaj' => 'Tablo zaten mevcut.']; continue; } catch (PDOException $e) { /* yok: oluştur */ }
        try {
            if (is_callable($kanca)) $kanca($pdo, $ad, $ddl); else $pdo->exec($ddl);
            $rapor[] = ['tablo' => $ad, 'durum' => 'olusturuldu', 'mesaj' => 'Tablo oluşturuldu.'];
        } catch (PDOException $e) {
            error_log('[op_tanim_migrate] ' . $ad . ': ' . $e->getMessage());
            $rapor[] = ['tablo' => $ad, 'durum' => 'hata', 'mesaj' => 'Tablo oluşturulamadı (ayrıntı sunucu günlüğünde).'];
        }
    }
    return $rapor;
}

/** TR-duyarsız karşılaştırma anahtarı ("FİRMA" == "Firma" == "Fırma"). */
function op_tanim_fold(string $s): string
{
    return mb_strtolower(trim((string)preg_replace('/\s+/u', ' ', strtr($s, ['İ' => 'i', 'I' => 'i', 'ı' => 'i']))), 'UTF-8');
}

/** Tam liste (aktif+pasif) ya da yalnız aktif. Tablo/tür yoksa []. @return list<array<string,mixed>> */
function op_tanim_listesi(PDO $pdo, string $tur, bool $yalnizAktif = true): array
{
    if (!isset(op_tanim_turleri()[$tur])) return [];
    try {
        $st = $pdo->prepare('SELECT * FROM `operasyon_tanimlar` WHERE tur = ?' . ($yalnizAktif ? ' AND aktif = 1' : '') . ' ORDER BY sira, ad, id');
        $st->execute([$tur]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        return [];
    }
}

/** Öneri listeleri (datalist/select) için yalnız aktif adlar, sıraya göre. Tablo yokken []. @return list<string> */
function op_tanim_adlari(PDO $pdo, string $tur): array
{
    return array_values(array_map(static fn(array $r): string => (string)$r['ad'], op_tanim_listesi($pdo, $tur, true)));
}

function op_tanim_bul(PDO $pdo, int $id): ?array
{
    try {
        $st = $pdo->prepare('SELECT * FROM `operasyon_tanimlar` WHERE id = ?');
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r === false ? null : $r;
    } catch (PDOException $e) {
        return null;
    }
}

function op_tanim_hata(string $msg, array $ek = []): array { return ['ok' => false, 'hata' => $msg, 'id' => null] + $ek; }

/** Ekle ($id null) ya da düzenle. Ad 1–150 karakter, tür içinde TR-duyarsız tekil. @return array{ok:bool,hata:?string,id:?int} */
function op_tanim_kaydet(PDO $pdo, string $tur, string $ad, int $sira, int $uid, ?int $id = null): array
{
    if (!op_tanim_hazir($pdo)) return op_tanim_hata('Operasyon Tanımları tablosu kurulmamış. Yönetici: Şema Migrasyon › Operasyon Tanımları.');
    if (!isset(op_tanim_turleri()[$tur])) return op_tanim_hata('Geçersiz tanım türü.');
    $ad = tr_buyuk($ad);
    if ($ad === '' || mb_strlen($ad) > 150) return op_tanim_hata('Ad 1-150 karakter olmalı.', ['alanlar' => ['ad' => 'Ad 1-150 karakter olmalı.']]);
    if ($sira < 0 || $sira > 99999) return op_tanim_hata('Sıra 0-99999 olmalı.', ['alanlar' => ['sira' => 'Sıra 0-99999 olmalı.']]);
    $st = $pdo->prepare('SELECT id, ad, sira FROM `operasyon_tanimlar` WHERE tur = ?');
    $st->execute([$tur]);
    $eski = null;
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if ($id !== null && (int)$r['id'] === $id) $eski = $r;
        elseif (op_tanim_fold((string)$r['ad']) === op_tanim_fold($ad)) return op_tanim_hata('Bu ad zaten tanımlı.', ['alanlar' => ['ad' => 'Bu ad zaten tanımlı.']]);
    }
    $now = date('Y-m-d H:i:s');
    try {
        if ($id === null) {
            $pdo->prepare('INSERT INTO `operasyon_tanimlar` (tur, ad, kod, sira, aktif, created_at, created_by) VALUES (?, ?, NULL, ?, 1, ?, ?)')
                ->execute([$tur, $ad, $sira, $now, $uid > 0 ? $uid : null]);
            $yid = (int)$pdo->lastInsertId();
            audit_log_event('create', 'operasyon_tanim', $yid, null, op_tanim_audit_veri(['tur' => $tur, 'ad' => $ad, 'sira' => $sira]));
            return ['ok' => true, 'hata' => null, 'id' => $yid];
        }
        if ($eski === null) return op_tanim_hata('Tanım bulunamadı.');
        $pdo->prepare('UPDATE `operasyon_tanimlar` SET ad = ?, sira = ?, updated_at = ?, updated_by = ? WHERE id = ?')
            ->execute([$ad, $sira, $now, $uid > 0 ? $uid : null, $id]);
        audit_log_event('update', 'operasyon_tanim', $id, op_tanim_audit_veri(['tur' => $tur, 'ad' => $eski['ad'], 'sira' => (int)$eski['sira']]), op_tanim_audit_veri(['tur' => $tur, 'ad' => $ad, 'sira' => $sira]));
        return ['ok' => true, 'hata' => null, 'id' => $id];
    } catch (PDOException $e) {
        // UNIQUE(tur, ad) yarışı (MySQL ci eşleşmesi) → tekil hata; diğerleri günlüğe
        if ((string)$e->getCode() === '23000') return op_tanim_hata('Bu ad zaten tanımlı.', ['alanlar' => ['ad' => 'Bu ad zaten tanımlı.']]);
        error_log('[op_tanim_kaydet] ' . $e->getMessage());
        return op_tanim_hata('İşlem sırasında sunucu hatası oluştu.');
    }
}

/** Audit verisi: şoför adı ve plaka kişisel veridir → değer yazılmaz, yalnız uzunluk (proje kuralı: audit'e kişi adı yazılmaz). */
function op_tanim_audit_veri(array $v): array
{
    if (in_array((string)($v['tur'] ?? ''), ['sofor', 'plaka'], true) && array_key_exists('ad', $v)) {
        $v['ad'] = '[' . mb_strlen((string)$v['ad'], 'UTF-8') . ' karakter]';
    }
    return $v;
}

function op_tanim_durum(PDO $pdo, int $id, bool $aktif, int $uid): array
{
    $t = op_tanim_bul($pdo, $id);
    if ($t === null) return op_tanim_hata('Tanım bulunamadı.');
    $pdo->prepare('UPDATE `operasyon_tanimlar` SET aktif = ?, updated_at = ?, updated_by = ? WHERE id = ?')
        ->execute([$aktif ? 1 : 0, date('Y-m-d H:i:s'), $uid > 0 ? $uid : null, $id]);
    audit_log_event($aktif ? 'activate' : 'deactivate', 'operasyon_tanim', $id, op_tanim_audit_veri(['tur' => $t['tur'], 'ad' => $t['ad'], 'aktif' => (int)$t['aktif']]), ['aktif' => $aktif ? 1 : 0]);
    return ['ok' => true, 'hata' => null, 'id' => $id];
}

/** Kullanım izlenmediği (ad serbest metin olarak kopyalanır) için kayıt doğrudan silinir. */
function op_tanim_sil(PDO $pdo, int $id, int $uid): array
{
    $t = op_tanim_bul($pdo, $id);
    if ($t === null) return op_tanim_hata('Tanım bulunamadı.');
    $pdo->prepare('DELETE FROM `operasyon_tanimlar` WHERE id = ?')->execute([$id]);
    audit_log_event('delete', 'operasyon_tanim', $id, op_tanim_audit_veri(['tur' => $t['tur'], 'ad' => $t['ad']]), null);
    return ['ok' => true, 'hata' => null, 'id' => $id];
}

/**
 * Yazma kapısı (v613): yönetici her zaman; diğer roller Roller › Operasyon Tanımları satırındaki kendi anahtarlarıyla
 * (`muhasebe.ihracat_tanimlari.create|edit|delete`, varsayılan KAPALI, tohum/türetme yok) + sayfa okuma izni.
 * $eylem: create (yeni tanım) · edit (ad/sıra düzeltme, aktif/pasif) · delete (silme) · '' = herhangi biri (yazma arayüzü çizilsin mi).
 */
function op_tanim_yaz_can(string $eylem = ''): bool
{
    if (function_exists('is_admin') && is_admin()) return true;
    if (!function_exists('muhasebe_sayfa_islem_can')) return false;
    if ($eylem === '') {
        foreach (['create', 'edit', 'delete'] as $e) if (muhasebe_sayfa_islem_can('ihracat_tanimlari', $e)) return true;
        return false;
    }
    return in_array($eylem, ['create', 'edit', 'delete'], true) && muhasebe_sayfa_islem_can('ihracat_tanimlari', $eylem);
}

/** Yazma ucunun kabul ettiği dönüş adresi (yalnız bu sayfa). */
function op_tanim_geri_guvenli(mixed $g): string
{
    $g = is_string($g) ? $g : '';
    return preg_match('/^ihracat_tanimlari\.php(\?[A-Za-z0-9_=&%-]*)?$/', $g) === 1 ? $g : 'ihracat_tanimlari.php';
}
