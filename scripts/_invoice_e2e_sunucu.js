// =========================================================
// scripts/_invoice_e2e_sunucu.js — scripts/invoice_ui_smoke.js için KÖPRÜ SUNUCU (test değil; include-only). _stok_e2e_sunucu.js aynası.
// GERÇEK invoice_hazirla.php / invoice_kaydet.php her istekte scripts/_invoice_istek.php alt süreciyle çalışır (gerçek kabuk + çekirdek);
// multipart dosya parçaları geçici dosyaya yazılıp $_FILES olarak verilir (uç dosyayı okuyup SİLER). assets/ diskten sunulur.
// Durum dosya SQLite'ta kalıcıdır; canlı DB'ye HİÇ bağlanmaz.
// =========================================================
'use strict';
const http = require('http'), fs = require('fs'), path = require('path'), os = require('os');
const { execFile } = require('child_process');
const ROOT = path.resolve(__dirname, '..');
const MIME = { '.css': 'text/css; charset=utf-8', '.js': 'application/javascript; charset=utf-8', '.svg': 'image/svg+xml', '.png': 'image/png', '.jpg': 'image/jpeg', '.json': 'application/json', '.woff2': 'font/woff2' };

function phpIstek(spec) {
  return new Promise(res => {
    execFile('php', [path.join(__dirname, '_invoice_istek.php')], { cwd: ROOT, maxBuffer: 64 * 1024 * 1024, env: { ...process.env, STOK_T_SPEC: Buffer.from(JSON.stringify(spec)).toString('base64') } }, (err, out) => {
      const s = String(out || ''), p = s.lastIndexOf('\n@@STOK@@');
      if (p < 0) return res({ kod: 500, govde: s, basliklar: [], hata: 'alt süreç çıktısı çözülemedi' + (err ? ': ' + err.message : '') });
      try { const r = JSON.parse(s.slice(p + 9)); r.govde = s.slice(0, p) + r.govde; res(r); } catch (e) { res({ kod: 500, govde: s, basliklar: [], hata: 'JSON bozuk' }); }
    });
  });
}
function govdeCoz(tip, buf, dosyalar) {
  const o = {};
  if (/multipart\/form-data/i.test(tip)) {
    const b = (tip.match(/boundary=("?)([^";]+)\1/i) || [])[2];
    if (!b) return o;
    for (const parca of buf.toString('latin1').split('--' + b).slice(1)) {
      if (parca.startsWith('--')) break;
      const i = parca.indexOf('\r\n\r\n'); if (i < 0) continue;
      const bas = parca.slice(0, i), ad = (bas.match(/name="([^"]*)"/) || [])[1]; if (ad === undefined) continue;
      const icerik = Buffer.from(parca.slice(i + 4).replace(/\r\n$/, ''), 'latin1');
      const dad = (bas.match(/filename="([^"]*)"/) || [])[1];
      if (dad !== undefined) {
        const tmp = path.join(os.tmpdir(), 'inv_e2e_up_' + process.pid + '_' + Date.now() + '_' + Math.random().toString(36).slice(2));
        fs.writeFileSync(tmp, icerik);
        dosyalar[ad] = { name: Buffer.from(dad, 'latin1').toString('utf8'), type: 'application/pdf', tmp_name: tmp, error: 0, size: icerik.length };
      } else o[ad] = icerik.toString('utf8');
    }
  } else {
    for (const [k, v] of new URLSearchParams(buf.toString('utf8'))) o[k] = v;
  }
  return o;
}
const kokYol = h => h.replace(/(href|src|action)="(?:\.\.?\/)+((?:assets\/|invoice_|manifest\.json|index\.php)[^"]*)"/g, '$1="/$2"');

/** @param {{db:string, sid?:string, admin?:boolean, perms?:string[]}} o */
async function baslat(o) {
  const istekler = [], yuklenen = [];
  let kuyruk = Promise.resolve();
  const srv = http.createServer((rq, rs) => {
    const u = new URL(rq.url, 'http://x'), ad = u.pathname.replace(/^\/+/, '');
    if (/^(assets\/|manifest\.json$)/.test(ad) && !ad.includes('..')) {
      const f = path.join(ROOT, ad);
      if (fs.existsSync(f) && fs.statSync(f).isFile()) { rs.writeHead(200, { 'Content-Type': MIME[path.extname(f)] || 'application/octet-stream', 'Cache-Control': 'no-store' }); return fs.createReadStream(f).pipe(rs); }
      rs.writeHead(404); return rs.end();
    }
    if (!/^invoice_(hazirla|kaydet)\.php$/.test(ad)) { rs.writeHead(404, { 'Content-Type': 'text/plain' }); return rs.end('yok: ' + ad); }
    const parcalar = [];
    rq.on('data', c => parcalar.push(c));
    rq.on('end', () => {
      const get = {}; for (const [k, v] of u.searchParams) get[k] = v;
      const files = {};
      const post = rq.method === 'POST' ? govdeCoz(String(rq.headers['content-type'] || ''), Buffer.concat(parcalar), files) : {};
      for (const k of Object.keys(files)) yuklenen.push(files[k].tmp_name);
      const server = { REQUEST_METHOD: rq.method };
      if (rq.headers['x-requested-with']) server.HTTP_X_REQUESTED_WITH = rq.headers['x-requested-with'];
      const spec = { dosya: ad, get, post, files, server, admin: o.admin !== false, sid: o.sid || 'invoiceE2E', db: o.db, perms: o.perms || ['reports.export', 'records.read'] };
      kuyruk = kuyruk.then(() => phpIstek(spec)).then(r => {
        istekler.push({ yontem: rq.method, url: rq.url, kod: r.kod, islem: post.islem || null, hata: r.hata || null });
        const bas = { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store' };
        for (const h of r.basliklar || []) { const i = h.indexOf(':'); if (i > 0) bas[h.slice(0, i).trim()] = h.slice(i + 1).trim(); }
        for (const k of Object.keys(bas)) if (/^(set-cookie|cache-control)$/i.test(k) && k !== 'Cache-Control') delete bas[k];
        let g = r.govde;
        if (/html/i.test(bas['Content-Type'])) g = kokYol(g);
        if (r.hata) { rs.writeHead(500, { 'Content-Type': 'text/plain; charset=utf-8' }); return rs.end('PHP HATA: ' + r.hata + '\n' + g.slice(0, 3000)); }
        rs.writeHead(r.kod || 200, bas); rs.end(g);
      });
    });
  });
  await new Promise(r => srv.listen(0, '127.0.0.1', r));
  return { url: 'http://127.0.0.1:' + srv.address().port, istekler, yuklenen, kapat: () => new Promise(r => srv.close(() => r())) };
}
module.exports = { baslat };
