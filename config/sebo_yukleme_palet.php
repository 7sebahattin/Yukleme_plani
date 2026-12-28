<?php
// =========================================================
// config/sebo_yukleme_palet.php — SEBO'daki araç yüklemesine palet ekleme / çıkarma, palet fişsiz satırlar (v763) ve yükleme iptali (v709, modül 'yukleme_palet'; include-only)
//
// Akış: sebo_yukleme_palet.php formu → sebo_ypl_kaydet: sebo_duzeltmeler satırı + sebo_sync_jobs işi → ajan (1.18.0+) SEBO'daki yüklemeyi
//   kilitleyip yazar (SeboYuklemePaletYazici) → sonuç → yükleme ve palet aynası SEBO'dan yeniden okununca ekranlar kendiliğinden güncellenir.
// Bizdeki kayda sonuç gelmeden dokunulmaz: yazılamazsa geri alınacak bir şey yoktur, neden ekranda görünür (sebo_ypl_durumu).
// Palet fişsiz satır (SEBO'da PALETFISI_REF = 0): eklenir, düzeltilir, silinir (ajan 1.35.0+). Satır bu arada SEBO'da değiştiyse yazılmaz, SEBO'daki kalır.
// Kurallar SEBO ile aynı: faturalı / iptal / silinmiş yükleme değişmez, yüklemede en az bir palet kalır, başka yüklemedeki palet eklenemez.
// Kilitler: yönetici anahtarı `duzeltme_acik` + hedef veritabanı adı · içerik izni ui.sebo.yukleme_palet (VARSAYILAN KAPALI) · SEBO kullanıcı eşlemesi.
// Test: php scripts/sebo_yukleme_palet_e2e_smoke.php
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

require_once __DIR__ . '/sebo_duzeltme_core.php';
require_once __DIR__ . '/sebo_yukleme_gonderim_core.php';
require_once __DIR__ . '/yerel_yukleme.php';

const SEBO_YPL_MODUL = 'yukleme_palet';
const SEBO_YPL_ASGARI_AJAN = '1.18.0';
const SEBO_YPL_OKUMA_SN = 900;   // yazılan değişikliğin aynaya gelmesi en çok bu kadar beklenir; sonra ekran kilitli kalmaz

/** Bu kullanıcı yükleme paletlerini değiştirebilir mi? (içerik izni VARSAYILAN KAPALI + yükleme düzenleme izni; yönetici her zaman) */
function sebo_ypl_can(): bool
{
    return function_exists('icerik_can') && icerik_can('sebo.yukleme_palet') && can('records.edit') && can('records.loading.edit');
}

/** Tablolar kurulu ve yönetici anahtarı açık mı? */
function sebo_ypl_acik(PDO $pdo): bool
{
    if (!sebo_yukleme_hazir($pdo) || !sebo_palet_hazir($pdo) || !sebo_duzeltme_hazir($pdo)) return false;
    $a = sebo_gonderim_ayar($pdo);
    return $a['duzeltme_acik'] === '1' && $a['hedef_db'] !== '';
}

/** @return array<string,mixed>|null yükleme başlığı (SEBO aynası) */
function sebo_ypl_baslik(PDO $pdo, int $ref): ?array
{
    $st = $pdo->prepare('SELECT * FROM sebo_yukleme_fisleri WHERE sebo_ref = ?');
    $st->execute([$ref]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** Yükleme değişikliğe neden kapalı? '' = açık. */
function sebo_ypl_kapali(array $b): string
{
    if ((int)($b['silindi'] ?? 0) === 1) return 'Bu araç yüklemesi SEBO\'da silinmiş.';
    if ((int)($b['iptal'] ?? 0) === 1) return 'Bu araç yüklemesi SEBO\'da iptal edilmiş.';
    if ((int)($b['ftr_ref'] ?? 0) > 0) return 'Bu yüklemenin SEBO\'da ihracat faturası var; paletleri değiştirilemez, iptal edilemez.';
    return '';
}

/** Yüklemedeki satırlar (SEBO aynası), sıra no'ya göre. @return list<array<string,mixed>> */
function sebo_ypl_satirlar(PDO $pdo, int $ref): array
{
    $st = $pdo->prepare('SELECT * FROM sebo_yukleme_detaylari WHERE belge_ref = ? ORDER BY satir_no, sebo_ref');
    $st->execute([$ref]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** Başka işlerin tuttuğu palet fişleri → neden. @param list<int> $refler @return array<int,string> */
function sebo_ypl_mesgul(PDO $pdo, array $refler): array
{
    if (!$refler) return [];
    $o = [];
    foreach (array_chunk($refler, 500) as $parca) {
        $in = implode(', ', array_fill(0, count($parca), '?'));
        foreach (sebo_duzeltme_acik_satirlar($pdo, 'palet_duzelt', $parca) as $r) $o[(int)$r['hedef_ref']] = 'fişteki değişiklik SEBO\'ya yazılıyor';
        if (function_exists('sebo_pe_hazir') && sebo_pe_hazir($pdo)) {
            $st = $pdo->prepare("SELECT sebo_ref FROM sebo_palet_bag WHERE sebo_ref IN ($in) AND durum = 'gonderimde'");
            $st->execute($parca);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $x) $o[(int)$x] ??= 'fişteki değişiklik SEBO\'ya yazılıyor';
            if (function_exists('yy_hazir') && yy_hazir($pdo)) {   // bizde açılmış, SEBO'da olmayan yüklemenin paleti
                $st = $pdo->prepare('SELECT b.sebo_ref FROM sebo_palet_bag b JOIN `' . YY_PALET . "` y ON y.palet_record_id = b.loading_record_id WHERE b.sebo_ref IN ($in)");
                $st->execute($parca);
                foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $x) $o[(int)$x] ??= 'bizde açılmış başka bir yüklemede';
            }
        }
    }
    $st = $pdo->prepare('SELECT DISTINCT d.hedef_ref FROM sebo_duzeltmeler d WHERE d.modul = ? AND d.durum IN (?, ?, ?)');
    $st->execute([SEBO_YPL_MODUL, SeboKayitDurumu::GONDERIM_BEKLIYOR, SeboKayitDurumu::GONDERILIYOR, SeboKayitDurumu::GONDERIM_HATASI]);
    foreach (sebo_duzeltme_acik_satirlar($pdo, SEBO_YPL_MODUL, array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN))) as $r) {
        foreach ($r['yuk']['eklenen'] ?? [] as $d) if (in_array((int)$d['paletfisi_ref'], $refler, true)) $o[(int)$d['paletfisi_ref']] = 'başka bir yüklemeye ekleniyor';
    }
    return $o;
}

/**
 * Palet fişsiz satır penceresinin kartları (SEBO kartı, bizdeki adıyla): ürün · kasa cinsi · palet tipi. Pasif / silinmiş kart yalnız satırda kullanılıyorsa gelir.
 * @param list<array<string,mixed>> $satirlar @return array{stok:array<int,array{ad:string,kg:string}>,ambalaj:array<int,array{ad:string,kg:string}>,palet:array<int,array{ad:string,kg:string}>}
 */
function sebo_ypl_kartlar(PDO $pdo, array $satirlar): array
{
    $o = [];
    foreach (['stok', 'ambalaj', 'palet'] as $tur) {
        $var = array_flip(array_map(static fn(array $s): int => (int)($s[$tur . '_ref'] ?? 0), $satirlar));
        $st = $pdo->prepare('SELECT sebo_ref, kod, ad, tip, pasif, silindi, agirlik FROM sebo_kartlar WHERE tur = ? AND sebo_ref > 0');
        $st->execute([$tur]);
        $l = [];
        $kartlar = $st->fetchAll(PDO::FETCH_ASSOC);
        $ad = sebo_palet_kart_cozum($pdo, $kartlar, [[$tur, 'sebo_ref']])[$tur] ?? [];   // eşleşen kartımızın adı (ekrandaki tablolarla aynı)
        foreach ($kartlar as $r) {
            $ref = (int)$r['sebo_ref'];
            if (!isset($var[$ref]) && ((int)$r['pasif'] === 1 || (int)$r['silindi'] === 1 || ($tur === 'stok' && $r['tip'] !== null && (int)$r['tip'] !== 1))) continue;   // stok: yalnız ürün kartları (SEBO TIP_REF 1)
            $l[$ref] = ['ad' => (string)($ad[(string)$ref]['eslesen'] ?? '') !== '' ? (string)$ad[(string)$ref]['eslesen'] : (trim((string)$r['ad']) !== '' ? trim((string)$r['ad']) : (string)$r['kod']), 'kg' => number_format((float)($r['agirlik'] ?? 0), 4, '.', '')];
        }
        foreach (array_keys($var) as $ref) if ($ref > 0 && !isset($l[$ref])) $l[$ref] = ['ad' => '#' . $ref, 'kg' => '0.0000'];   // aynada kartı olmayan satır da boşalmasın
        uasort($l, static fn(array $a, array $b): int => strcmp(sebo_fold($a['ad']), sebo_fold($b['ad'])));
        $o[$tur] = $l;
    }
    return $o;
}

/** Aynadaki palet fişsiz satırın yük alanları (sebo_fissiz_satir_dogrula biçimi; sayılar SEBO'daki gibi). */
function sebo_ypl_fissiz_deger(array $s): array
{
    return array_intersect_key($s, SEBO_FISSIZ_ALANLAR);
}

/**
 * Formdan gelen palet fişsiz satır değişiklikleri → yük. Değişmeyen satır atlanır. Kasa / palet darası kart yeniden seçilmedikçe SEBO'daki değerde kalır.
 * @param array<mixed> $istek [[islem, ref, satir_no, stok_ref, ambalaj_ref, palet_ref, adet, darali, dara, aciklama], …] @param list<array<string,mixed>> $satirlar yüklemenin aynadaki satırları
 * @return list<array<string,mixed>> @throws InvalidArgumentException
 */
function sebo_ypl_fissiz_hazirla(PDO $pdo, array $istek, array $satirlar): array
{
    if (!$istek) return [];
    if (count($istek) > SEBO_YUKLEME_SINIR['detay_azami']) throw new InvalidArgumentException('Bir seferde en çok ' . SEBO_YUKLEME_SINIR['detay_azami'] . ' satır değiştirilebilir.');
    $var = [];
    foreach ($satirlar as $s) if ((int)($s['paletfisi_ref'] ?? 0) === 0) $var[(int)$s['sebo_ref']] = $s;
    $kart = sebo_ypl_kartlar($pdo, $satirlar);
    $o = []; $gorulen = [];
    foreach (array_values($istek) as $i => $f) {
        if (!is_array($f)) throw new InvalidArgumentException('Palet fişsiz satır bozuk.');
        $islem = (string)(is_scalar($f['islem'] ?? null) ? $f['islem'] : '');
        $sayi = static function (string $k) use ($f): int {
            $v = $f[$k] ?? '';
            if (!is_scalar($v) || !preg_match('/^\d{0,9}$/', trim((string)$v))) throw new InvalidArgumentException('Palet fişsiz satırda sayılar tam sayı olmalı (SEBO tam kg ister).');
            return (int)trim((string)$v);
        };
        $ref = $sayi('ref');
        $s = $var[$ref] ?? null;
        if (!in_array($islem, ['ekle', 'duzelt', 'sil'], true) || ($islem === 'ekle') !== ($ref === 0) || isset($gorulen[$ref])) throw new InvalidArgumentException('Palet fişsiz satır bozuk.');
        if ($islem !== 'ekle' && $s === null) throw new InvalidArgumentException('Değiştirdiğiniz satır artık bu yüklemede değil. Sayfayı yenileyin.');
        if ($ref > 0) $gorulen[$ref] = true;
        $eski = $s === null ? null : sebo_ypl_fissiz_deger($s);
        if ($islem === 'sil') { $o[] = ['islem' => 'sil', 'ref' => $ref, 'eski' => $eski, 'yeni' => null]; continue; }
        $no = $sayi('satir_no');
        $ad = 'Palet ' . ($no > 0 ? $no : 'fişsiz satır ' . ($i + 1));
        $y = ['satir_no' => $no, 'adet' => $sayi('adet'), 'darali' => $sayi('darali'), 'dara' => $sayi('dara'),
            'aciklama' => tr_buyuk(trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', is_scalar($f['aciklama'] ?? '') ? (string)($f['aciklama'] ?? '') : '') ?? ''))];
        if ($eski !== null && trim((string)$eski['aciklama']) === trim((string)($f['aciklama'] ?? ''))) $y['aciklama'] = trim((string)$eski['aciklama']);   // dokunulmayan metin olduğu gibi kalır
        foreach (['stok' => 'ürün', 'ambalaj' => 'kasa cinsi', 'palet' => 'palet tipi'] as $tur => $etiket) {
            $k = $sayi($tur . '_ref');
            $ayni = $eski !== null && (int)$eski[$tur . '_ref'] === $k;
            if ($k > 0 && !$ayni && !isset($kart[$tur][$k])) throw new InvalidArgumentException("$ad: $etiket kartı SEBO'da yok ya da pasif.");
            $y[$tur . '_ref'] = $k;
            if ($tur !== 'stok') $y[$tur === 'palet' ? 'plt_dara' : 'amb_dara'] = number_format((float)($ayni ? $eski[$tur === 'palet' ? 'plt_dara' : 'amb_dara'] : ($kart[$tur][$k]['kg'] ?? 0)), 4, '.', '');
        }
        if ($y['stok_ref'] === 0) throw new InvalidArgumentException("$ad: ürün seçilmeli.");
        $y = sebo_fissiz_satir_dogrula($y, $ad);
        if ($eski !== null && sebo_fissiz_ayni($eski, $y)) continue;
        $o[] = ['islem' => $islem, 'ref' => $ref, 'eski' => $eski, 'yeni' => $y];
    }
    return $o;
}

/**
 * Değişikliği kuyruğa koyar. $fissiz = palet fişsiz satır istekleri (sebo_ypl_fissiz_hazirla). $cikan / $eklenen = palet fişi SEBO REF'leri; $islem 'iptal' ise ikisi de boş.
 * @param list<int> $cikan @param list<int> $eklenen @throws InvalidArgumentException kullanıcıya gösterilecek neden
 */
function sebo_ypl_kaydet(PDO $pdo, int $ref, string $islem, array $cikan, array $eklenen, int $uid, array $fissiz = []): int
{
    if (!sebo_ypl_acik($pdo)) throw new InvalidArgumentException('SEBO\'ya yazma kapalı (yönetici: SEBO Gönderim › Ayarlar).');
    $kul = sebo_gonderim_kullanici($pdo, $uid);
    if ($kul === null) throw new InvalidArgumentException('Kullanıcınızın SEBO karşılığı yok (SEBO Eşleme › Kullanıcı sekmesinde eşleyin).');
    $cikan = array_values(array_unique($cikan)); $eklenen = array_values(array_unique($eklenen));
    $simdi = date('Y-m-d H:i:s');
    $pdo->beginTransaction();
    try {
        // Aynı anda kaydedenler sıraya girsin: yeni yükleme gönderimi de aynı satırı kilitler (sebo_yukleme_gonderim_gonder).
        $pdo->prepare('UPDATE sebo_gonderim_ayar SET deger = deger WHERE anahtar = ?')->execute(['yukleme_acik']);
        $b = sebo_ypl_baslik($pdo, $ref);
        if ($b === null) throw new InvalidArgumentException('Araç yüklemesi bulunamadı.');
        if (($n = sebo_ypl_kapali($b)) !== '') throw new InvalidArgumentException($n);
        if (sebo_ypl_bekleyen($pdo, $ref) !== null) throw new InvalidArgumentException('Bu yüklemenin önceki değişikliği henüz tamamlanmadı; bitince yeniden deneyin.');
        $h = []; $detay = []; $fz = []; $fzOnce = 0;
        if ($islem !== 'iptal') {
            $satirlar = sebo_ypl_satirlar($pdo, $ref);
            $var = array_map(static fn(array $s): int => (int)($s['paletfisi_ref'] ?? 0), $satirlar);
            $fz = sebo_ypl_fissiz_hazirla($pdo, $fissiz, $satirlar);
            $fzOnce = count(array_filter($var, static fn(int $x): bool => $x === 0));
            if ($fz && sebo_gonderim_ajan_eski($pdo, SEBO_FISSIZ_AJAN)) throw new InvalidArgumentException('Palet fişsiz satırların SEBO\'ya yazılması için köprü programı ' . SEBO_FISSIZ_AJAN . ' ya da üstü olmalı (yönetici: SEBO Eşleme › Köprü).');
            if (!$cikan && !$eklenen && !$fz) throw new InvalidArgumentException('Değişen palet yok.');
            if (array_diff($cikan, $var)) throw new InvalidArgumentException('Çıkarmak istediğiniz paletlerden biri artık bu yüklemede değil. Sayfayı yenileyin.');
            if (count(array_filter($var, static fn(int $x): bool => !in_array($x, $cikan, true))) + count($eklenen) + array_sum(array_map(static fn(array $x): int => ['ekle' => 1, 'sil' => -1][$x['islem']] ?? 0, $fz)) < 1) throw new InvalidArgumentException('Yüklemede en az bir palet kalmalı. Hepsini çıkarmak için yüklemeyi iptal edin.');
            $detay = sebo_yukleme_detay_hazirla($pdo, $eklenen, 0, $h);
            foreach (sebo_ypl_mesgul($pdo, $eklenen) as $x => $neden) $h[] = 'Palet fişi ' . (int)(sebo_yukleme_palet_ozetleri($pdo, [$x])[$x]['belge_no'] ?? $x) . ": $neden.";
            if ($h) throw new InvalidArgumentException(implode(' ', array_values(array_unique($h))));
        }
        $yuk = sebo_duzeltme_yuk_dogrula(SEBO_YPL_MODUL, ['islem' => $islem, 'hedef_ref' => $ref, 'belge_no' => (int)$b['belge_no'], 'user_name' => $kul, 'cikan' => $cikan, 'eklenen' => $detay, 'fissiz' => $fz, 'fissiz_once' => $fzOnce]);
        $pdo->prepare('INSERT INTO sebo_duzeltmeler (modul, hedef_ref, durum, gonderim_no, gonderim_yuku, gonderen_id, gonderim_zamani, created_at) VALUES (?, ?, ?, 1, ?, ?, ?, ?)')
            ->execute([SEBO_YPL_MODUL, $ref, SeboKayitDurumu::GONDERIM_BEKLIYOR, json_encode($yuk, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $uid ?: null, $simdi, $simdi]);
        $id = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO sebo_sync_jobs (yon, modul, yerel_id, idempotency, durum, deneme, isteyen_user_id, olusturma, guncelleme) VALUES (?, ?, ?, ?, ?, 0, ?, ?, ?)')
            ->execute([SeboYon::GONDERIM, SEBO_YPL_MODUL, $id, sebo_idempotency_anahtari(SEBO_YPL_MODUL, $id, $yuk), SeboIsDurumu::KUYRUKTA, $uid ?: null, $simdi, $simdi]);
        $pdo->prepare('UPDATE sebo_duzeltmeler SET son_is_id = ? WHERE id = ?')->execute([(int)$pdo->lastInsertId(), $id]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    if (function_exists('audit_log_event')) audit_log_event('sebo_duzelt', 'sebo_duzeltme', $id, null, ['tur' => SEBO_YPL_MODUL, 'islem' => $islem, 'sebo_ref' => $ref, 'cikan' => $cikan, 'eklenen' => $eklenen]
        + ($fz ? ['fissiz' => array_map(static fn(array $x): array => ['islem' => $x['islem'], 'ref' => $x['ref']] + ($x['yeni'] === null ? [] : array_intersect_key($x['yeni'], ['satir_no' => 1, 'adet' => 1, 'darali' => 1, 'dara' => 1])), $fz)] : []));
    return $id;
}

/** Köprünün henüz almadığı değişikliği geri çeker. @return bool geri alındı mı */
function sebo_ypl_geri_al(PDO $pdo, int $ref): bool
{
    $r = sebo_duzeltme_acik_satirlar($pdo, SEBO_YPL_MODUL, [$ref])[0] ?? null;
    if ($r === null) return false;
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('UPDATE sebo_sync_jobs SET durum = ?, guncelleme = ? WHERE id = ? AND durum IN (?, ?)');
        $st->execute([SeboIsDurumu::IPTAL, date('Y-m-d H:i:s'), (int)$r['son_is_id'], SeboIsDurumu::KUYRUKTA, SeboIsDurumu::TEKRAR_DENE]);
        if ($st->rowCount() !== 1 || !sebo_gonderim_durum_yaz($pdo, (int)$r['id'], [(string)$r['durum'], SeboKayitDurumu::YEREL_TASLAK], ['son_mesaj' => 'Kullanıcı geri aldı.'], SEBO_YPL_MODUL)) { $pdo->rollBack(); return false; }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    if (function_exists('audit_log_event')) audit_log_event('sebo_duzelt_geri_al', 'sebo_duzeltme', (int)$r['id'], null, ['tur' => SEBO_YPL_MODUL, 'sebo_ref' => $ref]);
    return true;
}

/** SEBO aynası istenen hâlde mi? (hata uyarısı gereksizleşti mi) */
function sebo_ypl_aynada(PDO $pdo, int $ref, array $yuk): bool
{
    $b = sebo_ypl_baslik($pdo, $ref);
    if ($b === null || (int)$b['silindi'] === 1 || (int)$b['iptal'] === 1) return true;
    if ($yuk['islem'] === 'iptal') return false;
    $satirlar = sebo_ypl_satirlar($pdo, $ref);
    $var = array_map(static fn(array $s): int => (int)($s['paletfisi_ref'] ?? 0), $satirlar);
    if (sebo_fissiz_farklar($yuk, array_map(static fn(array $s): array => ['REF' => $s['sebo_ref']] + array_change_key_case($s, CASE_UPPER), $satirlar))) return false;
    return !array_intersect($yuk['cikan'], $var) && !array_diff(array_column($yuk['eklenen'], 'paletfisi_ref'), $var);
}

/** Bu yüklemenin tamamlanmamış değişikliği: 'kuyrukta' (geri alınabilir) · 'yaziliyor' · 'okunuyor' (yazıldı, SEBO'dan geri okunuyor). @return array{asama:string,yuk:array<string,mixed>}|null */
function sebo_ypl_bekleyen(PDO $pdo, int $ref): ?array
{
    $r = sebo_duzeltme_acik_satirlar($pdo, SEBO_YPL_MODUL, [$ref])[0] ?? null;
    if ($r !== null) return ['asama' => $r['durum'] === SeboKayitDurumu::GONDERILIYOR ? 'yaziliyor' : 'kuyrukta', 'yuk' => $r['yuk']];
    if ((string)(sebo_ypl_baslik($pdo, $ref)['ozet_hash'] ?? '-') !== '') return null;   // yazdıktan sonra SEBO'dan okundu (sebo_duzeltme_aynaya_isle özeti boşaltır)
    $st = $pdo->prepare('SELECT gonderim_yuku FROM sebo_duzeltmeler WHERE modul = ? AND hedef_ref = ? AND durum = ? AND esitlenme_zamani >= ? ORDER BY id DESC LIMIT 1');
    $st->execute([SEBO_YPL_MODUL, $ref, SeboKayitDurumu::ESITLENDI, date('Y-m-d H:i:s', time() - SEBO_YPL_OKUMA_SN)]);
    $y = json_decode((string)$st->fetchColumn(), true);
    return is_array($y) ? ['asama' => 'okunuyor', 'yuk' => $y] : null;
}

/** Ekranda gösterilecek durum; null = söylenecek bir şey yok. id = "Tamam" ile kapatılabilen uyarı. @return array{tur:string,metin:string,asama?:string,id?:int}|null */
function sebo_ypl_durumu(PDO $pdo, int $ref): ?array
{
    if (!sebo_duzeltme_hazir($pdo) || !sebo_yukleme_hazir($pdo)) return null;
    $ne = static function (array $y): string {
        if ($y['islem'] === 'iptal') return 'Yükleme iptali';
        $p = [];
        if ($y['eklenen']) $p[] = count($y['eklenen']) . ' palet ekleme';
        if ($y['cikan']) $p[] = count($y['cikan']) . ' palet çıkarma';
        $s = array_count_values(array_column($y['fissiz'] ?? [], 'islem'));
        foreach (['ekle' => 'ekleme', 'duzelt' => 'düzeltme', 'sil' => 'silme'] as $k => $e) if (!empty($s[$k])) $p[] = "{$s[$k]} fişsiz palet $e";
        return implode(', ', $p);
    };
    if (($b = sebo_ypl_bekleyen($pdo, $ref)) !== null) {
        $s = trim((string)$pdo->query('SELECT ajan_surum FROM sebo_kopru WHERE id = 1')->fetchColumn());
        if ($b['asama'] === 'kuyrukta' && $s !== '' && version_compare($s, SEBO_YPL_ASGARI_AJAN, '<')) {
            return ['tur' => 'error', 'asama' => $b['asama'], 'metin' => $ne($b['yuk']) . ' SEBO\'ya yazılamıyor: köprü programı eski. Yönetici SEBO Eşleme › Köprü sekmesinden yeni paketi (' . SEBO_YPL_ASGARI_AJAN . ') kurunca kendiliğinden yazılır.'];
        }
        return ['tur' => 'info', 'asama' => $b['asama'], 'metin' => $ne($b['yuk']) . ($b['asama'] === 'okunuyor'
            ? ' SEBO\'ya yazıldı. Liste birkaç saniye içinde güncellenir.' : ' SEBO\'ya yazılmayı bekliyor. Köprü programı açıksa birkaç saniye sürer.')];
    }
    $st = $pdo->prepare('SELECT * FROM sebo_duzeltmeler WHERE modul = ? AND hedef_ref = ? AND durum <> ? ORDER BY id DESC LIMIT 1');
    $st->execute([SEBO_YPL_MODUL, $ref, SeboKayitDurumu::YEREL_TASLAK]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r || !in_array($r['durum'], [SeboKayitDurumu::GONDERIM_HATASI, SeboKayitDurumu::INCELEME_GEREKLI], true)) return null;
    $y = json_decode((string)$r['gonderim_yuku'], true);
    if (!is_array($y) || sebo_ypl_aynada($pdo, $ref, $y)) return null;   // SEBO artık istenen hâlde
    return ['tur' => 'error', 'id' => (int)$r['id'], 'metin' => $ne($y) . ($r['durum'] === SeboKayitDurumu::INCELEME_GEREKLI
        ? ' SEBO\'ya gönderildi ama SEBO\'da farklı görünüyor; SEBO\'dan kontrol edin. ' : ' SEBO\'ya işlenmedi; yükleme SEBO\'daki hâliyle duruyor. Neden: ') . $r['son_mesaj']];
}
