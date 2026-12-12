# SEBO Köprü Ajanı (Faz 1 — yalnız okur)

SEBO'nun Firebird veritabanından **referans kartlarını** (cari, stok, ambalaj, palet, şube, SEBO kullanıcı adları) ve
palet fişlerindeki **kullanım sayılarını** okuyup siteye (`sebo_kopru.php`) imzalı HTTPS ile gönderir.
Siteden ajana bağlantı yoktur; sunucuda port açılmaz. **Firebird'e yazmaz.**

## Kurulum (yönetici hakkı gerekmez)

1. Siteden indirin: **SEBO Eşleme › Köprü › Ajan paketini indir** (zip). Kendi kullanıcı klasörünüze açın,
   ör. `%LOCALAPPDATA%\SeboKopru` (yalnız sizin hesabınız okuyabilir).
2. PHP: php.net'ten **PHP 8.3 x64 NTS zip**'ini bu klasörün içine `php` adıyla açın.
   `php\php.ini-production` → `php\php.ini` olarak kopyalayıp şu satırların başındaki `;` işaretini kaldırın:
   `extension_dir = "ext"`, `extension=curl`, `extension=mbstring`, `extension=openssl`, `extension=pdo_firebird`.
3. Firebird istemcisi: `fbclient.dll` (64 bit) dosyasını `php` klasörüne (php.exe'nin yanına) kopyalayın.
   Sunucudaki Firebird kurulumunun `bin` klasöründe bulunur; 32 bit ise Firebird 3.0 x64 zip paketindeki
   `fbclient.dll` kullanılabilir (Firebird 3 istemcisi Firebird 2.5 sunucusuna bağlanır).
4. `ayar.ornek.php` → `ayar.php` olarak kopyalayıp doldurun: `anahtar` (Köprü sekmesindeki **Anahtar üret**),
   `host` (`localhost`), `db` (sunucudaki FDB yolu ya da alias), Firebird `user` / `pass`.
5. `dene.bat` → "Firebird: TAMAM" ve "Site: TAMAM" görmelisiniz.

## Çalıştırma / durdurma

| Dosya | Ne yapar |
|---|---|
| `baslat.vbs` | Ajanı **penceresiz** başlatır (`php-win.exe`; konsol, simge yok). Tek kopya çalışır. |
| `durdur.bat` | Ajanı kapatır (en geç birkaç saniye). |
| `durum.bat` | Çalışıyor mu + son günlük satırları. |
| `dene.bat` | Bağlantı denemesi (veri göndermez). |

Ajan çalışsa bile site **Köprü** sekmesinde yönetici **Çalıştır** demedikçe Firebird'i okumaz, yalnız nabız atar.
Yöneticinin **Durdur** komutu en geç bir nabız aralığında (≤ 2 dk) uygulanır.

### Gizlilik — ne kadar gizli?

- Pencere, görev çubuğu simgesi ve bildirim yoktur; dosyalar sizin profil klasörünüzdedir.
- Başka sıradan kullanıcılar sizin klasörünüzü okuyamaz ve işleminizi kapatamaz.
- **Sunucu yöneticileri** (Administrator) Görev Yöneticisi'nde `php-win.exe` işlemini görebilir ve kapatabilir;
  bunu engellemek mümkün değildir ve denenmemelidir.
- Oturumu kapatınca ajan da kapanır. Oturum açıkken otomatik başlasın isterseniz `baslat.vbs` kısayolunu
  `shell:startup` klasörüne koyabilirsiniz (isteğe bağlı).

## Dosyalar

`ajan.php` (komut satırı) · `kopru_lib.php` (çekirdek) · `lib/` (salt-okunur Firebird adaptörü + imza sözleşmesi) ·
çalışırken: `ajan.log` (≤ 1 MB), `durum.json` (sayaç + özetler), `ajan.pid`, `ajan.kilit`.
Günlüğe parola/anahtar yazılmaz.
