<?php
// =========================================================
// config/sebo_cek.php — SEBO çek dekontu → bizim Çek (include-only; yalnız fonksiyon bildirir)
//
// İki yön: SEBO → biz (giriş / çıkış, ciro, düzeltme, iptal) ve biz → SEBO (yeni çek, ciro, giriş / çıkış iptali).
// Ciro geri alma yalnız SEBO'dan yapılır (SEBO'da satır silmek gerekir).
// Başlangıç tarihinden (cek_bas) ÖNCEKİ çek ve ciro portföye alınır ama CARİYE İŞLENMEZ (Logo'dan gelen bakiyede zaten vardır).
// SEBO'da banka adı tutulmaz; döviz alanı yoktur (TL). Ciro dışındaki hareketler (tahsil, teminat …) bekleyen olarak işaretlenir.
// Test: php scripts/sebo_cek_e2e_smoke.php
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

if (!function_exists('ceksenet_tablolar')) require_once __DIR__ . '/ceksenet_core.php';   // test köprüsü çekirdeği geçici kopyadan yükler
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

/** Bir SEBO çekini bizdeki evrakla eşitler. SEBO'da kesilmiş çekte pasif cari kabul edilir. */
function sebo_ck_esitle(PDO $pdo, array $b, array $hareketler, string $bas): void
{
    muhasebe_dis_belge_ile(static fn() => sebo_ck_esitle_ic($pdo, $b, $hareketler, $bas));
}

function sebo_ck_esitle_ic(PDO $pdo, array $b, array $hareketler, string $bas): void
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
    if (!$iptal && sebo_ck_bizden_bekliyor($pdo, $bag, $icerik)) return;   // bizden yazılan henüz okunmadı / yazılamadı
    if (!$iptal && $bag['durum'] === 'esit' && $bag['icerik'] === $icerik) return;   // değişmedi (bizde iptal edilen de geri açılmaz)
    if ($iptal && $bag['durum'] === 'iptal') return;

    $yaz = static fn(array $alan) => sebo_ck_bag_yaz($pdo, (int)$bag['id'], $alan);
    $damga = ['belge_no' => (int)$b['belge_no'], 'ayna_hash' => (string)$b['ozet_hash']];
    try {
        // Kapat + yeniden aç + ciro TEK transaction: biri olmazsa eldeki evrak olduğu gibi kalır.
        cari_tx($pdo, static function () use ($pdo, $b, $hareketler, $bas, $bag, $ref, $eski, $canli, $iptal, $icerik, $yaz, $damga): void {
            if ($canli) {
                $st = $pdo->prepare("SELECT COUNT(*) FROM ceksenet_hareketler WHERE kayit_id = ? AND durum = 'gecerli' AND islem NOT IN ('giris', 'cikis', 'ciro')");
                $st->execute([(int)$eski['id']]);
                if ((int)$st->fetchColumn() > 0) throw new InvalidArgumentException('Bu çekte burada SEBO\'ya gitmeyen bir işlem var (tahsil, teminat …); SEBO\'daki değişiklik üzerine yazılmadı.');
            }
            if ($iptal) {
                if ($canli) sebo_ck_kapa($pdo, (int)$eski['id'], 'SEBO\'da iptal edildi');
                $yaz(['durum' => 'iptal', 'neden' => ''] + $damga);
                return;
            }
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
            $ct = $cirolar ? substr((string)$cirolar[0]['tarih'], 0, 10) : '';
            $tarih = substr((string)$b['tarih'], 0, 10);
            $vade = substr((string)$b['vade'], 0, 10);
            $yon = $giren > 0 ? 'alinan' : 'verilen';
            $tutar = number_format(max($giren, $cikan), 2, ',', '');
            $evrak = trim((string)$b['evrak_no']);
            $surum = (int)$bag['surum'] + 1;
            $cirola = static function (int $kayitId) use ($pdo, $hedef, $ct, $bas, $ref, $surum): void {
                $c = ceksenet_islem_uygula($pdo, ['ids' => [$kayitId], 'gecis' => 'ciro', 'tarih' => $ct, 'cari_id' => $hedef, 'istek_anahtari' => "CKC$ref-$surum"], 0, ['cari' => $ct >= $bas]);
                if (empty($c['ok'])) throw new InvalidArgumentException((string)$c['hata']);
            };

            if ($canli) {
                $st = $pdo->prepare("SELECT id, islem, cari_id, tarih, aciklama FROM ceksenet_hareketler WHERE kayit_id = ? AND durum = 'gecerli' ORDER BY id");
                $st->execute([(int)$eski['id']]);
                $bizim = $st->fetchAll(PDO::FETCH_ASSOC);
                $ilk = $bizim[0] ?? null;
                $seri = trim((string)$eski['seri_no']);
                $ayni = $ilk !== null && $eski['yon'] === $yon && (int)$eski['cari_id'] === $cari
                    && cari_kurus((float)$eski['tutar']) === cari_kurus(max($giren, $cikan)) && substr((string)$eski['vade'], 0, 10) === $vade
                    && substr((string)$ilk['tarih'], 0, 10) === $tarih && sebo_sg_kes($ilk['aciklama'] ?? '', 100) === sebo_sg_kes($b['aciklama'] ?? '', 100)
                    && ($evrak !== '' ? tr_buyuk($seri) === tr_buyuk($evrak) : in_array($seri, ['', 'SEBO ' . (int)$b['belge_no']], true));
                if ($ayni) {   // başlık aynı: evraka (banka, borçlu …) dokunulmaz, yalnız ciro eşitlenir
                    $var = null;
                    foreach ($bizim as $x) if ($x['islem'] === 'ciro') $var = $x;
                    if ($var === null || !$cirolar || (int)$var['cari_id'] !== $hedef || substr((string)$var['tarih'], 0, 10) !== $ct) {
                        if ($var !== null) {
                            $s = ceksenet_hareket_iptal($pdo, (int)$var['id'], 'SEBO\'da değişti', 0);
                            if (empty($s['ok'])) throw new InvalidArgumentException((string)$s['hata']);
                        }
                        if ($cirolar) $cirola((int)$eski['id']);
                    }
                    $yaz(['durum' => 'esit', 'icerik' => $icerik, 'neden' => '', 'surum' => $surum] + $damga);
                    return;
                }
                sebo_ck_kapa($pdo, (int)$eski['id'], 'SEBO\'da değişti');
            }
            // Yeniden açarken SEBO'da tutulmayan bilgiler eski evraktan taşınır.
            $tasi = [];
            if ($eski !== null) {
                foreach (['banka_ad', 'sube', 'hesap_no', 'borclu', 'kefil', 'yer_adi', 'duzenleme_tarihi', 'karne_id'] as $k) {
                    $v = trim((string)($eski[$k] ?? ''));
                    if ($v === '' || ($k === 'duzenleme_tarihi' && substr($v, 0, 10) > $vade) || ($k === 'karne_id' && ($eski['yon'] !== $yon || (int)$v <= 0))) continue;
                    $tasi[$k] = [$v];
                }
            }
            $s = ceksenet_bordro_kaydet($pdo, ['sinif' => 'cek', 'yon' => $yon, 'cari_id' => $cari, 'tarih' => $tarih,
                'aciklama' => mb_substr(trim((string)$b['aciklama']), 0, 500), 'istek_anahtari' => "CK$ref-$surum",
                'seri_no' => [mb_substr($evrak !== '' ? $evrak : 'SEBO ' . (int)$b['belge_no'], 0, 40)], 'vade' => [$vade], 'tutar' => [$tutar], 'para_birimi' => ['TRY']] + $tasi,
                0, ['cari' => $tarih >= $bas]);
            if (empty($s['ok'])) throw new InvalidArgumentException((string)$s['hata']);
            if ($cirolar) $cirola((int)$s['id']);
            $yaz(['durum' => 'esit', 'icerik' => $icerik, 'neden' => '', 'fis_id' => (int)$s['id'], 'surum' => $surum] + $damga);
        });
    } catch (InvalidArgumentException $e) {
        $yaz(['durum' => 'bekliyor', 'neden' => mb_substr($e->getMessage(), 0, 300)] + $damga);
    }
}

/** SEBO'da olup buraya alınamayan (ya da güncellenemeyen) çekler. @return list<array<string,mixed>> */
function sebo_ck_bekleyenler(PDO $pdo): array
{
    if (!sebo_ck_hazir($pdo) || sebo_gonderim_ayar($pdo)['cek_oto'] !== '1') return [];
    return $pdo->query("SELECT h.belge_no, h.tarih, h.vade, h.evrak_no, h.giren, h.cikan, k.ad AS cari, b.neden FROM sebo_cek_bag b
        JOIN sebo_cek_dekontlari h ON h.sebo_ref = b.sebo_ref LEFT JOIN sebo_kartlar k ON k.tur = 'cari' AND k.sebo_ref = h.cari_ref
        WHERE b.durum = 'bekliyor' ORDER BY h.tarih DESC, h.sebo_ref DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
}

/** Listenin üstündeki "Buraya alınamayan SEBO çeki" bölümü (yalnız seçili yön: alınan / verilen). */
function sebo_ck_bekleyen_html(PDO $pdo, string $yon): string
{
    try { sebo_oto_cekirdekleri_yukle(); $l = sebo_ck_bekleyenler($pdo); } catch (Throwable $e) { error_log('[sebo_ck] bekleyen: ' . $e->getMessage()); return ''; }
    $l = array_values(array_filter($l, static fn(array $r): bool => ((float)$r['cikan'] > 0) === ($yon === 'verilen')));
    if (!$l) return '';
    $o = '';
    foreach ($l as $r) {
        $tutar = max((float)$r['giren'], (float)$r['cikan']);
        $o .= '<li><b>SEBO ' . (int)$r['belge_no'] . '</b> · ' . h(implode(' · ', array_filter([
            trim((string)$r['cari']), trim((string)$r['evrak_no']), 'Vade ' . date('d.m.Y', (int)strtotime((string)$r['vade'])), cari_tutar_bicim(cari_kurus($tutar), 'TRY'),
        ]))) . '<small>' . h((string)$r['neden']) . '</small></li>';
    }
    return '<details class="cs-sebo-bekleyen"><summary>Buraya alınamayan SEBO çeki: ' . count($l) . '</summary><p>Eksik kart <a href="sebo_esleme.php">SEBO Eşleme</a>\'de kendiliğinden açılır, çek ardından gelir. Kalanların nedeni altında yazar.</p><ul>' . $o . '</ul></details>';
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
        // Önce yeni / değişenler, sonra en uzun süredir bekleyenler: eşlenemeyen eski çekler kuyruğu tıkamasın.
        $sira = $pdo->query('SELECT * FROM sebo_cek_dekontlari ORDER BY tarih, sebo_ref')->fetchAll(PDO::FETCH_ASSOC);
        $anahtar = static fn(array $b): string => ($g = $bag[(int)$b['sebo_ref']] ?? null) !== null && $g['durum'] === 'bekliyor' ? '1' . (string)$g['updated_at'] : '0';
        usort($sira, static fn(array $x, array $y): int => strcmp($anahtar($x), $anahtar($y)));
        foreach ($sira as $b) {
            $ref = (int)$b['sebo_ref']; $g = $bag[$ref] ?? null; $h = $hareket[$ref] ?? [];
            $iptal = trim((string)$b['user_act']) === 'İptal';
            if ($g === null && $iptal) continue;
            if ($g !== null && ($iptal ? $g['durum'] === 'iptal' : $g['durum'] === 'esit' && $g['icerik'] === sebo_ck_icerik($b, $h))) continue;
            if ($g !== null && !$iptal && sebo_ck_bizden_bekliyor($pdo, $g, sebo_ck_icerik($b, $h))) continue;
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

// ---------------------------------------------------------------------------
// Biz → SEBO
// ---------------------------------------------------------------------------

/**
 * Bizden yazılan (ya da yazılamayan) evrak: SEBO'daki hâl beklenenle aynı olunca 'esit' olur, o zamana kadar gelen eski hâl uygulanmaz.
 * @return bool true = bu turda dokunma
 */
function sebo_ck_bizden_bekliyor(PDO $pdo, array $bag, string $icerik): bool
{
    if (!in_array($bag['durum'], ['gidiyor', 'yazildi', 'farkli', 'hata'], true)) return false;
    if ($bag['durum'] === 'farkli') return $bag['icerik'] === $icerik;   // SEBO aynı kaldıkça uyarı durur; SEBO'da değişirse SEBO kazanır
    if ($bag['icerik'] === $icerik && $bag['durum'] !== 'gidiyor') {
        sebo_ck_bag_yaz($pdo, (int)$bag['id'], ['durum' => 'esit', 'neden' => '']);
        return true;
    }
    return $bag['durum'] !== 'yazildi' || strtotime((string)$bag['updated_at']) > time() - 600;
}

function sebo_ck_bag_yaz(PDO $pdo, int $id, array $alan): void
{
    $alan['updated_at'] = date('Y-m-d H:i:s');
    $pdo->prepare('UPDATE sebo_cek_bag SET ' . implode(', ', array_map(static fn(string $k): string => "$k = ?", array_keys($alan))) . ' WHERE id = ?')->execute([...array_values($alan), $id]);
}

/** SEBO'daki çekin cirosuz hâlinin özeti (ciro SEBO'ya gitmediyse SEBO'da bu vardır). */
function sebo_ck_sade_icerik(PDO $pdo, int $ref): string
{
    $st = $pdo->prepare('SELECT * FROM sebo_cek_dekontlari WHERE sebo_ref = ?');
    $st->execute([$ref]);
    $b = $st->fetchAll(PDO::FETCH_ASSOC)[0] ?? null;
    return $b === null ? '' : sebo_ck_icerik($b, []);
}

/**
 * cek_kaydet.php, ciro UYGULANMADAN önce: çek henüz SEBO'ya yazılıyorsa ciro beklemeli (yoksa SEBO'ya hiç gitmez).
 * @param array<string,mixed> $P istek @return array<string,mixed>|null null = engel yok
 */
function sebo_ck_ciro_engel(PDO $pdo, array $P): ?array
{
    if ((string)($P['gecis'] ?? '') !== 'ciro') return null;
    try {
        sebo_oto_cekirdekleri_yukle();
        if (sebo_ck_acik($pdo) === null) return null;
        foreach (array_map('intval', (array)($P['ids'] ?? [$P['id'] ?? 0])) as $id) {
            $b = sebo_ck_bag($pdo, $id);
            if ($b !== null && (ceksenet_kayit_oku($pdo, $id)['durum'] ?? '') === 'portfoy' && in_array($b['durum'], ['gidiyor', 'yazildi'], true)) return stok_hata('Çek henüz SEBO\'ya yazılıyor; birkaç saniye sonra ciro edin.');
        }
    } catch (Throwable $e) {
        error_log('[sebo_ck] ciro engeli: ' . $e->getMessage());
    }
    return null;
}

/** Bizdeki evrakın SEBO bağı (yoksa null). */
function sebo_ck_bag(PDO $pdo, int $kayitId): ?array
{
    $st = $pdo->prepare('SELECT * FROM sebo_cek_bag WHERE fis_id = ? ORDER BY id DESC LIMIT 1');
    $st->execute([$kayitId]);
    return $st->fetchAll(PDO::FETCH_ASSOC)[0] ?? null;
}

/** Bizden SEBO'ya yazma açık mı? Açıksa çeklerin ilk eşitlenecek tarihi. */
function sebo_ck_acik(PDO $pdo): ?string
{
    sebo_oto_cekirdekleri_yukle();
    if (!sebo_ck_hazir($pdo) || !sebo_duzeltme_hazir($pdo)) return null;
    $a = sebo_gonderim_ayar($pdo);
    return $a['cek_oto'] === '1' && $a['cek_bas'] !== '' && $a['duzeltme_acik'] === '1' && $a['hedef_db'] !== '' ? (string)$a['cek_bas'] : null;
}

/** Ortak engeller. @return string SEBO kullanıcı adı @throws InvalidArgumentException */
function sebo_ck_yazan(PDO $pdo, int $uid): string
{
    if (!function_exists('icerik_can') || !icerik_can('sebo.cek')) throw new InvalidArgumentException('SEBO\'ya çek yazma izniniz yok.');
    $kul = sebo_gonderim_kullanici($pdo, $uid);
    if ($kul === null) throw new InvalidArgumentException('kullanıcınızın SEBO karşılığı yok (SEBO Eşleme › Kullanıcı sekmesinde eşleyin).');
    return $kul;
}

/** Yeni çeki SEBO'ya yazmak üzere kuyruğa koyar. @throws InvalidArgumentException */
function sebo_ck_gonder(PDO $pdo, int $kayitId, int $uid): void
{
    if (($bas = sebo_ck_acik($pdo)) === null) throw new InvalidArgumentException('eşitleme kapalı.');
    $k = ceksenet_kayit_oku($pdo, $kayitId);
    if ($k === null || $k['sinif'] !== 'cek' || !in_array($k['durum'], ['portfoy', 'verildi'], true)) throw new InvalidArgumentException('yalnız portföydeki ya da verilen çek gönderilir.');
    if ($k['para_birimi'] !== 'TRY') throw new InvalidArgumentException('SEBO çek dekontunda döviz yok (yalnız TL).');
    $st = $pdo->prepare("SELECT tarih, aciklama FROM ceksenet_hareketler WHERE kayit_id = ? AND durum = 'gecerli' AND islem IN ('giris', 'cikis') ORDER BY id LIMIT 1");
    $st->execute([$kayitId]);
    $h = $st->fetchAll(PDO::FETCH_ASSOC)[0] ?? null;
    if ($h === null || substr((string)$h['tarih'], 0, 10) < $bas) throw new InvalidArgumentException('tarihi eşitleme başlangıcından (' . date('d.m.Y', (int)strtotime($bas)) . ') önce.');
    $seri = trim((string)$k['seri_no']);
    if (mb_strlen($seri) > 15) throw new InvalidArgumentException('çek numarası SEBO\'da en çok 15 karakter olabilir.');
    $bag = sebo_ck_bag($pdo, $kayitId);
    if ($bag !== null && $bag['durum'] !== 'hata') throw new InvalidArgumentException('çek zaten SEBO\'da.');
    $kul = sebo_ck_yazan($pdo, $uid);
    $a = sebo_gonderim_ayar($pdo);
    $sube = (int)($pdo->query("SELECT sube_ref FROM sebo_cek_dekontlari WHERE sube_ref > 0 AND COALESCE(user_act, '') <> 'İptal' ORDER BY tarih DESC, sebo_ref DESC LIMIT 1")->fetchColumn() ?: 1);
    $alinan = $k['yon'] === 'alinan';
    $tutar = number_format((float)$k['tutar'], 4, '.', '');
    $yuk = ['islem' => 'ekle', 'hedef_ref' => -$kayitId, 'user_name' => $kul, 'user_act' => $a['user_act'], 'belge_kapsam' => $a['belge_kapsam'], 'fis' => [
        'tarih' => substr((string)$h['tarih'], 0, 10), 'cari_ref' => sebo_sg_sebo_ref($pdo, 'cari', (int)$k['cari_id'], 'cari'), 'sube_ref' => $sube,
        'giren' => $alinan ? $tutar : '0.0000', 'cikan' => $alinan ? '0.0000' : $tutar, 'vade' => substr((string)$k['vade'], 0, 10),
        'evrak_no' => $seri, 'aciklama' => sebo_sg_kes($h['aciklama'] ?? '', 100)]];
    $icerik = sebo_ck_icerik($yuk['fis'], []);
    stok_tx($pdo, static function () use ($pdo, $kayitId, $yuk, $uid, $bag, $icerik): void {
        sebo_sg_kuyruk($pdo, 'cek', -$kayitId, $yuk, $uid);
        if ($bag === null) $pdo->prepare("INSERT INTO sebo_cek_bag (fis_id, durum, icerik, created_at, updated_at) VALUES (?, 'gidiyor', ?, ?, ?)")->execute([$kayitId, $icerik, date('Y-m-d H:i:s'), date('Y-m-d H:i:s')]);
        else sebo_ck_bag_yaz($pdo, (int)$bag['id'], ['durum' => 'gidiyor', 'sebo_ref' => null, 'icerik' => $icerik, 'neden' => '']);
    });
}

/** SEBO'daki çeke yazılacak işin dayandığı ayna satırı. @return array{0:array<string,mixed>,1:list<array<string,mixed>>} @throws InvalidArgumentException */
function sebo_ck_ayna(PDO $pdo, array $bag): array
{
    if ($bag['durum'] !== 'esit' || $bag['sebo_ref'] === null) throw new InvalidArgumentException('çekin SEBO\'daki hâli henüz buraya gelmedi; birkaç saniye sonra yeniden deneyin.');
    $st = $pdo->prepare('SELECT * FROM sebo_cek_dekontlari WHERE sebo_ref = ?');
    $st->execute([(int)$bag['sebo_ref']]);
    $b = $st->fetchAll(PDO::FETCH_ASSOC)[0] ?? null;
    if ($b === null || trim((string)$b['user_act']) === 'İptal') throw new InvalidArgumentException('çek SEBO\'da iptal edilmiş.');
    $st = $pdo->prepare('SELECT * FROM sebo_cek_hareketleri WHERE belge_ref = ? AND ilkdekont = 0 ORDER BY tarih, sebo_ref');
    $st->execute([(int)$bag['sebo_ref']]);
    $h = $st->fetchAll(PDO::FETCH_ASSOC);
    if ($h) throw new InvalidArgumentException('çekte SEBO\'da zaten bir hareket var.');
    return [$b, $h];
}

/** Ciroyu SEBO'ya yazmak üzere kuyruğa koyar (bizde uygulandıktan sonra). @throws InvalidArgumentException */
function sebo_ck_gonder_ciro(PDO $pdo, array $bag, int $cariId, string $tarih, int $uid): void
{
    [$b] = sebo_ck_ayna($pdo, $bag);
    $kul = sebo_ck_yazan($pdo, $uid);
    $hedef = sebo_sg_sebo_ref($pdo, 'cari', $cariId, 'ciro edilen cari');
    $yuk = ['islem' => 'ciro', 'hedef_ref' => (int)$bag['sebo_ref'], 'belge_no' => (int)$b['belge_no'], 'user_name' => $kul, 'user_act' => sebo_gonderim_ayar($pdo)['user_act'],
        'giren' => number_format((float)$b['giren'], 4, '.', ''), 'cari_ref' => $hedef, 'tarih' => $tarih, 'sube_ref' => max(1, (int)$b['sube_ref'])];
    $icerik = sebo_ck_icerik($b, [['islem_tipi' => SEBO_CEK_TIP_CIRO, 'cari_ref' => $hedef, 'tarih' => $tarih]]);
    stok_tx($pdo, static function () use ($pdo, $bag, $yuk, $uid, $icerik): void {
        sebo_sg_kuyruk($pdo, 'cek', (int)$bag['sebo_ref'], $yuk, $uid);
        sebo_ck_bag_yaz($pdo, (int)$bag['id'], ['durum' => 'gidiyor', 'icerik' => $icerik, 'neden' => '']);
    });
}

/**
 * cek_kaydet.php bordro_kaydet / islem_uygula sonrası: SEBO'ya yollar; gidemiyorsa nedeni uyarıya ekler. Bizdeki kayıt her durumda geçerlidir.
 * @param array<string,mixed> $s çekirdek dönüşü @param array<string,mixed> $P istek
 */
function sebo_ck_sonra(PDO $pdo, array $s, array $P, int $uid): array
{
    if (empty($s['ok']) || !empty($s['tekrar'])) return $s;
    $hatalar = [];
    try {
        if (($s['sinif'] ?? '') !== 'cek' || sebo_ck_acik($pdo) === null) return $s;
        $gecis = (string)($P['islem'] ?? '') === 'bordro_kaydet' ? '' : (string)($P['gecis'] ?? '');
        foreach (array_map('intval', (array)($s['idler'] ?? [])) as $id) {
            try {
                if ($gecis === '') { sebo_ck_gonder($pdo, $id, $uid); continue; }
                $bag = sebo_ck_bag($pdo, $id);
                if ($bag === null || $bag['durum'] === 'iptal') continue;   // SEBO'da olmayan eski çek
                if ($gecis !== 'ciro') { $hatalar[] = 'Bu işlem SEBO\'ya gitmez; SEBO\'da ayrıca yapın.'; continue; }
                $st = $pdo->prepare("SELECT cari_id, tarih FROM ceksenet_hareketler WHERE kayit_id = ? AND islem = 'ciro' AND durum = 'gecerli' ORDER BY id DESC LIMIT 1");
                $st->execute([$id]);
                $h = $st->fetchAll(PDO::FETCH_ASSOC)[0];
                try {
                    sebo_ck_gonder_ciro($pdo, $bag, (int)ceksenet_kayit_oku($pdo, $id)['yer_cari_id'], substr((string)$h['tarih'], 0, 10), $uid);
                } catch (InvalidArgumentException $e) {
                    if ($bag['durum'] === 'esit') sebo_ck_bag_yaz($pdo, (int)$bag['id'], ['durum' => 'farkli', 'neden' => mb_substr($e->getMessage(), 0, 300)]);
                    throw $e;
                }
            } catch (InvalidArgumentException $e) {
                $hatalar[] = 'SEBO\'ya yazılmadı: ' . $e->getMessage();
            }
        }
    } catch (Throwable $e) {
        error_log('[sebo_ck_sonra] ' . $e->getMessage());
        $hatalar[] = 'SEBO\'ya yazılamadı.';
    }
    if ($hatalar) $s['uyari'] = implode(' · ', array_filter([(string)($s['uyari'] ?? ''), ...array_unique($hatalar)]));
    return $s;
}

/**
 * cek_kaydet.php hareket_iptal: çek SEBO'daysa giriş / çıkış iptali önce SEBO'da yapılır (bizdeki SEBO onaylayınca iptal olur),
 * ciro geri alma SEBO'dan yapılır. @return array<string,mixed>|null null = SEBO ile ilgisi yok; çağıran ceksenet_hareket_iptal ile sürdürür
 */
function sebo_ck_iptal(PDO $pdo, int $hareketId, string $neden, int $uid): ?array
{
    $st = $pdo->prepare("SELECT h.kayit_id, h.islem, k.sinif, k.yon, k.portfoy_no, k.depo FROM ceksenet_hareketler h JOIN ceksenet_kayitlar k ON k.id = h.kayit_id WHERE h.id = ? AND h.durum = 'gecerli'");
    $st->execute([$hareketId]);
    $h = $st->fetchAll(PDO::FETCH_ASSOC)[0] ?? null;
    if ($h === null || $h['sinif'] !== 'cek' || !in_array($h['islem'], ['giris', 'cikis', 'ciro'], true)) return null;
    // Görünmeyen depo ya da son olmayan hareket: SEBO'ya dokunulmaz; olağan hata mesajını ceksenet_hareket_iptal verir.
    if (!ceksenet_gorunur($h)) return null;
    $st = $pdo->prepare("SELECT MAX(id) FROM ceksenet_hareketler WHERE kayit_id = ? AND durum = 'gecerli'");
    $st->execute([(int)$h['kayit_id']]);
    if ((int)$st->fetchColumn() !== $hareketId) return null;
    sebo_oto_cekirdekleri_yukle();
    if (!sebo_ck_hazir($pdo) || ($bag = sebo_ck_bag($pdo, (int)$h['kayit_id'])) === null || $bag['durum'] === 'iptal') return null;
    if (mb_strlen(trim($neden)) < 3 || mb_strlen($neden) > 500) return null;   // olağan hata mesajı
    $ref = $bag['sebo_ref'] !== null ? (int)$bag['sebo_ref'] : null;
    $is = sebo_duzeltme_acik_satirlar($pdo, 'cek', $ref ? [-(int)$h['kayit_id'], $ref] : [-(int)$h['kayit_id']])[0] ?? null;
    if ($is !== null && !sebo_sg_geri_cek($pdo, 'cek', $is, 'Çek bizde iptal edildi.')) return stok_hata('Çek şu anda SEBO\'ya yazılıyor; birkaç saniye sonra yeniden deneyin.');
    if (in_array($bag['durum'], ['gidiyor', 'hata'], true) && ($is === null || $is['yuk']['islem'] === 'ekle')) {   // SEBO'da henüz yok
        if ($h['islem'] !== 'ciro') sebo_ck_bag_yaz($pdo, (int)$bag['id'], ['durum' => 'iptal', 'sebo_ref' => null]);
        return null;
    }
    if ($h['islem'] === 'ciro') {
        if ($is !== null && $is['yuk']['islem'] === 'ciro') {   // ciro SEBO'ya hiç gitmedi: yalnız bizde geri alınır
            sebo_ck_bag_yaz($pdo, (int)$bag['id'], ['durum' => 'esit', 'icerik' => sebo_ck_sade_icerik($pdo, (int)$ref), 'neden' => '']);
            return null;
        }
        if ($bag['durum'] === 'farkli') {   // ciro SEBO'da yok: bizde geri alınınca iki taraf aynı
            sebo_ck_bag_yaz($pdo, (int)$bag['id'], ['durum' => 'esit', 'icerik' => sebo_ck_sade_icerik($pdo, (int)$ref), 'neden' => '']);
            return null;
        }
        if (sebo_ck_acik($pdo) === null) return null;
        return stok_hata('Ciro SEBO\'da da kayıtlı. Ciroyu SEBO\'dan geri alın; buraya kendiliğinden gelir.');
    }
    if (sebo_ck_acik($pdo) === null) return null;   // eşitleme kapalı: yalnız bizde
    try {
        [$b] = sebo_ck_ayna($pdo, ['durum' => 'esit'] + $bag);
        $yuk = ['islem' => 'iptal', 'hedef_ref' => $ref, 'belge_no' => (int)$b['belge_no'], 'user_name' => sebo_ck_yazan($pdo, $uid), 'neden' => tr_buyuk($neden),
            'cari_ref' => (int)$b['cari_ref'], 'giren' => number_format((float)$b['giren'], 4, '.', ''), 'cikan' => number_format((float)$b['cikan'], 4, '.', '')];
        sebo_sg_kuyruk($pdo, 'cek', (int)$ref, $yuk, $uid);
    } catch (InvalidArgumentException $e) {
        return stok_hata('Çek iptal edilmedi: ' . $e->getMessage());
    }
    return ['ok' => true, 'hata' => null, 'id' => $hareketId, 'kayit_id' => (int)$h['kayit_id'], 'sinif' => 'cek', 'yon' => (string)$h['yon'], 'belge_no' => (string)$h['portfoy_no'],
        'uyari' => 'İptal SEBO\'ya yazılıyor; birkaç saniye içinde burada da iptal olur.'];
}

/** Ajan REF ayırdı (commit'ten önce): ayna çeki okuyunca ikinci evrak açılmasın. */
function sebo_ck_rezerv(PDO $pdo, int $did, int $ref, int $belgeNo): void
{
    $h = (int)($pdo->query('SELECT hedef_ref FROM sebo_duzeltmeler WHERE id = ' . $did)->fetchColumn() ?: 0);
    if ($h < 0) $pdo->prepare("UPDATE sebo_cek_bag SET sebo_ref = ?, belge_no = ? WHERE fis_id = ? AND durum IN ('gidiyor', 'hata')")->execute([$ref, $belgeNo, -$h]);
}

/** Ajan sonucu işlendikten sonra. Hata fırlatmaz. */
function sebo_ck_sonuc(PDO $pdo, int $did): void
{
    try {
        $r = sebo_gonderim_kayit_satir($pdo, 'cek', $did);
        $y = $r !== null ? json_decode((string)$r['gonderim_yuku'], true) : null;
        if (!is_array($y)) return;
        $h = (int)$r['hedef_ref'];
        $st = $pdo->prepare($h < 0 ? 'SELECT * FROM sebo_cek_bag WHERE fis_id = ? ORDER BY id DESC' : 'SELECT * FROM sebo_cek_bag WHERE sebo_ref = ?');
        $st->execute([abs($h)]);
        $bag = $st->fetchAll(PDO::FETCH_ASSOC)[0] ?? null;
        if ($bag === null) return;
        $oldu = in_array($r['durum'], [SeboKayitDurumu::ESITLENDI, SeboKayitDurumu::INCELEME_GEREKLI], true);
        if (!$oldu && $r['durum'] !== SeboKayitDurumu::GONDERIM_HATASI) return;
        $neden = mb_substr((string)($r['son_mesaj'] ?? ''), 0, 300);
        if ($y['islem'] !== 'iptal') {
            sebo_ck_bag_yaz($pdo, (int)$bag['id'], $oldu ? ['durum' => 'yazildi', 'neden' => ''] : ['durum' => $y['islem'] === 'ekle' ? 'hata' : 'farkli', 'neden' => $neden]
                + ($y['islem'] === 'ekle' ? ['sebo_ref' => null, 'belge_no' => null] : ['icerik' => $oldu ? $bag['icerik'] : sebo_ck_sade_icerik($pdo, (int)$bag['sebo_ref'])]));
            return;
        }
        if (!$oldu) { sebo_ck_bag_yaz($pdo, (int)$bag['id'], ['neden' => $neden]); return; }
        if ($r['durum'] !== SeboKayitDurumu::ESITLENDI || $bag['fis_id'] === null) return;
        sebo_oto_cekirdekleri_yukle();
        sebo_ck_kapa($pdo, (int)$bag['fis_id'], (string)$y['neden']);
        sebo_ck_bag_yaz($pdo, (int)$bag['id'], ['durum' => 'iptal', 'neden' => '']);
    } catch (Throwable $e) {
        error_log('[sebo_ck_sonuc] ' . $e->getMessage());
    }
}

/** Evrak ayrıntısındaki SEBO satırı (null = SEBO ile bağı yok). @return array{sinif:string,metin:string}|null */
function sebo_ck_durumu(PDO $pdo, int $kayitId): ?array
{
    try {
        if (!sebo_ck_hazir($pdo) || ($b = sebo_ck_bag($pdo, $kayitId)) === null) return null;
    } catch (Throwable $e) {
        return null;
    }
    $no = $b['belge_no'] !== null ? 'SEBO belge no: ' . (int)$b['belge_no'] : 'SEBO';
    $neden = trim((string)$b['neden']) !== '' ? ' ' . trim((string)$b['neden']) : '';
    return match ($b['durum']) {
        'gidiyor', 'yazildi' => ['sinif' => 'bilgi', 'metin' => 'SEBO\'ya yazılıyor; köprü programı açıksa birkaç saniye sürer.'],
        'hata' => ['sinif' => 'hata', 'metin' => 'SEBO\'ya yazılamadı; çek yalnız burada duruyor.' . $neden],
        'farkli' => ['sinif' => 'hata', 'metin' => $no . ' · SEBO\'daki hâli buradakinden farklı.' . $neden],
        'bekliyor' => ['sinif' => 'hata', 'metin' => $no . ' · SEBO\'da değişti ama buraya işlenemedi.' . $neden],
        'iptal' => ['sinif' => 'bilgi', 'metin' => $no . ' (SEBO\'da da iptal)'],
        default => ['sinif' => 'bilgi', 'metin' => $no . ($neden !== '' ? ' ·' . $neden : '')],
    };
}
