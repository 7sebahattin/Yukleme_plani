// =========================================================
// scripts/yukleme_sebo_esitle_v742_smoke.js — v742: araç yükleme fişi (Yükleme Planı) tarayıcıda
//   node scripts/yukleme_sebo_esitle_v742_smoke.js   (örnek veri: yukleme_sebo_esitle_v742_smoke.php; sayfa: tasarim_render.php;
//   Kaydet ve pencere API'si yakalanır, sunucuya gitmez)
// Kapsam: kartta ✓ yok, seçim kutusu var · Seçilenleri Çıkar fiş fiş çıkarır · Tümünü Çıkar · Toplu Düzenle SEBO satırı
//   (Palet Fişi … Net), gizli Size / Depo / Cinsi ve Raporlandı Kaydet'te aynen gider · palet penceresinde Depo yok ·
//   Palet Fişinden Yükle: sütun süzgeçleri, Tümünü seç yalnız görünenleri işaretler · JS hatası yok.
// =========================================================
'use strict';
const { chromium } = require('playwright');
const { execFileSync } = require('child_process');
const fs = require('fs'), os = require('os'), path = require('path');
const kok = path.resolve(__dirname, '..');
const dizin = fs.mkdtempSync(path.join(os.tmpdir(), 'yk-v742-'));
const env = Object.assign({}, process.env, { CARI_E2E_DB: path.join(dizin, 'v.sqlite') });
let gecti = 0, kaldi = 0;
const ok = (ad, kosul, ek) => { kosul ? gecti++ : kaldi++; console.log((kosul ? 'PASS ' : 'FAIL ') + ad + (kosul || ek === undefined ? '' : ' :: ' + JSON.stringify(ek))); };

const ADAY = [
  { id: 101, belge_no: '2001', tarih: '2026-12-20', parti_no: 'A-1', firma: 'ALFA TARIM', urun: 'NAR', kasa_adi: 'PLASTİK KASA', palet_adi: 'EURO PALET', palet: 2, kasa: 120, brut: 1800, net: 1534, depo: 'MERKEZ DEPO' },
  { id: 102, belge_no: '2002', tarih: '2026-12-20', parti_no: 'B-1', firma: 'BETA İHRACAT', urun: 'NAR', kasa_adi: 'PLASTİK KASA', palet_adi: 'EURO PALET', palet: 1, kasa: 60, brut: 900, net: 767, depo: 'YAN DEPO' },
  { id: 103, belge_no: '2003', tarih: '2026-12-21', parti_no: 'A-2', firma: 'ALFA TARIM', urun: 'LİMON', kasa_adi: 'KARTON', palet_adi: 'EURO PALET', palet: 1, kasa: 80, brut: 1100, net: 950, depo: 'MERKEZ DEPO' },
];

(async () => {
  execFileSync('php', [path.join(__dirname, 'yukleme_sebo_esitle_v742_smoke.php')], { env, stdio: 'ignore' });
  execFileSync('php', [path.join(__dirname, 'tasarim_render.php'), dizin, 'record_edit.php', '{"id":"4"}'], { env, stdio: 'ignore' });
  const html = fs.readFileSync(path.join(dizin, 'record_edit_id_4.html'), 'utf8').replace(/<base href="[^"]*">/, '<base href="http://test.yerel/">');
  const b = await chromium.launch();
  const ac = async () => {
    const p = await b.newPage({ viewport: { width: 1440, height: 900 } });
    p.setDefaultTimeout(5000);
    p.gonderilen = null; p.hatalar = []; p.sorular = [];
    p.on('pageerror', e => p.hatalar.push(e.message));
    p.on('dialog', d => { p.sorular.push(d.message()); d.accept(); });
    await p.route('**/*', r => {
      const u = new URL(r.request().url());
      if (u.pathname === '/sayfa') return r.fulfill({ contentType: 'text/html; charset=utf-8', body: html });
      if (u.pathname.endsWith('record_edit.php') && r.request().method() === 'POST') { p.gonderilen = r.request().postData() || ''; return r.fulfill({ contentType: 'text/html; charset=utf-8', body: '<p id="tamam">kaydedildi</p>' }); }
      if (u.pathname.endsWith('api_yukleme_palet_fisleri.php')) return r.fulfill({ contentType: 'application/json', body: JSON.stringify({ ok: true, fisler: ADAY, sinir: false }) });
      const yerel = path.join(kok, u.pathname);
      return u.pathname.startsWith('/assets/') && fs.existsSync(yerel) ? r.fulfill({ path: yerel }) : r.abort();
    });
    await p.goto('http://test.yerel/sayfa');
    await p.waitForSelector('.pallet-card');
    return p;
  };

  // 1) Kartlar, seçerek çıkarma, Toplu Düzenle, Kaydet
  let p = await ac();
  ok('sayfa açılır: 2 fiş, 4 palet kartı', await p.locator('.pallet-card').count() === 4, await p.locator('.pallet-card').count());
  ok('kartta Raporla ✓ yok, her kartta seçim kutusu var', await p.locator('.pc-isle-btn').count() === 0 && await p.locator('.pc-sec-cb').count() === 4 && await p.locator('#topluIsleBtn').count() === 0);
  ok('Seçilenleri Çıkar başta kapalı, Tümünü Çıkar açık', await p.locator('#seciliCikarBtn').isDisabled() && !(await p.locator('#tumunuCikarBtn').isDisabled()));
  await p.locator('.pc-sec-cb').nth(2).check();
  ok('bir paleti seçince aynı fişin öteki paleti de seçilir; düğme sayıyı yazar', await p.locator('.pc-sec-cb:checked').count() === 2 && /\(1\)/.test(await p.locator('#seciliCikarBtn').textContent()) && !(await p.locator('#seciliCikarBtn').isDisabled()));
  await p.locator('#seciliCikarBtn').click();
  ok('Seçilenleri Çıkar: onay sorulur (fiş ve palet sayısıyla), o fişin 2 paleti kartlardan düşer', /^1 palet fişi \(2 palet\) yüklemeden çıkarılsın mı\? Kaydet'e basınca/.test(p.sorular[0] || '') && await p.locator('.pallet-card').count() === 2 && await p.locator('#seciliCikarBtn').isDisabled(), p.sorular);
  await p.locator('.pallet-card').first().click();
  ok('palet penceresinde Depo kutusu görünmez', await p.locator('#pmOverlay').isVisible() && !(await p.locator('#pmDepo').locator('xpath=ancestor::*[contains(@class,"pm-label")][1]').isVisible()));
  await p.locator('#pmCancel').click();
  await p.locator('#topluAcBtn').click();
  const basliklar = (await p.locator('table:has(#topluTbody) thead th').allTextContents()).map(x => x.trim());
  ok('Toplu Düzenle sütunları: Palet Fişi, Ürün, Kasa Cinsi, Palet Tipi, Kasa Adeti, Brüt KG, Dara, Net', JSON.stringify(basliklar) === JSON.stringify(['#', 'Palet Fişi', 'Ürün', 'Kasa Cinsi', 'Palet Tipi', 'Kasa Adeti', 'Brüt KG', 'Dara', 'Net', '']), basliklar);
  const satir = p.locator('#topluTbody tr').first();
  const gorunen = await satir.locator('td').evaluateAll(tds => tds.filter(td => td.offsetParent !== null).length);
  ok('satırda görünen hücre sayısı başlıkla aynı; Size / Depo / Cinsi / palet sayısı görünmez', gorunen === 10 && await satir.locator('[data-key=size]').count() === 1 && !(await satir.locator('[data-key=size]').isVisible()) && !(await satir.locator('[data-key=depo]').isVisible()), gorunen);
  ok('Palet Fişi hücresi palet fişinin belge numarası (salt okunur)', (await satir.locator('td.tp-fis').textContent()).trim() === 'PF-1-1');
  await satir.locator('[data-key=brut_kg]').fill('950');
  await p.locator('#topluListeyeEkle').click();
  ok('Toplu Düzenle kaydı kartı günceller', (await p.locator('.pallet-card').first().textContent()).includes('950'));
  await p.locator('.form-foot button[type=submit]').click();
  await p.waitForSelector('#tamam');
  const q = new URLSearchParams(p.gonderilen || '');
  ok('Kaydet: yalnız kalan fiş gider', JSON.stringify(q.getAll('palet_fisleri[]')) === '["1"]', q.getAll('palet_fisleri[]'));
  ok('Kaydet: gizli Size, Depo, Cinsi ve Raporlandı aynen gider', q.get('pallets[1][size]') === '6-7' && q.get('pallets[1][depo]') === 'YAN DEPO' && q.get('pallets[1][urun_cesidi]') === 'HİCAZ' && q.get('pallets[1][islendi]') === '1' && q.get('pallets[1][brut_kg]') === '950',
    Object.fromEntries([...q.entries()].filter(([k]) => k.startsWith('pallets[1]'))));
  ok('Kaydet: SEBO\'da olmayan 10 alan gönderilmez', ['bolge', 'alici', 'urun', 'urun_cesidi', 'urun_sahibi_id', 'brand', 'gumruk', 'casus_no', 'ulasim', 'gidecek_ulke'].every(k => !q.has(k)), [...q.keys()].filter(k => !k.startsWith('pallets')));
  ok('JS hatası yok (1)', p.hatalar.length === 0, p.hatalar);
  await p.close();

  // 2) Tümünü Çıkar
  p = await ac();
  await p.locator('#tumunuCikarBtn').click();
  ok('Tümünü Çıkar: onay 2 fiş / 4 palet, kartlar boşalır, düğmeler kapanır', /^2 palet fişi \(4 palet\) yüklemeden çıkarılsın mı\? Yüklemede hiç palet fişi kalmayacak\./.test(p.sorular[0] || '') && await p.locator('.pallet-card').count() === 0 && await p.locator('#pcEmpty').isVisible() && await p.locator('#tumunuCikarBtn').isDisabled(), p.sorular);
  await p.locator('.form-foot button[type=submit]').click();
  await p.waitForTimeout(300);
  ok('v744: hepsi çıkarılıp Kaydet: sayfa fiş ekleyin uyarısını verir, kayıt gönderilmez', /en az bir palet fişi alınmalıdır/.test(p.sorular[1] || '') && p.gonderilen === null, p.sorular);
  ok('JS hatası yok (2)', p.hatalar.length === 0, p.hatalar);
  await p.close();

  // 3) Palet Fişinden Yükle: sütun süzgeçleri
  p = await ac();
  await p.locator('#pfYukleBtn').click();
  await p.waitForSelector('#pfsGovde input.pfs-cb');
  const gor = () => p.locator('#pfsGovde tr:not([hidden]) input.pfs-cb').count();
  ok('pencere 3 fişi listeler, her sütunda süz kutusu', await gor() === 3 && await p.locator('#pfsSuzSatir input[data-pfs-suz]').count() === 12);
  await p.locator('#pfsSuzSatir input[data-pfs-suz="4"]').fill('alfa');
  ok('Firma süzgeci (küçük harf, Türkçe) 2 fiş bırakır', await gor() === 2 && await p.locator('#pfsSuzTemizle').isVisible());
  await p.locator('#pfsSuzSatir input[data-pfs-suz="5"]').fill('limon');
  ok('iki süzgeç birlikte: Firma + Ürün → 1 fiş', await gor() === 1);
  await p.locator('#pfsSuzSatir input[data-pfs-suz="5"]').fill('');
  await p.locator('#pfsHepsi').check();
  ok('Tümünü seç yalnız görünen 2 fişi işaretler', await p.locator('#pfsGovde input.pfs-cb:checked').count() === 2 && /Seç \(2\)/.test(await p.locator('#pfsSec').textContent()));
  await p.locator('#pfsSuzSatir input[data-pfs-suz="11"]').fill('1.534');
  ok('sayı süzgeci noktasız da tutar (1.534 → 1534)', await gor() === 1);
  await p.locator('#pfsSuzTemizle').click();
  ok('temizle: bütün fişler yeniden görünür, seçim kalır', await gor() === 3 && await p.locator('#pfsGovde input.pfs-cb:checked').count() === 2 && !(await p.locator('#pfsSuzTemizle').isVisible()));
  ok('JS hatası yok (3)', p.hatalar.length === 0, p.hatalar);
  await p.close();

  await b.close();
  fs.rmSync(dizin, { recursive: true, force: true });
  console.log(`\n${gecti} geçti, ${kaldi} kaldı`);
  process.exit(kaldi ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
