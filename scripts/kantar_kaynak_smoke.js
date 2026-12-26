// =========================================================
// scripts/kantar_kaynak_smoke.js — Mal Kabul formu (v612 veri kaynakları + "⚡ Hızlı ekle") TARAYICI uçtan uca testi
//   NODE_PATH=/opt/node-tools/node_modules node scripts/kantar_kaynak_smoke.js   → çıkış 0 = geçti (Playwright yoksa ATLANIR)
//   KK_SHOT=<klasör> → ekran görüntüleri (repoya konmaz)
// Sahte yanıt YOK: küçük köprü sunucu her isteği scripts/_kantar_istek.php alt süreciyle GERÇEK kantar.php / api_hizli_kart.php'de
// çalıştırır (dosya SQLite, scripts/kantar_kaynak_e2e_setup.php örnek verisi). Canlı DB'ye dokunulmaz.
// 1440 ve 390 (dokunmatik): pencere açılır → öneri listesi yeni kaynaklardan → listede olmayan metinde "⚡ Hızlı ekle: …" (son öğe) →
// ortak pencere Mal Kabul penceresinin ÜSTÜNDE → kayıt → seçim alana döner; kasa satırında hızlı eklenen kartın birim darası satıra gelir,
// dara toplamı güncellenir; mevcut kasa kartı seçilince 1,8 kg; Esc yalnız hızlı pencereyi kapatır; yatay taşma yok; <768'de girdiler 16px.
// =========================================================
'use strict';
const http = require('http'), fs = require('fs'), os = require('os'), path = require('path');
const { execFile, execFileSync } = require('child_process');
let pw;
try { pw = require(process.env.PW_PATH || 'playwright'); }
catch (e) {
  try { pw = require('/opt/node-tools/node_modules/playwright'); }
  catch (e2) { console.log('Playwright bulunamadi — test ATLANDI (hata degil).'); process.exit(0); }
}
const ROOT = path.resolve(__dirname, '..');
const TMP = fs.mkdtempSync(path.join(os.tmpdir(), 'kantar_kaynak_'));
const DB = path.join(TMP, 'kk.sqlite');
const SHOT = process.env.KK_SHOT || '';
const MIME = { '.css': 'text/css; charset=utf-8', '.js': 'application/javascript; charset=utf-8', '.svg': 'image/svg+xml', '.png': 'image/png', '.json': 'application/json' };
let fail = 0, n = 0;
const ok = (ad, k, ip) => { n++; if (!k) fail++; console.log(ad.padEnd(100) + (k ? 'OK' : '*** FAIL' + (ip !== undefined ? '\n    → ' + ip : ''))); };
const bekle = ms => new Promise(r => setTimeout(r, ms));
const hatalar = [];
const say = sql => parseInt(execFileSync('php', [path.join(__dirname, 'kantar_kaynak_e2e_setup.php'), DB, 'say', sql], { cwd: ROOT }).toString(), 10);

function phpIstek(spec) {
  return new Promise(res => {
    execFile('php', [path.join(__dirname, '_kantar_istek.php')], { cwd: ROOT, maxBuffer: 64 * 1024 * 1024, env: { ...process.env, STOK_T_SPEC: Buffer.from(JSON.stringify(spec)).toString('base64') } }, (err, out) => {
      const s = String(out || ''), p = s.lastIndexOf('\n@@STOK@@');
      if (p < 0) return res({ kod: 500, govde: s, basliklar: [], hata: 'alt süreç çıktısı çözülemedi' + (err ? ': ' + err.message : '') });
      try { const r = JSON.parse(s.slice(p + 9)); r.govde = s.slice(0, p) + r.govde; res(r); } catch (e) { res({ kod: 500, govde: s, basliklar: [], hata: 'JSON bozuk' }); }
    });
  });
}
const kokYol = h => h.replace(/(href|src|action)="(?:\.\.?\/)+((?:assets\/|kantar|api_hizli_kart|manifest\.json|index\.php)[^"]*)"/g, '$1="/$2"');
function sunucu() {
  let kuyruk = Promise.resolve();
  const srv = http.createServer((rq, rs) => {
    const u = new URL(rq.url, 'http://x'), ad = u.pathname.replace(/^\/+/, '');
    if (/^(assets\/|manifest\.json$)/.test(ad) && !ad.includes('..')) {
      const f = path.join(ROOT, ad);
      if (fs.existsSync(f) && fs.statSync(f).isFile()) { rs.writeHead(200, { 'Content-Type': MIME[path.extname(f)] || 'application/octet-stream', 'Cache-Control': 'no-store' }); return fs.createReadStream(f).pipe(rs); }
      rs.writeHead(404); return rs.end();
    }
    if (!/^(kantar(_create|_edit)?|api_hizli_kart)\.php$/.test(ad)) { rs.writeHead(404, { 'Content-Type': 'text/plain' }); return rs.end('yok: ' + ad); }
    const parca = [];
    rq.on('data', c => parca.push(c));
    rq.on('end', () => {
      const get = {}; for (const [k, v] of u.searchParams) get[k] = v;
      let post = {};
      const tip = String(rq.headers['content-type'] || ''), govde = Buffer.concat(parca).toString('utf8');
      if (rq.method === 'POST') {
        if (/application\/json/i.test(tip)) { try { post = JSON.parse(govde || '{}'); } catch (e) { post = {}; } }
        else for (const [k, v] of new URLSearchParams(govde)) post[k] = v;
      }
      const server = { REQUEST_METHOD: rq.method };
      if (rq.headers['x-requested-with']) server.HTTP_X_REQUESTED_WITH = rq.headers['x-requested-with'];
      if (rq.headers.accept) server.HTTP_ACCEPT = rq.headers.accept;
      const spec = { dosya: ad, get, post, server, admin: true, sid: 'kkE2E' + process.pid, db: DB, perms: ['kantar.read', 'kantar.create', 'kantar.edit'] };
      kuyruk = kuyruk.then(() => phpIstek(spec)).then(r => {
        const bas = { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store' };
        for (const h of r.basliklar || []) { const i = h.indexOf(':'); if (i > 0 && !/^(set-cookie|cache-control)$/i.test(h.slice(0, i).trim())) bas[h.slice(0, i).trim()] = h.slice(i + 1).trim(); }
        let g = r.govde;
        if (/html/i.test(bas['Content-Type'])) g = kokYol(g);
        if (r.hata) { rs.writeHead(500, { 'Content-Type': 'text/plain; charset=utf-8' }); return rs.end('PHP HATA: ' + r.hata + '\n' + g.slice(0, 3000)); }
        rs.writeHead(r.kod || 200, bas); rs.end(g);
      });
    });
  });
  return new Promise(r => srv.listen(0, '127.0.0.1', () => r({ url: 'http://127.0.0.1:' + srv.address().port, kapat: () => new Promise(k => srv.close(() => k())) })));
}

const listeMetinleri = (p, sec) => p.evaluate(s => {
  const inp = document.querySelector(s), cb = inp && inp.closest('.mk-cb'), ul = cb && cb.querySelector('.mk-cb-list');
  return ul && !ul.hidden ? Array.from(ul.querySelectorAll('li')).map(li => li.textContent) : null;
}, sec);
const hkAcik = p => p.evaluate(() => { const m = document.getElementById('hkModal'); return !!(m && !m.hidden); });
const kisaBekle = async (p, fn, arg, ms) => { try { await p.waitForFunction(fn, arg, { timeout: ms || 6000 }); return true; } catch (e) { return false; } };
const shot = async (p, ad) => { if (SHOT) { fs.mkdirSync(SHOT, { recursive: true }); await p.screenshot({ path: path.join(SHOT, ad + '.png') }); } };
// Hızlı pencere Mal Kabul penceresinin ÜSTÜNDE ve Kaydet gerçekten tıklanabilir mi (elementFromPoint)
const ustte = p => p.evaluate(() => {
  const m = document.getElementById('hkModal'), b = m.querySelector('[data-hk-kaydet]'), r = b.getBoundingClientRect();
  const e = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2);
  return { tiklanir: !!e && (e === b || b.contains(e)), ekranda: r.top >= 0 && r.bottom <= innerHeight + 0.5 && r.left >= 0 && r.right <= innerWidth + 0.5,
    z: getComputedStyle(m).zIndex, mkz: getComputedStyle(document.getElementById('mkWin')).zIndex };
});
const tasma = p => p.evaluate(() => document.documentElement.scrollWidth - innerWidth);

// v727: formdaki parseNum() ile sunucudaki kantar_num() aynı sonucu verir
function sayiEsligi() {
  const kaynak = fs.readFileSync(path.join(ROOT, '_kantar_form.php'), 'utf8'), a = kaynak.indexOf('function parseNum(s)'), b = kaynak.indexOf('\n}\n', a);
  const parseNum = new Function(kaynak.slice(a, b + 3) + 'return parseNum;')();
  const g = ['13960.5', '13960,5', '13.960,5', '13.960', '1.234.567', '13960', '0.480', '0.48', '0,48', '.480', '00.480', '1.8', '1.250', '1,250', '1.2345', '-1.250', '+1.250', '1,2,3', '1.', '1.000.5', '12 kg', 'abc', '', ' 13 960.5 ', '13\u00a0960,5', null, 5, 1.125, 13960.125];
  const php = JSON.parse(execFileSync('php', ['-r', 'require $argv[1]; echo json_encode(array_map("kantar_num", json_decode($argv[2], true)), JSON_PRESERVE_ZERO_FRACTION);', path.join(ROOT, 'config/kantar_kaynak.php'), JSON.stringify(g)], { cwd: ROOT }).toString());
  const fark = g.map((v, i) => [v, parseNum(v), php[i]]).filter(x => x[1] !== x[2]);
  ok('form parseNum() === sunucu kantar_num() (' + g.length + ' yazım)', !fark.length, JSON.stringify(fark));
  ok('kayıttan gelen 1.125 binlik sanılmaz; "0.480" = 0,48', parseNum(1.125) === 1.125 && parseNum('0.480') === 0.48 && parseNum('13.960') === 13960);
}

async function senaryo(browser, srv, vp, etiket, dokunmatik, sira) {
  const ctx = await browser.newContext({ viewport: vp, locale: 'tr-TR', serviceWorkers: 'block', deviceScaleFactor: 1, hasTouch: !!dokunmatik, isMobile: !!dokunmatik });
  const p = await ctx.newPage();
  p.on('pageerror', e => hatalar.push('[' + etiket + '] pageerror: ' + e.message));
  p.on('console', m => { if (m.type() === 'error' && !/^Failed to load resource/.test(m.text())) hatalar.push('[' + etiket + '] console: ' + m.text()); });
  p.on('response', r => { if (r.status() >= 500) hatalar.push('[' + etiket + '] HTTP ' + r.status() + ' ' + r.url()); });
  await p.goto(srv.url + '/kantar.php?yeni=1', { waitUntil: 'load' });
  ok(`[${etiket}] Mal Kabul penceresi açılır`, await kisaBekle(p, () => { const w = document.getElementById('mkWin'); return w && !w.hidden && w.getBoundingClientRect().height > 100; }));
  await bekle(400);

  // 1) Öneri listesi yeni kaynaklardan (cari)
  const FIRMA = '#kantarForm input[name="firma_adi"]';
  await p.click(FIRMA);
  await p.fill(FIRMA, 'örnek');
  await bekle(80);
  let l = await listeMetinleri(p, FIRMA);
  ok(`[${etiket}] firma öneri listesi cari kartlarından (Örnek Tarım Ltd.), eski Tanımlar adı yok`, !!l && l.includes('Örnek Tarım Ltd.') && !l.some(t => /ESKİ TANIM/.test(t)), JSON.stringify(l));
  const yeniFirma = ('HIZLI FİRMA ' + etiket).toLocaleUpperCase('tr-TR');
  await p.fill(FIRMA, yeniFirma);
  await bekle(80);
  l = await listeMetinleri(p, FIRMA);
  ok(`[${etiket}] listede olmayan metin: son öğe "⚡ Hızlı ekle: ${yeniFirma}" (+ ekle öğesinden sonra)`, !!l && l[l.length - 1] === '⚡ Hızlı ekle: ' + yeniFirma && l.some(t => /^\+ “/.test(t)), JSON.stringify(l));
  await shot(p, etiket + '_1_liste');
  await p.locator('#kantarForm .mk-cb-list li.mk-cb-hizli').first().click();
  ok(`[${etiket}] hızlı cari penceresi açılır, unvan dolu`, await kisaBekle(p, () => { const m = document.getElementById('hkModal'); return m && !m.hidden && m.querySelector('[data-hk-bolum="cari"]:not([hidden])'); }, null, 3000)
    && await p.inputValue('#hkModal [name="unvan"]') === yeniFirma);
  await bekle(400);
  const u1 = await ustte(p);
  ok(`[${etiket}] hızlı pencere Mal Kabul penceresinin üstünde; Kaydet ekranda ve tıklanabilir`, u1.tiklanir && u1.ekranda && Number(u1.z) > Number(u1.mkz), JSON.stringify(u1));
  if (vp.width < 768) {
    const fs16 = await p.evaluate(() => Array.from(document.querySelectorAll('#hkModal [data-hk-bolum="cari"] input:not([type=hidden]), #hkModal [data-hk-bolum="cari"] select')).every(e => parseFloat(getComputedStyle(e).fontSize) >= 16));
    ok(`[${etiket}] hızlı pencerede girdiler 16px`, fs16);
  }
  await shot(p, etiket + '_2_hizli_cari');
  // Esc yalnız hızlı pencereyi kapatır (Mal Kabul penceresi açık kalır); yeniden açıp kaydet
  await p.keyboard.press('Escape'); await bekle(150);
  ok(`[${etiket}] Esc: hızlı pencere kapanır, Mal Kabul penceresi AÇIK kalır`, !(await hkAcik(p)) && await p.evaluate(() => !document.getElementById('mkWin').hidden));
  await p.click(FIRMA); await p.fill(FIRMA, yeniFirma); await bekle(80);
  await p.locator('#kantarForm .mk-cb-list li.mk-cb-hizli').first().click();
  await kisaBekle(p, () => !document.getElementById('hkModal').hidden, null, 3000); await bekle(300);
  await p.selectOption('#hkModal [data-hk-bolum="cari"] select[name="tip"]', 'tedarikci');
  await p.click('#hkModal [data-hk-kaydet]');
  const kapandi = await kisaBekle(p, () => document.getElementById('hkModal').hidden, null, 15000);
  ok(`[${etiket}] cari kaydedildi → pencere kapandı, seçim Firma alanına döndü`, kapandi && await p.inputValue(FIRMA) === yeniFirma, await p.inputValue(FIRMA));
  ok(`[${etiket}] DB: cari kartı hızlı (hizli=1) açıldı`, say(`SELECT COUNT(*) FROM cari_kartlar WHERE unvan = '${yeniFirma}' AND hizli = 1`) === 1);
  await bekle(250);
  ok(`[${etiket}] seçim sonrası liste kendiliğinden açılmaz`, (await listeMetinleri(p, FIRMA)) === null);

  // 2) Kasa satırı: mevcut kart → 1,8 kg; hızlı eklenen ambalaj kartı → girilen dara satıra gelir
  const KASA = '#kasaRowList .kp-row:first-child .kp-cinsi', DARA = '#kasaRowList .kp-row:first-child .kp-dara', ADET = '#kasaRowList .kp-row:first-child .kp-sayisi';
  await p.click(KASA); await p.fill(KASA, 'kasa 6'); await bekle(80);
  l = await listeMetinleri(p, KASA);
  ok(`[${etiket}] kasa listesi ambalaj tipi kasa olan stok kartından`, !!l && l.includes("KASA 6'LI PLASTİK") && !l.some(t => /ESKİ TANIM/.test(t)), JSON.stringify(l));
  await p.locator('#kasaRowList .kp-row:first-child .mk-cb-list li', { hasText: "KASA 6'LI PLASTİK" }).first().click();
  await p.fill(ADET, '10'); await p.dispatchEvent(ADET, 'input'); await bekle(80);
  ok(`[${etiket}] mevcut kasa kartı: birim dara 1,8 → satır 18 kg`, await p.inputValue(DARA) === '1,8' && /^18 kg$/.test(await p.textContent('#kasaDaraTotal')), (await p.inputValue(DARA)) + ' / ' + (await p.textContent('#kasaDaraTotal')));
  const yeniKasa = ('HIZLI KASA ' + etiket).toLocaleUpperCase('tr-TR');
  await p.click(KASA); await p.fill(KASA, yeniKasa); await bekle(80);
  l = await listeMetinleri(p, KASA);
  ok(`[${etiket}] kasa: "⚡ Hızlı ekle: ${yeniKasa}" son öğe`, !!l && l[l.length - 1] === '⚡ Hızlı ekle: ' + yeniKasa, JSON.stringify(l));
  await p.locator('#kasaRowList .kp-row:first-child .mk-cb-list li.mk-cb-hizli').click();
  await kisaBekle(p, () => { const m = document.getElementById('hkModal'); return m && !m.hidden && m.querySelector('[data-hk-bolum="stok"]:not([hidden])'); }, null, 3000); await bekle(400);
  const st = await p.evaluate(() => { const b = document.querySelector('#hkModal [data-hk-bolum="stok"]'), a = b.querySelector('[name=ambalaj_tip_id]'); return { ad: b.querySelector('[name=ad]').value, tip: b.querySelector('[name=tip]').value, birim: b.querySelector('[name=ana_birim]').value, amb: a.options[a.selectedIndex] ? a.options[a.selectedIndex].getAttribute('data-kod') : '' }; });
  ok(`[${etiket}] hızlı stok penceresi: ad dolu, tip Malzeme, birim adet, ambalaj tipi Kasa seçili`, st.ad === yeniKasa && st.tip === 'malzeme' && st.birim === 'adet' && st.amb === 'kasa', JSON.stringify(st));
  await p.fill('#hkModal [data-hk-bolum="stok"] [name="birim_dara_kg"]', '2,5');
  await p.click('#hkModal [data-hk-kaydet]');
  const k2 = await kisaBekle(p, () => document.getElementById('hkModal').hidden, null, 15000);
  await bekle(150);
  ok(`[${etiket}] stok kartı kaydedildi → cins alana döndü, birim dara 2,5 uygulandı, toplam 10 × 2,5 = 25 kg`, k2 && await p.inputValue(KASA) === yeniKasa && await p.inputValue(DARA) === '2,5' && /^25 kg$/.test(await p.textContent('#kasaDaraTotal')),
    [await p.inputValue(KASA), await p.inputValue(DARA), await p.textContent('#kasaDaraTotal')].join(' | '));
  ok(`[${etiket}] DB: ambalaj (kasa) stok kartı, dara 2,5`, say(`SELECT COUNT(*) FROM stok_kartlar WHERE ad = '${yeniKasa}' AND hizli = 1 AND birim_dara_kg = 2.5 AND ambalaj_tip_id = (SELECT id FROM stok_tanimlar WHERE tur = 'ambalaj_tip' AND kod = 'kasa')`) === 1);
  // aynı pencerede yeni satır: hızlı eklenen cins artık listede (dara ile)
  await p.click('#addKasaRowBtn'); await bekle(60);
  const K2 = '#kasaRowList .kp-row:last-child .kp-cinsi';
  await p.click(K2); await p.fill(K2, 'hızlı kasa ' + etiket.toLocaleLowerCase('tr-TR')); await bekle(80);
  l = await listeMetinleri(p, K2);
  ok(`[${etiket}] hızlı eklenen cins sonraki satırın listesinde`, !!l && l.includes(yeniKasa) && !l.some(t => /^⚡/.test(t)), JSON.stringify(l));
  await p.keyboard.press('Escape'); await bekle(100);
  ok(`[${etiket}] açık listede Esc yalnız listeyi kapatır (Mal Kabul penceresi açık kalır)`, (await listeMetinleri(p, K2)) === null && await p.evaluate(() => !document.getElementById('mkWin').hidden));

  // 2b) v727: noktalı ondalık — ekrandaki net ile sunucunun okuduğu aynı
  await p.fill('#tartim1', '13960.5'); await p.fill('#tartim2', '4960.25'); await bekle(80);
  ok(`[${etiket}] 13960.5 − 4960.25: canlı hesap brütü 9.000,25 kg`, (await p.textContent('#knhBrut')).trim() === '9.000,25 kg', await p.textContent('#knhBrut'));
  await p.fill('#tartim1', ''); await p.fill('#tartim2', '');

  // 2c) v730: brüt kasaya / palete göre — seçince satırlar ve toplam hemen değişir; seçilen sayı yoksa altta söylenir
  await p.fill('#tartim1', '4000'); await p.fill('#tartim2', '0');
  await p.click('#grupToggleBtn'); await p.click('#addGrupBtn'); await bekle(80);
  const G = n => '#grupFormList .grup-form-row:nth-child(' + n + ') ';
  const brutler = () => p.evaluate(() => Array.from(document.querySelectorAll('#grupFormList .gc-brut')).map(e => e.textContent.trim()).join(' | '));
  const not = () => p.evaluate(() => { const e = document.getElementById('grupSecimNot'); return e.hidden ? '' : e.textContent; });
  for (const [n, kasa] of [[1, '300'], [2, '100']]) { await p.fill(G(n) + '.grup-kasa', kasa); await p.fill(G(n) + '.grup-palet', '2'); }
  await bekle(80);
  ok(`[${etiket}] yeni fiş kasaya göre: 300/100 kasa → 3.000 | 1.000`, (await brutler()) === '3.000 kg | 1.000 kg' && await p.isChecked('input[name="grup_dagitim"][value="kasa"]') && (await not()) === '', await brutler());
  await p.locator('.grup-secim-opt', { hasText: 'Palete göre' }).click(); await bekle(80);
  ok(`[${etiket}] "Palete göre" seçilince: 2/2 palet → 2.000 | 2.000`, (await brutler()) === '2.000 kg | 2.000 kg' && await p.isChecked('input[name="grup_dagitim"][value="palet"]'), await brutler());
  await p.locator('.grup-secim').scrollIntoViewIfNeeded(); await shot(p, etiket + '_4_dagitim');
  await p.fill(G(2) + '.grup-palet', '0'); await bekle(80);
  ok(`[${etiket}] paleti 0 olan gruba brüt düşmediği söylenir`, (await brutler()) === '4.000 kg | 0 kg' && /^Palet sayısı 0 olan gruba brüt düşmez \(2\. grup\)\.$/.test(await not()), (await brutler()) + ' / ' + await not());
  await p.fill(G(1) + '.grup-palet', ''); await bekle(80);
  ok(`[${etiket}] hiç palet yoksa kasaya göre dağıtılır ve söylenir`, (await brutler()) === '3.000 kg | 1.000 kg' && (await not()) === 'Palet sayısı girilmediği için brüt kasaya göre dağıtılıyor.', (await brutler()) + ' / ' + await not());
  const sec = await p.evaluate(() => Array.from(document.querySelectorAll('.grup-secim-opt')).map(e => { const r = e.getBoundingClientRect(); return { h: r.height, sag: r.right }; }));
  ok(`[${etiket}] seçenekler dokunmaya uygun (≥40px) ve ekrana sığar`, sec.length === 2 && sec.every(r => r.h >= 39.5 && r.sag <= vp.width), JSON.stringify(sec));

  // 3) Düzen: yatay taşma yok; mobilde form girdileri 16px
  ok(`[${etiket}] yatay taşma yok (Mal Kabul penceresi açıkken)`, (await tasma(p)) <= 0 && await p.evaluate(() => !document.getElementById('mkWin').hidden), String(await tasma(p)));
  if (vp.width < 768) {
    const fz = await p.evaluate(() => { const g = Array.from(document.querySelectorAll('#kantarForm input:not([type=hidden]):not([type=file]), #kantarForm select, #kantarForm textarea')).filter(e => e.offsetParent && !e.disabled);
      return { say: g.length, kucuk: g.filter(e => parseFloat(getComputedStyle(e).fontSize) < 16).map(e => e.name || e.className) }; });
    ok(`[${etiket}] Mal Kabul form girdileri 16px (iOS yakınlaştırma yok)`, fz.say >= 10 && fz.kucuk.length === 0, JSON.stringify(fz));
  }
  await shot(p, etiket + '_3_son');
  await ctx.close();
}

(async () => {
  sayiEsligi();
  execFileSync('php', [path.join(__dirname, 'kantar_kaynak_e2e_setup.php'), DB], { cwd: ROOT, stdio: 'pipe' });
  const srv = await sunucu();
  const browser = await pw.chromium.launch();
  try {
    await senaryo(browser, srv, { width: 1440, height: 900 }, 'pc', false);
    await senaryo(browser, srv, { width: 390, height: 844 }, 'mobil', true);
  } catch (e) {
    fail++; console.log('*** HATA: ' + (e && e.stack || e));
  } finally {
    await browser.close(); await srv.kapat();
    try { fs.rmSync(TMP, { recursive: true, force: true }); } catch (e) { /* yok */ }
  }
  ok('sayfa hatası / 5xx yok', hatalar.length === 0, hatalar.join('\n    '));
  console.log(`\n${n - fail} / ${n} geçti`);
  process.exit(fail ? 1 : 0);
})();
