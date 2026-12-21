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
- **Bilerek okunmayan:** şoför / plaka / nakliyatçı alanları ve `NOTLAR`.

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

### Fatura › Alış Faturaları içinde (v695, ikiz)

- Kullanıcı kararı (2026-12-21): ikiz uygulama — SEBO'nun alış faturaları bizim **Alış Faturaları** listesinde yerel belgelerle tarihe göre karışık görünür ("SEBO" rozeti). SEBO `IADE = 1` → **Alış İadesi** çipi, değilse **Alış**; Müstahsil çipinde SEBO satırı yok.
- Ayrıntı bizim etiketlerle: satırlar # · Kod · Ürün / hizmet (+ üretici, parti) · Miktar (+ birim) · B.fiyat · İsk % · KDV · Tutar (KDV hariç = Brüt − İskonto + Rüsum); toplamlar Ara toplam (= SEBO Brüt) · İskonto · KDV matrahı · KDV · Genel toplam (+ sıfır değilse Rüsum, Tevkifat, Ödenecek, Belge ödemesi); SEBO toplam kuralları özet satırı.
- Salt okunur: cari alacağını ve stok girişini SEBO yazar; düzenleme şimdilik SEBO'da. Yeni tablo YOK (göç gerekmez). Kod `config/fatura_sebo_alis.php`, test `scripts/fatura_sebo_alis_smoke.php`. Görmek için Alış Faturaları + SEBO Alış Faturaları izni; SEBO belgeleri depoya göre süzülmediğinden depo kısıtlı kullanıcıya gösterilmez (yönetici her zaman görür).

## 4. Yetki (varsayılan KAPALI, yönetici her zaman)

`muhasebe.sebo_alis_faturalari.read` (Roller › SEBO › SEBO Alış Faturaları › Gör) — sayfa salt okunur olduğundan Ekle/Düzenle/Sil yok. Kapı `sebo_alis_can()` = `muhasebe_sayfa_can('sebo_alis_faturalari')`; menü, ana sayfa kartı ve sayfa aynı kapıyı kullanır. Eski izinlerden türetilmez, kurulum tohumunda yok.

## 5. Kurulum (sahip)

1. migrate.php › **SEBO Köprüsü** kartı → "✓ Alış faturası aynası var".
2. SEBO bilgisayarında köprü programını yeni paketle güncelleyin (ajan **1.8.0**). İlk turda alış aynası tam okunur; sonra GUNCE 'AF' ile artımlı.
3. Roller'de ilgili role sayfa Gör.

## 6. Test

- `php scripts/sebo_alis_smoke.php` — şema, ajan uçtan uca (tam/artımlı/silinme/sayım güvenliği), denetim, liste/toplam, yetki kapıları (yönetici · ilgisiz rol · yalnız Gör), ekran, statik (bekçi sorguları kabul eder, UPDATE'i reddeder).
- Gerçek kopya (yerel, repoya girmez): gerçek `SeboPdoOkuyucu` + ajan + site çekirdeği ile tek tur 2,0 sn, en büyük istek ~1,5 MB; ayna 619 fatura / 888 satır; denetim 0 ✗; Firebird toplamı (619 / 122.759.439,90 TL, KDV 4.793.816,11) aynayla kuruşu kuruşuna eşit; ikinci tur `degisiklik_yok`.
