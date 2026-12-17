<?php
// =========================================================
// isci_takip_yazdir.php — Salt Okunur Yazdırma Sayfası (İşçi Takip)
//
// GET-only. Desteklenen tipler (?tip=...):
//   cari    — A4 dikey işçi cari dökümü (devir, hareketler, imza)
//   hakedis — A4 yatay hakediş özeti tablosu
//   puantaj — A4 yatay 31 günlük aylık puantaj çizelgesi
//   rapor   — A4 dikey/yatay (otomatik print_orientation) 6 rapor sekmesi
// =========================================================
declare(strict_types=1);

if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Yalnızca GET istekleri kabul edilir.';
    exit;
}

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/print_helpers.php';
require_once __DIR__ . '/config/isci_takip_core.php';

$authUser = require_isci_takip('read');

$pdo = db();
$hazir = isci_takip_sayfa_hazir_mi($pdo);
$ownerBilgi = isci_takip_owner_coz($pdo);
$ownerUid = (int)$ownerBilgi['owner_uid'];
$tumYetki = !empty($ownerBilgi['tum_yetki']);
$cavusAd = (string)($ownerBilgi['owner_ad'] ?? '');

$tip = trim((string)($_GET['tip'] ?? ''));
if (!in_array($tip, ['cari', 'hakedis', 'puantaj', 'rapor'], true)) {
    http_response_code(400);
    render_print_page_start('Yazdırma Hatası', 'account', 'summary', 'portrait', ['print_pdks.css']);
    echo '<div class="print-sheet">';
    echo '<div class="pr-actions no-print"><a href="isci_takip.php" class="pr-btn">← İşçi Takip</a></div>';
    echo render_print_header_html('YAZDIRMA HATASI', 'Geçersiz yazdırma türü.', 'Yazdırma: ' . date('d.m.Y H:i'));
    echo '<p>Geçerli bir yazdırma tipi belirtilmelidir (cari, hakedis, puantaj, rapor).</p>';
    echo '</div>';
    render_print_page_end();
    exit;
}

$autoPrint = !empty($_GET['autoprint']);
$cavusParam = ($tumYetki && $ownerUid > 0) ? ['cavus_uid' => (string)$ownerUid] : [];
$urlYap = static function (string $dosya, array $p = []) use ($cavusParam): string {
    $q = array_filter(array_merge($p, $cavusParam), static fn($v): bool => $v !== null && $v !== '' && $v !== []);
    $qs = http_build_query($q);
    return $qs !== '' ? ($dosya . '?' . $qs) : $dosya;
};

if (!$hazir) {
    render_print_page_start('İşçi Takip — Yazdır', 'account', 'summary', 'portrait', ['print_pdks.css']);
    echo '<div class="print-sheet">';
    echo '<div class="pr-actions no-print"><a href="isci_takip.php" class="pr-btn">← İşçi Takip</a></div>';
    echo render_print_header_html('İŞÇİ TAKİP YAZDIRMA', 'Kurulum bekleniyor', 'Yazdırma: ' . date('d.m.Y H:i'));
    echo '<p>İşçi Takip tabloları henüz kurulmamış.</p>';
    echo '</div>';
    render_print_page_end();
    exit;
}

$ortakStil = <<<'CSS'
<style>
.it-yz-kunye {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 6px 14px;
    margin: 10px 0 12px;
    padding: 8px 10px;
    border: 1px solid var(--pr-line);
    border-radius: 5px;
    background: #fafbfd;
    font-size: .78rem;
}
.it-yz-kunye-oge { display: flex; flex-direction: column; min-width: 0; }
.it-yz-kunye-etiket { font-size: .64rem; text-transform: uppercase; letter-spacing: .4px; color: var(--pr-muted); font-weight: 700; }
.it-yz-kunye-deger { font-weight: 700; color: var(--pr-ink); overflow-wrap: anywhere; }
.it-yz-imzalar {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 36px;
    margin-top: 26px;
    padding-top: 10px;
}
.it-yz-imza-kutu { text-align: center; font-size: .8rem; color: var(--pr-ink); }
.it-yz-imza-cizgi { border-top: 1px solid #334155; margin-top: 38px; padding-top: 5px; font-weight: 700; }
.it-yz-imza-alt { font-size: .72rem; color: var(--pr-muted); margin-top: 2px; }
.it-yz-lejant { font-size: .76rem; color: var(--pr-muted); margin: 6px 0 8px; }
table.it-yz-pnt { width: 100%; border-collapse: collapse; table-layout: fixed; font-size: 6.7pt; color: var(--pr-ink); }
table.it-yz-pnt th, table.it-yz-pnt td { border: 1px solid #94a3b8; padding: 2px 1px; text-align: center; vertical-align: middle; overflow: hidden; }
table.it-yz-pnt thead { display: table-header-group; }
table.it-yz-pnt tfoot { display: table-row-group; }
table.it-yz-pnt tr { break-inside: avoid; page-break-inside: avoid; }
table.it-yz-pnt thead th { background: var(--pr-head-bg); font-weight: 700; line-height: 1.1; }
table.it-yz-pnt .it-yz-isim { width: 35mm; text-align: left; padding: 2px 4px; white-space: nowrap; text-overflow: ellipsis; }
table.it-yz-pnt .it-yz-oz { width: 9mm; font-weight: 700; font-variant-numeric: tabular-nums; }
table.it-yz-pnt .it-yz-tutar { width: 17mm; text-align: right; padding-right: 3px; font-weight: 700; font-variant-numeric: tabular-nums; }
table.it-yz-pnt .it-yz-gk { display: block; font-size: 5pt; font-weight: 400; color: var(--pr-muted); }
table.it-yz-pnt .it-yz-hs { background: #e5e8ed; }
table.it-yz-pnt .it-yz-kod { font-weight: 800; font-size: 6.3pt; }
table.it-yz-pnt .it-yz-tam { background: #dcf3e3; }
table.it-yz-pnt .it-yz-yarim { background: #fef3c7; }
table.it-yz-pnt .it-yz-cift { background: #dbeafe; }
table.it-yz-pnt .it-yz-fazla { background: #f1f5f9; }
table.it-yz-pnt tfoot td, table.it-yz-pnt tfoot th { background: var(--pr-total-bg); font-weight: 800; }
@media print {
    .it-yz-kunye, table.it-yz-pnt .it-yz-hs, table.it-yz-pnt .it-yz-tam, table.it-yz-pnt .it-yz-yarim,
    table.it-yz-pnt .it-yz-cift, table.it-yz-pnt .it-yz-fazla, table.it-yz-pnt tfoot td,
    table.it-yz-pnt tfoot th { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
}
</style>
CSS;

// ═════════════════════════════════════════════════════════════
// 1. CARİ DÖKÜM (A4 DİKEY)
// ═════════════════════════════════════════════════════════════
if ($tip === 'cari') {
    $isciId = max(0, (int)($_GET['isci_id'] ?? 0));
    $basParam = trim((string)($_GET['baslangic'] ?? ''));
    $bitParam = trim((string)($_GET['bitis'] ?? ''));
    $bas = it_tarih_gecerli($basParam) ? $basParam : null;
    $bit = it_tarih_gecerli($bitParam) ? $bitParam : null;
    if ($bas !== null && $bit !== null && $bas > $bit) {
        [$bas, $bit] = [$bit, $bas];
    }

    $dokum = $isciId > 0 ? it_cari_dokum($pdo, $ownerUid, $isciId, $bas, $bit) : null;
    $geriUrl = $urlYap('isci_takip_cari.php', [
        'isci_id'   => $isciId > 0 ? (string)$isciId : null,
        'baslangic' => $bas,
        'bitis'     => $bit,
    ]);

    render_print_page_start('İşçi Cari Dökümü', 'account', 'detail', 'portrait', ['print_pdks.css']);
    echo $ortakStil;
    ?>
    <div class="print-sheet">
        <div class="pr-actions no-print">
            <button type="button" onclick="window.print()" class="pr-btn pr-btn-primary">🖨️ Yazdır</button>
            <a href="<?= h($geriUrl) ?>" class="pr-btn">← Cariye Dön</a>
        </div>
        <?php if ($dokum === null): ?>
            <?= render_print_header_html('İŞÇİ CARİ DÖKÜMÜ', 'İşçi bulunamadı', 'Yazdırma: ' . date('d.m.Y H:i')) ?>
            <p>Seçilen işçi bulunamadı veya bu çavuş kapsamına ait değil.</p>
        <?php else:
            $w = $dokum['isci'];
            $oz = $dokum['ozet'];
            $hareketler = $dokum['hareketler'];
            $donemMetin = ($bas !== null || $bit !== null)
                ? (($bas !== null ? fmt_date($bas) : 'Başlangıç') . ' – ' . ($bit !== null ? fmt_date($bit) : 'Bugün'))
                : 'Tüm Zamanlar';
        ?>
            <?= render_print_header_html(
                'İŞÇİ CARİ DÖKÜMÜ',
                $w['ad_soyad'] . (!empty($w['isci_tipi_ad']) ? ' (' . $w['isci_tipi_ad'] . ')' : '') . ' · Dönem: ' . $donemMetin,
                'Çavuş: ' . ($cavusAd !== '' ? $cavusAd : '—') . ' · Yazdırma: ' . date('d.m.Y H:i')
            ) ?>

            <div class="it-yz-kunye">
                <div class="it-yz-kunye-oge">
                    <span class="it-yz-kunye-etiket">İşçi</span>
                    <span class="it-yz-kunye-deger"><?= h($w['ad_soyad']) ?></span>
                </div>
                <?php if (!empty($w['isci_tipi_ad'])): ?>
                <div class="it-yz-kunye-oge">
                    <span class="it-yz-kunye-etiket">İşçi Tipi</span>
                    <span class="it-yz-kunye-deger"><span class="pr-tag"><?= h($w['isci_tipi_ad']) ?></span></span>
                </div>
                <?php endif; ?>
                <div class="it-yz-kunye-oge">
                    <span class="it-yz-kunye-etiket">Kimlik</span>
                    <span class="it-yz-kunye-deger"><?= h(it_kimlik_goster($w, false)) ?></span>
                </div>
                <div class="it-yz-kunye-oge">
                    <span class="it-yz-kunye-etiket">Telefon</span>
                    <span class="it-yz-kunye-deger"><?= h($w['telefon']) ?></span>
                </div>
                <div class="it-yz-kunye-oge">
                    <span class="it-yz-kunye-etiket">Çavuş</span>
                    <span class="it-yz-kunye-deger"><?= h($cavusAd !== '' ? $cavusAd : '—') ?></span>
                </div>
                <div class="it-yz-kunye-oge">
                    <span class="it-yz-kunye-etiket">Medeni / Eğitim</span>
                    <span class="it-yz-kunye-deger"><?= h($w['medeni_durum'] . ' · ' . $w['egitim_durum']) ?></span>
                </div>
                <div class="it-yz-kunye-oge">
                    <span class="it-yz-kunye-etiket">Mesai Özeti</span>
                    <span class="it-yz-kunye-deger">X:<?= (int)$oz['tam_gun'] ?> · Y:<?= (int)$oz['yarim_gun'] ?> · Ç:<?= (int)$oz['cift_gun'] ?> · F:<?= (int)$oz['fazla_saat'] ?>sa</span>
                </div>
            </div>

            <div class="print-summary-row">
                <div class="print-summary-box">
                    <span class="psb-label">Devir</span>
                    <span class="psb-value"><?= h(it_para_fmt((float)$oz['devir'])) ?></span>
                </div>
                <div class="print-summary-box">
                    <span class="psb-label">Dönem Hakediş</span>
                    <span class="psb-value"><?= h(it_para_fmt((float)$oz['donem_hakedis'])) ?></span>
                </div>
                <div class="print-summary-box">
                    <span class="psb-label">Dönem Ödeme</span>
                    <span class="psb-value"><?= h(it_para_fmt((float)$oz['donem_odeme'])) ?></span>
                </div>
                <div class="print-summary-box<?= (float)$oz['kalan_alacak'] > 0 ? ' psb-warn' : ' psb-ok' ?>">
                    <span class="psb-label">Kalan Alacak</span>
                    <span class="psb-value"><?= h(it_para_fmt((float)$oz['kalan_alacak'])) ?></span>
                </div>
            </div>

            <h3 class="pr-section">Kronolojik Hareket Dökümü</h3>
            <table class="print-table">
                <thead>
                <tr>
                    <th>Tarih</th>
                    <th>Tür / Kod</th>
                    <th>Açıklama</th>
                    <th class="num">Hakediş</th>
                    <th class="num">Ödeme</th>
                    <th class="num">Bakiye</th>
                </tr>
                </thead>
                <tbody>
                <?php if ($bas !== null || abs((float)$dokum['devir_bakiye']) >= 0.005): ?>
                <tr>
                    <td><?= $bas !== null ? h(fmt_date($bas)) : '—' ?></td>
                    <td>Devir</td>
                    <td>Dönem öncesi devreden bakiye</td>
                    <td class="num">—</td>
                    <td class="num">—</td>
                    <td class="num"><?= h(it_para_fmt((float)$dokum['devir_bakiye'])) ?></td>
                </tr>
                <?php endif; ?>
                <?php foreach ($hareketler as $hr): ?>
                <tr>
                    <td><?= h(fmt_date((string)$hr['tarih'])) ?></td>
                    <td><?= $hr['tip'] === 'mesai' ? 'Mesai' : 'Ödeme' ?> (<?= h($hr['kod']) ?>)</td>
                    <td><?= h($hr['aciklama']) ?><?= !empty($hr['ucret_eksik']) ? ' [Ücret Eksik]' : '' ?></td>
                    <td class="num"><?= (float)$hr['hakedis'] > 0 ? h(it_para_fmt((float)$hr['hakedis'])) : '—' ?></td>
                    <td class="num"><?= (float)$hr['odeme'] > 0 ? h(it_para_fmt((float)$hr['odeme'])) : '—' ?></td>
                    <td class="num"><?= h(it_para_fmt((float)$hr['bakiye'])) ?></td>
                </tr>
                <?php endforeach; ?>
                <?php if ($hareketler === []): ?>
                <tr><td colspan="6" class="pr-empty">Seçilen dönemde mesai veya ödeme hareketi bulunamadı.</td></tr>
                <?php endif; ?>
                </tbody>
                <tfoot>
                <tr>
                    <td colspan="3">TOPLAM</td>
                    <td class="num"><?= h(it_para_fmt((float)$oz['donem_hakedis'])) ?></td>
                    <td class="num"><?= h(it_para_fmt((float)$oz['donem_odeme'])) ?></td>
                    <td class="num"><?= h(it_para_fmt((float)$oz['kalan_alacak'])) ?></td>
                </tr>
                </tfoot>
            </table>

            <?php if ((int)$oz['ucret_eksik_gun'] > 0): ?>
            <p class="pr-note">Not: <?= (int)$oz['ucret_eksik_gun'] ?> mesai gününde geçerli ücret tanımı bulunmadığı için hakediş tutarı 0,00 ₺ olarak hesaplanmıştır.</p>
            <?php endif; ?>

            <div class="it-yz-imzalar print-no-break">
                <div class="it-yz-imza-kutu">
                    <div class="it-yz-imza-cizgi">Çavuş İmza</div>
                    <div class="it-yz-imza-alt"><?= h($cavusAd !== '' ? $cavusAd : '—') ?></div>
                </div>
                <div class="it-yz-imza-kutu">
                    <div class="it-yz-imza-cizgi">İşçi İmza</div>
                    <div class="it-yz-imza-alt"><?= h($w['ad_soyad']) ?></div>
                </div>
            </div>
        <?php endif; ?>
    </div>
    <?php
    render_print_page_end($autoPrint);
    exit;
}

// ═════════════════════════════════════════════════════════════
// 2. HAKEDİŞ LİSTESİ (A4 YATAY)
// ═════════════════════════════════════════════════════════════
if ($tip === 'hakedis') {
    $tumZaman = !empty($_GET['tum_zaman']);
    $basParam = trim((string)($_GET['baslangic'] ?? ''));
    $bitParam = trim((string)($_GET['bitis'] ?? ''));
    $bas = (!$tumZaman && it_tarih_gecerli($basParam)) ? $basParam : null;
    $bit = (!$tumZaman && it_tarih_gecerli($bitParam)) ? $bitParam : null;
    if ($bas !== null && $bit !== null && $bas > $bit) {
        [$bas, $bit] = [$bit, $bas];
    }
    $q = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 80);
    $pasif = !empty($_GET['pasif']);

    $sonuc = it_hakedis_ozet($pdo, $ownerUid, $bas, $bit, [
        'q'     => $q,
        'aktif' => $pasif ? 'tumu' : '1',
    ]);
    $isciler = $sonuc['isciler'];
    $top = $sonuc['toplamlar'];
    $donemMetin = ($bas !== null || $bit !== null)
        ? (($bas !== null ? fmt_date($bas) : 'Başlangıç') . ' – ' . ($bit !== null ? fmt_date($bit) : 'Bugün'))
        : 'Tüm Zamanlar';

    $geriUrl = $urlYap('isci_takip_hakedis.php', [
        'tum_zaman' => $tumZaman ? '1' : null,
        'baslangic' => $bas,
        'bitis'     => $bit,
        'q'         => $q !== '' ? $q : null,
        'pasif'     => $pasif ? '1' : null,
    ]);

    render_print_page_start('İşçi Hakediş Özeti', 'account', 'summary', 'landscape', ['print_pdks.css']);
    echo $ortakStil;
    ?>
    <div class="print-sheet" style="max-width:none">
        <div class="pr-actions no-print">
            <button type="button" onclick="window.print()" class="pr-btn pr-btn-primary">🖨️ Yazdır</button>
            <a href="<?= h($geriUrl) ?>" class="pr-btn">← Hakedişlere Dön</a>
        </div>

        <?= render_print_header_html(
            'İŞÇİ HAKEDİŞ ÖZETİ',
            'Dönem: ' . $donemMetin . ($q !== '' ? ' · Arama: ' . $q : '') . ($pasif ? ' · Pasifler dahil' : ''),
            'Çavuş: ' . ($cavusAd !== '' ? $cavusAd : '—') . ' · Yazdırma: ' . date('d.m.Y H:i')
        ) ?>

        <div class="print-summary-row">
            <div class="print-summary-box"><span class="psb-label">İşçi Sayısı</span><span class="psb-value"><?= (int)$top['isci_say'] ?></span></div>
            <div class="print-summary-box"><span class="psb-label">Tam (X) / Yarım (Y) / Çift (Ç)</span><span class="psb-value"><?= (int)$top['tam'] ?> / <?= (int)$top['yarim'] ?> / <?= (int)$top['cift'] ?></span></div>
            <div class="print-summary-box"><span class="psb-label">Fazla Mesai</span><span class="psb-value"><?= (int)$top['fazla_saat'] ?> sa</span></div>
            <div class="print-summary-box"><span class="psb-label">Dönem Hakediş</span><span class="psb-value"><?= h(it_para_fmt((float)$top['donem_hakedis'])) ?></span></div>
            <div class="print-summary-box"><span class="psb-label">Dönem Ödeme</span><span class="psb-value"><?= h(it_para_fmt((float)$top['donem_odeme'])) ?></span></div>
            <div class="print-summary-box<?= (float)$top['genel_kalan_alacak'] > 0 ? ' psb-warn' : ' psb-ok' ?>"><span class="psb-label">Genel Kalan Alacak</span><span class="psb-value"><?= h(it_para_fmt((float)$top['genel_kalan_alacak'])) ?></span></div>
        </div>

        <h3 class="pr-section">İşçi Bazlı Hakediş Tablosu</h3>
        <table class="print-table">
            <thead>
            <tr>
                <th>İşçi</th>
                <th>Durum</th>
                <th class="num">X</th>
                <th class="num">Y</th>
                <th class="num">Ç</th>
                <th class="num">F (sa)</th>
                <th class="num">Gün Hakediş</th>
                <th class="num">Fazla Hakediş</th>
                <th class="num">Dönem Hakediş</th>
                <th class="num">Dönem Ödeme</th>
                <th class="num">Dönem Net</th>
                <th class="num">Genel Kalan</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($isciler as $w): ?>
            <tr>
                <td><?= h($w['ad_soyad']) ?><?php if (!empty($w['isci_tipi_ad'])): ?> <span class="pr-tag"><?= h($w['isci_tipi_ad']) ?></span><?php endif; ?></td>
                <td><?= ((int)$w['aktif'] === 1) ? 'Aktif' : 'Pasif' ?></td>
                <td class="num"><?= (int)$w['tam'] ?></td>
                <td class="num"><?= (int)$w['yarim'] ?></td>
                <td class="num"><?= (int)$w['cift'] ?></td>
                <td class="num"><?= (int)$w['fazla_saat'] ?></td>
                <td class="num"><?= h(it_para_fmt((float)$w['gun_hakedis'])) ?></td>
                <td class="num"><?= h(it_para_fmt((float)$w['fazla_hakedis'])) ?></td>
                <td class="num"><?= h(it_para_fmt((float)$w['toplam_hakedis'])) ?></td>
                <td class="num"><?= h(it_para_fmt((float)$w['donem_odeme'])) ?></td>
                <td class="num"><?= h(it_para_fmt((float)$w['donem_net'])) ?></td>
                <td class="num"><?= h(it_para_fmt((float)$w['genel_kalan_alacak'])) ?></td>
            </tr>
            <?php endforeach; ?>
            <?php if ($isciler === []): ?>
            <tr><td colspan="12" class="pr-empty">Listelenecek işçi bulunamadı.</td></tr>
            <?php endif; ?>
            </tbody>
            <?php if ($isciler !== []): ?>
            <tfoot>
            <tr>
                <td colspan="2">TOPLAM (<?= count($isciler) ?> işçi)</td>
                <td class="num"><?= (int)$top['tam'] ?></td>
                <td class="num"><?= (int)$top['yarim'] ?></td>
                <td class="num"><?= (int)$top['cift'] ?></td>
                <td class="num"><?= (int)$top['fazla_saat'] ?></td>
                <td class="num"><?= h(it_para_fmt((float)$top['gun_hakedis'])) ?></td>
                <td class="num"><?= h(it_para_fmt((float)$top['fazla_hakedis'])) ?></td>
                <td class="num"><?= h(it_para_fmt((float)$top['toplam_hakedis'])) ?></td>
                <td class="num"><?= h(it_para_fmt((float)$top['donem_odeme'])) ?></td>
                <td class="num"><?= h(it_para_fmt((float)$top['donem_net'])) ?></td>
                <td class="num"><?= h(it_para_fmt((float)$top['genel_kalan_alacak'])) ?></td>
            </tr>
            </tfoot>
            <?php endif; ?>
        </table>
    </div>
    <?php
    render_print_page_end($autoPrint);
    exit;
}

// ═════════════════════════════════════════════════════════════
// 3. AYLIK PUANTAJ ÇİZELGESİ (A4 YATAY)
// ═════════════════════════════════════════════════════════════
if ($tip === 'puantaj') {
    $ay = trim((string)($_GET['ay'] ?? ''));
    if (!preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $ay, $ayM) || (int)$ayM[1] < 2000 || (int)$ayM[1] > 2100) {
        $ay = date('Y-m');
    }
    $q = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 80);
    $pasif = !empty($_GET['pasif']);

    $tablo = it_puantaj_aylik($pdo, $ownerUid, $ay, $q, $pasif);
    $gunKisa = [1 => 'Pt', 2 => 'Sa', 3 => 'Ça', 4 => 'Pe', 5 => 'Cu', 6 => 'Ct', 7 => 'Pz'];
    $gunler = $tablo['gunler'];
    $satirlar = $tablo['satirlar'];
    $genel = $tablo['genel'];
    $geriUrl = $urlYap('isci_takip_puantaj.php', [
        'ay'    => $ay,
        'q'     => $q !== '' ? $q : null,
        'pasif' => $pasif ? '1' : null,
    ]);

    render_print_page_start('Aylık Puantaj Çizelgesi', 'daily', 'detail', 'landscape', ['print_pdks.css']);
    echo $ortakStil;
    ?>
    <div class="print-sheet" style="max-width:none">
        <div class="pr-actions no-print">
            <button type="button" onclick="window.print()" class="pr-btn pr-btn-primary">🖨️ Yazdır</button>
            <a href="<?= h($geriUrl) ?>" class="pr-btn">← Çizelgeye Dön</a>
        </div>

        <?= render_print_header_html(
            'AYLIK PUANTAJ ÇİZELGESİ — ' . mb_strtoupper($tablo['ay_baslik'], 'UTF-8'),
            ($cavusAd !== '' ? 'Çavuş: ' . $cavusAd : '') . ($q !== '' ? ' · Arama: ' . $q : '') . ($pasif ? ' · Pasifler dahil' : ''),
            'Yazdırma: ' . date('d.m.Y H:i')
        ) ?>

        <p class="it-yz-lejant">
            <strong>Kodlar:</strong>
            X = Çalıştı (Tam Mesai) · Y = Yarım Gün · Ç = Çift Yevmiye (2x Tam) · F1–F7 = Fazla Mesai (ör. 2 saat → F2, Tam + 2 saat → X+F2)
        </p>

        <?php if ($satirlar === []): ?>
        <p>Seçilen ay ve filtreler için puantaj kaydı bulunamadı.</p>
        <?php else: ?>
        <table class="it-yz-pnt">
            <thead>
            <tr>
                <th class="it-yz-isim">İşçi (<?= count($satirlar) ?>)</th>
                <?php foreach ($gunler as $g): ?>
                <th class="<?= $g['hs'] ? 'it-yz-hs' : '' ?>"><?= (int)$g['n'] ?><span class="it-yz-gk"><?= h($gunKisa[$g['hg']]) ?></span></th>
                <?php endforeach; ?>
                <th class="it-yz-oz">X</th>
                <th class="it-yz-oz">Y</th>
                <th class="it-yz-oz">Ç</th>
                <th class="it-yz-oz">F</th>
                <th class="it-yz-tutar">Hakediş ₺</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($satirlar as $s):
                $oz = $s['ozet'];
            ?>
            <tr>
                <td class="it-yz-isim"><?= h($s['ad_soyad']) ?><?php if (!empty($s['isci_tipi_ad'])): ?> <small class="it-yz-gk">· <?= h($s['isci_tipi_ad']) ?></small><?php endif; ?><?= ((int)$s['aktif'] === 0) ? ' (Pasif)' : '' ?></td>
                <?php foreach ($gunler as $g):
                    $h = $s['hucre'][$g['tarih']] ?? null;
                    $gTip = $h ? (string)$h['gun_tipi'] : '';
                    $fSaat = $h ? (int)$h['fazla_saat'] : 0;
                    $kod = $h ? (string)$h['kod'] : '';
                    $cls = $gTip !== '' ? ('it-yz-' . $gTip) : ($fSaat > 0 ? 'it-yz-fazla' : '');
                    if ($g['hs']) $cls .= ' it-yz-hs';
                ?>
                <td class="<?= h(trim($cls)) ?>"><?php if ($kod !== ''): ?><span class="it-yz-kod"><?= h($kod) ?></span><?php else: ?>·<?php endif; ?></td>
                <?php endforeach; ?>
                <td class="it-yz-oz"><?= (int)$oz['tam'] ?></td>
                <td class="it-yz-oz"><?= (int)$oz['yarim'] ?></td>
                <td class="it-yz-oz"><?= (int)$oz['cift'] ?></td>
                <td class="it-yz-oz"><?= (int)$oz['fazla_saat'] ?></td>
                <td class="it-yz-tutar"><?= h(it_para_fmt((float)$oz['toplam_hakedis'])) ?></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
            <tfoot>
            <tr>
                <td class="it-yz-isim">O gün çalışan</td>
                <?php foreach ($gunler as $g):
                    $cSay = (int)($tablo['gun_ozet'][$g['tarih']]['calisan'] ?? 0);
                ?>
                <td><?= $cSay > 0 ? $cSay : '·' ?></td>
                <?php endforeach; ?>
                <td colspan="5"></td>
            </tr>
            <tr>
                <td class="it-yz-isim">GENEL TOPLAM (<?= (int)$genel['isci_say'] ?>)</td>
                <td colspan="<?= count($gunler) ?>"></td>
                <td class="it-yz-oz"><?= (int)$genel['tam'] ?></td>
                <td class="it-yz-oz"><?= (int)$genel['yarim'] ?></td>
                <td class="it-yz-oz"><?= (int)$genel['cift'] ?></td>
                <td class="it-yz-oz"><?= (int)$genel['fazla_saat'] ?></td>
                <td class="it-yz-tutar"><?= h(it_para_fmt((float)$genel['toplam_hakedis'])) ?></td>
            </tr>
            </tfoot>
        </table>
        <?php endif; ?>
    </div>
    <?php
    render_print_page_end($autoPrint);
    exit;
}

// ═════════════════════════════════════════════════════════════
// 4. RAPORLAR (6 SEKME — OTOMATİK YÖN)
// ═════════════════════════════════════════════════════════════
$turler = [
    'gunluk'      => 'Günlük Döküm',
    'haftalik'    => 'Haftalık Özet',
    'aylik'       => 'Aylık Toplu Özet',
    'odeme'       => 'Ödeme Raporu',
    'secili'      => 'Seçili İşçi(ler) Dökümü',
    'eksik_ucret' => 'Eksik Ücret Kontrolü',
];
$tur = trim((string)($_GET['tur'] ?? 'gunluk'));
if (!isset($turler[$tur])) {
    $tur = 'gunluk';
}

$bugunDt = new DateTimeImmutable(date('Y-m-d'));
$buAyBas = $bugunDt->format('Y-m-01');
$buAyBit = $bugunDt->format('Y-m-t');
$tarihParam = trim((string)($_GET['tarih'] ?? ''));
$ayParam = trim((string)($_GET['ay'] ?? ''));
$basParam = trim((string)($_GET['baslangic'] ?? ''));
$bitParam = trim((string)($_GET['bitis'] ?? ''));

if ($tarihParam !== '' && it_tarih_gecerli($tarihParam) && $basParam === '' && $bitParam === '') {
    $bas = $tarihParam;
    $bit = $tarihParam;
} elseif ($ayParam !== '' && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $ayParam) && $basParam === '' && $bitParam === '') {
    $bas = $ayParam . '-01';
    $bit = (new DateTimeImmutable($bas))->modify('last day of this month')->format('Y-m-d');
} else {
    $bas = it_tarih_gecerli($basParam) ? $basParam : $buAyBas;
    $bit = it_tarih_gecerli($bitParam) ? $bitParam : $buAyBit;
}
if ($bas > $bit) {
    [$bas, $bit] = [$bit, $bas];
}

$q = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 80);
$pasif = !empty($_GET['pasif']);
$aktifFiltre = $pasif ? 'tumu' : '1';
$odemeTipleri = it_odeme_tipleri();
$odemeTipi = strtoupper(trim((string)($_GET['odeme_tipi'] ?? '')));
if ($odemeTipi !== '' && !isset($odemeTipleri[$odemeTipi])) {
    $odemeTipi = '';
}
$odemeDurum = trim((string)($_GET['durum'] ?? 'tumu'));
if (!in_array($odemeDurum, ['tumu', 'gecerli', 'iptal'], true)) {
    $odemeDurum = 'tumu';
}

$seciliIds = [];
$hamIsciIds = $_GET['isci_ids'] ?? ($_GET['isci_id'] ?? []);
if (!is_array($hamIsciIds)) {
    $hamIsciIds = [$hamIsciIds];
}
foreach ($hamIsciIds as $rawId) {
    $iid = (int)$rawId;
    if ($iid > 0) {
        $seciliIds[$iid] = $iid;
    }
}
$seciliIds = array_values($seciliIds);

$genelFiltre = [
    'baslangic'  => $bas,
    'bitis'      => $bit,
    'q'          => $q,
    'aktif'      => $aktifFiltre,
    'odeme_tipi' => $odemeTipi,
    'durum'      => $odemeDurum,
];

$rapor = [];
$bireyselDokumler = [];
if ($tur === 'gunluk') {
    if ($bas === $bit) {
        $rapor = it_rapor_verisi($pdo, $ownerUid, 'gunluk', ['tarih' => $bas, 'q' => $q, 'aktif' => $aktifFiltre]);
    } else {
        $hakedis = it_hakedis_ozet($pdo, $ownerUid, $bas, $bit, ['q' => $q, 'aktif' => $aktifFiltre]);
        $isciHarita = [];
        foreach ($hakedis['isciler'] as $w) {
            $isciHarita[(int)$w['isci_id']] = $w;
        }
        $kayitlar = [];
        if ($ownerUid > 0 && $isciHarita !== []) {
            $tumUcretler = it_ucret_listele($pdo, $ownerUid);
            $stM = $pdo->prepare('SELECT * FROM it_mesailer WHERE owner_user_id = ? AND tarih >= ? AND tarih <= ? ORDER BY tarih DESC, isci_id ASC');
            $stM->execute([$ownerUid, $bas, $bit]);
            foreach ($stM->fetchAll(PDO::FETCH_ASSOC) as $m) {
                $iid = (int)$m['isci_id'];
                if (!isset($isciHarita[$iid])) {
                    continue;
                }
                $g = (string)$m['gun_tipi'];
                $f = (int)$m['fazla_saat'];
                if ($g === '' && $f <= 0) {
                    continue;
                }
                $t = substr((string)$m['tarih'], 0, 10);
                $wTipId = ($isciHarita[$iid]['isci_tipi_id'] ?? null) !== null ? (int)$isciHarita[$iid]['isci_tipi_id'] : null;
                $tutar = it_mesai_tutar($m, it_ucret_coz($tumUcretler, $iid, $t, $wTipId));
                $kayitlar[] = [
                    'isci_id'      => $iid,
                    'ad_soyad'     => (string)$isciHarita[$iid]['ad_soyad'],
                    'isci_tipi_id' => $wTipId,
                    'isci_tipi_ad' => (string)($isciHarita[$iid]['isci_tipi_ad'] ?? ''),
                    'tarih'        => $t,
                    'kod'          => it_mesai_kod_olustur($g, $f),
                    'gun_tutar'    => $tutar['gun_tutar'],
                    'fazla_tutar'  => $tutar['fazla_tutar'],
                    'toplam'       => $tutar['toplam'],
                    'ucret_eksik'  => $tutar['ucret_eksik'],
                    'notlar'       => (string)($m['notlar'] ?? ''),
                ];
            }
        }
        $rapor = [
            'tur'       => 'gunluk',
            'baslik'    => 'Günlük Rapor',
            'baslangic' => $bas,
            'bitis'     => $bit,
            'satirlar'  => $hakedis['isciler'],
            'kayitlar'  => $kayitlar,
            'ozet'      => $hakedis['toplamlar'],
        ];
    }
} elseif ($tur === 'aylik') {
    $ayAday = substr($bas, 0, 7);
    $tamAyMi = ($bas === $ayAday . '-01')
        && ($bit === (new DateTimeImmutable($bas))->modify('last day of this month')->format('Y-m-d'));
    if ($tamAyMi) {
        $rapor = it_rapor_verisi($pdo, $ownerUid, 'aylik', ['ay' => $ayAday, 'q' => $q, 'aktif' => $aktifFiltre]);
    } else {
        $hakedis = it_hakedis_ozet($pdo, $ownerUid, $bas, $bit, ['q' => $q, 'aktif' => $aktifFiltre]);
        $rapor = [
            'tur'       => 'aylik',
            'baslik'    => 'Aylık Rapor',
            'baslangic' => $bas,
            'bitis'     => $bit,
            'satirlar'  => $hakedis['isciler'],
            'ozet'      => $hakedis['toplamlar'],
        ];
    }
} elseif ($tur === 'secili') {
    $rapor = it_rapor_verisi($pdo, $ownerUid, 'secili', $genelFiltre + ['isci_ids' => $seciliIds]);
    foreach (array_slice($seciliIds, 0, 20) as $sid) {
        $dok = it_cari_dokum($pdo, $ownerUid, $sid, $bas, $bit);
        if ($dok !== null) {
            $bireyselDokumler[] = $dok;
        }
    }
} else {
    $rapor = it_rapor_verisi($pdo, $ownerUid, $tur, $genelFiltre);
}

$kolSay = match ($tur) {
    'gunluk'      => 7,
    'haftalik'    => 8,
    'aylik'       => 11,
    'odeme'       => 6,
    'secili'      => 11,
    'eksik_ucret' => 3,
};
$orientation = print_orientation('summary', $kolSay);
$donemEtiket = fmt_date($bas) . ($bas !== $bit ? ' – ' . fmt_date($bit) : '');
$geriUrl = $urlYap('isci_takip_rapor.php', [
    'tur'        => $tur,
    'baslangic'  => $bas,
    'bitis'      => $bit,
    'q'          => $q !== '' ? $q : null,
    'pasif'      => $pasif ? '1' : null,
    'odeme_tipi' => $odemeTipi !== '' ? $odemeTipi : null,
    'durum'      => $odemeDurum !== 'tumu' ? $odemeDurum : null,
    'isci_ids'   => $seciliIds !== [] ? $seciliIds : null,
]);

render_print_page_start('İşçi Takip — ' . $turler[$tur], 'daily', 'summary', $orientation, ['print_pdks.css']);
echo $ortakStil;
?>
<div class="print-sheet"<?= $orientation === 'landscape' ? ' style="max-width:none"' : '' ?>>
    <div class="pr-actions no-print">
        <button type="button" onclick="window.print()" class="pr-btn pr-btn-primary">🖨️ Yazdır</button>
        <a href="<?= h($geriUrl) ?>" class="pr-btn">← Rapora Dön</a>
    </div>

    <?= render_print_header_html(
        'İŞÇİ TAKİP — ' . mb_strtoupper($turler[$tur], 'UTF-8'),
        'Dönem: ' . $donemEtiket . ($q !== '' ? ' · Arama: ' . $q : ''),
        'Çavuş: ' . ($cavusAd !== '' ? $cavusAd : '—') . ' · Yazdırma: ' . date('d.m.Y H:i')
    ) ?>

    <?php if ($tur === 'gunluk'):
        $kayitlar = (array)($rapor['kayitlar'] ?? []);
        $oz = (array)($rapor['ozet'] ?? []);
    ?>
    <div class="print-summary-row">
        <div class="print-summary-box"><span class="psb-label">Kayıt</span><span class="psb-value"><?= count($kayitlar) ?></span></div>
        <div class="print-summary-box"><span class="psb-label">X / Y / Ç</span><span class="psb-value"><?= (int)($oz['tam'] ?? 0) ?> / <?= (int)($oz['yarim'] ?? 0) ?> / <?= (int)($oz['cift'] ?? 0) ?></span></div>
        <div class="print-summary-box"><span class="psb-label">Fazla Mesai</span><span class="psb-value"><?= (int)($oz['fazla_saat'] ?? 0) ?> sa</span></div>
        <div class="print-summary-box"><span class="psb-label">Toplam Hakediş</span><span class="psb-value"><?= h(it_para_fmt((float)($oz['toplam_hakedis'] ?? 0))) ?></span></div>
    </div>
    <h3 class="pr-section">Günlük Mesai Dökümü</h3>
    <table class="print-table">
        <thead>
        <tr>
            <th>Tarih</th><th>İşçi</th><th>Kod</th><th class="num">Gün Tutarı</th><th class="num">Fazla Mesai</th><th class="num">Toplam</th><th>Not</th>
        </tr>
        </thead>
        <tbody>
        <?php $gTop = 0.0; $fTop = 0.0; $tTop = 0.0;
        foreach ($kayitlar as $k):
            $gTop = round($gTop + (float)$k['gun_tutar'], 2);
            $fTop = round($fTop + (float)$k['fazla_tutar'], 2);
            $tTop = round($tTop + (float)$k['toplam'], 2);
        ?>
        <tr>
            <td><?= h(fmt_date((string)$k['tarih'])) ?></td>
            <td><?= h($k['ad_soyad']) ?><?php if (!empty($k['isci_tipi_ad'])): ?> <span class="pr-tag"><?= h($k['isci_tipi_ad']) ?></span><?php endif; ?></td>
            <td><?= h($k['kod']) ?><?= !empty($k['ucret_eksik']) ? ' (Ücret Eksik)' : '' ?></td>
            <td class="num"><?= h(it_para_fmt((float)$k['gun_tutar'])) ?></td>
            <td class="num"><?= h(it_para_fmt((float)$k['fazla_tutar'])) ?></td>
            <td class="num"><?= h(it_para_fmt((float)$k['toplam'])) ?></td>
            <td><?= $k['notlar'] !== '' ? h($k['notlar']) : '—' ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if ($kayitlar === []): ?>
        <tr><td colspan="7" class="pr-empty">Seçilen dönem için mesai kaydı bulunamadı.</td></tr>
        <?php endif; ?>
        </tbody>
        <?php if ($kayitlar !== []): ?>
        <tfoot>
        <tr>
            <td colspan="3">TOPLAM (<?= count($kayitlar) ?> kayıt)</td>
            <td class="num"><?= h(it_para_fmt($gTop)) ?></td>
            <td class="num"><?= h(it_para_fmt($fTop)) ?></td>
            <td class="num"><?= h(it_para_fmt($tTop)) ?></td>
            <td></td>
        </tr>
        </tfoot>
        <?php endif; ?>
    </table>

    <?php elseif ($tur === 'haftalik'):
        $gunler = (array)($rapor['gunler'] ?? []);
        $isciler = (array)($rapor['satirlar'] ?? []);
        $oz = (array)($rapor['ozet'] ?? []);
        $gunAdTr = [1 => 'Pazartesi', 2 => 'Salı', 3 => 'Çarşamba', 4 => 'Perşembe', 5 => 'Cuma', 6 => 'Cumartesi', 7 => 'Pazar'];
    ?>
    <div class="print-summary-row">
        <div class="print-summary-box"><span class="psb-label">X / Y / Ç</span><span class="psb-value"><?= (int)($oz['tam'] ?? 0) ?> / <?= (int)($oz['yarim'] ?? 0) ?> / <?= (int)($oz['cift'] ?? 0) ?></span></div>
        <div class="print-summary-box"><span class="psb-label">Fazla Mesai</span><span class="psb-value"><?= (int)($oz['fazla_saat'] ?? 0) ?> sa</span></div>
        <div class="print-summary-box"><span class="psb-label">Dönem Hakediş</span><span class="psb-value"><?= h(it_para_fmt((float)($oz['donem_hakedis'] ?? 0))) ?></span></div>
        <div class="print-summary-box"><span class="psb-label">Dönem Ödeme</span><span class="psb-value"><?= h(it_para_fmt((float)($oz['donem_odeme'] ?? 0))) ?></span></div>
        <div class="print-summary-box"><span class="psb-label">Dönem Net</span><span class="psb-value"><?= h(it_para_fmt((float)($oz['donem_net'] ?? 0))) ?></span></div>
    </div>
    <h3 class="pr-section">Gün Bazlı Dağılım</h3>
    <table class="print-table">
        <thead>
        <tr>
            <th>Tarih</th><th>Gün</th><th class="num">Çalışan</th><th class="num">X</th><th class="num">Y</th><th class="num">Ç</th><th class="num">F (sa)</th><th class="num">Hakediş</th>
        </tr>
        </thead>
        <tbody>
        <?php $tCal = 0; $tT = 0; $tY = 0; $tC = 0; $tF = 0; $tH = 0.0;
        foreach ($gunler as $g):
            $hg = (int)(new DateTimeImmutable((string)$g['tarih']))->format('N');
            $tCal += (int)$g['calisan_say']; $tT += (int)$g['tam']; $tY += (int)$g['yarim'];
            $tC += (int)$g['cift']; $tF += (int)$g['fazla_saat']; $tH = round($tH + (float)$g['toplam_hakedis'], 2);
        ?>
        <tr>
            <td><?= h(fmt_date((string)$g['tarih'])) ?></td>
            <td><?= h($gunAdTr[$hg] ?? '') ?></td>
            <td class="num"><?= (int)$g['calisan_say'] ?></td>
            <td class="num"><?= (int)$g['tam'] ?></td>
            <td class="num"><?= (int)$g['yarim'] ?></td>
            <td class="num"><?= (int)$g['cift'] ?></td>
            <td class="num"><?= (int)$g['fazla_saat'] ?></td>
            <td class="num"><?= h(it_para_fmt((float)$g['toplam_hakedis'])) ?></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot>
        <tr>
            <td colspan="2">TOPLAM (<?= count($gunler) ?> gün)</td>
            <td class="num"><?= $tCal ?></td>
            <td class="num"><?= $tT ?></td>
            <td class="num"><?= $tY ?></td>
            <td class="num"><?= $tC ?></td>
            <td class="num"><?= $tF ?></td>
            <td class="num"><?= h(it_para_fmt($tH)) ?></td>
        </tr>
        </tfoot>
    </table>
    <?php if ($isciler !== []): ?>
    <h3 class="pr-section">İşçi Özeti</h3>
    <table class="print-table">
        <thead>
        <tr>
            <th>İşçi</th><th class="num">X</th><th class="num">Y</th><th class="num">Ç</th><th class="num">F (sa)</th>
            <th class="num">Dönem Hakediş</th><th class="num">Dönem Ödeme</th><th class="num">Genel Kalan</th>
        </tr>
        </thead>
        <tbody>
        <?php foreach ($isciler as $w): ?>
        <tr>
            <td><?= h($w['ad_soyad']) ?><?php if (!empty($w['isci_tipi_ad'])): ?> <span class="pr-tag"><?= h($w['isci_tipi_ad']) ?></span><?php endif; ?></td>
            <td class="num"><?= (int)$w['tam'] ?></td>
            <td class="num"><?= (int)$w['yarim'] ?></td>
            <td class="num"><?= (int)$w['cift'] ?></td>
            <td class="num"><?= (int)$w['fazla_saat'] ?></td>
            <td class="num"><?= h(it_para_fmt((float)$w['toplam_hakedis'])) ?></td>
            <td class="num"><?= h(it_para_fmt((float)$w['donem_odeme'])) ?></td>
            <td class="num"><?= h(it_para_fmt((float)$w['genel_kalan_alacak'])) ?></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot>
        <tr>
            <td>TOPLAM</td>
            <td class="num"><?= (int)($oz['tam'] ?? 0) ?></td>
            <td class="num"><?= (int)($oz['yarim'] ?? 0) ?></td>
            <td class="num"><?= (int)($oz['cift'] ?? 0) ?></td>
            <td class="num"><?= (int)($oz['fazla_saat'] ?? 0) ?></td>
            <td class="num"><?= h(it_para_fmt((float)($oz['toplam_hakedis'] ?? 0))) ?></td>
            <td class="num"><?= h(it_para_fmt((float)($oz['donem_odeme'] ?? 0))) ?></td>
            <td class="num"><?= h(it_para_fmt((float)($oz['genel_kalan_alacak'] ?? 0))) ?></td>
        </tr>
        </tfoot>
    </table>
    <?php endif; ?>

    <?php elseif ($tur === 'aylik' || $tur === 'secili'):
        $isciler = (array)($rapor['satirlar'] ?? []);
        $oz = (array)($rapor['ozet'] ?? []);
    ?>
    <div class="print-summary-row">
        <div class="print-summary-box"><span class="psb-label">İşçi Sayısı</span><span class="psb-value"><?= count($isciler) ?></span></div>
        <div class="print-summary-box"><span class="psb-label">X / Y / Ç / F</span><span class="psb-value"><?= (int)($oz['tam'] ?? 0) ?> / <?= (int)($oz['yarim'] ?? 0) ?> / <?= (int)($oz['cift'] ?? 0) ?> / <?= (int)($oz['fazla_saat'] ?? 0) ?></span></div>
        <div class="print-summary-box"><span class="psb-label">Dönem Hakediş</span><span class="psb-value"><?= h(it_para_fmt((float)($oz['donem_hakedis'] ?? 0))) ?></span></div>
        <div class="print-summary-box"><span class="psb-label">Dönem Ödeme</span><span class="psb-value"><?= h(it_para_fmt((float)($oz['donem_odeme'] ?? 0))) ?></span></div>
        <div class="print-summary-box"><span class="psb-label">Genel Kalan</span><span class="psb-value"><?= h(it_para_fmt((float)($oz['genel_kalan_alacak'] ?? 0))) ?></span></div>
    </div>
    <h3 class="pr-section"><?= $tur === 'aylik' ? 'Aylık İşçi Dökümü' : 'Seçili İşçiler Birleşik Döküm' ?></h3>
    <table class="print-table">
        <thead>
        <tr>
            <th>İşçi</th><th class="num">X</th><th class="num">Y</th><th class="num">Ç</th><th class="num">F (sa)</th>
            <th class="num">Gün Hak.</th><th class="num">Fazla Hak.</th><th class="num">Dönem Hak.</th>
            <th class="num">Dönem Ödeme</th><th class="num">Dönem Net</th><th class="num">Genel Kalan</th>
        </tr>
        </thead>
        <tbody>
        <?php foreach ($isciler as $w): ?>
        <tr>
            <td><?= h($w['ad_soyad']) ?><?php if (!empty($w['isci_tipi_ad'])): ?> <span class="pr-tag"><?= h($w['isci_tipi_ad']) ?></span><?php endif; ?><?= ((int)$w['aktif'] === 0) ? ' (Pasif)' : '' ?></td>
            <td class="num"><?= (int)$w['tam'] ?></td>
            <td class="num"><?= (int)$w['yarim'] ?></td>
            <td class="num"><?= (int)$w['cift'] ?></td>
            <td class="num"><?= (int)$w['fazla_saat'] ?></td>
            <td class="num"><?= h(it_para_fmt((float)$w['gun_hakedis'])) ?></td>
            <td class="num"><?= h(it_para_fmt((float)$w['fazla_hakedis'])) ?></td>
            <td class="num"><?= h(it_para_fmt((float)$w['toplam_hakedis'])) ?></td>
            <td class="num"><?= h(it_para_fmt((float)$w['donem_odeme'])) ?></td>
            <td class="num"><?= h(it_para_fmt((float)$w['donem_net'])) ?></td>
            <td class="num"><?= h(it_para_fmt((float)$w['genel_kalan_alacak'])) ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if ($isciler === []): ?>
        <tr><td colspan="11" class="pr-empty"><?= $tur === 'secili' ? 'Seçili işçi bulunamadı.' : 'Kayıt bulunamadı.' ?></td></tr>
        <?php endif; ?>
        </tbody>
        <?php if ($isciler !== []): ?>
        <tfoot>
        <tr>
            <td>TOPLAM (<?= count($isciler) ?>)</td>
            <td class="num"><?= (int)($oz['tam'] ?? 0) ?></td>
            <td class="num"><?= (int)($oz['yarim'] ?? 0) ?></td>
            <td class="num"><?= (int)($oz['cift'] ?? 0) ?></td>
            <td class="num"><?= (int)($oz['fazla_saat'] ?? 0) ?></td>
            <td class="num"><?= h(it_para_fmt((float)($oz['gun_hakedis'] ?? 0))) ?></td>
            <td class="num"><?= h(it_para_fmt((float)($oz['fazla_hakedis'] ?? 0))) ?></td>
            <td class="num"><?= h(it_para_fmt((float)($oz['toplam_hakedis'] ?? 0))) ?></td>
            <td class="num"><?= h(it_para_fmt((float)($oz['donem_odeme'] ?? 0))) ?></td>
            <td class="num"><?= h(it_para_fmt((float)($oz['donem_net'] ?? 0))) ?></td>
            <td class="num"><?= h(it_para_fmt((float)($oz['genel_kalan_alacak'] ?? 0))) ?></td>
        </tr>
        </tfoot>
        <?php endif; ?>
    </table>

    <?php if ($tur === 'secili' && $bireyselDokumler !== []): ?>
        <?php foreach ($bireyselDokumler as $dok):
            $dw = $dok['isci']; $doz = $dok['ozet'];
        ?>
        <h3 class="pr-section"><?= h($dw['ad_soyad']) ?><?php if (!empty($dw['isci_tipi_ad'])): ?> <span class="pr-tag"><?= h($dw['isci_tipi_ad']) ?></span><?php endif; ?> — Bireysel Hareketler</h3>
        <table class="print-table">
            <thead>
            <tr><th>Tarih</th><th>Tür / Kod</th><th>Açıklama</th><th class="num">Hakediş</th><th class="num">Ödeme</th><th class="num">Bakiye</th></tr>
            </thead>
            <tbody>
            <tr>
                <td><?= h(fmt_date($bas)) ?></td>
                <td>Devir</td>
                <td>Dönem öncesi bakiye</td>
                <td class="num">—</td>
                <td class="num">—</td>
                <td class="num"><?= h(it_para_fmt((float)$dok['devir_bakiye'])) ?></td>
            </tr>
            <?php foreach ($dok['hareketler'] as $hr): ?>
            <tr>
                <td><?= h(fmt_date((string)$hr['tarih'])) ?></td>
                <td><?= $hr['tip'] === 'mesai' ? 'Mesai' : 'Ödeme' ?> (<?= h($hr['kod']) ?>)</td>
                <td><?= h($hr['aciklama']) ?></td>
                <td class="num"><?= (float)$hr['hakedis'] > 0 ? h(it_para_fmt((float)$hr['hakedis'])) : '—' ?></td>
                <td class="num"><?= (float)$hr['odeme'] > 0 ? h(it_para_fmt((float)$hr['odeme'])) : '—' ?></td>
                <td class="num"><?= h(it_para_fmt((float)$hr['bakiye'])) ?></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
            <tfoot>
            <tr>
                <td colspan="3">DÖNEM SONU</td>
                <td class="num"><?= h(it_para_fmt((float)$doz['donem_hakedis'])) ?></td>
                <td class="num"><?= h(it_para_fmt((float)$doz['donem_odeme'])) ?></td>
                <td class="num"><?= h(it_para_fmt((float)$doz['kalan_alacak'])) ?></td>
            </tr>
            </tfoot>
        </table>
        <?php endforeach; ?>
    <?php endif; ?>

    <?php elseif ($tur === 'odeme'):
        $odemeler = (array)($rapor['odemeler'] ?? []);
        $tipOzeti = (array)($rapor['tip_ozeti'] ?? []);
        $oz = (array)($rapor['ozet'] ?? []);
    ?>
    <div class="print-summary-row">
        <div class="print-summary-box"><span class="psb-label">Geçerli Adet</span><span class="psb-value"><?= (int)($oz['gecerli_adet'] ?? 0) ?></span></div>
        <div class="print-summary-box psb-ok"><span class="psb-label">Geçerli Toplam</span><span class="psb-value"><?= h(it_para_fmt((float)($oz['gecerli_toplam'] ?? 0))) ?></span></div>
        <div class="print-summary-box"><span class="psb-label">İptal Adet</span><span class="psb-value"><?= (int)($oz['iptal_adet'] ?? 0) ?></span></div>
        <div class="print-summary-box"><span class="psb-label">İptal Toplam</span><span class="psb-value"><?= h(it_para_fmt((float)($oz['iptal_toplam'] ?? 0))) ?></span></div>
    </div>
    <h3 class="pr-section">Ödeme Tipi Dağılımı (Geçerli)</h3>
    <table class="print-table">
        <thead><tr><th>Ödeme Tipi</th><th class="num">Adet</th><th class="num">Toplam</th></tr></thead>
        <tbody>
        <?php foreach ($tipOzeti as $tp): ?>
        <tr>
            <td><?= h($tp['ad']) ?></td>
            <td class="num"><?= (int)$tp['adet'] ?></td>
            <td class="num"><?= h(it_para_fmt((float)$tp['toplam'])) ?></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot>
        <tr>
            <td>TOPLAM (Geçerli)</td>
            <td class="num"><?= (int)($oz['gecerli_adet'] ?? 0) ?></td>
            <td class="num"><?= h(it_para_fmt((float)($oz['gecerli_toplam'] ?? 0))) ?></td>
        </tr>
        </tfoot>
    </table>

    <h3 class="pr-section">Ödeme Listesi</h3>
    <table class="print-table">
        <thead>
        <tr><th>Tarih</th><th>İşçi</th><th>Ödeme Tipi</th><th class="num">Tutar</th><th>Durum</th><th>Açıklama</th></tr>
        </thead>
        <tbody>
        <?php foreach ($odemeler as $o):
            $iptalMi = (string)$o['durum'] !== 'gecerli';
            $acik = (string)($o['aciklama'] ?? '');
            if ($iptalMi && !empty($o['iptal_nedeni'])) {
                $acik = ($acik !== '' ? $acik . ' · ' : '') . 'İptal: ' . (string)$o['iptal_nedeni'];
            }
        ?>
        <tr>
            <td><?= h(fmt_date((string)$o['odeme_tarihi'])) ?></td>
            <td><?php $oTipAd = (string)($o['isci_tipi_ad'] ?? (isset($isciHarita[(int)$o['isci_id']]) ? ($isciHarita[(int)$o['isci_id']]['isci_tipi_ad'] ?? '') : '')); ?><?= h($o['isci_ad_soyad'] ?? ('İŞÇİ #' . (int)$o['isci_id'])) ?><?php if ($oTipAd !== ''): ?> <span class="pr-tag"><?= h($oTipAd) ?></span><?php endif; ?></td>
            <td><?= h($o['odeme_tipi_ad']) ?></td>
            <td class="num"><?= h(it_para_fmt((float)$o['tutar'])) ?></td>
            <td><?= $iptalMi ? 'İptal' : 'Geçerli' ?></td>
            <td><?= $acik !== '' ? h($acik) : '—' ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if ($odemeler === []): ?>
        <tr><td colspan="6" class="pr-empty">Ödeme kaydı bulunamadı.</td></tr>
        <?php endif; ?>
        </tbody>
        <?php if ($odemeler !== []): ?>
        <tfoot>
        <tr>
            <td colspan="3">GEÇERLİ TOPLAM</td>
            <td class="num"><?= h(it_para_fmt((float)($oz['gecerli_toplam'] ?? 0))) ?></td>
            <td colspan="2"></td>
        </tr>
        </tfoot>
        <?php endif; ?>
    </table>

    <?php else: // eksik_ucret
        $kayitlar = (array)($rapor['kayitlar'] ?? []);
        $isciOzet = (array)($rapor['isci_ozet'] ?? []);
        $oz = (array)($rapor['ozet'] ?? []);
    ?>
    <div class="print-summary-row">
        <div class="print-summary-box<?= (int)($oz['eksik_kayit_say'] ?? 0) > 0 ? ' psb-warn' : ' psb-ok' ?>"><span class="psb-label">Ücret Eksik Gün</span><span class="psb-value"><?= (int)($oz['eksik_kayit_say'] ?? 0) ?></span></div>
        <div class="print-summary-box"><span class="psb-label">Etkilenen İşçi</span><span class="psb-value"><?= (int)($oz['etkilenen_isci'] ?? 0) ?></span></div>
    </div>
    <?php if ($isciOzet !== []): ?>
    <h3 class="pr-section">İşçi Bazlı Özet</h3>
    <table class="print-table">
        <thead><tr><th>İşçi</th><th class="num">Eksik Gün</th><th>İlk Tarih</th><th>Son Tarih</th></tr></thead>
        <tbody>
        <?php foreach ($isciOzet as $io): ?>
        <tr>
            <td><?php $ioTipAd = (string)($io['isci_tipi_ad'] ?? (isset($isciHarita[(int)$io['isci_id']]) ? ($isciHarita[(int)$io['isci_id']]['isci_tipi_ad'] ?? '') : '')); ?><?= h($io['ad_soyad']) ?><?php if ($ioTipAd !== ''): ?> <span class="pr-tag"><?= h($ioTipAd) ?></span><?php endif; ?></td>
            <td class="num"><?= (int)$io['eksik_gun_say'] ?></td>
            <td><?= h(fmt_date((string)$io['ilk_tarih'])) ?></td>
            <td><?= h(fmt_date((string)$io['son_tarih'])) ?></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php endif; ?>
    <h3 class="pr-section">Eksik Ücretli Mesai Kayıtları</h3>
    <table class="print-table">
        <thead><tr><th>Tarih</th><th>İşçi</th><th>Mesai Kodu</th></tr></thead>
        <tbody>
        <?php foreach ($kayitlar as $k): ?>
        <tr>
            <td><?= h(fmt_date((string)$k['tarih'])) ?></td>
            <td><?php $kTipAd = (string)($k['isci_tipi_ad'] ?? (isset($isciHarita[(int)$k['isci_id']]) ? ($isciHarita[(int)$k['isci_id']]['isci_tipi_ad'] ?? '') : '')); ?><?= h($k['ad_soyad']) ?><?php if ($kTipAd !== ''): ?> <span class="pr-tag"><?= h($kTipAd) ?></span><?php endif; ?></td>
            <td><?= h($k['kod']) ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if ($kayitlar === []): ?>
        <tr><td colspan="3" class="pr-empty">Eksik ücret kaydı bulunamadı.</td></tr>
        <?php endif; ?>
        </tbody>
        <?php if ($kayitlar !== []): ?>
        <tfoot>
        <tr><td colspan="2">TOPLAM EKSİK KAYIT</td><td><?= count($kayitlar) ?> gün</td></tr>
        </tfoot>
        <?php endif; ?>
    </table>
    <?php endif; ?>
</div>
<?php render_print_page_end($autoPrint); ?>
