<?php
// =========================================================
// config/fatura_siparis_kopru.php — OGL / Frugro Invoice → İhracat Faturası (satis_ihracat) köprüsü (v615)
//
// Include-only; yalnız fonksiyon bildirir. Doğrudan HTTP → 404.
// Şemasız (ALTER / CREATE yok): köprü bağı hks_kv'de `fatura_kopru_<kanal>_<sid>` anahtarıyla saklanır.
// fatura_belgeler / fatura_satirlar / fatura_tanimlar tablolarına YAZMAZ (yalnız fatura_core okuyucularını çağırır).
// MySQL + SQLite uyumlu; yalnız pozisyonel `?` parametreleri; fail-soft.
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(404);
    exit;
}

/** hks_kv tablo adı (test kancasıyla uyumlu). */
function fatura_siparis_kopru_kv_tablo(): string
{
    return function_exists('siparis_evrak_mail_kv_tablo') ? siparis_evrak_mail_kv_tablo() : 'hks_kv';
}

/** hks_kv JSON okuma (fail-soft). */
function fatura_siparis_kopru_kv_oku(PDO $pdo, string $anahtar): ?array
{
    try {
        $st = $pdo->prepare('SELECT deger FROM `' . fatura_siparis_kopru_kv_tablo() . '` WHERE anahtar = ?');
        $st->execute([$anahtar]);
        $ham = $st->fetchColumn();
        if (!is_string($ham) || $ham === '') return null;
        $j = json_decode($ham, true);
        return is_array($j) ? $j : null;
    } catch (Throwable $e) {
        return null;
    }
}

/** hks_kv JSON yazma (MySQL + SQLite uyumlu REPLACE INTO; fail-soft). */
function fatura_siparis_kopru_kv_yaz(PDO $pdo, string $anahtar, array $veri): bool
{
    try {
        $json = json_encode($veri, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) return false;
        $st = $pdo->prepare('REPLACE INTO `' . fatura_siparis_kopru_kv_tablo() . '` (anahtar, deger) VALUES (?, ?)');
        $st->execute([$anahtar, $json]);
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

/** fatura_core.php henüz yüklü değilse tembel yükler (sayfa kapısı ÇAĞIRMAZ). */
function fatura_siparis_kopru_fatura_yukle(): bool
{
    if (!function_exists('fatura_hazir') && is_file(__DIR__ . '/fatura_core.php')) {
        require_once __DIR__ . '/fatura_core.php';
    }
    return function_exists('fatura_hazir') && function_exists('fatura_ham');
}

/** İhracat faturasına aktarma yetkisi: Satış Faturaları sayfa izni + Fatura oluşturma izni. */
function fatura_siparis_kopru_yetkili(): bool
{
    if (!function_exists('muhasebe_sayfa_can') && is_file(__DIR__ . '/muhasebe_roller.php')) {
        require_once __DIR__ . '/muhasebe_roller.php';
    }
    return function_exists('muhasebe_sayfa_can')
        && function_exists('muhasebe_modul_can')
        && muhasebe_sayfa_can('satis_faturalari')
        && muhasebe_modul_can('fatura', 'create');
}

/**
 * Kaynak sevkiyat/sipariş için bağlı GEÇERLİ ihracat faturası var mı?
 * Fatura iptal edilmişse ya da silinmişse null döner (yeniden aktarım açılır).
 * @return ?array{fatura_id:int,belge_no:string,fatura_no:string}
 */
function fatura_siparis_kopru_bag_oku(PDO $pdo, string $kanal, int $sid): ?array
{
    if (!in_array($kanal, ['ogl', 'frugro'], true) || $sid <= 0) return null;
    $j = fatura_siparis_kopru_kv_oku($pdo, 'fatura_kopru_' . $kanal . '_' . $sid);
    $fid = is_array($j) ? (int)($j['fatura_id'] ?? 0) : 0;
    if ($fid <= 0) return null;
    if (!fatura_siparis_kopru_fatura_yukle()) return null;
    try {
        if (!fatura_hazir($pdo)) return null;
        $b = fatura_ham($pdo, $fid);
    } catch (Throwable $e) {
        return null;
    }
    if ($b === null || (string)($b['durum'] ?? '') !== 'gecerli') return null;
    return [
        'fatura_id' => (int)$b['id'],
        'belge_no'  => (string)($b['belge_no'] ?? ''),
        'fatura_no' => (string)($b['fatura_no'] ?? ''),
    ];
}

/** Kaynak sevkiyat/sipariş ↔ ihracat faturası bağını hks_kv'ye yazar (fail-soft). */
function fatura_siparis_kopru_bag_kaydet(PDO $pdo, string $kanal, int $sid, int $faturaId): bool
{
    if (!in_array($kanal, ['ogl', 'frugro'], true) || $sid <= 0 || $faturaId <= 0) return false;
    return fatura_siparis_kopru_kv_yaz($pdo, 'fatura_kopru_' . $kanal . '_' . $sid, [
        'fatura_id' => $faturaId,
        'at'        => date('Y-m-d H:i:s'),
    ]);
}

/** Ürün eşleştirme için metin normalleştirme (TR harf katlama + küçük harf + alfasayısal boşluklama). */
function fatura_siparis_kopru_norm(string $s): string
{
    $s = str_replace(
        ['İ', 'I', 'ı', 'Ğ', 'ğ', 'Ü', 'ü', 'Ş', 'ş', 'Ö', 'ö', 'Ç', 'ç'],
        ['i', 'i', 'i', 'g', 'g', 'u', 'u', 's', 's', 'o', 'o', 'c', 'c'],
        $s
    );
    $s = mb_strtolower($s, 'UTF-8');
    $s = (string)preg_replace('/[^a-z0-9]+/u', ' ', $s);
    return trim($s);
}

/** Anlamlı token'lar (en az 2 karakter). @return list<string> */
function fatura_siparis_kopru_tokenler(string $norm): array
{
    if ($norm === '') return [];
    $tok = [];
    foreach (explode(' ', $norm) as $t) {
        if (strlen($t) >= 2) $tok[$t] = true;
    }
    return array_keys($tok);
}

/**
 * Otonom ürün eşleştirme: stok kartlarını önce `ingilizce_ad` (birincil), sonra `ad` (yedek) üzerinden eşler.
 * 1) Tam eşleşme (ingilizce_ad) → 2) Tam eşleşme (ad) → 3) Tüm anlamlı token'ları kapsama (ingilizce_ad) → 4) Token kapsama (ad).
 * `tip='urun'` öncelikli; en çok token + en uzun eşleşme kazanır (ör. "Pomegranate Hicaz" > "Pomegranate").
 * @param list<array<string,mixed>> $kartlar
 * @param list<string> $metinler
 */
function fatura_siparis_kopru_urun_eslestir(array $kartlar, array $metinler): ?array
{
    if (!$kartlar || !$metinler) return null;
    $normMetinler = [];
    foreach ($metinler as $m) {
        if (!is_scalar($m)) continue;
        $nm = fatura_siparis_kopru_norm((string)$m);
        if ($nm !== '') $normMetinler[] = $nm;
    }
    $normMetinler = array_values(array_unique($normMetinler));
    if (!$normMetinler) return null;

    $birlesik = implode(' ', $normMetinler);
    $haystackTok = array_fill_keys(fatura_siparis_kopru_tokenler($birlesik), true);
    $metinSet = array_fill_keys($normMetinler, true);
    $metinSet[$birlesik] = true;

    $tipPuan = static fn(array $k): int => ((string)($k['tip'] ?? '') === 'urun') ? 1 : 0;

    $tamSec = static function (string $alan) use ($kartlar, $metinSet, $tipPuan): ?array {
        $adaylar = [];
        foreach ($kartlar as $k) {
            $val = fatura_siparis_kopru_norm((string)($k[$alan] ?? ''));
            if ($val === '' || !isset($metinSet[$val])) continue;
            $toks = fatura_siparis_kopru_tokenler($val);
            $adaylar[] = ['k' => $k, 'tip' => $tipPuan($k), 'tok' => count($toks), 'len' => strlen($val)];
        }
        if (!$adaylar) return null;
        usort($adaylar, static fn(array $a, array $b): int => ($b['tip'] <=> $a['tip']) ?: ($b['tok'] <=> $a['tok']) ?: ($b['len'] <=> $a['len']));
        if (count($adaylar) > 1 && $adaylar[0]['tip'] === $adaylar[1]['tip'] && $adaylar[0]['tok'] === $adaylar[1]['tok'] && $adaylar[0]['len'] === $adaylar[1]['len']) {
            return null;
        }
        return $adaylar[0];
    };

    $kapsamSec = static function (string $alan) use ($kartlar, $haystackTok, $birlesik, $tipPuan): ?array {
        $adaylar = [];
        foreach ($kartlar as $k) {
            $val = fatura_siparis_kopru_norm((string)($k[$alan] ?? ''));
            if ($val === '') continue;
            $toks = fatura_siparis_kopru_tokenler($val);
            if (!$toks) continue;
            $hepsi = true;
            foreach ($toks as $t) {
                if (!isset($haystackTok[$t])) {
                    $hepsi = false;
                    break;
                }
            }
            if (!$hepsi) continue;
            $bitisik = str_contains(' ' . $birlesik . ' ', ' ' . $val . ' ') ? 1 : 0;
            $adaylar[] = [
                'k'       => $k,
                'tip'     => $tipPuan($k),
                'tok'     => count($toks),
                'len'     => strlen($val),
                'bitisik' => $bitisik,
            ];
        }
        if (!$adaylar) return null;
        usort($adaylar, static fn(array $a, array $b): int =>
            ($b['tip'] <=> $a['tip'])
            ?: ($b['tok'] <=> $a['tok'])
            ?: ($b['len'] <=> $a['len'])
            ?: ($b['bitisik'] <=> $a['bitisik'])
        );
        if (
            count($adaylar) > 1
            && $adaylar[0]['tip'] === $adaylar[1]['tip']
            && $adaylar[0]['tok'] === $adaylar[1]['tok']
            && $adaylar[0]['len'] === $adaylar[1]['len']
            && $adaylar[0]['bitisik'] === $adaylar[1]['bitisik']
        ) {
            return null;
        }
        return $adaylar[0];
    };

    $alanSec = static function (string $alan) use ($tamSec, $kapsamSec): ?array {
        $tam = $tamSec($alan);
        $kap = $kapsamSec($alan);
        if ($tam !== null && $kap !== null) {
            if ($kap['tip'] >= $tam['tip'] && $kap['tok'] > $tam['tok']) return $kap['k'];
            return $tam['k'];
        }
        if ($tam !== null) return $tam['k'];
        return $kap !== null ? $kap['k'] : null;
    };

    if (($hit = $alanSec('ingilizce_ad')) !== null) return $hit;
    return $alanSec('ad');
}

/**
 * Fatura tarihine göre TCMB döviz alış kurunu bulur (fail-soft; virgüllü, en çok 6 ondalık, sondaki sıfırlar kırpılmış).
 * TRY ya da kur yoksa '' döner.
 */
function fatura_siparis_kopru_kur_bul(PDO $pdo, string $pb, string $tarih): string
{
    $pb = strtoupper(trim($pb));
    if ($pb === '' || $pb === 'TRY') return '';
    if (!function_exists('doviz_hazir') && is_file(__DIR__ . '/doviz_core.php')) {
        require_once __DIR__ . '/doviz_core.php';
    }
    if (!function_exists('doviz_hazir') || !function_exists('doviz_kur_bul')) return '';
    try {
        if (!doviz_hazir($pdo)) return '';
        $r = doviz_kur_bul($pdo, $pb, $tarih, 'doviz_alis', false);
        if (empty($r['ok'])) return '';
        $kn = trim((string)($r['kur_nokta'] ?? ''));
        if ($kn === '' || !is_numeric($kn)) return '';
        $kirp = rtrim(rtrim($kn, '0'), '.');
        return str_replace('.', ',', $kirp);
    } catch (Throwable $e) {
        return '';
    }
}

/**
 * OGL veya Frugro invoice verisini `satis_ihracat` form ön-dolum dizisine çevirir.
 * @return array{ok:bool,veri?:array<string,mixed>,mevcut?:array{fatura_id:int,belge_no:string,fatura_no:string},uyari?:string}
 */
function fatura_siparis_kopru_on_doldur(PDO $pdo, string $kanal, int $sid): array
{
    if (!in_array($kanal, ['ogl', 'frugro'], true) || $sid <= 0) {
        return ['ok' => false, 'uyari' => 'Geçersiz aktarım kaynağı.'];
    }
    if (!fatura_siparis_kopru_fatura_yukle() || !fatura_hazir($pdo)) {
        return ['ok' => false, 'uyari' => 'Fatura tabloları kurulu değil.'];
    }

    $mevcut = fatura_siparis_kopru_bag_oku($pdo, $kanal, $sid);
    if ($mevcut !== null) {
        return [
            'ok'     => false,
            'mevcut' => $mevcut,
            'uyari'  => 'Bu sevkiyat için zaten geçerli ihracat faturası var: ' . $mevcut['belge_no']
                . ($mevcut['fatura_no'] !== '' ? ' (' . $mevcut['fatura_no'] . ')' : '') . '.',
        ];
    }

    $paket = fatura_tanimlar_paket($pdo);
    $tanimIdBul = static function (string $tur, string $kod) use ($paket): string {
        $kodU = strtoupper(trim($kod));
        if ($kodU !== '') {
            foreach ($paket[$tur] ?? [] as $t) {
                if (strtoupper((string)($t['kod'] ?? '')) === $kodU) return (string)$t['id'];
            }
        }
        return '';
    };
    $istisnaId = $tanimIdBul('istisna', '301');
    if ($istisnaId === '' && !empty($paket['istisna'])) {
        foreach ($paket['istisna'] as $t) {
            if (!empty($t['varsayilan'])) { $istisnaId = (string)$t['id']; break; }
        }
        if ($istisnaId === '') $istisnaId = (string)$paket['istisna'][0]['id'];
    }
    $ihracatNot = '';
    foreach ($paket['sablon'] ?? [] as $sb) {
        if ((string)($sb['belge_turu'] ?? '') === 'satis_ihracat' && trim((string)($sb['metin'] ?? '')) !== '') {
            $ihracatNot = trim((string)$sb['metin']);
            break;
        }
    }

    $aktifCari = static function (int $cid) use ($pdo): int {
        if ($cid <= 0 || !function_exists('cari_hazir') || !cari_hazir($pdo)) return 0;
        $ck = cari_kart_oku($pdo, $cid);
        return ($ck !== null && (int)($ck['aktif'] ?? 0) === 1) ? (int)$ck['id'] : 0;
    };
    $kgBicim = static fn(float|int $kg): string => $kg > 0 ? stok_miktar_bicim((int)round((float)$kg * 1000), 'kg') : '';
    $kartlar = stok_hazir($pdo) ? stok_kart_secenekleri($pdo) : [];
    $notlar = [];

    if ($kanal === 'ogl') {
        if (!function_exists('siparis_sema_hazir') && is_file(__DIR__ . '/siparis_core.php')) {
            require_once __DIR__ . '/siparis_core.php';
        }
        if (!function_exists('siparis_inv_varsayilan') && is_file(__DIR__ . '/siparis_invoice.php')) {
            require_once __DIR__ . '/siparis_invoice.php';
        }
        if (!function_exists('siparis_beyan_parti_haritasi') && is_file(__DIR__ . '/siparis_beyan.php')) {
            require_once __DIR__ . '/siparis_beyan.php';
        }
        if (!function_exists('siparis_sema_hazir') || !siparis_sema_hazir($pdo)) {
            return ['ok' => false, 'uyari' => 'OGL Siparişler tabloları kurulu değil.'];
        }
        $sev = siparis_sevkiyat($pdo, $sid);
        if ($sev === null || !siparis_gorunur($sev)) {
            return ['ok' => false, 'uyari' => 'OGL sevkiyatı bulunamadı ya da aktif deponuzda görünmüyor.'];
        }
        $vs = siparis_inv_varsayilan($pdo, $sev);
        $girdi = (array)($vs['girdi'] ?? []);
        $ozet = (array)($vs['ozet'] ?? []);
        $ayar = siparis_inv_ayar_oku($pdo);
        $ozetE = siparis_inv_ozet_etkin($girdi, $ozet);
        $kalemler = siparis_kalemler($pdo, $sid);

        $faturaNo = trim((string)($girdi['no'] ?? ''));
        $tarih = (string)(siparis_tarih_coz(is_scalar($girdi['tarih'] ?? null) ? (string)$girdi['tarih'] : null) ?? date('Y-m-d'));
        $pb = 'EUR';
        $kur = fatura_siparis_kopru_kur_bul($pdo, $pb, $tarih);

        $bagCari = function_exists('siparis_cari_bag_oku') ? siparis_cari_bag_oku($pdo) : 0;
        $cariId = $aktifCari($bagCari);
        if ($cariId <= 0) {
            $notlar[] = 'Cari eşleşmesi yapılmamış — Ayarlardan bağlayın ya da listeden seçin.';
        }

        $inco = siparis_inv_incoterm_kodu((string)($ayar['teslim'] ?? ''));
        if ($inco === '') $inco = siparis_inv_incoterm_kodu((string)($ozetE['incoterms_pkl'] ?? $sev['incoterm'] ?? ''));
        $teslimId = $tanimIdBul('teslim', $inco);

        $partiNo = '';
        if (function_exists('siparis_beyan_parti_haritasi')) {
            try {
                $ph = siparis_beyan_parti_haritasi($pdo, [$sid]);
                $partiNo = trim((string)($ph[$sid]['parti'] ?? ''));
            } catch (Throwable $e) {
                $partiNo = '';
            }
        }

        $netKg = (float)($ozetE['net_kg'] ?? 0);
        $brutKg = (float)($ozetE['brut_kg'] ?? 0);
        $koli = (int)($ozetE['koli'] ?? 0);
        $netKgStr = $kgBicim($netKg);
        $brutKgStr = $kgBicim($brutKg);
        $kapStr = $koli > 0 ? (string)$koli : '';

        $fiyat = siparis_inv_ondalik_coz($girdi['fiyat'] ?? '', false);
        $fiyatStr = ($fiyat !== null && $fiyat > 0) ? stok_fiyat_bicim((int)round($fiyat * 10000)) : '';
        $isk = is_numeric($girdi['iskonto'] ?? null) ? (float)$girdi['iskonto'] : (siparis_inv_ondalik_coz($girdi['iskonto'] ?? '', false) ?? 0.0);
        $iskStr = $isk > 0 ? fatura_bp_bicim((int)round($isk * 100)) : '';

        $metinler = [trim((string)($ozetE['aciklama'] ?? ''))];
        foreach ($kalemler as $kl) {
            $u = trim((string)($kl['urun'] ?? ''));
            $c = trim((string)($kl['cesit'] ?? ''));
            $a = trim((string)($kl['aciklama'] ?? ''));
            if ($a !== '') $metinler[] = $a;
            if ($u !== '' && $c !== '') $metinler[] = $u . ' ' . $c;
            if ($u !== '') $metinler[] = $u;
            if ($c !== '') $metinler[] = $c;
        }
        $eslesen = fatura_siparis_kopru_urun_eslestir($kartlar, $metinler);
        $kartId = null;
        $birim = 'kg';
        $urunAdi = trim((string)($ozetE['aciklama'] ?? '')) ?: 'İhracat Ürünü';
        $gtip = '';
        if ($eslesen !== null) {
            $gtip = (string)($eslesen['gtip'] ?? '');
            if ((string)($eslesen['birim'] ?? '') === 'kg') {
                $kartId = (int)$eslesen['id'];
                $urunAdi = (string)$eslesen['ad'];
                $birim = '';
            } else {
                $notlar[] = 'Eşleşen stok kartı (' . $eslesen['kod'] . ') ' . $eslesen['birim'] . ' biriminde; OGL faturası kg bazlı olduğundan miktar/birimi kontrol edip stok kartını seçin.';
            }
        }

        $aciklama = 'OGL PO ' . trim((string)($sev['order_ref'] ?? ''))
            . ($faturaNo !== '' ? ' · Invoice ' . $faturaNo : '')
            . ($ihracatNot !== '' ? "\n" . $ihracatNot : '');

        $veri = [
            'tur'          => 'satis_ihracat',
            'fatura_no'    => $faturaNo,
            'tarih'        => $tarih,
            'cari_id'      => $cariId,
            'para_birimi'  => $pb,
            'kur'          => $kur,
            'stok_etkisi'  => 1,
            'istisna_id'   => $istisnaId,
            'teslim_id'    => $teslimId,
            'plaka'        => trim((string)($ozetE['plaka'] ?? $sev['plakalar'] ?? '')),
            'sofor_adi'    => trim((string)($sev['sofor_adi'] ?? '')),
            'beyanname_no' => $partiNo,
            'brut_kg'      => $brutKgStr,
            'net_kg'       => $netKgStr,
            'kap_adedi'    => $kapStr,
            'aciklama'     => $aciklama,
            'kopru_kanal'  => 'ogl',
            'kopru_id'     => $sid,
            'satirlar'     => [[
                'kart_id'       => $kartId,
                'urun_adi'      => $urunAdi,
                'miktar'        => $netKgStr,
                'birim'         => $birim,
                'birim_fiyat'   => $fiyatStr,
                'iskonto'       => $iskStr,
                'kdv_orani'     => '0',
                'gtip'          => $gtip,
                'satir_brut_kg' => $brutKgStr,
                'satir_net_kg'  => $netKgStr,
                'satir_kap'     => $kapStr,
            ]],
            'kaynak_bilgi' => 'OGL sevkiyatından (PO ' . trim((string)($sev['order_ref'] ?? ''))
                . ($faturaNo !== '' ? ' · ' . $faturaNo : '') . ') ön dolduruldu.'
                . ($notlar ? ' ' . implode(' ', $notlar) : ''),
        ];
        $sevDepo = trim((string)($sev['depo'] ?? ''));
        if ($sevDepo !== '' && stok_depo_secenek($sevDepo) !== null && depot_visible_to_user($sevDepo)) {
            $veri['depo'] = stok_depo_secenek($sevDepo);
        }
        return ['ok' => true, 'veri' => $veri];
    }

    // ── Frugro ──────────────────────────────────────────────────────────────
    if (!function_exists('frg_hazir') && is_file(__DIR__ . '/frugro_core.php')) {
        require_once __DIR__ . '/frugro_core.php';
    }
    if (!function_exists('frgi_varsayilan') && is_file(__DIR__ . '/frugro_invoice.php')) {
        require_once __DIR__ . '/frugro_invoice.php';
    }
    if (!function_exists('frg_hazir') || !frg_hazir($pdo)) {
        return ['ok' => false, 'uyari' => 'Frugro Siparişler tabloları kurulu değil.'];
    }
    $s = frg_getir($pdo, $sid);
    if ($s === null || !frg_gorunur($s)) {
        return ['ok' => false, 'uyari' => 'Frugro siparişi bulunamadı ya da aktif deponuzda görünmüyor.'];
    }
    $vs = frgi_varsayilan($pdo, $s);
    $girdi = (array)($vs['girdi'] ?? []);
    $ozet = (array)($vs['ozet'] ?? []);
    $kayitli = frgi_girdi_oku($pdo, $sid);
    $snap = is_array($kayitli['snap'] ?? null) ? (array)$kayitli['snap'] : null;
    $etkin = frgi_etkin($girdi, $ozet);

    $faturaNo = trim((string)($snap['no'] ?? $girdi['no'] ?? $s['fatura_no'] ?? ''));
    $tarihHam = (string)($snap['tarih'] ?? $girdi['tarih'] ?? '');
    $tarih = (string)(siparis_tarih_coz($tarihHam !== '' ? $tarihHam : null) ?? date('Y-m-d'));
    $pb = strtoupper(trim((string)($snap['para_birimi'] ?? $girdi['para_birimi'] ?? FRGI_PB_VARSAYILAN)));
    if (!in_array($pb, cari_para_birimleri(), true)) $pb = 'GBP';
    $kur = fatura_siparis_kopru_kur_bul($pdo, $pb, $tarih);

    $bagCari = function_exists('frgi_cari_bag_oku') ? frgi_cari_bag_oku($pdo) : 0;
    $cariId = $aktifCari($bagCari);
    if ($cariId <= 0) {
        $notlar[] = 'Cari eşleşmesi yapılmamış — Ayarlardan bağlayın ya da listeden seçin.';
    }

    $inco = strtoupper(trim((string)($snap['incoterm'] ?? $etkin['incoterm'] ?? $s['incoterm'] ?? '')));
    $teslimId = $tanimIdBul('teslim', $inco);

    $kutu = (int)($snap['kutu'] ?? $etkin['kutu'] ?? 0);
    $netKg = (int)($snap['net_kg'] ?? $etkin['net_kg'] ?? 0);
    $brutKg = (int)($snap['brut_kg'] ?? $etkin['brut_kg'] ?? 0);
    $netKgStr = $kgBicim($netKg);
    $brutKgStr = $kgBicim($brutKg);
    $kapStr = $kutu > 0 ? (string)$kutu : '';
    $kutuStr = $kutu > 0 ? stok_miktar_bicim($kutu * 1000, 'koli') : '';

    $fiyat = siparis_inv_ondalik_coz($snap['fiyat'] ?? $girdi['fiyat'] ?? '', false);
    $fiyatStr = ($fiyat !== null && $fiyat > 0) ? stok_fiyat_bicim((int)round($fiyat * 10000)) : '';

    $malTanimi = trim((string)($snap['aciklama'] ?? $etkin['aciklama'] ?? ''));
    $u = trim((string)($s['urun'] ?? ''));
    $c = trim((string)($s['cesit'] ?? ''));
    $metinler = array_values(array_filter([$malTanimi, ($u !== '' && $c !== '') ? $u . ' ' . $c : '', $u, $c], static fn(string $x): bool => $x !== ''));
    $eslesen = fatura_siparis_kopru_urun_eslestir($kartlar, $metinler);

    $kartId = null;
    $birim = 'koli';
    $urunAdi = $malTanimi !== '' ? $malTanimi : 'Frugro İhracat Ürünü';
    $gtip = '';
    if ($eslesen !== null) {
        $gtip = (string)($eslesen['gtip'] ?? '');
        $kBirim = (string)($eslesen['birim'] ?? '');
        if (in_array($kBirim, ['koli', 'kasa', 'adet', 'paket'], true)) {
            $kartId = (int)$eslesen['id'];
            $urunAdi = (string)$eslesen['ad'];
            $birim = $kBirim;
        } else {
            $notlar[] = 'Eşleşen stok kartı ' . ($kBirim !== '' ? $kBirim : 'kg') . ' biriminde; Frugro faturası kutu bazlı olduğundan miktar/birimi kontrol edip stok kartını seçin.';
        }
    }

    $aciklama = 'Frugro PO ' . trim((string)($s['po_no'] ?? ''))
        . ($faturaNo !== '' ? ' · Invoice ' . $faturaNo : '')
        . ($ihracatNot !== '' ? "\n" . $ihracatNot : '');

    $veri = [
        'tur'          => 'satis_ihracat',
        'fatura_no'    => $faturaNo,
        'tarih'        => $tarih,
        'cari_id'      => $cariId,
        'para_birimi'  => $pb,
        'kur'          => $kur,
        'stok_etkisi'  => 1,
        'istisna_id'   => $istisnaId,
        'teslim_id'    => $teslimId,
        'teslim_yeri'  => trim((string)($s['giris_limani'] ?? '')),
        'plaka'        => trim((string)($snap['plaka'] ?? $etkin['plaka'] ?? $s['plaka'] ?? '')),
        'sofor_adi'    => trim((string)($s['sofor_adi'] ?? '')),
        'beyanname_no' => trim((string)($s['parti_no'] ?? '')),
        'brut_kg'      => $brutKgStr,
        'net_kg'       => $netKgStr,
        'kap_adedi'    => $kapStr,
        'aciklama'     => $aciklama,
        'kopru_kanal'  => 'frugro',
        'kopru_id'     => $sid,
        'satirlar'     => [[
            'kart_id'       => $kartId,
            'urun_adi'      => $urunAdi,
            'miktar'        => $kutuStr,
            'birim'         => $birim,
            'birim_fiyat'   => $fiyatStr,
            'iskonto'       => '',
            'kdv_orani'     => '0',
            'gtip'          => $gtip,
            'satir_brut_kg' => $brutKgStr,
            'satir_net_kg'  => $netKgStr,
            'satir_kap'     => $kapStr,
        ]],
        'kaynak_bilgi' => 'Frugro siparişinden (PO ' . trim((string)($s['po_no'] ?? ''))
            . ($faturaNo !== '' ? ' · ' . $faturaNo : '') . ') ön dolduruldu.'
            . ($notlar ? ' ' . implode(' ', $notlar) : ''),
    ];
    $frgDepo = trim((string)($s['depo'] ?? ''));
    if ($frgDepo !== '' && stok_depo_secenek($frgDepo) !== null && depot_visible_to_user($frgDepo)) {
        $veri['depo'] = stok_depo_secenek($frgDepo);
    }
    return ['ok' => true, 'veri' => $veri];
}

/**
 * OGL / Frugro Invoice ekranındaki "İhracat Faturasına Aktar" (ya da mevcut faturaya git) düğme HTML'i.
 * Yetkisiz kullanıcıda veya Fatura tabloları kurulu değilken '' döner (fail-soft).
 */
function fatura_siparis_kopru_buton_html(PDO $pdo, string $kanal, int $sid): string
{
    if (!in_array($kanal, ['ogl', 'frugro'], true) || $sid <= 0) return '';
    if (!fatura_siparis_kopru_yetkili()) return '';
    if (!fatura_siparis_kopru_fatura_yukle()) return '';
    try {
        if (!fatura_hazir($pdo)) return '';
    } catch (Throwable $e) {
        return '';
    }
    $bag = fatura_siparis_kopru_bag_oku($pdo, $kanal, $sid);
    if ($bag !== null) {
        $et = $bag['fatura_no'] !== '' ? $bag['fatura_no'] : $bag['belge_no'];
        return '<a class="btn" href="satis_faturalari.php?id=' . (int)$bag['fatura_id'] . '">✓ İhracat Faturası: ' . h($et) . '</a>';
    }
    $param = $kanal === 'ogl' ? 'kaynak_ogl' : 'kaynak_frugro';
    return '<a class="btn btn-primary" href="satis_faturalari.php?yeni=1&amp;tur=satis_ihracat&amp;' . $param . '=' . $sid . '">📤 İhracat Faturasına Aktar →</a>';
}
