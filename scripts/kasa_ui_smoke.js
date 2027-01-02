// =========================================================
// scripts/kasa_ui_smoke.js — "Kasa" TARAYICI uçtan uca testi (gerçek PHP + gerçek assets/kasa-fisleri.js ve assets/kasa.js)
//   NODE_PATH=/opt/node-tools/node_modules node scripts/kasa_ui_smoke.js   → çıkış 0 = geçti (Playwright yoksa ATLANIR)
//   KASA_SHOT=<klasör>   → ekran görüntüleri (kasa_pc_liste.png, kasa_pc_fis.png, kasa_mobil_liste.png, kasa_koyu_liste.png …; repoya konmaz); FATURA_SHOT verilirse oraya (CI)
//
// Sahte yanıt YOK: scripts/_kasa_e2e_sunucu.js her isteği scripts/_kasa_istek.php alt süreciyle GERÇEK kasa_*.php sayfalarında çalıştırır
// (gerçek config/helpers.php kabuğu + kasa_core + kasa_ui) ve assets/'i diskten sunar. Durum dosya SQLite'ta kalıcıdır; DB gerçeği
// scripts/kasa_ui_e2e_say.php ile okunur. Canlı DB'ye / migrasyona HİÇ dokunulmaz.
// Bölümler: 1 masaüstü 1366 (tam genişlikte tek liste, 23 sütun, klavye, Bul, süzgeç) · 2 uçtan uca (F2 tahsilat → yön değişikliği → gider → virman → özet/ekstre →
//           yetersiz bakiye → iki adımlı Sil → koyu tema) · 3 tanımlar 1366 · 4 tablet 820 · 5 mobil 390 (≥44px, ≥16px, dört pencere) · 6 şema yok / hiç kasa yok · 7 denetim.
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
const { baslat } = require('./_kasa_e2e_sunucu.js');
const TMP = fs.mkdtempSync(path.join(os.tmpdir(), 'kasa_ui_'));
const SHOT = process.env.KASA_SHOT || process.env.FATURA_SHOT || '';   // FATURA_SHOT: CI'daki ortak resim klasörü
let fail = 0, n = 0, dbNo = 0;
let sonAd = '';
const ok = (ad, k, ip) => { n++; sonAd = ad.slice(0, 70); if (!k) fail++; console.log(ad.padEnd(100) + (k ? 'OK' : '*** FAIL' + (ip !== undefined ? '\n    → ' + ip : ''))); };
const bekle = ms => new Promise(r => setTimeout(r, ms));
const hatalar = [];

async function ortam(mod) {
  const db = path.join(TMP, 'kasa' + (++dbNo) + '.sqlite');
  execFileSync('php', [path.join(__dirname, 'kasa_ui_e2e_setup.php'), db, mod || 'fisler'], { cwd: ROOT, stdio: 'pipe', timeout: 60000 });
  const srv = await baslat({ db, sid: 'kasaE2E' + dbNo, depolar: ['Merkez Depo'] });
  srv.say = () => JSON.parse(execFileSync('php', [path.join(__dirname, 'kasa_ui_e2e_say.php'), db], { cwd: ROOT, timeout: 60000 }).toString());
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
  p.setDefaultTimeout(20000); p.srv = srv; p.url0 = srv.url;
  return p;
}
const git = (p, yol) => p.goto(p.url0 + '/' + yol, { waitUntil: 'load' });
const tasma = p => p.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
const goster = (p, s) => p.$eval(s, e => !!(e.getClientRects().length) && getComputedStyle(e).visibility !== 'hidden').catch(() => false);
const metin = (p, s) => p.$eval(s, e => e.textContent.replace(/\s+/g, ' ').trim()).catch(() => null);
const gorunurSay = (p, s) => p.$$eval(s, l => l.filter(e => e.getClientRects().length).length);
const kisaBekle = async (p, fn, arg, ms) => { try { await p.waitForFunction(fn, arg, { timeout: ms || 6000 }); return true; } catch (e) { return false; } };
const postSay = p => p.srv.sayi(/^POST \/kasa_kaydet/);
async function yenilenmeBekle(p, n0) {
  for (let i = 0; i < 80 && postSay(p) <= n0; i++) await bekle(100);
  await bekle(300); await p.waitForLoadState('load');
  await kisaBekle(p, () => document.readyState === 'complete');
  await bekle(250);
}
async function modalAcik(p, id) { const r = await kisaBekle(p, i => { const m = document.getElementById(i); return m && !m.hidden && m.getBoundingClientRect().height > 50; }, id, 3000); await bekle(450); return r; }   // açılış animasyonu 220ms
const shot = async (p, ad) => { if (SHOT) { fs.mkdirSync(SHOT, { recursive: true }); await p.screenshot({ path: path.join(SHOT, (/^kasa_/.test(ad) ? ad : 'kasa_' + ad) + '.png') }); } };
const toastMetin = p => metin(p, '.ks-toast:not([hidden])');
const kucukHedef = (p, kapsam) => p.evaluate(k => [...document.querySelectorAll(k + ' a, ' + k + ' button, ' + k + ' select, ' + k + ' input:not([type=hidden]):not([type=checkbox])')]
  .filter(e => e.getClientRects().length && getComputedStyle(e).visibility !== 'hidden' && !e.closest('[hidden]') && !e.closest('.pm-overlay[hidden]') && !e.closest('.ks-kasa-liste') && !e.closest('.ks-tablo') && !e.closest('.ks-sekmeler'))
  .map(e => { const r = e.getBoundingClientRect(); return { s: e.tagName + '.' + String(e.className).split(' ')[0] + ':' + (e.textContent || e.name || '').trim().slice(0, 14), h: Math.round(r.height), w: Math.round(r.width) }; })
  .filter(x => x.h < 44 || x.w < 44), kapsam);
const kucukYazi = (p, kapsam) => p.evaluate(k => [...document.querySelectorAll(k + ' input:not([type=hidden]):not([type=checkbox]), ' + k + ' select, ' + k + ' textarea')]
  .filter(e => e.getClientRects().length).filter(e => parseFloat(getComputedStyle(e).fontSize) < 16).map(e => e.name || e.id || e.type), kapsam);

// ── Sağlamlık: hiçbir bekleme sonsuza dek sürmez ─────────────────────────────────────────────
let browser; const sunucular = [];
async function temizle() {   // tarayıcı + köprü sunucuları + geçici klasör; her adım zaman sınırlı (asılırsa atlanır)
  if (browser) await Promise.race([browser.close().catch(() => {}), bekle(10000)]);
  for (const s of sunucular) { try { await Promise.race([s.kapat(), bekle(3000)]); } catch (e) { /* kapanış */ } }
  try { fs.rmSync(TMP, { recursive: true, force: true }); } catch (e) { /* geçici */ }
}
const SURE_MS = +(process.env.KASA_UI_SURE_MS || 240000);   // tüm koşu için üst sınır
setTimeout(async () => {
  console.log('\n*** ZAMAN AŞIMI: koşu ' + SURE_MS / 1000 + ' sn içinde bitmedi (son adım: ' + n + '. — "' + sonAd + '") — tarayıcı/köprü kapatılıp çıkılıyor');
  await temizle(); process.exit(2);
}, SURE_MS).unref();
let kapaniyor = false;
const olumcul = async (e) => { if (kapaniyor) return; kapaniyor = true; console.log('\n*** BEKLENMEYEN HATA (süreç düzeyi): ' + (e && e.stack || e)); await temizle(); process.exit(1); };
process.on('unhandledRejection', olumcul); process.on('uncaughtException', olumcul);
process.on('SIGTERM', async () => { console.log('\n*** SIGTERM alındı — temizlenip çıkılıyor'); await temizle(); process.exit(143); });

(async () => {
  try {
    browser = await pw.chromium.launch(process.env.PW_CHROMIUM ? { executablePath: process.env.PW_CHROMIUM } : {});

    // ───────────────────────────── 1. MASAÜSTÜ 1366x800
    console.log('\n=== 1. Fişler (1366x800) ===');
    const S1 = await ortam('fisler'); sunucular.push(S1);
    const D0 = S1.say();
    const KID = Object.keys(D0.kasalar).find(i => D0.kasalar[i].ad === 'MERKEZ KASA');
    const BID = Object.keys(D0.kasalar).find(i => D0.kasalar[i].ad === 'ÖRNEK BANKA TL');
    const DID = Object.keys(D0.kasalar).find(i => D0.kasalar[i].ad === 'DÖVİZ KASASI');
    const SATIR = '#kfGovde tr[data-id]';
    const p = await sayfa(browser, S1, { width: 1366, height: 800 });
    await git(p, 'kasa_fisleri.php?kasa=' + KID);
    ok('sayfa açıldı: başlık Kasa Fişleri, seçili kasa MERKEZ KASA', /Kasa Fişleri/.test(await p.title()) && (await p.$eval('#kfKasa', e => e.selectedOptions[0].textContent)) === 'MERKEZ KASA');
    ok('sidebar görünür; bottomnav gizli', await goster(p, 'aside.desktop-sidebar') && !(await goster(p, '.bottomnav')));
    const duzen = await p.evaluate(() => {
      const k = document.querySelector('.kf-page').getBoundingClientRect(), t = document.querySelector('.kf-top').getBoundingClientRect(), l = document.querySelector('.kf-table-wrap').getBoundingClientRect(), a = document.querySelector('.kf-foot').getBoundingClientRect();
      return { sayfaKayar: document.documentElement.scrollHeight - document.documentElement.clientHeight, tamGenis: Math.abs(l.width - k.width) < 24, altta: l.top >= t.bottom - 1, ayakEkranda: a.bottom <= innerHeight + 1, listeKayar: getComputedStyle(document.querySelector('.kf-table-wrap')).overflowX };
    });
    ok('TEK LİSTE: üst çubuk, altında tam genişlikte liste, ayak çubuğu ekranda; yanında detay paneli yok', duzen.sayfaKayar <= 2 && duzen.tamGenis && duzen.altta && duzen.ayakEkranda && /auto|scroll/.test(duzen.listeKayar) && !(await goster(p, '.ks-sag')), JSON.stringify(duzen));
    ok('yatay taşma yok', (await tasma(p)) <= 0);
    const KOLON = ['Tarih', 'Belge No', 'Kodu', 'Ünvanı', 'İşlem Tipi', 'Giren', 'Çıkan', 'Açıklama', 'Özel Kodu', 'Cari Tipi', 'Hareket Tipi', 'M!', 'BT', 'Ref', 'İlgi', 'İ.Ref', 'T.Ç. Ref', 'MuhFişNo', 'Şube', 'x', 'İşlem', 'Kullanıcı', 'İ.Zamanı'];
    const basliklar = await p.$$eval('#kfListe thead th', l => l.map(e => e.textContent.trim()));
    ok('23 sütun SEBO sırasında; yalnız x gizli', JSON.stringify(basliklar) === JSON.stringify(KOLON) && (await gorunurSay(p, '#kfListe thead th')) === 22, JSON.stringify(basliklar));
    ok('6 geçerli + 1 iptalli satır; iptalli satır işaretli', (await gorunurSay(p, SATIR)) === 7 && (await gorunurSay(p, '#kfGovde tr.kf-satir--iptal')) === 1, String(await gorunurSay(p, SATIR)));
    await shot(p, 'kasa_pc_liste');
    await p.keyboard.press('ArrowDown');
    ok('aşağı ok ikinci satırı seçer', await p.$eval(SATIR + ':nth-child(2)', e => e.classList.contains('kf-row-selected')));
    await p.keyboard.press('ArrowRight'); await p.keyboard.press(' ');
    ok('boşluk: Bul penceresi seçili sütunla (Belge No) açılır', await goster(p, '#kfBulDialog') && (await p.inputValue('#kfBulKolon')) === 'belge_no');
    await p.fill('#kfBulMetin', 'kvr'); await p.keyboard.press('Enter');
    ok('Bul: yalnız virman kalır, süzgeç çipi görünür', (await gorunurSay(p, SATIR)) === 1 && await goster(p, '#kfCipler button'));
    await p.click('#kfCipler button');
    ok('çip kaldırılınca bütün satırlar döner', (await gorunurSay(p, SATIR)) === 7);
    await p.selectOption('#kfKasa', '0'); await p.waitForLoadState('load'); await bekle(300);
    ok('-TÜM KASALAR-: adres kasa=0, bütün kasaların fişleri', /kasa=0/.test(p.url()) && (await gorunurSay(p, SATIR)) > 7 && (await tasma(p)) <= 0);
    await git(p, 'kasa_fisleri.php?kasa=' + KID);
    await p.fill('#kfBelge', 'KVR'); await p.click('.kf-tb-getir'); await p.waitForLoadState('load'); await bekle(200);
    ok('Belge No + Getir: tek satır', /belge=KVR/.test(p.url()) && (await gorunurSay(p, SATIR)) === 1);

    // ───────────────────────────── 2. UÇTAN UCA (PC)
    console.log('\n=== 2. Uçtan uca (1366): tahsilat → yön değişikliği → gider → virman → yetersiz bakiye → iki adımlı Sil ===');
    const pencere = async (q) => { const r = await kisaBekle(q, () => { const o = document.getElementById('kfPencere'); return !o.hidden && o.querySelector('#kfForm, #kfDetay, #kfEkstreForm'); }, null, 6000); await bekle(350); return r; };
    const F = ad => '#kfForm [name="' + ad + '"]';
    const ac = async (q, ad) => { await q.click('.kf-tb-grup [data-kf="' + ad + '"]'); return pencere(q); };
    const cariSec = async (q, c) => { await q.fill(F('cari_ara'), c.kod + ' — ' + c.unvan); await q.dispatchEvent(F('cari_ara'), 'change'); };
    await git(p, 'kasa_fisleri.php?kasa=' + KID);
    await p.keyboard.press('F2');
    ok('F2: Kasa Fişi penceresi; kasa seçili ve kilitli, cari alanı görünür', await pencere(p) && /Kasa Fişi/.test(await metin(p, '#kfPencereBaslik')) && (await p.inputValue(F('kasa_id'))) === KID && await goster(p, F('cari_ara')));
    const dlg = await p.$eval('#kfPencere .kf-pencere', e => { const r = e.getBoundingClientRect(), x = getComputedStyle(e.querySelector('.pm-close')).backgroundColor.match(/\d+/g).map(Number); return { z: +getComputedStyle(e.closest('.kf-ortu')).zIndex, ust: r.top >= 0, alt: r.bottom <= innerHeight, sol: r.left >= 0, sag: r.right <= innerWidth, kirmizi: x[0] > 150 && x[1] < 90 && x[2] < 90 }; });
    ok('pencere ekran içinde, z-index ≥ 560, kapatma düğmesi kırmızı', dlg.z >= 560 && dlg.ust && dlg.alt && dlg.sol && dlg.sag && dlg.kirmizi, JSON.stringify(dlg));
    // v789: ortak .pm-dialog 700px sınırı Ekstre'yi ve Büyüt'ü kesmesin
    const olcu = q => q.$eval('#kfPencere .kf-pencere', e => { const r = e.getBoundingClientRect(); return [r.left, r.top, r.width, r.height].map(Math.round).join(','); });
    const en = async q => +(await olcu(q)).split(',')[2];
    const buyut = async q => { await q.click('.kf-pencere [data-pencere="buyut"]'); await bekle(200); };
    ok('Kasa Fişi penceresi 700px', (await en(p)) === 700, await olcu(p));
    await buyut(p);
    ok('Kasa Fişi › Büyüt: pencere tüm ekranı kaplar', (await olcu(p)) === '0,0,1366,800', await olcu(p));
    await buyut(p);
    ok('Kasa Fişi › Büyüt yeniden: 700px\'e döner', (await en(p)) === 700, await olcu(p));
    let n0 = postSay(p);
    await p.click('[data-kf-kaydet]');
    ok('boş tutar: kutu işaretlenir, kayıt yazılmaz, pencere açık kalır', await kisaBekle(p, () => document.querySelector('#kfForm [name="tutar"]').classList.contains('kf-hatali')) && S1.say().hareket === D0.hareket && await goster(p, '#kfForm'));
    const cari = D0.cariler.find(c => /TİCARET/.test(c.unvan));
    await cariSec(p, cari);
    ok('cari seçilince gizli cari_id dolar', (await p.inputValue(F('cari_id'))) === String(cari.id));
    await p.fill(F('tutar'), '2.500,75');
    ok('bakiye ipucu: 81.325,50 → 83.826,25', /81\.325,50.*→.*83\.826,25/.test(await metin(p, '[data-tutar-ipucu]')), await metin(p, '[data-tutar-ipucu]'));
    await p.fill(F('aciklama'), 'Uçtan uca tahsilat');
    await shot(p, 'kasa_pc_fis');
    n0 = postSay(p); await p.keyboard.press('F9'); await yenilenmeBekle(p, n0);
    let D = S1.say();
    const yeniH = D.hareketler[D.hareketler.length - 1];
    ok('F9 kaydeder: cari_tahsilat G 2500.75, KTH-, cari bağı dolu, bakiye +250075', D.hareket === D0.hareket + 1 && yeniH.tur === 'cari_tahsilat' && yeniH.yon === 'G' && Number(yeniH.tutar) === 2500.75 && yeniH.belge_no.startsWith('KTH-') && yeniH.cari_hareket_id
      && D.kasalar[KID].bakiye === D0.kasalar[KID].bakiye + 250075, JSON.stringify(yeniH));
    const ch = D.cari_hareketler.find(c => c.id === yeniH.cari_hareket_id);
    ok('cari defteri: +1 hareket, Alacak 2500.75, kaynağı bu fiş', D.cari_hareket === D0.cari_hareket + 1 && ch && ch.yon === 'A' && Number(ch.tutar) === 2500.75 && ch.kaynak_modul === 'kasa' && Number(ch.kaynak_id) === yeniH.id, JSON.stringify(ch));
    ok('pencere kapandı, yeni fiş listede', !(await goster(p, '#kfPencere')) && await goster(p, SATIR + '[data-id="' + yeniH.id + '"]'));
    // yön değişikliği
    await p.dblclick(SATIR + '[data-id="' + yeniH.id + '"] td[data-col="unvan"]');
    ok('çift tık fişi dolu açar', await pencere(p) && (await p.inputValue(F('tutar'))).replace(/\./g, '') === '2500,75');
    await p.selectOption(F('tur'), 'cari_odeme');
    n0 = postSay(p); await p.click('[data-kf-kaydet]'); await yenilenmeBekle(p, n0);
    D = S1.say();
    const donmus = D.hareketler[D.hareketler.length - 1];
    ok('Tahsilat → Tediye: belge no aynı, yön C, bakiye −250075; eski hâli listede yok', donmus.belge_no === yeniH.belge_no && donmus.yon === 'C' && D.kasalar[KID].bakiye === D0.kasalar[KID].bakiye - 250075 && !(await goster(p, SATIR + '[data-id="' + yeniH.id + '"]')) && await goster(p, SATIR + '[data-id="' + donmus.id + '"]'), JSON.stringify(donmus));
    // gider (SEBO'da eşi olmayan kasa)
    await ac(p, 'ekle');
    await p.selectOption(F('tur'), 'gider');
    ok('Gider: kalem seçici açılır, cari gizlenir', await goster(p, '#kfForm select[name="kalem_id"]:not([disabled])') && !(await goster(p, F('cari_ara'))));
    const yemek = D.tanimlar.find(t => t.tur === 'gider' && t.ad === 'YEMEK'), yakit = D.tanimlar.find(t => t.tur === 'gider' && t.ad === 'YAKIT');
    await p.selectOption('#kfForm select[name="kalem_id"]:not([disabled])', String(yemek.id));
    await p.fill(F('tutar'), '120');
    n0 = postSay(p); await p.click('[data-kf-kaydet]'); await yenilenmeBekle(p, n0);
    D = S1.say();
    const gH = D.hareketler[D.hareketler.length - 1];
    ok('gider kaydedildi: C 120.00, kalem YEMEK, cari bağı yok', gH.tur === 'gider' && gH.yon === 'C' && Number(gH.tutar) === 120 && Number(gH.kalem_id) === yemek.id && !gH.cari_hareket_id);
    // virman
    const bOnce = D.kasalar[KID].bakiye;
    ok('Virman Fişi penceresi: kaynak Merkez Kasa', await ac(p, 'virman') && /Virman/.test(await metin(p, '#kfPencereBaslik')) && (await p.inputValue(F('kaynak_kasa_id'))) === KID);
    await p.selectOption(F('hedef_kasa_id'), BID);
    await p.fill(F('tutar'), '3.000');
    await shot(p, 'kasa_pc_virman');
    n0 = postSay(p); await p.click('[data-kf-kaydet]'); await yenilenmeBekle(p, n0);
    D = S1.say();
    const vh = D.hareketler.slice(-2);
    ok('virman: iki bacak, ortak KVR- belge no, çapraz bağ; bakiyeler −/+ 300000', vh[0].tur === 'virman' && vh[0].belge_no === vh[1].belge_no && vh[0].belge_no.startsWith('KVR-') && vh[0].bagli_id === vh[1].id && vh[1].bagli_id === vh[0].id
      && D.kasalar[KID].bakiye === bOnce - 300000 && D.kasalar[BID].bakiye === D0.kasalar[BID].bakiye + 300000, JSON.stringify(vh));
    // özetler + ekstre
    ok('Kasa Özetleri: TL ve USD ayrı, genel toplam var', await ac(p, 'ozet') && /GENEL TOPLAM/.test(await metin(p, '#kfPencereGovde')) && /USD/.test(await metin(p, '#kfPencereGovde')));
    await shot(p, 'kasa_pc_ozet');
    await p.keyboard.press('Escape');
    ok('Esc pencereyi kapatır', !(await goster(p, '#kfPencere')));
    ok('Kasa Ekstresi: satırlar ve kapanış bakiyesi kasanın bakiyesi', await ac(p, 'ekstre') && await kisaBekle(p, () => !!document.querySelector('#kfEkstreTablo tbody tr')) && (await metin(p, '#kfPencereGovde')).includes((D.kasalar[KID].bakiye / 100).toLocaleString('tr-TR', { minimumFractionDigits: 2 })), await metin(p, '#kfPencereGovde'));
    await shot(p, 'kasa_pc_ekstre');
    ok('Ekstre penceresi 1120px, ekran içinde', (await en(p)) === 1120 && (await tasma(p)) <= 0, await olcu(p));
    await buyut(p);
    ok('Ekstre › Büyüt: pencere tüm ekranı kaplar', (await olcu(p)) === '0,0,1366,800', await olcu(p));
    await shot(p, 'kasa_pc_ekstre_buyuk');
    await buyut(p);
    await p.keyboard.press('Escape');
    // yetersiz bakiye
    await git(p, 'kasa_fisleri.php?kasa=' + DID);
    await ac(p, 'ekle');
    await p.selectOption(F('tur'), 'gider');
    await p.selectOption('#kfForm select[name="kalem_id"]:not([disabled])', String(yakit.id));
    await p.fill(F('tutar'), '5.000');
    ok('Döviz Kasası: kur alanı görünür', await goster(p, '#kfForm [data-kur]'));
    const sayac0 = S1.say().hareket;
    await p.click('[data-kf-kaydet]');
    ok('yetersiz bakiye: uyarı kutusu çıkar, kayıt yazılmaz', await kisaBekle(p, () => { const e = document.querySelector('.kf-eksik'); return e && !e.hidden; }) && S1.say().hareket === sayac0);
    n0 = postSay(p);
    await p.click('.kf-eksik button:not([data-eksik="duzelt"])');
    await yenilenmeBekle(p, n0);
    D = S1.say();
    ok('"Yine de kaydet": bakiye −4.000,00 USD', D.hareket === sayac0 + 1 && D.kasalar[DID].bakiye === -400000);
    // iki adımlı Sil
    await git(p, 'kasa_fisleri.php?kasa=' + KID);
    const silSatir = SATIR + '[data-id="' + donmus.id + '"]';
    await p.click(silSatir + ' td[data-col="tarih"]');
    await p.keyboard.press('F3');
    ok('F3: silme penceresi fişi adıyla sorar', await goster(p, '#kfSilDialog') && (await metin(p, '#kfSilMetin')).includes(donmus.belge_no));
    n0 = postSay(p); await p.click('#kfSilOnay'); await yenilenmeBekle(p, n0);
    D = S1.say();
    const ih = D.hareketler.find(h => h.id === donmus.id);
    ok('ilk Sil: fiş ve cari bağı iptal, satır listede kırmızı kalır', ih.durum === 'iptal' && D.cari_hareketler.find(c => c.id === donmus.cari_hareket_id).durum === 'iptal' && await p.$eval(silSatir, e => e.classList.contains('kf-satir--iptal')), JSON.stringify(ih));
    await p.click(silSatir + ' td[data-col="tarih"]');
    await p.click('.kf-tb-grup [data-kf="sil"]');
    await p.click('#kfSilOnay');
    ok('ikinci Sil ek alan kartı çalışmadan yapılmaz ve bunu söyler', await kisaBekle(p, () => { const e = document.getElementById('kfSilHata'); return !e.hidden && /Kasa Fişi Ek Alanları/.test(e.textContent); }));
    await p.click('#kfSilVazgec');
    ok('audit: kasa modülü kayıtları yazıldı', S1.say().audit > D0.audit);
    // koyu tema
    await p.evaluate(() => document.documentElement.setAttribute('data-theme', 'dark')); await bekle(200);
    await shot(p, 'kasa_koyu_liste');
    await ac(p, 'ekle');
    ok('koyu tema: pencere zemini koyu, yazı açık', await p.$eval('#kfPencere .pm-body', e => { const s = getComputedStyle(e), a = c => (c.match(/[\d.]+/g) || []).slice(0, 3).reduce((t, x) => t + +x, 0); let z = e, b = s.backgroundColor; while (/rgba\(0, 0, 0, 0\)|transparent/.test(b) && z.parentElement) { z = z.parentElement; b = getComputedStyle(z).backgroundColor; } return a(b) < 300 && a(s.color) > 400; }));
    await shot(p, 'kasa_koyu_fis');
    await p.keyboard.press('Escape');
    ok('sayfa hata vermedi (pageerror / console / 5xx)', hatalar.length === 0, hatalar.join(' | '));
    await p.context().close();

    const pa = await sayfa(browser, S1, { width: 900, height: 1200 });
    await git(pa, 'kasa_cikti.php?kasa=' + KID);
    ok('A4 kasa defteri: KASA DEFTERİ başlığı, firma, devir + kapanış, yatay taşma yok', /KASA DEFTERİ/.test(await metin(pa, '.kasa-yz-tur')) && /KAPANIŞ/.test(await metin(pa, '.kasa-yz-toplam')) && (await gorunurSay(pa, '.kasa-yz-satir tbody tr')) >= 6 && (await tasma(pa)) <= 0);
    await shot(pa, 'a4_defter');
    await pa.context().close();

    // ───────────────────────────── 3. TANIMLAR 1366
    console.log('\n=== 3. Tanımlar (1366): kasa kartı ekle / düzenle / pasifleştir / sil ===');
    const p3 = await sayfa(browser, S1, { width: 1366, height: 800 });
    await git(p3, 'kasa_tanimlari.php');
    ok('sayfa açıldı: Kasa Tanımları, 3 sekme, kasa kartları listesi', /Kasa Tanımları/.test(await p3.title()) && (await gorunurSay(p3, '.ks-tanim-nav-oge')) === 3 && (await gorunurSay(p3, '.ks-kk')) === 3);
    ok('yatay taşma yok', (await tasma(p3)) <= 0);
    await shot(p3, 'tanimlar_pc');
    await p3.click('.ks-panel-ust [data-ks-modal="kart"]');
    ok('+ Yeni kasa → modal; kod önerisi KS-005; banka alanları gizli', await modalAcik(p3, 'ksModalKart') && (await p3.inputValue('#ksModalKart [name="kod"]')) === 'KS-005' && !(await goster(p3, '#ksModalKart [name="iban"]')));
    await p3.selectOption('#ksModalKart [name="tip"]', 'banka');
    ok('tip=Banka → banka adı / şube / IBAN alanları görünür', await goster(p3, '#ksModalKart [name="iban"]') && await goster(p3, '#ksModalKart [name="banka_adi"]'));
    await shot(p3, 'pc_kart_modal');
    await p3.fill('#ksModalKart [name="ad"]', 'Euro Hesabı');
    await p3.selectOption('#ksModalKart [name="para_birimi"]', 'EUR');
    await p3.fill('#ksModalKart [name="iban"]', 'bozuk');
    let n3 = postSay(p3);
    await p3.click('#ksModalKart button[type="submit"]');
    ok('geçersiz IBAN → 422 alan hatası, modal açık', await kisaBekle(p3, () => { const e = document.querySelector('#ksModalKart .ks-hata'); return e && /IBAN/.test(e.textContent); }) && await goster(p3, '#ksModalKart .pm-dialog'));
    await p3.fill('#ksModalKart [name="iban"]', 'TR33 0006 1005 1978 6457 8413 26');
    await p3.fill('#ksModalKart [name="banka_adi"]', 'Örnek Banka');
    await p3.check('#ksModalKart [name="eksi_izin"]');
    n3 = postSay(p3);
    await p3.keyboard.press('Control+Enter');
    await yenilenmeBekle(p3, n3);
    let E = S1.say();
    const yk = Object.values(E.kasalar).find(k => k.ad === 'EURO HESABI');
    ok('kasa kartı kaydedildi: KS-005, banka, EUR, eksi_izin=1, aktif; listede 4 kart; toast', E.kasa === D0.kasa + 1 && yk && yk.kod === 'KS-005' && yk.tip === 'banka' && yk.pb === 'EUR' && yk.eksi_izin === 1 && yk.aktif === 1 && (await gorunurSay(p3, '.ks-kk')) === 4 && /Kasa kaydedildi/.test(await toastMetin(p3) || ''));
    // düzenle (hareketli kart: para birimi kilitli)
    await p3.click('.ks-kk[data-id="' + KID + '"] [data-duzenle="1"]');
    ok('Düzenle (hareketli kasa): modal dolu (ad MERKEZ KASA), para birimi kilitli + ipucu', await modalAcik(p3, 'ksModalKart') && (await p3.inputValue('#ksModalKart [name="ad"]')) === 'MERKEZ KASA' && await p3.$eval('#ksModalKart select[name="para_birimi"]', e => e.disabled) && await goster(p3, '[data-pb-kilit]'));
    await p3.fill('#ksModalKart [name="aciklama"]', 'Ana nakit kasası');
    n3 = postSay(p3);
    await p3.click('#ksModalKart button[type="submit"]');
    await yenilenmeBekle(p3, n3);
    ok('düzenleme kaydedildi (aciklama), para birimi bozulmadı, hata yok', S1.say().kasalar[KID].pb === 'TRY' && /güncellendi|kaydedildi/.test(await toastMetin(p3) || ''));
    // pasifleştir + sil
    n3 = postSay(p3);
    const yid = Object.keys(S1.say().kasalar).find(i => S1.say().kasalar[i].ad === 'EURO HESABI');
    await p3.click('.ks-kk[data-id="' + yid + '"] [data-ks-islem="kart_durum"]');
    await yenilenmeBekle(p3, n3);
    E = S1.say();
    ok('Pasifleştir: kasa aktif=0; satır "Pasif" rozetli', E.kasalar[yid].aktif === 0 && (await gorunurSay(p3, '.ks-kk--pasif')) === 1);
    ok('hareketli kasanın Sil düğmesi devre dışı; hareketsiz (Euro) Sil etkin', await p3.$eval('.ks-kk[data-id="' + KID + '"] button.ks-tehlike', e => e.disabled) && await goster(p3, '.ks-kk[data-id="' + yid + '"] [data-ks-islem="kart_sil"]'));
    n3 = postSay(p3);
    await p3.click('.ks-kk[data-id="' + yid + '"] [data-ks-islem="kart_sil"]');   // confirm otomatik kabul
    await yenilenmeBekle(p3, n3);
    ok('Sil: hareketsiz kasa silindi (DB −1)', S1.say().kasa === D0.kasa);
    // kalemler
    await p3.click('#ksTabGider');
    ok('Gider sekmesi: panel görünür, URL ?sekme=gider (sayfa yenilemeden); 6 kalem', await goster(p3, '#ksPanelGider') && /sekme=gider/.test(p3.url()) && (await gorunurSay(p3, '#ksPanelGider .ks-tanim-satir:not(.ks-tanim-satir--duzen)')) === 6);
    await p3.fill('#ksPanelGider .ks-tanim-ekle [name="ad"]', 'Temsil Ağırlama');
    n3 = postSay(p3);
    await p3.click('#ksPanelGider .ks-tanim-ekle button[type="submit"]');
    await yenilenmeBekle(p3, n3);
    ok('yeni gider kalemi eklendi (DB gider 7); sayfa Gider sekmesinde', S1.say().tanim.gider === 7 && await goster(p3, '#ksPanelGider'));
    ok('sayfa hata vermedi', hatalar.length === 0, hatalar.join(' | '));
    await p3.context().close();

    // ───────────────────────────── 4. TABLET 820
    console.log('\n=== 4. Tablet (820x1000) ===');
    const S4 = await ortam('fisler'); sunucular.push(S4);
    const t = await sayfa(browser, S4, { width: 820, height: 1000 });
    await git(t, 'kasa_fisleri.php?kasa=' + KID);
    ok('yatay taşma yok; liste görünür, üst çubuk ekranda', (await tasma(t)) <= 0 && (await gorunurSay(t, SATIR)) === 7 && await t.$eval('.kf-top', e => e.getBoundingClientRect().right <= innerWidth + 1));
    await shot(t, 'kasa_tablet');
    // style.css html { scrollbar-gutter: stable } sağda 15px ayırır: 100vw değil, örtünün (.kf-ortu) kendi genişliği esas
    const tAc = await ac(t, 'ekstre'), ortuEn = await t.$eval('#kfPencere', e => Math.round(e.getBoundingClientRect().width));
    ok('tablet Ekstre: pencere örtüyü iki yanda 12px boşlukla doldurur', tAc && ortuEn > 780 && (await en(t)) === ortuEn - 24, (await olcu(t)) + ' / örtü ' + ortuEn + ' / açıldı ' + tAc);
    ok('tablet Ekstre: sayfa yana taşmaz', (await tasma(t)) <= 0, String(await tasma(t)));
    await buyut(t);
    ok('tablet Ekstre › Büyüt: tüm ekran', (await olcu(t)) === '0,0,820,1000', await olcu(t));
    await t.context().close();

    // ───────────────────────────── 5. MOBİL 390
    console.log('\n=== 5. Mobil (390x844) ===');
    const m = await sayfa(browser, S4, { width: 390, height: 844 }, { dokunmatik: true });
    await git(m, 'kasa_fisleri.php?kasa=' + KID);
    const kucukKf = k => m.evaluate(s => [...document.querySelectorAll(s + ' button, ' + s + ' select, ' + s + ' input:not([type=hidden]), ' + s + ' a')].filter(e => e.getClientRects().length && !e.closest('[hidden]') && !e.closest('#kfListe'))
      .map(e => ({ s: e.tagName + ':' + (e.textContent || e.name || '').trim().slice(0, 16), h: Math.round(e.getBoundingClientRect().height) })).filter(x => x.h < 44), k);
    ok('mobil liste: sayfa yana taşmaz, liste kendi içinde kayar', (await tasma(m)) <= 0 && (await gorunurSay(m, SATIR)) === 7 && await m.$eval('.kf-table-wrap', e => e.scrollWidth > e.clientWidth && /auto|scroll/.test(getComputedStyle(e).overflowX)));
    ok('mobil üst çubuk: hedefler ≥44px, girdiler ≥16px', (await kucukKf('.kf-top')).length === 0 && (await kucukYazi(m, '.kf-top')).length === 0, JSON.stringify([await kucukKf('.kf-top'), await kucukYazi(m, '.kf-top')]));
    await shot(m, 'kasa_mobil_liste');
    await m.evaluate(() => document.querySelector('.kf-tb-grup [data-kf="ekle"]').click());
    await pencere(m);
    const gv = await m.evaluate(() => {
      const d = document.querySelector('#kfPencere .kf-pencere').getBoundingClientRect(), k = document.querySelector('[data-kf-kaydet]').getBoundingClientRect(), nav = document.querySelector('.bottomnav'), n = nav && nav.getClientRects().length ? nav.getBoundingClientRect().top : innerHeight;
      const t = document.elementFromPoint(k.left + k.width / 2, k.top + k.height / 2);
      return { ekranda: d.top >= 0 && d.bottom <= innerHeight + 1, kaydet: k.top >= 0 && k.bottom <= innerHeight + 1, tik: !!t && !!t.closest('[data-kf-kaydet]'), n: Math.round(n), k: Math.round(k.bottom), tasma: document.documentElement.scrollWidth - document.documentElement.clientWidth };
    });
    ok('mobil pencere: ekran içinde, Kaydet görünür ve tıklanır, taşma yok', gv.ekranda && gv.kaydet && gv.tik && gv.tasma <= 0, JSON.stringify(gv));
    ok('mobil pencere: hedefler ≥44px, girdiler ≥16px', (await kucukKf('#kfPencere')).length === 0 && (await kucukYazi(m, '#kfPencere')).length === 0, JSON.stringify([await kucukKf('#kfPencere'), await kucukYazi(m, '#kfPencere')]));
    await shot(m, 'kasa_mobil_fis');
    for (const x of ['virman', 'ozet', 'ekstre']) {
      await git(m, 'kasa_fisleri.php?kasa=' + KID);
      await m.evaluate(k => document.querySelector('.kf-tb-grup [data-kf="' + k + '"]').click(), x);
      ok('mobil ' + x + ': pencere açılır, sayfa taşmaz', await pencere(m) && (await tasma(m)) <= 0);
      await shot(m, 'kasa_mobil_' + x);
    }
    await git(m, 'kasa_fisleri.php?kasa=' + KID);
    await m.evaluate(() => document.documentElement.setAttribute('data-theme', 'dark')); await bekle(200);
    await shot(m, 'kasa_mobil_koyu');
    await git(m, 'kasa_tanimlari.php');
    ok('mobil tanımlar: taşma yok, kasa kartları dikey, düğmeler ≥44px', (await tasma(m)) <= 0 && (await gorunurSay(m, '.ks-kk')) === 3 && (await kucukHedef(m, '.ks-tanim')).length === 0, JSON.stringify(await kucukHedef(m, '.ks-tanim')));
    await shot(m, 'mobil_tanimlar');
    await m.click('.ks-panel-ust [data-ks-modal="kart"]');
    await modalAcik(m, 'ksModalKart');
    await m.selectOption('#ksModalKart [name="tip"]', 'banka');
    const kv = await m.evaluate(() => { const b = document.querySelector('#ksModalKart .pm-body'), f = document.querySelector('#ksModalKart .pm-footer').getBoundingClientRect(); return { kayar: b.scrollHeight > b.clientHeight, footerIci: f.bottom <= innerHeight + 1, taşma: document.documentElement.scrollWidth - document.documentElement.clientWidth }; });
    ok('mobil kasa modalı (banka alanları açık): gövde kaydırılır, footer ekran içinde, taşma yok', kv.kayar && kv.footerIci && kv.taşma <= 0, JSON.stringify(kv));
    await shot(m, 'mobil_kart_modal');
    await m.context().close();

    // ───────────────────────────── 6. ŞEMA YOK / HİÇ KASA YOK
    console.log('\n=== 6. Şema yok / hiç kasa yok ===');
    const S6 = await ortam('sema'); sunucular.push(S6);
    const e1 = await sayfa(browser, S6, { width: 1366, height: 800 });
    await git(e1, 'kasa_fisleri.php');
    ok('şema yok: uyarı kartı + migrate.php#cari ve #kasa bağlantıları; sekme şeridi yok; taşma yok', await goster(e1, '[data-ks-sema]') && await goster(e1, 'a[href="migrate.php#cari"]') && await goster(e1, 'a[href="migrate.php#kasa"]') && !(await goster(e1, '.ks-sekmeler')) && (await tasma(e1)) <= 0);
    await shot(e1, 'sema_yok');
    await e1.context().close();
    const S7 = await ortam('bos'); sunucular.push(S7);
    const e2 = await sayfa(browser, S7, { width: 390, height: 844 }, { dokunmatik: true });
    await git(e2, 'kasa_fisleri.php');
    ok('hiç kasa yok (mobil): "İlk kasanızı ekleyin" boş durumu, tıklayınca tanımlarda yeni kasa modalı açılır', await goster(e2, '.ks-bos') && /İlk kasanızı ekleyin/.test(await metin(e2, '.ks-bos')) && (await tasma(e2)) <= 0);
    await shot(e2, 'kasa_yok_mobil');
    await e2.click('.ks-bos a.btn-primary');
    await e2.waitForLoadState('load');
    ok('yeni kasa modalı otomatik açıldı (?yeni=1), URL temizlendi', await modalAcik(e2, 'ksModalKart') && !/yeni=1/.test(e2.url()));
    await e2.fill('#ksModalKart [name="ad"]', 'İlk Kasa');
    const n7 = postSay(e2);
    await e2.click('#ksModalKart button[type="submit"]');
    await yenilenmeBekle(e2, n7);
    ok('ilk kasa kaydedildi (DB 1 kasa, KS-001, nakit TRY aktif)', S7.say().kasa === 1 && Object.values(S7.say().kasalar)[0].kod === 'KS-001');
    await e2.context().close();
    const S8 = await ortam('ornek'); sunucular.push(S8);
    const e3 = await sayfa(browser, S8, { width: 1366, height: 800 });
    await git(e3, 'kasa_fisleri.php?kasa=' + KID);
    ok('kasa var ama hareket yok: liste boş, başlıklar ve Ekle yerinde', /Kayıt bulunamadı/.test(await metin(e3, '#kfGovde')) && (await gorunurSay(e3, '#kfListe thead th')) === 22 && await e3.$eval('.kf-tb-grup [data-kf="ekle"]', e => !e.disabled));
    await shot(e3, 'pc_hareket_yok');
    await e3.context().close();
    const e4 = await sayfa(browser, S8, { width: 1366, height: 800 });
    await e4.route('**/*', r => r.continue());
    const yr = await e4.request.get(S8.url + '/kasa_fisleri.php?kasa=' + KID, { headers: {} });
    ok('GET sayfaları $_POST kabul etmez: kasa_kaydet GET → 405', (await e4.request.get(S8.url + '/kasa_kaydet.php')).status() === 405 && yr.status() === 200);
    await e4.context().close();

    // ───────────────────────────── 7. v528 DENETİM DÜZELTMELERİ
    console.log('\n=== 7. v528 denetim düzeltmeleri: sayfalama çubuğu · tutar önizlemesi (JS = PHP) · toast · anahtar ===');
    // 7a. JS ↔ PHP tutar eşitliği (assets/kasa.js `tutarCoz` kaynaktan çıkarılıp çalıştırılır; sunucu = kasa_tutar_coz)
    {
      const src = fs.readFileSync(path.join(ROOT, 'assets/kasa.js'), 'utf8');
      const a0 = src.indexOf('function tutarCoz(ham)'), b0 = src.indexOf('function kurusCoz');
      const tutarCoz = new Function(src.slice(a0, b0) + '; return tutarCoz;')();
      const girdiler = ['1.234', '12.345', '1.5', '1,5', '1.234,5', '1,234.56', '1.234.567', '0,005', '1 234,56', '-5', '1e3', '1.234,56', '100', '0,01', '1.00', '10.50', '1.000.000,00', '1,2,3', '12,345', '1.23', '123.456,789', ' 5 ', '٥', '1.2345',
        '1,500', '999,999', '0,500', '1.500', '1.500,00', '1500', '1,50', '100,000', '1,000,000', '-1,500', '', ' ', 'abc', '0', '0,00', '1.500 TL', '₺1.500,00', '2.50 tl', '1,15', '19,99', '4,35', '0,07', '0,015', '999.999.999.999,99', '1.000.000.000.000,00', '1.234,5.6', ',5', '5,', '.5', '1.5.5', '12,34,567', '1 500,25', '1 500,25', '7,000', '10,000'];
      const php = JSON.parse(execFileSync('php', [path.join(__dirname, 'kasa_ui_e2e_tutar.php'), path.join(TMP, 'tutar.sqlite'), JSON.stringify(girdiler)], { cwd: ROOT, timeout: 60000 }).toString());
      const farklar = girdiler.filter(g => { const j = tutarCoz(g), q = php[g]; return j.k !== q.k || j.belirsiz !== q.belirsiz || j.mesaj !== q.mesaj; }).map(g => JSON.stringify(g) + ' JS=' + JSON.stringify(tutarCoz(g)) + ' PHP=' + JSON.stringify(php[g]));
      ok('tutar çözümü: JS tutarCoz ile PHP kasa_tutar_coz ' + girdiler.length + ' girdide BİREBİR aynı (kuruş + belirsiz + mesaj)', farklar.length === 0, farklar.join('\n    → '));
      ok('belirsiz kalıp iki tarafta da "belirsiz": 1,500 · 12,345 · 100,000; "0,500" belirsiz değil (50 kuruş); "1,234.56" = 123456', tutarCoz('1,500').belirsiz && tutarCoz('12,345').belirsiz && tutarCoz('100,000').belirsiz && !tutarCoz('0,500').belirsiz && tutarCoz('0,500').k === 50 && tutarCoz('1,234.56').k === 123456 && php['1,500'].belirsiz && php['0,500'].k === 50);
    }
    // 7b. çok hareket: liste tek parça, son satır ayak çubuğunun altında kalmaz
    const S9 = await ortam('cok'); sunucular.push(S9);
    const K9 = Object.keys(S9.say().kasalar).find(i => S9.say().kasalar[i].ad === 'MERKEZ KASA');
    for (const vp of [{ width: 1366, height: 800 }, { width: 1024, height: 768 }]) {
      const pg = await sayfa(browser, S9, vp);
      await git(pg, 'kasa_fisleri.php?kasa=' + K9 + '&bas=2020-01-01');
      const o = await pg.evaluate(() => {
        const g = document.querySelector('.kf-table-wrap'), satir = [...g.querySelectorAll('tbody tr[data-id]')]; g.scrollTop = g.scrollHeight;
        const r = satir[satir.length - 1].getBoundingClientRect(), gr = g.getBoundingClientRect(), th = g.querySelector('thead th').getBoundingClientRect();
        return { satir: satir.length, son: r.bottom <= gr.bottom + 1 && r.top > gr.top, baslikSabit: Math.abs(th.top - gr.top) < 4, kayar: g.scrollHeight > g.clientHeight };
      });
      ok(vp.width + 'px, ' + o.satir + ' satır: liste içinde kayar, son satır görünür, başlık sabit', o.satir === 130 && o.son && o.baslikSabit && o.kayar, JSON.stringify(o));
      await pg.context().close();
    }
    // 7c. belirsiz tutar (PC ve mobil): "1,500" kaydedilmez
    const S10 = await ortam('fisler'); sunucular.push(S10);
    for (const [ad, vp, dok] of [['PC', { width: 1366, height: 800 }, false], ['mobil', { width: 390, height: 844 }, true]]) {
      const pt = await sayfa(browser, S10, vp, { dokunmatik: dok });
      await git(pt, 'kasa_fisleri.php?kasa=' + KID + '&yeni=1');
      await pencere(pt);
      await cariSec(pt, S10.say().cariler[0]);
      await pt.fill(F('tutar'), '1,500');
      const cr = S10.say().hareket;
      await pt.evaluate(() => document.querySelector('[data-kf-kaydet]').click());
      ok(ad + ': "1,500" belirsizdir, hata yazar, kayıt yok, pencere açık', await kisaBekle(pt, () => { const e = document.querySelector('.kf-form-hata'); return e && !e.hidden && /belirsiz/i.test(e.textContent); }) && S10.say().hareket === cr && await goster(pt, '#kfForm'), await metin(pt, '.kf-form-hata'));
      await pt.context().close();
    }
    // 7e. aktif/pasif anahtarı: istek sürerken devre dışı, hata dönerse eski hâline
    {
      const pk = await sayfa(browser, S10, { width: 1366, height: 800 });
      await git(pk, 'kasa_tanimlari.php?sekme=gider');
      await pk.route('**/kasa_kaydet.php', async r => { await bekle(900); await r.fulfill({ status: 422, contentType: 'application/json', body: JSON.stringify({ ok: false, hata: 'Deneme hatası', alanlar: {} }) }); });
      const sel = '#ksPanelGider .ks-tanim-satir:not(.ks-tanim-satir--duzen) input[role="switch"]';
      const once = await pk.$eval(sel, e => e.checked);
      await pk.click(sel);
      await bekle(250);
      const bekleyen = await pk.$eval(sel, e => ({ dis: e.disabled, chk: e.checked }));
      await kisaBekle(pk, s => { const e = document.querySelector(s); return e && !e.disabled; }, sel, 4000);
      const sonra = await pk.$eval(sel, e => ({ dis: e.disabled, chk: e.checked }));
      ok('anahtar (aktif/pasif): istek sürerken kutu disabled; sunucu hata dönünce kutu eski hâline (işaret geri alındı) ve yeniden etkin', bekleyen.dis === true && sonra.dis === false && sonra.chk === once && bekleyen.chk === !once, JSON.stringify({ once, bekleyen, sonra }));
      await pk.context().close();
    }
    ok('v528 bölümünde pageerror / console error / 5xx YOK', hatalar.length === 0, hatalar.join(' | '));
    ok('tüm oturum boyunca pageerror / console error / 5xx YOK', hatalar.length === 0, hatalar.join(' | '));
  } catch (e) {
    fail++; console.log('*** İSTİSNA: ' + (e && e.stack || e));
  } finally {
    kapaniyor = true; await temizle();
  }
  console.log('\n' + (n - fail) + ' geçti, ' + fail + ' kaldı (' + n + ' adım)');
  process.exit(fail ? 1 : 0);
})();
