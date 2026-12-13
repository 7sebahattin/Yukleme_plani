---
name: tasarim-sistemi
description: Projenin TASARIM DİLİ ve görsel kontrol iş akışı (v653): renk/ölçü belirteçleri, kart/düğme/tablo/form/rozet bileşenleri, mobil kart tablo deseni (table.tablo-kart), koyu tema, telefon kuralları ve ekran görüntüsüyle kontrol (scripts/tasarim_render.php + scripts/_tasarim_kontrol.js). Yeni sayfa/sekme/kart/tablo/form/modal yazarken ya da bir ekranın görünümünü değiştirirken HER ZAMAN, kod yazmadan ÖNCE kullan.
---

# Tasarım sistemi — Asya Fresh

> Sahip notu (2026-12): "Yeni yapılan tasarımlar kötü, her işten sonra tasarım düzeltmek yordu." Bu skill bunun önlemidir:
> yeni ekran **ilk seferde** bu dille yazılır ve PR'dan ÖNCE ekran görüntüsüyle kontrol edilir. Kontrol edilmemiş ekran "bitti" sayılmaz.

Bu bir **iş uygulaması** (depo, sevkiyat, muhasebe; çoğu kullanıcı telefonda, sahada). Hedef: sakin, yoğun, okunur, tutarlı.
Her sayfa aynı aileden görünmeli — sayfaya özel "yaratıcı" renk/yazı tipi/gölge EKLEME. `frontend-design` eklentisinin
"özgün görsel kimlik" önerileri bu projede yalnız **kalite tabanı** (mobil, odak, erişilebilirlik, ekran görüntüsüyle öz-eleştiri)
için geçerlidir; estetik yön BU dosyadır.

## 1. Belirteçler (yalnız bunları kullan — `assets/style.css` `:root` + `html[data-theme="dark"]`)

| Amaç | Belirteç |
|---|---|
| Zemin / kart / gömülü yüzey | `--bg` · `--card` · `--surface-2` |
| Yazı / ikincil yazı | `--text` · `--muted` (sınıf `.muted`) |
| Kenarlık | `--border` · `--border-strong` |
| Ana renk | `--primary` · `--primary-dark` · `--primary-soft` |
| Durum | `--success(-soft)` · `--warn(-soft)` · `--danger(-soft)` |
| Köşe / gölge | `--radius` (10px) · `--radius-sm` (6px) · `--shadow` |

- Sabit hex YAZMA (yalnız durum rozetlerinde var olan sınıfları kullan). `var(--surface)` YOKTUR — kullanma.
- Her yeni renk/zemin koyu temada da okunmalı: belirteç kullanırsan kendiliğinden olur; sabit renk yazdıysan `html[data-theme="dark"]` karşılığını ekle.
- Yazı tipi, boyut ölçeği ve kök boyut style.css'ten gelir (masaüstü %80 ölçek, v579). Sayfaya `font-family` koyma.

## 2. Bileşenler (önce var olanı kullan, yenisini icat etme)

| İhtiyaç | Kullan | KULLANMA |
|---|---|---|
| Bölüm kutusu | `.card` (+ `h2` başlık) | kendi gölgeli div'in |
| Sayfa başlığı | `.page-head` (`h1` + `.muted` açıklama + `.page-head-actions`) | |
| Düğme | `.btn` · `.btn-primary` (sayfada TEK ana eylem) · `.btn-sm` | çıplak `<button>` |
| Sekme / süzgeç çipi | `.pill` / `.pill.active` (modülün kendi sekme sınıfı varsa onu) | |
| **Tablo** | `<div class="table-wrap"><table class="data-table tablo-kart">` | `class="table"` (Bootstrap alışkanlığı — style.css'te STİLİ YOK, tablo çıplak çizilir) |
| Uyarı / sonuç | `.flash .flash-success/.flash-error` · `.empty` (boş durum: ne yapılacağını söyler) | |
| Modal | `.pm-overlay` + `.pm-dialog` (z-index ≥ 600; içinde `<form>` varsa CLAUDE.md "Modal içinde form" kuralı) | |
| Durum rozeti | modülün rozet sınıfı (`.badge-*`, `.sebo-rozet …`) | düz renkli metin |

## 3. Mobil kart tablo deseni — `table.tablo-kart` (v653, ORTAK)

**Telefonda (<768px) yatay kayan tablo YASAK.** Kullanıcı sağdaki sütunları görmez (SEBO Eşleme raporu böyle kesik çıktı).
Her listeleme/rapor tablosuna `tablo-kart` ekle:

```html
<div class="table-wrap"><table class="data-table tablo-kart">
  <thead><tr><th>Tür</th><th>SEBO kartı</th>…</tr></thead>
  <tbody><tr><td>CARİ</td><td class="sayi">235</td>…</tr></tbody>
</table></div>
```

- <768px'te her satır bir KART olur, her hücre "başlık · değer" satırı. Başlıkları `assets/app.js` thead'den `data-label` olarak yazar (colspan hesaba katılır; elle `data-label` verirsen korunur). ≥768px'te tablo hiç değişmez.
- İlk hücre kartın başlığıdır (kalın, sola yaslı) → ilk sütuna en ayırt edici alanı koy (tarih/belge no/ad).
- Tek hücreli satır (`colspan`; "Kayıt yok.") etiketsiz tam genişlik (`.tk-tek`). Boş hücre telefonda gizlenir.
- Seçim kutusu / textarea / form / liste / blok içerikli hücre `.tk-dikey` olur (başlık üstte, içerik tam genişlik); kısa `input` satırda sağda yarım genişlik kalır.
- `tr[hidden]` gizli kalır (arama süzgeçleri `tr.hidden = …` kullansın, `style.display` değil).
- **JS ile sonradan satır eklersen** `window.tabloKartEtiketle(kap)` çağır (örnek: `assets/sebo_gonderim.js` "Satır ekle").
- Bilinçli istisna (ör. puantaj ızgarası gibi gerçek ızgara): `tablo-kart` koyma, kabına `data-tasarim="serbest"` ver ve neden yatay kaydığını yorumla.
- Test: `node scripts/tablo_kart_smoke.js`.

## 4. Telefon kuralları (CLAUDE.md'deki kritik kuralların tasarım özeti)

- `html { overflow-x: clip }` — `hidden` YASAK (iOS dikey kaydırmayı kilitler). Sayfa hiçbir genişlikte yatay taşmaz.
- Telefonda input/select/textarea yazı boyu ≥ 16px (iOS yakınlaştırması).
- Alt çubuk payı `--bn-h` (sabit px yok); sabit/alt yapışkan öğeler `env(safe-area-inset-bottom)`.
- Dokunma hedefi ≥ 32px (tercihen 40px). Yan yana düğmeler `flex-wrap: wrap`.
- Izgara formlar telefonda tek sütun (`grid-template-columns: 1fr`); etiket–değer listeleri (`dl`) iki dar sütun (etiket ≤ %42), tek sütuna yığma (ekranı gereksiz uzatır).
- Sınıf/kimlik/data-* adında `ad`/`ads`/`advert`/`sponsor`/`banner` parçası KULLANMA (reklam engelleyici gizler, v556).

## 5. Yazı (ekrandaki metin)

- Kullanıcının dili: "Gönderim kapalı: taslak hazırlanabilir, SEBO'ya hiçbir şey gönderilmez." gibi — ne olduğunu ve ne yapılacağını söyle. Teknik terim (tablo/kolon/HMAC) kullanıcı metnine girmez.
- Düğme ne yapacağını söyler ("SEBO'ya gönder", "Kaydet") ve akış boyunca aynı adı taşır; sonuç mesajı aynı fiili kullanır.
- Boş durum yön verir ("Kayıt yok. Yeni taslak için + Yeni taslak."), hata nasıl düzeltileceğini söyler.
- Açıklama paragrafını kısa tut; aynı bilgiyi her kartta tekrarlama.
- Veri girişi Türkçe BÜYÜK HARF (skill `buyuk-harf`); KG ekranda tam sayı, virgülsüz.

## 6. ZORUNLU görsel kontrol (PR'dan / "canlıya al"dan önce)

Yeni ya da görünümü değişen HER ekran için:

```bash
# 1) Modülün smoke testini kalıcı SQLite ile çalıştır → örnek veri dolar
CARI_E2E_DB=/tmp/tk.sqlite php scripts/<modul>_smoke.php
# 2) Gerçek sayfaları HTML'e çiz (yönetici olarak; sekme/ayrıntı için GET JSON)
CARI_E2E_DB=/tmp/tk.sqlite php scripts/tasarim_render.php /tmp/tk <sayfa>.php '{}' <sayfa>.php '{"sekme":"..."}'
# 3) 390 / 768 / 1280px + koyu tema: hata denetimi + ekran görüntüleri (<ad>_<genişlik>.png)
node scripts/_tasarim_kontrol.js /tmp/tk/*.html
```

- `_tasarim_kontrol.js` HATA sayar: sayfa yatay taşması · kabından taşan tablo · telefonda yatay kayan tablo · `data-table`'sız tablo · <16px girdi · JS hatası. Temiz çıkmadan bitti deme.
- Sonra PNG'lere **gerçekten bak** (Read aracı): hizalama, boşluk, kesik metin, tekrarlanan bilgi, boş/tek kayıtlı durum. Test düzen hatasını ölçer, çirkinliği ölçmez.
- Smoke'u `cari_t_istek` harness'ını kullanmayan modüllerde kendi render betiğini kullan (ör. `roles_modal_render.php`, `siparis_ui_render.php`) ve çıktıyı yine `_tasarim_kontrol.js`'e ver.
- Kullanıcıya teslimde telefon ekran görüntüsünü dosya olarak gönder (SendUserFile) — "mobilde düzgün" demek yetmez.

## 7. Eklentiler

- `frontend-design` (claude.ai hesabından senkron eklenti): yeni ekranın düzenini planlarken yükle; kalite tabanı + öz-eleştiri için. Estetik yön için bu skill kazanır.
- `code-review` (claude.ai eklentisi) / `/code-review`: "canlıya al"dan önce PR farkına çalıştır; ardından `kural-denetcisi` ajanı CLAUDE.md kurallarını denetler.
