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
- Pasif yerel kart yeni eşlemeye seçilemez. Her ekle/değiştir/kaldır audit'e (`sebo_esleme`).

## 4. Köprü ucu ve anahtar

- `sebo_kopru.php`: yalnız POST + JSON. Başlıklar `X-Sebo-Zaman`, `X-Sebo-Sayac`, `X-Sebo-Imza`.
- İmza: `HMAC-SHA256(anahtar, "sebo-kopru-v1\n<zaman>\n<sayac>\n" + sha256(gövde))`. Zaman penceresi ±300 sn; sayaç kesin artan (tekrar = 409). İmza sayaçtan ÖNCE denetlenir.
- Anahtar DB'de tutulmaz: yalnız tuz tutulur, anahtar `HKS_CRED_KEY`'den türetilir. `HKS_CRED_KEY` yoksa `config/local.php`'de ≥32 karakter `SEBO_KOPRU_ANAHTAR` tanımlanır. Anahtar Köprü sekmesinde "Anahtar üret" ile BİR KEZ gösterilir; yeniden üretmek eskisini geçersiz kılar.
- Ajan her turda önce nabız atar; site `dur` diyorsa ajan Firebird'e HİÇ dokunmaz. Çalıştır/Durdur/Tam yeniden oku yalnız yöneticinin Köprü sekmesinden.

## 5. Ajan (`tools/sebo_kopru/`, Köprü sekmesinden zip olarak indirilir)

- Taşınabilir PHP 8.3 x64 NTS + `fbclient.dll`; yönetici hakkı gerekmez. Kurulum adımları `tools/sebo_kopru/BENIOKU.md`.
- `ayar.php` (repo DIŞI, `.gitignore`'da): site adresi, anahtar, Firebird host/port/veritabanı yolu-alias/kullanıcı/parola.
- `baslat.vbs` → `php-win.exe` penceresiz; tek kopya (kilit dosyası). `durdur.bat`, `durum.bat`, `dene.bat` (bağlantı denemesi).
- Tur: 60 sn (durdurulmuşken 120 sn nabız). Değişmeyen tür gönderilmez; günde bir ya da istekte tam okuma (SEBO'da silinen kartı yakalar). Hata → artan bekleme (30 → 600 sn) + siteye hata kaydı.

### Gizlilik — gerçekçi sınır

- Pencere, görev çubuğu simgesi, tepsi simgesi yoktur; kullanıcının kendi klasöründen çalışır.
- Siteden çalıştırma/durdurma yalnız yönetici rolündedir; diğer kullanıcılar Köprü sekmesini görmez.
- **Sunucunun yöneticileri** Görev Yöneticisi'nde `php-win.exe` sürecini görebilir ve kapatabilir; bu engellenemez ve engellenmeye çalışılmamalıdır (gizleme yazılımı kötü amaçlı yazılım gibi algılanır). Ajan yalnız okur, sunucuda port açmaz.

## 6. Test

```bash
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
