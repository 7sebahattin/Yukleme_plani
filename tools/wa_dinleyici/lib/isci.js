'use strict';
// =========================================================
// lib/isci.js — kuyruktaki ilk öğeyi siteye gönderir ve sonuca göre siler / bekletir. SAF (test edilebilir).
// =========================================================
const { kuyrukKarari } = require('./site');

const GERI_CEKILME_MS = [5000, 15000, 30000, 60000, 120000, 300000];

/**
 * Tek tur. @returns {Promise<{durum:'bos'|'tamam'|'at'|'tekrar', bekleMs:number, yanit?:object|null, kod?:number}>}
 * durumBilgisi.hataSayisi ardışık hata sayısıdır (geri çekilme için; çağıran saklar).
 */
async function birTur(kuyruk, site, durumBilgisi, log = () => {}) {
  const oge = kuyruk.ilk();
  if (!oge) return { durum: 'bos', bekleMs: 1000 };
  const r = await site.istek(oge);
  const karar = kuyrukKarari(r);
  if (karar === 'tamam') {
    durumBilgisi.hataSayisi = 0;
    kuyruk.sil();
    return { durum: 'tamam', bekleMs: 0, yanit: r.yanit, kod: r.kod };
  }
  if (karar === 'at') {
    durumBilgisi.hataSayisi = 0;
    log('Kalıcı hata, öğe atıldı', { islem: oge.islem, kod: r.kod, hata: r.yanit && r.yanit.hata, mesaj: r.yanit && r.yanit.mesaj });
    kuyruk.sil();
    return { durum: 'at', bekleMs: 0, yanit: r.yanit, kod: r.kod };
  }
  // 409 (sayaç) bir kez hemen yeniden denenir: yeni istek yeni sayaç alır.
  if (r.kod === 409 && !durumBilgisi.hataSayisi) {
    durumBilgisi.hataSayisi = 1;
    return { durum: 'tekrar', bekleMs: 0, yanit: r.yanit, kod: r.kod };
  }
  const i = Math.min(durumBilgisi.hataSayisi || 0, GERI_CEKILME_MS.length - 1);
  durumBilgisi.hataSayisi = (durumBilgisi.hataSayisi || 0) + 1;
  log('Gönderilemedi, sonra denenecek', { islem: oge.islem, kod: r.kod, hata: (r.yanit && r.yanit.hata) || r.hata, bekleSn: GERI_CEKILME_MS[i] / 1000 });
  return { durum: 'tekrar', bekleMs: GERI_CEKILME_MS[i], yanit: r.yanit, kod: r.kod };
}

module.exports = { birTur, GERI_CEKILME_MS };
