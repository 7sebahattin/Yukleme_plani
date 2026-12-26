# SEBO Köprüsü — İhracat Faturası + Maliyet aynası (üçüncü modül, salt okunur)

Durum: kod hazır (2026-12-14). Tablolar migrate.php › **SEBO Köprüsü** kartıyla kurulur (kartı sahip çalıştırır). **SEBO'ya yazma/silme YOK**: ajan yalnız okur, site yalnız aynayı tutar. Fatura gönderimi (yerel taslak → SEBO) bu dilimin kapsamında DEĞİL; mali etkisi nedeniyle yol haritasında en sondadır.

Sıra (sahip, 2026-12-14): palet fişi aynası → araç yükleme aynası → **ihracat faturası + maliyet aynası**. Ekran, SEBO'nun "İhracat Faturaları" listesindeki sütunlarla aynı bilgiyi verir.

## 1. SEBO yapısı (gerçek kopyada doğrulandı)

| SEBO tablosu | Kayıt | Not |
|---|---|---|
| `IHRACATFATURASI` | 468 | başlık (327 Eklendi, 141 Değişti) |
| `IHRACATFATURADETAY` | 877 | satır; fatura başına en çok 9; `BELGE_REF` → başlık; `YUKLEME_REF` → araç yüklemesi |
| `IHRACATFATURAMALIYET` | 8123 | maliyet satırı; fatura başına en çok 79 (146'sı başlığı silinmiş öksüz satır — aynaya gelmez) |
| `DOVIZTANIM` | 5 | 1 TL · 2 USD · 3 ECU (euro) · 4 RUB · 5 GBP |

- Detay ve maliyet başlığa `BELGE_REF` ile bağlıdır (FOREIGN KEY yok; SEBO tetikleyicisi `IHRACATFATURASI_AD0` / `_AU0` (İptal) → detay + maliyet satırlarını siler ve `ihracatyukleme.ftr_ref`'i temizler). Fatura kaydedilince SEBO araç yüklemesine `FTR_REF` yazar.
- Değişiklik günlüğü: `GUNCE`, `BELGE_TIPI = 'İF'` (kolon WIN1254; okuyucu tipi **parametre** olarak bağlar — `SEBO_FATURA_GUNCE_TIPI`).
- **v743 / ajan 1.30.0:** `NET_TUTAR`, `MASRAF_TUTAR`, `NOTLAR` (BLOB, en çok 2000 karakter) ve satırdaki `PALET_REFLERI` (BLOB) de okunur; ayrı tablo `sebo_fatura_ek` (migrate.php › SEBO Köprüsü). Tablo ya da SEBO kolonu yoksa okuma eskisi gibi sürer.

### Maliyet grupları (`IHRACATFATURAMALIYET.GRUBU`)

| Grup | Anlamı | `TANIM_REF` | `STOK_REF` | `URUN_REF` |
|---|---|---|---|---|
| A | Ürün (alış) | = ürün | ürün kartı | ürün |
| B | Ambalaj malzemesi | `AMBALAJTANIM` | kasa / viyol / etiket kartı | maliyetin ait olduğu ürün |
| C | Palet malzemesi | `PALETTANIM` | palet / şerit / köşebent / şapka kartı | ürün |
| D | Ortak maliyet | -1 | hizmet kartı (nakliye, gümrükleme, işçilik, analiz, işletme gideri …) | -1 (tüm ürünler) |

`MALIYET_TUTAR` her zaman **TL**'dir (döviz faturada da). `TUTAR` faturanın dövizindedir.

### SEBO toplam kuralları (468 faturanın tamamında 0 fark)

- ADET / DARALI / DARA / SAFI / FIRE / NET / TUTAR = satır toplamları.
- PALET = satırların **EN BÜYÜK** palet değeri (her satır yüklemenin palet sayısını taşır; toplamak 197 faturada yanlış çıkar). v745: taslakta birden çok yükleme varsa her yüklemenin en büyüğü alınıp toplanır (çıkarım).
- NET = SAFI − FIRE · KDV_TUTARI = round(TUTAR × KDV_ORANI / 100, 2).
- MALIYET_TUTAR = maliyet satırları toplamı — **5 faturada SEBO'nun kendisinde tutmuyor** (başlık 0, satırlar dolu: REF 77/belge 44, 137/94, 215/160, 256/197, 553/467). Ekranda ✗ görünür; bu aynanın değil SEBO verisinin farkıdır.
- Her faturanın bir araç yüklemesi vardır (`IHRACATYUKLEME.FTR_REF`), palet sayıları eşittir.
- SEBO ekranındaki **TLTutar** = TUTAR × DOV_KURU + KDV_TUTARI (TL faturada kur 1). RUB faturalarında SEBO kuru 1 girilmiş; bu SEBO'nun değeridir.

## 2. Bileşenler

| Yer | İçerik |
|---|---|
| `config/sebo_kopru_sema.php` | `sebo_fatura_tablolar()` (3 tablo: `sebo_ihracat_faturalari`, `sebo_ihracat_fatura_detaylari`, `sebo_ihracat_fatura_maliyetleri`) + `sebo_fatura_hazir()`; yalnız migrate kartı |
| `config/sebo_firebird.php` | `SeboFaturaKaynagi` (`faturaGunce` · `faturaBasliklarAralik` · `faturaBasliklarRef` · `faturaDetaylar` · `faturaMaliyetler`); sabit kolon listeleri; döviz kodu `DOVIZTANIM` alt sorgusuyla; tablolar bekçi beyaz listesinde |
| `tools/sebo_kopru/kopru_lib.php` | ajan **1.6.0**: `ajan_fatura_satirlari()`; `aynaModulu('fatura')` ek satır kümesi (`ek` = maliyet) ve küçük sayfa (`SEBO_AJAN_FATURA_SAYFA = 100`; gerçek kopyada en büyük istek ~1,5 MB < 4 MB sınır); tur sırası kart → kullanım → palet → gönderim → yükleme → **fatura** |
| `config/sebo_fatura_core.php` | köprü eylemleri `fatura` · `fatura_sil` · `fatura_tam_bitti` (palet/yükleme aynasıyla aynı sözleşme: özet karması, satır + maliyet sil-yeniden yaz, tam okuma sayım güvenliği, ilerleme `sebo_sync_state['fatura']`); liste / ayrıntı / denetim / maliyet grupları |
| `config/sebo_kopru_core.php` | dağıtıcı + nabız `fatura_hazir` / `fatura_gunce`; ajan durumu beyaz listesinde `fatura_gunce` |
| `sebo_ihracat_faturalari.php` | ekran (YALNIZ GET) |

## 3. Ekran — SEBO › SEBO İhracat Faturaları

- **Liste** (varsayılan son 30 gün; belge no / fatura no tarihi geçersiz kılar; cari, takip no süzgeci; "SEBO'da silinenler"): Tarih · Belge No · Cari (SEBO adı + ↳ eşleşen kart) · Fatura No · Takip No · Gönderici · Döviz · Fire · Net · Maliyet (TL)* · Tutar · TL Tutar · Avans · Çıkış Yeri · Teslim Yeri · Palet · Adet · Açıklama. Alt toplam: kg/adet, maliyet ve TL tutar tek satır; döviz tutarı/KDV/avans **para birimine göre ayrı** tabloda (farklı paralar toplanmaz).
- **Ayrıntı** (`?ref=`): başlık bilgileri · tutarlılık denetimi · satırlar (araç yüklemesine bağlantı — yetki varsa `sebo_yukleme_fisleri.php?ref=`; "işaret bekliyor" / "bağ farklı" rozetleri) · **maliyet dökümü*** (grup özet kutuları + açılır gruplar: kalem, ürün, ambalaj/palet tanımı, miktar, fiyat, tutar).
- Araç yükleme ayrıntısı faturaya geri bağlanır (`ftr_ref` → "ihracat faturası").
- Telefonda tablolar kart olur (`tablo-kart`); görsel kontrol 390/768/1280 + koyu temiz.

## 4. Yetki (varsayılan KAPALI, yönetici her zaman)

| Anahtar | Ne açar |
|---|---|
| `muhasebe.sebo_ihracat_faturalari.read` (Roller › SEBO › SEBO İhracat Faturaları › Gör) | sayfa: liste + ayrıntı (maliyet HARİÇ) |
| `ui.sebo.fatura_maliyet` (Roller › İçerik › SEBO İhracat Faturaları; `since = 0`, ön koşul sayfa Gör) | Maliyet sütunu, maliyet dökümü, satırdaki maliyet fiyatı, maliyet denetim kuralı |

Kapılar tek fonksiyonda: `sebo_fatura_can()` · `sebo_fatura_maliyet_can()`. Eski izinlerden türetilmez, kurulum tohumunda yok.

## 5. Kurulum (sahip)

1. migrate.php › **SEBO Köprüsü** kartı → "✓ İhracat faturası aynası var".
2. SEBO bilgisayarında köprü programını yeni paketle güncelleyin (ajan **1.6.0**). İlk turda fatura aynası tam okunur; sonra GUNCE 'İF' ile artımlı.
3. Roller'de ilgili role sayfa Gör (+ gerekiyorsa maliyet içerik kutusu).

## 6. Test

- `php scripts/sebo_fatura_smoke.php` — şema, ajan uçtan uca (tam/artımlı/kesinti/silinme/sayım güvenliği/doğrulama), denetim, liste/toplam, yetki kapıları (yönetici · ilgisiz rol · yalnız Gör · Gör + maliyet), statik.
- Gerçek kopya (yerel, repoya girmez): 468 fatura / 877 satır / 7977 maliyet satırı; tüm denetimlerde ✗ yalnız 5 SEBO anomalisi.
- Ortak tarih doğrulayıcı (`sebo_palet_tarih`) bu dilimde takvim denetimi kazandı (2026-13-40 reddedilir) — palet ve yükleme aynası için de geçerli.
