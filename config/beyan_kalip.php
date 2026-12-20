<?php
declare(strict_types=1);

/**
 * Beyan kalıbı (v686): WhatsApp beyan metninden ETİKETLİ alanları yapay zekâdan BAĞIMSIZ çıkarır.
 *
 * Kalıp sabit bir örnek değildir: etiketler Yeni Beyan şemasındaki alan adlarından (ör. "Parti No",
 * "Alıcı", "Çıkış Depo", "Şoför Adı") ve yaygın eş anlamlılardan (PARTİ, İLGİLİ, ÇIKIŞ, BÜRÜT, DORSE…)
 * kurulur. Bir satır "ETİKET: değer", "ETİKET değer" ya da (parti için) "değer PARTİ" biçimindeyse alan
 * doğrudan doldurulur. Tek "<N> PALET <ÜRÜN>" bloğu da okunur (ürün, palet, kasa, brüt, net).
 *
 * Saf: DB / oturum / ağ yok. Çıktı BÜYÜK HARF (tr_buyuk). Sonuç yapay zekâya ipucu olarak verilir ve
 * cw_bridge_validate_and_match_ai'de birleştirilir (sayı/plaka/telefon/parti = metin kazanır).
 */

require_once __DIR__ . '/buyuk_harf.php';
require_once __DIR__ . '/beyan_kalem.php';

/** Kalıbın doldurabildiği alanlar ve türü (sayi | plaka | telefon | kod | metin). */
function beyan_kalip_alan_turleri(): array
{
    return [
        'party_no'        => 'kod',
        'buyer_name'      => 'metin',
        'contact_person'  => 'metin',
        'exit_depot'      => 'metin',
        'driver_name'     => 'metin',
        'driver_phone'    => 'telefon',
        'tractor_plate'   => 'plaka',
        'vehicle_plate'   => 'plaka',
        'brand'           => 'metin',
        'product_name'    => 'metin',
        'product_variety' => 'metin',
        'crate_type'      => 'metin',
        'pallet_count'    => 'sayi',
        'crate_count'     => 'sayi',
        'gross_kg'        => 'sayi',
        'net_kg'          => 'sayi',
    ];
}

/** Alan başına eş anlamlı etiketler (katlanmış: küçük harf, Türkçe harfsiz). Şema etiketleri buna EKLENİR. */
function beyan_kalip_es_anlamlilar(): array
{
    return [
        'party_no'        => ['parti no', 'parti numarasi', 'parti', 'party no', 'party', 'lot no', 'lot'],
        'buyer_name'      => ['alici firma', 'alici', 'musteri', 'buyer', 'consignee'],
        'contact_person'  => ['ilgili kisi', 'ilgili', 'yetkili'],
        'exit_depot'      => ['cikis depo', 'cikis deposu', 'cikis yeri', 'cikis', 'yukleme yeri', 'depo'],
        'driver_name'     => ['sofor adi', 'sofor ismi', 'sofor', 'surucu', 'driver'],
        'driver_phone'    => ['sofor telefonu', 'sofor tel', 'surucu tel', 'telefon', 'tel no', 'tel', 'gsm', 'cep'],
        'tractor_plate'   => ['cekici plaka', 'cekici plakasi', 'cekici', 'arac plaka', 'arac plakasi', 'plaka', 'plakalar', 'kamyon'],
        'vehicle_plate'   => ['dorse plaka', 'dorse plakasi', 'dorse', 'romork'],
        'brand'           => ['ambalaj marka', 'marka'],
        'product_name'    => ['urun adi', 'urun', 'mahsul'],
        'product_variety' => ['urun cesidi', 'cesit', 'cesidi'],
        'crate_type'      => ['kasa cinsi', 'kasa tipi'],
        'pallet_count'    => ['palet adedi', 'palet sayisi', 'palet'],
        'crate_count'     => ['kasa adedi', 'kasa sayisi', 'kasa'],
        'gross_kg'        => ['brut kg', 'brut', 'burut', 'burt', 'brt'],
        'net_kg'          => ['net kg', 'net'],
    ];
}

/**
 * Etiket haritası: katlanmış etiket → alan adı (uzun etiket önce).
 * @param list<array<string,mixed>> $alanlar cw_bridge_beyan_schema()['fields'] (isteğe bağlı)
 * @return array<string,string>
 */
function beyan_kalip_etiketler(array $alanlar = []): array
{
    $turler = beyan_kalip_alan_turleri();
    $harita = [];
    foreach (beyan_kalip_es_anlamlilar() as $alan => $liste) {
        foreach ($liste as $e) $harita[$e] = $alan;
    }
    // Şemadan gelen etiketler: "Ambalaj Marka", "İlgili Kişi"… (sistem kendi kalıbını alanlardan çıkarır)
    foreach ($alanlar as $a) {
        if (!is_array($a)) continue;
        $ad = (string)($a['name'] ?? '');
        if (!isset($turler[$ad])) continue;
        $et = trim((string)preg_replace('/[^a-z0-9 ]+/', ' ', beyan_kalem_fold((string)($a['label'] ?? ''))));
        $et = (string)preg_replace('/\s+/', ' ', $et);
        if ($et !== '' && !isset($harita[$et])) $harita[$et] = $ad;
    }
    uksort($harita, static fn(string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a) ?: strcmp($a, $b));
    return $harita;
}

/** Türk plakası mı (boşluksuz, BÜYÜK HARF: 2 rakam + 1-3 harf + 2-5 rakam)? */
function beyan_kalip_plaka_gecerli(string $p): bool
{
    return (bool)preg_match('/^(0[1-9]|[1-7]\d|8[01])[A-Z]{1,3}\d{2,5}$/', $p);
}

/** Satırdaki Türk plakalarını sırasıyla döndürür ("55 ASY 69", "55ASY69", "55-ASY-69"). */
function beyan_kalip_plakalar(string $satir): array
{
    $s = tr_buyuk_ascii(strtr($satir, ['Ç' => 'C', 'Ğ' => 'G', 'İ' => 'I', 'Ö' => 'O', 'Ş' => 'S', 'Ü' => 'U', 'ç' => 'c', 'ğ' => 'g', 'ı' => 'i', 'ö' => 'o', 'ş' => 's', 'ü' => 'u']));
    $out = [];
    if (preg_match_all('/(?<![A-Z0-9])(\d{2})[\s\-.]*([A-Z]{1,3})[\s\-.]*(\d{2,5})(?![A-Z0-9])/', $s, $mm, PREG_SET_ORDER)) {
        foreach ($mm as $m) {
            $p = $m[1] . $m[2] . $m[3];
            if (beyan_kalip_plaka_gecerli($p) && !in_array($p, $out, true)) $out[] = $p;
        }
    }
    return $out;
}

/** Satırdaki ilk Türkiye cep telefonu → "0 5XX XXX XX XX" biçimi; yoksa ''. */
function beyan_kalip_telefon(string $satir): string
{
    if (!preg_match('/(?<!\d)(?:\+?\s*90[\s.\-]*)?(?:\(?0\)?[\s.\-]*)?\(?(5\d{2})\)?[\s.\-]*(\d{3})[\s.\-]*(\d{2})[\s.\-]*(\d{2})(?!\d)/', $satir, $m)) return '';
    return '0 ' . $m[1] . ' ' . $m[2] . ' ' . $m[3] . ' ' . $m[4];
}

/** Telefonu yalnız rakamlarına indirger (karşılaştırma için; 90/0 öneki atılır). */
function beyan_kalip_telefon_rakam(string $t): string
{
    $r = (string)preg_replace('/\D+/', '', $t);
    if (str_starts_with($r, '90') && strlen($r) === 12) $r = substr($r, 2);
    return ltrim($r, '0');
}

/** Metin değerini temizler: baş/son noktalama, telefon ve fazla boşluk atılır; BÜYÜK HARF. */
function beyan_kalip_metin_temizle(string $v, bool $telefonAt = false): string
{
    if ($telefonAt) {
        $v = (string)preg_replace('/(?:\+?\s*90[\s.\-]*)?(?:\(?0\)?[\s.\-]*)?\(?5\d{2}\)?[\s.\-]*\d{3}[\s.\-]*\d{2}[\s.\-]*\d{2}/', ' ', $v);
    }
    $v = trim((string)preg_replace('/\s+/u', ' ', $v));
    $v = trim($v, " \t:;,.-=*_/\\|");
    return tr_buyuk(mb_substr($v, 0, 150, 'UTF-8'));
}

/**
 * Metinden etiketli beyan alanlarını çıkarır.
 *
 * @param list<array<string,mixed>> $alanlar        şema alanları (etiketleri kalıba eklenir)
 * @param list<array{id?:string,ad?:string}> $katalogUrunler  HKS ürün kataloğu (ürün/çeşit ayrımı için)
 * @return array{fields:array<string,string|int|float>, kaynak:array<string,string>, blok_sayisi:int}
 *   fields: yalnız bulunan alanlar; kaynak: alan → 'etiket' | 'blok' | 'desen'
 */
function beyan_kalip_coz(string $metin, array $alanlar = [], array $katalogUrunler = []): array
{
    $turler = beyan_kalip_alan_turleri();
    $etiketler = beyan_kalip_etiketler($alanlar);
    $fields = [];
    $kaynak = [];
    $koy = static function (string $alan, $deger, string $kay) use (&$fields, &$kaynak): void {
        if ($deger === '' || $deger === null || isset($fields[$alan])) return;
        $fields[$alan] = $deger;
        $kaynak[$alan] = $kay;
    };

    // 1) "<N> PALET <ÜRÜN>" blokları. Tam olarak 1 blok → ürün + miktarlar oradan.
    //    ≥2 blok çok kalemli beyandır: kalemler cw_bridge_kalemleri_coz'da işlenir, burada miktar ALINMAZ.
    $bloklar = [];
    try {
        $bloklar = beyan_kalem_metin_bloklari($metin, $katalogUrunler);
    } catch (Throwable $e) {
        $bloklar = [];
    }
    if (count($bloklar) === 1) {
        $b = $bloklar[0];
        foreach (['product_name', 'product_variety', 'crate_type'] as $k) {
            if (trim((string)($b[$k] ?? '')) !== '') $koy($k, tr_buyuk(trim((string)$b[$k])), 'blok');
        }
        foreach (['pallet_count', 'crate_count', 'gross_kg', 'net_kg'] as $k) {
            if (($b[$k] ?? null) !== null && (float)$b[$k] > 0) $koy($k, $b[$k], 'blok');
        }
    }
    $cokKalem = count($bloklar) >= 2;

    // 2) Satır satır etiketler
    $desen = implode('|', array_map(static fn(string $e): string => str_replace(' ', '\s+', preg_quote($e, '/')), array_keys($etiketler)));
    $satirlar = preg_split('/\R/u', $metin) ?: [];
    $plakaSatiri = [];
    for ($si = 0; $si < count($satirlar) && $si < 400; $si++) {
        $s = trim((string)preg_replace('/^[^\p{L}\p{N}]+/u', '', trim((string)$satirlar[$si])));
        if ($s === '') continue;
        $f = beyan_kalem_fold($s);
        if (mb_strlen($f, 'UTF-8') !== mb_strlen($s, 'UTF-8')) continue;   // katlama uzunluğu bozduysa (beklenmez) atla
        $numune = (bool)preg_match('/\bnumune\b/', $f);

        // "09/07 PARTİ" (değer etiketten ÖNCE): yalnız parti için
        if (preg_match('/^([0-9][0-9a-z\/.\-]{0,30})\s+(?:parti|party|lot)\b\s*$/', $f, $m)) {
            $koy('party_no', tr_buyuk(mb_substr($s, 0, mb_strlen($m[1], 'UTF-8'), 'UTF-8')), 'etiket');   // özgün yazımdan (katlama Türkçe harfi siler)
            continue;
        }
        if (!preg_match('/^(' . $desen . ')(?![a-z0-9])\s*(?:no\b|numarasi\b)?\s*[:=\-]?\s*(.*)$/u', $f, $m)) {
            // Etiketsiz satırda iki plaka ("55ASY69 / 55ASD12"): çekici + dorse adayı
            $p = beyan_kalip_plakalar($s);
            if ($p) $plakaSatiri[] = $p;
            continue;
        }
        $etiket = (string)preg_replace('/\s+/', ' ', $m[1]);
        $alan = $etiketler[$etiket] ?? '';
        if ($alan === '') continue;
        $baslangic = mb_strlen($f, 'UTF-8') - mb_strlen($m[2], 'UTF-8');
        $deger = trim(mb_substr($s, $baslangic, null, 'UTF-8'));
        if ($deger === '') continue;
        // Aynı satırda başka bir etiket ":" ile geliyorsa değer orada biter ("ŞOFÖR: X TEL: 05..")
        $fd = beyan_kalem_fold($deger);
        if (preg_match('/\s(' . $desen . ')\s*[:=]/u', $fd, $k2, PREG_OFFSET_CAPTURE)) {
            $kes = mb_strlen(substr($fd, 0, $k2[0][1]), 'UTF-8');
            $kalan = trim(mb_substr($deger, $kes, null, 'UTF-8'));
            $deger = trim(mb_substr($deger, 0, $kes, 'UTF-8'));
            // Kalan kısım bir sonraki satırmış gibi işlenir
            $satirlar[] = $kalan;
        }

        $tur = $turler[$alan];
        if ($numune && in_array($alan, ['crate_count', 'gross_kg', 'net_kg', 'crate_type'], true)) continue;
        if ($tur === 'sayi') {
            if ($cokKalem || isset($fields[$alan])) continue;
            if (!preg_match('/^\D{0,12}?(\d[\d.,]*)/u', $deger, $n)) continue;
            $v = beyan_kalem_sayi_oku($n[1]);
            if ($v !== null && $v > 0) $koy($alan, beyan_kalem_sayi_cikti($v), 'etiket');
            continue;
        }
        if ($tur === 'plaka') {
            $p = beyan_kalip_plakalar($deger);
            if (!$p) continue;
            if ($alan === 'tractor_plate' && count($p) >= 2 && !preg_match('/^cekici/', $etiket)) {
                $koy('tractor_plate', $p[0], 'etiket');
                $koy('vehicle_plate', $p[1], 'etiket');
            } else {
                $koy($alan, $p[0], 'etiket');
            }
            continue;
        }
        if ($tur === 'telefon') {
            $koy($alan, beyan_kalip_telefon($deger), 'etiket');
            continue;
        }
        if ($tur === 'kod') {
            if (preg_match('/^([0-9A-Za-zÇĞİÖŞÜçğıöşü][0-9A-Za-zÇĞİÖŞÜçğıöşü\/.\-]{0,40})/u', $deger, $k)) {
                $koy($alan, tr_buyuk(rtrim($k[1], '.-/')), 'etiket');
            }
            continue;
        }
        // metin
        if ($cokKalem && in_array($alan, ['product_name', 'product_variety', 'crate_type'], true)) continue;
        if ($alan === 'driver_name') {
            $tel = beyan_kalip_telefon($deger);
            if ($tel !== '') $koy('driver_phone', $tel, 'etiket');
            $deger = beyan_kalip_metin_temizle($deger, true);
        } else {
            $deger = beyan_kalip_metin_temizle($deger);
        }
        if ($deger !== '' && preg_match('/\p{L}/u', $deger)) $koy($alan, $deger, 'etiket');
    }

    // 3) Desenler: etiketsiz plaka satırı (tek satırda iki plaka = çekici + dorse) ve tek cep telefonu
    if (!isset($fields['tractor_plate']) && !isset($fields['vehicle_plate'])) {
        foreach ($plakaSatiri as $p) {
            if (count($p) === 2) {
                $koy('tractor_plate', $p[0], 'desen');
                $koy('vehicle_plate', $p[1], 'desen');
                break;
            }
        }
    }
    if (!isset($fields['driver_phone'])) {
        $teller = [];
        foreach ($satirlar as $s) {
            $t = beyan_kalip_telefon((string)$s);
            if ($t !== '' && !in_array($t, $teller, true)) $teller[] = $t;
        }
        if (count($teller) === 1) $koy('driver_phone', $teller[0], 'desen');
    }

    return ['fields' => $fields, 'kaynak' => $kaynak, 'blok_sayisi' => count($bloklar)];
}
