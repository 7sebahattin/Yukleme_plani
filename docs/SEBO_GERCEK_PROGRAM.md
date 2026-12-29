# Gerçek SEBO programı: ekranlar, kurallar, sıra (2026-12-24)

Kaynak: SEBO (Atlaspro) programının kendi menüsü ve palet fişi ekranı, `BOŞ.FDB` şeması (168 tablo, tetikleyiciler) ve test kopyasındaki
kayıt sayıları. Yalnız okundu. Veritabanı Firebird 2.5'tir (ODS 11.2).

## Kullanılan ekranlar ve önerilen yazma sırası

| Sıra | SEBO ekranı | Tablo | Kayıt | Sitede |
|---|---|---|---|---|
| 1 | Palet Fişleri | IHRACATPALET / DETAY | 9192 | ayna + yeni fiş gönderimi (kapalı); düzeltme ve iptal gönderimi (v705, kapalı); Ekle / Çoğalt kendiliğinden (v706, kapalı) |
| 2 | Araç Yükleme Fişleri | IHRACATYUKLEME / DETAY | 583 | ayna + yeni yükleme gönderimi (kapalı); Yükleme Planları'nda açılan fiş kendiliğinden (v708, kapalı) |
| 3 | Cari, stok, palet, ambalaj kartları | CARIKART · STOKKART · PALETTANIM · AMBALAJTANIM | 251 · 123 · 23 · 28 | yalnız eşleme için okunur |
| 4 | Stok Giriş, Transfer Fişleri | STOKGIRISFISI · TRANSFERFISI | 443 · 2 | ayna |
| 5 | İhracat Faturası ve Maliyet | IHRACATFATURASI / DETAY / MALIYET | 571 | ayna + yerel taslak |
| 6 | Alış, Satış Faturaları | ALISFATURASI · SATISFATURASI | 737 · 11 | ayna |
| 7 | Kasa Fişleri | KASAHAREKET | 636 | ayna |
| 8 | Çek Dekontu, Dövizli Cari Fiş | CEKDEKONT · DOVIZLIFISHAREKET | 54 · 47 | ayna |
| 9 | Cari Dekont, Günlük Kurlar | CARIDEKONT · KURLAR | 6 · 524 | yok |

Kaydı olmayan ekranlar: Senet, Pos, Mal Kabul, Kantar, Stok Çıkış, İrsaliye, Alınan Sipariş, Müstahsil, Hal, Ziraat, Muhasebe Fişi, e-Belge.
`CARIHAREKET` satırlarını belge tetikleyicileri üretir; doğrudan YAZILMAZ.

## Belge numarası

SEBO numarayı `MAX + 1` ile değil, `PARAMS` sayacından verir (`ADI = 'PALET_FISI_NO'`, `'ARAC_YUKLEME_NO'` …; `SUBE` = şube).
`DEGER` SIRADAKİ numaradır; yeni belge kaydedilince 1 artar (kopyada şube 1: 13287, son palet fişi 13286; 624, son yükleme 623).
SEBO'ya yeni belge yazan her yol sayacı aynı transaction'da artırmalıdır; yoksa SEBO aynı numarayı yeniden verir.

## Palet fişi kuralları

- `YUKLEME_REF > 0` olan fiş düzeltilemez, iptal edilemez. İptal edilmiş fiş düzeltilemez.
- Düzeltme: önce detaylar, sonra başlık; `USER_NAME`, `USER_TIME`, `USER_ACT = 'Degişti'`.
- Silme iki adımdır: önce `USER_ACT = 'İptal'` (tetikleyici detayları siler), iptal fiş ikinci kez silinirse satır kalkar.
- Satır darası = yuvarla(adet × AMB_DARA + yuvarla(PLT_DARA ÷ toplam daralı × satır daralısı)); safi = daralı − dara.
  Kopyadaki 9192 fişin 9032'sinde aynen tutuyor; kalanı sonradan değişmiş dara değerleri gibi görünüyor (tek tek incelenmedi).
- GUNCE: düzeltme ve iptal `IHRACATPALET_AU0` ile 'PF' olarak düşer; bizim yazdığımız değişiklik de aynaya bu yoldan döner.
  Detay satırının tek başına değişmesi GUNCE'ye düşmez; bu yüzden başlık her zaman birlikte yazılır.

## Araç yükleme tuzağı

`IHRACATYUKLEMEDETAY` satırı UPDATE ya da DELETE edilince `_BU0` / `_BD0` tetikleyicisi palet fişinin `YUKLEME_REF` alanını boşaltır.
Ardından başlık UPDATE edilirse `_AU0` satırlardaki palet fişlerini yeniden işaretler. Satır değişikliği başlık yazılmadan bitirilmemelidir.

## Palet Fişleri'nden SEBO'ya düzeltme ve iptal (v705, ajan 1.17.0)

- SEBO fişine bağlı palet Palet Fişleri'nde düzeltilince değişen alanlar, silinince iptal, SEBO'ya kendiliğinden yazılır. Ek düğme yok.
- Yazılanlar: tarih, parti no, müşteri, palet, palet darası, açıklama 1-2; satırda müstahsil, ürün, ambalaj, birim dara, adet, daralı, dara, safi.
  Belge no, şube ve yükleme bağı yazılamaz (köprü reddeder). Dara SEBO kuralıyla hesaplanır; elle girilen dara SEBO fişinde geçerli değildir.
- Yalnız o kaydetmede değiştirilen alanlar gider. Daha önce yalnız bizde değişmiş alan SEBO'ya gitmez; yazma sonuçlanınca kayıt SEBO'daki değerlere döner.
- Anahtar kapatılınca köprünün almadığı işler bırakılır, fişler SEBO'daki hâline döner. Eşleştirici kapalıyken yazma da kapalıdır.
- Elle kilitlenmiş fiş önce açılmalıdır. Silinmeyi bekleyen fiş yeni araç yüklemesine seçilemez.
- İş beklerken bağ `gonderimde` olur: eşleştirici bizdeki yeni değeri eski SEBO değeriyle ezmez. Köprü almadan yeniden kaydetmek aynı işi yeniler.
- Köprü yazmadan önce SEBO'daki kaydı kilitleyip okur. Aynı alan orada da değiştiyse, fiş araca yüklendiyse ya da iptal edildiyse HİÇBİR ŞEY yazmaz;
  bizdeki satır SEBO değerine döner ve kullanıcı ekranda uyarılır. Farklı alanlar değiştiyse iki değişiklik de kalır.
- Pencere açıkken fiş SEBO'dan yenilendiyse kaydetme reddedilir (satır izi), eski ekran değerleri geri yazılmaz.
- Birden çok ürün satırlı fişte tek satır silinemez; SEBO'da iptal fişin tamamını kapsar.
- **Kapılar (hepsi varsayılan kapalı):** SEBO Gönderim › Ayarlar "SEBO kayıtlarını buradan düzeltme açık" · Roller içerik izni `ui.sebo.palet_duzelt`
  (yönetici hep açık) · SEBO Eşleme'de kullanıcının SEBO karşılığı · hedef veritabanı adı = köprünün bağlı olduğu dosya. Anahtar kapalıyken ekran eskisi gibi çalışır.
- **Henüz kapsamda değil:** Kayıt Görünümü palet penceresindeki düzeltme yalnız bizde kalır.
- Kod: `config/sebo_palet_duzelt_core.php` (fark) · `config/sebo_palet_duzelt_kuyruk.php` (kuyruk, kapı) · `SeboPaletDuzeltYazici` (köprü).
  Test: `sebo_palet_duzelt_smoke` · `sebo_palet_duzelt_e2e_smoke` · gerçek kopyada `sebo_gonderim_kopya_testi` 9. bölüm.

## Ayrı SEBO adımı yok (v766, kullanıcı kararı 28.12.2026)

"SEBO neyse bizim sistemimizde aynı olacak; köprü bağlı olduğu sürece yapılan her işlem aynı veritabanında da olacak."
- Düğme ve sorular sade: Kaydet · İptal · Sil. "SEBO'ya gönder", "SEBO'ya yaz", "SEBO'da iptal et" diye ayrı düğme, onay ya da sütun yazısı eklenmez. Beklerken "Kaydediliyor" / "İptal ediliyor" / "Siliniyor" yazar, bitince bir şey yazmaz.
- SEBO adı yalnız yazılamadığında (neden + "Yeniden dene"), belge no / ref alanlarında, SEBO aynası ve SEBO ayar sayfalarında geçer.
- Yükleme Planları'nda SEBO'dan gelen araç yüklemesi de Düzelt / F4 ile buradan düzeltilir (`record_view.php?sebo=REF&duzelt=1`); faturası olan yüklemede sayfa nedeni gösterir.
- SEBO Gönderim'deki yeni taslak düğmeleri, kendiliğinden yazma açıkken görünmez (`sebo_py_acik`, `sebo_yn_acik`).
- Eksik: çek cirosunun geri alınması köprüde yok; SEBO'dan yapılır.

## Palet Fişleri'nde iki adımlı Sil (v755, ajan 1.33.0; v758)

SEBO'daki gibi: 1. Sil = İptal, 2. Sil = silme.
- **1. Sil** (onay penceresiyle): SEBO'ya bağlı fiş SEBO'da iptal edilir. Satır listeden KALKMAZ; kırmızı kalır ("İptal ediliyor", v766),
  sayfa yenilense de (durum sunucudan gelir: `data-silme`). Eskiden (v705) liste iptali bekleyen fişi gizliyor, iptal gelince fiş listeden düşüyordu.
- İptal SEBO'dan gelince kayıt satırı durur (bağ `iptal`), paletleri kalkar; listede iptalden önceki değerlerle kırmızı "İptal" satırı görünür
  (`sebo_palet_bag.onceki_yerel`; satır anahtarı `i{kayıt}-{palet}`). Toplamlara ve Excel / CSV'ye girmez; düzeltilemez, çoğaltılamaz.
- **2. Sil** (kırmızı İptal satırında, onay penceresiyle): `kalici_sil` → kuyruğa `{"islem":"sil"}` → köprü SEBO'da `DELETE FROM IHRACATPALET`
  (yalnız `USER_ACT = 'İptal'` ve araca yüklenmemiş fiş; `palet_sil`). Ayna fişi silindi görünce kayıt 30 gün çöp kutusuna gider, satır kalkar.
- Beklerken satır kırmızı "İptal · Siliniyor" olur, yeniden basmak iş açmaz. SEBO reddederse (ör. bu arada araca yüklendi) sebep ekranın
  üstündeki SEBO uyarılarında görünür ve satır yine kırmızı İptal satırı olur.
- 2. Sil köprü 1.33.0 ister: eski köprüde açık mesajla durur; eski köprü silme işini almaz. Şema değişikliği yoktur (migrate gerekmez).
  Neden Sil penceresinin içinde yazar (`data-sil-engel`) ve sunucu reddederse pencere açık kalır. İş kuyruğa girmez: köprü güncellenince
  Sil'e yeniden basılır.
- SEBO iptali onaylayınca seçim kırmızı İptal satırında kalır. F3 / Delete / F4 / Ctrl+Shift+D tablo odakta olmasa da çalışır.
- Liste 250'şer sayfalanır; Bul, alt toplamlar, parti penceresi ve Yazdır bütün sayfaları kapsar: Bul adresteki `k[sütun]=mod:metin` ile
  sunucuda süzülür (`pf_bul_uyar`; kural `filtreEslesir` ile aynı olmalı), ötekiler `?tum=1` (`&parti=`) ister. Tek sayfada istek yapılmaz.
- SEBO'ya bağlı olmayan (henüz yazılmamış) fişte eski davranış: ilk basış kırmızı işaret (yalnız ekranda), ikinci basış Sil · Geri Al · İptal penceresi.
  Düzeltme yazma anahtarı kapalıyken SEBO'ya bağlı fiş de eskisi gibi yalnız bizde silinir.
- Yükleme Planı'ndaki "Palet Fişinden Yükle" iptal edilen fişleri gizlemeye devam eder (`sebo_pdz_gizli_kayitlar`).
- Test: `scripts/sebo_palet_sil_smoke.php` (gerçek sayfa + köprü uçları + gerçek yazıcı, sahte SEBO) · tarayıcı: `palet_fisleri_sil_smoke.js` · gerçek Firebird: `sebo_palet_duzelt_e2e_smoke.php` § 8.

## Palet Fişleri'nden SEBO'ya yeni fiş (v706, ajan 1.16.0+; düzeltme için 1.17.0)

- Ekle ile açılan fiş aynı anda SEBO kuyruğuna girer. Çoğalt'ın kopyası, açılan Düzelt penceresi kaydedilince ya da kapatılınca girer (değiştirilmemiş kopya gitmesin). Belge numarasını SEBO'nun sayacı verir; o ana dek listede "bekliyor" yazar.
- Eksik eşleme, boş müstahsil / palet / kasa / parti no ya da yetki yoksa kayıt bizde de açılmaz, neden söylenir.
- Dara ve net SEBO kartlarının ağırlığıyla, SEBO kuralıyla hesaplanır; ekrandaki tahmin farklıysa kaydedilen değer SEBO'nunkidir.
- Köprü numarayı ayırırken (SEBO'ya kesinleşmeden önce) kayıt o REF'e bağlanır. Böylece SEBO'dan geri okunan fiş ikinci kez açılmaz.
- Köprü almadan düzeltmek işi yeniler, silmek işi iptal eder. Yazılırken düzeltme ve silme birkaç saniye reddedilir.
- Yazılamazsa kayıt bizde kalır, "SEBO'ya yazılamadı" görünür; Düzelt'ten kaydetmek yeniden gönderir.
- Günlük sınır doluysa palet girişi durmaz: fiş bizde kalır, "SEBO'ya gönderilmedi" yazar; sınır açılınca Düzelt'ten kaydetmek gönderir.
- Bekleyen fiş Kayıt Düzenle'den değiştirilemez ve araç yüklemesine seçilemez; Kayıt Sil bekleyen işi de kaldırır.
- Gönderim ya da düzeltme anahtarı kapatılınca kendiliğinden gönderim de kapanır.
- Anahtar açılmadan önce açılmış yerel fişler gönderilmez.
- **Kapılar (hepsi varsayılan kapalı):** SEBO Gönderim › Ayarlar'da gönderim + düzeltme + "Palet Fişleri'nde eklenen ve çoğaltılan fiş SEBO'ya kendiliğinden
  yazılsın" · içerik izni `ui.sebo.gonder` · kullanıcının SEBO karşılığı · hedef veritabanı adı. Tablo: migrate.php › "SEBO Palet Eşleme" kartı.
- Kod: `config/sebo_palet_yeni.php`. Test: `sebo_palet_yeni_e2e_smoke`.

## Canlı liste (v707)

- Palet Fişleri ve Yükleme Planları açıkken sayfa 5 saniyede bir kendi `?canli=<iz>` ucunu sorar (sekme arkadayken sormaz, hata olursa 30 saniye bekler).
- İz = gösterilen satırların özeti. Aynıysa kısa yanıt döner; değiştiyse satırlar gelir, yalnız farklı hücreler değişir ve satır kısa süre parlar.
- Seçim, sütun düzeni, süzgeç ve kaydırma korunur. Düzelt ya da Sil penceresinde açık satıra dokunulmaz; eski hâlden kaydetmeyi sunucu yine reddeder.
- SEBO'daki değişiklik ekrana köprünün bakış aralığı (5 sn) + bu aralık kadar sonra düşer. Kod: `pf_canli_yanit`, `assets/canli-liste.js`.

## Yükleme Planları'ndan SEBO'ya yeni araç yüklemesi (v708, ajan 1.16.0+; telefon düzeltmesi dahil)

- Yeni Yükleme ile açılan fiş kaydedilince SEBO kuyruğuna girer; belge numarasını SEBO'nun `ARAC_YUKLEME_NO` sayacı verir. Eksik eşleme, boş plaka ya da yetki yoksa fiş bizde de açılmaz, neden söylenir.
- Firma ve Nakliye Şirketi, SEBO'ya eşlenmiş cari kartlardan seçilir. Depo ve şube palet fişlerinin deposundan (birden çoksa seçili depodan) gelir. Not iki açıklama alanına yazılır.
- Satır değerleri SEBO palet fişlerinden okunur; bu formda palet değeri değiştirilemez. SEBO'da karşılığı olmayan ya da düzeltmesi yazılmakta olan palet fişi alınamaz.
- Yükleme SEBO'dan geri okununca bizdeki AYNI kayıt o yüklemenin başlığı olur (devir): listede bir kez görünür, Alıcı / Bölge gibi yalnız bizde olan alanlar kalır. Telefon ardından ayrı düzeltme olarak yazılır.
- Köprü almadan düzenlemek işi yeniler, silmek iptal eder ve paletleri serbest bırakır. Yazılırken ikisi de birkaç saniye reddedilir. Yazılamazsa fiş bizde kalır, "SEBO'ya yazılamadı" görünür; Düzenle'den kaydetmek yeniden gönderir.
- Günlük sınır doluysa fiş bizde kalır, "SEBO'ya gönderilmedi" yazar. Anahtar açılmadan önce açılmış yerel fiş gönderilmez; Düzenle'den kaydedilirse gider.
- **Kapılar (hepsi varsayılan kapalı):** SEBO Gönderim › Ayarlar'da araç yükleme gönderimi + düzeltme + "Yükleme Planları'nda açılan araç yükleme fişi SEBO'ya
  kendiliğinden yazılsın" · içerik izni `ui.sebo.yukleme_gonder` · kullanıcının SEBO karşılığı · hedef veritabanı adı. Tablo: migrate.php › "SEBO Palet Eşleme" kartı.
- Tarihi palet eşlemesinin başlangıcından önce olan yükleme SEBO'ya gönderilmez (listeden düşer, palet kilitleri açılırdı); fiş de açılmaz.
- SEBO araç yüklemelerini görme yetkisi olmayan kullanıcı, bizde açılmış yüklemeyi SEBO'ya yazıldıktan sonra da görür (depo denetimi palet fişlerinden sürer); SEBO'da açılmış yüklemeler ona kapalı kalır.
- Kayıt Görünümü'ndeki **Sil** yalnız SEBO'ya yazılmamış yüklemede çıkar; palet fişleri silinmez, serbest kalır.
- SEBO'ya yazılmış yüklemeye palet ekleme / çıkarma ve iptal: aşağıdaki v709 bölümü.
- Kod: `config/sebo_yukleme_yeni.php`. Test: `sebo_yukleme_yeni_e2e_smoke`.

## SEBO araç yüklemesine palet ekleme / çıkarma ve iptal (v709, ajan 1.18.0)

- Kayıt Görünümü › **Paletleri Değiştir** (`sebo_yukleme_palet.php?ref=`). Çıkacak ve eklenecek paletler işaretlenip tek seferde kaydedilir; SEBO'ya bir işlemde yazılır ya da hiç yazılmaz.
- Kurallar: faturası olan, iptal ya da silinmiş yükleme değişmez · yüklemede en az bir palet kalır · başka yüklemedeki, iptal ya da değişikliği yazılmakta olan palet fişi eklenemez. Köprü yazmadan önce hepsini SEBO'dan yeniden denetler.
- SEBO tarafı: çıkan paletin `IHRACATYUKLEMEDETAY` satırı silinir (fiş durur), yeni satır en sona eklenir ve palet fişinin açıklamasını taşır (SEBO'nun kendi satırlarında da öyle). Ardından başlık toplamları güncellenir; `YUKLEME_REF` işaretlerini SEBO'nun tetikleyicileri koyar ve kaldırır, köprü sayıp doğrular.
- İptal: başlık `İptal` olur, satırları SEBO'nun kendi tetikleyicisi siler, paletler boşa çıkar.
- Sonuç gelene kadar bizde bir şey değişmez; liste SEBO'dan geri okununca güncellenir. Köprü almadan "Değişikliği geri al" çalışır. Yazılamazsa neden Kayıt Görünümü'nde görünür.
- **Kapılar (varsayılan kapalı):** düzeltme anahtarı + hedef veritabanı adı · içerik izni `ui.sebo.yukleme_palet` · yükleme düzenleme izni · kullanıcının SEBO karşılığı. Yeni tablo yok.
- Kod: `config/sebo_yukleme_palet.php`, `SeboYuklemePaletYazici`. Test: `sebo_yukleme_palet_e2e_smoke`; gerçek şemada `sebo_gonderim_kopya_testi` 10. bölüm.

## Cari, stok, kasa ve palet kartları iki yönlü (v710, ajan 1.19.0)

- **Bizden SEBO'ya:** Cari Kartları, Stok Kartları ve Hızlı ekle'de kaydedilen kart SEBO'ya kendiliğinden yazılır. Eşli kartta yalnız o kayıtta değişen alanlar gider; yeni kart SEBO'da da açılır ve kendiliğinden eşlenir.
- **Kart karşılıkları:** cari → `CARIKART` · ürün → `STOKKART` · ambalaj tipi Kasa → `AMBALAJTANIM` · ambalaj tipi Palet → `PALETTANIM`. Diğer stok kartları bizde kalır.
- **Alanlar:** cari: ünvan, vergi no / TCKN, vergi dairesi, telefon, e-posta, adres (SEBO'da 2 × 80 karakter), pasif · ürün: ad, yabancı ad, GTİP, KDV, birim (adet, kg, m), pasif · kasa ve palet: ad, dara, yabancı ad, pasif.
- **Yeni kart kodu SEBO'nun sayacından:** cari `CARITIP.ON_KOD + SAYAC`, stok `PARAMS STOK_KAYIT` (şube -1). Sayaç aynı işlemde ilerletilir; SEBO programı sıradaki kartı çakışmadan açar.
- **Aynı kart SEBO'da varsa** (aynı vergi no, yoksa aynı ad) yenisi açılmaz, ona eşlenir. Birden çoksa ya da başka kartımıza bağlıysa yazılmaz, neden söylenir.
- **SEBO'dan bize:** eşli kartta SEBO'da değişen alan, bizdeki değer SEBO'nun eski değeriyse ya da boşsa bizim karta işlenir. İki tarafta da değişmişse kimsenin değeri ezilmez; SEBO'daki değer SEBO'da kalır, kart ekranında nedeni ve "SEBO'daki bilgiyi al" düğmesi görünür. Kart değişikliği SEBO günlüğüne (`GUNCE`) düşmediği için normal turda gelir (yaklaşık 2 dakika).
- **Eşi olmayan SEBO kartı kendiliğinden açılmaz** (SEBO Eşleme'deki onaylı akış, sahip kararı).
- Logo aktarımı gibi toplu işlemler SEBO'ya kart göndermez.
- **Kapılar (varsayılan kapalı):** SEBO Gönderim › Ayarlar'da düzeltme anahtarı + "Cari ve stok kartları iki yönlü eşitlensin" + hedef veritabanı adı · içerik izni `ui.sebo.kart` · kartın kendi düzenleme izni · kullanıcının SEBO karşılığı. Yeni tablo yok.
- Kod: `config/sebo_kart_yaz.php`, `sebo_kart_kaydet.php`, `SeboKartYazici`. Test: `sebo_kart_e2e_smoke`; gerçek şemada `sebo_gonderim_kopya_testi` 11. bölüm.

## Stok Giriş Fişleri = SEBO stok giriş fişi (v712, ajan 1.20.0)

İş bizim **Stok Giriş Fişleri** ekranından yürür (sahip kararı); "SEBO" menüsündeki ayna sayfası eşleştirmeler bitince kalkacak.

- **SEBO'dan bize:** başlangıç tarihinden sonraki SEBO fişi, stok ve cari hareketiyle bizim fişimiz olur; tutarlar kuruşu kuruşuna aynıdır. SEBO'da düzeltilen fişte bizim defter değişmez kaldığı için eski sürüm iptal edilir (varsayılan listede gizli) ve yeni sürüm açılır. SEBO'da iptal bizde de iptal eder.
- **Bizden SEBO'ya:** kaydedilen fiş kuyruğa girer; numarayı SEBO'nun `STOK_GIRIS_FISI_NO` sayacı verir. Yazılamazsa fiş bizde kalır, nedeni ve "Yeniden dene" fişin üstünde görünür. Ağ kesilse de ikinci fiş açılmaz.
- **İptal:** önce SEBO'da yapılır, SEBO onaylayınca bizde de iptal olur. SEBO'da faturaya bağlanmış ya da bu arada değişmiş fiş iptal edilmez. Henüz yazılmamış fişte iş geri çekilir.
- **Alınamayan fişler** (eşlenmemiş cari / stok / şube, birimi farklı kart, iade, tahsilatlı, dövizli, ikinci indirimli) listenin üstünde nedeniyle bekler; eşleme tamamlanınca kendiliğinden gelir.
- **SEBO'nun istediği:** TL, cari seçili, birim adet / kg / m, depo bir SEBO şubesine eşli.
- Satır indirimi (%) eklendi: `tutar` indirim düşülmüş, KDV hariç tutardır.
- Liste ve açık fiş 5 saniyede bir kendiliğinden yenilenir (`?parca=canli`; form ya da pencere açıkken sorulmaz).
- **Çift kayıt uyarısı:** SEBO stok girişi cariye de alacak yazar. Aynı döneme ait cari hareketleri Logo aktarımıyla geldiyse başlangıç tarihini o dönemin sonrasına koyun.
- Tarihi başlangıçtan önce olan fişe iki yönde de dokunulmaz. Stok fişinde "Düzelt" yok: iptal + Kopyala.
- **Kapılar (varsayılan kapalı):** SEBO Gönderim › Ayarlar'da düzeltme anahtarı + "Stok Giriş Fişleri SEBO ile eşitlensin" + başlangıç tarihi + hedef veritabanı adı · içerik izni `ui.sebo.stok_giris` · stok fişi izni · kullanıcının SEBO karşılığı. Tablo: migrate.php › "Stok Giriş ve Transfer Fişleri — SEBO eşitleme · indirim" kartı.
- Kod: `config/sebo_stok_giris.php`, `config/stok_giris_sebo_sema.php`, `sebo_stok_giris_kaydet.php`, `SeboStokGirisYazici`. Test: `sebo_stok_giris_e2e_smoke`; gerçek şemada `sebo_gonderim_kopya_testi` 12. bölüm.

## Çek Dekontu = SEBO çek dekontu (v725, ajan 1.25.0)

- **SEBO'dan bize:** çek girişi / çıkışı, ciro ve iptal bizim Çek Dekontu ekranına gelir. Daha önce SEBO'da açılmış çekler portföye eklenir ama cari hesaba işlenmez. Alınamayan çek, nedeniyle birlikte Çek Dekontu ekranında listelenir.
- **Bizden SEBO'ya:** yeni alınan / verilen çek, ciro ve iptal. Yalnız TL, seri no en çok 15 karakter. Numara `CEK_FIS_NO` sayacından gelir; ilk hareketi ve cari satırlarını SEBO'nun tetikleyicileri yazar.
- **SEBO'ya gitmeyenler:** tahsil, tahsile / teminata verme, karşılıksız, iade, portföye alma. Ciro geri alma SEBO'da yapılır (bizde reddedilir). Senet SEBO'ya yazılmaz.
- **Ayarlar:** `cek_oto` + `cek_bas`, `duzeltme_acik`; rol izni `ui.sebo.cek`. Hepsi varsayılan kapalı. Başlangıç tarihi Logo'dan aktarılmış cari hareketleriyle çakışmamalı.
- **Tablo:** `sebo_cek_bag` (migrate.php › "Stok Giriş, Transfer, Kasa ve Cari Fişleri" kartı).

## Cari Fişler / Cari Dekontlar = SEBO dövizli cari fişi / cari dekontu (v723, ajan 1.24.0)

İş bizim **Cari Fişler** ve **Cari Dekontlar** ekranlarından yapılır; motor stok giriş / transfer / kasa ile ortaktır (`config/sebo_stok_giris.php`), carinin farkı `config/sebo_cari_fis.php` içindedir. Varsayılan KAPALI.

- **Dövizli cari fişi (`DOVIZLIFISHAREKET`):** bizdeki tahsilat / ödeme. Fişin para birimi SEBO cari kartının dövizi olmalı. SEBO'da kurla çevrilerek girilmiş fiş (GIREN ≠ DOV_GIREN) bizde açılmaz, listede nedeniyle bekler. Numara `DOVIZLI_FIS_NO`.
- **Cari dekontu (`CARIDEKONT` + `CARIDEKONTDETAY`):** virman = iki satır (kaynak alacak, hedef borç), borç / alacak dekontu = tek satır. Üç ve daha çok satırlı ya da dengelenmeyen dekont alınmaz. Numara `CARI_FIS_NO`.
- İptal önce SEBO'da yapılır; SEBO'da düzeltilen fiş bizde yeni sürüm açar. Bizde düzeltme = iptal + yeni kayıt.
- **Ayarlar:** `dovizli_oto` + `dovizli_bas`, `dekont_oto` + `dekont_bas`, `duzeltme_acik`. Rol izinleri `ui.sebo.dovizli`, `ui.sebo.dekont`. Başlangıç tarihi Logo'dan aktarılmış cari hareketleriyle çakışmamalı.
- **Tablolar:** `sebo_dovizli_bag`, `sebo_dekont_bag` (migrate.php › "Stok Giriş, Transfer, Kasa ve Cari Fişleri" kartı), `sebo_cari_dekontlari` + detay (SEBO Köprüsü kartı).
- Test: `php scripts/sebo_cari_fis_e2e_smoke.php`.

## Kasa Fişleri = SEBO kasa tahsil / tediye fişi (v719, ajan 1.23.0)

İş bizim `kasa_fisleri.php` ekranından yapılır; motor stok giriş / transfer ile ortaktır (`config/sebo_stok_giris.php`), kasanın farkı `config/sebo_kasa_fis.php` içindedir. Varsayılan KAPALI.

- **SEBO'nun kasa fişi:** `KASAHAREKET`, fiş başına tek satır, belge tipi 'KF'. Tahsil `GIREN`, tediye `CIKAN`. Numara yalnız şubenin `KASA_TAHSIL_NO` / `KASA_TEDIYE_NO` sayacından gelir; en büyük numaraya bakılmaz, çünkü SEBO'da yönü değiştirilen fiş eski numarasını korur. Cari hareketini SEBO'nun tetikleyicisi yazar, biz yazmayız.
- **Kalem ↔ cari (sahip kararı, 2026-12-25):** SEBO'da gelir / gider kalemi yoktur, her fişin carisi vardır. Kasa Tanımları'nda her kaleme bir cari seçilir (`kasa_tanimlar.cari_id`). O kalemle girilen fiş SEBO'ya o cariyle yazılır; SEBO'da o cariye kesilen fiş bizde o kalemde açılır. Aynı cari birden çok kaleme bağlıysa sırada ilk kalem alınır.
- **SEBO'dan bize:** tahsil → cari tahsilat (ya da gelir), tediye → cari ödeme (ya da gider). SEBO'da düzeltilen fişin eski hâli bizde iptal olur, yeni hâli açılır; iptal ve silme bizde iptaldir. Kasa ya da cari eşlenmemişse fiş "Buraya alınamayan SEBO fişi" listesinde nedeniyle bekler. Virman (KV) alınmaz.
- **Bizden SEBO'ya:** yalnız eşlenmiş kasanın tahsilat, ödeme, gelir ve gideri. Açılış, virman ve başka belgeye bağlı satır gitmez. İptal önce SEBO'da yapılır, onaylanınca bizde iptal olur. Muhasebeleşmiş ya da bu arada değişmiş SEBO fişi iptal edilmez.
- **Ayarlar (SEBO Gönderim › Ayarlar):** `kasa_oto`, `kasa_bas` (başlangıç; Logo'dan aktarılmış cari hareketleriyle çakışmamalı), `kasa_esleme` (SEBO kasası → bizdeki TL kasa), `kasa_tip` (varsayılan hareket tipi; fişte değiştirilebilir). `duzeltme_acik` de gerekir. Rol izni `ui.sebo.kasa`.
- **Tablolar:** `sebo_kasa_bag` ve `kasa_tanimlar.cari_id`, yalnız migrate.php › "Stok Giriş, Transfer ve Kasa Fişleri" kartı (`stok-giris-sebo`).
- **Henüz yok:** bizim ekranda kasa fişi düzeltme (iptal + yeni kayıt), virman.
- Test: `php scripts/sebo_kasa_fis_e2e_smoke.php`.

## Stok giriş ve transfer fişinde Düzelt (v715, ajan 1.22.0)

- Bizde fişte **Düzelt** → SEBO'daki **aynı** fiş düzelir: belge no aynı kalır, `USER_ACT` 'Degişti' olur, cari hareketini SEBO'nun tetikleyicisi yeniden kurar. Bizde eski sürüm iptal, yeni sürüm aynı fiş numarasıyla açılır.
- Sıra SEBO programıyla aynı: önce satırlar, sonra başlık. Eşleşen satır yerinde güncellenir (bizde olmayan adet / müstahsil bilgisi kaybolmaz), çıkan satır silinir, yeni satır eklenir. Vade ve irsaliye tarihi fiş tarihiyle aynıysa yeni tarihi izler, farklıysa korunur.
- Yazılmayan durumlar: fiş SEBO'da iptal / silinmiş / faturaya dönüştürülmüş ya da bu arada değişmiş. Değişmişse SEBO'daki hâl geçerlidir, bize gelir ve fişte nedeni yazar.
- 1.22.0'dan eski köprüye düzeltme işi verilmez; fişte yeni paketin gerektiği yazar.

## Transfer Fişleri = SEBO transfer fişi (v714, ajan 1.21.0)

İş bizim **Transfer Fişleri** ekranından yürür; stok giriş fişiyle aynı motoru kullanır (`SEBO_STOK_FIS`), kuralları da aynıdır: SEBO'da düzeltilen fiş yeni sürüm açar, iptal önce SEBO'da yapılır, yazılamayan fiş nedeniyle bizde kalır.

- **SEBO'nun transfer fişi:** `TRANSFERFISI` / `TRANSFERFISIDETAY`, numara `TRANSFER_FISI_NO` sayacından (şube bazında), GUNCE 'TR'. SEBO miktarı `MIKTAR`'a yazar, `ADET` ve fiyatlar 0'dır; cari ve kasa hareketi yoktur. İptalde satırları SEBO'nun kendi tetikleyicisi siler.
- **Depo eşlemesi şart:** gönderen ve alan depo SEBO Eşleme › depo ile bizdeki iki ayrı depoya bağlı olmalı. SEBO'daki iki depo bizde tek depoya bağlıysa fiş alınmaz.
- **Şube:** fişin şubesi gönderen deponun SEBO şubesidir; alan deponun şubesi eşli değilse gönderenin şubesi yazılır.
- **Yarım okuma güvenliği:** SEBO transferleri başlık ve satır olarak ayrı okunur; ikisi aynı okumadan değilse hiçbir fiş işlenmez. SEBO'da silinen fiş bizde iptal olur.
- **Alınamayan fişler** (eşlenmemiş depo / stok, birimi farklı kart, kesirli kg) listenin üstünde nedeniyle bekler.
- **Kapılar (varsayılan kapalı):** SEBO Gönderim › Ayarlar'da düzeltme anahtarı + "Transfer Fişleri SEBO ile eşitlensin" + başlangıç tarihi + hedef veritabanı adı · içerik izni `ui.sebo.transfer` · stok fişi izni · kullanıcının SEBO karşılığı. Tablo `sebo_transfer_bag`: migrate.php › "Stok Giriş ve Transfer Fişleri — SEBO eşitleme · indirim" kartı.
- Kod: `config/sebo_stok_giris.php`, `config/sebo_transfer.php`, `SeboTransferYazici`. Test: `sebo_transfer_e2e_smoke`; gerçek şemada `sebo_gonderim_kopya_testi` 13. bölüm.

## İhracat faturası yazma (v726, ajan 1.26.0): yeni fatura ve iptal

- Ekran: Operasyon › İhracat ve Maliyet. Kaydet yazar, İptal iptal eder; ayrı "SEBO'ya gönder" / "SEBO'da iptal et" düğmesi yoktur (v762, v766).
- Düzeltme (köprü 1.27.0): faturada "Düzenle" ile açılan taslak kaydedilince AYNI SEBO faturasının üzerine yazılır. Başlık, satır ve maliyet satırları yerinde güncellenir (REF'ler aynı kalır), USER_ACT "Degişti". Satır yapısı (stok / ambalaj, maliyet kalemleri) değişemez. SEBO'da arada değişmiş faturaya yazılmaz. Yazılınca düzeltme taslağı silinir.
- Kapalı gelir: SEBO Gönderim › ayar `ihracat_fatura_oto` (+ düzeltme açık + hedef veritabanı) ve Roller › `ui.sebo.fatura_yaz`. Migrasyon gerekmez (`sebo_duzeltmeler` kuyruğu, modül `ihracat_fatura`).
- Yazılan: `IHRACATFATURASI` + `IHRACATFATURADETAY` + `IHRACATFATURAMALIYET` + yüklemede `FTR_REF`; belge no `PARAMS IHRACAT_FATURA_NO` (şube). Cari ve günlük satırlarını SEBO tetikleyicileri yazar.
- İptal: `USER_ACT = 'İptal'`; satır, maliyet ve yükleme bağını SEBO tetikleyicisi siler. Cari ya da tutar SEBO'da değiştiyse iptal yazılmaz.
- KDV oranı (v743): taslakta yazılan oran; yazılmadıysa düzeltmede faturanınki, yeni faturada 0 (SEBO gibi). Carinin son faturasına bakılmaz.
- Satır kg maliyeti (v743): ekran ve gönderim aynı işlevi kullanır (`sfh_satir_kg`). C yalnız satırın `PALET_REFLERI` tanımlarından, E ürünün safisinden sayılır.
- E (özel maliyet) satırları henüz SEBO'ya yazılmaz. Taslakta yazılan Fatura No, GÇB No, Takip No, Gönderici, Avans, teslim bilgileri, Gönderim şekli, Masraf ve Notlar da şimdilik gönderilmez (yeni faturada boş / 0, düzeltmede SEBO'daki değer kalır; `NET_TUTAR` = tutar − SEBO'daki masraf). Düzeltmede KDV oranı da SEBO'dakidir. Ekran bunu gönderim onayında söyler.
