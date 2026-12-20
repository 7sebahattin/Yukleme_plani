<?php
// =========================================================
// config/sebo_yukleme_core.php — SEBO köprüsü: ARAÇ YÜKLEME aynası (include-only; yalnız fonksiyon bildirir)
//
// SEBO IHRACATYUKLEME / IHRACATYUKLEMEDETAY → sebo_yukleme_fisleri / sebo_yukleme_detaylari (salt okunur ikiz).
// Palet fişi aynasının (Faz 2, config/sebo_palet_core.php) aynı deseni; ikinci modül (sahip kararı 2026-12-13:
// SEBO'da Mal Kabul / Kantar tabloları boş, sıradaki modül Araç Yükleme).
// 1) Köprü ucu eylemleri (sebo_kopru_istek dağıtır): yukleme · yukleme_sil · yukleme_tam_bitti.
//    İlerleme noktası (son işlenen GUNCE.REF, BELGE_TIPI 'AY') sitede: sebo_sync_state['yukleme'].son_ref.
// 2) Ekran (sebo_yukleme_fisleri.php): liste + süzgeç + toplamlar · tek yükleme ayrıntısı (satırlar + palet fişi bağı + tutarlılık).
// SEBO değerleri OLDUĞU GİBİ saklanır (yalnız kırpma; büyük harf dönüşümü YOK). Şoför TC hiç gelmez.
// v682 / ajan 1.12.0: şoför telefonu, şoför notu ve NOTLAR gelir → sebo_yukleme_ek (kişisel veri: yükleme SEBO'da silinince satır da silinir;
// özet hash'ine GİRMEZ — fatura taslağının "yükleme değişti" denetimi yalnız başlık/satır verisine bakar; gelmeyen alan kayıtlı değeri korur).
// Firebird'e BAĞLANMAZ, SEBO'ya hiçbir şey yazmaz.
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

require_once __DIR__ . '/sebo_palet_core.php';   // ortak doğrulayıcılar (sebo_palet_tamsayi/sayi/metin/tarih/iptal_mi) + kart çözümü

const SEBO_YUKLEME_ISTEK_AZAMI = 2000;   // tek istekte en çok başlık
const SEBO_YUKLEME_DETAY_AZAMI = 400;    // bir yüklemede en çok satır (SEBO kopyasında en çok 59)
const SEBO_YUKLEME_SAYFA = 100;          // ekranda sayfa başına yükleme

/** Sayfa kapısı: yönetici ya da Roller'de muhasebe.sebo_yukleme_fisleri.read (varsayılan KAPALI). */
function sebo_yukleme_can(): bool
{
    return function_exists('muhasebe_sayfa_can') && muhasebe_sayfa_can('sebo_yukleme_fisleri');
}

/** Başlık kolonları (ayna tablosundaki sırayla; sebo_ref hariç). */
function sebo_yukleme_kolonlar(): array
{
    return ['tarih', 'belge_no', 'parti_no', 'cari_ref', 'palet', 'adet', 'darali', 'dara', 'safi', 'nakliyatci_ref', 'plaka', 'dorse', 'sofor',
            'aciklama', 'aciklama2', 'depo_ref', 'dov_ref', 'dov_kuru', 'ftr_ref', 'sube_ref', 'bek_ref', 'user_name', 'user_act', 'user_time', 'iptal', 'ozet_hash'];
}

/** Detay kolonları. */
function sebo_yukleme_detay_kolonlar(): array
{
    return ['sebo_ref', 'belge_ref', 'satir_no', 'stok_ref', 'ambalaj_ref', 'palet_ref', 'paletfisi_ref', 'adet', 'darali', 'dara', 'plt_dara', 'amb_dara', 'safi', 'aciklama'];
}

/**
 * Ajandan gelen başlık + detay satırını doğrular. @return array{baslik:array<string,mixed>,detay:list<array<string,mixed>>}
 * @throws InvalidArgumentException
 */
function sebo_yukleme_satir_normal(mixed $s, bool $ek = false): array
{
    if (!is_array($s)) throw new InvalidArgumentException('Yükleme satırı nesne olmalı.');
    $ref = sebo_palet_tamsayi($s['ref'] ?? null, 'ref', false);
    if ($ref <= 0) throw new InvalidArgumentException('ref pozitif olmalı.');
    $userAct = sebo_palet_metin($s['user_act'] ?? null, 20, 'user_act');
    $sayi = static fn(string $k): ?string => sebo_palet_sayi($s[$k] ?? null, $k);
    $tam = static fn(string $k): ?int => sebo_palet_tamsayi($s[$k] ?? null, $k);
    $b = [
        'sebo_ref'       => $ref,
        'tarih'          => sebo_palet_tarih($s['tarih'] ?? null, 'tarih', false),
        'belge_no'       => $tam('belge_no'),
        'parti_no'       => sebo_palet_metin($s['parti_no'] ?? null, 40, 'parti_no'),
        'cari_ref'       => $tam('cari_ref'),
        'palet'          => $sayi('palet'),
        'adet'           => $sayi('adet'),
        'darali'         => $sayi('darali'),
        'dara'           => $sayi('dara'),
        'safi'           => $sayi('safi'),
        'nakliyatci_ref' => $tam('nakliyatci_ref'),
        'plaka'          => sebo_palet_metin($s['plaka'] ?? null, 20, 'plaka'),
        'dorse'          => sebo_palet_metin($s['dorse'] ?? null, 20, 'dorse'),
        'sofor'          => sebo_palet_metin($s['sofor'] ?? null, 40, 'sofor'),
        'aciklama'       => sebo_palet_metin($s['aciklama'] ?? null, 160, 'aciklama'),
        'aciklama2'      => sebo_palet_metin($s['aciklama2'] ?? null, 160, 'aciklama2'),
        'depo_ref'       => $tam('depo_ref'),
        'dov_ref'        => $tam('dov_ref'),
        'dov_kuru'       => $sayi('dov_kuru'),
        'ftr_ref'        => $tam('ftr_ref'),
        'sube_ref'       => $tam('sube_ref'),
        'bek_ref'        => $tam('bek_ref'),
        'user_name'      => sebo_palet_metin($s['user_name'] ?? null, 20, 'user_name'),
        'user_act'       => $userAct,
        'user_time'      => sebo_palet_tarih($s['user_time'] ?? null, 'user_time', true),
        'iptal'          => sebo_palet_iptal_mi($userAct) ? 1 : 0,
    ];
    $detay = $s['detay'] ?? [];
    if (!is_array($detay) || count($detay) > SEBO_YUKLEME_DETAY_AZAMI) throw new InvalidArgumentException('detay listesi geçersiz.');
    $d = [];
    foreach ($detay as $x) {
        if (!is_array($x)) throw new InvalidArgumentException('Detay satırı nesne olmalı.');
        $dref = sebo_palet_tamsayi($x['ref'] ?? null, 'detay.ref', false);
        if ($dref <= 0) throw new InvalidArgumentException('detay.ref pozitif olmalı.');
        $ds = static fn(string $k): ?string => sebo_palet_sayi($x[$k] ?? null, "detay.$k");
        $dt = static fn(string $k): ?int => sebo_palet_tamsayi($x[$k] ?? null, "detay.$k");
        $d[$dref] = [
            'sebo_ref'      => $dref,
            'belge_ref'     => $ref,
            'satir_no'      => $dt('satir_no'),
            'stok_ref'      => $dt('stok_ref'),
            'ambalaj_ref'   => $dt('ambalaj_ref'),
            'palet_ref'     => $dt('palet_ref'),
            'paletfisi_ref' => $dt('paletfisi_ref'),
            'adet'          => $ds('adet'),
            'darali'        => $ds('darali'),
            'dara'          => $ds('dara'),
            'plt_dara'      => $ds('plt_dara'),
            'amb_dara'      => $ds('amb_dara'),
            'safi'          => $ds('safi'),
            'aciklama'      => sebo_palet_metin($x['aciklama'] ?? null, 120, 'detay.aciklama'),
        ];
    }
    ksort($d);
    $d = array_values($d);
    $b['ozet_hash'] = sha1((string)json_encode([$b, $d], JSON_UNESCAPED_UNICODE));
    // Ajan 1.12.0 ek alanları (yalnız ek tablo kuruluyken): hash'e GİRMEZ; yalnız GELEN anahtarlar (eski ajan / okunamayan alan → yok → kayıtlı değer korunur).
    $e = [];
    if ($ek) foreach (['sofor_tel' => 40, 'sofor_not' => 160, 'notlar' => 2000] as $k => $uz) {
        if (array_key_exists($k, $s)) $e[$k] = sebo_palet_metin(is_scalar($s[$k]) ? mb_scrub((string)$s[$k], 'UTF-8') : null, $uz, $k);
    }
    return ['baslik' => $b, 'detay' => $d, 'ek' => $e];
}

// ---------------------------------------------------------------------------
// Köprü ucu eylemleri
// ---------------------------------------------------------------------------

/** İlerleme noktası (son işlenen GUNCE.REF, 'AY'); hiç tam okuma bitmemişse ya da ayna kurulu değilse null. */
function sebo_yukleme_gunce_konum(PDO $pdo): ?int
{
    if (!sebo_yukleme_hazir($pdo)) return null;
    $st = $pdo->prepare('SELECT son_ref FROM sebo_sync_state WHERE kapsam = ?');
    $st->execute(['yukleme']);
    $v = $st->fetchColumn();
    return ($v === false || $v === null) ? null : (int)$v;
}

/** İlerleme noktasını yazar (yalnız İLERİ; geri gitmez). */
function sebo_yukleme_gunce_yaz(PDO $pdo, int $gunceRef, bool $tam, string $ozet): void
{
    $simdi = date('Y-m-d H:i:s');
    $kayit = (int)$pdo->query('SELECT COUNT(*) FROM sebo_yukleme_fisleri WHERE silindi = 0')->fetchColumn();
    $st = $pdo->prepare('UPDATE sebo_sync_state SET son_ref = CASE WHEN son_ref IS NULL OR son_ref < ? THEN ? ELSE son_ref END, son_damga = ?, kayit_say = ?, ozet = ?, guncelleme = ?'
        . ($tam ? ', son_uzlastirma = ?' : '') . ' WHERE kapsam = ?');
    $st->execute($tam ? [$gunceRef, $gunceRef, $simdi, $kayit, $ozet, $simdi, $simdi, 'yukleme'] : [$gunceRef, $gunceRef, $simdi, $kayit, $ozet, $simdi, 'yukleme']);
    if ($st->rowCount() === 0) {
        $pdo->prepare('INSERT INTO sebo_sync_state (kapsam, son_ref, son_damga, son_uzlastirma, kayit_say, ozet, guncelleme) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute(['yukleme', $gunceRef, $simdi, $tam ? $simdi : null, $kayit, $ozet, $simdi]);
    }
}

/** @throws InvalidArgumentException */
function sebo_yukleme_kurulu(PDO $pdo): void
{
    if (!sebo_yukleme_hazir($pdo)) throw new InvalidArgumentException('yukleme_kurulum: araç yükleme ayna tabloları kurulu değil (migrate.php › SEBO Köprüsü).');
}

/** Eylem `yukleme`: {satirlar:[…], tam_kimlik?:string, gunce_ref?:int (artımlı turda işlenen son GUNCE.REF)} */
function sebo_kopru_yukleme(PDO $pdo, array $veri): array
{
    sebo_yukleme_kurulu($pdo);
    $satirlar = $veri['satirlar'] ?? null;
    if (!is_array($satirlar) || count($satirlar) > SEBO_YUKLEME_ISTEK_AZAMI) throw new InvalidArgumentException('satirlar listesi yok ya da çok uzun.');
    $tamKimlik = sebo_palet_metin($veri['tam_kimlik'] ?? null, 40, 'tam_kimlik');
    if ($tamKimlik !== '' && !preg_match('/^[A-Za-z0-9_-]{8,40}$/', $tamKimlik)) throw new InvalidArgumentException('tam_kimlik geçersiz.');
    $gunce = isset($veri['gunce_ref']) ? sebo_palet_tamsayi($veri['gunce_ref'], 'gunce_ref') : null;

    $ekVar = sebo_yukleme_ek_hazir($pdo);
    $normal = [];
    foreach ($satirlar as $s) { $n = sebo_yukleme_satir_normal($s, $ekVar); $normal[$n['baslik']['sebo_ref']] = $n; }
    $mevcut = [];
    foreach (array_chunk(array_keys($normal), 500) as $parca) {
        $st = $pdo->prepare('SELECT id, sebo_ref, ozet_hash, silindi FROM sebo_yukleme_fisleri WHERE sebo_ref IN (' . implode(',', array_fill(0, count($parca), '?')) . ')');
        $st->execute($parca);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $mevcut[(int)$r['sebo_ref']] = $r;
    }
    $kol = sebo_yukleme_kolonlar();
    $dkol = sebo_yukleme_detay_kolonlar();
    $simdi = date('Y-m-d H:i:s');
    $yeni = $degisen = $ayni = 0;
    $pdo->beginTransaction();
    $ins = $pdo->prepare('INSERT INTO sebo_yukleme_fisleri (sebo_ref, ' . implode(', ', $kol) . ', tam_kimlik, silindi, ilk_gorulme, son_gorulme, degisme) VALUES (?, '
        . implode(', ', array_fill(0, count($kol), '?')) . ', ?, 0, ?, ?, ?)');
    $upd = $pdo->prepare('UPDATE sebo_yukleme_fisleri SET ' . implode(' = ?, ', $kol) . ' = ?, tam_kimlik = CASE WHEN ? = \'\' THEN tam_kimlik ELSE ? END, silindi = 0, son_gorulme = ?, degisme = ? WHERE id = ?');
    $gor = $pdo->prepare('UPDATE sebo_yukleme_fisleri SET tam_kimlik = CASE WHEN ? = \'\' THEN tam_kimlik ELSE ? END, son_gorulme = ? WHERE id = ?');
    $dsil = $pdo->prepare('DELETE FROM sebo_yukleme_detaylari WHERE belge_ref = ?');
    $dsilRef = $pdo->prepare('DELETE FROM sebo_yukleme_detaylari WHERE sebo_ref = ?');
    $eksil = $ekVar ? $pdo->prepare('DELETE FROM sebo_yukleme_ek WHERE sebo_ref = ?') : null;
    $ekins = $ekVar ? $pdo->prepare('INSERT INTO sebo_yukleme_ek (sebo_ref, sofor_tel, sofor_not, notlar, guncelleme) VALUES (?, ?, ?, ?, ?)') : null;
    $ekMevcut = [];
    if ($ekVar) foreach (array_chunk(array_keys(array_filter($normal, static fn(array $n): bool => $n['ek'] !== [])), 500) as $parca) {
        $st = $pdo->prepare('SELECT sebo_ref, sofor_tel, sofor_not, notlar FROM sebo_yukleme_ek WHERE sebo_ref IN (' . implode(',', array_fill(0, count($parca), '?')) . ')');
        $st->execute($parca);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $ekMevcut[(int)$r['sebo_ref']] = ['sofor_tel' => (string)$r['sofor_tel'], 'sofor_not' => (string)$r['sofor_not'], 'notlar' => (string)($r['notlar'] ?? '')];
    }
    $dins = $pdo->prepare('INSERT INTO sebo_yukleme_detaylari (' . implode(', ', $dkol) . ') VALUES (' . implode(', ', array_fill(0, count($dkol), '?')) . ')');
    foreach ($normal as $ref => $n) {
        $b = $n['baslik'];
        if ($ekVar && $n['ek'] !== []) {   // ek alanlar başlıktan bağımsız: yalnız değer değişince yazılır (sebo_ref başına tek satır; yalnız bu aynanın tablosu)
            $eski = $ekMevcut[$ref] ?? null;
            $yeniEk = array_merge($eski ?? ['sofor_tel' => '', 'sofor_not' => '', 'notlar' => ''], $n['ek']);   // gelmeyen alan kayıtlı değerini korur
            $bos = $yeniEk['sofor_tel'] === '' && $yeniEk['sofor_not'] === '' && $yeniEk['notlar'] === '';
            if ($eski === null ? !$bos : $yeniEk !== $eski) {
                $eksil->execute([$ref]);
                $ekins->execute([$ref, $yeniEk['sofor_tel'], $yeniEk['sofor_not'], $yeniEk['notlar'] !== '' ? $yeniEk['notlar'] : null, $simdi]);
            }
        }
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
            $dsilRef->execute([$d['sebo_ref']]);   // satır başka yüklemeye taşınmışsa eski aynası kalkar
            $dins->execute(array_map(static fn(string $k) => $d[$k], $dkol));
        }
    }
    if ($gunce !== null) sebo_yukleme_gunce_yaz($pdo, $gunce, false, "artımlı: yeni $yeni · değişen $degisen · aynı $ayni");
    $pdo->commit();
    if ($yeni + $degisen > 0) sebo_ye_tetik($pdo);   // yüklenen palet fişleri kilitlensin (kapalıysa hiçbir şey yapmaz, hata fırlatmaz)
    return ['yeni' => $yeni, 'degisen' => $degisen, 'ayni' => $ayni];
}

/** SEBO'da silinmiş yüklemelerin ek satırları (şoför telefonu / notu / notlar: kişisel veri) silinir; ek tablo yoksa bir şey yapmaz. */
function sebo_yukleme_ek_temizle(PDO $pdo): void
{
    if (!sebo_yukleme_ek_hazir($pdo)) return;
    $pdo->exec('DELETE FROM sebo_yukleme_ek WHERE sebo_ref IN (SELECT sebo_ref FROM sebo_yukleme_fisleri WHERE silindi = 1)');
}

/** Eylem `yukleme_sil`: {refler:[int…]} — SEBO'da artık olmayan yüklemeler silindi=1 (ayna satırı kalır). */
function sebo_kopru_yukleme_sil(PDO $pdo, array $veri): array
{
    sebo_yukleme_kurulu($pdo);
    $refler = $veri['refler'] ?? null;
    if (!is_array($refler) || count($refler) > SEBO_KOPRU_SATIR_AZAMI) throw new InvalidArgumentException('refler listesi yok ya da çok uzun.');
    $refler = array_values(array_unique(array_map(static fn($r) => sebo_palet_tamsayi($r, 'ref', false), $refler)));
    $gunce = isset($veri['gunce_ref']) ? sebo_palet_tamsayi($veri['gunce_ref'], 'gunce_ref') : null;
    $simdi = date('Y-m-d H:i:s');
    $silinen = 0;
    $pdo->beginTransaction();
    foreach (array_chunk($refler, 500) as $parca) {
        $st = $pdo->prepare('UPDATE sebo_yukleme_fisleri SET silindi = 1, degisme = ? WHERE silindi = 0 AND sebo_ref IN (' . implode(',', array_fill(0, count($parca), '?')) . ')');
        $st->execute(array_merge([$simdi], $parca));
        $silinen += $st->rowCount();
    }
    if ($silinen > 0) sebo_yukleme_ek_temizle($pdo);   // silinen yüklemenin şoför telefonu / notları tutulmaz
    if ($gunce !== null) sebo_yukleme_gunce_yaz($pdo, $gunce, false, "artımlı: SEBO'da silinen $silinen");
    $pdo->commit();
    if ($silinen > 0) sebo_ye_tetik($pdo);   // silinen yüklemenin palet fişlerinin kilidi açılsın
    return ['silinen' => $silinen];
}

/** Eylem `yukleme_tam_bitti`: {tam_kimlik, gunce_ref, okunan} — sayılar tutarsa bu turda görülmeyenler silindi=1. */
function sebo_kopru_yukleme_tam_bitti(PDO $pdo, array $veri): array
{
    sebo_yukleme_kurulu($pdo);
    $tamKimlik = sebo_palet_metin($veri['tam_kimlik'] ?? null, 40, 'tam_kimlik');
    if (!preg_match('/^[A-Za-z0-9_-]{8,40}$/', $tamKimlik)) throw new InvalidArgumentException('tam_kimlik geçersiz.');
    $gunce = sebo_palet_tamsayi($veri['gunce_ref'] ?? null, 'gunce_ref', false);
    $okunan = sebo_palet_tamsayi($veri['okunan'] ?? null, 'okunan', false);
    $gorulen = $pdo->prepare('SELECT COUNT(*) FROM sebo_yukleme_fisleri WHERE tam_kimlik = ?');
    $gorulen->execute([$tamKimlik]);
    $g = (int)$gorulen->fetchColumn();
    // Güvenlik: okunan sayı ile bu turda işaretlenen sayı tutmuyorsa (eksik parça) silme işaretlenmez.
    if ($g !== $okunan) throw new InvalidArgumentException("tam tur eksik: okunan $okunan, sitede görülen $g — silme işaretlenmedi.");
    $simdi = date('Y-m-d H:i:s');
    $pdo->beginTransaction();
    $st = $pdo->prepare('UPDATE sebo_yukleme_fisleri SET silindi = 1, degisme = ? WHERE silindi = 0 AND tam_kimlik <> ?');
    $st->execute([$simdi, $tamKimlik]);
    $silinen = $st->rowCount();
    sebo_yukleme_ek_temizle($pdo);
    sebo_yukleme_gunce_yaz($pdo, $gunce, true, "tam okuma: $okunan yükleme · silinen $silinen");
    $pdo->commit();
    sebo_ye_tetik($pdo);   // tam okumadan sonra kilitler baştan eşitlenir
    return ['silinen' => $silinen, 'okunan' => $okunan];
}

// ---------------------------------------------------------------------------
// Ekran
// ---------------------------------------------------------------------------

/** @return array{bas:string,bit:string,belge:string,parti:string,cari:string,plaka:string,silinen:bool,sayfa:int} */
function sebo_yukleme_suzgec(array $get): array
{
    $tarih = static fn($v): string => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : '';
    $bas = $tarih($get['bas'] ?? null);
    $bit = $tarih($get['bit'] ?? null);
    if ($bas === '' && $bit === '') { $bit = date('Y-m-d'); $bas = date('Y-m-d', strtotime('-29 days')); }
    $metin = static fn($v, int $uz): string => is_string($v) ? mb_substr(trim($v), 0, $uz) : '';
    return [
        'bas' => $bas, 'bit' => $bit, 'belge' => preg_replace('/\D+/', '', $metin($get['belge'] ?? null, 12)) ?? '',
        'parti' => $metin($get['parti'] ?? null, 40), 'cari' => $metin($get['cari'] ?? null, 60), 'plaka' => $metin($get['plaka'] ?? null, 20),
        'silinen' => !empty($get['silinen']), 'sayfa' => max(1, (int)($get['sayfa'] ?? 1)),
    ];
}

/**
 * Liste: her yükleme bir satır (satır sayısı + palet fişi bağlı satır sayısı ile).
 * @return array{satirlar:list<array<string,mixed>>,toplam:array<string,float|int>,adet_baslik:int}
 */
function sebo_yukleme_liste(PDO $pdo, array $f): array
{
    $w = []; $p = [];
    if ($f['belge'] !== '') { $w[] = 'h.belge_no = ?'; $p[] = (int)$f['belge']; }
    else {
        if ($f['bas'] !== '') { $w[] = 'h.tarih >= ?'; $p[] = $f['bas']; }
        if ($f['bit'] !== '') { $w[] = 'h.tarih <= ?'; $p[] = $f['bit']; }
    }
    if ($f['parti'] !== '') { $w[] = 'h.parti_no LIKE ?'; $p[] = '%' . $f['parti'] . '%'; }
    if ($f['plaka'] !== '') { $w[] = '(h.plaka LIKE ? OR h.dorse LIKE ?)'; array_push($p, '%' . $f['plaka'] . '%', '%' . $f['plaka'] . '%'); }
    if ($f['cari'] !== '') {
        $w[] = "EXISTS (SELECT 1 FROM sebo_kartlar k WHERE k.tur = 'cari' AND k.sebo_anahtar IN (CONCAT('', h.cari_ref), CONCAT('', h.nakliyatci_ref)) AND (k.ad LIKE ? OR k.kod LIKE ?))";
        array_push($p, '%' . $f['cari'] . '%', '%' . $f['cari'] . '%');
    }
    if (!$f['silinen']) $w[] = 'h.silindi = 0';
    $where = $w ? 'WHERE ' . implode(' AND ', $w) : '';
    $say = $pdo->prepare("SELECT COUNT(*) FROM sebo_yukleme_fisleri h $where");
    $say->execute($p);
    $adetBaslik = (int)$say->fetchColumn();

    $top = $pdo->prepare("SELECT COUNT(*) AS yukleme, COALESCE(SUM(h.palet),0) AS palet, COALESCE(SUM(h.adet),0) AS adet, COALESCE(SUM(h.darali),0) AS darali,
        COALESCE(SUM(h.dara),0) AS dara, COALESCE(SUM(h.safi),0) AS safi FROM sebo_yukleme_fisleri h $where" . ($w ? ' AND' : ' WHERE') . ' h.iptal = 0 AND h.silindi = 0');
    $top->execute($p);
    $t = $top->fetch(PDO::FETCH_ASSOC) ?: [];

    $ofs = ($f['sayfa'] - 1) * SEBO_YUKLEME_SAYFA;
    $st = $pdo->prepare("SELECT h.*, (SELECT COUNT(*) FROM sebo_yukleme_detaylari d WHERE d.belge_ref = h.sebo_ref) AS satir_say,
        (SELECT COUNT(*) FROM sebo_yukleme_detaylari d WHERE d.belge_ref = h.sebo_ref AND d.paletfisi_ref > 0) AS bagli_say
        FROM sebo_yukleme_fisleri h $where ORDER BY h.tarih DESC, h.sebo_ref DESC LIMIT " . SEBO_YUKLEME_SAYFA . " OFFSET $ofs");
    $st->execute($p);
    return [
        'satirlar' => $st->fetchAll(PDO::FETCH_ASSOC),
        'toplam' => ['yukleme' => (int)($t['yukleme'] ?? 0), 'palet' => (float)($t['palet'] ?? 0), 'adet' => (float)($t['adet'] ?? 0),
                     'darali' => (float)($t['darali'] ?? 0), 'dara' => (float)($t['dara'] ?? 0), 'safi' => (float)($t['safi'] ?? 0)],
        'adet_baslik' => $adetBaslik,
    ];
}

/**
 * Tek yükleme: başlık + satırlar (+ bağlı SEBO palet fişinin aynadaki belge no'su ve yükleme bağı) + tutarlılık denetimi.
 * @return array{baslik:array<string,mixed>,satirlar:list<array<string,mixed>>,denetim:list<array{ad:string,ok:bool,deger:string}>}|null
 */
function sebo_yukleme_detay(PDO $pdo, int $ref): ?array
{
    $st = $pdo->prepare('SELECT * FROM sebo_yukleme_fisleri WHERE sebo_ref = ?');
    $st->execute([$ref]);
    $b = $st->fetch(PDO::FETCH_ASSOC);
    if (!$b) return null;
    $paletVar = sebo_palet_hazir($pdo);
    $sql = $paletVar
        ? 'SELECT d.*, p.belge_no AS pf_belge_no, p.yukleme_ref AS pf_yukleme_ref, p.silindi AS pf_silindi, p.iptal AS pf_iptal FROM sebo_yukleme_detaylari d
           LEFT JOIN sebo_palet_fisleri p ON p.sebo_ref = d.paletfisi_ref AND d.paletfisi_ref > 0 WHERE d.belge_ref = ? ORDER BY d.satir_no, d.sebo_ref'
        : 'SELECT d.*, NULL AS pf_belge_no, NULL AS pf_yukleme_ref, NULL AS pf_silindi, NULL AS pf_iptal FROM sebo_yukleme_detaylari d WHERE d.belge_ref = ? ORDER BY d.satir_no, d.sebo_ref';
    $st = $pdo->prepare($sql);
    $st->execute([$ref]);
    $satirlar = $st->fetchAll(PDO::FETCH_ASSOC);
    return ['baslik' => $b, 'satirlar' => $satirlar, 'denetim' => sebo_yukleme_denetim($b, $satirlar, $paletVar)];
}

/**
 * SEBO'nun kendi toplam kuralı aynada da tutuyor mu? Başlık Palet = satır sayısı; Adet/Daralı/Dara/Safi = satır toplamları;
 * palet fişine bağlı satırın palet fişi aynada bu yüklemeye işaretli mi. İptal yüklemede satır yoktur (SEBO siler) → denetim yok.
 * @return list<array{ad:string,ok:bool,deger:string}>
 */
function sebo_yukleme_denetim(array $b, array $satirlar, bool $paletVar): array
{
    if ((int)$b['iptal'] === 1) return [];
    $top = static fn(string $k): float => array_sum(array_map(static fn(array $r): float => (float)($r[$k] ?? 0), $satirlar));
    $esit = static fn(mixed $a, float $b): bool => abs((float)($a ?? 0) - $b) < 0.0005;
    $o = [['ad' => 'Palet sayısı = satır sayısı', 'ok' => $esit($b['palet'], (float)count($satirlar)), 'deger' => sebo_palet_kg($b['palet']) . ' / ' . count($satirlar)]];
    foreach (['adet' => 'Adet', 'darali' => 'Daralı', 'dara' => 'Dara', 'safi' => 'Safi'] as $k => $ad) {
        $o[] = ['ad' => "$ad = satır toplamı", 'ok' => $esit($b[$k], $top($k)), 'deger' => sebo_palet_kg($b[$k]) . ' / ' . sebo_palet_kg($top($k))];
    }
    if ($paletVar) {
        $bagli = array_filter($satirlar, static fn(array $r): bool => (int)($r['paletfisi_ref'] ?? 0) > 0);
        $aynada = array_filter($bagli, static fn(array $r): bool => $r['pf_belge_no'] !== null);
        $isaretli = array_filter($aynada, static fn(array $r): bool => (int)($r['pf_yukleme_ref'] ?? 0) === (int)$b['sebo_ref']);
        // Palet aynası yükleme aynasından ayrı turda tazelenir: işareti henüz boş (0) olan fiş "bekliyor"dur, hata değil.
        // Hata yalnız fişin BAŞKA bir yüklemeye işaretli olmasıdır.
        $farkli = array_filter($aynada, static fn(array $r): bool => (int)($r['pf_yukleme_ref'] ?? 0) > 0 && (int)$r['pf_yukleme_ref'] !== (int)$b['sebo_ref']);
        $bekleyen = count($aynada) - count($isaretli) - count($farkli);
        $o[] = ['ad' => 'Palet fişine bağlı satırların fişi aynada', 'ok' => count($aynada) === count($bagli), 'deger' => count($aynada) . ' / ' . count($bagli)];
        $o[] = ['ad' => 'Palet fişi bu yüklemeye işaretli', 'ok' => $farkli === [], 'deger' => count($isaretli) . ' / ' . count($aynada)
            . ($bekleyen > 0 ? " · $bekleyen fişin işareti palet aynasına henüz yansımadı" : '')
            . ($farkli ? ' · ' . count($farkli) . ' fiş başka yüklemeye işaretli' : '')];
    }
    return $o;
}

/** Ekran üstü durum: ayna sayısı, son senkron, ilerleme noktası. */
function sebo_yukleme_durum(PDO $pdo): array
{
    $st = $pdo->prepare('SELECT son_ref, son_damga, son_uzlastirma, ozet FROM sebo_sync_state WHERE kapsam = ?');
    $st->execute(['yukleme']);
    $s = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    return [
        'aktif'     => (int)$pdo->query('SELECT COUNT(*) FROM sebo_yukleme_fisleri WHERE silindi = 0')->fetchColumn(),
        'silinen'   => (int)$pdo->query('SELECT COUNT(*) FROM sebo_yukleme_fisleri WHERE silindi = 1')->fetchColumn(),
        'son_damga' => $s['son_damga'] ?? null,
        'son_tam'   => $s['son_uzlastirma'] ?? null,
        'gunce'     => isset($s['son_ref']) ? (int)$s['son_ref'] : null,
        'ozet'      => (string)($s['ozet'] ?? ''),
    ];
}

/** Kart çözümünde kullanılan alanlar (nakliyatçı = SEBO cari kartı). */
function sebo_yukleme_kart_alanlari(): array
{
    return [['cari', 'cari_ref'], ['cari', 'nakliyatci_ref'], ['sube', 'sube_ref'], ['stok', 'stok_ref'], ['ambalaj', 'ambalaj_ref'], ['palet', 'palet_ref']];
}
