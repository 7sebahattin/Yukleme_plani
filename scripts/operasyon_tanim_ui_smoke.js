// =========================================================
// scripts/operasyon_tanim_ui_smoke.js — Operasyon Tanımları (ihracat_tanimlari.php) TARAYICI düzen testi (gerçek HTML + gerçek assets/stok.css|js)
//   node scripts/operasyon_tanim_ui_smoke.js      → çıkış 0 = geçti (Playwright yoksa ATLANIR)
//   OPTANIM_SHOT=<klasör>                          → ekran görüntüleri
// Girdi: scripts/operasyon_tanim_render.php (PHP). 1440 + 390 (+820) genişlikte: yatay taşma yok, girdiler mobilde ≥16px,
// sekme değişimi, satır içi düzenleme (Kaydet/Vazgeç ekranda ve tıklanabilir), yönetici-değil görünümde yazma formu yok, şema yok notu.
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
const TMP = fs.mkdtempSync(path.join(os.tmpdir(), 'optanim_'));
const SHOT = process.env.OPTANIM_SHOT || '';
let fail = 0;
const ok = (ad, k, ip) => { if (!k) fail++; console.log(ad.padEnd(100) + (k ? 'OK' : '*** FAIL' + (ip !== undefined ? '\n    → ' + JSON.stringify(ip) : ''))); };
const bekle = ms => new Promise(r => setTimeout(r, ms));

function render(ad, args) {
  const dosya = path.join(TMP, ad + '.html');
  fs.writeFileSync(dosya, execFileSync('php', [path.join(__dirname, 'operasyon_tanim_render.php'), ...args], { cwd: ROOT, stdio: ['ignore', 'pipe', 'ignore'], maxBuffer: 64 << 20 }));
  return 'file://' + dosya;
}

(async () => {
  const browser = await pw.chromium.launch();
  const url = render('admin', ['sekme=plaka']);
  for (const [ad, w, h] of [['pc', 1440, 900], ['tablet', 820, 1100], ['mobil', 390, 844]]) {
    const ctx = await browser.newContext({ viewport: { width: w, height: h } });
    const p = await ctx.newPage();
    const konsol = [];
    p.on('pageerror', e => konsol.push(String(e)));
    await p.goto(url); await bekle(400);
    const tas = await p.evaluate(() => ({ sw: document.documentElement.scrollWidth, cw: document.documentElement.clientWidth }));
    ok(`${ad}: yatay taşma yok (scrollWidth ≤ clientWidth)`, tas.sw <= tas.cw + 1, tas);
    ok(`${ad}: başlık + 9 sekme görünür`, await p.evaluate(() => !!document.querySelector('#stok h1') && document.querySelectorAll('[role=tab]').length === 9));
    const seciliPanel = await p.evaluate(() => { const s = document.querySelector('[role=tab][aria-selected=true]'); const pn = document.getElementById(s.getAttribute('aria-controls')); return { sek: s.dataset.sekme, gorunur: !pn.hidden }; });
    ok(`${ad}: seçili sekme = plaka ve paneli görünür`, seciliPanel.sek === 'plaka' && seciliPanel.gorunur, seciliPanel);
    if (w <= 767) {
      const kucuk = await p.evaluate(() => [...document.querySelectorAll('#stok input:not([type=hidden]):not([type=checkbox])')].filter(e => e.offsetParent !== null && parseFloat(getComputedStyle(e).fontSize) < 16).length);
      ok('mobil: görünür metin girdileri ≥16px (iOS zoom önleme)', kucuk === 0, kucuk);
    }
    // sekme değişimi (JS)
    await p.click('#opTabsofor'); await bekle(150);
    ok(`${ad}: sekme tıklayınca Şoför paneli açılır, Plaka gizlenir`, await p.evaluate(() => !document.getElementById('opPanelsofor').hidden && document.getElementById('opPanelplaka').hidden));
    // uzun ad taşmıyor
    await p.click('#opTabgumruk_kapisi'); await bekle(150);
    const tas2 = await p.evaluate(() => ({ sw: document.documentElement.scrollWidth, cw: document.documentElement.clientWidth }));
    ok(`${ad}: uzun kapı adıyla da yatay taşma yok`, tas2.sw <= tas2.cw + 1, tas2);
    // satır içi düzenleme
    await p.click('#opTabplaka'); await bekle(150);
    const duzen = p.locator('#opPanelplaka [data-tanim-duzen]').first();
    await duzen.click(); await bekle(150);
    const ed = await p.evaluate(() => {
      const li = [...document.querySelectorAll('#opPanelplaka .st-tanim-satir--duzen')].find(x => !x.hidden);
      if (!li) return null;
      const k = li.querySelector('button[type=submit]'), v = li.querySelector('[data-tanim-vazgec]');
      const r = e => { const b = e.getBoundingClientRect(); return { alt: b.bottom <= innerHeight + 1 || scrollY >= 0, w: b.width, h: b.height, x: b.left, sag: b.right }; };
      return { k: r(k), v: r(v), adAlani: li.querySelector('input[name=ad]').value, sw: document.documentElement.scrollWidth, cw: document.documentElement.clientWidth };
    });
    ok(`${ad}: düzenleme satırı açılır, ad dolu`, !!ed && ed.adAlani.length > 0, ed);
    if (ed) {
      ok(`${ad}: Kaydet/Vazgeç ≥44px yükseklik ve ekran genişliği içinde`, ed.k.h >= 44 - 1 && ed.v.h >= 44 - 1 && ed.k.sag <= ed.cw + 1 && ed.v.x >= 0, ed);
      ok(`${ad}: düzenleme açıkken yatay taşma yok`, ed.sw <= ed.cw + 1, ed);
    }
    await p.locator('#opPanelplaka [data-tanim-vazgec]').first().scrollIntoViewIfNeeded();
    const tikla = await p.evaluate(() => { const v = [...document.querySelectorAll('#opPanelplaka [data-tanim-vazgec]')].find(e => e.offsetParent !== null); const b = v.getBoundingClientRect(); const el = document.elementFromPoint(b.left + b.width / 2, b.top + b.height / 2); return v === el || v.contains(el); });
    ok(`${ad}: Vazgeç düğmesi tıklanabilir (üstü örtülü değil)`, tikla);
    await p.locator('#opPanelplaka [data-tanim-vazgec]').first().click(); await bekle(150);
    ok(`${ad}: Vazgeç düzenleme satırını kapatır`, await p.evaluate(() => [...document.querySelectorAll('#opPanelplaka .st-tanim-satir--duzen')].every(x => x.hidden)));
    ok(`${ad}: sayfa JS hatası yok`, konsol.length === 0, konsol);
    if (SHOT) { fs.mkdirSync(SHOT, { recursive: true }); await p.screenshot({ path: path.join(SHOT, `optanim_${ad}.png`), fullPage: false }); }
    await ctx.close();
  }
  // yönetici değil: yazma formu yok
  const ctx = await browser.newContext({ viewport: { width: 390, height: 844 } });
  const p = await ctx.newPage();
  await p.goto(render('okuma', ['sekme=plaka', '--yonetici-degil'])); await bekle(300);
  // render betiği yönetici-değil için perms ile geçer; sayfa açılır ama yazma formu olmaz
  ok('okuma yetkisi: yazma formu / düzenle düğmesi yok, rozet var', await p.evaluate(() => !document.querySelector('form[action="operasyon_tanim_kaydet.php"]') && !document.querySelector('[data-tanim-duzen]') && !!document.querySelector('.st-rozet')));
  await ctx.close();
  // şema yok
  const c2 = await browser.newContext({ viewport: { width: 1440, height: 900 } });
  const p2 = await c2.newPage();
  await p2.goto(render('sema', ['--sema'])); await bekle(300);
  const t = await p2.evaluate(() => ({ metin: document.body.innerText, link: !!document.querySelector('a[href="migrate.php#operasyon-tanim"]'), sw: document.documentElement.scrollWidth, cw: document.documentElement.clientWidth }));
  ok('şema yok: "kurulmadı" notu + migrate bağlantısı, taşma yok', /kurulmad/i.test(t.metin) && t.link && t.sw <= t.cw + 1, t);
  await c2.close();
  await browser.close();
  console.log(fail ? `\n${fail} test BASARISIZ` : '\nTUMU GECTI');
  process.exit(fail ? 1 : 0);
})().catch(e => { console.error(e); process.exit(2); });
