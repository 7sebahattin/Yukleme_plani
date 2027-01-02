// =========================================================
// scripts/cari_hks_smoke.js — v629 Cari Kayıt Kartları › "HKS Bildirim" sekmesi TARAYICI testi
//   node scripts/cari_hks_smoke.js      → çıkış 0 = geçti (Playwright yoksa ATLANIR)
//   CARI_SHOT=<klasör>                  → ekran görüntüleri (görsel inceleme; repoya konmaz)
// Gerçek PHP köprüsü (scripts/_cari_e2e_sunucu.js) + gerçek assets/cari.js; veri cari_ui_e2e_setup.php `hks` modu
// (kart 1 = VKN 1234567890; 4 eşleşen gönderim, 2 HKS firması, 2 tuzak kayıt). Canlı DB'ye dokunmaz.
// Denetlenen: sekme yalnız seçilince ?parca=hks ile BİR KEZ yüklenir · URL sekme=hks · satır tek satır (geniş panel) ·
//   tıklayınca firma + künyeler · firma çipi süzer · tazele/yeniden açılışta sekme korunur · 1440/1024/768/390 + koyu tema taşma yok ·
//   mobil özet ≥44px dokunma hedefi · yetkisiz rolde sekme yok.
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
const { baslat } = require('./_cari_e2e_sunucu.js');
const TMP = fs.mkdtempSync(path.join(os.tmpdir(), 'cari_hks_'));
const SHOT = process.env.CARI_SHOT || process.env.FATURA_SHOT || '';   // FATURA_SHOT: GitHub işi görüntüleri çıktı olarak saklar
let fail = 0, n = 0;
const ok = (ad, k, ip) => { n++; if (!k) fail++; console.log(ad.padEnd(96) + (k ? 'OK' : '*** FAIL' + (ip !== undefined ? '\n    → ' + ip : ''))); };
const bekle = ms => new Promise(r => setTimeout(r, ms));
const hatalar = [];

async function sayfa(browser, srv, vp, tema) {
  const ctx = await browser.newContext({ viewport: vp, locale: 'tr-TR', serviceWorkers: 'block', deviceScaleFactor: 1 });
  const p = await ctx.newPage();
  p.tema = tema;
  p.on('pageerror', e => hatalar.push('[' + vp.width + '] pageerror: ' + e.message));
  p.on('console', m => { if (m.type() === 'error' && !/^Failed to load resource/.test(m.text())) hatalar.push('[' + vp.width + '] console: ' + m.text()); });
  p.on('response', r => { if (r.status() >= 500) hatalar.push('[' + vp.width + '] HTTP ' + r.status() + ' ' + r.url()); });
  return p;
}
const tasma = p => p.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);

(async () => {
  const db = path.join(TMP, 'hks.sqlite');
  execFileSync('php', [path.join(__dirname, 'cari_ui_e2e_setup.php'), db, 'hks'], { cwd: ROOT, stdio: 'pipe' });
  const srv = await baslat({ db, sid: 'cariHks' });
  const browser = await pw.chromium.launch();
  const hksIstek = () => srv.istekler.filter(i => /parca=hks/.test(i.url)).length;
  try {
    // ── 1) Masaüstü 1440: tembel yükleme + tek satır + aç/kapa + firma süzgeci ──
    let p = await sayfa(browser, srv, { width: 1440, height: 900 });
    await p.goto(srv.url + '/cari_kartlari.php?id=1', { waitUntil: 'load' });
    ok('sekme şeridinde H.K.S. Bildirim var (8 SEBO sekmesi içinde)', (await p.$$eval('.ck-sekme-btn', l => l.map(e => e.textContent.trim()))).includes('H.K.S. Bildirim'));
    ok('ilk açılışta HKS verisi İSTENMEZ (yer tutucu, panel gizli)', hksIstek() === 0 && await p.$eval('#crPanelHks', e => e.getClientRects().length === 0 && e.hasAttribute('data-cr-hks-yukle') && !e.querySelector('.cari-hks-satir')));
    await p.click('#crSekmeHks');
    await p.waitForSelector('#crPanelHks .cari-hks-satir', { timeout: 8000 });
    ok('sekme seçilince ?parca=hks BİR KEZ istenir, panel görünür', hksIstek() === 1 && await p.$eval('#crPanelHks', e => !e.hidden && !e.hasAttribute('data-cr-hks-yukle')));
    ok('URL sekme=hks', /[?&]sekme=hks\b/.test(p.url()), p.url());
    ok('4 gönderim (tuzak kayıtlar YOK), yeni → eski', (await p.$$eval('.cari-hks-satir', l => l.map(e => e.dataset.id).join(','))) === 'g_a1,g_b1,g_a0,g_eski');
    ok('özet: 4 bildirim · 35.200 kg · 6 künye', (await p.$eval('[data-hks-say]', e => e.textContent)) === '4' && (await p.$eval('[data-hks-kg]', e => e.textContent)) === '35.200' && (await p.$eval('[data-hks-kunye]', e => e.textContent)) === '6');
    const ozetH = await p.$$eval('.cari-hks-ozet', l => l.map(e => Math.round(e.getBoundingClientRect().height)));
    ok('geniş panelde her gönderim TEK satır (özet ≤ 48px)', ozetH.every(h => h <= 48), ozetH.join(','));
    ok('başlık satırı görünür (Tarih · Tür · HKS firması …)', await p.$eval('.cari-hks-bas', e => getComputedStyle(e).display === 'grid'));
    const kesik = await p.$$eval('.cari-hks-ozet', l => l.flatMap(o => ['tarih', 'tur', 'plaka', 'fiyat', 'kg', 'rusum', 'kunye'].map(k => o.querySelector('.cari-hks-h--' + k)).filter(x => x.scrollWidth > x.clientWidth + 1).map(x => x.className.split('--')[1] + '=' + x.textContent.trim() + ' ' + x.scrollWidth + '>' + x.clientWidth)));
    ok('tek satırda tarih · tür · plaka · fiyat · kg · rüsum · künye KESİLMEDEN görünür; HKS firması satırda', kesik.length === 0 && await p.$eval('.cari-hks-h--firma', e => e.getBoundingClientRect().width >= 60), kesik.join(' | '));
    ok('satırlar kapalı başlar', await p.$$eval('.cari-hks-satir', l => l.every(e => !e.open)));
    await p.click('.cari-hks-satir[data-id="g_b1"] > summary');
    await bekle(150);
    const det = await p.$eval('.cari-hks-satir[data-id="g_b1"]', e => ({ acik: e.open, txt: e.querySelector('.cari-hks-detay').innerText, kunye: e.querySelectorAll('.cari-hks-kunyeler tbody tr').length, hata: e.querySelectorAll('.cari-hks-kunye--hata').length }));
    ok('tıklayınca açılır: HKS firması + bildirim türü + karşı taraf (ünvan, numara değil)', det.acik && /ÖRNEK HKS FİRMA B/.test(det.txt) && /Sevk Etme/.test(det.txt) && /ÖRNEK TARIM/i.test(det.txt) && !/1234567890/.test(det.txt), det.txt.slice(0, 200));
    ok('künye tablosu: 3 satır, 1 hatalı (Hata 108)', det.kunye === 3 && det.hata === 1 && /Hata 108/.test(det.txt));
    await p.click('.cari-hks-satir[data-id="g_b1"] > summary');
    ok('ikinci tıklama kapatır', !(await p.$eval('.cari-hks-satir[data-id="g_b1"]', e => e.open)));
    ok('eski kayıt (sonuç ayrıntısız) künye no ile görünür', await p.$eval('.cari-hks-satir[data-id="g_a0"]', e => /2073000000000000301/.test(e.innerHTML)));
    const sat = await p.$eval('.cari-hks-satir[data-id="g_a1"] > summary', e => ['parti', 'fiyat', 'rusum'].map(k => { const x = e.querySelector('.cari-hks-h--' + k); return getComputedStyle(x).display !== 'none' && x.getBoundingClientRect().width > 0 ? x.innerText.trim() : '(gizli)'; }).join('|'));
    ok('satırda görünür: parti no · birim fiyat · rüsum', sat === 'P-2026-77|18,50|1.896,25', sat);
    ok('açılan detayda parti no / birim fiyat / rüsum YOK (satıra taşındı)', await p.$eval('.cari-hks-satir[data-id="g_a1"] .cari-hks-bilgi', e => !/Parti no|Birim fiyat|Rüsum/i.test(e.innerText)));
    await p.selectOption('[data-hks-firma-sec]', 'ÖRNEK HKS FİRMA B');
    ok('firma süzgeci: yalnız FİRMA B satırı görünür, sayaç 1', (await p.$$eval('.cari-hks-satir', l => l.filter(e => !e.hidden).map(e => e.dataset.id).join(','))) === 'g_b1' && (await p.$eval('[data-hks-say]', e => e.textContent)) === '1');
    await p.selectOption('[data-hks-firma-sec]', '');
    ok('Tüm firmalar: 4 satır geri', (await p.$$eval('.cari-hks-satir', l => l.filter(e => !e.hidden).length)) === 4);
    // Süzgeç çubuğu: ürün / tarih / plaka + firma çipi birlikte; üstteki toplamlar YALNIZ görünenlerden
    const yil = new Date().getFullYear();
    const gorunen = () => p.$$eval('.cari-hks-satir', l => l.filter(e => !e.hidden).map(e => e.dataset.id).join(','));
    const ozet = () => p.$eval('#crPanelHks', e => ['say', 'kg', 'kunye', 'rusum'].map(k => e.querySelector('[data-hks-' + k + ']').textContent).join('|'));
    ok('süzgeç çubuğu görünür (Başlangıç · Bitiş · Firma · Ürün · Plaka · Parti no), Temizle gizli', await p.$eval('.cari-hks-suzgec', e => e.offsetHeight > 0 && !!e.querySelector('[data-hks-firma-sec]') && !!e.querySelector('[data-hks-parti]') && !!e.querySelector('[data-hks-bas]') && !!e.querySelector('[data-hks-bit]') && !!e.querySelector('[data-hks-urun]') && !!e.querySelector('[data-hks-plaka]')) && await p.$eval('[data-hks-temizle]', e => e.hidden));
    ok('başlangıç toplamları: 4 · 35.200 · 6 · 1.896,25', (await ozet()) === '4|35.200|6|1.896,25', await ozet());
    await p.selectOption('[data-hks-urun]', 'BİBER');
    ok('ürün = BİBER → yalnız g_b1; toplam 1 · 9.000 kg · 2 künye · 0,00', (await gorunen()) === 'g_b1' && (await ozet()) === '1|9.000|2|0,00', (await gorunen()) + ' ' + (await ozet()));
    ok('süzgeç bilgisi "Süzgeç: 1 / 4 bildirim" + Temizle görünür', (await p.$eval('[data-hks-suz-bilgi]', e => !e.hidden && e.textContent)) === 'Süzgeç: 1 / 4 bildirim' && await p.$eval('[data-hks-temizle]', e => !e.hidden));
    await p.click('[data-hks-temizle]');
    ok('Temizle: 4 satır + ilk toplamlar geri, Temizle gizlenir', (await gorunen()) === 'g_a1,g_b1,g_a0,g_eski' && (await ozet()) === '4|35.200|6|1.896,25' && await p.$eval('[data-hks-temizle]', e => e.hidden) && (await p.$eval('[data-hks-urun]', e => e.value)) === '');
    await p.fill('[data-hks-bas]', `${yil}-11-01`);
    ok('başlangıç 01.11 → g_a1, g_b1; 29.500 kg · 4 künye', (await gorunen()) === 'g_a1,g_b1' && (await ozet()) === '2|29.500|4|1.896,25', await ozet());
    await p.fill('[data-hks-bas]', ''); await p.fill('[data-hks-bit]', `${yil}-10-31`);
    ok('bitiş 31.10 → g_a0, g_eski; 5.700 kg · 2 künye', (await gorunen()) === 'g_a0,g_eski' && (await ozet()) === '2|5.700|2|0,00', await ozet());
    await p.fill('[data-hks-bas]', `${yil}-11-19`); await p.fill('[data-hks-bit]', `${yil}-11-01`);
    ok('ters aralık (başlangıç > bitiş) kendiliğinden düzelir → g_b1', (await gorunen()) === 'g_b1');
    await p.click('[data-hks-temizle]');
    await p.click('[data-hks-plaka]'); await p.keyboard.type('07 abc');
    ok('plaka "07 abc" (boşluk/küçük harf) → g_a1; kutu ASCII büyük harf', (await gorunen()) === 'g_a1' && (await p.$eval('[data-hks-plaka]', e => e.value)) === '07 ABC', await p.$eval('[data-hks-plaka]', e => e.value));
    await p.fill('[data-hks-plaka]', 'def202');
    ok('plaka "def202" (bitişik) → g_b1', (await gorunen()) === 'g_b1');
    await p.fill('[data-hks-plaka]', 'YOK999');
    ok('eşleşmeyen plaka: satır yok, toplam 0, "Seçili süzgeçlerde bildirim yok."', (await gorunen()) === '' && (await ozet()) === '0|0|0|0,00' && await p.$eval('.cari-hks-bos', e => !e.hidden && /süzgeç/.test(e.textContent)));
    await p.click('[data-hks-temizle]');
    await p.fill('[data-hks-parti]', 'p 2026');
    ok('parti no "p 2026" (boşluk/küçük harf) → g_a1; kutu ASCII büyük harf', (await gorunen()) === 'g_a1' && (await p.$eval('[data-hks-parti]', e => e.value)) === 'P 2026', await p.$eval('[data-hks-parti]', e => e.value));
    await p.click('[data-hks-temizle]');
    await p.selectOption('[data-hks-firma-sec]', 'ÖRNEK HKS FİRMA A'); await p.fill('[data-hks-bas]', `${yil}-10-01`);
    ok('firma A + başlangıç 01.10 birlikte → g_a1, g_a0; 24.700 kg · 3 künye', (await gorunen()) === 'g_a1,g_a0' && (await ozet()) === '2|24.700|3|1.896,25', await ozet());
    await p.click('[data-hks-temizle]');
    ok('Temizle firma seçimini de "Tüm firmalar"a alır', (await p.$eval('[data-hks-firma-sec]', e => e.value)) === '' && (await gorunen()) === 'g_a1,g_b1,g_a0,g_eski');
    await p.click('.cari-hks-satir[data-id="g_a0"] > summary'); await p.selectOption('[data-hks-urun]', 'DOMATES');
    ok('süzgeçle gizlenen açık satır kapanır', !(await p.$eval('.cari-hks-satir[data-id="g_a0"]', e => e.open)));
    await p.click('[data-hks-temizle]');
    ok('1440 taşma yok', (await tasma(p)) <= 0);
    if (SHOT) await p.screenshot({ path: path.join(SHOT, 'cari_hks_1440.png'), fullPage: false });
    // Genel Bilgiler'e dönüp yeniden HKS: ikinci istek YOK (panel yüklü kalır)
    await p.click('.ck-sekme-btn[data-ck-tab="genel"]'); await p.click('#crSekmeHks'); await bekle(200);
    ok('sekmeye dönüşte yeniden istek atılmaz', hksIstek() === 1);
    // Sayfa yeniden yüklenince (sekme=hks) panel sunucuda dolu gelir
    await p.reload({ waitUntil: 'load' });
    ok('?sekme=hks ile açılış: HKS seçili ve dolu (istemci isteği yok)', await p.$eval('#crSekmeHks', e => e.getAttribute('aria-selected') === 'true') && (await p.$$eval('.cari-hks-satir', l => l.length)) === 4 && hksIstek() === 1);
    // Klavye: Genel Bilgiler'den sağ ok → GÖRÜNEN sekmeler sırayla (SEBO ek tabloları yokken gizli Müşteri/Üretici atlanır)
    await p.click('.ck-sekme-btn[data-ck-tab="genel"]'); await p.focus('.ck-sekme-btn[data-ck-tab="genel"]');
    const gorunurSekme = await p.$$eval('.ck-sekme-btn', l => l.filter(e => !e.disabled && e.getClientRects().length).map(e => e.getAttribute('data-ck-tab')));
    const gezilen = [];
    for (let i = 0; i < gorunurSekme.indexOf('hks'); i++) { await p.keyboard.press('ArrowRight'); gezilen.push(await p.$eval('.ck-sekme-btn[aria-selected="true"]', e => (document.activeElement === e ? '' : 'odaksız:') + e.getAttribute('data-ck-tab'))); }
    ok('klavye (→) yalnız görünen sekmelerde gezer, odak seçili sekmede', gezilen.length > 0 && gezilen.join(',') === gorunurSekme.slice(1, gorunurSekme.indexOf('hks') + 1).join(','), gezilen.join(',') + ' ≠ ' + gorunurSekme.join(','));
    ok('klavye (→) ile HKS sekmesine geçilir', await p.$eval('#crSekmeHks', e => e.getAttribute('aria-selected') === 'true' && document.activeElement === e));
    // Kimliksiz kart: bilgilendirme
    await p.goto(srv.url + '/cari_kartlari.php?id=2&sekme=hks', { waitUntil: 'load' });
    ok('VKN/TCKN yok → "kimlik bilgisi yok" kartı', /VKN \/ TCKN bilgisi yok/.test(await p.$eval('#crPanelHks', e => e.textContent)));
    await p.close();

    // ── 1b) Yükleme hatası: "yükleniyor" yazısı kalmaz, hata söylenir; sekmeye yeniden basınca tekrar denenir ──
    {
      const q = await sayfa(browser, srv, { width: 1440, height: 900 });
      await q.goto(srv.url + '/cari_kartlari.php?id=1', { waitUntil: 'load' });
      await q.route('**/cari_kartlari.php?parca=hks*', r => r.fulfill({ status: 404, contentType: 'text/html', body: '<h1>yok</h1>' }));
      await q.click('#crSekmeHks');
      const hataGoruldu = await q.waitForFunction(() => { const e = document.querySelector('#crPanelHks .cari-hks-bekle'); return !!e && e.getClientRects().length > 0 && /yüklenemedi/.test(e.textContent); }, null, { timeout: 5000 }).then(() => true, () => false);
      ok('HKS yüklenemezse "yüklenemedi" mesajı görünür (hata gövdesi panele basılmaz)', hataGoruldu && !/<h1>yok/.test(await q.$eval('#ckPanelHks', e => e.innerHTML)));
      await q.unroute('**/cari_kartlari.php?parca=hks*');
      await q.click('#crSekmeHks');
      ok('sekmeye yeniden basınca tekrar denenir ve 4 gönderim gelir', await q.waitForFunction(() => document.querySelectorAll('#crPanelHks .cari-hks-satir').length === 4, null, { timeout: 8000 }).then(() => true, () => false));
      const pencereEn = () => q.$eval('.ck-pencere', e => Math.round(e.getBoundingClientRect().width));
      ok('kart penceresi 840px (ortak .pm-dialog 700px sınırı uygulanmaz)', (await pencereEn()) === 840, await pencereEn());
      await q.click('.ck-pencere [data-pencere="buyut"]'); await bekle(200);
      ok('Büyüt → pencere tüm ekranı kaplar; gönderimler yine tek satır', (await pencereEn()) === 1440 && await q.$$eval('.cari-hks-ozet', l => l.length === 4 && l.every(e => e.getBoundingClientRect().height <= 48)), await pencereEn());
      await q.close();
    }

    // ── 2) Diğer genişlikler + koyu tema ──
    for (const [w, h, tema] of [[1024, 800], [768, 1000], [390, 844], [390, 844, 'dark'], [1440, 900, 'dark']]) {
      const q = await sayfa(browser, srv, { width: w, height: h }, tema);
      await q.goto(srv.url + '/cari_kartlari.php?id=1&sekme=hks', { waitUntil: 'load' });
      if (tema === 'dark') { await q.evaluate(() => document.documentElement.setAttribute('data-theme', 'dark')); await bekle(100); }
      await q.click('.cari-hks-satir[data-id="g_a1"] > summary'); await bekle(150);
      const et = w + (tema ? ' ' + tema : '');
      const sz = await q.$$eval('.cari-hks-suzgec input, .cari-hks-suzgec select', l => l.map(e => { const r = e.getBoundingClientRect(); return { h: Math.round(r.height), ic: r.left >= 0 && r.right <= document.documentElement.clientWidth + 1, fs: parseFloat(getComputedStyle(e).fontSize) }; }));
      const asgari = w >= 1024 ? 32 : 44;   // masaüstü: Ekstre süzgeciyle aynı sıkı ölçü; dokunmatik: ≥44
      ok(`${et}: süzgeç kutuları ekranda, ≥${asgari}px` + (w < 768 ? ', yazı 16px (iOS yakınlaştırmaz)' : ''), sz.length === 6 && sz.every(x => x.ic && x.h >= asgari && (w >= 768 || x.fs >= 16)), JSON.stringify(sz));
      ok(`${et}: taşma yok (satır açıkken)`, (await tasma(q)) <= 0);
      const m = await q.$$eval('.cari-hks-ozet', l => l.map(e => e.getBoundingClientRect()).map(r => ({ h: Math.round(r.height), w: Math.round(r.width) })));
      ok(`${et}: özet satırı dokunma hedefi ≥44px`, m.every(x => x.h >= 44), JSON.stringify(m));
      const kt = await q.$eval('.cari-hks-satir[data-id="g_a1"] .cari-hks-kunyeler', e => { const r = e.getBoundingClientRect(); return r.right <= document.documentElement.clientWidth + 1 && r.width > 0; });
      ok(`${et}: künye tablosu ekran içinde`, kt);
      if (w < 680) ok(`${et}: dar ekranda başlık satırı gizli, kg görünür`, await q.$eval('.cari-hks-bas', e => getComputedStyle(e).display === 'none') && await q.$eval('.cari-hks-h--kg', e => e.getBoundingClientRect().width > 0));
      if (tema === 'dark') ok(`${et}: koyu temada satır zemini koyu`, await q.$eval('.cari-hks-liste', e => { const c = getComputedStyle(e).backgroundColor.match(/\d+/g).map(Number); return c[0] + c[1] + c[2] < 300; }));
      if (SHOT) await q.screenshot({ path: path.join(SHOT, 'cari_hks_' + w + (tema ? '_' + tema : '') + '.png'), fullPage: false });
      await q.close();
    }
    // ── 2b) Kısa masaüstü ekran: satırlar açılınca liste KENDİ içinde kayar, en alttaki satıra ulaşılır ──
    for (const [w, h] of [[1440, 640], [1100, 640]]) {
      const q = await sayfa(browser, srv, { width: w, height: h });
      await q.goto(srv.url + '/cari_kartlari.php?id=1&sekme=hks', { waitUntil: 'load' });
      await q.$$eval('.cari-hks-satir', l => l.forEach(e => { e.open = true; }));
      await bekle(150);
      const k = await q.$eval('#crPanelHks .cari-hks-liste', e => ({ sh: e.scrollHeight, ch: e.clientHeight, oy: getComputedStyle(e).overflowY }));
      ok(`${w}×${h}: tüm satırlar açıkken liste kendi içinde kayar (overflow-y auto, içerik > görünen)`, k.oy === 'auto' && k.sh > k.ch + 20, JSON.stringify(k));
      const sinir = await q.$eval('#crPanelHks .cari-hks-liste', e => { const dk = e.closest('.ck-detay-ic'); if (dk) dk.scrollTop = dk.scrollHeight; const r = e.getBoundingClientRect(); return r.bottom <= innerHeight + 1; });
      ok(`${w}×${h}: liste pencere ve ekran içinde biter`, sinir);
      await q.$eval('.cari-hks-satir[data-id="g_eski"] .cari-hks-kunyeler', e => e.scrollIntoView({ block: 'end' }));
      await bekle(100);
      const son = await q.$eval('.cari-hks-satir[data-id="g_eski"] .cari-hks-kunyeler', e => { const r = e.getBoundingClientRect(); const hit = document.elementFromPoint(r.left + 20, r.bottom - 8); return !!hit && e.contains(hit); });
      ok(`${w}×${h}: en alttaki satırın künye tablosuna kaydırılıp ulaşılır (elementFromPoint)`, son);
      const bas = await q.$eval('#crPanelHks .cari-hks-bas', e => { if (getComputedStyle(e).display === 'none') return 'gizli'; const r = e.getBoundingClientRect(), l = e.parentElement.getBoundingClientRect(); return Math.abs(r.top - l.top) <= 2 ? 'yapisik' : 'kaydi'; });
      ok(`${w}×${h}: başlık satırı kaydırınca üstte yapışık kalır (geniş panel)`, bas === 'yapisik' || bas === 'gizli', bas);
      if (SHOT) await q.screenshot({ path: path.join(SHOT, 'cari_hks_kaydir_' + w + '.png'), fullPage: false });
      await q.close();
    }
  } finally {
    await browser.close();
    await srv.kapat();
  }
  // ── 3) Yetkisiz rol (Cari Kartları açık, ui.cari.hks_bildirim kapalı) ──
  const srv2 = await baslat({ db, sid: 'cariHks2', admin: false, perms: ['muhasebe.cari_kartlari.read'] });
  const b2 = await pw.chromium.launch();
  try {
    const p = await sayfa(b2, srv2, { width: 1440, height: 900 });
    await p.goto(srv2.url + '/cari_kartlari.php?id=1&sekme=hks', { waitUntil: 'load' });
    ok('yetkisiz rol: #crSekmeHks ve #crPanelHks YOK, sekme=hks Genel Bilgiler\'e düşer', !(await p.$('#crSekmeHks')) && !(await p.$('#crPanelHks')) && await p.$eval('.ck-sekme-btn[data-ck-tab="genel"]', e => e.getAttribute('aria-selected') === 'true'));
    const r = await p.evaluate(u => fetch(u, { headers: { 'X-Requested-With': 'fetch' } }).then(x => x.status), srv2.url + '/cari_kartlari.php?id=1&parca=hks');
    ok('yetkisiz rol: ?parca=hks → 403', r === 403, r);
  } finally { await b2.close(); await srv2.kapat(); }

  const h = hatalar.filter(x => !/403/.test(x));
  ok('konsol/sayfa hatası yok', h.length === 0, h.join(' | '));
  console.log(`\n${n - fail}/${n} geçti`);
  process.exit(fail ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
