// =========================================================
// scripts/tablo_kart_smoke.js — ORTAK «mobil kart tablo» deseni (v653; skill `tasarim-sistemi`).
//   GERÇEK assets/style.css + assets/app.js ile satır içi örnek: `table.data-table.tablo-kart`.
//   Telefon (390px): sayfa/tablo yatay kaymaz · thead gizli · her satır kart · hücrede thead'den gelen data-label (colspan
//   hesaba katılır, elle verilen korunur) · tek hücreli satır etiketsiz (.tk-tek) · select/form/liste hücresi dikey (.tk-dikey)
//   · tr[hidden] gizli kalır · sonradan eklenen satır `tabloKartEtiketle()` ile etiket alır · koyu tema kart zemini okunur.
//   Masaüstü (1280px): normal tablo (thead görünür, satır table-row) — desen masaüstünü DEĞİŞTİRMEZ.
//   Ayrıca SEBO ekranlarının tüm tabloları `data-table … tablo-kart` taşır (statik).
// =========================================================
'use strict';
const { chromium } = require('playwright');
const fs = require('fs'), path = require('path'), os = require('os');
const ROOT = path.resolve(__dirname, '..');
let gecti = 0, kaldi = 0;
const ok = (ad, kosul, ek) => { if (kosul) { gecti++; console.log('  ✓ ' + ad); } else { kaldi++; console.log('  ✗ ' + ad + (ek ? ' — ' + ek : '')); } };

const html = `<!DOCTYPE html><html lang="tr"><head><meta charset="utf-8"><base href="file://${ROOT}/">
<meta name="viewport" content="width=device-width, initial-scale=1"><link rel="stylesheet" href="assets/style.css"></head>
<body><main class="container"><div class="card"><div class="table-wrap">
<table class="data-table tablo-kart" id="t">
<thead><tr><th>Tür</th><th>SEBO kartı</th><th colspan="2">Palet fişinde kullanılan / eşleşen</th><th>Kullanılan ama eşleşmeyen uzun başlık</th><th>Seç</th><th>Açıklama</th></tr></thead>
<tbody>
<tr id="r1"><td>CARİ</td><td class="sayi">235</td><td class="sayi">106</td><td class="sayi">99</td><td class="sayi" data-label="Elle">7</td><td><select><option>ÇOK UZUN BİR SEÇENEK METNİ — SEBO: ÇOK UZUN BİR SEÇENEK</option></select></td><td><ul><li>başlık CARI_REF: beklenen «102», SEBO «»</li></ul></td></tr>
<tr id="r2"><td>STOK (ÜRÜN)</td><td class="sayi">118</td><td class="sayi">35</td><td class="sayi">30</td><td class="sayi">5</td><td><input type="text" value="12"></td><td><form><input type="text" value="NOT"><button class="btn btn-sm">Güncelle</button></form></td></tr>
<tr id="rgizli" hidden><td>GİZLİ</td><td>1</td><td>1</td><td>1</td><td>1</td><td></td><td></td></tr>
<tr id="rbos"><td colspan="7">Kayıt yok.</td></tr>
</tbody>
<tfoot><tr id="rtop"><th colspan="2">Toplam</th><th class="sayi">141</th><th class="sayi">129</th><th class="sayi">12</th><th></th><th></th></tr></tfoot>
</table></div></div></main><script src="assets/app.js"></script></body></html>`;

(async () => {
  const dosya = path.join(os.tmpdir(), 'tablo_kart_smoke_' + process.pid + '.html');
  fs.writeFileSync(dosya, html);
  const b = await chromium.launch();
  try {
    console.log('=== Telefon (390px) ===');
    const p = await b.newPage({ viewport: { width: 390, height: 844 } });
    const hatalar = []; p.on('pageerror', e => hatalar.push(String(e.message || e)));
    await p.goto('file://' + dosya); await p.waitForTimeout(200);
    const m = await p.evaluate(() => {
      const q = s => document.querySelector(s), cs = (s, k) => getComputedStyle(q(s))[k];
      const wrap = q('.table-wrap');
      return {
        sayfaTasma: document.documentElement.scrollWidth - document.documentElement.clientWidth,
        wrapTasma: wrap.scrollWidth - wrap.clientWidth,
        theadYukseklik: q('#t thead').getBoundingClientRect().height,
        trDisplay: cs('#r1', 'display'), tdDisplay: cs('#r1 td', 'display'),
        trKenar: cs('#r1', 'borderTopWidth'),
        etiketler: [...document.querySelectorAll('#r1 td')].map(td => td.getAttribute('data-label')),
        once: getComputedStyle(document.querySelector('#r1 td:nth-child(2)'), '::before').content,
        tekSinif: q('#rbos td').classList.contains('tk-tek'),
        tekOnce: getComputedStyle(q('#rbos td'), '::before').content,
        dikeySelect: q('#r1 td:nth-child(6)').classList.contains('tk-dikey'),
        dikeyListe: q('#r1 td:nth-child(7)').classList.contains('tk-dikey'),
        dikeyForm: q('#r2 td:nth-child(7)').classList.contains('tk-dikey'),
        kisaInputSatirda: !q('#r2 td:nth-child(6)').classList.contains('tk-dikey'),
        selectGenislik: q('#r1 select').getBoundingClientRect().width, kartGenislik: q('#r1').getBoundingClientRect().width,
        gizli: q('#rgizli').getBoundingClientRect().height,
        topEtiket: [...document.querySelectorAll('#rtop th')].map(th => th.getAttribute('data-label')),
        topTek: q('#rtop th').classList.contains('tk-tek'),
        bosHucreGizli: q('#rtop th:nth-child(5)').getBoundingClientRect().height === 0,
      };
    });
    ok('sayfa yatay taşmaz', m.sayfaTasma <= 0, m.sayfaTasma + 'px');
    ok('tablo kabı yatay kaydırma istemez', m.wrapTasma <= 0, m.wrapTasma + 'px');
    ok('thead görsel olarak gizli (ekran okuyucuda kalır)', m.theadYukseklik <= 1);
    ok('satır kart: block + kenarlık', m.trDisplay === 'block' && parseFloat(m.trKenar) >= 1, m.trDisplay + ' ' + m.trKenar);
    ok('hücre etiket:değer satırı (flex)', m.tdDisplay === 'flex', m.tdDisplay);
    ok('data-label thead\'den (colspan hesaba katılır, elle verilen korunur)',
      JSON.stringify(m.etiketler) === JSON.stringify(['Tür', 'SEBO kartı', 'Palet fişinde kullanılan / eşleşen', 'Palet fişinde kullanılan / eşleşen', 'Elle', 'Seç', 'Açıklama']), JSON.stringify(m.etiketler));
    ok('etiket ::before ile görünür', m.once === '"SEBO kartı"', m.once);
    ok('tek hücreli satır .tk-tek ve etiketsiz', m.tekSinif && (m.tekOnce === 'none' || m.tekOnce === 'normal'), m.tekOnce);
    ok('select / liste / form hücresi dikey (.tk-dikey)', m.dikeySelect && m.dikeyListe && m.dikeyForm);
    ok('kısa input hücresi satırda kalır', m.kisaInputSatirda);
    ok('dikey hücrede select kart içine sığar', m.selectGenislik > 0 && m.selectGenislik <= m.kartGenislik, m.selectGenislik + '/' + m.kartGenislik);
    ok('tr[hidden] gizli kalır', m.gizli === 0);
    ok('tfoot: colspan başlık tek, sayılar thead etiketli', m.topTek && m.topEtiket[1] === 'Palet fişinde kullanılan / eşleşen' && m.topEtiket[3] === 'Kullanılan ama eşleşmeyen uzun başlık' && m.topEtiket[4] === 'Seç', JSON.stringify(m.topEtiket));
    ok('boş hücre gizli', m.bosHucreGizli);
    await p.evaluate(() => {
      const tr = document.createElement('tr'); tr.id = 'ryeni';
      tr.innerHTML = '<td>YENİ</td><td>1</td><td>2</td><td>3</td><td>4</td><td></td><td></td>';
      document.querySelector('#t tbody').appendChild(tr); window.tabloKartEtiketle(document);
    });
    ok('sonradan eklenen satır tabloKartEtiketle() ile etiket alır', await p.evaluate(() => document.querySelector('#ryeni td:nth-child(2)').getAttribute('data-label') === 'SEBO kartı'));
    await p.evaluate(() => document.documentElement.setAttribute('data-theme', 'dark'));
    const koyu = await p.evaluate(() => ({ zemin: getComputedStyle(document.querySelector('#r1')).backgroundColor, kap: getComputedStyle(document.querySelector('.table-wrap')).backgroundColor }));
    ok('koyu tema: kart zemini koyu, kap saydam', !/255, 255, 255/.test(koyu.zemin) && /rgba\(0, 0, 0, 0\)|transparent/.test(koyu.kap), JSON.stringify(koyu));
    ok('JS hatası yok', !hatalar.length, hatalar.join(' | '));
    await p.close();

    console.log('=== Masaüstü (1280px) ===');
    const d = await b.newPage({ viewport: { width: 1280, height: 900 } });
    await d.goto('file://' + dosya); await d.waitForTimeout(200);
    const k = await d.evaluate(() => ({
      tr: getComputedStyle(document.querySelector('#r1')).display, td: getComputedStyle(document.querySelector('#r1 td')).display,
      thead: document.querySelector('#t thead').getBoundingClientRect().height, once: getComputedStyle(document.querySelector('#r1 td:nth-child(2)'), '::before').content,
    }));
    ok('masaüstünde normal tablo (table-row / table-cell)', k.tr === 'table-row' && k.td === 'table-cell', k.tr + ' ' + k.td);
    ok('masaüstünde thead görünür, etiket çizilmez', k.thead > 10 && (k.once === 'none' || k.once === 'normal'), k.thead + ' ' + k.once);
    await d.close();

    console.log('=== Statik: SEBO ekranları ===');
    const dosyalar = ['sebo_esleme.php', 'sebo_gonderim.php', 'sebo_izleme.php', 'sebo_palet_fisleri.php', 'sebo_yukleme_fisleri.php', 'ihracat_maliyet.php', 'sebo_alis_faturalari.php', 'config/sebo_alis_ui.php', 'config/fatura_alis_liste.php', 'sebo_kasa_fisleri.php', 'sebo_cari_hareketler.php', 'config/sebo_yukleme_gonderim_ui.php', 'config/sebo_ek_ayna_ui.php'];
    let tablo = 0, eksik = [];
    for (const f of dosyalar) {
      const k = fs.readFileSync(path.join(ROOT, f), 'utf8').replace(/\nfunction \w*yazdir\w*\([\s\S]*?\n}\n/g, '\n');   // yazdırma şablonları kâğıt içindir, kart olmaz
      for (const t of k.match(/<table\b[^>]*>/g) || []) { tablo++; if (!/class="data-table [^"]*tablo-kart/.test(t)) eksik.push(f + ': ' + t); }
    }
    ok('SEBO ekranlarındaki ' + tablo + ' tablonun hepsi data-table + tablo-kart', tablo >= 13 && !eksik.length, eksik.join(' · '));
    const js = fs.readFileSync(path.join(ROOT, 'assets/sebo_gonderim.js'), 'utf8');
    ok('SEBO gönderim satır ekle → tabloKartEtiketle çağrılır', js.includes('tabloKartEtiketle'));
  } finally {
    await b.close();
    fs.unlinkSync(dosya);
  }
  console.log(`\n${gecti} geçti, ${kaldi} kaldı`);
  process.exit(kaldi ? 1 : 0);
})();
