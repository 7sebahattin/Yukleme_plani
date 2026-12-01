<?php
// =========================================================
// config/cari_aktarim.php — Cari Aktarım: Hal Bildirimi (HKS) Kişi Havuzu → Cari kartlar (include-only)
//
// TEK SEFERLİK toplu aktarım aracı. Kaynak `hks_kisiler` (Hal Bildirimi "Alıcı/Kişi Seç" penceresindeki
// global havuz) yalnız OKUNUR — HKS tablolarına hiçbir şey yazılmaz, HKS'e hiçbir şey gönderilmez.
// Hedef cari kartı YALNIZ cari_kart_kaydet() ile yazılır (Cari'nin tek kart yazma yolu; audit + tekillik oradan).
//
//  - 10 hane (VKN) → varsayılan "Firma"; 11 hane (TC) → varsayılan "Müstahsil", ancak HKS sıfatı biliniyor ve
//    "üretici" içermiyorsa "Firma" (şahıs firması). Satır bazında kullanıcı değiştirebilir.
//  - Firma → seçilen firma tipi (varsayılan `musteri`); Müstahsil → seçilen müstahsil tipi (varsayılan `mustahsil`).
//  - Kimlik: VKN → cari_kartlar.vergi_no, TC → cari_kartlar.tckn (ek şema ŞART: cari_ek_hazir).
//  - Zaten caride olan kimlik (vergi_no ya da tckn, pasif kart dahil) ATLANIR — iki kez çalıştırmak çift kart açmaz.
//  - Unvan istemciden düzeltilebilir (HKS'te VKN'li kişinin adı opsiyoneldir); kimlik/cep/doğum DAİMA DB'den okunur.
//  - Eksik alan kalan kart `hizli=1` açılır (Cari Kartları'nda "eksikleri tamamlayın" renkli satır).
//  - Audit: her kart cari_kart_kaydet'in kendi `create` kaydı (kişisel veri maskeli) + parti başına tek
//    `import` özeti (yalnız sayılar; kimlik/ad YAZILMAZ).
// Yetki: cari_aktarim_izin() / cari_aktarim_kapi() (yönetici + Roller `cari_aktarim.create`, varsayılan kapalı); çekirdek yazıcı KONTROL ETMEZ.
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

// Çağıran config/cari_core.php'yi (o da cari_ek_sema.php'yi) yükler; test harness'i çekirdeği başka yoldan yüklediğinde çift bildirim olmasın.
if (!function_exists('cari_kart_kaydet')) require_once __DIR__ . '/cari_core.php';

const CARI_AKTARIM_PARTI = 200;          // bir POST'ta en çok satır (istemci partilere böler)
const CARI_AKTARIM_LISTE_LIMIT = 5000;   // havuz HKS tarafında ≤2000; güvenlik sınırı

/** HKS Kişi Havuzu tablo adı (halkayit/config.php HKS_TABLO_ON; tanımlı değilse 'hks_'). */
function cari_aktarim_hks_tablo(): string
{
    return (defined('HKS_TABLO_ON') ? (string)HKS_TABLO_ON : 'hks_') . 'kisiler';
}

/** HKS kv tablosu (sıfat adları listeler_cache'te). */
function cari_aktarim_hks_kv_tablo(): string
{
    return (defined('HKS_TABLO_ON') ? (string)HKS_TABLO_ON : 'hks_') . 'kv';
}

/**
 * TEK kapı (sayfa + cari_kaydet `hks_aktar` + Tanımlar'daki giriş kutusu): yönetici ya da Roller'deki
 * "Hal Bildirimi kişilerini Cari'ye aktar" kutusu (`cari_aktarim.create`). VARSAYILAN KAPALI: tohuma girmez,
 * hiçbir eski izinden (cari/hks) türetilmez. Başka yerde can('cari_aktarim.create') SORMA.
 */
function cari_aktarim_izin(): bool
{
    return (function_exists('is_admin') && is_admin()) || (function_exists('can') && can('cari_aktarim.create'));
}

/** Kapı uygulayıcı: yetkisizse JSON'da 403 + JSON, sayfada forbidden. */
function cari_aktarim_kapi(): void
{
    if (cari_aktarim_izin()) return;
    if (function_exists('cari_json_mi') && cari_json_mi()) {
        http_response_code(403);
        if (!headers_sent()) header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'hata' => 'Bu işlem için yetkiniz yok.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    forbidden('Bu sayfa için yetkiniz yok (Roller › Hal Bildirimi kişilerini Cari\'ye aktar).');
}

/** Havuz tablosu var mı (ucuz yoklama; tablo yaratmaz — HKS paneli ilk açılışta kendisi kurar). */
function cari_aktarim_hks_var(PDO $pdo): bool
{
    try {
        $pdo->query('SELECT id FROM ' . cari_aktarim_hks_tablo() . ' LIMIT 0');
        return true;
    } catch (PDOException) {
        return false;
    }
}

/** HKS sıfat kataloğu id → ad (listeler_cache yoksa boş; hata yutulur). @return array<int,string> */
function cari_aktarim_sifat_adlari(PDO $pdo): array
{
    try {
        $st = $pdo->prepare('SELECT deger FROM ' . cari_aktarim_hks_kv_tablo() . ' WHERE anahtar = ?');
        $st->execute(['listeler_cache']);
        $c = json_decode((string)$st->fetchColumn(), true);
    } catch (PDOException) {
        return [];
    }
    $m = [];
    foreach ((is_array($c) && is_array($c['sifatlar'] ?? null)) ? $c['sifatlar'] : [] as $s) {
        if (is_array($s) && (int)($s['id'] ?? 0) > 0) $m[(int)$s['id']] = (string)($s['ad'] ?? '');
    }
    return $m;
}

/** Kimlik türü: 'vkn' (10 hane) | 'tc' (11 hane) | '' (geçersiz biçim). */
function cari_aktarim_kimlik_turu(string $no): string
{
    return preg_match('/^\d{10}$/', $no) ? 'vkn' : (preg_match('/^\d{11}$/', $no) ? 'tc' : '');
}

/** Önerilen tür: 'firma' | 'mustahsil'. VKN → firma; TC → müstahsil, sıfat biliniyor ve "üretici" değilse firma. */
function cari_aktarim_tur_oner(string $no, string $sifatAd): string
{
    if (cari_aktarim_kimlik_turu($no) !== 'tc') return 'firma';
    $s = mb_strtolower(str_replace(['İ', 'I'], ['i', 'ı'], $sifatAd), 'UTF-8');
    if ($s === '' || str_contains($s, 'üretici')) return 'mustahsil';
    return 'firma';
}

/** Caride kayıtlı kimlikler: no → {id,kod,unvan} (vergi_no ve tckn birlikte; pasif dahil). @return array<string,array{id:int,kod:string,unvan:string}> */
function cari_aktarim_mevcut_kimlikler(PDO $pdo): array
{
    $kol = cari_ek_hazir($pdo) ? 'vergi_no, tckn' : 'vergi_no, NULL AS tckn';
    $m = [];
    foreach ($pdo->query("SELECT id, kod, unvan, $kol FROM cari_kartlar ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $k = ['id' => (int)$r['id'], 'kod' => (string)$r['kod'], 'unvan' => (string)$r['unvan']];
        foreach (['vergi_no', 'tckn'] as $a) {
            $v = trim((string)($r[$a] ?? ''));
            if ($v !== '' && !isset($m[$v])) $m[$v] = $k;
        }
    }
    return $m;
}

/**
 * Tek havuz satırının aktarılabilirlik durumu.
 * @return array{durum:string,neden:string,mevcut:?array} durum: hazir | mevcut | gecersiz
 */
function cari_aktarim_durum(string $no, string $ad, array $mevcutlar): array
{
    if (isset($mevcutlar[$no])) return ['durum' => 'mevcut', 'neden' => 'Zaten caride', 'mevcut' => $mevcutlar[$no]];
    $tur = cari_aktarim_kimlik_turu($no);
    if ($tur === 'vkn' && !cari_vkn_gecerli($no)) return ['durum' => 'gecersiz', 'neden' => 'VKN kontrol hanesi tutmuyor', 'mevcut' => null];
    if ($tur === 'tc' && !cari_tckn_gecerli($no)) return ['durum' => 'gecersiz', 'neden' => 'TCKN geçersiz', 'mevcut' => null];
    if ($tur === '') return ['durum' => 'gecersiz', 'neden' => 'Kimlik no 10/11 hane değil', 'mevcut' => null];
    if (mb_strlen(trim($ad)) < 2) return ['durum' => 'hazir', 'neden' => 'Ad yok — ünvan yazın', 'mevcut' => null];
    return ['durum' => 'hazir', 'neden' => '', 'mevcut' => null];
}

/**
 * Ekran listesi: havuzdaki tüm kişiler + durum. Ad A→Z (adsız sonda).
 * @return list<array{hks_id:int,ad:string,no:string,kimlik:string,cep:string,dogum:string,sifat:string,tur:string,durum:string,neden:string,mevcut:?array}>
 */
function cari_aktarim_adaylar(PDO $pdo): array
{
    if (!cari_aktarim_hks_var($pdo)) return [];
    $sifat = cari_aktarim_sifat_adlari($pdo);
    $mevcut = cari_aktarim_mevcut_kimlikler($pdo);
    $satirlar = $pdo->query('SELECT * FROM ' . cari_aktarim_hks_tablo() . ' ORDER BY id LIMIT ' . CARI_AKTARIM_LISTE_LIMIT)->fetchAll(PDO::FETCH_ASSOC);
    $o = [];
    foreach ($satirlar as $r) {
        $no = preg_replace('/\D+/', '', (string)$r['tc']) ?? '';
        $ad = trim((string)$r['ad']);
        $sAd = $sifat[(int)($r['sifat_id'] ?? 0)] ?? '';
        $d = cari_aktarim_durum($no, $ad, $mevcut);
        $o[] = [
            'hks_id' => (int)$r['id'], 'ad' => $ad, 'no' => $no, 'kimlik' => cari_aktarim_kimlik_turu($no),
            'cep' => trim((string)($r['cep'] ?? '')), 'dogum' => substr((string)($r['dogum'] ?? ''), 0, 10),
            'sifat' => $sAd, 'tur' => cari_aktarim_tur_oner($no, $sAd),
        ] + $d;
    }
    $col = class_exists('Collator') ? new Collator('tr_TR') : null;
    usort($o, static function (array $a, array $b) use ($col): int {
        if (($a['ad'] === '') !== ($b['ad'] === '')) return $a['ad'] === '' ? 1 : -1;
        return $col ? (int)$col->compare($a['ad'], $b['ad']) : strcmp($a['ad'], $b['ad']);
    });
    return $o;
}

/** Ekran özeti. @param list<array> $adaylar @return array{toplam:int,firma:int,mustahsil:int,hazir:int,mevcut:int,gecersiz:int} */
function cari_aktarim_ozet(array $adaylar): array
{
    $s = ['toplam' => count($adaylar), 'firma' => 0, 'mustahsil' => 0, 'hazir' => 0, 'mevcut' => 0, 'gecersiz' => 0];
    foreach ($adaylar as $a) { $s[$a['tur']]++; $s[$a['durum']]++; }
    return $s;
}

/**
 * Seçilen havuz kişilerini cari karta aktarır (satır satır; bir satırın hatası diğerlerini durdurmaz).
 * @param list<array{id:mixed,unvan?:mixed,tur?:mixed}> $secim  en çok CARI_AKTARIM_PARTI
 * @param array{firma?:string,mustahsil?:string} $tipler  tür → cari tipi kodu (aktif tip olmalı)
 * @return array{ok:bool,hata:?string,sonuclar?:list<array>,eklenen?:int,atlanan?:int,hatali?:int}
 */
function cari_aktarim_hks_isle(PDO $pdo, array $secim, array $tipler, int $uid): array
{
    if (!cari_ek_hazir($pdo)) return cari_hata('Aktarım için Şema Migrasyon › "Cari — Tipler · TCKN/Doğum tarihi · Hızlı ekleme" kartı çalıştırılmalı.');
    if (!cari_aktarim_hks_var($pdo)) return cari_hata('Hal Bildirimi kişi havuzu bulunamadı.');
    if (!$secim) return cari_hata('Aktarılacak kişi seçilmedi.');
    if (count($secim) > CARI_AKTARIM_PARTI) return cari_hata('Bir seferde en çok ' . CARI_AKTARIM_PARTI . ' kişi aktarılabilir.');
    $aktif = cari_tipler($pdo);
    $tip = ['firma' => (string)($tipler['firma'] ?? '') ?: 'musteri', 'mustahsil' => (string)($tipler['mustahsil'] ?? '') ?: 'mustahsil'];
    foreach ($tip as $t => $kod) if (!isset($aktif[$kod])) return cari_hata(($t === 'firma' ? 'Firma' : 'Müstahsil') . ' için geçersiz cari tipi.');

    $mevcut = cari_aktarim_mevcut_kimlikler($pdo);
    $st = $pdo->prepare('SELECT * FROM ' . cari_aktarim_hks_tablo() . ' WHERE id = ?');
    $sonuc = []; $say = ['eklenen' => 0, 'atlanan' => 0, 'hatali' => 0]; $gorulen = [];
    foreach ($secim as $s) {
        $hid = is_array($s) ? (int)($s['id'] ?? 0) : 0;
        $sat = ['id' => $hid];
        if ($hid <= 0 || isset($gorulen[$hid])) { $say['hatali']++; $sonuc[] = $sat + ['sonuc' => 'hata', 'mesaj' => 'Geçersiz ya da yinelenen satır.']; continue; }
        $gorulen[$hid] = true;
        $st->execute([$hid]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) { $say['hatali']++; $sonuc[] = $sat + ['sonuc' => 'hata', 'mesaj' => 'Kişi havuzda bulunamadı.']; continue; }

        $no = preg_replace('/\D+/', '', (string)$r['tc']) ?? '';
        $unvan = trim((string)($s['unvan'] ?? ''));
        if ($unvan === '') $unvan = trim((string)$r['ad']);
        $d = cari_aktarim_durum($no, $unvan, $mevcut);
        if ($d['durum'] === 'mevcut') { $say['atlanan']++; $sonuc[] = $sat + ['sonuc' => 'atlandi', 'mesaj' => 'Zaten caride', 'cari' => $d['mevcut']]; continue; }
        if ($d['durum'] === 'gecersiz') { $say['hatali']++; $sonuc[] = $sat + ['sonuc' => 'hata', 'mesaj' => $d['neden']]; continue; }

        $tur = in_array($s['tur'] ?? null, ['firma', 'mustahsil'], true) ? (string)$s['tur'] : cari_aktarim_tur_oner($no, '');
        $kimlik = cari_aktarim_kimlik_turu($no);
        $g = [
            'kod' => '', 'unvan' => $unvan, 'tip' => $tip[$tur], 'para_birimi' => 'TRY', 'aktif' => '1',
            'vergi_no' => $kimlik === 'vkn' ? $no : '', 'tckn' => $kimlik === 'tc' ? $no : '',
            'telefon' => trim((string)($r['cep'] ?? '')),
            'dogum_tarihi' => $tip[$tur] === 'mustahsil' ? substr((string)($r['dogum'] ?? ''), 0, 10) : '',
            'notlar' => 'Hal Bildirimi kişi havuzundan aktarıldı (' . date('d.m.Y') . ').',
        ];
        $hizli = cari_kart_eksik_alanlar($g) !== [];   // eksik kalan kart renkli satırla işaretlensin
        $k = cari_kart_kaydet($pdo, $g, $uid, null, $hizli);
        if (empty($k['ok'])) { $say['hatali']++; $sonuc[] = $sat + ['sonuc' => 'hata', 'mesaj' => (string)($k['hata'] ?? 'Kaydedilemedi.')]; continue; }
        $kart = cari_kart_oku($pdo, (int)$k['id']) ?? [];
        $yeni = ['id' => (int)$k['id'], 'kod' => (string)($kart['kod'] ?? ''), 'unvan' => (string)($kart['unvan'] ?? $unvan)];
        $mevcut[$no] = $yeni;   // aynı partide aynı kimlik ikinci kez gelirse atlansın
        $say['eklenen']++;
        $sonuc[] = $sat + ['sonuc' => 'eklendi', 'mesaj' => 'Cari açıldı', 'cari' => $yeni, 'eksikler' => $k['eksikler'] ?? []];
    }
    audit_log_event('import', 'cari', null, null, ['kaynak' => 'hks_kisi_havuzu', 'secilen' => count($secim)] + $say + ['firma_tipi' => $tip['firma'], 'mustahsil_tipi' => $tip['mustahsil']]);
    return ['ok' => true, 'hata' => null, 'sonuclar' => $sonuc] + $say;
}
