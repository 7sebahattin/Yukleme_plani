# Asya WhatsApp Dinleyici (Faz 1)

Şirket sunucusunda sürekli çalışan küçük bir program. Şirket numarasına WhatsApp'ta **bağlı cihaz** olarak bağlanır.
Panelde seçtiğiniz gruplardaki mesajları siteye (`api_whatsapp_dinleyici.php`) iletir. Site beyan adayı mesajları
yapay zekâ ile ayrıştırır ve **WhatsApp Veri Çek** listesine "inceleme bekliyor" olarak düşürür.

**Faz 1 = yalnız kayıt.** Beyan taslağı açılmaz, HKS'ye hiçbir şey gitmez. Onayı insan verir.

## Güvenlik kuralları

- Program **hiç mesaj göndermez**: yanıt, tepki ve okundu işareti de yok. Numaranın engellenme riskini en düşükte tutan kullanım budur.
  Yine de whatsapp-web.js resmî olmayan bir yoldur; WhatsApp numarayı engelleyebilir. Bu yüzden **ayrı bir şirket numarası** kullanın.
  Chrome eklentisi yedek olarak kalır.
- Kişisel sohbetler ve seçilmemiş gruplar siteye **hiç gönderilmez**; program bunları kendi tarafında düşürür.
- Bağlantı yalnız sunucudan siteye gider. Şirket sunucusunda gelen port açmaya gerek yok.
- Her istek paylaşılan anahtarla imzalanır (HMAC + zaman + artan sayaç). Anahtarı yalnız panel üretir ve yalnız bir kez gösterir.

## Gereksinimler

- Node.js **18 veya üstü** (öneri: 20 LTS)
- Yaklaşık 500 MB boş RAM; Chromium'u whatsapp-web.js kendisi indirir
- Kalıcı disk: `veri/` klasöründe WhatsApp oturumu ve gönderim kuyruğu tutulur
- Siteye HTTPS çıkışı
- Ana telefon en az 14 günde bir internete bağlanmalı. Bağlanmazsa WhatsApp bağlı cihazların oturumunu kapatır ve yeni QR gerekir.

## Kurulum

1. **Sitede (yönetici):** `migrate.php` › **WhatsApp Dinleyici** kartını çalıştırın. Sonra **WhatsApp Dinleyici** sayfası › **Kurulum** › **Anahtar üret**.
   Anahtarı kopyalayın; yalnız bir kez gösterilir.
2. **Sunucuda:** bu klasörü (`tools/wa_dinleyici`) sabit bir yere kopyalayın, örneğin `C:\asya\wa_dinleyici` ya da `/opt/asya/wa_dinleyici`.
3. `ayar.ornek.json` dosyasını `ayar.json` adıyla kopyalayıp doldurun:
   - `site`: paneldeki **Site adresi**
   - `anahtar`: üretilen anahtar. İsterseniz dosyaya yazmayın; `WA_DINLEYICI_ANAHTAR` ortam değişkeni olarak verin.
   - `chromeYolu`: boş bırakın. Ancak kurulu bir Chrome kullanmak isterseniz yolunu yazın.
   - `waWebSurum`: boş bırakın (aşağıdaki "WhatsApp güncellemesi bozarsa" bölümüne bakın)
   - `hazirBekleSn`: boş bırakılabilir (varsayılan 180). "Doğrulandı"dan sonra bu kadar saniyede "Hazır" gelmezse dinleyici tarayıcıyı kapatıp yeniden açar (60–1800).
4. Klasörde şu komutu çalıştırın:
   ```
   npm install
   ```
   Sürüm `package.json`'da **sabittir** (whatsapp-web.js 1.34.8); kendiliğinden güncellenmez.

   **Windows PowerShell'de:** `npm` "running scripts is disabled" hatası verirse `npm.cmd install` yazın (güvenlik ayarını değiştirmeye gerek yok).
   Yeni npm sürümleri tarayıcı indiren kurulum betiğini onaysız çalıştırmaz (`allow-scripts … puppeteer` uyarısı). O zaman tarayıcıyı ayrıca indirin:
   ```
   npx.cmd puppeteer browsers install chrome
   ```
5. İlk çalıştırma:
   ```
   node dinleyici.js
   ```
   Panelde **Durum** kartında QR görünür. Şirket telefonunda WhatsApp › **Bağlı cihazlar** › **Cihaz bağla** ile okutun.
   Oturum `veri/oturum` klasöründe saklanır; sonraki açılışlarda QR istenmez.
6. Panelde **Gruplar** listesinde dinlenecek grupları işaretleyin. İsterseniz tetik sözcüğü yazın, sonra **Dinleyiciyi başlat**'a basın.

## Sürekli çalıştırma

**Windows (önerilen: NSSM):**
```
nssm install AsyaWaDinleyici "C:\Program Files\nodejs\node.exe" "C:\asya\wa_dinleyici\dinleyici.js"
nssm set AsyaWaDinleyici AppDirectory C:\asya\wa_dinleyici
nssm set AsyaWaDinleyici AppStdout C:\asya\wa_dinleyici\veri\dinleyici.log
nssm set AsyaWaDinleyici AppStderr C:\asya\wa_dinleyici\veri\dinleyici.log
nssm set AsyaWaDinleyici AppEnvironmentExtra WA_DINLEYICI_ANAHTAR=<anahtar>
nssm start AsyaWaDinleyici
```

**Linux (systemd):** `ExecStart=/usr/bin/node /opt/asya/wa_dinleyici/dinleyici.js`, `WorkingDirectory=/opt/asya/wa_dinleyici`,
`Restart=always`, `Environment=WA_DINLEYICI_ANAHTAR=<anahtar>`. Chromium'un sistem kütüphaneleri eksikse
`npx puppeteer browsers install chrome --install-deps` kurar.

## Nasıl çalışır

Panelde bir grubu **Dinle** olarak işaretlediğinizde dinleyici bunu en geç bir nabız (≈1 dk) sonra öğrenir ve o grubun son 24 saatini tarar; arada atılan beyan mesajı kaybolmaz. Gelen her mesaj günlüğe `Mesaj alındı` (yalnız grup adı) olarak yazılır.

- **Nabız (60 sn):** durum, QR ve sürümler siteye bildirilir. Yanıtta **başlat/durdur** komutu ve dinlenecek grup listesi gelir.
  Panel 10 dakika nabız alamazsa "Bağlantı yok" der.
- **Mesaj:** seçili gruptaki her yeni mesaj diske yazılan kuyruğa (`veri/kuyruk.json`) girer ve sırayla gönderilir.
  Site erişilemezse program bekler ve yeniden dener; mesaj kaybolmaz.
- **Kesinti telafisi:** program açılınca ya da dinleyici yeniden başlatılınca her dinlenen grubun son 24 saatteki mesajları yeniden gönderilir.
  Site aynı mesajı ikinci kez işlemez.
- **Düzenlenen / silinen mesaj:** sitede yalnız işaretlenir. Faz 1'de beyan kaydına dokunulmaz.

## WhatsApp güncellemesi bozarsa

WhatsApp Web güncellemeleri whatsapp-web.js'i zaman zaman bozar (2026'da en az iki kez oldu). Belirtileri:
panelde "Bağlantı yok", "WhatsApp bağlantısı koptu" ya da mesaj gelmemesi.

1. Önce Chrome eklentisiyle elle aktarıma devam edin; sitedeki mükerrer kontrolü çift kaydı önler.
2. whatsapp-web.js sürüm notlarına bakın: <https://github.com/wwebjs/whatsapp-web.js/releases>
3. Düzeltilmiş sürüm çıktıysa önce bir test makinesinde deneyin. Sonra `package.json`'daki sürümü değiştirip `npm install` çalıştırın ve programı yeniden başlatın.
4. Geçici çözüm: `ayar.json` › `waWebSurum` alanına çalıştığı bilinen bir WhatsApp Web sürümü yazın
   (ör. `"2.3000.1023204200"`; liste: <https://github.com/wppconnect-team/wa-version>).

### "Doğrulandı" yazıyor ama "Hazır" gelmiyor

whatsapp-web.js bazen kayıtlı oturumu açar ama yüklemeyi bitirmez (panelde "Doğrulandı, yükleniyor" kalır; 2026-12'de görüldü).
Dinleyici 1.0.2'den beri bunu kendisi çözer: `hazirBekleSn` (varsayılan 180 sn) dolunca günlüğe `Hazır gelmedi, istemci yeniden
başlatılıyor` yazar, panelde son hata olarak gösterir ve istemciyi yeniden kurar; art arda olursa bekleme uzar (en çok 5 dk).
Sürekli tekrarlıyorsa yukarıdaki 3. ve 4. adımları uygulayın (ör. bir önceki kütüphane sürümüne dönmek).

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
