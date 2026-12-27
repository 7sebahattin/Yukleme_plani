# SEBO muhasebe aynaları — Stok Giriş Fişleri · Kasa Fişleri · Cari Hareketleri (v657)

Köprü ajanı 1.9.0 SEBO'daki üç muhasebe kaydını siteye **salt okunur** aynalar. Site SEBO'ya hiçbir şey yazmaz.
Firebird yalnız ajanda yüklenir (sitede yok).

## Neden bu üçü (eksik alan taraması, 2026-12-15, gerçek kopya)

| SEBO menüsü | Tablo | Kayıt | Durum |
|---|---|---|---|
| Stok Giriş Fişleri | STOKGIRISFISI / DETAY | 431 fiş / 486 satır | **v657 aynası** |
| Kasa Fişleri | KASAHAREKET | 562 hareket | **v657 aynası** |
| Cari Hareketleri / Ekstre | CARIHAREKET | 2174 satır, 217 cari | **v657 aynası** |
| Çek Dekontu | CEK* | 36/39 | **v658 aynası** (`docs/SEBO_EK_AYNALAR.md`) |
| Dövizli Cari Fiş | (DC) | 43 | **v658 aynası** |
| Satış Faturası · Stok Dönüşüm · Transfer | — | 11 · 18 · 2 | **v658 aynası** |
| Mal Kabul · Kantar · Cari Dekont · Senet · Stok Çıkış · İrsaliye · Müstahsil · Sipariş · Masraf · POS | — | 0 | veri yok |

## Stok Giriş Fişleri (`sebo_stok_giris_fisleri.php`)

- SEBO'da stok giriş fişi alış faturasıyla **aynı kolonları ve toplam kurallarını** taşır. Bu yüzden çekirdek ortaktır:
  `config/sebo_alis_core.php` artık `$tur` parametresi alır (`'alis'` | `'stok_giris'`, `sebo_alis_tur()`).
- Tablolar `sebo_stok_giris_fisleri` / `sebo_stok_giris_detaylari`. Şemaları alış şemasından türetilir (`sebo_stok_giris_tablolar()`).
- Köprü eylemleri: `stok_giris` · `stok_giris_sil` · `stok_giris_tam_bitti`. İlerleme kaydı `sebo_sync_state['stok_giris']` içindedir (GUNCE `'SG'`).
- Ekran ortaktır: `config/sebo_alis_ui.php` › `sebo_alis_ekran($pdo, $tur)`. Stok girişte fatura tipi ve e-belge alanları gösterilmez.
- Gerçek kopyada 431 fiş / 486 satırın hepsi tutarlılık denetiminden geçti (✗ 0). Fatura tutarı toplamı Firebird ile birebir aynı: 178.311.918,18.

## Kasa Fişleri (`sebo_kasa_fisleri.php`)

- `KASAHAREKET` tablosunda her hareket tek kayıttır ve satırı yoktur. GUNCE `'KF'` kaydındaki `BELGE_REF`, `KASAHAREKET.REF`'tir.
- Kasa adı (`KASATANIM.ADI`) ve hareket tipi adı (`KASAHAREKETTIP.ADI`) okuma sırasında alt sorguyla birleşir.
- Tablo `sebo_kasa_hareketleri`. Köprü eylemleri: `kasa` · `kasa_sil` · `kasa_tam_bitti`. Çekirdek: `config/sebo_kasa_core.php`.
- Ekran bir kasa defteridir: tarih + REF sırasıyla giren, çıkan ve toplam.
  - **Devir** = başlangıç tarihinden önceki etkin giren − çıkan.
  - **Yürüyen bakiye** yalnız tarih + kasa süzgecinde gösterilir. Tip, cari ya da belge süzgecinde yalnız toplam verilir.
  - İptal, ETKISIZ ve SEBO'da silinen hareketler toplama ve bakiyeye girmez.
- Gerçek kopya: 562 hareket. Giren 91.431.083,33 / çıkan 96.811.449,77; ikisi de Firebird ile birebir.

## Cari Hareketleri (`sebo_cari_hareketler.php`)

- `CARIHAREKET` tablosunun **kendi GUNCE tipi yoktur**. SEBO bir belgeyi değiştirince o belgenin cari satırlarını yeniden yazar ve REF'leri değişir.
  Bu yüzden artımlı okuma güvenli değildir. Ajan tablonun TAMAMINI şu durumlarda okur:
  - cariyi etkileyen belgelerin GUNCE sonu (`cariGunceSonRef`) sitedeki noktayı geçince. Palet fişi, araç yükleme, stok dönüşüm ve transfer bu hesaba girmez (`SEBO_CARI_ETKISIZ_GUNCE_TIPLERI`);
  - site henüz bir nokta bilmiyorsa;
  - tam okuma istenince;
  - günde bir kez.
- v753 (ajan 1.32.0): satırın bağlı olduğu belge `ilgi_bt` / `ilgi_ref` olarak gelir (`SEBO_CARI_ILGI_KAYNAK`: kasa fişi, cari / çek dekontu, dövizli fiş). Ayrıntı `SEBO_ALIS_FATURA.md`.
- Köprü eylemleri: `cari_hareket` (yalnız `tam_kimlik` ile gelir) · `cari_hareket_tam_bitti`.
  - Okunan sayı tutarsa, bu turda görülmeyen satırlar aynadan **kaldırılır** (`silindi` işareti tutulmaz; eski REF'ler anlamsızdır).
  - Sayı tutmazsa ya da hiç satır okunmadığı hâlde ayna doluysa 422 döner ve hiçbir satır silinmez.
- **Para birimi:** SEBO dövizli belgede cari kaydını döviz tutarıyla tutar (`BORC = DOV_BORC`; kur çoğu kayıtta 1).
  - Bu yüzden bakiye ve ekstre **para birimine göre ayrı** hesaplanır. Para birimi adı `DOVIZTANIM.ADI`'dan gelir (`ECU` kodu yerine `EUR`).
  - Dövizsiz ya da TL olan satırlar `TL` sayılır. Farklı para birimleri asla toplanmaz.
- Ekran iki görünümden oluşur:
  - **Cari bakiyeleri:** her cari × para birimi için borç, alacak, bakiye (B/A) ve son hareket. Ad/kod araması ve para birimi süzgeci vardır. Bakiyesi sıfır olanlar varsayılan olarak gizlidir.
  - **Ekstre** (`?cari=`): para birimi başına ayrı bölüm, devir ve yürüyen bakiye. Aynası olan belgeye (AF / İF / SG / KF) numarası ve bağlantısı eklenir; bağlantı yalnız o sayfanın izni varsa çizilir.
- Gerçek kopya: 2174 satır, borç 369.908.965,24 / alacak 408.797.978,55 (Firebird ile birebir).
  - Para birimi dağılımı: TL 2003 satır (341'inde TL döviz kodu), EUR 62, USD 52, RUB 53, GBP 4.

## Yetki

- Üç sayfa da SEBO grubundadır ve Roller'de `muhasebe.<slug>.read` (yalnız Gör) ile açılır. Varsayılan kapalıdır: tohum yok, eski izinlerden türetilmez, yönetici her zaman görür.
  Slug'lar: `sebo_stok_giris_fisleri`, `sebo_kasa_fisleri`, `sebo_cari_hareketler`.
- Düzenleme, silme ve dışa aktarım yoktur.

## Kurulum

1. Şema Migrasyon › **SEBO Köprüsü** kartı. Dört yeni tablo kurulur: `sebo_stok_giris_fisleri`, `sebo_stok_giris_detaylari`, `sebo_kasa_hareketleri`, `sebo_cari_hareketleri`.
2. Windows'taki köprü programını **1.9.0** paketine güncelleyin. İlk turda üç ayna tam okunur.
3. Gerekirse Roller'den ilgili satırları açın.

## Test

- `php scripts/sebo_muhasebe_ayna_smoke.php` (78 denetim): şema, ajan uçtan uca, güvenlik, denetim, kasa defteri, cari bakiye/ekstre, yetki kapıları ve statik denetimler.
- `php scripts/sebo_alis_smoke.php`: ortak çekirdeğin alış tarafı.
