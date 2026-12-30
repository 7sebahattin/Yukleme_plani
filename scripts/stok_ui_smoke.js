// =========================================================
// scripts/stok_ui_smoke.js — "Stok (muhasebe)" TARAYICI uçtan uca testi (gerçek PHP + gerçek assets/stok.js) — Parça A + B
//   node scripts/stok_ui_smoke.js        → çıkış 0 = geçti (Playwright yoksa ATLANIR)
//   STOK_SHOT=<klasör>                   → ekran görüntüleri (A_pc / A_mobil · B_form_pc / B_form_mobil / B_transfer_pc + diğerleri; repoya konmaz)
//
// Sahte yanıt YOK: scripts/_stok_e2e_sunucu.js her isteği scripts/_stok_istek.php alt süreciyle GERÇEK stok_*.php sayfalarında
// çalıştırır (gerçek config/helpers.php kabuğu + stok_core + stok_ui) ve assets/'i diskten sunar. Durum dosya SQLite'ta kalıcıdır;
// DB gerçeği scripts/stok_ui_e2e_say.php ile okunur. Canlı DB'ye / migrasyona HİÇ dokunulmaz.
// Bölümler: 1 kartlar masaüstü 1366 (tek ekran, süzgeç, master-detail, kart oluştur/düzenle/pasifleştir/sil) · 2 tanımlar 1366 ·
//           3 tablet 820 · 4 mobil 390 (liste→detay→geri, alt çubuk, ≥44px, ≥16px, taşma, modal) · 5 şema yok / boş ·
//           6 fişler 1366 (Enter/Ctrl+S giriş, master-detail, iptal, kopya, yetersiz→Yine de kaydet, transfer, dönüşüm sayfası 410 + sekme yok + v558 dönüşüm izi/reddi, kantar + cari) · 7 fiş formu 390.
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
const { baslat } = require('./_stok_e2e_sunucu.js');
const TMP = fs.mkdtempSync(path.join(os.tmpdir(), 'stok_ui_'));
const SHOT = process.env.STOK_SHOT || '';
let fail = 0, n = 0, dbNo = 0;
const ok = (ad, k, ip) => { n++; if (!k) fail++; console.log(ad.padEnd(100) + (k ? 'OK' : '*** FAIL' + (ip !== undefined ? '\n    → ' + ip : ''))); };
const bekle = ms => new Promise(r => setTimeout(r, ms));
const hatalar = [];

async function ortam(mod) {
  const db = path.join(TMP, 'stok' + (++dbNo) + '.sqlite');
  execFileSync('php', [path.join(__dirname, 'stok_ui_e2e_setup.php'), db, mod || 'ornek'], { cwd: ROOT, stdio: 'pipe' });
  const srv = await baslat({ db, sid: 'stokE2E' + dbNo });
  srv.say = () => JSON.parse(execFileSync('php', [path.join(__dirname, 'stok_ui_e2e_say.php'), db], { cwd: ROOT }).toString());
  srv.sayi = re => srv.istekler.filter(i => re.test(i.yontem + ' ' + i.url)).length;
  return srv;
}
async function sayfa(browser, srv, vp, o) {
  o = o || {};
  const ctx = await browser.newContext({ viewport: vp, locale: 'tr-TR', serviceWorkers: 'block', deviceScaleFactor: 1, hasTouch: !!o.dokunmatik, isMobile: !!o.dokunmatik });
  const p = await ctx.newPage();
  p.on('pageerror', e => hatalar.push('[' + vp.width + '] pageerror: ' + e.message));
  p.on('console', m => { if (m.type() === 'error' && !/^Failed to load resource/.test(m.text())) hatalar.push('[' + vp.width + '] console: ' + m.text()); });
  p.on('response', r => { if (r.status() >= 500) hatalar.push('[' + vp.width + '] HTTP ' + r.status() + ' ' + r.url()); });
  p.on('dialog', d => d.accept());
  p.srv = srv; p.url0 = srv.url;
  return p;
}
const git = (p, yol) => p.goto(p.url0 + '/' + yol, { waitUntil: 'load' });
const tasma = p => p.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
const goster = (p, s) => p.$eval(s, e => !!(e.getClientRects().length) && getComputedStyle(e).visibility !== 'hidden').catch(() => false);
const metin = (p, s) => p.$eval(s, e => e.textContent.replace(/\s+/g, ' ').trim()).catch(() => null);
const gorunurSay = (p, s) => p.$$eval(s, l => l.filter(e => e.getClientRects().length).length);
const kisaBekle = async (p, fn, arg, ms) => { try { await p.waitForFunction(fn, arg, { timeout: ms || 6000 }); return true; } catch (e) { return false; } };
async function yenilenmeBekle(p, n0) {
  for (let i = 0; i < 80 && p.srv.sayi(/^POST \/stok_kaydet/) <= n0; i++) await bekle(100);
  await bekle(300); await p.waitForLoadState('load');
  await kisaBekle(p, () => document.readyState === 'complete');
  await bekle(250);
}
const postSay = p => p.srv.sayi(/^POST \/stok_kaydet/);
async function modalAcik(p, id) { const r = await kisaBekle(p, i => { const m = document.getElementById(i); return m && !m.hidden && m.getBoundingClientRect().height > 50; }, id, 3000); await bekle(120); return r; }
async function detayBekle(p, id) { return await kisaBekle(p, i => { const d = document.getElementById('stDetay'); return d && d.getAttribute('data-id') === String(i) && !d.classList.contains('st-yukleniyor') && d.querySelector('.st-unvan'); }, id, 6000); }
const shot = async (p, ad) => { if (SHOT) { fs.mkdirSync(SHOT, { recursive: true }); await p.screenshot({ path: path.join(SHOT, ad + '.png') }); } };
const toastMetin = p => metin(p, '.st-toast:not([hidden])');
// Görünür etkileşim öğelerinden 44px altında kalanlar (kapsam içinde)
const kucukHedef = (p, kapsam) => p.evaluate(k => [...document.querySelectorAll(k + ' a, ' + k + ' button, ' + k + ' select, ' + k + ' input:not([type=hidden]):not([type=checkbox]), ' + k + ' .st-aktif, ' + k + ' .st-onay')]
  .filter(e => e.getClientRects().length && getComputedStyle(e).visibility !== 'hidden' && !e.closest('[hidden]') && !e.closest('.pm-overlay[hidden]') && !e.closest('label.st-aktif, label.st-onay') )
  .map(e => { const r = e.getBoundingClientRect(); return { s: e.tagName + '.' + String(e.className).split(' ')[0] + ':' + (e.textContent || e.name || '').trim().slice(0, 14), h: Math.round(r.height), w: Math.round(r.width) }; })
  .filter(x => x.h < 44 || x.w < 44), kapsam);
const kucukYazi = (p, kapsam) => p.evaluate(k => [...document.querySelectorAll(k + ' input:not([type=hidden]):not([type=checkbox]), ' + k + ' select, ' + k + ' textarea')]
  .filter(e => e.getClientRects().length).filter(e => parseFloat(getComputedStyle(e).fontSize) < 16).map(e => e.name || e.id || e.type), kapsam);

(async () => {
  let browser; const sunucular = [];
  try {
    browser = await pw.chromium.launch(process.env.PW_CHROMIUM ? { executablePath: process.env.PW_CHROMIUM } : {});

    // ───────────────────────────────────────── 1. KARTLAR — masaüstü 1366x800
    console.log('\n=== 1. Kartlar (1366x800) ===');
    const S1 = await ortam(); sunucular.push(S1);
    const D0 = S1.say();
    const p = await sayfa(browser, S1, { width: 1366, height: 800 });
    await git(p, 'stok_kartlari.php?id=1');
    await detayBekle(p, 1);
    ok('sayfa açıldı: başlık + detay (DOMATES (SALKIM))', /Stok Kartları/.test(await p.title()) && (await metin(p, '#stDetay .st-unvan')) === 'DOMATES (SALKIM)');
    ok('sidebar görünür; topbar + bottomnav gizli', await goster(p, 'aside.desktop-sidebar') && !(await goster(p, '.bottomnav')));
    const tek = await p.evaluate(() => {
      const L = document.getElementById('stListeKol').getBoundingClientRect(), D = document.getElementById('stDetay').getBoundingClientRect(), ul = document.getElementById('stListe');
      return { sayfaKayar: document.documentElement.scrollHeight - document.documentElement.clientHeight, yanyana: L.right <= D.left + 1 && Math.abs(L.top - D.top) < 4,
        solW: Math.round(L.width), sagW: Math.round(D.width), listeKayar: getComputedStyle(ul).overflowY, altVh: Math.round(D.bottom) <= innerHeight };
    });
    ok('TEK EKRAN: sayfa kaydırılmaz, liste + detay yan yana, ikisi de ekranda', tek.sayfaKayar <= 2 && tek.yanyana && tek.altVh, JSON.stringify(tek));
    ok('sol sütun 300–380px, sağ panel ≥ 600px; liste kendi içinde kayar', tek.solW >= 300 && tek.solW <= 381 && tek.sagW >= 600 && tek.listeKayar === 'auto', JSON.stringify(tek));
    ok('yatay taşma yok', (await tasma(p)) <= 0);
    ok('bakiye kutuları: Toplam 14.300 kg + Merkez/Şube + Ort. maliyet (Değer alt satırda)', (await metin(p, '#stDetay .st-bk-kutu .st-bk-deger')) === '14.300 kg' && (await gorunurSay(p, '#stDetay .st-bk-kutu')) === 4 && /Değer \d/.test(await metin(p, '#stDetay .st-bk-alt')));
    ok('hareket tablosu görünür (≥768), 6 satır, mobil kartlar gizli', (await gorunurSay(p, '#stDetay .st-tablo tbody tr')) === 6 && (await gorunurSay(p, '#stDetay .st-hk')) === 0);
    ok('hareket tablosu kendi içinde kayar (overflow auto)', await p.$eval('#stDetay .st-hareket-kaydir', e => getComputedStyle(e).overflow.includes('auto')));
    await shot(p, 'A_pc');
    await shot(p, 'kartlar_1366');

    // süzgeç
    ok('varsayılan "Aktif" çipi: 7 görünür satır, sayaç "7 kart"', (await gorunurSay(p, '#stListe a.st-satir')) === 7 && (await metin(p, '#stSayi')) === '7 kart');
    await p.click('.st-cip[data-deger="pasif"]');
    ok('Pasif çipi: yalnız LİMON (YERLİ)', (await gorunurSay(p, '#stListe a.st-satir')) === 1 && /LİMON/.test(await metin(p, '#stListe li:not([hidden]) .st-satir-ust')));
    await p.click('.st-cip[data-deger="kritik"]');
    ok('Kritik altı çipi: 2 satır (Patlıcan, Euro Palet), kırmızı Kritik rozetli', (await gorunurSay(p, '#stListe a.st-satir')) === 2 && (await gorunurSay(p, '#stListe .st-rozet--kritik')) === 2);
    await p.click('.st-cip[data-deger="tumu"]');
    await p.keyboard.press('Escape');
    await p.click('body', { position: { x: 700, y: 5 } }).catch(() => {});
    await p.keyboard.press('/');
    ok('"/" kısayolu aramaya odaklar', await p.evaluate(() => document.activeElement && document.activeElement.id === 'stArama'));
    await p.keyboard.type('palet');
    ok('arama "palet": 1 satır (EURO PALET); URL ?ara=PALET', (await gorunurSay(p, '#stListe a.st-satir')) === 1 && /ara=PALET/i.test(p.url()));
    await p.keyboard.press('Escape');
    ok('Esc aramayı temizler: Tümü 8 satır', (await gorunurSay(p, '#stListe a.st-satir')) === 8);
    await p.selectOption('select[data-filtre="tip"]', 'malzeme');
    ok('tip=Malzeme: 3 satır', (await gorunurSay(p, '#stListe a.st-satir')) === 3);
    await p.selectOption('select[data-filtre="tip"]', '');

    // master-detail
    const yuk0 = S1.sayi(/^GET \/stok_kartlari\.php\?id=2$/);
    await p.click('#stListe a.st-satir[data-id="2"]');
    ok('liste satırı → detay sayfa yenilemeden (parca=detay) yüklenir; URL ?id=2', await detayBekle(p, 2) && /[?&]id=2/.test(p.url()) && S1.sayi(/parca=detay/) >= 1 && S1.sayi(/^GET \/stok_kartlari\.php\?id=2$/) === yuk0);
    ok('seçili satır aria-current; eski seçim kalktı', (await p.$eval('#stListe a.st-satir[data-id="2"]', e => e.getAttribute('aria-current'))) === 'true' && (await p.$eval('#stListe a.st-satir[data-id="1"]', e => e.getAttribute('aria-current'))) === null);
    await p.focus('#stListe a.st-satir[data-id="2"]');
    await p.keyboard.press('ArrowDown');
    ok('↓ tuşu sonraki görünür satıra odak taşır', await p.evaluate(() => document.activeElement && document.activeElement.classList.contains('st-satir') && document.activeElement.getAttribute('data-id') !== '2'));
    await p.goBack(); await bekle(400);
    ok('tarayıcı geri → önceki kart (id=1) detayı', await detayBekle(p, 1));

    // yeni kart
    await p.click('.st-liste-ust [data-st-modal="kart"]');
    ok('+ Yeni → kart modalı açılır; başlık "Yeni stok kartı"; kod önerisi STK-0009; odak Ad alanında', await modalAcik(p, 'stModalKart') && (await metin(p, '#stKartBaslik')) === 'Yeni stok kartı'
      && (await p.inputValue('#stModalKart [name="kod"]')) === 'STK-0009' && await p.evaluate(() => document.activeElement && document.activeElement.name === 'ad'));
    const dlg = await p.$eval('#stModalKart .pm-dialog', e => { const r = e.getBoundingClientRect(); return { z: +getComputedStyle(e.closest('.pm-overlay')).zIndex, ust: r.top >= 0, alt: r.bottom <= innerHeight }; });
    ok('modal z-index ≥ 600, ekran içinde', dlg.z >= 600 && dlg.ust && dlg.alt, JSON.stringify(dlg));
    let n0 = postSay(p);
    await p.click('#stModalKart button[type="submit"]');
    ok('boş Ad → istemci uyarısı (Zorunlu alan), istek gitmez', (await metin(p, '#stModalKart .st-hata')) === 'Zorunlu alan.' && postSay(p) === n0);
    await p.fill('#stModalKart [name="ad"]', 'X');
    await p.click('#stModalKart button[type="submit"]');
    ok('kısa Ad → sunucu 422 alan hatası modalda (modal açık kalır)', await kisaBekle(p, () => { const e = document.querySelector('#stModalKart .st-hata'); return e && /en az 2/.test(e.textContent); }) && await goster(p, '#stModalKart .pm-dialog'));
    await p.fill('#stModalKart [name="ad"]', 'Test Ambalaj Bandı');
    await p.selectOption('#stModalKart [name="tip"]', 'malzeme');
    await p.selectOption('#stModalKart [name="ana_birim"]', 'adet');
    await p.selectOption('#stModalKart [name="cevrim_birim"]', 'koli');
    await p.fill('#stModalKart [name="cevrim_katsayi"]', '36');
    await p.fill('#stModalKart [name="kritik_seviye"]', '50');
    n0 = postSay(p);
    await p.keyboard.press('Control+Enter');
    await yenilenmeBekle(p, n0);
    let D = S1.say();
    const yeniId = Math.max(...Object.keys(D.kartlar).map(Number));
    ok('Ctrl+Enter kaydeder: DB +1 kart (STK-0009, adet, koli×36, kritik 50)', D.kart === D0.kart + 1 && D.kartlar[yeniId].kod === 'STK-0009' && D.kartlar[yeniId].birim === 'adet' && D.kartlar[yeniId].cevrim === 36000 && D.kartlar[yeniId].kritik === 50000, JSON.stringify(D.kartlar[yeniId]));
    ok('yeni kartın detayına gidildi (?id=yeni) + toast', /[?&]id=\d+/.test(p.url()) && (await metin(p, '#stDetay .st-unvan')) === 'TEST AMBALAJ BANDI' && /kaydedildi/.test(await toastMetin(p) || ''));
    ok('yeni kart: bakiye 0 adet, Kritik rozetli (0 ≤ 50), hareket yok, Sil etkin', /^0 adet/.test(await metin(p, '#stDetay .st-bk-deger')) && await goster(p, '#stDetay .st-bk-kutu--kritik') && /Henüz stok hareketi yok/.test(await metin(p, '#stDetay .st-hareket')) && await goster(p, '#stDetay [data-st-islem="kart_sil"]'));

    // düzenle (hareketli kart)
    await git(p, 'stok_kartlari.php?id=1'); await detayBekle(p, 1);
    await p.click('#stDetay [data-st-modal="kart"][data-duzenle="1"]');
    ok('Düzenle → modal değerlerle dolu (ad, kod, çevrim 8, kritik 1.000); ana birim kilidi uyarısı görünür', await modalAcik(p, 'stModalKart') && (await metin(p, '#stKartBaslik')) === 'Kartı düzenle'
      && (await p.inputValue('#stModalKart [name="ad"]')) === 'DOMATES (SALKIM)' && (await p.inputValue('#stModalKart [name="cevrim_katsayi"]')) === '8' && (await p.inputValue('#stModalKart [name="kritik_seviye"]')) === '1.000'
      && await goster(p, '#stModalKart [data-birim-kilit]'));
    await p.selectOption('#stModalKart [name="ana_birim"]', 'adet');
    n0 = postSay(p);
    await p.click('#stModalKart button[type="submit"]');
    ok('hareketli kartın ana birimi değiştirilemez → alan hatası', await kisaBekle(p, () => { const e = document.querySelector('#stModalKart .st-hata'); return e && /kilitli/.test(e.textContent); }) && S1.say().kartlar['1'].birim === 'kg');
    await p.selectOption('#stModalKart [name="ana_birim"]', 'kg');
    await p.fill('#stModalKart [name="ad"]', 'Domates (Salkım) Ekstra');
    await p.fill('#stModalKart [name="kritik_seviye"]', '20.000');
    n0 = postSay(p);
    await p.click('#stModalKart button[type="submit"]');
    await yenilenmeBekle(p, n0);
    D = S1.say();
    ok('düzenleme kaydedildi: ad + kritik 20.000 (DB); detay yenilendi; artık KRİTİK', D.kartlar['1'].ad === 'DOMATES (SALKIM) EKSTRA' && D.kartlar['1'].kritik === 20000000 && (await metin(p, '#stDetay .st-unvan')) === 'DOMATES (SALKIM) EKSTRA' && await goster(p, '#stDetay .st-bk-kutu--kritik'));
    await p.click('#stDetay [data-st-modal="kart"][data-duzenle="1"]'); await modalAcik(p, 'stModalKart');
    await p.keyboard.press('Escape');
    ok('Esc modalı kapatır, odak Düzenle düğmesine döner', await kisaBekle(p, () => document.getElementById('stModalKart').hidden) && await p.evaluate(() => document.activeElement && document.activeElement.getAttribute('data-duzenle') === '1'));

    // pasifleştir / aktifleştir
    n0 = postSay(p);
    await p.click('#stDetay [data-st-islem="kart_durum"]');
    await yenilenmeBekle(p, n0);
    ok('Pasifleştir: DB aktif=0, Pasif rozeti + uyarı (bakiye ≠ 0 uyarısı toast\'ta)', S1.say().kartlar['1'].aktif === 0 && /Pasif/.test(await metin(p, '#stDetay .st-baslik .st-rozet')) && /bakiyesi sıfır değil/.test(await toastMetin(p) || ''));
    n0 = postSay(p);
    await p.click('#stDetay [data-st-islem="kart_durum"]');
    await yenilenmeBekle(p, n0);
    ok('Aktifleştir: DB aktif=1', S1.say().kartlar['1'].aktif === 1 && (await metin(p, '#stDetay [data-st-islem="kart_durum"]')) === 'Pasifleştir');
    ok('hareketli kartta Sil devre dışı', await p.$eval('#stDetay .st-islemler button.st-tehlike', e => e.disabled));

    // sil (hareketsiz)
    await git(p, 'stok_kartlari.php?id=7'); await detayBekle(p, 7);
    n0 = postSay(p);
    await p.click('#stDetay [data-st-islem="kart_sil"]');
    await yenilenmeBekle(p, n0);
    D = S1.say();
    ok('Sil (onaylı): DB\'den kalktı, liste sayfasına dönüldü, toast', !D.kartlar['7'] && /stok_kartlari\.php$/.test(p.url().replace(/\?.*$/, '')) && !/id=7/.test(p.url()) && /silindi/.test(await toastMetin(p) || ''));
    ok('silinen kart listede yok', (await p.$('#stListe a.st-satir[data-id="7"]')) === null);
    ok('audit satırları arttı (create/update/deactivate/activate/delete)', D.audit >= D0.audit + 5, `${D0.audit} → ${D.audit}`);

    // ───────────────────────────────────────── 2. TANIMLAR 1366
    console.log('\n=== 2. Tanımlar (1366x800) ===');
    await git(p, 'stok_tanimlari.php');
    ok('tanımlar açıldı: 4 sekme (v611 + Ambalaj Tipleri; İçe Aktar yok), Gruplar paneli görünür', (await gorunurSay(p, '.st-tanim-nav-oge')) === 4 && !(await p.$('#stTabIce')) && await goster(p, '#stPanelGrup') && !(await goster(p, '#stPanelCikis')));
    ok('yatay taşma yok', (await tasma(p)) <= 0);
    await shot(p, 'tanimlar_1366');
    await p.fill('#stPanelGrup .st-tanim-ekle [name="ad"]', 'Kuru Gıda');
    n0 = postSay(p);
    await p.keyboard.press('Enter');
    await yenilenmeBekle(p, n0);
    D = S1.say();
    ok('Enter ile grup eklendi (DB grup 4), listede görünür', D.tanim.grup === 4 && /KURU GIDA/.test(await metin(p, '#stPanelGrup .st-tanim-liste')));
    await p.click('#stTabCikis');
    ok('Çıkış Nedenleri sekmesi: panel görünür, URL sekme=cikis_neden, 6 sistem nedeni kilitli', await goster(p, '#stPanelCikis') && !(await goster(p, '#stPanelGrup')) && /sekme=cikis_neden/.test(p.url()) && (await gorunurSay(p, '#stPanelCikis .st-rozet--kilit')) === 6);
    const fire = D.tanimlar.find(t => t.tur === 'cikis_neden' && t.ad === 'FİRE');
    n0 = postSay(p);
    await p.click(`#stPanelCikis input[role="switch"][data-id="${fire.id}"]`);
    await yenilenmeBekle(p, n0);
    ok('aktif anahtarı: FİRE pasifleşti (DB), panel yeniden Çıkış sekmesinde', +S1.say().tanimlar.find(t => t.id === fire.id).aktif === 0 && await goster(p, '#stPanelCikis'));
    await p.click(`#stPanelCikis li[data-id="${fire.id}"] [data-tanim-duzen]`);
    ok('sistem nedeni düzenle: ad readonly, sıra düzenlenebilir', await p.$eval(`#stPanelCikis li.st-tanim-satir--duzen:not([hidden]) [name="ad"]`, e => e.readOnly));
    await p.fill('#stPanelCikis li.st-tanim-satir--duzen:not([hidden]) [name="sira"]', '5');
    n0 = postSay(p);
    await p.click('#stPanelCikis li.st-tanim-satir--duzen:not([hidden]) button[type="submit"]');
    await yenilenmeBekle(p, n0);
    ok('sıra kaydedildi (FİRE sira=5, ilk sırada)', +S1.say().tanimlar.find(t => t.id === fire.id).sira === 5 && /^FİRE/.test(await metin(p, '#stPanelCikis .st-tanim-liste li:first-child .st-tanim-ad')));
    const kuru = S1.say().tanimlar.find(t => t.ad === 'KURU GIDA');
    await git(p, 'stok_tanimlari.php?sekme=grup');
    n0 = postSay(p);
    await p.click(`#stPanelGrup li[data-id="${kuru.id}"] button.st-tehlike`);
    await yenilenmeBekle(p, n0);
    ok('kullanılmayan grup silindi (onaylı)', !S1.say().tanimlar.find(t => t.id === kuru.id));
    ok('İçe Aktar sekmesi/paneli kaldırıldı (#stTabIce ve #stPanelIce yok)', !(await p.$('#stTabIce')) && !(await p.$('#stPanelIce')));
    await p.context().close();

    // ───────────────────────────────────────── 3. TABLET 820
    console.log('\n=== 3. Tablet (820x1180) ===');
    const t = await sayfa(browser, S1, { width: 820, height: 1180 });
    await git(t, 'stok_kartlari.php');
    ok('[820] liste görünür, detay gizli, 2 kolon kart ızgarası, taşma yok', await goster(t, '#stListeKol') && !(await goster(t, '#stDetay')) && (await tasma(t)) <= 0
      && await t.$eval('#stListe', e => getComputedStyle(e).gridTemplateColumns.split(' ').length === 2));
    await git(t, 'stok_kartlari.php?id=1');
    ok('[820] detay: tablo görünür, ← Liste görünür, taşma yok', await goster(t, '#stDetay .st-tablo') && await goster(t, '.st-geri') && (await tasma(t)) <= 0);
    await t.context().close();

    // ───────────────────────────────────────── 4. MOBİL 390x844
    console.log('\n=== 4. Mobil (390x844) ===');
    const S4 = await ortam(); sunucular.push(S4);
    const m = await sayfa(browser, S4, { width: 390, height: 844 }, { dokunmatik: true });
    await git(m, 'stok_kartlari.php');
    ok('[390] liste: bottomnav + topbar görünür, sidebar gizli, detay gizli', await goster(m, '.bottomnav') && await goster(m, '.topbar') && !(await goster(m, 'aside.desktop-sidebar')) && await goster(m, '#stListeKol') && !(await goster(m, '#stDetay')));
    ok('[390] yatay taşma yok', (await tasma(m)) <= 0);
    let kh = await kucukHedef(m, '#stListeKol');
    ok('[390] liste: dokunma hedefleri ≥ 44px (arama, +Yeni, çipler, select, satırlar)', kh.length === 0, JSON.stringify(kh));
    let ky = await kucukYazi(m, '.stok');
    ok('[390] liste: girdiler font-size ≥ 16px', ky.length === 0, ky.join(','));
    ok('[390] liste satırı ≥ 64px yükseklik', await m.$eval('#stListe a.st-satir', e => e.getBoundingClientRect().height >= 63.5));
    await shot(m, 'A_mobil');
    await shot(m, 'kartlar_390_liste');
    await m.tap('#stListe a.st-satir[data-id="1"]');
    await m.waitForLoadState('load');
    ok('[390] satıra dokun → tam sayfa detay (?id=1), liste gizli, ← Liste görünür', await detayBekle(m, 1) && /id=1/.test(m.url()) && !(await goster(m, '#stListeKol')) && await goster(m, '.st-geri'));
    ok('[390] detay: taşma yok; hareketler KART görünümünde (tablo gizli)', (await tasma(m)) <= 0 && (await gorunurSay(m, '#stDetay .st-hk')) === 6 && !(await goster(m, '#stDetay .st-hareket-kaydir')));
    await m.evaluate(() => window.scrollTo(0, document.body.scrollHeight)); await bekle(200);
    const bar = await m.evaluate(() => { const b = document.querySelector('#stDetay .st-islemler').getBoundingClientRect(), bn = document.querySelector('.bottomnav').getBoundingClientRect(); return { altBar: Math.round(b.bottom), ustBn: Math.round(bn.top), gor: b.height > 0 && b.top >= 0, h: Math.round(b.height) }; });
    ok('[390] alt sabit eylem çubuğu bottomnav\'ın ÜSTÜNDE (çakışma yok)', bar.gor && bar.altBar <= bar.ustBn + 1, JSON.stringify(bar));
    kh = await kucukHedef(m, '#stDetay');
    ok('[390] detay: dokunma hedefleri ≥ 44px (Düzenle/Pasifleştir/Sil, ← Liste, fiş bağlantıları hariç metin içi)', kh.filter(x => !/^A\.:(GRS|CKS)/.test(x.s)).length === 0, JSON.stringify(kh));
    await shot(m, 'kartlar_390_detay');
    await m.tap('#stDetay [data-st-modal="kart"][data-duzenle="1"]');
    await modalAcik(m, 'stModalKart'); await bekle(300);
    const mm = await m.evaluate(() => {
      const d = document.querySelector('#stModalKart .pm-dialog'), f = d.querySelector('.pm-footer').getBoundingClientRect(), b = d.querySelector('.pm-body');
      const kucuk = [...d.querySelectorAll('input:not([type=hidden]):not([type=checkbox]), select, textarea')].filter(e => parseFloat(getComputedStyle(e).fontSize) < 16).map(e => e.name);
      const dok = [...d.querySelectorAll('.btn, .pm-close')].filter(e => e.getClientRects().length).map(e => e.getBoundingClientRect()).filter(r => r.height < 44 || r.width < 44).length;
      b.scrollTop = b.scrollHeight;
      const son = d.querySelector('[name="notlar"]').getBoundingClientRect();
      return { footAlt: Math.round(f.bottom), vh: innerHeight, kucuk, dok, kaydi: b.scrollTop > 0, sonGor: son.bottom <= f.top + 1 && son.top >= 0, tasma: document.documentElement.scrollWidth - document.documentElement.clientWidth };
    });
    ok('[390] modal: footer ekranda, gövde kaydırılır, son alan (Notlar) footer üstünde', mm.footAlt <= mm.vh + 1 && mm.kaydi && mm.sonGor, JSON.stringify(mm));
    ok('[390] modal: girdiler ≥ 16px, düğmeler ≥ 44px, taşma yok', mm.kucuk.length === 0 && mm.dok === 0 && mm.tasma <= 0, JSON.stringify(mm));
    await shot(m, 'kart_modal_390');
    await m.tap('#stModalKart .pm-close');
    await kisaBekle(m, () => document.getElementById('stModalKart').hidden);
    await m.tap('.st-geri');
    await m.waitForLoadState('load');
    ok('[390] ← Liste → liste geri gelir', await kisaBekle(m, () => document.getElementById('stListeKol').getClientRects().length > 0 && !document.getElementById('stDetay').getClientRects().length));
    await git(m, 'stok_tanimlari.php');
    ok('[390] tanımlar: taşma yok, girdiler ≥ 16px', (await tasma(m)) <= 0 && (await kucukYazi(m, '.stok')).length === 0);
    kh = await kucukHedef(m, '#stPanelGrup');
    ok('[390] tanımlar: dokunma hedefleri ≥ 44px', kh.length === 0, JSON.stringify(kh));
    await shot(m, 'tanimlar_390');
    await m.context().close();

    // ───────────────────────────────────────── 5. ŞEMA YOK / BOŞ
    console.log('\n=== 5. Şema yok / boş ===');
    const S5 = await ortam('sema'); sunucular.push(S5);
    const s = await sayfa(browser, S5, { width: 1366, height: 800 });
    await git(s, 'stok_kartlari.php');
    ok('şema yok: uyarı kartı + migrate.php#stok bağlantısı', /Stok tabloları kurulmamış/.test(await metin(s, '.st-uyari') || '') && await goster(s, '.st-uyari a[href*="migrate.php#stok"]'));
    await s.context().close();
    const S6 = await ortam('bos'); sunucular.push(S6);
    const b = await sayfa(browser, S6, { width: 1366, height: 800 });
    await git(b, 'stok_kartlari.php?yeni=1');
    ok('boş: "Henüz stok kartı yok"; ?yeni=1 modalı açık gelir (kod STK-0001); URL\'den yeni silinir', /Henüz stok kartı yok/.test(await metin(b, '.st-bos') || '') && await modalAcik(b, 'stModalKart')
      && (await b.inputValue('#stModalKart [name="kod"]')) === 'STK-0001' && !/yeni=1/.test(b.url()));
    await b.fill('#stModalKart [name="ad"]', 'İlk Kart');
    n0 = b.srv.sayi(/^POST \/stok_kaydet/);
    await b.click('#stModalKart button[type="submit"]');
    for (let i = 0; i < 80 && b.srv.sayi(/^POST \/stok_kaydet/) <= n0; i++) await bekle(100);
    await bekle(400); await b.waitForLoadState('load');
    ok('boş DB\'de ilk kart kaydedildi → detayı açık', S6.say().kart === 1 && await detayBekle(b, 1));
    await b.context().close();

    // ───────────────────────────────────────── 6. FİŞLER — masaüstü 1366x800 (Parça B)
    console.log('\n=== 6. Fişler (1366x800) ===');
    const S7 = await ortam('fisler'); sunucular.push(S7);
    const E0 = S7.say();
    const fp = await sayfa(browser, S7, { width: 1366, height: 800 });
    const fpost = () => S7.sayi(/^POST \/stok_kaydet/);
    const kartYaz = async (p, sec, metin) => { await p.fill(sec, metin); await p.press(sec, 'Enter'); };
    await git(fp, 'stok_giris_fisleri.php?yeni=1');
    await kisaBekle(fp, () => !!document.querySelector('#sgPencere:not([hidden]) #sgFisForm'));
    const sgPencereOk = await fp.evaluate(() => {
      const w = document.querySelector('#sgPencere .sg-pencere').getBoundingClientRect();
      const d = document.querySelector('#sgDetay .sg-durum').getBoundingClientRect();
      return { w: Math.round(w.width), dIc: d.bottom <= w.bottom + 2 && d.top >= w.top };
    });
    ok('[1366] giriş formu: SEBO ikizi pencere + liste + alt durum çubuğu ekranda', sgPencereOk.w >= 620 && sgPencereOk.dIc && await goster(fp, '#sgListe'), JSON.stringify(sgPencereOk));
    ok('[1366] taşma yok; satır tablosu başlıklı (thead görünür)', (await tasma(fp)) <= 0 && await goster(fp, '#sgSatirTablo thead'));
    await fp.selectOption('#sgFisForm [name="neden_id"]', { label: 'ALIŞ' });
    await fp.fill('#sgFisForm [name="evrak_no"]', 'IRS-E2E');
    await fp.fill('#sgSatirGovde tr:nth-child(1) [name="kart_ara[]"]', 'STK-0002 — BİBER (DOLMALIK)');
    await fp.dispatchEvent('#sgSatirGovde tr:nth-child(1) [name="kart_ara[]"]', 'change');
    ok('kart seçilince birim (kg) ve kart KDV (%1) otomatik dolar', (await fp.inputValue('#sgSatirGovde tr:nth-child(1) [name="kart_id[]"]')) === '2'
      && (await fp.inputValue('#sgSatirGovde tr:nth-child(1) [name="birim[]"]')) === 'kg'
      && (await fp.inputValue('#sgSatirGovde tr:nth-child(1) [name="kdv_orani[]"]')) === '1');
    await fp.fill('#sgSatirGovde tr:nth-child(1) [name="miktar[]"]', '100');
    n0 = fpost();
    await fp.press('#sgSatirGovde tr:nth-child(1) [name="miktar[]"]', 'Enter');
    await bekle(250);
    ok('Enter (Miktar): kayıt isteği gitmez, odak sonraki kutuya (Birimi) geçer', fpost() === n0
      && await fp.evaluate(() => !document.getElementById('sgPencere').hidden && document.activeElement && document.activeElement.name === 'birim[]'),
      'post=' + (fpost() - n0) + ' active=' + await fp.evaluate(() => document.activeElement && document.activeElement.name));
    await fp.fill('#sgSatirGovde tr:nth-child(1) [name="birim_fiyat[]"]', '20');
    await fp.fill('#sgSatirGovde tr:nth-child(1) [name="indirim_orani[]"]', '10');
    ok('indirim %10: matrah 1.800,00 ₺', (await metin(fp, '[data-sg-top="matrah"]')) === '1.800,00 ₺', await metin(fp, '[data-sg-top="matrah"]'));
    await fp.fill('#sgSatirGovde tr:nth-child(1) [name="indirim_orani[]"]', '');
    ok('indirim silinince matrah 2.000,00 ₺', (await metin(fp, '[data-sg-top="matrah"]')) === '2.000,00 ₺', await metin(fp, '[data-sg-top="matrah"]'));
    n0 = fpost();
    await fp.focus('#sgSatirGovde tr:nth-child(1) [name="lot[]"]');
    await fp.press('#sgSatirGovde tr:nth-child(1) [name="lot[]"]', 'Enter');
    ok('son kutuda Enter → kayıt isteği gitmez, YENİ SATIR açılır ve odak yeni satırın ürün alanında', fpost() === n0
      && (await gorunurSay(fp, '#sgSatirGovde tr')) === 2
      && await fp.evaluate(() => document.activeElement && document.activeElement.name === 'kart_ara[]' && document.activeElement.closest('tr') === document.querySelectorAll('#sgSatirGovde tr')[1]));
    await fp.fill('#sgSatirGovde tr:nth-child(2) [name="kart_ara[]"]', 'STK-0004');
    await fp.press('#sgSatirGovde tr:nth-child(2) [name="kart_ara[]"]', 'Enter');
    await fp.fill('#sgSatirGovde tr:nth-child(2) [name="miktar[]"]', '50');
    await fp.fill('#sgSatirGovde tr:nth-child(2) [name="birim_fiyat[]"]', '1,5');
    ok('toplamlar: matrah 2.075,00 ₺ · KDV 35,00 ₺ (kart KDV\'leri %1 / %20)', (await metin(fp, '[data-sg-top="matrah"]')) === '2.075,00 ₺' && (await metin(fp, '[data-sg-top="kdv"]')) === '35,00 ₺',
      [await metin(fp, '[data-sg-top="matrah"]'), await metin(fp, '[data-sg-top="kdv"]')].join(' | '));
    await shot(fp, 'B_form_pc');
    n0 = fpost();
    await fp.keyboard.press('Control+s');
    await kisaBekle(fp, () => document.getElementById('sgPencere').hidden, null, 8000);
    await bekle(350);
    let E = S7.say(); let son = E.fisler[E.fisler.length - 1];
    ok('Kaydet: DB +1 giriş fişi (evrak IRS-E2E), pencere kapandı, listede yeni fiş seçili', E.fis === E0.fis + 1 && son.tur === 'giris'
      && (await fp.$eval('#sgListe tbody tr[aria-selected="true"]', e => e.getAttribute('data-id'))) === String(son.id), JSON.stringify(son));
    ok('bakiye arttı: Biber Merkez 2.120 → 2.220 kg, Kasa +50', E.kartlar['2'].depo['Merkez Depo'] === 2220000 && E.kartlar['4'].depo['Merkez Depo'] === E0.kartlar['4'].depo['Merkez Depo'] + 50000);
    let girisId = son.id;

    // listeden fiş açma (parca=detay)
    const ilkFis = E.fisler.find(f => f.tur === 'giris' && f.id !== girisId);
    await fp.dblclick(`#sgListe tr[data-id="${ilkFis.id}"]`);
    ok('fiş listesi çift tık → pencere sayfa yenilemeden (parca=detay) açılır', await kisaBekle(fp, i => { const d = document.getElementById('sgDetay'); return d && d.getAttribute('data-id') === String(i) && !document.getElementById('sgPencere').hidden; }, ilkFis.id) && S7.sayi(/parca=detay/) >= 1);

    // Düzelt + PR #1174 Madde 1 (kayıtlı KDV korunur, ürün değişince birim+KDV değişir) + iptal + kopya
    await git(fp, 'stok_giris_fisleri.php?duzelt=' + girisId);
    await kisaBekle(fp, () => !!document.querySelector('#sgPencere:not([hidden]) #sgFisForm'));
    const eskiId = girisId;
    ok('Düzelt → dolu form (2 satır), başlıkta fiş no, Kaydet düğmesi', (await gorunurSay(fp, '#sgSatirGovde tr')) === 2 && (await metin(fp, '#sgPencereBaslik') || '').includes(son.fis_no) && await goster(fp, '#sgFisForm [data-sg-kaydet]'));
    await fp.selectOption('#sgSatirGovde tr:nth-child(1) [name="kdv_orani[]"]', '0');
    await fp.fill('#sgFisForm [name="aciklama"]', 'DÜZELTİLDİ DENEME');
    n0 = fpost();
    await fp.click('#sgFisForm [data-sg-kaydet]');
    await kisaBekle(fp, () => document.getElementById('sgPencere').hidden, null, 8000);
    await bekle(350);
    E = S7.say();
    girisId = E.fisler[E.fisler.length - 1].id;
    ok('Güncelle → aynı numarayla yeni sürüm, eski sürüm iptal, stok aynı', girisId > eskiId && E.fisler.find(f => f.id === girisId).fis_no === son.fis_no && E.fisler.find(f => f.id === eskiId).durum === 'iptal');
    // PR #1174 Madde 1: KDV %0 kayıtlı fişi tekrar Düzelt'te aç, KDV'ye dokunmadan kaydet → %0 ezilmemeli!
    await git(fp, 'stok_giris_fisleri.php?duzelt=' + girisId);
    await kisaBekle(fp, () => !!document.querySelector('#sgPencere:not([hidden]) #sgFisForm'));
    const kdvOnce = await fp.inputValue('#sgSatirGovde tr:nth-child(1) [name="kdv_orani[]"]');
    await fp.fill('#sgFisForm [name="aciklama"]', 'KDV KORUNDU');
    await fp.click('#sgFisForm [data-sg-kaydet]');
    await kisaBekle(fp, () => document.getElementById('sgPencere').hidden, null, 8000);
    await bekle(350);
    E = S7.say();
    girisId = E.fisler[E.fisler.length - 1].id;
    await git(fp, 'stok_giris_fisleri.php?duzelt=' + girisId);
    await kisaBekle(fp, () => !!document.querySelector('#sgPencere:not([hidden]) #sgFisForm'));
    const kdvSonra = await fp.inputValue('#sgSatirGovde tr:nth-child(1) [name="kdv_orani[]"]');
    ok('PR #1174 Madde 1: Düzelt kaydında kayıtlı KDV (%0) kart KDV\'si (%1) ile ezilmez', kdvOnce === '0' && kdvSonra === '0', kdvOnce + ' -> ' + kdvSonra);
    await fp.click('#sgDetay [data-sg-sil]');
    ok('İptal et → modal (z ≥ 600), başlıkta fiş no', await modalAcik(fp, 'sgModalIptal') && (await metin(fp, '#sgModalIptal [data-iptal-no]')) === son.fis_no
      && +(await fp.$eval('#sgModalIptal', e => getComputedStyle(e).zIndex)) >= 600);
    await fp.fill('#sgModalIptal [name="neden"]', 'Test iptali');
    n0 = fpost();
    await fp.click('#sgModalIptal button[type="submit"]');
    await kisaBekle(fp, () => document.getElementById('sgModalIptal').hidden, null, 8000);
    await bekle(350);
    E = S7.say();
    ok('iptal: DB durum iptal, Biber bakiyesi geri (2.120), listede kırmızı satır (sg-iptal)', E.fisler.find(f => f.id === girisId).durum === 'iptal' && E.kartlar['2'].depo['Merkez Depo'] === 2120000
      && !!(await fp.$(`#sgListe tr[data-id="${girisId}"].sg-iptal`)));
    await git(fp, 'stok_giris_fisleri.php?kopya=' + girisId);
    await kisaBekle(fp, () => !!document.querySelector('#sgPencere:not([hidden]) #sgFisForm'));
    ok('Kopyala → yeni form, satırlar dolu (2), "kopyalandı" bilgisi', /kopya=/.test(fp.url()) && (await gorunurSay(fp, '#sgSatirGovde tr')) === 2 && (await fp.inputValue('#sgSatirGovde tr:nth-child(1) [name="kart_ara[]"]')) === 'STK-0002 — BİBER (DOLMALIK)' && /kopyalandı/.test(await metin(fp, '#sgDetay') || ''));

    // yetersiz stok → Yine de kaydet
    await git(fp, 'stok_cikis_fisleri.php?yeni=1');
    ok('çıkış formu: cari yokken fiyat sütunu gizli', !(await goster(fp, '#stFisForm .st-fs-fiyat')));
    await fp.selectOption('#stFisForm [name="neden_id"]', { label: 'SATIŞ/SEVK' });
    await kartYaz(fp, '.st-fsatir:nth-child(1) .st-kart-ara', 'STK-0003');
    await fp.keyboard.type('500');
    ok('miktar > bakiye: satır kırmızı + "yetersiz" ipucu', await fp.$eval('.st-fsatir', e => e.classList.contains('st-fsatir--eksik')) && /yetersiz/.test(await metin(fp, '.st-fs-ipucu') || ''));
    n0 = fpost();
    await fp.click('#stFisForm [data-kaydet]');
    ok('Kaydet → 409: "Yetersiz stok" kutusu (Patlıcan, Mevcut 240, Eksik 260), kayıt yok', await kisaBekle(fp, () => !document.getElementById('stEksik').hidden) && /240 kg/.test(await metin(fp, '#stEksik tbody') || '') && /260 kg/.test(await metin(fp, '#stEksik tbody') || '') && S7.say().fis === E.fis,
      await metin(fp, '#stEksik'));
    ok('odak "Düzelt" düğmesinde', await fp.evaluate(() => document.activeElement && document.activeElement.hasAttribute('data-eksik-duzelt')));
    n0 = fpost();
    await fp.click('#stEksik [data-eksik-kaydet]');
    await yenilenmeBekle(fp, n0);
    E = S7.say(); son = E.fisler[E.fisler.length - 1];
    ok('"Yine de kaydet": DB çıkış fişi + uyarı, bakiye −260, toast "Eksiye"', son.tur === 'cikis' && /Eksiye/.test(son.uyari || '') && E.kartlar['3'].depo['Merkez Depo'] === -260000 && /Eksiye/.test(await toastMetin(fp) || ''));

    // transfer
    await git(fp, 'transfer_fisleri.php?yeni=1');
    await fp.selectOption('#stFisForm [name="hedef_depo"]', 'Şube Depo');
    await kartYaz(fp, '.st-fsatir:nth-child(1) .st-kart-ara', 'STK-0001');
    await fp.keyboard.type('100');
    n0 = fpost();
    await fp.click('#stFisForm [data-kaydet]');
    await yenilenmeBekle(fp, n0);
    E = S7.say(); son = E.fisler[E.fisler.length - 1];
    ok('transfer kaydedildi: Domates Merkez −100, Şube +100; detay "Merkez Depo → Şube Depo"', son.tur === 'transfer' && E.kartlar['1'].depo['Merkez Depo'] === 5950000 && E.kartlar['1'].depo['Şube Depo'] === 8350000 && /Merkez Depo → hedef Şube Depo|Merkez Depo.*Şube Depo/.test(await metin(fp, '#stDetay .st-meta') || ''),
      JSON.stringify(E.kartlar['1'].depo));
    await shot(fp, 'B_transfer_pc');
    const trfTek = await fp.evaluate(() => ({ kayar: document.documentElement.scrollHeight - document.documentElement.clientHeight, tasma: document.documentElement.scrollWidth - document.documentElement.clientWidth }));
    ok('[1366] transfer detayı: sayfa kaymaz, taşma yok', trfTek.kayar <= 2 && trfTek.tasma <= 0, JSON.stringify(trfTek));

    // v555: dönüşüm sayfası kaldırıldı (410 tombstone) — tarayıcıda 410 gelir, form/sekme YOK; stok sekme şeridinde Dönüşüm bağlantısı çıkmaz.
    const donYan = await git(fp, 'stok_donusum_fisleri.php?yeni=1');
    ok('dönüşüm sayfası: 410 tombstone (form yok, Stok Kartları bağlantısı var)', donYan.status() === 410 && !(await goster(fp, '#stFisForm')) && (await fp.locator('a[href="stok_kartlari.php"]').count()) === 1);
    await git(fp, 'stok_cikis_fisleri.php');
    ok('sekme şeridi: Dönüşüm sekmesi YOK, 5 sekme + Kantar (Mal Kabul) bağlantısı', (await fp.locator('.st-sekmeler a[href="stok_donusum_fisleri.php"]').count()) === 0 && (await fp.locator('.st-sekmeler .st-sekme').count()) === 6);

    // v558: dönüşüm türü koddan söküldü — sayfa DOM'unda iz yok (sidebar'daki ERP-2 e-Dönüşüm bağlantısı hariç); sunucu tur=donusum POST'unu reddeder (422), fiş yazılmaz.
    await git(fp, 'stok_giris_fisleri.php');
    const donIz = await fp.evaluate(() => {
        const html = document.documentElement.outerHTML.toLowerCase().replace(/edonusum_[a-z0-9_.-]*|e-dönüşüm|sebo_stok_donusum_[a-z0-9_.-]*|sebo stok dönüşüm fişleri/g, '');   // v658: SEBO aynası menü girişi stok izi değil
        return html.indexOf('donusum') + html.indexOf('dönüşüm') + 2;
    });
    ok('v558: giriş sayfası DOM\'unda dönüşüm izi yok', donIz === 0, String(donIz));
    const donPost = await fp.evaluate(async () => {
        const fd = new URLSearchParams(); fd.set('islem', 'fis_kaydet'); fd.set('tur', 'donusum'); fd.set('tarih', '2026-11-13'); fd.set('depo', 'Merkez Depo');
        fd.append('kart_id[]', '1'); fd.append('miktar[]', '5'); fd.append('yon[]', 'C'); fd.append('kart_id[]', '2'); fd.append('miktar[]', '5'); fd.append('yon[]', 'G');
        const c = document.getElementById('sgPage'); if (c) fd.set('csrf', c.getAttribute('data-csrf') || '');
        const r = await fetch('stok_kaydet.php', { method: 'POST', headers: { 'X-Requested-With': 'fetch', 'Accept': 'application/json' }, body: fd });
        return { st: r.status, t: (await r.text()).slice(0, 200) };
    });
    ok('v558: stok_kaydet tur=donusum → 4xx (Geçersiz fiş türü)', donPost.st >= 400 && donPost.st < 500, JSON.stringify(donPost));

    // cari seçili alış + kantardan doldur
    await git(fp, 'stok_giris_fisleri.php?yeni=1');
    await kisaBekle(fp, () => !!document.querySelector('#sgPencere:not([hidden]) #sgFisForm'));
    await fp.click('#sgFisForm [data-sg-kantar-ac]');
    ok('Kantardan doldur → modal; 3 aday (Şube kantarı da kısıtsız oturumda)', await modalAcik(fp, 'stModalKantar') && (await gorunurSay(fp, '#stModalKantar .st-kaynak-satir')) === 3);
    await fp.fill('#stKantarAra', 'karpuz');
    ok('modal araması süzer (karpuz → 1)', (await gorunurSay(fp, '#stModalKantar .st-kaynak-satir')) === 1);
    await fp.fill('#stKantarAra', '');
    const k1 = E.kantar.find(k => k.fis_no === '1201');
    await fp.check(`#stModalKantar input[name="kantar_id"][value="${k1.id}"]`);
    await fp.click('#stModalKantar button[type="submit"]');
    ok('Seç → form doldu: Domates, 6120 kg, cari ÖRNEK TARIM, bilgi şeridi; modal kapandı', await kisaBekle(fp, () => document.getElementById('stModalKantar').hidden && !!document.querySelector('[data-kantar-bilgi]'))
      && (await fp.inputValue('#sgSatirGovde tr:nth-child(1) [name="kart_ara[]"]')) === 'STK-0001 — DOMATES (SALKIM)'
      && (await fp.inputValue('#sgSatirGovde tr:nth-child(1) [name="miktar[]"]')) === '6120' && /ÖRNEK TARIM/.test(await fp.inputValue('#sgFisForm [name="cari_ara"]')) && /Kantar #1201/.test(await metin(fp, '[data-kantar-bilgi]') || '')
      && (await fp.inputValue('#sgFisForm [name="kaynak_id"]')) === String(k1.id));
    await fp.selectOption('#sgFisForm [name="neden_id"]', { label: 'ALIŞ' });
    n0 = fpost();
    await fp.click('#sgFisForm [data-sg-kaydet]');
    ok('cari seçili + fiyat yok → satır hatası (birim fiyat zorunlu), kayıt yok', await kisaBekle(fp, () => !!document.querySelector('#sgFisForm .sg-hatali')) && S7.say().fis === E.fis);
    await fp.fill('#sgSatirGovde tr:nth-child(1) [name="birim_fiyat[]"]', '9,50');
    n0 = fpost();
    await fp.click('#sgFisForm [data-sg-kaydet]');
    await kisaBekle(fp, () => document.getElementById('sgPencere').hidden, null, 8000);
    await bekle(350);
    let E2 = S7.say(); son = E2.fisler[E2.fisler.length - 1];
    ok('kantar + cari alış kaydedildi: kaynak kantar, cari hareketi +1 (alacak dekontu)', son.kaynak_modul === 'kantar' && +son.kaynak_id === k1.id && son.cari_hareket_id && E2.cari_hareket === E.cari_hareket + 1, JSON.stringify(son));
    await git(fp, 'stok_giris_fisleri.php?yeni=1');
    await kisaBekle(fp, () => !!document.querySelector('#sgPencere:not([hidden]) #sgFisForm'));
    await fp.click('#sgFisForm [data-sg-kantar-ac]'); await modalAcik(fp, 'stModalKantar');
    ok('aynı kantar fişi artık "Aktarıldı" ve seçilemez', await fp.$eval(`#stModalKantar input[name="kantar_id"][value="${k1.id}"]`, e => e.disabled) && /Aktarıldı/.test(await metin(fp, '#stModalKantar .st-kaynak-satir--pasif') || ''));
    await fp.keyboard.press('Escape');
    ok('Esc kantar modalını kapatır', await kisaBekle(fp, () => document.getElementById('stModalKantar').hidden));
    ok('hareket satırı fiş no → kart detayından fiş sayfasına', (await (async () => { await git(fp, 'stok_kartlari.php?id=1'); return !!(await fp.$('#stDetay a[href^="transfer_fisleri.php?id="]')); })()));
    await fp.context().close();

    // ───────────────────────────────────────── 7. FİŞ — mobil 390x844
    console.log('\n=== 7. Fiş formu mobil (390x844) ===');
    const fm = await sayfa(browser, S7, { width: 390, height: 844 }, { dokunmatik: true });
    await git(fm, 'stok_giris_fisleri.php');
    ok('[390] fiş listesi: tam ekran, pencere gizli, taşma yok', await goster(fm, '#sgListeKol') && !(await goster(fm, '#sgPencere')) && (await tasma(fm)) <= 0);
    await git(fm, 'stok_giris_fisleri.php?yeni=1');
    await kisaBekle(fm, () => !!document.querySelector('#sgPencere:not([hidden]) #sgFisForm'));
    ok('[390] form: pencere görünür, taşma yok', await goster(fm, '#sgFisForm') && (await tasma(fm)) <= 0);
    ok('[390] satır = kart (thead gizli)', !(await goster(fm, '#sgSatirTablo thead')));
    ky = await kucukYazi(fm, '#sgFisForm');
    ok('[390] form girdileri ≥ 16px', ky.length === 0, ky.join(','));
    await shot(fm, 'B_form_mobil');
    await fm.selectOption('#sgFisForm [name="neden_id"]', { label: 'SAYIM FAZLASI' });
    await fm.fill('#sgSatirGovde tr:nth-child(1) [name="kart_ara[]"]', 'STK-0005 — EURO PALET');
    await fm.dispatchEvent('#sgSatirGovde tr:nth-child(1) [name="kart_ara[]"]', 'change');
    await fm.fill('#sgSatirGovde tr:nth-child(1) [name="miktar[]"]', '14');
    await fm.tap('#sgFisForm [data-sg-satir-ekle]');
    ok('[390] ＋ F2 - Ekle → 2. kart', (await gorunurSay(fm, '#sgSatirGovde tr')) === 2);
    await fm.tap('#sgSatirGovde tr:nth-child(2) [data-sg-satir-sil]');
    ok('[390] ✕ satırı siler', (await gorunurSay(fm, '#sgSatirGovde tr')) === 1);
    n0 = fm.srv.sayi(/^POST \/stok_kaydet/);
    await fm.tap('#sgFisForm [data-sg-kaydet]');
    await kisaBekle(fm, () => document.getElementById('sgPencere').hidden, null, 8000);
    await bekle(350);
    ok('[390] dokunarak kaydedildi, Euro Palet +14, taşma yok', S7.say().kartlar['5'].depo['Merkez Depo'] === (E2.kartlar['5'].depo['Merkez Depo'] || 0) + 14000 && (await tasma(fm)) <= 0, JSON.stringify(S7.say().kartlar['5'].depo));
    await fm.context().close();

    // ───────────────────────────────────────── 8. v611 — ambalaj tipi · birim dara · HKS ürün · hızlı eklenen kart
    console.log('\n=== 8. v611 ambalaj · dara · HKS · hızlı (1366 / 390) ===');
    const S8 = await ortam(); sunucular.push(S8);
    const v = await sayfa(browser, S8, { width: 1366, height: 800 });
    await git(v, 'stok_kartlari.php');
    const renk = (p, id) => p.$eval(`#stListe a.st-satir[data-id="${id}"]`, e => getComputedStyle(e).backgroundColor + '|' + getComputedStyle(e).boxShadow);
    const hz = await renk(v, 2), nr = await renk(v, 3);
    ok('[1366] hızlı eklenen kart (Biber) AYRI RENKTE (arka plan + sol şerit normal satırdan farklı)', /st-satir--hizli/.test(await v.$eval('#stListe a.st-satir[data-id="2"]', e => e.className)) && hz !== nr && hz.split('|')[0] !== nr.split('|')[0], hz + ' vs ' + nr);
    ok('[1366] hızlı satır: görünür rozet "Hızlı eklendi — eksikleri tamamlayın" + "Eksik: HKS ürün"', /Hızlı eklendi — eksikleri tamamlayın/.test(await metin(v, '#stListe a[data-id="2"] .st-rozet--hizli') || '') && /Eksik: HKS ürün/.test(await metin(v, '#stListe a[data-id="2"] .st-hizli-eksik') || '') && await goster(v, '#stListe a[data-id="2"] .st-hizli-eksik'));
    ok('[1366] liste satırında ambalaj + dara + HKS bilgisi (KASA · 1,8 kg dara / HKS: Domates)', /KASA · 1,8 kg dara/.test(await metin(v, '#stListe a[data-id="4"] .st-satir-ek') || '') && /HKS: Domates/i.test(await metin(v, '#stListe a[data-id="1"] .st-satir-ek') || ''));
    await v.evaluate(() => document.documentElement.setAttribute('data-theme', 'dark')); await bekle(100);
    const hzK = await renk(v, 2), nrK = await renk(v, 3);
    ok('[1366] koyu tema: hızlı satır rengi koyu belirteçle değişir ve normal satırdan ayrık kalır', hzK.split('|')[0] !== hz.split('|')[0] && hzK.split('|')[0] !== nrK.split('|')[0], hzK + ' / ' + nrK);
    await v.evaluate(() => document.documentElement.removeAttribute('data-theme'));
    ok('[1366] yatay taşma yok', (await tasma(v)) <= 0);
    await shot(v, 'v611_hizli_pc');
    await git(v, 'stok_kartlari.php?id=2'); await detayBekle(v, 2);
    ok('[1366] hızlı kart detayı: "Hızlı eklendi" bandı + eksik listesi', /Eksikleri tamamlayın: HKS ürün/.test(await metin(v, '#stDetay .st-hizli-uyari') || ''));
    await v.click('#stDetay [data-st-modal="kart"][data-duzenle="1"]'); await modalAcik(v, 'stModalKart');
    ok('[1366] v614: ürün kartında Ambalaj tipi + Birim dara alanları GİZLİ', await v.$$eval('#stModalKart [data-st-ambalaj-alan]', ls => ls.length === 2 && ls.every(l => l.hidden && l.offsetParent === null)));
    ok('[1366] Düzenle: Ambalaj · HKS bölümü görünür; eksik HKS alanı VURGULU (aria-invalid + uyarı)', await goster(v, '#stModalKart [data-st-ek]') && await goster(v, '#stModalKart [data-st-hks-alan]')
      && (await v.$eval('#stModalKart [name="hks_urun_ara"]', e => e.getAttribute('aria-invalid'))) === 'true' && /Eksik/.test(await metin(v, '#stModalKart [data-st-hks-alan] .st-hata') || ''));
    await v.fill('#stModalKart [name="hks_urun_ara"]', 'Biber Dolma');
    ok('[1366] HKS listeden seçim: yazınca katalog eşleşmesi gizli id\'ye (102) yazılır', (await v.inputValue('#stModalKart [name="hks_urun_id"]')) === '102' && /Seçildi/.test(await metin(v, '#stModalKart [data-hks-ipucu]') || ''));
    let n8 = postSay(v);
    await v.click('#stModalKart button[type="submit"]');
    await yenilenmeBekle(v, n8);
    let D8 = S8.say();
    ok('[1366] eksik tamamlandı → DB hizli=0, HKS 102 + ad katalogdan ("Biber Dolma"); satır rengi normale döndü', D8.kartlar['2'].hizli === 0 && D8.kartlar['2'].hks_urun_id === '102' && D8.kartlar['2'].hks_urun_ad === 'Biber Dolma'
      && !/st-satir--hizli/.test(await v.$eval('#stListe a.st-satir[data-id="2"]', e => e.className)) && !(await v.$('#stDetay .st-hizli-uyari')), JSON.stringify(D8.kartlar['2']));
    await git(v, 'stok_kartlari.php?id=4'); await detayBekle(v, 4);
    await v.click('#stDetay [data-st-modal="kart"][data-duzenle="1"]'); await modalAcik(v, 'stModalKart');
    ok('[1366] v614: malzeme (Kasa) kartında Ambalaj tipi + Birim dara alanları görünür', await v.$$eval('#stModalKart [data-st-ambalaj-alan]', ls => ls.length === 2 && ls.every(l => !l.hidden && l.offsetParent !== null)));
    ok('[1366] Kasa kartı: ambalaj tipi KASA seçili, dara "1,8"; malzeme kartında HKS alanı gizli', (await v.$eval('#stModalKart [name="ambalaj_tip_id"]', e => e.options[e.selectedIndex].text)) === 'KASA'
      && (await v.inputValue('#stModalKart [name="birim_dara_kg"]')) === '1,8' && !(await goster(v, '#stModalKart [data-st-hks-alan]')) && await goster(v, '#stModalKart [data-dara-zorunlu]'));
    await v.fill('#stModalKart [name="birim_dara_kg"]', '');
    await v.click('#stModalKart button[type="submit"]');
    ok('[1366] ambalaj seçiliyken dara boş → sunucu alan hatası (zorunlu), DB dara değişmez', await kisaBekle(v, () => { const e = document.querySelector('#stModalKart .st-hata'); return e && /zorunlu/.test(e.textContent); }) && S8.say().kartlar['4'].dara === 1800);
    await v.fill('#stModalKart [name="birim_dara_kg"]', '1.234,5');
    await v.click('#stModalKart button[type="submit"]');
    ok('[1366] dara "1.234,5" (aralık dışı) reddedilir', await kisaBekle(v, () => { const e = document.querySelector('#stModalKart .st-hata'); return e && /0–1\.000 kg/.test(e.textContent); }) && S8.say().kartlar['4'].dara === 1800);
    await v.fill('#stModalKart [name="birim_dara_kg"]', '2.5');
    n8 = postSay(v);
    await v.click('#stModalKart button[type="submit"]');
    await yenilenmeBekle(v, n8);
    ok('[1366] dara "2.5" (nokta ondalık) → DB 2,5 kg (2500 g); detayda "Birim dara: 2,5 kg"', S8.say().kartlar['4'].dara === 2500 && /Birim dara: 2,5 kg/.test(await metin(v, '#stDetay .st-meta') || ''));
    await git(v, 'stok_tanimlari.php?sekme=ambalaj_tip');
    ok('[1366] Tanımlar › Ambalaj Tipleri: Kasa + Palet sistem (kilitli, Sil yok), kullanım "1 kartta kullanılıyor"', await goster(v, '#stPanelAmbalaj') && (await gorunurSay(v, '#stPanelAmbalaj .st-rozet--kilit')) === 2
      && !(await v.$('#stPanelAmbalaj button.st-tehlike')) && /1 kartta kullanılıyor/.test(await metin(v, '#stPanelAmbalaj .st-tanim-liste') || ''));
    await v.fill('#stPanelAmbalaj .st-tanim-ekle [name="ad"]', 'Çuval');
    n8 = postSay(v);
    await v.keyboard.press('Enter');
    await yenilenmeBekle(v, n8);
    ok('[1366] yeni ambalaj tipi eklendi (DB ambalaj_tip 3), silinebilir (kullanılmıyor)', S8.say().tanim.ambalaj_tip === 3 && !!(await v.$('#stPanelAmbalaj button.st-tehlike[aria-label="ÇUVAL sil"]')));
    await v.context().close();

    const S9 = await ortam(); sunucular.push(S9);
    const vm = await sayfa(browser, S9, { width: 390, height: 844 }, { dokunmatik: true });
    await git(vm, 'stok_kartlari.php');
    const hzM = await renk(vm, 2), nrM = await renk(vm, 3);
    ok('[390] hızlı kart mobil kartta da AYRI RENKTE + rozet + eksik metni görünür', hzM.split('|')[0] !== nrM.split('|')[0] && await goster(vm, '#stListe a[data-id="2"] .st-rozet--hizli') && await goster(vm, '#stListe a[data-id="2"] .st-hizli-eksik'), hzM + ' vs ' + nrM);
    ok('[390] liste: yatay taşma yok; ambalaj/HKS bilgisi mobil kartta görünür', (await tasma(vm)) <= 0 && await goster(vm, '#stListe a[data-id="4"] .st-satir-ek'));
    await shot(vm, 'v611_hizli_mobil');
    await git(vm, 'stok_kartlari.php?id=2'); await detayBekle(vm, 2);
    ok('[390] hızlı kart detayı: bant görünür, taşma yok', await goster(vm, '#stDetay .st-hizli-uyari') && (await tasma(vm)) <= 0);
    await vm.tap('#stDetay [data-st-modal="kart"][data-duzenle="1"]'); await modalAcik(vm, 'stModalKart'); await bekle(300);
    const ekM = await vm.evaluate(() => [...document.querySelectorAll('#stModalKart [name="ambalaj_tip_id"], #stModalKart [name="birim_dara_kg"], #stModalKart [name="hks_urun_ara"]')]
      .map(e => ({ n: e.name, fs: parseFloat(getComputedStyle(e).fontSize), h: Math.round(e.getBoundingClientRect().height), g: e.getClientRects().length > 0 })));
    ok('[390] ürün kartı: HKS alanı görünür (font ≥ 16px, yükseklik ≥ 44px); v614: ambalaj/dara GİZLİ', ekM.length === 3 && ekM.filter(x => x.n === 'hks_urun_ara').every(x => x.g && x.fs >= 16 && x.h >= 44) && ekM.filter(x => x.n !== 'hks_urun_ara').every(x => !x.g), JSON.stringify(ekM));
    await vm.selectOption('#stModalKart [name="tip"]', 'malzeme'); await bekle(100);   // kaydedilmez; yalnız görünüm denetimi
    const ekM2 = await vm.evaluate(() => [...document.querySelectorAll('#stModalKart [name="ambalaj_tip_id"], #stModalKart [name="birim_dara_kg"]')]
      .map(e => ({ n: e.name, fs: parseFloat(getComputedStyle(e).fontSize), h: Math.round(e.getBoundingClientRect().height), g: e.getClientRects().length > 0 })));
    ok('[390] tip Malzeme → ambalaj/dara alanları görünür, font ≥ 16px, yükseklik ≥ 44px', ekM2.length === 2 && ekM2.every(x => x.g && x.fs >= 16 && x.h >= 44), JSON.stringify(ekM2));
    ok('[390] modal taşmıyor (yatay)', (await tasma(vm)) <= 0);
    await shot(vm, 'v611_modal_mobil');
    await vm.context().close();

    // fail-soft: v611 ÖNCESİ şema (ek kolon yok) — alanlar gizli, yöneticiye kurulum notu, kayıt çalışır
    const S10 = await ortam('eski'); sunucular.push(S10);
    const ve = await sayfa(browser, S10, { width: 1366, height: 800 });
    await git(ve, 'stok_kartlari.php?id=1'); await detayBekle(ve, 1);
    ok('[eski şema] Stok Kartları açılır; hızlı rengi/ek bilgi YOK; yöneticiye migrate.php#stok-ek notu', !(await ve.$('.st-satir--hizli')) && !(await ve.$('.st-satir-ek')) && await goster(ve, '.st-ek-kurulum a[href="migrate.php#stok-ek"]'));
    await ve.click('#stDetay [data-st-modal="kart"][data-duzenle="1"]'); await modalAcik(ve, 'stModalKart');
    ok('[eski şema] modalda Ambalaj · HKS bölümü YOK (yalnız kurulum notu)', !(await ve.$('#stModalKart [data-st-ek]')) && await goster(ve, '#stModalKart .st-ek-kurulum'));
    await ve.fill('#stModalKart [name="ad"]', 'Domates (Eski Şema)');
    let n10 = ve.srv.sayi(/^POST \/stok_kaydet/);
    await ve.click('#stModalKart button[type="submit"]');
    await yenilenmeBekle(ve, n10);
    const D10 = S10.say();
    ok('[eski şema] kart kaydı ÇALIŞIR (ek alan yazılmaz; md_id kolonu yerinde)', D10.kartlar['1'].ad === 'DOMATES (ESKİ ŞEMA)' && D10.kartlar['1'].md_id_var === true && D10.kartlar['1'].hizli === undefined, JSON.stringify(D10.kartlar['1']));
    await git(ve, 'stok_tanimlari.php');
    ok('[eski şema] Tanımlar: 3 sekme (Ambalaj Tipleri yok) + kurulum notu', (await gorunurSay(ve, '.st-tanim-nav-oge')) === 3 && await goster(ve, '.st-ek-kurulum'));
    await ve.context().close();

    // depo kuralı: yeni depo sistemi geçişi KAPALI → fiş formu uyarı + Kaydet kapalı; mevcut fişler görüntülenir
    const S11 = await ortam('gecissiz'); sunucular.push(S11);
    const vg = await sayfa(browser, S11, { width: 1366, height: 800 });
    await git(vg, 'stok_giris_fisleri.php?yeni=1');
    ok('[geçiş kapalı] giriş formu: "Önce Depo Tanımları\'nda yeni depo sistemine geçişi tamamlayın." uyarısı, Kaydet kapalı, depo listesi boş', /Önce Depo Tanımları'nda yeni depo sistemine geçişi tamamlayın\./.test(await metin(vg, '[data-depo-gecis]') || '')
      && await vg.$eval('#sgFisForm [data-sg-kaydet]', e => e.disabled) && (await vg.$eval('#sgFisForm [name="depo"]', e => [...e.options].map(o => o.value).join('|'))) === '');
    await git(vg, 'transfer_fisleri.php?yeni=1');
    ok('[geçiş kapalı] transfer formu: hedef depo listesinde depo yok, uyarı görünür', await goster(vg, '[data-depo-gecis]') && (await vg.$eval('#stFisForm [name="hedef_depo"]', e => e.options.length)) === 1);
    const gf = S11.say().fisler.find(f => f.tur === 'transfer');
    await git(vg, 'transfer_fisleri.php?id=' + gf.id);
    ok('[geçiş kapalı] mevcut fiş detayı yine görüntülenir', /TRF-/.test(await metin(vg, '#stDetay .st-unvan') || ''));
    await vg.context().close();

    // ── v712: SEBO eşitleme açıkken canlı liste (başka yerde yapılan iptal bu ekrana kendiliğinden düşer) ──
    const S12 = await ortam('sebo'); sunucular.push(S12);
    const c1 = await sayfa(browser, S12, { width: 1366, height: 800 }), c2 = await sayfa(browser, S12, { width: 1366, height: 800 });
    const cf = S12.say().fisler.find(f => f.tur === 'giris' && f.durum === 'gecerli');
    await git(c1, 'stok_giris_fisleri.php?id=' + cf.id);
    const canliSay = () => S12.sayi(/^GET .*parca=canli/);
    const ilkSatir = await c1.$$eval('#sgListe tbody tr[data-sg-satir]', l => l.length);
    ok('[canlı] kök data-canli; liste ve ayrıntı sorulmaya başlar', await goster(c1, '#sgPage[data-canli]') && await (async () => { for (let i = 0; i < 160 && canliSay() < 2; i++) await bekle(100); return canliSay() >= 2; })(), String(canliSay()));
    ok('[canlı] değişiklik yokken görünüm aynı (satır sayısı, seçim)', (await c1.$$eval('#sgListe tbody tr[data-sg-satir]', l => l.length)) === ilkSatir && !(await goster(c1, '#sgDetay .sg-uyari--iptal')));
    await git(c2, 'stok_giris_fisleri.php?id=' + cf.id);
    await c2.click('#sgDetay [data-sg-sil]');
    await modalAcik(c2, 'sgModalIptal');
    await c2.fill('#sgModalIptal [name="neden"]', 'Diğer ekrandan'); await c2.click('#sgModalIptal button[type="submit"]');
    ok('[canlı] diğer ekranda iptal edilen fiş burada sayfa yenilenmeden iptal görünür', await kisaBekle(c1, () => !!document.querySelector('#sgDetay .sg-uyari--iptal'), null, 15000));
    ok('[canlı] yenilenen ayrıntıda düğmeler çalışır (Çoğalt)', await goster(c1, '#sgDetay a[href*="kopya="]'), (await c1.$eval('#sgDetay', e => e.innerHTML)).slice(0, 600));
    await c2.context().close();
    await git(c1, 'stok_giris_fisleri.php?yeni=1');
    await bekle(600); const formda = canliSay(); await bekle(6500);
    ok('[canlı] fiş formu açıkken sorulmaz', canliSay() === formda, canliSay() + '/' + formda);
    await c1.context().close();

    ok('köprü: PHP alt süreç hatası yok', !sunucular.some(x => x.istekler.some(i => i.hata)), JSON.stringify(sunucular.flatMap(x => x.istekler.filter(i => i.hata)).slice(0, 3)));
    ok('tarayıcı: JS hatası / 5xx yok', hatalar.length === 0, hatalar.slice(0, 5).join(' | '));
  } catch (e) {
    fail++; console.log('*** İSTİSNA: ' + (e && e.stack || e));
  } finally {
    if (browser) await browser.close();
    for (const s of sunucular) await s.kapat();
    try { fs.rmSync(TMP, { recursive: true, force: true }); } catch (e) { /* önemsiz */ }
  }
  console.log(`\n${n} adım, ${fail} başarısız`);
  process.exit(fail ? 1 : 0);
})();
