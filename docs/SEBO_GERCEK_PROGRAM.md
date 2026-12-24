# Gerçek SEBO programı: ekranlar, kurallar, sıra (2026-12-24)

Kaynak: SEBO (Atlaspro) programının kendi menüsü ve palet fişi ekranı, `BOŞ.FDB` şeması (168 tablo, tetikleyiciler) ve test kopyasındaki
kayıt sayıları. Yalnız okundu. Veritabanı Firebird 2.5'tir (ODS 11.2).

## Kullanılan ekranlar ve önerilen yazma sırası

| Sıra | SEBO ekranı | Tablo | Kayıt | Sitede |
|---|---|---|---|---|
| 1 | Palet Fişleri | IHRACATPALET / DETAY | 9192 | ayna + yeni fiş gönderimi (kapalı); düzeltme/iptal farkı `config/sebo_palet_duzelt_core.php` |
| 2 | Araç Yükleme Fişleri | IHRACATYUKLEME / DETAY | 583 | ayna + yeni yükleme gönderimi (kapalı) |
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
