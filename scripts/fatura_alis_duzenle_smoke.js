// =========================================================
// scripts/fatura_alis_duzenle_smoke.js — Alış Faturaları düzenlenebilir pencere TARAYICI testi (v752)
//   node scripts/fatura_alis_duzenle_smoke.js   → çıkış 0 = geçti (Playwright yoksa ATLANIR) · FATURA_SHOT=<klasör> ekran görüntüleri
// Gerçek alis_faturalari.php + fatura_kaydet.php + assets/fatura-alis-duzenle.js; veri fatura_ui_e2e_setup.php <db> ornek ayna (uydurma).
//   1 PC 1366×768: çift tık düzenlenebilir açar, canlı toplam, Enter / ok tuşları, boş satır, Ctrl+S, hata işaretleme, vazgeçme sorusu, iki adımlı Sil ·
//   2 F2 ile yeni fatura · 3 koyu tema · 4 telefon 390: Düzelt düğmesi, taşma yok, ≥44px, 16px.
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
const TMP = fs.mkdtempSync(path.join(os.tmpdir(), 'fatura_dz_')), SHOT = process.env.FATURA_SHOT || '';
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
const hucre = (i, k) => '#ftDzForm tbody[data-dz-govde] tr:nth-child(' + i + ') [data-dz="' + k + '"]';
const odak = p => p.evaluate(() => { const a = document.activeElement, t = a && a.closest('tr[data-dz-satir]'); return a ? (t ? t.rowIndex + ':' + a.getAttribute('data-dz') : a.name || a.tagName) : ''; });
const toplam = p => metin(p, '.ft-dz-t-net.ft-al-t-fatura > dd');

(async () => {
  let browser, srv;
  try {
    const db = path.join(TMP, 'dz.sqlite');
    execFileSync('php', [path.join(__dirname, 'fatura_ui_e2e_setup.php'), db, 'ornek', 'ayna', ...(SF ? ['satis'] : [])], { cwd: ROOT, stdio: 'pipe' });
    srv = await baslat({ db, sid: SF ? 'faturaSatisDzE2E' : 'faturaDuzenleE2E' });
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

    console.log('=== 1. PC 1366×768 ===');
    let p = await sayfa({ width: 1366, height: 768 }, { dsf: SHOT ? 1.5 : 1 });
    await git(p, SAYFA);
    await p.dblclick(satir(703) + ' td[data-col="cari_unvan"]');
    ok('çift tık faturayı düzenlenebilir açar; adres duzenle=1', await formAcildi(p, 703) && /(sebo|ref)=703/.test(p.url()) && /duzenle=1/.test(p.url()), p.url());
    ok('kutulara yazılabilir: cari, tarih, belge no, miktar, fiyat, notlar', await p.evaluate(() => ['cari_ara', 'tarih', 'belge_no', 'notlar'].every(a => { const e = document.getElementById('ftDzForm').elements[a]; return e && !e.disabled && !e.readOnly; }) && !!document.querySelector('[data-dz="miktar"]')));
    const o1 = await p.evaluate(() => { const k = document.querySelector('.ft-dz-satirlar').getBoundingClientRect(), w = document.querySelector('.ft-al-pencere').getBoundingClientRect(), t = document.querySelector('.ft-al-toplam').getBoundingClientRect(); return { tablo: k.height, pencereAlt: w.bottom, toplamAlt: t.bottom, h: innerHeight }; });
    ok('pencere ekrana sığar, satır tablosu ≥150px, toplamlar görünür, yana taşma yok', o1.tablo >= 150 && o1.pencereAlt <= o1.h && await tasma(p) <= 0, JSON.stringify(o1));
    ok('her metin kutusunun adı var; "SEBO" yazmaz', await p.evaluate(() => [...document.querySelectorAll('#ftDzForm input:not([type=hidden]), #ftDzForm select, #ftDzForm textarea')].every(e => (e.getAttribute('aria-label') || (e.labels && e.labels.length)) ) && !/SEBO/i.test(document.getElementById('ftDzForm').innerText)));
    ok('açılışta toplam 2.878,50; sonda boş satır hazır; imleç miktarda', await toplam(p) === '2.878,50' && (await p.$$('#ftDzForm tbody[data-dz-govde] tr')).length === 2 && await odak(p) === '1:miktar', await toplam(p) + ' ' + await odak(p));
    await shot(p, 'dz_pc');
    await p.fill(hucre(1, 'fiyat'), '12,5');
    ok('fiyat yazınca satır ve belge toplamı anında değişir (4.797,50)', await toplam(p) === '4.797,50' && await metin(p, '#ftDzForm tr:nth-child(1) [data-dz-hesap="brut"]') === '5.000,00' && await metin(p, '.ft-dz-t-kdv > dd') === '47,50', await toplam(p));
    ok('Kalan da değişir: 4.797,50 − 1.000,00 ödeme = 3.797,50', await metin(p, '.ft-dz-t-kalan > dd') === '3.797,50' && await metin(p, '.ft-dz-t-odeme > dd') === '1.000,00', await metin(p, '.ft-dz-t-kalan > dd'));
    await p.fill(hucre(1, 'fiyat'), '7.5');
    ok('eski fiyata dönünce ilk tutar geri gelir', await toplam(p) === '2.878,50', await toplam(p));
    await p.focus(hucre(1, 'miktar')); await p.keyboard.press('Enter');
    const o2 = await odak(p); await p.focus(hucre(1, 'fiyat')); await p.keyboard.press('ArrowDown');
    ok('Enter sonraki kutuya, aşağı ok alt satıra geçer', o2 === '1:birim' && await odak(p) === '2:fiyat', o2 + ' ' + await odak(p));
    await p.waitForSelector('#ftDzKStok option', { state: 'attached', timeout: 8000 });
    const stok = await p.$eval('#ftDzKStok option', e => e.value);
    await p.fill(hucre(2, 'urun'), stok); await p.fill(hucre(2, 'miktar'), '1.000'); await p.fill(hucre(2, 'fiyat'), '2'); await p.fill(hucre(2, 'kdv_oran'), '10');
    ok('ikinci satır: 1.000 bin sayılır; toplam 5.078,50, KDV %1 ve %10 ayrı; yeni boş satır açılır', await toplam(p) === '5.078,50' && (await p.$$('[data-kdv-grup]')).length === 2 && (await p.$$('#ftDzForm tbody[data-dz-govde] tr')).length === 3, await toplam(p));
    await shot(p, 'dz_pc_iki_satir');
    yanit = false; sorular = []; await p.keyboard.press('Escape'); await bekle(300);
    ok('kaydetmeden Esc: sorar, "vazgeçme" dersen pencere durur', sorular.length === 1 && /Kaydedilmemiş/.test(sorular[0]) && await toplam(p) === '5.078,50', sorular.join('|'));
    sorular = []; await p.goBack().catch(() => {}); await bekle(500);
    ok('Geri tuşu da sorar ve pencere yerinde kalır', sorular.length >= 1 && await toplam(p) === '5.078,50' && /(sebo|ref)=703/.test(p.url()), sorular.length + ' ' + p.url());
    yanit = true;
    await p.fill('#ftDzForm [name=cari_ara]', 'olmayan cari'); await p.keyboard.press('Control+s'); await p.waitForSelector('[data-dz-hata]:not([hidden])', { timeout: 8000 });
    ok('hatalı cari: kaydetmez, hata yazar, kutu işaretli ve imleç orada', await p.$eval('#ftDzForm [name=cari_ara]', e => e.getAttribute('aria-invalid') === 'true' && document.activeElement === e) && ((await metin(p, '[data-dz-hata]')) || '').length > 5);
    const cari = await p.$eval('#ftDzKCari option', e => e.value);
    await p.fill('#ftDzForm [name=cari_ara]', cari);
    await Promise.all([p.waitForResponse(r => /parca=liste/.test(r.url())), p.keyboard.press('Control+s')]); await bekle(500);
    ok('Ctrl+S kaydeder: pencere kapanır, sayfa yeniden yüklenmeden aynı satır yeni tutarla seçili', await kapandi(p) && await p.$eval(satir(703), e => e.getAttribute('aria-selected') === 'true' && /5\.078,50/.test(e.textContent)), await metin(p, satir(703)));
    await p.keyboard.press('Enter'); await formAcildi(p, 703);
    ok('yeniden açınca iki satır da yerinde', await p.$eval(hucre(2, 'fiyat'), e => e.value) === '2' && await toplam(p) === '5.078,50');
    // v755: "Seçili satır" kutuları ve künye sekmesi seçili satıra yazar; tevkifat Ödenecek'ten düşer, Fatura Toplamı değişmez.
    const sec = (k, v) => p.evaluate(([k, v]) => { const e = document.querySelector('#ftDzForm [data-dz-sec="' + k + '"]'); if (!e) return null; if (v !== undefined) { e.value = v; e.dispatchEvent(new Event('input', { bubbles: true })); } return e.value; }, v === undefined ? [k] : [k, v]);
    const deger = (i, k) => p.$eval(hucre(i, k), e => e.value).catch(() => null);
    await p.focus(hucre(1, 'fiyat')); await sec('a_kunye', 'K123'); await sec('isk1', '9'); const o3 = await deger(1, 'isk1'); await sec('isk1', '5');
    ok('seçili satır kutusu satırdaki hücreye yazar (künye, iskonto); öbür satıra dokunmaz', await deger(1, 'a_kunye') === 'K123' && o3 === '9' && await deger(1, 'isk1') === '5' && await deger(2, 'a_kunye') === '', JSON.stringify([await deger(1, 'a_kunye'), o3, await deger(2, 'a_kunye')]));
    await p.focus(hucre(2, 'fiyat')); const o4 = await sec('a_kunye'); await p.focus(hucre(1, 'fiyat'));
    ok('başka satıra geçince kutu o satırın değerini gösterir', o4 === '' && await sec('a_kunye') === 'K123', o4 + '|' + await sec('a_kunye'));
    await p.evaluate(s => { const e = document.querySelector(s); e.value = '50'; e.dispatchEvent(new Event('input', { bubbles: true })); }, hucre(1, 'tev_oran'));
    ok('tevkifat %50: KDV\'nin yarısı (14,25) Ödenecek\'ten düşer, Fatura Toplamı aynı kalır', await toplam(p) === '5.078,50' && await metin(p, '.ft-dz-t-ode > dd') === '5.064,25', await toplam(p) + ' / ' + await metin(p, '.ft-dz-t-ode > dd'));
    await p.evaluate(s => { const e = document.querySelector(s); e.value = ''; e.dispatchEvent(new Event('input', { bubbles: true })); }, hucre(1, 'tev_oran')); await sec('a_kunye', '');
    await p.click('#ftDzForm tbody[data-dz-govde] tr:nth-child(2) [data-dz-satirsil]');
    ok('satırdaki çarpı satırı siler, toplam düşer', await toplam(p) === '2.878,50' && (await p.$$('#ftDzForm tbody[data-dz-govde] tr')).length === 2, await toplam(p));
    await p.click('#ftDzForm [data-dz-satirekle]');
    ok('penceredeki F2 - Ekle: yeni pencere açmaz, en alttaki boş ürün satırına gider', await odak(p) === '2:urun' && /(sebo|ref)=703/.test(p.url()), await odak(p));
    await p.focus(hucre(1, 'fiyat')); await p.keyboard.press('F2');
    ok('pencerede F2 tuşu da ürün satırına gider', await odak(p) === '2:urun', await odak(p));
    await p.click('[data-dz-vazgec]');
    ok('Vazgeç: sorar, onaylayınca kapanır; bir şey yazılmaz', await kapandi(p) && /5\.078,50/.test(await metin(p, satir(703))));
    await p.dblclick(satir(703) + ' td[data-col="tarih"]'); await formAcildi(p, 703); sorular = [];
    await Promise.all([p.waitForResponse(r => /parca=liste/.test(r.url())), p.click('[data-dz-sil]')]); await bekle(500);
    ok('ilk Sil: sorar, fatura iptal olarak listede kalır', /iptal edilsin mi/.test(sorular[0] || '') && await p.$eval(satir(703), e => e.classList.contains('ft-al-iptal')), sorular.join('|'));
    await p.dblclick(satir(703) + ' td[data-col="tarih"]'); await p.waitForSelector('#ftDetay[data-sebo-ref="703"] [data-dz-sil]', { timeout: 8000 }); sorular = [];
    ok('iptal fatura salt okunur açılır, Düzelt yok', !await p.$('#ftDzForm') && !await p.$('#ftDetay [data-dz-ac]'));
    await Promise.all([p.waitForResponse(r => /parca=liste/.test(r.url())), p.click('[data-dz-sil]')]); await bekle(500);
    ok('ikinci Sil: listeden kalkar', /kaldırılsın mı/.test(sorular[0] || '') && !await p.$(satir(703)), sorular.join('|'));

    console.log('=== 2. F2 ile yeni fatura ===');
    const once = (await p.$$('#ftAlListe tbody tr')).length;
    await p.keyboard.press('F2');
    ok('F2 yeni faturayı aynı pencerede açar; imleç caride', await formAcildi(p, '') && await odak(p) === 'cari_ara', await odak(p));
    await shot(p, 'dz_yeni');
    await p.click('#ftDzForm button[type=submit]'); await bekle(200);
    ok('boş kaydetmez, satır ister', /en az bir satır/.test(await metin(p, '[data-dz-hata]') || ''));
    await p.waitForSelector('#ftDzStok option', { state: 'attached' });
    const [bs, bc] = await p.evaluate(() => [document.querySelector('#ftDzStok option').value, document.querySelector('#ftDzCari option').value]);
    await p.fill('#ftDzForm [name=cari_ara]', bc); await p.fill('#ftDzForm [name=belge_no]', 'F2-1');
    await p.evaluate(() => { const d = document.getElementById('ftDzForm').elements.depo; if (!d.value) d.selectedIndex = 1; });
    await p.fill(hucre(1, 'urun'), bs);
    ok('ürün seçilince birim ve KDV kendiliğinden gelir', await p.$eval(hucre(1, 'birim'), e => e.value) !== '' && await p.$eval(hucre(1, 'kdv_oran'), e => e.value) !== '', await p.$eval(hucre(1, 'birim'), e => e.value) + '|' + await p.$eval(hucre(1, 'kdv_oran'), e => e.value));
    await p.fill(hucre(1, 'miktar'), '100'); await p.fill(hucre(1, 'fiyat'), '10'); await p.fill(hucre(1, 'isk1'), '10'); await p.fill(hucre(1, 'kdv_oran'), '1');
    const yt = await toplam(p);
    await Promise.all([p.waitForResponse(r => /parca=liste/.test(r.url())), p.click('#ftDzForm button[type=submit]')]); await bekle(500);
    ok('kaydedince listede seçili gelir; ekrandaki toplam ile kayıt aynı (909,00)', yt === '909,00' && (await p.$$('#ftAlListe tbody tr')).length === once + 1 && /909,00/.test(await metin(p, '#ftAlListe tr[aria-selected="true"]') || ''), yt + ' ' + await metin(p, '#ftAlListe tr[aria-selected="true"]'));
    await p.context().close();

    console.log('=== 3. Koyu tema ===');
    p = await sayfa({ width: 1440, height: 900 }, { koyu: true });
    await git(p, SAYFA + '?duzenle=1&' + REF + '=705');
    ok('adresten de düzenlenebilir açılır; koyu temada kutu yazısı okunur', await formAcildi(p, 705) && await p.$eval('#ftDzForm [name=belge_no]', e => { const f = s => s.match(/\d+(\.\d+)?/g).slice(0, 3).map(Number).reduce((a, b) => a + b, 0); return Math.abs(f(getComputedStyle(e).color) - f(getComputedStyle(e.closest('.ft-al-k')).backgroundColor)) > 300; }));
    await shot(p, 'dz_koyu');
    await p.context().close();

    console.log('=== 4. Telefon 390 ===');
    p = await sayfa({ width: 390, height: 844 }, { mobil: true, dsf: 2 });
    await git(p, SAYFA);
    await p.evaluate(s => document.querySelector(s).scrollIntoView({ block: 'center' }), satir(702)); await bekle(200);
    await p.tap(satir(702) + ' td[data-col="cari_unvan"]'); await p.waitForSelector('#ftDetay[data-sebo-ref="702"]', { timeout: 8000 });
    ok('telefon: dokununca önce okuma penceresi açılır, Düzelt düğmesi var', !await p.$('#ftDzForm') && !!await p.$('#ftDetay [data-dz-ac]'));
    await p.tap('#ftDetay [data-dz-ac]');
    ok('Düzelt aynı pencereyi yazılabilir yapar', await formAcildi(p, 702));
    const m = await p.evaluate(() => { const g = [...document.querySelectorAll('#ftDzForm input:not([type=hidden]):not([type=checkbox]):not([type=radio]), #ftDzForm select')].filter(e => e.getClientRects().length); return { en: Math.min(...g.map(e => Math.round(e.getBoundingClientRect().height))), yazi: Math.min(...g.map(e => parseFloat(getComputedStyle(e).fontSize))), govde: (b => b.scrollWidth - b.clientWidth)(document.querySelector('.ft-al-pencere .pm-body')) }; });
    ok('telefon: kutular ≥44px, yazı ≥16px, yana taşma yok', m.en >= 44 && m.yazi >= 16 && m.govde <= 0 && await tasma(p) <= 0, JSON.stringify(m));
    await shot(p, 'dz_telefon');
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
