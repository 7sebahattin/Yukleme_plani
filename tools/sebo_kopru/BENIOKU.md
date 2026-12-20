SEBO KÖPRÜ — KURULUM (3 ADIM)
=============================

1) Bu zip dosyasını bir klasöre açın (zip'e sağ tık > Tümünü ayıkla).
2) Açılan klasördeki "SeboKopru" dosyasına çift tıklayın.
   - Windows "Bu dosyayı açmak istiyor musunuz?" diye sorarsa "Aç"a basın.
3) Ekrandaki adımları izleyin:
   - İlk açılışta bir şifre belirleyin. Program her açıldığında bu şifreyi sorar.
   - 1 · Kurulum: "Otomatik bul" (Firebird istemcisi), sonra "İndir ve kur" (PHP).
   - 2 · Ayarlar: site adresi, köprü anahtarı (sitede SEBO Eşleme > Köprü > Anahtar üret),
     Firebird sunucusu (genelde localhost), veritabanı dosyası, kullanıcı ve parola.
     "Kaydet ve bağlantıyı dene" ile iki satırda TAMAM görmelisiniz.
   - 3 · Çalıştır: "Başlat". Sonra "Arka plana al": pencere kapanır, ajan gizli çalışır.

Program kendini bilgisayarınıza kurar ve masaüstüne "SEBO Köprü" simgesi koyar.
Bundan sonra o simgeyi kullanın; indirdiğiniz zip'i ve açtığınız klasörü silebilirsiniz.
Yeniden açınca şifre sorulur; ajanı oradan durdurup yeniden başlatabilirsiniz.

Ajan çalışsa bile sitede SEBO Eşleme > Köprü sekmesinde "Çalıştır" denmedikçe SEBO'yu okumaz.

WHATSAPP DİNLEYİCİSİ (4 · WhatsApp)
-----------------------------------
WhatsApp grup mesajlarını siteye (WhatsApp Beyan) ileten dinleyici de bu programdan kurulur ve
penceresiz çalışır. SEBO ajanından bağımsızdır; yalnız onu kullanmak da mümkündür.
   - "Kur / güncelle": Node.js, whatsapp-web.js ve Chrome indirilir (≈ 150 MB, birkaç dakika).
   - Dinleyici anahtarı: sitede WhatsApp Beyan > Ayarlar > "Anahtar üret". Yapıştırın, Kaydet, Başlat.
   - QR kodu sitede WhatsApp Beyan > Dinleyici sekmesinde görünür; şirket telefonuyla okutun.
   - "Windows açılınca dinleyiciyi arka planda başlat" kutusu işaretliyse oturum açılınca
     pencere açmadan başlar. Elle çalıştırdığınız eski dinleyici penceresini kapatın.
Günlük: %LOCALAPPDATA%\SeboKopru\wa.log (sekmenin altında da görünür).

GÜNCELLEME
----------
Siteden yeni paketi indirin, açın, "SeboKopru"ya çift tıklayın ve şifrenizi girin.
Program ajanı (ve WhatsApp dinleyicisini) durdurur, yeni sürümü kurar, ayarlarınızı korur ve yeniden başlatır.

BİLMENİZ GEREKENLER
-------------------
- Yönetici hakkı gerekmez. Program %LOCALAPPDATA%\SeboKopru klasörüne kurulur.
- Köprü anahtarı, Firebird parolası ve dinleyici anahtarı yalnız sizin Windows hesabınızın çözebileceği
  şekilde şifreli saklanır.
- Program SEBO'yu okur. SEBO'ya YAZMA (yeni palet fişi) yalnız şu üçü birlikte olunca yapılır:
  sitede yönetici "SEBO Gönderim > Ayarlar"da gönderimi AÇMIŞ olmalı, oraya yazılan
  hedef veritabanı adı bu programın bağlı olduğu dosyanın adıyla AYNI olmalı ve
  yetkili bir kullanıcı fişi "SEBO'ya gönder" demiş olmalı. Gönderim varsayılan KAPALIDIR.
  İlk denemeyi SEBO veritabanının bir KOPYASIYLA yapın (2 · Ayarlar'da dosyayı kopyaya çevirin).
- Gizlilik sınırı: sunucu yöneticileri (Administrator) Görev Yöneticisi'nde php-win.exe
  işlemini görebilir ve kapatabilir. Bunu engellemek mümkün değildir.
- Oturumu KAPATIRSANIZ (oturumu kapat / sign out) ajan da kapanır. Uzak masaüstünü
  yalnız penceresini kapatarak bırakırsanız ajan çalışmaya devam eder.
  Kurulum sekmesindeki "oturum açılınca kendiliğinden başlat" kutusu, oturum yeniden
  açıldığında ajanı pencere açmadan başlatır.
- Şifrenizi unutursanız giriş ekranındaki "Şifremi unuttum" ile sıfırlayabilirsiniz;
  köprü anahtarını ve Firebird parolasını yeniden girmeniz gerekir.

İLERİ DÜZEY (komut satırı)
--------------------------
program\ajan.php komut satırından da çalışır (php ajan.php --dene | --bir-kez | --durdur | --durum).
Ayar dosyası %LOCALAPPDATA%\SeboKopru\ayar.php; sırlar SEBO_KOPRU_ANAHTAR ve SEBO_FB_PASS
ortam değişkenleriyle verilir. Günlük: %LOCALAPPDATA%\SeboKopru\ajan.log
(programın kendi günlüğü: arayuz.log — 3 · Çalıştır › "Program günlüğünü göster").
