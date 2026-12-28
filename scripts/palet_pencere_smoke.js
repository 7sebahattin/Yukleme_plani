// =========================================================
// scripts/palet_pencere_smoke.js — v700: Kayıt Görünümü'nde (record_view.php?sebo=) palet fişi satırından açılan düzenleme penceresi
//   node scripts/palet_pencere_smoke.js   (örnek veri: yukleme_dugme_v686_smoke.php; sayfa: tasarim_render.php; kayıt isteği yakalanır, sunucuya gitmez)
// Kapsam: satır/numara tıklaması · alan sırası ve hizası · yazarak arama · dara/net · Size/Cinsi korunur · koyu tema kutu renkleri · hata pencerede kalır · Esc.
// =========================================================
'use strict';
const { chromium } = require('playwright');
const { execFileSync } = require('child_process');
const fs = require('fs'), os = require('os'), path = require('path');
const kok = path.resolve(__dirname, '..');
const dizin = fs.mkdtempSync(path.join(os.tmpdir(), 'palet-pencere-'));
const env = Object.assign({}, process.env, { CARI_E2E_DB: path.join(dizin, 'v.sqlite') });
let gecti = 0, kaldi = 0;
const ok = (ad, kosul, ek) => { kosul ? gecti++ : kaldi++; console.log((kosul ? 'PASS ' : 'FAIL ') + ad + (kosul || ek === undefined ? '' : ' :: ' + JSON.stringify(ek))); };

(async () => {
  execFileSync('php', [path.join(__dirname, 'yukleme_dugme_v686_smoke.php')], { env, stdio: 'ignore' });
  execFileSync('php', [path.join(__dirname, 'tasarim_render.php'), dizin, 'record_view.php', '{"sebo":"904"}', 'record_view.php', '{"sebo":"905"}', 'record_edit.php', '{"id":"3"}'], { env, stdio: 'ignore' });
  const html = f => fs.readFileSync(path.join(dizin, f), 'utf8').replace(/<base href="[^"]*">/, '<base href="http://test.yerel/">');
  const b = await chromium.launch();
  const ac = async (dosya, w, h, koyu) => {
    const p = await b.newPage({ viewport: { width: w, height: h } });
    p.setDefaultTimeout(5000);
    p.istek = []; p.hatalar = [];
    p.on('pageerror', e => p.hatalar.push(e.message));
    p.yanit = { ok: false, hata: 'Örnek sunucu hatası.' };
    await p.route('**/*', r => {
      const u = new URL(r.request().url());
      if (u.pathname === '/sayfa') return r.fulfill({ contentType: 'text/html; charset=utf-8', body: html(dosya) });
      if (u.pathname.endsWith('yukleme_palet_kaydet.php')) { p.istek.push(r.request().postData()); return r.fulfill({ contentType: 'application/json', body: JSON.stringify(p.yanit) }); }
      const yerel = path.join(kok, u.pathname);
      return u.pathname.startsWith('/assets/') && fs.existsSync(yerel) ? r.fulfill({ path: yerel }) : r.abort();
    });
    await p.goto('http://test.yerel/sayfa');
    if (koyu) await p.evaluate(() => { document.documentElement.dataset.theme = 'dark'; });
    return p;
  };
  const kutu = (p, id) => p.locator(`#${id} + .arama-kutu`);
  const yer = (p, sec) => p.locator(sec).evaluate(e => { const r = e.getBoundingClientRect(); return { x: r.left, y: r.top, b: r.bottom, s: r.right }; });

  for (const [w, h, koyu] of [[1440, 900, false], [390, 844, true]]) {
    const ad = `${w}px${koyu ? ' koyu' : ''}: `;
    const p = await ac('record_view_sebo_904.html', w, h, koyu);
    await p.locator('[data-palet-sec]:visible a').first().click();
    await p.waitForTimeout(350);
    ok(ad + 'palet fişi numarasına tıklayınca başka sayfaya gitmeden pencere açılır', p.url().endsWith('/sayfa') && await p.locator('#pmOverlay').isVisible() && /^Palet Fişi 1102 Düzenle$/.test(await p.locator('#pmTitle').textContent()));
    ok(ad + 'Cinsi ve Size kutusu yok', !/Cinsi|Size/.test((await p.locator('.pm-palet .pm-label > span').allTextContents()).filter(x => !/^Kasa Cinsi/.test(x)).join()));
    const [no, depo, tip, kasa, urun] = [await yer(p, '#pmPaletNo'), await yer(p, '#pmDepo + .arama-kutu'), await yer(p, '#pmPaletTipi + .arama-kutu'), await yer(p, '#pmKasaCinsi + .arama-kutu'), await yer(p, '#pmUrunCinsi + .arama-kutu')];
    const t = [await yer(p, '#pmKasaAdeti'), await yer(p, '#pmBrutKg'), await yer(p, '#pmDara'), await yer(p, '#pmNet')];
    const ayni = (x, y) => Math.abs(x - y) < 1.5;
    ok(ad + 'sıra: Palet No + Depo / Palet Tipi + Kasa Cinsi / Ürün tek satır / Kasa Adeti · Brüt · Dara · Net tek satır', ayni(no.y, depo.y) && no.x < depo.x && ayni(tip.y, kasa.y) && tip.x < kasa.x && tip.y > no.b && urun.y > tip.b
      && ayni(urun.x, no.x) && ayni(urun.s, depo.s) && t.every(k => ayni(k.y, t[0].y) && ayni(k.b, t[0].b)) && t[0].x < t[1].x && t[1].x < t[2].x && t[2].x < t[3].x && t[0].y > urun.b, { no, depo, tip, kasa, urun, t });
    if (koyu) {
      const r = await p.evaluate(() => ['pmPaletNo', 'pmKasaAdeti', 'pmBrutKg', 'pmDara', 'pmNet'].map(id => getComputedStyle(document.getElementById(id)).backgroundColor)
        .concat([...document.querySelectorAll('.pm-palet .arama-kutu')].map(e => getComputedStyle(e).backgroundColor)));
      ok(ad + 'kutu zeminlerinin hepsi koyu', r.every(c => (c.match(/\d+/g) || []).slice(0, 3).every(n => +n < 90)), r);
    }
    await kutu(p, 'pmDepo').click();
    ok(ad + 'kutuya tıklayınca tüm liste açılır', await p.locator('#pmDepo ~ .arama-liste li').count() === await p.locator('#pmDepo option:not([value=""])').count());
    await p.keyboard.press('Escape');
    ok(ad + 'Esc yalnız listeyi kapatır', await p.locator('#pmOverlay').isVisible() && !await p.locator('#pmDepo ~ .arama-liste').isVisible());
    // Ürün listesine ikinci ürün ekle ve Türkçe harfsiz ara
    await p.evaluate(() => { const s = document.getElementById('pmUrunCinsi'); s.add(new Option('ÜZÜM SULTANİ', 'ÜZÜM SULTANİ')); });
    await kutu(p, 'pmUrunCinsi').fill('uzum sul');
    ok(ad + 'yazınca süzülür (Türkçe harf farkı aranmaz)', (await p.locator('#pmUrunCinsi ~ .arama-liste li').allTextContents()).join() === 'ÜZÜM SULTANİ');
    const l = await yer(p, '#pmUrunCinsi ~ .arama-liste');
    ok(ad + 'liste ekrandan taşmaz', l.x >= 0 && l.s <= w && l.b <= h, l);
    await p.keyboard.press('Enter');
    ok(ad + 'Enter seçer', await p.locator('#pmUrunCinsi').evaluate(e => e.value) === 'ÜZÜM SULTANİ' && await kutu(p, 'pmUrunCinsi').inputValue() === 'ÜZÜM SULTANİ');
    await kutu(p, 'pmUrunCinsi').fill('olmayan');
    await p.locator('#pmPaletNo').click();
    ok(ad + 'eşleşmeyen metin seçimi bozmaz, kutu seçili değere döner', await kutu(p, 'pmUrunCinsi').inputValue() === 'ÜZÜM SULTANİ');
    await kutu(p, 'pmPaletTipi').fill('');
    await p.locator('#pmPaletNo').click();
    ok(ad + 'zorunlu alanda kutuyu boşaltmak seçimi silmez', await p.locator('#pmPaletTipi').evaluate(e => e.value) !== '' && await kutu(p, 'pmPaletTipi').inputValue() !== '');
    await p.locator('#pmKasaAdeti').fill('40');
    await p.locator('#pmBrutKg').fill('800');
    ok(ad + 'dara ve net canlı (40 × 1,8 + 25 = 97 → 703)', await p.locator('#pmDara').textContent() === '97' && await p.locator('#pmNet').textContent() === '703');
    await p.locator('#pmAddMaterial').click();
    await p.locator('#pmMatTbody .mat-pick-name + .arama-kutu').first().fill('kose');
    await p.keyboard.press('Enter');
    ok(ad + 'ek malzeme aynı düğmeyle açılır, adı da yazarak seçilir', (await p.locator('#pmMaterialsList').textContent()).includes('KÖŞEBENT × 1'));
    ok(ad + 'pencere yatay taşmaz', await p.locator('.pm-palet .pm-body').evaluate(e => e.scrollWidth <= e.clientWidth));
    await p.locator('#pmSave').click();
    await p.locator('#pmHata').waitFor({ state: 'visible' });
    const g = p.istek[0] || '';
    const deger = k => (g.match(new RegExp(`name="pallets\\[1\\]${k.replace(/[[\]]/g, '\\$&')}"\\r\\n\\r\\n([^\\r]*)`)) || [])[1];
    ok(ad + 'yalnız bu palet gönderilir', !g.includes('pallets[2]') && deger('[kasa_adeti]') === '40' && deger('[brut_kg]') === '800' && deger('[urun_cinsi]') === 'ÜZÜM SULTANİ' && +deger('[sebo_pid]') > 0 && +deger('[materials][0][material_id]') > 0, g.slice(0, 1500));
    ok(ad + 'sunucu hatası pencerede yazar, girilenler durur, yeniden kaydedilebilir', (await p.locator('#pmHata').textContent()) === 'Örnek sunucu hatası.' && await p.locator('#pmBrutKg').inputValue() === '800' && await p.locator('#pmSave').isEnabled());
    p.yanit = { ok: true };
    await Promise.all([p.waitForNavigation(), p.locator('#pmSave').click()]);
    ok(ad + 'başarılı kayıtta sayfa yenilenir', !await p.locator('#pmOverlay').isVisible());
    // Satırdaki HER hücre (yalnız palet fişi numarası değil) pencereyi açar
    const hucreler = p.locator('[data-palet-sec]:visible').first().locator(w >= 1024 ? 'td' : '.vc-head, .vc-grid > div, .vc-totals > div');
    let acilan = 0;
    const adet = await hucreler.count();
    for (let i = 0; i < adet; i++) {
      await hucreler.nth(i).click();
      if (await p.locator('#pmOverlay').isVisible()) acilan++;
      await p.locator('#pmClose').click();
    }
    ok(ad + 'satırdaki her hücre pencereyi açar', adet >= 8 && acilan === adet, { adet, acilan });
    // İkinci paletin kayıtlı Size / Cinsi değeri istekte korunur; satırın boş yerine tıklamak da açar
    await p.locator('[data-palet-sec]:visible').nth(1).click({ position: { x: 5, y: 5 } });
    ok(ad + 'satırın herhangi bir yeri pencereyi açar', (await p.locator('#pmTitle').textContent()).includes('1101'));
    await Promise.all([p.waitForNavigation(), p.locator('#pmSave').click()]);
    ok(ad + 'kayıtlı Size ve Cinsi korunur', /\[size\]"\r\n\r\n40\r/.test(p.istek[2]) && /\[urun_cesidi\]"\r\n\r\nHİCAZ\r/.test(p.istek[2]));
    ok(ad + 'JS hatası yok', p.hatalar.length === 0, p.hatalar);
    await p.close();
  }

  // Büyük tartım yazısı hiçbir genişlikte kesilmez
  const g = await ac('record_view_sebo_904.html', 360, 800, false);
  await g.locator('[data-palet-sec]:visible').first().click();
  const kesik = [];
  for (const w of [360, 390, 430, 481, 560, 641, 768, 1440]) {
    await g.setViewportSize({ width: w, height: 800 });
    await g.locator('#pmKasaAdeti').fill('1234');
    await g.locator('#pmBrutKg').fill('1.234,5');
    await g.waitForTimeout(120);
    kesik.push(...await g.evaluate(w => ['pmKasaAdeti', 'pmBrutKg', 'pmDara', 'pmNet'].filter(id => { const e = document.getElementById(id); return e.scrollWidth > e.clientWidth; }).map(id => { const e = document.getElementById(id); return `${id}@${w} ${e.scrollWidth}/${e.clientWidth}`; }), w));
  }
  ok('tartım kutularında 1.234,5 her genişlikte sığar', kesik.length === 0, kesik);
  await g.close();

  // v759: tıklanamayan fişlerin nedenini yazan kutu (FATURA_SHOT=<klasör> → ekran görüntüleri)
  for (const [w, h, koyu] of [[390, 844, false], [390, 844, true], [768, 1000, false], [1280, 900, false]]) {
    const ad = `neden kutusu ${w}px${koyu ? ' koyu' : ''}: `;
    const n = await ac('record_view_sebo_905.html', w, h, koyu);
    const k = n.locator('.ysg-tiklanmayan');
    const y = await yer(n, '.ysg-tiklanmayan');
    ok(ad + 'görünür, dört fişin nedeni yazar, ekrandan taşmaz', await k.isVisible() && await k.locator('li').count() === 4 && y.x >= 0 && y.s <= w && await k.evaluate(e => e.scrollWidth <= e.clientWidth)
      && await n.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth + 1), y);
    if (koyu) ok(ad + 'zemin koyu, yazı açık', await k.evaluate(e => { const t = c => c.match(/[\d.]+/g).slice(0, 3).reduce((a, x) => a + +x, 0); const c = getComputedStyle(e); return t(c.backgroundColor) < 300 && t(c.color) > 450; }), await k.evaluate(e => [getComputedStyle(e).backgroundColor, getComputedStyle(e).color]));
    if (process.env.FATURA_SHOT) {
      fs.mkdirSync(process.env.FATURA_SHOT, { recursive: true });
      await k.evaluate(e => window.scrollTo(0, e.getBoundingClientRect().top + window.scrollY - 160));
      await n.screenshot({ path: path.join(process.env.FATURA_SHOT, `v759_neden_kutusu_${w}${koyu ? '_koyu' : ''}.png`) });
    }
    await n.close();
  }

  // Kayıt Düzenle: aynı pencere kart listesiyle çalışır
  const p = await ac('record_edit_id_3.html', 1440, 900, false);
  await p.locator('.pallet-card').first().click();
  await p.locator('#pmBrutKg').fill('970');
  await p.locator('#pmSave').click();
  ok('Kayıt Düzenle: pencere kartı günceller, istek göndermez', p.istek.length === 0 && !await p.locator('#pmOverlay').isVisible() && (await p.locator('.pallet-card').first().textContent()).includes('970'));
  await p.locator('#topluAcBtn').click();
  ok('Kayıt Düzenle: Toplu Düzenle çalışır, JS hatası yok', await p.locator('#topluTbody tr').count() === 1 && p.hatalar.length === 0, p.hatalar);
  await b.close();
  fs.rmSync(dizin, { recursive: true, force: true });
  console.log(`\n${gecti} geçti, ${kaldi} kaldı`);
  process.exit(kaldi ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
