'use strict';
// =========================================================
// scripts/puantaj_giris_kimlik_smoke.js — v620 Puantaj Girişi › Kişiler: KİMLİK BİLGİLERİ + Excel indir / Yazdır +
// Excel güncelleme listesi ARAYÜZÜ (tarayıcı)
//   node scripts/puantaj_giris_kimlik_smoke.js     (php + Playwright gerekir; PGK_SHOT=<klasör> ekran görüntüsü yazar)
// Sayfalar GERÇEK PHP ile (scripts/_puantaj_cizelgesi_harness.php, bellek içi SQLite) basılır; yazma ucu (POST) taklit edilir
// (sunucu kuralları scripts/puantaj_giris_kimlik_smoke.php'de). Ölçülen: sütunlar (ID · Ad · TC · Doğum · Cinsiyet · Medeni · Görev),
// yatay taşma, mobil kartta kimlik satırları + ad yanında #ID, üst çubukta Excel indir / Yazdır, düzenle penceresi (konum,
// ön-doldurma, 16px, Kaydet erişilebilir), istek yükü, istemci TC kontrolü, Excel penceresi (güncelleme listesi / boş şablon,
// önizlemede ID + Kimlik + «Güncellenecek»), puantaj ızgarasında kimlik YOK.
// Kişi adları ve TC numaraları SENTETİKTİR.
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
const TC1 = '10000000146';
const KISILER = [
    [1, 'Örnek Kişi A', 'Meyve Sebze Ayıklama İşçisi', 'Depo A', 1, 0, 1, '', { tc: TC1, dogum_tarihi: '1990-12-31', cinsiyet: 'K', medeni_hal: 'bosanmis' }],
    [2, 'Örnek Kişi B', '', 'Depo A', 1, 0, 0, '', {}],
];
const FOREMEN = [[1, 'Örnek Çavuş 1', 1]];
let sonuc = { ok: 0, hata: 0 };
const ok = (ad, c, ek) => { if (c) { sonuc.ok++; console.log(ad.padEnd(100) + ' OK'); } else { sonuc.hata++; console.log(ad.padEnd(100) + ' *** HATA ' + (ek || '')); } };
const posts = [];
const ONIZLEME = {
    ok: true, tur: 'xlsx', baslik_bulundu: true, gosterilen: 3,
    ozet: { toplam: 3, gecerli: 1, guncelle: 1, degismedi: 0, id_yok: 1, bos: 0, uzun: 0, mukerrer: 0, mukerrer_mevcut: 0, mukerrer_dosya: 0, cavus_eslesmedi: 0, iban_hatali: 0, kimlik_hatali: 1 },
    ilk: [
        { satir: 2, id: 1, id_ham: '1', ad: 'Örnek Kişi A', gorev: 'Paketçi', durum: 'guncelle', cavus: '', cavus_durum: '', iban: '', iban_durum: '', kimlik: '10000000146 · 01.01.1991', kimlik_hatali: [], degisen: ['doğum tarihi'] },
        { satir: 3, id: null, id_ham: '', ad: 'Örnek Kişi Yeni', gorev: '', durum: 'gecerli', cavus: '', cavus_durum: '', iban: '', iban_durum: '', kimlik: '', kimlik_hatali: ['TC Kimlik No'], degisen: [] },
        { satir: 4, id: null, id_ham: '999', ad: 'Örnek Kişi Hayalet', gorev: '', durum: 'id_yok', cavus: '', cavus_durum: '', iban: '', iban_durum: '', kimlik: '', kimlik_hatali: [], degisen: [] },
    ],
};

function sayfa(dosya, get) {
    const opt = { admin: true, ay, depo: 'Depo A', allowed: ['Depo A'], giris: true, http: true, giris_kisiler: KISILER, foremen: FOREMEN };
    const r = spawnSync('php', [harness, dosya, JSON.stringify(get), JSON.stringify(opt)], { encoding: 'utf8', maxBuffer: 32 * 1024 * 1024 });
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
            const ct = String(req.headers['content-type'] || '');
            res.setHeader('Content-Type', 'application/json');
            if (ct.startsWith('multipart/')) {
                const eylem = (govde.match(/name="action"\r\n\r\n([^\r]*)/) || [])[1] || '';
                posts.push({ action: eylem, _ct: 'multipart' });
                if (eylem === 'excel_onizle') return res.end(JSON.stringify(ONIZLEME));
                return res.end(JSON.stringify({ ok: true, islem: 'excel_ekle', eklenen: 1, guncellenen: 1, degismedi: 0, atlanan: 1 }));
            }
            let o = {}; try { o = JSON.parse(govde); } catch (_) { o = Object.fromEntries(new URLSearchParams(govde)); }
            posts.push(o);
            res.end(JSON.stringify({ ok: true, islem: 'update', kisi_id: 9 }));
        });
        return;
    }
    if (u.pathname === '/puantaj_cizelgesi.php') {
        res.setHeader('Content-Type', 'text/html; charset=utf-8');
        return res.end(sayfa('puantaj_cizelgesi.php', Object.fromEntries(u.searchParams)));
    }
    res.statusCode = 404; res.end('yok');
});

(async () => {
    await new Promise(r => srv.listen(0, '127.0.0.1', r));
    const KOK = `http://127.0.0.1:${srv.address().port}/puantaj_cizelgesi.php`;
    const b = await chromium.launch();
    for (const [ad, w, h] of [['MASAÜSTÜ', 1440, 900], ['TABLET', 800, 1000], ['MOBİL', 390, 844], ['KÜÇÜK MOBİL', 340, 640]]) {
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
            const hc = s => { const e = tr.querySelector(s); if (!e) return null; const r = e.getBoundingClientRect(); return { x: r.left, y: r.top, w: r.width, sag: r.right, t: e.innerText.trim(), gor: getComputedStyle(e).display !== 'none' && r.width > 0 }; };
            const dg = s => { const e = document.querySelector(s); if (!e) return null; const r = e.getBoundingClientRect(); return { gor: getComputedStyle(e).display !== 'none' && r.width > 0, sag: r.right, alt: r.bottom, href: e.getAttribute('href') || '' }; };
            return {
                tasma: de.scrollWidth > de.clientWidth + 1, th: [...document.querySelectorAll('#pkTablo thead th')].map(t => t.textContent.trim()),
                id: hc('td.pk-id'), isim: hc('td.pk-isim'), tc: hc('td.pk-tc'), dogum: hc('td.pk-dogum'), cins: hc('td.pk-cinsiyet'), medeni: hc('td.pk-medeni'), gorev: hc('td.pk-gorev'), cavus: hc('td.pk-cavus'),
                ek: getComputedStyle(tr.querySelector('td.pk-isim'), '::after').content, tcOnce: getComputedStyle(tr.querySelector('td.pk-tc'), '::before').content,
                excel: dg('.pc-aksiyon .dl-menu, .dl-menu'), yazdir: dg('a.pk-yazdir'), vw: innerWidth,
            };
        });
        ok('Sayfada yatay taşma yok', !l.tasma, JSON.stringify(l.th));
        ok('Başlık: ID · Ad Soyad · TC Kimlik No · Doğum Tarihi · Cinsiyet · Medeni Hal · Görev', l.th.slice(1, 8).join('|') === 'ID|Ad Soyad|TC Kimlik No|Doğum Tarihi|Cinsiyet|Medeni Hal|Görev', JSON.stringify(l.th));
        ok('Kimlik hücreleri görünür: TC, 31.12.1990, Kadın, Boşanmış', l.tc.gor && l.tc.t.includes(TC1) && l.dogum.t.includes('31.12.1990') && l.cins.t.includes('Kadın') && l.medeni.t.includes('Boşanmış'), JSON.stringify([l.tc, l.dogum, l.cins, l.medeni]));
        ok('Üst çubuk: «Excel indir» menüsü + «🖨️ Yazdır» (gorunum=kisiler) görünür, ekran içinde', l.excel && l.excel.gor && l.excel.sag <= l.vw + 1 && l.yazdir && l.yazdir.gor && l.yazdir.sag <= l.vw + 1 && /puantaj_cizelgesi_yazdir\.php\?sekme=giris&gorunum=kisiler/.test(l.yazdir.href), JSON.stringify([l.excel, l.yazdir]));
        if (w >= 768) {
            ok('Masaüstü/tablet: ID sütunu görünür (1); ad yanında #ID EKİ YOK', l.id.gor && l.id.t === '1' && (l.ek === 'none' || l.ek === 'normal' || l.ek === ''), JSON.stringify([l.id, l.ek]));
            ok('Masaüstü/tablet: sütun x sırası Ad < TC < Doğum < Cinsiyet < Medeni < Görev', l.isim.x < l.tc.x && l.tc.x < l.dogum.x && l.dogum.x < l.cins.x && l.cins.x < l.medeni.x && l.medeni.x < l.gorev.x);
        } else {
            ok('Mobil kart: ID sütunu gizli, adın yanında "#1" (::after)', !l.id.gor && /#1/.test(l.ek), JSON.stringify([l.id, l.ek]));
            ok('Mobil kart: TC + Doğum aynı satırda, Cinsiyet + Medeni altında; görevin altında, çavuşun üstünde; kart içinde', Math.abs(l.tc.y - l.dogum.y) < 4 && Math.abs(l.cins.y - l.medeni.y) < 4 && l.tc.y < l.cins.y && l.gorev.y < l.tc.y && l.medeni.y < l.cavus.y && l.dogum.sag <= w && l.medeni.sag <= w, JSON.stringify([l.gorev, l.tc, l.dogum, l.cins, l.medeni, l.cavus]));
            ok('Mobil kart: "TC: " etiketi (::before)', l.tcOnce === '"TC: "', l.tcOnce);
        }
        if (process.env.PGK_SHOT) await p.screenshot({ path: path.join(process.env.PGK_SHOT, `kisiler_${w}.png`), fullPage: false });

        // Düzenle penceresi
        await p.evaluate(() => document.querySelector('tr[data-pk-satir="1"] [data-pk-islem="duzenle"]').click()); await p.waitForTimeout(450);
        const m = await p.evaluate(() => {
            const g = id => { const e = document.getElementById(id); const r = e.getBoundingClientRect(); return { y: r.top, alt: r.bottom, x: r.left, sag: r.right, h: r.height, v: e.value, f: parseFloat(getComputedStyle(e).fontSize) }; };
            const pen = document.getElementById('pgPen');
            const pr = pen.getBoundingClientRect();
            const tm = document.getElementById('pgPenTamam').getBoundingClientRect();
            return { ad: g('pgAd'), tc: g('pgTc'), dogum: g('pgDogum'), cins: g('pgCinsiyet'), medeni: g('pgMedeni'), gorev: g('pgGorev'), pen: { y: pr.top, alt: pr.bottom, x: pr.left, sag: pr.right }, tamam: { y: tm.top, alt: tm.bottom }, vh: innerHeight, vw: innerWidth };
        });
        if (w >= 360) ok('Pencere: kimlik alanları Ad Soyad ile Görev ARASINDA (TC|Doğum, Cinsiyet|Medeni yan yana)', m.ad.alt <= m.tc.y && Math.abs(m.tc.y - m.dogum.y) < 2 && m.tc.sag <= m.dogum.x + 1 && m.dogum.alt <= m.cins.y && Math.abs(m.cins.y - m.medeni.y) < 2 && m.medeni.alt <= m.gorev.y, JSON.stringify(m));
        else ok('Pencere (<360px): kimlik alanları Ad ile Görev arasında ALT ALTA, tam genişlik', m.ad.alt <= m.tc.y && m.tc.alt <= m.dogum.y && m.dogum.alt <= m.cins.y && m.cins.alt <= m.medeni.y && m.medeni.alt <= m.gorev.y && m.tc.sag <= m.vw && m.medeni.sag <= m.vw, JSON.stringify(m));
        ok('Pencere: ön-dolu (TC, 1990-12-31, K, bosanmis)', m.tc.v === TC1 && m.dogum.v === '1990-12-31' && m.cins.v === 'K' && m.medeni.v === 'bosanmis', JSON.stringify([m.tc.v, m.dogum.v, m.cins.v, m.medeni.v]));
        ok('Pencere ekran içinde; alanlar ≥ 40px' + (w < 768 ? ', 16px+ (iOS zoom yok)' : ''), m.pen.y >= -1 && m.pen.alt <= m.vh + 1 && m.pen.x >= -1 && m.pen.sag <= m.vw + 1 && m.tc.h >= 40 && m.dogum.h >= 40 && m.cins.h >= 40 && (w >= 768 || (m.tc.f >= 16 && m.dogum.f >= 16 && m.cins.f >= 16)), JSON.stringify(m));
        await p.evaluate(() => document.getElementById('pgPenTamam').scrollIntoView({ block: 'nearest' }));
        const tmGor = await p.evaluate(() => { const r = document.getElementById('pgPenTamam').getBoundingClientRect(); const e = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2); return r.bottom <= innerHeight + 1 && !!e && (e.id === 'pgPenTamam' || !!e.closest('#pgPenTamam')); });
        ok('Pencere: Kaydet düğmesi görünür ve tıklanabilir (gerekirse pencere kaydırılır)', tmGor);
        if (process.env.PGK_SHOT) await p.screenshot({ path: path.join(process.env.PGK_SHOT, `pencere_${w}.png`) });
        await p.fill('#pgTc', '12345'); posts.length = 0;
        await p.click('#pgPenTamam'); await p.waitForTimeout(350);
        const hataMetin = await p.evaluate(() => { const e = document.getElementById('pgPenHata'); return e && !e.hidden ? e.textContent : ''; });
        ok('İstemci: 11 haneden kısa TC → uyarı, istek GİTMEZ', posts.length === 0 && /11 haneli/.test(hataMetin), hataMetin);
        await p.fill('#pgTc', TC1); await p.fill('#pgDogum', '1991-01-01'); await p.selectOption('#pgMedeni', 'evli'); posts.length = 0;
        await p.click('#pgPenTamam'); await p.waitForTimeout(500);
        ok('Kaydet yükü: kisi_duzenle + tc + dogum_tarihi (ISO) + cinsiyet + medeni_hal', posts.length >= 1 && posts[0].action === 'kisi_duzenle' && posts[0].tc === TC1 && posts[0].dogum_tarihi === '1991-01-01' && posts[0].cinsiyet === 'K' && posts[0].medeni_hal === 'evli', JSON.stringify(posts[0]));

        // Kişi ekle → boş alanlar, yükte boş kimlik
        await p.goto(KOK + '?sekme=giris&gorunum=kisiler&ay=' + ay); await p.waitForTimeout(400);
        await p.evaluate(() => document.querySelector('[data-pg-kisi-ekle]').click()); await p.waitForTimeout(450);
        ok('Kişi ekle: kimlik alanları boş', (await p.evaluate(() => ['pgTc', 'pgDogum', 'pgCinsiyet', 'pgMedeni'].map(i => document.getElementById(i).value).join(''))) === '');
        await p.fill('#pgAd', 'Örnek Kişi N'); await p.selectOption('#pgCinsiyet', 'E'); posts.length = 0;
        await p.click('#pgPenTamam'); await p.waitForTimeout(500);
        ok("Kişi ekle yükü: kisi_ekle + cinsiyet E + tc ''", posts.length >= 1 && posts[0].action === 'kisi_ekle' && posts[0].cinsiyet === 'E' && posts[0].tc === '' && posts[0].dogum_tarihi === '', JSON.stringify(posts[0]));

        // Excel penceresi: güncelleme listesi / boş şablon + önizleme
        await p.goto(KOK + '?sekme=giris&gorunum=kisiler&ay=' + ay); await p.waitForTimeout(400);
        await p.evaluate(() => document.querySelector('[data-pk-excel-ac]').click()); await p.waitForTimeout(400);
        const x = await p.evaluate(() => {
            const a = s => { const e = document.querySelector(s); const r = e.getBoundingClientRect(); return { t: e.textContent.trim(), href: e.getAttribute('href'), gor: r.width > 0 && r.right <= innerWidth + 1 && r.bottom <= innerHeight + 1 }; };
            return { baslik: document.getElementById('pkExcelBaslik').textContent, gl: a('[data-pk-guncelleme]'), sb: a('[data-pk-sablon]'), dugme: document.getElementById('pkExcelEkle').textContent };
        });
        ok('Excel penceresi: başlık «Excel\'den ekle / güncelle»; «⬇ Güncelleme listesi» (guncelleme=1) + «⬇ Boş şablon» (sablon=1) görünür', x.baslik === "Excel'den ekle / güncelle" && x.gl.gor && /guncelleme=1/.test(x.gl.href) && x.gl.t === '⬇ Güncelleme listesi' && x.sb.gor && /sablon=1/.test(x.sb.href) && x.sb.t === '⬇ Boş şablon' && x.dugme === 'Kaydet', JSON.stringify(x));
        posts.length = 0;
        await p.setInputFiles('#pkDosya', { name: 'liste.xlsx', mimeType: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', buffer: Buffer.from('PK') }); await p.waitForTimeout(500);
        const o = await p.evaluate(() => ({
            chip: [...document.querySelectorAll('#pkExcelOzet .pk-chip')].map(c => c.textContent.replace(/\s+/g, ' ').trim()).join('|'),
            th: [...document.querySelectorAll('.pk-excel-tablo thead th')].map(t => t.textContent.trim()).join('|'),
            satir: [...document.querySelectorAll('#pkExcelGovde tr')].map(tr => [...tr.children].map(td => td.textContent).join('¦')),
            dugme: document.getElementById('pkExcelEkle').textContent, pasif: document.getElementById('pkExcelEkle').disabled,
            tasma: (() => { const k = document.querySelector('.pk-excel').getBoundingClientRect(); return k.right <= innerWidth + 1 && k.left >= -1; })(),
        }));
        ok('Önizleme çipleri: Toplam 3 · Yeni 1 · Güncellenecek 1 · ID yok 1 · Kimlik hatalı 1', o.chip === 'Toplam 3|Yeni 1|Güncellenecek 1|ID yok 1|Boş 0|Çok uzun 0|Mükerrer 0|Kimlik hatalı 1', o.chip);
        ok('Önizleme sütunları (yönetici): Sıra · ID · Ad Soyad · Görev · IBAN · Çavuş · Kimlik · Durum', o.th === 'Sıra|ID|Ad Soyad|Görev|IBAN|Çavuş|Kimlik|Durum', o.th);
        ok('Önizleme satırları: ID 1 «Güncellenecek: doğum tarihi»; yeni satır ID "—", kimlik hatası «boş eklenir»; 999 «ID bulunamadı»', /^2¦1¦Örnek Kişi A¦Paketçi¦¦¦10000000146 · 01\.01\.1991¦Güncellenecek: doğum tarihi$/.test(o.satir[0]) && /^3¦—¦Örnek Kişi Yeni¦¦¦¦hatalı: TC Kimlik No \(boş eklenir\)¦Eklenecek$/.test(o.satir[1]) && /^4¦999¦Örnek Kişi Hayalet¦.*¦ID bulunamadı$/.test(o.satir[2]), JSON.stringify(o.satir));
        ok('Düğme «Kaydet (1 ekle, 1 güncelle)» AKTİF; pencere ekran içinde', o.dugme === 'Kaydet (1 ekle, 1 güncelle)' && !o.pasif && o.tasma, JSON.stringify(o));
        posts.length = 0;
        await p.click('#pkExcelEkle'); await p.waitForTimeout(500);
        const sn = await p.evaluate(() => document.getElementById('pkExcelSonuc').textContent);
        ok('Kaydet: excel_ekle (multipart); sonuç «1 kişi eklendi, 1 kişi güncellendi, 1 satır atlandı»', posts.length === 1 && posts[0].action === 'excel_ekle' && /^1 kişi eklendi, 1 kişi güncellendi, 1 satır atlandı/.test(sn), sn + JSON.stringify(posts));

        // Puantaj ızgarası: kimlik YOK, ızgaradan düzenle yükünde kimlik alanı YOK
        await p.goto(KOK + '?sekme=giris&ay=' + ay); await p.waitForTimeout(450);
        const gz = await p.evaluate(() => ({ alan: !!document.getElementById('pgTc'), metin: document.body.innerText, data: !!document.querySelector('[data-tc]'), yazdir: !!document.querySelector('a.pk-yazdir') }));
        ok('Puantaj ızgarası: TC alanı / değeri / data-tc YOK; Kişiler Yazdır düğmesi YOK', !gz.alan && !gz.data && !gz.metin.includes(TC1) && !gz.metin.includes('31.12.1990') && !gz.yazdir);
        await p.evaluate(() => document.querySelector('button.pg-uc[data-pg-kisi="1"]').click()); await p.waitForTimeout(250);
        await p.evaluate(() => document.querySelector('[data-pg-islem="duzenle"]').click()); await p.waitForTimeout(450);
        posts.length = 0;
        await p.click('#pgPenTamam'); await p.waitForTimeout(500);
        ok('Izgaradan düzenle yükü: kimlik ALANLARI YOK (sunucuda değişmez)', posts.length >= 1 && posts[0].action === 'kisi_duzenle' && !('tc' in posts[0]) && !('dogum_tarihi' in posts[0]) && !('cinsiyet' in posts[0]) && !('medeni_hal' in posts[0]), JSON.stringify(posts[0]));

        ok('JS/konsol hatası yok', jsHata.length === 0, jsHata.join(' | '));
        await ctx.close();
    }
    await b.close(); srv.close();
    console.log(sonuc.hata === 0 ? `\nTüm kontroller geçti.  (geçen ${sonuc.ok})` : `\n${sonuc.hata} HATA  (geçen ${sonuc.ok})`);
    process.exit(sonuc.hata === 0 ? 0 : 1);
})().catch(e => { console.error(e); process.exit(2); });
