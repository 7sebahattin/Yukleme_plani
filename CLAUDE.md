# Asya Fresh — Claude Code Proje Hafızası

## Project Summary

PHP 8 + MySQL tarım ihracat operasyon yönetim sistemi. Mobil öncelikli, PWA kurulabilir.
Çerçeve yok — saf PHP, vanilla JS; ortak `assets/style.css` / `assets/app.js` ile gerektiğinde sayfaya özel CSS/JS dosyaları.

**Canlı:** `asya.scai.tr` (2026-09-27'den beri) · **Test:** `test.scai.tr` (ayrı DB; eski `nuverna.derspros.com.tr` artık kullanılmıyor)  
**Ana Dal:** `main` (özellik dalları PR ile merge edilir)  
**SW Cache:** `yukleme-plani-v681` (sw.js — değişiklikte artır; `config/helpers.php`'deki `APP_SURUM` ile aynı sayıda tut)

## Modül Skill'leri (ayrıntılı kurallar)

Sürüm sürüm modül kuralları token tasarrufu için `.claude/skills/<ad>/SKILL.md` altına taşındı (içerik kelimesi kelimesine aynı). Bir modülün dosyasına dokunmadan ÖNCE ilgili skill'i yükle (Skill aracı) — içinde "Değiştirmeden önce oku" tuzakları ve "Test:" komutları var. Yeni modül kuralı eklerken ilgili skill'e yaz, CLAUDE.md'yi şişirme.

| Skill | Kapsam |
|---|---|
| `hizli-maliyet` | Hızlı Maliyet / Hızlı Hesapla |
| `mail-merkezi` | Mail Merkezi (v678 webmail: klasörler, şirket içi hesaplar (yalnız yönetici ekler, `mail.read`'li herkes görür), IMAP'a yansıyan işlemler, yazma; çeviri YOK) |
| `ekran-kilidi` | Masaüstü Ekran Kilidi / PIN |
| `rol-yonetimi` | Rol Yönetimi ve Rol Matrisi |
| `pdks-hakedis` | PDKS — Çavuş Ücreti, Hakediş, Mesai Özeti |
| `pdks-kiosk-kart` | PDKS — Kiosk, Kartlar, Mesai Detayı |
| `pdks-fis-excel` | PDKS — Fiş Excel Yükleme |
| `maliyet-modulu` | Maliyet Hesabı Modülü (detaylı) |
| `beyan-hks` | Beyanlar ve Beyan→HKS Bildirimi |
| `hal-kayit-hks` | Hal Kayıt (HKS) — halkayit/ |
| `siparis-sevkiyat` | Siparişler (OGL), Cari Döküm, Ürün Siparişleri |
| `hesap-modulu` | Hesap Modülü (personel masrafı) |
| `excel-export` | Excel İndir — CSV + XLSX |
| `db-yedekleri` | Veritabanı Yedekleri |
| `bottomnav` | Mobil Alt Çubuk (bottomnav) |
| `gunluk-uretim` | Günlük Üretim — işlenen mal + işçi başı verim (v507) |
| `cari-modulu` | Cari İşlemler (cari_*; ledger, tahsilat/virman, ekstre) |
| `stok-modulu` | Stok (muhasebe; stok_*; INSERT-only defter, ortalama maliyet, tanımlar) |
| `fatura-modulu` | Fatura (satış/alış faturası, müstahsil, irsaliye, sipariş fişi; fatura_*; dönüşüm, kalan, tanımlar, yazdır) |
| `kasa-modulu` | Kasa (kasa_*; nakit kasa + banka hesabı, INSERT-only defter, tahsilat/tediye/virman, cari bağı, yazdır) |
| `cek-senet` | Çek-Senet (cek_*/senet_*/ceksenet_*; alınan/verilen çek + senet, durum makinesi, bordro, ortalama vade) |
| `depo-yonetimi` | Depo Tanımları (v574; depolar/depo_kullanicilar/depo_eski_adlar/depo_ayar; eski depo+veri ESKİ defteri, geçiş, kullanıcı ataması) |
| `kullanici-ayarlari` | Kullanıcı Ayarları grubu (şifre değiştirme, kişisel ajanda, kullanıcı tercihleri; v574) |
| `whatsapp-modulu` | WhatsApp ortak altyapı (v681: Evolution Senkron + Chrome eklentisi KALDIRILDI/410; kalan AI anahtarı + `whatsapp_core` + `AIParserService`) |
| `buyuk-harf` | Türkçe BÜYÜK HARF kuralı (v624; varsayılan-açık istemci + `config/buyuk_harf.php` + istisnalar + sabitler) |
| `tasarim-sistemi` | **TASARIM DİLİ + görsel kontrol** (v653): belirteçler, bileşenler, mobil kart tablo `table.tablo-kart`, telefon kuralları, `scripts/tasarim_render.php` + `scripts/_tasarim_kontrol.js` — her yeni/değişen EKRANDA kod yazmadan önce yükle |
| `invoice-arsiv` | Invoice Hazırla (v647; A4 ihracat invoice editörü + `invoices` arşivi + GİB e-fatura PDF'inden doldurma, `invoice_*`) |
| `wa-dinleyici` | WhatsApp Beyan + Otomatik Dinleyici (v677 Faz 1, v681 tek sayfa + SEBO Köprü › 4 · WhatsApp; `tools/wa_dinleyici` whatsapp-web.js → imzalı uç → inceleme kuyruğu; WhatsApp'a hiçbir şey göndermez, beyan taslağı açmaz) |

---

## Dosya Haritası (modül bazlı)

Kök `*.php` = sayfa; `config/` = çekirdek; URL'ler sabittir (sayfa taşınmaz/bölünmez).

| Modül | Sayfalar (kök) | Çekirdek (`config/`) | Varlıklar | Test (`scripts/`) |
|---|---|---|---|---|
| Çekirdek / altyapı | `index` · `login` · `logout` · `depo_sec` · `migrate` (admin şema paneli) · `sw.js` · `manifest.json` | `db` (PDO + auto-migration) · `auth` · `helpers` (render_header/footer, sidebar, bottomnav, csrf_check, audit_log_event, can) · `calc` · `calc_helper` · `print_helpers` · `xlsx_export` · `sifre_onay` (v464, giriş şifresiyle onay) | `style.css` (TEK CSS) · `app.js` (TEK JS) · `nav-icons/` · `print_base.css` | `rol_kapilari_smoke` · `bottomnav_*` · `export_menu_*` · `suggest_list_smoke` |
| Yükleme / Çıkma | `records` · `cikmalar` · `record_create/edit/view/delete/durum` · `cikma_create` · `_form` · `print_loading` · `records_bulk_print` · `record_excel_template` · `excel_ornek_palet` · `api_kalan` · `api_templates` · `api_etiket_foto` · `api_tanim_ekle` · `cikma_report_toggle` | `calc` · `material_stock_helpers` | `kalan.js` · `templates/excel/` | `record_excel_smoke` |
| Günlük X/Z rapor | `daily_report_create/view/archive` · `print_daily` | — | — | — |
| Kantar (Mal Kabul) | `kantar` · `kantar_create/edit/view/delete/foto` · `_kantar_form` · `kantar_raporu` · `kantar_report_toggle` | `kantar_kaynak` (v612: öneriler cari/stok/operasyon tanımları/depolar'dan, TEK okuma yardımcısı; eski tanım tablosuna yazma YOK) | `kantar-combo.js` | `kantar_kaynak_smoke` (`.php` + `.js`) |
| Stok / Malzeme | `stok` · `malzeme_stok` · `malzeme_stok_islem/import/rapor` · `malzeme_hareketleri` · `malzeme_stok_tehis` · `api_bulk_material` | `material_stock_helpers` | — | `test_material_stock_helpers` |
| Beyan + HKS köprüsü | `beyanlar` · `beyan_view/create/edit/delete/parse/eslestir/bulk_save` · `_beyan_liste` · `api_beyan_bildirim` · `beyan_bildirim_tani` | `helpers` (`beyan_*`, `bb_*`) | — | `beyan_bildirim_smoke` · `beyan_ui_smoke` · `beyan_js_smoke.js` |
| Hal Kayıt (HKS) | `halkayit/index.php` (panel, iframe) · `app.php`/`app.html` (SPA) · `api.php` (JSON) · `taslak_lib.php` (TASLAK YAZMANIN TEK YOLU) · `kisi_havuzu_lib.php` (karşı taraf ek bilgisi: sıfat/doğum/cep) · `cari_kisi_lib.php` (v621: Kişi Seç = CARİ liste, `cari_kisiler`/`cari_kisi_kaydet`, kapı `hks_cari_kisi_izin`) · `dogum_deney_lib.php` + `dogum_deney.php` (doğum tarihi biçim deneyi, admin) · `rusum_borc.php` + `rusum_borc_lib.php` (v567/v568 Rüsum Borcu: bildirimlerdeki `RusumMiktari` günlere toplanır, son ödeme = tahakkuk+5 iş günü HESAPLANIR, ödendi elle (tek ya da TOPLU) `hks_kv`'ye işaretlenir; HKS'te borç servisi YOK — resmî borç değil; v568: ana ekran sağ üst kartı `rusum_ozet` ucu + son sorgu önbelleği) · `tekrar_gonder_lib.php` (Gönderilenler → Tekrar gönder, salt okunur) · `hks_soap.php` · `config.php` · `db.php` · teşhis: `tani.php` · `opcache_reset.php` · `endpoint_test.php` · `.htaccess` (include-only PHP kapalı) | — | `halkayit/*.js` (qrcode/jspdf/html2canvas) | `hks_*_test.php` · `hks_cari_kisi_smoke` · `hks_kisi_havuzu_smoke` · `hks_dogum_deney_smoke` · `hks_tekrar_gonder_smoke` · `hks_kisi_pencere_smoke.js` · `hks_gonderilenler_smoke.js` · `hks_rusum_borc_smoke` (`.php` + `.js`, render: `hks_rusum_borc_render.php`) · `hks_rusum_kart_smoke.js` |
| Hesap | `hesap` · `hesap_liste/kayit/durum/muhasebe/personel/yazdir/export/sil/dosya/dosya_sil` · `hesap_muhasebe_fis_pdf` · `hesap_config` | `hesap_calc` · `hesap_pdf` | `hesap.css` · `hesap.js` | `hesap_smoke` · `hesap_ui_smoke` · `hesap_izolasyon_smoke` · `hesap_pdf_smoke` |
| Maliyet | `maliyet` · `maliyet_form/view/sil/alanlar/sablon/ambalaj` · `_maliyet_row` · `api_maliyet_link` | `cost_calc` · `cost_link` | `maliyet.css` · `maliyet.js` | `cost_link_smoke` |
| PDKS / Personel / Çavuş | `personel*` · `isci_kartlari` · `isci_tipleri` · `gunluk_*` (+ `gunluk_fis_yukle` · `_fis_onizle`) · `cavus*` · `mesai_*` · `manuel_cikis` · `giris_cikis` · `pdks_nfc_test` · `ters_kart*` · `cavus_fis_geri_al` · `cavus_fis_rapor` (v464) · `puantaj_cizelgesi` + `_yazdir` (v552, aylık puantaj: Personel/Günlük İşçi sekmeleri, salt okunur; mantık `config/puantaj_cizelgesi.php`, yetki `monthly_timesheet`; **v553:** Personel sekmesinde elle gün işareti D/İ/Ü/R/T — tablo `puantaj_isaretler` (şema `config/puantaj_isaret.php`, yalnız migrate.php › "Puantaj İşaretleri" kartı; yoksa arayüz gizli), TEK yazma ucu `puantaj_isaret_kaydet.php` (POST+CSRF+audit `puantaj_isaret`), yeni `monthly_timesheet.edit` yetkisi eski rollere OTOMATİK açılmaz (`legacy_actions`); işaret otomatik X/! hücresini ezer ve çalışılan gün/saat/eksik/"o gün çalışan"dan düşer) **v554:** üçüncü sekme **Puantaj Girişi** (`sekme=giris`; `employees`/PDKS/hakediş ile İLİŞKİSİZ): kullanıcının kendi kişileri için bağımsız tablolar `puantaj_giris_kisiler`/`puantaj_giris_gunler` (şema `config/puantaj_giris.php` + ekran `config/puantaj_giris_ui.php`, yalnız migrate.php › "Puantaj Girişi" kartı; yoksa sekme yalnız yöneticiye kurulum notuyla görünür), kodlar X/Y(½)/D/İ/Ü/R/T, TEK yazma ucu `puantaj_giris_kaydet.php` (POST+CSRF+audit `puantaj_giris`, audit'e kişi adı yazılmaz), kapı `monthly_timesheet.edit` (kaynak izni gerekmez); edit yetkisi + tablo hazırsa varsayılan sekme budur) **v555:** Puantaj Girişi İLK/varsayılan sekme; içinde [Puantaj] [Kişiler] görünümü (`gorunum=kisiler`: düzenle/pasif/KALICI sil `kisi_sil`/toplu `kisi_toplu`, "Excel'den ekle" `config/puantaj_giris_excel.php` = önizleme→ekle, diske kaydetmez, ≤2 MB/500 satır, şablon `?sablon=1`) ve çoklu kişi×gün toplu atama `gun_toplu_sec` (eski `gun_sutun` UI'dan çıktı); ad sütunu (`th.pc-isim`) açık genişlik + `<col>`, testte görünürlük ölçümü **v556:** ad sütunu kaybolma KÖK NEDENİ = sınıf adı `pc-ad`'ın EasyList genel süzgecinde (`##.pc-ad`) olması (reklam engelleyici th'leri `display:none` yapıyordu) → sınıflar `pc-isim*`/`pk-isim`/`data-isim` oldu (KURAL: sınıf/kimlik/data-* adında `ad`/`ads`/`advert`/`sponsor`/`banner` parçası KULLANMA), `.pc-grid th.pc-isim{display:table-cell!important}` + `puantaj_cizelgesi.js` bekçisi (sütun görünmezse uyarı bandı + kişi listesi; otomatik 'bugüne kaydır' yalnız taşma + sticky doğrulanınca), testler `puantaj_cizelgesi_smoke.js` v556 bloğu (+ `PCZ_MUTASYON=1` mutasyonu) ve gerçek PHP uçlu `puantaj_giris_e2e_smoke.js` **v562 (Puantaj Girişi «bağlı çavuş»):** kişiye `puantaj_giris_kisiler.cavus_id` (→ `foremen.id`, YALNIZ OKUNUR; hakediş/PDKS'e etkisi yok; ad kopyalanmaz) — kolon yalnız migrate.php › "Puantaj Girişi" kartıyla (`pg_migrate` ALTER ADD COLUMN, idempotent) eklenir; kolon yokken arayüzde hiçbir çavuş alanı çizilmez (`pg_cavus_kolon_var`). Pasif çavuş seçilemez (bağlı kişide görünür kalır); kişi ekle/düzenle `cavus_id`, toplu bağlama `kisi_cavus`, `?cavus=` süzgeci (''/yok/id), Excel «Çavuş» sütunu ad eşleşirse bağlar (eşleşmezse kişi çavuşsuz eklenir), dışa aktarım/yazdırmada Çavuş sütunu; **v565:** Puantaj ızgarasının sol-üst «Kişi (n)» hücresinde «Çavuş seç…» kutusu (`select[data-pg-cavus-sec]`; seçenekler çizelgedeki AKTİF kişilerin çavuşları + sayı + Çavuşsuz; seçince seçim YALNIZ o çavuşun kişileri olur, «Çavuş seç…» seçimi kaldırır; satırlarda `data-cavus`; başlık satırı 41px kalır) ve testleri `puantaj_giris_cavus_smoke.js` **v619 (sahip kararı):** «gayri resmi / göstermelik» ibaresi ekrandan, yazdırmadan ve Excel/CSV'den KALKTI (`PG_BILGI_METNI` yok; geri ekleme). Kişiye **IBAN** (`puantaj_giris_kisiler.iban` VARCHAR(34), boşluksuz büyük harf; yalnız migrate.php › "Puantaj Girişi" kartı `pg_migrate`) — doğrulama `pg_iban_dogrula` (ISO 13616 mod-97, TR = 26 karakter), gösterim 4'lü grup `pg_iban_goster`; YALNIZ Kişiler listesi (Görev ile Bağlı çavuş arası; mobil kartta «IBAN:» satırı), kişi ekle/düzenle penceresi, Excel/CSV dökümü (Görev · IBAN · Çavuş) ve Excel'den ekle (geçersiz IBAN → kişi IBAN'sız eklenir) — Puantaj ızgarası/yazdırmada YOK, ızgaradan düzenleme IBAN göndermez. Kapı `pg_iban_can()` = `monthly_timesheet.iban` (Roller › Aylık puantaj çizelgesi › «IBAN gör / düzenle»; VARSAYILAN KAPALI, `legacy_actions`'ta yok, yönetici hep açık); yetkisiz istekte `iban` alanı 403. Audit'e IBAN DEĞERİ yazılmaz (`iban_var`/`iban_degisti`). Test: `puantaj_giris_iban_smoke` (`.php` + `.js`) **v620 (sahip kararı, GO verildi):** kişiye kimlik bilgileri `tc` VARCHAR(11) · `dogum_tarihi` DATE · `cinsiyet` VARCHAR(1) (K/E) · `medeni_hal` VARCHAR(10) (bekar/evli/bosanmis/dul) — yalnız migrate.php › "Puantaj Girişi" kartı (`pg_migrate`); mantık `config/puantaj_giris_kimlik.php` (TC mod-11 + ilk hane ≠ 0; doğum GG.AA.YYYY / ISO / Excel seri no, 1900..bugün). YALNIZ Kişiler (liste + pencere + Kişiler Excel/yazdır + Excel güncelleme listesi) — puantaj ızgarası/yazdırma/Excel'de YOK. Kapı `pg_kimlik_can()` = `monthly_timesheet.kimlik` (VARSAYILAN KAPALI); kimlik alanı yetkisiz istekte 403; audit'e DEĞER yazılmaz (`kimlik_alanlari`/`kimlik_degisen`). Kişiler ekranında **Excel indir** (`gorunum=kisiler&csv|xlsx`) + **Yazdır** (`puantaj_cizelgesi_yazdir.php?gorunum=kisiler`) — kapı `pg_kisi_disa_can()` = `monthly_timesheet.kisi_disa` (VARSAYILAN KAPALI; Excel ayrıca `reports.export`). Kişiler listesinde **ID** sütunu. "Excel'den ekle / güncelle" penceresi: **Güncelleme listesi** (`?sekme=giris&guncelleme=1`; kayıtlı AKTİF kişiler + ID; edit + kisi_disa + reports.export) ve **Boş şablon**; yüklemede ID'li satır o kişiyi GÜNCELLER (yalnız dosyada olan sütunlar; boş hücre = temizle; hatalı IBAN/kimlik/eşleşmeyen çavuş = eski değer kalır), ID'siz satır yeni kişi ekler, bilinmeyen ID atlanır (`id_yok`; asla eklenmez). Test: `puantaj_giris_kimlik_smoke` (`.php` + `.js`) **v623:** ≥768px'te ızgara ekrana SIĞDIRILIR (`puantaj_cizelgesi.js` `sigdir()`: yükseklik = pencere − ızgaranın üstü − altındaki içerik; sayfa değil tablo kayar); Puantaj Girişi seçim çubuğu (`#pgCubuk`) açılınca tablo kısalır, çubuk tablonun ALTINDA durur (son satırların üstüne binmez). Test: `puantaj_grid_sigdir_smoke.js` | `pdks*.php` (`pdks`, `pdks_fis` (v446), `pdks_gunluk`, `pdks_hakedis`, `pdks_cari`, `pdks_rapor`, `pdks_faz8*`, `pdks_faz9d`, `pdks_ters`) | `pdks.css` · `pdks.js` · `print_pdks.css` · `ters_kart.js` · `puantaj_cizelgesi.css/js` · `print_puantaj_cizelgesi.css` | `pdks_*_smoke` · `puantaj_cizelgesi_smoke` (+ `_puantaj_cizelgesi_harness.php`, `puantaj_cizelgesi_smoke.js`) |
| Günlük Üretim | `gunluk_uretim` · `gunluk_uretim_yukle` | `uretim` | `uretim.css` · `uretim.js` · `chart.umd.min.js` | `uretim_smoke` |
| Raporlar | `reports` · `raporlar` · `rapor_malzeme` · `rapor_yazdir` · `kantar_raporu` | `xlsx_export` | — | `rapor_malzeme_xlsx_smoke` |
| Siparişler | `siparisler` · `siparis_view/yukle/kaydet/pkl/belge/dosya/zip/beyan_bagla/ayarlar/yazdir/cari` (v627: `cari` = sekmeli rapor önizleme; `vade` 410 tombstone) · `siparis_push` (v634 Chrome bildirimleri ucu; kapı `siparis_push_kapi`) · `_siparis_liste` | `siparis_core` · `siparis_pdf` · `siparis_eslestir` · `siparis_pkl` · `siparis_beyan` · `siparis_yazdir` · `siparis_cari` (v569: tutarlar OGL iskontosu SONRASI; v627: devir + kapanış bakiyesi `siparis_cari_devir`, invoice kg'ı `siparis_cari_invoice_kg`) · `siparis_evrak` · `siparis_mail_oto` (v634 cron'dan göndericiden bağımsız mail taraması; `mail_sync_cron.php` çağırır) · `siparis_push` (v634 VAPID Web Push, yüksüz) | `siparis.css` · `siparis.js` · `siparis_yazdir.js` · `siparis_cari.css/js` (v627 sekmeli rapor) · `nav-icons/siparis.svg` · `templates/excel/pkl_v14_blank.xlsx` | `siparis_core_smoke` · `siparis_pdf_smoke` · `siparis_pkl_smoke` · `siparis_ui_smoke`(`.js`) · `siparis_gate_static_smoke` · `siparis_yazdir_smoke`(`.js`) · `siparis_pkl_mail_smoke` · `siparis_cari_smoke` · `siparis_denge_ui_smoke` (Cari sekmeleri) · `siparis_mail_oto_smoke` · `siparis_push_smoke` · `siparis_faturalar_smoke` (v635 Invoice › Faturalar: bir sevkiyat birden çok e-fatura, hks_kv `siparis_faturalar_<sid>`) |
| Mail Merkezi (v678 webmail; ŞİRKET İÇİ: hesapları yalnız yönetici ekler, `mail.read`'li herkes tüm aktif kutuları görür, işaretli kutular sipariş için otomatik taranır) | `mail` (üst hesap sekmeleri + klasör ağacı + liste + okuyucu/yazma) · `mail_hesaplar` (yalnız yönetici / `mail.admin`) · `mail_beyan_taslak` · `mail_ek` | `mail_core` · `mail_v2_sema` (yalnız migrate.php › "Mail Merkezi — Webmail (v2)" kartı) · `mail_webmail` (liste/sayaç/klasör ağacı + POST) · `mail_yaz` (yeni/yanıt/ilet, doğrudan gönder) · `mail_klasor` (okundu/yıldız/taşı/sil) · `mail_imap_yaz` (IMAP yazmanın TEK yeri) · `mail_imap` (salt okunur senkron) · `mail_sync` · `mail_outbox` · `mail_smtp` · `mail_view` · `mail_beyan` (çeviri `mail_translate` KALDIRILDI) | `mail.css` · `mail.js` | `mail_*_smoke` · `siparis_mail_sirket_smoke` · `mail_ui_smoke.js` (+ `mail_ui_render.php`) |
| Frugro Siparişler (v512 → v515 OGL eşi) | `frugro_siparis` (liste, 3 bölüm) · `frugro_view` (detay, 7 adım) · `frugro_pkl` · `frugro_invoice` · `frugro_yukle` (Order Log xlsx) · `frugro_kaydet` · `frugro_mail` · `frugro_ayarlar` · `frugro_yazdir` · `frugro_paylas` · `frugro_eml` · `frugro_zip` · `_frugro_liste` · `_frugro_mail_kart` · nav anahtarı `frugro` (Roller'de KENDİ satırı `siparis.frugro.*`; Frugro satırı öncesi kaydedilmiş rol OGL'den türetir — `role_frugro_derive`) | `frugro_core` (durum yazmanın TEK yolu `frg_durum_degistir`) · `frugro_ui` · `frugro_detay` · `frugro_pkl` · `frugro_invoice` · `frugro_mail` · `frugro_yazdir` · `frugro_wp` | `frugro*.css/js` · `nav-icons/frugro.svg` | `frugro_{core,ui,liste,detay,pkl,invoice,mail,gate_static}_smoke` · `role_frugro_matrix_smoke` · `frugro_liste_smoke.js` · `frugro_detay_smoke.js` · `frugro_ui_render` |
| Cari İşlemler (varsayılan yalnız admin; Roller'den `muhasebe.*` ile verilebilir (v550)) | `cari_kartlari` · `cari_fisler` · `cari_dekontlar` · `cari_tanimlari` · `cari_ekstre` · `cari_kaydet` (TEK yazma ucu, POST) (`cari_aktarim` v621'de 410 tombstone) · v626 **Logo Aktarım** `cari_logo_aktarim` (GET) + `cari_logo_kaydet` (POST; Logo Go Wings XML/zip → hazırlık alanı → cari kartlar; kapı `logo_cari_can`, varsayılan kapalı; v632 "Kasa / Banka" sekmesi: Logo banka hesapları + kasalar → kasa kartları, kapı `logo_kasa_can`; v632 "Stok kartları" sekmesi: dönem faturalarında kullanılan malzeme kartları → stok kartları, kapı `logo_stok_can`; v633 "Cari bakiye" sekmesi: 31.08 devir + 01.09 sonrası Logo fiş satırları → cari hareketleri + mutabakat, kapı `logo_bakiye_can`) | `cari_core` · `cari_ui` · `cari_hks` (v629 Kartlar › "HKS Bildirim" sekmesi, salt okunur; kapı `cari_hks_can` = `ui.cari.hks_bildirim`, varsayılan kapalı) · `logo_aktarim_sema` · `logo_xml` · `logo_cari` · `logo_kasa` · `logo_stok` (v632) · `logo_cari_bakiye` (v633) · `logo_aktarim_ui` | `cari.css` · `cari.js` · `logo_aktarim.css/js` | `cari_{core,gate_static,ui}_smoke` · `cari_ui_smoke.js` (gerçek PHP köprüsü) · `cari_hks_smoke` (`.php` + `.js`) · `logo_aktarim_smoke` · `logo_kasa_smoke` · `logo_stok_smoke` · `logo_bakiye_smoke` |
| Stok (muhasebe, varsayılan yalnız admin; Roller'den `muhasebe.*` ile verilebilir (v550); v524) | `stok_kartlari` · `stok_tanimlari` · `stok_kaydet` (TEK yazma ucu, POST) · fiş sayfaları `stok_giris/cikis/donusum_fisleri` + `transfer_fisleri` (giriş/çıkış/transfer/dönüşüm; cari dekont bağı `cari_hareket_ekle($kaynak)`) | `stok_core` · `stok_ui` | `stok.css` · `stok.js` | `stok_{core,gate_static,ui}_smoke` · `stok_ui_smoke.js` |
| Fatura (varsayılan yalnız admin; Roller'den `muhasebe.*` ile verilebilir (v550); v527) | `satis_faturalari` · `alis_faturalari` · `sevk_irsaliyeleri` · `alinan_siparis_fisleri` · `fatura_tanimlari` · `fatura_kaydet` (TEK yazma ucu, POST) · `fatura_cikti` (yazdır / liste xlsx-csv, GET) | `fatura_core` · `fatura_ui` | `fatura.css` · `fatura.js` | `fatura_{core,gate_static,ui}_smoke` · `fatura_ui_smoke.js` |
| Invoice Hazırla (v647; Fatura grubu, varsayılan yalnız admin; Roller'den `muhasebe.invoice_hazirla.{read,create,edit,delete}`) | `invoice_hazirla` (GET: liste/arama + A4 editör `?id`/`?kopya`/`?yeni`, `&yazdir=1`, `&ef=1`) · `invoice_kaydet` (TEK yazma ucu, POST: kaydet/sil/efatura_oku; yüklenen PDF diske KAYDEDİLMEZ) | `invoice_core` (tablo `invoices` yalnız migrate.php › "Invoice Arşivi" kartı; HTML beyaz liste, e-fatura ayrıştırma `invoice_efatura_coz`) | `invoice.css` · `invoice.js` · `assets/invoice/` (logo/kaşe/amblem) | `invoice_smoke` (+ `fixtures/invoice_efatura_segmentler.json`, `_invoice_ornek_pdf.php`, `_invoice_istek.php`) · `invoice_ui_smoke.js` (`_invoice_e2e_sunucu.js`, `invoice_ui_e2e_setup.php`) |
| Kasa (varsayılan yalnız admin; Roller'den `muhasebe.*` ile verilebilir (v550); v528) | `kasa_fisleri` · `kasa_tanimlari` · `kasa_kaydet` (TEK yazma ucu, POST) · `kasa_cikti` (kasa defteri yazdır / xlsx-csv, GET) | `kasa_core` · `kasa_ui` | `kasa.css` · `kasa.js` | `kasa_{core,gate_static,ui}_smoke` · `kasa_ui_smoke.js` |
| Çek-Senet (varsayılan yalnız admin; Roller'den `muhasebe.*` ile verilebilir (v550); v528) | `cek_dekontu` · `senet_dekontu` · `cek_tanimlari` · `cek_kaydet` (TEK yazma ucu, POST) · `cek_cikti` (bordro yazdır / liste xlsx-csv, GET) | `ceksenet_core` · `ceksenet_ui` | `ceksenet.css` · `ceksenet.js` | `ceksenet_{core,gate_static,ui}_smoke` · `ceksenet_ui_smoke.js` |
| Kullanıcı Ayarları (v574; kapı `muhasebe_sayfa_can`, varsayılan yalnız admin; **v575: `sifre_degistirme` oturumlu HERKESE açık** — `muhasebe_herkese_acik_sayfalar()`, Roller'de satırı yok, her rolde menü + mobil "Diğer" + ana sayfa kartı) | `sifre_degistirme` · `ajanda` (kişisel; tablo `ajanda_kayitlar` yalnız migrate.php › "Ajanda" kartı) · `kullanici_tercihleri` | `kullanici_ayar` · `ajanda_core` · `ajanda_ui` (v576 ay takvimi + hover baloncuğu) · `kullanici_tercih` (`kt_sil`) | `kullanici_ayar.css` · `kullanici_ayar.js` | `kullanici_ayar_smoke` (+ `kullanici_ayar_render.php`) · `ajanda_takvim_smoke.js` |
| WhatsApp ortak (v681: Evolution "WhatsApp Senkron" + Chrome eklentisi KALDIRILDI) | — (`whatsapp_yonetim` · `api_whatsapp_webhook` · `api_chrome_whatsapp` = 410) | `whatsapp_config` (yalnız AI_*) · `whatsapp_core` (ayar tablosu + `wa_ai_ayar_*`) · `AIParserService` · `chrome_whatsapp_bridge` (mesaj işleme hattı) | — | `chrome_whatsapp_bridge_smoke` |
| WhatsApp Beyan (v681: Veri Çek + Dinleyici TEK sayfa; kapı `whatsapp_sayfa_can`; Dinleyici = Roller › Operasyon satırı, varsayılan kapalı) | `whatsapp_beyan_aktar` (sekmeler Mesajlar · Dinleyici · Ayarlar) · `whatsapp_dinleyici` (302 → `?sekme=dinleyici`) · `api_whatsapp_dinleyici` (dinleyici ucu, HMAC; oturum/CSRF yok) | `whatsapp_beyan_ui` · `wa_dinleyici_core` (şema yalnız migrate.php › "WhatsApp Dinleyici" kartı; `wa_dinleyici_*`) · kapı `wa_dinleyici_can` (`role_permission_matrix`) | `wa_dinleyici.css` · `tools/wa_dinleyici/` (Node + whatsapp-web.js 1.34.8, dinleyici 1.1.0; Windows'ta SEBO Köprü › 4 · WhatsApp sekmesi kurar/çalıştırır) | `wa_dinleyici_smoke` (+ `_wa_dinleyici_sayfa_smoke`) · `wa_dinleyici_js_smoke.js` (+ `_wa_dinleyici_kopru.php`) · `sebo_kopru_arayuz_smoke` |
| SEBO Köprüsü (**v654: menüde KENDİ "SEBO" grubu** — `nav_muhasebe_gruplari()['sebo']`, sidebar/mobil Diğer/ana sayfada Operasyon'un hemen altında; Roller satırı `muhasebe_sebo`; yetki anahtarları değişmedi; Faz 1 + Faz 2 okuma; **Faz 3 (v653): yeni palet fişini SEBO'ya kontrollü gönderim — anahtar VARSAYILAN KAPALI**, hedef veritabanı adı = ajanın bağlı FDB adı olmadan yazılmaz; düzelt/sil/iptal YOK; **araç yükleme gönderimi** (SEBO'daki palet fişlerinden yükleme taslağı → `IHRACATYUKLEME`; ayrı anahtar `yukleme_acik` + içerik `ui.sebo.yukleme_gonder`, ikisi de VARSAYILAN KAPALI; palet fişine `YUKLEME_REF`'i SEBO tetikleyicisi koyar); **Faz 4: kabul testi ve izleme** — göstergeler + fark raporu, SEBO'ya yazmaz) | `sebo_gonderim` (taslak + "SEBO'ya gönder"; `muhasebe.sebo_gonderim.read/create/edit/delete` + içerik `ui.sebo.gonder`, hepsi varsayılan kapalı; Ayarlar yalnız admin) · `sebo_gonderim_kaydet` (TEK yazma ucu; Faz 4 pilot günlük sınırı `gunluk_sinir`) · `sebo_izleme` (Faz 4: kabul ölçütü, köprü/gönderim göstergeleri, fark raporu = gönderilen yük ↔ SEBO aynası, farkı açıkla (imzaya bağlı), durum uzlaştır; `muhasebe.sebo_izleme.read` + `.edit`, varsayılan kapalı) · `sebo_izleme_kaydet` (TEK yazma ucu) · `sebo_esleme` (`muhasebe.sebo_esleme.read` + `.edit`, varsayılan kapalı; Köprü sekmesi yalnız admin) · `sebo_esleme_kaydet` (TEK yazma ucu; v659 `oto_esle` = otomatik eşleme, çekirdek `config/sebo_oto_esleme.php`: aynı ad → bağ, yoksa cari/stok kartı açıp bağlar; şube/depo/kullanıcı açılmaz; içerik `ui.sebo.oto_esle` varsayılan kapalı) · `sebo_kopru` (ajan ucu, HMAC) · `sebo_palet_fisleri` (Faz 2 salt okunur palet fişi aynası, yalnız `muhasebe.sebo_palet_fisleri.read`, varsayılan kapalı) · `sebo_yukleme_fisleri` (ikinci modül: SEBO araç yüklemelerinin salt okunur aynası + ayrıntıda tutarlılık denetimi/palet fişi bağı; yalnız `muhasebe.sebo_yukleme_fisleri.read`, varsayılan kapalı; şoför TC/telefon/not OKUNMAZ) · `sebo_ihracat_faturalari` (v655 üçüncü modül: SEBO ihracat faturaları + maliyet dökümü A ürün/B ambalaj/C palet/D ortak, salt okunur ayna + tutarlılık + araç yükleme bağı; `muhasebe.sebo_ihracat_faturalari.read` + maliyet için içerik `ui.sebo.fatura_maliyet`, ikisi de varsayılan kapalı; GUNCE 'İF'; NOTLAR/PALET_REFLERI okunmaz) · `sebo_fatura_hazirla` (v656 adım 3: SEBO araç yüklemesinden YEREL ihracat faturası + A/B/C/D maliyet taslağı, SEBO kurallarıyla; SEBO'ya YAZMAZ; `muhasebe.sebo_fatura_hazirla.read/create/edit/delete`, varsayılan kapalı; ayrıntı `docs/SEBO_FATURA_HAZIRLAMA.md`) · `sebo_fatura_hazirla_kaydet` (TEK yazma ucu: olustur/kaydet/yenile/fiyat_oner/sil) · `sebo_alis_faturalari` (v656 dördüncü ayna: SEBO alış faturaları, SEBO "Alış Faturaları" listesinin sütunları + ayrıntıda satırlar/12 kurallı tutarlılık; salt okunur, yalnız `muhasebe.sebo_alis_faturalari.read`, varsayılan kapalı; GUNCE 'AF'; diğer ödemeler/kalan aynada YOK; ayrıntı `docs/SEBO_ALIS_FATURA.md`) · v657 muhasebe aynaları (salt okunur, her biri `muhasebe.<slug>.read` varsayılan kapalı; ayrıntı `docs/SEBO_MUHASEBE_AYNA.md`): `sebo_stok_giris_fisleri` (STOKGIRISFISI, GUNCE 'SG'; alış ile ORTAK çekirdek/ekran `sebo_alis_ui.php` › `sebo_alis_ekran($pdo,'stok_giris')`) · `sebo_kasa_fisleri` (KASAHAREKET kasa defteri, GUNCE 'KF'; devir + yürüyen bakiye yalnız tarih/kasa süzgecinde) · `sebo_cari_hareketler` (CARIHAREKET; cari bakiyeleri + `?cari=` ekstre, PARA BİRİMİNE GÖRE AYRI — SEBO dövizli belgede BORC/ALACAK döviz tutarıdır) · v658 ek aynalar (salt okunur, `muhasebe.<slug>.read` varsayılan kapalı; ayrıntı `docs/SEBO_EK_AYNALAR.md`): `sebo_satis_faturalari` (SATISFATURASI, GUNCE 'SF'; alış çekirdeğinin üçüncü türü `sebo_alis_ekran($pdo,'satis')`) · `sebo_cek_dekontu` (pozisyon = ilk dekont dışındaki EN SON hareket, yoksa PORTFÖYDE) · `sebo_dovizli_cari_fisleri` (toplam para birimine göre ayrı) · `sebo_stok_donusum_fisleri` · `sebo_transfer_fisleri` — son dördü ORTAK ekran `config/sebo_ek_ayna_ui.php` › `sebo_ek_ayna_ekran($pdo,$modul)` | `sebo_gonderim_core` (taslak, hazırlık, kuyruk, köprü ucu `gonderim_al/rezerv/sonuc`; modül bazlı `palet_fisi`/`arac_yukleme`) · `sebo_yukleme_gonderim_core` + `_ui` (araç yükleme taslağı/hazırlık/gönder + sekmeler) · `sebo_gonderim_ortak` (site + ajan ORTAK yük doğrulaması/karşılaştırma) · `sebo_izleme_core` (Faz 4; yalnız `sebo_izleme_aciklama` + fiş durumuna yazar) · `sebo_firebird_yazici` (YALNIZ ajan; `SeboPaletYazici` + `SeboYuklemeYazici`; `SEBO_YAZMA_SQL` = 4 INSERT, UPDATE/DELETE/DDL yok) · `sebo_kopru_sema` (yalnız migrate.php › "SEBO Köprüsü" kartı; Faz 3 tabloları `sebo_gonderim_fisleri/satirlari/ayar`, kuyruk `sebo_sync_jobs`; Faz 4 `sebo_izleme_aciklama`; Faz 2 tabloları `sebo_palet_fisleri`/`sebo_palet_detaylari`, `loading_pallets`'tan AYRI) · `sebo_kopru_core` · `sebo_palet_core` (GUNCE artımlı + tam okuma, `palet_tam_bitti` sayım güvenliği) · `sebo_yukleme_core` (aynı desen, GUNCE 'AY'; eylemler `yukleme/yukleme_sil/yukleme_tam_bitti`; tablolar `sebo_yukleme_fisleri/detaylari`) · `sebo_fatura_core` (aynı desen, GUNCE 'İF'; eylemler `fatura/fatura_sil/fatura_tam_bitti`; tablolar `sebo_ihracat_faturalari/_fatura_detaylari/_fatura_maliyetleri`; maliyet SEBO'da hep TL) · `sebo_maliyet_core` (v656 maliyet tanımları aynası: eylem `maliyet` = TAM paket; tablolar `sebo_maliyet_receteleri` (AMBALAJSTOK + PALETSTOK) · `sebo_ortak_maliyet_tanimlari` (ORTAKMALIYETTANIM) · `sebo_maliyet_fiyatlari` (MALIYET_REFERANSI + `MALIYETFIYATIGETIR` bugünün fiyatı); yordam güvensizse fiyat okunmaz, eski fiyat kalır; ayrıntı `docs/SEBO_MALIYET_COZUMLEME.md`) · `sebo_alis_core` (aynı desen, GUNCE 'AF'; eylemler `alis/alis_sil/alis_tam_bitti`; tablolar `sebo_alis_faturalari/_fatura_detaylari`; v657: `$tur` parametresiyle stok girişi de — `sebo_stok_giris_fisleri/_detaylari`, eylemler `stok_giris/_sil/_tam_bitti`) · `sebo_kasa_core` (v657; GUNCE 'KF', tablo `sebo_kasa_hareketleri`, eylemler `kasa/kasa_sil/kasa_tam_bitti`) · `sebo_ek_ayna_core` (v658; çek/dövizli/dönüşüm/transfer: GUNCE güvenilmez (CK satır eklemesi GUNCE'ye düşmez, STOKDONUSUM 'PF' yazar) → ajan İMZA (COUNT/MAX/SUM özeti) değişince / tam istekte / 24 saatte TAM okur; eylemler `ek_ayna` + `ek_ayna_bitti` (küme başına sayı tutmazsa 422, tutarsa görülmeyeni siler); kümeler `sebo_ek_ayna_kumeler()` ↔ okuyucu `SEBO_EK_AYNA_SQL`) · `sebo_cari_hareket_core` (v657; GUNCE tipi YOK → ajan tam okur (cari etkili GUNCE sonu ilerleyince / günde bir), `cari_hareket` yalnız `tam_kimlik` ile, `cari_hareket_tam_bitti` görülmeyeni SİLER (sayı tutmazsa 422); tablo `sebo_cari_hareketleri`) · `sebo_fatura_hazirla_core` (adım 3; yalnız taslak tabloları `sebo_fatura_taslaklari/_taslak_satirlari/_taslak_maliyetleri` — şema `sebo_hazirlik_tablolar`, migrate.php › SEBO Köprüsü kartı; kaydet satır kimliklerini korur, eski form reddedilir) · `sebo_firebird` + `sebo_senkron` (sitede Firebird YÜKLENMEZ; yalnız ajan; bekçi yalnız `SEBO_OKUNABILIR_YORDAMLAR` = `MALIYETFIYATIGETIR` çağrısına izin verir ve çağırmadan önce yordam zincirinin kaynağını yazma sözcüğüne karşı tarar) | `sebo_esleme.css` · `tools/sebo_kopru/` (Windows ajanı + v650 **SEBO Köprü programı** `SeboKopru.vbs` → `kopru_arayuz.ps1`: şifre, PHP/fbclient kurulumu, ayarlar, başlat/durdur, arka plana al; sırlar DPAPI + ortam değişkeni; v651: Başlat/Durdur pencereyi bekletmez, program günlüğü `arayuz.log` + donma bekçisi, ağdaki fbclient yerele kopyalanır; v652: sır çözme (DPAPI) + süreç açılışı ayrı iş parçacığında `Surec-Arkada`, adımlar süreleriyle günlükte; v653 ajan 1.3.0: gönderim turu + okuyucu her turda tazelenir — PHP 8.3 pdo_firebird bağlantısı ilk anlık görüntüde kalır, `SeboTazelenebilir`; ajan 1.4.0: palet + yükleme ORTAK `aynaSenkron`, yükleme gönderimden SONRA okunur; ajan 1.5.0: `gonderim_al`'da yazabildiği modülleri bildirir, modül başına yazıcı; ajan 1.6.0: ihracat faturası aynası — `aynaModulu` ek satır kümesi (maliyet) + modül başına sayfa boyu; ajan 1.7.0: maliyet tanımları aynası `maliyetSenkron` — 15 dk'da bir / gün değişince / tam istekte; ajan 1.8.0: alış faturası aynası `aynaSenkron('alis')`; ajan 1.9.0: stok giriş + kasa aynası `aynaSenkron`, cari hareket `cariHareketSenkron`; ajan 1.10.0: satış `aynaSenkron('satis')`, ek aynalar `ekAynaSenkron`; v681 (paket 1.12.0): **4 · WhatsApp** sekmesi — taşınabilir Node.js + whatsapp-web.js + Chrome'u kurar, WhatsApp dinleyicisini penceresiz çalıştırır (SEBO ajanından bağımsız; skill `wa-dinleyici`)) | `sebo_kopru_smoke` · `sebo_oto_esleme_smoke` · `sebo_gonderim_smoke` (gerçek sentetik Firebird'e uçtan uca yazma) · `sebo_yukleme_gonderim_smoke` (araç yükleme; sentetik Firebird + SEBO tetikleyici mantığı) · `sebo_izleme_smoke` · `sebo_kopru_arayuz_smoke` · `sebo_adaptor_smoke` · `sebo_firebird_sentetik_smoke` · `sebo_fatura_smoke` · `sebo_maliyet_smoke` · `sebo_fatura_hazirla_smoke` · `sebo_alis_smoke` · `sebo_muhasebe_ayna_smoke` · `sebo_ek_ayna_smoke` · `sebo_mysql_sorgu_smoke` (ayna liste sorguları gerçek MariaDB'de, katı sql_mode + tablodan farklı bağlantı harf düzeni; CI MariaDB işi — ifadeyle GROUP BY ve `CAST(ref AS CHAR)` karşılaştırması YASAK, `CONCAT('', ref)` kullan) · `sebo_gonderim_kopya_testi` (adım 7 kabul testi: `SEBO_TEST_FDB` = gerçek SEBO kopyası, geçici kopyaya yazar, CI'da yok) — ayrıntı `docs/SEBO_FAZ1_KOPRU.md` · `docs/SEBO_FAZ2_PALET.md` · `docs/SEBO_FAZ3_GONDERIM.md` · `docs/SEBO_FAZ4_IZLEME.md` · `docs/SEBO_ARAC_YUKLEME.md` · `docs/SEBO_IHRACAT_FATURA.md` · `docs/SEBO_MALIYET_COZUMLEME.md` · `docs/SEBO_FATURA_HAZIRLAMA.md` · `docs/SEBO_ALIS_FATURA.md` · `docs/SEBO_MUHASEBE_AYNA.md` · `docs/SEBO_EK_AYNALAR.md` · `docs/SEBO_GONDERIM_TEST.md` |
| Yönetim | `depo_tanimlari` (v574, `config/depo_core.php`) · `users` · `roles` · `audit` · `admin_db_backups` | `db_backup_helpers` | — | `roles_ui_smoke` · `db_backup_smoke` · `roles_modal_*` |
| **Kaldırılan / 410 tombstone** | `definitions` (v574, Tanımlar) · `sube_tanimlari` (v574, şube yok) · `admin_db_backup_download` · `hesap_sahipsiz` · `depo_tasima` · `firma_eslestirme` · `fix_brand` · `repair_xz_tables` · `faz8b_migrate` · `record_new` · v548: `kayit_bilgisi` · `waap_mesaj` · `genel_duyurular` · `guncelleme_bilgisi` · `program_hakkinda` · `program_tanimlari` · `diger_uygulama_tanimlari` · `guncellemeyi_calistir` · `lisans_kayit_islemleri` · `sube_degistirme` · `sirket_degistirme` · `mesajlar` · v627: `siparis_vade` (OGL Haftalık ödeme) · v681: `whatsapp_yonetim` · `api_whatsapp_webhook` · `api_chrome_whatsapp` (WhatsApp Senkron + Chrome eklentisi) · v609 (ERP Faz 2/3/4): `wms_stok_yonetim` · `yukleme_v2` · `satinalma_yonetim` · `uretim_bom` · `erp_op_kaydet` · `onay_merkezi` · `banka_yonetim` · `ik_bordro` · `erp_yonetim_kaydet` · `crm_yonetim` · `sabit_kiymet` · `finans_planlama` · `erp_plan_kaydet` | — | — | `rol_kapilari_smoke` (değişmezleri denetler) |
| Klasörler | `scripts/` (testler + `create_admin_user`, `deploy*`, `db_backup_cron`) · `scripts/arsiv/` (biten tek seferlik araçlar; çalıştırılmaz) · `docs/` · `docs/arsiv/` (biten faz/sprint belgeleri) · `tools/arsiv/` · `templates/excel/` · `storage/` (yedekler) · `uploads/` · `vendor/` | | | |

- **Tombstone politikası:** deploy dosya SİLMEZ. Web'den erişilen bir sayfayı kaldırırken dosyayı silme; içeriği 410 tombstone olur (DB/oturum/require YOK, ≤15 satır, kalıcı ekrana link). Tombstone'u SİLME, boş kalsın. Kök `SYSTEM_AUDIT_REPORT.md` de aynı sebeple 3 satırlık yer tutucudur (asıl rapor `docs/arsiv/`).
- `scripts/`, `tools/`, `docs/`, `storage/` alt klasörleriyle `.htaccess` ile web'e kapalıdır.

**docs/ referans:** `@docs/ARCHITECTURE.md` · `@docs/SECURITY_NOTES.md` · `@docs/NEXT_TASKS.md` · `@docs/DEPLOY_WORKFLOW.md` · `@docs/EXCEL_EXPORT_ANALIZ.md` — biten faz/sprint belgeleri `docs/arsiv/` altındadır (`docs/` web'e kapalı, v281).

---

## Geçiş Dönemi (sahip bilgisi, 2026-11)

Eski sistem kaldırılıp yeni yapıya geçiliyor. **Canlıda AKTİF kullanılan yalnız: Sipariş alanı (OGL/Frugro/Ürün Siparişleri + Beyanlar), Hal Bildirimi ve Personel Takibi.** Yükleme / Mal Kabul / Paletleme / Stok / muhasebe modüllerine şu an veri girilmiyor — bunlarda yeniden düzenleme, kaldırma ve yeniden adlandırma serbesttir (geriye uyum/veri göçü kaygısı yok; yine de DB migration yalnız açık GO ile). Sahip, eski ↔ yeni sayfaların nereye bağlanacağını sonra tarif edecek; o zamana kadar eski girişleri geri getirme.

## Critical Rules

- **Mobil görünümü bozma** — `< 768px` kurallarına dokunurken çok dikkat et.
- **DB migration yalnızca açık GO ile** — "GO veriyorum" olmadan migration çalıştırma.
- **Rollback önce raporla**, otomatik yapma.
- **Her POST'ta CSRF** — `csrf_check()` artık JSON-aware (403 + JSON döner).
- **Her write/delete işleminde** uygun `can()` permission kontrolü.
- **Yeni sayfa ve sayfa içindeki önemli yerler = YÖNETİCİYE açık, diğer roller için Roller'den aç/kapa, VARSAYILAN KAPALI** (sahip kuralı 2026-12; her yeni sayfada SORMADAN uygula). Her yeni sayfa Roller ekranında kendi satırını/kutusunu alır (`role_permission_matrix()` satırı + `role_matrix_catalog_additions()` etiketi; muhasebe menüsü sayfasıysa `nav_muhasebe_gruplari()` → `muhasebe.<slug>.read`). Sayfa içindeki önemli bölüm/işlemler (yazma, toplu işlem, dışa aktarım, kişisel veri gösteren kart/sütun) da ayrı kutu ya da içerik anahtarıyla (`role_content_catalog()` + `icerik_can()`; otomatik açılmasın diye `since = 0` — `role_content_expand` rol sürümünden BÜYÜK `since`'li öğeyi eski rollere açar, 0 hiçbirine açmaz — sürümü ARTIRMA) açılıp kapanır. Varsayılan kapalı = anahtar kurulum tohumuna (`$all_p`/`$pdks_p`) GİRMEZ, hiçbir eski izinden (`role_matrix_expand_permissions` / `legacy_actions` / `role_content_expand`) TÜRETİLMEZ. Kapı TEK fonksiyonda (`is_admin() || can('<anahtar>')`); sayfa, yazma ucu ve menü/giriş bağlantısı AYNI kapıyı kullanır. Test: yönetici açık · ilgisiz izinli rol kapalı · yalnız yeni kutulu rol açık. Örnek: `hizli_kart.create` (v612), `ui.hks.cari_ekle` / `ui.hks.cari_duzenle` (v621, içerik anahtarı). Ayrıntı: skill `rol-yonetimi`.
- **Sisteme girilen HER karakter Türkçe BÜYÜK HARF (`tr-TR`: `i→İ`, `ı→I`) — hem istemci hem veritabanı** (sahip kuralı 2026-12, v624; sonradan eklenen TÜM yapılarda SORMADAN uygula). İstemcide `assets/app.js` ve `halkayit/app.html` varsayılan-açık (opt-out) olarak tüm metin/arama/`textarea`/`contenteditable` girdilerini Türkçe büyütür; İngilizce ihracat / ASCII kod alanları `data-buyuk-harf="ascii"` + `tr_buyuk_ascii()` (İngilizce `i→I`) kullanır. **İstisnalar (`data-buyuk-harf="hayir"`):** şifre/PIN, e-posta adresi, giriş kullanıcı adı (`username`), URL/API/SMTP/IMAP/HKS servis ayarları, Mail Merkezi giden e-posta metinleri ve teknik makine/enum anahtarları. Sunucuda her yazma çekirdeği (`*_core.php`, `*_kaydet.php`, `api_*.php`, Excel/CSV aktarım, webhook) DB'ye yazmadan önce `config/buyuk_harf.php` içindeki `tr_buyuk()` / `tr_buyuk_alanlar()` / `tr_buyuk_ascii()` fonksiyonlarını kullanır (Türkçe metinde ham `mb_strtoupper()`/`.toUpperCase()` YASAK). Yeni tohum/sabit listeleri de BÜYÜK HARF yazılır; geçmiş işlem verilerine dokunulmaz. Ayrıntı: skill `buyuk-harf`. Test: `buyuk_harf_core_smoke.php` + `buyuk_harf_static_smoke.php` + `buyuk_harf_ui_smoke.js`.
- **Yeni ekran = ilk seferde düzgün tasarım** (sahip kuralı 2026-12, v653; SORMADAN uygula): yeni/değişen sayfa, sekme, tablo, form ya da modal yazmadan ÖNCE skill `tasarim-sistemi`'ni (ve düzen planı için `frontend-design` eklentisini) yükle; var olan bileşenleri kullan (`.card`, `.btn`, `.table-wrap` + `table.data-table.tablo-kart` — `class="table"` STİLSİZDİR; telefonda yatay kayan tablo YASAK). Bitti demeden önce `tasarim_render.php` → `_tasarim_kontrol.js` (390/768/1280 + koyu) temiz olmalı ve PNG'lere bakılmalı; telefon görüntüsü kullanıcıya gösterilir. "Canlıya al"dan önce `/code-review` (eklenti) çalıştırılır.
- **Kritik write/delete/lock audit'e** — `audit_log_event()` kullan.
- **Hassas veri audit'e yazma** — password/token/csrf/cookie/foto_data filtrelenir.
- **`yuklendi` durumu = kilitli** — yalnızca `records.unlock` açabilir, `revision_reason` zorunlu.
- **KG ekranda tam sayı ve virgülsüz** — CSV decimal koruyabilir.
- **Kişisel isim/e-posta örneklerde kullanma.**
- **Kaldırılan web sayfası = 410 tombstone** (DB/oturum yok, ≤15 satır, kalıcı ekrana link; deploy dosya silmez) — `rol_kapilari_smoke` değişmezleri denetler; dosyayı `git rm` ETME.
- **"Canlıya al" = PR açıp `main`'e merge et** — bkz. `@docs/DEPLOY_WORKFLOW.md`. Merge sunucuya **OTOMATİK yansır**: GitHub push webhook'ları `https://asya.scai.tr/deploy.php` (canlı) ve `https://test.scai.tr/deploy.php` (test) adreslerini tetikler — `main`'e merge İKİ siteye birden iner, dosyalar ~dakikalar içinde iner (doğrulandı 2026-09-13). **Kullanıcıdan SSH'dan bir şey çalıştırmasını İSTEME** — doküman uzun süre yanlışlıkla bunu söylüyordu. Doğrulama: hard refresh → sidebar'daki `APP_SURUM`. `asya.scai.tr` webhook'unun **Secret'ı tanımlı**; kökteki `deploy.php` repoda değil ve deploy onu bilerek atlar (koruma listesi).

---

## Role / Permission Matrix

| Yetki | Admin | Operator | Viewer | Muhasebe |
|---|:---:|:---:|:---:|:---:|
| records.read | ✓ | ✓ | ✓ | ✓ |
| records.write | ✓ | ✓ | — | — |
| records.unlock | ✓ | — | — | — |
| kantar.read/write | ✓ | ✓ | — | — |
| stok.read/write | ✓ | ✓ | — | ✓ read |
| reports.read/export | ✓ | ✓ | — | ✓ |
| defs.read/write | ✓ | read | — | — |
| hesap.read | ✓ | ✓ | ✓ | ✓ |
| hesap.write | ✓ | ✓ | — | ✓ |
| hesap.approve/pay | ✓ | — | — | ✓ |
| hesap.delete | ✓ | — | — | — |
| hesap.admin (tüm personeli görür) | ✓ | — | — | — |
| siparis.read | ✓ | ✓ | ✓ | ✓ |
| siparis.write | ✓ | ✓ | — | — |
| siparis.delete | ✓ | — | — | — |
| siparis.match | ✓ | ✓ | — | — |
| users.admin | ✓ | — | — | — |
| is_admin() | ✓ | — | — | — |

Muhasebe menüsü (`muhasebe.*`, v550): hiçbir role seed edilmez; yalnız Admin.

**Hesap:** her rol yalnız KENDİ hesabını görür. Başkasının hesabı + sahipsiz kayıt =
`hesap.admin` (seed'de yalnız Admin) ya da `is_admin()`. Muhasebe'nin approve/pay'i
yalnız kendi görebildiği (= kendi) kayıtlarda çalışır; başka personelin masrafını
yönetici onaylar. `hesap.admin`'i özel role vermek = o rol HERKESİ görür.

---

## UI / Breakpoint Mimarisi

### CSS Breakpoints (Sprint 32 sonrası)

| Genişlik | Davranış |
|---|---|
| `< 768px` | Mobil: bottomnav görünür, topbar görünür, sidebar gizli |
| `768–899px` | Tablet: topbar görünür, sidebar gizli, 2-kolon kart grid |
| `≥ 900px` | Desktop: **sol sidebar** (180px), topbar+bottomnav gizli; `v579` masaüstü %80 ölçek (`@media screen` kök `12px`, `body.print-mode` hariç) |
| `≥ 1024px` | Desktop: `.pc-only` tablo görünür, `.mobile-only` kartlar gizli |
| `≥ 1280px` | Geniş: sidebar 210px, ana sayfa (`index.php`, `nav_menu_modeli('')` ile birebir senkron) **7-kolon** kart ızgarası (`.home-grid:not(.pdks-dashboard-grid)`, `1100–1279px` 5 kolon, `900–1099px` 4 kolon). **v580:** tüm ana sayfa kartları arka plansız/çerçevesiz sabit boyutlu 3B PNG ikon kullanır (`nav_3d_ikon_url()`, `assets/nav-icons/3d/`, masaüstü 64px / 900–1279px 56px / mobil-tablet 54px); rozet (`.home-card-badge`) ve alt metin (`.home-card-sub`) kaldırıldı; Yönetim grubu sidebar + ana sayfada en sona alındı. |

### Sidebar (Sprint 32)

`render_desktop_sidebar()` — `config/helpers.php` içinde, `render_header()` tarafından çağrılır.
`position: fixed; left:0; top:0; bottom:0;` — z-index 100.
Gruplar: Operasyon / Stok / Raporlama / Yönetim.
Permission'lar `can()` / `is_admin()` ile kontrol edilir.
**Sıra + adlar (v391, sahip kararı):** Ana Sayfa · **OGL Siparişler** · Beyanlar · Hal Bildirimi · Mail Merkezi · **Yükleme Planları** (`records.php`) · **Paletleme** (`cikmalar.php`, eski "Çıkmalar") · **Mal Kabul** (`kantar.php`, eski "Kantar") · Raporlar · Malzeme Stok · Hesap · Personel Takibi; ardından Yönetim. Aynı sıra/adlar masaüstü sidebar, tablet üst menü (`topnav`) ve mobil alt çubuk + "Diğer" sayfasında (`nav_alt_sayfalar()` anahtar SIRASI = sidebar sırası; soğuk başlangıç `records, hks, ptak, rapor`'dan sonra bu sırayı izler) geçerlidir. Yalnız GEZİNME adları değişti — sayfa içi başlıkları, URL'ler ve yetki anahtarları aynı. **v393: "Yükleme Planları" (eski "Yüklemeler Planı") 🚚 ve "Paletleme" 📋 — sidebar + ana sayfa kartı emojileri, mobil alt çubuk ikonu/rengi (`records` → `cikma.svg` turuncu, `cikma` → `records.svg` mavi; kısa ad "Yük. Planı") takas edildi.** **v392: ana sayfa kartları (`index.php`) da AYNI sıra ve adlarla** (OGL Siparişler · Beyanlar · Hal Bildirimi · Mail Merkezi · Yükleme Planları 📋 · Paletleme 🚚 · Mal Kabul · Raporlar · Malzeme Stok · Hesap · Personel Takibi; "Hesabım" kartı "Hesap" oldu). **v548 (sahip kararı): sidebar yeniden düzeni.** "Ana Sayfa" Sipariş grubunun ÜSTÜNDE tek bağlantı (Operasyon'dan çıktı). Operasyon'daki Yükleme Planları / Paletleme / Mal Kabul / Raporlar adları **"Eski Yükleme Planı / Eski Paletleme / Eski Mal Kabul / Eski Raporlar"** oldu (sidebar, topnav, alt çubuk `nav_alt_sayfalar` etiket/kisa, `index.php` kartları — parite testi etiketlerin aynı olmasını ister). Taşınanlar: Malzeme Stok → Stok grubu, Eski Raporlar → Raporlar grubu, Hesap → "Kullanıcı Ayarları" grubu (eski "Kullanıcı Konsolu"); bu 3 grup yetkili admin OLMAYAN role de yalnız o bağlantı için çizilir (`$__ek`, `render_desktop_sidebar`). Araç Yükleme / Palet / Mal Kabul Fişleri `nav_muhasebe_gruplari()['operasyon_fis']` grubundadır ve sidebar'da Operasyon'un İÇİNDE çizilir (ana sayfada "Operasyon Fişleri" başlığı). Günlük Kurlar + Döviz Tanımları Kasa grubuna taşındı. "Genel Uygulamalar" grubu ve Şube/Şirket Değiştirme, Mesajlar, Program Tanımları, Diğer Uygulama Tanımları, Güncellemeyi Çalıştır, Lisans & Kayıt İşlemleri, Kayıt Bilgisi, WAAP Mesaj, Genel Duyurular, Güncelleme Bilgisi, Program Hakkında sayfaları kalktı (410 tombstone). Sidebar alt alanı (kullanıcı adı + sürüm + çıkış) SABİT: `.desktop-sidebar{overflow:hidden}`, kaydırma yalnız `.sidebar-nav`'da; sürüm damgası `.sidebar-user` içinde çıkışın yanında. **v551 KURAL — menü akordiyonu:** sayfanın bulunduğu grup AÇIK + seçili, diğer tüm gruplar KAPALI; bir başlığa basınca o açılır, diğerleri kapanır; cihazda açık/kapalı tercihi SAKLANMAZ. Sidebar ve mobil "Diğer" sayfası AYNI modelden çizilir: `nav_menu_modeli()` (config/helpers.php; grup `aktif` bayrağı = içinde aktif öğe var, çizen taraf yalnız aktif grubu `open` basar) + `assets/app.js` akordiyon IIFE'si (`[data-akordiyon]` kabı içindeki `details[data-sb-grup]`; hiçbir bağlantı işaretli değilse URL dosya adından bulur). Yeni grup/sayfa eklemek için YALNIZ `nav_menu_modeli()` / `nav_muhasebe_gruplari()`'na ekle — akordiyon kuralı otomatik gelir, grup başına `open` mantığı YAZMA. Sidebar hover mikro-animasyonu (style.css sonu): yalnız fare + `prefers-reduced-motion: no-preference`, 3px kayma + ikon büyümesi, 160ms. **v555 (sahip kararı):** "İhracat Programı" grubu menüden kalktı (sayfa dosyaları yerinde; ana sayfa kartları da `nav_muhasebe_gruplari()`'ndan geldiği için kalktı). Stok grubundan "Stok Dönüşüm Fişleri" (sayfa `stok_donusum_fisleri.php` = 410 tombstone; stok_core'daki 'donusum' fiş türü tanımı geriye uyum için durur) ve "Kantar Fişleri" çıktı. "Beyanlar" Operasyon'dan Sipariş grubunun EN ÜSTÜNE taşındı. **v558:** "Eski Yükleme Planı / Eski Paletleme / Eski Mal Kabul" girişleri TÜM menülerden kalktı (sidebar, mobil Diğer + alt çubuk adayları `nav_alt_izinler`, tablet `topnav`, `index.php` kartları; her rol için). Sayfalar (records/cikmalar/kantar) yerinde; eski sayfadayken seçili görünen giriş yeni karşılığıdır (`nav_eski_esleri()`: records→Araç Yükleme Fişleri, cikma→Palet Fişleri, kantar→Mal Kabul Fişleri). Stok Dönüşüm fişi çekirdekten de söküldü (v558). **v559:** (Araç Yükleme / Mal Kabul Fişleri v559'da yer tutucuya çevrilmişti, v560'ta eski yönlendirmelerine döndü: records.php / kantar.php); `nav_alt_sayfalar()` kataloğunda eski girişlerin "Eski …" ön eki kalktı (katalog yalnız aktif-sayfa meta verisi; menü adayı değil). Yeni sayfa eklerken sidebar + `nav_alt_sayfalar()` + `topnav` + `index.php` kartlarını birlikte güncelle. **v566 (sahip kararı): "Admin Konsolu" grubu sidebar + mobil Diğer + ana sayfadan KALDIRILDI** (`nav_muhasebe_gruplari()`'nda yok). Şube Tanımları + Depo Tanımları Yönetim grubuna taşındı (`nav_yonetim_sayfalari()`; yalnız `is_admin()`, alt çubuk adayı değil, ana sayfada Yönetim kartları arasında; Roller'de Yönetim altında admin-only satır). **v574 (sahip kararı): "Tanımlar" menüsü ve "Şube Tanımları" KALKTI (`definitions.php` + `sube_tanimlari.php` = 410 tombstone; şube kavramı yok); `depo_tanimlari.php` gerçek sayfa (depo ekle/düzelt/sil + kullanıcı atama; skill `depo-yonetimi`).** Kullanıcı Tanımları / Veritabanı İşlemleri girişleri kalktı (Yönetim'de Kullanıcılar / Veritabanı Yedekleri var); `kullanici_tanimlari.php` / `veritabani_islemleri.php` dosyaları yerinde (302). **v433: Operasyon / Yönetim başlıkları açılır-kapanır** (`<details class="sidebar-grup" data-sb-grup>` + `summary.sidebar-section`, ikonlu/belirgin). Etkin sayfanın grubu sunucuda `open` basılır (`$a_ynt`) ve JS onu hep açık tutar; diğer grubun tercihi yalnız cihazda (`localStorage['asya_sb_grup']`). Yeni sidebar grubu eklersen aynı kalıbı kullan. Test: `bottomnav_render/smoke` (`$SOGUK` sırası `bottomnav_render.php`'de bu sıranın aynasıdır).

### Z-index Mimarisi

| Katman | z-index |
|---|---|
| Topbar / Sidebar | 100 |
| Kebab dropdown | 200 |
| Bottomnav | 500 |
| Palet modal (.pm-overlay) | 600 |
| Alt çubuk "Diğer" sayfası (.bn-sheet-ovl) | 600 |
| Kalan modal (#kalanModal) | 1000 |
| Etiket/Crop overlay | 3000 |

**Yeni modal eklerken z-index ≥ 600** kullan.

### Modal içinde `<form>` — KRİTİK

`.pm-dialog` bir **flex kolondur** (`max-height: 90vh` + `overflow: hidden`) ve
`.pm-body` `flex:1 + overflow-y:auto` ile kaydırılır. Araya `<form>` sarmalayıcı
girdiğinde (users.php, personel_form.php, roles.php deseni) bu zincir kırılır:
form normal blok olduğu için gövdeye dayanacak yükseklik kalmaz, içerik kadar
uzar ve dialog'u aşan kısım **sessizce kesilir** — gövde hiç kaydırılamaz,
alttaki alanlar ve Kaydet/İptal düğmeleri **erişilemez** olur.

```css
/* style.css — SİLME */
.pm-dialog > form { display: flex; flex-direction: column; flex: 1 1 auto; min-height: 0; }
```

`min-height: 0` şart (flex öğesinin varsayılan `min-height:auto` değeri küçülmeyi
engeller). Kısa modallerde etkisizdir. **Uzun modal eklediğinde tarayıcı testini
çalıştır** — PHP/statik testler düzen (layout) hatasını GÖREMEZ; bu hata
`.pm-dialog`/`.pm-body` kuralları kaynakta doğru göründüğü hâlde aylarca fark
edilmedi:

```
php scripts/roles_modal_render.php > _test_roles.html
node scripts/roles_modal_smoke.js     # masaüstü + tablet + mobil ölçer
```

**Native `<dialog class="pm-dialog">`** (yalnız `gunluk_isci_puantaj_detay.php`):
`.pm-dialog{display:flex}` tarayıcının kapalı-dialog gizlemesini ezer — kapalı
dialog'lar sayfada üst üste görünür ve formları gönderilebilir (v287).
`dialog.pm-dialog:not([open]){display:none}` kuralını **SİLME**. Test:
`php scripts/pdks_puantaj_dialog_render.php > _test_puantaj_dialog.html` →
`node scripts/pdks_puantaj_dialog_smoke.js`.

Test; footer'ın ekran içinde olduğunu, gövdenin gerçekten kaydırıldığını, en
alttaki kutunun görünüp **tıklanabildiğini** ve yatay taşma olmadığını doğrular.
Ölçümden önce **400ms bekler** — açılış animasyonu (220ms) bitmeden alınan
ölçüm yanıltır.

### Overflow Kuralı — KRİTİK

```css
html { overflow-x: clip; }   /* DOĞRU — iOS scroll korur */
/* html { overflow-x: hidden; }  YANLIŞ — iOS dikey scroll kilitler */
```

### iOS Safe Area

```css
/* <768px: alt çubuğa göre yer bırakan HER kural --bn-h kullanır (sabit px YOK) */
.container { padding-bottom: calc(var(--bn-h) + 12px + env(safe-area-inset-bottom, 0px)); }
.bottomnav { padding: 0 8px calc(8px + env(safe-area-inset-bottom, 0px)); }
```

### iOS Zoom Önleme

```css
@media (max-width: 767px) { input, select, textarea { font-size: 16px; } }
```

---

## Veritabanı Şeması (Özet)

```sql
loading_records     -- type: 'yukleme'|'cikma', durum, locked_at/by, revision_reason
loading_pallets     -- palet satırları (FK: loading_record_id)
pallet_materials    -- malzeme satırları (FK: loading_pallet_id)
material_definitions
material_templates / material_template_items
account_transactions / account_files  -- Hesap modülü
audit_log           -- İşlem geçmişi
users / roles / role_permissions
kantar_gruplar / kantar_kayitlar
customs_declarations -- Beyanlar (+ vehicle_plate, hks_durum)
hks_firmalar / hks_taslaklar / hks_gonderilenler / hks_kv   -- Hal Kayıt modülü
beyan_hks_bildirim  -- Beyan ↔ HKS bildirim bağı ve geçmişi
cari_kartlar / cari_hareketler / cari_tanimlar  -- Cari İşlemler (hareketler DEĞİŞMEZ ledger; şema yalnız migrate.php kartı)
depolar / depo_kullanicilar / depo_eski_adlar / depo_ayar  -- Depo (v574; sabit id+kod, kullanıcı ataması id ile, eski adlar defteri; şema yalnız migrate.php "Depolar" kartı; bkz. skill `depo-yonetimi`)
logo_partiler / logo_ham / logo_eslesme / cari_edonusum  -- Logo Aktarım (v626; yükleme günlüğü, hazırlık alanı, Logo kaydı → bizim kart eşleme defteri, carinin e-Dönüşüm bilgisi; şema yalnız migrate.php "Logo Aktarım" kartı; skill `cari-modulu`)
hks_eslesme         -- Serbest metin ↔ HKS katalog id eşlemeleri (öğrenilen)
stok_kartlar / stok_tanimlar / stok_fisler / stok_fis_satirlar / stok_hareketler  -- Stok (muhasebe; hareketler INSERT-only defter, stok.php/malzemeden bağımsız; şema yalnız migrate.php kartı)
fatura_belgeler / fatura_satirlar / fatura_tanimlar  -- Fatura (8 belge türü tek başlıkta; satırlar INSERT-only; kalan miktar türetilir; şema yalnız migrate.php "Fatura" kartı)
kasa_kartlar / kasa_hareketler / kasa_tanimlar  -- Kasa (nakit kasa + banka hesabı = tip='banka' kart; hareketler INSERT-only defter; cari bağı `cari_hareket_ekle`; şema yalnız migrate.php "Kasa" kartı)
ceksenet_kayitlar / ceksenet_hareketler / ceksenet_tanimlar  -- Çek-Senet (4 tür tek şemada; hareketler INSERT-only geçmiş; durum makinesi `ceksenet_islemler()`; cari + kasa bağı; şema yalnız migrate.php "Çek-Senet" kartı)
invoices           -- Invoice Hazırla (v647; A4 ihracat invoice arşivi: özet kolonlar + payload_json; kalıcı silme; şema yalnız migrate.php "Invoice Arşivi" kartı; skill `invoice-arsiv`)
```

**Auto-migration:** `config/db.php` açılışta `type` kolonu ve index'leri ekler.

---

## Hesaplama Mantığı

**Dara — ham sakla, sadece toplamı yuvarla:**

```js
// DOĞRU — app.js
dara = kasaAdeti * kasaKg + paletKg + extra;  // ham, yuvarlama yok
totDara = Math.round(hammToplamDara);           // sadece toplamda
```

```php
// DOĞRU — calc.php
$dara = round($kasa_total + $palet_total + $extra_total, 3);
$net  = round(max(0, $brut - $dara), 3);
```

---

## Aktif Depo Sistemi (Sprint Depo-01)

- **Zorunlu tek depo:** Girişten sonra `depo_sec.php` depo seçtirir; seçilmeden hiçbir sayfa açılmaz ("Tüm Depolar" yok). Cookie: `asya_depo` (180 gün).
- **Tek kapı:** `user_allowed_depots()` (config/auth.php) aktif depo seçiliyse `[aktif_depo]` döner — TÜM filtre yardımcıları buradan beslenir.
- **Filtre yardımcıları:** `depo_sql_records()` (named), `depo_sql_column()` (named), `depo_sql_in()` (pozisyonel, kolon), `depo_sql_records_in()` (pozisyonel, EXISTS).
- **Yeni sorgu yazarken:** loading_records → `depo_sql_records[_in]`, depo kolonu olan tablo → `depo_sql_column`/`depo_sql_in`. UNUTMA!
- **Damgalama:** Yeni kayıt formlarında depo varsayılanı = `active_depot()` (_form.php, kantar_create, malzeme_stok_islem).
- **Tekil görüntüleme koruması:** record_view (palet depo kontrolü), kantar_view (`depot_visible_to_user`).
- **Depo değiştirme:** topbar `.brand-depot` + sidebar `.sidebar-depo` → depo_sec.php. Audit: `depot_switch`.
- **Atanmamış veri kuralı:** Deposu BOŞ kayıt/fiş/hareket TÜM depolarda görünür ve erişilebilir (filtreler `IN(aktif depo) OR depo=''`). Depo özelliği hiçbir eski veriyi kaybetmez/kilitlemez. Tekil görüntüleme guard'ları da boş depoyu geçirir; yalnız GERÇEK başka depoya ait kayıt 403 verir (mesaj hangi depo olduğunu söyler).
- **Bilinçli istisna — Hesap modülü:** kişisel cari depo filtresi KULLANMAZ
  (`depo_sql_in` / `depot_visible_to_user` yok); `depo` kolonu yalnız bilgi amaçlı
  damgadır. Bkz. "Hesap Modülü" bölümü.
- **Eski depo'suz veri:** geçiş tamamlandı; `depo_tasima.php` v281'de 410 tombstone. Boş depolu satır yine "Atanmamış veri kuralı" ile tüm depolarda görünür.
- **Depo listesi kaynağı (v574):** geçiş AÇIKSA (`depo_ayar.gecis_tarihi`) `depolar` (aktif) ∩ `depo_kullanicilar` ataması; geçiş öncesi eski kaynak `material_definitions type='depo'` ∩ `user_depolar`. Eski depolar/veri silinmez, `depo_eski_adlar` defterine işlenip gizlenir; yeni depo eski adı alamaz. Ayrıntı: skill `depo-yonetimi`.
- **Harf-duyarsızlık:** Depo eşleşmeleri TR-duyarsız (`depo_fold`/`depo_in_allowed`/`depot_visible_to_user`). "KARAMAN CİHAT" == "Karaman Cihat" — liste (MySQL ci) ile tekil guard tutarlı.
- **Depo adı yayılımı:** Depo tanımı adı değişince `sync_depot_name_in_data()` tüm depo kolonlarını (loading_pallets/kantar_fisleri/material_stock_movements/stock_counts/customs_declarations.exit_depot) yeni yazıma çeker (eski sistemde definitions.php; v574'ten sonra `depo_ad_aktar()` — keşfedilen TÜM depo kolonları; skill `depo-yonetimi`).
- **Depo rengi (Sprint Depo-02):** `material_definitions.color` (VARCHAR7, nullable). `depot_color($name)` → admin renk seçtiyse onu, seçmediyse isimden türetilen sabit palet rengini döner (`depot_color_palette()`). `render_header()` aktif depo varsa `<body style="--depot-accent;--depot-accent-rgb;--depot-accent-text">` enjekte eder — sidebar sol şerit/marka alt çizgi/`.sidebar-depo`, topbar `.brand-depot` + alt şerit, mobil `.bottomnav` üst şerit hep bu değişkeni kullanır; depo değişince otomatik güncellenir. Renk seçici (v574): Depo Tanımları formunda (`depolar.renk`; "Otomatik" = palet rengi).

### Şema Migrasyon Paneli görünümü (v388)

`migrate.php` kartları (40 adet) `mg_kart_ac('<id>')` / `mg_kart_kapat()` ile sarılır: kartın KENDİ çıktısında `✓` var ve `✗` yoksa kart **hazır** sayılır → kapalı `<details>` tek satıra iner (başlık + "✓ Hazır" rozeti); eksik olan AÇIK kalır. Üstte "N / <toplam> kart hazır" özeti + "Tümünü aç" düğmesi; `migrate.php#siparis-sofor` gibi bağlantılar kapalı kartı açar. **POST sonrası hiçbir kart kapanmaz** (migrasyon sonuç satırları görünsün). **Hiçbir kart / POST dalı / migrasyon fonksiyonu KALDIRILMADI** — ayrı veritabanında (ör. test sitesi) eksik kalan şema yine buradan kurulur; birçok statik smoke (`ne=` dalları, tek çağıran = migrate.php) bunu sabitler. Yeni kart eklerken `<div class="card" …>` yerine `<?php mg_kart_ac('id'); ?>` … `<?php mg_kart_kapat(); ?>` kullan ve kartın çıktısına durum için `✓`/`✗` bas (hazırsa yalnız `✓`). Test: `php scripts/migrate_panel_smoke.php` (migrate.php'yi bellek içi SQLite'ta gerçekten çalıştırır).

## Muhasebe Yer Tutucu Sayfaları (v435 → v439)

> **Stok grubunun sayfaları (`stok_kartlari` / `stok_tanimlari` + 4 fiş sayfası `stok_giris/cikis/donusum_fisleri`, `transfer_fisleri`) çalışan modüldür (v524; `stok-modulu` skill'i)**; `kantar_fisleri` 302 kalır (kantar yalnız "Kantardan doldur" ile SALT okunur). `nav_muhasebe_static_smoke` `stok_core` içerenleri ayrı denetler.
> **Fatura grubunun 5 sayfası (`satis_faturalari` · `alis_faturalari` · `sevk_irsaliyeleri` · `alinan_siparis_fisleri` · `fatura_tanimlari`) çalışan modüldür (v527; `fatura-modulu` skill'i)**; `alinan_siparis_fisleri` artık 302 DEĞİL (Ürün Siparişleri `urun_siparis.php` ayrı kalır). `nav_muhasebe_static_smoke` `fatura_core` içerenleri ayrı denetler.
> **Kasa grubunun 2 sayfası (`kasa_fisleri` · `kasa_tanimlari`) ve Çek-Senet grubunun 3 sayfası (`cek_dekontu` · `senet_dekontu` · `cek_tanimlari`) çalışan modüldür (v528; `kasa-modulu` / `cek-senet` skill'leri)**; kapı `muhasebe_sayfa_can` (v550; Roller'den `muhasebe.<slug>.read`). `nav_muhasebe_static_smoke` bunları `kasa_core` / `ceksenet_core` içerenler olarak ayrı denetler.
> **Cari İşlemler grubunun 4 sayfası (`cari_kartlari/fisler/dekontlar/tanimlari`) artık ÇALIŞAN modüldür** (yer tutucu değil; `cari-modulu` skill'i) — kapı `muhasebe_sayfa_can` (v550); `nav_muhasebe_static_smoke` bunları `cari_core` içerenler olarak ayrı denetler.

Sidebar'daki Cari İşlemler vb. gruplar (v550: `muhasebe_sayfa_can`; varsayılan yalnız yönetici) `nav_muhasebe_gruplari()` (config/helpers.php) TEK kaynağından beslenir; yeni sayfa BURAYA eklenir. Her sayfa `require_login()` + `muhasebe_sayfa_can('<slug>')` kapısı taşır (yönetici her zaman geçer; yetki anahtarı `muhasebe.<slug>.read`); içerik yoksa "Bu bölüm hazırlanıyor." kartı. **v439: mevcut klonu olan sayfalar 302 ile o sayfaya yönlendirir** (kapı kalır; **v560 (sahip kararı): Araç Yükleme Fişleri ve Mal Kabul Fişleri çalışan sayfalardır, yer tutucuya ÇEVİRME**): kantar_fisleri, mal_kabul_fisleri → `kantar.php` · veritabani_islemleri → `admin_db_backups.php` · kullanici_tanimlari → `users.php` · depo_tanimlari → v574'te GERÇEK sayfa (`config/depo_core.php`, skill `depo-yonetimi`; artık yönlendirme DEĞİL) · raporlar_listeler → `reports.php` · arac_yukleme_fisleri → `records.php` · ihracat_faturasi_maliyeti → `maliyet.php` · beyanname_siparis_proforma → `beyanlar.php` · (sube_degistirme v548'de 410 tombstone oldu; Şube değiştirme = `depo_sec.php`). **`palet_fisleri.php` v530'da yönetim tablosuna dönüşmüştür:** kayıtlar en yeniden eskiye listelenir, klavye ile seçilip düzenlenebilir/kopyalanabilir/silinebilir; açıklama alanları `loading_pallets.aciklama1/aciklama2`, müstahsil `mustahsil_id` (cari kartı) + `mustahsil_ad` (ünvan kopyası) kolonlarındadır. **v535: bu kolonlar yalnız `migrate.php` › "Palet Fişleri" kartından eklenir (`config/palet_fisleri_core.php`); sayfa ALTER ATMAZ, kolon yoksa ilgili alanı pasif gösterir.** F2 - Ekle penceresinde müstahsil cari kartlarından aranır; yeni müstahsil kartı Cari modülünün TEK yazma ucu `cari_kaydet.php` ile (tedarikçi tipi) açılır — sayfa cari tablolarına doğrudan yazmaz. **v536: araç çubuğu çalışır** — Çoğalt (Ctrl+Shift+D) · Sil (F3/Delete, onaylı) · Bul (listede süz) · Düzelt (F4, Ekle penceresi düzenleme modunda; müstahsil yalnız alan etkinse değişir) · Parti Özeti (partiye göre toplam, satıra git) · Yazdır (gizli çerçeve) · WhatsApp (seçili parti özeti, wa.me) · Excel (CSV+XLSX, `reports.export` + `export_audit`); filtre: `?baslangic=`/`?yuklenen=1` (varsayılan son 90 gün, `durum='yuklendi'` gizli). **v537: düzen** — tek mavi bant (tarih + yüklenen + butonlar; Getir yok, tarih/kutu değişince otomatik yenilenir); satıra çift tık = Düzelt; alttaki kartlara tıklayınca partinin palet listesi; WhatsApp/Parti Özeti düğmeleri kaldırıldı; sol üst köşeye çift tık = sütunları içeriğe göre daralt, başlık kenarından sürükleyerek genişlik. **Sütun genişliği + sırası KULLANICI BAZINDA sunucuda** (`kullanici_tercihleri`, `config/kullanici_tercih.php`; tablo yalnız migrate.php › "Kullanıcı Tercihleri" kartından, yoksa tarayıcıya düşer). **v538: Bul** — Boşluk tuşu ya da Bul düğmesi, SEÇİLİ HÜCRENİN sütununda filtre penceresi açar (Başlayan · İçinde geçen · Eşit Olan · İle Başlamayan · İçinde Geçmeyen · Akıllı arama · Boş Olan · Dolu Olan · Eşit Olmayan; her sütunda bir filtre, sütunlar birlikte; alttaki çipin × işareti kaldırır). Seçili hücre kendi sütununda mavi renklenir. **Ambalaj** sütunu (kasa cinsi adı). **Mobil (<768px): sayfa kaymaz** (yükseklik `fitPage` ile alt çubuğun üstünde biter; yalnız tablo kayar), özet kartları tek satır + kısa etiket (Parti/Palet/Amb./Brüt/Dara/Net/Ort.); alttaki ipucu yazısı kaldırıldı. **Koyu tema:** style.css'te `--surface` YOKTUR; sayfa kendi `--pf-*` belirteçlerini (açık + `html[data-theme="dark"]`) taşır, yeni renk eklerken `var(--surface,#fff)` KULLANMA. **v539: Sil iki aşamalı** — ilk Sil (düğme/F3/Delete) satırı kırmızı yapar, AYNI satırda ikinci Sil gerçekten siler (tarayıcı onay penceresi yok); başka satıra geçmek/Esc/Düzelt işareti kaldırır. **Çoğalt** seçili satırı hemen kopyalar (yeni belge no) ve kopyayı Düzelt penceresinde açar (değiştirip Güncelle; kapatılırsa kopya kalır). **v540: Sil** ikinci basışta ayrıca "silinsin mi?" onayı sorar (kırmızı satır + onay). **Ekle/Düzelt penceresi:** açıklama paragrafı ve yer tutucular kaldırıldı; açılır liste odaklanınca değil YAZINCA açılır; **Dara otomatik** = kasa adedi × kasa darası + palet darası (`material_definitions.unit_dara_kg`, Yükleme Planı ile aynı formül; alan salt okunur, Düzelt açılışında kayıtlı dara korunur, palet/kasa/adet değişince yeniden hesaplanır); "Kantardan al" düğmesi gizli (`hidden`); mobilde (<700px) pencere tam ekran, alanlar 6 sütunlu ızgarada (`pf-w2/w3/w4/w6`), alt çubuk sabit. **v541: yeni sütunlar** Tarih · İşlem (Eklendi/Çoğaltıldı/Düzeltildi) · İşlem Tarihi · Kullanıcı (işlemi yapan) · Şube (paletin `depo` damgası): İşlem/Tarih/Kullanıcı `audit_log`'tan (module=`palet_fisleri`, paletin SON create/update kaydı; `users.display_name`) okunur, şema değişmez; bu sayfadan hiç işlem görmemiş paletlerde (Yükleme Planı'ndan gelenler) boş kalır. Excel/CSV sonuna da eklenir. Pencerede seçilen palet/ambalajın birim darası kutunun yanında yazar; Brüt/Dara/Net kutuları belirgin zeminli. **v542: sütunlar** sol üst köşe artık tıklanmaz (çift tık işlevi kaldırıldı); başlık kenarındaki tutaca (sütun birleşimi) ÇİFT TIK tüm sütunları içeriğe göre daraltır, sürükleme genişliği ayarlar. **Sütun taşıma:** başlığı tutup sürükle (fare 6px, dokunmatik 380ms basılı tutma); yarı saydam hayalet başlık imleci izler, taşınan sütun soluklaşır, bırakılacak yer mavi çizgiyle gösterilir, sütun YALNIZ bırakınca taşınır (Esc: vazgeç; kenarda tablo yatay kayar). **Sil (v543):** ilk Sil satırı KIRMIZI işaretler ve başka satıra geçilse de kırmızı KALIR; işaretli satırda ikinci Sil (düğme/F3/Delete) Sil · Geri Al · İptal penceresini açar (Sil: siler · Geri Al: kırmızılık kalkar · İptal/Esc: kırmızı kalır; tarayıcı onay penceresi yok). **v543:** sol köşe/şerit sütunu tamamen kaldırıldı (tablo kenarda başlar). **Başlığa çift tık → Sütunlar penceresi:** tüm sütunlar listelenir, işaret kutusuyla gösterilir/gizlenir (anında uygulanır, en az bir sütun görünür kalır, 'Tümünü göster'); gizli sütunlar KULLANICI BAZINDA `kullanici_tercihleri` içinde `gizli` listesinde saklanır (`kt_dogrula` beyaz liste). Gizli sütunlar ok tuşu gezinmesi, yazdırma, parti listesi ve sütun taşımada atlanır; Excel/CSV tüm sütunları verir. **v563: Ekle/Düzelt penceresi** satırları: Tarih·Belge No·Parti No / Müşteri·Müstahsil / Palet·Kasa Ambalaj / Ürün·Kasa Adedi / Brüt·Dara·Net / Analiz Durumu·Açıklama (DOM + Enter sırası `alanSirasi` aynı; masaüstü 6 sütun `pf-d2`/`pf-d3`; mobil <700px alanlar alt alta tam genişlik, yalnız Brüt/Dara/Net tek satırda — sahip kararı); `aciklama1` görünen adı "Analiz Durumu", `aciklama2` "Açıklama" (pencere, tablo başlığı, Excel; kolon adları aynı); yumuşak kabartma görünüm (PC + mobil) `#pfDialog --pf-neu-*` belirteçleri (açık + koyu). Test: `php scripts/palet_fisleri_ekle_smoke.php`. **v612:** palet/kasa = stok kartı (`loading_pallets.palet_stok_id`/`kasa_stok_id`, yalnız migrate.php › "Palet Fişleri" kartı; birim dara `stok_kartlar.birim_dara_kg`), müşteri = cari, ürün = stok; eski tanım tablosuna YAZILMAZ, eski satır adları için tek ESKİ-TANIM okuması `palet_fisleri_eski_tanimlar()`; ⚡ Hızlı ekle (izin `hizli_kart_izin()`). **v613 (sahip kararı):** ürün LİSTEDEN seçilir — aktif stok kartı, tip Ürün (`pf_urun_coz` + `palet_fisleri_urun_kart`; kayda kartın adı yazılır, istek `urun_stok_id` taşır; Düzelt'te değişmeyen eski metin korunur); palet = ambalaj tipi Palet, kasa = ambalaj tipi Kasa olan stok kartları; liste boşsa açılır kutuda seçilemez bilgi satırı (`pf-cb-bos`). **v614:** tipi Ürün olan stok kartı palet/kasa listelerine girmez; ürün kartının ambalaj tipi/birim darası olmaz (skill `stok-modulu`). **v615:** Ekle/Düzelt penceresi AÇIK tema kontrastı artırıldı (beyaz kutular + belirgin kenar, beyaz kartlar, koyu etiketler, doygun bölüm başlıkları; `html:not([data-theme="dark"]) #pfDialog.pf-win` bloğu, palet-fisleri.css sonu) — koyu tema değişmedi. Test: `palet_fisleri_v612_smoke` (`.php` + `.js`). **v674 (sahip isteği, SEBO sütunları):** listeye SEBO Belge No · Ref · Plt.Dara · Ürün · Amb.Dara · T.Şube · Yük.Ref sütunları eklendi (salt okunur; `pf_islem_sebo` `sebo_palet_bag_satir` → `sebo_palet_fisleri` + şube adı `sebo_kartlar` tur=sube; SEBO bağı olmayan satırda boş); Belge No bizim numaramız olarak kalır; `aciklama1`/`aciklama2` etiketleri SEBO'daki gibi **Açıklama-1 / Açıklama-2** (v561'deki "Analiz Durumu" adı kalktı); Excel/CSV sonuna aynı sütunlar; tercih beyaz listesi `kt_dogrula` genişledi. **v677 (sahip kararı, 5 adımlı plan): Yükleme Planları = SEBO araç yüklemeleri.** Palet eşleştiricisi açık + araç yükleme aynası kuruluyken `records.php` `config/yukleme_sebo_ekran.php` görünümünü açar (yalnız GET, yalnız okur; ekleme/düzeltme YOK): Atlas sütunları (Tarih · Belge No · Cari Ünvanı · Parti No · Nakliyeci · Şoför · Plaka · Dorse · Depo · İF Ref · Bİ Ref · Palet · Adet · Daralı · Dara · Safi · Açıklama · Ref · Şube · İşlem · Kullanıcı · İ.Zamanı · Palet fişi bağı), eşleme başlangıcından beri; `?ref=` ayrıntısı palet satırlarını ve bizdeki palet fişini (`sebo_palet_bag`) gösterir. Eski yükleme kayıtları SİLİNMEDİ: `records.php?eski=1` SEBO'ya bağlı olmayanları eski listeyle gösterir. **Yüklenen palet fişi kilidi:** canlı (silinmemiş, iptal olmamış) bir SEBO yüklemesinin satırındaki palet fişi `durum='yuklendi'` olur (`config/sebo_yukleme_esleme.php` `sebo_ye_kilit_esitle`; kayıt `sebo_yukleme_kilit`, önceki durum saklanır); yüklemeden çıkınca yalnız BİZİM koyduğumuz kilit eski hâline döner, kullanıcının elle kilidine dokunulmaz. Bizim kilidimiz `locked_by` boş bırakır ve eşleştiriciyi durdurmaz (`sebo_pe_kayit_kilitli`); kullanıcı açıp kendisi kilitlerse (`locked_by` dolu) kilit onundur, eşleştirici ve yüklemeden çıkış ona dokunmaz. **Görünüm kapısı `sebo_ye_gorebilir()`:** yönetici ya da Roller › `muhasebe.sebo_yukleme_fisleri.read` (VARSAYILAN KAPALI) ve depo kısıtı olmayan kullanıcı; diğerleri eski listeyi görür (SEBO yüklemelerinde depo süzgeci yok). Tetik: palet + yükleme aynası yazımı ve nabız (ara sıra); tablo yalnız migrate.php › "SEBO Palet Eşleme" kartından (`sebo_ye_tablolar`, `sebo_pe_hazir` onu beklemez). SEBO'ya hiçbir şey yazılmaz. Test: `php scripts/sebo_yukleme_esleme_smoke.php`. **v676 (sahip isteği, "eski ekran gitmiş"): Yükleme Planları (`records.php`) operasyonun ESKİ ekranına döndü (v674 ile aynı; SEBO görünümüne GEÇMEZ). SEBO görünümü ayrı sayfada: `sebo_yukleme_bag.php` "Araç Yükleme Bağları" (aynı kapı `sebo_ye_gorebilir()`; SEBO Araç Yüklemeleri sayfasından bağlantı). Kilit altyapısı aynen çalışır. **Eşleme kutuları (sahip seçimi "araç yüklemesi başına"):** eşleme kipindeyken (`sebo_ye_ekran_modu`) eski tablo, sütunları ve akışı AYNEN kalır; her canlı (iptal/silinmemiş) SEBO araç yüklemesi TEK satırdır (`data-record-id="s{ref}"`), paletleri ▸ ayrıntısında (bizdeki palet fişine bağlantı); SEBO palet fişinden açılmış kayıtlar (`sebo_palet_bag`) ayrı satır OLMAZ; SEBO'ya bağsız eski planlar aynen satırdır. Son sütun **SEBO** kutusu: Eşleşti (yeşil) · Eksik m/n (sarı) · Palet fişi yok · SEBO dışı. Birleşik sıralı sayfalama `sebo_ye_plan_anahtarlari` (depo kısıtlı kullanıcı yalnız palet fişlerinden biri deposundaki SEBO yüklemesini görür), satırlar `sebo_ye_plan_satirlari`; satıra tık yalnız `sebo_ye_gorebilir()` kullanıcıda bağ sayfasını açar. Yalnız görünüm: veri modeli, silme, SEBO yazımı yok.** **v680 (sahip isteği): Yükleme Planları tablosu Palet Fişleri ile AYNI düzende** (`pf-table`, tek mavi bant: başlık + Başlangıç Tarihi + Yazdır · Excel · Düzelt (F4) · Bul (Boşluk) · ＋ F2 - Ekle; hücre seçimi, ok tuşları, sütun taşıma/genişlik/gizleme, alt özet kartları; eski süz satırı ve başlıkla sıralama kalktı). Sütunlar SEBO araç yüklemesinin alanlarıdır (`config/yukleme_plani_liste.php` `ypl_kolonlar`; tercih beyaz listesi `kt_dogrula('records.tablo')` aynı liste, yerel anahtar `asya.records.tablo.v3`): Belge No · Ref · Tarih · Parti No · Ünvan · Nakliyeci · Plaka · Dorse · Şoför · Ürün · Palet · Adet · BRÜT · Dara · NET · Depo · İF Ref · Bek.Ref · Döviz/Kur · Açıklama · Açıklama-2 · İşlem · İşlem Tarihi · Kullanıcı · Şube · SEBO (Ref/Depo/İF Ref/Bek.Ref/Döviz/Şube/SEBO yalnız eşleme kipinde). SEBO dışı planlar aynı sütunlara eşlenir; SEBO'da karşılığı olmayan Ürün Sahibi · Alıcı · Bölge · Casus No vb. tabloda değil ▸ ayrıntısındadır (veri silinmedi). **▸ alt palet listesi EN SOLDA** (sahip düzeltmesi "soluna ekle"; `_detay` sütunu taşınmaz/gizlenmez) ve sayfayla basılmaz: tıklanınca `records.php?detay=s{ref}|r{id}` JSON ile istenir (SEBO ayrıntısı yalnız `sebo_ye_gorebilir()`; yerel ayrıntı depo süzgeçli) — önceki sürümde her satırın palet tablosu gizli basılıyordu (250 satırda ~5,4 MB / 71 bin hücre, sayfa kasıyordu). Satır anahtarı `s{ref}` / `r{id}`; SEBO satırı düzeltilemez (SEBO'da düzeltilir), Sil/Çoğalt yok. Varsayılan son 90 gün (`?baslangic=`), sayfa 250 satır. **Palet Fişleri kasma düzeltmesi:** Ekle/Düzelt açılır listesi en çok 80 satır çizer (kalan sayısı bilgi satırında, arama tüm listede), kart adı arama biçimi önbellekli, tek dinleyici; seçimde tüm tablo taranmaz, parti toplamı yalnız parti/satır değişince hesaplanır. Test: `yukleme_planlari_liste_smoke`, `sebo_yukleme_esleme_smoke`. Diğerleri yer tutucu kalır. `nav_aktif_anahtar()` bu sayfalarda dosya slug'ı döndürür. `sw.js` `SW_MUHASEBE_RE` bu adları önbelleğe almaz (stok.php/kantar.php vb. kapsanmaz). Test: `php scripts/nav_muhasebe_static_smoke.php`.

## Önemli Desenler

> **Fiş Excel'i (v446):** yüklenen dosyayı diske kaydetme; okuma `ReadDataOnly`, `getCalculatedValue` YOK; Excel'den gelen serbest metni `pdks_fis_metin()` ile temizle; fiş yazmak için `pdks_faz8j_toplu_ekle` dışında yol açma.

```php
// Tür-aware yönlendirme
$list_url = ($record['type'] ?? 'yukleme') === 'cikma' ? 'cikmalar.php' : 'records.php';

// CSRF — form
<input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
// CSRF — işlem
csrf_check($_POST['csrf'] ?? null);    // JSON endpoint: JSON body'den
csrf_check($input['csrf'] ?? null);    // csrf_check() JSON-aware: 403+JSON döner

// Audit
audit_log_event('create', 'records', $id, null, $new_vals);
audit_log_event('lock',   'records', $id, $old, ['durum'=>'yuklendi']);

// Kilitli kayıt unlock
// durum=yuklendi → locked_at/locked_by set
// kilit açma → records.unlock gerekli + revision_reason zorunlu

// pc-only / mobile-only (Sprint 31B fix)
// ≥900px: .pc-only → sidebar var, .mobile-only cards gizli (1024px'de)
// <768px: .mobile-only kart, .pc-only gizli
```

---

## Geliştirme Kontrol Listesi

Yeni özellik eklerken:

- [ ] Mobilde taşma var mı? (`overflow-x: clip` korunuyor mu?)
- [ ] Sidebar aktif link tespiti güncellendi mi? (`nav_aktif_anahtar()` içindeki `$a_*` bayrakları — sidebar onu okur)
- [ ] Yeni sayfa bir bölüme mi ait? `nav_aktif_anahtar()` (sidebar + mobil alt çubuk TEK kaynak) listesine ekle.
- [ ] Input mobilde 16px font-size alıyor mu?
- [ ] Yeni tablo `.table-wrap` içinde ve `class="data-table tablo-kart"` mi? (telefonda kart; skill `tasarim-sistemi`)
- [ ] Görsel kontrol yapıldı mı? (`scripts/tasarim_render.php` → `node scripts/_tasarim_kontrol.js` temiz + PNG'lere bakıldı)
- [ ] Print'te görünmemesi gerekenler `@media print { display:none }` içinde mi?
- [ ] Yeni DB kolonu/tablosu varsa migrasyon eklendi mi?
- [ ] Permission kontrolü var mı?
- [ ] Audit logu var mı?
- [ ] Türkçe BÜYÜK HARF kuralına uyuyor mu? (Sunucu yazma yolunda `tr_buyuk()`/`tr_buyuk_alanlar()`/`tr_buyuk_ascii()`, yeni tohum/sabitler büyük harf, teknik/Mail Merkezi istisnaları `data-buyuk-harf="hayir"` — skill `buyuk-harf`)
- [ ] SW cache versiyonu artırıldı mı? (style.css veya kritik dosya değiştiyse) — `config/helpers.php`'deki `APP_SURUM` sabitini de AYNI sayıya çek (sidebar altında gösterilir).
- [ ] **Sürümü artırmadan önce `origin/main`'deki güncel `APP_SURUM`'a bak** — aynı anda iki oturum/PR açıksa ikisi de aynı numarayı alır (v291 iki ayrı özellikle iki kez çıktı, v292'ye çekildi). Aynı numara = Service Worker önbelleği ikinci deploy'da tazelenmez. İkinci PR merge edilmeden önce `git fetch origin main` + sürümü bir üste al.

---

## Yaygın Hatalar

| Hata | Sebep | Çözüm |
|---|---|---|
| Dikey scroll çalışmıyor | `overflow-x: hidden` html'de | `overflow-x: clip` kullan |
| Dropdown overflow'da kesiyor | `overflow: auto` stacking context | `position: fixed` + `getBoundingClientRect()` |
| Dara toplamı 1 eksik | Per-palet yuvarlama | Sadece toplamda yuvarla |
| `type` kolonu bulunamadı | Auto-migration çalışmadı | `migrate.php?run=1` veya phpMyAdmin ALTER TABLE |
| SQLSTATE[HY093] | PDO named param tekrar kullanıldı | Pozisyonel `?` kullan |
| Tutar 100× büyük kaydedildi | `str_replace(['.',','],['','.'])` | `hesap_parse_amount()` kullan |
| Rapor toplamı tutmuyor | Para birimleri toplanmış | `GROUP BY currency` — kurları ayır |
| Personel başkasının masrafını görüyor | `OR user_id IS NULL` ya da `hesap.approve`'u görünürlük sayma | `hesap_kapsam_coz()` + `hesap_kapsam_sql()`; görünürlük yalnız `hesap_sees_all()` |
| Sidebar görünmüyor | SW eski CSS'i cache'den sunuyor | Hard refresh (Ctrl+Shift+R) + SW versiyonu artır |
| CSRF JSON endpoint 400 dönüyor | Eski `csrf_check` plain-text die() | Güncel `csrf_check()` JSON-aware — 403+JSON döner |
| HKS "... doğum tarihi girilmelidir" | `DogumTarihi` sunucuya ulaşmadı (boş ya da yanlış konumda → DataContract sessizce atlar) | Konum SABİT: alfabetik (CepTel < DogumTarihi < KisiSifat), canlı WSDL'de `xs:string`. Konumu değiştirme; merdiven v291'de kaldırıldı |
| HKS "Tc kimlik numarası Mernis sisteminde bulunamadı" (satır HataKodu 21) | DogumTarihi saatli (`00:00:00`) ya da ISO gönderildi; HKS saatsiz `GG.AA.YYYY` bekliyor (kesinleşti 05.10.2026). Veri doğru olabilir | Varsayılan `gtb_tarih` olmalı (`HKS_DOGUM_BICIMI`, `dogum_deney.php`'de "yürürlükteki biçim" kontrol et). Künye/rüsum yok, taslak korunur |
