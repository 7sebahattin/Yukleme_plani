// =========================================================
// scripts/palet_fisleri_v612_smoke.js — Palet Fişleri v612 TARAYICI uçtan uca testi (gerçek PHP + gerçek assets/palet-fisleri.js + assets/hizli_kart.js)
//   node scripts/palet_fisleri_v612_smoke.js     → çıkış 0 = geçti (Playwright yoksa ATLANIR)
//   PF_SHOT=<klasör>                             → ekran görüntüleri (repoya konmaz)
// Sahte yanıt YOK: küçük köprü sunucu her isteği scripts/_palet_fisleri_istek.php alt süreciyle GERÇEK palet_fisleri.php / api_hizli_kart.php'de
// çalıştırır (dosya SQLite; örnek veri `PF_E2E_KUR=1 php scripts/palet_fisleri_v612_smoke.php`: Kasa 1,8 kg · Euro Palet 25 kg · cari müşteriler).
// 1440 ve 390 (dokunmatik): Ekle penceresi → öneriler stok/cari'den → dara = 10 × 1,8 + 25 = 43 → "⚡ Hızlı ekle: <metin>" (palet + müşteri)
//   → ortak pencere yüzen pencerenin ÜSTÜNDE → Kaydet → seçim alana döner, dara yeni birim darayla güncellenir → Kaydet (yeni kolonlara yazılır).
//   Düzen: yatay taşma yok, Brüt/Dara/Net tek satır, <768'de girdiler 16px.
// =========================================================
'use strict';
const http = require('http'), fs = require('fs'), os = require('os'), path = require('path');
const { execFile, execFileSync } = require('child_process');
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
const TMP = fs.mkdtempSync(path.join(os.tmpdir(), 'pf612_'));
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
      const get = {}; for (const [k, v] of u.searchParams) get[k] = v;
      const post = rq.method === 'POST' ? govdeCoz(String(rq.headers['content-type'] || ''), Buffer.concat(parcalar)) : {};
      const server = { REQUEST_METHOD: rq.method };
      if (rq.headers['x-requested-with']) server.HTTP_X_REQUESTED_WITH = rq.headers['x-requested-with'];
      if (rq.headers.accept) server.HTTP_ACCEPT = rq.headers.accept;
      if (rq.headers['content-type']) server.CONTENT_TYPE = rq.headers['content-type'];
      const spec = { dosya: ad, get, post, server, admin: true, sid: 'pf612E2E' + process.pid, db, perms: ['reports.export', 'records.read'] };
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
  return { url: 'http://127.0.0.1:' + srv.address().port, istekler, kapat: () => new Promise(r => srv.close(() => r())) };
}
function dbSor(db, sql) {
  const kod = '$p=new PDO("sqlite:".$argv[1]);$p->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);echo json_encode($p->query($argv[2])->fetchAll(PDO::FETCH_ASSOC),JSON_UNESCAPED_UNICODE);';
  return JSON.parse(execFileSync('php', ['-r', kod, db, sql], { cwd: ROOT }).toString());
}
function dbYaz(db, sql) { execFileSync('php', ['-r', '$p=new PDO("sqlite:".$argv[1]);$p->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);$p->exec($argv[2]);', db, sql], { cwd: ROOT }); }
const kisaBekle = async (p, fn, arg, ms) => { try { await p.waitForFunction(fn, arg, { timeout: ms || 8000 }); return true; } catch (e) { return false; } };
const shot = async (p, ad) => { if (SHOT) { fs.mkdirSync(SHOT, { recursive: true }); await p.screenshot({ path: path.join(SHOT, ad + '.png') }); } };

async function liOgeleri(p, ad) {
  return p.evaluate(n => Array.from(document.querySelector(`#pfForm input[name="${n}"]`).parentElement.querySelectorAll('.pf-cb-list li')).map(li => ({ t: li.textContent, c: li.className, g: !li.closest('ul').hidden })), ad);
}
async function yaz(p, ad, metin) {
  const el = p.locator(`#pfForm input[name="${ad}"]`);
  await el.click();
  await el.fill('');
  await el.type(metin, { delay: 5 });
  await bekle(120);
}
async function seceTikla(p, ad, metinParca) {
  await p.evaluate(([n, m]) => {
    const li = Array.from(document.querySelector(`#pfForm input[name="${n}"]`).parentElement.querySelectorAll('.pf-cb-list li')).find(x => x.textContent.includes(m));
    if (!li) throw new Error('liste öğesi yok: ' + m);
    li.dispatchEvent(new PointerEvent('pointerdown', { bubbles: true, cancelable: true }));
  }, [ad, metinParca]);
  await bekle(80);
}
const deger = (p, ad) => p.$eval(`#pfForm input[name="${ad}"]`, e => e.value);

async function senaryo(browser, srv, db, vp, dokunmatik) {
  const w = vp.width;
  const ctx = await browser.newContext({ viewport: vp, locale: 'tr-TR', serviceWorkers: 'block', deviceScaleFactor: 1, hasTouch: !!dokunmatik, isMobile: !!dokunmatik });
  const p = await ctx.newPage();
  p.on('pageerror', e => hatalar.push('[' + w + '] pageerror: ' + e.message));
  p.on('console', m => { if (m.type() === 'error' && !/^Failed to load resource/.test(m.text())) hatalar.push('[' + w + '] console: ' + m.text()); });
  p.on('response', r => { if (r.status() >= 500) hatalar.push('[' + w + '] HTTP ' + r.status() + ' ' + r.url()); });
  await p.goto(srv.url + '/palet_fisleri.php', { waitUntil: 'load' });
  await kisaBekle(p, () => !!window.HizliKart && !!window.PALET_FISLERI);
  ok(`[${w}] sayfa yüklendi; HizliKart cari + stok kullanılabilir`, await p.evaluate(() => window.HizliKart.kullanilabilir('cari') && window.HizliKart.kullanilabilir('stok')));
  await p.click('#pfAdd');
  await bekle(400);
  ok(`[${w}] Ekle penceresi açık`, await p.evaluate(() => !document.getElementById('pfDialog').hidden));
  // ── v770: rakam kutuları ortalı; boşken 0 yazar, içine girince 0 kaybolur, boş bırakılınca döner; Ürün · Müstahsil yan yana (bilgisayar)
  const sifir = {};
  for (const n of ['kasa_adeti', 'brut_kg']) {
    const sec = `#pfForm input[name="${n}"]`;
    await p.focus('#pfForm input[name="aciklama1"]');
    const once = await p.inputValue(sec); await p.focus(sec);
    const icinde = await p.inputValue(sec); await p.focus('#pfForm input[name="aciklama1"]');
    sifir[n] = [once, icinde, await p.inputValue(sec)].join('|');
  }
  ok(`[${w}] v770: rakam kutusu 0 → içine girince boş → çıkınca 0`, sifir.kasa_adeti === '0||0' && sifir.brut_kg === '0||0', JSON.stringify(sifir));
  const yer = await p.evaluate(() => {
    const k = n => document.querySelector(`#pfForm input[name="${n}"]`).getBoundingClientRect();
    return { u: Math.round(k('urun').y), m: Math.round(k('mustahsil').y), sag: k('urun').right <= k('mustahsil').x, hiza: getComputedStyle(document.querySelector('#pfForm input[name="net_kg"]')).textAlign };
  });
  ok(`[${w}] v770: rakamlar ortalı${dokunmatik ? '' : ', Müstahsil Ürünün sağında'}`, yer.hiza === 'center' && (dokunmatik || (yer.u === yer.m && yer.sag)), JSON.stringify(yer));

  // ── v704: Kasa Adeti Brüt KG'nin solunda; bilgisayarda pencere kaydırmadan tam sığar (kısa ekranda da)
  const kutu = () => p.evaluate(() => {
    const r = n => { const b = document.querySelector(`#pfForm input[name="${n}"]`).closest('.pf-kg').getBoundingClientRect(); return { x: b.x, y: Math.round(b.y), sag: b.right }; };
    const s = document.querySelector('#pfDialog .pf-win-scroll'), d = document.getElementById('pfDialog').getBoundingClientRect();
    return { a: r('kasa_adeti'), b: r('brut_kg'), n: r('net_kg'), kay: s.scrollHeight - s.clientHeight, ust: d.top, alt: innerHeight - d.bottom };
  });
  if (!dokunmatik) {
    let k = await kutu();
    ok(`[${w}] v704: Kasa Adeti · Brüt · Dara · Net tek satır, Kasa Adeti solda`, k.a.y === k.b.y && k.b.y === k.n.y && k.a.sag <= k.b.x, JSON.stringify(k));
    for (const [gw, gh] of [[1920, 950], [1440, 900], [1536, 730], [1366, 650], [1280, 600]]) {
      await p.setViewportSize({ width: gw, height: gh });
      await p.reload({ waitUntil: 'load' });
      await kisaBekle(p, () => !!window.HizliKart && !!window.PALET_FISLERI);
      await p.click('#pfAdd');
      await bekle(300);
      await p.evaluate(() => document.querySelectorAll('#pfDialog .pf-birim').forEach(b => { b.hidden = false; b.textContent = 'Dara 25 kg'; }));
      k = await kutu();
      ok(`[${gw}×${gh}] v704: pencere kaydırmadan tam sığar`, k.kay <= 0 && k.ust >= 0 && k.alt >= 0, JSON.stringify(k));
      if (SHOT) await p.screenshot({ path: path.join(SHOT, `pf_${gw}x${gh}.png`) });
      await p.evaluate(() => document.querySelectorAll('#pfDialog .pf-birim').forEach(b => { b.hidden = true; b.textContent = ''; }));
    }
    await p.setViewportSize(vp);
  } else {
    const k = await kutu();
    ok(`[${w}] v704: Kasa Adeti üstte, Brüt · Dara · Net altında tek satır`, k.a.y < k.b.y && k.b.y === k.n.y, JSON.stringify(k));
  }

  // ── v613: liste boşken açılır kutuda seçilemez bilgi satırı (palet listesi geçici boşaltılır, sonra geri konur)
  const bosLi = await p.evaluate(async () => {
    const L = window.PALET_FISLERI.listeler, yedek = L.palet; L.palet = [];
    const inp = document.querySelector('#pfForm input[name="palet"]'); inp.value = ''; inp.blur(); inp.focus();
    await new Promise(r => setTimeout(r, 60));
    const lis = Array.from(inp.parentElement.querySelectorAll('.pf-cb-list li')).map(li => ({ t: li.textContent, c: li.className }));
    L.palet = yedek; inp.blur();
    return lis;
  });
  ok(`[${w}] v613: palet listesi boşken "ambalaj tipi Palet olan aktif kart yok" bilgi satırı (seçilemez)`, bosLi.length === 1 && /ambalaj tipi “Palet” olan aktif kart yok/.test(bosLi[0].t) && /pf-cb-bos/.test(bosLi[0].c), JSON.stringify(bosLi));
  await bekle(200);

  // ── öneriler stok/cari'den + dara formülü (10 × 1,8 + 25 = 43)
  await yaz(p, 'palet', 'euro palet');   // tam eşleşme (TR-duyarsız) → hızlı ekle öğesi YOK
  const palLi = await liOgeleri(p, 'palet');
  ok(`[${w}] palet önerisi stok kartından (EURO PALET), tam eşleşmede hızlı ekle yok`, palLi.some(x => x.t === 'EURO PALET') && !palLi.some(x => /Hızlı ekle/.test(x.t)), JSON.stringify(palLi));
  await seceTikla(p, 'palet', 'EURO PALET');
  await yaz(p, 'kasa', 'kasa 6');
  await seceTikla(p, 'kasa', "KASA 6'LI PLASTİK");
  await p.fill('#pfForm input[name="kasa_adeti"]', '10');
  await p.dispatchEvent('#pfForm input[name="kasa_adeti"]', 'input');
  await bekle(80);
  ok(`[${w}] dara = 10 × 1,8 + 25 = 43`, (await deger(p, 'dara_kg')) === '43', await deger(p, 'dara_kg'));
  ok(`[${w}] birim dara göstergeleri (Dara 25 kg / Dara 1,8 kg/adet)`, await p.evaluate(() => document.querySelector('[data-birim="palet"]').textContent === 'Dara 25 kg' && document.querySelector('[data-birim="kasa"]').textContent === 'Dara 1,8 kg/adet'));

  // ── Palet: listede olmayan metin → "⚡ Hızlı ekle: <metin>" → ortak pencere → Kaydet → alan + dara güncellenir
  const yeniPalet = 'TEST PALET ' + w;
  await yaz(p, 'palet', yeniPalet);
  const li2 = await liOgeleri(p, 'palet');
  ok(`[${w}] listede yoksa sonda "⚡ Hızlı ekle: ${yeniPalet}" öğesi (mevcut öğe stili pf-cb-ekle)`, li2.length > 0 && li2[li2.length - 1].t === '⚡ Hızlı ekle: ' + yeniPalet && /pf-cb-ekle/.test(li2[li2.length - 1].c) && li2[li2.length - 1].g, JSON.stringify(li2));
  await seceTikla(p, 'palet', '⚡ Hızlı ekle');
  await bekle(400);
  const hk = await p.evaluate(() => {
    const ov = document.getElementById('hkModal'), d = ov.querySelector('.hk-dialog'), r = d.getBoundingClientRect();
    const ust = document.elementFromPoint(r.left + r.width / 2, r.top + Math.min(40, r.height / 2));
    const b = ov.querySelector('[data-hk-bolum="stok"]'), amb = b.querySelector('[name="ambalaj_tip_id"]');
    const kd = ov.querySelector('[data-hk-kaydet]').getBoundingClientRect();
    return { acik: !ov.hidden, ustte: !!(ust && ov.contains(ust)), ad: b.querySelector('[name="ad"]').value, tip: b.querySelector('[name="tip"]').value,
      ambKod: amb.options[amb.selectedIndex]?.getAttribute('data-kod') || '', kaydetGorunur: kd.bottom <= innerHeight && kd.top >= 0 && kd.width > 0 };
  });
  ok(`[${w}] ortak pencere açık, yüzen pencerenin ÜSTÜNDE; ad dolu, ambalaj tipi Palet, Kaydet görünür`, hk.acik && hk.ustte && hk.ad === yeniPalet && hk.ambKod === 'palet' && hk.kaydetGorunur, JSON.stringify(hk));
  await shot(p, `pf612_${w}_hizli_pencere`);
  await p.fill('#hkModal [data-hk-bolum="stok"] [name="birim_dara_kg"]', '30');
  await p.click('#hkModal [data-hk-kaydet]');
  const kapandi = await kisaBekle(p, () => document.getElementById('hkModal').hidden);
  ok(`[${w}] Kaydet → pencere kapandı`, kapandi);
  await bekle(150);
  ok(`[${w}] seçim alana döndü (palet = yeni kart) + öneri listesine eklendi`, (await deger(p, 'palet')) === yeniPalet && await p.evaluate(a => (window.PALET_FISLERI.listeler.palet || []).some(x => x.name === a && x.unit === 30), yeniPalet));
  ok(`[${w}] dara yeni birim darayla güncellendi: 10 × 1,8 + 30 = 48`, (await deger(p, 'dara_kg')) === '48', await deger(p, 'dara_kg'));
  await bekle(250);
  const odak = await p.evaluate(() => ({ ad: document.activeElement && document.activeElement.name, liste: !document.querySelector('#pfForm input[name="palet"]').parentElement.querySelector('.pf-cb-list').hidden }));
  ok(`[${w}] hızlı eklemeden sonra odak sıradaki alanda (Kasa), palet listesi kapalı`, odak.ad === 'kasa' && !odak.liste, JSON.stringify(odak));
  const kart = dbSor(db, `SELECT k.id, k.hizli, k.birim_dara_kg, t.kod FROM stok_kartlar k JOIN stok_tanimlar t ON t.id = k.ambalaj_tip_id WHERE k.ad = '${yeniPalet}'`);
  ok(`[${w}] stok kartı hızlı açıldı (hizli=1, ambalaj palet, dara 30)`, kart.length === 1 && Number(kart[0].hizli) === 1 && kart[0].kod === 'palet' && Number(kart[0].birim_dara_kg) === 30, JSON.stringify(kart));

  // ── Müşteri: hızlı cari (tip musteri)
  const yeniMus = 'TEST ALICI ' + w;
  await yaz(p, 'firma', yeniMus);
  const li3 = await liOgeleri(p, 'firma');
  ok(`[${w}] müşteri: "⚡ Hızlı ekle: ${yeniMus}"`, li3.length > 0 && li3[li3.length - 1].t === '⚡ Hızlı ekle: ' + yeniMus, JSON.stringify(li3));
  await seceTikla(p, 'firma', '⚡ Hızlı ekle');
  await bekle(400);
  ok(`[${w}] cari bölümü, tip musteri ön seçili`, await p.evaluate(a => { const b = document.querySelector('#hkModal [data-hk-bolum="cari"]'); return !b.hidden && b.querySelector('[name="unvan"]').value === a && b.querySelector('[name="tip"]').value === 'musteri'; }, yeniMus));
  await p.click('#hkModal [data-hk-kaydet]');
  ok(`[${w}] cari kaydedildi, müşteri alanına döndü`, await kisaBekle(p, a => document.getElementById('hkModal').hidden && document.querySelector('#pfForm input[name="firma"]').value === a, yeniMus));

  // ── Düzen (pencere açıkken)
  const duzen = await p.evaluate(() => {
    const lbl = n => document.querySelector(`#pfForm input[name="${n}"]`).closest('label').getBoundingClientRect();
    const b = lbl('brut_kg'), d = lbl('dara_kg'), nn = lbl('net_kg');
    const girdiler = Array.from(document.querySelectorAll('#pfForm input:not([type=hidden]):not([type=checkbox])')).filter(i => i.offsetParent);
    const fs = girdiler.map(i => parseFloat(getComputedStyle(i).fontSize));
    const kucuk = girdiler.filter(i => parseFloat(getComputedStyle(i).fontSize) < 16).map(i => i.name + ':' + getComputedStyle(i).fontSize);
    return { tasma: document.documentElement.scrollWidth - innerWidth, tekSatir: Math.abs(b.top - d.top) < 2 && Math.abs(d.top - nn.top) < 2, minFont: Math.min(...fs), kucuk };
  });
  ok(`[${w}] yatay taşma yok`, duzen.tasma <= 0, JSON.stringify(duzen));
  ok(`[${w}] Brüt / Dara / Net tek satırda`, duzen.tekSatir, JSON.stringify(duzen));
  if (w < 768) ok(`[${w}] mobil: pencere girdileri 16px`, duzen.minFont >= 16, JSON.stringify(duzen));
  const hkFont = await p.evaluate(() => { const ov = document.getElementById('hkModal'); return ov.hidden; });
  ok(`[${w}] ortak pencere kapalı (Ekle penceresine dönüldü)`, hkFont);

  // ── v613: ürün listeden seçilmek zorunda (stok kartı, tip Ürün) — listede olmayan metin istemcide reddedilir, istek gitmez
  await p.fill('#pfForm input[name="brut_kg"]', '600');
  await p.dispatchEvent('#pfForm input[name="brut_kg"]', 'input');
  await p.fill('#pfForm input[name="urun"]', 'LİSTEDE OLMAYAN ÜRÜN');
  await p.keyboard.press('Escape').catch(() => {});
  const onceU = srv.istekler.length;
  await p.evaluate(() => document.getElementById('pfSave').click());
  await kisaBekle(p, () => /kayıtlı değil/.test(document.getElementById('pfFormError').textContent));
  const uMsg = await p.evaluate(() => document.getElementById('pfFormError').textContent);
  ok(`[${w}] v613: listede olmayan ürün → "kayıtlı değil" uyarısı, kayıt isteği gitmez`, /Ürün: .*kayıtlı değil/.test(uMsg) && !srv.istekler.slice(onceU).some(i => i.post && i.post.pf_action === 'create'), uMsg);
  ok(`[${w}] v613: Ekle penceresi açık kalır`, await p.evaluate(() => !document.getElementById('pfDialog').hidden));

  // ── Kaydet → yeni kolonlara yazılır
  await p.fill('#pfForm input[name="urun"]', 'DOMATES (SALKIM)');
  await p.fill('#pfForm input[name="brut_kg"]', '600');
  await p.dispatchEvent('#pfForm input[name="brut_kg"]', 'input');
  await shot(p, `pf612_${w}_ekle`);
  const once = srv.istekler.length;
  await p.click('#pfSave');
  await kisaBekle(p, () => /kaydedildi/.test(document.getElementById('pfFormError').textContent));
  const post = srv.istekler.slice(once).find(i => i.yontem === 'POST' && i.dosya === 'palet_fisleri.php' && i.post.pf_action === 'create');
  const yid = post ? (JSON.parse(post.govde || '{}').id || 0) : 0;
  const satir = yid ? dbSor(db, `SELECT p.palet_stok_id, p.kasa_stok_id, p.palet_tipi_id, p.kasa_cinsi_id, p.dara_kg, p.net_kg, r.firma FROM loading_pallets p JOIN loading_records r ON r.id = p.loading_record_id WHERE p.id = ${Number(yid)}`) : [];
  ok(`[${w}] kayıt: palet_stok_id = hızlı kart, kasa_stok_id = Kasa, eski kolonlar NULL, dara 48 net 552, müşteri metni`, satir.length === 1 && Number(satir[0].palet_stok_id) === Number(kart[0]?.id) && Number(satir[0].kasa_stok_id) > 0 && satir[0].palet_tipi_id === null && satir[0].kasa_cinsi_id === null && Number(satir[0].dara_kg) === 48 && Number(satir[0].net_kg) === 552 && satir[0].firma === yeniMus, JSON.stringify({ post: post && post.post, satir }));
  ok(`[${w}] v613: istek urun_stok_id taşır (stok kartı id)`, !!post && Number(post.post.urun_stok_id) > 0, JSON.stringify(post && post.post));
  ok(`[${w}] tabloda yeni satır stok kartı adını gösterir`, await p.evaluate(a => document.querySelector('#pfBody tr td[data-col="palet_adi"]').textContent === a, yeniPalet));

  if (w >= 1024) {
    // ── Eski satır (ESKİ-TANIM gösterimi) Düzelt: palet/kasa adı + eski birim dara ile dara yeniden hesaplanır; kayıt eski id'lere dokunmaz
    await p.click('#pfCancel');
    await bekle(200);
    await p.dblclick('#pfBody tr[data-palet-eski="1"] td[data-col="firma"]');
    await bekle(400);
    const e0 = await p.evaluate(() => ({ palet: document.querySelector('#pfForm input[name="palet"]').value, kasa: document.querySelector('#pfForm input[name="kasa"]').value, dara: document.querySelector('#pfForm input[name="dara_kg"]').value }));
    ok(`[${w}] eski satır Düzelt: ESKİ PALET / ESKİ KASA görünür, kayıtlı dara korunur`, e0.palet === 'ESKİ PALET' && e0.kasa === 'ESKİ KASA' && e0.dara === '30', JSON.stringify(e0));
    await p.fill('#pfForm input[name="kasa_adeti"]', '6');
    await p.dispatchEvent('#pfForm input[name="kasa_adeti"]', 'input');
    await bekle(80);
    ok(`[${w}] eski satır: adet değişince dara eski birim darayla = 6 × 2 + 20 = 32`, (await deger(p, 'dara_kg')) === '32', await deger(p, 'dara_kg'));
    const once2 = srv.istekler.length;
    await p.click('#pfSave');
    await kisaBekle(p, () => document.getElementById('pfDialog').hidden);
    const kayit = srv.istekler.slice(once2).find(i => i.post && i.post.pf_action === 'save');
    const es = dbSor(db, `SELECT palet_tipi_id, kasa_cinsi_id, palet_stok_id, kasa_stok_id, dara_kg FROM loading_pallets WHERE id = ${Number(kayit && kayit.post.id || 0)}`);
    ok(`[${w}] eski satır kaydı: eski id'ler yerinde, yeni kolon boş, dara 32`, !!kayit && kayit.kod === 200 && es.length === 1 && Number(es[0].palet_tipi_id) > 0 && Number(es[0].kasa_cinsi_id) > 0 && es[0].palet_stok_id === null && es[0].kasa_stok_id === null && Number(es[0].dara_kg) === 32, JSON.stringify({ kayit: kayit && kayit.post, es }));

    // ── v706: Çoğalt'ın SEBO taslağı pencere KAPANINCA gönderilir; işaretsiz satırda istek gitmez
    const kapat = async isaret => {
      const bas = srv.istekler.length;
      await p.evaluate(v => { document.querySelector('#pfBody tr[data-palet-eski="1"]').dataset.seboTaslak = v; }, isaret);
      await p.dblclick('#pfBody tr[data-palet-eski="1"] td[data-col="firma"]');
      await bekle(200);
      const acikken = srv.istekler.slice(bas).filter(i => i.post && i.post.pf_action === 'sebo_gonder').length;
      await p.click('#pfCancel');
      await bekle(900);
      return [acikken, srv.istekler.slice(bas).filter(i => i.post && i.post.pf_action === 'sebo_gonder' && i.kod === 200).length];
    };
    const k1 = await kapat('1'), k0 = await kapat('');
    ok(`[${w}] v706: taslak kopya pencere kapanınca bir kez gönderilir, işaretsiz satır gönderilmez`, k1.join() === '0,1' && k0.join() === '0,0', JSON.stringify([k1, k0]));

    // ── v707: canlı liste — veritabanındaki değişiklik (SEBO eşleştiricisi / başka kullanıcı) sayfa yenilenmeden görünür
    const sor = async () => {
      const bas = srv.istekler.length;
      await p.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));
      for (let i = 0; i < 80 && !srv.istekler.slice(bas).some(x => x.yontem === 'GET' && x.dosya === 'palet_fisleri.php'); i++) await bekle(100);
      await bekle(250);
      return srv.istekler.slice(bas).filter(x => x.yontem === 'GET' && x.dosya === 'palet_fisleri.php').pop();
    };
    await sor();
    const sakin = await sor();
    ok(`[${w}] v707: değişiklik yokken kısa yanıt`, !!sakin && sakin.govde === '{"ok":true,"ayni":true}', sakin && sakin.govde.slice(0, 200));
    const oku = id => p.evaluate(i => { const t = document.querySelector(`#pfBody tr[data-id="${i}"]`); return t && { parti: t.querySelector('[data-col="parti_no"]').textContent, iz: t.dataset.iz, sec: t.classList.contains('pf-row-selected'), sira: Array.from(t.children).map(c => c.dataset.col).join() }; }, id);
    await p.click(`#pfBody tr[data-id="${yid}"] td[data-col="firma"]`);
    await p.evaluate(() => { document.querySelectorAll('#pfTable tr').forEach(t => t.insertBefore(t.querySelector('[data-col="parti_no"]'), t.firstChild)); });   // kullanıcı sütun taşımış gibi
    dbYaz(db, `UPDATE loading_records SET parti_no = 'CANLI-1' WHERE id = (SELECT loading_record_id FROM loading_pallets WHERE id = ${Number(yid)})`);
    await sor();
    const c1 = await oku(yid);
    ok(`[${w}] v707: değişen parti no kendiliğinden göründü, seçim ve sütun sırası korundu`, c1 && c1.parti === 'CANLI-1' && c1.sec && c1.sira.startsWith('parti_no,'), JSON.stringify(c1));
    dbYaz(db, "INSERT INTO loading_records (type, tarih, firma, parti_no, urun) SELECT type, tarih, firma, 'CANLI-YENİ', urun FROM loading_records ORDER BY id DESC LIMIT 1");
    dbYaz(db, "INSERT INTO loading_pallets (loading_record_id, kasa_adeti, brut_kg, dara_kg, net_kg, urun_cinsi, depo) SELECT MAX(id), 5, 100, 10, 90, 'X', '' FROM loading_records");
    const say0 = await p.evaluate(() => document.querySelectorAll('#pfBody tr').length);
    await sor();
    const c2 = await p.evaluate(() => { const t = document.querySelector('#pfBody tr'); return { n: document.querySelectorAll('#pfBody tr').length, parti: t.querySelector('[data-col="parti_no"]').textContent, sira: Array.from(t.children).map(c => c.dataset.col).join(), bas: Array.from(document.querySelectorAll('#pfTable thead th')).map(c => c.dataset.col).join(), sayac: document.getElementById('pfCount').textContent, id: t.dataset.id }; });
    ok(`[${w}] v707: yeni fiş en üste, taşınmış sütun sırasıyla girer; sayaç artar`, c2.n === say0 + 1 && c2.parti === 'CANLI-YENİ' && c2.sira === c2.bas && c2.sayac === String(c2.n), JSON.stringify(c2));
    // Düzelt penceresi açıkken o satıra dokunulmaz; eski izle kayıt reddedilir, pencere kapanınca güncellenir
    await p.dblclick(`#pfBody tr[data-id="${yid}"] td[data-col="firma"]`);
    const izOnce = (await oku(yid)).iz;
    dbYaz(db, `UPDATE loading_records SET parti_no = 'CANLI-2' WHERE id = (SELECT loading_record_id FROM loading_pallets WHERE id = ${Number(yid)})`);
    dbYaz(db, `DELETE FROM loading_pallets WHERE id = ${Number(c2.id)}`);
    await sor();
    await sor();
    const c3 = await oku(yid);
    ok(`[${w}] v707: Düzelt açıkken o satır değişmez (iz aynı), silinen diğer fiş listeden kalkar`, c3.parti === 'CANLI-1' && c3.iz === izOnce && (await oku(c2.id)) === null, JSON.stringify(c3));
    await p.click('#pfCancel');
    await sor();
    ok(`[${w}] v707: pencere kapanınca satır güncellenir`, (await oku(yid)).parti === 'CANLI-2');
    // Düzelt'te açık fiş listeden çıkarsa yerinde kalır; pencere kapanınca kalkar ve seçim başka fişe KAYMAZ
    const siraOku = () => p.evaluate(() => Array.from(document.querySelectorAll('#pfBody tr')).map(t => t.dataset.id).join());
    const sira0 = await siraOku();
    await p.dblclick(`#pfBody tr[data-id="${yid}"] td[data-col="firma"]`);
    dbYaz(db, `UPDATE loading_records SET durum = 'yuklendi' WHERE id = (SELECT loading_record_id FROM loading_pallets WHERE id = ${Number(yid)})`);
    await sor();
    ok(`[${w}] v707: Düzelt'te açık fiş listeden çıksa da satır yerinde durur`, (await siraOku()) === sira0, sira0 + ' → ' + (await siraOku()));
    await p.click('#pfCancel');
    await sor();
    ok(`[${w}] v707: pencere kapanınca satır kalkar, seçim başka fişe kaymaz`, (await oku(yid)) === null && await p.evaluate(() => !document.querySelector('#pfBody .pf-row-selected') && /yeniden satır seçin/.test(document.getElementById('pfStatus').textContent)));
  }
  await ctx.close();
}

(async () => {
  const db = path.join(TMP, 'pf612.sqlite');
  try {
    execFileSync('php', [path.join(__dirname, 'palet_fisleri_v612_smoke.php')], { cwd: ROOT, env: { ...process.env, STOK_E2E_DB: db, PF_E2E_KUR: '1' }, stdio: 'pipe' });
  } catch (e) { console.log('*** FAIL kurulum: ' + String(e.stdout || e.message).slice(0, 2000)); process.exit(1); }
  const srv = await sunucu(db);
  const browser = await pw.chromium.launch();
  try {
    await senaryo(browser, srv, db, { width: 1440, height: 900 }, false);
    await senaryo(browser, srv, db, { width: 390, height: 844 }, true);
  } catch (e) {
    fail++; console.log('*** FAIL istisna: ' + (e && e.stack || e));
  } finally {
    await browser.close();
    await srv.kapat();
    const phpHata = srv.istekler.filter(i => i.hata);
    ok('PHP alt süreç hatası yok', phpHata.length === 0, JSON.stringify(phpHata.map(i => i.dosya + ': ' + i.hata)));
    ok('sayfa/konsol hatası yok', hatalar.length === 0, hatalar.join('\n    '));
    fs.rmSync(TMP, { recursive: true, force: true });
  }
  console.log(`\n${n - fail} geçti, ${fail} kaldı`);
  process.exit(fail ? 1 : 0);
})();
