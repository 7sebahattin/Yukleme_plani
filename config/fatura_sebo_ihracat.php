<?php
// =========================================================
// config/fatura_sebo_ihracat.php — v694: Fatura › Satış Faturaları › İhracat türünde SEBO ihracat faturalarının ikizi.
//   Kullanıcı kararları (2026-12-21, ihracat faturası incelemesi):
//   - SEBO'nun "İhracat Faturası ve Maliyet" ekranı bizdeki İhracat Faturası'dır (fatura + maliyet tek belge). SEBO'daki Satış Faturası
//     kullanılmıyor (resmi satış faturası Logo'da kesiliyor); ikizi kurulmaz, salt okunur aynası kalır.
//   - Resmi fatura Logo'da kesilip GİB'e elle gönderiliyor; SEBO bunu bilmiyor ve Fatura No kutusuna Logo numarası yazılmıyor
//     (Fatura No ileride Logo eşleşmesi için not olarak kalır). "GİB'e gönderildi" bizde ELLE işaretlenir; işaret konunca faturanın
//     içinden palet düzenleme kapanır (düzenleme sonraki adım). Logo REST API bağlanınca işaret oradan gelir.
//   - Cari borcu SEBO yazar (CARIHAREKET belge tipi 'İF'); bu ekran cariye ya da stoka HİÇBİR ŞEY yazmaz.
// Veri: köprü aynası (sebo_ihracat_faturalari + _detaylari + _maliyetleri) — SALT OKUNUR. Yazılan tek şey bizim işaret tablomuz
//   sebo_fatura_gib (sebo_ref → GİB'e gönderildi). Kurulum: Şema Migrasyon › SEBO Köprüsü kartı.
// Kapı: listeyi ve ayrıntıyı görmek için Satış Faturaları sayfası + SEBO İhracat Faturaları okuma izni (sebo_fatura_can);
//   maliyet ayrıca ui.sebo.fatura_maliyet (sebo_fatura_maliyet_can); işaret koymak/kaldırmak fsi_gib_can()
//   (fatura 'edit' + içerik anahtarı ui.sebo.fatura_gib, varsayılan KAPALI; yönetici her zaman).
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

require_once __DIR__ . '/sebo_kopru_core.php';

const FSI_LISTE_AZAMI = 100;
/** v705: SEBO ihracat faturaları Satış Faturaları'nda GÖSTERİLMEZ (ayrı alan: ihracat_maliyet.php). */
const FSI_SATISTA_GOSTER = false;

/** SEBO ihracat faturaları bu kullanıcıya Satış Faturaları içinde gösterilir mi? (izin + ayna kurulu)
 *  v705 (kullanıcı kararı 2026-12-24): HAYIR — ihracat faturaları SEBO'daki gibi AYRI alandadır: Operasyon › İhracat ve Maliyet
 *  (ihracat_maliyet.php). Satış Faturaları'nda SEBO satırı yok; ?sebo=REF yeni sayfaya yönlenir. Kod ve GİB tablosu durur, veri silinmez. */
function fsi_kullanilir(PDO $pdo): bool
{
    if (FSI_SATISTA_GOSTER === false) return false;
    if (!function_exists('sebo_fatura_can') || !sebo_fatura_can()) return false;
    if (!fatura_sebo_depo_serbest()) return false;   // v695: depo kısıtlı kullanıcıya SEBO satırı yok
    return sebo_kopru_hazir($pdo) && sebo_fatura_hazir($pdo);
}

/** v705: eski Satış Faturaları ?sebo=REF bağlantısı → Operasyon › İhracat ve Maliyet (ihracat_maliyet.php?ref=REF). Yetkisizde hiçbir şey yapmaz. */
function fsi_eski_bag_yonlendir(): void
{
    $r = $_GET['sebo'] ?? null;
    if (!is_string($r) || !ctype_digit($r) || (int)$r <= 0 || !function_exists('sebo_fatura_can') || !sebo_fatura_can()) return;
    header('Location: ihracat_maliyet.php?ref=' . (int)$r, true, 301);
    exit;
}

/** GİB işaretini koyma/kaldırma kapısı: ekrandaki düğme ve sebo_fatura_gib.php AYNI fonksiyonu kullanır. */
function fsi_gib_can(): bool
{
    if (!function_exists('sebo_fatura_can') || !sebo_fatura_can()) return false;
    if (!function_exists('fatura_can') || !fatura_can('edit')) return false;
    return function_exists('icerik_can') && icerik_can('sebo.fatura_gib');
}

/** GİB işaret tablosu (sebo_fatura_gib) kurulu mu? Önbelleksiz: göç kartından hemen sonra görünsün. */
function fsi_gib_hazir(PDO $pdo): bool
{
    return sebo_fatura_gib_hazir($pdo);
}

/** Faturanın GİB işareti; işaret yoksa ya da tablo kurulu değilse null. @return array{gonderildi:int,isaretleyen:?int,isaret_zamani:?string,aciklama:?string,ad:?string}|null */
function fsi_gib_oku(PDO $pdo, int $ref): ?array
{
    if ($ref <= 0 || !fsi_gib_hazir($pdo)) return null;
    $st = $pdo->prepare("SELECT g.gonderildi, g.isaretleyen, g.isaret_zamani, g.aciklama, COALESCE(NULLIF(u.display_name, ''), u.username) AS ad
        FROM sebo_fatura_gib g LEFT JOIN users u ON u.id = g.isaretleyen WHERE g.sebo_ref = ?");
    $st->execute([$ref]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}

/**
 * SEBO'da "sil ve aynı numarayla yeniden faturala" akışında işaret eski (silinen) REF'te kalır. Aynı şubede aynı belge
 * numaralı, SİLİNMİŞ ve GİB işaretli eski fatura varsa onun belge no'sunu döner (yeni fatura da gönderilmiş sayılır).
 */
function fsi_gib_onceki(PDO $pdo, int $ref): ?array
{
    if (!fsi_gib_hazir($pdo)) return null;
    $st = $pdo->prepare("SELECT o.sebo_ref, o.belge_no, g.aciklama FROM sebo_ihracat_faturalari f
        JOIN sebo_ihracat_faturalari o ON o.belge_no = f.belge_no AND COALESCE(o.sube_ref, 0) = COALESCE(f.sube_ref, 0)
            AND o.sebo_ref <> f.sebo_ref AND o.silindi = 1
        JOIN sebo_fatura_gib g ON g.sebo_ref = o.sebo_ref AND g.gonderildi = 1
        WHERE f.sebo_ref = ? AND f.silindi = 0 AND f.belge_no IS NOT NULL
        ORDER BY o.sebo_ref DESC LIMIT 1");
    $st->execute([$ref]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}

/** GİB'e gönderildi mi? Faturanın içinden palet düzenleme bu true olunca kapanır (yeniden faturalanan belge eski işareti taşır). */
function fsi_gib_gonderildi(PDO $pdo, int $ref): bool
{
    $g = fsi_gib_oku($pdo, $ref);
    if ($g !== null && (int)$g['gonderildi'] === 1) return true;
    return $g === null && fsi_gib_onceki($pdo, $ref) !== null;
}

/**
 * GİB işaretini koy / kaldır. Fatura aynada olmalı ve silinmemiş olmalı. Değişmeyen istek "zaten" döner (audit yazılmaz).
 * @return array{ok:bool,mesaj:string}
 */
function fsi_gib_isaretle(PDO $pdo, int $ref, bool $gonderildi, int $uid, string $aciklama = ''): array
{
    if (!fsi_gib_hazir($pdo)) return ['ok' => false, 'mesaj' => 'GİB işaret tablosu kurulmamış. Yönetici: Şema Migrasyon › SEBO Köprüsü kartı.'];
    $st = $pdo->prepare('SELECT sebo_ref, belge_no, silindi, iptal FROM sebo_ihracat_faturalari WHERE sebo_ref = ?');
    $st->execute([$ref]);
    $f = $st->fetch(PDO::FETCH_ASSOC);
    if (!$f) return ['ok' => false, 'mesaj' => 'Fatura bulunamadı.'];
    if ((int)$f['silindi'] === 1) return ['ok' => false, 'mesaj' => 'Bu fatura SEBO\'da silinmiş; işaret konamaz.'];
    if ($gonderildi && (int)$f['iptal'] === 1) return ['ok' => false, 'mesaj' => 'İptal edilen fatura GİB\'e gönderildi olarak işaretlenemez.'];
    $aciklama = mb_substr(trim($aciklama), 0, 160);
    if ($aciklama !== '' && function_exists('tr_buyuk')) $aciklama = tr_buyuk($aciklama);
    $eski = fsi_gib_oku($pdo, $ref);
    $eskiDeger = $eski !== null && (int)$eski['gonderildi'] === 1;
    if ($eskiDeger === $gonderildi) return ['ok' => true, 'mesaj' => $gonderildi ? 'Fatura zaten GİB\'e gönderildi olarak işaretli.' : 'Faturada GİB işareti yok.'];
    $simdi = date('Y-m-d H:i:s');
    // İşaret kaldırılırken not (Logo fatura no) SİLİNMEZ; yeni not yalnız işaret konurken yazılır.
    $yeniNot = $gonderildi ? ($aciklama !== '' ? $aciklama : null) : ($eski['aciklama'] ?? null);
    $guncelle = $pdo->prepare('UPDATE sebo_fatura_gib SET gonderildi = ?, isaretleyen = ?, isaret_zamani = ?, aciklama = ?, updated_at = ? WHERE sebo_ref = ?');
    if ($eski === null) {
        try {
            $pdo->prepare('INSERT INTO sebo_fatura_gib (sebo_ref, gonderildi, isaretleyen, isaret_zamani, aciklama, updated_at) VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([$ref, $gonderildi ? 1 : 0, $uid, $simdi, $yeniNot, $simdi]);
        } catch (PDOException $e) {
            // Aynı anda iki istek: satırı öteki açtı. Durum aynıysa "zaten", değilse güncelle.
            $simdiki = fsi_gib_oku($pdo, $ref);
            if ($simdiki === null) throw $e;
            if (((int)$simdiki['gonderildi'] === 1) === $gonderildi) return ['ok' => true, 'mesaj' => $gonderildi ? 'Fatura zaten GİB\'e gönderildi olarak işaretli.' : 'Faturada GİB işareti yok.'];
            $guncelle->execute([$gonderildi ? 1 : 0, $uid, $simdi, $yeniNot, $simdi, $ref]);
        }
    } else {
        $guncelle->execute([$gonderildi ? 1 : 0, $uid, $simdi, $yeniNot, $simdi, $ref]);
    }
    if (function_exists('audit_log_event')) {
        audit_log_event($gonderildi ? 'sebo_fatura_gib_isaret' : 'sebo_fatura_gib_kaldir', 'fatura', $ref,
            ['gonderildi' => $eskiDeger ? 1 : 0, 'aciklama' => $eski['aciklama'] ?? null],
            ['gonderildi' => $gonderildi ? 1 : 0, 'belge_no' => $f['belge_no'], 'aciklama' => $yeniNot], $uid);
    }
    return ['ok' => true, 'mesaj' => $gonderildi ? 'Fatura ' . $f['belge_no'] . ' GİB\'e gönderildi olarak işaretlendi.' : 'Fatura ' . $f['belge_no'] . ' için GİB işareti kaldırıldı.'];
}

/**
 * Satış Faturaları süzgecini SEBO aynasına uygular. $f: fatura_liste_suzgec biçimi (ara, durum, donem, bas, bit, cari_id).
 * ara: rakamsa belge no / fatura no / takip no; değilse cari adı-kodu, takip no, GÇB no, gönderici.
 * cari_id: bizim cari kartı → sebo_esleme (tur cari) üzerinden SEBO cari REF'leri.
 * @return array{satirlar:list<array<string,mixed>>,toplam_satir:int}
 */
function fsi_liste(PDO $pdo, array $f, int $limit = FSI_LISTE_AZAMI): array
{
    $w = ['h.silindi = 0']; $p = [];
    $kac = static fn(string $s): string => '%' . strtr($s, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
    $ara = trim((string)($f['ara'] ?? ''));
    if ($ara !== '') {
        if (ctype_digit($ara)) {
            $w[] = "(h.belge_no = ? OR h.fatura_no = ? OR h.takip_no LIKE ? ESCAPE '!')";
            array_push($p, (int)$ara, (int)$ara, $kac($ara));
        } else {
            $w[] = "(h.takip_no LIKE ? ESCAPE '!' OR h.gcb_no LIKE ? ESCAPE '!' OR h.gonderici LIKE ? ESCAPE '!' OR h.aciklama LIKE ? ESCAPE '!'
                OR EXISTS (SELECT 1 FROM sebo_kartlar k WHERE k.tur = 'cari' AND k.sebo_anahtar = CONCAT('', h.cari_ref) AND (k.ad LIKE ? ESCAPE '!' OR k.kod LIKE ? ESCAPE '!')))";
            $d = $kac($ara);
            array_push($p, $d, $d, $d, $d, $d, $d);
        }
    }
    $durum = (string)($f['durum'] ?? 'tumu');
    if ($durum === 'gecerli') $w[] = 'h.iptal = 0';
    elseif ($durum === 'iptal') $w[] = 'h.iptal = 1';
    [$bas, $bit] = fatura_donem_araligi($f);
    if ($bas !== '') { $w[] = 'h.tarih >= ?'; $p[] = $bas; }
    if ($bit !== '') { $w[] = 'h.tarih <= ?'; $p[] = $bit; }
    $cari = (int)($f['cari_id'] ?? 0);
    if ($cari > 0) {
        $w[] = "CONCAT('', h.cari_ref) IN (SELECT e.sebo_anahtar FROM sebo_esleme e WHERE e.tur = 'cari' AND e.yerel_tablo = 'cari_kartlar' AND e.yerel_id = ?)";
        $p[] = $cari;
    }
    $where = 'WHERE ' . implode(' AND ', $w);
    $say = $pdo->prepare("SELECT COUNT(*) FROM sebo_ihracat_faturalari h $where");
    $say->execute($p);
    $limit = max(1, min(FSI_LISTE_AZAMI, $limit));
    $st = $pdo->prepare("SELECT h.*, (SELECT COUNT(*) FROM sebo_ihracat_fatura_detaylari d WHERE d.belge_ref = h.sebo_ref) AS satir_say
        FROM sebo_ihracat_faturalari h $where ORDER BY h.tarih DESC, h.sebo_ref DESC LIMIT $limit");
    $st->execute($p);
    $satirlar = $st->fetchAll(PDO::FETCH_ASSOC);
    if ($satirlar && fsi_gib_hazir($pdo)) {
        $refs = array_map(static fn(array $r): int => (int)$r['sebo_ref'], $satirlar);
        $g = $pdo->prepare('SELECT sebo_ref FROM sebo_fatura_gib WHERE gonderildi = 1 AND sebo_ref IN (' . implode(',', array_fill(0, count($refs), '?')) . ')');
        $g->execute($refs);
        $isaretli = array_flip(array_map('intval', $g->fetchAll(PDO::FETCH_COLUMN)));
        foreach ($satirlar as &$r) $r['gib'] = isset($isaretli[(int)$r['sebo_ref']]) ? 1 : 0;
        unset($r);
    }
    return ['satirlar' => $satirlar, 'toplam_satir' => (int)$say->fetchColumn()];
}

/** Döviz kodu (SEBO 'TL' / boş = TL). */
function fsi_doviz(array $b): string
{
    $k = (string)($b['dov_kodu'] ?? '');
    return $k !== '' ? $k : ((int)($b['dov_ref'] ?? 0) > 0 ? '#' . (int)$b['dov_ref'] : 'TL');
}

/** Satış Faturaları sayfasında SEBO faturasının adresi (süzgeç korunur). */
function fsi_url(int $ref, array $q = []): string
{
    unset($q['id'], $q['sebo']);
    return 'satis_faturalari.php?' . http_build_query(['sebo' => $ref] + $q);
}

/** Sol listede bir SEBO ihracat faturası satırı (yerel satırla aynı görünüm; "SEBO" rozeti). $c: sebo_palet_kart_cozum sonucu. */
function fsi_liste_satiri(array $r, array $c, bool $secili, array $q): string
{
    $ref = (int)$r['sebo_ref'];
    $iptal = (int)$r['iptal'] === 1;
    $k = $c['cari'][(string)(int)($r['cari_ref'] ?? 0)] ?? null;
    $cari = $k !== null ? ($k['ad'] !== '' ? $k['ad'] : $k['kod']) : ((int)($r['cari_ref'] ?? 0) > 0 ? 'Cari #' . (int)$r['cari_ref'] : '');
    $alt = array_filter([fatura_tarih_tr((string)$r['tarih']), $cari, (string)($r['takip_no'] ?? '') !== '' ? 'Takip ' . $r['takip_no'] : '',
        (int)$r['satir_say'] > 0 ? (int)$r['satir_say'] . ' satır' : ''], static fn($x) => $x !== '');
    $roz = ($iptal ? '<span class="ft-rozet ft-rozet--iptal">İPTAL</span>' : '')
        . ((int)($r['gib'] ?? 0) === 1 ? '<span class="ft-rozet ft-rozet--tamam" title="Logo\'da kesilip GİB\'e gönderildi (elle işaret)">GİB</span>' : '');
    return '<li><a class="ft-satir' . ($iptal ? ' ft-satir--iptal' : '') . '" href="' . h(fsi_url($ref, $q)) . '" data-sebo-ref="' . $ref . '" data-tur="satis_ihracat"' . ($secili ? ' aria-current="true"' : '') . '>'
        . '<span class="ft-satir-ust"><span class="ft-no">' . h((string)($r['belge_no'] ?? '')) . '</span> ' . fatura_tur_rozet('satis_ihracat') . ' <span class="ft-rozet ft-rozet--sebo" title="SEBO\'daki ihracat faturası (salt okunur)">SEBO</span></span>'
        . '<span class="ft-satir-alt">' . h(implode(' · ', $alt)) . '</span>'
        . '<span class="ft-satir-sag"><b class="ft-tutar">' . h(sebo_fatura_para($r['tutar'])) . ' ' . h(fsi_doviz($r)) . '</b>' . $roz . '</span></a></li>';
}

/** Sol listeye karışacak SEBO satırları: [[tarih, html], …] (liste tarihe göre yerel belgelerle birleştirilir). */
function fsi_liste_ogeleri(PDO $pdo, array $L, ?int $seciliRef, array $q): array
{
    if (!$L['satirlar']) return [];
    $c = sebo_palet_kart_cozum($pdo, $L['satirlar'], [['cari', 'cari_ref']]);
    $o = [];
    foreach ($L['satirlar'] as $r) $o[] = [(string)$r['tarih'], fsi_liste_satiri($r, $c, $seciliRef !== null && (int)$r['sebo_ref'] === $seciliRef, $q)];
    return $o;
}

/**
 * Sağ panel: SEBO ihracat faturası bizim fatura görünümümüzde. Etiketler bizim adlarımız (Daralı → Brüt KG, Safi → Net KG);
 * SEBO'nun "Net"i (= Safi − Fire) "Fatura KG". Maliyet (A ürün · B ambalaj · C palet · D ortak · E özel) yalnız maliyet izniyle.
 */
function fsi_detay_html(PDO $pdo, int $ref, array $q = []): string
{
    $y = sebo_fatura_detay($pdo, $ref);
    $geri = 'satis_faturalari.php' . ($q ? '?' . http_build_query(array_diff_key($q, ['sebo' => 1, 'id' => 1])) : '');
    if ($y === null) {
        return '<section class="ft-detay" id="ftDetay" aria-label="Belge detayı"><div class="ft-detay-bos"><p>Bu SEBO faturası aynada yok.</p>'
            . '<p><a class="btn" href="' . h($geri) . '">← Liste</a></p></div></section>';
    }
    $b = $y['baslik'];
    $maliyetCan = sebo_fatura_maliyet_can();
    $c = sebo_palet_kart_cozum($pdo, array_merge([$b], $y['satirlar'], $maliyetCan ? $y['maliyet'] : []), sebo_fatura_kart_alanlari());
    $kart = static function (string $tur, mixed $r) use ($c): string {
        if ($r === null || $r === '' || (int)$r <= 0) return '—';
        $k = $c[$tur][(string)(int)$r] ?? null;
        return $k === null ? '#' . (int)$r : ($k['ad'] !== '' ? $k['ad'] : $k['kod']);
    };
    $kg = static fn(mixed $v): string => sebo_palet_kg($v);
    $para = static fn(mixed $v): string => sebo_fatura_para($v);
    $ondalik = static fn(mixed $v): string => $v === null || $v === '' ? '' : rtrim(rtrim(number_format((float)$v, 4, ',', '.'), '0'), ',');
    $dv = fsi_doviz($b);
    $iptal = (int)$b['iptal'] === 1;
    $silindi = (int)$b['silindi'] === 1;
    $kurYok = sebo_fatura_kur_yok($b);
    $kur = (float)($b['dov_kuru'] ?? 0) > 0 ? (float)$b['dov_kuru'] : 1.0;
    $no = static fn(mixed $v): string => (int)($v ?? 0) > 0 ? (string)(int)$v : '';

    // GİB işareti
    $gib = fsi_gib_oku($pdo, $ref);
    $gibVar = $gib !== null && (int)$gib['gonderildi'] === 1;
    $gibH = '';
    if (!fsi_gib_hazir($pdo)) {
        $gibH = '<p class="ft-ipucu">GİB işareti için kurulum gerekli (Şema Migrasyon › SEBO Köprüsü).</p>';
    } else {
        $kim = $gibVar ? trim((string)($gib['ad'] ?? '')) : '';
        $durum = $gibVar
            ? '<span class="ft-rozet ft-rozet--tamam">GİB\'e gönderildi</span> <small class="ft-ipucu">' . h(fatura_tarih_tr(substr((string)$gib['isaret_zamani'], 0, 10))) . ($kim !== '' ? ' · ' . h($kim) : '')
                . ((string)($gib['aciklama'] ?? '') !== '' ? ' · ' . h((string)$gib['aciklama']) : '') . '</small>'
            : '<span class="ft-rozet ft-rozet--uyari">GİB\'e gönderilmedi</span>';
        $onceki = (!$gibVar && $gib === null) ? fsi_gib_onceki($pdo, $ref) : null;
        if ($onceki !== null) {
            $durum = '<span class="ft-rozet ft-rozet--tamam">GİB\'e gönderildi</span> <small class="ft-ipucu">SEBO\'da silinip aynı numarayla yeniden kesilen eski faturada işaretli'
                . ((string)($onceki['aciklama'] ?? '') !== '' ? ' · ' . h((string)$onceki['aciklama']) : '') . '. İşareti bu faturaya da koyabilirsiniz.</small>';
        }
        $btn = '';
        if (fsi_gib_can() && !$silindi && !($iptal && !$gibVar)) {
            $btn = '<form method="post" action="sebo_fatura_gib.php" class="ft-gib-form" data-ft-ajax novalidate data-ok="' . ($gibVar ? 'GİB işareti kaldırıldı' : 'GİB\'e gönderildi olarak işaretlendi') . '"'
                . ($gibVar ? ' data-onay="GİB işareti kaldırılsın mı? Faturanın içinden palet düzenleme yeniden açılır."' : '') . '>'
                . '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">'
                . '<input type="hidden" name="ref" value="' . $ref . '"><input type="hidden" name="gonderildi" value="' . ($gibVar ? '0' : '1') . '">'
                . '<input type="hidden" name="geri" value="' . h(fsi_url($ref, $q)) . '">'
                . (!$gibVar ? '<input type="text" name="aciklama" maxlength="160" placeholder="Logo fatura no (isteğe bağlı)" aria-label="Logo fatura numarası ya da not">' : '')
                . '<button type="submit" class="btn' . ($gibVar ? '' : ' btn-primary') . '">'
                . ($gibVar ? 'GİB işaretini kaldır' : 'GİB\'e gönderildi olarak işaretle') . '</button></form>';
        }
        $gibH = '<div class="ft-gib" data-gib="' . ($gibVar ? '1' : '0') . '"><p>' . $durum . '</p>' . $btn
            . '<p class="ft-ipucu">Resmi fatura Logo\'da kesilip GİB\'e gönderilince işaretleyin. İşaret konunca bu faturanın palet düzenlemesi kapanır.</p></div>';
    }

    // Satırlar
    $tr = '';
    $kartlar = '';
    foreach ($y['satirlar'] as $n => $r) {
        $satirTutarTl = (float)($r['tutar'] ?? 0) * $kur;
        $satirMaliyet = $r['maliyet_fiyat'] !== null ? (float)$r['maliyet_fiyat'] * (float)($r['safi'] ?? 0) : null;
        $yk = (int)($r['yukleme_ref'] ?? 0) <= 0 ? '' : ((string)($r['yk_belge_no'] ?? '') !== '' ? 'Yükleme ' . $r['yk_belge_no'] . ((string)($r['yk_plaka'] ?? '') !== '' ? ' · ' . $r['yk_plaka'] : '') : 'Yükleme ref ' . (int)$r['yukleme_ref']);
        $tr .= '<tr><td class="ft-sayi">' . ($n + 1) . '</td><td>' . h($kart('stok', $r['stok_ref'])) . ($yk !== '' ? '<small class="ft-ipucu"> · ' . h($yk) . '</small>' : '') . '</td>'
            . '<td>' . h($kart('ambalaj', $r['ambalaj_ref'])) . '</td>'
            . '<td class="ft-sayi">' . h($kg($r['palet'])) . '</td><td class="ft-sayi">' . h($kg($r['adet'])) . '</td>'
            . '<td class="ft-sayi">' . h($kg($r['darali'])) . '</td><td class="ft-sayi">' . h($kg($r['safi'])) . '</td><td class="ft-sayi">' . h($kg($r['fire'])) . '</td>'
            . '<td class="ft-sayi"><b>' . h($kg($r['net'])) . '</b></td><td class="ft-sayi">' . h($ondalik($r['fiyat'])) . '</td><td class="ft-sayi">' . h($para($r['tutar'])) . '</td>'
            . ($maliyetCan ? '<td class="ft-sayi">' . h($ondalik($r['maliyet_fiyat'])) . '</td><td class="ft-sayi">' . ($satirMaliyet !== null ? h($para($satirMaliyet)) : '—') . '</td>'
                . '<td class="ft-sayi">' . ($satirMaliyet !== null && !$kurYok ? h($para($satirTutarTl - $satirMaliyet)) : '—') . '</td>' : '')
            . '</tr>';
        $kartlar .= '<article class="ft-hk"><div class="ft-hk-ust"><span><b>' . h($kart('stok', $r['stok_ref'])) . '</b> · ' . h($kart('ambalaj', $r['ambalaj_ref'])) . '</span>'
            . '<span class="ft-miktar">' . h($kg($r['net'])) . ' kg</span></div><div class="ft-hk-alt"><span>' . h($kg($r['adet'])) . ' adet · ' . h($ondalik($r['fiyat'])) . ' · <b>' . h($para($r['tutar'])) . ' ' . h($dv) . '</b></span>'
            . ($yk !== '' ? '<span>' . h($yk) . '</span>' : '') . '</div></article>';
    }
    $th = '<th scope="col" class="ft-sayi">#</th><th scope="col">Ürün</th><th scope="col">Ambalaj</th><th scope="col" class="ft-sayi">Palet</th><th scope="col" class="ft-sayi">Adet</th>'
        . '<th scope="col" class="ft-sayi">Brüt KG</th><th scope="col" class="ft-sayi">Net KG</th><th scope="col" class="ft-sayi">Fire</th><th scope="col" class="ft-sayi" title="SEBO: Net = Safi − Fire">Fatura KG</th>'
        . '<th scope="col" class="ft-sayi">Fiyat (' . h($dv) . ')</th><th scope="col" class="ft-sayi">Tutar</th>'
        . ($maliyetCan ? '<th scope="col" class="ft-sayi">Maliyet fiyatı</th><th scope="col" class="ft-sayi">Satır maliyeti (TL)</th><th scope="col" class="ft-sayi">Satır K/Z (TL)</th>' : '');
    $satirH = '<h3 class="ft-bolum-baslik">Satırlar <small>' . count($y['satirlar']) . '</small></h3>'
        . (!$y['satirlar'] ? '<p class="ft-ipucu">' . ($iptal ? 'İptal edilen faturanın satırları SEBO\'da silinir.' : 'Satır yok.') . '</p>'
            : '<div class="ft-dtablo-kaydir table-wrap"><table class="data-table ft-tablo ft-dtablo"><caption class="ft-sr">Fatura satırları</caption><thead><tr>' . $th . '</tr></thead><tbody>' . $tr . '</tbody>'
            . '<tfoot><tr><th colspan="3">Toplam</th><th class="ft-sayi">' . h($kg($b['palet'])) . '</th><th class="ft-sayi">' . h($kg($b['adet'])) . '</th><th class="ft-sayi">' . h($kg($b['darali'])) . '</th>'
            . '<th class="ft-sayi">' . h($kg($b['safi'])) . '</th><th class="ft-sayi">' . h($kg($b['fire'])) . '</th><th class="ft-sayi">' . h($kg($b['net'])) . '</th><th></th><th class="ft-sayi">' . h($para($b['tutar'])) . '</th>'
            . ($maliyetCan ? '<th colspan="3"></th>' : '') . '</tr></tfoot></table></div><div class="ft-hk-liste">' . $kartlar . '</div>');

    // Toplamlar (SEBO ekranındaki sağ alt kutu)
    $tlTutar = sebo_fatura_tl_tutar($b);
    $top = [
        ['Tutar', $para($b['tutar']) . ' ' . $dv],
        ['KDV %' . sebo_fatura_oran($b['kdv_orani']), $para($b['kdv_tutari']) . ' ' . $dv],
        ['Kur', $dv === 'TL' ? '1' : ($kurYok ? 'girilmemiş' : $ondalik($b['dov_kuru']))],
        ['Tutar (TL)', $kurYok ? 'kur yok' : $para($tlTutar) . ' TL'],
    ];
    if ($maliyetCan) {
        $top[] = ['Maliyet (TL)', $para($b['maliyet_tutar']) . ' TL'];
        // K/Z = KDV'siz tutar × kur − maliyet (satır K/Z ile aynı hesap; KDV kâr değildir).
        $kurKz = (float)($b['dov_kuru'] ?? 0);
        $top[] = ['K/Z (TL)', $kurYok ? 'kur yok' : $para(round((float)($b['tutar'] ?? 0) * ($kurKz > 0 ? $kurKz : 1.0), 2) - (float)($b['maliyet_tutar'] ?? 0)) . ' TL'];
    }
    if ((float)($b['avans'] ?? 0) != 0.0) $top[] = ['Avans', $para($b['avans']) . ' ' . $dv];
    $topH = '<dl class="ft-dl ft-sebo-toplam">';
    foreach ($top as [$ad, $v]) $topH .= '<div><dt>' . h($ad) . '</dt><dd>' . h($v) . '</dd></div>';
    $topH .= '</dl>';

    // Maliyet dökümü
    $mlyH = '';
    if ($maliyetCan) {
        $gruplar = sebo_fatura_maliyet_gruplari($y['maliyet']);
        $mlyH = '<h3 class="ft-bolum-baslik">Maliyet <small>TL</small></h3>';
        if (!$gruplar) {
            $mlyH .= '<p class="ft-ipucu">Bu faturada SEBO\'da maliyet yapılmamış.</p>';
        } else {
            $mlyH .= '<dl class="ft-dl ft-sebo-maliyet">';
            foreach ($gruplar as $kod => $g) $mlyH .= '<div><dt>' . h($kod . ' · ' . $g['ad']) . '</dt><dd>' . h($para($g['tutar'])) . '</dd></div>';
            $mlyH .= '<div><dt><b>Toplam maliyet</b></dt><dd><b>' . h($para(array_sum(array_column($gruplar, 'tutar')))) . '</b></dd></div></dl>';
            foreach ($gruplar as $kod => $g) {
                $mlyH .= '<details class="ft-sebo-grup"><summary>' . h($kod . ' · ' . $g['ad']) . ' <small class="ft-ipucu">' . count($g['satirlar']) . ' kalem</small></summary>'
                    . '<div class="table-wrap"><table class="data-table ft-tablo tablo-kart"><thead><tr><th scope="col">Kalem</th><th scope="col">Ürün</th><th scope="col" class="ft-sayi">Miktar</th><th scope="col" class="ft-sayi">Fiyat</th><th scope="col" class="ft-sayi">Tutar</th></tr></thead><tbody>';
                foreach ($g['satirlar'] as $m) {
                    $mlyH .= '<tr><td data-label="Kalem">' . h($kart('stok', $m['stok_ref'])) . '</td><td data-label="Ürün">' . ((int)($m['urun_ref'] ?? 0) > 0 ? h($kart('stok', $m['urun_ref'])) : '<span class="ft-ipucu">Tüm ürünler</span>') . '</td>'
                        . '<td class="ft-sayi" data-label="Miktar">' . h($ondalik($m['miktar'])) . '</td><td class="ft-sayi" data-label="Fiyat">' . h($ondalik($m['fiyat'])) . '</td><td class="ft-sayi" data-label="Tutar">' . h($para($m['tutar'])) . '</td></tr>';
                }
                $mlyH .= '</tbody></table></div></details>';
            }
        }
    }

    // Diğer bilgiler (SEBO başlık kutuları, bizim adlarla)
    $dl = [];
    $ek = [
        'Fatura No (Logo eşleşmesi)' => $no($b['fatura_no']),
        'Takip No' => (string)($b['takip_no'] ?? ''),
        'G.Ç.B. No' => (string)($b['gcb_no'] ?? ''),
        'Gönderici' => (string)($b['gonderici'] ?? ''),
        'Teslim Kodu' => (string)($b['teslim_kodu'] ?? ''),
        'Çıkış Yeri' => (string)($b['cikis_yeri'] ?? ''),
        'Teslim Yeri' => (string)($b['teslim_yeri'] ?? ''),
        'Şube' => (int)($b['sube_ref'] ?? 0) > 0 ? $kart('sube', $b['sube_ref']) : '',
        'SEBO kaydı' => trim((string)($b['user_name'] ?? '') . ' · ' . trim((string)($b['user_act'] ?? '')) . ' · ' . ((string)($b['user_time'] ?? '') !== '' ? date('d.m.Y H:i', (int)strtotime((string)$b['user_time'])) : ''), ' ·'),
        'SEBO Ref' => (string)$ref,
    ];
    foreach ($ek as $ad => $v) if ($v !== '') $dl[] = '<div><dt>' . h($ad) . '</dt><dd>' . h($v) . '</dd></div>';
    $diger = $dl ? '<h3 class="ft-bolum-baslik">Diğer bilgiler</h3><dl class="ft-dl">' . implode('', $dl) . '</dl>' : '';

    $bag = [];
    if (muhasebe_sayfa_can('sebo_ihracat_faturalari')) $bag[] = '<a href="ihracat_maliyet.php?ref=' . $ref . '">SEBO ayrıntısı ve tutarlılık</a>';
    if (function_exists('sebo_cari_hareket_hazir') && sebo_cari_hareket_hazir($pdo) && muhasebe_sayfa_can('sebo_cari_hareketler') && (int)($b['cari_ref'] ?? 0) > 0) {
        $bag[] = '<a href="sebo_cari_hareketler.php?cari=' . (int)$b['cari_ref'] . '">Cari ekstre (SEBO)</a>';
    }
    $bagH = $bag ? '<p class="ft-baglar"><b>Bağlantılar:</b> ' . implode(' · ', $bag) . '</p>' : '';

    $meta1 = '<span>' . h(fatura_tarih_tr((string)$b['tarih'])) . '</span><span>Cari: ' . h($kart('cari', $b['cari_ref'])) . '</span><span>' . h($dv) . ($dv !== 'TL' && !$kurYok ? ' · kur ' . h($ondalik($b['dov_kuru'])) : '') . '</span>';
    $serit = $silindi ? '<div class="ft-iptal-serit" role="note"><b>SEBO\'da silindi.</b> Kayıt yalnız geçmiş için görünür.</div>'
        : ($iptal ? '<div class="ft-iptal-serit" role="note"><b>SEBO\'da iptal edildi.</b> Bağlı araç yüklemesinin kilidi kalktı.</div>' : '');
    $bilgi = '<p class="ft-bilgi-kutu">Bu fatura SEBO\'da kesildi ve maliyeti SEBO\'da yapıldı. Cari borcu SEBO yazar; burada cariye ya da stoka hareket yazılmaz.'
        . ' Değişiklik şimdilik SEBO\'da yapılır.</p>';
    return '<section class="ft-detay" id="ftDetay" data-sebo-ref="' . $ref . '" data-tur="satis_ihracat" data-durum="' . ($iptal ? 'iptal' : 'gecerli') . '" aria-label="Belge detayı"><div class="ft-detay-kart">'
        . '<a class="ft-geri" href="' . h($geri) . '"><span aria-hidden="true">&#8592;</span> Liste</a>'
        . '<header class="ft-baslik"><div class="ft-baslik-satir"><h2 class="ft-unvan">' . h((string)($b['belge_no'] ?? '')) . '</h2><span class="ft-baslik-rozet">' . fatura_tur_rozet('satis_ihracat')
        . ' <span class="ft-rozet ft-rozet--sebo">SEBO</span>' . ($iptal ? ' <span class="ft-rozet ft-rozet--iptal">İPTAL</span>' : '') . '</span></div>'
        . '<div class="ft-meta">' . $meta1 . '</div></header>'
        . $serit . $gibH
        . '<div class="ft-detay-icerik">' . $satirH . $topH . $mlyH . $diger . $bagH
        . ((string)($b['aciklama'] ?? '') !== '' ? '<p class="ft-notlar"><b>Açıklama:</b> ' . h((string)$b['aciklama']) . '</p>' : '')
        . $bilgi . '</div></div></section>';
}
