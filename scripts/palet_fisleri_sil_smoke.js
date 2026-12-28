// =========================================================
// scripts/palet_fisleri_sil_smoke.js — Palet Fişleri: iki adımlı Sil, klavye, çok sayfalı listede Bul / toplam / parti penceresi / Yazdır.
//   TARAYICI testi, sahte yanıt YOK: gerçek palet_fisleri.php (scripts/_palet_fisleri_istek.php) + gerçek köprü uçları ve gerçek yazıcı +
//   SAHTE SEBO (scripts/sebo_palet_sil_smoke.php, PSIL_E2E=1: "tur" köprünün bir turudur). Veri uydurma.
//   node scripts/palet_fisleri_sil_smoke.js → çıkış 0 = geçti (Playwright yoksa ATLANIR) · PF_SHOT=<klasör> → ekran görüntüleri
// =========================================================
'use strict';
const http = require('http'), fs = require('fs'), os = require('os'), path = require('path');
const { execFile, execFileSync, spawn } = require('child_process');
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
const TMP = fs.mkdtempSync(path.join(os.tmpdir(), 'pfsil_'));
const SHOT = process.env.PF_SHOT || '';
let fail = 0, n = 0;
const ok = (ad, k, ip) => { n++; if (!k) fail++; console.log(ad.padEnd(100) + (k ? 'OK' : '*** FAIL' + (ip !== undefined ? '\n    → ' + ip : ''))); };
const bekle = ms => new Promise(r => setTimeout(r, ms));
const hatalar = [];
const MIME = { '.css': 'text/css; charset=utf-8', '.js': 'application/javascript; charset=utf-8', '.svg': 'image/svg+xml', '.png': 'image/png', '.json': 'application/json', '.woff2': 'font/woff2' };

function phpIstek(spec) {
  return new Promise(res => {
    execFile('php', [path.join(__dirname, '_palet_fisleri_istek.php')], { cwd: ROOT, maxBuffer: 64 * 1024 * 1024, env: { ...process.env, PF_T_SPEC: Buffer.from(JSON.stringify(spec)).toString('base64') } }, (err, out) => {
      const s = String(out || ''), p = s.lastIndexOf('\n@@STOK@@');
      if (p < 0) return res({ kod: 500, govde: s, basliklar: [], hata: 'alt süreç çıktısı çözülemedi' + (err ? ': ' + err.message : '') });
      try { const r = JSON.parse(s.slice(p + 9)); r.govde = s.slice(0, p) + r.govde; res(r); } catch (e) { res({ kod: 500, govde: s, basliklar: [], hata: 'JSON bozuk' }); }
    });
  });
}
function govdeCoz(tip, buf) {
  const o = {};
  if (/multipart\/form-data/i.test(tip)) {
    const b = (tip.match(/boundary=("?)([^";]+)\1/i) || [])[2];
    if (!b) return o;
    for (const parca of buf.toString('latin1').split('--' + b).slice(1)) {
      if (parca.startsWith('--')) break;
      const i = parca.indexOf('\r\n\r\n'); if (i < 0) continue;
      const ad = (parca.slice(0, i).match(/name="([^"]*)"/) || [])[1]; if (ad === undefined) continue;
      o[ad] = Buffer.from(parca.slice(i + 4).replace(/\r\n$/, ''), 'latin1').toString('utf8');
    }
  } else if (/application\/json/i.test(tip)) {
    try { const j = JSON.parse(buf.toString('utf8') || '{}'); if (j && typeof j === 'object' && !Array.isArray(j)) Object.assign(o, j); } catch (e) { /* boş */ }
  } else {
    for (const [k, v] of new URLSearchParams(buf.toString('utf8'))) o[k] = v;
  }
  return o;
}
const kokYol = h => h.replace(/(href|src|action)="(?:\.\.?\/)+((?:assets\/|palet_fisleri|api_hizli_kart|manifest\.json|index\.php)[^"]*)"/g, '$1="/$2"');

async function sunucu(db) {
  const istekler = [];
  let kuyruk = Promise.resolve();
  const srv = http.createServer((rq, rs) => {
    const u = new URL(rq.url, 'http://x'), ad = u.pathname.replace(/^\/+/, '');
    if (/^(assets\/|manifest\.json$)/.test(ad) && !ad.includes('..')) {
      const f = path.join(ROOT, ad);
      if (fs.existsSync(f) && fs.statSync(f).isFile()) { rs.writeHead(200, { 'Content-Type': MIME[path.extname(f)] || 'application/octet-stream', 'Cache-Control': 'no-store' }); return fs.createReadStream(f).pipe(rs); }
      rs.writeHead(404); return rs.end();
    }
    if (!/^(palet_fisleri|api_hizli_kart)\.php$/.test(ad)) { rs.writeHead(404, { 'Content-Type': 'text/plain' }); return rs.end('yok: ' + ad); }
    const parcalar = [];
    rq.on('data', c => parcalar.push(c));
    rq.on('end', () => {
      const get = {}; for (const [k, v] of u.searchParams) { const m = k.match(/^(\w+)\[(\w+)\]$/); if (m) (get[m[1]] = get[m[1]] || {})[m[2]] = v; else get[k] = v; }   // k[sütun]=… PHP'deki gibi dizi
      const post = rq.method === 'POST' ? govdeCoz(String(rq.headers['content-type'] || ''), Buffer.concat(parcalar)) : {};
      const server = { REQUEST_METHOD: rq.method };
      if (rq.headers['x-requested-with']) server.HTTP_X_REQUESTED_WITH = rq.headers['x-requested-with'];
      if (rq.headers.accept) server.HTTP_ACCEPT = rq.headers.accept;
      if (rq.headers['content-type']) server.CONTENT_TYPE = rq.headers['content-type'];
      const spec = { dosya: ad, get, post, server, admin: true, sid: 'pfsilE2E' + process.pid, db, perms: ['reports.export', 'records.read'] };
      kuyruk = kuyruk.then(() => phpIstek(spec)).then(r => {
        istekler.push({ yontem: rq.method, dosya: ad, kod: r.kod, post, hata: r.hata || null, govde: r.govde.length < 20000 ? r.govde : '' });
        const bas = { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store' };
        for (const h of r.basliklar || []) { const i = h.indexOf(':'); if (i > 0) bas[h.slice(0, i).trim()] = h.slice(i + 1).trim(); }
        let g = r.govde;
        if (/html/i.test(bas['Content-Type'])) g = kokYol(g);
        if (r.hata) { rs.writeHead(500, { 'Content-Type': 'text/plain; charset=utf-8' }); return rs.end('PHP HATA: ' + r.hata + '\n' + g.slice(0, 3000)); }
        rs.writeHead(r.kod || 200, bas); rs.end(g);
      });
    });
  });
  await new Promise(r => srv.listen(0, '127.0.0.1', r));
  return { db, url: 'http://127.0.0.1:' + srv.address().port, istekler, kapat: () => new Promise(r => srv.close(() => r())) };
}
function dbYaz(db, sql) { execFileSync('php', ['-r', '$p=new PDO("sqlite:".$argv[1]);$p->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);$p->exec($argv[2]);', db, sql], { cwd: ROOT }); }
const kisaBekle = async (p, fn, arg, ms) => { try { await p.waitForFunction(fn, arg, { timeout: ms || 8000 }); return true; } catch (e) { return false; } };
const shot = async (p, ad) => { if (SHOT) { fs.mkdirSync(SHOT, { recursive: true }); await p.screenshot({ path: path.join(SHOT, ad + '.png') }); } };

/** Köprü + sahte SEBO süreci: komut satırı → tek satır JSON. */
function kopru(db) {
  const c = spawn('php', [path.join(__dirname, 'sebo_palet_sil_smoke.php')], { cwd: ROOT, env: { ...process.env, STOK_E2E_DB: db, PSIL_E2E: '1' }, stdio: ['pipe', 'pipe', 'pipe'] });
  let tampon = '', hataMetni = ''; const satirlar = [], bekleyen = [];
  c.stderr.on('data', d => { hataMetni += d; });
  c.stdout.on('data', d => {
    tampon += d;
    for (let i; (i = tampon.indexOf('\n')) >= 0;) { const s = tampon.slice(0, i); tampon = tampon.slice(i + 1); (bekleyen.shift() || (x => satirlar.push(x)))(s); }
  });
  const oku = () => new Promise((res, rej) => {
    const z = setTimeout(() => rej(new Error('köprü süreci yanıt vermedi: ' + hataMetni.slice(0, 1500))), 30000);
    const al = s => { clearTimeout(z); try { res(JSON.parse(s)); } catch (e) { rej(new Error('köprü süreci: ' + s.slice(0, 1500))); } };
    if (satirlar.length) al(satirlar.shift()); else bekleyen.push(al);
  });
  return { oku, komut: k => { c.stdin.write(k + '\n'); return oku(); }, kapat: () => c.stdin.end() };
}
const URL_LISTE = '/palet_fisleri.php?baslangic=2026-12-01';
const sayfaAc = async (browser, srv, vp, dokunmatik) => {
  const ctx = await browser.newContext({ viewport: vp, locale: 'tr-TR', serviceWorkers: 'block', deviceScaleFactor: 1, hasTouch: !!dokunmatik, isMobile: !!dokunmatik });
  const p = await ctx.newPage();
  p.on('pageerror', e => hatalar.push('[' + vp.width + '] pageerror: ' + e.message));
  p.on('console', m => { if (m.type() === 'error' && !/^Failed to load resource/.test(m.text())) hatalar.push('[' + vp.width + '] console: ' + m.text()); });
  await p.goto(srv.url + URL_LISTE, { waitUntil: 'load' });
  await hazir(p);
  return p;
};
const hazir = p => kisaBekle(p, () => !!window.PALET_FISLERI && (!!document.querySelector('#pfBody .pf-row-selected') || !document.querySelector('#pfBody tr')));
const yenile = async p => { await p.goto(p.url().split('/palet')[0] + URL_LISTE, { waitUntil: 'load' }); await hazir(p); };
/** Canlı yenilemeyi hemen çalıştırır, koşul sağlanana kadar bekler. */
const canli = async (p, fn, arg) => { for (let i = 0; i < 12; i++) { await p.evaluate(() => document.dispatchEvent(new Event('visibilitychange'))); if (await kisaBekle(p, fn, arg, 1500)) return true; } return false; };
const sec = (p, id, col) => p.click(`#pfBody tr[data-id="${id}"] td[data-col="${col || 'parti_no'}"]`);
const odakBirak = p => p.evaluate(() => document.activeElement && document.activeElement.blur());
const durum = p => p.evaluate(() => ({
  acik: document.getElementById('pfSilDialog').open, metin: document.getElementById('pfSilMetin').textContent, hata: document.getElementById('pfSilHata').textContent,
  secili: document.querySelector('#pfBody .pf-row-selected')?.dataset.id || '', kol: document.querySelector('#pfBody .pf-cell-selected')?.dataset.col || '',
  alt: document.getElementById('pfStatus').textContent, uyari: document.getElementById('pfStatus').classList.contains('pf-status-uyari'), sayac: document.getElementById('pfCount').textContent.trim(),
  satir: Array.from(document.querySelectorAll('#pfBody tr')).filter(r => !r.hidden).map(r => r.dataset.id),
  toplam: Object.fromEntries(['parti', 'palet', 'adet', 'brut'].map(k => [k, document.querySelector(`[data-sum="${k}"]`).textContent])),
  cip: Array.from(document.querySelectorAll('#pfFiltreler > *')).map(c => c.textContent.trim()), sayfali: !!document.querySelector('#pfAlt .pf-sayfalama'),
}));
const J = x => JSON.stringify(x);

async function silAdimlari(browser, srv, k, bilgi) {
  const p = await sayfaAc(browser, srv, { width: 1440, height: 900 });
  const p2 = await sayfaAc(browser, srv, { width: 1440, height: 900 });   // başka kullanıcının açık sayfası
  const id = String(bilgi.pid[204]), kirmizi = `i${bilgi.rid[204]}-${bilgi.pid[204]}`;
  await sec(p, id); await odakBirak(p);
  await p.keyboard.press('F3');
  let d = await durum(p);
  ok('F3 tablo odakta değilken de Sil penceresini açar; ilk Sil iptal der, hata yazmaz', d.acik && / iptal edilir ve listede kırmızı kalır/.test(d.metin) && d.hata === '', J(d));
  await p.keyboard.press('Enter');
  ok('ilk Sil: pencere kapanır, satır kırmızı', await kisaBekle(p, i => !document.getElementById('pfSilDialog').open && document.querySelector(`#pfBody tr[data-id="${i}"]`)?.dataset.silme === 'iptal_bekliyor', id), J(await durum(p)));
  ok('başka açık sayfada da satır canlı yenilemeyle KIRMIZI olur', await canli(p2, i => { const t = document.querySelector(`#pfBody tr[data-id="${i}"]`); return t && t.dataset.silme === 'iptal_bekliyor' && t.classList.contains('pf-row-silinecek'); }, id));
  await p.keyboard.press('Delete');
  d = await durum(p);
  ok('SEBO onaylamadan ikinci Sil: pencere açılmaz, neden kırmızı yazar', !d.acik && d.uyari && /iptal ediliyor/.test(d.alt), J(d));
  ok('köprü iptali SEBO\'ya yazdı', J((await k.komut('tur')).tur) === '["yazildi"]');
  ok('SEBO onaylayınca satır kırmızı İptal satırına döner ve SEÇİLİ kalır', await canli(p, i => document.querySelector(`#pfBody tr[data-id="${i}"]`)?.classList.contains('pf-row-selected') && document.querySelector(`#pfBody tr[data-id="${i}"]`).classList.contains('pf-row-silinecek'), kirmizi), J(await durum(p)));

  // Kullanıcının yaşadığı durum: köprü programı ikinci Sil için eski
  await k.komut('ajan 1.22.0');
  await p.keyboard.press('Delete');
  d = await durum(p);
  ok('sayfa açıkken köprü eskiyse pencere önce normal açılır', d.acik && d.hata === '', J(d));
  await p.click('#pfSilOnay');
  ok('sunucu kabul etmezse pencere AÇIK kalır, neden içinde yazar', await kisaBekle(p, () => document.getElementById('pfSilDialog').open && /1\.33\.0/.test(document.getElementById('pfSilHata').textContent)), J(await durum(p)));
  ok('aynı neden alt satırda da kırmızı', (d = await durum(p)).uyari && /1\.33\.0/.test(d.alt), J(d));
  await p.click('#pfSilIptal');
  await yenile(p);
  await sec(p, kirmizi); await odakBirak(p);
  await p.keyboard.press('F3');
  d = await durum(p);
  ok('yenilenen sayfada neden pencere açılır açılmaz görünür (sürümlerle)', d.acik && /1\.33\.0/.test(d.hata) && /1\.22\.0/.test(d.hata), J(d));
  await shot(p, 'sil_1440_eski_kopru');
  await p.click('#pfSilIptal');

  const m = await sayfaAc(browser, srv, { width: 390, height: 844 }, true);
  await sec(m, kirmizi);
  await m.evaluate(() => document.querySelector('[data-pf="sil"]').click());
  const y = await m.evaluate(() => { const r = document.getElementById('pfSilDialog').getBoundingClientRect(), o = document.getElementById('pfSilOnay').getBoundingClientRect(); return { tasma: document.documentElement.scrollWidth - innerWidth, sol: r.left, sag: innerWidth - r.right, ust: r.top, alt: innerHeight - r.bottom, dugme: r.bottom - o.bottom, metinTasma: document.getElementById('pfSilHata').scrollWidth - document.getElementById('pfSilHata').clientWidth }; });
  ok('telefonda neden yazılı pencere ekrana sığar, yatay taşma yok', y.tasma <= 0 && y.sol >= 0 && y.sag >= 0 && y.ust >= 0 && y.alt >= 0 && y.dugme >= 0 && y.metinTasma <= 0 && /1\.33\.0/.test((await durum(m)).hata), J(y));
  await shot(m, 'sil_390_eski_kopru');
  await m.context().close();

  // Köprü güncellendi: Sil'e yeniden basınca silinir
  await k.komut('ajan');
  await yenile(p);
  await sec(p, kirmizi); await odakBirak(p);
  await p.keyboard.press('Delete');
  ok('köprü güncellenince neden yazısı kalkar', (await durum(p)).hata === '');
  await p.keyboard.press('Enter');
  await kisaBekle(p, () => !document.getElementById('pfSilDialog').open);
  ok('köprü fişi SEBO\'dan sildi', J((await k.komut('tur')).tur) === '["yazildi"]');
  ok('satır listeden kalkar, seçim başka fişe kaymaz', await canli(p, i => !document.querySelector(`#pfBody tr[data-id="${i}"]`) && !document.querySelector('#pfBody .pf-row-selected'), kirmizi), J(await durum(p)));
  await p.keyboard.press('F3');
  d = await durum(p);
  ok('satır seçili değilken Sil: neden kırmızı yazar', !d.acik && d.uyari && /satırı seçin/.test(d.alt), J(d));
  await p.context().close(); await p2.context().close();
}

async function klavyeVePencere(browser, srv, bilgi) {
  const p = await sayfaAc(browser, srv, { width: 1440, height: 900 });
  const acikMi = () => p.evaluate(() => !document.getElementById('pfDialog').hidden);
  await sec(p, bilgi.pid[202]); await odakBirak(p);
  await p.focus('#pfFiltre input[name="baslangic"]'); await p.keyboard.press('F3');
  ok('yazı alanındayken satır tuşları çalışmaz', !(await durum(p)).acik);
  await odakBirak(p);
  await p.keyboard.press('Control+F4');
  ok('Ctrl+F4 tarayıcıya bırakılır', !(await acikMi()));
  await p.keyboard.press('F4');
  ok('F4 tablo odakta değilken de Düzelt\'i açar', await acikMi());
  await p.fill('#pfForm input[name="aciklama1"]', 'YARIM KALAN');
  await p.click('[data-pf-win-min]');
  await sec(p, bilgi.pid[203]);
  await p.evaluate(() => document.querySelector('[data-pf="duzelt"]').click());
  ok('küçültülmüş pencere varken Düzelt / Ekle yarım kalan girişi silmez, pencereyi geri açar', await p.evaluate(() => !document.getElementById('pfDialog').hidden && document.querySelector('#pfForm input[name="aciklama1"]').value === 'YARIM KALAN'));
  await p.click('#pfCancel');

  // Sayı araması (tek sayfa: tarayıcıda süzülür)
  const url = p.url();
  await sec(p, bilgi.pid[203], 'brut_kg'); await odakBirak(p);
  await p.keyboard.press('Space');
  await p.waitForSelector('#pfBulDialog[open]');
  await bekle(60);
  await p.fill('#pfBulMetin', '1050'); await p.keyboard.press('Enter');
  let d = await durum(p);
  ok('Bul: «1050» yazınca 1.050 kg fiş bulunur, sayfa yenilenmez', d.satir.join() === String(bilgi.pid[203]) && p.url() === url && d.cip.length === 1, J(d));
  await p.click('#pfFiltreler button');
  ok('× süzgeci kaldırır', (await durum(p)).satir.length > 1);

  // Başlangıç tarihi elle yazılırken yarım yıl listeyi yenilemez
  let gezinti = 0; p.on('framenavigated', f => { if (f === p.mainFrame()) gezinti++; });
  const tarih = v => p.evaluate(x => { const i = document.querySelector('#pfFiltre input[name="baslangic"]'); i.value = x; i.dispatchEvent(new Event('change', { bubbles: true })); }, v);
  for (const v of ['0002-12-05', '0202-12-05', '']) await tarih(v);
  await bekle(1000);
  ok('yarım yazılan tarih listeyi yenilemez', gezinti === 0);
  await tarih('2026-12-05');
  ok('tamamlanan tarih listeyi yeniler', await kisaBekle(p, () => /baslangic=2026-12-05/.test(location.search)));
  await p.context().close();
}

async function cokSayfa(browser, srv) {
  const p = await sayfaAc(browser, srv, { width: 1440, height: 900 });
  let d = await durum(p);
  ok('liste 250 fişle iki sayfa', d.sayfali && d.satir.length === 250, d.satir.length + ' ' + d.sayac);
  const t1 = await p.evaluate(() => Array.from(document.querySelectorAll('#pfBody tr')).filter(r => r.querySelector('[data-col="parti_no"]').dataset.value === 'T-1').map(r => r.dataset.id));
  await sec(p, t1[0]);
  ok('alt toplamlar partinin öbür sayfadaki fişlerini de sayar', await kisaBekle(p, () => document.querySelector('[data-sum="palet"]').textContent === '3' && document.querySelector('[data-sum="brut"]').textContent === '30'), J([t1, (await durum(p)).toplam]));
  dbYaz(srv.db, "UPDATE loading_pallets SET kasa_adeti = 4 WHERE id = (SELECT MIN(p.id) FROM loading_pallets p JOIN loading_records r ON r.id = p.loading_record_id WHERE r.parti_no = 'T-1')");
  ok('öbür sayfada değişen fiş alt toplama canlı yenilemeyle yansır', await canli(p, () => document.querySelector('[data-sum="adet"]').textContent === '6'), J((await durum(p)).toplam));
  await p.click('[data-pf-liste]');
  ok('parti penceresi bütün sayfalardaki paletleri listeler', await kisaBekle(p, () => document.getElementById('pfOzetDialog').open && document.querySelectorAll('#pfOzetTablo tbody tr').length === 3));
  const uzak = await p.evaluate(ids => Array.from(document.querySelectorAll('#pfOzetTablo tbody tr')).map(r => r.dataset.id).find(i => !ids.includes(i)), d.satir);
  await p.click(`#pfOzetTablo tbody tr[data-id="${uzak}"]`);
  await kisaBekle(p, i => location.search.includes('k%5B') && document.querySelector('#pfBody .pf-row-selected')?.dataset.id === i, uzak);
  d = await durum(p);
  ok('öbür sayfadaki palete tıklayınca liste o partiyle süzülür, palet seçilir', !!uzak && d.secili === uzak && d.satir.length === 3 && d.cip.length === 1 && d.toplam.palet === '3', J([uzak, d]));
  await p.click('#pfFiltreler button');
  await kisaBekle(p, () => !location.search.includes('k%5B') && document.querySelectorAll('#pfBody tr').length === 250);
  await hazir(p);
  ok('× süzgeci kaldırır, bütün liste döner', (await durum(p)).satir.length === 250 && !(await durum(p)).cip.length);

  await p.keyboard.press('Space');
  await p.waitForSelector('#pfBulDialog[open]');
  await bekle(60);
  await p.selectOption('#pfBulMod', 'basla'); await p.fill('#pfBulMetin', 't-5'); /* kutu yazılanı büyük harfe çevirir */ await p.focus('#pfBulMetin'); await p.keyboard.press('Enter');
  await kisaBekle(p, () => location.search.includes('k%5B') && document.querySelectorAll('#pfBody tr').length === 11);
  await hazir(p);
  d = await durum(p);
  ok('Bul ikinci sayfadaki fişleri de bulur; aynı sütun seçili, gösterge durur', d.satir.length === 11 && d.sayac === '11' && d.kol === 'parti_no' && d.cip.length === 1 && /T-5/.test(d.cip[0]), J(d));
  await shot(p, 'bul_1440');
  await p.keyboard.press('Space');
  await p.waitForSelector('#pfBulDialog[open]');
  ok('Bul yeniden açılınca süzgeç yazılı gelir', await p.evaluate(() => document.getElementById('pfBulMod').value === 'basla' && document.getElementById('pfBulMetin').value === 'T-5'));
  await p.click('#pfBulIptal');

  await yenile(p);
  await p.evaluate(() => document.getElementById('pfAdd').click());
  await p.fill('#pfForm input[name="aciklama1"]', 'YARIM');
  await p.click('[data-pf-win-min]');
  const url0 = p.url();
  await p.evaluate(() => document.querySelector('[data-pf="bul"]').click());
  d = await durum(p);
  ok('yarım kalan giriş varken Bul sayfayı yenilemez, nedenini söyler', p.url() === url0 && d.uyari && /giriş penceresini/.test(d.alt) && await p.evaluate(() => !document.getElementById('pfBulDialog').open && document.querySelector('#pfForm input[name="aciklama1"]').value === 'YARIM'), J(d.alt));

  await yenile(p);
  await p.evaluate(() => { document.querySelector('[data-pf="yazdir"]').click(); });
  const say = () => { const f = document.querySelector('iframe[srcdoc]'); return f && f.contentDocument ? f.contentDocument.querySelectorAll('tbody tr').length : 0; };
  const hepsi = (await p.evaluate(async () => { const u = new URL(location.href); u.searchParams.set('tum', '1'); const t = document.createElement('template'); t.innerHTML = '<table><tbody>' + (await (await fetch(u)).json()).html + '</tbody></table>'; return t.content.querySelectorAll('tr').length; }));
  await kisaBekle(p, `(${say})() > 0`);
  const basilan = await p.evaluate(say);
  ok('Yazdır listenin tamamını basar (+ toplam satırı)', hepsi > 300 && basilan === hepsi + 1, J([hepsi, basilan]));
  // Süzülen parti de 250'yi geçerse tıklanan paletin sayfası açılır; başka fiş seçilmez
  dbYaz(srv.db, "UPDATE loading_records SET parti_no = 'BÜYÜK' WHERE parti_no LIKE 'T-%'");
  await yenile(p);
  await p.click('[data-pf-liste]');
  await kisaBekle(p, () => document.getElementById('pfOzetDialog').open && document.querySelectorAll('#pfOzetTablo tbody tr').length > 290);
  const son = await p.evaluate(() => { const r = Array.from(document.querySelectorAll('#pfOzetTablo tbody tr')).pop(); r.click(); return r.dataset.id; });
  await kisaBekle(p, i => document.querySelector('#pfBody .pf-row-selected')?.dataset.id === i, son);
  d = await durum(p);
  ok('250\'den büyük partide tıklanan paletin sayfası açılır ve o palet seçilir', d.secili === son && /sayfa=2/.test(p.url()), J([son, d.secili, p.url(), d.alt]));
  await p.context().close();

  const m = await sayfaAc(browser, srv, { width: 390, height: 844 }, true);
  ok('telefonda sayfalı listede yatay taşma yok', await m.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
  await m.context().close();
}

(async () => {
  const db = path.join(TMP, 'pfsil.sqlite'), k = kopru(db);
  let srv = null, browser = null;
  try {
    const bilgi = await k.oku();
    srv = await sunucu(db);
    browser = await pw.chromium.launch();
    await silAdimlari(browser, srv, k, bilgi);
    dbYaz(db, `UPDATE loading_pallets SET brut_kg = 1050 WHERE id = ${Number(bilgi.pid[203])}`);
    await klavyeVePencere(browser, srv, bilgi);
    await k.komut('cok');
    await cokSayfa(browser, srv);
  } catch (e) {
    fail++; console.log('*** FAIL istisna: ' + (e && e.stack || e));
  } finally {
    if (browser) await browser.close();
    if (srv) await srv.kapat();
    k.kapat();
    const phpHata = srv ? srv.istekler.filter(i => i.hata) : [];
    ok('PHP alt süreç hatası yok', phpHata.length === 0, J(phpHata.map(i => i.dosya + ': ' + i.hata)));
    ok('sayfa / konsol hatası yok', hatalar.length === 0, hatalar.join('\n    '));
    fs.rmSync(TMP, { recursive: true, force: true });
  }
  console.log(`\n${n - fail} geçti, ${fail} kaldı`);
  process.exit(fail ? 1 : 0);
})();
