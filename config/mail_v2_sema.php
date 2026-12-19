<?php
// =========================================================
// config/mail_v2_sema.php — Mail Merkezi Webmail (v2) şeması (docs/MAIL_WEBMAIL_PLAN.md › Şema)
//
// Kurallar:
//  • YALNIZ migrate.php › "Mail Merkezi — Webmail (v2)" kartı (admin + CSRF + audit)
//    mail_v2_migrate() çağırır; hiçbir sayfa isteği şema değiştirmez.
//  • config/mail_core.php'ye DOKUNULMAZ: mail_tablolar() / mail_sema_hazir() aynı kalır,
//    böylece v2 kurulmadan da Mail Merkezi + OGL/Frugro "Mailden al" çalışmaya devam eder.
//  • Yalnız EKLER: 2 yeni tablo + mevcut tablolara NULL'lanabilir / DEFAULT'lu kolonlar +
//    indeksler + tek veri adımı (sahipsiz hesaba sahip yazma). Hiçbir kolon/tablo/satır SİLİNMEZ
//    (mail_account_users ve satırları yerinde kalır; artık kullanılmaz).
//  • Özellik kodu v2 alanlarını yalnız mail_v2_hazir() / mail_v2_kolon_var() true iken kullanır.
//  • İndeks anahtarları ≤ 767 bayt (utf8mb4 = 4 bayt/karakter, en kötü satır biçimi).
//
// TEST KANCASI: $GLOBALS['_mail_v2_ddl_calistir'] = fn(PDO $pdo, string $ad, string $ddl): void
//   (SQLite testleri MySQL DDL'ini çevirip uygular; bkz. scripts/_mail_test_sema.php).
// =========================================================
declare(strict_types=1);

require_once __DIR__ . '/mail_core.php';

/** @return array<string,string> yeni tablo adı → CREATE TABLE (yalnız ekleyici). Sıra önemli değil (FK'ler mevcut mail tablolarına). */
function mail_v2_tablolar(): array
{
    $son = " ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC";
    $t = [];

    // Klasör adı IMAP'ta büyük/küçük harf DUYARLIDIR; utf8mb4_unicode_ci UNIQUE "Foo"/"foo"yu çakıştırırdı
    // ve VARCHAR(190)+INT = 764 bayt sınırda. Bu yüzden benzersizlik mail_messages.message_id_hash
    // deseniyle `name_hash` = sha1(name) üzerinden (mail_v2_klasor_hash()).
    $t['mail_folders'] = "CREATE TABLE IF NOT EXISTS `mail_folders` (
        `id`           INT AUTO_INCREMENT PRIMARY KEY,
        `account_id`   INT          NOT NULL,
        `name`         VARCHAR(190) NOT NULL,
        `name_hash`    CHAR(40)     NOT NULL,
        `delimiter`    VARCHAR(4)   NULL DEFAULT NULL,
        `special_use`  VARCHAR(20)  NULL DEFAULT NULL,
        `role`         VARCHAR(10)  NOT NULL DEFAULT 'custom',
        `sync_enabled` TINYINT(1)   NOT NULL DEFAULT 1,
        `selectable`   TINYINT(1)   NOT NULL DEFAULT 1,
        `sort_order`   INT          NOT NULL DEFAULT 0,
        `unread_count` INT          NOT NULL DEFAULT 0,
        `total_count`  INT          NOT NULL DEFAULT 0,
        `last_list_at` DATETIME     NULL DEFAULT NULL,
        `created_at`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY `uq_mf_name` (`account_id`, `name_hash`),
        INDEX `idx_mf_role` (`account_id`, `role`),
        CONSTRAINT `fk_mf_account` FOREIGN KEY (`account_id`)
            REFERENCES `mail_accounts`(`id`) ON DELETE CASCADE ON UPDATE RESTRICT
    )" . $son;

    // Giden ekler: dosya storage/ altında (web'e kapalı), gönderimden sonra silinir. İletilen
    // mailin ekleri IMAP'tan alınacaksa depo_yolu boş, kaynak_msg_id + kaynak_part dolu.
    // outbox_id / kaynak_msg_id BIGINT: mail_outbox.id ve mail_messages.id BIGINT (FK tip eşleşmesi).
    $t['mail_outbox_ekler'] = "CREATE TABLE IF NOT EXISTS `mail_outbox_ekler` (
        `id`            INT AUTO_INCREMENT PRIMARY KEY,
        `outbox_id`     BIGINT       NOT NULL,
        `dosya_adi`     VARCHAR(255) NOT NULL,
        `mime`          VARCHAR(100) NOT NULL,
        `boyut`         INT          NOT NULL,
        `depo_yolu`     VARCHAR(255) NULL DEFAULT NULL,
        `kaynak_msg_id` BIGINT       NULL DEFAULT NULL,
        `kaynak_part`   VARCHAR(40)  NULL DEFAULT NULL,
        `created_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_moe_outbox` (`outbox_id`),
        CONSTRAINT `fk_moe_outbox` FOREIGN KEY (`outbox_id`)
            REFERENCES `mail_outbox`(`id`) ON DELETE CASCADE ON UPDATE RESTRICT
    )" . $son;

    return $t;
}

/**
 * Mevcut mail tablolarına eklenecek kolonlar. HEPSİ NULL'lanabilir ya da DEFAULT'lu:
 * eski INSERT'ler (testler dahil) değişmeden çalışır.
 * @return array<string,array<string,string>> tablo → [kolon → DDL parçası]
 */
function mail_v2_kolonlar(): array
{
    return [
        'mail_accounts' => [
            'owner_user_id'  => 'INT NULL DEFAULT NULL',
            'siparis_tara'   => 'TINYINT(1) NOT NULL DEFAULT 0',
            'trash_folder'   => 'VARCHAR(100) NULL DEFAULT NULL',
            'drafts_folder'  => 'VARCHAR(100) NULL DEFAULT NULL',
            'junk_folder'    => 'VARCHAR(100) NULL DEFAULT NULL',
            'archive_folder' => 'VARCHAR(100) NULL DEFAULT NULL',
            'signature'      => 'TEXT NULL',
        ],
        'mail_messages' => [
            'deleted_at' => 'DATETIME NULL DEFAULT NULL',
            'flagged'    => 'TINYINT(1) NOT NULL DEFAULT 0',
        ],
        'mail_outbox' => [
            'to_addrs'   => 'TEXT NULL',
            'cc_addrs'   => 'TEXT NULL',
            'bcc_addrs'  => 'TEXT NULL',
            'kind'       => 'VARCHAR(10) NULL DEFAULT NULL',
            'fwd_msg_id' => 'BIGINT NULL DEFAULT NULL',
        ],
    ];
}

/**
 * Mevcut tablolara eklenecek indeksler (CREATE INDEX — MySQL + SQLite ortak söz dizimi).
 * @return array<string,array{0:string,1:list<string>}> indeks adı → [tablo, kolonlar]
 */
function mail_v2_indeksler(): array
{
    return [
        'idx_ma_owner'    => ['mail_accounts', ['owner_user_id']],
        'idx_mm_fold_del' => ['mail_messages', ['account_id', 'folder', 'deleted_at']],   // 4 + 400 + 8 = 412 bayt
    ];
}

/** Klasör benzersizlik anahtarı (mail_folders.name_hash). IMAP adı olduğu gibi (harf duyarlı). */
function mail_v2_klasor_hash(string $ad): string
{
    return sha1($ad);
}

/** Kolon var mı — MySQL + SQLite; istek içinde yalnız "var" önbelleklenir (migrate sonrası aynı istekte doğru okunsun). */
function mail_v2_kolon_var(PDO $pdo, string $tablo, string $kolon): bool
{
    static $var = [];
    $k = spl_object_id($pdo) . ':' . $tablo . '.' . $kolon;
    if (isset($var[$k])) return true;
    if (!preg_match('/^[a-z_]+$/', $tablo) || !preg_match('/^[a-z_]+$/', $kolon)) return false;
    try {
        $pdo->query("SELECT `{$kolon}` FROM `{$tablo}` LIMIT 0");
        return $var[$k] = true;
    } catch (Throwable $e) {
        return false;
    }
}

/** İndeks var mı — MySQL (information_schema) + SQLite (sqlite_master). Hata → false. */
function mail_v2_indeks_var(PDO $pdo, string $tablo, string $indeks): bool
{
    if (!preg_match('/^[a-z_]+$/', $tablo) || !preg_match('/^[a-z_]+$/', $indeks)) return false;
    try {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $st = $pdo->prepare("SELECT 1 FROM sqlite_master WHERE type = 'index' AND name = ? AND tbl_name = ?");
            $st->execute([$indeks, $tablo]);
            return (bool)$st->fetchColumn();
        }
        $st = $pdo->prepare('SELECT 1 FROM information_schema.STATISTICS
                             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? LIMIT 1');
        $st->execute([$tablo, $indeks]);
        return (bool)$st->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * v2 şeması TAM kurulu mu (temel mail tabloları + 2 yeni tablo + tüm yeni kolonlar).
 * Asla istisna atmaz (hata → false). İstek içinde yalnız true önbelleklenir.
 */
function mail_v2_hazir(?PDO $pdo = null): bool
{
    static $hazir = [];
    try {
        $pdo = $pdo ?? db();
        $k = spl_object_id($pdo);
        if (isset($hazir[$k])) return true;
        if (!mail_sema_hazir($pdo)) return false;
        foreach (array_keys(mail_v2_tablolar()) as $ad) {
            if (!mail_tablo_var($pdo, $ad)) return false;
        }
        foreach (mail_v2_kolonlar() as $tablo => $kolonlar) {
            foreach (array_keys($kolonlar) as $kolon) {
                if (!mail_v2_kolon_var($pdo, $tablo, $kolon)) return false;
            }
        }
        return $hazir[$k] = true;
    } catch (Throwable $e) {
        return false;
    }
}

/** DDL'i çalıştır (test kancası varsa onunla). */
function mail_v2_ddl(PDO $pdo, string $ad, string $ddl): void
{
    $kanca = $GLOBALS['_mail_v2_ddl_calistir'] ?? null;
    if (is_callable($kanca)) $kanca($pdo, $ad, $ddl); else $pdo->exec($ddl);
}

/** Sahipsiz (owner_user_id NULL) hesap sayısı; kolon/tablo yoksa null. */
function mail_v2_sahipsiz_sayi(PDO $pdo): ?int
{
    if (!mail_v2_kolon_var($pdo, 'mail_accounts', 'owner_user_id')) return null;
    try {
        return (int)$pdo->query('SELECT COUNT(*) FROM `mail_accounts` WHERE `owner_user_id` IS NULL')->fetchColumn();
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Sahipsiz hesap için yedek sahip: en küçük id'li AKTİF yönetici (user_roles ⨝ roles.slug='admin',
 * is_admin() ile aynı kaynak); yoksa en küçük id'li kullanıcı.
 * @return array{0:?int,1:string} [user_id, kaynak: 'yonetici'|'ilk_kullanici'|'yok']
 */
function mail_v2_yedek_sahip(PDO $pdo): array
{
    try {
        $id = $pdo->query("SELECT MIN(ur.user_id) FROM user_roles ur
                           JOIN roles r ON r.id = ur.role_id
                           JOIN users u ON u.id = ur.user_id
                           WHERE r.slug = 'admin' AND u.is_active = 1")->fetchColumn();
        if ($id !== false && $id !== null) return [(int)$id, 'yonetici'];
    } catch (Throwable $e) { /* rol tabloları yoksa sonraki yedeğe düş */ }
    try {
        $id = $pdo->query('SELECT MIN(id) FROM users')->fetchColumn();
        if ($id !== false && $id !== null) return [(int)$id, 'ilk_kullanici'];
    } catch (Throwable $e) { /* users yoksa sahip atanamaz */ }
    return [null, 'yok'];
}

/**
 * İDEMPOTENT. YALNIZ migrate.php (admin, CSRF, audit) çağırır.
 * Sıra: önkoşul (temel mail tabloları) → yeni tablolar → yeni kolonlar → indeksler → sahip veri adımı.
 * @return list<array{tablo:string,durum:string,mesaj:string}> durum: var | olusturuldu | guncellendi | hata
 */
function mail_v2_migrate(PDO $pdo): array
{
    if (!mail_sema_hazir($pdo)) {
        return [['tablo' => 'mail', 'durum' => 'hata',
                 'mesaj' => 'Önce "Mail Merkezi — Tablolar" kartını çalıştırın (temel mail tabloları eksik).']];
    }
    $rapor = [];
    $hataKaydi = static function (string $ad, Throwable $e): void {
        error_log('[mail_v2_migrate] ' . $ad . ': ' . mail_redact($e->getMessage()));
    };

    foreach (mail_v2_tablolar() as $ad => $ddl) {
        if (mail_tablo_var($pdo, $ad)) {
            $rapor[] = ['tablo' => $ad, 'durum' => 'var', 'mesaj' => 'Tablo zaten mevcut.'];
            continue;
        }
        try {
            mail_v2_ddl($pdo, $ad, $ddl);
            $rapor[] = mail_tablo_var($pdo, $ad)
                ? ['tablo' => $ad, 'durum' => 'olusturuldu', 'mesaj' => 'Tablo oluşturuldu.']
                : ['tablo' => $ad, 'durum' => 'hata', 'mesaj' => 'CREATE çalıştı ama tablo görünmüyor.'];
        } catch (Throwable $e) {
            $hataKaydi($ad, $e);
            $rapor[] = ['tablo' => $ad, 'durum' => 'hata', 'mesaj' => 'Tablo oluşturulamadı (ayrıntı sunucu günlüğünde).'];
        }
    }

    foreach (mail_v2_kolonlar() as $tablo => $kolonlar) {
        foreach ($kolonlar as $kolon => $tanim) {
            $ad = $tablo . '.' . $kolon;
            if (mail_v2_kolon_var($pdo, $tablo, $kolon)) {
                $rapor[] = ['tablo' => $ad, 'durum' => 'var', 'mesaj' => 'Kolon zaten mevcut.'];
                continue;
            }
            try {
                mail_v2_ddl($pdo, $ad, 'ALTER TABLE `' . $tablo . '` ADD COLUMN `' . $kolon . '` ' . $tanim);
                $rapor[] = mail_v2_kolon_var($pdo, $tablo, $kolon)
                    ? ['tablo' => $ad, 'durum' => 'olusturuldu', 'mesaj' => 'Kolon eklendi.']
                    : ['tablo' => $ad, 'durum' => 'hata', 'mesaj' => 'ALTER çalıştı ama kolon görünmüyor.'];
            } catch (Throwable $e) {
                $hataKaydi($ad, $e);
                $rapor[] = ['tablo' => $ad, 'durum' => 'hata', 'mesaj' => 'Kolon eklenemedi (ayrıntı sunucu günlüğünde).'];
            }
        }
    }

    foreach (mail_v2_indeksler() as $indeks => [$tablo, $kolonlar]) {
        $ad = $tablo . '#' . $indeks;
        if (mail_v2_indeks_var($pdo, $tablo, $indeks)) {
            $rapor[] = ['tablo' => $ad, 'durum' => 'var', 'mesaj' => 'İndeks zaten mevcut.'];
            continue;
        }
        $eksik = array_filter($kolonlar, static fn(string $k): bool => !mail_v2_kolon_var($pdo, $tablo, $k));
        if ($eksik) {
            $rapor[] = ['tablo' => $ad, 'durum' => 'hata', 'mesaj' => 'İndeks kolonu eksik: ' . implode(', ', $eksik) . '.'];
            continue;
        }
        try {
            mail_v2_ddl($pdo, $ad, 'CREATE INDEX `' . $indeks . '` ON `' . $tablo . '` (`' . implode('`, `', $kolonlar) . '`)');
            $rapor[] = mail_v2_indeks_var($pdo, $tablo, $indeks)
                ? ['tablo' => $ad, 'durum' => 'olusturuldu', 'mesaj' => 'İndeks eklendi.']
                : ['tablo' => $ad, 'durum' => 'hata', 'mesaj' => 'CREATE INDEX çalıştı ama indeks görünmüyor.'];
        } catch (Throwable $e) {
            $hataKaydi($ad, $e);
            $rapor[] = ['tablo' => $ad, 'durum' => 'hata', 'mesaj' => 'İndeks eklenemedi (ayrıntı sunucu günlüğünde).'];
        }
    }

    // Veri adımı (sahip kararı): mevcut hesap = EKLEYENİN (created_by). Ekleyen yoksa en küçük id'li
    // aktif yönetici (yoksa ilk kullanıcı). Yalnız owner_user_id NULL satırlar; iki kez çalışması zararsız.
    $ad = 'mail_accounts.owner_user_id (sahip)';
    if (mail_v2_kolon_var($pdo, 'mail_accounts', 'owner_user_id')) {
        try {
            $ekleyen = $pdo->exec('UPDATE `mail_accounts` SET `owner_user_id` = `created_by`
                                   WHERE `owner_user_id` IS NULL AND `created_by` IS NOT NULL');
            $ekleyen = (int)$ekleyen;
            $yedekSayi = 0; $yedekNot = '';
            if ((int)mail_v2_sahipsiz_sayi($pdo) > 0) {
                [$uid, $kaynak] = mail_v2_yedek_sahip($pdo);
                if ($uid !== null) {
                    $st = $pdo->prepare('UPDATE `mail_accounts` SET `owner_user_id` = ? WHERE `owner_user_id` IS NULL');
                    $st->execute([$uid]);
                    $yedekSayi = $st->rowCount();
                    $yedekNot = $kaynak === 'yonetici'
                        ? " {$yedekSayi} hesap (ekleyeni yok) yöneticiye (#{$uid}) atandı."
                        : " {$yedekSayi} hesap (ekleyeni yok, yönetici bulunamadı) ilk kullanıcıya (#{$uid}) atandı.";
                }
            }
            $kalan = (int)mail_v2_sahipsiz_sayi($pdo);
            if ($ekleyen === 0 && $yedekSayi === 0) {
                $rapor[] = $kalan === 0
                    ? ['tablo' => $ad, 'durum' => 'var', 'mesaj' => 'Sahipsiz hesap yok.']
                    : ['tablo' => $ad, 'durum' => 'hata', 'mesaj' => "{$kalan} hesaba sahip atanamadı (kullanıcı bulunamadı)."];
            } else {
                $rapor[] = ['tablo' => $ad, 'durum' => $kalan === 0 ? 'guncellendi' : 'hata',
                            'mesaj' => ($ekleyen > 0 ? "{$ekleyen} hesap ekleyenine atandı." : '') . $yedekNot
                                     . ($kalan > 0 ? " {$kalan} hesap hâlâ sahipsiz." : '')];
            }
        } catch (Throwable $e) {
            $hataKaydi($ad, $e);
            $rapor[] = ['tablo' => $ad, 'durum' => 'hata', 'mesaj' => 'Sahip ataması yapılamadı (ayrıntı sunucu günlüğünde).'];
        }
    } else {
        $rapor[] = ['tablo' => $ad, 'durum' => 'hata', 'mesaj' => 'owner_user_id kolonu yok; sahip ataması atlandı.'];
    }
    return $rapor;
}

/**
 * migrate.php kartı için durum satırları (salt okunur).
 * @return list<array{ad:string,tur:string,ok:bool}> tur: tablo | kolon | indeks | veri
 */
function mail_v2_durum(PDO $pdo): array
{
    $s = [];
    foreach (array_keys(mail_v2_tablolar()) as $ad) {
        $s[] = ['ad' => $ad, 'tur' => 'tablo', 'ok' => mail_tablo_var($pdo, $ad)];
    }
    foreach (mail_v2_kolonlar() as $tablo => $kolonlar) {
        foreach (array_keys($kolonlar) as $kolon) {
            $s[] = ['ad' => $tablo . '.' . $kolon, 'tur' => 'kolon', 'ok' => mail_v2_kolon_var($pdo, $tablo, $kolon)];
        }
    }
    foreach (mail_v2_indeksler() as $indeks => [$tablo]) {
        $s[] = ['ad' => $tablo . ' › ' . $indeks, 'tur' => 'indeks', 'ok' => mail_v2_indeks_var($pdo, $tablo, $indeks)];
    }
    $sahipsiz = mail_v2_sahipsiz_sayi($pdo);
    $s[] = ['ad' => 'Sahipsiz hesap' . ($sahipsiz ? " ({$sahipsiz})" : ''), 'tur' => 'veri', 'ok' => $sahipsiz === 0];
    return $s;
}

/** phpMyAdmin için elle çalıştırılabilir SQL listesi (kart "SQL'leri göster"). @return list<string> */
function mail_v2_sql_listesi(): array
{
    $l = array_values(mail_v2_tablolar());
    foreach (mail_v2_kolonlar() as $tablo => $kolonlar) {
        foreach ($kolonlar as $kolon => $tanim) $l[] = 'ALTER TABLE `' . $tablo . '` ADD COLUMN `' . $kolon . '` ' . $tanim;
    }
    foreach (mail_v2_indeksler() as $indeks => [$tablo, $kolonlar]) {
        $l[] = 'CREATE INDEX `' . $indeks . '` ON `' . $tablo . '` (`' . implode('`, `', $kolonlar) . '`)';
    }
    $l[] = 'UPDATE `mail_accounts` SET `owner_user_id` = `created_by` WHERE `owner_user_id` IS NULL AND `created_by` IS NOT NULL';
    return $l;
}
