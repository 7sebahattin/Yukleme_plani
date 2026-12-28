// =========================================================
// scripts/yukleme_planlari_sutun_ilk_smoke.js — v764: Yükleme Planları listesi KAYITLI sütun düzeniyle, açılan plan ve palet penceresi KAYMADAN açılır
//   node scripts/yukleme_planlari_sutun_ilk_smoke.js   → çıkış 0 = geçti (Playwright yoksa ATLANIR; gerçek PHP + gerçek JS)
// 1) Liste (records.php): sayfa betikleri bekletilir, kullanıcının gördüğü İLK tablo ölçülür; betikler çalışınca yeniden ölçülür: sıra, yer, genişlik, gizliler AYNI olmalı.
//    "Eski hâl" (v760: varsayılan düzen basılır, JS sonradan dizer) aynı ölçümle kaymalı; ölçüm kaymayı gerçekten yakalıyor mu diye bakılır.
// 2) Açılan plan (record_view.php) ve içindeki palet penceresi: ilk çizimden sonra hiçbir öğe yer değiştirmemeli.
// Palet Fişleri karşılığı: palet_fisleri_sutun_ilk_smoke.js · örnek veri: yukleme_dugme_v686_smoke.php
// =========================================================
'use strict';
const fs = require('fs'), os = require('os'), path = require('path');
const { execFileSync } = require('child_process');
let pw;
for (const y of [process.env.PW_PATH || 'playwright', '/opt/node-tools/node_modules/playwright', '/opt/node22/lib/node_modules/playwright']) { try { pw = require(y); break; } catch (e) { /* sıradaki */ } }
if (!pw) { console.log('Playwright bulunamadi — test ATLANDI (hata degil).'); process.exit(0); }
const ROOT = path.resolve(__dirname, '..');
const TMP = fs.mkdtempSync(path.join(os.tmpdir(), 'yp761_'));
const db = path.join(TMP, 'v.sqlite');
const ANAHTAR = 'records.tablo.v3';
let n = 0, fail = 0;
const ok = (ad, k, ip) => { n++; if (!k) fail++; console.log((k ? 'PASS ' : 'FAIL ') + ad + (k || ip === undefined ? '' : '\n    → ' + ip)); };
const dbYaz = sql => execFileSync('php', ['-r', '$p=new PDO("sqlite:".$argv[1]);$p->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);$p->exec($argv[2]);', db, sql]);
const istek = (dosya, get, post) => {
  const server = post ? { REQUEST_METHOD: 'POST', HTTP_X_REQUESTED_WITH: 'XMLHttpRequest', HTTP_ACCEPT: 'application/json' } : { REQUEST_METHOD: 'GET' };
  const spec = { dosya, get, post: post || {}, server, admin: true, uid: 1, sid: 'yp761' + process.pid, db, perms: ['records.read', 'records.edit', 'records.loading.read', 'records.loading.edit', 'reports.export'],
    ...(dosya === 'record_view.php' ? { on_yukle: ['role_data_scope.php'] } : {}) };   // kayıt sayfası gerçek rol kapsamını ister (tasarim_render.php gibi)
  const s = execFileSync('php', [path.join(__dirname, '_cari_istek.php')], { cwd: ROOT, maxBuffer: 64 * 1024 * 1024, env: { ...process.env, CARI_T_SPEC: Buffer.from(JSON.stringify(spec)).toString('base64') } }).toString();
  const p = s.lastIndexOf('\n@@CARI@@'), r = JSON.parse(s.slice(p + 9)); r.govde = s.slice(0, p) + r.govde; return r;
};
const tercihYaz = t => dbYaz(`DELETE FROM kullanici_tercihleri; ${t ? `INSERT INTO kullanici_tercihleri (user_id, anahtar, deger, updated_at) VALUES (1, '${ANAHTAR}', '${JSON.stringify(t)}', '2026-12-25')` : ''}`);
const olc = p => p.evaluate(() => {
  const t = document.getElementById('recTable'), x0 = document.getElementById('recWrap').getBoundingClientRect().left;
  const oku = tr => Array.from(tr.children).filter(c => getComputedStyle(c).display !== 'none').map(c => { const r = c.getBoundingClientRect(); return [c.dataset.col, Math.round(r.left - x0), Math.round(r.width)]; });
  const kol = r => Array.from(r.children).map(c => c.dataset.col).join();
  return { bas: oku(t.tHead.rows[0]), satir: oku(t.tBodies[0].rows[0]), tum: Array.from(t.rows).every(r => kol(r) === kol(t.tHead.rows[0])), en: Math.round(t.getBoundingClientRect().width), ust: Math.round(t.getBoundingClientRect().top) };
});
/** İki ölçüm arasında yeri/genişliği değişen ya da kaybolup beliren sütunlar ve en büyük kayma (px). */
const kayma = (a, b) => {
  const A = new Map(a.bas.map(x => [x[0], x])), B = new Map(b.bas.map(x => [x[0], x])); let say = 0, px = 0;
  for (const k of new Set([...A.keys(), ...B.keys()])) {
    const x = A.get(k), y = B.get(k);
    if (!x || !y) { say++; continue; }
    const d = Math.max(Math.abs(x[1] - y[1]), Math.abs(x[2] - y[2])); if (d) say++; px = Math.max(px, d);
  }
  return { say, px };
};
const esit = (a, b) => JSON.stringify(a) === JSON.stringify(b);

(async () => {
  execFileSync('php', [path.join(__dirname, 'yukleme_dugme_v686_smoke.php')], { cwd: ROOT, env: { ...process.env, CARI_E2E_DB: db }, stdio: 'pipe' });
  dbYaz('CREATE TABLE IF NOT EXISTS kullanici_tercihleri (user_id INT NOT NULL, anahtar TEXT NOT NULL, deger TEXT NOT NULL, updated_at TEXT NOT NULL, PRIMARY KEY (user_id, anahtar))');
  // Dikey çubuk çıkacak kadar uzun liste (gerçekteki gibi)
  for (let i = 0; i < 50; i++) dbYaz(`INSERT INTO sebo_yukleme_fisleri (sebo_ref, tarih, belge_no, parti_no, cari_ref, palet, adet, darali, dara, safi, plaka, sofor, user_name, user_act) VALUES (${9500 + i}, '2026-12-15', ${2500 + i}, 'Y-${9500 + i}', 11, 20, 1200, 18000, 2600, 15400, '34ABC123', 'ÖRNEK ŞOFÖR', 'SEBOKUL1', 'Eklendi')`);
  const browser = await pw.chromium.launch();
  const hatalar = [], kayitlar = [];
  /** Sayfayı açar; assets/*.js bekletilir (p.birak() ile bırakılır). `duzelt`: gelen HTML'e son dokunuş. */
  const ac = async (dosya, get, vp, dokunmatik, { yerel, duzelt } = {}) => {
    const ctx = await browser.newContext({ viewport: vp, locale: 'tr-TR', serviceWorkers: 'block', hasTouch: dokunmatik, isMobile: dokunmatik });
    if (yerel) await ctx.addInitScript(([k, v]) => localStorage.setItem(k, v), ['asya.' + ANAHTAR, JSON.stringify(yerel)]);
    await ctx.addInitScript(() => {
      window.__kay = [];
      window.__iz = []; let son = '';
      (function bak() {
        const m = document.querySelector('main.container'), r = m && m.firstElementChild && document.querySelector('.pf-page, main > section');
        if (r) { const k = r.getBoundingClientRect(), c = getComputedStyle(m), d = [c.padding, c.marginLeft, Math.round(k.left), Math.round(k.top), Math.round(k.width), Math.round(k.height), document.readyState, innerWidth, Array.from(document.styleSheets).map(x => (x.href || 'ic').split('/').pop().split('?')[0]).join('+'), document.body.className].join(' | '); if (d !== son) { son = d; window.__iz.push(Math.round(performance.now()) + ' ' + d); } }
        requestAnimationFrame(bak);
      })();
      new PerformanceObserver(l => l.getEntries().forEach(e => window.__kay.push({ ms: Math.round(e.startTime), deger: e.value, oge: (e.sources || []).map(s => { const d = s.node && (s.node.nodeType === 1 ? s.node : s.node.parentElement); return (d ? d.tagName + (d.id ? '#' + d.id : '') + '.' + String(d.className).trim().replace(/\s+/g, '.') : '?') + ` ${Math.round(s.previousRect.x)},${Math.round(s.previousRect.y)}→${Math.round(s.currentRect.x)},${Math.round(s.currentRect.y)}`; }) }))).observe({ type: 'layout-shift', buffered: true });
    });
    const p = await ctx.newPage();
    p.on('pageerror', e => hatalar.push(dosya + ': ' + e.message));
    let birak; const kapi = new Promise(r => { birak = r; }); p.birak = birak;
    await p.route('**/*', async r => {
      const u = new URL(r.request().url()), f = path.join(ROOT, u.pathname);
      if (u.pathname === '/records.php' || u.pathname === '/record_view.php') {
        const post = r.request().method() === 'POST' ? Object.fromEntries([...r.request().postData().matchAll(/name="([^"]+)"\r\n\r\n([\s\S]*?)\r\n--/g)].map(m => [m[1], m[2]])) : null;
        const y = istek(u.pathname.slice(1), Object.fromEntries(u.searchParams), post);
        if (post) kayitlar.push(post);
        const govde = duzelt && !post ? duzelt(y.govde) : y.govde;
        return r.fulfill({ status: y.kod, contentType: /^\s*\{/.test(govde) ? 'application/json' : 'text/html; charset=utf-8', body: govde });
      }
      if (u.pathname.startsWith('/assets/') && u.pathname.endsWith('.js')) await kapi;
      return u.pathname.startsWith('/assets/') && fs.existsSync(f) ? r.fulfill({ path: f }) : r.abort();
    });
    await p.goto(`http://test.yerel/${dosya}?${new URLSearchParams(get)}`, { waitUntil: 'commit' });
    return p;
  };
  const listeAc = async (vp, dok, sec) => { const p = await ac('records.php', { baslangic: '2026-10-01' }, vp, dok, sec); await p.waitForSelector('#recSutunDialog', { state: 'attached' }); await p.waitForTimeout(150); return p; };
  const calistir = async p => { p.birak(); await p.waitForFunction(() => document.querySelector('#recTable .pf-rs') && document.querySelector('.pf-row-selected')); await p.waitForTimeout(150); };
  const kaymaPuani = p => p.evaluate(() => ({ puan: Math.round(window.__kay.reduce((s, x) => s + x.deger, 0) * 10000) / 10000, oge: window.__kay.flatMap(x => x.oge).slice(0, 12), ms: window.__kay.map(x => x.ms + ':' + x.deger.toFixed(4)), iz: window.__iz.slice(0, 10) }));

  const TUM = { belge_no: 91, sebo_ref: 64, tarih: 99, parti_no: 177, firma: 260, nakliyeci: 141, plaka: 101, dorse: 88, sofor: 123, sofor_tel: 118, urun: 211, palet: 66, adet: 74, brut: 92, dara: 71, net: 97, depo: 133,
    ftr_ref: 77, bek_ref: 72, doviz: 83, aciklama: 144, aciklama2: 122, notlar: 155, islem: 81, islem_zaman: 137, kullanici: 111, sube: 104, sebo: 166 };
  const SIRA = ['firma', 'net', 'parti_no', 'belge_no', 'urun', 'brut', 'tarih', 'palet', 'adet', 'dara', 'plaka', 'depo', 'sofor'];
  const eksik = { ...TUM }; delete eksik.plaka; delete eksik.kullanici;
  const TAM = { genislik: TUM, sira: SIRA, gizli: ['sebo_ref', 'dorse', 'doviz'] };
  const senaryolar = [['tam kayıt', TAM], ['eksik kayıt (iki yeni sütunun genişliği yok)', { genislik: eksik, sira: SIRA, gizli: [] }], ['kayıt yok (ilk kullanım)', null]];
  const EKRAN = [[{ width: 1440, height: 900 }, false], [{ width: 1920, height: 950 }, false], [{ width: 390, height: 844 }, true]];
  try {
    for (const [vp, dok] of EKRAN) {
      // Eski hâl (v760): varsayılan düzen basılır, kayıt yalnız JS'e verilir
      tercihYaz(null);
      const e = await listeAc(vp, dok, { duzelt: h => h.replace(/<script>\(function\(t,g,v,z\)[\s\S]*?<\/script>/, '').replace('"tercih":null', '"tercih":' + JSON.stringify(TAM)) });
      const e0 = await olc(e); await calistir(e); const e1 = await olc(e), ek = kayma(e0, e1);
      ok(`[${vp.width}] eski hâl ölçümde kayıyor (ölçüm kaymayı yakalar)`, ek.say >= 10 && ek.px > 50, JSON.stringify(ek));
      await e.context().close();
      for (const [ad, t] of senaryolar) {
        tercihYaz(t);
        const p = await listeAc(vp, dok);
        const once = await olc(p);
        if (process.env.PF_SHOT) { fs.mkdirSync(process.env.PF_SHOT, { recursive: true }); await p.screenshot({ path: path.join(process.env.PF_SHOT, `yp-${vp.width}-${senaryolar.findIndex(s => s[0] === ad)}-ilk.png`) }); }
        await calistir(p);
        const sonra = await olc(p), k = kayma(once, sonra), pn = await kaymaPuani(p);
        if (process.env.PF_SHOT) await p.screenshot({ path: path.join(process.env.PF_SHOT, `yp-${vp.width}-${senaryolar.findIndex(s => s[0] === ad)}-son.png`) });
        if (t === TAM) console.log(`OLCUM [${vp.width}] liste: önce ${ek.say} sütun oynuyordu (en çok ${ek.px} px), şimdi ${k.say} (${k.px} px)`);
        ok(`[${vp.width}] ${ad}: ilk görünen tablo ile son hâli birebir aynı`, esit(once, sonra), JSON.stringify(once) + '\n    → ' + JSON.stringify(sonra));
        ok(`[${vp.width}] ${ad}: başlık ile bütün satırlar aynı sırada, ▸ en solda 34 px`, once.tum && sonra.tum && esit(sonra.bas, sonra.satir) && esit(once.bas[0], ['_detay', once.bas[0][1], 34]), JSON.stringify(once.bas));
        ok(`[${vp.width}] ${ad}: sayfanın geri kalanı da kaymaz`, pn.puan < 0.005, JSON.stringify(pn));
        if (t) ok(`[${vp.width}] ${ad}: kayıtlı genişlik ve gizliler uygulanmış, kayıtlı sıra korunmuş`, once.bas.slice(1).every(b => !t.genislik[b[0]] || b[2] === t.genislik[b[0]]) && !once.bas.some(b => t.gizli.includes(b[0]))
          && esit(once.bas.map(b => b[0]).filter(c => SIRA.includes(c)), SIRA.filter(c => once.bas.some(b => b[0] === c))), JSON.stringify(once.bas));
        if (t === TAM && vp.width === 1440) {
          const eski = sonra.bas.length;
          await p.dblclick('#recTable th[data-col="firma"]');
          await p.click('#recSutunHepsi');
          ok('gizli sütunlar pencereden yeniden açılır (sunucunun stili takılı kalmaz)', (await olc(p)).bas.length > eski && await p.evaluate(() => Array.from(document.getElementById('recHead').children).every(c => getComputedStyle(c).display !== 'none')));
          await p.waitForTimeout(900);
          await p.context().close();
          const p2 = await listeAc(vp, dok), o2 = await olc(p2); await calistir(p2);
          ok('değişiklik kaydedilir; sayfa yeniden açılınca ilk görünüm yeni hâl', kayitlar.length === 1 && o2.bas.some(b => b[0] === 'sebo_ref') && esit(o2, await olc(p2)), JSON.stringify([kayitlar.length, o2.bas.length]));
          const canli = await p2.evaluate(async () => { const g = document.getElementById('recPage').dataset; return (await fetch(`records.php?baslangic=2026-10-01&canli=${g.canliIz}&canli_depo=${encodeURIComponent(g.canliDepo)}`)).text(); });
          ok('canlı yenileme izi sütun sırasından etkilenmez (değişiklik yoksa kısa yanıt)', canli === '{"ok":true,"ayni":true}', canli.slice(0, 200));
          await p2.context().close();
          continue;
        }
        await p.context().close();
      }
    }

    // ── Açılan plan + içindeki palet penceresi ──
    const PLAN = [['record_view.php', { sebo: '904' }, 'SEBO yüklemesi'], ['record_view.php', { id: '3' }, 'bizim yükleme']];
    for (const [vp, dok] of EKRAN) for (const [dosya, get, ad] of PLAN) {
      const p = await ac(dosya, get, vp, dok);
      await p.waitForSelector('main > *', { state: 'attached' });
      await p.waitForTimeout(400);
      const isaretle = () => p.evaluate(() => { window.__og = Array.from(document.querySelectorAll('main *')).filter(e => e.getClientRects().length).map(e => { const r = e.getBoundingClientRect(); return [e, r.left, r.top + scrollY, r.width]; }); return window.__og.length; });
      const oynayan = () => p.evaluate(() => window.__og.filter(([e, x, y, w]) => { if (!e.isConnected || !e.getClientRects().length) return true; const r = e.getBoundingClientRect(); return Math.abs(r.left - x) > 1 || Math.abs(r.top + scrollY - y) > 1 || Math.abs(r.width - w) > 1; })
        .slice(0, 8).map(([e, x, y, w]) => { const r = e.getBoundingClientRect(); return `${e.tagName}${e.id ? '#' + e.id : ''}.${String(e.className).trim().replace(/\s+/g, '.')} ${Math.round(x)},${Math.round(y)},${Math.round(w)}→${Math.round(r.left)},${Math.round(r.top + scrollY)},${Math.round(r.width)}`; }));
      const say = await isaretle();
      p.birak();
      await p.waitForLoadState('load');
      await p.waitForTimeout(700);
      const o = await oynayan(), pn = await kaymaPuani(p);
      console.log(`OLCUM [${vp.width}] açılan plan (${ad}): ${say} öğe izlendi, oynayan ${o.length}, kayma puanı ${pn.puan}`);
      ok(`[${vp.width}] açılan plan (${ad}): ilk çizimden sonra hiçbir öğe yer değiştirmez`, say > 40 && o.length === 0 && pn.puan < 0.005, JSON.stringify([say, o, pn]));
      const pal = p.locator('[data-palet-sec]:visible').first();
      if (await pal.count()) {
        await isaretle();
        await pal.scrollIntoViewIfNeeded();
        await p.evaluate(() => { window.__kay.length = 0; });
        const a = pal.locator('a').first();
        await (await a.count() ? a : pal).click();
        const kutu = () => p.evaluate(() => { const o = document.getElementById('pmOverlay'); if (!o || !o.getClientRects().length) return null; return Array.from(o.querySelectorAll('.pm-dialog, .pm-dialog *')).filter(e => e.getClientRects().length).map(e => { const r = e.getBoundingClientRect(); return [e.tagName + (e.id ? '#' + e.id : '.' + String(e.className).trim()), Math.round(r.left), Math.round(r.top), Math.round(r.width)]; }); });
        const k0 = await kutu(); await p.waitForTimeout(600); const k1 = await kutu(), arka = await oynayan();
        const fark = k0 && k1 ? k1.filter((x, i) => !esit(x, k0[i])).slice(0, 6) : ['pencere yok'];
        console.log(`OLCUM [${vp.width}] palet penceresi (${ad}): pencerede oynayan ${fark.length}, arkada oynayan ${arka.length}`);
        ok(`[${vp.width}] palet penceresi (${ad}): açıldığı yerde durur, arkadaki plan oynamaz`, fark.length === 0 && arka.length === 0, JSON.stringify([fark, arka]));
      }
      await p.context().close();
    }

    dbYaz('DROP TABLE kullanici_tercihleri');
    const p = await listeAc({ width: 1440, height: 900 }, false, { yerel: { genislik: TUM, sira: SIRA, gizli: ['sebo_ref'] } });
    await calistir(p);
    const s = await olc(p);
    ok('tercih tablosu kurulu değilse eskisi gibi tarayıcıdaki kayıt uygulanır', s.bas.slice(1).every(b => b[2] === TUM[b[0]]) && !s.bas.some(b => b[0] === 'sebo_ref') && esit(s.bas.map(b => b[0]).filter(c => SIRA.includes(c)), SIRA.filter(c => s.bas.some(b => b[0] === c))), JSON.stringify(s.bas));
  } catch (e) { fail++; console.log('FAIL istisna: ' + (e && e.stack || e)); }
  ok('sayfa hatası yok', hatalar.length === 0, hatalar.join('\n'));
  await browser.close();
  fs.rmSync(TMP, { recursive: true, force: true });
  console.log(`\n${n - fail} geçti, ${fail} kaldı`);
  process.exit(fail ? 1 : 0);
})();
