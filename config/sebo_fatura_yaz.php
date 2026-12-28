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
function sfy_engel(PDO $pdo, array $t, int $uid): ?string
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
    return null;
}

/** Taslak kaydedildikten sonra: yazılabiliyorsa SEBO kuyruğuna koyar. Kayıt her durumda bizde durur. @return array{0:string,1:string} flash tipi + mesaj */
function sfy_kaydedince(PDO $pdo, int $taslakId, int $uid): array
{
    try {
        $t = sfh_taslak_getir($pdo, $taslakId);
        if ($t === null || !sfy_kaydet_can($pdo, $t['taslak'])) return ['success', 'Kaydedildi. SEBO\'ya yazma kapalı ya da yetkiniz yok; fatura yalnız burada duruyor.'];
        $neden = sfy_engel($pdo, $t, $uid);
        if ($neden === null) {
            sfy_gonder($pdo, $taslakId, $uid);
            $g = (int)($t['taslak']['sebo_ref'] ?? 0) > 0 ? [] : sfy_gitmeyenler($pdo, $t['taslak']);
            return ['success', 'Kaydedildi, SEBO\'ya yazılıyor. Köprü programı açıksa birkaç saniye sürer.' . ($g ? ' ' . implode(', ', $g) . ' SEBO\'ya gitmez; orada elle yazın.' : '')];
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
function sfy_gonder(PDO $pdo, int $taslakId, int $uid): void
{
    $kul = sfy_yazan($pdo, $uid);
    sfy_toparla($pdo, $taslakId);
    $yuk = sfy_yuk($pdo, $taslakId, $kul);
    stok_tx($pdo, static function () use ($pdo, $taslakId, $yuk, $uid): void {
        if (sfy_bekliyor($pdo, (int)$yuk['hedef_ref'])) throw new InvalidArgumentException('Bu faturanın önceki işlemi SEBO\'ya yazılmayı bekliyor.');
        sebo_sg_kuyruk($pdo, SFY_MODUL, (int)$yuk['hedef_ref'], $yuk, $uid);
        $st = $pdo->prepare("UPDATE sebo_fatura_taslaklari SET durum = 'gidiyor', updated_at = ?, updated_by = ? WHERE id = ? AND durum = 'taslak'");
        $st->execute([date('Y-m-d H:i:s'), $uid ?: null, $taslakId]);
        if ($st->rowCount() !== 1) throw new InvalidArgumentException('Taslak bu arada değişti; sayfayı yenileyin.');
    });
}

/** SEBO'daki faturayı iptal etmek üzere kuyruğa koyar. @throws InvalidArgumentException */
function sfy_iptal(PDO $pdo, int $ref, int $uid): void
{
    $kul = sfy_yazan($pdo, $uid);
    if (sfy_bekliyor($pdo, $ref)) throw new InvalidArgumentException('Bu faturanın önceki işlemi SEBO\'ya yazılmayı bekliyor.');
    $st = $pdo->prepare('SELECT * FROM sebo_ihracat_faturalari WHERE sebo_ref = ? AND silindi = 0 AND iptal = 0');
    $st->execute([$ref]);
    $b = $st->fetchAll(PDO::FETCH_ASSOC)[0] ?? null;
    if ($b === null) throw new InvalidArgumentException('Fatura SEBO\'da yok ya da zaten iptal.');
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
            : ['sinif' => 'bilgi', 'bekliyor' => true, 'metin' => ($iptal ? 'İptal' : 'Fatura') . ' SEBO\'ya yazılıyor; köprü programı açıksa birkaç saniye sürer.'],
        SeboKayitDurumu::ESITLENDI => ['sinif' => 'bilgi', 'bekliyor' => false, 'metin' => $iptal ? 'SEBO\'da iptal edildi.' : 'SEBO\'ya yazıldı.'],
        default => $neden === '' ? null : ['sinif' => 'hata', 'bekliyor' => false, 'metin' => 'SEBO\'ya yazılamadı ya da kontrol gerekiyor: ' . $neden],
    };
}
