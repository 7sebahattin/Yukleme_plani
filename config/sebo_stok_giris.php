<?php
// =========================================================
// config/sebo_stok_giris.php — Stok Giriş Fişleri ↔ SEBO stok giriş fişi, iki yönlü (v712, modül 'stok_giris'; include-only)
//
// SEBO → biz: ayna (sebo_stok_giris_fisleri) her değiştiğinde ve köprü nabzında sebo_sg_tetik çalışır. Yeni fiş stok_fis_kaydet ile açılır
//   (cari alacak dekontu dahil), SEBO'da düzeltilen fişin eski sürümü iptal edilip yenisi yazılır (defter INSERT-only), iptal / silinen iptal olur.
//   Kart eşlemesi eksik ya da bizde karşılığı olmayan alan varsa fiş AÇILMAZ; nedeni ekranda "Bekleyen SEBO fişleri"nde görünür, eşlenince kendiliğinden gelir.
// Biz → SEBO: Stok Giriş Fişleri'nde kaydedilen fiş (sebo_sg_sonra) ve iptal (sebo_sg_iptal) kuyruğa girer → ajan 1.20.0 SeboStokGirisYazici.
//   SEBO'daki fişin iptali bizde ancak SEBO onaylayınca işlenir; yani iki taraf ayrı düşmez.
// Kilitler: yönetici anahtarı `stok_giris_oto` + `duzeltme_acik` + hedef veritabanı adı + başlangıç tarihi · içerik izni ui.sebo.stok_giris (VARSAYILAN KAPALI).
// SEBO'da cari hareketi tetikleyici yazar (CARIHAREKET'e doğrudan yazılmaz). Test: php scripts/sebo_stok_giris_e2e_smoke.php
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

require_once __DIR__ . '/stok_giris_sebo_sema.php';
require_once __DIR__ . '/sebo_duzeltme_core.php';
require_once __DIR__ . '/sebo_oto_esleme.php';
require_once __DIR__ . '/sebo_palet_esleme.php';

const SEBO_SG_MODUL = 'stok_giris';
const SEBO_SG_ASGARI_AJAN = '1.20.0';
const SEBO_SG_TUR_AZAMI = 40;      // bir köprü isteğinde en çok bu kadar fiş işlenir; kalanı sonraki istekte
const SEBO_SG_TUR_SN = 8;
const SEBO_SG_BEKLEME_SN = 30;     // eşlemesi eksik fiş bu aralıkla yeniden denenir
const SEBO_SG_BIRIM = ['adet' => 1, 'kg' => 2, 'm' => 3];   // SEBO BIRIMLER.REF

/** Bu kullanıcı stok giriş fişini SEBO'ya yazdırabilir mi? (VARSAYILAN KAPALI) */
function sebo_sg_can(): bool
{
    return function_exists('icerik_can') && icerik_can('sebo.stok_giris');
}

/** Gerekli tabloların hepsi kurulu mu? */
function sebo_sg_hazir(PDO $pdo): bool
{
    return function_exists('stok_hazir') && stok_hazir($pdo) && stok_indirim_hazir($pdo) && stok_giris_sebo_bag_hazir($pdo) && sebo_stok_giris_hazir($pdo) && sebo_duzeltme_hazir($pdo);
}

/** Eşitleme açık mı → başlangıç tarihi (Y-m-d); kapalıysa null. */
function sebo_sg_acik(PDO $pdo): ?string
{
    if (!sebo_sg_hazir($pdo)) return null;
    $a = sebo_gonderim_ayar($pdo);
    return $a['stok_giris_oto'] === '1' && $a['duzeltme_acik'] === '1' && $a['hedef_db'] !== '' && $a['stok_giris_bas'] !== '' ? $a['stok_giris_bas'] : null;
}

// ---------------------------------------------------------------------------
// SEBO → biz
// ---------------------------------------------------------------------------

/** İçerik özeti: SEBO'da içerik değişmeden yeniden kaydedilen fiş yeni sürüm açmasın. Ayna satırı ve gönderdiğimiz yük AYNI alanlardan hesaplanır. */
function sebo_sg_icerik(array $b, array $satirlar): string
{
    $n = static fn(mixed $v, int $o): string => number_format((float)($v ?? 0), $o, '.', '');
    $h = [substr((string)$b['tarih'], 0, 10), (int)$b['cari_ref'], (int)$b['sube_ref'], trim((string)$b['irsaliye_no']), trim((string)$b['aciklama']), $n($b['fatura_toplami'], 2)];
    foreach ($satirlar as $s) {
        $h[] = [(int)$s['stok_ref'], $n($s['miktar'], 2), $n($s['fiyat'], 4), $n($s['indirim_orani1'], 2), (int)$s['kdv_orani'], $n($s['net_tutar'], 2), trim((string)$s['parti_no']), trim((string)$s['aciklama'])];
    }
    return sha1((string)json_encode($h, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
}

/** Aynadaki fişin satırları, satır no sırasıyla. @return list<array<string,mixed>> */
function sebo_sg_ayna_satirlar(PDO $pdo, int $ref): array
{
    $st = $pdo->prepare('SELECT * FROM sebo_stok_giris_detaylari WHERE belge_ref = ? ORDER BY satir_no, sebo_ref');
    $st->execute([$ref]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** @return array<string,mixed>|null SEBO fiş başlığı (ayna) */
function sebo_sg_ayna(PDO $pdo, int $ref): ?array
{
    $st = $pdo->prepare('SELECT * FROM sebo_stok_giris_fisleri WHERE sebo_ref = ?');
    $st->execute([$ref]);
    return $st->fetchAll(PDO::FETCH_ASSOC)[0] ?? null;
}

/** @param array<string,mixed> $alan */
function sebo_sg_bag_yaz(PDO $pdo, int $id, array $alan): void
{
    $alan['updated_at'] = date('Y-m-d H:i:s');
    $pdo->prepare('UPDATE sebo_stok_giris_bag SET ' . implode(' = ?, ', array_keys($alan)) . ' = ? WHERE id = ?')->execute([...array_values($alan), $id]);
}

/** Bizdeki fişin bağı. @return array<string,mixed>|null */
function sebo_sg_bag(PDO $pdo, int $fisId): ?array
{
    $st = $pdo->prepare('SELECT * FROM sebo_stok_giris_bag WHERE fis_id = ? ORDER BY id DESC LIMIT 1');
    $st->execute([$fisId]);
    return $st->fetchAll(PDO::FETCH_ASSOC)[0] ?? null;
}

/**
 * SEBO fişini stok_fis_kaydet girdisine çevirir.
 * @return array{0:array<string,mixed>,1:array<string,mixed>} [girdi, iç seçenekler] @throws InvalidArgumentException fişin neden açılamadığı
 */
function sebo_sg_cevir(PDO $pdo, array $b, array $satirlar): array
{
    if (!$satirlar) throw new InvalidArgumentException('Fişin satırı yok.');
    if ((int)$b['iade'] === 1) throw new InvalidArgumentException('İade fişi; bizdeki stok giriş fişinde karşılığı yok.');
    foreach (['rusum_toplami' => 'Rüsum', 'kdv_tev_toplami' => 'KDV tevkifatı', 'ilk_tahsilat' => 'Fiş üzerinden ödeme'] as $k => $ad) {
        if (abs((float)($b[$k] ?? 0)) >= 0.005) throw new InvalidArgumentException("$ad var; bizdeki stok giriş fişinde karşılığı yok.");
    }
    $stokRef = [];
    foreach ($satirlar as $s) $stokRef[(string)(int)$s['stok_ref']] = true;
    $k = sebo_pe_kartlar($pdo, ['cari' => [(string)(int)$b['cari_ref'] => true], 'sube' => [(string)(int)$b['sube_ref'] => true], 'stok' => $stokRef]);
    $bul = static function (string $tur, int $ref, string $ad) use ($k): array {
        $r = $k[$tur][(string)$ref] ?? null;
        if (($r['id'] ?? null) === null) throw new InvalidArgumentException("$ad eşlenmemiş: " . (trim((string)($r['sebo_ad'] ?? '')) !== '' ? trim((string)$r['sebo_ad']) : 'SEBO kartı ' . $ref) . '.');
        return $r;
    };
    $cari = $bul('cari', (int)$b['cari_ref'], 'Cari');
    $sube = $bul('sube', (int)$b['sube_ref'], 'Şube');
    $neden = (int)$pdo->query("SELECT id FROM stok_tanimlar WHERE tur = 'giris_neden' AND kod = 'alis' AND aktif = 1")->fetchColumn();
    if ($neden <= 0) throw new InvalidArgumentException('Stok Tanımları\'nda "Alış" giriş nedeni pasif.');
    $birimler = $pdo->query('SELECT id, ana_birim FROM stok_kartlar')->fetchAll(PDO::FETCH_KEY_PAIR);
    $sayi = static fn(mixed $v, int $o): string => str_replace('.', ',', number_format((float)($v ?? 0), $o, '.', ''));
    $sade = static fn(string $v): string => rtrim(rtrim($v, '0'), ',');
    $kurus = static fn(float $v): int => (int)round(round($v, 4) * 100);
    $g = []; $tutar = []; $toplam = 0; $buyuk = 0;
    foreach (array_values($satirlar) as $i => $s) {
        $no = $i + 1;
        $kart = $bul('stok', (int)$s['stok_ref'], 'Stok kartı');
        $birim = (string)($birimler[$kart['id']] ?? '');
        if ((SEBO_SG_BIRIM[$birim] ?? 0) !== (int)$s['birim_ref']) throw new InvalidArgumentException("Satır $no: SEBO birimi (" . (trim((string)$s['birim_kodu']) ?: '—') . ") bizdeki kartın birimiyle ($birim) aynı değil: " . $kart['ad'] . '.');
        if (abs((float)$s['indirim_tutari2']) >= 0.005 || abs((float)$s['indirim_tutari3']) >= 0.005) throw new InvalidArgumentException("Satır $no: ikinci indirim var; bizde tek indirim tutulur.");
        $fiyatli = (float)$s['fiyat'] > 0;
        $kdv = $kurus((float)$s['kdv_tutari']);
        $t = $kurus((float)$s['net_tutar'] - (float)$s['kdv_tutari']);
        if (!$fiyatli && ($t !== 0 || $kdv !== 0)) throw new InvalidArgumentException("Satır $no: fiyatı 0 ama tutarı var.");
        $g[] = ['kart_id' => (string)$kart['id'], 'miktar' => $sade($sayi($s['miktar'], 2)), 'birim_fiyat' => $fiyatli ? $sayi($s['fiyat'], 4) : '',
            'indirim_orani' => $fiyatli ? $sade($sayi($s['indirim_orani1'], 2)) : '', 'kdv_orani' => $fiyatli ? (string)(int)$s['kdv_orani'] : '', 'lot' => (string)$s['parti_no'], 'satir_aciklama' => (string)$s['aciklama']];
        if ($fiyatli) { $tutar[$i] = [$t, $kdv]; $toplam += $t + $kdv; if ($t > ($tutar[$buyuk][0] ?? -1)) $buyuk = $i; }
    }
    // SEBO 4 ondalıkla toplar, cariye 2 ondalık yazar: yuvarlama farkı en büyük satıra (varsa KDV'sine) verilir ki fiş ve cari toplamı kuruşu kuruşuna aynı olsun.
    $fark = $kurus((float)$b['fatura_toplami']) - $toplam;
    if (abs($fark) > count($satirlar)) throw new InvalidArgumentException('Fişin genel toplamı satırların toplamını tutmuyor.');
    if ($fark !== 0) $tutar[$buyuk][$tutar[$buyuk][1] + $fark > 0 ? 1 : 0] += $fark;
    return [['tur' => 'giris', 'tarih' => substr((string)$b['tarih'], 0, 10), 'depo' => $sube['ad'], 'neden_id' => $neden, 'cari_id' => (string)$cari['id'], 'para_birimi' => 'TRY',
        'evrak_no' => (string)$b['irsaliye_no'], 'aciklama' => (string)$b['aciklama'], 'satir' => $g], ['depolar' => depo_aktif_adlar($pdo), 'tutar' => $tutar]];
}

/** Bağ satırı (yoksa açılır). @return array<string,mixed> */
function sebo_sg_bag_ac(PDO $pdo, int $ref): array
{
    $st = $pdo->prepare('SELECT * FROM sebo_stok_giris_bag WHERE sebo_ref = ?');
    $st->execute([$ref]);
    if ($r = $st->fetchAll(PDO::FETCH_ASSOC)[0] ?? null) return $r;
    $pdo->prepare("INSERT INTO sebo_stok_giris_bag (sebo_ref, durum, created_at) VALUES (?, 'bekliyor', ?)")->execute([$ref, date('Y-m-d H:i:s')]);
    $st->execute([$ref]);
    return $st->fetchAll(PDO::FETCH_ASSOC)[0];
}

/** Bir SEBO fişini bizdeki fişle eşitler (çağıran kilidi tutar). */
function sebo_sg_esitle(PDO $pdo, array $b): void
{
    $ref = (int)$b['sebo_ref'];
    $bag = sebo_sg_bag_ac($pdo, $ref);
    $damga = ['ayna_hash' => (string)$b['ozet_hash'], 'ayna_silindi' => (int)$b['silindi'], 'belge_no' => $b['belge_no'] !== null ? (int)$b['belge_no'] : null];
    $eski = $bag['fis_id'] !== null ? stok_fis_ham($pdo, (int)$bag['fis_id']) : null;
    $canli = $eski !== null && $eski['durum'] === 'gecerli';
    $kapa = static function (string $neden) use ($pdo, $eski): void {
        $s = stok_fis_iptal($pdo, (int)$eski['id'], $neden, 0, null, true);
        if (empty($s['ok'])) throw new InvalidArgumentException((string)$s['hata']);
    };
    $pdo->beginTransaction();
    try {
        if ((int)$b['silindi'] === 1 || (int)$b['iptal'] === 1) {
            if ($canli) $kapa((int)$b['silindi'] === 1 ? 'SEBO\'da silindi' : 'SEBO\'da iptal edildi');
            sebo_sg_bag_yaz($pdo, (int)$bag['id'], ['durum' => 'iptal', 'neden' => ''] + $damga);
        } else {
            $satirlar = sebo_sg_ayna_satirlar($pdo, $ref);
            $icerik = sebo_sg_icerik($b, $satirlar);
            if (!$canli || $bag['icerik'] !== $icerik) {
                if ($eski !== null && !$canli && $bag['durum'] === 'esit' && $bag['icerik'] === $icerik) {
                    // Bizde iptal edildi (eşitleme kapalıyken), SEBO'da değişmedi: kendiliğinden geri açılmaz.
                } else {
                    [$g, $ic] = sebo_sg_cevir($pdo, $b, $satirlar);
                    if ($canli) $kapa(STOK_FIS_ESKI_SURUM);
                    $surum = (int)$bag['surum'] + 1;
                    $s = stok_fis_kaydet($pdo, $g + ['istek_anahtari' => "SG$ref-$surum"], sebo_sg_yerel_kullanici($pdo, (string)$b['user_name']), null, $ic);
                    if (empty($s['ok'])) throw new InvalidArgumentException((string)$s['hata']);
                    $damga += ['fis_id' => (int)$s['id'], 'surum' => $surum];
                }
            }
            sebo_sg_bag_yaz($pdo, (int)$bag['id'], ['durum' => 'esit', 'icerik' => $icerik, 'neden' => ''] + $damga);
        }
        $pdo->commit();
    } catch (InvalidArgumentException $e) {
        $pdo->rollBack();
        sebo_sg_bag_yaz($pdo, (int)$bag['id'], ['durum' => 'bekliyor', 'neden' => mb_substr($e->getMessage(), 0, 300)] + $damga);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/** SEBO kullanıcı adının bizdeki karşılığı (yoksa 0). */
function sebo_sg_yerel_kullanici(PDO $pdo, string $ad): int
{
    if (trim($ad) === '') return 0;
    $st = $pdo->prepare("SELECT yerel_id FROM sebo_esleme WHERE tur = 'kullanici' AND sebo_anahtar = ?");
    $st->execute([trim($ad)]);
    return (int)$st->fetchColumn();
}

/** İşlenecek SEBO fişleri: önce yeni / değişenler, sonra en uzun süredir bekleyenler (eşlemesi eksik olanlar kuyruğu tıkamasın). @return list<array<string,mixed>> */
function sebo_sg_sira(PDO $pdo, string $bas): array
{
    $st = $pdo->prepare("SELECT f.* FROM sebo_stok_giris_fisleri f LEFT JOIN sebo_stok_giris_bag b ON b.sebo_ref = f.sebo_ref
        WHERE (b.id IS NULL AND f.tarih >= ? AND f.iptal = 0 AND f.silindi = 0)
           OR (b.id IS NOT NULL AND f.ozet_hash <> '' AND (b.ayna_hash <> f.ozet_hash OR b.ayna_silindi <> f.silindi))
           OR (b.durum = 'bekliyor' AND f.tarih >= ? AND (b.updated_at IS NULL OR b.updated_at < ?))
        ORDER BY CASE WHEN b.durum = 'bekliyor' THEN 1 ELSE 0 END, b.updated_at, f.tarih, f.sebo_ref LIMIT " . SEBO_SG_TUR_AZAMI);
    $st->execute([$bas, $bas, date('Y-m-d H:i:s', time() - SEBO_SG_BEKLEME_SN)]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** Bekleyen SEBO fişlerini işler (ayna yazımı ve nabızdan çağrılır); hiçbir zaman hata fırlatmaz. @return int işlenen fiş */
function sebo_sg_tetik(PDO $pdo): int
{
    $n = 0; $kilit = false;
    $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    try {
        if ($pdo->inTransaction() || sebo_gonderim_ayar($pdo)['stok_giris_oto'] !== '1') return 0;
        sebo_oto_cekirdekleri_yukle();   // köprü ucu cari / stok çekirdeğini kendisi yüklemez
        if (($bas = sebo_sg_acik($pdo)) === null) return 0;
        $isler = sebo_sg_sira($pdo, $bas);
        if (!$isler || !stok_depo_gecis_acik($pdo)) return 0;
        if ($mysql) {
            $kilit = (int)$pdo->query("SELECT GET_LOCK('asya_sebo_stok_giris', 0)")->fetchColumn() === 1;
            if (!$kilit) return 0;
            $isler = sebo_sg_sira($pdo, $bas);   // kilidi beklerken başka istek işlemiş olabilir
        }
        $son = microtime(true) + SEBO_SG_TUR_SN;
        foreach ($isler as $b) {
            if (microtime(true) > $son) break;
            try { sebo_sg_esitle($pdo, $b); $n++; } catch (Throwable $e) { error_log('[sebo_sg] fiş ' . (int)$b['sebo_ref'] . ': ' . $e->getMessage()); }
        }
    } catch (Throwable $e) {
        error_log('[sebo_sg_tetik] ' . $e->getMessage());
    } finally {
        if ($kilit) try { $pdo->query("SELECT RELEASE_LOCK('asya_sebo_stok_giris')")->fetchColumn(); } catch (Throwable $e) { /* bağlantı kapanınca düşer */ }
    }
    return $n;
}

// ---------------------------------------------------------------------------
// Biz → SEBO
// ---------------------------------------------------------------------------

/** Yazma işini kuyruğa koyar. @return int sebo_duzeltmeler.id */
function sebo_sg_kuyruk(PDO $pdo, int $hedef, array $yuk, int $uid): int
{
    $yuk = sebo_duzeltme_yuk_dogrula(SEBO_SG_MODUL, $yuk);
    $simdi = date('Y-m-d H:i:s');
    return stok_tx($pdo, static function () use ($pdo, $hedef, $yuk, $uid, $simdi): int {
        $pdo->prepare('UPDATE sebo_gonderim_ayar SET deger = deger WHERE anahtar = ?')->execute(['stok_giris_oto']);   // aynı anda iki istek sıraya girsin
        if (sebo_duzeltme_acik_satirlar($pdo, SEBO_SG_MODUL, [$hedef])) throw new InvalidArgumentException('Bu fişin önceki işlemi SEBO\'ya yazılmayı bekliyor.');
        $pdo->prepare('INSERT INTO sebo_duzeltmeler (modul, hedef_ref, durum, gonderim_no, gonderim_yuku, gonderen_id, gonderim_zamani, created_at) VALUES (?, ?, ?, 1, ?, ?, ?, ?)')
            ->execute([SEBO_SG_MODUL, $hedef, SeboKayitDurumu::GONDERIM_BEKLIYOR, json_encode($yuk, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $uid ?: null, $simdi, $simdi]);
        $id = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO sebo_sync_jobs (yon, modul, yerel_id, idempotency, durum, deneme, isteyen_user_id, olusturma, guncelleme) VALUES (?, ?, ?, ?, ?, 0, ?, ?, ?)')
            ->execute([SeboYon::GONDERIM, SEBO_SG_MODUL, $id, sebo_idempotency_anahtari(SEBO_SG_MODUL, $id, $yuk), SeboIsDurumu::KUYRUKTA, $uid ?: null, $simdi, $simdi]);
        $pdo->prepare('UPDATE sebo_duzeltmeler SET son_is_id = ? WHERE id = ?')->execute([(int)$pdo->lastInsertId(), $id]);
        audit_log_event('sebo_duzelt', 'sebo_duzeltme', $id, null, ['tur' => SEBO_SG_MODUL, 'islem' => $yuk['islem'], 'hedef' => $hedef]);
        return $id;
    });
}

/** Ortak engeller. @return string SEBO kullanıcı adı @throws InvalidArgumentException */
function sebo_sg_yazan(PDO $pdo, int $uid): string
{
    if (!sebo_sg_can()) throw new InvalidArgumentException('SEBO\'ya stok giriş fişi yazma izniniz yok.');
    $kul = sebo_gonderim_kullanici($pdo, $uid);
    if ($kul === null) throw new InvalidArgumentException('kullanıcınızın SEBO karşılığı yok (SEBO Eşleme › Kullanıcı sekmesinde eşleyin).');
    return $kul;
}

/** Bizdeki fişten SEBO yükü. @throws InvalidArgumentException fişin neden yazılamadığı */
function sebo_sg_yuk(PDO $pdo, array $f, string $kul): array
{
    if ($f['cari_id'] === null) throw new InvalidArgumentException('cari seçilmemiş; SEBO stok giriş fişi cari ister.');
    if ($f['para_birimi'] !== 'TRY') throw new InvalidArgumentException('SEBO stok giriş fişi yalnız TL tutar.');
    $sec = static function (string $tur, int $id, string $ad) use ($pdo): int {
        static $on = [];
        $r = ($on[spl_object_id($pdo) . $tur] ??= sebo_gonderim_secenekler($pdo, $tur))[$id] ?? null;
        if ($r === null || $r['sebo_ref'] === null) throw new InvalidArgumentException("$ad SEBO'da eşlenmemiş (SEBO Eşleme).");
        return (int)$r['sebo_ref'];
    };
    $cari = $sec('cari', (int)$f['cari_id'], 'cari (' . ($f['cari']['unvan'] ?? '') . ')');
    $st = $pdo->prepare('SELECT id, ad FROM depolar WHERE aktif = 1');
    $st->execute();
    $depoId = 0;
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $d) if (depo_fold((string)$d['ad']) === depo_fold((string)$f['depo'])) $depoId = (int)$d['id'];
    $sube = $sec('sube', $depoId, 'depo (' . $f['depo'] . ')');
    $st = $pdo->prepare('SELECT depo_ref FROM sebo_stok_giris_fisleri WHERE depo_ref > 0 ORDER BY CASE WHEN sube_ref = ? THEN 0 ELSE 1 END, sebo_ref DESC LIMIT 1');
    $st->execute([$sube]);
    $depoRef = (int)$st->fetchColumn();
    if ($depoRef <= 0) throw new InvalidArgumentException('SEBO deposu bilinmiyor; SEBO\'da en az bir stok giriş fişi olmalı.');
    $p = static fn(int $kurus): string => number_format($kurus / 100, 4, '.', '');
    $kes = static fn(mixed $v, int $n): string => trim(mb_substr(trim((string)preg_replace('/\s+/u', ' ', (string)$v)), 0, $n));
    $o = []; $T = ['brut' => 0, 'ara' => 0, 'kdv' => 0];
    foreach ($f['satirlar'] as $i => $s) {
        $birim = SEBO_SG_BIRIM[(string)$s['ana_birim']] ?? null;
        if ($birim === null) throw new InvalidArgumentException('satır ' . ($i + 1) . ': "' . $s['ana_birim'] . '" birimi SEBO\'da yok (kg, adet ya da m olmalı).');
        if ($s['milli'] % 10 !== 0) throw new InvalidArgumentException('satır ' . ($i + 1) . ': SEBO miktarı en çok 2 ondalık tutar.');
        $f4 = (int)round((float)($s['birim_fiyat'] ?? 0) * 10000);
        $net = cari_kurus($s['tutar'] ?? 0); $kdv = cari_kurus($s['kdv_tutar'] ?? 0);
        $brut = max($net, stok_satir_tutar($s['milli'], $f4));
        $T['brut'] += $brut; $T['ara'] += $net; $T['kdv'] += $kdv;
        $o[] = ['satir_no' => $i + 1, 'stok_ref' => $sec('stok', (int)$s['kart_id'], 'stok kartı (' . $s['ad'] . ')'), 'birim_ref' => $birim, 'miktar' => number_format($s['milli'] / 1000, 2, '.', ''),
            'fiyat' => number_format($f4 / 10000, 4, '.', ''), 'indirim_orani1' => number_format((float)($s['indirim_orani'] ?? 0), 2, '.', ''), 'indirim_tutari1' => $p($brut - $net),
            'kdv_orani' => (int)($s['kdv_orani'] ?? 0), 'kdv_tutari' => $p($kdv), 'burut_tutar' => $p($brut), 'net_tutar' => $p($net + $kdv),
            'parti_no' => $kes($s['lot'] ?? '', 15), 'aciklama' => $kes($s['aciklama'] ?? '', 60)];
    }
    $a = sebo_gonderim_ayar($pdo);
    return ['islem' => 'ekle', 'hedef_ref' => -(int)$f['id'], 'user_name' => $kul, 'user_act' => $a['user_act'], 'belge_kapsam' => $a['belge_kapsam'],
        'fis' => ['tarih' => substr((string)$f['tarih'], 0, 10), 'cari_ref' => $cari, 'depo_ref' => $depoRef, 'sube_ref' => $sube, 'irsaliye_no' => $kes($f['evrak_no'] ?? '', 50), 'aciklama' => $kes($f['aciklama'] ?? '', 100),
            'burut_toplam' => $p($T['brut']), 'indirim_toplami' => $p($T['brut'] - $T['ara']), 'ara_toplam' => $p($T['ara']), 'kdv_toplami' => $p($T['kdv']), 'fatura_toplami' => $p($T['ara'] + $T['kdv'])],
        'satirlar' => $o];
}

/** Fiş SEBO'ya yazılmayı bekliyor / yazılıyor mu? (yeni fiş işi −fiş id, iptal işi SEBO REF ile durur) @return array<string,mixed>|null */
function sebo_sg_acik_is(PDO $pdo, int $fisId, ?int $ref): ?array
{
    return sebo_duzeltme_acik_satirlar($pdo, SEBO_SG_MODUL, $ref ? [-$fisId, $ref] : [-$fisId])[0] ?? null;
}

/** Bizdeki giriş fişini SEBO'ya yazmak üzere kuyruğa koyar. @throws InvalidArgumentException kullanıcıya gösterilecek neden */
function sebo_sg_gonder(PDO $pdo, int $fisId, int $uid): void
{
    $bas = sebo_sg_acik($pdo);
    $f = stok_fis_oku($pdo, $fisId);
    if ($bas === null || $f === null || $f['tur'] !== 'giris') throw new InvalidArgumentException('eşitleme kapalı.');
    if ($f['durum'] !== 'gecerli') throw new InvalidArgumentException('fiş iptal edilmiş.');
    if ((string)$f['tarih'] < $bas) throw new InvalidArgumentException('tarihi eşitleme başlangıcından (' . date('d.m.Y', (int)strtotime($bas)) . ') önce.');
    $bag = sebo_sg_bag($pdo, $fisId);
    if ($bag !== null && $bag['durum'] !== 'gidiyor') throw new InvalidArgumentException('fiş zaten SEBO\'da.');
    $yuk = sebo_sg_yuk($pdo, $f, sebo_sg_yazan($pdo, $uid));
    $pdo->beginTransaction();
    try {
        sebo_sg_kuyruk($pdo, -$fisId, $yuk, $uid);
        $icerik = sebo_sg_icerik($yuk['fis'], $yuk['satirlar']);
        if ($bag === null) {
            $pdo->prepare("INSERT INTO sebo_stok_giris_bag (fis_id, durum, icerik, created_at, updated_at) VALUES (?, 'gidiyor', ?, ?, ?)")->execute([$fisId, $icerik, date('Y-m-d H:i:s'), date('Y-m-d H:i:s')]);
        } else sebo_sg_bag_yaz($pdo, (int)$bag['id'], ['sebo_ref' => null, 'icerik' => $icerik]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/** stok_kaydet.php fis_kaydet sonrası: fişi SEBO'ya yollar; gidemiyorsa nedenini yanıttaki uyarıya ekler. Fiş kaydı her durumda geçerlidir. */
function sebo_sg_sonra(PDO $pdo, array $s, int $uid): array
{
    if (empty($s['ok']) || !empty($s['tekrar'])) return $s;
    try {
        if (sebo_sg_acik($pdo) === null || (stok_fis_ham($pdo, (int)$s['id'])['tur'] ?? '') !== 'giris') return $s;
        sebo_sg_gonder($pdo, (int)$s['id'], $uid);
    } catch (InvalidArgumentException $e) {
        $s['uyari'] = implode(' · ', array_filter([(string)($s['uyari'] ?? ''), 'SEBO\'ya yazılmadı: ' . $e->getMessage()]));
    } catch (Throwable $e) {
        error_log('[sebo_sg_sonra] ' . $e->getMessage());
        $s['uyari'] = implode(' · ', array_filter([(string)($s['uyari'] ?? ''), 'SEBO\'ya yazılamadı; fişi açıp "SEBO\'ya yaz" düğmesini kullanın.']));
    }
    return $s;
}

/**
 * İptal: fiş SEBO'daysa önce SEBO'da iptal edilir, bizdeki fiş SEBO onaylayınca iptal olur (sebo_sg_sonuc).
 * @return array<string,mixed>|null null = SEBO ile ilgisi yok; çağıran stok_fis_iptal ile sürdürür
 */
function sebo_sg_iptal(PDO $pdo, int $fisId, string $neden, int $uid): ?array
{
    if (!sebo_sg_hazir($pdo) || ($bag = sebo_sg_bag($pdo, $fisId)) === null || $bag['durum'] === 'iptal') return null;
    $f = stok_fis_ham($pdo, $fisId);
    if ($f === null || $f['durum'] !== 'gecerli' || !stok_fis_gorunur($f) || mb_strlen(trim($neden)) < 3 || mb_strlen($neden) > 500) return null;   // olağan hata mesajı
    $ref = $bag['sebo_ref'] !== null ? (int)$bag['sebo_ref'] : null;
    $is = sebo_sg_acik_is($pdo, $fisId, $ref);
    if ($is !== null && $is['yuk']['islem'] === 'iptal') return stok_hata('Bu fişin iptali SEBO\'ya yazılmayı bekliyor.');
    if ($is !== null) {   // yeni fiş henüz SEBO'da değil: iş geri çekilebiliyorsa yalnız bizde iptal
        $st = $pdo->prepare('UPDATE sebo_sync_jobs SET durum = ?, guncelleme = ? WHERE id = ? AND durum IN (?, ?)');
        $st->execute([SeboIsDurumu::IPTAL, date('Y-m-d H:i:s'), (int)$is['son_is_id'], SeboIsDurumu::KUYRUKTA, SeboIsDurumu::TEKRAR_DENE]);
        if ($st->rowCount() !== 1) return stok_hata('Fiş şu anda SEBO\'ya yazılıyor; birkaç saniye sonra yeniden deneyin.');
        sebo_gonderim_durum_yaz($pdo, (int)$is['id'], [(string)$is['durum'], SeboKayitDurumu::YEREL_TASLAK], ['son_mesaj' => 'Fiş bizde iptal edildi.'], SEBO_SG_MODUL);
        sebo_sg_bag_yaz($pdo, (int)$bag['id'], ['durum' => 'iptal', 'sebo_ref' => null]);
        return null;
    }
    if ($bag['durum'] === 'gidiyor') {   // yazılamamış fiş
        sebo_sg_bag_yaz($pdo, (int)$bag['id'], ['durum' => 'iptal', 'sebo_ref' => null]);
        return null;
    }
    if (sebo_sg_acik($pdo) === null) return null;   // eşitleme kapalı: yalnız bizde
    $b = $ref !== null ? sebo_sg_ayna($pdo, $ref) : null;
    if ($b === null) return stok_hata('Fiş SEBO\'ya yeni yazıldı; SEBO\'dan okunması bekleniyor. Birkaç saniye sonra yeniden deneyin.');
    if ((int)$b['silindi'] === 1 || (int)$b['iptal'] === 1) return null;
    try {
        sebo_sg_kuyruk($pdo, $ref, ['islem' => 'iptal', 'hedef_ref' => $ref, 'belge_no' => (int)$b['belge_no'], 'user_name' => sebo_sg_yazan($pdo, $uid), 'cari_ref' => (int)$b['cari_ref'],
            'fatura_toplami' => number_format((float)$b['fatura_toplami'], 4, '.', ''), 'satir_say' => count(sebo_sg_ayna_satirlar($pdo, $ref)), 'neden' => tr_buyuk($neden)], $uid);
    } catch (InvalidArgumentException $e) {
        return stok_hata('Fiş iptal edilmedi: ' . $e->getMessage());
    }
    return ['ok' => true, 'hata' => null, 'id' => $fisId, 'fis_no' => (string)$f['fis_no'], 'uyari' => null, 'mesaj' => 'İptal SEBO\'ya yazılıyor; birkaç saniye içinde burada da iptal olur'];
}

/** Ajan REF ayırdı (commit'ten önce): ayna fişi okuyunca ikinci fiş açılmasın. */
function sebo_sg_rezerv(PDO $pdo, int $did, int $ref, int $belgeNo): void
{
    $h = (int)($pdo->query('SELECT hedef_ref FROM sebo_duzeltmeler WHERE id = ' . $did)->fetchColumn() ?: 0);
    if ($h < 0) $pdo->prepare("UPDATE sebo_stok_giris_bag SET sebo_ref = ?, belge_no = ? WHERE fis_id = ? AND durum = 'gidiyor'")->execute([$ref, $belgeNo, -$h]);
}

/** Ajan sonucu işlendikten sonra. Hata fırlatmaz: SEBO'ya yazılmış iş geri alınamaz; ayna aynı sonuca götürür. */
function sebo_sg_sonuc(PDO $pdo, int $did): void
{
    try {
        $r = sebo_gonderim_kayit_satir($pdo, SEBO_SG_MODUL, $did);
        $y = $r !== null ? json_decode((string)$r['gonderim_yuku'], true) : null;
        if (!is_array($y) || !in_array($r['durum'], [SeboKayitDurumu::ESITLENDI, SeboKayitDurumu::INCELEME_GEREKLI], true)) return;
        if ($y['islem'] === 'ekle') {
            $pdo->prepare("UPDATE sebo_stok_giris_bag SET durum = 'esit', updated_at = ? WHERE sebo_ref = ? AND durum = 'gidiyor'")->execute([date('Y-m-d H:i:s'), (int)$r['sebo_ref']]);
            return;
        }
        if ($r['durum'] !== SeboKayitDurumu::ESITLENDI) return;
        sebo_oto_cekirdekleri_yukle();
        $st = $pdo->prepare('SELECT * FROM sebo_stok_giris_bag WHERE sebo_ref = ?');
        $st->execute([(int)$r['hedef_ref']]);
        $bag = $st->fetchAll(PDO::FETCH_ASSOC)[0] ?? null;
        if ($bag === null || $bag['fis_id'] === null) return;
        $s = stok_fis_iptal($pdo, (int)$bag['fis_id'], (string)$y['neden'], (int)$r['gonderen_id'], null, true);
        if (!empty($s['ok']) || ($s['kod'] ?? '') === 'zaten_iptal') sebo_sg_bag_yaz($pdo, (int)$bag['id'], ['durum' => 'iptal', 'neden' => '']);
    } catch (Throwable $e) {
        error_log('[sebo_sg_sonuc] ' . $e->getMessage());
    }
}

// ---------------------------------------------------------------------------
// Ekran (Stok Giriş Fişleri)
// ---------------------------------------------------------------------------

/** Liste rozetleri. @param list<int> $idler @return array<int,array{sinif:string,metin:string}> */
function sebo_sg_rozetler(PDO $pdo, array $idler): array
{
    if (!$idler || !sebo_sg_hazir($pdo)) return [];
    $in = implode(',', array_fill(0, count($idler), '?'));
    $st = $pdo->prepare("SELECT fis_id, sebo_ref, durum, belge_no FROM sebo_stok_giris_bag WHERE fis_id IN ($in)");
    $st->execute(array_values($idler));
    $o = [];
    $r = $st->fetchAll(PDO::FETCH_ASSOC);
    $acik = array_column(sebo_duzeltme_acik_satirlar($pdo, SEBO_SG_MODUL, [...array_map(static fn(int $i): int => -$i, array_values($idler)), ...array_map('intval', array_filter(array_column($r, 'sebo_ref')))]), 'yuk', 'hedef_ref');
    foreach ($r as $b) {
        $fid = (int)$b['fis_id'];
        if (isset($acik[-$fid])) $o[$fid] = ['sinif' => 'st-rozet--yon', 'metin' => 'SEBO\'ya yazılıyor'];
        elseif ($b['sebo_ref'] !== null && isset($acik[(int)$b['sebo_ref']])) $o[$fid] = ['sinif' => 'st-rozet--yon', 'metin' => 'SEBO\'da iptal ediliyor'];
        elseif ($b['durum'] === 'gidiyor') $o[$fid] = ['sinif' => 'st-rozet--uyari', 'metin' => 'SEBO\'ya yazılamadı'];
        elseif ($b['durum'] === 'bekliyor') $o[$fid] = ['sinif' => 'st-rozet--uyari', 'metin' => 'SEBO\'da değişti'];
        elseif ($b['belge_no'] !== null) $o[$fid] = ['sinif' => 'st-rozet--sebo', 'metin' => 'SEBO ' . (int)$b['belge_no']];
    }
    return $o;
}

/** SEBO'da olup bizde açılamayan (ya da güncellenemeyen) fişler. @return list<array<string,mixed>> */
function sebo_sg_bekleyenler(PDO $pdo): array
{
    if (sebo_sg_acik($pdo) === null) return [];
    return $pdo->query("SELECT f.belge_no, f.tarih, f.fatura_toplami, b.neden, b.fis_id, k.ad AS cari FROM sebo_stok_giris_bag b JOIN sebo_stok_giris_fisleri f ON f.sebo_ref = b.sebo_ref
        LEFT JOIN sebo_kartlar k ON k.tur = 'cari' AND k.sebo_ref = f.cari_ref WHERE b.durum = 'bekliyor' ORDER BY f.tarih DESC, f.sebo_ref DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
}

/** Fişin SEBO durumu; null = gösterilecek bir şey yok. @return array{tur:string,metin:string,neden?:string,gonder?:string,tamam?:int,link?:int}|null */
function sebo_sg_durumu(PDO $pdo, array $f): ?array
{
    if ($f['tur'] !== 'giris' || !sebo_sg_hazir($pdo)) return null;
    $id = (int)$f['id'];
    $bag = sebo_sg_bag($pdo, $id);
    $acik = sebo_sg_acik($pdo);
    if ($bag === null) {
        if ($f['durum'] === 'iptal') {   // SEBO'da düzeltilen fişin eski sürümü → güncel fişe bağlantı
            $st = $pdo->prepare('SELECT fis_id FROM sebo_stok_giris_bag WHERE sebo_ref = ? AND fis_id IS NOT NULL');
            $st->execute([preg_match('/^SG(\d+)-/', (string)$f['istek_anahtari'], $m) ? (int)$m[1] : sebo_sg_gonderilen_ref($pdo, $id)]);
            $yeni = (int)$st->fetchColumn();
            return $yeni > 0 ? ['tur' => 'info', 'metin' => 'Bu fiş SEBO\'da düzeltildi; güncel hâli yeni fişte.', 'link' => $yeni] : null;
        }
        if ($acik === null || (string)$f['tarih'] < $acik) return null;
        return ['tur' => 'info', 'metin' => 'Bu fiş SEBO\'da yok.', 'gonder' => 'SEBO\'ya yaz'];
    }
    $ref = $bag['sebo_ref'] !== null ? (int)$bag['sebo_ref'] : null;
    if (($is = sebo_sg_acik_is($pdo, $id, $ref)) !== null) {
        $ne = $is['yuk']['islem'] === 'iptal' ? 'Fişin iptali' : 'Fiş';
        $s = trim((string)$pdo->query('SELECT ajan_surum FROM sebo_kopru WHERE id = 1')->fetchColumn());
        if ($s !== '' && version_compare($s, SEBO_SG_ASGARI_AJAN, '<')) {
            return ['tur' => 'error', 'metin' => "$ne SEBO'ya yazılamıyor: köprü programı eski. Yönetici SEBO Eşleme › Köprü sekmesinden yeni paketi (" . SEBO_SG_ASGARI_AJAN . ') kurunca kendiliğinden yazılır.'];
        }
        return ['tur' => 'info', 'metin' => "$ne SEBO'ya yazılmayı bekliyor. Köprü programı açıksa birkaç saniye sürer."];
    }
    if ($bag['durum'] === 'iptal') return $bag['belge_no'] !== null && $ref !== null ? ['tur' => 'ok', 'metin' => 'SEBO belge no: ' . (int)$bag['belge_no'] . ' (SEBO\'da da iptal)'] : null;
    $st = $pdo->prepare('SELECT * FROM sebo_duzeltmeler WHERE modul = ? AND hedef_ref IN (?, ?) AND durum <> ? ORDER BY id DESC LIMIT 1');
    $st->execute([SEBO_SG_MODUL, -$id, $ref ?? 0, SeboKayitDurumu::YEREL_TASLAK]);
    $r = $st->fetchAll(PDO::FETCH_ASSOC)[0] ?? null;
    $hata = $r !== null && in_array($r['durum'], [SeboKayitDurumu::GONDERIM_HATASI, SeboKayitDurumu::INCELEME_GEREKLI], true);
    $neden = $hata ? trim((string)preg_replace('/^SEBO\'ya yazılamadı \(geri alındı\):\s*/u', '', (string)$r['son_mesaj'])) : '';
    if ($bag['durum'] === 'gidiyor') return ['tur' => 'error', 'metin' => 'Fiş SEBO\'ya yazılamadı; yalnız burada duruyor.', 'neden' => $neden, 'gonder' => 'Yeniden dene'];
    if ($bag['durum'] === 'bekliyor') return ['tur' => 'error', 'metin' => 'Fiş SEBO\'da değişti ama buraya işlenemedi; burada eski hâli duruyor.', 'neden' => (string)$bag['neden']];
    if ($hata && (int)$r['hedef_ref'] > 0) return ['tur' => 'error', 'metin' => 'Fişin iptali SEBO\'ya yazılamadı; fiş iki tarafta da geçerli.', 'neden' => $neden, 'tamam' => (int)$r['id']];
    if ($hata) return ['tur' => 'error', 'metin' => 'Fiş SEBO\'ya yazıldı ama SEBO\'da farklı görünüyor; SEBO\'dan kontrol edin.', 'neden' => $neden, 'tamam' => (int)$r['id']];
    $b = $ref !== null ? sebo_sg_ayna($pdo, $ref) : null;
    $p = ['SEBO belge no: ' . (int)$bag['belge_no']];
    if ($b !== null) {
        if (!empty($b['vade']) && substr((string)$b['vade'], 0, 10) !== substr((string)$b['tarih'], 0, 10)) $p[] = 'Vade: ' . stok_tarih_tr((string)$b['vade']);
        $adet = array_sum(array_map(static fn(array $s): float => (float)$s['adet'], sebo_sg_ayna_satirlar($pdo, $ref)));
        if ($adet > 0) $p[] = 'Adet: ' . number_format($adet, 0, ',', '.');
        if (trim((string)$b['user_name']) !== '') $p[] = 'SEBO kullanıcısı: ' . trim((string)$b['user_name']);
    }
    return ['tur' => 'ok', 'metin' => implode(' · ', $p)];
}

/** Bizden SEBO'ya yazılmış fişin REF'i (yoksa 0). */
function sebo_sg_gonderilen_ref(PDO $pdo, int $fisId): int
{
    $st = $pdo->prepare('SELECT sebo_ref FROM sebo_duzeltmeler WHERE modul = ? AND hedef_ref = ? AND sebo_ref IS NOT NULL ORDER BY id DESC LIMIT 1');
    $st->execute([SEBO_SG_MODUL, -$fisId]);
    return (int)$st->fetchColumn();
}

/** Fiş ayrıntısındaki SEBO satırı + düğmeler (sebo_stok_giris_kaydet.php). */
function sebo_sg_durum_html(PDO $pdo, array $f): string
{
    try {
        $d = sebo_sg_durumu($pdo, $f);
    } catch (Throwable $e) {
        error_log('[sebo_sg] durum: ' . $e->getMessage());
        return '';
    }
    if ($d === null) return '';
    if ($d['tur'] === 'ok') return '<p class="sebo-kart-kod">' . h($d['metin']) . '</p>';
    $dugme = isset($d['link']) ? '<a class="btn btn-sm" href="stok_giris_fisleri.php?id=' . $d['link'] . '">Güncel fişi aç</a>' : '';
    if (sebo_sg_can() && stok_can('create')) {
        $form = static fn(string $islem, string $etiket): string => '<form method="post" action="sebo_stok_giris_kaydet.php"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="islem" value="' . $islem . '">'
            . '<input type="hidden" name="id" value="' . (int)$f['id'] . '"><input type="hidden" name="duzeltme" value="' . (int)($d['tamam'] ?? 0) . '"><button type="submit" class="btn btn-sm">' . h($etiket) . '</button></form>';
        if (isset($d['gonder'])) $dugme .= $form('gonder', $d['gonder']);
        if (isset($d['tamam'])) $dugme .= $form('tamam', 'Tamam');
    }
    return '<div class="sebo-kart-durum' . ($d['tur'] === 'error' ? ' sebo-kart-durum--hata' : '') . '" role="status"><p><b>' . h($d['metin']) . '</b></p>'
        . (($d['neden'] ?? '') !== '' ? '<p>Neden: ' . h($d['neden']) . '</p>' : '')
        . ($dugme !== '' ? '<div class="sebo-kart-durum-islem">' . $dugme . '</div>' : '') . '</div>';
}

/** Listenin üstündeki "Bekleyen SEBO fişleri" bölümü. */
function sebo_sg_bekleyen_html(PDO $pdo): string
{
    try { $l = sebo_sg_bekleyenler($pdo); } catch (Throwable $e) { error_log('[sebo_sg] bekleyen: ' . $e->getMessage()); return ''; }
    if (!$l) return '';
    $o = '';
    foreach ($l as $r) {
        $o .= '<li><b>SEBO ' . (int)$r['belge_no'] . '</b> · ' . h(stok_tarih_tr((string)$r['tarih'])) . (trim((string)$r['cari']) !== '' ? ' · ' . h(trim((string)$r['cari'])) : '')
            . ' · ' . h(cari_tutar_bicim(cari_kurus($r['fatura_toplami']), 'TRY')) . '<small>' . h((string)$r['neden']) . '</small></li>';
    }
    return '<details class="st-sebo-bekleyen"><summary>Buraya alınamayan SEBO fişi: ' . count($l) . '</summary><p>Kartlar <a href="sebo_esleme.php">SEBO Eşleme</a>\'de eşlenince kendiliğinden gelir.</p><ul>' . $o . '</ul></details>';
}
