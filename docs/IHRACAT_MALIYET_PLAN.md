# İhracat ve Maliyet: düzeltme planı

Bu dosyanın depodaki yeri: `docs/IHRACAT_MALIYET_PLAN.md`
Hazırlandığı kod: main `8dd5428`, sürüm v729, 26.12.2026. Satır numaraları o sürüme aittir. Satır tutmuyorsa işlev adıyla ya da verilen metinle arayın.

**Amaç:** `ihracat_maliyet.php` sayfası, Palet Fişleri (`palet_fisleri.php`) ve Yükleme Planları (`records.php`) kadar doğru, hızlı ve kullanışlı olsun.

> **Güncel durum (26.12.2026):** Aşama 1–4 ve 5. adımın 8 alanı bitti (v733–v738). Bundan sonraki iş **Bölüm 9**'dadır; Bölüm 9 ile önceki bölümler çelişirse Bölüm 9 geçerlidir. Kodlamayı artık Claude yapar.

**Kapsam:** Dört aşama kodlanacak. Her aşama ayrı dal, ayrı sürüm ve ayrı PR'dır. Dört aşamanın hiçbiri veritabanı değişikliği ya da SEBO'dan yeni bilgi istemez. Bölüm 7'deki işler **şimdi yapılmayacak**.

| Aşama | Konu | Durum |
|---|---|---|
| 1 | Sayılar doğru ve birbirini tutar olsun | yapılacak |
| 2 | Listeler Palet Fişleri düzenine geçsin | yapılacak |
| 3 | Taslak düzenleme rahat ve güvenli olsun | yapılacak |
| 4 | Bağlantılar, baskı ve yazılar | yapılacak |
| 5, 6, 7 | Yeni alanlar, eksik bilgiler, gönderim | **şimdi yapma** (Bölüm 7) |

Numaralar: "Bölüm 2.4" genel kuralları, "A2.4" 2. aşamanın dördüncü maddesini gösterir. "K2" karar tablosundaki satırdır.

---

## 1. Önce oku

1. `CLAUDE.md` (kökte). Adı başka bir araca ait olsa da projenin bütün kuralları oradadır ve bu iş için de geçerlidir.
2. `docs/SEBO_IHRACAT_FATURA.md`, `docs/SEBO_FATURA_HAZIRLAMA.md`, `docs/SEBO_MALIYET_COZUMLEME.md`: alanların anlamı ve hesap kuralları.
3. `.claude/skills/` altındaki şu dosyalar düz metin yönergedir, okuyup uygulayın:
   - her aşamada: `ilgili-testler/SKILL.md`, `surum-artir/SKILL.md`, `tasarim-sistemi/SKILL.md`, `buyuk-harf/SKILL.md`
   - 2. aşamada ayrıca: `excel-export/SKILL.md`, `kullanici-ayarlari/SKILL.md`
   - 4. aşamada ayrıca: `rol-yonetimi/SKILL.md`

## 2. Değişmez kurallar

### 2.1 Yayın
- `main` dalına giren her şey birkaç dakika içinde canlı siteye iner. Bu yüzden **main'e asla push etmeyin, PR'ı asla merge etmeyin**, otomatik merge açmayın.
- **1. aşamanın dalı hazır:** `im-asama-1-sayilar` uzak depoda açık ve bu dosya onun içindedir. Yeni dal açmayın; o dala geçin ve güncel main'i dala alın.
- Sonraki aşamalar için güncel main'den yeni dal açın: `im-asama-2-liste`, `im-asama-3-taslak`, `im-asama-4-baglanti`. Bu dosya main'e 1. aşamanın PR'ıyla girer.
- Aşama bitince PR açın, raporu yazın ve **durun**. Kullanıcı "canlıya al" demeden yayın olmaz; bir aşamanın onayı sonrakini kapsamaz.
- Sonraki aşamaya, önceki aşama main'e girdikten sonra ve kullanıcı isteyince başlayın.
- Sunucuya bağlanmayın, `migrate.php` çalıştırmayın, canlı veritabanına bağlanmayın.

### 2.2 Sürüm numarası
- Başka dallar da main'i ve sürümü sık değiştiriyor. Sürümü baştan seçmeyin.
- PR hazır olmadan hemen önce `git fetch origin main` yapın, main'i dalınıza alın, testleri yeniden koşun, sonra **yeni sürüm = main'deki sürüm + 1** yapın.
- Aynı sayı üç yerdedir: `config/helpers.php` içinde `APP_SURUM`, `sw.js` içinde `CACHE_NAME`, `CLAUDE.md` içinde "SW Cache" satırı. Üçü eşit olmalı. Yöntem: `surum-artir/SKILL.md`.

### 2.3 Veri ve SEBO
- Mevcut hiçbir kayıt silinmez, toplu düzeltilmez, yeniden yazılmaz. Geçmişe dönük düzeltme betiği yok.
- SEBO'dan okunan tablolara (`sebo_ihracat_*`, `sebo_yukleme_*`, `sebo_palet_*`, `sebo_kartlar`, `sebo_maliyet_*`) yazılmaz ve yapıları değişmez.
- *(v762 ile değişti, bkz. 9.6: ayrı gönder düğmesi yok, Kaydet yazar.)* SEBO'ya gönderme **kapalı ve olduğu gibi kalır**. `config/sebo_fatura_yaz.php` değiştirilmez; yalnız `sfy_kdv_orani()` okuma amacıyla çağrılabilir. Sayfadaki "SEBO'ya gönder" ve "SEBO'da iptal et" düğmeleri, metinleri ve koşulları aynı kalır.
- Köprü programına ve köprü sürümüne dokunulmaz.
- Yeni tablo, yeni kolon, `migrate.php` kartı yok. İhtiyaç çıkarsa kod yazmadan durup sorun.

### 2.4 Kullanım
- **Yeni kilit eklenmez.** Kullanıcı kolay düzenleme istiyor; uyarı gösterilebilir ama iş engellenmez. Bu planda yazılı tek durdurmalar: belirsiz sayı sorusu (A1.4) ve eski ekran uyarısı (A3.1).
- Bizim alan adlarımız kalır: "Net KG", "Brüt KG", "Fatura KG", "Fire". SEBO'daki adlarla değiştirilmez.
- İki sistem ikizdir. Etiketlerde yalnız **"Ref"** yazılır, "SEBO Ref" yazılmaz; ekranda SEBO ayrımı gösterilmez.
- **K/Z her yerde KDV dahildir.** KG tam sayı gösterilir.
- Listede satırın tamamı tıklanır.
- Yeni liste düzeni icat edilmez; Palet Fişleri ve Yükleme Planları düzeni kullanılır.
- Telefon görünümü (768 px altı) bozulmaz.

### 2.5 Dokunulmayacak dosyalar
- Kantar (Mal Kabul) dosyaları, `reports.php`, `stok.php`: başka bir iş şu an bunları değiştiriyor.
- `config/helpers.php`: yalnız sürüm satırı değişir. İçindeki `pf_canli_yanit()` ve `pf_sayfa_ilk_boy()` **çağrılır, düzenlenmez**.
- `assets/canli-liste.js`, `assets/records-liste.js`, `assets/palet-fisleri.js`, `assets/palet-fisleri.css`: örnek alınır ve kullanılır, düzenlenmez. Sayfaya özel stil `assets/ihracat_maliyet.css` içine yazılır.
- `palet_fisleri.php` değiştirilmez. Yükleme Planı ekranlarında yalnız A4.1'de yazılı bağlantı noktaları değişir.

### 2.6 Kod
- PHP 8.3. Sorgular hem MySQL hem SQLite'ta çalışmalı (testler SQLite kullanır). `CAST`, `CONCAT` gibi farklı davranan işlevlerde `scripts/sebo_mysql_sorgu_smoke.php` örneğine bakın.
- Her POST'ta `csrf_check`, her yazmada `can()`/`sfh_islem_can()` denetimi, her önemli yazmada `audit_log_event`.
- `ihracat_maliyet.php` yalnız okur, `$_POST` kullanmaz; taslak yazan tek uç `sebo_fatura_hazirla_kaydet.php`'dir. Tek istisna 2. aşamadaki tablo düzeni kaydıdır, onun yeri A2.4'te yazılıdır.
- Maliyet ve K/Z bilgisi yalnız yetkisi olana gider. Yetki sayfada, Excel'de, baskıda, canlı yenilemede ve HTML içindeki `data-` değerlerinde ayrı ayrı denetlenir. Fatura tarafında `$seboMaliyetCan`, taslak tarafında bugünkü taslak yetkisi geçerlidir.

---

## 3. Karar tablosu

Aşağıdakilerin hiçbirine kullanıcı henüz kesin yanıt vermedi. Kodlarken **varsayılanı** kullanın, raporda hangi varsayılanı kullandığınızı yazın. Karar değişirse tek yerden dönebilecek biçimde kodlayın (tek işlev ya da tek sabit).

| No | Karar | Kullanılacak varsayılan (değiştirilebilir) | Nerede |
|---|---|---|---|
| K1 | Maliyeti girilmemiş fatura toplam K/Z'ye girsin mi? | Girmez; ayrıca adedi ve tutarı gösterilir | A1.1 |
| K2 | "1.250" yazılınca ne olsun? | Kaydetmeden önce sorulur: 1250 mi, 1,25 mi | A1.4 |
| K3 | Yeni taslakta KDV oranı | v738'e kadar: aynı carinin son faturasındaki oran, "tahmini" yazısıyla. **Karar 26.12.2026: SEBO gibi 0 ile başlar, elle değişir** (Bölüm 9, 4. aşama) | A1.3 |
| K4 | Sayfayı kim görsün? | Bugünkü yetki aynen kalır; depo kısıtı eklenmez | tümü |
| K5 | Taslakta hangi yeni alanlar düzenlensin? | **Sahip 26.12.2026 GO (`v738`):** Sadece 8 alan — Belge: Fatura No (Logo), GÇB No (20), Takip No (20), Gönderici (80), Avans; Sevk: Teslim kodu (10), Teslim yeri (60), Çıkış yeri (60) (`sebo_fatura_taslak_ek`). KDV oranı ve elle gider satırı kapsam dışı. | Bölüm 7 |
| K6 | Listede açma | Tek tık satırı açar; ok tuşlarıyla satır seçilir, Enter açar | A2.2 |
| K7 | İki kişi aynı taslağı kaydederse | İkinci kayıt önce uyarılır, isterse yine de kaydeder | A3.1 |
| K8 | Yazdırınca maliyet görünsün mü? | İki seçenek: maliyetsiz (ilk seçenek) ve maliyetli | A4.4 |

---

## 4. Aşama 1: Sayılar

Dal: `im-asama-1-sayilar` (hazır, yeni dal açmayın). Amaç: ekrandaki hiçbir sayı yanıltmasın, kartlar birbirini tutsun.

### A1.1 Maliyeti olmayan fatura kâr gibi görünüyor

**Bugün:** Maliyeti girilmemiş faturada Maliyet 0,00 yazıyor, tutarın tamamı yeşil kâr görünüyor ve toplam K/Z'ye giriyor.

**İstenen:**
- Listede ve faturanın içinde böyle bir faturanın Maliyet ve K/Z hücresinde sayı yerine **"maliyet yok"** rozeti çıkar.
- Bu faturalar toplam K/Z'ye girmez (K1).

**Yapılacak:**
- `config/ihracat_maliyet_core.php`: `im_kz()` (39) yanına `im_kz_durum(array $b): string` ekleyin. Dönüşler `'kur_yok'`, `'maliyet_yok'`, `'var'`. Kur yoksa öncelik `'kur_yok'`. "Maliyet yok" tanımı bugünkü "Maliyeti yok" süzgeciyle aynı: `maliyet_tutar` NULL ya da 0.
- `im_kz()` maliyeti olmayan faturada `null` dönsün. K1 değişirse yalnız bu iki işlev ve A1.2'deki sorgu değişir.
- `ihracat_maliyet.php`: liste hücreleri (583) ve fatura içi Toplamlar (241-251) duruma göre rozet bassın. `$kz` biçimleyicisi (45) null için hep "kur yok" yazıyor; iki durumu ayırın.
- Maliyeti hiç olmayan faturada Satırlar tablosundaki satır K/Z değerleri ve satır maliyeti de 0,00 ya da kâr göstermesin.

### A1.2 Özet kartları birbirini tutmuyor

**Bugün:** Kuru girilmemiş bir fatura varken Tutar 1.025.920 eksi Maliyet 204.400, K/Z kartındaki 836.120'ye eşit çıkmıyor. Fark 14.600, yani kuru olmayan faturanın maliyeti. Nedeni `sebo_fatura_liste()` (`config/sebo_fatura_core.php` 316): Tutar ve K/Z kursuz faturayı dışarıda bırakıyor, Maliyet bırakmıyor.

**İstenen:** Her etkin fatura (iptal ve silinen hariç) üç gruptan **yalnız birinde** sayılır:
1. hesaba giren (kuru ve maliyeti var)
2. maliyeti yok (kuru var)
3. kuru yok

Kartlar: Fatura, Fatura KG, Tutar (TL), Maliyet (TL), K/Z (TL). Altında tek satır açıklama:

> K/Z hesabı: 900.000,00 tutar eksi 189.800,00 maliyet · 14 fatura. Hesap dışı: 2 faturanın maliyeti yok (tutarı 125.920,00), 1 faturanın kuru yok (maliyeti 14.600,00).

- Maliyet kartı yalnız hesaba giren faturaların maliyetidir.
- Sıfır olan "hesap dışı" parçası yazılmaz. Hesap dışı yoksa satır da yazılmaz.
- "2 faturanın maliyeti yok" yazısı listeyi "Maliyeti yok" süzgeciyle açan bağlantı olsun.
- Maliyet yetkisi olmayan bu satırı görmez; yalnız bugünkü "Kuru girilmemiş N döviz faturası" notunu görür.

**Yapılacak:** `sebo_fatura_liste()` sorgusunda `$kurYok` yanına `$malYok` koşulu ekleyin. `toplam` dizisine `kz_tutar`, `kz_maliyet`, `kz_fatura`, `maliyetsiz`, `maliyetsiz_tutar`, `kur_yok_maliyet` ekleyin; var olan anahtarları (`tl_tutar`, `maliyet`, `kz`, `kur_yok`) silmeyin.

**Denklem (testte birebir doğrulanacak):** `kz = kz_tutar − kz_maliyet`, `tl_tutar = kz_tutar + maliyetsiz_tutar`, `maliyet = kz_maliyet + kur_yok_maliyet`, `fatura = kz_fatura + maliyetsiz + kur_yok`.

### A1.3 Aynı taslağın K/Z'si listede başka, içeride başka

**Bugün:** Taslak listesi KDV'siz hesaplıyor (49.400), taslağın içi KDV'li (49.720). Yeni taslakta KDV "—" ve K/Z KDV'siz.

**İstenen:** Taslaklar listesi, taslağın içi ve tarayıcıdaki canlı hesap aynı K/Z'yi verir.

**Yapılacak:**
- `config/ihracat_maliyet_core.php`: `im_taslak_kdv(PDO $pdo, array $taslak): array{oran:float,kaynak:string}` ekleyin.
  - `kaynak = 'fatura'`: düzeltme taslağında faturanın kendi oranı.
  - `kaynak = 'son'`: yeni taslakta aynı carinin son faturası.
  - `kaynak = 'yok'`: cari için hiç fatura yok, oran 0.
  - Oran değeri `sfy_kdv_orani()` (`config/sebo_fatura_yaz.php` 43) ile aynı çıkmalı ki ekrandaki hesap ileride gönderilecek olanla aynı olsun. O dosyayı değiştirmeyin.
  - Taslak listesinde aynı cari için tekrar tekrar sorgu atmayın; istek içinde önbellekleyin.
- `im_taslak_toplam(array $taslak, array $satirlar|toplamlar, float $kdvOran)` gibi tek bir işlev Tutar (TL), Maliyet ve K/Z'yi üretsin. Hem taslak içi (`ihracat_maliyet.php` 266 ve sonrası, `$kdvTl`, `$tlTutar`, `$karKdv`) hem Taslaklar sekmesi (`$karT`) bunu kullansın.
- KDV yazısı: `'fatura'` için "KDV %20", `'son'` için "KDV %20 (tahmini, son faturadan)", `'yok'` için "KDV %0 (bu cariye daha önce fatura yok)".
- Formdaki `data-kdv` artık her zaman dolu olur; `assets/sebo_fatura_hazirla.js` içindeki `toplamlar()` aynı oranı kullanır.
- "Taslak listesinde K/Z KDV'siz gösterilir" dipnotu ve "Yeni taslakta KDV oranı fatura kesilince belli olur" yazısı kalkar.
- **Formülü değiştirmeyin:** Tutar (TL) = tutar × kur + KDV tutarı, KDV tutarı = tutar × oran ÷ 100. Döviz faturasında KDV'nin kurla çarpılmaması SEBO'nun kuralıdır (`docs/SEBO_IHRACAT_FATURA.md`, `sebo_fatura_tl_tutar()`).
- Fiyatı bulunamayan kalemi olan taslak listede K/Z'nin yanında "eksik fiyat" rozeti taşır (bkz. A1.5).

### A1.4 "1.250" sessizce 1,25 oluyor

**Bugün:** Kullanıcı bin iki yüz elli için "1.250" yazınca program 1,25 kaydediyor ve "Taslak kaydedildi." diyor. "15.000" de 15 oluyor. Virgüllü yazımlar doğru: "1.250,50" 1250,5 ve "12,5" 12,5.

**İstenen (K2):** Program tahmin etmez, kaydetmeden önce sorar. Kilo fiyatı gerçekten 1,250 olabilir.

**Belirsiz yazım tanımı:** virgül yok ve metin `^\d{1,3}(\.\d{3})+$` kalıbında. Örnek: `1.250`, `15.000`, `1.234.567`. `12.5`, `1250.75`, `1.250,50` belirsiz değildir.

**Yapılacak:**
- `assets/sebo_fatura_hazirla.js`: Kaydet'e basılınca formdaki `kur`, `fire`, `fiyat`, `tutar`, `mmiktar`, `mfiyat`, `mtutar` kutularını tarayın. Belirsiz olan varsa tek pencerede hepsini listeleyin: alan adı, yazılan değer ve iki düğme: **1250** ve **1,25**. Birden çok nokta varsa (`1.234.567`) tek anlam vardır; sormadan 1234567 yazın.
- Seçim kutuya açık biçimde yazılır (`1250` ya da `1,25`), `input` olayı tetiklenir, toplamlar güncellenir. Hepsi seçilince form gönderilir. Vazgeç, forma döner ve hiçbir şey kaydedilmez.
- Pencere `<dialog>` ile, sitedeki pencere düzeninde; `confirm()` kullanmayın. Klavyeyle kullanılabilir olsun.
- Sunucu koruması: `config/sebo_fatura_hazirla_core.php` içinde `sfh_belirsiz_sayi(string $v): bool` ekleyin. `sfh_girdi()` (501) **yalnız kullanıcının gönderdiği** değerlerde belirsiz yazım görürse kaydı reddeder: `Satır 2 fiyat: "1.250" iki türlü okunabilir. 1250 ya da 1,25 yazın.` Yazılanlar bugünkü gibi formda kalır.
- Veritabanından gelen yedek değerlerde bu denetimi çalıştırmayın; `1.125` gibi kayıtlı bir fiyat yanlışlıkla reddedilir. `sfh_sayi()` (42) ondalık davranışını da bozmayın, testleri var.
- Diğer modüllerin sayı okumasına dokunmayın.

### A1.5 Fiyatı bulunamayan maliyet kalemi 0 yazılıyor

**Bugün:** Fiyat bulunamayınca 0 kaydediliyor; üstte yalnız "N maliyet kaleminin fiyatı bulunamadı" yazıyor, hangisi olduğu belli değil.

**İstenen:**
- O kalemin satırı işaretlenir ve kutunun altında "fiyat girilmedi" yazar. Üstteki uyarı ilk eksik satıra götüren bağlantı olur.
- K/Z yanında "eksik fiyat var" rozeti çıkar.
- Kayıt engellenmez.

**Yapılacak:** Eksik ölçütü `sfh_ozet()` (172) içindeki `fiyat_kaynak = 'yok'` olarak kalır; `config/sebo_fatura_hazirla_core.php` içindeki öneri kuralları değişmez. Kullanıcı 0'ı bilerek yazarsa bugünkü kural bunu ayırt edemez; yeni durum icat etmeyin, raporda not edin. JS tarafında kutuya fiyat yazılınca işaret hemen kalkar.

### A1.6 Sekme sayısı kartla tutmuyor

**Bugün:** Faturalar sekmesinde 18, kartta 17 yazıyor; sekme iptal edilen faturayı da sayıyor (`sebo_fatura_durum()` 472).

**İstenen:** Sekme sayısı iptal ve silinen hariç tüm faturalardır. Karttan farklı olması yalnız tarih süzgecinden gelir; sekme sayısının ipucunda "Tüm tarihler, iptal ve silinen hariç" yazar.

**Yapılacak:** `sebo_fatura_durum()` çıktısına yeni bir anahtar ekleyin (`gecerli`). `aktif` başka yerde de kullanılıyor, anlamını değiştirmeyin.

### A1.7 Süzgeçler birbirini sessizce eziyor

**Bugün:** Belge No yazılınca Fatura No ve tarih aralığı yok sayılıyor, ekranda belirtilmiyor.

**İstenen:** Belge No ve Fatura No birlikte doluysa ikisi de uygulanır. Numarayla aramada tarih aralığının uygulanmaması kalır (eski faturayı bulmak için gerekli) ama tablonun üstünde yazar: "Belge No ile aranıyor, tarih aralığı uygulanmadı."

**Yapılacak:** `sebo_fatura_liste()` başındaki `if / elseif / else`.

### Aşama 1: değişmeyecekler
- Satır maliyet dağılımı kuralı (`im_satir_dagilim`, `sfh_ozet` içindeki `satir_maliyet`), maliyet önerisi, KDV formülü.
- Kayıtlı taslaklardaki değerler. Daha önce 1,25 diye kaydedilmiş olanlar otomatik düzeltilmez.
- Liste görünümü. O 2. aşamanın işi.

### Aşama 1: testler
Çalışır durumda olması gerekenler (v729'da hepsi geçti):

```bash
php scripts/ihracat_maliyet_smoke.php        # 48
php scripts/sebo_fatura_smoke.php            # 57
php scripts/sebo_fatura_hazirla_smoke.php    # 88
php scripts/sebo_maliyet_smoke.php           # 46
php scripts/fatura_sebo_ihracat_smoke.php    # 38
php scripts/rol_kapilari_smoke.php
bash scripts/tum_testler.sh
```

Eklenecek denetimler:
- `ihracat_maliyet_smoke.php`: `im_kz_durum` üç durum; maliyetsiz fatura listede "maliyet yok"; dört denklem (maliyetsiz, kursuz, hem kursuz hem maliyetsiz ve normal faturayla); taslak listesi ile taslak içi K/Z'nin aynı olması; KDV'nin üç kaynağı; sekme sayısının iptali saymaması; maliyet yetkisi olmayan kullanıcının K/Z açıklama satırını hiç görmemesi.
- `sebo_fatura_hazirla_smoke.php`: `sfh_belirsiz_sayi` için `1.250`, `15.000`, `1.234.567`, `12.5`, `1250.75`, `1.250,50`, `1250`; belirsiz değerle kayıtta hiçbir şeyin yazılmaması; kayıtlı fiyatı 1.125 olan taslağın dokunulmadan kaydedilebilmesi.
- `sebo_fatura_smoke.php`: Belge No ile Fatura No'nun birlikte uygulanması.

Var olan bir denetim yeni davranışla çelişirse metnini bilerek güncelleyin; denetimi silmeyin, atlamayın. Raporda hangi denetimi neden değiştirdiğinizi yazın.

### Aşama 1: elle kabul (bilgisayar ve telefon)
1. Maliyeti olmayan bir fatura listede "maliyet yok" yazıyor, yeşil kâr görünmüyor.
2. Maliyet kartı ile K/Z kartı toplanınca, "hesap dışı" yoksa Tutar kartını veriyor. "Hesap dışı" varsa farkı alttaki satır açıklıyor.
3. Bir taslağın listedeki K/Z'si, taslağı açınca görünenle aynı.
4. Maliyet fiyatına "1.250" yazıp Kaydet'e basınca soru geliyor. 1250 seçilince 1.250,00 üzerinden hesaplanıyor. Vazgeçilince kayıt olmuyor.
5. "12,5" yazınca soru gelmiyor.
6. Fiyatı olmayan maliyet kalemi satırında işaretli; uyarıya basınca o satıra gidiyor.

---

## 5. Aşama 2: Listeler Palet Fişleri düzenine geçsin

Dal: `im-asama-2-liste`. Aşama 1 main'e girmiş olmalı.

**Örnek alınacak sayfa:** `records.php` (195-305) ile `assets/records-liste.js`. Palet Fişleri düzeninin daha sade ve yeni hâlidir. Aynı sınıflar (`pf-page`, `pf-top`, `pf-filtre`, `pf-tb`, `pf-table`, `pf-cell`, `pf-bottom`, `pf-kart`, `pf-foot`), aynı stil dosyası (`assets/palet-fisleri.css`).

### A2.1 Bugünkü sorunlar
- 1440 px ekranda Maliyet yarım, K/Z hiç görünmüyor.
- Dokuz kutulu süzgeç iki satır kaplıyor, her seferinde "Getir" gerekiyor.
- Araç çubuğu, Excel, listeyi yazdırma, sabit alt toplam, sütun ayarı ve canlı yenileme yok.
- Telefonda ilk faturayı görmek için yaklaşık bir buçuk ekran kaydırmak gerekiyor; 18 fatura yaklaşık 7.800 px. Palet Fişleri'nde tek ekrana 16 satır ve toplamlar sığıyor.
- "Faturası kesilmemiş yüklemeler" sekmesinde yalnız başlangıç tarihi var; arama ve toplam yok, satırların çoğu tıklanmıyor.
- "Taslaklar" sekmesinde arama ve toplam yok; taslak "#2" diye görünüyor.

### A2.2 Faturalar sekmesi
- **Üst çubuk:** başlık, Başlangıç, Bitiş, tek "Ara" kutusu, "Süzgeç ▾" düğmesi, araçlar: ⎙ Yazdır, Excel (CSV ve XLSX), ⌕ Bul, ＋ F2 Fatura aç. F2 "Faturası kesilmemiş yüklemeler" sekmesini açar.
- Tarih değişince ya da Ara kutusunda Enter'a basınca liste kendiliğinden gelir; "Getir" düğmesi kalkar.
- **Ara (`ara` parametresi):** belge no, fatura no, takip no, cari adı ve kodu, açıklama, bağlı araç yüklemesinin plakası ve parti numarası. Sayı yazılırsa belge no ve fatura no tam eşleşir. Uygulama `sebo_fatura_suzgec()` (292) ve `sebo_fatura_liste()` içinde; LIKE kaçışlarını var olan `!` yöntemiyle yapın.
- **"Süzgeç ▾" içinde:** Belge No, Fatura No, Cari, Takip No, Döviz, Maliyeti yok, Silinenler. Eski parametre adları çalışmaya devam eder (kayıtlı bağlantılar bozulmasın). Etkin süzgeçler alt satırda tek tek kaldırılabilir etiketlerle görünür.
- **Sütun sırası (varsayılan):** Tarih, Belge No, Cari, Fatura No, Fatura KG, Tutar, Döviz, Tutar (TL), Maliyet (TL), K/Z (TL), Palet, Adet, Fire, Takip No, Gönderici, Çıkış / Teslim, Avans, Açıklama, Ref. 1280 px ekranda ilk on sütun yatay kaydırmadan görünmeli.
- **Tıklama (K6):** Bul ve ok tuşları için hücre seçimi vardır, ama tek tık satırı açar; Enter seçili satırı açar. Satırda `class="row-link"` ve `data-href` kalır (testler ve sahibin kuralı). `records-liste.js` çift tıkla açar, bu fark bilinçlidir.
- **Bul:** Boşluk tuşu ya da düğme. Pencerede sütun seçimi olur; varsayılan sütun Cari. Tek tık satırı açtığı için sütun tıklayarak seçilemez.
- **Alt kartlar (hep görünür):** Fatura, Fatura KG, Tutar (TL), Maliyet (TL), K/Z (TL). Değerler süzgecin **tamamını** kapsar, yalnız ekrandaki sayfayı değil. Bul uygulanınca kartlar görünen satırların toplamına döner ve alt satırda "Bul: 12 satır" yazar; aşama 1'deki üç grup kuralı burada da geçerlidir. "Hesap dışı" satırı alt satırda durur.
- **Döviz bazında toplam** kaybolmaz; alt satırdaki "Döviz toplamları ▾" ile açılır.
- **Sütunlar:** sürükleyerek taşıma, genişlik, gizleme; kişiye göre saklanır (A2.4).
- **Canlı yenileme:** 5 saniyede bir (A2.4).

### A2.3 Diğer iki sekme
- **Faturası kesilmemiş yüklemeler:** aynı üst çubuk (Başlangıç, Bitiş, Ara), alt kartlar (Yükleme, Palet, Net KG), alt satırda kayıt sayısı. Ara: belge no, cari, parti no, plaka. Satırın tamamı tıklanır: taslağı olan taslağı açar, olmayan araç yüklemesini açar. "Fatura aç" düğmesi satırda kalır ve satır tıklamasını tetiklemez. `sfh_yukleme_adaylari()` (324) 300 kayıtla sınırlı; sınıra ulaşıldığında bunu ekranda yazın.
- **Taslaklar:** Ara (araç yüklemesi belge no, plaka, cari), durum süzgeci (Taslak, Düzeltme, Yükleme değişti, Faturası kesildi), alt kartlar (Taslak, Fatura KG, Maliyet, K/Z). "#2" yerine araç yüklemesinin belge no ve plakası; taslak numarası küçük yazıyla yanında. `sfh_taslak_liste()` (339) 500 ile sınırlı, aynı uyarı burada da.
- Farklı dövizlerin tutarı tek toplamda toplanmaz.

### A2.4 Teknik yerler
- `ihracat_maliyet.php` bugün `render_header`'ı (71) liste verisinden önce çağırıyor. Excel ve `?canli=` yanıtı için liste verisi ve satır HTML'i `render_header`'dan **önce** üretilmeli. Dosya çok büyürse liste sekmelerini `config/ihracat_maliyet_liste.php` içine alın.
- **Canlı yenileme:** `records.php`'deki sıra: satırlar `ob_start()` ile üretilir, `pf_canli_yanit($govde, $alt)` çağrılır, sonra `render_header`. İstemcide önce `assets/canli-liste.js`, sonra yeni dosya `assets/ihracat-maliyet-liste.js`. Özet kartları da yenilensin: `canli-liste.js` düzenlenmeden, kart değerlerini `$alt` içinde gizli olarak taşıyıp `uygulandi` içinde yerlerine yazın. Yenileme; seçimi, kaydırmayı, Bul süzgecini ve açık pencereyi bozmaz. Her sekme kendi izini taşır.
- **Kişisel tablo düzeni:** anahtar `ihracat_maliyet.tablo` (gerekirse sekmeler için `ihracat_maliyet.taslak`, `ihracat_maliyet.yukleme`). Üç yere eklenir: `config/kullanici_tercih.php` `kt_dogrula()` (63) izinli sütun listesi, `config/kullanici_ayar.php` `ka_tablo_tercihleri()` (140) ve sayfanın yapılandırması. Tablo zaten var, veritabanı değişikliği gerekmez. İstemci anahtarı tarayıcıda da yedekler (`records-liste.js` 297-311).
- **Düzeni kaydeden uç:** `ihracat_maliyet.php` POST kabul etmez ve bir test bunu denetler. Kaydı ayrı küçük bir uca koyun: `ihracat_maliyet_tercih.php`. Yalnız POST, giriş + `im_can()` + `csrf_check`, yalnız bu sayfanın anahtarları. Örnek: `records.php` 21-31.
- **Excel:** `config/xlsx_export.php` (`export_menu` 480, `xlsx_indir` 418, `export_audit` 497), örnek `records.php` 160-194. `reports.export` yetkisi istenir. Süzgecin tamamı iner, yalnız ekrandaki sayfa değil. Maliyet ve K/Z sütunları yalnız `$seboMaliyetCan` varsa. Tutarlar sayı, tarihler tarih türünde. "maliyet yok" ve "kur yok" hücreleri boş kalır, ayrı "Durum" sütununda yazar. Üç sekmenin üçünde de olsun.
- **Yazdır:** görünen satırları ve toplamları yazdırır; örnek `records-liste.js` 262-287.
- `BELGE NO` araması gibi teknik kutularda `data-buyuk-harf="hayir"` kalır, metin aramaları büyük harfe çevrilir (`buyuk-harf/SKILL.md`).

### Aşama 2: değişmeyecekler
- Aşama 1'de kurulan hesaplar, taslak ve fatura detay ekranları, yetki kapıları, menü.
- Sayfa başına kayıt sayısı (`SEBO_FATURA_SAYFA` = 100) `sebo_fatura_core.php` kullanan başka ekran varsa değişmez; bu sayfa için ayrı sabit tanımlayabilirsiniz.

### Aşama 2: testler
Aşama 1'dekiler ve ayrıca:

```bash
php scripts/canli_liste_smoke.php
php scripts/yukleme_planlari_liste_smoke.php
php scripts/palet_fisleri_ekle_smoke.php
php scripts/nav_muhasebe_static_smoke.php
bash scripts/tum_testler.sh --js
```

- Eklenecek: `scripts/ihracat_maliyet_liste_smoke.php` (Ara alanlarının her biri; eski parametreler; yetkisiz kullanıcıda Maliyet ve K/Z'nin HTML'de, `data-` değerlerinde, CSV'de, XLSX'te ve `?canli=` yanıtında bulunmaması; `reports.export` olmadan indirme reddi; Excel satır sayısının süzgecin tamamına eşit olması; aynı ize kısa yanıt; tercih ucunda CSRF ve yabancı anahtar reddi).
- Eklenecek: `scripts/ihracat_maliyet_liste_smoke.js` (Playwright): tek tık açar, ok ve Enter, Bul, sütun gizleme, F2, canlı satır ekleme. Örnek: `scripts/canli_liste_smoke.js`. Render gerekiyorsa `scripts/tum_testler.sh` içindeki `js_hazirla()` tablosuna ekleyin.
- `scripts/kullanici_*` testleri varsa tablo tercihi listesinin yeni anahtarla güncellendiğini doğrulayın.

### Aşama 2: elle kabul
1. Bilgisayarda (1280 ve 1440 px) K/Z yatay kaydırmadan görünüyor.
2. Plaka yazıp Enter'a basınca o aracın faturası geliyor.
3. Toplam kartları sayfayı kaydırınca da altta duruyor.
4. Bir sütun gizlenip sayfa yenilenince gizli kalıyor.
5. Excel'deki satır sayısı ve toplamlar ekrandaki kartlarla aynı.
6. Telefonda (390 px) sayfa açılınca kaydırmadan en az 8 fatura ve toplamlar görünüyor; sayfa sağa sola taşmıyor, yalnız tablo kendi içinde kayıyor.
7. Başka bir sekmede bir taslak kaydedilince liste birkaç saniyede güncelleniyor.
8. Maliyet yetkisi olmayan bir kullanıcı maliyeti ne ekranda ne Excel'de görüyor.

---

## 6. Aşama 3 ve 4

### Aşama 3: Taslak düzenleme

Dal: `im-asama-3-taslak`.

#### A3.1 İki pencere birbirinin kaydını siliyor
**Bugün:** Aynı taslak iki yerde açıkken ikinci kayıt birincisini sessizce eziyor (kur 42 iken 40'a döndü).

**İstenen (K7):** İkinci kayıtta durulur, yazılanlar ekranda kalır ve şu yazar: "Bu taslak siz açtıktan sonra değişti (AD SOYAD, 14:32). Yazdıklarınız duruyor. Yine de sizinkini kaydetmek için Kaydet'e yeniden basın ya da son hâli yükleyin." Değişen kutuların altında kayıtlı değer görünür: "kayıtlı: 42". Kilit yoktur; ikinci Kaydet bilerek üzerine yazar.

**Yapılacak:**
- `config/sebo_fatura_hazirla_core.php`: `sfh_taslak_damga(array $t): string`. `sfh_taslak_getir()` çıktısından; tarih, kur, açıklama, durum, `yukleme_hash`, satırların `id, fire, fiyat, tutar` ve maliyetlerin `id, miktar, fiyat, tutar` değerlerinin özeti. Ondalıkları sabit basamakla yazın ki MySQL ve SQLite aynı özeti versin. `updated_at` kullanmayın: saniye duyarlıdır ve yeni taslakta boştur.
- Forma gizli `damga` alanı. `sfh_taslak_kaydet()` (554) isteğe bağlı `?string $damga = null` alsın. Karşılaştırma işlem (transaction) **içinde**, taslak satırı kilitlenerek yapılsın; SQLite uyumu için `config/db_tx_helpers.php` örneğine bakın.
- Uç (`sebo_fatura_hazirla_kaydet.php` 67): `damga` hiç gelmediyse değişmiş say (deploy anında açık kalmış eski sayfa). Uyuşmazlık için ayrı bir hata türü kullanın; `$_SESSION['sfh_girdi']` (97-101) bugünkü gibi girdiyi saklar, sayfa **yeni** damgayla çizilir.
- Satır kimliği değişmişse ("yeniden hesapla" yapılmışsa) bugünkü ret mesajı kalır.

#### A3.2 Kaydetmeden çıkınca uyarı yok
- Kutularda değişiklik varken sayfadan çıkışta tarayıcı uyarısı. Örnek: `assets/fatura.js` 363. Kaydet'te uyarı çıkmaz.
- Hatalı kayıt sonrası geri gelen form baştan "kaydedilmemiş" sayılır.
- Kaydedilmemiş değişiklik varken Kaydet çubuğunda "Kaydedilmedi" yazar.

#### A3.3 Kaydet hep elde
- Altta yapışkan çubuk: K/Z, Maliyet, Tutar (TL) ve **Kaydet (F10)**. `[data-oz]` değerleri aynı hesaptan beslenir. Üstteki Kaydet kalabilir, sağ alttaki tekrar kalkar.
- F10 kaydeder, Palet Fişleri'ndeki gibi. Belirsiz sayı sorusu (A1.4) F10'da da çalışır.
- Telefonda çubuk alttaki gezinme çubuğunun üstünde durur, klavye açılınca kutuyu kapatmaz; iPhone alt boşluğu korunur (`CLAUDE.md`, iOS Safe Area).

#### A3.4 Kutular ve sütunlar sığmıyor
- Fire kutusu dar; Maliyet fiyatı, Satır maliyeti ve Fiyat kaynağı sütunları kesiliyor.
- Palet ile Adet tek sütunda alt alta, Brüt ile Net tek sütunda alt alta; Fiyat kaynağı ayrı sütun yerine fiyat kutusunun altında küçük yazı.
- `.im-giris` (`assets/ihracat_maliyet.css` 56) genişliği alana göre: fire en az 6 hane, tutar en az 12 karakter.
- Sağdaki Toplamlar sütunu (29. satır, 290 px) 1500 px altında tablonun altına iner.
- 1280 ve 1440 px'te Satırlar tablosu yatay kaymaz.

#### A3.5 Döviz düzenlenir gibi duruyor
- Döviz kutusu düz metin olur; yanında "araç yüklemesinden gelir" yazar.

#### A3.6 Açıklama sınırı
- Kutu 160 karakter alıyor, ileride gönderim en çok 100 kabul edecek. Kutu 100'e iner ve sayaç gösterir.
- Kayıtlı açıklaması 100'den uzun taslak **kesilmez**: kutu mevcut uzunluğu kabul eder ve "100 karakterden uzun" uyarısı gösterir. Sunucu uzun metni sessizce kesmek yerine değiştirilmişse hata verir, değiştirilmemişse aynen bırakır.

#### A3.7 Telefonda taslak çok uzun (yaklaşık 5.980 px)
- Maliyet grupları (A, B, C, D, E) telefonda kapalı gelir, başlığında toplam ve kalem sayısı görünür. Fiyatı eksik kalemi olan grup açık gelir.
- Satır kartlarında düzenlenen üç kutu (fire, fiyat, tutar) yan yana.
- Para ve miktar kutularında `inputmode="decimal"` ve en az 16 px yazı kalır.

#### Aşama 3: değişmeyecekler
- "Yüklemeden yeniden hesapla", "Maliyet fiyatlarını yeniden öner", "Taslağı sil" ve "SEBO'ya gönder" düğmelerinin yaptığı iş ve onay soruları.
- Hangi alanların düzenlendiği. Yeni alan ve gider satırı ekleme Bölüm 7'dedir.
- Fiyat yazılınca tutar, tutar yazılınca fiyat hesaplanması (`tutar_elle`, `mtutar_elle`).

#### Aşama 3: testler
Aşama 1'dekiler + `scripts/tum_testler.sh --js`. Eklenecek:
- `sebo_fatura_hazirla_smoke.php`: eski damgayla kayıt reddedilir ve hiçbir satır değişmez; yeni damgayla geçer; damgasız istek uçta reddedilir; aynı içerik aynı damgayı verir; 100'den uzun eski açıklama değiştirilmeden kaydedilir.
- `scripts/ihracat_maliyet_taslak_smoke.js` (Playwright): F10, çıkış uyarısı, belirsiz sayı penceresi, 390 ve 1280 px'te taşma olmaması.

#### Aşama 3: elle kabul
1. Aynı taslağı iki pencerede açın, birinde kuru değiştirip kaydedin, ötekinde kaydedin: uyarı geliyor, yazılanlar duruyor.
2. Uyarıdan sonra yeniden Kaydet'e basınca kayıt oluyor.
3. Fiyat yazıp menüden başka sayfaya geçmeye çalışınca uyarı geliyor.
4. Bilgisayarda bütün sütunlar görünüyor, fire kutusunda dört haneli sayı tam okunuyor.
5. Telefonda K/Z ve Kaydet kaydırmadan hep görünüyor.

### Aşama 4: Bağlantılar, baskı ve yazılar

Dal: `im-asama-4-baglanti`.

#### A4.1 Yükleme Planı'ndan faturaya geçiş
**Bugün:** "Fatura Ref" düz yazı. **İstenen:** `ihracat_maliyet.php?ref=N` bağlantısı; `im_fatura_can()` yoksa düz yazı kalır.

Yerler:
- `config/yukleme_sebo_ekran.php` 71 ve 143
- `config/yp_baslik_kart.php` 82 (yalnız bu satırın gösterimi)
- `config/yukleme_plani_liste.php` 37 `ftr_ref` sütunu; hücreyi `records.php` basar, Belge No bağlantısı örnektir (`rec-ac`). Bağlantı tıklaması satır seçimini ve çift tıkı bozmasın.

Hazır örnek: `sebo_yukleme_fisleri.php` 70. Faturası olmayan ama taslağı olan yüklemede taslağa bağlantı da gösterin (`sfh_can()` varsa).

#### A4.2 Fatura sayfasındaki bağlantılar
- Birden çok yüklemesi olan faturada aynı yazılı "Araç yüklemesini aç" bağlantıları var (132). Her biri belge no ve plakayla yazılsın: "Araç yüklemesi 1245 · 34 ABC 123".
- **Partiler** kartı yalnız ilk yüklemeyi gösteriyor (199). Tüm yüklemeler toplanır; birden çoksa her satırda yükleme belge no'su yazar.
- **"← Liste"** (93) süzgeci kaybediyor. Liste sayfası son adresini `sessionStorage`'a yazsın, geri bağlantısı onu kullansın; yalnız `ihracat_maliyet.php` ile başlayan adres kabul edilsin. JS yoksa bugünkü gibi sade listeye gider. Taslaktaki "← Taslaklar" için de aynısı.

#### A4.3 "eksik" kutuları
Şehir / Ülke, Cash ve Masraf kutuları (139-148, 245, dipnot 261) ekranda bugünkü gibi kalır; baskıda çıkmaz. Dolmaları Bölüm 7, adım 6'ya bağlıdır.

#### A4.4 Gerçek yazdırma formu
**Bugün:** Yazdır düğmesi ekranın kendisini yazdırıyor. **İstenen:** A4 düzeninde ayrı form.
- Yeni sayfa `ihracat_maliyet_yazdir.php?ref=N` ve `?taslak=N`. Örnekler: `print_loading.php`, `config/print_helpers.php`, çoklu baskı için `records_bulk_print.php`.
- İçerik: başlık bilgileri, satırlar, partiler, toplamlar. Taslakta sayfa başında "TASLAK" yazar.
- Yazdır düğmesi iki seçenek açar (K8): "Fatura" ve "Fatura + maliyet dökümü". İkincisi yalnız maliyet yetkisi olana görünür ve sunucu da yetkiyi ayrıca denetler.
- Yetki: sayfanın bugünkü kapıları (`im_can`, `im_fatura_can`, `sfh_can`). Yeni yetki anahtarı gerekmez; yeni sayfa olduğu için `rol-yonetimi/SKILL.md` ve `scripts/rol_kapilari_smoke.php` kurallarına uyduğunu doğrulayın.
- Kaydedilmemiş değişiklik varken taslak yazdırılırsa "Kaydedilmiş hâli yazdırılır" uyarısı.

#### A4.5 "SEBO" yazıları
Kural: iki sistem ikizdir, ekranda ayrım gösterilmez. Görünen metinlerde:

| Bugün | Yeni |
|---|---|
| SEBO hesabı | Hesaplanan fiyat |
| SEBO'daki fatura | Kesilmiş fatura |
| SEBO'da faturası kesildi | Faturası kesildi |
| Taslak / SEBO (karşılaştırma tablosu) | Taslak / Fatura |
| SEBO reçetesi yok | Reçetesi yok |
| SEBO'da kur girilmemiş | Kur girilmemiş |
| SEBO toplam kuralları tutuyor | Toplamlar tutarlı |

- Aynı düşünceyle kalan metinleri `grep -n "SEBO" ihracat_maliyet.php` ile bulun.
- *(v766 ile değişti: ayrı SEBO düğmesi ve cümlesi yok, bkz. SEBO_GERCEK_PROGRAM.md "Ayrı SEBO adımı yok".)* **Dokunmayın:** "SEBO'ya gönder" ve "SEBO'da iptal et" düğmeleri, onay soruları ve gönderim durumunu anlatan cümleler (orada nereye yazıldığı bilinmeli); yöneticinin kurulum uyarısındaki "SEBO Köprüsü" kart adı ve köprü bağlantı hatası uyarıları; kod yorumları, işlev adları, yetki anahtarları.
- `SFH_KAYNAKLAR` (`config/sebo_fatura_hazirla_core.php` 29) içindeki fiyat kaynağı etiketleri görünen metindir, yalnız etiketi değiştirin, anahtarı değil.
- Bu metinleri arayan testler var (`ihracat_maliyet_smoke.php` 151, `sebo_fatura_hazirla_smoke.php` 304); metni güncelleyin.

#### Aşama 4: testler
Aşama 1'dekiler ve ayrıca `php scripts/sebo_yukleme_esleme_smoke.php`, `php scripts/yukleme_dugme_v686_smoke.php`, `php scripts/yukleme_planlari_liste_smoke.php`, `php scripts/role_content_smoke.php`, `bash scripts/tum_testler.sh --js`.

Eklenecek: Fatura Ref bağlantısının yetkiliye çıkıp yetkisize çıkmaması; iki yüklemeli faturada partilerin ikisinin de gelmesi; yazdırma sayfasında yetkisiz kullanıcının `maliyet=1` ile bile maliyeti görmemesi; giriş yapmayanın sayfayı açamaması.

#### Aşama 4: elle kabul
1. Yükleme Planı'nda Fatura Ref'e basınca fatura açılıyor.
2. Listede süzgeç varken bir fatura açıp "← Liste"ye basınca süzgeç duruyor.
3. İki araçlı faturada hangi bağlantının hangi araç olduğu belli.
4. Yazdır'dan "Fatura" seçilince A4'te maliyet görünmüyor.
5. Gönderim, kurulum ve köprü uyarıları dışında ekranda "SEBO" yazısı kalmadı.

---

## 7. Şimdi yapma

Bu üç iş için kod, taslak kod, boş alan ya da migrate kartı yazmayın.

| Adım | İş | Ne bekliyor |
|---|---|---|
| 5 | Taslakta yeni düzenlenebilir alanlar ve elle gider satırı ekleme | **26.12.2026 GO (`v738`):** Sadece 8 alan (Fatura No, GÇB No, Takip No, Gönderici, Avans, Teslim kodu, Teslim yeri, Çıkış yeri) ve ayrı `sebo_fatura_taslak_ek` tablosu yapıldı (K5). KDV oranı ve elle gider satırı kapsam dışı — ayrı GO bekler. |
| 6 | Eksik bilgiler: Şehir / Ülke, Cash, Masraf, Net Tutar, Notlar, palet kökeni | Kullanıcıdan `sebo_yapi.sql` içindeki ihracat faturası bölümü ve ekran görüntüsü, ayrı "GO veriyorum", yeni köprü sürümü, büyük olasılıkla migrate kartı |
| 7 | SEBO'ya gönderimde eksik kalan alanlar | Kullanıcı "şimdilik beklesin" dedi; kendisi başlatana kadar |

Birden çok araç yüklemesine bağlı fatura: Bölüm 9.5 (v747). Tablo kurulmadan önce eski sınır sürer.

---

## 8. Her aşamada iş sırası

1. `git fetch origin`. 1. aşamada: `git switch im-asama-1-sayilar`, sonra `git merge origin/main`. Sonraki aşamalarda: güncel main'den yeni dal açın.
2. `CLAUDE.md`, bu dosya ve ilgili yönergeleri okuyun. Aşamanın değineceği satırları güncel kodda yeniden bulun; plan ile kod çelişiyorsa koda bakın ve raporda yazın.
3. Değişiklikten **önce** testleri koşup temiz olduğunu görün.
4. Küçük commit'lerle ilerleyin. Aşama dışında gördüğünüz hatayı düzeltmeyin, raporda yazın.
5. Değişen her PHP dosyasında `php -l`, her JS dosyasında `node --check`.
6. Testleri yazın ve koşun: önce ilgili testler, sonra `bash scripts/tum_testler.sh`.
7. Görsel denetim (`tasarim-sistemi/SKILL.md`): örnek veriyle çizin, 390, 768 ve 1280 px'te açık ve koyu temada ekran görüntülerine bakın.

```bash
CARI_E2E_DB=/tmp/im.sqlite php scripts/ihracat_maliyet_smoke.php
CARI_E2E_DB=/tmp/im.sqlite php scripts/tasarim_render.php /tmp/im-cizim ihracat_maliyet.php '{}' ihracat_maliyet.php '{"sekme":"taslaklar"}' ihracat_maliyet.php '{"sekme":"yuklemeler"}'
node scripts/_tasarim_kontrol.js /tmp/im-cizim/*.html
```

8. main'i yeniden alın, çakışma varsa çözün, testleri tekrarlayın, sürümü artırın (Bölüm 2.2).
9. `CLAUDE.md` dosya haritasında yeni dosya varsa bir satır ekleyin.
10. Dalı push edip PR açın. PR metninde: önce ne oluyordu, şimdi ne oluyor, nasıl denenir, test sonucu, kullanılan varsayılanlar.
11. **Durun.** Merge etmeyin, sonraki aşamaya geçmeyin.

**Durup sormanız gereken haller:** veritabanı değişikliği gerekiyorsa; Bölüm 2.5'teki bir dosyayı değiştirmeden iş yürümüyorsa; var olan bir test ancak anlamı silinerek geçiyorsa; SEBO gönderimine dokunmak gerekiyorsa.

**Aşama sonu raporu (Türkçe, kısa):**
- Ne değişti (ekranda görünen fark, madde madde)
- Değişen dosyalar ve sürüm numarası
- Testler: kaç geçti, kaç kaldı, hangi eski denetim neden değişti
- Elle denenecek adımlar
- Kullanılan varsayılanlar (K numarasıyla)
- Yapılamayan ya da emin olunamayan yerler
- PR bağlantısı ve şu cümle: "Canlıya almak için onayınızı bekliyorum."


---

## 9. SEBO gibi çalışma aşamaları (v739 ve sonrası)

**Kural (kullanıcı, 26.12.2026):** Bizim sistem SEBO'nun ikizidir. SEBO nasıl kaydediyor, siliyor ve düzenliyorsa bizde de öyle olur; SEBO ekranları bize uyarlanır; köprü çift taraflı kurulur. Davranış farkında SEBO'nunki uygulanır.

Bu kuralla kapanan kararlar: KDV oranı 0 ile başlar ve elle değişir. Fiyatı olmayan maliyet kalemi boş kalır, son faturadan fiyat yazılmaz. Bir faturaya birden çok araç yüklemesi eklenebilir.

| Aşama | Konu | Veritabanı | Durum |
|---|---|---|---|
| 1 | Ekle (F2) → "Yükleme seç" penceresi: faturası kesilmemiş araç yüklemesi seçilir, fatura dolu açılır; Yüklemeler sekmesi aynı sütunlarla | yok | **v739** |
| 2 | Tek fatura ekranı: yeni ve kayıtlı fatura aynı düzende (sıkı başlık, düzenlenir satırlar, A–E dağılımı, satır K/Z, miktarlar, partiler, toplam) | yok | **v740** |
| 3 | Pencereli yapı: fatura listenin üstünde, Maliyetler faturanın üstünde açılır; Maliyet Tablosu SEBO'daki gibi (kalemler, hesaplanan maliyet, grup toplamları, toplam) | yok | **v741** |
| 4 | Eksik SEBO alanları: KDV %, Gönderim şekli, Masraf, Net tutar, Notlar, Şehir / Ülke; satır maliyeti SEBO kuralıyla (köprü 1.30.0) | iki yeni tablo, ayrı "GO veriyorum" | **v743** |
| 5 | Bir faturaya birden çok araç yüklemesi | yeni tablo, GO 27.12.2026 00:08 | **v747** |

SEBO'ya gönderim ayrı iştir ve kullanıcı yeniden başlatana kadar kapalı kalır. Bölüm 2'deki değişmez kurallar bu aşamalarda da geçerlidir.

### 9.1 Aşama 1 (v739) nasıl çalışır

- Pencere: `config/ihracat_maliyet_yukleme_sec.php` + `assets/ihracat-maliyet-yukleme-sec.js`. Üç sekmede de "F2 - Ekle" düğmesi ve F2 tuşu açar.
- Liste: `ihracat_maliyet.php?secim=1` (yalnız okur, Ekle yetkisi ister). Eski üstte, en yeni altta ve seçilidir; telefonda en yeni üsttedir.
- Varsayılan başlangıç 1 Ekim'dir, sezonun ilk haftalarında en az 60 gün geriye bakar (`sfh_yukleme_bas()`). Pencere, sekme ve sekme sayacı aynı tarihi kullanır.
- Yarım kalmış faturası olan yükleme seçilince o fatura açılır, ikincisi yapılmaz.
- Sütunlar tek yerden gelir (`im_yukleme_kolonlar()`): pencere, sekme ve Excel aynı sırayı kullanır.
- Test: `ihracat_maliyet_liste_smoke.php` (3b), `ihracat_maliyet_yukleme_sec_smoke.js`, `sebo_fatura_hazirla_smoke.php`, `sebo_mysql_sorgu_smoke.php`.

### 9.2 Aşama 2 (v740) nasıl çalışır

- Kesilmiş fatura (`?ref=`) ve taslak (`?taslak=`) aynı sırada çizilir: üst çubuk, Belge ve sevk, Satırlar + maliyet şeridi, Miktarlar + Partiler ile Toplam yan yana, Maliyet. Ortak parçalar `config/ihracat_maliyet_ekran.php` içindedir (yalnız HTML, sorgu yok).
- Çerçeveli kutu yazılır, gri kutu salt okunurdur. Kesilmiş fatura "Düzenle" denene kadar salt okunur kalır.
- Satıra ya da kutusuna girilince şerit o satırın A–D kg maliyetini gösterir. Taslakta yazdıkça değişir: `assets/sebo_fatura_hazirla.js` satırın `data-im-*` değerlerini yazar ve `im:dagilim` olayını yollar, `assets/ihracat_maliyet.js` şeridi ve telefon kutularını doldurur.
- Satır K/Z = Tutar × Kur − satır maliyeti. KDV ve özel maliyet satıra dağılmaz; faturanın K/Z'si Toplam'dadır. Kur yoksa "kur yok", satış fiyatı boşsa "fiyat yok" yazar.
- Taslakta fiyatı girilmemiş kalem, bağlı olduğu satırların şeridinde turuncu "fiyat yok" olur (A ve C ürüne, B ürün + ambalaja, D bütün satırlara).
- Kaydet hep alttaki şerittedir; F10 ve F9 aynı işi yapar. Seyrek işler (yeniden hesapla, fiyat öner, sil) "Diğer" menüsündedir.
- Telefonda Belge kapalı başlar, şerit yerine her satır kartında dört küçük kutu vardır.
- Test: `ihracat_maliyet_smoke.php`, `ihracat_maliyet_taslak_smoke.js`, `sebo_fatura_hazirla_smoke.php`, `sebo_fatura_smoke.php`.

### 9.3 Aşama 3 (v741) nasıl çalışır

- **Fatura penceresi:** geniş ekranda (≥ 900px) satır, Enter, "Fatura aç" ve Yükleme seç faturayı listenin üstünde pencere olarak açar: `assets/ihracat-maliyet-fatura-pencere.js`, içinde `ihracat_maliyet.php?ref= / ?taslak=` sayfasının kendisi (iframe) durur, çerçevedeki görünüm `html.im-cercevede`. Esc ve ✕ kapatır, kaydedilmemişte sorar (`window.imKirli`), kapanınca değişen liste tazelenir, F2 yükleme seçimini açar. Telefonda fatura tam sayfa kalır; Ctrl + tık yeni sekme açar.
- Fatura ekranında yalnız "Maliyet (TL)" toplamı kalır; o tutar, "Maliyetler" düğmesi ya da eksik fiyat uyarısı pencereyi açar. Pencere: `config/ihracat_maliyet_pencere.php` (yalnız HTML + Excel), görünüm `.imm-*`.
- Liste tek ve düzdür (SEBO Maliyet Tablosu gibi): Grup, Kalem, Miktar, Fiyat, Tutar. Ürün (A) ve ortak (D) miktarı yazılır, ambalaj (B) ve palet (C) miktarı reçeteden gelir (`SFH_MIKTAR_YAZILAN`). Altında seçili kalemin hesaplanan maliyeti ve grup toplamları (miktar, ort. fiyat = tutar ÷ miktar, tutar) durur.
- **Fiyat kuralı (SEBO gibi):** hesaplanan fiyat varsa (0 dahil) kutuya yazılır; yoksa ürün, ambalaj ve palet kutusu boş kalır, ortak maliyet 0 gelir. Son faturanın fiyatı kendiliğinden yazılmaz; satırdaki "son …" ya da "Boş fiyatlara son fiyatı yaz" düğmesiyle yazılır.
- Boş kutu "girilmemiş" demektir (`fiyat_kaynak = 'yok'`, uyarı verir). Yazılan 0 bilerek girilmiş sıfırdır, uyarı vermez. Yeni veritabanı alanı yoktur.
- Boş kalem yüklemeden yeniden hesaplanınca, hesaplanan fiyat bu arada çıktıysa dolar; elle yazılan fiyat korunur.
- Taslakta pencere fatura formunun içindedir: Kapat ve Esc yazılanı silmez, F10 / F9 hepsini birlikte kaydeder. Enter ve ok tuşları fiyat kutuları arasında gezer.
- "Fiyatları karşılaştır" Hesaplanan ve Fark sütunlarını açar, yalnız farklı ve boş kalemleri bırakır. Excel kayıtlı değerleri indirir (dışa aktarma yetkisi; kesilmiş faturada maliyet yetkisi de gerekir).
- Telefonda pencere tam ekrandır, fiyatı boş kalemler üstte gelir.
- Test: `ihracat_maliyet_smoke.php`, `sebo_fatura_hazirla_smoke.php`, `ihracat_maliyet_taslak_smoke.js`, `ihracat_maliyet_pencere_smoke.js`, `sebo_fatura_smoke.php`.

### 9.4 Aşama 4 (v743) nasıl çalışır

- **Köprü 1.30.0** SEBO'dan şunları da okur: faturanın `NET_TUTAR`, `MASRAF_TUTAR`, `NOTLAR` alanları, satırın `PALET_REFLERI` bağları, carinin şehri ve ülkesi. SEBO sürümünde kolon yoksa alan atlanır, okuma durmaz.
- **İki yeni tablo**, yalnız migrate.php › "SEBO Köprüsü" kartı: `sebo_fatura_ek` (SEBO'dan okunan ek alanlar) ve `sebo_fatura_taslak_ek2` (taslakta yazılan KDV %, gönderim şekli, masraf, notlar). Var olan tablolara dokunulmaz. Tablolar kurulmadan sayfa çalışır; ek alanlar kesilmiş faturada boş görünür, taslakta saklanmaz.
- **Hesaplar (SEBO):** Net KG = Safi − Fire · Tutar = Net KG × Fiyat · KDV = Tutar × oran ÷ 100 (kurla çarpılmaz) · Net tutar = Tutar − Masraf · Tutar (TL) = Tutar × Kur + KDV · K/Z = Tutar (TL) − Maliyet. Masraf Tutar (TL)'ye ve K/Z'ye girmez.
- **KDV %** yeni taslakta 0'dan başlar, elle yazılır; düzeltme taslağında faturanın oranı gelir. Carinin son faturasından oran alınmaz (v740'a kadarki varsayılan kalktı). SEBO'ya gönderilen oran ekranda görünen orandır.
- **Satır maliyeti (kg):** tek yer `sfh_satir_kg()`. A ürünün safisine, B satırın safisine, D bütün satırların safisine bölünür. C yalnız satırın palet tanımlarından sayılır (kesilmiş faturada `PALET_REFLERI`, taslakta yüklemenin paletleri; bağ bilinmiyorsa eskisi gibi ürünün bütün C'si). E ürünün safisine bölünür. Ekran, taslak ve SEBO'ya gönderim aynı sayıyı kullanır.
- **Notlar** üst çubuktaki düğmeyle pencere olarak açılır; not varsa düğme işaretlidir. Taslakta formun parçasıdır, F10 onu da kaydeder.
- Liste: Masraf ve Net tutar sütunları (ekran + Excel). Yükleme seç: İşlem, İ. Zamanı ve Bİ Ref sütunları.
- Canlıya alındıktan sonra: migrate.php › SEBO Köprüsü, köprü paketi 1.30.0, bir kez "Tam yeniden oku".
- Doğrulanamayan: SEBO programının Masraf'ı K/Z'ye katıp katmadığı ekran görüntüsünden anlaşılmıyor; TLTutar kuralı 468 faturada masrafsız tuttuğu için katılmadı.
- Test: `ihracat_maliyet_smoke.php`, `ihracat_maliyet_taslak_ek_smoke.php` (8. bölüm), `sebo_fatura_smoke.php`, `sebo_mysql_sorgu_smoke.php`, `ihracat_maliyet_taslak_smoke.js`.

### 9.5 Aşama 5 (v747) nasıl çalışır

- **Yeni tablo** `sebo_fatura_taslak_yuklemeleri` (yükleme → taslak; migrate.php › "SEBO Köprüsü" kartı, `sebo_taslak_yukleme_tablolar()`). Var olan tablolara dokunulmaz; `sebo_fatura_taslaklari.yukleme_ref` ilk yüklemeyi taşımaya devam eder. Tablo kurulmadan her şey tek yüklemeyle eskisi gibi çalışır.
- **Yükleme seç:** satır başında kutu vardır. Bir ya da birkaç yükleme işaretlenir, "Seç (N)" tek taslak açar. Tek tık seçer, çift tık ve Enter açar (eskisi gibi); Boşluk ve Ctrl+tık işaretler. Yalnız aynı cari ve aynı dövizdeki yüklemeler birlikte işaretlenir. Telefonda karta dokunmak açar; bir kutu işaretliyken dokunmak işaretler.
- **Taslakta** "Yükleme ekle" düğmesi aynı pencereyi açar (yalnız o carinin, o dövizdeki, taslağı olmayan yüklemeleri). "Araç yüklemeleri" şeridinde her yüklemenin "Çıkar" düğmesi vardır; son yükleme çıkarılamaz. Ekleyip çıkarınca kalan satırların firesi ve fiyatı korunur, maliyet miktarları yeniden hesaplanır.
- Bir yükleme aynı anda tek taslakta olabilir (tablonun birincil anahtarı).
- **Hesap:** satırlar yükleme yükleme sıralanır; A ve D kalemleri hepsinin toplamından, B ve C kalemleri aynı ambalaj / palet tanımını kullanan bütün satırların safisine bölünerek dağılır (`sfh_satir_kg()` ile `ortakSafi()` aynı sonucu verir). Araç başına ortak maliyet bir kez gelir, miktarı elle değiştirilir. Fatura paleti yüklemelerin paletlerinin toplamıdır. SEBO kopyasında çok yüklemeli örnek ayrıca incelenmedi; bu iki kural çıkarımdır.
- Yüklemelerden biri SEBO'da değişirse ya da silinirse taslak "değişti" görünür ve hangisi olduğu yazar.
- **Düzeltme:** birden çok yüklemeye bağlı kesilmiş faturada da düzeltme taslağı açılır; orada yükleme eklenip çıkarılmaz.
- **SEBO'ya yazma** çok yüklemeli taslakta yoktur (`sebo_fatura_yaz.php` reddeder); kayıt bizde durur, nedeni taslakta yazar.
- Test: `ihracat_maliyet_coklu_yukleme_smoke.php`, `ihracat_maliyet_yukleme_sec_smoke.js`, `sebo_mysql_sorgu_smoke.php` (v747 bölümü).

### 9.6 Palet Fişleri gibi kullanım (v762)

Kullanıcı isteği, 28.12.2026. Bu bölüm önceki bölümlerdeki "satırın tamamı tıklanır", "Süzgeç" ve "SEBO'ya gönder düğmesi" yazılarının yerine geçer.

- **Liste:** tek tık hücreyi seçer; çift tık, Enter, F4 kaydı açar (telefonda dokunmak açar). Boşluk seçili sütunda Bul'u açar. Bul sunucuda, süzgecin bütün sayfalarında arar (`?k[sütun]=mod:metin`; `im_bul_kimlikler()`); toplamlar, sayfalama, yazdırma ve Excel aramaya uyar. Süzgeç paneli yoktur; "Silinenleri Göster" tarihin yanındadır. Eski süzgeç adresleri çalışır, etiketinden kaldırılır.
- **Üst taraf (v765), SEBO'daki gibi iki sıra:** üstte F2 - Ekle · Çoğalt · F3 - Sil · Bul · Düzelt, sağda Yazdır ve Excel; altındaki mavi çubukta Başlangıç Tarihi, Belge No, Getir ve Silinenleri Göster. Başlık, Bitiş ve "Ara" kutusu yoktur (A2.2 ve A2.3'teki üst çubuk tanımının yerine geçer). Belge No tam numaradır, doluyken tarih aralığına bakılmaz. Plaka ve parti no Faturalar'da sütundur, Boşluk ile aranır, Excel'e iner. Eski bağlantılardaki `?bit=` ve `?ara=` etikette durur.
- **Seçili satır düğmeleri (v765):** Düzelt faturayı düzenlemeye açar (`duzelt`), F3 / Delete / Sil faturayı iptal eder (`sebo_iptal`; Taslaklar'da taslağı siler), Çoğalt / Ctrl+Shift+D yükleme seçtirir ve gönderici, teslim bilgileri, KDV, açıklama ile satış fiyatlarını taşır (`im_taslak_cogalt()`; Fatura No, GÇB No, Takip No, avans, masraf ve notlar taşınmaz). Telefonda bu düğmeler yoktur; işlemler faturanın kendi sayfasındadır. İptal fatura listede kırmızıdır.
- **Pencere:** `.mk-win` (Palet Fişi penceresiyle aynı çerçeve). Başlığından taşınır, kenarından boyutlanır, küçülür, büyür; liste arkada kullanılır. Yer ve boy oturumda hatırlanır (`im.pencere`). 900 pikselden dar ekranda kayıt kendi sayfasında açılır.
- **Kaydet SEBO'ya da yazar:** ayrı gönder düğmesi ve `sebo_gonder` işlemi yoktur; faturadaki düğme "Faturayı iptal et"tir ve solda, Yazdır'ın yanında durur; ✕'in altına yıkıcı düğme konmaz, ✕ kırmızıdır (v778). `kaydet` → `sfy_kaydedince()`: anahtarlar (`sfy_acik`) ve izinler uygunsa kayıt aynı istekte kuyruğa girer. Anahtarların varsayılanı ve yeri değişmedi.
- **Yazılamıyorsa** kayıt bizde durur, nedeni taslağın üstünde görünür (`sfy_engel()`): birden çok yükleme, eksik satış fiyatı, boş kur / cari / şube, SEBO'da değişmiş fatura, kullanıcının SEBO karşılığı yok.
- **SEBO'ya gitmeyen alanlar** (Fatura No, GÇB No, Takip No, Gönderici, Avans, teslim bilgileri, Gönderim şekli, Masraf, Notlar; düzeltmede KDV % de): yeni faturada dolu olanlar kaydederken adıyla söylenir. Düzeltmede bunlardan biri değiştiyse fatura SEBO'ya yazılmaz; yazılsaydı taslak kalkar ve değişiklik kaybolurdu.
- **İptal onayı (v778):** `form[data-onay]` sorusunu `assets/ihracat_maliyet.js` pencereyle sorar (imleç Vazgeç'te); `sebo_iptal` ucu `onay=1` gelmeden reddeder. Yeni yıkıcı düğme de aynı yoldan sorar.
- **Geri al (v779):** iptal edilmiş faturada "Faturayı iptal et" yerinde, listede Sil'in yerinde "Geri al" durur (`geri_al` ucu, create izni + iptal ile aynı görme/yazma kapıları, `onay=1`). SEBO iptali geri çeviremediği için fatura aynı araç yüklemesinden **yeni belge numarasıyla** yeniden kesilir; eski kayıt İptal olarak kalır. `sfy_geri_al()` içeriği sırayla şuradan kurar: faturayı kesen taslak → iptalden önce açılmış düzeltme taslağı → aynada saklanan satırlar (v779'dan beri `sebo_kopru_fatura()` iptalde satır ve maliyeti silmez) → aynı müşteri, palet, adet ve safi kg'li araç yüklemesi + faturanın başlığı. Toplamlar iptal edilenle birebir tutarsa doğrudan kuyruğa girer; tutmazsa taslak açılır, farkları söylenir, Kaydet ile kesilir. Yerine fatura kesilmişse ikinci kez geri alınmaz (`sfy_yerine_gecen()`).
- Test: `sebo_fatura_hazirla_smoke.php` (3b), `ihracat_maliyet_liste_smoke.php` (5b), `ihracat_maliyet_liste_smoke.js`, `ihracat_maliyet_pencere_smoke.js`.
