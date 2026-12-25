<?php
// =========================================================
// config/sebo_ek_ayna_core.php — SEBO EK AYNALAR (v658; include-only; yalnız fonksiyon bildirir)
//
// Dört küçük SEBO modülünün SALT OKUNUR aynası (sözleşme: sebo_ek_ayna_moduller() + sebo_ek_ayna_kumeler(), sebo_kopru_sema.php):
//   cek          — CEKDEKONT (her kayıt bir çek) + CEKDEKONTDETAY (çekin hareketleri; ilk dekont = giriş, sonra tahsil/ciro/iade…)
//   dovizli_fis  — DOVIZLIFISHAREKET (dövizli cari fişi; GIREN = cari alacağı, CIKAN = cari borcu, belge para biriminde)
//   stok_donusum — STOKDONUSUM (girdi ürün) + STOKDONUSUMDETAY (çıktı ürünler)
//   transfer     — TRANSFERFISI (depodan depoya) + TRANSFERFISIDETAY
// SEBO'da bu tabloların değişikliği GUNCE'ye eksik düşer (stok dönüşüm eklenince 'PF' yazılır, çek hareketi hiç yazılmaz). Bu yüzden
// ajan her modülün DEĞİŞİKLİK İMZASINI (sayı + en büyük REF + son işlem zamanı + tutar toplamları) hesaplar; imza sitedekinden farklıysa,
// tam istenince ya da günde bir modülün TÜM kümelerini okur. Eylemler (köprü ucu, HMAC):
//   ek_ayna       {modul, kume, tam_kimlik, satirlar:[…]}            — upsert (sebo_ref tekil); satır bu tam okumanın kimliğini alır
//   ek_ayna_bitti {modul, tam_kimlik, imza, okunan:{kume:n}}         — her kümede sayı tutarsa görülmeyen satırlar SİLİNİR, imza kaydedilir
// Güvenlik: sayı tutmazsa ya da hiç satır okunmadığı hâlde küme doluysa hiçbir satır silinmez (422). SEBO'ya hiçbir şey yazılmaz.
// Ayrıntı: docs/SEBO_EK_AYNALAR.md.
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

require_once __DIR__ . '/sebo_kopru_sema.php';

/** Bir tam okumada tek istekte en çok satır. */
const SEBO_EK_AYNA_ISTEK_AZAMI = 2000;
/** Liste sayfa boyu. */
const SEBO_EK_AYNA_SAYFA = 200;

/** Çek hareketi işlem tipleri (SEBO yordamı CEKSENETPOZ ile aynı adlar; 1 = ilk dekont / portföye giriş). */
const SEBO_CEK_ISLEM_TIPLERI = [
    1 => 'PORTFÖYE GİRİŞ', 2 => 'ELDEN TAH./ÖDE.', 3 => 'BANKADAN TAH./ÖDE.', 4 => 'TAHSİLDE', 5 => 'YASAL TAKİPTE',
    6 => 'TEMİNATA VERİLDİ', 7 => 'İADE EDİLDİ', 8 => 'CİRO EDİLDİ',
];

/** Sayfa kapısı: yönetici ya da Roller'de muhasebe.<sayfa>.read (varsayılan KAPALI). */
function sebo_ek_ayna_can(string $modul): bool
{
    $m = sebo_ek_ayna_moduller()[$modul] ?? null;
    return $m !== null && function_exists('muhasebe_sayfa_can') && muhasebe_sayfa_can($m['sayfa']);
}

/** @throws InvalidArgumentException */
function sebo_ek_ayna_modul(mixed $v): string
{
    if (!is_string($v) || !isset(sebo_ek_ayna_moduller()[$v])) throw new InvalidArgumentException('modul geçersiz.');
    return $v;
}

/** @throws InvalidArgumentException */
function sebo_ek_ayna_tam_kimlik(mixed $v): string
{
    $k = sebo_palet_metin($v, 40, 'tam_kimlik');
    if (!preg_match('/^[A-Za-z0-9_-]{8,40}$/', $k)) throw new InvalidArgumentException('tam_kimlik geçersiz.');
    return $k;
}

/**
 * Ajandan gelen bir küme satırını sözleşmeye göre doğrular. Anahtarlar küçük harf; `ref` = SEBO REF (zorunlu, > 0).
 * @return array<string,mixed> sebo_ref + kolonlar + ozet_hash
 * @throws InvalidArgumentException
 */
function sebo_ek_ayna_satir_normal(string $kume, mixed $s): array
{
    $k = sebo_ek_ayna_kumeler()[$kume] ?? throw new InvalidArgumentException('kume geçersiz.');
    if (!is_array($s)) throw new InvalidArgumentException('satır nesne olmalı.');
    $s = array_change_key_case($s, CASE_LOWER);
    $ref = sebo_palet_tamsayi($s['ref'] ?? null, 'ref', false);
    if ($ref <= 0) throw new InvalidArgumentException('ref pozitif olmalı.');
    $o = ['sebo_ref' => $ref];
    foreach ($k['kolonlar'] as $ad => $tip) {
        $v = $s[$ad] ?? null;
        $o[$ad] = match ($tip[0]) {
            'i' => sebo_palet_tamsayi($v, $ad),
            'f' => sebo_palet_sayi($v, $ad),
            'd' => sebo_palet_tarih($v, $ad, false),
            't' => sebo_palet_tarih($v, $ad, true),
            's' => sebo_palet_metin($v, (int)substr($tip, 1), $ad),
        };
    }
    $o['ozet_hash'] = sha1(json_encode($o, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
    return $o;
}

/** @throws RuntimeException kurulu değilse */
function sebo_ek_ayna_kurulu(PDO $pdo, string $modul): void
{
    if (!sebo_ek_ayna_hazir($pdo, $modul)) throw new RuntimeException('ek ayna tabloları kurulu değil (migrate.php › SEBO Köprüsü).');
}

/** Eylem `ek_ayna`: {modul, kume, tam_kimlik, satirlar} — yalnız tam okumanın parçası olarak gelir. */
function sebo_kopru_ek_ayna(PDO $pdo, array $veri): array
{
    $modul = sebo_ek_ayna_modul($veri['modul'] ?? null);
    sebo_ek_ayna_kurulu($pdo, $modul);
    $kume = $veri['kume'] ?? null;
    if (!is_string($kume) || !in_array($kume, sebo_ek_ayna_moduller()[$modul]['kumeler'], true)) throw new InvalidArgumentException('kume bu modülde yok.');
    $tamKimlik = sebo_ek_ayna_tam_kimlik($veri['tam_kimlik'] ?? null);
    $satirlar = $veri['satirlar'] ?? null;
    if (!is_array($satirlar) || count($satirlar) > SEBO_EK_AYNA_ISTEK_AZAMI) throw new InvalidArgumentException('satirlar listesi yok ya da çok uzun.');
    $k = sebo_ek_ayna_kumeler()[$kume];
    $tablo = $k['tablo'];
    $kol = array_keys($k['kolonlar']);

    $normal = [];
    foreach ($satirlar as $s) { $n = sebo_ek_ayna_satir_normal($kume, $s); $normal[$n['sebo_ref']] = $n; }
    $mevcut = [];
    foreach (array_chunk(array_keys($normal), 500) as $parca) {
        $st = $pdo->prepare("SELECT id, sebo_ref, ozet_hash FROM `$tablo` WHERE sebo_ref IN (" . implode(',', array_fill(0, count($parca), '?')) . ')');
        $st->execute($parca);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $mevcut[(int)$r['sebo_ref']] = $r;
    }
    $simdi = date('Y-m-d H:i:s');
    $yeni = $degisen = $ayni = 0;
    $ins = $pdo->prepare("INSERT INTO `$tablo` (sebo_ref, " . implode(', ', $kol) . ', ozet_hash, tam_kimlik, ilk_gorulme, son_gorulme) VALUES (?, '
        . implode(', ', array_fill(0, count($kol), '?')) . ', ?, ?, ?, ?)');
    $upd = $pdo->prepare("UPDATE `$tablo` SET " . implode(' = ?, ', $kol) . ' = ?, ozet_hash = ?, tam_kimlik = ?, son_gorulme = ? WHERE id = ?');
    $gor = $pdo->prepare("UPDATE `$tablo` SET tam_kimlik = ?, son_gorulme = ? WHERE id = ?");
    $pdo->beginTransaction();
    try {
        foreach ($normal as $ref => $b) {
            $m = $mevcut[$ref] ?? null;
            if ($m !== null && (string)$m['ozet_hash'] === $b['ozet_hash']) { $gor->execute([$tamKimlik, $simdi, (int)$m['id']]); $ayni++; continue; }
            $deg = array_map(static fn(string $c) => $b[$c], $kol);
            if ($m === null) { $ins->execute(array_merge([$ref], $deg, [$b['ozet_hash'], $tamKimlik, $simdi, $simdi])); $yeni++; }
            else { $upd->execute(array_merge($deg, [$b['ozet_hash'], $tamKimlik, $simdi, (int)$m['id']])); $degisen++; }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    return ['yeni' => $yeni, 'degisen' => $degisen, 'ayni' => $ayni];
}

/**
 * Eylem `ek_ayna_bitti`: {modul, tam_kimlik, imza, okunan:{kume:n}} — her kümede sitede bu kimlikle görülen sayı okunanla tutarsa
 * görülmeyen satırlar SİLİNİR ve imza kaydedilir. Bir küme bile tutmazsa hiçbir şey silinmez.
 */
function sebo_kopru_ek_ayna_bitti(PDO $pdo, array $veri): array
{
    $modul = sebo_ek_ayna_modul($veri['modul'] ?? null);
    sebo_ek_ayna_kurulu($pdo, $modul);
    $tamKimlik = sebo_ek_ayna_tam_kimlik($veri['tam_kimlik'] ?? null);
    $imza = $veri['imza'] ?? null;
    if (!is_string($imza) || !preg_match('/^[0-9a-f]{40}$/', $imza)) throw new InvalidArgumentException('imza geçersiz.');
    $okunan = $veri['okunan'] ?? null;
    if (!is_array($okunan)) throw new InvalidArgumentException('okunan listesi yok.');
    $kumeler = sebo_ek_ayna_moduller()[$modul]['kumeler'];
    $sayi = [];
    foreach ($kumeler as $kume) {
        $n = sebo_palet_tamsayi($okunan[$kume] ?? null, "okunan.$kume", false);
        $tablo = sebo_ek_ayna_kumeler()[$kume]['tablo'];
        $st = $pdo->prepare("SELECT COUNT(*) FROM `$tablo` WHERE tam_kimlik = ?");
        $st->execute([$tamKimlik]);
        $g = (int)$st->fetchColumn();
        if ($g !== $n) throw new InvalidArgumentException("tam tur eksik ($kume): okunan $n, sitede görülen $g — silme yapılmadı.");
        $toplam = (int)$pdo->query("SELECT COUNT(*) FROM `$tablo`")->fetchColumn();
        if ($n === 0 && $toplam > 0 && $kume === $kumeler[0]) throw new InvalidArgumentException("tam tur boş ($kume): SEBO'dan hiç kayıt okunmadı, ayna korunuyor.");
        $sayi[$kume] = $n;
    }
    $simdi = date('Y-m-d H:i:s');
    $silinen = [];
    $pdo->beginTransaction();
    try {
        foreach ($kumeler as $kume) {
            $st = $pdo->prepare('DELETE FROM `' . sebo_ek_ayna_kumeler()[$kume]['tablo'] . '` WHERE tam_kimlik <> ?');
            $st->execute([$tamKimlik]);
            $silinen[$kume] = $st->rowCount();
        }
        $ozet = 'tam okuma: ' . implode(' · ', array_map(static fn(string $k): string => $k . ' ' . $sayi[$k], $kumeler)) . ' · kaldırılan ' . array_sum($silinen);
        sebo_ek_ayna_durum_yaz($pdo, 'ek_' . $modul, $sayi[$kumeler[0]], $ozet, $simdi);
        sebo_ek_ayna_durum_yaz($pdo, 'ek_' . $modul . '_imza', null, $imza, $simdi);
        sebo_ek_ayna_durum_yaz($pdo, 'ek_' . $modul . '_kimlik', null, $tamKimlik, $simdi);   // aynanın bütün olduğu son okuma (sebo_sg_ayna_butun)
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    foreach (SEBO_STOK_FIS as $m => $t) if ($t['ek'] === $modul) {   // bizdeki fişle eşitlenen modüller (transfer, dövizli cari fişi, cari dekontu)
        sebo_sg_satir_farklari($pdo, $m);   // başlık özeti satırları kapsamaz
        sebo_sg_tetik($pdo, $m);
    }
    if ($modul === 'cek') { require_once __DIR__ . '/sebo_cek.php'; sebo_ck_tetik($pdo); }   // çek → bizim Çek (kapalıysa bir şey yapmaz)
    return ['silinen' => $silinen, 'okunan' => $sayi];
}

function sebo_ek_ayna_durum_yaz(PDO $pdo, string $kapsam, ?int $sayi, string $ozet, string $simdi): void
{
    // Varlık SELECT ile sınanır: MySQL'de değeri değişmeyen UPDATE rowCount 0 döner (aynı saniyede tekrar yazımda çift INSERT olmasın).
    $v = $pdo->prepare('SELECT COUNT(*) FROM sebo_sync_state WHERE kapsam = ?');
    $v->execute([$kapsam]);
    if ((int)$v->fetchColumn() > 0) {
        $pdo->prepare('UPDATE sebo_sync_state SET son_damga = ?, son_uzlastirma = ?, kayit_say = ?, ozet = ?, guncelleme = ? WHERE kapsam = ?')
            ->execute([$simdi, $simdi, (int)($sayi ?? 0), $ozet, $simdi, $kapsam]);
    } else {
        $pdo->prepare('INSERT INTO sebo_sync_state (kapsam, son_ref, son_damga, son_uzlastirma, kayit_say, ozet, guncelleme) VALUES (?, NULL, ?, ?, ?, ?, ?)')
            ->execute([$kapsam, $simdi, $simdi, (int)($sayi ?? 0), $ozet, $simdi]);
    }
}

/** Aynanın bütün olduğu son tam okumanın kimliği (yoksa null). */
function sebo_ek_ayna_kimlik(PDO $pdo, string $modul): ?string
{
    $st = $pdo->prepare('SELECT ozet FROM sebo_sync_state WHERE kapsam = ?');
    $st->execute(['ek_' . $modul . '_kimlik']);
    $v = $st->fetchColumn();
    return is_string($v) && $v !== '' ? $v : null;
}

/** Nabız için: modülün sitedeki son imzası (yoksa null → ajan tam okur). */
function sebo_ek_ayna_imza(PDO $pdo, string $modul): ?string
{
    try {
        $st = $pdo->prepare('SELECT ozet FROM sebo_sync_state WHERE kapsam = ?');
        $st->execute(['ek_' . $modul . '_imza']);
        $v = $st->fetchColumn();
        if (in_array($modul, array_column(SEBO_STOK_FIS, 'ek'), true) && sebo_ek_ayna_kimlik($pdo, $modul) === null) return null;   // v714 öncesi okuma: bütünlüğü bilinmiyor
        return is_string($v) && preg_match('/^[0-9a-f]{40}$/', $v) ? $v : null;
    } catch (PDOException $e) {
        return null;
    }
}

/** Nabız alanları: ek_ayna = {modul: {hazir, imza}}. */
function sebo_ek_ayna_nabiz(PDO $pdo): array
{
    $o = [];
    foreach (array_keys(sebo_ek_ayna_moduller()) as $m) {
        $h = sebo_ek_ayna_hazir($pdo, $m);
        $o[$m] = ['hazir' => $h, 'imza' => $h ? sebo_ek_ayna_imza($pdo, $m) : null];
    }
    return $o;
}

/** Ekran üstü durum: kayıt sayısı + son tam okuma. */
function sebo_ek_ayna_durum(PDO $pdo, string $modul): array
{
    $k = sebo_ek_ayna_kumeler()[sebo_ek_ayna_moduller()[$modul]['kumeler'][0]];
    $st = $pdo->prepare('SELECT son_uzlastirma, ozet FROM sebo_sync_state WHERE kapsam = ?');
    $st->execute(['ek_' . $modul]);
    $s = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    return ['kayit' => (int)$pdo->query("SELECT COUNT(*) FROM `{$k['tablo']}`")->fetchColumn(), 'son_tam' => $s['son_uzlastirma'] ?? null, 'ozet' => (string)($s['ozet'] ?? '')];
}

/** SQL'deki iptal koşulu (sebo_ek_iptal ile AYNI kural: USER_ACT 'iptal' ile başlar; harf büyüklüğünden bağımsız). */
const SEBO_EK_IPTAL_DEGIL_SQL = "NOT (h.user_act LIKE 'İptal%' OR h.user_act LIKE 'İPTAL%' OR h.user_act LIKE 'iptal%' OR h.user_act LIKE 'IPTAL%')";

/** SEBO "İptal" eylemi mi? (SQL karşılığı SEBO_EK_IPTAL_DEGIL_SQL) */
function sebo_ek_iptal(array $r): bool
{
    return str_starts_with(sebo_fold((string)($r['user_act'] ?? '')), 'iptal');
}

// ---------------------------------------------------------------------------
// Ekran sorguları
// ---------------------------------------------------------------------------

/** Ortak süzgeç: tarih aralığı (varsayılan son $gun gün; null = tüm tarihler), belge no, cari/serbest arama, durum, sayfa. */
function sebo_ek_suzgec(array $get, ?int $gun = 365): array
{
    $tarih = static fn($v): string => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : '';
    $bas = array_key_exists('bas', $get) ? $tarih($get['bas']) : ($gun === null ? '' : date('Y-m-d', strtotime("-$gun days")));
    $bit = $tarih($get['bit'] ?? null);
    $belge = is_string($get['belge'] ?? null) && ctype_digit($get['belge']) && strlen($get['belge']) <= 9 ? $get['belge'] : '';
    $ara = is_string($get['ara'] ?? null) ? mb_substr(trim($get['ara']), 0, 60) : '';
    $durum = is_string($get['durum'] ?? null) && preg_match('/^[A-Za-z0-9_]{1,20}$/', $get['durum']) ? $get['durum'] : '';
    return ['bas' => $bas, 'bit' => $bit, 'belge' => $belge, 'ara' => $ara, 'durum' => $durum, 'sayfa' => min(100000, max(1, (int)($get['sayfa'] ?? 1)))];
}

/** LIKE deseni: % ve _ joker DEĞİL (kaçış karakteri '!'). */
function sebo_ek_desen(string $ara): string
{
    return '%' . strtr($ara, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
}

/** Cari adı/kodu araması için EXISTS parçası (h.<kolon> SEBO cari REF'i). */
function sebo_ek_cari_ara_sql(string $kolon, string $ara, array &$p): string
{
    $desen = sebo_ek_desen($ara);
    array_push($p, $desen, $desen);
    return "EXISTS (SELECT 1 FROM sebo_kartlar k WHERE k.tur = 'cari' AND k.sebo_anahtar = CONCAT('', h.$kolon) AND (k.ad LIKE ? ESCAPE '!' OR k.kod LIKE ? ESCAPE '!'))";
}

/**
 * Çek listesi: her çekin son pozisyonu (SEBO CEKSENETPOZ kuralı: ilk dekont dışındaki EN SON hareketin tipi; yoksa portföyde).
 * Süzgeç `durum`: alinan | verilen | portfoy | kapali. Sıra: vade.
 * @return array{satirlar:list<array<string,mixed>>,adet:int,toplam:array{alinan:float,verilen:float,portfoy_alinan:float,portfoy_verilen:float}}
 */
function sebo_cek_liste(PDO $pdo, array $f): array
{
    $poz = "(SELECT x.islem_tipi FROM sebo_cek_hareketleri x WHERE x.belge_ref = h.sebo_ref AND x.ilkdekont = 0 ORDER BY x.tarih DESC, x.sebo_ref DESC LIMIT 1)";
    $w = []; $p = [];
    if ($f['belge'] !== '') { $w[] = 'h.belge_no = ?'; $p[] = (int)$f['belge']; }
    else {
        if ($f['bas'] !== '') { $w[] = 'h.tarih >= ?'; $p[] = $f['bas']; }
        if ($f['bit'] !== '') { $w[] = 'h.tarih <= ?'; $p[] = $f['bit']; }
    }
    if ($f['ara'] !== '') $w[] = '(' . sebo_ek_cari_ara_sql('cari_ref', $f['ara'], $p) . ' OR h.evrak_no LIKE ? ESCAPE \'!\')';
    if ($f['ara'] !== '') $p[] = sebo_ek_desen($f['ara']);
    $durumW = match ($f['durum']) {
        'alinan'  => 'h.giren > 0',
        'verilen' => 'h.cikan > 0',
        'portfoy' => "($poz IS NULL)",
        'kapali'  => "($poz IS NOT NULL)",
        default   => null,
    };
    if ($durumW !== null) $w[] = $durumW;
    $where = $w ? 'WHERE ' . implode(' AND ', $w) : '';
    $etkin = ($w ? ' AND ' : ' WHERE ') . SEBO_EK_IPTAL_DEGIL_SQL;   // iptal edilen çek listede görünür (üstü çizili), toplama girmez
    $say = $pdo->prepare("SELECT COUNT(*) FROM sebo_cek_dekontlari h $where");
    $say->execute($p);
    $adet = (int)$say->fetchColumn();
    $top = $pdo->prepare("SELECT COALESCE(SUM(h.giren),0) AS alinan, COALESCE(SUM(h.cikan),0) AS verilen,
        COALESCE(SUM(CASE WHEN $poz IS NULL THEN h.giren ELSE 0 END),0) AS portfoy_alinan,
        COALESCE(SUM(CASE WHEN $poz IS NULL THEN h.cikan ELSE 0 END),0) AS portfoy_verilen FROM sebo_cek_dekontlari h $where$etkin");
    $top->execute($p);
    $t = $top->fetch(PDO::FETCH_ASSOC) ?: [];
    $ofs = ($f['sayfa'] - 1) * SEBO_EK_AYNA_SAYFA;
    $st = $pdo->prepare("SELECT h.*, $poz AS pozisyon FROM sebo_cek_dekontlari h $where ORDER BY h.vade, h.sebo_ref LIMIT " . SEBO_EK_AYNA_SAYFA . " OFFSET $ofs");
    $st->execute($p);
    return ['satirlar' => $st->fetchAll(PDO::FETCH_ASSOC), 'adet' => $adet,
        'toplam' => array_map('floatval', ['alinan' => $t['alinan'] ?? 0, 'verilen' => $t['verilen'] ?? 0, 'portfoy_alinan' => $t['portfoy_alinan'] ?? 0, 'portfoy_verilen' => $t['portfoy_verilen'] ?? 0])];
}

/** Pozisyon adı (null = portföyde). */
function sebo_cek_pozisyon_ad(mixed $tip): string
{
    if ($tip === null || $tip === '') return 'PORTFÖYDE';
    return SEBO_CEK_ISLEM_TIPLERI[(int)$tip] ?? ('İŞLEM ' . (int)$tip);
}

/** Tek çek + hareketleri. @return array{baslik:array<string,mixed>,hareketler:list<array<string,mixed>>}|null */
function sebo_cek_detay(PDO $pdo, int $ref): ?array
{
    $st = $pdo->prepare('SELECT * FROM sebo_cek_dekontlari WHERE sebo_ref = ?');
    $st->execute([$ref]);
    $b = $st->fetch(PDO::FETCH_ASSOC);
    if (!$b) return null;
    $st = $pdo->prepare('SELECT * FROM sebo_cek_hareketleri WHERE belge_ref = ? ORDER BY tarih, sebo_ref');
    $st->execute([$ref]);
    $h = $st->fetchAll(PDO::FETCH_ASSOC);
    $son = null;
    foreach ($h as $r) if ((int)$r['ilkdekont'] === 0) $son = $r['islem_tipi'];
    $b['pozisyon'] = $son;
    return ['baslik' => $b, 'hareketler' => $h];
}

/** Dövizli cari fiş listesi; toplam para birimine göre AYRI (SEBO tutarı belge para biriminde tutar). */
function sebo_dovizli_liste(PDO $pdo, array $f): array
{
    $pb = "CASE WHEN h.dov_kodu = '' OR h.dov_kodu = 'TL' THEN 'TL' ELSE h.dov_kodu END";
    $w = []; $p = [];
    if ($f['belge'] !== '') { $w[] = 'h.belge_no = ?'; $p[] = (int)$f['belge']; }
    else {
        if ($f['bas'] !== '') { $w[] = 'h.tarih >= ?'; $p[] = $f['bas']; }
        if ($f['bit'] !== '') { $w[] = 'h.tarih <= ?'; $p[] = $f['bit']; }
    }
    if ($f['ara'] !== '') {
        $w[] = '(' . sebo_ek_cari_ara_sql('cari_ref', $f['ara'], $p) . ' OR h.aciklama LIKE ? ESCAPE \'!\')';
        $p[] = sebo_ek_desen($f['ara']);
    }
    if (preg_match('/^[A-Z]{2,10}$/', $f['durum'] ?? '') === 1) { $w[] = "$pb = ?"; $p[] = $f['durum']; }
    $where = $w ? 'WHERE ' . implode(' AND ', $w) : '';
    $etkin = ($w ? ' AND' : ' WHERE') . ' h.etkisiz = 0 AND ' . SEBO_EK_IPTAL_DEGIL_SQL;
    $say = $pdo->prepare("SELECT COUNT(*) FROM sebo_dovizli_fisler h $where");
    $say->execute($p);
    $adet = (int)$say->fetchColumn();
    $top = $pdo->prepare("SELECT y.pb, COUNT(*) AS adet, COALESCE(SUM(y.giren),0) AS giren, COALESCE(SUM(y.cikan),0) AS cikan
        FROM (SELECT h.giren, h.cikan, $pb AS pb FROM sebo_dovizli_fisler h $where$etkin) y
        GROUP BY y.pb ORDER BY CASE WHEN y.pb = 'TL' THEN 0 ELSE 1 END, y.pb");   // ifadeyle gruplama MySQL/MariaDB ONLY_FULL_GROUP_BY'da reddedilir
    $top->execute($p);
    $toplam = [];
    foreach ($top->fetchAll(PDO::FETCH_ASSOC) as $r) $toplam[(string)$r['pb']] = ['adet' => (int)$r['adet'], 'giren' => (float)$r['giren'], 'cikan' => (float)$r['cikan']];
    $ofs = ($f['sayfa'] - 1) * SEBO_EK_AYNA_SAYFA;
    $st = $pdo->prepare("SELECT h.*, $pb AS pb FROM sebo_dovizli_fisler h $where ORDER BY h.tarih DESC, h.sebo_ref DESC LIMIT " . SEBO_EK_AYNA_SAYFA . " OFFSET $ofs");
    $st->execute($p);
    $pbler = array_map('strval', $pdo->query("SELECT DISTINCT $pb FROM sebo_dovizli_fisler h ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN));
    return ['satirlar' => $st->fetchAll(PDO::FETCH_ASSOC), 'adet' => $adet, 'toplam' => $toplam, 'pbler' => $pbler];
}

/**
 * Başlık + satır modülleri (stok dönüşüm / transfer) için ortak liste.
 * @return array{satirlar:list<array<string,mixed>>,adet:int,toplam:array<string,float>}
 */
function sebo_ek_belge_liste(PDO $pdo, string $modul, array $f): array
{
    $kumeler = sebo_ek_ayna_moduller()[$modul]['kumeler'];
    $bas = sebo_ek_ayna_kumeler()[$kumeler[0]];
    $tablo = $bas['tablo'];
    $w = []; $p = [];
    if ($f['belge'] !== '') { $w[] = 'h.belge_no = ?'; $p[] = (int)$f['belge']; }
    else {
        if ($f['bas'] !== '') { $w[] = 'h.tarih >= ?'; $p[] = $f['bas']; }
        if ($f['bit'] !== '') { $w[] = 'h.tarih <= ?'; $p[] = $f['bit']; }
    }
    if ($f['ara'] !== '') {
        $w[] = '(' . (isset($bas['kolonlar']['cari_ref']) ? sebo_ek_cari_ara_sql('cari_ref', $f['ara'], $p) . ' OR ' : '') . 'h.aciklama LIKE ? ESCAPE \'!\')';
        $p[] = sebo_ek_desen($f['ara']);
    }
    $where = $w ? 'WHERE ' . implode(' AND ', $w) : '';
    $etkin = ($w ? ' AND ' : ' WHERE ') . SEBO_EK_IPTAL_DEGIL_SQL;
    $say = $pdo->prepare("SELECT COUNT(*) FROM `$tablo` h $where");
    $say->execute($p);
    $adet = (int)$say->fetchColumn();
    $detay = sebo_ek_ayna_kumeler()[$kumeler[1]]['tablo'];
    // Transferde başlık toplamı çoğu zaman 0 (fiyatsız taşıma) → miktar satırlardan toplanır.
    $miktar = $modul === 'transfer' ? "(SELECT COALESCE(SUM(d.miktar),0) FROM `$detay` d WHERE d.belge_ref = h.sebo_ref)" : null;
    $topKol = $modul === 'stok_donusum' ? ['adet' => 'h.adet', 'safi' => 'h.safi', 'tutar' => 'h.tutar'] : ['miktar' => $miktar, 'belge_toplami' => 'h.belge_toplami'];
    $top = $pdo->prepare('SELECT COUNT(*) AS belge, ' . implode(', ', array_map(static fn(string $k, string $ifade): string => "COALESCE(SUM($ifade),0) AS $k", array_keys($topKol), $topKol)) . " FROM `$tablo` h $where$etkin");
    $top->execute($p);
    $toplam = array_map('floatval', $top->fetch(PDO::FETCH_ASSOC) ?: []);
    $ofs = ($f['sayfa'] - 1) * SEBO_EK_AYNA_SAYFA;
    $st = $pdo->prepare("SELECT h.*, (SELECT COUNT(*) FROM `$detay` d WHERE d.belge_ref = h.sebo_ref) AS satir_say" . ($miktar !== null ? ", $miktar AS miktar_toplam" : '') . " FROM `$tablo` h $where ORDER BY h.tarih DESC, h.sebo_ref DESC LIMIT "
        . SEBO_EK_AYNA_SAYFA . " OFFSET $ofs");
    $st->execute($p);
    return ['satirlar' => $st->fetchAll(PDO::FETCH_ASSOC), 'adet' => $adet, 'toplam' => $toplam];
}

/** Tek belge + satırları + tutarlılık denetimi (stok dönüşüm: başlık = satır toplamları; satırda safi = daralı − dara, tutar = safi × fiyat). */
function sebo_ek_belge_detay(PDO $pdo, string $modul, int $ref): ?array
{
    $kumeler = sebo_ek_ayna_moduller()[$modul]['kumeler'];
    $tablo = sebo_ek_ayna_kumeler()[$kumeler[0]]['tablo'];
    $detay = sebo_ek_ayna_kumeler()[$kumeler[1]]['tablo'];
    $st = $pdo->prepare("SELECT * FROM `$tablo` WHERE sebo_ref = ?");
    $st->execute([$ref]);
    $b = $st->fetch(PDO::FETCH_ASSOC);
    if (!$b) return null;
    $st = $pdo->prepare("SELECT * FROM `$detay` WHERE belge_ref = ? ORDER BY " . ($modul === 'transfer' ? 'satir_no, ' : '') . 'sebo_ref');
    $st->execute([$ref]);
    $satirlar = $st->fetchAll(PDO::FETCH_ASSOC);
    $denetim = [];
    $esit = static fn(mixed $a, float $b, float $tol = 0.011): bool => abs((float)($a ?? 0) - $b) <= $tol;
    $say = static fn(float $v): string => rtrim(rtrim(number_format($v, 2, ',', '.'), '0'), ',');
    if ($modul === 'stok_donusum' && !sebo_ek_iptal($b)) {
        foreach (['adet' => 'Adet', 'safi' => 'Safi kg', 'tutar' => 'Tutar'] as $k => $ad) {
            $s = array_sum(array_map(static fn(array $r): float => (float)($r[$k] ?? 0), $satirlar));
            $denetim[] = ['ad' => "Girdi $ad = çıktı satırları toplamı", 'ok' => $esit($b[$k], $s, $k === 'tutar' ? 0.02 * max(1, count($satirlar)) : 0.011), 'deger' => $say((float)($b[$k] ?? 0)) . ' / ' . $say($s)];
        }
        $okSafi = count(array_filter($satirlar, static fn(array $r): bool => $esit($r['safi'], (float)$r['darali'] - (float)$r['dara'])));
        $okTutar = count(array_filter($satirlar, static fn(array $r): bool => $esit($r['tutar'], round((float)$r['safi'] * (float)$r['fiyat'], 2), 0.02)));
        $denetim[] = ['ad' => 'Satırda Safi = Daralı − Dara', 'ok' => $okSafi === count($satirlar), 'deger' => $okSafi . ' / ' . count($satirlar) . ' satır'];
        $denetim[] = ['ad' => 'Satırda Tutar = Safi × Fiyat', 'ok' => $okTutar === count($satirlar), 'deger' => $okTutar . ' / ' . count($satirlar) . ' satır'];
    }
    if ($modul === 'transfer' && !sebo_ek_iptal($b)) {
        $s = array_sum(array_map(static fn(array $r): float => (float)($r['net_tutar'] ?? 0), $satirlar));
        $denetim[] = ['ad' => 'Belge toplamı = satır tutarları', 'ok' => $esit($b['belge_toplami'], $s, 0.02), 'deger' => $say((float)($b['belge_toplami'] ?? 0)) . ' / ' . $say($s)];
    }
    return ['baslik' => $b, 'satirlar' => $satirlar, 'denetim' => $denetim];
}
