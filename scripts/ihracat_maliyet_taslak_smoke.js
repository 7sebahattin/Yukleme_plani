// =========================================================
// scripts/ihracat_maliyet_taslak_smoke.js — İhracat ve Maliyet Aşama 3 (Taslak düzenleme) tarayıcı testi
//   Gerçek assets/sebo_fatura_hazirla.js + assets/ihracat_maliyet.css + assets/sebo_esleme.css + assets/style.css.
//   Kapsam: F10 kaydet (A3.3), beforeunload + Kaydedilmedi rozeti (A3.2), belirsiz sayı dialogu F10 ile (A1.4),
//   açıklama sayacı (A3.6), Ek 1 canlı K/Z (fiyat yok), 1280px Satırlar yatay taşma yok (A3.4), 390px mobil (A3.7), v741 Maliyetler penceresi.
//   node scripts/ihracat_maliyet_taslak_smoke.js  → çıkış 0 = geçti (Playwright yoksa ATLANDI).
// =========================================================
'use strict';
const http = require('http'), fs = require('fs'), path = require('path');
let pw;
try { pw = require(process.env.PW_PATH || 'playwright'); }
catch (e) {
  try { pw = require('/opt/node-tools/node_modules/playwright'); }
  catch (e2) {
    try { pw = require('/opt/node22/lib/node_modules/playwright'); }
    catch (e3) { console.log('Playwright bulunamadi — test ATLANDI (hata degil).'); process.exit(0); }
  }
}

const ROOT = path.resolve(__dirname, '..');
let fail = 0, n = 0;
const ok = (ad, k, ip) => { n++; if (!k) fail++; console.log(ad.padEnd(96) + (k ? 'OK' : '*** FAIL' + (ip !== undefined ? '\n    → ' + ip : ''))); };

let sonPost = null;
let postSay = 0;

function satirHtml(id, no, stok, ad, safi, fiyat, tutar, sinif) {
  return `  <tr class="im-secilir${sinif}" tabindex="0" data-satir="${id}" data-no="${no}" data-stok="${stok}" data-amb="7" data-safi="${safi}" data-im-urun="${ad}" data-im-a="0" data-im-b="0" data-im-c="0" data-im-d="0" data-im-fiyat="0" data-im-maliyet="0,00" data-im-kz="" data-im-eksik="">
    <td class="im-h-urun">${ad}</td><td class="im-h-amb">KASA 10 KG</td><td class="sayi">2</td><td class="sayi">100</td><td class="sayi">${safi}</td>
    <td class="sayi im-h-giris im-h-fire"><input class="im-giris im-giris-fire" type="text" inputmode="decimal" name="fire[${id}]" data-sfh="fire" aria-label="Fire" value="0"></td>
    <td class="sayi im-h-fkg" data-sfh="net">${safi}</td>
    <td class="sayi im-h-giris im-h-fiyat"><input class="im-giris im-giris-fiyat" type="text" inputmode="decimal" name="fiyat[${id}]" data-sfh="fiyat" aria-label="Fiyat" value="${fiyat}"><span class="im-kaynak-alt">elle</span></td>
    <td class="sayi im-h-giris im-h-tutar"><input class="im-giris im-giris-tutar" type="text" inputmode="decimal" name="tutar[${id}]" data-sfh="tutar" aria-label="Tutar" value="${tutar}"><input type="hidden" name="tutar_elle[${id}]" data-sfh="tutar_elle" value="0"></td>
    <td class="sayi im-h-mf" data-sfh="kg_maliyet_tl">20</td><td class="sayi im-h-kz" data-sfh="satir_kz"></td>
    <td class="im-h-dagilim"><div class="im-kutular"><span data-im-kutu="a"><i>Ürün</i><b>0</b></span><span data-im-kutu="b"><i>Ambalaj</i><b>0</b></span><span data-im-kutu="c"><i>Palet</i><b>0</b></span><span data-im-kutu="d"><i>Ortak</i><b>0</b></span></div></td>
  </tr>`;
}

function maliyetHtml(id, grup, kalem, tanim, miktar, hes, fiyat, tutar, son) {
  const bos = fiyat === '';
  return `  <tr id="im-maliyet-${id}"${bos ? ' class="im-eksik-satir" data-eksik-fiyat="1" data-fark="1"' : ''} data-maliyet="${id}" data-grup="${grup}" data-urun="5" data-tanim="${tanim}" data-hes="${hes}" data-miktar="${miktar}" data-fiyat="${fiyat}">
    <td class="imm-h-grup"><b>${grup}</b></td><td class="imm-h-kalem"><b>${kalem}</b><small>DOMATES</small></td>
    <td class="sayi imm-h-miktar">${grup === 'A' ? `<input class="im-giris" type="text" inputmode="decimal" name="mmiktar[${id}]" data-sfh="mmiktar" aria-label="Miktar" value="${miktar}">` : `<span data-sfh="mmiktar_metin" data-deger="${miktar}">${miktar}</span>`}</td>
    <td class="sayi imm-h-fiyat"><input class="im-giris im-giris-fiyat" type="text" inputmode="decimal" name="mfiyat[${id}]" data-sfh="mfiyat" aria-label="Fiyat" placeholder="fiyat gir" value="${fiyat}">${son}</td>
    <td class="sayi imm-h-hes">${hes || '<span class="muted">yok</span>'}</td><td class="sayi imm-h-fark"><span class="imm-fark${hes ? ' imm-ayni' : ''}" data-sfh="mfark">${hes ? 'aynı' : ''}</span></td>
    <td class="sayi imm-h-tutar"><input class="im-giris im-giris-tutar" type="text" inputmode="decimal" name="mtutar[${id}]" data-sfh="mtutar" aria-label="Tutar" value="${tutar}"><input type="hidden" name="mtutar_elle[${id}]" data-sfh="mtutar_elle" value="0"></td>
  </tr>`;
}

function sayfaHtml(kirli = false, dovizBos = false) {
  const tutarVal = kirli ? '2500,00' : '1500,00';
  const fiyatVal = kirli ? '2,5' : '1,5';
  const dovHtml = dovizBos
    ? '<label class="im-alan im-a-doviz"><span>Döviz</span><select name="dov_ref" data-sfh="doviz" data-sfh-doviz><option value="">Seçin…</option><option value="1" data-kod="TL">TL</option><option value="3" data-kod="EUR">EUR</option></select></label>'
    : '<div class="im-alan im-salt im-a-doviz"><span>Döviz</span><b>USD</b></div>';
  const dv = dovizBos ? '' : 'USD';
  const kurVal = dovizBos ? '' : '40';
  return `<!doctype html><html lang="tr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<link rel="stylesheet" href="/assets/style.css">
<link rel="stylesheet" href="/assets/sebo_esleme.css">
<link rel="stylesheet" href="/assets/pencere-tasarim.css">
<link rel="stylesheet" href="/assets/ihracat_maliyet.css">
</head><body>
<aside class="desktop-sidebar" aria-label="Yan menü"><div class="sidebar-brand"><span class="sidebar-brand-name">Asya Fresh</span></div></aside>
<main class="container"><div class="sebo-sayfa im-sayfa pt pt-sayfa">
<div class="card im-ust"><div class="im-ust-sol"><h1>Fatura 700 <span class="sebo-rozet sfh-elle">Taslak</span></h1></div>
<div class="im-dugmeler"><button type="button" class="btn btn-sm im-not-ac" data-im-not-ac aria-haspopup="dialog">Notlar</button><details class="im-yazdir-menu"><summary class="btn btn-sm">Yazdır ▾</summary><div class="im-yazdir-liste" role="menu"><a href="ihracat_maliyet_yazdir.php?taslak=1" target="_blank" rel="noopener" data-im-yazdir-link>Fatura</a><a href="ihracat_maliyet_yazdir.php?taslak=1&amp;maliyet=1" target="_blank" rel="noopener" data-im-yazdir-link>Fatura + maliyet dökümü</a><p class="im-yazdir-not" data-im-yazdir-kirli-not hidden>Kaydedilmiş hâli yazdırılır.</p></div></details><details class="im-yazdir-menu" id="digerMenu"><summary class="btn btn-sm">Diğer ▾</summary><div class="im-yazdir-liste im-diger-liste"><button type="button" class="btn btn-sm">Taslağı sil</button></div></details><a class="btn btn-sm" href="ihracat_maliyet.php?sekme=taslaklar" data-im-geri="taslaklar">Listeye dön</a></div></div>
<form method="post" action="/kaydet" id="sfhForm" class="im-taslak-form" data-kur="${kurVal}" data-kdv="0"${kirli ? ' data-sfh-kirli="1"' : ''}>
<input type="hidden" name="islem" value="kaydet">
<input type="hidden" name="id" value="1">
<input type="hidden" name="damga" value="0123456789abcdef0123456789abcdef">
<section class="card im-belge" data-im-belge${kirli ? '="acik"' : ''} aria-label="Belge ve sevk bilgileri"><div class="im-alanlar" id="imAlanlar">
  <div class="im-alan im-salt im-genis im-a-cari"><span>Cari</span><b>ALPHA MEYVE</b></div>
  <label class="im-alan im-a-tarih"><span>Tarih</span><input type="date" name="tarih" required value="2026-12-26"></label>
  <label class="im-alan im-a-fatura_no"><span>Fatura No (Logo)</span><input type="text" name="fatura_no" inputmode="numeric" maxlength="18" value=""></label>
  ${dovHtml}
  <label class="im-alan im-a-dov_kuru"><span>Kur</span><input type="text" name="dov_kuru" inputmode="decimal" data-sfh="kur" value="${kurVal}"></label>
  <label class="im-alan im-a-avans im-seyrek"><span>Avans (Cash)</span><input type="text" name="avans" inputmode="decimal" data-sfh="avans" value=""></label>
  <label class="im-alan im-a-gcb_no im-seyrek"><span>GÇB No</span><input type="text" name="gcb_no" maxlength="20" value=""></label>
  <label class="im-alan im-genis im-a-aciklama im-seyrek"><span class="im-aciklama-ust">Açıklama <span class="im-sayac-metin" data-sfh-aciklama-sayac>4 / 100</span></span>
    <input type="text" name="aciklama" maxlength="120" data-sfh-aciklama data-sfh-sinir="100" value="TEST">
    <span class="im-aciklama-uyari" data-sfh-aciklama-uyari hidden>100 karakterden uzun</span></label>
</div><button type="button" class="pt-diger" data-im-belge-ac aria-expanded="true" aria-controls="imAlanlar">Diğer alanlar (3)</button></section>
<div class="card im-satir-kart"><h3>Satırlar</h3><div class="table-wrap"><table class="data-table sebo-tablo tablo-kart sfh-satirlar im-satirlar" data-im-dagilim-tablo><thead><tr>
  <th>Ürün</th><th>Ambalaj</th><th class="sayi">Palet</th><th class="sayi">Adet</th><th class="sayi">Net KG</th><th class="sayi">Fire</th><th class="sayi">Fatura KG</th>
  <th class="sayi">Fiyat (<span data-sfh-doviz-etiket>${dv}</span>)</th><th class="sayi">Tutar (<span data-sfh-doviz-etiket>${dv}</span>)</th><th class="sayi">Maliyet fiyatı</th><th class="sayi">Satır K/Z</th><th class="im-h-dagilim"></th>
</tr></thead><tbody>
${satirHtml(10, 1, 5, 'DOMATES', 1000, fiyatVal, tutarVal, ' im-secili')}
${satirHtml(11, 2, 6, 'BİBER', 500, '0', '0,00', '')}
</tbody></table></div>
<div class="im-serit" data-im-dagilim aria-live="polite"><p class="im-serit-ad">Maliyet, TL/kg<b data-im-alan="urun">DOMATES</b></p><ul>
  <li><span>A · Ürün</span><b data-im-alan="a">20</b></li><li><span>B · Ambalaj</span><b data-im-alan="b">0</b></li><li class="im-fiyatsiz"><span>C · Palet</span><b data-im-alan="c">fiyat yok</b></li><li><span>D · Ortak</span><b data-im-alan="d">0</b></li><li><span>E · Özel</span><b data-im-alan="e">0</b></li>
  <li class="im-vurgu"><span>Maliyet fiyatı</span><b data-im-alan="fiyat">20</b></li><li><span>Satır maliyeti</span><b data-im-alan="maliyet">20.000,00</b></li></ul></div></div>
<dialog class="imm-dialog" id="immDialog" aria-labelledby="immBaslik" tabindex="-1">
  <div class="imm-ust"><h2 id="immBaslik">Maliyetler</h2><span class="sebo-rozet sebo-gecikmeli" data-sfh-eksik-say>1 fiyat eksik</span>
    <div class="imm-dugmeler"><button type="button" class="btn btn-sm" data-imm-fark aria-pressed="false">Fiyatları karşılaştır</button><button type="submit" class="btn btn-sm btn-primary imm-genis-kaydet" data-imm-kaydet>Kaydet</button><button type="button" class="btn btn-sm" data-imm-kapat>Kapat</button></div></div>
  <div class="imm-eksik" data-sfh-eksik-serit data-son="1"><span><span data-sfh-eksik-say>1 fiyat eksik</span><span class="imm-once-yazi">, önce onlar</span></span><button type="button" class="btn btn-sm" data-sfh-son-hepsi><span>Boş fiyatlara son fiyatı yaz (<span data-sfh-son-say>1</span>)</span></button></div>
  <div class="imm-govde"><div class="table-wrap imm-kap"><table class="data-table sebo-tablo tablo-kart imm-tablo"><thead><tr><th>Grup</th><th>Kalem</th><th class="sayi">Miktar</th><th class="sayi">Fiyat</th><th class="sayi imm-h-hes">Hesaplanan</th><th class="sayi imm-h-fark">Fark</th><th class="sayi">Tutar</th></tr></thead><tbody>
${maliyetHtml(1, 'A', 'DOMATES', 0, 1000, '20', '20', '20000,00', '')}
${maliyetHtml(2, 'C', 'PALET TAHTASI', 42, 2, '', '', '', '<button type="button" class="imm-son" data-sfh-son="45" title="Son faturadaki fiyatı">son 45</button>')}
  </tbody></table><p class="imm-ayni-not" data-imm-ayni hidden>Bütün fiyatlar hesaplananla aynı.</p></div>
  <div class="imm-yan"><div class="imm-sol"><div class="imm-hes"><span>Hesaplanan maliyet</span><small data-imm-hes-kalem></small><b data-imm-hes-fiyat>0,0000</b><b data-imm-hes-tutar>0,00</b></div></div>
  <table class="imm-gruplar"><tbody><tr><td>A</td><td>Ürün Maliyetleri</td><td data-oz="grupm_A">1.000</td><td data-oz="grupo_A">20,0000</td><td><b data-oz="grup_A">20.000,00</b></td></tr><tr><td>C</td><td>Palet Maliyetleri</td><td data-oz="grupm_C">2</td><td data-oz="grupo_C">0,0000</td><td><b data-oz="grup_C">0,00</b></td></tr></tbody></table></div></div>
  <div class="imm-alt"><p class="imm-say">2 kalem</p><div class="imm-top"><span>Toplam maliyet</span><b data-oz="maliyet">20.000,00</b></div><button type="submit" class="btn btn-primary" data-imm-kaydet>Kaydet</button></div>
</dialog>
<div class="im-iki"><section class="card im-toplam-kart"><h3>Toplam</h3><dl class="im-toplam" id="sfhOzet">
  <div><dt>Tutar</dt><dd data-oz="tutar">1.500,00 USD</dd></div>
  <div class="im-toplam-giris"><dt><label for="imMasraf">Masraf</label></dt><dd><input class="im-giris" id="imMasraf" type="text" inputmode="decimal" name="masraf_tutar" data-sfh="masraf" value=""></dd></div>
  <div><dt>Net tutar</dt><dd data-oz="net_tutar">1.500,00 USD</dd></div>
  <div class="im-toplam-giris"><dt><label for="imKdv">KDV %</label> <input class="im-giris im-giris-kdv" id="imKdv" type="text" inputmode="numeric" maxlength="3" name="kdv_orani" data-sfh="kdv" value="0"></dt><dd data-oz="kdv">0,00</dd></div>
  <div class="im-vurgu"><dt>Tutar (TL)</dt><dd data-oz="satis_tl">60.000,00</dd></div>
  <div id="im-maliyet"><dt>Maliyet (TL)</dt><dd><button type="button" class="im-mal-ac" data-im-maliyet-ac aria-haspopup="dialog" data-oz="maliyet">20.000,00</button></dd></div>
  <div class="im-vurgu"><dt>K/Z (TL)</dt><dd><span data-oz="kar"><span class="im-arti">40.000,00</span></span></dd></div>
</dl><p class="sebo-uyari-metin im-not" data-sfh-eksik-uyari><a href="#im-maliyet-2" data-sfh-eksik-git>⚠ 1 maliyet kaleminin fiyatı girilmemiş.</a></p></section></div>
<dialog class="imn-dialog" id="imnDialog" aria-labelledby="imnBaslik" tabindex="-1"><div class="imn-ust"><h2 id="imnBaslik">Notlar</h2><button type="button" class="btn btn-sm" data-imn-kapat>Tamam</button></div>
<div class="imn-govde"><textarea name="notlar" rows="8" data-im-not aria-label="Notlar" data-buyuk-harf="hayir"></textarea></div></dialog></form>
<div class="im-taslak-bar" id="imTaslakBar" role="region" aria-label="Taslak özeti ve kayıt">
  <div class="im-taslak-bar-ozet">
    <div class="im-bar-kalem"><span>Tutar (TL)</span><strong data-oz="satis_tl">60.000,00</strong></div>
    <div class="im-bar-kalem"><span>Maliyet (TL)</span><strong data-oz="maliyet">20.000,00</strong></div>
    <div class="im-bar-kalem"><span>K/Z (TL)</span><strong data-oz="kar"><span class="im-arti">40.000,00</span></strong></div>
  </div>
  <div class="im-taslak-bar-aksiyon">
    <span class="sebo-rozet sebo-gecikmeli im-kirli-rozet" data-sfh-durum${kirli ? '' : ' hidden'}>Kaydedilmedi</span>
    <button type="submit" form="sfhForm" class="btn btn-primary im-bar-kaydet" data-sfh-kaydet><span>Kaydet</span> <kbd>F10</kbd></button>
  </div>
</div>
<script src="/assets/ihracat_maliyet.js" defer></script>
<script src="/assets/sebo_fatura_hazirla.js" defer></script>
</div></main></body></html>`;
}

const MIME = { '.js': 'application/javascript', '.css': 'text/css', '.html': 'text/html' };

function sunucuBaslat() {
  return new Promise(res => {
    const srv = http.createServer((req, resp) => {
      const u = new URL(req.url, 'http://127.0.0.1');
      if (u.pathname.startsWith('/assets/')) {
        const fp = path.join(ROOT, u.pathname);
        if (fs.existsSync(fp)) {
          resp.writeHead(200, { 'Content-Type': (MIME[path.extname(fp)] || 'text/plain') + '; charset=utf-8' });
          return resp.end(fs.readFileSync(fp));
        }
      }
      if (u.pathname === '/kaydet' && req.method === 'POST') {
        let gov = '';
        req.on('data', d => { gov += d; });
        req.on('end', () => {
          postSay++;
          sonPost = Object.fromEntries(new URLSearchParams(gov).entries());
          resp.writeHead(303, { Location: '/taslak?kaydedildi=' + postSay });
          resp.end();
        });
        return;
      }
      if (u.pathname === '/baska') {
        resp.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
        return resp.end('<!doctype html><body>baska</body>');
      }
      resp.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
      resp.end(sayfaHtml(u.searchParams.get('kirli') === '1', u.searchParams.get('doviz_bos') === '1'));
    });
    srv.listen(0, '127.0.0.1', () => res({ srv, url: 'http://127.0.0.1:' + srv.address().port }));
  });
}

(async () => {
  const { srv, url } = await sunucuBaslat();
  const browser = await pw.chromium.launch({ headless: true });
  try {
    const ctx = await browser.newContext({ viewport: { width: 1280, height: 820 } });
    const page = await ctx.newPage();
    await page.goto(url + '/taslak', { waitUntil: 'networkidle' });

    // 1. 1280px gerçek sol menüyle sabit şeritteki üç değerin tamamı görünür + yatay taşma yok
    const d1280 = await page.evaluate(() => {
      const tw = document.querySelector('.sfh-satirlar')?.closest('.table-wrap');
      const sb = document.querySelector('.desktop-sidebar')?.getBoundingClientRect();
      const bar = document.getElementById('imTaslakBar')?.getBoundingClientRect();
      const kalemler = Array.from(document.querySelectorAll('#imTaslakBar [data-oz]')).map(el => ({
        k: el.getAttribute('data-oz'),
        left: el.getBoundingClientRect().left,
        right: el.getBoundingClientRect().right,
      }));
      return {
        twScroll: tw ? tw.scrollWidth : 0,
        twClient: tw ? tw.clientWidth : 0,
        docScroll: document.documentElement.scrollWidth,
        winW: window.innerWidth,
        sbRight: sb ? sb.right : 0,
        barLeft: bar ? bar.left : 0,
        kalemler,
      };
    });
    ok('A3.4 1280px Satırlar tablosunda yatay taşma yok', d1280.twScroll <= d1280.twClient + 1 && d1280.docScroll <= d1280.winW + 1, JSON.stringify(d1280));
    ok('A3.3 1280px gerçek sol menüyle sabit şeritteki üç değer görünür (menü altında kalmaz)',
      d1280.sbRight >= 180 && d1280.barLeft >= d1280.sbRight - 1
      && d1280.kalemler.length === 3 && d1280.kalemler.every(k => k.left >= d1280.sbRight - 1 && k.right <= d1280.winW + 1),
      JSON.stringify(d1280));

    // 1b. v740: fatura ekranı — belge açık, satır seçimi şeridi değiştirir, yazarken şerit ve Satır K/Z tazelenir
    const serit = () => page.evaluate(() => Object.fromEntries(Array.from(document.querySelectorAll('[data-im-dagilim] [data-im-alan]')).map(e => [e.dataset.imAlan, e.textContent.trim()])));
    ok('v768 1280px: bütün belge alanları görünür, "Diğer alanlar" düğmesi yok', await page.locator('input[name="gcb_no"]').isVisible() && await page.locator('[data-im-belge-ac]').isHidden());
    await page.locator('input[name="fiyat[11]"]').focus();
    ok('v740 kutuya girince şerit o satırı gösterir', (await serit()).urun === 'BİBER', JSON.stringify(await serit()));
    await page.locator('input[name="fiyat[10]"]').focus();
    // v741: Maliyetler penceresi — sayfada kapalı, düğmeyle açılır, uyarı bağlantısı fiyatı boş ilk kaleme gider
    const pencere = page.locator('#immDialog');
    ok('v741 pencere kapalı başlar, sayfada yalnız maliyet toplamı var', await pencere.isHidden() && await page.locator('#im-maliyet [data-im-maliyet-ac]').isVisible());
    await page.locator('[data-sfh-eksik-git]').click();
    ok('v741 uyarıya basınca pencere fiyatı boş kalemde açılır', await pencere.isVisible() && await page.evaluate(() => document.activeElement.name) === 'mfiyat[2]');
    ok('v741 Hesaplanan ve Fark sütunları karşılaştırmadan önce görünmez', await page.locator('#im-maliyet-1 .imm-h-fark').isHidden() && await page.locator('#im-maliyet-1 .imm-h-hes').isHidden());
    await page.fill('input[name="mfiyat[1]"]', '30');
    const alt = () => page.evaluate(() => ['[data-imm-hes-kalem]', '[data-imm-hes-fiyat]', '[data-imm-hes-tutar]', '[data-oz="grupm_A"]', '[data-oz="grupo_A"]', '[data-oz="grup_A"]'].map(k => document.querySelector('#immDialog ' + k).textContent.trim()).join(' | '));
    ok('v741 seçili kalemin hesaplanan maliyeti ve grup toplamı (miktar, ort. fiyat, tutar)', await alt() === 'DOMATES | 20,0000 | 20.000,00 | 1.000 | 30,0000 | 30.000,00', await alt());
    await page.fill('input[name="mmiktar[1]"]', '500');
    ok('v741 ürün miktarı değişince tutar, grup ve hesaplanan maliyet yenilenir', await alt() === 'DOMATES | 20,0000 | 10.000,00 | 500 | 30,0000 | 15.000,00' && await page.locator('input[name="mtutar[1]"]').inputValue() === '15000', await alt());
    await page.fill('input[name="mmiktar[1]"]', '1000');
    ok('v741 Fark sütunu canlı: hesaplanan 20, yazılan 30 → +10', (await page.locator('#im-maliyet-1 [data-sfh="mfark"]').textContent()).trim() === '+10');
    ok('v740 fiyatı girilmemiş kalem şeritte turuncu "fiyat yok"', (await serit()).c === 'fiyat yok' && await page.locator('[data-im-alan="c"]').evaluate(e => e.closest('li').classList.contains('im-fiyatsiz')), JSON.stringify(await serit()));
    await page.fill('input[name="mfiyat[2]"]', '50');
    const s1 = await serit(), kz1 = (await page.locator('tr[data-satir="10"] [data-sfh="satir_kz"]').textContent()).trim();
    ok('v740 maliyet yazılınca seçili satırın şeridi ve Satır K/Z tazelenir (A 30, C 100/1000 = 0,1)',
      s1.urun === 'DOMATES' && s1.a === '30' && s1.c === '0,1' && s1.fiyat === '30,1' && s1.maliyet === '30.100,00' && kz1 === '29.900,00', JSON.stringify({ s1, kz1 }));
    // v743: C yalnız satırın palet tanımlarından, E ürünün satırlarına; KDV % ve Masraf canlı
    const ozet = k => page.locator('#sfhOzet [data-oz="' + k + '"]').textContent().then(t => t.trim());
    const tazele = () => page.locator('input[name="mfiyat[2]"]').dispatchEvent('input');
    await page.evaluate(() => document.querySelector('tr[data-satir="10"]').setAttribute('data-palet', '9'));
    await tazele();
    ok('v743 satırın paletinde olmayan tanım C\'ye girmez', (await serit()).c === '0' && (await serit()).maliyet === '30.000,00', JSON.stringify(await serit()));
    await page.evaluate(() => document.querySelector('tr[data-satir="10"]').setAttribute('data-palet', '9|42'));
    await tazele();
    ok('v743 satırın paletindeki tanım C\'ye girer', (await serit()).c === '0,1', JSON.stringify(await serit()));
    await page.evaluate(() => document.getElementById('im-maliyet-2').setAttribute('data-grup', 'E'));
    await tazele();
    ok('v743 özel maliyet (E) ürünün satırına yazılır: 100 ÷ 1000', (await serit()).e === '0,1' && (await serit()).c === '0' && (await serit()).maliyet === '30.100,00', JSON.stringify(await serit()));
    await page.evaluate(() => { document.getElementById('im-maliyet-2').setAttribute('data-grup', 'C'); document.querySelector('tr[data-satir="10"]').removeAttribute('data-palet'); });
    await tazele();
    ok('v741 fiyat yazılınca eksik işareti ve uyarılar kalkar', await page.locator('.imm-ust [data-sfh-eksik-say]').isHidden() && await page.locator('[data-sfh-eksik-serit]').isHidden()
      && !(await page.locator('#im-maliyet-2').getAttribute('class') || '').includes('im-eksik-satir'));
    await page.fill('input[name="mfiyat[2]"]', '');
    ok('v741 kutu boşalınca kalem yeniden "fiyat eksik" olur', await page.locator('.imm-ust [data-sfh-eksik-say]').isVisible());
    await page.locator('#im-maliyet-2 [data-sfh-son]').click();
    ok('v741 "son 45" düğmesi fiyatı yazar, tutar 2 × 45 = 90 olur', await page.locator('input[name="mfiyat[2]"]').inputValue() === '45' && (await page.locator('.imm-yan [data-oz="grup_C"]').textContent()).trim() === '90,00');
    await page.fill('input[name="mfiyat[1]"]', '20');
    await page.locator('[data-imm-fark]').click();
    ok('v741 Fiyatları karşılaştır: hesaplananla aynı olan kalem gizlenir', await page.locator('#im-maliyet-1').isHidden());
    await page.locator('[data-imm-fark]').click();
    await page.locator('input[name="mfiyat[1]"]').focus();
    await page.keyboard.press('Enter');
    ok('v741 Enter sıradaki fiyat kutusuna geçer, kaydetmez', postSay === 0 && await page.evaluate(() => document.activeElement.name) === 'mfiyat[2]', await page.evaluate(() => document.activeElement.name));
    await page.locator('.imm-ust [data-imm-kapat]').click();
    ok('v741 Kapat yazılanı silmez, sayfa Kaydedilmedi gösterir', await pencere.isHidden() && await page.locator('input[name="mfiyat[2]"]').inputValue() === '45' && await page.locator('.im-taslak-bar [data-sfh-durum]').isVisible());
    const kutuBosluk = page.locator('input[name="fiyat[10]"]');
    await kutuBosluk.fill('');
    await kutuBosluk.press('Space');
    ok('v740 satır içindeki kutuda boşluk tuşu engellenmez', await kutuBosluk.inputValue() === ' ');
    page.once('dialog', d => d.accept().catch(() => {}));
    await page.goto(url + '/taslak', { waitUntil: 'networkidle' });

    // 2. A3.2 Kaydedilmedi rozeti + beforeunload uyarısı
    ok('A3.2 başlangıçta Kaydedilmedi gizli', await page.locator('[data-sfh-durum]').isHidden());
    await page.fill('input[name="fiyat[10]"]', '2');
    ok('A3.2 fiyat değişince Kaydedilmedi görünür', await page.locator('[data-sfh-durum]').isVisible());
    let beforeUnloadGeldi = false;
    page.once('dialog', async d => {
      if (d.type() === 'beforeunload') beforeUnloadGeldi = true;
      await d.dismiss();
    });
    await page.goto(url + '/baska').catch(() => {});
    ok('A3.2 kaydedilmemiş değişiklikte çıkarken beforeunload uyarısı çalışır', beforeUnloadGeldi);

    // 2b. v743: KDV %, Masraf ve Notlar
    await page.waitForTimeout(500);   // az önce iptal edilen geçiş kapansın; yoksa Chrome onun ERR_ABORTED'ını yeni geçişe yazabiliyor
    page.once('dialog', d => d.accept().catch(() => {}));
    await page.goto(url + '/taslak', { waitUntil: 'networkidle' });
    await page.fill('#imKdv', '20');
    await page.fill('#imMasraf', '100');
    ok('v743 KDV % ve Masraf: KDV 300, Tutar (TL) 60.300, Net tutar 1.400; masraf TL tutarını değiştirmez',
      await ozet('satis_tl') === '60.300,00' && await ozet('kdv') === '300,00' && await ozet('net_tutar') === '1.400,00 USD', [await ozet('satis_tl'), await ozet('kdv'), await ozet('net_tutar')].join(' | '));
    await page.locator('[data-im-not-ac]').click();
    ok('v743 Notlar penceresi açılır, imleç kutuda', await page.locator('#imnDialog').isVisible() && await page.evaluate(() => document.activeElement.name) === 'notlar');
    await page.fill('textarea[name="notlar"]', 'Kantar fişi ekte');
    await page.locator('[data-imn-kapat]').click();
    ok('v743 Tamam pencereyi kapatır, not kalır, düğme işaretlenir', await page.locator('#imnDialog').isHidden() && await page.inputValue('textarea[name="notlar"]') === 'Kantar fişi ekte' && await page.locator('[data-im-not-ac]').getAttribute('data-dolu') === '1');
    // 3. A3.6 Açıklama sayacı + 100 karakter uyarısı
    await page.fill('input[name="aciklama"]', 'A'.repeat(105));
    const sayacMetin = await page.locator('[data-sfh-aciklama-sayac]').textContent();
    const acUyariGorunur = await page.locator('[data-sfh-aciklama-uyari]').isVisible();
    ok('A3.6 açıklama sayacı 105 / 100 ve uzunluk uyarısı görünür', sayacMetin.trim() === '105 / 100' && acUyariGorunur, sayacMetin);
    await page.fill('input[name="aciklama"]', 'KISA NOT');

    // 4. Ek 1 canlı K/Z: satış fiyatı silinince "fiyat yok" görünür
    await page.fill('input[name="fiyat[10]"]', '');
    const kzFiyatYok = await page.locator('#imTaslakBar [data-oz="kar"]').textContent();
    ok('Ek 1 satış fiyatı boşaltılınca sabit şeritte "fiyat yok" görünür', kzFiyatYok.trim() === 'fiyat yok', kzFiyatYok);

    // 5. A3.3 + A1.4: Belirsiz sayı ("1.250") yazılıp F10 basılınca dialog açılır; "1,25" seçilince gönderilir
    await page.fill('input[name="fiyat[10]"]', '1.250');
    await page.keyboard.press('F10');
    await page.waitForSelector('dialog.im-belirsiz-dialog[open]', { timeout: 3000 });
    ok('A3.3+A1.4 F10 belirsiz sayıda onay dialogunu açar', await page.locator('dialog.im-belirsiz-dialog[open]').isVisible());
    const oncekiPost = postSay;
    await Promise.all([
      page.waitForURL(/kaydedildi=1/),
      page.locator('dialog.im-belirsiz-dialog button:has-text("1,25")').click(),
    ]);
    await page.waitForLoadState('networkidle');
    ok('A3.3+A1.4 dialogda 1,25 seçilince form gönderilir (beforeunload engellemez)', postSay === oncekiPost + 1 && sonPost['fiyat[10]'] === '1,25', JSON.stringify(sonPost));

    // 6. A3.3 Temiz F10 doğrudan kaydeder
    await page.fill('input[name="aciklama"]', 'F10 KAYIT');
    const oncekiPost2 = postSay;
    await Promise.all([
      page.waitForURL(/kaydedildi=2/),
      page.keyboard.press('F10'),
    ]);
    ok('A3.3 F10 tuşu formu doğrudan gönderir', postSay === oncekiPost2 + 1 && sonPost.aciklama === 'F10 KAYIT', JSON.stringify(sonPost));

    await page.fill('input[name="aciklama"]', 'F9 KAYIT');
    await Promise.all([page.waitForURL(/kaydedildi=3/), page.keyboard.press('F9')]);
    ok('v740 F9 da kaydeder', sonPost.aciklama === 'F9 KAYIT', JSON.stringify(sonPost));

    // 6b. v741: F10 pencere açıkken de kaydeder; belirsiz sayıda vazgeçince pencere o kutuda açık kalır
    await page.locator('#im-maliyet [data-im-maliyet-ac]').click();
    await page.fill('input[name="mfiyat[2]"]', '1.250');
    await page.keyboard.press('F10');
    await page.waitForSelector('dialog.im-belirsiz-dialog[open]', { timeout: 3000 });
    await page.locator('dialog.im-belirsiz-dialog button:has-text("Vazgeç")').click();
    ok('v741 belirsiz fiyatta vazgeçince pencere açık kalır, imleç kutuda', await page.locator('#immDialog').isVisible() && await page.evaluate(() => document.activeElement.name) === 'mfiyat[2]');
    await page.fill('input[name="mfiyat[2]"]', '');
    await Promise.all([page.waitForURL(/kaydedildi=4/), page.keyboard.press('F10')]);
    ok('v741 F10 pencereden kaydeder; boş fiyat boş gider', sonPost['mfiyat[2]'] === '' && sonPost['mfiyat[1]'] === '20', JSON.stringify(sonPost));

    // 7. Çakışma sonrası kirli açılışta (data-sfh-kirli="1") alt şerit ve toplamlar kutulardaki değerlerle hesaplanır
    await page.goto(url + '/taslak?kirli=1', { waitUntil: 'networkidle' });
    const kirliOzet = await page.evaluate(() => ({
      barSatis: document.querySelector('#imTaslakBar [data-oz="satis_tl"]')?.textContent.trim(),
      barKar: document.querySelector('#imTaslakBar [data-oz="kar"]')?.textContent.trim(),
      yanKar: document.querySelector('#sfhOzet [data-oz="kar"]')?.textContent.trim(),
      durumGizli: document.querySelector('[data-sfh-durum]')?.hidden,
    }));
    ok('A3.1+A3.2 çakışma sonrası kirli açılışta alt şerit ve toplamlar kutulardaki değerle K/Z gösterir',
      kirliOzet.barSatis === '100.000,00' && kirliOzet.barKar === '80.000,00' && kirliOzet.yanKar === '80.000,00' && kirliOzet.durumGizli === false,
      JSON.stringify(kirliOzet));

    // 8. A3.7 390px mobil görünüm: Fire/Fiyat/Tutar yan yana ve tam hücre genişliğinde, Fatura KG sonra, "1234567,89" tam okunur
    const mobCtx = await browser.newContext({ viewport: { width: 390, height: 844 } });
    const mobPage = await mobCtx.newPage();
    await mobPage.goto(url + '/taslak', { waitUntil: 'networkidle' });
    await mobPage.fill('input[name="tutar[10]"]', '1234567,89');
    const mob = await mobPage.evaluate(() => {
      const tdFire = document.querySelector('.im-h-fire');
      const tdFiyat = document.querySelector('.im-h-fiyat');
      const tdTutar = document.querySelector('.im-h-tutar');
      const tdFkg = document.querySelector('.im-h-fkg');
      const inFire = tdFire.querySelector('input');
      const inFiyat = tdFiyat.querySelector('input');
      const inTutar = tdTutar.querySelector('input');
      return {
        docScroll: document.documentElement.scrollWidth,
        winW: window.innerWidth,
        fireTop: Math.round(tdFire.getBoundingClientRect().top),
        fiyatTop: Math.round(tdFiyat.getBoundingClientRect().top),
        tutarTop: Math.round(tdTutar.getBoundingClientRect().top),
        fkgTop: Math.round(tdFkg.getBoundingClientRect().top),
        fireFull: inFire.getBoundingClientRect().width >= tdFire.getBoundingClientRect().width - 2,
        fiyatFull: inFiyat.getBoundingClientRect().width >= tdFiyat.getBoundingClientRect().width - 2,
        tutarFull: inTutar.getBoundingClientRect().width >= tdTutar.getBoundingClientRect().width - 2,
        tutarScrollW: inTutar.scrollWidth,
        tutarClientW: inTutar.clientWidth,
      };
    });
    ok('A3.7 390px: yatay taşma yok',
      mob.docScroll <= mob.winW + 1, JSON.stringify(mob));
    ok('A3.7 390px: Fire/Fiyat/Tutar yan yana tam hücre genişliğinde, Fatura KG sonra, 1234567,89 tam okunur',
      Math.abs(mob.fireTop - mob.fiyatTop) <= 4 && Math.abs(mob.fiyatTop - mob.tutarTop) <= 4 && mob.fkgTop > mob.tutarTop
      && mob.fireFull && mob.fiyatFull && mob.tutarFull && mob.tutarScrollW <= mob.tutarClientW + 1,
      JSON.stringify(mob));
    const mobBelge = await mobPage.evaluate(() => {
      const kz = document.querySelector('tr[data-satir="10"] .im-h-kz').getBoundingClientRect(), urun = document.querySelector('tr[data-satir="10"] .im-h-urun').getBoundingClientRect();
      return { serit: getComputedStyle(document.querySelector('.im-serit')).display, a: document.querySelector('[data-im-alan="a"]').textContent, kutular: document.querySelector('tr[data-satir="10"] .im-kutular').getBoundingClientRect().height,
        ustte: Math.abs(kz.top - urun.top) <= 2 && kz.left >= urun.right - 1, etiket: getComputedStyle(document.querySelector('tr[data-satir="10"] .im-h-fkg'), '::before').content };
    });
    ok('v768 390px: seyrek alanlar kapalı başlar; maliyet kutuları bir kez, şeritte; ürün ile Satır K/Z kartın üstünde yan yana',
      await mobPage.locator('input[name="gcb_no"]').isHidden() && await mobPage.locator('input[name="dov_kuru"]').isVisible()
      && mobBelge.serit !== 'none' && mobBelge.a === '20' && mobBelge.kutular === 0 && mobBelge.ustte, JSON.stringify(mobBelge));
    await mobPage.locator('[data-im-belge-ac]').click();
    const kucukYazi = await mobPage.evaluate(() => Array.from(document.querySelectorAll('.im-alanlar input')).filter(e => parseFloat(getComputedStyle(e).fontSize) < 16).length);
    ok('v768 390px: "Diğer alanlar" açılır, kutular en az 16px', await mobPage.locator('input[name="gcb_no"]').isVisible() && kucukYazi === 0, String(kucukYazi));
    await mobPage.locator('#im-maliyet [data-im-maliyet-ac]').click();
    const mobPen = await mobPage.evaluate(() => {
      const d = document.getElementById('immDialog').getBoundingClientRect(), k = id => document.getElementById(id).getBoundingClientRect().top;
      return { sol: d.left, gen: d.width, yuk: d.height, once: k('im-maliyet-2') < k('im-maliyet-1'), tasma: document.querySelector('.imm-kap').scrollWidth - document.querySelector('.imm-kap').clientWidth,
        kucuk: Array.from(document.querySelectorAll('#immDialog input[type="text"]')).filter(e => parseFloat(getComputedStyle(e).fontSize) < 16).length, bosFark: getComputedStyle(document.querySelector('#im-maliyet-2 .imm-h-fark'), '::before').content };
    });
    ok('v741 390px: pencere tam ekran, fiyatı boş kalem üstte, taşma yok, kutular en az 16px, boş Fark yazısı yok',
      mobPen.sol <= 0.5 && mobPen.gen >= 389 && mobPen.yuk >= 840 && mobPen.once && mobPen.tasma <= 1 && mobPen.kucuk === 0 && mobPen.bosFark === 'none', JSON.stringify(mobPen));
    // 9. A4.2 geri bağlantısı: sessionStorage'daki filtreli taslak adresini uygular; dış adresi yok sayar
    await page.evaluate(() => {
      sessionStorage.setItem('im.son_taslaklar', 'ihracat_maliyet.php?sekme=taslaklar&durum=duzeltme');
    });
    await page.goto(url + '/taslak', { waitUntil: 'networkidle' });
    const geriHref = await page.locator('a[data-im-geri="taslaklar"]').getAttribute('href');
    ok('A4.2 geri bağlantısı sessionStorage içindeki filtreli adresi geri yükler',
      geriHref === 'ihracat_maliyet.php?sekme=taslaklar&durum=duzeltme', String(geriHref));
    await page.evaluate(() => {
      sessionStorage.setItem('im.son_taslaklar', 'https://evil.example/phish');
    });
    await page.goto(url + '/taslak', { waitUntil: 'networkidle' });
    const geriHrefGuvenli = await page.locator('a[data-im-geri="taslaklar"]').getAttribute('href');
    ok('A4.2 geri bağlantısı dış / geçersiz adresi yok sayar',
      geriHrefGuvenli === 'ihracat_maliyet.php?sekme=taslaklar', String(geriHrefGuvenli));

    // 10. A4.4 Yazdır menüsü: temiz taslakta kirli notu gizli, kirli taslakta görünür
    await page.locator('details.im-yazdir-menu > summary').first().click();
    const temizNotGizli = await page.locator('[data-im-yazdir-kirli-not]').isHidden();
    await page.goto(url + '/taslak?kirli=1', { waitUntil: 'networkidle' });
    await page.locator('details.im-yazdir-menu > summary').first().click();
    const kirliNotGorunur = await page.locator('[data-im-yazdir-kirli-not]').isVisible();
    ok('A4.4 Yazdır menüsü: temiz taslakta uyarı gizli, kirli taslakta "Kaydedilmiş hâli yazdırılır." görünür',
      temizNotGizli && kirliNotGorunur, JSON.stringify({ temizNotGizli, kirliNotGorunur }));

    await page.locator('#digerMenu > summary').click();
    ok('v740 Diğer menüsü açılınca Yazdır menüsü kapanır', await page.evaluate(() => document.querySelectorAll('details.im-yazdir-menu[open]').length) === 1);

    // 11. v738: Ek alan (GÇB No) değişince Kaydedilmedi rozeti çıkar; Avans "1.250" belirsiz sayı dialogunu açar ve K/Z'yi değiştirmez
    await page.goto(url + '/taslak', { waitUntil: 'networkidle' });
    const kzOnce = (await page.locator('#imTaslakBar [data-oz="kar"]').textContent()).trim();
    await page.fill('input[name="gcb_no"]', 'GCB-1');
    const gcbKirli = await page.locator('[data-sfh-durum]').isVisible();
    await page.fill('input[name="avans"]', '1.250');
    const kzSonra = (await page.locator('#imTaslakBar [data-oz="kar"]').textContent()).trim();
    await page.keyboard.press('F10');
    await page.waitForSelector('dialog.im-belirsiz-dialog[open]', { timeout: 3000 });
    const avansDialog = await page.locator('dialog.im-belirsiz-dialog').textContent();
    await page.locator('dialog.im-belirsiz-dialog button[data-belirsiz-vazgec]').first().click();
    ok('v738: GÇB No değişince Kaydedilmedi görünür, Avans "1.250" dialog açar ve K/Z değişmez',
      gcbKirli && kzOnce === kzSonra && avansDialog.includes('Avans'),
      JSON.stringify({ gcbKirli, kzOnce, kzSonra }));

    // 12. Boş döviz seçme kutusu: TL seçilince Fiyat (TL) / Tutar (TL) dolar ve kur 1 olur; TL dışı (EUR) seçilince kutudaki 1 silinir
    await page.goto(url + '/taslak?doviz_bos=1', { waitUntil: 'networkidle' });
    const baslikOnce = await page.locator('th:has([data-sfh-doviz-etiket])').allTextContents();
    await page.selectOption('select[name="dov_ref"]', '1');
    const baslikSonra = await page.locator('th:has([data-sfh-doviz-etiket])').allTextContents();
    const kurSonra = await page.locator('input[data-sfh="kur"]').inputValue();
    const tutarMetin = (await page.locator('[data-oz="tutar"]').textContent()).trim();
    await page.selectOption('select[name="dov_ref"]', '3');
    const baslikEur = await page.locator('th:has([data-sfh-doviz-etiket])').allTextContents();
    const kurEur = await page.locator('input[data-sfh="kur"]').inputValue();
    const tlEur = (await page.locator('#imTaslakBar [data-oz="satis_tl"]').textContent()).trim();
    ok('boş döviz seçme kutusu: TL kur 1 yapar, EUR seçilince kur 1 silinir ve başlıklar güncellenir',
      baslikOnce.join('|') === 'Fiyat ()|Tutar ()' && baslikSonra.join('|') === 'Fiyat (TL)|Tutar (TL)' && kurSonra === '1' && tutarMetin.endsWith('TL')
      && baslikEur.join('|') === 'Fiyat (EUR)|Tutar (EUR)' && kurEur === '' && tlEur === 'kur yok',
      JSON.stringify({ baslikOnce, baslikSonra, kurSonra, tutarMetin, baslikEur, kurEur, tlEur }));

    // 13. Döviz değişince fiyatı yenilenen satırın fiyat kutusu açık ve koyu temada belirgin vurgulanır
    const vurguOlc = async (p, koyu) => {
      await p.evaluate((dk) => {
        document.documentElement.setAttribute('data-theme', dk ? 'dark' : 'light');
        const ilk = document.querySelector('input[data-sfh="fiyat"]');
        ilk.classList.add('im-fiyat-yenilendi');
        ilk.setAttribute('data-sfh-yenilendi', '1');
      }, koyu);
      await p.waitForTimeout(200);
      return p.evaluate(() => {
        const [ilk, iki] = Array.from(document.querySelectorAll('input[data-sfh="fiyat"]'));
        const s1 = getComputedStyle(ilk), s2 = getComputedStyle(iki);
        return { bgFark: s1.backgroundColor !== s2.backgroundColor, kenarFark: s1.borderColor !== s2.borderColor, renk: s1.color, bg: s1.backgroundColor };
      });
    };
    const acikV = await vurguOlc(page, false);
    const koyuV = await vurguOlc(page, true);
    await mobPage.goto(url + '/taslak', { waitUntil: 'networkidle' });
    const mobV = await mobPage.evaluate(() => {
      const [ilk, iki] = Array.from(document.querySelectorAll('input[data-sfh="fiyat"]'));
      ilk.classList.add('im-fiyat-yenilendi');
      const td1 = getComputedStyle(ilk.closest('td')), td2 = getComputedStyle(iki.closest('td'));
      return { tdFark: td1.borderColor !== td2.borderColor || td1.backgroundColor !== td2.backgroundColor, tasma: document.documentElement.scrollWidth <= window.innerWidth + 1 };
    });
    ok('fiyatı yenilenen satır vurgusu açık, koyu tema ve mobilde belirgin ve taşmaz',
      (acikV.bgFark || acikV.kenarFark) && (koyuV.bgFark || koyuV.kenarFark) && koyuV.renk !== koyuV.bg && mobV.tdFark && mobV.tasma,
      JSON.stringify({ acikV, koyuV, mobV }));

    await mobCtx.close();
  } finally {
    await browser.close();
    srv.close();
  }
  console.log('\n' + (n - fail) + ' geçti, ' + fail + ' kaldı');
  process.exit(fail ? 1 : 0);
})();
