# SEBO Köprüsü — Faz 4 (Palet Fişleri kullanıcı kabul testi ve izleme)

Durum: Faz 4 kodu hazır (sahip: "Sonraki faza geçelim", 2026-12-13). Faz 3'ün gönderim anahtarı yine **KAPALI**; Faz 4 SEBO'ya hiçbir şey yazmaz, yalnız ölçer ve gösterir. Tek yeni tablo (`sebo_izleme_aciklama`) migrate.php › "SEBO Köprüsü" kartıyla kurulur.

Amaç (yol haritası Faz 4): pilot yalnız seçilen kullanıcılar ve belirli belgelerle açılır; içe alma gecikmesi, gönderim başarısı, tekrar deneme, çakışma ve SEBO ↔ yerel fark izlenir. **Bir dönem boyunca fark raporu sıfır ya da tamamı açıklanmış kalmadan sonraki modülün (Mal Kabul) canlı gönderimi açılmaz.**

## 1. Ekran: SEBO İzleme (`sebo_izleme.php`)

Menü: Operasyon Fişleri › **SEBO İzleme**. Dönem seçici: son 1 / 7 / 30 / 90 gün (yalnız gönderim sayılarını etkiler).

| Bölüm | Kaynak | Gösterilen |
|---|---|---|
| Kabul ölçütü | fark raporu + açık sorunlar | ✓ karşılanıyor = en az bir eşitlenen fiş var, açıklanmamış fark 0, açık sorun 0 |
| Köprü ve içe alma | `sebo_kopru`, `sebo_sync_state['palet']`, `sebo_palet_fisleri` | ajan çevrimiçi mi, son nabız (ne kadar önce), bağlı veritabanı, son palet okuması / tam okuma, ayna sayısı, dönemde yeni/değişen, son hata |
| Gönderim | `sebo_sync_jobs` (mysql_to_sebo / palet_fisi), `sebo_gonderim_fisleri`, `sebo_gonderim_ayar` | anahtar, pilot sınırı, iş sayıları (başarılı / kalıcı hata / belirsiz / bekleyen / geri alınan), başarı oranı (başarılı ÷ biten), tekrar deneme, ortalama süre (kuyruk → eşitlendi), çakışma oranı, fiş durumları |
| Fark raporu | gönderilen yük ↔ SEBO aynası | fiş başına fark türü + ayrıntı + açıklama |
| Açık sorunlar | fiş durumu + son iş | inceleme gerekli · çakışma · gönderim hatası · takılı gönderim (ajan yanıtı 15 dk'yı aştı ya da iş belirsiz) |
| Son gönderim işleri | `sebo_sync_jobs` | en yeni 50 iş: durum, deneme, belge no, REF, hata |

## 2. Fark raporu

SEBO'ya gönderilmiş (REF'i bilinen) her fiş, ajanın SEBO'dan okuduğu **ayna** (`sebo_palet_fisleri` / `sebo_palet_detaylari`, Faz 2) ile **gönderilen yük** (`gonderim_yuku`) üzerinden karşılaştırılır. Karşılaştırma kuralı ajanın commit sonrası kullandığıyla AYNIDIR (`sebo_gonderim_karsilastir`, `config/sebo_gonderim_ortak.php`): belge no, tarih, parti, cari/palet/şube REF, palet darası, açıklamalar, kullanıcı; her detayın cari/stok/ambalaj REF'i, ambalaj darası, adet, daralı, dara, safi. CHAR dolgusu, NULL/boş ve sayı biçimi fark sayılmaz.

| Tür | Anlamı |
|---|---|
| Ayna bekleniyor | Yeni eşitlendi, ajanın okuması henüz gelmedi (15 dk). Fark sayılmaz. |
| Aynada yok | 15 dk geçti, REF aynada yok (ajan okumuyor ya da kayıt SEBO'da görünmüyor). |
| Alan farkı | SEBO'daki kayıt gönderilenden farklı (çoğunlukla SEBO'da elle düzeltme). |
| SEBO'da silindi / SEBO'da iptal | Kayıt SEBO'da silinmiş ya da `USER_ACT = İptal`. |
| Yük okunamadı | Gönderilen yük bozuk; karşılaştırılamıyor. |

**SEBO esastır:** fark otomatik düzeltilmez, SEBO'ya geri yazılmaz. Farkın nedeni araştırılır ve **açıklanır**.

### Açıklama

- Açıklama farkın **imzasına** bağlıdır (`sha1(tür + fark satırları)`). SEBO'da kayıt yeniden değişirse imza değişir, eski açıklama geçmez ve fark yeniden "açıklanmamış" olur.
- Boş açıklama göndermek açıklamayı kaldırır. Metin Türkçe BÜYÜK HARF'e çevrilir (≤ 400 karakter).
- Audit: `module = sebo_izleme`, `action = sebo_fark_aciklama` / `sebo_fark_aciklama_sil`.

### Durum uzlaştırma ("Durumları uzlaştır" düğmesi)

Yalnız açık POST ile çalışır, otomatik değildir:

- SEBO'da silinen eşitlenmiş fiş → `SEBO'da silindi`.
- SEBO'da yeniden görülüp eşit olan fiş → `eşitlendi`.
- Alan farkında durum **değişmez** (fark açıklanır).

Audit: `sebo_uzlastir`.

## 3. Pilot günlük sınırı (Faz 3 ayarı)

SEBO Gönderim › Ayarlar › **Pilot: günlük en çok gönderim** (`sebo_gonderim_ayar.gunluk_sinir`; `0` = sınırsız, en çok 1000). Gün içinde kuyruğa alınan ve geri alınmamış gönderim sayısı sınıra ulaşınca "SEBO'ya gönder" reddedilir. Geri alınan (iptal) gönderim sınırdan düşer. Bu bir anahtar/değer satırıdır, şema değişikliği gerektirmez.

"Seçilen kullanıcılar" ölçütü Faz 3'teki yetkiyle sağlanır: "SEBO'ya gönder" yalnız Roller'de `ui.sebo.gonder` kutusu işaretlenen kullanıcılarda çalışır.

## 4. Yetkiler

| Yetki | Anahtar | Varsayılan |
|---|---|---|
| Sayfayı gör (göstergeler + rapor) | `muhasebe.sebo_izleme.read` | kapalı (yalnız yönetici) |
| Farkı açıkla + durumları uzlaştır | `muhasebe.sebo_izleme.edit` | kapalı |

Ekle ve Sil yetkisi yoktur. Kapılar tek yerdedir: `sebo_izleme_can()` ve `sebo_izleme_yaz_can()` (`config/sebo_izleme_core.php`). Tek yazma ucu `sebo_izleme_kaydet.php` (POST + CSRF). Yetkiler kurulum tohumuna girmez ve eski izinlerden türetilmez.

## 5. Kabul testi akışı (sahip)

1. migrate.php › **SEBO Köprüsü** kartı → "✓ Faz 4 fark açıklama tablosu var".
2. Faz 3 test günü listesini bitirin (`docs/SEBO_FAZ3_GONDERIM.md` §7).
3. Canlıya açarken pilot sınırını küçük tutun (ör. günde 5) ve "SEBO'ya gönder" kutusunu yalnız pilot kullanıcılara verin.
4. Her gün SEBO İzleme'ye bakın:
   - Kabul ölçütü,
   - açık sorunlar,
   - fark raporu (her fark SEBO'da kontrol edilip açıklanır).
5. Belirlenen dönem (ör. 2 hafta) boyunca kabul ölçütü ✓ kalırsa Palet Fişleri pilotu kabul edilir. Ancak bundan sonra sıradaki modül (Mal Kabul / Kantar) için Faz 0 döngüsü başlar; o da ayrı GO ister.

## 6. Test

```
php scripts/sebo_izleme_smoke.php    # şema, pilot sınırı, fark raporu (7 tür; gerçek ayna alımıyla),
                                     # açıklama (imza), uzlaştırma, sorunlar, göstergeler, kabul ölçütü, yetki kapıları, statik
php scripts/sebo_gonderim_smoke.php  # Faz 3 (gunluk_sinir ayarı dahil)
php scripts/sebo_kopru_smoke.php     # 11 tablo + statik değişmezler
```
