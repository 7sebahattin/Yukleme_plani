<?php
// =========================================================
// config/siparis_cari.php — "Sipariş Cari Dökümü" verisi (v397; include-only, salt okunur)
//
// siparis_cari.php (yazdırılabilir sayfa) çağırır; çıktı/yazma yok (audit sayfada). _siparis_ortak.php YÜKLÜ varsayılır
// (sipui_kalem_coz / sipui_tarih). Kalem süzgeci TEK yer sipui_kalem_coz() — kopyalama.
// Para: satır tutarı kuruşa (tam sayı) yuvarlanır; toplam = yuvarlanmış satırların toplamı; para birimleri ASLA toplanmaz.
// Yüklendi kuralı TEK yer: siparis_cari_yuklendi_mi(). Tahsilat = siparis_odemeler (ödeme tarihi ile; v399).
// v627: devir (açılış bakiyesi) siparis_cari_devir(); kesilen fatura gerçek invoice kg/toplamı ile (siparis_cari_fatura_fiyatlari net_gram/toplam_kurus).
// =========================================================
declare(strict_types=1);
// Doğrudan istek → 404. TAM YOL karşılaştırılır (basename değil — bkz. config/siparis_yazdir.php, v385).
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }
require_once __DIR__ . '/siparis_yazdir.php';   // alıcı ülke = siparis_yazdir_ulke() (TEK kaynak)
require_once __DIR__ . '/siparis_beyan.php';    // parti no = siparis_beyan_parti_haritasi() (v449)
require_once __DIR__ . '/siparis_invoice.php';  // fatura fiyatı = siparis_inv_ondalik_coz() + hks_kv girdisi (v448; yalnız fonksiyon tanımlar, dompdf YÜKLEMEZ)

if (!defined('SIPARIS_CARI_LIMIT')) define('SIPARIS_CARI_LIMIT', 1000);
if (!defined('SIPARIS_CARI_DEVIR_LIMIT')) define('SIPARIS_CARI_DEVIR_LIMIT', 20000);   // v627: devir okuması (yalnız toplam; tablo çizilmez)
if (!defined('SIPARIS_CARI_KOLI_KG_VARSAYILAN')) define('SIPARIS_CARI_KOLI_KG_VARSAYILAN', 3.5);

/** Sayfa + siparisler.php düğmesi TEK kapı. Fiyat finansal veridir → reports.export (izleyici tohumunda yok). */
function siparis_cari_yetkili(): bool
{
    return function_exists('can') && can('reports.export');
}

/** Yüklendi: iptal değil VE durum `mail_gonderildi` ya da `evrak_gonderildi` (v400: evrak takımı mail'den SONRA gelir; mail gönderilmiş sevkiyat evrak adımında da yüklenmiş sayılır). */
function siparis_cari_yuklendi_mi(array $s, string $bugun): bool
{
    $d = (string)($s['durum'] ?? '');
    if ($d === 'iptal') return false;
    return in_array($d, ['mail_gonderildi', 'evrak_gonderildi'], true);   // yükleme tarihi geçse de mail gönderilmedikçe yüklenmemiş sayılır
}

/**
 * Koli ağırlığı (kg): "3,5 KG" / "3.5kg" → 3.5 · "12 PCS 3,5 KG" → 3.5 (kg birimli sayı esas; invoice siparis_inv_koli_kg ile aynı) ·
 * v628: "10x500g" → 5 · "500 G" → 0,5 · birimsiz yalnız sayı "3,5" → 3.5. Birimsiz başka metin (ör. "12 PCS") TAHMİN EDİLMEZ → null
 * (eskiden ilk sayı alınıyordu: "12 PCS 3,5 KG" 12 kg, "10x500g" 10 kg oluyordu). 0 < x < 100; okunamazsa null (sayfa 3,5 kg varsayar ve * ile işaretler).
 */
function siparis_cari_koli_kg(?string $icerik): ?float
{
    if ($icerik === null) return null;
    $t = trim($icerik);
    $sayi = static fn(string $x): float => (float)str_replace(',', '.', $x);
    $v = null;
    if (preg_match('/(\d+(?:[.,]\d+)?)\s*kg\b/iu', $t, $m)) $v = $sayi($m[1]);
    elseif (preg_match('/(\d+)\s*[x×*]\s*(\d+(?:[.,]\d+)?)\s*(?:g|gr|gram)\b/iu', $t, $m)) $v = (int)$m[1] * $sayi($m[2]) / 1000;
    elseif (preg_match('/(\d+(?:[.,]\d+)?)\s*(?:g|gr|gram)\b/iu', $t, $m)) $v = $sayi($m[1]) / 1000;
    elseif (preg_match('/^(\d+(?:[.,]\d+)?)$/', $t, $m)) $v = $sayi($m[1]);
    return ($v !== null && $v > 0 && $v < 100) ? $v : null;
}

/**
 * Para hesabı miktarı: etkin_koli (sipariş modülünün otoritesi elle > PC > LL > PO; invoice de bunu kullanır — siparis_inv_*), yoksa pc_koli, yoksa 0.
 * v628: eskiden pc_koli önce geliyordu → sevkiyat sayfasında ELLE düzeltilen koli Cari Döküm'de sessizce yok sayılıyordu.
 */
function siparis_cari_kalem_koli(array $k): int
{
    $ek = $k['etkin_koli'] ?? null;
    if ($ek !== null && $ek !== '' && is_numeric($ek)) return max(0, (int)$ek);
    $pc = $k['pc_koli'] ?? null;
    return ($pc !== null && $pc !== '' && is_numeric($pc)) ? max(0, (int)$pc) : 0;
}

/** fiyat_birim dolu ve CAR/KOLI/BOX değilse (ör. KG) fiyat kg başınadır. */
function siparis_cari_kg_bazli(?string $birim): bool
{
    $b = mb_strtoupper(trim((string)$birim), 'UTF-8');
    return $b !== '' && !in_array($b, ['CAR', 'KOLI', 'KOLİ', 'BOX'], true);
}

/**
 * Tek satır: fiyatlar on-binde (4 ondalık tam sayı), tutar kuruş; yarım yukarı, TAM SAYI aritmetiği.
 * Tutar belgedeki fiyatın kendi biriminden: KG bazlı = gram × kg fiyatı (v628), KOLİ bazlı = koli × koli fiyatı (v638; OGL debit kanıtı).
 * Diğer birimin fiyatı (koli bazlıda fiyat_kg, kg bazlıda fiyat_koli) yalnız GÖSTERİM / ağırlıklı ortalama içindir — tutar ondan YENİDEN KURULMAZ.
 * @return array{baz:string,fiyat_koli:int,fiyat_kg:int,tutar:int}
 */
function siparis_cari_satir_tutar(int $koli, float $fiyat, int $koliGram, ?string $fiyatBirim): array
{
    $koli = max(0, $koli);
    $f = (int)round($fiyat * 10000);
    $g = max(1, $koliGram);
    if (siparis_cari_kg_bazli($fiyatBirim)) {
        // v628: belgedeki kg fiyatı OLDUĞU GİBİ (4 ondalık) — invoice formülüyle aynı (kuruş = gram × on-binde ÷ 100000). Eskiden kuruşa yuvarlanıyordu:
        // 1,375 €/kg × 18.200 kg 25.025,00 yerine 25.116,00 çıkıyordu ve aynı satırda fiyat/koli yuvarlanmamış fiyattan hesaplanıyordu.
        return ['baz' => 'kg', 'fiyat_koli' => intdiv($f * $g + 500, 1000), 'fiyat_kg' => $f, 'tutar' => intdiv($koli * $g * $f + 50000, 100000)];
    }
    // KOLİ bazlı — v638: tutar = koli × koli fiyatı (kuruş, TEK yarım yukarı yuvarlama). OGL koli fiyatını anlaşır ve öder; v398'deki
    // "kg fiyatı 2 ondalığa yuvarlanır, tutar = kg × yuvarlanmış kg fiyatı" kuralı TUTAR için kalktı. Kanıt: TC418910.10 / TC418932.10 —
    // 5200 koli × 4,78 €/koli = 24.856,00; eski hesap 4,78 / 3,5 = 1,3657 → 1,37 €/kg × 18.200 kg = 24.934,00 (78,00 brüt fazla = %4 iskonto
    // sonrası 74,88 € = OGL debit 339DI / 340DI "WRONG PRICE"). fiyat_kg yalnız gösterim / ağırlıklı ortalama içindir: kg karşılığı on-binde,
    // TEK yarım yukarı yuvarlama (f × 1000 / g). Kesilen taraf (e-fatura = kg × 2 ondalık fiyat, siparis_inv_hesapla) DEĞİŞMEDİ.
    return ['baz' => 'koli', 'fiyat_koli' => $f, 'fiyat_kg' => intdiv(2000 * $f + $g, 2 * $g), 'tutar' => intdiv($koli * $f + 50, 100)];
}

/** Kuruş → "15.844,80" (negatif "-1.234,56"). */
function siparis_cari_para(int $kurus): string
{
    $a = abs($kurus);
    return ($kurus < 0 ? '-' : '') . number_format(intdiv($a, 100), 0, ',', '.') . ',' . str_pad((string)($a % 100), 2, '0', STR_PAD_LEFT);
}

/** On-binde → "4,1100". */
function siparis_cari_fiyat4(int $onbinde): string
{
    $a = abs($onbinde);
    return ($onbinde < 0 ? '-' : '') . number_format(intdiv($a, 10000), 0, ',', '.') . ',' . str_pad((string)($a % 10000), 4, '0', STR_PAD_LEFT);
}

/** On-binde → en az 2, en çok 4 ondalık (sondaki sıfırlar atılır): 13700 → "1,37", 13725 → "1,3725" (negatif "-"). */
function siparis_cari_fiyat_kisa(int $onbinde): string
{
    $a = abs($onbinde);
    $kes = rtrim(str_pad((string)($a % 10000), 4, '0', STR_PAD_LEFT), '0');
    return ($onbinde < 0 ? '-' : '') . number_format(intdiv($a, 10000), 0, ',', '.') . ',' . str_pad($kes, 2, '0', STR_PAD_RIGHT);
}

/** Fark metni (gelen − kesilen = PC − fatura, on-binde): işaretli, en az 2 en çok 4 ondalık — "+0,08", "-0,125"; sıfır işaretsiz "0,00". */
function siparis_cari_fark_metin(int $onbinde): string
{
    if ($onbinde === 0) return '0,00';
    return ($onbinde > 0 ? '+' : '') . siparis_cari_fiyat_kisa($onbinde);
}

/** Kuruş, işaretli: pozitifte "+" (negatif zaten "-"), sıfır işaretsiz — "+1.946,00", "-490,00", "0,00". */
function siparis_cari_para_isaretli(int $kurus): string
{
    return ($kurus > 0 ? '+' : '') . siparis_cari_para($kurus);
}

/**
 * v569: OGL iskontosu (invoice'taki %; ör. 4) — tutarın iskonto payı (kuruş, yarım yukarı). siparis_inv_hesapla() ile AYNI formül:
 * iskonto = intdiv(tutar × (% × 100) + 5000, 10000). İşaretli tutarda simetrik (−x → −iskonto(x)).
 */
function siparis_cari_iskonto(int $kurus, int $isk100): int
{
    if ($isk100 <= 0 || $kurus === 0) return 0;
    $a = intdiv(abs($kurus) * $isk100 + 5000, 10000);
    return $kurus < 0 ? -$a : $a;
}

/** v569: iskonto SONRASI (net) tutar = tutar − iskonto (OGL'nin ödediği / debit'te düştüğü taban). */
function siparis_cari_net(int $kurus, int $isk100): int { return $kurus - siparis_cari_iskonto($kurus, $isk100); }

/** v569: net tutarın brüt (iskonto öncesi, fatura üzerindeki) karşılığı — yarım yukarı. OGL debit'i nettir; brüt karşılaştırmada bununla toplanır. */
function siparis_cari_brute(int $net, int $isk100): int
{
    if ($isk100 <= 0 || $isk100 >= 10000) return $net;
    $b = 10000 - $isk100; $a = abs($net);
    $r = intdiv(2 * $a * 10000 + $b, 2 * $b);
    return $net < 0 ? -$r : $r;
}

/** v569: % (float, 4 = %4) → yüzde × 100 tam sayı, 0–100% sınırlı. */
function siparis_cari_isk100(float $oran): int { return max(0, min(10000, (int)round($oran * 100))); }

/** Gram → ekranda tam kg ("12.880"; KG ekranda tam sayı kuralı). */
function siparis_cari_kg(int $gram): string
{
    return number_format((int)round($gram / 1000), 0, ',', '.');
}

/** Koli ağırlığı metni: 3.5 → "3,5", 10.0 → "10". */
function siparis_cari_kg_metin(float $kg): string
{
    $s = rtrim(rtrim(number_format($kg, 3, ',', '.'), '0'), ',');
    return $s === '' ? '0' : $s;
}

/** Para birimi anahtarı: 3 harf büyük; değilse '?'. */
function siparis_cari_pb(?string $pb): string
{
    $p = strtoupper(trim((string)$pb));
    return preg_match('/^[A-Z]{3}$/', $p) ? $p : '?';
}

/** Kalibre sayısal artan (sayısal değilse doğal), sonra sira, id. */
function siparis_cari_kalem_sirala(array $kalemler): array
{
    usort($kalemler, static function (array $a, array $b): int {
        $x = trim((string)($a['kalibre'] ?? '')); $y = trim((string)($b['kalibre'] ?? ''));
        $c = (is_numeric($x) && is_numeric($y)) ? ((float)$x <=> (float)$y) : 0;
        if ($c === 0) $c = strnatcmp($x, $y);
        if ($c === 0) $c = (int)($a['sira'] ?? 0) <=> (int)($b['sira'] ?? 0);
        return $c !== 0 ? $c : ((int)($a['id'] ?? 0) <=> (int)($b['id'] ?? 0));
    });
    return $kalemler;
}

/**
 * GET filtresi (saf). bas: anahtar YOKSA varsayılan = 2 ay önceki ayın 1'i; anahtar boşsa sınırsız; geçersizse varsayılan.
 * bit: boş/geçersiz → sınırsız. bas > bit → yer değiştirir. alici: [A-Za-z0-9._-]{1,20} değilse ''.
 */
function siparis_cari_filtre(array $get, string $bugun): array
{
    $varsayilan = (new DateTimeImmutable($bugun))->modify('first day of -2 months')->format('Y-m-d');
    $bas = $varsayilan;
    if (array_key_exists('bas', $get)) {
        $v = is_string($get['bas']) ? trim($get['bas']) : '';
        $bas = $v === '' ? '' : (siparis_tarih_coz($v) ?? $varsayilan);
    }
    $v = is_string($get['bit'] ?? null) ? trim((string)$get['bit']) : '';
    $bit = $v === '' ? '' : (siparis_tarih_coz($v) ?? '');
    if ($bas !== '' && $bit !== '' && $bas > $bit) [$bas, $bit] = [$bit, $bas];
    $a = is_string($get['alici'] ?? null) ? trim((string)$get['alici']) : '';
    $alici = preg_match('/^[A-Za-z0-9._-]{1,20}$/', $a) ? $a : '';
    $ozet = ['Yükleme tarihi: ' . ($bas !== '' ? sipui_tarih($bas) : 'başlangıç yok') . ' – ' . ($bit !== '' ? sipui_tarih($bit) : 'açık')];
    if ($alici !== '') {
        $ad = (string)(siparis_yazdir_ulke_haritasi()[$alici]['ad'] ?? '');
        $ozet[] = 'Alıcı: ' . ($ad !== '' ? $ad . ' (' . $alici . ')' : $alici);
    }
    // v628: tarihsiz (planlanmamış) siparişler yalnız dönem bugünü kapsıyorsa dahil — geçmiş bir dönem (bit < bugün) sorgusuna bugünün siparişleri girmez
    $tarihsiz = $bit === '' || $bit >= $bugun;
    $ozet[] = $tarihsiz ? 'Tarihsiz siparişler dahil' : 'Tarihsiz siparişler hariç (geçmiş dönem)';
    return ['bas' => $bas, 'bit' => $bit, 'alici' => $alici, 'tarihsiz' => $tarihsiz, 'ozet' => $ozet];
}

/**
 * SALT OKUNUR. iptal + silinmiş hariç; tarih filtresi NULL tarihli satırı DIŞLAMAZ (v628: $f['tarihsiz'] === false ise dışlar); aktif depo süzgeci.
 * En çok SIPARIS_CARI_LIMIT sevkiyat (LIMIT +1 → kesildi). Kalemler 500'lük parçalarla.
 */
function siparis_cari_oku(PDO $pdo, array $f, int $limit = SIPARIS_CARI_LIMIT): array
{
    $w = ['s.deleted_at IS NULL', "s.durum <> 'iptal'"]; $p = [];
    // v627: devir okuması — yalnız TARİHLİ ve $f['once'] gününden ÖNCE yüklenen sevkiyatlar (tarihsizler dönemde sayılır, devre girmez)
    if (($f['once'] ?? '') !== '') { $w[] = 's.yukleme_tarihi IS NOT NULL AND s.yukleme_tarihi < :co'; $p[':co'] = (string)$f['once']; }
    if (($f['tarihsiz'] ?? true) === false) $w[] = 's.yukleme_tarihi IS NOT NULL';   // v628: geçmiş dönem sorgusu (siparis_cari_filtre)
    if (($f['bas'] ?? '') !== '') { $w[] = '(s.yukleme_tarihi IS NULL OR s.yukleme_tarihi >= :cb)'; $p[':cb'] = (string)$f['bas']; }
    if (($f['bit'] ?? '') !== '') { $w[] = '(s.yukleme_tarihi IS NULL OR s.yukleme_tarihi <= :ct)'; $p[':ct'] = (string)$f['bit']; }
    if (($f['alici'] ?? '') !== '') { $w[] = 's.alici_kodu = :ca'; $p[':ca'] = (string)$f['alici']; }
    [$dsql, $dprm] = depo_sql_column('s.depo', ':cdm');
    $st = $pdo->prepare('SELECT s.id, s.order_ref, s.alici_kodu, s.alici_adi, s.yukleme_tarihi, s.plakalar, s.nakliyeci, s.durum, s.var_pkl, s.depo'
        . ' FROM siparis_sevkiyatlar s WHERE ' . implode(' AND ', $w) . $dsql
        . ' ORDER BY s.yukleme_tarihi IS NULL, s.yukleme_tarihi, s.id LIMIT ' . ($limit + 1));
    $st->execute($p + $dprm);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $kesildi = count($rows) > $limit;
    if ($kesildi) $rows = array_slice($rows, 0, $limit);
    $kalem = [];
    foreach (array_chunk(array_map(static fn(array $r): int => (int)$r['id'], $rows), 500) as $ids) {
        $kq = $pdo->prepare('SELECT id, sevkiyat_id, kalibre, sira, urun, aciklama, cesit, koli_icerik, pf, po_palet, etkin_palet, etkin_koli, pc_koli,'
            . ' fiyat, para_birimi, fiyat_birim, fiyat_tarihi FROM siparis_kalemler WHERE sevkiyat_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')'
            . ' ORDER BY sevkiyat_id, sira, id');
        $kq->execute($ids);
        foreach ($kq->fetchAll(PDO::FETCH_ASSOC) as $k) $kalem[(int)$k['sevkiyat_id']][] = $k;
    }
    return ['rows' => $rows, 'kalem' => $kalem, 'kesildi' => $kesildi];
}

/** Para birimi → tahsil edilen kuruş (siparis_odemeler, ödeme tarihi $f['bas']..$f['bit']). Tablo yoksa []. İmza SABİT. */
function siparis_cari_tahsilat_toplam(PDO $pdo, array $f): array
{
    return function_exists('siparis_odeme_oku') ? siparis_odeme_toplam(siparis_odeme_oku($pdo, $f)) : [];
}

/** v449: kimlik bloğu parçaları (cari + denge sayfaları AYNI çıktıyı basar). Çıktı HTML'dir; kullanıcı verisi h() ile kaçırılır. */
function siparis_cari_parti_html(array $l): string
{
    return $l === [] ? '—' : implode('<br>', array_map(static fn($x): string => h((string)$x), $l));
}

/** Plaka: bitişik plakalar (siparis_yazdir_plakalar kuralı) ayrı satırda; boş → "—". */
function siparis_cari_plaka_html(string $p): string
{
    $p = siparis_yazdir_plakalar($p);
    return $p === '' ? '—' : implode('<br>', array_map(static fn(string $x): string => h($x), explode("\n", $p)));
}

/** Parti no · Sipariş no · Alıcı ülke · Plaka — 4 `<td>` (her sevkiyat tablosunda aynı sıra). Boş değer "—". */
function siparis_cari_kimlik_html(array $s): string
{
    $ulke = trim((string)($s['ulke'] ?? ''));
    return '<td>' . siparis_cari_parti_html((array)($s['parti'] ?? [])) . '</td><td>' . h((string)($s['order_ref'] ?? '')) . '</td><td>'
        . h($ulke !== '' ? $ulke : '—') . '</td><td>' . siparis_cari_plaka_html((string)($s['plaka'] ?? '')) . '</td>';
}

/** Kimlik bloğunun 4 başlık hücresi. */
function siparis_cari_kimlik_baslik(): string
{
    return '<th>Parti no</th><th>Sipariş no</th><th>Alıcı ülke</th><th>Plaka</th>';
}

/**
 * SALT OKUNUR, fail soft (v449). Sevkiyat → bağlı beyan(lar)ın parti no listesi: Siparişler listesiyle AYNI kaynak
 * `siparis_beyan_parti_haritasi()` (aktif bağ + `can_beyan('read')` + beyan_redact_fields; yetki yoksa/bağ yoksa boş).
 * Tur no'ya DÜŞÜLMEZ (parti yoksa "—"). @param list<int|string> $sevIds  @return array<int,list<string>>
 */
function siparis_cari_parti_haritasi(PDO $pdo, array $sevIds): array
{
    $out = [];
    try {
        foreach (siparis_beyan_parti_haritasi($pdo, $sevIds) as $sid => $h) {
            $l = array_values(array_filter(array_map(static fn($x): string => trim((string)$x), (array)($h['liste'] ?? [])), static fn(string $x): bool => $x !== ''));
            if ($l !== []) $out[(int)$sid] = $l;
        }
    } catch (Throwable $e) {
        return [];
    }
    return $out;
}

/**
 * v627 (saf): invoice'un net ağırlığı (gram, tam kg). Girdideki net_kg override'ı varsa o (toplamla tutuyorsa ya da toplam bilinmiyorsa);
 * yoksa belge toplamından siparis_inv_hesapla() formülüyle TAM kg aranır (tek eşleşme şart). Bulunamazsa null.
 */
function siparis_cari_invoice_kg(int $fiyat1e4, int $isk100, ?int $toplam, ?int $netKg): ?int
{
    if ($fiyat1e4 <= 0) return null;
    $hesap = static function (int $kg) use ($fiyat1e4, $isk100): int {
        $t = intdiv($kg * 1000 * $fiyat1e4 + 50000, 100000);
        return $t - intdiv($t * $isk100 + 5000, 10000);
    };
    if ($netKg !== null && $netKg > 0 && ($toplam === null || $hesap($netKg) === $toplam)) return $netKg * 1000;
    if ($toplam === null || $toplam <= 0 || $isk100 >= 10000) return null;
    $tah = (int)round($toplam * 10000 / (10000 - $isk100) * 100 / $fiyat1e4);   // brüt kuruş × 100 ÷ (€/kg × 1e4) ≈ kg
    $bulunan = [];
    for ($kg = max(1, $tah - 3); $kg <= $tah + 3; $kg++) if ($hesap($kg) === $toplam) $bulunan[] = $kg;
    return count($bulunan) === 1 ? $bulunan[0] * 1000 : null;
}

/**
 * SALT OKUNUR, fail soft (v448). Sevkiyat → ÜRETİLMİŞ invoice'ın birim fiyatı (Invoice (OGL) girdisi, hks_kv `siparis_invoice_<id>`).
 * Yalnız `uretildi_at` + `belge_id` dolu, 0 < fiyat < 1000 VE `belge_id` hâlâ geçerli invoice (siparis_belgeler tur='invoice', silinmemiş, siparis_belge_bag gecerli=1) olan girdi sayılır — belge silinince hks_kv girdisi kalır. Tablo yok / bozuk JSON / hata → o kayıt (ya da tümü) yok sayılır.
 * @param list<int|string> $sevIds
 * v627: `net_gram` = invoice'un GERÇEK net ağırlığı (girdideki net_kg override'ı ya da belgedeki toplam_kurus'tan tam sayı kg çözümü — PKL kg'ı
 * sipariş kalemlerindeki koli × koli kg'dan farklı olabilir; OGL debit'i invoice kg'ı ile keser), `toplam_kurus` = invoice belgesindeki iskonto sonrası toplam.
 * Çözülemezse ikisi de null (karşılaştırma sipariş kg'ı ile yapılır).
 * @return array<int,array{fiyat:int,no:string,tarih:?string,iskonto:float,net_gram:?int,toplam_kurus:?int}>  fiyat = on-binde (4 ondalık tam sayı)
 */
function siparis_cari_fatura_fiyatlari(PDO $pdo, array $sevIds): array
{
    $out = []; $aday = [];
    try {
        $tablo = siparis_evrak_mail_kv_tablo();
        $ids = array_values(array_unique(array_filter(array_map('intval', $sevIds), static fn(int $i): bool => $i > 0)));
        foreach (array_chunk($ids, 500) as $parca) {
            $anahtarlar = array_map(static fn(int $i): string => SIPARIS_INV_GIRDI_KV_ON . $i, $parca);
            $st = $pdo->prepare('SELECT anahtar, deger FROM `' . $tablo . '` WHERE anahtar IN (' . implode(',', array_fill(0, count($anahtarlar), '?')) . ')');
            $st->execute($anahtarlar);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $sid = (int)substr((string)$r['anahtar'], strlen(SIPARIS_INV_GIRDI_KV_ON));
                $j = json_decode((string)($r['deger'] ?? ''), true);
                if ($sid <= 0 || !is_array($j)) continue;
                if (!is_string($j['uretildi_at'] ?? null) || trim($j['uretildi_at']) === '' || (int)($j['belge_id'] ?? 0) <= 0) continue;   // gerçekten üretilmiş invoice
                $f = siparis_inv_ondalik_coz($j['fiyat'] ?? null, false);
                if ($f === null || !($f > 0.0 && $f < 1000.0)) continue;
                $f1e4 = (int)round($f * 10000);
                if ($f1e4 <= 0 || $f1e4 >= 10000000) continue;
                $t = is_string($j['tarih'] ?? null) ? siparis_tarih_coz($j['tarih']) : null;
                $isk = siparis_inv_ondalik_coz($j['iskonto'] ?? 0, false);
                $nk = $j['net_kg'] ?? null;
                $aday[$sid] = ['fiyat' => $f1e4, 'no' => siparis_inv_metin($j['no'] ?? '', 60), 'tarih' => $t, 'iskonto' => $isk !== null ? (float)$isk : 0.0, '_belge' => (int)$j['belge_id'],
                    '_net_kg' => (is_numeric($nk) && (float)$nk > 0 && (float)$nk < 1000000) ? (int)round((float)$nk) : null];
            }
            // hks_kv girdisi belge silinince kalır → yalnız HÂLÂ GEÇERLİ (silinmemiş + bağı gecerli=1) invoice'a ait girdi sayılır
            $adaySid = array_values(array_filter($parca, static fn(int $i): bool => isset($aday[$i])));
            if ($adaySid === []) continue;
            $gq = $pdo->prepare("SELECT bb.sevkiyat_id, bb.belge_id, b.parse_json FROM siparis_belge_bag bb JOIN siparis_belgeler b ON b.id = bb.belge_id"
                . " WHERE bb.gecerli = 1 AND b.tur = 'invoice' AND b.deleted_at IS NULL AND bb.sevkiyat_id IN (" . implode(',', array_fill(0, count($adaySid), '?')) . ')');
            $gq->execute($adaySid);
            foreach ($gq->fetchAll(PDO::FETCH_ASSOC) as $g) {
                $sid = (int)$g['sevkiyat_id'];
                if (isset($aday[$sid]) && $aday[$sid]['_belge'] === (int)$g['belge_id'] && !isset($out[$sid])) {
                    $e = $aday[$sid]; $nkg = $e['_net_kg']; unset($e['_belge'], $e['_net_kg']);
                    $pj = json_decode((string)($g['parse_json'] ?? ''), true);
                    $top = is_array($pj) && is_numeric($pj['toplam_kurus'] ?? null) ? (int)$pj['toplam_kurus'] : null;
                    $e['toplam_kurus'] = $top;
                    $e['net_gram'] = siparis_cari_invoice_kg($e['fiyat'], siparis_cari_isk100((float)$e['iskonto']), $top, $nkg);
                    $out[$sid] = $e;
                }
            }
        }
    } catch (Throwable $e) {
        // tablo yok / sorgu hatası: doğrulanamayan kayıtlar yok sayılır (fail-closed), sayfa çalışmaya devam eder
    }
    // v635: sevkiyatın fatura LİSTESİ (birden çok e-fatura) varsa ana invoice girdisinin YERİNE geçer (PDF üretilmiş olması gerekmez)
    foreach (siparis_inv_liste_toplu($pdo, $sevIds) as $sid => $liste) {
        $e = siparis_cari_fatura_liste_ozet($liste);
        if ($e !== null) $out[$sid] = $e;
    }
    return $out;
}

/**
 * v635 (saf): fatura listesi → siparis_cari_fatura_fiyatlari() girdisi. Birden çok fatura TOPLANIR: net_gram = Σ kg, brut_kurus = Σ tutar,
 * toplam_kurus = Σ net; fiyat = kg ağırlıklı ortalama (on-binde; satır başına gösterim ve fark / kg için), iskonto = tutar ağırlıklı %.
 * `faturalar` her faturayı ayrı taşır (no · tarih · parti · net_gram · fiyat · iskonto · brut/iskonto/net kuruş). Boş / kg'sız → null.
 * @param list<array<string,mixed>> $liste  siparis_inv_liste_coz() satırları
 */
function siparis_cari_fatura_liste_ozet(array $liste): ?array
{
    $gr = 0; $br = 0; $is = 0; $ne = 0; $fat = []; $tarih = null;
    foreach ($liste as $l) {
        if (!is_array($l) || (int)($l['net_gram'] ?? 0) <= 0 || (int)($l['fiyat_1e4'] ?? 0) <= 0) continue;
        $gr += (int)$l['net_gram']; $br += (int)$l['brut_kurus']; $is += (int)$l['iskonto_kurus']; $ne += (int)$l['net_kurus'];
        $t = siparis_tarih_coz((string)($l['tarih'] ?? ''));
        if ($t !== null && ($tarih === null || $t > $tarih)) $tarih = $t;
        $fat[] = ['no' => (string)$l['no'], 'tarih' => $t, 'parti' => (string)($l['parti'] ?? ''), 'net_gram' => (int)$l['net_gram'], 'fiyat' => (int)$l['fiyat_1e4'],
                  'iskonto' => (float)($l['iskonto'] ?? 0), 'brut_kurus' => (int)$l['brut_kurus'], 'iskonto_kurus' => (int)$l['iskonto_kurus'], 'net_kurus' => (int)$l['net_kurus']];
    }
    if ($fat === [] || $gr <= 0) return null;
    $f1e4 = max(1, intdiv($br * 100000 + intdiv($gr, 2), $gr));
    $isk100 = $br > 0 ? intdiv($is * 10000 + intdiv($br, 2), $br) : 0;
    return ['fiyat' => $f1e4, 'no' => $fat[0]['no'], 'tarih' => $tarih, 'iskonto' => $isk100 / 100, 'net_gram' => $gr, 'toplam_kurus' => $ne,
            'brut_kurus' => $br, 'faturalar' => $fat, 'kaynak' => 'liste'];
}

/** v635: sevkiyatın fatura numaraları (liste varsa hepsi, yoksa ana invoice no; invoice yoksa []). @return list<string> */
function siparis_cari_fatura_nolar(?array $fat): array
{
    if ($fat === null) return [];
    if (!empty($fat['faturalar']) && is_array($fat['faturalar'])) return array_values(array_map(static fn(array $f): string => (string)$f['no'], array_filter($fat['faturalar'], 'is_array')));
    return (string)($fat['no'] ?? '') !== '' ? [(string)$fat['no']] : [];
}

/**
 * Saf: sınıflama + hesap. $ctx: bugun (Y-m-d), tahsilat (array<string,int>), fatura (siparis_cari_fatura_fiyatlari() haritası; yoksa []).
 * Her sevkiyatta `parti` (list<string>, v449) + `ulke` + `plaka` (tüm tablolarda Parti no · Sipariş no · Ülke · Plaka bloğu). Dönüş: yuklenmemis / yuklenen / fiyatli (sevkiyat listeleri, SQL sırası), ozet, cari (para birimi → faturalanan/tahsilat/bakiye),
 * kesilen (v488: invoice'u üretilmiş EUR sevkiyatların sevkiyat/gram/gelen_kurus/kesilen_kurus/fark_kurus toplamı; bilgi amaçlı, bakiyeye girmez),
 * varsayilan_kg, kesildi. Her DB değeri açıkça çevrilir (SQLite/MySQL tip farkı + strict_types).
 * cari[pb] = {faturalanan (NET, iskonto sonrası), tahsilat, kesinti (v628: diğer OGL kesintileri), bakiye = net − tahsilat − kesinti, brut, iskonto, yuklenen_net, yuklenmemis_net (v627)}.
 * ozet.bekleyen = yüklenmiş ama en az bir kalemi fiyatsız sevkiyatlar (v627) + fiyatsız kalemlerin koli/kg'ı.
 */
function siparis_cari_veri(array $okunan, array $ctx): array
{
    $bugun = (string)($ctx['bugun'] ?? date('Y-m-d'));
    $tahsilat = is_array($ctx['tahsilat'] ?? null) ? $ctx['tahsilat'] : [];
    $kesinti = is_array($ctx['kesinti'] ?? null) ? $ctx['kesinti'] : [];   // v628: pb → fiyat farkı OLMAYAN OGL kesintisi (siparis_cari_diger_kesinti)
    $faturaH = is_array($ctx['fatura'] ?? null) ? $ctx['fatura'] : [];
    $partiH = is_array($ctx['parti'] ?? null) ? $ctx['parti'] : [];   // sid → list<string> (siparis_cari_parti_haritasi)
    $debitH = is_array($ctx['debit'] ?? null) ? $ctx['debit'] : [];   // v492: sid → {kurus, diger_kurus, liste} (siparis_debit_harita; yalnız EUR + eşleşmiş)
    // v569: OGL iskontosu — sevkiyatın üretilmiş invoice'ındaki % (yoksa Invoice ayarındaki varsayılan %). Tüm TUTAR toplamları iskonto SONRASI (net)
    // hesaplanır: OGL net öder, debit note'u da net keser. Brüt (iskonto öncesi) değerler ayrıca taşınır (fiyat / kg karşılaştırması brüttür).
    $iskVars = siparis_cari_isk100((float)($ctx['iskonto_varsayilan'] ?? 0.0));
    $out = ['yuklenmemis' => [], 'yuklenen' => [], 'fiyatli' => [], 'ozet' => [
        'yuklenmemis' => ['sevkiyat' => 0, 'palet' => 0, 'koli' => 0, 'gram' => 0],
        'yuklenen'    => ['sevkiyat' => 0, 'koli' => 0, 'gram' => 0],
        'bekleyen'    => ['sevkiyat' => 0, 'koli' => 0, 'gram' => 0],
    ], 'cari' => [],
        'kesilen' => ['sevkiyat' => 0, 'gram' => 0, 'gelen_kurus' => 0, 'kesilen_kurus' => 0, 'fark_kurus' => 0, 'debit_kurus' => 0, 'kalan_fark_kurus' => 0,
                      'gelen_net_kurus' => 0, 'kesilen_net_kurus' => 0, 'fark_net_kurus' => 0, 'kalan_fark_net_kurus' => 0,
                      'pc_yok' => 0, 'kismi_fiyat' => 0, 'kg_sapma' => 0],   // v628: invoice'u olup EUR gelen fiyatı olmayan · kısmen fiyatlı · invoice kg'ı sipariş kg'ından >%15 sapan
        'iskonto' => ['varsayilan_100' => $iskVars, 'varsayilan_sevkiyat' => 0, 'oranlar' => []],
        'debit' => ['sevkiyat' => 0, 'kurus' => 0, 'diger_kurus' => 0, 'diger_sevkiyat' => 0],
        'varsayilan_kg' => false, 'kesildi' => (bool)($okunan['kesildi'] ?? false)];
    $fatura = []; $faturaNet = []; $faturaAyr = [];
    foreach ((array)($okunan['rows'] ?? []) as $r) {
        $id = (int)$r['id'];
        $yuklendi = siparis_cari_yuklendi_mi($r, $bugun);
        $tarih = ($r['yukleme_tarihi'] ?? null) !== null ? siparis_tarih_coz((string)$r['yukleme_tarihi']) : null;
        $sev = ['id' => $id, 'order_ref' => (string)($r['order_ref'] ?? ''), 'tarih' => $tarih,
            'ulke' => siparis_yazdir_ulke(($r['alici_kodu'] ?? null) !== null ? (string)$r['alici_kodu'] : null, ($r['alici_adi'] ?? null) !== null ? (string)$r['alici_adi'] : null),
            'plaka' => (string)($r['plakalar'] ?? ''), 'nakliyeci' => (string)($r['nakliyeci'] ?? ''),
            'parti' => array_values(array_filter(array_map(static fn($x): string => trim((string)$x), (array)($partiH[$id] ?? [])), static fn(string $x): bool => $x !== '')),
            'yuklendi' => $yuklendi, 'fiyatli' => false, 'fiyat_tarihi' => null,
            'satirlar' => [], 'toplam' => ['palet' => 0, 'koli' => 0, 'gram' => 0], 'tutar' => [], 'fatura' => null, 'karsilastirma' => null, 'debit' => null,
            'iskonto_100' => 0, 'iskonto_kaynak' => 'varsayilan', 'iskonto' => [], 'net' => []];
        $fat = (isset($faturaH[$id]) && is_array($faturaH[$id]) && (int)($faturaH[$id]['fiyat'] ?? 0) > 0)
            ? ['fiyat' => (int)$faturaH[$id]['fiyat'], 'no' => (string)($faturaH[$id]['no'] ?? ''), 'tarih' => ($faturaH[$id]['tarih'] ?? null) !== null ? (string)$faturaH[$id]['tarih'] : null,
               'net_gram' => (int)($faturaH[$id]['net_gram'] ?? 0) > 0 ? (int)$faturaH[$id]['net_gram'] : null,
               'toplam_kurus' => is_numeric($faturaH[$id]['toplam_kurus'] ?? null) ? (int)$faturaH[$id]['toplam_kurus'] : null,
               'brut_kurus' => is_numeric($faturaH[$id]['brut_kurus'] ?? null) ? (int)$faturaH[$id]['brut_kurus'] : null,   // v635: fatura listesi (Σ satır)
               'faturalar' => array_values(array_filter((array)($faturaH[$id]['faturalar'] ?? []), 'is_array'))]
            : null;
        $sev['fatura'] = $fat;
        $faturaIsk = $fat !== null && isset($faturaH[$id]['iskonto']) && is_numeric($faturaH[$id]['iskonto']);
        $isk100 = $faturaIsk ? siparis_cari_isk100((float)$faturaH[$id]['iskonto']) : $iskVars;
        $sev['iskonto_100'] = $isk100; $sev['iskonto_kaynak'] = $faturaIsk ? 'fatura' : 'varsayilan';
        $fiyatTarihi = null;
        foreach (siparis_cari_kalem_sirala((array)($okunan['kalem'][$id] ?? [])) as $k) {
            $c = sipui_kalem_coz($k);
            if ($c === null) continue;
            $koli = siparis_cari_kalem_koli($k);
            $kgOk = siparis_cari_koli_kg(($k['koli_icerik'] ?? null) !== null ? (string)$k['koli_icerik'] : null);
            $koliKg = $kgOk ?? (float)SIPARIS_CARI_KOLI_KG_VARSAYILAN;
            $koliGram = (int)round($koliKg * 1000);
            $gram = $koli * $koliGram;
            $palet = is_numeric($c['palet']) ? (int)$c['palet'] : null;
            $fiyat = is_numeric($k['fiyat'] ?? null) ? (float)$k['fiyat'] : 0.0;
            $sat = ['kalibre' => $c['kalibre'], 'urun' => $c['urun'], 'palet' => $palet, 'koli' => $koli, 'koli_kg' => $koliKg,
                'kg_varsayilan' => $kgOk === null, 'gram' => $gram, 'fiyatli' => false, 'pb' => '', 'baz' => '',
                'fiyat_koli' => null, 'fiyat_kg' => null, 'tutar' => null, 'fatura_kg' => null, 'fark_kg' => null];   // v627: fatura_kg yalnız EUR fiyatlı satırda
            if ($kgOk === null) $out['varsayilan_kg'] = true;
            if ($fiyat > 0) {
                $t = siparis_cari_satir_tutar($koli, $fiyat, $koliGram, ($k['fiyat_birim'] ?? null) !== null ? (string)$k['fiyat_birim'] : null);
                $pb = siparis_cari_pb(($k['para_birimi'] ?? null) !== null ? (string)$k['para_birimi'] : null);
                $sat['fiyatli'] = true; $sat['pb'] = $pb; $sat['baz'] = $t['baz'];
                $sat['fiyat_koli'] = $t['fiyat_koli']; $sat['fiyat_kg'] = $t['fiyat_kg']; $sat['tutar'] = $t['tutar'];
                if ($fat !== null && $pb === 'EUR') { $sat['fatura_kg'] = $fat['fiyat']; $sat['fark_kg'] = $t['fiyat_kg'] - $fat['fiyat']; }   // gelen (PC) − kesilen fatura (on-binde); kesilen yüksekse eksi. Invoice daima EUR: başka para birimi karşılaştırılmaz
                if ($koli > 0) $sev['tutar'][$pb] = ($sev['tutar'][$pb] ?? 0) + $t['tutar'];   // v628: koli 0 kalem (fiyatı olsa da) sevkiyatı 0,00 tutarla "fiyatlı" yapmaz
                $ft = ($k['fiyat_tarihi'] ?? null) !== null ? siparis_tarih_coz((string)$k['fiyat_tarihi']) : null;
                if ($ft !== null && ($fiyatTarihi === null || $ft > $fiyatTarihi)) $fiyatTarihi = $ft;
            }
            $sev['toplam']['koli'] += $koli; $sev['toplam']['gram'] += $gram;
            if ($palet !== null) $sev['toplam']['palet'] += $palet;
            $sev['satirlar'][] = $sat;
        }
        ksort($sev['tutar']);
        foreach ($sev['tutar'] as $pb => $kurus) { $sev['iskonto'][$pb] = siparis_cari_iskonto((int)$kurus, $isk100); $sev['net'][$pb] = (int)$kurus - $sev['iskonto'][$pb]; }
        if ($fat !== null) {   // karşılaştırma: yalnız EUR fiyatlı satırlar; fatura tutarı = toplam gram × fatura fiyatı (siparis_inv_hesapla ile aynı formül)
            $gr = 0; $pcK = 0; $n = 0; $kismi = false;
            foreach ($sev['satirlar'] as $sa) {
                if (!$sa['fiyatli'] || $sa['pb'] !== 'EUR') { if ($sa['gram'] > 0) $kismi = true; continue; }
                $gr += $sa['gram']; $pcK += (int)$sa['tutar']; $n++;
            }
            if ($n > 0 && $gr > 0) {
                // v627: invoice'un GERÇEK net kg'ı biliniyorsa (PKL / elle net) karşılaştırma O ağırlıkla yapılır: OGL debit'i invoice kg'ı ile keser;
                // sipariş kalemlerinden türetilen kg (koli × koli kg) farklıysa eskiden kalan farkta ağırlık artığı kalıyordu. Gelen tutar ağırlıklı
                // gelen fiyatla invoice kg'ına ölçeklenir; kesilen = invoice tutarı (belge toplamıyla birebir).
                // v628: KISMEN fiyatlı sevkiyatta (fiyatsız ya da EUR dışı kalem var) ölçekleme YAPILMAZ — tek kalibrenin fiyatı tüm tırın invoice kg'ına
                // yayılıyor, fiyatsız kalibre aynı fiyattaymış gibi sayılıyordu; karşılaştırma fiyatlı kalemlerin sipariş kg'ı ile yapılır ve işaretlenir.
                $kgKaynak = 'siparis'; $sapma = null;
                if (($fat['net_gram'] ?? null) !== null) {
                    $sapma = intdiv(abs((int)$fat['net_gram'] - $gr) * 100, $gr);   // invoice kg ↔ sipariş kg (fiyatlı kalemler) farkı, %
                    if (!$kismi) { $pcK = intdiv($pcK * $fat['net_gram'] + intdiv($gr, 2), $gr); $gr = (int)$fat['net_gram']; $kgKaynak = 'invoice'; }
                }
                $faK = intdiv($gr * $fat['fiyat'] + 50000, 100000);
                // v635: fatura LİSTESİ (birden çok e-fatura) invoice kg'ı ile karşılaştırılırken kesilen = faturaların kendi toplamları (her faturanın
                // fiyatı / iskontosu farklı olabilir; ağırlıklı ortalama fiyatla yeniden hesaplamak kuruş artığı bırakırdı)
                $listeTop = $kgKaynak === 'invoice' && $fat['faturalar'] !== [] && $fat['brut_kurus'] !== null && $fat['toplam_kurus'] !== null;
                if ($listeTop) $faK = (int)$fat['brut_kurus'];
                // v492: OGL fiyat farkı debit'i kesilen fazlayı kapatır → kalan = (gelen − kesilen) + debit
                $dk = isset($debitH[$id]) && is_array($debitH[$id]) ? max(0, (int)($debitH[$id]['kurus'] ?? 0)) : 0;
                // v569: debit NET (iskonto sonrası) kesilir → brüt karşılaştırmada brüt karşılığıyla (debit_brut), net karşılaştırmada kendisiyle toplanır.
                $pcN = siparis_cari_net($pcK, $isk100); $faN = $listeTop ? (int)$fat['toplam_kurus'] : siparis_cari_net($faK, $isk100); $dkB = siparis_cari_brute($dk, $isk100);
                $sev['karsilastirma'] = ['gram' => $gr, 'pc_kurus' => $pcK, 'fatura_kurus' => $faK, 'fark_kurus' => $pcK - $faK, 'debit_kurus' => $dk, 'kalan_fark_kurus' => $pcK - $faK + $dkB,
                    'iskonto_100' => $isk100, 'debit_brut_kurus' => $dkB, 'pc_net_kurus' => $pcN, 'fatura_net_kurus' => $faN, 'fark_net_kurus' => $pcN - $faN, 'kalan_fark_net_kurus' => $pcN - $faN + $dk,
                    'kg_kaynak' => $kgKaynak, 'kismi_fiyat' => $kismi, 'kg_sapma_yuzde' => $sapma];
            }
        }
        if (isset($debitH[$id]) && is_array($debitH[$id]) && ((int)($debitH[$id]['kurus'] ?? 0) > 0 || (int)($debitH[$id]['diger_kurus'] ?? 0) > 0)) {
            $sev['debit'] = ['kurus' => max(0, (int)($debitH[$id]['kurus'] ?? 0)), 'diger_kurus' => max(0, (int)($debitH[$id]['diger_kurus'] ?? 0)), 'liste' => array_values(array_filter((array)($debitH[$id]['liste'] ?? []), 'is_array'))];
            if ($sev['debit']['kurus'] > 0) $out['debit']['sevkiyat']++;   // v627: yalnız fiyat farkı debit'i olan sevkiyat sayılır (yalnız kalite kesintisi olan "fiyat farkı debit" diye sayılmaz)
            if ($sev['debit']['diger_kurus'] > 0) $out['debit']['diger_sevkiyat']++;
            $out['debit']['kurus'] += $sev['debit']['kurus']; $out['debit']['diger_kurus'] += $sev['debit']['diger_kurus'];
        }
        $sev['fiyatli'] = $sev['tutar'] !== [];
        $sev['fiyat_tarihi'] = $fiyatTarihi;
        if ($fat !== null && $sev['karsilastirma'] === null) $out['kesilen']['pc_yok']++;   // v628: invoice üretilmiş ama EUR gelen fiyatı (PC) yok — kartta ayrıca sayılır
        if ($yuklendi) {
            $out['yuklenen'][] = $sev;
            $out['ozet']['yuklenen']['sevkiyat']++;
            $out['ozet']['yuklenen']['koli'] += $sev['toplam']['koli'];
            $out['ozet']['yuklenen']['gram'] += $sev['toplam']['gram'];
            // v627: fiyatı EKSİK (en az bir fiyatsız kalemi olan) sevkiyat sayılır — koli/kg ile aynı kapsam (kısmen fiyatlı sevkiyat da)
            if (array_filter($sev['satirlar'], static fn(array $x): bool => !$x['fiyatli']) !== []) $out['ozet']['bekleyen']['sevkiyat']++;
            foreach ($sev['satirlar'] as $s) {
                if ($s['fiyatli']) continue;
                $out['ozet']['bekleyen']['koli'] += $s['koli'];
                $out['ozet']['bekleyen']['gram'] += $s['gram'];
            }
        } else {
            $out['yuklenmemis'][] = $sev;
            $out['ozet']['yuklenmemis']['sevkiyat']++;
            $out['ozet']['yuklenmemis']['palet'] += $sev['toplam']['palet'];
            $out['ozet']['yuklenmemis']['koli'] += $sev['toplam']['koli'];
            $out['ozet']['yuklenmemis']['gram'] += $sev['toplam']['gram'];
        }
        if ($sev['fiyatli']) {
            $out['fiyatli'][] = $sev;
            foreach ($sev['tutar'] as $pb => $kurus) {
                $fatura[$pb] = ($fatura[$pb] ?? 0) + $kurus; $faturaNet[$pb] = ($faturaNet[$pb] ?? 0) + (int)$sev['net'][$pb];
                $ayr = $yuklendi ? 'y' : 'u'; $faturaAyr[$pb][$ayr] = ($faturaAyr[$pb][$ayr] ?? 0) + (int)$sev['net'][$pb];   // v627: yüklenen / yüklenmemiş fiyatlı (net)
            }
            if ($isk100 > 0) $out['iskonto']['oranlar'][$isk100] = ($out['iskonto']['oranlar'][$isk100] ?? 0) + 1;
            if (!$faturaIsk) $out['iskonto']['varsayilan_sevkiyat']++;
            if ($sev['karsilastirma'] !== null) {   // invoice'u üretilmiş EUR sevkiyat: kartlarda "kesilen fatura" toplamı (bakiyeye GİRMEZ)
                $kk = $sev['karsilastirma'];
                $out['kesilen']['sevkiyat']++;
                $out['kesilen']['gram'] += (int)$kk['gram'];
                $out['kesilen']['gelen_kurus'] += (int)$kk['pc_kurus'];
                $out['kesilen']['kesilen_kurus'] += (int)$kk['fatura_kurus'];
                $out['kesilen']['fark_kurus'] += (int)$kk['fark_kurus'];
                $out['kesilen']['debit_kurus'] += (int)$kk['debit_kurus'];
                $out['kesilen']['kalan_fark_kurus'] += (int)$kk['kalan_fark_kurus'];
                $out['kesilen']['gelen_net_kurus'] += (int)$kk['pc_net_kurus'];
                $out['kesilen']['kesilen_net_kurus'] += (int)$kk['fatura_net_kurus'];
                $out['kesilen']['fark_net_kurus'] += (int)$kk['fark_net_kurus'];
                $out['kesilen']['kalan_fark_net_kurus'] += (int)$kk['kalan_fark_net_kurus'];
                if (!empty($kk['kismi_fiyat'])) $out['kesilen']['kismi_fiyat']++;
                if (($kk['kg_sapma_yuzde'] ?? null) !== null && $kk['kg_sapma_yuzde'] > 15) $out['kesilen']['kg_sapma']++;
            }
        }
    }
    foreach (array_unique(array_merge(array_keys($fatura), array_keys($tahsilat), array_keys($kesinti))) as $pb) {
        // v569: faturalanan = iskonto SONRASI (net) gelen fiyat tutarı; bakiye = net − tahsilat (tahsilat OGL'nin net ödemesidir). brut/iskonto bilgi.
        // v628: − diğer OGL kesintileri (kalite/analiz/hesap düzeltme): OGL bunları ödemeden keser ve gelen fiyat (PC) DEĞİŞMEZ → düşülmezse bakiye
        // kalıcı olarak kesinti kadar şişiyordu. Fiyat farkı debit'i DÜŞÜLMEZ (bakiye zaten anlaşılan PC fiyatıyla; düşülse çift düşerdi).
        $br = (int)($fatura[$pb] ?? 0); $fa = (int)($faturaNet[$pb] ?? 0); $ta = (int)($tahsilat[$pb] ?? 0); $ke = (int)($kesinti[$pb] ?? 0);
        $out['cari'][(string)$pb] = ['faturalanan' => $fa, 'tahsilat' => $ta, 'kesinti' => $ke, 'bakiye' => $fa - $ta - $ke, 'brut' => $br, 'iskonto' => $br - $fa,
            'yuklenen_net' => (int)($faturaAyr[$pb]['y'] ?? 0), 'yuklenmemis_net' => (int)($faturaAyr[$pb]['u'] ?? 0)];
    }
    ksort($out['cari']);
    return $out;
}

/**
 * v627: DEVİR (açılış bakiyesi) — yükleme tarihi $f['bas'] gününden ÖNCE olan fiyatlı sevkiyatların NET tutarı − bas öncesi tahsilat − bas öncesi
 * diğer OGL kesintileri (v628), para birimi başına. "Yüklenmemiş" görünen (mail adımına gelmemiş) fiyatlı sevkiyatlar da dahildir: gelen fiyat (PC)
 * OGL malı aldıktan sonra gelir, durum yalnız ilerletilmemiştir — dönem bakiyesiyle aynı kapsam.
 * Bakiye artık dönem hareketiyle sınırlı değil: kapanış = devir + dönem (eskiden Eylül sevkiyatının Ekim'de gelen ödemesi bakiyeyi eksiye düşürüyordu).
 * bas boşsa null (dönem baştan başlar, devir yok). Kapsam ekrandaki alıcı + aktif depo ile aynı (tahsilatta alıcı/depo ayrımı yoktur — sayfa bunu bildirir).
 * Tarihsiz sevkiyatlar her zaman DÖNEMDE sayılır, devre girmez. En çok SIPARIS_CARI_DEVIR_LIMIT sevkiyat (aşılırsa kesildi).
 * $ctx['kesinti_notlar'] = siparis_debit_hepsi() çıktısı (yoksa diğer kesinti düşülmez).
 * @return null|array{cari:array<string,array{faturalanan:int,tahsilat:int,kesinti:int,bakiye:int}>,sevkiyat:int,kesildi:bool,tarih:string}
 */
function siparis_cari_devir(PDO $pdo, array $f, array $ctx = []): ?array
{
    $bas = (string)($f['bas'] ?? '');
    if ($bas === '') return null;
    $okunan = siparis_cari_oku($pdo, ['once' => $bas, 'alici' => (string)($f['alici'] ?? '')], SIPARIS_CARI_DEVIR_LIMIT);
    $ids = array_map(static fn(array $r): int => (int)$r['id'], $okunan['rows']);
    $onceki = (new DateTimeImmutable($bas))->modify('-1 day')->format('Y-m-d');
    $tah = function_exists('siparis_odeme_oku') ? siparis_odeme_toplam(siparis_odeme_oku($pdo, ['bas' => '', 'bit' => $onceki])) : [];
    $kes = siparis_cari_diger_kesinti((array)($ctx['kesinti_notlar'] ?? []), '', $onceki);
    $v = siparis_cari_veri($okunan, ['bugun' => (string)($ctx['bugun'] ?? date('Y-m-d')), 'tahsilat' => $tah, 'kesinti' => $kes, 'fatura' => siparis_cari_fatura_fiyatlari($pdo, $ids),
        'iskonto_varsayilan' => (float)($ctx['iskonto_varsayilan'] ?? 0.0)]);
    $cari = [];
    foreach ($v['cari'] as $pb => $c) $cari[$pb] = ['faturalanan' => (int)$c['faturalanan'], 'tahsilat' => (int)$c['tahsilat'], 'kesinti' => (int)$c['kesinti'], 'bakiye' => (int)$c['bakiye']];
    return ['cari' => $cari, 'sevkiyat' => count($v['fiyatli']), 'kesildi' => (bool)$v['kesildi'], 'tarih' => $onceki];
}

/**
 * v628 (saf): fiyat farkı OLMAYAN OGL kesintileri (kalite / analiz / hesap düzeltme; siparis_debit_hepsi kayıtları, iptaller zaten yok), belge tarihi
 * [$bas, $bit] aralığında (boş = sınırsız), para birimi başına kuruş. Sevkiyata eşleşip eşleşmediğine bakılmaz: OGL bunları ödemeden düşer.
 * @param list<array<string,mixed>> $notlar  @return array<string,int>
 */
function siparis_cari_diger_kesinti(array $notlar, string $bas, string $bit): array
{
    $t = [];
    foreach ($notlar as $n) {
        if (!is_array($n) || !empty($n['fiyat_farki']) || !empty($n['iptal_at'])) continue;
        $k = (int)($n['amount_kurus'] ?? 0); $tr = (string)($n['tarih'] ?? '');
        if ($k <= 0 || $tr === '' || ($bas !== '' && $tr < $bas) || ($bit !== '' && $tr > $bit)) continue;
        $pb = siparis_cari_pb((string)($n['pb'] ?? ''));
        $t[$pb] = ($t[$pb] ?? 0) + $k;
    }
    ksort($t);
    return $t;
}

/**
 * v628: OGL sevkiyatı kullanıcının göremediği başka bir depoda da var mı? OGL ödemeleri ve kesintileri depoya ayrılmaz → tek deponun satışından
 * TÜM ödemeler düşülürse bakiye yanlış olur; sayfa bu durumda tahsilat/bakiye hesaplamaz. Depo kısıtı yoksa false. Hata → false (fail soft).
 */
function siparis_cari_depo_disi_var(PDO $pdo): bool
{
    [$dsql, $dprm] = depo_sql_column('s.depo', ':xdm');
    if ($dsql === '') return false;
    try {
        $tum = (int)$pdo->query("SELECT COUNT(*) FROM siparis_sevkiyatlar s WHERE s.deleted_at IS NULL AND s.durum <> 'iptal'")->fetchColumn();
        $st = $pdo->prepare("SELECT COUNT(*) FROM siparis_sevkiyatlar s WHERE s.deleted_at IS NULL AND s.durum <> 'iptal'" . $dsql);
        $st->execute($dprm);
        return $tum > (int)$st->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}
