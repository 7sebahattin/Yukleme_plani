# SEBO Firebird — Faz 0 Teknik Notu (bağlantı, adaptör, durum modeli)

Üst belge: `docs/SEBO_FIREBIRD_YOL_HARITASI.md`. Bu not yalnız **Faz 0**'ı kapsar: salt-okunur bağlantı, adaptör arayüzü, iki yönün ayrımı ve gönderim/uzlaştırma durum sözleşmesi. Bu fazda Firebird'e DML/DDL çalıştırılmaz, MySQL migration'ı uygulanmaz, hiçbir web sayfası değişmez.

## 1. Dosyalar

| Dosya | Yön | İçerik |
|---|---|---|
| `config/sebo_firebird.php` | SEBO → MySQL (okuma) | `SeboOkumaAdaptoru` arayüzü (yalnız okuma metodu), `SeboPdoOkuyucu` (pdo_firebird), `SeboSqlBekcisi`, ayar okuma, hata modeli, karakter seti, palet fişi okuma + doğrulama |
| `config/sebo_senkron.php` | iki yönün sözleşmesi | `SeboYon`, `SeboKayitDurumu`, `SeboIsDurumu` geçiş tabloları, idempotency anahtarı, `SeboGonderimKanali` arayüzü + **tek gerçekleme `SeboGonderimKapali`** (her çağrıda reddeder) |
| `scripts/sebo_palet_oku.php` | SEBO → (ekran) | CLI: belge okuma, 11726 doğrulama, şema/tetikleyici dökümü, bağ kolonu keşfi |
| `scripts/sebo_adaptor_smoke.php` | — | Çevrimdışı test (Firebird gerekmez) |
| `scripts/sebo_firebird_sentetik_smoke.php` | — | Gerçek pdo_firebird yolu, geçici **sentetik** Firebird veritabanıyla (SEBO'ya bağlanmaz) |

Hiçbir sayfa ya da çekirdek dosya bu iki `config/sebo_*` dosyasını `require` etmez (test bunu denetler). `config/db.php` değişmedi.

## 2. Sürücü ve çalışma yeri kararı

| Seçenek | Değerlendirme |
|---|---|
| Web PHP'si (asya.scai.tr) doğrudan Firebird'e bağlanır | **Reddedildi.** Paylaşımlı barındırmada `pdo_firebird` genelde yok; SEBO sunucusu yerel ağda, 3050 portunu internete açmak kabul edilemez; web isteği Firebird kesintisine bağımlı olur. Yol haritası kuralı 3 ile de çelişir. |
| **Ayrık işçi (worker), PHP CLI + `pdo_firebird`, SEBO ağında** | **Seçildi.** Uygulama dili aynı kalır; adaptör kodu ortak. Windows'ta PHP paketiyle gelen `php_pdo_firebird.dll` + SEBO sunucusuyla **aynı ana sürüm** `fbclient.dll` (bit genişliği PHP ile aynı) yeterli. Linux'ta `php8.x-interbase` paketi. |
| Python `firebird-driver` işçisi | Yedek seçenek; ikinci dil + ayrı bakım getirir. Gerek görülmedi. |
| ODBC / `isql` çıktısını ayrıştırma | Reddedildi (tip/karakter seti kaybı, hata yönetimi zayıf). |

İşçinin MySQL'e veri taşıma biçimi (HTTPS ile imzalı içe alma ucu mu, doğrudan MySQL bağlantısı mı) **Faz 1 GO kararıdır**; öneri §10 (köprü ajanı, HTTPS). Faz 0 komutu MySQL'e hiç bağlanmaz.

`pdo_firebird` bağlantı zaman aşımı ayarı sunmaz; istemci tarafı `firebird.conf` → `ConnectTimeout` (varsayılan 180 sn) kullanılır, işçi ayrıca kendi süre sınırıyla çalıştırılır.

## 3. Bağlantı ve sır yönetimi

Bağlantı bilgisi **yalnız** ortam değişkeninden ya da repo dışındaki bir PHP dosyasından okunur. Repo içindeki `SEBO_CONFIG` dosyası ve repo içindeki `.fdb/.gdb/.fbk` yolu **reddedilir**. `.gitignore` `*.fdb`, `*.gdb`, `*.fbk`, `sebo.local.php`, `.env.sebo` kalıplarını dışlar.

| Değişken | Anlam |
|---|---|
| `SEBO_CONFIG` | Repo dışında, `return [...]` döndüren PHP dosyası (anahtarlar: `host`, `port`, `db`, `user`, `pass`, `role`, `charset`, `kaynak_charset`, `palet_detay_bag`). Ortam değişkeni varsa o önceliklidir. |
| `SEBO_FB_HOST` / `SEBO_FB_PORT` | Firebird sunucusu (boş = yerel/gömülü: dosya doğrudan açılır). Port varsayılanı 3050. |
| `SEBO_FB_DB` | FDB yolu ya da sunucudaki takma ad (alias). |
| `SEBO_FB_USER` / `SEBO_FB_PASS` / `SEBO_FB_ROLE` | Okuma hesabı. Parola DSN'e girmez; PDO'ya ayrı parametredir (`#[SensitiveParameter]`). |
| `SEBO_FB_CHARSET` | Bağlantı karakter seti, varsayılan `UTF8`. |
| `SEBO_FB_KAYNAK_CHARSET` | `NONE` karakter setli kolonların ham baytları için kaynak kodlama (ör. `WIN1254`). |
| `SEBO_PALET_DETAY_BAG` | Yalnız şemada FK yoksa: `IHRACATPALETDETAY` → `IHRACATPALET` bağ kolonu (sahip teyidiyle). |

Örnek (Windows, repo dışı `C:\sebo\sebo.local.php`):

```php
<?php return [
    'host' => '192.168.1.10', 'db' => 'SEBO',           // sunucudaki alias ya da tam yol
    'user' => 'SEBO_OKU', 'pass' => '********',          // yalnız SELECT yetkili hesap
    'kaynak_charset' => 'WIN1254',                       // gerekiyorsa (bkz. §4)
];
```

```bash
SEBO_CONFIG=/repo/disi/sebo.local.php php scripts/sebo_palet_oku.php --belge=11726 --dogrula
```

Ekrana/JSON'a yalnız `sebo_ayar_ozet()` yazılır: parola hiç, kullanıcı adı maskeli, dosya yolu yalnız dosya adı. Sürücü hata mesajlarından parola, kullanıcı adı ve tam yol ayıklanır; ham sürücü istisnası zincire eklenmez (yığın izinde sızmasın).

### Salt-okunurluk katmanları

1. **Arayüz:** `SeboOkumaAdaptoru` yalnız okuma metodu taşır; tüm SQL tek `sec()` kapısından geçer (test: adaptörde `exec`/`commit`/`beginTransaction` yok, tek `prepare`).
2. **Bekçi:** `SeboSqlBekcisi` yalnız `SELECT/WITH`; `;`, yorum, tırnaklı tanımlayıcı, `INSERT/UPDATE/DELETE/MERGE/EXECUTE/…`, `GEN_ID` / `NEXT VALUE FOR` (üreteci ilerletir), `WITH LOCK`, `FOR UPDATE`, `RDB$SET_CONTEXT` yasak; `FROM/JOIN` hedefleri beyaz listede (okuma sözleşmesindeki 9 tablo + meta veri tabloları), seçilebilir prosedür çağrısı yasak.
3. **Sürücü:** PHP ≥ 8.4'te `Pdo\Firebird::WRITABLE_TRANSACTION = false` + `READ_COMMITTED` otomatik açılır. PHP 8.3'te bu yok; `SET TRANSACTION READ ONLY` pdo_firebird 8.3'te çalışmıyor (denendi).
4. **Veritabanı (önerilen, sahip/DBA kararı):** Faz 0 doğrulamasını **kopya** üzerinde yapın: `gbak -b` yedeği → `gbak -c` ile ayrı dosyaya geri yükleme → `gfix -mode read_only kopya.fdb`. Bu kopyada her yazma `SQLCODE -817` ile reddedilir (sentetik testte kanıtlandı). Canlı sunucuya bağlanılacaksa yalnız `GRANT SELECT` verilmiş ayrı bir Firebird kullanıcısı/rolü kullanın; bu, SEBO tarafında yetki tanımı olduğundan **ayrı GO** ister.

## 4. Karakter seti

- Bağlantı `UTF8` açılır; Firebird, kolonun tanımlı setinden (ör. `WIN1254`) UTF-8'e kendisi çevirir.
- `NONE` setli kolonlar ham bayt döndürür. Adaptör geçersiz UTF-8 görürse **tahmin etmez**: `SEBO_FB_KAYNAK_CHARSET` verilmişse ondan çevirir, verilmemişse `karakter` hatası verir. Hangi kolonların `NONE` olduğu `--sema` çıktısında görünür.
- İkili BLOB (`SUB_TYPE 0`) kolonlar okunmaz (listeden atlanır); metin BLOB okunur.
- Tarih/zaman `Y-m-d` / `Y-m-d H:i:s` biçiminde döner.
- **Karar (§10/6):** SEBO'da zaten büyük harf kuralı var; içe alınan değerler SEBO'daki biçimiyle saklanır (ek dönüşüm yok). Gerçek veritabanında `NONE` kolon yok (§9).

## 5. Hata yönetimi

`SeboHata` tek hata türüdür: `kategori`, `iscKodu`, `sqlKodu`, `yenidenDenenebilir`, güvenli mesaj.

- **Bağlantı hataları** mesajda `[3355xxxxx]` ISC kodu taşır (ör. 335544721 ağ, 335544344 dosya açılamadı, 335544472 kullanıcı/parola).
- **Deyim hataları** pdo_firebird 8.3'te `errorInfo[1]`'e ISC değil **SQLCODE** koyar (ör. -817 salt-okunur, -204 tablo yok, -206 kolon yok, -802 aritmetik/karakter, -551 yetki). Aynı SQLCODE'u paylaşanlar mesaj metniyle ayrılır (`transliterate` → karakter, `lock conflict` → kilit).

| Kategori | Tekrar denenir mi | Örnek |
|---|---|---|
| `baglanti` | evet (dosya açılamadı hariç) | ağ, sunucu kapalı |
| `kilit` | evet | lock conflict, deadlock |
| `kimlik`, `yetki`, `sema`, `karakter`, `sorgu`, `bekci`, `yazma`, `ayar`, `surucu` | hayır | — |

CLI çıkış kodları: `0` tamam · `1` doğrulama farkı · `2` ortam eksik (ayar/sürücü) · `3` bağlantı/sorgu hatası.

## 6. Yönler ve durum modeli (`config/sebo_senkron.php`)

| Yön | Sabit | Faz 0'daki durumu |
|---|---|---|
| SEBO → MySQL (içe alma) | `SeboYon::ICE_ALMA` = `sebo_to_mysql` | Okuma adaptörü + CLI hazır; MySQL'e yazma yok. |
| MySQL → SEBO (gönderim) | `SeboYon::GONDERIM` = `mysql_to_sebo` | Yalnız arayüz; `sebo_gonderim_kanali()` her zaman `SeboGonderimKapali` döner. |

**Yerel kayıt durumu** (`SeboKayitDurumu`): `yerel_taslak → gonderim_bekliyor → gonderiliyor → dogrulaniyor → esitlendi`; yan yollar `gonderim_hatasi`, `inceleme_gerekli`, `cakisma`, `sebo_silindi`. Değişmezler (testli):

- `yerel_taslak` ya da `gonderiliyor` doğrudan `esitlendi` olamaz — eşitlenme yalnız SEBO'dan **tekrar okuma** (`dogrulaniyor`) sonrası.
- `cakisma`'dan otomatik gönderime geçiş yok; SEBO kaynaklı (`esitlendi`) kayıt sessizce yerel taslağa dönmez.
- Gönderim yalnız `yerel_taslak` ve `gonderim_hatasi` durumundan başlatılabilir.
- İçe alma, yerel kaydı yalnız `esitlendi`/`sebo_silindi`/`inceleme_gerekli` durumunda SEBO görünümüyle günceller; bekleyen yerel değişiklik varken SEBO değişirse kayıt `cakisma` olur.
- SEBO'da kaybolan kayıt yerelde silinmez, `sebo_silindi` işaretlenir (çift yönlü silme yok).

**İş durumu** (`SeboIsDurumu`): `kuyrukta → calisiyor → basarili | tekrar_dene | belirsiz | kalici_hata`, `iptal` yalnız kuyrukta/tekrar_dene iken. `belirsiz` = commit isteği gitti, yanıt gelmedi: iş **yeniden çalıştırılmaz**; idempotency anahtarıyla SEBO'da aranarak `basarili` ya da `kalici_hata`'ya çözülür. Geçici hata 5 denemeye kadar `tekrar_dene`.

**Idempotency:** `sebo_idempotency_anahtari(modul, yerel_id, icerik)` = `modul:id:sha256(normalize içerik)[0..32]`; anahtar sırasından bağımsız, içerik değişince değişir. MySQL'de UNIQUE olacak (taslak §8). SEBO tarafında anahtarın nereye yazılacağı (kolon eklenmeyecekse açıklama alanı mı, ayrı eşleme mi) Faz 3 kararıdır.

## 7. Okuma sözleşmesi ve senkron anahtarı

- Okunabilir tablolar: `CARIKART`, `STOKKART`, `AMBALAJTANIM`, `PALETTANIM`, `SUBELER`, `IHRACATPALET`, `IHRACATPALETDETAY`, `IHRACATYUKLEME`, `IHRACATYUKLEMEDETAY` (+ yalnız meta veri için `RDB$*`).
- Palet fişi: başlık `IHRACATPALET WHERE BELGE_NO = ?` (aynı belge no birden çok başlık dönerse sessizce ilki seçilmez, fark olarak raporlanır), detay `IHRACATPALETDETAY WHERE <bağ> = başlık.REF`.
- Bağ kolonu sırasıyla: **şemadaki tek kolonlu FOREIGN KEY** → `SEBO_PALET_DETAY_BAG` ayarı → doğrulanmış sözleşme `BELGE_REF` (SEBO tetikleyicisinden kanıtlı, §9; kolon tabloda varsa). Hiçbiri yoksa adaptör tahmin etmez: `--kesif` başlık REF'ini taşıyan tamsayı kolonları **sayar** ve onay ister.
- `BELGE_NO` tekil değildir; aynı numaralı birden çok başlık sessizce elenmez, fark olarak raporlanır.
- **İlk tam senkron:** `REF` (birincil anahtar) aralıklarıyla sayfalı okuma.
- **Artımlı senkron:** gerçek veritabanında SEBO'nun `GUNCE` değişiklik günlüğü bulundu; yaklaşım §9'da kesinleşti (`GUNCE.REF` ilerlemesi + periyodik uzlaştırma).

## 8. MySQL şema TASLAĞI (UYGULANMADI — açık GO gerekir)

Yalnız öneri. Uygulanacaksa `migrate.php` kartı (`mg_kart_ac('sebo')`) ve idempotent `CREATE TABLE IF NOT EXISTS` ile; eşleme tabloları (`sebo_*_map`) yol haritası Faz 1 tablosundaki gibi ayrıca tasarlanır.

```sql
-- TASLAK: sebo_sync_jobs — içe alma + gönderim kuyruğu
CREATE TABLE IF NOT EXISTS sebo_sync_jobs (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  yon             VARCHAR(16)  NOT NULL,             -- sebo_to_mysql | mysql_to_sebo
  modul           VARCHAR(32)  NOT NULL,             -- palet_fisi, cari, stok ...
  yerel_id        BIGINT UNSIGNED NULL,              -- gönderimde yerel kayıt
  sebo_ref        VARCHAR(32)  NULL,                 -- SEBO REF (içe almada kaynak, gönderimde sonuç)
  sebo_belge_no   VARCHAR(40)  NULL,
  idempotency     VARCHAR(80)  NULL,
  durum           VARCHAR(16)  NOT NULL,             -- SeboIsDurumu
  deneme          TINYINT UNSIGNED NOT NULL DEFAULT 0,
  hata_kategori   VARCHAR(16)  NULL,                 -- SeboHata kategorisi
  hata_ozet       VARCHAR(400) NULL,                 -- güvenli (temizlenmiş) mesaj
  kaynak_surum    VARCHAR(64)  NULL,                 -- SEBO damga/sağlama (çakışma denetimi)
  isteyen_user_id INT UNSIGNED NULL,
  kilit_sahibi    VARCHAR(64)  NULL,
  kilit_zamani    DATETIME     NULL,
  olusturma       DATETIME     NOT NULL,
  guncelleme      DATETIME     NOT NULL,
  UNIQUE KEY uq_idem (idempotency),
  KEY ix_durum (durum, yon, modul)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- TASLAK: sebo_sync_state — tablo bazlı son güvenli okuma noktası
CREATE TABLE IF NOT EXISTS sebo_sync_state (
  kapsam          VARCHAR(64)  PRIMARY KEY,          -- ör. IHRACATPALET
  son_ref         BIGINT       NULL,
  son_damga       DATETIME     NULL,
  son_uzlastirma  DATETIME     NULL,
  guncelleme      DATETIME     NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
```

## 9. Gerçek veritabanı bulguları (2026-12-12, sahibin verdiği `ASYAFRESH.FDB` kopyası)

Dosya repo dışında, oturumun geçici klasöründe incelendi; **asıl dosyaya ve canlı SEBO'ya dokunulmadı**, depoya girmedi.

| Konu | Bulgu |
|---|---|
| Motor / biçim | **Firebird 2.5** (ODS 11.2), dialect 3, sayfa 4096, 2018'den beri kullanımda. Firebird 3+ bu dosyayı doğrudan açamaz. |
| Okuma yöntemi | Firebird 2.5 `gbak -b -g` → Firebird 3 `gbak -c` ile ODS 12 kopya → `gfix -mode read_only`. Geri yükleme hatasız. |
| Karakter seti | Veritabanı ve okunan tüm kolonlar `WIN1254`; `NONE` kolon yok → `SEBO_FB_KAYNAK_CHARSET` gerekmez. Türkçe harfler doğru geldi. |
| 11726 | **Bire bir doğrulandı**: başlık REF 12073, detay REF 12110, ADET 160, DARALI 643, DARA 69, SAFI 574. |
| Detay bağı | Şemada FK **yok**; bağ kolonu `IHRACATPALETDETAY.BELGE_REF`. Kanıt: SEBO tetikleyicisi `IHRACATPALET_AD0` → `delete from ihracatpaletdetay where belge_ref=old.ref`; `--kesif` tek aday buldu; 8218 detayın hiçbiri yetim değil. Adaptörde `SEBO_PALET_DETAY_BAG_DOGRULANMIS` sabiti. |
| Kolonlar | `IHRACATPALET` 15 kolon (`REF, TARIH, BELGE_NO NUMERIC(6,0), PARTI_NO, CARI_REF, PALET_REF, PLT_DARA, ACIKLAMA, YUKLEME_REF, SUBE_REF, USER_NAME CHAR(10), USER_ACT CHAR(10), USER_TIME, TRN_SUBE_REF, ACIKLAMA2`); `IHRACATPALETDETAY` 10 kolon (`REF, BELGE_REF, CARI_REF, STOK_REF, AMBALAJ_REF, AMB_DARA, ADET, DARALI, DARA, SAFI`). Yol haritası tablosundaki `ACIKLAMA`/`ACIKLAMA2` adları doğru; detayda ayrıca `AMB_DARA` (ambalaj darası anlık görüntüsü) var. |
| BELGE_NO | **Tekil değil**: aynı numara iki başlıkta görülebiliyor (`TRN_SUBE_REF` farklı; ör. 52, 55). Tek değişmez kimlik `REF`. Belge no veritabanı üretecinden değil **SEBO uygulamasından** geliyor (`GEN_PALETFISI` = 0, kullanılmıyor). |
| REF üretimi | `BEFORE INSERT` tetikleyicileri: `GEN_IHRACATPALET`, `GEN_IHRACATPALETDETAY`. |
| İptal | `USER_ACT = 'İptal'` güncellemesi detayları siler, başlık kalır (`IHRACATPALET_AU0`). |
| Değişiklik günlüğü | **`GUNCE`** tablosu etkin (`REF, BELGE_TIPI, BELGE_REF, USER_NAME, USER_ACT, USER_TIME`; ~66 bin satır, 2026-09-15'ten beri; palet fişi = `PF`). Ekle/Değiştir/Sil/İptal tetikleyicilerden `GUNCE_KAYIT` ile yazılıyor (`GUNCEDETAYLI` parametresi açıkken). |
| Kullanıcı | `USER_NAME` CHAR(10): palet fişlerinde 5 farklı SEBO kullanıcı adı. |
| Hacim | 2026-10-01 → 2026-12-12 arası 8220 palet fişi, 8218 detay; tek şube kullanımda (`SUBE_REF = 1`), `SUBELER`'de 2 kayıt. |

### Artımlı senkron yaklaşımı (kesinleşti)

1. **İlk tam senkron:** `REF` aralıklarıyla sayfalı okuma.
2. **Artımlı:** `GUNCE.REF > son_gunce_ref` (üreteçli, artan) → değişen `BELGE_TIPI/BELGE_REF` çiftleri → ilgili başlık + detay `REF` ile yeniden okunur. Silme ve iptal de günlükte göründüğü için ayrı silme taraması gerekmez.
3. **Uzlaştırma:** periyodik olarak REF aralığı başına sayı + sağlama; `GUNCEDETAYLI` kapatılırsa ya da günlüğe yazmayan bir yol varsa farkı bu yakalar.
4. `GUNCE` okuma sözleşmesine Faz 1'de eklenecek (şu an bekçi beyaz listesinde değil).

## 10. Sahip kararları (2026-12-12) ve önerilen köprü mimarisi

| # | Karar |
|---|---|
| 1 | Hedef SEBO veritabanı bu dosyanın canlı karşılığı; **okuma + yazma + silme** istenecek. Yazma/silme Faz 3 ve sonrası, her biri ayrı GO ile. Yüklenen dosya yalnız inceleme kopyasıdır; ona yapılan yazma canlıya geçmez. |
| 2 | Köprü yöntemi — öneri aşağıda; sahip onayı bekliyor. |
| 3 | MySQL tabloları `migrate.php` kartıyla kurulacak (uygulama yine açık GO ile). |
| 4 | Geliştirme ekran ekran: sahip SEBO ekran görüntüsü verir → alan veritabanında bulunup teyit edilir → eksik yerel alanlar tasarlanıp kodlanır. |
| 5 | Artımlı senkron yaklaşımı uygun (yukarıda `GUNCE` ile kesinleşti). |
| 6 | SEBO tarafında zaten büyük harf kuralı var; içe alınan değerler SEBO'daki gibi saklanır (ek dönüşüm yok, uzlaştırma farkı oluşmaz). Teknik/enum alanlar (`USER_ACT` vb.) olduğu gibi kalır. |
| 7 | Web kullanıcısı ↔ SEBO `USER_NAME` (≤ 10 karakter) **eşlenecek**: SEBO'ya yazılan kayıtta işlemi yapan web kullanıcısının SEBO karşılığı görünür. Eşlemesi olmayan kullanıcı gönderim yapamaz. |
| 8 | **Cari:** SEBO'da cari adları düzensiz; web tarafındaki doğru muhasebe kodlu cari kartlarına **web tarafında özel eşleme tablosu** (`sebo_cari_map`) ile bağlanır; SEBO'da değişiklik yapılmaz. **Stok, ambalaj, palet, şube:** az kayıt, elle eşlenir. |

### Köprü önerisi (karar 2)

**FDB dosyasını aralıklarla siteye yüklemek önerilmez:** çalışan Firebird'in dosyası kopyalanırsa tutarsız/bozuk kopya oluşur (doğru yol `gbak`, o da SEBO veritabanı sahibi ya da SYSDBA yetkisi ister); site barındırmasında Firebird yok; dakikalar süren gecikme olur; ve en önemlisi **yazma/silme geri dönemez** — kopyaya yazılan bir sonraki yüklemede kaybolur.

**Önerilen: SEBO ağında çalışan küçük bir köprü ajanı (yalnız dışarıya HTTPS):**

```text
SEBO Firebird 2.5 sunucusu ◄─ yerel ağ (3050) ─► Köprü ajanı (PHP CLI, kullanıcı hesabıyla) ─ HTTPS ─► asya.scai.tr (MySQL)
                                                  • her N sn: GUNCE'den değişenleri oku → siteye gönder
                                                  • her N sn: siteden "SEBO'ya gönder" kuyruğunu çek → tek transaction ile yaz → sonucu bildir
```

- Yönetici hakkı gerekmez: taşınabilir PHP (Windows zip) + `fbclient.dll` kullanıcı klasöründe çalışır; zamanlama kullanıcı düzeyinde Görev Zamanlayıcı ile. ("Oturum açık değilken de çalış" seçeneği "toplu iş olarak oturum açma" hakkı isteyebilir; olmazsa sürekli açık duran herhangi bir yerel ağ bilgisayarı da kullanılabilir.)
- Sunucuda port açılmaz, siteye gelen bağlantı yoktur; ajan yalnız siteye çıkış yapar. Ajan ↔ site arasında paylaşılan gizli anahtarla imzalı istekler (sır repoda değil).
- Firebird 2.5 sunucusuna Firebird 2.5 ya da 3 istemci kütüphanesiyle bağlanılabilir; istemci kütüphanesi kurulum gerektirmez.
- Ajanın Firebird'e bağlanacağı kullanıcı adı/parolası gerekir: SEBO programının kullandığı Firebird hesabı ya da (tercihen) okuma ve yalnız gerekli tablolara yazma yetkili ayrı hesap — bu bilgi sahipten/SEBO bakımcısından alınmalı.

## 11. Faz 1 öncesi açık GO kararları (güncel)

> 2026-12-12: 1, 3 ve 4 kararlandı (sunucuda gizli ajan · migrate.php GO · Palet Fişleri ekranı). Faz 1 uygulaması: `docs/SEBO_FAZ1_KOPRU.md`. 2 ve 5 açık.

1. **Köprü ajanı mimarisi** (§10) onayı; ajanın çalışacağı makine (sunucudaki alt kullanıcı hesabı mı, yerel ağda sürekli açık bir PC mi).
2. **Firebird bağlantı bilgisi:** sunucu adresi/IP, veritabanı yolu ya da alias, Firebird kullanıcısı (SEBO programının kullandığı hesap mı, ayrı hesap mı). Sırlar yalnız ajan makinesindeki repo dışı dosyada tutulur.
3. **MySQL migration GO'su:** §8 taslağı + `sebo_cari_map`, `sebo_stok_map`, `sebo_ambalaj_map`, `sebo_palet_map`, `sebo_sube_map`, `sebo_user_map` — `migrate.php` kartıyla ("GO veriyorum").
4. **İlk ekran:** hangi SEBO ekranından başlanacağı ve o ekranın görüntüsü (yol haritasına göre Palet Fişleri).
5. **Belge no kuralı (Faz 3 için):** SEBO uygulamasının yeni palet fişine `BELGE_NO`'yu nasıl verdiği (veritabanında üreteç yok) — ekran/davranış gözlemiyle teyit.

## 12. Test ve doğrulama

```bash
php scripts/sebo_adaptor_smoke.php             # çevrimdışı; Firebird gerekmez
php scripts/sebo_firebird_sentetik_smoke.php   # pdo_firebird + isql-fb + gfix varsa; yoksa ATLANDI
```

Gerçek SEBO'da (kopya önerilir):

```bash
php scripts/sebo_palet_oku.php --sema                     # sürüm, karakter seti, kolonlar, tetikleyiciler, FK
php scripts/sebo_palet_oku.php --belge=11726 --dogrula    # beklenen: REF 12073 / detay 12110 / 160 / 643 / 69 / 574
php scripts/sebo_palet_oku.php --kesif --belge=11726      # yalnız FK yoksa
```

Sentetik testteki "ayna" veritabanı, gerçek SEBO'nun `IHRACATPALET`/`IHRACATPALETDETAY` kolon ve tetikleyicilerinin birebir aynasıdır (veri uydurma); "fk"/"fksiz" varyantlarındaki `FIS_REF` bağ kolonu uydurmadır ve yalnız tahminsizlik/FK yollarını sınar.

**Faz 0 kabulü (2026-12-12):** gerçek veritabanı kopyasında `--sema`, `--kesif` ve `--belge=11726 --dogrula` çalıştırıldı; 11726'nın 7 kontrolü de geçti.

Firebird 2.5 dosyasını Linux'ta okumak için (yalnız kopya üzerinde):

```bash
# Firebird 2.5 gömülü araçları (resmi 2.5.9 Linux paketinden) ile yedek; -g: çöp toplama yok
gbak -b -g -user SYSDBA -pas masterkey kopya_fb25.fdb kopya.fbk
# Firebird 3 ile ODS 12'ye geri yükle ve salt-okunur yap
gbak -c kopya.fbk kopya_fb3.fdb && gfix -mode read_only kopya_fb3.fdb
```
