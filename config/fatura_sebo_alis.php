<?php
// =========================================================
// config/fatura_sebo_alis.php — v695 / v750: köprü aynasındaki alış faturalarının SALT OKUNUR sorguları (süzgeç koşulu, tür sayıları, satırlar).
//   Ekran, fatura penceresi ve çıktılar burada DEĞİL: config/fatura_alis_liste.php (bizim belgeler + ayna tek listede).
//   Cari alacağını ve stok girişini SEBO yazar (CARIHAREKET belge tipi 'AF'; stok belgeden hesaplanır); burası cariye, stoka
//   ya da SEBO'ya HİÇBİR ŞEY yazmaz.
// Veri: köprü aynası sebo_alis_faturalari + sebo_alis_fatura_detaylari (config/sebo_alis_core.php); yeni tablo YOK.
// Tür: SEBO IADE = 1 → Alış İadesi, değilse Alış (Normal). Müstahsil makbuzu SEBO'da ayrı belge değildir; satırdaki üretici gösterilir.
// Kapı: Alış Faturaları sayfası + SEBO Alış Faturaları okuma izni (sebo_alis_can; Roller, varsayılan KAPALI, yönetici her zaman).
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

require_once __DIR__ . '/sebo_kopru_core.php';
require_once __DIR__ . '/sebo_alis_core.php';

/** SEBO alış faturaları bu kullanıcıya Alış Faturaları içinde gösterilir mi? (izin + ayna kurulu) */
function fsa_kullanilir(PDO $pdo): bool
{
    if (!sebo_alis_can('alis') || !fatura_sebo_depo_serbest()) return false;
    return sebo_kopru_hazir($pdo) && sebo_alis_hazir($pdo);
}

/** SEBO alış faturasının bizdeki türü. */
function fsa_tur(array $r): string
{
    return (int)($r['iade'] ?? 0) === 1 ? 'alis_iade' : 'alis';
}

/**
 * Alış Faturaları süzgecinin SEBO aynasındaki koşulu (tür HARİÇ). $f: fatura_liste_suzgec biçimi (ara, belge, durum, donem, bas, bit, cari_id).
 * ara: rakamsa belge no / irsaliye no; değilse cari adı-kodu, irsaliye no, açıklama, ürün. cari_id: bizim cari kartı → sebo_esleme üzerinden REF.
 * @return array{0:list<string>,1:list<mixed>} [koşullar, parametreler]
 */
function fsa_kosul(PDO $pdo, array $f): array
{
    $w = ['h.silindi = 0']; $p = [];
    // Bizde fatura olarak açılmış SEBO faturası ikinci kez (salt okunur ikiz) listelenmez.
    if (function_exists('stok_giris_sebo_bag_hazir') && stok_giris_sebo_bag_hazir($pdo, true, 'sebo_alis_fatura_bag')) $w[] = 'NOT EXISTS (SELECT 1 FROM sebo_alis_fatura_bag b WHERE b.sebo_ref = h.sebo_ref AND b.fis_id IS NOT NULL)';
    $kac = static fn(string $s): string => '%' . strtr($s, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
    $ara = trim((string)($f['ara'] ?? ''));
    if ($ara !== '') {
        if (ctype_digit($ara)) {
            $w[] = "(h.belge_no = ? OR h.irsaliye_no LIKE ? ESCAPE '!' OR EXISTS (SELECT 1 FROM sebo_kartlar k WHERE k.tur = 'cari' AND k.sebo_anahtar = CONCAT('', h.cari_ref) AND k.kod LIKE ? ESCAPE '!'))";
            array_push($p, (int)$ara, $kac($ara), $kac($ara));
        } else {
            $w[] = "(h.irsaliye_no LIKE ? ESCAPE '!' OR h.aciklama LIKE ? ESCAPE '!'
                OR EXISTS (SELECT 1 FROM sebo_kartlar k WHERE k.tur = 'cari' AND k.sebo_anahtar = CONCAT('', h.cari_ref) AND (k.ad LIKE ? ESCAPE '!' OR k.kod LIKE ? ESCAPE '!'))
                OR EXISTS (SELECT 1 FROM sebo_alis_fatura_detaylari d JOIN sebo_kartlar k ON k.tur = 'stok' AND k.sebo_anahtar = CONCAT('', d.stok_ref)
                    WHERE d.belge_ref = h.sebo_ref AND (k.ad LIKE ? ESCAPE '!' OR k.kod LIKE ? ESCAPE '!')))";
            $d = $kac($ara);
            array_push($p, $d, $d, $d, $d, $d, $d);
        }
    }
    $durum = (string)($f['durum'] ?? 'tumu');
    if ($durum === 'gecerli') $w[] = 'h.iptal = 0';
    elseif ($durum === 'iptal') $w[] = 'h.iptal = 1';
    // Belge No kutusu: tam numara; doluyken tarih aralığına bakılmaz (rakam değilse bizim numaramızdır, burada karşılığı yoktur).
    $belge = trim((string)($f['belge'] ?? ''));
    if ($belge !== '') {
        if (ctype_digit($belge)) { $w[] = 'h.belge_no = ?'; $p[] = (int)$belge; } else $w[] = '1 = 0';
    }
    [$bas, $bit] = $belge !== '' ? ['', ''] : fatura_donem_araligi($f);
    if ($bas !== '') { $w[] = 'h.tarih >= ?'; $p[] = $bas; }
    if ($bit !== '') { $w[] = 'h.tarih <= ?'; $p[] = $bit; }
    $cari = (int)($f['cari_id'] ?? 0);
    if ($cari > 0) {
        $w[] = "CONCAT('', h.cari_ref) IN (SELECT e.sebo_anahtar FROM sebo_esleme e WHERE e.tur = 'cari' AND e.yerel_tablo = 'cari_kartlar' AND e.yerel_id = ?)";
        $p[] = $cari;
    }
    return [$w, $p];
}

/** Türsüz sayım (çipler). @return array{alis:int,alis_iade:int} */
function fsa_tur_say(PDO $pdo, array $f): array
{
    [$w, $p] = fsa_kosul($pdo, $f);
    $say = $pdo->prepare('SELECT h.iade, COUNT(*) FROM sebo_alis_faturalari h WHERE ' . implode(' AND ', $w) . ' GROUP BY h.iade');
    $say->execute($p);
    $turSay = ['alis' => 0, 'alis_iade' => 0];
    foreach ($say->fetchAll(PDO::FETCH_NUM) as [$iade, $n]) $turSay[(int)$iade === 1 ? 'alis_iade' : 'alis'] += (int)$n;
    return $turSay;
}

/**
 * Süzgece uyan faturaların hepsi, yalnız sıralama anahtarı ve toplam alanlarıyla (tek liste PHP'de birleşir; sayfa satırları fsa_satirlar ile okunur).
 * tur: alis → iade değil, alis_iade → iade, başka tür (müstahsil) → boş.
 * @return list<array<string,mixed>>
 */
function fsa_anahtarlar(PDO $pdo, array $f): array
{
    $tur = (string)($f['tur'] ?? '');
    if (!in_array($tur, ['', 'alis', 'alis_iade'], true)) return [];
    [$w, $p] = fsa_kosul($pdo, $f);
    if ($tur !== '') $w[] = 'h.iade = ' . ($tur === 'alis_iade' ? 1 : 0);
    $st = $pdo->prepare('SELECT h.sebo_ref, h.tarih, h.belge_no, h.iade, h.iptal, h.matrah_toplami, h.kdv_toplami, h.fatura_toplami, h.belge_toplami
        FROM sebo_alis_faturalari h WHERE ' . implode(' AND ', $w) . ' ORDER BY h.tarih DESC, h.belge_no DESC, h.sebo_ref DESC');
    $st->execute($p);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** Verilen faturaların başlıkları. @return array<int,array<string,mixed>> sebo_ref → satır */
function fsa_satirlar(PDO $pdo, array $refs): array
{
    $o = [];
    foreach (array_chunk(array_values(array_unique(array_map('intval', $refs))), 500) as $g) {
        $st = $pdo->prepare('SELECT h.* FROM sebo_alis_faturalari h WHERE h.sebo_ref IN (' . implode(',', array_fill(0, count($g), '?')) . ')');
        $st->execute($g);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $o[(int)$r['sebo_ref']] = $r;
    }
    return $o;
}

/** Cari adı (SEBO kartı; yoksa "Cari #REF"). $c: sebo_palet_kart_cozum sonucu. */
function fsa_cari_ad(array $c, mixed $ref): string
{
    if ((int)($ref ?? 0) <= 0) return '';
    $k = $c['cari'][(string)(int)$ref] ?? null;
    return $k !== null ? ($k['ad'] !== '' ? $k['ad'] : $k['kod']) : 'Cari #' . (int)$ref;
}
