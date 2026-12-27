// =========================================================
// scripts/fatura_hiz_smoke.js — Alış / Satış Faturaları listesinin açılış hızı (gerçek tarayıcı, ~760 uydurma fatura)
//   node scripts/fatura_hiz_smoke.js   → çıkış 0 = geçti (Playwright yoksa ATLANIR). Ölçüler CI günlüğünde "HIZ" satırlarındadır.
//   Sunucu süresi ayrı yazılır (test sunucusu her istekte PHP başlatır); tarayıcı süresi = yanıt bitişinden sayfa hazır olana kadar, 4 kat yavaş işlemciyle.
// =========================================================
'use strict';
const { execFileSync } = require('child_process');
const fs = require('fs'), os = require('os'), path = require('path');
let pw;
try { pw = require(process.env.PW_PATH || 'playwright'); }
catch (e) {
  try { pw = require('/opt/node22/lib/node_modules/playwright'); }
  catch (e2) { console.log('Playwright bulunamadi — test ATLANDI (hata degil).'); process.exit(0); }
}
const ROOT = path.resolve(__dirname, '..');
const { baslat } = require('./_fatura_e2e_sunucu.js');
const TMP = fs.mkdtempSync(path.join(os.tmpdir(), 'fatura_hiz_'));
let fail = 0, n = 0;
const ok = (ad, k, ip) => { n++; if (!k) fail++; console.log(ad.padEnd(100) + (k ? 'OK' : '*** FAIL' + (ip !== undefined ? '\n    → ' + ip : ''))); };
const orta = l => l.slice().sort((a, b) => a - b)[Math.floor(l.length / 2)];

(async () => {
  let browser;
  try {
    try { browser = await pw.chromium.launch(); }
    catch (e) { console.log('Chromium açılamadı — test ATLANDI (hata degil). ' + e.message.split('\n')[0]); process.exit(0); }
    for (const [sinif, sayfa] of [['alis', 'alis_faturalari.php'], ['satis', 'satis_faturalari.php']]) {
      const db = path.join(TMP, sinif + '.sqlite');
      execFileSync('php', [path.join(__dirname, 'fatura_ui_e2e_setup.php'), db, 'ornek', 'ayna', ...(sinif === 'satis' ? ['satis'] : [])], { cwd: ROOT, stdio: 'pipe' });
      execFileSync('php', [path.join(__dirname, '_fatura_cogalt.php'), db, sinif], { cwd: ROOT, stdio: 'pipe' });
      const srv = await baslat({ db, sid: 'faturaHiz' + sinif });
      const ctx = await browser.newContext({ viewport: { width: 1366, height: 768 }, locale: 'tr-TR', serviceWorkers: 'block' });
      const p = await ctx.newPage(), cdp = await ctx.newCDPSession(p);
      await cdp.send('Performance.enable'); await cdp.send('Emulation.setCPUThrottlingRate', { rate: 4 });
      const olcu = { ilk: [], hazir: [], yerlesim: [], stil: [], gecis: [] };
      let bilgi = {};
      for (let i = 0; i < 5; i++) {
        await p.goto('about:blank');
        await p.goto(srv.url + '/' + sayfa, { waitUntil: 'load' });
        await p.evaluate(() => new Promise(r => requestAnimationFrame(() => setTimeout(r, 0))));
        const t = await p.evaluate(() => { const e = performance.getEntriesByType('navigation')[0]; const f = performance.getEntriesByName('first-contentful-paint')[0]; return { ilk: f ? f.startTime - e.responseEnd : 0, hazir: e.loadEventEnd - e.responseEnd, bayt: e.decodedBodySize, satir: document.querySelectorAll('#ftAlListe tbody tr').length, hucre: document.querySelectorAll('#ftAlListe tbody td').length }; });
        const m = Object.fromEntries((await cdp.send('Performance.getMetrics')).metrics.map(x => [x.name, x.value]));
        olcu.ilk.push(t.ilk); olcu.hazir.push(t.hazir); olcu.yerlesim.push(m.LayoutDuration * 1000); olcu.stil.push(m.RecalcStyleDuration * 1000); bilgi = t;
        // Sonraki sayfaya geçiş: tıklamadan yeni satırların çizilmesine kadar (sunucu süresi içinde).
        const ilk = await p.$eval('#ftAlListe tbody tr', e => e.getAttribute('data-url').split('&')[0]);
        const bas = Date.now();
        await p.click('.ft-al-sayfalar a:last-child');
        await p.waitForFunction(x => { const r = document.querySelector('#ftAlListe tbody tr'); return r && r.getAttribute('data-url').split('&')[0] !== x && document.readyState === 'complete'; }, ilk, { timeout: 20000 });
        olcu.gecis.push(Date.now() - bas);
      }
      console.log(`HIZ ${sinif}: ilk çizim ${Math.round(orta(olcu.ilk))} ms · hazır ${Math.round(orta(olcu.hazir))} ms · yerleşim ${Math.round(orta(olcu.yerlesim))} ms · stil ${Math.round(orta(olcu.stil))} ms · sonraki sayfa ${Math.round(orta(olcu.gecis))} ms · ${Math.round(bilgi.bayt / 1024)} KB · ${bilgi.satir} satır · ${bilgi.hucre} hücre`);
      ok(sinif + ': liste 200 satırla açıldı', bilgi.satir === 200, String(bilgi.satir));
      await p.goto(srv.url + '/' + sayfa, { waitUntil: 'load' }); await p.waitForFunction(() => !document.querySelector('.ft-al-ilk'), null, { timeout: 10000 });
      ok(sinif + ': sayfa hazır olunca 200 satırın hepsi görünür', await p.$$eval('#ftAlListe tbody tr', l => l.filter(e => e.getClientRects().length).length) === 200);
      await ctx.close(); await srv.kapat();
    }
  } catch (e) { fail++; console.log('*** HATA: ' + (e && e.stack || e)); }
  finally { if (browser) await browser.close(); fs.rmSync(TMP, { recursive: true, force: true }); }
  console.log(fail ? `\n${fail} / ${n} BAŞARISIZ` : `\nTümü geçti (${n})`);
  process.exit(fail ? 1 : 0);
})();
