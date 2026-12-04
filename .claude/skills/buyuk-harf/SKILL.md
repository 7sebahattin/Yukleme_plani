---
name: buyuk-harf
description: Sistem genelinde Türkçe BÜYÜK HARF veri girişi, veritabanı yazma normalizasyonu, İngilizce/ASCII ihracat kuralı, istisna listesi ve sabit (seed) kuralı (v624).
---

# Türkçe BÜYÜK HARF Kuralı (v624 — Sahip Kararı)

**Sisteme girilen HER metin karakteri Türkçe BÜYÜK HARF (`tr-TR`: `i→İ`, `ı→I`, `ş→Ş`, `ğ→Ğ`, `ü→Ü`, `ö→Ö`, `ç→Ç`) ile işlenir ve veritabanına BÜYÜK HARF olarak yazılır.** Bu kural sonradan eklenen tüm sayfalar, modallar, API uçları, Excel/CSV aktarımları, webhook'lar ve sabit/tohum listeleri için **SORMADAN** geçerlidir.

Geçmişte küçük harfle kaydedilmiş eski işlem verileri için otomatik toplu dönüşüm yapılmaz; ancak **tüm sabitler ve sistem tohumları** Türkçe BÜYÜK HARF olur.

---

## 1. İstemci (Frontend) — Varsayılan-Açık (Opt-Out)

- **Tek kaynak:** `assets/app.js` (tüm sayfalarda `render_footer()` ile yüklenir) ve `halkayit/app.html` (bağımsız HKS SPA).
- Tüm `<input type="text|search">` (veya `type` belirtilmemiş `<input>`), `<textarea>` ve `[contenteditable]` alanları — sonradan JS ile oluşturulan modal ve dinamik satırlar dahil — `input`, `paste` ve `compositionend` (Türkçe mobil IME uyumlu) olaylarında otomatik `toLocaleUpperCase('tr-TR')` uygular ve imleç konumunu korur.
- **İngilizce ihracat / ASCII kod alanları** (ör. Stok `ingilizce_ad`, Fatura 3 harfli GİB seri kodu, Incoterm, plaka): `data-buyuk-harf="ascii"` özniteliği kullanılır (`i→I`, `ı→I`, `İ→I`).
- **İstisna (hariç tutulan) alanlar** (`data-buyuk-harf="hayir"` veya ata form/konteynerde `data-buyuk-harf="hayir"`):
  1. `type="password|email|url|hidden|number|date|time|datetime-local|month|week|color|file|checkbox|radio|range|submit|button|reset|tel"`
  2. Giriş kullanıcı adı (`username`, `kullanici_adi`)
  3. E-posta adresleri, URL / webhook / host, SMTP / IMAP / API / e-Logo / HKS servis kimlikleri ve anahtarları
  4. **Mail Merkezi giden e-posta metinleri** (konu ve gövde)
- **`text-transform: uppercase` CSS'i veri girişinde KULLANMA** — hem gerçek değeri büyütmez hem de Türkçe `i→I` bozulmasına yol açar.
- **Düz `.toUpperCase()` KULLANMA** (Türkçe metinlerde `i→I` hatası verir) — daima `.toLocaleUpperCase('tr-TR')` (ASCII için ayrıca `İ/ı → I`).

---

## 2. Sunucu (Backend) & Veritabanı Yazma Katmanı

- **Tek kaynak:** `config/buyuk_harf.php` (`config/helpers.php` tarafından otomatik yüklenir; tüm sayfalar ve API uçları erişir).
- **Yardımcılar:**
  - `tr_buyuk(?string $deger, bool $cokSatir = false): string` — Türkçe `i→İ`, `ı→I` garantili. Tek satırda boşlukları tekler; `$cokSatir = true` iken `<textarea>` satır sonlarını (`\n`) korur.
  - `tr_upper(?string $value): string` — `config/helpers.php` içinde durur (geriye uyum; tek satır Türkçe büyük harf).
  - `tr_buyuk_ascii(?string $deger, bool $cokSatir = false): string` — İngilizce ihracat belgeleri / ASCII kodlar (`i→I`, `ı→I`, `İ→I`).
  - `tr_buyuk_alanlar(array $veri, array $tekSatir = [], array $cokSatir = [], array $ascii = []): array` — `*_kaydet()` çekirdeklerinin başında metin kolonlarını topluca büyütür.
- **Kural:** Yeni bir `*_kaydet.php`, `*_core.php`, `api_*.php`, Excel/CSV içe aktarım veya webhook yazarken DB'ye yazılan her kullanıcı metin kolonu `tr_buyuk()` / `tr_buyuk_alanlar()` (İngilizce ihracat alanıysa `tr_buyuk_ascii()`) üzerinden geçer.
- **ASLA büyütülmemesi gerekenler:** şifre/PIN, e-posta adresi, giriş `username`, URL/host/API/webhook/token/CSRF, base64/dosya yolu, Mail Merkezi giden e-posta metinleri, teknik enum/durum/tip/işlem/yetki/slug anahtarları (`yuklendi`, `aktif`, `musteri`, `records.read` vb.).
- **Ham `mb_strtoupper(..., 'UTF-8')` veya `strtoupper()` Türkçe metinlerde KULLANMA** (`i→I` bozar).

---

## 3. Sabitler ve Sistem Tohumları (Seed)

- Veritabanına tohumlanan veya veri değeri olarak seçilen tüm kullanıcı-görünür sabitler (`*_tanim_tohumu()`, `cari_ek_sistem_tipleri()`, `stok_ambalaj_tohumu()`, `worker_types` adları, `hesap_kategoriler()`, `cikis_nedeni`, `cost_seed_default_template()`, `quick_cost_v2_catalog()`, `muh_tdhp_tohum()`, `FRGI_MENSE_NOTU`, `FRGI_ALICI_ADRES` vb.) **BÜYÜK HARF** yazılır.
- Teknik makine anahtarları (`kod`, `code`, `tur`, `tip`, `durum`, yetki anahtarları, `APP_SURUM`) küçük/orijinal kalır.
- Canlı DB'de önceden tohumlanmış sabitler için tek seferlik idempotent güncelleme yalnız `migrate.php` › **"Sabitleri Büyüt"** kartından (`buyuk_harf_sabit_guncelle()`, açık GO ile) çalıştırılır.

---

## 4. Testler

Değişiklik sonrası mutlaka çalıştır:
- `php scripts/buyuk_harf_core_smoke.php` — `tr_buyuk` / `tr_buyuk_ascii` / `tr_buyuk_alanlar` + tüm sabit/tohum fonksiyonları + canlı sabit güncelleme (SQLite).
- `php scripts/buyuk_harf_static_smoke.php` — tüm yazma çekirdekleri, `app.js` / `halkayit/app.html` global kapı, istisna alanları ve regresyon taraması.
- `node scripts/buyuk_harf_ui_smoke.js` — Playwright ile gerçek tarayıcıda anlık Türkçe BÜYÜK HARF, dinamik modal, textarea, ASCII alan, imleç konumu ve şifre/e-posta/URL/Mail Merkezi istisnaları.
