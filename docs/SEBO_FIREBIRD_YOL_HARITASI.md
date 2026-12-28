# SEBO Firebird ile Çift Veritabanlı İkiz Uygulama Yol Haritası

## Amaç

Bu çalışma bir veri tabanı geçişi değildir. Aktif SEBO Firebird sistemi kayıt otoritesi olarak kalırken, `Yukleme_plani` aynı operasyonların ikiz uygulaması olur. İki veri tabanı birlikte kullanılır ve kayıtlar kurallı biçimde eşlenir.

Hedef çalışma şekli şudur:

1. SEBO'da oluşan veya değişen kayıt, kısa gecikmeyle `Yukleme_plani` ekranında görünür.
2. `Yukleme_plani` tarafında kullanıcı önce taslak/yerel kayıt üzerinde çalışır.
3. Yetkili kullanıcı açıkça **SEBO'ya gönder** dediğinde seçilen işlem çevirici üzerinden SEBO'ya yazılır.
4. SEBO işlemi başarıyla tamamlanırsa SEBO'nun ürettiği referans ve belge numarası yerel kayda işlenir; ardından SEBO'dan tekrar okunarak iki taraf uzlaştırılır.

SEBO tarafı her zaman sabit ve üstün kaynaktır. `Yukleme_plani`, SEBO verisini sessizce ezmez veya SEBO'nun yerine belge numarası üretmez.

İlk operasyonel kapsam Palet Fişleri'dir. Ortak kartlar ve eşlemeler, Palet Fişleri, Mal Kabul/Kantar, Araç Yükleme ve en son faturalar sırasıyla ele alınır.

## Çalışma modeli

```text
SEBO Firebird ──okuma/senkron──► Yukleme_plani MySQL
      ▲                                  │
      │                                  ├─ ikiz ekranlar, kullanıcı, rol ve audit
      │                                  ├─ taslak / gönderim bekliyor / eşitlendi durumu
      │                                  └─ gönderim kuyruğu
      │
      └──── yetkili "SEBO'ya gönder" ────┘
              (kontrollü çevirici)
```

### Veri sahipliği

| Veri türü | Kayıt otoritesi | Yukleme_plani davranışı |
|---|---|---|
| SEBO'dan içe alınmış fiş ve kartlar | SEBO Firebird | Görüntüler; yerel kopya SEBO'dan güncellenir. |
| Yerelde hazırlanmış, henüz gönderilmemiş kayıt | Yukleme_plani MySQL | Taslak veya gönderim bekliyor durumunda tutulur. |
| SEBO'ya başarıyla gönderilmiş yerel kayıt | SEBO Firebird | SEBO `REF` ve belge numarasıyla yeniden okunur, yerel kopya uzlaştırılır. |
| Kullanıcı, rol, web oturumu ve web audit kaydı | Yukleme_plani MySQL | Yerelde kalır; yalnız kullanıcı adı eşlemesi yapılır. |

Bu ayrım aynı kaydın iki tarafta birbirinden bağımsız değiştirilmesini önler. SEBO'da değişen kayıt ile yerelde gönderim bekleyen taslak çakışırsa otomatik birleştirme yapılmaz; kayıt `çakışma` durumuna alınır ve kullanıcıya gösterilir.

### Eşzamanlılık beklentisi

İlk sürümde Firebird'den MySQL'e kısa aralıklı worker/polling ile senkron yapılır. Hedef, ekranlarda dakika düzeyinde değil saniyeler–kısa dakikalar düzeyinde güncel veri sağlamaktır. Kesin anlık bildirim gerekiyorsa, SEBO tarafında onaylı bir olay/günce altyapısı ayrıca değerlendirilir; mevcut Firebird tablolarına izinsiz trigger veya kolon eklenmez.

Her senkron işinde zaman damgası ile `REF` birlikte izlenir. Periyodik uzlaştırma taraması da yapılır; böylece kaçan güncelleme, silme veya bağlantı kesintisi görünür olur.

## Temel kararlar ve güvenlik sınırları

1. SEBO Firebird `.FDB` dosyası ve canlı SEBO sistemi kayıt otoritesidir; emekliye ayırma veya toplu taşıma hedeflenmez.
2. `Yukleme_plani` MySQL/MariaDB ile çalışmaya devam eder. `config/db.php` Firebird'e çevrilmez.
3. Firebird erişimi sadece bir SEBO adaptörü/worker üzerinden sağlanır. Web sayfaları doğrudan Firebird SQL'i çalıştırmaz.
4. SEBO yazımı sadece açık kullanıcı eylemi, yetki kontrolü ve gönderim kuyruğu üzerinden yapılır. Normal form kaydetme eylemi Firebird'e otomatik yazmaz.
5. Her SEBO yazımı başlık ve detayları kapsayan tek Firebird transaction'ında tamamlanır. Başarısız işlem geri alınır.
6. Adaptörün başarılı dönüşü tek doğrulama kanıtı sayılmaz; SEBO kaydı tekrar okunur ve yereldeki görünüm onunla uzlaştırılır.
7. Çift yönlü silme, düzenleme ve iptal ilk pilotta kapalıdır. Bunlar ayrı ayrı tasarlanıp test edilir.
8. Mevcut web kullanıcıları, roller, CSRF ve audit yapısı korunur. Kullanıcı/parola göçü yapılmaz.
9. MySQL veya Firebird şema değişikliği yalnız açık **GO** onayıyla uygulanır. Firebird işletme tablolarına ilk aşamalarda kolon eklenmez.
10. FDB dosyası, yedekler, bağlantı dizgeleri ve parolalar repoya veya commit'e girmez.

## Çevirici ve senkron sözleşmesi

Çevirici iki ayrı yönü olan bir adaptördür; tek seferlik bir dönüştürme aracı değildir.

### SEBO → Yukleme_plani

- Referans kartları ve operasyon fişleri Firebird'den okunur.
- Her kayıt için SEBO `REF`, belge numarası, kaynak güncelleme bilgisi ve son senkron zamanı saklanır.
- Yerel görünüm, kaynak kaydı güncelledikçe güncellenir.
- Eşleşemeyen kart veya okunamayan kayıt hata/inceleme kuyruğuna düşer; tahmin ile başka cari ya da stok seçilmez.

### Yukleme_plani → SEBO

- Kullanıcı kaydı önce yerelde oluşturur veya düzenler; durum `taslak` olur.
- Yetkili kullanıcı **SEBO'ya gönder** eylemini seçtiğinde ön kontroller, eşlemeler ve idempotency anahtarı doğrulanır.
- Çevirici Firebird transaction'ını açar, SEBO'nun numaralandırma ve trigger kurallarını kullanır, sonra commit eder.
- Dönen SEBO `REF`/belge numarası ve iş sonucu yereldeki gönderim kaydına yazılır.
- Worker aynı kaydı tekrar okur; SEBO görünümü yerelde `eşitlendi` durumunda gösterilir.

### Zorunlu korumalar

- **İdempotency:** Aynı gönderim iki kez çalışırsa ikinci SEBO belgesi oluşmaz.
- **Kuyruk ve tekrar deneme:** Bağlantı hatasında kullanıcı verisi kaybolmaz. Deneme sayısı, güvenli hata özeti ve zamanlar kaydedilir.
- **Çakışma yönetimi:** Kaynak sürümü/güncelleme zamanı değişmişse bekleyen yerel taslak otomatik gönderilmez.
- **İzlenebilirlik:** Her içe alma, gönderim, hata ve uzlaştırma yerel audit kaydında görünür.
- **Yetki:** Gönderim eylemi yeni, varsayılan-kapalı bir izinle korunur.
- **Geri dönüş:** Firebird commit edilmeden hiçbir SEBO değişikliği kalmaz; commit sonrası teknik hata yaşanırsa kayıt, tekrar sorgulanarak bulunur; körlemesine yeniden yazılmaz.

## Modül geliştirme döngüsü

Her modül aşağıdaki sırayla, bir sonraki adıma geçmeden tamamlanır:

1. **Alanı seç:** Örneğin Palet Fişleri.
2. **Yerel uygulamayı incele:** İlgili PHP sayfaları, çekirdek dosyaları, MySQL tabloları, roller, audit ve testler okunur.
3. **SEBO karşılığını bul:** İlgili Firebird tabloları, alanlar, trigger'lar, ilişkiler ve belge örnekleri doğrulanır. Alanın anlamı belirsizse kullanıcıdan ekran görüntüsü veya örnek belge istenir.
4. **Eşleme sözleşmesini yaz:** Her alan için kaynak, hedef, zorunluluk, dönüştürme kuralı ve sahiplik belirtilir.
5. **Eksik yerel modeli tasarla:** Gerekli MySQL tablo/alanları, dış referanslar, sync durumları ve eşleme tabloları belirlenir. Migration yalnız açık **GO** ile uygulanır.
6. **Önce içe alma ekranını yap:** SEBO'daki gerçek kayıt yerel listede ve detayda karşılaştırılabilir görünür.
7. **Sonra yerel taslak ve gönderimi yap:** Önce otomatik test/test kopyası, ardından kullanıcı kontrollü SEBO gönderimi açılır.
8. **Kullanıcı kabul testi ve gözlem:** Yalnız tamamlanan modül seçilmiş gerçek örneklerle izlenir, iki taraf uzlaştırılır.
9. **Kabul veya düzeltme:** Açık hata yoksa modül kabul edilir; ancak bundan sonra sıradaki modüle geçilir.

Toplu geliştirme yapıp en sonda test etmek yasaktır. Her dikey dilim kendi içe alma, gönderim ve uzlaştırma kontrollerini geçmelidir.

## Faz 0 — Hazırlık, bağlantı ve sözleşme

### Amaç

SEBO'ya dokunmadan, güvenli bağlantı yöntemini ve çift yönlü akışın teknik sözleşmesini kanıtlamak.

### Yapılacaklar

1. Canlı veya test SEBO Firebird kaynağı için salt-okunur bağlantı yöntemi doğrulanır.
2. Firebird karakter seti, sürücü seçimi, ağ erişimi, yedekleme ve sır yönetimi belgelenir; sırlar repoya yazılmaz.
3. Aşağıdaki tablolar için teknik okuma sözleşmesi hazırlanır:
   - `CARIKART`, `STOKKART`, `AMBALAJTANIM`, `PALETTANIM`, `SUBELER`
   - `IHRACATPALET`, `IHRACATPALETDETAY`
   - sonraki fazlar için `IHRACATYUKLEME`, `IHRACATYUKLEMEDETAY`
4. Adaptör arayüzü, gönderim kuyruğu ve senkron durum modeli tasarlanır; Firebird'e yazma yapılmaz.
5. 11726 numaralı palet fişi ile salt-okunur bağlantı ve alan doğrulaması yapılır.

### Durum (2026-12)

Kod tarafı hazır; **2026-12-12'de gerçek veritabanı kopyasında (Firebird 2.5) 11726 bire bir doğrulandı.** Bağ kolonu `BELGE_REF` (SEBO tetikleyicisinden), artımlı senkron kaynağı SEBO'nun `GUNCE` günlüğü, sahip kararları ve köprü ajanı önerisi teknik notta. Teknik ayrıntı, bağlantı/sır yönetimi, durum modeli, MySQL şema taslağı ve Faz 1 GO listesi: `docs/SEBO_FAZ0_TEKNIK.md`. Adaptör `config/sebo_firebird.php` (salt-okunur), yön/durum sözleşmesi `config/sebo_senkron.php`, komut `php scripts/sebo_palet_oku.php --belge=11726 --dogrula`.

### Kabul kriterleri

- Firebird'e salt-okunur erişim kanıtlanmıştır.
- 11726 için başlık/detay, `REF`, belge numarası, adet ve ağırlıklar okunabilmektedir.
- Firebird yazma hesabı veya canlı dosyaya yazma bu fazda kullanılmamıştır.
- İlk tam senkron ve artımlı senkron için uygulanabilir anahtar/tarih yaklaşımı belgelenmiştir.

## Faz 1 — Ortak referans verisi ve senkron temeli

> **Durum (2026-12-12):** Faz 1 kodu hazır — ayrıntı `docs/SEBO_FAZ1_KOPRU.md`. Aşağıdaki 6 ayrı `sebo_*_map` tablosu yerine tek `sebo_esleme` tablosu (tür kolonuyla) kullanıldı; gerekçe orada.

### Öncelik sırası

1. Şube/depo eşlemesi
2. Cari kartları
3. Stok kartları
4. Ambalaj ve palet tanımları
5. Kullanıcı adı eşlemesi

Palet fişindeki müşteri, müstahsil, ürün, kasa, palet ve şube bu sözlüklere bağlıdır. Referans eşleşmeden serbest metinle SEBO belgesi yazılmaz.

### MySQL tarafında gerekli altyapı

| Tablo / alan grubu | Amaç |
|---|---|
| `sebo_sube_map` | Yerel depo/id ↔ SEBO `SUBELER.REF` |
| `sebo_cari_map` | Yerel `cari_kartlar.id`/kod ↔ SEBO `CARIKART.REF`/kod |
| `sebo_stok_map` | Yerel `stok_kartlar.id`/kod ↔ SEBO `STOKKART.REF`/kod |
| `sebo_ambalaj_map` | Yerel kasa stok kartı ↔ SEBO `AMBALAJTANIM.REF` |
| `sebo_palet_map` | Yerel palet stok kartı ↔ SEBO `PALETTANIM.REF` |
| `sebo_user_map` | Yerel `users.id` ↔ SEBO `USER_NAME` |
| `sebo_sync_jobs` | İçe alma/gönderim kuyruğu, idempotency anahtarı, durum, deneme, hata ve zaman damgaları |
| `sebo_sync_state` | Tablo/kapsam bazlı son güvenli okuma noktası ve uzlaştırma zamanı |

Bu yapılar yalnız açık **GO** ile idempotent migration olarak eklenir. Mevcut iş tablolarına eklenen alanlar, hangi modülün gerektirdiği kesinleştikten sonra ayrıca onaylanır.

### Kabul kriterleri

- Aktif palet fişlerinde kullanılan cari, stok, ambalaj, palet ve şube referanslarının eşleşme raporu alınmıştır.
- Eşleşmeyen kayıtlar gönderime kapalıdır.
- Kullanıcı → `USER_NAME` eşleşmesi olmadan gönderim yapılamaz veya açıkça onaylı servis kullanıcısı gerekir.

## Faz 2 — Palet Fişleri: SEBO'dan yerel ikiz görünüm

> **Uygulama durumu (2026-12-13):** Faz 2 ayrı salt okunur ayna tablolarıyla (`sebo_palet_fisleri` / `sebo_palet_detaylari`) ve ayrı ekranla (`sebo_palet_fisleri.php`) uygulandı; aşağıdaki "yerel alanlar" önerisi yerine `loading_pallets`'a kolon EKLENMEDİ. Ayrıntı ve doğrulama: `docs/SEBO_FAZ2_PALET.md`.

### Kapsam

`palet_fisleri.php`, SEBO'dan içe alınan palet fişlerini mevcut yerel palet fişi yapısında, SEBO dış kimlikleri ve senkron durumu ile görünür kılar. Bu fazda Firebird'e yazma, silme veya düzenleme yoktur.

### SEBO alan eşleştirmesi

| SEBO alanı | Yerel karşılık | Kural |
|---|---|---|
| `IHRACATPALET.REF` | `sebo_palet_ref` | Değişmez dış kimlik; eşleştirmenin anahtarıdır. |
| `BELGE_NO` | `sebo_belge_no` | Yerel id değildir; SEBO'nun belge numarasıdır. |
| `TARIH`, `PARTI_NO` | `loading_records.tarih`, `parti_no` | Doğrudan eşleşir. |
| `CARI_REF` | müşteri SEBO referansı | Sözlük eşlemesinden çözülür. |
| `PALET_REF` | palet SEBO referansı | Sözlük eşlemesinden çözülür. |
| `PLT_DARA` | palet dara anlık görüntüsü | Kart darası değişse bile fiş geçmişi korunur. |
| `ACIKLAMA`, `ACIKLAMA2` | `aciklama1`, `aciklama2` | Anlam ve etiket ekran görüntüsüyle doğrulanır. |
| Detay `CARI_REF` | müstahsil SEBO referansı | Boş olabilen alan olarak işlenir. |
| Detay `STOK_REF` | ürün SEBO referansı | Zorunlu eşleme. |
| Detay `AMBALAJ_REF` | kasa SEBO referansı | Zorunlu eşleme. |
| Detay `ADET`, `DARALI`, `DARA`, `SAFI` | adet, brüt, dara, net | Değerler dönüştürülmeden karşılaştırılır. |

### Gerekli yerel alanlar

Palet fişi için şu dış referanslar gerekir: `sebo_palet_ref`, `sebo_palet_detay_ref`, `sebo_belge_no`, `sebo_cari_ref`, `sebo_mustahsil_ref`, `sebo_stok_ref`, `sebo_ambalaj_ref`, `sebo_palet_tanim_ref`, `sebo_sube_ref`, `sebo_yukleme_ref`.

`palet_dara_kg` ve `ambalaj_dara_kg` anlık görüntü olarak saklanır. Her satır ayrıca `sebo_sync_status`, `sebo_source_updated_at`, `sebo_last_synced_at` benzeri bir senkron görünürlüğüne sahip olur; kesin alan adları migration tasarımında belirlenir.

### Kabul kriterleri

- 11726 SEBO belgesi yerel görünümde bire bir doğrulanır: başlık `REF` 12073, detay `REF` 12110, 160 adet, 643 daralı, 69 dara, 574 safi.
- SEBO ve yerel listede belge no, tarih, parti, cari, ürün, ambalaj, palet ve dört ölçüm aynı görünür.
- Yerel karşılığı olmayan alanlar açıkça `yerel ek bilgi` olarak işaretlenir; veri kaybı gizlenmez.

## Faz 3 — Palet Fişleri: yerel taslak ve kontrollü SEBO gönderimi

> **Durum (2026-12-13):** Faz 3 kodu hazır, gönderim anahtarı KAPALI başlar — ayrıntı, kilitler ve test günü listesi `docs/SEBO_FAZ3_GONDERIM.md`. Belge no = SEBO'daki son numara + 1 (şube ya da tüm tablo kapsamı ayarlı); ilk deneme SEBO'nun test kopyasında yapılacak.

### Kapsam

Yalnız yeni palet fişi oluşturma pilotu. Başarılı SEBO gönderimi olmadan kayıt `eşitlendi` sayılmaz. Düzenleme, silme ve iptal sonraki bir dikey dilimdir.

### Kullanıcı akışı

1. Kullanıcı palet fişini `Yukleme_plani`nda kaydeder; kayıt `taslak` durumundadır.
2. Sistem zorunlu eşlemeleri, yetkiyi, hesaplamaları ve olası SEBO çakışmasını kontrol eder.
3. Yetkili kullanıcı **SEBO'ya gönder** düğmesini seçer ve onay verir.
4. Çevirici Firebird transaction'ında `IHRACATPALET` başlığını ve `IHRACATPALETDETAY` satırını yazar.
5. Commit sonrasında SEBO'nun ürettiği `REF` ve belge numarası yerel kayda alınır.
6. Aynı belge SEBO'dan tekrar okunur; alanlar eşitse kayıt `eşitlendi`, değilse `inceleme gerekli` olur.

### Zorunlu kontroller

- Aynı idempotency anahtarı ikinci kez çalışırsa yeni SEBO belgesi oluşmaz.
- SEBO belge numarası yerel id'den türetilmez; SEBO numaralama kuralı kullanılır.
- SEBO `USER_NAME`, `USER_ACT`, `USER_TIME` alanları onaylı adaptör kuralına uygun yazılır.
- Firebird trigger'larının günce ve silme davranışı önce test kopyasında doğrulanır.
- Eşleşmeyen kartla, eksik kullanıcı eşlemesiyle veya çakışmış kaynak sürümüyle yazma reddedilir; SEBO'da yarım kayıt kalmaz.

### Kabul kriterleri

- Test ortamında yeni fiş SEBO ekranında görünür.
- Başlık/detay referansları, ağırlıklar ve kart bağlantıları iki tarafta eşittir.
- Yenileme/senkron sonrasında SEBO kaynaklı görünüm yerel taslağın yerine geçer.
- Kullanıcı testinde hata, tekrar gönderim, ağ kesintisi ve çakışma senaryoları anlaşılır durumda görülür.

## Faz 4 — Palet Fişleri kullanıcı kabul testi ve izleme

> **Durum (2026-12-13):** Faz 4 kodu hazır. SEBO İzleme ekranı (`sebo_izleme.php`) göstergeleri, fark raporunu (gönderilen yük ↔ SEBO aynası), farkın açıklanmasını, durum uzlaştırmasını ve kabul ölçütünü sağlar. Pilot günlük gönderim sınırı Faz 3 ayarına eklendi. Ayrıntı: `docs/SEBO_FAZ4_IZLEME.md`. Kabul, gerçek pilot döneminden sonra sahip tarafından verilir.

Pilot yalnız seçilen kullanıcılar ve belirlenmiş belgelerle açılır. İzlenecek göstergeler:

- içe alma gecikmesi ve başarısız senkron sayısı,
- gönderim başarısı, tekrar deneme ve çakışma oranı,
- SEBO/Yukleme_plani ağırlık ve referans farkı,
- kullanıcıların hata mesajı ve geri alma ihtiyacı.

Bir dönem boyunca fark raporu sıfır veya açıklanmış durumda kalmadan sonraki modülün canlı gönderimi açılmaz.

## Sonraki modül sırası

> **Durum (2026-12-13):** SEBO kopyasında Mal Kabul / Kantar tabloları (`MALKABULFISI`, `KANTARFISI`) **boş** çıktı; gelen mal SEBO'da Stok Giriş Fişi ile giriliyor. Sahip kararıyla sıradaki modül **Araç Yükleme** oldu; ilk adımı (SEBO'dan salt okunur ayna + tutarlılık denetimi) hazır — `docs/SEBO_ARAC_YUKLEME.md`. Gönderimi (sahip GO'su 2026-12-13) yazıldı: ayrı `yukleme_acik` anahtarı VARSAYILAN KAPALI, hedef = test kopyası kilidi; palet pilotu kabul edilmeden açılmaz — `docs/SEBO_ARAC_YUKLEME.md` §7.

1. **Mal Kabul / Kantar:** Ortak cari, stok, ambalaj ve depo sözlüklerini yeniden kullanır; stok etkisi nedeniyle Palet Fişleri pilotundan sonra ele alınır.
2. **Araç Yükleme:** SEBO palet fişini `YUKLEME_REF` ile araç yükleme kaydına bağlar. Palet referansları güvenilir olmadan başlanmaz.
3. **Faturalar ve finansal hareketler:** Cari, KDV, vade ve muhasebe etkileri sebebiyle en son ele alınır.

Her modül için aynı döngü uygulanır: yerel dosyayı incele → SEBO karşılığını doğrula → eksik modeli tasarla → içe alma → taslak → kontrollü gönderim → kullanıcı testi → uzlaştırma.

## Durum ve kalan iş (2026-12-14, v654)

**Kodu bitenler (canlıda, anahtarlar KAPALI):** Faz 0 (bağlantı, 11726 doğrulaması) · Faz 1 (köprü ajanı + SEBO Köprü programı, kart eşleme ekranı) · Faz 2 (palet fişi aynası) · Araç yükleme aynası (+ tutarlılık denetimi) · Faz 3 (yeni palet fişi gönderimi) · araç yükleme gönderimi · Faz 4 (İzleme: göstergeler, fark raporu, açıklama, pilot günlük sınırı). Menüde kendi **SEBO** grubu (v654). **İhracat faturası + maliyet aynası** (v655, salt okunur; ajan 1.6.0; `docs/SEBO_IHRACAT_FATURA.md`). Düzelt / sil / iptal hiçbir modülde YOK.

**A — Devreye alma (kod yok; sahip/operatör işi, sıra önemli):**
1. migrate.php › "SEBO Köprüsü" kartı (canlı; test sitesi otomatik güncellenmiyor — v643'te kaldı, webhook teslimatına bakılmalı).
2. SEBO bilgisayarında SEBO Köprü programı + ajan 1.6.0; köprü "çalış" → kart, palet, yükleme ve ihracat faturası aynaları dolar (İzleme › köprü göstergeleri yeşil).
3. Eşleme (SEBO Eşleme): kullanıcı → SEBO USER_NAME, şube, depo, cari, stok, ambalaj, palet. Eksik kart SEBO'ya göre kendiliğinden açılır (v760; önceki karar: yalnız öneri).
4. SEBO'nun **yazılabilir test kopyası** (ör. `ASYAFRESH_TEST.FDB`) ajanın bağlandığı veritabanı olur; Gönderim › Ayarlar'da hedef veritabanı = bu ad.

**B — Pilot ve kabul (Faz 4 kuralı):**
1. Test kopyasında palet gönderimi: normal fiş, eksik eşleme, ağ kesintisi (belirsiz → kontrol), çift gönderim, çakışma senaryoları; SEBO ekranında fiş açılıp karşılaştırılır.
2. Canlı SEBO'da pilot: seçilen kullanıcı(lar), günlük sınır (ör. 5), bir dönem fark raporu sıfır ya da açıklanmış → sahip kabulü.
3. Aynısı araç yükleme gönderimi için (palet pilotu kabul edilmeden açılmaz).

**C — Kodu yazılmamış dilimler (her biri ayrı GO; öneri sırası):**
1. **Yerel Palet Fişleri ↔ SEBO Gönderim birleşimi:** bugün SEBO'ya gidecek taslak SEBO Gönderim ekranında ayrıca girilir; operasyonun kullandığı `palet_fisleri.php` kaydından "SEBO'ya gönder" taslağı üretmek (çift giriş biter). Karar sahipte: hangi ekran ana giriş olacak.
2. **Düzelt / iptal dilimi (palet fişi):** SEBO'da eşitlenmiş fişi düzeltme/iptal — SEBO tetikleyicileri ve GUNCE davranışı test kopyasında önce doğrulanır; silme en son.
3. **Stok Giriş Fişi aynası** (SEBO'da gelen mal Mal Kabul/Kantar değil Stok Giriş Fişi ile giriliyor): önce salt okunur ayna + tutarlılık, sonra gönderim.
4. **Faturalar ve finansal hareketler:** ihracat faturası + maliyet **aynası** yapıldı (v655, salt okunur). Fatura GÖNDERİMİ ve diğer finansal hareketler en son (cari, KDV, vade, muhasebe etkisi). **Sahip kararı (2026-12-14):** eski Maliyet modülüne dokunulmaz; maliyet SEBO yapısına göre SEBO grubunda yeniden kurulur. Adım 1 (SEBO maliyet kurallarının gerçek veride yeniden üretilmesi) bitti — `docs/SEBO_MALIYET_COZUMLEME.md`. Gönderim testleri en sonda, tüm modüller birlikte.
5. Operasyonel: köprü/ajan kesintisinde uyarı (nabız yaşı eşiği aşılınca ana sayfa rozeti / bildirim).

## Kullanıcılar ve yetkiler

Kullanıcı tanımları Firebird'den taşınmaz. `Yukleme_plani`nin mevcut `users`, roller, depo kapsamı, CSRF ve audit yapısı korunur.

İlk fazdaki bağlantı:

```text
Yukleme_plani users.id  →  SEBO USER_NAME
```

Gönderim izni varsayılan kapalıdır. Eşleme yoksa adaptör yazmayı durdurur veya yalnız açıkça onaylanmış servis kullanıcısını kullanır. SEBO kullanıcı/parolası web uygulaması kullanıcı parolasıyla birleştirilmez.

## Her dikey dilim için teslim kontrol listesi

1. Kapsam, sahiplik ve etkilenen tablolar dokümante edildi.
2. Yerel kod ve ilgili modül skill'i incelendi.
3. SEBO tablosu, alanları, trigger'ları ve örnek belgesi doğrulandı.
4. Eksik MySQL modelinin migration taslağı hazırlandı; uygulama için açık **GO** alındı.
5. Salt-okunur içe alma ve karşılaştırma testi yazıldı.
6. Taslak, yetki, eksik eşleme, tekrar gönderim, bağlantı hatası ve çakışma testleri yazıldı.
7. Test ortamında kontrollü SEBO gönderimi ve tekrar okuma doğrulandı.
8. Kullanıcı kabul testi ve fark/uzlaştırma raporu tamamlandı.
9. Sonuç, açık risk ve geri alma yöntemi `docs/` altında kaydedildi.

## Claude Code için çalışma biçimi

1. Önce bu dosyayı ve kökteki `CLAUDE.md` dosyasını oku.
2. Yalnız sıradaki dikey dilimin kapsamındaki dosyalara dokun.
3. İlgili modül skill'i varsa, değişiklikten önce oku.
4. Kullanıcı açıkça **GO** demeden migration çalıştırma, Firebird işletme tablolarını değiştirme veya canlı SEBO'ya yazma açma.
5. Her değişiklikte ilgili smoke testleri çalıştır; sonucu, eşleşme farkını ve açık riski bildir.
6. Bir dikey dilim kabul edilmeden sonraki modüle kendiliğinden başlama.

## Claude Code başlangıç promptu

```text
Yukleme_plani deposunda `docs/sebo-firebird-roadmap` dalında çalış.

Hedef, SEBO Firebird sistemini değiştirmek veya emekli etmek değildir. SEBO kayıt otoritesi olarak kalacak; Yukleme_plani onun çift veritabanlı ikiz uygulaması olacaktır. SEBO'da oluşan/değişen kayıtlar Yukleme_plani MySQL tarafında görünmeli; Yukleme_plani'nda hazırlanan kayıtlar ise yalnız yetkili kullanıcının açık "SEBO'ya gönder" eylemiyle, kontrollü çevirici üzerinden SEBO'ya yazılmalıdır. Başarılı yazımdan sonra SEBO tekrar okunarak iki taraf uzlaştırılmalıdır.

Başlamadan önce `CLAUDE.md` ve `docs/SEBO_FIREBIRD_YOL_HARITASI.md` dosyalarının tamamını oku. Dokunacağın modülün `.claude/skills/.../SKILL.md` yönergelerini de önce oku.

SEBO Firebird dosyası kullanıcı tarafından yerelde verilecektir: `<SEBO_FIREBIRD_DB_PATH>`. FDB dosyasını, yedeklerini, bağlantı dizgelerini veya sırları repoya ekleme/commit etme. Parola ve bağlantı bilgisini ortam değişkeni ya da repoda olmayan yerel yapılandırmadan oku.

İlk görev yalnız Faz 0'dır:
1. Uygun Firebird PHP sürücüsünü/ayrık worker seçeneğini incele; `config/db.php` dosyasını değiştirme.
2. Salt-okunur SEBO adaptör arayüzünü ve senkron/gönderim durum modelini tasarla.
3. `IHRACATPALET` ve `IHRACATPALETDETAY` için belge no 11726'yı okuyabilecek bir smoke test veya komut hazırla. Beklenen kontrol değerleri: başlık REF 12073, detay REF 12110, adet 160, daralı 643, dara 69, safi 574.
4. Firebird'den MySQL'e içe alma ile MySQL'den kontrollü SEBO gönderiminin ayrı yönler olduğunu kod/doküman düzeyinde açık tut. Henüz canlıya yazma, otomatik gönderim, Firebird DML/DDL veya migration uygulama.
5. Çalıştırdığın testleri, sonucu, gerekli eksik ortam bilgisini ve Faz 1'e geçmeden önce gereken açık GO kararlarını raporla.

Bu fazda varsayım yaparak cari/stok/ambalaj eşleştirmesi oluşturma. Anlamı belirsiz alanlar için Firebird şemasını ve gerekirse kullanıcıdan alınacak SEBO ekran görüntüsünü kullan. Faz sonunda sonraki faza kendiliğinden geçme; onay iste.
```

## İlk uygulama görevi

İlk somut görev, yukarıdaki başlangıç promptundaki Faz 0'dır: sır saklamayan salt-okunur adaptör tasarımı, 11726 okuma kanıtı ve çift yönlü akış için kuyruk/durum sözleşmesi. Bu görevde MySQL migration'ı uygulanmaz, Firebird'e yazılmaz ve mevcut Palet Fişleri ekranının davranışı değiştirilmez.
