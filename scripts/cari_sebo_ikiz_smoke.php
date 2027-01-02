<?php
// =========================================================
// scripts/cari_sebo_ikiz_smoke.php — Cari Kayıt Kartları SEBO ikizi smoke testi (v781)
//   php scripts/cari_sebo_ikiz_smoke.php     → 0 = hepsi geçti
// Kapsam:
//   1. Şema yokken fail-soft (sayfa 200, SEBO ek kutuları gizli)
//   2. cari_sebo_ek_migrate (2 tablo + 3 SEBO tipi tohumu, idempotent)
//   3. Eski kart değiştirilmeden kaydedilince hiçbir alan, bakiye, ekstre, e-dönüşüm ve risk limiti değişmez
//   4. REF/ID + Bahçe/Sera + Özel Gruplar + checkbox anlamları + Vergi Tipi çift liste + e-Dönüşüm fark uyarısı
//   5. Sekme açılma kuralları (Müşteri / Üretici / Diğer + 8 tip + dolu sekme kuralı)
//   6. Liste 28 sütun sırası, x boş, "Ref" etiketi, Sorgula düğmeleri kapalı (entegratör yokken)
//   7. Enter tuşu formu göndermez + Ctrl+S kaydeder (Node VM testi)
// =========================================================
declare(strict_types=1);

require_once __DIR__ . '/_cari_test_lib.php';
require_once $ROOT . '/config/cari_kart_liste.php';
require_once $ROOT . '/config/cari_kart_pencere.php';
require_once $ROOT . '/config/erp_mutabakat_core.php';

$pdo = $PDO_TEST;
cari_t_sema_kur($pdo);
cari_ek_migrate($pdo);
$GLOBALS['_logo_ddl_calistir'] = static function (PDO $p, string $ad, string $ddl): void {
    [$c, $ix] = siparis_ddl_sqlite($ddl);
    $p->exec($c);
    foreach ($ix as $x) $p->exec($x);
};
logo_aktarim_migrate($pdo);
erp_mutabakat_migrate($pdo);

// Örnek eski kart (hareketli, e-dönüşümlü, risk limitli, SEBO ek tablosu YOKKEN; tamamen yapay test verisi)
$vkn1 = cari_t_vkn('123456789');
$k1 = cari_kart_kaydet($pdo, [
    'kod' => 'M000030', 'unvan' => 'ÖRNEK MÜŞTERİ TARIM LTD.ŞTİ.', 'tip' => 'musteri',
    'vergi_no' => $vkn1, 'telefon' => '1000', 'para_birimi' => 'TRY', 'aktif' => '1',
], 1);
$id1 = (int)$k1['id'];
cari_hareket_ekle($pdo, ['tur' => 'borc_dekont', 'cari_id' => $id1, 'tarih' => date('Y-m-d'), 'tutar' => '12500,50', 'para_birimi' => 'TRY', 'aciklama' => 'TEST BORÇ'], 1);
cari_hareket_ekle($pdo, ['tur' => 'tahsilat', 'cari_id' => $id1, 'tarih' => date('Y-m-d'), 'tutar' => '2500,50', 'para_birimi' => 'TRY', 'aciklama' => 'TEST TAHSİLAT'], 1);
$pdo->prepare("INSERT INTO cari_edonusum (cari_id, efatura, efatura_senaryo, efatura_pk, eirsaliye, eirsaliye_pk, kaynak) VALUES (?, 1, 'TICARIFATURA', 'urn:mail:logo@ornek.test', 1, 'urn:mail:irs@ornek.test', 'logo')")->execute([$id1]);
cari_risk_limit_kaydet($pdo, ['cari_id' => $id1, 'risk_limiti' => 50000, 'uyari_yuzde' => 85, 'blokaj_aktif' => 1, 'para_birimi' => 'TRY'], 1);

echo "=== 1. SEBO ek tabloları yokken fail-soft ===\n";
ok('migrasyon öncesi cari_sebo_ek_hazir() = false', !cari_sebo_ek_hazir($pdo));
$r0 = cari_t_istek(['dosya' => 'cari_kartlari.php', 'get' => ['id' => $id1]]);
ok('migrasyon öncesi cari_kartlari.php hatasız (200) açılır', $r0['kod'] === 200 && str_contains($r0['govde'], 'id="ckListe"') && str_contains($r0['govde'], 'SEBO ek alan tabloları henüz kurulmamış'));
ok('migrasyon öncesi yeni SEBO ek kutuları gizli (hidden)', str_contains($r0['govde'], 'name="kisa_kod"') && str_contains($r0['govde'], 'hidden'));

echo "\n=== 2. cari_sebo_ek_migrate (idempotent + 3 yeni SEBO tipi) ===\n";
$m1 = cari_sebo_ek_migrate($pdo);
ok('cari_sebo_ek_migrate: 2 tablo oluşturuldu + 3 SEBO tipi tohumlandı', cari_sebo_ek_hazir($pdo) && cari_sebo_ek_tam_hazir($pdo), json_encode($m1));
$tipler = cari_tipler($pdo, true);
ok('3 yeni SEBO tipi (uye, banka, yardimci_hesap) eklendi; mevcut 8 tip korundu',
    isset($tipler['uye'], $tipler['banka'], $tipler['yardimci_hesap'], $tipler['musteri'], $tipler['ikisi'], $tipler['nakliyeci'], $tipler['gumrukcu']));
$m2 = cari_sebo_ek_migrate($pdo);
ok('2. çağrı idempotent (hata yok, hepsi var)', !array_filter($m2, static fn(array $x): bool => $x['durum'] !== 'var'), json_encode($m2));

echo "\n=== 3. Eski kart değiştirilmeden kaydedilince HİÇBİR alan, bakiye ve ekstre değişmez ===\n";
$onceKart = cari_kart_oku($pdo, $id1);
$onceBak  = cari_bakiye($pdo, $id1);
$onceEks  = cari_ekstre($pdo, $id1, ['pb' => 'TRY']);
$onceEdon = cari_edonusum_oku($pdo, $id1);
$onceLim  = cari_kredi_limiti_oku($pdo, $id1);
$onceAud  = (int)$pdo->query("SELECT COUNT(*) FROM audit_log WHERE module='cari' AND record_id=$id1")->fetchColumn();

$postAyni = [
    'csrf' => 'test-csrf-belirteci', 'islem' => 'kart_kaydet', 'id' => (string)$id1, 'pasif_form' => '1', 'sebo_ek_form' => '1', 'sebo_ek_yeni' => '0', 'bahce_gonder' => '1',
    'kod' => $onceKart['kod'], 'unvan' => $onceKart['unvan'], 'tip' => $onceKart['tip'], 'grup_id' => '',
    'vergi_dairesi' => '', 'vtck_no' => $vkn1, 'adres' => '', 'il' => '', 'ulke' => '',
    'telefon' => '1000', 'eposta' => '', 'para_birimi' => 'TRY', 'vade_gun' => '', 'notlar' => '',
    'yetkili' => '', 'iban' => '',
    // Tüm yeni SEBO ek alanları boş
    'kisa_kod' => '', 'muh_kodu' => '', 'muh_adi' => '', 'adi_soyadi' => '', 'fatura_tipi' => '', 'irsaliye_tipi' => '',
    'ozel_kod1' => '', 'ozel_kod2' => '', 'adres2' => '', 'ilce' => '', 'belde' => '', 'tel1' => '', 'tel2' => '',
    'whatsapp_tel' => '', 'posta_kodu' => '', 'odeme_sekli' => '', 'stok_artikel' => '', 'satis_fiyati' => '',
    'aciklama' => '', 'efatura_etiket' => '', 'efatura_onek' => '', 'eirsaliye_etiket' => '', 'eirsaliye_onek' => '',
    'faks' => '', 'ilgili' => '', 'kefili' => '', 'gln' => '', 'iskonto_orani' => '', 'kesinti_orani' => '',
    'kar_orani' => '', 'sebo_risk_limiti' => '', 'vergi_tipi' => '', 'hks_stok_yasi' => '', 'tedarikci_kodu' => '',
    'plasiyer_adi' => '', 'e_profil' => '', 'e_belge_tipi' => '', 'kamu_harcama_vkn' => '', 'komisyon_orani' => '',
    'fis_komisyon_orani' => '', 'diger_kesinti1' => '', 'diger_kesinti2' => '', 'satis_tipi' => '', 'belge_sekli' => '',
    'hissedar_cari_id' => '', 'hisse_pay' => '', 'hisse_payda' => '', 'uyari' => '', 'ozel_grup1' => '', 'ozel_grup2' => '',
    'ihr_vat_id' => '', 'ihr_sehir' => '', 'ihr_ilce' => '', 'ihr_para_birimi' => '',
];
$rp = cari_t_istek(['dosya' => 'cari_kaydet.php', 'yontem' => 'POST', 'post' => $postAyni, 'server' => ['HTTP_X_REQUESTED_WITH' => 'fetch']]);
$rj = json_decode($rp['govde'], true);
$sonraKart = cari_kart_oku($pdo, $id1);
$sonraEk   = cari_sebo_ek_oku($pdo, $id1);
$sonraBak  = cari_bakiye($pdo, $id1);
$sonraEks  = cari_ekstre($pdo, $id1, ['pb' => 'TRY']);
$sonraEdon = cari_edonusum_oku($pdo, $id1);
$sonraLim  = cari_kredi_limiti_oku($pdo, $id1);
$sonraAud  = (int)$pdo->query("SELECT COUNT(*) FROM audit_log WHERE module='cari' AND record_id=$id1")->fetchColumn();

ok('eski kart değişmeden kayıt başarılı (ok=true)', $rp['kod'] === 200 && !empty($rj['ok']), $rp['govde']);
ok('eski kartta cari_kartlar alanları + updated_at + audit birebir aynı kaldı', $onceKart === $sonraKart && $onceAud === $sonraAud, json_encode([$onceKart, $sonraKart]));
ok('eski kartta cari_kart_sebo_ek satırı uydurulmadı (boş kaldı, 0 yazılmadı)', $sonraEk === []);
ok('eski kartın bakiyesi (10.000,00 ₺ B) ve ekstresi birebir aynı kaldı', $onceBak === $sonraBak && $onceEks === $sonraEks);
ok('cari_edonusum ve cari_kredi_limitleri birebir korundu', $onceEdon === $sonraEdon && $onceLim === $sonraLim);

echo "\n=== 4. SEBO ek alanları, REF/ID, Bahçe/Sera, checkbox ve Vergi Tipi ===\n";
$k2 = cari_kart_kaydet($pdo, ['kod' => 'U000012', 'unvan' => 'ÖRNEK ÜRETİCİ TEST', 'tip' => 'mustahsil', 'para_birimi' => 'TRY', 'aktif' => '1'], 1);
$id2 = (int)$k2['id'];
$ekS = cari_sebo_ek_kaydet($pdo, $id1, [
    'sebo_ek_form' => '1', 'sebo_ek_yeni' => '0', 'bahce_gonder' => '1',
    'kisa_kod' => '136', 'ozel_kod1' => 'SATIŞ CARİ', 'ozel_kod2' => 'YURT İÇİ SATIŞ',
    'fatura_tipi' => '1', 'irsaliye_tipi' => '1', 'vergi_tipi' => '1', 'odeme_sekli' => '1',
    'rusum_kesintisi_yok' => '1', 'sebo_risk_limiti' => '25000,00',
    'efatura_etiket' => 'urn:mail:sebo@ornek.test', 'e_profil' => 'TEMELFATURA',
    'sebo_il_id' => '7', 'ilce' => 'SERİK', 'sebo_ilce_id' => '487', 'belde' => 'KADRİYE', 'sebo_belde_id' => '901',
    'sube_adi' => 'MERKEZ', 'sebo_sube_ref' => '1',
    'hissedar_cari_id' => (string)$id2, 'hisse_pay' => '50', 'hisse_payda' => '100',
    'bs_adi' => ['BAHÇE 1'], 'bs_aciklama' => ['NAR'], 'bs_adet' => ['4000'], 'bs_kilo' => ['150000,00'], 'bs_fiyat' => ['25,00'], 'bs_tutar' => ['3750000,00'], 'bs_tarih' => ['2026-09-15'], 'bs_sebo_ref' => ['3'],
], 1);
ok('SEBO ek alanları + REF/ID + Bahçe/Sera kaydedildi', !empty($ekS['ok']), json_encode($ekS));
$ekOku = cari_sebo_ek_oku($pdo, $id1);
$bsOku = cari_bahce_sera_oku($pdo, $id1);
ok('REF/ID değerleri ve hissedar_cari_id doğru saklandı',
    (int)$ekOku['kisa_kod'] === 136 && (int)$ekOku['sebo_il_id'] === 7 && (int)$ekOku['sebo_ilce_id'] === 487
    && (int)$ekOku['sebo_belde_id'] === 901 && (int)$ekOku['sebo_sube_ref'] === 1
    && (int)$ekOku['hissedar_cari_id'] === $id2 && (int)$ekOku['rusum_kesintisi_yok'] === 1 && count($bsOku) === 1);
ok('SEBO risk limiti (25.000) yazıldı ama cari_kredi_limitleri (50.000 / blokaj 1) DEĞİŞMEDİ',
    (float)$ekOku['sebo_risk_limiti'] === 25000.0 && (float)cari_kredi_limiti_oku($pdo, $id1)['risk_limiti'] === 50000.0 && (int)cari_kredi_limiti_oku($pdo, $id1)['blokaj_aktif'] === 1);
$fark = cari_sebo_edonusum_farklari(cari_edonusum_oku($pdo, $id1), $ekOku);
ok('cari_edonusum ezilmedi ve fark uyarısı 3 farkı (Fatura Tipi, Etiket, e-Profil) yakaladı',
    count($fark) === 3 && cari_edonusum_oku($pdo, $id1)['efatura_pk'] === 'urn:mail:logo@ornek.test', json_encode($fark));

echo "\n=== 5. Sekme açılma kuralları ===\n";
ok('musteri (boş): Müşteri açık, Üretici kapalı', cari_sebo_sekme_durumu('musteri', []) === ['musteri' => true, 'uretici' => false]);
ok('musteri (bahçe/hissedar dolu): İKİSİ DE AÇIK (bilgi gizlenmez)', cari_sebo_sekme_durumu('musteri', $ekOku, $bsOku) === ['musteri' => true, 'uretici' => true]);
ok('mustahsil (boş): Üretici açık, Müşteri kapalı', cari_sebo_sekme_durumu('mustahsil', []) === ['musteri' => false, 'uretici' => true]);
ok('mustahsil (rüsum/risk dolu): İKİSİ DE AÇIK', cari_sebo_sekme_durumu('mustahsil', ['rusum_kesintisi_yok' => 1]) === ['musteri' => true, 'uretici' => true]);
$hepAcik = ['diger', 'tedarikci', 'uye', 'banka', 'personel', 'yardimci_hesap', 'ikisi', 'nakliyeci', 'gumrukcu'];
ok('kalan 9 tipin tamamında Müşteri ve Üretici sekmeleri İKİSİ DE AÇIK',
    !array_filter($hepAcik, static fn(string $t): bool => cari_sebo_sekme_durumu($t, []) !== ['musteri' => true, 'uretici' => true]));

echo "\n=== 6. Liste 28 sütun sırası, Kodu sıralaması, readonly Kodu/Muh.Kodu, SEBO kod önerisi, İl/İlçe/Belde ===\n";
$kol = array_keys(ckl_kolonlar());
$beklenenKol = ['kod','unvan','tip','ftr_tipi','grup','ozel_kod1','ozel_kod2','gsm','tel1','tel2','whatsapp','faks','vtck','il','ilce','ref','sinif','sube','p','kisa_kod','doviz','eposta','m','x','islem','kullanici','zaman','bakiye'];
ok('28 sütun birebir SEBO sırası + sonda Bakiye', $kol === $beklenenKol, json_encode($kol));
$L = ckl_satirlar($pdo, ['pasif' => true]);
ok('ilk açılış sırası SEBO gibi Kodu artan (M000030 → U000012)',
    $L['satirlar'][0]['hucre']['kod'] === 'M000030' && $L['satirlar'][1]['hucre']['kod'] === 'U000012',
    json_encode(array_map(static fn(array $x): string => $x['hucre']['kod'], $L['satirlar'])));
ok('x sütunu boş, P=0, Kodu=M000030, Ö.Kodu2=YURT İÇİ SATIŞ, Bakiye dolu',
    $L['satirlar'][0]['hucre']['x'] === '' && $L['satirlar'][0]['hucre']['p'] === '0'
    && $L['satirlar'][0]['hucre']['ozel_kod2'] === 'YURT İÇİ SATIŞ' && str_contains($L['satirlar'][0]['hucre']['bakiye'], '10.000,00'));
$r1 = cari_t_istek(['dosya' => 'cari_kartlari.php', 'get' => ['id' => $id1]]);
ok('E-Fatura Sorgula, E-İrsaliye Sorgula ve GLN Sor entegratör yokken disabled; "SEBO Ref" etiketi YOK',
    str_contains($r1['govde'], 'title="Entegratör bağlı değil"') && str_contains($r1['govde'], 'title="Servis bağlı değil"')
    && !str_contains($r1['govde'], 'SEBO Ref'));
ok('Vergi Tipi: Müşteri sekmesinde GERÇEK, Üretici sekmesinde ÇİFTÇİ var',
    str_contains($r1['govde'], '>GERÇEK<') && str_contains($r1['govde'], '>ÇİFTÇİ<'));
ok('Kodu ve Muh.Kodu gri + readonly; alt durum çubuğu sabit .ck-detay-alt içinde',
    str_contains($r1['govde'], 'id="ckKod" class="ck-girdi ck-kod-kutu ck-salt-girdi"') && str_contains($r1['govde'], 'id="ckMuhKod" class="ck-girdi ck-muh-kod ck-salt-girdi"')
    && str_contains($r1['govde'], 'class="ck-detay-alt"') && str_contains($r1['govde'], 'class="ck-durum-cubuk"'));
ok('İl/İlçe/Belde kademeli <select> ve mevcut metin (SERİK / KADRİYE) korunur',
    str_contains($r1['govde'], '<select name="il" id="ckIl"') && str_contains($r1['govde'], '<option value="SERİK" selected>SERİK</option>')
    && str_contains($r1['govde'], '<option value="KADRİYE" selected>KADRİYE</option>'));
$rYeni = cari_t_istek(['dosya' => 'cari_kartlari.php', 'get' => ['yeni' => '1']]);
ok('yeni kartta SEBO ön ekli kod önerisi (M000031, Ü000001, D000001) gelir',
    cari_sebo_kod_oner($pdo, 'musteri') === 'M000031' && cari_sebo_kod_oner($pdo, 'mustahsil') === 'Ü000001'
    && cari_sebo_kod_oner($pdo, 'diger') === 'D000001' && str_contains($rYeni['govde'], 'value="M000031"'));

echo "\n=== 7. Enter tuşu formu göndermez, sonraki kutuya geçer; Ctrl+S kaydeder (Node VM) ===\n";
$jsKod = <<<'JS'
const fs = require('fs');
const vm = require('vm');
const kod = fs.readFileSync(process.argv[2], 'utf8');
let focused = '', fetchCalls = 0, reqSubmits = 0;
function mk(tag, attrs = {}) {
  const ls = {};
  const el = {
    tagName: tag.toUpperCase(), attrs, value: attrs.value || '', name: attrs.name || '', id: attrs.id || '',
    type: attrs.type || (tag === 'input' ? 'text' : ''), hidden: false, disabled: false, readOnly: false,
    textContent: '', innerHTML: '', children: [], classList: { add(){}, remove(){}, toggle(){}, contains(){return false;} },
    getAttribute(k){ return this.attrs[k] ?? null; }, setAttribute(k,v){ this.attrs[k] = String(v); }, hasAttribute(k){ return k in this.attrs; },
    addEventListener(ev, fn){ (ls[ev] = ls[ev] || []).push(fn); },
    dispatch(ev, target, extra = {}) { const e = { type: ev, target: target || this, defaultPrevented: false, preventDefault(){ this.defaultPrevented = true; }, ...extra }; (ls[ev]||[]).forEach(f=>f(e)); return e; },
    focus(){ focused = this.id || this.name; }, select(){}, requestSubmit(){ reqSubmits++; },
    getClientRects(){ return [1]; },
    matches(s){ return (this.tagName === 'INPUT' && this.type !== 'hidden' && this.type !== 'submit' && this.type !== 'button' && this.type !== 'checkbox' && this.type !== 'radio') || this.tagName === 'SELECT'; },
    closest(){ return null; },
    querySelectorAll(sel){
      const out = [];
      (function walk(n){ for (const c of n.children) {
        let m = false;
        if (sel === 'thead') m = c.tagName === 'THEAD';
        else if (sel.includes('input:not([type=hidden])')) m = (c.tagName === 'INPUT' && c.type !== 'hidden') || c.tagName === 'SELECT';
        if (m) out.push(c);
        walk(c);
      }})(this);
      return out;
    },
    querySelector(sel){ return this.querySelectorAll(sel)[0] || null; },
    append(c){ c.parentNode = this; this.children.push(c); return c; }
  };
  return el;
}
const page = mk('div', { id: 'ckPage', 'data-csrf': 'x', 'data-can-create': '1', 'data-can-edit': '1', 'data-can-delete': '1' });
const tablo = mk('table', { id: 'ckListe' }); tablo.append(mk('thead'));
const tbody = mk('tbody', { id: 'ckListeGovde' }); tablo.append(tbody);
const ortu = mk('div', { id: 'ckPencere' }); ortu.hidden = false;
const govde = mk('div', { id: 'ckPencereGovde' });
const detay = mk('div', { id: 'ckDetay', 'data-id': '1' });
const form = mk('form', { id: 'ckKartForm' });
const i1 = form.append(mk('input', { id: 'ckKod', name: 'kod', value: 'M000030' }));
const i2 = form.append(mk('input', { id: 'ckUnvan', name: 'unvan', value: 'TEST' }));
const tpl = mk('template', { id: 'ckIlkPencere' });
const byId = { ckPage: page, ckListe: tablo, ckListeGovde: tbody, ckPencere: ortu, ckPencereGovde: govde, ckDetay: detay, ckKartForm: form, ckIlkPencere: tpl, ckKod: i1, ckUnvan: i2 };
const ctx = vm.createContext({
  document: { getElementById: id => byId[id] || null, addEventListener(){}, querySelector: () => null },
  window: { innerWidth: 1366, confirm: () => true }, location: { href: 'http://x/cari_kartlari.php' },
  history: {}, URL, fetch: () => { fetchCalls++; return Promise.resolve({ json: () => Promise.resolve({ ok: true }) }); },
  FormData: function(){}, URLSearchParams, setTimeout: () => {}, alert: () => {},
});
vm.runInContext(kod, ctx);
const evEnter = form.dispatch('keydown', i1, { key: 'Enter' });
const evCtrlS = form.dispatch('keydown', i1, { key: 's', ctrlKey: true });
console.log(JSON.stringify({ enterDef: evEnter.defaultPrevented, focused, fetchCalls, ctrlSDef: evCtrlS.defaultPrevented, reqSubmits }));
JS;
$tmpJs = tempnam(sys_get_temp_dir(), 'ck_enter_') . '.js';
file_put_contents($tmpJs, $jsKod);
$jsOut = shell_exec('node ' . escapeshellarg($tmpJs) . ' ' . escapeshellarg(dirname(__DIR__) . '/assets/cari-kartlari.js'));
@unlink($tmpJs);
$jr = json_decode(trim((string)$jsOut), true);
ok('Enter tuşu formu göndermez (fetch=0) ve odağı sonraki kutuya (ckUnvan) taşır; Ctrl+S kaydeder',
    is_array($jr) && !empty($jr['enterDef']) && ($jr['focused'] ?? '') === 'ckUnvan' && ($jr['fetchCalls'] ?? -1) === 0 && !empty($jr['ctrlSDef']) && ($jr['reqSubmits'] ?? 0) === 1,
    (string)$jsOut);

echo "\n=== 8. 12 maddelik kayıt ve veri koruma testleri ===\n";
// Madde 1: Ü000001 Türkçe büyük harfli yeni üretici + mevcut Ü kodlu kart kaydı
$rUret = cari_t_istek([
    'dosya' => 'cari_kaydet.php', 'yontem' => 'POST',
    'server' => ['HTTP_X_REQUESTED_WITH' => 'fetch'],
    'post' => [
        'csrf' => 'test-csrf-belirteci', 'islem' => 'kart_kaydet', 'id' => '0', 'pasif_form' => '1', 'kod_oto' => '1',
        'kod' => 'Ü000001', 'unvan' => 'YENİ ÜRETİCİ TEST', 'tip' => 'mustahsil', 'para_birimi' => 'TRY',
    ],
]);
$jUret = json_decode($rUret['govde'], true);
ok('Madde 1: Ü000001 Türkçe büyük harfli yeni üretici kaydolur ve Ü korunur',
    $rUret['kod'] === 200 && !empty($jUret['ok']) && cari_kart_oku($pdo, (int)$jUret['id'])['kod'] === 'Ü000001',
    $rUret['govde']);

// Madde 5: Türkçe binlik nokta (1.250 → 1250, 150.000 → 150000) ve oranlarda 5.5 → 5.50
ok('Madde 5: cari_sebo_dec_coz binlik nokta (1.250=1250, 150.000=150000) ve oran (5.5=5.50)',
    cari_sebo_dec_coz('1.250', 2, 0.0, 999999999.0, true) === '1250.00'
    && cari_sebo_dec_coz('150.000', 2, 0.0, 999999999.0, true) === '150000.00'
    && cari_sebo_dec_coz('1.250.000', 4, 0.0, 999999999.0, true) === '1250000.0000'
    && cari_sebo_dec_coz('25,1234', 4, 0.0, 999999999.0, true) === '25.1234'
    && cari_sebo_dec_coz('5.5', 2, 0.0, 100.0, false) === '5.50');

// Madde 8: Bahçe/Sera hatalı sayı veya tarih sessizce boş yazılmaz, hata döner
$rHataBs = cari_t_istek([
    'dosya' => 'cari_kaydet.php', 'yontem' => 'POST',
    'server' => ['HTTP_X_REQUESTED_WITH' => 'fetch'],
    'post' => [
        'csrf' => 'test-csrf-belirteci', 'islem' => 'kart_kaydet', 'id' => (string)$id1, 'pasif_form' => '1', 'sebo_ek_form' => '1', 'bahce_gonder' => '1',
        'kod' => 'M000030', 'unvan' => 'ÖRNEK MÜŞTERİ TARIM LTD.ŞTİ.', 'tip' => 'musteri', 'para_birimi' => 'TRY',
        'bs_adi' => ['BAHÇE X'], 'bs_kilo' => ['abc'], 'bs_tarih' => ['2026-02-31'],
    ],
]);
$jHataBs = json_decode($rHataBs['govde'], true);
ok('Madde 8: Bahçe/Sera hatalı kilo/tarih 422 hata döner, kaydetmez',
    $rHataBs['kod'] === 422 && empty($jHataBs['ok']) && str_contains((string)($jHataBs['hata'] ?? ''), 'Bahçe/Sera'),
    $rHataBs['govde']);

// Madde 9: Eşzamanlı iki yeni kart aynı kodla (Ü000001) gelirse sunucu sıradakini (Ü000002) verir ve bildirir
$rCakis = cari_t_istek([
    'dosya' => 'cari_kaydet.php', 'yontem' => 'POST',
    'server' => ['HTTP_X_REQUESTED_WITH' => 'fetch'],
    'post' => [
        'csrf' => 'test-csrf-belirteci', 'islem' => 'kart_kaydet', 'id' => '0', 'pasif_form' => '1', 'kod_oto' => '1',
        'kod' => 'Ü000001', 'unvan' => 'EŞZAMANLI ÜRETİCİ İKİ', 'tip' => 'mustahsil', 'para_birimi' => 'TRY',
    ],
]);
$jCakis = json_decode($rCakis['govde'], true);
ok('Madde 9: kod çakışmasında sunucu sıradaki kodu (Ü000002) verir ve uyari ile bildirir',
    $rCakis['kod'] === 200 && !empty($jCakis['ok'])
    && str_contains((string)($jCakis['uyari'] ?? ''), 'Ü000002')
    && cari_kart_oku($pdo, (int)$jCakis['id'])['kod'] === 'Ü000002',
    $rCakis['govde']);

// Madde 10: Şube bilinmiyorsa alt durum satırında MERKEZ uydurulmaz, boş kalır
$rSubesiz = cari_t_istek(['dosya' => 'cari_kartlari.php', 'get' => ['id' => (int)$jUret['id']]]);
ok('Madde 10: şube bilinmiyorken alt satırda MERKEZ yazmaz (boş kalır)',
    str_contains($rSubesiz['govde'], '<span class="ck-durum-sube"></span>'));

// Madde 12: Yalnız doğrulanmış SEBO seçenekleri listede (uydurma 3/2/4/5 yok)
ok('Madde 12: SEBO seçenek listelerinde yalnız doğrulanmış değerler var',
    array_keys(cari_sebo_fatura_tipleri()) === [1, 2]
    && array_keys(cari_sebo_odeme_sekilleri()) === [1]
    && array_keys(cari_sebo_artikel_tipleri()) === [0]
    && array_keys(cari_sebo_satis_fiyatlari()) === [1]
    && array_keys(cari_sebo_vergi_tipleri_musteri()) === [1, 6]
    && array_keys(cari_sebo_vergi_tipleri_uretici()) === [1]
    && array_keys(cari_sebo_satis_tipleri()) === [1]
    && array_keys(cari_sebo_belge_sekilleri()) === [2]);

echo "\n=== 9. ORTAK TEST: Gerçek pencereden aç → dokunmadan kaydet → HİÇBİR ALAN DEĞİŞMEZ ===\n";
// Pasif grup + pasif hissedar + hem VKN hem TCKN + çok satırlı adres + 4 haneli risk/fiyat/tutar + Ü kodlu kart
$pasifGrup = cari_tanim_kaydet($pdo, 'grup', 'ESKİ PASİF GRUP', 50, 1);
$pasifGrupId = (int)$pasifGrup['id'];
cari_tanim_durum($pdo, $pasifGrupId, false, 1);

$pasifHiss = cari_kart_kaydet($pdo, ['kod' => 'Ü000099', 'unvan' => 'PASİF HİSSEDAR KART', 'tip' => 'mustahsil', 'para_birimi' => 'TRY', 'aktif' => '0'], 1);
$pasifHissId = (int)$pasifHiss['id'];

$vknTam = cari_t_vkn('987654321');
$tcknTam = cari_t_tckn('123456789');
$cokSatirAdres = "MERKEZ MAH. 1. CADDE NO:12\nFİNİKE / ANTALYA";
$kTam = cari_kart_kaydet($pdo, [
    'kod' => 'Ü000055', 'unvan' => 'TAM DOLU KART ROUNDTRIP TEST', 'tip' => 'mustahsil',
    'grup_id' => (string)$pasifGrupId, 'vergi_dairesi' => 'FİNİKE',
    'vergi_no' => $vknTam, 'tckn' => $tcknTam, 'dogum_tarihi' => '1980-05-15',
    'telefon' => '05321112233', 'eposta' => 'test@ornek.test', 'adres' => $cokSatirAdres,
    'il' => 'ANTALYA', 'ulke' => 'TÜRKİYE', 'yetkili' => 'AHMET TEST', 'iban' => 'TR330006100519786457841326',
    'para_birimi' => 'TRY', 'vade_gun' => '30', 'notlar' => "SATIR 1\nSATIR 2", 'aktif' => '1',
], 1);
$idTam = (int)$kTam['id'];
cari_sebo_ek_kaydet($pdo, $idTam, [
    'sebo_ek_form' => '1', 'sebo_ek_yeni' => '0', 'bahce_gonder' => '1',
    'kisa_kod' => '55', 'fatura_tipi' => '1', 'irsaliye_tipi' => '1', 'odeme_sekli' => '2', // doğrulanmamış Kod #2 de korunmalı!
    'vergi_tipi' => '1', 'satis_tipi' => '1', 'belge_sekli' => '2',
    'sebo_risk_limiti' => '125.000,1234', 'iskonto_orani' => '5.5',
    'hissedar_cari_id' => (string)$pasifHissId, 'hisse_pay' => '40', 'hisse_payda' => '100',
    'bs_adi' => ['SERA 1'], 'bs_aciklama' => ['NAR BAHÇESİ'], 'bs_adet' => ['1.250'],
    'bs_kilo' => ['150.000'], 'bs_fiyat' => ['25,1234'], 'bs_tutar' => ['3.768.510,5678'], 'bs_tarih' => ['2026-09-15'],
], 1);

$onceK  = cari_kart_oku($pdo, $idTam);
$onceE  = cari_sebo_ek_oku($pdo, $idTam);
$onceBs = cari_bahce_sera_oku($pdo, $idTam);

// Gerçek pencere HTML'ini üret ve tarayıcının göndereceği FormData'yı DOMDocument ile birebir çıkar
$rPencere = cari_t_istek(['dosya' => 'cari_kartlari.php', 'get' => ['parca' => 'detay', 'id' => $idTam]]);
$dom = new DOMDocument();
@$dom->loadHTML('<?xml encoding="utf-8"?>' . $rPencere['govde']);
$xp = new DOMXPath($dom);
$formPost = [];
$ekleAlan = static function (string $name, string $val) use (&$formPost): void {
    if (str_ends_with($name, '[]')) {
        $k = substr($name, 0, -2);
        $formPost[$k][] = $val;
    } else {
        $formPost[$name] = $val;
    }
};
foreach ($xp->query('//form[@id="ckKartForm"]//*[self::input or self::select or self::textarea]') as $el) {
    /** @var DOMElement $el */
    $nm = $el->getAttribute('name');
    if ($nm === '' || $el->hasAttribute('disabled')) continue;
    $tag = strtolower($el->tagName);
    if ($tag === 'input') {
        $tp = strtolower($el->getAttribute('type') ?: 'text');
        if ($tp === 'checkbox' || $tp === 'radio') {
            if ($el->hasAttribute('checked')) $ekleAlan($nm, $el->getAttribute('value') ?: 'on');
        } elseif ($tp !== 'submit' && $tp !== 'button') {
            $ekleAlan($nm, $el->getAttribute('value'));
        }
    } elseif ($tag === 'textarea') {
        $ekleAlan($nm, $el->textContent);
    } elseif ($tag === 'select') {
        $val = '';
        $opts = $xp->query('.//option', $el);
        foreach ($opts as $iOpt => $opt) {
            /** @var DOMElement $opt */
            if ($iOpt === 0) $val = $opt->getAttribute('value');
            if ($opt->hasAttribute('selected')) { $val = $opt->getAttribute('value'); break; }
        }
        $ekleAlan($nm, $val);
    }
}
$formPost['csrf'] = 'test-csrf-belirteci';

$rRound = cari_t_istek([
    'dosya' => 'cari_kaydet.php', 'yontem' => 'POST',
    'server' => ['HTTP_X_REQUESTED_WITH' => 'fetch'],
    'post' => $formPost,
]);
$jRound = json_decode($rRound['govde'], true);
$sonraK  = cari_kart_oku($pdo, $idTam);
$sonraE  = cari_sebo_ek_oku($pdo, $idTam);
$sonraBs = cari_bahce_sera_oku($pdo, $idTam);

ok('ORTAK TEST: gerçek pencereden dokunmadan kayıt başarılı (ok=true)', $rRound['kod'] === 200 && !empty($jRound['ok']), $rRound['govde']);
ok('ORTAK TEST: VKN + TCKN + pasif grup + çok satırlı adres + Ü kod dahil cari_kartlar birebir aynı',
    $onceK === $sonraK && $sonraK['vergi_no'] === $vknTam && $sonraK['tckn'] === $tcknTam
    && (int)$sonraK['grup_id'] === $pasifGrupId && $sonraK['adres'] === $cokSatirAdres,
    json_encode(['once' => $onceK, 'sonra' => $sonraK]));
ok('ORTAK TEST: pasif hissedar + 4 haneli risk limiti + Kod #2 dahil cari_kart_sebo_ek birebir aynı',
    $onceE === $sonraE && (int)$sonraE['hissedar_cari_id'] === $pasifHissId
    && (string)$sonraE['sebo_risk_limiti'] === '125000.1234' && (int)$sonraE['odeme_sekli'] === 2,
    json_encode(['once' => $onceE, 'sonra' => $sonraE]));
ok('ORTAK TEST: 4 haneli fiyat/tutar + 150.000 kilo dahil cari_bahce_sera birebir aynı',
    $onceBs === $sonraBs && (float)$sonraBs[0]['kilo'] === 150000.0
    && number_format((float)$sonraBs[0]['fiyat'], 4, '.', '') === '25.1234'
    && number_format((float)$sonraBs[0]['tutar'], 4, '.', '') === '3768510.5678',
    json_encode(['once' => $onceBs, 'sonra' => $sonraBs]));

siparis_test_bitir();
