<?php
// =========================================================
// config/stok_giris_kayit.php — Stok Giriş Fişleri: ek bilgi tablosu (stok_giris_kayitlari) ve ikinci Sil (listeden kaldırma).
// Tek yeni tablo: stok_giris_kayitlari (şema: config/stok_giris_sebo_sema.php, yalnız migrate.php kartından kurulur).
// Mevcut stok_fisler / stok_fis_satirlar / stok_hareketler / cari_* tablolarına DOKUNMAZ (yalnız okur).
// Tablo henüz kurulmamışken tüm okuma fonksiyonları boş döner (fail-soft). Şoför TC alanı YOKTUR, gelirse okunmaz.
// SEBO eşitlemesi açıkken ya da fiş SEBO'ya bağlıyken köprüye henüz gitmeyen alanlar sessizce kaydedilmez.
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

require_once __DIR__ . '/stok_giris_sebo_sema.php';

/** Başlıktaki ek metin alanları (yalnız aktif yerel açıklama/lojistik alanları). Şoför TC ve bağlı olmayan hesap/HKS/e-belge alanları kaydedilmez. */
const SGK_BASLIK_METIN = [
    'plaka' => [20, false],
    'cikis_yeri' => [120, false], 'teslim_yeri' => [120, false], 'nakliyatci' => [80, false],
    'sofor' => [60, false], 'sofor_tel' => [40, false], 'sofor_not' => [160, true], 'notlar' => [4000, true],
];

/** Başlıktaki ek tarih alanları (yalnız aktif yerel tarih alanları). */
const SGK_BASLIK_TARIH = ['vade', 'irsaliye_tarihi'];

/** Satırdaki aktif yerel ek alanlar (bağlı olmayan İsk 2/3, Rüsum, Tevkifat, K.O, Künye, Üretici, Kap kapalıdır). */
const SGK_SATIR_ALANLAR = ['parca', 'marka'];

/** JSON içeriğini güvenli çözer. @return array{b:array<string,mixed>,s:list<array<string,mixed>>} */
function sgk_icerik_coz(mixed $ham): array
{
    $d = is_string($ham) && $ham !== '' ? json_decode($ham, true) : null;
    if (!is_array($d)) return ['b' => [], 's' => []];
    $b = is_array($d['b'] ?? null) ? $d['b'] : [];
    $s = is_array($d['s'] ?? null) ? array_values(array_filter($d['s'], 'is_array')) : [];
    unset($b['sofor_tc']);
    return ['b' => $b, 's' => $s];
}

/** Verilen fişler için ek bilgi kayıtları (fis_id → satır). Tablo yoksa boş. @return array<int,array<string,mixed>> */
function sgk_kayitlar(PDO $pdo, array $fisIds): array
{
    $idler = array_values(array_unique(array_filter(array_map('intval', $fisIds), static fn(int $i): bool => $i > 0)));
    if (!$idler || !stok_giris_kayit_hazir($pdo)) return [];
    $o = [];
    foreach (array_chunk($idler, 500) as $g) {
        $st = $pdo->prepare('SELECT * FROM stok_giris_kayitlari WHERE fis_id IN (' . implode(',', array_fill(0, count($g), '?')) . ')');
        $st->execute($g);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $r['icerik'] = sgk_icerik_coz($r['icerik'] ?? '');
            $o[(int)$r['fis_id']] = $r;
        }
    }
    return $o;
}

/** Tek fişin ek bilgi kaydı (yoksa ya da tablo kurulu değilse null). @return array<string,mixed>|null */
function sgk_oku(PDO $pdo, int $fisId): ?array
{
    if ($fisId <= 0) return null;
    return sgk_kayitlar($pdo, [$fisId])[$fisId] ?? null;
}

/** İkinci Sil ile listeden kaldırılan fişler (fis_id ve sebo_ref). Tablo yoksa boş. @return array{fis:array<int,bool>,ref:array<int,bool>} */
function sgk_silinenler(PDO $pdo): array
{
    if (!stok_giris_kayit_hazir($pdo)) return ['fis' => [], 'ref' => []];
    $fis = [];
    $ref = [];
    $st = $pdo->query("SELECT fis_id, sebo_ref FROM stok_giris_kayitlari WHERE durum = 'silindi'");
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if ($r['fis_id'] !== null && (int)$r['fis_id'] > 0) $fis[(int)$r['fis_id']] = true;
        if ($r['sebo_ref'] !== null && (int)$r['sebo_ref'] > 0) $ref[(int)$r['sebo_ref']] = true;
    }
    return ['fis' => $fis, 'ref' => $ref];
}

/** Fişin SEBO bağı (sebo_ref ve SEBO belge_no; yoksa ya da bağ tablosu kurulu değilse null). @return array{sebo_ref:int,belge_no:?int}|null */
function sgk_fis_sebo_bag(PDO $pdo, int $fisId): ?array
{
    if ($fisId <= 0 || !stok_giris_sebo_bag_hazir($pdo)) return null;
    $st = $pdo->prepare('SELECT sebo_ref, belge_no FROM sebo_stok_giris_bag WHERE fis_id = ? LIMIT 1');
    $st->execute([$fisId]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r || $r['sebo_ref'] === null || (int)$r['sebo_ref'] <= 0) return null;
    return [
        'sebo_ref' => (int)$r['sebo_ref'],
        'belge_no' => $r['belge_no'] !== null && (int)$r['belge_no'] > 0 ? (int)$r['belge_no'] : null,
    ];
}

/** Fişin bağlı olduğu SEBO REF numarası (yoksa ya da bağ tablosu kurulu değilse null). */
function sgk_fis_sebo_ref(PDO $pdo, int $fisId): ?int
{
    $b = sgk_fis_sebo_bag($pdo, $fisId);
    return $b !== null ? $b['sebo_ref'] : null;
}

/**
 * Bu stok giriş fişinde SEBO'ya henüz gitmeyen ek alanlar yazmaya kapalı mı?
 * Eşitleme yazması açıkken (stok_giris_oto=1) ya da fiş SEBO'ya bağlıysa true döner; böylece köprüye gitmeyen değerler sessizce bizde kalmaz.
 */
function sgk_sebo_kilitli(PDO $pdo, int $fisId = 0): bool
{
    if ($fisId > 0 && sgk_fis_sebo_ref($pdo, $fisId) !== null) return true;
    if (function_exists('sebo_sg_yaz_acik')) {
        try {
            if (sebo_sg_yaz_acik($pdo, 'stok_giris')) return true;
        } catch (Throwable $e) {
            error_log('[sgk_sebo_kilitli] ' . $e->getMessage());
        }
    }
    if (function_exists('sebo_sg_acik')) {
        try {
            if (sebo_sg_acik($pdo, 'stok_giris') !== null) return true;
        } catch (Throwable $e) {
            error_log('[sgk_sebo_kilitli] ' . $e->getMessage());
        }
    }
    return false;
}

/** Sayısal girdi → temiz ondalık metin ('' = boş). */
function sgk_sayi_temiz(mixed $ham, int $hane = 2): string
{
    if (!is_scalar($ham) || is_bool($ham)) return '';
    $s = preg_replace('/[\s\x{00A0}₺%]+/u', '', trim((string)$ham)) ?? '';
    if ($s === '') return '';
    if (str_contains($s, ',')) $s = str_replace(',', '.', str_replace('.', '', $s));
    elseif (preg_match('/^\d{1,3}(\.\d{3})+$/', $s)) $s = str_replace('.', '', $s);
    if (!preg_match('/^\d{1,12}(?:\.\d{1,' . max(1, $hane) . '})?$/', $s)) return '';
    $v = (float)$s;
    return $v == 0.0 ? '' : number_format($v, $hane, '.', '');
}

/** Bir fiş satırının ek bilgilerini önce satir_id, yoksa sıra ile bulur. @return array<string,mixed> */
function sgk_satir_bul(array $ekS, array $satir, int $idx): array
{
    $sid = (int)($satir['id'] ?? 0);
    $kimlikliVar = false;
    if ($sid > 0) {
        foreach ($ekS as $es) {
            if (!is_array($es)) continue;
            $esId = (int)($es['satir_id'] ?? 0);
            if ($esId > 0) {
                $kimlikliVar = true;
                if ($esId === $sid) return $es;
            }
        }
        if ($kimlikliVar) return [];
    }
    return is_array($ekS[$idx] ?? null) ? $ekS[$idx] : [];
}

/** POST dizisinden yalnız aktif ek başlık + satır alanlarını temizleyip çıkarır (stok_fis_satir_topla ile aynı satır sırası). Hiç dolu alan yoksa null döner. @return array{b:array<string,mixed>,s:list<array<string,mixed>>}|null */
function sgk_post_coz(array $P): ?array
{
    $b = [];
    $al = static fn(string $k): string => is_scalar($P[$k] ?? '') ? trim((string)($P[$k] ?? '')) : '';
    foreach (SGK_BASLIK_METIN as $k => [$max, $cokSatir]) {
        $v = $al('ek_' . $k);
        if ($v === '') continue;
        $v = tr_buyuk($v, $cokSatir);
        if (mb_strlen($v) > $max) $v = mb_substr($v, 0, $max);
        if ($v !== '') $b[$k] = $v;
    }
    foreach (SGK_BASLIK_TARIH as $k) {
        $v = $al('ek_' . $k);
        if ($v === '') continue;
        $t = stok_tarih_coz($v);
        if ($t !== null) $b[$k] = $t;
    }

    $s = [];
    $doluSatir = false;
    $toplanan = stok_fis_satir_topla($P);
    $ekParca = is_array($P['ek_parca'] ?? null) ? array_values($P['ek_parca']) : [];
    $ekMarka = is_array($P['ek_marka'] ?? null) ? array_values($P['ek_marka']) : [];
    $satirDizi = is_array($P['satir'] ?? null) ? array_values($P['satir']) : null;
    foreach ($toplanan as $sat) {
        $i = (int)$sat['i'];
        $r = [];
        $alS = static function (string $k, array $dizi) use ($i, $satirDizi): string {
            if ($satirDizi !== null && is_array($satirDizi[$i] ?? null)) {
                $v = $satirDizi[$i]['ek_' . $k] ?? $satirDizi[$i][$k] ?? '';
                return is_scalar($v) ? trim((string)$v) : '';
            }
            $v = $dizi[$i] ?? '';
            return is_scalar($v) ? trim((string)$v) : '';
        };
        $parca = sgk_sayi_temiz($alS('parca', $ekParca), 3);
        if ($parca !== '') $r['parca'] = $parca;
        $marka = $alS('marka', $ekMarka);
        if ($marka !== '') {
            $marka = tr_buyuk($marka);
            if (mb_strlen($marka) > 30) $marka = mb_substr($marka, 0, 30);
            if ($marka !== '') $r['marka'] = $marka;
        }
        if ($r !== []) $doluSatir = true;
        $s[] = $r;
    }
    if (!$doluSatir) $s = [];
    return ($b !== [] || $s !== []) ? ['b' => $b, 's' => $s] : null;
}

/**
 * Önceki fişin satır ek bilgilerini yeni fişin satırlarıyla SIRA yerine SATIR KİMLİĞİ üzerinden eşler.
 * Formdan ek_satir_id[] geldiyse doğrudan eski stok_fis_satirlar.id eşleşir (silinen düşer, yeri değişen kendi değerini taşır, yeni satır boş kalır).
 * Ham POST'ta ek_satir_id[] yoksa satırın ürün/lot/açıklama imzasıyla eşler (asla körü körüne dizi indisiyle değil).
 * @param list<array<string,mixed>> $oncekiEkS
 * @param list<array<string,mixed>> $oncekiSatirlar
 * @param list<array<string,mixed>> $yeniSatirlar
 * @return array<int,array<string,mixed>> yeni satır indisi → taşınacak eski ek alanlar (satir_id hariç)
 */
function sgk_onceki_satir_esle(array $oncekiEkS, array $oncekiSatirlar, array $yeniSatirlar, array $P): array
{
    if (!$oncekiEkS || !$yeniSatirlar) return [];

    // Önceki satır havuzu (yalnız dolu ek alanı olan satırlar)
    $oncekiById = [];
    foreach ($oncekiSatirlar as $oi => $os) {
        $oncekiById[(int)$os['id']] = $os;
    }
    $havuz = [];
    foreach ($oncekiEkS as $oi => $es) {
        if (!is_array($es)) continue;
        $deger = array_diff_key($es, ['satir_id' => 1]);
        if ($deger === []) continue;
        $oldId = (int)($es['satir_id'] ?? ($oncekiSatirlar[$oi]['id'] ?? 0));
        $meta = $oldId > 0 && isset($oncekiById[$oldId]) ? $oncekiById[$oldId] : ($oncekiSatirlar[$oi] ?? null);
        $havuz[] = ['old_id' => $oldId, 'meta' => $meta, 'deger' => $deger, 'kullanildi' => false];
    }
    if (!$havuz) return [];

    $eslesen = [];
    $ekSatirIdVar = array_key_exists('ek_satir_id', $P) && is_array($P['ek_satir_id']);
    if ($ekSatirIdVar) {
        $toplanan = stok_fis_satir_topla($P);
        $ekIdDizi = array_values($P['ek_satir_id']);
        foreach ($yeniSatirlar as $ni => $ys) {
            $origI = isset($toplanan[$ni]) ? (int)$toplanan[$ni]['i'] : -1;
            $kaynakId = $origI >= 0 ? (int)($ekIdDizi[$origI] ?? 0) : 0;
            if ($kaynakId <= 0) continue;
            foreach ($havuz as &$h) {
                if ($h['kullanildi'] || $h['old_id'] !== $kaynakId) continue;
                if ($h['meta'] !== null && (int)$h['meta']['kart_id'] !== (int)$ys['kart_id']) continue;
                $h['kullanildi'] = true;
                $eslesen[$ni] = $h['deger'];
                break;
            }
            unset($h);
        }
        return $eslesen;
    }

    // Ham POST (ek_satir_id[] gönderilmemiş): ürün + lot + açıklama + miktar/fiyat imzası ile eşle
    $imzaTam = static fn(array $s): string => (int)$s['kart_id'] . '|' . (string)($s['lot'] ?? '') . '|' . (string)($s['aciklama'] ?? '') . '|' . (string)$s['miktar'] . '|' . (string)($s['birim_fiyat'] ?? '');
    $imzaOrta = static fn(array $s): string => (int)$s['kart_id'] . '|' . (string)($s['lot'] ?? '') . '|' . (string)($s['aciklama'] ?? '');
    $imzaKart = static fn(array $s): string => (string)(int)$s['kart_id'];
    foreach ([$imzaTam, $imzaOrta, $imzaKart] as $imzaFn) {
        foreach ($yeniSatirlar as $ni => $ys) {
            if (isset($eslesen[$ni])) continue;
            $hedef = $imzaFn($ys);
            foreach ($havuz as &$h) {
                if ($h['kullanildi'] || $h['meta'] === null) continue;
                if ($imzaFn($h['meta']) === $hedef) {
                    $h['kullanildi'] = true;
                    $eslesen[$ni] = $h['deger'];
                    break;
                }
            }
            unset($h);
        }
    }
    return $eslesen;
}

/**
 * Fiş kaydedildikten ya da düzeltildikten sonra ek bilgi kaydını yazar (stok_kaydet.php çağırır).
 * - Yeni fişte SEBO kilitliyse hiçbir bağsız alanı sessizce yazmaz.
 * - Düzeltmede ($oncekiId > 0) önceki fişte kayıtlı kapalı alan bilgileri (plaka, vade, teslim yeri, parça vb.) ASLA silinmez; satır ekleri satırın kendi kimliğiyle yeni sürüme taşınır.
 */
function stok_giris_kayit_sonra(PDO $pdo, int $fisId, array $P, int $uid, int $oncekiId = 0): void
{
    if ($fisId <= 0 || !stok_giris_kayit_hazir($pdo)) return;
    $seboRef = sgk_fis_sebo_ref($pdo, $fisId);
    $onceki = $oncekiId > 0 ? sgk_oku($pdo, $oncekiId) : null;
    $oncekiIc = $onceki !== null ? $onceki['icerik'] : null;
    $kilitli = sgk_sebo_kilitli($pdo, $fisId) || ($oncekiId > 0 && sgk_sebo_kilitli($pdo, $oncekiId));
    $yeniFis = stok_fis_oku($pdo, $fisId);
    $yeniSatirlar = $yeniFis['satirlar'] ?? [];
    $oncekiFis = ($oncekiId > 0 && $oncekiIc !== null && $oncekiIc['s'] !== []) ? stok_fis_oku($pdo, $oncekiId) : null;
    $oncekiSatirlar = $oncekiFis['satirlar'] ?? [];
    $eslenenSatirlar = ($oncekiIc !== null && $oncekiIc['s'] !== [])
        ? sgk_onceki_satir_esle($oncekiIc['s'], $oncekiSatirlar, $yeniSatirlar, $P)
        : [];

    if ($kilitli) {
        // SEBO kilitliyken yeni fişte sessiz kayıt yok; düzeltmede önceden kayıtlı ek alanlar satır kimliğiyle korunarak yeni fis_id'ye taşınır.
        if ($oncekiIc === null || ($oncekiIc['b'] === [] && $eslenenSatirlar === [])) return;
        $s = [];
        $dolu = false;
        foreach ($yeniSatirlar as $ni => $ys) {
            $es = $eslenenSatirlar[$ni] ?? [];
            if ($es !== []) {
                $dolu = true;
                $es['satir_id'] = (int)$ys['id'];
            }
            $s[] = $es;
        }
        if (!$dolu) $s = [];
        if ($oncekiIc['b'] === [] && $s === []) return;
        $icerik = ['b' => $oncekiIc['b'], 's' => $s];
    } else {
        $gelen = sgk_post_coz($P);
        if ($gelen === null && $oncekiIc === null && $oncekiId <= 0) return;
        $icerik = $gelen ?? ['b' => [], 's' => []];
        // Yerel kipte bile kapalı/düzenlenemeyen bir alanda önceden kayıtlı değer varsa silinmesin
        if ($oncekiIc !== null) {
            foreach ($oncekiIc['b'] as $k => $v) {
                if (!isset(SGK_BASLIK_METIN[$k]) && !in_array($k, SGK_BASLIK_TARIH, true) && !array_key_exists($k, $icerik['b'])) {
                    $icerik['b'][$k] = $v;
                }
            }
            foreach ($eslenenSatirlar as $ni => $os) {
                foreach ($os as $sk => $sv) {
                    if (!in_array($sk, SGK_SATIR_ALANLAR, true) && !isset($icerik['s'][$ni][$sk])) {
                        $icerik['s'][$ni][$sk] = $sv;
                    }
                }
            }
        }
        if ($icerik['s'] !== []) {
            $dolu = false;
            $s = [];
            $n = max(count($yeniSatirlar), count($icerik['s']));
            for ($ni = 0; $ni < $n; $ni++) {
                $row = is_array($icerik['s'][$ni] ?? null) ? $icerik['s'][$ni] : [];
                if ($row !== []) {
                    $dolu = true;
                    if (isset($yeniSatirlar[$ni]['id'])) $row['satir_id'] = (int)$yeniSatirlar[$ni]['id'];
                }
                $s[] = $row;
            }
            $icerik['s'] = $dolu ? $s : [];
        }
    }

    $simdi = date('Y-m-d H:i:s');
    $json = json_encode($icerik, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    if ($onceki !== null && $seboRef !== null && (int)($onceki['sebo_ref'] ?? 0) === $seboRef) {
        $pdo->prepare('UPDATE stok_giris_kayitlari SET sebo_ref = NULL WHERE id = ?')->execute([(int)$onceki['id']]);
    }
    $st = $pdo->prepare('SELECT id FROM stok_giris_kayitlari WHERE fis_id = ? LIMIT 1');
    $st->execute([$fisId]);
    $varId = (int)$st->fetchColumn();
    if ($varId > 0) {
        $pdo->prepare("UPDATE stok_giris_kayitlari SET durum = 'aktif', onceki_id = ?, icerik = ?, updated_by = ?, updated_at = ? WHERE id = ?")
            ->execute([$oncekiId > 0 ? $oncekiId : null, $json, $uid, $simdi, $varId]);
        return;
    }
    $pdo->prepare("INSERT INTO stok_giris_kayitlari (fis_id, sebo_ref, onceki_id, durum, icerik, created_by, created_at, updated_by, updated_at) VALUES (?, ?, ?, 'aktif', ?, ?, ?, ?, ?)")
        ->execute([$fisId, $seboRef, $oncekiId > 0 ? $oncekiId : null, $json, $uid, $simdi, $uid, $simdi]);
}

/**
 * İkinci Sil: yalnız daha önce iptal edilmiş (durum='iptal') yerel stok giriş fişini listeden kaldırır.
 * stok_fisler ve stok_hareketler'e DOKUNMAZ; sebo_ref varsa onu da işaretler ki SEBO'da iptal duran fiş eşitlemede geri gelmesin.
 * Tarih öncesi / eşitleme dışı aynadaki fişlere burada erişilemez (fis_id yok).
 * @return array{ok:bool,hata:?string,id?:int,durum?:string,mesaj?:string}
 */
function stok_giris_kaldir(PDO $pdo, int $id, int $uid): array
{
    if ($id <= 0) return stok_hata('Geçersiz fiş.');
    if (!stok_giris_kayit_hazir($pdo)) return stok_hata('Ek bilgi tablosu henüz kurulmamış; yöneticiye bildirin.');
    $fis = stok_fis_oku($pdo, $id);
    if ($fis === null || $fis['tur'] !== 'giris' || !stok_fis_gorunur($fis)) return stok_hata('Fiş bulunamadı.');
    if ($fis['durum'] !== 'iptal') return stok_hata('Önce fişi iptal edin; ikinci Sil iptal edilmiş fişi listeden kaldırır.');
    $seboRef = sgk_fis_sebo_ref($pdo, $id);
    $simdi = date('Y-m-d H:i:s');
    $mevcut = sgk_oku($pdo, $id);
    if ($mevcut === null && $seboRef !== null) {
        $st = $pdo->prepare('SELECT * FROM stok_giris_kayitlari WHERE sebo_ref = ? LIMIT 1');
        $st->execute([$seboRef]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if ($r) $mevcut = $r;
    }
    if ($mevcut !== null) {
        $pdo->prepare("UPDATE stok_giris_kayitlari SET fis_id = ?, sebo_ref = COALESCE(sebo_ref, ?), durum = 'silindi', updated_by = ?, updated_at = ? WHERE id = ?")
            ->execute([$id, $seboRef, $uid, $simdi, (int)$mevcut['id']]);
    } else {
        $pdo->prepare("INSERT INTO stok_giris_kayitlari (fis_id, sebo_ref, onceki_id, durum, icerik, created_by, created_at, updated_by, updated_at) VALUES (?, ?, NULL, 'silindi', ?, ?, ?, ?, ?)")
            ->execute([$id, $seboRef, '{"b":{},"s":[]}', $uid, $simdi, $uid, $simdi]);
    }
    audit_log_event('delete', 'stok_giris', $id, ['fis_no' => $fis['fis_no'], 'sebo_ref' => $seboRef], ['durum' => 'silindi']);
    return ['ok' => true, 'hata' => null, 'id' => $id, 'durum' => 'silindi', 'mesaj' => 'Fiş listeden kaldırıldı'];
}
