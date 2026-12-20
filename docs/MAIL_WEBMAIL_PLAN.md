# Mail Merkezi → Webmail dönüşümü — plan ve devam notu

> Oturum kesilirse (limit) buradan devam edilir. Analiz 3 ajanla yapıldı (2026-12-19); yeniden analiz GEREKMEZ.
> Durum işaretleri: [ ] yapılmadı · [~] sürüyor · [x] bitti

## Sahip talebi (özet)
- Roundcube benzeri düzen: hesaplar ÜST SEKME (+ "Tümü"), solda klasör ağacı, ortada liste, sağda okuyucu.
- Yeni mail yaz, cevapla, tümünü cevapla, ilet, okundu/okunmadı, sil, klasöre taşı/dosyala.
- Türkçe çeviri sistemi KALDIRILACAK.
- ~~Her kullanıcının mail alanı KİŞİSEL~~ → **2026-12-20 karar değişti: ŞİRKET İÇİ** — hesabı yalnız yönetici ekler, `mail.read` izni olan herkes tüm aktif kutuları görür; işaretli ("Sipariş taramasına aç") kutular otomatik taranır.

## Sahip kararları (2026-12-19, AskUserQuestion)
1. **Sunucuya yansısın:** sil = Çöp'e taşı (Çöp'te sil = kalıcı, onaylı), taşı = IMAP MOVE, okundu = `\Seen` STORE. Roundcube'da da aynı görünür.
2. **Sipariş taraması = işaretli hesaplar:** hesap sahibi "Sipariş taramasına aç" kutusunu işaretler; OGL/Frugro "Mailden al" + cron yalnız onları tarar. Sipariş sonucu herkese görünür; "Maili aç" yalnız hesap sahibine açılır, diğerine "bu mail size ait değil".
3. **Yönetici başkalarının kutusunu GÖREMEZ.** Yönetici yalnız `mail.read` vb. yetkiyi açıp kapar.
4. **Doğrudan Gönder** (Gmail gibi). Önizle→onayla adımı kalkar; çift gönderim koruması (dedupe_key, atomik sahiplenme, `unknown` güvencesi) KORUNUR.

## Açık sorular (sahibe sorulacak / varsayılan)
- [x] **DB migration GO VERİLDİ (2026-12-19, "GO veriyorum")** — şema yalnız migrate.php ayrı kartıyla kurulur; kolon yoksa özellik pasif kalır.
- Varsayılan (sorulmadı, gerekirse değiştir): yazma editörü DÜZ METİN + imza (HTML editör sonraki faz). Klasör senkronu: INBOX + Gönderilmiş + Taslak + Çöp + İstenmeyen + Arşiv + kullanıcının seçtiği özel klasörler.
- [x] Mevcut hesaplar (KARAR): sahibi = hesabı ekleyen (`created_by`; yoksa ilk yönetici). `mail_account_users` atamaları ARTIK KULLANILMAZ (tablo silinmez); paylaşım yok, başkası görmek isterse kendi adına ekler.

## Analiz bulguları (kritik)
- IMAP istemcisi (`config/mail_imap.php`) bilerek SALT OKUNUR: EXAMINE, UID SEARCH/FETCH BODY.PEEK, tek yazma APPEND (`ekle()`). LIST/SELECT/STORE/MOVE/COPY/EXPUNGE YOK. `scripts/mail_gate_static_smoke.php:86-93` bunu sabitler → yazma komutları AYRI dosyada (`config/mail_imap_yaz.php`, `MailImapYazici`), statik test "yazma yalnız bu dosyada" diye güncellenir; senkron yolu EXAMINE+PEEK kalır.
- `untaggedAyristir` (mail_imap.php:387) LIST satırını boşluktan bölüyor → boşluklu/literal klasör adları bozulur; `belirtecle()` kullanılmalı.
- mUTF-7: mevcut `mail_imap_utf7_encode/_decode` doğru; mbstring `UTF7-IMAP` da var.
- Sahte sunucu `scripts/_mail_fake_imap.php` LIST/STORE/MOVE/COPY/EXPUNGE bilmiyor → eklenmeli.
- Senkron (`config/mail_sync.php`) klasör başına genel (`mail_sync_klasor_isle`), ama yalnız `sync_folder`+`sent_folder`. Bayrak yeniden okunmuyor, sunucuda silinen algılanmıyor.
- Giden (`mail_outbox.php` + `mail_smtp.php`): yalnız cevap (ebeveyn zorunlu), tek alıcı, düz metin, ek yok, çeviri durum makinesi `draft→translated→approved→sending→sent`. In-Reply-To/References, Message-ID, RFC2047, Gönderilenler'e APPEND VAR.
- Çeviri: `config/mail_translate.php` tamamı + mail.php/mail_view.php/mail_outbox.php/mail_sync.php/mail_hesaplar.php/mail.js/mail.css parçaları. DB kolonları (`subject_tr, body_tr, tr_*, translate_enabled, target_lang`) SİLİNMEZ (ALTER yasağı + mail_beyan `body_tr` okuyor).

## Bağlı modüller — BOZMA
- OGL `config/siparis_mail.php:310-330` aday sorgusu (klasör süzgeci YOK, `mail_gonderilen_disla_sql` zorunlu), Frugro `config/frugro_mail.php`, cron `config/siparis_mail_oto.php`, `_siparis_ortak.php:838-898` ("Maili aç" = `mail.php?m=`), `siparis_odeme_aviz.php:382`, `siparisler.php:193-222`, `siparis_push.php:15-38` (`mail_gorunur_hesap_idleri`), `frugro_core.php:321` `kaynak_mail_id`.
- Ek indirme `mail_ek_hazirla` = folder+uidvalidity+uid ile CANLI IMAP → MOVE sonrası satır YERİNDE güncellenmeli (COPYUID), satır SİLİNMEMELİ (id'ye bağlı audit/defter kopar). Silme = yumuşak silme bayrağı.
- Ek klasörler senkronlanınca sipariş aday sorgusu + okunmamış rozeti + cevap bekleyen sayacı yalnız GELEN klasörünü saymalı (Spam/Çöp PDF'i içe alınmasın).
- `mail_tablolar()`'a yeni tablo eklemek `mail_sema_hazir()`'ı false yapar → sipariş Mailden al kapanır. Yeni tablolar AYRI liste + ayrı hazır kontrolü (`mail_v2_hazir()`).
- `mail.php?m=` ve `?a=` parametreleri korunur; `require_mail('read');` dizgesi, `class="mail-yaz" data-buyuk-harf="hayir"` ≥2 (buyuk_harf_static_smoke:49).
- Yeni sayfa adı `mail_[a-z]+.php` (sw.js:89), `mail_no_store()`, helpers.php:659 ve :1489 aktif listeye ekle.
- Yeni yetki anahtarı varsayılan kapalı, kapı yine `can_mail()`; `mail_gate_static_smoke:41-42` güncellenir.
- Cron bütçesi 280 sn; klasör sayısı artınca OGL taramasını (200 sn) yememeli → klasör başına süre payı.

## Şema (GO sonrası, ayrı dosya `config/mail_v2_sema.php`, migrate.php ayrı kart, `pg_migrate` deseni)
- `mail_accounts`: `siparis_tara TINYINT(1) DEFAULT 0`, `trash_folder/drafts_folder/junk_folder/archive_folder VARCHAR(100) NULL`, `signature TEXT NULL`.
- `mail_messages`: `deleted_at DATETIME NULL` (yumuşak silme / sunucuda yok), `flagged TINYINT(1) DEFAULT 0`.
- Yeni `mail_folders`: account_id, name (UTF-8), delimiter, special_use, role (inbox/sent/drafts/trash/junk/archive/custom), sync_enabled, unread/total sayaç, last_list_at; UNIQUE(account_id,name).
- `mail_outbox`: `cc_addrs TEXT`, `bcc_addrs TEXT`, `to_addrs TEXT` (çoklu), `kind VARCHAR(10)` (reply/replyall/forward/new), `fwd_msg_id INT NULL`.
- Yeni `mail_outbox_ekler`: outbox_id, dosya_adi, mime, boyut, depo_yolu (storage/, web'e kapalı, gönderimden sonra silinir).

## Ekip (2026-12-19 akşam)
Ajanlar worktree'de çalışır, commit eder, PUSH ETMEZ; yönetici (ana oturum) birleştirir:
- F2 IMAP yazma katmanı → `config/mail_imap_yaz.php` + sahte sunucu + `mail_imap_yaz_smoke`
- Şema → `config/mail_v2_sema.php` (`mail_v2_hazir`, `mail_v2_kolon_var`) + migrate.php kartı `mail-webmail` + `mail_v2_sema_smoke`
- F4 giden → `config/mail_yaz.php` + outbox/smtp multipart + `mail_yaz_smoke`
- F1 kişisel → mail_core görünürlük, mail_hesaplar.php, sipariş/Frugro tarama + `mail_kisisel_smoke`
- Ana oturum: F0, F3 (senkron, F2 sonrası), F5 (arayüz)
Limit kesilirse: `git worktree list` ile ajan dallarını bul, commit'lenmemiş iş varsa ajanı SendMessage ile sürdür ya da elle bitir.

## Fazlar
- [x] F0 Çeviri kaldırma (sağlayıcı, senkron/cron, ekran, giden kutusu, hesaplar).
- [x] F1 Kişisel hesap modeli → 2026-12-20 ŞİRKET İÇİ modele çevrildi (`mail_hesap_v2_mi`, `mail_gorunur_hesap_idleri` = mail.read'e tüm aktifler, testler `mail_sirket_smoke` · `siparis_mail_sirket_smoke`). Eski: (`owner_user_id`, `mail_kisisel_mi`, `mail_siparis_hesap_idleri`, Mail Hesapları herkese, "Sipariş taramasına aç", "Mail size ait değil").
- [x] F2 IMAP yazma katmanı `config/mail_imap_yaz.php` + sahte sunucu + `mail_imap_yaz_smoke`.
- [x] F3 Çok klasör senkronu + kullanıcı işlemleri `config/mail_klasor.php` (`mail_klasor_smoke`).
- [x] F4 Giden `config/mail_yaz.php` (yeni/yanıt/tümü/ilet, Cc/Bcc, ek, taslak, doğrudan gönder; `mail_yaz_smoke`).
- [x] F5 Arayüz `mail.php` + `config/mail_webmail.php` + `assets/mail.css/js` (`mail_ui_smoke.php` + `mail_ui_smoke.js`, `_tasarim_kontrol.js` temiz).
- [x] F6 Testler + belgeler (skill, MAIL_OPERATIONS §7–8, CLAUDE.md) + sürüm + PR.

## Sahibe açık sorular (F1 ajanı) — YANITLANDI 2026-12-20: (1) işaretli kutular otomatik taranır, ayar seçimi yok; (2)–(3) şirket içi modelde geçersiz
1. Siparişler/Frugro Ayarlar'daki "Taranacak posta kutuları" seçimi kalsın mı? Şu an iki koşul: sahibin işaretlemesi VE yöneticinin ayarda seçmesi. Yoksa işaretli hesaplar otomatik mi taransın?
2. OGL/Frugro ayar listesinde yönetici taramaya açık başkalarının kutu etiketini/adresini görüyor; cron uyarısında hata alan hesap etiketi çıkabiliyor. Kabul mü?
3. Yönetici başkalarının senkron hata günlüğünü göremiyor. Doğru mu?
