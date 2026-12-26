# SEBO gönderim kabul testi — gerçek SEBO kopyasında uçtan uca yazma (adım 7)

2026-12-26: ihracat faturası yeni + iptal (bölüm 18) test kopyasında 122/122; açılan faturanın başlık toplamları programın faturasıyla aynı.

Amaç: Faz 3 palet fişi gönderimi ve araç yükleme gönderiminin, **SEBO'nun kendi şeması, üreteçleri, tetikleyicileri ve yordamlarıyla**
(sentetik ayna değil) doğru çalıştığını, canlı SEBO'ya dokunmadan göstermek. Sentetik testler (`sebo_gonderim_smoke`,
`sebo_yukleme_gonderim_smoke`) CI'da her PR'da çalışmaya devam eder; bu betik onların üstüne gerçek veritabanı kopyasıyla kabul testidir.

## Çalıştırma

```bash
SEBO_TEST_FDB=/yol/sebo_kopyasi.fdb php scripts/sebo_gonderim_kopya_testi.php
```

- **Verilen dosyaya yazılmaz.** Betik dosyayı geçici klasöre kopyalar (`SEBO_GONDERIM_KOPYA.FDB`), bütün yazmalar o kopyaya gider,
  bitince silinir; sonunda kaynak dosyanın SHA-256 özeti yeniden karşılaştırılır.
- Kaynak **salt okunur işaretli** olabilir (önerilen: `gfix -mode read_only`); betik yalnız geçici kopyayı yazılabilir yapar (`gfix` gerekir).
- Yalnız gömülü Firebird kullanılır (sunucu/host yok). Kaynak, çalışan bir SEBO sunucusunun açık tuttuğu dosya OLMAMALI —
  `gbak` yedeğinden geri yüklenmiş bir kopya verin.
- Yol, kullanıcı, şifre repoya girmez: `SEBO_TEST_FDB`, isteğe bağlı `SEBO_TEST_USER` / `SEBO_TEST_PASS` (gömülü motor şifreye bakmaz).
- Adı `*_smoke.php` / `*_test.php` değildir: `tum_testler.sh` ve CI onu çalıştırmaz (FDB repoda yok, olmayacak).
- Eşlemeler **yalnız geçici test veritabanında** kurulur: kopyadaki son boştaki palet fişinin müşteri/palet/ürün/ambalaj/müstahsil/şube/
  kullanıcısı ve son yüklemenin müşteri/deposu birer test kartına bağlanır. Bu gerçek bir eşleme kararı değildir; canlı eşleme sahibindir.

## Ne sınanır

| Bölüm | Denetim |
|---|---|
| 0–1 | Kopya yazılabilir; ajan (üretimdeki `ajan.php` ile AYNI kurulum: gerçek okuyucu + modül başına yazıcı) kartları ve tüm aynaları okur; gönderim kapalıyken kopyada tek satır değişmez |
| 3 Palet fişi | Kapalıyken gönder reddi · hedef = canlı adı (`ASYAFRESH.FDB`) iken **yazılmaz** · pilot günlük sınırı · geri al · hedef = bağlı kopya → yazılır, tekrar okuma eşit → `esitlendi` · BELGE_NO = şubedeki son + 1 · REF = `GEN_IHRACATPALET` + 1 · başlık/detay alanları · Türkçe metin UTF8'de BÜYÜK HARF ve diskte **WIN1254 baytlarıyla** (SEBO programının okuduğu biçim) · GUNCE `PF … Eklendi` · ajan yeni fişi GUNCE ile aynaya okur · Faz 4 fark raporu **eşit** |
| 4 Ağ kesintisi | Rezerv siteye ulaşmaz → Firebird transaction geri alınır, hiçbir şey yazılmaz; zaman aşımından sonra tek kayıt yazılır · sonuç ulaşmaz → kayıt yazılmıştır; bayat iş kontrolde REF ile SEBO'da bulunur → **çift kayıt yok** |
| 5 Araç yükleme | Yükleme anahtarı kapalıyken red · yeni gönderilen palet fişi + kopyadaki boştaki fiş → IHRACATYUKLEME + 2 satır · REF = `GEN_IHRACATYUKLEME` + 1 · toplamlar = yük · SEBO'nun **kendi** tetikleyicisi (`yuklemedenpaletisaretle`) iki palet fişine YUKLEME_REF koyar · GUNCE `AY … Eklendi` · ayna okur, SEBO yükleme tutarlılık denetimleri temiz · palet aynası da bağı görür · yük ↔ SEBO karşılaştırması farksız |
| 6 Yarış | Taslak kuyruktayken SEBO kullanıcısı (SEBO programının yaptığı gibi, yalnız kopyada) aynı palet fişini başka yüklemeye koyar → ajan yazmadan önce SEBO'yu yeniden okur, **yazmaz**, iş kalıcı hata + açıklayıcı mesaj |
| 7 Yan etki | 171 kullanıcı tablosunun satır sayıları önce/sonra: yalnız IHRACATPALET, IHRACATPALETDETAY, IHRACATYUKLEME, IHRACATYUKLEMEDETAY ve GUNCE değişir; sayılar beklenenle birebir · ajan günlüğünde anahtar yok · kaynak dosya değişmedi |

## Son çalıştırma — 2026-12-15 (canlı veritabanının 12.12.2026 kopyası, salt okunur)

**41 / 41 geçti**, ~11 sn (ajanın ilk tam okuma turu 2,3 sn).

- Kopya: 171 tablo · 8.220 palet fişi · 478 araç yükleme · 65.998 GUNCE satırı.
- Palet fişi → REF 12106, belge no 11759 (şubede son 11758). Rezerv kaybı + sonuç kaybı senaryolarıyla toplam 3 fiş / 3 detay yazıldı, çift kayıt yok.
- Araç yükleme → REF 749, iki palet fişi yükleme 749'a bağlandı (SEBO tetikleyicisi).
- Değişen tablolar: `GUNCE +8 · IHRACATPALET +3 · IHRACATPALETDETAY +3 · IHRACATYUKLEME +2 · IHRACATYUKLEMEDETAY +3`
  (yüklemelerin 1'i ve satırların 1'i yarış benzetiminin SEBO kullanıcısı kaydı; GUNCE = 3 palet eklemesi + 1 yükleme + 2 palet işareti + yarışın 2 satırı).

## Bulgular

1. **Bizim yazdığımız kayıtlar da GUNCE'ye düşer.** `IHRACATPALET_AI0` ve `IHRACATYUKLEME_AI0` tetikleyicileri `GUNCE_KAYIT` yordamını çağırır;
   yordam `POKU('GUNCEDETAYLI')` > 0 ise yazar (kopyada 1). Bu yüzden ayna yeni fişi bir sonraki turda artımlı okur; günlük tam okumayı
   beklemek gerekmez. (Faz 3 belgesindeki "bizim yazdığımız fiş GUNCE'ye düşmez" notu bu sonuçla düzeltildi.)
2. Yükleme bir palet fişini işaretlediğinde `IHRACATPALET_AU0` GUNCE'ye `PF` satırı (fişin kendi USER_ACT'ıyla) yazar; palet aynası bağı bu satırdan görür.
3. Rezerv siteye ulaşmazsa üreteçten alınan REF kullanılmadan kalır (REF boşluğu). Zararsızdır; SEBO'nun kendisinde de boşluklar vardır.
4. Gerçek şemada `IHRACATYUKLEME.SOFOR_NOT` 20 karakterdir (sentetik aynada 100). Biz bu alanı (ve şoför TC / telefonunu) yazmıyoruz; etkisi yok.

## Bu testin kapsamadığı (pilotta sahip bakar)

- SEBO **programının** bizim kayıtları ekranında açıp düzeltebilmesi (veritabanı tarafı aynı; arayüz SEBO'nun).
- Çok kullanıcılı SEBO **sunucusunda** eşzamanlılık (test gömülü motorla tek süreçte; yarış SEBO kaydı benzetilerek sınandı).
- SEBO programının yeni fişte kullandığı `USER_ACT` değeri (ayarda `Eklendi`; kopyadaki fişlerde `Eklendi` / `Degişti` görülüyor).

## Pilot kontrol listesi (sahip — gerçek ortam, TEST kopyası)

1. SEBO sunucusunda canlı veritabanının `gbak` yedeğinden **test kopyası** açın (ör. `ASYAFRESH_TEST.FDB`).
2. Köprü programında veritabanı dosyasını test kopyasına çevirin → "Kaydet ve bağlantıyı dene" → `veritabanı adı: ASYAFRESH_TEST.FDB`.
3. SEBO Eşleme'de gönderimde kullanılacak kartları, depoları ve kullanıcıları **birincil** eşleyin.
4. SEBO Gönderim › Ayarlar: hedef `ASYAFRESH_TEST.FDB`, palet fişi gönderimi AÇIK, **pilot günlük sınırı 5**.
5. Bir palet fişi taslağı gönderin → `eşitlendi` + belge no. SEBO programını test kopyasına bağlayıp fişi açın, alanları karşılaştırın.
   SEBO İzleme › fark raporu: fark yok.
6. Araç yükleme: Ayarlar'da yükleme gönderimini AÇIN (içerik anahtarı `ui.sebo.yukleme_gonder` yalnız pilot kullanıcılara); 5. adımdaki fiş +
   bir boştaki fişle yükleme gönderin → SEBO programında yükleme ve palet fişlerindeki yükleme bağı görünmeli.
7. Bitince iki anahtarı da **KAPATIN**; köprü programını canlı veritabanına geri bağlayın.
8. Canlı veritabanına gönderim ayrı karar ve ayrı GO'dur (hedef = canlı adı, köprü canlıya bağlı, pilot sınırı küçük, 2 hafta fark raporu ✓).

## 2026-12-24 (v701, ajan 1.16.0)

Gerçek kopyanın geçici kopyasında 46/46: palet fişi, araç yükleme, var olan yüklemenin başlığını düzeltme (GUNCE dışında satır sayısı ve CARIHAREKET değişmedi, palet bağları korundu, tur 0,36 sn). Bulgular: belge no `PARAMS` sayacından alınmalı; pdo_firebird otomatik kayıt kapatılmazsa transaction geri alınmıyor. İkisi de düzeltildi.

## 2026-12-24 (v705, ajan 1.17.0)

Test kopyasında (Firebird 2.5 dosyası `gbak` ile yedeklenip Firebird 3'e geri yüklendi) **51 / 51 geçti**. Yeni 9. bölüm: var olan palet fişini
düzeltme ve iptal. Düzeltmede yalnız GUNCE'ye satır eklendi; iptalde detay satırlarını SEBO'nun kendi tetikleyicisi sildi; araca yüklü fiş reddedildi.

## 2026-12-24 (v709, ajan 1.18.0)

Test kopyasında 59 denetimin 59'u geçti. 10. bölüm: var olan yüklemeye palet ekleme / çıkarma, SEBO tetikleyicilerinin palet işaretleri, faturalı yüklemenin reddi ve yükleme iptali.

## 2026-12-24 (v710, ajan 1.19.0)

Test kopyasında 72 denetimin 72'si geçti. 11. bölüm: cari (müşteri, üretici), ürün, kasa ve palet kartının açılması ve düzeltilmesi, SEBO kodunun sayaçtan gelmesi, aynı ünvanla ikinci kartın reddi. SEBO yeni cari kart için `UYEDETAY` satırını kendi tetikleyicisiyle açar.

## 2026-12-24 (v712, ajan 1.20.0)

Test kopyasında 77 denetimin 77'si geçti. 12. bölüm: stok giriş fişinin açılması (numara şubenin sayacından, cari alacağı SEBO'nun tetikleyicisinden) ve iptali. Ayrıca kopyadaki 443 stok giriş fişinin hepsi, kartların tümü eşli sayılarak bizim fişe çevrildi: 443'ü de açıldı, cari alacak toplamı SEBO ile kuruşu kuruşuna aynı çıktı.

## 2026-12-24 (v714, ajan 1.21.0)

Test kopyasında 81 denetimin 81'i geçti. 13. bölüm: transfer fişinin açılması (numara şubenin sayacından; yalnız fiş, satır ve GUNCE büyür), satır sayısı tutmayan iptalin reddi ve iptal.

## 2026-12-25 (v715, ajan 1.22.0)

Test kopyasında 87 denetimin 87'si geçti. 12. ve 13. bölüme düzeltme eklendi: aynı fişe satır ekleme, satır silme, ilk satırın yerinde kalması, cari alacağının tek satırda yenilenmesi, belge numarasının aynı kalması ve eski hâli tutmayan düzeltmenin reddi.

## 2026-12-25 (v719, ajan 1.23.0)

Test kopyasında 97 denetimin 97'si geçti. 14. bölüm: kasa tahsil ve tediye fişinin açılması, numaranın şubenin sayacından gelmesi, cari hareketini SEBO'nun kendi tetikleyicisinin yazması, tutarı tutmayan iptalin reddi, iptal. Programın kendi fişinde dolu olan her kolon bizim fişte de dolu.

## 2026-12-25 (v723, ajan 1.24.0)

Gerçek SEBO test kopyasında `sebo_gonderim_kopya_testi.php`: 109 geçti, 0 kaldı. 15. bölüm dövizli cari fişi (tahsil, tediye, iptal), 16. bölüm cari dekontu (virman, iptal). Yeni fişler programın kendi fişinde dolu olan her alanı doldurur; CARIHAREKET'i SEBO tetikleyicileri yazar ve iptalde kaldırır.

## 2026-12-26 (v725, ajan 1.25.0)

Gerçek SEBO test kopyasında `sebo_gonderim_kopya_testi.php`: 116 geçti, 0 kaldı. 17. bölüm çek dekontu: alınan çek, ciro, cirolu çekin iptalinin reddi, verilen çek, iptal. Numara `CEK_FIS_NO` sayacından gelir; ilk hareketi ve cari satırlarını SEBO tetikleyicileri yazar.
