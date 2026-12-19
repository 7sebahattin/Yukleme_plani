<?php
// =========================================================
// config/invoice_core.php — Invoice Hazırla (v647; sayfa invoice_hazirla.php, TEK yazma ucu invoice_kaydet.php)
//   Agronatural/Asya Fresh İngilizce ihracat invoice'u: A4 editör (assets/invoice.js, şablon v5) + `invoices` arşivi.
//   Kayıt = özet sütunlar (arama/liste) + payload_json (editörün collectState() çıktısının TEMİZLENMİŞ hâli).
//   E-fatura (GİB PDF, metin katmanı) → invoice alanları: invoice_efatura_coz(); eşleştirme invoice_efatura_eslestir().
//   Yüklenen PDF DİSKE KAYDEDİLMEZ (sahip kararı v647): yalnız geçici upload dosyası okunur.
// Kurallar:
//   ⚠ Şema YALNIZ migrate.php › "Invoice Arşivi" kartından (invoice_migrate); tablo yokken sayfa kurulum notu basar.
//   ⚠ payload HTML taşır (<br>, <span style="font-size">): KAYITTAN ÖNCE invoice_html_temizle() beyaz listesi (XSS yok).
//   ⚠ BÜYÜK HARF: A4 sayfa içeriği şablon birebir kalsın diye istisna (data-buyuk-harf="hayir", sahip kararı v647);
//     özet/arama sütunları tr_buyuk() / tr_buyuk_ascii() ile büyütülür.
//   ⚠ Yetki: muhasebe_sayfa_islem_can('invoice_hazirla', read|create|edit|delete) — varsayılan kapalı, yönetici açık.
// Include-only: yalnız fonksiyon/sabit bildirir.
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/buyuk_harf.php';
require_once __DIR__ . '/muhasebe_roller.php';
require_once __DIR__ . '/siparis_pdf.php';   // saf PHP PDF metin okuyucu (exec / pdftotext YOK)

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

const INVOICE_SLUG = 'invoice_hazirla';
const INVOICE_MAX_SATIR = 40;
const INVOICE_MAX_ALAN = 4000;          // tek alanın temizlenmiş HTML uzunluğu (karakter)
const INVOICE_MAX_PAYLOAD = 400000;     // bayt
const INVOICE_MAX_PDF = 8 * 1024 * 1024;

// ── YETKİ ───────────────────────────────────────────────────────────────

/** TEK kapı: read (sayfa) · create · edit · delete (Roller › Fatura › Invoice Hazırla; varsayılan kapalı, yönetici her zaman). */
function invoice_can(string $eylem): bool
{
    return muhasebe_sayfa_islem_can(INVOICE_SLUG, $eylem);
}

// ── ŞEMA ────────────────────────────────────────────────────────────────

function invoice_tablolar(): array
{
    return ['invoices' => "CREATE TABLE IF NOT EXISTS `invoices` (
  `id`             INT AUTO_INCREMENT PRIMARY KEY,
  `invoice_number` VARCHAR(40)   NOT NULL DEFAULT '',
  `invoice_date`   DATE          NULL DEFAULT NULL,
  `exporter_name`  VARCHAR(255)  NOT NULL DEFAULT '',
  `buyer_name`     VARCHAR(255)  NOT NULL DEFAULT '',
  `container_no`   VARCHAR(40)   NOT NULL DEFAULT '',
  `parti_no`       VARCHAR(60)   NOT NULL DEFAULT '',
  `grand_total`    DECIMAL(14,2) NOT NULL DEFAULT 0,
  `currency`       VARCHAR(3)    NOT NULL DEFAULT 'USD',
  `payload_json`   LONGTEXT      NOT NULL,
  `created_by`     INT           NULL DEFAULT NULL,
  `updated_by`     INT           NULL DEFAULT NULL,
  `created_at`     DATETIME      NULL DEFAULT NULL,
  `updated_at`     DATETIME      NULL DEFAULT NULL,
  KEY `idx_invoices_no` (`invoice_number`),
  KEY `idx_invoices_tarih` (`invoice_date`),
  KEY `idx_invoices_alici` (`buyer_name`),
  KEY `idx_invoices_konteyner` (`container_no`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"];
}

/** Tablo var mı? (istek içi yalnız olumlu sonuç önbelleklenir.) */
function invoice_hazir(PDO $pdo): bool
{
    static $var = [];
    $k = spl_object_id($pdo);
    if (isset($var[$k])) return true;
    try { $pdo->query('SELECT 1 FROM `invoices` LIMIT 0'); return $var[$k] = true; } catch (PDOException $e) { return false; }
}

/**
 * Yalnız CREATE TABLE IF NOT EXISTS (ALTER/tohum yok); yalnız migrate.php kartından çağrılır.
 * TEST KANCASI: $GLOBALS['_invoice_ddl_calistir'] = fn(PDO,string $ad,string $ddl): void.
 * @return list<array{tablo:string,durum:string,mesaj:string}>
 */
function invoice_migrate(PDO $pdo): array
{
    $rapor = [];
    $kanca = $GLOBALS['_invoice_ddl_calistir'] ?? null;
    foreach (invoice_tablolar() as $ad => $ddl) {
        try { $pdo->query("SELECT 1 FROM `$ad` LIMIT 0"); $rapor[] = ['tablo' => $ad, 'durum' => 'var', 'mesaj' => 'Tablo zaten mevcut.']; continue; } catch (PDOException $e) { /* yok: oluştur */ }
        try {
            if (is_callable($kanca)) $kanca($pdo, $ad, $ddl); else $pdo->exec($ddl);
            $rapor[] = ['tablo' => $ad, 'durum' => 'olusturuldu', 'mesaj' => 'Tablo oluşturuldu.'];
        } catch (PDOException $e) {
            error_log('[invoice_migrate] ' . $ad . ': ' . $e->getMessage());
            $rapor[] = ['tablo' => $ad, 'durum' => 'hata', 'mesaj' => 'Tablo oluşturulamadı (ayrıntı sunucu günlüğünde).'];
        }
    }
    return $rapor;
}

// ── PAYLOAD ŞEKLİ ───────────────────────────────────────────────────────

/** Editördeki data-field anahtarları (beyaz liste; bilinmeyen anahtar kayda girmez). */
function invoice_alan_anahtarlari(): array
{
    return ['title', 'invoiceNumber', 'invoiceDate', 'exporterName', 'exporterAddr1', 'exporterAddr2', 'exporterVat',
        'buyerName', 'buyerAddr1', 'buyerAddr2', 'buyerCity', 'buyerEmail', 'grandTotal', 'containerLabel', 'containerNo', 'harvest', 'hsCode',
        'tradeMark', 'deliveryTerms', 'bankDetails', 'bankAddress', 'branch', 'swiftCode', 'ibanUsd', 'countryOfOrigin', 'notes',
        'footerLine1', 'footerLine2',
        // v667: düzenlenebilir etiketler (başlıklar, sütun adları, anahtar-değer etiketleri)
        'lblInvoiceNumber', 'lblInvoiceDate', 'lblExporter', 'lblBuyer', 'lblAddrExp', 'lblAddrBuy',
        'thNo', 'thPallets', 'thBoxes', 'thPacking', 'thDesc', 'thGross', 'thNet', 'thPrice', 'thTotal', 'lblGrandTotal',
        'lblHarvest', 'lblHsCode', 'lblTradeMark', 'lblDelivery', 'lblBankDetails', 'lblBankAddress', 'lblBranch', 'lblSwift', 'lblIban', 'lblOrigin', 'lblNotes'];
}

/**
 * v667: firma profilleri — editörde "Firma" seçilince üst logo, alt bilgi ve İHRACATÇI bilgileri otomatik yazılır
 * (sonra elle düzenlenebilir). Yeni firma = buraya bir satır + assets/invoice/ altına logo. Anahtar yoksa o alana dokunulmaz; '' = alan temizlenir.
 * @return array<string,array<string,mixed>>
 */
function invoice_firmalar(): array
{
    return [
        'agronatural' => [
            'ad' => 'Agronatural', 'logo' => 'assets/invoice/logo_agronatural.png', 'amblem' => '', 'cubuk' => ['#1f3d1a', '#8a6a3b'],
            'alanlar' => [
                'exporterName' => 'AGRONATURAL TARIM SANAYİ VE TİCARET ANONİM ŞİRKETİ',
                'exporterAddr1' => 'GÖKSU MAH. ALTINOVA BUL.EKİNCİ İŞ MERKEZİ No: İÇ KAPI NO:13 07260',
                'exporterAddr2' => 'Kepez / Antalya / TURKEY',
                'exporterVat' => 'Antalya Kurumlar Vergi Dairesi VAT: 0091880872',
                'tradeMark' => 'AGRONATURAL',
                'bankDetails' => 'TÜRKİYE İŞ BANKASI A.Ş',
                'bankAddress' => 'Merkez Mah. Gödene Caddesi No: 22/13 Kumluca, Antalya, TURKEY',
                'branch' => 'KUMLUCA/ ANTALYA (6290) ŞUBESİ',
                'swiftCode' => 'ISBKTRIS',
                'ibanUsd' => 'TR89 0006 4000 0026 2900 1712 81',
                'footerLine1' => 'GÖKSU MAH. ALTINOVA BUL. EKİNCİ İŞ MERKEZİ İÇ KAPI NO:13 Kepez - Antalya - TURKIYE',
                'footerLine2' => 'Antalya Kurumlar Vergi Dairesi VAT: 0091880872',
            ],
        ],
        'asya' => [
            'ad' => 'Asya Fresh', 'logo' => 'assets/invoice/logo.png', 'amblem' => 'assets/invoice/amblem.png', 'cubuk' => ['#9a0300', '#016700'],
            'alanlar' => [
                'exporterName' => 'ASYA FRESH SEBZE MEYVE NAKLİYAT VE TİC. LTD. ŞTİ.',
                'exporterAddr1' => 'Hançerli Mah. Dervişzade Sk. No: 12 İç Kapı No: 3',
                'exporterAddr2' => 'İlkadım / Samsun / TURKEY',
                'exporterVat' => 'Gaziler Vergi Dairesi VAT: 8330514103',
                'tradeMark' => 'ASYA FRESH',
                'bankDetails' => '', 'bankAddress' => '', 'branch' => '', 'swiftCode' => '', 'ibanUsd' => '',   // boş: Agronatural bankası yanlış firmaya basılmasın; elle girilir
                'footerLine1' => 'HANCERLI MAH. DERVIS ZADE SK. NO:12 IC KAPI NO:3 Ilkadim Distrcit - Samsun City - TURKIYE',
                'footerLine2' => '+90 362 465 54 54&nbsp;&nbsp;&nbsp;|&nbsp;&nbsp;&nbsp;contact@asyafresh.com',
            ],
        ],
    ];
}

/** Ürün satırı hücre anahtarları (editör collectState() ile aynı). */
function invoice_satir_anahtarlari(): array
{
    return ['no', 'pallets', 'boxes', 'packing', 'desc', 'gross', 'net', 'price', 'total'];
}

/**
 * contenteditable HTML'ini beyaz listeyle temizler: yalnız br/b/strong/i/em/u/span/div/p/sub/sup; tek öznitelik `style`
 * ve yalnız font-size/font-weight/font-style/text-decoration/text-align. script/style/iframe/svg… içerikleriyle atılır,
 * diğer etiketler açılır (yalnız metni kalır). Yorumlar atılır. Çıktı her zaman güvenli HTML'dir.
 */
function invoice_html_temizle(mixed $html, int $max = INVOICE_MAX_ALAN): string
{
    $html = is_scalar($html) ? (string)$html : '';
    if ($html === '') return '';
    $html = mb_substr((string)mb_convert_encoding($html, 'UTF-8', 'UTF-8'), 0, $max * 3);
    $html = str_replace("\0", '', $html);
    if (!preg_match('/[<>&"\']/', $html)) return mb_substr($html, 0, $max);
    $doc = new DOMDocument('1.0', 'UTF-8');
    $eski = libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="UTF-8"><div id="invkok">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($eski);
    $kok = $doc->getElementById('invkok');
    if ($kok === null) return mb_substr(htmlspecialchars(strip_tags($html), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), 0, $max);
    $out = invoice_html_dugum($kok, 0);
    return mb_strlen($out) > $max ? mb_substr(htmlspecialchars(invoice_duz_metin($out), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), 0, $max) : $out;
}

/** invoice_html_temizle iç yürüyücü. */
function invoice_html_dugum(DOMNode $n, int $derinlik): string
{
    static $izinli = ['br', 'b', 'strong', 'i', 'em', 'u', 'span', 'div', 'p', 'sub', 'sup'];
    static $at = ['script', 'style', 'iframe', 'object', 'embed', 'template', 'svg', 'math', 'noscript', 'textarea', 'select', 'button', 'input', 'img', 'video', 'audio', 'canvas', 'link', 'meta', 'head', 'title', 'form'];
    $s = '';
    foreach ($n->childNodes as $c) {
        if ($c instanceof DOMText) { $s .= htmlspecialchars($c->nodeValue ?? '', ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8'); continue; }
        if (!$c instanceof DOMElement) continue;                    // yorum, PI, CDATA → at
        $tag = strtolower($c->tagName);
        if (in_array($tag, $at, true)) continue;
        if ($derinlik > 12 || !in_array($tag, $izinli, true)) { $s .= invoice_html_dugum($c, $derinlik + 1); continue; }
        if ($tag === 'br') { $s .= '<br>'; continue; }
        $stil = invoice_stil_temizle((string)$c->getAttribute('style'));
        $s .= '<' . $tag . ($stil !== '' ? ' style="' . htmlspecialchars($stil, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"' : '') . '>'
            . invoice_html_dugum($c, $derinlik + 1) . '</' . $tag . '>';
    }
    return $s;
}

/** style özniteliğinden yalnız güvenli yazı biçimi özellikleri. */
function invoice_stil_temizle(string $stil): string
{
    if ($stil === '') return '';
    $izin = ['font-size', 'font-weight', 'font-style', 'text-decoration', 'text-align'];
    $out = [];
    foreach (explode(';', $stil) as $p) {
        if (!str_contains($p, ':')) continue;
        [$k, $v] = array_map('trim', explode(':', $p, 2));
        $k = strtolower($k);
        if (!in_array($k, $izin, true) || $v === '' || strlen($v) > 40) continue;
        if (!preg_match('/^[a-z0-9.,%\s-]+$/i', $v) || preg_match('/expression|url|javascript/i', $v)) continue;
        $out[] = $k . ': ' . $v;
    }
    return implode('; ', $out) . ($out ? ';' : '');
}

/** HTML → tek satır düz metin (br/div = boşluk; varlıklar çözülür; NBSP = boşluk). */
function invoice_duz_metin(mixed $html): string
{
    $html = is_scalar($html) ? (string)$html : '';
    $t = (string)preg_replace('#<\s*(br|/div|/p)\b[^>]*>#i', ' ', $html);
    $t = html_entity_decode(strip_tags($t), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $t = str_replace(["\u{00A0}", "\u{202F}"], ' ', $t);
    return trim((string)preg_replace('/\s+/u', ' ', $t));
}

/** Editör JS parseNum() ile AYNI kural (ayna): "24.500 KG" → 24500, "$0,44" → 0.44, "$9.900,00" → 9900. Sayı yoksa null. */
function invoice_sayi_coz(string $s): ?float
{
    $c = trim((string)preg_replace('/[^0-9.,-]/', '', $s));
    if ($c === '') return null;
    if (str_contains($c, '.') && str_contains($c, ',')) {
        $c = (string)preg_replace('/\./', '', $c);
        $c = (string)preg_replace('/,/', '.', $c, 1);
    } elseif (str_contains($c, ',')) {
        $c = (string)preg_replace('/,/', '.', $c, 1);
    } elseif (str_contains($c, '.')) {
        $p = explode('.', $c);
        if (count($p) > 1 && strlen((string)end($p)) === 3) $c = str_replace('.', '', $c);
    }
    return preg_match('/^-?(\d+\.?\d*|\.\d+)/', $c, $m) ? (float)$m[0] : null;   // JS parseFloat gibi baştaki sayı
}

/** "$9.900,00" biçimi (editör formatUSD aynası; simge para birimine göre). */
function invoice_para_bicim(float $n, string $simge = '$'): string
{
    return $simge . number_format($n, 2, ',', '.');
}

/** GG.AA.YYYY (ya da GG/AA/YYYY, GG-AA-YYYY, YYYY-AA-GG) → YYYY-AA-GG; geçersizse null. */
function invoice_tarih_coz(string $s): ?string
{
    $s = trim($s);
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m)) [$y, $a, $g] = [(int)$m[1], (int)$m[2], (int)$m[3]];
    elseif (preg_match('/^(\d{1,2})\s*[.\/-]\s*(\d{1,2})\s*[.\/-]\s*(\d{4})$/', $s, $m)) [$g, $a, $y] = [(int)$m[1], (int)$m[2], (int)$m[3]];
    else return null;
    return checkdate($a, $g, $y) && $y >= 2000 && $y <= 2100 ? sprintf('%04d-%02d-%02d', $y, $a, $g) : null;
}

/**
 * İstemciden gelen state'i (fields/rows/bayraklar/partiNo) temizler. Bilinmeyen alan atılır, HTML beyaz listeden geçer.
 * @return array{fields:array<string,string>,rows:list<array<string,string>>,logoVisible:bool,footerVisible:bool,autoCalcEnabled:bool,firma:string,partiNo:string}
 */
function invoice_payload_temizle(array $p): array
{
    $alanlar = [];
    $gelen = is_array($p['fields'] ?? null) ? $p['fields'] : [];
    foreach (invoice_alan_anahtarlari() as $k) {
        if (array_key_exists($k, $gelen)) $alanlar[$k] = invoice_html_temizle($gelen[$k]);
    }
    $satirlar = [];
    foreach (array_slice(is_array($p['rows'] ?? null) ? array_values($p['rows']) : [], 0, INVOICE_MAX_SATIR) as $r) {
        if (!is_array($r)) continue;
        $s = [];
        foreach (invoice_satir_anahtarlari() as $k) $s[$k] = invoice_html_temizle($r[$k] ?? '', 1000);
        $satirlar[] = $s;
    }
    $bool = fn(string $k, bool $v) => array_key_exists($k, $p) ? filter_var($p[$k], FILTER_VALIDATE_BOOLEAN) : $v;
    return [
        'fields' => $alanlar,
        'rows' => $satirlar,
        'logoVisible' => $bool('logoVisible', true),
        'footerVisible' => $bool('footerVisible', true),
        'autoCalcEnabled' => $bool('autoCalcEnabled', true),
        'firma' => array_key_exists((string)($p['firma'] ?? ''), invoice_firmalar()) ? (string)$p['firma'] : '',
        'partiNo' => tr_buyuk(mb_substr(invoice_duz_metin($p['partiNo'] ?? ''), 0, 60)),
    ];
}

/** Genel toplam — editör recalculateTotals() aynası: Oto Hesap açıkken satır net × fiyat (ya da elle toplam); kapalıyken GRAND TOTAL alanı. */
function invoice_toplam_hesapla(array $payload): float
{
    $toplam = 0.0;
    foreach ($payload['rows'] ?? [] as $r) {
        $net = invoice_sayi_coz(invoice_duz_metin($r['net'] ?? ''));
        $fiyat = invoice_sayi_coz(invoice_duz_metin($r['price'] ?? ''));
        if ($net !== null && $fiyat !== null) { $toplam += $net * $fiyat; continue; }
        $elle = invoice_sayi_coz(invoice_duz_metin($r['total'] ?? ''));
        if ($elle !== null) $toplam += $elle;
    }
    if (empty($payload['autoCalcEnabled'])) {
        $g = invoice_sayi_coz(invoice_duz_metin($payload['fields']['grandTotal'] ?? ''));
        if ($g !== null) return round($g, 2);
    }
    return round($toplam, 2);
}

/** Para birimi: GRAND TOTAL / satır toplam simgesinden (varsayılan USD). */
function invoice_para_birimi(array $payload): string
{
    $t = invoice_duz_metin($payload['fields']['grandTotal'] ?? '') . ' ' . invoice_duz_metin($payload['rows'][0]['total'] ?? '');
    if (str_contains($t, '€') || stripos($t, 'EUR') !== false) return 'EUR';
    if (str_contains($t, '£') || stripos($t, 'GBP') !== false) return 'GBP';
    return 'USD';
}

/** payload → arama/liste özet sütunları (BÜYÜK HARF). */
function invoice_ozet(array $payload): array
{
    $f = $payload['fields'] ?? [];
    $d = fn(string $k, int $n) => mb_substr(invoice_duz_metin($f[$k] ?? ''), 0, $n);
    return [
        'invoice_number' => mb_substr(tr_buyuk_ascii($d('invoiceNumber', 40)), 0, 40),
        'invoice_date' => invoice_tarih_coz($d('invoiceDate', 20)),
        'exporter_name' => mb_substr(tr_buyuk($d('exporterName', 255)), 0, 255),
        'buyer_name' => mb_substr(tr_buyuk($d('buyerName', 255)), 0, 255),
        'container_no' => mb_substr(tr_buyuk_ascii($d('containerNo', 40)), 0, 40),
        'parti_no' => mb_substr((string)($payload['partiNo'] ?? ''), 0, 60),
        'grand_total' => invoice_toplam_hesapla($payload),
        'currency' => invoice_para_birimi($payload),
    ];
}

// ── OKUMA ───────────────────────────────────────────────────────────────

/** Tek kayıt (payload çözülmüş + yeniden temizlenmiş) ya da null. */
function invoice_getir(PDO $pdo, int $id): ?array
{
    if ($id <= 0) return null;
    $st = $pdo->prepare('SELECT * FROM `invoices` WHERE id = ?');
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) return null;
    $p = json_decode((string)$r['payload_json'], true);
    $r['payload'] = invoice_payload_temizle(is_array($p) ? $p : []);
    unset($r['payload_json']);
    return $r;
}

/** LIKE için kaçış (! kaçış karakteri). */
function invoice_like(string $s): string
{
    return '%' . strtr($s, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
}

/**
 * Liste + arama (fatura no · alıcı · ihracatçı · konteyner · parti). En yeni tarih / id önce.
 * @return array{satirlar:list<array<string,mixed>>,fazla:bool}
 */
function invoice_liste(PDO $pdo, string $ara = '', int $limit = 300): array
{
    $ara = trim(mb_substr($ara, 0, 80));
    $limit = max(1, min(1000, $limit));
    $sql = 'SELECT i.id, i.invoice_number, i.invoice_date, i.exporter_name, i.buyer_name, i.container_no, i.parti_no, i.grand_total, i.currency,
                   i.created_at, i.updated_at, u.display_name AS kaydeden
            FROM `invoices` i LEFT JOIN users u ON u.id = i.created_by';
    $par = [];
    if ($ara !== '') {
        $kosul = [];
        foreach (array_unique([$ara, tr_buyuk($ara), tr_buyuk_ascii($ara)]) as $v) {
            foreach (['invoice_number', 'buyer_name', 'exporter_name', 'container_no', 'parti_no'] as $k) { $kosul[] = "i.$k LIKE ? ESCAPE '!'"; $par[] = invoice_like($v); }
        }
        $sql .= ' WHERE (' . implode(' OR ', $kosul) . ')';
    }
    $sql .= ' ORDER BY (i.invoice_date IS NULL), i.invoice_date DESC, i.id DESC LIMIT ' . ($limit + 1);
    $st = $pdo->prepare($sql);
    $st->execute($par);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $fazla = count($rows) > $limit;
    return ['satirlar' => array_slice($rows, 0, $limit), 'fazla' => $fazla];
}

/** Liste tarih gösterimi: YYYY-AA-GG → GG.AA.YYYY. */
function invoice_tarih_goster(?string $d): string
{
    return $d && preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $d, $m) ? "$m[3].$m[2].$m[1]" : '';
}

// ── YAZMA ───────────────────────────────────────────────────────────────

/**
 * Kaydet / güncelle. $id > 0 güncelleme. Aynı fatura no başka kayıtta varsa ve $ayniNoOnay yoksa yazmaz (ayni_no döner).
 * $kaynakId: Çoğalt ile açılan kaydın kaynağı · $efatura: e-faturadan dolduruldu (yalnız audit bilgisi).
 * @return array{ok:bool,id?:int,ozet?:array,hata?:string,ayni_no?:int}
 */
function invoice_kaydet(PDO $pdo, array $ham, int $uid, int $id = 0, bool $ayniNoOnay = false, int $kaynakId = 0, bool $efatura = false): array
{
    $payload = invoice_payload_temizle($ham);
    if (!$payload['rows']) return ['ok' => false, 'hata' => 'En az 1 ürün satırı bulunmalıdır.'];
    $json = (string)json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if (strlen($json) > INVOICE_MAX_PAYLOAD) return ['ok' => false, 'hata' => 'Fatura içeriği çok büyük.'];
    $oz = invoice_ozet($payload);
    $eski = null;
    if ($id > 0) {
        $st = $pdo->prepare('SELECT id, invoice_number, invoice_date, buyer_name, container_no, parti_no, grand_total FROM `invoices` WHERE id = ?');
        $st->execute([$id]);
        $eski = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($eski === null) return ['ok' => false, 'hata' => 'Fatura bulunamadı (silinmiş olabilir).'];
    }
    if ($oz['invoice_number'] !== '' && !$ayniNoOnay) {
        $st = $pdo->prepare('SELECT id FROM `invoices` WHERE invoice_number = ? AND id <> ? ORDER BY id DESC LIMIT 1');
        $st->execute([$oz['invoice_number'], $id]);
        $ayni = (int)($st->fetchColumn() ?: 0);
        if ($ayni > 0) return ['ok' => false, 'ayni_no' => $ayni, 'hata' => 'Bu fatura numarası başka bir kayıtta da var (#' . $ayni . ').'];
    }
    $simdi = date('Y-m-d H:i:s');
    $deg = [$oz['invoice_number'], $oz['invoice_date'], $oz['exporter_name'], $oz['buyer_name'], $oz['container_no'], $oz['parti_no'],
        number_format($oz['grand_total'], 2, '.', ''), $oz['currency'], $json];
    if ($id > 0) {
        $pdo->prepare('UPDATE `invoices` SET invoice_number = ?, invoice_date = ?, exporter_name = ?, buyer_name = ?, container_no = ?, parti_no = ?,
                grand_total = ?, currency = ?, payload_json = ?, updated_by = ?, updated_at = ? WHERE id = ?')
            ->execute([...$deg, $uid ?: null, $simdi, $id]);
    } else {
        $pdo->prepare('INSERT INTO `invoices` (invoice_number, invoice_date, exporter_name, buyer_name, container_no, parti_no, grand_total, currency,
                payload_json, created_by, updated_by, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([...$deg, $uid ?: null, $uid ?: null, $simdi, $simdi]);
        $id = (int)$pdo->lastInsertId();
    }
    $yeni = ['invoice_number' => $oz['invoice_number'], 'invoice_date' => $oz['invoice_date'], 'buyer_name' => $oz['buyer_name'],
        'container_no' => $oz['container_no'], 'parti_no' => $oz['parti_no'], 'grand_total' => $oz['grand_total'], 'currency' => $oz['currency'],
        'satir_sayisi' => count($payload['rows'])];
    if ($kaynakId > 0 && $eski === null) $yeni['kopya_kaynak'] = $kaynakId;
    if ($efatura) $yeni['efatura'] = true;
    if ($ayniNoOnay && $oz['invoice_number'] !== '') $yeni['ayni_no_onay'] = true;
    if (function_exists('audit_log_event')) audit_log_event($eski === null ? 'create' : 'update', 'invoice', $id, $eski, $yeni);
    return ['ok' => true, 'id' => $id, 'ozet' => $oz];
}

/** Kalıcı silme (sahip kararı v647: onaylı kalıcı silme). Audit'e özet + içerik yazılır (geri kurulabilsin). */
function invoice_sil(PDO $pdo, int $id, int $uid): array
{
    $st = $pdo->prepare('SELECT * FROM `invoices` WHERE id = ?');
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) return ['ok' => false, 'hata' => 'Fatura bulunamadı (silinmiş olabilir).'];
    $pdo->prepare('DELETE FROM `invoices` WHERE id = ?')->execute([$id]);
    $eski = ['invoice_number' => $r['invoice_number'], 'invoice_date' => $r['invoice_date'], 'buyer_name' => $r['buyer_name'],
        'container_no' => $r['container_no'], 'parti_no' => $r['parti_no'], 'grand_total' => $r['grand_total'], 'currency' => $r['currency']];
    if (strlen((string)$r['payload_json']) <= 60000) $eski['payload_json'] = (string)$r['payload_json'];
    if (function_exists('audit_log_event')) audit_log_event('delete', 'invoice', $id, $eski, null);
    return ['ok' => true, 'id' => $id];
}

// ── E-FATURA (GİB PDF) → INVOICE ────────────────────────────────────────

/** TR sayı metni: "22.500" → 22500, "0,4400" → 0.44, "9.900,00" → 9900, "24500" → 24500. */
function invoice_tr_sayi(string $s): ?float
{
    $s = trim((string)preg_replace('/[^\d.,]/', '', $s), '.,');
    if ($s === '') return null;
    if (str_contains($s, ',')) $s = str_replace(',', '.', str_replace('.', '', $s));
    elseif (preg_match('/^\d{1,3}(\.\d{3})+$/', $s)) $s = str_replace('.', '', $s);
    return is_numeric($s) ? (float)$s : null;
}

/** 24500 → "24.500"; 24500.5 → "24.500,5". */
function invoice_tr_miktar(float $n): string
{
    if (abs($n - round($n)) < 1e-9) return number_format($n, 0, ',', '.');
    return rtrim(rtrim(number_format($n, 3, ',', '.'), '0'), ',');
}

/** Birim fiyat: en az 2, en çok 4 ondalık (0.44 → "0,44"; 0.4425 → "0,4425"). */
function invoice_fiyat_bicim(float $n): string
{
    $s = number_format($n, 4, ',', '.');
    [$t, $o] = explode(',', $s);
    return $t . ',' . str_pad(rtrim($o, '0'), 2, '0');
}

/** ASCII karşılaştırma anahtarı ("AQUA TRADING OFFICE CO." == "Aqua Trading Office Co"). */
function invoice_anahtar(string $s): string
{
    return (string)preg_replace('/[^A-Z0-9]/', '', tr_buyuk_ascii(strtr($s, ['Ş' => 'S', 'ş' => 's', 'Ğ' => 'G', 'ğ' => 'g', 'Ü' => 'U', 'ü' => 'u', 'Ö' => 'O', 'ö' => 'o', 'Ç' => 'C', 'ç' => 'c'])));
}

/** Tabloda başlık hücresi kelimesi mi? (GİB e-fatura kalem tablosu başlık sözlüğü) */
function invoice_ef_baslik_kelimesi(string $metin): bool
{
    static $sozluk = ['SIRA', 'NO', 'MALZEME', 'HIZMET', 'KODU', 'ACIKLAMASI', 'ACIKLAMALAR', 'ACIKLAMA', 'MIKTAR', 'BIRIM', 'FIYAT', 'FIYATI',
        'ISKONTO', 'ARTIRIM', 'ORANI', 'TUTARI', 'TUTAR', 'KDV', 'VERGI', 'VERGILER', 'MUAFIYET', 'SEBEBI', 'TESLIM', 'SARTI', 'ESYA', 'KAP',
        'CINSI', 'ADET', 'BEDEL', 'ODEME', 'YERI', 'GONDERIM', 'SEKLI', 'GTIP', 'IHRACAT', 'DIGER', 'OZEL', 'MATRAH', 'ISTISNA', 'NUMARASI', 'KALEM', '/'];
    $t = trim($metin);
    if ($t === '') return false;
    foreach (preg_split('/[\s]+/u', str_replace('/', ' / ', $t)) ?: [] as $k) {
        if ($k === '') continue;
        $a = $k === '/' ? '/' : invoice_anahtar($k);
        if (!in_array($a, $sozluk, true)) return false;
    }
    return true;
}

/**
 * GİB e-fatura sayfa segmentlerinden (siparis_pdf_oku) invoice alanlarını çıkarır. Belirsizse alan BOŞ kalır (uydurma yok).
 * @param array<int,list<array{x:float,y:float,size:float,text:string}>> $sayfalar
 * @return array{ok:bool,hata?:string,alanlar:array<string,string>,satirlar:list<array<string,?string>>,parti_no:string,para:string,adres_satirlari:list<string>,ihracatci:string,uyarilar:list<string>}
 */
function invoice_efatura_coz(array $sayfalar): array
{
    $sonuc = ['ok' => false, 'alanlar' => [], 'satirlar' => [], 'parti_no' => '', 'para' => '', 'adres_satirlari' => [], 'ihracatci' => '', 'uyarilar' => []];
    $segs = [];
    foreach ($sayfalar as $no => $ss) {
        foreach ($ss as $s) {
            $t = trim((string)preg_replace('/\s+/u', ' ', str_replace("\u{00A0}", ' ', (string)($s['text'] ?? ''))));
            if ($t === '') continue;
            $segs[] = ['x' => (float)$s['x'], 'y' => (float)$s['y'], 'size' => (float)($s['size'] ?? 10), 'text' => $t, 'sayfa' => (int)$no];
        }
        break;   // e-fatura invoice'u: yalnız 1. sayfa (kalem tablosu + toplamlar)
    }
    if (!$segs) { $sonuc['hata'] = 'PDF\'te okunabilir metin yok (taranmış görüntü olabilir).'; return $sonuc; }

    // Yön: bazı PDF'lerde (tarayıcı çıktısı) y aşağı doğru artar. "Sıra" başlığı toplamlardan ÜSTTE olmalı.
    $bul = function (string $re) use (&$segs): ?array { foreach ($segs as $s) if (preg_match($re, $s['text'])) return $s; return null; };
    $sira = $bul('/^S[ıi]ra\b/u');
    $topl = $bul('/Mal\s*\/\s*Hizmet\s*Toplam/u') ?? $bul('/[ÖO]denecek\s*Tutar/u');
    $yon = ($sira && $topl) ? ($topl['y'] > $sira['y'] ? 1.0 : -1.0) : -1.0;
    foreach ($segs as &$s) $s['yd'] = $yon * $s['y'];
    unset($s);
    usort($segs, fn($a, $b) => $a['yd'] <=> $b['yd'] ?: $a['x'] <=> $b['x']);

    // Satırlar (yukarıdan aşağı) → düz metin
    $satirlar = [];
    foreach ($segs as $s) {
        $n = count($satirlar);
        if ($n && abs($satirlar[$n - 1]['yd'] - $s['yd']) <= 2.5) { $satirlar[$n - 1]['segs'][] = $s; continue; }
        $satirlar[] = ['yd' => $s['yd'], 'segs' => [$s]];
    }
    $metinSatir = array_map(fn($l) => implode(' ', array_column($l['segs'], 'text')), $satirlar);
    $metin = implode("\n", $metinSatir);

    $A = [];
    if (preg_match('/Fatura\s*No\s*:?\s*([A-Z0-9]{3}\d{13})\b/u', $metin, $m) || preg_match('/\b([A-Z]{3}20\d{11})\b/', $metin, $m)) $A['invoiceNumber'] = $m[1];
    if (preg_match('/Fatura\s*Tarihi\s*:?\s*(\d{1,2})\s*[-.\/]\s*(\d{1,2})\s*[-.\/]\s*(\d{4})/u', $metin, $m) && checkdate((int)$m[2], (int)$m[1], (int)$m[3])) {
        $A['invoiceDate'] = sprintf('%02d.%02d.%04d', (int)$m[1], (int)$m[2], (int)$m[3]);
        $A['harvest'] = $m[3];
    }
    if (preg_match('/(\d+(?:\s*[-–\/]\s*\d+)?)\s*PART[İI]\b/u', $metin, $m)) $sonuc['parti_no'] = (string)preg_replace('/\s+/', '', str_replace('–', '-', $m[1]));
    if (preg_match('/TESL[İI]M\s*(?:ŞEKL[İI]|SEKLI|ŞARTI)\s*:?\s*([A-Z]{3})\b\s*[-–]?\s*([A-ZÇĞİÖŞÜ]{3,})?/u', $metin, $m)) {
        $A['deliveryTerms'] = trim($m[1] . ' ' . tr_buyuk_ascii($m[2] ?? ''));
    }
    // IBAN (USD): banka tablosundaki "USD TR.." satırı; yoksa açıklamadaki "IBAN: TR.."
    $iban = null;
    if (preg_match('/\bUSD\s+(TR\d{2}(?:\s?\d{4}){5}\s?\d{2})\b/u', $metin, $m) || preg_match('/IBAN\s*(?:No)?\s*:?\s*(TR\d{2}(?:\s?\d{4}){5}\s?\d{2})\b/u', $metin, $m)) $iban = $m[1];
    if ($iban !== null) $A['ibanUsd'] = trim(chunk_split(str_replace(' ', '', $iban), 4, ' '));
    if (preg_match('/Swift\s*(?:code|kodu)?\s*:?\s*([A-Z]{6}[A-Z0-9]{2}(?:[A-Z0-9]{3})?)\b/iu', $metin, $m)) {
        $sw = strtoupper($m[1]);
        $A['swiftCode'] = strlen($sw) === 11 && str_ends_with($sw, 'XXX') ? substr($sw, 0, 8) : $sw;
    }
    // Döviz toplamı (TL karşılığı dışlanır)
    if (preg_match_all('/[ÖO]denecek\s*Tutar\s*:?\s*([\d.,]+)\s*(USD|EUR|GBP)\b/u', $metin, $mm, PREG_SET_ORDER)) {
        $sonuc['para'] = $mm[0][2];
        $t = invoice_tr_sayi($mm[0][1]);
        if ($t !== null) $A['grandTotal'] = invoice_para_bicim($t, ['USD' => '$', 'EUR' => '€', 'GBP' => '£'][$mm[0][2]]);
    }
    // İhracatçı (en üstteki ünvan satırı)
    foreach ($metinSatir as $l) {
        if (preg_match('/\b(ŞİRKETİ|SIRKETI|LİMİTED|LIMITED|LTD|A\.?Ş\.?|ANONİM)\b/u', $l)) { $sonuc['ihracatci'] = trim($l); break; }
        if (preg_match('/^SAYIN\b/u', $l)) break;
    }
    // Alıcı bloğu: "SAYIN" altındaki sol sütun satırları
    $sayin = null;
    foreach ($segs as $s) if (preg_match('/^SAYIN$/u', $s['text'])) { $sayin = $s; break; }
    if ($sayin !== null) {
        $solSinir = $sayin['x'] + 330;
        $blok = [];
        foreach ($satirlar as $l) {
            if ($l['yd'] <= $sayin['yd'] + 1) continue;
            $sol = array_values(array_filter($l['segs'], fn($s) => $s['x'] < $solSinir));
            if (!$sol) continue;
            $t = trim(implode(' ', array_column($sol, 'text')));
            if (preg_match('/^(ETTN|E-?Posta|Vergi\s*Dairesi|VKN|TCKN|Tel|Web)\b/iu', $t)) break;
            if (count($blok) > 12) break;
            if (preg_match('/^Bina\s*No|^Kap[ıi]\s*No|^\d{5}\s*\/\s*$/u', $t)) continue;   // boş adres kalıpları
            $blok[] = $t;
        }
        if ($blok) {
            $A['buyerName'] = tr_buyuk_ascii(array_shift($blok));
            $sonuc['adres_satirlari'] = array_values(array_filter(array_map(fn($x) => tr_buyuk_ascii(trim((string)preg_replace('/\s*\b\d{5}\s*\/\s*/', ' ', $x))), $blok), fn($x) => $x !== ''));
        }
    }

    // Kalem tablosu: başlık kolonları (x kümeleri) → kalem satırları
    if ($sira !== null) $sira['yd'] = $yon * $sira['y'];
    $kalemler = invoice_ef_kalemler($segs, $sira, $topl ? $yon * $topl['y'] : null);
    if (!$kalemler) $sonuc['uyarilar'][] = 'Kalem tablosu okunamadı; ürün satırlarını elle doldurun.';
    $sembol = ['USD' => '$', 'EUR' => '€', 'GBP' => '£'];
    foreach ($kalemler as $i => $k) {
        $r = ['no' => (string)($i + 1), 'pallets' => null, 'boxes' => null, 'packing' => null, 'desc' => null, 'gross' => null, 'net' => null, 'price' => null, 'total' => null];
        // Açıklama: kodu at, parantez içindeki İngilizce ad öncelikli ("TAZE NAR (FRESH POMEGRANATE)" → FRESH POMEGRANATE)
        $mal = trim((string)preg_replace('/^(?:[\w.\-]*\d[\w.\-]*\s+)+/u', '', $k['malzeme'] ?? ''));
        if ($mal !== '') $r['desc'] = preg_match('/\(([^()]*[A-Za-z][^()]*)\)/u', $mal, $m) ? tr_buyuk_ascii(trim($m[1])) : tr_buyuk_ascii($mal);
        if (preg_match('/([\d.,]+)\s*(KG|KGM)?/iu', $k['miktar'] ?? '', $m) && ($n = invoice_tr_sayi($m[1])) !== null) {
            $r['net'] = invoice_tr_miktar($n) . (isset($m[2]) && $m[2] !== '' ? ' KG' : '');
            if (!isset($m[2]) || $m[2] === '') $sonuc['uyarilar'][] = 'Satır ' . ($i + 1) . ': miktar birimi KG değil — NET WEIGHT kontrol edin.';
        }
        $para = $sonuc['para'];
        if (preg_match('/([\d.,]+)\s*(USD|EUR|GBP)?/u', $k['fiyat'] ?? '', $m) && ($n = invoice_tr_sayi($m[1])) !== null) {
            if (!empty($m[2])) $para = $m[2];
            $r['price'] = ($sembol[$para] ?? '$') . invoice_fiyat_bicim($n);
        }
        if (preg_match('/([\d.,]+)\s*(USD|EUR|GBP)?/u', $k['tutar'] ?? '', $m) && ($n = invoice_tr_sayi($m[1])) !== null) $r['total'] = invoice_para_bicim($n, $sembol[$para] ?? '$');
        $ack = (string)($k['aciklama'] ?? '');
        if (preg_match('/BR[ÜU]T\s*:?\s*([\d.,]+)\s*(?:KG|KGM)/iu', $ack, $m) && ($n = invoice_tr_sayi($m[1])) !== null) $r['gross'] = invoice_tr_miktar($n) . ' KG';
        if (preg_match('/([\d.,]+)\s*(P\.?\s*CASES?|PLAST[İI]K\s*KASA|PLASTIC\s*CASES?|CASES?|KOL[İI]|KASA|BOX(?:ES)?|CARTONS?|CTNS?)\b/iu', $ack, $m)
            && ($n = invoice_tr_sayi($m[1])) !== null) {
            $r['boxes'] = invoice_tr_miktar($n);
            $tip = invoice_anahtar($m[2]);
            if (str_starts_with($tip, 'P') || str_contains($tip, 'PLAST')) $r['packing'] = 'PLASTIC<br>CASE';
            elseif (preg_match('/^(KOLI|CARTON|CTN|BOX)/', $tip)) $r['packing'] = 'CARTON<br>BOX';
            elseif (preg_match('/AHSAP|WOOD/', invoice_anahtar($ack))) $r['packing'] = 'WOODEN<br>BOXES';
        }
        if (preg_match('/^\s*(\d{1,4})\s*$/', (string)($k['kap_adet'] ?? ''), $m)) $r['pallets'] = $m[1];
        if ($i === 0) {
            $g = (string)preg_replace('/\D/', '', (string)($k['gtip'] ?? ''));
            if (strlen($g) >= 8) $A['hsCode'] = ltrim(substr($g, 0, 8), '0');
            if (!isset($A['deliveryTerms']) && preg_match('/^([A-Z]{3})\b/', (string)($k['teslim'] ?? ''), $mt)) {
                $yer = preg_match('/\b' . $mt[1] . '\s+([A-ZÇĞİÖŞÜ]{3,})/u', (string)($k['teslim_yeri'] ?? ''), $my) ? ' ' . tr_buyuk_ascii($my[1]) : '';
                $A['deliveryTerms'] = $mt[1] . $yer;
            }
        }
        $sonuc['satirlar'][] = $r;
    }
    if ($sonuc['satirlar'] && !isset($A['grandTotal'])) {
        $t = 0.0;
        foreach ($sonuc['satirlar'] as $r) $t += invoice_sayi_coz((string)$r['total']) ?? 0.0;
        if ($t > 0) $A['grandTotal'] = invoice_para_bicim($t, $sembol[$sonuc['para'] ?: 'USD'] ?? '$');
    }
    if ($sonuc['para'] !== '' && $sonuc['para'] !== 'USD') $sonuc['uyarilar'][] = 'Fatura para birimi ' . $sonuc['para'] . ' — şablon başlığı "PRICE PER KG USD" yazıyor, kontrol edin.';
    if (!isset($A['invoiceNumber'])) $sonuc['uyarilar'][] = 'Fatura numarası bulunamadı.';
    $sonuc['alanlar'] = $A;
    $sonuc['ok'] = isset($A['invoiceNumber']) || $sonuc['satirlar'];
    if (!$sonuc['ok']) $sonuc['hata'] = 'Bu PDF bir e-fatura gibi görünmüyor (fatura no ve kalem tablosu bulunamadı).';
    return $sonuc;
}

/**
 * Kalem tablosunu kolon kolon okur: başlık parçaları x'e göre kümelenir, her küme etiketiyle sınıflanır
 * (sira/malzeme/aciklama/miktar/fiyat/tutar/kap_adet/gtip/teslim/teslim_yeri); kalemler "Sıra" kolonundaki sayılarla ayrılır.
 * @return list<array<string,string>>
 */
function invoice_ef_kalemler(array $segs, ?array $sira, ?float $toplamYd): array
{
    if ($sira === null) return [];
    $ySira = $sira['yd'];
    $baslik = array_values(array_filter($segs, fn($s) => abs($s['yd'] - $ySira) <= 60 && invoice_ef_baslik_kelimesi($s['text'])));
    if (count($baslik) < 4) return [];
    $ust = max(array_column($baslik, 'yd')) + 0.5;
    $alt = $toplamYd !== null && $toplamYd > $ust ? $toplamYd - 0.5 : $ust + 400;
    usort($baslik, fn($a, $b) => $a['x'] <=> $b['x']);
    $kume = [];   // zincir kümeleme: kümenin SAĞ ucuna göre (çok satırlı başlık parçaları kayık başlar)
    foreach ($baslik as $s) {
        $n = count($kume);
        if ($n && $s['x'] - $kume[$n - 1]['max'] <= 12) { $kume[$n - 1]['segs'][] = $s; $kume[$n - 1]['max'] = max($kume[$n - 1]['max'], $s['x']); continue; }
        $kume[] = ['min' => $s['x'], 'max' => $s['x'], 'segs' => [$s]];
    }
    foreach ($kume as &$k) {
        usort($k['segs'], fn($a, $b) => $a['yd'] <=> $b['yd'] ?: $a['x'] <=> $b['x']);
        $et = implode(' ', array_column($k['segs'], 'text'));
        $k['tur'] = match (true) {
            (bool)preg_match('/S[ıi]ra/u', $et) => 'sira',
            (bool)preg_match('/Hizmet\s*Tutar|Malzeme.*Tutar/u', $et) => 'tutar',
            (bool)preg_match('/Açıklaması|Kodu/u', $et) => 'malzeme',
            (bool)preg_match('/Açıklamalar/u', $et) => 'aciklama',
            (bool)preg_match('/Miktar/u', $et) => 'miktar',
            (bool)preg_match('/Fiyat/u', $et) => 'fiyat',
            (bool)preg_match('/Adet/u', $et) => 'kap_adet',
            (bool)preg_match('/GT[İI]P/u', $et) => 'gtip',
            (bool)preg_match('/Yeri/u', $et) => 'teslim_yeri',
            (bool)preg_match('/Şartı/u', $et) => 'teslim',
            default => 'diger',
        };
    }
    unset($k);
    $govde = array_values(array_filter($segs, fn($s) => $s['yd'] > $ust && $s['yd'] < $alt));
    if (!$govde) return [];
    $kolon = function (array $s) use ($kume): int {
        $en = 0; $enD = INF;
        foreach ($kume as $i => $k) {
            $d = $s['x'] < $k['min'] ? $k['min'] - $s['x'] : ($s['x'] > $k['max'] ? $s['x'] - $k['max'] : 0);
            if ($d < $enD) { $enD = $d; $en = $i; }
        }
        return $en;
    };
    $siraKume = array_search('sira', array_column($kume, 'tur'), true);
    $noYd = [];
    foreach ($govde as $s) if ($siraKume !== false && $kolon($s) === $siraKume && preg_match('/^\d{1,3}$/', $s['text'])) $noYd[] = $s['yd'];
    sort($noYd);
    if (!$noYd) $noYd = [($ust + min($alt, $ust + 80)) / 2];
    $kalemler = [];
    foreach ($noYd as $i => $y) {
        $bas = $i === 0 ? $ust : ($noYd[$i - 1] + $y) / 2;
        $son = $i === count($noYd) - 1 ? $alt : ($y + $noYd[$i + 1]) / 2;
        $hucre = [];
        foreach ($govde as $s) {
            if ($s['yd'] < $bas || $s['yd'] >= $son) continue;
            $tur = $kume[$kolon($s)]['tur'];
            if ($tur === 'diger' || $tur === 'sira') continue;
            $hucre[$tur][] = $s;
        }
        $k = [];
        foreach ($hucre as $tur => $ss) {
            usort($ss, fn($a, $b) => $a['yd'] <=> $b['yd'] ?: $a['x'] <=> $b['x']);
            $k[$tur] = trim(implode(' ', array_column($ss, 'text')));
        }
        $kalemler[] = $k;
    }
    return $kalemler;
}

/** Yüklenen (geçici) PDF dosyasını okur; dosya DİSKE KAYDEDİLMEZ. */
function invoice_efatura_oku(string $yol): array
{
    try {
        $o = siparis_pdf_oku($yol);
    } catch (Throwable $e) {
        $m = $e->getMessage();
        return ['ok' => false, 'hata' => str_contains($m, 'encrypted') ? 'Şifreli PDF okunamıyor.' : (str_contains($m, 'not a PDF') ? 'Dosya PDF değil.' : 'PDF okunamadı.'),
            'alanlar' => [], 'satirlar' => [], 'parti_no' => '', 'para' => '', 'adres_satirlari' => [], 'ihracatci' => '', 'uyarilar' => []];
    }
    return invoice_efatura_coz($o['pages'] ?? []);
}

/**
 * Eşleştirme: aynı fatura no kayıtlı mı (mevcut) + aynı alıcının (yoksa aynı ihracatçının) son faturası (şablon: adres, e-posta,
 * banka, notlar, ambalaj, görünüm bayrakları buradan gelir; e-faturadaki adres düzensiz olduğu için).
 * @return array{mevcut:?array,sablon:?array}
 */
function invoice_efatura_eslestir(PDO $pdo, array $coz): array
{
    $out = ['mevcut' => null, 'sablon' => null];
    $no = (string)($coz['alanlar']['invoiceNumber'] ?? '');
    if ($no !== '') {
        $st = $pdo->prepare('SELECT id FROM `invoices` WHERE invoice_number = ? ORDER BY id DESC LIMIT 1');
        $st->execute([$no]);
        $id = (int)($st->fetchColumn() ?: 0);
        if ($id > 0 && ($r = invoice_getir($pdo, $id))) {
            $out['mevcut'] = ['id' => $id, 'invoice_number' => $r['invoice_number'], 'invoice_date' => invoice_tarih_goster($r['invoice_date']),
                'buyer_name' => $r['buyer_name'], 'payload' => $r['payload']];
        }
    }
    $alici = invoice_anahtar((string)($coz['alanlar']['buyerName'] ?? ''));
    $ihr = invoice_anahtar((string)($coz['ihracatci'] ?? ''));
    $adaylar = $pdo->query('SELECT id, buyer_name, exporter_name FROM `invoices` ORDER BY id DESC LIMIT 400')->fetchAll(PDO::FETCH_ASSOC);
    $benzer = function (string $a, string $b): bool {
        if ($a === '' || $b === '') return false;
        if ($a === $b) return true;
        $k = min(strlen($a), strlen($b));
        return $k >= 8 && (str_starts_with($a, $b) || str_starts_with($b, $a));
    };
    $secilen = null; $neden = '';
    foreach ($adaylar as $c) if ($benzer($alici, invoice_anahtar((string)$c['buyer_name']))) { $secilen = (int)$c['id']; $neden = 'alici'; break; }
    if ($secilen === null) foreach ($adaylar as $c) if ($benzer($ihr, invoice_anahtar((string)$c['exporter_name']))) { $secilen = (int)$c['id']; $neden = 'ihracatci'; break; }
    if ($secilen !== null && ($r = invoice_getir($pdo, $secilen))) {
        $out['sablon'] = ['id' => $secilen, 'neden' => $neden, 'invoice_number' => $r['invoice_number'], 'buyer_name' => $r['buyer_name'], 'payload' => $r['payload']];
    }
    return $out;
}

// ── SAYFA YARDIMCILARI ──────────────────────────────────────────────────

function invoice_assets(): void
{
    $kok = dirname(__DIR__) . '/assets/';
    echo '<link rel="stylesheet" href="assets/invoice.css?v=' . (int)@filemtime($kok . 'invoice.css') . '">' . "\n";
}

function invoice_scripts(): void
{
    echo '<script src="assets/invoice.js?v=' . (int)@filemtime(dirname(__DIR__) . '/assets/invoice.js') . '"></script>' . "\n";
}

/** <script type=application/json> içine güvenli JSON. */
function invoice_json_gom(array $v): string
{
    return (string)json_encode($v, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE);
}
