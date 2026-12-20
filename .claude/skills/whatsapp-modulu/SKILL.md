---
name: whatsapp-modulu
description: WhatsApp ortak altyapısı (v683): eski Evolution "WhatsApp Senkron" (whatsapp_yonetim.php, api_whatsapp_webhook.php, whatsapp-service/, WhatsAppService.php) ve Chrome eklentisi KALDIRILDI (410 tombstone); kalan config/whatsapp_config.php (AI sağlayıcı/anahtar), config/whatsapp_core.php (ayar tablosu + yapay zekâ anahtarı), config/AIParserService.php ve migrate.php › WhatsApp kartı. Bu dosyalara, yapay zekâ anahtarı ayarına ya da kaldırılan WhatsApp sayfalarına dokunurken kullan.
---

# WhatsApp ortak altyapısı (v582 → v683)

**v683 (sahip kararı):** eski WhatsApp Yükleme Planı / Evolution "WhatsApp Senkron" ve Chrome eklentisi KALDIRILDI.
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

## v686 — kalıp okuma + yedeğe geçiş + resim (sahip isteği, Plan 1/2)
- **Kalıp (kural tabanlı ön okuma) `config/beyan_kalip.php`** (DB yok): sabit bir örnek kalıba DEĞİL, beyan alanlarının etiketlerine +
  eş anlamlılara (`beyan_kalip_es_anlamlilar`) bakar. Biçimler: `ETİKET: değer`, `ETİKET değer`, `değer PARTİ`; aynı satırda ikinci
  `ETİKET:` varsa satır orada bölünür; TEK "N PALET ÜRÜN" bloğu ürün/kasa cinsi/palet/kasa/brüt/net verir (≥2 blok = kalem, üst düzey
  sayı YAZILMAZ); etiketsiz satırda tam iki geçerli plaka = çekici + dorse; metinde tek telefon = şoför telefonu ("0 5XX XXX XX XX").
  Kalıp yapay zekâya ipucu olarak da verilir (`$baglam['kalip']`).
- **Birleştirme `cw_bridge_kalip_birlestir`:** boş alan kalıpla dolar ve "emin değil"/"eksik"ten çıkar; metin alanında yapay zekâ kazanır;
  sayı/plaka/telefon/kod çatışmasında MESAJ METNİ kazanır + açıklama ("metindeki değer kullanıldı"). Yapay zekâ tek ürünü yalnız
  `items[0]`'a koyduysa üst düzeye taşınır (#30 "KABAK" kaybı). Kayıtta `kalip` + `ai_ham` saklanır (inceleme/teşhis).
- **Yedeğe geçiş:** `cw_bridge_ai_servisleri()` = [birincil, yedek]; yedek = birincilin TERSİ (`wa_yedek_saglayici`), anahtarı
  `whatsapp_ayarlar.ai_yedek_api_key` (Ayarlar › Yapay zekâ › "Yedek anahtar"; audit yalnız `yedek_degisti`/`yedek_silindi`) ya da
  `AI_YEDEK_API_KEY`. Birincil HERHANGİ bir `AIParserException` verirse yedek denenir; kayıtta `ai_gecis`. İkisi de düşerse hata
  "Birincil (x) ve yedek yapay zekâ hata verdi." önekli. Kolon yalnız migrate.php › WhatsApp kartıyla (`whatsapp_sema_tam`;
  `whatsapp_sema_hazir` BİLEREK eski 4 kolona bakar — yedek kolonu yokken ayarlar yine çalışır).
- **Resim okuma `AIParserService::aracResmiOku()`** yalnız Gemini (inline_data, JSON şeması `aracResmiSemaGemini`; Groq → `config`
  hatası). Talimat Excel tablosu görüntüsünü anlatır (satırlar PLAKA/ŞOFÖR/TELEFON, sütunlar ÇEKİCİ/DORSE). Akış: skill `wa-dinleyici`.

## Test
`php scripts/chrome_whatsapp_bridge_smoke.php` (işleme hattı + v683 kaldırma değişmezleri) · `php scripts/wa_dinleyici_smoke.php` ·
`php scripts/rol_kapilari_smoke.php` (tombstone'lar) · `php scripts/migrate_panel_smoke.php` · `php scripts/wa_beyan_kalip_smoke.php`
(v686 kalıp + birleştirme + yedeğe geçiş + yedek anahtar + resim isteği).
