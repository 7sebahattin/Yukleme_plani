'use strict';
// =========================================================
// lib/kuyruk.js — diske yazılan gönderim kuyruğu. Site erişilemezken mesaj kaybolmaz; program yeniden açılınca
// kaldığı yerden gönderir. Dosyaya atomik yazılır (geçici dosya + yeniden adlandırma).
// =========================================================
const fs = require('fs');
const path = require('path');

const AZAMI = 5000;

class Kuyruk {
  constructor(dosya) {
    this.dosya = dosya;
    this.ogeler = [];
    try {
      const v = JSON.parse(fs.readFileSync(dosya, 'utf8'));
      if (Array.isArray(v)) this.ogeler = v.slice(-AZAMI);
    } catch (e) { /* yok ya da bozuk: boş başla */ }
  }

  get uzunluk() { return this.ogeler.length; }

  ekle(oge) {
    // Aynı işlem + mesaj zaten bekliyorsa ikinci kez eklenmez (telafi taraması canlı olayla çakışabilir).
    const anahtar = Kuyruk.anahtar(oge);
    if (anahtar && this.ogeler.some((o) => Kuyruk.anahtar(o) === anahtar)) return false;
    this.ogeler.push(oge);
    if (this.ogeler.length > AZAMI) this.ogeler.splice(0, this.ogeler.length - AZAMI);
    this.kaydet();
    return true;
  }

  ilk() { return this.ogeler[0] || null; }

  sil() {
    this.ogeler.shift();
    this.kaydet();
  }

  kaydet() {
    fs.mkdirSync(path.dirname(this.dosya), { recursive: true });
    const gecici = this.dosya + '.tmp';
    fs.writeFileSync(gecici, JSON.stringify(this.ogeler));
    fs.renameSync(gecici, this.dosya);
  }

  static anahtar(o) {
    if (!o || !o.islem) return '';
    if (o.islem === 'silme') return 'silme|' + (o.id || '');
    if (o.islem === 'mesaj') return 'mesaj|' + ((o.mesaj && o.mesaj.id) || '');
    if (o.islem === 'resim') return 'resim|' + ((o.mesaj && o.mesaj.id) || '');
    return '';   // düzenleme: her sürüm ayrı gider
  }
}

module.exports = { Kuyruk, KUYRUK_AZAMI: AZAMI };
