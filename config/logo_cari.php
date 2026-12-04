<?php
// =========================================================
// config/logo_cari.php — Logo Aktarım 2. aşama: Logo cari kartları → cari_kartlar (include-only)
//
// Kurallar (sahip kararları, 04.12.2026):
//  - Yalnız AKTİF Logo kartları aktarılır; pasifler eşleme defterine "atlandi" (neden: pasif) yazılır.
//  - Bizim sistemde VKN/TCKN TEKİLDİR → aynı kimliği taşıyan Logo kartları (konkordato kopyaları, aynı kişinin 120 ve 320
//    hesabı) TEK cari kart olur; bütün Logo kodları eşleme defterinde o carinin altına bağlanır (birincil + birlesti).
//  - Kartın bilgileri grubun "temsilci" kartından gelir: SON İŞLEM yapılan kart = muhasebe fişlerinde (gl_fis) yalnız
//    satınalma (2), satış (3), cari hesap fişi (4), çek (5), banka (6) kaynaklı satırların en son tarihi. Açılış/devir ve
//    elle mahsup (420/421 konkordato aktarımı) SAYILMAZ. Hareket yoksa: kodunda KONK geçen kart, o da yoksa en son
//    değiştirilen kart.
//  - Temizlik: geçersiz VKN/TCKN → boş + kontrol listesi; 1111111111 → boş + not (Logo değeri defterde); geçersiz e-posta
//    → boş; telefon → başında 0 olmadan 10 hane (yurt dışı numara olduğu gibi).
//  - Bizde aynı VKN/TCKN'li kart varsa YENİ kart açılmaz: bağlanır, yalnız BOŞ alanları doldurulur.
//  - Yazma YALNIZ cari_kart_kaydet() ile (cari_core); eşleme defteri + cari_edonusum bu dosyadan.
//  - Tekrar çalıştırmak güvenlidir: defterde hedefi olan Logo kaydı yeniden aktarılmaz.
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

require_once __DIR__ . '/logo_xml.php';
if (!function_exists('cari_kart_kaydet')) require_once __DIR__ . '/cari_core.php';   // test köprüsü çekirdeği başka yoldan yükleyebilir

const LOGO_CARI_PARTI_GRUP = 400;   // bir "Aktar" basışında en çok işlenen grup (paylaşımlı sunucu süre sınırı için)

/** Kapı (TEK yer): read = sayfayı gör · yukle = dosya yükle · aktar = cari kartlara aktar. Yönetici her zaman. */
function logo_cari_can(string $eylem): bool
{
    return match ($eylem) {
        'read'  => muhasebe_sayfa_can('cari_logo_aktarim'),
        'yukle' => muhasebe_sayfa_islem_can('cari_logo_aktarim', 'create'),
        'aktar' => muhasebe_sayfa_islem_can('cari_logo_aktarim', 'create') && cari_can('create'),
        default => false,
    };
}

/** Kontrol notu kodu → Türkçe açıklama. */
function logo_cari_not_adlari(): array
{
    return [
        'vkn_1111'          => 'Vergi no 1111111111 (bilinmiyor): boş bırakıldı',
        'vkn_gecersiz'      => 'Vergi no geçersiz: boş bırakıldı',
        'tckn_gecersiz'     => 'T.C. kimlik no geçersiz: boş bırakıldı',
        'kimlik_yok'        => 'Vergi no / T.C. kimlik no yok',
        'telefon_gecersiz'  => 'Telefon 10 haneye çevrilemedi: boş bırakıldı',
        'telefon_yabanci'   => 'Yurt dışı telefon olduğu gibi alındı',
        'eposta_gecersiz'   => 'E-posta geçersiz: boş bırakıldı',
        'eposta_coklu'      => 'Birden çok e-posta: ilki alındı',
        'iban_gecersiz'     => 'IBAN geçersiz: boş bırakıldı',
        'unvan_kisaltildi'  => 'Ünvan 200 karakterden uzun: kısaltıldı',
        'adres_kisaltildi'  => 'Adres 500 karakterden uzun: kısaltıldı',
        'para_birimi_yok'   => 'Para birimi bizde tanımlı değil: TL alındı',
        'senaryo_yok'       => 'E-fatura mükellefi ama senaryo yok: elle seçilmeli',
        'birlesti'          => 'Aynı kimlikli birden çok Logo kartı tek cariye bağlandı',
        'musteri_tedarikci' => 'Müşteri ve tedarikçi hesabı tek cari kartta',
        'coklu_hareketli'   => 'Birden çok kopya kartta 2026 hareketi var: seçim son işleme göre',
        'secim_yedek'       => 'Kopyalarda hareket yok: seçim KONK / son değişikliğe göre',
        'mevcut_karta'      => 'Bizde aynı kimlikli kart vardı: ona bağlandı',
        'alan_birakildi'    => 'Alan kaydedilemedi: boş bırakıldı',
    ];
}

/** "1xx" alacak hesapları → m (müşteri), "3xx/4xx" borç → t (tedarikçi), diğer → d. */
function logo_cari_sinif(string $kod): string
{
    $on = (string)strtok(trim($kod), '.');
    if (preg_match('/^1\d\d$/', $on)) return 'm';
    if (preg_match('/^[34]\d\d$/', $on)) return 't';
    return 'd';
}

/** Logo döviz kodu → ISO (boş/0/160 = TL). */
function logo_doviz_iso(string $kod): ?string
{
    $kod = trim($kod);
    return match ($kod) { '', '0', '160' => 'TRY', '1' => 'USD', '20' => 'EUR', '17' => 'GBP', '51' => 'RUB', '25' => 'CNY', default => null };
}

/** Telefon: TR numarası → başında 0 olmadan 10 hane. @return array{0:?string,1:?array} [değer, not] */
function logo_cari_telefon(string $ham, bool $yabanci): array
{
    $ham = trim(preg_replace('/\s+/', ' ', $ham) ?? '');
    $d = preg_replace('/\D+/', '', $ham) ?? '';
    if ($d === '') return [null, null];
    $n = $d;
    if (strlen($n) >= 13 && str_starts_with($n, '00')) $n = substr($n, 2);
    if (strlen($n) === 12 && str_starts_with($n, '90')) $n = substr($n, 2);
    if (strlen($n) === 11 && $n[0] === '0') $n = substr($n, 1);
    if (strlen($n) === 10 && $n[0] !== '0' && !$yabanci) return [$n, null];
    if ($yabanci) return [mb_substr($ham, 0, 40), ['kod' => 'telefon_yabanci']];
    return [null, ['kod' => 'telefon_gecersiz', 'deger' => mb_substr($ham, 0, 40)]];
}

/** Metin alanı: boşlukları sadeleştir, kırp. */
function logo_metin(mixed $v): string
{
    return is_string($v) ? trim(preg_replace('/\s+/u', ' ', $v) ?? '') : '';
}

/**
 * Tek Logo kartını bizim kart alanlarına çevirir (yetki/DB yok; para birimi listesi dışarıdan).
 * @param list<string> $pbler cari_para_birimleri()
 * @return array{g:array, kontrol:list<array>, anahtar:?string, sinif:string, sahis_tc:bool, edon:array, kod:string, glkod:string, degisiklik:string, konk:bool}
 */
function logo_cari_temizle(array $v, array $pbler): array
{
    $s = static fn(string $k): string => logo_metin($v[$k] ?? '');
    $kontrol = [];
    $kod = $s('CODE');
    $yabanci = $s('ISFOREIGN') === '1' || ($s('COUNTRY_CODE') !== '' && strtoupper($s('COUNTRY_CODE')) !== 'TR');

    // Ünvan
    $unvan = $s('TITLE');
    if (mb_strlen($unvan) < 2) $unvan = trim($s('NAME') . ' ' . $s('SURNAME'));
    if (mb_strlen($unvan) < 2) $unvan = $kod;
    if (mb_strlen($unvan) > 200) { $unvan = mb_substr($unvan, 0, 200); $kontrol[] = ['kod' => 'unvan_kisaltildi']; }

    // Kimlik
    $vkn = null; $tckn = null; $anahtar = null;
    $tax = preg_replace('/\D+/', '', $s('TAX_ID')) ?? '';
    $tc = preg_replace('/\D+/', '', $s('TCKNO')) ?? '';
    if ($tax === CARI_YURTDISI_VKN) {
        $vkn = $tax;
    } elseif ($tax === '1111111111') {
        $kontrol[] = ['kod' => 'vkn_1111', 'deger' => $tax];
    } elseif (strlen($tax) === 10 && cari_vkn_gecerli($tax)) {
        $vkn = $tax;
    } elseif (strlen($tax) === 11 && cari_tckn_gecerli($tax) && ($tc === '' || $tc === $tax)) {
        $tc = $tax;
    } elseif ($s('TAX_ID') !== '') {
        $kontrol[] = ['kod' => 'vkn_gecersiz', 'deger' => mb_substr($s('TAX_ID'), 0, 20)];
    }
    if ($tc !== '') {
        if (strlen($tc) === 11 && cari_tckn_gecerli($tc)) $tckn = $tc;
        else $kontrol[] = ['kod' => 'tckn_gecersiz', 'deger' => mb_substr($s('TCKNO'), 0, 20)];
    }
    if ($vkn !== null && $vkn !== CARI_YURTDISI_VKN) $anahtar = 'V' . $vkn;
    elseif ($tckn !== null) $anahtar = 'T' . $tckn;
    if ($vkn === null && $tckn === null && !$yabanci) $kontrol[] = ['kod' => 'kimlik_yok'];

    // Telefon (1. yoksa 2.)
    [$tel, $telNot] = logo_cari_telefon($s('TELEPHONE1_CODE') . ' ' . $s('TELEPHONE1'), $yabanci);
    if ($tel === null && $telNot === null) [$tel, $telNot] = logo_cari_telefon($s('TELEPHONE2_CODE') . ' ' . $s('TELEPHONE2'), $yabanci);
    if ($telNot !== null) $kontrol[] = $telNot;

    // E-posta (ilk geçerli)
    // Logo'daki yer tutucular ("-", ".", "- -"): harf/rakam içermeyen parça BOŞ sayılır (kontrol notu YOK)
    $eposta = null; $gecerli = []; $parcalar = [];
    foreach (preg_split('/[;,\s]+/', $s('E_MAIL') . ' ' . $s('E_MAIL2')) ?: [] as $e) {
        $e = trim($e);
        if ($e === '' || !preg_match('/[\p{L}\p{N}]/u', $e)) continue;
        $parcalar[] = $e;
        if (mb_strlen($e) <= 150 && filter_var($e, FILTER_VALIDATE_EMAIL)) $gecerli[] = $e;
    }
    $hamEp = implode(' ', $parcalar);
    if ($gecerli) { $eposta = $gecerli[0]; if (count(array_unique($gecerli)) > 1) $kontrol[] = ['kod' => 'eposta_coklu']; }
    elseif ($hamEp !== '') $kontrol[] = ['kod' => 'eposta_gecersiz', 'deger' => mb_substr($hamEp, 0, 150)];

    // IBAN
    $iban = strtoupper(preg_replace('/\s+/', '', $s('BANK_IBAN1')) ?? '');
    if ($iban !== '' && !preg_match('/^TR\d{24}$/', $iban) && !preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{10,30}$/', $iban)) {
        $kontrol[] = ['kod' => 'iban_gecersiz', 'deger' => mb_substr($s('BANK_IBAN1'), 0, 40)];
        $iban = '';
    }

    // Adres
    $parca = [];
    foreach (['ADDRESS1', 'ADDRESS2', 'DISTRICT', 'TOWN'] as $a) {
        $x = $s($a);
        if ($x !== '' && !in_array(mb_strtolower($x), array_map('mb_strtolower', $parca), true)) $parca[] = $x;
    }
    $adres = implode(' ', $parca);
    if (mb_strlen($adres) > 500) { $adres = mb_substr($adres, 0, 500); $kontrol[] = ['kod' => 'adres_kisaltildi']; }

    // Para birimi
    $pb = logo_doviz_iso($s('CURRENCY')) ?? 'TRY';
    if (!in_array($pb, $pbler, true)) { $kontrol[] = ['kod' => 'para_birimi_yok', 'deger' => $pb]; $pb = 'TRY'; }

    // e-Dönüşüm (Logo'dan; yoksa bizde seçilir)
    $efatura = $s('ACCEPT_EINV') === '1';
    $senaryo = $efatura ? match ($s('PROFILE_ID')) { '1' => 'TEMELFATURA', '2' => 'TICARIFATURA', '4' => 'IHRACAT', default => null } : null;
    if ($efatura && $senaryo === null) $kontrol[] = ['kod' => 'senaryo_yok'];
    $edon = [
        'efatura' => $efatura ? 1 : 0, 'efatura_senaryo' => $senaryo,
        'efatura_pk' => $s('POST_LABEL') !== '' ? mb_substr($s('POST_LABEL'), 0, 160) : null,
        'efatura_gb' => $s('SENDER_LABEL') !== '' ? mb_substr($s('SENDER_LABEL'), 0, 160) : null,
        'eirsaliye' => $s('ACCEPT_DESP') === '1' ? 1 : 0,
        'eirsaliye_pk' => $s('POST_LABEL_CODE_DESP') !== '' ? mb_substr($s('POST_LABEL_CODE_DESP'), 0, 160) : null,
        'eirsaliye_gb' => $s('SENDER_LABEL_CODE_DESP') !== '' ? mb_substr($s('SENDER_LABEL_CODE_DESP'), 0, 160) : null,
        'earsiv_gonderim' => !$efatura ? match ($s('EARCHIVE_SEND_MODE')) { '1' => 'kagit', '2' => 'elektronik', default => null } : null,
    ];

    $g = [
        'kod' => '', 'unvan' => $unvan, 'tip' => 'diger', 'grup_id' => null,
        'vergi_dairesi' => $s('TAX_OFFICE') !== '' ? mb_substr($s('TAX_OFFICE'), 0, 100) : null,
        'vergi_no' => $vkn, 'tckn' => $tckn,
        'yetkili' => $s('CONTACT') !== '' ? mb_substr($s('CONTACT'), 0, 150) : null,
        'telefon' => $tel, 'eposta' => $eposta, 'adres' => $adres !== '' ? $adres : null,
        'il' => $s('CITY') !== '' ? mb_substr($s('CITY'), 0, 60) : null,
        'ulke' => $s('COUNTRY') !== '' ? mb_substr($s('COUNTRY'), 0, 60) : ($s('COUNTRY_CODE') !== '' ? mb_substr($s('COUNTRY_CODE'), 0, 60) : null),
        'iban' => $iban !== '' ? $iban : null, 'para_birimi' => $pb, 'vade_gun' => null, 'notlar' => null, 'aktif' => '1',
    ];
    $tarihSaat = static function (string $t, string $h, string $m, string $sn): string {
        $d = logo_tarih($t);
        return $d === null ? '' : $d . sprintf(' %02d:%02d:%02d', (int)$h, (int)$m, (int)$sn);
    };
    return [
        'g' => $g, 'kontrol' => $kontrol, 'anahtar' => $anahtar, 'sinif' => logo_cari_sinif($kod),
        'sahis_tc' => $s('PERSCOMPANY') === '1' && $tckn !== null && $vkn === null,
        'edon' => $edon, 'kod' => $kod, 'glkod' => $s('GL_CODE') !== '' ? $s('GL_CODE') : $kod,
        'degisiklik' => $tarihSaat($s('DATE_MODIFIED'), $s('HOUR_MODIFIED'), $s('MIN_MODIFIED'), $s('SEC_MODIFIED'))
            ?: $tarihSaat($s('DATE_CREATED'), $s('HOUR_CREATED'), $s('MIN_CREATED'), $s('SEC_CREATED')),
        'konk' => stripos($kod, 'KONK') !== false,
    ];
}

/**
 * Muhasebe fişlerinden her hesap kodunun SON TİCARİ İŞLEMİ: yalnız kaynak modül 2/3/4/5/6 (fatura, cari fişi, çek, banka).
 * @return array<string,array{tarih:string,fis:int,say:int}>
 */
function logo_cari_son_islemler(PDO $pdo, int $firma, int $donem): array
{
    $out = []; $sonId = 0;
    $st = $pdo->prepare("SELECT id, logo_ref, tarih, veri FROM logo_ham WHERE firma_no = ? AND donem_no = ? AND tur = 'gl_fis' AND alt_tur IN ('m2','m3','m4','m5','m6') AND id > ? ORDER BY id LIMIT 500");
    do {
        $st->execute([$firma, $donem, $sonId]);
        $satirlar = $st->fetchAll(PDO::FETCH_ASSOC);
        foreach ($satirlar as $r) {
            $sonId = (int)$r['id'];
            $v = json_decode((string)$r['veri'], true);
            if (!is_array($v)) continue;
            $tarih = (string)($r['tarih'] ?? '');
            $satir = $v['TRANSACTIONS'] ?? [];
            if (!is_array($satir) || !array_is_list($satir)) $satir = [$satir];
            $gorulen = [];
            foreach ($satir as $t) {
                $gl = is_array($t) ? logo_metin($t['GL_CODE'] ?? '') : '';
                if ($gl === '' || isset($gorulen[$gl])) continue;
                $gorulen[$gl] = true;
                $a = [$tarih, (int)$r['logo_ref']];
                $o = $out[$gl] ?? null;
                if ($o === null) $out[$gl] = ['tarih' => $tarih, 'fis' => (int)$r['logo_ref'], 'say' => 1];
                else {
                    $out[$gl]['say']++;
                    if ($a > [$o['tarih'], $o['fis']]) { $out[$gl]['tarih'] = $tarih; $out[$gl]['fis'] = (int)$r['logo_ref']; }
                }
            }
        }
    } while (count($satirlar) === 500);
    return $out;
}

/** Bizde aynı kimlikli (VKN/TCKN) kart. Pasif kartlar dahil. */
function logo_cari_kimlikle_bul(PDO $pdo, string $anahtar): ?int
{
    $kol = $anahtar[0] === 'V' ? 'vergi_no' : 'tckn';
    $st = $pdo->prepare("SELECT id FROM cari_kartlar WHERE $kol = ? ORDER BY id LIMIT 1");
    $st->execute([substr($anahtar, 1)]);
    $id = $st->fetchColumn();
    return $id === false ? null : (int)$id;
}

/**
 * Aktarım planı (DB'ye YAZMAZ): gruplar, temsilci seçimi, tip, bağlanacak mevcut kartlar, kontrol notları, sayılar.
 * @return array{gruplar:list<array>, pasif:list<array>, ozet:array, son_islem_var:bool, kart_var:bool}
 */
function logo_cari_plan(PDO $pdo, int $firma, int $donem): array
{
    $pbler = cari_para_birimleri($pdo);
    $esl = [];
    $st = $pdo->prepare("SELECT logo_ref, hedef_id, durum FROM logo_eslesme WHERE firma_no = ? AND tur = 'cari'");
    $st->execute([$firma]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $esl[(int)$r['logo_ref']] = ['hedef' => $r['hedef_id'] !== null ? (int)$r['hedef_id'] : null, 'durum' => (string)$r['durum']];

    $son = logo_cari_son_islemler($pdo, $firma, $donem);
    $gruplar = []; $pasif = []; $kartSay = 0;
    $st = $pdo->prepare("SELECT id, logo_ref, guid, kod, alt_tur, veri FROM logo_ham WHERE firma_no = ? AND donem_no = ? AND tur = 'cari' AND id > ? ORDER BY id LIMIT 500");
    $sonId = 0;
    do {
        $st->execute([$firma, $donem, $sonId]);
        $satirlar = $st->fetchAll(PDO::FETCH_ASSOC);
        foreach ($satirlar as $r) {
            $sonId = (int)$r['id'];
            $kartSay++;
            $ref = (int)$r['logo_ref'];
            if ($r['alt_tur'] === 'pasif') { $pasif[] = ['ref' => $ref, 'kod' => (string)$r['kod'], 'guid' => $r['guid'], 'esl' => $esl[$ref] ?? null]; continue; }
            $v = json_decode((string)$r['veri'], true);
            if (!is_array($v)) continue;
            $t = logo_cari_temizle($v, $pbler);
            $t['ref'] = $ref; $t['guid'] = $r['guid'];
            $t['son'] = $son[$t['glkod']] ?? null;
            $t['esl'] = $esl[$ref] ?? null;
            $gruplar[$t['anahtar'] ?? ('K' . $ref)][] = $t;
        }
    } while (count($satirlar) === 500);

    $plan = [];
    $oz = ['aktif' => 0, 'pasif' => count($pasif), 'kart' => 0, 'yeni' => 0, 'bagla' => 0, 'zaten' => 0, 'birlesen_grup' => 0, 'birlesen_kart' => 0,
        'kural' => ['tek' => 0, 'son_islem' => 0, 'konk' => 0, 'degisiklik' => 0, 'referans' => 0], 'tip' => [], 'not' => []];
    foreach ($gruplar as $anahtar => $uyeler) {
        $oz['aktif'] += count($uyeler);
        // Temsilci seçimi
        $kural = 'tek';
        $sec = $uyeler[0];
        if (count($uyeler) > 1) {
            $hareketli = array_values(array_filter($uyeler, static fn(array $u): bool => $u['son'] !== null));
            if ($hareketli) {
                usort($hareketli, static fn(array $a, array $b): int => [$b['son']['tarih'], $b['son']['fis'], $b['ref']] <=> [$a['son']['tarih'], $a['son']['fis'], $a['ref']]);
                $sec = $hareketli[0]; $kural = 'son_islem';
            } else {
                $aday = array_values(array_filter($uyeler, static fn(array $u): bool => $u['konk']));
                $kural = $aday ? 'konk' : 'degisiklik';
                if (!$aday) $aday = $uyeler;
                usort($aday, static fn(array $a, array $b): int => [$b['degisiklik'], $b['ref']] <=> [$a['degisiklik'], $a['ref']]);
                if ($kural === 'degisiklik' && $aday[0]['degisiklik'] === '') $kural = 'referans';
                $sec = $aday[0];
            }
        }
        $oz['kural'][$kural]++;
        // Tip
        $siniflar = array_unique(array_map(static fn(array $u): string => $u['sinif'], $uyeler));
        $m = in_array('m', $siniflar, true); $t = in_array('t', $siniflar, true);
        $tip = $m && $t ? 'ikisi' : ($m ? 'musteri' : ($t ? ($sec['sahis_tc'] ? 'mustahsil' : 'tedarikci') : 'diger'));
        // Grup notları
        $grupNot = [];
        if (count($uyeler) > 1) { $grupNot[] = ['kod' => 'birlesti', 'deger' => (string)count($uyeler)]; $oz['birlesen_grup']++; $oz['birlesen_kart'] += count($uyeler); }
        if ($m && $t) $grupNot[] = ['kod' => 'musteri_tedarikci'];
        if (count(array_filter($uyeler, static fn(array $u): bool => $u['son'] !== null)) > 1) $grupNot[] = ['kod' => 'coklu_hareketli'];
        if (in_array($kural, ['konk', 'degisiklik', 'referans'], true)) $grupNot[] = ['kod' => 'secim_yedek'];
        // Hedef
        $hedef = null; $durum = 'yeni';
        foreach ($uyeler as $u) if (($u['esl']['hedef'] ?? null) !== null) { $hedef = (int)$u['esl']['hedef']; $durum = 'zaten'; break; }
        if ($hedef === null && $anahtar[0] !== 'K' && ($bul = logo_cari_kimlikle_bul($pdo, (string)$anahtar)) !== null) { $hedef = $bul; $durum = 'bagla'; }
        $eksikUye = count(array_filter($uyeler, static fn(array $u): bool => ($u['esl']['hedef'] ?? null) === null));
        $oz[$durum]++; $oz['kart']++;
        $oz['tip'][$tip] = ($oz['tip'][$tip] ?? 0) + 1;
        foreach ($uyeler as $u) foreach ($u['kontrol'] as $n) $oz['not'][$n['kod']] = ($oz['not'][$n['kod']] ?? 0) + 1;
        foreach ($grupNot as $n) $oz['not'][$n['kod']] = ($oz['not'][$n['kod']] ?? 0) + 1;
        $plan[] = ['anahtar' => (string)$anahtar, 'uyeler' => $uyeler, 'temsilci' => $sec, 'kural' => $kural, 'tip' => $tip,
            'grup_not' => $grupNot, 'durum' => $durum, 'hedef' => $hedef, 'bekleyen' => $durum === 'zaten' ? $eksikUye : count($uyeler)];
    }
    usort($plan, static fn(array $a, array $b): int => strcmp($a['temsilci']['kod'], $b['temsilci']['kod']));
    $oz['bekleyen_grup'] = count(array_filter($plan, static fn(array $p): bool => $p['bekleyen'] > 0));
    $oz['bekleyen_pasif'] = count(array_filter($pasif, static fn(array $p): bool => $p['esl'] === null));
    return ['gruplar' => $plan, 'pasif' => $pasif, 'ozet' => $oz, 'son_islem_var' => $son !== [], 'kart_var' => $kartSay > 0];
}

/** Eşleme defterine yaz (varsa günceller). */
function logo_eslesme_yaz(PDO $pdo, int $firma, string $tur, array $r, int $uid): void
{
    $kontrol = $r['kontrol'] ?? [];
    $simdi = date('Y-m-d H:i:s');
    $st = $pdo->prepare('SELECT id FROM logo_eslesme WHERE firma_no = ? AND tur = ? AND logo_ref = ?');
    $st->execute([$firma, $tur, $r['ref']]);
    $id = $st->fetchColumn();
    $vals = [mb_substr((string)$r['kod'], 0, 80), $r['guid'] ?? null, (string)($r['hedef_tablo'] ?? ''), $r['hedef_id'] ?? null, (string)$r['durum'], (int)($r['birincil'] ?? 0),
        isset($r['neden']) ? mb_substr((string)$r['neden'], 0, 255) : null, $kontrol ? json_encode($kontrol, JSON_UNESCAPED_UNICODE) : null, count($kontrol)];
    if ($id === false) {
        $pdo->prepare('INSERT INTO logo_eslesme (logo_kod, logo_guid, hedef_tablo, hedef_id, durum, birincil, neden, kontrol, kontrol_say, firma_no, tur, logo_ref, created_at, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([...$vals, $firma, $tur, $r['ref'], $simdi, $uid ?: null]);
    } else {
        $pdo->prepare('UPDATE logo_eslesme SET logo_kod = ?, logo_guid = ?, hedef_tablo = ?, hedef_id = ?, durum = ?, birincil = ?, neden = ?, kontrol = ?, kontrol_say = ?, updated_at = ? WHERE id = ?')
            ->execute([...$vals, $simdi, (int)$id]);
    }
}

/** Carinin e-Dönüşüm satırı: yoksa ekler; varsa yalnız kaynak='logo' iken günceller (elle girilen korunur). */
function logo_cari_edonusum_yaz(PDO $pdo, int $cariId, array $e, int $uid): void
{
    $st = $pdo->prepare('SELECT kaynak FROM cari_edonusum WHERE cari_id = ?');
    $st->execute([$cariId]);
    $kaynak = $st->fetchColumn();
    $kol = ['efatura', 'efatura_senaryo', 'efatura_pk', 'efatura_gb', 'eirsaliye', 'eirsaliye_pk', 'eirsaliye_gb', 'earsiv_gonderim'];
    $vals = array_map(static fn(string $k) => $e[$k] ?? null, $kol);
    if ($kaynak === false) {
        $pdo->prepare('INSERT INTO cari_edonusum (cari_id, ' . implode(', ', $kol) . ", kaynak, updated_at, updated_by) VALUES (?, " . implode(', ', array_fill(0, count($kol), '?')) . ", 'logo', ?, ?)")
            ->execute([$cariId, ...$vals, date('Y-m-d H:i:s'), $uid ?: null]);
    } elseif ($kaynak === 'logo') {
        $pdo->prepare('UPDATE cari_edonusum SET ' . implode(', ', array_map(static fn(string $k): string => "$k = ?", $kol)) . ', updated_at = ?, updated_by = ? WHERE cari_id = ?')
            ->execute([...$vals, date('Y-m-d H:i:s'), $uid ?: null, $cariId]);
    }
}

/**
 * Yeni kart: cari_kart_kaydet; doğrulamaya takılan alan (kimlik çakışması, biçim) boşaltılıp yeniden denenir (en çok 4 kez).
 * @return array{ok:bool, id:?int, hata:?string, kontrol:list<array>}
 */
function logo_cari_kart_ac(PDO $pdo, array $g, int $uid): array
{
    $kontrol = [];
    for ($i = 0; $i < 4; $i++) {
        $s = cari_kart_kaydet($pdo, $g, $uid);
        if ($s['ok']) return ['ok' => true, 'id' => (int)$s['id'], 'hata' => null, 'kontrol' => $kontrol];
        $alanlar = $s['alanlar'] ?? [];
        if (!$alanlar || isset($alanlar['unvan'])) return ['ok' => false, 'id' => null, 'hata' => (string)$s['hata'], 'kontrol' => $kontrol];
        foreach ($alanlar as $a => $msg) {
            if ($a === 'kod') { $g['kod'] = ''; continue; }
            if ($a === 'para_birimi') { $g['para_birimi'] = 'TRY'; continue; }
            if ($a === 'tip') { $g['tip'] = 'diger'; continue; }
            $kontrol[] = ['kod' => 'alan_birakildi', 'alan' => (string)$a, 'deger' => (string)$msg];
            $g[$a] = null;
        }
    }
    return ['ok' => false, 'id' => null, 'hata' => 'Kart kaydedilemedi.', 'kontrol' => $kontrol];
}

/** Bizdeki mevcut karta bağlanırken yalnız BOŞ alanları Logo'dan doldurur (cari_kart_kaydet ile; tüm alanlar birleştirilir). */
function logo_cari_bos_doldur(PDO $pdo, int $id, array $g, int $uid): array
{
    $eski = cari_kart_oku($pdo, $id);
    if ($eski === null) return [];
    $alan = array_merge(CARI_KART_ALANLAR, ['tckn', 'dogum_tarihi']);
    $yeni = [];
    foreach ($alan as $k) $yeni[$k] = $eski[$k] ?? null;
    $degisti = false;
    foreach (['vergi_dairesi', 'yetkili', 'telefon', 'eposta', 'adres', 'il', 'ulke', 'iban', 'vergi_no', 'tckn'] as $k) {
        if (($yeni[$k] === null || $yeni[$k] === '') && ($g[$k] ?? null) !== null && $g[$k] !== '') { $yeni[$k] = $g[$k]; $degisti = true; }
    }
    if (!$degisti) return [];
    $s = cari_kart_kaydet($pdo, $yeni, $uid, $id);
    return $s['ok'] ? [] : [['kod' => 'alan_birakildi', 'alan' => 'mevcut_kart', 'deger' => (string)$s['hata']]];
}

/**
 * Aktar: planı uygular (en çok $enCok grup; kalan için yeniden çağrılır). Her grup kendi transaction'ında.
 * @return array{ok:bool, yeni:int, bagla:int, zaten:int, hata:int, pasif:int, kalan:int, mesaj:string, hatalar:list<string>}
 */
function logo_cari_aktar(PDO $pdo, int $firma, int $donem, int $uid, int $enCok = LOGO_CARI_PARTI_GRUP): array
{
    $plan = logo_cari_plan($pdo, $firma, $donem);
    $sonuc = ['ok' => true, 'yeni' => 0, 'bagla' => 0, 'zaten' => 0, 'hata' => 0, 'pasif' => 0, 'kalan' => 0, 'mesaj' => '', 'hatalar' => []];
    if (!$plan['kart_var']) return ['ok' => false, 'mesaj' => 'Hazırlık alanında Logo cari kartı yok: önce cari dosyasını yükleyin.'] + $sonuc;

    // Pasif kartlar: defterde "atlandi"
    foreach ($plan['pasif'] as $p) {
        if ($p['esl'] !== null) continue;
        logo_eslesme_yaz($pdo, $firma, 'cari', ['ref' => $p['ref'], 'kod' => $p['kod'], 'guid' => $p['guid'], 'durum' => 'atlandi', 'neden' => 'pasif'], $uid);
        $sonuc['pasif']++;
    }

    $islenen = 0;
    foreach ($plan['gruplar'] as $gr) {
        if ($gr['bekleyen'] === 0) continue;
        if ($islenen >= $enCok) { $sonuc['kalan']++; continue; }
        $islenen++;
        try {
            $r = cari_tx($pdo, function () use ($pdo, $gr, $firma, $uid): array {
                $tem = $gr['temsilci'];
                $ekKontrol = [];
                if ($gr['durum'] === 'zaten') {
                    $cariId = (int)$gr['hedef']; $birincilDurum = null;
                } elseif ($gr['durum'] === 'bagla') {
                    $cariId = (int)$gr['hedef']; $birincilDurum = 'baglandi';
                    $ekKontrol[] = ['kod' => 'mevcut_karta'];
                    $ekKontrol = array_merge($ekKontrol, logo_cari_bos_doldur($pdo, $cariId, $tem['g'], $uid));
                } else {
                    $a = logo_cari_kart_ac($pdo, ['tip' => $gr['tip']] + $tem['g'], $uid);
                    if (!$a['ok']) return ['ok' => false, 'hata' => $a['hata']];
                    $cariId = (int)$a['id']; $birincilDurum = 'aktarildi';
                    $ekKontrol = $a['kontrol'];
                }
                foreach ($gr['uyeler'] as $u) {
                    if (($u['esl']['hedef'] ?? null) !== null) continue;
                    $birincil = $birincilDurum !== null && $u['ref'] === $tem['ref'];
                    $kontrol = $u['kontrol'];
                    if ($birincil) $kontrol = array_merge($kontrol, $gr['grup_not'], $ekKontrol);
                    logo_eslesme_yaz($pdo, $firma, 'cari', ['ref' => $u['ref'], 'kod' => $u['kod'], 'guid' => $u['guid'], 'hedef_tablo' => 'cari_kartlar', 'hedef_id' => $cariId,
                        'durum' => $birincil ? $birincilDurum : 'birlesti', 'birincil' => $birincil ? 1 : 0, 'neden' => $birincil ? 'kural:' . $gr['kural'] : null, 'kontrol' => $kontrol], $uid);
                }
                if ($birincilDurum !== null) logo_cari_edonusum_yaz($pdo, $cariId, $tem['edon'], $uid);
                return ['ok' => true];
            });
        } catch (Throwable $e) {
            error_log('[logo_cari_aktar] ' . $e->getMessage());
            $r = ['ok' => false, 'hata' => 'Beklenmeyen hata (ayrıntı sunucu günlüğünde).'];
        }
        if ($r['ok']) { $sonuc[$gr['durum']]++; continue; }
        $sonuc['hata']++;
        if (count($sonuc['hatalar']) < 20) $sonuc['hatalar'][] = $gr['temsilci']['kod'] . ': ' . $r['hata'];
        foreach ($gr['uyeler'] as $u) {
            if (($u['esl']['hedef'] ?? null) !== null) continue;
            logo_eslesme_yaz($pdo, $firma, 'cari', ['ref' => $u['ref'], 'kod' => $u['kod'], 'guid' => $u['guid'], 'durum' => 'hata', 'neden' => mb_substr((string)$r['hata'], 0, 255), 'kontrol' => $u['kontrol']], $uid);
        }
    }
    if (function_exists('audit_log_event')) {
        audit_log_event('import', 'logo_cari', null, null, ['firma' => $firma, 'donem' => $donem, 'yeni' => $sonuc['yeni'], 'bagla' => $sonuc['bagla'], 'zaten' => $sonuc['zaten'], 'hata' => $sonuc['hata'], 'pasif' => $sonuc['pasif'], 'kalan' => $sonuc['kalan']]);
    }
    $sonuc['ok'] = $sonuc['hata'] === 0;
    $sonuc['mesaj'] = 'Yeni kart: ' . $sonuc['yeni'] . ' · mevcut karta bağlanan: ' . $sonuc['bagla'] . ' · tamamlanan: ' . $sonuc['zaten']
        . ' · pasif (atlandı): ' . $sonuc['pasif'] . ($sonuc['hata'] ? ' · HATA: ' . $sonuc['hata'] : '') . ($sonuc['kalan'] ? ' · kalan grup: ' . $sonuc['kalan'] . ' (Devam et)' : '');
    return $sonuc;
}

/**
 * Kontrol listesi: notu olan eşleme satırları (+ bağlı cari kodu/ünvanı). $notKod verilirse yalnız o not.
 * @return array{satirlar:list<array>, toplam:int}
 */
function logo_cari_kontrol_listesi(PDO $pdo, int $firma, string $notKod = '', int $limit = 300, int $offset = 0): array
{
    $w = "e.firma_no = ? AND e.tur = 'cari' AND (e.kontrol_say > 0 OR e.durum = 'hata')";
    $p = [$firma];
    if ($notKod !== '' && preg_match('/^[a-z_0-9]{2,30}$/', $notKod)) {
        if ($notKod === 'hata') $w .= " AND e.durum = 'hata'";
        else { $w .= ' AND e.kontrol LIKE ?'; $p[] = '%"kod":"' . $notKod . '"%'; }
    }
    $st = $pdo->prepare("SELECT COUNT(*) FROM logo_eslesme e WHERE $w");
    $st->execute($p);
    $toplam = (int)$st->fetchColumn();
    $st = $pdo->prepare("SELECT e.*, k.kod AS cari_kod, k.unvan AS cari_unvan FROM logo_eslesme e LEFT JOIN cari_kartlar k ON k.id = e.hedef_id AND e.hedef_tablo = 'cari_kartlar' WHERE $w ORDER BY e.logo_kod LIMIT " . max(1, min(1000, $limit)) . ' OFFSET ' . max(0, $offset));
    $st->execute($p);
    $satirlar = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($satirlar as &$s) $s['notlar'] = json_decode((string)($s['kontrol'] ?? ''), true) ?: [];
    unset($s);
    return ['satirlar' => $satirlar, 'toplam' => $toplam];
}

/** Eşleme defteri özeti (tür=cari): durum → sayı. */
function logo_cari_defter_ozet(PDO $pdo, int $firma): array
{
    $st = $pdo->prepare("SELECT durum, COUNT(*) AS n FROM logo_eslesme WHERE firma_no = ? AND tur = 'cari' GROUP BY durum");
    $st->execute([$firma]);
    $o = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $o[(string)$r['durum']] = (int)$r['n'];
    $st = $pdo->prepare("SELECT COUNT(DISTINCT hedef_id) FROM logo_eslesme WHERE firma_no = ? AND tur = 'cari' AND hedef_tablo = 'cari_kartlar' AND hedef_id IS NOT NULL");
    $st->execute([$firma]);
    $o['_cari'] = (int)$st->fetchColumn();
    return $o;
}
