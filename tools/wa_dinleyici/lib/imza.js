'use strict';
// =========================================================
// lib/imza.js — siteyle aynı HMAC imzası (config/wa_dinleyici_core.php › wa_dinleyici_imza):
//   HMAC-SHA256(anahtar, "wa-dinleyici-v1\n" + zaman + "\n" + sayac + "\n" + sha256(govde))
// Sayaç kesin ARTMALI (site yeniden oynatmayı böyle reddeder): mikro-saniye tabanlı + son değerden büyük.
// =========================================================
const crypto = require('crypto');

function imzala(anahtar, zaman, sayac, govde) {
  const ozet = crypto.createHash('sha256').update(govde, 'utf8').digest('hex');
  return crypto.createHmac('sha256', anahtar)
    .update('wa-dinleyici-v1\n' + zaman + '\n' + sayac + '\n' + ozet, 'utf8')
    .digest('hex');
}

/** Kesin artan sayaç üretici. simdiMs testte verilebilir. */
function sayacUretici(simdiMs = () => Date.now()) {
  let son = 0;
  return function sonraki() {
    const aday = simdiMs() * 1000;
    son = aday > son ? aday : son + 1;
    return son;
  };
}

module.exports = { imzala, sayacUretici };
