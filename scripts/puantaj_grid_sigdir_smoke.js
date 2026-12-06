'use strict';
// =========================================================
// scripts/puantaj_grid_sigdir_smoke.js — v623 Puantaj ızgarası ekrana sığar (sayfa DEĞİL tablo kayar) +
// Puantaj Girişi toplu işaret çubuğu son satırların ÜSTÜNE BİNMEZ (tablo kısalır, çubuk tablonun altında durur).
//   node scripts/puantaj_grid_sigdir_smoke.js      (php + Playwright gerekir; PGS_SHOT=<klasör> ekran görüntüsü yazar)
// Sayfa GERÇEK PHP ile (scripts/_puantaj_cizelgesi_harness.php, bellek içi SQLite) basılır. Kişi adları SENTETİKTİR.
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
const KISILER = Array.from({ length: 24 }, (_, i) => [i + 1, 'Örnek Kişi ' + (i + 1), 'Meyve Sebze Ayıklama İşçisi', 'Depo A', 1, 0, i + 1, '']);
let sonuc = { ok: 0, hata: 0 };
const ok = (ad, c, ek) => { if (c) { sonuc.ok++; console.log(ad.padEnd(100) + ' OK'); } else { sonuc.hata++; console.log(ad.padEnd(100) + ' *** HATA ' + (ek || '')); } };

function sayfa(get) {
    const opt = { admin: true, ay, depo: 'Depo A', allowed: ['Depo A'], giris: true, http: true, giris_kisiler: KISILER };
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
    for (const [ad, w, h] of [['MASAÜSTÜ', 1672, 1000], ['DİZÜSTÜ', 1366, 768], ['TABLET', 800, 1000]]) {
        console.log(`\n=== ${ad} (${w}×${h}) ===`);
        const ctx = await b.newContext({ viewport: { width: w, height: h } });
        const p = await ctx.newPage();
        const jsHata = [];
        p.on('pageerror', e => jsHata.push(String(e)));
        await p.goto(KOK + '?sekme=giris&ay=' + ay); await p.waitForTimeout(400);
        const olc = () => p.evaluate(() => {
            const de = document.documentElement, wr = document.getElementById('pcGridWrap'), r = wr.getBoundingClientRect();
            const c = document.getElementById('pgCubuk'), cr = c.getBoundingClientRect();
            return { sayfaKayar: de.scrollHeight > innerHeight + 1, sh: de.scrollHeight, vh: innerHeight, alt: r.bottom, tabloKayar: wr.scrollHeight > wr.clientHeight + 1, h: r.height,
                cubuk: !c.hidden, cUst: cr.top, cAlt: cr.bottom, tasma: de.scrollWidth > de.clientWidth + 1 };
        });
        const a = await olc();
        ok('Seçim yok: sayfa dikey KAYMAZ, ızgara ekranın içinde biter, tablo kendi içinde kayar', !a.sayfaKayar && a.alt <= a.vh + 1 && a.tabloKayar && !a.tasma, JSON.stringify(a));
        if (process.env.PGS_SHOT) await p.screenshot({ path: path.join(process.env.PGS_SHOT, `sigdir_${w}_bos.png`) });

        // Tablonun EN SON satırının kutusunu seç → çubuk açılır
        await p.evaluate(() => { const wr = document.getElementById('pcGridWrap'); wr.scrollTop = wr.scrollHeight; });
        await p.waitForTimeout(100);
        const sonIki = await p.evaluate(() => [...document.querySelectorAll('#pcGridWrap tbody input[data-pg-sec]')].slice(-2).map(e => e.getAttribute('data-pg-sec')));
        await p.click(`#pcGridWrap input[data-pg-sec="${sonIki[1]}"]`); await p.waitForTimeout(350);
        const s = await olc();
        ok('Seçim var: çubuk görünür, tablonun ALTINDA (üstüne binmez), ekranın içinde; sayfa yine kaymaz', s.cubuk && s.cUst >= s.alt - 1 && s.cAlt <= s.vh + 1 && !s.sayfaKayar && s.h < a.h, JSON.stringify([a, s]));
        const son = await p.evaluate((id) => {
            const wr = document.getElementById('pcGridWrap'); wr.scrollTop = wr.scrollHeight;
            return new Promise(r => requestAnimationFrame(() => {
                const cb = document.querySelector(`#pcGridWrap input[data-pg-sec="${id}"]`), rc = cb.getBoundingClientRect();
                const e = document.elementFromPoint(rc.left + rc.width / 2, rc.top + rc.height / 2);
                // Gün hücresi: son satırın YATAYDA görünen ilk gün hücresi. Izgara açılışta bugüne kaydığından (v556) ayın
                // ilk günleri yapışkan ad sütununun ALTINDA kalabilir — ilk <td>'yi almak testi takvim gününe bağlıyordu
                // (ayın 6'sından sonra her gün düşüyordu). Dikey ölçüt (çubuk satırın üstüne binmez) aynen sınanır.
                const satir = document.querySelector('#pcGridWrap tbody tr:last-child'), wrR = wr.getBoundingClientRect();
                const adSag = satir.querySelector('th').getBoundingClientRect().right;
                const td = [...satir.querySelectorAll('td')].find(x => { const q = x.getBoundingClientRect(); return q.left >= adSag - 0.5 && q.right <= wrR.right + 0.5; });
                const tr2 = td ? td.getBoundingClientRect() : null;
                const e2 = tr2 && document.elementFromPoint(tr2.left + tr2.width / 2, tr2.top + tr2.height / 2);
                r({ kutu: e === cb || (!!e && !!e.closest && e.closest('label') === cb.closest('label')), hucre: !!e2 && td.contains(e2), gun: td ? td.getAttribute('data-tarih') : null, alt: rc.bottom, cUst: document.getElementById('pgCubuk').getBoundingClientRect().top });
            }));
        }, sonIki[0]);
        ok('Çubuk açıkken en alttaki satırlar (kutu + gün hücresi) tablo kaydırılınca tıklanabilir', son.kutu && son.hucre && son.alt <= son.cUst, JSON.stringify(son));
        await p.click(`#pcGridWrap input[data-pg-sec="${sonIki[0]}"]`); await p.waitForTimeout(250);
        const s2 = await p.evaluate(() => document.querySelectorAll('#pcGridWrap input[data-pg-sec]:checked').length);
        ok('Alttaki satır gerçekten seçildi (2 kişi)', s2 === 2, String(s2));
        if (process.env.PGS_SHOT) await p.screenshot({ path: path.join(process.env.PGS_SHOT, `sigdir_${w}_secim.png`) });

        // Seçimi kaldır → tablo eski yüksekliğine döner
        await p.click('[data-pg-sec-temizle]'); await p.waitForTimeout(350);
        const k = await olc();
        ok('Seçim kaldırılınca çubuk gizli, tablo yeniden ekranı doldurur', !k.cubuk && Math.abs(k.h - a.h) <= 2 && !k.sayfaKayar, JSON.stringify(k));

        // Personel sekmesi de sığar (diğer sekmeler bozulmaz)
        await p.goto(KOK + '?sekme=gunluk&ay=' + ay); await p.waitForTimeout(300);
        const g = await p.evaluate(() => { const wr = document.getElementById('pcGridWrap'); if (!wr) return null; const r = wr.getBoundingClientRect(); return { alt: r.bottom, vh: innerHeight, sk: document.documentElement.scrollHeight > innerHeight + 1, h: r.height }; });
        ok('Günlük İşçi sekmesi: ızgara (varsa) ekran içinde biter, yükseklik ≥ 0', g === null || (g.alt <= g.vh + 1 || g.h <= 221), JSON.stringify(g));
        ok('JS hatası yok', jsHata.length === 0, jsHata.join(' | '));
        await ctx.close();
    }
    // Mobil: ızgara gizli, satır içi stil uygulanmaz
    const ctx = await b.newContext({ viewport: { width: 390, height: 844 } });
    const p = await ctx.newPage();
    await p.goto(KOK + '?sekme=giris&ay=' + ay); await p.waitForTimeout(300);
    const m = await p.evaluate(() => { const wr = document.getElementById('pcGridWrap'); return { mh: wr.style.maxHeight, gor: getComputedStyle(wr).display }; });
    ok('Mobil: ızgara gizli, satır içi yükseklik YOK (mobil düzen değişmez)', m.mh === '' && m.gor === 'none', JSON.stringify(m));
    await ctx.close();
    await b.close(); srv.close();
    console.log(sonuc.hata === 0 ? `\nTüm kontroller geçti.  (geçen ${sonuc.ok})` : `\n${sonuc.hata} HATA  (geçen ${sonuc.ok})`);
    process.exit(sonuc.hata === 0 ? 0 : 1);
})().catch(e => { console.error(e); process.exit(2); });
