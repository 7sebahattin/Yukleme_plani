'use strict';
// =========================================================
// lib/site.js — siteye imzalı istek (yalnız DIŞARIYA). Tüm istekler TEK SIRADA gider: sayaç gönderim
// sırasıyla artar (paralel istekte geç kalan küçük sayaç sitede 409 alırdı).
// =========================================================
const { imzala, sayacUretici } = require('./imza');

class Site {
  /**
   * @param {{adres:string, anahtar:string, fetch?:Function, zamanAsimiMs?:number, simdiMs?:Function}} o
   */
  constructor(o) {
    if (!/^https?:\/\//.test(String(o.adres || ''))) throw new Error('Site adresi http(s) ile başlamalı.');
    if (String(o.anahtar || '').length < 32) throw new Error('Anahtar eksik (en az 32 karakter; panelden üretin).');
    this.adres = o.adres;
    this.anahtar = o.anahtar;
    this.fetch = o.fetch || globalThis.fetch;
    this.zamanAsimiMs = o.zamanAsimiMs || 90000;
    this.simdiMs = o.simdiMs || (() => Date.now());
    this.sayac = sayacUretici(this.simdiMs);
    this.zincir = Promise.resolve();
  }

  /** @returns {Promise<{kod:number, yanit:object|null, hata?:string}>} kod 0 = ağ hatası. Asla reddetmez. */
  istek(veri) {
    const is = this.zincir.then(() => this._gonder(veri));
    this.zincir = is.catch(() => {});
    return is;
  }

  async _gonder(veri) {
    const govde = JSON.stringify(veri);
    const zaman = Math.floor(this.simdiMs() / 1000);
    const sayac = this.sayac();
    const ac = new AbortController();
    const zam = setTimeout(() => ac.abort(), this.zamanAsimiMs);
    try {
      const r = await this.fetch(this.adres, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json; charset=utf-8',
          'X-WA-Zaman': String(zaman),
          'X-WA-Sayac': String(sayac),
          'X-WA-Imza': imzala(this.anahtar, zaman, sayac, govde),
          'User-Agent': 'asya-wa-dinleyici',
        },
        body: govde,
        signal: ac.signal,
      });
      let yanit = null;
      try { yanit = await r.json(); } catch (e) { yanit = null; }
      return { kod: r.status, yanit };
    } catch (e) {
      return { kod: 0, yanit: null, hata: String((e && e.message) || e) };
    } finally {
      clearTimeout(zam);
    }
  }
}

/**
 * Yanıta göre kuyruk kararı: 'tamam' (sil) · 'tekrar' (bekle, yeniden dene) · 'at' (kalıcı hata, sil + günlüğe yaz).
 * 401/503 (anahtar/kurulum/saat) mesajı ATMAZ: sorun düzelince gönderilir.
 */
function kuyrukKarari(r) {
  if (r.kod === 200) return 'tamam';
  if (r.kod === 0 || r.kod === 401 || r.kod === 409 || r.kod === 429 || r.kod >= 500) return 'tekrar';
  return 'at';   // 400 / 413 / 422: bu yük hiçbir zaman kabul edilmeyecek
}

module.exports = { Site, kuyrukKarari };
