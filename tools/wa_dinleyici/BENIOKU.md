# Asya WhatsApp Dinleyici (Faz 1 · 1.2.0)

Şirket sunucusunda sürekli çalışan küçük bir program. Şirket numarasına WhatsApp'ta **bağlı cihaz** olarak bağlanır.
Panelde seçtiğiniz gruplardaki mesajları siteye (`api_whatsapp_dinleyici.php`) iletir. Site beyan adayı mesajları
yapay zekâ ile ayrıştırır ve **WhatsApp Beyan › Mesajlar** listesine "inceleme bekliyor" olarak düşürür.

**Faz 1 = yalnız kayıt.** Beyan taslağı açılmaz, HKS'ye hiçbir şey gitmez. Onayı insan verir.

## Güvenlik kuralları

- Program **hiç mesaj göndermez**: yanıt, tepki ve okundu işareti de yok. Numaranın engellenme riskini en düşükte tutan kullanım budur.
  Yine de whatsapp-web.js resmî olmayan bir yoldur; WhatsApp numarayı engelleyebilir. Bu yüzden **ayrı bir şirket numarası** kullanın.
- Kişisel sohbetler ve seçilmemiş gruplar siteye **hiç gönderilmez**; program bunları kendi tarafında düşürür.
- Resimler varsayılan olarak **okunmaz**. Yönetici panelden "Resimden araç bilgisi"ni açarsa (1.2.0) dinlenen gruptaki resim yalnız
  okunup siteye gönderilir; resim diske ve kuyruğa yazılmaz, sitede de saklanmaz.
- Bağlantı yalnız sunucudan siteye gider. Şirket sunucusunda gelen port açmaya gerek yok.
- Her istek paylaşılan anahtarla imzalanır (HMAC + zaman + artan sayaç). Anahtarı yalnız panel üretir ve yalnız bir kez gösterir.

## Windows sunucuda kurulum (önerilen: SEBO Köprü programı, v683)

Dinleyici SEBO Köprü programının **4 · WhatsApp** sekmesinden kurulur ve penceresiz çalışır; PowerShell penceresi açık tutmak gerekmez.
SEBO ajanından bağımsızdır (biri durmadan diğeri çalışır). Yönetici hakkı gerekmez.

1. **Sitede (yönetici):** `migrate.php` › **WhatsApp Dinleyici** kartı (bir kez). Sonra **WhatsApp Beyan › Ayarlar** › **Anahtar üret**
   (yalnız bir kez gösterilir) ve **Köprü paketini indir**.
2. **Sunucuda:** paketi açıp **SeboKopru** dosyasına çift tıklayın (kurulu programı günceller). Elle başlattığınız eski dinleyici
   penceresi açıksa kapatın: aynı anda iki dinleyici çalışmamalı.
3. Köprü › **4 · WhatsApp** › **Kur / güncelle**: Node.js (nodejs.org, SHA-256 doğrulamalı), whatsapp-web.js ve Chrome indirilir (≈ 150 MB).
4. **Dinleyici anahtarı** kutusuna anahtarı yapıştırıp **Kaydet**, sonra **Başlat**. Bilgisayar açılınca kendiliğinden başlaması için
   "Windows açılınca dinleyiciyi arka planda başlat" kutusunu işaretleyin.
5. Sitede **WhatsApp Beyan › Dinleyici** sekmesinde çıkan QR kodunu şirket telefonunda WhatsApp › **Bağlı cihazlar** › **Cihaz bağla** ile okutun.
   Gruplar listesinden dinlenecek grupları seçip **İşlemeyi başlat**'a basın.

Köprü dosyaları `%LOCALAPPDATA%\SeboKopru` altında tutar: `node\` (Node.js), `wa\` (dinleyici, `node_modules`, oturum `wa\veri`,
Chrome `wa\chrome`), `wa.log` (günlük), `wa_kurulum.log`, `wa.pid`, `wa_durum.json`. Anahtar Windows DPAPI ile şifreli saklanır,
dinleyiciye ortam değişkeniyle verilir (`ayar.json`'a yazılmaz). Köprü güncellenince yeni dinleyici betikleri kendiliğinden kopyalanır;
yalnız whatsapp-web.js sürümü değiştiyse "Kur / güncelle" istenir. İsteğe bağlı ayarlar (`waWebSurum`, `hazirBekleSn`) için
`%LOCALAPPDATA%\SeboKopru\wa\ayar.json` oluşturulabilir.

**Sınır:** Windows oturumu kapatılırsa (sign out) dinleyici de kapanır; uzak masaüstü penceresini yalnız kapatmak yeterlidir.

## Elle kurulum (Linux ya da Köprüsüz)

**Gereksinimler:** Node.js **18 veya üstü** (öneri: 20+ LTS) · yaklaşık 500 MB boş RAM · kalıcı disk (`veri/`: oturum + kuyruk) ·
siteye HTTPS çıkışı. Ana telefon en az 14 günde bir internete bağlanmalı; bağlanmazsa WhatsApp bağlı cihaz oturumunu kapatır ve yeni QR gerekir.

1. Bu klasörü (`tools/wa_dinleyici`) sabit bir yere kopyalayın (ör. `/opt/asya/wa_dinleyici`).
2. `ayar.ornek.json` dosyasını `ayar.json` adıyla kopyalayıp doldurun:
   - `site`: WhatsApp Beyan › Ayarlar'daki **Site adresi** · `anahtar`: üretilen anahtar (ya da `WA_DINLEYICI_ANAHTAR` ortam değişkeni)
   - `chromeYolu` / `waWebSurum`: boş bırakın · `hazirBekleSn`: boş = 180 (60–1800)
3. `npm install` (sürüm `package.json`'da **sabit**: whatsapp-web.js 1.34.8). Yeni npm sürümleri tarayıcı indiren betiği onaysız
   çalıştırmazsa: `npx puppeteer browsers install chrome` (Windows PowerShell'de `npm.cmd` / `npx.cmd`).
4. `node dinleyici.js` → QR'ı sitede okutun; oturum `veri/oturum`'da saklanır, sonraki açılışlarda QR istenmez.
5. Sürekli çalıştırma (systemd): `ExecStart=/usr/bin/node /opt/asya/wa_dinleyici/dinleyici.js`, `WorkingDirectory=/opt/asya/wa_dinleyici`,
   `Restart=always`, `Environment=WA_DINLEYICI_ANAHTAR=<anahtar>`. Chromium kütüphaneleri eksikse
   `npx puppeteer browsers install chrome --install-deps`.

**Ortam değişkenleri** (hepsi isteğe bağlı; Köprü bunları kendisi verir): `WA_DINLEYICI_SITE` / `_ANAHTAR` · `_VERI` (oturum + kuyruk klasörü) ·
`_LOG` (günlük dosyası, 5 MB'ta `.1`'e devredilir) · `_PID` (süreç no dosyası) · `_DUR` (bu dosya oluşunca tarayıcı düzgün kapanır, program çıkar) ·
`_DURUM` (durum JSON'u: istemci, numara, hazır, kuyruk — mesaj metni/gönderen YAZILMAZ) · `PUPPETEER_CACHE_DIR` (Chrome klasörü).

## Nasıl çalışır

Panelde bir grubu **Dinle** olarak işaretlediğinizde dinleyici bunu en geç bir nabız (≈1 dk) sonra öğrenir ve o grubun son 24 saatini tarar; arada atılan beyan mesajı kaybolmaz. Gelen her mesaj günlüğe `Mesaj alındı` (yalnız grup adı) olarak yazılır.

- **Nabız (60 sn):** durum, QR ve sürümler siteye bildirilir. Yanıtta **başlat/durdur** komutu ve dinlenecek grup listesi gelir.
  Panel 10 dakika nabız alamazsa "Bağlantı yok" der.
- **Mesaj:** seçili gruptaki her yeni mesaj diske yazılan kuyruğa (`veri/kuyruk.json`) girer ve sırayla gönderilir.
  Site erişilemezse program bekler ve yeniden dener; mesaj kaybolmaz.
- **Kesinti telafisi:** program açılınca ya da dinleyici yeniden başlatılınca her dinlenen grubun son 24 saatteki mesajları yeniden gönderilir.
  Site aynı mesajı ikinci kez işlemez.
- **Resim (1.2.0, panelden açılırsa):** kuyruğa yalnız mesaj kimliği girer; gönderim sırası gelince resim WhatsApp'tan okunur
  (en çok 3 MB, JPEG/PNG/WEBP) ve siteye gider. Site Gemini ile çekici/dorse plakasını, şoför adını ve telefonu okuyup aynı gruptaki
  son beyan mesajına ekler. Okunamayan resim atlanır (günlükte `Resim atlandı`), sıra beklemez.
- **Düzenlenen / silinen mesaj:** sitede yalnız işaretlenir. Faz 1'de beyan kaydına dokunulmaz.

## WhatsApp güncellemesi bozarsa

WhatsApp Web güncellemeleri whatsapp-web.js'i zaman zaman bozar (2026'da en az iki kez oldu). Belirtileri:
panelde "Bağlantı yok", "WhatsApp bağlantısı koptu" ya da mesaj gelmemesi.

1. whatsapp-web.js sürüm notlarına bakın: <https://github.com/wwebjs/whatsapp-web.js/releases>
2. Düzeltilmiş sürüm çıktıysa önce bir test makinesinde deneyin. Sonra `package.json`'daki sürümü değiştirin; yeni Köprü paketiyle güncelleyip 4 · WhatsApp › **Kur / güncelle**'ye basın (elle kurulumda `npm install` + yeniden başlat).
3. Geçici çözüm: `ayar.json` › `waWebSurum` alanına çalıştığı bilinen bir WhatsApp Web sürümü yazın
   (ör. `"2.3000.1023204200"`; liste: <https://github.com/wppconnect-team/wa-version>).

### "Doğrulandı" yazıyor ama "Hazır" gelmiyor

whatsapp-web.js bazen kayıtlı oturumu açar ama yüklemeyi bitirmez (panelde "Doğrulandı, yükleniyor" kalır; 2026-12'de görüldü).
Dinleyici 1.0.2'den beri bunu kendisi çözer: `hazirBekleSn` (varsayılan 180 sn) dolunca günlüğe `Hazır gelmedi, istemci yeniden
başlatılıyor` yazar, panelde son hata olarak gösterir ve istemciyi yeniden kurar; art arda olursa bekleme uzar (en çok 5 dk).
Sürekli tekrarlıyorsa yukarıdaki 2. ve 3. adımları uygulayın (ör. bir önceki kütüphane sürümüne dönmek).

## Dosyalar

| Dosya | Ne |
|---|---|
| `dinleyici.js` | ana program |
| `lib/site.js` · `lib/imza.js` | siteye imzalı istek (tek sırada) |
| `lib/kuyruk.js` · `lib/isci.js` | diske yazılan gönderim kuyruğu, yeniden deneme |
| `lib/mesaj.js` | mesajdan siteye gidecek yükü çıkarır (grup filtresi burada) |
| `ayar.json` | yerel ayar (depoya girmez) |
| `veri/` | WhatsApp oturumu, kuyruk, günlük (depoya girmez) |

Test: `node scripts/wa_dinleyici_js_smoke.js` · site tarafı `php scripts/wa_dinleyici_smoke.php`.
