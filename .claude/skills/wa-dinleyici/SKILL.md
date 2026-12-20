---
name: wa-dinleyici
description: WhatsApp Otomatik Dinleyici (v677 Faz 1; v683 tek sayfa WhatsApp Beyan = whatsapp_beyan_aktar.php + config/whatsapp_beyan_ui.php, api_whatsapp_dinleyici.php, config/wa_dinleyici_core.php, assets/wa_dinleyici.css, tools/wa_dinleyici/ Node + whatsapp-web.js, SEBO Köprü programının 4 · WhatsApp sekmesi): şirket sunucusunda seçilen WhatsApp gruplarını dinleyip beyan mesajlarını AI ile ayrıştırır ve WhatsApp Beyan › Mesajlar inceleme kuyruğuna düşürür. Bu dosyalara, wa_dinleyici_* tablolarına ya da Chrome Bridge (cw_bridge_*) mesaj işleme akışına dokunurken kullan.
---

# WhatsApp Otomatik Dinleyici (v677, Faz 1 = yalnız kayıt)

Akış: `tools/wa_dinleyici/dinleyici.js` (whatsapp-web.js, şirket sunucusunda, bağlı cihaz) → imzalı HTTPS → `api_whatsapp_dinleyici.php`
→ `wa_dinleyici_istek()` → seçili grup + beyan adayı ise `cw_bridge_process_message()` →
`cw_bridge_messages` "inceleme bekliyor" → insan **WhatsApp Beyan › Mesajlar** (`whatsapp_beyan_aktar.php?incele=ID`) ekranında onaylar.

## v683 — tek sayfa "WhatsApp Beyan" + Köprü'de çalışan dinleyici
- **Sayfa** `whatsapp_beyan_aktar.php` (eski WhatsApp Veri Çek + WhatsApp Dinleyici birleşti; ekran parçaları `config/whatsapp_beyan_ui.php`, stil `assets/wa_dinleyici.css` `wab-*`).
  Sekmeler: **Mesajlar** (inceleme kuyruğu, durum çipleri, İncele → "Onayla ve taslak aç") · **Dinleyici** (durum/QR, gruplar + tetik, dinleyici kaydı) ·
  **Ayarlar** (yalnız yönetici: anahtar üret, mesajlar kime düşer, yapay zekâ anahtarı, Köprü programı adımları + paket bağlantısı).
  `whatsapp_dinleyici.php` = 302 → `?sekme=dinleyici` (eski yer imleri). Menüde TEK giriş "WhatsApp Beyan".
- **Kapılar (TEK yerde, `config/helpers.php`):** sayfa + menü + ana sayfa kartı `whatsapp_sayfa_can()` = `whatsapp_mesaj_can()` (= `can_beyan('read')`)
  VEYA `wa_dinleyici_can('read')`. POST eşlemesi: `approve_draft` = mesaj + `can_beyan('create')`; `durum/grup/yeniden_dene` = `wa_dinleyici_can('edit')`;
  `kullanici/anahtar_uret/ai_ayar` = `wa_dinleyici_yonet_can()`. İzinsiz sekme istenirse ilk izinli sekmeye düşer; `?incele` Mesajlar'ı zorlar.
- **Chrome eklentisi ve eski Evolution "WhatsApp Senkron" KALDIRILDI** (skill `whatsapp-modulu`); eklenti yedek yolu artık YOK.
- **Köprü (Windows):** `tools/sebo_kopru/kopru_arayuz.ps1` "4 · WhatsApp" sekmesi taşınabilir Node.js'i nodejs.org'dan indirir (LTS, SHA256SUMS
  doğrulamalı) → `%LOCALAPPDATA%\SeboKopru\node`; dinleyiciyi `…\wa`'ya kopyalar (`Wa-Program-Esitle`: `node_modules`/`veri`/`chrome`/`ayar.json`
  korunur, yalnız `lib` yenilenir; bağımlılık değişmediyse npm gerekmez) ve `npm install` + gerekirse `npm exec --no -- puppeteer browsers install chrome`
  (`PUPPETEER_CACHE_DIR=…\wa\chrome`). `node.exe` penceresiz başlar (`Wa-Tanimi`; anahtar DPAPI şifreli `wa_anahtar_k`, ortamla verilir).
  Durdurma `wa.dur` bayrağı; zorla kapatmada yalnız `…\wa\chrome` altındaki Chrome süreçleri öldürülür. `-Arkaplan` (oturum açılışı) ajanı `oto_baslat`,
  dinleyiciyi `wa_oto` ile AYRI başlatır; açılış kısayolu ikisinden biri işaretliyse yazılır. `Kurulum-Esitle` dinleyici betiklerini de günceller.
  Kurulum klasörü `Uygulama\program` güncellemede SİLİNDİĞİ için dinleyici ORAYA kurulmaz. Paket: `sebo_ajan_paket_dosyalari()` `program/wa_dinleyici/…`
  (node_modules/ayar.json/veri girmez).
- **dinleyici.js 1.1.0 kancaları** (Köprü verir, elle çalıştırmada gerekmez): `WA_DINLEYICI_VERI` · `_LOG` (5 MB devir) · `_PID` · `_DUR` (bayrak →
  `client.destroy()` + dosyalar silinir + çıkış 0; açılışta eski bayrak silinir) · `_DURUM` (JSON: istemci, numara, hazır, komut, dinlenen, kuyruk, qr bool —
  mesaj metni/gönderen YOK).


## Değiştirmeden önce oku
- **Faz 1 sınırı:** dinleyici yolu beyan TASLAĞI AÇMAZ (`cw_bridge_create_beyan_draft` çağrısı yok) ve HKS'e hiçbir şey göndermez. Faz 2 (otomatik taslak) ayrı GO ister; `wa_dinleyici_smoke` C bölümü bunu sabitler.
- **Dinleyici WhatsApp'a HİÇBİR ŞEY GÖNDERMEZ** (mesaj, yanıt, tepki, okundu, durum yok — numaranın engellenme riskini en düşükte tutar). `dinleyici.js` + `lib/` içinde gönderen çağrı (`sendMessage/sendSeen/reply/react/…`) YASAK; `wa_dinleyici_js_smoke.js` denetler.
- **KVKK:** seçilmemiş grup ve kişisel sohbet siteye hiç gönderilmez (dinleyicide düşer; site ayrıca `@g.us` dışını 422 ile reddeder). Durdurulmuşken / kapalı grupta gelen mesaj HİÇ saklanmaz. Aday olmayan mesaj `wa_dinleyici_mesajlar`'a METİNSİZ yazılır (metin/gönderen kolonu YOK) ve 30 günde nabızla silinir. Medya indirilmez, yalnız açıklama metni gider (TEK istisna: aşağıdaki resim okuma, açıkken).
- **İmza:** `HMAC-SHA256(anahtar, "wa-dinleyici-v1\n{zaman}\n{sayac}\n" + sha256(govde))`, başlıklar `X-WA-Zaman/Sayac/Imza`, 300 sn pencere, sayaç kesin artmalı (atomik `UPDATE … WHERE son_sayac < ?`; 409). Anahtar = `WA_DINLEYICI_ANAHTAR` sabiti (≥32) ya da `HMAC(HKS_CRED_KEY, 'wa_dinleyici_anahtar_v1|'.tuz)`; DB'de yalnız tuz. Anahtar yalnız üretildiği yanıtta bir kez gösterilir. JS tarafı `lib/imza.js` birebir aynı (testte PHP ile karşılaştırılır). Dinleyicinin istekleri TEK sırada gider (`lib/site.js` zinciri) — paralel istek sayaç yarışı (409) doğurur.
- **Aday tespiti** `wa_dinleyici_aday_puan()` (eski eklentinin `scoreBeyanCandidate` mantığı); grupta **tetik sözcüğü** doluysa yalnız onu içeren mesaj aday (TR harf duyarsız). Aday değilse AI ÇAĞRILMAZ (maliyet).
- **Harf katlama:** aday/tetik karşılaştırmasında İ/I/ı → i (`wa_dinleyici_kucuk`): Türkçe klavyesiz "YENI BEYAN", "PARTI" tanınır; tetik "ACİL BEYAN" ↔ "ACIL BEYAN" eşleşir. Ayrımı geri getirme.
- **Kaybolmama:** mesajların düşeceği kullanıcı seçilmemişse beyan adayı İŞLENMEZ ve SAKLANMAZ, uç 503 `bekle` döner → dinleyici kuyrukta tutar (kullanıcı seçilince gider). `isleniyor`'da 5 dk'dan (`WA_DINLEYICI_ISLENIYOR_SN`) uzun kalan kayıt takılı sayılır, yeniden gelince işlenir. Dinleyici kopunca `telafiYapildi` sıfırlanır → yeniden bağlanınca son 24 saat telafi edilir. Panelde YENİ işaretlenen grup (nabızda/grup bildiriminde `aktifGuncelle` farkı) için yalnız o grubun son 24 saati taranır (`telafi(yeniler)`): işaretleme dinleyiciye ≈1 nabız sonra ulaşır, arada atılan mesaj kaybolmaz. Günlüğe `Mesaj alındı` yalnız grup adıyla yazılır (metin/gönderen YOK).
- **Mükerrer:** `cw_bridge_find_duplicate` (sohbet adı + metin özeti). Aynı WhatsApp mesaj kimliği ikinci kez gelirse "zaten"; `hata` durumu en çok 3 kez yeniden işlenir, sonra yalnız panelden "Yeniden dene".
- **Düzenleme/silme:** işlenmiş mesaj düzenlenince/silinince yalnız `duzenlendi`/`silindi` işaretlenir (AI yok, taslağa dokunulmaz); aday olmayan mesaj beyana düzenlenirse işlenir.
- **whatsapp-web.js kırılganlığı:** sürüm `package.json`'da SABİT (1.34.8; 1.34.7 2026-12'de canlıda `getChats()` → "r" hatası verdi, 1.34.8 `$1` kimliklerini düzeltir). Grup listesi `getChats()` atarsa `sayfadanGruplar()` (dinleyici.js) WhatsApp Web'in `WAWebCollections.Chat` deposunu okur, kimliği `id.user + '@g.us'` ile kurar — bu yedeği SİLME. `ayar.json` site/anahtar `trim()` edilir. 2026-07'de mesaj kimliği `id._serialized` → `id.$1` oldu: `lib/mesaj.js` ikisini de dener, yoksa parçalardan kurar. WhatsApp Web güncellemesi bozarsa `ayar.json › waWebSurum` ile sabitlenir (BENIOKU.md). `LocalAuth` her `Client` için YENİ örnek. **Hazır bekçisi (1.0.2):** `authenticated`'dan sonra `hazirBekleSn` (ayar.json, varsayılan 180, 60–1800) içinde `ready` gelmezse istemci kapatılıp yeniden kurulur (`yenidenBaslat(ardisik)`, art arda dolunca geri çekilme uzar; `ready`'de sayaç sıfır); bildirim `hataBildir(…, true)` dakika sınırına takılmaz. 1.34.8'de canlıda "Doğrulandı, yükleniyor"da kalma görüldü — bekçiyi SİLME. Kopmada geri çekilerek yeniden başlar; panel 10 dk nabız almazsa "Kopuk" gösterir.
- **Yetki (varsayılan kapalı):** Roller › Operasyon › "WhatsApp Dinleyici" satırı `wa_dinleyici.read` (Gör) + `wa_dinleyici.edit` (grup seç/tetik/başlat-durdur/yeniden dene). Tek kapı `wa_dinleyici_can()` (config/role_permission_matrix.php) — Dinleyici sekmesi ve yazmaları; sayfa/menü `whatsapp_sayfa_can()` üzerinden. Anahtar üretme + "mesajlar kime düşer" kullanıcı seçimi YALNIZ yönetici (`wa_dinleyici_yonet_can`). Tohum/türetme YOK. "İncele" bağlantısı yalnız yönetici ya da servis kullanıcısına çizilir (inceleme ekranı kullanıcı kapsamlıdır).
- **Şema** yalnız migrate.php › "WhatsApp Dinleyici" kartı (`wa_dinleyici_migrate`: `wa_dinleyici_ayar` · `_gruplar` · `_mesajlar`; dinleyici DURDURULMUŞ başlar). Sayfa/uç ALTER/CREATE atmaz. Yeni grup `aktif=0` gelir.
- **Resim okuma (v686, dinleyici 1.2.0) — VARSAYILAN KAPALI:** yalnız yönetici açar (Ayarlar › "Resimden araç bilgisi", `op=resim_ayar`,
  audit `resim_okuma`); açmak için Gemini anahtarı (birincil ya da yedek) şart (`wa_dinleyici_resim_acik` nabızla dinleyiciye `resim`
  bayrağı döner). Kolon `wa_dinleyici_ayar.resim_okuma` yalnız migrate.php › "WhatsApp Dinleyici" kartı. Dinleyici yalnız bayrak açıkken
  dinlenen gruptaki `image` mesajını kuyruğa KİMLİKLE alır (bayt kuyruğa/diske YAZILMAZ); gönderim anında `getMessageById` +
  `downloadMedia` (yalnız okuma; kaynakta TEK yer `resimHazirla`) → `islem: resim` (≤3 MB, jpeg/png/webp; site sihirli baytlardan türü
  doğrular, gövde sınırı 4,5 MB, diğer işlemler 256 KB). Okunamayan/yanlış türdeki resim atlanır (`resim_atlandi`, sıra tıkanmaz).
  Site Gemini ile çekici/dorse/şoför/telefonu okur (`wa_dinleyici_resim_alanlari` doğrular), AYNI sohbet+kullanıcıdaki son 12 saatlik
  ayrıştırılmış ve beyana dönüşmemiş mesaja ekler (açıklamadaki parti no öncelikli): boş alan dolar + "emin değil", farklı alan mesajdaki
  KORUNUR + çatışma notu. Hedef yoksa `resim_bekliyor` satırı açılır, sonraki beyan mesajı gelince birleşir (`resim_birlesti`).
  Günlük sınır `WA_DINLEYICI_RESIM_GUNLUK` (200) → `resim_sinir`. **Resim saklanmaz** (sahip kararı 2026-12-20). Beyan mesajı gelmeyen `resim_bekliyor` kaydı (okunan şoför adı/telefon/plakalar) `WA_DINLEYICI_RESIM_SAKLA_GUN` (7) gün sonra nabızla SİLİNİR (`wa_dinleyici_resim_temizle`; dinleyici kaydının `bridge_message_id`'si boşalır).
- **Çok ürünlü beyan (v690, sahip bildirimi "tek beyan 3 farklı ürün"):** yapay zekâ/kalıp ≥2 ürün bulursa (`ai_result_json.items`) inceleme kartı (`wab_inceleme_karti`) üst düzey ürün alanlarını (`WAB_KALEM_UST_ALANLAR`: ad/çeşit/HKS ürün/palet/kasa/kasa cinsi/brüt/net) ÇİZMEZ; yerine düzenlenebilir ürün kartları basar (`wab_kalem_bolumu`: `k[N][alan]` + kalem başına HKS Ürün seçimi, ＋ Ürün ekle / Kaldır, canlı toplam şeridi) ve gizli `kalemli=1` gönderir. Birleştirilmiş özet ad ("A + B + C") ekranda ÜRÜN ADI olarak gösterilmez. Onayda `beyan_kalem_ek_oku($_POST['k'])` → `cw_bridge_create_beyan_draft(..., $kalemler)` (doğrulama + kalem kaydı orada; kalem tablosu yoksa 409, ekranda kırmızı uyarı "migrate.php › Beyan Kalemleri"; hepsi boşsa "En az bir ürün kalemi girilmelidir."). Başarısız onayda düzenlenen kalemler korunur. Tek ürünlü mesaj eskisi gibi. Migration yok. Test: `_wa_dinleyici_sayfa_smoke.php` v690 bloğu (4 kalemli örnek).
- **SW:** sayfa ve uç `sw.js`'de açıkça önbellek dışı.
- Tetik sözcüğü `tr_buyuk` ile yazılır (BÜYÜK HARF kuralı).

## Test
- `php scripts/wa_dinleyici_smoke.php` (A çekirdek+imzalı uç, B gerçek birleşik sayfa `_wa_dinleyici_sayfa_smoke.php` alt süreçte, C statik; `--sadece-a`; `CARI_E2E_DB=` ile B verisi kalıcı → `tasarim_render.php`)
- `node scripts/wa_dinleyici_js_smoke.js` (lib birim + `dinleyici.js main()` sahte whatsapp-web.js ile GERÇEK PHP ucuna `_wa_dinleyici_kopru.php` üzerinden uçtan uca; whatsapp-web.js kurulu olmasa da çalışır)
- `php scripts/wa_beyan_kalip_smoke.php` (v686 kalıp/yedek/resim isteği; dinleyici smoke'u 12. bölüm = resim ucu)
- İlgili: `migrate_panel_smoke` (kart sayısı) · `dashboard_sidebar_parity_smoke` (yönetici kart sayısı) · `rol_kapilari_smoke` · `role_permission_matrix_smoke` · `chrome_whatsapp_bridge_smoke`
- Köprü: `SEBO_PWSH=/yol/pwsh php scripts/sebo_kopru_arayuz_smoke.php` (Wa-* yardımcıları dinamik; pwsh yoksa statik kısım) · `php scripts/sebo_kopru_smoke.php` (paket dosya sayısı)
- Görsel: `CARI_E2E_DB=/tmp/w.sqlite php scripts/_wa_dinleyici_sayfa_smoke.php` → `php scripts/tasarim_render.php /tmp/w whatsapp_beyan_aktar.php '{}' whatsapp_beyan_aktar.php '{"sekme":"dinleyici"}' whatsapp_beyan_aktar.php '{"sekme":"ayarlar"}'` → `node scripts/_tasarim_kontrol.js /tmp/w/*.html`
