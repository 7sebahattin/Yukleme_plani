# SEBO Fatura Hazırlama (adım 3, v656)

SEBO araç yüklemesinden **yerel** ihracat faturası + maliyet taslağı hazırlar. Miktarlar ve maliyet SEBO'nun kendi kurallarıyla dolar
(çözümleme: `docs/SEBO_MALIYET_COZUMLEME.md`). **SEBO'ya hiçbir şey yazmaz**; fatura/maliyet gönderimi adım 4'tür (ayrı GO, anahtar kapalı).
Eski Maliyet modülüne (`maliyet*.php`) dokunulmaz — bu sayfa SEBO yapısına göre baştan tasarlandı.

> **v711:** ekran artık **Operasyon › İhracat ve Maliyet** (`ihracat_maliyet.php`, çekirdek `config/ihracat_maliyet_core.php`).
> `sebo_fatura_hazirla.php` ve `sebo_ihracat_faturalari.php` 302 ile oraya yönlenir (`?id=N` → `?taslak=N`, `?sekme=yuklemeler` aynı, `?ref=N` aynı).
> Yeni: SEBO'daki faturada **Düzenle** → yerel düzeltme taslağı (`sebo_ref` dolu; yüklemeden yeniden hesaplanmaz), E · Özel maliyet grubu,
> taslakta satır başına kg maliyeti, K/Z KDV dahil. Kaydet ucu ve tablolar aynı. Test: `scripts/ihracat_maliyet_smoke.php`.

## Dosyalar

| Dosya | Görev |
|---|---|
| `sebo_fatura_hazirla.php` | GET: Taslaklar · Faturası kesilmemiş yüklemeler (`?sekme=yuklemeler&bas=`) · editör (`?id=`) |
| `sebo_fatura_hazirla_kaydet.php` | TEK yazma ucu (POST + CSRF): `olustur` (create) · `kaydet` / `yenile` / `fiyat_oner` (edit) · `sil` (delete) |
| `config/sebo_fatura_hazirla_core.php` | Saf kurallar + okumalar + yalnız 3 taslak tablosuna yazma |
| `assets/sebo_fatura_hazirla.js` | Canlı hesap (sunucu kuralının aynası; kaydedilen değeri sunucu yeniden hesaplar) |
| `scripts/sebo_fatura_hazirla_smoke.php` | Test (SQLite, Firebird gerekmez) |

Tablolar (yalnız `migrate.php` › "SEBO Köprüsü" kartı, `sebo_hazirlik_tablolar()`): `sebo_fatura_taslaklari` (`yukleme_ref` UNIQUE; v745'ten beri bir taslakta birden çok yükleme olabilir, bağlar `sebo_fatura_taslak_yuklemeleri`nde) ·
`sebo_fatura_taslak_satirlari` · `sebo_fatura_taslak_maliyetleri`. Ayna tablolarına ve gönderim kuyruğuna yazılmaz (test bunu statik olarak denetler).

## Kurallar (gerçek SEBO kopyasında doğrulandı, 468 fatura)

- **Satırlar** = yükleme detayının (ürün, ambalaj) grubu; sıra ürün REF → ambalaj REF (468/468). Adet/daralı/dara/safi toplanır.
- **Satır Palet** = yüklemenin TOPLAM palet sayısı (SEBO her satıra bunu yazar; 468/468).
- **Net** = Safi − Fire (fire elle). **Tutar** = Net × Fiyat; tutar elle yazılırsa Fiyat = Tutar ÷ Net (4 hane). Başlık tutarı = satır tutarları toplamı.
- **Maliyet** (TL): A ürün = ürün safi · B ambalaj = adet × AMBALAJSTOK reçetesi · C palet = her yükleme satırı 1 palet × PALETSTOK reçetesi ·
  D ortak = pasif olmayan her ortak tanım (miktar yeri 3 → toplam safi, diğer → 1). A 326/326 · B 323/326 · C 324/326 · D: 09.11.2026 sonrası tamamı
  (öncesi SEBO'daki tanım geçmişi farkı). Tutar = Miktar × Fiyat; A/B/C miktarı değişmez, D miktarı elle değişebilir.
- **Kg başı maliyet** (SEBO `MALIYET_FIYAT`, 319/326): (A(ürün) ÷ ürün safi + (B(ürün, satırın ambalajı) + C(ürünün TÜMÜ)) ÷ satır safi + D ÷ toplam safi) ÷ kur.
  SEBO ürünün C'sini her satırına ayrı ayrı ekliyor; aynısı yapılır.
- **Maliyet fiyatı önerisi**: SEBO'nun hesapladığı güncel fiyat (`sebo_maliyet_fiyatlari`, maliyet referansı 1–4, > 0; D'de miktar yeri 3 ise ÷ toplam safi)
  → yoksa kutu BOŞ kalır ("fiyat eksik" uyarısı; v741). Aynı (grup, kart) için son SEBO faturasındaki fiyat satırda "son …" düğmesiyle yazılır.
- **Satış fiyatı önerisi**: aynı cari + döviz + ürün (ambalaj önce) için son SEBO faturasındaki fiyat; yoksa boş.
- Kur yüklemeden gelir, değiştirilebilir; kur yoksa satış TL / kâr gösterilmez.

## Akış

1. Yüklemeler sekmesi: SEBO'da faturası kesilmemiş (ne `ftr_ref` ne fatura satır bağı), iptal/silinmiş olmayan yüklemeler → **Taslak hazırla**.
   Maliyet tanımları aynası (köprü 1.7.0) gelmeden taslak hazırlanamaz.
2. Editör: fire, satış fiyatı/tutarı, maliyet fiyatı/tutarı (D'de miktar) → **Kaydet**. Değişen fiyat kaynağı "elle" olur. Satır kimlikleri kayıtta korunur;
   yeniden hesaplamadan önce açılmış eski form reddedilir (sessizce yok sayılmaz). Doğrulama hatasında yazılanlar formu bir kez yeniden doldurur.
3. Yükleme SEBO'da değişirse uyarı → **Yüklemeden yeniden hesapla** (fire + elle fiyatlar anahtar eşleşmesiyle korunur).
   **Maliyet fiyatlarını yeniden öner**: tüm maliyet fiyatları hesaplanana döner, hesaplananı olmayan boş kalır (satış fiyatı ve fire korunur).
4. SEBO'da fatura kesilince editörde karşılaştırma kartı: satış tutarı ve A/B/C/D grup toplamları taslak ↔ SEBO.

## Yetki (varsayılan KAPALI; yönetici her zaman)

`muhasebe.sebo_fatura_hazirla.read` (sayfa) + `.create` (taslak hazırla) · `.edit` (kaydet / yeniden hesapla / fiyat öner) · `.delete`.
Tohumda yok, hiçbir eski izinden türetilmez; menü SEBO grubunda İhracat Faturaları'nın ardından. Test: ilgisiz izinli rol kapalı · yalnız Gör = salt okunur.
