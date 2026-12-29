// =========================================================
// scripts/ihracat_maliyet_pencere_smoke.js — İhracat ve Maliyet: liste üstünde açılan fatura penceresinin tarayıcı testi (v741)
//   Gerçek assets/ihracat-maliyet-fatura-pencere.js + ihracat_maliyet.js + ihracat_maliyet.css; liste ve fatura sayfası küçük taklit.
//   Kapsam: pencere Palet Fişi penceresi gibi (taşınır, küçülür, büyür, liste arkada kullanılır), adres değişmez, içeride menü yok, F2 yükleme seçimini açar, Esc / ✕ kapatır, kaydedilmemişte sorar,
//   kayıttan sonra listeyi yeniler, dış bağlantı yeni sekme, telefonda tam sayfa.
//   Son bölüm gerçek ihracat_maliyet.php sayfalarını çizip (uydurma veri, geçici SQLite) aynı tarayıcıda dener.
//   node scripts/ihracat_maliyet_pencere_smoke.js  → çıkış 0 = geçti (Playwright yoksa ATLANDI) · FATURA_SHOT=<klasör> ekran görüntüleri
// =========================================================
'use strict';
const http = require('http'), fs = require('fs'), os = require('os'), path = require('path'), { spawnSync } = require('child_process');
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
const php = fs.readFileSync(path.join(ROOT, 'config/ihracat_maliyet_liste.php'), 'utf8');
const pencereKod = php.slice(php.indexOf("echo '<div class=\"mk-win imf-win\""), php.indexOf("if ($eklenir) echo im_yukleme_sec_pencere("));
const dialog = pencereKod.replace(/implode\([\s\S]*?'sw'\]\)\)/, () => "'" + ['n', 's', 'e', 'w', 'ne', 'nw', 'se', 'sw'].map(y => `<div class="mk-win-rh" data-dir="${y}"></div>`).join('') + "'")
  .match(/'([^']*)'/g).map(x => x.slice(1, -1)).join('');
const cerceve = (fs.readFileSync(path.join(ROOT, 'ihracat_maliyet.php'), 'utf8').match(/<script>[^<]*im-cercevede[\s\S]*?<\/script>/) || [''])[0];
const bas = '<!doctype html><html lang="tr"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/assets/style.css"><link rel="stylesheet" href="/assets/palet-fisleri.css"><link rel="stylesheet" href="/assets/pencere-tasarim.css"><link rel="stylesheet" href="/assets/ihracat_maliyet.css">';
// Gerçek sayfalar: sebo_fatura_hazirla_smoke örnek verisi + tasarim_render (yönetici olarak)
const TMP = fs.mkdtempSync(path.join(os.tmpdir(), 'im_pencere_')), SHOT = process.env.FATURA_SHOT || '';
process.on('exit', () => fs.rmSync(TMP, { recursive: true, force: true }));
function gercekSayfalar() {
  const env = { ...process.env, CARI_E2E_DB: path.join(TMP, 'im.sqlite') };
  spawnSync('php', [path.join(ROOT, 'scripts/sebo_fatura_hazirla_smoke.php')], { env, encoding: 'utf8' });
  const istek = { '': '{}', 'ref=600': '{"ref":"600"}', 'taslak=3': '{"taslak":"3"}' };
  const c = spawnSync('php', [path.join(ROOT, 'scripts/tasarim_render.php'), TMP, ...Object.values(istek).flatMap(g => ['ihracat_maliyet.php', g])], { env, encoding: 'utf8' });
  const oku = q => { try { return fs.readFileSync(path.join(TMP, 'ihracat_maliyet' + (q ? '_' + q.replace('=', '_') : '') + '.html'), 'utf8').replace(/<base[^>]*>/, ''); } catch (e) { return ''; } };
  return { sayfa: Object.fromEntries(Object.keys(istek).map(q => [q, oku(q)])), kayit: (c.stdout || '') + (c.stderr || '') };
}
let gercek = null;
let listeSay = 0;
const postlar = [];
const liste = () => { listeSay++; return `${bas}<section class="pf-page im-pf-page" id="imPage"><table id="imTable"><tbody id="imBody"><tr data-record-id="f1"><td><a class="im-satir-btn" href="ihracat_maliyet.php?ref=1">501</a></td></tr><tr data-record-id="f2"><td><a class="im-satir-btn" id="ikinci" href="ihracat_maliyet.php?ref=2">502</a></td></tr></tbody></table></section>
${dialog}<script>window.f2 = 0; window.imYuklemeSec = { ac: function () { window.f2++; } };</script><script src="/assets/ihracat-maliyet-fatura-pencere.js"></script></html>`; };
const fatura = (q) => `${bas}<body>${cerceve}<header class="topbar">menü</header><aside class="desktop-sidebar">yan menü</aside><main class="container"><div class="sebo-sayfa im-sayfa pt pt-sayfa">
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
    if (rq.method === 'POST') { let g = ''; rq.on('data', x => { g += x; }); rq.on('end', () => { postlar.push(g); rs.writeHead(303, { Location: '/ihracat_maliyet.php?taslak=9' }); rs.end(); }); return; }
    rs.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
    if (gercek) return rs.end(gercek.sayfa[u.search.slice(1)] || gercek.sayfa['']);
    rs.end(u.searchParams.has('ref') || u.searchParams.has('taslak') ? fatura(u.search) : liste());
  });
  await new Promise(r => srv.listen(0, '127.0.0.1', r));
  const base = 'http://127.0.0.1:' + srv.address().port + '/ihracat_maliyet.php';
  const b = await pw.chromium.launch(), p = await b.newPage({ viewport: { width: 1280, height: 800 } }), hatalar = [];
  p.on('pageerror', e => hatalar.push(String(e)));
  const acik = () => p.evaluate(() => !document.getElementById('imfDialog').hidden);
  const ic = (kod) => p.evaluate(k => { const w = document.querySelector('#imfKap iframe').contentWindow; return w.eval(k); }, kod);
  const ac = async () => { await p.click('#imTable a.im-satir-btn'); await p.waitForSelector('#imfKap iframe.imf-hazir'); };
  const tus = (key) => p.evaluate(k => { const d = document.querySelector('#imfKap iframe').contentDocument; d.dispatchEvent(new d.defaultView.KeyboardEvent('keydown', { key: k, bubbles: true, cancelable: true })); }, key);

  try {
    ok('pencere ve çerçeve betiği PHP dosyalarında bulundu', /id="imfDialog"/.test(dialog) && /id="imfDok"/.test(dialog) && (dialog.match(/mk-win-rh/g) || []).length === 8 && cerceve !== '', dialog);
    await p.goto(base);
    await ac();
    const d = await p.evaluate(() => { const r = document.getElementById('imfDialog').getBoundingClientRect(); return { icinde: r.top >= 0 && r.bottom <= innerHeight && r.left >= 0 && r.right <= innerWidth, gen: r.width, url: location.search }; });
    ok('satır, adres değişmeden faturayı pencerede açar; pencere ekrana sığar', await acik() && d.icinde && d.gen > 1100 && d.url === '', JSON.stringify(d));
    const gizli = await ic(`JSON.stringify(['.topbar', '.desktop-sidebar', '[data-im-geri]', '.im-cerceve-ekle'].map(function (s) { return getComputedStyle(document.querySelector(s)).display; }))`);
    ok('pencerede menü, yan menü ve Liste düğmesi yok; + Ekle var', gizli === '["none","none","none","flex"]', gizli);
    // Palet Fişi penceresi gibi: başlık çubuğundan sağa sola kayar, liste arkada kullanılır
    const kutu = () => p.evaluate(() => { const r = document.getElementById('imfDialog').getBoundingClientRect(); return { x: Math.round(r.left), y: Math.round(r.top), w: Math.round(r.width), h: Math.round(r.height) }; });
    const surukle = async (x0, y0, dx, dy) => { await p.mouse.move(x0, y0); await p.mouse.down(); await p.mouse.move(x0 + dx / 2, y0 + dy / 2, { steps: 4 }); await p.mouse.move(x0 + dx, y0 + dy, { steps: 4 }); await p.mouse.up(); };
    const k0 = await kutu();
    ok('başlıkta faturanın adı yazar', await p.textContent('#imfBaslik') === 'Fatura ?ref=1', await p.textContent('#imfBaslik'));
    await surukle(k0.x + 300, k0.y + 14, 400, 200);
    const k1 = await kutu();
    ok('pencere başlığından tutulup taşınır, boyu değişmez', k1.x === k0.x + 400 && k1.y === k0.y + 200 && k1.w === k0.w && k1.h === k0.h, JSON.stringify([k0, k1]));
    await surukle(k1.x + 100, k1.y + 14, -5000, 4000);
    const k2 = await kutu();
    ok('ekrandan bütünüyle çıkmaz: başlığın bir ucu tutulabilir kalır', k2.x + k2.w >= 120 && k2.y <= 800 - 44, JSON.stringify(k2));
    await p.dispatchEvent('#imfCubuk', 'dblclick');
    const kMax = await kutu();
    ok('başlığa çift tıklayınca ekranı kaplar', kMax.w >= 1200 && kMax.h >= 760, JSON.stringify(kMax));
    await p.click('#imfDialog [data-imf-buyut]');
    await p.click('#imfDialog [data-imf-kucult]');
    ok('küçültülünce liste açılır, pencere köşede bekler', !(await acik()) && await p.isVisible('#imfDok') && await p.textContent('#imfDokBaslik') === 'Fatura ?ref=1');
    await p.click('#imTable a.im-satir-btn');
    ok('küçültülmüş kayıt yeniden açılınca aynı pencere geri gelir', await acik() && !(await p.isVisible('#imfDok')) && await p.evaluate(() => document.querySelectorAll('#imfKap iframe').length) === 1);
    await p.evaluate(() => sessionStorage.removeItem('im.pencere'));
    await tus('F2');
    ok('pencerede F2 yükleme seçimini açar', await p.evaluate(() => window.f2) === 1);
    ok('faturadan başka sayfaya giden bağlantı yeni sekmede açılır', await ic(`(function () { var a = document.getElementById('dis'); a.addEventListener('click', function (e) { e.preventDefault(); }); a.click(); return a.target; })()`) === '_blank');
    await tus('Escape');
    await p.waitForFunction(() => document.getElementById('imfDialog').hidden);
    ok('Esc pencereyi kapatır, değişiklik yoksa liste yeniden yüklenmez', listeSay === 1, String(listeSay));
    await ac();
    await p.evaluate(() => document.getElementById('ikinci').click());
    await p.waitForFunction(() => { const f = document.querySelector('#imfKap iframe.imf-hazir'); return f && f.contentWindow.location.search === '?ref=2'; });
    ok('pencere açıkken listeden başka kayıt seçilince aynı pencerede o açılır', await acik() && await p.evaluate(() => document.querySelectorAll('#imfKap iframe').length) === 1);
    await tus('Escape');

    // Kaydedilmemiş değişiklik: vazgeç → açık kalır, onay → kapanır
    await ac();
    await ic(`(function () { var k = document.getElementById('kutu'); k.value = '5'; k.dispatchEvent(new Event('input')); })()`);
    await p.evaluate(() => { window.soru = ''; window.confirm = m => { window.soru = m; return false; }; });
    await p.click('#imfDialog [data-imf-kapat]');
    ok('kaydedilmemişte sorar, vazgeçince açık kalır', await p.evaluate(() => window.soru) !== '' && await acik());
    await p.evaluate(() => { window.confirm = () => true; });
    await p.click('#imfDialog [data-imf-kapat]');
    await p.waitForFunction(() => document.getElementById('imfDialog').hidden);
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
    await Promise.all([p.waitForURL(/\?ref=1/), p.click('#imTable a.im-satir-btn')]);
    ok('telefonda pencere yok, fatura kendi sayfasında açılır; + Ekle gizli', await p.evaluate(() => !document.documentElement.classList.contains('im-cercevede') && getComputedStyle(document.querySelector('.im-cerceve-ekle')).display === 'none'));

    // ── Gerçek sayfalar ──
    gercek = gercekSayfalar();
    ok('gerçek liste, fatura ve taslak çizildi', /data-record-id="f600"/.test(gercek.sayfa['']) && /im-ust/.test(gercek.sayfa['ref=600']) && /im-ust/.test(gercek.sayfa['taslak=3']), gercek.kayit);
    const cek = async ad => { if (SHOT) { fs.mkdirSync(SHOT, { recursive: true }); await p.waitForTimeout(150); await p.screenshot({ path: path.join(SHOT, 'ihracat_maliyet_' + ad + '.png') }); } };
    const tasma = () => p.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
    await p.setViewportSize({ width: 1440, height: 900 });
    await p.goto(base);
    await p.click('#imTable tr[data-record-id="f600"] td[data-col="cari"]', { position: { x: 4, y: 4 } });
    await p.waitForTimeout(100);
    ok('gerçek liste: tek tık ne pencere ne sayfa açar, satırı seçer', p.url() === base && !(await acik()) && await p.evaluate(() => document.querySelector('.pf-row-selected')?.dataset.recordId) === 'f600');
    await cek('liste');
    await p.keyboard.press('Space');
    ok('gerçek liste: Boşluk aramayı seçili sütunda açar', await p.evaluate(() => document.getElementById('imBulDialog').open && document.getElementById('imBulBaslik').textContent) === 'Cari');
    await cek('bul');
    await p.keyboard.press('Escape');
    await p.dblclick('#imTable tr[data-record-id="f600"] td[data-col="cari"]', { position: { x: 4, y: 4 } });
    await p.waitForSelector('#imfKap iframe.imf-hazir');
    const g0 = await kutu();
    await surukle(g0.x + 260, g0.y + 14, 60, 40);
    const g1 = await kutu();
    ok('gerçek liste: çift tık pencereyi açar, pencere taşınır', await acik() && g1.x === g0.x + 60 && g1.y === g0.y + 40, JSON.stringify([g0, g1]));
    ok('gerçek fatura pencerede yana taşmaz', await ic('document.documentElement.scrollWidth - document.documentElement.clientWidth') <= 0);
    // v774: ✕ hep kırmızı; faturayı iptal eden düğme solda, ✕'in altına gelmez (sayfada yetkiye bağlı; yoksa aynı yere örneği konur)
    const ornek = '<form method="post" action="kaydet.php" class="sebo-satir-form im-iptal" data-onay-baslik="Fatura IF-600 iptal edilsin mi?" data-onay="Satırları silinir." data-onay-evet="Evet, iptal et"><input type="hidden" name="islem" value="sebo_iptal"><button type="submit" class="btn btn-sm btn-danger">Faturayı iptal et</button></form>';
    const yer = await p.evaluate(ornek => {
      const f = document.querySelector('#imfKap iframe'), d = f.contentDocument, x = document.querySelector('#imfDialog .mk-win-btn--close');
      if (!d.querySelector('.im-iptal')) d.querySelector('.im-dugmeler .im-yazdir-menu').insertAdjacentHTML('afterend', ornek);
      const i = d.querySelector('.im-iptal').getBoundingClientRect(), y = d.querySelector('.im-dugmeler .im-yazdir-menu').getBoundingClientRect(), xr = x.getBoundingClientRect(), fr = f.getBoundingClientRect();
      return { renk: getComputedStyle(x).backgroundColor, uzak: Math.round(xr.left - (fr.left + i.right)), yazdiraYakin: Math.round(i.left - y.right), ayniSira: Math.abs(i.top - y.top) < 6 };
    }, ornek);
    const [r, g, m] = (yer.renk.match(/\d+/g) || []).map(Number), kirmizi = r > 180 && g < 70 && m < 70;
    ok('✕ kırmızı; faturayı iptal eden düğme solda Yazdır\'ın yanında, ✕\'ten uzakta', kirmizi && yer.uzak > 400 && yer.yazdiraYakin >= 0 && yer.yazdiraYakin < 20 && yer.ayniSira, JSON.stringify(yer));
    await cek('pencere');
    // Kesilmiş faturada iptal sorusuz gidiyordu (v778): düğme önce pencere açar, imleç Vazgeç'tedir; Esc yalnız soruyu kapatır
    postlar.length = 0;
    const soru = () => ic(`(function () { var d = document.querySelector('.im-onay-dialog'); return d ? [d.open, d.querySelector('h2').textContent, document.activeElement.textContent].join('|') : ''; })()`);
    await p.frameLocator('#imfKap iframe').locator('.im-iptal button').click();
    await cek('iptal_sorusu');
    const s1 = await soru();
    await p.keyboard.press('Enter');
    ok('Faturayı iptal et önce sorar; Enter Vazgeç\'e basar, bir şey gitmez', /^true\|Fatura .+ iptal edilsin mi\?\|Vazgeç$/.test(s1) && await soru() === '' && postlar.length === 0 && await acik(), s1 + ' / ' + await soru() + ' / ' + postlar.length);
    await p.frameLocator('#imfKap iframe').locator('.im-iptal button').click();
    await p.keyboard.press('Escape');
    const esc = { soru: await soru(), acik: await acik(), post: postlar.length };
    ok('soru açıkken Esc yalnız soruyu kapatır, fatura penceresi açık kalır', esc.soru === '' && esc.acik && esc.post === 0, JSON.stringify(esc));
    await p.evaluate(() => window.imFaturaPencere.ac('ihracat_maliyet.php?taslak=3'));
    await p.waitForFunction(() => { const f = document.querySelector('#imfKap iframe.imf-hazir'); return f && f.contentWindow.location.search === '?taslak=3'; });
    ok('taslakta "SEBO\'ya gönder" düğmesi yok, Kaydet var; yana taşmaz', await ic(`!document.querySelector('[value="sebo_gonder"]') && Boolean(document.querySelector('[value="kaydet"]')) && document.documentElement.scrollWidth <= document.documentElement.clientWidth`));
    await cek('taslak');
    await p.emulateMedia({ colorScheme: 'dark' });
    await p.evaluate(() => { document.documentElement.setAttribute('data-theme', 'dark'); const d = document.querySelector('#imfKap iframe').contentDocument; d.documentElement.setAttribute('data-theme', 'dark'); });
    await cek('taslak_koyu');
    await p.emulateMedia({ colorScheme: 'light' });
    await p.setViewportSize({ width: 390, height: 844 });
    await p.goto(base);
    ok('gerçek liste telefonda yana taşmaz', await tasma() <= 0, String(await tasma()));
    await cek('telefon_liste');
    await p.goto(base + '?taslak=3');
    ok('gerçek taslak telefonda yana taşmaz', await tasma() <= 0, String(await tasma()));
    await cek('telefon_taslak');
    // v768: kesilmiş faturada düğmeler telefonda altta sabit; ⋯ Notlar'ı açar
    await p.goto(base + '?ref=600');
    const alt = await p.evaluate(() => { const r = document.querySelector('.im-ust-altta .im-dugmeler').getBoundingClientRect(); return { konum: getComputedStyle(document.querySelector('.im-ust-altta .im-dugmeler')).position, sol: r.left, sag: r.right, alt: r.bottom, h1: document.querySelector('.im-ust h1').getBoundingClientRect().width, kart: document.querySelector('.im-sayfa').getBoundingClientRect().width }; });
    ok('gerçek fatura telefonda yana taşmaz; düğmeler altta sabit, başlık çubuğu pencere kadar geniş', await tasma() <= 0 && alt.konum === 'fixed' && alt.sol >= 0 && alt.sag <= 390 && alt.alt <= 844 && Math.abs(alt.h1 - alt.kart) <= 3, JSON.stringify(alt));
    const geri = await p.evaluate(() => { const g = document.querySelector('.im-ust [data-im-geri]'), r = g.getBoundingClientRect(), u = document.querySelector('.im-ust').getBoundingClientRect(); return { gorunur: getComputedStyle(g).display !== 'none', adres: g.getAttribute('href'), ust: r.top - u.top, sag: r.right, boy: r.height }; });
    ok('kendi sayfasında açılan kesilmiş faturada "Listeye dön" telefonda başlıkta görünür', geri.gorunur && /ihracat_maliyet/.test(geri.adres) && geri.ust >= 0 && geri.ust < 12 && geri.sag <= 390 && geri.boy >= 40, JSON.stringify(geri));
    const notGor = () => p.isVisible('[data-im-not-ac]');
    const notOnce = await notGor();
    await p.click('[data-im-uc-nokta]');
    const notAcik = await notGor();
    await cek('telefon_fatura');
    await p.keyboard.press('Escape');
    ok('telefonda ⋯ Notlar düğmesini açar, Esc kapatır', !notOnce && notAcik && !(await notGor()));
    // Onaylanınca gider ve onay=1 taşır (sunucu onaysız iptal etmez)
    postlar.length = 0;
    await p.evaluate(ornek => { if (!document.querySelector('.im-iptal')) document.querySelector('.im-dugmeler .im-yazdir-menu').insertAdjacentHTML('afterend', ornek); document.querySelector('.im-iptal button').click(); }, ornek);
    await Promise.all([p.waitForURL(/taslak=9/), p.click('[data-onay-tamam]')]);
    ok('"Evet, iptal et" iptali bir kez, onay=1 ile gönderir', postlar.length === 1 && /islem=sebo_iptal/.test(postlar[0]) && /onay=1/.test(postlar[0]), JSON.stringify(postlar));
    ok('sayfa hatası yok', hatalar.length === 0, hatalar.join('\n'));
  } catch (e) {
    fail++; console.log('*** FAIL istisna: ' + (e && e.stack || e));
  }
  await b.close(); srv.close();
  console.log(`\n${n - fail} geçti, ${fail} kaldı`);
  process.exit(fail ? 1 : 0);
})();
