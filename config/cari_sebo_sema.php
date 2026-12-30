<?php
// =========================================================
// config/cari_sebo_sema.php — Cari Kayıt Kartları SEBO ek şeması (v781; include-only)
//
// 2 yeni tablo (YALNIZ migrate.php › "Cari Kartları — SEBO Ek Alanları" kartından kurulur; ALTER ve FK YOK):
//   cari_kart_sebo_ek — cari_kartlar'da bulunmayan SEBO CARIKART alanları (REF/ID + metin birlikte).
//   cari_bahce_sera   — SEBO BAHCESERA (üretici bahçe/sera tanımları; 1'e çok).
// Ayrıca cari_tanimlar'a eksik 3 SEBO tipi (uye, banka, yardimci_hesap) tohumlanır; mevcut 8 tipimize dokunulmaz.
//
// Kurallar:
//  • Tablolar kurulmadan sayfa hatasız açılır (cari_sebo_ek_hazir() false → yeni kutular gizli).
//  • cari_edonusum ve cari_kredi_limitleri tablolarına KENDİLİĞİNDEN yazmaz; mevcut hesapları değiştirmez.
//  • Bilinmeyen / girilmeyen alanlar NULL kalır (0 uydurulmaz).
//  • Yeni kart varsayılanları config/sebo_firebird_yazici.php (kart_cari_ekle) ile aynıdır.
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

/** SEBO'da olup mevcut 8 sistem tipimizde bulunmayan 3 ek cari tipi: kod => [ad, sira]. */
function cari_sebo_ek_tipler(): array
{
    return [
        'uye'            => ['ÜYE', 90],
        'banka'          => ['BANKA', 100],
        'yardimci_hesap' => ['YARDIMCI HESAPLAR', 110],
    ];
}

/** @return array<string,string> tablo => CREATE TABLE IF NOT EXISTS (MySQL + SQLite uyumlu) */
function cari_sebo_ek_tablolar(): array
{
    return [
        'cari_kart_sebo_ek' => "CREATE TABLE IF NOT EXISTS `cari_kart_sebo_ek` (
  `cari_id`               INT           NOT NULL PRIMARY KEY,
  `kisa_kod`              INT           NULL DEFAULT NULL,
  `muh_kodu`              VARCHAR(40)   NULL DEFAULT NULL,
  `muh_adi`               VARCHAR(120)  NULL DEFAULT NULL,
  `sebo_mh_ref`           INT           NULL DEFAULT NULL,
  `adi_soyadi`            VARCHAR(60)   NULL DEFAULT NULL,
  `fatura_tipi`           TINYINT       NULL DEFAULT NULL,
  `irsaliye_tipi`         TINYINT       NULL DEFAULT NULL,
  `ozel_kod1`             VARCHAR(30)   NULL DEFAULT NULL,
  `ozel_kod2`             VARCHAR(30)   NULL DEFAULT NULL,
  `adres2`                VARCHAR(200)  NULL DEFAULT NULL,
  `sebo_il_id`            INT           NULL DEFAULT NULL,
  `ilce`                  VARCHAR(60)   NULL DEFAULT NULL,
  `sebo_ilce_id`          INT           NULL DEFAULT NULL,
  `belde`                 VARCHAR(60)   NULL DEFAULT NULL,
  `sebo_belde_id`         INT           NULL DEFAULT NULL,
  `tel1`                  VARCHAR(30)   NULL DEFAULT NULL,
  `tel2`                  VARCHAR(30)   NULL DEFAULT NULL,
  `whatsapp_tel`          VARCHAR(30)   NULL DEFAULT NULL,
  `posta_kodu`            VARCHAR(10)   NULL DEFAULT NULL,
  `sebo_doviz_ref`        INT           NULL DEFAULT NULL,
  `gizli_ekstre`          TINYINT(1)    NULL DEFAULT NULL,
  `kilitli`               TINYINT(1)    NULL DEFAULT NULL,
  `mutabakat`             TINYINT(1)    NULL DEFAULT NULL,
  `urun_son_fiyat`        TINYINT(1)    NULL DEFAULT NULL,
  `odeme_sekli`           TINYINT       NULL DEFAULT NULL,
  `stok_artikel`          TINYINT       NULL DEFAULT NULL,
  `satis_fiyati`          TINYINT       NULL DEFAULT NULL,
  `aciklama`              VARCHAR(200)  NULL DEFAULT NULL,
  `efatura_etiket`        VARCHAR(160)  NULL DEFAULT NULL,
  `efatura_onek`          VARCHAR(10)   NULL DEFAULT NULL,
  `eirsaliye_etiket`      VARCHAR(160)  NULL DEFAULT NULL,
  `eirsaliye_onek`        VARCHAR(10)   NULL DEFAULT NULL,
  `faks`                  VARCHAR(30)   NULL DEFAULT NULL,
  `ilgili`                VARCHAR(60)   NULL DEFAULT NULL,
  `kefili`                VARCHAR(60)   NULL DEFAULT NULL,
  `gln`                   VARCHAR(20)   NULL DEFAULT NULL,
  `iskonto_orani`         DECIMAL(7,2)  NULL DEFAULT NULL,
  `kesinti_orani`         DECIMAL(7,2)  NULL DEFAULT NULL,
  `kar_orani`             DECIMAL(7,2)  NULL DEFAULT NULL,
  `sebo_risk_limiti`      DECIMAL(16,4) NULL DEFAULT NULL,
  `vergi_tipi`            TINYINT       NULL DEFAULT NULL,
  `rusum_kesintisi_yok`   TINYINT(1)    NULL DEFAULT NULL,
  `hks_stok_yasi`         INT           NULL DEFAULT NULL,
  `tedarikci_kodu`        VARCHAR(40)   NULL DEFAULT NULL,
  `plasiyer_adi`          VARCHAR(80)   NULL DEFAULT NULL,
  `sebo_plasiyer_ref`     INT           NULL DEFAULT NULL,
  `e_profil`              VARCHAR(40)   NULL DEFAULT NULL,
  `sebo_e_profil_ref`     INT           NULL DEFAULT NULL,
  `e_belge_tipi`          VARCHAR(40)   NULL DEFAULT NULL,
  `sebo_e_belge_tipi_ref` INT           NULL DEFAULT NULL,
  `kamu_harcama_vkn`      VARCHAR(15)   NULL DEFAULT NULL,
  `komisyon_orani`        DECIMAL(7,2)  NULL DEFAULT NULL,
  `fis_komisyon_orani`    DECIMAL(7,2)  NULL DEFAULT NULL,
  `diger_kesinti1`        DECIMAL(7,2)  NULL DEFAULT NULL,
  `diger_kesinti2`        DECIMAL(7,2)  NULL DEFAULT NULL,
  `stopaj_kesintisi_yok`  TINYINT(1)    NULL DEFAULT NULL,
  `satis_tipi`            TINYINT       NULL DEFAULT NULL,
  `bagkur_kesintisi_var`  TINYINT(1)    NULL DEFAULT NULL,
  `belge_sekli`           TINYINT       NULL DEFAULT NULL,
  `hissedar_cari_id`      INT           NULL DEFAULT NULL,
  `sebo_hisse_cari_ref`   INT           NULL DEFAULT NULL,
  `hisse_pay`             SMALLINT      NULL DEFAULT NULL,
  `hisse_payda`           SMALLINT      NULL DEFAULT NULL,
  `uyari`                 VARCHAR(120)  NULL DEFAULT NULL,
  `ozel_grup1`            TEXT          NULL,
  `ozel_grup2`            TEXT          NULL,
  `sebo_ulke_ref`         INT           NULL DEFAULT NULL,
  `ihr_vat_id`            VARCHAR(50)   NULL DEFAULT NULL,
  `ihr_sehir`             VARCHAR(60)   NULL DEFAULT NULL,
  `ihr_ilce`              VARCHAR(60)   NULL DEFAULT NULL,
  `ihr_para_birimi`       VARCHAR(5)    NULL DEFAULT NULL,
  `sinif_adi`             VARCHAR(60)   NULL DEFAULT NULL,
  `sebo_sinif_ref`        INT           NULL DEFAULT NULL,
  `sube_adi`              VARCHAR(60)   NULL DEFAULT NULL,
  `sebo_sube_ref`         INT           NULL DEFAULT NULL,
  `sebo_son_islem`        VARCHAR(20)   NULL DEFAULT NULL,
  `sebo_son_kullanici`    VARCHAR(30)   NULL DEFAULT NULL,
  `sebo_son_zaman`        DATETIME      NULL DEFAULT NULL,
  `updated_at`            DATETIME      NULL DEFAULT NULL,
  `updated_by`            INT           NULL DEFAULT NULL,
  KEY `idx_cse_kisakod` (`kisa_kod`),
  KEY `idx_cse_ozel` (`ozel_kod1`, `ozel_kod2`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC",

        'cari_bahce_sera' => "CREATE TABLE IF NOT EXISTS `cari_bahce_sera` (
  `id`         INT AUTO_INCREMENT PRIMARY KEY,
  `cari_id`    INT           NOT NULL,
  `adi`        VARCHAR(120)  NOT NULL DEFAULT '',
  `aciklama`   VARCHAR(255)  NULL DEFAULT NULL,
  `adet`       INT           NULL DEFAULT NULL,
  `kilo`       DECIMAL(15,2) NULL DEFAULT NULL,
  `fiyat`      DECIMAL(15,4) NULL DEFAULT NULL,
  `tutar`      DECIMAL(16,4) NULL DEFAULT NULL,
  `tarih`      DATE          NULL DEFAULT NULL,
  `sebo_ref`   INT           NULL DEFAULT NULL,
  `created_at` DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY `idx_cbs_cari` (`cari_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC",
    ];
}

/** İki SEBO ek tablosu da var mı? (yalnız olumlu sonuç önbelleğe alınır) */
function cari_sebo_ek_hazir(PDO $pdo): bool
{
    static $var = [];
    $k = spl_object_id($pdo);
    if (isset($var[$k])) return true;
    try {
        foreach (array_keys(cari_sebo_ek_tablolar()) as $t) $pdo->query("SELECT 1 FROM `$t` LIMIT 0");
        return $var[$k] = true;
    } catch (PDOException $e) {
        return false;
    }
}

/** migrate.php kartının "✓ hazır" koşulu: 2 tablo + 3 SEBO tipi tohumu (kod kolonu varsa). */
function cari_sebo_ek_tam_hazir(PDO $pdo): bool
{
    if (!cari_sebo_ek_hazir($pdo)) return false;
    if (!cari_ek_kolon_var($pdo, 'cari_tanimlar', 'kod')) return true;
    try {
        $kodlar = array_keys(cari_sebo_ek_tipler());
        $st = $pdo->prepare("SELECT COUNT(DISTINCT kod) FROM cari_tanimlar WHERE tur = 'tip' AND kod IN (" . implode(',', array_fill(0, count($kodlar), '?')) . ')');
        $st->execute($kodlar);
        return (int)$st->fetchColumn() === count($kodlar);
    } catch (PDOException $e) {
        return false;
    }
}

/** Eksik 3 SEBO tipini (ÜYE, BANKA, YARDIMCI HESAPLAR) cari_tanimlar'a ekler (idempotent). */
function cari_sebo_ek_tip_tohumla(PDO $pdo): int
{
    if (!cari_ek_kolon_var($pdo, 'cari_tanimlar', 'kod')) return 0;
    $eklenen = 0;
    $zaman = date('Y-m-d H:i:s');
    foreach (cari_sebo_ek_tipler() as $kod => [$ad, $sira]) {
        $st = $pdo->prepare("SELECT id FROM cari_tanimlar WHERE tur = 'tip' AND kod = ?");
        $st->execute([$kod]);
        if ($st->fetchColumn() !== false) continue;
        $st = $pdo->prepare("SELECT id FROM cari_tanimlar WHERE tur = 'tip' AND ad = ? AND (kod IS NULL OR kod = '')");
        $st->execute([$ad]);
        $var = $st->fetchColumn();
        if ($var !== false) {
            $pdo->prepare('UPDATE cari_tanimlar SET kod = ? WHERE id = ?')->execute([$kod, (int)$var]);
            continue;
        }
        $aday = $ad; $n = 1;
        $sor = $pdo->prepare("SELECT 1 FROM cari_tanimlar WHERE tur = 'tip' AND ad = ?");
        while (true) {
            $sor->execute([$aday]);
            if ($sor->fetchColumn() === false) break;
            $aday = $ad . ' (' . (++$n) . ')';
        }
        $pdo->prepare("INSERT INTO cari_tanimlar (tur, ad, kod, sira, aktif, created_at) VALUES ('tip', ?, ?, ?, 1, ?)")
            ->execute([$aday, $kod, $sira, $zaman]);
        $eklenen++;
    }
    if ($eklenen > 0 && function_exists('cari_tipler_onbellek_sifirla')) cari_tipler_onbellek_sifirla();
    return $eklenen;
}

/**
 * Yalnız CREATE TABLE IF NOT EXISTS + 3 ek tip tohumu (ALTER/FK YOK). Yalnız migrate.php kartından çağrılır.
 * @return list<array{adim:string,durum:string,mesaj:string}>
 */
function cari_sebo_ek_migrate(PDO $pdo): array
{
    if (!cari_hazir($pdo)) {
        return [['adim' => 'cari tabloları', 'durum' => 'hata', 'mesaj' => 'Önce "Cari İşlemler" kartından temel tabloları oluşturun.']];
    }
    $sqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    $rapor = [];
    foreach (cari_sebo_ek_tablolar() as $ad => $ddl) {
        $var = false;
        try { $pdo->query("SELECT 1 FROM `$ad` LIMIT 0"); $var = true; } catch (PDOException $e) { $var = false; }
        if ($var) {
            $rapor[] = ['adim' => $ad, 'durum' => 'var', 'mesaj' => 'Tablo zaten mevcut.'];
            continue;
        }
        try {
            if ($sqlite) {
                $ix = [];
                $s = preg_replace('/\)\s*ENGINE=.*$/s', ')', $ddl) ?? $ddl;
                $s = preg_replace('/\bINT\s+AUTO_INCREMENT\s+PRIMARY\s+KEY\b/i', 'INTEGER PRIMARY KEY AUTOINCREMENT', $s) ?? $s;
                $s = preg_replace_callback('/,\s*KEY\s+`([^`]+)`\s*\(([^)]+)\)/i', static function (array $m) use ($ad, &$ix): string {
                    $ix[] = "CREATE INDEX IF NOT EXISTS `{$m[1]}` ON `$ad` ({$m[2]})";
                    return '';
                }, $s) ?? $s;
                $pdo->exec($s);
                foreach ($ix as $q) $pdo->exec($q);
            } else {
                $pdo->exec($ddl);
            }
            $rapor[] = ['adim' => $ad, 'durum' => 'olusturuldu', 'mesaj' => 'Tablo oluşturuldu.'];
        } catch (PDOException $e) {
            error_log('[cari_sebo_ek_migrate] ' . $ad . ': ' . $e->getMessage());
            $rapor[] = ['adim' => $ad, 'durum' => 'hata', 'mesaj' => 'Tablo oluşturulamadı (ayrıntı sunucu günlüğünde).'];
        }
    }
    if (cari_ek_kolon_var($pdo, 'cari_tanimlar', 'kod')) {
        try {
            $n = cari_sebo_ek_tip_tohumla($pdo);
            $rapor[] = ['adim' => 'SEBO ek cari tipleri', 'durum' => $n > 0 ? 'eklendi' : 'var', 'mesaj' => $n > 0 ? $n . ' SEBO cari tipi eklendi (Üye, Banka, Yardımcı Hesaplar).' : 'SEBO cari tipleri zaten tanımlı.'];
        } catch (PDOException $e) {
            error_log('[cari_sebo_ek_migrate] tip tohumu: ' . $e->getMessage());
            $rapor[] = ['adim' => 'SEBO ek cari tipleri', 'durum' => 'hata', 'mesaj' => 'Tip tohumu yazılamadı.'];
        }
    }
    return $rapor;
}

// ── SEBO doğrulanmış seçenek listeleri (yalnız SEBO kopyası ve ekran görüntüsüyle doğrulanmış değerler;
//    kayıtlı başka bir sayısal kod varsa ekranda "Kod #N" olarak korunur, köprüde doğrulanmamış değer yazılmaz) ──

/** @return array<int,string> CARIKART.FATURA_TIPI (1=KAĞIT 254 kayıt, 2=E-FATURA 2 kayıt) */
function cari_sebo_fatura_tipleri(): array { return [1 => 'KAĞIT', 2 => 'E-FATURA']; }

/** @return array<int,string> CARIKART.IRSALIYE_TIPI (1=KAĞIT 255 kayıt, 2=E-İRSALİYE 1 kayıt) */
function cari_sebo_irsaliye_tipleri(): array { return [1 => 'KAĞIT', 2 => 'E-İRSALİYE']; }

/** @return array<int,string> CARIKART.ODEME_SEKLI (1=PEŞİN 188 kayıt; 2=68 kayıt ama ekran metni resimde doğrulanmadı, mevcut kartta Kod #2 korunur) */
function cari_sebo_odeme_sekilleri(): array { return [1 => 'PEŞİN']; }

/** @return array<int,string> CARIKART.STOK_ARTIKEL (0=Stok Kodu 256/256 kayıt) */
function cari_sebo_artikel_tipleri(): array { return [0 => 'Stok Kodu']; }

/** @return array<int,string> CARIKART.SATIS_FIYATI (1=Satış Fiyatı-1 256/256 kayıt) */
function cari_sebo_satis_fiyatlari(): array { return [1 => 'Satış Fiyatı-1']; }

/** @return array<int,string> CARIKART.VERGI_TIPI — Müşteri sekmesi (1=GERÇEK 63 kayıt, 6=YURT DIŞI / İHRACAT 6 kayıt) */
function cari_sebo_vergi_tipleri_musteri(): array
{
    return [1 => 'GERÇEK', 6 => 'YURT DIŞI / İHRACAT'];
}

/** @return array<int,string> CARIKART.VERGI_TIPI — Üretici sekmesi (1=ÇİFTÇİ 82 kayıt) */
function cari_sebo_vergi_tipleri_uretici(): array
{
    return [1 => 'ÇİFTÇİ'];
}

/** @return array<int,string> CARIKART.SATIS_TIPI (1=KOMİSYON 256/256 kayıt) */
function cari_sebo_satis_tipleri(): array { return [1 => 'KOMİSYON']; }

/** @return array<int,string> CARIKART.BELGE_SEKLI (2=MAKBUZ 256/256 kayıt) */
function cari_sebo_belge_sekilleri(): array { return [2 => 'MAKBUZ']; }

/** @return array<string,string> SEBO EBELGEPROFIL standart listesi (kod => ad) */
function cari_sebo_eprofil_listesi(): array
{
    return [
        'TEMELFATURA'        => 'TEMEL FATURA',
        'TICARIFATURA'       => 'TİCARİ FATURA',
        'EARSIVFATURA'       => 'E-ARŞİV FATURA',
        'IHRACAT'            => 'İHRACAT FATURASI',
        'YOLCUBERABERFATURA' => 'YOLCU BERABER EŞYA',
        'HKS'                => 'HAL TİPİ FATURA',
        'TEMELIRSALIYE'      => 'TEMEL İRSALİYE',
        'KAMU'               => 'KAMU TİPİ FATURA',
        'HKSIRSALIYE'        => 'HKS İRSALİYE',
    ];
}

/** @return array<string,string> SEBO EBELGETIP standart listesi (kod => ad) */
function cari_sebo_ebelge_tip_listesi(): array
{
    return [
        'SATIS'           => 'SATIŞ FATURASI',
        'IADE'            => 'İADE',
        'ISTISNA'         => 'İSTİSNA',
        'TEVKIFAT'        => 'TEVKİFAT',
        'IHRACKAYITLI'    => 'İHRAÇ KAYITLI',
        'KOMISYONCU'      => 'HAL KOMİSYON',
        'SEVK'            => 'SEVK',
        'HKSKOMISYONCU'   => 'HAL TİPİ KOMİSYON',
        'HKSSATIS'        => 'HAL TİPİ SATIŞ',
        'TEVKIFATIADE'    => 'TEVKİFAT İADE',
        'YTBTEVKIFAT'     => 'YTB TEVKİFAT',
        'YTBTEVKIFATIADE' => 'YTB TEVKİFAT İADE',
    ];
}

/** SEBO DOVIZTANIM REF ↔ bizim para birimi kodu. */
function cari_sebo_doviz_ref(string $pb): ?int
{
    return ['TRY' => 1, 'USD' => 2, 'EUR' => 3, 'RUB' => 4, 'GBP' => 5][strtoupper(trim($pb))] ?? null;
}

/** Ekranda döviz kısa metni (TRY → TL, diğerleri olduğu gibi). */
function cari_sebo_pb_gor(string $pb): string
{
    $p = strtoupper(trim($pb));
    return $p === 'TRY' ? 'TL' : $p;
}

/** SEBO CARITIP.ON_KOD ön eki (Müşteri=M, Üretici=Ü, Diğer=D, Satıcı=S, Üye=K, Banka=B, Personel=P, Yardımcı=Y). */
function cari_sebo_tip_onkod(string $tip): string
{
    return match ($tip) {
        'musteri', 'ikisi'                   => 'M',
        'mustahsil'                          => 'Ü',
        'diger'                              => 'D',
        'tedarikci', 'nakliyeci', 'gumrukcu' => 'S',
        'uye'                                => 'K',
        'banka'                              => 'B',
        'personel'                           => 'P',
        'yardimci_hesap'                     => 'Y',
        default                              => 'M',
    };
}

/** @param list<string> $tipler @return array<string,string> tip => SEBO ön ekli 6 haneli sıradaki kod (M000031, Ü000013...) */
function cari_sebo_kod_onerileri(PDO $pdo, array $tipler): array
{
    $enYuksek = [];
    try {
        foreach ($pdo->query('SELECT kod FROM cari_kartlar')->fetchAll(PDO::FETCH_COLUMN) as $k) {
            $s = trim((string)$k);
            if ($s === '') continue;
            if (preg_match('/^([A-ZÇĞİÖŞÜ])(\d+)$/u', tr_buyuk($s), $m)) {
                $on = $m[1];
                $n = (int)$m[2];
                if ($n > ($enYuksek[$on] ?? 0)) $enYuksek[$on] = $n;
            }
        }
    } catch (Throwable $e) {
        // fail-soft
    }
    $out = [];
    foreach ($tipler as $t) {
        $on = cari_sebo_tip_onkod((string)$t);
        $sonraki = ($enYuksek[$on] ?? 0) + 1;
        $out[(string)$t] = $on . str_pad((string)$sonraki, 6, '0', STR_PAD_LEFT);
    }
    return $out;
}

/** Tek tip için SEBO ön ekli sıradaki cari kodunu önerir. */
function cari_sebo_kod_oner(PDO $pdo, string $tip = 'musteri'): string
{
    return cari_sebo_kod_onerileri($pdo, [$tip])[$tip] ?? (cari_sebo_tip_onkod($tip) . '000001');
}

/**
 * Yeni kart açılırken (yeni=1) SEBO kart_cari_ekle ile birebir aynı varsayılan değerler.
 * Mevcut kartlarda kullanılmaz (mevcut kartlarda bilinmeyen alan NULL/boş kalır).
 * @return array<string,mixed>
 */
function cari_sebo_yeni_varsayilanlar(): array
{
    return [
        'fatura_tipi'          => 1,
        'irsaliye_tipi'        => 1,
        'odeme_sekli'          => 1,
        'belge_sekli'          => 2,
        'satis_tipi'           => 1,
        'vergi_tipi'           => 1,
        'satis_fiyati'         => 1,
        'stok_artikel'         => 0,
        'sebo_doviz_ref'       => 1,
        'gizli_ekstre'         => 0,
        'kilitli'              => 0,
        'mutabakat'            => 0,
        'urun_son_fiyat'       => 0,
        'rusum_kesintisi_yok'  => 0,
        'stopaj_kesintisi_yok' => 0,
        'bagkur_kesintisi_var' => 0,
        'hks_stok_yasi'        => 0,
        'iskonto_orani'        => '0.00',
        'kesinti_orani'        => '0.00',
        'kar_orani'            => '0.00',
        'komisyon_orani'       => '0.00',
        'fis_komisyon_orani'   => '0.00',
        'diger_kesinti1'       => '0.00',
        'diger_kesinti2'       => '0.00',
        'sebo_risk_limiti'     => '0.0000',
        'hisse_pay'            => 0,
        'hisse_payda'          => 0,
    ];
}

/**
 * Sekme görünürlük kuralı:
 *  - musteri: Müşteri açık, Üretici kapalı (Üretici'de dolu bilgi/bahçe varsa yine açık!)
 *  - mustahsil (Üretici): Üretici açık, Müşteri kapalı (Müşteri'de dolu bilgi varsa yine açık!)
 *  - Diğer tüm tipler (diger, tedarikci/Satıcı, uye, banka, personel, yardimci_hesap, ikisi, nakliyeci, gumrukcu): ikisi de açık!
 * @return array{musteri:bool,uretici:bool}
 */
function cari_sebo_sekme_durumu(string $tip, array $ek, array $bahceler = []): array
{
    $doluSayi = static fn(mixed $v): bool => $v !== null && $v !== '' && (float)$v != 0.0;
    $doluMetin = static fn(mixed $v): bool => trim((string)($v ?? '')) !== '';
    $doluBayrak = static fn(mixed $v): bool => $v !== null && $v !== '' && (int)$v !== 0;

    $musteriDolu = $doluSayi($ek['kar_orani'] ?? null) || $doluSayi($ek['sebo_risk_limiti'] ?? null)
        || $doluBayrak($ek['rusum_kesintisi_yok'] ?? null) || $doluSayi($ek['hks_stok_yasi'] ?? null)
        || $doluMetin($ek['tedarikci_kodu'] ?? null) || $doluMetin($ek['plasiyer_adi'] ?? null)
        || $doluMetin($ek['e_profil'] ?? null) || $doluMetin($ek['e_belge_tipi'] ?? null)
        || $doluMetin($ek['kamu_harcama_vkn'] ?? null);

    $ureticiDolu = $bahceler !== []
        || $doluSayi($ek['komisyon_orani'] ?? null) || $doluSayi($ek['fis_komisyon_orani'] ?? null)
        || $doluSayi($ek['diger_kesinti1'] ?? null) || $doluSayi($ek['diger_kesinti2'] ?? null)
        || $doluBayrak($ek['stopaj_kesintisi_yok'] ?? null) || $doluBayrak($ek['bagkur_kesintisi_var'] ?? null)
        || !empty($ek['hissedar_cari_id']) || $doluSayi($ek['hisse_pay'] ?? null) || $doluSayi($ek['hisse_payda'] ?? null);

    if ($tip === 'musteri') return ['musteri' => true, 'uretici' => $ureticiDolu];
    if ($tip === 'mustahsil') return ['musteri' => $musteriDolu, 'uretici' => true];
    return ['musteri' => true, 'uretici' => true];
}

/**
 * Canlı e-Logo entegratör hesabı gerçekten tanımlı mı? (sandbox_test / boş ayar → false).
 * E-Fatura Sorgula ve E-İrsaliye Sorgula düğmeleri yalnız true iken aktif olur.
 */
function cari_sebo_entegre_canli(PDO $pdo): bool
{
    try {
        $pdo->query('SELECT 1 FROM `edonusum_ayarlar` LIMIT 0');
        $r = $pdo->query("SELECT saglayici, kullanici_adi, sifre_enc FROM `edonusum_ayarlar` ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        if (!$r) return false;
        return (string)($r['saglayici'] ?? '') === 'elogo'
            && trim((string)($r['kullanici_adi'] ?? '')) !== ''
            && trim((string)($r['sifre_enc'] ?? '')) !== '';
    } catch (Throwable $e) {
        return false;
    }
}

/** cari_edonusum ile cari_kart_sebo_ek arasında fark varsa uyarı metinleri döner (cari_edonusum'u EZMEZ). @return list<string> */
function cari_sebo_edonusum_farklari(?array $edon, array $ek): array
{
    if (!$edon) return [];
    $fark = [];
    $edEf = (int)($edon['efatura'] ?? 0) === 1;
    $ekFt = isset($ek['fatura_tipi']) && $ek['fatura_tipi'] !== '' ? (int)$ek['fatura_tipi'] : null;
    if ($ekFt !== null && (($edEf && $ekFt === 1) || (!$edEf && $ekFt === 2))) {
        $fark[] = 'Fatura Tipi: e-Dönüşüm ' . ($edEf ? 'e-Fatura' : 'e-Arşiv/Kağıt') . ', SEBO kartı ' . (cari_sebo_fatura_tipleri()[$ekFt] ?? ('Kod #' . $ekFt));
    }
    $edPk = trim((string)($edon['efatura_pk'] ?? ''));
    $ekPk = trim((string)($ek['efatura_etiket'] ?? ''));
    if ($edPk !== '' && $ekPk !== '' && mb_strtolower($edPk, 'UTF-8') !== mb_strtolower($ekPk, 'UTF-8')) {
        $fark[] = 'e-Fatura Etiket: e-Dönüşüm (' . $edPk . ') ≠ SEBO (' . $ekPk . ')';
    }
    $edIrs = trim((string)($edon['eirsaliye_pk'] ?? ''));
    $ekIrs = trim((string)($ek['eirsaliye_etiket'] ?? ''));
    if ($edIrs !== '' && $ekIrs !== '' && mb_strtolower($edIrs, 'UTF-8') !== mb_strtolower($ekIrs, 'UTF-8')) {
        $fark[] = 'e-İrsaliye Etiket: e-Dönüşüm (' . $edIrs . ') ≠ SEBO (' . $ekIrs . ')';
    }
    $edSen = trim((string)($edon['efatura_senaryo'] ?? ''));
    $ekPro = trim((string)($ek['e_profil'] ?? ''));
    if ($edSen !== '' && $ekPro !== '' && mb_strtoupper($edSen, 'UTF-8') !== mb_strtoupper($ekPro, 'UTF-8')) {
        $fark[] = 'e-Profil: e-Dönüşüm (' . $edSen . ') ≠ SEBO (' . $ekPro . ')';
    }
    return $fark;
}

// ── Okuma yardımcıları ──────────────────────────────────────────────────────

/** @return array<string,mixed> tek carinin ek satırı (yoksa ya da tablo kurulmamışsa []) */
function cari_sebo_ek_oku(PDO $pdo, int $cariId): array
{
    if ($cariId <= 0 || !cari_sebo_ek_hazir($pdo)) return [];
    $st = $pdo->prepare('SELECT * FROM `cari_kart_sebo_ek` WHERE cari_id = ?');
    $st->execute([$cariId]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r === false ? [] : $r;
}

/** @param list<int> $ids @return array<int,array<string,mixed>> cari_id => ek satırı */
function cari_sebo_ek_toplu(PDO $pdo, array $ids): array
{
    if (!$ids || !cari_sebo_ek_hazir($pdo)) return [];
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $x): bool => $x > 0)));
    if (!$ids) return [];
    $out = [];
    foreach (array_chunk($ids, 500) as $ch) {
        $st = $pdo->prepare('SELECT * FROM `cari_kart_sebo_ek` WHERE cari_id IN (' . implode(',', array_fill(0, count($ch), '?')) . ')');
        $st->execute($ch);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int)$r['cari_id']] = $r;
    }
    return $out;
}

/** @return list<array<string,mixed>> carinin bahçe/sera tanımları */
function cari_bahce_sera_oku(PDO $pdo, int $cariId): array
{
    if ($cariId <= 0 || !cari_sebo_ek_hazir($pdo)) return [];
    $st = $pdo->prepare('SELECT * FROM `cari_bahce_sera` WHERE cari_id = ? ORDER BY id');
    $st->execute([$cariId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** @return array<string,mixed>|null cari_kredi_limitleri salt okunur özeti (tablo yoksa null) */
function cari_kredi_limiti_oku(PDO $pdo, int $cariId): ?array
{
    if ($cariId <= 0) return null;
    try {
        $st = $pdo->prepare('SELECT risk_limiti, uyari_yuzde, blokaj_aktif, para_birimi FROM `cari_kredi_limitleri` WHERE cari_id = ?');
        $st->execute([$cariId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r === false ? null : $r;
    } catch (PDOException $e) {
        return null;
    }
}

/** @param list<int> $ids @return array<int,array{sebo_ref:int,kod:string}> birincil SEBO eşlemesi (tablo yoksa []) */
function cari_sebo_esleme_toplu(PDO $pdo, array $ids): array
{
    if (!$ids) return [];
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $x): bool => $x > 0)));
    if (!$ids) return [];
    try {
        $out = [];
        foreach (array_chunk($ids, 500) as $ch) {
            $st = $pdo->prepare("SELECT e.yerel_id, k.sebo_ref, k.kod FROM `sebo_esleme` e LEFT JOIN `sebo_kartlar` k ON k.tur = e.tur AND k.sebo_anahtar = e.sebo_anahtar WHERE e.tur = 'cari' AND e.yerel_id IN (" . implode(',', array_fill(0, count($ch), '?')) . ') ORDER BY e.birincil DESC, e.id');
            $st->execute($ch);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $yid = (int)$r['yerel_id'];
                if (!isset($out[$yid])) $out[$yid] = ['sebo_ref' => (int)($r['sebo_ref'] ?? 0), 'kod' => trim((string)($r['kod'] ?? ''))];
            }
        }
        return $out;
    } catch (PDOException $e) {
        return [];
    }
}

/** Son işlem bilgisi (audit_log + users) toplu okuma; tablo yoksa []. @return array<int,array{islem:string,kullanici:string,zaman:string}> */
function cari_son_islem_toplu(PDO $pdo, array $ids): array
{
    if (!$ids) return [];
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $x): bool => $x > 0)));
    if (!$ids) return [];
    try {
        $out = [];
        foreach (array_chunk($ids, 500) as $ch) {
            $ph = implode(',', array_fill(0, count($ch), '?'));
            $st = $pdo->prepare("SELECT al.record_id, al.action, al.created_at, COALESCE(NULLIF(u.display_name,''), u.username, '') AS kul
                FROM audit_log al
                INNER JOIN (SELECT record_id, MAX(id) AS mx FROM audit_log WHERE module = 'cari' AND action IN ('create','update','activate','deactivate') AND record_id IN ($ph) GROUP BY record_id) t ON t.mx = al.id
                LEFT JOIN users u ON u.id = al.user_id");
            $st->execute($ch);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $act = match ((string)$r['action']) {
                    'create' => 'Eklendi', 'update', 'activate', 'deactivate' => 'Değişti', default => (string)$r['action'],
                };
                $out[(int)$r['record_id']] = ['islem' => $act, 'kullanici' => trim((string)$r['kul']), 'zaman' => (string)($r['created_at'] ?? '')];
            }
        }
        return $out;
    } catch (Throwable $e) {
        return [];
    }
}

// ── Yazma ve doğrulama yardımcıları ─────────────────────────────────────────

/**
 * Ondalık metni normalize eder; boşsa null, geçersizse false.
 * $noktaBinlik=true (Kilo, Fiyat, Tutar, Risk Limiti): "1.250" → 1250, "150.000" → 150000, "1.250,50" → 1250.50.
 * $noktaBinlik=false (Oranlar): "5.5" → 5.50, "5,5" → 5.50.
 */
function cari_sebo_dec_coz(mixed $ham, int $ondalik = 2, float $min = 0.0, float $max = 999999999999.0, bool $noktaBinlik = true): string|null|false
{
    if ($ham === null) return null;
    if (is_array($ham) || is_object($ham) || is_bool($ham)) return false;
    $s = preg_replace('/[\s\x{00A0}]+/u', '', trim((string)$ham)) ?? '';
    if ($s === '') return null;
    if (str_contains($s, ',')) {
        if (substr_count($s, ',') > 1) return false;
        $s = str_replace(',', '.', str_replace('.', '', $s));
    } elseif (str_contains($s, '.')) {
        if ($noktaBinlik && preg_match('/^-?[1-9]\d{0,2}(\.\d{3})+$/', $s)) {
            $s = str_replace('.', '', $s);
        } elseif (substr_count($s, '.') > 1) {
            return false;
        }
    }
    if (!preg_match('/^-?\d+(\.\d+)?$/', $s)) return false;
    $v = (float)$s;
    if (!is_finite($v) || $v < $min || $v > $max) return false;
    return number_format($v, $ondalik, '.', '');
}

/** Tam sayı çözer (Türkçe binlik nokta destekli: "4.000" → 4000); boşsa null, geçersizse false. */
function cari_sebo_int_coz(mixed $ham, int $min = 0, int $max = 2147483647): int|null|false
{
    if ($ham === null) return null;
    if (is_array($ham) || is_object($ham) || is_bool($ham)) return false;
    $s = preg_replace('/[\s\x{00A0}]+/u', '', trim((string)$ham)) ?? '';
    if ($s === '') return null;
    if (preg_match('/^-?[1-9]\d{0,2}(\.\d{3})+$/', $s)) $s = str_replace('.', '', $s);
    if (!preg_match('/^-?\d+$/', $s)) return false;
    $v = (int)$s;
    return ($v < $min || $v > $max) ? false : $v;
}

/**
 * SEBO ek alanlarını ve Bahçe/Sera satırlarını veritabanına yazmadan doğrular.
 * @return array{ok:bool,hata:?string,alanlar?:array<string,string>,v?:array<string,mixed>,eski?:array<string,mixed>,bahce?:?list<array<string,mixed>>}
 */
function cari_sebo_ek_dogrula(PDO $pdo, int $cariId, array $g): array
{
    if (!cari_sebo_ek_hazir($pdo) || empty($g['sebo_ek_form'])) {
        return ['ok' => true, 'hata' => null, 'v' => [], 'eski' => [], 'bahce' => null];
    }

    $eski = $cariId > 0 ? cari_sebo_ek_oku($pdo, $cariId) : [];
    $eskiVar = $eski !== [];
    $h = [];
    $v = [];

    $metin = static function (string $kol, int $max, bool $buyuk = true, bool $cokSatir = false) use ($g, &$v, &$h): void {
        if (!array_key_exists($kol, $g)) return;
        $ham = (string)$g[$kol];
        $s = $buyuk ? tr_buyuk($ham, $cokSatir) : trim($ham);
        if ($s === '') { $v[$kol] = null; return; }
        if (mb_strlen($s, 'UTF-8') > $max) { $h[$kol] = "En çok $max karakter."; return; }
        $v[$kol] = $s;
    };
    $tam = static function (string $kol, int $min = 0, int $max = 2147483647) use ($g, &$v, &$h): void {
        if (!array_key_exists($kol, $g)) return;
        $r = cari_sebo_int_coz($g[$kol], $min, $max);
        if ($r === false) { $h[$kol] = 'Geçersiz sayı.'; return; }
        $v[$kol] = $r;
    };
    $ond = static function (string $kol, int $d = 2, float $max = 100.0, bool $noktaBinlik = false) use ($g, &$v, &$h): void {
        if (!array_key_exists($kol, $g)) return;
        $r = cari_sebo_dec_coz($g[$kol], $d, 0.0, $max, $noktaBinlik);
        if ($r === false) { $h[$kol] = 'Geçersiz oran/tutar.'; return; }
        $v[$kol] = $r;
    };
    $bayrak = static function (string $kol) use ($g, $eski, $eskiVar, &$v): void {
        if (!empty($g[$kol]) && (string)$g[$kol] !== '0') { $v[$kol] = 1; return; }
        if (!$eskiVar || ($eski[$kol] ?? null) === null) {
            $v[$kol] = ($g['sebo_ek_yeni'] ?? '') === '1' ? 0 : null;
        } else {
            $v[$kol] = 0;
        }
    };

    $tam('kisa_kod', 0, 2147483647);
    $metin('muh_kodu', 40);
    $metin('muh_adi', 120);
    $tam('sebo_mh_ref', 0);
    $metin('adi_soyadi', 60);
    $tam('fatura_tipi', 1, 9);
    $tam('irsaliye_tipi', 1, 9);
    $metin('ozel_kod1', 30);
    $metin('ozel_kod2', 30);
    $metin('adres2', 200);
    $tam('sebo_il_id', 0);
    $metin('ilce', 60);
    $tam('sebo_ilce_id', 0);
    $metin('belde', 60);
    $tam('sebo_belde_id', 0);
    $metin('tel1', 30, false);
    $metin('tel2', 30, false);
    $metin('whatsapp_tel', 30, false);
    $metin('posta_kodu', 10, false);
    $tam('sebo_doviz_ref', 0);

    $bayrak('gizli_ekstre');
    $bayrak('kilitli');
    $bayrak('mutabakat');
    $bayrak('urun_son_fiyat');
    $tam('odeme_sekli', 1, 9);
    $tam('stok_artikel', 0, 9);
    $tam('satis_fiyati', 1, 9);
    $metin('aciklama', 200);
    $metin('efatura_etiket', 160, false);
    $metin('efatura_onek', 10);
    $metin('eirsaliye_etiket', 160, false);
    $metin('eirsaliye_onek', 10);
    $metin('faks', 30, false);
    $metin('ilgili', 60);
    $metin('kefili', 60);
    $metin('gln', 20, false);

    $ond('iskonto_orani', 2, 100.0, false);
    $ond('kesinti_orani', 2, 100.0, false);
    $ond('kar_orani', 2, 999.99, false);
    $ond('sebo_risk_limiti', 4, 999999999999.0, true);
    $tam('vergi_tipi', 1, 20);
    $bayrak('rusum_kesintisi_yok');
    $tam('hks_stok_yasi', 0, 9999);
    $metin('tedarikci_kodu', 40);
    $metin('plasiyer_adi', 80);
    $tam('sebo_plasiyer_ref', 0);
    $metin('e_profil', 40);
    $tam('sebo_e_profil_ref', 0);
    $metin('e_belge_tipi', 40);
    $tam('sebo_e_belge_tipi_ref', 0);
    $metin('kamu_harcama_vkn', 15, false);

    $ond('komisyon_orani', 2, 100.0, false);
    $ond('fis_komisyon_orani', 2, 100.0, false);
    $ond('diger_kesinti1', 2, 100.0, false);
    $ond('diger_kesinti2', 2, 100.0, false);
    $bayrak('stopaj_kesintisi_yok');
    $tam('satis_tipi', 1, 9);
    $bayrak('bagkur_kesintisi_var');
    $tam('belge_sekli', 1, 9);
    $tam('hissedar_cari_id', 0);
    if ($cariId > 0 && !empty($v['hissedar_cari_id']) && (int)$v['hissedar_cari_id'] === $cariId) {
        $h['hissedar_cari_id'] = 'Cari kendisinin hissedarı olamaz.';
    }
    $tam('sebo_hisse_cari_ref', 0);
    $tam('hisse_pay', 0, 32767);
    $tam('hisse_payda', 0, 32767);

    $metin('uyari', 120);
    $metin('ozel_grup1', 2000, true, true);
    $metin('ozel_grup2', 2000, true, true);
    $tam('sebo_ulke_ref', 0);
    $metin('ihr_vat_id', 50, false);
    $metin('ihr_sehir', 60);
    $metin('ihr_ilce', 60);
    $metin('ihr_para_birimi', 5);
    $metin('sinif_adi', 60);
    $tam('sebo_sinif_ref', 0);
    $metin('sube_adi', 60);
    $tam('sebo_sube_ref', 0);

    // Metin temizlendiyse bayat SEBO REF'i sıfırla
    $refCiftler = [
        ['ilce', 'sebo_ilce_id'], ['belde', 'sebo_belde_id'], ['plasiyer_adi', 'sebo_plasiyer_ref'],
        ['muh_kodu', 'sebo_mh_ref'], ['e_profil', 'sebo_e_profil_ref'], ['e_belge_tipi', 'sebo_e_belge_tipi_ref'],
        ['sinif_adi', 'sebo_sinif_ref'], ['sube_adi', 'sebo_sube_ref'],
    ];
    foreach ($refCiftler as [$mKol, $rKol]) {
        if (array_key_exists($mKol, $v) && ($v[$mKol] === null || $v[$mKol] === '')) $v[$rKol] = null;
    }

    // Bahçe / Sera satır doğrulaması (hatalı sayı veya tarih sessizce boş yazılmaz, hata döner!)
    $yeniSatirlar = null;
    if (!empty($g['bahce_gonder'])) {
        $adlar = (array)($g['bs_adi'] ?? []);
        $acklar = (array)($g['bs_aciklama'] ?? []);
        $adetler = (array)($g['bs_adet'] ?? []);
        $kilolar = (array)($g['bs_kilo'] ?? []);
        $fiyatlar = (array)($g['bs_fiyat'] ?? []);
        $tutarlar = (array)($g['bs_tutar'] ?? []);
        $tarihler = (array)($g['bs_tarih'] ?? []);
        $seboRefler = (array)($g['bs_sebo_ref'] ?? []);
        $yeniSatirlar = [];
        $n = max(count($adlar), count($acklar), count($adetler), count($kilolar), count($fiyatlar), count($tutarlar), count($tarihler));
        for ($i = 0; $i < $n; $i++) {
            $ad = mb_substr(tr_buyuk((string)($adlar[$i] ?? '')), 0, 120, 'UTF-8');
            $ac = mb_substr(tr_buyuk((string)($acklar[$i] ?? '')), 0, 255, 'UTF-8');
            $hamAdet = $adetler[$i] ?? null;
            $hamKilo = $kilolar[$i] ?? null;
            $hamFiy  = $fiyatlar[$i] ?? null;
            $hamTut  = $tutarlar[$i] ?? null;
            $tarHam  = trim((string)($tarihler[$i] ?? ''));

            if ($ad === '' && $ac === '' && trim((string)$hamAdet) === '' && trim((string)$hamKilo) === ''
                && trim((string)$hamFiy) === '' && trim((string)$hamTut) === '' && $tarHam === '') {
                continue;
            }
            $sNo = $i + 1;
            $adet = cari_sebo_int_coz($hamAdet, 0);
            if ($adet === false) { $h['bs_adet'] = "Bahçe/Sera satır $sNo: Geçersiz adet."; continue; }
            $kilo = cari_sebo_dec_coz($hamKilo, 2, 0.0, 999999999999.0, true);
            if ($kilo === false) { $h['bs_kilo'] = "Bahçe/Sera satır $sNo: Geçersiz kilo."; continue; }
            $fiy  = cari_sebo_dec_coz($hamFiy, 4, 0.0, 999999999999.0, true);
            if ($fiy === false)  { $h['bs_fiyat'] = "Bahçe/Sera satır $sNo: Geçersiz fiyat."; continue; }
            $tut  = cari_sebo_dec_coz($hamTut, 4, 0.0, 999999999999.0, true);
            if ($tut === false)  { $h['bs_tutar'] = "Bahçe/Sera satır $sNo: Geçersiz tutar."; continue; }

            $tar = '';
            if ($tarHam !== '') {
                if (preg_match('/^(\d{2})\.(\d{2})\.(\d{4})$/', $tarHam, $dm)) {
                    $tar = $dm[3] . '-' . $dm[2] . '-' . $dm[1];
                } else {
                    $tar = $tarHam;
                }
                if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $tar, $dm) || !checkdate((int)$dm[2], (int)$dm[3], (int)$dm[1])) {
                    $h['bs_tarih'] = "Bahçe/Sera satır $sNo: Geçersiz tarih.";
                    continue;
                }
            }
            $sref = cari_sebo_int_coz($seboRefler[$i] ?? null, 0);
            $yeniSatirlar[] = [
                'adi' => $ad, 'aciklama' => $ac === '' ? null : $ac,
                'adet' => $adet, 'kilo' => $kilo, 'fiyat' => $fiy, 'tutar' => $tut,
                'tarih' => $tar === '' ? null : $tar,
                'sebo_ref' => ($sref === false || $sref === 0) ? null : $sref,
            ];
        }
    }

    if ($h) return ['ok' => false, 'hata' => (string)reset($h), 'alanlar' => $h];
    return ['ok' => true, 'hata' => null, 'v' => $v, 'eski' => $eski, 'bahce' => $yeniSatirlar];
}

/**
 * SEBO ek alanlarını doğrular ve yalnız gerçekten değişen alan varsa cari_kart_sebo_ek / cari_bahce_sera'ya yazar.
 * Eski kartta hiçbir şey değiştirilmeden kaydedilirse tabloya gereksiz satır/UPDATE yazılmaz!
 * @return array{ok:bool,hata:?string,alanlar?:array<string,string>}
 */
function cari_sebo_ek_kaydet(PDO $pdo, int $cariId, array $g, int $uid): array
{
    if ($cariId <= 0 || !cari_sebo_ek_hazir($pdo)) return ['ok' => true, 'hata' => null];
    if (empty($g['sebo_ek_form'])) return ['ok' => true, 'hata' => null];

    $d = cari_sebo_ek_dogrula($pdo, $cariId, $g);
    if (!$d['ok']) return ['ok' => false, 'hata' => $d['hata'], 'alanlar' => $d['alanlar'] ?? []];

    $v = $d['v'] ?? [];
    $eski = $d['eski'] ?? [];
    $eskiVar = $eski !== [];

    // Eski kayıtla birebir aynı mı kontrol et (eski kart değişmeden kaydedilince satır/UPDATE yazılmaz)
    $ondKolon = ['iskonto_orani', 'kesinti_orani', 'kar_orani', 'sebo_risk_limiti', 'komisyon_orani', 'fis_komisyon_orani', 'diger_kesinti1', 'diger_kesinti2'];
    $fark = [];
    foreach ($v as $k => $nv) {
        $ev = $eski[$k] ?? null;
        if (($ev === null) !== ($nv === null)) {
            $fark[$k] = $nv;
        } elseif ($ev !== null) {
            if (in_array($k, $ondKolon, true) && is_numeric($ev) && is_numeric($nv)) {
                $dHane = $k === 'sebo_risk_limiti' ? 4 : 2;
                if (number_format((float)$ev, $dHane, '.', '') !== number_format((float)$nv, $dHane, '.', '')) $fark[$k] = $nv;
            } elseif ((string)$ev !== (string)$nv) {
                $fark[$k] = $nv;
            }
        }
    }

    $simdi = date('Y-m-d H:i:s');
    if ($fark) {
        if ($eskiVar) {
            $set = implode(', ', array_map(static fn(string $k): string => "`$k` = ?", array_keys($fark)));
            $pdo->prepare("UPDATE `cari_kart_sebo_ek` SET $set, updated_at = ?, updated_by = ? WHERE cari_id = ?")
                ->execute([...array_values($fark), $simdi, $uid ?: null, $cariId]);
        } else {
            // Hiçbir alan dolu değilse boş satır oluşturma (eski kart değişmeden kaydedildiyse)
            $doluVar = false;
            foreach ($fark as $nv) if ($nv !== null) { $doluVar = true; break; }
            if ($doluVar) {
                $kol = array_keys($v);
                $sql = 'INSERT INTO `cari_kart_sebo_ek` (`cari_id`, ' . implode(', ', array_map(static fn(string $k): string => "`$k`", $kol)) . ', `updated_at`, `updated_by`) VALUES (?, ' . implode(', ', array_fill(0, count($kol), '?')) . ', ?, ?)';
                $pdo->prepare($sql)->execute([$cariId, ...array_values($v), $simdi, $uid ?: null]);
            }
        }
    }

    // Bahçe / Sera satırları (yalnız formda bahce_gonder=1 geldiyse)
    $yeniSatirlar = $d['bahce'] ?? null;
    if (is_array($yeniSatirlar)) {
        $eskiSatirlar = cari_bahce_sera_oku($pdo, $cariId);
        $norm = static fn(array $r): array => [
            'adi' => (string)($r['adi'] ?? ''), 'aciklama' => $r['aciklama'] ?? null,
            'adet' => $r['adet'] !== null ? (int)$r['adet'] : null,
            'kilo' => $r['kilo'] !== null ? number_format((float)$r['kilo'], 2, '.', '') : null,
            'fiyat' => $r['fiyat'] !== null ? number_format((float)$r['fiyat'], 4, '.', '') : null,
            'tutar' => $r['tutar'] !== null ? number_format((float)$r['tutar'], 4, '.', '') : null,
            'tarih' => $r['tarih'] ?? null,
            'sebo_ref' => $r['sebo_ref'] !== null ? (int)$r['sebo_ref'] : null,
        ];
        if (array_map($norm, $eskiSatirlar) !== array_map($norm, $yeniSatirlar)) {
            $pdo->prepare('DELETE FROM `cari_bahce_sera` WHERE cari_id = ?')->execute([$cariId]);
            $ins = $pdo->prepare('INSERT INTO `cari_bahce_sera` (cari_id, adi, aciklama, adet, kilo, fiyat, tutar, tarih, sebo_ref, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            foreach ($yeniSatirlar as $bs) {
                $ins->execute([$cariId, $bs['adi'], $bs['aciklama'], $bs['adet'], $bs['kilo'], $bs['fiyat'], $bs['tutar'], $bs['tarih'], $bs['sebo_ref'], $simdi]);
            }
        }
    }

    return ['ok' => true, 'hata' => null];
}

/** Kart fiziksel olarak silinince varsa ek satırlarını temizler. */
function cari_sebo_ek_sil(PDO $pdo, int $cariId): void
{
    if ($cariId <= 0 || !cari_sebo_ek_hazir($pdo)) return;
    $pdo->prepare('DELETE FROM `cari_kart_sebo_ek` WHERE cari_id = ?')->execute([$cariId]);
    $pdo->prepare('DELETE FROM `cari_bahce_sera` WHERE cari_id = ?')->execute([$cariId]);
}
