'use strict';
// =========================================================
// scripts/puantaj_giris_iban_smoke.js — v619 Puantaj Girişi › Kişiler: IBAN ARAYÜZÜ (tarayıcı)
//   node scripts/puantaj_giris_iban_smoke.js     (php + Playwright gerekir; PGI_SHOT=<klasör> ekran görüntüsü yazar)
// Sayfalar GERÇEK PHP ile (scripts/_puantaj_cizelgesi_harness.php, bellek içi SQLite) basılır; yazma ucu (POST) taklit edilir
// (sunucu kuralları scripts/puantaj_giris_iban_smoke.php'de). Ölçülen: Kişiler sütun sırası (Görev · IBAN · Bağlı çavuş), yatay taşma,
// mobil kartta «IBAN:» satırı, düzenle penceresinde IBAN alanı (konum, ön-doldurma, 16px), istek yükü; ızgaradan düzenlemede alan YOK
// ve yükte iban YOK (değişmez); «gayri resmi» yazısı hiçbir görünümde yok.
// =========================================================
const fs = require('fs'), path = require('path'), http = require('http');
const { spawnSync } = require('child_process');
let chromium;
for (const mod of [process.env.PW_PATH, 'playwright', 'playwright-core', '/opt/node22/lib/node_modules/playwright']) {
    if (!mod) continue;
    try { chromium = require(mod).chromium; break; } catch (_) { /* sıradaki */ }
}
if (!chromium) { console.log('Playwright yok: ATLANDI'); process.exit(0); }
const root = path.dirname(__dirname);
const harness = path.join(root, 'scripts/_puantaj_cizelgesi_harness.php');
const ay = new Date().toISOString().slice(0, 7);
// Sentetik IBAN (gerçek hesaba ait değil; mod-97 geçerli): TR + kontrol + 22 hane
function ibanYap(ulke, bban) {
    let kalan = 0;
    for (const c of bban + ulke + '00') { const n = /\d/.test(c) ? c : String(c.charCodeAt(0) - 55); for (const r of n) kalan = (kalan * 10 + Number(r)) % 97; }
    return ulke + String(98 - kalan).padStart(2, '0') + bban;
}
const IBAN = ibanYap('TR', '0001000000000000000001');
const IBAN_G = IBAN.replace(/(.{4})/g, '$1 ').trim();
const KISILER = [[1, 'Örnek Kişi A', 'Meyve Sebze Ayıklama İşçisi', 'Depo A', 1, 0, 1, IBAN], [2, 'Örnek Kişi B', '', 'Depo A', 1, 0, 0, '']];
const FOREMEN = [[1, 'Örnek Çavuş 1', 1]];
let sonuc = { ok: 0, hata: 0 };
const ok = (ad, c, ek) => { if (c) { sonuc.ok++; console.log(ad.padEnd(100) + ' OK'); } else { sonuc.hata++; console.log(ad.padEnd(100) + ' *** HATA ' + (ek || '')); } };
const posts = [];

function sayfa(get) {
    const opt = { admin: true, ay, depo: 'Depo A', allowed: ['Depo A'], giris: true, http: true, giris_kisiler: KISILER, foremen: FOREMEN };
    const r = spawnSync('php', [harness, 'puantaj_cizelgesi.php', JSON.stringify(get), JSON.stringify(opt)], { encoding: 'utf8', maxBuffer: 32 * 1024 * 1024 });
    return r.stdout || '';
}
const srv = http.createServer((req, res) => {
    const u = new URL(req.url, 'http://x');
    if (u.pathname.startsWith('/assets/')) {
        const f = path.join(root, 'assets', path.basename(u.pathname));
        if (!fs.existsSync(f)) { res.statusCode = 404; return res.end('yok'); }
        res.setHeader('Content-Type', { '.css': 'text/css', '.js': 'application/javascript' }[path.extname(f)] || 'application/octet-stream');
        return res.end(fs.readFileSync(f));
    }
    if (u.pathname === '/puantaj_giris_kaydet.php' && req.method === 'POST') {
        const parcalar = [];
        req.on('data', d => parcalar.push(d));
        req.on('end', () => {
            const govde = Buffer.concat(parcalar).toString('utf8');
            let o = {}; try { o = JSON.parse(govde); } catch (_) { o = Object.fromEntries(new URLSearchParams(govde)); }
            posts.push(o);
            res.setHeader('Content-Type', 'application/json'); res.end(JSON.stringify({ ok: true, islem: 'update' }));
        });
        return;
    }
    if (u.pathname === '/puantaj_cizelgesi.php') {
        res.setHeader('Content-Type', 'text/html; charset=utf-8');
        return res.end(sayfa(Object.fromEntries(u.searchParams)));
    }
    res.statusCode = 404; res.end('yok');
});

(async () => {
    await new Promise(r => srv.listen(0, '127.0.0.1', r));
    const KOK = `http://127.0.0.1:${srv.address().port}/puantaj_cizelgesi.php`;
    const b = await chromium.launch();
    for (const [ad, w, h] of [['MASAÜSTÜ', 1440, 900], ['TABLET', 800, 1000], ['MOBİL', 390, 844]]) {
        console.log(`\n=== ${ad} (${w}×${h}) ===`);
        const ctx = await b.newContext({ viewport: { width: w, height: h } });
        const p = await ctx.newPage();
        const jsHata = [];
        p.on('pageerror', e => jsHata.push(String(e)));
        p.on('console', m => { if (m.type() === 'error') jsHata.push(m.text()); });

        await p.goto(KOK + '?sekme=giris&gorunum=kisiler&ay=' + ay); await p.waitForTimeout(500);
        const l = await p.evaluate(() => {
            const de = document.documentElement;
            const tr = document.querySelector('tr[data-pk-satir="1"]');
            const hc = s => { const e = tr.querySelector(s); if (!e) return null; const r = e.getBoundingClientRect(); return { x: r.left, y: r.top, w: r.width, h: r.height, t: e.innerText.trim(), gor: getComputedStyle(e).display !== 'none' && r.width > 0 }; };
            return { tasma: de.scrollWidth > de.clientWidth + 1, th: [...document.querySelectorAll('#pkTablo thead th')].map(t => t.textContent.trim()), gorev: hc('td.pk-gorev'), iban: hc('td.pk-iban'), cavus: hc('td.pk-cavus'), bodyMetin: document.body.innerText };
        });
        ok('Sayfada yatay taşma yok', !l.tasma);
        ok('Başlık sırası: … Ad Soyad · [v620 kimlik ×4] · Görev · IBAN · Bağlı çavuş · Durum …', l.th.slice(1).filter(t => !['ID', 'TC Kimlik No', 'Doğum Tarihi', 'Cinsiyet', 'Medeni Hal'].includes(t)).slice(0, 5).join('|') === 'Ad Soyad|Görev|IBAN|Bağlı çavuş|Durum', JSON.stringify(l.th));
        ok("IBAN hücresi görünür, 4'lü gruplu değer", l.iban && l.iban.gor && l.iban.t.includes(IBAN_G), JSON.stringify(l.iban));
        if (w >= 768) {
            ok('Masaüstü/tablet: IBAN sütunu Görev ile Bağlı çavuş ARASINDA (x sırası)', l.gorev.x < l.iban.x && l.iban.x < l.cavus.x, JSON.stringify([l.gorev, l.iban, l.cavus]));
        } else {
            ok('Mobil kart: «IBAN: …» satırı görevin altında, çavuşun üstünde; kart içinde', l.gorev.y < l.iban.y && l.iban.y < l.cavus.y && l.iban.x + l.iban.w <= w, JSON.stringify([l.gorev, l.iban, l.cavus]));
            const once = await p.evaluate(() => getComputedStyle(document.querySelector('tr[data-pk-satir="1"] td.pk-iban'), '::before').content);
            ok('Mobil kart: IBAN hücresinde "IBAN: " etiketi (::before)', once === '"IBAN: "', once);
        }
        ok('«gayri resmi / göstermelik» yazısı YOK', !/gayri resmi|göstermelik/i.test(l.bodyMetin));
        if (process.env.PGI_SHOT) await p.screenshot({ path: path.join(process.env.PGI_SHOT, `kisiler_${w}.png`), fullPage: false });

        // Düzenle penceresi: alan konumu + ön-doldurma + yük
        await p.evaluate(() => document.querySelector('tr[data-pk-satir="1"] [data-pk-islem="duzenle"]').click()); await p.waitForTimeout(450);
        const m = await p.evaluate(() => {
            const g = id => { const e = document.getElementById(id); const r = e.getBoundingClientRect(); return { y: r.top, alt: r.bottom, x: r.left, sag: r.right, h: r.height, v: e.value, f: parseFloat(getComputedStyle(e).fontSize) }; };
            const pen = document.getElementById('pgPen').getBoundingClientRect();
            return { gorev: g('pgGorev'), iban: g('pgIban'), cavus: g('pgCavus'), pen: { y: pen.top, alt: pen.bottom }, vh: innerHeight, vw: innerWidth };
        });
        ok('Pencere: IBAN alanı Görev ile Bağlı çavuş ARASINDA, ekran ve pencere içinde', m.gorev.alt <= m.iban.y && m.iban.alt <= m.cavus.y && m.iban.sag <= m.vw + .5 && m.iban.alt <= m.vh + .5 && m.iban.y >= m.pen.y && m.iban.alt <= m.pen.alt + 1 && m.iban.h >= 40, JSON.stringify(m));
        ok("Pencere: IBAN ön-dolu (4'lü gruplu)" + (w < 768 ? ', 16px+ (iOS zoom yok)' : ''), m.iban.v === IBAN_G && (w >= 768 || m.iban.f >= 16), JSON.stringify(m.iban));
        if (process.env.PGI_SHOT) await p.screenshot({ path: path.join(process.env.PGI_SHOT, `pencere_${w}.png`) });
        await p.fill('#pgIban', 'tr00 1234'); posts.length = 0;
        await p.click('#pgPenTamam'); await p.waitForTimeout(500);
        ok('Kaydet yükü: kisi_duzenle + iban (yazıldığı gibi; doğrulama sunucuda)', posts.length >= 1 && posts[0].action === 'kisi_duzenle' && posts[0].iban === 'tr00 1234' && String(posts[0].kisi_id) === '1', JSON.stringify(posts[0]));

        // Kişi ekle (Kişiler görünümü) → boş IBAN alanı, yükte iban ''
        await p.goto(KOK + '?sekme=giris&gorunum=kisiler&ay=' + ay); await p.waitForTimeout(400);
        await p.evaluate(() => document.querySelector('.pg-ekle, [data-pg-kisi-ekle]').click()); await p.waitForTimeout(450);
        ok('Kişi ekle: IBAN alanı boş', (await p.evaluate(() => document.getElementById('pgIban').value)) === '');
        await p.fill('#pgAd', 'Örnek Kişi N'); posts.length = 0;
        await p.click('#pgPenTamam'); await p.waitForTimeout(500);
        ok("Kişi ekle yükü: action=kisi_ekle + iban=''", posts.length >= 1 && posts[0].action === 'kisi_ekle' && posts[0].iban === '', JSON.stringify(posts[0]));

        // Izgaradan düzenle: IBAN alanı YOK, yükte iban YOK (değişmez)
        await p.goto(KOK + '?sekme=giris&ay=' + ay); await p.waitForTimeout(450);
        const gz = await p.evaluate(() => ({ alan: !!document.getElementById('pgIban'), metin: document.body.innerText, data: !!document.querySelector('[data-iban]') }));
        ok('Puantaj ızgarası: IBAN alanı / değeri / data-iban YOK; «gayri resmi» YOK', !gz.alan && !gz.data && !gz.metin.includes(IBAN_G) && !/gayri resmi|göstermelik/i.test(gz.metin));
        await p.evaluate(() => document.querySelector('button.pg-uc[data-pg-kisi="1"]').click()); await p.waitForTimeout(250);
        await p.evaluate(() => document.querySelector('[data-pg-islem="duzenle"]').click()); await p.waitForTimeout(450);
        posts.length = 0;
        await p.click('#pgPenTamam'); await p.waitForTimeout(500);
        ok('Izgaradan düzenle yükü: iban ALANI YOK (sunucuda IBAN değişmez)', posts.length >= 1 && posts[0].action === 'kisi_duzenle' && !('iban' in posts[0]), JSON.stringify(posts[0]));

        ok('JS/konsol hatası yok', jsHata.length === 0, jsHata.join(' | '));
        await ctx.close();
    }
    await b.close(); srv.close();
    console.log(sonuc.hata === 0 ? `\nTüm kontroller geçti.  (geçen ${sonuc.ok})` : `\n${sonuc.hata} HATA  (geçen ${sonuc.ok})`);
    process.exit(sonuc.hata === 0 ? 0 : 1);
})().catch(e => { console.error(e); process.exit(2); });
