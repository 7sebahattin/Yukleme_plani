// =========================================================
// scripts/fatura_liste_duzen_smoke.js — Alış Faturaları: sütun ayarı ve taşınabilir pencere TARAYICI testi (v755; Satış için fatura_satis_liste_duzen_smoke.js)
//   node scripts/fatura_liste_duzen_smoke.js   → çıkış 0 = geçti (Playwright yoksa ATLANIR) · FATURA_SHOT=<klasör> ekran görüntüleri
//   1 sütun genişliği / sırası / gizleme, kullanıcıya kayıt · 2 pencere: taşı, boyutla, büyüt, küçült, aynı pencerede başka fatura · 3 telefonda tam ekran
// =========================================================
'use strict';
// v754: aynı sınama Satış Faturaları için de çalışır (ikiz ekran): …_satis_…_smoke.js sarmalayıcıları FATURA_SINIF=satis verir.
const SF = process.env.FATURA_SINIF === 'satis', SAYFA = SF ? 'satis_faturalari.php' : 'alis_faturalari.php', REF = SF ? 'ref' : 'sebo';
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
const TMP = fs.mkdtempSync(path.join(os.tmpdir(), 'fatura_ld_')), SHOT = process.env.FATURA_SHOT || '';
let fail = 0, n = 0;
const ok = (ad, k, ip) => { n++; if (!k) fail++; console.log(ad.padEnd(110) + (k ? 'OK' : '*** FAIL' + (ip !== undefined ? '\n    → ' + ip : ''))); };
const bekle = ms => new Promise(r => setTimeout(r, ms));
const hatalar = [];
const metin = (p, s) => p.$eval(s, e => e.textContent.replace(/\s+/g, ' ').trim()).catch(() => null);
const tasma = p => p.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
const shot = async (p, ad) => { if (SF) ad = 'satis_' + ad; if (SHOT) { fs.mkdirSync(SHOT, { recursive: true }); await p.screenshot({ path: path.join(SHOT, ad + '.png') }); } };
const formAcildi = async (p, ref) => { try { await p.waitForFunction(r => { const d = document.querySelector('#ftAlPencere:not([hidden]) #ftDetay.ft-dz'); return d && (r === '' ? !d.hasAttribute('data-sebo-ref') && !d.hasAttribute('data-id') : d.getAttribute('data-sebo-ref') === r); }, String(ref), { timeout: 8000 }); await bekle(300); return true; } catch (e) { return false; } };
const kapandi = async p => { try { await p.waitForFunction(() => document.getElementById('ftAlPencere').hidden, null, { timeout: 5000 }); await bekle(200); return true; } catch (e) { return false; } };
const satir = r => '#ftAlListe tr[data-sebo-ref="' + r + '"]';

(async () => {
  let browser, srv;
  try {
    const db = path.join(TMP, 'ld.sqlite');
    execFileSync('php', [path.join(__dirname, 'fatura_ui_e2e_setup.php'), db, 'ornek', 'ayna', ...(SF ? ['satis'] : [])], { cwd: ROOT, stdio: 'pipe' });
    srv = await baslat({ db, sid: SF ? 'faturaSatisLdE2E' : 'faturaDuzenE2E' });
    try { browser = await pw.chromium.launch(); }
    catch (e) { console.log('Chromium açılamadı — test ATLANDI (hata degil). ' + e.message.split('\n')[0]); process.exit(0); }
    let yanit = true, sorular = [];
    const sayfa = async (vp, o) => {
      o = o || {};
      const ctx = await browser.newContext({ viewport: vp, locale: 'tr-TR', serviceWorkers: 'block', deviceScaleFactor: o.dsf || 1, hasTouch: !!o.mobil, isMobile: !!o.mobil });
      if (o.koyu) await ctx.addInitScript(() => localStorage.setItem('asya_tema', 'koyu'));
      const p = await ctx.newPage();
      p.on('dialog', d => { sorular.push(d.message()); (yanit ? d.accept() : d.dismiss()).catch(() => {}); });
      p.on('pageerror', e => hatalar.push('[' + vp.width + '] pageerror: ' + e.message));
      p.on('console', m => { if (m.type() === 'error' && !/^Failed to load resource/.test(m.text())) hatalar.push('[' + vp.width + '] console: ' + m.text()); });
      p.on('response', r => { if (r.status() >= 500) hatalar.push('HTTP ' + r.status() + ' ' + r.url()); });
      return p;
    };
    const git = async (p, y) => { await p.goto(srv.url + '/' + y, { waitUntil: 'load' }); await bekle(420); };

    const kolonlar = p => p.$$eval('#ftAlListe thead th', l => l.map(t => t.getAttribute('data-col')));
    const kutu = (p, s) => p.$eval(s, e => { const r = e.getBoundingClientRect(); return { x: Math.round(r.left), y: Math.round(r.top), w: Math.round(r.width), h: Math.round(r.height) }; });
    const surukle = async (p, a, b) => { await p.mouse.move(a.x, a.y); await p.mouse.down(); await p.mouse.move((a.x + b.x) / 2, (a.y + b.y) / 2, { steps: 6 }); await p.mouse.move(b.x, b.y, { steps: 6 }); await p.mouse.up(); await bekle(120); };
    const kaydedildi = p => p.waitForResponse(r => /fatura_kaydet\.php/.test(r.url()) && r.request().method() === 'POST').then(r => r.json());
    const okuma = p => p.waitForFunction(() => document.querySelector('#ftAlPencere:not([hidden]) #ftDetay'), null, { timeout: 8000 }).then(() => bekle(250));

    console.log('=== 1. Sütunlar (PC 1366×768) ===');
    let p = await sayfa({ width: 1366, height: 768 });
    await git(p, SAYFA);
    const g0 = await kutu(p, 'th[data-col="cari_unvan"]'); let kd = kaydedildi(p);
    await surukle(p, { x: g0.x + g0.w - 3, y: g0.y + 10 }, { x: g0.x + g0.w + 97, y: g0.y + 10 });
    const g1 = await kutu(p, 'th[data-col="cari_unvan"]'), h1 = await kutu(p, '#ftAlListe tbody tr td[data-col="cari_unvan"]');
    ok('başlığın kenarından sürükleyince sütun genişler, hücreler birlikte', Math.abs(g1.w - g0.w - 100) <= 4 && Math.abs(h1.w - g1.w) <= 2, JSON.stringify([g0.w, g1.w, h1.w]));
    ok('genişlik kullanıcıya kaydedilir', (await kd).ok === true);
    kd = kaydedildi(p); const s0 = await kolonlar(p), a = await kutu(p, 'th[data-col="belge_no"]'), hd = await kutu(p, 'th[data-col="tarih"]');
    await surukle(p, { x: a.x + a.w / 2, y: a.y + 10 }, { x: hd.x + 6, y: a.y + 10 }); await kd;
    const s1 = await kolonlar(p);
    ok('başlığı sürükleyince sütun yer değiştirir; satırlar başlıkla aynı sırada', s1[0] === 'belge_no' && s0[0] === 'tarih' && await p.$eval('#ftAlListe tbody tr', (t, k) => [...t.cells].map(c => c.getAttribute('data-col')).join() === k.join(), s1), s1.slice(0, 4).join());
    await p.dblclick('th[data-col="tarih"]', { position: { x: 12, y: 8 } }); await bekle(200);
    ok('başlığa çift tık Sütunlar penceresini açar: her sütun için bir kutu', await p.$eval('#ftSutunDialog', e => e.open) && (await p.$$('#ftSutunDialog .pf-sutun-satir input')).length === s0.length);
    kd = kaydedildi(p); await p.click('#ftSutunDialog .pf-sutun-satir:nth-child(2) input'); await kd;
    ok('işareti kaldırılan sütun hemen gizlenir', await p.$eval('th[data-col="tarih"]', e => e.getClientRects().length) === 0);
    await shot(p, 'ld_sutunlar');
    await p.click('#ftSutunDialog [data-sutun="kapat"]'); await git(p, SAYFA);
    const s2 = await kolonlar(p), g2 = await kutu(p, 'th[data-col="cari_unvan"]');
    ok('sayfa yenilenince sıra, gizli sütun ve genişlik yerinde', s2.join() === s1.join() && await p.$eval('th[data-col="tarih"]', e => e.getClientRects().length) === 0 && Math.abs(g2.w - g1.w) <= 2, JSON.stringify([s2.slice(0, 3), g2.w, g1.w]));
    await p.click(satir(703) + ' td[data-col="cari_unvan"]'); await p.keyboard.press('Home'); await bekle(100);
    ok('ok tuşları gizli sütuna uğramaz', await p.$eval('td.ft-al-hucre', e => e.getAttribute('data-col')) === 'belge_no');
    await p.dblclick('th[data-col="cari_unvan"] .pf-rs'); await bekle(700);
    const kesik = await p.$$eval('#ftAlListe tbody td', l => l.filter(t => t.getClientRects().length && t.scrollWidth > t.clientWidth + 1).map(t => t.getAttribute('data-col') + ':' + t.scrollWidth + '>' + t.clientWidth + ' ' + t.textContent.trim()));
    ok('kenara çift tık: sütunlar içeriğe göre daralır, hiçbir yazı kesilmez', kesik.length === 0, kesik.slice(0, 6).join(' | '));
    await p.dblclick('th[data-col="cari_unvan"]', { position: { x: 12, y: 8 } }); await bekle(200); kd = kaydedildi(p); await p.click('#ftSutunDialog [data-sutun="hepsi"]'); await kd;
    ok('Hepsini göster gizli sütunları geri getirir', await p.$eval('th[data-col="tarih"]', e => e.getClientRects().length) === 1);
    await p.click('#ftSutunDialog [data-sutun="kapat"]');

    console.log('=== 2. Taşınabilir pencere ===');
    await p.dblclick(satir(705) + ' td[data-col="cari_unvan"]'); await formAcildi(p, 705);
    const w0 = await kutu(p, '.ft-al-pencere');
    await surukle(p, { x: w0.x + 200, y: w0.y + 14 }, { x: w0.x + 290, y: w0.y + 74 });
    const w1 = await kutu(p, '.ft-al-pencere');
    ok('pencere başlığından tutulup taşınır', Math.abs(w1.x - w0.x - 90) <= 3 && Math.abs(w1.y - w0.y - 60) <= 3 && w1.w === w0.w, JSON.stringify([w0, w1]));
    await surukle(p, { x: w1.x + 2, y: w1.y + 200 }, { x: w1.x + 152, y: w1.y + 200 });
    const w2 = await kutu(p, '.ft-al-pencere');
    ok('kenarından boyutlanır, karşı kenar yerinde kalır', Math.abs(w1.w - w2.w - 150) <= 4 && Math.abs(w2.x + w2.w - w1.x - w1.w) <= 3, JSON.stringify([w1, w2]));
    await shot(p, 'ld_pencere');
    await p.fill('#ftDzForm [name=aciklama]', 'TAŞINDI');
    ok('taşınan pencerede yazılabilir', await p.$eval('#ftDzForm [name=aciklama]', e => e.value) === 'TAŞINDI');
    await p.click('.ft-al-pencere [data-pencere="buyut"]'); await bekle(120); const w3 = await kutu(p, '.ft-al-pencere');
    ok('büyüt: tam ekran', w3.x === 0 && w3.y === 0 && w3.w >= 1366 - 17 /* html scrollbar-gutter: stable, sağda kaydırma çubuğu payı */ && w3.h === 768, JSON.stringify(w3));
    await p.click('.ft-al-pencere [data-pencere="buyut"]'); await bekle(120); const w4 = await kutu(p, '.ft-al-pencere');
    ok('yeniden basınca önceki yerine döner', JSON.stringify(w4) === JSON.stringify(w2), JSON.stringify([w2, w4]));
    await p.click('.ft-al-pencere [data-pencere="kucult"]'); await bekle(150);
    ok('küçült: pencere altta bekler, liste kullanılır', await p.$eval('#ftAlPencere', e => e.hidden) && await p.$eval('#ftAlDok', e => !e.hidden && e.getClientRects().length > 0));
    await p.click('#ftAlDok [data-pencere="ac"]'); await bekle(150);
    ok('geri açınca yazılanlar durur', await p.$eval('#ftDzForm [name=aciklama]', e => e.value) === 'TAŞINDI' && await p.$eval('#ftAlDok', e => e.hidden));
    sorular = []; await p.keyboard.press('Escape'); await kapandi(p);
    ok('Esc: kaydedilmemiş değişikliği sorar', sorular.length === 1);
    await git(p, SAYFA); await p.dblclick(satir(706) + ' td[data-col="cari_unvan"]'); await formAcildi(p, 706);
    ok('bir sonraki fatura aynı yerde ve boyutta açılır', JSON.stringify(await kutu(p, '.ft-al-pencere')) === JSON.stringify(w2), JSON.stringify(await kutu(p, '.ft-al-pencere')));
    await surukle(p, { x: w2.x + 200, y: w2.y + 14 }, { x: w2.x + 200, y: 500 });   // arkadaki liste görünsün
    const arka = await p.evaluate(() => { const w = document.querySelector('.ft-al-pencere').getBoundingClientRect(); const r = [...document.querySelectorAll('#ftAlListe tbody tr[data-sebo-ref]')].find(t => { const b = t.getBoundingClientRect(); return b.bottom < w.top - 4 && b.top > 200 && t.getAttribute('data-sebo-ref') !== '706' && !t.classList.contains('ft-al-iptal'); }); return r ? r.getAttribute('data-sebo-ref') : null; });
    if (arka) await p.dblclick(satir(arka) + ' td[data-col="cari_unvan"]');
    ok('pencere açıkken arkadaki satıra çift tık o faturayı aynı pencerede açar', !!arka && await formAcildi(p, arka), String(arka));
    await p.context().close();

    console.log('=== 3. Telefon 390 ===');
    p = await sayfa({ width: 390, height: 844 }, { mobil: true, dsf: 2 });
    await git(p, SAYFA); await p.evaluate(s => document.querySelector(s).scrollIntoView({ block: 'center' }), satir(702)); await bekle(200);
    await p.tap(satir(702) + ' td[data-col="cari_unvan"]'); await okuma(p); const t = await kutu(p, '.ft-al-pencere');
    ok('telefonda pencere tam ekran; taşıma ve büyütme düğmeleri yok', t.x === 0 && t.w === 390 && await p.$$eval('.ft-al-pencere .mk-win-btn, .ft-al-pencere .mk-win-rh', l => l.every(e => e.getClientRects().length === 0)), JSON.stringify(t));
    await p.context().close();
    ok('sayfa hatası / konsol hatası / HTTP 5xx YOK', hatalar.length === 0, hatalar.slice(0, 6).join('\n    '));
  } catch (e) {
    fail++; console.log('*** İSTİSNA: ' + (e && e.stack || e));
  } finally {
    if (browser) await browser.close();
    if (srv) await srv.kapat();
    try { fs.rmSync(TMP, { recursive: true, force: true }); } catch (e) { /* önemsiz */ }
  }
  console.log('\n' + (n - fail) + ' geçti, ' + fail + ' kaldı');
  process.exit(fail > 0 ? 1 : 0);
})();
