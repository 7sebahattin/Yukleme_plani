'use strict';
// =========================================================
// scripts/wa_dinleyici_js_smoke.js — WhatsApp Otomatik Dinleyici (tools/wa_dinleyici, v677 Faz 1) Node testi.
// Ağ YOK, whatsapp-web.js KURULU OLMASI GEREKMEZ (sahte Client), canlı DB YOK.
//   1) lib: imza (PHP ile birebir) · sayaç · mesaj kimliği (_serialized / $1 / parçalar) · grup süzgeci · kuyruk · işçi kararları · tek sıra.
//   2) Uçtan uca: dinleyici.js main() + sahte whatsapp-web.js istemcisi → GERÇEK PHP ucu (scripts/_wa_dinleyici_kopru.php:
//      wa_dinleyici_istek + cw_bridge_process_message + sahte AI). QR → panel · gruplar · durdurulmuşken hiçbir şey ·
//      başlatınca telafi · canlı mesaj → inceleme bekliyor · kapalı grup/kişisel sohbet siteye GİTMEZ · düzenleme/silme · kopma.
//   3) Statik: dinleyici WhatsApp'a hiçbir şey GÖNDERMEZ (sendMessage/sendSeen/reply/react… yok); downloadMedia yalnız resimHazirla'da (v686).
// Kullanım: node scripts/wa_dinleyici_js_smoke.js
// =========================================================
const assert = require('assert');
const fs = require('fs');
const os = require('os');
const path = require('path');
const { spawn, execFileSync } = require('child_process');
const readline = require('readline');
const { EventEmitter } = require('events');

const KOK = path.resolve(__dirname, '..');
const ARAC = path.join(KOK, 'tools', 'wa_dinleyici');
const { imzala, sayacUretici } = require(path.join(ARAC, 'lib', 'imza'));
const { mesajKimligi, grupKimligi, mesajYuku, mesajMetni, grupListesi, resimYuku, resimVerisi } = require(path.join(ARAC, 'lib', 'mesaj'));
const { Kuyruk } = require(path.join(ARAC, 'lib', 'kuyruk'));
const { Site, kuyrukKarari } = require(path.join(ARAC, 'lib', 'site'));
const { birTur } = require(path.join(ARAC, 'lib', 'isci'));

let gecen = 0; let kalan = 0;
function ok(ad, kosul, ek) {
  if (kosul) { gecen++; console.log('PASS ' + ad); } else { kalan++; console.log('FAIL ' + ad + (ek !== undefined ? ' :: ' + (typeof ek === 'string' ? ek : JSON.stringify(ek)) : '')); }
}
const bekle = (ms) => new Promise((r) => setTimeout(r, ms));
async function kadar(fn, ms = 8000) {
  const son = Date.now() + ms;
  for (;;) { const v = await fn(); if (v) return v; if (Date.now() > son) return v; await bekle(50); }
}

const G1 = '120363000000000001@g.us';
const G2 = '120363000000000002@g.us';
const OZEL = '905550000001@c.us';

(async function () {
  console.log('=== 1. lib ===');
  // İmza: PHP çekirdeğiyle birebir (aynı formül, sitedeki fonksiyonla karşılaştırılır)
  const govde = JSON.stringify({ islem: 'nabiz', durum: 'HAZIR', metin: 'İŞÇİ ĞÜŞ' });
  const jsImza = imzala('a'.repeat(40), 1766000000, 1766000000123456, govde);
  const phpImza = execFileSync('php', ['-r', 'function wa_dinleyici_imza(string $a,int $z,int $s,string $g):string{' +
    (fs.readFileSync(path.join(KOK, 'config', 'wa_dinleyici_core.php'), 'utf8').match(/function wa_dinleyici_imza\([^)]*\): string\s*\{([\s\S]*?)\n\}/) || [, 'return "";'])[1]
      .replace(/\$anahtar/g, '$a').replace(/\$zaman/g, '$z').replace(/\$sayac/g, '$s').replace(/\$govde/g, '$g') +
    '} echo wa_dinleyici_imza(str_repeat("a",40),1766000000,1766000000123456,stream_get_contents(STDIN));'], { input: govde }).toString();
  ok('imza PHP çekirdeğiyle birebir (wa_dinleyici_imza)', jsImza === phpImza && /^[0-9a-f]{64}$/.test(jsImza), { jsImza, phpImza });

  let t = 1000;
  const say = sayacUretici(() => t);
  const s1 = say(); const s2 = say(); t = 999; const s3 = say(); t = 5000; const s4 = say();
  ok('sayaç kesin artar (saat geri gitse de)', s1 < s2 && s2 < s3 && s3 < s4, [s1, s2, s3, s4]);

  ok('mesaj kimliği: _serialized', mesajKimligi({ id: { _serialized: 'false_' + G1 + '_AAA' } }) === 'false_' + G1 + '_AAA');
  ok('mesaj kimliği: 2026-07 adı $1', mesajKimligi({ id: { $1: 'false_' + G1 + '_BBB' } }) === 'false_' + G1 + '_BBB');
  ok('mesaj kimliği: ikisi de yoksa parçalardan', mesajKimligi({ id: { fromMe: false, remote: { user: '120363000000000001', server: 'g.us' }, id: 'CCC', participant: { _serialized: '905550000002@c.us' } } })
    === 'false_' + G1 + '_CCC_905550000002@c.us');
  ok('mesaj kimliği: çözülemezse boş', mesajKimligi({ id: {} }) === '' && mesajKimligi({}) === '');
  ok('grup kimliği: grup mesajı', grupKimligi({ from: G1, id: {} }) === G1);
  ok('grup kimliği: kendi gönderdiği (fromMe → to)', grupKimligi({ fromMe: true, from: '905550000000@c.us', to: G1, id: {} }) === G1);
  ok('grup kimliği: kişisel sohbet ve durum (status) grup DEĞİL', grupKimligi({ from: OZEL, id: { remote: OZEL } }) === '' && grupKimligi({ from: 'status@broadcast', id: {} }) === '');
  ok('mesaj metni: yalnız metin + açıklamalı medya', mesajMetni({ type: 'chat', body: ' a ' }) === 'a' && mesajMetni({ type: 'image', body: 'açıklama' }) === 'açıklama'
    && mesajMetni({ type: 'ptt', body: 'x' }) === '' && mesajMetni({ type: 'sticker', body: 'x' }) === '');
  const aktif = new Set([G1]);
  const adlar = new Map([[G1, 'BEYAN GRUBU']]);
  const m1 = { id: { _serialized: 'false_' + G1 + '_M1' }, from: G1, type: 'chat', body: 'Yeni beyan\n4 palet', timestamp: 1766000000, _data: { notifyName: 'OPERASYON' } };
  const y1 = mesajYuku(m1, aktif, adlar);
  ok('yük: aktif gruptaki mesaj', y1 && y1.id === 'false_' + G1 + '_M1' && y1.grup_jid === G1 && y1.grup_adi === 'BEYAN GRUBU' && y1.gonderen === 'OPERASYON' && y1.zaman === 1766000000, y1);
  ok('yük: seçilmemiş grup → null', mesajYuku({ ...m1, from: G2 }, aktif, adlar) === null);
  ok('yük: kişisel sohbet → null', mesajYuku({ ...m1, from: OZEL, id: { _serialized: 'false_' + OZEL + '_X1' } }, aktif, adlar) === null);
  ok('yük: boş metin / durum → null', mesajYuku({ ...m1, body: '  ' }, aktif, adlar) === null && mesajYuku({ ...m1, isStatus: true }, aktif, adlar) === null);
  ok('yük: düzenlemede yeni metin', mesajYuku(m1, aktif, adlar, 'YENİ METİN').metin === 'YENİ METİN');
  const gl = grupListesi([{ isGroup: true, id: { _serialized: G1 }, name: 'A', participants: [1, 2] }, { isGroup: false, id: { _serialized: OZEL }, name: 'KİŞİ' }, { isGroup: true, id: { $1: G2 }, name: 'B' }]);
  ok('grup listesi: yalnız gruplar, $1 kimliği de', gl.length === 2 && gl[0].uye === 2 && gl[1].jid === G2, gl);
  // v686: resim yükü (kuyruğa giden) baytı TAŞIMAZ; yalnız aktif gruptaki resim; büyük resim düşer
  const rm = { id: { _serialized: 'false_' + G1 + '_R1' }, from: G1, type: 'image', body: ' 61-285 PARTİ ', timestamp: 1766000000, _data: { size: 120000, notifyName: 'OPERASYON' } };
  const ry = resimYuku(rm, aktif, adlar);
  ok('resim yükü: kimlik + grup + açıklama, bayt (veri) YOK', ry && ry.id === 'false_' + G1 + '_R1' && ry.aciklama === '61-285 PARTİ' && !('veri' in ry) && !('tur' in ry), ry);
  ok('resim yükü: seçilmemiş grup / metin mesajı / 3 MB üstü → null', resimYuku({ ...rm, from: G2 }, aktif, adlar) === null && resimYuku({ ...rm, type: 'chat' }, aktif, adlar) === null
    && resimYuku({ ...rm, _data: { size: 3000001 } }, aktif, adlar) === null);
  ok('resim verisi: jpeg/png/webp kabul, başka tür / boş / büyük atlanır', resimVerisi({ mimetype: 'image/jpeg; x=y', data: 'QUJD' }).tur === 'image/jpeg'
    && resimVerisi({ mimetype: 'video/mp4', data: 'QUJD' }).atla === 'tur' && resimVerisi(null).atla === 'indirilemedi'
    && resimVerisi({ mimetype: 'image/png', data: 'A'.repeat(4000004) }).atla === 'buyuk');

  const tmp = fs.mkdtempSync(path.join(os.tmpdir(), 'wad-'));
  const kd = path.join(tmp, 'k', 'kuyruk.json');
  const k = new Kuyruk(kd);
  ok('kuyruk: ekle', k.ekle({ islem: 'mesaj', mesaj: { id: 'X1' } }) && k.ekle({ islem: 'silme', id: 'X1' }) && k.uzunluk === 2);
  ok('kuyruk: aynı mesaj ikinci kez eklenmez', k.ekle({ islem: 'mesaj', mesaj: { id: 'X1' } }) === false && k.uzunluk === 2);
  ok('kuyruk: düzenlemenin her sürümü ayrı gider', k.ekle({ islem: 'duzenleme', mesaj: { id: 'X1' } }) && k.ekle({ islem: 'duzenleme', mesaj: { id: 'X1' } }) && k.uzunluk === 4);
  const k2 = new Kuyruk(kd);
  ok('kuyruk: diske yazılır, yeniden açılınca kaldığı yerden', k2.uzunluk === 4 && k2.ilk().mesaj.id === 'X1');
  fs.writeFileSync(kd, '{bozuk');
  ok('kuyruk: bozuk dosyada boş başlar (çökmez)', new Kuyruk(kd).uzunluk === 0);

  ok('karar: 200 tamam · 0/401/409/429/5xx tekrar · 400/413/422 at', kuyrukKarari({ kod: 200 }) === 'tamam'
    && [0, 401, 409, 429, 500, 503].every((c) => kuyrukKarari({ kod: c }) === 'tekrar') && [400, 413, 422].every((c) => kuyrukKarari({ kod: c }) === 'at'));
  const sahteSite = (kodlar) => ({ istek: async () => ({ kod: kodlar.shift(), yanit: {} }) });
  const kq = new Kuyruk(path.join(tmp, 'q.json'));
  kq.ekle({ islem: 'mesaj', mesaj: { id: 'Q1' } });
  const bilgi = { hataSayisi: 0 };
  let r = await birTur(kq, sahteSite([0]), bilgi);
  ok('işçi: ağ hatasında öğe KALIR, 5 sn bekler', r.durum === 'tekrar' && r.bekleMs === 5000 && kq.uzunluk === 1);
  r = await birTur(kq, sahteSite([503]), bilgi);
  ok('işçi: ardışık hatada geri çekilme büyür', r.bekleMs === 15000 && kq.uzunluk === 1);
  r = await birTur(kq, sahteSite([200]), bilgi);
  ok('işçi: 200 → öğe silinir, sayaç sıfırlanır', r.durum === 'tamam' && kq.uzunluk === 0 && bilgi.hataSayisi === 0);
  kq.ekle({ islem: 'mesaj', mesaj: { id: 'Q2' } });
  r = await birTur(kq, sahteSite([409]), bilgi);
  ok('işçi: 409 (sayaç) hemen bir kez yeniden', r.durum === 'tekrar' && r.bekleMs === 0 && kq.uzunluk === 1);
  r = await birTur(kq, sahteSite([422]), bilgi);
  ok('işçi: 422 kalıcı hata → atılır', r.durum === 'at' && kq.uzunluk === 0);
  ok('işçi: boş kuyruk', (await birTur(kq, sahteSite([]), bilgi)).durum === 'bos');

  // Tek sıra: yavaş ilk istek bitmeden ikincisi gönderilmez; sayaçlar gönderim sırasıyla artar.
  const gonderilen = [];
  let acik = 0; let enCokAcik = 0;
  const site = new Site({
    adres: 'https://ornek.test/api_whatsapp_dinleyici.php', anahtar: 'b'.repeat(40),
    fetch: async (u, o) => {
      acik++; enCokAcik = Math.max(enCokAcik, acik);
      gonderilen.push(Number(o.headers['X-WA-Sayac']));
      await bekle(JSON.parse(o.body).gecikme);
      acik--;
      return { status: 200, json: async () => ({ ok: true }) };
    },
  });
  await Promise.all([site.istek({ gecikme: 80 }), site.istek({ gecikme: 1 }), site.istek({ gecikme: 1 })]);
  ok('site: istekler TEK sırada, sayaç gönderim sırasıyla artar', enCokAcik === 1 && gonderilen.length === 3 && gonderilen[0] < gonderilen[1] && gonderilen[1] < gonderilen[2], { enCokAcik, gonderilen });
  const hatali = new Site({ adres: 'https://ornek.test/x', anahtar: 'b'.repeat(40), fetch: async () => { throw new Error('ECONNREFUSED'); } });
  const hr = await hatali.istek({});
  ok('site: ağ hatası reddetmez, kod 0 döner', hr.kod === 0 && /ECONNREFUSED/.test(hr.hata));
  let atti = false;
  try { new Site({ adres: 'https://ornek.test/x', anahtar: 'kisa' }); } catch (e) { atti = true; }
  ok('site: kısa anahtar reddedilir', atti);

  console.log('\n=== 2. Uçtan uca (gerçek PHP ucu) ===');
  const php = spawn('php', [path.join(__dirname, '_wa_dinleyici_kopru.php')], { stdio: ['pipe', 'pipe', 'inherit'] });
  const satirlar = readline.createInterface({ input: php.stdout });
  const bekleyen = [];
  let ilkSatir = null;
  const ilk = new Promise((res) => { ilkSatir = res; });
  satirlar.on('line', (l) => {
    if (ilkSatir) { const f = ilkSatir; ilkSatir = null; f(JSON.parse(l)); return; }
    const f = bekleyen.shift();
    if (f) f(JSON.parse(l));
  });
  const kopru = (v) => new Promise((res) => { bekleyen.push(res); php.stdin.write(JSON.stringify(v) + '\n'); });
  const { anahtar, ornek } = await ilk;
  const sorgu = async () => (await kopru({ komut: 'sorgu' })).yanit;

  const istekler = [];
  const sahteFetch = async (url, o) => {
    const govdeM = String(o.body);
    istekler.push(JSON.parse(govdeM).islem);
    const r = await kopru({ basliklar: o.headers, govde: govdeM });
    return { status: r.kod, json: async () => r.yanit };
  };

  // Sahte whatsapp-web.js
  const gonderimCagrilari = [];
  const sohbetMesajlari = {
    [G1]: [
      { id: { _serialized: 'false_' + G1 + '_ESKI' }, from: G1, type: 'chat', body: ornek + '\nESKİ', timestamp: Math.floor(Date.now() / 1000) - 3 * 86400 },
      { id: { $1: 'false_' + G1 + '_TELAFI' }, from: G1, type: 'chat', body: ornek + '\nTELAFİ', timestamp: Math.floor(Date.now() / 1000) - 3600, _data: { notifyName: 'OPERASYON' } },
    ],
  };
  let istemci = null;
  let kurulum = 0;
  const kapatilan = [];
  let getChatsSayac = 0;
  let sayfaOkuma = 0;
  // Yedek okuma: sayfadaki sohbet deposu (WAWebCollections.Chat). Sahte sayfa, dinleyicinin verdiği işlevi sahte bir window ile çalıştırır.
  const sahteSayfa = {
    async evaluate(fn) {
      sayfaOkuma++;
      const model = (user, server, ad, uye) => ({ id: { user, server, $1: user + '@' + server }, formattedTitle: ad, groupMetadata: uye === null ? undefined : { participants: { getModelsArray: () => new Array(uye).fill(0) } } });
      const eski = global.window;
      global.window = { require: (m) => (m === 'WAWebCollections' ? { Chat: { getModelsArray: () => [
        model(G1.split('@')[0], 'g.us', 'BEYAN GRUBU', 3), model(G2.split('@')[0], 'g.us', 'GENEL SOHBET', null), model(OZEL.split('@')[0], 'c.us', 'KİŞİ', null),
      ] } } : null) };
      try { return fn(); } finally { global.window = eski; }
    },
  };
  class SahteClient extends EventEmitter {
    constructor(o) { super(); this.o = o; this.info = { wid: { user: '905550000000' } }; this.pupPage = sahteSayfa; this.no = ++kurulum; istemci = this; }
    // Yalnız ilk açılışta QR; sonraki kurulumlar kayıtlı oturumu geri yükler gibi davranır (olayları test sürer).
    async initialize() { if (this.no === 1) setTimeout(() => this.emit('qr', '2@SAHTEQR0123456789,ABC==,DEF='), 30); }
    async getWWebVersion() { return '2.3000.1023204200'; }
    // Gerçek makinede görülen arıza: WhatsApp Web güncellemesi getChats()'i "r" hatasıyla bozar → ilk çağrı atar, yedek okuma devreye girer.
    async getChats() {
      if (++getChatsSayac === 1) throw new Error('r');
      return [{ isGroup: true, id: { _serialized: G1 }, name: 'BEYAN GRUBU', participants: [1, 2, 3] },
        { isGroup: true, id: { _serialized: G2 }, name: 'GENEL SOHBET', participants: [1] },
        { isGroup: false, id: { _serialized: OZEL }, name: 'KİŞİ' }];
    }
    async getChatById(jid) { return { fetchMessages: async () => sohbetMesajlari[jid] || [] }; }
    async getMessageById(id) { return resimMesajlari[id] || null; }
    async destroy() { kapatilan.push(this.no); }
    // Gönderen çağrılar: dinleyici bunlara HİÇ dokunmamalı
    async sendMessage() { gonderimCagrilari.push('sendMessage'); }
    async sendSeen() { gonderimCagrilari.push('sendSeen'); }
  }
  class SahteLocalAuth { constructor(o) { this.o = o; } }
  // v686: resim mesajları (getMessageById ile bulunur; downloadMedia yalnız okuma — çağrılar sayılır)
  const PNG_B64 = Buffer.concat([Buffer.from([0x89, 0x50, 0x4E, 0x47, 0x0D, 0x0A, 0x1A, 0x0A]), Buffer.alloc(64)]).toString('base64');
  const indirilen = [];
  const resimMesajlari = {};
  const resimMesaji = (son, mime) => {
    const m = { id: { _serialized: 'false_' + G1 + '_' + son }, from: G1, type: 'image', body: '', timestamp: Math.floor(Date.now() / 1000), _data: { size: 2000, notifyName: 'OPERASYON' },
      downloadMedia: async () => { indirilen.push(son); return { mimetype: mime, data: PNG_B64 }; } };
    resimMesajlari[m.id._serialized] = m;
    return m;
  };

  const { main, SURUM, ayarOku } = require(path.join(ARAC, 'dinleyici.js'));
  const gunluk = [];
  const ozgunLog = console.log;
  console.log = (...a) => { const s = a.join(' '); if (/^(PASS|FAIL) /.test(s) || s.startsWith('\n')) ozgunLog(...a); else gunluk.push(s); };
  await main({
    ayar: { site: 'https://ornek.test/api_whatsapp_dinleyici.php', anahtar, veriDizini: path.join(tmp, 'veri'), chromeYolu: '', waWebSurum: '', telafiLimit: 100 },
    wwebjs: { Client: SahteClient, LocalAuth: SahteLocalAuth },
    fetch: sahteFetch,
    sureler: { hazirBekleMs: 600, yenidenTabanMs: 50 },
  });
  ok('istemci her açılışta yeni LocalAuth ile kurulur (oturum veri dizininde)', istemci && istemci.o.authStrategy instanceof SahteLocalAuth && istemci.o.authStrategy.o.dataPath.startsWith(path.join(tmp, 'veri')));
  ok('WhatsApp Web sürümü sabitlenmemişse yerel önbellek', istemci.o.webVersionCache.type === 'local' && !istemci.o.webVersion);

  let s = await kadar(async () => { const v = await sorgu(); return v.ayar.istemci_durum === 'QR_BEKLIYOR' && v.ayar.qr_metin ? v : null; });
  ok('QR olayı nabızla panele ulaşır (imza site tarafında doğrulandı)', s && s.ayar.qr_metin === '2@SAHTEQR0123456789,ABC==,DEF=', s && s.ayar);

  istemci.emit('authenticated');
  istemci.emit('ready');
  s = await kadar(async () => { const v = await sorgu(); return v.gruplar.length === 2 && v.ayar.istemci_durum === 'HAZIR' ? v : null; });
  ok('hazır: durum + numara + sürümler bildirilir', s && s.ayar.wa_numara === '905550000000' && s.ayar.istemci_surum === SURUM && s.ayar.waweb_surum === '2.3000.1023204200', s && s.ayar);
  ok('hazır: YALNIZ gruplar bildirilir, hepsi KAPALI başlar', s && s.gruplar.every((g) => Number(g.aktif) === 0) && !s.gruplar.some((g) => g.grup_jid === OZEL), s && s.gruplar);
  ok('QR doğrulanınca panelden silinir', s && !s.ayar.qr_metin);
  ok('getChats "r" hatası verince gruplar sayfadaki sohbet deposundan okunur (yedek yol; kişisel sohbet yok, üye sayısı var)', getChatsSayac === 1 && sayfaOkuma === 1
    && s && s.gruplar.length === 2 && Number((s.gruplar.find((g) => g.grup_jid === G1) || {}).uye_sayisi) === 3, s && s.gruplar);

  // Durdurulmuşken (varsayılan) gelen mesaj siteye hiç gitmez
  const onceMesaj = istekler.filter((x) => x === 'mesaj').length;
  istemci.emit('message_create', { id: { _serialized: 'false_' + G1 + '_DUR1' }, from: G1, type: 'chat', body: ornek, timestamp: Math.floor(Date.now() / 1000) });
  await bekle(300);
  ok('dinleyici durdurulmuşken mesaj siteye GÖNDERİLMEZ', istekler.filter((x) => x === 'mesaj').length === onceMesaj);

  // Panelden: G1 dinlemeye aç + başlat; istemci yeniden hazır olunca (yeniden bağlanma) nabızla öğrenir ve telafi yapar
  await kopru({ komut: 'grup_ac', jid: G1 });
  await kopru({ komut: 'durum', calis: true });
  istemci.emit('ready');
  s = await kadar(async () => { const v = await sorgu(); return v.mesajlar.some((m) => m.wa_mesaj_id === 'false_' + G1 + '_TELAFI' && m.durum === 'ayristirildi') ? v : null; });
  ok('başlatınca telafi: son 24 saatteki mesaj ayrıştırılır ($1 kimliği)', !!s, s && s.mesajlar);
  ok('telafi: 24 saatten eski mesaj gönderilmez', s && !s.mesajlar.some((m) => m.wa_mesaj_id.endsWith('_ESKI')));

  istemci.emit('message_create', { id: { _serialized: 'false_' + G1 + '_CANLI' }, from: G1, type: 'chat', body: ornek + '\nCANLI', timestamp: Math.floor(Date.now() / 1000), _data: { notifyName: 'OPERASYON' } });
  istemci.emit('message_create', { id: { _serialized: 'false_' + G1 + '_SOHBET' }, from: G1, type: 'chat', body: 'Günaydın, araç kaçta?', timestamp: Math.floor(Date.now() / 1000) });
  istemci.emit('message_create', { id: { _serialized: 'false_' + G2 + '_KAPALI' }, from: G2, type: 'chat', body: ornek + '\nKAPALI', timestamp: Math.floor(Date.now() / 1000) });
  istemci.emit('message_create', { id: { _serialized: 'false_' + OZEL + '_OZEL' }, from: OZEL, type: 'chat', body: ornek + '\nÖZEL', timestamp: Math.floor(Date.now() / 1000) });
  istemci.emit('message_create', { id: { _serialized: 'false_' + G1 + '_SES' }, from: G1, type: 'ptt', body: '', timestamp: Math.floor(Date.now() / 1000) });
  s = await kadar(async () => { const v = await sorgu(); return v.mesajlar.some((m) => m.wa_mesaj_id.endsWith('_CANLI') && m.durum === 'ayristirildi') && v.mesajlar.some((m) => m.wa_mesaj_id.endsWith('_SOHBET')) ? v : null; });
  ok('canlı beyan mesajı → "inceleme bekliyor"', !!s, s && s.mesajlar);
  ok('sohbet mesajı: aday değil (AI\'a gitmez)', s && s.mesajlar.find((m) => m.wa_mesaj_id.endsWith('_SOHBET')).durum === 'aday_degil' && s.ai === 2, s && s.ai);
  ok('kapalı grup / kişisel sohbet / sesli mesaj siteye HİÇ ulaşmaz', s && !s.mesajlar.some((m) => /_(KAPALI|OZEL|SES|DUR1)$/.test(m.wa_mesaj_id)));
  ok('FAZ 1: hiçbir beyan taslağı açılmadı', s && s.beyan === 0);

  istemci.emit('message_edit', { id: { _serialized: 'false_' + G1 + '_CANLI' }, from: G1, type: 'chat', body: ornek + '\nCANLI 2', timestamp: Math.floor(Date.now() / 1000) }, ornek + '\nCANLI 2', ornek + '\nCANLI');
  istemci.emit('message_revoke_everyone', { id: { _serialized: 'false_' + G1 + '_TELAFI' }, from: G1, type: 'revoked', body: '' }, { id: { $1: 'false_' + G1 + '_TELAFI' }, from: G1, type: 'chat', body: ornek });
  istemci.emit('message_revoke_everyone', { id: { _serialized: 'false_' + G2 + '_X' }, from: G2, type: 'revoked' }, null);
  s = await kadar(async () => { const v = await sorgu(); const c = v.mesajlar.find((m) => m.wa_mesaj_id.endsWith('_CANLI')); const tt = v.mesajlar.find((m) => m.wa_mesaj_id.endsWith('_TELAFI')); return c && Number(c.duzenlendi) === 1 && tt && Number(tt.silindi) === 1 ? v : null; });
  ok('düzenleme ve "herkesten silme" işaretlenir', !!s, s && s.mesajlar);
  ok('düzenleme AI\'ı yeniden çağırmaz', s && s.ai === 2, s && s.ai);
  ok('kapalı gruptaki silme gönderilmez', !istekler.includes('silme') || istekler.filter((x) => x === 'silme').length === 1, istekler);

  // v686: resim okuma kapalıyken resim kuyruğa girmez / indirilmez; açılınca okunur ve son beyan mesajına eklenir
  istemci.emit('message_create', resimMesaji('RKAPALI', 'image/png'));
  await bekle(300);
  ok('resim okuma KAPALI: resim siteye gitmez, indirilmez', !istekler.includes('resim') && indirilen.length === 0, { istekler: istekler.slice(-5), indirilen });
  await kopru({ komut: 'resim_ac' });
  istemci.emit('ready');   // nabız → site "resim: açık" der
  await kadar(async () => (gunluk.some((g) => g.includes('Resim okuma: açık')) ? true : null));
  ok('nabız yanıtı resim okumayı açar (günlükte)', gunluk.some((g) => g.includes('Resim okuma: açık')), gunluk.slice(-5));
  istemci.emit('message_create', resimMesaji('RTABLO', 'image/png'));
  s = await kadar(async () => { const v = await sorgu(); return v.mesajlar.some((m) => m.wa_mesaj_id.endsWith('_RTABLO') && m.durum === 'resim_okundu') ? v : null; });
  ok('resim açıkken: gönderim anında indirilir, Gemini okur → "resim_okundu"', !!s && indirilen.includes('RTABLO') && s.gorsel === 1, s && { m: s.mesajlar.slice(-2), g: s.gorsel });
  ok('resimden okunan çekici/dorse/şoför/telefon son beyan mesajına eklendi', s && s.resim_birlesen >= 1, s && s.resim_birlesen);
  istemci.emit('message_create', resimMesaji('RVIDEO', 'video/mp4'));
  await kadar(async () => (gunluk.some((g) => g.includes('Resim atlandı') && g.includes('"neden":"tur"')) ? true : null));
  s = await sorgu();
  ok('desteklenmeyen tür: indirilir ama siteye GÖNDERİLMEZ (atlanır, sıra tıkanmaz)', indirilen.includes('RVIDEO') && !s.mesajlar.some((m) => m.wa_mesaj_id.endsWith('_RVIDEO')) && s.gorsel === 1, { g: s.gorsel });
  ok('resim baytı kuyruk dosyasına YAZILMAZ', !fs.readFileSync(path.join(tmp, 'veri', 'kuyruk.json'), 'utf8').includes(PNG_B64.slice(0, 12)));
  ok('günlük: resim içeriği/açıklaması yazılmaz', !gunluk.some((g) => g.includes(PNG_B64.slice(0, 12)) || g.includes('55ASY69')));

  ok('hazır bekçisi: "Doğrulandı"dan hemen sonra "Hazır" gelince istemci yeniden kurulmaz', kurulum === 1 && kapatilan.length === 0, { kurulum, kapatilan });
  istemci.emit('disconnected', 'NAVIGATION');
  s = await kadar(async () => { const v = await sorgu(); return v.ayar.istemci_durum === 'KOPUK' && v.ayar.son_hata ? v : null; });
  ok('kopma: panelde KOPUK + hata açıklaması', !!s && /koptu/i.test(s.ayar.son_hata), s && s.ayar);
  sohbetMesajlari[G1].push({ id: { _serialized: 'false_' + G1 + '_KOPUKKEN' }, from: G1, type: 'chat', body: ornek + '\nKOPUKKEN', timestamp: Math.floor(Date.now() / 1000) - 60 });
  await kadar(async () => (kurulum === 2 ? true : null));
  istemci.emit('ready');   // yeniden bağlandı
  s = await kadar(async () => { const v = await sorgu(); return v.mesajlar.some((m) => m.wa_mesaj_id.endsWith('_KOPUKKEN') && m.durum === 'ayristirildi') ? v : null; });
  ok('yeniden bağlanınca kopukken gelen mesaj telafi edilir', !!s, s && s.mesajlar);
  // Panelde sonradan işaretlenen grup: işaretleme nabızla gelene kadar atılan mesaj o grubun telafisiyle alınır
  sohbetMesajlari[G2] = [{ id: { _serialized: 'false_' + G2 + '_SONRADAN' }, fromMe: true, to: G2, from: '905550000000@c.us', type: 'chat', body: ornek + '\nSONRADAN', timestamp: Math.floor(Date.now() / 1000) - 30 }];
  await kopru({ komut: 'grup_ac', jid: G2 });
  istemci.emit('ready');   // nabız tetiklenir → G2 yeni dinlenen
  s = await kadar(async () => { const v = await sorgu(); return v.mesajlar.some((m) => m.wa_mesaj_id.endsWith('_SONRADAN') && m.durum === 'ayristirildi') ? v : null; });
  ok('yeni işaretlenen grup: işaretlemeden hemen önce atılan (kendi) mesaj telafiyle alınır', !!s, s && s.mesajlar);
  ok('günlük: grup değişimi ve "Mesaj alındı" yazılır, mesaj metni günlüğe YAZILMAZ', gunluk.some((g) => g.includes('Dinlenen gruplar değişti') && g.includes('"eklenen":1'))
    && gunluk.some((g) => g.includes('Mesaj alındı') && g.includes('BEYAN GRUBU')) && !gunluk.some((g) => g.includes('SONRADAN') || g.includes('CANLI')), gunluk.slice(-8));

  // Hazır bekçisi: oturum geri yüklenir ("authenticated") ama "ready" hiç gelmez → süre dolunca tarayıcı kapatılıp istemci yeniden kurulur
  istemci.emit('disconnected', 'NAVIGATION');
  await kadar(async () => (kurulum === 3 ? true : null));
  const takilan = istemci;
  takilan.emit('authenticated');
  const yeni = await kadar(async () => (kurulum === 4 ? istemci : null));
  ok('hazır bekçisi: "Hazır" gelmeyince eski istemci kapatılır, yenisi kurulur', !!yeni && kapatilan.includes(3), { kurulum, kapatilan });
  ok('hazır bekçisi: günlüğe yazılır (kaçıncı kez, sayfa adresi alanı)', gunluk.some((g) => g.includes('Hazır gelmedi') && g.includes('"ardisik":1')), gunluk.slice(-5));
  s = await kadar(async () => { const v = await sorgu(); return /yüklenmedi/.test(v.ayar.son_hata || '') ? v : null; });
  ok('hazır bekçisi: panelde son hata açıklaması', !!s, s && s.ayar);
  if (yeni) { yeni.emit('authenticated'); yeni.emit('ready'); }
  await bekle(900);
  s = await kadar(async () => { const v = await sorgu(); return v.ayar.istemci_durum === 'HAZIR' ? v : null; });
  ok('hazır bekçisi: yeni istemci hazır olunca bir daha yeniden başlatmaz', kurulum === 4 && !!s, { kurulum, durum: s && s.ayar.istemci_durum });
  ok('dinleyici WhatsApp\'a hiçbir şey göndermedi (sendMessage/sendSeen çağrısı yok)', gonderimCagrilari.length === 0, gonderimCagrilari);
  ok('kuyruk boşaldı (her şey siteye ulaştı)', JSON.parse(fs.readFileSync(path.join(tmp, 'veri', 'kuyruk.json'), 'utf8')).length === 0);

  // ── Köprü programı kancaları (v683, dinleyici 1.1.0): günlük dosyası, PID, durum dosyası, durdurma bayrağı ──
  const kkd = path.join(tmp, 'kopru');
  const ortam = { WA_DINLEYICI_LOG: path.join(kkd, 'wa.log'), WA_DINLEYICI_PID: path.join(kkd, 'wa.pid'), WA_DINLEYICI_DUR: path.join(kkd, 'wa.dur'), WA_DINLEYICI_DURUM: path.join(kkd, 'wa_durum.json') };
  fs.mkdirSync(kkd, { recursive: true });
  fs.writeFileSync(ortam.WA_DINLEYICI_DUR, '');   // eski (kalmış) bayrak açılışta silinmeli, programı durdurmamalı
  let cikisKodu = null;
  let ikinci = null;
  class SahteClient2 extends EventEmitter {
    constructor() { super(); this.kapandi = false; ikinci = this; }
    async initialize() {}
    async destroy() { this.kapandi = true; }
  }
  const sabitFetch = async () => ({ status: 200, json: async () => ({ ok: true, komut: 'dur', gruplar: [], aralik_sn: 60 }) });
  await main({
    ayar: { site: 'https://ornek.test/api_whatsapp_dinleyici.php', anahtar, veriDizini: path.join(kkd, 'veri'), chromeYolu: '', waWebSurum: '', telafiLimit: 100 },
    wwebjs: { Client: SahteClient2, LocalAuth: SahteLocalAuth }, fetch: sabitFetch, ortam, cikis: (k) => { cikisKodu = k; }, durBakMs: 100,
    sureler: { hazirBekleMs: 60000, yenidenTabanMs: 50 },
  });
  await bekle(300);
  ok('kanca: PID dosyası süreç numarasını taşır', fs.existsSync(ortam.WA_DINLEYICI_PID) && fs.readFileSync(ortam.WA_DINLEYICI_PID, 'utf8') === String(process.pid));
  ok('kanca: açılışta kalmış durdurma bayrağı silinir, program çalışmaya devam eder', !fs.existsSync(ortam.WA_DINLEYICI_DUR) && cikisKodu === null);
  const dj = (() => { try { return JSON.parse(fs.readFileSync(ortam.WA_DINLEYICI_DURUM, 'utf8')); } catch (e) { return null; } })();
  ok('kanca: durum dosyası (istemci, sürüm, kuyruk; mesaj/grup adı yok)', dj && dj.istemci === 'BASLIYOR' && dj.surum === SURUM && typeof dj.kuyruk === 'number' && !('gruplar' in dj), dj);
  ok('kanca: günlük dosyaya da yazılır', fs.existsSync(ortam.WA_DINLEYICI_LOG) && fs.readFileSync(ortam.WA_DINLEYICI_LOG, 'utf8').includes('Dinleyici ' + SURUM + ' başlıyor'));
  fs.writeFileSync(ortam.WA_DINLEYICI_DUR, '1');
  await kadar(async () => (cikisKodu !== null ? true : null));
  ok('kanca: durdurma bayrağı → tarayıcı kapatılır, program 0 ile çıkar', cikisKodu === 0 && ikinci && ikinci.kapandi, { cikisKodu });
  ok('kanca: çıkışta PID, durum ve bayrak dosyaları silinir', !fs.existsSync(ortam.WA_DINLEYICI_PID) && !fs.existsSync(ortam.WA_DINLEYICI_DURUM) && !fs.existsSync(ortam.WA_DINLEYICI_DUR));
  ok('kanca: günlükte kapanış nedeni yazılır', fs.readFileSync(ortam.WA_DINLEYICI_LOG, 'utf8').includes('Kapanıyor (durdurma isteği)'));
  const eskiVeri = process.env.WA_DINLEYICI_VERI;
  process.env.WA_DINLEYICI_VERI = path.join(kkd, 'baska_veri');
  ok('kanca: WA_DINLEYICI_VERI oturum/kuyruk klasörünü belirler', ayarOku().veriDizini === path.resolve(kkd, 'baska_veri'));
  if (eskiVeri === undefined) delete process.env.WA_DINLEYICI_VERI; else process.env.WA_DINLEYICI_VERI = eskiVeri;
  console.log = ozgunLog;

  console.log('\n=== 3. Statik ===');
  const kaynak = ['dinleyici.js', ...fs.readdirSync(path.join(ARAC, 'lib')).map((f) => 'lib/' + f)]
    .map((f) => fs.readFileSync(path.join(ARAC, f), 'utf8').replace(/\/\/[^\n]*|\/\*[\s\S]*?\*\//g, '')).join('\n');
  ok('kaynakta gönderen hiçbir WhatsApp çağrısı yok', !/\.(sendMessage|sendSeen|reply|react|forward|sendPresenceAvailable|sendStateTyping|markUnread|archive|pin|mute|delete|setStatus|createGroup|acceptInvite|leave)\s*\(/.test(kaynak));
  const indirme = kaynak.match(/\.downloadMedia\s*\(/g) || [];
  const dj2 = fs.readFileSync(path.join(ARAC, 'dinleyici.js'), 'utf8');
  const hazirla = (dj2.match(/async function resimHazirla\([\s\S]*?\n  \}/) || [''])[0];
  ok('downloadMedia (yalnız okuma) TEK yerde: resimHazirla, resim okuma açıkken', indirme.length === 1 && /\.downloadMedia\s*\(/.test(hazirla) && /if \(!durum\.resim\)/.test(hazirla), { adet: indirme.length });
  ok('resimHazirla diske dokunmaz (fs yok; bayt yalnız bellekte siteye gider)', hazirla !== '' && !/\bfs\./.test(hazirla));
  const paket = JSON.parse(fs.readFileSync(path.join(ARAC, 'package.json'), 'utf8'));
  ok('whatsapp-web.js sürümü SABİT (^/~ yok)', /^\d+\.\d+\.\d+$/.test(paket.dependencies['whatsapp-web.js']), paket.dependencies);
  const gi = fs.readFileSync(path.join(KOK, '.gitignore'), 'utf8');
  ok('ayar.json (anahtar) + oturum verisi git dışında', gi.includes('tools/wa_dinleyici/ayar.json') && gi.includes('tools/wa_dinleyici/veri/'));
  ok('örnek ayarda gerçek anahtar yok', !/[0-9a-f]{64}/.test(fs.readFileSync(path.join(ARAC, 'ayar.ornek.json'), 'utf8')));

  php.stdin.end();
  fs.rmSync(tmp, { recursive: true, force: true });
  console.log('\n' + gecen + ' geçti, ' + kalan + ' kaldı');
  process.exit(kalan === 0 ? 0 : 1);
})().catch((e) => { console.log('FAIL beklenmeyen hata :: ' + (e && e.stack || e)); process.exit(1); });
