# Mail Merkezi — İşletme Kılavuzu

Kurulum, anahtar yönetimi, cron, bakım ve sorun giderme. **Bu belgede gerçek anahtar/şifre yoktur ve olmayacaktır.**
Mimari kararlar: `docs/MAIL_CENTER_AGENT_BRIDGE.md`.

## 1. İlk kurulum sırası (sahip yapar)

1. **Anahtar üret** (sunucuda ya da kendi bilgisayarında; çıktıyı kimseyle paylaşma):
   `php -r 'echo base64_encode(random_bytes(32)),"\n";'`
2. `config/local.php` (git'e girmez) içine ekle: `define('MAIL_MASTER_KEY', '<çıktı>');`
   İzin: `chmod 600 config/local.php` (cPanel Dosya Yöneticisi → İzinler: 600 ya da 640). Herkesçe okunabilir (o+r) ise
   Mail Hesapları ekranı uyarı gösterir.
3. **Tabloları kur:** yönetici → `migrate.php` → "Mail Merkezi — Tablolar" kartı (yalnız açık karar sonrası; 7 tablo, yalnız `CREATE TABLE IF NOT EXISTS`, mevcut tablolara dokunmaz), ardından **"Mail Merkezi — Webmail (v2)"** kartı (klasörler, taşı/sil, yıldız, Cc/Bcc/ek, sipariş taraması işareti; bkz. §8).
4. **Hesap ekle:** Mail → Mail Hesapları. **Şirket içi model: hesabı YALNIZ yönetici (`mail.admin`) ekler; eklenen AKTİF posta kutularını Roller'de `mail.read` izni olan HERKES görür.** Gmail/Outlook için normal parola değil **uygulama şifresi** gerekir. Ardından "Bağlantıyı Test Et".
5. **Yetki:** Rollerde `mail.read/reply/send` yetkilerini ver. Hesap yönetimi için `mail.admin`. OGL/Frugro siparişlerinin okunacağı hesapta yönetici **"Sipariş taramasına aç"** kutusunu işaretler; işaretli hesaplar OTOMATİK taranır (§8). Eski hesap ↔ kullanıcı atamaları (`mail_account_users`) artık okunmaz.
6. **Cron (cPanel → Cron Jobs; SSH gerekmez):**
   `*/5 * * * * php /home/<hesap>/<site-klasoru>/scripts/mail_sync_cron.php >> /dev/null 2>&1`
   Çıktı satırları: `OK` / `FAIL` / `BUSY` / `BEKLE` / `UYARI`. Çıkış kodu 1 yalnız hiçbir hesap başarılı değilse.
   Doğru komutun tam yolu Mail Hesapları ekranındaki cron uyarısında hazır yazılı gelir (kopyalanabilir kutu).
   cPanel'de `php` komutu CGI ikilisi olabilir (`PHP_SAPI = cgi-fcgi`); betik bunu da kabul eder (yalnız web isteği reddedilir).
   **Kalp atışı:** her cron çalışması `storage/mail/.cron_kalp.json`'a zaman + sonuç satırlarını yazar (0600, sır içermez;
   DB'ye bağlanamasa bile). Çıktı `/dev/null`'a gitse de Mail Hesapları ekranı durumu buradan okur:
   - *"cron'un çalıştığına dair kayıt yok"* → cron hiç çalışmıyor: cron kurulu değil, yol/komut yanlış.
   - *"Cron N dakikadır çalışmıyor"* → cron eskiden çalışıyordu, durdu (son sonuç satırı gösterilir).
   - *"Cron çalışıyor ama hata veriyor: FAIL …"* → cron çalışıyor; neden mesajda (DB, anahtar, tablolar, kilit izni).
   - *"Cron çalışıyor; hesap … bekletiliyor"* → bir hesap art arda hata verdiği için geri çekilmede (5 dk → 6 sa);
     son hata "Senkron durumu ve günlüğü" bölümünde. Düzeltince "⟳ Şimdi senkronla" beklemeyi atlar.
7. **Çeviri:** v678'de KALDIRILDI (bkz. §7).

**Veritabanı gereksinimi:** MySQL ≥ 5.7 ya da MariaDB ≥ 10.2 (tablolar açık `ROW_FORMAT=DYNAMIC` ile kurulur; geniş sütunlar için gerekli). Eski sürümde `migrate.php` kartı ilgili tabloda hata satırı gösterir, mevcut verilere dokunulmaz.

## 2. Ağ gereksinimleri

Sunucudan **çıkış** portları: IMAP 993 (SSL) / 143 (STARTTLS), SMTP 465 (SSL) / 587 (STARTTLS). Paylaşımlı hostlar bunları kapatabilir;
"Bağlantıyı Test Et" `Sunucuya bağlanılamadı` derse hosting sağlayıcısından çıkış izni isteyin. Düz metin (TLS'siz) bağlantı **desteklenmez**; sertifika doğrulaması kapatılamaz.

## 3. MAIL_MASTER_KEY rotasyonu

Ne zaman: anahtar sızdı/şüphe var, çalışan ayrıldı, periyodik politika. Anahtar kaybolursa kayıtlı posta parolaları çözülemez — hesaplar yeniden kaydedilir (veri kaybı yok, yalnız parolalar).

1. Yeni anahtarı üret (1. adımdaki komut).
2. **Veritabanı yedeği al** (Yönetim → Yedekler).
3. Kuru çalıştırma (hiçbir şey yazmaz; tüm blob'ları ESKİ anahtarla çözer):
   `MAIL_MASTER_KEY_OLD='<eski>' MAIL_MASTER_KEY_NEW='<yeni>' php scripts/mail_rotate_key.php`
   Anahtarlar **ortam değişkeni**dir (argüman değil — süreç listesinde/kabuk geçmişinde görünmesin). Komutu bir `HISTCONTROL=ignorespace` oturumunda başında boşlukla çalıştırın.
4. Uygula (tek transaction, hep-ya-hiç; herhangi bir blob eski anahtarla çözülemezse HİÇBİR şey değişmez):
   `MAIL_MASTER_KEY_OLD=… MAIL_MASTER_KEY_NEW=… php scripts/mail_rotate_key.php --uygula`
5. **Hemen** `config/local.php` içindeki `MAIL_MASTER_KEY`'i yeni değerle değiştirin. 4–5 arasında senkron/gönderim güvenli şekilde başarısız olur (veri kaybı yok); kısa tutun.
6. Doğrula: Mail Hesapları → "Bağlantıyı Test Et". Eski anahtarı güvenle imha edin.

Not: şifre blob'u biçimi `v1:<anahtar kimliği>:<base64>`; anahtar kimliği yanlış anahtarı erkenden yakalar. AAD hesap id + alan adıdır — blob başka hesaba/alana taşınırsa çözülmez.

## 4. Bakım ve izleme

- **Senkron günlüğü:** Mail Hesapları → "Senkron durumu ve günlüğü" (son 20 çalıştırma, hesap başına art arda hata sayısı, sonraki deneme zamanı). Günlük 30 gün saklanır.
- **Gönderilenler klasörü okuma (v370):** hesapta "Gönderilenler klasörü" (`sent_folder`) tanımlı ve gelen kutusundan farklıysa senkron onu da okur (salt okunur: EXAMINE/BODY.PEEK; ayrı bağlantı = kendi bayt bütçesi; ayrı `mail_sync_state` satırı; ilk tarama `initial_days`). Gelen kutusu BAŞARILI bittiyse ve bekleyen iş (`kalan`) yoksa çalışır. Gönderilenler hatası gelen kutusunu etkilemez: not düşer, hata Mail Hesapları → senkron durumunda "Gönderilenler klasörü: …" olarak görünür, 3 ardışık hatadan sonra kendi geri çekilmesi başlar (sunucuda klasör adı yanlışsa buradan fark edilir). Gönderilenler satırları: okundu, cevap beklemez, ASLA çevrilmez, gelen/okunmamış/cevap bekleyen listelerinde ve sayaçlarında YOKTUR; yalnız okuyucuda "Konuşmadaki diğer mailler"de görünür ve cevap yazılamaz. Outlook/telefondan yazılan cevap (In-Reply-To, yoksa References'ın son öğesi) gelen kutusundaki ebeveyni "cevaplandı" yapar (`replied_at` boşsa; ebeveynden önce tarihli cevap sayılmaz). `sent_folder` adı sonradan değiştirilirse eski Gönderilenler satırları gelen listesinde görünebilir (klasör adı satırda saklıdır).
- **Art arda hata geri çekilmesi:** 3 ardışık hatadan sonra cron o hesabı atlar (5 dk → 10 → 20 … en çok 6 sa); yanlış parolayla dakikada bir giriş denemek hesabı kilitletir. "Şimdi senkronla" (yönetici) beklemeyi atlar. Başarılı senkron sayacı sıfırlar.
- **`unknown` giden cevaplar:** SMTP son yanıtı alınamadığı için mesajın gidip gitmediği bilinmiyor; sistem **otomatik tekrar göndermez**. Mail → Gönderilen/Hatalı → kaydı aç → müşteriyi/Gönderilenler klasörünü kontrol et → "Gönderildi (doğruladım)" ya da "Gönderilmedi — tekrar denemeye izin ver".
- **UIDVALIDITY değişimi:** sunucu klasörü yeniden indeksledi; eski kayıtlar korunur, klasör yeniden taranır (Message-ID ile çiftleme engellenir). Elle işlem gerekmez.
- **Disk:** mesaj gövdeleri DB'dedir; ek dosyaları sunucuya YAZILMAZ (indirilirken IMAP'tan akıtılır). `storage/mail/` yalnız kilit dosyalarını içerir.
- **Yedek:** `db_backup` dökümünde şifre blob'ları yalnız şifreli yer alır; **anahtar yedekte yoktur** — `config/local.php`'yi ayrıca ve güvenli saklayın.

## 5. Sorun giderme

| Belirti | Olası neden | Çözüm |
|---|---|---|
| Hesap kaydedilemiyor / "MAIL_MASTER_KEY…" | Anahtar yok/geçersiz (32 bayt base64 değil) | 1. adım |
| Senkron `Kimlik doğrulama başarısız` | Parola/uygulama şifresi yanlış, IMAP kapalı | Hesabı düzenle; sağlayıcıda IMAP'ı aç |
| `Sunucuya bağlanılamadı` | Çıkış portu kapalı / host adı yanlış | Bölüm 2 |
| `TLS el sıkışması başarısız` | Sertifika doğrulanamıyor (süresi dolmuş/yanlış host adı) | Sağlayıcının doğru host adını kullan; doğrulamayı kapatma |
| Mailler gelmiyor ama hata yok | Cron çalışmıyor ya da hesap geri çekilmede | Mail Hesapları üstündeki cron uyarısı hangisi olduğunu söyler (kalp atışı); komut orada hazır |
| "cron durmuş olabilir" (eski sürüm) ama cron kurulu | Eski uyarı yalnız senkron günlüğüne bakıyordu; hesap geri çekilmedeyken günlük satırı yazılmaz | Güncel sürümde kalp atışı ile ayrılır |
| Klasörler / Taşı / Sil görünmüyor | Webmail (v2) şeması kurulmamış | migrate.php › "Mail Merkezi — Webmail (v2)" |
| Kullanıcı hiç posta kutusu görmüyor | Rolde `mail.read` yok ya da hesap pasif | Roller'den `mail.read` ver / hesabı aktif yap |
| OGL/Frugro "Mailden al" bir kutuyu taramıyor | Hesapta "Sipariş taramasına aç" kapalı | Yönetici Mail Hesapları'nda işaretler |
| "Çift gönderim engellendi" | Aynı mail zaten gönderilmiş/gönderiliyor (aynı form iki kez gönderildi) | Beklenen davranış |

## 6. Siparişler "Mailden al" (v378) — cron bağımlılığı

Siparişler sayfasındaki **Sipariş sorgula** (sipariş PO + fiyat onayı PC; ortak gönderen) ve **Lojistik sorgula** düğmeleri posta kutusunu canlı taramaz; cron'un doldurduğu `mail_messages` kayıtlarından son 15 günün aday maillerini seçer ve yalnız PDF ekini o an IMAP'tan (salt okunur, `BODY.PEEK`) çeker. Cron durmuşsa yeni mailler henüz DB'de olmaz — sonuç kartı "en son N dk önce senkronlandı" uyarısı verir (çözüm Mail Hesapları'ndaki cron uyarısıdır). Ayar (hangi posta kutuları, hangi gönderen adresleri) `Siparişler › Ayarlar › 📧 Mail sorgu ayarları` kartındadır; gönderen adresleri DB'de (hks_kv) saklanır, repoda yoktur. Mailde "X adına Y" görünüyorsa iki adres de eklenmelidir.


## 7. Çeviri — KALDIRILDI (v678, sahip kararı)

Türkçe çeviri sistemi (DeepSeek/DeepL/LibreTranslate/MyMemory, "Türkçeye çevir", cevap önizle→onayla) tamamen kaldırıldı; `config/mail_translate.php` silindi. `config/local.php`'deki `MAIL_TRANSLATE_*` sabitleri artık okunmaz (silinebilir). Veritabanındaki `subject_tr`, `body_tr`, `tr_*`, `translate_enabled`, `target_lang` kolonları SİLİNMEDİ (ALTER yok); eski çevrilmiş mailin `body_tr`'si yalnız "📝 Beyan Taslağı" metni için okunur (v679: düğme arayüzden kalktı; uç yerinde).

## 8. Webmail (v2) — klasörler, şirket içi hesaplar, doğrudan gönderim

**Kurulum:** migrate.php › "Mail Merkezi — Webmail (v2)" kartı (`config/mail_v2_sema.php`; yeni tablolar `mail_folders`, `mail_outbox_ekler`; `mail_accounts`/`mail_messages`/`mail_outbox`'a yalnız kolon ekler). Kurulmadan ekran çalışır ama klasör ağacı, taşı/sil, yıldız, Cc/Bcc/ek ve sipariş taraması işareti kapalıdır (yöneticiye migrate notu görünür).

**Şirket içi model (sahip kararı 2026-12-20):** hesapları yalnız yönetici (`is_admin` ya da `mail.admin`) ekler/düzenler (Mail Hesapları sayfası yalnız ona açık). `mail.read` izni olan HER kullanıcı tüm AKTİF posta kutularını görür (`mail_gorunur_hesap_idleri`); yönetici pasif hesapları da görür. Hesap başına kullanıcı ataması YOK; `owner_user_id` kolonu v2 şemasından çıkarıldı; eski `mail_account_users` tablosu durur ama okunmaz. Giden kutusundaki hatalı/belirsiz/gönderilen kayıtları o kutuyu gören herkes görür; **taslaklar yalnız yazanına ve yöneticiye** görünür. Mail silme / taşıma / Çöp'ten kalıcı silme `mail.read` izni olan herkese açıktır (sahip kararı).

**Sipariş taraması:** OGL/Frugro "Mailden al" + cron yalnız `siparis_tara = 1` hesapları tarar (kullanıcıdan bağımsız); Siparişler/Frugro Ayarlar'da ayrıca kutu SEÇİLMEZ (salt okunur liste). Sipariş sonucu herkese görünür; "Maili aç" Mail Merkezi izni olana açılır, diğerine "Mail Merkezi izniniz yok".

**Klasör senkronu:** gelen kutusu + Gönderilmiş + Taslak + Çöp + İstenmeyen + Arşiv + özel klasörler (`mail_folders`, SPECIAL-USE ya da ad tahmini). Okunmamış rozeti ve Cevap Bekleyen sayacı yalnız GELEN klasörünü sayar. Sipariş aday sorgusu (OGL/Frugro Mailden al, cron) silinmiş mailleri ve Çöp / İstenmeyen / Taslak klasörlerini dışlar; Gelen, Arşiv ve özel klasörler ("OGL", "Frugro 2026-2027" gibi) taranır. Kalıcı silme sunucu UIDPLUS desteklemiyorsa yapılmaz (mail silinmez, uyarı çıkar).

**Sunucuya yansıyan işlemler** (`config/mail_imap_yaz.php`, `MailImapYazici`): okundu/okunmadı/yıldız = `UID STORE`; taşı = `UID MOVE` (yoksa COPY + EXPUNGE yalnız UIDPLUS ile); sil = Çöp'e taşı; Çöp'te sil = kalıcı (onaylı). Satırlar ASLA silinmez: taşımada satır yerinde güncellenir (COPYUID), kalıcı silmede `deleted_at` işaretlenir (sipariş/audit bağları kopmaz). Senkron yolu salt okunur kalır (EXAMINE/BODY.PEEK).

**Yazma:** Yeni mail / Yanıtla / Tümünü yanıtla / İlet; çoklu Kime + Cc/Bcc, ek (en çok 20 dosya, toplam 20 MB; iletilen ekler IMAP'tan alınır), düz metin + hesap imzası. **Doğrudan Gönder** (önizleme/onay adımı yok); çift gönderim koruması (idempotency anahtarı, atomik sahiplenme) ve `unknown` güvencesi aynen geçerli. "Taslak kaydet" giden kutusunda taslak tutar. Yazılan metin tarayıcıda yedeklenir; oturum düşüp gönderim reddedilirse "Yedeği geri yükle" çıkar.
