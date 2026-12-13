// =========================================================
// scripts/invoice_ui_smoke.js — Invoice Hazırla (v647) GERÇEK tarayıcı testi (Playwright; canlı DB'ye dokunmaz).
//   node scripts/invoice_ui_smoke.js        → çıkış kodu 0 = hepsi geçti
// Köprü: scripts/_invoice_e2e_sunucu.js (gerçek invoice_hazirla.php / invoice_kaydet.php, dosya SQLite: invoice_ui_e2e_setup.php).
// E-fatura: scripts/_invoice_ornek_pdf.php ile SENTETİK PDF (anonim fikstür) üretilir.
// Kapsam: liste · yeni fatura + Oto Hesap + Kaydet (gerçek uç) · yeniden aç (applyState) · BÜYÜK HARF istisnası · yazdırma
// (yalnız #invoicePage görünür, tek A4 sayfa PDF, contenteditable geri gelir) · e-faturadan oluştur (yükle → önizle → doldur → kaydet;
// geçici dosya silinir) · Çoğalt · kalıcı silme onayı (Vazgeç = silmez, Tamam = siler) · mobil 390px (sayfa yatay taşmaz) · konsol hatası yok.
// =========================================================
'use strict';
const { chromium } = require('playwright');
const { execFileSync } = require('child_process');
const fs = require('fs'), path = require('path'), os = require('os');
const { baslat } = require('./_invoice_e2e_sunucu');

let gecti = 0, kaldi = 0;
function ok(ad, kosul, ek) { if (kosul) { gecti++; console.log('PASS ' + ad); } else { kaldi++; console.log('FAIL ' + ad + (ek !== undefined ? '  → ' + (typeof ek === 'string' ? ek : JSON.stringify(ek)) : '')); } }
const TMP = fs.mkdtempSync(path.join(os.tmpdir(), 'inv_ui_'));
const DB = path.join(TMP, 'inv.sqlite');
const PDF = path.join(TMP, 'ornek_efatura.pdf');
const php = (...a) => execFileSync('php', a, { cwd: path.resolve(__dirname, '..') }).toString();
const say = () => JSON.parse(php(path.join(__dirname, 'invoice_ui_e2e_setup.php'), DB, 'say'));

(async () => {
  php(path.join(__dirname, 'invoice_ui_e2e_setup.php'), DB, 'sablon');
  php(path.join(__dirname, '_invoice_ornek_pdf.php'), PDF);
  const sv = await baslat({ db: DB });
  const browser = await chromium.launch();
  const hatalar = [];
  const yeniSayfa = async (ctxOpt) => {
    const ctx = await browser.newContext(ctxOpt || { viewport: { width: 1366, height: 900 } });
    const p = await ctx.newPage();
    p.on('pageerror', e => hatalar.push('pageerror: ' + e.message));
    p.on('console', m => { if (m.type() === 'error' && !/favicon|manifest|sw\.js|404/i.test(m.text())) hatalar.push('console: ' + m.text()); });
    return p;
  };
  const alan = (p, k) => p.$eval('[data-field="' + k + '"]', e => e.innerText.trim());
  try {
    // ── 1. Liste ─────────────────────────────────────────
    console.log('=== 1. Liste ===');
    let p = await yeniSayfa();
    await p.goto(sv.url + '/invoice_hazirla.php');
    ok('liste açılır, kayıtlı fatura görünür', (await p.textContent('#invListe')).includes('IHR2026000000099'));
    ok('E-Faturadan Oluştur dosya girişi var', await p.$('[data-inv-ef-dosya]') !== null);

    // ── 2. Yeni fatura + Oto Hesap + Kaydet ──────────────
    console.log('\n=== 2. Yeni fatura + Kaydet ===');
    await p.goto(sv.url + '/invoice_hazirla.php?yeni=1');
    await p.waitForSelector('#invoicePage');
    ok('yeni: fatura no boş, tarih bugün dolu', (await alan(p, 'invoiceNumber')) === '' && /^\d{2}\.\d{2}\.\d{4}$/.test(await alan(p, 'invoiceDate')));
    await p.click('[data-field="invoiceNumber"]'); await p.keyboard.type('IHR2026000000500');
    await p.click('[data-field="containerNo"]'); await p.keyboard.press('Control+A'); await p.keyboard.type('TEST1234567');
    ok('CONTAINER NO etiketi varsayılan + düzenlenebilir (contenteditable)', (await alan(p, 'containerLabel')) === 'CONTAINER NO'
      && (await p.$eval('[data-field="containerLabel"]', e => e.getAttribute('contenteditable'))) === 'true');
    await p.click('[data-field="containerLabel"]'); await p.keyboard.press('Control+A'); await p.keyboard.type('PLAKA NO');
    // Oto Hesap: net 10.000 KG × $0,50 → $5.000,00
    const r0 = '#goodsBody .goods-row:first-child ';
    await p.click(r0 + '.col-net'); await p.keyboard.press('Control+A'); await p.keyboard.type('10.000 KG');
    await p.click(r0 + '.col-price'); await p.keyboard.press('Control+A'); await p.keyboard.type('$0,50');
    await p.click('[data-field="buyerEmail"]');
    await p.waitForTimeout(150);
    const satirTop = (await p.textContent(r0 + '.col-total')).trim();
    ok('Oto Hesap: satır tutarı $5.000,00', satirTop === '$5.000,00', satirTop);
    ok('Oto Hesap: genel toplam satırların toplamı', (await alan(p, 'grandTotal')).length > 0);
    // Büyük harf istisnası: fatura alanında küçük harf korunur (e-posta)
    await p.click('[data-field="buyerEmail"]'); await p.keyboard.press('Control+A'); await p.keyboard.type('alici@example.com');
    ok('BÜYÜK HARF istisnası: #invoicePage içinde yazılan küçük harf korunur', (await alan(p, 'buyerEmail')) === 'alici@example.com', await alan(p, 'buyerEmail'));
    await p.fill('#invPartiNo', '61-75');
    // Satır ekle
    const satir0 = await p.$$eval('#goodsBody .goods-row', r => r.length);
    await p.click('#btnSatirEkle');
    ok('+ Satır Ekle: satır sayısı +1', (await p.$$eval('#goodsBody .goods-row', r => r.length)) === satir0 + 1);
    await p.click('#goodsBody .goods-row:last-child .row-delete-btn');
    ok('satır sil (×): satır sayısı geri döner', (await p.$$eval('#goodsBody .goods-row', r => r.length)) === satir0);
    const once = say().adet;
    await p.click('#btnKaydet');
    await p.waitForFunction(() => /[?&]id=\d+/.test(location.search), null, { timeout: 8000 });
    const s1 = say();
    ok('Kaydet: gerçek uçla yeni kayıt (+1) ve URL ?id=', s1.adet === once + 1 && s1.son.invoice_number === 'IHR2026000000500', s1.son);
    ok('özet kolonları: konteyner + parti + alıcı büyük harf', s1.son.container_no === 'TEST1234567' && s1.son.parti_no === '61-75' && s1.son.buyer_name === (s1.son.buyer_name || '').toLocaleUpperCase('tr-TR'));
    ok('payload: containerLabel kaydedilir', JSON.parse(s1.son.payload_json).fields.containerLabel === 'PLAKA NO');
    ok('payload: e-posta küçük harf korunmuş (A4 alan istisnası)', JSON.parse(s1.son.payload_json).fields.buyerEmail === 'alici@example.com');
    const yeniId = +new URL(p.url()).searchParams.get('id');

    // ── 3. Yeniden aç (applyState) ───────────────────────
    console.log('\n=== 3. Yeniden aç ===');
    await p.goto(sv.url + '/invoice_hazirla.php?id=' + yeniId);
    await p.waitForSelector('#invoicePage');
    ok('kayıtlı fatura yüklenir (no, konteyner, satır tutarı)', (await alan(p, 'invoiceNumber')) === 'IHR2026000000500' && (await alan(p, 'containerNo')) === 'TEST1234567'
      && (await p.textContent(r0 + '.col-total')).trim() === '$5.000,00');
    ok('etiket düzenlemesi kayıttan geri gelir (PLAKA NO), değer korunur', (await alan(p, 'containerLabel')) === 'PLAKA NO');
    ok('Kaydet düğmesi "Güncelle"', (await p.textContent('#btnKaydet')).includes('Güncelle'));
    ok('Parti No geri gelir', (await p.inputValue('#invPartiNo')) === '61-75');

    // ── 4. Yazdırma ──────────────────────────────────────
    console.log('\n=== 4. Yazdırma (A4, yalnız fatura) ===');
    await p.emulateMedia({ media: 'print' });
    const gorunen = await p.evaluate(() => {
      const g = el => { if (!el) return null; const r = el.getBoundingClientRect(), cs = getComputedStyle(el); return cs.display !== 'none' && cs.visibility !== 'hidden' && r.width > 0 && r.height > 0; };
      return { fatura: g(document.getElementById('invoicePage')), arac: g(document.querySelector('.inv-arac')), sidebar: g(document.querySelector('.desktop-sidebar')),
        bilgi: g(document.querySelector('.inv-bilgi')), satirSil: [...document.querySelectorAll('.row-delete-btn')].some(g),
        genislik: Math.round(document.getElementById('invoicePage').getBoundingClientRect().width) };
    });
    ok('print: #invoicePage görünür; araç çubuğu, sidebar, bilgi çubuğu, satır sil düğmeleri gizli',
      gorunen.fatura && !gorunen.arac && !gorunen.sidebar && !gorunen.bilgi && !gorunen.satirSil, gorunen);
    ok('print: fatura genişliği ≈ 210mm (794px)', Math.abs(gorunen.genislik - 794) <= 4, gorunen.genislik);
    const pdf = await p.pdf({ preferCSSPageSize: true, printBackground: true });
    const sayfaSay = (pdf.toString('latin1').match(/\/Type\s*\/Page[^s]/g) || []).length;
    ok('print: PDF TEK sayfa', sayfaSay === 1, sayfaSay);
    const mb = (pdf.toString('latin1').match(/\/MediaBox\s*\[\s*0\s+0\s+([\d.]+)\s+([\d.]+)\s*\]/) || []).slice(1).map(Number);
    ok('print: sayfa boyutu A4 (595×842 pt)', mb.length === 2 && Math.abs(mb[0] - 595.3) < 2 && Math.abs(mb[1] - 841.9) < 2, mb);
    await p.emulateMedia({ media: 'screen' });
    // beforeprint/afterprint: contenteditable kaldırılır ve geri gelir
    const yaz = await p.evaluate(() => {
      window.dispatchEvent(new Event('beforeprint'));
      const sirada = document.querySelectorAll('#invoicePage [contenteditable="true"]').length;
      window.dispatchEvent(new Event('afterprint'));
      return { sirada, sonra: document.querySelectorAll('#invoicePage [contenteditable="true"]').length };
    });
    ok('beforeprint: düzenlenebilirlik kalkar · afterprint: geri gelir', yaz.sirada === 0 && yaz.sonra > 10, yaz);

    // ── 5. E-faturadan oluştur (listeden) ───────────────
    console.log('\n=== 5. E-faturadan oluştur ===');
    await p.goto(sv.url + '/invoice_hazirla.php');
    await p.setInputFiles('[data-inv-ef-dosya]', PDF);
    await p.waitForSelector('#invEfModal:not([hidden]) .inv-onizle', { timeout: 8000 });
    const onz = await p.textContent('#invEfGovde');
    ok('önizleme: fatura no + parti + kalem', onz.includes('IHR2026000000001') && onz.includes('61-75') && onz.includes('FRESH POMEGRANATE'), onz.slice(0, 300));
    ok('önizleme: aynı alıcının kayıtlı faturası şablon olarak bulundu', onz.includes('IHR2026000000099'), onz.slice(0, 400));
    ok('yüklenen geçici dosya sunucuda silindi (diske kaydedilmez)', sv.yuklenen.length >= 1 && sv.yuklenen.every(f => !fs.existsSync(f)), sv.yuklenen);
    await p.click('#invEfAlt >> text=Yeni fatura olarak doldur');
    await p.waitForURL(/yeni=1/, { timeout: 8000 });
    await p.waitForSelector('#invBantlar :text("E-faturadan dolduruldu")', { timeout: 8000 });
    ok('editör: e-faturadan dolduruldu (no, parti, net, tutar)', (await alan(p, 'invoiceNumber')) === 'IHR2026000000001' && (await p.inputValue('#invPartiNo')) === '61-75'
      && (await p.textContent(r0 + '.col-net')).trim() === '22.500 KG' && (await p.textContent(r0 + '.col-total')).trim() === '$9.900,00');
    ok('editör: alıcı e-postası/adresi kayıtlı şablondan, konteyner boş', (await alan(p, 'buyerEmail')) === 'alici@example.com' && (await alan(p, 'containerNo')) === '');
    await p.click('[data-field="containerNo"]'); await p.keyboard.type('EFAT0000001');
    const once5 = say().adet;
    await p.click('#btnKaydet');
    await p.waitForFunction(() => /[?&]id=\d+/.test(location.search), null, { timeout: 8000 });
    const s5 = say();
    ok('e-faturadan doldurulan fatura kaydedildi', s5.adet === once5 + 1 && s5.son.invoice_number === 'IHR2026000000001' && s5.son.parti_no === '61-75', s5.son);
    ok('audit: create + efatura_oku', s5.audit.includes('efatura_oku') && s5.audit.filter(a => a === 'create').length >= 2, s5.audit);
    const efId = +new URL(p.url()).searchParams.get('id');

    // ── 6. Çoğalt ───────────────────────────────────────
    console.log('\n=== 6. Çoğalt ===');
    await p.goto(sv.url + '/invoice_hazirla.php?kopya=' + efId);
    await p.waitForSelector('#invoicePage');
    ok('çoğalt: no boş, alıcı/satırlar korunur', (await alan(p, 'invoiceNumber')) === '' && (await p.textContent(r0 + '.col-desc')).trim() === 'FRESH POMEGRANATE');

    // ── 7. Kalıcı silme onayı ───────────────────────────
    console.log('\n=== 7. Silme onayı ===');
    await p.goto(sv.url + '/invoice_hazirla.php');
    let mesaj = '';
    p.once('dialog', d => { mesaj = d.message(); d.dismiss(); });
    await p.click('[data-inv-sil="' + yeniId + '"]');
    await p.waitForTimeout(400);
    ok('Vazgeç: silmez + onay metni "KALICI"', mesaj.includes('KALICI') && mesaj.includes('IHR2026000000500') && say().adet === s5.adet, mesaj);
    p.once('dialog', d => d.accept());
    await p.click('[data-inv-sil="' + yeniId + '"]');
    await p.waitForFunction(id => !document.querySelector('[data-inv-satir="' + id + '"]'), yeniId, { timeout: 8000 });
    ok('Tamam: kalıcı silinir, satır listeden kalkar', say().adet === s5.adet - 1);
    await p.context().close();

    // ── 8. Mobil ────────────────────────────────────────
    console.log('\n=== 8. Mobil (390px) ===');
    const m = await yeniSayfa({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });
    for (const u of ['/invoice_hazirla.php', '/invoice_hazirla.php?id=' + efId]) {
      await m.goto(sv.url + u);
      await m.waitForTimeout(250);
      const t = await m.evaluate(() => ({ sw: document.documentElement.scrollWidth, iw: window.innerWidth }));
      ok('mobil ' + u + ': sayfa yatay taşmaz (fatura kendi kabında kayar)', t.sw <= t.iw + 1, t);
    }
    const sahne = await m.evaluate(() => { const s = document.querySelector('.inv-sahne'); return { kayar: s.scrollWidth > s.clientWidth, ox: getComputedStyle(s).overflowX }; });
    ok('mobil: A4 sahnesi yatay kaydırılabilir', sahne.kayar && sahne.ox === 'auto', sahne);
    ok('mobil: giriş alanı ≥16px (iOS zoom yok)', parseFloat(await m.$eval('#invPartiNo', e => getComputedStyle(e).fontSize)) >= 16);
    await m.context().close();

    ok('konsol / sayfa hatası yok', hatalar.length === 0, hatalar);
    ok('PHP hatası yok (köprü)', sv.istekler.every(r => !r.hata && r.kod < 500), sv.istekler.filter(r => r.hata || r.kod >= 500));
  } catch (e) {
    kaldi++; console.log('FAIL beklenmeyen hata: ' + (e && e.stack || e));
  } finally {
    await browser.close();
    await sv.kapat();
    fs.rmSync(TMP, { recursive: true, force: true });
  }
  console.log('\n' + gecti + ' geçti, ' + kaldi + ' kaldı');
  process.exit(kaldi > 0 ? 1 : 0);
})();
