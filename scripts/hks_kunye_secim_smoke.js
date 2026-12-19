// =========================================================
// scripts/hks_kunye_secim_smoke.js — Otomatik Dağıt künye önceliği
// (fiyat yakınlığı > eski tarih > küçük kalan > künye no), sıfat uyumsuz
// künyenin atlanması + rozet, gönderim sonucunda sifatUyumsuzKunyeler bilgisi.
//   node scripts/hks_kunye_secim_smoke.js   → çıkış 0 = geçti
// Sunucudaki sıralama algoritmasının JS aynasını denetler. Playwright yoksa ATLAR.
// =========================================================
'use strict';
const fs = require('fs'), path = require('path'), http = require('http');
let chromium;
try { chromium = require(process.env.PW_PATH || 'playwright').chromium; }
catch (e) {
  try { chromium = require('/opt/node22/lib/node_modules/playwright').chromium; }
  catch (e2) { console.log('Playwright bulunamadi — test ATLANDI (hata degil).'); process.exit(0); }
}
const KOK = path.dirname(__dirname);
let fail = 0;
const ok = (ad, k, ip) => { if (!k) fail++; console.log(ad.padEnd(72) + (k ? 'OK' : '*** FAIL' + (ip ? '\n    → ' + ip : ''))); };

const LISTELER = {
  urunler: [{ id: 1, ad: 'Kayısı' }], ulkeler: [{ id: 1, ad: 'Rusya' }], belgeTipleri: [{ id: 1, ad: 'Fatura' }],
  sifatlar: [{ id: 1, ad: 'İhracat' }, { id: 3, ad: 'Üretici' }],
  isletmeTurleri: [{ id: 1, ad: 'Hal' }],
  bildirimTurleri: [{ id: 1, ad: 'Satış' }, { id: 2, ad: 'Satın Alım' }],
};
const K = (no, tarih, kalan, fiyat, extra) => Object.assign({ kunyeNo: no, tarih, urun: 'Kayısı', kalan, birim: 'KG', fiyat }, extra || {});
// Satış fiyatı 50. fark: A=0, G=0, B=0, C=2, D=5, E=fiyatsız, F=uyumsuz
const VERI = [
  K('KN-D', '2026-01-01', 100, 45),
  K('KN-C', '2026-03-01', 100, 52),
  K('KN-B', '2026-02-01', 500, 50),         // fark 0, G ile aynı tarih, daha büyük kalan
  K('KN-A', '2026-01-15', 800, 50),         // fark 0, en eski → ilk
  K('KN-E', '2025-12-01', 10, 0),           // fiyatsız → fiyat varken sonda
  K('KN-F', '2025-11-01', 5, 50, { sifatUyumsuz: true }),
  K('KN-G', '2026-02-01', 200, 50),         // KN-B ile aynı tarih+fark, daha küçük kalan → B'den önce
];

const sunucu = http.createServer((q, s) => {
  if (q.url.startsWith('/app.html')) {
    s.setHeader('Content-Type', 'text/html; charset=utf-8');
    s.end(fs.readFileSync(path.join(KOK, 'halkayit', 'app.html'), 'utf8').replace('__CSRF_TOKEN__', 'tok123'));
  } else { s.statusCode = 404; s.end(); }
});

(async () => {
  await new Promise(r => sunucu.listen(0, r));
  const port = sunucu.address().port;
  const tarayici = await chromium.launch();
  const ctx = await tarayici.newContext({ viewport: { width: 1280, height: 900 } });
  const sayfa = await ctx.newPage();
  const hatalar = [];
  sayfa.on('pageerror', e => hatalar.push(e.message));
  sayfa.on('dialog', d => d.accept());
  let kunyeIstek = null, gonderYanit = {}, kunyeVeri = VERI, detayVeri = {};
  await sayfa.route('**/api.php*', async (route) => {
    const r = route.request();
    const action = new URL(r.url()).searchParams.get('action');
    const j = (o) => route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(o) });
    switch (action) {
      case 'firmalar': return j({ firmalar: [{ id: 7, ad: 'Test Firma', vergiNo: '1111111111', renk: 'teal' }] });
      case 'sonlar': return j({ ulkeler: [], urunler: [] });
      case 'listeler': return j(LISTELER);
      case 'urun_listeleri': return j({ nitelikler: [], uretimSekli: [], birimler: [] });
      case 'iller': return j({ iller: [] });
      case 'taslaklar': return j({ taslaklar: [] });
      case 'gonderilenler': return j({ gonderilenler: [] });
      case 'kunyeler': kunyeIstek = JSON.parse(r.postData() || '{}'); return j({ kunyeler: JSON.parse(JSON.stringify(kunyeVeri)) });
      case 'kunye_detay': return j({ detaylar: detayVeri });
      case 'stok': return j({ stok: [] });
      case 'csrf': return j({ csrf: 'taze456' });
      case 'kisiler': return j({ kisiler: [] });
      case 'taslak_gonder': return j(gonderYanit);
      default: return j({});
    }
  });

  async function ac() {
    await sayfa.goto('http://127.0.0.1:' + port + '/app.html');
    await sayfa.click('.firma-kart:not(.firma-ekle)');
    await sayfa.click('#btnEBildirim');
    await sayfa.waitForSelector('#sTur option:nth-child(2)', { state: 'attached' });
    await sayfa.evaluate(() => { document.getElementById('sUrun').value = '1'; });
    await sayfa.evaluate(() => { document.getElementById('sSifat').value = '1'; });
  }
  async function getir() {
    await sayfa.click('#btnKunyeler');
    await sayfa.waitForSelector('#kunyeListe .kunye');
  }
  async function dagit(hedef, fiyat) {
    await sayfa.fill('#hedefKilo', hedef);
    await sayfa.fill('#oFiyat', fiyat);
    await sayfa.click('#btnDagit');
    return sayfa.evaluate(() => {
      const out = [];
      document.querySelectorAll('#kunyeListe .kunye').forEach(d => {
        const cb = d.querySelector('input[type=checkbox]');
        if (cb.checked) out.push([d.querySelector('.no').textContent, d.querySelector('input.miktar').value]);
      });
      return { sec: out, mesaj: document.getElementById('dagitMesaj').textContent, sira: [...document.querySelectorAll('#kunyeListe .no')].map(e => e.textContent) };
    });
  }
  const adlar = (r) => r.sec.map(x => x[0]).sort().join(',');   // küme karşılaştırması: sıra, hedef/miktar kırılımıyla doğrulanır
const mik = (r, no) => (r.sec.find(x => x[0] === no) || [])[1];

  await ac(); await getir();
  ok('/api/kunyeler isteğine sifatId eklendi', kunyeIstek && String(kunyeIstek.sifatId) === '1', JSON.stringify(kunyeIstek));

  // (1) fiyat 50
  let r = await dagit('1000', '50');
  ok('(1) sıra: fark0 → eski tarih → küçük kalan (A, G)', adlar(r) === 'KN-A,KN-G', adlar(r));
  ok('(1) mesaj: fiyata en yakın bilgisi', /fiyata en yakın/.test(r.mesaj) && /\(2 künye\)/.test(r.mesaj), r.mesaj);
  ok('(1) sıfat uyumsuz künye atlandı + mesajda belirtildi', /1 künye sıfat uyumsuz/.test(r.mesaj), r.mesaj);
  ok('(1) gösterim sırası değişmedi', r.sira.join(',') === VERI.map(k => k.kunyeNo).join(','), r.sira.join(','));
  r = await dagit('1500', '50');
  ok('(1b) hedef 1500: A, G, B', adlar(r) === 'KN-A,KN-B,KN-G', adlar(r));
  r = await dagit('1700', '50');
  ok('(1c) hedef 1800: sonra C (fark 2), D (fark 5)', adlar(r) === 'KN-A,KN-B,KN-C,KN-D,KN-G' && mik(r, 'KN-C') === '100', JSON.stringify(r.sec));
  // (3) fiyatsız künye sonda
  r = await dagit('1705', '50');
  ok('(3) fiyatsız künye (E) en sonda seçilir', adlar(r) === 'KN-A,KN-B,KN-C,KN-D,KN-E,KN-G' && mik(r, 'KN-E') === '5', JSON.stringify(r.sec));
  // (4)/(5) uyumsuz künye hiç seçilmez, hedef karşılanamaz
  r = await dagit('100000', '50');
  ok('(4) uyumsuz künye (F) otomatik seçilmedi', !adlar(r).includes('KN-F'), adlar(r));
  ok('(5) hedef karşılanamadı uyarısı + atlanan bilgisi', /KARŞILANAMADI/.test(r.mesaj) && /sıfat uyumsuz/.test(r.mesaj), r.mesaj);
  const rozet = await sayfa.evaluate(() => [...document.querySelectorAll('#kunyeListe .kunye')].map(d => !!d.querySelector('.sifat-uyumsuz')));
  ok('(4) rozet yalnız KN-F satırında', rozet.join() === 'false,false,false,false,false,true,false', rozet.join());
  await sayfa.evaluate(() => { document.querySelectorAll('#kunyeListe .kunye')[5].querySelector('input[type=checkbox]').click(); });
  const elle = await sayfa.evaluate(() => { const d = document.querySelectorAll('#kunyeListe .kunye')[5]; return d.querySelector('input[type=checkbox]').checked && d.querySelector('input.miktar').value; });
  ok('(4) uyumsuz künye elle seçilebilir (miktar = kalan)', elle === '5', String(elle));

  // (2) satış fiyatı boş: tarih → kalan. E(12/2025,10) D(01/01,100) A(01/15,800) G(02/01,200) B(02/01,500) C(03/01)
  r = await dagit('300', '');
  ok('(2) fiyat boş: tarihe göre (E, D, A)', adlar(r) === 'KN-A,KN-D,KN-E' && /fiyat girilmediği için en eski/.test(r.mesaj), adlar(r) + ' | ' + r.mesaj);
  r = await dagit('1100', '');
  ok('(2b) 1100 → E,D,A,G (G kısmi 190; aynı tarihte küçük kalan önce)', adlar(r) === 'KN-A,KN-D,KN-E,KN-G' && mik(r, 'KN-G') === '190', JSON.stringify(r.sec));

  // fark 2 ondalığa yuvarlanır
  kunyeVeri = [K('X1', '2026-02-01', 50, 50.004), K('X2', '2026-01-01', 50, 49.996), K('X3', '2026-03-01', 50, 50.02)];
  await getir();
  r = await dagit('50', '50');
  ok('farklar 2 ondalığa yuvarlanır: eşit fark → eski tarih (X2)', adlar(r) === 'X2', adlar(r));
  kunyeVeri = VERI;

  // ── v665: Rüsum + Baştan/Sondan seçenekleri (3. adım, Künyeleri Getir üstü) ──
  const yer = await sayfa.evaluate(() => {
    const blok = document.getElementById('otoSecim'), btn = document.getElementById('btnKunyeler');
    return !!blok && blok.parentElement === btn.parentElement && blok.nextElementSibling === btn &&
      document.querySelector('input[name="kunyeRusum"]:checked').value === '' &&
      document.querySelector('input[name="kunyeTarihSira"]:checked').value === '';
  });
  ok('v665 kutular Künyeleri Getir düğmesinin hemen üstünde, varsayılan Tümü + Fiyata yakın', yer);
  kunyeVeri = [K('R1', '2026-01-01', 100, 50), K('R2', '2026-02-01', 100, 50), K('R3', '2026-03-01', 100, 50),
               K('R4', '2026-04-01', 100, 50), K('R5', '2025-12-01', 100, 50)];
  detayVeri = {
    R1: { kunyeNo: 'R1', fiyat: 50, rusum: 7.5, rusumBilgi: true },
    R2: { kunyeNo: 'R2', fiyat: 50, rusum: 0, rusumBilgi: true },
    R3: { kunyeNo: 'R3', fiyat: 50, rusum: 2, rusumBilgi: true },
    R4: { kunyeNo: 'R4', fiyat: 50, rusum: 0, rusumBilgi: true },
    // R5: detay yok → rüsum bilinmiyor
  };
  await getir();
  await sayfa.waitForFunction(() => document.querySelector('#kunyeListe .no') && document.querySelector('#kunyeListe .no').textContent === 'R1');
  const rz = await sayfa.evaluate(() => [...document.querySelectorAll('#kunyeListe .kunye')].map(d => {
    const r = d.querySelector('.rusum-rozet'); return r ? r.className.replace('rusum-rozet ', '') + (getComputedStyle(r).display === 'none' ? '-gizli' : '') : '-';
  }).join(','));
  ok('v665 rozet: kaynak rüsum >0 → rüsumsuz, 0 → rüsumlu; bilinmeyen varsayılanda gizli', rz === 'rusumsuz,rusumlu,rusumsuz,rusumlu,bilinmiyor-gizli', rz);
  // v665 satır düzeni: künye no tek satır → rüsum · ürün · fiyat · tarih → kalan kilo + miktar girişi
  const duzen = async () => sayfa.evaluate(() => [...document.querySelectorAll('#kunyeListe .kunye')].every(d => {
    const no = d.querySelector('.no'), detay = d.querySelector('.detay'), alt = d.querySelector('.kunye-alt');
    if (!no || !detay || !alt || !alt.querySelector('.kalan') || !alt.querySelector('input.miktar')) return false;
    const lh = parseFloat(getComputedStyle(no).lineHeight) || 20;
    const sira = [...detay.children].map(e => e.className.split(' ')[0]).join(',');
    const nb = no.getBoundingClientRect(), db = detay.getBoundingClientRect(), ab = alt.getBoundingClientRect();
    return nb.height <= lh * 1.3 && no.scrollWidth <= no.clientWidth + 1 && nb.bottom <= db.top + 1 && db.bottom <= ab.top + 1 &&
      /^rusum-rozet,k-urun,kalan-fiyat,k-tarih/.test(sira);
  }));
  // v667 PC düzeni (≥1100px): 4 kontrol tek satır (kilo·fiyat·Otomatik Dağıt·Seçimi Kaldır), künye kartları 2 sütun,
  // kartta kalan kilo ÜSTTE + miktar girişi ALTINDA (sağ sütun), detay solda.
  const pcKontrol = async () => sayfa.evaluate(() => {
    const el = ['hedefKilo', 'oFiyat', 'btnDagit', 'btnSecimKaldir'].map(id => document.getElementById(id).getBoundingClientRect());
    const ust = el.map(r => r.top + r.height / 2);
    return Math.max(...ust) - Math.min(...ust) <= 12 && el.every((r, i) => i === 0 || r.left > el[i - 1].left);
  });
  const pcDuzen = async () => sayfa.evaluate(() => [...document.querySelectorAll('#kunyeListe .kunye')].every(d => {
    const no = d.querySelector('.no'), detay = d.querySelector('.detay'), kalan = d.querySelector('.kalan'), mk = d.querySelector('input.miktar');
    if (!no || !detay || !kalan || !mk) return false;
    const nb = no.getBoundingClientRect(), db = detay.getBoundingClientRect(), kb = kalan.getBoundingClientRect(), mb = mk.getBoundingClientRect();
    return Math.abs((kb.top + kb.bottom) / 2 - (nb.top + nb.bottom) / 2) <= 6 && kb.bottom <= mb.top + 1 && Math.abs(kb.right - mb.right) <= 3 &&
      db.right <= mb.left + 1 && db.top >= nb.bottom - 1 && no.scrollWidth <= no.clientWidth + 1;
  }));
  const sutunSayisi = async () => sayfa.evaluate(() => new Set([...document.querySelectorAll('#kunyeListe .kunye')].map(d => Math.round(d.getBoundingClientRect().left))).size);
  ok('v667 PC 1280: kilo·fiyat·Otomatik Dağıt·Seçimi Kaldır tek satırda', await pcKontrol());
  ok('v667 PC 1280: künye kartları 2 sütun', (await sutunSayisi()) === 2);
  ok('v667 PC 1280: kalan kilo üstte, miktar girişi altında, detay solda', await pcDuzen());
  await sayfa.setViewportSize({ width: 1000, height: 800 });
  ok('v667 PC 1000: künye kartları tek sütun, kilo/giriş alt alta', (await sutunSayisi()) === 1 && await pcDuzen());
  await sayfa.setViewportSize({ width: 1280, height: 900 });
  await sayfa.setViewportSize({ width: 390, height: 800 });
  ok('v665 düzen 390: no tek satır, rüsum·ürün·fiyat·tarih, en altta kilo + giriş; taşma yok', await duzen() && await sayfa.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1));
  await sayfa.setViewportSize({ width: 1280, height: 900 });
  const sec = async (rusum, sira) => sayfa.evaluate(([a, b]) => {
    document.querySelector(`input[name="kunyeRusum"][value="${a}"]`).click();
    document.querySelector(`input[name="kunyeTarihSira"][value="${b}"]`).click();
  }, [rusum, sira]);
  r = await dagit('150', '');
  ok('v665 varsayılan: eski davranış (R5 en eski, R1)', adlar(r) === 'R1,R5' && mik(r, 'R1') === '50', JSON.stringify(r.sec));
  await sec('', 'sondan');
  r = await dagit('150', '');
  ok('v665 Sondan: en yeni (R4 tam, R3 kısmi 50)', adlar(r) === 'R3,R4' && mik(r, 'R3') === '50' && /en yeni tarihli/.test(r.mesaj), JSON.stringify(r));
  await sec('', 'bastan');
  r = await dagit('150', '50');
  ok('v665 Baştan (fiyat girili olsa da tarih önce): R5, R1 kısmi', adlar(r) === 'R1,R5' && mik(r, 'R1') === '50' && /en eski tarihli/.test(r.mesaj), JSON.stringify(r));
  await sec('rusumsuz', '');
  r = await dagit('150', '');
  ok('v665 Rüsumsuz: önce kaynak rüsumlu künyeler (R1 tam, R3 kısmi)', adlar(r) === 'R1,R3' && mik(r, 'R3') === '50' && /önce rüsumsuz künyeler kullanıldı \(2 künye\)/.test(r.mesaj) && !/diğerlerinden/.test(r.mesaj), JSON.stringify(r));
  const gor = await sayfa.evaluate(() => [...document.querySelectorAll('#kunyeListe .kunye')].some(d => getComputedStyle(d).opacity !== '1')
    + '|' + getComputedStyle(document.querySelector('#kunyeListe .rusum-rozet.bilinmiyor')).display + '|' + document.getElementById('otoSecimNot').textContent);
  ok('v665 Rüsumsuz: satır soluklaşmaz, bilinmeyen rozeti görünür, not "yetmezse diğer"', /^false\|(inline-)?block\|.*yetmezse diğer künyelerle devam/.test(gor), gor);
  await sec('rusumsuz', 'sondan');
  r = await dagit('150', '');
  ok('v665 Rüsumsuz + Sondan: R3 tam, R1 kısmi', adlar(r) === 'R1,R3' && mik(r, 'R1') === '50' && mik(r, 'R3') === '100', JSON.stringify(r.sec));
  await sec('rusumlu', '');
  r = await dagit('250', '');
  ok('v665 Rüsumlu yetmez → diğerleriyle devam (R2, R4 + R5 kısmi 50)', adlar(r) === 'R2,R4,R5' && mik(r, 'R5') === '50' &&
    /✓ Hedefin tamamı/.test(r.mesaj) && /önce rüsumlu künyeler kullanıldı \(2 künye\); yetmediği için 1 künye diğerlerinden eklendi/.test(r.mesaj), JSON.stringify(r));
  r = await dagit('600', '');
  ok('v665 toplam stok yetmezse eski uyarı (öncelik dışlama yapmaz)', adlar(r) === 'R1,R2,R3,R4,R5' && /KARŞILANAMADI/.test(r.mesaj), JSON.stringify(r));
  // Elle seçim kısıtlanmaz
  await sayfa.click('#btnSecimKaldir');
  await sayfa.evaluate(() => { document.querySelectorAll('#kunyeListe .kunye')[0].querySelector('input[type=checkbox]').click(); });
  const elleR = await sayfa.evaluate(() => document.querySelectorAll('#kunyeListe .kunye')[0].querySelector('input[type=checkbox]').checked);
  ok('v665 her künye elle seçilebilir', elleR === true);
  // Form temizlenince varsayılana döner
  await sayfa.evaluate(() => formuTemizle());
  const sifir = await sayfa.evaluate(() => document.querySelector('input[name="kunyeRusum"]:checked').value + '|' + document.querySelector('input[name="kunyeTarihSira"]:checked').value + '|' + document.getElementById('otoSecimNot').textContent);
  ok('v665 formuTemizle: seçenekler varsayılana döner', sifir === '||', sifir);
  // Mobil 390: segmentler sığar
  await sayfa.setViewportSize({ width: 390, height: 800 });
  await sec('rusumsuz', 'sondan');
  const seg = await sayfa.evaluate(() => {
    const b = document.getElementById('otoSecim').getBoundingClientRect();
    const spans = [...document.querySelectorAll('#otoSecim .oto-segment span')];
    return b.right <= window.innerWidth + 1 && spans.every(x => x.scrollWidth <= x.clientWidth + 1) && document.documentElement.scrollWidth <= window.innerWidth + 1;
  });
  ok('v665 mobil 390: kutular taşmaz, segment yazıları kesilmez', seg);
  await sayfa.setViewportSize({ width: 1280, height: 900 });
  kunyeVeri = VERI; detayVeri = {};
  await ac();

  // Mobil: yatay taşma yok
  await sayfa.setViewportSize({ width: 390, height: 800 });
  await getir();
  const tasma = await sayfa.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1);
  ok('mobil 390: yatay taşma yok (rozetli satır)', !tasma);

  // (6) sonuç ekranı
  async function gonder(yanit) {
    gonderYanit = yanit;
    // Önceki sonucun başlığı/içeriği okunmasın (yarış): önce temizle, sonra gönder.
    await sayfa.evaluate(() => { document.getElementById('modalBaslik').textContent = ''; document.getElementById('modalIcerik').textContent = ''; });
    await sayfa.evaluate(() => { gonderilecekTaslakId = 'T1'; document.getElementById('btnOnay').click(); });
    await sayfa.waitForFunction(() => document.getElementById('modalBaslik').textContent.includes('Gönderim Sonucu'));
    return sayfa.evaluate(() => document.getElementById('modalIcerik').innerText);
  }
  let t = await gonder({ sonuclar: [{ yeniKunyeNo: '999', miktar: 10 }, { miktar: 5, mesaj: 'red' }], sifatUyumsuzKunyeler: ['KN-F', 'KN-<b>X'] });
  ok('(6) sonuçta uyumsuz künye bilgisi', /sıfatla uyumsuz bulundu ve kaydedildi: KN-F, KN-<b>X/.test(t) && /otomatik atlanır/.test(t), t);
  const bold = await sayfa.evaluate(() => document.querySelectorAll('#sifatUyumsuzBilgi b').length);
  ok('(6) kullanıcı verisi HTML olarak yorumlanmaz', bold === 1);
  await sayfa.evaluate(() => { document.getElementById('modal').classList.remove('acik'); });
  t = await gonder({ sonuclar: [{ yeniKunyeNo: '999', miktar: 10 }] });
  ok('(6) alan yokken bilgi satırı yok, akış çalışır', !/uyumsuz/.test(t) && /999/.test(t), t);

  ok('sayfa hatası yok', hatalar.length === 0, hatalar.join(' | '));
  await tarayici.close(); sunucu.close();
  console.log(fail ? `\n${fail} test BAŞARISIZ` : '\nTümü geçti');
  process.exit(fail ? 1 : 0);
})();
