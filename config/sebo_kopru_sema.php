<?php
// =========================================================
// config/sebo_kopru_sema.php — SEBO köprüsü (Faz 1): MySQL şeması (include-only; yalnız fonksiyon/sabit bildirir)
//
// 5 tablo (YALNIZ migrate.php › "SEBO Köprüsü" kartından kurulur; ALTER ve FK YOK, mevcut veriye dokunmaz):
//   sebo_kartlar    — köprü ajanının SEBO'dan okuduğu referans kartlarının ANLIK GÖRÜNTÜSÜ (cari, stok, ambalaj, palet,
//                     şube, kullanıcı). SEBO'daki gibi saklanır (büyük harf dönüşümü YOK — SEBO zaten büyük harf, sahip kararı 6);
//                     SEBO'da kaybolan kart SİLİNMEZ, `silindi = 1` işaretlenir. Kullanım sayısı = palet fişlerinde geçme.
//   sebo_esleme     — İNSAN eşlemesi: SEBO kartı → bizim kart (cari_kartlar / stok_kartlar / depolar / users).
//                     Bir SEBO kartı tek yerel karta bağlanır; birden çok SEBO kartı aynı yerel karta bağlanabilir
//                     (SEBO'daki tekrarlı cariler). Gönderimde kullanılacak SEBO karşılığı = `birincil = 1` olan.
//                     Yol haritasındaki 6 ayrı `sebo_*_map` tablosu yerine TEK tablo (`tur` kolonu) — bkz. docs/SEBO_FAZ0_TEKNIK.md §13.
//   sebo_kopru      — köprü ajanı durumu (tek satır, id=1): çalış/dur isteği (yalnız yönetici), imza anahtarı tuzu,
//                     yeniden oynatma sayacı, son nabız, ajan sürümü, son hata.
//   sebo_sync_state — kapsam bazlı son okuma noktası (kart:cari … ; Faz 2'de GUNCE.REF ilerlemesi).
//   sebo_sync_jobs  — içe alma / gönderim kuyruğu (Faz 1'de BOŞ durur; gönderim Faz 3 ve ayrı GO).
//
// Faz 2 (sahip GO'su 2026-12-13) — aynı kartla kurulan 2 AYNA tablo (SEBO palet fişlerinin salt okunur ikizi):
//   sebo_palet_fisleri   — IHRACATPALET başlıkları (sebo_ref = SEBO REF, tekil). SEBO'da silinen fiş SİLİNMEZ, `silindi = 1`.
//   sebo_palet_detaylari — IHRACATPALETDETAY satırları (belge_ref = başlık REF'i). Ayna olduğu için başlık her
//                          yenilendiğinde o başlığın detay aynası silinip yeniden yazılır (SEBO'ya hiçbir şey yazılmaz).
//   Bunlar Faz 1 tablolarından AYRI denetlenir (sebo_palet_hazir): kart yeniden çalıştırılana dek Faz 1 çalışmaya devam eder.
//
// Faz 3 (sahip GO'su 2026-12-13, "gönderim kapalı başlasın") — aynı kartla kurulan 3 tablo (SEBO'ya gönderilecek YEREL taslaklar):
//   sebo_gonderim_fisleri   — yerel palet fişi taslağı (bizim kart id'leri) + SEBO durumu (SeboKayitDurumu) + gönderilen yükün
//                             dondurulmuş kopyası (gonderim_yuku; SEBO REF'leriyle) + sonuç (sebo_ref, sebo_belge_no).
//   sebo_gonderim_satirlari — taslağın detay satırları (müstahsil, ürün, ambalaj, adet, daralı, dara, safi).
//   sebo_gonderim_ayar      — anahtar/değer: gönderim anahtarı (VARSAYILAN KAPALI), hedef veritabanı adı, USER_ACT, belge no kapsamı.
//   Kuyruk = Faz 1'in sebo_sync_jobs tablosu (yon = mysql_to_sebo, modul = palet_fisi). Denetim: sebo_gonderim_hazir.
//
// Araç Yükleme aynası (Faz 2 deseni, salt okunur; ikinci modül) — aynı kartla kurulan 2 tablo:
//   sebo_yukleme_fisleri   — IHRACATYUKLEME başlıkları (sebo_ref tekil; SEBO'da silinen SİLİNMEZ, `silindi = 1`). Şoför TC
//                            bilerek OKUNMAZ (kişisel veri). Denetim: sebo_yukleme_hazir.
//   sebo_yukleme_ek        — (ajan 1.12.0) şoför telefonu / şoför notu / NOTLAR; ana tabloya ALTER atmamak için ayrı. Denetim: sebo_yukleme_ek_hazir.
//   sebo_yukleme_detaylari — IHRACATYUKLEMEDETAY satırları (paletfisi_ref = SEBO palet fişi REF'i; 0 = bağsız satır).
//
// İhracat faturası aynası (IHRACATFATURASI/DETAY/MALIYET; GUNCE 'İF') — aynı kartla kurulan 3 tablo (Denetim: sebo_fatura_hazir):
//   sebo_ihracat_faturalari · sebo_ihracat_fatura_detaylari (yukleme_ref = SEBO araç yükleme REF'i) · sebo_ihracat_fatura_maliyetleri
//   (grubu A ürün · B ambalaj malzemesi · C palet malzemesi · D ortak maliyet). SEBO'da silinen SİLİNMEZ (`silindi = 1`).
//   sebo_fatura_gib — (v694) BİZİM işaretimiz: SEBO ihracat faturası Logo'da kesilip GİB'e gönderildi mi (elle; ileride Logo API).
//   Ayna değildir, köprü ajanı yazmaz; Satış Faturaları › İhracat ekranı yazar (sebo_fatura_gib.php). Denetim: sebo_fatura_gib_hazir.
// Alış faturası aynası (ALISFATURASI/DETAY; GUNCE 'AF') — aynı kartla kurulan 2 tablo (Denetim: sebo_alis_hazir):
//   sebo_alis_faturalari · sebo_alis_fatura_detaylari. Şoför/plaka/TC/telefon/not okunmaz. SEBO'da silinen SİLİNMEZ (`silindi = 1`).
// Stok giriş fişi aynası (STOKGIRISFISI/DETAY; GUNCE 'SG'; kolonlar alış faturasıyla aynı) — 2 tablo (Denetim: sebo_stok_giris_hazir):
//   sebo_stok_giris_fisleri · sebo_stok_giris_detaylari. SEBO'da silinen SİLİNMEZ (`silindi = 1`).
// Kasa fişi aynası (KASAHAREKET; GUNCE 'KF') — 1 tablo (Denetim: sebo_kasa_hazir): sebo_kasa_hareketleri (silinen `silindi = 1`).
// Cari hareketleri aynası (CARIHAREKET; tüm belgelerin cari kaydı) — 1 tablo (Denetim: sebo_cari_hareket_hazir): sebo_cari_hareketleri.
//   Satırlar belgeyle yeniden yazıldığı için TAM okumayla tutulur; tam turda görülmeyen satır SİLİNİR (türetilmiş defter).
// Satış faturası aynası (SATISFATURASI/DETAY; GUNCE 'SF'; kolonlar alış faturasıyla aynı) — 2 tablo (Denetim: sebo_satis_hazir):
//   sebo_satis_faturalari · sebo_satis_fatura_detaylari. SEBO'da silinen SİLİNMEZ (`silindi = 1`).
// Ek aynalar (v658; çek, dövizli cari fiş, stok dönüşüm, transfer) — tablolar sebo_ek_ayna_kumeler() sözleşmesinden TÜRETİLİR (Denetim:
//   sebo_ek_ayna_hazir($modul)). Küçük tablolar: ajan değişiklik imzası tutmazsa ya da günde bir TAMAMINI okur, görülmeyen satır SİLİNİR.
// Araç yükleme gönderimi (ayrı anahtar `yukleme_acik`, VARSAYILAN KAPALI) — aynı kartla kurulan 2 tablo:
//   sebo_yukleme_gonderimleri       — yerel araç yükleme taslağı (bizim kartlar) + SEBO durumu + dondurulmuş yük + sonuç.
//   sebo_yukleme_gonderim_paletleri — taslağa seçilen SEBO palet fişleri (paletfisi_ref); kg değerleri gönderimde aynadan türetilir.
//   Kuyruk = sebo_sync_jobs (modul = arac_yukleme). Denetim: sebo_yukleme_gonderim_hazir.
//   sebo_duzeltmeler                — (v701) SEBO'da var olan kaydın siteden düzeltilmesi (modul = yukleme_duzelt). Denetim: sebo_duzeltme_hazir.
//
// Fatura hazırlama (adım 3) — aynı kartla kurulan 3 tablo (Denetim: sebo_hazirlik_hazir): sebo_fatura_taslaklari (yükleme başına tek
//   YEREL taslak) · sebo_fatura_taslak_satirlari (ürün × ambalaj satırları) · sebo_fatura_taslak_maliyetleri (A/B/C/D). SEBO'ya yazılmaz.
//
// Faz 4 (kabul testi ve izleme) — aynı kartla kurulan 1 tablo:
//   sebo_izleme_aciklama — fark raporundaki bir farkın insan açıklaması (fiş + fark İMZASI; fark değişirse açıklama düşer).
//   Göstergeler mevcut tablolardan okunur (yeni kolon yok). Denetim: sebo_izleme_hazir.
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

/** Eşlenebilen SEBO kart türleri → [etiket, SEBO kaynağı, yerel tablo]. Sıra = ekrandaki sekme sırası. */
function sebo_kart_turleri(): array
{
    return [
        'cari'      => ['Cari', 'CARIKART', 'cari_kartlar'],
        'stok'      => ['Stok (ürün)', 'STOKKART', 'stok_kartlar'],
        'ambalaj'   => ['Ambalaj', 'AMBALAJTANIM', 'stok_kartlar'],
        'palet'     => ['Palet', 'PALETTANIM', 'stok_kartlar'],
        'sube'      => ['Şube', 'SUBELER', 'depolar'],
        'depo'      => ['Depo', 'DEPOLAR', 'depolar'],   // araç yükleme gönderimi: IHRACATYUKLEME.DEPO_REF
        'kullanici' => ['Kullanıcı', 'USER_NAME', 'users'],
    ];
}

function sebo_kart_tur_gecerli(string $tur): bool
{
    return isset(sebo_kart_turleri()[$tur]);
}

/** @return array<string,string> tablo → CREATE TABLE IF NOT EXISTS (SQLite çeviricisiyle uyumlu yazım) */
function sebo_kopru_tablolar(): array
{
    return [
        'sebo_kartlar' => "CREATE TABLE IF NOT EXISTS `sebo_kartlar` (
  `id`           INT AUTO_INCREMENT PRIMARY KEY,
  `tur`          VARCHAR(12)    NOT NULL,
  `sebo_anahtar` VARCHAR(40)    NOT NULL,
  `sebo_ref`     BIGINT         NULL DEFAULT NULL,
  `kod`          VARCHAR(40)    NOT NULL DEFAULT '',
  `ad`           VARCHAR(160)   NOT NULL DEFAULT '',
  `tip`          INT            NULL DEFAULT NULL,
  `pasif`        TINYINT(1)     NOT NULL DEFAULT 0,
  `agirlik`      DECIMAL(12,3)  NULL DEFAULT NULL,
  `ek`           TEXT           NULL,
  `ozet_hash`    CHAR(40)       NOT NULL DEFAULT '',
  `kullanim_say` INT            NOT NULL DEFAULT 0,
  `kullanim`     TEXT           NULL,
  `son_kullanim` DATE           NULL DEFAULT NULL,
  `silindi`      TINYINT(1)     NOT NULL DEFAULT 0,
  `ilk_gorulme`  DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `son_gorulme`  DATETIME       NULL DEFAULT NULL,
  `updated_at`   DATETIME       NULL DEFAULT NULL,
  UNIQUE KEY `uq_sebok_anahtar` (`tur`, `sebo_anahtar`),
  KEY `idx_sebok_kullanim` (`tur`, `kullanim_say`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC",

        'sebo_esleme' => "CREATE TABLE IF NOT EXISTS `sebo_esleme` (
  `id`           INT AUTO_INCREMENT PRIMARY KEY,
  `tur`          VARCHAR(12)    NOT NULL,
  `sebo_anahtar` VARCHAR(40)    NOT NULL,
  `yerel_tablo`  VARCHAR(40)    NOT NULL,
  `yerel_id`     INT            NOT NULL,
  `birincil`     TINYINT(1)     NOT NULL DEFAULT 0,
  `notu`         VARCHAR(255)   NULL DEFAULT NULL,
  `created_at`   DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `created_by`   INT            NULL DEFAULT NULL,
  `updated_at`   DATETIME       NULL DEFAULT NULL,
  `updated_by`   INT            NULL DEFAULT NULL,
  UNIQUE KEY `uq_seboe_anahtar` (`tur`, `sebo_anahtar`),
  KEY `idx_seboe_yerel` (`tur`, `yerel_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC",

        'sebo_kopru' => "CREATE TABLE IF NOT EXISTS `sebo_kopru` (
  `id`             INT            NOT NULL PRIMARY KEY,
  `durum_istek`    VARCHAR(10)    NOT NULL DEFAULT 'dur',
  `tam_iste`       TINYINT(1)     NOT NULL DEFAULT 1,
  `anahtar_tuz`    VARCHAR(64)    NULL DEFAULT NULL,
  `anahtar_tarih`  DATETIME       NULL DEFAULT NULL,
  `son_sayac`      BIGINT         NOT NULL DEFAULT 0,
  `son_nabiz`      DATETIME       NULL DEFAULT NULL,
  `son_ip`         VARCHAR(45)    NULL DEFAULT NULL,
  `ajan_surum`     VARCHAR(20)    NULL DEFAULT NULL,
  `ajan_durum`     TEXT           NULL,
  `son_hata`       VARCHAR(400)   NULL DEFAULT NULL,
  `son_hata_zaman` DATETIME       NULL DEFAULT NULL,
  `updated_at`     DATETIME       NULL DEFAULT NULL,
  `updated_by`     INT            NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC",

        'sebo_sync_state' => "CREATE TABLE IF NOT EXISTS `sebo_sync_state` (
  `kapsam`         VARCHAR(64)    NOT NULL PRIMARY KEY,
  `son_ref`        BIGINT         NULL DEFAULT NULL,
  `son_damga`      DATETIME       NULL DEFAULT NULL,
  `son_uzlastirma` DATETIME       NULL DEFAULT NULL,
  `kayit_say`      INT            NOT NULL DEFAULT 0,
  `ozet`           VARCHAR(255)   NULL DEFAULT NULL,
  `guncelleme`     DATETIME       NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC",

        'sebo_sync_jobs' => "CREATE TABLE IF NOT EXISTS `sebo_sync_jobs` (
  `id`              BIGINT AUTO_INCREMENT PRIMARY KEY,
  `yon`             VARCHAR(16)    NOT NULL,
  `modul`           VARCHAR(32)    NOT NULL,
  `yerel_id`        BIGINT         NULL DEFAULT NULL,
  `sebo_ref`        VARCHAR(32)    NULL DEFAULT NULL,
  `sebo_belge_no`   VARCHAR(40)    NULL DEFAULT NULL,
  `idempotency`     VARCHAR(80)    NULL DEFAULT NULL,
  `durum`           VARCHAR(16)    NOT NULL,
  `deneme`          INT            NOT NULL DEFAULT 0,
  `hata_kategori`   VARCHAR(16)    NULL DEFAULT NULL,
  `hata_ozet`       VARCHAR(400)   NULL DEFAULT NULL,
  `kaynak_surum`    VARCHAR(64)    NULL DEFAULT NULL,
  `isteyen_user_id` INT            NULL DEFAULT NULL,
  `kilit_sahibi`    VARCHAR(64)    NULL DEFAULT NULL,
  `kilit_zamani`    DATETIME       NULL DEFAULT NULL,
  `olusturma`       DATETIME       NOT NULL,
  `guncelleme`      DATETIME       NOT NULL,
  UNIQUE KEY `uq_sebosj_idem` (`idempotency`),
  KEY `idx_sebosj_durum` (`durum`, `yon`, `modul`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC",
    ];
}

/** Faz 2: palet fişi ayna tabloları (yalnız migrate.php › "SEBO Köprüsü" kartı). @return array<string,string> */
function sebo_palet_tablolar(): array
{
    return [
        'sebo_palet_fisleri' => "CREATE TABLE IF NOT EXISTS `sebo_palet_fisleri` (
  `id`            INT AUTO_INCREMENT PRIMARY KEY,
  `sebo_ref`      BIGINT         NOT NULL,
  `tarih`         DATE           NULL DEFAULT NULL,
  `belge_no`      BIGINT         NULL DEFAULT NULL,
  `parti_no`      VARCHAR(40)    NOT NULL DEFAULT '',
  `cari_ref`      BIGINT         NULL DEFAULT NULL,
  `palet_ref`     BIGINT         NULL DEFAULT NULL,
  `plt_dara`      DECIMAL(14,4)  NULL DEFAULT NULL,
  `aciklama`      VARCHAR(160)   NOT NULL DEFAULT '',
  `aciklama2`     VARCHAR(160)   NOT NULL DEFAULT '',
  `yukleme_ref`   BIGINT         NULL DEFAULT NULL,
  `sube_ref`      BIGINT         NULL DEFAULT NULL,
  `trn_sube_ref`  BIGINT         NULL DEFAULT NULL,
  `user_name`     VARCHAR(20)    NOT NULL DEFAULT '',
  `user_act`      VARCHAR(20)    NOT NULL DEFAULT '',
  `user_time`     DATETIME       NULL DEFAULT NULL,
  `iptal`         TINYINT(1)     NOT NULL DEFAULT 0,
  `silindi`       TINYINT(1)     NOT NULL DEFAULT 0,
  `ozet_hash`     CHAR(40)       NOT NULL DEFAULT '',
  `tam_kimlik`    VARCHAR(40)    NOT NULL DEFAULT '',
  `ilk_gorulme`   DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `son_gorulme`   DATETIME       NULL DEFAULT NULL,
  `degisme`       DATETIME       NULL DEFAULT NULL,
  UNIQUE KEY `uq_sebopf_ref` (`sebo_ref`),
  KEY `idx_sebopf_tarih` (`tarih`, `sebo_ref`),
  KEY `idx_sebopf_belge` (`belge_no`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC",

        'sebo_palet_detaylari' => "CREATE TABLE IF NOT EXISTS `sebo_palet_detaylari` (
  `id`            INT AUTO_INCREMENT PRIMARY KEY,
  `sebo_ref`      BIGINT         NOT NULL,
  `belge_ref`     BIGINT         NOT NULL,
  `cari_ref`      BIGINT         NULL DEFAULT NULL,
  `stok_ref`      BIGINT         NULL DEFAULT NULL,
  `ambalaj_ref`   BIGINT         NULL DEFAULT NULL,
  `amb_dara`      DECIMAL(12,2)  NULL DEFAULT NULL,
  `adet`          DECIMAL(14,3)  NULL DEFAULT NULL,
  `darali`        DECIMAL(14,4)  NULL DEFAULT NULL,
  `dara`          DECIMAL(14,4)  NULL DEFAULT NULL,
  `safi`          DECIMAL(14,4)  NULL DEFAULT NULL,
  UNIQUE KEY `uq_sebopd_ref` (`sebo_ref`),
  KEY `idx_sebopd_belge` (`belge_ref`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC",
    ];
}

/** Araç Yükleme aynası (yalnız migrate.php › "SEBO Köprüsü" kartı). @return array<string,string> */
function sebo_yukleme_tablolar(): array
{
    return [
        'sebo_yukleme_fisleri' => "CREATE TABLE IF NOT EXISTS `sebo_yukleme_fisleri` (
  `id`              INT AUTO_INCREMENT PRIMARY KEY,
  `sebo_ref`        BIGINT         NOT NULL,
  `tarih`           DATE           NULL DEFAULT NULL,
  `belge_no`        BIGINT         NULL DEFAULT NULL,
  `parti_no`        VARCHAR(40)    NOT NULL DEFAULT '',
  `cari_ref`        BIGINT         NULL DEFAULT NULL,
  `palet`           DECIMAL(14,3)  NULL DEFAULT NULL,
  `adet`            DECIMAL(14,3)  NULL DEFAULT NULL,
  `darali`          DECIMAL(16,4)  NULL DEFAULT NULL,
  `dara`            DECIMAL(16,4)  NULL DEFAULT NULL,
  `safi`            DECIMAL(16,4)  NULL DEFAULT NULL,
  `nakliyatci_ref`  BIGINT         NULL DEFAULT NULL,
  `plaka`           VARCHAR(20)    NOT NULL DEFAULT '',
  `dorse`           VARCHAR(20)    NOT NULL DEFAULT '',
  `sofor`           VARCHAR(40)    NOT NULL DEFAULT '',
  `aciklama`        VARCHAR(160)   NOT NULL DEFAULT '',
  `aciklama2`       VARCHAR(160)   NOT NULL DEFAULT '',
  `depo_ref`        BIGINT         NULL DEFAULT NULL,
  `dov_ref`         BIGINT         NULL DEFAULT NULL,
  `dov_kuru`        DECIMAL(14,4)  NULL DEFAULT NULL,
  `ftr_ref`         BIGINT         NULL DEFAULT NULL,
  `sube_ref`        BIGINT         NULL DEFAULT NULL,
  `bek_ref`         BIGINT         NULL DEFAULT NULL,
  `user_name`       VARCHAR(20)    NOT NULL DEFAULT '',
  `user_act`        VARCHAR(20)    NOT NULL DEFAULT '',
  `user_time`       DATETIME       NULL DEFAULT NULL,
  `iptal`           TINYINT(1)     NOT NULL DEFAULT 0,
  `silindi`         TINYINT(1)     NOT NULL DEFAULT 0,
  `ozet_hash`       CHAR(40)       NOT NULL DEFAULT '',
  `tam_kimlik`      VARCHAR(40)    NOT NULL DEFAULT '',
  `ilk_gorulme`     DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `son_gorulme`     DATETIME       NULL DEFAULT NULL,
  `degisme`         DATETIME       NULL DEFAULT NULL,
  UNIQUE KEY `uq_seboyf_ref` (`sebo_ref`),
  KEY `idx_seboyf_tarih` (`tarih`, `sebo_ref`),
  KEY `idx_seboyf_belge` (`belge_no`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC",

        'sebo_yukleme_detaylari' => "CREATE TABLE IF NOT EXISTS `sebo_yukleme_detaylari` (
  `id`              INT AUTO_INCREMENT PRIMARY KEY,
  `sebo_ref`        BIGINT         NOT NULL,
  `belge_ref`       BIGINT         NOT NULL,
  `satir_no`        INT            NULL DEFAULT NULL,
  `stok_ref`        BIGINT         NULL DEFAULT NULL,
  `ambalaj_ref`     BIGINT         NULL DEFAULT NULL,
  `palet_ref`       BIGINT         NULL DEFAULT NULL,
  `paletfisi_ref`   BIGINT         NULL DEFAULT NULL,
  `adet`            DECIMAL(14,3)  NULL DEFAULT NULL,
  `darali`          DECIMAL(16,4)  NULL DEFAULT NULL,
  `dara`            DECIMAL(16,4)  NULL DEFAULT NULL,
  `plt_dara`        DECIMAL(12,4)  NULL DEFAULT NULL,
  `amb_dara`        DECIMAL(12,4)  NULL DEFAULT NULL,
  `safi`            DECIMAL(16,4)  NULL DEFAULT NULL,
  `aciklama`        VARCHAR(120)   NOT NULL DEFAULT '',
  UNIQUE KEY `uq_seboyd_ref` (`sebo_ref`),
  KEY `idx_seboyd_belge` (`belge_ref`),
  KEY `idx_seboyd_paletfisi` (`paletfisi_ref`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC",
    ];
}

/**
 * Araç yükleme EK alanları (ajan 1.12.0, sahip isteği): şoför telefonu, şoför notu, NOTLAR. Ana ayna tablosuna ALTER atmamak için
 * ayrı tablo (sebo_ref başına tek satır; yalnız migrate.php › "SEBO Köprüsü" kartı). Yoksa ayna eskisi gibi çalışır, ek alanlar yazılmaz.
 * Şoför TC hiç okunmaz/saklanmaz. @return array<string,string>
 */
function sebo_yukleme_ek_tablolar(): array
{
    return [
        'sebo_yukleme_ek' => "CREATE TABLE IF NOT EXISTS `sebo_yukleme_ek` (
  `sebo_ref`        BIGINT         NOT NULL PRIMARY KEY,
  `sofor_tel`       VARCHAR(40)    NOT NULL DEFAULT '',
  `sofor_not`       VARCHAR(160)   NOT NULL DEFAULT '',
  `notlar`          TEXT           NULL,
  `guncelleme`      DATETIME       NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC",
    ];
}

/**
 * v694: İhracat faturasının "GİB'e gönderildi" işareti (bizim tablomuz; SEBO'da karşılığı yok). sebo_ref = SEBO ihracat faturası REF'i.
 * İşaret konunca faturanın içinden palet düzenleme kapanır. Silme yok: kaldırmak gonderildi = 0 yazar (kim / ne zaman audit_log'da).
 * @return array<string,string>
 */
function sebo_fatura_gib_tablolar(): array
{
    return [
        'sebo_fatura_gib' => "CREATE TABLE IF NOT EXISTS `sebo_fatura_gib` (
  `sebo_ref`        BIGINT         NOT NULL PRIMARY KEY,
  `gonderildi`      TINYINT(1)     NOT NULL DEFAULT 0,
  `isaretleyen`     INT            NULL DEFAULT NULL,
  `isaret_zamani`   DATETIME       NULL DEFAULT NULL,
  `aciklama`        VARCHAR(160)   NULL DEFAULT NULL,
  `updated_at`      DATETIME       NULL DEFAULT NULL,
  KEY `idx_sebo_fatura_gib_gonderildi` (`gonderildi`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC",
    ];
}

/**
 * v743: İhracat faturası EK alanları (ajan 1.30.0): NET_TUTAR, MASRAF_TUTAR, NOTLAR ve satırların PALET_REFLERI'si
 * (JSON: {"satır ref": "tanım;palet|tanım;palet"}). Ana ayna tablosuna ALTER atmamak için ayrı tablo (sebo_yukleme_ek deseni;
 * sebo_ref başına tek satır). Yoksa ayna eskisi gibi çalışır, ek alanlar yazılmaz. @return array<string,string>
 */
function sebo_fatura_ek_tablolar(): array
{
    return [
        'sebo_fatura_ek' => "CREATE TABLE IF NOT EXISTS `sebo_fatura_ek` (
  `sebo_ref`        BIGINT         NOT NULL PRIMARY KEY,
  `net_tutar`       DECIMAL(18,4)  NULL DEFAULT NULL,
  `masraf_tutar`    DECIMAL(18,4)  NULL DEFAULT NULL,
  `notlar`          TEXT           NULL,
  `palet_refleri`   MEDIUMTEXT     NULL,
  `guncelleme`      DATETIME       NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC",
    ];
}

/** İhracat faturası ek alan tablosu (sebo_fatura_ek) var mı? Önbelleksiz (göç kartı sonrası hemen görünsün). */
function sebo_fatura_ek_hazir(PDO $pdo): bool
{
    try {
        $pdo->query('SELECT 1 FROM `sebo_fatura_ek` LIMIT 0');
        return true;
    } catch (PDOException $e) {
        return false;
    }
}

/**
 * İhracat faturası aynası (IHRACATFATURASI + IHRACATFATURADETAY + IHRACATFATURAMALIYET; salt okunur ikiz; yalnız migrate.php ›
 * "SEBO Köprüsü" kartı). Net tutar, masraf, NOTLAR ve satırın PALET_REFLERI'si sebo_fatura_ek'te. @return array<string,string>
 */
function sebo_fatura_tablolar(): array
{
    return [
        'sebo_ihracat_faturalari' => "CREATE TABLE IF NOT EXISTS `sebo_ihracat_faturalari` (
  `id`              INT AUTO_INCREMENT PRIMARY KEY,
  `sebo_ref`        BIGINT         NOT NULL,
  `tarih`           DATE           NULL DEFAULT NULL,
  `belge_no`        BIGINT         NULL DEFAULT NULL,
  `fatura_no`       BIGINT         NULL DEFAULT NULL,
  `cari_ref`        BIGINT         NULL DEFAULT NULL,
  `palet`           DECIMAL(14,3)  NULL DEFAULT NULL,
  `adet`            DECIMAL(14,3)  NULL DEFAULT NULL,
  `darali`          DECIMAL(16,4)  NULL DEFAULT NULL,
  `dara`            DECIMAL(16,4)  NULL DEFAULT NULL,
  `safi`            DECIMAL(16,4)  NULL DEFAULT NULL,
  `fire`            DECIMAL(16,4)  NULL DEFAULT NULL,
  `net`             DECIMAL(16,4)  NULL DEFAULT NULL,
  `tutar`           DECIMAL(18,4)  NULL DEFAULT NULL,
  `maliyet_tutar`   DECIMAL(18,4)  NULL DEFAULT NULL,
  `dov_ref`         BIGINT         NULL DEFAULT NULL,
  `dov_kodu`        VARCHAR(10)    NOT NULL DEFAULT '',
  `dov_kuru`        DECIMAL(14,4)  NULL DEFAULT NULL,
  `gonderim_sekli`  INT            NULL DEFAULT NULL,
  `teslim_kodu`     VARCHAR(10)    NOT NULL DEFAULT '',
  `teslim_yeri`     VARCHAR(60)    NOT NULL DEFAULT '',
  `cikis_yeri`      VARCHAR(60)    NOT NULL DEFAULT '',
  `aciklama`        VARCHAR(160)   NOT NULL DEFAULT '',
  `sube_ref`        BIGINT         NULL DEFAULT NULL,
  `avans`           DECIMAL(18,4)  NULL DEFAULT NULL,
  `gcb_no`          VARCHAR(20)    NOT NULL DEFAULT '',
  `gonderici`       VARCHAR(80)    NOT NULL DEFAULT '',
  `takip_no`        VARCHAR(20)    NOT NULL DEFAULT '',
  `kdv_orani`       DECIMAL(6,2)   NULL DEFAULT NULL,
  `kdv_tutari`      DECIMAL(18,4)  NULL DEFAULT NULL,
  `user_name`       VARCHAR(20)    NOT NULL DEFAULT '',
  `user_act`        VARCHAR(20)    NOT NULL DEFAULT '',
  `user_time`       DATETIME       NULL DEFAULT NULL,
  `iptal`           TINYINT(1)     NOT NULL DEFAULT 0,
  `silindi`         TINYINT(1)     NOT NULL DEFAULT 0,
  `ozet_hash`       CHAR(40)       NOT NULL DEFAULT '',
  `tam_kimlik`      VARCHAR(40)    NOT NULL DEFAULT '',
  `ilk_gorulme`     DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `son_gorulme`     DATETIME       NULL DEFAULT NULL,
  `degisme`         DATETIME       NULL DEFAULT NULL,
  UNIQUE KEY `uq_seboif_ref` (`sebo_ref`),
  KEY `idx_seboif_tarih` (`tarih`, `sebo_ref`),
  KEY `idx_seboif_belge` (`belge_no`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC",

        'sebo_ihracat_fatura_detaylari' => "CREATE TABLE IF NOT EXISTS `sebo_ihracat_fatura_detaylari` (
  `id`              INT AUTO_INCREMENT PRIMARY KEY,
  `sebo_ref`        BIGINT         NOT NULL,
  `belge_ref`       BIGINT         NOT NULL,
  `satir_no`        INT            NULL DEFAULT NULL,
  `stok_ref`        BIGINT         NULL DEFAULT NULL,
  `ambalaj_ref`     BIGINT         NULL DEFAULT NULL,
  `palet`           DECIMAL(14,3)  NULL DEFAULT NULL,
  `adet`            DECIMAL(14,3)  NULL DEFAULT NULL,
  `darali`          DECIMAL(16,4)  NULL DEFAULT NULL,
  `dara`            DECIMAL(16,4)  NULL DEFAULT NULL,
  `safi`            DECIMAL(16,4)  NULL DEFAULT NULL,
  `fire`            DECIMAL(16,4)  NULL DEFAULT NULL,
  `net`             DECIMAL(16,4)  NULL DEFAULT NULL,
  `fiyat`           DECIMAL(18,4)  NULL DEFAULT NULL,
  `tutar`           DECIMAL(18,4)  NULL DEFAULT NULL,
  `maliyet_fiyat`   DECIMAL(18,4)  NULL DEFAULT NULL,
  `yukleme_ref`     BIGINT         NULL DEFAULT NULL,
  UNIQUE KEY `uq_seboifd_ref` (`sebo_ref`),
  KEY `idx_seboifd_belge` (`belge_ref`),
  KEY `idx_seboifd_yukleme` (`yukleme_ref`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC",

        'sebo_ihracat_fatura_maliyetleri' => "CREATE TABLE IF NOT EXISTS `sebo_ihracat_fatura_maliyetleri` (
  `id`               INT AUTO_INCREMENT PRIMARY KEY,
  `sebo_ref`         BIGINT         NOT NULL,
  `belge_ref`        BIGINT         NOT NULL,
  `grubu`            CHAR(1)        NOT NULL DEFAULT '',
  `tanim_ref`        BIGINT         NULL DEFAULT NULL,
  `stok_ref`         BIGINT         NULL DEFAULT NULL,
  `urun_ref`         BIGINT         NULL DEFAULT NULL,
  `miktar`           DECIMAL(18,4)  NULL DEFAULT NULL,
  `fiyat`            DECIMAL(18,4)  NULL DEFAULT NULL,
  `tutar`            DECIMAL(18,4)  NULL DEFAULT NULL,
  `hesaplanan_fiyat` DECIMAL(18,4)  NULL DEFAULT NULL,
  UNIQUE KEY `uq_seboifm_ref` (`sebo_ref`),
  KEY `idx_seboifm_belge` (`belge_ref`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC",
    ];
}

/** İhracat faturası ayna tabloları var mı? (olumlu sonuç istek içi önbellekte.) */
function sebo_fatura_hazir(PDO $pdo): bool
{
    static $var = [];
    $k = spl_object_id($pdo);
    if (isset($var[$k])) return true;
    try {
        foreach (array_keys(sebo_fatura_tablolar()) as $t) $pdo->query("SELECT 1 FROM `$t` LIMIT 0");
        return $var[$k] = true;
    } catch (PDOException $e) {
        return false;
    }
}

/**
 * Alış faturası aynası (ALISFATURASI + ALISFATURADETAY; salt okunur ikiz; yalnız migrate.php › "SEBO Köprüsü" kartı).
 * Sonradan eklenen kolonlar (şoför, plaka, navlun, notlar …) sebo_alis_ek_kolonlar()'dadır; şoförün TC'si hiç tutulmaz. @return array<string,string>
 */
function sebo_alis_tablolar(): array
{
    return [
        'sebo_alis_faturalari' => "CREATE TABLE IF NOT EXISTS `sebo_alis_faturalari` (
  `id`                INT AUTO_INCREMENT PRIMARY KEY,
  `sebo_ref`          BIGINT         NOT NULL,
  `tarih`             DATE           NULL DEFAULT NULL,
  `belge_no`          BIGINT         NULL DEFAULT NULL,
  `sayfa`             INT            NULL DEFAULT NULL,
  `cari_ref`          BIGINT         NULL DEFAULT NULL,
  `fatura_tipi`       INT            NULL DEFAULT NULL,
  `e_fatura_ref`      BIGINT         NULL DEFAULT NULL,
  `e_profil`          VARCHAR(30)    NOT NULL DEFAULT '',
  `e_belgetipi`       VARCHAR(30)    NOT NULL DEFAULT '',
  `irsaliye_no`       VARCHAR(50)    NOT NULL DEFAULT '',
  `irsaliye_tarihi`   DATE           NULL DEFAULT NULL,
  `burut_toplam`      DECIMAL(18,4)  NULL DEFAULT NULL,
  `indirim_toplami`   DECIMAL(18,4)  NULL DEFAULT NULL,
  `ara_toplam`        DECIMAL(18,4)  NULL DEFAULT NULL,
  `rusum_toplami`     DECIMAL(18,4)  NULL DEFAULT NULL,
  `matrah_toplami`    DECIMAL(18,4)  NULL DEFAULT NULL,
  `kdv_toplami`       DECIMAL(18,4)  NULL DEFAULT NULL,
  `kdv_tev_toplami`   DECIMAL(18,4)  NULL DEFAULT NULL,
  `net_toplam`        DECIMAL(18,4)  NULL DEFAULT NULL,
  `fatura_toplami`    DECIMAL(18,4)  NULL DEFAULT NULL,
  `belge_toplami`     DECIMAL(18,4)  NULL DEFAULT NULL,
  `ilk_tahsilat`      DECIMAL(18,4)  NULL DEFAULT NULL,
  `tahsil_kasa_ref`   BIGINT         NULL DEFAULT NULL,
  `tahsil_pos_ref`    BIGINT         NULL DEFAULT NULL,
  `doviz_kuru`        DECIMAL(14,4)  NULL DEFAULT NULL,
  `aciklama`          VARCHAR(100)   NOT NULL DEFAULT '',
  `depo_ref`          BIGINT         NULL DEFAULT NULL,
  `sube_ref`          BIGINT         NULL DEFAULT NULL,
  `iade`              TINYINT(1)     NOT NULL DEFAULT 0,
  `iade_belge_no`     VARCHAR(16)    NOT NULL DEFAULT '',
  `iade_belge_tarihi` DATE           NULL DEFAULT NULL,
  `vade`              DATE           NULL DEFAULT NULL,
  `user_name`         VARCHAR(20)    NOT NULL DEFAULT '',
  `user_act`          VARCHAR(20)    NOT NULL DEFAULT '',
  `user_time`         DATETIME       NULL DEFAULT NULL,
  `iptal`             TINYINT(1)     NOT NULL DEFAULT 0,
  `silindi`           TINYINT(1)     NOT NULL DEFAULT 0,
  `ozet_hash`         CHAR(40)       NOT NULL DEFAULT '',
  `tam_kimlik`        VARCHAR(40)    NOT NULL DEFAULT '',
  `ilk_gorulme`       DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `son_gorulme`       DATETIME       NULL DEFAULT NULL,
  `degisme`           DATETIME       NULL DEFAULT NULL,
  UNIQUE KEY `uq_seboaf_ref` (`sebo_ref`),
  KEY `idx_seboaf_tarih` (`tarih`, `sebo_ref`),
  KEY `idx_seboaf_belge` (`belge_no`),
  KEY `idx_seboaf_cari` (`cari_ref`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC",

        'sebo_alis_fatura_detaylari' => "CREATE TABLE IF NOT EXISTS `sebo_alis_fatura_detaylari` (
  `id`               INT AUTO_INCREMENT PRIMARY KEY,
  `sebo_ref`         BIGINT         NOT NULL,
  `belge_ref`        BIGINT         NOT NULL,
  `satir_no`         INT            NULL DEFAULT NULL,
  `stok_ref`         BIGINT         NULL DEFAULT NULL,
  `mustahsil_ref`    BIGINT         NULL DEFAULT NULL,
  `kap_ref`          BIGINT         NULL DEFAULT NULL,
  `adet`             DECIMAL(16,4)  NULL DEFAULT NULL,
  `birim_ref`        BIGINT         NULL DEFAULT NULL,
  `birim_kodu`       VARCHAR(10)    NOT NULL DEFAULT '',
  `miktar`           DECIMAL(16,4)  NULL DEFAULT NULL,
  `brm_carpan`       DECIMAL(10,4)  NULL DEFAULT NULL,
  `ilk_fiyat`        DECIMAL(18,4)  NULL DEFAULT NULL,
  `fiyat`            DECIMAL(18,4)  NULL DEFAULT NULL,
  `indirim_orani1`   DECIMAL(8,2)   NULL DEFAULT NULL,
  `indirim_orani2`   DECIMAL(8,2)   NULL DEFAULT NULL,
  `indirim_orani3`   DECIMAL(8,2)   NULL DEFAULT NULL,
  `indirim_tutari1`  DECIMAL(18,4)  NULL DEFAULT NULL,
  `indirim_tutari2`  DECIMAL(18,4)  NULL DEFAULT NULL,
  `indirim_tutari3`  DECIMAL(18,4)  NULL DEFAULT NULL,
  `rusum_orani`      DECIMAL(8,2)   NULL DEFAULT NULL,
  `rusum_tutari`     DECIMAL(18,4)  NULL DEFAULT NULL,
  `kdv_orani`        DECIMAL(8,2)   NULL DEFAULT NULL,
  `kdv_tutari`       DECIMAL(18,4)  NULL DEFAULT NULL,
  `kdv_tev_orani`    DECIMAL(8,2)   NULL DEFAULT NULL,
  `kdv_tev_tutari`   DECIMAL(18,4)  NULL DEFAULT NULL,
  `burut_tutar`      DECIMAL(18,4)  NULL DEFAULT NULL,
  `net_tutar`        DECIMAL(18,4)  NULL DEFAULT NULL,
  `marka`            VARCHAR(30)    NOT NULL DEFAULT '',
  `parti_no`         VARCHAR(15)    NOT NULL DEFAULT '',
  `aciklama`         VARCHAR(60)    NOT NULL DEFAULT '',
  `gtn`              VARCHAR(20)    NOT NULL DEFAULT '',
  UNIQUE KEY `uq_seboafd_ref` (`sebo_ref`),
  KEY `idx_seboafd_belge` (`belge_ref`),
  KEY `idx_seboafd_stok` (`stok_ref`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC",
    ];
}

/**
 * v751: alış faturası aynasına eklenen kolonlar (ajan 1.31.0; stok giriş aynasında YOK, satışta sebo_satis_ek_kolonlar). Hepsi NULL olabilir:
 * NULL = bu alan henüz okunmadı; '' / 0 = okundu, SEBO'da boş. Şoförün TC'si bilerek yok. tablo → kolon → tanım.
 * @return array<string,array<string,string>>
 */
function sebo_alis_ek_kolonlar(): array
{
    $ref = 'BIGINT NULL DEFAULT NULL'; $sayi = 'DECIMAL(18,4) NULL DEFAULT NULL'; $metin = static fn(int $n): string => "VARCHAR($n) NULL DEFAULT NULL";
    return [
        'sebo_alis_faturalari' => ['cari_sube_ref' => $ref, 'plasiyer_ref' => $ref, 'mh_fis_ref' => $ref, 'hks_bildirim_turu' => $ref, 'hks_isyeri_id' => $ref, 'hks_sifat' => $ref,
            'hks_ihracat' => $ref, 'gonderim_sekli' => $ref, 'teslim_kodu' => $metin(20), 'navlun' => $sayi, 'sigorta' => $sayi, 'plaka' => $metin(20), 'sofor' => $metin(60),
            'sofor_tel' => $metin(40), 'sofor_not' => $metin(160), 'nakliyatci' => $metin(80), 'seri' => $metin(10), 'cikis_yeri' => $metin(120), 'teslim_yeri' => $metin(120),
            'notlar' => 'TEXT NULL'],
        'sebo_alis_fatura_detaylari' => ['kar_orani' => $sayi, 'kdv_tev_ref' => $ref, 'a_kunye' => $metin(40), 's_kunye' => $metin(40)],
    ];
}

/**
 * v756: aynı ek alanlar satış faturası aynasında (ajan 1.34.0). SATISFATURASI ile ALISFATURASI aynı kolonları taşır; bulunmayan kolon okunmaz, boş kalır.
 * @return array<string,array<string,string>>
 */
function sebo_satis_ek_kolonlar(): array
{
    return array_combine(['sebo_satis_faturalari', 'sebo_satis_fatura_detaylari'], array_values(sebo_alis_ek_kolonlar()));
}

/**
 * v753: ödemeyi faturaya bağlayan alanlar (ajan 1.32.0): ilgi_bt + ilgi_ref = ödemenin bağlı olduğu belge (AF = alış faturası).
 * NULL = henüz okunmadı; ilgi_ref 0 = okundu, bir belgeye bağlı değil.
 * @return array<string,array<string,string>>
 */
function sebo_cari_ilgi_kolonlar(): array
{
    return ['sebo_cari_hareketleri' => ['ilgi_bt' => 'VARCHAR(4) NULL DEFAULT NULL', 'ilgi_ref' => 'BIGINT NULL DEFAULT NULL']];
}

/**
 * v787: kasa fişi aynası ek kolonları (ajan 1.36.0): ilgi_bt / ilgi_ref (bağlı belge), mh_fis_ref (muhasebe fişi),
 * hareket_sinifi ve mf_olustur (KASAHAREKETTIP.MF_OLUSTUR: 1 = '+', 0 = '-'). NULL = henüz okunmadı (eski köprü / kart çalışmadan önce).
 * @return array<string,array<string,string>>
 */
function sebo_kasa_ek_kolonlar(): array
{
    return ['sebo_kasa_hareketleri' => [
        'ilgi_bt'        => 'VARCHAR(4) NULL DEFAULT NULL',
        'ilgi_ref'       => 'BIGINT NULL DEFAULT NULL',
        'mh_fis_ref'     => 'BIGINT NULL DEFAULT NULL',
        'hareket_sinifi' => 'TINYINT NULL DEFAULT NULL',
        'mf_olustur'     => 'TINYINT(1) NULL DEFAULT NULL',
    ]];
}

/** Listedeki kolonların hepsi var mı? (olumlu sonuç istek içi önbellekte; false iken her şey eskisi gibi çalışır.) */
function sebo_ek_kolon_hazir(PDO $pdo, string $ad, array $kolonlar): bool
{
    static $var = [];
    $k = $ad . spl_object_id($pdo);
    if (isset($var[$k])) return true;
    try {
        foreach ($kolonlar as $t => $l) $pdo->query('SELECT `' . implode('`, `', array_keys($l)) . "` FROM `$t` LIMIT 0");
        return $var[$k] = true;
    } catch (PDOException $e) {
        return false;
    }
}

function sebo_alis_ek_hazir(PDO $pdo): bool { return sebo_ek_kolon_hazir($pdo, 'alis', sebo_alis_ek_kolonlar()); }
function sebo_satis_ek_hazir(PDO $pdo): bool { return sebo_ek_kolon_hazir($pdo, 'satis', sebo_satis_ek_kolonlar()); }
function sebo_cari_ilgi_hazir(PDO $pdo): bool { return sebo_ek_kolon_hazir($pdo, 'ilgi', sebo_cari_ilgi_kolonlar()); }
function sebo_kasa_ek_hazir(PDO $pdo): bool { return sebo_ek_kolon_hazir($pdo, 'kasa_ek', sebo_kasa_ek_kolonlar()); }

/** Eksik ek kolonları ekler (tekrar çalıştırılabilir; var olan kolona ve veriye dokunmaz). Yalnız sebo_kopru_migrate çağırır. */
function sebo_alis_ek_migrate(PDO $pdo): array
{
    $rapor = [];
    foreach (sebo_alis_ek_kolonlar() + sebo_satis_ek_kolonlar() + sebo_cari_ilgi_kolonlar() + sebo_kasa_ek_kolonlar() as $t => $l) {
        $eklenen = 0; $hata = '';
        foreach ($l as $k => $tanim) {
            try { $pdo->query("SELECT `$k` FROM `$t` LIMIT 0"); continue; } catch (PDOException $e) { /* kolon yok: eklenir */ }
            try { $pdo->exec("ALTER TABLE `$t` ADD COLUMN `$k` $tanim"); $eklenen++; }
            catch (PDOException $e) { error_log("[sebo_kopru_migrate] $t.$k: " . $e->getMessage()); $hata = $k; }
        }
        // Ödemeler faturaya göre aranır; dizin yalnız kolon ilk eklendiğinde kurulur, kurulamazsa kolonlar yine çalışır (yalnız yavaş).
        if ($eklenen && $hata === '' && $t === 'sebo_cari_hareketleri' && isset($l['ilgi_ref'])) {
            try { $pdo->exec("CREATE INDEX `idx_sebochr_ilgi` ON `$t` (`ilgi_ref`, `ilgi_bt`)"); } catch (PDOException $e) { error_log("[sebo_kopru_migrate] $t dizin: " . $e->getMessage()); }
        }
        $rapor[] = ['tablo' => 'ek kolonlar: ' . $t, 'durum' => $hata !== '' ? 'hata' : ($eklenen ? 'olusturuldu' : 'var'),
            'mesaj' => $hata !== '' ? "Kolon eklenemedi: $hata (ayrıntı sunucu günlüğünde)." : ($eklenen ? "$eklenen kolon eklendi." : 'Kolonlar zaten var.')];
    }
    return $rapor;
}

/** Stok giriş fişi aynası: alış faturası tablolarıyla AYNI kolonlar (STOKGIRISFISI = ALISFATURASI kolonları). */
function sebo_stok_giris_tablolar(): array
{
    $o = [];
    foreach (sebo_alis_tablolar() as $ad => $ddl) {
        $yeniAd = $ad === 'sebo_alis_faturalari' ? 'sebo_stok_giris_fisleri' : 'sebo_stok_giris_detaylari';
        $o[$yeniAd] = str_replace(['`' . $ad . '`', '_seboaf'], ['`' . $yeniAd . '`', '_sebosg'], $ddl);
    }
    return $o;
}

/** Satış faturası aynası: alış faturası tablolarıyla AYNI kolonlar (SATISFATURASI = ALISFATURASI kolonları). */
function sebo_satis_tablolar(): array
{
    $o = [];
    foreach (sebo_alis_tablolar() as $ad => $ddl) {
        $yeniAd = $ad === 'sebo_alis_faturalari' ? 'sebo_satis_faturalari' : 'sebo_satis_fatura_detaylari';
        $o[$yeniAd] = str_replace(['`' . $ad . '`', '_seboaf'], ['`' . $yeniAd . '`', '_sebosf'], $ddl);
    }
    return $o;
}

/**
 * Ek ayna modülleri (v658): her modülün kümeleri ve sayfası. Küme = bir SEBO tablosunun aynası (başlık ya da satır).
 * @return array<string,array{kumeler:list<string>,sayfa:string,ad:string}>
 */
function sebo_ek_ayna_moduller(): array
{
    return [
        'cek'          => ['kumeler' => ['cek', 'cek_hareket'], 'sayfa' => 'sebo_cek_dekontu', 'ad' => 'Çek dekontu'],
        'cari_dekont'  => ['kumeler' => ['cari_dekont', 'cari_dekont_detay'], 'sayfa' => 'sebo_cari_hareketler', 'ad' => 'Cari dekont'],
        'dovizli_fis'  => ['kumeler' => ['dovizli_fis'], 'sayfa' => 'sebo_dovizli_cari_fisleri', 'ad' => 'Dövizli cari fiş'],
        'stok_donusum' => ['kumeler' => ['stok_donusum', 'stok_donusum_detay'], 'sayfa' => 'sebo_stok_donusum_fisleri', 'ad' => 'Stok dönüşüm fişi'],
        'transfer'     => ['kumeler' => ['transfer', 'transfer_detay'], 'sayfa' => 'sebo_transfer_fisleri', 'ad' => 'Transfer fişi'],
    ];
}

/**
 * Ek ayna kümeleri sözleşmesi (ajan okuyucusu SEBO_EK_AYNA_SQL ile AYNI kolon adları, küçük harf). Tip: i tam sayı · f ondalık ·
 * s<N> metin (en çok N) · d tarih · t tarih-saat. `bag` = satır kümesinde başlık REF'ini tutan kolon. sebo_ref = SEBO REF (kolon listesinde yok).
 * @return array<string,array{modul:string,tablo:string,onek:string,bag:?string,kolonlar:array<string,string>}>
 */
function sebo_ek_ayna_kumeler(): array
{
    $kul = ['user_name' => 's20', 'user_act' => 's20', 'user_time' => 't'];
    return [
        'cek' => ['modul' => 'cek', 'tablo' => 'sebo_cek_dekontlari', 'onek' => 'sebock', 'bag' => null, 'kolonlar' => [
            'tarih' => 'd', 'belge_no' => 'i', 'belge_tipi' => 's4', 'cari_ref' => 'i', 'giren' => 'f', 'cikan' => 'f', 'banka_ref' => 'i', 'vade' => 'd',
            'evrak_no' => 's20', 'sube_ref' => 'i', 'aciklama' => 's100', 'aciklama2' => 's100', 'devir' => 'i'] + $kul],
        'cek_hareket' => ['modul' => 'cek', 'tablo' => 'sebo_cek_hareketleri', 'onek' => 'sebockh', 'bag' => 'belge_ref', 'kolonlar' => [
            'belge_ref' => 'i', 'tarih' => 'd', 'islem_tipi' => 'i', 'cari_ref' => 'i', 'kasa_ref' => 'i', 'ilkdekont' => 'i', 'aciklama' => 's100',
            'sube_ref' => 'i'] + $kul],
        'cari_dekont' => ['modul' => 'cari_dekont', 'tablo' => 'sebo_cari_dekontlari', 'onek' => 'sebocd', 'bag' => null, 'kolonlar' => [
            'tarih' => 'd', 'belge_no' => 'i', 'tip_ref' => 'i', 'ozel_kodu' => 's20', 'aciklama' => 's100', 'borc' => 'f', 'alacak' => 'f', 'sube_ref' => 'i'] + $kul],
        'cari_dekont_detay' => ['modul' => 'cari_dekont', 'tablo' => 'sebo_cari_dekont_detaylari', 'onek' => 'sebocdd', 'bag' => 'belge_ref', 'kolonlar' => [
            'belge_ref' => 'i', 'satir_no' => 'i', 'cari_ref' => 'i', 'cari_dov_ref' => 'i', 'evrak_no' => 's20', 'borc' => 'f', 'alacak' => 'f', 'aciklama' => 's60']],
        'dovizli_fis' => ['modul' => 'dovizli_fis', 'tablo' => 'sebo_dovizli_fisler', 'onek' => 'sebodc', 'bag' => null, 'kolonlar' => [
            'tarih' => 'd', 'belge_no' => 'i', 'belge_tipi' => 's4', 'cari_ref' => 'i', 'giren' => 'f', 'cikan' => 'f', 'ozel_kodu' => 's20',
            'tanim_ref' => 'i', 'sube_ref' => 'i', 'aciklama' => 's100', 'aciklama2' => 's100', 'hareket_sinifi' => 'i', 'etkisiz' => 'i',
            'dov_ref' => 'i', 'dov_kodu' => 's10', 'dov_kuru' => 'f', 'dov_giren' => 'f', 'dov_cikan' => 'f'] + $kul],
        'stok_donusum' => ['modul' => 'stok_donusum', 'tablo' => 'sebo_stok_donusumleri', 'onek' => 'sebosd', 'bag' => null, 'kolonlar' => [
            'tarih' => 'd', 'belge_no' => 'i', 'stok_ref' => 'i', 'cari_ref' => 'i', 'aciklama' => 's80', 'aciklama2' => 's80', 'sube_ref' => 'i',
            'adet' => 'f', 'darali' => 'f', 'dara' => 'f', 'safi' => 'f', 'fiyat' => 'f', 'tutar' => 'f'] + $kul],
        'stok_donusum_detay' => ['modul' => 'stok_donusum', 'tablo' => 'sebo_stok_donusum_detaylari', 'onek' => 'sebosdd', 'bag' => 'belge_ref', 'kolonlar' => [
            'belge_ref' => 'i', 'cari_ref' => 'i', 'stok_ref' => 'i', 'ambalaj_ref' => 'i', 'amb_dara' => 'f', 'adet' => 'f', 'darali' => 'f',
            'dara' => 'f', 'safi' => 'f', 'fiyat' => 'f', 'tutar' => 'f']],
        'transfer' => ['modul' => 'transfer', 'tablo' => 'sebo_transfer_fisleri', 'onek' => 'sebotr', 'bag' => null, 'kolonlar' => [
            'tarih' => 'd', 'belge_no' => 'i', 'belge_toplami' => 'f', 'gonderen_sube_ref' => 'i', 'gonderen_depo_ref' => 'i', 'alan_sube_ref' => 'i',
            'alan_depo_ref' => 'i', 'aciklama' => 's100', 'sube_ref' => 'i'] + $kul],
        'transfer_detay' => ['modul' => 'transfer', 'tablo' => 'sebo_transfer_detaylari', 'onek' => 'sebotrd', 'bag' => 'belge_ref', 'kolonlar' => [
            'belge_ref' => 'i', 'satir_no' => 'i', 'stok_ref' => 'i', 'adet' => 'f', 'miktar' => 'f', 'ilk_fiyat' => 'f', 'fiyat' => 'f',
            'net_tutar' => 'f', 'parti_no' => 's20', 'aciklama' => 's60']],
    ];
}

/** Ek ayna tablolarının DDL'i (sözleşmeden türetilir; yalnız CREATE TABLE IF NOT EXISTS). @return array<string,string> */
function sebo_ek_ayna_tablolar(?string $modul = null): array
{
    $o = [];
    foreach (sebo_ek_ayna_kumeler() as $k) {
        if ($modul !== null && $k['modul'] !== $modul) continue;
        $sat = ["  `id`          INT AUTO_INCREMENT PRIMARY KEY", "  `sebo_ref`    BIGINT         NOT NULL"];
        foreach ($k['kolonlar'] as $ad => $tip) {
            $sat[] = '  `' . $ad . '` ' . match ($tip[0]) {
                'i' => 'BIGINT         NULL DEFAULT NULL',
                'f' => 'DECIMAL(18,4)  NULL DEFAULT NULL',
                'd' => 'DATE           NULL DEFAULT NULL',
                't' => 'DATETIME       NULL DEFAULT NULL',
                's' => 'VARCHAR(' . (int)substr($tip, 1) . ") NOT NULL DEFAULT ''",
            };
        }
        $sat[] = "  `ozet_hash`   CHAR(40)       NOT NULL DEFAULT ''";
        $sat[] = "  `tam_kimlik`  VARCHAR(40)    NOT NULL DEFAULT ''";
        $sat[] = '  `ilk_gorulme` DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP';
        $sat[] = '  `son_gorulme` DATETIME       NULL DEFAULT NULL';
        $sat[] = "  UNIQUE KEY `uq_{$k['onek']}_ref` (`sebo_ref`)";
        if ($k['bag'] !== null) $sat[] = "  KEY `idx_{$k['onek']}_bag` (`{$k['bag']}`)";
        if (isset($k['kolonlar']['tarih'])) $sat[] = "  KEY `idx_{$k['onek']}_tarih` (`tarih`, `sebo_ref`)";
        $o[$k['tablo']] = "CREATE TABLE IF NOT EXISTS `{$k['tablo']}` (\n" . implode(",\n", $sat)
            . "\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC";
    }
    return $o;
}

/** Kasa fişi aynası (KASAHAREKET): her kasa hareketi bir satır. */
function sebo_kasa_tablolar(): array
{
    return [
        'sebo_kasa_hareketleri' => "CREATE TABLE IF NOT EXISTS `sebo_kasa_hareketleri` (
  `id`               INT AUTO_INCREMENT PRIMARY KEY,
  `sebo_ref`         BIGINT         NOT NULL,
  `tarih`            DATE           NULL DEFAULT NULL,
  `belge_no`         BIGINT         NULL DEFAULT NULL,
  `belge_tipi`       VARCHAR(4)     NOT NULL DEFAULT '',
  `belge_ref`        BIGINT         NULL DEFAULT NULL,
  `kasa_ref`         BIGINT         NULL DEFAULT NULL,
  `kasa_adi`         VARCHAR(60)    NOT NULL DEFAULT '',
  `cari_ref`         BIGINT         NULL DEFAULT NULL,
  `hareket_tipi_ref` BIGINT         NULL DEFAULT NULL,
  `hareket_tipi_adi` VARCHAR(40)    NOT NULL DEFAULT '',
  `giren`            DECIMAL(18,4)  NULL DEFAULT NULL,
  `cikan`            DECIMAL(18,4)  NULL DEFAULT NULL,
  `virman_kasa_ref`  BIGINT         NULL DEFAULT NULL,
  `ters_ref`         BIGINT         NULL DEFAULT NULL,
  `ozel_kodu`        VARCHAR(20)    NOT NULL DEFAULT '',
  `aciklama`         VARCHAR(100)   NOT NULL DEFAULT '',
  `aciklama2`        VARCHAR(100)   NOT NULL DEFAULT '',
  `sube_ref`         BIGINT         NULL DEFAULT NULL,
  `etkisiz`          TINYINT(1)     NOT NULL DEFAULT 0,
  `user_name`        VARCHAR(20)    NOT NULL DEFAULT '',
  `user_act`         VARCHAR(20)    NOT NULL DEFAULT '',
  `user_time`        DATETIME       NULL DEFAULT NULL,
  `iptal`            TINYINT(1)     NOT NULL DEFAULT 0,
  `silindi`          TINYINT(1)     NOT NULL DEFAULT 0,
  `ozet_hash`        CHAR(40)       NOT NULL DEFAULT '',
  `tam_kimlik`       VARCHAR(40)    NOT NULL DEFAULT '',
  `ilk_gorulme`      DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `son_gorulme`      DATETIME       NULL DEFAULT NULL,
  `degisme`          DATETIME       NULL DEFAULT NULL,
  UNIQUE KEY `uq_sebokh_ref` (`sebo_ref`),
  KEY `idx_sebokh_tarih` (`tarih`, `sebo_ref`),
  KEY `idx_sebokh_kasa` (`kasa_ref`, `tarih`),
  KEY `idx_sebokh_cari` (`cari_ref`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC",
    ];
}

/** Cari hareketleri aynası (CARIHAREKET): her belgenin cari kaydı; ekstre ve bakiye buradan. */
function sebo_cari_hareket_tablolar(): array
{
    return [
        'sebo_cari_hareketleri' => "CREATE TABLE IF NOT EXISTS `sebo_cari_hareketleri` (
  `id`              INT AUTO_INCREMENT PRIMARY KEY,
  `sebo_ref`        BIGINT         NOT NULL,
  `belge_tipi`      VARCHAR(4)     NOT NULL DEFAULT '',
  `belge_ref`       BIGINT         NULL DEFAULT NULL,
  `satir_ref`       BIGINT         NULL DEFAULT NULL,
  `tarih`           DATE           NULL DEFAULT NULL,
  `cari_ref`        BIGINT         NULL DEFAULT NULL,
  `borc`            DECIMAL(18,4)  NULL DEFAULT NULL,
  `alacak`          DECIMAL(18,4)  NULL DEFAULT NULL,
  `aciklama`        VARCHAR(100)   NOT NULL DEFAULT '',
  `sistem_aciklama` VARCHAR(100)   NOT NULL DEFAULT '',
  `hareket_sinifi`  INT            NULL DEFAULT NULL,
  `sube_ref`        BIGINT         NULL DEFAULT NULL,
  `dov_ref`         BIGINT         NULL DEFAULT NULL,
  `dov_kodu`        VARCHAR(10)    NOT NULL DEFAULT '',
  `dov_kuru`        DECIMAL(14,4)  NULL DEFAULT NULL,
  `dov_borc`        DECIMAL(18,4)  NULL DEFAULT NULL,
  `dov_alacak`      DECIMAL(18,4)  NULL DEFAULT NULL,
  `ozet_hash`       CHAR(40)       NOT NULL DEFAULT '',
  `tam_kimlik`      VARCHAR(40)    NOT NULL DEFAULT '',
  `ilk_gorulme`     DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `son_gorulme`     DATETIME       NULL DEFAULT NULL,
  UNIQUE KEY `uq_sebochr_ref` (`sebo_ref`),
  KEY `idx_sebochr_cari` (`cari_ref`, `tarih`, `sebo_ref`),
  KEY `idx_sebochr_belge` (`belge_tipi`, `belge_ref`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC",
    ];
}

/** Verilen ayna tabloları kurulu mu (istek içinde önbellekli). */
function sebo_ayna_tablolari_hazir(PDO $pdo, array $tablolar): bool
{
    static $var = [];
    $k = spl_object_id($pdo) . ':' . implode(',', $tablolar);
    if (isset($var[$k])) return true;
    try {
        foreach ($tablolar as $t) $pdo->query("SELECT 1 FROM `$t` LIMIT 0");
        return $var[$k] = true;
    } catch (PDOException $e) {
        return false;
    }
}

function sebo_stok_giris_hazir(PDO $pdo): bool { return sebo_ayna_tablolari_hazir($pdo, array_keys(sebo_stok_giris_tablolar())); }
function sebo_kasa_hazir(PDO $pdo): bool { return sebo_ayna_tablolari_hazir($pdo, array_keys(sebo_kasa_tablolar())); }
function sebo_cari_hareket_hazir(PDO $pdo): bool { return sebo_ayna_tablolari_hazir($pdo, array_keys(sebo_cari_hareket_tablolar())); }
function sebo_satis_hazir(PDO $pdo): bool { return sebo_ayna_tablolari_hazir($pdo, array_keys(sebo_satis_tablolar())); }
function sebo_ek_ayna_hazir(PDO $pdo, string $modul): bool { return sebo_ayna_tablolari_hazir($pdo, array_keys(sebo_ek_ayna_tablolar($modul))); }

/** Alış faturası ayna tabloları var mı? (olumlu sonuç istek içi önbellekte.) */
function sebo_alis_hazir(PDO $pdo): bool
{
    static $var = [];
    $k = spl_object_id($pdo);
    if (isset($var[$k])) return true;
    try {
        foreach (array_keys(sebo_alis_tablolar()) as $t) $pdo->query("SELECT 1 FROM `$t` LIMIT 0");
        return $var[$k] = true;
    } catch (PDOException $e) {
        return false;
    }
}

/**
 * SEBO maliyet tanımları aynası (adım 2; docs/SEBO_MALIYET_COZUMLEME.md): ambalaj/palet reçeteleri (AMBALAJSTOK/PALETSTOK),
 * ortak maliyet tanımları (ORTAKMALIYETTANIM) ve stok kartlarının güncel maliyet fiyatı (STOKKART.MALIYET_REFERANSI +
 * SEBO yordamı MALIYETFIYATIGETIR, ajan salt okunur çağırır). Her gönderimde tablolar TAMAMEN yenilenir (küçük listeler).
 * Yalnız migrate.php › "SEBO Köprüsü" kartı. @return array<string,string>
 */
function sebo_maliyet_tablolar(): array
{
    return [
        'sebo_maliyet_receteleri' => "CREATE TABLE IF NOT EXISTS `sebo_maliyet_receteleri` (
  `id`              INT AUTO_INCREMENT PRIMARY KEY,
  `tur`             VARCHAR(10)    NOT NULL,
  `sebo_ref`        BIGINT         NOT NULL,
  `tanim_ref`       BIGINT         NOT NULL,
  `stok_ref`        BIGINT         NOT NULL,
  `miktar`          DECIMAL(16,4)  NOT NULL DEFAULT 0,
  `guncelleme`      DATETIME       NOT NULL,
  UNIQUE KEY `uq_sebomr_ref` (`tur`, `sebo_ref`),
  KEY `idx_sebomr_tanim` (`tur`, `tanim_ref`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC",

        'sebo_ortak_maliyet_tanimlari' => "CREATE TABLE IF NOT EXISTS `sebo_ortak_maliyet_tanimlari` (
  `id`              INT AUTO_INCREMENT PRIMARY KEY,
  `sebo_ref`        BIGINT         NOT NULL,
  `adi`             VARCHAR(100)   NOT NULL DEFAULT '',
  `stok_ref`        BIGINT         NULL DEFAULT NULL,
  `miktar_yeri`     SMALLINT       NULL DEFAULT NULL,
  `pasif`           TINYINT(1)     NOT NULL DEFAULT 0,
  `grup_kodu`       VARCHAR(40)    NOT NULL DEFAULT '',
  `yabanci_adi`     VARCHAR(100)   NOT NULL DEFAULT '',
  `guncelleme`      DATETIME       NOT NULL,
  UNIQUE KEY `uq_seboomt_ref` (`sebo_ref`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC",

        'sebo_maliyet_fiyatlari' => "CREATE TABLE IF NOT EXISTS `sebo_maliyet_fiyatlari` (
  `id`                INT AUTO_INCREMENT PRIMARY KEY,
  `stok_ref`          BIGINT         NOT NULL,
  `maliyet_referansi` SMALLINT       NULL DEFAULT NULL,
  `fiyat`             DECIMAL(18,4)  NULL DEFAULT NULL,
  `hesap_tarihi`      DATE           NOT NULL,
  `guncelleme`        DATETIME       NOT NULL,
  UNIQUE KEY `uq_sebomf_stok` (`stok_ref`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC",
    ];
}

/** Maliyet tanımları ayna tabloları var mı? (olumlu sonuç istek içi önbellekte.) */
function sebo_maliyet_hazir(PDO $pdo): bool
{
    static $var = [];
    $k = spl_object_id($pdo);
    if (isset($var[$k])) return true;
    try {
        foreach (array_keys(sebo_maliyet_tablolar()) as $t) $pdo->query("SELECT 1 FROM `$t` LIMIT 0");
        return $var[$k] = true;
    } catch (PDOException $e) {
        return false;
    }
}

/**
 * SEBO fatura hazırlama (adım 3; docs/SEBO_FATURA_HAZIRLAMA.md): SEBO araç yüklemesinden YEREL ihracat faturası taslağı + maliyet
 * (A ürün · B ambalaj · C palet · D ortak). Taslak SEBO'ya yazılmaz (gönderim adım 4, ayrı GO). Bir yüklemeye tek taslak.
 * Yalnız migrate.php › "SEBO Köprüsü" kartı. @return array<string,string>
 */
function sebo_hazirlik_tablolar(): array
{
    return [
        'sebo_fatura_taslaklari' => "CREATE TABLE IF NOT EXISTS `sebo_fatura_taslaklari` (
  `id`              INT AUTO_INCREMENT PRIMARY KEY,
  `yukleme_ref`     BIGINT         NOT NULL,
  `yukleme_hash`    CHAR(40)       NOT NULL DEFAULT '',
  `tarih`           DATE           NOT NULL,
  `cari_ref`        BIGINT         NULL DEFAULT NULL,
  `dov_ref`         BIGINT         NULL DEFAULT NULL,
  `dov_kodu`        VARCHAR(10)    NOT NULL DEFAULT '',
  `dov_kuru`        DECIMAL(14,4)  NULL DEFAULT NULL,
  `aciklama`        VARCHAR(160)   NOT NULL DEFAULT '',
  `palet`           DECIMAL(14,3)  NULL DEFAULT NULL,
  `adet`            DECIMAL(14,3)  NULL DEFAULT NULL,
  `safi`            DECIMAL(16,4)  NULL DEFAULT NULL,
  `fire`            DECIMAL(16,4)  NULL DEFAULT NULL,
  `net`             DECIMAL(16,4)  NULL DEFAULT NULL,
  `tutar`           DECIMAL(18,4)  NULL DEFAULT NULL,
  `maliyet_tutar`   DECIMAL(18,4)  NULL DEFAULT NULL,
  `durum`           VARCHAR(20)    NOT NULL DEFAULT 'taslak',
  `sebo_ref`        BIGINT         NULL DEFAULT NULL,
  `created_at`      DATETIME       NOT NULL,
  `created_by`      INT            NULL DEFAULT NULL,
  `updated_at`      DATETIME       NULL DEFAULT NULL,
  `updated_by`      INT            NULL DEFAULT NULL,
  UNIQUE KEY `uq_seboft_yukleme` (`yukleme_ref`),
  KEY `idx_seboft_tarih` (`tarih`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC",

        'sebo_fatura_taslak_satirlari' => "CREATE TABLE IF NOT EXISTS `sebo_fatura_taslak_satirlari` (
  `id`              INT AUTO_INCREMENT PRIMARY KEY,
  `taslak_id`       INT            NOT NULL,
  `satir_no`        INT            NOT NULL DEFAULT 0,
  `stok_ref`        BIGINT         NOT NULL,
  `ambalaj_ref`     BIGINT         NOT NULL DEFAULT 0,
  `palet`           DECIMAL(14,3)  NULL DEFAULT NULL,
  `adet`            DECIMAL(14,3)  NULL DEFAULT NULL,
  `darali`          DECIMAL(16,4)  NULL DEFAULT NULL,
  `dara`            DECIMAL(16,4)  NULL DEFAULT NULL,
  `safi`            DECIMAL(16,4)  NULL DEFAULT NULL,
  `fire`            DECIMAL(16,4)  NOT NULL DEFAULT 0,
  `net`             DECIMAL(16,4)  NULL DEFAULT NULL,
  `fiyat`           DECIMAL(18,4)  NULL DEFAULT NULL,
  `tutar`           DECIMAL(18,4)  NULL DEFAULT NULL,
  `fiyat_kaynak`    VARCHAR(10)    NOT NULL DEFAULT '',
  KEY `idx_seboftsat_taslak` (`taslak_id`, `satir_no`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC",

        'sebo_fatura_taslak_maliyetleri' => "CREATE TABLE IF NOT EXISTS `sebo_fatura_taslak_maliyetleri` (
  `id`               INT AUTO_INCREMENT PRIMARY KEY,
  `taslak_id`        INT            NOT NULL,
  `grubu`            CHAR(1)        NOT NULL,
  `sira`             INT            NOT NULL DEFAULT 0,
  `tanim_ref`        BIGINT         NOT NULL,
  `stok_ref`         BIGINT         NOT NULL,
  `urun_ref`         BIGINT         NOT NULL,
  `ortak_ref`        BIGINT         NULL DEFAULT NULL,
  `miktar_yeri`      SMALLINT       NULL DEFAULT NULL,
  `miktar`           DECIMAL(18,4)  NOT NULL DEFAULT 0,
  `fiyat`            DECIMAL(18,4)  NOT NULL DEFAULT 0,
  `tutar`            DECIMAL(18,4)  NOT NULL DEFAULT 0,
  `hesaplanan_fiyat` DECIMAL(18,4)  NULL DEFAULT NULL,
  `fiyat_kaynak`     VARCHAR(10)    NOT NULL DEFAULT '',
  KEY `idx_seboftmal_taslak` (`taslak_id`, `grubu`, `sira`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC",
    ];
}

/** Fatura hazırlama taslak tabloları var mı? (olumlu sonuç istek içi önbellekte.) */
function sebo_hazirlik_hazir(PDO $pdo): bool
{
    static $var = [];
    $k = spl_object_id($pdo);
    if (isset($var[$k])) return true;
    try {
        foreach (array_keys(sebo_hazirlik_tablolar()) as $t) $pdo->query("SELECT 1 FROM `$t` LIMIT 0");
        return $var[$k] = true;
    } catch (PDOException $e) {
        return false;
    }
}

/**
 * v738: Fatura taslağı ek alanları (sebo_yukleme_ek deseni; ana tabloya ALTER atmamak için ayrı tablo, FK yok).
 * Sahip 26.12.2026 GO'su: Fatura No, GÇB No, Takip No, Gönderici, Avans, Teslim kodu, Teslim yeri, Çıkış yeri.
 * sebo_hazirlik_tablolar() içine KONMAZ (tablo yokken ekran kapanmasın). @return array<string,string>
 */
function sebo_taslak_ek_tablolar(): array
{
    return [
        'sebo_fatura_taslak_ek' => "CREATE TABLE IF NOT EXISTS `sebo_fatura_taslak_ek` (
  `taslak_id`       INT            NOT NULL PRIMARY KEY,
  `fatura_no`       BIGINT         NULL DEFAULT NULL,
  `gcb_no`          VARCHAR(20)    NOT NULL DEFAULT '',
  `takip_no`        VARCHAR(20)    NOT NULL DEFAULT '',
  `gonderici`       VARCHAR(80)    NOT NULL DEFAULT '',
  `avans`           DECIMAL(18,4)  NULL DEFAULT NULL,
  `teslim_kodu`     VARCHAR(10)    NOT NULL DEFAULT '',
  `teslim_yeri`     VARCHAR(60)    NOT NULL DEFAULT '',
  `cikis_yeri`      VARCHAR(60)    NOT NULL DEFAULT '',
  `updated_at`      DATETIME       NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC",
    ];
}

/** Fatura taslağı ek alan tablosu (sebo_fatura_taslak_ek) var mı? Önbelleksiz (göç kartı sonrası hemen görünsün). */
function sebo_taslak_ek_hazir(PDO $pdo): bool
{
    try {
        $pdo->query('SELECT 1 FROM `sebo_fatura_taslak_ek` LIMIT 0');
        return true;
    } catch (PDOException $e) {
        return false;
    }
}

/**
 * v743: Fatura taslağının SEBO formunda bulunup taslakta olmayan alanları: KDV %, Gönderim şekli, Masraf, Notlar.
 * sebo_fatura_taslak_ek canlıda kurulu olduğu için ona ALTER atılmaz, ayrı tablo. kdv_orani NULL = kayıt yok → 0 sayılır.
 * @return array<string,string>
 */
function sebo_taslak_ek2_tablolar(): array
{
    return [
        'sebo_fatura_taslak_ek2' => "CREATE TABLE IF NOT EXISTS `sebo_fatura_taslak_ek2` (
  `taslak_id`       INT            NOT NULL PRIMARY KEY,
  `kdv_orani`       DECIMAL(7,3)   NULL DEFAULT NULL,
  `gonderim_sekli`  INT            NULL DEFAULT NULL,
  `masraf_tutar`    DECIMAL(18,4)  NULL DEFAULT NULL,
  `notlar`          TEXT           NULL,
  `updated_at`      DATETIME       NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC",
    ];
}

/** Fatura taslağı ikinci ek alan tablosu (sebo_fatura_taslak_ek2) var mı? Önbelleksiz. */
function sebo_taslak_ek2_hazir(PDO $pdo): bool
{
    try {
        $pdo->query('SELECT 1 FROM `sebo_fatura_taslak_ek2` LIMIT 0');
        return true;
    } catch (PDOException $e) {
        return false;
    }
}

/**
 * v752: Alış Faturaları'nda (v754: Satış Faturaları'nda, sonra Sevk İrsaliyeleri'nde de, ayrı tablolarda) eklenen / düzeltilen / silinen faturalar (config/fatura_alis_kayit.php). Yalnız bizdedir, karşıya gitmez.
 * sebo_ref dolu = köprüden okunan faturanın bizdeki düzeltmesi (ayna satırı değişmez); belge_id dolu = bizim belgenin fatura_belgeler'de yeri olmayan alanları.
 */
function fatura_alis_kayit_tablolar(): array
{
    $o = [
        'fatura_alis_kayitlari' => "CREATE TABLE IF NOT EXISTS `fatura_alis_kayitlari` (
  `id`              INT AUTO_INCREMENT PRIMARY KEY,
  `belge_id`        INT            NULL DEFAULT NULL,
  `sebo_ref`        BIGINT         NULL DEFAULT NULL,
  `onceki_id`       INT            NULL DEFAULT NULL,
  `durum`           VARCHAR(12)    NOT NULL DEFAULT 'eklendi',
  `icerik`          MEDIUMTEXT     NOT NULL,
  `ayna_ozet`       VARCHAR(40)    NOT NULL DEFAULT '',
  `surum`           INT            NOT NULL DEFAULT 1,
  `created_by`      INT            NOT NULL DEFAULT 0,
  `created_at`      DATETIME       NULL DEFAULT NULL,
  `updated_by`      INT            NOT NULL DEFAULT 0,
  `updated_at`      DATETIME       NULL DEFAULT NULL,
  UNIQUE KEY `uq_fak_belge` (`belge_id`),
  UNIQUE KEY `uq_fak_ref` (`sebo_ref`),
  KEY `idx_fak_onceki` (`onceki_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC",
    ];
    // v754: Satış Faturaları'nın aynı kolonlu tablosu
    $o['fatura_satis_kayitlari'] = str_replace(['`fatura_alis_kayitlari`', '_fak_'], ['`fatura_satis_kayitlari`', '_fsk_'], $o['fatura_alis_kayitlari']);
    // Sevk İrsaliyeleri'nin aynı kolonlu tablosu (sebo_ref hep boştur: irsaliyenin aynası yoktur)
    $o['fatura_irsaliye_kayitlari'] = str_replace(['`fatura_alis_kayitlari`', '_fak_'], ['`fatura_irsaliye_kayitlari`', '_fik_'], $o['fatura_alis_kayitlari']);
    return $o;
}

/** fatura_alis_kayitlari (ya da $tablo) var mı? Önbelleksiz. */
function fatura_alis_kayit_hazir(PDO $pdo, string $tablo = 'fatura_alis_kayitlari'): bool
{
    try {
        $pdo->query("SELECT 1 FROM `$tablo` LIMIT 0");
        return true;
    } catch (PDOException $e) {
        return false;
    }
}

/**
 * v747: Bir fatura taslağının kapsadığı araç yüklemeleri (sahip GO 27.12.2026: tek yeni tablo). Taslağın TÜM yüklemeleri
 * (sebo_fatura_taslaklari.yukleme_ref'teki ilki dahil) yazılır; satırın yüklemesi satir_no aralığından bulunur
 * (satır tablosuna ALTER yok). Tablo yokken ekran tek yüklemeyle eskisi gibi çalışır. @return array<string,string>
 */
function sebo_taslak_yukleme_tablolar(): array
{
    return [
        'sebo_fatura_taslak_yuklemeleri' => "CREATE TABLE IF NOT EXISTS `sebo_fatura_taslak_yuklemeleri` (
  `yukleme_ref`     BIGINT         NOT NULL PRIMARY KEY,
  `taslak_id`       INT            NOT NULL,
  `sira`            INT            NOT NULL DEFAULT 0,
  `yukleme_hash`    VARCHAR(40)    NOT NULL DEFAULT '',
  `ilk_satir`       INT            NOT NULL DEFAULT 0,
  `son_satir`       INT            NOT NULL DEFAULT 0,
  `updated_at`      DATETIME       NULL DEFAULT NULL,
  KEY `idx_sebo_tsl_yuk_taslak` (`taslak_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC",
    ];
}

/** Taslak yüklemeleri tablosu (sebo_fatura_taslak_yuklemeleri) var mı? Önbelleksiz. */
function sebo_taslak_yukleme_hazir(PDO $pdo): bool
{
    try {
        $pdo->query('SELECT 1 FROM `sebo_fatura_taslak_yuklemeleri` LIMIT 0');
        return true;
    } catch (PDOException $e) {
        return false;
    }
}

/** Faz 3: SEBO'ya gönderim taslak + ayar tabloları (yalnız migrate.php › "SEBO Köprüsü" kartı). @return array<string,string> */
function sebo_gonderim_tablolar(): array
{
    return [
        'sebo_gonderim_fisleri' => "CREATE TABLE IF NOT EXISTS `sebo_gonderim_fisleri` (
  `id`               INT AUTO_INCREMENT PRIMARY KEY,
  `tarih`            DATE           NOT NULL,
  `parti_no`         VARCHAR(20)    NOT NULL DEFAULT '',
  `cari_id`          INT            NULL DEFAULT NULL,
  `palet_id`         INT            NULL DEFAULT NULL,
  `plt_dara`         DECIMAL(12,4)  NULL DEFAULT NULL,
  `sube_id`          INT            NULL DEFAULT NULL,
  `aciklama`         VARCHAR(80)    NOT NULL DEFAULT '',
  `aciklama2`        VARCHAR(80)    NOT NULL DEFAULT '',
  `durum`            VARCHAR(20)    NOT NULL DEFAULT 'yerel_taslak',
  `gonderim_no`      INT            NOT NULL DEFAULT 0,
  `son_is_id`        BIGINT         NULL DEFAULT NULL,
  `gonderim_yuku`    TEXT           NULL,
  `sebo_ref`         BIGINT         NULL DEFAULT NULL,
  `sebo_belge_no`    BIGINT         NULL DEFAULT NULL,
  `son_mesaj`        VARCHAR(400)   NULL DEFAULT NULL,
  `gonderen_id`      INT            NULL DEFAULT NULL,
  `gonderim_zamani`  DATETIME       NULL DEFAULT NULL,
  `esitlenme_zamani` DATETIME       NULL DEFAULT NULL,
  `created_at`       DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `created_by`       INT            NULL DEFAULT NULL,
  `updated_at`       DATETIME       NULL DEFAULT NULL,
  `updated_by`       INT            NULL DEFAULT NULL,
  KEY `idx_sebogf_durum` (`durum`, `tarih`),
  KEY `idx_sebogf_ref` (`sebo_ref`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC",

        'sebo_gonderim_satirlari' => "CREATE TABLE IF NOT EXISTS `sebo_gonderim_satirlari` (
  `id`            INT AUTO_INCREMENT PRIMARY KEY,
  `fis_id`        INT            NOT NULL,
  `sira`          INT            NOT NULL DEFAULT 0,
  `mustahsil_id`  INT            NULL DEFAULT NULL,
  `stok_id`       INT            NULL DEFAULT NULL,
  `ambalaj_id`    INT            NULL DEFAULT NULL,
  `amb_dara`      DECIMAL(10,2)  NULL DEFAULT NULL,
  `adet`          INT            NULL DEFAULT NULL,
  `darali`        DECIMAL(12,4)  NULL DEFAULT NULL,
  `dara`          DECIMAL(12,4)  NULL DEFAULT NULL,
  `safi`          DECIMAL(12,4)  NULL DEFAULT NULL,
  KEY `idx_sebogs_fis` (`fis_id`, `sira`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC",

        'sebo_gonderim_ayar' => "CREATE TABLE IF NOT EXISTS `sebo_gonderim_ayar` (
  `anahtar`     VARCHAR(40)    NOT NULL PRIMARY KEY,
  `deger`       VARCHAR(255)   NOT NULL DEFAULT '',
  `updated_at`  DATETIME       NULL DEFAULT NULL,
  `updated_by`  INT            NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC",
    ];
}

/**
 * Kayıt düzeltme (v701): SEBO'da VAR OLAN kaydın siteden düzeltilmesi. Bir satır = bir kaydetme; yük yalnız değişen alanları
 * (eski → yeni) taşır. hedef_ref = düzeltilen SEBO kaydı; sebo_ref / sebo_belge_no kuyruğun rezerv alanlarıdır. @return array<string,string>
 */
function sebo_duzeltme_tablolar(): array
{
    return [
        'sebo_duzeltmeler' => "CREATE TABLE IF NOT EXISTS `sebo_duzeltmeler` (
  `id`               INT AUTO_INCREMENT PRIMARY KEY,
  `modul`            VARCHAR(30)    NOT NULL,
  `hedef_ref`        BIGINT         NOT NULL,
  `durum`            VARCHAR(20)    NOT NULL DEFAULT 'gonderim_bekliyor',
  `gonderim_no`      INT            NOT NULL DEFAULT 0,
  `son_is_id`        BIGINT         NULL DEFAULT NULL,
  `gonderim_yuku`    MEDIUMTEXT     NULL,
  `sebo_ref`         BIGINT         NULL DEFAULT NULL,
  `sebo_belge_no`    BIGINT         NULL DEFAULT NULL,
  `son_mesaj`        VARCHAR(400)   NULL DEFAULT NULL,
  `gonderen_id`      INT            NULL DEFAULT NULL,
  `gonderim_zamani`  DATETIME       NULL DEFAULT NULL,
  `esitlenme_zamani` DATETIME       NULL DEFAULT NULL,
  `created_at`       DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY `idx_sebodz_hedef` (`modul`, `hedef_ref`, `id`),
  KEY `idx_sebodz_durum` (`durum`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC",
    ];
}

/** Düzeltme tablosu var mı? (yalnız "var" sonucu önbelleklenir) */
function sebo_duzeltme_hazir(PDO $pdo): bool
{
    static $var = [];
    $k = spl_object_id($pdo);
    if (isset($var[$k])) return true;
    try {
        $pdo->query('SELECT 1 FROM `sebo_duzeltmeler` LIMIT 0');
        return $var[$k] = true;
    } catch (PDOException $e) {
        return false;
    }
}

/**
 * Araç yükleme gönderimi: yerel taslak (bizim kartlar) + seçilen SEBO palet fişleri (yalnız migrate.php › "SEBO Köprüsü" kartı).
 * Satırlar SEBO palet fişi REF'idir; değerler gönderimde SEBO aynasından türetilir (elle kg girilmez). @return array<string,string>
 */
function sebo_yukleme_gonderim_tablolar(): array
{
    return [
        'sebo_yukleme_gonderimleri' => "CREATE TABLE IF NOT EXISTS `sebo_yukleme_gonderimleri` (
  `id`               INT AUTO_INCREMENT PRIMARY KEY,
  `tarih`            DATE           NOT NULL,
  `parti_no`         VARCHAR(15)    NOT NULL DEFAULT '',
  `cari_id`          INT            NULL DEFAULT NULL,
  `nakliyatci_id`    INT            NULL DEFAULT NULL,
  `plaka`            VARCHAR(20)    NOT NULL DEFAULT '',
  `dorse`            VARCHAR(20)    NOT NULL DEFAULT '',
  `sofor`            VARCHAR(20)    NOT NULL DEFAULT '',
  `aciklama`         VARCHAR(100)   NOT NULL DEFAULT '',
  `aciklama2`        VARCHAR(100)   NOT NULL DEFAULT '',
  `depo_id`          INT            NULL DEFAULT NULL,
  `sube_id`          INT            NULL DEFAULT NULL,
  `durum`            VARCHAR(20)    NOT NULL DEFAULT 'yerel_taslak',
  `gonderim_no`      INT            NOT NULL DEFAULT 0,
  `son_is_id`        BIGINT         NULL DEFAULT NULL,
  `gonderim_yuku`    TEXT           NULL,
  `sebo_ref`         BIGINT         NULL DEFAULT NULL,
  `sebo_belge_no`    BIGINT         NULL DEFAULT NULL,
  `son_mesaj`        VARCHAR(400)   NULL DEFAULT NULL,
  `gonderen_id`      INT            NULL DEFAULT NULL,
  `gonderim_zamani`  DATETIME       NULL DEFAULT NULL,
  `esitlenme_zamani` DATETIME       NULL DEFAULT NULL,
  `created_at`       DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `created_by`       INT            NULL DEFAULT NULL,
  `updated_at`       DATETIME       NULL DEFAULT NULL,
  `updated_by`       INT            NULL DEFAULT NULL,
  KEY `idx_seboyg_durum` (`durum`, `tarih`),
  KEY `idx_seboyg_ref` (`sebo_ref`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC",

        'sebo_yukleme_gonderim_paletleri' => "CREATE TABLE IF NOT EXISTS `sebo_yukleme_gonderim_paletleri` (
  `id`             INT AUTO_INCREMENT PRIMARY KEY,
  `gonderim_id`    INT            NOT NULL,
  `sira`           INT            NOT NULL DEFAULT 0,
  `paletfisi_ref`  BIGINT         NOT NULL,
  KEY `idx_seboygp_gonderim` (`gonderim_id`, `sira`),
  KEY `idx_seboygp_palet` (`paletfisi_ref`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC",
    ];
}

/** Araç yükleme gönderim tabloları var mı? (olumlu sonuç istek içi önbellekte.) */
function sebo_yukleme_gonderim_hazir(PDO $pdo): bool
{
    static $var = [];
    $k = spl_object_id($pdo);
    if (isset($var[$k])) return true;
    try {
        foreach (array_keys(sebo_yukleme_gonderim_tablolar()) as $t) $pdo->query("SELECT 1 FROM `$t` LIMIT 0");
        return $var[$k] = true;
    } catch (PDOException $e) {
        return false;
    }
}

/** Faz 4: fark raporu açıklamaları (yalnız migrate.php › "SEBO Köprüsü" kartı). Açıklama, farkın İMZASINA bağlıdır: fark değişirse açıklama düşer. @return array<string,string> */
function sebo_izleme_tablolar(): array
{
    return [
        'sebo_izleme_aciklama' => "CREATE TABLE IF NOT EXISTS `sebo_izleme_aciklama` (
  `id`          INT AUTO_INCREMENT PRIMARY KEY,
  `fis_id`      INT            NOT NULL,
  `imza`        CHAR(40)       NOT NULL,
  `aciklama`    VARCHAR(400)   NOT NULL DEFAULT '',
  `created_at`  DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `created_by`  INT            NULL DEFAULT NULL,
  `updated_at`  DATETIME       NULL DEFAULT NULL,
  `updated_by`  INT            NULL DEFAULT NULL,
  UNIQUE KEY `uq_seboia_imza` (`fis_id`, `imza`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC",
    ];
}

/** Faz 4 açıklama tablosu var mı? (olumlu sonuç istek içi önbellekte.) */
function sebo_izleme_hazir(PDO $pdo): bool
{
    static $var = [];
    $k = spl_object_id($pdo);
    if (isset($var[$k])) return true;
    try {
        foreach (array_keys(sebo_izleme_tablolar()) as $t) $pdo->query("SELECT 1 FROM `$t` LIMIT 0");
        return $var[$k] = true;
    } catch (PDOException $e) {
        return false;
    }
}

/** Faz 3 gönderim tabloları (+ Faz 1 kuyruğu) var mı? (Faz 1/2'den ayrı; olumlu sonuç istek içi önbellekte.) */
function sebo_gonderim_hazir(PDO $pdo): bool
{
    static $var = [];
    $k = spl_object_id($pdo);
    if (isset($var[$k])) return true;
    try {
        foreach ([...array_keys(sebo_gonderim_tablolar()), 'sebo_sync_jobs'] as $t) $pdo->query("SELECT 1 FROM `$t` LIMIT 0");
        return $var[$k] = true;
    } catch (PDOException $e) {
        return false;
    }
}

/** Araç yükleme ayna tabloları var mı? (Faz 1/2'den ayrı; olumlu sonuç istek içi önbellekte.) */
function sebo_yukleme_hazir(PDO $pdo): bool
{
    static $var = [];
    $k = spl_object_id($pdo);
    if (isset($var[$k])) return true;
    try {
        foreach (array_keys(sebo_yukleme_tablolar()) as $t) $pdo->query("SELECT 1 FROM `$t` LIMIT 0");
        return $var[$k] = true;
    } catch (PDOException $e) {
        return false;
    }
}

/** Araç yükleme ek alan tablosu (sebo_yukleme_ek) var mı? Önbelleksiz (istek başına bir-iki ucuz sorgu; göç kartı sonrası hemen görünsün). */
function sebo_yukleme_ek_hazir(PDO $pdo): bool
{
    try {
        $pdo->query('SELECT 1 FROM `sebo_yukleme_ek` LIMIT 0');
        return true;
    } catch (PDOException $e) {
        return false;
    }
}

/** v694: GİB işaret tablosu (sebo_fatura_gib) var mı? Önbelleksiz (göç kartı sonrası hemen görünsün). */
function sebo_fatura_gib_hazir(PDO $pdo): bool
{
    try {
        $pdo->query('SELECT 1 FROM `sebo_fatura_gib` LIMIT 0');
        return true;
    } catch (PDOException $e) {
        return false;
    }
}

/** Faz 2 ayna tabloları var mı? (Faz 1'den ayrı; olumlu sonuç istek içi önbellekte.) */
function sebo_palet_hazir(PDO $pdo): bool
{
    static $var = [];
    $k = spl_object_id($pdo);
    if (isset($var[$k])) return true;
    try {
        foreach (array_keys(sebo_palet_tablolar()) as $t) $pdo->query("SELECT 1 FROM `$t` LIMIT 0");
        return $var[$k] = true;
    } catch (PDOException $e) {
        return false;
    }
}

/** Beş tablo da var mı? İstek içi önbellek (yalnız olumlu sonuç; PDO başına). */
function sebo_kopru_hazir(PDO $pdo): bool
{
    static $var = [];
    $k = spl_object_id($pdo);
    if (isset($var[$k])) return true;
    try {
        foreach (array_keys(sebo_kopru_tablolar()) as $t) $pdo->query("SELECT 1 FROM `$t` LIMIT 0");
        return $var[$k] = true;
    } catch (PDOException $e) {
        return false;
    }
}

/**
 * Yalnız CREATE TABLE IF NOT EXISTS + alış faturası aynasının eksik kolonları (sebo_alis_ek_migrate; veri silinmez) (Faz 1 + 2 + 3 + 4 + araç yükleme aynası + araç yükleme gönderimi + ihracat faturası aynası + maliyet tanımları aynası + fatura hazırlama + alış faturası aynası tabloları) + sebo_kopru tek satırı (id=1, "dur" — ajan yönetici çalıştırana dek okumaz).
 * Yalnız migrate.php kartından çağrılır. TEST KANCASI: $GLOBALS['_sebo_ddl_calistir'] = fn(PDO,string $ad,string $ddl): void.
 * @return list<array{tablo:string,durum:string,mesaj:string}>
 */
function sebo_kopru_migrate(PDO $pdo): array
{
    $rapor = [];
    $kanca = $GLOBALS['_sebo_ddl_calistir'] ?? null;   // YALNIZ TEST KANCASI
    foreach (sebo_kopru_tablolar() + sebo_palet_tablolar() + sebo_gonderim_tablolar() + sebo_izleme_tablolar() + sebo_yukleme_tablolar() + sebo_yukleme_ek_tablolar() + sebo_yukleme_gonderim_tablolar() + sebo_duzeltme_tablolar() + sebo_fatura_tablolar() + sebo_fatura_ek_tablolar() + sebo_fatura_gib_tablolar() + sebo_maliyet_tablolar() + sebo_hazirlik_tablolar() + sebo_taslak_ek_tablolar() + sebo_taslak_ek2_tablolar() + sebo_taslak_yukleme_tablolar() + fatura_alis_kayit_tablolar() + sebo_alis_tablolar() + sebo_stok_giris_tablolar() + sebo_kasa_tablolar() + sebo_cari_hareket_tablolar() + sebo_satis_tablolar() + sebo_ek_ayna_tablolar() as $ad => $ddl) {
        $var = false;
        try { $pdo->query("SELECT 1 FROM `$ad` LIMIT 0"); $var = true; } catch (PDOException $e) { $var = false; }
        if ($var) { $rapor[] = ['tablo' => $ad, 'durum' => 'var', 'mesaj' => 'Tablo zaten mevcut.']; continue; }
        try {
            if (is_callable($kanca)) $kanca($pdo, $ad, $ddl); else $pdo->exec($ddl);
            $rapor[] = ['tablo' => $ad, 'durum' => 'olusturuldu', 'mesaj' => 'Tablo oluşturuldu.'];
        } catch (PDOException $e) {
            error_log('[sebo_kopru_migrate] ' . $ad . ': ' . $e->getMessage());
            $rapor[] = ['tablo' => $ad, 'durum' => 'hata', 'mesaj' => 'Tablo oluşturulamadı (ayrıntı sunucu günlüğünde).'];
        }
    }
    $rapor = array_merge($rapor, sebo_alis_ek_migrate($pdo));
    try {
        $say = (int)$pdo->query('SELECT COUNT(*) FROM sebo_kopru WHERE id = 1')->fetchColumn();
        if ($say === 0) {
            $pdo->prepare("INSERT INTO sebo_kopru (id, durum_istek, tam_iste, son_sayac) VALUES (1, 'dur', 1, 0)")->execute();
            $rapor[] = ['tablo' => 'sebo_kopru', 'durum' => 'tohum', 'mesaj' => 'Köprü durum satırı eklendi (ajan DURDURULMUŞ başlar).'];
        }
    } catch (PDOException $e) {
        error_log('[sebo_kopru_migrate] tohum: ' . $e->getMessage());
    }
    return $rapor;
}
