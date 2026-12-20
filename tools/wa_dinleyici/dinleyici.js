'use strict';
// =========================================================
// tools/wa_dinleyici/dinleyici.js — Asya Fresh WhatsApp grup dinleyicisi (Faz 1, sürüm aşağıda)
//
// Şirket sunucusunda sürekli çalışır. whatsapp-web.js ile şirket numarasına "bağlı cihaz" olarak bağlanır,
// panelde seçilen gruplardaki mesajları imzalı istekle siteye (api_whatsapp_dinleyici.php) iletir.
//
// KESİN KURALLAR (numaranın engellenme riskini en düşükte tutar):
//   • HİÇ mesaj göndermez, yanıtlamaz, tepki bırakmaz, okundu İŞARETLEMEZ (bu dosyada ve lib/ altında
//     gönderen hiçbir whatsapp-web.js çağrısı yok — scripts/wa_dinleyici_js_smoke.js bunu denetler).
//   • Kişisel sohbetler ve seçilmemiş gruplar siteye HİÇ gönderilmez (burada düşürülür).
//   • Medya dosyası indirilmez; yalnız açıklama metni gider. TEK İSTİSNA (1.2.0): site "resim okuma"yı açtıysa
//     dinlenen gruptaki RESİM gönderim anında okunur (downloadMedia = yalnız okuma), siteye gönderilir; diske yazılmaz.
// Kurulum ve işletim: BENIOKU.md. Windows sunucuda SEBO Köprü programının WhatsApp sekmesi bu dosyayı gizli
// çalıştırır ve şu ortam değişkenleriyle yönetir (hepsi isteğe bağlı; elle çalıştırmada gerekmez):
//   WA_DINLEYICI_SITE / _ANAHTAR   site ucu ve anahtar (ayar.json yerine)
//   WA_DINLEYICI_VERI              oturum + kuyruk klasörü (varsayılan ./veri)
//   WA_DINLEYICI_LOG               günlük dosyası (5 MB'ta .1'e devredilir; konsola da yazılır)
//   WA_DINLEYICI_PID               süreç numarası dosyası (çıkışta silinir)
//   WA_DINLEYICI_DUR               durdurma bayrağı: bu dosya oluşunca tarayıcı düzgün kapatılır ve program çıkar
//   WA_DINLEYICI_DURUM             durum dosyası (JSON: istemci, numara, hazır, kuyruk; her nabızda yazılır)
// =========================================================
const fs = require('fs');
const path = require('path');
const { Site } = require('./lib/site');
const { Kuyruk } = require('./lib/kuyruk');
const { birTur } = require('./lib/isci');
const { mesajYuku, mesajKimligi, grupKimligi, grupListesi, resimYuku, resimVerisi } = require('./lib/mesaj');

const SURUM = '1.2.0';
const KOK = __dirname;

// ── Ayar ──────────────────────────────────────────────────
function ayarOku() {
  const dosya = path.join(KOK, 'ayar.json');
  let a = {};
  try { a = JSON.parse(fs.readFileSync(dosya, 'utf8')); } catch (e) {
    if (fs.existsSync(dosya)) throw new Error('ayar.json okunamadı: ' + e.message);
  }
  return {
    site: String(process.env.WA_DINLEYICI_SITE || a.site || '').trim(),
    anahtar: String(process.env.WA_DINLEYICI_ANAHTAR || a.anahtar || '').trim(),
    veriDizini: process.env.WA_DINLEYICI_VERI ? path.resolve(process.env.WA_DINLEYICI_VERI) : path.resolve(KOK, a.veriDizini || './veri'),
    chromeYolu: process.env.WA_DINLEYICI_CHROME || a.chromeYolu || '',
    waWebSurum: /^[0-9][0-9A-Za-z.-]{2,39}$/.test(String(a.waWebSurum || '')) ? String(a.waWebSurum) : '',
    telafiLimit: Math.max(10, Math.min(500, Number(a.telafiLimit) || 100)),
    // Bekçi: "Doğrulandı"dan sonra bu kadar saniyede "Hazır" gelmezse tarayıcı kapatılıp yeniden açılır (60–1800, varsayılan 180).
    hazirBekleSn: Math.max(60, Math.min(1800, Number(a.hazirBekleSn) || 180)),
  };
}

// Günlük: konsola ve (WA_DINLEYICI_LOG verildiyse) dosyaya. Dosya 5 MB'ı geçince .1'e devredilir (tek yedek).
const GUNLUK_AZAMI = 5 * 1024 * 1024;
let gunlukDosyasi = '';
function log(mesaj, ek) {
  const satir = new Date().toISOString() + ' ' + mesaj + (ek ? ' ' + JSON.stringify(ek) : '');
  console.log(satir);
  if (!gunlukDosyasi) return;
  try {
    try { if (fs.statSync(gunlukDosyasi).size > GUNLUK_AZAMI) fs.renameSync(gunlukDosyasi, gunlukDosyasi + '.1'); } catch (e) { /* dosya henüz yok */ }
    fs.appendFileSync(gunlukDosyasi, satir + '\n', 'utf8');
  } catch (e) { /* günlük yazılamazsa program durmaz */ }
}

function kutuphaneSurumu() {
  try { return require('whatsapp-web.js/package.json').version; } catch (e) { return ''; }
}

const bekle = (ms) => new Promise((r) => setTimeout(r, ms));

// ── Ana akış ─────────────────────────────────────────────
// deps yalnız test içindir (scripts/wa_dinleyici_js_smoke.js): { ayar, wwebjs: {Client, LocalAuth}, fetch, sureler }.
/**
 * Yedek grup listesi: whatsapp-web.js'in kimlik çevirisine güvenmeden WhatsApp Web'in sohbet deposunu okur.
 * Kimlik id.user + '@g.us' ile kurulur (id._serialized / id.$1 adı değişse de çalışır). Yalnız okur.
 */
async function sayfadanGruplar(client) {
  if (!client || !client.pupPage) throw new Error('Sayfa erişimi yok');
  return client.pupPage.evaluate(() => {
    const Chat = window.require('WAWebCollections').Chat;
    const liste = typeof Chat.getModelsArray === 'function' ? Chat.getModelsArray() : (Chat.models || []);
    return liste.filter((c) => c && c.id && c.id.server === 'g.us' && c.id.user).map((c) => {
      let uye = null;
      try {
        const p = c.groupMetadata && c.groupMetadata.participants;
        if (p) uye = typeof p.length === 'number' ? p.length : (typeof p.getModelsArray === 'function' ? p.getModelsArray().length : null);
      } catch (e) { uye = null; }
      return { isGroup: true, id: { _serialized: String(c.id.user) + '@g.us' }, name: String(c.formattedTitle || c.name || ''), uye };
    });
  });
}

async function main(deps = {}) {
  const ayar = deps.ayar || ayarOku();
  const ortam = deps.ortam || process.env;
  const cikis = deps.cikis || ((kod) => process.exit(kod));
  gunlukDosyasi = ortam.WA_DINLEYICI_LOG ? String(ortam.WA_DINLEYICI_LOG) : '';
  const pidDosyasi = ortam.WA_DINLEYICI_PID ? String(ortam.WA_DINLEYICI_PID) : '';
  const durDosyasi = ortam.WA_DINLEYICI_DUR ? String(ortam.WA_DINLEYICI_DUR) : '';
  const durumDosyasi = ortam.WA_DINLEYICI_DURUM ? String(ortam.WA_DINLEYICI_DURUM) : '';
  for (const d of [gunlukDosyasi, pidDosyasi, durDosyasi, durumDosyasi]) {
    if (d) { try { fs.mkdirSync(path.dirname(d), { recursive: true }); } catch (e) { /* */ } }
  }
  if (durDosyasi) { try { fs.unlinkSync(durDosyasi); } catch (e) { /* eski bayrak yok */ } }
  if (pidDosyasi) { try { fs.writeFileSync(pidDosyasi, String(process.pid), 'utf8'); } catch (e) { log('PID dosyası yazılamadı', { hata: e.message }); } }
  const site = new Site({ adres: ayar.site, anahtar: ayar.anahtar, fetch: deps.fetch });
  const kuyruk = new Kuyruk(path.join(ayar.veriDizini, 'kuyruk.json'));
  const { Client, LocalAuth } = deps.wwebjs || require('whatsapp-web.js');
  // Süreler (ms). Testler kısaltır; gerçekte ayar.json › hazirBekleSn ve 15 sn'lik geri çekilme tabanı.
  const sureler = {
    hazirBekleMs: (Number(ayar.hazirBekleSn) || 180) * 1000,
    yenidenTabanMs: 15000,
    ...(deps.sureler || {}),
  };

  const durum = {
    istemci: 'BASLIYOR', qr: '', numara: '', waweb: '',
    komut: 'dur', aktif: new Set(), grupAdlari: new Map(),
    hazir: false, telafiYapildi: false, aralikSn: 60, telafiSaat: 24,
    resim: false,   // 1.2.0: site resim okumayı açtı mı (nabız yanıtı)
  };

  // authStrategy her istemcide YENİ kurulur (LocalAuth örneği kurulduğu istemciye bağlanır).
  const istemciAyari = () => ({
    authStrategy: new LocalAuth({ clientId: 'asya', dataPath: path.join(ayar.veriDizini, 'oturum') }),
    puppeteer: {
      headless: true,
      args: ['--no-sandbox', '--disable-setuid-sandbox', '--disable-dev-shm-usage'],
      ...(ayar.chromeYolu ? { executablePath: ayar.chromeYolu } : {}),
    },
    // WhatsApp Web sürümü: varsayılan, yüklenen sürüm yerelde saklanır. Bir güncelleme kütüphaneyi bozarsa
    // ayar.json › waWebSurum ile çalıştığı bilinen sürüme sabitlenir (BENIOKU.md › "WhatsApp güncellemesi bozarsa").
    ...(ayar.waWebSurum ? {
      webVersion: ayar.waWebSurum,
      webVersionCache: { type: 'remote', remotePath: 'https://raw.githubusercontent.com/wppconnect-team/wa-version/main/html/{version}.html' },
    } : {
      webVersionCache: { type: 'local', path: path.join(ayar.veriDizini, 'waweb') },
    }),
  });
  let client = null;

  // Nabız: durum bildirir; yanıtta komut (calis/dur) + dinlenecek gruplar gelir.
  // Nabız sürerken yeni bir istek gelirse (ör. QR olayı) atlanmaz: süren bitince bir kez daha gönderilir.
  let nabizSuruyor = false;
  let nabizTekrar = false;
  async function nabiz() {
    if (nabizSuruyor) { nabizTekrar = true; return; }
    nabizSuruyor = true;
    try {
      do { nabizTekrar = false; await nabizBir(); } while (nabizTekrar);
    } finally {
      nabizSuruyor = false;
    }
  }
  // Köprü programı için durum dosyası (yalnız durum; mesaj/grup adı YOK).
  function durumYaz() {
    if (!durumDosyasi) return;
    const veri = { zaman: new Date().toISOString(), surum: SURUM, istemci: durum.istemci, numara: durum.numara,
      hazir: durum.hazir, komut: durum.komut, dinlenen: durum.aktif.size, kuyruk: kuyruk.uzunluk, qr: durum.istemci === 'QR_BEKLIYOR' };
    try { fs.writeFileSync(durumDosyasi + '.tmp', JSON.stringify(veri), 'utf8'); fs.renameSync(durumDosyasi + '.tmp', durumDosyasi); } catch (e) { /* */ }
  }
  async function nabizBir() {
    durumYaz();
    const r = await site.istek({
      islem: 'nabiz', durum: durum.istemci, qr: durum.istemci === 'QR_BEKLIYOR' ? durum.qr : '',
      numara: durum.numara, surum: SURUM, kutuphane: kutuphaneSurumu(), waweb: durum.waweb,
    });
    if (r.kod !== 200 || !r.yanit) { log('Nabız başarısız', { kod: r.kod, hata: (r.yanit && r.yanit.hata) || r.hata }); return; }
    const eskiKomut = durum.komut;
    durum.komut = r.yanit.komut === 'calis' ? 'calis' : 'dur';
    aktifGuncelle(r.yanit.gruplar);
    durum.aralikSn = Math.max(30, Math.min(600, Number(r.yanit.aralik_sn) || 60));
    durum.telafiSaat = Math.max(1, Math.min(72, Number(r.yanit.telafi_saat) || 24));
    if ((r.yanit.resim === true) !== durum.resim) log('Resim okuma: ' + (r.yanit.resim === true ? 'açık' : 'kapalı'));
    durum.resim = r.yanit.resim === true;
    if (eskiKomut !== durum.komut) {
      log('Komut değişti: ' + durum.komut);
      if (durum.komut === 'calis') durum.telafiYapildi = false;
    }
    if (durum.komut === 'calis' && durum.hazir && !durum.telafiYapildi) telafi().catch((e) => log('Telafi hatası', { hata: e.message }));
  }

  async function gruplariBildir() {
    if (!client || !durum.hazir) return;
    try {
      let sohbetler;
      try {
        sohbetler = await client.getChats();
      } catch (e) {
        // WhatsApp Web güncellemesi getChats()'i bozabilir (2026: "r" hatası). Yedek: grupları sayfadaki sohbet deposundan oku.
        log('getChats başarısız, yedek okuma deneniyor', { hata: e.message });
        sohbetler = await sayfadanGruplar(client);
      }
      const liste = grupListesi(sohbetler);
      durum.grupAdlari = new Map(liste.map((g) => [g.jid, g.ad]));
      const r = await site.istek({ islem: 'gruplar', gruplar: liste });
      if (r.kod === 200 && r.yanit && Array.isArray(r.yanit.gruplar)) aktifGuncelle(r.yanit.gruplar);
      log('Gruplar bildirildi', { grup: liste.length, dinlenen: durum.aktif.size });
    } catch (e) {
      log('Grup listesi alınamadı', { hata: e.message });
    }
  }

  // Kapalıyken ya da program kapalıyken gelen mesajlar: son N saat yeniden gönderilir (site aynı mesajı ikinci kez işlemez).
  // Dinlenen grup listesini günceller. Panelde YENİ işaretlenen grup için o grubun son telafiSaat saati taranır:
  // işaretleme dinleyiciye en geç bir nabız (≈60 sn) sonra ulaşır, bu arada atılan mesaj böylece kaybolmaz.
  function aktifGuncelle(liste) {
    const onceki = durum.aktif;
    durum.aktif = new Set(Array.isArray(liste) ? liste : []);
    const yeniler = [...durum.aktif].filter((j) => !onceki.has(j));
    const cikan = [...onceki].filter((j) => !durum.aktif.has(j)).length;
    if (yeniler.length || cikan) log('Dinlenen gruplar değişti', { dinlenen: durum.aktif.size, eklenen: yeniler.length, cikan });
    // Tam telafi henüz yapılmadıysa (açılış / başlat) o zaten tüm grupları tarayacak.
    if (yeniler.length && durum.telafiYapildi && durum.hazir && durum.komut === 'calis') {
      telafi(yeniler).catch((e) => log('Telafi hatası', { hata: e.message }));
    }
  }

  // jidler verilirse yalnız o gruplar taranır (yeni işaretlenen grup); verilmezse tüm dinlenen gruplar (tam telafi).
  async function telafi(jidler) {
    if (!client || !durum.hazir || durum.komut !== 'calis') return;
    if (!jidler) durum.telafiYapildi = true;
    const sinir = Math.floor(Date.now() / 1000) - durum.telafiSaat * 3600;
    let eklenen = 0;
    for (const jid of (jidler || [...durum.aktif])) {
      try {
        const sohbet = await client.getChatById(jid);
        const mesajlar = await sohbet.fetchMessages({ limit: ayar.telafiLimit });
        for (const m of mesajlar) {
          if (!(m.timestamp >= sinir)) continue;
          const yuk = mesajYuku(m, durum.aktif, durum.grupAdlari);
          if (yuk && kuyruk.ekle({ islem: 'mesaj', mesaj: yuk })) eklenen++;
          if (resimKuyrukla(m)) eklenen++;
        }
      } catch (e) {
        log('Telafi: grup okunamadı', { grup: jid, hata: e.message });
      }
    }
    log('Telafi tamam', { eklenen, saat: durum.telafiSaat, ...(jidler ? { grup: jidler.length } : {}) });
  }

  function mesajGeldi(msg) {
    if (!durum.hazir || durum.komut !== 'calis') return;
    const yuk = mesajYuku(msg, durum.aktif, durum.grupAdlari);
    // Günlüğe yalnız grup adı yazılır (mesaj metni ve gönderen YAZILMAZ).
    if (yuk && kuyruk.ekle({ islem: 'mesaj', mesaj: yuk })) log('Mesaj alındı', { grup: yuk.grup_adi || yuk.grup_jid });
    const rg = resimKuyrukla(msg);
    if (rg) log('Resim alındı', { grup: rg });
  }

  // 1.2.0: resim yalnız site açtıysa kuyruğa girer; kuyruğa kimlik yazılır, resim baytı YAZILMAZ. Döner: grup adı ya da ''.
  function resimKuyrukla(msg) {
    if (!durum.resim) return '';
    const yuk = resimYuku(msg, durum.aktif, durum.grupAdlari);
    return yuk && kuyruk.ekle({ islem: 'resim', mesaj: yuk }) ? (yuk.grup_adi || yuk.grup_jid) : '';
  }

  // Gönderim anında resmi okur (yalnız okuma; WhatsApp'a bir şey gitmez). Okunamazsa öğe atlanır (sıra tıkanmaz);
  // bağlantı yokken atlanan resim yeniden bağlanınca telafi taramasıyla tekrar kuyruğa girer.
  async function resimHazirla(oge) {
    if (!durum.resim) return { atla: 'kapali' };
    if (!client || !durum.hazir) return { atla: 'istemci_hazir_degil' };
    let msg = null;
    try { msg = await client.getMessageById(oge.mesaj.id); } catch (e) { msg = null; }
    if (!msg || !resimYuku(msg, durum.aktif, durum.grupAdlari)) return { atla: 'bulunamadi' };
    let medya = null;
    try { medya = await msg.downloadMedia(); } catch (e) { return { atla: 'indirilemedi' }; }
    const v = resimVerisi(medya);
    if (v.atla) return v;
    return { oge: { islem: 'resim', mesaj: { ...oge.mesaj, veri: v.veri, tur: v.tur } } };
  }

  // İşçinin kullandığı site: resim öğesi gönderilmeden hemen önce okunur.
  const isciSite = {
    istek: async (oge) => {
      if (!oge || oge.islem !== 'resim') return site.istek(oge);
      const h = await resimHazirla(oge);
      if (h.atla) {
        log('Resim atlandı', { neden: h.atla, grup: (oge.mesaj && (oge.mesaj.grup_adi || oge.mesaj.grup_jid)) || '' });
        return { kod: 200, yanit: { ok: true, durum: 'resim_atlandi' } };
      }
      return site.istek(h.oge);
    },
  };

  // ── Hazır bekçisi ──
  // whatsapp-web.js bazen oturumu geri yükler ("authenticated") ama "ready" hiç gelmez (2026-12, 1.34.8'de
  // canlıda görüldü; kütüphanede açık hata). Bekçi süre dolunca tarayıcıyı kapatıp istemciyi yeniden kurar.
  // Art arda dolarsa bekleme uzar (yenidenBaslat geri çekilmesi). "ready" gelince sayaç sıfırlanır.
  let hazirBekcisi = null;
  let hazirYokArdisik = 0;
  function bekciDurdur() { if (hazirBekcisi) { clearTimeout(hazirBekcisi); hazirBekcisi = null; } }
  function bekciKur(izlenen) {
    bekciDurdur();
    hazirBekcisi = setTimeout(() => {
      hazirBekcisi = null;
      if (izlenen !== client || durum.hazir) return;   // bu arada yeni istemci kuruldu ya da hazır oldu
      hazirYokArdisik++;
      let adres = '';
      try { adres = izlenen.pupPage && typeof izlenen.pupPage.url === 'function' ? String(izlenen.pupPage.url()) : ''; } catch (e) { adres = ''; }
      log('Hazır gelmedi, istemci yeniden başlatılıyor', { bekleyenSn: Math.round(sureler.hazirBekleMs / 1000), ardisik: hazirYokArdisik, sayfa: adres.slice(0, 120) });
      hataBildir('WhatsApp oturumu doğrulandı ama ' + Math.round(sureler.hazirBekleMs / 1000) + ' sn içinde yüklenmedi; dinleyici yeniden başlatılıyor (' + hazirYokArdisik + '. kez).', true);
      durum.istemci = 'BASLIYOR';
      nabiz();
      yenidenBaslat(hazirYokArdisik);
    }, sureler.hazirBekleMs);
  }

  function istemciKur() {
    bekciDurdur();
    client = new Client(istemciAyari());
    const bu = client;
    client.on('qr', (qr) => {
      bekciDurdur();
      durum.istemci = 'QR_BEKLIYOR'; durum.qr = String(qr || ''); durum.hazir = false;
      log('QR bekleniyor: sitede WhatsApp Beyan › Dinleyici sekmesinde görünür.');
      nabiz();
    });
    client.on('authenticated', () => {
      durum.istemci = 'DOGRULANDI'; durum.qr = ''; log('Doğrulandı'); nabiz();
      if (!durum.hazir) bekciKur(bu);
    });
    client.on('loading_screen', (yuzde, metin) => { log('Yükleniyor', { yuzde, metin: String(metin || '').slice(0, 60) }); });
    client.on('auth_failure', (m) => { bekciDurdur(); durum.istemci = 'HATA'; log('Doğrulama başarısız', { m: String(m) }); hataBildir('Doğrulama başarısız: ' + m); nabiz(); });
    client.on('ready', async () => {
      bekciDurdur(); hazirYokArdisik = 0;
      durum.istemci = 'HAZIR'; durum.qr = ''; durum.hazir = true;
      try { durum.numara = (client.info && client.info.wid && client.info.wid.user) || ''; } catch (e) { durum.numara = ''; }
      try { durum.waweb = String(await client.getWWebVersion()); } catch (e) { durum.waweb = ''; }
      log('Hazır', { waweb: durum.waweb });
      await nabiz();
      await gruplariBildir();
      if (durum.komut === 'calis' && !durum.telafiYapildi) telafi().catch((e) => log('Telafi hatası', { hata: e.message }));
    });
    client.on('disconnected', (neden) => {
      bekciDurdur();
      durum.istemci = 'KOPUK'; durum.hazir = false;
      durum.telafiYapildi = false;   // yeniden bağlanınca kopukken gelen mesajlar telafi edilsin
      log('Bağlantı koptu', { neden: String(neden) });
      hataBildir('WhatsApp bağlantısı koptu: ' + neden);
      nabiz();
      yenidenBaslat();
    });
    client.on('message_create', mesajGeldi);
    client.on('message_edit', (msg, yeniMetin) => {
      if (!durum.hazir || durum.komut !== 'calis') return;
      const yuk = mesajYuku(msg, durum.aktif, durum.grupAdlari, typeof yeniMetin === 'string' ? yeniMetin : undefined);
      if (yuk) kuyruk.ekle({ islem: 'duzenleme', mesaj: yuk });
    });
    client.on('message_revoke_everyone', (sonra, once) => {
      const kaynak = once || sonra;
      const grup = grupKimligi(kaynak) || grupKimligi(sonra);
      if (!grup || !durum.aktif.has(grup)) return;
      const id = mesajKimligi(kaynak);
      if (id) kuyruk.ekle({ islem: 'silme', id });
    });
    return client.initialize();
  }

  let yenidenBasliyor = false;
  // ilkDeneme: bekleme bu denemeden başlar (bekçi art arda dolunca daha uzun bekler).
  async function yenidenBaslat(ilkDeneme = 1) {
    if (yenidenBasliyor) return;
    yenidenBasliyor = true;
    bekciDurdur();
    try {
      try { await client.destroy(); } catch (e) { /* zaten kapalı */ }
      for (let deneme = Math.max(1, ilkDeneme); ; deneme++) {
        await bekle(Math.min(300000, sureler.yenidenTabanMs * deneme));
        try { await istemciKur(); log('İstemci yeniden başlatıldı'); break; } catch (e) { log('Yeniden başlatma başarısız', { deneme, hata: e.message }); }
      }
    } finally {
      yenidenBasliyor = false;
    }
  }

  let sonHataBildirimi = 0;
  // zorla: bekçi bildirimi (kendisi zaten en az hazirBekleSn arayla gelir) dakika sınırına takılmaz.
  function hataBildir(mesaj, zorla = false) {
    if (!zorla && Date.now() - sonHataBildirimi < 60000) return;   // dakikada en çok bir
    sonHataBildirimi = Date.now();
    site.istek({ islem: 'hata', mesaj: String(mesaj).slice(0, 500) }).catch(() => {});
  }

  // Kuyruk işçisi (tek sıra): site erişilemezse geri çekilerek bekler, mesaj kaybolmaz.
  (async function isci() {
    const bilgi = { hataSayisi: 0 };
    for (;;) {
      try {
        const t = await birTur(kuyruk, isciSite, bilgi, log);
        if (t.durum === 'tamam' && t.yanit && t.yanit.durum === 'durduruldu') durum.komut = 'dur';
        if (t.bekleMs) await bekle(t.bekleMs);
      } catch (e) {
        log('Kuyruk işçisi hatası', { hata: e.message });
        await bekle(5000);
      }
    }
  })();

  // Nabız + grup listesi döngüleri
  (async function nabizDongusu() {
    for (;;) { await nabiz().catch((e) => log('Nabız hatası', { hata: e.message })); await bekle(durum.aralikSn * 1000); }
  })();
  setInterval(() => { gruplariBildir(); }, 30 * 60 * 1000);

  // Düzgün kapanış: tarayıcı (Chrome) kapatılır, PID/durum dosyaları silinir. Windows'ta Köprü SIGTERM gönderemez;
  // onun yerine WA_DINLEYICI_DUR bayrağını oluşturur (2 sn'de bir bakılır).
  let kapaniyor = false;
  async function kapan(neden) {
    if (kapaniyor) return;
    kapaniyor = true;
    bekciDurdur();
    log('Kapanıyor (' + neden + ')');
    try { await client.destroy(); } catch (e) { /* zaten kapalı */ }
    for (const d of [pidDosyasi, durumDosyasi, durDosyasi]) { if (d) { try { fs.unlinkSync(d); } catch (e) { /* */ } } }
    cikis(0);
  }
  if (durDosyasi) {
    const bakici = setInterval(() => { if (fs.existsSync(durDosyasi)) { clearInterval(bakici); kapan('durdurma isteği'); } }, deps.durBakMs || 2000);
  }
  if (!deps.ortam) {
    process.on('unhandledRejection', (e) => { log('Yakalanmamış hata', { hata: String((e && e.message) || e) }); hataBildir(String((e && e.message) || e)); });
    for (const sinyal of ['SIGINT', 'SIGTERM']) process.on(sinyal, () => { kapan(sinyal); });
  }

  log('Dinleyici ' + SURUM + ' başlıyor', { site: ayar.site, kuyruk: kuyruk.uzunluk });
  durumYaz();
  try { await istemciKur(); } catch (e) {
    durum.istemci = 'HATA';
    log('İstemci başlatılamadı', { hata: e.message });
    hataBildir('İstemci başlatılamadı: ' + e.message);
    yenidenBaslat();
  }
}

if (require.main === module) {
  main().catch((e) => { console.error(new Date().toISOString() + ' Başlatılamadı: ' + e.message); process.exit(1); });
}

module.exports = { ayarOku, main, sayfadanGruplar, SURUM, log };
