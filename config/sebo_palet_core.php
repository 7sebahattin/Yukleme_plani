<?php
// =========================================================
// config/sebo_palet_core.php — SEBO köprüsü Faz 2: palet fişi AYNASI (include-only; yalnız fonksiyon bildirir)
//
// SEBO IHRACATPALET / IHRACATPALETDETAY → sebo_palet_fisleri / sebo_palet_detaylari (salt okunur ikiz).
// 1) Köprü ucu eylemleri (sebo_kopru_istek dağıtır): palet · palet_sil · palet_tam_bitti.
//    - palet: başlık + detay satırlarını upsert eder; özet değişmişse detay aynası yeniden yazılır.
//    - palet_sil: SEBO'da artık olmayan başlıklar `silindi = 1` (ayna satırı SİLİNMEZ; geçmiş görünür kalır).
//    - palet_tam_bitti: tam okuma turunda görülmeyen başlıklar `silindi = 1` + GUNCE ilerleme noktası.
//    İlerleme noktası (son işlenen GUNCE.REF) sitede tutulur: sebo_sync_state['palet'].son_ref — ajan her turda nabızla öğrenir.
// 2) Ekran (sebo_palet_fisleri.php): liste + süzgeç + toplamlar + SEBO kart adları ve yerel eşleme durumu.
// SEBO değerleri OLDUĞU GİBİ saklanır (yalnız kırpma; büyük harf dönüşümü YOK — sahip kararı 6).
// Firebird'e BAĞLANMAZ, SEBO'ya hiçbir şey yazmaz.
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

require_once __DIR__ . '/sebo_kopru_sema.php';
require_once __DIR__ . '/sebo_palet_esleme.php';   // ayna yazıldıktan sonra Palet Fişleri eşleştiricisi (anahtar kapalıysa hiçbir şey yapmaz)

const SEBO_PALET_ISTEK_AZAMI = 2000;   // tek istekte en çok başlık
const SEBO_PALET_SAYFA = 100;          // ekranda sayfa başına başlık

/** Sayfa kapısı: yönetici ya da Roller'de muhasebe.sebo_palet_fisleri.read (varsayılan KAPALI). */
function sebo_palet_can(): bool
{
    return function_exists('muhasebe_sayfa_can') && muhasebe_sayfa_can('sebo_palet_fisleri');
}

// ---------------------------------------------------------------------------
// Doğrulama / normalleştirme (ajandan gelen satır)
// ---------------------------------------------------------------------------

/** @throws InvalidArgumentException */
function sebo_palet_tamsayi(mixed $v, string $alan, bool $bos = true): ?int
{
    if ($v === null || $v === '') {
        if ($bos) return null;
        throw new InvalidArgumentException("$alan zorunlu.");
    }
    if (is_int($v)) return $v;
    if (is_string($v) && preg_match('/^-?\d{1,18}$/', trim($v))) return (int)trim($v);
    if (is_float($v) && floor($v) === $v && abs($v) < 1e15) return (int)$v;
    throw new InvalidArgumentException("$alan tam sayı olmalı.");
}

/** Sayısal değer metin olarak (ondalık kayıpsız; DECIMAL kolona yazılır). @throws InvalidArgumentException */
function sebo_palet_sayi(mixed $v, string $alan): ?string
{
    if ($v === null || $v === '') return null;
    if (is_int($v) || is_float($v)) $v = (string)$v;
    if (!is_string($v) || !preg_match('/^-?\d{1,12}(\.\d{1,6})?$/', trim($v))) throw new InvalidArgumentException("$alan sayı olmalı.");
    $v = trim($v);
    if (str_contains($v, '.')) $v = rtrim(rtrim($v, '0'), '.');
    return $v === '-0' ? '0' : $v;
}

/** @throws InvalidArgumentException */
function sebo_palet_metin(mixed $v, int $uz, string $alan): string
{
    if ($v === null) return '';
    if (!is_scalar($v)) throw new InvalidArgumentException("$alan metin olmalı.");
    $v = trim((string)$v);
    if (!mb_check_encoding($v, 'UTF-8')) throw new InvalidArgumentException("$alan geçerli UTF-8 değil.");
    return mb_substr($v, 0, $uz);
}

/** @throws InvalidArgumentException */
function sebo_palet_tarih(mixed $v, string $alan, bool $saatli): ?string
{
    if ($v === null || $v === '') return null;
    if (!is_string($v)) throw new InvalidArgumentException("$alan metin olmalı.");
    $v = trim($v);
    // Takvimde olmayan gün (2026-13-40) de reddedilir: MySQL sıkı kipte yazımı yarıda keser, gevşek kipte 0000-00-00 yazar.
    $gecerli = static fn(string $t): bool => checkdate((int)substr($t, 5, 2), (int)substr($t, 8, 2), (int)substr($t, 0, 4));
    if ($saatli) {
        if (!preg_match('/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2}:\d{2})/', $v, $m) || !$gecerli($m[1])) throw new InvalidArgumentException("$alan YYYY-AA-GG SS:DD:ss olmalı.");
        return $m[1] . ' ' . $m[2];
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || !$gecerli($v)) throw new InvalidArgumentException("$alan YYYY-AA-GG olmalı.");
    return $v;
}

/** SEBO'nun "İptal" eylemi mi? (USER_ACT CHAR(10); SEBO yazımı 'İptal'.) */
function sebo_palet_iptal_mi(string $userAct): bool
{
    return sebo_fold($userAct) === 'iptal';
}

/**
 * Ajandan gelen başlık + detay satırını doğrular. @return array{baslik:array<string,mixed>,detay:list<array<string,mixed>>}
 * @throws InvalidArgumentException
 */
function sebo_palet_satir_normal(mixed $s): array
{
    if (!is_array($s)) throw new InvalidArgumentException('Palet satırı nesne olmalı.');
    $ref = sebo_palet_tamsayi($s['ref'] ?? null, 'ref', false);
    if ($ref <= 0) throw new InvalidArgumentException('ref pozitif olmalı.');
    $userAct = sebo_palet_metin($s['user_act'] ?? null, 20, 'user_act');
    $b = [
        'sebo_ref'     => $ref,
        'tarih'        => sebo_palet_tarih($s['tarih'] ?? null, 'tarih', false),
        'belge_no'     => sebo_palet_tamsayi($s['belge_no'] ?? null, 'belge_no'),
        'parti_no'     => sebo_palet_metin($s['parti_no'] ?? null, 40, 'parti_no'),
        'cari_ref'     => sebo_palet_tamsayi($s['cari_ref'] ?? null, 'cari_ref'),
        'palet_ref'    => sebo_palet_tamsayi($s['palet_ref'] ?? null, 'palet_ref'),
        'plt_dara'     => sebo_palet_sayi($s['plt_dara'] ?? null, 'plt_dara'),
        'aciklama'     => sebo_palet_metin($s['aciklama'] ?? null, 160, 'aciklama'),
        'aciklama2'    => sebo_palet_metin($s['aciklama2'] ?? null, 160, 'aciklama2'),
        'yukleme_ref'  => sebo_palet_tamsayi($s['yukleme_ref'] ?? null, 'yukleme_ref'),
        'sube_ref'     => sebo_palet_tamsayi($s['sube_ref'] ?? null, 'sube_ref'),
        'trn_sube_ref' => sebo_palet_tamsayi($s['trn_sube_ref'] ?? null, 'trn_sube_ref'),
        'user_name'    => sebo_palet_metin($s['user_name'] ?? null, 20, 'user_name'),
        'user_act'     => $userAct,
        'user_time'    => sebo_palet_tarih($s['user_time'] ?? null, 'user_time', true),
        'iptal'        => sebo_palet_iptal_mi($userAct) ? 1 : 0,
    ];
    $detay = $s['detay'] ?? [];
    if (!is_array($detay) || count($detay) > 200) throw new InvalidArgumentException('detay listesi geçersiz.');
    $d = [];
    foreach ($detay as $x) {
        if (!is_array($x)) throw new InvalidArgumentException('Detay satırı nesne olmalı.');
        $dref = sebo_palet_tamsayi($x['ref'] ?? null, 'detay.ref', false);
        $d[$dref] = [
            'sebo_ref'    => $dref,
            'belge_ref'   => $ref,
            'cari_ref'    => sebo_palet_tamsayi($x['cari_ref'] ?? null, 'detay.cari_ref'),
            'stok_ref'    => sebo_palet_tamsayi($x['stok_ref'] ?? null, 'detay.stok_ref'),
            'ambalaj_ref' => sebo_palet_tamsayi($x['ambalaj_ref'] ?? null, 'detay.ambalaj_ref'),
            'amb_dara'    => sebo_palet_sayi($x['amb_dara'] ?? null, 'detay.amb_dara'),
            'adet'        => sebo_palet_sayi($x['adet'] ?? null, 'detay.adet'),
            'darali'      => sebo_palet_sayi($x['darali'] ?? null, 'detay.darali'),
            'dara'        => sebo_palet_sayi($x['dara'] ?? null, 'detay.dara'),
            'safi'        => sebo_palet_sayi($x['safi'] ?? null, 'detay.safi'),
        ];
    }
    ksort($d);
    $d = array_values($d);
    $b['ozet_hash'] = sha1((string)json_encode([$b, $d], JSON_UNESCAPED_UNICODE));
    return ['baslik' => $b, 'detay' => $d];
}

// ---------------------------------------------------------------------------
// Köprü ucu eylemleri
// ---------------------------------------------------------------------------

/** İlerleme noktası (son işlenen GUNCE.REF); hiç tam okuma bitmemişse null. */
function sebo_palet_gunce_konum(PDO $pdo): ?int
{
    if (!sebo_palet_hazir($pdo)) return null;
    $st = $pdo->prepare('SELECT son_ref FROM sebo_sync_state WHERE kapsam = ?');
    $st->execute(['palet']);
    $v = $st->fetchColumn();
    return ($v === false || $v === null) ? null : (int)$v;
}

/** İlerleme noktasını yazar (yalnız İLERİ; geri gitmez). */
function sebo_palet_gunce_yaz(PDO $pdo, int $gunceRef, bool $tam, string $ozet): void
{
    $simdi = date('Y-m-d H:i:s');
    $kayit = (int)$pdo->query('SELECT COUNT(*) FROM sebo_palet_fisleri WHERE silindi = 0')->fetchColumn();
    $st = $pdo->prepare('UPDATE sebo_sync_state SET son_ref = CASE WHEN son_ref IS NULL OR son_ref < ? THEN ? ELSE son_ref END, son_damga = ?, kayit_say = ?, ozet = ?, guncelleme = ?'
        . ($tam ? ', son_uzlastirma = ?' : '') . ' WHERE kapsam = ?');
    $st->execute($tam ? [$gunceRef, $gunceRef, $simdi, $kayit, $ozet, $simdi, $simdi, 'palet'] : [$gunceRef, $gunceRef, $simdi, $kayit, $ozet, $simdi, 'palet']);
    if ($st->rowCount() === 0) {
        $pdo->prepare('INSERT INTO sebo_sync_state (kapsam, son_ref, son_damga, son_uzlastirma, kayit_say, ozet, guncelleme) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute(['palet', $gunceRef, $simdi, $tam ? $simdi : null, $kayit, $ozet, $simdi]);
    }
}

/** Eylem `palet`: {satirlar:[…], tam_kimlik?:string, gunce_ref?:int (artımlı turda işlenen son GUNCE.REF)} */
function sebo_kopru_palet(PDO $pdo, array $veri): array
{
    if (!sebo_palet_hazir($pdo)) throw new InvalidArgumentException('palet_kurulum: Faz 2 ayna tabloları kurulu değil (migrate.php › SEBO Köprüsü).');
    $satirlar = $veri['satirlar'] ?? null;
    if (!is_array($satirlar) || count($satirlar) > SEBO_PALET_ISTEK_AZAMI) throw new InvalidArgumentException('satirlar listesi yok ya da çok uzun.');
    $tamKimlik = sebo_palet_metin($veri['tam_kimlik'] ?? null, 40, 'tam_kimlik');
    if ($tamKimlik !== '' && !preg_match('/^[A-Za-z0-9_-]{8,40}$/', $tamKimlik)) throw new InvalidArgumentException('tam_kimlik geçersiz.');
    $gunce = isset($veri['gunce_ref']) ? sebo_palet_tamsayi($veri['gunce_ref'], 'gunce_ref') : null;

    $normal = [];
    foreach ($satirlar as $s) { $n = sebo_palet_satir_normal($s); $normal[$n['baslik']['sebo_ref']] = $n; }
    $mevcut = [];
    if ($normal) {
        foreach (array_chunk(array_keys($normal), 500) as $parca) {
            $st = $pdo->prepare('SELECT id, sebo_ref, ozet_hash, silindi FROM sebo_palet_fisleri WHERE sebo_ref IN (' . implode(',', array_fill(0, count($parca), '?')) . ')');
            $st->execute($parca);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $mevcut[(int)$r['sebo_ref']] = $r;
        }
    }
    $kol = ['tarih', 'belge_no', 'parti_no', 'cari_ref', 'palet_ref', 'plt_dara', 'aciklama', 'aciklama2', 'yukleme_ref', 'sube_ref', 'trn_sube_ref', 'user_name', 'user_act', 'user_time', 'iptal', 'ozet_hash'];
    $simdi = date('Y-m-d H:i:s');
    $yeni = $degisen = $ayni = 0;
    $pdo->beginTransaction();
    $ins = $pdo->prepare('INSERT INTO sebo_palet_fisleri (sebo_ref, ' . implode(', ', $kol) . ', tam_kimlik, silindi, ilk_gorulme, son_gorulme, degisme) VALUES (?, '
        . implode(', ', array_fill(0, count($kol), '?')) . ', ?, 0, ?, ?, ?)');
    $upd = $pdo->prepare('UPDATE sebo_palet_fisleri SET ' . implode(' = ?, ', $kol) . ' = ?, tam_kimlik = CASE WHEN ? = \'\' THEN tam_kimlik ELSE ? END, silindi = 0, son_gorulme = ?, degisme = ? WHERE id = ?');
    $gor = $pdo->prepare('UPDATE sebo_palet_fisleri SET tam_kimlik = CASE WHEN ? = \'\' THEN tam_kimlik ELSE ? END, son_gorulme = ? WHERE id = ?');
    $dsil = $pdo->prepare('DELETE FROM sebo_palet_detaylari WHERE belge_ref = ?');
    $dkol = ['sebo_ref', 'belge_ref', 'cari_ref', 'stok_ref', 'ambalaj_ref', 'amb_dara', 'adet', 'darali', 'dara', 'safi'];
    $dins = $pdo->prepare('INSERT INTO sebo_palet_detaylari (' . implode(', ', $dkol) . ') VALUES (' . implode(', ', array_fill(0, count($dkol), '?')) . ')');
    $dsilRef = $pdo->prepare('DELETE FROM sebo_palet_detaylari WHERE sebo_ref = ?');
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
        $dsil->execute([$ref]);
        foreach ($n['detay'] as $d) {
            $dsilRef->execute([$d['sebo_ref']]);   // detay başka başlığa taşınmışsa eski aynası kalkar
            $dins->execute(array_map(static fn(string $k) => $d[$k], $dkol));
        }
    }
    if ($gunce !== null) sebo_palet_gunce_yaz($pdo, $gunce, false, "artımlı: yeni $yeni · değişen $degisen · aynı $ayni");
    $pdo->commit();
    $esleme = ($yeni + $degisen) > 0 ? sebo_pe_tetik($pdo) : null;
    return ['yeni' => $yeni, 'degisen' => $degisen, 'ayni' => $ayni] + ($esleme !== null ? ['esleme' => $esleme] : []);
}

/** Eylem `palet_sil`: {refler:[int…], gunce_ref?:int} — SEBO'da artık olmayan başlıklar silindi=1 (ayna satırı kalır). */
function sebo_kopru_palet_sil(PDO $pdo, array $veri): array
{
    if (!sebo_palet_hazir($pdo)) throw new InvalidArgumentException('palet_kurulum: Faz 2 ayna tabloları kurulu değil.');
    $refler = $veri['refler'] ?? null;
    if (!is_array($refler) || count($refler) > SEBO_KOPRU_SATIR_AZAMI) throw new InvalidArgumentException('refler listesi yok ya da çok uzun.');
    $refler = array_values(array_unique(array_map(static fn($r) => sebo_palet_tamsayi($r, 'ref', false), $refler)));
    $gunce = isset($veri['gunce_ref']) ? sebo_palet_tamsayi($veri['gunce_ref'], 'gunce_ref') : null;
    $simdi = date('Y-m-d H:i:s');
    $silinen = 0;
    $pdo->beginTransaction();
    foreach (array_chunk($refler, 500) as $parca) {
        $st = $pdo->prepare('UPDATE sebo_palet_fisleri SET silindi = 1, degisme = ? WHERE silindi = 0 AND sebo_ref IN (' . implode(',', array_fill(0, count($parca), '?')) . ')');
        $st->execute(array_merge([$simdi], $parca));
        $silinen += $st->rowCount();
    }
    if ($gunce !== null) sebo_palet_gunce_yaz($pdo, $gunce, false, "artımlı: SEBO'da silinen $silinen");
    $pdo->commit();
    $esleme = $silinen > 0 ? sebo_pe_tetik($pdo) : null;
    return ['silinen' => $silinen] + ($esleme !== null ? ['esleme' => $esleme] : []);
}

/** Eylem `palet_tam_bitti`: {tam_kimlik, gunce_ref} — bu tam turda görülmeyen başlıklar silindi=1, ilerleme noktası yazılır. */
function sebo_kopru_palet_tam_bitti(PDO $pdo, array $veri): array
{
    if (!sebo_palet_hazir($pdo)) throw new InvalidArgumentException('palet_kurulum: Faz 2 ayna tabloları kurulu değil.');
    $tamKimlik = sebo_palet_metin($veri['tam_kimlik'] ?? null, 40, 'tam_kimlik');
    if (!preg_match('/^[A-Za-z0-9_-]{8,40}$/', $tamKimlik)) throw new InvalidArgumentException('tam_kimlik geçersiz.');
    $gunce = sebo_palet_tamsayi($veri['gunce_ref'] ?? null, 'gunce_ref', false);
    $okunan = sebo_palet_tamsayi($veri['okunan'] ?? null, 'okunan', false);
    $gorulen = $pdo->prepare('SELECT COUNT(*) FROM sebo_palet_fisleri WHERE tam_kimlik = ?');
    $gorulen->execute([$tamKimlik]);
    $g = (int)$gorulen->fetchColumn();
    // Güvenlik: ajanın okuduğu sayı ile bu turda işaretlenen sayı tutmuyorsa (eksik parça) silme işaretleme YAPILMAZ.
    if ($g !== $okunan) throw new InvalidArgumentException("tam tur eksik: okunan $okunan, sitede görülen $g — silme işaretlenmedi.");
    $simdi = date('Y-m-d H:i:s');
    $pdo->beginTransaction();
    $st = $pdo->prepare('UPDATE sebo_palet_fisleri SET silindi = 1, degisme = ? WHERE silindi = 0 AND tam_kimlik <> ?');
    $st->execute([$simdi, $tamKimlik]);
    $silinen = $st->rowCount();
    sebo_palet_gunce_yaz($pdo, $gunce, true, "tam okuma: $okunan başlık · silinen $silinen");
    $pdo->commit();
    $esleme = sebo_pe_tetik($pdo);   // tam tur: bekleyen her şey (eşleşmeyenlerin tekrarı dahil) işlenir
    return ['silinen' => $silinen, 'okunan' => $okunan] + ($esleme !== null ? ['esleme' => $esleme] : []);
}

// ---------------------------------------------------------------------------
// Ekran
// ---------------------------------------------------------------------------

/** @return array{bas:string,bit:string,belge:string,parti:string,cari:string,silinen:bool,sayfa:int} */
function sebo_palet_suzgec(array $get): array
{
    $tarih = static fn($v): string => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : '';
    $bas = $tarih($get['bas'] ?? null);
    $bit = $tarih($get['bit'] ?? null);
    if ($bas === '' && $bit === '') { $bit = date('Y-m-d'); $bas = date('Y-m-d', strtotime('-6 days')); }
    $metin = static fn($v, int $uz): string => is_string($v) ? mb_substr(trim($v), 0, $uz) : '';
    $belge = preg_replace('/\D+/', '', $metin($get['belge'] ?? null, 12)) ?? '';
    return [
        'bas' => $bas, 'bit' => $bit, 'belge' => $belge,
        'parti' => $metin($get['parti'] ?? null, 40), 'cari' => $metin($get['cari'] ?? null, 60),
        'silinen' => !empty($get['silinen']), 'sayfa' => max(1, (int)($get['sayfa'] ?? 1)),
    ];
}

/**
 * Liste: her detay satırı bir satır (SEBO "Palet Fişleri (Detaylı)" gibi); detayı olmayan başlık (iptal) tek satır.
 * @return array{satirlar:list<array<string,mixed>>,toplam:array<string,float|int>,adet_baslik:int}
 */
function sebo_palet_liste(PDO $pdo, array $f): array
{
    $w = []; $p = [];
    if ($f['belge'] !== '') { $w[] = 'h.belge_no = ?'; $p[] = (int)$f['belge']; }
    else {
        if ($f['bas'] !== '') { $w[] = 'h.tarih >= ?'; $p[] = $f['bas']; }
        if ($f['bit'] !== '') { $w[] = 'h.tarih <= ?'; $p[] = $f['bit']; }
    }
    if ($f['parti'] !== '') { $w[] = 'h.parti_no LIKE ?'; $p[] = '%' . $f['parti'] . '%'; }
    if ($f['cari'] !== '') {
        $w[] = "(EXISTS (SELECT 1 FROM sebo_kartlar k WHERE k.tur = 'cari' AND k.sebo_anahtar = CONCAT('', h.cari_ref) AND (k.ad LIKE ? OR k.kod LIKE ?))"
             . " OR EXISTS (SELECT 1 FROM sebo_palet_detaylari d2 JOIN sebo_kartlar k2 ON k2.tur = 'cari' AND k2.sebo_anahtar = CONCAT('', d2.cari_ref) WHERE d2.belge_ref = h.sebo_ref AND (k2.ad LIKE ? OR k2.kod LIKE ?)))";
        array_push($p, '%' . $f['cari'] . '%', '%' . $f['cari'] . '%', '%' . $f['cari'] . '%', '%' . $f['cari'] . '%');
    }
    if (!$f['silinen']) $w[] = 'h.silindi = 0';
    $where = $w ? 'WHERE ' . implode(' AND ', $w) : '';
    $say = $pdo->prepare("SELECT COUNT(*) FROM sebo_palet_fisleri h $where");
    $say->execute($p);
    $adetBaslik = (int)$say->fetchColumn();

    $top = $pdo->prepare("SELECT COUNT(d.id) AS satir, COALESCE(SUM(d.adet),0) AS adet, COALESCE(SUM(d.darali),0) AS darali, COALESCE(SUM(d.dara),0) AS dara, COALESCE(SUM(d.safi),0) AS safi
        FROM sebo_palet_fisleri h LEFT JOIN sebo_palet_detaylari d ON d.belge_ref = h.sebo_ref $where" . ($w ? ' AND' : ' WHERE') . ' h.iptal = 0 AND h.silindi = 0');
    $top->execute($p);
    $t = $top->fetch(PDO::FETCH_ASSOC) ?: [];

    $ofs = ($f['sayfa'] - 1) * SEBO_PALET_SAYFA;
    $st = $pdo->prepare("SELECT h.*, d.sebo_ref AS d_ref, d.cari_ref AS d_cari_ref, d.stok_ref, d.ambalaj_ref, d.amb_dara, d.adet, d.darali, d.dara, d.safi
        FROM (SELECT * FROM sebo_palet_fisleri h $where ORDER BY h.tarih DESC, h.sebo_ref DESC LIMIT " . SEBO_PALET_SAYFA . " OFFSET $ofs) h
        LEFT JOIN sebo_palet_detaylari d ON d.belge_ref = h.sebo_ref ORDER BY h.tarih DESC, h.sebo_ref DESC, d.sebo_ref");
    $st->execute($p);
    return [
        'satirlar' => $st->fetchAll(PDO::FETCH_ASSOC),
        'toplam' => ['satir' => (int)($t['satir'] ?? 0), 'adet' => (float)($t['adet'] ?? 0), 'darali' => (float)($t['darali'] ?? 0), 'dara' => (float)($t['dara'] ?? 0), 'safi' => (float)($t['safi'] ?? 0)],
        'adet_baslik' => $adetBaslik,
    ];
}

/**
 * Satırlarda geçen SEBO kart referanslarının adları + yerel eşleme (tek sorgu turu).
 * @return array<string,array<string,array{ad:string,kod:string,eslesen:?string,silindi:bool}>> tur → anahtar → bilgi
 */
function sebo_palet_kart_cozum(PDO $pdo, array $satirlar, ?array $alanlar = null): array
{
    // $alanlar: [[tür, satır anahtarı], …] — araç yükleme ekranı kendi alanlarını verir (ör. nakliyatçı = cari).
    $alanlar ??= [['cari', 'cari_ref'], ['cari', 'd_cari_ref'], ['palet', 'palet_ref'], ['sube', 'sube_ref'], ['stok', 'stok_ref'], ['ambalaj', 'ambalaj_ref']];
    $istek = ['cari' => [], 'palet' => [], 'sube' => [], 'kullanici' => [], 'stok' => [], 'ambalaj' => []];
    foreach ($satirlar as $r) {
        foreach ($alanlar as [$tur, $k]) {
            if (isset($r[$k]) && $r[$k] !== null && $r[$k] !== '') $istek[$tur][(string)(int)$r[$k]] = true;
        }
        if (trim((string)($r['user_name'] ?? '')) !== '') $istek['kullanici'][trim((string)$r['user_name'])] = true;
    }
    $yerelAd = static function (PDO $pdo, string $tablo, array $idler): array {
        if (!$idler) return [];
        $kolon = match ($tablo) { 'cari_kartlar' => 'unvan', 'users' => 'display_name', default => 'ad' };
        try {
            $st = $pdo->prepare("SELECT id, $kolon AS ad FROM $tablo WHERE id IN (" . implode(',', array_fill(0, count($idler), '?')) . ')');
            $st->execute(array_values($idler));
            return array_column($st->fetchAll(PDO::FETCH_ASSOC), 'ad', 'id');
        } catch (PDOException $e) {
            return [];
        }
    };
    $o = [];
    foreach ($istek as $tur => $anahtarlar) {
        if (!$anahtarlar) continue;
        $a = array_map('strval', array_keys($anahtarlar));
        $st = $pdo->prepare('SELECT k.sebo_anahtar, k.kod, k.ad, k.silindi, e.yerel_tablo, e.yerel_id FROM sebo_kartlar k
            LEFT JOIN sebo_esleme e ON e.tur = k.tur AND e.sebo_anahtar = k.sebo_anahtar
            WHERE k.tur = ? AND k.sebo_anahtar IN (' . implode(',', array_fill(0, count($a), '?')) . ')');
        $st->execute(array_merge([$tur], $a));
        $satir = $st->fetchAll(PDO::FETCH_ASSOC);
        $tablolar = [];
        foreach ($satir as $r) if ($r['yerel_id'] !== null) $tablolar[(string)$r['yerel_tablo']][(int)$r['yerel_id']] = (int)$r['yerel_id'];
        $adlar = [];
        foreach ($tablolar as $tb => $ids) if (in_array($tb, ['cari_kartlar', 'stok_kartlar', 'depolar', 'users'], true)) $adlar[$tb] = $yerelAd($pdo, $tb, $ids);
        foreach ($satir as $r) {
            $yid = $r['yerel_id'] === null ? null : (int)$r['yerel_id'];
            $o[$tur][(string)$r['sebo_anahtar']] = [
                'ad' => (string)$r['ad'], 'kod' => (string)$r['kod'], 'silindi' => (int)$r['silindi'] === 1,
                'eslesen' => $yid === null ? null : (string)($adlar[(string)$r['yerel_tablo']][$yid] ?? ('#' . $yid)),
                'yerel_tablo' => $yid === null ? null : (string)$r['yerel_tablo'], 'yerel_id' => $yid,
            ];
        }
    }
    return $o;
}

/** Ekran üstü durum: ayna sayısı, son senkron, ilerleme noktası. */
function sebo_palet_durum(PDO $pdo): array
{
    $st = $pdo->prepare('SELECT son_ref, son_damga, son_uzlastirma, kayit_say, ozet FROM sebo_sync_state WHERE kapsam = ?');
    $st->execute(['palet']);
    $s = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    return [
        'aktif'      => (int)$pdo->query('SELECT COUNT(*) FROM sebo_palet_fisleri WHERE silindi = 0')->fetchColumn(),
        'silinen'    => (int)$pdo->query('SELECT COUNT(*) FROM sebo_palet_fisleri WHERE silindi = 1')->fetchColumn(),
        'son_damga'  => $s['son_damga'] ?? null,
        'son_tam'    => $s['son_uzlastirma'] ?? null,
        'gunce'      => isset($s['son_ref']) ? (int)$s['son_ref'] : null,
        'ozet'       => (string)($s['ozet'] ?? ''),
    ];
}

/** KG ekranda tam sayı, binlik ayraçsız (proje kuralı); adet de tam sayı. */
function sebo_palet_kg(mixed $v): string
{
    return $v === null || $v === '' ? '' : (string)(int)round((float)$v);
}
