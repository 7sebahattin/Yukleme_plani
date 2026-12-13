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

**Bilerek okunmayan alanlar:** `SOFOR_TC`, `SOFOR_TEL`, `SOFOR_NOT`, `NOTLAR` (kişisel veri / kullanılmıyor). Okuyucu bu kolonları hiç seçmez; ayna tablosunda kolonları yok.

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

## 7. Sonraki adım (ayrı GO)

Yerel araç yükleme taslağı → kontrollü SEBO gönderimi (Faz 3 deseni). Önkoşullar: palet fişi pilotunun kabulü (SEBO İzleme kabul ölçütü bir dönem ✓), yükleme yazımının SEBO tetikleyicileriyle (palet fişine `YUKLEME_REF` işaretleme) test kopyasında denenmesi.
