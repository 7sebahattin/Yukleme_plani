// scripts/beyan_kalem_js_smoke.js — KALEMLİ BEYAN ("＋ Ürün ekle") tarayıcı testi (v644)
// Gerçek beyan_create.php / beyan_edit.php / beyan_parse.php'yi php -S ile (dosya SQLite, kalem tablosu YALNIZ test DB'sinde
// kurulu) çalıştırır; masaüstü + mobil: ekle/kaldır, toplam şeridi, Metni Ayrıştır → 3 kalem OTOMATİK, kaydet, taşma yok.
//   node scripts/beyan_kalem_js_smoke.js        (Playwright yoksa ATLAR)
'use strict';
const { spawn, execFileSync } = require('child_process');
const path = require('path');
const os = require('os');
let pw;
try { pw = require(process.env.PW_PATH || 'playwright'); }
catch (_) { try { pw = require('/opt/node22/lib/node_modules/playwright'); } catch (e) { console.log('Playwright yok — atlandı'); process.exit(0); } }

const ROOT = path.resolve(__dirname, '..');
const DB = path.join(os.tmpdir(), 'beyan_kalem_e2e_' + process.pid + '.sqlite');
const PORT = 8890 + (process.pid % 100);
const URL = 'http://127.0.0.1:' + PORT;
const env = Object.assign({}, process.env, { E2E_DB: DB });
let hata = 0, sayi = 0;
const ok = (ad, kosul, ipucu) => { sayi++; if (!kosul) hata++; console.log((kosul ? 'OK   ' : 'HATA ') + ad + (kosul || !ipucu ? '' : '  → ' + ipucu)); };
const kur = () => execFileSync('php', [path.join(__dirname, 'beyan_kalem_e2e_server.php'), '--kur'], { env, cwd: ROOT });
const sql = (q) => JSON.parse(execFileSync('php', ['-r',
    '$p=new PDO("sqlite:' + DB + '");$p->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);' +
    '$s=$p->query($argv[1]);echo json_encode($s?$s->fetchAll(PDO::FETCH_ASSOC):[]);', q], { env }).toString());

const MESAJ = 'Yeni beyan\nLTD PROGRESI\nGÜRCİSTAN/KARAYOLU\n\n61-285 parti\n\n4 PALET  NAR HİCAZ\nBÜRÜT      : 3.716\nNET           : 3.328\nTAHTA      : 576 KASA\n\n' +
    '2 PALET  NAR HİCAZ\nBÜRÜT      : 1.866\nNET           : 1.730\nPLASTİK     : 288 KASA\n\n' +
    '20 PALET  KAPYA BİBER\nBÜRÜT      : 11.630\nNET           : 9.960\nPLASTİK     : 1.936 KASA\n                                   ALICI: LTD PROGRESI\nİLGİLİ: ANIL BEY\nÇıkış : RENOVA\n';

(async () => {
    kur();
    const srv = spawn('php', ['-S', '127.0.0.1:' + PORT, '-t', ROOT, path.join(__dirname, 'beyan_kalem_e2e_server.php')], { env, cwd: ROOT, stdio: 'ignore' });
    await new Promise(r => setTimeout(r, 700));
    const browser = await pw.chromium.launch(process.env.PW_CHROMIUM ? { executablePath: process.env.PW_CHROMIUM } : (require('fs').existsSync('/opt/pw-browsers/chromium') ? { executablePath: '/opt/pw-browsers/chromium' } : {}));
    try {
        for (const mobil of [false, true]) {
            const et = mobil ? '[mobil]' : '[masaüstü]';
            kur();
            const ctx = await browser.newContext({ viewport: mobil ? { width: 390, height: 844 } : { width: 1280, height: 900 }, hasTouch: mobil, isMobile: mobil });
            const page = await ctx.newPage();
            const errs = [];
            page.on('pageerror', e => errs.push(e.message));
            const toplam = () => page.evaluate(() => { const o = {}; document.querySelectorAll('[data-bk2-t]').forEach(e => { o[e.dataset.bk2T] = e.textContent.trim(); }); return o; });
            const blok = () => page.locator('[data-bk2-liste] [data-bk2-blok]').count();
            const tasma = () => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);

            await page.goto(URL + '/beyan_create.php');
            ok(et + ' 1 "＋ Ürün ekle" düğmesi görünür, başta ek blok yok, toplam şeridi gizli',
                await page.locator('[data-bk2-ekle]').isVisible() && (await blok()) === 0 && !(await page.locator('[data-bk2-toplam]').isVisible()));

            // ── Elle: iki blok ekle, değer yaz, toplam şeridi canlı ──
            await page.locator('[name=party_no]').fill('E-1');
            await page.locator('[name=product_name]').fill('NAR');
            await page.locator('[name=pallet_count]').fill('4');
            await page.locator('[name=gross_kg]').fill('1000');
            await page.locator('[name=net_kg]').fill('900');
            await page.click('[data-bk2-ekle]');
            await page.click('[data-bk2-ekle]');
            ok(et + ' 2 iki kez Ekle → iki ek blok + toplam şeridi görünür', (await blok()) === 2 && await page.locator('[data-bk2-toplam]').isVisible());
            ok(et + ' 3 ek blok alanları items[1]/items[2] adlarını taşır',
                (await page.locator('[name="items[1][product_name]"]').count()) === 1 && (await page.locator('[name="items[2][net_kg]"]').count()) === 1);
            await page.locator('[name="items[1][product_name]"]').fill('LİMON');
            await page.locator('[name="items[1][pallet_count]"]').fill('2');
            await page.locator('[name="items[1][gross_kg]"]').fill('500');
            await page.locator('[name="items[1][net_kg]"]').fill('450');
            await page.locator('[name="items[2][product_name]"]').fill('KİRAZ');
            await page.locator('[name="items[2][pallet_count]"]').fill('3');
            await page.locator('[name="items[2][net_kg]"]').fill('100');
            await page.locator('[name="items[2][gross_kg]"]').fill('120');
            let t = await toplam();
            ok(et + ' 4 toplam şeridi: palet 9 / brüt 1.620 / net 1.450 (canlı)', t.pallet_count === '9' && t.gross_kg === '1.620' && t.net_kg === '1.450', JSON.stringify(t));
            ok(et + ' 5 blok başlıkları "2. Ürün" / "3. Ürün" ve ilk blok başlığı görünür',
                (await page.locator('[data-bk2-blok] .bk2-baslik').allInnerTexts()).filter(x => /^[23]\. Ürün/.test(x.trim())).length === 2
                && await page.locator('[data-bk2-ilk]').isVisible());
            // Kaldır
            await page.locator('[data-bk2-liste] [data-bk2-blok]').nth(1).locator('[data-bk2-kaldir]').click();
            t = await toplam();
            ok(et + ' 6 bir blok kaldırılınca toplam güncellenir (palet 6 / net 1.350)', (await blok()) === 1 && t.pallet_count === '6' && t.net_kg === '1.350', JSON.stringify(t));
            await page.click('[data-bk2-ekle]');
            ok(et + ' 7 kaldırıp yeniden eklemek benzersiz alan adı verir (çakışma yok)',
                (await page.locator('[data-bk2-liste] [data-bk2-blok]').evaluateAll(b => new Set(b.map(x => x.querySelector('input').name)).size)) === 2);
            ok(et + ' 8 yatay taşma yok', (await tasma()) <= 1, String(await tasma()));
            if (mobil) {
                const kucuk = await page.locator('[data-bk2-liste] input:visible').evaluateAll(a => a.filter(i => parseFloat(getComputedStyle(i).fontSize) < 16).length);
                ok(et + ' 9 ek blok girdileri 16px (iOS yakınlaştırma yok)', kucuk === 0, String(kucuk));
            }
            ok(et + ' 10 tarayıcı hatası yok', errs.length === 0, errs.join('; '));

            // ── Kaydet (elle girilen 3 ürün; son blok boş → atılır) ──
            await page.locator('[name=sender_company_name]').fill('TEST FİRMA');
            await Promise.all([page.waitForURL(/beyan_view\.php/), page.click('button[type=submit]:has-text("Kaydet")')]);
            const b1 = sql("SELECT id,product_name,pallet_count,net_kg FROM customs_declarations WHERE party_no='E-1'")[0] || {};
            const k1 = b1.id ? sql('SELECT product_name,pallet_count,net_kg FROM customs_declaration_items WHERE declaration_id=' + b1.id + ' ORDER BY sira') : [];
            ok(et + ' 11 kayıt: 2 kalem (boş blok atıldı), ana satır toplam (palet 6 / net 1350, ürün "NAR + LİMON")',
                k1.length === 2 && Number(b1.pallet_count) === 6 && Number(b1.net_kg) === 1350 && b1.product_name === 'NAR + LİMON', JSON.stringify([b1, k1]));

            // ── Düzenleme: 2 kalem → 1. blok = kalem#1, ek blok sunucuda çizili ──
            await page.goto(URL + '/beyan_edit.php?id=' + b1.id);
            const e1 = await page.evaluate(() => ({ ad: document.querySelector('[name=product_name]').value, palet: document.querySelector('[name=pallet_count]').value,
                bloklar: document.querySelectorAll('[data-bk2-liste] [data-bk2-blok]').length, ek: (document.querySelector('[name="items[1][product_name]"]') || {}).value }));
            ok(et + ' 12 düzenle: 1. blok = kalem#1 (NAR/4), 1 ek blok (LİMON)', e1.ad === 'NAR' && e1.palet === '4' && e1.bloklar === 1 && e1.ek === 'LİMON', JSON.stringify(e1));
            await page.locator('[data-bk2-kaldir]').first().click();
            await Promise.all([page.waitForURL(/beyan_view\.php/), page.click('button[type=submit]:has-text("Güncelle")')]);
            ok(et + ' 13 ek blok kaldırılıp kaydedilince tek ürün: kalem satırı yok, ana satır = 1. ürün',
                sql('SELECT COUNT(*) n FROM customs_declaration_items WHERE declaration_id=' + b1.id)[0].n == 0
                && JSON.stringify(sql('SELECT product_name,pallet_count FROM customs_declarations WHERE id=' + b1.id)[0]) === JSON.stringify({ product_name: 'NAR', pallet_count: 4 }));

            // ── Metni Ayrıştır: örnek mesaj → 3 kalem OTOMATİK ──
            await page.goto(URL + '/beyan_create.php');
            const sekme = page.locator('[data-beyan-tab=kaynak]');
            if (await sekme.count()) await sekme.click();
            await page.locator('#bf_raw_text').fill(MESAJ);
            await page.locator('[data-beyan-parse-btn]').click();
            await page.waitForFunction(() => document.querySelectorAll('[data-bk2-liste] [data-bk2-blok]').length === 2, null, { timeout: 8000 }).catch(() => {});
            ok(et + ' 14 ayrıştırma: 2 ek blok otomatik eklendi (toplam 3 ürün)', (await blok()) === 2);
            t = await toplam();
            ok(et + ' 15 toplam şeridi: palet 26 / kasa 2.800 / brüt 17.212 / net 15.018', t.pallet_count === '26' && t.crate_count === '2.800' && t.gross_kg === '17.212' && t.net_kg === '15.018', JSON.stringify(t));
            const ana = await page.evaluate(() => ({ ad: document.querySelector('[name=product_name]').value, palet: document.querySelector('[name=pallet_count]').value,
                ek2: (document.querySelector('[name="items[2][product_name]"]') || {}).value, ek2c: (document.querySelector('[name="items[2][crate_count]"]') || {}).value }));
            ok(et + ' 16 1. ürün = NAR/4 palet; 3. ürün = KAPYA BİBER / 1936 kasa', ana.ad === 'NAR' && ana.palet === '4' && ana.ek2 === 'KAPYA BİBER' && /1\.?936/.test(ana.ek2c), JSON.stringify(ana));
            ok(et + ' 17 çakışma karşılaştırma paneli açık kalmadı', (await page.locator('#beyanParseCompare').count()) === 0);
            ok(et + ' 18 yatay taşma yok (ayrıştırma sonrası)', (await tasma()) <= 1, String(await tasma()));
            // Kaydet → 3 kalem DB'de
            const sg = page.locator('[name=sender_company_name]');
            if (!(await sg.inputValue())) await sg.fill('TEST FİRMA');
            await Promise.all([page.waitForURL(/beyan_view\.php/, { timeout: 8000 }), page.click('button[type=submit]:has-text("Kaydet")')]).catch(() => {});
            const b3 = sql("SELECT id,pallet_count,crate_count,gross_kg,net_kg,product_name FROM customs_declarations WHERE party_no='61-285'")[0] || {};
            const k3 = b3.id ? sql('SELECT product_name,hks_urun_id FROM customs_declaration_items WHERE declaration_id=' + b3.id + ' ORDER BY sira') : [];
            ok(et + ' 19 kayıt: 3 kalem + ana satır toplam (26 / 2800 / 17212 / 15018)',
                k3.length === 3 && Number(b3.pallet_count) === 26 && Number(b3.crate_count) === 2800 && Number(b3.gross_kg) === 17212 && Number(b3.net_kg) === 15018,
                JSON.stringify([b3, k3]));
            ok(et + ' 20 HKS ürünleri çözüldü (kalem#3 KAPYA BİBER → 32)', k3.length === 3 && k3[2].hks_urun_id === '32', JSON.stringify(k3));
            ok(et + ' 21 tarayıcı hatası yok (tüm akış)', errs.length === 0, errs.join('; '));

            // ── Tek ürünlü mesaj: ek blok EKLENMEZ ──
            await page.goto(URL + '/beyan_create.php');
            if (await page.locator('[data-beyan-tab=kaynak]').count()) await page.locator('[data-beyan-tab=kaynak]').click();
            await page.locator('#bf_raw_text').fill('Yeni beyan\nLTD ORNEK\nKARAYOLU\n10-5 parti\n26 PALET KABAK\nBRÜT: 24.200\nNET: 22.400\nPLASTİK KASA: 2.662\n');
            await page.locator('[data-beyan-parse-btn]').click();
            await page.waitForTimeout(1200);
            ok(et + ' 22 tek ürünlü mesaj: ek blok eklenmez, ana alanlar dolar',
                (await blok()) === 0 && (await page.locator('[name=pallet_count]').inputValue()) === '26');
            await ctx.close();
        }
    } finally {
        await browser.close();
        srv.kill();
        try { require('fs').unlinkSync(DB); } catch (_) {}
    }
    console.log(`\n${sayi} kontrol, ${hata} hata`);
    process.exit(hata ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
