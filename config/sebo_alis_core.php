<?php
// =========================================================
// config/sebo_alis_core.php — SEBO köprüsü: ALIŞ FATURASI aynası (include-only; yalnız fonksiyon bildirir)
//
// SEBO ALISFATURASI / ALISFATURADETAY → sebo_alis_faturalari / sebo_alis_fatura_detaylari (salt okunur ikiz). İhracat faturası
// aynasının (sebo_fatura_core) aynı deseni.
// 1) Köprü ucu eylemleri (sebo_kopru_istek dağıtır): alis · alis_sil · alis_tam_bitti.
//    İlerleme noktası (son işlenen GUNCE.REF, BELGE_TIPI 'AF') sitede: sebo_sync_state['alis'].son_ref.
// 2) Ekran (sebo_alis_faturalari.php): liste + süzgeç + toplamlar · tek fatura ayrıntısı (satırlar + tutarlılık).
// SEBO değerleri OLDUĞU GİBİ saklanır (yalnız kırpma; büyük harf dönüşümü YOK). v751: alış faturasında şoför / plaka / navlun / notlar gibi ek
// alanlar da gelir (sebo_alis_ek_normal; ajan 1.31.0 + migrate.php kolonları); şoförün TC'si hiç gelmez, gelse de alınmaz.
// Aynı çekirdek STOK GİRİŞ FİŞİ aynasını da tutar ($tur = 'stok_giris': STOKGIRISFISI/DETAY → sebo_stok_giris_fisleri/_detaylari,
// GUNCE 'SG', eylemler stok_giris · stok_giris_sil · stok_giris_tam_bitti); SEBO'da iki belge AYNI kolon ve toplam kurallarını taşır.
// v658: SATIŞ FATURASI da aynı çekirdekte ($tur = 'satis': SATISFATURASI/DETAY → sebo_satis_faturalari/_fatura_detaylari, GUNCE 'SF',
// eylemler satis · satis_sil · satis_tam_bitti); ilk ödeme alanı satışta "ilk tahsilat"tır.
// Firebird'e BAĞLANMAZ, SEBO'ya hiçbir şey yazmaz. Ayrıntı: docs/SEBO_ALIS_FATURA.md · docs/SEBO_MUHASEBE_AYNA.md
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

require_once __DIR__ . '/sebo_palet_core.php';   // ortak doğrulayıcılar + kart çözümü

const SEBO_ALIS_ISTEK_AZAMI = 500;    // tek istekte en çok fatura (ajan 250'lik sayfa gönderir)
const SEBO_ALIS_DETAY_AZAMI = 500;    // bir faturada en çok satır (SEBO kopyasında en çok 20)
const SEBO_ALIS_SAYFA = 100;          // ekranda sayfa başına fatura

/** SEBO ALISFATURASI.FATURA_TIPI → ekran adı (SEBO listesindeki "F.Tipi"). Gerçek kopyada 1 = KAĞIT (616), 2 = e-fatura profili (3). */
const SEBO_ALIS_FATURA_TIPLERI = [1 => 'KAĞIT', 2 => 'E-FATURA'];

/**
 * Bu çekirdeğin tuttuğu iki belge türü: tablo adları, ilerleme kapsamı, sayfa (kapı slug'ı) ve ekran adları.
 * @return array{baslik:string,detay:string,kapsam:string,sayfa:string,ad:string,ad_cogul:string,baslik_ad:string}
 */
function sebo_alis_tur(string $tur): array
{
    return match ($tur) {
        'alis' => ['baslik' => 'sebo_alis_faturalari', 'detay' => 'sebo_alis_fatura_detaylari', 'kapsam' => 'alis', 'sayfa' => 'sebo_alis_faturalari',
                   'ad' => 'alış faturası', 'ad_cogul' => 'alış faturaları', 'baslik_ad' => 'SEBO Alış Faturaları'],
        'stok_giris' => ['baslik' => 'sebo_stok_giris_fisleri', 'detay' => 'sebo_stok_giris_detaylari', 'kapsam' => 'stok_giris', 'sayfa' => 'sebo_stok_giris_fisleri',
                   'ad' => 'stok giriş fişi', 'ad_cogul' => 'stok giriş fişleri', 'baslik_ad' => 'SEBO Stok Giriş Fişleri'],
        'satis' => ['baslik' => 'sebo_satis_faturalari', 'detay' => 'sebo_satis_fatura_detaylari', 'kapsam' => 'satis', 'sayfa' => 'sebo_satis_faturalari',
                   'ad' => 'satış faturası', 'ad_cogul' => 'satış faturaları', 'baslik_ad' => 'SEBO Satış Faturaları'],
        default => throw new InvalidArgumentException('Bilinmeyen tür: ' . $tur),
    };
}

/** Tür için ayna tabloları kurulu mu. */
function sebo_alis_tur_hazir(PDO $pdo, string $tur): bool
{
    return match ($tur) { 'stok_giris' => sebo_stok_giris_hazir($pdo), 'satis' => sebo_satis_hazir($pdo), default => sebo_alis_hazir($pdo) };
}

/** Sayfa kapısı: yönetici ya da Roller'de muhasebe.sebo_alis_faturalari.read / sebo_stok_giris_fisleri.read (varsayılan KAPALI). */
function sebo_alis_can(string $tur = 'alis'): bool
{
    return function_exists('muhasebe_sayfa_can') && muhasebe_sayfa_can(sebo_alis_tur($tur)['sayfa']);
}

/** Başlık kolonları (ayna tablosundaki sırayla; sebo_ref hariç). */
function sebo_alis_kolonlar(): array
{
    return ['tarih', 'belge_no', 'sayfa', 'cari_ref', 'fatura_tipi', 'e_fatura_ref', 'e_profil', 'e_belgetipi', 'irsaliye_no', 'irsaliye_tarihi',
            'burut_toplam', 'indirim_toplami', 'ara_toplam', 'rusum_toplami', 'matrah_toplami', 'kdv_toplami', 'kdv_tev_toplami', 'net_toplam',
            'fatura_toplami', 'belge_toplami', 'ilk_tahsilat', 'tahsil_kasa_ref', 'tahsil_pos_ref', 'doviz_kuru', 'aciklama', 'depo_ref', 'sube_ref',
            'iade', 'iade_belge_no', 'iade_belge_tarihi', 'vade', 'user_name', 'user_act', 'user_time', 'iptal', 'ozet_hash'];
}

/** Detay kolonları. */
function sebo_alis_detay_kolonlar(): array
{
    return ['sebo_ref', 'belge_ref', 'satir_no', 'stok_ref', 'mustahsil_ref', 'kap_ref', 'adet', 'birim_ref', 'birim_kodu', 'miktar', 'brm_carpan',
            'ilk_fiyat', 'fiyat', 'indirim_orani1', 'indirim_orani2', 'indirim_orani3', 'indirim_tutari1', 'indirim_tutari2', 'indirim_tutari3',
            'rusum_orani', 'rusum_tutari', 'kdv_orani', 'kdv_tutari', 'kdv_tev_orani', 'kdv_tev_tutari', 'burut_tutar', 'net_tutar',
            'marka', 'parti_no', 'aciklama', 'gtn'];
}

/** Detay satırının sayısal kolonları (ajan sözleşmesinde sayı olarak gelir). */
function sebo_alis_detay_sayilar(): array
{
    return ['adet', 'miktar', 'brm_carpan', 'ilk_fiyat', 'fiyat', 'indirim_orani1', 'indirim_orani2', 'indirim_orani3', 'indirim_tutari1',
            'indirim_tutari2', 'indirim_tutari3', 'rusum_orani', 'rusum_tutari', 'kdv_orani', 'kdv_tutari', 'kdv_tev_orani', 'kdv_tev_tutari',
            'burut_tutar', 'net_tutar'];
}

/**
 * Ajandan gelen başlık + detay satırını doğrular.
 * @return array{baslik:array<string,mixed>,detay:list<array<string,mixed>>}
 * @throws InvalidArgumentException
 */
function sebo_alis_satir_normal(mixed $s): array
{
    if (!is_array($s)) throw new InvalidArgumentException('Alış faturası satırı nesne olmalı.');
    $ref = sebo_palet_tamsayi($s['ref'] ?? null, 'ref', false);
    if ($ref <= 0) throw new InvalidArgumentException('ref pozitif olmalı.');
    $userAct = sebo_palet_metin($s['user_act'] ?? null, 20, 'user_act');
    $sayi = static fn(string $k): ?string => sebo_palet_sayi($s[$k] ?? null, $k);
    $tam = static fn(string $k): ?int => sebo_palet_tamsayi($s[$k] ?? null, $k);
    $metin = static fn(string $k, int $uz): string => sebo_palet_metin($s[$k] ?? null, $uz, $k);
    $gun = static fn(string $k): ?string => sebo_palet_tarih($s[$k] ?? null, $k, false);
    $b = [
        'sebo_ref'          => $ref,
        'tarih'             => $gun('tarih'),
        'belge_no'          => $tam('belge_no'),
        'sayfa'             => $tam('sayfa'),
        'cari_ref'          => $tam('cari_ref'),
        'fatura_tipi'       => $tam('fatura_tipi'),
        'e_fatura_ref'      => $tam('e_fatura_ref'),
        'e_profil'          => $metin('e_profil', 30),
        'e_belgetipi'       => $metin('e_belgetipi', 30),
        'irsaliye_no'       => $metin('irsaliye_no', 50),
        'irsaliye_tarihi'   => $gun('irsaliye_tarihi'),
        'burut_toplam'      => $sayi('burut_toplam'),
        'indirim_toplami'   => $sayi('indirim_toplami'),
        'ara_toplam'        => $sayi('ara_toplam'),
        'rusum_toplami'     => $sayi('rusum_toplami'),
        'matrah_toplami'    => $sayi('matrah_toplami'),
        'kdv_toplami'       => $sayi('kdv_toplami'),
        'kdv_tev_toplami'   => $sayi('kdv_tev_toplami'),
        'net_toplam'        => $sayi('net_toplam'),
        'fatura_toplami'    => $sayi('fatura_toplami'),
        'belge_toplami'     => $sayi('belge_toplami'),
        'ilk_tahsilat'      => $sayi('ilk_tahsilat'),
        'tahsil_kasa_ref'   => $tam('tahsil_kasa_ref'),
        'tahsil_pos_ref'    => $tam('tahsil_pos_ref'),
        'doviz_kuru'        => $sayi('doviz_kuru'),
        'aciklama'          => $metin('aciklama', 100),
        'depo_ref'          => $tam('depo_ref'),
        'sube_ref'          => $tam('sube_ref'),
        'iade'              => (int)($tam('iade') ?? 0) !== 0 ? 1 : 0,
        'iade_belge_no'     => $metin('iade_belge_no', 16),
        'iade_belge_tarihi' => $gun('iade_belge_tarihi'),
        'vade'              => $gun('vade'),
        'user_name'         => $metin('user_name', 20),
        'user_act'          => $userAct,
        'user_time'         => sebo_palet_tarih($s['user_time'] ?? null, 'user_time', true),
        'iptal'             => sebo_palet_iptal_mi($userAct) ? 1 : 0,
    ];
    $detay = $s['detay'] ?? [];
    if (!is_array($detay) || count($detay) > SEBO_ALIS_DETAY_AZAMI) throw new InvalidArgumentException('detay listesi geçersiz.');
    $d = [];
    foreach ($detay as $x) {
        if (!is_array($x)) throw new InvalidArgumentException('Detay satırı nesne olmalı.');
        $dref = sebo_palet_tamsayi($x['ref'] ?? null, 'detay.ref', false);
        if ($dref <= 0) throw new InvalidArgumentException('detay.ref pozitif olmalı.');
        $dt = static fn(string $k): ?int => sebo_palet_tamsayi($x[$k] ?? null, "detay.$k");
        $dm = static fn(string $k, int $uz): string => sebo_palet_metin($x[$k] ?? null, $uz, "detay.$k");
        $satir = ['sebo_ref' => $dref, 'belge_ref' => $ref, 'satir_no' => $dt('satir_no'), 'stok_ref' => $dt('stok_ref'), 'mustahsil_ref' => $dt('mustahsil_ref'),
                  'kap_ref' => $dt('kap_ref'), 'birim_ref' => $dt('birim_ref'), 'birim_kodu' => $dm('birim_kodu', 10)];
        foreach (sebo_alis_detay_sayilar() as $k) $satir[$k] = sebo_palet_sayi($x[$k] ?? null, "detay.$k");
        $satir += ['marka' => $dm('marka', 30), 'parti_no' => $dm('parti_no', 15), 'aciklama' => $dm('aciklama', 60), 'gtn' => $dm('gtn', 20)];
        $d[$dref] = array_merge(array_fill_keys(sebo_alis_detay_kolonlar(), null), $satir);
    }
    ksort($d);
    $d = array_values($d);
    $b['ozet_hash'] = sha1((string)json_encode([$b, $d], JSON_UNESCAPED_UNICODE));
    return ['baslik' => $b, 'detay' => $d];
}

/**
 * Alış faturasının ek alanları (yalnız $tur 'alis' ve kolonlar kuruluyken). Yalnız ajanın GÖNDERDİĞİ anahtarlar döner; gelmeyen alan
 * "okunamadı" demektir, kayıtlı değer korunur. Bozuk değer faturayı durdurmaz, o alan atlanır. Tanınmayan anahtar (ör. sofor_tc) alınmaz.
 * @param array<string,string> $kolonlar kolon → DDL tanımı @return array<string,mixed>
 */
function sebo_alis_ek_normal(mixed $s, array $kolonlar): array
{
    $o = [];
    if (!is_array($s)) return $o;
    foreach ($kolonlar as $k => $tanim) {
        if (!array_key_exists($k, $s)) continue;
        try {
            if (str_starts_with($tanim, 'BIGINT')) $o[$k] = sebo_palet_tamsayi($s[$k], $k) ?? 0;
            elseif (str_starts_with($tanim, 'DECIMAL')) $o[$k] = sebo_palet_sayi($s[$k], $k) ?? '0';
            else $o[$k] = sebo_palet_metin($s[$k], preg_match('/\((\d+)\)/', $tanim, $m) ? (int)$m[1] : 2000, $k);
        } catch (InvalidArgumentException $e) { /* bu alan alınmaz */ }
    }
    return $o;
}

// ---------------------------------------------------------------------------
// Köprü ucu eylemleri
// ---------------------------------------------------------------------------

/** İlerleme noktası (son işlenen GUNCE.REF, 'AF' / 'SG'); hiç tam okuma bitmemişse ya da ayna kurulu değilse null. */
function sebo_alis_gunce_konum(PDO $pdo, string $tur = 'alis'): ?int
{
    if (!sebo_alis_tur_hazir($pdo, $tur)) return null;
    $st = $pdo->prepare('SELECT son_ref FROM sebo_sync_state WHERE kapsam = ?');
    $st->execute([sebo_alis_tur($tur)['kapsam']]);
    $v = $st->fetchColumn();
    return ($v === false || $v === null) ? null : (int)$v;
}

/** İlerleme noktasını yazar (yalnız İLERİ; geri gitmez). */
function sebo_alis_gunce_yaz(PDO $pdo, int $gunceRef, bool $tam, string $ozet, string $tur = 'alis'): void
{
    $t = sebo_alis_tur($tur);
    $kapsam = $t['kapsam'];
    $simdi = date('Y-m-d H:i:s');
    $kayit = (int)$pdo->query("SELECT COUNT(*) FROM {$t['baslik']} WHERE silindi = 0")->fetchColumn();
    $st = $pdo->prepare('UPDATE sebo_sync_state SET son_ref = CASE WHEN son_ref IS NULL OR son_ref < ? THEN ? ELSE son_ref END, son_damga = ?, kayit_say = ?, ozet = ?, guncelleme = ?'
        . ($tam ? ', son_uzlastirma = ?' : '') . ' WHERE kapsam = ?');
    $st->execute($tam ? [$gunceRef, $gunceRef, $simdi, $kayit, $ozet, $simdi, $simdi, $kapsam] : [$gunceRef, $gunceRef, $simdi, $kayit, $ozet, $simdi, $kapsam]);
    if ($st->rowCount() === 0) {
        $pdo->prepare('INSERT INTO sebo_sync_state (kapsam, son_ref, son_damga, son_uzlastirma, kayit_say, ozet, guncelleme) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$kapsam, $gunceRef, $simdi, $tam ? $simdi : null, $kayit, $ozet, $simdi]);
    }
}

/** @throws InvalidArgumentException */
function sebo_alis_kurulu(PDO $pdo, string $tur = 'alis'): void
{
    if (!sebo_alis_tur_hazir($pdo, $tur)) throw new InvalidArgumentException($tur . '_kurulum: ' . sebo_alis_tur($tur)['ad'] . ' ayna tabloları kurulu değil (migrate.php › SEBO Köprüsü).');
}

/** Eylem `alis` / `stok_giris`: {satirlar:[…], tam_kimlik?:string, gunce_ref?:int (artımlı turda işlenen son GUNCE.REF)} */
function sebo_kopru_alis(PDO $pdo, array $veri, string $tur = 'alis'): array
{
    sebo_alis_kurulu($pdo, $tur);
    $t = sebo_alis_tur($tur);
    $satirlar = $veri['satirlar'] ?? null;
    if (!is_array($satirlar) || count($satirlar) > SEBO_ALIS_ISTEK_AZAMI) throw new InvalidArgumentException('satirlar listesi yok ya da çok uzun.');
    $tamKimlik = sebo_palet_metin($veri['tam_kimlik'] ?? null, 40, 'tam_kimlik');
    if ($tamKimlik !== '' && !preg_match('/^[A-Za-z0-9_-]{8,40}$/', $tamKimlik)) throw new InvalidArgumentException('tam_kimlik geçersiz.');
    $gunce = isset($veri['gunce_ref']) ? sebo_palet_tamsayi($veri['gunce_ref'], 'gunce_ref') : null;

    $normal = [];
    $ekKol = match (true) { $tur === 'alis' && sebo_alis_ek_hazir($pdo) => sebo_alis_ek_kolonlar(), $tur === 'satis' && sebo_satis_ek_hazir($pdo) => sebo_satis_ek_kolonlar(), default => [] };
    foreach ($satirlar as $s) {
        $n = sebo_alis_satir_normal($s);
        $n['ek'] = $n['ek_detay'] = [];
        if ($ekKol) {
            $n['ek'] = sebo_alis_ek_normal($s, $ekKol[$t['baslik']]);
            foreach ($s['detay'] ?? [] as $x) if ($e = sebo_alis_ek_normal($x, $ekKol[$t['detay']])) $n['ek_detay'][(int)$x['ref']] = $e;
            ksort($n['ek_detay']);
            // Özete yalnız gelen ek alan girer: kolonlar kurulduktan sonraki ilk tam okumada bütün faturalar tazelenir, eski ajanda özet değişmez.
            if ($n['ek'] || $n['ek_detay']) $n['baslik']['ozet_hash'] = sha1($n['baslik']['ozet_hash'] . json_encode([$n['ek'], $n['ek_detay']], JSON_UNESCAPED_UNICODE));
        }
        $normal[$n['baslik']['sebo_ref']] = $n;
    }
    $mevcut = [];
    foreach (array_chunk(array_keys($normal), 500) as $parca) {
        $st = $pdo->prepare("SELECT id, sebo_ref, ozet_hash, silindi FROM {$t['baslik']} WHERE sebo_ref IN (" . implode(',', array_fill(0, count($parca), '?')) . ')');
        $st->execute($parca);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $mevcut[(int)$r['sebo_ref']] = $r;
    }
    $kol = sebo_alis_kolonlar();
    $dkol = sebo_alis_detay_kolonlar();
    $simdi = date('Y-m-d H:i:s');
    $yeni = $degisen = $ayni = 0;
    $pdo->beginTransaction();
    $ins = $pdo->prepare("INSERT INTO {$t['baslik']} (sebo_ref, " . implode(', ', $kol) . ', tam_kimlik, silindi, ilk_gorulme, son_gorulme, degisme) VALUES (?, '
        . implode(', ', array_fill(0, count($kol), '?')) . ', ?, 0, ?, ?, ?)');
    $upd = $pdo->prepare("UPDATE {$t['baslik']} SET " . implode(' = ?, ', $kol) . ' = ?, tam_kimlik = CASE WHEN ? = \'\' THEN tam_kimlik ELSE ? END, silindi = 0, son_gorulme = ?, degisme = ? WHERE id = ?');
    $gor = $pdo->prepare("UPDATE {$t['baslik']} SET tam_kimlik = CASE WHEN ? = '' THEN tam_kimlik ELSE ? END, son_gorulme = ? WHERE id = ?");
    $dsil = $pdo->prepare("DELETE FROM {$t['detay']} WHERE belge_ref = ?");
    $dsilRef = $pdo->prepare("DELETE FROM {$t['detay']} WHERE sebo_ref = ?");
    $dins = $pdo->prepare("INSERT INTO {$t['detay']} (" . implode(', ', $dkol) . ') VALUES (' . implode(', ', array_fill(0, count($dkol), '?')) . ')');
    foreach ($normal as $ref => $n) {
        $b = $n['baslik'];
        $deg = array_map(static fn(string $k) => $b[$k], $kol);
        $m = $mevcut[$ref] ?? null;
        if ($m !== null && (string)$m['ozet_hash'] === $b['ozet_hash'] && (int)$m['silindi'] === 0) {
            $gor->execute([$tamKimlik, $tamKimlik, $simdi, (int)$m['id']]);
            $ayni++;
            continue;
        }
        if ($m === null) { $ins->execute(array_merge([$ref], $deg, [$tamKimlik, $simdi, $simdi, $simdi])); $yeni++; }
        else { $upd->execute(array_merge($deg, [$tamKimlik, $tamKimlik, $simdi, $simdi, (int)$m['id']])); $degisen++; }
        if ($n['ek']) {
            $pdo->prepare("UPDATE {$t['baslik']} SET " . implode(' = ?, ', array_keys($n['ek'])) . ' = ? WHERE sebo_ref = ?')->execute([...array_values($n['ek']), $ref]);
        }
        $eskiEk = [];   // satırlar silinip yeniden yazılır: bu turda gelmeyen ek alanların kayıtlı değeri taşınır
        if ($ekKol) {
            $st = $pdo->prepare('SELECT sebo_ref, ' . implode(', ', array_keys($ekKol[$t['detay']])) . " FROM {$t['detay']} WHERE belge_ref = ?");
            $st->execute([$ref]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $dr = (int)$r['sebo_ref']; unset($r['sebo_ref']); $eskiEk[$dr] = array_filter($r, static fn($v): bool => $v !== null); }
        }
        $dsil->execute([$ref]);
        foreach ($n['detay'] as $d) {
            $dsilRef->execute([$d['sebo_ref']]);   // satır başka faturaya taşınmışsa eski aynası kalkar
            $dins->execute(array_map(static fn(string $k) => $d[$k], $dkol));
            $e = ($n['ek_detay'][$d['sebo_ref']] ?? []) + ($eskiEk[$d['sebo_ref']] ?? []);
            if ($e) $pdo->prepare("UPDATE {$t['detay']} SET " . implode(' = ?, ', array_keys($e)) . ' = ? WHERE sebo_ref = ?')->execute([...array_values($e), $d['sebo_ref']]);
        }
    }
    if ($gunce !== null) sebo_alis_gunce_yaz($pdo, $gunce, false, "artımlı: yeni $yeni · değişen $degisen · aynı $ayni", $tur);
    $pdo->commit();
    if ($tur === 'stok_giris') sebo_sg_tetik($pdo, 'stok_giris');   // v712: bizdeki Stok Giriş Fişleri
    elseif (function_exists('sebo_sg_tetik')) sebo_sg_tetik($pdo, $tur . '_fatura');   // bizdeki Alış / Satış Faturaları
    return ['yeni' => $yeni, 'degisen' => $degisen, 'ayni' => $ayni];
}

/** Eylem `alis_sil` / `stok_giris_sil`: {refler:[int…]} — SEBO'da artık olmayan belgeler silindi=1 (ayna satırı kalır). */
function sebo_kopru_alis_sil(PDO $pdo, array $veri, string $tur = 'alis'): array
{
    sebo_alis_kurulu($pdo, $tur);
    $t = sebo_alis_tur($tur);
    $refler = $veri['refler'] ?? null;
    if (!is_array($refler) || count($refler) > SEBO_KOPRU_SATIR_AZAMI) throw new InvalidArgumentException('refler listesi yok ya da çok uzun.');
    $refler = array_values(array_unique(array_map(static fn($r) => sebo_palet_tamsayi($r, 'ref', false), $refler)));
    $gunce = isset($veri['gunce_ref']) ? sebo_palet_tamsayi($veri['gunce_ref'], 'gunce_ref') : null;
    $simdi = date('Y-m-d H:i:s');
    $silinen = 0;
    $pdo->beginTransaction();
    foreach (array_chunk($refler, 500) as $parca) {
        $st = $pdo->prepare("UPDATE {$t['baslik']} SET silindi = 1, degisme = ? WHERE silindi = 0 AND sebo_ref IN (" . implode(',', array_fill(0, count($parca), '?')) . ')');
        $st->execute(array_merge([$simdi], $parca));
        $silinen += $st->rowCount();
    }
    if ($gunce !== null) sebo_alis_gunce_yaz($pdo, $gunce, false, "artımlı: SEBO'da silinen $silinen", $tur);
    $pdo->commit();
    if ($tur === 'stok_giris') sebo_sg_tetik($pdo, 'stok_giris');   // v712: bizdeki Stok Giriş Fişleri
    elseif (function_exists('sebo_sg_tetik')) sebo_sg_tetik($pdo, $tur . '_fatura');   // bizdeki Alış / Satış Faturaları
    return ['silinen' => $silinen];
}

/** Eylem `alis_tam_bitti` / `stok_giris_tam_bitti`: {tam_kimlik, gunce_ref, okunan} — sayılar tutarsa bu turda görülmeyenler silindi=1. */
function sebo_kopru_alis_tam_bitti(PDO $pdo, array $veri, string $tur = 'alis'): array
{
    sebo_alis_kurulu($pdo, $tur);
    $t = sebo_alis_tur($tur);
    $tamKimlik = sebo_palet_metin($veri['tam_kimlik'] ?? null, 40, 'tam_kimlik');
    if (!preg_match('/^[A-Za-z0-9_-]{8,40}$/', $tamKimlik)) throw new InvalidArgumentException('tam_kimlik geçersiz.');
    $gunce = sebo_palet_tamsayi($veri['gunce_ref'] ?? null, 'gunce_ref', false);
    $okunan = sebo_palet_tamsayi($veri['okunan'] ?? null, 'okunan', false);
    $gorulen = $pdo->prepare("SELECT COUNT(*) FROM {$t['baslik']} WHERE tam_kimlik = ?");
    $gorulen->execute([$tamKimlik]);
    $g = (int)$gorulen->fetchColumn();
    // Güvenlik: okunan sayı ile bu turda işaretlenen sayı tutmuyorsa (eksik parça) silme işaretlenmez.
    if ($g !== $okunan) throw new InvalidArgumentException("tam tur eksik: okunan $okunan, sitede görülen $g — silme işaretlenmedi.");
    $simdi = date('Y-m-d H:i:s');
    $pdo->beginTransaction();
    $st = $pdo->prepare("UPDATE {$t['baslik']} SET silindi = 1, degisme = ? WHERE silindi = 0 AND tam_kimlik <> ?");
    $st->execute([$simdi, $tamKimlik]);
    $silinen = $st->rowCount();
    sebo_alis_gunce_yaz($pdo, $gunce, true, "tam okuma: $okunan belge · silinen $silinen", $tur);
    $pdo->commit();
    if ($tur === 'stok_giris') sebo_sg_tetik($pdo, 'stok_giris');   // v712: bizdeki Stok Giriş Fişleri
    elseif (function_exists('sebo_sg_tetik')) sebo_sg_tetik($pdo, $tur . '_fatura');   // bizdeki Alış / Satış Faturaları
    return ['silinen' => $silinen, 'okunan' => $okunan];
}

// ---------------------------------------------------------------------------
// Ekran
// ---------------------------------------------------------------------------

/** @return array{bas:string,bit:string,belge:string,cari:string,tip:string,silinen:bool,sayfa:int} */
function sebo_alis_suzgec(array $get): array
{
    $tarih = static fn($v): string => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : '';
    $bas = $tarih($get['bas'] ?? null);
    $bit = $tarih($get['bit'] ?? null);
    if ($bas === '' && $bit === '') { $bit = date('Y-m-d'); $bas = date('Y-m-d', strtotime('-29 days')); }
    $metin = static fn($v, int $uz): string => is_string($v) ? mb_substr(trim($v), 0, $uz) : '';
    $tip = is_string($get['tip'] ?? null) && preg_match('/^\d{1,2}$/', (string)$get['tip']) ? (string)$get['tip'] : '';
    return [
        'bas' => $bas, 'bit' => $bit,
        'belge' => preg_replace('/\D+/', '', $metin($get['belge'] ?? null, 12)) ?? '',
        'cari' => $metin($get['cari'] ?? null, 60), 'tip' => $tip,
        'silinen' => !empty($get['silinen']), 'sayfa' => min(100000, max(1, (int)($get['sayfa'] ?? 1))),
    ];
}

/**
 * Liste: her fatura bir satır (satır sayısı ile). Toplamlar (TL; SEBO alış faturasında döviz kodu yok, gerçek kopyada kur hep 0):
 * brüt, indirim, matrah, rüsum, KDV, tevkifat, fatura toplamı, ödenecek, belge ödemesi. İptal ve SEBO'da silinen toplam DIŞI.
 * @return array{satirlar:list<array<string,mixed>>,toplam:array<string,float|int>,adet_baslik:int}
 */
function sebo_alis_liste(PDO $pdo, array $f, string $tur = 'alis'): array
{
    $t = sebo_alis_tur($tur);
    $w = []; $p = [];
    if ($f['belge'] !== '') { $w[] = 'h.belge_no = ?'; $p[] = (int)$f['belge']; }
    else {
        if ($f['bas'] !== '') { $w[] = 'h.tarih >= ?'; $p[] = $f['bas']; }
        if ($f['bit'] !== '') { $w[] = 'h.tarih <= ?'; $p[] = $f['bit']; }
    }
    if ($f['tip'] !== '') { $w[] = 'h.fatura_tipi = ?'; $p[] = (int)$f['tip']; }
    if ($f['cari'] !== '') {
        $w[] = "EXISTS (SELECT 1 FROM sebo_kartlar k WHERE k.tur = 'cari' AND k.sebo_anahtar = CONCAT('', h.cari_ref) AND (k.ad LIKE ? ESCAPE '!' OR k.kod LIKE ? ESCAPE '!'))";
        $desen = '%' . strtr($f['cari'], ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
        array_push($p, $desen, $desen);
    }
    if (!$f['silinen']) $w[] = 'h.silindi = 0';
    $where = $w ? 'WHERE ' . implode(' AND ', $w) : '';
    $etkin = ($w ? ' AND' : ' WHERE') . ' h.iptal = 0 AND h.silindi = 0';
    $say = $pdo->prepare("SELECT COUNT(*) FROM {$t['baslik']} h $where");
    $say->execute($p);
    $adetBaslik = (int)$say->fetchColumn();

    $alanlar = ['burut_toplam', 'indirim_toplami', 'matrah_toplami', 'rusum_toplami', 'kdv_toplami', 'kdv_tev_toplami', 'fatura_toplami', 'belge_toplami', 'ilk_tahsilat'];
    $top = $pdo->prepare('SELECT COUNT(*) AS fatura, ' . implode(', ', array_map(static fn(string $k): string => "COALESCE(SUM(h.$k),0) AS $k", $alanlar))
        . ", COALESCE(SUM(CASE WHEN h.iade = 1 THEN 1 ELSE 0 END),0) AS iade FROM {$t['baslik']} h $where$etkin");
    $top->execute($p);
    $tr = $top->fetch(PDO::FETCH_ASSOC) ?: [];
    $toplam = ['fatura' => (int)($tr['fatura'] ?? 0), 'iade' => (int)($tr['iade'] ?? 0)];
    foreach ($alanlar as $k) $toplam[$k] = (float)($tr[$k] ?? 0);

    $ofs = ($f['sayfa'] - 1) * SEBO_ALIS_SAYFA;
    $st = $pdo->prepare("SELECT h.*, (SELECT COUNT(*) FROM {$t['detay']} d WHERE d.belge_ref = h.sebo_ref) AS satir_say
        FROM {$t['baslik']} h $where ORDER BY h.tarih DESC, h.belge_no DESC, h.sebo_ref DESC LIMIT " . SEBO_ALIS_SAYFA . " OFFSET $ofs");
    $st->execute($p);
    return ['satirlar' => $st->fetchAll(PDO::FETCH_ASSOC), 'toplam' => $toplam, 'adet_baslik' => $adetBaslik];
}

/**
 * Tek fatura: başlık + satırlar + denetim.
 * @return array{baslik:array<string,mixed>,satirlar:list<array<string,mixed>>,denetim:list<array{ad:string,ok:bool,deger:string}>}|null
 */
function sebo_alis_detay(PDO $pdo, int $ref, string $tur = 'alis'): ?array
{
    $t = sebo_alis_tur($tur);
    $st = $pdo->prepare("SELECT * FROM {$t['baslik']} WHERE sebo_ref = ?");
    $st->execute([$ref]);
    $b = $st->fetch(PDO::FETCH_ASSOC);
    if (!$b) return null;
    $st = $pdo->prepare("SELECT * FROM {$t['detay']} WHERE belge_ref = ? ORDER BY satir_no, sebo_ref");
    $st->execute([$ref]);
    $satirlar = $st->fetchAll(PDO::FETCH_ASSOC);
    return ['baslik' => $b, 'satirlar' => $satirlar, 'denetim' => sebo_alis_denetim($b, $satirlar)];
}

/** Satırın indirim toplamı (SEBO üç kademeli indirim). */
function sebo_alis_satir_indirim(array $r): float
{
    return (float)($r['indirim_tutari1'] ?? 0) + (float)($r['indirim_tutari2'] ?? 0) + (float)($r['indirim_tutari3'] ?? 0);
}

/**
 * SEBO'nun kendi toplam kuralı aynada da tutuyor mu? (Gerçek SEBO kopyasında 619 faturanın / 888 satırın hepsinde doğrulandı.)
 * Brüt / İndirim / Rüsum / KDV / Tevkifat / Net = satır toplamı · Ara toplam = Brüt − İndirim · Matrah = Ara toplam + Rüsum ·
 * Net = Matrah + KDV (tevkifat varsa − tevkifat da kabul; kopyada tevkifatlı fatura yok) · Fatura toplamı = Net ·
 * satırda Brüt = Miktar × Fiyat (2 hane) ve KDV = (Brüt − İndirim + Rüsum) × oran. İptal faturada satır yoktur (SEBO siler) → denetim yok.
 * @return list<array{ad:string,ok:bool,deger:string}>
 */
function sebo_alis_denetim(array $b, array $satirlar): array
{
    if ((int)$b['iptal'] === 1) return [];
    $top = static fn(string $k): float => array_sum(array_map(static fn(array $r): float => (float)($r[$k] ?? 0), $satirlar));
    $esit = static fn(mixed $a, float $b): bool => abs((float)($a ?? 0) - $b) < 0.011;
    $tl = static fn(mixed $v): string => sebo_alis_para($v);
    $v = static fn(string $k): float => (float)($b[$k] ?? 0);
    $ind = array_sum(array_map('sebo_alis_satir_indirim', $satirlar));
    $o = [];
    foreach (['burut_toplam' => ['Brüt', $top('burut_tutar')], 'indirim_toplami' => ['İndirim', $ind], 'rusum_toplami' => ['Rüsum', $top('rusum_tutari')],
              'kdv_toplami' => ['KDV', $top('kdv_tutari')], 'kdv_tev_toplami' => ['KDV tevkifatı', $top('kdv_tev_tutari')], 'net_toplam' => ['Net', $top('net_tutar')]] as $k => [$ad, $s]) {
        $o[] = ['ad' => "$ad = satır toplamı", 'ok' => $esit($b[$k], $s), 'deger' => $tl($b[$k]) . ' / ' . $tl($s)];
    }
    $ara = $v('burut_toplam') - $v('indirim_toplami');
    $o[] = ['ad' => 'Ara toplam = Brüt − İndirim', 'ok' => $esit($b['ara_toplam'], $ara), 'deger' => $tl($b['ara_toplam']) . ' / ' . $tl($ara)];
    $mat = $v('ara_toplam') + $v('rusum_toplami');
    $o[] = ['ad' => 'Matrah = Ara toplam + Rüsum', 'ok' => $esit($b['matrah_toplami'], $mat), 'deger' => $tl($b['matrah_toplami']) . ' / ' . $tl($mat)];
    $net = $v('matrah_toplami') + $v('kdv_toplami');
    $tev = $v('kdv_tev_toplami');
    $o[] = ['ad' => 'Net = Matrah + KDV' . ($tev != 0.0 ? ' (− tevkifat)' : ''), 'ok' => $esit($b['net_toplam'], $net) || ($tev != 0.0 && $esit($b['net_toplam'], $net - $tev)),
            'deger' => $tl($b['net_toplam']) . ' / ' . $tl($net) . ($tev != 0.0 ? ' · tevkifat ' . $tl($tev) : '')];
    $o[] = ['ad' => 'Fatura toplamı = Net', 'ok' => $esit($b['fatura_toplami'], $v('net_toplam')), 'deger' => $tl($b['fatura_toplami']) . ' / ' . $tl($b['net_toplam'])];
    if ($satirlar) {
        $brutOk = count(array_filter($satirlar, static fn(array $r): bool => $esit($r['burut_tutar'], round((float)($r['miktar'] ?? 0) * (float)($r['fiyat'] ?? 0), 2))));
        $kdvOk = count(array_filter($satirlar, static fn(array $r): bool => $esit($r['kdv_tutari'],
            round(((float)($r['burut_tutar'] ?? 0) - sebo_alis_satir_indirim($r) + (float)($r['rusum_tutari'] ?? 0)) * (float)($r['kdv_orani'] ?? 0) / 100, 2))));
        $o[] = ['ad' => 'Satırda Brüt = Miktar × Fiyat', 'ok' => $brutOk === count($satirlar), 'deger' => $brutOk . ' / ' . count($satirlar) . ' satır'];
        $o[] = ['ad' => 'Satırda KDV = (Brüt − İndirim + Rüsum) × oran', 'ok' => $kdvOk === count($satirlar), 'deger' => $kdvOk . ' / ' . count($satirlar) . ' satır'];
    }
    return $o;
}

/** "F.Tipi" ekran adı (SEBO_ALIS_FATURA_TIPLERI; bilinmeyen kod "TİP n"). */
function sebo_alis_tip_ad(mixed $tip): string
{
    if ($tip === null || $tip === '') return '';
    return SEBO_ALIS_FATURA_TIPLERI[(int)$tip] ?? ('TİP ' . (int)$tip);
}

/** Oran gösterimi (KDV %): gereksiz sıfırsız ondalık (20 · 1 · 0,5). */
function sebo_alis_oran(mixed $v): string
{
    return $v === null || $v === '' ? '0' : rtrim(rtrim(number_format((float)$v, 2, ',', '.'), '0'), ',');
}

/** Para gösterimi: iki ondalık, binlik nokta, ondalık virgül (TR). */
function sebo_alis_para(mixed $v): string
{
    return $v === null || $v === '' ? '' : number_format((float)$v, 2, ',', '.');
}

/** Ekran üstü durum: ayna sayısı, son senkron, ilerleme noktası. */
function sebo_alis_durum(PDO $pdo, string $tur = 'alis'): array
{
    $t = sebo_alis_tur($tur);
    $st = $pdo->prepare('SELECT son_ref, son_damga, son_uzlastirma, ozet FROM sebo_sync_state WHERE kapsam = ?');
    $st->execute([$t['kapsam']]);
    $s = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    return [
        'aktif'     => (int)$pdo->query("SELECT COUNT(*) FROM {$t['baslik']} WHERE silindi = 0")->fetchColumn(),
        'silinen'   => (int)$pdo->query("SELECT COUNT(*) FROM {$t['baslik']} WHERE silindi = 1")->fetchColumn(),
        'son_damga' => $s['son_damga'] ?? null,
        'son_tam'   => $s['son_uzlastirma'] ?? null,
        'gunce'     => isset($s['son_ref']) ? (int)$s['son_ref'] : null,
        'ozet'      => (string)($s['ozet'] ?? ''),
    ];
}

/** Kart çözümünde kullanılan alanlar (müstahsil SEBO'da cari kartıdır; kap = ambalaj tanımı). */
function sebo_alis_kart_alanlari(): array
{
    return [['cari', 'cari_ref'], ['cari', 'mustahsil_ref'], ['sube', 'sube_ref'], ['depo', 'depo_ref'], ['stok', 'stok_ref'], ['ambalaj', 'kap_ref'], ['cari', 'nakliyatci']];
}
