// =========================================================
// scripts/ihracat_maliyet_pencere_smoke.js — İhracat ve Maliyet: liste üstünde açılan fatura penceresinin tarayıcı testi (v741)
//   Gerçek assets/ihracat-maliyet-fatura-pencere.js + ihracat_maliyet.js + ihracat_maliyet.css; liste ve fatura sayfası küçük taklit.
//   Kapsam: satır penceresi açar (adres değişmez), içeride menü yok, F2 yükleme seçimini açar, Esc / ✕ kapatır, kaydedilmemişte sorar,
//   kayıttan sonra listeyi yeniler, dış bağlantı yeni sekme, telefonda tam sayfa.
//   node scripts/ihracat_maliyet_pencere_smoke.js  → çıkış 0 = geçti (Playwright yoksa ATLANDI).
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

// Pencerenin HTML'i ve sayfanın çerçeve betiği gerçek PHP dosyalarından alınır
const dialog = (fs.readFileSync(path.join(ROOT, 'config/ihracat_maliyet_liste.php'), 'utf8').match(/<dialog class="pf-dialog imf-dialog"[\s\S]*?<\/dialog>/) || [''])[0];
const cerceve = (fs.readFileSync(path.join(ROOT, 'ihracat_maliyet.php'), 'utf8').match(/<script>[^<]*im-cercevede[\s\S]*?<\/script>/) || [''])[0];
const bas = '<!doctype html><html lang="tr"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/assets/style.css"><link rel="stylesheet" href="/assets/palet-fisleri.css"><link rel="stylesheet" href="/assets/ihracat_maliyet.css">';
let listeSay = 0;
const liste = () => { listeSay++; return `${bas}<section class="pf-page im-pf-page" id="imPage"><table id="imTable"><tbody id="imBody"><tr data-record-id="f1"><td><a class="row-link-a" href="ihracat_maliyet.php?ref=1">501</a></td></tr></tbody></table></section>
${dialog}<script>window.f2 = 0; window.imYuklemeSec = { ac: function () { window.f2++; } };</script><script src="/assets/ihracat-maliyet-fatura-pencere.js"></script></html>`; };
const fatura = (q) => `${bas}<body>${cerceve}<header class="topbar">menü</header><aside class="desktop-sidebar">yan menü</aside><main class="container"><div class="sebo-sayfa im-sayfa">
<div class="card im-ust"><h1>Fatura ${q}</h1><div class="im-dugmeler"><button type="button" class="btn btn-sm im-cerceve-ekle" data-im-ekle>+ Ekle</button><a class="btn btn-sm" href="ihracat_maliyet.php" data-im-geri="liste">← Liste</a></div></div>
<a id="dis" href="record_view.php?id=1">Yükleme</a><form method="post" action="kaydet.php"><input id="kutu"><button id="kaydet">Kaydet</button></form></div></main>
<script>window.kirli = false; document.getElementById('kutu').addEventListener('input', function () { window.kirli = true; }); window.imKirli = function () { return window.kirli; };</script><script src="/assets/ihracat_maliyet.js"></script></body></html>`;

(async () => {
  const srv = http.createServer((rq, rs) => {
    const u = new URL(rq.url, 'http://x');
    if (u.pathname.startsWith('/assets/')) {
      const f = path.join(ROOT, u.pathname);
      if (!fs.existsSync(f)) { rs.writeHead(404); return rs.end(); }
      rs.writeHead(200, { 'Content-Type': f.endsWith('.css') ? 'text/css' : 'application/javascript' });
      return rs.end(fs.readFileSync(f));
    }
    if (u.pathname !== '/ihracat_maliyet.php' && rq.method === 'GET') { rs.writeHead(404); return rs.end(); }
    if (rq.method === 'POST') { rq.resume(); rs.writeHead(303, { Location: '/ihracat_maliyet.php?taslak=9' }); return rs.end(); }
    rs.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
    rs.end(u.searchParams.has('ref') || u.searchParams.has('taslak') ? fatura(u.search) : liste());
  });
  await new Promise(r => srv.listen(0, '127.0.0.1', r));
  const base = 'http://127.0.0.1:' + srv.address().port + '/ihracat_maliyet.php';
  const b = await pw.chromium.launch(), p = await b.newPage({ viewport: { width: 1280, height: 800 } }), hatalar = [];
  p.on('pageerror', e => hatalar.push(String(e)));
  const acik = () => p.evaluate(() => document.getElementById('imfDialog').open);
  const ic = (kod) => p.evaluate(k => { const w = document.querySelector('#imfKap iframe').contentWindow; return w.eval(k); }, kod);
  const ac = async () => { await p.click('#imTable a.row-link-a'); await p.waitForSelector('#imfKap iframe.imf-hazir'); };
  const tus = (key) => p.evaluate(k => { const d = document.querySelector('#imfKap iframe').contentDocument; d.dispatchEvent(new d.defaultView.KeyboardEvent('keydown', { key: k, bubbles: true, cancelable: true })); }, key);

  try {
    ok('pencere ve çerçeve betiği PHP dosyalarında bulundu', dialog !== '' && cerceve !== '');
    await p.goto(base);
    await ac();
    const d = await p.evaluate(() => { const r = document.getElementById('imfDialog').getBoundingClientRect(); return { icinde: r.top >= 0 && r.bottom <= innerHeight && r.left >= 0 && r.right <= innerWidth, gen: r.width, url: location.search }; });
    ok('satır, adres değişmeden faturayı pencerede açar; pencere ekrana sığar', await acik() && d.icinde && d.gen > 1100 && d.url === '', JSON.stringify(d));
    const gizli = await ic(`JSON.stringify(['.topbar', '.desktop-sidebar', '[data-im-geri]', '.im-cerceve-ekle'].map(function (s) { return getComputedStyle(document.querySelector(s)).display; }))`);
    ok('pencerede menü, yan menü ve Liste düğmesi yok; + Ekle var', gizli === '["none","none","none","flex"]', gizli);
    await tus('F2');
    ok('pencerede F2 yükleme seçimini açar', await p.evaluate(() => window.f2) === 1);
    ok('faturadan başka sayfaya giden bağlantı yeni sekmede açılır', await ic(`(function () { var a = document.getElementById('dis'); a.addEventListener('click', function (e) { e.preventDefault(); }); a.click(); return a.target; })()`) === '_blank');
    await tus('Escape');
    await p.waitForFunction(() => !document.getElementById('imfDialog').open);
    ok('Esc pencereyi kapatır, değişiklik yoksa liste yeniden yüklenmez', listeSay === 1, String(listeSay));

    // Kaydedilmemiş değişiklik: vazgeç → açık kalır, onay → kapanır
    await ac();
    await ic(`(function () { var k = document.getElementById('kutu'); k.value = '5'; k.dispatchEvent(new Event('input')); })()`);
    await p.evaluate(() => { window.soru = ''; window.confirm = m => { window.soru = m; return false; }; });
    await p.click('#imfDialog [data-imf-kapat]');
    ok('kaydedilmemişte sorar, vazgeçince açık kalır', await p.evaluate(() => window.soru) !== '' && await acik());
    await p.evaluate(() => { window.confirm = () => true; });
    await p.click('#imfDialog [data-imf-kapat]');
    await p.waitForFunction(() => !document.getElementById('imfDialog').open);
    ok('onaylayınca kapanır', !(await acik()));

    // Kayıt başka kayda götürdüyse (düzeltme taslağı) kapanınca liste yenilenir
    await p.goto(base);
    const once = listeSay;
    await ac();
    await ic(`document.getElementById('kaydet').click()`);
    await p.waitForFunction(() => { const f = document.querySelector('#imfKap iframe'); return f && f.contentWindow.location.search === '?taslak=9' && f.contentDocument.readyState === 'complete'; });
    await p.waitForTimeout(200);
    await p.click('#imfDialog [data-imf-kapat]').catch(() => {});
    for (let i = 0; i < 40 && listeSay === once; i++) await p.waitForTimeout(50);
    ok('kayıttan sonra kapanınca liste yenilenir', listeSay === once + 1, listeSay + ' / ' + once);

    await p.setViewportSize({ width: 390, height: 844 });
    await p.goto(base);
    await Promise.all([p.waitForURL(/\?ref=1/), p.click('#imTable a.row-link-a')]);
    ok('telefonda pencere yok, fatura kendi sayfasında açılır; + Ekle gizli', await p.evaluate(() => !document.documentElement.classList.contains('im-cercevede') && getComputedStyle(document.querySelector('.im-cerceve-ekle')).display === 'none'));
    ok('sayfa hatası yok', hatalar.length === 0, hatalar.join('\n'));
  } catch (e) {
    fail++; console.log('*** FAIL istisna: ' + (e && e.stack || e));
  }
  await b.close(); srv.close();
  console.log(`\n${n - fail} geçti, ${fail} kaldı`);
  process.exit(fail ? 1 : 0);
})();
