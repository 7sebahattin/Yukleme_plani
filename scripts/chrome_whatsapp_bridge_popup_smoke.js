'use strict';
// =========================================================
// scripts/chrome_whatsapp_bridge_popup_smoke.js
//
// Chrome eklentisi popup.js (v644 ÇOKLU ÜRÜN KALEMLERİ) — gerçek tarayıcıda davranış testi.
// Eklentiyi Chrome'da çalıştırmadan: popup.html dosyadan açılır, sahte `chrome.*` köprüsü enjekte edilir.
// Sunucu verisi SAHTE DEĞİL: scripts/chrome_whatsapp_bridge_popup_fixture.php gerçek cw_bridge_beyan_schema +
// cw_bridge_process_message çıktısını (bellek içi SQLite + sahte AI) üretir.
//
//   node scripts/chrome_whatsapp_bridge_popup_smoke.js     → çıkış kodu 0 = geçti
//
// Playwright + Chromium yoksa kendini ATLAR (çıkış 0), php yoksa da atlar.
// =========================================================
const fs = require('fs');
const path = require('path');
const { spawnSync } = require('child_process');

let chromium;
try {
  chromium = require(process.env.PW_PATH || 'playwright').chromium;
} catch (e) {
  try { chromium = require('/opt/node22/lib/node_modules/playwright').chromium; }
  catch (e2) {
    try { chromium = require('/opt/node-tools/node_modules/playwright').chromium; }
    catch (e3) {
      console.log('Playwright bulunamadi — popup davranis testi ATLANDI (hata degil).');
      process.exit(0);
    }
  }
}

const KOK = path.dirname(__dirname);
const POPUP = 'file://' + path.join(KOK, 'chrome-extension', 'asya-whatsapp-bridge', 'popup.html');

function fixture(arg) {
  const r = spawnSync('php', [path.join(__dirname, 'chrome_whatsapp_bridge_popup_fixture.php')].concat(arg ? [arg] : []), { encoding: 'utf8' });
  if (r.error || r.status !== 0) {
    console.log('php fixture uretilemedi — popup testi ATLANDI:', (r.error && r.error.message) || r.stderr.slice(0, 200));
    process.exit(0);
  }
  return JSON.parse(r.stdout);
}

let tests = 0;
let fails = 0;
function ok(label, cond, ek) {
  tests++;
  if (!cond) {
    fails++;
    console.error('FAIL:', label, ek === undefined ? '' : '→ ' + JSON.stringify(ek));
  }
}

// Sayfa içine sahte chrome.* köprüsü enjekte eder; arg = {schema, parse, raw}
function sahteChrome(arg) {
  window.__drafts = [];
  const handle = (msg) => {
    switch (msg.type) {
      case 'GET_AUTH_STATE':
        return { connected: true, baseUrl: 'https://asya.scai.tr', user: { display_name: 'Test Kullanıcı' }, permissions: {}, ai: { provider: 'groq' } };
      case 'GET_SCHEMA': return { ok: true, schema: arg.schema };
      case 'CONSUME_PENDING_PARSE':
        return { ok: true, pending: { ts: Date.now(), chat_name: 'Fixture Grup', chat_type: 'group',
          item: { client_id: 'c1', source_message_id: 'fx', sender_name: 'Kullanıcı A', message_timestamp: '11:00', raw_text: arg.raw } } };
      case 'PARSE_MESSAGE': return arg.parse;
      case 'CREATE_DRAFT':
        window.__drafts.push(JSON.parse(JSON.stringify(msg)));
        return { ok: true, declaration_id: 77, view_url: 'beyan_view.php?id=77' };
      default: return { ok: true };
    }
  };
  window.chrome = {
    runtime: {
      lastError: undefined,
      sendMessage(msg, cb) { setTimeout(() => cb(handle(msg)), 0); },
      onMessage: { addListener() {} }
    },
    tabs: { query: async () => [], sendMessage: async () => ({}) }
  };
}

async function sayfaAc(browser, arg, viewport) {
  const ctx = await browser.newContext({ viewport: viewport || { width: 460, height: 900 } });
  const page = await ctx.newPage();
  const errors = [];
  page.on('pageerror', (e) => errors.push(String(e)));
  await page.addInitScript(sahteChrome, arg);
  await page.goto(POPUP);
  await page.waitForSelector('#viewReview:not([hidden])', { timeout: 8000 });
  page._errors = errors;
  return page;
}

const val = (page, id) => page.$eval('#' + id, (e) => e.value);
const ro = (page, id) => page.$eval('#' + id, (e) => !!e.readOnly);
const cards = (page) => page.$$eval('#itemsList .item-card', (n) => n.length);

(async () => {
  const fx = fixture();
  const fxYok = fixture('kalem_tablosu_yok');
  ok('fixture: şema v2 + items_enabled=true', fx.schema.version === 'beyan-schema-v2' && fx.schema.items_enabled === true);
  ok('fixture: sunucu örnek mesajdan 3 kalem üretti', fx.multi.ai_result.items.length === 3);

  const browser = await chromium.launch();
  try {
    const argMulti = { schema: fx.schema, parse: fx.multi, raw: fx.ornek };

    // ── A. Çok ürünlü mesaj: 3 kalem kartı, salt-okunur toplam, canlı toplam, Ürün ekle / Kaldır ──
    let page = await sayfaAc(browser, argMulti);
    ok('A: 3 kalem kartı çizilir', (await cards(page)) === 3);
    ok('A: kalem 1 değerleri (NAR / HİCAZ / 4 / 576 / TAHTA / 3716 / 3328)',
      (await val(page, 'it_0_product_name')) === 'NAR' && (await val(page, 'it_0_product_variety')) === 'HİCAZ'
      && (await val(page, 'it_0_pallet_count')) === '4' && (await val(page, 'it_0_crate_count')) === '576'
      && (await val(page, 'it_0_crate_type')) === 'TAHTA' && (await val(page, 'it_0_gross_kg')) === '3716' && (await val(page, 'it_0_net_kg')) === '3328');
    ok('A: kalem 3 KAPYA BİBER / 20 palet, HKS ürün 101 seçili',
      (await val(page, 'it_2_product_name')) === 'KAPYA BİBER' && (await val(page, 'it_2_pallet_count')) === '20' && (await val(page, 'it_2_hks_urun_id')) === '101');
    ok('A: kalem 1 HKS ürün 103 seçili', (await val(page, 'it_0_hks_urun_id')) === '103');
    ok('A: üstteki tek ürün alanları toplam ve SALT OKUNUR (26 / 2800 / 17212 / 15018)',
      (await val(page, 'rf_pallet_count')) === '26' && (await val(page, 'rf_crate_count')) === '2800'
      && (await val(page, 'rf_gross_kg')) === '17212' && (await val(page, 'rf_net_kg')) === '15018'
      && (await val(page, 'rf_product_name')) === 'NAR + KAPYA BİBER'
      && (await ro(page, 'rf_pallet_count')) && (await ro(page, 'rf_net_kg')) && (await ro(page, 'rf_product_name')));
    ok('A: üstteki HKS ürün seçimi kalemli modda pasif', await page.$eval('#rf_hks_urun_id', (e) => e.disabled));
    const totTxt = await page.$eval('#itemsTotals', (e) => e.textContent);
    ok('A: canlı toplam şeridi Palet 26 · Kasa 2800 · Brüt 17212 · Net 15018',
      /Palet 26/.test(totTxt) && /Kasa 2800/.test(totTxt) && /Brüt 17212/.test(totTxt) && /Net 15018/.test(totTxt), totTxt);
    ok('A: çelişki uyarısı (kalemler mesaj metninden alındı) gösterilir', /mesaj metninden alındı/.test(await page.$eval('#reviewAlerts', (e) => e.textContent)));
    ok('A: "＋ Ürün ekle" düğmesi var', (await page.$$('#btnAddItem')).length === 1);

    // canlı toplam: kalem 2 net 1.700 (Türkçe binlik) → 15018 - 30
    await page.fill('#it_1_net_kg', '1.700');
    ok('A: kalem net değişince toplam canlı güncellenir (14988)', (await val(page, 'rf_net_kg')) === '14988' && /Net 14988/.test(await page.$eval('#itemsTotals', (e) => e.textContent)));
    // ürün ekle
    await page.click('#btnAddItem');
    ok('A: ＋ Ürün ekle → 4. kart', (await cards(page)) === 4);
    await page.fill('#it_3_product_name', 'limon');
    await page.fill('#it_3_pallet_count', '3');
    await page.fill('#it_3_net_kg', '900');
    ok('A: yeni kalem toplama katılır (palet 29, net 15888, ad "NAR + KAPYA BİBER + LİMON")',
      (await val(page, 'rf_pallet_count')) === '29' && (await val(page, 'rf_net_kg')) === '15888' && (await val(page, 'rf_product_name')) === 'NAR + KAPYA BİBER + LİMON');
    // kaldır
    await page.click('#itemsList .item-card:nth-child(4) .item-remove');
    ok('A: Kaldır → 3 kart, toplam geri döner (palet 26)', (await cards(page)) === 3 && (await val(page, 'rf_pallet_count')) === '26');
    // yatay taşma yok
    ok('A: yatay taşma yok (460px yan panel)', await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth + 1));
    ok('A: sayfa hatası yok', page._errors.length === 0, page._errors);
    await page.context().close();

    // ── A2. Hiç düzenlemeden onay: CREATE_DRAFT items gönderir ──
    page = await sayfaAc(browser, argMulti);
    await page.click('#btnApproveDraft');
    await page.waitForFunction(() => window.__drafts.length === 1);
    const d = await page.evaluate(() => window.__drafts[0]);
    ok('A2: CREATE_DRAFT items[3] gönderir', Array.isArray(d.items) && d.items.length === 3 && d.confirm === true);
    ok('A2: kalem 1 yükü doğru (string, KG tam sayı)',
      JSON.stringify(d.items[0]) === JSON.stringify({ product_name: 'NAR', product_variety: 'HİCAZ', hks_urun_id: '103', pallet_count: '4', crate_count: '576', crate_type: 'TAHTA', gross_kg: '3716', net_kg: '3328' }), d.items[0]);
    ok('A2: kalem 3 yükü doğru', d.items[2].product_name === 'KAPYA BİBER' && d.items[2].pallet_count === '20' && d.items[2].net_kg === '9960' && d.items[2].hks_urun_id === '101');
    ok('A2: fields toplamları 26 / 2800 / 17212 / 15018 + gönderici firma',
      d.fields.pallet_count === '26' && d.fields.crate_count === '2800' && d.fields.gross_kg === '17212' && d.fields.net_kg === '15018'
      && d.fields.product_name === 'NAR + KAPYA BİBER' && d.fields.sender_company_name === 'TEST İHRACAT A.Ş.', d.fields);
    ok('A2: kalemli modda fields.hks_urun_id gönderilmez (pasif alan)', !('hks_urun_id' in d.fields));
    ok('A2: başarı sonrası "Beyana Git" düğmesi', /Beyana Git/.test(await page.$eval('#btnApproveDraft', (e) => e.textContent)));
    await page.context().close();

    // ── B. Kontrol rozetleri kalem alanlarında ──
    const belirsiz = JSON.parse(JSON.stringify(fx.multi));
    belirsiz.ai_result.items[1].uncertain = ['hks_urun_id', 'net_kg'];
    page = await sayfaAc(browser, { schema: fx.schema, parse: belirsiz, raw: fx.ornek });
    ok('B: belirsiz kalem alanlarında "Kontrol" rozeti (2 adet, yalnız kalem 2)',
      (await page.$$eval('#itemsList .item-card:nth-child(2) .badge-amber', (n) => n.length)) === 2
      && (await page.$$eval('#itemsList .item-card:nth-child(1) .badge-amber', (n) => n.length)) === 0);
    ok('B: belirsiz alan sarı vurgulu', await page.$eval('#it_1_net_kg', (e) => e.parentElement.classList.contains('is-uncertain')));
    await page.fill('#it_1_net_kg', '1730');
    ok('B: kullanıcı düzeltince o alanın Kontrol rozeti kalkar', (await page.$$eval('#itemsList .item-card:nth-child(2) .badge-amber', (n) => n.length)) === 1);
    await page.context().close();

    // ── C. Kaldırarak tek ürüne dönüş: üst alanlar yeniden düzenlenebilir, items gönderilmez ──
    page = await sayfaAc(browser, argMulti);
    await page.click('#itemsList .item-card:nth-child(3) .item-remove');
    await page.click('#itemsList .item-card:nth-child(2) .item-remove');
    ok('C: 1 kaleme inince kart kalmaz, üst alanlar düzenlenebilir',
      (await cards(page)) === 0 && !(await ro(page, 'rf_pallet_count')) && !(await ro(page, 'rf_product_name')) && !(await page.$eval('#rf_hks_urun_id', (e) => e.disabled)));
    ok('C: kalan kalem üst alanlara yazıldı (NAR / HİCAZ / 4 / 3716)',
      (await val(page, 'rf_product_name')) === 'NAR' && (await val(page, 'rf_pallet_count')) === '4' && (await val(page, 'rf_gross_kg')) === '3716' && (await val(page, 'rf_hks_urun_id')) === '103');
    await page.click('#btnApproveDraft');
    await page.waitForFunction(() => window.__drafts.length === 1);
    ok('C: tek ürüne inince CREATE_DRAFT items göndermez', !('items' in (await page.evaluate(() => window.__drafts[0]))));
    await page.context().close();

    // ── D. Tek ürünlü mesaj: kart yok; ＋ Ürün ekle ilk kalemi üst alanlardan üretir ──
    const argTek = { schema: fx.schema, parse: fx.single, raw: 'tek urun' };
    page = await sayfaAc(browser, argTek);
    ok('D: tek ürünlü mesajda kalem kartı yok, üst alanlar düzenlenebilir',
      (await cards(page)) === 0 && !(await ro(page, 'rf_pallet_count')) && (await val(page, 'rf_product_name')) === 'DOMATES' && (await val(page, 'rf_hks_urun_id')) === '102');
    ok('D: toplam şeridi gizli', await page.$eval('#itemsTotals', (e) => e.hidden));
    await page.click('#btnAddItem');
    ok('D: ＋ Ürün ekle → 2 kart, kalem 1 = üst alanlar (DOMATES / 12 / 6400 / 5800 / HKS 102)',
      (await cards(page)) === 2 && (await val(page, 'it_0_product_name')) === 'DOMATES' && (await val(page, 'it_0_pallet_count')) === '12'
      && (await val(page, 'it_0_gross_kg')) === '6400' && (await val(page, 'it_0_hks_urun_id')) === '102' && (await val(page, 'it_1_product_name')) === '');
    ok('D: kalem 2 boşken toplam = kalem 1', (await val(page, 'rf_pallet_count')) === '12' && await ro(page, 'rf_pallet_count'));
    await page.fill('#it_1_product_name', 'nar');
    await page.fill('#it_1_pallet_count', '8');
    await page.fill('#it_1_gross_kg', '3.000');
    await page.fill('#it_1_net_kg', '2.800');
    ok('D: toplam 20 palet / 9400 brüt / 8600 net', (await val(page, 'rf_pallet_count')) === '20' && (await val(page, 'rf_gross_kg')) === '9400' && (await val(page, 'rf_net_kg')) === '8600');
    await page.click('#btnApproveDraft');
    await page.waitForFunction(() => window.__drafts.length === 1);
    const d2 = await page.evaluate(() => window.__drafts[0]);
    ok('D: 2 kalem gönderilir (Türkçe binlik olduğu gibi: sunucu çözer)', d2.items.length === 2 && d2.items[1].gross_kg === '3.000' && d2.items[1].product_name === 'nar', d2.items);
    await page.context().close();

    // ── E. Tek ürünlü mesajda onay: items YOK (eski akış) ──
    page = await sayfaAc(browser, argTek);
    await page.click('#btnApproveDraft');
    await page.waitForFunction(() => window.__drafts.length === 1);
    const d3 = await page.evaluate(() => window.__drafts[0]);
    ok('E: tek ürünlü onayda items anahtarı yok, fields tam', !('items' in d3) && d3.fields.product_name === 'DOMATES' && d3.fields.pallet_count === '12');
    await page.context().close();

    // ── F. Kalem tablosu KURULU DEĞİL (items_enabled=false): çok ürünlü arayüz kapalı, uyarı + toplamlar ──
    page = await sayfaAc(browser, { schema: fxYok.schema, parse: fxYok.multi, raw: fx.ornek });
    ok('F: items_enabled=false → kart ve "＋ Ürün ekle" yok', (await cards(page)) === 0 && (await page.$$('#btnAddItem')).length === 0);
    const warn = await page.$eval('#itemsBlock', (e) => e.textContent);
    ok('F: bulunan ürünler bilgi olarak listelenir + tablo kurulu değil uyarısı', /3 ürün bulundu/.test(warn) && /kurulu değil/.test(warn) && /KAPYA BİBER/.test(warn), warn);
    ok('F: üst alanlar toplam, düzenlenebilir', (await val(page, 'rf_pallet_count')) === '26' && !(await ro(page, 'rf_pallet_count')));
    await page.click('#btnApproveDraft');
    await page.waitForFunction(() => window.__drafts.length === 1);
    ok('F: items gönderilmez (net hata sunucuda, istemci sessizce kalem yollamaz)', !('items' in (await page.evaluate(() => window.__drafts[0]))));
    await page.context().close();

    // ── G. Eski sunucu şeması (items_enabled hiç yok) → çok ürünlü arayüz kapalı ──
    const eskiSema = JSON.parse(JSON.stringify(fx.schema));
    delete eskiSema.items_enabled;
    page = await sayfaAc(browser, { schema: eskiSema, parse: fx.single, raw: 'tek urun' });
    ok('G: eski sunucu şemasında "＋ Ürün ekle" gösterilmez', (await page.$$('#btnAddItem')).length === 0 && (await cards(page)) === 0);
    await page.context().close();

    // ── H. Dar ekran (mobil genişlik) ──
    page = await sayfaAc(browser, argMulti, { width: 360, height: 800 });
    ok('H: 360px genişlikte yatay taşma yok', await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth + 1));
    ok('H: kalem alanları tek sütun', await page.$eval('#itemsList .item-card .fields-grid', (g) => getComputedStyle(g).gridTemplateColumns.split(' ').length === 1));
    await page.context().close();
  } finally {
    await browser.close();
  }

  console.log(`chrome_whatsapp_bridge_popup_smoke.js: ${tests} test, ${fails} başarısız`);
  process.exit(fails === 0 ? 0 : 1);
})().catch((e) => { console.error(e); process.exit(1); });
