// =========================================================
// scripts/ihracat_maliyet_liste_smoke.js — İhracat ve Maliyet Aşama 2 (Liste) tarayıcı testi
//   Gerçek assets/canli-liste.js + assets/ihracat-maliyet-liste.js + assets/palet-fisleri.css + assets/ihracat_maliyet.css.
//   Kapsam: tek tık seçer, çift tık açar, satır içi düğme açmaz, üst sıra (Düzelt · Çoğalt · F3 Sil), ok tuşları + Enter, Bul (sütun seçimi + 3 grup kart hesabı),
//   sütun gizleme (tercih ucu + yeniden yüklemede kalıcılık), F2 (yüklemeler), canlı satır ekleme + kart güncelleme.
//   node scripts/ihracat_maliyet_liste_smoke.js  → çıkış 0 = geçti (Playwright yoksa ATLANDI).
// =========================================================
'use strict';
const http = require('http'), fs = require('fs'), path = require('path');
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
const ok = (ad, k, ip) => { n++; if (!k) fail++; console.log(ad.padEnd(96) + (k ? 'OK' : '*** FAIL' + (ip !== undefined ? '\n    → ' + ip : ''))); };

const KOL = [
  { k: 'tarih', ad: 'Tarih', sayi: false, w: 84 },
  { k: 'belge_no', ad: 'Belge No', sayi: true, w: 84 },
  { k: 'cari', ad: 'Cari', sayi: false, w: 190 },
  { k: 'net', ad: 'Fatura KG', sayi: true, w: 84 },
  { k: 'tl_tutar', ad: 'Tutar (TL)', sayi: true, w: 110 },
  { k: 'maliyet', ad: 'Maliyet (TL)', sayi: true, w: 112 },
  { k: 'kz', ad: 'K/Z (TL)', sayi: true, w: 112 },
];

let satirlar = [
  { id: 'f101', ref: 101, tarih: '25.12.2026', belge: '501', cari: 'ALPHA MEYVE', net: 1000, tl: 40000, mal: 25000, malYok: false, kurYok: false },
  { id: 'f102', ref: 102, tarih: '24.12.2026', belge: '502', cari: 'BETA TARIM',  net: 2000, tl: 60000, mal: 0,     malYok: true,  kurYok: false },
  { id: 'f103', ref: 103, tarih: '23.12.2026', belge: '503', cari: 'GAMMA GIDA',  net: 500,  tl: 0,     mal: 8000,  malYok: false, kurYok: true  },
];
let kayitliTercih = { genislik: {}, sira: KOL.map(c => c.k), gizli: [] };
let sayfali = false, silNeden = '', islemler = [];
let tercihPost = 0, canliIstek = 0;

function ozetHesapla() {
  let fatura = 0, net = 0, tl_tutar = 0, kz_fatura = 0, kz_tutar = 0, kz_maliyet = 0, kz = 0, maliyetsiz = 0, maliyetsiz_tutar = 0, kur_yok = 0, kur_yok_maliyet = 0;
  for (const s of satirlar) {
    fatura++; net += s.net;
    if (s.kurYok) { kur_yok++; kur_yok_maliyet += s.mal; }
    else if (s.malYok) { tl_tutar += s.tl; maliyetsiz++; maliyetsiz_tutar += s.tl; }
    else { tl_tutar += s.tl; kz_fatura++; kz_tutar += s.tl; kz_maliyet += s.mal; kz += s.tl - s.mal; }
  }
  return { sekme: 'faturalar', fatura, net, tl_tutar, kz_fatura, kz_tutar, kz_maliyet, kz, maliyetsiz, maliyetsiz_tutar, kur_yok, kur_yok_maliyet };
}

function govdeHtml() {
  return satirlar.map(s => {
    const kzVal = s.kurYok || s.malYok ? '' : String(s.tl - s.mal);
    const kzDur = s.kurYok ? 'kur_yok' : (s.malYok ? 'maliyet_yok' : 'var');
    return `<tr class="row-link" data-record-id="${s.id}" data-href="/ihracat_maliyet.php?ref=${s.ref}" data-etkin="1" data-net="${s.net}" data-kur-yok="${s.kurYok ? 1 : 0}" data-tl="${s.kurYok ? '' : s.tl}" data-mal-yok="${s.malYok ? 1 : 0}" data-mal="${s.mal}" data-kz-durum="${kzDur}" data-kz="${kzVal}">`
      + `<td class="pf-cell" data-col="tarih" data-value="${s.tarih}">${s.tarih}</td>`
      + `<td class="pf-cell pf-num" data-col="belge_no" data-value="${s.belge}"><a class="row-link-a" href="/ihracat_maliyet.php?ref=${s.ref}">${s.belge}</a></td>`
      + `<td class="pf-cell" data-col="cari" data-value="${s.cari}">${s.cari} <button type="button" class="ic-btn">Düğme</button></td>`
      + `<td class="pf-cell pf-num" data-col="net" data-value="${s.net}">${s.net}</td>`
      + `<td class="pf-cell pf-num" data-col="tl_tutar" data-value="${s.kurYok ? 'kur yok' : s.tl}">${s.kurYok ? 'kur yok' : s.tl}</td>`
      + `<td class="pf-cell pf-num" data-col="maliyet" data-value="${s.malYok ? 'maliyet yok' : s.mal}">${s.malYok ? 'maliyet yok' : s.mal}</td>`
      + `<td class="pf-cell pf-num" data-col="kz" data-value="${kzVal || kzDur}">${kzVal || kzDur}</td></tr>`;
  }).join('');
}

function altHtml() {
  const j = JSON.stringify(ozetHesapla()).replace(/"/g, '&quot;');
  return `<span class="im-canli-ozet" data-im-canli-ozet="${j}" hidden></span>`;
}
function izHesapla() { return 'iz' + satirlar.map(s => s.id + s.tl + s.mal).join('-'); }

function sayfaHtml() {
  const oz = ozetHesapla();
  const konf = {
    sekme: 'faturalar', maliyetCan: true, taslakCan: true, yuklemelerUrl: '/ihracat_maliyet.php?sekme=yuklemeler',
    tercihUrl: '/ihracat_maliyet_tercih.php', tercihSunucu: true, tercih: kayitliTercih,
    anahtar: 'ihracat_maliyet.tablo', lsAnahtar: 'asya.ihracat-maliyet.tablo.test',
    islem: { sil: { islem: 'sebo_iptal', neden: silNeden }, geri_al: { neden: silNeden }, duzelt: true, cogalt: true }, kolonlar: KOL, bulVarsayilan: 'cari', ozet: oz, suz: {}, sayfali,
  };
  return `<!doctype html><meta charset="utf-8">
<link rel="stylesheet" href="/assets/palet-fisleri.css"><link rel="stylesheet" href="/assets/pencere-tasarim.css"><link rel="stylesheet" href="/assets/ihracat_maliyet.css">
<section class="pf-page im-pf-page" id="imPage" data-canli-iz="${izHesapla()}" data-canli-depo="" data-sekme="faturalar" data-csrf="tok">
  <div class="pf-top im-pf-ust"><form method="get" class="pf-filtre" id="imFiltre"><h1 class="im-pf-baslik">İhracat ve Maliyet</h1><label class="pf-f-alan">Başlangıç Tarihi <input type="date" name="bas" value="2026-12-01" data-im-oto></label>
    <div class="pf-tb-grup">${['cogalt', 'sil', 'duzelt', 'bul'].map(d => `<button type="button" class="pf-tb${d === 'bul' ? '' : ' im-tb-satir'}" data-im="${d}">${d}</button>`).join('')}<button type="button" class="pf-tb pf-tb-geri im-tb-satir" data-im="geri_al" hidden>Geri al</button></div></form></div>
  <div id="imOzet" hidden>${[['fatura', oz.fatura], ['net', oz.net], ['tl_tutar', oz.tl_tutar], ['maliyet', oz.kz_maliyet], ['kz', oz.kz]].map(([k, v]) => `<strong data-sum="${k}" data-etiket="${k}">${v}</strong>`).join('')}</div>
  <div class="pf-foot"><span>T.Kayıt: <strong id="imCount">${satirlar.length}</strong><span id="imAlt">${altHtml()}</span></span><span class="pf-filtreler" id="imFiltreler" hidden></span><span id="imKzNot"></span><span id="imStatus"></span></div>
  <div class="pf-table-wrap" id="imWrap" tabindex="0"><table class="pf-table im-pf-table" id="imTable"><thead><tr id="imHead">${KOL.map(c => `<th data-col="${c.k}">${c.ad}</th>`).join('')}</tr></thead><tbody id="imBody">${govdeHtml()}</tbody></table><div id="imEmpty" hidden></div></div>
</section>
<dialog class="pf-dialog pf-bul-dialog" id="imBulDialog"><form id="imBulForm" method="dialog"><h2 id="imBulBaslik"></h2><select id="imBulMod"><option value="icinde">İçinde</option><option value="akilli" selected>Akıllı</option></select><input id="imBulMetin" type="text"><button type="submit" id="imBulTamam">OK</button><button type="button" id="imBulIptal">X</button></form></dialog>
<dialog class="pf-dialog pf-sutun-dialog" id="imSutunDialog"><div id="imSutunListe"></div><button type="button" id="imSutunHepsi">Hepsi</button><button type="button" id="imSutunTamam">Tamam</button><button type="button" id="imSutunKapat">X</button></dialog>
<form method="post" action="sebo_fatura_hazirla_kaydet.php" id="imIslemForm" hidden><input type="hidden" name="csrf" value="tok"><input type="hidden" name="islem"><input type="hidden" name="fatura_ref"><input type="hidden" name="id"><input type="hidden" name="onay"></form>
<script>window.IM_LISTE=${JSON.stringify(konf)};</script>
<script src="/assets/canli-liste.js"></script><script src="/assets/ihracat-maliyet-liste.js"></script>`;
}

(async () => {
  const srv = http.createServer((rq, rs) => {
    const u = new URL(rq.url, 'http://x');
    if (u.pathname.startsWith('/assets/')) {
      const f = path.join(ROOT, u.pathname);
      if (!fs.existsSync(f)) { rs.writeHead(404); return rs.end(); }
      rs.writeHead(200, { 'Content-Type': f.endsWith('.css') ? 'text/css' : 'application/javascript' });
      return rs.end(fs.readFileSync(f));
    }
    if (u.pathname === '/ihracat_maliyet_tercih.php' && rq.method === 'POST') {
      let body = '';
      rq.on('data', ch => body += ch);
      rq.on('end', () => {
        tercihPost++;
        const m = body.match(/name="deger"\r\n\r\n([^\r\n]+)/);
        if (m) { try { kayitliTercih = JSON.parse(m[1]); } catch (e) {} }
        rs.writeHead(200, { 'Content-Type': 'application/json' });
        rs.end(JSON.stringify({ ok: true, sunucu: true }));
      });
      return;
    }
    if (u.pathname === '/sebo_fatura_hazirla_kaydet.php') {
      let g = ''; rq.on('data', c => g += c);
      rq.on('end', () => {
        const al = k => (g.match(new RegExp('name="' + k + '"\\r\\n\\r\\n([^\\r\\n]*)')) || g.match(new RegExp('(?:^|&)' + k + '=([^&]*)')) || [])[1] || '';
        islemler.push([al('islem'), al('fatura_ref'), al('id'), al('csrf')].join('|'));
        rs.writeHead(303, { Location: al('islem') === 'duzelt' ? '/ihracat_maliyet.php?ref=1&duzelt=1' : '/ihracat_maliyet.php?ref=1&flash=1' }); rs.end();
      });
      return;
    }
    if (u.searchParams.has('flash')) { rs.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' }); return rs.end('<!doctype html><div class="flash flash-success">Fatura iptal ediliyor.</div>'); }
    if (u.searchParams.has('canli')) {
      canliIstek++;
      rs.writeHead(200, { 'Content-Type': 'application/json' });
      return rs.end(JSON.stringify(u.searchParams.get('canli') === izHesapla()
        ? { ok: true, ayni: true }
        : { ok: true, iz: izHesapla(), alt: altHtml(), html: govdeHtml() }));
    }
    if (u.searchParams.has('ref') || u.searchParams.get('sekme') === 'yuklemeler') {
      rs.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
      return rs.end('<!doctype html><body id="hedef">' + u.search + '</body>');
    }
    rs.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
    rs.end(sayfaHtml());
  });
  await new Promise(r => srv.listen(0, '127.0.0.1', r));
  const base = 'http://127.0.0.1:' + srv.address().port + '/ihracat_maliyet.php';
  const b = await pw.chromium.launch(), p = await b.newPage({ viewport: { width: 1280, height: 800 } }), hatalar = [];
  p.on('pageerror', e => hatalar.push(String(e)));

  try {
    // 1. Tek tık yalnız seçer (belge no bağlantısı da), çift tık açar; satır içi düğme açmaz
    await p.goto(base);
    const secim = () => p.evaluate(() => [document.querySelector('.pf-row-selected')?.dataset.recordId, document.querySelector('.pf-cell-selected')?.dataset.col].join('|'));
    ok('sayfa ilk satır seçili açılır', (await secim()).startsWith('f101|'), await secim());
    await p.click('tr[data-record-id="f101"] .ic-btn');
    await p.click('tr[data-record-id="f103"] td[data-col="tarih"]');
    await p.click('tr[data-record-id="f102"] a.row-link-a');
    await p.waitForTimeout(150);
    ok('tek tık (belge no dahil) hücreyi seçer, kaydı açmaz', p.url() === base && await secim() === 'f102|belge_no', p.url() + ' ' + await secim());
    await p.evaluate(() => { document.querySelector('tr[data-record-id="f103"]').dataset.href = 'ihracat_maliyet.php?taslak=9'; });
    await Promise.all([p.waitForURL(/\?ref=103/), p.click('tr[data-record-id="f103"] a.row-link-a')]);
    ok('satırdan başka kayda giden bağlantı (araç yüklemesi) tek tıkla açılır', p.url().includes('?ref=103'), p.url());
    await p.goto(base);
    await Promise.all([p.waitForURL(/\?ref=101/), p.dblclick('tr[data-record-id="f101"] td[data-col="tarih"]')]);
    ok('çift tık satırı açar (?ref=101)', p.url().includes('?ref=101'), p.url());

    // 2. Ok tuşları hücre seçer + Enter seçili satırı açar
    await p.goto(base);
    await p.click('tr[data-record-id="f101"] td[data-col="tarih"]');
    await p.keyboard.press('ArrowDown');
    await p.keyboard.press('ArrowRight');
    ok('ok tuşları seçili satır ve hücreyi taşır', await secim() === 'f102|belge_no', await secim());
    await Promise.all([p.waitForURL(/\?ref=102/), p.keyboard.press('Enter')]);
    ok('Enter seçili satırı açar (?ref=102)', p.url().includes('?ref=102'), p.url());

    // 3. Boşluk: Bul seçili hücrenin sütununda; filtre, kart hesabı, etiket ve kaldırma
    await p.goto(base);
    await p.click('tr[data-record-id="f102"] td[data-col="cari"]', { position: { x: 5, y: 5 } });
    await p.keyboard.press('Space');
    const bulAcik = await p.evaluate(() => ({ open: document.getElementById('imBulDialog').open, ad: document.getElementById('imBulBaslik').textContent }));
    ok('Boşluk seçili sütunda (Cari) Bul penceresini açar', bulAcik.open && bulAcik.ad === 'Cari', JSON.stringify(bulAcik));
    await p.fill('#imBulMetin', 'meyve alp');
    await p.keyboard.press('Enter');
    const bulDurum = await p.evaluate(() => ({
      gor: Array.from(document.querySelectorAll('#imBody tr')).filter(t => !t.hidden).length,
      say: document.getElementById('imCount').textContent,
      cip: document.getElementById('imFiltreler').textContent.trim(),
      mal: document.querySelector('[data-sum="maliyet"]').textContent,
      kz: document.querySelector('[data-sum="kz"]').textContent,
    }));
    ok('Bul (akıllı arama) satırları süzer; kayıt sayısı, etiket ve toplamlar uyar',
      bulDurum.gor === 1 && bulDurum.say === '1' && bulDurum.cip.startsWith('Cari: Akıllı arama “meyve alp”') && bulDurum.mal === '25.000,00' && bulDurum.kz === '15.000,00', JSON.stringify(bulDurum));
    ok('gizlenen satırdaki seçim görünen satıra geçer', await secim() === 'f101|cari', await secim());
    await p.click('#imFiltreler .pf-filtre-chip button');
    ok('Bul etiketi kaldırılınca tüm satırlar geri gelir', await p.evaluate(() => Array.from(document.querySelectorAll('#imBody tr')).filter(t => !t.hidden).length === 3));

    // 3b. Liste çok sayfaysa aramayı sunucu yapar: adres ?k[sütun]=mod:metin
    sayfali = true;
    await p.goto(base + '?bas=2026-12-01');
    await p.click('tr[data-record-id="f102"] td[data-col="tarih"]');
    await p.keyboard.press('Space');
    await p.fill('#imBulMetin', '24.12');
    await Promise.all([p.waitForURL(/k%5Btarih%5D|k\[tarih\]/), p.click('#imBulTamam')]);
    const adres = new URL(p.url()).searchParams;
    ok('çok sayfalı listede arama sunucuya gider, tarih aralığı korunur', adres.get('k[tarih]') === 'akilli:24.12' && adres.get('bas') === '2026-12-01', p.url());
    ok('yenilenen sayfada seçim aynı sütunda', (await secim()).endsWith('|tarih'), await secim());
    sayfali = false;

    // 4. Sütun gizleme (çift tık → gizle → yenileyince gizli kalır)
    await p.dblclick('#imHead th[data-col="tarih"]');
    await p.uncheck('#imSutunListe input[value="net"]');
    await p.click('#imSutunTamam');
    await p.waitForTimeout(350);
    await p.reload();
    const gizliKaldi = await p.evaluate(() => document.querySelector('#imHead th[data-col="net"]').hidden);
    ok('sütun gizleme sunucuya kaydedilir ve yenileyince gizli kalır', gizliKaldi && tercihPost >= 1, JSON.stringify({ gizliKaldi, tercihPost }));

    // 5. F2 Yüklemeler sekmesini açar
    await Promise.all([p.waitForURL(/\?sekme=yuklemeler/), p.keyboard.press('F2')]);
    ok('F2 Faturası kesilmemiş yüklemeler sekmesini açar', p.url().includes('sekme=yuklemeler'), p.url());

    // 5b. Üst sıra seçili satırda çalışır: Düzelt · Çoğalt · F3 Sil
    await p.goto(base);
    await p.click('tr[data-record-id="f102"] td[data-col="cari"]', { position: { x: 5, y: 5 } });
    await Promise.all([p.waitForURL(/duzelt=1/), p.click('[data-im="duzelt"]')]);
    ok('Düzelt seçili faturayı düzenlemeye açar', islemler.join() === 'duzelt|102||tok', islemler.join());
    await p.goto(base);
    await p.evaluate(() => { window.imYuklemeSec = { ac: s => { window.kopya = s; } }; });
    await p.click('tr[data-record-id="f103"] td[data-col="cari"]', { position: { x: 5, y: 5 } });
    await p.click('[data-im="cogalt"]');
    ok('Çoğalt yükleme seçimini seçili faturayla açar', JSON.stringify(await p.evaluate(() => window.kopya)) === '{"kopya":"103","ad":"503"}');
    islemler = [];
    let onayMetni = '';
    p.once('dialog', d => { onayMetni = d.message(); d.dismiss(); });
    await p.keyboard.press('F3');
    ok('F3 önce sorar; Vazgeç hiçbir şey göndermez', onayMetni.startsWith('503 numaralı fatura iptal edilecek') && islemler.length === 0, onayMetni);
    p.once('dialog', d => d.accept());
    await Promise.all([p.waitForEvent('load'), p.click('[data-im="sil"]')]);
    ok('Sil onaylanınca iptal gider, liste yenilenir, seçim ve sonuç mesajı durur', islemler.join() === 'sebo_iptal|103||tok' && await secim() === 'f103|cari'
      && await p.evaluate(() => sessionStorage.getItem('im.liste_mesaj')) === '{"metin":"Fatura iptal ediliyor.","hata":false}', islemler.join() + ' ' + await secim());
    islemler = [];
    await p.evaluate(() => { document.querySelector('tr[data-record-id="f103"]').dataset.etkin = '0'; });
    await p.keyboard.press('Delete');
    ok('iptal faturada Sil yalnız söyler', (await p.textContent('#imStatus')) === 'Bu fatura zaten iptal. Geri getirmek için Geri al.' && islemler.length === 0);
    const dugmeler = () => p.evaluate(() => ['sil', 'geri_al'].map(d => getComputedStyle(document.querySelector('[data-im="' + d + '"]')).display !== 'none').join());
    await p.goto(base);
    await p.click('tr[data-record-id="f102"] td[data-col="cari"]', { position: { x: 5, y: 5 } });
    const etkinken = await dugmeler();
    await p.evaluate(() => { const t = document.querySelector('tr[data-record-id="f103"]'); t.dataset.etkin = '0'; t.classList.add('sebo-iptal'); });
    await p.click('tr[data-record-id="f103"] td[data-col="cari"]', { position: { x: 5, y: 5 } });
    ok('v779: iptal satır seçilince Sil yerine Geri al durur', etkinken === 'true,false' && await dugmeler() === 'false,true', etkinken + ' ' + await dugmeler());
    let geriSoru = '';
    p.once('dialog', d => { geriSoru = d.message(); d.dismiss(); });
    await p.click('[data-im="geri_al"]');
    ok('v779: Geri al önce sorar, yeni numarayı söyler; Vazgeç göndermez', geriSoru.startsWith('503 numaralı fatura geri alınacak') && geriSoru.includes('yeni belge numarası') && islemler.length === 0, geriSoru);
    p.once('dialog', d => d.accept());
    await Promise.all([p.waitForURL(/ref=1/), p.click('[data-im="geri_al"]')]);
    ok('v779: onaylanınca geri alma isteği gider', islemler.join() === 'geri_al|103||tok', islemler.join());
    islemler = [];
    silNeden = 'Fatura iptali kapalı.';
    await p.goto(base);
    await p.keyboard.press('F3');
    ok('yazma kapalıysa Sil nedenini söyler, bir şey göndermez', (await p.textContent('#imStatus')) === silNeden && islemler.length === 0);
    await Promise.all([p.waitForURL(/bas=2026-12-20/), p.fill('[name="bas"]', '2026-12-20')]);
    ok('v767: Getir düğmesi yok, tarih değişince liste kendi yenilenir', p.url().includes('bas=2026-12-20') && await p.locator('.pf-getir, [name="belge"]').count() === 0, p.url());
    await p.setViewportSize({ width: 390, height: 844 });
    ok('telefonda seçili satır düğmeleri gizli, Bul durur', await p.evaluate(() => ['cogalt', 'sil', 'duzelt'].every(d => getComputedStyle(document.querySelector('[data-im="' + d + '"]')).display === 'none') && getComputedStyle(document.querySelector('[data-im="bul"]')).display !== 'none'));
    await p.setViewportSize({ width: 1280, height: 800 });

    // 6. Canlı satır ekleme + toplamların güncellenmesi
    await p.goto(base);
    satirlar = [{ id: 'f104', ref: 104, tarih: '26.12.2026', belge: '504', cari: 'YENİ CARİ', net: 500, tl: 20000, mal: 10000, malYok: false, kurYok: false }, ...satirlar];
    const onceki = canliIstek;
    await p.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));
    for (let i = 0; i < 40 && canliIstek === onceki; i++) await p.waitForTimeout(25);
    await p.waitForTimeout(200);
    const canliDurum = await p.evaluate(() => ({
      ilk: document.querySelector('#imBody tr')?.dataset.recordId,
      say: document.querySelectorAll('#imBody tr').length,
      fatura: document.querySelector('[data-sum="fatura"]').textContent,
      kz: document.querySelector('[data-sum="kz"]').textContent,
    }));
    ok('canlı yenileme yeni satırı ekler ve toplamları günceller',
      canliDurum.ilk === 'f104' && canliDurum.say === 4 && canliDurum.fatura === '4' && canliDurum.kz === '25.000,00', JSON.stringify(canliDurum));
    ok('sayfa hatası yok', hatalar.length === 0, hatalar.join('\n'));
  } catch (e) {
    fail++; console.log('*** FAIL istisna: ' + (e && e.stack || e));
  }
  await b.close(); srv.close();
  console.log(`\n${n - fail} geçti, ${fail} kaldı`);
  process.exit(fail ? 1 : 0);
})();
