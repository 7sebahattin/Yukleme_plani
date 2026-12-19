---
name: invoice-arsiv
description: Invoice Hazırla (v647; invoice_hazirla.php, invoice_kaydet.php, config/invoice_core.php, assets/invoice.js/css, assets/invoice/): A4 ihracat invoice editörü (contenteditable şablon), invoices arşivi (kaydet/güncelle/çoğalt/kalıcı sil), JSON dışa/içe aktarım, window.print ile tek sayfa A4 PDF, GİB e-fatura PDF'inden doldurma + eşleştirme. invoice_* dosyalarına dokunurken kullan.
---

# Invoice Hazırla (invoice_*) — v647

Sidebar › **Fatura** grubu › "Invoice Hazırla" (`nav_muhasebe_gruplari()['fatura']`, Fatura Tanımları'ndan önce). Görsel/baskı referansı sahibin verdiği `agronatural_invoice_sablon_v5.html` şablonudur: A4 210×297 mm, tablo oranları, yazı tipleri, varsayılan içerik. Şablondaki base64 görseller `assets/invoice/{logo,kase,amblem}.png` olarak ayrıldı.

## Dosyalar
- `invoice_hazirla.php` — YALNIZ GET. Liste (arama `?ara=`: no / alıcı / ihracatçı / konteyner / parti) + editör (`?id=` düzenle, `?kopya=` çoğalt, `?yeni=1`; `&yazdir=1` açılınca yazdırır, `&ef=1` e-fatura verisini sessionStorage'dan uygular). Başlangıç verisi `<script type="application/json" id="invBaslangic">` (`invoice_json_gom()`, `</script>` kaçışlı).
- `invoice_kaydet.php` — TEK yazma ucu (POST + `csrf_check` + JSON). `islem`: `kaydet` (id>0 → edit, yoksa create; aynı fatura no varsa 409 + `ayni_no`, istemci onaylarsa `ayni_no_onay=1`), `sil` (delete, KALICI), `efatura_oku` (create VEYA edit). Tablo yoksa 503.
- `config/invoice_core.php` — şema (`invoice_tablolar/hazir/migrate`), temizleme, özet, liste, kaydet/sil, e-fatura ayrıştırma + eşleştirme, `invoice_assets()/invoice_scripts()`.
- `assets/invoice.css` (şablon kuralları `#invoicePage` altında kapsüllü; print bloğu) · `assets/invoice.js` (IIFE; liste + editör).

## Değiştirmeden önce oku (tuzaklar)
- **Şema yalnız migrate.php › "Invoice Arşivi" kartı** (`mg_kart_ac('invoice')`, `ne=invoice` dalı, audit `migrate/invoice`). Sayfa/uç ALTER/CREATE ATMAZ; tablo yoksa sayfa kurulum notu, uç 503 döner.
- **Roller (varsayılan KAPALI):** `muhasebe.invoice_hazirla.read` (sayfa, `muhasebe_sayfa_can`) + `.create|.edit|.delete` (`muhasebe_sayfa_islemli()` listesinde; kapı `invoice_can($eylem)` → `muhasebe_sayfa_islem_can`). Tohum/türetme YOK; `muhasebe.fatura.*` veya `users.admin` bu sayfayı AÇMAZ. Arayüz düğmeleri izin başına çizilir (`izin` nesnesi), asıl koruma uçta.
- **HTML beyaz liste iki yerde, AYNI kurallarla:** sunucu `invoice_html_temizle()` (DOMDocument; yalnız br/b/strong/i/em/u/span/div/p/sub/sup, yalnız `style` içinde font-size/weight/style/text-decoration/text-align; script/style/iframe/… içerikleriyle atılır) ve istemci `temizle()` (applyState, JSON içe aktarım, e-fatura). Birini değiştirirsen ötekini de değiştir; `invoice_smoke` §1 XSS vakalarını sınar.
- **Sayı çözme aynası:** `invoice_sayi_coz()` (PHP) = JS `parseNum` (Türkçe binlik nokta / ondalık virgül, `$`/`KG` ekleri). Toplam sunucuda yeniden hesaplanır (`invoice_toplam_hesapla`), özet kolonu `grand_total` ondan beslenir.
- **BÜYÜK HARF istisnası (sahip kararı 1):** A4 alan `#invoicePage` `data-buyuk-harf="hayir"` taşır (İngilizce ihracat belgesi, e-posta, karışık harfli adres). Arama/özet kolonları büyük harf saklanır: ad alanları `tr_buyuk`, fatura/konteyner no `tr_buyuk_ascii`, Parti No `tr_buyuk`. JS'te düz `.toUpperCase()` YASAK (anahtar karşılaştırmada `toLocaleUpperCase('tr-TR')`).
- **Yazdırma:** yalnız `window.print()` (ücretli kütüphane / dış API yok). `@page { size: A4 portrait; margin: 0; }`; print'te `body.inv-sayfa *:not(.inv-yol):not(#invoicePage):not(#invoicePage *)` gizlenir — `#invoicePage`'in ataları JS ile `.inv-yol` işaretlenir (`invYolIsaretle`); sayfayı yeni bir kaba taşırsan işaretleme otomatik gelir, CSS'te ata seçici YAZMA. Şablonun beforeprint/afterprint mantığı korunur: yazdırma sırasında `contenteditable` kaldırılır, sonra geri yüklenir; görseller yüklenmeden yazdırılmaz.
- **E-fatura PDF'i diske KAYDEDİLMEZ (sahip kararı 2):** uç dosyayı `siparis_pdf_oku()` (saf PHP, exec yok) ile okur ve `@unlink` eder; audit'e yalnız özet (no, parti, satır sayısı, eşleşen id'ler). İstemci sonucu sessionStorage `asya_invoice_ef` ile editöre taşır (sunucuda saklanmaz).
- **E-fatura ayrıştırma** (`invoice_efatura_coz`): y yönü "Sıra" başlığı ile toplam etiketinden saptanır (iki PDF yönü de çalışır); kalem sütunları başlık kümelerinden (x, küme max ≤12 zincirleme) bulunur, satırlar Sıra numaralarının orta noktalarından bölünür. Açıklamada parantez içi İngilizce ad, "BRÜT … KG" → gross, Kap Adet → palet, GTİP ilk 8 hane (baştaki 0 atılır) → HS Code, Swift'te sondaki `XXX` atılır. Eşleştirme: aynı fatura no → `mevcut`; yoksa benzer alıcının SON faturası, o da yoksa benzer ihracatçınınki → `sablon` (adres/e-posta/banka/notlar oradan; alıcı farklıysa adres e-faturadan, e-posta boş). Konteyner no e-faturada yoktur → yeni faturada boş bırakılır.
- **Silme KALICI (sahip kararı 3), her zaman onaylı:** listede ve editörde `confirm('… KALICI olarak silinsin mi? …')`; audit eski değerleri (≤60 KB ise payload dahil) saklar.
- **Kirli durum:** açılış hâli "temiz"; değişiklik yerel taslağa (`localStorage asya_invoice_taslak_v1`) yazılır, yeniden açılışta geri yükleme bandı çıkar; kaydedilmemiş değişiklikte `beforeunload` uyarısı; Ctrl+S kaydeder.
- Gerçek firma/kişi verisi fikstüre/teste KONMAZ (`fixtures/invoice_efatura_segmentler.json` anonimdir; `invoice_smoke` §10 denetler).

## Test
- `php scripts/invoice_smoke.php` (geçici SQLite; temizleme, sayı, kaydet/sil/audit, Roller, e-fatura ayrıştırma + sentetik PDF yükleme ve geçici dosyanın silinmesi, sayfa). Gerçek bir PDF ile ek doğrulama: `INVOICE_ORNEK_PDF=<yol> php scripts/invoice_smoke.php` (dosya repoya KONMAZ).
- `node scripts/invoice_ui_smoke.js` (Playwright; köprü `_invoice_e2e_sunucu.js` + `_invoice_istek.php`): yeni fatura + Oto Hesap + Kaydet, yeniden aç, büyük harf istisnası, print'te yalnız fatura + tek A4 sayfa PDF, e-faturadan oluştur → kaydet, çoğalt, silme onayı, mobil 390px taşma.
- İlgili: `nav_muhasebe_static_smoke` · `muhasebe_rol_smoke` · `migrate_panel_smoke` · `buyuk_harf_static_smoke` · `rol_kapilari_smoke`.

## CONTAINER NO etiketi düzenlenebilir (v647 sonrası)
`CONTAINER NO` etiketi (`data-field="containerLabel"`, `.kv-key`) contenteditable'dır: sahip bu alana bazen sipariş no, bazen konteyner, bazen plaka yazıyor. Etiket de `invoice_alan_anahtarlari()` beyaz listesindedir; eski kayıtlarda anahtar yoksa şablondaki varsayılan "CONTAINER NO" kalır (applyState yalnız gelen anahtarları yazar). Özet kolon `container_no` yalnız DEĞERİ (`containerNo`) tutar, etiketi değil.

## v669: firma profilleri, sol panel, düzenlenebilir etiketler
- **Firma seçimi** (`invoice_firmalar()` — config/invoice_core.php; TEK yer): Agronatural + Asya Fresh. Seçince üst logo (`assets/invoice/logo_agronatural.png` / `logo.png`), alt bilgi satırları + amblem + renk çubuğu ve İHRACATÇI/banka alanları yazılır; sonra elle düzenlenir. Payload'da `firma` anahtarı (beyaz liste); `firma` boş eski kayıt = eski (Asya) görünüm. Yeni firma = o diziye satır + logo dosyası. Anahtarı olmayan alana dokunulmaz, `''` alanı temizler (Asya'da banka boş: yanlış firmaya Agronatural IBAN'ı basılmasın).
- **Kaşe & İmza KALDIRILDI** (düğme, `stampVisible`, HTML/CSS). `kase.png` dosyası yerinde (silme); eski kayıttaki `stampVisible` yok sayılır.
- **Tüm etiketler düzenlenebilir:** `lbl*` / `th*` data-field anahtarları `invoice_alan_anahtarlari()` beyaz listesinde; yeni etiket eklersen ikisine de ekle.
- **Sol panel:** ≥1200px sidebar yanında dikey `.inv-arac` (sticky), dar ekranda üstte yatay kart; ayrıca para birimi seçici (`invPara`), "Son satırı çoğalt", palet/koli/kg özet satırı (`invOzet`).
