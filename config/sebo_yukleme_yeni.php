<?php
// =========================================================
// config/sebo_yukleme_yeni.php — Yükleme Planları'nda açılan araç yükleme fişi → SEBO'da yeni araç yüklemesi (v708; include-only)
//
// Akış: record_create / record_edit fişi kaydeder → AYNI transaction'da SEBO Gönderim yükleme taslağı + kuyruk işi (var olan 'arac_yukleme'
//   modülü ve yazıcısı) → ajan REF ayırınca (commit'ten ÖNCE) yerel_yukleme_kayit.sebo_ref dolar → yükleme SEBO aynasına gelince fiş
//   DEVREDİLİR (sebo_yn_devret): aynı kayıt SEBO yüklemesinin başlığı olur, listede iki kez görünmez, yerel alanları (Alıcı, Bölge …) kalır.
// Yazılamazsa fiş bizde kalır, listede "SEBO'ya yazılamadı" görünür; Düzenle ile kaydetmek yeniden gönderir, Sil bekleyen işi iptal eder.
// Kilitler: `yukleme_acik` + `duzeltme_acik` + `yukleme_oto` (hepsi VARSAYILAN KAPALI) · hedef veritabanı adı · eşleştirici + yükleme aynası ·
//   içerik izni ui.sebo.yukleme_gonder · SEBO kullanıcı ve kart eşlemeleri (eksikse fiş açılmaz, neden söylenir). Kapalıyken hiçbir şey değişmez.
// Tablo yalnız migrate.php › "SEBO Palet Eşleme" kartıyla kurulur. Test: php scripts/sebo_yukleme_yeni_e2e_smoke.php
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

require_once __DIR__ . '/sebo_yukleme_gonderim_core.php';
require_once __DIR__ . '/sebo_duzeltme_core.php';
require_once __DIR__ . '/sebo_yukleme_kayit.php';

/** @return array<string,string> bizdeki araç yükleme fişi ↔ SEBO Gönderim yükleme taslağı (yalnız ekleyici; ALTER / yabancı anahtar yok) */
function sebo_yn_tablolar(): array
{
    return ['sebo_yukleme_yeni' => "CREATE TABLE IF NOT EXISTS `sebo_yukleme_yeni` (
  `id`                  INT AUTO_INCREMENT PRIMARY KEY,
  `loading_record_id`   INT            NOT NULL,
  `gonderim_id`         INT            NOT NULL,
  `created_at`          DATETIME       NOT NULL,
  UNIQUE KEY `uq_syn_kayit` (`loading_record_id`),
  UNIQUE KEY `uq_syn_gonderim` (`gonderim_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC"];
}

function sebo_yn_hazir(PDO $pdo): bool
{
    static $var = [];
    $k = spl_object_id($pdo);
    if (isset($var[$k])) return true;
    try {
        $pdo->query('SELECT 1 FROM sebo_yukleme_yeni LIMIT 0');
        return $var[$k] = sebo_yukleme_gonderim_hazir($pdo) && sebo_ye_hazir($pdo) && syk_hazir($pdo) && yy_hazir($pdo);
    } catch (PDOException) {
        return false;
    }
}

/** Yeni araç yükleme fişi kendiliğinden SEBO'ya gidiyor mu? */
function sebo_yn_acik(PDO $pdo): bool
{
    if (!sebo_yn_hazir($pdo) || !sebo_ye_ekran_modu($pdo)) return false;
    $a = sebo_gonderim_ayar($pdo);
    return $a['yukleme_oto'] === '1' && $a['yukleme_acik'] === '1' && $a['duzeltme_acik'] === '1' && $a['hedef_db'] !== '';
}

/** Kaydın SEBO gönderimi (sebo_yukleme_gonderimleri satırı) ya da null. */
function sebo_yn_fis(PDO $pdo, int $rid): ?array
{
    if (!sebo_yn_hazir($pdo)) return null;
    $st = $pdo->prepare('SELECT g.* FROM sebo_yukleme_yeni y JOIN sebo_yukleme_gonderimleri g ON g.id = y.gonderim_id WHERE y.loading_record_id = ?');
    $st->execute([$rid]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** SEBO Gönderim taslağının bağlı olduğu araç yükleme fişi ya da null (elle açılmış taslak). */
function sebo_yn_kayit(PDO $pdo, int $gonderimId): ?int
{
    if (!sebo_yn_hazir($pdo)) return null;
    $st = $pdo->prepare('SELECT loading_record_id FROM sebo_yukleme_yeni WHERE gonderim_id = ?');
    $st->execute([$gonderimId]);
    $v = $st->fetchColumn();
    return $v === false ? null : (int)$v;
}

/**
 * Fiş şu an düzenlenemez / silinemez mi? null = serbest; değilse kullanıcıya gösterilecek neden.
 * (Kuyrukta bekleyen, taslak ya da yazılamamış fiş serbesttir: kaydedilince yeniden gönderilir.)
 */
function sebo_yn_engel(PDO $pdo, int $rid): ?string
{
    if (!yy_baslik_mi($pdo, $rid)) return null;   // devredilmiş fiş artık SEBO yüklemesidir
    $f = sebo_yn_fis($pdo, $rid);
    if ($f === null) return null;
    return match (true) {
        $f['durum'] === SeboKayitDurumu::INCELEME_GEREKLI && $f['sebo_ref'] === null => "Bu yüklemenin SEBO'ya yazılıp yazılmadığı belli değil; önce SEBO Gönderim ekranında incelenmeli.",
        $f['durum'] === SeboKayitDurumu::ESITLENDI, $f['durum'] === SeboKayitDurumu::INCELEME_GEREKLI => "Bu yükleme SEBO'ya yazıldı, SEBO'dan geri okunuyor; birkaç saniye sonra yeniden açın.",
        $f['durum'] === SeboKayitDurumu::GONDERIM_BEKLIYOR || sebo_gonderim_duzenlenebilir($f) => null,
        default => "Bu yükleme şu an SEBO'ya yazılıyor; birkaç saniye sonra yeniden deneyin.",
    };
}

/** Formdaki Firma / Nakliye Şirketi listesi: SEBO'ya eşlenmiş, aktif cari kartların adları. @return list<string> */
function sebo_yn_kart_adlari(PDO $pdo): array
{
    return array_values(array_unique(array_map(static fn(array $k): string => mb_substr($k['ad'], 0, 150),   // kaydın firma alanı 150 karakter
        array_filter(sebo_gonderim_secenekler($pdo, 'cari'), static fn(array $k): bool => !$k['pasif']))));
}

/**
 * Yükleme gönderimlerini sıraya sokar. Transaction'ın İLK sorgusu olmalı: MySQL'in REPEATABLE READ görüntüsü kilitten SONRA alınsın,
 * yoksa "palet başka gönderimde mi" denetimi beklediği öteki kaydı görmez.
 */
function sebo_yn_sirala(PDO $pdo): void
{
    $pdo->prepare('UPDATE sebo_gonderim_ayar SET deger = deger WHERE anahtar = ?')->execute(['yukleme_acik']);
}

/** Bekleyen gönderimi kuyruktan alır. @throws InvalidArgumentException ajan almış / yazılmış */
function sebo_yn_geri_al(PDO $pdo, int $rid, array $fis, int $uid): void
{
    if (($m = sebo_yn_engel($pdo, $rid)) !== null) throw new InvalidArgumentException($m);
    if ($fis['durum'] !== SeboKayitDurumu::GONDERIM_BEKLIYOR) return;
    try {
        sebo_gonderim_geri_al($pdo, (int)$fis['id'], $uid, SEBO_GONDERIM_MODUL_YUKLEME);
    } catch (InvalidArgumentException) {   // ajan bu arada aldı
        throw new InvalidArgumentException("Bu yükleme şu an SEBO'ya yazılıyor; birkaç saniye sonra yeniden deneyin.");
    }
}

/**
 * Kaydedilmiş araç yükleme fişini SEBO kuyruğuna koyar (daha önce konmuşsa yeni içerikle değiştirir). Çağıranın transaction'ı İÇİNDE çalışır:
 * eksik eşleme / yetki varsa fiş de kaydedilmez. Satır değerleri SEBO palet aynasından gelir (elle girilen palet değeri gönderilmez).
 * @throws InvalidArgumentException mesaj kullanıcıya gösterilir
 */
function sebo_yn_gonder(PDO $pdo, int $rid, int $uid): void
{
    if (!$pdo->inTransaction()) throw new LogicException('sebo_yn_gonder transaction içinde çağrılmalı.');
    if (!function_exists('icerik_can') || !icerik_can('sebo.yukleme_gonder')) throw new InvalidArgumentException("Araç yükleme fişi SEBO'ya da yazılıyor; araç yüklemesini SEBO'ya gönderme yetkiniz yok.");
    $eski = sebo_yn_fis($pdo, $rid);
    if ($eski !== null) sebo_yn_geri_al($pdo, $rid, $eski, $uid);
    $st = $pdo->prepare('SELECT * FROM loading_records WHERE id = ?');
    $st->execute([$rid]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    $kayitlar = yy_palet_kayitlari($pdo, $rid);
    // Yüklemenin kendi (palet fişsiz) paletleri: SEBO'da paletfisi_ref = 0 satırı olur (v762, sebo_yukleme_fissiz_detay).
    $_kendi = $pdo->prepare('SELECT COUNT(*) FROM loading_pallets WHERE loading_record_id = ?');
    $_kendi->execute([$rid]);
    $kendiSay = (int)$_kendi->fetchColumn();
    if (!$r || (!$kayitlar && $kendiSay === 0)) throw new InvalidArgumentException('Yüklemede palet yok.');
    if ($kendiSay > 0 && sebo_gonderim_ajan_eski($pdo, SEBO_FISSIZ_AJAN)) throw new InvalidArgumentException("Palet fişsiz paletin SEBO'ya yazılması için köprü programı " . SEBO_FISSIZ_AJAN . ' ya da üstü olmalı (yönetici: SEBO Eşleme › Köprü).');
    $bas = sebo_pe_baslangic($pdo);
    if ((string)$r['tarih'] < $bas) throw new InvalidArgumentException('Yükleme tarihi SEBO eşlemesinin başlangıcından (' . date('d.m.Y', strtotime($bas)) . ') önce olamaz.');   // listeden düşer, palet kilitleri açılırdı

    // Ad → SEBO'ya eşlenmiş kart (formdaki listeler de bunlardan kurulur: sebo_yn_kart_adlari).
    $bul = static function (string $tur, string $ad, string $etiket) use ($pdo): int {
        $kartlar = array_map(static fn(array $k): string => mb_substr($k['ad'], 0, 150), array_filter(sebo_gonderim_secenekler($pdo, $tur), static fn(array $k): bool => !$k['pasif']));
        $id = array_keys($kartlar, mb_substr($ad, 0, 150), true);   // önce birebir ad: yalnız yazımı benzeyen ikinci kart seçimi engellemesin
        if (!$id) $id = array_keys(array_filter($kartlar, static fn(string $x): bool => sebo_fold($x) === sebo_fold($ad)));
        if (count($id) !== 1) throw new InvalidArgumentException($id ? "$etiket adıyla birden çok kart var: $ad" : "$etiket SEBO'ya eşlenmiş kartlarda yok: $ad (listeden seçin ya da SEBO Eşleme ekranından eşleyin)");
        return $id[0];
    };
    $nakliyeci = trim((string)($r['nakliye_sirketi'] ?? ''));
    $tel = trim((string)($r['telefon'] ?? ''));
    if (mb_strlen($tel) > SEBO_DUZELTME_TANIM[SEBO_DUZELTME_YUKLEME]['sofor_tel'][1]) throw new InvalidArgumentException('Telefon en çok ' . SEBO_DUZELTME_TANIM[SEBO_DUZELTME_YUKLEME]['sofor_tel'][1] . ' karakter olabilir (SEBO sınırı).');
    // Not iki açıklama alanına sığdırılır (SEBO'nun Notlar alanı biçimli metindir, oraya yazılmaz).
    $not = trim(preg_replace('/\s+/u', ' ', (string)($r['etiket'] ?? '')) ?? '');
    $uz = SEBO_YUKLEME_SINIR['aciklama'];

    // Palet fişleri: her kaydın SEBO'daki fişi; bizde bekleyen düzeltmesi varsa SEBO'daki değerler eskidir, beklenir.
    [$w, $par] = syk_in($kayitlar, 'b.loading_record_id');
    $st = $pdo->prepare("SELECT b.loading_record_id, b.sebo_ref, b.durum FROM sebo_palet_bag b WHERE $w");
    $st->execute($par);
    $bag = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $b) $bag[(int)$b['loading_record_id']] = $b;
    $paletler = []; $yok = 0;
    foreach ($kayitlar as $k) {
        $b = $bag[$k] ?? null;
        if ($b !== null && $b['durum'] === 'gonderimde') throw new InvalidArgumentException("Seçilen palet fişlerinden birinin değişikliği SEBO'ya yazılıyor; birkaç saniye sonra yeniden kaydedin.");
        if ($b === null || $b['durum'] !== 'eslesti') { $yok++; continue; }
        $paletler[] = (int)$b['sebo_ref'];
    }
    if ($yok) throw new InvalidArgumentException("$yok palet fişinin SEBO'da karşılığı yok; SEBO'ya yazılacak yüklemeye alınamaz.");

    // SEBO yüklemesi tek depo / şube taşır: paletler tek depodaysa o, değilse kullanıcının seçili deposu.
    [$w, $par] = syk_in([...$kayitlar, $rid], 'loading_record_id');
    $st = $pdo->prepare("SELECT DISTINCT depo FROM loading_pallets WHERE $w AND depo <> ''");
    $st->execute($par);
    $depolar = array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN));
    $depo = count($depolar) === 1 ? $depolar[0] : (function_exists('active_depot') ? (string)active_depot() : '');
    if ($depo === '') throw new InvalidArgumentException('Yüklemenin deposu belirlenemedi: palet fişleri birden çok depoda, seçili depo yok.');

    $girdi = sebo_yukleme_gonderim_girdi([
        'tarih' => (string)$r['tarih'], 'parti_no' => $r['parti_no'], 'cari_id' => $bul('cari', (string)$r['firma'], 'Firma'), 'nakliyatci_id' => $nakliyeci !== '' ? $bul('cari', $nakliyeci, 'Nakliye şirketi') : null,
        'plaka' => $r['on_plaka'] ?? '', 'dorse' => $r['arka_plaka'] ?? '', 'sofor' => $r['sofor_adi'] ?? '',
        'aciklama' => trim(mb_substr($not, 0, $uz)), 'aciklama2' => trim(mb_substr($not, $uz)), 'depo_id' => $bul('depo', $depo, 'Depo'), 'sube_id' => $bul('sube', $depo, 'Şube'), 'palet' => $paletler,
    ]);
    $gid = sebo_yukleme_gonderim_kaydet($pdo, (int)($eski['id'] ?? 0), $girdi, $uid);
    if ($eski === null) $pdo->prepare('INSERT INTO sebo_yukleme_yeni (loading_record_id, gonderim_id, created_at) VALUES (?, ?, ?)')->execute([$rid, $gid, date('Y-m-d H:i:s')]);
    $pdo->prepare('UPDATE `' . YY_KAYIT . '` SET sebo_ref = NULL WHERE loading_record_id = ?')->execute([$rid]);   // önceki yarım deneme
    $sinir = (int)sebo_gonderim_ayar($pdo)['gunluk_sinir'];
    if ($sinir > 0 && sebo_gonderim_bugun_sayisi($pdo, SEBO_GONDERIM_MODUL_YUKLEME) >= $sinir) {   // sınır işi durdurmaz: fiş bizde kalır, gönderilmez
        $pdo->prepare('UPDATE sebo_yukleme_gonderimleri SET son_mesaj = ? WHERE id = ?')->execute(["Günlük gönderim sınırı doldu ($sinir).", $gid]);
        return;
    }
    sebo_yukleme_gonderim_gonder($pdo, $gid, $uid);
}

/** Bekleyen gönderimden vazgeçer (fiş bizde silindi ya da kendiliğinden gönderim kapandı): iş, taslak ve bağ kalkar. Transaction içinde çağrılır. */
function sebo_yn_vazgec(PDO $pdo, int $rid, int $uid): void
{
    $fis = sebo_yn_fis($pdo, $rid);
    if ($fis === null || !yy_baslik_mi($pdo, $rid)) return;
    sebo_yn_geri_al($pdo, $rid, $fis, $uid);
    $pdo->prepare('DELETE FROM sebo_yukleme_yeni WHERE loading_record_id = ?')->execute([$rid]);
    sebo_yukleme_gonderim_sil($pdo, (int)$fis['id'], $uid);
}

/** Ajan REF ayırdı (SEBO commit'inden önce): REF fişe yazılır. Hata fırlatırsa ajan SEBO'ya hiçbir şey yazmaz. */
function sebo_yn_rezerv(PDO $pdo, int $gonderimId, int $ref): void
{
    $rid = sebo_yn_kayit($pdo, $gonderimId);
    if ($rid === null) return;
    $st = $pdo->prepare('SELECT COUNT(*) FROM loading_records r JOIN `' . YY_KAYIT . '` k ON k.loading_record_id = r.id WHERE r.id = ?');
    $st->execute([$rid]);
    if ((int)$st->fetchColumn() === 0) throw new InvalidArgumentException('Araç yükleme fişi bizde silinmiş; SEBO\'ya yazılmayacak.');
    $pdo->prepare('UPDATE `' . YY_KAYIT . '` SET sebo_ref = ? WHERE loading_record_id = ?')->execute([$ref, $rid]);
}

/** İşin sonucu belli oldu: yazılmadıysa ayrılan REF fişten kalkar. Hata fırlatmaz: köprü yanıtı buna bağlı değildir. */
function sebo_yn_sonuc(PDO $pdo, int $gonderimId): void
{
    try {
        $rid = sebo_yn_kayit($pdo, $gonderimId);
        if ($rid === null) return;
        $fis = sebo_yn_fis($pdo, $rid);
        if ($fis !== null && $fis['sebo_ref'] === null) $pdo->prepare('UPDATE `' . YY_KAYIT . '` SET sebo_ref = NULL WHERE loading_record_id = ?')->execute([$rid]);
    } catch (Throwable $e) {
        error_log('[sebo_yn_sonuc] ' . $gonderimId . ': ' . $e->getMessage());
    }
}

/**
 * SEBO aynasına gelen yüklemeler: fiş SEBO yüklemesinin başlık kaydı olur (sebo_yukleme_kayit), palet kilitleri SEBO kilidine geçer
 * (yüklemeden önceki durum korunur), yerel bağ satırları kalkar. SEBO'da hemen iptal edilmiş yükleme de devredilir: kilit eşitleme
 * paletlerini serbest bırakır, yoksa fiş bizde kilitli kalırdı. Bir fişin hatası ötekileri ve kilit eşitlemeyi durdurmaz. Telefon SEBO'ya ayrı düzeltme olarak gider (yükleme ekleme yükünde yok).
 * @return int devredilen fiş sayısı
 */
function sebo_yn_devret(PDO $pdo): int
{
    if (!sebo_yn_hazir($pdo) || !sebo_yukleme_hazir($pdo)) return 0;
    $st = $pdo->query('SELECT k.loading_record_id AS rid, k.sebo_ref, y.belge_no, r.telefon, g.gonderen_id FROM `' . YY_KAYIT . '` k
        JOIN sebo_yukleme_fisleri y ON y.sebo_ref = k.sebo_ref
        JOIN loading_records r ON r.id = k.loading_record_id
        JOIN sebo_yukleme_yeni n ON n.loading_record_id = k.loading_record_id
        JOIN sebo_yukleme_gonderimleri g ON g.id = n.gonderim_id AND g.sebo_ref = k.sebo_ref
        WHERE NOT EXISTS (SELECT 1 FROM `' . SYK_TABLO . '` s WHERE s.sebo_ref = k.sebo_ref)');
    $n = 0;
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $f) {
        $rid = (int)$f['rid']; $ref = (int)$f['sebo_ref']; $simdi = date('Y-m-d H:i:s');
        $pdo->beginTransaction();
        try {
            $pdo->prepare('INSERT INTO `' . SYK_TABLO . '` (sebo_ref, loading_record_id, olusturma) VALUES (?, ?, ?)')->execute([$ref, $rid, $simdi]);
            $p = $pdo->prepare("SELECT b.palet_record_id, b.onceki_durum, b.onceki_locked_at, b.eklendi, g.sebo_ref FROM `" . YY_PALET . "` b
                JOIN sebo_palet_bag g ON g.loading_record_id = b.palet_record_id WHERE b.yukleme_record_id = ?");
            $p->execute([$rid]);
            $sil = $pdo->prepare('DELETE FROM sebo_yukleme_kilit WHERE loading_record_id = ?');
            $ins = $pdo->prepare('INSERT INTO sebo_yukleme_kilit (loading_record_id, palet_sebo_ref, yukleme_sebo_ref, onceki_durum, onceki_locked_at, kilit_zamani) VALUES (?, ?, ?, ?, ?, ?)');
            foreach ($p->fetchAll(PDO::FETCH_ASSOC) as $b) {
                $sil->execute([(int)$b['palet_record_id']]);
                $ins->execute([(int)$b['palet_record_id'], (int)$b['sebo_ref'], $ref, (string)$b['onceki_durum'], $b['onceki_locked_at'] ?: null, $b['eklendi']]);
            }
            $pdo->prepare('DELETE FROM `' . YY_PALET . '` WHERE yukleme_record_id = ?')->execute([$rid]);
            $pdo->prepare('DELETE FROM `' . YY_KAYIT . '` WHERE loading_record_id = ?')->execute([$rid]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('[sebo_yn_devret] ' . $rid . ' → ' . $ref . ': ' . $e->getMessage());
            continue;
        }
        $n++;
        if (function_exists('audit_log_event')) audit_log_event('sebo_devir', 'records', $rid, null, ['sebo_ref' => $ref]);
        if (trim((string)$f['telefon']) !== '') {
            try {
                sebo_duzeltme_kaydet($pdo, SEBO_DUZELTME_YUKLEME, $ref, (int)$f['belge_no'], ['sofor_tel' => ''], ['sofor_tel' => trim((string)$f['telefon'])], (int)$f['gonderen_id']);
            } catch (Throwable $e) {
                error_log('[sebo_yn_devret] telefon ' . $ref . ': ' . $e->getMessage());
            }
        }
    }
    return $n;
}

/** Liste rozeti: bizdeki yükleme fişlerinin SEBO durumu. @param list<int> $ridler @return array<int,array{0:string,1:string,2:string}> kayıt → [metin, sınıf, ipucu] */
function sebo_yn_rozetler(PDO $pdo, array $ridler): array
{
    if (!$ridler || !sebo_yn_hazir($pdo)) return [];
    $o = [];
    foreach (array_chunk(array_values(array_unique($ridler)), 500) as $c) {
        $st = $pdo->prepare('SELECT y.loading_record_id, g.durum, g.son_mesaj, g.sebo_belge_no, j.durum AS is_durum, s.sebo_ref AS devir FROM sebo_yukleme_yeni y JOIN sebo_yukleme_gonderimleri g ON g.id = y.gonderim_id
            LEFT JOIN sebo_sync_jobs j ON j.id = g.son_is_id LEFT JOIN `' . SYK_TABLO . '` s ON s.loading_record_id = y.loading_record_id WHERE y.loading_record_id IN (' . implode(',', array_fill(0, count($c), '?')) . ')');
        $st->execute($c);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $m = (string)$r['son_mesaj'];
            $o[(int)$r['loading_record_id']] = match (true) {
                $r['devir'] !== null => ["SEBO'da · " . (int)$r['sebo_belge_no'], 'sebo-cevrimici', "SEBO'ya yazıldı."],
                $r['durum'] === SeboKayitDurumu::YEREL_TASLAK => ["SEBO'ya gönderilmedi", 'sebo-yok', $m],
                $r['durum'] === SeboKayitDurumu::INCELEME_GEREKLI => ["SEBO'da kontrol edilmeli", 'sebo-yok', $m],
                $r['durum'] === SeboKayitDurumu::GONDERIM_HATASI && $r['is_durum'] !== SeboIsDurumu::TEKRAR_DENE => ["SEBO'ya yazılamadı", 'sebo-yok', $m . ' Düzenle ile kaydederseniz yeniden gönderilir.'],
                default => ["SEBO'ya yazılıyor", 'sebo-gecikmeli', 'Köprü programı açıksa birkaç saniye sürer.'],
            };
        }
    }
    return $o;
}

/** Bu kullanıcının son 24 saatte kaydettiği ve SEBO'ya yazılamayan araç yükleme fişleri. @return list<string> ekran metinleri */
function sebo_yn_hatalar(PDO $pdo, int $uid): array
{
    if (!sebo_yn_hazir($pdo)) return [];
    $st = $pdo->prepare('SELECT g.parti_no, g.durum, g.son_mesaj FROM sebo_yukleme_yeni y JOIN sebo_yukleme_gonderimleri g ON g.id = y.gonderim_id JOIN `' . YY_KAYIT . '` k ON k.loading_record_id = y.loading_record_id
        LEFT JOIN sebo_sync_jobs j ON j.id = g.son_is_id
        WHERE (g.gonderen_id = ? OR (g.gonderen_id IS NULL AND g.created_by = ?)) AND COALESCE(g.gonderim_zamani, g.created_at) >= ? AND g.durum IN (?, ?, ?) AND (j.durum IS NULL OR j.durum <> ?) ORDER BY g.id DESC LIMIT 5');
    $st->execute([$uid, $uid, date('Y-m-d H:i:s', time() - 86400), SeboKayitDurumu::YEREL_TASLAK, SeboKayitDurumu::GONDERIM_HATASI, SeboKayitDurumu::INCELEME_GEREKLI, SeboIsDurumu::TEKRAR_DENE]);
    return array_map(static fn(array $r): string => "{$r['parti_no']} partili araç yükleme fişiniz " . ($r['durum'] === SeboKayitDurumu::INCELEME_GEREKLI
        ? "SEBO'da kontrol edilmeli. " . $r['son_mesaj'] : "SEBO'ya yazılamadı. Düzenle'den kaydederseniz yeniden gönderilir. Neden: " . $r['son_mesaj']), $st->fetchAll(PDO::FETCH_ASSOC));
}
