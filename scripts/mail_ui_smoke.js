// =========================================================
// scripts/mail_ui_smoke.js — Mail Merkezi (webmail) GERÇEK TARAYICI testi (Playwright + Chromium)
//   MAIL_UI_OUT=/tmp/mail-ui php scripts/mail_ui_render.php
//   MAIL_UI_OUT=/tmp/mail-ui node scripts/mail_ui_smoke.js
// Ölçer: yatay taşma yok · mobilde TEK panel (liste YA DA okuyucu/yazma) · tablette klasör + liste/okuyucu ·
// ≥1180px üç sütun (klasör · liste · okuyucu) · üst hesap sekmeleri · klasör ağacı (özel klasör girintili) ·
// telefonda klasör açılır kutusu · dokunma hedefi ≥40px · mobil girdi 16px · koyu temada kontrast ·
// sandbox'lı iframe içinde SAKLI XSS ÇALIŞMIYOR · uzak görsel engeli · yazma penceresi (yedek/geri yükleme) ·
// toplu işlem (seçim yoksa uyarı, onay) · okundu → sayaçlar azalır · rozetler · Beyan Taslağı · Hesaplar sayfası · konsol hatası yok.
// Playwright yoksa kendini ATLAR (hata değil).
// =========================================================
'use strict';
const fs = require('fs'), os = require('os'), path = require('path');
let chromium = null;
for (const mod of [process.env.PW_PATH, 'playwright', 'playwright-core', '/opt/node22/lib/node_modules/playwright']) {
    if (!mod) continue;
    try { chromium = require(mod).chromium; break; } catch (e) { /* sonrakini dene */ }
}
if (!chromium) { console.log('Playwright bulunamadı — tarayıcı testi ATLANDI (hata değil).'); process.exit(0); }

const OUT = process.env.MAIL_UI_OUT || path.join(os.tmpdir(), 'mail-ui-test');
if (!fs.existsSync(path.join(OUT, 'manifest.json'))) { console.error('Önce: MAIL_UI_OUT=' + OUT + ' php scripts/mail_ui_render.php'); process.exit(1); }
const M = JSON.parse(fs.readFileSync(path.join(OUT, 'manifest.json'), 'utf8'));
const SHOTS = path.join(OUT, 'screens'); fs.mkdirSync(SHOTS, { recursive: true });

let pass = 0, fail = 0;
function ok(ad, v, detay) { if (v) { pass++; } else { fail++; console.log('FAIL ' + ad + (detay ? ' :: ' + detay : '')); } }

const EKRANLAR = [[360, 740], [390, 844], [767, 900], [768, 900], [1024, 800], [1280, 800], [1440, 900]];
const MOBIL = (w) => w < 768;
const lum = (c) => { const [r, g, b] = c.match(/\d+(\.\d+)?/g).slice(0, 3).map(Number).map(v => { v /= 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); }); return 0.2126 * r + 0.7152 * g + 0.0722 * b; };
const oran = (a, b) => { const x = lum(a), y = lum(b); return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05); };

(async () => {
    const chromePath = ['/opt/pw-browsers/chromium-1194/chrome-linux/chrome', '/opt/pw-browsers/chromium/chrome-linux/chrome'].find(p => fs.existsSync(p));
    const browser = await chromium.launch(chromePath ? { executablePath: chromePath } : {});

    async function ac(sayfa, w, h, secenek = {}) {
        const ctx = await browser.newContext({ viewport: { width: w, height: h }, colorScheme: secenek.koyu ? 'dark' : 'light',
            isMobile: MOBIL(w), hasTouch: MOBIL(w), reducedMotion: 'reduce' });
        const page = await ctx.newPage();
        const hatalar = [];
        page.on('console', m => { if (m.type() === 'error' && !/mail\.php|Failed to fetch|ERR_FILE|CORS|file:\/\/|ERR_TUNNEL|ERR_NAME_NOT_RESOLVED|ERR_INTERNET_DISCONNECTED/.test(m.text())) hatalar.push(m.text()); });
        page.on('pageerror', e => hatalar.push('pageerror: ' + e.message));
        if (secenek.init) await page.addInitScript(secenek.init);
        await page.goto('file://' + path.join(OUT, sayfa + '.html'));
        if (secenek.koyu) await page.evaluate(() => document.documentElement.setAttribute('data-theme', 'dark'));
        await page.waitForTimeout(450);   // açılış animasyonları + iframe yüklemesi (CLAUDE.md: ölçümden önce bekle)
        return { ctx, page, hatalar };
    }
    const rect = (page, sel) => page.evaluate((s) => { const e = document.querySelector(s); if (!e) return null; const r = e.getBoundingClientRect(); const cs = getComputedStyle(e);
        return { x: r.x, y: r.y, w: r.width, h: r.height, r: r.right, b: r.bottom, gorunur: cs.display !== 'none' && cs.visibility !== 'hidden' && r.width > 0 && r.height > 0, pos: cs.position, fs: cs.fontSize }; }, sel);
    const tasma = (page) => page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    const kontrast = (page, sel) => page.evaluate((s) => { const e = document.querySelector(s); if (!e) return null; let bg = 'rgba(0, 0, 0, 0)', n = e;
        while (n && /rgba\(0, 0, 0, 0\)|transparent/.test(bg)) { bg = getComputedStyle(n).backgroundColor; n = n.parentElement; }
        return { fg: getComputedStyle(e).color, bg }; }, sel);

    // ── 1. Liste + okuyucu düzeni (her genişlik) ──
    for (const [w, h] of EKRANLAR) {
        const mobil = MOBIL(w);
        let { ctx, page, hatalar } = await ac('liste', w, h);
        ok(`[${w}] liste: yatay taşma yok`, await tasma(page) <= 0, 'taşma=' + await tasma(page));
        const liste = await rect(page, '.mail-liste'), oku = await rect(page, '.mail-okuyucu'), kl = await rect(page, '.mail-klasorler');
        const sek = await page.$$eval('.mail-hsekme', es => es.map(e => ({ t: e.textContent.trim(), h: e.getBoundingClientRect().height, r: e.getBoundingClientRect().right })));
        ok(`[${w}] liste: üst hesap sekmeleri (Tümü + 2 hesap)`, sek.length === 3 && /^Tümü/.test(sek[0].t), JSON.stringify(sek.map(s => s.t)));
        ok(`[${w}] liste: tek sekme aria-current="page"`, (await page.$$('.mail-hsekme[aria-current="page"]')).length === 1);
        if (mobil) {
            ok(`[${w}] liste: mobilde liste görünür, okuyucu GİZLİ`, liste && liste.gorunur && !(oku && oku.gorunur));
            const ogeler = await page.$$eval('.mail-oge', es => es.map(e => e.getBoundingClientRect().height));
            ok(`[${w}] liste: satır dokunma hedefi ≥ 44px`, ogeler.length > 0 && ogeler.every(x => x >= 44), Math.min(...ogeler) + '');
            ok(`[${w}] liste: sekme dokunma hedefi ≥ 40px`, sek.every(s => s.h >= 39.5), sek.map(s => s.h).join(','));
            const ara = await rect(page, '.mail-ara input');
            ok(`[${w}] liste: arama kutusu 16px (iOS zoom önleme)`, ara && parseFloat(ara.fs) >= 16, ara && ara.fs);
            // Klasör listesi telefonda kapalı açılır kutu: düğme görünür, liste gizli; basınca açılır
            const acB = await rect(page, '[data-klasor-ac]'), kL = await rect(page, '.mail-k-liste');
            ok(`[${w}] klasör: telefonda "📁 Gelen ▾" düğmesi görünür (≥40px), liste kapalı`, acB && acB.gorunur && acB.h >= 39.5 && !(kL && kL.gorunur), JSON.stringify({ acB, kL }));
            await page.click('[data-klasor-ac]'); await page.waitForTimeout(150);
            const kL2 = await rect(page, '.mail-k-liste');
            ok(`[${w}] klasör: düğmeye basınca klasör listesi açılır, aria-expanded=true`, kL2 && kL2.gorunur && await page.$eval('[data-klasor-ac]', b => b.getAttribute('aria-expanded')) === 'true');
            const kh = await page.$$eval('.mail-k', es => es.filter(e => e.getBoundingClientRect().height > 0).map(e => e.getBoundingClientRect().height));
            ok(`[${w}] klasör: telefonda klasör satırları ≥ 44px`, kh.length > 5 && kh.every(x => x >= 43.5), Math.min(...kh) + '');
            ok(`[${w}] klasör: açıkken yatay taşma yok`, await tasma(page) <= 0);
            const bn = await rect(page, '.bottomnav');
            ok(`[${w}] liste: alt çubuk görünür`, bn && bn.gorunur);
        } else {
            ok(`[${w}] liste: klasör sütunu + liste görünür`, kl && kl.gorunur && liste && liste.gorunur);
            ok(`[${w}] liste: klasör sütunu listenin SOLUNDA`, kl.r <= liste.x + 1, `kl.r=${kl.r} liste.x=${liste.x}`);
            ok(`[${w}] liste: telefon klasör düğmesi gizli`, !((await rect(page, '[data-klasor-ac]')) || {}).gorunur);
            if (w >= 1180) ok(`[${w}] liste: üç sütun — okuyucu listenin SAĞINDA`, oku && oku.gorunur && liste.r <= oku.x + 1, JSON.stringify({ l: liste.r, o: oku && oku.x }));
        }
        ok(`[${w}] liste: konsol hatası yok`, hatalar.length === 0, hatalar.join(' | '));
        await page.screenshot({ path: path.join(SHOTS, `${w}_liste.png`) });
        await ctx.close();

        // ── Detay (HTML, uzak görsel engelli) ──
        ({ ctx, page, hatalar } = await ac('detay_html', w, h));
        ok(`[${w}] detay: yatay taşma yok`, await tasma(page) <= 0);
        const l2 = await rect(page, '.mail-liste'), o2 = await rect(page, '.mail-okuyucu'), fr = await rect(page, 'iframe.mail-govde');
        if (mobil) {
            ok(`[${w}] detay: mobilde liste/klasör/sekmeler GİZLİ, okuyucu görünür`, !(l2 && l2.gorunur) && o2 && o2.gorunur && !((await rect(page, '.mail-sekmeler-hesap')) || {}).gorunur);
            const geri = await rect(page, '.mail-geri');
            ok(`[${w}] detay: "← Liste" düğmesi görünür ve ≥40px`, geri && geri.gorunur && geri.h >= 39.5, geri && geri.h + '');
            const bh = await page.$$eval('.mail-okuyucu-arac .btn, .mail-okuyucu-arac select', es => es.filter(e => e.getBoundingClientRect().width > 0).map(e => e.getBoundingClientRect().height));
            ok(`[${w}] detay: araç çubuğu düğmeleri ≥ 40px`, bh.length >= 6 && bh.every(x => x >= 39.5), Math.min(...bh) + '');
            const satir = await page.evaluate(() => new Set([...document.querySelectorAll('.mail-okuyucu-arac > .btn, .mail-arac-form > *')].filter(e => e.getBoundingClientRect().width > 0).map(e => Math.round(e.getBoundingClientRect().top))).size);
            ok(`[${w}] detay: araç çubuğu en çok 3 satır (sıkışık değil)`, satir <= 3, satir + ' satır');
            const sel = await rect(page, '.mail-arac-form select');
            ok(`[${w}] detay: taşı listesi 16px`, sel && parseFloat(sel.fs) >= 16, sel && sel.fs);
        } else {
            ok(`[${w}] detay: klasör + okuyucu görünür`, o2 && o2.gorunur);
            if (w >= 1180) ok(`[${w}] detay: liste + okuyucu yan yana`, l2 && l2.gorunur && l2.r <= o2.x + 1);
            ok(`[${w}] detay: "← Liste" yalnız dar ekranda`, w < 1180 || !((await rect(page, '.mail-geri')) || {}).gorunur);
        }
        ok(`[${w}] detay: iframe sandbox = yalnız allow-popups(+escape) — script/same-origin YOK`,
            await page.$eval('iframe.mail-govde', f => f.getAttribute('sandbox')) === 'allow-popups allow-popups-to-escape-sandbox');
        ok(`[${w}] detay: iframe taşmıyor`, fr && fr.r <= w + 1 && fr.w > 150, JSON.stringify(fr));
        ok(`[${w}] detay: uzak görsel engelli uyarısı`, (await page.textContent('.mail-okuyucu')).includes('Uzak görseller engellendi'));
        const frame = page.frames().find(f => f !== page.mainFrame());
        const img = frame ? await frame.evaluate(() => { const i = document.querySelector('img'); return i ? { src: i.getAttribute('src'), engel: i.getAttribute('data-blocked-src'), gorunur: getComputedStyle(i).display !== 'none' } : null; }) : null;
        ok(`[${w}] detay: iframe içinde uzak görselin src'si YOK ve görünmez`, img && img.src === null && img.engel && !img.gorunur, JSON.stringify(img));
        const t3 = await page.$eval('.mail-okuyucu', e => e.scrollWidth - e.clientWidth);
        ok(`[${w}] detay: okuyucu içi yatay taşma yok`, t3 <= 1, 't3=' + t3);
        const arT = await page.$eval('.mail-okuyucu-arac', e => e.scrollWidth - e.clientWidth);
        ok(`[${w}] detay: araç çubuğu taşmıyor`, arT <= 1, 'arT=' + arT);
        ok(`[${w}] detay: konsol hatası yok`, hatalar.length === 0, hatalar.join(' | '));
        await page.screenshot({ path: path.join(SHOTS, `${w}_detay.png`) });
        await ctx.close();
    }

    // ── 2. Saklı XSS (temizleyici atlanmış varsayımıyla): iframe sandbox + CSP koruyor mu? ──
    {
        const { ctx, page } = await ac('detay_xss', 1280, 900);
        await page.waitForTimeout(400);
        ok('XSS: ÜST sayfada window.__pwned tanımsız', await page.evaluate(() => window.__pwned) === undefined);
        const frame = page.frames().find(f => f !== page.mainFrame());
        ok('XSS: iframe var', !!frame);
        if (frame) {
            ok('XSS: iframe içinde <script> ÇALIŞMADI', await frame.evaluate(() => window.__pwned) === undefined);
            const link = await frame.$('#jslink');
            if (link) {
                const yeniSayfa = ctx.waitForEvent('page', { timeout: 800 }).catch(() => null);
                await link.click({ force: true }).catch(() => {});
                const yp = await yeniSayfa;
                ok('XSS: javascript: bağlantısı tıklanınca bir şey ÇALIŞMADI', (await frame.evaluate(() => window.__pwned)) === undefined && (await page.evaluate(() => window.__pwned)) === undefined && !yp);
            }
            const form = await frame.$('#f');
            if (form) {
                let gonderildi = false;
                page.on('request', r => { if (/evil\.example/.test(r.url())) gonderildi = true; });
                await form.click({ force: true }).catch(() => {});
                await page.waitForTimeout(300);
                ok('XSS: iframe içindeki form GÖNDERİLEMEDİ (sandbox + CSP form-action none)', !gonderildi);
            }
            const csp = await frame.evaluate(() => (document.querySelector('meta[http-equiv="Content-Security-Policy"]') || {}).content || '');
            ok('XSS: iframe belgesinde CSP default-src none + form-action none', /default-src 'none'/.test(csp) && /form-action 'none'/.test(csp));
        }
        ok('XSS: üst sayfada zararlı satır içi <script> yok', (await page.$$eval('script', s => s.filter(x => x.textContent.includes('__pwned')).length)) === 0);
        await ctx.close();
    }

    // ── 3. Diğer liste/okuyucu sayfaları ──
    for (const sayfa of ['liste_hesap', 'liste_klasor', 'liste_cop', 'liste_arama', 'detay_duz', 'detay_uzun', 'detay_cop', 'detay_html_img', 'liste_hesapsiz', 'giden', 'giden_unknown', 'giden_failed', 'giden_sent', 'detay_noreply']) {
        for (const [w, h] of [[360, 740], [768, 900], [1440, 900]]) {
            const { ctx, page, hatalar } = await ac(sayfa, w, h);
            ok(`${sayfa}@${w}: yatay taşma yok`, await tasma(page) <= 0, 'taşma=' + await tasma(page));
            ok(`${sayfa}@${w}: konsol hatası yok`, hatalar.length === 0, hatalar.join(' | '));
            ok(`${sayfa}@${w}: zararlı görünümlü metin ÇALIŞMADI`, await page.evaluate(() => window.__p) === undefined);
            const icT = await page.$$eval('.mail *', es => es.filter(e => e.scrollWidth - e.clientWidth > 2 && getComputedStyle(e).overflowX === 'visible' && e.getBoundingClientRect().right > window.innerWidth + 1).length);
            ok(`${sayfa}@${w}: hiçbir öğe ekran dışına taşmıyor`, icT === 0, 'taşan=' + icT);
            if (sayfa === 'liste_hesap') ok(`${sayfa}@${w}: seçili hesap sekmesi aktif`, (await page.getAttribute('.mail-hsekme[data-hesap="1"]', 'aria-current')) === 'page');
            if (sayfa === 'liste_klasor') {
                ok(`${sayfa}@${w}: yalnız OGL DE maillerini listeler`, (await page.textContent('.mail-liste')).includes('OGL DE haftalık sipariş') && !(await page.textContent('.mail-liste')).includes('Order confirmation'));
                ok(`${sayfa}@${w}: özel klasör aktif (aria-current)`, (await page.getAttribute(`.mail-k[data-filtre="k${M.id.ogl}"]`, 'aria-current')) === 'page');
            }
            if (sayfa === 'liste_cop') ok(`${sayfa}@${w}: Çöp'te toplu "Kalıcı sil" (onaylı)`, !!(await page.$('#mail-toplu-form button[value="sil_kalici"][data-onay]')) && !(await page.$('#mail-toplu-form button[value="sil"]')));
            if (sayfa === 'detay_cop') ok(`${sayfa}@${w}: okuyucuda "Kalıcı sil" (onaylı)`, !!(await page.$('.mail-arac-form button[value="sil_kalici"][data-onay]')));
            if (sayfa === 'detay_duz') {
                const txt = await page.textContent('.mail-metin');
                ok(`${sayfa}@${w}: düz metin gövdede HTML KAÇIRILMIŞ (<b> etiket değil metin)`, txt.includes('<b>satır</b>') && (await page.$$('.mail-metin b')).length === 0);
            }
            if (sayfa === 'detay_html_img') {
                const frame = page.frames().find(f => f !== page.mainFrame());
                const src = frame ? await frame.evaluate(() => { const i = document.querySelector('img'); return i && i.getAttribute('src'); }) : null;
                ok(`${sayfa}@${w}: "Görselleri göster" sonrası src yazıldı`, src === 'https://track.example.net/p.gif', String(src));
            }
            if (sayfa === 'detay_uzun') {
                const k = await page.evaluate(() => { const e = document.querySelector('.mail-okuyucu-konu'); return e.scrollWidth - e.clientWidth; });
                ok(`${sayfa}@${w}: çok uzun konu satırı taşmıyor`, k <= 1);
                ok(`${sayfa}@${w}: kesik gövde uyarısı`, (await page.textContent('.mail-okuyucu')).includes('yalnız bir kısmı alındı'));
            }
            if (sayfa === 'liste_hesapsiz') ok(`${sayfa}@${w}: hesabı yok mesajı`, /mail hesab/i.test(await page.textContent('.mail')));
            if (sayfa === 'giden') ok(`${sayfa}@${w}: giden kutusunda taslak/belirsiz/hatalı rozetleri`, (await page.$$('.mail-durum')).length >= 3);
            if (sayfa === 'giden_unknown') {
                ok(`${sayfa}@${w}: belirsiz durum uyarısı + iki doğrulama düğmesi (onaylı)`, (await page.textContent('.mail-okuyucu')).includes('OTOMATİK TEKRAR GÖNDERMEZ')
                    && (await page.$$('button[value^="cevap_belirsiz_"][data-onay]')).length === 2);
            }
            if (sayfa === 'giden_failed') ok(`${sayfa}@${w}: "Tekrar dene" tek gönderim korumalı formda`, !!(await page.$('form[data-tek-gonderim] button[value="cevap_tekrar"]')));
            if (sayfa === 'giden_sent') ok(`${sayfa}@${w}: gönderilende gönder/tekrar düğmesi YOK`, !(await page.$('button[value="cevap_tekrar"], button[value="cevap_gonder_onayli"]')));
            if (sayfa === 'detay_noreply') ok(`${sayfa}@${w}: yalnız okuma: Yanıtla/İlet/Yeni mail yok`, !(await page.$('a[href*="yaz=reply"], a[href*="yaz=forward"], a[href*="yaz=new"]')));
            if (w === 360 && ['liste_klasor', 'giden_unknown', 'detay_cop'].includes(sayfa)) await page.screenshot({ path: path.join(SHOTS, `${w}_${sayfa}.png`) });
            await ctx.close();
        }
    }

    // ── 4. Yazma penceresi (yeni / yanıt / ilet / taslak) ──
    for (const sayfa of ['yaz_yeni', 'yaz_yanit', 'yaz_ilet', 'yaz_taslak']) {
        for (const [w, h] of [[360, 740], [390, 844], [768, 900], [1024, 800], [1440, 900]]) {
            const mobil = MOBIL(w);
            const { ctx, page, hatalar } = await ac(sayfa, w, h);
            ok(`${sayfa}@${w}: yatay taşma yok`, await tasma(page) <= 0, 'taşma=' + await tasma(page));
            ok(`${sayfa}@${w}: konsol hatası yok`, hatalar.length === 0, hatalar.join(' | '));
            ok(`${sayfa}@${w}: form büyük harfe çevrilmez + tek gönderim`, await page.$eval('form.mail-yaz', f => f.getAttribute('data-buyuk-harf') === 'hayir' && f.hasAttribute('data-tek-gonderim')));
            if (mobil) ok(`${sayfa}@${w}: mobilde liste gizli, yazma penceresi görünür`, !((await rect(page, '.mail-liste')) || {}).gorunur && (await rect(page, 'form.mail-yaz')).gorunur);
            for (const sel of ['#mail-kime', '#mail-konu', '#mail-govde-yaz', '#mail-kimden']) {
                const r = await rect(page, sel);
                ok(`${sayfa}@${w}: ${sel} görünür${mobil ? ', 16px' : ''}`, r && r.gorunur && (!mobil || parseFloat(r.fs) >= 16) && r.r <= w + 0.5, r && (r.fs + ' r=' + r.r));
            }
            const ta = await rect(page, '#mail-govde-yaz');
            ok(`${sayfa}@${w}: metin alanı ≥ 140px`, ta && ta.h >= 140, ta && ta.h + '');
            const gb = await rect(page, 'form.mail-yaz button[value="yaz_gonder"]');
            ok(`${sayfa}@${w}: "Gönder" düğmesi ≥ ${mobil ? 40 : 34}px`, gb && gb.h >= (mobil ? 39.5 : 33.5), gb && gb.h + '');
            const kaydir = await page.evaluate(() => { const b = document.querySelector('form.mail-yaz button[value="yaz_gonder"]'); b.scrollIntoView({ block: 'center', behavior: 'instant' }); const r = b.getBoundingClientRect(), bn = document.querySelector('.bottomnav'); const bt = bn && getComputedStyle(bn).display !== 'none' ? bn.getBoundingClientRect().top : innerHeight;
                const x = r.left + r.width / 2, y = r.top + r.height / 2; const e = document.elementFromPoint(x, y); return { tiklanir: !!e && (e === b || b.contains(e)), alt: r.bottom <= bt + 1 }; });
            ok(`${sayfa}@${w}: "Gönder" kaydırınca alt çubuğun arkasında kalmaz, tıklanabilir`, kaydir.tiklanir && kaydir.alt, JSON.stringify(kaydir));
            if (sayfa === 'yaz_yanit') ok(`${sayfa}@${w}: alıntı seçeneği + Re: konu`, !!(await page.$('input[name="alinti"][type="checkbox"]')) && (await page.inputValue('#mail-konu')).startsWith('Re:'));
            if (sayfa === 'yaz_ilet') ok(`${sayfa}@${w}: iletilecek ekler işaretli + Fwd: konu`, (await page.$$('input[name="ilet_ekler[]"]:checked')).length >= 1 && /^(Fwd|FW|İlt)/i.test(await page.inputValue('#mail-konu')));
            if (sayfa === 'yaz_taslak') ok(`${sayfa}@${w}: taslak açıldı: "Taslağı sil" (onaylı) + kayıtlı konu`, !!(await page.$('button[value="taslak_sil"][data-onay]')) && (await page.inputValue('#mail-konu')).includes('fiyat teklifi'));
            if (w === 390 || w === 1440) await page.screenshot({ path: path.join(SHOTS, `${w}_${sayfa}.png`) });
            await ctx.close();
        }
    }
    // Yazma yedeği: yazılan metin sayfa yenilenince GERİ GELİR; "Vazgeç" yedeği siler; depolama kapalıysa form yine çalışır
    {
        const ctx = await browser.newContext({ viewport: { width: 1280, height: 800 }, reducedMotion: 'reduce' });
        const page = await ctx.newPage(); const hatalar = [];
        page.on('pageerror', e => hatalar.push('pageerror: ' + e.message));
        await page.goto('file://' + path.join(OUT, 'yaz_yeni.html')); await page.waitForTimeout(300);
        await page.fill('#mail-kime', 'alici@firma.test');
        await page.fill('#mail-konu', 'Fiyat listesi');
        await page.fill('#mail-govde-yaz', 'Merhaba, ekte fiyat listemiz var.');
        await page.waitForTimeout(800);
        await page.reload(); await page.waitForTimeout(400);
        const bilgi = await page.$('.mail-bilgi[role="status"]');
        ok('yazma yedeği: yenilemede "gönderilmemiş yedek var" bilgisi çıkar, form KENDİLİĞİNDEN ezilmez', !!bilgi && (await page.inputValue('#mail-govde-yaz')) === '');
        if (bilgi) await page.click('.mail-bilgi[role="status"] button >> text=Yedeği geri yükle');
        ok('yazma yedeği: "Yedeği geri yükle" gövde/konu/alıcıyı GERİ GETİRİR', (await page.inputValue('#mail-govde-yaz')) === 'Merhaba, ekte fiyat listemiz var.' && (await page.inputValue('#mail-konu')) === 'Fiyat listesi' && (await page.inputValue('#mail-kime')) === 'alici@firma.test',
            [await page.inputValue('#mail-govde-yaz'), await page.inputValue('#mail-konu'), await page.inputValue('#mail-kime')].join(' | '));
        ok('yazma yedeği: metin BÜYÜK HARFE çevrilmedi (mail istisnası)', (await page.inputValue('#mail-govde-yaz')).startsWith('Merhaba, ekte'));
        await page.evaluate(() => { const a = document.querySelector('a[data-yaz-vazgec]'); a.addEventListener('click', e => e.preventDefault()); a.click(); });
        await page.reload(); await page.waitForTimeout(400);
        ok('yazma yedeği: "Vazgeç" yedeği siler (bilgi kutusu çıkmaz)', !(await page.$('.mail-bilgi[role="status"]')));
        ok('yazma yedeği: konsol hatası yok', hatalar.length === 0, hatalar.join(' | '));
        await ctx.close();
        const c2 = await browser.newContext({ viewport: { width: 1280, height: 800 }, reducedMotion: 'reduce' });
        const p2 = await c2.newPage(); const h2 = [];
        p2.on('pageerror', e => h2.push('pageerror: ' + e.message));
        await p2.addInitScript(() => { Object.defineProperty(window, 'localStorage', { get() { throw new Error('SecurityError'); } }); });
        await p2.goto('file://' + path.join(OUT, 'yaz_yeni.html')); await p2.waitForTimeout(300);
        await p2.fill('#mail-govde-yaz', 'yazılabilir'); await p2.waitForTimeout(600);
        ok('yazma yedeği: localStorage HATA VERİYORSA form çalışır, pageerror yok', (await p2.inputValue('#mail-govde-yaz')) === 'yazılabilir' && h2.length === 0, h2.join(' | '));
        await c2.close();
    }

    // ── 5. Toplu işlem çubuğu (Gelen + Cevap Bekleyen) ──
    for (const [sayfa, w, h] of [['liste', 390, 844], ['liste', 1280, 800], ['cevap_bekleyen', 390, 844], ['cevap_bekleyen', 1280, 800]]) {
        const { ctx, page, hatalar } = await ac(sayfa, w, h);
        ok(`${sayfa}@${w} toplu: yatay taşma yok`, await tasma(page) <= 0);
        const n = (await page.$$('input[name="ids[]"]')).length;
        ok(`${sayfa}@${w} toplu: her satırda onay kutusu (${n})`, n >= 5 && n === (await page.$$('.mail-oge-sar')).length);
        const sec = await page.$$eval('.mail-sec', es => es.map(e => { const r = e.getBoundingClientRect(); return [r.width, r.height]; }));
        ok(`${sayfa}@${w} toplu: onay kutusu dokunma alanı ≥ 40px`, sec.every(([a, b]) => a >= 39.5 && b >= 39.5), JSON.stringify(sec[0]));
        if (MOBIL(w)) {
            const bh = await page.$$eval('.mail-toplu .btn, .mail-toplu select', es => es.map(e => e.getBoundingClientRect().height));
            ok(`${sayfa}@${w} toplu: düğmeler ≥ 40px`, bh.length >= 3 && bh.every(x => x >= 39.5), bh.join(','));
            const ts = await rect(page, '.mail-toplu select');
            ok(`${sayfa}@${w} toplu: taşı listesi 16px`, !ts || parseFloat(ts.fs) >= 16, ts && ts.fs);
        }
        const tbT = await page.$eval('.mail-toplu', e => e.scrollWidth - e.clientWidth);
        ok(`${sayfa}@${w} toplu: çubuk taşmıyor`, tbT <= 1, 'tbT=' + tbT);
        await page.check('input[data-toplu-tumu]');
        ok(`${sayfa}@${w} toplu: "Tümünü seç" hepsini işaretler`, (await page.$$('input[name="ids[]"]:checked')).length === n);
        await page.uncheck('input[name="ids[]"] >> nth=0');
        ok(`${sayfa}@${w} toplu: bir kutu kalkınca "Tümü" belirsiz (indeterminate)`, await page.$eval('input[data-toplu-tumu]', e => !e.checked && e.indeterminate));
        for (const k of await page.$$('input[name="ids[]"]:checked')) await k.uncheck();
        let msg = null;
        page.once('dialog', async d => { msg = d.type() + ':' + d.message(); await d.dismiss(); });
        await page.click('#mail-toplu-form button[data-gerek-secim] >> nth=0');
        ok(`${sayfa}@${w} toplu: hiç seçim yokken uyarı (alert), gönderim yok`, msg !== null && msg.startsWith('alert:'), String(msg));
        if (sayfa === 'liste') {
            await page.check('input[name="ids[]"] >> nth=1');
            msg = null;
            page.once('dialog', async d => { msg = d.type() + ':' + d.message(); await d.dismiss(); });
            const url0 = page.url();
            await page.click('#mail-toplu-form button[value="tasi"]');
            ok(`${sayfa}@${w} toplu: taşı hedefi seçilmediyse uyarı, gönderim yok`, msg !== null && msg.startsWith('alert:') && page.url() === url0, String(msg));
        } else {
            await page.check('input[name="ids[]"] >> nth=1');
            msg = null;
            page.once('dialog', async d => { msg = d.type() + ':' + d.message(); await d.dismiss(); });
            const url0 = page.url();
            await page.click('button[value="cevaplandi_toplu"]');
            ok(`${sayfa}@${w} toplu: seçim varken onay sorusu (confirm), vazgeçilince gönderilmez`, msg !== null && msg.startsWith('confirm:') && page.url() === url0, String(msg));
        }
        ok(`${sayfa}@${w} toplu: konsol hatası yok`, hatalar.length === 0, hatalar.join(' | '));
        await ctx.close();
    }

    // ── 6. Okundu işaretlenince sayaçlar (Tümü / hesap sekmesi / Okunmamış / Gelen) azalır, satır noktası kalkar ──
    {
        const sahteFetch = () => { window.fetch = () => Promise.resolve({ ok: true, json: () => Promise.resolve({ ok: true, mesaj: '' }) }); };
        const { ctx, page, hatalar } = await ac('detay_html', 1280, 900, { init: sahteFetch });
        const oku = () => page.evaluate(() => { const n = (s) => { const e = document.querySelector(s); return e ? parseInt(e.textContent, 10) : 0; };
            return { tumu: n('.mail-hsekme[data-hesap="0"] .mail-rozet'), hesap: n('.mail-hsekme[data-hesap="1"] .mail-rozet'), okunmamis: n('.mail-k[data-filtre="okunmamis"] .mail-say'),
                gelen: n('.mail-k[data-filtre="gelen"] .mail-say'), nokta: document.querySelectorAll('.mail-oge-sar.secili .mail-nokta').length }; });
        const once = await oku();
        await page.waitForTimeout(1700);
        const sonra = await oku();
        ok('okundu: "Tümü" sekme rozeti 1 azaldı', once.tumu >= 1 && sonra.tumu === once.tumu - 1, JSON.stringify([once, sonra]));
        ok('okundu: hesap sekmesi rozeti 1 azaldı', once.hesap >= 1 && sonra.hesap === once.hesap - 1, JSON.stringify([once, sonra]));
        ok('okundu: "Okunmamış" + "Gelen" sayaçları 1 azaldı', sonra.okunmamis === once.okunmamis - 1 && sonra.gelen === once.gelen - 1, JSON.stringify([once, sonra]));
        ok('okundu: seçili satırın noktası kalktı, düğme "Okunmadı yap"', once.nokta === 1 && sonra.nokta === 0 && (await page.getAttribute('.mail-okuyucu-arac button[value="okunmadi"]', 'aria-label')) === 'Okunmadı yap');
        ok('okundu: konsol hatası yok', hatalar.length === 0, hatalar.join(' | '));
        await ctx.close();
    }
    // Tablet üst menüsünde Mail bağlantısı
    for (const w of [768, 899]) {
        const { ctx, page } = await ac('liste', w, 900);
        const a = await page.$('.topnav a[href$="mail.php"]');
        ok(`[${w}] tablet: üst menüde Mail bağlantısı görünür`, !!a && await a.isVisible() === true);
        await ctx.close();
    }

    // ── 7. Koyu / açık tema kontrast ──
    for (const koyu of [false, true]) {
        const tag = koyu ? 'KOYU' : 'açık';
        for (const [sayfa, seciciler] of [
            ['detay_duz', ['.mail-kim', '.mail-konu', '.mail-meta dd', '.mail-metin', '.mail-oz', '.mail-hsekme', '.mail-hsekme.aktif', '.mail-k', '.mail-k.aktif', '.mail-k-baslik', '.mail-liste-baslik']],
            ['liste', ['.mail-toplu .btn', '.mail-hesap-etiket', '.mail-say', '.mail-rozet']],
            ['detay_html', ['.mail-bilgi']],
            ['yaz_yanit', ['.mail-yaz-alan label', '#mail-kime', '#mail-govde-yaz', '.mail-yaz-cc > summary']],
            ['giden', ['.mail-durum', '.mail-hata-metin']],
            ['hesaplar', ['.mail-ince']]]) {
            const { ctx, page } = await ac(sayfa, 1280, 900, { koyu });
            for (const sel of seciciler) {
                const r = await kontrast(page, sel);
                ok(`kontrast ${tag} ${sayfa} ${sel} bulundu`, !!r);
                if (!r) continue;
                const o = oran(r.fg, r.bg);
                ok(`kontrast ${tag} ${sayfa} ${sel} ≥ 3:1`, o >= 3, o.toFixed(2) + ' ' + r.fg + ' / ' + r.bg);
            }
            if (sayfa === 'detay_duz' || sayfa === 'yaz_yanit') await page.screenshot({ path: path.join(SHOTS, `1280_${sayfa}_${koyu ? 'koyu' : 'acik'}.png`) });
            await ctx.close();
        }
        for (const [sayfa, w] of [['liste', 390], ['detay_html', 390]]) {
            const { ctx, page, hatalar } = await ac(sayfa, w, 844, { koyu });
            ok(`[${w}] ${sayfa} ${tag}: yatay taşma yok + konsol temiz`, await tasma(page) <= 0 && hatalar.length === 0, hatalar.join(' | '));
            if (koyu) await page.screenshot({ path: path.join(SHOTS, `${w}_${sayfa}_koyu.png`) });
            await ctx.close();
        }
    }

    // ── 8. Dalga 3A: okunmamış rozeti (kenar çubuğu · tablet üst menü · alt çubuk · "Diğer") + okuyucuda Beyan Taslağı düğmesi ──
    {
        const olc = (page, sel) => page.evaluate((s) => { const e = document.querySelector(s); if (!e) return null; const r = e.getBoundingClientRect(), cs = getComputedStyle(e);
            return { gorunur: cs.display !== 'none' && cs.visibility !== 'hidden' && r.width > 0, metin: e.textContent.trim(), h: r.height, w: r.width, l: r.left, r: r.right, t: r.top, b: r.bottom,
                fg: cs.color, bg: cs.backgroundColor, vw: innerWidth, vh: innerHeight, hidden: e.hidden, tasma: document.documentElement.scrollWidth - innerWidth }; }, sel);
        for (const koyu of [false, true]) {
            const tag = koyu ? 'KOYU' : 'açık';
            for (const [w, h] of [[360, 740], [390, 844], [768, 900], [899, 900], [900, 800], [1280, 800]]) {
                const { ctx, page, hatalar } = await ac('rozet_mail', w, h, { koyu });
                let sel, ad;
                if (w >= 900) { sel = '.sidebar-link[href$="mail.php"] .nav-rozet'; ad = 'kenar çubuğu'; }
                else if (w >= 768) { sel = '.topnav a[href$="mail.php"] .nav-rozet'; ad = 'üst menü'; }
                else { sel = '.bn-item[data-nav="mail"] .nav-rozet'; ad = 'alt çubuk'; }
                const r = await olc(page, sel);
                ok(`[${w}] rozet ${tag} ${ad}: görünür, sayı biçimli`, !!r && r.gorunur && /^(\d{1,2}|99\+)$/.test(r.metin), JSON.stringify(r));
                if (r) {
                    ok(`[${w}] rozet ${tag} ${ad}: yükseklik ≥ 16px, ekran içinde, yatay taşma yok`, r.h >= 16 && r.l >= 0 && r.r <= r.vw && r.t >= -1 && r.tasma <= 0, JSON.stringify(r));
                    ok(`[${w}] rozet ${tag} ${ad}: kontrast ≥ 4.5:1`, oran(r.fg, r.bg) >= 4.5, oran(r.fg, r.bg).toFixed(2) + ' ' + r.fg + ' / ' + r.bg);
                }
                const lbl = await page.evaluate((s) => { const e = document.querySelector(s); const a = e && e.closest('a'); return a && a.getAttribute('aria-label'); }, sel);
                ok(`[${w}] rozet ${tag} ${ad}: bağlantı aria-label "okunmamış" der`, /, \d+ okunmamış$/.test(lbl || ''), String(lbl));
                ok(`[${w}] rozet ${tag}: konsol hatası yok`, hatalar.length === 0, hatalar.join(' | '));
                await ctx.close();
            }
            for (const [w, h] of [[360, 740], [390, 844], [430, 900]]) {
                const { ctx, page, hatalar } = await ac('rozet_diger', w, h, { koyu });
                const slotta = await page.evaluate(() => { const a = document.querySelector('.bn-item[data-nav="mail"]'); return !!a && !a.hidden && getComputedStyle(a).display !== 'none' && a.getBoundingClientRect().width > 0; });
                const rs = await olc(page, '.bn-item[data-nav="mail"] .nav-rozet');
                const rm = await olc(page, '#bnMore .nav-rozet-more');
                const gorunenSayi = (rs && slotta && rs.gorunur ? 1 : 0) + (rm && rm.gorunur && !rm.hidden ? 1 : 0);
                ok(`[${w}] rozet ${tag} Mail (${slotta ? 'slotta' : '"Diğer"de'}): rozet TAM BİR yerde görünür`, gorunenSayi === 1, JSON.stringify({ slotta, rs, rm }));
                await page.click('#bnMore'); await page.waitForTimeout(350);
                const t = await olc(page, '.bn-tile[data-nav="mail"] .nav-rozet');
                ok(`[${w}] rozet ${tag} "Diğer" sayfası: Mail karosunda rozet görünür, kontrast ≥ 4.5:1`, !!t && t.gorunur && t.r <= t.vw && t.l >= 0 && oran(t.fg, t.bg) >= 4.5, JSON.stringify(t));
                ok(`[${w}] rozet ${tag} "Diğer": konsol hatası yok`, hatalar.length === 0, hatalar.join(' | '));
                await ctx.close();
            }
        }
        for (const [w, h] of [[360, 740], [390, 844], [768, 900], [1280, 800]]) {
            const { ctx, page, hatalar } = await ac('detay_beyan', w, h);
            const r = await olc(page, '#mailBeyanTaslak');
            ok(`[${w}] beyan taslağı düğmesi görünür, ekran içinde`, !!r && r.gorunur && r.l >= 0 && r.r <= r.vw && r.tasma <= 0, JSON.stringify(r));
            if (r && MOBIL(w)) ok(`[${w}] beyan taslağı düğmesi ≥ 40px`, r.h >= 39.5, r.h + '');
            ok(`[${w}] beyan taslağı: araç çubuğu taşmıyor`, await page.$eval('.mail-okuyucu-arac', e => e.scrollWidth - e.clientWidth) <= 1);
            ok(`[${w}] beyan taslağı: konsol hatası yok`, hatalar.length === 0, hatalar.join(' | '));
            await ctx.close();
        }
        {
            const { ctx, page } = await ac('detay_noreply', 390, 844);
            ok('[390] beyan yetkisi yoksa düğme YOK', (await page.$('#mailBeyanTaslak')) === null);
            await ctx.close();
        }
    }

    // ── 9. Mail Hesapları: hesap satırı düğmeleri hiçbir genişlikte kesilmez ──
    for (const sayfa of ['hesaplar', 'hesaplar_yonetici']) {
        if (!M.sayfalar.includes(sayfa)) continue;
        for (const [w, h] of EKRANLAR) {
            const { ctx, page, hatalar } = await ac(sayfa, w, h);
            const r = await page.evaluate(() => {
                const tw = document.querySelector('.mail-hesap-tablo')?.closest('.table-wrap');
                const btn = [...document.querySelectorAll('.mail-hesap-tablo .btn')].map(e => { const b = e.getBoundingClientRect(); return { r: b.right, l: b.left, h: b.height }; });
                const kom = document.querySelector('.mail-komut'); const kart = kom?.parentElement.getBoundingClientRect(); const kr = kom?.getBoundingClientRect();
                return { tasma: document.documentElement.scrollWidth - innerWidth, ic: tw ? tw.scrollWidth - tw.clientWidth : -1, twR: tw?.getBoundingClientRect().right, btn,
                    komut: kom ? kr.right <= kart.right + 0.5 && kom.scrollWidth <= kom.clientWidth + 1 : null };
            });
            ok(`${sayfa}@${w}: yatay taşma yok (sayfa + tablo kutusu)`, r.tasma <= 0 && r.ic <= 0, JSON.stringify({ t: r.tasma, ic: r.ic }));
            ok(`${sayfa}@${w}: hesap düğmeleri kutunun İÇİNDE`, r.btn.length >= 1 && r.btn.every(b => b.r <= r.twR + 0.5 && b.l >= 0), JSON.stringify(r.btn.slice(0, 3)));
            if (MOBIL(w)) ok(`${sayfa}@${w}: mobilde düğmeler ≥ 44px`, r.btn.every(b => b.h >= 43.5), Math.min(...r.btn.map(b => b.h)) + '');
            if (sayfa === 'hesaplar_yonetici') ok(`${sayfa}@${w}: cron komutu kartın içinde`, r.komut === true, String(r.komut));
            else ok(`${sayfa}@${w}: kişisel sayfada cron komutu YOK`, r.komut === null, String(r.komut));
            ok(`${sayfa}@${w}: konsol hatası yok`, hatalar.length === 0, hatalar.join(' | '));
            if (w === 390 || w === 1280) await page.screenshot({ path: path.join(SHOTS, `${w}_${sayfa}.png`) });
            await ctx.close();
        }
    }

    await browser.close();
    console.log(`\n${pass} geçti, ${fail} kaldı`);
    process.exit(fail ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
