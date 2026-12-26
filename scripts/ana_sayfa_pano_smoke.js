'use strict';
// v746 masaüstü ana sayfa panosu: kaydırma yok, eşit ikon, taşma yok, favori ekle/kaldır, telefon ızgarası aynen. Sunucu yok (uç route ile taklit).
const fs = require('fs'), os = require('os'), path = require('path'), { execFileSync } = require('child_process');
let pw; for (const a of [process.env.PW_PATH, 'playwright', 'playwright-core']) { if (!a) continue; try { pw = require(a); break; } catch (_) {} }
if (!pw) { console.log('Playwright yok — ATLANDI'); process.exit(process.env.TEST_ATLAMA_HATA ? 1 : 0); }
const cikti = process.env.ANA_SAYFA_QA_OUT || fs.mkdtempSync(path.join(os.tmpdir(), 'anasayfa-'));
const dosya = path.join(cikti, 'index.html');
execFileSync(process.env.PHP_BINARY || 'php', [path.join(__dirname, 'ana_sayfa_pano_smoke.php'), '--render', dosya]);
let hata = 0, say = 0;
const t = (ad, k, ek) => { say++; if (!k) { hata++; console.log('  ✗ ' + ad, ek === undefined ? '' : JSON.stringify(ek)); } };
(async () => {
    const b = await pw.chromium.launch();
    await Promise.all(['light', 'dark'].map(async tema => { for (const [w, h] of [[900, 700], [1024, 700], [1280, 600], [1366, 650], [1536, 740], [1920, 950], [2560, 1300]]) {
        const p = await b.newPage({ viewport: { width: w, height: h }, colorScheme: tema }), js = [];
        p.on('pageerror', e => js.push(e.message));
        await p.goto('file://' + dosya); await p.waitForTimeout(150);
        const o = await p.evaluate(() => {
            const g = [...document.querySelectorAll('.as-liste .as-oge')], d = document.documentElement, pn = document.getElementById('asPano');
            return { n: g.length, dikey: d.scrollHeight - innerHeight, yatay: d.scrollWidth - innerWidth, ic: pn.scrollHeight - pn.clientHeight,
                ikon: [...new Set(g.map(e => e.querySelector('.as-ikon').offsetWidth + 'x' + e.querySelector('.as-ikon').offsetHeight))],
                tasan: g.filter(e => e.scrollHeight > e.clientHeight + 1 || e.scrollWidth > e.clientWidth + 1).map(e => e.textContent),
                kesik: [...document.querySelectorAll('.as-liste')].filter(e => e.scrollHeight > e.clientHeight + 1).length,
                fav: document.querySelectorAll('.as-fav-bos').length, izgara: getComputedStyle(document.querySelector('.home-grid')).display, sutun: document.querySelectorAll('.as-sutun').length };
        });
        const ad = `${w}x${h} ${tema}`;
        t(ad + ' kaydırma yok', o.dikey <= 0 && o.yatay <= 0 && o.ic <= 0, o);
        t(ad + ' tek ikon boyu', o.ikon.length === 1 && parseInt(o.ikon[0]) >= 20, o.ikon);
        t(ad + ' taşan/kesik yazı yok', !o.tasan.length && !o.kesik, o.tasan);
        t(ad + ' 6 boş favori yuvası, eski ızgara gizli', o.fav === 6 && o.izgara === 'none', o);
        t(ad + ' JS hatası yok', !js.length, js);
        await p.screenshot({ path: path.join(cikti, `ana_${w}_${tema}.png`) }); await p.close();
    } }));
    // Favori akışı
    const p = await b.newPage({ viewport: { width: 1536, height: 740 }, deviceScaleFactor: 2 });
    p.setDefaultTimeout(5000);
    await p.addInitScript(() => {
        let f = ['', '', '', '', '', ''];
        window.fetch = (u, o) => { const y = +o.body.get('yuva'), h = o.body.get('href'); window.__son = [u, y, h]; f = f.map(x => x === h ? '' : x); f[y] = h;
            return Promise.resolve({ json: () => Promise.resolve({ ok: true, favori: f }) }); };
        navigator.sendBeacon = (u, g) => { (window.__say = window.__say || []).push([u, g.get('href')]); return true; };
    });
    await p.goto('file://' + dosya);
    const ekle = async (i, ara) => { await p.locator('.as-fav').nth(i).locator('button').first().click(); await p.fill('#asAra', ara); await p.locator('#asSonuc button').first().click(); await p.waitForTimeout(60); };
    await p.locator('.as-fav-bos').first().click(); t('seçici açılır', await p.locator('#asSecici').isVisible());
    await p.screenshot({ path: path.join(cikti, 'secici.png') });
    await p.keyboard.press('Escape'); t('Esc kapatır', await p.locator('#asSecici').isHidden());
    await ekle(0, 'beyanlar'); await ekle(1, 'hal bil'); await ekle(2, 'palet fiş'); await ekle(3, 'mail');
    t('favori kartları çizildi', await p.locator('.as-fav > .as-oge').count() === 4 && await p.locator('.as-fav').first().locator('a').getAttribute('href') === 'beyanlar.php');
    t('yerleşim bozulmadı', await p.evaluate(() => document.documentElement.scrollHeight <= innerHeight));
    await p.mouse.move(5, 5); await p.screenshot({ path: path.join(cikti, 'favorili.png') });
    await p.locator('.as-fav').nth(3).hover(); await p.locator('.as-fav').nth(3).locator('button').first().click(); await p.waitForTimeout(60);
    t('favori kaldırılır', await p.locator('.as-fav > .as-oge').count() === 3);
    await p.evaluate(() => { document.addEventListener('click', e => e.preventDefault()); });
    await p.locator('.as-liste a[href="mail.php"]').click();
    t('tıklama sayılır', await p.evaluate(() => (window.__say || []).some(x => x[0] === 'ana_sayfa_tercih.php' && x[1] === 'mail.php')));
    // v748: başlık + favori sürükleme (gerçek fare / dokunma)
    await p.evaluate(() => { window.__ist = []; window.__bozuk = false; window.fetch = (u, o) => { window.__ist.push(Object.fromEntries(o.body)); return Promise.resolve({ json: () => Promise.resolve(window.__bozuk ? { ok: false, hata: 'DENEME HATASI' } : { ok: true }) }); }; });
    const duz = () => p.evaluate(() => [...document.querySelectorAll('.as-sutun')].map(s => [...s.children].map(k => k.dataset.kume)));
    const son = () => p.evaluate(() => window.__ist[window.__ist.length - 1]);
    const orta = async l => { const r = await l.boundingBox(); return [r.x + r.width / 3, r.y + r.height / 2]; };
    const surukle = async (l, x, y, birak = true) => { const [a, c] = await orta(l); await p.mouse.move(a, c); await p.mouse.down(); await p.mouse.move(a + 10, c + 10); await p.mouse.move(x, y, { steps: 4 }); if (birak) { await p.mouse.up(); await p.waitForTimeout(80); } };
    const bas = s => p.locator(`.as-kume[data-kume="${s}"] > h2`);
    const d0 = await duz();
    t('otomatik düzende düğme gizli', await p.locator('#asOtomatik').isHidden());
    let [hx, hy] = await orta(bas('yonetim'));
    await surukle(bas('siparis'), hx, 120, false);
    t('hayalet + çizgi görünür', await p.locator('.as-hayalet').isVisible() && await p.locator('.as-birak').isVisible());
    await p.screenshot({ path: path.join(cikti, 'surukle.png') });
    await p.keyboard.press('Escape'); await p.mouse.up(); await p.waitForTimeout(60);
    t('Esc vazgeçer', JSON.stringify(await duz()) === JSON.stringify(d0) && await p.locator('.as-hayalet').count() === 0 && await p.evaluate(() => !window.__ist.length));
    await surukle(bas('siparis'), hx, 120);
    let d1 = await duz(); const hedef = d0.findIndex(s => s.includes('yonetim'));
    t('küme hedef sütunun başına geçer', d1[hedef][0] === 'siparis' && d1.flat().length === d0.flat().length, d1);
    t('düzen gönderilir', (x => x.islem === 'duzen' && x.sayi === '6' && x.sutunlar === JSON.stringify(d1))(await son()), await son());
    t('taşımadan sonra kaydırma yok, ikonlar eşit', await p.evaluate(() => document.documentElement.scrollHeight <= innerHeight && document.getElementById('asPano').scrollHeight <= document.getElementById('asPano').clientHeight && new Set([...document.querySelectorAll('.as-liste .as-ikon')].map(e => e.offsetWidth)).size === 1));
    await surukle(bas('siparis'), hx, 735); d1 = await duz();
    t('aynı sütunda sona iner', d1[hedef][d1[hedef].length - 1] === 'siparis', d1);
    await p.mouse.move(5, 5); await p.screenshot({ path: path.join(cikti, 'elle_duzen.png') });
    await p.setViewportSize({ width: 900, height: 740 }); await p.waitForTimeout(60);
    t('dar pencerede otomatik düzen', (await duz()).length < 6 && await p.locator('#asOtomatik').isHidden());
    await p.setViewportSize({ width: 1536, height: 740 }); await p.waitForTimeout(60);
    t('genişleyince elle düzen döner', JSON.stringify(await duz()) === JSON.stringify(d1));
    const boy = await p.evaluate(() => window.__say.length);
    const f0 = await p.locator('.as-fav').nth(0).locator('a').getAttribute('href'), f1 = await p.locator('.as-fav').nth(1).locator('a').getAttribute('href');
    [hx, hy] = await orta(p.locator('.as-fav').nth(1)); await surukle(p.locator('.as-fav').nth(0), hx, hy);
    t('favoriler yer değiştirir', await p.locator('.as-fav').nth(1).locator('a').getAttribute('href') === f0 && await p.locator('.as-fav').nth(0).locator('a').getAttribute('href') === f1 && (await son()).islem === 'favori_tasi');
    t('sürükleme tık sayılmaz', await p.evaluate(() => window.__say.length) === boy);
    [hx, hy] = await orta(p.locator('.as-fav').nth(5)); await surukle(p.locator('.as-fav').nth(1), hx, hy);
    t('favori boş yuvaya taşınır', await p.locator('.as-fav').nth(5).locator('a').getAttribute('href') === f0 && await p.locator('.as-fav').nth(1).locator('.as-fav-bos').count() === 1);
    await p.locator('.as-fav').nth(5).locator('a').click();
    t('favoriye düz tık çalışır', await p.evaluate(() => window.__say.length) === boy + 1);
    await p.evaluate(() => { window.__bozuk = true; }); [hx, hy] = await orta(p.locator('.as-fav').nth(1)); await surukle(p.locator('.as-fav').nth(5), hx, hy);
    t('kayıt hatası söylenir, favori geri döner', (await p.locator('#asDuzenHata').textContent()) === 'DENEME HATASI' && await p.locator('.as-fav').nth(5).locator('a').count() === 1);
    await p.evaluate(() => { window.__bozuk = false; }); await p.locator('#asOtomatik').click(); await p.waitForTimeout(60);
    t('otomatik düzene dönülür', JSON.stringify(await duz()) === JSON.stringify(d0) && (await son()).sutunlar === '' && await p.locator('#asArac').isHidden());
    const dc = await b.newContext({ viewport: { width: 1280, height: 800 }, hasTouch: true }), q = await dc.newPage();
    await q.goto('file://' + dosya); const cdp = await dc.newCDPSession(q);
    const dk = await q.locator('.as-kume[data-kume="siparis"] > h2').boundingBox(), dh = await q.locator('.as-kume[data-kume="yonetim"] > h2').boundingBox();
    const dok = (type, x, y) => cdp.send('Input.dispatchTouchEvent', { type, touchPoints: type === 'touchEnd' ? [] : [{ x, y }] });
    await dok('touchStart', dk.x + 30, dk.y + 8); await q.waitForTimeout(450); await dok('touchMove', dh.x + 40, 300); await dok('touchMove', dh.x + 40, 130); await dok('touchEnd'); await q.waitForTimeout(100);
    t('dokunmatikte basılı tutup taşınır', await q.evaluate(() => { const s = document.querySelector('.as-kume[data-kume="siparis"]').parentNode; return s.contains(document.querySelector('.as-kume[data-kume="yonetim"]')); }));
    await dc.close();
    // Telefon + tablet
    for (const w of [390, 768]) { await p.setViewportSize({ width: w, height: 844 }); t(w + 'px pano gizli, ızgara görünür', await p.locator('#asPano').isHidden() && await p.locator('.home-grid').isVisible()); }
    await b.close();
    console.log(hata ? `BAŞARISIZ: ${hata} / ${say}` : `PASS ana_sayfa_pano_smoke.js (${say})`); process.exit(hata ? 1 : 0);
})();
