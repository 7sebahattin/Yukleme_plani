# SEBO Firebird ile İkiz Uygulama Yol Haritası

## Amaç

Bu plan, mevcut SEBO Firebird veritabanını kayıt otoritesi olarak korurken `Yukleme_plani` uygulamasını kademeli biçimde ikiz operasyona taşımak içindir. Hedef, ekranları topluca yeniden yazmak değil; her alanın referanslarını, kurallarını ve kayıt sonuçlarını SEBO ile doğrulayarak güvenle devreye almaktır.

İlk operasyonel kapsam Palet Fişleri'dir. Bunu zorunlu kart/veri sözlükleri, Mal Kabul ve Araç Yükleme Fişleri izler. Fatura ve muhasebe belgeleri en son ele alınır.

## Temel kararlar

1. SEBO Firebird `.FDB` dosyası operasyonel kayıt otoritesidir.
2. `Yukleme_plani` MySQL/MariaDB kullanmaya devam eder. `config/db.php` Firebird'e çevrilmez.
3. SEBO erişimi yalnız bir adaptör/worker üzerinden yapılır. Web sayfaları Firebird SQL'i doğrudan çalıştırmaz.
4. Her SEBO yazımı tek Firebird transaction'ında başlık ve detay beraber tamamlanır.
5. Her aşama önce salt-okunur karşılaştırma, sonra test yazımı, en son kontrollü canlı yazma ile ilerler.
6. Mevcut web kullanıcıları ve roller korunur. İlk aşamada yalnız web kullanıcısı → SEBO `USER_NAME` eşlemesi yapılır; kullanıcı/parola göçü yapılmaz.
7. MySQL veya Firebird şema değişikliği ancak açık onaydan sonra yapılır. Firebird işletme tablolarına ilk aşamalarda kolon eklenmez.

## Neden Palet Fişleri ilk operasyon ekranı?

SEBO'ta palet fişleri `IHRACATPALET` (başlık) ve `IHRACATPALETDETAY` (detay) tablolarında tutulur. İncelenen veride 8.220 başlık ve 8.218 detay vardır; detayı olan her başlıkta tam bir detay satırı bulunur. Bu, `palet_fisleri.php` ekranının `loading_records` + `loading_pallets` yapısına yakındır.

Palet fişi ayrıca daha sonraki araç yüklemesine `YUKLEME_REF` ile bağlanır. Bu nedenle palet fişini önce doğru kurmak, Araç Yükleme Fişleri için doğal temel oluşturur.

## Hedef mimari

```text
Yukleme_plani ekranları
        │
        ├─ MySQL: yerel kullanıcı, rol, audit, eşleme ve senkron kuyruğu
        │
        └─ SEBO adaptörü / worker
               │
               ├─ Firebird referans sözlüklerini okur
               ├─ Firebird'e transaction ile yazar
               ├─ SEBO REF ve belge numarasını geri döndürür
               └─ durum/hata kaydını MySQL kuyruğuna yazar
```

Adaptör PHP içinde bir servis sınıfı veya Firebird sürücüsü ayrı çalışan küçük bir HTTP worker olabilir. Seçim, canlı sunucuda güvenli Firebird sürücüsü olup olmadığı doğrulandıktan sonra yapılır. Adaptör arayüzü web sayfalarından bağımsız tutulur.

## Uygulama ilkeleri

- **Kod/ref önceliklidir:** cari, stok, ambalaj, palet ve şube eşleştirmesinde isim ile otomatik yazma yapılmaz.
- **İdempotent yazım:** aynı iş tekrar çalıştığında ikinci SEBO kaydı oluşmaz.
- **İzlenebilirlik:** her senkron denemesi yerel audit ve senkron günlüğünde görülür.
- **Kuyruk yaklaşımı:** SEBO erişilemezse kullanıcı kaydı kaybolmaz; iş `hata` durumunda yeniden denenir.
- **Çift yönlü silme yok:** ilk aşamada webden silme/iptal SEBO'ta otomatik uygulanmaz.
- **Kilit kuralı korunur:** yerel `yuklendi` / `locked_at` iş kuralları kaldırılmaz.
- **Türkçe büyük harf kuralı korunur:** yeni kullanıcı metinleri mevcut `tr_buyuk()` ve istemci kurallarıyla yazılır.

## Faz 0 — Hazırlık ve sınırların doğrulanması

### Amaç

Kod yazmadan önce bağlantı şekli, güvenlik sınırları ve tablo sözleşmesini kesinleştirmek.

### Yapılacaklar

1. Canlı SEBO Firebird sunucusu/dosyası için yalnız-okunur bağlantı yöntemi belirlenir.
2. Firebird karakter seti, bağlantı hesabı, ağ erişimi ve yedekleme prosedürü belgelenir; sırlar repoya yazılmaz.
3. SEBO tabloları için bir teknik sözleşme hazırlanır:
   - `CARIKART`, `STOKKART`, `AMBALAJTANIM`, `PALETTANIM`, `SUBELER`
   - `IHRACATPALET`, `IHRACATPALETDETAY`
   - sonraki faz için `IHRACATYUKLEME`, `IHRACATYUKLEMEDETAY`
4. Test kopyası veya SEBO'ın test ortamı olmadan Firebird yazma fazına geçilmez.

### Kabul kriterleri

- Firebird'e salt-okunur bağlantı kanıtlanmış olmalı.
- Yazma hesabı ve canlı dosyaya erişim henüz kullanılmamalı.
- 11726 numaralı palet fişi adaptörün örnek doğrulama kaydı olarak belgelenmeli.

## Faz 1 — Ortak referans verisi: depo, cari, stok, ambalaj ve palet

### Öncelik sırası

1. Şube/depo eşlemesi
2. Cari kartları
3. Stok kartları
4. Ambalaj ve palet tanımları
5. Kullanıcı adı eşlemesi

### Neden bu sıra?

Palet fişinin müşteri, müstahsil, ürün, kasa, palet ve şube alanlarının hepsi bu sözlüklere bağlıdır. Referansları olmayan bir fişi serbest metinle SEBO'a yazmak yanlış cari/stok bağlantısı üretir.

### MySQL tarafında eklenecek altyapı

Bu aşamada yalnız yeni eşleme/senkron tabloları eklenir; mevcut iş tabloları geriye dönük değiştirilmez.

| Tablo / alan grubu | Amaç |
|---|---|
| `sebo_sube_map` | Yerel depo adı/id ↔ SEBO `SUBELER.REF` |
| `sebo_cari_map` | Yerel `cari_kartlar.id`/kod ↔ SEBO `CARIKART.REF`/kod |
| `sebo_stok_map` | Yerel `stok_kartlar.id`/kod ↔ SEBO `STOKKART.REF`/kod |
| `sebo_ambalaj_map` | Yerel kasa stok kartı ↔ SEBO `AMBALAJTANIM.REF` |
| `sebo_palet_map` | Yerel palet stok kartı ↔ SEBO `PALETTANIM.REF` |
| `sebo_user_map` | Yerel `users.id` ↔ SEBO `USER_NAME` |
| `sebo_sync_jobs` | Kuyruk, idempotency anahtarı, deneme sayısı, hata ve zaman damgaları |

### Uygulama noktaları

- Yeni migration kartı `migrate.php` üzerinden, açık onayla ve idempotent hazırlanır.
- Veri erişimi için yeni bir `config/sebo_*.php` modülü oluşturulur.
- `cari_kartlar` ve `stok_kartlar` ekranlarında SEBO eşleşmesinin yalnız okunur rozet/görünümü gösterilir; kart yazımı ilk fazda SEBO'a gönderilmez.
- Birden fazla aday veya bulunamayan kod manuel eşleme kuyruğuna düşer.

### Kabul kriterleri

- Aktif palet fişlerinde kullanılan cari, stok, ambalaj, palet ve şube referanslarının eşleşme raporu alınır.
- Eşleşmeyenler otomatik yazıma geçmez.
- `MERKEZ` gibi depo/şube adlarının SEBO `REF` karşılığı kontrollü biçimde doğrulanır.

## Faz 2 — Palet Fişleri: salt-okunur ikiz görünüm

### Kapsam

`palet_fisleri.php` SEBO verisini gösterebilir; bu fazda Firebird'e yazma, silme veya düzenleme yoktur.

### SEBO alan eşleştirmesi

| SEBO alanı | Yerel karşılık | İşlem |
|---|---|---|
| `IHRACATPALET.REF` | `sebo_palet_ref` | Dış kimlik olarak saklanır. |
| `BELGE_NO` | `sebo_belge_no` | Yerel `loading_records.id` yerine gösterilir. |
| `TARIH`, `PARTI_NO` | `loading_records.tarih`, `parti_no` | Doğrudan eşleşir. |
| `CARI_REF` | müşteri SEBO referansı | Sözlükten çözülür. |
| `PALET_REF` | palet SEBO referansı | Sözlükten çözülür. |
| `PLT_DARA` | palet dara anlık görüntüsü | Yerelde ayrıca saklanmalıdır. |
| `ACIKLAMA`, `ACIKLAMA2` | `aciklama1`, `aciklama2` | UI etiketleri sırasıyla Açıklama-1/2 olmalıdır. |
| Detay `CARI_REF` | müstahsil SEBO referansı | Boş olabilir. |
| Detay `STOK_REF` | ürün SEBO referansı | Zorunlu eşleme. |
| Detay `AMBALAJ_REF` | kasa SEBO referansı | Zorunlu eşleme. |
| Detay `ADET`, `DARALI`, `DARA`, `SAFI` | adet, brüt, dara, net | Doğrudan eşleşir. |

### Gerekli yerel alanlar

Palet fişi için şu kalıcı dış referanslar eklenir: `sebo_palet_ref`, `sebo_palet_detay_ref`, `sebo_belge_no`, `sebo_cari_ref`, `sebo_mustahsil_ref`, `sebo_stok_ref`, `sebo_ambalaj_ref`, `sebo_palet_tanim_ref`, `sebo_sube_ref`, `sebo_yukleme_ref`.

Tarihi dara değişmesin diye `palet_dara_kg` ve `ambalaj_dara_kg` anlık görüntüleri ayrıca saklanır.

### Kabul kriterleri

- 11726 SEBO belgesi görünümde bire bir doğrulanır: belge/başlık refi 12073, detay refi 12110, 160 adet, 643 daralı, 69 dara, 574 safi.
- SEBO ve web listesinde belge no, tarih, parti, cari, ürün, ambalaj, palet ve dört ağırlık/adet değeri eşit görünür.
- Yerel palet numarası, `size`, `sira_no`, `islendi` ve `pallet_materials` alanları SEBO karşılığı olmadığı için açıkça “yerel ek bilgi” olarak işaretlenir.

## Faz 3 — Palet Fişleri: kontrollü yazma pilotu

### Kapsam

Yalnız yeni palet fişi oluşturma. Düzenleme, silme ve iptal kapalı kalır.

### Adaptör işlemi

1. Kuyruk işi referansların tam olduğunu doğrular.
2. Firebird transaction açılır.
3. `IHRACATPALET` başlığı eklenir; Firebird `REF` üreteci kullanılır.
4. Tek `IHRACATPALETDETAY` satırı eklenir.
5. Transaction commit edilir.
6. SEBO `REF` ve belge no yerel kayda yazılır; iş `yazildi` olur.
7. Hata oluşursa Firebird transaction geri alınır; iş hatası ve güvenli hata özeti kaydedilir.

### Zorunlu kontroller

- Aynı idempotency anahtarı ikinci kez çalışırsa yeni SEBO belgesi oluşmamalı.
- SEBO belge numarası yerel kimlikten türetilmemeli; SEBO numaralama kuralı kullanılmalı.
- SEBO `USER_NAME`, `USER_ACT`, `USER_TIME` alanları adaptör üzerinden yazılmalı.
- SEBO tetikleyicilerinin günce ve silme davranışı test kopyasında kontrol edilmeli.

### Kabul kriterleri

- Test ortamında yeni fiş SEBO Pro ekranında görünür.
- Başlık/detay referansları, ağırlıklar ve kart bağlantıları SEBO ekranından doğrulanır.
- Eşleşmeyen bir kartla yazma denemesi SEBO'a hiçbir kayıt bırakmadan reddedilir.

## Faz 4 — Mal Kabul / Kantar

### Neden Palet Fişlerinden sonra?

Mal Kabul; üretici, ürün, ambalaj, depo ve tartım ortak sözlüklerini tekrar kullanır, fakat giriş/çıkış ve stok etkisi daha geniştir. Palet fişi pilotu bu sözlüklerin, dara hesaplarının ve adaptör kuyruğunun doğru çalıştığını kanıtlar.

### Kapsam sırası

1. Salt-okunur fiş listesi ve detay görünümü
2. Cari/stok/depo eşleştirme raporu
3. Yeni fiş yazma pilotu
4. Düzenleme/iptal
5. Stok hareketi ve ilgili raporların uzlaşması

## Faz 5 — Araç Yükleme Fişleri

### Bağlantı

SEBO'ta palet fişi `YUKLEME_REF` ile `IHRACATYUKLEME.REF` kaydına bağlanır. İncelenen veride 6.007 palet fişi bu bağlantıya sahiptir. Araç yükleme, Palet Fişlerinden sonra ele alınmalıdır.

### Kapsam

- Tarih, parti, cari, plaka, dorse, şoför, telefon, nakliyeci, depo/şube ve açıklamalar
- Palet fişlerini güvenli biçimde seçme ve `YUKLEME_REF` ile bağlama
- Toplam adet, daralı, dara ve safi değerlerinin paletlerden hesapla/uzlaştırması
- Araç yüklemesini değiştirme veya iptal etmenin bağlı paletlere etkisinin test edilmesi

## Faz 6 — Faturalar ve finansal hareketler

Alış/satış faturaları, cari hareketler, KDV, vade, tahsilat ve muhasebe bağlantıları en son gelir. Bu alanlarda resmi belge ve finansal etki bulunduğundan, ilk entegrasyon fazlarının veri/kimlik/işlem güvenilirliği kanıtlanmadan yazma açılmaz.

Önerilen sıra: salt-okunur listeler → detay eşlemesi → test ortamında yeni belge → muhasebe/cari uzlaşması → kontrollü canlı yazma.

## Kullanıcılar ve yetkiler

Kullanıcı tanımlarını Firebird'den taşımak bu projenin ilk işi değildir. `Yukleme_plani`nin mevcut `users`, roller, depo kapsamı, CSRF ve audit yapısı korunur.

İlk fazda gereken tek bağlantı aşağıdaki eşlemedir:

```text
Yukleme_plani users.id  →  SEBO USER_NAME
```

Bu eşleme yoksa adaptör yazmayı durdurmalı veya açıkça tanımlanmış servis kullanıcısını kullanmalıdır. SEBO kullanıcı/parolası, web uygulaması kullanıcı parolasıyla birleştirilmez.

## Her faz için zorunlu teslim döngüsü

Her faz tek PR/commit dizisi olarak ele alınır. Bir sonraki faza geçmeden aşağıdaki kontrol listesi tamamlanır:

1. Kapsam ve etkilenen tablolar dokümante edildi.
2. Yeni migration yalnız açık onayla, idempotent olarak eklendi.
3. Salt-okunur karşılaştırma çıktısı alındı.
4. Normal, eksik eşleşme ve tekrar deneme senaryoları için smoke test yazıldı.
5. Test ortamında bir örnek yazım ve SEBO ekran doğrulaması yapıldı.
6. Hata/geri alma davranışı gözlendi.
7. Yetki, audit, Türkçe büyük harf ve mobil görünüm kontrolleri tamamlandı.
8. Sonuç ve bilinen sınırlamalar `docs/` altına kaydedildi.

Toplu geliştirme yapıp en sonda test etmek yasaktır. Her modül kendi doğrulamasını geçmeden sonraki modüle başlanmaz.

## Claude Code için çalışma biçimi

1. Bu dosyayı ve kökteki `CLAUDE.md` dosyasını önce oku.
2. Yalnız sıradaki fazın kapsamındaki dosyalara dokun.
3. İlgili modül skill'i varsa, değişiklikten önce o skill'i oku.
4. Kullanıcı açıkça “GO” demeden migration çalıştırma veya canlı SEBO'a yazma ekleme.
5. Her değişiklikte ilgili smoke testleri çalıştır; sonucu ve açık riskleri bildir.
6. Faz tamamlanınca sonraki fazı kendiliğinden başlatma; kabul ve yönlendirme iste.

## İlk uygulama görevi

**Faz 0 için ilk görev:** Firebird'e salt-okunur bağlanabilen, sır saklamayan bir adaptör arayüzü tasarlamak; `IHRACATPALET` ve `IHRACATPALETDETAY` için 11726 numaralı belgeyi döndüren bir okuma denemesi ile teknik bağlantıyı kanıtlamak. Bu görevde MySQL migration'ı, Firebird yazma işlemi veya mevcut Palet Fişleri arayüzünde davranış değişikliği yapılmaz.
