# SEBO Köprüsü — Faz 3 (palet fişi: yerel taslak → kontrollü SEBO gönderimi)

Durum: Faz 3 kodu hazır (sahip GO'su 2026-12-13: "GO, gönderim kapalı başlasın" · test "SEBO'nun test kopyası" · belge no "son numara + 1, otomatik" · "ayrı yeni ekran"). **Gönderim anahtarı VARSAYILAN KAPALI**; tablolar yalnız migrate.php › "SEBO Köprüsü" kartıyla kurulur. Canlı SEBO'ya yazmak için ayrıca aşağıdaki test günü listesi bitmeli ve yönetici anahtarı canlı veritabanı adıyla açmalıdır.

**Araç yükleme gönderimi (ajan 1.5.0):** aynı kuyruk ve köprü uçları modül bazlıdır (`sebo_sync_jobs.modul` = `palet_fisi` | `arac_yukleme`); her modülün kendi anahtarı (`acik` / `yukleme_acik`), kendi içerik anahtarı (`ui.sebo.gonder` / `ui.sebo.yukleme_gonder`) ve kendi yazıcısı var. Ajan yazabildiği modülleri `gonderim_al`'da bildirir; bildirmeyen eski ajan yalnız palet fişi işi alır. Ayrıntı: `docs/SEBO_ARAC_YUKLEME.md` §7.

Kapsam yalnız **yeni palet fişi oluşturma**. SEBO'daki kaydı düzeltme, silme, iptal YOK (ayrı dikey dilim).

## 1. Akış

```text
SEBO Gönderim ekranı (sebo_gonderim.php)          köprü ajanı (tools/sebo_kopru, 1.3.0)              SEBO Firebird
 taslak (bizim kartlar) ──"SEBO'ya gönder"──► kuyruk (sebo_sync_jobs)
                                               nabız: gönderim açık + hedef_db
                                               gonderim_al (db adı = hedef_db?) ──► tek transaction:
                                                                                     BELGE_NO = MAX+1, REF = GEN_ID
                                               ◄── gonderim_rezerv (REF + belge no) ─ (INSERT'ten ÖNCE)
                                                                                     INSERT başlık + detaylar
                                                                                     belge no tekil mi? değilse ROLLBACK
                                                                                     COMMIT
                                               tekrar okuma (yeni anlık görüntü) ◄── SELECT
                                               gonderim_sonuc: yazildi (+ farklar) / hata / belirsiz / yok
 fiş: eşitlendi · inceleme gerekli · gönderim hatası
```

1. Kullanıcı taslağı **bizim kartlarla** hazırlar (cari, stok ürün, ambalaj/palet stok kartı, depo). Açılır listelerde yalnız **birincil SEBO eşlemesi olan** kartlar çıkar.
2. "SEBO'ya gönder": eşlemeler ve kurallar denetlenir (`sebo_gonderim_hazirla`). Her yerel kart birincil eşlemesiyle SEBO REF'ine çevrilir; kullanıcının SEBO kullanıcı adı `USER_NAME` olur. **Varsayım YOK**: eksik eşleme / eksik kullanıcı eşlemesi / SEBO'da silinmiş kart = gönderilemez, eksikler tek tek listelenir.
3. Yük dondurulur (`gonderim_yuku`), kuyruğa iş girer; idempotency = `palet_fisi:<fiş>:<yük + gönderim no özeti>`.
4. Ajan işi alır, tek Firebird transaction'ında yazar, commit eder, **SEBO'dan tekrar okur** ve karşılaştırır. Eşitse fiş `eşitlendi`, farklıysa `inceleme gerekli` (insan bakar, "İncelendi" ile kapatır).

## 2. Kilitler (hepsi gerekli)

| Kilit | Nerede |
|---|---|
| Gönderim anahtarı açık (`sebo_gonderim_ayar.acik = 1`; varsayılan 0, yalnız yönetici) | site |
| Hedef veritabanı **dosya adı** yazılı (`hedef_db`; yol saklanmaz) | site |
| Ajanın bağlı olduğu FDB dosya adı = hedef (nabızda bildirilen VE istekteki ad) | site + ajan (ikisi ayrı ayrı) |
| Gönderen: sayfa `muhasebe.sebo_gonderim.read` + içerik `ui.sebo.gonder` (varsayılan kapalı; `since = 0`) | site |
| Birincil kart eşlemeleri + kullanıcı eşlemesi | site |
| SEBO kolon sınırları (PARTI_NO 20, ACIKLAMA 80, USER_NAME 10, ADET 6 hane …) — site ve ajan AYNI kural (`config/sebo_gonderim_ortak.php`) | site + ajan |
| Yazma yolu yalnız `config/sebo_firebird_yazici.php` › `SEBO_YAZMA_SQL` sabit deyimleri (2 INSERT, SELECT'ler; UPDATE/DELETE/DDL YOK) | ajan |

Test kopyası adı (ör. `ASYAFRESH_TEST.FDB`) hedefe yazılıyken ajan canlı `ASYAFRESH.FDB`'ye bağlıysa **hiçbir şey yazılmaz** (ekranda "✗ hedefle aynı değil").

## 3. Belge no ve REF

- `BELGE_NO` = SEBO'nun şube sayacındaki sıradaki numara (`PARAMS`, `ADI='PALET_FISI_NO'`; v701 / ajan 1.16.0: sayaç aynı transaction'da 1 ilerletilir, yoksa SEBO sıradaki belgeye aynı numarayı verirdi). Önceki kural: `BELGE_NO` = aynı şubede (`SUBE_REF`, `TRN_SUBE_REF IS NULL`) en büyük + 1 (ayar: `belge_kapsam = sube`) ya da tüm tabloda en büyük + 1 (`tum`). Test günü SEBO uygulamasının hangisini yaptığı doğrulanıp ayar ona göre seçilir.
- `REF` = `GEN_ID(GEN_IHRACATPALET, 1)` (başlık BI tetikleyicisi dolu REF'i korur); detay REF'leri tetikleyiciyle.
- INSERT'ten sonra aynı belge no'dan tam 1 kayıt var mı bakılır; değilse ROLLBACK + `kilit` hatası (yeniden denenir).
- `USER_ACT` ayarlanabilir (`Eklendi` varsayılan; izinli liste), `USER_TIME` = `CURRENT_TIMESTAMP`, `YUKLEME_REF` / `TRN_SUBE_REF` boş.

## 4. Hata ve belirsizlik

| Durum | Ne olur |
|---|---|
| Rezerv siteye ulaşmadı | Firebird transaction geri alınır (yazılmadı). İş 15 dk sonra `tekrar_dene`. |
| Firebird hatası (kilit, ağ …) | Geri alınır; `tekrar_dene` (en çok 5 deneme) ya da `kalici_hata`. Fiş `gönderim hatası` — düzeltilip yeniden gönderilebilir. |
| SEBO sayacı geride (ajan 1.11.0+) | Yazmadan ÖNCE salt okuma denetimi: `GEN_GUNCE_ID`, `GEN_IHRACATPALET(DETAY)`, `GEN_IHRACATYUKLEME(DETAY)` üreteçlerinden biri kendi tablosundaki en büyük REF'in gerisindeyse hiçbir şey yazılmaz, `kalici_hata` + açık mesaj (üreteç, değer, en büyük REF). Neden: veritabanı SEBO açıkken kopyalanmış (test kopyasında görüldü: SEBO'nun `GUNCE_BI` tetikleyicisi var olan REF'i verip `-803 PK_GUNCE` ile düşüyordu). Çözüm SEBO tarafında: SEBO kapalıyken yeniden kopyala ya da yönetici üreteci en büyük REF'e getirsin. Üreteci biz DÜZELTMEYİZ. |
| Commit sonucu bilinmiyor / sonuç siteye ulaşmadı | İş `belirsiz`; **yeniden YAZILMAZ**. Sonraki turda "kontrol": REF SEBO'da aranır → bulunursa `eşitlendi`, yoksa `gönderim hatası`. |
| Taslak düzeltildi / silindi / geri alındı | Bekleyen eski iş iptal edilir (eski yük gönderilmez). Ajan işi aldıysa geri alınamaz. |

**Okuyucu anlık görüntüsü (Faz 2'yi de etkileyen düzeltme):** PHP 8.3 pdo_firebird otomatik commit'te "commit retaining" kullanır; bağlantı ilk sorgudaki anlık görüntüde kalır ve başka bağlantıların commit'lerini görmez. Ajan 1.3.0 her turun başında ve tekrar okumadan önce okuyucuyu tazeler (`SeboTazelenebilir`). Önceki sürümlerde sürekli çalışan ajan yeni SEBO kayıtlarını artımlı okumada yeniden başlatılana kadar görmeyebiliyordu.

## 5. Ekran ve yetkiler (`sebo_gonderim.php` + `sebo_gonderim_kaydet.php`)

- Menü: Operasyon Fişleri › **SEBO Gönderim** (`muhasebe.sebo_gonderim.read`, varsayılan kapalı; yönetici açık).
- Taslak ekle/düzelt/sil: `muhasebe.sebo_gonderim.create|edit|delete`.
- SEBO'ya gönder / kuyruktan geri al / inceleme onayı: içerik `ui.sebo.gonder` (Roller › Operasyon Fişleri › SEBO Gönderim).
- Ayarlar (anahtar, hedef veritabanı, USER_ACT, belge no kapsamı, Faz 4 pilot günlük sınırı `gunluk_sinir`): yalnız yönetici.
- Tek yazma ucu `sebo_gonderim_kaydet.php` (POST + CSRF); tüm yazmalar audit (`module = sebo_gonderim`).

## 6. Kurulum (sahip)

1. migrate.php › **SEBO Köprüsü** kartı → "Faz 3 gönderim taslak tabloları ✓" (3 tablo; anahtar kapalı başlar).
2. Roller'de gerekli kullanıcılara SEBO Gönderim satırı ve "SEBO'ya gönder" içerik kutusu.
3. SEBO Eşleme ekranında gönderimde kullanılacak kartları ve kullanıcıları **birincil** olarak eşleyin.
4. Köprü programını yeni paketle güncelleyin (ajan **1.3.0**).

## 7. Test günü listesi (SEBO test kopyası)

1. SEBO sunucusunda canlı FDB'nin **kopyasını** alın (ör. `ASYAFRESH_TEST.FDB`); köprü programında veritabanı dosyasını kopyaya çevirin, "Kaydet ve bağlantıyı dene" → `veritabanı adı: ASYAFRESH_TEST.FDB`.
2. SEBO uygulamasını kopyaya bağlayıp bir palet fişini **elle** girin; SEBO'dan okuyup bakın:
   - `USER_ACT` hangi değeri alıyor (Eklendi / Kayıt / Yeni …) → Ayarlar'da aynısını seçin.
   - Belge no şube bazında mı, tüm tabloda mı artıyor → belge no kapsamı.
   - `GUNCE`'ye `PF` satırı: SEBO'nun `IHRACATPALET_AI0` tetikleyicisi yazar (`POKU('GUNCEDETAYLI')` > 0 iken) — bizim yazdığımız fiş de düşer ve ayna onu sonraki turda artımlı okur (gerçek kopyada doğrulandı, `docs/SEBO_GONDERIM_TEST.md`).
3. Ayarlar: hedef `ASYAFRESH_TEST.FDB`, anahtar AÇIK. Ekranda "bağlı: ASYAFRESH_TEST.FDB ✓".
4. Bir taslak hazırlayıp gönderin; sonraki turda `eşitlendi` + belge no görünmeli. SEBO uygulamasında (kopyada) fişi açıp alanları karşılaştırın.
5. Ağ kesintisi denemesi: gönderim sırasında site bağlantısını kesin → iş belirsiz/tekrar dene; tekrar bağlanınca çift kayıt OLMAMALI.
6. Bitince anahtarı KAPATIN. Canlıya açmak ayrı karar: hedef = canlı FDB adı, köprü programı canlı FDB'ye bağlı.

## 8. Test

```
php scripts/sebo_gonderim_smoke.php          # şema/ayar, ortak doğrulama, taslak, hazırlık, gönder, köprü ucu, yetkiler,
                                             # GERÇEK (sentetik) Firebird'e uçtan uca yazma (pdo_firebird + isql-fb varsa)
php scripts/sebo_kopru_smoke.php             # Faz 1/2 + statik: yazıcı yalnız 2 INSERT, okuma adaptöründe yazma yok
php scripts/sebo_firebird_sentetik_smoke.php
SEBO_TEST_FDB=/yol/kopya.fdb php scripts/sebo_gonderim_kopya_testi.php   # GERÇEK SEBO kopyasında kabul testi (geçici kopyaya yazar; CI'da yok)
```
