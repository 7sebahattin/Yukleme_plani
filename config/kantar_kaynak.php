<?php
// =========================================================
// config/kantar_kaynak.php — Mal Kabul Fişi öneri/seçim kaynakları (v612; include-only; yalnız fonksiyon bildirir)
//
// Mal Kabul (kantar.php penceresi, kantar_create.php, kantar_edit.php, _kantar_form.php) listelerini YENİ yapılardan okur;
// eski Tanımlar tablosu bu ekranlarda ne OKUNUR ne YAZILIR (veri göçü yok; fişler adları metin olarak saklar, şema değişmez).
//   firma       ← aktif cari_kartlar.unvan (tüm tipler)            + önceki fişler (kantar_fisleri.firma_adi)
//   urun        ← aktif stok_kartlar.ad (tip=urun)                  + önceki fişler (malin_cinsi)
//   mustahsil   ← aktif cari tip=mustahsil (cari ek şema yoksa tüm aktif cari) + önceki fişler
//   mal_sahibi  ← tüm aktif cari                                     + önceki fişler
//   lokasyon    ← operasyon_tanimlar tur=lokasyon                    + önceki fişler (geldigi_yer)
//   bolge       ← operasyon_tanimlar tur=bolge (fişte kolon yok; yalnız liste)
//   sofor       ← operasyon_tanimlar tur=sofor (normalize_suggest_value ile kanonik) + önceki fişler
//   plaka       ← operasyon_tanimlar tur=plaka                       + önceki fişler
//   bahce       ← yalnız önceki fişler
//   depo        ← YALNIZ depot_options() (geçiş açıkken depolar ∩ kullanıcı ataması); serbest depo adı kabul edilmez (kantar_depo_hatasi)
//   kasa/palet  ← aktif stok_kartlar, ambalaj tipi (stok_tanimlar tur=ambalaj_tip) kodu kasa/palet; birim dara = stok_kartlar.birim_dara_kg (kg)
//                 stok ek şeması yoksa (stok_ek_hazir false) liste BOŞ; dara alanları elle girilir (kantar_ambalaj_hazir → form notu).
// Tablo/kolon yoksa her kaynak sessizce atlanır (fail-soft). Sıralama: en son 3 işlem üstte, kalanı TR-duyarsız alfabetik (eski davranış).
// Hızlı ekle: kantar_hizli_turler() + kantar_hizli_bilesen() — ortak bileşen (config/hizli_kart*.php) yalnız KULLANILIR; izin/şema yoksa çizilmez.
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

// Modül çekirdekleri yalnız fonksiyon bildirir (yan etkisiz); test harness'i önceden yüklediyse ikinci kez yüklenmez.
if (!function_exists('cari_hazir')) require_once __DIR__ . '/cari_core.php';
if (!function_exists('stok_hazir')) require_once __DIR__ . '/stok_core.php';
if (!function_exists('op_tanim_adlari')) require_once __DIR__ . '/operasyon_tanim.php';
if (!function_exists('kantar_alanlari_durum')) require_once __DIR__ . '/kantar_alanlari_core.php';
if (!function_exists('hizli_kart_secenekler')) require_once __DIR__ . '/hizli_kart.php';
if (!function_exists('hizli_kart_bilesen_html')) require_once __DIR__ . '/hizli_kart_ui.php';

/** TR-duyarsız katlama (eski kf_tr_fold ile aynı). */
function kantar_fold(string $s): string
{
    static $map = ['İ' => 'i', 'I' => 'i', 'Ş' => 's', 'Ğ' => 'g', 'Ü' => 'u', 'Ö' => 'o', 'Ç' => 'c', 'ı' => 'i', 'ş' => 's', 'ğ' => 'g', 'ü' => 'u', 'ö' => 'o', 'ç' => 'c'];
    return strtolower(trim(strtr($s, $map)));
}

/**
 * Mal Kabul formundaki sayı kutusu → float. _kantar_form.php'deki parseNum() ile BİREBİR aynı kural: ekranda görünen net neyse o kaydedilir.
 * Virgül varsa ondalık virgüldür ("13.960,5" → 13960,5). Virgül yoksa birden çok nokta ya da tek nokta + tam 3 hane binliktir ("13.960" → 13960);
 * başka tek nokta ondalıktır ("13960.5" → 13960,5) — "0.480" gibi sıfırla başlayan da ondalıktır.
 * Genel num() (config/helpers.php) noktayı her zaman binlik sayar; o yüzden Mal Kabul'de kullanılmaz (13960.5 → 139605 oluyordu).
 */
function kantar_num(mixed $v): float
{
    if (is_int($v) || is_float($v)) return (float)$v;
    if (!is_string($v)) return 0.0;
    $s = (string)preg_replace('/[\s\x{00A0}]+/u', '', $v);
    if (str_contains($s, ',')) {
        $s = (string)preg_replace('/,/', '.', str_replace('.', '', $s), 1);
    } elseif (substr_count($s, '.') > 1 || preg_match('/^[+-]?[1-9]\d*\.\d{3}$/', $s)) {
        $s = str_replace('.', '', $s);
    }
    $f = (float)$s;   // parseFloat gibi: baştaki sayıyı alır, yoksa 0
    return is_finite($f) ? $f : 0.0;
}

/** Tek sütunluk sorgu (fail-soft: tablo/kolon yoksa []). @return list<string> */
function kantar_kaynak_sutun(PDO $pdo, string $sql, array $par = []): array
{
    try {
        $st = $pdo->prepare($sql);
        $st->execute($par);
        return array_values(array_filter(array_map(static fn($v): string => trim((string)$v), $st->fetchAll(PDO::FETCH_COLUMN)), static fn(string $v): bool => $v !== ''));
    } catch (Throwable $e) {
        return [];
    }
}

/** Önceki fişlerde geçen değerler (kantar_fisleri; beyaz listeli kolon). @return list<string> */
function kantar_gecmis(PDO $pdo, string $kolon): array
{
    if (!in_array($kolon, ['firma_adi', 'malin_cinsi', 'geldigi_yer', 'plaka', 'sofor', 'mal_sahibi', 'mustahsil', 'bahce'], true)) return [];
    return kantar_kaynak_sutun($pdo, "SELECT DISTINCT `$kolon` FROM kantar_fisleri WHERE `$kolon` != '' ORDER BY `$kolon`");
}

/** Son 3 işlemde kullanılan değerler (en yeni önce). @return list<string> */
function kantar_son3(PDO $pdo, string $kolon): array
{
    if (!in_array($kolon, ['firma_adi', 'malin_cinsi', 'geldigi_yer', 'depo', 'sofor', 'mal_sahibi', 'mustahsil', 'bahce'], true)) return [];
    return kantar_kaynak_sutun($pdo, "SELECT `$kolon` FROM kantar_fisleri WHERE `$kolon` != '' GROUP BY `$kolon` ORDER BY MAX(id) DESC LIMIT 3");
}

/** Son 3 üstte, kalanı TR-duyarsız tekil + alfabetik. @return array{liste:list<string>,son:int} */
function kantar_son3_sirala(array $tum, array $son3): array
{
    $seen = []; $ust = [];
    foreach ($son3 as $v) {
        $v = trim((string)$v);
        if ($v === '') continue;
        $k = kantar_fold($v);
        if (isset($seen[$k])) continue;
        $seen[$k] = true;
        $ust[] = $v;
        if (count($ust) >= 3) break;
    }
    $kalan = [];
    foreach ($tum as $v) {
        $v = trim((string)$v);
        if ($v === '') continue;
        $k = kantar_fold($v);
        if (isset($seen[$k])) continue;
        $seen[$k] = true;
        $kalan[] = $v;
    }
    usort($kalan, static fn($a, $b) => strcmp(kantar_fold($a), kantar_fold($b)));
    return ['liste' => array_merge($ust, $kalan), 'son' => count($ust)];
}

/** Aktif cari unvanları. $tip verilirse yalnız o tip (cari ek şema yoksa tip süzgeci uygulanmaz — tüm aktif cari). @return list<string> */
function kantar_cari_unvanlari(PDO $pdo, ?string $tip = null): array
{
    if (!function_exists('cari_hazir') || !cari_hazir($pdo)) return [];
    if ($tip !== null && function_exists('cari_ek_hazir') && cari_ek_hazir($pdo)) {
        return kantar_kaynak_sutun($pdo, 'SELECT unvan FROM cari_kartlar WHERE aktif = 1 AND tip = ? ORDER BY unvan', [$tip]);
    }
    return kantar_kaynak_sutun($pdo, 'SELECT unvan FROM cari_kartlar WHERE aktif = 1 ORDER BY unvan');
}

/** Aktif ürün stok kartları (tip=urun). @return list<string> */
function kantar_stok_urunleri(PDO $pdo): array
{
    if (!function_exists('stok_hazir') || !stok_hazir($pdo)) return [];
    return kantar_kaynak_sutun($pdo, "SELECT ad FROM stok_kartlar WHERE aktif = 1 AND tip = 'urun' ORDER BY ad");
}

/** Kasa/palet listesi okunabilir mi (stok tabloları + v611 ek şema: ambalaj tipi + birim dara). */
function kantar_ambalaj_hazir(PDO $pdo): bool
{
    return function_exists('stok_hazir') && function_exists('stok_ek_hazir') && stok_hazir($pdo) && stok_ek_hazir($pdo);
}

/**
 * Ambalaj tipi kodu (kasa | palet) olan aktif stok kartları — eski kasa_cinsi/palet_tipi tanım listesinin yerini alır (aynı biçim).
 * unit_dara_kg = stok_kartlar.birim_dara_kg (kg; boşsa 0). Ek şema yoksa [].
 * @return list<array{name:string,unit_dara_kg:float}>
 */
function kantar_ambalaj_listesi(PDO $pdo, string $kod): array
{
    if (!in_array($kod, ['kasa', 'palet'], true) || !kantar_ambalaj_hazir($pdo)) return [];
    try {
        $st = $pdo->prepare("SELECT k.ad, k.birim_dara_kg FROM stok_kartlar k
            INNER JOIN stok_tanimlar t ON t.id = k.ambalaj_tip_id AND t.tur = 'ambalaj_tip'
            WHERE t.kod = ? AND k.aktif = 1 AND k.tip <> 'urun' ORDER BY k.ad, k.id");   // v614: ürün kartı ambalaj olamaz
        $st->execute([$kod]);
        $o = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $ad = trim((string)$r['ad']);
            if ($ad === '') continue;
            $o[] = ['name' => $ad, 'unit_dara_kg' => (float)($r['birim_dara_kg'] ?? 0)];
        }
        return $o;
    } catch (Throwable $e) {
        return [];
    }
}

/** Kasa/palet açılır listesi: son 3 cins üstte (önceki fişlerden; listede yoksa dara 0), kalanı alfabetik. @return list<array{name:string,dara:float,recent?:bool}> */
function kantar_son3_kp(PDO $pdo, string $tip, array $defs): array
{
    $son3 = kantar_kaynak_sutun($pdo, "SELECT cinsi FROM kantar_kasa_palet_satir WHERE tip = ? AND cinsi != '' GROUP BY cinsi ORDER BY MAX(id) DESC LIMIT 3", [$tip]);
    $byFold = [];
    foreach ($defs as $d) {
        $n = trim((string)($d['name'] ?? ''));
        if ($n === '') continue;
        $byFold[kantar_fold($n)] = ['name' => $n, 'dara' => (float)($d['unit_dara_kg'] ?? 0)];
    }
    $seen = []; $ust = [];
    foreach ($son3 as $v) {
        $k = kantar_fold($v);
        if (isset($seen[$k])) continue;
        $seen[$k] = true;
        $row = $byFold[$k] ?? ['name' => $v, 'dara' => 0.0];
        $row['recent'] = true;
        $ust[] = $row;
        if (count($ust) >= 3) break;
    }
    $kalan = [];
    foreach ($byFold as $k => $row) {
        if (isset($seen[$k])) continue;
        $seen[$k] = true;
        $kalan[] = $row;
    }
    usort($kalan, static fn($a, $b) => strcmp(kantar_fold($a['name']), kantar_fold($b['name'])));
    return array_merge($ust, $kalan);
}

/** Seçilebilir depolar: YALNIZ depot_options() (aktif depo sistemi; kullanıcı ataması). @return list<string> */
function kantar_depo_secenekleri(): array
{
    if (!function_exists('depot_options')) return [];
    try {
        return array_values(array_filter(array_map(static fn($d): string => trim((string)$d), depot_options()), static fn(string $d): bool => $d !== ''));
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Kayıtta depo denetimi: değer depot_options() içinde olmalı (TR-duyarsız). Düzenlemede kaydın MEVCUT depo değeri değişmediyse
 * (listede olmayan eski ad) korunur — eski fiş kilitlenmesin. Hata mesajı ya da null.
 */
function kantar_depo_hatasi(string $depo, string $eski = ''): ?string
{
    $depo = trim($depo);
    if ($depo === '') return null;   // boşluk "Depo zorunludur" ile ayrıca yakalanır
    if ($eski !== '' && kantar_fold($depo) === kantar_fold(trim($eski))) return null;
    foreach (kantar_depo_secenekleri() as $d) if (kantar_fold($d) === kantar_fold($depo)) return null;
    return 'Depo listeden seçilmeli (Yönetim › Depo Tanımları): ' . $depo;
}

/**
 * Formun tüm öneri listeleri (tek kaynak). Ek kolonlar (sofor/mal_sahibi/mustahsil/bahce) yoksa geçmişleri okunmaz (eski davranış).
 * @return array{combo:array<string,list<string>>,son:array<string,int>,plaka:list<string>,bolge:list<string>,kasa:list<array>,palet:list<array>,
 *               kasa_list:list<array>,palet_list:list<array>,ambalaj_hazir:bool,hizli:array<string,bool>}
 */
function kantar_oneri_listeleri(PDO $pdo): array
{
    $kal = function_exists('kantar_alanlari_durum') ? kantar_alanlari_durum($pdo) : [];
    $opAd = static fn(string $tur): array => function_exists('op_tanim_adlari') ? op_tanim_adlari($pdo, $tur) : [];
    $cariTum = kantar_cari_unvanlari($pdo);
    $combo = []; $son = [];
    $ekle = static function (string $anahtar, array $tum, array $son3) use (&$combo, &$son): void {
        $r = kantar_son3_sirala($tum, $son3);
        $combo[$anahtar] = $r['liste'];
        $son[$anahtar] = $r['son'];
    };
    $ekle('firma', array_merge($cariTum, kantar_gecmis($pdo, 'firma_adi')), kantar_son3($pdo, 'firma_adi'));
    $ekle('urun', array_merge(kantar_stok_urunleri($pdo), kantar_gecmis($pdo, 'malin_cinsi')), kantar_son3($pdo, 'malin_cinsi'));
    $ekle('lokasyon', array_merge($opAd('lokasyon'), kantar_gecmis($pdo, 'geldigi_yer')), kantar_son3($pdo, 'geldigi_yer'));

    // Depo: yalnız seçilebilir depolar; son 3 de bu listeyle sınırlı (eski/serbest ad öneriye çıkmaz), yazım listedeki gibi
    $depolar = kantar_depo_secenekleri();
    $depoFold = [];
    foreach ($depolar as $d) $depoFold[kantar_fold($d)] = $d;
    $depoSon = [];
    foreach (kantar_son3($pdo, 'depo') as $v) if (isset($depoFold[kantar_fold($v)])) $depoSon[] = $depoFold[kantar_fold($v)];
    $ekle('depo', $depolar, $depoSon);

    $sofor = array_map(static fn(string $v): string => function_exists('normalize_suggest_value') ? normalize_suggest_value('sofor_adi', $v) : $v, $opAd('sofor'));
    $ekKaynak = ['sofor' => $sofor, 'mal_sahibi' => $cariTum, 'mustahsil' => kantar_cari_unvanlari($pdo, 'mustahsil'), 'bahce' => []];
    foreach ($ekKaynak as $kolon => $kaynak) {
        $var = !empty($kal[$kolon]);
        $ekle($kolon, array_merge($var ? kantar_gecmis($pdo, $kolon) : [], $kaynak), $var ? kantar_son3($pdo, $kolon) : []);
    }

    $kasaList = kantar_ambalaj_listesi($pdo, 'kasa');
    $paletList = kantar_ambalaj_listesi($pdo, 'palet');
    return [
        'combo'         => $combo,
        'son'           => $son,
        'plaka'         => kantar_son3_sirala(array_merge($opAd('plaka'), kantar_gecmis($pdo, 'plaka')), [])['liste'],
        'bolge'         => kantar_son3_sirala($opAd('bolge'), [])['liste'],
        'kasa'          => kantar_son3_kp($pdo, 'kasa', $kasaList),
        'palet'         => kantar_son3_kp($pdo, 'palet', $paletList),
        'kasa_list'     => $kasaList,
        'palet_list'    => $paletList,
        'ambalaj_hazir' => kantar_ambalaj_hazir($pdo),
        'hizli'         => kantar_hizli_turler($pdo),
    ];
}

/** Hızlı ekle kullanılabilir mi (oluşturma izni + şema; ortak bileşenin TEK kapısı hizli_kart_kullanilabilir). @return array{cari:bool,stok:bool} */
function kantar_hizli_turler(PDO $pdo): array
{
    $o = ['cari' => false, 'stok' => false];
    if (!function_exists('hizli_kart_kullanilabilir')) return $o;
    foreach (array_keys($o) as $t) {
        try { $o[$t] = hizli_kart_kullanilabilir($pdo, $t); } catch (Throwable $e) { $o[$t] = false; }
    }
    return $o;
}

/** Ortak "Hızlı ekle" penceresi (sayfaya BİR KEZ, kantarForm'un DIŞINA basılır — iç içe form olmasın). İzin/şema yoksa ''. */
function kantar_hizli_bilesen(PDO $pdo): string
{
    $turler = array_keys(array_filter(kantar_hizli_turler($pdo)));
    if (!$turler || !function_exists('hizli_kart_bilesen_html')) return '';
    try {
        return hizli_kart_bilesen_html(hizli_kart_secenekler($pdo, $turler));
    } catch (Throwable $e) {
        return '';
    }
}
