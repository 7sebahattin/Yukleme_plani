<?php
// =========================================================
// config/wa_dinleyici_core.php — WhatsApp Otomatik Dinleyici, Faz 1 çekirdeği (include-only; yalnız fonksiyon bildirir)
//
// Şirket sunucusundaki dinleyici (tools/wa_dinleyici, Node + whatsapp-web.js) yalnız DIŞARIYA, api_whatsapp_dinleyici.php
// ucuna bağlanır; siteden dinleyiciye bağlantı yoktur. Kimlik: paylaşılan anahtarla HMAC imza + zaman penceresi +
// kesin artan sayaç (SEBO köprüsüyle aynı desen, ayrı anahtar ve ayrı imza ön eki "wa-dinleyici-v1").
//
// FAZ 1 = YALNIZ KAYIT: seçili gruplardaki beyan adayı mesajlar mevcut beyan ayrıştırma hattından
// (config/chrome_whatsapp_bridge.php › cw_bridge_process_message) geçer ve cw_bridge_messages'a "inceleme bekliyor"
// olarak düşer. Beyan TASLAĞI AÇILMAZ (cw_bridge_create_beyan_draft ÇAĞRILMAZ), HKS'ye hiçbir şey gitmez.
// İnsan isterse WhatsApp Beyan › Mesajlar › İncele ekranından onaylar.
//
// Kişisel veri: aday OLMAYAN mesajın METNİ saklanmaz (yalnız kimlik/grup/zaman/durum; 30 gün sonra silinir).
// Grup adı ve gönderen adı WhatsApp'tan geldiği gibi saklanır (dış veri; mükerrer anahtarı cw_bridge_find_duplicate ile aynı).
// Şema YALNIZ migrate.php › "WhatsApp Dinleyici" kartından kurulur (wa_dinleyici_migrate); sayfa/uç ALTER atmaz.
// Yazan fonksiyonlar yetki KONTROL ETMEZ (sayfanın işi: whatsapp_beyan_aktar.php); panel yazmaları audit_log_event yazar.
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

require_once __DIR__ . '/chrome_whatsapp_bridge.php';
require_once __DIR__ . '/buyuk_harf.php';
require_once __DIR__ . '/role_permission_matrix.php';   // wa_dinleyici_can / wa_dinleyici_yonet_can

const WA_DINLEYICI_GOVDE_AZAMI   = 262_144;  // 256 KB (tek mesaj ≤ 10.000 karakter; grup listesi ≤ 1000)
const WA_DINLEYICI_ZAMAN_PENCERE = 300;      // sn; dinleyici saati bu kadar kayabilir
const WA_DINLEYICI_NABIZ_SN      = 60;       // dinleyicinin nabız aralığı
const WA_DINLEYICI_KOPUK_SN      = 600;      // bu kadar nabız gelmezse panel "bağlantı yok" der
const WA_DINLEYICI_QR_TTL_SN     = 180;      // QR bu süreden eskiyse gösterilmez
const WA_DINLEYICI_SAKLA_GUN     = 30;       // aday olmayan mesaj kaydının (metinsiz) saklanma süresi
const WA_DINLEYICI_TELAFI_SAAT   = 24;       // yeniden açılışta geriye dönük taranacak süre
const WA_DINLEYICI_METIN_AZAMI   = 10_000;   // cw_bridge_process_message ile aynı sınır
const WA_DINLEYICI_DENEME_AZAMI  = 3;        // AI hatasında aynı mesaj en çok kaç kez denenir
const WA_DINLEYICI_RESIM_GOVDE_AZAMI = 4_500_000;  // v686: yalnız 'resim' isteği (≤3 MB resim base64 ile ~4 MB)
const WA_DINLEYICI_RESIM_BAYT        = 3_000_000;  // resmin kendisi en çok
const WA_DINLEYICI_RESIM_GUNLUK      = 200;        // günde en çok okunacak resim (maliyet koruması)
const WA_DINLEYICI_RESIM_ESLE_SAAT   = 12;         // resim, aynı gruptaki bu kadar saat içindeki beyan mesajına iliştirilir
const WA_DINLEYICI_RESIM_SAKLA_GUN   = 7;          // sahip kararı: beyan mesajı gelmeyen resim okuması (şoför adı/telefon) bu kadar gün sonra silinir
const WA_DINLEYICI_ISLENIYOR_SN = 300;     // 'isleniyor'da bu kadar kalan kayıt takılı sayılır (istek ayrıştırma ortasında öldü) → yeniden işlenir

/** Mesaj şimdilik işlenemez, dinleyici kuyrukta tutup sonra göndersin (uç 503 döner; ör. kullanıcı seçilmemiş). */
final class WaDinleyiciBekle extends RuntimeException {}
const WA_DINLEYICI_GRUP_AZAMI    = 1000;

/** Dinleyicinin bildirebileceği istemci durumları (panelde Türkçe etiketle). */
function wa_dinleyici_istemci_durumlari(): array
{
    return [
        'BASLIYOR'    => 'Başlıyor',
        'QR_BEKLIYOR' => 'QR okutulmayı bekliyor',
        'DOGRULANDI'  => 'Doğrulandı, yükleniyor',
        'HAZIR'       => 'Bağlı ve dinliyor',
        'KOPUK'       => 'WhatsApp bağlantısı koptu',
        'HATA'        => 'Hata',
    ];
}

/** Mesaj kaydı durumları → [etiket, rozet sınıfı]. */
function wa_dinleyici_mesaj_durumlari(): array
{
    return [
        'isleniyor'   => ['İşleniyor', 'badge-warning'],
        'aday_degil'  => ['Beyan adayı değil', 'badge-muted'],
        'ayristirildi'=> ['İnceleme bekliyor', 'badge-info'],
        'beyan_degil' => ['AI: beyan değil', 'badge-muted'],
        'mukerrer'    => ['Mükerrer', 'badge-muted'],
        'hata'        => ['Hata', 'badge-danger'],
        'resim_okundu'=> ['Resim okundu', 'badge-info'],          // v686
        'resim_yok'   => ['Resimde araç bilgisi yok', 'badge-muted'],
    ];
}

// Kapılar: wa_dinleyici_can() / wa_dinleyici_yonet_can() config/role_permission_matrix.php'de (menü her sayfada çağırır).

// ---------------------------------------------------------------------------
// Şema (YALNIZ migrate.php kartı)
// ---------------------------------------------------------------------------

/** @return array<string,string> tablo adı → CREATE TABLE (sürücüye göre) */
function wa_dinleyici_tablolar(PDO $pdo): array
{
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        return [
            'wa_dinleyici_ayar' => 'CREATE TABLE wa_dinleyici_ayar (
                id INTEGER PRIMARY KEY, anahtar_tuz TEXT NULL, anahtar_tarih TEXT NULL, son_sayac INTEGER NOT NULL DEFAULT 0,
                kullanici_id INTEGER NULL, durum_istek TEXT NOT NULL DEFAULT \'dur\', son_nabiz TEXT NULL, son_ip TEXT NULL,
                istemci_durum TEXT NULL, wa_numara TEXT NULL, istemci_surum TEXT NULL, kutuphane_surum TEXT NULL, waweb_surum TEXT NULL,
                qr_metin TEXT NULL, qr_zamani TEXT NULL, son_mesaj TEXT NULL, son_hata TEXT NULL, son_hata_zamani TEXT NULL,
                updated_at TEXT NULL, updated_by INTEGER NULL, resim_okuma INTEGER NOT NULL DEFAULT 0)',
            'wa_dinleyici_gruplar' => 'CREATE TABLE wa_dinleyici_gruplar (
                id INTEGER PRIMARY KEY AUTOINCREMENT, grup_jid TEXT NOT NULL UNIQUE, grup_adi TEXT NOT NULL DEFAULT \'\',
                aktif INTEGER NOT NULL DEFAULT 0, tetik TEXT NOT NULL DEFAULT \'\', uye_sayisi INTEGER NULL, son_gorulme TEXT NULL,
                created_at TEXT NOT NULL, updated_at TEXT NOT NULL, updated_by INTEGER NULL)',
            'wa_dinleyici_mesajlar' => 'CREATE TABLE wa_dinleyici_mesajlar (
                id INTEGER PRIMARY KEY AUTOINCREMENT, wa_mesaj_id TEXT NOT NULL UNIQUE, grup_jid TEXT NOT NULL, mesaj_zamani TEXT NULL,
                durum TEXT NOT NULL, aday_puan INTEGER NOT NULL DEFAULT 0, bridge_message_id INTEGER NULL, deneme INTEGER NOT NULL DEFAULT 0,
                duzenlendi INTEGER NOT NULL DEFAULT 0, silindi INTEGER NOT NULL DEFAULT 0, hata TEXT NULL,
                created_at TEXT NOT NULL, updated_at TEXT NOT NULL)',
        ];
    }
    $son = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    return [
        'wa_dinleyici_ayar' => 'CREATE TABLE IF NOT EXISTS `wa_dinleyici_ayar` (
            `id` TINYINT UNSIGNED NOT NULL PRIMARY KEY,
            `anahtar_tuz` VARCHAR(64) NULL, `anahtar_tarih` DATETIME NULL, `son_sayac` BIGINT UNSIGNED NOT NULL DEFAULT 0,
            `kullanici_id` INT NULL, `durum_istek` VARCHAR(10) NOT NULL DEFAULT \'dur\',
            `son_nabiz` DATETIME NULL, `son_ip` VARCHAR(45) NULL, `istemci_durum` VARCHAR(20) NULL, `wa_numara` VARCHAR(20) NULL,
            `istemci_surum` VARCHAR(20) NULL, `kutuphane_surum` VARCHAR(20) NULL, `waweb_surum` VARCHAR(40) NULL,
            `qr_metin` TEXT NULL, `qr_zamani` DATETIME NULL, `son_mesaj` DATETIME NULL,
            `son_hata` VARCHAR(500) NULL, `son_hata_zamani` DATETIME NULL,
            `updated_at` DATETIME NULL, `updated_by` INT NULL,
            `resim_okuma` TINYINT(1) NOT NULL DEFAULT 0
        )' . $son,
        'wa_dinleyici_gruplar' => 'CREATE TABLE IF NOT EXISTS `wa_dinleyici_gruplar` (
            `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            `grup_jid` VARCHAR(100) NOT NULL, `grup_adi` VARCHAR(180) NOT NULL DEFAULT \'\',
            `aktif` TINYINT(1) NOT NULL DEFAULT 0, `tetik` VARCHAR(100) NOT NULL DEFAULT \'\',
            `uye_sayisi` INT NULL, `son_gorulme` DATETIME NULL,
            `created_at` DATETIME NOT NULL, `updated_at` DATETIME NOT NULL, `updated_by` INT NULL,
            UNIQUE KEY `uk_wad_grup_jid` (`grup_jid`), KEY `idx_wad_grup_aktif` (`aktif`)
        )' . $son,
        'wa_dinleyici_mesajlar' => 'CREATE TABLE IF NOT EXISTS `wa_dinleyici_mesajlar` (
            `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            `wa_mesaj_id` VARCHAR(190) NOT NULL, `grup_jid` VARCHAR(100) NOT NULL, `mesaj_zamani` DATETIME NULL,
            `durum` VARCHAR(20) NOT NULL, `aday_puan` SMALLINT NOT NULL DEFAULT 0, `bridge_message_id` INT NULL,
            `deneme` TINYINT UNSIGNED NOT NULL DEFAULT 0, `duzenlendi` TINYINT(1) NOT NULL DEFAULT 0, `silindi` TINYINT(1) NOT NULL DEFAULT 0,
            `hata` VARCHAR(500) NULL, `created_at` DATETIME NOT NULL, `updated_at` DATETIME NOT NULL,
            UNIQUE KEY `uk_wad_mesaj_id` (`wa_mesaj_id`), KEY `idx_wad_mesaj_durum` (`durum`, `created_at`), KEY `idx_wad_mesaj_grup` (`grup_jid`, `created_at`)
        )' . $son,
    ];
}

function wa_dinleyici_hazir(PDO $pdo): bool
{
    try {
        foreach (array_keys(wa_dinleyici_tablolar($pdo)) as $t) $pdo->query("SELECT 1 FROM $t LIMIT 0");
        return (bool)$pdo->query('SELECT COUNT(*) FROM wa_dinleyici_ayar WHERE id = 1')->fetchColumn();
    } catch (PDOException $e) {
        return false;
    }
}

/** v686: resim okuma anahtarı kolonu (wa_dinleyici_ayar.resim_okuma) var mı? Yoksa özellik gizlidir. */
function wa_dinleyici_resim_kolon_var(PDO $pdo): bool
{
    try {
        $pdo->query('SELECT resim_okuma FROM wa_dinleyici_ayar LIMIT 0');
        return true;
    } catch (PDOException $e) {
        return false;
    }
}

/**
 * CREATE TABLE + durum satırı (id=1, durum_istek='dur') + v686'te tek ALTER (resim_okuma, VARSAYILAN KAPALI);
 * veri dönüşümü yok. Yalnız migrate.php kartından.
 * @return list<array{tablo:string,durum:string,mesaj:string}>
 */
function wa_dinleyici_migrate(PDO $pdo): array
{
    $rapor = [];
    foreach (wa_dinleyici_tablolar($pdo) as $ad => $ddl) {
        try { $pdo->query("SELECT 1 FROM $ad LIMIT 0"); $rapor[] = ['tablo' => $ad, 'durum' => 'var', 'mesaj' => 'Tablo zaten mevcut.']; continue; } catch (PDOException $e) { /* yok: oluştur */ }
        try {
            $pdo->exec($ddl);
            $rapor[] = ['tablo' => $ad, 'durum' => 'olusturuldu', 'mesaj' => 'Tablo oluşturuldu.'];
        } catch (PDOException $e) {
            error_log('[wa_dinleyici_migrate] ' . $ad . ': ' . $e->getMessage());
            $rapor[] = ['tablo' => $ad, 'durum' => 'hata', 'mesaj' => 'Tablo oluşturulamadı (ayrıntı sunucu günlüğünde).'];
        }
    }
    if (!wa_dinleyici_resim_kolon_var($pdo)) {
        try {
            $tip = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? 'INTEGER NOT NULL DEFAULT 0' : 'TINYINT(1) NOT NULL DEFAULT 0';
            $pdo->exec('ALTER TABLE wa_dinleyici_ayar ADD COLUMN resim_okuma ' . $tip);
            $rapor[] = ['tablo' => 'wa_dinleyici_ayar.resim_okuma', 'durum' => 'olusturuldu', 'mesaj' => 'Resim okuma kolonu eklendi (kapalı başlar).'];
        } catch (PDOException $e) {
            error_log('[wa_dinleyici_migrate] resim_okuma: ' . $e->getMessage());
            $rapor[] = ['tablo' => 'wa_dinleyici_ayar.resim_okuma', 'durum' => 'hata', 'mesaj' => 'Kolon eklenemedi (ayrıntı sunucu günlüğünde).'];
        }
    }
    try {
        $var = (int)$pdo->query('SELECT COUNT(*) FROM wa_dinleyici_ayar WHERE id = 1')->fetchColumn();
        if ($var === 0) {
            $pdo->prepare("INSERT INTO wa_dinleyici_ayar (id, son_sayac, durum_istek, updated_at) VALUES (1, 0, 'dur', ?)")->execute([date('Y-m-d H:i:s')]);
            $rapor[] = ['tablo' => 'wa_dinleyici_ayar', 'durum' => 'olusturuldu', 'mesaj' => 'Durum satırı eklendi (dinleyici DURDURULMUŞ başlar).'];
        }
    } catch (PDOException $e) {
        error_log('[wa_dinleyici_migrate] ayar satiri: ' . $e->getMessage());
        $rapor[] = ['tablo' => 'wa_dinleyici_ayar', 'durum' => 'hata', 'mesaj' => 'Durum satırı eklenemedi (ayrıntı sunucu günlüğünde).'];
    }
    return $rapor;
}

/** @return array<string,mixed>|null */
function wa_dinleyici_ayar(PDO $pdo): ?array
{
    try {
        $r = $pdo->query('SELECT * FROM wa_dinleyici_ayar WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    } catch (PDOException $e) {
        return null;
    }
}

// ---------------------------------------------------------------------------
// Anahtar ve imza
// ---------------------------------------------------------------------------

function wa_dinleyici_local_yukle(): void
{
    if ((!defined('WA_DINLEYICI_ANAHTAR') || !defined('HKS_CRED_KEY')) && is_file(__DIR__ . '/local.php')) {
        require_once __DIR__ . '/local.php';
    }
}

/** Sunucu yapılandırmasındaki sabit anahtar (config/local.php ya da ortam; ≥ 32 karakter) ya da ''. */
function wa_dinleyici_sabit_anahtar(): string
{
    wa_dinleyici_local_yukle();
    $v = defined('WA_DINLEYICI_ANAHTAR') ? (string)constant('WA_DINLEYICI_ANAHTAR') : (string)(getenv('WA_DINLEYICI_ANAHTAR') ?: '');
    return strlen($v) >= 32 ? $v : '';
}

/** Türetme için sunucu ana anahtarı (HKS_CRED_KEY, ≥ 16 karakter) ya da ''. */
function wa_dinleyici_usta(): string
{
    wa_dinleyici_local_yukle();
    if (defined('HKS_CRED_KEY') && is_string(HKS_CRED_KEY) && strlen(HKS_CRED_KEY) >= 16) return HKS_CRED_KEY;
    $v = (string)(getenv('HKS_CRED_KEY') ?: '');
    return strlen($v) >= 16 ? $v : '';
}

/** 'sabit' | 'turetilmis' | 'uretilmedi' | 'ana_anahtar_yok' */
function wa_dinleyici_anahtar_kaynak(PDO $pdo): string
{
    if (wa_dinleyici_sabit_anahtar() !== '') return 'sabit';
    if (wa_dinleyici_usta() === '') return 'ana_anahtar_yok';
    return (string)(wa_dinleyici_ayar($pdo)['anahtar_tuz'] ?? '') === '' ? 'uretilmedi' : 'turetilmis';
}

/** İmza doğrulamada kullanılan anahtar ya da null. DB'de anahtar TUTULMAZ, yalnız tuz. */
function wa_dinleyici_anahtar(PDO $pdo): ?string
{
    $sabit = wa_dinleyici_sabit_anahtar();
    if ($sabit !== '') return $sabit;
    $usta = wa_dinleyici_usta();
    $tuz = (string)(wa_dinleyici_ayar($pdo)['anahtar_tuz'] ?? '');
    if ($usta === '' || $tuz === '') return null;
    return hash_hmac('sha256', 'wa_dinleyici_anahtar_v1|' . $tuz, $usta);
}

function wa_dinleyici_imza(#[\SensitiveParameter] string $anahtar, int $zaman, int $sayac, string $govde): string
{
    return hash_hmac('sha256', "wa-dinleyici-v1\n" . $zaman . "\n" . $sayac . "\n" . hash('sha256', $govde), $anahtar);
}

/**
 * Yeni tuz → yeni anahtar (eskisi hemen geçersiz; sayaç sıfırlanır). Anahtarı DÖNDÜRÜR (ekranda bir kez gösterilir).
 * Mesajların düşeceği kullanıcı henüz seçilmemişse anahtarı üreten yönetici olur.
 */
function wa_dinleyici_anahtar_uret(PDO $pdo, int $uid): string
{
    if (wa_dinleyici_sabit_anahtar() !== '') throw new RuntimeException('Anahtar sunucu yapılandırmasında sabit (WA_DINLEYICI_ANAHTAR); buradan değiştirilemez.');
    if (wa_dinleyici_usta() === '') throw new RuntimeException('Sunucu ana anahtarı (HKS_CRED_KEY) tanımlı değil; anahtar üretilemez.');
    $simdi = date('Y-m-d H:i:s');
    $st = $pdo->prepare('UPDATE wa_dinleyici_ayar SET anahtar_tuz = ?, anahtar_tarih = ?, son_sayac = 0,
        kullanici_id = COALESCE(kullanici_id, ?), updated_at = ?, updated_by = ? WHERE id = 1');
    $st->execute([bin2hex(random_bytes(16)), $simdi, $uid ?: null, $simdi, $uid ?: null]);
    if ($st->rowCount() !== 1) throw new RuntimeException('Dinleyici durum satırı yok (migrate.php › WhatsApp Dinleyici kartını çalıştırın).');
    if (function_exists('audit_log_event')) audit_log_event('anahtar_uret', 'wa_dinleyici', 1, null, ['anahtar_tarih' => $simdi]);
    return (string)wa_dinleyici_anahtar($pdo);
}

// ---------------------------------------------------------------------------
// Panel yazmaları (yetki sayfada kontrol edilir)
// ---------------------------------------------------------------------------

function wa_dinleyici_durum_ayarla(PDO $pdo, string $durum, int $uid): void
{
    if (!in_array($durum, ['calis', 'dur'], true)) throw new InvalidArgumentException('Geçersiz durum.');
    $eski = wa_dinleyici_ayar($pdo);
    if ($eski === null) throw new RuntimeException('Dinleyici durum satırı yok (migrate.php › WhatsApp Dinleyici kartını çalıştırın).');
    $pdo->prepare('UPDATE wa_dinleyici_ayar SET durum_istek = ?, updated_at = ?, updated_by = ? WHERE id = 1')
        ->execute([$durum, date('Y-m-d H:i:s'), $uid ?: null]);
    if (function_exists('audit_log_event')) {
        audit_log_event('durum', 'wa_dinleyici', 1, ['durum_istek' => (string)$eski['durum_istek']], ['durum_istek' => $durum]);
    }
}

/** Mesajların düştüğü (cw_bridge_messages.user_id) aktif kullanıcıyı seçer. */
function wa_dinleyici_kullanici_ayarla(PDO $pdo, int $kullaniciId, int $uid): void
{
    $st = $pdo->prepare('SELECT id FROM users WHERE id = ? AND is_active = 1');
    $st->execute([$kullaniciId]);
    if (!$st->fetchColumn()) throw new InvalidArgumentException('Kullanıcı bulunamadı ya da pasif.');
    $eski = wa_dinleyici_ayar($pdo);
    if ($eski === null) throw new RuntimeException('Dinleyici durum satırı yok.');
    $pdo->prepare('UPDATE wa_dinleyici_ayar SET kullanici_id = ?, updated_at = ?, updated_by = ? WHERE id = 1')
        ->execute([$kullaniciId, date('Y-m-d H:i:s'), $uid ?: null]);
    if (function_exists('audit_log_event')) {
        audit_log_event('kullanici', 'wa_dinleyici', 1, ['kullanici_id' => $eski['kullanici_id']], ['kullanici_id' => $kullaniciId]);
    }
}

/** Grubu dinlemeye aç/kapat ve tetik sözcüğünü yaz (tetik Türkçe BÜYÜK HARF; boş = otomatik aday tespiti). */
function wa_dinleyici_grup_ayarla(PDO $pdo, int $grupId, bool $aktif, string $tetik, int $uid): void
{
    $st = $pdo->prepare('SELECT * FROM wa_dinleyici_gruplar WHERE id = ?');
    $st->execute([$grupId]);
    $eski = $st->fetch(PDO::FETCH_ASSOC);
    if (!$eski) throw new InvalidArgumentException('Grup bulunamadı.');
    $tetik = mb_substr(trim((string)preg_replace('/\s+/u', ' ', tr_buyuk($tetik))), 0, 100, 'UTF-8');
    $pdo->prepare('UPDATE wa_dinleyici_gruplar SET aktif = ?, tetik = ?, updated_at = ?, updated_by = ? WHERE id = ?')
        ->execute([$aktif ? 1 : 0, $tetik, date('Y-m-d H:i:s'), $uid ?: null, $grupId]);
    if (function_exists('audit_log_event')) {
        audit_log_event('grup', 'wa_dinleyici', $grupId,
            ['aktif' => (int)$eski['aktif'], 'tetik' => (string)$eski['tetik']],
            ['aktif' => $aktif ? 1 : 0, 'tetik' => $tetik]);
    }
}

// ---------------------------------------------------------------------------
// Beyan adayı tespiti (eski Chrome eklentisindeki scoreBeyanCandidate'in PHP karşılığı; karar SUNUCUDA)
// ---------------------------------------------------------------------------

function wa_dinleyici_kucuk(string $s): string
{
    $s = str_replace(["\u{00A0}", "\u{200B}", "\u{FEFF}"], ' ', $s);
    // Noktalı/noktasız i ayrımı KALDIRILIR (İ/I/ı → i): Türkçe klavyesiz yazılan "YENI BEYAN", "PARTI" da tanınsın,
    // tetik "ACİL BEYAN" ile mesajdaki "ACIL BEYAN" eşleşsin.
    $s = str_replace(['İ', 'I', 'ı'], 'i', $s);
    return trim((string)preg_replace('/\s+/u', ' ', mb_strtolower($s, 'UTF-8')));
}

/** Sözcük sınırlı arama (PCRE \b Türkçe harfi tanımaz → harf/rakam bakışlarıyla). */
function wa_dinleyici_sozcuk(string $desen, string $metin): bool
{
    return (bool)preg_match('/(?<![\p{L}\p{N}])(?:' . $desen . ')(?![\p{L}\p{N}])/u', $metin);
}

/** @return array{aday:bool,puan:int} */
function wa_dinleyici_aday_puan(string $metin): array
{
    $metin = trim($metin);
    if ($metin === '') return ['aday' => false, 'puan' => 0];
    $norm = wa_dinleyici_kucuk($metin);
    $satir = count(array_filter(array_map('trim', preg_split('/\R/u', $metin) ?: []), 'strlen'));
    $yeni = wa_dinleyici_sozcuk('yeni\s+beyan', $norm);
    $puan = 0;
    if ($yeni) $puan += 60;
    elseif (wa_dinleyici_sozcuk('beyan(?:name)?', $norm) && $satir >= 2) $puan += 35;

    $sinyaller = [
        ['parti(?:\s*no)?', 18], ['(?:br[uü]t|b[uü]r[uü]t|gross)', 18], ['net(?:\s*kg)?', 16], ['palet', 15],
        ['(?:kasa|sand[ıi]k|plastik|karton)', 14], ['(?:al[ıi]c[ıi]|buyer)', 14], ['(?:[çc][ıi]k[ıi][şs]|depo)', 12],
        ['(?:g[öo]nderici|ihracat[çc][ıi])', 14], ['(?:denizyolu|karayolu|havayolu|ro-ro|konteyner|dap|cif|fob)', 12],
        ['(?:g[üu]mr[üu]k|m[üu][şs]avir|ilgili)', 10], ['(?:[üu]r[üu]n|mahsul|marka|ambalaj|[çc]e[şs]it)', 10],
        ['(?:plaka|dorse|[çc]ekici|[şs]of[öo]r)', 10], ['(?:sipari[şs]|numune)', 8],
    ];
    $eslesen = 0;
    foreach ($sinyaller as [$d, $p]) {
        if (wa_dinleyici_sozcuk($d, $norm)) { $puan += $p; $eslesen++; }
    }
    $sayi = (bool)preg_match('/\d{2,}/', $norm);
    if ($satir >= 3 && $sayi && $eslesen >= 2) $puan += 12;
    if ($satir === 1 && mb_strlen($norm, 'UTF-8') < 35 && !$yeni) return ['aday' => false, 'puan' => 0];
    $aday = ($yeni && ($eslesen >= 1 || $sayi || $satir >= 2)) || ($eslesen >= 3 && $puan >= 45);
    return ['aday' => $aday, 'puan' => min(100, $puan)];
}

/** Grup kuralına göre aday mı? Tetik doluysa mesajda geçmeli (TR harf duyarsız); boşsa otomatik tespit. */
function wa_dinleyici_aday_mi(string $metin, string $tetik): array
{
    $p = wa_dinleyici_aday_puan($metin);
    $tetik = trim($tetik);
    if ($tetik !== '') {
        $var = str_contains(wa_dinleyici_kucuk($metin), wa_dinleyici_kucuk($tetik));
        return ['aday' => $var, 'puan' => $p['puan']];
    }
    return $p;
}

// ---------------------------------------------------------------------------
// İmzalı istek işleyici (api_whatsapp_dinleyici.php)
// ---------------------------------------------------------------------------

/**
 * Tek istek. $baslik: küçük harfli başlıklar (x-wa-zaman, x-wa-sayac, x-wa-imza).
 * @return array{kod:int,yanit:array<string,mixed>}
 */
function wa_dinleyici_istek(PDO $pdo, array $baslik, string $govde, ?int $simdi = null, string $ip = '', ?AIParserService $ai = null, ?AIParserService $gorselAi = null): array
{
    $simdi ??= time();
    $hata = static fn(int $kod, string $neden, string $mesaj): array => ['kod' => $kod, 'yanit' => ['ok' => false, 'hata' => $neden, 'mesaj' => $mesaj]];
    if (!wa_dinleyici_hazir($pdo)) return $hata(503, 'kurulum', 'WhatsApp Dinleyici tabloları kurulu değil.');
    $anahtar = wa_dinleyici_anahtar($pdo);
    if ($anahtar === null) return $hata(503, 'anahtar_yok', 'Dinleyici anahtarı tanımlı değil.');
    if (strlen($govde) > WA_DINLEYICI_RESIM_GOVDE_AZAMI) return $hata(413, 'buyuk', 'İstek gövdesi çok büyük.');
    $zaman = (string)($baslik['x-wa-zaman'] ?? '');
    $sayac = (string)($baslik['x-wa-sayac'] ?? '');
    $imza  = strtolower((string)($baslik['x-wa-imza'] ?? ''));
    if (!ctype_digit($zaman) || !ctype_digit($sayac) || strlen($sayac) > 18 || !preg_match('/^[0-9a-f]{64}$/', $imza)) {
        return $hata(401, 'imza', 'İmza başlıkları eksik ya da bozuk.');
    }
    if (abs($simdi - (int)$zaman) > WA_DINLEYICI_ZAMAN_PENCERE) return $hata(401, 'zaman', 'İstek zamanı pencere dışında (saat farkı).');
    if (!hash_equals(wa_dinleyici_imza($anahtar, (int)$zaman, (int)$sayac, $govde), $imza)) return $hata(401, 'imza', 'İmza geçersiz.');
    // Yeniden oynatma: sayaç kesin ARTMALI (tek satırda atomik).
    $st = $pdo->prepare('UPDATE wa_dinleyici_ayar SET son_sayac = ? WHERE id = 1 AND son_sayac < ?');
    $st->execute([(int)$sayac, (int)$sayac]);
    if ($st->rowCount() !== 1) return $hata(409, 'tekrar', 'Sayaç eski (yeniden oynatma ya da ikinci dinleyici).');

    $veri = json_decode($govde, true);
    if (!is_array($veri)) return $hata(400, 'json', 'Gövde JSON değil.');
    // Büyük gövde yalnız resim isteğine açıktır (diğer işlemler 256 KB)
    if (strlen($govde) > WA_DINLEYICI_GOVDE_AZAMI && ($veri['islem'] ?? '') !== 'resim') return $hata(413, 'buyuk', 'İstek gövdesi çok büyük.');
    try {
        $sonuc = match ((string)($veri['islem'] ?? '')) {
            'nabiz'     => wa_dinleyici_nabiz($pdo, $veri, $ip),
            'gruplar'   => wa_dinleyici_gruplar_kaydet($pdo, $veri),
            'mesaj'     => wa_dinleyici_mesaj_isle($pdo, is_array($veri['mesaj'] ?? null) ? $veri['mesaj'] : [], $ai),
            'duzenleme' => wa_dinleyici_duzenleme($pdo, is_array($veri['mesaj'] ?? null) ? $veri['mesaj'] : [], $ai),
            'silme'     => wa_dinleyici_silme($pdo, (string)($veri['id'] ?? '')),
            'resim'     => wa_dinleyici_resim_isle($pdo, is_array($veri['mesaj'] ?? null) ? $veri['mesaj'] : [], $gorselAi),
            'hata'      => wa_dinleyici_hata_kaydet($pdo, (string)($veri['mesaj'] ?? '')),
            default     => null,
        };
    } catch (InvalidArgumentException $e) {
        return $hata(422, 'gecersiz', $e->getMessage());
    } catch (WaDinleyiciBekle $e) {
        return $hata(503, 'bekle', $e->getMessage());
    }
    if ($sonuc === null) return $hata(400, 'islem', 'Bilinmeyen işlem.');
    return ['kod' => 200, 'yanit' => ['ok' => true] + $sonuc];
}

/** Aktif (dinlenen) grup kimlikleri. */
function wa_dinleyici_aktif_gruplar(PDO $pdo): array
{
    return array_map('strval', $pdo->query('SELECT grup_jid FROM wa_dinleyici_gruplar WHERE aktif = 1 ORDER BY grup_jid')->fetchAll(PDO::FETCH_COLUMN));
}

function wa_dinleyici_kisa_metin(mixed $v, int $azami, string $desen = ''): string
{
    $s = (string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', is_scalar($v) ? (string)$v : '');
    $s = trim($s);
    $s = mb_substr($s, 0, $azami, 'UTF-8');
    return ($desen !== '' && !preg_match($desen, $s)) ? '' : $s;
}

function wa_dinleyici_nabiz(PDO $pdo, array $veri, string $ip): array
{
    $durum = strtoupper(wa_dinleyici_kisa_metin($veri['durum'] ?? '', 20));
    if (!isset(wa_dinleyici_istemci_durumlari()[$durum])) $durum = 'HATA';
    $qr = $durum === 'QR_BEKLIYOR' ? wa_dinleyici_kisa_metin($veri['qr'] ?? '', 2000, '/^[\x21-\x7E]+$/') : '';
    $simdi = date('Y-m-d H:i:s');
    $pdo->prepare('UPDATE wa_dinleyici_ayar SET son_nabiz = ?, son_ip = ?, istemci_durum = ?, wa_numara = ?, istemci_surum = ?,
            kutuphane_surum = ?, waweb_surum = ?, qr_metin = ?, qr_zamani = ? WHERE id = 1')
        ->execute([
            $simdi, mb_substr($ip, 0, 45), $durum,
            wa_dinleyici_kisa_metin($veri['numara'] ?? '', 20, '/^\d{6,20}$/') ?: null,
            wa_dinleyici_kisa_metin($veri['surum'] ?? '', 20, '/^[A-Za-z0-9._-]+$/') ?: null,
            wa_dinleyici_kisa_metin($veri['kutuphane'] ?? '', 20, '/^[A-Za-z0-9._-]+$/') ?: null,
            wa_dinleyici_kisa_metin($veri['waweb'] ?? '', 40, '/^[A-Za-z0-9._-]+$/') ?: null,
            $qr !== '' ? $qr : null, $qr !== '' ? $simdi : null,
        ]);
    // Metinsiz "aday değil" kayıtları saklama süresinden sonra silinir (KVKK: gereğinden uzun tutma).
    $pdo->prepare("DELETE FROM wa_dinleyici_mesajlar WHERE durum = 'aday_degil' AND created_at < ?")
        ->execute([date('Y-m-d H:i:s', time() - WA_DINLEYICI_SAKLA_GUN * 86400)]);
    wa_dinleyici_resim_temizle($pdo);
    $r = wa_dinleyici_ayar($pdo) ?? [];
    return [
        'komut'       => ($r['durum_istek'] ?? 'dur') === 'calis' ? 'calis' : 'dur',
        'gruplar'     => wa_dinleyici_aktif_gruplar($pdo),
        'aralik_sn'   => WA_DINLEYICI_NABIZ_SN,
        'telafi_saat' => WA_DINLEYICI_TELAFI_SAAT,
        'resim'       => wa_dinleyici_resim_acik($pdo, $r),   // v686: dinleyici resimleri yalnız bu açıkken gönderir
        'zaman'       => time(),
    ];
}

/** Dinleyicinin üye olduğu grupları kaydeder (yeni grup KAPALI eklenir; ad/üye sayısı güncellenir). */
function wa_dinleyici_gruplar_kaydet(PDO $pdo, array $veri): array
{
    $liste = is_array($veri['gruplar'] ?? null) ? array_slice($veri['gruplar'], 0, WA_DINLEYICI_GRUP_AZAMI) : [];
    $simdi = date('Y-m-d H:i:s');
    $sec = $pdo->prepare('SELECT id FROM wa_dinleyici_gruplar WHERE grup_jid = ?');
    $ekle = $pdo->prepare('INSERT INTO wa_dinleyici_gruplar (grup_jid, grup_adi, aktif, tetik, uye_sayisi, son_gorulme, created_at, updated_at) VALUES (?, ?, 0, \'\', ?, ?, ?, ?)');
    $gunc = $pdo->prepare('UPDATE wa_dinleyici_gruplar SET grup_adi = ?, uye_sayisi = ?, son_gorulme = ? WHERE id = ?');
    $sayi = 0;
    foreach ($liste as $g) {
        if (!is_array($g)) continue;
        $jid = wa_dinleyici_kisa_metin($g['jid'] ?? '', 100, '/^[0-9-]{5,90}@g\.us$/');
        if ($jid === '') continue;
        $ad = wa_dinleyici_kisa_metin($g['ad'] ?? '', 180);
        $uye = isset($g['uye']) && is_numeric($g['uye']) ? max(0, min(100000, (int)$g['uye'])) : null;
        $sec->execute([$jid]);
        $id = $sec->fetchColumn();
        if ($id) $gunc->execute([$ad, $uye, $simdi, (int)$id]);
        else $ekle->execute([$jid, $ad, $uye, $simdi, $simdi, $simdi]);
        $sayi++;
    }
    return ['kaydedilen' => $sayi, 'gruplar' => wa_dinleyici_aktif_gruplar($pdo)];
}

function wa_dinleyici_hata_kaydet(PDO $pdo, string $mesaj): array
{
    $mesaj = wa_dinleyici_kisa_metin($mesaj, 500);
    $pdo->prepare('UPDATE wa_dinleyici_ayar SET son_hata = ?, son_hata_zamani = ? WHERE id = 1')->execute([$mesaj, date('Y-m-d H:i:s')]);
    return [];
}

/**
 * Dinleyiciden gelen mesajı doğrular ve normalleştirir.
 * @return array{id:string,grup_jid:string,grup_adi:string,gonderen:string,zaman:int,metin:string}
 */
function wa_dinleyici_mesaj_coz(array $m): array
{
    $id = wa_dinleyici_kisa_metin($m['id'] ?? '', 190, '/^[\x21-\x7E]{6,190}$/');
    if ($id === '') throw new InvalidArgumentException('Mesaj kimliği eksik ya da bozuk.');
    $jid = wa_dinleyici_kisa_metin($m['grup_jid'] ?? '', 100, '/^[0-9-]{5,90}@g\.us$/');
    if ($jid === '') throw new InvalidArgumentException('Grup kimliği eksik ya da bozuk (yalnız grup mesajı kabul edilir).');
    $zaman = is_numeric($m['zaman'] ?? null) ? (int)$m['zaman'] : 0;
    if ($zaman < 1_500_000_000 || $zaman > time() + 86400) $zaman = time();
    $metin = trim(str_replace(["\r\n", "\r"], "\n", is_string($m['metin'] ?? null) ? $m['metin'] : ''));
    if (mb_strlen($metin, 'UTF-8') > WA_DINLEYICI_METIN_AZAMI) $metin = mb_substr($metin, 0, WA_DINLEYICI_METIN_AZAMI, 'UTF-8');
    return [
        'id'       => $id,
        'grup_jid' => $jid,
        'grup_adi' => wa_dinleyici_kisa_metin($m['grup_adi'] ?? '', 180),
        'gonderen' => wa_dinleyici_kisa_metin($m['gonderen'] ?? '', 150),
        'zaman'    => $zaman,
        'metin'    => $metin,
    ];
}

/**
 * Tek mesaj. Grup kapalıysa ya da dinleyici durdurulmuşsa HİÇBİR şey saklanmaz.
 * Aday değilse yalnız metinsiz kayıt; adaysa mevcut ayrıştırma hattı (taslak AÇILMAZ).
 * @return array{durum:string,bridge_message_id?:int|null,aday_puan?:int}
 */
function wa_dinleyici_mesaj_isle(PDO $pdo, array $ham, ?AIParserService $ai = null): array
{
    $m = wa_dinleyici_mesaj_coz($ham);
    $ayar = wa_dinleyici_ayar($pdo) ?? [];
    if (($ayar['durum_istek'] ?? 'dur') !== 'calis') return ['durum' => 'durduruldu'];
    $gst = $pdo->prepare('SELECT grup_adi, aktif, tetik FROM wa_dinleyici_gruplar WHERE grup_jid = ?');
    $gst->execute([$m['grup_jid']]);
    $grup = $gst->fetch(PDO::FETCH_ASSOC);
    if (!$grup || (int)$grup['aktif'] !== 1) return ['durum' => 'grup_kapali'];

    $mst = $pdo->prepare('SELECT * FROM wa_dinleyici_mesajlar WHERE wa_mesaj_id = ?');
    $mst->execute([$m['id']]);
    $kayit = $mst->fetch(PDO::FETCH_ASSOC) ?: null;
    // 'hata' deneme sınırına kadar; 'isleniyor' takılı kaldıysa (istek ayrıştırma ortasında öldü) ISLENIYOR_SN sonra yeniden işlenir.
    $takili = $kayit !== null && $kayit['durum'] === 'isleniyor'
        && (time() - (strtotime((string)$kayit['updated_at']) ?: 0)) >= WA_DINLEYICI_ISLENIYOR_SN;
    $yenidenDene = $kayit !== null && ((($kayit['durum'] === 'hata') && (int)$kayit['deneme'] < WA_DINLEYICI_DENEME_AZAMI) || $takili);
    if ($kayit !== null && !$yenidenDene) {
        return ['durum' => 'zaten', 'kayit_durum' => (string)$kayit['durum'], 'bridge_message_id' => $kayit['bridge_message_id'] !== null ? (int)$kayit['bridge_message_id'] : null];
    }

    $simdi = date('Y-m-d H:i:s');
    $mesajZamani = date('Y-m-d H:i:s', $m['zaman']);
    $aday = wa_dinleyici_aday_mi($m['metin'], (string)$grup['tetik']);
    if (!$aday['aday']) {
        if ($kayit === null) {
            $pdo->prepare("INSERT INTO wa_dinleyici_mesajlar (wa_mesaj_id, grup_jid, mesaj_zamani, durum, aday_puan, created_at, updated_at) VALUES (?, ?, ?, 'aday_degil', ?, ?, ?)")
                ->execute([$m['id'], $m['grup_jid'], $mesajZamani, $aday['puan'], $simdi, $simdi]);
        }
        return ['durum' => 'aday_degil', 'aday_puan' => $aday['puan']];
    }

    // Mesajların düşeceği kullanıcı yoksa İŞLEME ve SAKLAMA: dinleyici 503 alır, mesajı kuyrukta tutar; kullanıcı seçilince gönderir.
    if ((int)($ayar['kullanici_id'] ?? 0) <= 0) throw new WaDinleyiciBekle('Mesajların düşeceği kullanıcı seçilmemiş (WhatsApp Beyan › Ayarlar).');

    // Yer tutucu (UNIQUE wa_mesaj_id): aynı mesaj aynı anda iki kez gelirse ikincisi burada düşer.
    if ($kayit === null) {
        try {
            $pdo->prepare("INSERT INTO wa_dinleyici_mesajlar (wa_mesaj_id, grup_jid, mesaj_zamani, durum, aday_puan, created_at, updated_at) VALUES (?, ?, ?, 'isleniyor', ?, ?, ?)")
                ->execute([$m['id'], $m['grup_jid'], $mesajZamani, $aday['puan'], $simdi, $simdi]);
        } catch (PDOException $e) {
            return ['durum' => 'zaten', 'kayit_durum' => 'isleniyor', 'bridge_message_id' => null];
        }
    } else {
        $pdo->prepare("UPDATE wa_dinleyici_mesajlar SET durum = 'isleniyor', aday_puan = ?, updated_at = ? WHERE id = ?")
            ->execute([$aday['puan'], $simdi, (int)$kayit['id']]);
    }

    $durum = 'hata'; $bridgeId = null; $hataMetni = null;
    $kullaniciId = (int)($ayar['kullanici_id'] ?? 0);
    if ($kullaniciId <= 0) {
        $hataMetni = 'Mesajların düşeceği kullanıcı seçilmemiş (WhatsApp Beyan › Ayarlar).';
    } else {
        try {
            $res = cw_bridge_process_message($pdo, [
                'chat_name'         => $m['grup_adi'] !== '' ? $m['grup_adi'] : ($grup['grup_adi'] !== '' ? (string)$grup['grup_adi'] : $m['grup_jid']),
                'chat_type'         => 'group',
                'source_message_id' => $m['id'],
                'sender_name'       => $m['gonderen'],
                'message_timestamp' => date('d.m.Y H:i', $m['zaman']),
                'raw_text'          => $m['metin'],
                'force_reparse'     => $yenidenDene,
            ], ['id' => $kullaniciId], null, $ai);
            $bridgeId = isset($res['bridge_message_id']) ? (int)$res['bridge_message_id'] : null;
            if (!empty($res['ok']) && !empty($res['duplicate'])) {
                $durum = 'mukerrer';
            } elseif (!empty($res['ok'])) {
                $durum = !empty($res['ai_result']['is_beyan']) ? 'ayristirildi' : 'beyan_degil';
                // v686: aynı gruptan önce gelmiş, metin bekleyen araç resmi bu beyana eklenir
                if ($durum === 'ayristirildi' && $bridgeId) {
                    try {
                        wa_dinleyici_bekleyen_resmi_bagla($pdo, $bridgeId, $m['grup_jid']);
                    } catch (Throwable $e) {
                        error_log('[wa_dinleyici] resim baglama: ' . get_class($e));
                    }
                }
            } else {
                $hataMetni = (string)($res['error'] ?? 'Ayrıştırma başarısız.');
            }
        } catch (Throwable $e) {
            error_log('[wa_dinleyici] ayristirma: ' . get_class($e) . ': ' . $e->getMessage());
            $hataMetni = 'Ayrıştırma sırasında beklenmeyen hata.';
        }
    }
    $pdo->prepare('UPDATE wa_dinleyici_mesajlar SET durum = ?, bridge_message_id = ?, hata = ?, deneme = deneme + ?, updated_at = ? WHERE wa_mesaj_id = ?')
        ->execute([$durum, $bridgeId, $hataMetni !== null ? mb_substr($hataMetni, 0, 500, 'UTF-8') : null, $durum === 'hata' ? 1 : 0, date('Y-m-d H:i:s'), $m['id']]);
    $pdo->prepare('UPDATE wa_dinleyici_ayar SET son_mesaj = ? WHERE id = 1')->execute([date('Y-m-d H:i:s')]);
    return ['durum' => $durum, 'bridge_message_id' => $bridgeId, 'aday_puan' => $aday['puan']];
}

/**
 * Düzenlenen mesaj. Daha önce işlenmişse yalnız "düzenlendi" işareti (Faz 1: yeniden ayrıştırma yok, taslağa dokunulmaz).
 * Hiç gelmemiş ya da aday sayılmamışsa yeni metinle normal mesaj gibi işlenir.
 */
function wa_dinleyici_duzenleme(PDO $pdo, array $ham, ?AIParserService $ai = null): array
{
    $m = wa_dinleyici_mesaj_coz($ham);
    $st = $pdo->prepare('SELECT id, durum FROM wa_dinleyici_mesajlar WHERE wa_mesaj_id = ?');
    $st->execute([$m['id']]);
    $kayit = $st->fetch(PDO::FETCH_ASSOC);
    if ($kayit && $kayit['durum'] !== 'aday_degil') {
        $pdo->prepare('UPDATE wa_dinleyici_mesajlar SET duzenlendi = 1, updated_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s'), (int)$kayit['id']]);
        return ['durum' => 'isaretlendi'];
    }
    $ayar = wa_dinleyici_ayar($pdo) ?? [];
    if ($kayit && ($ayar['durum_istek'] ?? 'dur') === 'calis') {
        $pdo->prepare('DELETE FROM wa_dinleyici_mesajlar WHERE id = ?')->execute([(int)$kayit['id']]);
    }
    return wa_dinleyici_mesaj_isle($pdo, $ham, $ai);
}

/** Herkesten silinen mesaj: yalnız işaret (taslak/beyan otomatik silinmez). */
function wa_dinleyici_silme(PDO $pdo, string $id): array
{
    $id = wa_dinleyici_kisa_metin($id, 190, '/^[\x21-\x7E]{6,190}$/');
    if ($id === '') throw new InvalidArgumentException('Mesaj kimliği eksik ya da bozuk.');
    $st = $pdo->prepare('UPDATE wa_dinleyici_mesajlar SET silindi = 1, updated_at = ? WHERE wa_mesaj_id = ?');
    $st->execute([date('Y-m-d H:i:s'), $id]);
    return ['durum' => $st->rowCount() > 0 ? 'isaretlendi' : 'yok'];
}

/**
 * Panel: hatalı kaydı yeniden ayrıştırır (metin cw_bridge_messages'taki hata satırından alınır).
 * @return array{durum:string}
 */
function wa_dinleyici_yeniden_dene(PDO $pdo, int $kayitId, int $uid, ?AIParserService $ai = null): array
{
    $st = $pdo->prepare('SELECT w.*, b.raw_text, b.chat_name, b.sender_name FROM wa_dinleyici_mesajlar w
        LEFT JOIN cw_bridge_messages b ON b.id = w.bridge_message_id WHERE w.id = ?');
    $st->execute([$kayitId]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) throw new InvalidArgumentException('Kayıt bulunamadı.');
    if ($r['durum'] !== 'hata') throw new InvalidArgumentException('Yalnız hatalı kayıt yeniden denenebilir.');
    if ((string)($r['raw_text'] ?? '') === '') throw new InvalidArgumentException('Mesaj metni saklanmamış; dinleyici mesajı yeniden gönderdiğinde denenecek.');
    $pdo->prepare('UPDATE wa_dinleyici_mesajlar SET deneme = 0 WHERE id = ?')->execute([$kayitId]);
    $sonuc = wa_dinleyici_mesaj_isle($pdo, [
        'id' => $r['wa_mesaj_id'], 'grup_jid' => $r['grup_jid'], 'grup_adi' => (string)$r['chat_name'],
        'gonderen' => (string)$r['sender_name'], 'zaman' => strtotime((string)$r['mesaj_zamani']) ?: time(), 'metin' => (string)$r['raw_text'],
    ], $ai);
    if (function_exists('audit_log_event')) audit_log_event('yeniden_dene', 'wa_dinleyici', $kayitId, ['durum' => 'hata'], ['durum' => $sonuc['durum']]);
    return $sonuc;
}

// ---------------------------------------------------------------------------
// Panel okumaları
// ---------------------------------------------------------------------------

/** 'yok' (hiç nabız) | 'kopuk' (≥ KOPUK_SN) | 'canli' */
function wa_dinleyici_baglanti(array $ayar, ?int $simdi = null): string
{
    $simdi ??= time();
    $t = strtotime((string)($ayar['son_nabiz'] ?? '')) ?: 0;
    if ($t === 0) return 'yok';
    return ($simdi - $t) >= WA_DINLEYICI_KOPUK_SN ? 'kopuk' : 'canli';
}

/** Gösterilebilir QR (yalnız istemci QR bekliyorsa ve taze ise) ya da ''. */
function wa_dinleyici_qr(array $ayar, ?int $simdi = null): string
{
    $simdi ??= time();
    if (($ayar['istemci_durum'] ?? '') !== 'QR_BEKLIYOR' || (string)($ayar['qr_metin'] ?? '') === '') return '';
    $t = strtotime((string)($ayar['qr_zamani'] ?? '')) ?: 0;
    return ($simdi - $t) <= WA_DINLEYICI_QR_TTL_SN ? (string)$ayar['qr_metin'] : '';
}

/** @return list<array<string,mixed>> */
function wa_dinleyici_gruplar(PDO $pdo): array
{
    return $pdo->query('SELECT * FROM wa_dinleyici_gruplar ORDER BY aktif DESC, grup_adi, id')->fetchAll(PDO::FETCH_ASSOC);
}

/** Son 24 saatin durum sayıları. @return array<string,int> */
function wa_dinleyici_sayilar(PDO $pdo): array
{
    $st = $pdo->prepare('SELECT durum, COUNT(*) AS n FROM wa_dinleyici_mesajlar WHERE created_at >= ? GROUP BY durum');
    $st->execute([date('Y-m-d H:i:s', time() - 86400)]);
    $o = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $o[(string)$r['durum']] = (int)$r['n'];
    return $o;
}

/**
 * Son işlenen mesajlar (aday olmayanlar varsayılan olarak gizli). Metin yalnız kısa önizleme.
 * @return list<array<string,mixed>>
 */
function wa_dinleyici_mesajlar(PDO $pdo, string $durum = '', int $limit = 100): array
{
    $sql = 'SELECT w.*, g.grup_adi, b.sender_name, b.ai_confidence, b.declaration_id, b.status AS bridge_status,
            SUBSTR(b.raw_text, 1, 140) AS onizleme
        FROM wa_dinleyici_mesajlar w
        LEFT JOIN wa_dinleyici_gruplar g ON g.grup_jid = w.grup_jid
        LEFT JOIN cw_bridge_messages b ON b.id = w.bridge_message_id';
    $p = [];
    if ($durum !== '' && isset(wa_dinleyici_mesaj_durumlari()[$durum])) { $sql .= ' WHERE w.durum = ?'; $p[] = $durum; }
    else $sql .= " WHERE w.durum <> 'aday_degil'";
    $sql .= ' ORDER BY w.id DESC LIMIT ' . max(1, min(500, $limit));
    $st = $pdo->prepare($sql);
    $st->execute($p);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

// ---------------------------------------------------------------------------
// v686: RESİMDEN ARAÇ BİLGİSİ (çekici / dorse plakası, şoför adı, telefon)
// Dinleyici resmi yalnız nabızdaki 'resim' bayrağı açıkken gönderir. Resim baytları yalnız Gemini çağrısında
// kullanılır; diske/veritabanına YAZILMAZ, günlüğe girmez. Okunan alanlar aynı gruptaki son beyan mesajına
// iliştirilir; beyan mesajı yoksa "resim — beyan bekleniyor" kaydı açılır ve sonraki beyan gelince birleşir.
// ---------------------------------------------------------------------------

/** Resim okuma açık mı: kolon var + yönetici açtı + Gemini anahtarı (birincil ya da yedek) tanımlı. */
function wa_dinleyici_resim_acik(PDO $pdo, ?array $ayar = null): bool
{
    if (!wa_dinleyici_resim_kolon_var($pdo)) return false;
    $ayar ??= wa_dinleyici_ayar($pdo) ?? [];
    if ((int)($ayar['resim_okuma'] ?? 0) !== 1) return false;
    return cw_bridge_gemini_servisi($pdo) !== null;
}

/**
 * Beyan mesajı gelmediği için "resim — beyan bekleniyor" durumunda kalan okumalar (şoför adı, telefon, plakalar)
 * WA_DINLEYICI_RESIM_SAKLA_GUN gün sonra SİLİNİR (sahip kararı, KVKK). Nabızla çalışır; dinleyicinin kaydı metinsiz kalır.
 * Döner: silinen kayıt sayısı.
 */
function wa_dinleyici_resim_temizle(PDO $pdo, ?int $simdi = null): int
{
    $sinir = date('Y-m-d H:i:s', ($simdi ?? time()) - WA_DINLEYICI_RESIM_SAKLA_GUN * 86400);
    try {
        $st = $pdo->prepare("SELECT id FROM cw_bridge_messages WHERE status = 'resim_bekliyor' AND created_at < ?");
        $st->execute([$sinir]);
        $idler = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    } catch (PDOException $e) {
        return 0;   // köprü tablosu yoksa (kurulum öncesi) temizlenecek bir şey yok
    }
    if ($idler === []) return 0;
    $yer = implode(',', array_fill(0, count($idler), '?'));
    $pdo->beginTransaction();
    try {
        $pdo->prepare("UPDATE wa_dinleyici_mesajlar SET bridge_message_id = NULL WHERE bridge_message_id IN ($yer)")->execute($idler);
        $pdo->prepare("DELETE FROM cw_bridge_messages WHERE status = 'resim_bekliyor' AND id IN ($yer)")->execute($idler);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return count($idler);
}

/** Resim okumayı aç/kapat (yalnız yönetici; sayfa kapısı wa_dinleyici_yonet_can). */
function wa_dinleyici_resim_ayarla(PDO $pdo, bool $acik, int $uid): void
{
    if (!wa_dinleyici_resim_kolon_var($pdo)) throw new RuntimeException('Resim okuma için Şema panelinde "WhatsApp Dinleyici" kartını çalıştırın.');
    $eski = wa_dinleyici_ayar($pdo);
    if ($eski === null) throw new RuntimeException('Dinleyici durum satırı yok.');
    if ($acik && cw_bridge_gemini_servisi($pdo) === null) {
        throw new InvalidArgumentException('Resim okuma Google Gemini ile yapılır: Yapay zekâ kartında Gemini anahtarı (birincil ya da yedek) tanımlayın.');
    }
    $pdo->prepare('UPDATE wa_dinleyici_ayar SET resim_okuma = ?, updated_at = ?, updated_by = ? WHERE id = 1')
        ->execute([$acik ? 1 : 0, date('Y-m-d H:i:s'), $uid ?: null]);
    if (function_exists('audit_log_event')) {
        audit_log_event('resim_okuma', 'wa_dinleyici', 1, ['resim_okuma' => (int)($eski['resim_okuma'] ?? 0)], ['resim_okuma' => $acik ? 1 : 0]);
    }
}

/** Baytların gerçek türü (sihirli baytlardan; dinleyicinin bildirdiğine güvenilmez). jpeg/png/webp değilse ''. */
function wa_dinleyici_resim_turu(string $b): string
{
    if (strncmp($b, "\xFF\xD8\xFF", 3) === 0) return 'image/jpeg';
    if (strncmp($b, "\x89PNG\r\n\x1A\n", 8) === 0) return 'image/png';
    if (strlen($b) >= 12 && strncmp($b, 'RIFF', 4) === 0 && substr($b, 8, 4) === 'WEBP') return 'image/webp';
    return '';
}

/**
 * @return array{id:string,grup_jid:string,grup_adi:string,gonderen:string,zaman:int,aciklama:string,mime:string,bayt:string}
 */
function wa_dinleyici_resim_coz(array $m): array
{
    $t = wa_dinleyici_mesaj_coz(['metin' => is_string($m['aciklama'] ?? null) ? $m['aciklama'] : ''] + $m);
    $veri = is_string($m['veri'] ?? null) ? $m['veri'] : '';
    if ($veri === '' || strlen($veri) > (int)ceil(WA_DINLEYICI_RESIM_BAYT * 4 / 3) + 8) throw new InvalidArgumentException('Resim verisi eksik ya da çok büyük.');
    $bayt = base64_decode($veri, true);
    if ($bayt === false || $bayt === '' || strlen($bayt) > WA_DINLEYICI_RESIM_BAYT) throw new InvalidArgumentException('Resim verisi bozuk ya da çok büyük.');
    $mime = wa_dinleyici_resim_turu($bayt);
    if ($mime === '') throw new InvalidArgumentException('Desteklenmeyen resim türü (yalnız JPEG / PNG / WEBP).');
    return [
        'id' => $t['id'], 'grup_jid' => $t['grup_jid'], 'grup_adi' => $t['grup_adi'], 'gonderen' => $t['gonderen'],
        'zaman' => $t['zaman'], 'aciklama' => mb_substr($t['metin'], 0, 1000, 'UTF-8'), 'mime' => $mime, 'bayt' => $bayt,
    ];
}

/**
 * Yapay zekânın okuduğu ham değerleri doğrular: geçerli Türk plakası, TR cep telefonu, harfli ad. Geçersiz = atılır.
 * @return array<string,string> yalnız geçerli alanlar (tractor_plate, vehicle_plate, driver_name, driver_phone)
 */
function wa_dinleyici_resim_alanlari(array $okunan): array
{
    if (empty($okunan['arac_bilgisi_var'])) return [];
    $o = [];
    foreach (['tractor_plate', 'vehicle_plate'] as $k) {
        $p = beyan_kalip_plakalar((string)($okunan[$k] ?? ''));
        if ($p) $o[$k] = $p[0];
    }
    if (isset($o['tractor_plate'], $o['vehicle_plate']) && $o['tractor_plate'] === $o['vehicle_plate']) unset($o['vehicle_plate']);
    $tel = beyan_kalip_telefon((string)($okunan['driver_phone'] ?? ''));
    if ($tel !== '') $o['driver_phone'] = $tel;
    $ad = trim((string)preg_replace('/[^\p{L}\s.\'-]+/u', ' ', (string)($okunan['driver_name'] ?? '')));
    $ad = trim((string)preg_replace('/\s+/u', ' ', $ad), " .-'");
    if (mb_strlen($ad, 'UTF-8') >= 3 && preg_match('/\p{L}{2}/u', $ad)) $o['driver_name'] = tr_buyuk(mb_substr($ad, 0, 80, 'UTF-8'));
    return $o;
}

/** Resimden okunan alanların kısa özeti (kayıt metni ve inceleme notu için). */
function wa_dinleyici_resim_ozet(array $alanlar): string
{
    $et = ['tractor_plate' => 'ÇEKİCİ', 'vehicle_plate' => 'DORSE', 'driver_name' => 'ŞOFÖR', 'driver_phone' => 'TEL'];
    $p = [];
    foreach ($et as $k => $e) if (($alanlar[$k] ?? '') !== '') $p[] = $e . ': ' . $alanlar[$k];
    return implode(' · ', $p);
}

/**
 * Resimden okunan alanları bir inceleme sonucuna (ai_result_json dizisi) birleştirir.
 * Boş alan doldurulur ve "Kontrol et" işaretlenir; dolu alan farklıysa mesajdaki KORUNUR, fark not edilir.
 */
function wa_dinleyici_resim_sonuca_ekle(array $ai, array $alanlar, string $waMesajId): array
{
    $etiket = ['tractor_plate' => 'Çekici Plaka', 'vehicle_plate' => 'Dorse Plaka', 'driver_name' => 'Şoför Adı', 'driver_phone' => 'Şoför Telefonu'];
    $form = is_array($ai['form_fields'] ?? null) ? $ai['form_fields'] : [];
    $belirsiz = is_array($ai['uncertain_fields'] ?? null) ? $ai['uncertain_fields'] : [];
    $farklar = is_array($ai['conflicts'] ?? null) ? $ai['conflicts'] : [];
    $eklenen = [];
    foreach ($alanlar as $k => $v) {
        $mevcut = trim((string)($form[$k] ?? ''));
        if ($mevcut === '') {
            $form[$k] = $v;
            $eklenen[] = $k;
            if (!in_array($k, $belirsiz, true)) $belirsiz[] = $k;
            continue;
        }
        $ayni = $k === 'driver_phone'
            ? beyan_kalip_telefon_rakam($mevcut) === beyan_kalip_telefon_rakam($v)
            : preg_replace('/[\s\-.]+/u', '', tr_buyuk($mevcut)) === preg_replace('/[\s\-.]+/u', '', tr_buyuk($v));
        if (!$ayni) {
            $farklar[] = 'Resimden okunan ' . $etiket[$k] . ' «' . $v . '», mesajdaki «' . $mevcut . '»; mesajdaki korundu.';
            if (!in_array($k, $belirsiz, true)) $belirsiz[] = $k;
        }
    }
    if ($eklenen) {
        $farklar[] = 'Resimden eklendi: ' . implode(', ', array_map(static fn($k) => $etiket[$k], $eklenen)) . ' — resmi kontrol edin.';
    }
    $ai['form_fields'] = $form;
    $ai['uncertain_fields'] = array_values(array_unique($belirsiz));
    $ai['conflicts'] = array_values(array_unique($farklar));
    $resimler = is_array($ai['resim'] ?? null) ? $ai['resim'] : [];
    $resimler[] = ['wa_mesaj_id' => $waMesajId, 'alanlar' => $alanlar, 'eklenen' => $eklenen, 'zaman' => date('Y-m-d H:i:s')];
    $ai['resim'] = $resimler;
    return $ai;
}

/**
 * Okunan alanları aynı gruptaki (aynı kullanıcı kuyruğu) son 12 saatin incelemesi bekleyen beyan mesajına iliştirir.
 * Açıklamada parti no varsa önce o partinin mesajı aranır. Hedef yoksa "resim_bekliyor" kaydı açılır.
 * @return array{bridge_message_id:int, yeni:bool}
 */
function wa_dinleyici_resim_ilistir(PDO $pdo, array $m, string $sohbet, array $alanlar, int $kullaniciId): array
{
    $sinir = date('Y-m-d H:i:s', time() - WA_DINLEYICI_RESIM_ESLE_SAAT * 3600);
    // Grup KİMLİĞİYLE eşlenir (aynı adlı iki dinlenen grup karışmasın): dinleyicinin bu gruptan işlediği mesajlar
    $temel = "SELECT id, ai_result_json FROM cw_bridge_messages WHERE chat_name = ? AND user_id = ? AND status = 'parsed'
              AND declaration_id IS NULL AND created_at >= ?
              AND id IN (SELECT bridge_message_id FROM wa_dinleyici_mesajlar WHERE grup_jid = ? AND bridge_message_id IS NOT NULL)";
    $hedef = null;
    $parti = (string)(beyan_kalip_coz($m['aciklama'])['fields']['party_no'] ?? '');
    if ($parti !== '') {
        $st = $pdo->prepare($temel . ' AND reference_key = ? ORDER BY id DESC LIMIT 1');
        $st->execute([$sohbet, $kullaniciId, $sinir, $m['grup_jid'], $parti]);
        $hedef = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    if ($hedef === null) {
        $st = $pdo->prepare($temel . ' ORDER BY id DESC LIMIT 1');
        $st->execute([$sohbet, $kullaniciId, $sinir, $m['grup_jid']]);
        $hedef = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    $simdi = date('Y-m-d H:i:s');
    if ($hedef !== null) {
        $ai = json_decode((string)($hedef['ai_result_json'] ?? ''), true);
        $ai = wa_dinleyici_resim_sonuca_ekle(is_array($ai) ? $ai : [], $alanlar, $m['id']);
        $pdo->prepare('UPDATE cw_bridge_messages SET ai_result_json = ?, updated_at = ? WHERE id = ?')
            ->execute([json_encode($ai, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $simdi, (int)$hedef['id']]);
        return ['bridge_message_id' => (int)$hedef['id'], 'yeni' => false];
    }
    // Beyan mesajı henüz yok: resim kaydı açılır, sonraki beyan mesajı gelince birleştirilir
    $metin = '[RESİM] ' . wa_dinleyici_resim_ozet($alanlar) . ($m['aciklama'] !== '' ? "\n" . $m['aciklama'] : '');
    $hashes = cw_bridge_message_hashes($sohbet, $m['gonderen'], (string)$m['zaman'], 'resim:' . $m['id']);
    $ai = wa_dinleyici_resim_sonuca_ekle([
        'schema_version' => CW_BRIDGE_SCHEMA_VERSION, 'is_beyan' => false, 'confidence' => 0, 'field_confidence' => [],
        'explanation' => 'Yalnız resimden okundu. Aynı gruptan ' . WA_DINLEYICI_RESIM_ESLE_SAAT . ' saat içinde gelen beyan mesajına eklenir.',
        'form_fields' => ['raw_text' => $metin], 'items' => [], 'hks_matches' => [], 'validation_errors' => [],
        'missing_required' => [], 'uncertain_fields' => [], 'conflicts' => [],
    ], $alanlar, $m['id']);
    $pdo->prepare("INSERT INTO cw_bridge_messages
        (user_id, token_id, chat_name, chat_type, source_message_id, sender_name, message_timestamp, raw_text, normalized_hash, text_hash,
         status, ai_provider, ai_model, ai_confidence, ai_result_json, created_at, updated_at)
        VALUES (?, NULL, ?, 'group', ?, ?, ?, ?, ?, ?, 'resim_bekliyor', 'gemini', NULL, 0, ?, ?, ?)")
        ->execute([
            $kullaniciId, $sohbet, mb_substr($m['id'], 0, 180), $m['gonderen'] ?: null, date('d.m.Y H:i', $m['zaman']), $metin,
            $hashes['normalized_hash'], $hashes['text_hash'], json_encode($ai, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $simdi, $simdi,
        ]);
    return ['bridge_message_id' => (int)$pdo->lastInsertId(), 'yeni' => true];
}

/**
 * Yeni ayrıştırılan beyan mesajına, aynı gruptan son 12 saatte gelmiş ve metin bekleyen EN SON resim kaydını ekler.
 * Resim kaydı 'resim_birlesti' olur. Döner: birleşen resim kaydının kimliği ya da null.
 */
function wa_dinleyici_bekleyen_resmi_bagla(PDO $pdo, int $bridgeId, string $grupJid = ''): ?int
{
    $st = $pdo->prepare('SELECT id, chat_name, user_id, ai_result_json FROM cw_bridge_messages WHERE id = ?');
    $st->execute([$bridgeId]);
    $beyan = $st->fetch(PDO::FETCH_ASSOC);
    if (!$beyan) return null;
    $grupSart = $grupJid !== '' ? ' AND id IN (SELECT bridge_message_id FROM wa_dinleyici_mesajlar WHERE grup_jid = ? AND bridge_message_id IS NOT NULL)' : '';
    $st = $pdo->prepare("SELECT id, ai_result_json FROM cw_bridge_messages WHERE chat_name = ? AND user_id = ? AND status = 'resim_bekliyor'
        AND created_at >= ? AND id <> ?" . $grupSart . ' ORDER BY id DESC LIMIT 1');
    $st->execute(array_merge([(string)$beyan['chat_name'], (int)$beyan['user_id'], date('Y-m-d H:i:s', time() - WA_DINLEYICI_RESIM_ESLE_SAAT * 3600), $bridgeId],
        $grupJid !== '' ? [$grupJid] : []));
    $resim = $st->fetch(PDO::FETCH_ASSOC);
    if (!$resim) return null;
    $rai = json_decode((string)$resim['ai_result_json'], true);
    $son = is_array($rai['resim'] ?? null) ? end($rai['resim']) : null;
    if (!is_array($son) || !is_array($son['alanlar'] ?? null)) return null;
    $ai = json_decode((string)$beyan['ai_result_json'], true);
    $ai = wa_dinleyici_resim_sonuca_ekle(is_array($ai) ? $ai : [], $son['alanlar'], (string)($son['wa_mesaj_id'] ?? ''));
    $simdi = date('Y-m-d H:i:s');
    $pdo->beginTransaction();
    try {
        $pdo->prepare('UPDATE cw_bridge_messages SET ai_result_json = ?, updated_at = ? WHERE id = ?')
            ->execute([json_encode($ai, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $simdi, $bridgeId]);
        $rai['birlestigi'] = $bridgeId;
        $pdo->prepare("UPDATE cw_bridge_messages SET status = 'resim_birlesti', ai_result_json = ?, updated_at = ? WHERE id = ? AND status = 'resim_bekliyor'")
            ->execute([json_encode($rai, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $simdi, (int)$resim['id']]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return (int)$resim['id'];
}

/**
 * Dinleyiciden gelen resim. Grup kapalı / dinleyici durdurulmuş / resim okuma kapalıysa HİÇBİR şey saklanmaz.
 * @return array{durum:string,bridge_message_id?:int|null}
 */
function wa_dinleyici_resim_isle(PDO $pdo, array $ham, ?AIParserService $ai = null): array
{
    $m = wa_dinleyici_resim_coz($ham);
    $ayar = wa_dinleyici_ayar($pdo) ?? [];
    if (($ayar['durum_istek'] ?? 'dur') !== 'calis') return ['durum' => 'durduruldu'];
    $gst = $pdo->prepare('SELECT grup_adi, aktif FROM wa_dinleyici_gruplar WHERE grup_jid = ?');
    $gst->execute([$m['grup_jid']]);
    $grup = $gst->fetch(PDO::FETCH_ASSOC);
    if (!$grup || (int)$grup['aktif'] !== 1) return ['durum' => 'grup_kapali'];
    if (!wa_dinleyici_resim_kolon_var($pdo) || (int)($ayar['resim_okuma'] ?? 0) !== 1) return ['durum' => 'resim_kapali'];

    $mst = $pdo->prepare('SELECT * FROM wa_dinleyici_mesajlar WHERE wa_mesaj_id = ?');
    $mst->execute([$m['id']]);
    $kayit = $mst->fetch(PDO::FETCH_ASSOC) ?: null;
    $takili = $kayit !== null && $kayit['durum'] === 'isleniyor'
        && (time() - (strtotime((string)$kayit['updated_at']) ?: 0)) >= WA_DINLEYICI_ISLENIYOR_SN;
    $yenidenDene = $kayit !== null && ((($kayit['durum'] === 'hata') && (int)$kayit['deneme'] < WA_DINLEYICI_DENEME_AZAMI) || $takili);
    if ($kayit !== null && !$yenidenDene) {
        return ['durum' => 'zaten', 'kayit_durum' => (string)$kayit['durum'], 'bridge_message_id' => $kayit['bridge_message_id'] !== null ? (int)$kayit['bridge_message_id'] : null];
    }
    $kullaniciId = (int)($ayar['kullanici_id'] ?? 0);
    if ($kullaniciId <= 0) throw new WaDinleyiciBekle('Mesajların düşeceği kullanıcı seçilmemiş (WhatsApp Beyan › Ayarlar).');

    // Günlük sınır (maliyet): bugün okunan resim sayısı
    $gst = $pdo->prepare("SELECT COUNT(*) FROM wa_dinleyici_mesajlar WHERE durum IN ('resim_okundu', 'resim_yok') AND created_at >= ?");
    $gst->execute([date('Y-m-d 00:00:00')]);
    if ((int)$gst->fetchColumn() >= WA_DINLEYICI_RESIM_GUNLUK) return ['durum' => 'resim_sinir'];

    $simdi = date('Y-m-d H:i:s');
    if ($kayit === null) {
        try {
            $pdo->prepare("INSERT INTO wa_dinleyici_mesajlar (wa_mesaj_id, grup_jid, mesaj_zamani, durum, aday_puan, created_at, updated_at) VALUES (?, ?, ?, 'isleniyor', 0, ?, ?)")
                ->execute([$m['id'], $m['grup_jid'], date('Y-m-d H:i:s', $m['zaman']), $simdi, $simdi]);
        } catch (PDOException $e) {
            return ['durum' => 'zaten', 'kayit_durum' => 'isleniyor', 'bridge_message_id' => null];
        }
    } else {
        $pdo->prepare("UPDATE wa_dinleyici_mesajlar SET durum = 'isleniyor', updated_at = ? WHERE id = ?")->execute([$simdi, (int)$kayit['id']]);
    }

    $durum = 'hata'; $bridgeId = null; $hataMetni = null;
    try {
        $ai ??= cw_bridge_gemini_servisi($pdo);
        if ($ai === null) {
            $hataMetni = 'Resim okuma için Gemini anahtarı tanımlı değil (WhatsApp Beyan › Ayarlar › Yapay zekâ).';
        } else {
            $alanlar = wa_dinleyici_resim_alanlari($ai->aracResmiOku($m['bayt'], $m['mime'], $m['aciklama']));
            if (!$alanlar) {
                $durum = 'resim_yok';
            } else {
                $sohbet = $m['grup_adi'] !== '' ? $m['grup_adi'] : ((string)$grup['grup_adi'] !== '' ? (string)$grup['grup_adi'] : $m['grup_jid']);
                $bag = wa_dinleyici_resim_ilistir($pdo, $m, mb_substr($sohbet, 0, 180, 'UTF-8'), $alanlar, $kullaniciId);
                $bridgeId = $bag['bridge_message_id'];
                $durum = 'resim_okundu';
            }
        }
    } catch (AIParserException $e) {
        $hataMetni = 'Resim okunamadı: ' . $e->getMessage();
    } catch (Throwable $e) {
        error_log('[wa_dinleyici] resim: ' . get_class($e));
        $hataMetni = 'Resim işlenirken beklenmeyen hata.';
    }
    unset($m['bayt']);
    $pdo->prepare('UPDATE wa_dinleyici_mesajlar SET durum = ?, bridge_message_id = ?, hata = ?, deneme = deneme + ?, updated_at = ? WHERE wa_mesaj_id = ?')
        ->execute([$durum, $bridgeId, $hataMetni !== null ? mb_substr($hataMetni, 0, 500, 'UTF-8') : null, $durum === 'hata' ? 1 : 0, date('Y-m-d H:i:s'), $m['id']]);
    $pdo->prepare('UPDATE wa_dinleyici_ayar SET son_mesaj = ? WHERE id = 1')->execute([date('Y-m-d H:i:s')]);
    return ['durum' => $durum, 'bridge_message_id' => $bridgeId];
}
