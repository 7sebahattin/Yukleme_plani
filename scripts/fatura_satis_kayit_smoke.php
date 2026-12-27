<?php
// scripts/fatura_satis_kayit_smoke.php — v754: Satış Faturaları'nda ekleme / düzeltme / silme; sınama Alış Faturaları ile AYNI dosyadır (ikiz ekran, config/fatura_ikiz.php).
//   php scripts/fatura_satis_kayit_smoke.php   → çıkış 0 = geçti
$argv = [__FILE__, 'satis'];
require __DIR__ . '/fatura_alis_kayit_smoke.php';
