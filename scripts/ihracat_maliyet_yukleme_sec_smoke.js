// =========================================================
// scripts/ihracat_maliyet_yukleme_sec_smoke.js — İhracat ve Maliyet › Ekle (F2) › "Yükleme seç" penceresi tarayıcı testi
//   Pencere ve satırlar gerçek PHP'den (config/ihracat_maliyet_yukleme_sec.php), betik ve CSS gerçek dosyalardan gelir.
//   Kapsam: F2 ve düğme açar, en yeni satır altta ve seçili, ok tuşları, süzgeç, boş liste, hata yanıtı,
//   Enter / çift tık / Seç taslaksız yüklemede tek POST, taslağı olan yüklemede taslağa gidiş, telefon kart düzeni.
//   node scripts/ihracat_maliyet_yukleme_sec_smoke.js  → çıkış 0 = geçti (Playwright yoksa ATLANDI).
// =========================================================
'use strict';
const http = require('http'), fs = require('fs'), path = require('path'), { execFileSync } = require('child_process');
let pw;
try { pw = require(process.env.PW_PATH || 'playwright'); }
catch (e) {
  try { pw = require('/opt/node-tools/node_modules/playwright'); }
  catch (e2) {
    try { pw = require('/opt/node22/lib/node_modules/playwright'); }
    catch (e3) { console.log('Playwright bulunamadi — test ATLANDI (hata degil).'); process.exit(0); }
  }
}

const ROOT = path.resolve(__dirname, '..');
let fail = 0, n = 0;
const ok = (ad, k, ip) => { n++; if (!k) fail++; console.log(ad.padEnd(100) + (k ? 'OK' : '*** FAIL' + (ip !== undefined ? '\n    → ' + ip : ''))); };

// Pencere + satırlar PHP'den: 40 yükleme (ref 1..40, eski → yeni), 38'in yarım kalan faturası var
const php = JSON.parse(execFileSync('php', ['-d', 'display_errors=stderr', '-r', `
  require 'config/helpers.php'; require 'config/sebo_kopru_core.php'; require 'config/ihracat_maliyet_core.php'; require 'config/ihracat_maliyet_liste.php';
  $c = ['cari' => ['91' => ['ad' => 'ALPHA MEYVE LTD', 'kod' => 'A']], 'depo' => ['1' => ['ad' => 'MERKEZ', 'kod' => 'M']], 'sube' => []];
  $satir = [];
  for ($i = 1; $i <= 40; $i++) {
    $r = ['sebo_ref' => $i, 'tarih' => '2026-12-' . sprintf('%02d', min(28, $i)), 'belge_no' => 5000 + $i, 'parti_no' => 'P' . $i, 'cari_ref' => 91, 'nakliyatci_ref' => null,
      'sofor' => 'AHMET YILMAZ', 'plaka' => '34 ABC ' . $i, 'dorse' => '07 DRS 1', 'depo_ref' => 1, 'sube_ref' => null, 'user_name' => '', 'aciklama' => '',
      'palet' => 20, 'adet' => 900, 'darali' => 21000, 'dara' => 1000, 'safi' => 20000, 'taslak_id' => $i === 38 ? 7 : null];
    $satir[$i] = im_yukleme_sec_satirlar([$r], $c, fn($v) => date('d.m.Y', strtotime((string)$v)), fn($v) => (string)(int)$v);
  }
  echo json_encode(['pencere' => im_yukleme_sec_pencere('<input type="hidden" name="csrf" value="tok">'), 'satir' => $satir], JSON_UNESCAPED_UNICODE);
`], { cwd: ROOT, encoding: 'utf8' }));

let kip = 'normal', istekler = [], postlar = [], sonrakiGecikme = 0;
const sayfa = `<!doctype html><html lang="tr"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<link rel="stylesheet" href="/assets/style.css"><link rel="stylesheet" href="/assets/palet-fisleri.css"><link rel="stylesheet" href="/assets/ihracat_maliyet.css">
<section class="pf-page im-pf-page"><a href="?sekme=yuklemeler" id="imAddBtn" class="pf-tb pf-tb-ekle" data-yukleme-sec>＋ F2 Ekle</a></section>
${php.pencere}<script src="/assets/ihracat-maliyet-yukleme-sec.js"></script></html>`;

(async () => {
  const srv = http.createServer((rq, rs) => {
    const u = new URL(rq.url, 'http://x');
    if (u.pathname.startsWith('/assets/')) {
      const f = path.join(ROOT, u.pathname);
      if (!fs.existsSync(f)) { rs.writeHead(404); return rs.end(); }
      rs.writeHead(200, { 'Content-Type': f.endsWith('.css') ? 'text/css' : 'application/javascript' });
      return rs.end(fs.readFileSync(f));
    }
    const html = (g) => { rs.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' }); rs.end(g); };
    if (rq.method === 'POST') {
      let g = ''; rq.on('data', c => g += c);
      rq.on('end', () => { postlar.push(u.pathname + '?' + g); setTimeout(() => html('<!doctype html><body id="hedef">fatura</body>'), sonrakiGecikme); });
      return;
    }
    if (u.searchParams.get('secim') === '1') {
      istekler.push(u.search);
      rs.writeHead(200, { 'Content-Type': 'application/json' });
      if (kip === 'hata') return rs.end(JSON.stringify({ ok: false, mesaj: 'Maliyet tanımları henüz gelmedi.' }));
      const b = u.searchParams.get('belge') || '';
      const l = Object.keys(php.satir).filter(i => String(5000 + Number(i)).includes(b));
      return rs.end(JSON.stringify({ ok: true, say: l.length, sinir: 0, html: l.map(i => php.satir[i]).join('') }));
    }
    if (u.searchParams.has('taslak')) return html('<!doctype html><body id="hedef">' + u.search + '</body>');
    html(sayfa);
  });
  await new Promise(r => srv.listen(0, '127.0.0.1', r));
  const base = 'http://127.0.0.1:' + srv.address().port + '/ihracat_maliyet.php';
  const b = await pw.chromium.launch(), p = await b.newPage({ viewport: { width: 1280, height: 800 } }), hatalar = [];
  p.on('pageerror', e => hatalar.push(String(e)));
  const secili = () => p.evaluate(() => document.querySelector('#imysGovde tr.pf-row-selected')?.dataset.ref || '');
  const ac = async () => { await p.goto(base); await p.click('#imAddBtn'); await p.waitForSelector('#imysGovde tr'); };

  try {
    // 1. Açılış
    await ac();
    const a = await p.evaluate(() => {
      const d = document.getElementById('imysDialog'), k = document.getElementById('imysKap'), r = d.getBoundingClientRect();
      const s = document.querySelector('#imysGovde tr.pf-row-selected').getBoundingClientRect(), kr = k.getBoundingClientRect();
      return { acik: d.open, url: location.search, satir: document.querySelectorAll('#imysGovde tr').length, ilk: document.querySelector('#imysGovde tr').dataset.ref, say: document.getElementById('imysSay').textContent,
        icinde: r.top >= 0 && r.bottom <= innerHeight && r.left >= 0 && r.right <= innerWidth, gorunur: s.top >= kr.top - 1 && s.bottom <= kr.bottom + 1, odak: document.activeElement.id };
    });
    ok('Ekle düğmesi sayfadan ayrılmadan pencereyi açar, pencere ekrana sığar', a.acik && a.url === '' && a.icinde, JSON.stringify(a));
    ok('eski üstte, en yeni altta; en yeni satır seçili ve görünür', a.satir === 40 && a.ilk === '1' && await secili() === '40' && a.gorunur && a.say === '40 yükleme' && a.odak === 'imysKap', JSON.stringify(a));

    // 2. Klavye
    await p.keyboard.press('ArrowUp'); await p.keyboard.press('ArrowUp'); await p.keyboard.press('ArrowUp');
    const s37 = await secili();
    await p.keyboard.press('Home'); const s1 = await secili();
    await p.keyboard.press('End'); const s40 = await secili();
    ok('ok tuşları, Home ve End seçimi taşır', s37 === '37' && s1 === '1' && s40 === '40', [s37, s1, s40].join());

    // 3. Süzgeç: kutuda Enter getirir, fatura açmaz
    await p.fill('#imysSuz [name="belge"]', '5012');
    await p.press('#imysSuz [name="belge"]', 'Enter');
    await p.waitForFunction(() => document.querySelectorAll('#imysGovde tr').length === 1);
    ok('Belge No kutusunda Enter listeyi süzer, fatura açmaz', await secili() === '12' && postlar.length === 0 && istekler[istekler.length - 1].includes('belge=5012'), istekler.join(' '));
    await p.fill('#imysSuz [name="belge"]', 'yok');
    await p.click('#imysSuz .pf-getir');
    await p.waitForFunction(() => !document.getElementById('imysBos').hidden && document.getElementById('imysBos').textContent.includes('yükleme yok'));
    ok('sonuç yoksa açıklama yazar, Seç kapalı', await p.evaluate(() => document.getElementById('imysSec').disabled));

    // 4. Enter: taslaksız yükleme → tek POST
    await ac();
    sonrakiGecikme = 300;
    await p.keyboard.press('Enter'); await p.keyboard.press('Enter').catch(() => {});
    await p.waitForSelector('#hedef');
    ok('Enter seçili yüklemenin faturasını açar; ikinci basış ikinci kez göndermez', postlar.length === 1
      && postlar[0].startsWith('/sebo_fatura_hazirla_kaydet.php?') && /islem=olustur/.test(postlar[0]) && /yukleme_ref=40(&|$)/.test(postlar[0]) && /csrf=tok/.test(postlar[0]), postlar.join(' '));
    sonrakiGecikme = 0;

    // 5. Tek tık yalnız seçer; çift tık açar; Seç düğmesi açar
    await ac(); postlar = [];
    await p.click('#imysGovde tr[data-ref="36"] td[data-col="cari"]');
    ok('tek tık yalnız seçer', await secili() === '36' && postlar.length === 0);
    await p.click('#imysSec'); await p.waitForSelector('#hedef');
    ok('Seç düğmesi seçili yüklemeyi açar', postlar.length === 1 && /yukleme_ref=36(&|$)/.test(postlar[0]), postlar.join(' '));
    await ac(); postlar = [];
    await p.dblclick('#imysGovde tr[data-ref="35"] td[data-col="cari"]'); await p.waitForSelector('#hedef');
    ok('çift tık açar', postlar.length === 1 && /yukleme_ref=35(&|$)/.test(postlar[0]), postlar.join(' '));

    // 6. Yarım kalan fatura
    await ac(); postlar = [];
    ok('yarım kalan fatura listede işaretli', await p.evaluate(() => document.querySelector('#imysGovde tr[data-ref="38"] .imys-yarim')?.textContent === 'yarım kaldı' && document.querySelectorAll('.imys-yarim').length === 1));
    await p.dblclick('#imysGovde tr[data-ref="38"] td[data-col="belge_no"]'); await p.waitForURL(/taslak=7/);
    ok('yarım kalan fatura kendi kaydıyla açılır, yenisi yapılmaz', postlar.length === 0, postlar.join(' '));

    // 7. Hata yanıtı + kapatma
    kip = 'hata';
    await p.goto(base); await p.click('#imAddBtn');
    await p.waitForFunction(() => document.getElementById('imysBos').textContent.includes('henüz gelmedi'));
    await p.keyboard.press('Escape');
    ok('sunucu mesajı pencerede yazar; Esc kapatır', await p.evaluate(() => !document.getElementById('imysDialog').open));
    kip = 'normal';

    // 8. Telefon
    await p.setViewportSize({ width: 390, height: 844 });
    await ac(); postlar = [];
    const t = await p.evaluate(() => {
      const k = document.getElementById('imysKap'), ilk = document.querySelector('#imysGovde tr');
      const g = [...document.querySelectorAll('#imysSuz input')].map(i => parseFloat(getComputedStyle(i).fontSize));
      return { ilk: ilk.dataset.ref, ekran: getComputedStyle(ilk).display, tasma: k.scrollWidth - k.clientWidth, yazi: Math.min(...g), sec: getComputedStyle(document.getElementById('imysSec')).display };
    });
    ok('telefonda kart düzeni: en yeni üstte, yatay kaydırma yok, kutular 16px', t.ilk === '40' && t.ekran === 'grid' && t.tasma <= 0 && t.yazi >= 16 && t.sec === 'none', JSON.stringify(t));
    await p.click('#imysGovde tr[data-ref="39"]'); await p.waitForSelector('#hedef');
    ok('telefonda karta dokunmak faturayı açar', postlar.length === 1 && /yukleme_ref=39(&|$)/.test(postlar[0]), postlar.join(' '));
    ok('sayfa hatası yok', hatalar.length === 0, hatalar.join('\n'));
  } catch (e) {
    fail++; console.log('*** FAIL istisna: ' + (e && e.stack || e));
  }
  await b.close(); srv.close();
  console.log(`\n${n - fail} geçti, ${fail} kaldı`);
  process.exit(fail ? 1 : 0);
})();
