<?php
// =========================================================
// config/sebo_fatura_yaz.php — İhracat ve Maliyet'ten SEBO'ya fatura YAZMA (yeni fatura + iptal).
//   Ayrı bir gönder düğmesi yoktur: taslak KAYDEDİLİNCE fatura kendiliğinden SEBO'ya yazılır (sfy_kaydedince; v762). Yazılamıyorsa kayıt bizde durur, nedeni taslakta görünür (sfy_engel).
//   Yalnız kuyruğa koyar (sebo_duzeltmeler, modül 'ihracat_fatura'); SEBO'ya köprü ajanı yazar. Düzeltme taslağı (sebo_ref > 0) aynı faturanın üzerine yazılır.
//   Kapı: ayar 'ihracat_fatura_oto' + düzeltme anahtarı + hedef_db (VARSAYILAN KAPALI) ve içerik ui.sebo.fatura_yaz.
//   Taslak durumu: taslak → gidiyor → gonderildi (sebo_ref = SEBO faturası). Hata: yeniden 'taslak', neden açıklamada değil kuyrukta.
// =========================================================
declare(strict_types=1);

const SFY_MODUL = 'ihracat_fatura';

/** Bizden SEBO'ya fatura yazma açık mı? */
function sfy_acik(PDO $pdo): bool
{
    sebo_oto_cekirdekleri_yukle();
    if (!sebo_duzeltme_hazir($pdo)) return false;
    $a = sebo_gonderim_ayar($pdo);
    return $a['ihracat_fatura_oto'] === '1' && $a['duzeltme_acik'] === '1' && $a['hedef_db'] !== '';
}

function sfy_can(): bool { return function_exists('icerik_can') && icerik_can('sebo.fatura_yaz'); }

/** @return string SEBO kullanıcı adı @throws InvalidArgumentException */
function sfy_yazan(PDO $pdo, int $uid): string
{
    if (!sfy_can()) throw new InvalidArgumentException('SEBO\'ya fatura yazma izniniz yok.');
    if (!sfy_acik($pdo)) throw new InvalidArgumentException('SEBO\'ya fatura yazma kapalı.');
    $kul = sebo_gonderim_kullanici($pdo, $uid);
    if ($kul === null) throw new InvalidArgumentException('Kullanıcınızın SEBO karşılığı yok (SEBO Eşleme › Kullanıcı sekmesinde eşleyin).');
    return $kul;
}

/** Bu fatura / taslak için açık ya da son kuyruk işi. */
function sfy_son_is(PDO $pdo, int $hedef): ?array
{
    if (!sebo_duzeltme_hazir($pdo)) return null;
    $st = $pdo->prepare('SELECT * FROM sebo_duzeltmeler WHERE modul = ? AND hedef_ref = ? ORDER BY id DESC LIMIT 1');
    $st->execute([SFY_MODUL, $hedef]);
    return $st->fetchAll(PDO::FETCH_ASSOC)[0] ?? null;
}

/** KDV oranı: taslakta yazılan (düzeltmede faturanınki), yoksa 0; ekrandaki im_taslak_kdv() ile aynı. */
function sfy_kdv_orani(PDO $pdo, array $b): int
{
    return (int)round(im_taslak_kdv_orani($pdo, $b) ?? 0.0);
}

/** Taslaktan SEBO yükü (SEBO kuralları: docs/SEBO_IHRACAT_FATURA.md). @throws InvalidArgumentException */
function sfy_yuk(PDO $pdo, int $taslakId, string $kul): array
{
    $t = sfh_taslak_getir($pdo, $taslakId);
    if ($t === null) throw new InvalidArgumentException('Taslak bulunamadı.');
    $b = $t['taslak'];
    if ($b['durum'] !== 'taslak') throw new InvalidArgumentException('Bu taslak zaten gönderilmiş.');
    if (count($t['yuklemeler']) > 1) throw new InvalidArgumentException('Birden çok yüklemeli fatura şimdilik SEBO\'ya gönderilemiyor.');   // yazıcı tek yükleme bağlar
    $ftr = (int)($b['sebo_ref'] ?? 0);   // > 0: SEBO'daki faturanın düzeltmesi
    $yd = sfh_taslak_yukleme_durumu($pdo, $b);
    if ($yd['yok']) throw new InvalidArgumentException('Araç yüklemesi SEBO\'da yok ya da iptal edilmiş.');
    if ($ftr <= 0 && $yd['fatura_ref'] !== null) throw new InvalidArgumentException('Bu araç yüklemesinin faturası SEBO\'da zaten kesilmiş.');
    $seboF = null;
    if ($ftr > 0) {
        $st = $pdo->prepare('SELECT * FROM sebo_ihracat_faturalari WHERE sebo_ref = ? AND silindi = 0 AND iptal = 0');
        $st->execute([$ftr]);
        $seboF = $st->fetchAll(PDO::FETCH_ASSOC)[0] ?? null;
        if ($seboF === null) throw new InvalidArgumentException('Fatura SEBO\'da yok ya da iptal edilmiş.');
        if ((string)$seboF['degisme'] > (string)$b['created_at']) throw new InvalidArgumentException('Fatura taslak açıldıktan sonra SEBO\'da değişti; taslağı silip faturadan yeniden "Düzenle" deyin.');
    }
    if ($ftr <= 0 && $yd['degisti']) throw new InvalidArgumentException('Araç yüklemesi taslaktan sonra değişti; önce "Yüklemeden yeniden hesapla" deyin.');
    $oz = sfh_ozet($b, $t['satirlar'], $t['maliyet']);
    if ($oz['eksik_satis'] > 0) throw new InvalidArgumentException('Satış fiyatı girilmemiş satır var.');
    if ((float)($b['dov_kuru'] ?? 0) <= 0 || (int)($b['dov_ref'] ?? 0) <= 0) throw new InvalidArgumentException('Döviz ve kur dolu olmalı.');
    $dovKodu = trim((string)($b['dov_kodu'] ?? '')) !== '' ? trim((string)$b['dov_kodu']) : sfh_doviz_kodu($pdo, (int)$b['dov_ref']);
    if ($dovKodu !== 'TL' && abs((float)$b['dov_kuru'] - 1.0) < 1e-9) {
        throw new InvalidArgumentException('Dövizli faturada kur 1 olamaz; güncel kuru yazın.');
    }
    if ((int)($b['cari_ref'] ?? 0) <= 0) throw new InvalidArgumentException('Cari boş.');
    $yk = sfh_yukleme_oku($pdo, (int)$b['yukleme_ref']);
    if ((int)($yk['baslik']['sube_ref'] ?? 0) <= 0) throw new InvalidArgumentException('Araç yüklemesinin şubesi boş.');
    if (mb_strlen((string)$b['aciklama']) > 100) throw new InvalidArgumentException('Açıklama SEBO\'da en çok 100 karakter olabilir; kısaltıp kaydedin.');
    $kur = (float)$b['dov_kuru'];
    $n = static fn(mixed $v): string => number_format((float)$v, 4, '.', '');
    $paletler = [];
    foreach ($yk['detay'] as $d) {
        $p = (int)($d['palet_ref'] ?? 0);
        if ($p > 0) $paletler[(int)$d['stok_ref'] . '|' . max(0, (int)($d['ambalaj_ref'] ?? 0))][$p] = true;
    }
    $mal = array_values(array_filter($t['maliyet'], static fn(array $m): bool => $ftr > 0 || $m['grubu'] !== 'E'));
    $top = static function (callable $f) use ($mal): float { return array_sum(array_map(static fn(array $m): float => (float)$m['tutar'], array_filter($mal, $f))); };
    $urunSafi = [];
    foreach ($t['satirlar'] as $s) $urunSafi[(int)$s['stok_ref']] = ($urunSafi[(int)$s['stok_ref']] ?? 0.0) + (float)$s['safi'];
    $toplamSafi = array_sum($urunSafi);
    $d = $top(static fn(array $m): bool => $m['grubu'] === 'D');
    $satirlar = [];
    foreach ($t['satirlar'] as $s) {
        $u = (int)$s['stok_ref']; $amb = (int)$s['ambalaj_ref']; $safi = (float)$s['safi'];
        $pl = array_keys($paletler[$u . '|' . $amb] ?? []);
        sort($pl);
        // Kg başı maliyet (SEBO): ürünün A'sı + (satır ambalajının B'si + satırın palet tanımlarının C'si) ÷ satır safi + D ÷ toplam safi; döviz.
        $a = $urunSafi[$u] > 0 ? $top(static fn(array $m): bool => $m['grubu'] === 'A' && (int)$m['urun_ref'] === $u) / $urunSafi[$u] : 0.0;
        $e = $urunSafi[$u] > 0 ? $top(static fn(array $m): bool => $m['grubu'] === 'E' && (int)$m['urun_ref'] === $u) / $urunSafi[$u] : 0.0;
        $bc = $safi > 0 ? ($top(static fn(array $m): bool => $m['grubu'] === 'B' && (int)$m['urun_ref'] === $u && (int)$m['tanim_ref'] === $amb)
            + $top(static fn(array $m): bool => $m['grubu'] === 'C' && (int)$m['urun_ref'] === $u && in_array((int)$m['tanim_ref'], $pl, true))) / $safi : 0.0;
        $satirlar[] = ['stok_ref' => $u, 'ambalaj_ref' => $amb, 'palet' => $n($s['palet']), 'adet' => $n($s['adet']), 'darali' => $n($s['darali']), 'dara' => $n($s['dara']),
            'safi' => $n($safi), 'fire' => $n($s['fire']), 'net' => $n($s['net']), 'fiyat' => $n($s['fiyat']), 'tutar' => $n($s['tutar']),
            'maliyet_fiyat' => $n(($a + $e + $bc + ($toplamSafi > 0 ? $d / $toplamSafi : 0.0)) / $kur),
            'palet_refleri' => implode('|', array_map(static fn(int $p): string => $p . ';' . (int)$s['palet'], $pl))];
    }
    $a = sebo_gonderim_ayar($pdo);
    if ($ftr > 0) {
        return ['islem' => 'duzelt', 'hedef_ref' => $ftr, 'user_name' => $kul, 'user_act' => 'Degişti', 'cari_ref' => (int)$seboF['cari_ref'],
            'eski' => sfy_eski($pdo, $seboF),
            'fis' => ['tarih' => substr((string)$b['tarih'], 0, 10), 'dov_kuru' => $n($kur), 'aciklama' => (string)$b['aciklama']],
            'satirlar' => $satirlar,
            'maliyet' => array_map(static fn(array $m): array => ['grubu' => (string)$m['grubu'], 'tanim_ref' => (int)$m['tanim_ref'], 'stok_ref' => (int)$m['stok_ref'], 'urun_ref' => (int)$m['urun_ref'],
                'miktar' => $n($m['miktar']), 'fiyat' => $n($m['fiyat']), 'tutar' => $n($m['tutar'])], $mal)];
    }
    return ['islem' => 'ekle', 'hedef_ref' => -$taslakId, 'user_name' => $kul, 'user_act' => $a['user_act'],
        'fis' => ['tarih' => substr((string)$b['tarih'], 0, 10), 'cari_ref' => (int)$b['cari_ref'], 'sube_ref' => (int)$yk['baslik']['sube_ref'], 'yukleme_ref' => (int)$b['yukleme_ref'],
            'dov_ref' => (int)$b['dov_ref'], 'dov_kuru' => $n($kur), 'kdv_orani' => sfy_kdv_orani($pdo, $b), 'aciklama' => (string)$b['aciklama']],
        'satirlar' => $satirlar,
        'maliyet' => array_map(static fn(array $m): array => ['grubu' => (string)$m['grubu'], 'tanim_ref' => (int)$m['tanim_ref'], 'stok_ref' => (int)$m['stok_ref'], 'urun_ref' => (int)$m['urun_ref'],
            'miktar' => $n($m['miktar']), 'fiyat' => $n($m['fiyat']), 'tutar' => $n($m['tutar']), 'hesaplanan_fiyat' => $n(max(0.0, (float)$m['hesaplanan_fiyat']))], $mal)];
}

/** Aynadaki fatura = düzeltmenin dayandığı hâl (köprü SEBO ile karşılaştırır). @return array<string,mixed> */
function sfy_eski(PDO $pdo, array $f): array
{
    $n = static fn(mixed $v): string => number_format((float)$v, 4, '.', '');
    $al = static function (string $sql, array $alanlar) use ($pdo, $f, $n): array {
        $st = $pdo->prepare($sql);
        $st->execute([(int)$f['sebo_ref']]);
        return array_map(static function (array $r) use ($alanlar, $n): array {
            foreach ($alanlar as $k) $r[$k] = $n($r[$k]);
            return $r;
        }, $st->fetchAll(PDO::FETCH_ASSOC));
    };
    return ['fis' => ['tarih' => substr((string)$f['tarih'], 0, 10), 'dov_kuru' => $n($f['dov_kuru']), 'aciklama' => (string)$f['aciklama']],
        'satirlar' => $al('SELECT stok_ref, ambalaj_ref, fire, net, fiyat, tutar, maliyet_fiyat FROM sebo_ihracat_fatura_detaylari WHERE belge_ref = ? ORDER BY sebo_ref', ['fire', 'net', 'fiyat', 'tutar', 'maliyet_fiyat']),
        'maliyet' => $al('SELECT grubu, tanim_ref, stok_ref, urun_ref, miktar, fiyat, tutar FROM sebo_ihracat_fatura_maliyetleri WHERE belge_ref = ? ORDER BY sebo_ref', ['miktar', 'fiyat', 'tutar'])];
}

/**
 * SEBO'ya gitmeyen ek alanlardan taslakta yazılmış olanların adları: yeni faturada dolu olanlar (KDV % gider),
 * düzeltmede kesilmiş faturadakinden farklı olanlar. @return list<string>
 */
function sfy_gitmeyenler(PDO $pdo, array $b): array
{
    $ftr = (int)($b['sebo_ref'] ?? 0);
    $bas = $ftr > 0 ? (sebo_fatura_detay($pdo, $ftr)['baslik'] ?? null) : null;
    $asil = $bas !== null ? im_fatura_ek_degerleri($bas) : [];
    $sade = static fn(mixed $v): string => is_int($v) || is_float($v) ? (abs((float)$v) < 0.00005 ? '' : number_format((float)$v, 4, '.', '')) : tr_buyuk(preg_replace('/\s+/u', ' ', trim((string)$v)));   // taslak BÜYÜK HARF saklar, SEBO'nunki karışık olabilir
    $o = [];
    $saklanan = (sebo_taslak_ek_hazir($pdo) ? SFH_EK_ALANLAR : []) + (sebo_taslak_ek2_hazir($pdo) ? SFH_EK2_ALANLAR : []);   // tablosu olmayan alan taslakta boş görünür, değişiklik değildir
    foreach ($saklanan as $k => $tanim) {
        if (!array_key_exists($k, $b) || ($ftr <= 0 && $k === 'kdv_orani')) continue;
        if ($k === 'kdv_orani' && $b[$k] === null) continue;   // yazılmamış oran faturanınkidir
        if ($sade($b[$k]) !== $sade($asil[$k] ?? null)) $o[] = $tanim['etiket'];
    }
    return $o;
}

/** Bu kullanıcı bu taslağı SEBO'ya yazabilir mi (izinler + yönetici anahtarları)? */
function sfy_kaydet_can(PDO $pdo, array $b): bool
{
    return sfy_can() && im_fatura_can() && sebo_fatura_maliyet_can() && sfh_islem_can('create') && ((int)($b['sebo_ref'] ?? 0) <= 0 || sfh_islem_can('edit')) && sfy_acik($pdo);
}

/** Kayıtlı taslak SEBO'ya şu an neden yazılamaz? null = yazılabilir. */
function sfy_engel(PDO $pdo, array $t, int $uid, bool $maliyetFarkOnay = false): ?string
{
    try {
        $kul = sfy_yazan($pdo, $uid);
        sfy_yuk($pdo, (int)$t['taslak']['id'], $kul);
    } catch (InvalidArgumentException $e) {
        return $e->getMessage();
    }
    $ftr = (int)($t['taslak']['sebo_ref'] ?? 0);
    // Düzeltme SEBO'ya yazılınca taslağı kalkar: gitmeyen alanda değişiklik varken yazılsaydı o değişiklik sessizce kaybolurdu.
    if ($ftr > 0 && ($g = sfy_gitmeyenler($pdo, $t['taslak']))) {
        return implode(', ', $g) . ' buradan SEBO\'ya yazılamıyor. Bu ' . (count($g) > 1 ? 'alanları' : 'alanı') . ' SEBO\'da değiştirin, burada eski hâline getirip yeniden kaydedin.';
    }
    if (!$maliyetFarkOnay && ($mf = sfy_taslak_iptal_maliyet_farki($pdo, $t)) !== null) {
        return 'Maliyet silinen faturadakiyle aynı değil: ' . sebo_fatura_para($mf['eski']) . ' yerine ' . sebo_fatura_para($mf['yeni']) . '. Maliyeti düzeltin ya da "Bu maliyetle kes" onayını işaretleyip kaydedin.';
    }
    return null;
}

/** Taslak kaydedildikten sonra: yazılabiliyorsa SEBO kuyruğuna koyar. Kayıt her durumda bizde durur. @return array{0:string,1:string} flash tipi + mesaj */
function sfy_kaydedince(PDO $pdo, int $taslakId, int $uid, bool $maliyetFarkOnay = false): array
{
    try {
        $t = sfh_taslak_getir($pdo, $taslakId);
        if ($t === null || !sfy_kaydet_can($pdo, $t['taslak'])) return ['success', 'Kaydedildi. SEBO\'ya yazma kapalı ya da yetkiniz yok; fatura yalnız burada duruyor.'];
        $neden = sfy_engel($pdo, $t, $uid, $maliyetFarkOnay);
        if ($neden === null) {
            sfy_gonder($pdo, $taslakId, $uid, $maliyetFarkOnay);
            $g = (int)($t['taslak']['sebo_ref'] ?? 0) > 0 ? [] : sfy_gitmeyenler($pdo, $t['taslak']);
            return ['success', 'Kaydedildi.' . ($g ? ' ' . implode(', ', $g) . ' SEBO\'ya gitmez; orada elle yazın.' : '')];
        }
        return ['success', 'Kaydedildi. SEBO\'ya henüz yazılmadı; nedeni aşağıda.'];
    } catch (InvalidArgumentException $e) {
        $neden = $e->getMessage();
    } catch (Throwable $e) {
        error_log('[sfy_kaydedince] ' . $e->getMessage());
        $neden = 'Beklenmeyen hata (ayrıntı sunucu günlüğünde). Yeniden kaydedin.';
    }
    return ['error', 'Kaydedildi, ama SEBO\'ya yazılmadı: ' . $neden];
}

/** Taslağı SEBO'ya yazılmak üzere kuyruğa koyar. @throws InvalidArgumentException */
function sfy_gonder(PDO $pdo, int $taslakId, int $uid, bool $maliyetFarkOnay = false): void
{
    $kul = sfy_yazan($pdo, $uid);
    sfy_toparla($pdo, $taslakId);
    $t = sfh_taslak_getir($pdo, $taslakId);
    $mf = $t !== null ? sfy_taslak_iptal_maliyet_farki($pdo, $t) : null;
    if ($mf !== null && !$maliyetFarkOnay) {
        throw new InvalidArgumentException('Maliyet silinen faturadakiyle aynı değil: ' . sebo_fatura_para($mf['eski']) . ' yerine ' . sebo_fatura_para($mf['yeni']) . '.');
    }
    $yuk = sfy_yuk($pdo, $taslakId, $kul);
    stok_tx($pdo, static function () use ($pdo, $taslakId, $yuk, $uid): void {
        if (sfy_bekliyor($pdo, (int)$yuk['hedef_ref'])) throw new InvalidArgumentException('Bu faturanın önceki işlemi henüz tamamlanmadı; birkaç saniye sonra yeniden deneyin.');
        sebo_sg_kuyruk($pdo, SFY_MODUL, (int)$yuk['hedef_ref'], $yuk, $uid);
        $st = $pdo->prepare("UPDATE sebo_fatura_taslaklari SET durum = 'gidiyor', updated_at = ?, updated_by = ? WHERE id = ? AND durum = 'taslak'");
        $st->execute([date('Y-m-d H:i:s'), $uid ?: null, $taslakId]);
        if ($st->rowCount() !== 1) throw new InvalidArgumentException('Taslak bu arada değişti; sayfayı yenileyin.');
    });
    if ($mf !== null && $maliyetFarkOnay && function_exists('audit_log_event')) {
        audit_log_event('update', SFH_AUDIT, $taslakId, null, [
            'islem' => 'maliyet_fark_onay',
            'fatura_ref' => $mf['fatura_ref'],
            'eski_maliyet' => $mf['eski'],
            'yeni_maliyet' => $mf['yeni'],
        ]);
    }
}

/** SEBO'daki faturayı iptal etmek üzere kuyruğa koyar. @throws InvalidArgumentException */
function sfy_iptal(PDO $pdo, int $ref, int $uid): void
{
    $kul = sfy_yazan($pdo, $uid);
    if (sfy_bekliyor($pdo, $ref)) throw new InvalidArgumentException('Bu faturanın önceki işlemi henüz tamamlanmadı; birkaç saniye sonra yeniden deneyin.');
    $st = $pdo->prepare('SELECT * FROM sebo_ihracat_faturalari WHERE sebo_ref = ? AND silindi = 0 AND iptal = 0');
    $st->execute([$ref]);
    $b = $st->fetchAll(PDO::FETCH_ASSOC)[0] ?? null;
    if ($b === null) throw new InvalidArgumentException('Fatura bulunamadı ya da zaten iptal.');
    sebo_sg_kuyruk($pdo, SFY_MODUL, $ref, ['islem' => 'iptal', 'hedef_ref' => $ref, 'user_name' => $kul, 'cari_ref' => (int)$b['cari_ref'],
        'tutar' => number_format((float)$b['tutar'], 4, '.', '')], $uid);
}

/** Kuyrukta hâlâ sırada / çalışan (yeniden denenecek dahil) işi var mı? */
function sfy_bekliyor(PDO $pdo, int $hedef): bool
{
    $r = sfy_son_is($pdo, $hedef);
    if ($r === null) return false;
    $st = $pdo->prepare('SELECT durum FROM sebo_sync_jobs WHERE id = ?');
    $st->execute([(int)$r['son_is_id']]);
    return in_array((string)$st->fetchColumn(), [SeboIsDurumu::KUYRUKTA, SeboIsDurumu::CALISIYOR, SeboIsDurumu::TEKRAR_DENE, SeboIsDurumu::BELIRSIZ], true);
}

/** 'gidiyor' taslağı kuyruğa göre sonlandırır (ajan sonuç bildirmeden düşen işler de): yazıldı → 'gonderildi' (düzeltme taslağı silinir), kesin hata → 'taslak'. */
function sfy_toparla(PDO $pdo, int $taslakId): void
{
    $st = $pdo->prepare("SELECT sebo_ref FROM sebo_fatura_taslaklari WHERE id = ? AND durum = 'gidiyor'");
    $st->execute([$taslakId]);
    $ftr = $st->fetchColumn();
    if ($ftr === false) return;
    $hedef = (int)$ftr > 0 ? (int)$ftr : -$taslakId;
    $r = sfy_son_is($pdo, $hedef);
    if ($r === null) return;
    if (in_array($r['durum'], [SeboKayitDurumu::ESITLENDI, SeboKayitDurumu::INCELEME_GEREKLI], true) && (int)($r['sebo_ref'] ?? 0) > 0) $yazildi = true;
    elseif (!sfy_bekliyor($pdo, $hedef)) $yazildi = false;
    else return;
    if ($yazildi && $hedef > 0 && $r['durum'] === SeboKayitDurumu::ESITLENDI) {   // düzeltme SEBO'da: taslak eskidi
        foreach (array_merge(['sebo_fatura_taslak_satirlari', 'sebo_fatura_taslak_maliyetleri'], sfh_taslak_ek_tablolari($pdo)) as $tb) $pdo->prepare("DELETE FROM $tb WHERE taslak_id = ?")->execute([$taslakId]);
        $pdo->prepare('DELETE FROM sebo_fatura_taslaklari WHERE id = ?')->execute([$taslakId]);
        return;
    }
    $pdo->prepare('UPDATE sebo_fatura_taslaklari SET durum = ? WHERE id = ?')->execute([$yazildi && $hedef < 0 ? 'gonderildi' : 'taslak', $taslakId]);
}

/** Ajan sonucu işlendikten sonra. İptal yazıldıysa o faturayı buradan açan taslak yeniden düzenlenebilir olur. Hata fırlatmaz. */
function sfy_sonuc(PDO $pdo, int $did): void
{
    try {
        $r = sebo_gonderim_kayit_satir($pdo, SFY_MODUL, $did);
        if ($r === null) return;
        $h = (int)$r['hedef_ref'];
        if ($h < 0) { sfy_toparla($pdo, -$h); return; }
        if ((json_decode((string)$r['gonderim_yuku'], true)['islem'] ?? '') === 'duzelt') {
            $st = $pdo->prepare("SELECT id FROM sebo_fatura_taslaklari WHERE sebo_ref = ? AND durum = 'gidiyor'");
            $st->execute([$h]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $t) sfy_toparla($pdo, (int)$t);
            return;
        }
        if (!in_array($r['durum'], [SeboKayitDurumu::ESITLENDI, SeboKayitDurumu::INCELEME_GEREKLI], true)) return;
        $st = $pdo->prepare('SELECT hedef_ref FROM sebo_duzeltmeler WHERE modul = ? AND hedef_ref < 0 AND sebo_ref = ?');
        $st->execute([SFY_MODUL, $h]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $t) {
            $pdo->prepare("UPDATE sebo_fatura_taslaklari SET durum = 'taslak' WHERE id = ? AND durum = 'gonderildi'")->execute([-(int)$t]);
        }
    } catch (Throwable $e) {
        error_log('[sfy_sonuc] ' . $e->getMessage());
    }
}

/** Ekrandaki durum satırı (null = bu fatura / taslak için iş yok). @return array{sinif:string,metin:string,bekliyor:bool}|null */
function sfy_durumu(PDO $pdo, int $hedef): ?array
{
    $r = sfy_son_is($pdo, $hedef);
    if ($r === null) return null;
    $iptal = (json_decode((string)$r['gonderim_yuku'], true)['islem'] ?? '') === 'iptal';
    $neden = trim((string)($r['son_mesaj'] ?? ''));
    return match ($r['durum']) {
        SeboKayitDurumu::GONDERIM_BEKLIYOR, SeboKayitDurumu::GONDERILIYOR => (json_decode((string)$r['gonderim_yuku'], true)['islem'] ?? '') === 'duzelt' && sebo_gonderim_ajan_eski($pdo, SEBO_FATURA_DUZELT_AJAN)
            ? ['sinif' => 'hata', 'bekliyor' => true, 'metin' => 'Düzeltme SEBO\'ya yazılamıyor: köprü programı eski. Yeni paket (' . SEBO_FATURA_DUZELT_AJAN . ') kurulunca kendiliğinden yazılır.']
            : ['sinif' => 'bilgi', 'bekliyor' => true, 'metin' => $iptal ? 'Fatura iptal ediliyor, birkaç saniye sürer.' : 'Fatura kaydediliyor, birkaç saniye sürer.'],
        SeboKayitDurumu::ESITLENDI => null,   // iki tarafta da aynı: söylenecek bir şey yok
        default => $neden === '' ? null : ['sinif' => 'hata', 'bekliyor' => false, 'metin' => 'SEBO\'ya yazılamadı ya da kontrol gerekiyor: ' . $neden],
    };
}

// ---------------------------------------------------------------------------
// Geri al (v779): iptal edilmiş faturayı yeniden keser
// SEBO iptalde satırları ve maliyeti siler, aynı belge numarası geri dönmez: fatura aynı araç yüklemesinden YENİ numarayla kesilir.
// İçerik sırayla: bizde kesilen faturanın taslağı → aynada saklanan satırlar → araç yüklemesi + faturanın başlık toplamları.
// Toplamlar iptal edilen faturayla birebir tutarsa doğrudan yazılır; tutmazsa taslak açılır, kullanıcı bakıp kaydeder.
// ---------------------------------------------------------------------------

/** Bu iptal fatura yeniden kesildiyse yerine geçen fatura: REF, yazıldı ama aynaya henüz gelmediyse de. null = yeniden kesilmemiş. */
function sfy_yerine_gecen(PDO $pdo, int $ref): ?int
{
    $gecerli = static function (int $r) use ($pdo): bool {
        $st = $pdo->prepare('SELECT COUNT(*) FROM sebo_ihracat_faturalari WHERE sebo_ref = ? AND (iptal = 1 OR silindi = 1)');
        $st->execute([$r]);
        return (int)$st->fetchColumn() === 0;
    };
    $tid = sfy_kesen_taslak($pdo, $ref);
    $son = $tid === null ? 0 : (int)(sfy_son_is($pdo, -$tid)['sebo_ref'] ?? 0);
    if ($son > 0 && $son !== $ref && $gecerli($son)) return $son;
    foreach (im_fatura_yuklemeleri($pdo, $ref) as $y) {
        $yk = sfh_yukleme_oku($pdo, $y);
        $f = $yk === null ? null : sfh_yukleme_faturasi($pdo, $yk['baslik']);
        if ($f !== null && $f !== $ref) return $f;
    }
    return null;
}

/** Faturayı buradan kesmiş, hâlâ duran taslak (yoksa null). */
function sfy_kesen_taslak(PDO $pdo, int $ref): ?int
{
    if (!sebo_duzeltme_hazir($pdo)) return null;
    $st = $pdo->prepare('SELECT hedef_ref FROM sebo_duzeltmeler WHERE modul = ? AND hedef_ref < 0 AND sebo_ref = ? ORDER BY id DESC LIMIT 1');
    $st->execute([SFY_MODUL, $ref]);
    $h = (int)$st->fetchColumn();
    if ($h >= 0) return null;
    $st = $pdo->prepare('SELECT id FROM sebo_fatura_taslaklari WHERE id = ? AND sebo_ref IS NULL');
    $st->execute([-$h]);
    $id = $st->fetchColumn();
    return $id === false ? null : (int)$id;
}

/**
 * İptal edilen faturanın araç yüklemesi: bağı duran, yoksa müşteri + palet + adet + safi kg'si aynı olan.
 * @return int yükleme ref @throws InvalidArgumentException bulunamadı / birden çok / faturası yeniden kesilmiş
 */
function sfy_iptal_yuklemesi(PDO $pdo, array $b): int
{
    $st = $pdo->prepare('SELECT * FROM sebo_yukleme_fisleri WHERE ftr_ref = ? AND silindi = 0 AND iptal = 0');
    $st->execute([(int)$b['sebo_ref']]);
    $l = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$l && (float)($b['safi'] ?? 0) > 0) {
        $t = strtotime((string)$b['tarih']);
        $st = $pdo->prepare('SELECT * FROM sebo_yukleme_fisleri WHERE silindi = 0 AND iptal = 0 AND cari_ref = ? AND tarih BETWEEN ? AND ?
            AND ABS(COALESCE(palet, 0) - ?) < 0.001 AND ABS(COALESCE(adet, 0) - ?) < 0.001 AND ABS(COALESCE(safi, 0) - ?) < 0.001');
        $st->execute([(int)$b['cari_ref'], date('Y-m-d', strtotime('-120 days', $t)), date('Y-m-d', strtotime('+30 days', $t)),
            (float)$b['palet'], (float)$b['adet'], (float)$b['safi']]);
        $l = $st->fetchAll(PDO::FETCH_ASSOC);
    }
    if (!$l) throw new InvalidArgumentException('Bu fatura geri alınamadı: satırları iptalde silinmiş, aynı miktarları taşıyan araç yüklemesi de bulunamadı. Ekle ile yüklemesini seçip yeniden kesin.');
    $bos = array_values(array_filter($l, static fn(array $y): bool => sfh_yukleme_faturasi($pdo, $y) === null));
    if (!$bos) throw new InvalidArgumentException('Bu faturanın araç yüklemesi için yeni fatura zaten kesilmiş.');
    if (count($bos) > 1) throw new InvalidArgumentException('Aynı miktarları taşıyan ' . count($bos) . ' araç yüklemesi var (' . implode(', ', array_map(static fn(array $y): string => (string)$y['belge_no'], array_slice($bos, 0, 5))) . '). Ekle ile doğru olanı seçip yeniden kesin.');
    return (int)$bos[0]['sebo_ref'];
}

/** Satırları silinmiş iptal faturadan taslak: miktar ve maliyet yüklemeden, başlık (döviz dahil) ve satış tutarı faturadan. @return int taslak id */
function sfy_iptalden_kur(PDO $pdo, array $b, int $yukleme, int $uid): int
{
    $id = sfh_taslak_olustur($pdo, $yukleme, $uid);
    $t = sfh_taslak_getir($pdo, $id);
    $sat = $t['satirlar'];
    // Döviz önce iptal edilen faturanın başlığından, orada yoksa yükleme / carinin SEBO dövizinden (sfh_taslak_olustur'un bulduğu); bilinmiyorsa boş kalır.
    $fDov = (int)($b['dov_ref'] ?? 0);
    $tDov = (int)($t['taslak']['dov_ref'] ?? 0);
    $dovRef = $fDov > 0 ? $fDov : ($tDov > 0 ? $tDov : null);
    if ($dovRef === null) {
        $dovKodu = '';
    } elseif ($fDov === $dovRef && trim((string)($b['dov_kodu'] ?? '')) !== '') {
        $dovKodu = trim((string)$b['dov_kodu']);
    } elseif ($tDov === $dovRef && trim((string)($t['taslak']['dov_kodu'] ?? '')) !== '') {
        $dovKodu = trim((string)$t['taslak']['dov_kodu']);
    } else {
        $dovKodu = sfh_doviz_kodu($pdo, $dovRef);
    }
    if ($fDov > 0) {
        $kur = sfh_doviz_kuru_duzelt($b['dov_kuru'] === null ? null : (float)$b['dov_kuru'], $dovKodu, true);
    } elseif ($tDov > 0) {
        $kur = $t['taslak']['dov_kuru'] === null ? null : (float)$t['taslak']['dov_kuru'];
    } else {
        $kur = $b['dov_kuru'] === null ? null : (float)$b['dov_kuru'];
    }

    if (count($sat) === 1) {   // tek satırda fire ve satış fiyatı başlıktan kesin çıkar; çok satırda son satış fiyatları önerilir
        $s = &$sat[0];
        $s['fire'] = min(round((float)($b['fire'] ?? 0), 4), (float)$s['safi']);
        $s['net'] = round((float)$s['safi'] - $s['fire'], 4);
        if ($s['net'] > 0 && (float)$b['tutar'] > 0) {
            $s['tutar'] = round((float)$b['tutar'], 2);
            $s['fiyat'] = round($s['tutar'] / $s['net'], 4);
            $s['fiyat_kaynak'] = 'sebo';
        }
        unset($s);
    } elseif ($dovRef !== null && $dovRef !== $tDov) {
        $satis = sfh_son_satis_fiyatlari($pdo, $b['cari_ref'] === null ? null : (int)$b['cari_ref'], $dovRef, array_column($sat, 'stok_ref'));
        foreach ($sat as &$s) {
            if ($s['fiyat'] !== null) continue;
            $f = $satis[(int)$s['stok_ref'] . '|' . (int)$s['ambalaj_ref']] ?? $satis[(int)$s['stok_ref'] . '|*'] ?? null;
            if ($f === null) continue;
            $s['fiyat'] = round($f, 4);
            $s['tutar'] = sfh_tutar((float)$s['net'], $s['fiyat']);
            $s['fiyat_kaynak'] = 'son';
        }
        unset($s);
    }
    $ek = im_fatura_ek_degerleri($b);
    db_tx($pdo, static function (PDO $pdo) use ($id, $b, $dovRef, $dovKodu, $kur, $t, $sat, $ek, $uid): void {
        $pdo->prepare('UPDATE sebo_fatura_taslaklari SET tarih = ?, dov_ref = ?, dov_kodu = ?, dov_kuru = ?, aciklama = ?, updated_at = ?, updated_by = ? WHERE id = ?')
            ->execute([(string)$b['tarih'], $dovRef, $dovKodu, $kur, mb_substr((string)($b['aciklama'] ?? ''), 0, 160), date('Y-m-d H:i:s'), $uid ?: null, $id]);
        sfh_guncelle_icerik($pdo, $id, $sat, $t['maliyet']);
        if (sebo_taslak_ek_hazir($pdo)) sfh_ek_yaz($pdo, $id, array_intersect_key($ek, SFH_EK_ALANLAR));
        sfh_ek2_yaz($pdo, $id, array_intersect_key($ek, SFH_EK2_ALANLAR));
    });
    return $id;
}

/**
 * Bu yeni fatura taslağının araç yüklemesine kesin olarak karşılık gelen, henüz yerine yenisi kesilmemiş iptal faturayı bulur.
 * 1) Saklanan satırları bu yüklemeyi gösteren iptal fatura.
 * 2) Yüklemenin ftr_ref bağıyla işaret ettiği iptal fatura (satırları başka yüklemeyi göstermiyorsa).
 * 3) Satırsız eski iptallerde miktarla eşleme: yalnız TEK aday iptal fatura VE TEK aday yükleme varsa (sfy_iptal_yuklemesi() kuralı).
 * Saklı satırı başka yüklemeyi gösteren ya da SEBO'da yerine fatura kesilmiş iptaller elenir.
 * @return array<string,mixed>|null
 */
function sfy_taslak_iptal_fatura(PDO $pdo, array $t): ?array
{
    $b = $t['taslak'] ?? [];
    if ((int)($b['sebo_ref'] ?? 0) > 0 || count($t['yuklemeler'] ?? []) !== 1) return null;
    $ykRef = (int)($b['yukleme_ref'] ?? 0);
    if ($ykRef <= 0) return null;
    $yk = sfh_yukleme_oku($pdo, $ykRef)['baslik'] ?? null;
    if ($yk === null || (int)$yk['silindi'] === 1 || (int)$yk['iptal'] === 1) return null;
    if (sfh_yukleme_faturasi($pdo, $yk) !== null) return null;   // bu yükleme için SEBO'da etkin fatura zaten kesilmiş

    // 1) Saklı satırı doğrudan bu yüklemeyi gösteren iptal fatura
    $st = $pdo->prepare('SELECT f.* FROM sebo_ihracat_fatura_detaylari d
        JOIN sebo_ihracat_faturalari f ON f.sebo_ref = d.belge_ref
        WHERE d.yukleme_ref = ? AND f.silindi = 0 AND f.iptal = 1
        ORDER BY f.tarih DESC, f.sebo_ref DESC LIMIT 1');
    $st->execute([$ykRef]);
    $iptalF = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($iptalF !== null) {
        return sfy_yerine_gecen($pdo, (int)$iptalF['sebo_ref']) === null ? $iptalF : null;
    }

    // 2) Yüklemenin ftr_ref bağı (satırları başka yüklemeyi göstermiyorsa)
    if ((int)($yk['ftr_ref'] ?? 0) > 0) {
        $st = $pdo->prepare('SELECT * FROM sebo_ihracat_faturalari WHERE sebo_ref = ? AND silindi = 0 AND iptal = 1 LIMIT 1');
        $st->execute([(int)$yk['ftr_ref']]);
        $iptalF = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($iptalF !== null) {
            $satYuk = im_fatura_yuklemeleri($pdo, (int)$iptalF['sebo_ref']);
            if (!$satYuk || in_array($ykRef, $satYuk, true)) {
                return sfy_yerine_gecen($pdo, (int)$iptalF['sebo_ref']) === null ? $iptalF : null;
            }
        }
    }

    // 3) Satırsız eski iptallerde miktarla eşleme: yalnız tek aday fatura VE tek aday yükleme
    if ((float)($yk['safi'] ?? 0) <= 0) return null;
    $yt = strtotime((string)$yk['tarih']);
    $st = $pdo->prepare('SELECT f.* FROM sebo_ihracat_faturalari f
        WHERE f.silindi = 0 AND f.iptal = 1
          AND NOT EXISTS (SELECT 1 FROM sebo_ihracat_fatura_detaylari d WHERE d.belge_ref = f.sebo_ref)
          AND f.cari_ref = ? AND f.tarih BETWEEN ? AND ?
          AND ABS(COALESCE(f.palet, 0) - ?) < 0.001 AND ABS(COALESCE(f.adet, 0) - ?) < 0.001 AND ABS(COALESCE(f.safi, 0) - ?) < 0.001
        ORDER BY f.tarih DESC, f.sebo_ref DESC');
    $st->execute([(int)$yk['cari_ref'], date('Y-m-d', strtotime('-30 days', $yt)), date('Y-m-d', strtotime('+120 days', $yt)),
        (float)$yk['palet'], (float)$yk['adet'], (float)$yk['safi']]);
    $adayFaturalar = array_values(array_filter(
        $st->fetchAll(PDO::FETCH_ASSOC),
        static fn(array $cf): bool => sfy_yerine_gecen($pdo, (int)$cf['sebo_ref']) === null
    ));
    if (count($adayFaturalar) !== 1) return null;
    $cf = $adayFaturalar[0];

    // Aday faturanın aday yüklemeleri: sfy_iptal_yuklemesi() ile aynı kural — yalnız TEK yükleme varsa ve bu yüklemeyse eşleşir
    $stY = $pdo->prepare('SELECT * FROM sebo_yukleme_fisleri WHERE ftr_ref = ? AND silindi = 0 AND iptal = 0');
    $stY->execute([(int)$cf['sebo_ref']]);
    $adayYuk = $stY->fetchAll(PDO::FETCH_ASSOC);
    if (!$adayYuk) {
        $ft = strtotime((string)$cf['tarih']);
        $stY = $pdo->prepare('SELECT * FROM sebo_yukleme_fisleri WHERE silindi = 0 AND iptal = 0 AND cari_ref = ? AND tarih BETWEEN ? AND ?
            AND ABS(COALESCE(palet, 0) - ?) < 0.001 AND ABS(COALESCE(adet, 0) - ?) < 0.001 AND ABS(COALESCE(safi, 0) - ?) < 0.001');
        $stY->execute([(int)$cf['cari_ref'], date('Y-m-d', strtotime('-120 days', $ft)), date('Y-m-d', strtotime('+30 days', $ft)),
            (float)$cf['palet'], (float)$cf['adet'], (float)$cf['safi']]);
        $adayYuk = $stY->fetchAll(PDO::FETCH_ASSOC);
    }
    if (count($adayYuk) !== 1 || (int)$adayYuk[0]['sebo_ref'] !== $ykRef) return null;
    return $cf;
}

/**
 * Bu yeni fatura taslağının araç yüklemesi için iptal edilmiş (henüz yerine yenisi kesilmemiş) bir fatura varsa
 * ve maliyeti taslağın mevcut maliyetinden farklıysa farkı döndürür; yoksa null.
 * Sayfa yenilenince de veritabanından hesaplandığı için uyarı fark kapanana dek kalır (yeni kolon gerektirmez).
 * @return array{fatura_ref:int,belge_no:string,eski:float,yeni:float}|null
 */
function sfy_taslak_iptal_maliyet_farki(PDO $pdo, array $t): ?array
{
    $b = $t['taslak'] ?? [];
    if ((string)($b['durum'] ?? '') !== 'taslak') return null;
    $iptalF = sfy_taslak_iptal_fatura($pdo, $t);
    if ($iptalF === null) return null;
    $eski = round((float)($iptalF['maliyet_tutar'] ?? 0), 2);
    if ($eski <= 0.0) return null;
    $yeni = round(array_sum(array_map(static fn(array $m): float => (float)($m['tutar'] ?? 0), $t['maliyet'] ?? [])), 2);
    if (abs($eski - $yeni) < 0.01) return null;
    return [
        'fatura_ref' => (int)$iptalF['sebo_ref'],
        'belge_no'   => trim((string)($iptalF['belge_no'] ?? '')),
        'eski'       => $eski,
        'yeni'       => $yeni,
    ];
}

/** Taslağın iptal edilen faturadan farkları, okunur: "satış tutarı 1.500,00 yerine 1.400,00". Boş = birebir. @return list<string> */
function sfy_iptal_farklari(PDO $pdo, array $b, array $t): array
{
    $top = static fn(array $l, string $k): float => array_sum(array_map(static fn(array $r): float => (float)($r[$k] ?? 0), $l));
    $kdv = (float)(im_taslak_kdv_orani($pdo, $t['taslak']) ?? 0);
    $o = [];
    foreach ([['adet', $b['adet'], $top($t['satirlar'], 'adet'), 0.001], ['safi kg', $b['safi'], $top($t['satirlar'], 'safi'), 0.001], ['fire', $b['fire'], $top($t['satirlar'], 'fire'), 0.001],
        ['satış tutarı', $b['tutar'], $top($t['satirlar'], 'tutar'), 0.01], ['maliyet', $b['maliyet_tutar'], $top($t['maliyet'], 'tutar'), 0.01],
        ['kur', $b['dov_kuru'], $t['taslak']['dov_kuru'], 0.00005], ['KDV %', $b['kdv_orani'], $kdv, 0.0005]] as [$ad, $eski, $yeni, $tol]) {
        if (abs((float)($eski ?? 0) - (float)($yeni ?? 0)) < $tol) continue;
        $o[] = $ad . ' ' . sebo_fatura_para($eski) . ' yerine ' . sebo_fatura_para($yeni);
    }
    if (substr((string)$b['tarih'], 0, 10) !== substr((string)$t['taslak']['tarih'], 0, 10)) $o[] = 'tarih';
    if ((int)($b['cari_ref'] ?? 0) !== (int)($t['taslak']['cari_ref'] ?? 0)) $o[] = 'cari';
    if ((int)($b['dov_ref'] ?? 0) !== (int)($t['taslak']['dov_ref'] ?? 0)) $o[] = 'döviz';
    $ozel = $top(array_filter($t['maliyet'], static fn(array $m): bool => $m['grubu'] === 'E'), 'tutar');
    if (abs($ozel) >= 0.005) $o[] = 'özel maliyet (' . sebo_fatura_para($ozel) . ') yeni faturaya yazılamıyor';   // sfy_yuk E grubunu göndermez
    // Yükleme faturadan sonra değiştiyse eski miktarlar artık doğru değildir
    $yk = [];
    foreach ($t['yuklemeler'] as $y) $yk = array_merge($yk, sfh_yukleme_oku($pdo, $y['yukleme_ref'])['detay'] ?? []);
    $yk = sfh_satirlar_hesapla($yk);
    if (abs($top($yk, 'safi') - (float)($b['safi'] ?? 0)) >= 0.001 || abs($top($yk, 'adet') - (float)($b['adet'] ?? 0)) >= 0.001) $o[] = 'araç yüklemesinin miktarları değişmiş';
    return $o;
}

/** İptal, yüklemenin fatura bağını sildiği için özeti değiştirir. Miktarlar aynıysa taslağa dokunulmaz (fiyatlar kalır); değiştiyse yüklemeden yenilenir. */
function sfy_yuklemeye_uydur(PDO $pdo, int $id, int $uid): void
{
    $t = sfh_taslak_getir($pdo, $id);
    $yd = sfh_taslak_yukleme_durumu($pdo, $t['taslak']);
    if ($yd['yok']) throw new InvalidArgumentException('Bu faturanın araç yüklemesi silinmiş ya da iptal edilmiş; fatura geri alınamaz.');
    if (!$yd['degisti']) return;
    $oz = static fn(array $l): array => array_map(static fn(array $s): array => [(int)$s['stok_ref'], (int)$s['ambalaj_ref'], round((float)$s['adet'], 3), round((float)$s['darali'], 3), round((float)$s['safi'], 3)], array_values($l));
    $yk = sfh_yukleme_oku($pdo, (int)$t['taslak']['yukleme_ref']);
    if (count($t['yuklemeler']) > 1 || $oz(sfh_satirlar_hesapla($yk['detay'])) !== $oz($t['satirlar'])) { sfh_taslak_yenile($pdo, $id, $uid); return; }
    $hash = (string)$yk['baslik']['ozet_hash'];
    db_tx($pdo, static function (PDO $pdo) use ($id, $yk, $hash, $t): void {
        $pdo->prepare('UPDATE sebo_fatura_taslaklari SET yukleme_hash = ? WHERE id = ?')->execute([$hash, $id]);
        sfh_taslak_yuklemeleri_yaz($pdo, $id, [(int)$yk['baslik']['sebo_ref'] => $hash], $t['satirlar']);
    });
}

/** İptal edilmiş faturayı geri al. @return array{0:string,1:string,2:array<string,int>} flash tipi, mesaj, gidilecek sayfa @throws InvalidArgumentException */
function sfy_geri_al(PDO $pdo, int $ref, int $uid): array
{
    sfy_yazan($pdo, $uid);
    $st = $pdo->prepare('SELECT * FROM sebo_ihracat_faturalari WHERE sebo_ref = ? AND silindi = 0');
    $st->execute([$ref]);
    if (!$st->fetch(PDO::FETCH_ASSOC)) throw new InvalidArgumentException('Fatura bulunamadı.');
    $b = sebo_fatura_detay($pdo, $ref)['baslik'];
    if ((int)$b['iptal'] !== 1) throw new InvalidArgumentException('Bu fatura iptal değil; geri alınacak bir şey yok.');
    if (sfy_bekliyor($pdo, $ref)) throw new InvalidArgumentException('Faturanın iptali henüz tamamlanmadı; birkaç saniye sonra yeniden deneyin.');
    if (sfy_yerine_gecen($pdo, $ref) !== null) throw new InvalidArgumentException('Bu fatura zaten geri alınmış: yerine yeni fatura kesilmiş.');

    $id = sfy_kesen_taslak($pdo, $ref);
    if ($id !== null) {
        sfy_toparla($pdo, $id);
        if (sfy_bekliyor($pdo, -$id)) throw new InvalidArgumentException('Bu fatura zaten geri alınıyor; birkaç saniye sürer.');
        // SEBO'da iptal edildiyse taslak 'gonderildi' kalmıştır
        $pdo->prepare("UPDATE sebo_fatura_taslaklari SET durum = 'taslak' WHERE id = ? AND durum = 'gonderildi'")->execute([$id]);
        sfy_yuklemeye_uydur($pdo, $id, $uid);
    } elseif (($id = im_duzeltme_taslak_id($pdo, $ref)) !== null) {   // iptalden önce açılmış düzeltme taslağı yeni faturanın taslağı olur (satırları faturanınkiydi)
        $pdo->prepare("UPDATE sebo_fatura_taslaklari SET sebo_ref = NULL, durum = 'taslak' WHERE id = ?")->execute([$id]);
        sfy_yuklemeye_uydur($pdo, $id, $uid);
    } else {
        $yuk = im_fatura_yuklemeleri($pdo, $ref);
        $satirli = $yuk !== [];
        if (!$satirli) $yuk = [sfy_iptal_yuklemesi($pdo, $b)];
        $var = sfh_yukleme_taslaklari($pdo, $yuk);
        if ($var) return ['success', 'Bu faturanın araç yüklemesi için hazırlanmış bir taslak var; o açıldı. Kontrol edip Kaydet derseniz fatura yeniden kesilir.', ['taslak' => (int)reset($var)]];
        $id = $satirli ? im_duzeltme_olustur($pdo, $ref, $uid, true) : sfy_iptalden_kur($pdo, $b, $yuk[0], $uid);
    }
    $t = sfh_taslak_getir($pdo, $id);
    $fark = sfy_iptal_farklari($pdo, $b, $t);
    if ($fark) return ['success', 'Fatura yeniden hazırlandı ama iptal edilenle aynı değil: ' . implode(' · ', $fark) . '. Kontrol edip Kaydet deyin, sonra kesilir.', ['taslak' => $id]];
    $neden = sfy_engel($pdo, $t, $uid);
    if ($neden !== null) return ['error', 'Fatura yeniden hazırlandı ama kesilemedi: ' . $neden, ['taslak' => $id]];
    sfy_gonder($pdo, $id, $uid);
    if (function_exists('audit_log_event')) audit_log_event('update', SFH_AUDIT, $id, null, ['islem' => 'geri_al', 'fatura_ref' => $ref]);
    $g = sfy_gitmeyenler($pdo, $t['taslak']);
    return ['success', 'Fatura geri alınıyor: aynı bilgilerle, yeni belge numarasıyla birkaç saniye içinde listeye gelir.' . ($g ? ' ' . implode(', ', $g) . ' SEBO\'ya gitmez; orada elle yazın.' : ''), ['taslak' => $id]];
}
