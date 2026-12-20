---
name: whatsapp-modulu
description: WhatsApp ortak altyapısı (v681): eski Evolution "WhatsApp Senkron" (whatsapp_yonetim.php, api_whatsapp_webhook.php, whatsapp-service/, WhatsAppService.php) ve Chrome eklentisi KALDIRILDI (410 tombstone); kalan config/whatsapp_config.php (AI sağlayıcı/anahtar), config/whatsapp_core.php (ayar tablosu + yapay zekâ anahtarı), config/AIParserService.php ve migrate.php › WhatsApp kartı. Bu dosyalara, yapay zekâ anahtarı ayarına ya da kaldırılan WhatsApp sayfalarına dokunurken kullan.
---

# WhatsApp ortak altyapısı (v582 → v681)

**v681 (sahip kararı):** eski WhatsApp Yükleme Planı / Evolution "WhatsApp Senkron" ve Chrome eklentisi KALDIRILDI.
WhatsApp'tan beyan almanın TEK yolu artık **WhatsApp Dinleyici** (skill `wa-dinleyici`) ve TEK sayfa **WhatsApp Beyan**
(`whatsapp_beyan_aktar.php`: Mesajlar · Dinleyici · Ayarlar sekmeleri).

## Değiştirmeden önce oku
- **Tombstone (410, ≤15 satır, require/DB yok — `rol_kapilari_smoke` `$TOMBSTONES`):** `whatsapp_yonetim.php`, `api_whatsapp_webhook.php`,
  `api_chrome_whatsapp.php`. Dosyaları SİLME (deploy dosya silmez), hiçbir sayfadan bağlantı VERME, geri getirme.
- **Silindi:** `chrome-extension/`, `whatsapp-service/` (Docker/Evolution), `config/WhatsAppService.php`, `assets/whatsapp.{js,css}`,
  `docs/sql/whatsapp_migration.sql`, `scripts/whatsapp_smoke.php`, eklenti testleri. Eski tablolar (`whatsapp_mesaj_loglari`,
  `cw_bridge_pairings/tokens` …) VERİTABANINDA DURUR; DROP yalnız ayrı, açık GO ile.
- **Kalan:** `config/whatsapp_config.php` = yalnız `AI_PROVIDER` / `AI_API_KEY` / `AI_MODEL` (+ `wa_etkin_model`); `config/local.php`
  `AI_API_KEY` tanımlı değilse yüklenir. `config/whatsapp_core.php` = `whatsapp_ayarlar` tablosu (migrate.php › "WhatsApp — Ayar Tablosu &
  Yapay Zekâ Anahtarı" kartı, `whatsapp_migrate`) + `wa_ai_ayar_oku()` / `wa_ai_ayar_kaydet()`.
- **Yapay zekâ anahtarı** WhatsApp Beyan › Ayarlar › "Yapay zekâ" kartından (yalnız yönetici, `op=ai_ayar`, CSRF) girilir: groq/gemini,
  anahtar `/^[\x21-\x7E]{20,255}$/`, boş = eskisi kalır, "sil" kutusu. Audit `whatsapp_ai` yalnız `anahtar_degisti`/`anahtar_silindi`
  (DEĞER YAZILMAZ). Ekranda anahtar asla gösterilmez (`anahtar_var`, `kaynak: panel|sunucu|yok`). Alan `data-buyuk-harf="hayir"`.
- `config/chrome_whatsapp_bridge.php` yalnız mesaj işleme hattıdır (`cw_bridge_process_message`, mükerrer, AI çözümleme, taslak) —
  eşleştirme/jeton/CORS/zip kodu kaldırıldı; `ensure_schema` eski pairings/tokens tablolarını yine kurar (şema dokunulmaz).
- `AIParserService::sanitize()` mesajda GEÇMEYEN plaka/telefonu düşürür; mesaj metni `<mesaj>` içinde VERİ olarak verilir (prompt injection).

## Test
`php scripts/chrome_whatsapp_bridge_smoke.php` (işleme hattı + v681 kaldırma değişmezleri) · `php scripts/wa_dinleyici_smoke.php` ·
`php scripts/rol_kapilari_smoke.php` (tombstone'lar) · `php scripts/migrate_panel_smoke.php`.
