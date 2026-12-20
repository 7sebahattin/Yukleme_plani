'use strict';
// =========================================================
// lib/mesaj.js — whatsapp-web.js mesaj nesnesinden siteye gidecek yükü çıkaran SAF yardımcılar (test edilebilir).
// WhatsApp Web 2026-07'de seri kimlik alanının adını değiştirdi (id._serialized → id.$1); ikisi de denenir,
// ikisi de yoksa kimlik parçalardan kurulur. Sitedeki metin özeti mükerreri ayrıca yakalar.
// =========================================================

/** whatsapp-web.js kimlik nesnesini (ya da düz metni) metne çevirir. */
function kimlikMetni(id) {
  if (!id) return '';
  if (typeof id === 'string') return id;
  if (typeof id._serialized === 'string' && id._serialized) return id._serialized;
  if (typeof id.$1 === 'string' && id.$1) return id.$1;
  if (id.user && id.server) return id.user + '@' + id.server;
  return '';
}

/** Mesajın tekil kimliği ('' = çözülemedi). */
function mesajKimligi(msg) {
  const id = msg && msg.id;
  if (!id) return '';
  if (typeof id === 'string') return id;
  const hazir = (typeof id._serialized === 'string' && id._serialized) || (typeof id.$1 === 'string' && id.$1);
  if (hazir) return hazir;
  const remote = kimlikMetni(id.remote);
  if (!remote || !id.id) return '';
  const katilimci = kimlikMetni(id.participant);
  return (id.fromMe ? 'true' : 'false') + '_' + remote + '_' + id.id + (katilimci ? '_' + katilimci : '');
}

/** Mesajın ait olduğu GRUP kimliği; grup değilse ''. Kişisel sohbet ve durum (status) asla grup sayılmaz. */
function grupKimligi(msg) {
  if (!msg) return '';
  const adaylar = [msg.fromMe ? msg.to : msg.from, msg.id && msg.id.remote];
  for (const a of adaylar) {
    const s = kimlikMetni(a);
    if (/^[0-9-]{5,90}@g\.us$/.test(s)) return s;
  }
  return '';
}

/** İşlenen türler: düz metin + açıklamalı medya (yalnız açıklama metni gider; dosya İNDİRİLMEZ). */
const ISLENEN_TURLER = new Set(['chat', 'image', 'document', 'video']);

function mesajMetni(msg) {
  if (!msg || !ISLENEN_TURLER.has(String(msg.type || 'chat'))) return '';
  const govde = typeof msg.body === 'string' ? msg.body : '';
  return govde.trim().slice(0, 10000);
}

/**
 * Siteye gidecek mesaj yükü ya da null (işlenmez). aktif = Set(grup kimliği), grupAdlari = Map(kimlik → ad).
 * metinYerine verilirse (düzenleme olayı) o metin kullanılır.
 */
function mesajYuku(msg, aktif, grupAdlari, metinYerine) {
  const grup = grupKimligi(msg);
  if (!grup || !aktif || !aktif.has(grup)) return null;
  if (msg.isStatus || msg.broadcast) return null;
  const id = mesajKimligi(msg);
  if (id.length < 6) return null;
  const metin = typeof metinYerine === 'string' ? metinYerine.trim().slice(0, 10000) : mesajMetni(msg);
  if (!metin) return null;
  const gonderen = (msg._data && typeof msg._data.notifyName === 'string') ? msg._data.notifyName : '';
  return {
    id,
    grup_jid: grup,
    grup_adi: (grupAdlari && grupAdlari.get(grup)) || '',
    gonderen: gonderen.slice(0, 150),
    zaman: Number.isFinite(msg.timestamp) ? Math.floor(msg.timestamp) : Math.floor(Date.now() / 1000),
    metin,
  };
}

// v686: araç resmi (Excel tablosu görüntüsü: plaka / şoför / telefon). Yalnız site resim okumayı açtıysa kuyruğa
// girer; kuyruğa resmin KENDİSİ yazılmaz (yalnız kimlik). Baytlar gönderim anında indirilir ve diske yazılmaz.
const RESIM_TURLERI = new Set(['image/jpeg', 'image/png', 'image/webp']);
const RESIM_AZAMI_BAYT = 3000000;

/** Resim mesajının kuyruk yükü (bayt YOK) ya da null. */
function resimYuku(msg, aktif, grupAdlari) {
  if (!msg || String(msg.type || '') !== 'image') return null;
  const grup = grupKimligi(msg);
  if (!grup || !aktif || !aktif.has(grup)) return null;
  if (msg.isStatus || msg.broadcast) return null;
  const id = mesajKimligi(msg);
  if (id.length < 6) return null;
  const boyut = msg._data && Number(msg._data.size);
  if (Number.isFinite(boyut) && boyut > RESIM_AZAMI_BAYT) return null;
  const gonderen = (msg._data && typeof msg._data.notifyName === 'string') ? msg._data.notifyName : '';
  return {
    id,
    grup_jid: grup,
    grup_adi: (grupAdlari && grupAdlari.get(grup)) || '',
    gonderen: gonderen.slice(0, 150),
    zaman: Number.isFinite(msg.timestamp) ? Math.floor(msg.timestamp) : Math.floor(Date.now() / 1000),
    aciklama: (typeof msg.body === 'string' ? msg.body : '').trim().slice(0, 1000),
  };
}

/** downloadMedia() sonucunu doğrular → {veri, tur} ya da {atla: neden}. */
function resimVerisi(medya) {
  if (!medya || typeof medya.data !== 'string' || !medya.data) return { atla: 'indirilemedi' };
  const tur = String(medya.mimetype || '').split(';')[0].trim().toLowerCase();
  if (!RESIM_TURLERI.has(tur)) return { atla: 'tur' };
  if (Math.floor(medya.data.length * 3 / 4) > RESIM_AZAMI_BAYT) return { atla: 'buyuk' };
  return { veri: medya.data, tur };
}

/** getChats() sonucundan grup listesi. */
function grupListesi(sohbetler) {
  const out = [];
  for (const c of sohbetler || []) {
    if (!c || !c.isGroup) continue;
    const jid = kimlikMetni(c.id);
    if (!/^[0-9-]{5,90}@g\.us$/.test(jid)) continue;
    const uye = c.groupMetadata && Array.isArray(c.groupMetadata.participants) ? c.groupMetadata.participants.length
      : (Array.isArray(c.participants) ? c.participants.length : (Number.isInteger(c.uye) && c.uye >= 0 ? c.uye : null));
    out.push({ jid, ad: String(c.name || '').slice(0, 180), uye });
  }
  return out;
}

module.exports = { kimlikMetni, mesajKimligi, grupKimligi, mesajMetni, mesajYuku, grupListesi, ISLENEN_TURLER,
  resimYuku, resimVerisi, RESIM_TURLERI, RESIM_AZAMI_BAYT };
