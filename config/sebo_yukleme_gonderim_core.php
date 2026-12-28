<?php
// =========================================================
// config/sebo_yukleme_gonderim_core.php — SEBO araç yükleme gönderimi: yerel taslak → kontrollü SEBO yazımı (include-only)
//
// Taslak = başlık (bizim kartlar: müşteri, nakliyatçı, depo, şube) + SEBO'da ZATEN OLAN palet fişlerinin seçimi (SEBO REF).
// Satır değerleri elle girilmez: gönderimde SEBO palet aynasından türetilir (SEBO kuralı, gerçek kopyada 6007 satırla doğrulandı):
//   daralı = palet fişi daralısı (tam kg) · dara = yuvarla(adet × ambalaj darası + palet darası) · safi = daralı − dara ·
//   başlık PALET/ADET/DARALI/DARA/SAFI = satır toplamları (config/sebo_gonderim_ortak.php › sebo_yukleme_yuk_dogrula).
// Ajan yazarken her palet fişini SEBO'da YENİDEN okur (var, iptal değil, başka yüklemede değil, değerler aynı); palet fişine
// YUKLEME_REF işaretini SEBO'nun kendi tetikleyicisi koyar (ajan paketindeki yükleme yazıcısı).
//
// GÜVENLİK KİLİTLERİ (palet gönderimiyle aynı + ayrı anahtar):
//   1) `yukleme_acik` anahtarı (sebo_gonderim_ayar) VARSAYILAN KAPALI, palet anahtarından AYRI; yalnız yönetici açar.
//   2) hedef_db = ajanın bağlı FDB adı (sebo_kopru_gonderim_al iki taraftan denetler).
//   3) "SEBO'ya gönder" = sayfa izni + içerik anahtarı ui.sebo.yukleme_gonder (VARSAYILAN KAPALI; since = 0).
//   4) Eşlemesiz kart / kullanıcı → reddedilir (varsayım YOK). Palet fişi aynada yoksa, iptal/silinmişse, başka yüklemedeyse
//      ya da başka bir yerel yükleme gönderiminde kullanılıyorsa → reddedilir.
// Kuyruk / köprü ucu / geri al / incelendi palet gönderimiyle ORTAK (config/sebo_gonderim_core.php; modul = arac_yukleme).
// Yazan fonksiyonlar yetki KONTROL ETMEZ (uçların işi) ve audit yazar (module = sebo_yukleme_gonderim).
// Test: php scripts/sebo_yukleme_gonderim_smoke.php
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

require_once __DIR__ . '/sebo_gonderim_core.php';
require_once __DIR__ . '/sebo_palet_core.php';

const SEBO_YUKLEME_GONDERIM_AUDIT = 'sebo_yukleme_gonderim';
const SEBO_YUKLEME_ADAY_AZAMI = 300;           // taslak ekranında listelenen boştaki palet fişi
const SEBO_YUKLEME_ADAY_GUN = 30;              // varsayılan geriye bakış (gün)

/** "SEBO'ya gönder" (araç yükleme) / geri al / incelendi: sayfa + içerik anahtarı ui.sebo.yukleme_gonder (VARSAYILAN KAPALI). */
function sebo_yukleme_gonder_can(): bool
{
    return sebo_gonderim_can() && function_exists('icerik_can') && icerik_can('sebo.yukleme_gonder');
}

/**
 * Palet fişini kilitleyen (başka taslağa seçilemez) yerel gönderim durumları: taslak ve hatalı OLMAYAN her durum.
 * DİKKAT: gonderim_hatasi da kilitler, eğer son işi hâlâ CANLIYSA (kuyrukta/tekrar_dene/calisiyor/belirsiz) — köprü onu
 * kendiliğinden yeniden gönderir (bkz. sebo_yukleme_yerelde_kullanilan).
 */
function sebo_yukleme_kilitli_durumlar(): array
{
    return array_values(array_diff(array_keys(SeboKayitDurumu::GECISLER), SeboKayitDurumu::GONDERILEBILIR));
}

/** Köprünün hâlâ işleyeceği (yeniden deneyeceği ya da sonucunu arayacağı) iş durumları. */
function sebo_yukleme_canli_is_durumlari(): array
{
    return [SeboIsDurumu::KUYRUKTA, SeboIsDurumu::TEKRAR_DENE, SeboIsDurumu::CALISIYOR, SeboIsDurumu::BELIRSIZ];
}

/** @return array{kayit:array<string,mixed>,paletler:list<int>}|null */
function sebo_yukleme_gonderim_getir(PDO $pdo, int $id): ?array
{
    $k = sebo_gonderim_kayit_satir($pdo, SEBO_GONDERIM_MODUL_YUKLEME, $id);
    if ($k === null) return null;
    $st = $pdo->prepare('SELECT paletfisi_ref FROM sebo_yukleme_gonderim_paletleri WHERE gonderim_id = ? ORDER BY sira, id');
    $st->execute([$id]);
    return ['kayit' => $k, 'paletler' => array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN))];
}

/**
 * Formdan gelen taslağı ayrıştırır (eşleme DENETLENMEZ — o gönderimde). @param array<string,mixed> $g
 * @return array{kayit:array<string,mixed>,paletler:list<int>}
 */
function sebo_yukleme_gonderim_girdi(array $g): array
{
    $tarih = trim((string)($g['tarih'] ?? ''));
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $tarih);
    if (!$dt || $dt->format('Y-m-d') !== $tarih) throw new InvalidArgumentException('Tarih geçersiz.');
    $metin = static function (mixed $v, int $uz, string $alan): string {
        $s = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string)($v ?? '')) ?? '');
        $s = tr_buyuk($s);
        if (mb_strlen($s) > $uz) throw new InvalidArgumentException("$alan en çok $uz karakter olabilir (SEBO sınırı).");
        return $s;
    };
    $id = static fn(mixed $v): ?int => is_numeric($v) && (int)$v > 0 ? (int)$v : null;
    $plaka = static fn(mixed $v, string $alan): string => preg_replace('/\s+/u', '', $metin($v, SEBO_YUKLEME_SINIR['plaka'], $alan)) ?? '';
    $kayit = [
        'tarih' => $tarih,
        'parti_no' => $metin($g['parti_no'] ?? '', SEBO_YUKLEME_SINIR['parti_no'], 'Parti no'),
        'cari_id' => $id($g['cari_id'] ?? null),
        'nakliyatci_id' => $id($g['nakliyatci_id'] ?? null),
        'plaka' => $plaka($g['plaka'] ?? '', 'Plaka'),
        'dorse' => $plaka($g['dorse'] ?? '', 'Dorse'),
        'sofor' => $metin($g['sofor'] ?? '', SEBO_YUKLEME_SINIR['sofor'], 'Şoför'),
        'aciklama' => $metin($g['aciklama'] ?? '', SEBO_YUKLEME_SINIR['aciklama'], 'Açıklama'),
        'aciklama2' => $metin($g['aciklama2'] ?? '', SEBO_YUKLEME_SINIR['aciklama2'], 'Açıklama 2'),
        'depo_id' => $id($g['depo_id'] ?? null),
        'sube_id' => $id($g['sube_id'] ?? null),
    ];
    $paletler = [];
    foreach ((array)($g['palet'] ?? []) as $v) {
        if (!is_scalar($v) || !ctype_digit((string)$v) || (int)$v <= 0 || (int)$v > 2147483647) throw new InvalidArgumentException('Geçersiz palet fişi seçimi.');
        $paletler[(int)$v] = true;
    }
    if (count($paletler) > SEBO_YUKLEME_SINIR['detay_azami']) throw new InvalidArgumentException('En çok ' . SEBO_YUKLEME_SINIR['detay_azami'] . ' palet fişi seçilebilir.');
    return ['kayit' => $kayit, 'paletler' => array_keys($paletler)];
}

/** Taslak ekle (id = 0) ya da düzelt. Palet seçimi sırası = SEBO satır sırası. @return int taslak id */
function sebo_yukleme_gonderim_kaydet(PDO $pdo, int $id, array $girdi, int $uid): int
{
    $simdi = date('Y-m-d H:i:s');
    $k = $girdi['kayit'];
    $kol = ['tarih', 'parti_no', 'cari_id', 'nakliyatci_id', 'plaka', 'dorse', 'sofor', 'aciklama', 'aciklama2', 'depo_id', 'sube_id'];
    $deg = array_map(static fn(string $c) => $k[$c], $kol);
    $icte = $pdo->inTransaction();   // çağıranın transaction'ı varsa onu kullanır (sebo_yukleme_yeni.php)
    if (!$icte) $pdo->beginTransaction();
    try {
        $eski = null;
        if ($id > 0) {
            $eski = sebo_yukleme_gonderim_getir($pdo, $id);
            if ($eski === null) throw new InvalidArgumentException('Yükleme taslağı bulunamadı.');
            if (!sebo_gonderim_duzenlenebilir($eski['kayit'])) throw new InvalidArgumentException('Bu yükleme SEBO\'ya gönderim sürecinde; düzenlenemez.');
            $st = $pdo->prepare('UPDATE sebo_yukleme_gonderimleri SET ' . implode(', ', array_map(static fn(string $c): string => "$c = ?", $kol))
                . ', durum = ?, updated_at = ?, updated_by = ? WHERE id = ? AND durum = ? AND sebo_ref IS NULL');
            $st->execute([...$deg, SeboKayitDurumu::YEREL_TASLAK, $simdi, $uid ?: null, $id, $eski['kayit']['durum']]);
            if ($st->rowCount() !== 1) throw new InvalidArgumentException('Taslak bu arada değişti; sayfayı yenileyin.');
            sebo_gonderim_eski_is_iptal($pdo, $eski['kayit']);
            $pdo->prepare('DELETE FROM sebo_yukleme_gonderim_paletleri WHERE gonderim_id = ?')->execute([$id]);
        } else {
            $pdo->prepare('INSERT INTO sebo_yukleme_gonderimleri (' . implode(', ', $kol) . ', durum, created_at, created_by) VALUES ('
                . implode(', ', array_fill(0, count($kol) + 3, '?')) . ')')->execute([...$deg, SeboKayitDurumu::YEREL_TASLAK, $simdi, $uid ?: null]);
            $id = (int)$pdo->lastInsertId();
        }
        $ins = $pdo->prepare('INSERT INTO sebo_yukleme_gonderim_paletleri (gonderim_id, sira, paletfisi_ref) VALUES (?, ?, ?)');
        foreach ($girdi['paletler'] as $i => $ref) $ins->execute([$id, $i + 1, $ref]);
        if (!$icte) $pdo->commit();
    } catch (Throwable $e) {
        if (!$icte && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    if (function_exists('audit_log_event')) {
        // Şoför adı (kişisel veri) audit'e yazılmaz: yalnız var/yok.
        $iz = static fn(array $r): array => ['sofor' => ($r['sofor'] ?? '') !== '' ? '(var)' : ''] + $r;
        audit_log_event($eski ? 'update' : 'create', SEBO_YUKLEME_GONDERIM_AUDIT, $id,
            $eski ? ['kayit' => $iz(array_intersect_key($eski['kayit'], array_flip($kol))), 'palet_say' => count($eski['paletler'])] : null,
            ['kayit' => $iz($k), 'palet_say' => count($girdi['paletler'])]);
    }
    return $id;
}

function sebo_yukleme_gonderim_sil(PDO $pdo, int $id, int $uid): void
{
    $eski = sebo_yukleme_gonderim_getir($pdo, $id);
    if ($eski === null) throw new InvalidArgumentException('Yükleme taslağı bulunamadı.');
    if (!sebo_gonderim_duzenlenebilir($eski['kayit'])) throw new InvalidArgumentException('SEBO\'ya gönderim sürecindeki ya da gönderilmiş yükleme silinemez.');
    $icte = $pdo->inTransaction();   // çağıranın transaction'ı varsa onu kullanır (sebo_yukleme_yeni.php)
    if (!$icte) $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('DELETE FROM sebo_yukleme_gonderimleri WHERE id = ? AND durum = ? AND sebo_ref IS NULL');
        $st->execute([$id, $eski['kayit']['durum']]);
        if ($st->rowCount() !== 1) throw new InvalidArgumentException('Taslak bu arada değişti; sayfayı yenileyin.');
        $pdo->prepare('DELETE FROM sebo_yukleme_gonderim_paletleri WHERE gonderim_id = ?')->execute([$id]);
        sebo_gonderim_eski_is_iptal($pdo, $eski['kayit']);
        if (!$icte) $pdo->commit();
    } catch (Throwable $e) {
        if (!$icte && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    if (function_exists('audit_log_event')) audit_log_event('delete', SEBO_YUKLEME_GONDERIM_AUDIT, $id, ['durum' => $eski['kayit']['durum'], 'palet_say' => count($eski['paletler'])], null);
}

// ---------------------------------------------------------------------------
// Palet fişleri (SEBO aynası)
// ---------------------------------------------------------------------------

/** Palet fişi başına SEBO aynasından özet (başlık + satır toplamları). @param list<int> $refler @return array<int,array<string,mixed>> */
function sebo_yukleme_palet_ozetleri(PDO $pdo, array $refler): array
{
    $refler = array_values(array_unique(array_filter(array_map('intval', $refler), static fn(int $r): bool => $r > 0)));
    if (!$refler || !sebo_palet_hazir($pdo)) return [];
    $o = [];
    foreach (array_chunk($refler, 500) as $parca) {
        $in = implode(', ', array_fill(0, count($parca), '?'));
        $st = $pdo->prepare('SELECT f.sebo_ref, f.tarih, f.belge_no, f.parti_no, f.cari_ref, f.palet_ref, f.plt_dara, f.yukleme_ref, f.iptal, f.silindi,'
            . ' COUNT(d.id) AS n, COUNT(DISTINCT d.stok_ref) AS ns, COUNT(DISTINCT d.ambalaj_ref) AS na, MIN(d.stok_ref) AS stok_ref, MIN(d.ambalaj_ref) AS ambalaj_ref,'
            . ' MIN(d.amb_dara) AS amb_min, MAX(d.amb_dara) AS amb_max, SUM(d.adet) AS adet, SUM(d.darali) AS darali, SUM(d.safi) AS safi'
            . ' FROM sebo_palet_fisleri f LEFT JOIN sebo_palet_detaylari d ON d.belge_ref = f.sebo_ref WHERE f.sebo_ref IN (' . $in . ')'
            . ' GROUP BY f.sebo_ref, f.tarih, f.belge_no, f.parti_no, f.cari_ref, f.palet_ref, f.plt_dara, f.yukleme_ref, f.iptal, f.silindi');
        $st->execute($parca);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $o[(int)$r['sebo_ref']] = $r;
    }
    return $o;
}

/** SEBO araç yükleme aynasında satırı olan palet fişleri (ayna kuruluysa). @param list<int> $refler @return array<int,int> palet → yükleme REF */
function sebo_yukleme_aynada_kullanilan(PDO $pdo, array $refler): array
{
    if (!$refler || !sebo_yukleme_hazir($pdo)) return [];
    $o = [];
    foreach (array_chunk(array_values($refler), 500) as $parca) {
        $st = $pdo->prepare('SELECT d.paletfisi_ref, d.belge_ref FROM sebo_yukleme_detaylari d JOIN sebo_yukleme_fisleri f ON f.sebo_ref = d.belge_ref'
            . ' WHERE f.silindi = 0 AND d.paletfisi_ref IN (' . implode(', ', array_fill(0, count($parca), '?')) . ')');
        $st->execute($parca);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $o[(int)$r['paletfisi_ref']] = (int)$r['belge_ref'];
    }
    return $o;
}

/**
 * Başka yerel yükleme gönderiminde kullanılan palet fişleri: kilitli durumdakiler + son işi CANLI olan gonderim_hatasi
 * (köprü onu kendiliğinden yeniden gönderecek; o paletler boşta sayılırsa ikinci yüklemeye girip SEBO'da çakışır).
 * Aday listesi, hazırlık ve gönderim anındaki yarış denetimi AYNI fonksiyonu kullanır. @return array<int,int> palet → gönderim id
 */
function sebo_yukleme_yerelde_kullanilan(PDO $pdo, array $refler, int $haricId = 0): array
{
    if (!$refler) return [];
    $kd = sebo_yukleme_kilitli_durumlar();
    $canli = sebo_yukleme_canli_is_durumlari();
    $yer = static fn(array $a): string => implode(', ', array_fill(0, count($a), '?'));
    // v708: yazılmış yükleme SEBO aynasına geldiyse paletin durumunu ayna söyler (sebo_yukleme_aynada_kullanilan): SEBO'da iptal edilen
    // ya da yüklemeden çıkarılan palet yeniden yüklenebilsin.
    $aynada = sebo_yukleme_hazir($pdo) ? ' AND NOT (g.durum = ? AND EXISTS (SELECT 1 FROM sebo_yukleme_fisleri y WHERE y.sebo_ref = g.sebo_ref))' : '';
    $o = [];
    foreach (array_chunk(array_values($refler), 500) as $parca) {
        $st = $pdo->prepare('SELECT p.paletfisi_ref, g.id FROM sebo_yukleme_gonderim_paletleri p JOIN sebo_yukleme_gonderimleri g ON g.id = p.gonderim_id'
            . ' LEFT JOIN sebo_sync_jobs j ON j.id = g.son_is_id'
            . ' WHERE g.id <> ? AND (g.durum IN (' . $yer($kd) . ') OR (g.durum = ? AND j.durum IN (' . $yer($canli) . ')))'
            . ' AND p.paletfisi_ref IN (' . $yer($parca) . ')' . $aynada);
        $st->execute([$haricId, ...$kd, SeboKayitDurumu::GONDERIM_HATASI, ...$canli, ...$parca, ...($aynada !== '' ? [SeboKayitDurumu::ESITLENDI] : [])]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $o[(int)$r['paletfisi_ref']] = (int)$r['id'];
    }
    return $o;
}

/**
 * Taslağa eklenebilecek palet fişleri (aynada boşta: iptal/silinmiş değil, YUKLEME_REF yok, yükleme aynasında satırı yok).
 * @param array{baslangic?:string,parti?:string} $suz @return list<array<string,mixed>> (en yeniden; kilitli = başka yerel gönderimde)
 */
function sebo_yukleme_palet_adaylari(PDO $pdo, array $suz = [], int $haricId = 0): array
{
    if (!sebo_palet_hazir($pdo)) return [];
    $bas = (string)($suz['baslangic'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $bas)) $bas = date('Y-m-d', strtotime('-' . SEBO_YUKLEME_ADAY_GUN . ' days'));
    $w = ['f.silindi = 0', 'f.iptal = 0', '(f.yukleme_ref IS NULL OR f.yukleme_ref = 0)', 'f.tarih >= ?'];
    $p = [$bas];
    $parti = trim((string)($suz['parti'] ?? ''));
    if ($parti !== '') { $w[] = 'f.parti_no LIKE ?'; $p[] = '%' . str_replace(['%', '_'], ['\\%', '\\_'], tr_buyuk($parti)) . '%'; }
    $st = $pdo->prepare('SELECT f.sebo_ref FROM sebo_palet_fisleri f WHERE ' . implode(' AND ', $w) . ' ORDER BY f.tarih DESC, f.sebo_ref DESC LIMIT ' . SEBO_YUKLEME_ADAY_AZAMI);
    $st->execute($p);
    $refler = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    $oz = sebo_yukleme_palet_ozetleri($pdo, $refler);
    $ayna = sebo_yukleme_aynada_kullanilan($pdo, $refler);
    $yerel = sebo_yukleme_yerelde_kullanilan($pdo, $refler, $haricId);
    $o = [];
    foreach ($refler as $r) {
        if (!isset($oz[$r]) || isset($ayna[$r])) continue;
        $o[] = $oz[$r] + ['kilitli_gonderim' => $yerel[$r] ?? null];
    }
    return $o;
}

// ---------------------------------------------------------------------------
// Gönderime hazırlık + gönder
// ---------------------------------------------------------------------------

/**
 * Palet fişlerinden SEBO yükleme satırları (yeni yükleme ve var olan yüklemeye ekleme ortak). Uymayan fişin nedeni $h'ye yazılır.
 * @param list<int> $refler @param list<string> $h @return list<array<string,mixed>>
 */
function sebo_yukleme_detay_hazirla(PDO $pdo, array $refler, int $haricId, array &$h): array
{
    $oz = sebo_yukleme_palet_ozetleri($pdo, $refler);
    $ayna = sebo_yukleme_aynada_kullanilan($pdo, $refler);
    $yerel = sebo_yukleme_yerelde_kullanilan($pdo, $refler, $haricId);
    $detay = [];
    foreach ($refler as $r) {
        $o = $oz[$r] ?? null;
        $ad = 'Palet fişi ' . ($o !== null && $o['belge_no'] !== null ? (int)$o['belge_no'] : 'REF ' . $r);
        if ($o === null) { $h[] = "$ad SEBO aynasında yok."; continue; }
        if ((int)$o['silindi'] === 1 || (int)$o['iptal'] === 1) { $h[] = "$ad SEBO'da silinmiş ya da iptal."; continue; }
        if ((int)($o['yukleme_ref'] ?? 0) !== 0 || isset($ayna[$r])) { $h[] = "$ad SEBO'da zaten bir araç yüklemesinde."; continue; }
        if (isset($yerel[$r])) { $h[] = "$ad başka bir yükleme gönderiminde (#{$yerel[$r]}) kullanılıyor."; continue; }
        if ((int)$o['n'] === 0) { $h[] = "$ad satırı yok."; continue; }
        if ((int)$o['ns'] !== 1 || (int)$o['na'] !== 1 || abs((float)$o['amb_min'] - (float)$o['amb_max']) > 0.00001) { $h[] = "$ad birden çok ürün/ambalaj içeriyor."; continue; }
        if (abs((float)$o['adet'] - round((float)$o['adet'])) > 0.00001 || abs((float)$o['darali'] - round((float)$o['darali'])) > 0.00001) {
            $h[] = "$ad: adet ya da daralı tam sayı değil (SEBO yükleme satırı tam kg ister)."; continue;
        }
        if ($o['palet_ref'] === null || $o['plt_dara'] === null || $o['stok_ref'] === null || $o['ambalaj_ref'] === null || $o['amb_min'] === null) { $h[] = "$ad: palet/ürün/ambalaj bilgisi eksik."; continue; }
        $detay[] = [
            'paletfisi_ref' => $r, 'stok_ref' => (int)$o['stok_ref'], 'ambalaj_ref' => (int)$o['ambalaj_ref'], 'palet_ref' => (int)$o['palet_ref'],
            'adet' => (int)round((float)$o['adet']), 'darali' => (int)round((float)$o['darali']),
            'plt_dara' => number_format((float)$o['plt_dara'], 4, '.', ''), 'amb_dara' => number_format((float)$o['amb_min'], 4, '.', ''),
        ];
    }
    return $detay;
}

/**
 * v762: Yükleme Planları'nda açılmış yüklemenin kendi (palet fişsiz) paletleri → SEBO'nun PALETFISI_REF = 0 satırları. Elle açılmış taslakta boş.
 * Kasa / palet darası SEBO kartından, satır darası bizdeki paletten (SEBO'da fişsiz satırın darası serbesttir). @param list<string> $h @return list<array<string,mixed>>
 */
function sebo_yukleme_fissiz_detay(PDO $pdo, int $gonderimId, array &$h): array
{
    try {
        $st = $pdo->prepare('SELECT p.* FROM loading_pallets p JOIN sebo_yukleme_yeni y ON y.loading_record_id = p.loading_record_id WHERE y.gonderim_id = ? ORDER BY p.sira_no, p.id');
        $st->execute([$gonderimId]);
    } catch (PDOException) {
        return [];   // tablo kurulu değil: kendiliğinden gönderim de yok
    }
    $paletler = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$paletler) return [];
    $sec = [];
    foreach (['stok', 'ambalaj', 'palet'] as $tur) $sec[$tur] = array_filter(sebo_gonderim_secenekler($pdo, $tur), static fn(array $k): bool => $k['sebo_ref'] !== null && !$k['pasif']);
    $o = [];
    foreach ($paletler as $p) {
        $ad = 'Palet ' . ((string)$p['palet_no'] !== '' ? $p['palet_no'] : $p['id']);
        $stok = array_values(array_filter($sec['stok'], static fn(array $k): bool => $k['ad'] === (string)$p['urun_cinsi']));   // önce birebir ad
        if (!$stok) $stok = array_values(array_filter($sec['stok'], static fn(array $k): bool => sebo_fold($k['ad']) === sebo_fold((string)$p['urun_cinsi'])));
        $amb = $sec['ambalaj'][(int)($p['kasa_stok_id'] ?? 0)] ?? null;
        $plt = $sec['palet'][(int)($p['palet_stok_id'] ?? 0)] ?? null;
        $n = count($h);
        if (count($stok) !== 1) $h[] = "$ad: ürünün SEBO karşılığı " . ($stok ? 'birden çok' : 'yok') . " ({$p['urun_cinsi']}).";
        if ($amb === null && (int)($p['kasa_stok_id'] ?? 0) > 0) $h[] = "$ad: kasa cinsinin SEBO karşılığı yok.";
        if ($plt === null && (int)($p['palet_stok_id'] ?? 0) > 0) $h[] = "$ad: palet tipinin SEBO karşılığı yok.";
        if (abs((float)$p['brut_kg'] - round((float)$p['brut_kg'])) > 0.00001) $h[] = "$ad: brüt kg tam sayı olmalı (SEBO yükleme satırı tam kg ister).";
        if (count($h) > $n) continue;
        $o[] = ['fissiz' => 1, 'stok_ref' => $stok[0]['sebo_ref'], 'ambalaj_ref' => $amb['sebo_ref'] ?? 0, 'palet_ref' => $plt['sebo_ref'] ?? 0, 'adet' => (int)$p['kasa_adeti'],
            'darali' => (int)round((float)$p['brut_kg']), 'dara' => (int)round((float)$p['dara_kg']), 'plt_dara' => number_format((float)($plt['agirlik'] ?? 0), 4, '.', ''),
            'amb_dara' => number_format((float)($amb['agirlik'] ?? 0), 4, '.', ''), 'aciklama' => ''];
    }
    return $o;
}

/**
 * Taslağı SEBO yüküne çevirir; eksik/yanlış her şeyi listeler (varsayım YOK).
 * @param array{kayit:array<string,mixed>,paletler:list<int>} $t @return array{hatalar:list<string>,yuk:?array<string,mixed>}
 */
function sebo_yukleme_gonderim_hazirla(PDO $pdo, array $t, int $uid, array $ayar): array
{
    $h = [];
    $k = $t['kayit'];
    $sec = [];
    foreach (['cari', 'depo', 'sube'] as $tur) $sec[$tur] = sebo_gonderim_secenekler($pdo, $tur);
    $ref = static function (string $tur, mixed $yerelId, string $etiket, bool $zorunlu = true) use ($sec, &$h): ?int {
        if ($yerelId === null || $yerelId === '' || (int)$yerelId <= 0) { if ($zorunlu) $h[] = "$etiket seçilmemiş."; return null; }
        $kart = $sec[$tur][(int)$yerelId] ?? null;
        if ($kart === null) { $h[] = "$etiket için birincil SEBO eşlemesi yok (SEBO Eşleme ekranından eşleyin)."; return null; }
        if ($kart['sebo_ref'] === null) { $h[] = "$etiket: SEBO kartının REF'i bilinmiyor."; return null; }
        return $kart['sebo_ref'];
    };
    $kullanici = sebo_gonderim_kullanici($pdo, $uid);
    if ($kullanici === null) $h[] = 'Kullanıcınızın SEBO karşılığı yok (SEBO Eşleme › Kullanıcı sekmesinde birincil olarak eşleyin).';
    elseif (mb_strlen($kullanici) > SEBO_YAZMA_SINIR['user_name']) $h[] = 'SEBO kullanıcı adı 10 karakterden uzun.';
    if ((string)$k['parti_no'] === '') $h[] = 'Parti no boş.';
    if ((string)$k['plaka'] === '') $h[] = 'Plaka boş.';
    $baslik = [
        'tarih' => (string)$k['tarih'], 'parti_no' => (string)$k['parti_no'],
        'cari_ref' => $ref('cari', $k['cari_id'], 'Müşteri'),
        'nakliyatci_ref' => $ref('cari', $k['nakliyatci_id'], 'Nakliyatçı', false) ?? 0,
        'plaka' => (string)$k['plaka'], 'dorse' => (string)$k['dorse'], 'sofor' => (string)$k['sofor'],
        'aciklama' => (string)$k['aciklama'], 'aciklama2' => (string)$k['aciklama2'],
        'depo_ref' => $ref('depo', $k['depo_id'], 'Depo'), 'sube_ref' => $ref('sube', $k['sube_id'], 'Şube'),
        'user_name' => (string)$kullanici, 'user_act' => (string)$ayar['user_act'],
    ];
    $refler = $t['paletler'];
    $fissiz = sebo_yukleme_fissiz_detay($pdo, (int)$k['id'], $h);
    if (!$refler && !$fissiz) $h[] = 'En az bir palet fişi seçin.';
    if (!sebo_palet_hazir($pdo)) $h[] = 'SEBO palet fişi aynası kurulmamış.';
    $detay = [...sebo_yukleme_detay_hazirla($pdo, $refler, (int)$k['id'], $h), ...$fissiz];
    if ($h) return ['hatalar' => array_values(array_unique($h)), 'yuk' => null];
    try {
        $yuk = sebo_yukleme_yuk_dogrula(['baslik' => $baslik, 'detay' => $detay, 'belge_kapsam' => (string)$ayar['belge_kapsam']]);   // ajanla AYNI kural
    } catch (InvalidArgumentException $e) {
        return ['hatalar' => [$e->getMessage()], 'yuk' => null];
    }
    return ['hatalar' => [], 'yuk' => $yuk];
}

/** Yetkili kullanıcı: "SEBO'ya gönder" → denetim + dondurulmuş yük + kuyruk işi. @return int iş id */
function sebo_yukleme_gonderim_gonder(PDO $pdo, int $id, int $uid): int
{
    $ayar = sebo_gonderim_ayar($pdo);
    if ($ayar['yukleme_acik'] !== '1' || $ayar['hedef_db'] === '') throw new InvalidArgumentException('Araç yükleme gönderimi kapalı (yönetici: SEBO Gönderim › Ayarlar).');
    $t = sebo_yukleme_gonderim_getir($pdo, $id);
    if ($t === null) throw new InvalidArgumentException('Yükleme taslağı bulunamadı.');
    $durum = (string)$t['kayit']['durum'];
    if (!sebo_gonderim_duzenlenebilir($t['kayit'])) throw new InvalidArgumentException('Bu yükleme şu durumda gönderilemez: ' . sebo_gonderim_durum_etiket($durum) . '.');
    $hz = sebo_yukleme_gonderim_hazirla($pdo, $t, $uid, $ayar);
    if ($hz['hatalar']) throw new InvalidArgumentException("Gönderilemez:\n• " . implode("\n• ", $hz['hatalar']));
    $sinir = (int)$ayar['gunluk_sinir'];
    if ($sinir > 0 && sebo_gonderim_bugun_sayisi($pdo, SEBO_GONDERIM_MODUL_YUKLEME) >= $sinir) {
        throw new InvalidArgumentException("Pilot günlük gönderim sınırı doldu ($sinir). Yarın tekrar deneyin ya da yönetici sınırı değiştirsin.");
    }
    $no = (int)$t['kayit']['gonderim_no'] + 1;
    $idem = sebo_idempotency_anahtari(SEBO_GONDERIM_MODUL_YUKLEME, $id, $hz['yuk'] + ['gonderim_no' => $no]);
    $simdi = date('Y-m-d H:i:s');
    $icte = $pdo->inTransaction();   // çağıranın transaction'ı varsa onu kullanır (sebo_yukleme_yeni.php)
    if (!$icte) $pdo->beginTransaction();
    try {
        // Yükleme gönderimlerini SIRAYA sok: ortak ayar satırına yazma kilidi (InnoDB satır kilidi; SQLite zaten tek yazar).
        // Aynı anda gönderilen iki taslaktan ikincisi birincinin commit'ini bekler, sonra aşağıdaki denetim onun paletlerini GÖRÜR.
        $pdo->prepare('UPDATE sebo_gonderim_ayar SET deger = deger WHERE anahtar = ?')->execute(['yukleme_acik']);
        // Aynı palet fişi bu arada başka bir gönderime alındıysa (yarış) dur.
        if (sebo_yukleme_yerelde_kullanilan($pdo, $t['paletler'], $id)) throw new InvalidArgumentException('Seçilen palet fişlerinden biri bu arada başka bir yükleme gönderimine alındı.');
        sebo_gonderim_eski_is_iptal($pdo, $t['kayit']);
        $pdo->prepare('INSERT INTO sebo_sync_jobs (yon, modul, yerel_id, idempotency, durum, deneme, isteyen_user_id, olusturma, guncelleme) VALUES (?, ?, ?, ?, ?, 0, ?, ?, ?)')
            ->execute([SeboYon::GONDERIM, SEBO_GONDERIM_MODUL_YUKLEME, $id, $idem, SeboIsDurumu::KUYRUKTA, $uid ?: null, $simdi, $simdi]);
        $isId = (int)$pdo->lastInsertId();
        $ok = sebo_gonderim_durum_yaz($pdo, $id, [$durum, SeboKayitDurumu::GONDERIM_BEKLIYOR], [
            'gonderim_no' => $no, 'son_is_id' => $isId, 'gonderim_yuku' => json_encode($hz['yuk'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'gonderen_id' => $uid ?: null, 'gonderim_zamani' => $simdi, 'son_mesaj' => null, 'sebo_belge_no' => null,
        ], SEBO_GONDERIM_MODUL_YUKLEME);
        if (!$ok) throw new InvalidArgumentException('Taslak bu arada değişti; sayfayı yenileyin.');
        if (!$icte) $pdo->commit();
    } catch (Throwable $e) {
        if (!$icte && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    if (function_exists('audit_log_event')) audit_log_event('sebo_gonder', SEBO_YUKLEME_GONDERIM_AUDIT, $id, ['durum' => $durum],
        ['durum' => SeboKayitDurumu::GONDERIM_BEKLIYOR, 'is_id' => $isId, 'idempotency' => $idem, 'hedef_db' => $ayar['hedef_db'], 'palet_say' => count($t['paletler'])]);
    return $isId;
}

/** Liste (en yeniden; palet sayısı + safi toplamı gönderilmiş yükten, taslakta aynadan hesaplanmaz). @return list<array<string,mixed>> */
function sebo_yukleme_gonderim_liste(PDO $pdo, string $durum = ''): array
{
    $w = ''; $p = [];
    if ($durum !== '' && isset(SeboKayitDurumu::GECISLER[$durum])) { $w = ' WHERE g.durum = ?'; $p[] = $durum; }
    $st = $pdo->prepare('SELECT g.*, (SELECT COUNT(*) FROM sebo_yukleme_gonderim_paletleri p WHERE p.gonderim_id = g.id) AS palet_say'
        . ' FROM sebo_yukleme_gonderimleri g' . $w . ' ORDER BY g.id DESC LIMIT ' . SEBO_GONDERIM_LISTE_AZAMI);
    $st->execute($p);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
