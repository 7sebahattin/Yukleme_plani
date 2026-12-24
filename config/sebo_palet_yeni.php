<?php
// =========================================================
// config/sebo_palet_yeni.php — Palet Fişleri'nde Ekle / Çoğalt → SEBO'da yeni palet fişi (v706; include-only)
//
// Akış: palet_fisleri.php kaydı açar → AYNI transaction'da SEBO Gönderim taslağı + kuyruk işi (var olan 'palet_fisi' modülü ve yazıcısı) →
//   ajan REF ayırınca (commit'ten ÖNCE) kayıt o REF'e bağlanır (sebo_palet_bag, 'gonderimde') → yazılınca bağ eşleştiriciye bırakılır.
//   Bağ REF ayrılırken kurulduğu için SEBO'dan geri okunan fiş ikinci kayıt AÇMAZ; eşleştirici bizdeki satırı sahiplenir (sebo_py_sahiplen).
// Yazılamazsa kayıt bizde kalır, listede "SEBO'ya yazılamadı" görünür; Düzelt ile kaydetmek yeniden gönderir, Sil bekleyen işi iptal eder.
// Kilitler: palet fişi gönderimi `acik` + `duzeltme_acik` + `palet_oto` (hepsi VARSAYILAN KAPALI) · hedef veritabanı adı · eşleştirici açık ·
//   içerik izni ui.sebo.gonder · SEBO kullanıcı ve kart eşlemeleri (eksikse kayıt açılmaz, neden söylenir). Kapalıyken hiçbir şey değişmez.
// Tablo yalnız migrate.php › "SEBO Palet Eşleme" kartıyla kurulur. Test: php scripts/sebo_palet_yeni_e2e_smoke.php
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

require_once __DIR__ . '/sebo_gonderim_core.php';
require_once __DIR__ . '/sebo_palet_duzelt_core.php';

/** @return array<string,string> bizdeki palet fişi kaydı ↔ SEBO Gönderim fişi (yalnız ekleyici; ALTER / yabancı anahtar yok) */
function sebo_py_tablolar(): array
{
    return ['sebo_palet_yeni' => "CREATE TABLE IF NOT EXISTS `sebo_palet_yeni` (
  `id`                  INT AUTO_INCREMENT PRIMARY KEY,
  `loading_record_id`   INT            NOT NULL,
  `gonderim_id`         INT            NOT NULL,
  `created_at`          DATETIME       NOT NULL,
  UNIQUE KEY `uq_spy_kayit` (`loading_record_id`),
  UNIQUE KEY `uq_spy_gonderim` (`gonderim_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC"];
}

function sebo_py_hazir(PDO $pdo): bool
{
    static $var = [];
    $k = spl_object_id($pdo);
    if (isset($var[$k])) return true;
    try {
        $pdo->query('SELECT 1 FROM sebo_palet_yeni LIMIT 0');
        return $var[$k] = sebo_gonderim_hazir($pdo);
    } catch (PDOException) {
        return false;
    }
}

/** Yeni fiş kendiliğinden SEBO'ya gidiyor mu? (sonucu bizdeki kayda eşleştirici işler; o kapalıyken gönderilmez) */
function sebo_py_acik(PDO $pdo): bool
{
    if (!sebo_pe_acik($pdo) || !sebo_py_hazir($pdo)) return false;
    $a = sebo_gonderim_ayar($pdo);
    return $a['palet_oto'] === '1' && $a['acik'] === '1' && $a['duzeltme_acik'] === '1' && $a['hedef_db'] !== '';
}

/** Kaydın SEBO gönderimi (sebo_gonderim_fisleri satırı) ya da null. */
function sebo_py_fis(PDO $pdo, int $rid): ?array
{
    if (!sebo_py_hazir($pdo)) return null;
    $st = $pdo->prepare('SELECT f.* FROM sebo_palet_yeni y JOIN sebo_gonderim_fisleri f ON f.id = y.gonderim_id WHERE y.loading_record_id = ?');
    $st->execute([$rid]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** SEBO Gönderim fişinin bağlı olduğu palet fişi kaydı ya da null (elle açılmış taslak). */
function sebo_py_kayit(PDO $pdo, int $gonderimId): ?int
{
    if (!sebo_py_hazir($pdo)) return null;
    $st = $pdo->prepare('SELECT loading_record_id FROM sebo_palet_yeni WHERE gonderim_id = ?');
    $st->execute([$gonderimId]);
    $v = $st->fetchColumn();
    return $v === false ? null : (int)$v;
}

/** Fiş SEBO'ya henüz yazılmadı mı? (yazılmışsa ya da SEBO'da REF'i varsa artık düzeltme / iptal yoluna aittir) */
function sebo_py_bekliyor(?array $fis): bool
{
    return $fis !== null && $fis['durum'] !== SeboKayitDurumu::ESITLENDI && !($fis['durum'] === SeboKayitDurumu::INCELEME_GEREKLI && $fis['sebo_ref'] !== null);
}

/** Bekleyen fiş değiştirilebilir mi? Kuyruktaki iş geri alınır. @throws InvalidArgumentException */
function sebo_py_geri_al(PDO $pdo, array $fis, int $uid): void
{
    if ($fis['durum'] === SeboKayitDurumu::INCELEME_GEREKLI) throw new InvalidArgumentException("Bu fişin SEBO'ya yazılıp yazılmadığı belli değil; önce SEBO Gönderim ekranında incelenmeli.");
    if ($fis['durum'] === SeboKayitDurumu::GONDERIM_BEKLIYOR) {
        try {
            sebo_gonderim_geri_al($pdo, (int)$fis['id'], $uid);
            return;
        } catch (InvalidArgumentException) {
            // ajan bu arada aldı: aşağıdaki mesaj
        }
    } elseif (sebo_gonderim_duzenlenebilir($fis)) {
        return;
    }
    throw new InvalidArgumentException("Bu fiş şu an SEBO'ya yazılıyor; birkaç saniye sonra yeniden deneyin.");
}

/**
 * Kaydedilmiş yeni palet fişini SEBO kuyruğuna koyar (daha önce konmuşsa yeni içerikle değiştirir). Çağıranın transaction'ı İÇİNDE çalışır:
 * eksik eşleme / yetki varsa kayıt da açılmaz. Dara ve net SEBO kuralıyla (kart ağırlıkları) hesaplanıp bizdeki satıra da yazılır.
 * $taslak = Çoğalt: kopya, açılan Düzelt penceresi kaydedilince / kapatılınca gönderilir (değiştirilmemiş kopya SEBO'ya gitmesin).
 * @throws InvalidArgumentException mesaj kullanıcıya gösterilir
 */
function sebo_py_gonder(PDO $pdo, int $rid, int $uid, bool $taslak = false): void
{
    if (!$pdo->inTransaction()) throw new LogicException('sebo_py_gonder transaction içinde çağrılmalı.');
    if (!function_exists('icerik_can') || !icerik_can('sebo.gonder')) throw new InvalidArgumentException("Yeni palet fişi SEBO'ya da yazılıyor; SEBO'ya gönderme yetkiniz yok.");
    $eski = sebo_py_fis($pdo, $rid);
    if ($eski !== null) {
        if (!sebo_py_bekliyor($eski)) throw new LogicException('Fiş SEBO\'ya zaten yazılmış.');
        sebo_py_geri_al($pdo, $eski, $uid);
    }
    $st = $pdo->prepare('SELECT * FROM loading_records WHERE id = ?');
    $st->execute([$rid]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    $st = $pdo->prepare('SELECT * FROM loading_pallets WHERE loading_record_id = ? ORDER BY sira_no, id');
    $st->execute([$rid]);
    $paletler = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$r || count($paletler) !== 1) throw new InvalidArgumentException("SEBO'ya yalnız tek satırlı yeni palet fişi yazılabilir.");
    $p = $paletler[0];

    $adla = static function (string $tablo, string $kolon, string $ad, string $etiket, string $ek = '') use ($pdo): int {
        if (trim($ad) === '') throw new InvalidArgumentException("$etiket boş bırakılamaz (SEBO'da zorunlu).");
        $st = $pdo->prepare("SELECT id FROM $tablo WHERE $kolon = ? AND aktif = 1$ek LIMIT 2");
        $st->execute([$ad]);
        $id = $st->fetchAll(PDO::FETCH_COLUMN);
        if (count($id) !== 1) throw new InvalidArgumentException($id ? "$etiket adıyla birden çok kart var: $ad" : "$etiket kartı bulunamadı: $ad");
        return (int)$id[0];
    };
    // Birim daralar SEBO kartından: SEBO programı da fişe kartın ağırlığını yazar.
    $agirlik = static function (string $tur, mixed $id, string $etiket) use ($pdo): float {
        if ((int)$id <= 0) throw new InvalidArgumentException("$etiket boş bırakılamaz (SEBO'da zorunlu).");
        $k = sebo_gonderim_secenekler($pdo, $tur)[(int)$id] ?? null;
        if ($k === null) throw new InvalidArgumentException("$etiket için birincil SEBO eşlemesi yok (SEBO Eşleme ekranından eşleyin).");
        if ($k['agirlik'] === null) throw new InvalidArgumentException("$etiket kartının SEBO'da ağırlığı yok; darası hesaplanamıyor.");
        return (float)$k['agirlik'];
    };
    if ((int)($p['mustahsil_id'] ?? 0) <= 0) throw new InvalidArgumentException("Müstahsil boş bırakılamaz (SEBO'da zorunlu).");
    $pltDara = $agirlik('palet', $p['palet_stok_id'], 'Palet');
    $ambDara = round($agirlik('ambalaj', $p['kasa_stok_id'], 'Kasa ambalaj'), 2);
    $brut = round((float)$p['brut_kg'], 3);
    $h = sebo_pd_hesapla([['adet' => (int)$p['kasa_adeti'], 'darali' => $brut, 'amb_dara' => $ambDara]], $pltDara)[0];
    $girdi = sebo_gonderim_girdi([
        'tarih' => (string)$r['tarih'], 'parti_no' => $r['parti_no'], 'cari_id' => $adla('cari_kartlar', 'unvan', (string)$r['firma'], 'Müşteri'),
        'palet_id' => $p['palet_stok_id'], 'plt_dara' => number_format($pltDara, 4, '.', ''), 'sube_id' => $adla('depolar', 'ad', (string)$p['depo'], 'Şube (depo)'),
        'aciklama' => $p['aciklama1'], 'aciklama2' => $p['aciklama2'],
        'satir' => [['mustahsil_id' => $p['mustahsil_id'], 'stok_id' => $adla('stok_kartlar', 'ad', (string)$p['urun_cinsi'], 'Ürün', " AND tip = 'urun'"), 'ambalaj_id' => $p['kasa_stok_id'],
            'amb_dara' => number_format($ambDara, 2, '.', ''), 'adet' => (string)(int)$p['kasa_adeti'], 'darali' => number_format($brut, 4, '.', ''), 'dara' => (string)$h['dara']]],
    ]);
    $pdo->prepare('UPDATE loading_pallets SET dara_kg = ?, net_kg = ? WHERE id = ?')->execute([$h['dara'], round($brut - $h['dara'], 3), (int)$p['id']]);
    $gid = sebo_gonderim_fis_kaydet($pdo, (int)($eski['id'] ?? 0), $girdi, $uid);
    if ($eski === null) $pdo->prepare('INSERT INTO sebo_palet_yeni (loading_record_id, gonderim_id, created_at) VALUES (?, ?, ?)')->execute([$rid, $gid, date('Y-m-d H:i:s')]);
    $sinir = (int)sebo_gonderim_ayar($pdo)['gunluk_sinir'];
    $dolu = !$taslak && $sinir > 0 && sebo_gonderim_bugun_sayisi($pdo) >= $sinir;   // sınır palet girişini durdurmaz: fiş bizde kalır, gönderilmez
    if ($taslak || $dolu) {
        $pdo->prepare('UPDATE sebo_gonderim_fisleri SET son_mesaj = ? WHERE id = ?')->execute([$dolu ? "Günlük gönderim sınırı doldu ($sinir)." : 'Kopya henüz kaydedilmedi.', $gid]);
        return;
    }
    sebo_gonderim_gonder($pdo, $gid, $uid);
}

/** Kayıt yeni fiş olarak SEBO'ya yazılmayı bekliyorsa başka ekrandan değiştirilemez: kuyruktaki yük eski kalır, değişiklik kaybolurdu. */
function sebo_py_engel(PDO $pdo, int $rid): ?string
{
    return sebo_py_bekliyor(sebo_py_fis($pdo, $rid)) ? "Bu palet fişi SEBO'ya yazılmayı bekliyor; Palet Fişleri ekranından düzeltin." : null;
}

/** SEBO'ya yazılmayı bekleyen yeni fişlerin kayıtları (araç yüklemesine seçilemez). @return list<int> */
function sebo_py_bekleyen_kayitlar(PDO $pdo): array
{
    if (!sebo_py_hazir($pdo)) return [];
    $st = $pdo->prepare('SELECT y.loading_record_id FROM sebo_palet_yeni y JOIN sebo_gonderim_fisleri f ON f.id = y.gonderim_id WHERE f.durum <> ? AND NOT (f.durum = ? AND f.sebo_ref IS NOT NULL)');
    $st->execute([SeboKayitDurumu::ESITLENDI, SeboKayitDurumu::INCELEME_GEREKLI]);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}

/** Bekleyen gönderimden vazgeçer (fiş bizde silindi ya da kendiliğinden gönderim kapandı): iş, taslak ve bağ kalkar. Transaction içinde çağrılır. */
function sebo_py_vazgec(PDO $pdo, int $rid, int $uid): void
{
    $fis = sebo_py_fis($pdo, $rid);
    if (!sebo_py_bekliyor($fis)) return;
    sebo_py_geri_al($pdo, $fis, $uid);
    $pdo->prepare('DELETE FROM sebo_palet_yeni WHERE loading_record_id = ?')->execute([$rid]);
    sebo_gonderim_fis_sil($pdo, (int)$fis['id'], $uid);
}

/** Ajan REF ayırdı (SEBO commit'inden önce): kayıt o REF'e bağlanır. Hata fırlatırsa ajan SEBO'ya hiçbir şey yazmaz. */
function sebo_py_rezerv(PDO $pdo, int $gonderimId, int $ref, int $belgeNo): void
{
    $rid = sebo_py_kayit($pdo, $gonderimId);
    if ($rid === null) return;
    $st = $pdo->prepare('SELECT COUNT(*) FROM loading_records WHERE id = ?');
    $st->execute([$rid]);
    if ((int)$st->fetchColumn() === 0) throw new InvalidArgumentException('Palet fişi bizde silinmiş; SEBO\'ya yazılmayacak.');
    $pdo->prepare("DELETE FROM sebo_palet_bag WHERE loading_record_id = ? AND durum = 'gonderimde'")->execute([$rid]);   // önceki yarım deneme
    sebo_pe_bag_yaz($pdo, $ref, ['loading_record_id' => $rid, 'sebo_belge_no' => $belgeNo, 'durum' => 'gonderimde', 'kaynak_ozet' => 'yeni']);
}

/** İşin sonucu belli oldu: yazıldıysa bağ eşleştiriciye bırakılır, yazılmadıysa kalkar. Hata fırlatmaz: köprü yanıtı buna bağlı değildir. */
function sebo_py_sonuc(PDO $pdo, int $gonderimId): void
{
    try {
        $rid = sebo_py_kayit($pdo, $gonderimId);
        if ($rid === null) return;
        $fis = sebo_py_fis($pdo, $rid);
        if ($fis['durum'] === SeboKayitDurumu::GONDERILIYOR) return;   // sonuç hâlâ belirsiz: REF SEBO'da aranıyor
        if (sebo_py_bekliyor($fis)) {
            $pdo->prepare("DELETE FROM sebo_palet_bag WHERE loading_record_id = ? AND durum = 'gonderimde'")->execute([$rid]);
            return;
        }
        $pdo->prepare("UPDATE sebo_palet_bag SET durum = 'eslesti' WHERE sebo_ref = ? AND loading_record_id = ? AND durum = 'gonderimde'")->execute([(int)$fis['sebo_ref'], $rid]);
        if (sebo_pe_acik($pdo)) sebo_pe_isle($pdo, [(int)$fis['sebo_ref']], 1, true);
    } catch (Throwable $e) {
        error_log('[sebo_py_sonuc] ' . $gonderimId . ': ' . $e->getMessage());
    }
}

/**
 * Eşleştirici: bizde açılıp SEBO'ya yazılmış fiş SEBO'dan ilk kez okunuyor → bizdeki satır SEBO detayına bağlanır (yeni satır açılmaz, satır kimliği korunur).
 * @return array<int,int> SEBO detay REF'i => loading_pallets.id
 */
function sebo_py_sahiplen(PDO $pdo, int $rid, int $seboRef, array $detay): array
{
    $fis = sebo_py_fis($pdo, $rid);
    if ($fis === null || (int)($fis['sebo_ref'] ?? 0) !== $seboRef) return [];
    $st = $pdo->prepare('SELECT id FROM loading_pallets WHERE loading_record_id = ? ORDER BY sira_no, id');
    $st->execute([$rid]);
    $id = $st->fetchAll(PDO::FETCH_COLUMN);
    if (count($id) !== 1 || !$detay) return [];
    $dref = (int)$detay[0]['sebo_ref'];
    $pdo->prepare('DELETE FROM sebo_palet_bag_satir WHERE sebo_detay_ref = ?')->execute([$dref]);
    $pdo->prepare('INSERT INTO sebo_palet_bag_satir (sebo_detay_ref, sebo_ref, loading_pallet_id, sira) VALUES (?, ?, ?, 0)')->execute([$dref, $seboRef, (int)$id[0]]);
    return [$dref => (int)$id[0]];
}

/** Liste için: SEBO'dan henüz geri okunmamış yeni fişler. @param list<int> $ridler @return array<int,array{ek:string,taslak:bool,acan:int,belge_no:?int,mesaj:string}> */
function sebo_py_durumlar(PDO $pdo, array $ridler): array
{
    if (!$ridler || !sebo_py_hazir($pdo)) return [];
    $o = [];
    foreach (array_chunk(array_values(array_unique($ridler)), 500) as $c) {
        $st = $pdo->prepare('SELECT y.loading_record_id, f.durum, f.created_by, f.sebo_belge_no, f.son_mesaj, j.durum AS is_durum FROM sebo_palet_yeni y JOIN sebo_gonderim_fisleri f ON f.id = y.gonderim_id
            LEFT JOIN sebo_sync_jobs j ON j.id = f.son_is_id WHERE y.loading_record_id IN (' . implode(',', array_fill(0, count($c), '?')) . ')');
        $st->execute($c);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $o[(int)$r['loading_record_id']] = [
                'ek' => match (true) {
                    $r['durum'] === SeboKayitDurumu::YEREL_TASLAK => "SEBO'ya gönderilmedi",
                    $r['durum'] === SeboKayitDurumu::INCELEME_GEREKLI => "SEBO'da kontrol edilmeli",
                    $r['durum'] === SeboKayitDurumu::GONDERIM_HATASI && $r['is_durum'] !== SeboIsDurumu::TEKRAR_DENE => "SEBO'ya yazılamadı",
                    default => "SEBO'ya yazılıyor",
                }, 'taslak' => $r['durum'] === SeboKayitDurumu::YEREL_TASLAK, 'acan' => (int)$r['created_by'],
                'belge_no' => $r['durum'] === SeboKayitDurumu::ESITLENDI && $r['sebo_belge_no'] !== null ? (int)$r['sebo_belge_no'] : null, 'mesaj' => (string)$r['son_mesaj'],
            ];
        }
    }
    return $o;
}

/** Bu kullanıcının son 24 saatte açtığı ve SEBO'ya yazılamayan yeni fişler. @return list<string> ekran metinleri */
function sebo_py_hatalar(PDO $pdo, int $uid): array
{
    if (!sebo_py_hazir($pdo)) return [];
    $st = $pdo->prepare('SELECT f.parti_no, f.durum, f.son_mesaj FROM sebo_palet_yeni y JOIN sebo_gonderim_fisleri f ON f.id = y.gonderim_id LEFT JOIN sebo_sync_jobs j ON j.id = f.son_is_id
        WHERE (f.gonderen_id = ? OR (f.gonderen_id IS NULL AND f.created_by = ?)) AND COALESCE(f.gonderim_zamani, f.created_at) >= ? AND f.durum IN (?, ?, ?) AND (j.durum IS NULL OR j.durum <> ?) ORDER BY f.id DESC LIMIT 5');
    $st->execute([$uid, $uid, date('Y-m-d H:i:s', time() - 86400), SeboKayitDurumu::YEREL_TASLAK, SeboKayitDurumu::GONDERIM_HATASI, SeboKayitDurumu::INCELEME_GEREKLI, SeboIsDurumu::TEKRAR_DENE]);
    return array_map(static fn(array $r): string => "{$r['parti_no']} partili yeni palet fişiniz " . ($r['durum'] === SeboKayitDurumu::INCELEME_GEREKLI
        ? "SEBO'da kontrol edilmeli. " . $r['son_mesaj'] : "SEBO'ya yazılamadı. Düzelt'ten kaydederseniz yeniden gönderilir. Neden: " . $r['son_mesaj']), $st->fetchAll(PDO::FETCH_ASSOC));
}
