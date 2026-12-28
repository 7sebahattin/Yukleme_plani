# SEBO Köprüsü — Araç Yükleme aynası (ikinci modül, salt okunur)

Durum: kod hazır (2026-12-13). Tablolar migrate.php › **SEBO Köprüsü** kartıyla kurulur (kartı sahip çalıştırır). **SEBO'ya yazma/silme YOK**: ajan yalnız okur, site yalnız aynayı tutar. Gönderim (yerel taslak → SEBO) ayrı GO ister ve palet fişi pilotu kabul edilmeden açılmaz (yol haritası Faz 4 kuralı).

## 1. Neden Araç Yükleme (Mal Kabul değil)

Yol haritasındaki sıra Mal Kabul / Kantar → Araç Yükleme idi. SEBO kopyası incelendi (2026-12-13):

| SEBO tablosu | Kayıt |
|---|---|
| `MALKABULFISI`, `MALKABULCIKMA`, `KANTARFISI`, `HALGIRISFISI` | **0** (SEBO'da Mal Kabul / Kantar ekranı kullanılmıyor) |
| `STOKGIRISFISI` (+ detay) | 431 / 486 (gelen mal; fiyat, KDV, HKS alanlarıyla mali belge) |
| `IHRACATYUKLEME` / `IHRACATYUKLEMEDETAY` | 478 / 6628 |

Sahip kararı: sıradaki iş **Araç Yükleme**. Mal Kabul karşılığı (Stok Giriş Fişi) mali etkisi nedeniyle sonraya kaldı.

## 2. SEBO yapısı (doğrulandı)

- Başlık `IHRACATYUKLEME` (REF, BELGE_NO, PARTI_NO, CARI_REF, toplamlar PALET/ADET/DARALI/DARA/SAFI, NAKLIYATCI_REF, PLAKA, DORSE, SOFOR, ACIKLAMA/ACIKLAMA2, DEPO_REF, DOV_REF/DOV_KURU, FTR_REF, SUBE_REF, BEK_REF, USER_*).
- Detay `IHRACATYUKLEMEDETAY`, başlığa `BELGE_REF` ile bağlı (FOREIGN KEY tanımlı değil; SEBO tetikleyicisi `IHRACATYUKLEME_AD0` / `_AU0` (İptal) → `delete from ihracatyuklemedetay where belge_ref=old.ref`).
- Satır `PALETFISI_REF` = SEBO palet fişi (`IHRACATPALET.REF`); 0 = palet fişine bağlı olmayan satır. SEBO, yükleme kaydedilince palet fişine `YUKLEME_REF` yazar (`yuklemedenpaletisaretle`).
- Değişiklik günlüğü: `GUNCE`, `BELGE_TIPI = 'AY'` (Eklendi · Degişti · İptal · Silindi) — palet fişindeki `'PF'` ile aynı düzen.
- SEBO toplam kuralı: başlık PALET = satır sayısı; ADET/DARALI/DARA/SAFI = satır toplamları (kopyada 478 yüklemenin tamamında tutuyor).

**Bilerek okunmayan alan:** `SOFOR_TC` (kişisel veri). Okuyucu bu kolonu hiç seçmez.

**v682 / ajan 1.12.0 (sahip isteği):** `SOFOR_TEL`, `SOFOR_NOT`, `NOTLAR` (BLOB) başlık sorgusunda DEĞİL; ayrı, hata-toleranslı sorguyla eklenir (`SeboPdoOkuyucu::yuklemeEkAlanlariEkle`, `sebo_not_metni`: RTF düz metne iner, çevrilemeyen bayt düşer; telefon 40, şoför notu 160, notlar 2000 karakter). Üçlü sorgu düşerse NOTLAR'sız denenir; okunamayan alanın anahtarı hiç gönderilmez, site kayıtlı değeri korur (eşitleme durmaz). Sitede ayrı tablo `sebo_yukleme_ek` (sebo_ref başına tek satır; migrate.php › SEBO Köprüsü kartı, ALTER yok). Ek alanlar başlığın `ozet_hash`'ine GİRMEZ (fatura taslağının "yükleme değişti" denetimi etkilenmez); yalnız değer değişince ek satırı yazılır. Tablo kurulu değilse ya da eski ajan çalışıyorsa ayna aynen yazılır, ek atlanır. SEBO'da silinen yüklemenin ek satırı silinir (kişisel veri). Yeni ajan kurulunca bir sonraki tam okumada (günde bir ya da Tam oku) tüm yüklemelerin ek alanları dolar. Kayıt Görünümü'nde Tel · Şoför Notu · Notlar, Yükleme Planları'nda Tel · Notlar sütunları.

## 3. Bileşenler

| Yer | İçerik |
|---|---|
| `config/sebo_firebird.php` | `SeboYuklemeKaynagi` arayüzü + `SeboPdoOkuyucu::yukleme*` (sabit kolon listeleri `SEBO_YUKLEME_BASLIK_KOLON` / `_DETAY_KOLON`; bekçili okuma) |
| `tools/sebo_kopru/kopru_lib.php` (ajan **1.4.0**) | Palet aynası ile ORTAK `aynaSenkron('palet'|'yukleme')`: tam okuma (ilk kurulum / istek / günde bir) + GUNCE artımlı. Yükleme, gönderim turundan SONRA okunur (yeni modülün sorunu palet aynasını ve gönderimi bekletmez). |
| `config/sebo_kopru_sema.php` | `sebo_yukleme_fisleri` + `sebo_yukleme_detaylari` (yalnız migrate kartı), `sebo_yukleme_hazir()` |
| `config/sebo_yukleme_core.php` | Köprü ucu eylemleri `yukleme` · `yukleme_sil` · `yukleme_tam_bitti` (palet ile aynı güvenlik: tam turda okunan sayı tutmazsa 422, hiçbir şey silinmiş sayılmaz; ilerleme noktası yalnız ileri) + ekran sorguları + tutarlılık denetimi |
| `sebo_yukleme_fisleri.php` | Salt okunur ekran (yalnız GET) |

Nabız cevabı `yukleme_hazir` + `yukleme_gunce` taşır; ilerleme noktası `sebo_sync_state['yukleme']`. Eski site (tablolar yok) ya da eski ajan birbirini bozmaz: ajan `kurulum_yok` der, site bilinmeyen işlem almaz.

## 4. Ekran

- Operasyon Fişleri › **SEBO Araç Yüklemeleri**. Kapı `muhasebe_sayfa_can('sebo_yukleme_fisleri')` = `muhasebe.sebo_yukleme_fisleri.read` (yalnız Gör). VARSAYILAN KAPALI; tohum/türetme yok; yönetici açık.
- Liste: tarih (varsayılan son 30 gün) · belge no (tarihleri geçersiz kılar) · parti · cari (müşteri ya da nakliyatçı, SEBO adıyla) · plaka (dorse dahil) · SEBO'da silinenler. Sütunlar: Tarih · Belge No · Parti · Müşteri · Plaka · Şoför · Nakliyatçı · Palet · Adet · Daralı · Dara · Safi · Palet fişi bağı (bağlı satır / satır) · Açıklama · Ref; alt satırda toplamlar (iptal/silinen hariç).
- Ayrıntı (`?ref=`): başlık bilgileri, **tutarlılık denetimi** (palet = satır sayısı; adet/daralı/dara/safi = satır toplamı; bağlı palet fişi aynada mı; palet fişi aynada bu yüklemeye işaretli mi), satırlar. Bağlı palet fişinin aynadaki belge no'su gösterilir; kullanıcının SEBO Palet Fişleri yetkisi varsa bağlantıdır.
- Kart hücreleri SEBO adını, eşleşmişse altında "↳ yerel ad"ı, eşleşmemişse "eşlenmemiş" rozetini gösterir. KG tam sayı, ayraçsız.

## 5. Kurulum (sahip)

1. migrate.php › **SEBO Köprüsü** kartını yeniden çalıştırın ("✓ Araç yükleme aynası var" görünmeli).
2. SEBO Eşleme › Köprü sekmesinden programı yeni paketle güncelleyin (ajan **1.4.0**).
3. Ajan ilk turda araç yüklemelerini tam okur (konum boş).
4. Roller › Operasyon Fişleri › **SEBO Araç Yüklemeleri** — gerekiyorsa role "Gör" verin.

## 6. Doğrulama

```bash
php scripts/sebo_kopru_smoke.php     # §9: tam/artımlı (GUNCE 'AY'), kesinti, silinme, tam_bitti güvenliği, doğrulama, tutarlılık, palet bağı, kişisel veri yok, liste/ayrıntı, sayfa kapısı
node scripts/dashboard_navigation_smoke.js
```

Gerçek SEBO kopyasında (salt okunur, uçtan uca ajan → site, 2026-12-13): tam okuma **478 yükleme / 6628 satır** (palet + yükleme birlikte 1,2 sn); konum 65998; ikinci tur `degisiklik_yok`; 478 yüklemenin **tamamında** tutarlılık denetimi ✓ (palet fişine bağlı 6007 satırın fişi aynada ve yüklemeye işaretli). Örnek belge **511**: 26 palet · 2360 adet · 21962 daralı · 1518 dara · 20444 safi = satır toplamları.

## 7. Araç yükleme GÖNDERİMİ (sahip GO'su 2026-12-13; anahtar VARSAYILAN KAPALI)

Yerel araç yükleme taslağı → köprü ajanı → SEBO `IHRACATYUKLEME` + `IHRACATYUKLEMEDETAY`. Palet fişi gönderimiyle (Faz 3) aynı kuyruk, aynı köprü uçları, aynı hedef veritabanı kilidi; **ayrı anahtar**.

**Taslak = başlık + SEBO'da ZATEN OLAN palet fişlerinin seçimi.** Başlık bizim kartlarla girilir (müşteri, nakliyatçı (boş = SEBO 0), depo, şube; plaka/dorse boşluksuz, şoför, açıklamalar; Türkçe BÜYÜK HARF). Satırlar ELLE girilmez: gönderimde SEBO palet aynasından türetilir — SEBO'nun kendi kuralı (gerçek kopyada palet fişine bağlı 6007 satırın tamamı):

- satır `STOK/AMBALAJ/PALET_REF/PLT_DARA/AMB_DARA/ADET/DARALI` = palet fişininki · `DARA = yuvarla(ADET × AMB_DARA + PLT_DARA)` (.5 yukarı, kayan nokta yok — `sebo_yukleme_dara`) · `SAFI = DARALI − DARA`
- başlık `PALET/ADET/DARALI/DARA/SAFI` = satır toplamları · `BELGE_NO` = SEBO'nun şube sayacındaki sıradaki numara (`PARAMS`, `ADI='ARAC_YUKLEME_NO'`; v701 / ajan 1.16.0: sayaç aynı transaction'da 1 ilerletilir, yoksa SEBO sıradaki belgeye aynı numarayı verirdi) · `REF` = `GEN_IHRACATYUKLEME`

**Gönderilemez (varsayım YOK):** müşteri/depo/şube/kullanıcı birincil SEBO eşlemesi yok · palet fişi aynada yok, iptal/silinmiş, SEBO'da zaten bir yüklemede (YUKLEME_REF ya da yükleme aynasında satır), başka bir yerel yükleme gönderiminde, birden çok ürün/ambalaj içeriyor, adet/daralı küsuratlı.

**Yazım (ajan, `SeboYuklemeYazici`, tek transaction):** önce her palet fişini SEBO'da YENİDEN okur (var · iptal değil · satırı var · tek ürün/ambalaj · bağsız · başka yükleme satırında yok · değerler yükle aynı) → belge no + REF → REF'i siteye bildirir (rezerv; ulaşmazsa geri alınır) → **önce satırlar, sonra başlık** INSERT. Palet fişine `YUKLEME_REF` işaretini **SEBO'nun kendi tetikleyicisi** koyar (`IHRACATYUKLEME_AI0 → yuklemedenpaletisaretle`), GUNCE'ye 'AY' kaydını da o yazar — ajan hiçbir UPDATE çalıştırmaz. Commit öncesi: belge no tekil · işaretlenen palet sayısı = satır sayısı · bu fişler başka yükleme satırında yok; değilse geri alınır. Commit sonrası okuma adaptörüyle tekrar okur ve `sebo_yukleme_karsilastir` ile karşılaştırır (palet fişlerinin `YUKLEME_REF`'i dahil). `SEBO_YAZMA_SQL`'de yükleme için yalnız 2 INSERT var; düzelt/sil/iptal YOK.

**Modül sözleşmesi (ajan 1.5.0):** ajan `gonderim_al`'da yazabildiği modülleri (`moduller`) bildirir; site yalnız açık VE ajanın bildirdiği modüllerin işini verir. Modül bildirmeyen eski ajan yalnız palet fişi işi alır (yükleme işi kuyrukta bekler, `neden = modul`). İş `modul` taşır; ajan modül başına ayrı yazıcı açar.

| Dosya | Görev |
|---|---|
| `config/sebo_yukleme_gonderim_core.php` | Taslak (girdi/kaydet/sil), aday palet fişleri, hazırlık, gönder (kuyruk), liste |
| `config/sebo_yukleme_gonderim_ui.php` | SEBO Gönderim › **Araç yüklemeleri** / **Yükleme taslağı** sekmeleri (yalnız çizer) |
| `config/sebo_gonderim_core.php` | Modül tablosu (`sebo_gonderim_moduller`), ortak kuyruk/geri al/incelendi/köprü uçları |
| `config/sebo_gonderim_ortak.php` | `sebo_yukleme_yuk_dogrula` + `sebo_yukleme_karsilastir` (site + ajan AYNI kural) |
| `config/sebo_firebird_yazici.php` | `SeboYuklemeYazici` (YALNIZ ajan) |
| `sebo_gonderim_kaydet.php` | `yk_kaydet` · `yk_sil` · `yk_gonder` · `yk_geri_al` · `yk_incelendi` |

**Tablolar** (yalnız migrate.php › SEBO Köprüsü kartı): `sebo_yukleme_gonderimleri` (başlık + durum + dondurulmuş yük + SEBO REF/belge no) · `sebo_yukleme_gonderim_paletleri` (seçilen palet fişi REF'leri, sıra = SEBO satır sırası). Eşleme türü **depo** (SEBO `DEPOLAR`) eklendi.

**Kapılar** (hepsi VARSAYILAN KAPALI, yönetici açık): sayfa + taslak = palet gönderimiyle aynı (`muhasebe.sebo_gonderim.read/create/edit/delete`) · "SEBO'ya gönder / geri al / incelendi" = içerik anahtarı **`ui.sebo.yukleme_gonder`** (`since = 0`; `ui.sebo.gonder` yüklemeyi AÇMAZ, tersi de) · anahtar `yukleme_acik` yalnız yönetici (Ayarlar). Pilot günlük sınırı modül başına sayılır. Audit modülü `sebo_yukleme_gonderim` (şoför adı yazılmaz).

**Kurulum (sahip):** (1) migrate.php › SEBO Köprüsü (✓ "Araç yükleme gönderim taslak tabloları"). (2) Köprü programını yeni paketle güncelleyin (ajan **1.5.0**). (3) SEBO Eşleme › **Depo** sekmesinde depoları eşleyin. (4) Anahtarı **palet fişi pilotu kabul edildikten sonra**, hedef = test kopyası adıyla açın.

**Doğrulama:** `php scripts/sebo_yukleme_gonderim_smoke.php` — şema/ayar, dara kuralı, yük doğrulama + karşılaştırma, taslak, hazırlık (eşleme varsayımı yok), kuyruk + eski ajana iş verilmemesi, yetki kapıları ve **sentetik Firebird'e uçtan uca ajan yazımı** (gerçek tetikleyici mantığı: palet işaretleme + GUNCE 'AY'; yarışta hiçbir şey yazılmaz; rezerv ulaşmazsa geri alınır). Gerçek SEBO kopyasının yazılabilir test kopyasında yazıcı ayrıca denendi (2026-12-13): 3 palet → REF 749 / belge 512, tekrar okuma farksız, GUNCE'de 'AY' + palet fişleri için 'PF Degişti' (SEBO tetikleyicisi), aynı palet fişiyle ikinci deneme yazmadan reddedildi. Uçtan uca kabul testi (site + ajan + gerçek tetikleyiciler): `scripts/sebo_gonderim_kopya_testi.php`, sonuçlar `docs/SEBO_GONDERIM_TEST.md`.

## Var olan yüklemenin başlığını düzeltme (v701, ajan 1.16.0)

Sahip kararı (2026-12-24): iki sistem aynı veritabanını kullanıyormuş gibi çalışsın. Kayıt Düzenle'de (SEBO araç yüklemesi) **Güncelle**'ye basınca Genel Bilgiler / Nakliye Bilgileri değişikliği ayrı bir gönder düğmesi olmadan SEBO'ya yazılır.

- **Akış:** `sebo_duzeltme_kaydet` → `sebo_duzeltmeler` satırı (yalnız değişen alanlar, eski → yeni) + `sebo_sync_jobs` (`modul = yukleme_duzelt`) → ajan `SeboDuzeltYazici` → tekrar okuma → ayna. Ajan almadan yapılan ikinci kaydetme ilkiyle birleşir. Bekleyen değer ekranlarda hemen görünür (`sebo_ye_plan_satirlari`).
- **Alanlar:** `SEBO_DUZELTME_TANIM` (firma, tarih, parti no, depo, açıklama 1/2, nakliyatçı, şoför, telefon, plaka, dorse, şoför notu). Yüklemenin ihracat faturası varsa (`FTR_REF > 0`) hiçbir alan değişmez: SEBO bütün fişi kilitler (v761; ajan 1.35.0 da denetler). Belge no, şube, döviz, fatura/bekleme ref, not salt okunur.
- **İki taraf aynı anda değiştirirse:** kayıt SEBO'da kilitlenip yeniden okunur; aynı alan değişmişse üstüne YAZILMAZ, SEBO'daki kalır, kullanıcı formda ve Kayıt Görünümü'nde nedenini görür. Farklı alanlar değişmişse ikisi de kalır.
- **Gecikme:** ajan turlar arasında `SEBO_KOPRU_HIZLI_SN` (5) saniyede bir SEBO günlüğünün (GUNCE) ve site kuyruğunun sonuna bakar (`hizliBak`, uç `bekleyen`); ilerlemişse hemen tur yapar.
- **Kapılar:** yönetici anahtarı `duzeltme_acik` (VARSAYILAN KAPALI) + hedef veritabanı adı · içerik izni `ui.sebo.duzelt` (varsayılan kapalı) · kullanıcının SEBO karşılığı · kayıt kilitli / iptal / silinmiş değil. Kapalıysa kutular salt okunur ve nedeni yazar.
- **pdo_firebird tuzağı:** `PDO::ATTR_AUTOCOMMIT => 0` verilmezse PHP 8.3 transaction içindeki her deyimi ayrı kesinleştirir; `rollBack` geri almaz, `WITH LOCK` tutmaz. 1.16.0 öncesi ajanda bu açık vardı; bu yüzden site yazma işini yalnız 1.16.0 ve üstüne verir (`SEBO_GONDERIM_ASGARI_AJAN`).
- **Kurulum (sahip):** migrate.php › SEBO Köprüsü · köprü paketini 1.16.0'a güncelle · SEBO Eşleme › Kullanıcı · SEBO Gönderim › Ayarlar'da hedef veritabanı + "SEBO kayıtlarını buradan düzeltme açık".
- **Test:** `php scripts/sebo_duzeltme_smoke.php` · `node scripts/sebo_duzeltme_ui_smoke.js` · `php scripts/yukleme_dugme_v686_smoke.php` · gerçek kopyada `scripts/sebo_gonderim_kopya_testi.php` bölüm 8.

## Palet fişsiz satırlar (v763, ajan 1.35.0)

SEBO'da araç yüklemesine palet fişi olmadan da satır girilir (müşteri / fason malı): `IHRACATYUKLEMEDETAY.PALETFISI_REF = 0`. Bizde de aynı işler:

- **Ekran:** Kayıt Görünümü › Paletleri Değiştir (`sebo_yukleme_palet.php`) › "Palet fişsiz paletler": ekle, düzelt, sil. Değişiklikler listede bekler, sayfadaki tek **Kaydet** ile palet ekleme / çıkarma ile birlikte gider. Kayıt Görünümü'nde fişsiz satıra basınca bu ekran o satırla açılır.
- **Kurallar (SEBO'daki gibi):** yeni satır son satırın kopyasıdır; ürün zorunlu; kasa adeti > 0; Net = Brüt − Dara, eksi olamaz; Dara = kasa adeti × kasa darası + palet darası, elle değiştirilebilir. Kayıtlı satırın darası kasa / palet yeniden seçilmedikçe hesaplanmaz. Başlıktaki palet sayısı farklı palet no (`SATIR_NO`) sayısıdır. Kilolar tam sayıdır.
- **Yük:** `yukleme_palet` işinde `fissiz` (ekle / duzelt / sil, `eski` + `yeni`) ve `fissiz_once`; ortak doğrulama `sebo_fissiz_satir_dogrula`. Yazıcı satırı kilitli yüklemede yeniden okur: satır SEBO'da değişmiş ya da silinmişse hiçbir şey yazmaz, neden ekranda söylenir. Palet fişli satıra bu yoldan dokunulamaz (SQL koşulu `PALETFISI_REF = 0`).
- **Bizde açılan yükleme:** yüklemenin kendi (fişsiz) paletleri `arac_yukleme` işinde `fissiz = 1` satırı olarak gider; devirden sonra SEBO satırı geçerlidir.
- **Kapılar:** yeni anahtar / izin / tablo yok: `duzeltme_acik` + `ui.sebo.yukleme_palet`, yeni yüklemede `yukleme_oto` + `ui.sebo.yukleme_gonder`. Faturalı ya da iptal yükleme değişmez. Fişsiz iş 1.35.0 altı ajana verilmez.
- **Malzeme Çıkışı:** SEBO'da girilmiş fişsiz satır listede görünür, seçilemez (bizde palet kaydı yok). Bizde açılan yüklemenin fişsiz paleti devirden sonra da seçilir: SEBO satırı kasa adeti + brüt ile kendi paletimize eşlenir (`syk_kayitsiz_paletler`, `syk_malzeme_kayitlari`).
- **Test:** `php scripts/sebo_yukleme_palet_e2e_smoke.php` (4b) · `php scripts/sebo_yukleme_yeni_e2e_smoke.php` (5a) · `node scripts/sebo_fissiz_smoke.js`.
