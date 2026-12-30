<?php
// =========================================================
// config/ihracat_maliyet_core.php — Operasyon › İhracat ve Maliyet (v711): SEBO "İhracat Faturası / Maliyet" ekranının ikizi.
//   Eski iki SEBO sayfasını birleştirir: sebo_ihracat_faturalari (SEBO'daki faturalar, salt okunur ayna) +
//   sebo_fatura_hazirla (yüklemeden yerel fatura/maliyet taslağı). Yetki anahtarları DEĞİŞMEDİ (ikisinden biri yeter).
// Veri ve mantık SEBO'nunki (config/sebo_fatura_core.php · config/sebo_fatura_hazirla_core.php):
//   Net = Safi − Fire · KDV = Tutar × oran ÷ 100 · Tutar (TL) = Tutar × kur + KDV · Maliyet her zaman TL
//   K/Z (TL) = Tutar (TL, KDV dahil) − Maliyet (sahip kararı 2026-12-24)
//   Satır maliyet fiyatı (kg başına TL, SEBO MALIYET_FIYAT kuralı): A ürün ÷ ürün safi + (B satır ambalajı + C ürün) ÷ satır safi + D ÷ toplam safi
//   Satır maliyeti = maliyet fiyatı × satır safi · Satır K/Z = satır tutarı × kur − satır maliyeti (KDV satıra dağıtılmaz)
// Düzenleme (sahip kararı): SEBO'daki faturada "Düzenle" bir DÜZELTME TASLAĞI açar (sebo_fatura_taslaklari.sebo_ref = fatura ref'i);
//   taslak yalnız bizde durur, SEBO'ya yazma yolu ayrı onayla gelir. SEBO tablolarına ve aynaya YAZILMAZ.
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

require_once __DIR__ . '/sebo_fatura_hazirla_core.php';

const IM_SAYFA = 'ihracat_maliyet.php';

/** Sayfa kapısı: eski iki SEBO sayfasından birinin okuma yetkisi (yönetici her zaman). */
function im_can(): bool { return sebo_fatura_can() || sfh_can(); }

/** SEBO'daki faturaları görebilir mi (Faturalar sekmesi, ?ref=). */
function im_fatura_can(): bool { return sebo_fatura_can(); }

/** Maliyet sütunları / maliyet bölümü: SEBO maliyet içerik anahtarı ya da taslak yetkisi (taslak zaten maliyettir). */
function im_maliyet_can(): bool { return sebo_fatura_maliyet_can() || sfh_can(); }

/** Sayfa adresi. */
function im_url(array $p = []): string
{
    $p = array_filter($p, static fn($v): bool => $v !== null && $v !== '' && $v !== false);
    return IM_SAYFA . ($p ? '?' . http_build_query($p) : '');
}

/** Kart adını düz metin olarak çözer (Excel, data-value ve yazdırma için). */
function im_kart_metin(array $c, string $tur, mixed $ref): string
{
    if ($ref === null || $ref === '' || (int)$ref <= 0) return '';
    $k = $c[$tur][(string)(int)$ref] ?? null;
    if ($k === null) return '#' . (int)$ref;
    return $k['ad'] !== '' ? (string)$k['ad'] : (string)$k['kod'];
}

/** Gönderim şekli: SEBO 0'ı "Yok" gösterir; bilinmeyen (NULL) boş kalır. */
function im_gonderim_metin(mixed $v): string
{
    return $v === null || $v === '' ? '' : ((int)$v === 0 ? 'Yok' : (string)(int)$v);
}

/** Gönderim şekli kutusunun seçenekleri: 0 = "Yok", ötekiler SEBO faturalarında kullanılan değerler. @return array<int,string> */
function im_gonderim_secenekleri(PDO $pdo, ?int $secili = null): array
{
    $v = array_map('intval', $pdo->query('SELECT DISTINCT gonderim_sekli FROM sebo_ihracat_faturalari WHERE gonderim_sekli IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN));
    $v[] = 0;
    if ($secili !== null) $v[] = $secili;
    $v = array_unique($v);
    sort($v);
    $o = [];
    foreach ($v as $x) $o[$x] = im_gonderim_metin($x);
    return $o;
}

/** Carinin şehri ve ülkesi (köprü 1.30.0 kart ekinden); gelmediyse boş. */
function im_cari_sehir_ulke(PDO $pdo, mixed $cariRef): string
{
    if ((int)$cariRef <= 0) return '';
    $st = $pdo->prepare("SELECT ek FROM sebo_kartlar WHERE tur = 'cari' AND sebo_anahtar = ?");
    $st->execute([(string)(int)$cariRef]);
    $ek = json_decode((string)$st->fetchColumn(), true) ?: [];
    return implode(' / ', array_filter([trim((string)($ek['sehir'] ?? '')), trim((string)($ek['ulke'] ?? ''))], static fn(string $s): bool => $s !== ''));
}

/** Faturanın maliyeti yok mu? ("Maliyeti yok" süzgeciyle aynı tanım: maliyet_tutar NULL ya da 0.) */
function im_maliyet_yok(array $b): bool
{
    $m = $b['maliyet_tutar'] ?? null;
    return $m === null || $m === '' || (float)$m == 0.0;
}

/** Faturanın K/Z durumu (A1.1, K1): 'kur_yok' (öncelikli) · 'maliyet_yok' · 'var'. */
function im_kz_durum(array $b): string
{
    if (sebo_fatura_kur_yok($b)) return 'kur_yok';
    if ((!defined('SEBO_FATURA_MALIYETSIZ_KZ_HARIC') || SEBO_FATURA_MALIYETSIZ_KZ_HARIC) && im_maliyet_yok($b)) return 'maliyet_yok';
    return 'var';
}

/** K/Z (TL) = Tutar (TL, KDV dahil) − Maliyet. Kur ya da maliyet yoksa hesaplanamaz (null). */
function im_kz(array $b): ?float
{
    if (im_kz_durum($b) !== 'var') return null;
    return round(sebo_fatura_tl_tutar($b) - (float)($b['maliyet_tutar'] ?? 0), 2);
}

/**
 * Satır maliyet dağılımı (kg başına TL) + satır maliyeti + satır K/Z. SEBO faturası ya da taslak satırlarıyla çalışır.
 * Satır anahtarı: taslakta `id`, SEBO faturasında `sebo_ref`, yoksa `satir_no`.
 * Kg başı değerler SEBO'nun satır maliyeti kuralıdır (sfh_satir_kg): E ürünün safisine dağılır, C yalnız satırın palet tanımlarından sayılır.
 * @param array<string,mixed> $b başlık (dov_kuru, dov_kodu)
 * @return array<int,array{A:float,B:float,C:float,D:float,E:float,fiyat:float,maliyet:float,kz:?float,tutar_tl:?float}>
 */
function im_satir_dagilim(array $b, array $satirlar, array $maliyet): array
{
    $kurYok = sebo_fatura_kur_yok($b + ['dov_kodu' => '']);
    $kur = (float)($b['dov_kuru'] ?? 0);
    if ($kur <= 0) $kur = (string)($b['dov_kodu'] ?? '') === '' || (string)($b['dov_kodu'] ?? '') === 'TL' ? 1.0 : 0.0;
    $o = [];
    $kg = sfh_satir_kg($satirlar, $maliyet);
    foreach (array_values($satirlar) as $i => $s) {
        ['A' => $a, 'B' => $bb, 'C' => $c, 'D' => $d, 'E' => $e] = $kg[$i];
        $sf = (float)($s['safi'] ?? 0);
        $fiyat = round($a + $bb + $c + $d + $e, 4);
        $mal = round($fiyat * $sf, 2);
        $tutarTl = $kurYok || $kur <= 0 || ($s['tutar'] ?? null) === null ? null : round((float)$s['tutar'] * $kur, 2);
        $anahtar = im_satir_anahtar($s);
        $o[$anahtar] = ['A' => round($a, 4), 'B' => round($bb, 4), 'C' => round($c, 4), 'D' => round($d, 4), 'E' => round($e, 4), 'fiyat' => $fiyat, 'maliyet' => $mal,
            'tutar_tl' => $tutarTl, 'kz' => $tutarTl === null ? null : round($tutarTl - $mal, 2)];
    }
    return $o;
}

/** im_satir_dagilim sonucunun satır anahtarı (taslakta id, aynada id ya da sebo_ref, yoksa satir_no). Ekran aynı işlevle arar. */
function im_satir_anahtar(array $s): int { return (int)($s['id'] ?? $s['sebo_ref'] ?? $s['satir_no'] ?? 0); }

/** Faturanın belge numarası (düzeltme taslağının başlığı); fatura aynada yoksa boş. */
function im_fatura_belge_no(PDO $pdo, int $faturaRef): string
{
    $st = $pdo->prepare('SELECT belge_no FROM sebo_ihracat_faturalari WHERE sebo_ref = ?');
    $st->execute([$faturaRef]);
    return trim((string)($st->fetchColumn() ?: ''));
}

/** Faturanın bağlı olduğu araç yüklemeleri (satırlardaki yukleme_ref > 0, tekil). @return list<int> */
function im_fatura_yuklemeleri(PDO $pdo, int $faturaRef): array
{
    $st = $pdo->prepare('SELECT DISTINCT yukleme_ref FROM sebo_ihracat_fatura_detaylari WHERE belge_ref = ? AND yukleme_ref > 0 ORDER BY yukleme_ref');
    $st->execute([$faturaRef]);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}

/** Bu SEBO faturasının düzeltme taslağı (varsa id). */
function im_duzeltme_taslak_id(PDO $pdo, int $faturaRef): ?int
{
    $st = $pdo->prepare('SELECT id FROM sebo_fatura_taslaklari WHERE sebo_ref = ? ORDER BY id LIMIT 1');
    $st->execute([$faturaRef]);
    $v = $st->fetchColumn();
    return $v === false ? null : (int)$v;
}

/** Kesilmiş faturanın ek alanları, taslakta saklandıkları biçimde (düzeltme taslağı bunlarla açılır; sfy_gitmeyenler() karşılaştırır). */
function im_fatura_ek_degerleri(array $b): array
{
    return [
        'fatura_no'   => $b['fatura_no'] !== null && (int)$b['fatura_no'] > 0 ? (int)$b['fatura_no'] : null,
        'gcb_no'      => mb_substr(trim((string)($b['gcb_no'] ?? '')), 0, SFH_EK_ALANLAR['gcb_no']['uz'], 'UTF-8'),
        'takip_no'    => mb_substr(trim((string)($b['takip_no'] ?? '')), 0, SFH_EK_ALANLAR['takip_no']['uz'], 'UTF-8'),
        'gonderici'   => mb_substr(trim((string)($b['gonderici'] ?? '')), 0, SFH_EK_ALANLAR['gonderici']['uz'], 'UTF-8'),
        'avans'       => $b['avans'] !== null && abs((float)$b['avans']) > 0.000001 ? round((float)$b['avans'], 4) : null,
        'teslim_kodu' => mb_substr(trim((string)($b['teslim_kodu'] ?? '')), 0, SFH_EK_ALANLAR['teslim_kodu']['uz'], 'UTF-8'),
        'teslim_yeri' => mb_substr(trim((string)($b['teslim_yeri'] ?? '')), 0, SFH_EK_ALANLAR['teslim_yeri']['uz'], 'UTF-8'),
        'cikis_yeri'  => mb_substr(trim((string)($b['cikis_yeri'] ?? '')), 0, SFH_EK_ALANLAR['cikis_yeri']['uz'], 'UTF-8'),
        'kdv_orani'      => $b['kdv_orani'] === null ? null : round((float)$b['kdv_orani'], 3),
        'gonderim_sekli' => $b['gonderim_sekli'] === null ? null : (int)$b['gonderim_sekli'],
        'masraf_tutar'   => ($b['masraf_tutar'] ?? null) === null || abs((float)$b['masraf_tutar']) < 0.00005 ? null : round((float)$b['masraf_tutar'], 4),
        'notlar'         => mb_substr(trim((string)($b['notlar'] ?? '')), 0, SFH_EK2_ALANLAR['notlar']['uz'], 'UTF-8'),
    ];
}

/**
 * SEBO'daki faturadan DÜZELTME TASLAĞI (yerel): satırlar ve maliyet kalemleri faturadaki gibi kopyalanır, düzenlenip kaydedilir.
 * Faturanın zaten düzeltme taslağı varsa onu döndürür. Fatura tek bir araç yüklemesine bağlı olmalı (taslak yükleme başına tektir).
 * $yeniden = true: İPTAL edilmiş faturanın aynada saklanan satırlarından YENİ fatura taslağı (sebo_ref boş; Geri al, v779).
 * SEBO'ya ve aynaya YAZMAZ. @return int taslak id
 */
function im_duzeltme_olustur(PDO $pdo, int $faturaRef, int $uid, bool $yeniden = false): int
{
    $var = $yeniden ? null : im_duzeltme_taslak_id($pdo, $faturaRef);
    if ($var !== null) return $var;
    $y = sebo_fatura_detay($pdo, $faturaRef);
    if ($y === null) throw new InvalidArgumentException('Bu fatura aynada yok.');
    $b = $y['baslik'];
    if ((int)$b['silindi'] === 1 || (!$yeniden && (int)$b['iptal'] === 1)) throw new InvalidArgumentException('Bu fatura silinmiş ya da iptal edilmiş; düzenlenemez.');
    if ($yeniden && (int)$b['iptal'] !== 1) throw new InvalidArgumentException('Bu fatura iptal değil; geri alınacak bir şey yok.');
    $satirlar = array_values(array_filter($y['satirlar'], static fn(array $s): bool => (int)($s['stok_ref'] ?? 0) > 0));
    if (!$satirlar) throw new InvalidArgumentException('Bu faturanın ürünlü satırı yok; düzenlenecek bir şey yok.');
    if (count($satirlar) > SFH_SINIR['satir_azami'] || count($y['maliyet']) > SFH_SINIR['maliyet_azami']) throw new InvalidArgumentException('Faturada çok fazla satır var.');
    $yuk = im_fatura_yuklemeleri($pdo, $faturaRef);
    if (!$yuk) throw new InvalidArgumentException('Bu fatura bir araç yüklemesine bağlı değil; düzeltme taslağı açılamaz.');
    if (count($yuk) > 1 && !sebo_taslak_yukleme_hazir($pdo)) throw new InvalidArgumentException('Bu fatura birden çok araç yüklemesini kapsıyor (' . implode(', ', $yuk) . '). ' . SFH_COK_YUKLEME_KAPALI);
    $eski = sfh_yukleme_taslaklari($pdo, $yuk);
    if ($eski) throw new InvalidArgumentException('Bu araç yüklemesi için daha önce hazırlanmış bir taslak var (#' . reset($eski) . '). Önce o taslağı açıp silin, sonra yeniden deneyin.');
    $hashler = [];
    foreach ($yuk as $yr) $hashler[$yr] = (string)(($yeniden ? sfh_yukleme_al($pdo, $yr, null, true) : sfh_yukleme_oku($pdo, $yr))['baslik']['ozet_hash'] ?? '');
    $yuklemeRef = $yuk[0];
    $hash = $hashler[$yuklemeRef];
    // Satırlar yükleme yükleme sıralanır (yüklemesi boş satır ilk yüklemeye sayılır); aynı yüklemenin içinde fatura sırası kalır.
    $ykSira = array_flip($yuk);
    $satirYuk = static fn(array $s): int => isset($ykSira[(int)($s['yukleme_ref'] ?? 0)]) ? (int)$s['yukleme_ref'] : $yuklemeRef;
    usort($satirlar, static fn(array $x, array $z): int => $ykSira[$satirYuk($x)] <=> $ykSira[$satirYuk($z)]);

    $sat = [];
    $no = 0;
    foreach ($satirlar as $s) {
        $safi = round((float)($s['safi'] ?? 0), 4);
        $fire = min(round((float)($s['fire'] ?? 0), 4), $safi);
        $sat[] = ['satir_no' => ++$no, 'yukleme_ref' => $satirYuk($s), 'stok_ref' => (int)$s['stok_ref'], 'ambalaj_ref' => max(0, (int)($s['ambalaj_ref'] ?? 0)), 'palet' => (float)($s['palet'] ?? 0),
            'adet' => (float)($s['adet'] ?? 0), 'darali' => (float)($s['darali'] ?? 0), 'dara' => (float)($s['dara'] ?? 0), 'safi' => $safi, 'fire' => $fire,
            'net' => $s['net'] === null ? round($safi - $fire, 4) : round((float)$s['net'], 4),
            'fiyat' => $s['fiyat'] === null ? null : round((float)$s['fiyat'], 4), 'tutar' => $s['tutar'] === null ? null : round((float)$s['tutar'], 2),
            'fiyat_kaynak' => 'sebo'];
    }
    $mal = [];
    $sira = 0;
    foreach ($y['maliyet'] as $m) {
        $g = (string)$m['grubu'];
        if (!isset(SFH_GRUPLAR[$g])) throw new InvalidArgumentException('Faturada tanınmayan maliyet grubu var (' . $g . '); düzenlenemez.');
        $miktar = round((float)($m['miktar'] ?? 0), 4);
        $tutar = round((float)($m['tutar'] ?? 0), 2);
        $mal[] = ['grubu' => $g, 'sira' => ++$sira, 'tanim_ref' => (int)($m['tanim_ref'] ?? 0), 'stok_ref' => (int)($m['stok_ref'] ?? 0), 'urun_ref' => (int)($m['urun_ref'] ?? 0),
            'ortak_ref' => null, 'miktar_yeri' => null, 'miktar' => $miktar,
            'fiyat' => $m['fiyat'] === null ? ($miktar > 0 ? round($tutar / $miktar, 4) : 0.0) : round((float)$m['fiyat'], 4), 'tutar' => $tutar,
            'hesaplanan_fiyat' => $m['hesaplanan_fiyat'] === null ? null : round((float)$m['hesaplanan_fiyat'], 4), 'fiyat_kaynak' => 'sebo'];
    }
    $dov = $b['dov_ref'] === null || (int)$b['dov_ref'] <= 0 ? null : (int)$b['dov_ref'];
    if ($dov === null && $yeniden) $dov = sfh_cari_doviz($pdo, $b['cari_ref'] === null ? null : (int)$b['cari_ref']);
    $dovKodu = trim((string)($b['dov_kodu'] ?? '')) !== '' ? trim((string)$b['dov_kodu']) : sfh_doviz_kodu($pdo, $dov);
    $kur = $b['dov_kuru'] === null ? null : (float)$b['dov_kuru'];
    if (($kur === null || $kur <= 0) && $dovKodu === 'TL') $kur = 1.0;
    $ekKopya = im_fatura_ek_degerleri($b);
    $pdo->beginTransaction();
    try {
        $pdo->prepare('INSERT INTO sebo_fatura_taslaklari (yukleme_ref, yukleme_hash, tarih, cari_ref, dov_ref, dov_kodu, dov_kuru, aciklama, durum, sebo_ref, created_at, created_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([$yuklemeRef, $hash, (string)$b['tarih'], $b['cari_ref'], $dov,
            $dovKodu, $kur,
            mb_substr((string)($b['aciklama'] ?? ''), 0, 160), 'taslak', $yeniden ? null : $faturaRef, date('Y-m-d H:i:s'), $uid ?: null]);
        $id = (int)$pdo->lastInsertId();
        sfh_yaz_icerik($pdo, $id, $sat, $mal);
        sfh_taslak_yuklemeleri_yaz($pdo, $id, $hashler, $sat);
        if (function_exists('sebo_taslak_ek_hazir') && sebo_taslak_ek_hazir($pdo)) {
            sfh_ek_yaz($pdo, $id, array_intersect_key($ekKopya, SFH_EK_ALANLAR));
        }
        sfh_ek2_yaz($pdo, $id, array_intersect_key($ekKopya, SFH_EK2_ALANLAR));
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($e instanceof PDOException && ((string)$e->getCode() === '23000' || str_contains(strtolower($e->getMessage()), 'unique') || str_contains(strtolower($e->getMessage()), 'duplicate'))) {
            $var = $yeniden ? null : im_duzeltme_taslak_id($pdo, $faturaRef);   // iki hızlı tık: diğer istek az önce açtı
            if ($var !== null) return $var;
            throw new InvalidArgumentException('Bu araç yüklemesi için zaten bir taslak var.');
        }
        throw $e;
    }
    if (function_exists('audit_log_event')) audit_log_event('create', SFH_AUDIT, $id, null, ['islem' => $yeniden ? 'geri_al' : 'duzelt', 'fatura_ref' => $faturaRef, 'yukleme_ref' => count($yuk) > 1 ? implode(',', $yuk) : $yuklemeRef, 'satir' => count($sat), 'maliyet_satir' => count($mal)]);
    return $id;
}

/**
 * Çoğalt: yeni taslağa seçili faturanın başlık bilgilerini ve satış fiyatlarını taşır. Miktarlar yüklemeden gelir.
 * O faturaya özel olanlar (Fatura No, GÇB No, Takip No, avans, masraf, notlar) taşınmaz. Döviz farklıysa fiyat da taşınmaz.
 * Fiyat eşi: aynı ürün + ambalaj, yoksa ürünün o faturadaki tek fiyatı. @return int fiyatı taşınan satır sayısı
 */
function im_taslak_cogalt(PDO $pdo, int $id, int $faturaRef, int $uid): int
{
    $y = sebo_fatura_detay($pdo, $faturaRef);
    $t = sfh_taslak_getir($pdo, $id);
    if ($y === null || $t === null) throw new InvalidArgumentException('Çoğaltılacak fatura bulunamadı.');
    $b = $y['baslik'];
    $ek = im_fatura_ek_degerleri($b);
    $tam = $urun = [];
    foreach ($y['satirlar'] as $s) {
        if ($s['fiyat'] === null || (float)$s['fiyat'] <= 0) continue;
        $f = round((float)$s['fiyat'], 4);
        $tam[(int)$s['stok_ref'] . '|' . (int)($s['ambalaj_ref'] ?? 0)] = $f;
        $urun[(int)$s['stok_ref']][(string)$f] = $f;
    }
    $say = 0;
    db_tx($pdo, static function (PDO $pdo) use ($id, $b, $t, $ek, $tam, $urun, $uid, &$say): void {
        sfh_ek_yaz($pdo, $id, ['fatura_no' => null, 'gcb_no' => '', 'takip_no' => '', 'avans' => null] + array_intersect_key($ek, SFH_EK_ALANLAR));
        sfh_ek2_yaz($pdo, $id, ['masraf_tutar' => null, 'notlar' => ''] + array_intersect_key($ek, SFH_EK2_ALANLAR));
        $pdo->prepare('UPDATE sebo_fatura_taslaklari SET aciklama = ?, updated_at = ?, updated_by = ? WHERE id = ?')
            ->execute([mb_substr((string)($b['aciklama'] ?? ''), 0, 160), date('Y-m-d H:i:s'), $uid ?: null, $id]);
        if ((int)($b['dov_ref'] ?? 0) !== (int)($t['taslak']['dov_ref'] ?? 0)) return;
        $us = $pdo->prepare("UPDATE sebo_fatura_taslak_satirlari SET fiyat = ?, tutar = ?, fiyat_kaynak = 'elle' WHERE id = ? AND taslak_id = ?");
        foreach ($t['satirlar'] as $s) {
            $tek = $urun[(int)$s['stok_ref']] ?? [];
            $f = $tam[(int)$s['stok_ref'] . '|' . (int)$s['ambalaj_ref']] ?? (count($tek) === 1 ? reset($tek) : null);
            if ($f === null) continue;
            $us->execute([$f, sfh_tutar((float)$s['net'], $f), (int)$s['id'], $id]);
            $say++;
        }
        if ($say > 0) {
            $yeni = sfh_taslak_getir($pdo, $id);
            sfh_toplamlari_yaz($pdo, $id, $yeni['satirlar'], $yeni['maliyet']);
        }
    });
    if (function_exists('audit_log_event')) audit_log_event('update', SFH_AUDIT, $id, null, ['islem' => 'cogalt', 'fatura_ref' => $faturaRef, 'fiyat' => $say]);
    return $say;
}

/** Taslağın KDV oranı: taslakta yazılan; yoksa düzeltme taslağında SEBO faturasınınki; ikisi de yoksa null (SEBO gibi 0'dan başlar). */
function im_taslak_kdv_orani(PDO $pdo, array $taslak): ?float
{
    $kendi = array_key_exists('kdv_orani', $taslak) ? $taslak['kdv_orani'] : sfh_ek2_oku($pdo, (int)($taslak['id'] ?? 0))['kdv_orani'];
    if ($kendi !== null) return (float)$kendi;
    $ref = (int)($taslak['sebo_ref'] ?? 0);
    if ($ref <= 0) return null;
    $st = $pdo->prepare('SELECT kdv_orani FROM sebo_ihracat_faturalari WHERE sebo_ref = ?');
    $st->execute([$ref]);
    $v = $st->fetchColumn();
    return $v === false || $v === null ? null : (float)$v;
}

/**
 * Taslağın KDV oranı ve kaynağı. SEBO kuralı: yeni faturada 0'dan başlar, elle yazılır. Oran sfy_kdv_orani() ile aynı çıkar.
 * @return array{oran:float,kaynak:string} kaynak: 'yazili' (taslakta ya da kesilmiş faturada var) · 'yok' (0)
 */
function im_taslak_kdv(PDO $pdo, array $taslak): array
{
    $k = im_taslak_kdv_orani($pdo, $taslak);
    return $k === null ? ['oran' => 0.0, 'kaynak' => 'yok'] : ['oran' => (float)(int)round($k), 'kaynak' => 'yazili'];
}

/**
 * Taslağın Tutar (TL), KDV, Maliyet (TL) ve K/Z (TL) toplamları (tek kaynak: taslak listesi + editör).
 * SEBO kuralı: KDV = tutar × oran ÷ 100 · Tutar (TL) = tutar × kur + KDV · K/Z = Tutar (TL) − Maliyet.
 * Ek 1: Kur yoksa ('kur_yok'), satış fiyatı/tutarı boş satır varsa ('fiyat_yok') ya da hiç maliyet kalemi yoksa ('maliyet_yok') K/Z null döner.
 * @param array<string,mixed> $taslak başlık (dov_kuru, tutar, maliyet_tutar; isteğe bağlı maliyet_say, eksik_satis)
 * @param array<string,mixed>|null $ozet sfh_ozet() çıktısı (verilirse tutar, maliyet, maliyet_say, eksik_satis buradan alınır)
 * Net tutar = tutar − masraf (SEBO NET_TUTAR); Tutar (TL) ve K/Z'ye girmez.
 * @return array{kur:?float,tutar:float,masraf:float,net_tutar:float,kdv_oran:float,kdv_tl:?float,tl_tutar:?float,maliyet:float,kz:?float,kz_durum:string}
 */
function im_taslak_toplam(array $taslak, ?array $ozet, float $kdvOran): array
{
    $kur = (float)($taslak['dov_kuru'] ?? 0);
    $kurVar = $kur > 0;
    $tutar = round((float)($ozet !== null && array_key_exists('tutar', $ozet) ? $ozet['tutar'] : ($taslak['tutar'] ?? 0)), 2);
    $maliyet = round((float)($ozet !== null && array_key_exists('maliyet', $ozet) ? $ozet['maliyet'] : ($taslak['maliyet_tutar'] ?? 0)), 2);
    $fiyatsizSatir = $ozet !== null && array_key_exists('fiyatsiz_satir', $ozet)
        ? (int)$ozet['fiyatsiz_satir']
        : (array_key_exists('fiyatsiz_satir', $taslak)
            ? (int)$taslak['fiyatsiz_satir']
            : ($ozet !== null && array_key_exists('eksik_satis', $ozet)
                ? (int)$ozet['eksik_satis']
                : (array_key_exists('eksik_satis', $taslak) ? (int)$taslak['eksik_satis'] : 0)));
    $maliyetSay = $ozet !== null && array_key_exists('maliyet_say', $ozet)
        ? (int)$ozet['maliyet_say']
        : (array_key_exists('maliyet_say', $taslak) ? (int)$taslak['maliyet_say'] : null);

    $kdvTl = $kurVar ? round($tutar * $kdvOran / 100, 2) : null;
    $tlTutar = $kurVar ? round(round($tutar * $kur, 2) + $kdvTl, 2) : null;

    if (!$kurVar) {
        $kzDurum = 'kur_yok';
    } elseif ($fiyatsizSatir > 0) {
        $kzDurum = 'fiyat_yok';
    } elseif ($maliyetSay !== null && $maliyetSay === 0) {
        $kzDurum = 'maliyet_yok';
    } else {
        $kzDurum = 'var';
    }
    $kz = $kzDurum === 'var' && $tlTutar !== null ? round($tlTutar - $maliyet, 2) : null;

    return [
        'kur' => $kurVar ? $kur : null,
        'tutar' => $tutar,
        'masraf' => round((float)($taslak['masraf_tutar'] ?? 0), 2),
        'net_tutar' => round($tutar - (float)($taslak['masraf_tutar'] ?? 0), 2),
        'kdv_oran' => $kdvOran,
        'kdv_tl' => $kdvTl,
        'tl_tutar' => $tlTutar,
        'maliyet' => $maliyet,
        'kz' => $kz,
        'kz_durum' => $kzDurum,
    ];
}

/**
 * Araç yüklemesinin partileri (fatura ekranındaki "Partiler" tablosu): parti × ürün × ambalaj; palet = satır (palet fişi) sayısı.
 * Parti no SEBO palet fişinden (sebo_palet_fisleri.parti_no) gelir; palet fişi aynada yoksa boş.
 * @return list<array{parti:string,stok_ref:int,ambalaj_ref:int,palet:int,adet:float,darali:float,safi:float}>
 */
function im_partiler(PDO $pdo, int $yuklemeRef): array
{
    if ($yuklemeRef <= 0 || !sebo_yukleme_hazir($pdo)) return [];
    $paletVar = sebo_palet_hazir($pdo);
    $sql = $paletVar
        ? "SELECT d.stok_ref, d.ambalaj_ref, d.adet, d.darali, d.safi, COALESCE(p.parti_no, '') AS parti FROM sebo_yukleme_detaylari d
           LEFT JOIN sebo_palet_fisleri p ON p.sebo_ref = d.paletfisi_ref AND d.paletfisi_ref > 0 WHERE d.belge_ref = ? ORDER BY d.satir_no, d.sebo_ref"
        : "SELECT d.stok_ref, d.ambalaj_ref, d.adet, d.darali, d.safi, '' AS parti FROM sebo_yukleme_detaylari d WHERE d.belge_ref = ? ORDER BY d.satir_no, d.sebo_ref";
    $st = $pdo->prepare($sql);
    $st->execute([$yuklemeRef]);
    $g = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if ((int)($r['stok_ref'] ?? 0) <= 0) continue;
        $k = (string)$r['parti'] . '|' . (int)$r['stok_ref'] . '|' . (int)($r['ambalaj_ref'] ?? 0);
        $g[$k] ??= ['parti' => (string)$r['parti'], 'stok_ref' => (int)$r['stok_ref'], 'ambalaj_ref' => (int)($r['ambalaj_ref'] ?? 0), 'palet' => 0, 'adet' => 0.0, 'darali' => 0.0, 'safi' => 0.0];
        $g[$k]['palet']++;
        foreach (['adet', 'darali', 'safi'] as $c) $g[$k][$c] += (float)($r[$c] ?? 0);
    }
    return array_values($g);
}

/**
 * A4.2: Birden çok araç yüklemesine bağlı faturada TÜM yüklemelerin partilerini toplar.
 * Her satırda yukleme_ref ve yukleme_belge_no da bulunur.
 * @param list<int> $yuklemeRefler
 * @return list<array{yukleme_ref:int,yukleme_belge_no:string,parti:string,stok_ref:int,ambalaj_ref:int,palet:int,adet:float,darali:float,safi:float}>
 */
function im_partiler_yuklemeler(PDO $pdo, array $yuklemeRefler): array
{
    $refler = array_values(array_unique(array_filter(array_map('intval', $yuklemeRefler), static fn(int $r): bool => $r > 0)));
    if (!$refler || !sebo_yukleme_hazir($pdo)) return [];
    $ph = implode(',', array_fill(0, count($refler), '?'));
    $stY = $pdo->prepare("SELECT sebo_ref, belge_no FROM sebo_yukleme_fisleri WHERE sebo_ref IN ($ph)");
    $stY->execute($refler);
    $belgeMap = [];
    foreach ($stY->fetchAll(PDO::FETCH_ASSOC) as $y) {
        $belgeMap[(int)$y['sebo_ref']] = (string)($y['belge_no'] ?? '');
    }
    $sonuc = [];
    foreach ($refler as $yRef) {
        $bNo = $belgeMap[$yRef] ?? '';
        foreach (im_partiler($pdo, $yRef) as $p) {
            $sonuc[] = ['yukleme_ref' => $yRef, 'yukleme_belge_no' => $bNo] + $p;
        }
    }
    return $sonuc;
}

/**
 * A4.2: Fatura başlığındaki araç yükleme bağlantıları için "Araç yüklemesi <belge_no> · <plaka>" etiketleri.
 * @param list<int> $yuklemeRefler
 * @return array<int,string> sebo_ref => etiket
 */
function im_yukleme_etiketleri(PDO $pdo, array $yuklemeRefler): array
{
    $refler = array_values(array_unique(array_filter(array_map('intval', $yuklemeRefler), static fn(int $r): bool => $r > 0)));
    if (!$refler) return [];
    $out = [];
    if (sebo_yukleme_hazir($pdo)) {
        $ph = implode(',', array_fill(0, count($refler), '?'));
        $st = $pdo->prepare("SELECT sebo_ref, belge_no, plaka FROM sebo_yukleme_fisleri WHERE sebo_ref IN ($ph)");
        $st->execute($refler);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $ref = (int)$r['sebo_ref'];
            $belge = trim((string)($r['belge_no'] ?? ''));
            $plaka = trim((string)($r['plaka'] ?? ''));
            $parca = trim(($belge !== '' ? $belge : '#' . $ref) . ($plaka !== '' ? ' · ' . $plaka : ''));
            $out[$ref] = 'Araç yüklemesi ' . $parca;
        }
    }
    foreach ($refler as $ref) {
        $out[$ref] ??= 'Araç yüklemesi #' . $ref;
    }
    return $out;
}

/**
 * A4.1: Verilen araç yükleme ref'leri için bekleyen yerel taslak kimlikleri (tek sorgu).
 * @param list<int|string> $yuklemeRefler
 * @return array<int,int> yukleme_ref => taslak_id
 */
function im_yukleme_taslak_haritasi(PDO $pdo, array $yuklemeRefler): array
{
    return sfh_hazir($pdo) ? sfh_yukleme_taslaklari($pdo, $yuklemeRefler) : [];
}
