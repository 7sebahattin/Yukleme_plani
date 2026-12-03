// =========================================================
// scripts/hks_kisi_pencere_smoke.js — Hal Kayıt "Kişi Seç" penceresi (gerçek tarayıcı)
//   NODE_PATH=/opt/node-tools/node_modules node scripts/hks_kisi_pencere_smoke.js   → çıkış 0 = geçti
// v621: kaynak CARİ kartlar — uçlar `cari_kisiler` (salt okunur) + `cari_kisi_kaydet`
// (yazar, CSRF). Silme YOK; Yeni/Düzenle sunucunun izin bayraklarıyla görünür.
// halkayit/app.html'i yerel http sunucusundan servis eder, api.php isteklerini
// sahte JSON ile yanıtlar (canlıya/DB'ye dokunmaz). Playwright yoksa ATLAR.
// Kimlik numaraları algoritmayla üretilmiş SENTETİK değerlerdir.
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

// ---- sentetik kimlik üreticileri (app.html / cari_ek_sema.php algoritmalarının aynası) ----
function tcUret(ilk9) {
  const d = String(ilk9).split('').map(Number);
  const tek = d[0] + d[2] + d[4] + d[6] + d[8], cift = d[1] + d[3] + d[5] + d[7];
  d.push(((tek * 7 - cift) % 10 + 10) % 10);
  d.push(d.reduce((a, b) => a + b, 0) % 10);
  return d.join('');
}
function vknKontrol(ilk9) {
  const d = String(ilk9).split('').map(Number);
  let top = 0;
  for (let i = 0; i < 9; i++) {
    const t = (d[i] + 9 - i) % 10;
    let p = (t * Math.pow(2, 9 - i)) % 9;
    if (t !== 0 && p === 0) p = 9;
    top += p;
  }
  return (10 - top % 10) % 10;
}
const vknUret = (ilk9) => String(ilk9) + vknKontrol(ilk9);
const vknBozuk = (ilk9) => String(ilk9) + ((vknKontrol(ilk9) + 1) % 10);

const TC_OK = '10000000146';                 // algoritmadan geçen 11 hane
const TC_A = tcUret('317004821');            // listede doğumlu TC'li kişi
const TC_B = tcUret('428115932');            // listede doğumsuz TC'li kişi
const TC_YENI2 = tcUret('539226143');
const VKN_ILGAZ = vknUret('482019375');
const VKN_YENI = vknUret('604918273');
const VKN_YENI2 = vknUret('715829364');
const VKN_BOZUK = vknBozuk('826730455');

const LISTELER = {
  urunler: [{ id: 1, ad: 'Kayısı' }], ulkeler: [{ id: 1, ad: 'Rusya' }], belgeTipleri: [{ id: 1, ad: 'Fatura' }],
  sifatlar: [{ id: 1, ad: 'İhracat' }, { id: 2, ad: 'Komisyoncu' }], isletmeTurleri: [{ id: 1, ad: 'Hal' }],
  bildirimTurleri: [{ id: 1, ad: 'Satış' }, { id: 2, ad: 'Satın Alım' }],
};
const TIPLER = [{ kod: 'musteri', ad: 'Müşteri' }, { kod: 'tedarikci', ad: 'Tedarikçi' }, { kod: 'mustahsil', ad: 'Müstahsil' }];
const tipAdi = (kod) => (TIPLER.find(t => t.kod === kod) || {}).ad || kod;

let havuz, istekler, sonId, csrfKip = 'normal', csrf403 = 0, kayitliSifatOneri = [];
let izin = { ekle: true, duzenle: true }, uygunsuz = 2, semaVar = true;
const kart = (o) => Object.assign({ kod: 'C' + String(o.id).padStart(4, '0'), cep: '', dogum: '', sifatId: null, hizli: false, tip: 'musteri', tipAd: 'Müşteri' }, o);
function sifirla() {
  sonId = 100; istekler = [];
  havuz = [
    kart({ id: 1, tc: TC_A, ad: 'İNCİR ÜRETİCİSİ ÇOK UZUN BİR ÜNVAN ADI TAŞMA DENEMESİ İÇİN YAZILDI', cep: '05321234567', dogum: '1980-01-02', sifatId: 2, tip: 'mustahsil', tipAd: 'Müstahsil' }),
    kart({ id: 2, tc: VKN_ILGAZ, ad: 'Ilgaz Tarım Ltd.', sifatId: 2, hizli: true }),
    kart({ id: 31, tc: TC_B, ad: 'Müstahsil Deneme', tip: 'mustahsil', tipAd: 'Müstahsil' }),
    kart({ id: 32, tc: vknUret('937641566'), ad: 'Zeta <img src=x onerror="window.__xss=1"> Gıda', tip: 'tedarikci', tipAd: 'Tedarikçi' }),
  ];
  for (let i = 3; i <= 28; i++) havuz.push(kart({ id: i, tc: vknUret(String(200000000 + i * 7919)), ad: 'Tedarikçi Firma ' + i, tip: 'tedarikci', tipAd: 'Tedarikçi' }));
}
sifirla();
const VKN_SAYI = () => havuz.filter(k => k.tc.length === 10).length;
const TC_SAYI = () => havuz.filter(k => k.tc.length === 11).length;

const sunucu = http.createServer((q, s) => {
  if (q.url.startsWith('/app.html')) {
    s.setHeader('Content-Type', 'text/html; charset=utf-8');
    s.end(fs.readFileSync(path.join(KOK, 'halkayit', 'app.html'), 'utf8').replace('__CSRF_TOKEN__', csrfKip === 'yertutucu' ? '__CSRF_TOKEN__' : 'tok123'));
  } else { s.statusCode = 404; s.end(); }
});

(async () => {
  await new Promise(r => sunucu.listen(0, r));
  const port = sunucu.address().port;
  const tarayici = await chromium.launch();
  const ctx = await tarayici.newContext({ viewport: { width: 1280, height: 800 } });
  const sayfa = await ctx.newPage();
  const hatalar = [];
  sayfa.on('pageerror', e => hatalar.push(e.message));
  sayfa.on('dialog', d => { sayfa._dlg = d.message(); d.accept(); });

  await sayfa.route('**/api.php*', async (route) => {
    const r = route.request();
    const action = new URL(r.url()).searchParams.get('action');
    let g = {}; try { g = JSON.parse(r.postData() || '{}'); } catch (e) {}
    istekler.push({ action, govde: g, csrf: r.headers()['x-csrf-token'] });
    const j = (o, st) => route.fulfill({ status: st || 200, contentType: 'application/json', body: JSON.stringify(o) });
    switch (action) {
      case 'firmalar': return j({ firmalar: [{ id: 7, ad: 'Test Firma', vergiNo: '1111111111', renk: 'teal' }] });
      case 'sonlar': return j({ ulkeler: [], urunler: [] });
      case 'listeler': return j(LISTELER);
      case 'taslaklar': case 'gonderilenler': return j({ taslaklar: [], gonderilenler: [] });
      case 'stok': case 'kunyeler': return j({ kunyeler: [], stok: [] });
      case 'csrf': return j({ csrf: 'taze456' });
      case 'kayitli_kisi': return j({ kisi: { tcVkn: g.tcVkn, durum: 'NOT_REGISTERED', kayitliMi: false, sifatlar: kayitliSifatOneri } });
      case 'cari_kisiler':
        if (!semaVar) return j({ kisiler: [], sema: false, uygunsuz: 0, izin: { ekle: false, duzenle: false }, mesaj: 'Cari şeması kurulu değil — <b>migrate</b> panelinden kurun.' });
        return j({ kisiler: havuz, sema: true, uygunsuz, izin, tipler: TIPLER.concat([{ kod: 'personel', ad: 'Personel' }]) });
      case 'cari_kisi_kaydet': {
        // csrf_check() biçimi: 403 + {ok,error,code} ('hata' YOK)
        if (g.ad === 'CSRF-BIR' && csrf403++ < 1) return j({ ok: false, error: 'Güvenlik doğrulaması başarısız.', code: 403 }, 403);
        if (g.ad === 'CSRF-DENEME') return j({ ok: false, error: 'Güvenlik doğrulaması başarısız.', code: 403 }, 403);
        if (!g.id && havuz.some(x => x.tc === g.tc)) return j({ hata: 'Bu kimlik başka bir cari kartta kayıtlı: C0002 · Ilgaz Tarım Ltd.' }, 409);
        let k;
        if (g.id) {
          k = havuz.find(x => x.id === g.id);
          if (!k) return j({ hata: 'Cari kart bulunamadı.' }, 404);
          if (k.tc !== g.tc) return j({ hata: 'Kimlik buradan değiştirilemez — Cari Kartları\'ndan düzenleyin.' }, 422);
          Object.assign(k, { ad: g.ad, cep: g.cep, dogum: g.tc.length === 11 ? g.dogum : '', sifatId: g.sifatId || null });
          return j({ tamam: true, kisi: k });
        }
        const tip = g.tip || (g.tc.length === 11 ? 'mustahsil' : 'musteri');
        k = kart({ id: ++sonId, tc: g.tc, ad: g.ad, cep: g.cep, dogum: g.tc.length === 11 ? g.dogum : '', sifatId: g.sifatId || null, tip, tipAd: tipAdi(tip), hizli: true });
        havuz.unshift(k);
        return j({ tamam: true, kisi: k, uyari: 'Eksik alanlar: Vergi dairesi, <b>Adres</b>' });
      }
      default: return j({});
    }
  });

  await sayfa.goto('http://127.0.0.1:' + port + '/app.html');
  await sayfa.click('.firma-kart:not(.firma-ekle)');
  await sayfa.click('#btnEBildirim');
  await sayfa.waitForSelector('#sTur option:nth-child(2)', { state: 'attached' });
  await sayfa.selectOption('#sTur', { label: 'Satın Alım' });
  await sayfa.waitForTimeout(200);

  ok('karşı taraf bloğu + Kişi Seç butonu görünür', await sayfa.isVisible('#btnKisiSec'));
  ok('eski #ikSonSecim kalmadı', await sayfa.locator('#ikSonSecim').count() === 0);
  { const kay = fs.readFileSync(path.join(KOK, 'halkayit', 'app.html'), 'utf8');
    ok('statik: rota cari_kisiler + cari_kisi_kaydet, gövde CSRF listesinde', kay.includes("'GET /api/cari_kisiler': 'cari_kisiler'") &&
       kay.includes("'POST /api/cari_kisi_kaydet': 'cari_kisi_kaydet'") && /API_GOVDE_CSRF = \{[^}]*cari_kisi_kaydet: 1/.test(kay));
    ok('statik: kisiSil / kisi_sil çağrısı yok, eski içerik gizleme kuralı kalktı', !kay.includes('kisiSil') && !kay.includes("api('/api/kisi_sil'") &&
       !kay.includes("api('/api/kisiler')") && !kay.includes('icx-kisi_havuzu'));
    ok('statik: kişi penceresi sınıf/id adlarında "ad" parçası yok', !/class="[^"]*\bkisi-ad\b|'kisi-ad\b|id="kfAd/.test(kay)); }

  const bekle = () => sayfa.waitForTimeout(400);
  const say = () => sayfa.locator('.kisi-satir').count();
  const tasma = () => sayfa.evaluate(() => document.documentElement.scrollWidth > innerWidth + 1 ||
    [...document.querySelectorAll('#kisiPencere *, #kisiForm *')].some(e => e.offsetParent && e.getBoundingClientRect().right > innerWidth + 1));
  const satir = (metin) => sayfa.locator('.kisi-satir').filter({ hasText: metin }).first();

  // ---- Aç + liste ----
  await sayfa.click('#btnKisiSec'); await bekle();
  ok('pencere açılır, başlık "Satıcı Seç"', await sayfa.isVisible('#kisiPencere') && (await sayfa.textContent('#kisiPencereBaslik')) === 'Satıcı Seç');
  ok('arama kutusuna odak', await sayfa.evaluate(() => document.activeElement.id) === 'kisiAra');
  ok('cari_kisiler isteği gitti (eski kisiler gitmedi)', istekler.some(i => i.action === 'cari_kisiler') && !istekler.some(i => i.action === 'kisiler'));
  ok('cari_kisiler gövdesinde csrf yok (salt okunur)', istekler.filter(i => i.action === 'cari_kisiler').every(i => !('csrf' in i.govde)));
  ok('liste çizildi (' + havuz.length + ' satır)', await say() === havuz.length);
  ok('VKN/TC rozetleri (kimlik rozeti ilk sırada)', (await sayfa.locator('.kisi-satir').nth(0).locator('.kisi-rozet').first().textContent()) === 'VKN' &&
     (await sayfa.locator('.kisi-satir').nth(1).locator('.kisi-rozet').first().textContent()) === 'TC');
  { const adlar = await sayfa.locator('.kisi-satir .kisi-isim').allTextContents();
    const kol = new Intl.Collator('tr', { sensitivity: 'base', numeric: true });
    ok('liste A→Z sıralı (Türkçe)', adlar.every((x, i) => i === 0 || kol.compare(adlar[i - 1], x) <= 0) &&
       adlar[0].startsWith('Ilgaz') && adlar[1].startsWith('İNCİR'), adlar.slice(0, 4).join(' | ')); }
  { const il = satir('Ilgaz');
    const t = await il.textContent();
    ok('satır: cari tipi rozeti (tipAd)', (await il.locator('.kisi-rozet.kisi-tip').textContent()) === 'Müşteri');
    ok('satır: sıfat rozeti (katalog adı)', (await il.locator('.kisi-rozet.kisi-sifat').textContent()) === 'Komisyoncu');
    ok('satır: hızlı eklenen kartta "eksik bilgili" rozeti', (await il.locator('.kisi-rozet.kisi-eksik').textContent()) === 'eksik bilgili');
    ok('satır: alt satırda kimlik · cari kod', (await il.locator('.kisi-kunye').textContent()) === VKN_ILGAZ + ' · C0002', await il.locator('.kisi-kunye').textContent());
    ok('satır: VKN\'de "doğum yok" notu YOK', !t.includes('doğum yok'));
    const is = satir('İNCİR');
    ok('satır: TC + doğumlu → not yok, alt satır kimlik · cep · kod', !(await is.textContent()).includes('doğum yok') &&
       (await is.locator('.kisi-kunye').textContent()) === TC_A + ' · 05321234567 · C0001');
    ok('satır: eksik bilgili rozeti yalnız hızlı kartta', await is.locator('.kisi-eksik').count() === 0);
    ok('satır: TC + doğumsuz → "doğum yok" notu', (await satir('Müstahsil Deneme').textContent()).includes('doğum yok')); }
  ok('sil düğmesi YOK; her satırda yalnız ✏️', await sayfa.evaluate(() => {
    const s = [...document.querySelectorAll('.kisi-satir')];
    return s.every(x => x.querySelectorAll('.kisi-ikon').length === 1 && x.querySelector('.kisi-ikon').textContent === '✏️') &&
      !document.querySelector('#kisiPencere [aria-label="Sil"]') && !document.getElementById('kisiListe').textContent.includes('🗑');
  }));
  ok('kullanıcı verisi textContent (img etiketi çalışmadı)', await sayfa.evaluate(() => !window.__xss && !document.querySelector('#kisiListe img')) &&
     (await satir('Zeta').locator('.kisi-isim').textContent()).includes('<img'));
  ok('"➕ Yeni Cari" görünür (izin.ekle)', await sayfa.isVisible('#btnKisiYeni') && (await sayfa.textContent('#btnKisiYeni')).includes('Yeni Cari'));
  ok('uygunsuz notu: "… 2 cari kart listelenmedi."', await sayfa.isVisible('#kisiUygunsuz') &&
     (await sayfa.textContent('#kisiUygunsuz')) === 'Kimliği (TC/VKN) eksik ya da geçersiz 2 cari kart listelenmedi.');

  // ---- Arama (Türkçe İ/ı) ----
  await sayfa.fill('#kisiAra', 'ILGAZ');
  ok('arama "ILGAZ" → Ilgaz (I→ı)', await say() === 1);
  await sayfa.fill('#kisiAra', 'İNCİR');
  ok('arama "İNCİR" → 1 sonuç', await say() === 1);
  await sayfa.fill('#kisiAra', VKN_ILGAZ);
  ok('VKN ile arama', await say() === 1);
  await sayfa.fill('#kisiAra', 'zzzz');
  ok('boş sonuç mesajı', (await sayfa.textContent('#kisiListe')).includes('uyan kişi yok'));
  await sayfa.fill('#kisiAra', '');

  // ---- Tür süzgeci: Tümü / Firma (VKN) / Müstahsil (TC) ----
  const aktifBtn = () => sayfa.evaluate(() => [...document.querySelectorAll('#kisiFiltre .kisi-fbtn.aktif')].map(b => b.textContent.trim()).join(','));
  ok('filtre: 3 buton, varsayılan Tümü aktif', await sayfa.locator('#kisiFiltre .kisi-fbtn').count() === 3 && await aktifBtn() === 'Tümü');
  await sayfa.click('#kisiFiltre [data-kisi-tur="firma"]');
  ok('filtre Firma → yalnız VKN (' + VKN_SAYI() + ')', await say() === VKN_SAYI() && await sayfa.evaluate(() => [...document.querySelectorAll('.kisi-rozet.kisi-kimlik')].every(r => r.textContent === 'VKN')));
  ok('filtre: Firma düğmesi aktif', await aktifBtn() === 'Firma');
  await sayfa.click('#kisiFiltre [data-kisi-tur="mustahsil"]');
  ok('filtre Müstahsil → yalnız TC (' + TC_SAYI() + ')', await say() === TC_SAYI() && await sayfa.evaluate(() => [...document.querySelectorAll('.kisi-rozet.kisi-kimlik')].every(r => r.textContent === 'TC')));
  await sayfa.fill('#kisiAra', 'Ilgaz');
  ok('Müstahsil + arama "Ilgaz" → boş mesaj', await say() === 0 && (await sayfa.textContent('#kisiListe')).includes('uyan kişi yok'));
  await sayfa.click('#kisiFiltre [data-kisi-tur="firma"]');
  ok('Firma + arama "Ilgaz" → 1 (AND)', await say() === 1);
  await sayfa.fill('#kisiAra', 'İNCİR');
  ok('Firma + arama "İNCİR" → 0', await say() === 0);
  await sayfa.click('#kisiFiltre [data-kisi-tur=""]');
  ok('Tümü + arama "İNCİR" → 1', await say() === 1 && await aktifBtn() === 'Tümü');
  await sayfa.fill('#kisiAra', '');
  await sayfa.click('#kisiFiltre [data-kisi-tur="firma"]');
  await sayfa.keyboard.press('Escape'); await bekle();
  await sayfa.click('#btnKisiSec'); await bekle();
  ok('yeniden açınca Tümü\'ne döner (tam liste)', await aktifBtn() === 'Tümü' && await say() === havuz.length);
  ok('filtre düğmeleri 390px tek satır', await (async () => {
    await sayfa.setViewportSize({ width: 390, height: 780 }); await sayfa.waitForTimeout(150);
    const r = await sayfa.evaluate(() => { const t = [...document.querySelectorAll('#kisiFiltre .kisi-fbtn')].map(b => b.getBoundingClientRect()); return { tek: t.every(x => Math.abs(x.top - t[0].top) < 1), sig: t.every(x => x.right <= innerWidth) }; });
    await sayfa.setViewportSize({ width: 1280, height: 800 }); await sayfa.waitForTimeout(150);
    return r.tek && r.sig;
  })());
  ok('1280px yatay taşma yok', !(await tasma()));
  ok('VKN ad rengi koyu kırmızı (--plaka), TC ad rengi farklı', await sayfa.evaluate(() => {
    const renk = (el) => getComputedStyle(el).color;
    const s = [...document.querySelectorAll('#kisiListe .kisi-satir')];
    const v = s.find(x => x.querySelector('.kisi-kimlik').textContent === 'VKN');
    const t = s.find(x => x.querySelector('.kisi-kimlik').textContent === 'TC');
    if (!v || !t) return false;
    const plaka = getComputedStyle(document.documentElement).getPropertyValue('--plaka').trim();
    const probe = document.createElement('span'); probe.style.color = plaka; document.body.appendChild(probe);
    const beklenen = renk(probe); probe.remove();
    return renk(v.querySelector('.kisi-isim')) === beklenen && renk(t.querySelector('.kisi-isim')) !== beklenen;
  }));

  // ---- Seç → canlı HKS doğrulaması ----
  istekler.length = 0;
  await sayfa.locator('.kisi-satir').nth(0).click(); await bekle();   // A→Z: ilk satır Ilgaz (VKN)
  ok('satır tıklanınca pencere kapanır', !(await sayfa.isVisible('#kisiPencere')));
  ok('#oIkTc doldu', (await sayfa.inputValue('#oIkTc')) === VKN_ILGAZ);
  ok('kayitli_kisi isteği gitti (canlı doğrulama)', istekler.some(i => i.action === 'kayitli_kisi' && i.govde.tcVkn === VKN_ILGAZ));
  ok('"Seçili:" satırı', (await sayfa.textContent('#kisiSecili')).includes('Seçili: Ilgaz Tarım Ltd. — ' + VKN_ILGAZ));
  ok('odak Kişi Seç butonunda', await sayfa.evaluate(() => document.activeElement.id) === 'btnKisiSec');
  await sayfa.fill('#oIkTc', '123');
  ok('TC elle değişince "Seçili" temizlenir', !(await sayfa.isVisible('#kisiSecili')));

  // ---- Yeni Cari: form, tip varsayılanı, istemci doğrulaması ----
  await sayfa.click('#btnKisiSec'); await bekle();
  istekler.length = 0;
  await sayfa.click('#btnKisiYeni'); await bekle();
  ok('Yeni Cari formu açılır (boş), başlık "Yeni Cari Kart"', await sayfa.isVisible('#kisiForm') && (await sayfa.inputValue('#kfTc')) === '' &&
     (await sayfa.textContent('#kisiFormBaslik')) === 'Yeni Cari Kart');
  ok('yeni kartta kimlik düzenlenebilir, "Cari Kartları\'ndan değişir" notu gizli', !(await sayfa.evaluate(() => document.getElementById('kfTc').readOnly)) && !(await sayfa.isVisible('#kfTcNot')));
  ok('cari tipi seçimi görünür, personel YOK', await sayfa.isVisible('#kfTip') &&
     JSON.stringify(await sayfa.$$eval('#kfTip option', o => o.map(x => x.value))) === JSON.stringify(['musteri', 'tedarikci', 'mustahsil']));
  ok('sıfat select dolu (katalog)', await sayfa.locator('#kfSifat option').count() === 3);
  ok('tip varsayılanı (TC boş) → musteri', (await sayfa.inputValue('#kfTip')) === 'musteri');
  await sayfa.fill('#kfTc', TC_OK);
  ok('11 hane → tip mustahsil', (await sayfa.inputValue('#kfTip')) === 'mustahsil');
  await sayfa.fill('#kfTc', VKN_YENI);
  ok('10 hane → tip musteri', (await sayfa.inputValue('#kfTip')) === 'musteri');
  await sayfa.selectOption('#kfTip', 'tedarikci');
  await sayfa.fill('#kfTc', TC_OK);
  ok('elle seçilen tip TC değişince EZİLMEZ', (await sayfa.inputValue('#kfTip')) === 'tedarikci');
  ok('ad etiketi her zaman zorunlu (*)', (await sayfa.textContent('label[for="kfIsim"]')).includes('*') && !(await sayfa.textContent('label[for="kfIsim"]')).includes('opsiyonel'));
  const yokKaydet = () => !istekler.some(i => i.action === 'cari_kisi_kaydet');
  await sayfa.fill('#kfTc', '12345678901'); await sayfa.fill('#kfIsim', 'Deneme');
  await sayfa.click('#btnKisiFormKaydet');
  ok('geçersiz TC: hata görünür, istek YOK, form açık', (await sayfa.isVisible('#kisiFormMesaj')) && yokKaydet() && await sayfa.isVisible('#kisiForm'));
  await sayfa.fill('#kfTc', VKN_BOZUK);
  await sayfa.click('#btnKisiFormKaydet');
  ok('geçersiz VKN (GİB algoritması): hata, istek YOK', (await sayfa.textContent('#kisiFormMesaj')).includes('Vergi No') && yokKaydet());
  await sayfa.fill('#kfTc', '2222222222');
  await sayfa.click('#btnKisiFormKaydet');
  ok('2222222222 (yurt dışı VKN): hata, istek YOK', (await sayfa.textContent('#kisiFormMesaj')).includes('yurt dışı') && yokKaydet());
  await sayfa.fill('#kfTc', VKN_YENI); await sayfa.fill('#kfIsim', 'X');
  await sayfa.click('#btnKisiFormKaydet');
  ok('VKN\'de de ad zorunlu (≥2): hata, istek YOK', (await sayfa.textContent('#kisiFormMesaj')).includes('zorunlu') && yokKaydet());
  // 409 (tekillik) formda
  await sayfa.fill('#kfTc', VKN_ILGAZ); await sayfa.fill('#kfIsim', 'Deneme');
  await sayfa.click('#btnKisiFormKaydet'); await sayfa.waitForTimeout(250);
  ok('sunucu 409 formda görünür, form kapanmaz', (await sayfa.textContent('#kisiFormMesaj')).includes('başka bir cari kartta') && await sayfa.isVisible('#kisiForm'));
  // CSRF reddi (csrf_check JSON biçimi) formda anlaşılır metinle görünür
  await sayfa.fill('#kfTc', TC_OK); await sayfa.fill('#kfIsim', 'CSRF-DENEME');
  await sayfa.click('#btnKisiFormKaydet'); await sayfa.waitForTimeout(300);
  ok('CSRF 403: csrf_check mesajı formda (HTTP 403 değil)',
     (await sayfa.textContent('#kisiFormMesaj')).includes('Güvenlik doğrulaması') && await sayfa.isVisible('#kisiForm'),
     await sayfa.textContent('#kisiFormMesaj'));
  // Geçerli kayıt (tip otomatik: 11 hane → mustahsil; elle seçim yeni açılışta sıfırlanır)
  await sayfa.click('#btnKisiFormIptal'); await sayfa.click('#btnKisiYeni'); await bekle();
  await sayfa.fill('#kfTc', TC_OK); await sayfa.fill('#kfIsim', 'Yeni Müstahsil'); await sayfa.fill('#kfCep', '0532 111 22 33');
  await sayfa.fill('#kfDogum', '1990-05-06'); await sayfa.selectOption('#kfSifat', '1');
  istekler.length = 0;
  await sayfa.click('#btnKisiFormKaydet'); await bekle();
  const kk = istekler.find(i => i.action === 'cari_kisi_kaydet');
  ok('cari_kisi_kaydet gövdesi (tc, ad, tip, cep, dogum, sifatId; id YOK)', !!kk && kk.govde.tc === TC_OK && kk.govde.ad === 'Yeni Müstahsil' &&
     kk.govde.tip === 'mustahsil' && kk.govde.cep === '05321112233' && kk.govde.dogum === '1990-05-06' && kk.govde.sifatId === 1 && !('id' in kk.govde),
     JSON.stringify(kk && kk.govde));
  // önceki CSRF-403 denemesi token'ı /api/csrf ile tazeledi → artık taze token gider
  ok('X-CSRF-Token başlığı + gövde csrf (tazelenmiş)', !!kk && kk.csrf === 'taze456' && kk.govde.csrf === 'taze456', String(kk && kk.csrf));
  ok('eski kisi_kaydet ucu KULLANILMADI', !istekler.some(i => i.action === 'kisi_kaydet' || i.action === 'kisiler'));
  ok('form kapandı, liste yenilendi, yeni kart vurgulu',
     !(await sayfa.isVisible('#kisiForm')) && (await sayfa.locator('.kisi-satir.vurgu').textContent()).includes('Yeni Müstahsil'));
  ok('vurgulu satırda tip Müstahsil + eksik bilgili rozeti', (await sayfa.locator('.kisi-satir.vurgu .kisi-tip').textContent()) === 'Müstahsil' &&
     await sayfa.locator('.kisi-satir.vurgu .kisi-eksik').count() === 1);
  ok('uyari pencerede bilgi satırı (textContent)', await sayfa.isVisible('#kisiUyari') &&
     (await sayfa.textContent('#kisiUyari')) === 'Eksik alanlar: Vergi dairesi, <b>Adres</b>' && await sayfa.locator('#kisiUyari b').count() === 0);
  // VKN yeni kart (tip seçimi elle → tedarikci gider)
  await sayfa.click('#btnKisiYeni'); await bekle();
  await sayfa.fill('#kfTc', VKN_YENI); await sayfa.fill('#kfIsim', 'Yeni Tedarik A.Ş.'); await sayfa.selectOption('#kfTip', 'tedarikci');
  istekler.length = 0;
  await sayfa.click('#btnKisiFormKaydet'); await bekle();
  const vk = istekler.find(i => i.action === 'cari_kisi_kaydet');
  ok('VKN yeni kart: tip=tedarikci, sifatId null, id yok', !!vk && vk.govde.tip === 'tedarikci' && vk.govde.sifatId === null && !('id' in vk.govde), JSON.stringify(vk && vk.govde));

  // ---- Düzenle ----
  await satir('Yeni Müstahsil').locator('.kisi-ikon').click(); await bekle();
  ok('Düzenle dolu açılır, satır seçimi tetiklenmez',
     (await sayfa.inputValue('#kfIsim')) === 'Yeni Müstahsil' && (await sayfa.inputValue('#kfDogum')) === '1990-05-06' &&
     (await sayfa.inputValue('#kfSifat')) === '1' && await sayfa.isVisible('#kisiPencere'));
  ok('Düzenle: başlık "Cari Kartı Düzenle"', (await sayfa.textContent('#kisiFormBaslik')) === 'Cari Kartı Düzenle');
  ok('Düzenle: #kfTc readonly + not görünür, tip gizli', await sayfa.evaluate(() => document.getElementById('kfTc').readOnly) &&
     await sayfa.isVisible('#kfTcNot') && !(await sayfa.isVisible('#kfTip')));
  ok('Düzenle: odak ad alanında', await sayfa.evaluate(() => document.activeElement.id) === 'kfIsim');
  await sayfa.fill('#kfIsim', 'Düzeltilmiş Ad');
  istekler.length = 0;
  await sayfa.click('#btnKisiFormKaydet'); await bekle();
  const du = istekler.find(i => i.action === 'cari_kisi_kaydet');
  ok('düzenleme gövdesi: id var, tc aynı, tip YOK', !!du && du.govde.id === 101 && du.govde.tc === TC_OK && !('tip' in du.govde) && du.govde.ad === 'Düzeltilmiş Ad', JSON.stringify(du && du.govde));
  ok('düzenleme sonrası liste güncel, uyarı satırı temizlendi', (await sayfa.locator('.kisi-satir.vurgu').textContent()).includes('Düzeltilmiş Ad') && !(await sayfa.isVisible('#kisiUyari')));
  // kimlik değişimi sunucuda 422 (readonly'ye rağmen betikle değiştirilirse) → formda
  await satir('Düzeltilmiş Ad').locator('.kisi-ikon').click(); await bekle();
  await sayfa.evaluate((v) => { document.getElementById('kfTc').value = v; }, TC_YENI2);
  await sayfa.click('#btnKisiFormKaydet'); await sayfa.waitForTimeout(300);
  ok('kimlik değişimi 422 mesajı formda', (await sayfa.textContent('#kisiFormMesaj')).includes('Kimlik buradan değiştirilemez') && await sayfa.isVisible('#kisiForm'));
  await sayfa.click('#btnKisiFormIptal');
  await satir('Ilgaz').locator('.kisi-ikon').click(); await bekle();
  ok('düzenlemede sıfat dolu (Ilgaz → 2)', (await sayfa.inputValue('#kfSifat')) === '2');
  await sayfa.click('#btnKisiFormIptal');
  // Yeni form düzenlemeden sonra açılınca readonly/not/tip sıfırlanır
  await sayfa.click('#btnKisiYeni'); await bekle();
  ok('düzenlemeden sonra Yeni: kfTc yazılabilir, tip görünür, başlık yeni',
     !(await sayfa.evaluate(() => document.getElementById('kfTc').readOnly)) && await sayfa.isVisible('#kfTip') &&
     !(await sayfa.isVisible('#kfTcNot')) && (await sayfa.textContent('#kisiFormBaslik')) === 'Yeni Cari Kart' && (await sayfa.inputValue('#kfTc')) === '');

  // ---- CSRF: ilk 403 → /api/csrf → yeniden deneme ----
  await sayfa.fill('#kfTc', VKN_YENI2); await sayfa.fill('#kfIsim', 'CSRF-BIR');
  istekler.length = 0; csrf403 = 0;
  await sayfa.click('#btnKisiFormKaydet'); await bekle();
  const ak = istekler.map(i => i.action);
  ok('403 → /api/csrf → tekrar → başarılı', JSON.stringify(ak.filter(a => a !== 'cari_kisiler')) === JSON.stringify(['cari_kisi_kaydet', 'csrf', 'cari_kisi_kaydet']) && !(await sayfa.isVisible('#kisiForm')), ak.join(','));
  const son2 = istekler.filter(i => i.action === 'cari_kisi_kaydet')[1];
  ok('tekrarda taze token başlıkta + gövdede', !!son2 && son2.csrf === 'taze456' && son2.govde.csrf === 'taze456', JSON.stringify(son2 && [son2.csrf, son2.govde.csrf]));
  ok('gövdeye csrf yalnız yazan uçlarda (okuma uçlarında yok)', istekler.filter(i => !['cari_kisi_kaydet', 'kisi_kaydet', 'kisi_sil', 'firma_kaydet', 'firma_sil',
    'listeler_yenile', 'taslak_kaydet', 'taslak_sil', 'taslak_gonder', 'belirsiz_isaret_kapat'].includes(i.action)).every(i => !('csrf' in i.govde)));
  // kalıcı 403'te döngü yok
  await sayfa.click('#btnKisiYeni'); await bekle();
  await sayfa.fill('#kfTc', TC_OK); await sayfa.fill('#kfIsim', 'CSRF-DENEME');
  istekler.length = 0;
  await sayfa.click('#btnKisiFormKaydet'); await bekle();
  ok('kalıcı 403: tam 2 deneme, mesaj formda', istekler.filter(i => i.action === 'cari_kisi_kaydet').length === 2 && istekler.filter(i => i.action === 'csrf').length === 1 &&
     (await sayfa.textContent('#kisiFormMesaj')).includes('Güvenlik doğrulaması'));
  await sayfa.click('#btnKisiFormIptal');

  // ---- Seçimde sıfat: kayitli_kisi farklı sıfat önerse de kişinin sıfatı ----
  kayitliSifatOneri = [1];
  await sayfa.fill('#kisiAra', 'Ilgaz');
  istekler.length = 0;
  await sayfa.locator('.kisi-satir').first().click(); await bekle();
  ok('kişi seçilince #sIkSifat = kişinin sıfatı (2)', (await sayfa.inputValue('#sIkSifat')) === '2', await sayfa.inputValue('#sIkSifat'));
  kayitliSifatOneri = [];
  await sayfa.click('#btnKisiSec'); await bekle();
  await sayfa.fill('#kisiAra', 'Müstahsil Deneme');
  await sayfa.locator('.kisi-satir').first().click(); await bekle();
  ok('sıfatsız kişi: #sIkSifat boş', (await sayfa.inputValue('#sIkSifat')) === '');
  ok('kayıtsız TC kişi: karşı taraf adı listeden doldu', (await sayfa.inputValue('#oIkAd')) === 'Müstahsil Deneme');

  // ---- Esc sırası + arka plan ----
  await sayfa.click('#btnKisiSec'); await bekle();
  await satir('İNCİR').locator('.kisi-ikon').click(); await bekle();
  await sayfa.keyboard.press('Escape'); await bekle();
  ok('Esc önce formu kapatır, pencere açık', !(await sayfa.isVisible('#kisiForm')) && await sayfa.isVisible('#kisiPencere'));
  await sayfa.keyboard.press('Escape'); await bekle();
  ok('ikinci Esc pencereyi kapatır, odak butonda', !(await sayfa.isVisible('#kisiPencere')) &&
     await sayfa.evaluate(() => document.activeElement.id) === 'btnKisiSec');
  await sayfa.click('#btnKisiSec'); await bekle();
  await sayfa.mouse.click(5, 5); await bekle();
  ok('arka plana tıklayınca kapanır', !(await sayfa.isVisible('#kisiPencere')));
  await sayfa.click('#btnKisiSec'); await bekle();
  ok('yeniden açınca uyarı satırı temiz', !(await sayfa.isVisible('#kisiUyari')));
  await sayfa.keyboard.press('Escape'); await bekle();

  // ---- İzin bayrakları ----
  const izinDene = async (iz, u) => {
    izin = iz; uygunsuz = u;
    await sayfa.click('#btnKisiSec'); await bekle();
    const r = await sayfa.evaluate(() => ({
      ikon: document.querySelectorAll('#kisiListe .kisi-ikon').length,
      yeni: !!document.getElementById('btnKisiYeni').offsetParent,
      uyg: !!document.getElementById('kisiUygunsuz').offsetParent,
      alt: !!document.getElementById('kisiAltCubuk').offsetParent,
      satir: document.querySelectorAll('#kisiListe .kisi-satir').length,
    }));
    await sayfa.keyboard.press('Escape'); await bekle();
    return r;
  };
  { const r = await izinDene({ ekle: false, duzenle: false }, 0);
    ok('izin yok: ✏️ yok, Yeni Cari yok, alt çubuk gizli, liste yine dolu', r.ikon === 0 && !r.yeni && !r.uyg && !r.alt && r.satir === havuz.length, JSON.stringify(r)); }
  { const r = await izinDene({ ekle: false, duzenle: true }, 0);
    ok('yalnız duzenle: ✏️ var, Yeni Cari yok', r.ikon === havuz.length && !r.yeni, JSON.stringify(r)); }
  { const r = await izinDene({ ekle: true, duzenle: false }, 0);
    ok('yalnız ekle: Yeni Cari var, ✏️ yok, uygunsuz notu yok (0)', r.ikon === 0 && r.yeni && !r.uyg && r.alt, JSON.stringify(r)); }
  { const r = await izinDene({ ekle: false, duzenle: false }, 5);
    ok('izin yok + uygunsuz 5: not görünür (alt çubuk açık), Yeni yok', r.uyg && r.alt && !r.yeni, JSON.stringify(r)); }
  { const r = await izinDene(undefined, 0);
    ok('izin alanı yoksa güvenli varsayılan: ✏️ ve Yeni yok', r.ikon === 0 && !r.yeni, JSON.stringify(r)); }

  // ---- Şema yok / boş liste ----
  izin = { ekle: true, duzenle: true }; uygunsuz = 2; semaVar = false;
  await sayfa.click('#btnKisiSec'); await bekle();
  ok('şema yok: liste yerine sunucu mesajı (textContent)', (await sayfa.textContent('#kisiListe')) === 'Cari şeması kurulu değil — <b>migrate</b> panelinden kurun.' &&
     await sayfa.locator('#kisiListe b').count() === 0 && await say() === 0);
  ok('şema yok: Yeni Cari ve uygunsuz notu gizli', !(await sayfa.isVisible('#btnKisiYeni')) && !(await sayfa.isVisible('#kisiUygunsuz')));
  await sayfa.click('#kisiFiltre [data-kisi-tur="firma"]'); await sayfa.fill('#kisiAra', 'abc');
  ok('şema yok: süzgeç/arama da mesajı korur', (await sayfa.textContent('#kisiListe')).includes('Cari şeması kurulu değil'));
  await sayfa.keyboard.press('Escape'); await bekle();
  semaVar = true;
  const yedek = havuz; havuz = [];
  await sayfa.click('#btnKisiSec'); await bekle();
  ok('boş cari: "Caride HKS\'e uygun (geçerli TC/VKN\'li) kart yok."', (await sayfa.textContent('#kisiListe')) === 'Caride HKS\'e uygun (geçerli TC/VKN\'li) kart yok.');
  await sayfa.keyboard.press('Escape'); await bekle();
  havuz = yedek;

  // ---- Mobil 390px ----
  await sayfa.setViewportSize({ width: 390, height: 780 }); await bekle();
  await sayfa.click('#btnKisiSec'); await bekle();
  ok('390px yatay taşma yok', !(await tasma()));
  ok('390px pencere alttan sayfa (alt kenar ekranın altında)', await sayfa.evaluate(() => {
    const r = document.querySelector('#kisiPencere .kisi-dlg').getBoundingClientRect();
    return Math.abs(r.bottom - innerHeight) <= 1 && r.left <= 1 && r.right >= innerWidth - 1;
  }));
  const govde = await sayfa.evaluate(() => { const g = document.getElementById('kisiListe'); return { sh: g.scrollHeight, ch: g.clientHeight }; });
  ok('gövde kaydırılabilir', govde.sh > govde.ch, JSON.stringify(govde));
  await sayfa.evaluate(() => { const g = document.getElementById('kisiListe'); g.scrollTop = g.scrollHeight; });
  await sayfa.waitForTimeout(100);
  const son = sayfa.locator('.kisi-satir').last();
  const kutu = await sayfa.evaluate(() => {
    const g = document.getElementById('kisiListe').getBoundingClientRect();
    const l = [...document.querySelectorAll('.kisi-satir')].pop().getBoundingClientRect();
    const a = document.querySelector('#kisiPencere .kisi-alt').getBoundingClientRect();
    const y = document.getElementById('btnKisiYeni').getBoundingClientRect();
    return { altSatir: l.bottom, govdeAlt: g.bottom, altBtnUst: a.top, altBtnAlt: a.bottom, yeniSag: y.right, yeniGen: y.width, vh: innerHeight, vw: innerWidth };
  });
  ok('son satır kaydırınca görünür', kutu.altSatir <= kutu.govdeAlt + 1, JSON.stringify(kutu));
  ok('alt çubuk ekran içinde, Yeni Cari tam görünür (not üstte, sığar)', kutu.altBtnAlt <= kutu.vh + 1 && kutu.altBtnUst >= 0 && kutu.yeniSag <= kutu.vw && kutu.yeniGen > 60, JSON.stringify(kutu));
  istekler.length = 0;
  await son.click(); await bekle();
  ok('son satır tıklanabilir (seçilir)', istekler.some(i => i.action === 'kayitli_kisi'));

  await sayfa.click('#btnKisiSec'); await bekle();
  await sayfa.click('#btnKisiYeni'); await bekle();
  const f = await sayfa.evaluate(() => {
    const k = document.querySelector('#kisiForm .kisi-alt #btnKisiFormKaydet').getBoundingClientRect();
    const fs = (id) => getComputedStyle(document.getElementById(id)).fontSize;
    return { alt: k.bottom, ust: k.top, vh: innerHeight, fs: [fs('kfTc'), fs('kfIsim'), fs('kfTip'), fs('kfSifat'), fs('kfCep'), fs('kfDogum')] };
  });
  ok('mobil: form Kaydet düğmesi ekran içinde', f.alt <= f.vh + 1 && f.ust >= 0, JSON.stringify(f));
  ok('mobil: tüm girdiler 16px (select dahil)', f.fs.every(x => x === '16px'), f.fs.join(','));
  ok('390px yeni form taşma yok', !(await tasma()));
  await sayfa.click('#btnKisiFormIptal');
  await satir('İNCİR').locator('.kisi-ikon').click(); await bekle();
  ok('390px düzenle formu: taşma yok, Kaydet ekran içinde', !(await tasma()) && await sayfa.evaluate(() => {
    const k = document.getElementById('btnKisiFormKaydet').getBoundingClientRect(); return k.bottom <= innerHeight + 1 && k.top >= 0;
  }));
  await sayfa.keyboard.press('Escape'); await sayfa.keyboard.press('Escape'); await bekle();

  // ---- Yer tutucu meta: önce /api/csrf, dönen token başlıkta ----
  csrfKip = 'yertutucu';
  const s2 = await ctx.newPage(); s2.on('pageerror', e => hatalar.push(e.message));
  await s2.route('**/api.php*', async (route) => {
    const r = route.request(); const a = new URL(r.url()).searchParams.get('action');
    let g = {}; try { g = JSON.parse(r.postData() || '{}'); } catch (e) {}
    istekler.push({ action: a, govde: g, csrf: r.headers()['x-csrf-token'] });
    const j = (o) => route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(o) });
    if (a === 'csrf') return j({ csrf: 'taze456' });
    if (a === 'firmalar') return j({ firmalar: [{ id: 7, ad: 'Test Firma', vergiNo: '1111111111', renk: 'teal' }] });
    if (a === 'cari_kisiler') return j({ kisiler: [], sema: true, uygunsuz: 0, izin: {} });
    if (a === 'listeler') return j(LISTELER);
    return j({});
  });
  istekler.length = 0;
  await s2.goto('http://127.0.0.1:' + port + '/app.html');
  await s2.waitForTimeout(500);
  const fi = istekler.findIndex(i => i.action === 'firmalar');
  ok('yer tutucu meta: önce /api/csrf çağrılır', istekler.length > 0 && istekler[0].action === 'csrf', istekler.map(i => i.action).join(','));
  ok('dönen token sonraki isteklerin başlığında', fi >= 0 && istekler[fi].csrf === 'taze456', JSON.stringify(istekler[fi]));
  await s2.close();

  ok('sayfa JS hatası yok', hatalar.length === 0, hatalar.join(' | '));
  await tarayici.close(); sunucu.close();
  console.log(fail ? '\n' + fail + ' TEST BASARISIZ' : '\nTUMU GECTI');
  process.exit(fail ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
