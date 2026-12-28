// =========================================================
// scripts/sebo_duzeltme_ui_smoke.js — v701: Kayıt Düzenle'de SEBO başlık alanları (yazarak seçme + Güncelle ile gönderilen değerler)
//   node scripts/sebo_duzeltme_ui_smoke.js   (örnek veri: yukleme_dugme_v686_smoke.php; istek yakalanır, sunucuya gitmez)
// =========================================================
'use strict';
const { chromium } = require('playwright');
const { execFileSync } = require('child_process');
const fs = require('fs'), os = require('os'), path = require('path');
const kok = path.resolve(__dirname, '..');
const dizin = fs.mkdtempSync(path.join(os.tmpdir(), 'sebo-duzeltme-'));
const env = Object.assign({}, process.env, { CARI_E2E_DB: path.join(dizin, 'v.sqlite') });
let gecti = 0, kaldi = 0;
const ok = (ad, kosul, ek) => { kosul ? gecti++ : kaldi++; console.log((kosul ? 'PASS ' : 'FAIL ') + ad + (kosul || ek === undefined ? '' : ' :: ' + JSON.stringify(ek))); };

(async () => {
  execFileSync('php', [path.join(__dirname, 'yukleme_dugme_v686_smoke.php')], { env, stdio: 'ignore' });
  const id = execFileSync('php', ['-r', `$d = new PDO('sqlite:' . getenv('CARI_E2E_DB'));
    $d->exec("UPDATE sebo_gonderim_ayar SET deger = '1' WHERE anahtar = 'duzeltme_acik'");
    $id = (int)$d->query('SELECT loading_record_id FROM sebo_yukleme_kayit WHERE sebo_ref = 904')->fetchColumn();
    $d->exec("UPDATE loading_records SET locked_at = NULL, locked_by = NULL, durum = '' WHERE id = $id");
    $s = $d->prepare("INSERT INTO sebo_kartlar (tur, sebo_anahtar, sebo_ref, kod, ad) VALUES ('cari', ?, ?, '', ?)");
    foreach (['AKDENİZ LOJİSTİK LTD ŞTİ', 'IĞDIR NAKLİYAT', 'ÖZ ÇINAR TAŞIMACILIK'] as $i => $a) $s->execute([(string)(80 + $i), 80 + $i, $a]);
    echo $id;`], { env }).toString().trim();
  execFileSync('php', [path.join(__dirname, 'tasarim_render.php'), dizin, 'record_edit.php', JSON.stringify({ id })], { env, stdio: 'ignore' });
  const html = fs.readFileSync(path.join(dizin, `record_edit_id_${id}.html`), 'utf8').replace(/<base href="[^"]*">/, '<base href="http://test.yerel/">');
  const b = await chromium.launch();
  for (const [w, h] of [[390, 844], [1280, 900]]) {
    const p = await b.newPage({ viewport: { width: w, height: h } });
    p.setDefaultTimeout(5000);
    const hatalar = []; let govde = null;
    p.on('pageerror', e => hatalar.push(e.message));
    await p.route('**/*', r => {
      const u = new URL(r.request().url());
      if (u.pathname === '/sayfa') return r.fulfill({ contentType: 'text/html; charset=utf-8', body: html });
      if (r.request().method() === 'POST') { govde = new URLSearchParams(r.request().postData()); return r.fulfill({ contentType: 'text/html', body: 'tamam' }); }
      const yerel = path.join(kok, u.pathname);
      return u.pathname.startsWith('/assets/') && fs.existsSync(yerel) ? r.fulfill({ path: yerel }) : r.abort();
    });
    await p.goto('http://test.yerel/sayfa');
    const nk = p.locator('.arama-secim:has(select[name="sebo_yeni[nakliyatci_ref]"]) .arama-kutu');
    ok(`${w}: nakliye şirketi yazarak seçilen kutu, kayıttaki ad yazılı`, (await nk.inputValue()) === 'ORNEK NAKLIYAT', await nk.inputValue());
    await nk.click(); await nk.fill('igdir');
    const secenek = p.locator('.arama-secim:has(select[name="sebo_yeni[nakliyatci_ref]"]) .arama-liste li');
    ok(`${w}: Türkçe harfe takılmadan süzer`, (await secenek.allTextContents()).join() === 'IĞDIR NAKLİYAT', await secenek.allTextContents());
    await nk.press('Enter');
    await p.waitForTimeout(200);
    ok(`${w}: Enter seçer, liste kapanır, form GÖNDERİLMEZ`, govde === null && p.url().endsWith('/sayfa') && (await nk.inputValue()) === 'IĞDIR NAKLİYAT' && !(await secenek.first().isVisible()));
    await p.fill('input[name="sebo_yeni[sofor]"]', '');
    await p.type('input[name="sebo_yeni[sofor]"]', 'ali ışık');
    const kutular = await p.evaluate(() => [...document.querySelectorAll('.ypsf-baslik .grid label')].map(l => { const k = l.querySelector('.arama-kutu, input:not([type=hidden]), textarea').getBoundingClientRect(); return [l.innerText.trim().split('\n')[0], Math.round(k.height), k.right <= innerWidth]; }));
    const boylar = kutular.map(k => k[1]);
    ok(`${w}: bütün kutular aynı boyda ve ekranın içinde`, Math.max(...boylar) - Math.min(...boylar) <= 2 && kutular.every(k => k[2]), kutular);
    if (w < 768) ok(`${w}: kutularda yazı en az 16px`, await p.evaluate(() => [...document.querySelectorAll('.ypsf-baslik [data-sebo-yaz], .ypsf-baslik .arama-kutu')].filter(e => e.offsetParent).every(e => parseFloat(getComputedStyle(e).fontSize) >= 16)));
    await p.locator('.page-head button[type=submit]').click();
    await p.waitForLoadState();
    ok(`${w}: Güncelle: yeni ve açılıştaki değerler birlikte gider`, govde && govde.get('sebo_yeni[nakliyatci_ref]') === '81' && govde.get('sebo_eski[nakliyatci_ref]') === '13'
      && govde.get('sebo_yeni[sofor]') === 'ALİ IŞIK' && govde.get('sebo_yeni[plaka]') === govde.get('sebo_eski[plaka]') && govde.get('sebo_yeni[cari_ref]') === govde.get('sebo_eski[cari_ref]'), govde && [...govde.entries()].filter(e => e[0].startsWith('sebo')));
    ok(`${w}: JS hatası yok`, hatalar.length === 0, hatalar);
    await p.close();
  }
  await b.close();
  fs.rmSync(dizin, { recursive: true, force: true });
  console.log(`\n${gecti} geçti, ${kaldi} kaldı`);
  process.exit(kaldi ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
