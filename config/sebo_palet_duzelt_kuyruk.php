<?php
// =========================================================
// config/sebo_palet_duzelt_kuyruk.php — Palet Fişleri'nde Düzelt / Sil → SEBO kuyruğu (v705, modül 'palet_duzelt'; include-only)
//
// Akış: palet_fisleri.php kaydı bizde günceller → AYNI transaction'da SEBO aynasıyla fark çıkarılır (sebo_pd_fark) → sebo_duzeltmeler satırı +
//   sebo_sync_jobs işi → ajan (1.17.0+) SEBO'daki fişi kilitleyip yazar (SeboPaletDuzeltYazici) → sonuç → sebo_pdz_birak.
// Beklerken bağ durumu 'gonderimde'dir: eşleştirici bizdeki yeni değerin üstüne SEBO'nun eski değerini yazmaz.
// Yazılamazsa (çakışma, araca yüklenmiş, deneme sınırı) bizdeki kayıt SEBO'daki değerlere geri döner, kullanıcı ekranda nedenini görür.
// Sil = SEBO'da İptal: fiş listeden hemen gizlenir (sebo_pdz_gizli_kayitlar), satırlar iptal SEBO aynasından gelince kalkar.
// Kilitler: yönetici anahtarı `duzeltme_acik` + hedef veritabanı adı · içerik izni ui.sebo.palet_duzelt (VARSAYILAN KAPALI) · SEBO kullanıcı eşlemesi.
// Anahtar kapalıyken hiçbir şey değişmez: düzeltme eskisi gibi yalnız bizde kalır.
// Test: php scripts/sebo_palet_duzelt_smoke.php · php scripts/sebo_palet_duzelt_e2e_smoke.php
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

require_once __DIR__ . '/sebo_duzeltme_core.php';
require_once __DIR__ . '/sebo_palet_duzelt_core.php';

const SEBO_PDZ_MODUL = 'palet_duzelt';
const SEBO_PDZ_ASGARI_AJAN = '1.17.0';

/** İçerik izni (yönetici her zaman; diğer rollerde VARSAYILAN KAPALI). */
function sebo_pdz_can(): bool
{
    return function_exists('icerik_can') && icerik_can('sebo.palet_duzelt');
}

/** Tablolar kurulu, eşleştirici ve yönetici anahtarı açık mı? (sonucu bizdeki kayda eşleştirici işler; o kapalıyken SEBO'ya yazılmaz) */
function sebo_pdz_acik(PDO $pdo): bool
{
    if (!sebo_pe_acik($pdo) || !sebo_duzeltme_hazir($pdo)) return false;
    $a = sebo_gonderim_ayar($pdo);
    return $a['duzeltme_acik'] === '1' && $a['hedef_db'] !== '';
}

/**
 * Bu kaydın değişikliği SEBO'ya gidecek mi? null = hayır (SEBO'ya bağlı değil ya da yazma kapalı; işlem yalnız bizde kalır).
 * @throws InvalidArgumentException SEBO'ya bağlı ama bu kullanıcı / fiş şu an değiştirilemez (mesaj kullanıcıya gösterilir)
 */
function sebo_pdz_hedef(PDO $pdo, int $rid, int $uid): ?int
{
    if (!sebo_pdz_acik($pdo)) return null;
    $ref = sebo_pd_ref($pdo, $rid);
    if ($ref === null) return null;
    if (!sebo_pdz_can()) throw new InvalidArgumentException("Bu fiş SEBO'ya bağlı; SEBO kaydını değiştirme yetkiniz yok.");
    if (sebo_pe_kayit_kilitli($pdo, $rid)) throw new InvalidArgumentException('Bu fiş elle kilitlenmiş (yüklendi). Önce kilidini açın; kilitliyken SEBO ile eşitlenemez.');
    sebo_pd_kullanici($pdo, $uid);
    if (($e = sebo_pd_engel(sebo_pd_ayna($pdo, $ref)['fis'])) !== null) throw new InvalidArgumentException($e);
    return $ref;
}

/** Bizdeki kayıt SEBO aynasının son hâlinden mi? (değilse fark, SEBO'daki yeni değeri geri alırdı) */
function sebo_pdz_guncel_mi(PDO $pdo, int $ref): bool
{
    $st = $pdo->prepare("SELECT COUNT(*) FROM sebo_palet_bag b JOIN sebo_palet_fisleri f ON f.sebo_ref = b.sebo_ref WHERE b.sebo_ref = ? AND b.durum IN ('eslesti', 'gonderimde') AND b.kaynak_ozet = f.ozet_hash");
    $st->execute([$ref]);
    return (int)$st->fetchColumn() === 1;
}

/**
 * Kaydedilmiş düzeltmeyi ('duzelt') ya da iptali ('iptal') kuyruğa koyar. Çağıranın transaction'ı İÇİNDE çalışır ve çağıran
 * eşleştirici kilidini (sebo_pe_kilit_al) tutar. $once = düzeltmeden önceki hâl (sebo_pd_yerel). Ajanın henüz almadığı önceki iş bununla değişir (fark hep SEBO aynasına göredir).
 * @return bool kuyruğa iş girdi mi (false = SEBO'dan farkı yok) @throws InvalidArgumentException
 */
function sebo_pdz_kaydet(PDO $pdo, int $ref, string $islem, int $uid, ?array $once = null): bool
{
    if (!$pdo->inTransaction()) throw new LogicException('sebo_pdz_kaydet transaction içinde çağrılmalı.');
    if (!sebo_pdz_guncel_mi($pdo, $ref)) throw new InvalidArgumentException("SEBO'daki son değişiklik bu fişe henüz işlenmedi. Birkaç saniye sonra sayfayı yenileyip yeniden deneyin.");
    $simdi = date('Y-m-d H:i:s');
    $pdo->prepare('UPDATE sebo_gonderim_ayar SET deger = deger WHERE anahtar = ?')->execute(['duzeltme_acik']);
    $bekleyen = null;
    foreach (sebo_duzeltme_acik_satirlar($pdo, SEBO_PDZ_MODUL, [$ref]) as $r) {
        $bekleyen = $r['yuk'];
        if (($r['yuk']['islem'] ?? '') === 'iptal') throw new InvalidArgumentException("Bu fiş SEBO'da iptal ediliyor.");
        $st = $pdo->prepare('UPDATE sebo_sync_jobs SET durum = ?, guncelleme = ? WHERE id = ? AND durum IN (?, ?)');
        $st->execute([SeboIsDurumu::IPTAL, $simdi, (int)$r['son_is_id'], SeboIsDurumu::KUYRUKTA, SeboIsDurumu::TEKRAR_DENE]);
        if ($st->rowCount() !== 1 || !sebo_gonderim_durum_yaz($pdo, (int)$r['id'], [(string)$r['durum'], SeboKayitDurumu::YEREL_TASLAK], ['son_mesaj' => 'Yeni değişiklikle birleştirildi.'], SEBO_PDZ_MODUL)) {
            throw new InvalidArgumentException("Önceki değişiklik şu an SEBO'ya yazılıyor; birkaç saniye sonra yeniden kaydedin.");
        }
    }
    $yuk = $islem === 'iptal' ? sebo_pd_iptal($pdo, $ref, $uid) : sebo_pd_fark($pdo, $ref, $uid, $once, $bekleyen);
    sebo_pdz_dara_esitle($pdo, $ref, $yuk);
    $pdo->prepare('UPDATE sebo_palet_bag SET durum = ?, updated_at = ? WHERE sebo_ref = ?')->execute([$yuk === null ? 'eslesti' : 'gonderimde', $simdi, $ref]);
    if ($yuk === null) return false;
    $pdo->prepare('INSERT INTO sebo_duzeltmeler (modul, hedef_ref, durum, gonderim_no, gonderim_yuku, gonderen_id, gonderim_zamani, created_at) VALUES (?, ?, ?, 1, ?, ?, ?, ?)')
        ->execute([SEBO_PDZ_MODUL, $ref, SeboKayitDurumu::GONDERIM_BEKLIYOR, json_encode($yuk, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $uid ?: null, $simdi, $simdi]);
    $id = (int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO sebo_sync_jobs (yon, modul, yerel_id, idempotency, durum, deneme, isteyen_user_id, olusturma, guncelleme) VALUES (?, ?, ?, ?, ?, 0, ?, ?, ?)')
        ->execute([SeboYon::GONDERIM, SEBO_PDZ_MODUL, $id, sebo_idempotency_anahtari(SEBO_PDZ_MODUL, $id, $yuk), SeboIsDurumu::KUYRUKTA, $uid ?: null, $simdi, $simdi]);
    $pdo->prepare('UPDATE sebo_duzeltmeler SET son_is_id = ? WHERE id = ?')->execute([(int)$pdo->lastInsertId(), $id]);
    return true;
}

/** Bizdeki dara / net = SEBO'nun hesabı (yükteki yeni değer, değişmediyse aynadaki). Adedi / kilosu SEBO'dan farklı duran satıra dokunulmaz. */
function sebo_pdz_dara_esitle(PDO $pdo, int $ref, ?array $yuk): void
{
    if (($yuk['islem'] ?? '') === 'iptal') return;
    $st = $pdo->prepare('UPDATE loading_pallets SET dara_kg = ?, net_kg = ? WHERE id = (SELECT loading_pallet_id FROM sebo_palet_bag_satir WHERE sebo_detay_ref = ?) AND kasa_adeti = ? AND ABS(brut_kg - ?) < 0.001');
    foreach (sebo_pd_ayna($pdo, $ref)['detay'] as $d) {
        $x = $yuk['detay'][(int)$d['sebo_ref']] ?? [];
        $st->execute([round((float)($x['dara']['yeni'] ?? $d['dara']), 3), round((float)($x['safi']['yeni'] ?? $d['safi']), 3), (int)$d['sebo_ref'],
            (int)round((float)($x['adet']['yeni'] ?? $d['adet'])), (float)($x['darali']['yeni'] ?? $d['darali'])]);
    }
}

/**
 * Ajan "yazıldı" dedi: yeni değerler aynaya da işlenir (ajanın sıradaki okuması aynısını getirir). ozet_hash boşaltılır ki okunan satır
 * atlanmasın. İptalde aynaya dokunulmaz: satırları, iptal SEBO'dan okununca eşleştirici kaldırır (önceki hâl bir kez saklansın).
 */
function sebo_pdz_aynaya_isle(PDO $pdo, int $id): void
{
    $r = sebo_gonderim_kayit_satir($pdo, SEBO_PDZ_MODUL, $id);
    $y = $r !== null && $r['durum'] === SeboKayitDurumu::ESITLENDI ? json_decode((string)$r['gonderim_yuku'], true) : null;
    if (!is_array($y) || $y['islem'] !== 'duzelt') return;
    $yaz = static function (string $tablo, array $degisen, array $tanim, int $ref, array $ek = []) use ($pdo): void {
        $d = array_map(static fn(array $v): mixed => $v['yeni'], array_intersect_key($degisen, $tanim)) + $ek;
        if (!$d) return;
        $pdo->prepare("UPDATE $tablo SET " . implode(', ', array_map(static fn(string $k): string => "$k = ?", array_keys($d))) . ' WHERE sebo_ref = ?')->execute([...array_values($d), $ref]);
    };
    foreach ($y['detay'] as $dref => $d) $yaz('sebo_palet_detaylari', $d, SEBO_PALET_DUZELT_DETAY, (int)$dref);
    $yaz('sebo_palet_fisleri', $y['degisen'], SEBO_DUZELTME_TANIM[SEBO_PDZ_MODUL], (int)$r['hedef_ref'],
        ['user_name' => $y['user_name'], 'user_act' => SEBO_DUZELTME_USER_ACT, 'user_time' => date('Y-m-d H:i:s'), 'ozet_hash' => '']);
}

/**
 * İş sonuçlandıysa bağı eşleştiriciye geri bırakır ve kaydı SEBO aynasından yeniden işletir: yazılamadıysa SEBO'daki değerler geri gelir;
 * yazıldıysa beklerken SEBO'dan gelmiş (atlanmış) başka değişiklik ya da iptal uygulanır. Eşleştirici meşgulse sonraki turda. Hata fırlatmaz: köprü yanıtı buna bağlı değildir.
 */
function sebo_pdz_birak(PDO $pdo, int $id): void
{
    try {
        $r = sebo_gonderim_kayit_satir($pdo, SEBO_PDZ_MODUL, $id);
        if ($r === null) return;
        $ref = (int)$r['hedef_ref'];
        if (sebo_duzeltme_acik_satirlar($pdo, SEBO_PDZ_MODUL, [$ref])) return;   // yeniden denenecek ya da arkasında yeni iş var
        $pdo->prepare("UPDATE sebo_palet_bag SET durum = 'eslesti', kaynak_ozet = 'geri_yukle' WHERE sebo_ref = ? AND durum = 'gonderimde'")->execute([$ref]);
        if (sebo_pe_acik($pdo)) sebo_pe_isle($pdo, [$ref], 1, true);
    } catch (Throwable $e) {
        error_log('[sebo_pdz_birak] ' . $id . ': ' . $e->getMessage());
    }
}

/** Yönetici düzeltme anahtarını kapattı: köprünün almadığı işler iptal edilir, fişler SEBO'daki hâline döner, kullanıcılar uyarılır. @return int iptal edilen iş */
function sebo_pdz_bekleyenleri_birak(PDO $pdo): int
{
    if (!sebo_pe_hazir($pdo) || !sebo_duzeltme_hazir($pdo)) return 0;
    $st = $pdo->prepare('SELECT d.id, d.durum, d.son_is_id FROM sebo_duzeltmeler d JOIN sebo_sync_jobs j ON j.id = d.son_is_id WHERE d.modul = ? AND j.durum IN (?, ?)');
    $st->execute([SEBO_PDZ_MODUL, SeboIsDurumu::KUYRUKTA, SeboIsDurumu::TEKRAR_DENE]);
    $n = 0;
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $pdo->beginTransaction();
        try {
            $u = $pdo->prepare('UPDATE sebo_sync_jobs SET durum = ?, guncelleme = ? WHERE id = ? AND durum IN (?, ?)');
            $u->execute([SeboIsDurumu::IPTAL, date('Y-m-d H:i:s'), (int)$r['son_is_id'], SeboIsDurumu::KUYRUKTA, SeboIsDurumu::TEKRAR_DENE]);
            $yol = [SeboKayitDurumu::GONDERIM_BEKLIYOR, SeboKayitDurumu::GONDERILIYOR, SeboKayitDurumu::GONDERIM_HATASI];
            if ($r['durum'] === SeboKayitDurumu::GONDERIM_HATASI) array_unshift($yol, SeboKayitDurumu::GONDERIM_HATASI);
            if ($u->rowCount() !== 1 || !sebo_gonderim_durum_yaz($pdo, (int)$r['id'], $yol, ['son_mesaj' => "Yönetici SEBO'ya yazmayı kapattı."], SEBO_PDZ_MODUL)) { $pdo->rollBack(); continue; }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        sebo_pdz_birak($pdo, (int)$r['id']);
        $n++;
    }
    return $n;
}

/** SEBO'da iptal edilen / edilmekte olan fişlerin bizdeki kayıtları (paletleri henüz kalkmamış olanlar) → listede gösterilmez. @return list<int> */
function sebo_pdz_gizli_kayitlar(PDO $pdo): array
{
    if (!sebo_pe_hazir($pdo) || !sebo_duzeltme_hazir($pdo)) return [];
    $st = $pdo->prepare("SELECT DISTINCT b.loading_record_id FROM sebo_duzeltmeler d JOIN sebo_palet_bag b ON b.sebo_ref = d.hedef_ref
        JOIN loading_pallets p ON p.loading_record_id = b.loading_record_id LEFT JOIN sebo_sync_jobs j ON j.id = d.son_is_id
        WHERE d.modul = ? AND d.gonderim_yuku LIKE '{\"islem\":\"iptal\"%' AND (d.durum IN (?, ?, ?) OR (d.durum = ? AND j.durum = ?))");
    $st->execute([SEBO_PDZ_MODUL, SeboKayitDurumu::GONDERIM_BEKLIYOR, SeboKayitDurumu::GONDERILIYOR, SeboKayitDurumu::ESITLENDI, SeboKayitDurumu::GONDERIM_HATASI, SeboIsDurumu::TEKRAR_DENE]);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}

/** Bu kullanıcının son 24 saatte SEBO'ya işlenemeyen (ve sonradan yenisi yapılmamış) değişiklikleri. @return list<string> ekran metinleri */
function sebo_pdz_hatalar(PDO $pdo, int $uid): array
{
    if (!sebo_duzeltme_hazir($pdo)) return [];
    $st = $pdo->prepare('SELECT d.*, f.belge_no FROM sebo_duzeltmeler d LEFT JOIN sebo_palet_fisleri f ON f.sebo_ref = d.hedef_ref LEFT JOIN sebo_sync_jobs j ON j.id = d.son_is_id
        WHERE d.modul = ? AND d.gonderen_id = ? AND d.created_at >= ? AND d.durum IN (?, ?) AND (j.durum IS NULL OR j.durum <> ?)
          AND NOT EXISTS (SELECT 1 FROM sebo_duzeltmeler y WHERE y.modul = d.modul AND y.hedef_ref = d.hedef_ref AND y.id > d.id AND y.durum <> ?) ORDER BY d.id DESC LIMIT 5');
    $st->execute([SEBO_PDZ_MODUL, $uid, date('Y-m-d H:i:s', time() - 86400), SeboKayitDurumu::GONDERIM_HATASI, SeboKayitDurumu::INCELEME_GEREKLI, SeboIsDurumu::TEKRAR_DENE, SeboKayitDurumu::YEREL_TASLAK]);
    $o = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $ne = str_starts_with((string)$r['gonderim_yuku'], '{"islem":"iptal"') ? 'silme işleminiz' : 'değişikliğiniz';
        $o[] = $r['durum'] === SeboKayitDurumu::INCELEME_GEREKLI
            ? "{$r['belge_no']} numaralı palet fişi: $ne SEBO'da kontrol edilmeli. " . $r['son_mesaj']
            : "{$r['belge_no']} numaralı palet fişi: $ne SEBO'ya işlenmedi, SEBO'daki değerler geri yüklendi. Neden: " . $r['son_mesaj'];
    }
    return $o;
}

/** Bekleyen iş varken köprü programı bu işi yapamayacak kadar eski mi? */
function sebo_pdz_ajan_eski(PDO $pdo): bool
{
    if (!sebo_duzeltme_hazir($pdo)) return false;
    $st = $pdo->prepare('SELECT COUNT(*) FROM sebo_sync_jobs WHERE modul = ? AND durum = ?');
    $st->execute([SEBO_PDZ_MODUL, SeboIsDurumu::KUYRUKTA]);
    if ((int)$st->fetchColumn() === 0) return false;
    $s = trim((string)$pdo->query('SELECT ajan_surum FROM sebo_kopru WHERE id = 1')->fetchColumn());
    return $s !== '' && version_compare($s, SEBO_PDZ_ASGARI_AJAN, '<');
}
