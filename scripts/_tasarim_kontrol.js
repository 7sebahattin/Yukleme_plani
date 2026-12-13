// =========================================================
// scripts/_tasarim_kontrol.js — Yeni/değişen ekranın GÖRSEL kontrolü (Playwright; skill `tasarim-sistemi`). `_` önekli: tum_testler.sh bunu test sanıp argümansız çalıştırmasın.
//   node scripts/_tasarim_kontrol.js <sayfa.html> [...]       (HTML'ler: scripts/tasarim_render.php çıktısı)
//   Her sayfayı 390px (telefon), 768px (tablet) ve 1280px (masaüstü) genişlikte açar; yanına <ad>_<genişlik>.png yazar
//   (açık tema + 390px'te koyu tema). Hata sayılanlar (çıkış kodu 1):
//     · sayfa yatay taşıyor (html kaydırılabiliyor)
//     · tablo kabından taşıyor ve kap kaymıyor (kesik sütun)
//     · telefonda (<768px) tablo yatay kaydırma gerektiriyor (→ `table.tablo-kart` kullan)
//     · stilsiz tablo (`data-table` sınıfı yok)
//     · görünür metin kutusu/seçim kutusu yazı boyu <16px (iOS yakınlaştırır)
//   Uyarı (çıkış kodunu etkilemez): 32px'ten küçük dokunma hedefi (telefonda).
// =========================================================
'use strict';
const { chromium } = require('playwright');
const path = require('path'), fs = require('fs');

const dosyalar = process.argv.slice(2).filter(f => f.endsWith('.html'));
if (!dosyalar.length) { console.error('Kullanım: node scripts/_tasarim_kontrol.js <sayfa.html> [...]'); process.exit(2); }
const GENISLIK = [[390, 844, 'telefon'], [768, 1000, 'tablet'], [1280, 900, 'masaustu']];

(async () => {
  const b = await chromium.launch();
  let hata = 0;
  for (const f of dosyalar) {
    const tam = path.resolve(f);
    if (!fs.existsSync(tam)) { console.log('YOK', f); hata++; continue; }
    for (const [w, h, ad] of GENISLIK) {
      for (const tema of (w === 390 ? ['acik', 'koyu'] : ['acik'])) {
        const p = await b.newPage({ viewport: { width: w, height: h } });
        const konsol = [];
        p.on('pageerror', e => konsol.push(String(e.message || e)));
        await p.goto('file://' + tam);
        if (tema === 'koyu') await p.evaluate(() => document.documentElement.setAttribute('data-theme', 'dark'));
        await p.waitForTimeout(300);
        const r = await p.evaluate((telefon) => {
          const s = { hata: [], uyari: [] };
          const tasma = document.documentElement.scrollWidth - document.documentElement.clientWidth;
          if (tasma > 1) s.hata.push('sayfa yatay taşıyor: ' + tasma + 'px');
          const gorunur = e => { const r = e.getBoundingClientRect(); return r.width > 0 && r.height > 0 && getComputedStyle(e).visibility !== 'hidden'; };
          document.querySelectorAll('main table, .container table').forEach((t, i) => {
            if (!gorunur(t)) return;
            const ad = (t.className || 'tablo#' + i).toString().trim().split(/\s+/).slice(0, 3).join('.');
            if (!t.classList.contains('data-table') && !t.closest('.pm-dialog') && !t.closest('[data-tasarim="serbest"]')) s.hata.push('stilsiz tablo (data-table yok): ' + ad);
            let kap = t.parentElement, kayan = null;
            for (let e = kap; e && e !== document.body; e = e.parentElement) { const o = getComputedStyle(e).overflowX; if (o === 'auto' || o === 'scroll') { kayan = e; break; } }
            const tr = t.getBoundingClientRect();
            if (!kayan && tr.right > kap.getBoundingClientRect().right + 1) s.hata.push('tablo kabından taşıyor, kap kaymıyor: ' + ad);
            if (telefon && kayan && kayan.scrollWidth > kayan.clientWidth + 1) s.hata.push('telefonda tablo yatay kaydırma istiyor (' + kayan.scrollWidth + '>' + kayan.clientWidth + 'px) → table.tablo-kart: ' + ad);
          });
          if (telefon) {
            document.querySelectorAll('input:not([type=checkbox]):not([type=radio]):not([type=hidden]), select, textarea').forEach(e => {
              if (!gorunur(e)) return;
              const fs = parseFloat(getComputedStyle(e).fontSize);
              if (fs < 16) s.hata.push('telefonda yazı boyu ' + fs + 'px < 16px (iOS yakınlaştırır): ' + (e.name || e.id || e.tagName));
            });
            document.querySelectorAll('main a.btn, main button, .container a.btn, .container button').forEach(e => {
              if (!gorunur(e)) return;
              const r = e.getBoundingClientRect();
              if (r.height < 32 || r.width < 32) s.uyari.push('küçük dokunma hedefi ' + Math.round(r.width) + 'x' + Math.round(r.height) + ': ' + (e.textContent || '').trim().slice(0, 30));
            });
          }
          return s;
        }, w < 768);
        if (konsol.length) r.hata.push('JS hatası: ' + konsol.join(' | '));
        const png = tam.replace(/\.html$/, '_' + w + (tema === 'koyu' ? '_koyu' : '') + '.png');
        await p.screenshot({ path: png, fullPage: true });
        const tekil = a => [...new Set(a)];
        const etiket = path.basename(f) + ' @' + w + 'px ' + ad + (tema === 'koyu' ? ' (koyu)' : '');
        if (r.hata.length) { hata += r.hata.length; console.log('✗ ' + etiket + '\n   - ' + tekil(r.hata).join('\n   - ')); }
        else console.log('✓ ' + etiket);
        if (r.uyari.length) console.log('   (uyarı) ' + tekil(r.uyari).slice(0, 5).join(' · '));
        await p.close();
      }
    }
  }
  await b.close();
  console.log(hata ? `\n${hata} tasarım hatası` : '\nTasarım kontrolü temiz');
  process.exit(hata ? 1 : 0);
})();
