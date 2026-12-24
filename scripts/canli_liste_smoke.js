// =========================================================
// scripts/canli_liste_smoke.js — Canlı liste (v707): Yükleme Planları istemcisi (gerçek assets/canli-liste.js + assets/records-liste.js)
//   node scripts/canli_liste_smoke.js   → çıkış 0 = geçti (Playwright yoksa ATLANIR). Sunucu yanıtı sahtedir (satır biçimi records.php ile aynı);
//   gerçek PHP uçlu karşılığı: scripts/palet_fisleri_v612_smoke.js "v707" bloğu · sunucu ucu: scripts/canli_liste_smoke.php.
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
const ok = (ad, k, ip) => { n++; if (!k) fail++; console.log(ad.padEnd(100) + (k ? 'OK' : '*** FAIL' + (ip !== undefined ? '\n    → ' + ip : ''))); };
const KOL = ['belge_no', 'parti_no', 'firma', 'palet', 'adet', 'brut', 'dara', 'net'];
let veri = [['s1', '10', 'P1', 'ABC', 2, 100, 2000, 200, 1800], ['s2', '11', 'P2', 'DEF', 1, 50, 1000, 100, 900], ['r7', '', 'P3', 'GHİ', 1, 10, 200, 20, 180]];
let kod = 200, istek = 0, detay = 0, detayBekle = 0, depo = false;
const satir = v => `<tr class="rec-main-row" data-record-id="${v[0]}" data-tur="S"><td class="rec-exp-td" data-col="_detay"><button type="button" class="rec-exp-btn" aria-expanded="false">▸</button></td>`
  + KOL.map((k, i) => `<td class="pf-cell" data-col="${k}" data-value="${v[i + 1]}">${k === 'belge_no' && v[1] ? `<a class="rec-ac" href="x.php">${v[1]}</a>` : v[i + 1]}</td>`).join('') + '</tr>';
const govde = () => veri.map(satir).join('');
const iz = () => 'iz' + Buffer.from(govde()).toString('base64').length + '-' + veri.map(v => v.join()).join('|').length + veri.map(v => v[2]).join('');
const sayfa = () => `<!doctype html><meta charset="utf-8"><link rel="stylesheet" href="/assets/style.css"><link rel="stylesheet" href="/assets/palet-fisleri.css">
<section class="pf-page" id="recPage" data-canli-iz="${iz()}"><div class="pf-bottom"><strong data-sum="plan"></strong><strong data-sum="net"></strong></div>
<div>T.Kayıt: <strong id="recCount"></strong><span id="recAlt"></span><span id="recFiltreler" hidden></span><span id="recStatus"></span></div>
<div class="pf-table-wrap" id="recWrap" tabindex="0"><table class="pf-table" id="recTable"><thead><tr id="recHead"><th data-col="_detay">▾</th>${KOL.map(k => `<th data-col="${k}">${k}</th>`).join('')}</tr></thead><tbody id="recBody">${govde()}</tbody></table><div id="recEmpty" hidden></div></div></section>
<script>window.RECORDS_LISTE={};</script><script src="/assets/canli-liste.js"></script><script src="/assets/records-liste.js"></script>`;

(async () => {
  const srv = http.createServer((rq, rs) => {
    const u = new URL(rq.url, 'http://x');
    if (u.pathname.startsWith('/assets/')) { const f = path.join(ROOT, u.pathname); if (!fs.existsSync(f)) { rs.writeHead(404); return rs.end(); } rs.writeHead(200, { 'Content-Type': f.endsWith('.css') ? 'text/css' : 'application/javascript' }); return rs.end(fs.readFileSync(f)); }
    if (u.searchParams.has('detay')) { const no = ++detay; return setTimeout(() => { rs.writeHead(200, { 'Content-Type': 'application/json' }); rs.end(JSON.stringify({ ok: true, html: 'ALT ' + u.searchParams.get('detay') + ' #' + no })); }, detayBekle); }
    if (u.searchParams.has('canli')) { istek++; rs.writeHead(kod, { 'Content-Type': 'application/json' }); return rs.end(JSON.stringify(kod !== 200 ? { ok: false } : depo ? { ok: true, depo_degisti: true } : u.searchParams.get('canli') === iz() ? { ok: true, ayni: true } : { ok: true, iz: iz(), alt: ' / 300', html: govde() })); }
    rs.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' }); rs.end(sayfa());
  });
  await new Promise(r => srv.listen(0, '127.0.0.1', r));
  const b = await pw.chromium.launch(), p = await b.newPage({ viewport: { width: 1280, height: 800 } }), hatalar = [];
  p.on('pageerror', e => hatalar.push(String(e)));
  const sor = async () => { const i = istek; await p.evaluate(() => document.dispatchEvent(new Event('visibilitychange'))); for (let k = 0; k < 40 && istek === i; k++) await p.waitForTimeout(25); await p.waitForTimeout(200); };
  const durum = () => p.evaluate(() => ({ sira: Array.from(document.querySelectorAll('#recBody > tr')).map(t => t.dataset.recordId || 'alt').join(), net: document.querySelector('[data-sum="net"]').textContent, top: document.getElementById('recAlt').textContent,
    sec: document.querySelector('.pf-row-selected')?.dataset.recordId, seciliHucre: document.querySelector('.pf-cell-selected')?.dataset.col, alt: document.querySelector('.rec-detail-row')?.textContent || '', altGizli: document.querySelector('.rec-detail-row')?.hidden ?? null }));
  try {
    await p.goto('http://127.0.0.1:' + srv.address().port + '/records.php');
    await p.evaluate(() => { document.querySelector('#recBody tr[data-record-id="s2"]').dataset.isaret = 'aynı öğe'; });
    await p.click('tr[data-record-id="s2"] td[data-col="firma"]');
    await p.click('tr[data-record-id="s2"] .rec-exp-btn');
    await p.waitForTimeout(200);
    await sor();
    let d = await durum();
    ok('değişiklik yokken hiçbir şey oynamaz; açık alt liste durur', d.sira === 's1,s2,alt,r7' && d.sec === 's2' && detay === 1, JSON.stringify(d));

    veri = [['s3', '12', 'P4', 'YENİ', 1, 5, 100, 10, 90], ...veri];
    await sor(); d = await durum();
    ok('yeni araç yüklemesi en üste girer; açık alt liste kendi satırının altında, seçim yerinde', d.sira === 's3,s1,s2,alt,r7' && d.sec === 's2' && d.seciliHucre === 'firma' && d.net === '2.970' && d.top === ' / 300' && detay === 1, JSON.stringify(d));

    veri = veri.map(v => v[0] === 's2' ? ['s2', '11', 'P2', 'DEF', 2, 100, 2000, 200, 1800] : v);
    await sor(); await p.waitForTimeout(200); d = await durum();
    ok('değişen satırın hücreleri ve toplam güncellenir, açık alt liste yeniden istenir', d.sira === 's3,s1,s2,alt,r7' && d.net === '3.870' && detay === 2 && d.alt === 'ALT s2 #2' && !d.altGizli, JSON.stringify(d));

    veri = [veri[2], veri[0], veri[1]];   // s2 öne geçti, r7 silindi
    await sor(); d = await durum();
    ok('sıra değişince satır alt listesiyle taşınır, silinen satır kalkar', d.sira === 's2,alt,s3,s1' && d.sec === 's2', JSON.stringify(d));
    ok('satır öğesi yeniden yaratılmadı', await p.evaluate(() => { const t = document.querySelector('tr[data-record-id="s2"]'); return t.classList.contains('rec-row-expanded') && t.classList.contains('pf-row-selected'); }));

    veri = veri.filter(v => v[0] !== 's2');
    await sor(); d = await durum();
    ok('seçili satır silinince alt listesi de kalkar, seçim BAŞKA satıra kaymaz', d.sira === 's3,s1' && !d.sec, JSON.stringify(d));

    detayBekle = 600;
    await p.click('tr[data-record-id="s1"] .rec-exp-btn');
    veri = veri.map(v => v[0] === 's1' ? ['s1', '10', 'P1-B', ...v.slice(3)] : v);
    await sor(); await p.waitForTimeout(1500); d = await durum();
    ok('alt liste istenirken satır değişirse yeni yanıt yazılır, boş kalmaz', d.alt === 'ALT s1 #' + detay && detay === 4, JSON.stringify([d, detay]));
    depo = true;
    await sor(); const i0 = istek; await sor();
    ok('depo başka sekmede değiştiyse liste durur ve söylenir', istek === i0 && /Depo başka/.test(await p.evaluate(() => document.getElementById('recStatus').textContent)));
    depo = false; await p.reload();

    kod = 403; veri = [];
    await sor(); d = await durum();
    ok('sunucu reddederse liste olduğu gibi kalır', d.sira === 's3,s1', JSON.stringify(d));
    ok('sayfa hatası yok', hatalar.length === 0, hatalar.join('\n'));
  } catch (e) { fail++; console.log('*** FAIL istisna: ' + (e && e.stack || e)); }
  await b.close(); srv.close();
  console.log(`\n${n - fail} geçti, ${fail} kaldı`);
  process.exit(fail ? 1 : 0);
})();
