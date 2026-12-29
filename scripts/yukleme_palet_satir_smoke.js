// =========================================================
// scripts/yukleme_palet_satir_smoke.js — v767: Yükleme Planları ▸ alt palet listesinde satıra tıklayınca düzenleme penceresi listenin üstünde açılır
//   node scripts/yukleme_palet_satir_smoke.js   → çıkış 0 = geçti (Playwright yoksa ATLANIR; gerçek PHP + gerçek JS, uydurma veri)
// Kapsam: numara bağlantı değil, satır tıklanır · pencere listeden çıkmadan açılır · kaydet → alt liste ve üst satır yenilenir · Esc / İptal ·
//   Enter · fişsiz satır nedenini yazar · oturum kapandıysa ekran kilitlenmez · koyu tema · telefon · alt özet kartları yok.
// Örnek veri: yukleme_dugme_v686_smoke.php
// =========================================================
'use strict';
const fs = require('fs'), os = require('os'), path = require('path');
const { execFileSync } = require('child_process');
let pw;
for (const y of [process.env.PW_PATH || 'playwright', '/opt/node-tools/node_modules/playwright', '/opt/node22/lib/node_modules/playwright']) { try { pw = require(y); break; } catch (e) { /* sıradaki yol */ } }
if (!pw) { console.log('Playwright bulunamadi — test ATLANDI (hata degil).'); process.exit(0); }
const ROOT = path.resolve(__dirname, '..');
const TMP = fs.mkdtempSync(path.join(os.tmpdir(), 'yps767_'));
const db = path.join(TMP, 'v.sqlite');
let n = 0, fail = 0;
const ok = (ad, k, ip) => { n++; if (!k) fail++; console.log((k ? 'PASS ' : 'FAIL ') + ad + (k || ip === undefined ? '' : ' :: ' + JSON.stringify(ip))); };
const PERMS = ['records.read', 'records.edit', 'records.loading.read', 'records.loading.edit', 'reports.export'];
const php = (dosya, get, post) => {
  const spec = { dosya, get, post: post || {}, server: { REQUEST_METHOD: post ? 'POST' : 'GET' }, admin: true, uid: 1, sid: 'yps767' + process.pid, db, perms: PERMS, on_yukle: ['role_data_scope.php'] };
  const s = execFileSync('php', [path.join(__dirname, '_cari_istek.php')], { cwd: ROOT, maxBuffer: 64 * 1024 * 1024, env: { ...process.env, CARI_T_SPEC: Buffer.from(JSON.stringify(spec)).toString('base64') } }).toString();
  const p = s.lastIndexOf('\n@@CARI@@'), r = JSON.parse(s.slice(p + 9)); r.govde = s.slice(0, p) + r.govde; return r;
};
/** a[0][b]=c alanlarını iç içe nesneye çevirir (PHP $_POST gibi). */
const alanlar = q => { const o = {}; for (const [k, v] of q) { const y = k.replace(/\]/g, '').split('['); let h = o; y.slice(0, -1).forEach(a => { h = h[a] = h[a] || {}; }); h[y[y.length - 1]] = v; } return o; };

(async () => {
  execFileSync('php', [path.join(__dirname, 'yukleme_dugme_v686_smoke.php')], { env: { ...process.env, CARI_E2E_DB: db }, stdio: 'ignore' });
  const b = await pw.chromium.launch();
  let oturum = true, kayit = [];
  const ac = async (w, h, koyu, dokun) => {
    const c = await b.newContext({ viewport: { width: w, height: h }, colorScheme: koyu ? 'dark' : 'light', hasTouch: !!dokun });
    const p = await c.newPage();
    p.setDefaultTimeout(20000); p.hatalar = [];
    p.on('pageerror', e => p.hatalar.push(e.message));
    await p.route('**/*', async r => {
      const rq = r.request(), u = new URL(rq.url()), ad = u.pathname.slice(1);
      if (u.hostname !== 'test.yerel') return r.abort();
      if (ad.startsWith('assets/')) { const y = path.join(ROOT, ad); return fs.existsSync(y) ? r.fulfill({ path: y }) : r.abort(); }
      if (!/^(records|yukleme_palet_pencere|yukleme_palet_kaydet)\.php$/.test(ad)) return r.fulfill({ contentType: 'text/html', body: '<h1>' + ad + '</h1>' });
      if (!oturum && ad === 'yukleme_palet_pencere.php') return r.fulfill({ contentType: 'text/html', body: '<h1>Giriş</h1>' });
      let post = null;
      if (rq.method() === 'POST') {
        const g = await new Response(rq.postDataBuffer(), { headers: { 'content-type': rq.headers()['content-type'] } }).formData();
        post = { ...alanlar(g.entries()), csrf: 'test-csrf-belirteci' }; kayit.push(post);
      }
      const y = php(ad, alanlar(u.searchParams.entries()), post);
      const js = ad === 'yukleme_palet_kaydet.php' || u.searchParams.has('detay') || u.searchParams.has('canli');
      return r.fulfill({ status: y.kod, contentType: js ? 'application/json; charset=utf-8' : 'text/html; charset=utf-8', body: y.govde || y.hata || '' });
    });
    await p.goto('http://test.yerel/records.php');
    return p;
  };
  const altListe = async p => { await p.locator('tr[data-record-id="s904"] .rec-exp-btn').click(); await p.locator('.rec-palet-satir').first().waitFor(); };
  const cerceve = p => p.frameLocator('.rec-palet-cerceve');
  const cekim = async (p, ad) => { if (process.env.YPS_CEKIM) await p.screenshot({ path: path.join(process.env.YPS_CEKIM, ad + '.png') }); };

  for (const [w, h, koyu] of [[1440, 900, false], [1440, 900, true], [390, 844, false]]) {
    const ek = `${w}px${koyu ? ' koyu' : ''}: `, p = await ac(w, h, koyu, w < 500);
    ok(ek + 'alt özet kartları yok', await p.locator('.pf-kart, #recOzet').count() === 0);
    await altListe(p);
    await cekim(p, `liste_${w}${koyu ? '_koyu' : ''}`);
    const satir = p.locator('.rec-palet-satir', { hasText: '1101' });
    ok(ek + 'üç palet satırı tıklanır, içlerinde bağlantı yok, imleç el', await p.locator('.rec-palet-satir').count() === 3 && await p.locator('.rec-detail-row a').count() === 0
      && await satir.locator('td').first().evaluate(e => getComputedStyle(e).cursor) === 'pointer');
    const brut = satir.locator('td').nth(await p.locator('.rec-sebo-palet-tablo thead th').evaluateAll(t => t.findIndex(x => /Brüt/.test(x.textContent))));
    await brut.click();
    await p.locator('.rec-palet-cerceve.is-hazir').waitFor();
    ok(ek + 'satırın herhangi bir hücresi pencereyi listenin üstünde açar', p.url() === 'http://test.yerel/records.php' && await cerceve(p).locator('#pmOverlay').isVisible() && /1101/.test(await cerceve(p).locator('#pmTitle').textContent()), await cerceve(p).locator('#pmTitle').textContent());
    await p.waitForTimeout(200);
    const px = await p.screenshot({ clip: { x: 0, y: 0, width: 1, height: 1 } });
    ok(ek + 'arka plan saydam (altta liste görünür)', px.length > 0 && await p.locator('.rec-palet-cerceve').evaluate(f => { const g = f.contentWindow; return g.getComputedStyle(g.document.body).backgroundColor === 'rgba(0, 0, 0, 0)' && g.getComputedStyle(g.document.documentElement).backgroundColor === 'rgba(0, 0, 0, 0)'
      && g.getComputedStyle(g.document.documentElement).colorScheme === getComputedStyle(document.documentElement).colorScheme; }));
    const kt = await cerceve(p).locator('.pm-dialog').boundingBox();
    ok(ek + 'pencere ekrana sığar, telefonda kutular 16px', kt.x >= 0 && kt.x + kt.width <= w + 1 && (w > 500 || await cerceve(p).locator('#pmBrutKg').evaluate(e => parseFloat(getComputedStyle(e).fontSize)) >= 16), kt);
    await cekim(p, `pencere_${w}${koyu ? '_koyu' : ''}`);

    await cerceve(p).locator('#pmCancel').click();
    await p.locator('.rec-palet-cerceve').waitFor({ state: 'detached' });
    ok(ek + 'İptal pencereyi kapatır, alt liste açık kalır, seçim satırda', await p.locator('.rec-palet-satir').count() === 3 && await satir.evaluate(e => e === document.activeElement));

    await satir.press('Enter');
    await p.locator('.rec-palet-cerceve.is-hazir').waitFor();
    ok(ek + 'satırda Enter da pencereyi açar', p.url().endsWith('/records.php'));
    const yeni = String(900 + w % 100 + (koyu ? 1 : 0) + 7), once = kayit.length;
    await cerceve(p).locator('#pmBrutKg').fill(yeni);
    await cerceve(p).locator('#pmSave').click();
    await p.locator('.rec-palet-cerceve').waitFor({ state: 'detached' });
    await p.waitForFunction(y => [...document.querySelectorAll('.rec-palet-satir')].some(t => t.textContent.includes(y)), yeni);
    ok(ek + 'Kaydet yalnız o paleti gönderir; pencere kapanır, alt liste yeni brütle yenilenir, sayfa yeniden açılmaz', kayit.length === once + 1 && Object.keys(kayit[once].pallets).length === 1 && kayit[once].cerceve === '1'
      && /güncellendi/.test(await p.locator('#recStatus').textContent()), [kayit.length - once, await p.locator('#recStatus').textContent()]);

    await p.locator('.rec-palet-satir').nth(2).click();
    await p.locator('.rec-palet-cerceve.is-hazir').waitFor();
    ok(ek + 'fişsiz satır sessiz kalmaz, nedeni yazar', /palet fişinden gelmiyor/.test(await cerceve(p).locator('.rec-pencere-neden').textContent()));
    await cekim(p, `neden_${w}${koyu ? '_koyu' : ''}`);
    await p.keyboard.press('Escape');
    await p.locator('.rec-palet-cerceve').waitFor({ state: 'detached' });
    ok(ek + 'Esc kapatır; sayfa yana taşmaz, JS hatası yok', !p.hatalar.length && await p.evaluate(() => document.documentElement.scrollWidth <= innerWidth), p.hatalar);
    if (w > 500 && !koyu) {
      oturum = false;
      await p.locator('.rec-palet-satir').first().click();
      await p.waitForFunction(() => !document.querySelector('.rec-palet-cerceve'));
      ok('pencere yüklenemezse çerçeve ekranı kilitlemez, durum satırı söyler', /açılamadı/.test(await p.locator('#recStatus').textContent()));
      oturum = true;
      await p.locator('tr[data-record-id="s904"] .rec-exp-btn').click();
      await p.locator('tr[data-record-id="s904"] td[data-col="tarih"]').click();
      ok('üst satırda tek tık yalnız seçer', await p.locator('.rec-palet-cerceve').count() === 0 && p.url().endsWith('/records.php'));
    }
    await p.context().close();
  }
  await b.close();
  fs.rmSync(TMP, { recursive: true, force: true });
  console.log(`\n${n - fail} geçti, ${fail} kaldı`);
  process.exit(fail ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
