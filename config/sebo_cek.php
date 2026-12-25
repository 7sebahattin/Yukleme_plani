<?php
// =========================================================
// config/sebo_cek.php — SEBO çek dekontu → bizim Çek (include-only; yalnız fonksiyon bildirir)
//
// İLK DİLİM: yalnız SEBO → biz (giriş / çıkış, ciro, düzeltme, iptal). Bizden SEBO'ya yazma sonraki dilimdir.
// Başlangıç tarihinden (cek_bas) ÖNCEKİ çek ve ciro portföye alınır ama CARİYE İŞLENMEZ (Logo'dan gelen bakiyede zaten vardır).
// SEBO'da banka adı tutulmaz; döviz alanı yoktur (TL). Ciro dışındaki hareketler (tahsil, teminat …) bekleyen olarak işaretlenir.
// Test: php scripts/sebo_cek_smoke.php
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

require_once __DIR__ . '/ceksenet_core.php';
require_once __DIR__ . '/sebo_stok_giris.php';

const SEBO_CEK_TIP_CIRO = 8;

/** Gerekli tablolar kurulu mu? */
function sebo_ck_hazir(PDO $pdo): bool
{
    return ceksenet_hazir($pdo) && cari_hazir($pdo) && stok_giris_sebo_bag_hazir($pdo, true, 'sebo_cek_bag') && sebo_ek_ayna_hazir($pdo, 'cek');
}

/** İçerik özeti: SEBO'da içerik değişmeden yeniden kaydedilen çek yeniden açılmasın. */
function sebo_ck_icerik(array $b, array $hareketler): string
{
    $h = [substr((string)$b['tarih'], 0, 10), (int)$b['cari_ref'], (float)$b['giren'], (float)$b['cikan'], substr((string)$b['vade'], 0, 10), trim((string)$b['evrak_no']), trim((string)$b['aciklama'])];
    foreach ($hareketler as $x) $h[] = [(int)$x['islem_tipi'], (int)$x['cari_ref'], substr((string)$x['tarih'], 0, 10)];
    return sha1((string)json_encode($h, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
}

/** Bizdeki evrakın geçerli hareketlerini sondan başa iptal eder (cari satırları da geri alınır). @throws InvalidArgumentException */
function sebo_ck_kapa(PDO $pdo, int $kayitId, string $neden): void
{
    $st = $pdo->prepare("SELECT id FROM ceksenet_hareketler WHERE kayit_id = ? AND durum = 'gecerli' ORDER BY id DESC");
    $st->execute([$kayitId]);
    foreach (array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)) as $hid) {
        $s = ceksenet_hareket_iptal($pdo, $hid, $neden, 0);
        if (empty($s['ok'])) throw new InvalidArgumentException((string)$s['hata']);
    }
}

/** Bir SEBO çekini bizdeki evrakla eşitler. */
function sebo_ck_esitle(PDO $pdo, array $b, array $hareketler, string $bas): void
{
    $ref = (int)$b['sebo_ref'];
    $st = $pdo->prepare('SELECT * FROM sebo_cek_bag WHERE sebo_ref = ?');
    $st->execute([$ref]);
    $bag = $st->fetchAll(PDO::FETCH_ASSOC)[0] ?? null;
    if ($bag === null) {
        $pdo->prepare("INSERT INTO sebo_cek_bag (sebo_ref, durum, created_at) VALUES (?, 'bekliyor', ?)")->execute([$ref, date('Y-m-d H:i:s')]);
        $st->execute([$ref]);
        $bag = $st->fetchAll(PDO::FETCH_ASSOC)[0];
    }
    $iptal = trim((string)$b['user_act']) === 'İptal';
    $icerik = sebo_ck_icerik($b, $hareketler);
    $eski = $bag['fis_id'] !== null ? ceksenet_kayit_oku($pdo, (int)$bag['fis_id']) : null;
    $canli = $eski !== null && $eski['durum'] !== 'iptal';
    if (!$iptal && $bag['durum'] === 'esit' && $bag['icerik'] === $icerik) return;   // değişmedi (bizde iptal edilen de geri açılmaz)
    if ($iptal && $bag['durum'] === 'iptal') return;

    $yaz = static function (array $alan) use ($pdo, $bag): void {
        $alan['updated_at'] = date('Y-m-d H:i:s');
        $pdo->prepare('UPDATE sebo_cek_bag SET ' . implode(', ', array_map(static fn(string $k): string => "$k = ?", array_keys($alan))) . ' WHERE id = ?')->execute([...array_values($alan), (int)$bag['id']]);
    };
    $damga = ['belge_no' => (int)$b['belge_no'], 'ayna_hash' => (string)$b['ozet_hash']];
    try {
        if ($iptal) {
            if ($canli) sebo_ck_kapa($pdo, (int)$eski['id'], 'SEBO\'da iptal edildi');
            $yaz(['durum' => 'iptal', 'neden' => ''] + $damga);
            return;
        }
        // Girdiler bizdeki kayda DOKUNULMADAN hazırlanır: açılamayacak bir değişiklik eldeki evrakı iptal etmesin.
        $giren = (float)$b['giren']; $cikan = (float)$b['cikan'];
        if (($giren > 0) === ($cikan > 0)) throw new InvalidArgumentException('Çekin tutarı yok ya da hem alınan hem verilen.');
        $cirolar = [];
        foreach ($hareketler as $x) {
            if ((int)$x['islem_tipi'] !== SEBO_CEK_TIP_CIRO) throw new InvalidArgumentException('Çekte henüz eşitlenmeyen bir hareket var (' . (SEBO_CEK_ISLEM_TIPLERI[(int)$x['islem_tipi']] ?? 'işlem ' . (int)$x['islem_tipi']) . ').');
            $cirolar[] = $x;
        }
        if (count($cirolar) > 1 || ($cirolar && $giren <= 0)) throw new InvalidArgumentException('Çekin ciro hareketleri bizdeki akışa uymuyor.');
        $kart = static fn(int $c): int => (int)sebo_sg_kart_bul($pdo, ['cari' => [(string)$c => true]])('cari', $c, 'Cari')['id'];
        $cari = $kart((int)$b['cari_ref']);
        $hedef = $cirolar ? $kart((int)$cirolar[0]['cari_ref']) : 0;
        $tarih = substr((string)$b['tarih'], 0, 10);
        $seri = trim((string)$b['evrak_no']) !== '' ? trim((string)$b['evrak_no']) : 'SEBO ' . (int)$b['belge_no'];

        if ($canli) sebo_ck_kapa($pdo, (int)$eski['id'], 'SEBO\'da değişti');
        $surum = (int)$bag['surum'] + 1;
        $s = ceksenet_bordro_kaydet($pdo, ['sinif' => 'cek', 'yon' => $giren > 0 ? 'alinan' : 'verilen', 'cari_id' => $cari, 'tarih' => $tarih,
            'aciklama' => mb_substr(trim((string)$b['aciklama']), 0, 500), 'istek_anahtari' => "CK$ref-$surum",
            'seri_no' => [mb_substr($seri, 0, 40)], 'vade' => [substr((string)$b['vade'], 0, 10)], 'tutar' => [number_format(max($giren, $cikan), 2, ',', '')], 'para_birimi' => ['TRY']],
            0, ['cari' => $tarih >= $bas]);
        if (empty($s['ok'])) throw new InvalidArgumentException((string)$s['hata']);
        $damga += ['fis_id' => (int)$s['id'], 'surum' => $surum];
        if ($cirolar) {
            $ct = substr((string)$cirolar[0]['tarih'], 0, 10);
            $c = ceksenet_islem_uygula($pdo, ['ids' => [(int)$s['id']], 'gecis' => 'ciro', 'tarih' => $ct, 'cari_id' => $hedef, 'istek_anahtari' => "CKC$ref-$surum"], 0, ['cari' => $ct >= $bas]);
            if (empty($c['ok'])) { sebo_ck_kapa($pdo, (int)$s['id'], 'SEBO cirosu işlenemedi'); throw new InvalidArgumentException((string)$c['hata']); }
        }
        $yaz(['durum' => 'esit', 'icerik' => $icerik, 'neden' => ''] + $damga);
    } catch (InvalidArgumentException $e) {
        $yaz(['durum' => 'bekliyor', 'neden' => mb_substr($e->getMessage(), 0, 300)] + $damga);
    }
}

/** Bekleyen SEBO çeklerini işler (ayna yazımından çağrılır); hiçbir zaman hata fırlatmaz. @return int işlenen çek */
function sebo_ck_tetik(PDO $pdo): int
{
    $n = 0; $kilit = false;
    try {
        $a = sebo_gonderim_ayar($pdo);
        if ($pdo->inTransaction() || $a['cek_oto'] !== '1' || $a['cek_bas'] === '') return 0;
        sebo_oto_cekirdekleri_yukle();
        if (!sebo_ck_hazir($pdo) || ($k = sebo_ek_ayna_kimlik($pdo, 'cek')) === null) return 0;
        foreach (['sebo_cek_dekontlari', 'sebo_cek_hareketleri'] as $tablo) {   // yarım okuma işlenmez
            $st = $pdo->prepare("SELECT COUNT(*) FROM $tablo WHERE tam_kimlik <> ?");
            $st->execute([$k]);
            if ((int)$st->fetchColumn() > 0) return 0;
        }
        if (!($kilit = sebo_sg_kilit($pdo, 0))) return 0;
        $hareket = [];
        foreach ($pdo->query('SELECT * FROM sebo_cek_hareketleri WHERE ilkdekont = 0 ORDER BY tarih, sebo_ref')->fetchAll(PDO::FETCH_ASSOC) as $x) $hareket[(int)$x['belge_ref']][] = $x;
        $bag = [];
        foreach ($pdo->query('SELECT * FROM sebo_cek_bag')->fetchAll(PDO::FETCH_ASSOC) as $x) $bag[(int)$x['sebo_ref']] = $x;
        $son = microtime(true) + SEBO_SG_TUR_SN;
        foreach ($pdo->query('SELECT * FROM sebo_cek_dekontlari ORDER BY tarih, sebo_ref')->fetchAll(PDO::FETCH_ASSOC) as $b) {
            $ref = (int)$b['sebo_ref']; $g = $bag[$ref] ?? null; $h = $hareket[$ref] ?? [];
            $iptal = trim((string)$b['user_act']) === 'İptal';
            if ($g === null && $iptal) continue;
            if ($g !== null && ($iptal ? $g['durum'] === 'iptal' : $g['durum'] === 'esit' && $g['icerik'] === sebo_ck_icerik($b, $h))) continue;
            if ($g !== null && $g['durum'] === 'bekliyor' && strtotime((string)$g['updated_at']) > time() - SEBO_SG_BEKLEME_SN) continue;
            if ($n >= SEBO_SG_TUR_AZAMI || microtime(true) > $son) break;
            try { sebo_ck_esitle($pdo, $b, $h, $a['cek_bas']); $n++; } catch (Throwable $e) { error_log("[sebo_ck] çek $ref: " . $e->getMessage()); }
        }
    } catch (Throwable $e) {
        error_log('[sebo_ck_tetik] ' . $e->getMessage());
    } finally {
        if ($kilit) sebo_sg_kilit_birak($pdo);
    }
    return $n;
}
