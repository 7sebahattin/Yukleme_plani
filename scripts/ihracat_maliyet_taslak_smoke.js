// =========================================================
// scripts/ihracat_maliyet_taslak_smoke.js — İhracat ve Maliyet Aşama 3 (Taslak düzenleme) tarayıcı testi
//   Gerçek assets/sebo_fatura_hazirla.js + assets/ihracat_maliyet.css + assets/sebo_esleme.css + assets/style.css.
//   Kapsam: F10 kaydet (A3.3), beforeunload + Kaydedilmedi rozeti (A3.2), belirsiz sayı dialogu F10 ile (A1.4),
//   açıklama sayacı (A3.6), Ek 1 canlı K/Z (fiyat yok), 1280px Satırlar yatay taşma yok (A3.4), 390px mobil (A3.7).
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
    <td class="sayi" data-sfh="kg_maliyet_tl">20</td><td class="sayi" data-sfh="satir_kz"></td>
    <td class="im-h-dagilim"><div class="im-kutular"><span data-im-kutu="a"><i>Ürün</i><b>0</b></span><span data-im-kutu="b"><i>Ambalaj</i><b>0</b></span><span data-im-kutu="c"><i>Palet</i><b>0</b></span><span data-im-kutu="d"><i>Ortak</i><b>0</b></span></div></td>
  </tr>`;
}

function sayfaHtml(kirli = false) {
  const tutarVal = kirli ? '2500,00' : '1500,00';
  const fiyatVal = kirli ? '2,5' : '1,5';
  return `<!doctype html><html lang="tr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<link rel="stylesheet" href="/assets/style.css">
<link rel="stylesheet" href="/assets/sebo_esleme.css">
<link rel="stylesheet" href="/assets/ihracat_maliyet.css">
</head><body>
<aside class="desktop-sidebar" aria-label="Yan menü"><div class="sidebar-brand"><span class="sidebar-brand-name">Asya Fresh</span></div></aside>
<main class="container"><div class="sebo-sayfa im-sayfa">
<div class="card im-ust"><div class="im-ust-sol"><h1>Fatura 700 <span class="sebo-rozet sfh-elle">Taslak</span></h1></div>
<div class="im-dugmeler"><details class="im-yazdir-menu"><summary class="btn btn-sm">Yazdır ▾</summary><div class="im-yazdir-liste" role="menu"><a href="ihracat_maliyet_yazdir.php?taslak=1" target="_blank" rel="noopener" data-im-yazdir-link>Fatura</a><a href="ihracat_maliyet_yazdir.php?taslak=1&amp;maliyet=1" target="_blank" rel="noopener" data-im-yazdir-link>Fatura + maliyet dökümü</a><p class="im-yazdir-not" data-im-yazdir-kirli-not hidden>Kaydedilmiş hâli yazdırılır.</p></div></details><details class="im-yazdir-menu" id="digerMenu"><summary class="btn btn-sm">Diğer ▾</summary><div class="im-yazdir-liste im-diger-liste"><button type="button" class="btn btn-sm">Taslağı sil</button></div></details><a class="btn btn-sm" href="ihracat_maliyet.php?sekme=taslaklar" data-im-geri="taslaklar">Listeye dön</a></div></div>
<form method="post" action="/kaydet" id="sfhForm" class="im-taslak-form" data-kur="40" data-kdv="0"${kirli ? ' data-sfh-kirli="1"' : ''}>
<input type="hidden" name="islem" value="kaydet">
<input type="hidden" name="id" value="1">
<input type="hidden" name="damga" value="0123456789abcdef0123456789abcdef">
<details class="card im-belge" open data-im-belge${kirli ? '="acik"' : ''}><summary><span class="im-belge-ozet"><b>ALPHA MEYVE</b><span>26.12.2026</span></span><span class="im-belge-ac">Belge ve sevk bilgileri</span></summary><div class="im-alanlar">
  <div class="im-alan im-salt im-genis"><span>Cari</span><b>ALPHA MEYVE</b></div>
  <label class="im-alan"><span>Tarih</span><input type="date" name="tarih" required value="2026-12-26"></label>
  <label class="im-alan"><span>Fatura No (Logo)</span><input type="text" name="fatura_no" inputmode="numeric" maxlength="18" value=""></label>
  <div class="im-alan im-salt"><span>Döviz</span><b>USD</b></div>
  <label class="im-alan"><span>Kur</span><input type="text" name="dov_kuru" inputmode="decimal" data-sfh="kur" value="40"></label>
  <label class="im-alan"><span>Avans (Cash)</span><input type="text" name="avans" inputmode="decimal" data-sfh="avans" value=""></label>
  <label class="im-alan"><span>GÇB No</span><input type="text" name="gcb_no" maxlength="20" value=""></label>
  <label class="im-alan im-genis"><span class="im-aciklama-ust">Açıklama <span class="im-sayac-metin" data-sfh-aciklama-sayac>4 / 100</span></span>
    <input type="text" name="aciklama" maxlength="120" data-sfh-aciklama data-sfh-sinir="100" value="TEST">
    <span class="im-aciklama-uyari" data-sfh-aciklama-uyari hidden>100 karakterden uzun</span></label>
</div></details>
<div class="card"><h3>Satırlar</h3><div class="table-wrap"><table class="data-table sebo-tablo tablo-kart sfh-satirlar im-satirlar" data-im-dagilim-tablo><thead><tr>
  <th>Ürün</th><th>Ambalaj</th><th class="sayi">Palet</th><th class="sayi">Adet</th><th class="sayi">Net KG</th><th class="sayi">Fire</th><th class="sayi">Fatura KG</th>
  <th class="sayi">Fiyat (USD)</th><th class="sayi">Tutar (USD)</th><th class="sayi">Maliyet fiyatı</th><th class="sayi">Satır K/Z</th><th class="im-h-dagilim"></th>
</tr></thead><tbody>
${satirHtml(10, 1, 5, 'DOMATES', 1000, fiyatVal, tutarVal, ' im-secili')}
${satirHtml(11, 2, 6, 'BİBER', 500, '0', '0,00', '')}
</tbody></table></div>
<div class="im-serit" data-im-dagilim aria-live="polite"><p class="im-serit-ad">Maliyet, TL/kg<b data-im-alan="urun">DOMATES</b></p><ul>
  <li><span>A · Ürün</span><b data-im-alan="a">20</b></li><li><span>B · Ambalaj</span><b data-im-alan="b">0</b></li><li class="im-fiyatsiz"><span>C · Palet</span><b data-im-alan="c">fiyat yok</b></li><li><span>D · Ortak</span><b data-im-alan="d">0</b></li>
  <li class="im-vurgu"><span>Maliyet fiyatı</span><b data-im-alan="fiyat">20</b></li><li><span>Satır maliyeti</span><b data-im-alan="maliyet">20.000,00</b></li></ul></div></div>
<div class="card" id="im-maliyet"><h3>Maliyet (TL)</h3>
  <details class="sebo-fatura-grup" open data-grup="A"><summary>A · Hammadde — <span data-oz="grup_A">20.000,00</span> TL</summary>
    <div class="table-wrap"><table class="data-table sebo-tablo tablo-kart sfh-maliyet"><tbody>
      <tr id="im-maliyet-1" data-maliyet="1" data-grup="A" data-urun="5" data-tanim="0">
        <td>DOMATES</td><td>DOMATES</td>
        <td class="sayi"><span data-sfh="mmiktar_metin" data-deger="1000">1.000</span></td>
        <td class="sayi"><input class="im-giris im-giris-fiyat" type="text" name="mfiyat[1]" data-sfh="mfiyat" value="20"></td>
        <td class="sayi"><input class="im-giris im-giris-tutar" type="text" name="mtutar[1]" data-sfh="mtutar" value="20000,00"><input type="hidden" name="mtutar_elle[1]" data-sfh="mtutar_elle" value="0"></td>
        <td class="sayi">20</td><td><span class="sebo-rozet">SEBO</span></td>
      </tr>
    </tbody></table></div>
  </details>
  <details class="sebo-fatura-grup" open data-grup="C" data-eksik-grup="1"><summary>C · Palet — <span data-oz="grup_C">0,00</span> TL</summary>
    <div class="table-wrap"><table class="data-table sebo-tablo tablo-kart sfh-maliyet"><tbody>
      <tr id="im-maliyet-2" class="im-eksik-satir" data-eksik-fiyat="1" data-maliyet="2" data-grup="C" data-urun="5" data-tanim="42">
        <td>PALET</td><td>DOMATES</td>
        <td class="sayi"><span data-sfh="mmiktar_metin" data-deger="2">2</span></td>
        <td class="sayi"><input class="im-giris im-giris-fiyat" type="text" name="mfiyat[2]" data-sfh="mfiyat" value="0"><span class="im-fiyat-uyari" data-sfh="fiyat_uyari">fiyat girilmedi</span></td>
        <td class="sayi"><input class="im-giris im-giris-tutar" type="text" name="mtutar[2]" data-sfh="mtutar" value="0,00"><input type="hidden" name="mtutar_elle[2]" data-sfh="mtutar_elle" value="0"></td>
        <td class="sayi">—</td><td><span class="sebo-rozet">fiyat yok</span></td>
      </tr>
    </tbody></table></div>
  </details>
</div>
<div class="im-iki"><section class="card im-toplam-kart"><h3>Toplam</h3><dl class="im-toplam" id="sfhOzet">
  <div><dt>Tutar</dt><dd data-oz="tutar">1.500,00 USD</dd></div>
  <div class="im-vurgu"><dt>Tutar (TL)</dt><dd data-oz="satis_tl">60.000,00</dd></div>
  <div><dt>Maliyet (TL)</dt><dd data-oz="maliyet">20.000,00</dd></div>
  <div class="im-vurgu"><dt>K/Z (TL)</dt><dd><span data-oz="kar"><span class="im-arti">40.000,00</span></span></dd></div>
</dl></section></div></form>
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
      resp.end(sayfaHtml(u.searchParams.get('kirli') === '1'));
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
    ok('v740 1280px: Belge bölümü açık, özet satırı görünmez', await page.locator('input[name="dov_kuru"]').isVisible() && await page.locator('.im-belge > summary').isHidden());
    await page.locator('input[name="fiyat[11]"]').focus();
    ok('v740 kutuya girince şerit o satırı gösterir', (await serit()).urun === 'BİBER', JSON.stringify(await serit()));
    await page.locator('input[name="fiyat[10]"]').focus();
    await page.fill('input[name="mfiyat[1]"]', '30');
    ok('v740 fiyatı girilmemiş kalem şeritte turuncu "fiyat yok"', (await serit()).c === 'fiyat yok' && await page.locator('[data-im-alan="c"]').evaluate(e => e.closest('li').classList.contains('im-fiyatsiz')), JSON.stringify(await serit()));
    await page.fill('input[name="mfiyat[2]"]', '50');
    const s1 = await serit(), kz1 = (await page.locator('tr[data-satir="10"] [data-sfh="satir_kz"]').textContent()).trim();
    ok('v740 maliyet yazılınca seçili satırın şeridi ve Satır K/Z tazelenir (A 30, C 100/1000 = 0,1)',
      s1.urun === 'DOMATES' && s1.a === '30' && s1.c === '0,1' && s1.fiyat === '30,1' && s1.maliyet === '30.100,00' && kz1 === '29.900,00', JSON.stringify({ s1, kz1 }));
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
        grupAAcik: document.querySelector('details[data-grup="A"]')?.open,
        grupCAcik: document.querySelector('details[data-grup="C"]')?.open,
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
    ok('A3.7 390px: eksiksiz grup (A) kapalı, eksik fiyatlı grup (C) açık, yatay taşma yok',
      mob.grupAAcik === false && mob.grupCAcik === true && mob.docScroll <= mob.winW + 1, JSON.stringify(mob));
    ok('A3.7 390px: Fire/Fiyat/Tutar yan yana tam hücre genişliğinde, Fatura KG sonra, 1234567,89 tam okunur',
      Math.abs(mob.fireTop - mob.fiyatTop) <= 4 && Math.abs(mob.fiyatTop - mob.tutarTop) <= 4 && mob.fkgTop > mob.tutarTop
      && mob.fireFull && mob.fiyatFull && mob.tutarFull && mob.tutarScrollW <= mob.tutarClientW + 1,
      JSON.stringify(mob));
    const mobBelge = await mobPage.evaluate(() => ({ acik: document.querySelector('[data-im-belge]').open, serit: getComputedStyle(document.querySelector('.im-serit')).display,
      kutu: document.querySelector('tr[data-satir="10"] [data-im-kutu="a"] b').textContent, kutuGor: document.querySelector('tr[data-satir="10"] .im-kutular').getBoundingClientRect().height > 0 }));
    ok('v740 390px: Belge kapalı başlar, şerit yerine satır kartında kutular dolu', mobBelge.acik === false && mobBelge.serit === 'none' && mobBelge.kutuGor && mobBelge.kutu === '20', JSON.stringify(mobBelge));
    await mobPage.locator('.im-belge > summary').click();
    const kucukYazi = await mobPage.evaluate(() => Array.from(document.querySelectorAll('.im-alanlar input')).filter(e => parseFloat(getComputedStyle(e).fontSize) < 16).length);
    ok('v740 390px: Belge açılır, kutular en az 16px', await mobPage.locator('input[name="dov_kuru"]').isVisible() && kucukYazi === 0, String(kucukYazi));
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

    await mobCtx.close();
  } finally {
    await browser.close();
    srv.close();
  }
  console.log('\n' + (n - fail) + ' geçti, ' + fail + ' kaldı');
  process.exit(fail ? 1 : 0);
})();
