// =========================================================
// scripts/sebo_fissiz_smoke.js — v762: SEBO araç yüklemesinin palet fişsiz paletleri (sebo_yukleme_palet.php + assets/sebo_fissiz.js)
//   node scripts/sebo_fissiz_smoke.js   (örnek veri: yukleme_dugme_v686_smoke.php; sayfa: tasarim_render.php; sunucuya istek gitmez)
// Kapsam: ekle / düzelt / sil / vazgeç · dara SEBO'daki gibi · gizli "fissiz" alanı · Kaydet kilidi · mobil taşma · ?satir=.
// Sunucu ve SEBO tarafı: scripts/sebo_yukleme_palet_e2e_smoke.php.
// =========================================================
'use strict';
const { chromium } = require('playwright');
const { execFileSync } = require('child_process');
const fs = require('fs'), os = require('os'), path = require('path');
const kok = path.resolve(__dirname, '..');
const dizin = fs.mkdtempSync(path.join(os.tmpdir(), 'sebo-fissiz-'));
const env = Object.assign({}, process.env, { CARI_E2E_DB: path.join(dizin, 'v.sqlite') });
let gecti = 0, kaldi = 0;
const ok = (ad, kosul, ek) => { kosul ? gecti++ : kaldi++; console.log((kosul ? 'PASS ' : 'FAIL ') + ad + (kosul || ek === undefined ? '' : ' :: ' + JSON.stringify(ek))); };

(async () => {
  execFileSync('php', [path.join(__dirname, 'yukleme_dugme_v686_smoke.php')], { env, stdio: 'ignore' });
  execFileSync('php', ['-r', `$d = new PDO('sqlite:' . getenv('CARI_E2E_DB')); $d->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $d->exec("UPDATE sebo_gonderim_ayar SET deger = '1' WHERE anahtar = 'duzeltme_acik'");
    $d->exec("UPDATE sebo_kartlar SET agirlik = 25 WHERE tur = 'palet'"); $d->exec("UPDATE sebo_kartlar SET agirlik = 1.8 WHERE tur = 'ambalaj'");
    $d->exec("INSERT INTO sebo_kartlar (tur, sebo_anahtar, sebo_ref, kod, ad, agirlik) VALUES ('ambalaj', '42', 42, '', 'HAFİF KASA', 0.5), ('stok', '22', 22, '', 'KAPYA BİBER', NULL)");
    $d->exec("UPDATE sebo_yukleme_detaylari SET dara = 140, safi = 760, plt_dara = 25, amb_dara = 1.8 WHERE sebo_ref = 9403");`], { env });
  execFileSync('php', [path.join(__dirname, 'tasarim_render.php'), dizin, 'sebo_yukleme_palet.php', '{"ref":"904"}'], { env, stdio: 'ignore' });
  const html = fs.readFileSync(path.join(dizin, 'sebo_yukleme_palet_ref_904.html'), 'utf8').replace(/<base href="[^"]*">/, '<base href="http://test.yerel/">');
  const b = await chromium.launch();
  const ac = async (w, h, koyu, sorgu) => {
    const p = await b.newPage({ viewport: { width: w, height: h } });
    p.setDefaultTimeout(5000); p.hatalar = [];
    p.on('pageerror', e => p.hatalar.push(e.message));
    await p.route('**/*', r => {
      const u = new URL(r.request().url());
      if (u.pathname === '/sayfa') return r.fulfill({ contentType: 'text/html; charset=utf-8', body: html });
      const yerel = path.join(kok, u.pathname);
      return u.pathname.startsWith('/assets/') && fs.existsSync(yerel) ? r.fulfill({ path: yerel }) : r.abort();
    });
    await p.goto('http://test.yerel/sayfa' + (sorgu || ''));
    if (koyu) await p.evaluate(() => { document.documentElement.dataset.theme = 'dark'; });
    return p;
  };
  const cek = async (p, ad) => { if (process.env.EKRAN_DIZIN) { await p.waitForTimeout(350); await p.screenshot({ path: path.join(process.env.EKRAN_DIZIN, ad + '.png') }); } };

  for (const [w, h, koyu] of [[1280, 860, false], [390, 844, false], [390, 844, true]]) {
    const ad = `${w}px${koyu ? ' koyu' : ''}: `;
    const p = await ac(w, h, koyu);
    const alan = a => p.locator(`#yplPen [data-a="${a}"]`);
    const veri = async () => JSON.parse(await p.locator('#yplFzVeri').inputValue());
    ok(ad + 'başta değişiklik yok, Kaydet kapalı', await p.locator('#yplFz tbody tr').count() === 1 && (await veri()).length === 0 && await p.locator('#yplKaydet').isDisabled());
    await p.locator('#fissiz').scrollIntoViewIfNeeded();
    await cek(p, `liste_${w}${koyu ? '_koyu' : ''}`);

    // Düzelt: kayıtlı elle dara korunur, kasa yeniden seçilince hesaplanır
    await p.locator('#yplFz .ypl-no').click();
    ok(ad + 'pencere satırla açılır', await p.locator('#yplPen').isVisible() && await alan('dara').inputValue() === '140' && await alan('adet').inputValue() === '60');
    await cek(p, `pencere_${w}${koyu ? '_koyu' : ''}`);
    ok(ad + 'kasa ve palet bizim kart adımızla', await alan('ambalaj_ref').evaluate(e => e.selectedOptions[0].textContent) === 'PLASTİK KASA' && await alan('palet_ref').evaluate(e => e.selectedOptions[0].textContent) === 'EURO PALET');
    await alan('adet').fill('50');
    ok(ad + 'adet değişince kayıtlı dara değişmez (SEBO)', await alan('dara').inputValue() === '140' && await p.locator('#yplPenNet').textContent() === '760');
    await alan('ambalaj_ref').evaluate(e => { e.value = '42'; e.dispatchEvent(new Event('change', { bubbles: true })); });
    ok(ad + 'kasa yeniden seçilince dara = 50 × 0,5 + 25', await alan('dara').inputValue() === '50');
    await p.waitForTimeout(400);   // açılış animasyonu bitsin
    const kutu = await p.locator('#yplPen .pm-dialog').boundingBox(), alt = await p.locator('#yplPenTamam').boundingBox();
    ok(ad + 'pencere ekrana sığar, Tamam görünür', kutu.x >= 0 && kutu.x + kutu.width <= w && alt.y + alt.height <= h, [kutu, alt]);
    await p.locator('#yplPenTamam').click();
    let v = await veri();
    ok(ad + 'düzeltme Kaydet ile gidecek', v.length === 1 && v[0].islem === 'duzelt' && v[0].ref === 9403 && v[0].adet === 50 && v[0].dara === 50 && v[0].ambalaj_ref === 42 && await p.locator('#yplKaydet').isEnabled(), v);

    // Ekle: SEBO F2 gibi son satırın kopyası, sonraki palet no
    await p.locator('#yplFzEkle').click();
    ok(ad + 'yeni satır: sonraki palet no, son satırın ürünü / kasası', await alan('satir_no').inputValue() === '4' && await alan('stok_ref').inputValue() === '21' && await alan('ambalaj_ref').inputValue() === '42' && await alan('darali').inputValue() === '');
    await p.locator('#yplPenTamam').click();
    ok(ad + 'brüt boşsa pencere kapanmaz, neden yazar', await p.locator('#yplPenHata').textContent() === 'Brüt kiloyu yazın.');
    await alan('darali').fill('700,5');
    await p.locator('#yplPenTamam').click();
    ok(ad + 'ondalık kilo kabul edilmez', /tam sayı/.test(await p.locator('#yplPenHata').textContent()));
    await alan('darali').fill('700'); await alan('adet').fill('40');
    ok(ad + 'yeni satırda dara adetle hesaplanır', await alan('dara').inputValue() === '45');
    await alan('dara').fill('60'); await alan('adet').fill('41');
    ok(ad + 'elle yazılan dara kalır', await alan('dara').inputValue() === '60' && await p.locator('#yplPenNet').textContent() === '640');
    await alan('darali').press('Enter');
    v = await veri();
    ok(ad + 'ekleme listede ve gidecek veride', v.length === 2 && v[1].islem === 'ekle' && v[1].ref === 0 && v[1].dara === 60 && await p.locator('#yplFzSay').textContent() === '2', v);
    await cek(p, `degisen_${w}${koyu ? '_koyu' : ''}`);
    ok(ad + 'sayfa yatay taşmaz', await p.evaluate(() => document.documentElement.scrollWidth <= innerWidth));

    // Sil + vazgeç
    await p.locator('#yplFz .ypl-no').nth(1).click(); await p.locator('#yplPenSil').click();
    await p.locator('#yplFz .ypl-no').first().click(); await p.locator('#yplPenSil').click();
    v = await veri();
    ok(ad + 'yeni satır silinince iz kalmaz, kayıtlı satır silinecek diye işaretlenir', v.length === 1 && v[0].islem === 'sil' && v[0].adet === 60 && /silinecek/.test(await p.locator('#yplFz .ypl-no').textContent()), v);
    for (const x of await p.locator('input[name="cikan[]"]').all()) await x.check();
    ok(ad + 'hiç palet kalmayacaksa Kaydet kapanır', await p.locator('#yplKaydet').isDisabled() && /En az bir/.test(await p.locator('#yplOzet').textContent()));
    await p.locator('#yplFz .ypl-no').click();
    ok(ad + 'silinecek satıra basınca vazgeçilir', (await veri()).length === 0 && await p.locator('#yplPen').isHidden() && await p.locator('#yplKaydet').isEnabled());
    ok(ad + 'betik hatası yok', p.hatalar.length === 0, p.hatalar);
    await p.close();
  }
  const p = await ac(1280, 860, false, '?ref=904&satir=9403');
  ok('?satir= ile gelince pencere açık', await p.locator('#yplPen').isVisible());
  await p.keyboard.press('Escape');
  ok('Esc kapatır', await p.locator('#yplPen').isHidden());
  await b.close();
  fs.rmSync(dizin, { recursive: true, force: true });
  console.log(`\n${gecti} geçti, ${kaldi} kaldı`);
  process.exit(kaldi ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
