# SEBO Köprüsü — Faz 1 (referans kartları, eşleme, köprü ajanı)

Durum: Faz 1 kodu hazır (sahip GO'su 2026-12-12: MySQL tabloları migrate.php kartıyla). **SEBO'ya yazma/silme YOK** — köprü yalnız okur. Faz 2 (palet fişi ikiz görünümü) uygulandı → `docs/SEBO_FAZ2_PALET.md`. Faz 3 (SEBO'ya gönderim/silme) ayrı GO ister.

## 1. Akış

```
SEBO Firebird sunucusu ──(okuma, fbclient)──> Köprü ajanı (sunucuda, gizli PHP CLI)
        ──(HTTPS, HMAC imzalı, yalnız ajandan siteye)──> sebo_kopru.php ──> sebo_kartlar
                                                       sebo_esleme.php (insan eşler) ──> sebo_esleme
```

- Ajan Firebird'e **sunucu üzerinden** bağlanır (host zorunlu; FDB dosyası doğrudan açılmaz — SEBO çalışırken dosyayı kilitlemez/bozmaz).
- Site Firebird'e hiç bağlanmaz; `config/sebo_firebird.php` sitede yüklenmez (test bunu denetler).
- Siteye gelen tek veri: kart özetleri (ref, kod, ad, tip, pasif, ağırlık, grup/özel kod) + kullanım sayıları. Fiş satırı/tutar gönderilmez.

## 2. Tablolar (`config/sebo_kopru_sema.php`, yalnız migrate.php › "SEBO Köprüsü" kartı)

| Tablo | Amaç |
|---|---|
| `sebo_kartlar` | SEBO kart anlık görüntüsü (tur + sebo_anahtar tekil). SEBO'da kaybolan kart SİLİNMEZ, `silindi=1` olur. `kullanim` = rol başına sayı (JSON), `son_kullanim` |
| `sebo_esleme` | SEBO kartı ↔ bizim kart (`yerel_tablo` + `yerel_id`). Bir yerel karta birden çok SEBO kartı bağlanabilir; `birincil` = Faz 3'te SEBO'ya yazılacak kart |
| `sebo_kopru` | Tek satır: ajan komutu (`calis`/`dur`), tam okuma isteği, anahtar tuzu, sayaç, nabız, son hata |
| `sebo_sync_state` | Kapsam başına (`kart:cari`, `kullanim:stok`…) son okuma, satır sayısı |
| `sebo_sync_jobs` | Faz 2/3 kuyruğu için yer (Faz 1'de kullanılmaz) |

**Yol haritasından sapma:** 6 ayrı `sebo_*_map` tablosu yerine TEK `sebo_esleme` (+ `tur` kolonu). Kurallar (birincil, pasif kart, öneri) tür ne olursa olsun aynı; tek tablo tek yazma yolu, tek ekran, tek test demek. Tür listesi `sebo_kart_turleri()`.

| Tür | SEBO kaynağı | Bizim kart |
|---|---|---|
| cari | `CARIKART` (TIP_REF: 1 müşteri, 2 üretici/müstahsil, 4 satıcı…) | `cari_kartlar` |
| stok | `STOKKART` | `stok_kartlar` (tip ürün) |
| ambalaj | `AMBALAJTANIM` | `stok_kartlar` (ambalaj tipi kasa) |
| palet | `PALETTANIM` | `stok_kartlar` (ambalaj tipi palet) |
| sube | `SUBELER` | `depolar` |
| kullanici | `GUNCE.USER_NAME` + `IHRACATPALET.USER_NAME` (SEBO'da kullanıcı tablosu yok) | `users` |

Kullanım sayıları palet fişinden: başlık `CARI_REF` = müşteri, detay `CARI_REF` = müstahsil, detay `STOK_REF` / `AMBALAJ_REF`, başlık `PALET_REF` / `SUBE_REF` / `USER_NAME` (detay ↔ başlık bağı `BELGE_REF`).

SEBO verisi OLDUĞU GİBİ saklanır (yalnız sağ/sol boşluk kırpılır; sahip kararı 6). İnsan notu `tr_buyuk()`.

## 3. Eşleme ekranı (`sebo_esleme.php`, yazma ucu `sebo_esleme_kaydet.php`)

- Menü: Operasyon Fişleri › **SEBO Eşleme**. Kapı `muhasebe_sayfa_can('sebo_esleme')` — yönetici açık; Roller'de Gör + Düzenle (`muhasebe.sebo_esleme.read|edit`), **varsayılan kapalı**, tohum/türetme yok.
- Sekmeler: Özet (tür başına eşlenen/eşlenmeyen/kullanılan-eşlenmeyen) · 6 tür · Köprü (yalnız yönetici).
- **Öneri** yalnız gösterilir, kaydedilmez: ad birebir (TR-duyarsız) eşitse, yoksa kod eşitse; birden çok aday varsa öneri yok. "Öneriyi onayla" = insan kararı. Varsayımla eşleme yapılmaz.
- **Otomatik eşleme (v659, sahip kararı — test ortamı):** Özet sekmesinde "Otomatik eşleme" kartı. Kapı `sebo_oto_esle_can()` = eşleme yazma yetkisi (`muhasebe.sebo_esleme.edit`) VE içerik anahtarı `ui.sebo.oto_esle` (Roller › SEBO Eşleme; varsayılan KAPALI, `since=0`; yönetici hep açık). Çekirdek `config/sebo_oto_esleme.php`, uç `sebo_esleme_kaydet.php` › `oto_esle`. Önizleme yalnız "Önizle"ye basınca (`?oto=<kapsam>`) hesaplanır ve hiçbir şey yazmaz; onayla uygulanır. Eşlemesi olmayan SEBO kartı aynı ADLI (TR-duyarsız) AKTİF yerel karta bağlanır (kod eşleşmesi YOK — farklı kartı bağlayabilirdi; yalnız kullanıcı türünde kod da denenir); birden çok aday varsa en küçük id. Aday yoksa yerel kart modülün kendi çekirdeğiyle AÇILIR ve bağlanır: cari → `cari_kart_kaydet` (tip kullanıma göre müşteri/müstahsil, kod = SEBO kodu uygun ve boşsa, değilse otomatik) · stok → `stok_kart_hizli_ekle` ürün/kg · ambalaj/palet → malzeme + ambalaj tipi KASA/PALET + birim dara = SEBO ağırlığı (0 < kg ≤ 1000). Şube/depo ve kullanıcı AÇILMAZ (yalnız aynı adlıya eşlenir; gerisi elle / Depo Tanımları). Aynı adlı ikinci SEBO kartı yeni açılan karta bağlanır (çift kart yok); kart başına hata ayrı sayılır, diğerleri sürer. Kapsam: kullanılan kartlar ya da tüm aktif kartlar; SEBO'da silinmiş kart işlenmez. Kart açma izni `sebo_oto_izin()` = `hizli_kart_izin('cari'|'stok','create')`; izin yoksa o tür atlanır. Bağ notu "OTOMATİK EŞLEME"; özet audit `oto_esle`. Test: `sebo_oto_esleme_smoke`.
- **SEBO ana sistem (v760, sahip kararı 2026-12-28; `config/sebo_ana_esleme.php`):** eşlemesi eksik kart için kimseye sorulmaz. Köprünün her isteğinde (en çok 3 sn) yedi türün eşlenmemiş kartı kesin tek ad eşine bağlanır, yoksa (ya da birden çok eş / çelişen vergi numarası varsa) bizde açılır; SEBO'da silinmiş / pasif kart bizde de PASİF açılır, eski belge yine gelir. Bekleyen kart kalmayınca durum "ikiz"e döner; sonra gelen yeni SEBO kartı da aynı yoldan açılır.
  - **Kullanıcı:** yalnız adı taşıyan, girişi kapalı kayıt açılır (parola yok, rol yok, `is_active=0`). SEBO'nun ADMIN'i bizdeki yönetici hesaba kendiliğinden bağlanmaz.
  - **Birim:** stok kartı SEBO birimiyle açılır. Hareketi olmayan eski kartın birimi SEBO'ya göre düzeltilir; hareketi olan karta dokunulmaz, Özet'te listelenir (eski miktarlar bozulmasın).
  - **Adı okunmamış kart** uydurulmaz; Özet'te "adı gelmemiş" olarak bekler, ad gelince kendiliğinden açılır.
  - **Soru yalnız kopmadan sonra:** köprü "çalış" iken 210 saniyeden uzun sustuysa ya da ajan bağlantı hatası verdiyse, bağlantı geri geldiğinde o arada ve dönüşten sonraki 20 dakikada ilk kez görünen ve kesin eşi olmayan kartlar Özet'te tek liste, tek onayla sorulur. Elle eşlenen / kaldırılan kart bir daha kendiliğinden bağlanmaz.
  - **İz ve geri alma:** açılan her kart bağ notu + audit taşır, tür sekmesinde "Kendiliğinden açılan / eşlenen" süzgeciyle bulunur. Durdur / Başlat düğmesi Özet'te (yalnız yönetici). Durum `sebo_sync_state` içinde `oto:` satırlarında tutulur; yeni tablo yok, SEBO'ya yazma değişmez.
- Pasif yerel kart yeni eşlemeye seçilemez. Her ekle/değiştir/kaldır audit'e (`sebo_esleme`).

## 4. Köprü ucu ve anahtar

- `sebo_kopru.php`: yalnız POST + JSON. Başlıklar `X-Sebo-Zaman`, `X-Sebo-Sayac`, `X-Sebo-Imza`.
- İmza: `HMAC-SHA256(anahtar, "sebo-kopru-v1\n<zaman>\n<sayac>\n" + sha256(gövde))`. Zaman penceresi ±300 sn; sayaç kesin artan (tekrar = 409). İmza sayaçtan ÖNCE denetlenir.
- Anahtar DB'de tutulmaz: yalnız tuz tutulur, anahtar `HKS_CRED_KEY`'den türetilir. `HKS_CRED_KEY` yoksa `config/local.php`'de ≥32 karakter `SEBO_KOPRU_ANAHTAR` tanımlanır. Anahtar Köprü sekmesinde "Anahtar üret" ile BİR KEZ gösterilir; yeniden üretmek eskisini geçersiz kılar.
- Ajan her turda önce nabız atar; site `dur` diyorsa ajan Firebird'e HİÇ dokunmaz. Çalıştır/Durdur/Tam yeniden oku yalnız yöneticinin Köprü sekmesinden.

## 5. Ajan + SEBO Köprü programı (`tools/sebo_kopru/`, Köprü sekmesinden zip olarak indirilir)

- **v650 — SEBO Köprü programı (sahip isteği):** kullanıcı yalnız zip'i açıp `SeboKopru.vbs`'ye çift tıklar. `program/kopru_arayuz.ps1`
  (Windows PowerShell 5.1 + WinForms; yönetici hakkı ve ek kurulum GEREKMEZ) tek pencerede şunları yapar:
  - İlk açılışta **program şifresi** belirlenir (PBKDF2, rastgele tuz; 5 yanlış → 30 sn bekleme). Sonraki her açılışta şifre sorulur.
    "Şifremi unuttum" = ajan durur, sırlar silinir, yeni şifre (Firebird/PHP seçimleri korunur).
  - Kendini `%LOCALAPPDATA%\SeboKopru\uygulama`'ya kurar, masaüstü + Başlat menüsü kısayolu ("SEBO Köprü") koyar.
    Yeni paket aynı yolla açılınca şifre sorulur, ajan durdurulur, dosyalar güncellenir, ajan yeniden başlar (eski paket yeniyi ezmez).
  - **1 · Kurulum:** Firebird istemcisini (`fbclient.dll`) kayıt defteri/servis/Program Files'tan bulur (64 bit öne), PE başlığından mimarisini
    okur; aynı mimaride PHP 8.3 NTS'yi `downloads.php.net`'ten indirip `%LOCALAPPDATA%\SeboKopru\php`'ye açar, yalnız gereken 4 eklentiyle
    `php.ini` yazar (`PHPRC` ile yalnız o okunur). Sistemdeki VC++ çalışma kitaplığı < 14.29 ya da yoksa `vcruntime140*.dll` python.org gömülü
    paketinden PHP klasörüne kopyalanır. `php -r` ile sürüm + eklentiler (pdo_firebird, curl, openssl, mbstring) doğrulanır. İnternet yoksa
    "Zip dosyasından kur". Firebird istemcisinin klasörü ajan sürecinin PATH'ine eklenir (dll kopyalanmaz).
  - **2 · Ayarlar:** site adresi (paketten gelir), köprü anahtarı, Firebird sunucusu/port, FDB yolu (Gözat; `\\ağ` yolu reddedilir),
    kullanıcı, parola. "Kaydet ve bağlantıyı dene" = `ajan.php --dene`.
  - **3 · Çalıştır:** Başlat / Durdur (önce `DUR` bayrağı, 20 sn'de kapanmazsa onayla zorla) / Yeniden başlat; ajan durumu, site komutu
    (`canli.json`) ve günlüğün son satırları 2 sn'de bir yenilenir. **Arka plana al** = pencere kapanır, ajan (`php-win.exe`) çalışır.
    **v651 (pencere "Yanıt Vermiyor"da kalıyordu):** Başlat / Durdur pencereyi BEKLETMEZ (Start-Sleep ve 20 sn'lik bekleme döngüsü
    düğmelerden çıktı; durdurma durumu `$Script:Durdurma` ile zamanlayıcıda izlenir, 20 sn sonra bir kez "zorla kapatılsın mı" sorulur).
    2 sn'lik yenileme dosya yollarını denetlemez (`Hazir-Mi` yalnız açılışta, sekme değişince, kayıtta, Başlat'ta) ve pencere açmaz
    (ajanın erken kapanma nedeni etikete yazılır); zamanlayıcı yeniden girişe kapalı, düğmeler `Guvenli` sarmalayıcısında.
    Program kendi günlüğünü `arayuz.log`'a yazar (3 · Çalıştır › "Program günlüğünü göster"); ayrı iş parçacığındaki **donma bekçisi**
    nabız 6 sn gelmezse `DONMA: … son adım: …` satırı yazar. Ağ yolundan seçilen `fbclient.dll` (ve yanındaki dll'ler)
    `%LOCALAPPDATA%\SeboKopru\fbistemci`'ye kopyalanır.
    **v652:** sahadaki günlük donmayı "Başlat: php-win.exe açılıyor" adımında gösterdi (sır çözme / süreç açılışı). Artık sırların
    DPAPI ile çözülmesi ve `Process.Start` ayrı iş parçacığında (`Surec-Arkada` + `$Script:SurecIsi`; `Php-Calistir` de aynı yoldan)
    yapılır; her adım süresiyle `arayuz.log`'a yazılır ("sırlar çözüldü (N ms)", "işlem açıldı (işlem X, N ms)"), ekranda
    "Ajan başlatılıyor… (N sn) · şu an: <adım>" görünür. "Arka plana al" başlatmanın bitmesini `DoEvents` ile bekler (en çok 60 sn).
  - İsteğe bağlı "oturum açılınca başlat" = Başlangıç klasörüne `SeboKopru.vbs /arkaplan` kısayolu (pencere/şifre yok; yalnız başlatır).
- **Sırlar:** köprü anahtarı ve Firebird parolası `arayuz.json`'da Windows DPAPI (CurrentUser) ile şifreli; `ayar.php`'ye YAZILMAZ.
  Program ajanı başlatırken `SEBO_KOPRU_ANAHTAR` / `SEBO_FB_PASS` ortam değişkenleriyle verir (`ajan_ayar_yukle` ortamı dosyaya tercih eder).
- `ayar.php` (repo DIŞI, `%LOCALAPPDATA%\SeboKopru`): site adresi, Firebird host/port/veritabanı yolu-alias/kullanıcı. Elle yazılmış eski
  `ayar.php` (anahtar + pass içinde) da çalışır. Eski `baslat.vbs` / `durdur.bat` / `durum.bat` / `dene.bat` kaldırıldı (program yapıyor);
  komut satırı `php ajan.php --dene | --bir-kez | --durdur | --durum` duruyor.
- Ajan tek kopya (kilit dosyası), her turda `canli.json` (zaman, site komutu, hata; sır yok) yazar; ayar hatası da `ajan.log`'a düşer.
- Tur: 60 sn (durdurulmuşken 120 sn nabız). Değişmeyen tür gönderilmez; günde bir ya da istekte tam okuma (SEBO'da silinen kartı yakalar). Hata → artan bekleme (30 → 600 sn) + siteye hata kaydı.
- Test: `php scripts/sebo_kopru_arayuz_smoke.php` (statik; `SEBO_PWSH=/yol/pwsh` verilirse arayüzsüz fonksiyonlar
  `scripts/_sebo_kopru_arayuz_testi.ps1` ile gerçekten çalışır — PowerShell'in yazdığı `ayar.php`'yi ajan PHP'si okur). WinForms penceresi
  Linux'ta çalıştırılamaz: ekran testi Windows'ta yapılır.

### Gizlilik — gerçekçi sınır

- Pencere, görev çubuğu simgesi, tepsi simgesi yoktur; kullanıcının kendi klasöründen çalışır.
- Siteden çalıştırma/durdurma yalnız yönetici rolündedir; diğer kullanıcılar Köprü sekmesini görmez.
- **Sunucunun yöneticileri** Görev Yöneticisi'nde `php-win.exe` sürecini görebilir ve kapatabilir; bu engellenemez ve engellenmeye çalışılmamalıdır (gizleme yazılımı kötü amaçlı yazılım gibi algılanır). Ajan yalnız okur, sunucuda port açmaz.

## 6. Test

```bash
php scripts/sebo_ana_esleme_smoke.php       # SEBO ana sistem: kendiliğinden açma, birim, kopma sonrası soru, geri alma
php scripts/sebo_kopru_smoke.php            # şema, anahtar, imzalı uç, ajan uçtan uca (sahte SEBO), eşleme kuralları, yetki kapıları, statik değişmezler
php scripts/migrate_panel_smoke.php         # SEBO Köprüsü kartı
php scripts/muhasebe_rol_smoke.php          # sebo_esleme = Gör + Düzenle, varsayılan kapalı
php scripts/sebo_adaptor_smoke.php
php scripts/sebo_firebird_sentetik_smoke.php
```

Gerçek SEBO kopyasında doğrulandı (2026-12-12): kart sayıları cari 233 · stok 118 · ambalaj 27 · palet 23 · şube 2 · kullanıcı 9; palet fişlerinde kullanılan: müşteri 53 · müstahsil 63 · stok 35 · ambalaj 24 · palet 20 · şube 1 · kullanıcı 5.

## 7. Sahipten beklenenler

1. Sunucuda Firebird kullanıcı adı/parolası (SEBO'nun kullandığı ya da salt okunur ayrı hesap) ve veritabanı yolu/alias'ı — yalnız ajanın `ayar.php` dosyasına yazılır.
2. Canlı sitede `HKS_CRED_KEY` tanımlı değilse `SEBO_KOPRU_ANAHTAR`.
3. ~~Faz 2 için GO~~ — verildi (2026-12-13), bkz. `docs/SEBO_FAZ2_PALET.md`.
