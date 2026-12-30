<?php
// =========================================================
// config/sebo_fatura_core.php — SEBO köprüsü: İHRACAT FATURASI + MALİYET aynası (include-only; yalnız fonksiyon bildirir)
//
// SEBO IHRACATFATURASI / IHRACATFATURADETAY / IHRACATFATURAMALIYET → sebo_ihracat_faturalari / _fatura_detaylari /
// _fatura_maliyetleri (salt okunur ikiz). Palet fişi ve araç yükleme aynasının (sebo_palet_core / sebo_yukleme_core) aynı deseni.
// 1) Köprü ucu eylemleri (sebo_kopru_istek dağıtır): fatura · fatura_sil · fatura_tam_bitti.
//    İlerleme noktası (son işlenen GUNCE.REF, BELGE_TIPI 'İF') sitede: sebo_sync_state['fatura'].son_ref.
// 2) Ekran (sebo_ihracat_faturalari.php): liste + süzgeç + toplamlar · tek fatura ayrıntısı (satırlar + yükleme bağı +
//    maliyet dökümü A/B/C/D + tutarlılık).
// SEBO değerleri OLDUĞU GİBİ saklanır (yalnız kırpma; büyük harf dönüşümü YOK). 
// 3) Ajan 1.30.0: net tutar, masraf, notlar ve satırların palet bağları ayrı tabloda (sebo_fatura_ek); eski ajan göndermezse
//    kayıtlı değer korunur, tablo kurulu değilse ayna eskisi gibi çalışır.
// Firebird'e BAĞLANMAZ, SEBO'ya hiçbir şey yazmaz.
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

require_once __DIR__ . '/sebo_palet_core.php';   // ortak doğrulayıcılar + kart çözümü

const SEBO_FATURA_ISTEK_AZAMI = 500;     // tek istekte en çok fatura (ajan 100'lük sayfa gönderir)
const SEBO_FATURA_DETAY_AZAMI = 200;     // bir faturada en çok satır (SEBO kopyasında en çok 9)
const SEBO_FATURA_MALIYET_AZAMI = 1000;  // bir faturada en çok maliyet satırı (SEBO kopyasında en çok 79)
const SEBO_FATURA_SAYFA = 100;           // ekranda sayfa başına fatura

/** Maliyet grupları (SEBO IHRACATFATURAMALIYET.GRUBU). */
const SEBO_FATURA_MALIYET_GRUPLARI = ['A' => 'Ürün', 'B' => 'Ambalaj malzemesi', 'C' => 'Palet malzemesi', 'D' => 'Ortak maliyet', 'E' => 'Özel maliyet'];

/** Sayfa kapısı: yönetici ya da Roller'de muhasebe.sebo_ihracat_faturalari.read (varsayılan KAPALI). */
function sebo_fatura_can(): bool
{
    return function_exists('muhasebe_sayfa_can') && muhasebe_sayfa_can('sebo_ihracat_faturalari');
}

/** Maliyet tutarı / maliyet dökümü görünür mü? Sayfa kapısı + içerik anahtarı ui.sebo.fatura_maliyet (varsayılan KAPALI; yönetici her zaman). */
function sebo_fatura_maliyet_can(): bool
{
    return sebo_fatura_can() && function_exists('icerik_can') && icerik_can('sebo.fatura_maliyet');
}

/** Başlık kolonları (ayna tablosundaki sırayla; sebo_ref hariç). */
function sebo_fatura_kolonlar(): array
{
    return ['tarih', 'belge_no', 'fatura_no', 'cari_ref', 'palet', 'adet', 'darali', 'dara', 'safi', 'fire', 'net', 'tutar', 'maliyet_tutar',
            'dov_ref', 'dov_kodu', 'dov_kuru', 'gonderim_sekli', 'teslim_kodu', 'teslim_yeri', 'cikis_yeri', 'aciklama', 'sube_ref', 'avans',
            'gcb_no', 'gonderici', 'takip_no', 'kdv_orani', 'kdv_tutari', 'user_name', 'user_act', 'user_time', 'iptal', 'ozet_hash'];
}

/** Detay kolonları. */
function sebo_fatura_detay_kolonlar(): array
{
    return ['sebo_ref', 'belge_ref', 'satir_no', 'stok_ref', 'ambalaj_ref', 'palet', 'adet', 'darali', 'dara', 'safi', 'fire', 'net',
            'fiyat', 'tutar', 'maliyet_fiyat', 'yukleme_ref'];
}

/** Maliyet kolonları. */
function sebo_fatura_maliyet_kolonlar(): array
{
    return ['sebo_ref', 'belge_ref', 'grubu', 'tanim_ref', 'stok_ref', 'urun_ref', 'miktar', 'fiyat', 'tutar', 'hesaplanan_fiyat'];
}

/**
 * Ajandan gelen başlık + detay + maliyet satırını doğrular.
 * @return array{baslik:array<string,mixed>,detay:list<array<string,mixed>>,maliyet:list<array<string,mixed>>}
 * @throws InvalidArgumentException
 */
function sebo_fatura_satir_normal(mixed $s): array
{
    if (!is_array($s)) throw new InvalidArgumentException('Fatura satırı nesne olmalı.');
    $ref = sebo_palet_tamsayi($s['ref'] ?? null, 'ref', false);
    if ($ref <= 0) throw new InvalidArgumentException('ref pozitif olmalı.');
    $userAct = sebo_palet_metin($s['user_act'] ?? null, 20, 'user_act');
    $sayi = static fn(string $k): ?string => sebo_palet_sayi($s[$k] ?? null, $k);
    $tam = static fn(string $k): ?int => sebo_palet_tamsayi($s[$k] ?? null, $k);
    $b = [
        'sebo_ref'       => $ref,
        'tarih'          => sebo_palet_tarih($s['tarih'] ?? null, 'tarih', false),
        'belge_no'       => $tam('belge_no'),
        'fatura_no'      => $tam('fatura_no'),
        'cari_ref'       => $tam('cari_ref'),
        'palet'          => $sayi('palet'),
        'adet'           => $sayi('adet'),
        'darali'         => $sayi('darali'),
        'dara'           => $sayi('dara'),
        'safi'           => $sayi('safi'),
        'fire'           => $sayi('fire'),
        'net'            => $sayi('net'),
        'tutar'          => $sayi('tutar'),
        'maliyet_tutar'  => $sayi('maliyet_tutar'),
        'dov_ref'        => $tam('dov_ref'),
        'dov_kodu'       => sebo_palet_metin($s['dov_kodu'] ?? null, 10, 'dov_kodu'),
        'dov_kuru'       => $sayi('dov_kuru'),
        'gonderim_sekli' => $tam('gonderim_sekli'),
        'teslim_kodu'    => sebo_palet_metin($s['teslim_kodu'] ?? null, 10, 'teslim_kodu'),
        'teslim_yeri'    => sebo_palet_metin($s['teslim_yeri'] ?? null, 60, 'teslim_yeri'),
        'cikis_yeri'     => sebo_palet_metin($s['cikis_yeri'] ?? null, 60, 'cikis_yeri'),
        'aciklama'       => sebo_palet_metin($s['aciklama'] ?? null, 160, 'aciklama'),
        'sube_ref'       => $tam('sube_ref'),
        'avans'          => $sayi('avans'),
        'gcb_no'         => sebo_palet_metin($s['gcb_no'] ?? null, 20, 'gcb_no'),
        'gonderici'      => sebo_palet_metin($s['gonderici'] ?? null, 80, 'gonderici'),
        'takip_no'       => sebo_palet_metin($s['takip_no'] ?? null, 20, 'takip_no'),
        'kdv_orani'      => $sayi('kdv_orani'),
        'kdv_tutari'     => $sayi('kdv_tutari'),
        'user_name'      => sebo_palet_metin($s['user_name'] ?? null, 20, 'user_name'),
        'user_act'       => $userAct,
        'user_time'      => sebo_palet_tarih($s['user_time'] ?? null, 'user_time', true),
        'iptal'          => sebo_palet_iptal_mi($userAct) ? 1 : 0,
    ];
    $detay = $s['detay'] ?? [];
    if (!is_array($detay) || count($detay) > SEBO_FATURA_DETAY_AZAMI) throw new InvalidArgumentException('detay listesi geçersiz.');
    $d = [];
    foreach ($detay as $x) {
        if (!is_array($x)) throw new InvalidArgumentException('Detay satırı nesne olmalı.');
        $dref = sebo_palet_tamsayi($x['ref'] ?? null, 'detay.ref', false);
        if ($dref <= 0) throw new InvalidArgumentException('detay.ref pozitif olmalı.');
        $ds = static fn(string $k): ?string => sebo_palet_sayi($x[$k] ?? null, "detay.$k");
        $dt = static fn(string $k): ?int => sebo_palet_tamsayi($x[$k] ?? null, "detay.$k");
        $d[$dref] = [
            'sebo_ref' => $dref, 'belge_ref' => $ref, 'satir_no' => $dt('satir_no'), 'stok_ref' => $dt('stok_ref'), 'ambalaj_ref' => $dt('ambalaj_ref'),
            'palet' => $ds('palet'), 'adet' => $ds('adet'), 'darali' => $ds('darali'), 'dara' => $ds('dara'), 'safi' => $ds('safi'), 'fire' => $ds('fire'),
            'net' => $ds('net'), 'fiyat' => $ds('fiyat'), 'tutar' => $ds('tutar'), 'maliyet_fiyat' => $ds('maliyet_fiyat'), 'yukleme_ref' => $dt('yukleme_ref'),
        ];
    }
    ksort($d);
    $maliyet = $s['maliyet'] ?? [];
    if (!is_array($maliyet) || count($maliyet) > SEBO_FATURA_MALIYET_AZAMI) throw new InvalidArgumentException('maliyet listesi geçersiz.');
    $m = [];
    foreach ($maliyet as $x) {
        if (!is_array($x)) throw new InvalidArgumentException('Maliyet satırı nesne olmalı.');
        $mref = sebo_palet_tamsayi($x['ref'] ?? null, 'maliyet.ref', false);
        if ($mref <= 0) throw new InvalidArgumentException('maliyet.ref pozitif olmalı.');
        $grup = strtoupper(sebo_palet_metin($x['grubu'] ?? null, 1, 'maliyet.grubu'));
        if ($grup !== '' && !preg_match('/^[A-Z]$/', $grup)) throw new InvalidArgumentException('maliyet.grubu geçersiz.');
        $ms = static fn(string $k): ?string => sebo_palet_sayi($x[$k] ?? null, "maliyet.$k");
        $mt = static fn(string $k): ?int => sebo_palet_tamsayi($x[$k] ?? null, "maliyet.$k");
        $m[$mref] = [
            'sebo_ref' => $mref, 'belge_ref' => $ref, 'grubu' => $grup, 'tanim_ref' => $mt('tanim_ref'), 'stok_ref' => $mt('stok_ref'),
            'urun_ref' => $mt('urun_ref'), 'miktar' => $ms('miktar'), 'fiyat' => $ms('fiyat'), 'tutar' => $ms('tutar'), 'hesaplanan_fiyat' => $ms('hesaplanan_fiyat'),
        ];
    }
    ksort($m);
    $d = array_values($d);
    $m = array_values($m);
    $b['ozet_hash'] = sha1((string)json_encode([$b, $d, $m], JSON_UNESCAPED_UNICODE));
    // Ek alanlar (ajan 1.30.0) özete GİRMEZ: eski ajanla gelen satır "değişti" sayılmasın. Yalnız gelen anahtar yazılır.
    $ek = [];
    foreach (['net_tutar', 'masraf_tutar'] as $k) if (array_key_exists($k, $s)) $ek[$k] = $sayi($k);
    if (array_key_exists('notlar', $s)) $ek['notlar'] = is_scalar($s['notlar']) ? mb_substr(trim(str_replace("\0", '', mb_scrub((string)$s['notlar'], 'UTF-8'))), 0, 2000, 'UTF-8') : '';
    if (array_key_exists('palet_refleri', $s)) {
        $satirRefleri = array_column($d, 'sebo_ref', 'sebo_ref');
        $pl = [];
        foreach (is_array($s['palet_refleri']) ? $s['palet_refleri'] : [] as $dref => $v) {
            if (isset($satirRefleri[(int)$dref]) && is_string($v) && strlen($v) <= 4000 && preg_match('/^[0-9;|]*$/', $v)) $pl[(int)$dref] = $v;
        }
        ksort($pl);
        $ek['palet_refleri'] = $pl ? (string)json_encode((object)$pl) : '';
    }
    return ['baslik' => $b, 'detay' => $d, 'maliyet' => $m, 'ek' => $ek];
}

/** SEBO PALET_REFLERI metnindeki ("tanım;palet|tanım;palet") palet tanımı refleri. @return list<int> */
function sebo_fatura_palet_tanimlari(string $metin): array
{
    $o = [];
    foreach (explode('|', $metin) as $x) {
        $r = (int)explode(';', $x)[0];
        if ($r > 0) $o[$r] = $r;
    }
    return array_values($o);
}

/** Faturaların ek alanları (sebo_ref => [net_tutar, masraf_tutar, notlar, palet_refleri]); tablo yoksa boş. @param list<int> $refler */
function sebo_fatura_ek_oku(PDO $pdo, array $refler): array
{
    if (!$refler || !sebo_fatura_ek_hazir($pdo)) return [];
    $o = [];
    foreach (array_chunk($refler, 500) as $parca) {
        $st = $pdo->prepare('SELECT sebo_ref, net_tutar, masraf_tutar, notlar, palet_refleri FROM sebo_fatura_ek WHERE sebo_ref IN (' . implode(',', array_fill(0, count($parca), '?')) . ')');
        $st->execute($parca);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $o[(int)$r['sebo_ref']] = ['net_tutar' => $r['net_tutar'], 'masraf_tutar' => $r['masraf_tutar'], 'notlar' => (string)($r['notlar'] ?? ''), 'palet_refleri' => (string)($r['palet_refleri'] ?? '')];
        }
    }
    return $o;
}

/** SEBO'da silinen faturaların ek alanları (notlar dahil) tutulmaz. */
function sebo_fatura_ek_temizle(PDO $pdo): void
{
    if (!sebo_fatura_ek_hazir($pdo)) return;
    $pdo->exec('DELETE FROM sebo_fatura_ek WHERE sebo_ref IN (SELECT sebo_ref FROM sebo_ihracat_faturalari WHERE silindi = 1)');
}

// ---------------------------------------------------------------------------
// Köprü ucu eylemleri
// ---------------------------------------------------------------------------

/** İlerleme noktası (son işlenen GUNCE.REF, 'İF'); hiç tam okuma bitmemişse ya da ayna kurulu değilse null. */
function sebo_fatura_gunce_konum(PDO $pdo): ?int
{
    if (!sebo_fatura_hazir($pdo)) return null;
    $st = $pdo->prepare('SELECT son_ref FROM sebo_sync_state WHERE kapsam = ?');
    $st->execute(['fatura']);
    $v = $st->fetchColumn();
    return ($v === false || $v === null) ? null : (int)$v;
}

/** İlerleme noktasını yazar (yalnız İLERİ; geri gitmez). */
function sebo_fatura_gunce_yaz(PDO $pdo, int $gunceRef, bool $tam, string $ozet): void
{
    $simdi = date('Y-m-d H:i:s');
    $kayit = (int)$pdo->query('SELECT COUNT(*) FROM sebo_ihracat_faturalari WHERE silindi = 0')->fetchColumn();
    $st = $pdo->prepare('UPDATE sebo_sync_state SET son_ref = CASE WHEN son_ref IS NULL OR son_ref < ? THEN ? ELSE son_ref END, son_damga = ?, kayit_say = ?, ozet = ?, guncelleme = ?'
        . ($tam ? ', son_uzlastirma = ?' : '') . ' WHERE kapsam = ?');
    $st->execute($tam ? [$gunceRef, $gunceRef, $simdi, $kayit, $ozet, $simdi, $simdi, 'fatura'] : [$gunceRef, $gunceRef, $simdi, $kayit, $ozet, $simdi, 'fatura']);
    if ($st->rowCount() === 0) {
        $pdo->prepare('INSERT INTO sebo_sync_state (kapsam, son_ref, son_damga, son_uzlastirma, kayit_say, ozet, guncelleme) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute(['fatura', $gunceRef, $simdi, $tam ? $simdi : null, $kayit, $ozet, $simdi]);
    }
}

/** @throws InvalidArgumentException */
function sebo_fatura_kurulu(PDO $pdo): void
{
    if (!sebo_fatura_hazir($pdo)) throw new InvalidArgumentException('fatura_kurulum: ihracat faturası ayna tabloları kurulu değil (migrate.php › SEBO Köprüsü).');
}

/** Eylem `fatura`: {satirlar:[…], tam_kimlik?:string, gunce_ref?:int (artımlı turda işlenen son GUNCE.REF)} */
function sebo_kopru_fatura(PDO $pdo, array $veri): array
{
    sebo_fatura_kurulu($pdo);
    $satirlar = $veri['satirlar'] ?? null;
    if (!is_array($satirlar) || count($satirlar) > SEBO_FATURA_ISTEK_AZAMI) throw new InvalidArgumentException('satirlar listesi yok ya da çok uzun.');
    $tamKimlik = sebo_palet_metin($veri['tam_kimlik'] ?? null, 40, 'tam_kimlik');
    if ($tamKimlik !== '' && !preg_match('/^[A-Za-z0-9_-]{8,40}$/', $tamKimlik)) throw new InvalidArgumentException('tam_kimlik geçersiz.');
    $gunce = isset($veri['gunce_ref']) ? sebo_palet_tamsayi($veri['gunce_ref'], 'gunce_ref') : null;

    $normal = [];
    foreach ($satirlar as $s) { $n = sebo_fatura_satir_normal($s); $normal[$n['baslik']['sebo_ref']] = $n; }
    $mevcut = [];
    foreach (array_chunk(array_keys($normal), 500) as $parca) {
        $st = $pdo->prepare('SELECT id, sebo_ref, ozet_hash, silindi FROM sebo_ihracat_faturalari WHERE sebo_ref IN (' . implode(',', array_fill(0, count($parca), '?')) . ')');
        $st->execute($parca);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $mevcut[(int)$r['sebo_ref']] = $r;
    }
    $kol = sebo_fatura_kolonlar();
    $dkol = sebo_fatura_detay_kolonlar();
    $mkol = sebo_fatura_maliyet_kolonlar();
    $simdi = date('Y-m-d H:i:s');
    $yeni = $degisen = $ayni = 0;
    $ekVar = sebo_fatura_ek_hazir($pdo);
    $ekMevcut = $ekVar ? sebo_fatura_ek_oku($pdo, array_keys($normal)) : [];
    $pdo->beginTransaction();
    $eksil = $ekVar ? $pdo->prepare('DELETE FROM sebo_fatura_ek WHERE sebo_ref = ?') : null;
    $ekins = $ekVar ? $pdo->prepare('INSERT INTO sebo_fatura_ek (sebo_ref, net_tutar, masraf_tutar, notlar, palet_refleri, guncelleme) VALUES (?, ?, ?, ?, ?, ?)') : null;
    $ins = $pdo->prepare('INSERT INTO sebo_ihracat_faturalari (sebo_ref, ' . implode(', ', $kol) . ', tam_kimlik, silindi, ilk_gorulme, son_gorulme, degisme) VALUES (?, '
        . implode(', ', array_fill(0, count($kol), '?')) . ', ?, 0, ?, ?, ?)');
    $upd = $pdo->prepare('UPDATE sebo_ihracat_faturalari SET ' . implode(' = ?, ', $kol) . ' = ?, tam_kimlik = CASE WHEN ? = \'\' THEN tam_kimlik ELSE ? END, silindi = 0, son_gorulme = ?, degisme = ? WHERE id = ?');
    $gor = $pdo->prepare('UPDATE sebo_ihracat_faturalari SET tam_kimlik = CASE WHEN ? = \'\' THEN tam_kimlik ELSE ? END, son_gorulme = ? WHERE id = ?');
    $dsil = $pdo->prepare('DELETE FROM sebo_ihracat_fatura_detaylari WHERE belge_ref = ?');
    $dsilRef = $pdo->prepare('DELETE FROM sebo_ihracat_fatura_detaylari WHERE sebo_ref = ?');
    $dins = $pdo->prepare('INSERT INTO sebo_ihracat_fatura_detaylari (' . implode(', ', $dkol) . ') VALUES (' . implode(', ', array_fill(0, count($dkol), '?')) . ')');
    $msil = $pdo->prepare('DELETE FROM sebo_ihracat_fatura_maliyetleri WHERE belge_ref = ?');
    $msilRef = $pdo->prepare('DELETE FROM sebo_ihracat_fatura_maliyetleri WHERE sebo_ref = ?');
    $mins = $pdo->prepare('INSERT INTO sebo_ihracat_fatura_maliyetleri (' . implode(', ', $mkol) . ') VALUES (' . implode(', ', array_fill(0, count($mkol), '?')) . ')');
    foreach ($normal as $ref => $n) {
        $b = $n['baslik'];
        $deg = array_map(static fn(string $k) => $b[$k], $kol);
        $m = $mevcut[$ref] ?? null;
        $iptal = (int)$b['iptal'] === 1;
        if ($ekVar && $n['ek']) {   // özet aynı olsa da yazılır: ek alanlar özete girmez
            $eski = $ekMevcut[$ref] ?? ['net_tutar' => null, 'masraf_tutar' => null, 'notlar' => '', 'palet_refleri' => ''];
            $ekGelen = $n['ek'];
            if ($m !== null && $iptal && !$n['detay'] && array_key_exists('palet_refleri', $ekGelen) && $ekGelen['palet_refleri'] === '' && $eski['palet_refleri'] !== '') {
                unset($ekGelen['palet_refleri']);
            }
            $son = array_replace($eski, $ekGelen);
            $damga = static fn(array $x): array => [$x['net_tutar'] === null ? null : round((float)$x['net_tutar'], 4), $x['masraf_tutar'] === null ? null : round((float)$x['masraf_tutar'], 4), (string)$x['notlar'], (string)$x['palet_refleri']];
            if (!isset($ekMevcut[$ref]) || $damga($son) !== $damga($eski)) {
                $eksil->execute([$ref]);
                $ekins->execute([$ref, $son['net_tutar'], $son['masraf_tutar'], (string)$son['notlar'], (string)$son['palet_refleri'], $simdi]);
            }
        }
        if ($m !== null && (string)$m['ozet_hash'] === $b['ozet_hash'] && (int)$m['silindi'] === 0) {
            $gor->execute([$tamKimlik, $tamKimlik, $simdi, (int)$m['id']]);
            $ayni++;
            continue;
        }
        if ($m === null) { $ins->execute(array_merge([$ref], $deg, [$tamKimlik, $simdi, $simdi, $simdi])); $yeni++; }
        else { $upd->execute(array_merge($deg, [$tamKimlik, $tamKimlik, $simdi, $simdi, (int)$m['id']])); $degisen++; }
        // İptalde SEBO satırları ve maliyeti siler; satırsız ya da maliyetsiz gelirse aynadaki son dolu kopya kalır (Geri al + iptal faturanın kendi görünümü).
        if (!($m !== null && $iptal && !$n['detay'])) {
            $dsil->execute([$ref]);
            foreach ($n['detay'] as $d) {
                $dsilRef->execute([$d['sebo_ref']]);   // satır başka faturaya taşınmışsa eski aynası kalkar
                $dins->execute(array_map(static fn(string $k) => $d[$k], $dkol));
            }
        }
        if (!($m !== null && $iptal && !$n['maliyet'])) {
            $msil->execute([$ref]);
            foreach ($n['maliyet'] as $x) {
                $msilRef->execute([$x['sebo_ref']]);
                $mins->execute(array_map(static fn(string $k) => $x[$k], $mkol));
            }
        }
    }
    if ($gunce !== null) sebo_fatura_gunce_yaz($pdo, $gunce, false, "artımlı: yeni $yeni · değişen $degisen · aynı $ayni");
    $pdo->commit();
    return ['yeni' => $yeni, 'degisen' => $degisen, 'ayni' => $ayni];
}

/** Eylem `fatura_sil`: {refler:[int…]} — SEBO'da artık olmayan faturalar silindi=1 (ayna satırı kalır). */
function sebo_kopru_fatura_sil(PDO $pdo, array $veri): array
{
    sebo_fatura_kurulu($pdo);
    $refler = $veri['refler'] ?? null;
    if (!is_array($refler) || count($refler) > SEBO_KOPRU_SATIR_AZAMI) throw new InvalidArgumentException('refler listesi yok ya da çok uzun.');
    $refler = array_values(array_unique(array_map(static fn($r) => sebo_palet_tamsayi($r, 'ref', false), $refler)));
    $gunce = isset($veri['gunce_ref']) ? sebo_palet_tamsayi($veri['gunce_ref'], 'gunce_ref') : null;
    $simdi = date('Y-m-d H:i:s');
    $silinen = 0;
    $pdo->beginTransaction();
    foreach (array_chunk($refler, 500) as $parca) {
        $st = $pdo->prepare('UPDATE sebo_ihracat_faturalari SET silindi = 1, degisme = ? WHERE silindi = 0 AND sebo_ref IN (' . implode(',', array_fill(0, count($parca), '?')) . ')');
        $st->execute(array_merge([$simdi], $parca));
        $silinen += $st->rowCount();
    }
    if ($silinen > 0) sebo_fatura_ek_temizle($pdo);
    if ($gunce !== null) sebo_fatura_gunce_yaz($pdo, $gunce, false, "artımlı: SEBO'da silinen $silinen");
    $pdo->commit();
    return ['silinen' => $silinen];
}

/** Eylem `fatura_tam_bitti`: {tam_kimlik, gunce_ref, okunan} — sayılar tutarsa bu turda görülmeyenler silindi=1. */
function sebo_kopru_fatura_tam_bitti(PDO $pdo, array $veri): array
{
    sebo_fatura_kurulu($pdo);
    $tamKimlik = sebo_palet_metin($veri['tam_kimlik'] ?? null, 40, 'tam_kimlik');
    if (!preg_match('/^[A-Za-z0-9_-]{8,40}$/', $tamKimlik)) throw new InvalidArgumentException('tam_kimlik geçersiz.');
    $gunce = sebo_palet_tamsayi($veri['gunce_ref'] ?? null, 'gunce_ref', false);
    $okunan = sebo_palet_tamsayi($veri['okunan'] ?? null, 'okunan', false);
    $gorulen = $pdo->prepare('SELECT COUNT(*) FROM sebo_ihracat_faturalari WHERE tam_kimlik = ?');
    $gorulen->execute([$tamKimlik]);
    $g = (int)$gorulen->fetchColumn();
    // Güvenlik: okunan sayı ile bu turda işaretlenen sayı tutmuyorsa (eksik parça) silme işaretlenmez.
    if ($g !== $okunan) throw new InvalidArgumentException("tam tur eksik: okunan $okunan, sitede görülen $g — silme işaretlenmedi.");
    $simdi = date('Y-m-d H:i:s');
    $pdo->beginTransaction();
    $st = $pdo->prepare('UPDATE sebo_ihracat_faturalari SET silindi = 1, degisme = ? WHERE silindi = 0 AND tam_kimlik <> ?');
    $st->execute([$simdi, $tamKimlik]);
    $silinen = $st->rowCount();
    sebo_fatura_ek_temizle($pdo);
    sebo_fatura_gunce_yaz($pdo, $gunce, true, "tam okuma: $okunan fatura · silinen $silinen");
    $pdo->commit();
    return ['silinen' => $silinen, 'okunan' => $okunan];
}

// ---------------------------------------------------------------------------
// Ekran
// ---------------------------------------------------------------------------

/** @return array{bas:string,bit:string,ara:string,belge:string,fatura:string,cari:string,takip:string,silinen:bool,sayfa:int,doviz:string,maliyetsiz:bool} */
function sebo_fatura_suzgec(array $get): array
{
    $tarih = static fn($v): string => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : '';
    $bas = $tarih($get['bas'] ?? null);
    $bit = $tarih($get['bit'] ?? null);
    if ($bas === '' && $bit === '') $bas = date('Y-m-d', strtotime('-29 days'));   // bitiş sınırı yok (Palet Fişleri gibi)
    $metin = static fn($v, int $uz): string => is_string($v) ? mb_substr(trim($v), 0, $uz) : '';
    return [
        'bas' => $bas, 'bit' => $bit,
        'ara' => $metin($get['ara'] ?? null, 80),
        'belge' => preg_replace('/\D+/', '', $metin($get['belge'] ?? null, 12)) ?? '',
        'fatura' => preg_replace('/\D+/', '', $metin($get['fatura'] ?? null, 12)) ?? '',
        'cari' => $metin($get['cari'] ?? null, 60), 'takip' => $metin($get['takip'] ?? null, 20),
        'silinen' => !empty($get['silinen']), 'sayfa' => max(1, (int)($get['sayfa'] ?? 1)),
        // v711 (İhracat ve Maliyet): döviz kodu ve "maliyeti yok" süzgeci
        'doviz' => preg_match('/^[A-Z]{1,10}$/', $metin($get['doviz'] ?? null, 10)) ? $metin($get['doviz'] ?? null, 10) : '',
        'maliyetsiz' => !empty($get['maliyetsiz']) && sebo_fatura_maliyet_can(),   // maliyet bilgisidir: içerik anahtarı olmadan yok sayılır
    ];
}

/**
 * Fatura satırlarına bağlı araç yüklemelerinin plakası ve parti numarası (yk_plaka, yk_parti; birden çoksa " + " ile).
 * @param list<array<string,mixed>> $satirlar @return list<array<string,mixed>>
 */
function sebo_fatura_yukleme_bilgi(PDO $pdo, array $satirlar): array
{
    $plaka = $parti = [];
    if ($satirlar && function_exists('sebo_yukleme_hazir') && sebo_yukleme_hazir($pdo)) {
        foreach (array_chunk(array_map(static fn(array $r): int => (int)$r['sebo_ref'], $satirlar), 500) as $refler) {
            $st = $pdo->query('SELECT DISTINCT d.belge_ref, y.sebo_ref, y.plaka, y.dorse, y.parti_no FROM sebo_ihracat_fatura_detaylari d
                JOIN sebo_yukleme_fisleri y ON y.sebo_ref = d.yukleme_ref
                WHERE d.yukleme_ref > 0 AND d.belge_ref IN (' . implode(',', $refler) . ') ORDER BY d.belge_ref, y.sebo_ref');
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $y) {
                $b = (int)$y['belge_ref'];
                $pl = implode(' / ', array_filter([trim((string)$y['plaka']), trim((string)$y['dorse'])], static fn(string $v): bool => $v !== ''));
                $pt = trim((string)$y['parti_no']);
                if ($pl !== '') $plaka[$b][$pl] = $pl;
                if ($pt !== '') $parti[$b][$pt] = $pt;
            }
        }
    }
    foreach ($satirlar as &$r) {
        $b = (int)$r['sebo_ref'];
        $r['yk_plaka'] = implode(' + ', $plaka[$b] ?? []);
        $r['yk_parti'] = implode(' + ', $parti[$b] ?? []);
    }
    unset($r);
    return $satirlar;
}

/** K1 varsayılanı: maliyeti girilmemiş fatura K/Z hesabına girmez (true). Tek yerden değiştirilebilir. */
const SEBO_FATURA_MALIYETSIZ_KZ_HARIC = true;

/**
 * Liste: her fatura bir satır (satır sayısı ile). Toplamlar: kg/adet, MALİYET (SEBO'da her zaman TL) ve TL tutar
 * (= tutar × kur + KDV, SEBO "TLTutar") tek satır; döviz tutarı, KDV ve avans DÖVİZ BAZINDA (farklı para birimleri toplanmaz).
 * Etkin her fatura üç gruptan yalnız birindedir: hesaba giren (kz_*), maliyeti yok (maliyetsiz*), kuru yok (kur_yok*).
 * @param ?int $limit null → SEBO_FATURA_SAYFA; 0 → tüm eşleşen satırlar (Excel aktarımı); >0 → özel sayfa boyutu
 * @return array{satirlar:list<array<string,mixed>>,toplam:array<string,float|int>,doviz:list<array<string,mixed>>,adet_baslik:int}
 */
function sebo_fatura_liste(PDO $pdo, array $f, ?int $limit = null): array
{
    $w = []; $p = [];
    $likeKacis = static fn(string $v): string => '%' . strtr($v, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
    $numaraArama = $f['belge'] !== '' || $f['fatura'] !== '';
    $ara = trim((string)($f['ara'] ?? ''));
    $araSayi = $ara !== '' && ctype_digit($ara);
    if ($f['belge'] !== '') { $w[] = 'h.belge_no = ?'; $p[] = (int)$f['belge']; }
    if ($f['fatura'] !== '') { $w[] = 'h.fatura_no = ?'; $p[] = (int)$f['fatura']; }
    $tw = []; $tp = [];
    if (!$numaraArama) {
        if ($f['bas'] !== '') { $tw[] = 'h.tarih >= ?'; $tp[] = $f['bas']; }
        if ($f['bit'] !== '') { $tw[] = 'h.tarih <= ?'; $tp[] = $f['bit']; }
    }
    if (!$araSayi && $tw) {
        array_push($w, ...$tw);
        array_push($p, ...$tp);
    }
    if ($ara !== '') {
        $desen = $likeKacis($ara);
        $metinOr = [];
        $metinP = [];
        if (!$araSayi) {
            $metinOr[] = "CONCAT('', h.belge_no) LIKE ? ESCAPE '!'";
            $metinOr[] = "CONCAT('', h.fatura_no) LIKE ? ESCAPE '!'";
            $metinP[] = $desen;
            $metinP[] = $desen;
        }
        $metinOr[] = "h.takip_no LIKE ? ESCAPE '!'";
        $metinOr[] = "h.aciklama LIKE ? ESCAPE '!'";
        $metinP[] = $desen;
        $metinP[] = $desen;
        $metinOr[] = "EXISTS (SELECT 1 FROM sebo_kartlar k WHERE k.tur = 'cari' AND k.sebo_anahtar = CONCAT('', h.cari_ref) AND (k.ad LIKE ? ESCAPE '!' OR k.kod LIKE ? ESCAPE '!'))";
        $metinP[] = $desen;
        $metinP[] = $desen;
        if (function_exists('sebo_yukleme_hazir') && sebo_yukleme_hazir($pdo)) {
            $metinOr[] = "EXISTS (SELECT 1 FROM sebo_ihracat_fatura_detaylari d JOIN sebo_yukleme_fisleri y ON y.sebo_ref = d.yukleme_ref WHERE d.belge_ref = h.sebo_ref AND d.yukleme_ref > 0 AND (y.plaka LIKE ? ESCAPE '!' OR y.parti_no LIKE ? ESCAPE '!'))";
            $metinP[] = $desen;
            $metinP[] = $desen;
        }
        if ($araSayi) {
            $metinBlok = '(' . implode(' OR ', $metinOr) . ')';
            if ($tw) {
                $w[] = '((h.belge_no = ? OR h.fatura_no = ?) OR (' . implode(' AND ', $tw) . ' AND ' . $metinBlok . '))';
                array_push($p, (int)$ara, (int)$ara, ...$tp, ...$metinP);
            } else {
                $w[] = '(h.belge_no = ? OR h.fatura_no = ? OR ' . $metinBlok . ')';
                array_push($p, (int)$ara, (int)$ara, ...$metinP);
            }
        } else {
            $w[] = '(' . implode(' OR ', $metinOr) . ')';
            array_push($p, ...$metinP);
        }
    }
    if ($f['takip'] !== '') { $w[] = "h.takip_no LIKE ? ESCAPE '!'"; $p[] = $likeKacis($f['takip']); }
    if ($f['cari'] !== '') {
        $w[] = "EXISTS (SELECT 1 FROM sebo_kartlar k WHERE k.tur = 'cari' AND k.sebo_anahtar = CONCAT('', h.cari_ref) AND (k.ad LIKE ? ESCAPE '!' OR k.kod LIKE ? ESCAPE '!'))";
        $desen = $likeKacis($f['cari']);
        array_push($p, $desen, $desen);
    }
    if (($f['doviz'] ?? '') !== '') { $w[] = "COALESCE(h.dov_kodu, '') = ?"; $p[] = $f['doviz']; }
    if (!empty($f['maliyetsiz'])) $w[] = '(h.maliyet_tutar IS NULL OR h.maliyet_tutar = 0)';
    if (!$f['silinen']) $w[] = 'h.silindi = 0';
    // Sütun araması (Bul) süzülmüş kayıtları kimlikle verir: sayfa, sayı ve toplamlar aynı küme üstünden çıkar.
    if (isset($f['refler'])) {
        $refler = array_values(array_unique(array_map('intval', $f['refler'])));
        $w[] = $refler ? 'h.sebo_ref IN (' . implode(',', $refler) . ')' : '1 = 0';
    }
    $where = $w ? 'WHERE ' . implode(' AND ', $w) : '';
    $etkin = ($w ? ' AND' : ' WHERE') . ' h.iptal = 0 AND h.silindi = 0';
    $say = $pdo->prepare("SELECT COUNT(*) FROM sebo_ihracat_faturalari h $where");
    $say->execute($p);
    $adetBaslik = (int)$say->fetchColumn();

    // Döviz faturasında SEBO kuru boş bırakınca 1 yazar (gerçek kopyada RUB faturalarının hepsi): bu tutar TL sayılmaz, TL toplamına girmez.
    $kurYok = "(COALESCE(h.dov_kodu, '') NOT IN ('', 'TL') AND (h.dov_kuru IS NULL OR h.dov_kuru <= 0 OR h.dov_kuru = 1))";
    $malYok = SEBO_FATURA_MALIYETSIZ_KZ_HARIC ? '(h.maliyet_tutar IS NULL OR h.maliyet_tutar = 0)' : '(1 = 0)';
    $kzDahil = "(NOT $kurYok AND NOT $malYok)";
    $malYokGrup = "(NOT $kurYok AND $malYok)";
    $tlIfade = "ROUND(COALESCE(h.tutar, 0) * CASE WHEN h.dov_kuru > 0 THEN h.dov_kuru ELSE 1 END + COALESCE(h.kdv_tutari, 0), 2)";
    $malIfade = "ROUND(COALESCE(h.maliyet_tutar, 0), 2)";
    $top = $pdo->prepare("SELECT COUNT(*) AS fatura, COALESCE(SUM(h.palet),0) AS palet, COALESCE(SUM(h.adet),0) AS adet, COALESCE(SUM(h.safi),0) AS safi,
        COALESCE(SUM(h.fire),0) AS fire, COALESCE(SUM(h.net),0) AS net,
        COALESCE(SUM($malIfade),0) AS maliyet,
        COALESCE(SUM(CASE WHEN $kurYok THEN 0 ELSE $tlIfade END),0) AS tl_tutar,
        COALESCE(SUM(CASE WHEN $kzDahil THEN $tlIfade ELSE 0 END),0) AS kz_tutar,
        COALESCE(SUM(CASE WHEN $kzDahil THEN $malIfade ELSE 0 END),0) AS kz_maliyet,
        COALESCE(SUM(CASE WHEN $kzDahil THEN 1 ELSE 0 END),0) AS kz_fatura,
        COALESCE(SUM(CASE WHEN $kzDahil THEN $tlIfade - $malIfade ELSE 0 END),0) AS kz,
        COALESCE(SUM(CASE WHEN $malYokGrup THEN 1 ELSE 0 END),0) AS maliyetsiz,
        COALESCE(SUM(CASE WHEN $malYokGrup THEN $tlIfade ELSE 0 END),0) AS maliyetsiz_tutar,
        COALESCE(SUM(CASE WHEN $kurYok THEN 1 ELSE 0 END),0) AS kur_yok,
        COALESCE(SUM(CASE WHEN $kurYok THEN $malIfade ELSE 0 END),0) AS kur_yok_maliyet
        FROM sebo_ihracat_faturalari h $where$etkin");
    $top->execute($p);
    $t = $top->fetch(PDO::FETCH_ASSOC) ?: [];
    $dv = $pdo->prepare("SELECT COALESCE(h.dov_kodu, '') AS dov_kodu, COUNT(*) AS fatura, COALESCE(SUM(h.tutar),0) AS tutar, COALESCE(SUM(h.kdv_tutari),0) AS kdv, COALESCE(SUM(h.avans),0) AS avans FROM sebo_ihracat_faturalari h $where$etkin GROUP BY COALESCE(h.dov_kodu, '') ORDER BY 1");
    $dv->execute($p);

    $sayfaBoy = $limit === null ? SEBO_FATURA_SAYFA : max(0, $limit);
    $sinirSql = '';
    if ($sayfaBoy > 0) {
        $ofs = ($f['sayfa'] - 1) * $sayfaBoy;
        $sinirSql = " LIMIT $sayfaBoy OFFSET $ofs";
    }
    $st = $pdo->prepare("SELECT h.*, (SELECT COUNT(*) FROM sebo_ihracat_fatura_detaylari d WHERE d.belge_ref = h.sebo_ref) AS satir_say
        FROM sebo_ihracat_faturalari h $where ORDER BY h.tarih DESC, h.sebo_ref DESC$sinirSql");
    $st->execute($p);
    $satirlar = $st->fetchAll(PDO::FETCH_ASSOC);
    $ekler = sebo_fatura_ek_oku($pdo, array_map(static fn(array $r): int => (int)$r['sebo_ref'], $satirlar));
    foreach ($satirlar as &$r) {
        $r['masraf_tutar'] = $ekler[(int)$r['sebo_ref']]['masraf_tutar'] ?? null;
        $r['net_tutar'] = $ekler[(int)$r['sebo_ref']]['net_tutar'] ?? null;
    }
    unset($r);
    return [
        'satirlar' => $satirlar,
        'toplam' => [
            'fatura' => (int)($t['fatura'] ?? 0), 'palet' => (float)($t['palet'] ?? 0), 'adet' => (float)($t['adet'] ?? 0),
            'safi' => (float)($t['safi'] ?? 0), 'fire' => (float)($t['fire'] ?? 0), 'net' => (float)($t['net'] ?? 0),
            'maliyet' => round((float)($t['maliyet'] ?? 0), 2), 'tl_tutar' => round((float)($t['tl_tutar'] ?? 0), 2),
            'kz' => round((float)($t['kz'] ?? 0), 2), 'kz_tutar' => round((float)($t['kz_tutar'] ?? 0), 2),
            'kz_maliyet' => round((float)($t['kz_maliyet'] ?? 0), 2), 'kz_fatura' => (int)($t['kz_fatura'] ?? 0),
            'maliyetsiz' => (int)($t['maliyetsiz'] ?? 0), 'maliyetsiz_tutar' => round((float)($t['maliyetsiz_tutar'] ?? 0), 2),
            'kur_yok' => (int)($t['kur_yok'] ?? 0), 'kur_yok_maliyet' => round((float)($t['kur_yok_maliyet'] ?? 0), 2),
        ],
        'doviz' => $dv->fetchAll(PDO::FETCH_ASSOC),
        'adet_baslik' => $adetBaslik,
    ];
}

/**
 * Tek fatura: başlık + satırlar (+ bağlı SEBO araç yüklemesinin aynadaki belge no'su ve fatura bağı) + maliyet satırları + denetim.
 * @return array{baslik:array<string,mixed>,satirlar:list<array<string,mixed>>,maliyet:list<array<string,mixed>>,denetim:list<array{ad:string,ok:bool,deger:string}>}|null
 */
function sebo_fatura_detay(PDO $pdo, int $ref): ?array
{
    $st = $pdo->prepare('SELECT * FROM sebo_ihracat_faturalari WHERE sebo_ref = ?');
    $st->execute([$ref]);
    $b = $st->fetch(PDO::FETCH_ASSOC);
    if (!$b) return null;
    $yukVar = sebo_yukleme_hazir($pdo);
    $sql = $yukVar
        ? 'SELECT d.*, y.belge_no AS yk_belge_no, y.ftr_ref AS yk_ftr_ref, y.plaka AS yk_plaka, y.silindi AS yk_silindi FROM sebo_ihracat_fatura_detaylari d
           LEFT JOIN sebo_yukleme_fisleri y ON y.sebo_ref = d.yukleme_ref AND d.yukleme_ref > 0 WHERE d.belge_ref = ? ORDER BY d.satir_no, d.sebo_ref'
        : 'SELECT d.*, NULL AS yk_belge_no, NULL AS yk_ftr_ref, NULL AS yk_plaka, NULL AS yk_silindi FROM sebo_ihracat_fatura_detaylari d WHERE d.belge_ref = ? ORDER BY d.satir_no, d.sebo_ref';
    $st = $pdo->prepare($sql);
    $st->execute([$ref]);
    $satirlar = $st->fetchAll(PDO::FETCH_ASSOC);
    // Ek alanlar (ajan 1.30.0): okunmamışsa null; satırın palet_tanimlari null ise palet bağı bilinmiyor demektir.
    $ek = sebo_fatura_ek_oku($pdo, [$ref])[$ref] ?? null;
    $b['net_tutar'] = $ek['net_tutar'] ?? null;
    $b['masraf_tutar'] = $ek['masraf_tutar'] ?? null;
    $b['notlar'] = $ek['notlar'] ?? '';
    $plt = $ek === null || $ek['palet_refleri'] === '' ? [] : (array)json_decode($ek['palet_refleri'], true);
    foreach ($satirlar as &$r) $r['palet_tanimlari'] = isset($plt[$r['sebo_ref']]) ? sebo_fatura_palet_tanimlari((string)$plt[$r['sebo_ref']]) : null;
    unset($r);
    $st = $pdo->prepare('SELECT * FROM sebo_ihracat_fatura_maliyetleri WHERE belge_ref = ? ORDER BY grubu, urun_ref, sebo_ref');
    $st->execute([$ref]);
    $maliyet = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($maliyet as &$m) {   // tanım kartı gruba göre ambalaj (B) ya da palettir (C); adı kart çözümünde bulunsun
        if ((string)$m['grubu'] === 'B') $m['ambalaj_ref'] = $m['tanim_ref'];
        elseif ((string)$m['grubu'] === 'C') $m['palet_ref'] = $m['tanim_ref'];
    }
    unset($m);
    return ['baslik' => $b, 'satirlar' => $satirlar, 'maliyet' => $maliyet, 'denetim' => sebo_fatura_denetim($b, $satirlar, $maliyet, $yukVar)];
}

/**
 * SEBO'nun kendi toplam kuralı aynada da tutuyor mu? (Gerçek SEBO kopyasında 468 faturanın hepsinde doğrulandı.)
 * Adet/Daralı/Dara/Safi/Fire/Net/Tutar = satır toplamı · Palet = satırların EN BÜYÜK palet değeri (satır, yüklemenin palet
 * sayısını taşır; toplanmaz) · Net = Safi − Fire · KDV = Tutar × oran / 100 · Maliyet = maliyet satırları toplamı ·
 * satırın yüklemesi aynada ve bu faturaya bağlı. İptal faturada satır yoktur (SEBO siler; aynada iptalden önceki hâli kalır) → denetim yok.
 * $maliyetDahil=false iken maliyet kuralı listelenmez (maliyet içerik yetkisi yoksa).
 * @return list<array{ad:string,ok:bool,deger:string}>
 */
function sebo_fatura_denetim(array $b, array $satirlar, array $maliyet, bool $yukVar, bool $maliyetDahil = true): array
{
    if ((int)$b['iptal'] === 1) return [];
    $top = static fn(array $l, string $k): float => array_sum(array_map(static fn(array $r): float => (float)($r[$k] ?? 0), $l));
    $esit = static fn(mixed $a, float $b, float $tol = 0.0005): bool => abs((float)($a ?? 0) - $b) < $tol;
    $tl = static fn(mixed $v): string => sebo_fatura_para($v);
    $enBuyukPalet = $satirlar ? max(array_map(static fn(array $r): float => (float)($r['palet'] ?? 0), $satirlar)) : 0.0;
    $o = [['ad' => 'Palet = satırlardaki en büyük palet', 'ok' => $esit($b['palet'], $enBuyukPalet), 'deger' => sebo_palet_kg($b['palet']) . ' / ' . sebo_palet_kg($enBuyukPalet)]];
    foreach (['adet' => 'Adet', 'darali' => 'Daralı', 'dara' => 'Dara', 'safi' => 'Safi', 'fire' => 'Fire', 'net' => 'Net'] as $k => $ad) {
        $o[] = ['ad' => "$ad = satır toplamı", 'ok' => $esit($b[$k], $top($satirlar, $k)), 'deger' => sebo_palet_kg($b[$k]) . ' / ' . sebo_palet_kg($top($satirlar, $k))];
    }
    $o[] = ['ad' => 'Tutar = satır toplamı', 'ok' => $esit($b['tutar'], $top($satirlar, 'tutar'), 0.01), 'deger' => $tl($b['tutar']) . ' / ' . $tl($top($satirlar, 'tutar'))];
    $o[] = ['ad' => 'Net = Safi − Fire', 'ok' => $esit($b['net'], (float)($b['safi'] ?? 0) - (float)($b['fire'] ?? 0)), 'deger' => sebo_palet_kg($b['net']) . ' / ' . sebo_palet_kg((float)($b['safi'] ?? 0) - (float)($b['fire'] ?? 0))];
    $kdvBek = round((float)($b['tutar'] ?? 0) * (float)($b['kdv_orani'] ?? 0) / 100, 2);
    $o[] = ['ad' => 'KDV = Tutar × oran', 'ok' => $esit($b['kdv_tutari'], $kdvBek, 0.011), 'deger' => $tl($b['kdv_tutari']) . ' / ' . $tl($kdvBek) . ' (%' . sebo_fatura_oran($b['kdv_orani']) . ')'];
    if (($b['net_tutar'] ?? null) !== null) {
        $netBek = round((float)($b['tutar'] ?? 0) - (float)($b['masraf_tutar'] ?? 0), 2);
        $o[] = ['ad' => 'Net tutar = Tutar − Masraf', 'ok' => $esit($b['net_tutar'], $netBek, 0.011), 'deger' => $tl($b['net_tutar']) . ' / ' . $tl($netBek)];
    }
    if ($maliyetDahil) {
        $o[] = ['ad' => 'Maliyet = maliyet satırları toplamı', 'ok' => $esit($b['maliyet_tutar'], $top($maliyet, 'tutar'), 0.01), 'deger' => $tl($b['maliyet_tutar']) . ' / ' . $tl($top($maliyet, 'tutar'))];
    }
    if ($yukVar) {
        $bagli = array_filter($satirlar, static fn(array $r): bool => (int)($r['yukleme_ref'] ?? 0) > 0);
        $aynada = array_filter($bagli, static fn(array $r): bool => $r['yk_belge_no'] !== null);
        $farkli = array_filter($aynada, static fn(array $r): bool => (int)($r['yk_ftr_ref'] ?? 0) > 0 && (int)$r['yk_ftr_ref'] !== (int)$b['sebo_ref']);
        $bekleyen = array_filter($aynada, static fn(array $r): bool => (int)($r['yk_ftr_ref'] ?? 0) === 0);
        $o[] = ['ad' => 'Satırların araç yüklemesi aynada', 'ok' => count($aynada) === count($bagli), 'deger' => count($aynada) . ' / ' . count($bagli)];
        // Yükleme aynası ayrı turda tazelenir: fatura işareti henüz boş (0) olan yükleme "bekliyor"dur; hata yalnız BAŞKA faturaya işaretli olması.
        $o[] = ['ad' => 'Araç yüklemesi bu faturaya bağlı', 'ok' => $farkli === [], 'deger' => (count($aynada) - count($farkli) - count($bekleyen)) . ' / ' . count($aynada)
            . ($bekleyen ? ' · ' . count($bekleyen) . ' yüklemenin fatura işareti aynaya henüz yansımadı' : '')
            . ($farkli ? ' · ' . count($farkli) . ' yükleme başka faturaya bağlı' : '')];
    }
    return $o;
}

/** Maliyet satırlarını gruba (A/B/C/D) göre toplar. @return array<string,array{ad:string,satirlar:list<array<string,mixed>>,tutar:float}> */
function sebo_fatura_maliyet_gruplari(array $maliyet): array
{
    $o = [];
    foreach ($maliyet as $r) {
        $g = (string)($r['grubu'] ?? '');
        $o[$g] ??= ['ad' => SEBO_FATURA_MALIYET_GRUPLARI[$g] ?? ('Grup ' . ($g !== '' ? $g : '?')), 'satirlar' => [], 'tutar' => 0.0];
        $o[$g]['satirlar'][] = $r;
        $o[$g]['tutar'] += (float)($r['tutar'] ?? 0);
    }
    ksort($o);
    return $o;
}

/** Döviz faturasında kur girilmemiş mi? SEBO boş kuru 1 yazar; o zaman TL tutarı döviz tutarına eşit çıkar ve yanlıştır. */
function sebo_fatura_kur_yok(array $b): bool
{
    $kod = (string)($b['dov_kodu'] ?? '');
    $kur = $b['dov_kuru'] ?? null;
    return $kod !== '' && $kod !== 'TL' && ($kur === null || (float)$kur <= 0 || abs((float)$kur - 1.0) < 1e-9);
}

/** Oran gösterimi (KDV %): gereksiz sıfırsız ondalık (18 · 0,5 · 18,5). */
function sebo_fatura_oran(mixed $v): string
{
    return $v === null || $v === '' ? '0' : rtrim(rtrim(number_format((float)$v, 2, ',', '.'), '0'), ',');
}

/** SEBO "TLTutar": tutar × döviz kuru + KDV (TL faturada kur 1). Maliyet SEBO'da her zaman TL'dir. */
function sebo_fatura_tl_tutar(array $b): float
{
    $kur = (float)($b['dov_kuru'] ?? 0);
    return round((float)($b['tutar'] ?? 0) * ($kur > 0 ? $kur : 1.0) + (float)($b['kdv_tutari'] ?? 0), 2);
}

/** Para gösterimi: iki ondalık, binlik nokta, ondalık virgül (TR). */
function sebo_fatura_para(mixed $v): string
{
    return $v === null || $v === '' ? '' : number_format((float)$v, 2, ',', '.');
}

/** Ekran üstü durum: ayna sayısı, son senkron, ilerleme noktası. */
function sebo_fatura_durum(PDO $pdo): array
{
    $st = $pdo->prepare('SELECT son_ref, son_damga, son_uzlastirma, ozet FROM sebo_sync_state WHERE kapsam = ?');
    $st->execute(['fatura']);
    $s = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    return [
        'aktif'     => (int)$pdo->query('SELECT COUNT(*) FROM sebo_ihracat_faturalari WHERE silindi = 0')->fetchColumn(),
        'gecerli'   => (int)$pdo->query('SELECT COUNT(*) FROM sebo_ihracat_faturalari WHERE silindi = 0 AND iptal = 0')->fetchColumn(),
        'silinen'   => (int)$pdo->query('SELECT COUNT(*) FROM sebo_ihracat_faturalari WHERE silindi = 1')->fetchColumn(),
        'son_damga' => $s['son_damga'] ?? null,
        'son_tam'   => $s['son_uzlastirma'] ?? null,
        'gunce'     => isset($s['son_ref']) ? (int)$s['son_ref'] : null,
        'ozet'      => (string)($s['ozet'] ?? ''),
    ];
}

/** Kart çözümünde kullanılan alanlar (maliyet satırında stok_ref = malzeme/hizmet kartı, urun_ref = maliyetin ait olduğu ürün). */
function sebo_fatura_kart_alanlari(): array
{
    return [['cari', 'cari_ref'], ['sube', 'sube_ref'], ['stok', 'stok_ref'], ['ambalaj', 'ambalaj_ref'], ['stok', 'urun_ref'], ['palet', 'palet_ref']];
}
