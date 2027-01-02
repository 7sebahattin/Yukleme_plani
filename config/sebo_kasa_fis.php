<?php
// =========================================================
// config/sebo_kasa_fis.php — Kasa Fişleri ↔ SEBO kasa tahsil / tediye fişi: alan çevirileri (v719; include-only; yalnız fonksiyon bildirir)
//
// Akış (sıra, bağ, kuyruk, iptal, ekran) config/sebo_stok_giris.php motorundadır; burada yalnız kasanın farkı durur.
// SEBO'da her kasa fişinin carisi vardır, gelir / gider kalemi yoktur (gider de cariye yazılır). Sahip kararı: her gelir / gider kalemi Kasa Tanımları'nda
//   bir cariye bağlanır (kasa_tanimlar.cari_id). Bizdeki gelir / gider SEBO'ya o cariyle yazılır; o carinin SEBO fişi bizde o kalemde açılır, diğerleri cari tahsilat / ödeme olur.
// Kasalar SEBO Gönderim › Ayarlar'da eşlenir (ayar `kasa_esleme` = {"SEBO KASA REF": bizdeki kasa id}); eşlenmemiş kasanın hareketi SEBO'ya hiç gitmez.
// Kasa virmanı ('KV'): SEBO'da TEK fiş (kaynak kasa, CIKAN + VIRMAN_KASA_REF; karşı satırı tetikleyici yazar), bizde kaynak + hedef iki satır; bağ kaynak satırdadır. İki kasa da eşli olmalı.
// Açılış eşitlenmez. Düzeltme iki yönde de: bizde eski sürüm iptal + yeni sürüm (aynı belge no), SEBO'da AYNI fiş güncellenir.
// Test: php scripts/sebo_kasa_fis_e2e_smoke.php
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

/** SEBO'ya giden hareket türleri (tahsil: cari_tahsilat, gelir · tediye: cari_odeme, gider). */
const SEBO_KF_TURLER = ['cari_tahsilat', 'cari_odeme', 'gelir', 'gider', 'virman'];
const SEBO_KF_VIRMAN_TIPI = 5;   // KASAHAREKETTIP: VİRMAN

function sebo_kf_hazir(PDO $pdo): bool
{
    return function_exists('kasa_hazir') && kasa_hazir($pdo) && stok_giris_sebo_bag_hazir($pdo, true, 'sebo_kasa_bag') && kasa_tanim_cari_hazir($pdo)
        && sebo_duzeltme_hazir($pdo) && sebo_kasa_hazir($pdo);
}

/** SEBO kasa REF → bizdeki kasa id. @return array<int,int> */
function sebo_kf_esleme(PDO $pdo): array
{
    $o = [];
    foreach ((array)json_decode(sebo_gonderim_ayar($pdo)['kasa_esleme'], true) as $ref => $id) if ((int)$ref > 0 && (int)$id > 0) $o[(int)$ref] = (int)$id;
    return $o;
}

/** Hareketin kasası SEBO'daki bir kasayla eşli mi? */
function sebo_kf_kasa_esli(PDO $pdo, array $f): bool
{
    $e = sebo_kf_esleme($pdo);
    return in_array((int)$f['kasa_id'], $e, true) || (isset($f['hedef_kasa_id']) && in_array((int)$f['hedef_kasa_id'], $e, true));
}

/** Eşitlenebilir hareket (kaynak belgeye bağlı olanlar ve açılış değil). Virmanın hedef satırı verilirse kaynak satır döner (`hedef_kasa_id` eklenir). @return array<string,mixed>|null */
function sebo_kf_oku(PDO $pdo, int $id): ?array
{
    $f = kasa_hareket_oku($pdo, $id);
    if ($f !== null && $f['tur'] === 'virman') {
        if ($f['yon'] === 'G') $f = $f['bagli_id'] !== null ? kasa_hareket_oku($pdo, (int)$f['bagli_id']) : null;
        $b = $f !== null && $f['bagli_id'] !== null ? kasa_hareket_oku($pdo, (int)$f['bagli_id']) : null;
        if ($b === null) return null;
        $f['hedef_kasa_id'] = (int)$b['kasa_id'];
    }
    return $f !== null && in_array((string)$f['tur'], SEBO_KF_TURLER, true) && empty($f['kaynak_modul']) ? $f : null;
}

function sebo_kf_gorunur(PDO $pdo, array $f): bool
{
    $k = kasa_kart_oku($pdo, (int)$f['kasa_id']);
    return $k !== null && kasa_gorunur($k);
}

/** SEBO hareket tipleri (GENEL, ŞAHIS …); 5 = VİRMAN seçilmez. @return array<int,string> REF → ad */
function sebo_kf_tipler(PDO $pdo): array
{
    $o = [];
    foreach (sebo_kasa_secenekler($pdo)['tip'] as $ref => $ad) if ((int)$ref !== SEBO_KF_VIRMAN_TIPI) $o[(int)$ref] = (string)$ad;
    return $o;
}

/** İçerik özeti (ayna satırı ve gönderdiğimiz yük AYNI alanlardan); hareket tipi bizde tutulmadığı için girmez. */
function sebo_kf_icerik(array $b): string
{
    $n = static fn(mixed $v): string => number_format((float)($v ?? 0), 2, '.', '');
    $h = [substr((string)$b['tarih'], 0, 10), (int)$b['kasa_ref'], (int)$b['cari_ref'], $n($b['giren']), $n($b['cikan']), trim((string)$b['aciklama']), trim((string)$b['aciklama2'])];
    if ((int)($b['virman_kasa_ref'] ?? 0) > 0) $h[] = (int)$b['virman_kasa_ref'];   // yalnız virmanda: eski fişlerin özeti değişmesin
    return sha1((string)json_encode($h, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
}

/** Cariye bağlı aktif kalem: önceki sürümün kalemi hâlâ bu cariye bağlıysa o, yoksa sıradaki ilk (0 = kalem yok). */
function sebo_kf_kalem(PDO $pdo, string $tur, int $cariId, int $eskiKalem): int
{
    $st = $pdo->prepare('SELECT id FROM kasa_tanimlar WHERE tur = ? AND cari_id = ? AND aktif = 1 ORDER BY CASE WHEN id = ? THEN 0 ELSE 1 END, sira, ad, id LIMIT 1');
    $st->execute([$tur, $cariId, $eskiKalem]);
    return (int)$st->fetchColumn();
}

/**
 * SEBO kasa fişini kasa_hareket_ekle girdisine çevirir. SEBO'da olmuş bir hareket olduğu için kasa eksiye düşse de kaydedilir.
 * @param array<string,mixed>|null $eski bizdeki önceki sürüm
 * @return array<string,mixed> @throws InvalidArgumentException fişin neden açılamadığı
 */
function sebo_kf_cevir(PDO $pdo, array $b, ?array $eski): array
{
    $tip = trim((string)$b['belge_tipi']);
    if ($tip !== 'KF' && $tip !== 'KV') throw new InvalidArgumentException('Bu kasa kaydı bizde karşılığı olmayan bir belgedendir (' . $tip . ').');
    $giren = (float)$b['giren']; $cikan = (float)$b['cikan'];
    if (($giren > 0) === ($cikan > 0)) throw new InvalidArgumentException('Fişin tutarı yok ya da hem giren hem çıkan tutarı var.');
    $tutar = $giren > 0 ? $giren : $cikan;
    if (abs($tutar * 100 - round($tutar * 100)) > 0.005) throw new InvalidArgumentException('Fişin tutarı kuruştan küçük basamak taşıyor.');
    $kasaBul = static function (int $ref, string $ad) use ($pdo): array {
        $k = kasa_kart_oku($pdo, sebo_kf_esleme($pdo)[$ref] ?? 0);
        if ($k === null) throw new InvalidArgumentException('SEBO kasası eşlenmemiş: ' . ($ad !== '' ? $ad : (string)$ref) . ' (SEBO Gönderim › Ayarlar).');
        if ($k['para_birimi'] !== 'TRY') throw new InvalidArgumentException('Eşlenen kasa TL değil: ' . $k['ad'] . '.');
        return $k;
    };
    $kasa = $kasaBul((int)$b['kasa_ref'], trim((string)$b['kasa_adi']));
    $aciklama = trim((string)$b['aciklama']); $evrak = trim((string)$b['aciklama2']);
    if (mb_strlen($evrak) > 60) {   // bizde evrak no 60 karakter; ek tablo kuruluysa metin orada bütün durur
        if (!kf_ek_hazir($pdo)) $aciklama = trim("$aciklama $evrak");
        $evrak = '';
    }
    if ($tip === 'KV') {
        if ($cikan <= 0) throw new InvalidArgumentException('Virman fişinde çıkan tutar yok.');
        $hedef = $kasaBul((int)$b['virman_kasa_ref'], '');
        return ['tur' => 'virman', 'kaynak_kasa_id' => (string)$kasa['id'], 'hedef_kasa_id' => (string)$hedef['id'], 'tarih' => substr((string)$b['tarih'], 0, 10),
            'tutar' => number_format($tutar, 2, ',', ''), 'aciklama' => $aciklama, 'evrak_no' => $evrak, 'eksiye_izin' => '1'];
    }
    $cari = (int)sebo_sg_kart_bul($pdo, ['cari' => [(string)(int)$b['cari_ref'] => true]])('cari', (int)$b['cari_ref'], 'Cari')['id'];
    $kalem = sebo_kf_kalem($pdo, $giren > 0 ? 'gelir' : 'gider', $cari, (int)($eski['kalem_id'] ?? 0));
    return ['kasa_id' => (string)$kasa['id'], 'tarih' => substr((string)$b['tarih'], 0, 10), 'tutar' => number_format($tutar, 2, ',', ''), 'aciklama' => $aciklama, 'evrak_no' => $evrak, 'eksiye_izin' => '1']
        + ($kalem > 0 ? ['tur' => $giren > 0 ? 'gelir' : 'gider', 'kalem_id' => (string)$kalem] : ['tur' => $giren > 0 ? 'cari_tahsilat' : 'cari_odeme', 'cari_id' => (string)$cari]);
}

/**
 * Virman SEBO'ya yazılamazken "elle girin" deniyordu: aynı gün, tutar ve kasalarla elle girilmiş, SEBO'ya bağsız virman varsa ikinci kez açılmaz, o kullanılır.
 * @param array<string,mixed> $g sebo_kf_cevir virman girdisi
 */
function sebo_kf_elle_virman(PDO $pdo, array $g): int
{
    $st = $pdo->prepare("SELECT c.id FROM kasa_hareketler c JOIN kasa_hareketler h ON h.id = c.bagli_id"
        . " WHERE c.tur = 'virman' AND c.yon = 'C' AND c.durum = 'gecerli' AND c.kasa_id = ? AND h.kasa_id = ? AND c.tarih = ? AND c.tutar = ?"
        . ' AND NOT EXISTS (SELECT 1 FROM sebo_kasa_bag b WHERE b.fis_id = c.id) ORDER BY c.id LIMIT 1');
    $st->execute([(int)$g['kaynak_kasa_id'], (int)$g['hedef_kasa_id'], $g['tarih'], str_replace(',', '.', (string)$g['tutar'])]);
    return (int)$st->fetchColumn();
}

/** Fişe yazılacak SEBO hareket tipi: seçilen, yoksa bu fişin önceki denemesindeki, yoksa ayardaki. */
function sebo_kf_tip(PDO $pdo, int $hareketId, int $secilen): int
{
    $tipler = sebo_kf_tipler($pdo) + [1 => 'GENEL', 2 => 'ŞAHIS', 3 => 'AGRONATURAL', 4 => 'ASYA FRESH', 6 => 'ÖZEL'];
    if (isset($tipler[$secilen])) return $secilen;
    $ekTip = (int)(kf_ek_oku($pdo, $hareketId)['hareket_tipi_ref'] ?? 0);
    if (isset($tipler[$ekTip])) return $ekTip;
    $st = $pdo->prepare("SELECT gonderim_yuku FROM sebo_duzeltmeler WHERE modul = 'kasa' AND hedef_ref = ? ORDER BY id DESC LIMIT 1");
    $st->execute([-$hareketId]);
    $onceki = (int)(json_decode((string)$st->fetchColumn(), true)['fis']['hareket_tipi_ref'] ?? 0);
    return $onceki ?: max(1, (int)sebo_gonderim_ayar($pdo)['kasa_tip']);
}

/** Bizdeki kasa hareketinden SEBO yükü. @throws InvalidArgumentException fişin neden yazılamadığı */
function sebo_kf_yuk(PDO $pdo, array $f, string $kul, int $tip, array $koru = [], int $belgeRef = 0): array
{
    $kasaBul = static function (int $id) use ($pdo): int {
        $ref = (int)array_search($id, sebo_kf_esleme($pdo), true);
        if ($ref <= 0) throw new InvalidArgumentException('kasa (' . (kasa_kart_oku($pdo, $id)['ad'] ?? '') . ') SEBO\'da eşlenmemiş (SEBO Gönderim › Ayarlar).');
        return $ref;
    };
    $virman = $f['tur'] === 'virman';
    $kasaRef = $kasaBul((int)$f['kasa_id']);
    $hedefRef = $virman ? $kasaBul((int)$f['hedef_kasa_id']) : 0;
    if ($f['para_birimi'] !== 'TRY') throw new InvalidArgumentException('SEBO kasası yalnız TL tutar.');
    $cari = 0;   // virman fişinin carisi yoktur
    if (!$virman) {
        $cariId = (int)$f['cari_id'];
        if ($f['kalem_id'] !== null) {
            $cariId = (int)(kasa_tanim_bul($pdo, (int)$f['kalem_id'])['cari_id'] ?? 0);
            if ($cariId <= 0) throw new InvalidArgumentException('"' . $f['kalem_ad'] . '" kaleminin carisi seçilmemiş (Kasa Tanımları).');
        }
        $cari = sebo_sg_sebo_ref($pdo, 'cari', $cariId, 'cari (' . (kasa_cari_ad($pdo, $cariId)['unvan'] ?? '') . ')', $koru);
    }
    // Şube bizde yok: SEBO'da bu kasanın son fişinin şubesi (numara o şubenin sayacından gelir)
    $st = $pdo->prepare('SELECT sube_ref FROM sebo_kasa_hareketleri WHERE sube_ref > 0 AND silindi = 0 ORDER BY CASE WHEN kasa_ref = ? THEN 0 ELSE 1 END, sebo_ref DESC LIMIT 1');
    $st->execute([$kasaRef]);
    $sube = (int)$st->fetchColumn();
    if ($sube <= 0) throw new InvalidArgumentException('SEBO şubesi bilinmiyor; SEBO\'da en az bir kasa fişi olmalı.');
    $tutar = number_format((float)$f['tutar'], 4, '.', '');
    $ek = kf_ek_oku($pdo, (int)$f['id']);   // v783: Açıklama-2 ve Özel Kodu kendi alanında; eski fişte Açıklama-2 yoksa evrak no gider
    $a = sebo_gonderim_ayar($pdo);
    $fis = ['tarih' => substr((string)$f['tarih'], 0, 10), 'cari_ref' => $cari, 'kasa_ref' => $kasaRef, 'virman_kasa_ref' => $hedefRef,
        'hareket_tipi_ref' => $virman ? ((int)($ek['hareket_tipi_ref'] ?? 0) ?: SEBO_KF_VIRMAN_TIPI) : sebo_kf_tip($pdo, (int)$f['id'], $tip), 'sube_ref' => $sube,
        'giren' => $f['yon'] === 'G' ? $tutar : '0.0000', 'cikan' => $f['yon'] === 'C' ? $tutar : '0.0000',
        'ozel_kodu' => sebo_sg_kes($ek['ozel_kodu'] ?? '', 10),
        'aciklama' => sebo_sg_kes($f['aciklama'] ?? '', 100), 'aciklama2' => sebo_sg_kes($ek['aciklama2'] ?? $f['evrak_no'] ?? '', 100)];
    if (!$virman && $belgeRef > 0) $fis['belge_ref'] = $belgeRef;
    return ['islem' => 'ekle', 'hedef_ref' => -(int)$f['id'], 'user_name' => $kul, 'user_act' => $a['user_act'], 'belge_kapsam' => $a['belge_kapsam'],
        'fis' => $fis, 'satirlar' => []];
}

/** Ayar formundan gelen kasa eşlemesi → JSON. @param mixed $g [SEBO kasa REF => bizdeki kasa id] @throws InvalidArgumentException */
function sebo_kf_esleme_dogrula(PDO $pdo, mixed $g): string
{
    $o = [];
    foreach (is_array($g) ? $g : [] as $ref => $id) {
        if (!is_scalar($id) || (int)$id <= 0 || (int)$ref <= 0) continue;
        $k = kasa_kart_oku($pdo, (int)$id);
        if ($k === null) throw new InvalidArgumentException('Seçilen kasa bulunamadı.');
        if ($k['para_birimi'] !== 'TRY') throw new InvalidArgumentException('SEBO kasası TL kasayla eşlenmeli: ' . $k['ad'] . '.');
        if (in_array((int)$id, $o, true)) throw new InvalidArgumentException('Bir kasa yalnız bir SEBO kasasıyla eşlenebilir: ' . $k['ad'] . '.');
        $o[(int)$ref] = (int)$id;
    }
    $json = $o ? json_encode($o, JSON_THROW_ON_ERROR) : '';
    if (strlen($json) > 255) throw new InvalidArgumentException('Çok fazla kasa eşlendi.');
    return $json;
}
