# SEBO İhracat Faturası Maliyeti — çözümleme (adım 1, salt okunur)

Tarih: 2026-12-14 · Kaynak: yerel SEBO kopyası (repoya girmez) · SEBO'ya hiçbir şey yazılmadı.

Amaç (sahip kararı 2026-12-14): eski Maliyet modülüne (`maliyet*.php`) DOKUNMADAN, maliyeti SEBO'nun kendi yapısına göre
SEBO başlığı altında yeniden kurmak. Bu belge SEBO'nun ihracat faturası maliyetini nasıl ürettiğini gerçek veride
yeniden üreterek kanıtlar; adım 2–3 (ayna ekleri + "SEBO Maliyet / Fatura Hazırlama" ekranı) bu kurallara dayanır.

## 1. Yapı

- SEBO'da maliyet **faturanın içindedir** (`IHRACATFATURAMALIYET`, `BELGE_REF` = fatura). Ayrı maliyet fişi yok.
  `IHRACATSIPARIS*` ve `MASRAFFISI*` tabloları boş (kullanılmıyor). Zincir: Palet Fişi → Araç Yükleme → İhracat Faturası (+ maliyet).
- Satır kolonları: `GRUBU` (A/B/C/D) · `TANIM_REF` · `STOK_REF` · `URUN_REF` · `MIKTAR` · `FIYAT` · `TUTAR` · `HESAPLANAN_FIYAT`.
- Maliyet her zaman **TL**. Başlıktaki `MALIYET_TUTAR` = satırların toplamı.
- Maliyet SEBO'da elle başlatılan bir adımdır: 468 faturanın **142'sinde hiç maliyet satırı yok** (hesaplanmamış).

## 2. Miktar kuralları (maliyetli 326 faturada yeniden üretildi)

| Grup | Satır | MIKTAR | Uyum |
|---|---|---|---|
| A Ürün | fatura satırındaki her ürün (`URUN_REF` = `STOK_REF` = `TANIM_REF` = ürün) | ürünün **SAFİ** kg toplamı (fire düşülmeden; NET değil) | **326 / 326** |
| B Ambalaj | fatura satırı × `AMBALAJSTOK` reçetesi (`TANIM_REF` = satırın `AMBALAJ_REF`) | kasa **ADET** × reçete miktarı (kasa, viyol, etiket …) | **323 / 326** |
| C Palet | araç yüklemesi detayındaki her satır = 1 palet; ürün başına `PALET_REF` × `PALETSTOK` reçetesi | palet sayısı × reçete miktarı (palet 1 · şerit 0,5 · köşebent 4 · şapka 1 …) | **324 / 326** |
| D Ortak | `ORTAKMALIYETTANIM`'daki her tanım bir satır (`TANIM_REF` = −1, `URUN_REF` = −1, `STOK_REF` = hizmet kartı) | `MIKTAR_YERI` 1 → **1** (sevkiyat başı) · 3 → **toplam SAFİ kg** · 6 → **1** | yer 1/6: tamamı; yer 3: 889 SAFİ, 86 "1 + fiyat 0", 48 elle |

- B/C'deki 5 fark: **reçete sonradan değişmiş** (ör. ambalaj 16'dan etiket çıkarılmış, palet 29'un malzemesi değişmiş). SEBO eski faturayı yeniden hesaplamıyor; kurallar doğru.
- D'de 45 eski faturada nakliye (stok 74) iki kez var, 139 (İhracat Nakliye) yok → o tarihte tanım 6 da stok 74'e bağlıymış (tanım sonradan değişmiş).
- `TUTAR = MIKTAR × FIYAT` A/B/C'de **tamamı**; D'de 2818 satırın 22'sinde kullanıcı tutarı elle girmiş (fiyat = tutar / miktar, 4 hane).

## 3. Fiyat kuralları

- `HESAPLANAN_FIYAT` = SEBO yordamı **`MALIYETFIYATIGETIR(stok, kdv_dahil=0, fatura_tarihi, 0)`** (salt okunur; içinde yazma yok).
  Stok kartının `MALIYET_REFERANSI`'na göre: 1 = kartın alış fiyatı · 2 = en yüksek · 3 = ortalama · 4 = en düşük
  (son `STOK_MALIYET_REFERANS_GUN` = 90 gün, en çok `STOK_MALIYET_REFERANS_KAYIT` = 10 giriş) · 0/5 = hesap yok (elle) · >5 = 0.
- D'de `MIKTAR_YERI` = 3 (kg başı) olan kalemde: hesaplanan = yordamın verdiği tutar **÷ faturanın toplam SAFİ kg'ı**
  (örnek: nakliye 52.865 TL ÷ 6.376 kg = 8,2912).
- Yeniden üretim uyumu (bugünkü veriyle, fatura tarihinde): **Ekim %85,4 · Kasım %94,0 · Aralık %97,8**. Eski aylardaki fark,
  SEBO'ya sonradan girilen/düzeltilen alış hareketlerinin ortalamayı değiştirmesinden (yordam "son 10 giriş / 90 gün" çalışır).
  Sonuç: fiyat **taslak hazırlanırken SEBO'dan canlı okunmalı** (ajan yordamı çağırır) — tarihsel tablodan hesaplanmaz.
- `FIYAT` (kullanılan) ≠ hesaplanan olduğunda kullanıcı elle girmiş:

| Grup | fiyat = hesaplanan | elle | fiyat 0 | elle girilenin önceki faturayla aynı olduğu |
|---|---|---|---|---|
| A Ürün | 364 | 335 | 8 | 161 / 335 (ürün kartlarının çoğunda referans 0 = elle) |
| B Ambalaj | 1788 | 140 | 20 | 107 / 140 |
| C Palet | 2244 | 225 | 35 | 195 / 225 |
| D Ortak | 1491 | 1005 | 322 | 886 / 1005 |

  → Varsayılan (v741, sahip kararı 26.12.2026): **hesaplanan varsa o; yoksa boş** (SEBO gibi). Aynı kalemin son kullanılan fiyatı yalnız düğmeyle yazılan bir öneridir; kullanıcı her satırda değiştirebilir.

## 4. Adım 2 — maliyet tanımları aynası (YAPILDI, v656; ajan 1.7.0)

| Veri | SEBO kaynağı | Site tablosu |
|---|---|---|
| Ambalaj + palet reçetesi | `AMBALAJSTOK` (41) + `PALETSTOK` (56): `TANIM_REF`, `STOK_REF`, `MIKTAR` | `sebo_maliyet_receteleri` (`tur` = ambalaj/palet, `sebo_ref` tekil) |
| Ortak maliyet tanımları | `ORTAKMALIYETTANIM` (9): `ADI`, `STOK_REF`, `MIKTAR_YERI`, `PASIF`, `GRUP_KODU`, `YABANCI_ADI` (`OZELMALIYETTANIM` boş) | `sebo_ortak_maliyet_tanimlari` |
| Maliyet referansı + bugünün maliyet fiyatı | `STOKKART.MALIYET_REFERANSI` + `MALIYETFIYATIGETIR(stok, 0, bugün, 0)` | `sebo_maliyet_fiyatlari` (`stok_ref` tekil; `fiyat` NULL = SEBO hesaplayamadı) |

- Tablolar yalnız migrate.php › "SEBO Köprüsü" kartıyla kurulur (`sebo_maliyet_tablolar()`, durum satırı "Maliyet tanımları aynası"). Kurulu değilse ajan hiç okumaz (nabız `maliyet_hazir`).
- Ajan 15 dakikada bir (gün değişince ya da "tam okuma" istenince hemen) TAM paket gönderir: köprü eylemi `maliyet`; site tek işlemde reçeteleri ve ortak tanımları yeniler. Gerçek kopyada 97 reçete + 9 ortak + 90 fiyat ≈ 12 KB, 0,9 sn.
- Fiyat istenen kartlar: reçete kartları ∪ ortak tanım kartları ∪ maliyet referansı 1..4 olan kartlar (en çok 3000).
- **Yordam güvenliği:** okuyucu `MALIYETFIYATIGETIR`'i çağırmadan önce onun ve çağırdığı tüm yordamların (bugün `POKU`, `STOKHAREKETLERI`) kaynağını `RDB$PROCEDURES` + `RDB$DEPENDENCIES` üzerinden tarar; yorum ve dizeler dışında `INSERT/UPDATE/DELETE/MERGE/EXECUTE STATEMENT/EXECUTE PROCEDURE/IN AUTONOMOUS/GEN_ID/NEXT VALUE/POST_EVENT/RDB$SET_CONTEXT/DDL` geçerse fiyat OKUNMAZ (`fiyat_durum = yordam_guvensiz` + neden), reçeteler yine yenilenir, sitedeki eski fiyat anlık görüntüsü korunur. Kaynak okunamazsa da güvensiz sayılır.
- Bekçi: `FROM/JOIN ad(` biçimindeki her çağrı `SEBO_OKUNABILIR_YORDAMLAR` (yalnız `MALIYETFIYATIGETIR`) içinde olmalı; tablo adı parantezle, yordam adı parantezsiz kullanılamaz.
- SEBO şema hatası (tablo/kolon yok) yalnız bu modülü atlatır (`hata:sema`, son hata siteye yazılır, 15 dk sonra yeniden denenir); diğer aynalar etkilenmez.
- Kart (stok/ambalaj/palet) aynası, fatura/yükleme aynaları zaten vardı. Test: `php scripts/sebo_maliyet_smoke.php`.

## 5. Sonraki adımlar (sahip kararı: gönderim testleri EN SONDA, hepsi birlikte)

2. ~~Ayna ekleri (reçeteler, ortak tanımlar, maliyet referansı, fiyat anlık görüntüsü) — ajan + şema (GO).~~ **Yapıldı (v656, §4).**
3. ~~"SEBO Maliyet / İhracat Faturası Hazırlama" ekranı (SEBO grubu): araç yüklemesi seç → fatura satırları + A/B/C/D maliyet bu kurallarla dolar; fiyat varsayılanı §3; raporlar (fatura başı kâr, kg başı maliyet). SEBO'ya yazmaz.~~ **Yapıldı (v656): `sebo_fatura_hazirla.php` — ayrıntı `docs/SEBO_FATURA_HAZIRLAMA.md`.**
4. Fatura + maliyet gönderimi (anahtar KAPALI; cari/KDV/muhasebe etkisi nedeniyle ayrı GO).
5. Test kopyasında toplu gönderim testi: palet fişi + araç yükleme + fatura/maliyet.
