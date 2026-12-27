<?php
// =========================================================
// config/sebo_cari_hareket_core.php — SEBO köprüsü: CARİ HAREKETLERİ aynası (include-only; yalnız fonksiyon bildirir)
//
// SEBO CARIHAREKET → sebo_cari_hareketleri (salt okunur ikiz). Her belgenin (alış / ihracat / satış faturası, stok giriş, kasa,
// çek, dövizli cari fiş) cari kaydı. SEBO'da kendi GUNCE tipi YOKTUR ve belge değişince satırları yeniden yazılır (REF değişir):
// ajan, cariyi etkileyebilen belgelerin GUNCE sonu ilerleyince TAMAMINI okur; tam okumada görülmeyen satırlar aynadan SİLİNİR
// (silindi işareti tutulmaz: eski REF'ler anlamsızdır).
// 1) Köprü ucu eylemleri: cari_hareket ({satirlar, tam_kimlik}) · cari_hareket_tam_bitti ({tam_kimlik, gunce_ref, okunan}).
//    İlerleme noktası (tam okumanın başındaki GUNCE sonu) sitede: sebo_sync_state['cari_hareket'].son_ref.
// 2) Ekran (sebo_cari_hareketler.php): cari bakiyeleri + tek cari ekstresi (devir, yürüyen bakiye, belgeye bağlantı).
// TUTARLAR BELGENİN PARA BİRİMİNDEDİR (SEBO'da dövizli belgede BORC = DOV_BORC): bakiye ve ekstre PARA BİRİMİNE GÖRE ayrı tutulur,
// farklı para birimleri asla toplanmaz. Firebird'e BAĞLANMAZ, SEBO'ya hiçbir şey yazmaz. Ayrıntı: docs/SEBO_MUHASEBE_AYNA.md
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

require_once __DIR__ . '/sebo_palet_core.php';   // ortak doğrulayıcılar + kart çözümü

const SEBO_CARI_HAREKET_ISTEK_AZAMI = 2000;   // tek istekte en çok satır (ajan 1000'lik sayfa gönderir)
const SEBO_CARI_HAREKET_SAYFA = 200;          // ekranda sayfa başına cari / ekstre satırı

/** SEBO GUNCE / CARIHAREKET.BELGE_TIPI → ekran adı. */
const SEBO_CARI_BELGE_TIPLERI = [
    'AF' => 'Alış Faturası', 'İF' => 'İhracat Faturası', 'SF' => 'Satış Faturası', 'SG' => 'Stok Giriş Fişi', 'KF' => 'Kasa Fişi',
    'CK' => 'Çek Dekontu', 'SN' => 'Senet Dekontu', 'DC' => 'Dövizli Cari Fiş', 'CD' => 'Cari Dekont', 'MF' => 'Müstahsil Faturası',
];

/** Sayfa kapısı: yönetici ya da Roller'de muhasebe.sebo_cari_hareketler.read (varsayılan KAPALI). */
function sebo_cari_hareket_can(): bool
{
    return function_exists('muhasebe_sayfa_can') && muhasebe_sayfa_can('sebo_cari_hareketler');
}

/** Ayna kolonları (sebo_ref hariç; ödemenin bağlı olduğu belge ayrıca: sebo_cari_ilgi_kolonlar). */
function sebo_cari_hareket_kolonlar(): array
{
    return ['belge_tipi', 'belge_ref', 'satir_ref', 'tarih', 'cari_ref', 'borc', 'alacak', 'aciklama', 'sistem_aciklama', 'hareket_sinifi', 'sube_ref',
            'dov_ref', 'dov_kodu', 'dov_kuru', 'dov_borc', 'dov_alacak', 'ozet_hash'];
}

/**
 * Ajandan gelen cari hareket satırını doğrular. $ilgi: bağ kolonları kurulu mu (v753); ajan bağı okuduysa satıra ve özete girer. Kolonlar yokken
 * özete de girmez ki sonradan kurulunca satır "aynı" sayılıp boş kalmasın.
 * @return array<string,mixed>
 * @throws InvalidArgumentException
 */
function sebo_cari_hareket_satir_normal(mixed $s, bool $ilgi = false): array
{
    if (!is_array($s)) throw new InvalidArgumentException('Cari hareket satırı nesne olmalı.');
    $ref = sebo_palet_tamsayi($s['ref'] ?? null, 'ref', false);
    if ($ref <= 0) throw new InvalidArgumentException('ref pozitif olmalı.');
    $tam = static fn(string $k): ?int => sebo_palet_tamsayi($s[$k] ?? null, $k);
    $metin = static fn(string $k, int $uz): string => sebo_palet_metin($s[$k] ?? null, $uz, $k);
    $sayi = static fn(string $k): ?string => sebo_palet_sayi($s[$k] ?? null, $k);
    $b = [
        'sebo_ref'        => $ref,
        'belge_tipi'      => $metin('belge_tipi', 4),
        'belge_ref'       => $tam('belge_ref'),
        'satir_ref'       => $tam('satir_ref'),
        'tarih'           => sebo_palet_tarih($s['tarih'] ?? null, 'tarih', false),
        'cari_ref'        => $tam('cari_ref'),
        'borc'            => $sayi('borc'),
        'alacak'          => $sayi('alacak'),
        'aciklama'        => $metin('aciklama', 100),
        'sistem_aciklama' => $metin('sistem_aciklama', 100),
        'hareket_sinifi'  => $tam('hareket_sinifi'),
        'sube_ref'        => $tam('sube_ref'),
        'dov_ref'         => $tam('dov_ref'),
        'dov_kodu'        => $metin('dov_kodu', 10),
        'dov_kuru'        => $sayi('dov_kuru'),
        'dov_borc'        => $sayi('dov_borc'),
        'dov_alacak'      => $sayi('dov_alacak'),
    ];
    if ($ilgi && array_key_exists('ilgi_ref', $s)) $b += ['ilgi_bt' => $metin('ilgi_bt', 4), 'ilgi_ref' => max(0, (int)$tam('ilgi_ref'))];
    $b['ozet_hash'] = sha1((string)json_encode($b, JSON_UNESCAPED_UNICODE));
    return $b;
}

// ---------------------------------------------------------------------------
// Köprü ucu eylemleri
// ---------------------------------------------------------------------------

/** İlerleme noktası (son tam okumanın başındaki GUNCE sonu); hiç tam okuma bitmemişse ya da ayna kurulu değilse null. */
function sebo_cari_hareket_gunce_konum(PDO $pdo): ?int
{
    if (!sebo_cari_hareket_hazir($pdo)) return null;
    $v = $pdo->query("SELECT son_ref FROM sebo_sync_state WHERE kapsam = 'cari_hareket'")->fetchColumn();
    return ($v === false || $v === null) ? null : (int)$v;
}

/** @throws InvalidArgumentException */
function sebo_cari_hareket_kurulu(PDO $pdo): void
{
    if (!sebo_cari_hareket_hazir($pdo)) throw new InvalidArgumentException('cari_hareket_kurulum: cari hareketleri ayna tablosu kurulu değil (migrate.php › SEBO Köprüsü).');
}

/** Eylem `cari_hareket`: {satirlar:[…], tam_kimlik:string} — yalnız tam okumanın parçası olarak gelir. */
function sebo_kopru_cari_hareket(PDO $pdo, array $veri): array
{
    sebo_cari_hareket_kurulu($pdo);
    $satirlar = $veri['satirlar'] ?? null;
    if (!is_array($satirlar) || count($satirlar) > SEBO_CARI_HAREKET_ISTEK_AZAMI) throw new InvalidArgumentException('satirlar listesi yok ya da çok uzun.');
    $tamKimlik = sebo_palet_metin($veri['tam_kimlik'] ?? null, 40, 'tam_kimlik');
    if (!preg_match('/^[A-Za-z0-9_-]{8,40}$/', $tamKimlik)) throw new InvalidArgumentException('tam_kimlik geçersiz.');

    $normal = [];
    $ilgi = sebo_cari_ilgi_hazir($pdo);
    foreach ($satirlar as $s) { $n = sebo_cari_hareket_satir_normal($s, $ilgi); $normal[$n['sebo_ref']] = $n; }
    $mevcut = [];
    foreach (array_chunk(array_keys($normal), 500) as $parca) {
        $st = $pdo->prepare('SELECT id, sebo_ref, ozet_hash FROM sebo_cari_hareketleri WHERE sebo_ref IN (' . implode(',', array_fill(0, count($parca), '?')) . ')');
        $st->execute($parca);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $mevcut[(int)$r['sebo_ref']] = $r;
    }
    $kol = sebo_cari_hareket_kolonlar();
    // Bağ bu sayfada okunduysa yazılır; okunmadıysa (eski ajan, düşen okuma) kayıtlı değer korunur.
    if ($normal && array_filter($normal, static fn(array $n): bool => !array_key_exists('ilgi_ref', $n)) === []) $kol = array_merge($kol, ['ilgi_bt', 'ilgi_ref']);
    $simdi = date('Y-m-d H:i:s');
    $yeni = $degisen = $ayni = 0;
    $pdo->beginTransaction();
    $ins = $pdo->prepare('INSERT INTO sebo_cari_hareketleri (sebo_ref, ' . implode(', ', $kol) . ', tam_kimlik, ilk_gorulme, son_gorulme) VALUES (?, '
        . implode(', ', array_fill(0, count($kol), '?')) . ', ?, ?, ?)');
    $upd = $pdo->prepare('UPDATE sebo_cari_hareketleri SET ' . implode(' = ?, ', $kol) . ' = ?, tam_kimlik = ?, son_gorulme = ? WHERE id = ?');
    $gor = $pdo->prepare('UPDATE sebo_cari_hareketleri SET tam_kimlik = ?, son_gorulme = ? WHERE id = ?');
    foreach ($normal as $ref => $b) {
        $m = $mevcut[$ref] ?? null;
        if ($m !== null && (string)$m['ozet_hash'] === $b['ozet_hash']) { $gor->execute([$tamKimlik, $simdi, (int)$m['id']]); $ayni++; continue; }
        $deg = array_map(static fn(string $k) => $b[$k], $kol);
        if ($m === null) { $ins->execute(array_merge([$ref], $deg, [$tamKimlik, $simdi, $simdi])); $yeni++; }
        else { $upd->execute(array_merge($deg, [$tamKimlik, $simdi, (int)$m['id']])); $degisen++; }
    }
    $pdo->commit();
    return ['yeni' => $yeni, 'degisen' => $degisen, 'ayni' => $ayni];
}

/**
 * Eylem `cari_hareket_tam_bitti`: {tam_kimlik, gunce_ref, okunan} — sayılar tutarsa bu turda görülmeyen satırlar aynadan SİLİNİR.
 * Güvenlik: eksik parça (sayı tutmaz) ya da hiç satır okunmadığı hâlde aynanın dolu olması → hiçbir satır silinmez.
 */
function sebo_kopru_cari_hareket_tam_bitti(PDO $pdo, array $veri): array
{
    sebo_cari_hareket_kurulu($pdo);
    $tamKimlik = sebo_palet_metin($veri['tam_kimlik'] ?? null, 40, 'tam_kimlik');
    if (!preg_match('/^[A-Za-z0-9_-]{8,40}$/', $tamKimlik)) throw new InvalidArgumentException('tam_kimlik geçersiz.');
    $gunce = sebo_palet_tamsayi($veri['gunce_ref'] ?? null, 'gunce_ref', false);
    $okunan = sebo_palet_tamsayi($veri['okunan'] ?? null, 'okunan', false);
    $st = $pdo->prepare('SELECT COUNT(*) FROM sebo_cari_hareketleri WHERE tam_kimlik = ?');
    $st->execute([$tamKimlik]);
    $g = (int)$st->fetchColumn();
    if ($g !== $okunan) throw new InvalidArgumentException("tam tur eksik: okunan $okunan, sitede görülen $g — silme yapılmadı.");
    $toplam = (int)$pdo->query('SELECT COUNT(*) FROM sebo_cari_hareketleri')->fetchColumn();
    if ($okunan === 0 && $toplam > 0) throw new InvalidArgumentException('tam tur boş: SEBO\'dan hiç cari hareket okunmadı, ayna korunuyor.');
    $simdi = date('Y-m-d H:i:s');
    $pdo->beginTransaction();
    $st = $pdo->prepare('DELETE FROM sebo_cari_hareketleri WHERE tam_kimlik <> ?');
    $st->execute([$tamKimlik]);
    $silinen = $st->rowCount();
    $ozet = "tam okuma: $okunan satır · kaldırılan $silinen";
    $u = $pdo->prepare("UPDATE sebo_sync_state SET son_ref = ?, son_damga = ?, son_uzlastirma = ?, kayit_say = ?, ozet = ?, guncelleme = ? WHERE kapsam = 'cari_hareket'");
    $u->execute([$gunce, $simdi, $simdi, $okunan, $ozet, $simdi]);
    if ($u->rowCount() === 0) {
        $pdo->prepare('INSERT INTO sebo_sync_state (kapsam, son_ref, son_damga, son_uzlastirma, kayit_say, ozet, guncelleme) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute(['cari_hareket', $gunce, $simdi, $simdi, $okunan, $ozet, $simdi]);
    }
    $pdo->commit();
    return ['silinen' => $silinen, 'okunan' => $okunan];
}

// ---------------------------------------------------------------------------
// Ekran
// ---------------------------------------------------------------------------

/** Para birimi anahtarı: dövizsiz / TL satır 'TL', diğerleri SEBO döviz adı (EUR, USD, RUB, GBP). SQL ifadesi (h = tablo takma adı). */
function sebo_cari_pb_sql(string $h = 'h'): string
{
    return "CASE WHEN $h.dov_kodu = '' OR $h.dov_kodu = 'TL' THEN 'TL' ELSE $h.dov_kodu END";
}

/** Belge tipinin ekran adı (bilinmeyen kod olduğu gibi). */
function sebo_cari_belge_ad(string $tip): string
{
    return SEBO_CARI_BELGE_TIPLERI[$tip] ?? $tip;
}

/** @return array{ara:string,pb:string,sifir:bool,sayfa:int} */
function sebo_cari_bakiye_suzgec(array $get): array
{
    $ara = is_string($get['ara'] ?? null) ? mb_substr(trim($get['ara']), 0, 60) : '';
    $pb = is_string($get['pb'] ?? null) && preg_match('/^[A-ZÇĞİÖŞÜ]{2,10}$/u', $get['pb']) ? $get['pb'] : '';
    return ['ara' => $ara, 'pb' => $pb, 'sifir' => !empty($get['sifir']), 'sayfa' => min(100000, max(1, (int)($get['sayfa'] ?? 1)))];
}

/**
 * Cari bakiyeleri: cari × para birimi başına borç, alacak, bakiye (borç − alacak), hareket sayısı, son tarih.
 * Varsayılan: bakiyesi sıfır olanlar gizli (?sifir=1 gösterir). Sıra: cari kodu.
 * @return array{satirlar:list<array<string,mixed>>,adet:int,toplam:array<string,array{borc:float,alacak:float}>}
 */
function sebo_cari_bakiyeler(PDO $pdo, array $f): array
{
    $pb = sebo_cari_pb_sql();
    $w = []; $p = [];
    if ($f['ara'] !== '') {
        $w[] = "EXISTS (SELECT 1 FROM sebo_kartlar k WHERE k.tur = 'cari' AND k.sebo_anahtar = CONCAT('', h.cari_ref) AND (k.ad LIKE ? ESCAPE '!' OR k.kod LIKE ? ESCAPE '!'))";
        $desen = '%' . strtr($f['ara'], ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
        array_push($p, $desen, $desen);
    }
    if ($f['pb'] !== '') { $w[] = "$pb = ?"; $p[] = $f['pb']; }
    $where = $w ? 'WHERE ' . implode(' AND ', $w) : '';
    $having = $f['sifir'] ? '' : 'HAVING ABS(COALESCE(SUM(y.borc),0) - COALESCE(SUM(y.alacak),0)) >= 0.005';
    // Para birimi iç sorguda bir kez hesaplanır; dışta yalnız sütunla gruplanır (MySQL/MariaDB ONLY_FULL_GROUP_BY ifadeyle gruplamayı reddeder).
    $ic = "SELECT y.cari_ref, y.pb, COALESCE(SUM(y.borc),0) AS borc, COALESCE(SUM(y.alacak),0) AS alacak, COUNT(*) AS adet, MAX(y.tarih) AS son_tarih
        FROM (SELECT h.cari_ref, h.borc, h.alacak, h.tarih, $pb AS pb FROM sebo_cari_hareketleri h $where) y GROUP BY y.cari_ref, y.pb $having";
    $say = $pdo->prepare("SELECT COUNT(*) FROM ($ic) x");
    $say->execute($p);
    $adet = (int)$say->fetchColumn();
    $top = $pdo->prepare("SELECT x.pb, SUM(x.borc) AS borc, SUM(x.alacak) AS alacak FROM ($ic) x GROUP BY x.pb ORDER BY CASE WHEN x.pb = 'TL' THEN 0 ELSE 1 END, x.pb");
    $top->execute($p);
    $toplam = [];
    foreach ($top->fetchAll(PDO::FETCH_ASSOC) as $r) $toplam[(string)$r['pb']] = ['borc' => (float)$r['borc'], 'alacak' => (float)$r['alacak']];
    $ofs = ($f['sayfa'] - 1) * SEBO_CARI_HAREKET_SAYFA;
    $st = $pdo->prepare("SELECT x.*, k.kod, k.ad FROM ($ic) x LEFT JOIN sebo_kartlar k ON k.tur = 'cari' AND k.sebo_anahtar = CONCAT('', x.cari_ref)
        ORDER BY CASE WHEN k.kod IS NULL THEN 1 ELSE 0 END, k.kod, x.cari_ref, CASE WHEN x.pb = 'TL' THEN 0 ELSE 1 END, x.pb LIMIT " . SEBO_CARI_HAREKET_SAYFA . " OFFSET $ofs");
    $st->execute($p);
    return ['satirlar' => $st->fetchAll(PDO::FETCH_ASSOC), 'adet' => $adet, 'toplam' => $toplam];
}

/** @return array{cari:int,bas:string,bit:string} */
function sebo_cari_ekstre_suzgec(array $get): array
{
    $tarih = static fn($v): string => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : '';
    $cari = is_string($get['cari'] ?? null) && ctype_digit($get['cari']) && strlen($get['cari']) <= 12 ? (int)$get['cari'] : 0;
    return ['cari' => $cari, 'bas' => $tarih($get['bas'] ?? null), 'bit' => $tarih($get['bit'] ?? null)];
}

/**
 * Tek cari ekstresi, PARA BİRİMİNE GÖRE ayrı bölümler: devir (başlangıçtan önceki borç − alacak), satırlar (tarih + REF sırası)
 * ve yürüyen bakiye; satıra aynadaki belgenin numarası eklenir (alış / ihracat / stok giriş / kasa aynası kuruluysa).
 * @return array<string,array{devir:float,satirlar:list<array<string,mixed>>,borc:float,alacak:float}>
 */
function sebo_cari_ekstre(PDO $pdo, array $f): array
{
    $pb = sebo_cari_pb_sql();
    $o = [];
    $dw = ['h.cari_ref = ?']; $dp = [$f['cari']];
    if ($f['bas'] !== '') {
        $st = $pdo->prepare("SELECT y.pb, COALESCE(SUM(y.borc),0) - COALESCE(SUM(y.alacak),0) AS devir FROM (SELECT h.borc, h.alacak, $pb AS pb FROM sebo_cari_hareketleri h WHERE h.cari_ref = ? AND h.tarih < ?) y GROUP BY y.pb");
        $st->execute([$f['cari'], $f['bas']]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $o[(string)$r['pb']] = ['devir' => (float)$r['devir'], 'satirlar' => [], 'borc' => 0.0, 'alacak' => 0.0];
        $dw[] = 'h.tarih >= ?'; $dp[] = $f['bas'];
    }
    if ($f['bit'] !== '') { $dw[] = 'h.tarih <= ?'; $dp[] = $f['bit']; }
    $st = $pdo->prepare("SELECT h.*, $pb AS pb FROM sebo_cari_hareketleri h WHERE " . implode(' AND ', $dw) . ' ORDER BY h.tarih, h.sebo_ref');
    $st->execute($dp);
    $satirlar = $st->fetchAll(PDO::FETCH_ASSOC);
    $no = sebo_cari_belge_nolari($pdo, $satirlar);
    foreach ($satirlar as $r) {
        $k = (string)$r['pb'];
        $o[$k] ??= ['devir' => 0.0, 'satirlar' => [], 'borc' => 0.0, 'alacak' => 0.0];
        $o[$k]['borc'] += (float)($r['borc'] ?? 0);
        $o[$k]['alacak'] += (float)($r['alacak'] ?? 0);
        $r['belge_no'] = $no[$r['belge_tipi'] . ':' . (int)$r['belge_ref']] ?? null;
        $o[$k]['satirlar'][] = $r;
    }
    foreach ($o as &$bolum) {
        $b = $bolum['devir'];
        foreach ($bolum['satirlar'] as &$r) { $b += (float)($r['borc'] ?? 0) - (float)($r['alacak'] ?? 0); $r['bakiye'] = $b; }
        unset($r);
    }
    unset($bolum);
    uksort($o, static fn(string $a, string $b): int => [$a !== 'TL', $a] <=> [$b !== 'TL', $b]);
    return $o;
}

/**
 * Belge tipi → aynadaki belge tablosu ve sayfası. Aynası kurulu olmayan / izni olmayan tip bağlantısız gösterilir.
 * `bag` = bağlantı: ref → sayfa.php?ref=<SEBO REF> (ayrıntı sayfası var) · belge → sayfa.php?belge=<no> (tek satırlı belge, liste süzgeci).
 * @return array<string,array{tablo:string,sayfa:string,bag:string}>
 */
function sebo_cari_belge_aynalari(): array
{
    return [
        'AF' => ['tablo' => 'sebo_alis_faturalari', 'sayfa' => 'sebo_alis_faturalari', 'bag' => 'ref'],
        'İF' => ['tablo' => 'sebo_ihracat_faturalari', 'sayfa' => 'sebo_ihracat_faturalari', 'bag' => 'ref'],
        'SF' => ['tablo' => 'sebo_satis_faturalari', 'sayfa' => 'sebo_satis_faturalari', 'bag' => 'ref'],
        'SG' => ['tablo' => 'sebo_stok_giris_fisleri', 'sayfa' => 'sebo_stok_giris_fisleri', 'bag' => 'ref'],
        'KF' => ['tablo' => 'sebo_kasa_hareketleri', 'sayfa' => 'sebo_kasa_fisleri', 'bag' => 'belge'],
        'CK' => ['tablo' => 'sebo_cek_dekontlari', 'sayfa' => 'sebo_cek_dekontu', 'bag' => 'ref'],         // v658; CARIHAREKET.BELGE_REF = CEKDEKONT.REF
        'DC' => ['tablo' => 'sebo_dovizli_fisler', 'sayfa' => 'sebo_dovizli_cari_fisleri', 'bag' => 'belge'], // v658; = DOVIZLIFISHAREKET.REF
    ];
}

/** @return array<string,string> "TİP:belge_ref" → belge no (aynada varsa). */
function sebo_cari_belge_nolari(PDO $pdo, array $satirlar): array
{
    $istek = [];
    foreach ($satirlar as $r) if ((int)($r['belge_ref'] ?? 0) > 0) $istek[(string)$r['belge_tipi']][(int)$r['belge_ref']] = true;
    $o = [];
    foreach (sebo_cari_belge_aynalari() as $tip => $a) {
        if (empty($istek[$tip])) continue;
        foreach (array_chunk(array_keys($istek[$tip]), 500) as $parca) {
            try {
                $st = $pdo->prepare("SELECT sebo_ref, belge_no FROM {$a['tablo']} WHERE sebo_ref IN (" . implode(',', array_fill(0, count($parca), '?')) . ')');
                $st->execute($parca);
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $o[$tip . ':' . (int)$r['sebo_ref']] = (string)($r['belge_no'] ?? '');
            } catch (PDOException $e) {
                break;   // ayna kurulu değil: numarasız gösterilir
            }
        }
    }
    return $o;
}

/** Ekran üstü durum. */
function sebo_cari_hareket_durum(PDO $pdo): array
{
    $s = $pdo->query("SELECT son_ref, son_damga, son_uzlastirma, ozet FROM sebo_sync_state WHERE kapsam = 'cari_hareket'")->fetch(PDO::FETCH_ASSOC) ?: [];
    return [
        'satir'     => (int)$pdo->query('SELECT COUNT(*) FROM sebo_cari_hareketleri')->fetchColumn(),
        'cari'      => (int)$pdo->query('SELECT COUNT(DISTINCT cari_ref) FROM sebo_cari_hareketleri')->fetchColumn(),
        'son_tam'   => $s['son_uzlastirma'] ?? null,
        'gunce'     => isset($s['son_ref']) ? (int)$s['son_ref'] : null,
        'ozet'      => (string)($s['ozet'] ?? ''),
    ];
}
