# SEBO Köprüsü — Alış Faturası aynası (dördüncü ayna modülü, salt okunur)

Durum: kod hazır (2026-12-15, v656). Tablolar migrate.php › **SEBO Köprüsü** kartıyla kurulur (kartı sahip çalıştırır). **SEBO'ya yazma/silme YOK**: ajan yalnız okur, site yalnız aynayı tutar. Alış faturası gönderimi kapsam DIŞI.

İstek (sahip, 2026-12-15): "Alış faturalarında da veri var, bu kısmı da yapsak iyi olur." Ekran, SEBO'nun "Alış Faturaları" listesindeki sütunlarla aynı bilgiyi verir.

## 1. SEBO yapısı (gerçek kopyada doğrulandı)

| SEBO tablosu | Kayıt | Not |
|---|---|---|
| `ALISFATURASI` | 619 | başlık |
| `ALISFATURADETAY` | 888 | satır; fatura başına en çok 20; `BELGE_REF` → başlık |
| `BIRIMLER` | 4 | 1 ADET · 2 KG · 3 MT · 4 KUTU (satırın `BIRIM_REF`'i) |

- Detay başlığa `BELGE_REF` ile bağlıdır. SEBO tetikleyicileri: `ALISFATURASI_AD0` (silme → detayı siler, GUNCE 'Silindi') · `_AU0` (İptal → detayı siler).
- Değişiklik günlüğü: `GUNCE`, `BELGE_TIPI = 'AF'` (`SEBO_ALIS_GUNCE_TIPI`, parametre olarak bağlanır).
- `FATURA_TIPI`: 1 = KAĞIT (616), 2 = E-FATURA (3; `E_PROFIL` TICARIFATURA). Kopyada `IADE` hep 0, `E_FATURA_REF` hep boş, `DOVIZ_KURU` 0 (tüm faturalar TL).
- **Bilerek okunmayan:** yalnız şoförün TC'si (`SOFOR_TC`). Diğer alanlar v751'den beri okunur (aşağıda "Ek alanlar").

### Ek alanlar (v751, ajan 1.31.0; kullanıcı 2026-12-27 "GO veriyorum")

- **Başlık:** cari şubesi, plasiyer, muhasebe fişi (yalnız numara), bildirim türü, işyeri ID, sıfat, ihracat işareti, gönderim şekli, teslim kodu, navlun, sigorta, plaka, şoför, telefon, şoför notu, nakliyeci, seri, çıkış yeri, teslim yeri, `NOTLAR` (en çok 2000 karakter). **Satır:** kâr oranı, tevkifat kodu (numara), alış / satış künyesi. Cari kartına ilçe eklendi.
- **Okuma:** `SEBO_ALIS_EK_BASLIK` / `SEBO_ALIS_EK_DETAY`; ayrı sorgu, tabloda hangi aday kolon varsa o okunur. Sorgu düşerse fatura ek alansız gider. `SERI`, `CIKIS_YERI`, `TESLIM_YERI` ve künye kolonlarının adları **tahmindir**, gerçek kopyada denenmedi. Bulunamayan alan için tablolardaki okunmayan kolonların adları (veri değil) SEBO Eşleme › Köprü kartında yazar.
- **Kayıt:** iki ayna tablosunda 24 yeni kolon (`sebo_alis_ek_kolonlar()`; migrate.php › "SEBO Köprüsü" kartı ekler, var olana dokunmaz). `NULL` = henüz okunmadı, `''` / `0` = okundu, SEBO'da boş. Alan bir turda gelmezse kayıtlı değer korunur. Stok giriş ve satış aynaları bu kolonları taşımaz.
- **Sıra:** önce migrate kartı, sonra köprü 1.31.0, sonra bir kez "Tam yeniden oku" (eski faturalar ancak o zaman dolar).

### SEBO toplam kuralları (619 faturanın / 888 satırın tamamında 0 fark)

- Brüt, İndirim (3 indirimin toplamı), Rüsum, KDV, KDV tevkifatı, Net = satır toplamları.
- Ara toplam = Brüt − İndirim · Matrah = Ara (+ Rüsum) · Net = Matrah + KDV (− tevkifat).
- Fatura toplamı = Belge (ödenecek) toplamı = Net.
- Satır: Brüt = round(Miktar × Fiyat, 2) · KDV = (Brüt − indirim + rüsum) × oran.
- SEBO ekranının altındaki **Diğer ödemeler / Kalan** cari hareket eşleştirmesinden hesaplanır; aynada YOKTUR. Yalnız faturaya bağlı ilk ödeme (`ILK_TAHSILAT`, "Belge ödemesi") taşınır.

## 2. Bileşenler

| Yer | İçerik |
|---|---|
| `config/sebo_kopru_sema.php` | `sebo_alis_tablolar()` (2 tablo: `sebo_alis_faturalari`, `sebo_alis_fatura_detaylari`) + `sebo_alis_hazir()`; yalnız migrate kartı |
| `config/sebo_firebird.php` | `SeboAlisKaynagi` (`alisGunce` · `alisBasliklarAralik` · `alisBasliklarRef` · `alisDetaylar`); kolon listeleri `SEBO_ALIS_BASLIK_KOLON` / `SEBO_ALIS_DETAY_KOLON` (birim kodu `BIRIMLER` alt sorgusu); 3 tablo bekçi beyaz listesinde |
| `tools/sebo_kopru/kopru_lib.php` | ajan **1.8.0**: `ajan_alis_satirlari()`; `aynaModulu('alis')` (`SEBO_AJAN_ALIS_SAYFA = 250`); tur sırası kart → kullanım → palet → gönderim → yükleme → fatura → **alış** → maliyet |
| `config/sebo_alis_core.php` | köprü eylemleri `alis` · `alis_sil` · `alis_tam_bitti` (diğer aynalarla aynı sözleşme: özet karması, satır sil-yeniden yaz, tam okuma sayım güvenliği, ilerleme `sebo_sync_state['alis']`); süzgeç / liste / ayrıntı / denetim (12 kural) |
| `config/sebo_kopru_core.php` | dağıtıcı + nabız `alis_hazir` / `alis_gunce`; ajan durumu beyaz listesinde `alis_gunce` |
| `sebo_alis_faturalari.php` | ekran (YALNIZ GET) |

## 3. Ekran — SEBO › SEBO Alış Faturaları

- **Liste** (varsayılan son 30 gün; belge no tarihi geçersiz kılar; cari (ünvan/kod), fatura tipi süzgeci; "SEBO'da silinenler"): Tarih · Belge No (İptal / İade / silindi rozeti) · Sayfa · F.Tipi · e-Durum (yalnız bir satırda değer varsa) · Kodu · Ünvanı (+ eşleşen kart) · Fatura Toplamı · Ödenecek Toplam · Brüt · İndirim · Matrah · Rüsum · KDV · KDV Tev. · Açıklama. Alt toplam iptal ve silinenleri katmaz.
- **Ayrıntı** (`?ref=`): başlık bilgileri (vade, irsaliye, iade belgesi, tutarlar, belge ödemesi, depo/şube, kullanıcı) · tutarlılık denetimi · satırlar (Stok · Miktar (KG tam sayı) · Birim · Fiyat · Brüt · İndirim · KDV % · KDV · Net · Açıklama).
- Telefonda tablolar kart olur (`tablo-kart`); görsel kontrol 390/768/1280 + koyu temiz.

### Fatura › Alış Faturaları (v695 ikiz; v750 SEBO ekranının görünümü, v751 ek alanlar)

Kullanıcı kararları: ikiz uygulama (2026-12-21); "Ref" yazılır, ekranda SEBO ayrımı gösterilmez (2026-12-24); SEBO nasıl çalışıyorsa öyle, pencereler SEBO'daki gibi açılır (2026-12-26). Kod `config/fatura_alis_liste.php` (ekran + çıktı), `config/fatura_sebo_alis.php` (ayna sorguları), `assets/fatura-alis.css|js`; diğer üç fatura sayfası değişmedi.

- **Tek liste:** bizim belgeler ile ayna faturaları tarihe göre karışık, SEBO listesinin sırasıyla 38 sütun (Tarih · Seri · Belge No · Sayfa · F.Tipi · e-Durum · İade · Kodu · Ünvanı · Fatura Toplamı · Ödenecek Toplam · Brüt · İndirim · Matrah · Rüsum · KDV · KDV Tevkifatı · Net Toplam · Navlun · Sigorta · Belge Ödemesi · Cari Şube · e-Profil · e-Belge Tipi · Plasiyer · Muh. Fiş · İhracat · Ref · Vade · Şube · İşlem · Kullanıcı · İşlem Zamanı). Bizde de açılmış ayna faturası bir kez, bizim belge olarak görünür. 200 satırlık sayfalar; toplamlar (alış / iade, para birimi başına, iptal hariç) bütün süzgecindir.
- **Kullanım (kullanıcı 2026-12-27: "palet fişi gibi"):** tek tık hücreyi seçer, çift tık / Enter / F4 faturayı açar, oklar · Home · End · PageUp · PageDown hücre gezdirir, Ctrl+C hücreyi kopyalar, F2 yeni fatura. Telefonda dokunmak açar. Esc / ✕ / Geri pencereyi kapatır.
- **Süzgeç:** seçili hücrede Boşluk (ya da Bul) palet fişindeki arama penceresini o sütunla açar; dokuz biçim (Başlayan … Eşit Olmayan), Tarih'te ayrıca "Bu tarihten itibaren / kadar", son seçenek "Her yerde (ürün dahil)". Süzme sunucuda, bütün sayfalarda: `?k[sütun]=mod:metin` (birden çok sütun birlikte), `?bas= ?bit= ?ara=`. Etkin süzgeçler alt şeritte çip, × ile kalkar; belge türü düğmeleri yok (kullanıcı 2026-12-27), iadeler İade sütununda aranır, eski `?tur=` bağı çalışmaya devam eder; yazdır ve Excel aynı süzgeci kullanır.
- **Araç düğmeleri (sağ üst):** Yazdır · Excel ▾ (CSV / XLSX) · Bul · F2 - Ekle (Aç düğmesi yok: çift tık açar, kullanıcı 2026-12-27). Alt şeritte seçili satırın Açıklama, Belge Ödemesi, Diğer Ödemeler, Toplam Ödeme ve Kalan'ı; hiç ödemesi yoksa kırmızı Veresiye rozeti.
- **Pencere:** kutulu form, üç sütun (cari · belge · diğer), çizgili 18 sütunlu satır tablosu (ilk 12'si SEBO sırasında), altta Nakliye / Künyeler / Notlar sekmeleri, toplam kutuları + seçili satırın oranları + KDV dökümü, sağda belge toplamları, durum çubuğu. Beyaz kutu belgenin alanı, gri kutu karttan gelen, kesik çizgili kutu henüz okunmayan alan (uydurma değer yazılmaz). Alanlar SEBO penceresiyle 2026-12-27'de tek tek karşılaştırıldı: Kodu'nun yanındaki kutu carinin REF'idir (çıkarım: fatura REF'i değil), Şubesi carinin şubesidir (`CARI_SUBE_REF`, v751'den beri numarasıyla; belgenin şubesi durum çubuğunda), belgenin Ref'i durum çubuğundadır. Yerel belgede Kopyala / İade / İptal aynen durur; ayna faturasında F2 - Ekle ve Yazdır.
- **Çıktı:** `fatura_cikti.php?sinif=alis&bicim=liste|xlsx|csv` (aynı sütunlar) ve `?sebo=REF` (tek fatura A4).
- Telefon (<768): satırlar kart (Belge No, Tarih, Ünvanı, Fatura Toplamı; farklıysa Ödenecek), pencere tam ekran.
- Ayna tabloları (`sebo_*`) hiç değişmez; cari alacağını ve stok girişini SEBO yazar. Görmek için Alış Faturaları + SEBO Alış Faturaları izni; ayna belgeleri depoya göre süzülmediğinden depo kısıtlı kullanıcıya gösterilmez.
- **Sonraki aşamalar (her biri ayrı "GO"):** plasiyer / cari şube / fiş adları (şimdilik "#numara").
- Test: `scripts/fatura_sebo_alis_smoke.php`, `scripts/fatura_alis_liste_smoke.js` (`FATURA_SHOT=<klasör>` ekran görüntüsü alır), `scripts/fatura_alis_kayit_smoke.php`, `scripts/fatura_alis_duzenle_smoke.js`.

### Satış Faturaları ikizi (v754; kullanıcı 2026-12-27 "alış faturalarının bir benzerini satış faturaları içinde yapalım")

- **Ekran:** `satis_faturalari.php` aynı liste ve pencereyi kullanır (`config/fatura_ikiz.php` · `fik()`); kaynak `sebo_satis_faturalari` + `sebo_satis_fatura_detaylari` (ajan 1.10.0 ve üstü zaten okur).
- **Satışa özgü:** satırda Üretici ve Rüsum %; pencerede tahsilat adları (Toplam Tahsilat · Diğer Tahsilatlar).
- **Ek alanlar (v756, ajan 1.34.0):** alışa v751'de eklenen 20 başlık + 4 satır kolonu satış aynasına da eklenir (`sebo_satis_ek_kolonlar`, yalnız migrate.php › SEBO Köprüsü kartı, ayrı GO). Sıra: kart → köprü 1.34.0 → "Tam yeniden oku". Kurulana kadar bu kutular boş gelir ama yazılabilir; yazılan bizde durur.
- **Düzeltme tablosu:** `fatura_satis_kayitlari` (migrate.php › SEBO Köprüsü kartı; `fatura_alis_kayitlari` ile aynı yapı). Yokken ayna faturaları salt okunur; Ekle aynı pencereyi açar, Kaydet kapalıdır ve pencere eksik kurulumu yazar (v756).
- **Çift sayım yok:** ayna satırları cariye / stoğa hareket yazmaz; bizde karşılığı olan (`sebo_satis_fatura_bag`) fatura listede bir kez görünür; Cari Ekstre bizim hareketlerimizi, SEBO Cari Hareketleri SEBO'nunkileri ayrı gösterir.
- **SEBO'ya yazılmaz;** ihracat faturaları ayrı kalır.

### Palet Fişleri gibi kullanım ve bütün alanlar (v756; kullanıcı 2026-12-27)

- **Liste:** sütun genişliği sürüklenir, başlık sürükleyerek sıralanır, Sütunlar menüsünden gizlenir; kişiye özel saklanır (`kullanici_ayarlar`, `assets/fatura-liste-duzen.js`). Sayfa ve süzgeç yalnız listeyi yeniler (`parca=liste`).
- **Pencere:** başlığından tutulup taşınır, kenarından boyutlanır, yeri hatırlanır. Ekle hem listede hem pencerede aynı pencerede en alttaki boş ürün satırına gider.
- **Yazılabilen alanlar:** cari şubesi ve plasiyer (numara), belge şubesi, seri, irsaliye, iade, teslim, gönderim, kur, HKS, navlun, sigorta, plaka, şoför, nakliyatçı, çıkış / teslim yeri, notlar; satırda ürün, miktar, birim, fiyat, parça, üç iskonto, KDV %, rüsum %, K.O %, tevkifat kodu ve oranı, künyeler, üretici, kap, marka, parti, açıklama.
- **Hesaplanan (yazılmaz):** brüt, iskonto, ara toplam, matrah, rüsum / KDV / tevkifat tutarı, net, fatura ve ödenecek toplam, ödeme toplamı, kalan. **Karttan gelen:** vergi dairesi / no, adres, ilçe / il, cari ve ürün kodu, GTN. **Sistem:** ref, kullanıcı, işlem, zaman, muhasebe fişi, e-durum.
- **Bilerek kapalı:** belge ödemesi (kasa hareketi doğurur) ve şoförün TC'si (hiç okunmaz).
- **Tevkifat:** satırın KDV'si × oran; Fatura Toplamı değişmez, Ödenecek Toplam düşer.

### Sevk İrsaliyeleri aynı düzende (v757; kullanıcı 2026-12-27 "Fatura düzeninde kur")

- **Ekran:** `sevk_irsaliyeleri.php` aynı liste ve pencereyi kullanır (`fik_sinif('irsaliye')`): sütun ayarı, hızlı açılış, taşınabilir pencere, ürün satırına giden Ekle, pencerede düzeltme.
- **Kaynak:** yalnız bizim belgelerimiz. SEBO'nun taranan kopyalarında irsaliye kaydı yoktur, ajan irsaliye okumaz; ayna tablosu eklenmedi.
- **Tablo:** `fatura_irsaliye_kayitlari` (migrate.php › SEBO Köprüsü kartı; diğer ikisiyle aynı yapı, ayrı GO). Yokken yeni irsaliye eski formla açılır, pencerede düzeltme ve silme kapalıdır.
- **Bağlar aynı kalır:** irsaliye stoğu bir kez düşer, cariye yazmaz; siparişten gelen satır siparişin kalanından düşer; "Faturaya dönüştür" stoğu yeniden düşmez. Faturaya dönüşmüş irsaliye düzeltilemez ve silinemez.
- **Düzeltme** = eski sürüm iptal + aynı numarayla yeni belge (satırlar yalnız eklenir).
- Test: `scripts/sevk_irsaliye_kayit_smoke.php`, `scripts/sevk_irsaliye_smoke.js`.

### Ödemeler ve Kalan (v753, ajan 1.32.0; kullanıcı 2026-12-27 "GO veriyorum")

- **SEBO'nun hesabı:** Toplam Ödeme = Belge Ödemesi + Diğer Ödemeler; Kalan = Ödenecek Toplam − Toplam Ödeme (iptalde 0). Hiç ödeme yoksa ve kalan varsa "Veresiye".
- **Kaynak:** Belge Ödemesi faturanın kendi `ILK_TAHSILAT`'ı (kasa / pos ref'iyle). Diğer ödemeler, kasa fişi / cari dekont / dövizli fiş / çek dekontu satırındaki `ILGI_BT = 'AF'` + `ILGI_REF = fatura REF` bağından. Ajan bağı cari hareketle birlikte gönderir (`cariIlgiEkle`), `sebo_cari_hareketleri.ilgi_bt / ilgi_ref`'e yazılır. `NULL` = okunmadı, `''` / `0` = okundu, bağ yok. Bağ okunamayan turda kayıtlı değer korunur.
- **Tahmin olan yerler (gerçek kopyada denenmedi):** `ILGI_*` alanının ödemeyi faturaya bağladığı; Nakit / Pos / Banka ayrımı (kasa ve hareket adından: POS, kredi kartı → Pos; banka, havale, EFT → Banka; kalanı Nakit). Kasa fişi olmayan ödeme (dekont, çek) yalnız Toplam'a girer. Ödenmiş bir fatura bizde "Veresiye" görünüyorsa bağ başka yerdedir: SEBO Eşleme › Köprü "Alış faturasında okunmayan alanlar" satırı ödeme tablolarının adlarını gösterir.
- **Sayılmayan:** faturanın kendi cari hareketi ve faturadan doğan kasa satırı (Belge Ödemesi'nde zaten var). TL olmayan bağlı ödeme varsa tutarlar karıştırılmaz, kutu "okunmadı" kalır. İadede yön ters.
- **Kod:** `config/fatura_alis_odeme.php` (`fao_*`, salt okunur). Düzeltme penceresinde Kalan yazdıkça yeni toplamdan hesaplanır; ödeme oradan yazılmaz.
- **Kurulum sırası:** migrate.php › "SEBO Köprüsü" kartı → köprü 1.32.0 → "Tam yeniden oku".

### Ekle · Düzelt · Sil (v752; kullanıcı 2026-12-27 "GO veriyorum": bir yeni tablo, kayıtlar bizde kalır, SEBO'ya gönderilmez)

- **Tablo:** `fatura_alis_kayitlari` (migrate.php › SEBO Köprüsü kartı). Tablo yokken sayfa v751'deki gibi salt okunur çalışır.
- **Pencere:** çift tık / Enter düzenlenebilir açar (`?duzenle=1&sebo=REF|id=N`), F2 boş form. Canlı toplam yalnız ön gösterimdir; kaydı sunucu tam sayıyla hesaplar. Enter sonraki kutu, oklar üst / alt satır, Ctrl+S kaydeder, kaydedilmemiş değişiklikte kapatırken sorar.
- **SEBO'dan gelen fatura:** düzeltme `sebo_ref` ile bu tabloda durur; ayna satırı değişmez, liste / pencere / çıktı düzeltilmiş hali gösterir. Cari ve stok hareketi yazılmaz (onu SEBO yazar).
- **Çakışma:** SEBO'da fatura sonradan değişirse (`ayna_ozet` farklı) SEBO'nunki görünür; bizim kayıt silinmez, pencerede "Düzeltmemi aç" ile yeniden açılıp kaydedilebilir.
- **Bizim fatura:** `fatura_belgeler` üzerinden mevcut çekirdekle yazılır; düzeltme = eski sürüm iptal + yeni belge (satırlar yalnız eklenir), ek alanlar bu tabloda `belge_id` ile.
- **Sil iki adımlı (SEBO gibi):** ilki iptal eder, ikincisi listeden kaldırır; satır tabloda `silindi` durur.
- **Eşzamanlı kayıt:** formdaki damga eskiyse kayıt reddedilir; aynı istek iki kez gelirse tek kayıt olur.
- **Uç:** yalnız `fatura_kaydet.php` (`alis_kaydet`, `alis_sil`). Çekirdek `config/fatura_alis_kayit.php` (`fak_*`), form `config/fatura_alis_form.php` (`faf_*`), ekran `assets/fatura-alis-duzenle.js`.

## 4. Yetki (varsayılan KAPALI, yönetici her zaman)

`muhasebe.sebo_alis_faturalari.read` (Roller › SEBO › SEBO Alış Faturaları › Gör) — ayna faturasını görmek için. Kapı `sebo_alis_can()` = `muhasebe_sayfa_can('sebo_alis_faturalari')`; menü, ana sayfa kartı ve sayfa aynı kapıyı kullanır. Eski izinlerden türetilmez, kurulum tohumunda yok.

## 5. Kurulum (sahip)

1. migrate.php › **SEBO Köprüsü** kartı → "✓ Alış faturası aynası var".
2. SEBO bilgisayarında köprü programını yeni paketle güncelleyin (ajan **1.8.0**). İlk turda alış aynası tam okunur; sonra GUNCE 'AF' ile artımlı.
3. Roller'de ilgili role sayfa Gör.

## 6. Test

- `php scripts/sebo_alis_smoke.php` — şema, ajan uçtan uca (tam/artımlı/silinme/sayım güvenliği), denetim, liste/toplam, yetki kapıları (yönetici · ilgisiz rol · yalnız Gör), ekran, statik (bekçi sorguları kabul eder, UPDATE'i reddeder).
- Gerçek kopya (yerel, repoya girmez): gerçek `SeboPdoOkuyucu` + ajan + site çekirdeği ile tek tur 2,0 sn, en büyük istek ~1,5 MB; ayna 619 fatura / 888 satır; denetim 0 ✗; Firebird toplamı (619 / 122.759.439,90 TL, KDV 4.793.816,11) aynayla kuruşu kuruşuna eşit; ikinci tur `degisiklik_yok`.
