<?php
// =========================================================
// config/sebo_kasa_core.php — SEBO köprüsü: KASA FİŞİ aynası (include-only; yalnız fonksiyon bildirir)
//
// SEBO KASAHAREKET → sebo_kasa_hareketleri (salt okunur ikiz). Her kasa hareketi tek kayıttır (satırı yok);
// GUNCE 'KF' kaydının BELGE_REF'i KASAHAREKET.REF'tir. Kasa adı (KASATANIM) ve hareket tipi adı (KASAHAREKETTIP) okumada birleşir.
// 1) Köprü ucu eylemleri (sebo_kopru_istek dağıtır): kasa · kasa_sil · kasa_tam_bitti.
//    İlerleme noktası (son işlenen GUNCE.REF, BELGE_TIPI 'KF') sitede: sebo_sync_state['kasa'].son_ref.
// 2) Ekran (sebo_kasa_fisleri.php): kasa defteri — süzgeç, giren/çıkan toplamları, devir ve yürüyen bakiye.
// SEBO değerleri OLDUĞU GİBİ saklanır (yalnız kırpma). Firebird'e BAĞLANMAZ, SEBO'ya hiçbir şey yazmaz.
// Ayrıntı: docs/SEBO_MUHASEBE_AYNA.md
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

require_once __DIR__ . '/sebo_palet_core.php';   // ortak doğrulayıcılar + kart çözümü

const SEBO_KASA_ETKIN_SQL = "(h.etkisiz = 0 OR h.belge_tipi = 'KV')";   // ETKISIZ virman satırı karşı kasanın girişidir
const SEBO_KASA_ISTEK_AZAMI = 1000;   // tek istekte en çok hareket (ajan 500'lük sayfa gönderir)
const SEBO_KASA_SAYFA = 200;          // ekranda sayfa başına hareket

/** Sayfa kapısı: yönetici ya da Roller'de muhasebe.sebo_kasa_fisleri.read (varsayılan KAPALI). */
function sebo_kasa_can(): bool
{
    return function_exists('muhasebe_sayfa_can') && muhasebe_sayfa_can('sebo_kasa_fisleri');
}

/** Ayna kolonları (sebo_ref hariç, tablo sırasıyla). $ek = true ise v787 ek kolonları da dahildir. */
function sebo_kasa_kolonlar(bool $ek = false): array
{
    $k = ['tarih', 'belge_no', 'belge_tipi', 'belge_ref', 'kasa_ref', 'kasa_adi', 'cari_ref', 'hareket_tipi_ref', 'hareket_tipi_adi', 'giren', 'cikan',
          'virman_kasa_ref', 'ters_ref', 'ozel_kodu', 'aciklama', 'aciklama2', 'sube_ref', 'etkisiz', 'user_name', 'user_act', 'user_time', 'iptal', 'ozet_hash'];
    if ($ek) array_push($k, 'ilgi_bt', 'ilgi_ref', 'mh_fis_ref', 'hareket_sinifi', 'mf_olustur');
    return $k;
}

/**
 * Ajandan gelen kasa hareketini doğrular.
 * @return array<string,mixed>
 * @throws InvalidArgumentException
 */
function sebo_kasa_satir_normal(mixed $s, bool $ek = false): array
{
    if (!is_array($s)) throw new InvalidArgumentException('Kasa hareketi nesne olmalı.');
    $ref = sebo_palet_tamsayi($s['ref'] ?? null, 'ref', false);
    if ($ref <= 0) throw new InvalidArgumentException('ref pozitif olmalı.');
    $userAct = sebo_palet_metin($s['user_act'] ?? null, 20, 'user_act');
    $tam = static fn(string $k): ?int => sebo_palet_tamsayi($s[$k] ?? null, $k);
    $metin = static fn(string $k, int $uz): string => sebo_palet_metin($s[$k] ?? null, $uz, $k);
    $b = [
        'sebo_ref'         => $ref,
        'tarih'            => sebo_palet_tarih($s['tarih'] ?? null, 'tarih', false),
        'belge_no'         => $tam('belge_no'),
        'belge_tipi'       => $metin('belge_tipi', 4),
        'belge_ref'        => $tam('belge_ref'),
        'kasa_ref'         => $tam('kasa_ref'),
        'kasa_adi'         => $metin('kasa_adi', 60),
        'cari_ref'         => $tam('cari_ref'),
        'hareket_tipi_ref' => $tam('hareket_tipi_ref'),
        'hareket_tipi_adi' => $metin('hareket_tipi_adi', 40),
        'giren'            => sebo_palet_sayi($s['giren'] ?? null, 'giren'),
        'cikan'            => sebo_palet_sayi($s['cikan'] ?? null, 'cikan'),
        'virman_kasa_ref'  => $tam('virman_kasa_ref'),
        'ters_ref'         => $tam('ters_ref'),
        'ozel_kodu'        => $metin('ozel_kodu', 20),
        'aciklama'         => $metin('aciklama', 100),
        'aciklama2'        => $metin('aciklama2', 100),
        'sube_ref'         => $tam('sube_ref'),
        'etkisiz'          => (int)($tam('etkisiz') ?? 0) !== 0 ? 1 : 0,
        'user_name'        => $metin('user_name', 20),
        'user_act'         => $userAct,
        'user_time'        => sebo_palet_tarih($s['user_time'] ?? null, 'user_time', true),
        'iptal'            => sebo_palet_iptal_mi($userAct) ? 1 : 0,
    ];
    if ($ek) {
        $ekAlanlar = ['ilgi_bt', 'ilgi_ref', 'mh_fis_ref', 'hareket_sinifi', 'mf_olustur'];
        $ekVar = false;
        foreach ($ekAlanlar as $k) { if (array_key_exists($k, $s)) { $ekVar = true; break; } }
        $b['ilgi_bt'] = array_key_exists('ilgi_bt', $s) ? ($s['ilgi_bt'] === null ? null : $metin('ilgi_bt', 4)) : null;
        $b['ilgi_ref'] = array_key_exists('ilgi_ref', $s) ? $tam('ilgi_ref') : null;
        $b['mh_fis_ref'] = array_key_exists('mh_fis_ref', $s) ? $tam('mh_fis_ref') : null;
        $b['hareket_sinifi'] = array_key_exists('hareket_sinifi', $s) ? $tam('hareket_sinifi') : null;
        $b['mf_olustur'] = array_key_exists('mf_olustur', $s) && $s['mf_olustur'] !== null && $s['mf_olustur'] !== '' ? ((int)$tam('mf_olustur') !== 0 ? 1 : 0) : null;
        $ozet = $ekVar ? $b : array_diff_key($b, array_flip($ekAlanlar));
        $b['ozet_hash'] = sha1((string)json_encode($ozet, JSON_UNESCAPED_UNICODE));
    } else {
        $b['ozet_hash'] = sha1((string)json_encode($b, JSON_UNESCAPED_UNICODE));
    }
    return $b;
}

// ---------------------------------------------------------------------------
// Köprü ucu eylemleri
// ---------------------------------------------------------------------------

/** İlerleme noktası (son işlenen GUNCE.REF, 'KF'); hiç tam okuma bitmemişse ya da ayna kurulu değilse null. */
function sebo_kasa_gunce_konum(PDO $pdo): ?int
{
    if (!sebo_kasa_hazir($pdo)) return null;
    $v = $pdo->query("SELECT son_ref FROM sebo_sync_state WHERE kapsam = 'kasa'")->fetchColumn();
    return ($v === false || $v === null) ? null : (int)$v;
}

/** İlerleme noktasını yazar (yalnız İLERİ; geri gitmez). */
function sebo_kasa_gunce_yaz(PDO $pdo, int $gunceRef, bool $tam, string $ozet): void
{
    $simdi = date('Y-m-d H:i:s');
    $kayit = (int)$pdo->query('SELECT COUNT(*) FROM sebo_kasa_hareketleri WHERE silindi = 0')->fetchColumn();
    $st = $pdo->prepare('UPDATE sebo_sync_state SET son_ref = CASE WHEN son_ref IS NULL OR son_ref < ? THEN ? ELSE son_ref END, son_damga = ?, kayit_say = ?, ozet = ?, guncelleme = ?'
        . ($tam ? ', son_uzlastirma = ?' : '') . " WHERE kapsam = 'kasa'");
    $st->execute($tam ? [$gunceRef, $gunceRef, $simdi, $kayit, $ozet, $simdi, $simdi] : [$gunceRef, $gunceRef, $simdi, $kayit, $ozet, $simdi]);
    if ($st->rowCount() === 0) {
        $pdo->prepare('INSERT INTO sebo_sync_state (kapsam, son_ref, son_damga, son_uzlastirma, kayit_say, ozet, guncelleme) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute(['kasa', $gunceRef, $simdi, $tam ? $simdi : null, $kayit, $ozet, $simdi]);
    }
}

/** @throws InvalidArgumentException */
function sebo_kasa_kurulu(PDO $pdo): void
{
    if (!sebo_kasa_hazir($pdo)) throw new InvalidArgumentException('kasa_kurulum: kasa fişi ayna tablosu kurulu değil (migrate.php › SEBO Köprüsü).');
}

/** Eylem `kasa`: {satirlar:[…], tam_kimlik?:string, gunce_ref?:int} */
function sebo_kopru_kasa(PDO $pdo, array $veri): array
{
    sebo_kasa_kurulu($pdo);
    $satirlar = $veri['satirlar'] ?? null;
    if (!is_array($satirlar) || count($satirlar) > SEBO_KASA_ISTEK_AZAMI) throw new InvalidArgumentException('satirlar listesi yok ya da çok uzun.');
    $tamKimlik = sebo_palet_metin($veri['tam_kimlik'] ?? null, 40, 'tam_kimlik');
    if ($tamKimlik !== '' && !preg_match('/^[A-Za-z0-9_-]{8,40}$/', $tamKimlik)) throw new InvalidArgumentException('tam_kimlik geçersiz.');
    $gunce = isset($veri['gunce_ref']) ? sebo_palet_tamsayi($veri['gunce_ref'], 'gunce_ref') : null;

    $ek = sebo_kasa_ek_hazir($pdo);
    $normal = [];
    foreach ($satirlar as $s) { $n = sebo_kasa_satir_normal($s, $ek); $normal[$n['sebo_ref']] = $n; }
    $mevcut = [];
    foreach (array_chunk(array_keys($normal), 500) as $parca) {
        $st = $pdo->prepare('SELECT id, sebo_ref, ozet_hash, silindi FROM sebo_kasa_hareketleri WHERE sebo_ref IN (' . implode(',', array_fill(0, count($parca), '?')) . ')');
        $st->execute($parca);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $mevcut[(int)$r['sebo_ref']] = $r;
    }
    $kol = sebo_kasa_kolonlar($ek);
    $simdi = date('Y-m-d H:i:s');
    $yeni = $degisen = $ayni = 0;
    $pdo->beginTransaction();
    $ins = $pdo->prepare('INSERT INTO sebo_kasa_hareketleri (sebo_ref, ' . implode(', ', $kol) . ', tam_kimlik, silindi, ilk_gorulme, son_gorulme, degisme) VALUES (?, '
        . implode(', ', array_fill(0, count($kol), '?')) . ', ?, 0, ?, ?, ?)');
    $upd = $pdo->prepare('UPDATE sebo_kasa_hareketleri SET ' . implode(' = ?, ', $kol) . " = ?, tam_kimlik = CASE WHEN ? = '' THEN tam_kimlik ELSE ? END, silindi = 0, son_gorulme = ?, degisme = ? WHERE id = ?");
    $gor = $pdo->prepare("UPDATE sebo_kasa_hareketleri SET tam_kimlik = CASE WHEN ? = '' THEN tam_kimlik ELSE ? END, son_gorulme = ? WHERE id = ?");
    foreach ($normal as $ref => $b) {
        $deg = array_map(static fn(string $k) => $b[$k], $kol);
        $m = $mevcut[$ref] ?? null;
        if ($m !== null && (string)$m['ozet_hash'] === $b['ozet_hash'] && (int)$m['silindi'] === 0) {
            $gor->execute([$tamKimlik, $tamKimlik, $simdi, (int)$m['id']]);
            $ayni++;
            continue;
        }
        if ($m === null) { $ins->execute(array_merge([$ref], $deg, [$tamKimlik, $simdi, $simdi, $simdi])); $yeni++; }
        else { $upd->execute(array_merge($deg, [$tamKimlik, $tamKimlik, $simdi, $simdi, (int)$m['id']])); $degisen++; }
    }
    if ($gunce !== null) sebo_kasa_gunce_yaz($pdo, $gunce, false, "artımlı: yeni $yeni · değişen $degisen · aynı $ayni");
    $pdo->commit();
    sebo_sg_tetik($pdo, 'kasa');   // v719: Kasa Fişleri eşitlemesi (kapalıysa bir şey yapmaz)
    return ['yeni' => $yeni, 'degisen' => $degisen, 'ayni' => $ayni];
}

/** Eylem `kasa_sil`: {refler:[int…], gunce_ref?} — SEBO'da artık olmayan hareketler silindi=1 (ayna satırı kalır). */
function sebo_kopru_kasa_sil(PDO $pdo, array $veri): array
{
    sebo_kasa_kurulu($pdo);
    $refler = $veri['refler'] ?? null;
    if (!is_array($refler) || count($refler) > SEBO_KOPRU_SATIR_AZAMI) throw new InvalidArgumentException('refler listesi yok ya da çok uzun.');
    $refler = array_values(array_unique(array_map(static fn($r) => sebo_palet_tamsayi($r, 'ref', false), $refler)));
    $gunce = isset($veri['gunce_ref']) ? sebo_palet_tamsayi($veri['gunce_ref'], 'gunce_ref') : null;
    $simdi = date('Y-m-d H:i:s');
    $silinen = 0;
    $pdo->beginTransaction();
    foreach (array_chunk($refler, 500) as $parca) {
        $st = $pdo->prepare('UPDATE sebo_kasa_hareketleri SET silindi = 1, degisme = ? WHERE silindi = 0 AND sebo_ref IN (' . implode(',', array_fill(0, count($parca), '?')) . ')');
        $st->execute(array_merge([$simdi], $parca));
        $silinen += $st->rowCount();
    }
    if ($gunce !== null) sebo_kasa_gunce_yaz($pdo, $gunce, false, "artımlı: SEBO'da silinen $silinen");
    $pdo->commit();
    sebo_sg_tetik($pdo, 'kasa');
    return ['silinen' => $silinen];
}

/** Eylem `kasa_tam_bitti`: {tam_kimlik, gunce_ref, okunan} — sayılar tutarsa bu turda görülmeyenler silindi=1. */
function sebo_kopru_kasa_tam_bitti(PDO $pdo, array $veri): array
{
    sebo_kasa_kurulu($pdo);
    $tamKimlik = sebo_palet_metin($veri['tam_kimlik'] ?? null, 40, 'tam_kimlik');
    if (!preg_match('/^[A-Za-z0-9_-]{8,40}$/', $tamKimlik)) throw new InvalidArgumentException('tam_kimlik geçersiz.');
    $gunce = sebo_palet_tamsayi($veri['gunce_ref'] ?? null, 'gunce_ref', false);
    $okunan = sebo_palet_tamsayi($veri['okunan'] ?? null, 'okunan', false);
    $gorulen = $pdo->prepare('SELECT COUNT(*) FROM sebo_kasa_hareketleri WHERE tam_kimlik = ?');
    $gorulen->execute([$tamKimlik]);
    $g = (int)$gorulen->fetchColumn();
    // Güvenlik: okunan sayı ile bu turda işaretlenen sayı tutmuyorsa (eksik parça) silme işaretlenmez.
    if ($g !== $okunan) throw new InvalidArgumentException("tam tur eksik: okunan $okunan, sitede görülen $g — silme işaretlenmedi.");
    $simdi = date('Y-m-d H:i:s');
    $pdo->beginTransaction();
    $st = $pdo->prepare('UPDATE sebo_kasa_hareketleri SET silindi = 1, degisme = ? WHERE silindi = 0 AND tam_kimlik <> ?');
    $st->execute([$simdi, $tamKimlik]);
    $silinen = $st->rowCount();
    sebo_kasa_gunce_yaz($pdo, $gunce, true, "tam okuma: $okunan hareket · silinen $silinen");
    $pdo->commit();
    sebo_sg_tetik($pdo, 'kasa');
    return ['silinen' => $silinen, 'okunan' => $okunan];
}

// ---------------------------------------------------------------------------
// Ekran
// ---------------------------------------------------------------------------

/** @return array{bas:string,bit:string,kasa:string,tip:string,belge:string,cari:string,silinen:bool,sayfa:int} */
function sebo_kasa_suzgec(array $get): array
{
    $tarih = static fn($v): string => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : '';
    $bas = $tarih($get['bas'] ?? null);
    $bit = $tarih($get['bit'] ?? null);
    if ($bas === '' && $bit === '') { $bit = date('Y-m-d'); $bas = date('Y-m-d', strtotime('-29 days')); }
    $metin = static fn($v, int $uz): string => is_string($v) ? mb_substr(trim($v), 0, $uz) : '';
    $sayi = static fn($v): string => is_string($v) && preg_match('/^\d{1,12}$/', $v) ? $v : '';
    return [
        'bas' => $bas, 'bit' => $bit, 'kasa' => $sayi($get['kasa'] ?? null), 'tip' => $sayi($get['tip'] ?? null),
        'belge' => preg_replace('/\D+/', '', $metin($get['belge'] ?? null, 12)) ?? '',
        'cari' => $metin($get['cari'] ?? null, 60),
        'silinen' => !empty($get['silinen']), 'sayfa' => min(100000, max(1, (int)($get['sayfa'] ?? 1))),
    ];
}

/**
 * Bakiye yalnız kasa defteri süzgecinde anlamlıdır (tarih + kasa); tip / cari / belge süzgeci varken yürüyen bakiye gösterilmez.
 */
function sebo_kasa_bakiye_anlamli(array $f): bool
{
    return $f['tip'] === '' && $f['belge'] === '' && $f['cari'] === '' && !$f['silinen'];
}

/**
 * Liste (kasa defteri): tarih + REF sırasıyla. Toplam giren/çıkan; devir = başlangıçtan ÖNCEKİ etkin hareketlerin giren − çıkan'ı;
 * yürüyen bakiye = devir + bu sayfadan önceki satırlar + satırın kendisi. İptal ve SEBO'da silinen hareketler toplam/bakiye DIŞI; ETKISIZ hareket yalnız
 * virmanın karşı kasadaki satırıysa (KV) sayılır: o kasaya giren para yalnız bu satırdadır.
 * @return array{satirlar:list<array<string,mixed>>,toplam:array{adet:int,giren:float,cikan:float},adet:int,devir:?float,bakiye_bas:?float}
 */
function sebo_kasa_liste(PDO $pdo, array $f): array
{
    $w = []; $p = [];
    if ($f['belge'] !== '') { $w[] = 'h.belge_no = ?'; $p[] = (int)$f['belge']; }
    else {
        if ($f['bas'] !== '') { $w[] = 'h.tarih >= ?'; $p[] = $f['bas']; }
        if ($f['bit'] !== '') { $w[] = 'h.tarih <= ?'; $p[] = $f['bit']; }
    }
    $kasaW = []; $kasaP = [];
    if ($f['kasa'] !== '') { $kasaW[] = 'h.kasa_ref = ?'; $kasaP[] = (int)$f['kasa']; }
    if ($f['tip'] !== '') { $w[] = 'h.hareket_tipi_ref = ?'; $p[] = (int)$f['tip']; }
    if ($f['cari'] !== '') {
        $w[] = "EXISTS (SELECT 1 FROM sebo_kartlar k WHERE k.tur = 'cari' AND k.sebo_anahtar = CONCAT('', h.cari_ref) AND (k.ad LIKE ? ESCAPE '!' OR k.kod LIKE ? ESCAPE '!'))";
        $desen = '%' . strtr($f['cari'], ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
        array_push($p, $desen, $desen);
    }
    if (!$f['silinen']) $w[] = 'h.silindi = 0';
    $w = array_merge($kasaW, $w); $p = array_merge($kasaP, $p);
    $where = $w ? 'WHERE ' . implode(' AND ', $w) : '';
    $etkin = ($w ? ' AND' : ' WHERE') . ' h.iptal = 0 AND h.silindi = 0 AND ' . SEBO_KASA_ETKIN_SQL;
    $say = $pdo->prepare("SELECT COUNT(*) FROM sebo_kasa_hareketleri h $where");
    $say->execute($p);
    $adet = (int)$say->fetchColumn();
    $top = $pdo->prepare("SELECT COUNT(*) AS adet, COALESCE(SUM(h.giren),0) AS giren, COALESCE(SUM(h.cikan),0) AS cikan FROM sebo_kasa_hareketleri h $where$etkin");
    $top->execute($p);
    $tr = $top->fetch(PDO::FETCH_ASSOC) ?: [];
    $toplam = ['adet' => (int)($tr['adet'] ?? 0), 'giren' => (float)($tr['giren'] ?? 0), 'cikan' => (float)($tr['cikan'] ?? 0)];

    $ofs = ($f['sayfa'] - 1) * SEBO_KASA_SAYFA;
    $devir = $bakiyeBas = null;
    if (sebo_kasa_bakiye_anlamli($f)) {
        $dw = array_merge($kasaW, ['h.iptal = 0', 'h.silindi = 0', SEBO_KASA_ETKIN_SQL]);
        $dp = $kasaP;
        if ($f['bas'] !== '') { $dw[] = 'h.tarih < ?'; $dp[] = $f['bas']; }
        else $dw[] = '1 = 0';
        $st = $pdo->prepare('SELECT COALESCE(SUM(h.giren),0) - COALESCE(SUM(h.cikan),0) FROM sebo_kasa_hareketleri h WHERE ' . implode(' AND ', $dw));
        $st->execute($dp);
        $devir = (float)$st->fetchColumn();
        $bakiyeBas = $devir;
        if ($ofs > 0) {
            $st = $pdo->prepare("SELECT COALESCE(SUM(x.g),0) - COALESCE(SUM(x.c),0) FROM (SELECT CASE WHEN h.iptal = 0 AND " . SEBO_KASA_ETKIN_SQL . " THEN h.giren ELSE 0 END AS g,
                CASE WHEN h.iptal = 0 AND " . SEBO_KASA_ETKIN_SQL . " THEN h.cikan ELSE 0 END AS c FROM sebo_kasa_hareketleri h $where ORDER BY h.tarih, h.sebo_ref LIMIT $ofs) x");
            $st->execute($p);
            $bakiyeBas += (float)$st->fetchColumn();
        }
    }
    $st = $pdo->prepare("SELECT h.* FROM sebo_kasa_hareketleri h $where ORDER BY h.tarih, h.sebo_ref LIMIT " . SEBO_KASA_SAYFA . " OFFSET $ofs");
    $st->execute($p);
    $satirlar = $st->fetchAll(PDO::FETCH_ASSOC);
    if ($bakiyeBas !== null) {
        $b = $bakiyeBas;
        foreach ($satirlar as &$r) {
            if ((int)$r['iptal'] === 0 && ((int)$r['etkisiz'] === 0 || trim((string)$r['belge_tipi']) === 'KV') && (int)$r['silindi'] === 0) $b += (float)($r['giren'] ?? 0) - (float)($r['cikan'] ?? 0);
            $r['bakiye'] = $b;
        }
        unset($r);
    }
    return ['satirlar' => $satirlar, 'toplam' => $toplam, 'adet' => $adet, 'devir' => $devir, 'bakiye_bas' => $bakiyeBas];
}

/** Süzgeç seçenekleri: aynadaki kasalar ve hareket tipleri (SEBO adlarıyla). @return array{kasa:array<int,string>,tip:array<int,string>} */
function sebo_kasa_secenekler(PDO $pdo): array
{
    $o = ['kasa' => [], 'tip' => []];
    foreach ($pdo->query('SELECT kasa_ref, MAX(kasa_adi) AS ad FROM sebo_kasa_hareketleri WHERE kasa_ref IS NOT NULL GROUP BY kasa_ref ORDER BY kasa_ref') as $r) {
        $o['kasa'][(int)$r['kasa_ref']] = (string)$r['ad'] !== '' ? (string)$r['ad'] : ('KASA ' . (int)$r['kasa_ref']);
    }
    foreach ($pdo->query('SELECT hareket_tipi_ref, MAX(hareket_tipi_adi) AS ad FROM sebo_kasa_hareketleri WHERE hareket_tipi_ref IS NOT NULL GROUP BY hareket_tipi_ref ORDER BY hareket_tipi_ref') as $r) {
        $o['tip'][(int)$r['hareket_tipi_ref']] = (string)$r['ad'] !== '' ? (string)$r['ad'] : ('TİP ' . (int)$r['hareket_tipi_ref']);
    }
    return $o;
}

/** Ekran üstü durum: ayna sayısı, son senkron, ilerleme noktası. */
function sebo_kasa_durum(PDO $pdo): array
{
    $s = $pdo->query("SELECT son_ref, son_damga, son_uzlastirma, ozet FROM sebo_sync_state WHERE kapsam = 'kasa'")->fetch(PDO::FETCH_ASSOC) ?: [];
    return [
        'aktif'     => (int)$pdo->query('SELECT COUNT(*) FROM sebo_kasa_hareketleri WHERE silindi = 0')->fetchColumn(),
        'silinen'   => (int)$pdo->query('SELECT COUNT(*) FROM sebo_kasa_hareketleri WHERE silindi = 1')->fetchColumn(),
        'son_damga' => $s['son_damga'] ?? null,
        'son_tam'   => $s['son_uzlastirma'] ?? null,
        'gunce'     => isset($s['son_ref']) ? (int)$s['son_ref'] : null,
        'ozet'      => (string)($s['ozet'] ?? ''),
    ];
}
