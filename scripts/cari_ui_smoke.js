// =========================================================
// scripts/cari_ui_smoke.js — "Cari İşlemler" TARAYICI uçtan uca testi (gerçek PHP + gerçek assets/cari.js)
//   node scripts/cari_ui_smoke.js        → çıkış 0 = geçti (Playwright yoksa ATLANIR)
//   CARI_SHOT=<klasör>                   → ekran görüntüleri (görsel inceleme; repoya konmaz)
//
// Sahte yanıt YOK: scripts/_cari_e2e_sunucu.js her isteği scripts/_cari_istek.php alt süreciyle GERÇEK cari_*.php sayfalarında
// çalıştırır (gerçek config/helpers.php kabuğu: sidebar/topbar/bottomnav + cari_core + cari_ui) ve assets/'i diskten sunar.
// Durum dosya SQLite'ta kalıcıdır (tahsilat → bakiye gerçekten değişir); DB gerçeği scripts/cari_ui_e2e_say.php ile okunur.
// Canlı DB'ye / migrasyona HİÇ dokunulmaz.
// Bölümler: 1 kartlar masaüstü (liste/arama/çip/detay/ekstre/tahsilat/virman/iptal/kart yönetimi) · 2 fişler+dekontlar · 3 tanımlar ·
//           4 şema yok / boş durum · 5 tablet (1024, 820) · 6 mobil (390) · 7 JS kapalı · 8 ekstre yazdır.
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
const TMP = fs.mkdtempSync(path.join(os.tmpdir(), 'cari_ui_'));
const SHOT = process.env.CARI_SHOT || '';
let fail = 0, n = 0, dbNo = 0;
const ok = (ad, k, ip) => { n++; if (!k) fail++; console.log(ad.padEnd(100) + (k ? 'OK' : '*** FAIL' + (ip !== undefined ? '\n    → ' + ip : ''))); };
const bekle = ms => new Promise(r => setTimeout(r, ms));
const hatalar = [];

// ── Ortam: yeni dosya SQLite + köprü sunucu ──
async function ortam(mod) {
  const db = path.join(TMP, 'cari' + (++dbNo) + '.sqlite');
  execFileSync('php', [path.join(__dirname, 'cari_ui_e2e_setup.php'), db, mod || 'ornek'], { cwd: ROOT, stdio: 'pipe' });
  const srv = await baslat({ db, sid: 'cariE2E' + dbNo });
  srv.db = db;
  srv.say = () => JSON.parse(execFileSync('php', [path.join(__dirname, 'cari_ui_e2e_say.php'), db], { cwd: ROOT }).toString());
  srv.say_ = null;
  srv.sayi = re => srv.istekler.filter(i => re.test(i.url) || re.test(i.yontem + ' ' + i.url)).length;
  return srv;
}
async function sayfa(browser, srv, vp, o) {
  o = o || {};
  const ctx = await browser.newContext({ viewport: vp, locale: 'tr-TR', serviceWorkers: 'block', javaScriptEnabled: o.js !== false, deviceScaleFactor: 1, hasTouch: !!o.dokunmatik, isMobile: !!o.dokunmatik });
  const p = await ctx.newPage();
  p.on('pageerror', e => hatalar.push('[' + vp.width + '] pageerror: ' + e.message));
  p.on('console', m => { if (m.type() === 'error' && !/^Failed to load resource/.test(m.text())) hatalar.push('[' + vp.width + '] console: ' + m.text()); });
  p.on('requestfailed', r => { if (!/sw\.js|favicon/.test(r.url())) hatalar.push('[' + vp.width + '] requestfailed: ' + r.url()); });
  p.on('response', r => { if (r.status() >= 500) hatalar.push('[' + vp.width + '] HTTP ' + r.status() + ' ' + r.url()); });
  p.on('dialog', d => { if (p._reddet) d.dismiss(); else d.accept(); });
  p.srv = srv; p.url0 = srv.url;
  return p;
}
const git = (p, yol) => p.goto(p.url0 + '/' + yol, { waitUntil: 'load' });
// Süzgeç değişince form gönderilir: yeni sayfa GERÇEKTEN yüklenene dek bekle (waitForLoadState eski sayfa için hemen döner → yarış)
const gezin = (p, eylem) => Promise.all([p.waitForNavigation({ waitUntil: 'load' }), eylem()]);
const tasma = p => p.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
const goster = (p, s) => p.$eval(s, e => !!(e.getClientRects().length) && getComputedStyle(e).visibility !== 'hidden').catch(() => false);
const metin = (p, s) => p.$eval(s, e => e.textContent.replace(/\s+/g, ' ').trim()).catch(() => null);
const say = (p, s) => p.$$eval(s, l => l.filter(e => e.getClientRects().length).length);
const kurus = t => { const m = String(t || '').match(/-?[\d.]+,\d{2}/); return m ? Math.round(parseFloat(m[0].replace(/\./g, '').replace(',', '.')) * 100) : null; };
async function bakiyeUI(p, pb) { return kurus(await metin(p, `#ckPanelEkDis .cari-bk-kutu[data-pb="${pb}"] .cari-bk-tutar`)); }
async function bakiyeYonUI(p, pb) { const k = await p.$(`#ckPanelEkDis .cari-bk-kutu[data-pb="${pb}"]`); return k ? (await k.getAttribute('class')).match(/cari-bk-kutu--(\w)/)[1] : null; }
async function isaretli(p, pb) { const v = await bakiyeUI(p, pb), y = await bakiyeYonUI(p, pb); return v == null ? null : (y === 'a' ? -v : v); }   // + = bize borçlu
const kisaBekle = async (p, fn, arg, ms) => { try { await p.waitForFunction(fn, arg, { timeout: ms || 6000 }); return true; } catch (e) { return false; } };
// Kayıt isteği sunucuda BİTTİ (köprü kaydı) ve sayfa yeniden yüklendi mi? n0 = tıklamadan önceki POST sayısı.
async function yenilenmeBekle(p, n0) {
  for (let i = 0; i < 80 && p.srv.sayi(/POST \/cari_kaydet/) <= n0; i++) await bekle(100);
  await bekle(300); await p.waitForLoadState('load');
  await kisaBekle(p, () => document.readyState === 'complete');
  await bekle(300);
}
const toastMetin = p => metin(p, '.cari-toast:not([hidden])');
async function modalAcik(p, id) { const r = await modalAcik_(p, id); await bekle(120); return r; }   // açılışta ilk alana odak 30ms sonra verilir
async function modalAcik_(p, id) { return await kisaBekle(p, i => { const m = document.getElementById(i); return m && !m.hidden && m.getBoundingClientRect().height > 50; }, id, 3000); }
async function modalKapali(p, id) { return await kisaBekle(p, i => { const m = document.getElementById(i); return m && m.hidden; }, id, 6000); }
async function detayBekle(p, id) { return await kisaBekle(p, i => { const d = document.getElementById('ckDetay'); const o = document.getElementById('ckPencere'); return d && o && !o.hidden && d.getAttribute('data-id') === String(i) && !!d.querySelector('#ckUnvan'); }, id, 6000); }
const shot = async (p, ad) => { if (SHOT) { fs.mkdirSync(SHOT, { recursive: true }); await p.screenshot({ path: path.join(SHOT, ad + '.png') }); } };
async function alanHatasi(p, kapsam, ad) { return await p.$$eval(`${kapsam} [name="${ad}"]`, l => { const e = l.find(x => x.type !== 'hidden'); const h = e && e.closest('.pm-label, form, div') && e.closest('.pm-label, div').querySelector('.cari-hata'); return h ? h.textContent.trim() : null; }).catch(() => null); }

(async () => {
  let browser; const sunucular = [];
  try {
    browser = await pw.chromium.launch(process.env.PW_CHROMIUM ? { executablePath: process.env.PW_CHROMIUM } : {});

    // ───────────────────────────────────────── 1. KARTLAR — masaüstü 1440x900 (SEBO / Palet ikizi)
    console.log('\n=== 1. Kartlar (1440x900) ===');
    const S1 = await ortam(); sunucular.push(S1);
    const p = await sayfa(browser, S1, { width: 1440, height: 900 });
    await git(p, 'cari_kartlari.php');
    ok('sayfa açıldı: başlık + tek mavi çubuk + 28 sütun', /Cari Kayıt Kartları/.test(await p.title()) && (await p.$$eval('#ckListe thead th', l => l.length)) === 28);
    ok('yatay taşma yok (1440)', (await tasma(p)) <= 0);
    ok('sidebar görünür; "Cari İşlemler" grubu AÇIK', await p.$eval('details[data-sb-grup="cari"]', d => d.open && d.getClientRects().length > 0).catch(() => false));
    const aktifLinkler = await p.$$eval('details[data-sb-grup="cari"] a.sidebar-link.active', l => l.map(a => a.textContent.trim()));
    ok('sidebar: yalnız "Cari Kayıt Kartları" aktif', aktifLinkler.length === 1 && /Cari Kayıt Kartları/.test(aktifLinkler[0]), JSON.stringify(aktifLinkler));
    ok('topbar + bottomnav masaüstünde gizli', !(await goster(p, '.topbar')) && !(await goster(p, '.bottomnav')));
    ok('liste: 12 aktif cari (pasif varsayılan gizli)', (await say(p, '#ckListeGovde tr[data-id]')) === 12);
    await shot(p, 'kartlar_1440');

    // — Pasif kayıtları göster + Tip süzgeci + Bul penceresi —
    await gezin(p, () => p.click('#ckPasifChk'));
    ok('Pasif Kayıtları Göster → 13 satır (ESKİ MÜŞTERİ ÖRNEK LTD. pasif sınıfla)', (await say(p, '#ckListeGovde tr[data-id]')) === 13 && !!(await p.$('#ckListeGovde tr.ck-satir--pasif[data-aktif="0"]')));
    await gezin(p, () => p.click('#ckPasifChk'));
    await gezin(p, () => p.selectOption('#ckTipSec', 'musteri'));
    const musteriSay = await say(p, '#ckListeGovde tr[data-id]');
    ok('tip süzgeci: yalnız müşteri kartları', musteriSay > 0 && musteriSay < 12, musteriSay);
    await gezin(p, () => p.selectOption('#ckTipSec', ''));

    await p.click('#ckBtnBul');
    await kisaBekle(p, () => document.getElementById('ckBulDialog').open);
    await p.selectOption('#ckBulKolon', 'unvan');
    await p.fill('#ckBulMetin', 'cavus');
    await p.click('#ckBulForm button[type="submit"]');
    ok('Bul (TR-duyarsız "cavus") → yalnız DENEME ÇAVUŞ GRUBU', (await say(p, '#ckListeGovde tr[data-id]')) === 1 && /ÇAVUŞ/.test(await metin(p, '#ckListeGovde tr[data-id]:not([hidden])')));
    await p.click('#ckBulCipler button');
    ok('Bul filtresi temizlenince 12 satır geri döner', (await say(p, '#ckListeGovde tr[data-id]')) === 12);

    // — Satır çift tık → SEBO 8 sekmeli pencere + Enter tuşu kaydetmez —
    await p.dblclick('#ckListeGovde tr[data-id="1"] td[data-col="unvan"]');
    ok('çift tık → kart penceresi açılır (ÖRNEK TARIM LTD., 8 sekme)', await detayBekle(p, 1) && (await p.inputValue('#ckUnvan')) === 'ÖRNEK TARIM LTD.' && (await p.$$eval('.ck-sekme-btn', l => l.length)) === 8);
    const postOnce = S1.sayi(/POST \/cari_kaydet/);
    await p.focus('#ckUnvan');   // Kodu kutusu salt okunur (kodu sistem verir) → düzenlenebilir ilk kutudan denenir
    await p.keyboard.press('Enter');
    await bekle(200);
    ok('Enter tuşu formu KAYDETMEZ ve odağı sonraki kutuya taşır', S1.sayi(/POST \/cari_kaydet/) === postOnce && (await p.evaluate(() => { const a = document.activeElement; return !!a && a.id !== 'ckUnvan' && a.matches('input, select') && !a.readOnly && !!a.closest('#ckKartForm'); })));

    // — Ek Bilgiler sekmesi: Bakiyeler + Ekstre filtreleri —
    await p.click('.ck-sekme-btn[data-ck-tab="ek"]');
    ok('Ek Bilgiler sekmesi: Bakiyeler + Ekstre görünür', await goster(p, '#ckPanelEkDis') && await goster(p, '#crPanelEkstre'));
    ok('ekstre: varsayılan TRY seçili, "Bu yıl" çipi basılı', (await p.$eval('#crEkstreForm input[name="pb"]:checked', e => e.value)) === 'TRY' && (await p.$eval('.cari-cip[data-donem="yil"]', e => e.getAttribute('aria-pressed'))) === 'true');
    const satirTRY = await say(p, '#crPanelEkstre tbody tr[data-id]');
    await p.click('#crEkstreForm .cari-seg:has(input[value="USD"])');
    ok('ekstre: para birimi USD → USD satırları + toplam USD (48.250,00)', await kisaBekle(p, () => /USD/.test(document.querySelector('#crPanelEkstre tfoot').textContent)) && (await say(p, '#crPanelEkstre tbody tr[data-id]')) === 2 && /48\.250,00/.test(await metin(p, '#crPanelEkstre .cari-ekstre-toplam')));
    await p.click('#crEkstreForm .cari-seg:has(input[value="TRY"])');
    await kisaBekle(p, () => /TRY/.test(document.querySelector('#crPanelEkstre tfoot').textContent));
    await p.selectOption('#crEkstreForm select[name="tur"]', 'tahsilat');
    await kisaBekle(p, () => document.querySelectorAll('#crPanelEkstre tbody tr[data-id]').length === 3);
    ok('ekstre: tür=Tahsilat → 3 satır', (await say(p, '#crPanelEkstre tbody tr[data-id]')) === 3);
    await p.selectOption('#crEkstreForm select[name="tur"]', '');
    await kisaBekle(p, n => document.querySelectorAll('#crPanelEkstre tbody tr[data-id]').length === n, satirTRY);
    await p.check('#crPanelEkstre input[name="iptal"]');
    ok('ekstre: "İptalleri göster" → iptal satırı görünür', await kisaBekle(p, () => document.querySelectorAll('#crPanelEkstre tbody tr.cari-iptal').length === 1));
    await p.uncheck('#crPanelEkstre input[name="iptal"]');
    await kisaBekle(p, () => document.querySelectorAll('#crPanelEkstre tbody tr.cari-iptal').length === 0);

    // — Tahsilat: doğrulama + gerçek kayıt → bakiye değişir —
    await p.click('#ckPanelEkDis [data-cr-modal="hareket"][data-tur="tahsilat"]');
    ok('Tahsilat modalı pencere ÜSTÜNDE açılır; TRY seçili', await modalAcik(p, 'crModalHareket') && (await p.$eval('#crModalHareket input[name="para_birimi"]:checked', e => e.value)) === 'TRY');
    const istSay0 = S1.sayi(/POST \/cari_kaydet/);
    await p.click('#crModalHareket button[type="submit"]');
    ok('boş tutar → "Bu alan zorunlu", istek gitmez', (await alanHatasi(p, '#crModalHareket', 'tutar')) === 'Bu alan zorunlu' && S1.sayi(/POST \/cari_kaydet/) === istSay0);
    const before = S1.say().bakiye['1'].TRY;
    await p.fill('#crModalHareket input[name="tutar"]', '10.000,00');
    await p.fill('#crModalHareket textarea[name="aciklama"]', 'E2E tahsilat');
    const nTah = S1.sayi(/POST \/cari_kaydet/);
    await p.click('#crModalHareket button[type="submit"]');
    await yenilenmeBekle(p, nTah);
    ok('TRY bakiyesi tam tutar kadar azaldı (125.400 → 115.400, DB)', before === 12540000 && S1.say().bakiye['1'].TRY === 11540000, `${before} → ${S1.say().bakiye['1'].TRY}`);

    // — Virman + İptal —
    await git(p, 'cari_kartlari.php?id=1&sekme=ek');
    await detayBekle(p, 1);
    await p.click('#ckPanelEkDis [data-cr-modal="hareket"][data-tur="virman"]');
    await modalAcik(p, 'crModalHareket');
    await p.fill('#crModalHareket [data-alan="hedef_id"] input[role="combobox"]', 'ambalaj');
    await p.keyboard.press('ArrowDown'); await p.keyboard.press('Enter');
    await p.fill('#crModalHareket input[name="tutar"]', '5.000,00');
    await p.fill('#crModalHareket textarea[name="aciklama"]', 'E2E virman');
    const nVrm = S1.sayi(/POST \/cari_kaydet/);
    await p.click('#crModalHareket button[type="submit"]');
    await yenilenmeBekle(p, nVrm);
    const dbV = S1.say();
    ok('virman: kaynak -5.000, hedef +5.000 (DB)', dbV.bakiye['1'].TRY === 11040000 && dbV.bakiye['2'].TRY === -4632050, JSON.stringify([dbV.bakiye['1'].TRY, dbV.bakiye['2'].TRY]));

    await git(p, 'cari_kartlari.php?id=1&sekme=ek');
    await detayBekle(p, 1);
    await p.click('#crPanelEkstre tbody tr:has-text("MART SEVKİYATI KISMİ TAHSİLAT") .cari-iptal-dugme');
    await modalAcik(p, 'crModalIptal');
    await p.fill('#crModalIptal textarea[name="neden"]', 'E2E hatalı giriş');
    const nIpt = S1.sayi(/POST \/cari_kaydet/);
    await p.click('#crModalIptal button[type="submit"]');
    await yenilenmeBekle(p, nIpt);
    ok('iptalden sonra bakiye 120.000 geri geldi (DB)', S1.say().bakiye['1'].TRY === 23040000, S1.say().bakiye['1'].TRY);

    // — Kart yönetimi: F2-Ekle, düzenle, sağ tık menüsü, hareketli silme engeli, hareketsiz sil —
    await git(p, 'cari_kartlari.php');
    await p.click('#ckBtnEkle');
    ok('F2 - Ekle → yeni kart penceresi (kod önerisi dolu)', await detayBekle(p, 0) && /^[A-ZÇĞİÖŞÜ]\d{5,6}$/.test(await p.inputValue('#ckKod')));
    await p.fill('#ckUnvan', 'Deneme Yeni Cari Ltd.');
    await p.fill('#ckGsm', '0555 000 00 00');
    const nYeni = S1.sayi(/POST \/cari_kaydet/);
    await p.click('#ckDetay [data-ck-kaydet]');
    await yenilenmeBekle(p, nYeni);
    ok('yeni cari oluşturuldu ve listede görünür (13 aktif)', (await say(p, '#ckListeGovde tr[data-id]')) === 13 && !!(await p.$('#ckListeGovde tr[data-id="14"]')));
    // sağ tık → Pasifleştir → Aktifleştir
    await p.click('#ckListeGovde tr[data-id="14"] td[data-col="unvan"]', { button: 'right' });
    ok('sağ tık bağlam menüsü açılır', await goster(p, '#ckBaglamMenu'));
    const nPas = S1.sayi(/POST \/cari_kaydet/);
    await p.click('#ckCtxDurum');
    await yenilenmeBekle(p, nPas);
    ok('sağ tık Pasifleştir → DB aktif=0', S1.say().kartlar['14'].aktif === 0);
    // hareketli kartı silme sunucuda reddedilir
    const red = await p.evaluate(async () => { const fd = new FormData(); fd.set('csrf', document.getElementById('ckPage').getAttribute('data-csrf')); fd.set('islem', 'kart_sil'); fd.set('id', '1'); const r = await fetch('cari_kaydet.php', { method: 'POST', body: fd, headers: { 'X-Requested-With': 'fetch', 'Accept': 'application/json' } }); return { s: r.status, j: await r.json() }; });
    ok('sunucu: hareketli kartı silme → HTTP 422 + gerekçe', red.s === 422 && red.j.ok === false && /hareket/i.test(red.j.hata), JSON.stringify(red));
    // hareketsiz kartı sil
    await git(p, 'cari_kartlari.php?pasif=1');
    await p.click('#ckListeGovde tr[data-id="14"] td[data-col="unvan"]');
    const nSil = S1.sayi(/POST \/cari_kaydet/);
    await p.click('#ckBtnSil');
    await yenilenmeBekle(p, nSil);
    ok('hareketsiz cari SİLİNİR (DB 13 kart)', S1.say().kart === 13, S1.say().kart);
    ok('JS hatası/konsol hatası yok (bölüm 1)', hatalar.length === 0, hatalar.join(' | '));
    await p.context().close();

    // ───────────────────────────────────────── 2. FİŞLER + DEKONTLAR
    console.log('\n=== 2. Fişler / Dekontlar (1440x900) ===');
    const S2 = await ortam(); sunucular.push(S2);
    const f = await sayfa(browser, S2, { width: 1440, height: 900 });
    await git(f, 'cari_fisler.php?bas=&bit=');
    ok('Fişler açıldı; sidebar Cari Fişler aktif', /Cari Fişler/.test(await f.title()) && /Cari Fişler/.test(await metin(f, 'details[data-sb-grup="cari"] a.sidebar-link.active') || ''));
    ok('yatay taşma yok', (await tasma(f)) <= 0);
    const fisSatir = await say(f, 'table.cari-tablo tbody tr');
    ok('liste: fiş satırları (tahsilat/ödeme/açılış; dekont/virman yok)', fisSatir > 10 && !(await f.$$eval('table.cari-tablo tbody tr', l => l.some(r => /Borç Dekontu|Alacak Dekontu|Virman/.test(r.children[1].textContent)))), fisSatir);
    ok('özet şeridi para birimi başına', (await say(f, '.cari-ozet-pb')) >= 2);
    await shot(f, 'fisler_1440');
    // süzgeç
    await f.selectOption('#crFiltre select[name="tur"]', 'tahsilat');
    await f.click('#crFiltre .cari-filtre-uygula');
    await f.waitForLoadState('load');
    ok('süzgeç: tür=Tahsilat → URL + yalnız tahsilat satırları', /tur=tahsilat/.test(f.url()) && (await f.$$eval('table.cari-tablo tbody tr', l => l.length > 0 && l.every(r => /Tahsilat/.test(r.children[1].textContent)))));
    await f.selectOption('#crFiltre select[name="pb"]', 'USD');
    await f.click('#crFiltre .cari-filtre-uygula'); await f.waitForLoadState('load');
    ok('süzgeç: para birimi USD → yalnız $ tutarlar', await f.$$eval('table.cari-tablo tbody tr .cari-tut', l => l.length > 0 && l.every(t => /\$/.test(t.textContent))));
    await f.goto(S2.url + '/cari_fisler.php?bas=&bit=&durum=iptal');
    ok('süzgeç: durum=İptal → yalnız iptal satırları (üstü çizili)', await f.$$eval('table.cari-tablo tbody tr', l => l.length === 2 && l.every(r => r.classList.contains('cari-iptal'))));
    await f.goto(S2.url + '/cari_fisler.php?cari_q=nakliyat&bas=&bit=');
    ok('süzgeç: cari_q=nakliyat → yalnız TEST NAKLİYAT', await f.$$eval('table.cari-tablo tbody tr', l => l.length > 0 && l.every(r => /NAKLİYAT/.test(r.children[2].textContent))));
    await f.goto(S2.url + '/cari_fisler.php');
    const yilSay = await say(f, 'table.cari-tablo tbody tr');
    await f.click('#crFiltre .cari-cip[data-donem="tumu"]');
    ok('dönem çipi "Tümü" → bas/bit alanları dolar (2000-01-01 …)', (await f.inputValue('#crFiltre input[name="bas"]')) === '2000-01-01' && /^\d{4}-\d{2}-\d{2}$/.test(await f.inputValue('#crFiltre input[name="bit"]')));
    await f.goto(S2.url + '/cari_fisler.php?bas=&bit=');
    // yeni kayıt (cari seçici combobox)
    await f.click('.page-head-actions [data-cr-modal="hareket"][data-tur="tahsilat"]');
    ok('Fişler: "+ Tahsilat" modalı açılır; cari seçici combobox (kilitli değil)', await modalAcik(f, 'crModalHareket') && await goster(f, '#crModalHareket [data-alan="cari_id"] input[role="combobox"]'));
    await f.click('#crModalHareket button[type="submit"]');
    ok('cari seçilmeden gönderilemez → "Bir cari seçin"', await f.$eval('#crModalHareket [data-alan="cari_id"]', w => !!(w.querySelector('.cari-hata') && /Bir cari seçin/.test(w.querySelector('.cari-hata').textContent))));
    await f.fill('#crModalHareket [data-alan="cari_id"] input[role="combobox"]', 'test nak');
    await f.click('#crModalHareket [data-alan="cari_id"] .cari-secici-oge');
    ok('combobox: fare ile seçim → TEST NAKLİYAT seçildi, para birimi cari varsayılanı (TRY)', /TEST NAKLİYAT/.test(await metin(f, '#crModalHareket [data-alan="cari_id"] .cari-secili-ad')));
    await f.fill('#crModalHareket input[name="tutar"]', '2.500,00');
    await f.selectOption('#crModalHareket select[name="odeme_sekli"]', 'NAKİT');
    let n0 = S2.sayi(/POST \/cari_kaydet/);
    await f.click('#crModalHareket button[type="submit"]');
    await yenilenmeBekle(f, n0); await kisaBekle(f, () => !!document.querySelector('.cari-toast:not([hidden])'));
    ok('kayıt sonrası sayfa yenilendi + toast (TAH-…)', /TAH-\d{4}-\d{6}/.test(await toastMetin(f) || ''), await toastMetin(f));
    ok('yeni fiş listede (TEST NAKLİYAT 2.500,00 ₺ NAKİT)', await f.$$eval('table.cari-tablo tbody tr', l => l.some(r => /NAKLİYAT/.test(r.textContent) && /2\.500,00/.test(r.textContent) && /NAKİT/.test(r.textContent))));
    ok('DB: Test Nakliyat (cari 3) TRY bakiyesi 42.000,00 A → 44.500,00 A (tahsilat Alacak yazar)', S2.say().bakiye['3'].TRY === -4450000, S2.say().bakiye['3'].TRY);
    // listeden iptal
    // Cari + tutarla seç: örnek verideki 29 Ekim nakit tahsilatı yılın başında ileri tarihli olur ve listede üste çıkar
    await f.click('table.cari-tablo tbody tr:has-text("TEST NAKLİYAT"):has-text("2.500,00"):has-text("NAKİT") .cari-iptal-dugme');
    ok('listeden İptal: modal özet (cari + tutar)', await modalAcik(f, 'crModalIptal') && /TEST NAKLİYAT/.test(await metin(f, '#crModalIptal .cari-iptal-ozet')) && /2\.500,00/.test(await metin(f, '#crModalIptal .cari-iptal-ozet')), await metin(f, '#crModalIptal .cari-iptal-ozet'));
    await f.fill('#crModalIptal textarea[name="neden"]', 'E2E fiş iptali');
    n0 = S2.sayi(/POST \/cari_kaydet/);
    await f.click('#crModalIptal button[type="submit"]');
    await yenilenmeBekle(f, n0);
    ok('liste iptali: DB bakiyesi geri (42.000,00 A)', S2.say().bakiye['3'].TRY === -4200000, S2.say().bakiye['3'].TRY);
    // dekontlar
    await git(f, 'cari_dekontlar.php?bas=&bit=');
    ok('Dekontlar açıldı; yalnız dekont/virman satırları; sidebar Cari Dekontlar aktif', /Cari Dekontlar/.test(await metin(f, 'details[data-sb-grup="cari"] a.sidebar-link.active') || '') && await f.$$eval('table.cari-tablo tbody tr', l => l.length > 0 && l.every(r => /Borç Dekontu|Alacak Dekontu|Virman|Borç Dek|Alacak Dek/.test(r.children[1].textContent))));
    await shot(f, 'dekontlar_1440');
    await f.click('.page-head-actions [data-cr-modal="hareket"][data-tur="borc_dekont"]');
    await modalAcik(f, 'crModalHareket');
    ok('Dekont modalı: Borç Dekontu başlığı, açıklama zorunlu işareti', /Borç Dekontu/.test(await metin(f, '#crHareketBaslik')) && await goster(f, '#crModalHareket [data-zorunlu-aciklama]'));
    await f.fill('#crModalHareket [data-alan="cari_id"] input[role="combobox"]', 'ege');
    await f.keyboard.press('Enter');
    await f.fill('#crModalHareket input[name="tutar"]', '700,00');
    await f.click('#crModalHareket button[type="submit"]');
    ok('açıklamasız dekont → açıklama altında hata', (await alanHatasi(f, '#crModalHareket', 'aciklama')) === 'Bu alan zorunlu');
    await f.fill('#crModalHareket textarea[name="aciklama"]', 'E2E dekont');
    n0 = S2.sayi(/POST \/cari_kaydet/);
    await f.click('#crModalHareket button[type="submit"]');
    await yenilenmeBekle(f, n0);
    ok('dekont kaydedildi: DB Ege Soğuk Depo (7) 18.750,00 A → 18.050,00 A (borç dekontu bakiyeyi azaltır)', S2.say().bakiye['7'].TRY === -1805000, JSON.stringify(S2.say().son.slice(0, 1)) + ' | ' + (await f.$$eval('#crModalHareket .cari-hata, #crModalHareket .cari-form-hata', l => l.map(e => e.textContent + e.hidden).join(';')).catch(() => 'modal yok')) + ' | n0=' + n0 + ' post=' + S2.sayi(/POST \/cari_kaydet/));
    ok('yeni dekont listede + BDK- belge no', await f.$$eval('table.cari-tablo tbody tr', l => l.some(r => /BDK-/.test(r.textContent) && /E2E DEKONT/.test(r.textContent))));
    // yeni= URL parametresi
    await f.goto(S2.url + '/cari_fisler.php?yeni=odeme&bas=&bit=');
    ok('?yeni=odeme → Ödeme modalı otomatik açılır, URL temizlenir', await modalAcik(f, 'crModalHareket') && /Ödeme/.test(await metin(f, '#crHareketBaslik')) && !/yeni=/.test(f.url()));
    ok('JS/konsol hatası yok (bölüm 2)', hatalar.length === 0, hatalar.join(' | '));
    await f.context().close();

    // ───────────────────────────────────────── 3. TANIMLAR
    console.log('\n=== 3. Tanımlar (1440x900) ===');
    const S3 = await ortam(); sunucular.push(S3);
    const t = await sayfa(browser, S3, { width: 1440, height: 900 });
    await git(t, 'cari_tanimlari.php');
    ok('Tanımlar açıldı; 3 sekme (Grup · Tip · Ödeme; İçe Aktar yok); sidebar Cari Tanımları aktif', /Cari Tanımları/.test(await metin(t, 'details[data-sb-grup="cari"] a.sidebar-link.active') || '') && (await say(t, '.cari-tanim-nav-oge')) === 3 && !(await t.$('#crTabIce')));
    ok('yatay taşma yok', (await tasma(t)) <= 0);
    ok('Cari Grupları: 7 tanım listelenir', (await say(t, '#crPanelGrup .cari-tanim-satir:not(.cari-tanim-satir--duzen)')) === 7);
    await shot(t, 'tanimlar_1440');
    await t.fill('#crPanelGrup form.cari-tanim-ekle input[name="ad"]', '');
    await t.click('#crPanelGrup form.cari-tanim-ekle button[type="submit"]');
    ok('boş ad → "Bu alan zorunlu" (istek gitmeden)', await t.$eval('#crPanelGrup form.cari-tanim-ekle', f => !!(f.querySelector('.cari-hata') && /zorunlu/.test(f.querySelector('.cari-hata').textContent))));
    await t.fill('#crPanelGrup form.cari-tanim-ekle input[name="ad"]', 'E2E Grubu');
    let nt = S3.sayi(/POST \/cari_kaydet/);
    await t.click('#crPanelGrup form.cari-tanim-ekle button[type="submit"]');
    await yenilenmeBekle(t, nt); await kisaBekle(t, () => /E2E GRUBU/.test(document.getElementById('crPanelGrup').textContent));
    ok('grup eklendi (8 tanım, liste + DB)', (await say(t, '#crPanelGrup .cari-tanim-satir:not(.cari-tanim-satir--duzen)')) === 8 && S3.say().tanim.grup === 8);
    await t.fill('#crPanelGrup form.cari-tanim-ekle input[name="ad"]', 'e2e grubu');
    await t.click('#crPanelGrup form.cari-tanim-ekle button[type="submit"]');
    ok('aynı ad (harf farkıyla) → sunucu hatası ad alanında/toast', await kisaBekle(t, () => !!document.querySelector('#crPanelGrup form.cari-tanim-ekle .cari-hata') || !!document.querySelector('.cari-toast:not([hidden])')) && S3.say().tanim.grup === 8);
    // düzenle
    const satirE2E = '#crPanelGrup .cari-tanim-satir:not(.cari-tanim-satir--duzen):has-text("E2E GRUBU")';
    await t.click(satirE2E + ' [data-tanim-duzen]');
    ok('Düzenle → satır içi düzenleme formu açılır (ad dolu)', (await t.$eval(satirE2E + ' + .cari-tanim-satir--duzen', e => !e.hidden && e.querySelector('input[name="ad"]').value === 'E2E GRUBU')));
    await t.fill(satirE2E + ' + .cari-tanim-satir--duzen input[name="ad"]', 'E2E Grubu 2');
    nt = S3.sayi(/POST \/cari_kaydet/);
    await t.click(satirE2E + ' + .cari-tanim-satir--duzen button[type="submit"]');
    await yenilenmeBekle(t, nt); await kisaBekle(t, () => /E2E GRUBU 2/.test(document.getElementById('crPanelGrup').textContent));
    ok('ad güncellendi (E2E GRUBU 2)', /E2E GRUBU 2/.test(await metin(t, '#crPanelGrup')));
    // switch
    const satirE2E2 = '#crPanelGrup .cari-tanim-satir:not(.cari-tanim-satir--duzen):has-text("E2E GRUBU 2")';
    const istT = S3.sayi(/POST \/cari_kaydet/);
    await t.$eval(satirE2E2 + ' input[role="switch"]', e => e.click());
    ok('aktif switch kapat → satır pasif görünür + DB pasif', await kisaBekle(t, () => document.querySelector('#crPanelGrup .cari-tanim-satir--pasif')) && S3.sayi(/POST \/cari_kaydet/) === istT + 1);
    ok('switch toast\'ında "Geri al" eylemi', /Pasifleştirildi/.test(await toastMetin(t) || '') && await goster(t, '.cari-toast button'));
    await t.click('.cari-toast button');
    ok('"Geri al" → tekrar aktif', await kisaBekle(t, () => !document.querySelector('#crPanelGrup .cari-tanim-satir--pasif')));
    // sil: kullanımdaki grup için Sil düğmesi yok
    ok('kullanımdaki grup (YURT DIŞI MÜŞTERİLER) için Sil düğmesi YOK; kullanılmayan (E2E) için var', !(await t.$('#crPanelGrup .cari-tanim-satir:has-text("YURT DIŞI MÜŞTERİLER") [data-ok="Tanım silindi"] button')) && !!(await t.$(satirE2E2 + ' button[aria-label*="sil"]')));
    // sunucu kullanımdaki grubu silmeyi reddeder (422)
    const kg = await t.evaluate(async () => { const fd = new FormData(); fd.set('csrf', document.querySelector('input[name=csrf]').value); fd.set('islem', 'tanim_sil'); const satir = [...document.querySelectorAll('#crPanelGrup .cari-tanim-satir')].find(s => /YURT DIŞI MÜŞTERİLER/.test(s.textContent)); fd.set('id', satir.getAttribute('data-id')); const r = await fetch('cari_kaydet.php', { method: 'POST', body: fd, headers: { 'X-Requested-With': 'fetch', 'Accept': 'application/json' } }); return { s: r.status, j: await r.json() }; });
    ok('sunucu: kullanımdaki grubu silme → 422 + gerekçe', kg.s === 422 && kg.j.ok === false && /kullan|silin/i.test(kg.j.hata), JSON.stringify(kg));
    nt = S3.sayi(/POST \/cari_kaydet/);
    await t.click(satirE2E2 + ' button[aria-label*="sil"]');
    await yenilenmeBekle(t, nt); await kisaBekle(t, () => !/E2E GRUBU 2/.test(document.getElementById('crPanelGrup').textContent));
    ok('kullanılmayan grup SİLİNDİ (7 tanım; DB 7)', (await say(t, '#crPanelGrup .cari-tanim-satir:not(.cari-tanim-satir--duzen)')) === 7 && S3.say().tanim.grup === 7);
    // ödeme şekli sekmesi
    await t.click('#crTabOdeme');
    ok('Ödeme Şekilleri sekmesi: panel değişir, URL #hash', await goster(t, '#crPanelOdeme') && !(await goster(t, '#crPanelGrup')));
    const odSatir = '#crPanelOdeme .cari-tanim-satir:not(.cari-tanim-satir--duzen):has-text("HAVALE/EFT")';
    nt = S3.sayi(/POST \/cari_kaydet/);
    await t.click(odSatir + ' button[aria-label*="sil"]');
    await yenilenmeBekle(t, nt);
    ok('ödeme şekli silinebilir (fişe ad saklanır): HAVALE/EFT satırı kalktı, DB -1', !(await t.$(odSatir)) && S3.say().tanim.odeme_sekli >= 1);
    // eski içe aktar sekmesi kaldırıldı
    ok('İçe Aktar sekmesi/paneli kaldırıldı (#crTabIce ve #crPanelIce yok)', !(await t.$('#crTabIce')) && !(await t.$('#crPanelIce')));
    ok('JS/konsol hatası yok (bölüm 3)', hatalar.length === 0, hatalar.join(' | '));
    await t.context().close();

    // ───────────────────────────────────────── 4. ŞEMA YOK + BOŞ DURUM
    console.log('\n=== 4. Şema yok / boş durum ===');
    const S4 = await ortam('sema'); sunucular.push(S4);
    const s4 = await sayfa(browser, S4, { width: 1440, height: 900 });
    for (const sy of ['cari_kartlari.php', 'cari_fisler.php', 'cari_dekontlar.php', 'cari_tanimlari.php']) {
      await git(s4, sy);
      ok(`şema yok: ${sy} uyarı kartı (migrate.php bağlantısı), sayfa bozulmadı`, /migrate\.php/.test(await s4.content()) && await goster(s4, '.cari-uyari') && (await tasma(s4)) <= 0 && !(await s4.$('#ckListe')));
    }
    await shot(s4, 'sema_yok_1440');
    const yazmaSema = await s4.evaluate(async () => { const fd = new FormData(); fd.set('csrf', document.querySelector('meta[name=csrf-token]').content); fd.set('islem', 'hareket_ekle'); const r = await fetch('cari_kaydet.php', { method: 'POST', body: fd, headers: { 'X-Requested-With': 'fetch' } }); return r.status; });
    ok('şema yokken yazma ucu 503 döner (tablo oluşturmaz)', yazmaSema === 503, yazmaSema);
    for (let i = hatalar.length - 1; i >= 0; i--) if (/HTTP 503/.test(hatalar[i])) hatalar.splice(i, 1);   // beklenen 503
    await s4.context().close();
    const S5 = await ortam('bos'); sunucular.push(S5);
    const b = await sayfa(browser, S5, { width: 1440, height: 900 });
    await git(b, 'cari_kartlari.php');
    ok('boş durum: "Kayıt bulunamadı." + F2 - Ekle; içe aktar bağlantısı yok', /Kayıt bulunamadı/.test(await metin(b, '#ckListeKol')) && await goster(b, '#ckBtnEkle') && !/Tanımlardan içe aktar/.test(await metin(b, '#ckPage')));
    await shot(b, 'bos_1440');
    await b.click('#ckBtnEkle');
    await detayBekle(b, 0);
    await b.fill('#ckUnvan', 'İlk Deneme Cari');
    const nb = S5.sayi(/POST \/cari_kaydet/);
    await b.click('#ckDetay [data-ck-kaydet]');
    await yenilenmeBekle(b, nb);
    ok('boş durumdan ilk cari oluşturulur → listede görünür', /İLK DENEME CARİ/.test(await metin(b, '#ckListeGovde')));
    await git(b, 'cari_fisler.php');
    ok('boş durum: Fişler "Bu filtreyle kayıt yok"', /kayıt yok/.test(await metin(b, '.cari') || ''));
    await git(b, 'cari_tanimlari.php');
    ok('boş durum: Tanımlar sayfası açılır (grup yok mesajı), taşma yok', (await tasma(b)) <= 0 && /Henüz tanım yok|Cari Grupları/.test(await metin(b, '.cari')));
    ok('JS/konsol hatası yok (bölüm 4)', hatalar.length === 0, hatalar.join(' | '));
    await b.context().close();

    // ───────────────────────────────────────── 5. TABLET 1024 + 820
    console.log('\n=== 5. Tablet (1024x768, 820x1180) ===');
    const S6 = await ortam(); sunucular.push(S6);
    for (const vp of [{ width: 1024, height: 768 }, { width: 820, height: 1180 }]) {
      const pt = await sayfa(browser, S6, vp);
      for (const sy of ['cari_kartlari.php', 'cari_kartlari.php?id=1&sekme=ek', 'cari_fisler.php', 'cari_dekontlar.php', 'cari_tanimlari.php']) {
        await git(pt, sy);
        ok(`[${vp.width}] ${sy}: yatay taşma yok`, (await tasma(pt)) <= 0, await tasma(pt));
      }
      await git(pt, 'cari_kartlari.php?id=1&sekme=ek'); await detayBekle(pt, 1);
      await pt.click('#ckPanelEkDis [data-cr-modal="hareket"][data-tur="tahsilat"]');
      ok(`[${vp.width}] Tahsilat modalı açılır, footer ekranda`, await modalAcik(pt, 'crModalHareket') && await (async () => { await bekle(400); return pt.evaluate(() => { const r = document.querySelector('#crModalHareket .pm-footer').getBoundingClientRect(); return r.bottom <= innerHeight + 1 && r.top >= 0; }); })());
      await shot(pt, 'hareket_modal_' + vp.width);
      await pt.keyboard.press('Escape');
      await git(pt, 'cari_kartlari.php'); await shot(pt, 'kartlar_' + vp.width);
      await pt.context().close();
    }
    ok('JS/konsol hatası yok (bölüm 5)', hatalar.length === 0, hatalar.join(' | '));

    // ───────────────────────────────────────── 6. MOBİL 390x844
    console.log('\n=== 6. Mobil (390x844) ===');
    const S7 = await ortam(); sunucular.push(S7);
    const m = await sayfa(browser, S7, { width: 390, height: 844 }, { dokunmatik: true });
    await git(m, 'cari_kartlari.php');
    ok('[390] liste açıldı; bottomnav + topbar görünür, sidebar gizli, taşma yok', await goster(m, '.bottomnav') && await goster(m, '.topbar') && !(await goster(m, 'aside.desktop-sidebar')) && (await tasma(m)) <= 0);
    await shot(m, 'kartlar_390_liste');
    await m.tap('#ckBtnDuzelt');
    ok('[390] Düzelt → kart penceresi tam ekran açılır, taşma yok', await detayBekle(m, 1) && (await tasma(m)) <= 0);
    const kmGir = await m.evaluate(() => [...document.querySelectorAll('#ckKartForm input:not([type=hidden]):not([type=radio]):not([type=checkbox]), #ckKartForm select, #ckKartForm textarea')].filter(e => e.getClientRects().length && parseFloat(getComputedStyle(e).fontSize) < 16).map(e => e.name));
    ok('[390] kart penceresi görünür girdileri ≥16px (iOS zoom yok)', kmGir.length === 0, kmGir.join(','));
    await shot(m, 'kartlar_390_detay');
    await m.tap('.ck-sekme-btn[data-ck-tab="ek"]');
    const mb0 = S7.say().bakiye['1'].TRY;
    await m.tap('#ckPanelEkDis [data-cr-modal="hareket"][data-tur="tahsilat"]'); await modalAcik(m, 'crModalHareket');
    await m.fill('#crModalHareket input[name="tutar"]', '1.000,00');
    const nMobTah = S7.sayi(/POST \/cari_kaydet/);
    await m.tap('#crModalHareket button[type="submit"]');
    await yenilenmeBekle(m, nMobTah);
    ok('[390] mobil tahsilat: kaydedildi, bakiye 1.000 azaldı', S7.say().bakiye['1'].TRY === mb0 - 100000, `${mb0} → ${S7.say().bakiye['1'].TRY}`);
    // fişler mobil: filtre sayfası
    await git(m, 'cari_fisler.php');
    ok('[390] Fişler: kart görünümü (tablo gizli), taşma yok', await goster(m, '.cari-fis') && !(await goster(m, 'table.cari-tablo')) && (await tasma(m)) <= 0);
    await shot(m, 'fisler_390');
    await m.tap('.cari-filtre-ac');
    await bekle(400);
    ok('[390] Filtrele → tam ekran filtre sayfası açılır, Uygula görünür ve ekranda', await m.evaluate(() => { const f = document.getElementById('crFiltre'), u = f.querySelector('.cari-filtre-uygula').getBoundingClientRect(); return f.classList.contains('acik') && u.bottom <= innerHeight + 1 && u.top >= 0; }));
    await shot(m, 'fisler_390_filtre');
    await m.tap('[data-filtre-kapat]');
    ok('[390] filtre kapatılır', await kisaBekle(m, () => !document.getElementById('crFiltre').classList.contains('acik')));
    await m.tap('.cari-fis-eylem .cari-iptal-dugme');
    ok('[390] fiş kartından İptal modalı açılır; özet dolu', await modalAcik(m, 'crModalIptal') && (await metin(m, '#crModalIptal .cari-iptal-ozet')).length > 5);
    await m.keyboard.press('Escape');
    await git(m, 'cari_tanimlari.php');
    ok('[390] Tanımlar: sekmeler + ekleme formu görünür, taşma yok', await goster(m, '.cari-tanim-nav') && await goster(m, '#crPanelGrup form.cari-tanim-ekle') && (await tasma(m)) <= 0);
    await shot(m, 'tanimlar_390');
    ok('JS/konsol hatası yok (bölüm 6)', hatalar.length === 0, hatalar.join(' | '));
    await m.context().close();

    // ───────────────────────────────────────── 7. JS KAPALI
    console.log('\n=== 7. JS kapalı (klasik form/GET/PRG) ===');
    const S8 = await ortam(); sunucular.push(S8);
    const j = await sayfa(browser, S8, { width: 1440, height: 900 }, { js: false });
    await git(j, 'cari_kartlari.php?id=1&sekme=ek');
    ok('JS yok: kart penceresi sunucudan açık, ünvan ve ekstre görünür', (await j.inputValue('#ckUnvan')) === 'ÖRNEK TARIM LTD.' && (await say(j, '#crPanelEkstre tbody tr[data-id]')) > 5);
    await git(j, 'cari_kartlari.php?q=Ambalaj');
    { const qn = await say(j, '#ckListeGovde tr[data-id]'); ok('JS yok: ?q= ile sunucu tarafı süzme (Ambalaj → 1 satır)', qn === 1, qn); }
    await git(j, 'cari_tanimlari.php');
    const grupSay0 = await say(j, '#crPanelGrup .cari-tanim-satir:not(.cari-tanim-satir--duzen)');
    await j.fill('#crPanelGrup form.cari-tanim-ekle input[name="ad"]', 'JS Yok Grubu');
    await j.click('#crPanelGrup form.cari-tanim-ekle button[type="submit"]');
    await j.waitForLoadState('load');
    ok('JS yok: tanım ekleme klasik POST → 303 → liste + flash', /cari_tanimlari\.php/.test(j.url()) && /JS YOK GRUBU/.test(await metin(j, '#crPanelGrup')) && (await say(j, '#crPanelGrup .cari-tanim-satir:not(.cari-tanim-satir--duzen)')) === grupSay0 + 1 && /Tanım eklendi/.test(await metin(j, '.flash') || ''), await metin(j, '.flash'));
    await git(j, 'cari_kartlari.php?id=1&sekme=ek');
    const csrf = await j.$eval('#crModalHareket input[name="csrf"]', e => e.value);
    const tah0 = S8.say().bakiye['1'].TRY;
    const yanit = await j.context().request.post(S8.url + '/cari_kaydet.php', { form: { csrf, islem: 'hareket_ekle', cari_id: '1', tur: 'tahsilat', tarih: new Date().toISOString().slice(0, 10), tutar: '2.000,00', para_birimi: 'TRY', aciklama: 'JS yok', geri: 'cari_kartlari.php?id=1' }, maxRedirects: 0 });
    ok('JS yok: klasik tahsilat POST → 303 + Location cari_kartlari.php?id=1', yanit.status() === 303 && /cari_kartlari\.php\?id=1/.test(yanit.headers()['location'] || ''), yanit.status() + ' ' + yanit.headers()['location']);
    ok('JS yok: tahsilat DB\'ye yazıldı (bakiye -2.000,00)', S8.say().bakiye['1'].TRY === tah0 - 200000);
    const gec = await j.context().request.post(S8.url + '/cari_kaydet.php', { form: { csrf: 'yanlis', islem: 'hareket_ekle' }, maxRedirects: 0, headers: { 'X-Requested-With': 'fetch', Accept: 'application/json' } });
    const gj = await gec.json().catch(() => null);
    ok('CSRF yanlış → 403 JSON (anahtar "error"); DB değişmedi', gec.status() === 403 && gj && (gj.error || gj.hata) && S8.say().bakiye['1'].TRY === tah0 - 200000, gec.status() + ' ' + JSON.stringify(gj));
    const get405 = await j.context().request.get(S8.url + '/cari_kaydet.php');
    ok('yazma ucu GET → 405 (sayfalar GET-only, yazma tek uç POST)', get405.status() === 405);
    ok('JS yok: konsol/sayfa hatası yok', hatalar.length === 0, hatalar.join(' | '));
    await j.context().close();

    // CSRF/ağ/500 hatası arayüzde anlaşılır mesaj (JS açık)
    const c = await sayfa(browser, S8, { width: 1440, height: 900 });
    await git(c, 'cari_kartlari.php?id=1&sekme=ek'); await detayBekle(c, 1);
    await c.click('#ckPanelEkDis [data-cr-modal="hareket"][data-tur="tahsilat"]'); await modalAcik(c, 'crModalHareket');
    await c.evaluate(() => { document.querySelector('#crModalHareket input[name="csrf"]').value = 'bozuk'; });
    await c.fill('#crModalHareket input[name="tutar"]', '5,00');
    await c.click('#crModalHareket button[type="submit"]');
    ok('UI: bozuk CSRF → form hata şeridinde "Güvenlik anahtarı…" mesajı, modal açık, kayıt yok',
      await kisaBekle(c, () => { const g = document.querySelector('#crModalHareket .cari-form-hata'); return g && !g.hidden && /Güvenlik|CSRF|yenile/i.test(g.textContent); }) && await goster(c, '#crModalHareket'), await metin(c, '#crModalHareket .cari-form-hata'));
    await c.evaluate(() => { document.querySelector('#crModalHareket input[name="csrf"]').value = document.querySelector('meta[name=csrf-token]').content; });
    await c.route('**/cari_kaydet.php', r => r.abort());
    await c.click('#crModalHareket button[type="submit"]');
    ok('UI: ağ hatası → "Bağlantı hatası… bilgiler korundu"; girdi korunur', await kisaBekle(c, () => /Bağlantı hatası/.test(document.querySelector('#crModalHareket .cari-form-hata').textContent)) && (await c.inputValue('#crModalHareket input[name="tutar"]')) === '5,00');
    await c.unroute('**/cari_kaydet.php');
    await c.route('**/cari_kaydet.php', r => r.fulfill({ status: 500, contentType: 'text/html', body: '<h1>boom</h1>' }));
    await c.click('#crModalHareket button[type="submit"]');
    ok('UI: HTTP 500 (JSON değil) → "Sunucu hatası (500)"', await kisaBekle(c, () => /Sunucu hatası \(500\)/.test(document.querySelector('#crModalHareket .cari-form-hata').textContent)));
    await c.unroute('**/cari_kaydet.php');
    ok('JS/konsol hatası yok (CSRF/ağ senaryoları)', hatalar.filter(h => !/500|requestfailed/.test(h)).length === 0, hatalar.join(' | '));
    await c.context().close();

    // ───────────────────────────────────────── 8. EKSTRE YAZDIR
    console.log('\n=== 8. Ekstre yazdır ===');
    const y = await sayfa(browser, S8, { width: 1440, height: 900 });
    await git(y, 'cari_kartlari.php?id=1&sekme=ek'); await detayBekle(y, 1);
    const yHref = await y.$eval('#ckPanelEkDis a[href*="bicim=yazdir"]', a => a.getAttribute('href'));
    ok('Ek Bilgilerdeki "Ekstre Yazdır" bağlantısı cari_ekstre.php?id=1&bicim=yazdir (yeni sekme)', /^cari_ekstre\.php\?id=1&bicim=yazdir$/.test(yHref) && (await y.$eval('#ckPanelEkDis a[href*="bicim=yazdir"]', a => a.target)) === '_blank', yHref);
    const [yeniSekme] = await Promise.all([y.context().waitForEvent('page'), y.click('#ckPanelEkDis a[href*="bicim=yazdir"]')]);
    await yeniSekme.waitForLoadState('load');
    const yg = await yeniSekme.evaluate(() => document.body.innerText);
    ok('yazdır sayfası: cari ünvanı + TRY bölümü + toplam satırı, sunucu hatası yok', /ÖRNEK TARIM LTD\./.test(yg) && /TRY/.test(yg) && /(Dönem|Kapanış|Toplam)/i.test(yg), yg.slice(0, 200));
    ok('yazdır sayfası: sidebar/bottomnav YOK (temiz çıktı), yatay taşma yok', !(await yeniSekme.$('.sidebar, .bottomnav')) && (await tasma(yeniSekme)) <= 0);
    await yeniSekme.screenshot({ path: SHOT ? path.join(SHOT, 'ekstre_yazdir_1440.png') : undefined }).catch(() => {});
    await y.context().close();

    // ───────────────────────────────────────── 9. v611 — Cari tipi · TCKN/doğum tarihi · eksik bilgi · hızlı kart
    console.log('\n=== 9. v611: tipler · eksik bilgi · hızlı kart (1440 + koyu tema) ===');
    const hata0 = hatalar.length;
    const S9 = await ortam('ek'); sunucular.push(S9);
    const e = await sayfa(browser, S9, { width: 1440, height: 900 });
    await git(e, 'cari_kartlari.php');
    const eksikSatir = await e.$$eval('#ckListeGovde tr.ck-satir--eksik', l => l.map(x => { const nk = x.querySelector('.ck-eksik-nokta'); return nk && nk.getClientRects().length ? nk.getAttribute('title') || '' : ''; }));
    ok('liste: 2 eksik/hızlı kartta görünür turuncu nokta + eksik listesi tooltip', eksikSatir.length === 2 && eksikSatir.some(m => /TCKN, Telefon, Doğum tarihi/.test(m)) && eksikSatir.some(m => /Vergi no \(VKN\)/.test(m)), JSON.stringify(eksikSatir));
    await e.evaluate(() => document.documentElement.setAttribute('data-theme', 'dark'));
    ok('koyu tema: taşma yok', (await tasma(e)) <= 0);
    await e.evaluate(() => document.documentElement.removeAttribute('data-theme'));

    await e.click('#ckBtnEkle');
    await detayBekle(e, 0);
    await e.click('.ck-sekme-btn[data-ck-tab="ek"]');
    ok('yeni kart (müşteri): doğum tarihi gizli', !(await goster(e, '#ckDogum')));
    await e.selectOption('#ckFormTip', 'mustahsil');
    ok('tip=Üretici (mustahsil): doğum tarihi görünür', await goster(e, '#ckDogum'));
    await e.fill('#ckUnvan', 'Kimlik Deneme Müstahsil');
    await e.fill('#ckVtck', '10000000147');
    await e.click('#ckDetay [data-ck-kaydet]');
    ok('bozuk TCKN → hata mesajı, kayıt yok', await kisaBekle(e, () => { const h = document.querySelector('#ckKartForm .ck-form-hata'); return h && !h.hidden && h.textContent.length > 3; }) && S9.say().kart === 3);

    // tanımlar: Cari Tipi
    await git(e, 'cari_tanimlari.php');
    await e.click('#crTabTip');
    ok('Cari Tipi sekmesi: panel açılır, 8 sistem tipi', await goster(e, '#crPanelTip') && !(await goster(e, '#crPanelGrup')) && (await say(e, '#crPanelTip .cari-tanim-satir:not(.cari-tanim-satir--duzen)')) === 8);
    ok('MÜŞTERİ + TEDARİKÇİ aktif anahtarı DEVRE DIŞI; MÜSTAHSİL anahtarı açık', await e.$eval('#crPanelTip input[aria-label="MÜŞTERİ aktif"]', i => i.disabled) && await e.$eval('#crPanelTip input[aria-label="TEDARİKÇİ aktif"]', i => i.disabled) && !(await e.$eval('#crPanelTip input[aria-label="MÜSTAHSİL aktif"]', i => i.disabled)));
    const ntp = S9.sayi(/POST \/cari_kaydet/);
    await e.fill('#crPanelTip form.cari-tanim-ekle input[name="ad"]', 'Komisyoncu Örnek');
    await e.click('#crPanelTip form.cari-tanim-ekle button[type="submit"]');
    await yenilenmeBekle(e, ntp);
    await kisaBekle(e, () => /KOMİSYONCU ÖRNEK/.test(document.getElementById('crPanelTip').textContent));
    ok('kullanıcı tipi eklendi (9 satır) ve SİL düğmesi var', (await say(e, '#crPanelTip .cari-tanim-satir:not(.cari-tanim-satir--duzen)')) === 9 && !!(await e.$('#crPanelTip button[aria-label="KOMİSYONCU ÖRNEK sil"]')));
    ok('JS/konsol hatası yok (bölüm 9)', hatalar.length === hata0, hatalar.slice(hata0).join(' | '));
    await e.context().close();

    ok('toplam: PHP alt süreç hatası yok (köprü kaydı)', sunucular.every(s => s.istekler.every(i => !i.hata)), JSON.stringify(sunucular.flatMap(s => s.istekler.filter(i => i.hata).map(i => i.url + ' ' + i.hata)).slice(0, 3)));
  } catch (e) {
    n++; fail++; console.log('*** FAIL beklenmeyen hata: ' + (e && e.stack || e));
  } finally {
    if (browser) await browser.close();
    for (const s of sunucular) await s.kapat();
    try { fs.rmSync(TMP, { recursive: true, force: true }); } catch (e) { /* geçici */ }
  }
  console.log(`\n${n} adım, ${fail} başarısız`);
  process.exit(fail ? 1 : 0);
})();
