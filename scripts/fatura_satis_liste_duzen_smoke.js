// scripts/fatura_satis_liste_duzen_smoke.js — Satış Faturaları (v756): sınama Alış Faturaları ile AYNI dosyadır (ikiz ekran).
//   node scripts/fatura_satis_liste_duzen_smoke.js   → çıkış 0 = geçti (Playwright yoksa ATLANIR)
process.env.FATURA_SINIF = 'satis';
require('./fatura_liste_duzen_smoke.js');
