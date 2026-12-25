// =========================================================
// scripts/palet_fisleri_sutun_ilk_smoke.js — v718: Palet Fişleri KAYITLI sütun düzeniyle açılır (tarayıcı; gerçek PHP + gerçek JS)
//   node scripts/palet_fisleri_sutun_ilk_smoke.js   → çıkış 0 = geçti (Playwright yoksa ATLANIR)
// assets/palet-fisleri.js bekletilir ve o andaki (kullanıcının gördüğü ilk) tablo ölçülür; sonra betik çalıştırılıp yeniden ölçülür:
// sütun sırası, yeri, genişliği ve gizliler AYNI olmalı. Senaryolar: tam kayıt · eksik kayıt (sonradan eklenen sütun) · kayıt yok · tablo kurulu değil.
// =========================================================
'use strict';
const fs = require('fs'), os = require('os'), path = require('path');
const { execFileSync } = require('child_process');
let pw;
for (const y of [process.env.PW_PATH || 'playwright', '/opt/node-tools/node_modules/playwright', '/opt/node22/lib/node_modules/playwright']) { try { pw = require(y); break; } catch (e) { /* sıradaki */ } }
if (!pw) { console.log('Playwright bulunamadi — test ATLANDI (hata degil).'); process.exit(0); }
const ROOT = path.resolve(__dirname, '..');
const TMP = fs.mkdtempSync(path.join(os.tmpdir(), 'pf716_'));
const db = path.join(TMP, 'v.sqlite');
let n = 0, fail = 0;
const ok = (ad, k, ip) => { n++; if (!k) fail++; console.log((k ? 'PASS ' : 'FAIL ') + ad + (k || ip === undefined ? '' : '\n    → ' + ip)); };
const dbYaz = sql => execFileSync('php', ['-r', '$p=new PDO("sqlite:".$argv[1]);$p->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);$p->exec($argv[2]);', db, sql]);
const istek = (get, post) => {
  const server = post ? { REQUEST_METHOD: 'POST', HTTP_X_REQUESTED_WITH: 'XMLHttpRequest', HTTP_ACCEPT: 'application/json' } : { REQUEST_METHOD: 'GET' };
  const spec = { dosya: 'palet_fisleri.php', get, post: post || {}, server, admin: true, uid: 1, sid: 'pf716' + process.pid, db, perms: ['reports.export', 'records.read'] };
  const s = execFileSync('php', [path.join(__dirname, '_palet_fisleri_istek.php')], { cwd: ROOT, maxBuffer: 64 * 1024 * 1024, env: { ...process.env, PF_T_SPEC: Buffer.from(JSON.stringify(spec)).toString('base64') } }).toString();
  const p = s.lastIndexOf('\n@@STOK@@'), r = JSON.parse(s.slice(p + 9)); r.govde = s.slice(0, p) + r.govde; return r;
};
const tercihYaz = t => dbYaz(`DELETE FROM kullanici_tercihleri; ${t ? `INSERT INTO kullanici_tercihleri (user_id, anahtar, deger, updated_at) VALUES (1, 'palet_fisleri.tablo', '${JSON.stringify(t)}', '2026-12-25')` : ''}`);
const olc = p => p.evaluate(() => {
  const t = document.getElementById('pfTable'), x0 = document.getElementById('pfTableWrap').getBoundingClientRect().left;
  const oku = tr => Array.from(tr.children).filter(c => getComputedStyle(c).display !== 'none').map(c => { const r = c.getBoundingClientRect(); return [c.dataset.col, Math.round(r.left - x0), Math.round(r.width)]; });
  return { bas: oku(t.tHead.rows[0]), satir: oku(t.tBodies[0].rows[0]), tum: Array.from(t.rows).every(r => Array.from(r.children).map(c => c.dataset.col).join() === Array.from(t.tHead.rows[0].children).map(c => c.dataset.col).join()), en: Math.round(t.getBoundingClientRect().width) };
});

(async () => {
  execFileSync('php', [path.join(__dirname, 'palet_fisleri_v612_smoke.php')], { cwd: ROOT, env: { ...process.env, STOK_E2E_DB: db, PF_E2E_KUR: '1' }, stdio: 'pipe' });
  for (let i = 0; i < 40; i++) dbYaz(`INSERT INTO loading_pallets (loading_record_id, kasa_adeti, brut_kg, dara_kg, net_kg, urun_cinsi, depo) SELECT MAX(id), ${i + 1}, 100, 10, 90, 'X', '' FROM loading_records`);
  const browser = await pw.chromium.launch();
  const hatalar = [], kayitlar = [];
  const ac = async (vp, dokunmatik, yerel) => {
    const ctx = await browser.newContext({ viewport: vp, locale: 'tr-TR', serviceWorkers: 'block', hasTouch: dokunmatik, isMobile: dokunmatik });
    if (yerel) await ctx.addInitScript(v => localStorage.setItem('asya.palet-fisleri.tablo.v2', v), JSON.stringify(yerel));
    const p = await ctx.newPage();
    p.on('pageerror', e => hatalar.push(e.message));
    let birak; const kapi = new Promise(r => { birak = r; }); p.birak = birak;
    await p.route('**/*', async r => {
      const u = new URL(r.request().url()), f = path.join(ROOT, u.pathname);
      if (u.pathname === '/palet_fisleri.php') {
        const post = r.request().method() === 'POST' ? Object.fromEntries([...r.request().postData().matchAll(/name="([^"]+)"\r\n\r\n([\s\S]*?)\r\n--/g)].map(m => [m[1], m[2]])) : null;
        const y = istek(Object.fromEntries(u.searchParams), post);
        if (post) kayitlar.push(post);
        return r.fulfill({ status: y.kod, contentType: /^\s*\{/.test(y.govde) ? 'application/json' : 'text/html; charset=utf-8', body: y.govde });
      }
      if (u.pathname.endsWith('/palet-fisleri.js')) await kapi;
      return u.pathname.startsWith('/assets/') && fs.existsSync(f) ? r.fulfill({ path: f }) : r.abort();
    });
    await p.goto('http://test.yerel/palet_fisleri.php', { waitUntil: 'commit' });
    await p.waitForSelector('#pfOzetDialog', { state: 'attached' });
    return p;
  };
  const calistir = async p => { p.birak(); await p.waitForFunction(() => document.querySelector('#pfTable .pf-rs') && document.querySelector('.pf-row-selected')); };
  const esit = (a, b) => JSON.stringify(a) === JSON.stringify(b);

  const TUM = { sebo_ref: 61, plt_dara: 75, urun: 222, amb_dara: 66, trn_sube: 140, yukleme_ref: 99, belge_no: 111, tarih: 95, islem: 101, islem_zaman: 133, kullanici: 144, sube: 87, parti_no: 177, palet_adi: 155, firma: 260, kasa_adi: 121, kasa_adeti: 64, brut_kg: 83, dara_kg: 71, net_kg: 85, mustahsil_ad: 166, aciklama1: 90, aciklama2: 92 };
  const SIRA = ['firma', 'net_kg', 'parti_no', 'belge_no', 'urun', 'brut_kg', 'tarih'];
  const eksik = { ...TUM }; delete eksik.yukleme_ref; delete eksik.trn_sube;
  const senaryolar = [
    ['tam kayıt', { genislik: TUM, sira: SIRA, gizli: ['sebo_ref', 'palet_adi'] }],
    ['eksik kayıt (iki yeni sütunun genişliği yok)', { genislik: eksik, sira: SIRA, gizli: [] }],
    ['kayıt yok (ilk kullanım)', null],
  ];
  try {
    dbYaz('CREATE TABLE IF NOT EXISTS kullanici_tercihleri (user_id INT NOT NULL, anahtar TEXT NOT NULL, deger TEXT NOT NULL, updated_at TEXT NOT NULL, PRIMARY KEY (user_id, anahtar))');
    for (const [vp, dok] of [[{ width: 1440, height: 900 }, false], [{ width: 1920, height: 950 }, false], [{ width: 390, height: 844 }, true]]) {
      for (const [ad, t] of senaryolar) {
        tercihYaz(t);
        const p = await ac(vp, dok);
        const once = await olc(p);
        if (process.env.PF_SHOT) { fs.mkdirSync(process.env.PF_SHOT, { recursive: true }); await p.screenshot({ path: path.join(process.env.PF_SHOT, `${vp.width}-${senaryolar.findIndex(s => s[0] === ad)}-ilk.png`) }); }
        await calistir(p);
        const sonra = await olc(p);
        if (process.env.PF_SHOT) await p.screenshot({ path: path.join(process.env.PF_SHOT, `${vp.width}-${senaryolar.findIndex(s => s[0] === ad)}-son.png`) });
        ok(`[${vp.width}] ${ad}: ilk görünen tablo ile son hâli birebir aynı`, esit(once, sonra), JSON.stringify(once.bas) + '\n    → ' + JSON.stringify(sonra.bas));
        ok(`[${vp.width}] ${ad}: başlık ile bütün satırlar aynı sırada`, once.tum && sonra.tum && esit(sonra.bas, sonra.satir));
        if (t) ok(`[${vp.width}] ${ad}: kayıtlı sıra, genişlik ve gizliler uygulanmış`, esit(once.bas.slice(0, SIRA.length).map(b => b[0]), SIRA) && once.bas.every(b => !t.genislik[b[0]] || b[2] === t.genislik[b[0]]) && !once.bas.some(b => t.gizli.includes(b[0])), JSON.stringify(once.bas));
        if (t && t.gizli.length && vp.width === 1440) {
          await p.dblclick('#pfTable th[data-col="firma"]');
          await p.click('#pfSutunHepsi');
          ok('gizli sütunlar pencereden yeniden açılır (sunucunun stili takılı kalmaz)', (await olc(p)).bas.length === 23 - (await p.evaluate(() => document.querySelector('th[data-col="mustahsil_ad"]') ? 0 : 1)));
          await p.waitForTimeout(900);
          await p.context().close();
          const p2 = await ac(vp, dok), o2 = await olc(p2); await calistir(p2);
          ok('değişiklik kaydedilir; sayfa yeniden açılınca ilk görünüm yeni hâl', kayitlar.length === 1 && o2.bas.some(b => b[0] === 'palet_adi') && esit(o2, await olc(p2)));
          const canli = await p2.evaluate(async () => { const g = document.getElementById('pfPage').dataset; return (await fetch(`palet_fisleri.php?canli=${g.canliIz}&canli_depo=${encodeURIComponent(g.canliDepo)}`)).text(); });
          ok('canlı yenileme izi sütun sırasından etkilenmez (değişiklik yoksa kısa yanıt)', canli === '{"ok":true,"ayni":true}', canli.slice(0, 200));
          await p2.context().close();
          continue;
        }
        await p.context().close();
      }
    }
    dbYaz('DROP TABLE kullanici_tercihleri');
    const p = await ac({ width: 1440, height: 900 }, false, { genislik: TUM, sira: SIRA, gizli: ['sebo_ref'] });
    await calistir(p);
    const s = await olc(p);
    ok('tercih tablosu kurulu değilse eskisi gibi tarayıcıdaki kayıt uygulanır', esit(s.bas.slice(0, SIRA.length).map(b => b[0]), SIRA) && s.bas.every(b => b[2] === TUM[b[0]]) && !s.bas.some(b => b[0] === 'sebo_ref'), JSON.stringify(s.bas));
  } catch (e) { fail++; console.log('FAIL istisna: ' + (e && e.stack || e)); }
  ok('sayfa hatası yok', hatalar.length === 0, hatalar.join('\n'));
  await browser.close();
  fs.rmSync(TMP, { recursive: true, force: true });
  console.log(`\n${n - fail} geçti, ${fail} kaldı`);
  process.exit(fail ? 1 : 0);
})();
