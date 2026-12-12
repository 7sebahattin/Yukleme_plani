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

İşçinin MySQL'e veri taşıma biçimi (HTTPS ile imzalı içe alma ucu mu, doğrudan MySQL bağlantısı mı) **Faz 1 GO kararıdır** (§9). Faz 0 komutu MySQL'e hiç bağlanmaz.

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
- **Açık nokta:** Projenin Türkçe BÜYÜK HARF kuralı yerel girişler içindir; SEBO'dan içe alınan değerler, uzlaştırma farkı oluşmasın diye SEBO'daki biçimiyle saklanmalı mı? → Faz 1 GO kararı (§9).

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
- Bağ kolonu **şemadaki tek kolonlu FOREIGN KEY**'den bulunur. FK yoksa adaptör tahmin etmez: `--kesif` başlık REF'ini taşıyan tamsayı kolonları **sayar** ve onay ister; teyit edilen kolon `SEBO_PALET_DETAY_BAG` ile verilir.
- **İlk tam senkron:** `REF` (birincil anahtar) aralıklarıyla sayfalı okuma.
- **Artımlı senkron (önerilen, gerçek şemada doğrulanmalı):** `USER_TIME`/`USER_ACT` benzeri güncelleme damgası kolonu varsa ve tetikleyiciyle güncelleniyorsa `damga > son_nokta - güvenlik payı` + `REF` ile okunur; periyodik uzlaştırma taraması (REF aralığı başına sayı + sağlama) kaçan güncelleme ve silmeleri yakalar. Kolonların ve tetikleyicilerin varlığı `--sema` ile gerçek veritabanında doğrulanmadan bu yaklaşım kesinleşmez.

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

## 9. Faz 1 öncesi açık GO kararları

1. **Bağlantı hedefi:** salt-okunur kopya mı, canlı sunucu + yalnız `GRANT SELECT` hesabı mı? (canlıda okuma hesabı tanımlamak SEBO tarafında yetki değişikliğidir.)
2. **İşçinin yeri ve taşıma yolu:** SEBO ağındaki Windows PC/sunucu üzerinde PHP CLI işçisi; MySQL'e HTTPS imzalı içe alma ucu mu, doğrudan MySQL bağlantısı mı?
3. **MySQL migration:** §8 taslağı + `sebo_*_map` tabloları (`migrate.php` kartıyla).
4. **Bağ kolonu:** gerçek şemada FK yoksa `--kesif` sonucunun SEBO ekranıyla teyidi.
5. **Artımlı senkron anahtarı:** `--sema` çıktısında görülecek damga kolonu/tetikleyiciye göre.
6. **Karakter seti:** `NONE` kolon varsa `SEBO_FB_KAYNAK_CHARSET` değeri; içe alınan değerlere BÜYÜK HARF kuralının uygulanıp uygulanmayacağı.
7. **Kullanıcı eşlemesi:** web `users.id` → SEBO `USER_NAME` ya da onaylı tek servis kullanıcısı.
8. **Eşleme yöntemi:** cari/stok/ambalaj/palet/şube eşleşmeleri elle mi, kod eşitliği önerisi + insan onayı mı? (varsayımla otomatik eşleme yapılmaz.)

## 10. Test ve doğrulama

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

Sentetik testin tablo/kolon adları yol haritasındaki adlardır; bağ kolonu adı (`FIS_REF`) **uydurmadır**. Sentetik testin geçmesi gerçek SEBO şemasının doğrulandığı anlamına gelmez; Faz 0 kabulü için yukarıdaki üç komutun gerçek veritabanında (ya da kopyasında) çalıştırılması gerekir.
