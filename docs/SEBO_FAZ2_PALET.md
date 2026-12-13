# SEBO Köprüsü — Faz 2 (palet fişleri: SEBO'dan salt okunur ikiz)

Durum: Faz 2 kodu hazır (sahip GO'su 2026-12-13: "FAZ 2 İÇİN GO"; tablolar migrate.php › "SEBO Köprüsü" kartıyla). **SEBO'ya yazma/silme YOK** — ajan yalnız okur, site yalnız aynayı tutar. Faz 3 (SEBO'ya gönderim / silme) ayrı GO ister.

## 1. Neden ayrı ayna tabloları (loading_pallets değil)

SEBO kayıt sistemidir; yerel `loading_pallets` / `palet_fisleri.php` taslak ve yerel iş içindir. SEBO satırlarını yerel tabloya karıştırmak iki tarafın kimliğini bulandırır, bir ayna yenilemesinin yerel taslağı ezmesine yol açar ve Faz 3'teki "taslak → SEBO'ya gönder → geri oku → karşılaştır" akışını imkânsızlaştırır. Bu yüzden ayna tamamen ayrı:

| Tablo | İçerik |
|---|---|
| `sebo_palet_fisleri` | `IHRACATPALET` başlığı (15 kolonun tamamı, `sebo_ref` UNIQUE) + `iptal` · `silindi` · `ozet_hash` · `tam_kimlik` · `ilk_gorulme` · `son_gorulme` · `degisme` |
| `sebo_palet_detaylari` | `IHRACATPALETDETAY` satırları (`sebo_ref` UNIQUE, `belge_ref` → başlık) |

Değerler SEBO'daki gibi saklanır (yalnız CHAR sonu boşluk kırpılır; BÜYÜK HARF dönüşümü YOK — veri SEBO'nundur). Kart adları (cari/stok/ambalaj/palet/şube/kullanıcı) Faz 1 referans aynasından ve eşleme tablosundan ekranda çözülür; aynaya kopyalanmaz.

Hazırlık kontrolü `sebo_palet_hazir()` Faz 1'in `sebo_kopru_hazir()`'ından ayrıdır: kart yeniden çalıştırılana kadar Faz 1 çalışmaya devam eder, ajan palet okumasını atlar (`kurulum_yok`).

## 2. Senkron (ajan `tools/sebo_kopru/` 1.1.0)

**Değişiklik günlüğü:** SEBO `GUNCE` tablosu, `BELGE_TIPI = 'PF'` satırları (Eklendi · Degişti · İptal · Silindi). Konum sitede `sebo_sync_state['palet'].son_ref`; yalnız İLERİ gider. Nabız cevabı `palet_hazir` + `palet_gunce` döner.

**Tam okuma** (ilk kurulum = konum boş, Köprü sekmesinden "tam okuma iste", ya da günde bir mutabakat):
1. Önce `MAX(GUNCE.REF)` alınır (okuma sırasında gelen değişiklik sonraki artımlıda yakalanır).
2. Başlıklar REF sırasıyla 1000'erli sayfalanır, detaylar 500'lü parçalarla okunur; her `palet` isteği aynı `tam_kimlik`'i taşır.
3. Sonda `palet_tam_bitti {tam_kimlik, gunce_ref, okunan}`. Site, bu `tam_kimlik` ile görülen satır sayısı `okunan`'a eşit DEĞİLSE 422 döner ve HİÇBİR satırı silinmiş saymaz (yarıda kesilen okuma veri silmez). Eşitse görülmeyen satırlar `silindi=1` olur ve konum `gunce_ref`'e ilerler.

**Artımlı okuma** (her tur):
1. `GUNCE` PF satırları `REF > konum`, 2000'erli.
2. Etkilenen başlıklar + detaylar yeniden okunur; olan başlık `palet`, SEBO'da artık olmayan `palet_sil` ile gönderilir.
3. Konum en sonda `palet {satirlar: [], gunce_ref}` ile ilerletilir — parti yarıda kesilirse sonraki tur aynı partiyi baştan okur.

**Yazma kuralı (site):** başlık upsert; `ozet_hash` değiştiyse ya da satır `silindi` idiyse o belgenin detay aynası silinip yeniden yazılır. "İptal" SEBO'da detayları siler, başlığı bırakır — ayna da öyle gösterir (`iptal=1`, toplamlara girmez).

## 3. Ekran (`sebo_palet_fisleri.php`, yalnız GET)

- Operasyon Fişleri grubunda **SEBO Palet Fişleri**; kapı `muhasebe_sayfa_can('sebo_palet_fisleri')` = `muhasebe.sebo_palet_fisleri.read` (yalnız Gör; düzenleme/silme yok). VARSAYILAN KAPALI, tohum/türetme yok; yönetici açık.
- Süzgeç: tarih aralığı (varsayılan son 7 gün) · belge no (tarihleri geçersiz kılar) · parti · cari (başlık müşterisi ya da detay müstahsili, SEBO adıyla) · silinenleri göster.
- Sütunlar: Tarih · Belge No · Parti No · Müşteri · Müstahsil · Ürün · Ambalaj · Adet · Daralı · Dara · Safi · Palet · Kullanıcı · Açıklama · Ref. Kart hücreleri SEBO adını, eşleşmişse altında "↳ yerel ad"ı, eşleşmemişse "eşlenmemiş" rozetini gösterir. KG tam sayı, binlik ayraçsız. Alt satırda toplamlar (iptal/silinmiş hariç).
- "SEBO Eşleme →" bağlantısı yalnız `sebo_esleme` sayfasına yetkisi olana çizilir.

## 4. Kurulum (sahip)

1. migrate.php › **SEBO Köprüsü** kartını yeniden çalıştır (2 yeni tablo; "✓ Faz 2 palet fişi aynası var" görünmeli).
2. Köprü sekmesinden **SEBO Köprü programını** indir, zip'i aç, `SeboKopru`ya çift tıkla (v650: program kendini kurar/günceller, ayarlar korunur; bkz. `docs/SEBO_FAZ1_KOPRU.md` §5). Ajan sürümü **1.2.0**.
3. Ajan ilk turda tam okumayı kendiliğinden yapar (konum boş).
4. Roller › Operasyon Fişleri › **SEBO Palet Fişleri** — gerekiyorsa role "Gör" ver.

## 5. Test

```bash
php scripts/sebo_kopru_smoke.php     # §8: tam/artımlı okuma, kesinti, tam_bitti güvenliği, doğrulama, günlük mutabakat, liste/toplam, kart çözümü, KG biçimi, sayfa kapıları
php scripts/migrate_panel_smoke.php
php scripts/muhasebe_rol_smoke.php
php scripts/dashboard_sidebar_parity_smoke.php
node scripts/dashboard_navigation_smoke.js
```

Gerçek SEBO kopyasında doğrulandı (2026-12-13, salt okunur kopya, uçtan uca ajan → site): tam okuma 8220 başlık / 8218 detay / 2 iptal (0,8 sn); konum 65998; ikinci tur `degisiklik_yok`. Kabul belgesi **11726**: başlık REF 12073 · detay REF 12110 · 160 adet · 643 daralı · 69 dara · 574 safi — bire bir.
