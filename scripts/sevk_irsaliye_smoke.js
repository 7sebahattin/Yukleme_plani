// =========================================================
// scripts/sevk_irsaliye_smoke.js — Sevk İrsaliyeleri TARAYICI testi: fatura ekranlarıyla aynı liste ve pencere (config/fatura_ikiz.php 'irsaliye')
//   node scripts/sevk_irsaliye_smoke.js   → çıkış 0 = geçti (Playwright yoksa ATLANIR) · FATURA_SHOT=<klasör> ekran görüntüleri
// Gerçek sevk_irsaliyeleri.php + fatura_kaydet.php + assets/fatura-alis*.js; veri fatura_ui_e2e_setup.php <db> ornek ayna (uydurma).
//   1 PC 1366×768: liste, Ekle aynı pencerede ürün satırına gider, kayıt (stok), düzeltme, F2, iki adımlı Sil · 2 siparişten irsaliye ·
//   3 sütun ayarı ve taşınabilir pencere · 4 koyu tema · 5 telefon 390. Ortak davranışın geri kalanı fatura_alis_*_smoke.js'tedir.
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
const TMP = fs.mkdtempSync(path.join(os.tmpdir(), 'sevk_irs_')), SHOT = process.env.FATURA_SHOT || '', SAYFA = 'sevk_irsaliyeleri.php';
let fail = 0, n = 0;
const ok = (ad, k, ip) => { n++; if (!k) fail++; console.log(ad.padEnd(110) + (k ? 'OK' : '*** FAIL' + (ip !== undefined ? '\n    → ' + ip : ''))); };
const bekle = ms => new Promise(r => setTimeout(r, ms));
const hatalar = [];
const metin = (p, s) => p.$eval(s, e => e.textContent.replace(/\s+/g, ' ').trim()).catch(() => null);
const deger = (p, s) => p.$eval(s, e => e.value).catch(() => null);
const tasma = p => p.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
const shot = async (p, ad) => { if (SHOT) { fs.mkdirSync(SHOT, { recursive: true }); await p.screenshot({ path: path.join(SHOT, 'irsaliye_' + ad + '.png') }); } };
const formAcildi = async (p, id) => { try { await p.waitForFunction(r => { const d = document.querySelector('#ftAlPencere:not([hidden]) #ftDetay.ft-dz'); return d && (r === '' ? !d.hasAttribute('data-id') : d.getAttribute('data-id') === r); }, String(id), { timeout: 8000 }); await bekle(300); return true; } catch (e) { return false; } };
const kapandi = async p => { try { await p.waitForFunction(() => document.getElementById('ftAlPencere').hidden, null, { timeout: 5000 }); await bekle(200); return true; } catch (e) { return false; } };
const satir = id => '#ftAlListe tr[data-id="' + id + '"]';
const hucre = (i, k) => '#ftDzForm tbody[data-dz-govde] tr:nth-child(' + i + ') [data-dz="' + k + '"]';
const al = k => '#ftDzForm [name=' + k + ']';
const liste = (p, id, k) => metin(p, satir(id) + ' td[data-col="' + k + '"]');
const odak = p => p.evaluate(() => { const a = document.activeElement, t = a && a.closest('tr[data-dz-satir]'); return a ? (t ? t.rowIndex + ':' + a.getAttribute('data-dz') : a.name || a.tagName) : ''; });
const secili = p => p.$eval('#ftAlListe tr[aria-selected="true"]', e => e.getAttribute('data-id')).catch(() => null);

(async () => {
  let browser, srv;
  try {
    const db = path.join(TMP, 'irs.sqlite');
    const O = JSON.parse(String(execFileSync('php', [path.join(__dirname, 'fatura_ui_e2e_setup.php'), db, 'ornek', 'ayna'], { cwd: ROOT, stdio: 'pipe' })).trim().split('\n').pop());
    srv = await baslat({ db, sid: 'sevkIrsaliyeE2E' });
    try { browser = await pw.chromium.launch(process.env.PW_CHROMIUM ? { executablePath: process.env.PW_CHROMIUM } : {}); }
    catch (e) { console.log('Chromium açılamadı — test ATLANDI (hata degil). ' + e.message.split('\n')[0]); process.exit(0); }
    let sorular = [];
    const sayfa = async (vp, o) => {
      o = o || {};
      const ctx = await browser.newContext({ viewport: vp, locale: 'tr-TR', serviceWorkers: 'block', deviceScaleFactor: o.dsf || 1, hasTouch: !!o.mobil, isMobile: !!o.mobil });
      if (o.koyu) await ctx.addInitScript(() => localStorage.setItem('asya_tema', 'koyu'));
      const p = await ctx.newPage();
      p.on('dialog', d => { sorular.push(d.message()); d.accept().catch(() => {}); });
      p.on('pageerror', e => hatalar.push('[' + vp.width + '] pageerror: ' + e.message));
      p.on('console', m => { if (m.type() === 'error' && !/^Failed to load resource/.test(m.text())) hatalar.push('[' + vp.width + '] console: ' + m.text()); });
      p.on('response', r => { if (r.status() >= 500) hatalar.push('HTTP ' + r.status() + ' ' + r.url()); });
      return p;
    };
    const git = async (p, y) => { await p.goto(srv.url + '/' + y, { waitUntil: 'load' }); await bekle(420); };
    const listeYenilendi = async (p, is) => { await Promise.all([p.waitForResponse(r => /parca=liste/.test(r.url())), is()]); await bekle(500); };
    const I = O.irsaliye;

    console.log('=== 1. PC 1366×768 ===');
    let p = await sayfa({ width: 1366, height: 768 }, { dsf: SHOT ? 1.5 : 1 });
    await git(p, SAYFA);
    ok('liste: 400 KG, kalan 400 KG, Faturalanmadı, plaka; yana taşma yok', await liste(p, I, 'miktar') === '400 KG' && await liste(p, I, 'kalan_miktar') === '400 KG' && await liste(p, I, 'fatura_durum') === 'Faturalanmadı' && await liste(p, I, 'plaka') === '00 TST 001' && await tasma(p) <= 0, await metin(p, satir(I)));
    const hiz = await p.$$eval('#ftAlListe tbody td', l => l.filter(t => ['miktar', 'kalan_miktar', 'net'].includes(t.getAttribute('data-col'))).every(t => /right|end/.test(getComputedStyle(t).textAlign)));
    ok('sayı sütunları sağa yaslı', hiz);
    await shot(p, 'liste');
    await p.click('a[data-yeni-belge]');
    ok('Ekle aynı pencereyi açar (sayfa değişmez), imleç caride', await formAcildi(p, '') && /sevk_irsaliyeleri\.php\?duzenle=yeni/.test(p.url()) && await odak(p) === 'cari_ara', p.url() + ' ' + await odak(p));
    const o1 = await p.evaluate(() => { const k = document.querySelector('.ft-dz-satirlar').getBoundingClientRect(), w = document.querySelector('.ft-al-pencere').getBoundingClientRect(), t = document.querySelector('.ft-al-toplam').getBoundingClientRect(); return { tablo: k.height, alt: w.bottom, toplam: t.bottom, h: innerHeight }; });
    ok('pencere ekrana sığar, satır tablosu ≥150px, toplamlar görünür, yana taşma yok', o1.tablo >= 150 && o1.alt <= o1.h && o1.toplam <= o1.h && await tasma(p) <= 0, JSON.stringify(o1));
    ok('irsaliyenin alanları açık ve adlı; pencerede "SEBO" ve "Fatura" sözü yok', await p.evaluate(() => { const f = document.getElementById('ftDzForm'); return ['cari_ara', 'tarih', 'belge_no', 'depo', 'sevk_adresi', 'plaka', 'sofor', 'brut_kg', 'net_kg', 'kap_adedi', 'aciklama'].every(a => { let e = f.elements[a]; if (e && !e.nodeType) e = e[0]; return e && !e.disabled && !e.readOnly; })
      && [...f.querySelectorAll('input:not([type=hidden]), select, textarea')].every(e => e.getAttribute('aria-label') || (e.labels && e.labels.length)) && !/SEBO|fatura/i.test(f.innerText); }), await p.$eval('#ftDzForm', f => (f.innerText.match(/.{0,20}(SEBO|fatura).{0,20}/i) || [''])[0]));
    await p.click('#ftDzForm button[type=submit]'); await bekle(200);
    ok('boş kaydetmez: "İrsaliyeye en az bir satır girin."', /İrsaliyeye en az bir satır/.test(await metin(p, '[data-dz-hata]') || ''), await metin(p, '[data-dz-hata]'));
    await p.focus(al('plaka')); await p.keyboard.press('F2');
    ok('pencerede F2 - Ekle: en alttaki boş ürün satırına gider, yeni pencere açmaz', await odak(p) === '1:urun', await odak(p));
    await p.waitForSelector('#ftDzStok option', { state: 'attached', timeout: 8000 });
    const [dom, market] = await p.evaluate(() => [[...document.querySelectorAll('#ftDzStok option')].find(o => /DOMATES/.test(o.value)).value, [...document.querySelectorAll('#ftDzCari option')].find(o => /MARKET/.test(o.value)).value]);
    await p.fill(al('cari_ara'), market); await p.fill(al('plaka'), '00 TST 009'); await p.fill(al('sofor'), 'Deneme Şoför');
    await p.evaluate(() => { const d = document.getElementById('ftDzForm').elements.depo; if (!d.value) d.selectedIndex = 1; });
    await p.fill(hucre(1, 'urun'), dom);
    ok('ürün seçilince birim gelir, alta yeni boş satır açılır', await deger(p, hucre(1, 'birim')) !== '' && (await p.$$('#ftDzForm tbody[data-dz-govde] tr')).length === 2, await deger(p, hucre(1, 'birim')));
    await p.fill(hucre(1, 'miktar'), '1.250'); await p.fill(hucre(1, 'lot'), 'L-1'); await p.fill(hucre(1, 'brut_kg'), '1300'); await p.fill(hucre(1, 'kap_adedi'), '50');
    ok('miktar toplamı anında görünür (1.250 KG); fiyat boş kalabilir', /1\.250 KG/.test(await metin(p, '#ftDzForm [data-al-t-miktar]') || ''), await metin(p, '#ftDzForm [data-al-t-miktar]'));
    await shot(p, 'yeni');
    await listeYenilendi(p, () => p.keyboard.press('Control+s'));
    const yeni = await secili(p);
    ok('Ctrl+S kaydeder: pencere kapanır, yeni irsaliye listede seçili gelir', await kapandi(p) && yeni !== String(I) && await liste(p, yeni, 'miktar') === '1250 KG' && await liste(p, yeni, 'plaka') === '00 TST 009' && await liste(p, yeni, 'net') === '', await metin(p, satir(yeni)));
    const no = await liste(p, yeni, 'belge_no');
    await p.dblclick(satir(yeni) + ' td[data-col="cari_unvan"]');
    ok('çift tık düzenlenebilir açar; yazılanlar yerinde', await formAcildi(p, yeni) && await deger(p, hucre(1, 'lot')) === 'L-1' && await deger(p, hucre(1, 'brut_kg')) === '1300' && await deger(p, hucre(1, 'kap_adedi')) === '50' && await deger(p, al('plaka')) === '00 TST 009', p.url());
    await p.fill(hucre(1, 'miktar'), '1000'); await p.fill(hucre(1, 'fiyat'), '10'); await p.fill(hucre(1, 'kdv_oran'), '1');
    ok('fiyat yazılınca toplam hesaplanır (10.100,00)', /^10\.100,00/.test(await metin(p, '.ft-dz-t-net > dd') || ''), await metin(p, '.ft-dz-t-net > dd'));
    await listeYenilendi(p, () => p.click('#ftDzForm button[type=submit]'));
    const yeni2 = await secili(p);
    ok('düzeltme kaydedilir: aynı numara, tek satır, yeni miktar ve tutar', await liste(p, yeni2, 'belge_no') === no && await liste(p, yeni2, 'miktar') === '1000 KG' && await liste(p, yeni2, 'net') === '10.100,00' && !await p.$(satir(yeni)), await metin(p, satir(yeni2)));
    await p.dblclick(satir(yeni2) + ' td[data-col="tarih"]'); await formAcildi(p, yeni2); await p.fill(al('aciklama'), 'yarım'); sorular = [];
    await p.keyboard.press('Escape');
    ok('kaydetmeden Esc sorar, onaylanınca kapanır', await kapandi(p) && sorular.length === 1 && /Kaydedilmemiş/.test(sorular[0]), sorular.join('|'));
    await p.dblclick(satir(yeni2) + ' td[data-col="tarih"]'); await formAcildi(p, yeni2); sorular = [];
    await listeYenilendi(p, () => p.click('#ftDzForm [data-dz-sil]'));
    ok('ilk Sil: "İrsaliye listede iptal olarak kalır" diye sorar, satır iptal görünür', /İrsaliye listede iptal/.test(sorular[0] || '') && await p.$eval(satir(yeni2), e => e.classList.contains('ft-al-iptal')), sorular.join('|'));
    await p.dblclick(satir(yeni2) + ' td[data-col="tarih"]'); await p.waitForSelector('#ftDetay[data-id="' + yeni2 + '"] .ft-islem-tehlike [data-dz-sil]', { timeout: 8000 }); sorular = [];   // aynı düğme telefondaki Diğer menüsünde de var
    await listeYenilendi(p, () => p.click('.ft-islem-tehlike [data-dz-sil]'));
    ok('ikinci Sil: listeden kalkar', /kaldırılsın mı/.test(sorular[0] || '') && !await p.$(satir(yeni2)), sorular.join('|'));

    console.log('=== 2. Siparişten irsaliye ===');
    await git(p, 'alinan_siparis_fisleri.php?id=' + O.siparis);
    await p.click('[data-irsaliye-olustur]'); await p.waitForLoadState('load');
    ok('siparişteki İrsaliye oluştur: aynı pencere, cari ve kalan satırlar dolu (600 KG + 100)', await formAcildi(p, '') && /MARKET/.test(await deger(p, al('cari_ara')) || '') && (await deger(p, hucre(1, 'miktar'))).replace('.', '') === '600' && await deger(p, hucre(2, 'miktar')) === '100', p.url());
    await p.evaluate(() => { const d = document.getElementById('ftDzForm').elements.depo; if (!d.value) d.selectedIndex = 1; });
    await p.fill(hucre(1, 'miktar'), '700'); await p.click('#ftDzForm button[type=submit]'); await p.waitForSelector('[data-dz-hata]:not([hidden])', { timeout: 8000 });
    ok('siparişte kalandan fazlası kaydedilmez, hata satırda gösterilir', /1\. satır|kalan/i.test(await metin(p, '[data-dz-hata]') || '') && !await p.$eval('#ftAlPencere', e => e.hidden), await metin(p, '[data-dz-hata]'));
    await shot(p, 'siparisten');
    await p.fill(hucre(1, 'miktar'), '600'); await listeYenilendi(p, () => p.keyboard.press('Control+s'));
    const sip = await secili(p);
    ok('düzeltilince kaydedilir', await kapandi(p) && /600 KG/.test(await liste(p, sip, 'miktar') || ''), await metin(p, satir(sip)));
    await git(p, SAYFA + '?id=' + sip);
    ok('okuma penceresi: bağlı sipariş ve Faturalaştır; açık satış faturası bağı doğru', await p.$eval('#ftAlPencere', e => !e.hidden) && (await p.$$('#ftZincir [data-zincir-tur="siparis"]')).length === 1 && new RegExp('satis_faturalari\\.php\\?yeni=1&tur=satis&kaynak=' + sip + '$').test(await p.getAttribute('a[data-faturalastir]', 'href')));
    await shot(p, 'okuma');

    console.log('=== 3. Sütunlar ve taşınabilir pencere ===');
    const kutu = (p, s) => p.$eval(s, e => { const r = e.getBoundingClientRect(); return { x: Math.round(r.left), y: Math.round(r.top), w: Math.round(r.width), h: Math.round(r.height) }; });
    const surukle = async (p, a, b) => { await p.mouse.move(a.x, a.y); await p.mouse.down(); await p.mouse.move((a.x + b.x) / 2, (a.y + b.y) / 2, { steps: 6 }); await p.mouse.move(b.x, b.y, { steps: 6 }); await p.mouse.up(); await bekle(120); };
    const kaydedildi = p => p.waitForResponse(r => /fatura_kaydet\.php/.test(r.url()) && r.request().method() === 'POST').then(r => r.json());
    await git(p, SAYFA);
    const g0 = await kutu(p, 'th[data-col="cari_unvan"]'); let kd = kaydedildi(p);
    await surukle(p, { x: g0.x + g0.w - 3, y: g0.y + 10 }, { x: g0.x + g0.w + 77, y: g0.y + 10 });
    const g1 = await kutu(p, 'th[data-col="cari_unvan"]');
    ok('sütun kenarından genişler, düzen kullanıcıya kaydedilir', Math.abs(g1.w - g0.w - 80) <= 4 && (await kd).ok === true, JSON.stringify([g0.w, g1.w]));
    await p.dblclick('th[data-col="tarih"]', { position: { x: 12, y: 8 } }); await bekle(200); kd = kaydedildi(p);
    await p.evaluate(() => { const l = [...document.querySelectorAll('#ftSutunDialog .pf-sutun-satir')].find(x => /Şoför/.test(x.textContent)); l.querySelector('input').click(); }); await kd;
    await p.click('#ftSutunDialog [data-sutun="kapat"]'); await git(p, SAYFA);
    ok('gizlenen sütun ve genişlik sayfa yenilenince yerinde', await p.$eval('th[data-col="sofor"]', e => e.getClientRects().length) === 0 && Math.abs((await kutu(p, 'th[data-col="cari_unvan"]')).w - g1.w) <= 2);
    await p.dblclick(satir(I) + ' td[data-col="cari_unvan"]'); await formAcildi(p, I);
    const w0 = await kutu(p, '.ft-al-pencere');
    await surukle(p, { x: w0.x + 200, y: w0.y + 14 }, { x: w0.x + 260, y: w0.y + 54 });
    const w1 = await kutu(p, '.ft-al-pencere');
    ok('pencere başlığından tutulup taşınır, taşınınca da yazılabilir', Math.abs(w1.x - w0.x - 60) <= 3 && Math.abs(w1.y - w0.y - 40) <= 3 && (await p.fill(al('sevk_adresi'), 'Yeni adres'), await deger(p, al('sevk_adresi')) === 'YENİ ADRES'), JSON.stringify([w0, w1, await deger(p, al('sevk_adresi'))]));
    await p.context().close();

    console.log('=== 4. Koyu tema ===');
    p = await sayfa({ width: 1440, height: 900 }, { koyu: true });
    await git(p, SAYFA + '?duzenle=1&id=' + I);
    const kontrast = s => p.$eval(s, e => { const f = s => s.match(/\d+(\.\d+)?/g).slice(0, 3).map(Number).reduce((a, b) => a + b, 0); return Math.abs(f(getComputedStyle(e).color) - f(getComputedStyle(e.closest('.ft-al-k')).backgroundColor)); });
    ok('koyu temada kutu yazısı okunur', await formAcildi(p, I) && await kontrast(al('plaka')) > 300 && await kontrast(al('brut_kg')) > 300);
    await shot(p, 'koyu');
    await p.context().close();

    console.log('=== 5. Telefon 390 ===');
    p = await sayfa({ width: 390, height: 844 }, { mobil: true, dsf: 2 });
    await git(p, SAYFA);
    ok('telefon listesi: kartta miktar, fatura durumu ve plaka görünür; yana taşma yok', await p.$eval(satir(I), t => ['miktar', 'fatura_durum', 'plaka', 'cari_unvan'].every(k => { const r = t.querySelector('[data-col="' + k + '"]').getBoundingClientRect(); return r.width > 0 && r.height > 0 && r.right <= innerWidth; })) && await tasma(p) <= 0);
    const ust = await p.$eval(satir(I), t => { const l = [...t.cells].filter(c => c.getClientRects().length).map(c => [c.getAttribute('data-col'), c.getBoundingClientRect()]); for (let i = 0; i < l.length; i++) for (let j = i + 1; j < l.length; j++) { const a = l[i][1], b = l[j][1]; if (a.left < b.right - 1 && b.left < a.right - 1 && a.top < b.bottom - 1 && b.top < a.bottom - 1) return l[i][0] + ' × ' + l[j][0]; } return ''; });
    ok('telefon kartında yazılar üst üste binmez', ust === '', ust);
    await shot(p, 'telefon_liste');
    await p.tap(satir(I) + ' td[data-col="cari_unvan"]'); await p.waitForSelector('#ftDetay[data-id="' + I + '"] [data-dz-ac]', { state: 'attached', timeout: 8000 }); await bekle(300);
    ok('dokununca önce okuma penceresi açılır', !await p.$('#ftDzForm'));
    if (!await p.$eval('.ft-islem-ikincil [data-dz-ac]', e => e.getClientRects().length > 0)) await p.tap('.ft-diger-menu > summary');
    await p.locator('#ftDetay [data-dz-ac]:visible').first().tap();
    ok('Düzelt aynı pencereyi yazılabilir yapar', await formAcildi(p, I));
    const m = await p.evaluate(() => { const g = [...document.querySelectorAll('#ftDzForm input:not([type=hidden]):not([type=checkbox]):not([type=radio]), #ftDzForm select')].filter(e => e.getClientRects().length); return { en: Math.min(...g.map(e => Math.round(e.getBoundingClientRect().height))), yazi: Math.min(...g.map(e => parseFloat(getComputedStyle(e).fontSize))), govde: (b => b.scrollWidth - b.clientWidth)(document.querySelector('.ft-al-pencere .pm-body')) }; });
    ok('telefon: kutular ≥44px, yazı ≥16px, yana taşma yok', m.en >= 44 && m.yazi >= 16 && m.govde <= 0 && await tasma(p) <= 0, JSON.stringify(m));
    await shot(p, 'telefon');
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
