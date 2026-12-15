# SEBO ek aynaları — Satış Faturası · Çek Dekontu · Dövizli Cari Fiş · Stok Dönüşüm · Transfer (v658)

Köprü ajanı 1.10.0 SEBO'daki beş kaydı siteye **salt okunur** aynalar. Site SEBO'ya hiçbir şey yazmaz.
Firebird yalnız ajanda yüklenir (sitede yok). Bu belge `docs/SEBO_MUHASEBE_AYNA.md`'deki yol haritasının 4–6. adımlarıdır.

## Satış Faturaları (`sebo_satis_faturalari.php`)

- SEBO'da `SATISFATURASI` / `SATISFATURADETAY` tabloları alış faturasıyla **aynı kolonları ve toplam kurallarını** taşır.
  Bu yüzden alış çekirdeğinin üçüncü türüdür: `sebo_alis_tur('satis')` (`config/sebo_alis_core.php`).
- Tablolar `sebo_satis_faturalari` / `sebo_satis_fatura_detaylari` (`sebo_satis_tablolar()`).
- Köprü eylemleri: `satis` · `satis_sil` · `satis_tam_bitti`. GUNCE tipi `'SF'`, ilerleme `sebo_sync_state['satis']`.
- Ekran ortaktır (`sebo_alis_ekran($pdo, 'satis')`); etiketler satışa göre değişir ("Tahsil edilecek", "tahsilat").
- Gerçek kopya: 11 fatura, toplam 233.898,70; tutarlılık denetiminde ✗ 0.

## Ortak tasarım: imzaya dayalı TAM ayna

Çek, dövizli fiş, stok dönüşüm ve transfer için GUNCE'ye güvenilemez:

- SEBO çek dekontuna sonradan eklenen **hareket satırlarını** (CEKDEKONTDETAY) GUNCE'ye yazmaz.
- `STOKDONUSUM` eklemesi GUNCE'ye `'PF'` (palet fişi) tipiyle düşer.

Bu yüzden bu dört modül artımlı değil **tam** okunur; okumanın gerekip gerekmediğine bir **imza** karar verir.

- Ajan `ekAynaImza(modul)` ile her tablonun özetini alır: `COUNT(*)`, `MAX(REF)`, `MAX(USER_TIME)` ve tutar toplamları,
  ayrıca modülün GUNCE tipindeki kayıt sayısı. Sonuç `sha1` ile tek bir imzaya iner.
- Ajan tam okumayı şu durumlarda yapar:
  - imza, sitenin bildiği imzadan farklıysa;
  - tam okuma istenmişse;
  - son tam okumanın üzerinden 24 saat geçmişse (ajan durum anahtarı `ek_<modul>_son_tam`).
- Köprü eylemleri (`config/sebo_ek_ayna_core.php`):
  - `ek_ayna {modul, kume, tam_kimlik, satirlar}`: satırları `sebo_ref`'e göre ekler ya da günceller (bir istekte en çok 2000 satır).
  - `ek_ayna_bitti {modul, tam_kimlik, imza, okunan}`: her küme için okunan sayı aynadaki sayıyla karşılaştırılır.
    - Sayı tutmazsa ya da ilk küme 0 okunduğu hâlde ayna doluysa 422 döner ve hiçbir satır silinmez.
    - Sayı tutarsa bu turda görülmeyen satırlar (`tam_kimlik` farklı) aynadan **kaldırılır**, imza ve özet kaydedilir
      (`sebo_sync_state` kapsamları `ek_<modul>` ve `ek_<modul>_imza`).
- İmza, ayrıntı satırlarındaki önemli alanların toplamlarını da içerir (çek hareketi tarihi, dönüşümde daralı/dara/fiyat/ambalaj,
  transferde adet/fiyat). Böylece yalnız satırı düzeltilen belge de bir sonraki turda yeniden okunur.
- Nabız `ek_ayna: {modul: {hazir, imza}}` döner. Şeması kurulmamış modülü ajan atlar.
- Kalıcı bir SEBO hatası (eksik kolon, bekçi reddi) yalnız o modülü atlatır: ajan siteye `hata` bildirir, diğer modüller ve
  maliyet senkronu sürer; o modül saatte bir yeniden denenir. Bağlantı ve kilit hataları turun genel hata yoluna gider.
- İptal kuralı tektir: `USER_ACT` "iptal" ile başlıyorsa (harf büyüklüğünden bağımsız) kayıt iptal sayılır. İptal edilen kayıt
  listede üstü çizili görünür, toplamlara girmez.
  401 dışındaki 4xx yanıtta yalnız o modül atlanır; 401 ve 5xx turu durdurur.
- Okuma SQL'i ve kolon sözleşmesi tek yerdedir: `SEBO_EK_AYNA_SQL` / `SEBO_EK_AYNA_IMZA` (`config/sebo_firebird.php`) ↔
  `sebo_ek_ayna_kumeler()` (`config/sebo_kopru_sema.php`). Test bu iki listenin kolonlarını birbirine karşı denetler.

| Modül | Küme → tablo | GUNCE |
|---|---|---|
| `cek` | `cek` → `sebo_cek_dekontlari` · `cek_hareket` → `sebo_cek_hareketleri` | CK |
| `dovizli_fis` | `dovizli_fis` → `sebo_dovizli_fisler` | DC |
| `stok_donusum` | `stok_donusum` → `sebo_stok_donusumleri` · `stok_donusum_detay` → `sebo_stok_donusum_detaylari` | SD |
| `transfer` | `transfer` → `sebo_transfer_fisleri` · `transfer_detay` → `sebo_transfer_detaylari` | TR |

## Çek Dekontu (`sebo_cek_dekontu.php`)

- Liste: alınan / verilen çekler, vadeye göre sıralı. Süzgeçler: tarih, belge no, cari / çek no, durum (alınan · verilen · portföyde · kapalı).
- **Pozisyon** SEBO'nun `CEKSENETPOZ` kuralıyla bulunur: çekin ilk dekontu dışındaki EN SON hareketi (tarih, sonra REF sırası).
  Hareket yoksa çek **PORTFÖYDE**dir. Hareket tipleri: 1 portföye giriş · 2 elden tahsil/ödeme · 3 bankadan tahsil/ödeme ·
  4 tahsilde · 5 yasal takipte · 6 teminata verildi · 7 iade edildi · 8 ciro edildi.
- İptal edilen çekler listede görünür, toplamlara girmez (TL).
- Gerçek kopya: 36 çek, 39 hareket; 33 portföyde, 3 kapalı (5, 6, 7 numaralı çekler, ciro edildi).
  Alınan 14.255.866, verilen 43.756.968.

## Dövizli Cari Fişleri (`sebo_dovizli_cari_fisleri.php`)

- `DOVIZLIFISHAREKET` tek tablodur, satırı yoktur. Para birimi adı `DOVIZTANIM.ADI`'dan gelir (`KODU` değil: EUR'un kodu `ECU`'dur).
- Toplamlar **para birimine göre ayrı** verilir; farklı para birimleri toplanmaz. Etkisiz ve iptal edilen fişler toplama girmez.
- Gerçek kopya: 43 fiş — TL 2 (giren 8.925,44) · EUR 12 (310.031,79) · GBP 2 (47.810) · USD 27 (giren 172.903,87 / çıkan 3.919,55).

## Stok Dönüşüm Fişleri (`sebo_stok_donusum_fisleri.php`)

- Girdi ürün (başlık) → çıktı ürünler (satırlar). Ayrıntıda beş tutarlılık kuralı denetlenir:
  başlık adet / safi / tutar = satır toplamları; satırda safi = daralı − dara; satırda tutar = safi × fiyat.
- Gerçek kopya: 18 fiş / 124 satır; ✗ 0.

## Transfer Fişleri (`sebo_transfer_fisleri.php`)

- Depolar arası transfer. SEBO'da belge toplamı çoğu fişte 0'dır, bu yüzden listede miktar satırlardan toplanır.
  Ayrıntıda "belge toplamı = satır tutarları" denetlenir.
- Gerçek kopya: 2 fiş / 8 satır.

## Cari ekstre bağı

`sebo_cari_belge_aynalari()` (`config/sebo_cari_hareket_core.php`) artık SF, CK ve DC belgelerini de tanır.
Her girdinin `bag` anahtarı vardır: `ref` = `CARIHAREKET.BELGE_REF` aynanın `sebo_ref`'idir; `belge` = belge numarasıyla bağlanır (KF, DC).
Bağlantı yalnız kullanıcı o sayfayı görebiliyorsa çizilir.

## Yetki ve kurulum

- Beş sayfa da SEBO grubundadır ve Roller'de `muhasebe.<slug>.read` (yalnız Gör) ile açılır.
  Varsayılan kapalıdır: tohum yok, eski izinlerden türetilmez, yönetici her zaman görür.
- Tablolar yalnız migrate.php › "SEBO Köprüsü" kartından kurulur (9 yeni tablo). Kurulmamış modülü ajan okumaz, sayfa kurulum notu gösterir.
- Ajan 1.10.0 gerekir (`tools/sebo_kopru/`). Eski ajan bu modülleri okumaz; sayfalar "henüz okunmadı" der.

## Test

- `php scripts/sebo_ek_ayna_smoke.php` — şema, sahte okuyucuyla uçtan uca ajan turu, güvenlik (HMAC, eksik/yanlış küme, sayı tutmazlığı),
  çek pozisyonu, dövizli/dönüşüm/transfer toplamları, yetki kapıları ve ekranlar (satış faturası dahil), cari ekstre bağları,
  okuyucu SQL'inin site sözleşmesiyle aynılığı.
