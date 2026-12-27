// =========================================================
// scripts/fatura_alis_liste_smoke.js — Alış Faturaları ikiz listesi + fatura penceresi TARAYICI testi (v750)
//   node scripts/fatura_alis_liste_smoke.js   → çıkış 0 = geçti (Playwright yoksa ATLANIR)
//   FATURA_SHOT=<klasör>                      → ekran görüntüleri (uydurma veri; repoya konmaz)
// Gerçek alis_faturalari.php + assets/fatura-alis.js; veri scripts/fatura_ui_e2e_setup.php <db> ornek ayna salt (uydurma köprü aynası; düzeltme tablosu yok, pencere salt okunur).
// Düzenlenebilir pencere: scripts/fatura_alis_duzenle_smoke.js (v752).
//   1 PC 1366×768: tek ekran, yapışkan başlık, sütunlar, hücre seçimi, klavye, araç düğmeleri, kutulu fatura penceresi (çift tık aç / Geri / Esc / Kapat), adres, alt şerit, iptal penceresi üstte ·
//   2 PC Bul penceresi (Boşluk tuşu, sütun + biçim, çip) · 3 koyu tema · 4 mobil 390: kart liste, tam ekran pencere, taşma yok, ≥44px, 16px.
// =========================================================
'use strict';
// v754: aynı sınama Satış Faturaları için de çalışır (ikiz ekran): …_satis_…_smoke.js sarmalayıcıları FATURA_SINIF=satis verir.
const SF = process.env.FATURA_SINIF === 'satis', SAYFA = SF ? 'satis_faturalari.php' : 'alis_faturalari.php', REF = SF ? 'ref' : 'sebo', ADET = SF ? 29 : 28;   // satışta iki yerel belge var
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
const TMP = fs.mkdtempSync(path.join(os.tmpdir(), 'fatura_al_')), SHOT = process.env.FATURA_SHOT || '';
let fail = 0, n = 0;
const ok = (ad, k, ip) => { n++; if (!k) fail++; console.log(ad.padEnd(110) + (k ? 'OK' : '*** FAIL' + (ip !== undefined ? '\n    → ' + ip : ''))); };
const bekle = ms => new Promise(r => setTimeout(r, ms));
const hatalar = [];
const goster = (p, s) => p.$eval(s, e => !!e.getClientRects().length && getComputedStyle(e).visibility !== 'hidden').catch(() => false);
const metin = (p, s) => p.$eval(s, e => e.textContent.replace(/\s+/g, ' ').trim()).catch(() => null);
const kutu = (p, s) => p.$eval(s, e => { const r = e.getBoundingClientRect(); return { x: r.left, y: r.top, w: r.width, h: r.height, b: r.bottom, sag: r.right }; }).catch(() => null);
const tasma = p => p.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
const shot = async (p, ad) => { if (SF) ad = 'satis_' + ad; if (SHOT) { fs.mkdirSync(SHOT, { recursive: true }); await p.screenshot({ path: path.join(SHOT, ad + '.png') }); } };
const acildi = async (p, ref) => { try { await p.waitForFunction(r => { const d = document.querySelector('#ftAlPencere:not([hidden]) #ftDetay'); return d && d.getAttribute('data-sebo-ref') === String(r); }, ref, { timeout: 8000 }); await bekle(400); return true; } catch (e) { return false; } };
const kapandi = async p => { try { await p.waitForFunction(() => document.getElementById('ftAlPencere').hidden, null, { timeout: 5000 }); await bekle(200); return true; } catch (e) { return false; } };
const satir = r => '#ftAlListe tr[data-sebo-ref="' + r + '"]';

(async () => {
  let browser, srv;
  try {
    const db = path.join(TMP, 'alis.sqlite');
    const cikti = execFileSync('php', [path.join(__dirname, 'fatura_ui_e2e_setup.php'), db, 'ornek', 'ayna', ...(SF ? ['satis'] : []), 'salt'], { cwd: ROOT, stdio: 'pipe' }).toString().trim().split('\n');
    const ornek = JSON.parse(cikti[cikti.length - 1]);
    srv = await baslat({ db, sid: SF ? 'faturaSatisE2E' : 'faturaAlisE2E' });
    try { browser = await pw.chromium.launch(); }
    catch (e) { console.log('Chromium açılamadı — test ATLANDI (hata degil). ' + e.message.split('\n')[0]); process.exit(0); }
    const sayfa = async (vp, o) => {
      o = o || {};
      const ctx = await browser.newContext({ viewport: vp, locale: 'tr-TR', serviceWorkers: 'block', deviceScaleFactor: o.dsf || 1, hasTouch: !!o.mobil, isMobile: !!o.mobil });
      if (o.koyu) await ctx.addInitScript(() => localStorage.setItem('asya_tema', 'koyu'));   // uygulamanın kendi tema seçimi
      const p = await ctx.newPage();
      p.on('pageerror', e => hatalar.push('[' + vp.width + '] pageerror: ' + e.message));
      p.on('console', m => { if (m.type() === 'error' && !/^Failed to load resource/.test(m.text())) hatalar.push('[' + vp.width + '] console: ' + m.text()); });
      p.on('response', r => { if (r.status() >= 500) hatalar.push('HTTP ' + r.status() + ' ' + r.url()); });
      return p;
    };
    const git = async (p, y) => { await p.goto(srv.url + '/' + y, { waitUntil: 'load' }); await bekle(420); };

    console.log('=== 1. PC 1366×768 ===');
    let p = await sayfa({ width: 1366, height: 768 }, { dsf: SHOT ? 1.5 : 1 });
    await git(p, SAYFA);
    ok('liste: ' + ADET + ' satır (27 ayna + yerel belgeler), 38 sütun, T.Kayıt aynı', (await p.$$('#ftAlListe tbody tr')).length === ADET && (await p.$$('#ftAlListe thead th')).length === 38 && (await metin(p, '#ftSayi') || '').includes('T.Kayıt: ' + ADET), await metin(p, '#ftSayi'));
    ok('tek ekran: sayfa kaymaz, yatay taşma yok', await p.evaluate(() => document.scrollingElement.scrollHeight - innerHeight) <= 1 && await tasma(p) <= 0, String(await p.evaluate(() => document.scrollingElement.scrollHeight - innerHeight)));
    const k0 = await kutu(p, '.ft-al-kaydir'), a0 = await kutu(p, '.ft-al-alt');
    ok('tablo ekranın çoğunu doldurur (≥ 380px), alt çubuk ekranda', k0.h >= 380 && a0.b <= 768, JSON.stringify([k0.h, a0.b]));
    ok('tabloda en az 10 sütun aynı anda görünür (1366)', await p.$$eval('#ftAlListe thead th', (l, sag) => l.filter(t => t.getBoundingClientRect().right <= sag + 1).length, k0.sag) >= 10);
    ok('ekranda "SEBO" yazısı yok', !/SEBO/i.test(await p.$eval('#fatura', e => e.innerText)));
    await shot(p, 'bilgisayar_liste');
    await p.$eval('.ft-al-kaydir', e => { e.scrollTop = 300; e.scrollLeft = 500; }); await bekle(150);
    ok('başlık yapışkan (kaydırınca yerinde)', Math.abs((await kutu(p, '#ftAlListe thead th')).y - k0.y) <= 2);
    await p.$eval('.ft-al-kaydir', e => { e.scrollTop = 0; e.scrollLeft = 0; });
    const hucre = () => p.evaluate(() => { const l = [...document.querySelectorAll('#ftAlListe td.ft-al-hucre')]; return l.map(t => t.parentNode.getAttribute('data-sebo-ref') + '|' + t.getAttribute('data-col')).join(' '); });
    ok('açılışta ilk satırın Ünvanı hücresi seçili', /^\d*(null)?\|cari_unvan$/.test(await hucre()), await hucre());
    const tb = await kutu(p, '.ft-al-arac .pf-tb-grup');
    ok('araç düğmeleri sağ üstte, tek sıra: Yazdır · Excel · Bul · F2 - Ekle (Aç yok)', tb.sag >= k0.sag - 4 && tb.b <= k0.y && tb.h <= 44 && (await metin(p, '.ft-al-arac .pf-tb-grup')).replace(/\s+/g, ' ').match(/^(?!.*Aç).*Yazdır.*Excel.*Bul.*F2 - Ekle/) !== null, JSON.stringify(tb));
    await p.click('.ft-al-arac .dl-menu-btn'); await bekle(200);
    ok('Excel düğmesi CSV ve XLSX seçtirir; menü tablonun üstünde görünür', await p.$$eval('.ft-al-arac .dl-menu-list a', l => l.length === 2 && l.every(a => { const r = a.getBoundingClientRect(), e = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2); return r.width > 0 && r.right <= innerWidth && a.contains(e); })));
    await p.mouse.click(300, 60); await bekle(150);
    await p.click(satir(703) + ' td[data-col="belge_no"]'); await bekle(250);
    ok('tek tık yalnız hücreyi seçer; fatura açılmaz, adres değişmez', await hucre() === '703|belge_no' && await p.$eval('#ftAlPencere', e => e.hidden) && /(alis|satis)_faturalari\.php$/.test(p.url()), await hucre());
    ok('seçili satırın açıklaması alt şeritte', await metin(p, '[data-al-aciklama]') === 'ÖRNEK AÇIKLAMA 3', await metin(p, '[data-al-aciklama]'));
    const serit = () => p.$$eval('[data-al-odeme]', l => l.map(e => e.textContent.trim()).join(' · ')), veresiye = () => p.$eval('[data-al-veresiye]', e => !e.hidden);
    ok('ödemeler alt şeritte: 703 kısmen ödendi (Belge 0 · Diğer 1.000 · Toplam 1.000 · Kalan 1.878,50)', await serit() === '0,00 · 1.000,00 · 1.000,00 · 1.878,50' && !await veresiye(), await serit());
    await p.click(satir(701) + ' td[data-col="belge_no"]'); await bekle(150);
    ok('ödemesi olmayan faturada Veresiye rozeti çıkar', await veresiye(), await serit());
    await p.click(satir(703) + ' td[data-col="belge_no"]'); await bekle(150);
    ok('seçili hücre satırdan ayrı renkte', await p.evaluate(() => { const h = document.querySelector('td.ft-al-hucre'); return getComputedStyle(h).backgroundColor !== getComputedStyle(h.nextElementSibling).backgroundColor; }));
    await p.keyboard.press('ArrowRight'); await p.keyboard.press('ArrowRight'); await p.keyboard.press('ArrowLeft');
    ok('→ → ← hücre gezdirir', await hucre() === '703|sayfa', await hucre());
    await p.keyboard.press('End'); await bekle(150);
    ok('End son sütuna gider ve görünür alana kaydırır', await hucre() === '703|zaman' && await p.evaluate(() => { const h = document.querySelector('td.ft-al-hucre').getBoundingClientRect(), k = document.querySelector('.ft-al-kaydir').getBoundingClientRect(); return h.left >= k.left - 1 && h.right <= k.right + 1; }), await hucre());
    await p.keyboard.press('Home'); await p.keyboard.press('PageUp'); await p.keyboard.press('PageUp'); await p.keyboard.press('ArrowDown'); await bekle(100);
    if (SF) { const rs = await p.$eval('#ftAlListe tr[aria-selected="true"]', e => e.rowIndex); ok('↓ ikinci satırı seçer (yerel belge)', rs === 2, String(rs)); await p.keyboard.press('ArrowDown'); }
    const s2 = await p.$eval('#ftAlListe tr[aria-selected="true"]', e => e.getAttribute('data-sebo-ref') + '|' + e.rowIndex);
    ok('↓ sıradaki satırı seçer (tek seçim)', s2.endsWith(SF ? '|3' : '|2') && (await p.$$('#ftAlListe tr[aria-selected="true"]')).length === 1, s2);
    await p.keyboard.press('Enter');
    ok('Enter seçili faturayı pencerede açar; adres ?sebo=', await acildi(p, s2.split('|')[0]) && p.url().includes(REF + '=' + s2.split('|')[0]));
    await p.keyboard.press('Escape');
    ok('Esc kapatır; adres listeye döner, liste yeniden yüklenmez', await kapandi(p) && !/(sebo|ref)=/.test(p.url()) && srv.istekler.filter(i => /(alis|satis)_faturalari\.php$/.test(i.url)).length === 1, p.url());
    await p.dblclick(satir(705) + ' td[data-col="cari_unvan"]');
    ok('çift tık pencereyi açar', await acildi(p, 705));
    const w = await kutu(p, '.ft-al-pencere');
    ok('pencere ekrana sığar', w.x >= 0 && w.y >= 0 && w.b <= 768 && w.sag <= 1366 && w.w >= 1100, JSON.stringify(w));
    ok('pencere: 3 sütun form yan yana, satır tablosunun sütunları tam (alış 18, satış 20), Ödenecek Toplam, durum çubuğu', await p.$$eval('.ft-al-sutun', l => l.length === 3 && new Set(l.map(e => Math.round(e.getBoundingClientRect().top))).size === 1) && (await p.$$('.ft-al-dtablo thead th')).length === (SF ? 20 : 18) && await goster(p, '.ft-al-t-ode') && await goster(p, '.ft-al-durum'));
    const yer = await p.evaluate(() => {
      const w = document.querySelector('.ft-al-pencere').getBoundingClientRect(), K = s => { const e = document.querySelector('.ft-al-pencere ' + s); if (!e) return null; const r = e.getBoundingClientRect(); return [Math.round(r.top - w.top), Math.round(r.bottom - w.top), Math.round(r.left - w.left), Math.round(r.right - w.left)]; };
      return { pencere: [Math.round(w.width), Math.round(w.height)], cubuk: K('.ft-islemler'), form: K('.ft-al-form'), satirlar: K('.ft-al-satirlar'), toplam: K('.ft-al-toplam'), sag: K('.ft-al-tsag'), durum: K('.ft-al-durum') };
    });
    ok('pencere tek ekranda: düğmeler → form → satırlar → toplamlar → durum üst üste binmeden sığar', yer.cubuk[1] <= yer.form[0] + 1 && yer.form[1] <= yer.satirlar[0] + 1 && yer.satirlar[1] <= yer.toplam[0] + 1 && yer.toplam[1] <= yer.durum[0] + 1 && yer.durum[1] <= yer.pencere[1] + 1, JSON.stringify(yer));
    ok('satır tablosu en az 150px görünür; içerik kendi içinde kayar', yer.satirlar[1] - yer.satirlar[0] >= 150 && await p.$eval('.ft-al-pencere .pm-body', e => e.scrollHeight - e.clientHeight) <= 1, JSON.stringify(yer) + ' ' + await p.$eval('.ft-al-pencere .pm-body', e => e.scrollHeight - e.clientHeight));
    const kotu = await p.evaluate(() => {
      const o = [], g = e => e.getClientRects().length > 0, R = e => e.getBoundingClientRect();
      document.querySelectorAll('.ft-al-form .ft-al-al, .ft-al-toplam .ft-al-al').forEach(a => {
        if (!g(a)) return; const dt = a.querySelector('dt'), ks = [...a.querySelectorAll('dd > span:not(.ft-sr)')], sut = R(a.closest('.ft-al-sutun, .ft-al-sekme'));
        if (dt && dt.scrollWidth > dt.clientWidth + 1) o.push('etiket kesik: ' + dt.textContent);
        ks.forEach((k, i) => { const r = R(k); if (r.right > sut.right + 1 || r.width < 14) o.push('kutu taşıyor/dar: ' + dt.textContent + ' ' + Math.round(r.width)); if (dt && dt.textContent && r.left < R(dt).right - 1 && r.top < R(dt).bottom - 1) o.push('kutu etikete biniyor: ' + dt.textContent); if (i && r.left < R(ks[i - 1]).right - 1) o.push('kutular çakışık: ' + dt.textContent); });
      });
      const t = R(document.querySelector('.ft-al-toplam')); document.querySelectorAll('.ft-al-toplam dt, .ft-al-toplam dd').forEach(e => { if (g(e) && (R(e).right > t.right + 1 || R(e).bottom > t.bottom + 1)) o.push('toplam taşıyor: ' + e.textContent); });
      return o;
    });
    ok('kutulu form: etiket kesilmez, kutular sütundan taşmaz ve birbirine binmez', kotu.length === 0, kotu.slice(0, 12).join(' | '));
    ok('satır tablosu pencereye sığar ya da kendi içinde kayar; pencere yana taşmaz', await p.$eval('.ft-al-pencere .pm-body', e => e.scrollWidth - e.clientWidth) <= 0, String(await p.$eval('.ft-al-satirlar', e => e.scrollWidth - e.clientWidth)));
    if ((await p.$$('.ft-al-dtablo tr[data-al-kalem]')).length > 1) {
      await p.click('.ft-al-dtablo tr[data-al-kalem]:nth-child(2) td');
      ok('kalem satırına tıklama seçer; oranları alttaki kutulara yazar', await p.evaluate(() => { const t = document.querySelectorAll('.ft-al-dtablo tr[data-al-kalem]')[1]; return t.getAttribute('aria-selected') === 'true' && document.querySelectorAll('.ft-al-dtablo tr[aria-selected="true"]').length === 1 && document.querySelector('[data-al-s-kdv-oran]').textContent === (t.getAttribute('data-kdv-oran') || '0'); }));
    }
    if (SF) ok('köprünün okumadığı künye / kâr oranı / tevkifat kodu uydurulmaz: kesik çizgili boş kutu', await p.$$eval('.ft-al-pencere [data-al-s-kar-orani], .ft-al-pencere [data-al-s-tev-kod]', l => l.length === 2 && l.every(e => e.classList.contains('ft-al-k--yok') && e.textContent.trim() === '')));
    else ok('ikinci satırın künyesi, kâr oranı ve tevkifat kodu kutulara gelir', await p.evaluate(() => ['a-kunye', 's-kunye', 'kar-orani', 'tev-kod'].map(k => (document.querySelector('.ft-al-pencere [data-al-s-' + k + ']') || { textContent: '?' }).textContent.trim()).join('|')) === '1000000000000000001||6|', await p.evaluate(() => ['a-kunye', 's-kunye', 'kar-orani', 'tev-kod'].map(k => (document.querySelector('.ft-al-pencere [data-al-s-' + k + ']') || { textContent: '?' }).textContent.trim()).join('|')));
    await p.click('label[for="ftAlSNot"]'); await bekle(100);
    ok('alttaki sekmeler: Notlar açılır, Nakliye kapanır', await goster(p, '.ft-al-sekme--not') && !(await goster(p, '.ft-al-sekme--nakliye')));
    await p.click('label[for="ftAlSNakliye"]');
    ok('odak pencerenin içinde', await p.evaluate(() => document.querySelector('.ft-al-pencere').contains(document.activeElement)));
    await shot(p, 'bilgisayar_fatura');
    await p.goBack();
    ok('tarayıcı Geri pencereyi kapatır', await kapandi(p) && !/(sebo|ref)=/.test(p.url()));
    await p.goForward();
    ok('İleri yeniden açar', await acildi(p, 705));
    await p.click('.ft-al-pencere .pm-close');
    ok('✕ kapatır', await kapandi(p));
    await git(p, SAYFA + '?id=' + ornek[SF ? 'satis' : 'alis']);
    ok('?id= ile gelince yerel fatura penceresi açık; Yazdır / Kopyala / İptal et var', await goster(p, '#ftAlPencere #ftDetay[data-id="' + ornek[SF ? 'satis' : 'alis'] + '"]') && /Yazdır/.test(await metin(p, '.ft-al-pencere .ft-islemler')) && /Kopyala/.test(await metin(p, '.ft-al-pencere .ft-islemler')));
    await p.click('.ft-al-pencere .ft-islemler [data-ft-modal="iptal"]:visible'); await bekle(450);
    ok('iptal penceresi fatura penceresinin üstünde', await p.evaluate(() => { const m = document.getElementById('ftModalIptal'); if (!m || m.hidden) return false; const r = m.querySelector('.pm-dialog').getBoundingClientRect(); return m.contains(document.elementFromPoint(r.left + r.width / 2, r.top + 20)); }));
    await p.keyboard.press('Escape'); await bekle(300);
    ok('Esc önce iptal penceresini kapatır, fatura açık kalır', await p.evaluate(() => document.getElementById('ftModalIptal').hidden && !document.getElementById('ftAlPencere').hidden));
    await p.keyboard.press('Escape');
    ok('doğrudan bağlantıdan gelince kapatma listeye döner (adres ?id= yok)', await kapandi(p) && !/id=/.test(p.url()), p.url());

    console.log('=== 2. Süzgeç ve form ===');
    await git(p, SAYFA); await p.click(satir(705) + ' td[data-col="belge_no"]'); await p.keyboard.press('Space'); await bekle(250);
    const bul = () => p.evaluate(() => { const d = document.getElementById('ftAlBul'); return [d.open, d.querySelector('[data-bul-kol]').value, d.querySelector('[data-bul-mod]').value, document.activeElement.hasAttribute('data-bul-metin')].join('|'); });
    ok('hücre seçiliyken Boşluk: Bul o sütunla açılır, Akıllı arama seçili, imleç yazı kutusunda', await bul() === 'true|belge_no|akilli|true', await bul());
    await shot(p, 'bilgisayar_bul');
    await p.keyboard.press('Escape'); await bekle(150);
    ok('Esc Bul penceresini kapatır, seçim durur', /^false/.test(await bul()) && await p.$eval('td.ft-al-hucre', e => e.getAttribute('data-col')) === 'belge_no');
    await p.click('[data-al-bul]'); await bekle(200);
    await p.fill('#ftAlBul [data-bul-metin]', '4412'); await Promise.all([p.waitForResponse(r => /parca=liste/.test(r.url())), p.keyboard.press('Enter')]); await bekle(420);
    ok('Belge No 4412 + Enter → tek satır; süzgeç çipi görünür, ilk satırın aynı sütunu seçili', (await p.$$('#ftAlListe tbody tr')).length === 1 && await goster(p, satir(712)) && /Belge No.*4412/.test(await metin(p, '#ftAlSuzgecler') || '') && await p.$eval('td.ft-al-hucre', e => e.getAttribute('data-col')) === 'belge_no', await metin(p, '#ftAlSuzgecler'));
    await p.keyboard.press('Space'); await bekle(200);
    ok('yeniden açınca yazılı süzgeç kutuda; "Boş Olan" yazı kutusunu kapatır', await p.$eval('#ftAlBul [data-bul-metin]', e => e.value) === '4412' && await (async () => { await p.selectOption('#ftAlBul [data-bul-mod]', 'bos'); return p.$eval('#ftAlBul [data-bul-metin]', e => e.disabled); })());
    await p.selectOption('#ftAlBul [data-bul-kol]', 'tarih'); await p.selectOption('#ftAlBul [data-bul-mod]', 'itibaren');
    ok('Tarih sütununda "Bu tarihten itibaren" takvim kutusu açar', await p.$eval('#ftAlBul [data-bul-metin]', e => e.type) === 'date');
    await p.click('#ftAlBul [data-bul-iptal]'); await bekle(150);
    await Promise.all([p.waitForResponse(r => /parca=liste/.test(r.url())), p.click('#ftAlSuzgecler .pf-filtre-chip a')]); await bekle(420);
    ok('çipteki × süzgeci kaldırır', (await p.$$('#ftAlListe tbody tr')).length === ADET && !(await p.$('#ftAlSuzgecler .pf-filtre-chip')));
    await git(p, SAYFA + '?ara=zzzyok');
    ok('sonuç yok mesajı görünür', await goster(p, '#ftSonucYok'));
    await git(p, SAYFA); await p.keyboard.press('F2'); await p.waitForSelector('#ftAlPencere:not([hidden]) #ftDzForm', { timeout: 8000 });
    const fk = await kutu(p, '#ftDzForm');
    ok('kurulum yokken F2: yine aynı pencere açılır, neyin eksik olduğu yazar, Kaydet kapalı', !!fk && fk.w >= 900 && await tasma(p) <= 0 && await goster(p, '[data-dz-kurulum]') && await p.$eval('#ftDzForm button[type=submit]', e => e.disabled), JSON.stringify(fk));
    await p.context().close();

    console.log('=== 3. Koyu tema ve geniş ekran ===');
    p = await sayfa({ width: 1920, height: 1080 }, { koyu: true });
    await git(p, SAYFA); await p.dblclick(satir(706) + ' td[data-col="tarih"]');
    ok('koyu tema: pencere açılır, zemin koyu', await acildi(p, 706) && await p.$eval('.ft-al-pencere', e => { const m = getComputedStyle(e).backgroundColor.match(/\d+/g).map(Number); return m[0] + m[1] + m[2] < 250; }));
    await shot(p, 'bilgisayar_koyu');
    await p.context().close();

    console.log('=== 4. Tablet 820 ve mobil 390 ===');
    p = await sayfa({ width: 820, height: 1180 }, { mobil: true });
    await git(p, SAYFA);
    ok('tablet: sayfa yana taşmaz, tablo kendi içinde kayar', await tasma(p) <= 0 && await p.$eval('.ft-al-kaydir', e => e.scrollWidth > e.clientWidth), String(await tasma(p)));
    await p.context().close();
    p = await sayfa({ width: 390, height: 844 }, { mobil: true, dsf: 2 });
    await git(p, SAYFA);
    ok('mobil liste: yatay taşma yok, satırlar kart', await tasma(p) <= 0 && await p.$eval(satir(701), e => getComputedStyle(e).display === 'grid' && e.getBoundingClientRect().height < 150), String(await tasma(p)));
    ok('mobil kart: belge no, tarih, ünvan, toplam görünür; diğer sütunlar gizli', await p.$eval(satir(701), e => [...e.cells].filter(c => c.getClientRects().length).length) === 4);
    ok('mobil düğmeler ≥44px, yana taşmaz', await p.$$eval('.ft-al-arac .pf-tb', l => l.filter(e => e.getClientRects().length).every(e => e.getBoundingClientRect().height >= 43.5 && e.getBoundingClientRect().right <= 391)));
    await p.tap('[data-al-bul]'); await bekle(300);
    ok('mobil Bul: ekrana sığar, kutular ≥16px yazı ve ≥44px', await p.$eval('#ftAlBul', e => { const r = e.getBoundingClientRect(); return e.open && r.left >= 0 && r.right <= 390 && r.width > 300; }) && await p.$$eval('#ftAlBul [data-bul-mod], #ftAlBul [data-bul-metin], #ftAlBul button', l => l.every(e => e.getBoundingClientRect().height >= 43.5 && (e.tagName === 'BUTTON' || parseFloat(getComputedStyle(e).fontSize) >= 16))));
    await shot(p, 'telefon_bul'); await p.tap('#ftAlBul [data-bul-iptal]'); await bekle(200);
    await shot(p, 'telefon_liste');
    await p.evaluate(s => document.querySelector(s).scrollIntoView({ block: 'center' }), satir(702)); await bekle(200);
    await shot(p, 'telefon_kartlar');
    await p.tap(satir(702) + ' td[data-col="cari_unvan"]');
    ok('mobil: karta dokununca pencere tam ekran açılır', await acildi(p, 702) && await p.$eval('.ft-al-pencere', e => { const r = e.getBoundingClientRect(); return Math.abs(r.width - 390) <= 1 && r.height >= 840; }));
    ok('mobil pencere: yana taşma yok, ✕ ≥44px', await tasma(p) <= 0 && await p.$eval('.ft-al-pencere .pm-body', e => e.scrollWidth - e.clientWidth) <= 0 && (await kutu(p, '.ft-al-pencere .pm-close')).h >= 44, String(await p.$eval('.ft-al-pencere .pm-body', e => e.scrollWidth - e.clientWidth)));
    await shot(p, 'telefon_fatura');
    await p.$eval('.ft-al-toplam', e => e.scrollIntoView({ block: 'center' })); await bekle(200);
    await shot(p, 'telefon_toplam');
    await p.$eval('.ft-al-durum', e => e.scrollIntoView({ block: 'end' })); await bekle(200);
    ok('mobil: işlem çubuğu ekranda, son bilgiyi örtmez', await p.evaluate(() => { document.querySelector('.ft-al-pencere .pm-body').scrollTop = 1e6; const d = document.querySelector('.ft-al-durum').getBoundingClientRect(), i = document.querySelector('.ft-al-pencere .ft-islemler').getBoundingClientRect(); return i.bottom <= innerHeight + 1 && i.height > 40 && d.bottom <= i.top + 1; }));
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
