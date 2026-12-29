<?php
// =========================================================
// invoice_hazirla.php — Invoice Hazırla (Fatura grubu, v647). İngilizce ihracat invoice'u: A4 editör + kayıtlı faturalar arşivi.
//   GET:  (parametresiz) Kayıtlı Faturalar listesi (?ara=) · ?yeni=1 boş şablon · ?id=N düzenle · ?kopya=N çoğalt (yeni kayıt)
//         · &yazdir=1 açılınca PDF/Yazdır · &ef=1 e-faturadan doldurulmuş taslağı (sessionStorage) uygular.
//   YALNIZ GET; tüm yazmalar invoice_kaydet.php (POST + CSRF + Roller anahtarları + audit). Şema yoksa kurulum notu.
//   Kapı: muhasebe_sayfa_can('invoice_hazirla') (Roller › Fatura › Invoice Hazırla; varsayılan kapalı, yönetici her zaman).
//   A4 tasarım: agronatural_invoice_sablon_v5.html birebir (assets/invoice.css + assets/invoice.js; görseller assets/invoice/).
//   ⚠ #invoicePage data-buyuk-harf="hayir" (sahip kararı v647): şablon küçük harf/e-posta içerir, otomatik büyütülmez.
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/invoice_core.php';
$auth_user = require_login();
if (!muhasebe_sayfa_can('invoice_hazirla')) { forbidden(); }
if (!headers_sent()) { header('Cache-Control: no-store, private'); header('Pragma: no-cache'); }
$pdo = db();
$hazir = invoice_hazir($pdo);
$izin = ['create' => invoice_can('create'), 'edit' => invoice_can('edit'), 'delete' => invoice_can('delete')];
$id = max(0, (int)($_GET['id'] ?? 0));
$kopya = max(0, (int)($_GET['kopya'] ?? 0));
$yeni = isset($_GET['yeni']);
$editor = $hazir && ($id > 0 || $kopya > 0 || $yeni);
$kayit = null; $hata = '';
if ($editor && ($id > 0 || $kopya > 0)) {
    $kayit = invoice_getir($pdo, $id > 0 ? $id : $kopya);
    if ($kayit === null) { $hata = 'Fatura bulunamadı (silinmiş olabilir).'; $editor = false; }
}
if ($editor && $kopya > 0 && !$izin['create']) { $hata = 'Çoğaltmak için Invoice Hazırla › Ekle yetkisi gerekir.'; }

render_header('Invoice Hazırla');
invoice_assets();
require __DIR__ . '/config/fatura_pencere_css.php';
echo '<script>document.body.classList.add("inv-sayfa");</script>' . "\n";
render_flash();

if (!$hazir) {
    echo '<div class="inv-ust"><h1>Invoice Hazırla</h1></div><div class="inv-uyari-kart">Invoice arşivi tablosu henüz kurulmadı.'
        . (is_admin() ? ' Yönetici: <a href="migrate.php#invoice">Şema Migrasyon › Invoice Arşivi</a> kartından kurun.' : ' Yöneticinize bildirin.') . '</div>';
    render_footer();
    exit;
}
if ($hata !== '') {
    echo '<div class="inv-uyari-kart">' . h($hata) . ' <a href="invoice_hazirla.php">Listeye dön</a></div>';
}

if (!$editor) {
    // ── KAYITLI FATURALAR LİSTESİ ───────────────────────────────────────
    $ara = trim((string)($_GET['ara'] ?? ''));
    $liste = invoice_liste($pdo, $ara);
    ?>
<div class="inv-liste">
  <div class="inv-ust">
    <h1>Invoice Hazırla <span class="inv-not" style="font-weight:400;font-size:.85rem;">· Kayıtlı Faturalar</span></h1>
    <div class="inv-ust-sag">
      <?php if ($izin['create']): ?>
        <label class="btn btn-secondary" for="invEfDosyaListe" title="GİB e-fatura PDF'ini yükle, invoice'u otomatik doldur">📄 E-Faturadan Oluştur</label>
        <input type="file" id="invEfDosyaListe" class="inv-gizli-dosya" accept="application/pdf,.pdf" data-inv-ef-dosya>
        <a class="btn btn-primary" href="invoice_hazirla.php?yeni=1">+ Yeni Invoice</a>
      <?php endif; ?>
    </div>
  </div>
  <form class="inv-ara" method="get" action="invoice_hazirla.php" role="search">
    <input type="search" name="ara" value="<?= h($ara) ?>" placeholder="Fatura no, alıcı, ihracatçı, konteyner ya da parti no ara…" aria-label="Fatura ara">
    <button type="submit" class="btn btn-primary">Ara</button>
    <?php if ($ara !== ''): ?><a class="btn btn-secondary" href="invoice_hazirla.php">Temizle</a><?php endif; ?>
  </form>
  <?php if (!$liste['satirlar']): ?>
    <div class="card inv-bos"><?= $ara !== '' ? 'Aramaya uyan fatura yok.' : 'Henüz kayıtlı fatura yok.' . ($izin['create'] ? ' “+ Yeni Invoice” ile başlayın ya da e-faturadan oluşturun.' : '') ?></div>
  <?php else: ?>
    <div class="table-wrap pc-only">
      <table class="data-table" id="invListe">
        <thead><tr><th>Fatura No</th><th>Tarih</th><th>İhracatçı</th><th>Alıcı</th><th>Konteyner</th><th>Parti</th><th class="inv-tutar">Genel Toplam</th><th>Kaydeden</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($liste['satirlar'] as $r):
            $tut = invoice_para_bicim((float)$r['grand_total'], ['USD' => '$', 'EUR' => '€', 'GBP' => '£'][$r['currency']] ?? '$'); ?>
          <tr data-inv-satir="<?= (int)$r['id'] ?>">
            <td><a href="invoice_hazirla.php?id=<?= (int)$r['id'] ?>"><strong><?= h($r['invoice_number'] !== '' ? $r['invoice_number'] : '(numarasız #' . $r['id'] . ')') ?></strong></a></td>
            <td><?= h(invoice_tarih_goster($r['invoice_date'])) ?></td>
            <td><?= h($r['exporter_name']) ?></td>
            <td><?= h($r['buyer_name']) ?></td>
            <td><?= h($r['container_no']) ?></td>
            <td><?= h($r['parti_no']) ?></td>
            <td class="inv-tutar"><strong><?= h($tut) ?></strong></td>
            <td><?= h((string)($r['kaydeden'] ?? '')) ?></td>
            <td><div class="inv-islemler">
              <a class="btn btn-secondary" href="invoice_hazirla.php?id=<?= (int)$r['id'] ?>"><?= $izin['edit'] ? 'Düzenle' : 'Aç' ?></a>
              <?php if ($izin['create']): ?><a class="btn btn-secondary" href="invoice_hazirla.php?kopya=<?= (int)$r['id'] ?>">Çoğalt</a><?php endif; ?>
              <a class="btn btn-secondary" href="invoice_hazirla.php?id=<?= (int)$r['id'] ?>&amp;yazdir=1">PDF Yazdır</a>
              <?php if ($izin['delete']): ?><button type="button" class="btn btn-danger" data-inv-sil="<?= (int)$r['id'] ?>" data-inv-no="<?= h($r['invoice_number']) ?>">Sil</button><?php endif; ?>
            </div></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <div class="inv-kartlar mobile-only">
      <?php foreach ($liste['satirlar'] as $r):
          $tut = invoice_para_bicim((float)$r['grand_total'], ['USD' => '$', 'EUR' => '€', 'GBP' => '£'][$r['currency']] ?? '$'); ?>
        <div class="inv-kart" data-inv-satir="<?= (int)$r['id'] ?>">
          <div class="inv-kart-bas"><a href="invoice_hazirla.php?id=<?= (int)$r['id'] ?>"><?= h($r['invoice_number'] !== '' ? $r['invoice_number'] : '(numarasız #' . $r['id'] . ')') ?></a><span class="inv-tutar"><?= h($tut) ?></span></div>
          <div class="inv-kart-alt"><?= h(invoice_tarih_goster($r['invoice_date'])) ?> · <?= h($r['buyer_name']) ?><?= $r['container_no'] !== '' ? ' · ' . h($r['container_no']) : '' ?><?= $r['parti_no'] !== '' ? ' · Parti ' . h($r['parti_no']) : '' ?></div>
          <div class="inv-islemler" style="justify-content:flex-start">
            <a class="btn btn-secondary" href="invoice_hazirla.php?id=<?= (int)$r['id'] ?>"><?= $izin['edit'] ? 'Düzenle' : 'Aç' ?></a>
            <?php if ($izin['create']): ?><a class="btn btn-secondary" href="invoice_hazirla.php?kopya=<?= (int)$r['id'] ?>">Çoğalt</a><?php endif; ?>
            <a class="btn btn-secondary" href="invoice_hazirla.php?id=<?= (int)$r['id'] ?>&amp;yazdir=1">PDF</a>
            <?php if ($izin['delete']): ?><button type="button" class="btn btn-danger" data-inv-sil="<?= (int)$r['id'] ?>" data-inv-no="<?= h($r['invoice_number']) ?>">Sil</button><?php endif; ?>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
    <?php if ($liste['fazla']): ?><p class="inv-not">İlk 300 kayıt gösteriliyor; daha eskileri için arama yapın.</p><?php endif; ?>
  <?php endif; ?>
</div>
<?php
} else {
    // ── FATURA EDİTÖRÜ ──────────────────────────────────────────────────
    $baslangic = [
        'id' => $id > 0 && $kayit ? $id : 0,
        'kopya' => $kopya > 0 && $kayit ? $kopya : 0,
        'payload' => $kayit['payload'] ?? null,
        'yazdir' => !empty($_GET['yazdir']),
        'ef' => !empty($_GET['ef']),
        'izin' => $izin,
        'bugun' => date('d.m.Y'),
        'yil' => date('Y'),
        'firmalar' => invoice_firmalar(),
        'meta' => $kayit ? ['olusturma' => (string)($kayit['created_at'] ?? ''), 'guncelleme' => (string)($kayit['updated_at'] ?? '')] : null,
    ];
    $yazabilir = $baslangic['id'] > 0 ? $izin['edit'] : $izin['create'];
    ?>
<script type="application/json" id="invBaslangic"><?= invoice_json_gom($baslangic) ?></script>

<div class="inv-duzen">
<aside class="inv-arac no-print pt" role="toolbar" aria-label="Fatura araçları">
  <div class="inv-arac-grup">
    <span class="inv-arac-baslik">Kayıt</span>
    <?php if ($yazabilir): ?><button type="button" class="inv-btn inv-btn-kaydet" id="btnKaydet" title="Ctrl+S">💾 Kaydet</button><?php endif; ?>
    <button type="button" class="inv-btn inv-btn-primary" id="btnYazdir">🖨 PDF / Yazdır</button>
    <?php if ($izin['create']): ?><a class="inv-btn" href="invoice_hazirla.php?yeni=1" id="btnYeni">+ Yeni Fatura</a><?php endif; ?>
    <a class="inv-btn" href="invoice_hazirla.php" id="btnListe">☰ Kayıtlı Faturalar</a>
  </div>
  <div class="inv-arac-grup">
    <span class="inv-arac-baslik">Firma</span>
    <select id="invFirma" class="inv-sec" aria-label="Firma (ihracatçı)">
      <option value="">Firma seçin…</option>
      <?php foreach (invoice_firmalar() as $fk => $fv): ?><option value="<?= h($fk) ?>"><?= h($fv['ad']) ?></option><?php endforeach; ?>
    </select>
    <button type="button" class="inv-btn" id="btnFirmaYaz" title="Seçili firmanın logo, ihracatçı, banka ve alt bilgisini yeniden yazar">↻ Firma bilgilerini yaz</button>
    <span class="inv-arac-baslik inv-arac-alt">Para birimi</span>
    <select id="invPara" class="inv-sec" aria-label="Para birimi"><option value="$">USD ($)</option><option value="€">EUR (€)</option><option value="£">GBP (£)</option></select>
  </div>
  <div class="inv-arac-grup">
    <span class="inv-arac-baslik">Sayfa</span>
    <button type="button" class="inv-btn inv-btn-active" id="btnLogo">Üst Logo: Açık</button>
    <button type="button" class="inv-btn inv-btn-active" id="btnFooter">Alt Bilgi: Açık</button>
    <button type="button" class="inv-btn inv-btn-active" id="btnAutoCalc">Oto Hesap: Açık</button>
    <button type="button" class="inv-btn" id="btnSatirEkle">+ Satır Ekle</button>
    <button type="button" class="inv-btn" id="btnSatirKopya" title="Son ürün satırını çoğaltır">⧉ Son Satırı Çoğalt</button>
  </div>
  <div class="inv-arac-grup">
    <span class="inv-arac-baslik">Veri</span>
    <?php if ($izin['create'] || $izin['edit']): ?>
      <label class="inv-btn" for="invEfDosya" title="GİB e-fatura PDF'ini yükle, alanları doldur">📄 E-Fatura Yükle</label>
      <input type="file" id="invEfDosya" class="inv-gizli-dosya" accept="application/pdf,.pdf" data-inv-ef-dosya>
    <?php endif; ?>
    <button type="button" class="inv-btn" id="btnJsonKaydet">JSON Kaydet</button>
    <label class="inv-btn" for="jsonImportInput">JSON Yükle</label>
    <input type="file" id="jsonImportInput" class="inv-gizli-dosya" accept=".json,application/json">
    <button type="button" class="inv-btn inv-btn-danger" id="btnSifirla" title="Kaydedilmiş hâline / boş şablona dön">Sıfırla</button>
    <?php if ($izin['delete'] && $baslangic['id'] > 0): ?><button type="button" class="inv-btn inv-btn-danger" id="btnSil">Sil</button><?php endif; ?>
  </div>
</aside>
<div class="inv-ana">
<div class="inv-bilgi no-print pt">
  <span id="invKayitBilgi"><?= $baslangic['id'] > 0 ? 'Kayıt #' . (int)$baslangic['id'] : ($baslangic['kopya'] > 0 ? 'Yeni kayıt (#' . (int)$baslangic['kopya'] . ' kopyası)' : 'Yeni kayıt') ?></span>
  <label for="invPartiNo">Parti No <input type="text" id="invPartiNo" maxlength="60" autocomplete="off" placeholder="örn. 61-75"></label>
  <span class="inv-durum temiz" id="invDurum" aria-live="polite"></span>
  <span class="inv-ozet" id="invOzet" title="Satırların toplamı"></span>
  <?php if (!$yazabilir): ?><span>Salt okunur: kaydetme yetkiniz yok.</span><?php endif; ?>
</div>
<div id="invBantlar" class="no-print"></div>
<div class="inv-ipucu no-print">Sayfadaki her yazıya (başlıklar ve etiketler dahil) tıklayıp düzenleyebilirsiniz. Yazdırırken <em>Kenar Boşlukları: Yok</em> ve <em>Arka Plan Grafikleri: Açık</em> seçin. Ctrl+S kaydeder.</div>

<div class="inv-sahne">
  <div class="page" id="invoicePage" data-buyuk-harf="hayir">
    <div class="page-inner">

      <div class="header-logo" id="headerLogoWrap">
        <img id="invLogoImg" src="assets/invoice/logo_agronatural.png" alt="Firma logosu">
      </div>

      <h1 class="invoice-title" contenteditable="true" data-field="title">INVOICE</h1>

      <div class="meta-row">
        <div class="meta-item">
          <span contenteditable="true" data-field="lblInvoiceNumber">INVOICE NUMBER:</span> <strong contenteditable="true" data-field="invoiceNumber" id="invoiceNumberField">IHR2026000000196</strong>
        </div>
        <div class="meta-item">
          <span contenteditable="true" data-field="lblInvoiceDate">INVOICE DATE:</span> <strong contenteditable="true" data-field="invoiceDate">12.12.2026</strong>
        </div>
      </div>

      <table class="parties-table">
        <colgroup>
          <col style="width: 40%;">
          <col style="width: 60%;">
        </colgroup>
        <tr>
          <td>
            <div class="party-label" contenteditable="true" data-field="lblExporter">EXPORTER</div>
            <div class="party-name" contenteditable="true" data-field="exporterName">AGRONATURAL TARIM SANAYİ VE TİCARET ANONİM ŞİRKETİ</div>
            <div class="party-addr-label" contenteditable="true" data-field="lblAddrExp">Address</div>
            <div class="party-line" contenteditable="true" data-field="exporterAddr1">GÖKSU MAH. ALTINOVA BUL.EKİNCİ İŞ MERKEZİ No: İÇ KAPI NO:13 07260</div>
            <div class="party-line" contenteditable="true" data-field="exporterAddr2">Kepez / Antalya / TURKEY</div>
            <div class="party-line" contenteditable="true" data-field="exporterVat">Antalya Kurumlar Vergi Dairesi VAT: 0091880872</div>
          </td>
          <td>
            <div class="party-label" contenteditable="true" data-field="lblBuyer">Buyer / Consignee</div>
            <div class="party-name" contenteditable="true" data-field="buyerName">AQUA TRADING OFFICE CO.</div>
            <div class="party-addr-label" contenteditable="true" data-field="lblAddrBuy">Address</div>
            <div class="party-line" contenteditable="true" data-field="buyerAddr1">AZIZIYA CENTRAL FRUITS AND VEGETABLE MARKET NO:50-52-54</div>
            <div class="party-line" contenteditable="true" data-field="buyerAddr2">NO: AL SAFA DISTRICT IN FRONT OF BERMANHIGH SCHOOL KHALEEJ TIME NO:4977</div>
            <div class="buyer-bottom-row">
              <span class="buyer-city" contenteditable="true" data-field="buyerCity">RIYADH - KSA.</span>
              <span class="buyer-email" contenteditable="true" data-field="buyerEmail">aqua_trading@hotmail.com</span>
            </div>
          </td>
        </tr>
      </table>

      <div class="main-table-wrap">
        <table class="main-table">
          <colgroup>
            <col style="width: 4.5%;">
            <col style="width: 9.5%;">
            <col style="width: 10.5%;">
            <col style="width: 10.5%;">
            <col style="width: 24.0%;">
            <col style="width: 10.0%;">
            <col style="width: 10.0%;">
            <col style="width: 10.0%;">
            <col style="width: 11.0%;">
          </colgroup>
          <thead>
            <tr>
              <th contenteditable="true" data-field="thNo">NO</th>
              <th contenteditable="true" data-field="thPallets">Q-TY OF<br>PALLETS</th>
              <th contenteditable="true" data-field="thBoxes">Q-TY OF<br>BOXES</th>
              <th contenteditable="true" data-field="thPacking">PACKING</th>
              <th contenteditable="true" data-field="thDesc">DESCRIPTION OF GOODS</th>
              <th contenteditable="true" data-field="thGross">GROSS<br>WEIGHT</th>
              <th contenteditable="true" data-field="thNet">NET<br>WEIGHT</th>
              <th contenteditable="true" data-field="thPrice">PRICE PER KG<br>USD</th>
              <th contenteditable="true" data-field="thTotal">TOTAL<br>AMOUNT</th>
            </tr>
          </thead>
          <tbody id="goodsBody">
            <tr class="goods-row">
              <td contenteditable="true" class="col-no">1<button type="button" class="row-delete-btn no-print" title="Satırı Sil">×</button></td>
              <td contenteditable="true" class="col-pallets">26</td>
              <td contenteditable="true" class="col-boxes">4.160</td>
              <td contenteditable="true" class="col-packing">PLASTIC<br>CASE</td>
              <td contenteditable="true" class="col-desc">FRESH POMEGRANATE</td>
              <td contenteditable="true" class="col-gross">24.500 KG</td>
              <td contenteditable="true" class="col-net">22.500 KG</td>
              <td contenteditable="true" class="col-price">$0,44</td>
              <td contenteditable="true" class="col-total">$9.900,00</td>
            </tr>
          </tbody>
          <tbody>
            <tr class="grand-total-row">
              <td colspan="8" class="grand-total-label" contenteditable="true" data-field="lblGrandTotal">GRAND TOTAL</td>
              <td class="grand-total-value" contenteditable="true" id="grandTotalField" data-field="grandTotal">$9.900,00</td>
            </tr>
            <tr class="details-row">
              <td></td>
              <td></td>
              <td colspan="6">
                <div class="details-content">
                  <table class="kv-table">
                    <tr><td class="kv-key" contenteditable="true" data-field="containerLabel">CONTAINER NO</td><td class="kv-colon">:</td><td class="kv-val kv-val-lg" contenteditable="true" data-field="containerNo">SEGU9481781</td></tr>
                    <tr><td class="kv-key" contenteditable="true" data-field="lblHarvest">HARVEST</td><td class="kv-colon">:</td><td class="kv-val" contenteditable="true" data-field="harvest">2026</td></tr>
                    <tr><td class="kv-key" contenteditable="true" data-field="lblHsCode">HS CODE</td><td class="kv-colon">:</td><td class="kv-val" contenteditable="true" data-field="hsCode">8109075</td></tr>
                    <tr><td class="kv-key" contenteditable="true" data-field="lblTradeMark">TRADE MARK</td><td class="kv-colon">:</td><td class="kv-val" contenteditable="true" data-field="tradeMark">ASYA FRESH</td></tr>
                    <tr><td class="kv-key" contenteditable="true" data-field="lblDelivery">DELIVERY TERMS</td><td class="kv-colon">:</td><td class="kv-val" contenteditable="true" data-field="deliveryTerms">FOB ANTALYA</td></tr>
                    <tr><td class="kv-key" contenteditable="true" data-field="lblBankDetails">BANK DETAILS</td><td class="kv-colon">:</td><td class="kv-val" contenteditable="true" data-field="bankDetails">TÜRKİYE İŞ BANKASI A.Ş</td></tr>
                    <tr><td class="kv-key" contenteditable="true" data-field="lblBankAddress">BANK ADDRESS</td><td class="kv-colon">:</td><td class="kv-val" contenteditable="true" data-field="bankAddress">Merkez Mah. Gödene Caddesi No: 22/13 Kumluca, Antalya, TURKEY</td></tr>
                    <tr><td class="kv-key" contenteditable="true" data-field="lblBranch">BRANCH</td><td class="kv-colon">:</td><td class="kv-val" contenteditable="true" data-field="branch">KUMLUCA/ ANTALYA (6290) ŞUBESİ</td></tr>
                    <tr><td class="kv-key" contenteditable="true" data-field="lblSwift">SWIFT CODE</td><td class="kv-colon">:</td><td class="kv-val" contenteditable="true" data-field="swiftCode">ISBKTRIS</td></tr>
                    <tr><td class="kv-key" contenteditable="true" data-field="lblIban">ACCOUNT IBAN USD</td><td class="kv-colon">:</td><td class="kv-val" contenteditable="true" data-field="ibanUsd">TR89 0006 4000 0026 2900 1712 81</td></tr>
                    <tr><td class="kv-key" contenteditable="true" data-field="lblOrigin">COUNTRY OF ORIGIN</td><td class="kv-colon">:</td><td class="kv-val" contenteditable="true" data-field="countryOfOrigin">TURKEY</td></tr>
                  </table>

                  <div>
                    <div class="notes-area">
                      <strong contenteditable="true" data-field="lblNotes">NOTES:</strong>
                      <span contenteditable="true" data-field="notes">We hereby declare and certify that the contents covered by this receipt are all Turkish origin and has nothing to do with Israel what so ever and the prices are true.</span>
                    </div>
                  </div>
                </div>
              </td>
              <td></td>
            </tr>
          </tbody>
        </table>
      </div>

      <div class="footer" id="footerWrap">
        <img class="footer-emblem" id="invAmblem" src="assets/invoice/amblem.png" alt="Firma amblemi" hidden>
        <div class="footer-text" contenteditable="true" data-field="footerLine1">
          HANCERLI MAH. DERVIS ZADE SK. NO:12 IC KAPI NO:3 Ilkadim Distrcit - Samsun City - TURKIYE
        </div>
        <div class="footer-text" contenteditable="true" data-field="footerLine2">
          +90 362 465 54 54&nbsp;&nbsp;&nbsp;|&nbsp;&nbsp;&nbsp;contact@asyafresh.com
        </div>
      </div>

    </div>

    <div class="footer-bar" id="footerBarWrap"></div>
  </div>
</div>
</div><!-- /inv-ana -->
</div><!-- /inv-duzen -->
<?php
}
?>
<div class="inv-modal-ovl no-print" id="invEfModal" hidden>
  <div class="inv-modal pt" role="dialog" aria-modal="true" aria-labelledby="invEfBaslik">
    <div class="inv-modal-bas" id="invEfBaslik">E-faturadan invoice</div>
    <div class="inv-modal-govde" id="invEfGovde"></div>
    <div class="inv-modal-alt" id="invEfAlt"></div>
  </div>
</div>
<?php
invoice_scripts();
render_footer();
