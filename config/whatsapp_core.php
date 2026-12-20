<?php
// =========================================================
// config/whatsapp_core.php — WhatsApp yapay zekâ ayarı + whatsapp_ayarlar şeması
//
// v683 (sahip kararı): eski Evolution API "WhatsApp Senkron / Yükleme Planı" modülü KALDIRILDI
// (whatsapp_yonetim.php ve api_whatsapp_webhook.php = 410). Bu dosyada yalnız şunlar kaldı:
//   • whatsapp_ayarlar şeması (migrate.php › WhatsApp kartı; tablo ve kolonlar SİLİNMEDİ)
//   • yapay zekâ sağlayıcısı + API anahtarı (whatsapp_ayarlar.ai_saglayici / ai_api_key) — WhatsApp beyan
//     ayrıştırması (config/chrome_whatsapp_bridge.php › cw_bridge_resolve_ai_service) bunu okur.
// Ekran: whatsapp_beyan_aktar.php › Ayarlar (yalnız yönetici). Anahtarın DEĞERİ hiçbir yerde gösterilmez/audit'e yazılmaz.
// =========================================================
declare(strict_types=1);

require_once __DIR__ . '/whatsapp_config.php';

function wa_simdi(): string { return date('Y-m-d H:i:s'); }

function wa_kolon_var(PDO $db, string $tablo, string $kolon): bool
{
    try {
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            foreach ($db->query('PRAGMA table_info(`' . str_replace('`', '', $tablo) . '`)') as $c) {
                if ($c['name'] === $kolon) return true;
            }
            return false;
        }
        // MySQL/MariaDB native prepared statements (ATTR_EMULATE_PREPARES=false) SHOW COLUMNS ... LIKE ? desteklemez
        $st = $db->prepare('SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1');
        $st->execute([$tablo, $kolon]);
        return (bool)$st->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

/** whatsapp_mesaj_loglari + whatsapp_ayarlar var mı? (yoksa sayfa kurulum notu gösterir, webhook 200 + 'sema' döner) */
function whatsapp_tablolar_hazir(PDO $db): bool
{
    try {
        $db->query('SELECT 1 FROM whatsapp_mesaj_loglari LIMIT 0');
        $db->query('SELECT 1 FROM whatsapp_ayarlar LIMIT 0');
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

/** v686: yedek yapay zekâ anahtarı kolonu (yalnız migrate.php › WhatsApp kartı ekler). */
function wa_ai_yedek_kolon_var(PDO $db): bool
{
    return whatsapp_tablolar_hazir($db) && wa_kolon_var($db, 'whatsapp_ayarlar', 'ai_yedek_api_key');
}

/** migrate.php kartı: temel şema + v686 yedek anahtar kolonu. */
function whatsapp_sema_tam(PDO $db): bool
{
    return whatsapp_sema_hazir($db) && wa_ai_yedek_kolon_var($db);
}

/** Tablolar + panel API kolonlarının tamamı mevcut mu? (ayar okuma/yazma için; v686 yedek kolonu ARANMAZ) */
function whatsapp_sema_hazir(PDO $db): bool
{
    if (!whatsapp_tablolar_hazir($db)) return false;
    foreach (['evolution_url', 'evolution_api_key', 'webhook_secret', 'ai_api_key'] as $k) {
        if (!wa_kolon_var($db, 'whatsapp_ayarlar', $k)) return false;
    }
    return true;
}

/**
 * İdempotent şema kurulumu/güncellemesi (migrate.php › WhatsApp kartı).
 * Mevcut tablolara dokunmaz; yalnız whatsapp_mesaj_loglari + whatsapp_ayarlar (ve eksik API kolonları) ekler.
 * @return list<array{tablo:string, durum:string, mesaj:string}>
 */
function whatsapp_migrate(PDO $db): array
{
    $sqlite = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    $sonuc = [];
    $tablolar = [
        'whatsapp_mesaj_loglari' => $sqlite
            ? "CREATE TABLE IF NOT EXISTS whatsapp_mesaj_loglari (
                id INTEGER PRIMARY KEY AUTOINCREMENT, message_id TEXT NOT NULL UNIQUE, remote_jid TEXT NOT NULL,
                is_group INTEGER NOT NULL DEFAULT 0, sender_name TEXT NOT NULL DEFAULT '', sender_phone TEXT NOT NULL DEFAULT '',
                raw_message TEXT NOT NULL, parsed_data TEXT NULL, durum TEXT NOT NULL DEFAULT 'eksik_bilgi',
                plaka TEXT NULL, yukleme_tarihi TEXT NULL, guven_skoru INTEGER NOT NULL DEFAULT 0,
                loading_record_id INTEGER NULL, hata_mesaji TEXT NULL, created_at TEXT NOT NULL, updated_at TEXT NULL
              )"
            : "CREATE TABLE IF NOT EXISTS `whatsapp_mesaj_loglari` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT, `message_id` VARCHAR(120) NOT NULL, `remote_jid` VARCHAR(100) NOT NULL,
                `is_group` TINYINT(1) NOT NULL DEFAULT 0, `sender_name` VARCHAR(150) NOT NULL DEFAULT '', `sender_phone` VARCHAR(50) NOT NULL DEFAULT '',
                `raw_message` TEXT NOT NULL, `parsed_data` LONGTEXT NULL, `durum` VARCHAR(30) NOT NULL DEFAULT 'eksik_bilgi',
                `plaka` VARCHAR(30) NULL, `yukleme_tarihi` DATE NULL, `guven_skoru` TINYINT UNSIGNED NOT NULL DEFAULT 0,
                `loading_record_id` INT NULL, `hata_mesaji` VARCHAR(255) NULL, `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` DATETIME NULL DEFAULT NULL, PRIMARY KEY (`id`), UNIQUE KEY `uq_wa_message_id` (`message_id`),
                KEY `idx_wa_durum_id` (`durum`, `id`), KEY `idx_wa_jid` (`remote_jid`),
                KEY `idx_wa_plaka_tarih` (`plaka`, `yukleme_tarihi`), KEY `idx_wa_record` (`loading_record_id`)
              ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'whatsapp_ayarlar' => $sqlite
            ? "CREATE TABLE IF NOT EXISTS whatsapp_ayarlar (
                id INTEGER PRIMARY KEY, instance_adi TEXT NOT NULL DEFAULT '', secili_gruplar TEXT NULL,
                ai_saglayici TEXT NOT NULL DEFAULT 'groq', otomatik_taslak INTEGER NOT NULL DEFAULT 1,
                evolution_url TEXT NOT NULL DEFAULT '', evolution_api_key TEXT NOT NULL DEFAULT '',
                webhook_secret TEXT NOT NULL DEFAULT '', ai_api_key TEXT NOT NULL DEFAULT '',
                guncelleyen_id INTEGER NULL, updated_at TEXT NULL
              )"
            : "CREATE TABLE IF NOT EXISTS `whatsapp_ayarlar` (
                `id` TINYINT UNSIGNED NOT NULL, `instance_adi` VARCHAR(80) NOT NULL DEFAULT '', `secili_gruplar` TEXT NULL,
                `ai_saglayici` VARCHAR(20) NOT NULL DEFAULT 'groq', `otomatik_taslak` TINYINT(1) NOT NULL DEFAULT 1,
                `evolution_url` VARCHAR(255) NOT NULL DEFAULT '', `evolution_api_key` VARCHAR(255) NOT NULL DEFAULT '',
                `webhook_secret` VARCHAR(255) NOT NULL DEFAULT '', `ai_api_key` VARCHAR(255) NOT NULL DEFAULT '',
                `guncelleyen_id` INT NULL, `updated_at` DATETIME NULL DEFAULT NULL, PRIMARY KEY (`id`)
              ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ];
    foreach ($tablolar as $ad => $ddl) {
        $onceVar = false;
        try { $db->query('SELECT 1 FROM `' . $ad . '` LIMIT 0'); $onceVar = true; } catch (Throwable $e) {}
        try {
            $db->exec($ddl);
            $sonuc[] = ['tablo' => $ad, 'durum' => $onceVar ? 'mevcut' : 'olusturuldu', 'mesaj' => $onceVar ? 'Tablo zaten mevcut.' : 'Tablo oluşturuldu.'];
        } catch (Throwable $e) {
            $sonuc[] = ['tablo' => $ad, 'durum' => 'hata', 'mesaj' => $e->getMessage()];
        }
    }
    foreach (['evolution_url', 'evolution_api_key', 'webhook_secret', 'ai_api_key', 'ai_yedek_api_key'] as $kolon) {
        if (wa_kolon_var($db, 'whatsapp_ayarlar', $kolon)) {
            $sonuc[] = ['tablo' => 'whatsapp_ayarlar.' . $kolon, 'durum' => 'mevcut', 'mesaj' => 'Kolon zaten mevcut.'];
            continue;
        }
        try {
            $tip = $sqlite ? "TEXT NOT NULL DEFAULT ''" : "VARCHAR(255) NOT NULL DEFAULT ''";
            $db->exec('ALTER TABLE whatsapp_ayarlar ADD COLUMN ' . $kolon . ' ' . $tip);
            $sonuc[] = ['tablo' => 'whatsapp_ayarlar.' . $kolon, 'durum' => 'olusturuldu', 'mesaj' => 'Kolon eklendi.'];
        } catch (Throwable $e) {
            $sonuc[] = ['tablo' => 'whatsapp_ayarlar.' . $kolon, 'durum' => 'hata', 'mesaj' => $e->getMessage()];
        }
    }
    try {
        if (!(bool)$db->query('SELECT 1 FROM whatsapp_ayarlar WHERE id = 1')->fetchColumn()) {
            $db->exec("INSERT INTO whatsapp_ayarlar (id, instance_adi, secili_gruplar, ai_saglayici, otomatik_taslak) VALUES (1, '', '[]', 'groq', 1)");
        }
    } catch (Throwable $e) {
        $sonuc[] = ['tablo' => 'whatsapp_ayarlar(id=1)', 'durum' => 'hata', 'mesaj' => $e->getMessage()];
    }
    return $sonuc;
}

/**
 * Etkin yapay zekâ ayarı (anahtarın değeri DÖNMEZ).
 * @return array{tablo:bool, saglayici:string, anahtar_var:bool, kaynak:string, yedek_kolon:bool, yedek_saglayici:string,
 *               yedek_var:bool, yedek_kaynak:string}  kaynak: 'panel' | 'sunucu' | 'yok'
 */
function wa_ai_ayar_oku(PDO $db): array
{
    $saglayici = in_array((string)AI_PROVIDER, ['groq', 'gemini'], true) ? (string)AI_PROVIDER : 'groq';
    $sunucu = trim((string)AI_API_KEY) !== '';
    $yedekSunucu = trim((string)AI_YEDEK_API_KEY) !== '';
    $a = ['tablo' => false, 'saglayici' => $saglayici, 'anahtar_var' => $sunucu, 'kaynak' => $sunucu ? 'sunucu' : 'yok',
          'yedek_kolon' => false, 'yedek_saglayici' => wa_yedek_saglayici($saglayici),
          'yedek_var' => $yedekSunucu, 'yedek_kaynak' => $yedekSunucu ? 'sunucu' : 'yok'];
    if (!whatsapp_sema_hazir($db)) return $a;
    $a['tablo'] = true;
    try {
        $r = $db->query('SELECT ai_saglayici, ai_api_key FROM whatsapp_ayarlar WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $r = false;
    }
    if (is_array($r)) {
        if (in_array((string)$r['ai_saglayici'], ['groq', 'gemini'], true)) $a['saglayici'] = (string)$r['ai_saglayici'];
        if (trim((string)($r['ai_api_key'] ?? '')) !== '') { $a['anahtar_var'] = true; $a['kaynak'] = 'panel'; }
    }
    $a['yedek_saglayici'] = wa_yedek_saglayici($a['saglayici']);
    if (wa_ai_yedek_kolon_var($db)) {
        $a['yedek_kolon'] = true;
        try {
            $y = trim((string)$db->query('SELECT ai_yedek_api_key FROM whatsapp_ayarlar WHERE id = 1')->fetchColumn());
        } catch (Throwable $e) {
            $y = '';
        }
        if ($y !== '') { $a['yedek_var'] = true; $a['yedek_kaynak'] = 'panel'; }
    }
    return $a;
}

/**
 * Yapay zekâ sağlayıcısını ve (verildiyse) API anahtarını kaydeder. Boş anahtar = mevcut anahtar KALIR.
 * $sil = true ise paneldeki anahtar silinir (sunucu sabiti varsa o kullanılır). Audit'e DEĞER yazılmaz.
 */
function wa_ai_ayar_kaydet(PDO $db, string $saglayici, string $anahtar, bool $sil, ?int $kullaniciId, string $yedekAnahtar = '', bool $yedekSil = false): void
{
    if (!whatsapp_sema_hazir($db)) throw new RuntimeException('WhatsApp ayar tablosu kurulmamış: Şema panelinde "WhatsApp" kartını çalıştırın.');
    if (!in_array($saglayici, ['groq', 'gemini'], true)) throw new InvalidArgumentException('Geçersiz yapay zekâ sağlayıcısı.');
    $anahtar = trim($anahtar);
    if ($anahtar !== '' && !preg_match('/^[\x21-\x7E]{20,255}$/', $anahtar)) {
        throw new InvalidArgumentException('API anahtarı geçersiz görünüyor (boşluksuz, en az 20 karakter). Sağlayıcının verdiği anahtarı tam olarak yapıştırın.');
    }
    $yedekAnahtar = trim($yedekAnahtar);
    $yedekKolon = wa_ai_yedek_kolon_var($db);
    if (($yedekAnahtar !== '' || $yedekSil) && !$yedekKolon) {
        throw new RuntimeException('Yedek anahtar için Şema panelinde "WhatsApp" kartını çalıştırın.');
    }
    if ($yedekAnahtar !== '' && !preg_match('/^[\x21-\x7E]{20,255}$/', $yedekAnahtar)) {
        throw new InvalidArgumentException('Yedek API anahtarı geçersiz görünüyor (boşluksuz, en az 20 karakter).');
    }
    $mevcut = $db->query('SELECT ai_saglayici, ai_api_key FROM whatsapp_ayarlar WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
    $yeniAnahtar = $sil ? '' : ($anahtar !== '' ? $anahtar : (string)($mevcut['ai_api_key'] ?? ''));
    if (is_array($mevcut)) {
        $db->prepare('UPDATE whatsapp_ayarlar SET ai_saglayici = ?, ai_api_key = ?, guncelleyen_id = ?, updated_at = ? WHERE id = 1')
           ->execute([$saglayici, $yeniAnahtar, $kullaniciId, wa_simdi()]);
    } else {
        $db->prepare("INSERT INTO whatsapp_ayarlar (id, instance_adi, secili_gruplar, ai_saglayici, otomatik_taslak, ai_api_key, guncelleyen_id, updated_at) VALUES (1, '', '[]', ?, 0, ?, ?, ?)")
           ->execute([$saglayici, $yeniAnahtar, $kullaniciId, wa_simdi()]);
    }
    if ($yedekKolon && ($yedekAnahtar !== '' || $yedekSil)) {
        $db->prepare('UPDATE whatsapp_ayarlar SET ai_yedek_api_key = ? WHERE id = 1')->execute([$yedekSil ? '' : $yedekAnahtar]);
    }
    if (function_exists('audit_log_event')) {
        audit_log_event('update', 'whatsapp_ai', 1,
            ['ai_saglayici' => (string)($mevcut['ai_saglayici'] ?? '')],
            ['ai_saglayici' => $saglayici, 'anahtar_degisti' => $sil || $anahtar !== '', 'anahtar_silindi' => $sil,
             'yedek_degisti' => $yedekSil || $yedekAnahtar !== '', 'yedek_silindi' => $yedekSil]);
    }
}
