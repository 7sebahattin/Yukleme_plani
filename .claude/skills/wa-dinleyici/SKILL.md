---
name: wa-dinleyici
description: WhatsApp Otomatik Dinleyici (v677 Faz 1; whatsapp_dinleyici.php, api_whatsapp_dinleyici.php, config/wa_dinleyici_core.php, assets/wa_dinleyici.css, tools/wa_dinleyici/ Node + whatsapp-web.js): şirket sunucusunda seçilen WhatsApp gruplarını dinleyip beyan mesajlarını AI ile ayrıştırır ve WhatsApp Veri Çek inceleme kuyruğuna düşürür. Bu dosyalara, wa_dinleyici_* tablolarına ya da Chrome Bridge (cw_bridge_*) mesaj işleme akışına dokunurken kullan.
---

# WhatsApp Otomatik Dinleyici (v677, Faz 1 = yalnız kayıt)

Akış: `tools/wa_dinleyici/dinleyici.js` (whatsapp-web.js, şirket sunucusunda, bağlı cihaz) → imzalı HTTPS → `api_whatsapp_dinleyici.php`
→ `wa_dinleyici_istek()` → seçili grup + beyan adayı ise `cw_bridge_process_message()` (Chrome eklentisinin AYNI hattı) →
`cw_bridge_messages` "inceleme bekliyor" → insan **WhatsApp Veri Çek** (`whatsapp_beyan_aktar.php?incele=ID`) ekranında onaylar.

## Değiştirmeden önce oku
- **Faz 1 sınırı:** dinleyici yolu beyan TASLAĞI AÇMAZ (`cw_bridge_create_beyan_draft` çağrısı yok) ve HKS'e hiçbir şey göndermez. Faz 2 (otomatik taslak) ayrı GO ister; `wa_dinleyici_smoke` C bölümü bunu sabitler.
- **Dinleyici WhatsApp'a HİÇBİR ŞEY GÖNDERMEZ** (mesaj, yanıt, tepki, okundu, durum yok — numaranın engellenme riskini en düşükte tutar). `dinleyici.js` + `lib/` içinde gönderen çağrı (`sendMessage/sendSeen/reply/react/…`) YASAK; `wa_dinleyici_js_smoke.js` denetler.
- **KVKK:** seçilmemiş grup ve kişisel sohbet siteye hiç gönderilmez (dinleyicide düşer; site ayrıca `@g.us` dışını 422 ile reddeder). Durdurulmuşken / kapalı grupta gelen mesaj HİÇ saklanmaz. Aday olmayan mesaj `wa_dinleyici_mesajlar`'a METİNSİZ yazılır (metin/gönderen kolonu YOK) ve 30 günde nabızla silinir. Medya indirilmez, yalnız açıklama metni gider.
- **İmza:** `HMAC-SHA256(anahtar, "wa-dinleyici-v1\n{zaman}\n{sayac}\n" + sha256(govde))`, başlıklar `X-WA-Zaman/Sayac/Imza`, 300 sn pencere, sayaç kesin artmalı (atomik `UPDATE … WHERE son_sayac < ?`; 409). Anahtar = `WA_DINLEYICI_ANAHTAR` sabiti (≥32) ya da `HMAC(HKS_CRED_KEY, 'wa_dinleyici_anahtar_v1|'.tuz)`; DB'de yalnız tuz. Anahtar yalnız üretildiği yanıtta bir kez gösterilir. JS tarafı `lib/imza.js` birebir aynı (testte PHP ile karşılaştırılır). Dinleyicinin istekleri TEK sırada gider (`lib/site.js` zinciri) — paralel istek sayaç yarışı (409) doğurur.
- **Aday tespiti** `wa_dinleyici_aday_puan()` = eklentideki `scoreBeyanCandidate` aynası; grupta **tetik sözcüğü** doluysa yalnız onu içeren mesaj aday (TR harf duyarsız). Aday değilse AI ÇAĞRILMAZ (maliyet).
- **Harf katlama:** aday/tetik karşılaştırmasında İ/I/ı → i (`wa_dinleyici_kucuk`): Türkçe klavyesiz "YENI BEYAN", "PARTI" tanınır; tetik "ACİL BEYAN" ↔ "ACIL BEYAN" eşleşir. Ayrımı geri getirme.
- **Kaybolmama:** mesajların düşeceği kullanıcı seçilmemişse beyan adayı İŞLENMEZ ve SAKLANMAZ, uç 503 `bekle` döner → dinleyici kuyrukta tutar (kullanıcı seçilince gider). `isleniyor`'da 5 dk'dan (`WA_DINLEYICI_ISLENIYOR_SN`) uzun kalan kayıt takılı sayılır, yeniden gelince işlenir. Dinleyici kopunca `telafiYapildi` sıfırlanır → yeniden bağlanınca son 24 saat telafi edilir.
- **Mükerrer:** `cw_bridge_find_duplicate` (sohbet adı + metin özeti) — eklentiyle aktarılan mesaj dinleyiciden gelince de mükerrer olur. Aynı WhatsApp mesaj kimliği ikinci kez gelirse "zaten"; `hata` durumu en çok 3 kez yeniden işlenir, sonra yalnız panelden "Yeniden dene".
- **Düzenleme/silme:** işlenmiş mesaj düzenlenince/silinince yalnız `duzenlendi`/`silindi` işaretlenir (AI yok, taslağa dokunulmaz); aday olmayan mesaj beyana düzenlenirse işlenir.
- **whatsapp-web.js kırılganlığı:** sürüm `package.json`'da SABİT (1.34.8; 1.34.7 2026-12'de canlıda `getChats()` → "r" hatası verdi, 1.34.8 `$1` kimliklerini düzeltir). Grup listesi `getChats()` atarsa `sayfadanGruplar()` (dinleyici.js) WhatsApp Web'in `WAWebCollections.Chat` deposunu okur, kimliği `id.user + '@g.us'` ile kurar — bu yedeği SİLME. `ayar.json` site/anahtar `trim()` edilir. 2026-07'de mesaj kimliği `id._serialized` → `id.$1` oldu: `lib/mesaj.js` ikisini de dener, yoksa parçalardan kurar. WhatsApp Web güncellemesi bozarsa `ayar.json › waWebSurum` ile sabitlenir (BENIOKU.md). `LocalAuth` her `Client` için YENİ örnek. **Hazır bekçisi (1.0.2):** `authenticated`'dan sonra `hazirBekleSn` (ayar.json, varsayılan 180, 60–1800) içinde `ready` gelmezse istemci kapatılıp yeniden kurulur (`yenidenBaslat(ardisik)`, art arda dolunca geri çekilme uzar; `ready`'de sayaç sıfır); bildirim `hataBildir(…, true)` dakika sınırına takılmaz. 1.34.8'de canlıda "Doğrulandı, yükleniyor"da kalma görüldü — bekçiyi SİLME. Kopmada geri çekilerek yeniden başlar; panel 10 dk nabız almazsa "Kopuk" gösterir. Chrome eklentisi yedek yol olarak kalır.
- **Yetki (varsayılan kapalı):** Roller › Operasyon › "WhatsApp Dinleyici" satırı `wa_dinleyici.read` (Gör) + `wa_dinleyici.edit` (grup seç/tetik/başlat-durdur/yeniden dene). Tek kapı `wa_dinleyici_can()` (config/role_permission_matrix.php) — sayfa, menü (`nav_menu_modeli`) ve yazmalar aynı. Anahtar üretme + "mesajlar kime düşer" kullanıcı seçimi YALNIZ yönetici (`wa_dinleyici_yonet_can`). Tohum/türetme YOK. "İncele" bağlantısı yalnız yönetici ya da servis kullanıcısına çizilir (inceleme ekranı kullanıcı kapsamlıdır).
- **Şema** yalnız migrate.php › "WhatsApp Dinleyici" kartı (`wa_dinleyici_migrate`: `wa_dinleyici_ayar` · `_gruplar` · `_mesajlar`; dinleyici DURDURULMUŞ başlar). Sayfa/uç ALTER/CREATE atmaz. Yeni grup `aktif=0` gelir.
- **SW:** sayfa ve uç `sw.js`'de açıkça önbellek dışı.
- Tetik sözcüğü `tr_buyuk` ile yazılır (BÜYÜK HARF kuralı).

## Test
- `php scripts/wa_dinleyici_smoke.php` (A çekirdek+imzalı uç, B gerçek sayfa `_wa_dinleyici_sayfa_smoke.php` alt süreçte, C statik; `--sadece-a`; `CARI_E2E_DB=` ile B verisi kalıcı → `tasarim_render.php`)
- `node scripts/wa_dinleyici_js_smoke.js` (lib birim + `dinleyici.js main()` sahte whatsapp-web.js ile GERÇEK PHP ucuna `_wa_dinleyici_kopru.php` üzerinden uçtan uca; whatsapp-web.js kurulu olmasa da çalışır)
- İlgili: `migrate_panel_smoke` (kart sayısı) · `dashboard_sidebar_parity_smoke` (yönetici kart sayısı) · `rol_kapilari_smoke` · `role_permission_matrix_smoke` · `chrome_whatsapp_bridge_smoke`
- Görsel: `CARI_E2E_DB=/tmp/w.sqlite php scripts/tasarim_render.php /tmp/w whatsapp_dinleyici.php '{}'` → `node scripts/_tasarim_kontrol.js /tmp/w/*.html`
