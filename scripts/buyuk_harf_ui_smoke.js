// =========================================================
// scripts/buyuk_harf_ui_smoke.js — assets/app.js + halkayit/app.html
// Varsayılan-Açık (Opt-Out) Türkçe BÜYÜK HARF tarayıcı davranışı testi (Playwright)
// =========================================================
'use strict';
const fs   = require('fs');
const os   = require('os');
const path = require('path');

let chromium;
try {
    chromium = require(process.env.PW_PATH || 'playwright').chromium;
} catch (e) {
    try { chromium = require('/opt/node22/lib/node_modules/playwright').chromium; }
    catch (e2) {
        console.log('Playwright bulunamadi — JS davranis testi ATLANDI (hata degil).');
        process.exit(0);
    }
}

const KOK = path.dirname(__dirname);
let fail = 0;
function ok(ad, kosul, ipucu) {
    if (!kosul) fail++;
    console.log(ad.padEnd(64) + (kosul ? 'OK' : '*** FAIL' + (ipucu ? '\n    → ' + ipucu : '')));
}

const SAYFA = `<!doctype html><html lang="tr"><head><meta charset="utf-8"></head><body>
<form id="f1">
  <input id="duzText" type="text" name="unvan">
  <input id="arama" type="search" name="q">
  <textarea id="cokSatir" name="adres"></textarea>
  <input id="ingAd" type="text" name="ingilizce_ad" data-buyuk-harf="ascii">
  <input id="seriKod" type="text" name="kod" class="ft-buyuk">
  <input id="sifre" type="password" name="password">
  <input id="eposta" type="email" name="eposta">
  <input id="webUrl" type="url" name="evolution_url">
  <input id="kadi" type="text" name="username" data-buyuk-harf="hayir">
  <input id="otoKadi" type="text" name="imap_user">
  <div id="dinamikKutu"></div>
</form>
<form id="mailForm" class="mail-yaz" data-buyuk-harf="hayir">
  <textarea id="mailGovde" name="body_tr"></textarea>
</form>
<script src="file://${path.join(KOK, 'assets/app.js')}"></script>
</body></html>`;

(async () => {
    const tmp = path.join(os.tmpdir(), 'asya_bh_smoke_' + process.pid + '.html');
    fs.writeFileSync(tmp, SAYFA, 'utf8');
    let browser;
    try {
        browser = await chromium.launch();
        const page = await browser.newPage();
        await page.goto('file://' + tmp);

        // 1. Standart text input (data-uppercase OLMADAN!)
        await page.fill('#duzText', '');
        await page.type('#duzText', 'istanbul ığdır şğüöç');
        ok('Standart input (opt-out) Türkçe BÜYÜK HARF (i→İ, ı→I)',
            await page.inputValue('#duzText') === 'İSTANBUL IĞDIR ŞĞÜÖÇ',
            await page.inputValue('#duzText'));

        // 2. Search input
        await page.type('#arama', 'kiraz çilek');
        ok('input[type=search] Türkçe BÜYÜK HARF',
            await page.inputValue('#arama') === 'KİRAZ ÇİLEK',
            await page.inputValue('#arama'));

        // 3. Textarea satır sonu koruma
        await page.click('#cokSatir');
        await page.keyboard.type('birinci satır');
        await page.keyboard.press('Enter');
        await page.keyboard.type('ikinci iğne');
        ok('textarea satır sonlarını koruyarak Türkçe BÜYÜK HARF',
            await page.inputValue('#cokSatir') === 'BİRİNCİ SATIR\nİKİNCİ İĞNE',
            JSON.stringify(await page.inputValue('#cokSatir')));

        // 4. Dinamik modal input (sayfa açıldıktan sonra DOM'a eklenen)
        await page.evaluate(() => {
            const inp = document.createElement('input');
            inp.id = 'dinamikInp';
            document.getElementById('dinamikKutu').appendChild(inp);
        });
        await page.type('#dinamikInp', 'yeni dinamik işlem');
        ok('Dinamik eklenen modal input otomatik Türkçe BÜYÜK HARF',
            await page.inputValue('#dinamikInp') === 'YENİ DİNAMİK İŞLEM',
            await page.inputValue('#dinamikInp'));

        // 5. İmleç konumu (ortada yazarken sona atlamaz)
        await page.fill('#duzText', 'ABDE');
        await page.evaluate(() => {
            const el = document.getElementById('duzText');
            el.focus();
            el.setSelectionRange(2, 2);
        });
        await page.keyboard.type('i');
        const orta = await page.evaluate(() => {
            const el = document.getElementById('duzText');
            return { val: el.value, pos: el.selectionStart };
        });
        ok('Ortada harf eklerken imleç korunur (ABİDE, pos=3)',
            orta.val === 'ABİDE' && orta.pos === 3,
            JSON.stringify(orta));

        // 6. İngilizce ihracat / ASCII alanları (i→I, İ üretmez)
        await page.type('#ingAd', 'Pomegranate Hicaz');
        ok('data-buyuk-harf="ascii" İngilizce i→I (POMEGRANATE HICAZ)',
            await page.inputValue('#ingAd') === 'POMEGRANATE HICAZ',
            await page.inputValue('#ingAd'));

        await page.type('#seriKod', 'irs');
        ok('.ft-buyuk ASCII büyük harf (irs → IRS)',
            await page.inputValue('#seriKod') === 'IRS',
            await page.inputValue('#seriKod'));

        // 7. İstisnalar korunur (şifre, email, url, username, imap_user, Mail Merkezi)
        await page.type('#sifre', 'Gizli123!');
        await page.type('#eposta', 'kisi@ornek.test');
        await page.type('#webUrl', 'https://ornek.test/Api');
        await page.type('#kadi', 'kullanici_01');
        await page.type('#otoKadi', 'imap_user@ornek.test');
        await page.type('#mailGovde', 'Merhaba, siparişiniz hazırdır.');

        ok('password alanı küçük harfi korur', await page.inputValue('#sifre') === 'Gizli123!');
        ok('email alanı küçük harfi korur', await page.inputValue('#eposta') === 'kisi@ornek.test');
        ok('url alanı küçük harfi korur', await page.inputValue('#webUrl') === 'https://ornek.test/Api');
        ok('username (data-buyuk-harf="hayir") küçük harfi korur', await page.inputValue('#kadi') === 'kullanici_01');
        ok('imap_user otomatik teknik istisna ile korunur', await page.inputValue('#otoKadi') === 'imap_user@ornek.test');
        ok('Mail Merkezi form[data-buyuk-harf="hayir"] metni korur',
            await page.inputValue('#mailGovde') === 'Merhaba, siparişiniz hazırdır.',
            await page.inputValue('#mailGovde'));

        // 8. halkayit/app.html içindeki bağımsız handler doğrulaması
        const hksSrc = fs.readFileSync(path.join(KOK, 'halkayit/app.html'), 'utf8');
        const m = hksSrc.match(/\/\/ ── Türkçe BÜYÜK HARF[\s\S]*?\}\)\(\);/);
        ok('halkayit/app.html bağımsız BÜYÜK HARF bloğu çıkarıldı', !!m);
        if (m) {
            const p2 = await browser.newPage();
            await p2.setContent(`<!doctype html><html lang="tr"><body>
                <input id="oIkAd">
                <input id="oPlaka" data-buyuk-harf="ascii">
                <input id="fUser" data-buyuk-harf="hayir">
                <script>${m[0]}</script>
            </body></html>`);
            await p2.type('#oIkAd', 'istanbul manavı');
            await p2.type('#oPlaka', '34ist99');
            await p2.type('#fUser', 'hks_servis_user');
            ok('halkayit #oIkAd Türkçe BÜYÜK HARF', await p2.inputValue('#oIkAd') === 'İSTANBUL MANAVI', await p2.inputValue('#oIkAd'));
            ok('halkayit #oPlaka ASCII BÜYÜK HARF (34IST99)', await p2.inputValue('#oPlaka') === '34IST99', await p2.inputValue('#oPlaka'));
            ok('halkayit #fUser istisna olarak korunur', await p2.inputValue('#fUser') === 'hks_servis_user', await p2.inputValue('#fUser'));
            await p2.close();
        }
    } finally {
        if (browser) await browser.close();
        try { fs.unlinkSync(tmp); } catch (_) {}
    }
    console.log(fail === 0 ? '\nTÜMÜ GEÇTİ' : `\n${fail} HATA`);
    process.exit(fail > 0 ? 1 : 0);
})();
