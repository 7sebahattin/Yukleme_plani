// scripts/fatura_satis_duzenle_smoke.js — Satış Faturaları (v754): sınama Alış Faturaları ile AYNI dosyadır (ikiz ekran).
//   node scripts/fatura_satis_duzenle_smoke.js   → çıkış 0 = geçti (Playwright yoksa ATLANIR)
process.env.FATURA_SINIF = 'satis';
require('./fatura_alis_duzenle_smoke.js');
