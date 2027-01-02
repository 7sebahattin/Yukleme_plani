<?php
// =========================================================
// migrate.php — Manuel şema migrasyon paneli (yalnızca admin)
// Auto-migration bazı paylaşımlı sunucularda (web DB kullanıcısının
// ALTER/CREATE yetkisi yoksa) sessizce başarısız olur. Bu sayfa her
// migrasyonu tek tek dener ve TAM hata mesajını gösterir; başarısız
// olursa phpMyAdmin'de elle çalıştırılacak SQL'i de listeler.
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
$auth_user = require_login();
if (!is_admin()) { forbidden('Bu sayfa yalnızca sistem yöneticilerine açıktır.'); }

$pdo = db();

// Sprint PDKS-01: PDKS tablo migrasyonu buradan ELLE tetiklenir.
// config/pdks.php uygulamanın normal akışında YÜKLENMEZ (bkz. dosya başlığı);
// bu admin paneli, hiçbir PDKS sayfası yokken bile şemayı kurabilmek içindir.
require_once __DIR__ . '/config/pdks.php';
// Sprint Günlük-İşçi-01: çavuş/işçi-kart-havuzu tabloları da aynı sebeple
// (kendiliğinden yüklenmez) BURADAN elle tetiklenir.
require_once __DIR__ . '/config/pdks_gunluk.php';
// Mail Merkezi: tablolar YALNIZ buradan (admin, CSRF, audit) kurulur; sayfalar şema değiştirmez.
require_once __DIR__ . '/config/mail_core.php';
require_once __DIR__ . '/config/mail_v2_sema.php';   // Mail Merkezi Webmail (v2): yeni tablolar + kolonlar YALNIZ buradan
// Siparişler (v371): tablolar YALNIZ buradan (admin, CSRF, audit) kurulur; sayfalar şema değiştirmez.
require_once __DIR__ . '/config/siparis_core.php';
require_once __DIR__ . '/config/beyansiz_yukleme.php';   // v498 Yükleme Bildir (beyansız yükleme) tablosu
require_once __DIR__ . '/config/beyan_kalem.php';        // v644 Kalemli beyan (customs_declaration_items + beyan_hks_bildirim.kalem_id; yalnız şema kartı)
require_once __DIR__ . '/config/urun_siparis.php';   // v409 Ürün Siparişleri (yalnız CREATE TABLE kartı)
require_once __DIR__ . '/config/uretim.php';   // v507 Günlük Üretim tabloları (yalnız CREATE TABLE kartı)
require_once __DIR__ . '/config/frugro_core.php';    // Frugro Siparişler (yalnız CREATE TABLE kartı)
require_once __DIR__ . '/config/cari_core.php';      // Cari İşlemler (yalnız CREATE TABLE kartı)
require_once __DIR__ . '/config/logo_aktarim_sema.php'; // v626 Logo Aktarım (yalnız CREATE TABLE kartı)
require_once __DIR__ . '/config/sebo_kopru_sema.php';   // SEBO köprüsü Faz 1 (yalnız CREATE TABLE kartı)
require_once __DIR__ . '/config/sebo_palet_esleme.php'; // SEBO palet fişi → Palet Fişleri eşleştiricisi (3 bağ tablosu)
require_once __DIR__ . '/config/depo_core.php';      // v574: Depolar kartı (auth.php de yükler; migrate_panel_smoke harness'i için açık)
require_once __DIR__ . '/config/stok_core.php';      // Stok (muhasebe) (yalnız CREATE TABLE kartı)
require_once __DIR__ . '/config/palet_fisleri_core.php'; // Palet Fişleri (loading_pallets'e kolon ekleyen kart)
require_once __DIR__ . '/config/yukleme_stok_kopru.php'; // Yükleme → Stok Kartları sarf bağı (pallet_materials.stok_kart_id)
require_once __DIR__ . '/config/kantar_alanlari_core.php'; // Mal Kabul Alanları (kantar_fisleri'ne kolon ekleyen kart)
require_once __DIR__ . '/config/kullanici_tercih.php';   // Kullanıcı Tercihleri (kullanici_tercihleri tablosu; yalnız CREATE TABLE kartı)
require_once __DIR__ . '/config/ajanda_core.php';          // Ajanda (ajanda_kayitlar tablosu; yalnız CREATE TABLE kartı)
require_once __DIR__ . '/config/fatura_core.php';      // Fatura (yalnız CREATE TABLE kartı)
require_once __DIR__ . '/config/kasa_core.php';        // Kasa (yalnız CREATE TABLE kartı)
require_once __DIR__ . '/config/kasa_fis_sema.php';    // Kasa fişi ek alanları (v783: kasa_hareket_ek)
require_once __DIR__ . '/config/doviz_core.php';       // Döviz & Günlük Kurlar (yalnız CREATE TABLE kartı)
require_once __DIR__ . '/config/ceksenet_core.php';    // Çek-Senet (yalnız CREATE TABLE kartı)
require_once __DIR__ . '/config/puantaj_isaret.php';   // Puantaj İşaretleri (v553; yalnız CREATE TABLE kartı)
require_once __DIR__ . '/config/puantaj_giris.php';    // Puantaj Girişi (v554; yalnız CREATE TABLE kartı; pg_* yardımcıları çağrı anında config/puantaj_cizelgesi.php'ye ihtiyaç duyar → migrate yalnız pg_migrate/pg_hazir çağırır)
// Sprint Günlük-İşçi-05, Faz 4: hakediş (çavuş fiyat + hakediş) tabloları
// da AYNI sebeple BURADAN elle tetiklenir. Faz 1-3 tablolarına DOKUNMAZ —
// yalnız KENDİ üç yeni tablosunu additive olarak ekler.
require_once __DIR__ . '/config/pdks_hakedis.php';
// Sprint Günlük-İşçi-06, Faz 5: cari hesap/ödeme tablosu da AYNI sebeple
// BURADAN elle tetiklenir. Faz 1-4 tablolarına DOKUNMAZ — yalnız KENDİ
// tek yeni tablosunu (foreman_payments) additive olarak ekler.
require_once __DIR__ . '/config/pdks_cari.php';
// Faz 9A / M-07: Faz 8B (mesai değerlendirme / ücretlendirme) migrasyonu
// eskiden yalnız ayrı bir sayfada (faz8b_migrate.php) çalıştırılabiliyordu —
// bu merkezi panelde HİÇ görünmüyordu, halbuki hangi hakediş motorunun
// (yeni Tam/Yarım/FM mi, eski toplu-fiyat mi) çalıştığını BELİRLEYEN tam da
// bu migrasyon. Mevcut pdks_faz8b_migrate() fonksiyonu REUSE edilir —
// ikinci bir migrasyon mantığı YAZILMAZ. faz8b_migrate.php v281'de 410
// tombstone oldu; tek yol burası.
require_once __DIR__ . '/config/pdks_faz8b.php';
require_once __DIR__ . '/config/pdks_faz8b_cavus_b.php';
require_once __DIR__ . '/config/pdks_faz8j.php';
require_once __DIR__ . '/config/pdks_ters.php';   // v354 Ters Kart Takip (yalnız CREATE TABLE kartı)
require_once __DIR__ . '/config/pdks_servis.php';   // v299 Servis Ücreti
require_once __DIR__ . '/config/pdks_servis_hesap.php';   // v532 Servis Hesabı (ödeme defteri)
// Faz 9D / H-03: hakediş düzeltme/mahsup (foreman_entitlement_adjustments)
// tablosu da AYNI sebeple BURADAN elle tetiklenir. Faz 1-9C tablolarına
// DOKUNMAZ — yalnız KENDİ tek yeni tablosunu additive olarak ekler.
require_once __DIR__ . '/config/pdks_faz9d.php';
require_once __DIR__ . '/config/cekirdek_migrate.php';   // B-01 Çekirdek şema + B-23 Mal Kabul fis_no UNIQUE
require_once __DIR__ . '/config/hesap_calc.php';         // B-01 hesap_migrate(true)
require_once __DIR__ . '/config/muhasebe_core.php';      // ERP-1 Genel Muhasebe (TDHP)
require_once __DIR__ . '/config/edonusum_core.php';      // ERP-2 e-Dönüşüm (UBL-TR 1.2)
require_once __DIR__ . '/config/erp_mutabakat_core.php'; // ERP-11a Cari Risk Limiti & Kur Farkı Değerleme
require_once __DIR__ . '/config/whatsapp_core.php';      // WhatsApp ayar tablosu + yapay zekâ anahtarı (v683: eski Senkron modülü kaldırıldı)
require_once __DIR__ . '/config/bi_rapor_core.php';      // ERP Faz 5 Yeni Raporlama & Dinamik BI Merkezi
require_once __DIR__ . '/config/operasyon_tanim.php';    // v612 Operasyon Tanımları (yalnız CREATE TABLE kartı)
require_once __DIR__ . '/config/invoice_core.php';       // v647 Invoice Arşivi (yalnız CREATE TABLE kartı)
require_once __DIR__ . '/config/isci_takip_sema.php';    // İşçi Takip (yalnız CREATE TABLE kartı)
require_once __DIR__ . '/config/wa_dinleyici_core.php';  // v677 WhatsApp Otomatik Dinleyici (yalnız CREATE TABLE + durum satırı)

// Çalıştırılacak migrasyon tanımları: kolon eklemeleri (idempotent)
// her biri: [tablo, kolon, "ALTER ... SQL"]
$migrations = [
    ['loading_records', 'ulasim',         "ALTER TABLE `loading_records` ADD COLUMN `ulasim` VARCHAR(100) NOT NULL DEFAULT ''"],
    ['loading_records', 'gidecek_ulke',   "ALTER TABLE `loading_records` ADD COLUMN `gidecek_ulke` VARCHAR(100) NOT NULL DEFAULT ''"],
    ['loading_records', 'urun_cesidi',    "ALTER TABLE `loading_records` ADD COLUMN `urun_cesidi` VARCHAR(150) NOT NULL DEFAULT ''"],
    ['loading_pallets', 'urun_cesidi',    "ALTER TABLE `loading_pallets` ADD COLUMN `urun_cesidi` VARCHAR(150) NOT NULL DEFAULT ''"],
    ['loading_records', 'brand',          "ALTER TABLE `loading_records` ADD COLUMN `brand` VARCHAR(20) NULL"],
    ['loading_records', 'urun_sahibi_id', "ALTER TABLE `loading_records` ADD COLUMN `urun_sahibi_id` INT NULL DEFAULT NULL"],
    ['loading_records', 'type',           "ALTER TABLE `loading_records` ADD COLUMN `type` VARCHAR(20) NOT NULL DEFAULT 'yukleme'"],
    ['loading_records', 'report_id',      "ALTER TABLE `loading_records` ADD COLUMN `report_id` INT NULL"],
    ['loading_records', 'reported_at',    "ALTER TABLE `loading_records` ADD COLUMN `reported_at` DATETIME NULL"],
    ['loading_records', 'reported_by',    "ALTER TABLE `loading_records` ADD COLUMN `reported_by` INT NULL"],
    ['material_definitions', 'color',     "ALTER TABLE `material_definitions` ADD COLUMN `color` VARCHAR(7) NULL"],
    ['material_definitions', 'max_pallet_count', "ALTER TABLE `material_definitions` ADD COLUMN `max_pallet_count` INT NULL"],
    // Hesap modülü — personel kimliği, durum makinesi, depo damgası
    ['account_transactions', 'user_id',      "ALTER TABLE `account_transactions` ADD COLUMN `user_id` INT NULL"],
    ['account_transactions', 'created_by',   "ALTER TABLE `account_transactions` ADD COLUMN `created_by` INT NULL"],
    ['account_transactions', 'status',       "ALTER TABLE `account_transactions` ADD COLUMN `status` VARCHAR(20) NOT NULL DEFAULT 'submitted'"],
    ['account_transactions', 'submitted_at', "ALTER TABLE `account_transactions` ADD COLUMN `submitted_at` DATETIME NULL"],
    ['account_transactions', 'reviewed_by',  "ALTER TABLE `account_transactions` ADD COLUMN `reviewed_by` INT NULL"],
    ['account_transactions', 'reviewed_at',  "ALTER TABLE `account_transactions` ADD COLUMN `reviewed_at` DATETIME NULL"],
    ['account_transactions', 'review_note',  "ALTER TABLE `account_transactions` ADD COLUMN `review_note` VARCHAR(500) NOT NULL DEFAULT ''"],
    ['account_transactions', 'paid_at',      "ALTER TABLE `account_transactions` ADD COLUMN `paid_at` DATETIME NULL"],
    ['account_transactions', 'depo',         "ALTER TABLE `account_transactions` ADD COLUMN `depo` VARCHAR(150) NOT NULL DEFAULT ''"],
];

if (!function_exists('mig_table_exists')) {   // sayfa betiği test harness'inde iki kez include edilebilir
    function mig_table_exists(PDO $pdo, string $t): bool {
        try { $pdo->query("SELECT 1 FROM `$t` LIMIT 0"); return true; }
        catch (PDOException $e) { return false; }
    }
    function mig_col_exists(PDO $pdo, string $t, string $c): bool {
        try {
            $cols = $pdo->query("SHOW COLUMNS FROM `$t`")->fetchAll(PDO::FETCH_COLUMN);
            return in_array($c, $cols, true);
        } catch (PDOException $e) { return false; }
    }
}

$results = [];   // her migrasyon için sonuç
$ran     = false;

$pdks_results = [];   // PDKS tablo migrasyonu sonucu
$pdks_ran     = false;

$pdks_gunluk_results = [];   // Günlük İşçi (çavuş/işçi kartı) tablo migrasyonu sonucu
$pdks_gunluk_ran     = false;

$pdks_hakedis_results = [];   // Hakediş (çavuş fiyat + hakediş) tablo migrasyonu sonucu
$pdks_hakedis_ran     = false;

$pdks_cari_results = [];   // Cari hesap/ödeme tablo migrasyonu sonucu
$pdks_cari_ran     = false;

$pdks_faz8a_results = [];   // Faz 8A (nötr kart / mesai dönemi) migrasyonu sonucu
$pdks_faz8a_ran     = false;
$pdks_faz8b_results = []; $pdks_faz8b_ran = false;   // Faz 8B (mesai değerlendirme/ücretlendirme)
$pdks_faz8j_results = []; $pdks_faz8j_ran = false;
$pdks_faz9d_results = []; $pdks_faz9d_ran = false;   // Faz 9D (hakediş düzeltme/mahsup)
$pdks_cavus_ucret_results = []; $pdks_cavus_ucret_ran = false;   // Çavuş Ücreti (Faz 8B eki)
$pdks_cavus_b_results = []; $pdks_cavus_b_ran = false;   // Çavuş Ücreti Yöntem B (dönem kapanışı)
$pdks_kart_tanim_results = []; $pdks_kart_tanim_ran = false;   // v298 Tanımlı Giriş (kart → çavuş + tip + depo)
$pdks_ters_results = []; $pdks_ters_ran = false;   // v354 Ters Kart Takip (4 yeni tablo)
$pdks_saat_results = []; $pdks_saat_ran = false;   // v299 Fiyat dönemi saatleri + Çift Yevmiye
$pdks_yevmiye_results = []; $pdks_yevmiye_ran = false;   // v463 Rampacı yevmiye alanı
$pdks_cift_results = []; $pdks_cift_ran = false;   // v503 çift yevmiye alanı
$uretim_results = []; $uretim_ran = false;          // v507 Günlük Üretim tabloları
$pdks_servis_results = []; $pdks_servis_ran = false;
$pdks_sodeme_results = []; $pdks_sodeme_ran = false;   // v532 Servis Ödemeleri   // v299 Servis Ücreti (2 yeni tablo)
$mail_results = []; $mail_ran = false;   // Mail Merkezi (7 yeni tablo)
$mail_v2_results = []; $mail_v2_ran = false;   // Mail Merkezi Webmail v2 (2 tablo + kolonlar + sahip ataması)
$siparis_results = []; $siparis_ran = false;   // Siparişler v371 (10 yeni tablo)
$siparis_yig_results = []; $siparis_yig_ran = false;       // Siparişler v387 (yurt içi gümrük: 1 nullable kolon)
$bsz_results = []; $bsz_ran = false;                            // v498 beyansiz_yukleme tablosu
$bkal_results = []; $bkal_ran = false;                          // v644 Beyan Kalemleri (kalem tablosu + bildirim kalem_id)
$usip_results = []; $usip_ran = false;                          // v409 Ürün Siparişleri tabloları
$frg_results = []; $frg_ran = false;                            // Frugro Siparişler (3 yeni tablo)
$depo_mesaj = []; $depo_ran = false;                             // Depolar (v574: yeni depo kayıt sistemi + geçiş)
$cari_results = []; $cari_ran = false;                          // Cari İşlemler (3 yeni tablo)
$cari_ek_results = []; $cari_ek_ran = false;                    // Cari ek şema (v611: tipler, TCKN/doğum tarihi, hızlı bayrağı)
$kasa_fis_ek_results = []; $kasa_fis_ek_ran = false;            // Kasa fişi ek alanları (v783: kasa_hareket_ek)
$cari_sebo_ek_results = []; $cari_sebo_ek_ran = false;          // Cari SEBO ek şema (v781: cari_kart_sebo_ek, cari_bahce_sera, 3 SEBO tipi)
$logo_results = []; $logo_ran = false;                          // v626 Logo Aktarım (4 yeni tablo)
$sebo_results = []; $sebo_ran = false;                          // SEBO köprüsü Faz 1 (5 yeni tablo) + Faz 2 (2 ayna tablo)
$spe_results = []; $spe_ran = false;                            // SEBO Palet Eşleme (sebo_palet_bag / _bag_satir / _cop)
$kt_results = []; $kt_ran = false;                              // Kullanıcı Tercihleri (kullanici_tercihleri)
$aj_results = []; $aj_ran = false;                              // Ajanda (ajanda_kayitlar)
$kal_results = []; $kal_ran = false;                              // Mal Kabul Alanları (kantar_fisleri kolonları: şoför, malın sahibi, müstahsil, bahçe)
$pf_results = []; $pf_ran = false;                              // Palet Fişleri (loading_pallets kolonları: açıklama + müstahsil)
$ys_results = []; $ys_ran = false;                              // Yükleme → Stok Kartları sarf bağı (pallet_materials.stok_kart_id)
$stok_results = []; $stok_ran = false;                          // Stok (muhasebe) (5 yeni tablo)
$stok_ek_results = []; $stok_ek_ran = false;                    // v611 Stok kartı ek alanları (5 kolon + md_id kaldırma + ambalaj tipi tohumu)
$stok_ihracat_results = []; $stok_ihracat_ran = false;          // v615 Stok kartı ihracat alanları (ingilizce_ad · gtip)
$stok_sebo_results = []; $stok_sebo_ran = false;                // v712 Stok giriş fişi: indirim oranı + SEBO bağ tablosu
$fatura_results = []; $fatura_ran = false;                      // Fatura (3 yeni tablo)
$kasa_results = []; $kasa_ran = false;                          // Kasa (3 yeni tablo)
$doviz_results = []; $doviz_ran = false;                        // Döviz & Günlük Kurlar (2 yeni tablo)
$ceksenet_results = []; $ceksenet_ran = false;                  // Çek-Senet (3 yeni tablo)
$pi_results = []; $pi_ran = false;                              // Puantaj İşaretleri (v553: puantaj_isaretler, 1 yeni tablo)
$pg_results = []; $pg_ran = false;                              // Puantaj Girişi (v554: puantaj_giris_kisiler + puantaj_giris_gunler, 2 yeni tablo)
$siparis_od_results = []; $siparis_od_ran = false;               // Siparişler v399 (OGL ödemeleri tablosu)
$siparis_sofor_results = []; $siparis_sofor_ran = false;   // Siparişler v377 (şoför adı/telefon: 2 nullable kolon)
$siparis_eg_result = null; $siparis_eg_ran = false;        // Siparişler v400 (evrak takımı adımı: tek seferlik VERİ geçişi, şema değişmez)
$cekirdek_results = []; $cekirdek_ran = false;             // B-01 Çekirdek şema (db + helpers + hesap)
$kf_uniq_result = null; $kf_uniq_ran = false;               // B-23 kantar_fisleri.fis_no UNIQUE indeksi
$perf_idx_results = []; $perf_idx_ran = false;              // B-29 Performans composite indeksleri
$muh_results = []; $muh_ran = false;                        // ERP-1 Genel Muhasebe (TDHP)
$edonusum_results = []; $edonusum_ran = false;              // ERP-2 e-Dönüşüm (UBL-TR 1.2)
$erp_mut_results = []; $erp_mut_ran = false;                // ERP-11a Cari Risk Limiti & Kur Farkı Değerleme
$wa_results = []; $wa_ran = false;                          // WhatsApp Yükleme Planı (v591)
$bi_results = []; $bi_ran = false;                          // ERP Faz 5 Yeni Raporlama & Dinamik BI Merkezi
$op_tanim_results = []; $op_tanim_ran = false;               // v612 Operasyon Tanımları
$invoice_results = []; $invoice_ran = false;                 // v647 Invoice Arşivi
$isci_takip_results = []; $isci_takip_ran = false;           // İşçi Takip (4 yeni tablo)
$wa_dinleyici_results = []; $wa_dinleyici_ran = false;       // v677 WhatsApp Otomatik Dinleyici
$sabit_bh_results = []; $sabit_bh_ran = false;               // v624 Sabitleri Büyüt (mevcut sistem sabitleri)
$erp_temizle_results = []; $erp_temizle_ran = false;        // v609: Kaldırılan ERP Faz 2/3/4 tabloları & test verisi temizliği

if (!function_exists('erp_faz234_tablolari')) {
    /** Kaldırılan ERP Faz 2/3/4 modüllerine özel 42 tablo (alt → üst sırada). */
    function erp_faz234_tablolari(): array
    {
        return [
            // Faz 2 (18)
            'wms_lotlar', 'wms_raflar', 'stok_prof_wms',
            'yukleme_v2_paletler', 'yukleme_v2_fisler',
            'sa_eslestirmeler', 'sa_mal_kabul_satirlar', 'sa_mal_kabul', 'sa_siparis_satirlar', 'sa_siparisler', 'sa_teklifler', 'sa_talep_satirlar', 'sa_talepler',
            'uretim_lot_iz', 'uretim_is_emri_sarf', 'uretim_is_emirleri', 'uretim_bom_satirlar', 'uretim_bom',
            // Faz 3 (13)
            'onay_vekaletler', 'onay_adimlari', 'onay_talepleri', 'onay_kurallari',
            'banka_pos_hareketler', 'banka_kredi_taksitler', 'banka_krediler', 'banka_ekstreler', 'banka_hesaplari',
            'ik_bordro_satirlar', 'ik_bordro_donemler', 'ik_izinler', 'ik_ozluk',
            // Faz 4 (11)
            'crm_claimler', 'crm_teklifler', 'crm_fiyat_satirlar', 'crm_fiyat_listeleri', 'crm_aktiviteler', 'crm_firsatlar',
            'sk_bakimlar', 'sk_amortismanlar', 'sk_kartlar',
            'fp_nakit_kalemler', 'fp_butceler',
        ];
    }

    /** Hâlâ DB'de bulunan ERP Faz 2/3/4 tabloları. */
    function erp_faz234_mevcut_tablolar(PDO $pdo): array
    {
        $mevcut = [];
        foreach (erp_faz234_tablolari() as $t) {
            if (mig_table_exists($pdo, $t)) $mevcut[] = $t;
        }
        return $mevcut;
    }

    /** Idempotent temizlik: 42 tabloyu siler + artık role_permissions / bi_rapor_sablonlari satırlarını temizler. */
    function erp_faz234_temizle(PDO $pdo): array
    {
        $sonuc = [];
        $driver = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'mysql') {
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        }
        try {
            foreach (erp_faz234_tablolari() as $t) {
                if (!mig_table_exists($pdo, $t)) continue;
                try {
                    $pdo->exec("DROP TABLE IF EXISTS `$t`");
                    $sonuc[] = ['tablo' => $t, 'durum' => 'silindi', 'mesaj' => 'Tablo ve verileri silindi.'];
                } catch (Throwable $e) {
                    $sonuc[] = ['tablo' => $t, 'durum' => 'hata', 'mesaj' => $e->getMessage()];
                }
            }
        } finally {
            if ($driver === 'mysql') {
                $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
            }
        }
        // Artık rol izinlerini temizle
        if (mig_table_exists($pdo, 'role_permissions')) {
            try {
                $st = $pdo->prepare(
                    "DELETE FROM `role_permissions` WHERE `permission` LIKE 'muhasebe.erp_operasyon.%' "
                    . "OR `permission` LIKE 'muhasebe.erp_yonetim.%' "
                    . "OR `permission` LIKE 'muhasebe.erp_planlama.%' "
                    . "OR `permission` IN ('muhasebe.wms_stok_yonetim.read','muhasebe.yukleme_v2.read','muhasebe.satinalma_yonetim.read','muhasebe.uretim_bom.read','muhasebe.onay_merkezi.read','muhasebe.banka_yonetim.read','muhasebe.ik_bordro.read','muhasebe.crm_yonetim.read','muhasebe.sabit_kiymet.read','muhasebe.finans_planlama.read')"
                );
                $st->execute();
                $n = $st->rowCount();
                if ($n > 0) $sonuc[] = ['tablo' => 'role_permissions', 'durum' => 'silindi', 'mesaj' => "$n artık rol izni temizlendi."];
            } catch (Throwable $e) {
                $sonuc[] = ['tablo' => 'role_permissions', 'durum' => 'hata', 'mesaj' => $e->getMessage()];
            }
        }
        // Kaldırılan veri kaynaklarına bağlı BI şablon/zamanlama satırlarını temizle
        if (mig_table_exists($pdo, 'bi_rapor_sablonlari')) {
            try {
                $eskiKaynaklar = "'wms_lotlar','yukleme_v2','satinalma','uretim','onay_talepleri','banka_ekstreler','ik_bordro','crm_firsatlar','sabit_kiymetler','butce_sapma'";
                if (mig_table_exists($pdo, 'bi_rapor_zamanlama')) {
                    $pdo->exec("DELETE FROM `bi_rapor_zamanlama` WHERE `sablon_id` IN (SELECT `id` FROM `bi_rapor_sablonlari` WHERE `veri_kaynagi` IN ($eskiKaynaklar))");
                }
                $n = (int)$pdo->exec("DELETE FROM `bi_rapor_sablonlari` WHERE `veri_kaynagi` IN ($eskiKaynaklar)");
                if ($n > 0) $sonuc[] = ['tablo' => 'bi_rapor_sablonlari', 'durum' => 'silindi', 'mesaj' => "$n artık BI şablonu temizlendi."];
            } catch (Throwable $e) {
                $sonuc[] = ['tablo' => 'bi_rapor_sablonlari', 'durum' => 'hata', 'mesaj' => $e->getMessage()];
            }
        }
        if ($sonuc === []) {
            $sonuc[] = ['tablo' => 'tümü', 'durum' => 'temiz', 'mesaj' => 'Silinecek ERP Faz 2/3/4 tablosu veya artık kayıt bulunmadı.'];
        }
        return $sonuc;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'pdks') {
    csrf_check($_POST['csrf'] ?? null);
    $pdks_ran     = true;
    $pdks_results = pdks_migrate($pdo);
    foreach ($pdks_results as $pr) {
        if ($pr['durum'] === 'olusturuldu') {
            audit_log_event('migrate', 'pdks', null, null,
                ['operation' => 'create_table', 'table' => $pr['tablo']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'pdks_gunluk') {
    csrf_check($_POST['csrf'] ?? null);
    $pdks_gunluk_ran     = true;
    $pdks_gunluk_results = pdks_gunluk_migrate($pdo);
    foreach ($pdks_gunluk_results as $pr) {
        if ($pr['durum'] === 'olusturuldu') {
            audit_log_event('migrate', 'pdks_gunluk', null, null,
                ['operation' => 'create_table', 'table' => $pr['tablo']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'pdks_hakedis') {
    csrf_check($_POST['csrf'] ?? null);
    $pdks_hakedis_ran     = true;
    $pdks_hakedis_results = pdks_hakedis_migrate($pdo);
    foreach ($pdks_hakedis_results as $pr) {
        if ($pr['durum'] === 'olusturuldu') {
            audit_log_event('migrate', 'pdks_hakedis', null, null,
                ['operation' => 'create_table', 'table' => $pr['tablo']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'pdks_cari') {
    csrf_check($_POST['csrf'] ?? null);
    $pdks_cari_ran     = true;
    $pdks_cari_results = pdks_cari_migrate($pdo);
    foreach ($pdks_cari_results as $pr) {
        if ($pr['durum'] === 'olusturuldu') {
            audit_log_event('migrate', 'pdks_cari', null, null,
                ['operation' => 'create_table', 'table' => $pr['tablo']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'pdks_gunluk_faz8a') {
    csrf_check($_POST['csrf'] ?? null);
    $pdks_faz8a_ran     = true;
    $pdks_faz8a_results = pdks_gunluk_faz8a_migrate($pdo);
    foreach ($pdks_faz8a_results as $pr) {
        if (in_array($pr['durum'], ['olusturuldu', 'guncellendi', 'kaldirildi', 'calisti'], true)) {
            audit_log_event('migrate', 'pdks_gunluk_faz8a', null, null,
                ['operation' => $pr['adim'], 'durum' => $pr['durum'], 'mesaj' => $pr['mesaj']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'pdks_faz8b') {
    csrf_check($_POST['csrf'] ?? null);
    $pdks_faz8b_ran     = true;
    $pdks_faz8b_results = pdks_faz8b_migrate($pdo);
    foreach ($pdks_faz8b_results as $pr) {
        if (($pr['durum'] ?? '') === 'eklendi') {
            audit_log_event('migrate', 'pdks_faz8b', null, null, $pr);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'pdks_gunluk_faz8j') {
    csrf_check($_POST['csrf'] ?? null); $pdks_faz8j_ran = true; $pdks_faz8j_results = pdks_faz8j_migrate($pdo);
    foreach ($pdks_faz8j_results as $pr) audit_log_event('migrate','pdks_gunluk_faz8j',null,null,['operation'=>$pr['adim'],'durum'=>$pr['durum']]);
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'pdks_faz9d') {
    csrf_check($_POST['csrf'] ?? null);
    $pdks_faz9d_ran     = true;
    $pdks_faz9d_results = pdks_faz9d_migrate($pdo);
    foreach ($pdks_faz9d_results as $pr) {
        if ($pr['durum'] === 'olusturuldu') {
            audit_log_event('migrate', 'pdks_faz9d', null, null,
                ['operation' => 'create_table', 'table' => $pr['tablo']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'pdks_cavus_ucret') {
    csrf_check($_POST['csrf'] ?? null);
    $pdks_cavus_ucret_ran     = true;
    $pdks_cavus_ucret_results = pdks_faz8b_cavus_ucret_migrate($pdo);
    foreach ($pdks_cavus_ucret_results as $pr) {
        if ($pr['durum'] === 'olusturuldu') {
            audit_log_event('migrate', 'pdks_cavus_ucret', null, null,
                ['operation' => 'create_table', 'table' => $pr['tablo']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'pdks_servis') {
    csrf_check($_POST['csrf'] ?? null);
    $pdks_servis_ran     = true;
    $pdks_servis_results = pdks_servis_migrate($pdo);
    foreach ($pdks_servis_results as $pr) {
        if ($pr['durum'] === 'olusturuldu') {
            audit_log_event('migrate', 'pdks_servis', null, null,
                ['operation' => 'create_table', 'table' => $pr['tablo']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'pdks_servis_odeme') {
    csrf_check($_POST['csrf'] ?? null);
    $pdks_sodeme_ran     = true;
    $pdks_sodeme_results = pdks_servis_odeme_migrate($pdo);
    foreach ($pdks_sodeme_results as $pr) {
        if ($pr['durum'] === 'olusturuldu') {
            audit_log_event('migrate', 'pdks_servis_odeme', null, null,
                ['operation' => 'create_table', 'table' => $pr['tablo']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'pdks_saat') {
    csrf_check($_POST['csrf'] ?? null);
    $pdks_saat_ran     = true;
    $pdks_saat_results = pdks_faz8b_saat_kolonlari_migrate($pdo);
    foreach ($pdks_saat_results as $pr) {
        if ($pr['durum'] === 'eklendi') {
            audit_log_event('migrate', 'pdks_saat', null, null,
                ['operation' => 'add_column', 'column' => $pr['adim']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'pdks_cift') {
    csrf_check($_POST['csrf'] ?? null);
    $pdks_cift_ran     = true;
    $pdks_cift_results = pdks_cift_kolon_migrate($pdo);
    foreach ($pdks_cift_results as $pr) {
        if ($pr['durum'] === 'eklendi') {
            audit_log_event('migrate', 'pdks_cift', null, null,
                ['operation' => 'add_column', 'column' => $pr['adim']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'uretim') {
    csrf_check($_POST['csrf'] ?? null);
    $uretim_ran     = true;
    $uretim_results = uretim_migrate($pdo);
    foreach ($uretim_results as $ur) {
        if ($ur['durum'] === 'olusturuldu') {
            audit_log_event('migrate', 'uretim', null, null, ['operation' => 'create_table', 'table' => $ur['adim']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'pdks_yevmiye') {
    csrf_check($_POST['csrf'] ?? null);
    $pdks_yevmiye_ran     = true;
    $pdks_yevmiye_results = pdks_yevmiye_kolon_migrate($pdo);
    foreach ($pdks_yevmiye_results as $pr) {
        if ($pr['durum'] === 'eklendi') {
            audit_log_event('migrate', 'pdks_yevmiye', null, null,
                ['operation' => 'add_column', 'column' => $pr['adim']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'pdks_kart_tanim') {
    csrf_check($_POST['csrf'] ?? null);
    $pdks_kart_tanim_ran     = true;
    $pdks_kart_tanim_results = pdks_gunluk_kart_tanim_migrate($pdo);
    foreach ($pdks_kart_tanim_results as $pr) {
        if ($pr['durum'] === 'olusturuldu') {
            audit_log_event('migrate', 'pdks_kart_tanim', null, null,
                ['operation' => 'create_table', 'table' => $pr['tablo']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'pdks_ters') {
    csrf_check($_POST['csrf'] ?? null);
    $pdks_ters_ran     = true;
    $pdks_ters_results = pdks_ters_migrate($pdo);
    foreach ($pdks_ters_results as $ptr) {
        if ($ptr['durum'] === 'olusturuldu') {
            audit_log_event('migrate', 'pdks_ters', null, null,
                ['operation' => 'create_table', 'table' => $ptr['tablo']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'mail') {
    csrf_check($_POST['csrf'] ?? null);
    $mail_ran     = true;
    $mail_results = mail_migrate($pdo);
    foreach ($mail_results as $mr) {
        if ($mr['durum'] === 'olusturuldu') {
            audit_log_event('migrate', 'mail', null, null,
                ['operation' => 'create_table', 'table' => $mr['tablo']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'mail_v2') {
    csrf_check($_POST['csrf'] ?? null);
    $mail_v2_ran     = true;
    $mail_v2_results = mail_v2_migrate($pdo);
    $mail_v2_islem   = static function (string $ad): string {
        if (str_contains($ad, '#')) return 'add_index';
        return str_contains($ad, '.') ? 'add_column' : 'create_table';
    };
    foreach ($mail_v2_results as $mvr) {
        if ($mvr['durum'] === 'olusturuldu' || $mvr['durum'] === 'guncellendi') {
            audit_log_event('migrate', 'mail_v2', null, null,
                ['operation' => $mail_v2_islem($mvr['tablo']), 'table' => $mvr['tablo']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'siparis') {
    csrf_check($_POST['csrf'] ?? null);
    $siparis_ran     = true;
    $siparis_results = siparis_migrate($pdo);
    foreach ($siparis_results as $sr) {
        if ($sr['durum'] === 'olusturuldu') {
            audit_log_event('migrate', 'siparis', null, null,
                ['operation' => 'create_table', 'table' => $sr['tablo']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'siparis_sofor') {
    csrf_check($_POST['csrf'] ?? null);
    $siparis_sofor_ran     = true;
    $siparis_sofor_results = siparis_sofor_migrate($pdo);
    foreach ($siparis_sofor_results as $sr) {
        if ($sr['durum'] === 'eklendi') {
            audit_log_event('migrate', 'siparis', null, null,
                ['operation' => 'add_column', 'column' => $sr['adim']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'beyansiz_yukleme') {
    csrf_check($_POST['csrf'] ?? null);
    $bsz_ran     = true;
    $bsz_results = beyansiz_yukleme_migrate($pdo);
    foreach ($bsz_results as $sr) {
        if ($sr['durum'] === 'olusturuldu') {
            audit_log_event('migrate', 'beyansiz_yukleme', null, null, ['operation' => 'create_table', 'table' => $sr['tablo']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'beyan_kalem') {
    csrf_check($_POST['csrf'] ?? null);
    $bkal_ran     = true;
    $bkal_results = beyan_kalem_migrate($pdo);
    foreach ($bkal_results as $sr) {
        if ($sr['durum'] === 'olusturuldu') {
            audit_log_event('migrate', 'beyan_kalem', null, null, ['operation' => 'create_table', 'table' => $sr['tablo']]);
        } elseif ($sr['durum'] === 'eklendi') {
            audit_log_event('migrate', 'beyan_kalem', null, null, ['operation' => 'add_column', 'column' => $sr['tablo']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'urun_siparis') {
    csrf_check($_POST['csrf'] ?? null);
    $usip_ran     = true;
    $usip_results = usip_migrate($pdo);
    foreach ($usip_results as $sr) {
        if ($sr['durum'] === 'olusturuldu') {
            audit_log_event('migrate', 'urun_siparis', null, null, ['operation' => 'create_table', 'table' => $sr['tablo']]);
        } elseif ($sr['durum'] === 'eklendi') {
            audit_log_event('migrate', 'urun_siparis', null, null, ['operation' => 'add_column', 'column' => $sr['tablo']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'frugro') {
    csrf_check($_POST['csrf'] ?? null);
    $frg_ran     = true;
    $frg_results = frg_migrate($pdo);
    foreach ($frg_results as $sr) {
        if ($sr['durum'] === 'olusturuldu') {
            audit_log_event('migrate', 'frugro', null, null, ['operation' => 'create_table', 'table' => $sr['tablo']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'depo') {
    // v574 Depolar: adım = tablolar | gecis | geri_al | aktar. Hiçbir adım veri satırı SİLMEZ.
    csrf_check($_POST['csrf'] ?? null);
    $depo_ran = true;
    $adim = (string)($_POST['adim'] ?? '');
    if ($adim === 'tablolar') {
        foreach (depo_migrate($pdo) as $sr) {
            $depo_mesaj[] = $sr['tablo'] . ': ' . $sr['durum'] . ' — ' . $sr['mesaj'];
            if ($sr['durum'] === 'olusturuldu') audit_log_event('migrate', 'depolar', null, null, ['operation' => 'create_table', 'table' => $sr['tablo']]);
        }
    } elseif ($adim === 'gecis') {
        if (empty($_POST['onay'])) { $depo_mesaj[] = '✗ Onay kutusu işaretlenmeden geçiş yapılmaz.'; }
        else { $r = depo_gecis_uygula($pdo); $depo_mesaj[] = ($r['ok'] ? '✓ ' : '✗ ') . $r['mesaj']; }
    } elseif ($adim === 'geri_al') {
        $depo_mesaj[] = depo_gecis_geri_al($pdo) ? '✓ Geçiş geri alındı (eski depo davranışı döndü; veri ve eski ad defteri aynen duruyor).' : '✗ Geri alınamadı.';
    } elseif ($adim === 'aktar') {
        // v575: çoklu eski ad (eski_ad[]) + seçili tablolar; hiç tablo işaretlenmediyse HİÇBİR tablo (null = hepsi DEĞİL — açık seçim şart)
        $r = depo_eski_veriyi_aktar($pdo, array_map('strval', (array)($_POST['eski_ad'] ?? [])), (int)($_POST['yeni_depo'] ?? 0), array_map('strval', (array)($_POST['tablolar'] ?? [])));
        $depo_mesaj[] = ($r['ok'] ? '✓ ' : '✗ ') . $r['mesaj'];
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'cari') {
    csrf_check($_POST['csrf'] ?? null);
    $cari_ran     = true;
    $cari_results = cari_migrate($pdo);
    foreach ($cari_results as $sr) {
        if ($sr['durum'] === 'olusturuldu') {
            audit_log_event('migrate', 'cari', null, null, ['operation' => 'create_table', 'table' => $sr['tablo']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'cari_ek') {
    csrf_check($_POST['csrf'] ?? null);
    $cari_ek_ran     = true;
    $cari_ek_results = cari_ek_migrate($pdo);
    foreach ($cari_ek_results as $sr) {
        if (in_array($sr['durum'], ['eklendi', 'kaldirildi'], true)) {
            audit_log_event('migrate', 'cari', null, null, ['operation' => 'cari_ek', 'step' => $sr['adim']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'cari_sebo_ek') {
    csrf_check($_POST['csrf'] ?? null);
    $cari_sebo_ek_ran     = true;
    $cari_sebo_ek_results = cari_sebo_ek_migrate($pdo);
    foreach ($cari_sebo_ek_results as $sr) {
        if (in_array($sr['durum'], ['olusturuldu', 'eklendi'], true)) {
            audit_log_event('migrate', 'cari', null, null, ['operation' => 'cari_sebo_ek', 'step' => $sr['adim']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'kasa_fis_ek') {
    csrf_check($_POST['csrf'] ?? null);
    $kasa_fis_ek_ran     = true;
    $kasa_fis_ek_results = kf_ek_migrate($pdo);
    foreach ($kasa_fis_ek_results as $sr) {
        if ($sr['durum'] === 'olusturuldu') {
            audit_log_event('migrate', 'kasa', null, null, ['operation' => 'kasa_fis_ek', 'step' => $sr['adim']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'logo_aktarim') {
    csrf_check($_POST['csrf'] ?? null);
    $logo_ran     = true;
    $logo_results = logo_aktarim_migrate($pdo);
    foreach ($logo_results as $sr) {
        if ($sr['durum'] === 'olusturuldu') {
            audit_log_event('migrate', 'logo_aktarim', null, null, ['operation' => 'create_table', 'table' => $sr['tablo']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'sebo_kopru') {
    csrf_check($_POST['csrf'] ?? null);
    $sebo_ran     = true;
    $sebo_results = sebo_kopru_migrate($pdo);
    foreach ($sebo_results as $sr) {
        if ($sr['durum'] === 'olusturuldu') {
            audit_log_event('migrate', 'sebo_kopru', null, null, ['operation' => 'create_table', 'table' => $sr['tablo']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'sebo_palet_esleme') {
    csrf_check($_POST['csrf'] ?? null);
    $spe_ran     = true;
    $spe_results = sebo_pe_migrate($pdo);
    foreach ($spe_results as $sr) {
        if ($sr['durum'] === 'olusturuldu') {
            audit_log_event('migrate', 'sebo_palet_esleme', null, null, ['operation' => 'create_table', 'table' => $sr['tablo']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'kullanici_tercih') {
    csrf_check($_POST['csrf'] ?? null);
    $kt_ran     = true;
    $kt_results = kt_migrate($pdo);
    foreach ($kt_results as $sr) {
        if ($sr['durum'] === 'olusturuldu') {
            audit_log_event('migrate', 'kullanici_tercih', null, null, ['operation' => 'create_table', 'table' => $sr['tablo']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'ajanda') {
    csrf_check($_POST['csrf'] ?? null);
    $aj_ran     = true;
    $aj_results = ajanda_migrate($pdo);
    foreach ($aj_results as $sr) {
        if ($sr['durum'] === 'olusturuldu') {
            audit_log_event('migrate', 'ajanda', null, null, ['operation' => 'create_table', 'table' => $sr['tablo']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'palet_fisleri') {
    csrf_check($_POST['csrf'] ?? null);
    $pf_ran     = true;
    $pf_results = palet_fisleri_migrate($pdo);
    foreach ($pf_results as $sr) {
        if ($sr['durum'] === 'olusturuldu') {
            audit_log_event('migrate', 'palet_fisleri', null, null, ['operation' => 'add_column', 'target' => $sr['tablo']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'yukleme_stok_sarf') {
    csrf_check($_POST['csrf'] ?? null);
    $ys_ran     = true;
    $ys_results = yukleme_stok_sarf_migrate($pdo);
    foreach ($ys_results as $sr) {
        if ($sr['durum'] === 'olusturuldu') {
            audit_log_event('migrate', 'yukleme_stok_sarf', null, null, ['operation' => 'add_column', 'target' => $sr['tablo']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'kantar_alanlari') {
    csrf_check($_POST['csrf'] ?? null);
    $kal_ran     = true;
    $kal_results = kantar_alanlari_migrate($pdo);
    foreach ($kal_results as $sr) {
        if ($sr['durum'] === 'olusturuldu') {
            audit_log_event('migrate', 'kantar_alanlari', null, null, ['operation' => 'add_column', 'target' => $sr['tablo']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'stok') {
    csrf_check($_POST['csrf'] ?? null);
    $stok_ran     = true;
    $stok_results = stok_migrate($pdo);
    foreach ($stok_results as $sr) {
        if ($sr['durum'] === 'olusturuldu') {
            audit_log_event('migrate', 'stok', null, null, ['operation' => 'create_table', 'table' => $sr['tablo']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'stok_ek') {
    csrf_check($_POST['csrf'] ?? null);
    $stok_ek_ran     = true;
    $stok_ek_results = stok_ek_migrate($pdo);
    foreach ($stok_ek_results as $sr) {
        if (in_array($sr['durum'], ['eklendi', 'kaldirildi'], true)) {
            audit_log_event('migrate', 'stok', null, null, ['operation' => $sr['durum'] === 'kaldirildi' ? 'drop_column' : 'stok_ek', 'target' => $sr['adim']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'stok_ihracat') {
    csrf_check($_POST['csrf'] ?? null);
    $stok_ihracat_ran     = true;
    $stok_ihracat_results = stok_ihracat_migrate($pdo);
    foreach ($stok_ihracat_results as $sr) {
        if ($sr['durum'] === 'eklendi') {
            audit_log_event('migrate', 'stok', null, null, ['operation' => 'stok_ihracat', 'target' => $sr['adim']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'stok_giris_sebo') {
    csrf_check($_POST['csrf'] ?? null);
    $stok_sebo_ran     = true;
    $stok_sebo_results = stok_giris_sebo_migrate($pdo);
    foreach ($stok_sebo_results as $sr) {
        if ($sr['durum'] === 'eklendi') {
            audit_log_event('migrate', 'stok', null, null, ['operation' => 'stok_giris_sebo', 'target' => $sr['adim']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'fatura') {
    csrf_check($_POST['csrf'] ?? null);
    $fatura_ran     = true;
    $fatura_results = fatura_migrate($pdo);
    foreach ($fatura_results as $sr) {
        if ($sr['durum'] === 'olusturuldu') {
            audit_log_event('migrate', 'fatura', null, null, ['operation' => 'create_table', 'table' => $sr['tablo']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'kasa') {
    csrf_check($_POST['csrf'] ?? null);
    $kasa_ran     = true;
    $kasa_results = kasa_migrate($pdo);
    foreach ($kasa_results as $sr) {
        if ($sr['durum'] === 'olusturuldu') {
            audit_log_event('migrate', 'kasa', null, null, ['operation' => 'create_table', 'table' => $sr['tablo']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'doviz') {
    csrf_check($_POST['csrf'] ?? null);
    $doviz_ran     = true;
    $doviz_results = doviz_migrate($pdo);
    foreach ($doviz_results as $sr) {
        if ($sr['durum'] === 'olusturuldu') {
            audit_log_event('migrate', 'doviz', null, null, ['operation' => 'create_table', 'table' => $sr['tablo']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'ceksenet') {
    csrf_check($_POST['csrf'] ?? null);
    $ceksenet_ran     = true;
    $ceksenet_results = ceksenet_migrate($pdo);
    foreach ($ceksenet_results as $sr) {
        if ($sr['durum'] === 'olusturuldu') {
            audit_log_event('migrate', 'ceksenet', null, null, ['operation' => 'create_table', 'table' => $sr['tablo']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'puantaj_isaret') {
    csrf_check($_POST['csrf'] ?? null);
    $pi_ran     = true;
    $pi_results = pi_migrate($pdo);
    foreach ($pi_results as $sr) {
        if ($sr['durum'] === 'olusturuldu') {
            audit_log_event('migrate', 'puantaj_isaret', null, null, ['operation' => 'create_table', 'table' => $sr['tablo']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'puantaj_giris') {
    csrf_check($_POST['csrf'] ?? null);
    $pg_ran     = true;
    $pg_results = pg_migrate($pdo);
    foreach ($pg_results as $sr) {
        if ($sr['durum'] === 'olusturuldu') {
            audit_log_event('migrate', 'puantaj_giris', null, null, ['operation' => strpos($sr['tablo'], '.') !== false ? 'add_column' : 'create_table', 'table' => $sr['tablo']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'siparis_odeme') {
    csrf_check($_POST['csrf'] ?? null);
    $siparis_od_ran     = true;
    $siparis_od_results = siparis_odeme_migrate($pdo);
    foreach ($siparis_od_results as $sr) {
        if ($sr['durum'] === 'olusturuldu') {
            audit_log_event('migrate', 'siparis', null, null, ['operation' => 'create_table', 'table' => $sr['tablo']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'siparis_yurtici_gumruk') {
    csrf_check($_POST['csrf'] ?? null);
    $siparis_yig_ran     = true;
    $siparis_yig_results = siparis_yurtici_gumruk_migrate($pdo);
    foreach ($siparis_yig_results as $sr) {
        if ($sr['durum'] === 'eklendi') {
            audit_log_event('migrate', 'siparis', null, null,
                ['operation' => 'add_column', 'column' => $sr['adim']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'siparis_evrak_gecis') {
    csrf_check($_POST['csrf'] ?? null);
    $siparis_eg_ran    = true;
    $siparis_eg_result = siparis_evrak_gecis_uygula($pdo, (int)$auth_user['id']);   // olay + tek özet audit kendi içinde
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'pdks_cavus_b') {
    csrf_check($_POST['csrf'] ?? null);
    $pdks_cavus_b_ran     = true;
    $pdks_cavus_b_results = pdks_faz8b_cavus_ucret_b_migrate($pdo);
    foreach ($pdks_cavus_b_results as $pr) {
        if ($pr['durum'] === 'olusturuldu') {
            audit_log_event('migrate', 'pdks_cavus_b', null, null,
                ['operation' => 'create_table', 'table' => $pr['tablo']]);
        } elseif ($pr['durum'] === 'eklendi') {
            audit_log_event('migrate', 'pdks_cavus_b', null, null,
                ['operation' => 'add_column', 'column' => $pr['tablo']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'cekirdek_sema') {
    csrf_check($_POST['csrf'] ?? null);
    $cekirdek_ran     = true;
    $cekirdek_results = cekirdek_sema_calistir($pdo);
    audit_log_event('migrate', 'cekirdek_sema', null, null, [
        'operation' => 'cekirdek_sema', 'adim_sayisi' => count($cekirdek_results),
    ]);
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'kantar_fisno_uniq') {
    csrf_check($_POST['csrf'] ?? null);
    $kf_uniq_ran    = true;
    $kf_uniq_result = kantar_fisno_uniq_migrate($pdo);
    if (($kf_uniq_result['durum'] ?? '') === 'olusturuldu') {
        audit_log_event('migrate', 'kantar', null, null, [
            'operation' => 'add_unique_index', 'table' => 'kantar_fisleri', 'index' => 'uq_kf_fis_no',
        ]);
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'perf_indeksler') {
    csrf_check($_POST['csrf'] ?? null);
    $perf_idx_ran     = true;
    $perf_idx_results = cekirdek_perf_indeksler_migrate($pdo);
    $eklenen = array_values(array_map(static fn(array $r): string => (string)$r['adim'], array_filter($perf_idx_results, static fn(array $r): bool => ($r['durum'] ?? '') === 'olusturuldu')));
    if ($eklenen !== []) {
        audit_log_event('migrate', 'perf_indeksler', null, null, [
            'operation' => 'add_composite_indexes', 'indexes' => $eklenen,
        ]);
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'genel_muhasebe') {
    csrf_check($_POST['csrf'] ?? null);
    $muh_ran     = true;
    $muh_results = muhasebe_migrate($pdo);
    foreach ($muh_results as $sr) {
        if ($sr['durum'] === 'olusturuldu') {
            audit_log_event('migrate', 'genel_muhasebe', null, null, ['operation' => 'create_table', 'table' => $sr['tablo']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'edonusum') {
    csrf_check($_POST['csrf'] ?? null);
    $edonusum_ran     = true;
    $edonusum_results = edonusum_migrate($pdo);
    foreach ($edonusum_results as $sr) {
        if ($sr['durum'] === 'olusturuldu') {
            audit_log_event('migrate', 'edonusum', null, null, ['operation' => 'create_table', 'table' => $sr['tablo']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'erp_mutabakat') {
    csrf_check($_POST['csrf'] ?? null);
    $erp_mut_ran     = true;
    $erp_mut_results = erp_mutabakat_migrate($pdo);
    foreach ($erp_mut_results as $sr) {
        if ($sr['durum'] === 'olusturuldu') {
            audit_log_event('migrate', 'erp_mutabakat', null, null, ['operation' => 'create_table', 'table' => $sr['tablo']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'whatsapp') {
    csrf_check($_POST['csrf'] ?? null);
    $wa_ran     = true;
    $wa_results = whatsapp_migrate($pdo);
    foreach ($wa_results as $sr) {
        if ($sr['durum'] === 'olusturuldu') {
            audit_log_event('migrate', 'whatsapp', null, null, ['operation' => 'create_table', 'table' => $sr['tablo']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'erp_faz234_temizle') {
    csrf_check($_POST['csrf'] ?? null);
    $erp_temizle_ran     = true;
    $erp_temizle_results = erp_faz234_temizle($pdo);
    foreach ($erp_temizle_results as $sr) {
        if ($sr['durum'] === 'silindi') {
            audit_log_event('migrate', 'erp_faz234_temizle', null, null, ['operation' => 'drop_table', 'table' => $sr['tablo']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'operasyon_tanim') {
    csrf_check($_POST['csrf'] ?? null);
    $op_tanim_ran     = true;
    $op_tanim_results = op_tanim_migrate($pdo);
    foreach ($op_tanim_results as $sr) {
        if ($sr['durum'] === 'olusturuldu') {
            audit_log_event('migrate', 'operasyon_tanim', null, null, ['operation' => 'create_table', 'table' => $sr['tablo']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'invoice') {
    csrf_check($_POST['csrf'] ?? null);
    $invoice_ran     = true;
    $invoice_results = invoice_migrate($pdo);
    foreach ($invoice_results as $sr) {
        if ($sr['durum'] === 'olusturuldu') {
            audit_log_event('migrate', 'invoice', null, null, ['operation' => 'create_table', 'table' => $sr['tablo']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'sabit_buyuk_harf') {
    csrf_check($_POST['csrf'] ?? null);
    $sabit_bh_ran     = true;
    $sabit_bh_results = buyuk_harf_sabit_guncelle($pdo);
    $guncellenen = array_values(array_filter($sabit_bh_results, static fn(array $r): bool => $r['durum'] === 'guncellendi'));
    if ($guncellenen !== []) {
        audit_log_event('migrate', 'sabit_buyuk_harf', null, null, ['guncellenen_grup' => count($guncellenen)]);
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'bi_raporlama') {
    csrf_check($_POST['csrf'] ?? null);
    $bi_ran     = true;
    $bi_results = bi_rapor_migrate($pdo);
    foreach ($bi_results as $sr) {
        if ($sr['durum'] === 'olusturuldu') {
            audit_log_event('migrate', 'bi_raporlama', null, null, ['operation' => 'create_table', 'table' => $sr['tablo']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'wa_dinleyici') {
    csrf_check($_POST['csrf'] ?? null);
    $wa_dinleyici_ran     = true;
    $wa_dinleyici_results = wa_dinleyici_migrate($pdo);
    foreach ($wa_dinleyici_results as $sr) {
        if ($sr['durum'] === 'olusturuldu') {
            audit_log_event('migrate', 'wa_dinleyici', null, null, ['operation' => 'create_table', 'table' => $sr['tablo']]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ne'] ?? '') === 'isci_takip') {
    csrf_check($_POST['csrf'] ?? null);
    $isci_takip_ran     = true;
    $isci_takip_results = isci_takip_migrate($pdo);
    foreach ($isci_takip_results as $sr) {
        if ($sr['durum'] === 'olusturuldu' || $sr['durum'] === 'guncellendi') {
            audit_log_event('migrate', 'isci_takip', null, null, [
                'operation' => $sr['durum'] === 'olusturuldu' ? 'create_table' : 'alter_table',
                'table'     => $sr['tablo'],
            ]);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check($_POST['csrf'] ?? null);
    $ran = true;
    foreach ($migrations as [$tbl, $col, $sql]) {
        if (!mig_table_exists($pdo, $tbl)) {
            $results[] = ['tbl' => $tbl, 'col' => $col, 'status' => 'skip', 'msg' => 'Tablo yok — atlandı.', 'sql' => $sql];
            continue;
        }
        if (mig_col_exists($pdo, $tbl, $col)) {
            $results[] = ['tbl' => $tbl, 'col' => $col, 'status' => 'exists', 'msg' => 'Kolon zaten var.', 'sql' => $sql];
            continue;
        }
        try {
            $pdo->exec($sql);
            $ok = mig_col_exists($pdo, $tbl, $col);
            $results[] = ['tbl' => $tbl, 'col' => $col,
                'status' => $ok ? 'added' : 'fail',
                'msg' => $ok ? 'Kolon eklendi.' : 'ALTER çalıştı ama kolon görünmüyor.',
                'sql' => $sql];
        } catch (PDOException $e) {
            $results[] = ['tbl' => $tbl, 'col' => $col, 'status' => 'fail',
                'msg' => $e->getMessage(), 'sql' => $sql];
        }
    }
}

// Mevcut durum tablosu (her zaman göster)
$status = [];
foreach ($migrations as [$tbl, $col, $sql]) {
    $exists = mig_table_exists($pdo, $tbl) && mig_col_exists($pdo, $tbl, $col);
    $status[] = ['tbl' => $tbl, 'col' => $col, 'exists' => $exists, 'sql' => $sql];
}

// ── Panel görünümü: hazır (hepsi ✓, hiç ✗ yok) kartlar kapalı tek satıra iner; eksik olan açık kalır ──
// Kartların KENDİ çıktısı karar verir (her kart eksikse ✗, tamsa ✓ basar) — kartlara ayrı "hazır mı" mantığı eklenmez.
// POST sonrası (bir migrasyon çalıştırıldıktan sonra) hiçbir kart kapatılmaz: "Son çalıştırma sonucu" satırları görünür kalsın.
// Hiçbir kart/POST dalı KALDIRILMADI: ayrı bir veritabanında (ör. test sitesi) eksik kalan şema yine buradan kurulur.
if (!function_exists('mg_durum')) {
    /** Kart sayacı (sayfa betiği test harness'inde iki kez include edilebilir → durum global değil, static). */
    function &mg_durum(bool $sifirla = false): array
    {
        static $d = ['toplam' => 0, 'hazir' => 0, 'id' => ''];
        if ($sifirla) $d = ['toplam' => 0, 'hazir' => 0, 'id' => ''];
        return $d;
    }
    function mg_kart_ac(string $id = ''): void
    {
        $d = &mg_durum();
        $d['id'] = $id;
        ob_start();
    }
    function mg_kart_kapat(): void
    {
        $d = &mg_durum();
        $html = (string)ob_get_clean();
        $baslik = '';
        if (preg_match('#<h2[^>]*>(.*?)</h2>#s', $html, $m)) {
            $baslik = $m[1];
            $html = (string)preg_replace('#<h2[^>]*>.*?</h2>#s', '', $html, 1);
        }
        $post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
        $hazir = str_contains($html, '✓') && !str_contains($html, '✗');
        $d['toplam']++;
        if ($hazir) $d['hazir']++;
        $id = (string)$d['id'];
        // v689 (sahip isteği): bu istekte çalıştırılıp hazır olan kart "Hazır Olmayanlar" sekmesinde KALIR (data-yeni);
        // kullanıcı sekme değiştirmeden sıradaki eksik kartla devam eder. Sonraki açılışta normal "Hazır Olanlar"a geçer.
        $yeni = $post && $hazir && str_contains($html, 'Son çalıştırma sonucu');
        echo '<details class="card mg-kart ' . ($hazir ? 'mg-hazir' : 'mg-eksik') . '"' . ($id !== '' ? ' id="' . h($id) . '"' : '')
            . ($hazir && !$post ? '' : ' open') . ' style="margin:16px 0;padding:0;" data-durum="' . ($hazir ? 'hazir' : 'eksik') . '"'
            . ($yeni ? ' data-yeni="1"' : '') . '>'
            . '<summary class="mg-ozet"><span class="mg-baslik">' . $baslik . '</span>'
            . '<span class="mg-rozet ' . ($hazir ? 'mg-rozet-ok' : 'mg-rozet-eksik') . '">' . ($hazir ? '✓ Hazır' : '✗ Eksik') . '</span></summary>'
            . '<div class="mg-govde">' . $html . '</div></details>';
    }
}
mg_durum(true);

render_header('Şema Migrasyon');
ob_start();   // panel gövdesi: kart sayacı özet satırına en sonda işlenir
?>
<div class="container mg-panel" id="mgPanel" data-sekme="<!--MG-SEKME-->">
  <h1 style="margin:16px 0 8px;">Şema Migrasyon Paneli</h1>
  <p style="color:#555;max-width:760px;">
    Eksik veritabanı kolonlarını ekler. Auto-migration sunucuda
    çalışmadıysa (web DB kullanıcısının <b>ALTER</b> yetkisi yoksa) bu
    sayfa size tam hata mesajını gösterir; o durumda aşağıdaki SQL'i
    phpMyAdmin'den çalıştırın.
  </p>

  <!--MG-OZET-->

  <?php if ($ran): ?>
    <div class="card" style="margin:16px 0;padding:16px;">
      <h2 style="margin-top:0;">Çalıştırma Sonucu</h2>
      <div class="table-wrap">
        <table class="table">
          <thead><tr><th>Tablo</th><th>Kolon</th><th>Durum</th><th>Mesaj</th></tr></thead>
          <tbody>
          <?php foreach ($results as $r):
            $color = ['added'=>'#1f9d55','exists'=>'#555','skip'=>'#888','fail'=>'#c0392b'][$r['status']] ?? '#333';
            $label = ['added'=>'✓ Eklendi','exists'=>'• Zaten var','skip'=>'– Atlandı','fail'=>'✗ HATA'][$r['status']] ?? $r['status'];
          ?>
            <tr>
              <td><?= h($r['tbl']) ?></td>
              <td><b><?= h($r['col']) ?></b></td>
              <td style="color:<?= $color ?>;font-weight:600;"><?= h($label) ?></td>
              <td style="color:<?= $r['status']==='fail' ? '#c0392b' : '#444' ?>;"><?= h($r['msg']) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php
        $any_fail = array_filter($results, fn($r) => $r['status'] === 'fail');
        if ($any_fail):
      ?>
        <div style="margin-top:16px;padding:12px;background:#fdf0ef;border:1px solid #e8b9b3;border-radius:8px;">
          <p style="margin:0 0 8px;color:#c0392b;font-weight:600;">
            Bazı migrasyonlar başarısız oldu. Aşağıdaki SQL'i phpMyAdmin → SQL sekmesinden çalıştırın:
          </p>
          <pre style="white-space:pre-wrap;background:#fff;padding:10px;border-radius:6px;overflow:auto;"><?php
            foreach ($any_fail as $r) { echo h($r['sql']) . ";\n"; }
          ?></pre>
        </div>
      <?php endif; ?>
    </div>
  <?php endif; ?>

  <?php if ($pdks_ran): ?>
    <div class="card" style="margin:16px 0;padding:16px;">
      <h2 style="margin-top:0;">PDKS Migrasyon Sonucu</h2>
      <div class="table-wrap">
        <table class="table">
          <thead><tr><th>Tablo</th><th>Durum</th><th>Mesaj</th></tr></thead>
          <tbody>
          <?php foreach ($pdks_results as $r):
            $c2 = ['olusturuldu'=>'#1f9d55','var'=>'#555','hata'=>'#c0392b'][$r['durum']] ?? '#333';
            $l2 = ['olusturuldu'=>'✓ Oluşturuldu','var'=>'• Zaten var','hata'=>'✗ HATA'][$r['durum']] ?? $r['durum'];
          ?>
            <tr>
              <td><?= h($r['tablo']) ?></td>
              <td style="color:<?= $c2 ?>;font-weight:600;"><?= h($l2) ?></td>
              <td style="color:<?= $r['durum']==='hata' ? '#c0392b' : '#444' ?>;"><?= h($r['mesaj']) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  <?php endif; ?>

  <?php mg_kart_ac(''); ?>
    <h2 style="margin-top:0;">PDKS (Personel) Tabloları</h2>
    <p style="color:#555;max-width:760px;margin-top:0;">
      Personel giriş/çıkış modülünün Faz 1 tabloları. <b>Yalnız yeni tablo oluşturur;
      mevcut hiçbir tabloyu değiştirmez, hiçbir veriyi silmez.</b> Tekrar
      çalıştırmak güvenlidir (idempotent).
    </p>
    <div class="table-wrap">
      <table class="table">
        <thead><tr><th>Tablo</th><th>Durum</th></tr></thead>
        <tbody>
        <?php foreach (array_keys(pdks_tablolar()) as $pt):
          $pe = pdks_tablo_var($pdo, $pt); ?>
          <tr>
            <td><?= h($pt) ?></td>
            <td style="color:<?= $pe ? '#1f9d55' : '#c0392b' ?>;font-weight:600;">
              <?= $pe ? '✓ Var' : '✗ Eksik' ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <form method="post" style="margin-top:16px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="pdks">
      <button type="submit" class="btn btn-primary">PDKS Tablolarını Oluştur</button>
    </form>
    <details style="margin-top:12px;">
      <summary style="cursor:pointer;color:#555;">CREATE TABLE SQL'lerini göster (phpMyAdmin için)</summary>
      <pre style="white-space:pre-wrap;background:#fff;padding:10px;border-radius:6px;overflow:auto;"><?php
        foreach (pdks_tablolar() as $psql) { echo h($psql) . ";\n\n"; }
        echo h(pdks_users_fk_sql()) . ";\n";
      ?></pre>
    </details>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac(''); ?>
    <h2 style="margin-top:0;">Faz 8J — Puantaj Düzeltme / İptal</h2>
    <p>Yalnız ekleyici migrasyon: çalışma dönemlerine iptal metadatası ekler; ham NFC/USB olaylarını değiştirmez veya silmez.</p>
    <p><strong><?= pdks_faz8j_sema_hazir($pdo) ? '✓ Hazır' : '✗ Henüz çalıştırılmadı' ?></strong><?php if ($pdks_faz8j_ran): foreach($pdks_faz8j_results as $r): ?><br><?=h($r['adim'])?>: <?=h($r['durum'])?><?php endforeach; endif; ?></p>
    <form method="post"><input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="ne" value="pdks_gunluk_faz8j"><button class="btn btn-primary">Faz 8J Migrasyonunu Çalıştır</button></form>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac(''); ?>
    <h2 style="margin-top:0;">Tanımlı Giriş — Kart Tanım Tablosu (v298)</h2>
    <p style="color:#555;font-size:.9em;">
      Yalnız ekleyici migrasyon: <code>worker_card_assignments</code> tablosunu ekler (mevcut tablolara ALTER YOK).
      Kart Havuzu'nda bir karta çavuş + tip (Kadın/Erkek/Rampacı/Şeritçi) + depo tanımlanır; kioskta "🏷 TANIMLI GİRİŞ" ile kart
      okutulunca o çavuşun bugünkü mesaisine giriş yazılır. Günlük İşçi'nin genel hazır-mı kontrollerine BİLEREK
      EKLENMEZ — tablo kurulmasa da Giriş/Çıkış ekranı AYNEN çalışır, yalnız Tanımlı Giriş gizli kalır.
      <?php if ($pdks_kart_tanim_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($pdks_kart_tanim_results as $pkr): ?>
        <br>&nbsp;&nbsp;<?= h($pkr['tablo']) ?>: <?= h($pkr['durum']) ?> — <?= h($pkr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <div class="table-wrap">
      <table class="table">
        <thead><tr><th>Tablo</th><th>Durum</th></tr></thead>
        <tbody>
        <?php foreach (array_keys(pdks_gunluk_kart_tanim_tablolar()) as $pkt):
          $pke = pdks_gunluk_tablo_var($pdo, $pkt); ?>
          <tr>
            <td><?= h($pkt) ?></td>
            <td style="color:<?= $pke ? '#1f9d55' : '#c0392b' ?>;font-weight:600;">
              <?= $pke ? '✓ Var' : '✗ Eksik' ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <form method="post" style="margin-top:16px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="pdks_kart_tanim">
      <button type="submit" class="btn btn-primary">Tanımlı Kart Tablosunu Oluştur</button>
    </form>
    <details style="margin-top:12px;">
      <summary style="cursor:pointer;color:#555;">CREATE TABLE SQL'lerini göster (phpMyAdmin için)</summary>
      <pre style="white-space:pre-wrap;background:#fff;padding:10px;border-radius:6px;overflow:auto;"><?php
        foreach (pdks_gunluk_kart_tanim_tablolar() as $pksql) { echo h($pksql) . ";\n\n"; }
      ?></pre>
    </details>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac(''); ?>
    <h2 style="margin-top:0;">Giriş Tanımlı — Tablolar (v354)</h2>
    <p style="color:#555;font-size:.9em;">
      Yalnız ekleyici migrasyon: 4 YENİ tablo (<code>ters_havuz_kart</code>, <code>ters_cavus_ayar</code>, <code>ters_sayim</code>,
      <code>ters_sayim_kart</code>) — mevcut tablolara ALTER YOK. Önkoşul: Günlük İşçi + Faz 8A + Faz 8J. Günlük İşçi'nin genel
      hazır-mı kontrollerine BİLEREK EKLENMEZ — tablolar kurulmasa da mevcut giriş-çıkış ekranları AYNEN çalışır, yalnız
      Giriş Tanımlı ekranları "kurulmamış" der.
      <?php if ($pdks_ters_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($pdks_ters_results as $ptr): ?>
        <br>&nbsp;&nbsp;<?= h($ptr['tablo']) ?>: <?= h($ptr['durum']) ?> — <?= h($ptr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <div class="table-wrap">
      <table class="table">
        <thead><tr><th>Tablo</th><th>Durum</th></tr></thead>
        <tbody>
        <?php foreach (array_keys(pdks_ters_tablolar()) as $ptt):
          $pte = pdks_gunluk_tablo_var($pdo, $ptt); ?>
          <tr>
            <td><?= h($ptt) ?></td>
            <td style="color:<?= $pte ? '#1f9d55' : '#c0392b' ?>;font-weight:600;"><?= $pte ? '✓ Var' : '✗ Eksik' ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <form method="post" style="margin-top:16px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="pdks_ters">
      <button type="submit" class="btn btn-primary">Giriş Tanımlı Tablolarını Oluştur</button>
    </form>
    <details style="margin-top:12px;">
      <summary style="cursor:pointer;color:#555;">CREATE TABLE SQL'lerini göster (phpMyAdmin için)</summary>
      <pre style="white-space:pre-wrap;background:#fff;padding:10px;border-radius:6px;overflow:auto;"><?php
        foreach (pdks_ters_tablolar() as $ptsql) { echo h($ptsql) . ";\n\n"; }
      ?></pre>
    </details>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac(''); ?>
    <h2 style="margin-top:0;">Mail Merkezi — Tablolar</h2>
    <p style="color:#555;font-size:.9em;">
      Yalnız ekleyici migrasyon: <code>mail_accounts</code>, <code>mail_account_users</code>, <code>mail_threads</code>,
      <code>mail_messages</code>, <code>mail_outbox</code>, <code>mail_sync_state</code>, <code>mail_sync_log</code> tablolarını ekler
      (mevcut tablolara ALTER YOK). Kurulmazsa Mail Merkezi kurulum uyarısı gösterir, diğer modüller etkilenmez.
      Posta şifreleri için ayrıca <code>config/local.php</code> içinde <code>MAIL_MASTER_KEY</code> tanımlanmalıdır
      (şifreleme anahtarı: <strong><?= mail_crypto_hazir() ? '✓ tanımlı' : '✗ tanımlı değil' ?></strong>).
      <?php if ($mail_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($mail_results as $mr): ?>
        <br>&nbsp;&nbsp;<?= h($mr['tablo']) ?>: <?= h($mr['durum']) ?> — <?= h($mr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <div class="table-wrap">
      <table class="table">
        <thead><tr><th>Tablo</th><th>Durum</th></tr></thead>
        <tbody>
        <?php foreach (array_keys(mail_tablolar()) as $mt):
          $mte = mail_tablo_var($pdo, $mt); ?>
          <tr>
            <td><?= h($mt) ?></td>
            <td style="color:<?= $mte ? '#1f9d55' : '#c0392b' ?>;font-weight:600;"><?= $mte ? '✓ Var' : '✗ Eksik' ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <form method="post" style="margin-top:16px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="mail">
      <button type="submit" class="btn btn-primary">Mail Tablolarını Oluştur</button>
    </form>
    <details style="margin-top:12px;">
      <summary style="cursor:pointer;color:#555;">CREATE TABLE SQL'lerini göster (phpMyAdmin için)</summary>
      <pre style="white-space:pre-wrap;background:#fff;padding:10px;border-radius:6px;overflow:auto;"><?php
        foreach (mail_tablolar() as $msql) { echo h($msql) . ";\n\n"; }
      ?></pre>
    </details>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac('mail-webmail'); ?>
    <h2 style="margin-top:0;">Mail Merkezi — Webmail (v2)</h2>
    <?php $mv2_temel = mail_sema_hazir($pdo); ?>
    <p style="color:#555;font-size:.9em;">
      Webmail için yalnız ekleyici migrasyon: yeni <code>mail_folders</code> (klasörler) ve <code>mail_outbox_ekler</code> (giden ekler)
      tabloları; <code>mail_accounts</code> (sipariş taraması, klasör eşlemeleri, imza), <code>mail_messages</code>
      (silindi işareti, yıldız) ve <code>mail_outbox</code> (çoklu To/Cc/Bcc, tür, iletilen mail) tablolarına NULL'lanabilir /
      varsayılanlı kolonlar ve indeksler. Veri değiştirilmez. Hiçbir tablo, kolon ya da satır silinmez; <code>mail_account_users</code> yerinde kalır.
      <?php if ($mail_v2_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($mail_v2_results as $mvr): ?>
        <br>&nbsp;&nbsp;<?= h($mvr['tablo']) ?>: <?= h($mvr['durum']) ?> — <?= h($mvr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <?php if (!$mv2_temel): ?>
      <p style="color:#c0392b;font-weight:600;">✗ Önce "Mail Merkezi — Tablolar" kartını çalıştırın; webmail alanları temel mail tablolarına eklenir.</p>
    <?php else: ?>
    <div class="table-wrap">
      <table class="table">
        <thead><tr><th>Öğe</th><th>Tür</th><th>Durum</th></tr></thead>
        <tbody>
        <?php foreach (mail_v2_durum($pdo) as $mv2): ?>
          <tr>
            <td><?= h($mv2['ad']) ?></td>
            <td><?= h($mv2['tur']) ?></td>
            <td style="color:<?= $mv2['ok'] ? '#1f9d55' : '#c0392b' ?>;font-weight:600;"><?= $mv2['ok'] ? '✓ Var' : '✗ Eksik' ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <form method="post" style="margin-top:16px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="mail_v2">
      <button type="submit" class="btn btn-primary">Webmail Alanlarını Ekle</button>
    </form>
    <?php endif; ?>
    <details style="margin-top:12px;">
      <summary style="cursor:pointer;color:#555;">SQL'leri göster (phpMyAdmin için)</summary>
      <pre style="white-space:pre-wrap;background:#fff;padding:10px;border-radius:6px;overflow:auto;"><?php
        foreach (mail_v2_sql_listesi() as $mv2sql) { echo h($mv2sql) . ";\n\n"; }
      ?></pre>
    </details>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac('siparis'); ?>
    <h2 style="margin-top:0;">Siparişler — Tablolar</h2>
    <p style="color:#555;font-size:.9em;">
      Yalnız ekleyici migrasyon: <code>siparis_sevkiyatlar</code>, <code>siparis_kalemler</code>, <code>siparis_belgeler</code>,
      <code>siparis_belge_bag</code>, <code>siparis_catismalar</code>, <code>siparis_olaylar</code>, <code>siparis_pkl</code>,
      <code>siparis_sayaclar</code>, <code>siparis_profiller</code>, <code>siparis_beyan</code> tablolarını ekler
      (mevcut tablolara ALTER YOK, yabancı anahtar YOK). Kurulmazsa Siparişler kurulum uyarısı gösterir, diğer modüller etkilenmez.
      <?php if ($siparis_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($siparis_results as $sr): ?>
        <br>&nbsp;&nbsp;<?= h($sr['tablo']) ?>: <?= h($sr['durum']) ?> — <?= h($sr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <div class="table-wrap">
      <table class="table">
        <thead><tr><th>Tablo</th><th>Durum</th></tr></thead>
        <tbody>
        <?php foreach (array_keys(siparis_tablolar()) as $sipt):
          $sipte = siparis_tablo_var($pdo, $sipt); ?>
          <tr>
            <td><?= h($sipt) ?></td>
            <td style="color:<?= $sipte ? '#1f9d55' : '#c0392b' ?>;font-weight:600;"><?= $sipte ? '✓ Var' : '✗ Eksik' ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <form method="post" style="margin-top:16px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="siparis">
      <button type="submit" class="btn btn-primary">Sipariş Tablolarını Oluştur</button>
    </form>
    <details style="margin-top:12px;">
      <summary style="cursor:pointer;color:#555;">CREATE TABLE SQL'lerini göster (phpMyAdmin için)</summary>
      <pre style="white-space:pre-wrap;background:#fff;padding:10px;border-radius:6px;overflow:auto;"><?php
        foreach (siparis_tablolar() as $ssql) { echo h($ssql) . ";\n\n"; }
      ?></pre>
    </details>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac('siparis-sofor'); ?>
    <h2 style="margin-top:0;">Siparişler — Şoför alanları</h2>
    <p style="color:#555;font-size:.9em;">
      Yalnız ekleyici migrasyon: <code>siparis_sevkiyatlar</code> tablosuna iki boş (NULL) kolon ekler —
      <code>sofor_adi</code> (VARCHAR 100) ve <code>sofor_telefon</code> (VARCHAR 40). Mevcut veriye dokunmaz, yabancı anahtar YOK.
      Sevkiyat sayfasında plakaların altında elle girilen şoför adı / telefonu için kullanılır. Çalıştırılmazsa bu iki alan gizli kalır,
      Siparişler aynen çalışır. Önce yukarıdaki Sipariş tabloları kurulu olmalı.
      <?php if ($siparis_sofor_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($siparis_sofor_results as $sr): ?>
        <br>&nbsp;&nbsp;<?= h($sr['adim']) ?>: <?= h($sr['durum']) ?> — <?= h($sr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <?php $sipsh = siparis_tablo_var($pdo, 'siparis_sevkiyatlar') && siparis_sofor_hazir($pdo); ?>
    <p style="font-weight:600;color:<?= $sipsh ? '#1f9d55' : '#c0392b' ?>;"><?= $sipsh ? '✓ Kolonlar var' : '✗ Kolonlar eksik' ?></p>
    <form method="post" style="margin-top:12px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="siparis_sofor">
      <button type="submit" class="btn btn-primary">Şoför Alanlarını Ekle</button>
    </form>
    <details style="margin-top:12px;">
      <summary style="cursor:pointer;color:#555;">ALTER SQL'lerini göster (phpMyAdmin için)</summary>
      <pre style="white-space:pre-wrap;background:#fff;padding:10px;border-radius:6px;overflow:auto;"><?php
        foreach (siparis_sofor_kolonlari() as [$skol, $stan]) { echo h("ALTER TABLE `siparis_sevkiyatlar` ADD COLUMN `$skol` $stan;") . "\n"; }
      ?></pre>
    </details>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac('beyansiz-yukleme'); ?>
    <h2 style="margin-top:0;">Beyanlar — Yükleme Bildir (beyansız yükleme)</h2>
    <p style="color:#555;font-size:.9em;">
      Yalnız ekleyici migrasyon: <code>beyansiz_yukleme</code> tablosunu ekler (yabancı anahtar YOK, mevcut veriye dokunmaz).
      Çalıştırılmazsa "Yükleme Bildir" ve Beyansız Yüklemeler sekmesi "henüz kurulmadı" der, Beyanlar aynen çalışır.
      <?php if ($bsz_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($bsz_results as $sr): ?>
        <br>&nbsp;&nbsp;<?= h($sr['tablo']) ?>: <?= h($sr['durum']) ?> — <?= h($sr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <?php $bszHazir = false; try { $pdo->query('SELECT 1 FROM beyansiz_yukleme LIMIT 1'); $bszHazir = true; } catch (Throwable $e) {} ?>
    <p style="font-weight:600;color:<?= $bszHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $bszHazir ? '✓ Tablo var' : '✗ Tablo eksik' ?></p>
    <form method="post" style="margin-top:12px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="beyansiz_yukleme">
      <button type="submit" class="btn btn-primary">Beyansız Yükleme Tablosunu Oluştur</button>
    </form>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac('beyan-kalemleri'); ?>
    <h2 style="margin-top:0;">Beyanlar — Beyan Kalemleri (çok ürünlü beyan)</h2>
    <p style="color:#555;font-size:.9em;">
      Yalnız ekleyici migrasyon: <code>customs_declaration_items</code> tablosunu ekler ve <code>beyan_hks_bildirim</code> tablosuna
      tek nullable kolon (<code>kalem_id</code>) + index ekler. Mevcut beyanlara dokunmaz (tek ürünlü ve eski beyanlar tablosuz kalır).
      Çalıştırılmazsa "Ürün ekle" arayüzü gizlenir ve Beyanlar eskisi gibi çalışır.
      <?php if ($bkal_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($bkal_results as $sr): ?>
        <br>&nbsp;&nbsp;<?= h($sr['tablo']) ?>: <?= h($sr['durum']) ?> — <?= h($sr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <?php $bkalTablo = beyan_kalem_hazir($pdo); $bkalKolon = beyan_kalem_bag_kolonu_var($pdo); $bkalHazir = $bkalTablo && $bkalKolon; ?>
    <p style="font-weight:600;color:<?= $bkalHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $bkalHazir ? '✓ Tablo ve kalem_id kolonu var' : ('✗ ' . (!$bkalTablo ? 'Kalem tablosu eksik' : 'kalem_id kolonu eksik')) ?></p>
    <form method="post" style="margin-top:12px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="beyan_kalem">
      <button type="submit" class="btn btn-primary">Beyan Kalem Tablosunu Oluştur</button>
    </form>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac('urun-siparis'); ?>
    <h2 style="margin-top:0;">Ürün Siparişleri</h2>
    <p style="color:#555;font-size:.9em;">
      Yalnız ekleyici migrasyon: <code>urun_siparisleri</code> ve <code>urun_siparis_kalibreler</code> tablolarını ekler
      (yabancı anahtar YOK, mevcut veriye dokunmaz). OGL Siparişler tablolarından bağımsızdır. Çalıştırılmazsa
      Ürün Siparişleri sayfası "henüz kurulmadı" der, diğer sayfalar aynen çalışır.
      <?php if ($usip_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($usip_results as $sr): ?>
        <br>&nbsp;&nbsp;<?= h($sr['tablo']) ?>: <?= h($sr['durum']) ?> — <?= h($sr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <p style="color:#555;font-size:.9em;">
      Ek alanlar (v427): <code>siparis_no</code>, <code>siparis_firma</code>, <code>tasima_sekli</code>, <code>lot_no</code>; (v428): <code>teslim_yeri</code>, <code>teslim_sekli</code> —
      yalnız nullable <code>ADD COLUMN</code>; aynı düğme eksik kolonları da ekler. Eklenmezse bu dört alan formda gizli kalır.
    </p>
    <?php $usipHazir = usip_hazir($pdo); $usipEk = $usipHazir && usip_ek_hazir($pdo) && usip_ek_hazir($pdo, 'b'); ?>
    <p style="font-weight:600;color:<?= $usipEk ? '#1f9d55' : '#c0392b' ?>;"><?= $usipEk ? '✓ Tablolar ve ek alanlar var' : ($usipHazir ? '✗ Ek alan kolonları eksik' : '✗ Tablolar eksik') ?></p>
    <form method="post" style="margin-top:12px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="urun_siparis">
      <button type="submit" class="btn btn-primary">Ürün Siparişleri Tablolarını Oluştur</button>
    </form>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac('frugro'); ?>
    <h2 style="margin-top:0;">Frugro Siparişler</h2>
    <p style="color:#555;font-size:.9em;">
      Yalnız ekleyici migrasyon: <code>frugro_siparisler</code>, <code>frugro_palet</code> ve <code>frugro_olaylar</code> tablolarını ekler
      (ALTER ve yabancı anahtar YOK, mevcut veriye dokunmaz). OGL Siparişler tablolarından bağımsızdır. Çalıştırılmazsa
      Frugro sayfaları "henüz kurulmadı" der, diğer sayfalar aynen çalışır.
      <?php if ($frg_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($frg_results as $sr): ?>
        <br>&nbsp;&nbsp;<?= h($sr['tablo']) ?>: <?= h($sr['durum']) ?> — <?= h($sr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <?php $frgHazir = frg_hazir($pdo); ?>
    <p style="font-weight:600;color:<?= $frgHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $frgHazir ? '✓ Tablolar var' : '✗ Tablolar eksik' ?></p>
    <form method="post" style="margin-top:12px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="frugro">
      <button type="submit" class="btn btn-primary">Frugro Tablolarını Oluştur</button>
    </form>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac('depolar'); ?>
    <h2 style="margin-top:0;">Depolar (yeni depo kayıt sistemi)</h2>
    <p style="color:#555;font-size:.9em;">
      Şube YOK; yalnız depo. <code>depolar</code> (sabit id + değişmez kod), <code>depo_kullanicilar</code> (kullanıcı↔depo, id ile),
      <code>depo_eski_adlar</code> (ESKİ ad defteri) ve <code>depo_ayar</code> tabloları <strong>yalnız eklenir</strong> (ALTER yok, veri silinmez).
      Sıra: <strong>1)</strong> tabloları oluştur → <strong>2)</strong> Yönetim › Depo Tanımları'ndan yeni depoları aç, kullanıcı ata →
      <strong>3)</strong> aşağıdaki raporu incele (eski adla damgalı satırlar canlı modüllerde — Personel/Sipariş vb. — gizlenecekse önce yeni depoya aktar) →
      <strong>4)</strong> geçişi tamamla. Geçişle eski depo adları deftere "ESKİ" diye işlenir, hiçbir yeni listede/seçimde görünmez ve yeni depo bu adları alamaz.
      Eski veri satırları <strong>silinmez</strong>. Geçiş yapılana kadar sistem eski davranışta kalır.
    </p>
    <?php if ($depo_ran): foreach ($depo_mesaj as $dm): ?><p style="margin:4px 0;font-weight:600;"><?= h($dm) ?></p><?php endforeach; endif; ?>
    <?php
      $depoHazir = depo_hazir($pdo);
      $depoGecis = $depoHazir && depo_gecis_aktif($pdo);
    ?>
    <p style="font-weight:600;color:<?= $depoGecis ? '#1f9d55' : '#c0392b' ?>;"><?= !$depoHazir ? '✗ Tablolar eksik' : ($depoGecis ? '✓ Geçiş tamamlandı (yeni depo sistemi açık)' : '✗ Tablolar var, geçiş tamamlanmadı') ?></p>
    <form method="post" style="margin-top:12px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="depo">
      <input type="hidden" name="adim" value="tablolar">
      <button type="submit" class="btn btn-primary">Depo Tablolarını Oluştur</button>
    </form>

    <?php if ($depoHazir):
      $depoRapor = depo_kullanim_satirlari($pdo);
      $depoEski  = depo_eski_adlar($pdo);
      $depoYeni  = []; foreach (depo_hepsi($pdo) as $__d) $depoYeni[(string)$__d['ad_anahtar']] = $__d;
      // Eski adla damgalı satırlar: grup → "tablo.kolon" → ad anahtarı → [ad, adet] (büyük/küçük harf farkı TEK satırda birleşir; yedek tabloları gizli)
      $eskiGrup = ['canli' => [], 'eski' => [], 'serbest' => []]; $yedekSay = 0; $adToplam = [];
      foreach ($depoRapor as $__r) {
          $__a = depo_anahtar($__r['deger']);
          if (!isset($depoEski[$__a]) || isset($depoYeni[$__a])) continue;
          $__g = depo_tablo_grubu($__r['tablo']);
          if ($__g === 'yedek') { $yedekSay += $__r['adet']; continue; }
          $__k = $__r['tablo'] . '.' . $__r['kolon'];
          if (!isset($eskiGrup[$__g][$__k][$__a])) $eskiGrup[$__g][$__k][$__a] = [$__r['deger'], 0];
          $eskiGrup[$__g][$__k][$__a][1] += $__r['adet'];
          if (!isset($adToplam[$__a])) $adToplam[$__a] = [$__r['deger'], 'canli' => 0, 'eski' => 0, 'serbest' => 0];
          $adToplam[$__a][$__g] += $__r['adet'];
      }
      $grupAd = ['canli' => 'Canlı modüller (depoya göre filtrelenir — Sipariş, Frugro, Personel/PDKS, Puantaj, Ters Kart)', 'eski' => 'Eski modüller (Yükleme, Mal Kabul, Stok, Hesap, Maliyet …)', 'serbest' => 'Serbest metin (depo filtresi DEĞİL — beyan çıkış yeri vb.; aktarmayın)'];
      $eskiVar = $adToplam !== [];
    ?>
    <h3 style="margin:18px 0 6px;">Eski depo adıyla damgalı veri (rapor — salt okunur)</h3>
    <?php if (!$eskiVar): ?>
      <p>✓ Eski adla damgalı veri satırı yok.</p>
    <?php else: ?>
      <?php foreach ($eskiGrup as $__g => $__tablolar): if (!$__tablolar) continue; ?>
      <details style="margin:8px 0;"<?= $__g === 'canli' ? ' open' : '' ?>>
        <summary style="cursor:pointer;font-weight:600;"><?= h($grupAd[$__g]) ?></summary>
        <div style="overflow-x:auto;"><table class="table" style="font-size:.9em;">
          <tr><th>Tablo.kolon</th><th>Eski depo adı</th><th style="text-align:right">Satır</th></tr>
          <?php foreach ($__tablolar as $__k => $__adlar): foreach ($__adlar as [$__ad, $__n]): ?>
          <tr><td><code><?= h($__k) ?></code></td><td><?= h($__ad) ?></td><td style="text-align:right"><?= (int)$__n ?></td></tr>
          <?php endforeach; endforeach; ?>
        </table></div>
      </details>
      <?php endforeach; ?>
      <?php if ($yedekSay > 0): ?><p style="color:#777;font-size:.85em;">+ <?= (int)$yedekSay ?> satır yedek tablolarında (<code>*_yedek_*</code>) — gizlendi, aktarılmaz.</p><?php endif; ?>
      <p style="color:#555;font-size:.9em;">Geçişten sonra bu satırlar hiçbir depo seçiminde görünmez (silinmez). <strong>Canlı modüllerdeki (Sipariş, Personel …) satırlar görünür kalsın istiyorsanız aşağıdan yeni depoya aktarın.</strong></p>
      <?php $yeniAktif = array_filter($depoYeni, fn($__d) => (int)$__d['aktif'] === 1); ?>
      <?php if ($yeniAktif): ?>
      <form method="post" id="depoAktarForm" style="margin-top:10px;" onsubmit="return confirm('İşaretli eski depo adlarındaki satırlar, işaretli tablolarda yeni depoya aktarılacak. Devam edilsin mi?');">
        <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
        <input type="hidden" name="ne" value="depo">
        <input type="hidden" name="adim" value="aktar">
        <div style="margin:6px 0;"><strong>1) Hangi eski depo adları?</strong>
          <a href="#" onclick="document.querySelectorAll('#depoAktarForm input[name=\'eski_ad[]\']').forEach(function(c){c.checked=true});return false;" style="margin-left:8px;">Tümünü seç</a> ·
          <a href="#" onclick="document.querySelectorAll('#depoAktarForm input[name=\'eski_ad[]\']').forEach(function(c){c.checked=false});return false;">Hiçbirini seçme</a></div>
        <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:4px 14px;margin-bottom:10px;">
          <?php foreach ($adToplam as $__a => $__t): ?>
          <label><input type="checkbox" name="eski_ad[]" value="<?= h($__t[0]) ?>" <?= $__t['canli'] > 0 ? 'checked' : '' ?>>
            <?= h($__t[0]) ?> <span style="color:#777;font-size:.85em;">(canlı: <?= (int)$__t['canli'] ?> · eski: <?= (int)$__t['eski'] ?><?= $__t['serbest'] > 0 ? ' · serbest: ' . (int)$__t['serbest'] : '' ?>)</span></label>
          <?php endforeach; ?>
        </div>
        <div style="margin:6px 0;"><strong>2) Hangi tablolar?</strong> <span style="color:#777;font-size:.85em;">(canlı modüller işaretli gelir; bağlı muhasebe defterleri — <code>fatura_belgeler+stok_fisler+stok_hareketler</code>, <code>ceksenet_kayitlar+ceksenet_hareketler</code>, <code>kasa_kartlar+kasa_hareketler</code> — yalnız birlikte aktarılır)</span></div>
        <?php foreach ($eskiGrup as $__g => $__tablolar): if (!$__tablolar) continue;
              $__tbl = array_values(array_unique(array_map(fn($__k) => explode('.', (string)$__k, 2)[0], array_keys($__tablolar)))); ?>
        <div style="margin:4px 0 8px;"><em><?= h(explode(' (', $grupAd[$__g])[0]) ?>:</em>
          <?php foreach ($__tbl as $__t): ?><label style="margin-right:10px;"><input type="checkbox" name="tablolar[]" value="<?= h($__t) ?>" <?= $__g === 'canli' ? 'checked' : '' ?>> <?= h($__t) ?></label><?php endforeach; ?>
        </div>
        <?php endforeach; ?>
        <div style="margin:6px 0;"><strong>3) Hangi yeni depoya?</strong>
          <select name="yeni_depo" required>
            <?php foreach ($yeniAktif as $__d): ?><option value="<?= (int)$__d['id'] ?>"><?= h($__d['ad']) ?> (<?= h($__d['kod']) ?>)</option><?php endforeach; ?>
          </select></div>
        <button type="submit" class="btn btn-primary">İşaretli eski veriyi yeni depoya aktar</button>
      </form>
      <?php else: ?>
      <p style="color:#c0392b;">✗ Aktarım için önce en az bir AKTİF yeni depo tanımlayın (Yönetim › Depo Tanımları).</p>
      <?php endif; ?>
    <?php endif; ?>

    <?php if (!$depoGecis): $depoEngel = depo_gecis_engelleri($pdo); ?>
      <h3 style="margin:18px 0 6px;">Geçişi tamamla</h3>
      <?php foreach ($depoEngel as $__e): ?><p style="margin:4px 0;color:#c0392b;">✗ <?= h($__e) ?></p><?php endforeach; ?>
      <form method="post" style="margin-top:8px;">
        <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
        <input type="hidden" name="ne" value="depo">
        <input type="hidden" name="adim" value="gecis">
        <label><input type="checkbox" name="onay" value="1"> Eski depo/veri bu andan sonra gizlenecek; yeni depo sistemi açılacak (silme YOK, geri alınabilir).</label><br>
        <button type="submit" class="btn btn-primary" <?= $depoEngel ? 'disabled' : '' ?> style="margin-top:8px;">Geçişi Tamamla</button>
      </form>
    <?php else: ?>
      <form method="post" style="margin-top:14px;" onsubmit="return confirm('Geçiş geri alınsın mı? Eski depo davranışı geri döner.');">
        <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
        <input type="hidden" name="ne" value="depo">
        <input type="hidden" name="adim" value="geri_al">
        <button type="submit" class="btn btn-ghost">Geçişi geri al (acil durum)</button>
      </form>
    <?php endif; ?>
    <?php endif; ?>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac('cari'); ?>
    <h2 style="margin-top:0;">Cari İşlemler</h2>
    <p style="color:#555;font-size:.9em;">
      Yalnız ekleyici migrasyon: <code>cari_kartlar</code>, <code>cari_hareketler</code> ve <code>cari_tanimlar</code> tablolarını ekler
      (ALTER ve yabancı anahtar YOK, mevcut veriye dokunmaz) ve ödeme şekli listesini bir kez tohumlar. Çalıştırılmazsa
      Cari sayfaları "kurulmamış" der, diğer sayfalar aynen çalışır.
      <?php if ($cari_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($cari_results as $sr): ?>
        <br>&nbsp;&nbsp;<?= h($sr['tablo']) ?>: <?= h($sr['durum']) ?> — <?= h($sr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <?php $cariHazir = cari_hazir($pdo); ?>
    <p style="font-weight:600;color:<?= $cariHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $cariHazir ? '✓ Tablolar var' : '✗ Tablolar eksik' ?></p>
    <form method="post" style="margin-top:12px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="cari">
      <button type="submit" class="btn btn-primary">Cari Tablolarını Oluştur</button>
    </form>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac('cari-ek'); ?>
    <h2 style="margin-top:0;">Cari — Tipler · TCKN/Doğum tarihi · Hızlı ekleme</h2>
    <p style="color:#555;font-size:.9em;">
      Cari İşlemler tabloları kurulduktan sonra çalıştırılır (idempotent): <code>cari_tanimlar.kod</code> (+ <code>(tur, kod)</code> indeksi),
      <code>cari_kartlar.tckn</code> · <code>dogum_tarihi</code> · <code>hizli</code> (+ <code>tckn</code>, <code>vergi_no</code> arama indeksleri) kolonlarını ekler,
      eski Tanımlar bağını (<code>cari_kartlar.md_id</code> ve indeksi) kaldırır ve 8 sistem cari tipini
      (Müşteri · Tedarikçi · Müşteri+Tedarikçi · Personel/Çavuş · Diğer · Müstahsil · Nakliyeci · Gümrükçü) bir kez tohumlar. Mevcut cari verisi silinmez.
      Çalıştırılmazsa cari tipi sabit liste olarak kalır, TCKN / doğum tarihi / hızlı ekleme alanları gizlidir; diğer her şey aynen çalışır.
      <?php if ($cari_ek_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($cari_ek_results as $sr): ?>
        <br>&nbsp;&nbsp;<?= h($sr['adim']) ?>: <?= h($sr['durum']) ?> — <?= h($sr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <?php $cariEkOnkosul = !cari_hazir($pdo); $cariEkHazir = !$cariEkOnkosul && cari_ek_tam_hazir($pdo); ?>
    <?php if ($cariEkOnkosul): ?>
    <p style="font-weight:600;color:#c0392b;">✗ Önce yukarıdaki "Cari İşlemler" kartını çalıştırın.</p>
    <?php else: ?>
    <p style="font-weight:600;color:<?= $cariEkHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $cariEkHazir ? '✓ Ek şema hazır' : '✗ Ek şema eksik' ?></p>
    <?php endif; ?>
    <form method="post" style="margin-top:12px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="cari_ek">
      <button type="submit" class="btn btn-primary"<?= $cariEkOnkosul ? ' disabled' : '' ?>>Cari Ek Şemasını Kur</button>
    </form>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac('cari-sebo-ek'); ?>
    <h2 style="margin-top:0;">Cari Kartları — SEBO Ek Alanları</h2>
    <p style="color:#555;font-size:.9em;">
      Yalnız ekleyici migrasyon: <code>cari_kart_sebo_ek</code> (SEBO CARIKART ek alanları ve REF/ID karşılıkları) ile
      <code>cari_bahce_sera</code> (üretici bahçe/sera tanımları) tablolarını oluşturur ve eksik 3 SEBO cari tipini
      (<code>ÜYE</code>, <code>BANKA</code>, <code>YARDIMCI HESAPLAR</code>) <code>cari_tanimlar</code> tablosuna ekler
      (ALTER ve yabancı anahtar YOK; mevcut cari, e-dönüşüm ve risk limiti verilerine dokunmaz).
      Çalıştırılmazsa Cari Kayıt Kartları hatasız açılır, yeni SEBO kutuları gizli kalır.
      <?php if ($cari_sebo_ek_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($cari_sebo_ek_results as $sr): ?>
        <br>&nbsp;&nbsp;<?= h($sr['adim']) ?>: <?= h($sr['durum']) ?> — <?= h($sr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <?php $cariSeboOnkosul = !cari_hazir($pdo); $cariSeboHazir = !$cariSeboOnkosul && cari_sebo_ek_tam_hazir($pdo); ?>
    <?php if ($cariSeboOnkosul): ?>
    <p style="font-weight:600;color:#c0392b;">✗ Önce yukarıdaki "Cari İşlemler" kartını çalıştırın.</p>
    <?php else: ?>
    <p style="font-weight:600;color:<?= $cariSeboHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $cariSeboHazir ? '✓ SEBO ek şeması hazır' : '✗ SEBO ek şeması eksik' ?></p>
    <?php endif; ?>
    <form method="post" style="margin-top:12px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="cari_sebo_ek">
      <button type="submit" class="btn btn-primary"<?= $cariSeboOnkosul ? ' disabled' : '' ?>>Cari SEBO Ek Alanlarını Kur</button>
    </form>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac('logo-aktarim'); ?>
    <h2 style="margin-top:0;">Logo Aktarım</h2>
    <p style="color:#555;font-size:.9em;">
      Yalnız ekleyici migrasyon: <code>logo_partiler</code> (aktarım günlüğü), <code>logo_ham</code> (hazırlık alanı),
      <code>logo_eslesme</code> (Logo kaydı → bizim kart eşleme defteri) ve <code>cari_edonusum</code> (carinin e-Dönüşüm bilgileri)
      tablolarını ekler (ALTER ve yabancı anahtar YOK, mevcut veriye dokunmaz). Çalıştırılmazsa Cari İşlemler › Logo Aktarım
      "kurulum gerekli" der; diğer her şey aynen çalışır.
      <?php if ($logo_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($logo_results as $sr): ?>
        <br>&nbsp;&nbsp;<?= h($sr['tablo']) ?>: <?= h($sr['durum']) ?> — <?= h($sr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <?php $logoHazir = logo_aktarim_hazir($pdo); ?>
    <p style="font-weight:600;color:<?= $logoHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $logoHazir ? '✓ Tablolar var' : '✗ Tablolar eksik' ?></p>
    <form method="post" style="margin-top:12px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="logo_aktarim">
      <button type="submit" class="btn btn-primary">Logo Aktarım Tablolarını Oluştur</button>
    </form>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac('sebo-kopru'); ?>
    <h2 style="margin-top:0;">SEBO Köprüsü</h2>
    <p style="color:#555;font-size:.9em;">
      Yalnız ekleyici migrasyon: <code>sebo_kartlar</code> (SEBO kartlarının anlık görüntüsü), <code>sebo_esleme</code> (SEBO kartı → bizim kart eşlemesi),
      <code>sebo_kopru</code> (köprü ajanı durumu), <code>sebo_sync_state</code> ve <code>sebo_sync_jobs</code> (senkron durumu / kuyruk) ile Faz 2'nin <code>sebo_palet_fisleri</code> + <code>sebo_palet_detaylari</code> (SEBO palet fişlerinin salt okunur aynası) ve Faz 3'ün <code>sebo_gonderim_fisleri</code> + <code>sebo_gonderim_satirlari</code> + <code>sebo_gonderim_ayar</code> (SEBO'ya gönderilecek yerel taslaklar; gönderim anahtarı <strong>kapalı</strong> başlar) ve Faz 4'ün <code>sebo_izleme_aciklama</code> (fark raporu açıklamaları) ile araç yükleme aynasının <code>sebo_yukleme_fisleri</code> + <code>sebo_yukleme_detaylari</code> (SEBO araç yüklemelerinin salt okunur aynası) + <code>sebo_yukleme_ek</code> (v682: şoför telefonu, şoför notu ve notlar; köprü ajanı 1.12.0 doldurur) ve araç yükleme gönderiminin <code>sebo_yukleme_gonderimleri</code> + <code>sebo_yukleme_gonderim_paletleri</code> (yerel taslak; ayrı anahtar, <strong>kapalı</strong> başlar) ve ihracat faturası aynasının <code>sebo_ihracat_faturalari</code> + <code>sebo_ihracat_fatura_detaylari</code> + <code>sebo_ihracat_fatura_maliyetleri</code> (SEBO ihracat faturaları ve maliyetlerinin salt okunur aynası) + <code>sebo_fatura_gib</code> (v694: bizim "GİB'e gönderildi" işaretimiz) ve maliyet tanımlarının <code>sebo_maliyet_receteleri</code> + <code>sebo_ortak_maliyet_tanimlari</code> + <code>sebo_maliyet_fiyatlari</code> (SEBO ambalaj/palet reçeteleri, ortak maliyet tanımları ve güncel maliyet fiyatları; salt okunur) ve fatura hazırlamanın <code>sebo_fatura_taslaklari</code> + <code>sebo_fatura_taslak_satirlari</code> + <code>sebo_fatura_taslak_maliyetleri</code> + <code>sebo_fatura_taslak_ek</code> + <code>sebo_fatura_taslak_ek2</code> (v738, v743: taslak ek alanları) + <code>sebo_fatura_taslak_yuklemeleri</code> (v747: bir faturanın birden çok araç yüklemesi; yerel ihracat faturası + maliyet taslağı; SEBO'ya yazılmaz) ve alış faturalarının <code>fatura_alis_kayitlari</code> (v752: Alış Faturaları'nda eklenen, düzeltilen ve silinen faturalar; yalnız bizde durur) + <code>fatura_satis_kayitlari</code> (v754: aynısı Satış Faturaları için) + <code>fatura_irsaliye_kayitlari</code> (v757: aynısı Sevk İrsaliyeleri için) tablolarını ekler
      (ALTER ve yabancı anahtar YOK, mevcut veriye dokunmaz, SEBO'ya hiçbir şey yazmaz). Ajan <strong>durdurulmuş</strong> başlar; SEBO › SEBO Eşleme ekranından
      yalnız yönetici çalıştırır. Çalıştırılmazsa o ekran "kurulum gerekli" der; diğer her şey aynen çalışır.
      <?php if ($sebo_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($sebo_results as $sr): ?>
        <br>&nbsp;&nbsp;<?= h($sr['tablo']) ?>: <?= h($sr['durum']) ?> — <?= h($sr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <?php $seboHazir = sebo_kopru_hazir($pdo); $seboPaletHazir = sebo_palet_hazir($pdo); $seboGonHazir = sebo_gonderim_hazir($pdo); $seboIzHazir = sebo_izleme_hazir($pdo); $seboYukHazir = sebo_yukleme_hazir($pdo); $seboYukEkHazir = sebo_yukleme_ek_hazir($pdo); $seboYukGonHazir = sebo_yukleme_gonderim_hazir($pdo); $seboDzHazir = sebo_duzeltme_hazir($pdo); $seboFtrHazir = sebo_fatura_hazir($pdo); $seboGibHazir = sebo_fatura_gib_hazir($pdo); $seboMlyHazir = sebo_maliyet_hazir($pdo); $seboHzrHazir = sebo_hazirlik_hazir($pdo); $seboTslEkHazir = sebo_taslak_ek_hazir($pdo); $seboTslEk2Hazir = sebo_taslak_ek2_hazir($pdo); $seboTslYukHazir = sebo_taslak_yukleme_hazir($pdo); $fakHazir = fatura_alis_kayit_hazir($pdo); $fskHazir = fatura_alis_kayit_hazir($pdo, 'fatura_satis_kayitlari'); $fikHazir = fatura_alis_kayit_hazir($pdo, 'fatura_irsaliye_kayitlari'); $seboFtrEkHazir = sebo_fatura_ek_hazir($pdo); $seboAlsHazir = sebo_alis_hazir($pdo); $seboAlsEkHazir = $seboAlsHazir && sebo_alis_ek_hazir($pdo); $seboStsEkHazir = sebo_satis_ek_hazir($pdo); $seboSgHazir = sebo_stok_giris_hazir($pdo); $seboKasaHazir = sebo_kasa_hazir($pdo); $seboKasaEkHazir = $seboKasaHazir && sebo_kasa_ek_hazir($pdo); $seboChHazir = sebo_cari_hareket_hazir($pdo); $seboSfHazir = sebo_satis_hazir($pdo); $seboEkHazir = []; foreach (sebo_ek_ayna_moduller() as $__m => $__d) $seboEkHazir[$__d['ad']] = sebo_ek_ayna_hazir($pdo, $__m); ?>
    <p style="font-weight:600;color:<?= $seboHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $seboHazir ? '✓ Tablolar var' : '✗ Tablolar eksik' ?></p>
    <p style="font-weight:600;color:<?= $seboPaletHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $seboPaletHazir ? '✓ Faz 2 palet fişi aynası var' : '✗ Faz 2 palet fişi aynası eksik (kartı yeniden çalıştırın)' ?></p>
    <p style="font-weight:600;color:<?= $seboGonHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $seboGonHazir ? '✓ Faz 3 gönderim taslak tabloları var' : '✗ Faz 3 gönderim taslak tabloları eksik (kartı yeniden çalıştırın)' ?></p>
    <p style="font-weight:600;color:<?= $seboIzHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $seboIzHazir ? '✓ Faz 4 fark açıklama tablosu var' : '✗ Faz 4 fark açıklama tablosu eksik (kartı yeniden çalıştırın)' ?></p>
    <p style="font-weight:600;color:<?= $seboYukHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $seboYukHazir ? '✓ Araç yükleme aynası var' : '✗ Araç yükleme aynası eksik (kartı yeniden çalıştırın)' ?></p>
    <p style="font-weight:600;color:<?= $seboYukEkHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $seboYukEkHazir ? '✓ Araç yükleme ek alanları (şoför telefonu / notlar) tablosu var' : '✗ Araç yükleme ek alanları tablosu eksik (kartı yeniden çalıştırın)' ?></p>
    <p style="font-weight:600;color:<?= $seboGibHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $seboGibHazir ? '✓ İhracat faturası GİB işareti tablosu var' : '✗ İhracat faturası GİB işareti tablosu eksik (kartı yeniden çalıştırın)' ?></p>
    <p style="font-weight:600;color:<?= $seboYukGonHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $seboYukGonHazir ? '✓ Araç yükleme gönderim taslak tabloları var' : '✗ Araç yükleme gönderim taslak tabloları eksik (kartı yeniden çalıştırın)' ?></p>
    <p style="font-weight:600;color:<?= $seboDzHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $seboDzHazir ? '✓ SEBO kaydı düzeltme tablosu var' : '✗ SEBO kaydı düzeltme tablosu eksik (kartı yeniden çalıştırın)' ?></p>
    <p style="font-weight:600;color:<?= $seboFtrHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $seboFtrHazir ? '✓ İhracat faturası aynası var' : '✗ İhracat faturası aynası eksik (kartı yeniden çalıştırın)' ?></p>
    <p style="font-weight:600;color:<?= $seboMlyHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $seboMlyHazir ? '✓ Maliyet tanımları aynası var' : '✗ Maliyet tanımları aynası eksik (kartı yeniden çalıştırın)' ?></p>
    <p style="font-weight:600;color:<?= $seboHzrHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $seboHzrHazir ? '✓ Fatura hazırlama taslak tabloları var' : '✗ Fatura hazırlama taslak tabloları eksik (kartı yeniden çalıştırın)' ?></p>
    <p style="font-weight:600;color:<?= $seboTslEkHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $seboTslEkHazir ? '✓ Fatura taslağı ek alanları tablosu var' : '✗ Fatura taslağı ek alanları tablosu eksik (kartı yeniden çalıştırın)' ?></p>
    <p style="font-weight:600;color:<?= $seboTslEk2Hazir ? '#1f9d55' : '#c0392b' ?>;"><?= $seboTslEk2Hazir ? '✓ Fatura taslağı KDV / gönderim şekli / masraf / notlar tablosu var' : '✗ Fatura taslağı KDV / gönderim şekli / masraf / notlar tablosu eksik (kartı yeniden çalıştırın)' ?></p>
    <p style="font-weight:600;color:<?= $seboTslYukHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $seboTslYukHazir ? '✓ Fatura taslağının araç yüklemeleri tablosu var (bir faturaya birden çok yükleme)' : '✗ Fatura taslağının araç yüklemeleri tablosu eksik (kartı yeniden çalıştırın)' ?></p>
    <p style="font-weight:600;color:<?= $fakHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $fakHazir ? '✓ Alış faturası ekleme / düzeltme / silme tablosu kurulu (fatura_alis_kayitlari).' : '✗ fatura_alis_kayitlari eksik — Alış Faturaları salt okunur çalışır; butona basın (v752).' ?></p>
    <p style="font-weight:600;color:<?= $fskHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $fskHazir ? '✓ Satış faturası ekleme / düzeltme / silme tablosu kurulu (fatura_satis_kayitlari).' : '✗ fatura_satis_kayitlari eksik — Satış Faturaları salt okunur çalışır; butona basın (v754).' ?></p>
    <p style="font-weight:600;color:<?= $fikHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $fikHazir ? '✓ Sevk irsaliyesi ekleme / düzeltme / silme tablosu kurulu (fatura_irsaliye_kayitlari).' : '✗ fatura_irsaliye_kayitlari eksik — Sevk İrsaliyeleri eski ekleme formuyla çalışır, pencerede düzeltme ve silme kapalıdır; butona basın (v757).' ?></p>
    <p style="font-weight:600;color:<?= $seboFtrEkHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $seboFtrEkHazir ? '✓ İhracat faturası masraf / net tutar / notlar tablosu var' : '✗ İhracat faturası masraf / net tutar / notlar tablosu eksik (kartı yeniden çalıştırın)' ?></p>
    <p style="font-weight:600;color:<?= $seboAlsHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $seboAlsHazir ? '✓ Alış faturası aynası var' : '✗ Alış faturası aynası eksik (kartı yeniden çalıştırın)' ?></p>
    <p style="font-weight:600;color:<?= $seboAlsEkHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $seboAlsEkHazir ? '✓ Alış faturası nakliye / notlar / navlun kolonları var' : '✗ Alış faturası nakliye / notlar / navlun kolonları eksik (kartı yeniden çalıştırın)' ?></p>
    <p style="font-weight:600;color:<?= $seboStsEkHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $seboStsEkHazir ? '✓ Satış faturası nakliye / notlar / navlun kolonları var' : '✗ Satış faturası nakliye / notlar / navlun kolonları eksik (kartı yeniden çalıştırın)' ?></p>
    <p style="font-weight:600;color:<?= $seboSgHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $seboSgHazir ? '✓ Stok giriş fişi aynası var' : '✗ Stok giriş fişi aynası eksik (kartı yeniden çalıştırın)' ?></p>
    <p style="font-weight:600;color:<?= $seboKasaHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $seboKasaHazir ? '✓ Kasa fişi aynası var' : '✗ Kasa fişi aynası eksik (kartı yeniden çalıştırın)' ?></p>
    <p style="font-weight:600;color:<?= $seboKasaEkHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $seboKasaEkHazir ? '✓ Kasa fişi aynası ek kolonları (İlgi, MuhFişNo, M!) var' : '✗ Kasa fişi aynası ek kolonları eksik (kartı yeniden çalıştırın)' ?></p>
    <p style="font-weight:600;color:<?= $seboChHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $seboChHazir ? '✓ Cari hareketleri aynası var' : '✗ Cari hareketleri aynası eksik (kartı yeniden çalıştırın)' ?></p>
    <p style="font-weight:600;color:<?= $seboSfHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $seboSfHazir ? '✓ Satış faturası aynası var' : '✗ Satış faturası aynası eksik (kartı yeniden çalıştırın)' ?></p>
    <?php foreach ($seboEkHazir as $__ad => $__h): ?><p style="font-weight:600;color:<?= $__h ? '#1f9d55' : '#c0392b' ?>;"><?= $__h ? '✓ ' . h($__ad) . ' aynası var' : '✗ ' . h($__ad) . ' aynası eksik (kartı yeniden çalıştırın)' ?></p>
    <?php endforeach; ?>
    <form method="post" style="margin-top:12px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="sebo_kopru">
      <button type="submit" class="btn btn-primary">SEBO Köprüsü Tablolarını Oluştur</button>
    </form>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac('sebo-palet-esleme'); ?>
    <h2 style="margin-top:0;">SEBO Palet Eşleme</h2>
    <p style="color:#555;font-size:.9em;">
      Yalnız ekleyici migrasyon: <code>sebo_palet_bag</code> (SEBO palet fişi REF ↔ Palet Fişleri kaydı, durum ve önceki değerler),
      <code>sebo_palet_bag_satir</code> (SEBO detay satırı ↔ palet satırı) ve <code>sebo_palet_cop</code> (SEBO'da silinen fişlerin çöp kutusu, 30 gün) tablolarını ekler;
      <code>sebo_yukleme_kilit</code> (SEBO araç yüklemesindeki palet fişlerine konan "yüklendi" kilidinin kaydı ve önceki durumu), <code>sebo_palet_yeni</code> (Palet Fişleri'nde açılıp SEBO'ya yazılan yeni fiş) da bu karttadır
      ve <code>sebo_yukleme_kayit</code> (v686: SEBO araç yüklemesi REF ↔ Yükleme Planı başlık kaydı; Düzenle, Yazdır, Özet, Excel, Malzeme Çıkışı ve Kalan Palet düğmeleri bu kayıtla çalışır),
      <code>yerel_yukleme_kayit</code> ve <code>yerel_yukleme_palet</code> (v693: bizde palet fişlerinden açılan araç yükleme fişi ve ona alınan palet fişleri; Yeni araç yükleme fişi bu tablolar olmadan açılmaz)
      (ALTER ve yabancı anahtar YOK, mevcut veriye dokunmaz, SEBO'ya hiçbir şey yazmaz). Önce SEBO Köprüsü kartı çalışmış olmalı.
      Eşleştirici <strong>kapalı</strong> başlar; tablolar kurulsa bile Palet Fişleri'ne hiçbir şey yazılmaz, temiz geçiş ve ilk yüklemeden sonra yönetici açar.
      <?php if ($spe_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($spe_results as $sr): ?>
        <br>&nbsp;&nbsp;<?= h($sr['tablo']) ?>: <?= h($sr['durum']) ?> — <?= h($sr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <?php $speHazir = sebo_pe_hazir($pdo) && sebo_ye_hazir($pdo) && sebo_py_hazir($pdo) && sebo_yn_hazir($pdo) && syk_hazir($pdo) && yy_hazir($pdo); ?>
    <p style="font-weight:600;color:<?= $speHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $speHazir ? '✓ Eşleme tabloları var' : '✗ Eşleme tabloları eksik' ?></p>
    <form method="post" style="margin-top:12px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="sebo_palet_esleme">
      <button type="submit" class="btn btn-primary">SEBO Palet Eşleme Tablolarını Oluştur</button>
    </form>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac('kullanici-tercih'); ?>
    <h2 style="margin-top:0;">Kullanıcı Tercihleri</h2>
    <p style="color:#555;font-size:.9em;">
      Yalnız ekleyici migrasyon: <code>kullanici_tercihleri</code> tablosunu ekler (ALTER ve yabancı anahtar YOK, mevcut veriye dokunmaz).
      Palet Fişleri tablosunun sütun genişliği ve sırası gibi kullanıcıya özel arayüz tercihlerini <strong>kullanıcı bazında sunucuda</strong> saklar;
      hangi cihazdan girilirse aynı ayarlar gelir. Çalıştırılmazsa bu tercihler yalnız o tarayıcıda saklanır, diğer her şey aynen çalışır.
      <?php if ($kt_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($kt_results as $sr): ?>
        <br>&nbsp;&nbsp;<?= h($sr['tablo']) ?>: <?= h($sr['durum']) ?> — <?= h($sr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <?php $ktHazir = kt_hazir($pdo); ?>
    <p style="font-weight:600;color:<?= $ktHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $ktHazir ? '✓ Tablo var' : '✗ Tablo eksik' ?></p>
    <form method="post" style="margin-top:12px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="kullanici_tercih">
      <button type="submit" class="btn btn-primary">Kullanıcı Tercihleri Tablosunu Oluştur</button>
    </form>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac('ajanda'); ?>
    <h2 style="margin-top:0;">Ajanda</h2>
    <p style="color:#555;font-size:.9em;">
      Yalnız ekleyici migrasyon: <code>ajanda_kayitlar</code> tablosunu ekler (ALTER ve yabancı anahtar YOK, mevcut veriye dokunmaz, yeniden çalıştırmak güvenlidir).
      Kullanıcı Ayarları › Ajanda sayfasının kişisel görev / hatırlatma kayıtlarını saklar; her kayıt yalnız sahibi tarafından görülür.
      Çalıştırılmazsa Ajanda sayfası kurulum notu gösterir, diğer her şey aynen çalışır.
      <?php if ($aj_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($aj_results as $sr): ?>
        <br>&nbsp;&nbsp;<?= h($sr['tablo']) ?>: <?= h($sr['durum']) ?> — <?= h($sr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <?php $ajHazir = ajanda_hazir($pdo); ?>
    <p style="font-weight:600;color:<?= $ajHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $ajHazir ? '✓ Tablo var' : '✗ Tablo eksik' ?></p>
    <form method="post" style="margin-top:12px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="ajanda">
      <button type="submit" class="btn btn-primary">Ajanda Tablosunu Oluştur</button>
    </form>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac('palet-fisleri'); ?>
    <h2 style="margin-top:0;">Palet Fişleri</h2>
    <p style="color:#555;font-size:.9em;">
      Yalnız ekleyici migrasyon: <code>loading_pallets</code> tablosuna <code>aciklama1</code>, <code>aciklama2</code>, <code>mustahsil_id</code>,
      <code>mustahsil_ad</code>, <code>palet_stok_id</code> ve <code>kasa_stok_id</code> kolonlarını (ve <code>idx_lp_mustahsil</code>,
      <code>idx_lp_palet_stok</code>, <code>idx_lp_kasa_stok</code> indekslerini) ekler. Mevcut veriye dokunmaz, yabancı anahtar YOK, yeniden
      çalıştırmak güvenlidir. Çalıştırılmazsa Palet Fişleri sayfasında Müstahsil ve Palet / Kasa alanları pasif görünür, diğer her şey aynen çalışır
      (Palet / Kasa için ayrıca "Stok — Ambalaj tipi" kartı gerekir).
      Çalıştırmadan önce veritabanı yedeği alın.
      <?php if ($pf_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($pf_results as $sr): ?>
        <br>&nbsp;&nbsp;<?= h($sr['tablo']) ?>: <?= h($sr['durum']) ?> — <?= h($sr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <?php $pfHazir = palet_fisleri_hazir($pdo); ?>
    <p style="font-weight:600;color:<?= $pfHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $pfHazir ? '✓ Kolonlar var' : '✗ Kolonlar eksik' ?></p>
    <form method="post" style="margin-top:12px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="palet_fisleri">
      <button type="submit" class="btn btn-primary">Palet Fişleri Kolonlarını Ekle</button>
    </form>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac('yukleme-stok-sarf'); ?>
    <h2 style="margin-top:0;">Yükleme → Stok Kartları Sarf Bağı</h2>
    <p style="color:#555;font-size:.9em;">
      Yalnız ekleyici migrasyon: <code>pallet_materials</code> tablosuna <code>stok_kart_id</code> kolonunu ve
      <code>idx_pm_stok_kart</code> indeksini ekler. Mevcut veriye dokunmaz, yabancı anahtar YOK, yeniden çalıştırmak güvenlidir.
      Çalıştırılmazsa yükleme kayıtlarındaki kasa/palet sarf çıkışı (<code>kasa_stok_id</code>/<code>palet_stok_id</code>) yine çalışır,
      yalnız ek sarf malzemeleri (<code>pallet_materials</code>) yeni Stok Çıkış Fişleri'ne bağlanmaz.
      Çalıştırmadan önce veritabanı yedeği alın.
      <?php if ($ys_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($ys_results as $sr): ?>
        <br>&nbsp;&nbsp;<?= h($sr['tablo']) ?>: <?= h($sr['durum']) ?> — <?= h($sr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <?php $ysHazir = yukleme_stok_sarf_hazir($pdo); ?>
    <p style="font-weight:600;color:<?= $ysHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $ysHazir ? '✓ Kolon var' : '✗ Kolon eksik' ?></p>
    <form method="post" style="margin-top:12px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="yukleme_stok_sarf">
      <button type="submit" class="btn btn-primary">Sarf Stok Kolonunu Ekle</button>
    </form>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac('kantar-alanlari'); ?>
    <h2 style="margin-top:0;">Mal Kabul Alanları</h2>
    <p style="color:#555;font-size:.9em;">
      Yalnız ekleyici migrasyon: <code>kantar_fisleri</code> tablosuna <code>sofor</code>, <code>mal_sahibi</code>, <code>mustahsil</code>,
      <code>bahce</code>, <code>urun_fiyati</code> (Ürün Fiyatı) ve <code>grup_dagitim</code> (Gruplandırma: brüt kasaya / palete göre) kolonlarını ekler. Mevcut veriye dokunmaz, yabancı anahtar YOK, yeniden çalıştırmak güvenlidir. Çalıştırılmazsa Mal Kabul Fişi
      formunda eksik alanlar pasif görünür ve listede çıkmaz, gruplar kasaya göre hesaplanır, diğer her şey aynen çalışır. Çalıştırmadan önce veritabanı yedeği alın.
      <?php if ($kal_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($kal_results as $sr): ?>
        <br>&nbsp;&nbsp;<?= h($sr['tablo']) ?>: <?= h($sr['durum']) ?> — <?= h($sr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <?php $kalHazir = kantar_alanlari_hazir($pdo); ?>
    <p style="font-weight:600;color:<?= $kalHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $kalHazir ? '✓ Kolonlar var' : '✗ Kolonlar eksik' ?></p>
    <form method="post" style="margin-top:12px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="kantar_alanlari">
      <button type="submit" class="btn btn-primary">Mal Kabul Kolonlarını Ekle</button>
    </form>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac('stok'); ?>
    <h2 style="margin-top:0;">Stok (muhasebe)</h2>
    <p style="color:#555;font-size:.9em;">
      Yalnız ekleyici migrasyon: <code>stok_kartlar</code>, <code>stok_tanimlar</code>, <code>stok_fisler</code>, <code>stok_fis_satirlar</code> ve
      <code>stok_hareketler</code> tablolarını ekler (ALTER ve yabancı anahtar YOK, mevcut veriye dokunmaz) ve stok grubu / giriş-çıkış nedeni listesini
      bir kez tohumlar. Bu defter Ürün Stoğu (stok.php) ekranından bağımsızdır. Çalıştırılmazsa Stok sayfaları "kurulmamış" der,
      diğer sayfalar aynen çalışır.
      <?php if ($stok_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($stok_results as $sr): ?>
        <br>&nbsp;&nbsp;<?= h($sr['tablo']) ?>: <?= h($sr['durum']) ?> — <?= h($sr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <?php $stokHazir = stok_hazir($pdo); ?>
    <p style="font-weight:600;color:<?= $stokHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $stokHazir ? '✓ Tablolar var' : '✗ Tablolar eksik' ?></p>
    <form method="post" style="margin-top:12px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="stok">
      <button type="submit" class="btn btn-primary">Stok Tablolarını Oluştur</button>
    </form>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac('stok-ek'); ?>
    <h2 style="margin-top:0;">Stok — Ambalaj tipi · Dara · HKS ürün · Hızlı ekleme</h2>
    <p style="color:#555;font-size:.9em;">
      <code>stok_kartlar</code> tablosuna 5 kolon ekler — <code>ambalaj_tip_id</code> (INT), <code>birim_dara_kg</code> (DECIMAL 10,3),
      <code>hks_urun_id</code> (VARCHAR 40), <code>hks_urun_ad</code> (VARCHAR 150), <code>hizli</code> (TINYINT, varsayılan 0) — ve indekslerini kurar;
      kullanılmayan eski Tanımlar bağını (<code>md_id</code> + <code>idx_stk_md</code>) KALDIRIR; Ambalaj Tipi sistem tanımlarını (Kasa, Palet) eksikse ekler.
      Tekrar çalıştırmak güvenlidir (idempotent). Çalıştırılmazsa Stok Kartları bu alanlar olmadan aynen çalışır. Önce yukarıdaki Stok (muhasebe) kartı kurulu olmalı.
      <?php if ($stok_ek_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($stok_ek_results as $sr): ?>
        <br>&nbsp;&nbsp;<?= h($sr['adim']) ?>: <?= h($sr['durum']) ?> — <?= h($sr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <?php $stokEk = stok_hazir($pdo) ? stok_ek_durum($pdo) : ['hazir' => false, 'kolonlar' => false, 'indeksler' => false, 'md_id_yok' => false, 'tohum' => false]; ?>
    <p style="font-weight:600;color:<?= $stokEk['hazir'] ? '#1f9d55' : '#c0392b' ?>;"><?= $stokEk['hazir'] ? '✓ Kolonlar, indeksler ve Ambalaj Tipi tanımları hazır' : '✗ Eksik: ' . h(implode(', ', array_keys(array_filter(['kolonlar' => !$stokEk['kolonlar'], 'indeksler' => !$stokEk['indeksler'], 'eski md_id kaldırılmadı' => !$stokEk['md_id_yok'], 'ambalaj tipi tohumu' => !$stokEk['tohum']])))) ?></p>
    <form method="post" style="margin-top:12px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="stok_ek">
      <button type="submit" class="btn btn-primary">Stok Ek Alanlarını Kur</button>
    </form>
    <details style="margin-top:12px;">
      <summary style="cursor:pointer;color:#555;">ALTER SQL'lerini göster (phpMyAdmin için)</summary>
      <pre style="white-space:pre-wrap;background:#fff;padding:10px;border-radius:6px;overflow:auto;"><?php
        foreach (stok_ek_kolonlari() as [$skol, $stan]) { echo h("ALTER TABLE `stok_kartlar` ADD COLUMN `$skol` $stan;") . "\n"; }
        foreach (stok_ek_indeksleri() as $six => $skol) { echo h("CREATE INDEX `$six` ON `stok_kartlar` (`$skol`);") . "\n"; }
        echo h('ALTER TABLE `stok_kartlar` DROP INDEX `idx_stk_md`;') . "\n" . h('ALTER TABLE `stok_kartlar` DROP COLUMN `md_id`;') . "\n";
      ?></pre>
    </details>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac('stok-ihracat'); ?>
    <h2 style="margin-top:0;">Stok — İngilizce ad · GTİP No</h2>
    <p style="color:#555;font-size:.9em;">
      <code>stok_kartlar</code> tablosuna 2 isteğe bağlı kolon ekler — <code>ingilizce_ad</code> (VARCHAR 200, ürün/malzeme İngilizce adı) ve
      <code>gtip</code> (VARCHAR 12, yalnız ürün kartı için en çok 12 rakamlı GTİP numarası).
      Tekrar çalıştırmak güvenlidir (idempotent). Çalıştırılmazsa Stok Kartları bu alanlar olmadan aynen çalışır. Önce yukarıdaki Stok (muhasebe) kartı kurulu olmalı.
      <?php if ($stok_ihracat_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($stok_ihracat_results as $sr): ?>
        <br>&nbsp;&nbsp;<?= h($sr['adim']) ?>: <?= h($sr['durum']) ?> — <?= h($sr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <?php $stokIhracat = stok_hazir($pdo) ? stok_ihracat_durum($pdo) : ['hazir' => false, 'kolonlar' => false]; ?>
    <p style="font-weight:600;color:<?= $stokIhracat['hazir'] ? '#1f9d55' : '#c0392b' ?>;"><?= $stokIhracat['hazir'] ? '✓ İngilizce ad ve GTİP No kolonları hazır' : '✗ Eksik: stok_kartlar.ingilizce_ad / gtip' ?></p>
    <form method="post" style="margin-top:12px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="stok_ihracat">
      <button type="submit" class="btn btn-primary">Stok İhracat Alanlarını Kur</button>
    </form>
    <details style="margin-top:12px;">
      <summary style="cursor:pointer;color:#555;">ALTER SQL'lerini göster (phpMyAdmin için)</summary>
      <pre style="white-space:pre-wrap;background:#fff;padding:10px;border-radius:6px;overflow:auto;"><?php
        foreach (stok_ihracat_kolonlari() as [$skol, $stan]) { echo h("ALTER TABLE `stok_kartlar` ADD COLUMN `$skol` $stan;") . "\n"; }
      ?></pre>
    </details>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac('stok-giris-sebo'); ?>
    <h2 style="margin-top:0;">Stok Giriş, Transfer, Kasa ve Cari Fişleri — SEBO eşitleme · indirim</h2>
    <p style="color:#555;font-size:.9em;">
      Stok fişi satırlarına indirim oranı ekler (<code>stok_fis_satirlar.indirim_orani</code>) ve Stok Giriş Fişleri ile
      Transfer ve Kasa Fişleri'ni SEBO'dakilerle eşleyen <code>sebo_stok_giris_bag</code>, <code>sebo_transfer_bag</code>, <code>sebo_kasa_bag</code>, <code>sebo_dovizli_bag</code>, <code>sebo_dekont_bag</code> (Dövizli Cari Fişler ve Cari Dekontlar), <code>sebo_alis_fatura_bag</code>, <code>sebo_satis_fatura_bag</code> (Alış ve Satış Faturaları) ve <code>sebo_cek_bag</code> (çekler) tablolarını kurar;
      gelir ve gider kalemlerine cari bağlanabilmesi için <code>kasa_tanimlar.cari_id</code> kolonunu ekler. Tekrar çalıştırmak güvenlidir (idempotent); mevcut fişlere dokunmaz. Çalıştırılmazsa stok
      fişleri eskisi gibi çalışır. Kurmak eşitlemeyi AÇMAZ; anahtarı SEBO Gönderim › Ayarlar'dadır. Önce yukarıdaki Stok (muhasebe) kartı kurulu olmalı.
      <?php if ($stok_sebo_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($stok_sebo_results as $sr): ?>
        <br>&nbsp;&nbsp;<?= h($sr['adim']) ?>: <?= h($sr['durum']) ?> — <?= h($sr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <?php $stokSeboEksik = array_keys(array_filter(['stok_fis_satirlar.indirim_orani' => !stok_indirim_hazir($pdo), 'sebo_stok_giris_bag' => !stok_giris_sebo_bag_hazir($pdo), 'sebo_transfer_bag' => !stok_giris_sebo_bag_hazir($pdo, true, 'sebo_transfer_bag'), 'sebo_kasa_bag' => !stok_giris_sebo_bag_hazir($pdo, true, 'sebo_kasa_bag'), 'sebo_dovizli_bag' => !stok_giris_sebo_bag_hazir($pdo, true, 'sebo_dovizli_bag'), 'sebo_dekont_bag' => !stok_giris_sebo_bag_hazir($pdo, true, 'sebo_dekont_bag'), 'sebo_cek_bag' => !stok_giris_sebo_bag_hazir($pdo, true, 'sebo_cek_bag'), 'sebo_alis_fatura_bag' => !stok_giris_sebo_bag_hazir($pdo, true, 'sebo_alis_fatura_bag'), 'sebo_satis_fatura_bag' => !stok_giris_sebo_bag_hazir($pdo, true, 'sebo_satis_fatura_bag'),
        'stok_giris_kayitlari' => !stok_giris_kayit_hazir($pdo),
        'kasa_tanimlar.cari_id' => kasa_hazir($pdo) && !stok_giris_sebo_kalem_hazir($pdo)])); ?>
    <p style="font-weight:600;color:<?= $stokSeboEksik ? '#c0392b' : '#1f9d55' ?>;"><?= $stokSeboEksik ? '✗ Eksik: ' . h(implode(', ', $stokSeboEksik)) : '✓ İndirim kolonu ve SEBO bağ tabloları hazır' ?></p>
    <form method="post" style="margin-top:12px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="stok_giris_sebo">
      <button type="submit" class="btn btn-primary">Eşitleme Tablolarını Kur</button>
    </form>
    <details style="margin-top:12px;">
      <summary style="cursor:pointer;color:#555;">SQL'leri göster (phpMyAdmin için)</summary>
      <pre style="white-space:pre-wrap;background:#fff;padding:10px;border-radius:6px;overflow:auto;"><?php
        echo h("ALTER TABLE `stok_fis_satirlar` ADD COLUMN `indirim_orani` DECIMAL(5,2) NULL DEFAULT NULL;\nALTER TABLE `kasa_tanimlar` ADD COLUMN `cari_id` INT NULL DEFAULT NULL;\n" . implode(";\n", stok_giris_sebo_tablolar()) . ';');
      ?></pre>
    </details>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac('fatura'); ?>
    <h2 style="margin-top:0;">Fatura</h2>
    <p style="color:#555;font-size:.9em;">
      Yalnız ekleyici migrasyon: <code>fatura_belgeler</code>, <code>fatura_satirlar</code> ve <code>fatura_tanimlar</code> tablolarını ekler
      (ALTER ve yabancı anahtar YOK, mevcut veriye dokunmaz) ve KDV / tevkifat / stopaj / Bağ-Kur / istisna / seri / teslim şekli / açıklama şablonu
      tanımlarını bir kez tohumlar (oranlar ve kodlar mali müşavirle kontrol edilmeli). Fatura; Cari İşlemler ve Stok (muhasebe) tablolarını kullanır —
      onlar önce kurulmalıdır. Çalıştırılmazsa Fatura sayfaları "kurulmamış" der, diğer sayfalar aynen çalışır.
      <?php if ($fatura_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($fatura_results as $sr): ?>
        <br>&nbsp;&nbsp;<?= h($sr['tablo']) ?>: <?= h($sr['durum']) ?> — <?= h($sr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <?php $faturaOnkosul = array_values(array_filter([cari_hazir($pdo) ? null : 'Cari İşlemler', stok_hazir($pdo) ? null : 'Stok (muhasebe)'])); ?>
    <?php if ($faturaOnkosul): ?>
    <p style="color:#b7791f;font-size:.9em;">⚠ Önce şu kart(lar) çalıştırılmalı: <?= h(implode(', ', $faturaOnkosul)) ?> — tablolar kurulabilir ama Fatura sayfaları bu şemalar olmadan açılmaz.</p>
    <?php endif; ?>
    <?php $faturaHazir = fatura_hazir($pdo); ?>
    <p style="font-weight:600;color:<?= $faturaHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $faturaHazir ? '✓ Tablolar var' : '✗ Tablolar eksik' ?></p>
    <form method="post" style="margin-top:12px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="fatura">
      <button type="submit" class="btn btn-primary">Fatura Tablolarını Oluştur</button>
    </form>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac('kasa'); ?>
    <h2 style="margin-top:0;">Kasa</h2>
    <p style="color:#555;font-size:.9em;">
      Yalnız ekleyici migrasyon: <code>kasa_kartlar</code> (nakit kasa + banka hesabı), <code>kasa_hareketler</code> (değişmez defter) ve <code>kasa_tanimlar</code>
      (gelir / gider kalemleri) tablolarını ekler (ALTER ve yabancı anahtar YOK, mevcut veriye dokunmaz) ve gelir / gider kalemlerini bir kez tohumlar.
      Kasa; cari tahsilat / ödeme için Cari İşlemler tablolarını kullanır — önce o kart çalıştırılmalıdır.
      Çalıştırılmazsa Kasa sayfaları "kurulmamış" der, diğer sayfalar aynen çalışır.
      <?php if ($kasa_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($kasa_results as $sr): ?>
        <br>&nbsp;&nbsp;<?= h($sr['tablo']) ?>: <?= h($sr['durum']) ?> — <?= h($sr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <?php $kasaOnkosul = array_values(array_filter([cari_hazir($pdo) ? null : 'Cari İşlemler'])); ?>
    <?php if ($kasaOnkosul): ?>
    <p style="color:#b7791f;font-size:.9em;">⚠ Önce şu kart(lar) çalıştırılmalı: <?= h(implode(', ', $kasaOnkosul)) ?> — tablolar kurulabilir ama Kasa sayfaları bu şema olmadan açılmaz.</p>
    <?php endif; ?>
    <?php $kasaHazir = kasa_hazir($pdo); ?>
    <p style="font-weight:600;color:<?= $kasaHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $kasaHazir ? '✓ Tablolar var' : '✗ Tablolar eksik' ?></p>
    <form method="post" style="margin-top:12px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="kasa">
      <button type="submit" class="btn btn-primary">Kasa Tablolarını Oluştur</button>
    </form>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac('kasa-fis-ek'); ?>
    <h2 style="margin-top:0;">Kasa Fişi Ek Alanları</h2>
    <p style="color:#555;font-size:.9em;">
      Yalnız ekleyici migrasyon: Kasa Fişi penceresindeki Özel Kodu, Hareket Tipi ve Açıklama-2 kutularını saklayan
      <code>kasa_hareket_ek</code> tablosunu oluşturur, SEBO'dan okunmuş eski fişlerde bu kutuları doldurur.
      Mevcut kasa hareketlerine ve evrak numaralarına dokunmaz (ALTER ve yabancı anahtar YOK).
      Çalıştırılmazsa Kasa Fişleri hatasız açılır; Özel Kodu ve Hareket Tipi kutuları kapalı kalır, iptal edilmiş fiş ikinci kez silinemez.
      <?php if ($kasa_fis_ek_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($kasa_fis_ek_results as $sr): ?>
        <br>&nbsp;&nbsp;<?= h($sr['adim']) ?>: <?= h($sr['durum']) ?> — <?= h($sr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <?php $kasaFisOnkosul = !kasa_hazir($pdo); $kasaFisHazir = !$kasaFisOnkosul && kf_ek_hazir($pdo); $kasaOzelSeboHazir = $kasaFisHazir && kf_ek_ozel_sebo_hazir($pdo); ?>
    <?php if ($kasaFisOnkosul): ?>
    <p style="font-weight:600;color:#c0392b;">✗ Önce yukarıdaki "Kasa" kartını çalıştırın.</p>
    <?php else: ?>
    <p style="font-weight:600;color:<?= $kasaFisHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $kasaFisHazir ? '✓ Kasa fişi ek alanları hazır' : '✗ Kasa fişi ek alanları eksik' ?></p>
    <p style="font-weight:600;color:<?= $kasaOzelSeboHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $kasaOzelSeboHazir ? '✓ SEBO Özel Kodu eşitleme işareti (ozel_kodu_sebo) hazır' : '✗ SEBO Özel Kodu eşitleme işareti eksik (kartı yeniden çalıştırın)' ?></p>
    <?php endif; ?>
    <form method="post" style="margin-top:12px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="kasa_fis_ek">
      <button type="submit" class="btn btn-primary"<?= $kasaFisOnkosul ? ' disabled' : '' ?>>Kasa Fişi Ek Alanlarını Kur</button>
    </form>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac('doviz'); ?>
    <h2 style="margin-top:0;">Döviz &amp; Günlük Kurlar (TCMB)</h2>
    <p style="color:#555;font-size:.9em;">
      Yalnız ekleyici migrasyon: <code>doviz_tanimlar</code> (para birimi kartları) ve <code>doviz_kurlar</code> (günlük TCMB ve manuel kur kayıtları)
      tablolarını ekler (ALTER ve yabancı anahtar YOK, mevcut veriye dokunmaz) ve temel para birimlerini (TRY, USD, EUR, GBP, CHF, RUB, AED, SAR) bir kez tohumlar.
      Çalıştırılmazsa Döviz &amp; Kurlar sayfaları "kurulmamış" der, diğer sayfalar aynen çalışır.
      <?php if ($doviz_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($doviz_results as $sr): ?>
        <br>&nbsp;&nbsp;<?= h($sr['tablo']) ?>: <?= h($sr['durum']) ?> — <?= h($sr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <?php $dovizHazir = doviz_hazir($pdo); ?>
    <p style="font-weight:600;color:<?= $dovizHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $dovizHazir ? '✓ Tablolar var' : '✗ Tablolar eksik' ?></p>
    <form method="post" style="margin-top:12px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="doviz">
      <button type="submit" class="btn btn-primary">Döviz &amp; Kur Tablolarını Oluştur</button>
    </form>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac('ceksenet'); ?>
    <h2 style="margin-top:0;">Çek-Senet</h2>
    <p style="color:#555;font-size:.9em;">
      Yalnız ekleyici migrasyon: <code>ceksenet_kayitlar</code> (alınan / verilen çek ve senetler), <code>ceksenet_hareketler</code> (değişmez durum geçmişi) ve
      <code>ceksenet_tanimlar</code> (bankalar + çek karneleri) tablolarını ekler (ALTER ve yabancı anahtar YOK, mevcut veriye dokunmaz) ve bankaları bir kez tohumlar.
      Çek-Senet; cari dekontları için Cari İşlemler, tahsilat / ödeme için Kasa tablolarını kullanır — önce o kartlar çalıştırılmalıdır.
      Çalıştırılmazsa Çek-Senet sayfaları "kurulmamış" der, diğer sayfalar aynen çalışır.
      <?php if ($ceksenet_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($ceksenet_results as $sr): ?>
        <br>&nbsp;&nbsp;<?= h($sr['tablo']) ?>: <?= h($sr['durum']) ?> — <?= h($sr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <?php $csOnkosul = array_values(array_filter([cari_hazir($pdo) ? null : 'Cari İşlemler', kasa_hazir($pdo) ? null : 'Kasa'])); ?>
    <?php if ($csOnkosul): ?>
    <p style="color:#b7791f;font-size:.9em;">⚠ Önce şu kart(lar) çalıştırılmalı: <?= h(implode(', ', $csOnkosul)) ?> — tablolar kurulabilir ama Çek-Senet sayfaları bu şemalar olmadan açılmaz.</p>
    <?php endif; ?>
    <?php $csHazir = ceksenet_hazir($pdo); ?>
    <p style="font-weight:600;color:<?= $csHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $csHazir ? '✓ Tablolar var' : '✗ Tablolar eksik' ?></p>
    <form method="post" style="margin-top:12px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="ceksenet">
      <button type="submit" class="btn btn-primary">Çek-Senet Tablolarını Oluştur</button>
    </form>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac('puantaj-isaret'); ?>
    <h2 style="margin-top:0;">Puantaj İşaretleri</h2>
    <p style="color:#555;font-size:.9em;">
      Yalnız ekleyici migrasyon: <code>puantaj_isaretler</code> (Aylık Puantaj Çizelgesi › Personel sekmesinde elle gün işareti: Devamsız / Yıllık izin / Ücretsiz izin / Raporlu / Resmi tatil)
      tablosunu ekler (ALTER ve yabancı anahtar YOK, mevcut veriye dokunmaz). Çalıştırılmazsa çizelge eskisi gibi çalışır, yalnız işaretleme arayüzü gizli kalır.
      <?php if ($pi_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($pi_results as $sr): ?>
        <br>&nbsp;&nbsp;<?= h($sr['tablo']) ?>: <?= h($sr['durum']) ?> — <?= h($sr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <?php $piHazir = pi_hazir($pdo); ?>
    <p style="font-weight:600;color:<?= $piHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $piHazir ? '✓ Tablo var' : '✗ Tablo eksik' ?></p>
    <form method="post" style="margin-top:12px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="puantaj_isaret">
      <button type="submit" class="btn btn-primary">Puantaj İşaret Tablosunu Oluştur</button>
    </form>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac('puantaj-giris'); ?>
    <h2 style="margin-top:0;">Puantaj Girişi</h2>
    <p style="color:#555;font-size:.9em;">
      Yalnız ekleyici migrasyon: <code>puantaj_giris_kisiler</code> + <code>puantaj_giris_gunler</code> (Aylık Puantaj Çizelgesi › Puantaj Girişi sekmesi:
      kullanıcının kendi tanımladığı kişilere puantaj) tablolarını ekler; v562: kişi tablosuna «bağlı çavuş» için tek kolon
      <code>cavus_id</code> (INT, boş olabilir), v619: <code>iban</code> (VARCHAR(34), boş olabilir), v620: kimlik bilgileri <code>tc</code> (VARCHAR(11)),
      <code>dogum_tarihi</code> (DATE), <code>cinsiyet</code> (VARCHAR(1)), <code>medeni_hal</code> (VARCHAR(10)) — hepsi boş olabilir — ekler (yabancı anahtar YOK, mevcut veriye dokunmaz, tekrar çalıştırmak zararsızdır). PDKS/hakediş verisine yazmaz;
      yalnız çavuş adlarını okur. Çalıştırılmazsa sekme yalnız yöneticiye kurulum notuyla görünür; kolonlar eklenmezse «bağlı çavuş» / IBAN / kimlik alanları gizli kalır.
      <?php if ($pg_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($pg_results as $sr): ?>
        <br>&nbsp;&nbsp;<?= h($sr['tablo']) ?>: <?= h($sr['durum']) ?> — <?= h($sr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <?php $pgHazir = pg_hazir($pdo); $pgCavus = $pgHazir && pg_cavus_kolon_var($pdo); $pgIban = $pgHazir && pg_iban_kolon_var($pdo); $pgKimlik = $pgHazir && pg_kimlik_kolon_var($pdo); ?>
    <p style="font-weight:600;color:<?= $pgHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $pgHazir ? '✓ Tablolar var' : '✗ Tablolar eksik' ?></p>
    <?php if ($pgHazir): ?><p style="font-weight:600;color:<?= $pgCavus ? '#1f9d55' : '#c0392b' ?>;"><?= $pgCavus ? '✓ Bağlı çavuş kolonu var' : '✗ Bağlı çavuş kolonu eksik (aşağıdaki düğme ekler)' ?></p>
    <p style="font-weight:600;color:<?= $pgIban ? '#1f9d55' : '#c0392b' ?>;"><?= $pgIban ? '✓ IBAN kolonu var' : '✗ IBAN kolonu eksik (aşağıdaki düğme ekler)' ?></p>
    <p style="font-weight:600;color:<?= $pgKimlik ? '#1f9d55' : '#c0392b' ?>;"><?= $pgKimlik ? '✓ Kimlik bilgisi kolonları var (TC, doğum tarihi, cinsiyet, medeni hal)' : '✗ Kimlik bilgisi kolonları eksik (aşağıdaki düğme ekler)' ?></p><?php endif; ?>
    <form method="post" style="margin-top:12px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="puantaj_giris">
      <button type="submit" class="btn btn-primary">Puantaj Girişi Tablolarını Oluştur / Güncelle</button>
    </form>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac('siparis-odeme'); ?>
    <h2 style="margin-top:0;">Siparişler — OGL ödemeleri</h2>
    <p style="color:#555;font-size:.9em;">
      Yalnız ekleyici migrasyon: <code>siparis_odemeler</code> tablosunu ekler (yabancı anahtar YOK, mevcut veriye dokunmaz).
      Cari Döküm'deki Tahsilat bu tablodan beslenir. Çalıştırılmazsa ödeme girişi gizli kalır, Cari Döküm Tahsilat'ı 0 gösterir.
      <?php if ($siparis_od_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($siparis_od_results as $sr): ?>
        <br>&nbsp;&nbsp;<?= h($sr['tablo']) ?>: <?= h($sr['durum']) ?> — <?= h($sr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <?php $sipod = siparis_odeme_hazir($pdo); ?>
    <p style="font-weight:600;color:<?= $sipod ? '#1f9d55' : '#c0392b' ?>;"><?= $sipod ? '✓ Tablo var' : '✗ Tablo eksik' ?></p>
    <form method="post" style="margin-top:12px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="siparis_odeme">
      <button type="submit" class="btn btn-primary">Ödeme Tablosunu Oluştur</button>
    </form>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac('siparis-yurtici-gumruk'); ?>
    <h2 style="margin-top:0;">Siparişler — Yurt içi gümrük</h2>
    <p style="color:#555;font-size:.9em;">
      Yalnız ekleyici migrasyon: <code>siparis_sevkiyatlar</code> tablosuna bir boş (NULL) kolon ekler —
      <code>yurtici_gumruk</code> (VARCHAR 150). Mevcut veriye dokunmaz, yabancı anahtar YOK.
      Sevkiyat sayfasında elle girilen yurt içi gümrük için kullanılır ve Siparişler listesinde bu gösterilir
      (PO'daki gümrük yurt dışı gümrüğüdür). Çalıştırılmazsa alan gizli kalır, Siparişler aynen çalışır.
      <?php if ($siparis_yig_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($siparis_yig_results as $sr): ?>
        <br>&nbsp;&nbsp;<?= h($sr['adim']) ?>: <?= h($sr['durum']) ?> — <?= h($sr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <?php $sipyg = siparis_tablo_var($pdo, 'siparis_sevkiyatlar') && siparis_yurtici_gumruk_hazir($pdo); ?>
    <p style="font-weight:600;color:<?= $sipyg ? '#1f9d55' : '#c0392b' ?>;"><?= $sipyg ? '✓ Kolon var' : '✗ Kolon eksik' ?></p>
    <form method="post" style="margin-top:12px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="siparis_yurtici_gumruk">
      <button type="submit" class="btn btn-primary">Yurt İçi Gümrük Alanını Ekle</button>
    </form>
    <details style="margin-top:12px;">
      <summary style="cursor:pointer;color:#555;">ALTER SQL'ini göster (phpMyAdmin için)</summary>
      <pre style="white-space:pre-wrap;background:#fff;padding:10px;border-radius:6px;overflow:auto;"><?php
        foreach (siparis_yurtici_gumruk_kolonlari() as [$skol, $stan]) { echo h("ALTER TABLE `siparis_sevkiyatlar` ADD COLUMN `$skol` $stan;") . "\n"; }
      ?></pre>
    </details>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac('siparis-evrak-gecis'); ?>
    <h2 style="margin-top:0;">Siparişler — Evrak takımı adımı (tek seferlik veri geçişi)</h2>
    <p style="color:#555;font-size:.9em;">
      v400 öncesinde "Mail gönderildi" ile kapanmış sevkiyatlar, yeni "📦 Evrak takımı" adımı gelince kapalı sayılmaz,
      "Evrak takımı bekleyen" bölümüne düşerdi. Bu işlem onları Kapanan Sevkiyatlar'a ("📦 Evrak takımı") taşır.
      v400'den sonra "Mail gönderildi" işaretlenenlere DOKUNMAZ (ayrım tarihten değil, mail kaydındaki işaretten yapılır).
      Şema değişmez; her sevkiyata zaman çizelgesi satırı, topluca tek özet audit yazılır. Geri alma: sevkiyat sayfasında
      "⇄ Durumu değiştir" (gerekçeyle). Test ve canlı sitede ayrı ayrı basılır.
      <?php if ($siparis_eg_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php if (!empty($siparis_eg_result['ok'])): ?>
          <?= (int)$siparis_eg_result['adet'] ?> sevkiyat taşındı, kalan <?= (int)$siparis_eg_result['kalan'] ?>
        <?php else: ?>
          <?= h((string)($siparis_eg_result['hata'] ?? 'Geçiş yapılamadı.')) ?>
        <?php endif; ?>
      <?php endif; ?>
    </p>
    <?php
      $sipegTablo = siparis_tablo_var($pdo, 'siparis_sevkiyatlar') && siparis_tablo_var($pdo, 'siparis_olaylar');
      $sipegSay   = $sipegTablo ? siparis_evrak_gecis_say($pdo) : 0;
    ?>
    <?php if (!$sipegTablo): ?>
      <p style="font-weight:600;color:#c0392b;">✗ Önce Sipariş tablolarını oluşturun</p>
    <?php elseif ($sipegSay < 0): ?>
      <p style="font-weight:600;color:#c0392b;">✗ Aday listesi okunamadı</p>
    <?php elseif ($sipegSay === 0): ?>
      <p style="font-weight:600;color:#1f9d55;">✓ Taşınacak sevkiyat yok</p>
    <?php else: ?>
      <p style="font-weight:600;color:#c0392b;">✗ <?= (int)$sipegSay ?> sevkiyat taşınmayı bekliyor</p>
      <details style="margin-top:8px;">
        <summary style="cursor:pointer;color:#555;">İlk 50 aday</summary>
        <ul style="margin:8px 0 0 18px;">
          <?php foreach (siparis_evrak_gecis_adaylar($pdo, 50) as $sipegA): ?>
            <li><?= h((string)$sipegA['order_ref']) ?> · <?= (string)$sipegA['mail_gonderildi_at'] !== '' ? h((string)$sipegA['mail_gonderildi_at']) : 'tarih yok' ?><?= (string)$sipegA['deleted_at'] !== '' ? ' (silinmiş)' : '' ?></li>
          <?php endforeach; ?>
        </ul>
      </details>
      <form method="post" style="margin-top:12px;">
        <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
        <input type="hidden" name="ne" value="siparis_evrak_gecis">
        <button type="submit" class="btn btn-primary"><?= (int)$sipegSay ?> sevkiyatı Kapanan'a taşı</button>
      </form>
    <?php endif; ?>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac(''); ?>
    <h2 style="margin-top:0;">Faz 9D — Hakediş Düzeltme / Mahsup</h2>
    <p style="color:#555;font-size:.9em;">
      Yalnız ekleyici migrasyon: <code>foreman_entitlement_adjustments</code> tablosunu ekler.
      Faz 1-9C tablolarına (foreman_daily_entitlements dahil) HİÇ DOKUNMAZ — KESİN hakedişler
      bu migrasyondan SONRA da AYNEN değişmeden kalır. Cari bakiye/ekstre bu tablodan ve
      KESİN hakediş + GEÇERLİ ödemeden CANLI türetilir; ikinci bir mutasyona açık defter YOK.
      <?php if ($pdks_faz9d_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($pdks_faz9d_results as $p9r): ?>
        <br>&nbsp;&nbsp;<?= h($p9r['tablo']) ?>: <?= h($p9r['durum']) ?> — <?= h($p9r['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <div class="table-wrap">
      <table class="table">
        <thead><tr><th>Tablo</th><th>Durum</th></tr></thead>
        <tbody>
        <?php foreach (array_keys(pdks_faz9d_tablolar()) as $p9t):
          $p9e = pdks_faz9d_tablo_var($pdo, $p9t); ?>
          <tr>
            <td><?= h($p9t) ?></td>
            <td style="color:<?= $p9e ? '#1f9d55' : '#c0392b' ?>;font-weight:600;">
              <?= $p9e ? '✓ Var' : '✗ Eksik' ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <form method="post" style="margin-top:16px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="pdks_faz9d">
      <button type="submit" class="btn btn-primary">Faz 9D Düzeltme Tablolarını Oluştur</button>
    </form>
    <details style="margin-top:12px;">
      <summary style="cursor:pointer;color:#555;">CREATE TABLE SQL'lerini göster (phpMyAdmin için)</summary>
      <pre style="white-space:pre-wrap;background:#fff;padding:10px;border-radius:6px;overflow:auto;"><?php
        foreach (pdks_faz9d_tablolar() as $p9sql) { echo h($p9sql) . ";\n\n"; }
      ?></pre>
    </details>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac(''); ?>
    <h2 style="margin-top:0;">Çavuş Ücreti — Günlük Ücret Tablosu (Faz 8B eki)</h2>
    <p style="color:#555;font-size:.9em;">
      Yalnız ekleyici migrasyon: <code>foreman_daily_rates</code> tablosunu ekler.
      Çavuşun kendi günlük çalışma ücreti — ZORUNLU DEĞİL, girilirse o gün otomatik
      hakedişe/rapora/cariye yansır. Faz 8B'nin genel hazır-mı kontrolüne BİLEREK
      EKLENMEZ; bu migrasyon çalıştırılmasa da mevcut Faz 8B AYNEN çalışır.
      <?php if ($pdks_cavus_ucret_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($pdks_cavus_ucret_results as $pcr): ?>
        <br>&nbsp;&nbsp;<?= h($pcr['tablo']) ?>: <?= h($pcr['durum']) ?> — <?= h($pcr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <div class="table-wrap">
      <table class="table">
        <thead><tr><th>Tablo</th><th>Durum</th></tr></thead>
        <tbody>
        <?php foreach (array_keys(pdks_faz8b_cavus_ucret_tablolar()) as $pct):
          $pce = pdks_faz8b_cavus_ucret_tablo_var($pdo, $pct); ?>
          <tr>
            <td><?= h($pct) ?></td>
            <td style="color:<?= $pce ? '#1f9d55' : '#c0392b' ?>;font-weight:600;">
              <?= $pce ? '✓ Var' : '✗ Eksik' ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <form method="post" style="margin-top:16px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="pdks_cavus_ucret">
      <button type="submit" class="btn btn-primary">Çavuş Ücreti Tablosunu Oluştur</button>
    </form>
    <details style="margin-top:12px;">
      <summary style="cursor:pointer;color:#555;">CREATE TABLE SQL'lerini göster (phpMyAdmin için)</summary>
      <pre style="white-space:pre-wrap;background:#fff;padding:10px;border-radius:6px;overflow:auto;"><?php
        foreach (pdks_faz8b_cavus_ucret_tablolar() as $pcsql) { echo h($pcsql) . ";\n\n"; }
      ?></pre>
    </details>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac(''); ?>
    <h2 style="margin-top:0;">Servis Ücreti (v299)</h2>
    <p style="color:#555;font-size:.9em;">
      Yalnız ekleyici migrasyon: <code>foreman_service_rates</code> (çavuş bazında Büyük/Küçük servis
      fiyatı, tarihli) ve <code>daily_session_services</code> (mesaiye eklenen servis adetleri) tablolarını
      ekler. Mevcut tablolara ALTER YOK. Kurulmazsa Servis Ücreti özelliği gizli kalır, hakediş eskisi gibi çalışır.
      <?php if ($pdks_servis_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($pdks_servis_results as $psr): ?>
        <br>&nbsp;&nbsp;<?= h($psr['tablo']) ?>: <?= h($psr['durum']) ?> — <?= h($psr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <div class="table-wrap">
      <table class="table">
        <thead><tr><th>Tablo</th><th>Durum</th></tr></thead>
        <tbody>
        <?php foreach (array_keys(pdks_servis_tablolar()) as $pst):
          $pse = pdks_servis_tablo_var($pdo, $pst); ?>
          <tr>
            <td><?= h($pst) ?></td>
            <td style="color:<?= $pse ? '#1f9d55' : '#c0392b' ?>;font-weight:600;">
              <?= $pse ? '✓ Var' : '✗ Eksik' ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <form method="post" style="margin-top:16px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="pdks_servis">
      <button type="submit" class="btn btn-primary">Servis Ücreti Tablolarını Oluştur</button>
    </form>
    <details style="margin-top:12px;">
      <summary style="cursor:pointer;color:#555;">CREATE TABLE SQL'lerini göster (phpMyAdmin için)</summary>
      <pre style="white-space:pre-wrap;background:#fff;padding:10px;border-radius:6px;overflow:auto;"><?php
        foreach (pdks_servis_tablolar() as $pssql) { echo h($pssql) . ";\n\n"; }
      ?></pre>
    </details>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac('servis-odeme'); ?>
    <h2 style="margin-top:0;">Servis Ödemeleri (v532)</h2>
    <p style="color:#555;font-size:.9em;">
      Yalnız ekleyici migrasyon: <code>servis_odemeleri</code> (servisçiye yapılan ödemeler; değişmez, yalnız gerekçeli iptal).
      Servis Hesabı sayfasının ödeme/bakiye bölümü bu tabloya bağlıdır; kurulmazsa o bölüm gizli kalır, günlük döküm çalışır.
      <?php if ($pdks_sodeme_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($pdks_sodeme_results as $psr): ?>
        <br>&nbsp;&nbsp;<?= h($psr['tablo']) ?>: <?= h($psr['durum']) ?> — <?= h($psr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <p style="font-weight:600;color:<?= pdks_servis_odeme_hazir($pdo) ? '#1f9d55' : '#c0392b' ?>;">
      servis_odemeleri: <?= pdks_servis_odeme_hazir($pdo) ? '✓ Var' : '✗ Eksik' ?></p>
    <form method="post" style="margin-top:12px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="pdks_servis_odeme">
      <button type="submit" class="btn btn-primary">Servis Ödemeleri Tablosunu Oluştur</button>
    </form>
    <details style="margin-top:12px;">
      <summary style="cursor:pointer;color:#555;">CREATE TABLE SQL'ini göster (phpMyAdmin için)</summary>
      <pre style="white-space:pre-wrap;background:#fff;padding:10px;border-radius:6px;overflow:auto;"><?php
        foreach (pdks_servis_odeme_tablolar() as $pssql) { echo h($pssql) . ";\n\n"; }
      ?></pre>
    </details>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac(''); ?>
    <h2 style="margin-top:0;">Fiyat Dönemi Saatleri + Çift Yevmiye (v299)</h2>
    <p style="color:#555;font-size:.9em;">
      Yalnız ekleyici migrasyon: <code>foreman_worker_rates</code>'e 5 nullable kolon ekler
      (Tam saati, Yarım saati — bilgi, FM başlangıcı, Çift eşiği, Çift ücret). Değer girilmeyen fiyat
      dönemlerinde davranış AYNEN sürer (Tam eşiği = mesainin normal süresi, çift yok).
      Faz 8B'nin genel hazır-mı kontrolüne (<code>pdks_faz8b_sema_hazir()</code>) BİLEREK EKLENMEZ.
      <?php if ($pdks_saat_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($pdks_saat_results as $psr): ?>
        <br>&nbsp;&nbsp;<?= h($psr['adim']) ?>: <?= h($psr['durum']) ?> — <?= h($psr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <div class="table-wrap">
      <table class="table">
        <thead><tr><th>Kolon</th><th>Durum</th></tr></thead>
        <tbody>
        <?php $psTablo = pdks_faz8b_tablo_var($pdo, 'foreman_worker_rates');
        foreach (pdks_faz8b_saat_kolonlari() as [$psk, $pstanim]):
          $pse = $psTablo && pdks_faz8b_kolon_var($pdo, 'foreman_worker_rates', $psk); ?>
          <tr>
            <td>foreman_worker_rates.<?= h($psk) ?> <small>(<?= h($pstanim) ?>)</small></td>
            <td style="color:<?= $pse ? '#1f9d55' : '#c0392b' ?>;font-weight:600;">
              <?= $pse ? '✓ Var' : '✗ Eksik' ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <form method="post" style="margin-top:16px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="pdks_saat">
      <button type="submit" class="btn btn-primary">Saat / Çift Yevmiye Kolonlarını Ekle</button>
    </form>
    <details style="margin-top:12px;">
      <summary style="cursor:pointer;color:#555;">ALTER TABLE SQL'lerini göster (phpMyAdmin için)</summary>
      <pre style="white-space:pre-wrap;background:#fff;padding:10px;border-radius:6px;overflow:auto;"><?php
        foreach (pdks_faz8b_saat_kolonlari() as [$psk, $pstanim]) { echo h("ALTER TABLE `foreman_worker_rates` ADD COLUMN `{$psk}` {$pstanim};") . "\n"; }
      ?></pre>
    </details>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac('rampaci-yevmiye'); ?>
    <h2 style="margin-top:0;">Rampacı Yevmiye Alanı (v463)</h2>
    <p style="color:#555;font-size:.9em;">
      Yalnız ekleyici migrasyon: <code>daily_worker_work_periods</code>'e 1 nullable kolon ekler
      (<code>yevmiye_adedi</code> — NULL = saat bazlı, bugünkü davranış). Fiş Excel'inde «Rampacı Kişi» + «Rampacı Yevmiye» dolu fişler
      bu alanla yazılır; ödeme = yevmiye adedi × çavuşun Rampacı <b>Tam günlük</b> ücreti. Kolon kurulmadan yevmiyeli Rampacı fişleri
      <b>yazılmaz</b> (net hata, diğer fişler etkilenmez); kiosk / saat bazlı Rampacı kaydı etkilenmez.
      Faz 8B'nin genel hazır-mı kontrolüne (<code>pdks_faz8b_sema_hazir()</code>) BİLEREK EKLENMEZ.
      <?php if ($pdks_yevmiye_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($pdks_yevmiye_results as $pyr): ?>
        <br>&nbsp;&nbsp;<?= h($pyr['adim']) ?>: <?= h($pyr['durum']) ?> — <?= h($pyr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <div class="table-wrap">
      <table class="table">
        <thead><tr><th>Kolon</th><th>Durum</th></tr></thead>
        <tbody>
        <?php $pyTablo = pdks_faz8b_tablo_var($pdo, PDKS_YEVMIYE_TABLO);
        foreach (pdks_yevmiye_kolon_tanimi() as [$pyk, $pytanim]):
          $pye = $pyTablo && pdks_faz8b_kolon_var($pdo, PDKS_YEVMIYE_TABLO, $pyk); ?>
          <tr>
            <td><?= h(PDKS_YEVMIYE_TABLO) ?>.<?= h($pyk) ?> <small>(<?= h($pytanim) ?>)</small></td>
            <td style="color:<?= $pye ? '#1f9d55' : '#c0392b' ?>;font-weight:600;">
              <?= $pye ? '✓ Var' : '✗ Eksik' ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <form method="post" style="margin-top:16px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="pdks_yevmiye">
      <button type="submit" class="btn btn-primary">Rampacı Yevmiye Kolonunu Ekle</button>
    </form>
    <details style="margin-top:12px;">
      <summary style="cursor:pointer;color:#555;">ALTER TABLE SQL'ini göster (phpMyAdmin için)</summary>
      <pre style="white-space:pre-wrap;background:#fff;padding:10px;border-radius:6px;overflow:auto;"><?php
        foreach (pdks_yevmiye_kolon_tanimi() as [$pyk, $pytanim]) { echo h('ALTER TABLE `' . PDKS_YEVMIYE_TABLO . "` ADD COLUMN `{$pyk}` {$pytanim};") . "\n"; }
      ?></pre>
    </details>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac('cift-yevmiye'); ?>
    <h2 style="margin-top:0;">Çift Yevmiye Alanı (v503)</h2>
    <p style="color:#555;font-size:.9em;">
      Yalnız ekleyici migrasyon: <code>daily_worker_work_periods</code>'e 1 nullable kolon ekler
      (<code>cift_yevmiye</code> — NULL = çift değil, bugünkü davranış). İşaretli kişi-gün ödemesi = işçi tipinin
      <b>Tam günlük</b> ücreti × 2. Kolon kurulmadan çift yevmiye işaretlenemez (net hata). Faz 8B'nin genel
      hazır-mı kontrolüne BİLEREK EKLENMEZ.
      <?php if ($pdks_cift_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($pdks_cift_results as $pcr): ?>
        <br>&nbsp;&nbsp;<?= h($pcr['adim']) ?>: <?= h($pcr['durum']) ?> — <?= h($pcr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <div class="table-wrap">
      <table class="table">
        <thead><tr><th>Kolon</th><th>Durum</th></tr></thead>
        <tbody>
        <?php $pcTablo = pdks_faz8b_tablo_var($pdo, PDKS_CIFT_TABLO);
        foreach (pdks_cift_kolon_tanimi() as [$pck, $pctanim]):
          $pce = $pcTablo && pdks_faz8b_kolon_var($pdo, PDKS_CIFT_TABLO, $pck); ?>
          <tr>
            <td><?= h(PDKS_CIFT_TABLO) ?>.<?= h($pck) ?> <small>(<?= h($pctanim) ?>)</small></td>
            <td style="color:<?= $pce ? '#1f9d55' : '#c0392b' ?>;font-weight:600;"><?= $pce ? '✓ Var' : '✗ Eksik' ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <form method="post" style="margin-top:16px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="pdks_cift">
      <button type="submit" class="btn btn-primary">Çift Yevmiye Kolonunu Ekle</button>
    </form>
    <details style="margin-top:12px;">
      <summary style="cursor:pointer;color:#555;">ALTER TABLE SQL'ini göster (phpMyAdmin için)</summary>
      <pre style="white-space:pre-wrap;background:#fff;padding:10px;border-radius:6px;overflow:auto;"><?php
        foreach (pdks_cift_kolon_tanimi() as [$pck, $pctanim]) { echo h('ALTER TABLE `' . PDKS_CIFT_TABLO . "` ADD COLUMN `{$pck}` {$pctanim};") . "\n"; }
      ?></pre>
    </details>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac('uretim'); ?>
    <h2 style="margin-top:0;">Günlük Üretim Tabloları (v507)</h2>
    <p style="color:#555;font-size:.9em;">
      Yalnız ekleyici migrasyon: <code>uretim_gunluk</code> (gün + depo başına işlenen net kg / kasa / palet) ve
      <code>uretim_gunluk_kalem</code> (Excel'deki ürün satırları). Mevcut hiçbir tabloya dokunulmaz. Kurulmadan
      «Günlük Üretim» sayfaları net bir uyarı gösterir.
      <?php if ($uretim_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($uretim_results as $ur): ?>
        <br>&nbsp;&nbsp;<?= h($ur['adim']) ?>: <?= h($ur['durum']) ?> — <?= h($ur['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <div class="table-wrap">
      <table class="table">
        <thead><tr><th>Tablo</th><th>Durum</th></tr></thead>
        <tbody>
        <?php foreach (array_keys(uretim_tablolar()) as $utab): $ue = uretim_tablo_var($pdo, $utab); ?>
          <tr>
            <td><?= h($utab) ?></td>
            <td style="color:<?= $ue ? '#1f9d55' : '#c0392b' ?>;font-weight:600;"><?= $ue ? '✓ Var' : '✗ Eksik' ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <form method="post" style="margin-top:16px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="uretim">
      <button type="submit" class="btn btn-primary">Günlük Üretim Tablolarını Kur</button>
    </form>
    <details style="margin-top:12px;">
      <summary style="cursor:pointer;color:#555;">CREATE TABLE SQL'ini göster (phpMyAdmin için)</summary>
      <pre style="white-space:pre-wrap;background:#fff;padding:10px;border-radius:6px;overflow:auto;"><?php
        foreach (uretim_tablolar() as $usql) echo h($usql) . ";\n\n";
      ?></pre>
    </details>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac(''); ?>
    <h2 style="margin-top:0;">Çavuş Ücreti Yöntem B — Dönem Kapanış Tabloları (N kişi-gün = 1 hakediş)</h2>
    <p style="color:#555;font-size:.9em;">
      Yalnız ekleyici migrasyon: <code>foreman_rate_method_log</code>, <code>foreman_period_closures</code>,
      <code>foreman_period_closure_items</code> tablolarını ekler; eski kurulumda <code>foreman_rate_method_log.unit_size</code>
      kolonunu (v297 — çavuş bazında "kaç kişi-gün = 1 hakediş", NULL = 25) ekler. Önkoşul: Hakediş ve Cari Hesap
      tabloları (foreman_daily_entitlements, foreman_payments) — bunlar yoksa hiçbir tablo oluşturulmaz.
      Faz 8B'nin genel hazır-mı kontrolüne (<code>pdks_faz8b_sema_hazir()</code>) BİLEREK EKLENMEZ.
      <?php if ($pdks_cavus_b_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($pdks_cavus_b_results as $pbr): ?>
        <br>&nbsp;&nbsp;<?= h($pbr['tablo']) ?>: <?= h($pbr['durum']) ?> — <?= h($pbr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <div class="table-wrap">
      <table class="table">
        <thead><tr><th>Tablo</th><th>Durum</th></tr></thead>
        <tbody>
        <?php foreach (array_keys(pdks_faz8b_cavus_ucret_b_tablolar()) as $pbt):
          $pbe = pdks_faz8b_cavus_ucret_b_tablo_var($pdo, $pbt); ?>
          <tr>
            <td><?= h($pbt) ?></td>
            <td style="color:<?= $pbe ? '#1f9d55' : '#c0392b' ?>;font-weight:600;">
              <?= $pbe ? '✓ Var' : '✗ Eksik' ?>
            </td>
          </tr>
        <?php endforeach; ?>
        <?php $pbk = pdks_faz8b_cavus_ucret_b_birim_kolonu_var($pdo); ?>
          <tr>
            <td>foreman_rate_method_log.unit_size <small>(kolon, v297)</small></td>
            <td style="color:<?= $pbk ? '#1f9d55' : '#c0392b' ?>;font-weight:600;">
              <?= $pbk ? '✓ Var' : '✗ Eksik' ?>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
    <form method="post" style="margin-top:16px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="pdks_cavus_b">
      <button type="submit" class="btn btn-primary">Yöntem B Tablolarını Oluştur</button>
    </form>
    <details style="margin-top:12px;">
      <summary style="cursor:pointer;color:#555;">CREATE TABLE SQL'lerini göster (phpMyAdmin için)</summary>
      <pre style="white-space:pre-wrap;background:#fff;padding:10px;border-radius:6px;overflow:auto;"><?php
        foreach (pdks_faz8b_cavus_ucret_b_tablolar() as $pbsql) { echo h($pbsql) . ";\n\n"; }
      ?></pre>
    </details>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac(''); ?>
    <h2 style="margin-top:0;">Günlük İşçi Tabloları (Çavuş / İşçi Kart Havuzu — Faz 1)</h2>
    <p style="color:#555;font-size:.9em;">
      Kalıcı personel PDKS'inden AYRI: <code>foremen</code>, <code>worker_types</code>, <code>worker_cards</code>.
      Additive-only — mevcut hiçbir tabloya ALTER/DROP uygulamaz.
      <?php if ($pdks_gunluk_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($pdks_gunluk_results as $pgr): ?>
        <br>&nbsp;&nbsp;<?= h($pgr['tablo']) ?>: <?= h($pgr['durum']) ?> — <?= h($pgr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <div class="table-wrap">
      <table class="table">
        <thead><tr><th>Tablo</th><th>Durum</th></tr></thead>
        <tbody>
        <?php foreach (array_keys(pdks_gunluk_tablolar()) as $pgt):
          $pge = pdks_gunluk_tablo_var($pdo, $pgt); ?>
          <tr>
            <td><?= h($pgt) ?></td>
            <td style="color:<?= $pge ? '#1f9d55' : '#c0392b' ?>;font-weight:600;">
              <?= $pge ? '✓ Var' : '✗ Eksik' ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <form method="post" style="margin-top:16px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="pdks_gunluk">
      <button type="submit" class="btn btn-primary">Günlük İşçi Tablolarını Oluştur</button>
    </form>
    <details style="margin-top:12px;">
      <summary style="cursor:pointer;color:#555;">CREATE TABLE SQL'lerini göster (phpMyAdmin için)</summary>
      <pre style="white-space:pre-wrap;background:#fff;padding:10px;border-radius:6px;overflow:auto;"><?php
        foreach (pdks_gunluk_tablolar() as $pgsql) { echo h($pgsql) . ";\n\n"; }
      ?></pre>
    </details>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac(''); ?>
    <h2 style="margin-top:0;">Hakediş Tabloları (Çavuş Fiyatları / Hakediş — Faz 4)</h2>
    <p style="color:#555;font-size:.9em;">
      <code>foreman_worker_rates</code>, <code>foreman_daily_entitlements</code>,
      <code>foreman_daily_entitlement_lines</code>. Additive-only — Faz 1-3
      tablolarına (foremen/worker_types/daily_work_sessions/daily_worker_card_events)
      HİÇ DOKUNMAZ, yalnız KENDİ üç yeni tablosunu ekler.
      <?php if ($pdks_hakedis_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($pdks_hakedis_results as $phr): ?>
        <br>&nbsp;&nbsp;<?= h($phr['tablo']) ?>: <?= h($phr['durum']) ?> — <?= h($phr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <div class="table-wrap">
      <table class="table">
        <thead><tr><th>Tablo</th><th>Durum</th></tr></thead>
        <tbody>
        <?php foreach (array_keys(pdks_hakedis_tablolar()) as $pht):
          $phe = pdks_hakedis_tablo_var($pdo, $pht); ?>
          <tr>
            <td><?= h($pht) ?></td>
            <td style="color:<?= $phe ? '#1f9d55' : '#c0392b' ?>;font-weight:600;">
              <?= $phe ? '✓ Var' : '✗ Eksik' ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <form method="post" style="margin-top:16px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="pdks_hakedis">
      <button type="submit" class="btn btn-primary">Hakediş Tablolarını Oluştur</button>
    </form>
    <details style="margin-top:12px;">
      <summary style="cursor:pointer;color:#555;">CREATE TABLE SQL'lerini göster (phpMyAdmin için)</summary>
      <pre style="white-space:pre-wrap;background:#fff;padding:10px;border-radius:6px;overflow:auto;"><?php
        foreach (pdks_hakedis_tablolar() as $phsql) { echo h($phsql) . ";\n\n"; }
      ?></pre>
    </details>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac(''); ?>
    <h2 style="margin-top:0;">Cari Hesap Tabloları (Çavuş Ödeme / Cari — Faz 5)</h2>
    <p style="color:#555;font-size:.9em;">
      <code>foreman_payments</code>. Additive-only — Faz 1-4 tablolarına
      (foremen/.../foreman_daily_entitlements) HİÇ DOKUNMAZ, yalnız KENDİ
      tek yeni tablosunu ekler. Bakiye/ekstre bu tablodan ve KESİN
      hakedişten CANLI türetilir — ikinci bir mutasyona açık defter YOK.
      <?php if ($pdks_cari_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($pdks_cari_results as $pcr): ?>
        <br>&nbsp;&nbsp;<?= h($pcr['tablo']) ?>: <?= h($pcr['durum']) ?> — <?= h($pcr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <div class="table-wrap">
      <table class="table">
        <thead><tr><th>Tablo</th><th>Durum</th></tr></thead>
        <tbody>
        <?php foreach (array_keys(pdks_cari_tablolar()) as $pct):
          $pce = pdks_cari_tablo_var($pdo, $pct); ?>
          <tr>
            <td><?= h($pct) ?></td>
            <td style="color:<?= $pce ? '#1f9d55' : '#c0392b' ?>;font-weight:600;">
              <?= $pce ? '✓ Var' : '✗ Eksik' ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <form method="post" style="margin-top:16px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="pdks_cari">
      <button type="submit" class="btn btn-primary">Cari Hesap Tablolarını Oluştur</button>
    </form>
    <details style="margin-top:12px;">
      <summary style="cursor:pointer;color:#555;">CREATE TABLE SQL'lerini göster (phpMyAdmin için)</summary>
      <pre style="white-space:pre-wrap;background:#fff;padding:10px;border-radius:6px;overflow:auto;"><?php
        foreach (pdks_cari_tablolar() as $pcsql) { echo h($pcsql) . ";\n\n"; }
      ?></pre>
    </details>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac(''); ?>
    <h2 style="margin-top:0;">Faz 8A — Nötr İşçi Kartı / Mesai Dönemi</h2>
    <p style="color:#555;font-size:.9em;">
      Dört adım tek çağrıda: ① <code>daily_worker_work_periods</code> tablosunu oluşturur
      (yeni YETKİLİ katılım kaydı) ② <code>worker_cards.worker_type_id</code>'yi NULL kabul
      eder hâle getirir (kart artık nötr) ③ eski <code>uq_dwce_card_day_depo_type</code>
      "aynı kart aynı gün bir kez" kısıtını kaldırır (Faz 8A'nın "aynı gün defalarca
      kullanılabilir" kuralıyla çakışıyordu) ④ Faz 1-7'nin geçmiş GİRİŞ/ÇIKIŞ çiftlerini
      yeni tabloya AKTARIR (backfill — yalnız EKLER, eski satırlara DOKUNMAZ; eski puantaj
      geçmişinin migrasyon SONRASI da okunabilir kalması için gerekli).
      <br><strong>Çalıştırılmadan önce:</strong> mevcut Giriş/Çıkış tarama sayfası ESKİ
      kurallarla (aynı kart/gün/depoda bir kez) çalışmaya devam eder — kod ile migrasyon
      arasında tarama BOZULMAZ. Çalıştırıldıktan HEMEN SONRA yeni "tek açık dönem" kuralı
      devreye girer.
      <?php if ($pdks_faz8a_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($pdks_faz8a_results as $p8r): ?>
        <br>&nbsp;&nbsp;<?= h($p8r['adim']) ?>: <?= h($p8r['durum']) ?> — <?= h($p8r['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <div class="table-wrap">
      <table class="table">
        <thead><tr><th>Kontrol</th><th>Durum</th></tr></thead>
        <tbody>
          <tr>
            <td>daily_worker_work_periods tablosu</td>
            <td style="color:<?= pdks_gunluk_tablo_var($pdo, 'daily_worker_work_periods') ? '#1f9d55' : '#c0392b' ?>;font-weight:600;">
              <?= pdks_gunluk_tablo_var($pdo, 'daily_worker_work_periods') ? '✓ Var' : '✗ Eksik' ?>
            </td>
          </tr>
          <tr>
            <td>Faz 8A şeması TAM HAZIR (yeni tarama mantığı aktif mi)</td>
            <td style="color:<?= pdks_gunluk_faz8a_sema_hazir($pdo) ? '#1f9d55' : '#c0392b' ?>;font-weight:600;">
              <?= pdks_gunluk_faz8a_sema_hazir($pdo) ? '✓ Aktif — yeni tek-açık-dönem kuralı çalışıyor' : '✗ Henüz değil — eski kurallar çalışıyor' ?>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
    <form method="post" style="margin-top:16px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="pdks_gunluk_faz8a">
      <button type="submit" class="btn btn-primary">Faz 8A Migrasyonunu Çalıştır</button>
    </form>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac(''); ?>
    <h2 style="margin-top:0;">Faz 8B — Mesai Değerlendirme / Ücretlendirme</h2>
    <p style="color:#555;font-size:.9em;">
      Yalnız ekleyici migrasyon: <code>foreman_worker_rates</code>'a Yarım/Fazla Mesai
      oranı kolonları, <code>daily_worker_work_periods</code>'a muhasebe onay kolonları
      (Faz 9C: <code>overtime_approved_hours</code> dahil),
      <code>foreman_daily_entitlements</code>'a <code>needs_recalculation</code>,
      <code>foreman_daily_entitlement_lines</code>'a dönem/fazla-mesai kolonları,
      Faz 9C'de ayrıca <code>foremen.normal_work_minutes</code> ve
      <code>daily_work_sessions.normal_work_minutes_snapshot</code> (süre-tabanlı Tam/FM
      modeli — sabit 08:00-17:00 vardiyası kaldırıldı) ekler.
      Faz 8A tarama kayıtlarını DEĞİŞTİRMEZ. <strong>Bu migrasyon çalıştırılana kadar
      hakediş, eski (toplu-fiyat) motorla güvenle hesaplanmaya devam eder</strong> —
      Çavuş Fiyatları ve Hakedişler ekranlarındaki uyarı bandı da bunu söyler.
      <?php if ($pdks_faz8b_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($pdks_faz8b_results as $p8br): ?>
        <br>&nbsp;&nbsp;<?= h($p8br['adim'] ?? '') ?>: <?= h($p8br['durum'] ?? '') ?> — <?= h($p8br['mesaj'] ?? '') ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <p><strong>Faz 8B şema durumu:</strong>
      <span style="color:<?= pdks_faz8b_sema_hazir($pdo) ? '#1f9d55' : '#c0392b' ?>;font-weight:600;">
        <?= pdks_faz8b_sema_hazir($pdo) ? '✓ Hazır — yeni Tam/Yarım/FM hakediş motoru aktif' : '✗ Henüz hazır değil — eski hakediş motoru çalışıyor' ?>
      </span>
    </p>
    <form method="post" style="margin-top:16px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="pdks_faz8b">
      <button type="submit" class="btn btn-primary">Faz 8B Migrasyonunu Çalıştır</button>
    </form>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac(''); ?>
    <h2 style="margin-top:0;">Mevcut Durum</h2>
    <div class="table-wrap">
      <table class="table">
        <thead><tr><th>Tablo</th><th>Kolon</th><th>Durum</th></tr></thead>
        <tbody>
        <?php foreach ($status as $s): ?>
          <tr>
            <td><?= h($s['tbl']) ?></td>
            <td><b><?= h($s['col']) ?></b></td>
            <td style="color:<?= $s['exists'] ? '#1f9d55' : '#c0392b' ?>;font-weight:600;">
              <?= $s['exists'] ? '✓ Var' : '✗ Eksik' ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>

    <form method="post" style="margin-top:16px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <button type="submit" class="btn btn-primary">Eksik Kolonları Ekle</button>
    </form>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac('cekirdek-sema'); ?>
    <h2 style="margin-top:0;">Çekirdek Şema (Tablolar, Kolonlar, Roller &amp; Hesap)</h2>
    <p style="color:#555;font-size:.9em;">
      B-01: Her HTTP isteğinde çalışan otomatik DDL / <code>SHOW COLUMNS</code> / backfill migrasyonları kaldırıldı.
      Eksik çekirdek tabloları, kolonları, rol tohumları ve <code>account_transactions</code> indeksleri yalnız buradan (admin) kurulur.
    </p>
    <?php $__cekDurum = cekirdek_sema_durum($pdo); ?>
    <p>
      <?php if ($__cekDurum['hazir']): ?>
        <strong style="color:#1f9d55;">✓ Tüm çekirdek tablolar ve kolonlar hazır.</strong>
      <?php else: ?>
        <strong style="color:#c0392b;">✗ Eksik çekirdek şema öğeleri var (<?= count($__cekDurum['eksikler']) ?>):</strong>
        <code><?= h(implode(', ', array_slice($__cekDurum['eksikler'], 0, 12))) ?><?= count($__cekDurum['eksikler']) > 12 ? ' …' : '' ?></code>
      <?php endif; ?>
    </p>
    <?php if ($cekirdek_ran): ?>
      <div style="margin:10px 0;padding:10px;border:1px solid #d0d7de;border-radius:6px;">
        <strong>Son çalıştırma sonucu:</strong>
        <ul style="margin:6px 0 0 18px;">
          <?php foreach ($cekirdek_results as $__cr): ?>
            <li><code><?= h((string)$__cr['adim']) ?></code>: <b><?= h((string)$__cr['durum']) ?></b> — <?= h((string)$__cr['mesaj']) ?></li>
          <?php endforeach; ?>
        </ul>
      </div>
    <?php endif; ?>
    <form method="post" style="margin-top:12px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="cekirdek_sema">
      <button type="submit" class="btn btn-primary">Çekirdek Şema Migrasyonunu Çalıştır</button>
    </form>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac('kantar-fisno-uniq'); ?>
    <h2 style="margin-top:0;">Mal Kabul — Fiş No Benzersizlik (UNIQUE)</h2>
    <p style="color:#555;font-size:.9em;">
      B-23: <code>kantar_fisleri.fis_no</code> için <code>uq_kf_fis_no</code> UNIQUE indeksi ekler.
      Mevcut veride boş veya mükerrer <code>fis_no</code> varsa veri değiştirmez, çakışma sayısını bildirir.
    </p>
    <?php $__kfu = kantar_fisno_uniq_durum($pdo); ?>
    <p>
      <?php if (!$__kfu['tablo_var']): ?>
        <strong style="color:#c0392b;">✗ <code>kantar_fisleri</code> tablosu henüz yok.</strong>
      <?php elseif ($__kfu['indeks_var']): ?>
        <strong style="color:#1f9d55;">✓ <code>uq_kf_fis_no</code> UNIQUE indeksi mevcut.</strong>
      <?php else: ?>
        <strong style="color:#c0392b;">✗ <code>uq_kf_fis_no</code> UNIQUE indeksi eksik.</strong>
        <?php if ($__kfu['bos_say'] > 0 || $__kfu['mukerrer_say'] > 0): ?>
          <br><span style="color:#c0392b;">Ön engel: <?= (int)$__kfu['bos_say'] ?> boş, <?= (int)$__kfu['mukerrer_say'] ?> mükerrer fiş no<?php if ($__kfu['ornekler']): ?> (<?= h(implode(', ', $__kfu['ornekler'])) ?>)<?php endif; ?>.</span>
        <?php endif; ?>
      <?php endif; ?>
    </p>
    <?php if ($kf_uniq_ran && is_array($kf_uniq_result)): ?>
      <div style="margin:10px 0;padding:10px;border:1px solid #d0d7de;border-radius:6px;">
        <strong>Son çalıştırma sonucu:</strong>
        <code>uq_kf_fis_no</code>: <b><?= h((string)$kf_uniq_result['durum']) ?></b> — <?= h((string)$kf_uniq_result['mesaj']) ?>
      </div>
    <?php endif; ?>
    <form method="post" style="margin-top:12px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="kantar_fisno_uniq">
      <button type="submit" class="btn btn-primary">UNIQUE İndeksi Ekle</button>
    </form>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac('perf-indeksler'); ?>
    <h2 style="margin-top:0;">Performans — Composite İndeksler</h2>
    <p style="color:#555;font-size:.9em;">
      B-29: <code>audit_log(module, record_id, action, id)</code>, <code>loading_records(type, durum, tarih, id)</code>,
      <code>loading_pallets(loading_record_id, depo, islendi)</code> ve <code>kantar_fisleri(giris_tarih, depo)</code>
      composite indekslerini idempotent olarak ekler (veri değiştirmez).
    </p>
    <?php $__pidx = cekirdek_perf_indeksler_durum($pdo); ?>
    <p>
      <?php if ($__pidx['hazir']): ?>
        <strong style="color:#1f9d55;">✓ Tüm performans composite indeksleri mevcut (<?= count($__pidx['mevcut']) ?>/<?= count(cekirdek_perf_indeksler_tanim()) ?>).</strong>
      <?php else: ?>
        <strong style="color:#c0392b;">✗ Eksik performans indeksleri var (<?= count($__pidx['mevcut']) ?>/<?= count(cekirdek_perf_indeksler_tanim()) ?> hazır).</strong>
        <?php if ($__pidx['eksik']): ?><br>Eksik: <code><?= h(implode(', ', $__pidx['eksik'])) ?></code><?php endif; ?>
        <?php if ($__pidx['tablo_yok']): ?><br>Tablo yok: <code><?= h(implode(', ', $__pidx['tablo_yok'])) ?></code><?php endif; ?>
      <?php endif; ?>
    </p>
    <?php if ($perf_idx_ran): ?>
      <div style="margin:10px 0;padding:10px;border:1px solid #d0d7de;border-radius:6px;">
        <strong>Son çalıştırma sonucu:</strong>
        <ul style="margin:6px 0 0 18px;">
          <?php foreach ($perf_idx_results as $__pr): ?>
            <li><code><?= h((string)$__pr['adim']) ?></code>: <b><?= h((string)$__pr['durum']) ?></b> — <?= h((string)$__pr['mesaj']) ?></li>
          <?php endforeach; ?>
        </ul>
      </div>
    <?php endif; ?>
    <form method="post" style="margin-top:12px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="perf_indeksler">
      <button type="submit" class="btn btn-primary">Performans İndekslerini Ekle</button>
    </form>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac('genel-muhasebe'); ?>
    <h2 style="margin-top:0;">Genel Muhasebe (TDHP — ERP-1)</h2>
    <p style="color:#555;font-size:.9em;">
      Yalnız ekleyici migrasyon: <code>muh_hesap_plani</code>, <code>muh_mali_donemler</code>, <code>muh_fisler</code> ve
      <code>muh_fis_satirlar</code> tablolarını oluşturur, standart Türkiye Tek Düzen Hesap Planını (100–799) ve aktif mali yılı bir kez tohumlar.
      Mevcut tablolara ALTER yapılmaz.
      <?php if ($muh_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($muh_results as $sr): ?>
        <br>&nbsp;&nbsp;<?= h($sr['tablo']) ?>: <?= h($sr['durum']) ?> — <?= h($sr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <?php $muhHazir = muh_hazir($pdo); ?>
    <p style="font-weight:600;color:<?= $muhHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $muhHazir ? '✓ Tablolar var' : '✗ Tablolar eksik' ?></p>
    <form method="post" style="margin-top:12px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="genel_muhasebe">
      <button type="submit" class="btn btn-primary">Genel Muhasebe Tablolarını Oluştur</button>
    </form>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac('edonusum'); ?>
    <h2 style="margin-top:0;">e-Dönüşüm (e-Fatura / e-Arşiv / e-İrsaliye — ERP-2)</h2>
    <p style="color:#555;font-size:.9em;">
      Yalnız ekleyici migrasyon: <code>edonusum_zarflar</code> (giden UBL-TR 1.2 zarfları &amp; ETTN), <code>edonusum_gelen</code>
      (gelen kutusu kabul/red yanıtları) ve <code>edonusum_ayarlar</code> (e-Logo Özel Entegratör SOAP bağlantı/firma ayarları) tablolarını ekler. Mevcut tablolara ALTER yapılmaz.
      <?php if ($edonusum_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($edonusum_results as $sr): ?>
        <br>&nbsp;&nbsp;<?= h($sr['tablo']) ?>: <?= h($sr['durum']) ?> — <?= h($sr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <?php $edonHazir = edonusum_hazir($pdo); ?>
    <p style="font-weight:600;color:<?= $edonHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $edonHazir ? '✓ Tablolar var' : '✗ Tablolar eksik' ?></p>
    <form method="post" style="margin-top:12px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="edonusum">
      <button type="submit" class="btn btn-primary">e-Dönüşüm Tablolarını Oluştur</button>
    </form>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac('erp-mutabakat'); ?>
    <h2 style="margin-top:0;">Cari Risk Limiti &amp; Kur Farkı Değerleme (ERP-11a)</h2>
    <p style="color:#555;font-size:.9em;">
      Yalnız ekleyici migrasyon: <code>cari_kredi_limitleri</code> (cari kredi/risk limitleri ve blokaj) ve <code>kur_farki_degerlemeler</code>
      (dönem sonu 646/656 döviz kur farkı değerleme defteri) tablolarını ekler. Mevcut tablolara ALTER yapılmaz.
      <?php if ($erp_mut_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($erp_mut_results as $sr): ?>
        <br>&nbsp;&nbsp;<?= h($sr['tablo']) ?>: <?= h($sr['durum']) ?> — <?= h($sr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <?php $erpMutHazir = erp_mutabakat_hazir($pdo); ?>
    <p style="font-weight:600;color:<?= $erpMutHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $erpMutHazir ? '✓ Tablolar var' : '✗ Tablolar eksik' ?></p>
    <form method="post" style="margin-top:12px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="erp_mutabakat">
      <button type="submit" class="btn btn-primary">Risk Limiti &amp; Kur Farkı Tablolarını Oluştur</button>
    </form>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac('whatsapp'); ?>
    <h2 style="margin-top:0;">WhatsApp — Ayar Tablosu &amp; Yapay Zekâ Anahtarı (v591)</h2>
    <p style="color:#555;font-size:.9em;">
      Yalnız ekleyici migrasyon: <code>whatsapp_mesaj_loglari</code> ve <code>whatsapp_ayarlar</code> tablolarını oluşturur, eksik kolonları ekler.
      Mevcut tablolara dokunmaz. <strong>WhatsApp Beyan › Ayarlar</strong> ekranındaki yapay zekâ sağlayıcısı ve API anahtarı bu tabloda saklanır.
      (v683: eski WhatsApp Senkron modülü kaldırıldı; kolonları veri kaybı olmasın diye durur.)
      <?php if ($wa_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($wa_results as $sr): ?>
        <br>&nbsp;&nbsp;<?= h($sr['tablo']) ?>: <?= h($sr['durum']) ?> — <?= h($sr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <?php $waHazir = whatsapp_sema_tam($pdo); ?>
    <p style="font-weight:600;color:<?= $waHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $waHazir ? '✓ Tablolar ve API kolonları hazır' : (whatsapp_sema_hazir($pdo) ? '✗ Yedek yapay zekâ anahtarı kolonu eksik (v686)' : '✗ Tablo veya API kolonları eksik') ?></p>
    <form method="post" style="margin-top:12px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="whatsapp">
      <button type="submit" class="btn btn-primary">WhatsApp Tablolarını Oluştur / Güncelle</button>
    </form>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac('erp-faz234-temizle'); ?>
    <h2 style="margin-top:0;">ERP Faz 2–3–4 Tablo &amp; Test Verisi Temizliği (v609)</h2>
    <p style="color:#555;font-size:.9em;">
      Kaldırılan <strong>ERP Operasyon &amp; Tedarik</strong>, <strong>Yönetişim, Banka &amp; İK</strong> ve
      <strong>CRM, Sabit Kıymet &amp; Planlama</strong> modüllerine ait 42 tabloyu, içlerindeki test verilerini ve artık rol/BI kayıtlarını kalıcı olarak siler.
      Aktif modüllere (Sipariş, Beyan, HKS, PDKS, Cari, Kasa, Fatura, Stok, Genel Muhasebe) dokunmaz.
      <?php if ($erp_temizle_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($erp_temizle_results as $sr): ?>
        <br>&nbsp;&nbsp;<?= h($sr['tablo']) ?>: <?= h($sr['durum']) ?> — <?= h($sr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <?php $erpFaz234Mevcut = erp_faz234_mevcut_tablolar($pdo); $erpTemiz = ($erpFaz234Mevcut === []); ?>
    <p style="font-weight:600;color:<?= $erpTemiz ? '#1f9d55' : '#c0392b' ?>;">
      <?= $erpTemiz ? '✓ Temiz (kaldırılan ERP Faz 2/3/4 tablosu yok)' : ('✗ ' . count($erpFaz234Mevcut) . ' adet ERP Faz 2/3/4 tablosu hâlâ mevcut: ' . h(implode(', ', array_slice($erpFaz234Mevcut, 0, 8))) . (count($erpFaz234Mevcut) > 8 ? '…' : '')) ?>
    </p>
    <form method="post" style="margin-top:12px;" onsubmit="return confirm('Kaldırılan ERP Faz 2/3/4 tabloları ve içlerindeki tüm test verileri kalıcı olarak silinecek. Devam edilsin mi?');">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="erp_faz234_temizle">
      <button type="submit" class="btn btn-primary"><?= $erpTemiz ? 'Artık Rol / BI Kayıtlarını Tekrar Kontrol Et' : 'ERP Faz 2/3/4 Tablolarını ve Test Verilerini Sil' ?></button>
    </form>
  <?php mg_kart_kapat(); ?>

  <?php mg_kart_ac('bi-raporlama'); ?>
    <h2 style="margin-top:0;">Yeni Raporlama Merkezi &amp; Dinamik BI Tasarımcısı (ERP Faz 5)</h2>
    <p style="color:#555;font-size:.9em;">
      Yalnız ekleyici migrasyon: <code>bi_rapor_sablonlari</code> (dinamik sütun/filtre/sıralama şablonları) ve
      <code>bi_rapor_zamanlama</code> (zamanlanmış e-posta/CSV dağıtımı) tablolarını ekler. Mevcut <code>reports.php</code> korunur.
      <?php if ($bi_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($bi_results as $sr): ?>
        <br>&nbsp;&nbsp;<?= h($sr['tablo']) ?>: <?= h($sr['durum']) ?> — <?= h($sr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <?php $biHazir = bi_rapor_hazir($pdo); ?>
    <p style="font-weight:600;color:<?= $biHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $biHazir ? '✓ Tablolar var' : '✗ Tablolar eksik' ?></p>
    <form method="post" style="margin-top:12px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="bi_raporlama">
      <button type="submit" class="btn btn-primary">BI Raporlama Tablolarını Oluştur</button>
    </form>
  <?php mg_kart_kapat(); ?>
  <?php mg_kart_ac('operasyon-tanim'); ?>
    <h2 style="margin-top:0;">Operasyon Tanımları (v612)</h2>
    <p style="color:#555;font-size:.9em;">
      Yalnız ekleyici migrasyon: <code>operasyon_tanimlar</code> tablosunu ekler (Bölge, Lokasyon, Şoför, Plaka, Ülke, Gümrük Kapısı, Hat/Ulaşım, Marka, Ürün Çeşidi
      ad listeleri; ALTER, yabancı anahtar ve tohum YOK). Çalıştırılmazsa Operasyon Tanımları sayfası "kurulmadı" der, diğer sayfalar aynen çalışır.
      <?php if ($op_tanim_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($op_tanim_results as $sr): ?>
        <br>&nbsp;&nbsp;<?= h($sr['tablo']) ?>: <?= h($sr['durum']) ?> — <?= h($sr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <?php $opTanimHazir = op_tanim_hazir($pdo); ?>
    <p style="font-weight:600;color:<?= $opTanimHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $opTanimHazir ? '✓ Tablo var' : '✗ Tablo eksik' ?></p>
    <form method="post" style="margin-top:12px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="operasyon_tanim">
      <button type="submit" class="btn btn-primary">Operasyon Tanımları Tablosunu Oluştur</button>
    </form>
  <?php mg_kart_kapat(); ?>
  <?php mg_kart_ac('invoice'); ?>
    <h2 style="margin-top:0;">Invoice Arşivi (v647)</h2>
    <p style="color:#555;font-size:.9em;">
      Yalnız ekleyici migrasyon: <code>invoices</code> tablosunu ekler (Fatura › Invoice Hazırla: fatura no, tarih, ihracatçı, alıcı, konteyner, parti no,
      genel toplam özet sütunları + editörün tüm içeriği <code>payload_json</code>; ALTER, yabancı anahtar ve tohum YOK). Çalıştırılmazsa Invoice Hazırla sayfası
      "kurulmadı" der, diğer sayfalar aynen çalışır.
      <?php if ($invoice_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($invoice_results as $sr): ?>
        <br>&nbsp;&nbsp;<?= h($sr['tablo']) ?>: <?= h($sr['durum']) ?> — <?= h($sr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <?php $invoiceHazir = invoice_hazir($pdo); ?>
    <p style="font-weight:600;color:<?= $invoiceHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $invoiceHazir ? '✓ Tablo var' : '✗ Tablo eksik' ?></p>
    <form method="post" style="margin-top:12px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="invoice">
      <button type="submit" class="btn btn-primary">Invoice Arşivi Tablosunu Oluştur</button>
    </form>
  <?php mg_kart_kapat(); ?>
  <?php mg_kart_ac('isci-takip'); ?>
    <h2 style="margin-top:0;">İşçi Takip</h2>
    <p style="color:#555;font-size:.9em;">
      Yalnız ekleyici migrasyon: <code>it_isci_tipleri</code>, <code>it_isciler</code> (+ <code>yabanci</code>, <code>pasaport_no</code>, <code>isci_tipi_id</code>), <code>it_mesailer</code>, <code>it_ucretler</code> (+ <code>isci_tipi_id</code>) ve <code>it_odemeler</code> tablolarını/kolonlarını ekler
      (mevcut veriye dokunmaz). Çalıştırılmazsa İşçi Takip sayfaları "kurulum gerekli" uyarısı verir; diğer her şey aynen çalışır.
      <?php if ($isci_takip_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($isci_takip_results as $sr): ?>
        <br>&nbsp;&nbsp;<?= h($sr['tablo']) ?>: <?= h($sr['durum']) ?> — <?= h($sr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <?php $isciTakipHazir = isci_takip_hazir($pdo); ?>
    <p style="font-weight:600;color:<?= $isciTakipHazir ? '#1f9d55' : '#c0392b' ?>;"><?= $isciTakipHazir ? '✓ Tablolar ve kolonlar hazır' : '✗ Tablo veya kolon eksik' ?></p>
    <form method="post" style="margin-top:12px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="isci_takip">
      <button type="submit" class="btn btn-primary">İşçi Takip Tablolarını Oluştur / Güncelle</button>
    </form>
  <?php mg_kart_kapat(); ?>
  <?php mg_kart_ac('wa-dinleyici'); ?>
    <h2 style="margin-top:0;">WhatsApp Dinleyici (v677)</h2>
    <p style="color:#555;font-size:.9em;">
      Yalnız ekleyici migrasyon: <code>wa_dinleyici_ayar</code> (tek durum satırı; dinleyici DURDURULMUŞ başlar), <code>wa_dinleyici_gruplar</code> ve
      <code>wa_dinleyici_mesajlar</code> tablolarını ekler (ALTER ve mevcut veriye dokunma YOK). Şirket sunucusundaki otomatik dinleyicinin
      gönderdiği grup mesajları buraya kaydedilir; Faz 1'de beyan taslağı açılmaz. Çalıştırılmazsa WhatsApp Dinleyici sayfası "kurulmadı" der.
      <?php if ($wa_dinleyici_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($wa_dinleyici_results as $sr): ?>
        <br>&nbsp;&nbsp;<?= h($sr['tablo']) ?>: <?= h($sr['durum']) ?> — <?= h($sr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <?php $waDinleyiciHazir = wa_dinleyici_hazir($pdo); ?>
    <?php $waResimKolon = $waDinleyiciHazir && wa_dinleyici_resim_kolon_var($pdo); ?>
    <p style="font-weight:600;color:<?= $waResimKolon ? '#1f9d55' : '#c0392b' ?>;"><?= $waResimKolon ? '✓ Tablolar hazır' : ($waDinleyiciHazir ? '✗ Resim okuma kolonu eksik (v686)' : '✗ Tablo eksik') ?></p>
    <form method="post" style="margin-top:12px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="wa_dinleyici">
      <button type="submit" class="btn btn-primary">WhatsApp Dinleyici Tablolarını Oluştur / Güncelle</button>
    </form>
  <?php mg_kart_kapat(); ?>
  <?php mg_kart_ac('sabit-buyuk-harf'); ?>
    <h2 style="margin-top:0;">Sabitleri Büyüt — Türkçe BÜYÜK HARF (v624)</h2>
    <p style="color:#555;font-size:.9em;">
      Mevcut veritabanında daha önce tohumlanmış <strong>sistem sabitlerini</strong> (işçi tipleri, çıkış nedenleri,
      cari/stok/fatura/kasa/çek-senet/döviz tanımları, TDHP sistem hesapları, maliyet varsayılan şablonu) tek seferlik
      idempotent olarak Türkçe BÜYÜK HARFE (<code>i→İ</code>, <code>ı→I</code>) çeker. <strong>Geçmiş kullanıcı işlem
      verilerine dokunulmaz.</strong>
      <?php if ($sabit_bh_ran): ?>
      <br><strong>Son çalıştırma sonucu:</strong>
        <?php foreach ($sabit_bh_results as $sr): ?>
        <br>&nbsp;&nbsp;<?= h($sr['tablo']) ?>: <?= h($sr['durum']) ?> — <?= h($sr['mesaj']) ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </p>
    <?php $sabitBhDurum = buyuk_harf_sabit_durum($pdo); ?>
    <p style="font-weight:600;color:<?= $sabitBhDurum['hazir'] ? '#1f9d55' : '#c0392b' ?>;"><?= $sabitBhDurum['hazir'] ? '✓ Tüm sistem sabitleri büyük harf' : ('✗ ' . (int)$sabitBhDurum['toplam_bekleyen'] . ' sabit satır büyütme bekliyor') ?></p>
    <form method="post" style="margin-top:12px;">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="ne" value="sabit_buyuk_harf">
      <button type="submit" class="btn btn-primary">Sistem Sabitlerini Büyüt</button>
    </form>
  <?php mg_kart_kapat(); ?>
</div>
<?php
$mgHtml = (string)ob_get_clean();
$mg = mg_durum();
$eksikSayi = $mg['toplam'] - $mg['hazir'];
$hazirSayi = $mg['hazir'];
$mgPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
// v689: POST sonrası sayfa "Hazır Olmayanlar"da kalır (son kart da çalıştırılmış olsa bile) — "Hazır Olanlar"a atlamaz.
$aktifSekme = ($eksikSayi > 0 || $mgPost) ? 'eksik' : 'hazir';
$mgOzet = '<p class="mg-ozet-satir">' . ($mg['hazir'] === $mg['toplam']
        ? '✓ Tüm kartlar hazır (' . $mg['toplam'] . '/' . $mg['toplam'] . ').'
        : $mg['hazir'] . ' / ' . $mg['toplam'] . ' kart hazır; eksik olanlar açık.')
    . ' Hazır olanlar kapalı gelir — başlığa tıklayarak açın. <button type="button" class="btn btn-ghost" id="mgTumu">Tümünü aç</button></p>'
    . '<div class="mg-sekmeler" role="tablist" aria-label="Migrasyon kartları">'
    . '<button type="button" class="mg-sekme' . ($aktifSekme === 'eksik' ? ' aktif' : '') . '" role="tab"'
    . ' aria-selected="' . ($aktifSekme === 'eksik' ? 'true' : 'false') . '" data-hedef="eksik">'
    . 'Hazır Olmayanlar <span class="mg-sekme-sayi mg-sekme-sayi--eksik">' . $eksikSayi . '</span>'
    . '</button>'
    . '<button type="button" class="mg-sekme' . ($aktifSekme === 'hazir' ? ' aktif' : '') . '" role="tab"'
    . ' aria-selected="' . ($aktifSekme === 'hazir' ? 'true' : 'false') . '" data-hedef="hazir">'
    . 'Hazır Olanlar <span class="mg-sekme-sayi mg-sekme-sayi--ok">' . $hazirSayi . '</span>'
    . '</button>'
    . '</div>'
    . ($eksikSayi === 0 ? '<p class="mg-bos mg-bos--eksik">✓ Tüm kartlar hazır — eksik migrasyon bulunmuyor.</p>' : '')
    . ($hazirSayi === 0 ? '<p class="mg-bos mg-bos--hazir">Henüz hazır kart yok.</p>' : '');
echo str_replace(['<!--MG-OZET-->', '<!--MG-SEKME-->'], [$mgOzet, $aktifSekme], $mgHtml);
?>
<style>
  .mg-sekmeler { display: flex; gap: 4px; border-bottom: 1px solid var(--border, #e2e8f0); margin: 14px 0 16px; overflow-x: auto; }
  .mg-sekme {
    appearance: none; background: none; border: none; border-bottom: 3px solid transparent;
    padding: 10px 16px; margin-bottom: -1px; font: inherit; font-weight: 600;
    color: var(--muted, #64748b); cursor: pointer; display: inline-flex; align-items: center; gap: 8px;
    white-space: nowrap; transition: color .15s, border-color .15s;
  }
  .mg-sekme:hover { color: var(--text, #0f172a); }
  .mg-sekme.aktif { color: var(--primary, #2563eb); border-bottom-color: var(--primary, #2563eb); }
  .mg-sekme:focus-visible { outline: 2px solid var(--primary, #2563eb); outline-offset: -2px; border-radius: 4px; }
  .mg-sekme-sayi { font-size: .78rem; font-weight: 700; padding: 2px 8px; border-radius: 999px; }
  .mg-sekme-sayi--eksik { color: #c0392b; background: rgba(192, 57, 43, .12); }
  .mg-sekme-sayi--ok { color: #1f9d55; background: rgba(31, 157, 85, .12); }
  .mg-panel[data-sekme="eksik"] .mg-kart[data-durum="hazir"] { display: none; }
  .mg-panel[data-sekme="hazir"] .mg-kart[data-durum="eksik"] { display: none; }
  .mg-panel[data-sekme="eksik"] .mg-kart[data-yeni] { display: block; }
  .mg-bos { display: none; padding: 20px 16px; text-align: center; color: var(--muted, #64748b); border: 1px dashed var(--border, #cbd5e1); border-radius: 10px; margin: 16px 0; }
  .mg-panel[data-sekme="eksik"] .mg-bos--eksik { display: block; }
  .mg-panel[data-sekme="hazir"] .mg-bos--hazir { display: block; }
  .mg-kart > summary { list-style: none; cursor: pointer; display: flex; align-items: center; gap: 10px; padding: 12px 16px; }
  .mg-kart > summary::-webkit-details-marker { display: none; }
  .mg-kart > summary::before { content: "▸"; color: var(--muted, #777); transition: transform .15s; }
  .mg-kart[open] > summary::before { transform: rotate(90deg); }
  .mg-baslik { font-weight: 700; flex: 1; min-width: 0; }
  .mg-rozet { font-size: .8rem; font-weight: 700; padding: 2px 10px; border-radius: 999px; white-space: nowrap; }
  .mg-rozet-ok { color: #1f9d55; background: rgba(31, 157, 85, .12); }
  .mg-rozet-eksik { color: #c0392b; background: rgba(192, 57, 43, .12); }
  .mg-govde { padding: 0 16px 16px; }
  .mg-ozet-satir { margin: 12px 0; }
  .mg-kart > summary:focus-visible { outline: 2px solid var(--primary, #2563eb); outline-offset: 2px; }
</style>
<script>
(function () {
  var panel = document.getElementById('mgPanel');
  var sekmeler = Array.prototype.slice.call(document.querySelectorAll('.mg-sekme'));
  var dugme = document.getElementById('mgTumu');
  function gorunurKartlar() {
    var sekme = panel ? panel.getAttribute('data-sekme') : 'eksik';
    var secici = sekme === 'hazir'
      ? 'details.mg-kart[data-durum="hazir"]'
      : 'details.mg-kart[data-durum="eksik"], details.mg-kart[data-yeni]';
    return Array.prototype.slice.call(document.querySelectorAll(secici));
  }
  function dugmeGuncelle() {
    if (!dugme) return;
    var liste = gorunurKartlar();
    dugme.style.display = liste.length ? '' : 'none';
    var ac = liste.some(function (k) { return !k.open; });
    dugme.textContent = ac ? 'Tümünü aç' : 'Tümünü kapat';
  }
  function sekmeAc(ad) {
    if (!panel || (ad !== 'eksik' && ad !== 'hazir')) return;
    panel.setAttribute('data-sekme', ad);
    sekmeler.forEach(function (s) {
      var aktif = s.getAttribute('data-hedef') === ad;
      s.classList.toggle('aktif', aktif);
      s.setAttribute('aria-selected', aktif ? 'true' : 'false');
    });
    dugmeGuncelle();
  }
  sekmeler.forEach(function (s) {
    s.addEventListener('click', function () {
      sekmeAc(s.getAttribute('data-hedef'));
    });
  });
  if (dugme) dugme.addEventListener('click', function () {
    var liste = gorunurKartlar();
    var ac = liste.some(function (k) { return !k.open; });
    liste.forEach(function (k) { k.open = ac; });
    dugmeGuncelle();
  });
  // migrate.php#siparis-sofor gibi bağlantılar ilgili sekmeye geçer ve kapalı kartı açar
  function hashAc() {
    var id = decodeURIComponent((location.hash || '').slice(1));
    var k = id && document.getElementById(id);
    if (k && k.tagName === 'DETAILS') {
      var durum = k.hasAttribute('data-yeni') ? 'eksik' : k.getAttribute('data-durum');
      if (durum) sekmeAc(durum);
      k.open = true;
      k.scrollIntoView();
    }
  }
  // POST sonrası sonuç basılan kart: hazır olduysa da "Hazır Olmayanlar"da (data-yeni) gösterilir — sekme değişmez
  var sonucKart = Array.prototype.slice.call(document.querySelectorAll('details.mg-kart')).find(function (k) {
    return k.textContent.indexOf('Son çalıştırma sonucu') !== -1;
  });
  if (sonucKart && !location.hash) {
    var durum = sonucKart.hasAttribute('data-yeni') ? 'eksik' : sonucKart.getAttribute('data-durum');
    if (durum) sekmeAc(durum);
    sonucKart.open = true;
    sonucKart.scrollIntoView({ block: 'nearest' });
  }
  dugmeGuncelle();
  hashAc();
  window.addEventListener('hashchange', hashAc);
})();
</script>
<?php render_footer(); ?>