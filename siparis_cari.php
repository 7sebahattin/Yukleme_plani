<?php
// =========================================================
// siparis_cari.php — "Sipariş Cari Dökümü" RAPOR ÖNİZLEME (GET; siparis.read + siparis_cari_yetkili(); v397 → v627 sekmeli)
// v627: yazdır-ekranı tek uzun sayfa yerine uygulama kabuğunda SEKMELİ rapor: Özet · Yüklenmemiş · Yüklenen · Fiyat farkı ·
//       Fiyatlandırılmış · Ödemeler · Kesintiler. Tüm paneller sunucuda TEK seferde çizilir (sekme geçişi istek atmaz; JS yoksa
//       paneller alt alta görünür). Yazdırma: "Bu sekmeyi yazdır" / "Tümünü yazdır" (A4 yatay; assets/siparis_cari.css/js).
// Ad TEK alt çizgili: sw.js bypass regex'i /siparis(ler|_[a-z]+)?\.php/ kapsar (ticari veri SW önbelleğine yazılmaz).
// Mantık config/siparis_cari.php'de; bu dosya FONKSİYON TANIMLAMAZ. Satır içi onclick YOK (siparis_ui_smoke). tfoot YOK.
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/siparis_core.php';
require_once __DIR__ . '/_siparis_ortak.php';
require_once __DIR__ . '/config/siparis_cari.php';
require_once __DIR__ . '/config/siparis_debit.php';   // v492: OGL debit note (Fiyat farkı + Kesintiler sekmeleri)
$auth_user = require_login();
require_siparis('read');
if (!siparis_cari_yetkili()) forbidden('Bu sayfaya erişim yetkiniz yok. (Gerekli yetki: reports.export)');
icerik_kapi('siparis.cari');   // v507
siparis_no_store();
session_write_close();

$pdo = db();
$bugun = date('Y-m-d');
$cssV = (int)@filemtime(__DIR__ . '/assets/siparis_cari.css');
$jsV = (int)@filemtime(__DIR__ . '/assets/siparis_cari.js');
if (!siparis_sema_hazir($pdo)) {
    render_header('Sipariş Cari Dökümü');
    siparis_assets();
    echo '<div class="sip-mod">' . siparis_kurulmadi_html() . '</div>';
    render_footer();
    exit;
}
$f = siparis_cari_filtre($_GET, $bugun);
$odemeler = siparis_odeme_oku($pdo, $f);
require_once __DIR__ . '/config/siparis_odeme_aviz.php';   // v638: mailde olup Ödemeler'e yazılmamış avizo uyarısı
require_once __DIR__ . '/config/siparis_mail.php';
$avizBekleyen = siparis_odeme_aviz_bekleyenler($pdo);   // salt okunur, fail-soft
$avizBant = siparis_odeme_aviz_bekleyen_bant($avizBekleyen, siparis_mail_ayar_yetkisi() && icerik_can('siparis.ayarlar') && role_ogl_any('delete'), function_exists('siparis_mail_tur_yetkisi') && siparis_mail_tur_yetkisi('odeme'));
$okunan = siparis_cari_oku($pdo, $f);
$sevIdler = array_map(static fn(array $r): int => (int)$r['id'], $okunan['rows']);
$faturaFiyat = siparis_cari_fatura_fiyatlari($pdo, $sevIdler);
$partiHarita = siparis_cari_parti_haritasi($pdo, $sevIdler);
$iskVarsayilan = (float)(siparis_inv_ayar_oku($pdo)['iskonto_varsayilan'] ?? 0.0);   // v569: invoice'u olmayan sevkiyatta OGL iskontosu
// v627/v628: Bakiye = DEVİR + dönem (net satış − tahsilat − diğer OGL kesintileri). Tahsilat ve kesinti kayıtlarında alıcı/depo yoktur →
// alıcı süzgeci varken ya da başka depoda da OGL sevkiyatı varken tahsilat/bakiye HESAPLANMAZ (bir kısmın satışından TÜM OGL ödemesi düşülemez).
$aliciSuzgec = $f['alici'] !== '';
$depoDisi = !$aliciSuzgec && siparis_cari_depo_disi_var($pdo);
$tahsilatYok = $aliciSuzgec || $depoDisi;
$dbtTum = siparis_debit_hepsi($pdo);   // v628: TEK okuma (eskiden sayfada 3 kez)
$dbtEsl = $dbtTum ? siparis_debit_esle($pdo, $dbtTum) : [];
$dbtHarita = siparis_debit_harita($pdo, $dbtTum, $dbtEsl);
$digerKesinti = $tahsilatYok ? [] : siparis_cari_diger_kesinti($dbtTum, $f['bas'], $f['bit']);
$v = siparis_cari_veri($okunan, ['bugun' => $bugun, 'tahsilat' => $tahsilatYok ? [] : siparis_odeme_toplam($odemeler), 'kesinti' => $digerKesinti, 'fatura' => $faturaFiyat,
    'parti' => $partiHarita, 'debit' => $dbtHarita, 'iskonto_varsayilan' => $iskVarsayilan]);
$devir = $tahsilatYok ? null : siparis_cari_devir($pdo, $f, ['bugun' => $bugun, 'iskonto_varsayilan' => $iskVarsayilan, 'kesinti_notlar' => $dbtTum]);
$devirKesildi = (bool)($devir['kesildi'] ?? false);
$bakiyeYok = $aliciSuzgec ? 'Alıcı süzgeci seçili: OGL ödemeleri alıcıya göre ayrılmadığı için tahsilat ve bakiye hesaplanmaz (süzgeci "Tümü" yapın).'
    : ($depoDisi ? 'Başka depolarda da OGL sevkiyatı var: OGL ödemeleri ve kesintileri depoya göre ayrılmadığı için bu depoda tahsilat ve bakiye hesaplanmaz.'
    : ($v['kesildi'] || $devirKesildi ? 'Sevkiyat listesi sınırı aşıldı: toplamlar eksik olacağından bakiye gösterilmez — tarih aralığını daraltın.' : ''));
$pbTum = array_keys($v['cari'] + ($devir['cari'] ?? [])); sort($pbTum);
$bakiye = [];   // pb → {devir, donem, kapanis}
foreach ($pbTum as $pb) {
    $dv = (int)($devir['cari'][$pb]['bakiye'] ?? 0); $dn = (int)($v['cari'][$pb]['bakiye'] ?? 0);   // dönem bakiyesi = net satış − tahsilat − diğer kesinti
    $bakiye[$pb] = ['devir' => $dv, 'donem' => $dn, 'kapanis' => $dv + $dn];
}
siparis_audit('siparis_cari_goruntule', null, null, ['yuklenmemis' => count($v['yuklenmemis']), 'yuklenen' => count($v['yuklenen']), 'fiyatli' => count($v['fiyatli']), 'kesildi' => $v['kesildi'] ? 1 : 0], (int)$auth_user['id']);
$depo = (string)(active_depot() ?? '');
$harita = siparis_yazdir_ulke_haritasi();
$tarih = static fn(?string $d): string => $d !== null && $d !== '' ? sipui_tarih($d) : '—';
$bos = static fn(string $s): string => $s !== '' ? $s : '—';
$yildiz = static fn(bool $b): string => $b ? '<span class="sc-yildiz" title="Koli ağırlığı okunamadı, 3,5 kg varsayıldı">*</span>' : '';
$para = static fn(int $k, string $pb = ''): string => siparis_cari_para($k) . ($pb !== '' ? ' ' . $pb : '');
$isaretSinif = static fn(int $x): string => $x < 0 ? 'sc-eksi' : ($x > 0 ? 'sc-arti' : '');
// v449: TÜM sevkiyat tablolarında aynı kimlik bloğu — Parti no · Sipariş no · Alıcı ülke · Plaka (config/siparis_cari.php; yoksa "—")
$kimlik = static fn(array $s): string => siparis_cari_kimlik_html($s);
$kimlikBos = '<td></td><td></td><td></td><td></td>';
$kimlikBas = siparis_cari_kimlik_baslik();
$partiYetkisiz = !function_exists('can_beyan') || !can_beyan('read');
// v635: sevkiyatın TÜM fatura numaraları (Invoice › Faturalar listesi; yoksa ana invoice no) — alt alta
$faturaNoTd = static function (array $s): string {
    $n = siparis_cari_fatura_nolar($s['fatura'] ?? null);
    return '<td class="sc-nw">' . ($n ? implode('<br>', array_map(static fn(string $x): string => h($x), $n)) : '—') . '</td>';
};
$faturaNoDetay = static function (array $f) use ($para, $partiYetkisiz): string {   // parti yalnız beyan okuyabilene   // Fiyat farkı: her faturanın kg × fiyat · net · parti
    $l = (array)($f['faturalar'] ?? []);
    if ($l === []) return h((string)$f['no'] !== '' ? (string)$f['no'] : '—');
    $o = [];
    foreach ($l as $x) {
        $o[] = h((string)$x['no']) . '<span class="sc-alt">' . h(siparis_cari_kg((int)$x['net_gram'])) . ' kg × ' . h(siparis_cari_fiyat_kisa((int)$x['fiyat'])) . ' · net ' . h($para((int)$x['net_kurus'])) . (!$partiYetkisiz && (string)($x['parti'] ?? '') !== '' ? ' · parti ' . h((string)$x['parti']) : '') . '</span>';
    }
    return implode('', $o);
};
$pbSatir = static function (array $tutar) use ($para): string {   // kart değeri: para birimi başına ayrı satır (birbiriyle TOPLANMAZ)
    if ($tutar === []) return '<span class="sc-kart-deger">—</span>';
    $o = ''; foreach ($tutar as $pb => $k) $o .= '<span class="sc-kart-deger">' . h($para((int)$k, (string)$pb)) . '</span>';
    return $o;
};
$dbt = $v['debit']; $k = $v['kesilen']; $kEur = $k['sevkiyat'] > 0 ? ['EUR' => (int)$k['kesilen_net_kurus']] : [];   // v569: iskonto SONRASI
$iskYuzde = static fn(int $i100): string => '%' . rtrim(rtrim(number_format($i100 / 100, 2, ',', ''), '0'), ',');
$iskPb = [];   // v628: para birimi → kullanılan iskonto oranları (her PB'nin yanında yalnız kendi oranı)
foreach ($v['fiyatli'] as $s) foreach ($s['iskonto'] as $pb => $ik) if ((int)$s['iskonto_100'] > 0) $iskPb[$pb][(int)$s['iskonto_100']] = true;
$iskMetin = static function (string $pb) use ($iskPb, $iskYuzde): string { $o = array_keys($iskPb[$pb] ?? []); sort($o); return implode(' / ', array_map($iskYuzde, $o)); };
// v529: tüm aktif kesintiler (eşleşmeyen + fiyat farkı olmayanlar dahil) — bilgi; hesap/bakiye DEĞİŞMEZ
$dbtAcik = ['adet' => 0, 'kurus' => 0];   // TÜM dönemler: sevkiyata eşleşmemiş fiyat farkı kesintileri (Kesintiler sekmesinde listelenir)
foreach ($dbtTum as $dn) {
    if (strtoupper((string)($dn['pb'] ?? '')) !== 'EUR') continue;
    if (!empty($dn['fiyat_farki']) && ($dbtEsl[(string)$dn['no']]['durum'] ?? 'yok') !== 'eslesti') { $dbtAcik['adet']++; $dbtAcik['kurus'] += (int)$dn['amount_kurus']; }
}
// Fiyat farkı sekmesi: invoice'u üretilmiş (karşılaştırması olan) ya da debit note'u eşleşmiş sevkiyatlar — sevkiyat başına TEK satır
$farkSev = [];
foreach (array_merge($v['yuklenen'], $v['yuklenmemis']) as $s) if ($s['karsilastirma'] !== null || $s['debit'] !== null) $farkSev[$s['id']] = $s;
uasort($farkSev, static fn(array $a, array $b): int => [$a['tarih'] === null, (string)$a['tarih'], $a['id']] <=> [$b['tarih'] === null, (string)$b['tarih'], $b['id']]);
// v628: TOPLAM satırında Fark + OGL debit = Kalan fark tutsun diye debit YALNIZ karşılaştırılan (invoice + EUR gelen fiyatı olan) sevkiyatlardan;
// karşılaştırılamayan sevkiyatın debit'i ayrı (açıklamada) gösterilir.
$farkTop = ['gram' => 0, 'pc' => 0, 'fa' => 0, 'fark' => 0, 'debit' => 0, 'kalan' => 0, 'debit_disi' => 0, 'debit_disi_sev' => 0];
foreach ($farkSev as $s) {
    $kk = $s['karsilastirma'];
    if ($kk !== null) { $farkTop['gram'] += (int)$kk['gram']; $farkTop['pc'] += (int)$kk['pc_net_kurus']; $farkTop['fa'] += (int)$kk['fatura_net_kurus']; $farkTop['fark'] += (int)$kk['fark_net_kurus']; $farkTop['kalan'] += (int)$kk['kalan_fark_net_kurus']; $farkTop['debit'] += (int)$kk['debit_kurus']; }
    elseif ((int)($s['debit']['kurus'] ?? 0) > 0) { $farkTop['debit_disi'] += (int)$s['debit']['kurus']; $farkTop['debit_disi_sev']++; }
}
$eurFiyatli = static fn(array $s): bool => array_filter($s['satirlar'], static fn(array $l): bool => $l['fiyatli'] && $l['pb'] === 'EUR') !== [];
$faturasiz = 0; foreach ($v['yuklenen'] as $s) if ($s['fatura'] === null && $eurFiyatli($s)) $faturasiz++;   // v628: invoice yalnız EUR — USD/GBP sevkiyat sayılmaz
$odemeTop = siparis_odeme_toplam($odemeler); ksort($odemeTop);
$yukTutar = []; foreach ($v['yuklenen'] as $s) foreach ($s['tutar'] as $pb => $kr) $yukTutar[$pb] = ($yukTutar[$pb] ?? 0) + (int)$kr;   // v628: Yüklenen TOPLAM brüt, PB başına
ksort($yukTutar);
$oY = $v['ozet']['yuklenmemis']; $oL = $v['ozet']['yuklenen']; $oB = $v['ozet']['bekleyen'];
$fiyatKg = static fn(int $onbinde): string => siparis_cari_fiyat_kisa($onbinde);
$agirlikliKg = static fn(int $kurus, int $gram): ?int => $gram > 0 ? intdiv($kurus * 100000 + intdiv($gram, 2), $gram) : null;   // kuruş / gram → on-binde €/kg
$aralikMetin = implode(' · ', $f['ozet']) . ($depo !== '' ? ' · Depo: ' . $depo : '');
$qsFiltre = http_build_query(['bas' => $f['bas'], 'bit' => $f['bit'], 'alici' => $f['alici']]);
$sekmeler = [
    'ozet'        => ['Özet', null],
    'yuklenmemis' => ['Yüklenmemiş', count($v['yuklenmemis'])],
    'yuklenen'    => ['Yüklenen', count($v['yuklenen'])],
    'fiyat-farki' => ['Fiyat farkı', count($farkSev)],
    'fiyatli'     => ['Fiyatlandırılmış', count($v['fiyatli'])],
    'odemeler'    => ['Ödemeler', count($odemeler)],
    'kesintiler'  => ['OGL kesintileri', count($dbtTum)],
];
$panelBas = static function (string $id, string $baslik, string $alt = '') use ($sekmeler): string {
    return '<section class="sc-panel" id="sc-p-' . $id . '" role="tabpanel" aria-labelledby="sc-t-' . $id . '" tabindex="0">'
        . '<div class="sc-panel-bas"><h2>' . h($baslik) . '</h2>' . ($alt !== '' ? '<p>' . $alt . '</p>' : '') . '</div>';
};

render_header('Sipariş Cari Dökümü');
siparis_assets();
echo '<link rel="stylesheet" href="assets/siparis_cari.css?v=' . $cssV . '">' . "\n";
?>
<div class="sip-mod sc-rapor" data-sc-rapor>
  <div class="page-head">
    <div>
      <h1>📒 Sipariş Cari Dökümü</h1>
      <p class="muted">Rapor önizleme — bölümler sekmelerde; yazdırırken tek sekme ya da tümü seçilebilir.</p>
    </div>
    <div class="page-head-actions">
      <a class="btn btn-lg" href="siparis_denge.php?<?= h($qsFiltre) ?>">📊 Fiyat dengeleme</a>
      <?php if (icerik_can('siparis.odeme')): ?><a class="btn btn-lg" href="siparis_odemeler.php">💳 Ödemeler</a><?php endif; ?>
      <a class="btn btn-lg" href="siparisler.php">← Siparişler</a>
    </div>
  </div>

  <div class="sc-arac no-print">
    <form method="get" action="siparis_cari.php" class="sc-filtre">
      <label>Yükleme başı <input type="date" name="bas" value="<?= h($f['bas']) ?>"></label>
      <label>Yükleme sonu <input type="date" name="bit" value="<?= h($f['bit']) ?>"></label>
      <label>Alıcı <select name="alici"><option value="">Tümü</option>
        <?php foreach ($harita as $kod => $u): ?><option value="<?= h((string)$kod) ?>"<?= (string)$kod === $f['alici'] ? ' selected' : '' ?>><?= h($u['ad'] . ' (' . $kod . ')') ?></option><?php endforeach; ?>
        <?php if ($f['alici'] !== '' && !isset($harita[$f['alici']])): ?><option value="<?= h($f['alici']) ?>" selected><?= h($f['alici']) ?></option><?php endif; ?>
      </select></label>
      <button type="submit" class="btn btn-primary">Uygula</button>
    </form>
    <div class="sc-yazdir">
      <button type="button" class="btn" data-sc-yazdir="sekme">🖨 Bu sekmeyi yazdır</button>
      <button type="button" class="btn" data-sc-yazdir="tumu">🖨 Tümünü yazdır</button>
    </div>
  </div>

  <div class="sc-baski-bas"><h1>Sipariş Cari Dökümü</h1><p><?= h($aralikMetin) ?> · Oluşturma: <?= h(date('d.m.Y H:i')) ?></p></div>
  <p class="sc-meta"><strong>Kapsam:</strong> <?= h($aralikMetin) ?> · Oluşturma: <?= h(date('d.m.Y H:i')) ?></p>
  <?php if ($v['kesildi']): ?><p class="sc-not sc-not-hata" role="alert">İlk <?= (int)SIPARIS_CARI_LIMIT ?> sevkiyat gösteriliyor (liste kesildi) — toplamlar eksiktir, bakiye gösterilmez; tarih aralığını daraltın.</p><?php endif; ?>
  <?php if ($devirKesildi && !$v['kesildi']): ?><p class="sc-not sc-not-hata" role="alert">Devir hesabı için okunan geçmiş sevkiyat sayısı sınırı (<?= (int)SIPARIS_CARI_DEVIR_LIMIT ?>) aştı — devir eksik olacağından bakiye gösterilmez; yükleme başı tarihini ileri alın.</p><?php endif; ?>
  <?php if ($tahsilatYok): ?><p class="sc-not sc-not-uyari" role="note"><?= h($bakiyeYok) ?></p><?php endif; ?>
  <?php if ($pbBilinmeyen = count(array_filter($v['fiyatli'], static fn(array $s): bool => isset($s['tutar']['?'])))): ?><p class="sc-not sc-not-hata" role="alert"><?= (int)$pbBilinmeyen ?> fiyatlı sevkiyatta para birimi okunamadı ("?") — bu tutarlar ayrı satırda kalır, fiyat farkına girmez; sevkiyattaki fiyatın para birimini düzeltin.</p><?php endif; ?>
  <?php if ($v['iskonto']['varsayilan_sevkiyat'] > 0 && $v['iskonto']['varsayilan_100'] <= 0): ?><p class="sc-not sc-not-uyari" role="note"><?= (int)$v['iskonto']['varsayilan_sevkiyat'] ?> fiyatlı sevkiyatın invoice'u yok ve Invoice ayarında varsayılan iskonto boş — bu sevkiyatlara iskonto uygulanmadı (tutarlar brüt).</p><?php endif; ?>

  <div class="sc-sekmeler" role="tablist" aria-label="Rapor bölümleri" data-sc-sekmeler>
    <?php $ilk = true; foreach ($sekmeler as $id => [$ad, $say]): ?>
    <button type="button" class="sc-sekme" role="tab" id="sc-t-<?= h($id) ?>" aria-controls="sc-p-<?= h($id) ?>" data-sc-hash="<?= h($id) ?>" aria-selected="<?= $ilk ? 'true' : 'false' ?>" tabindex="<?= $ilk ? '0' : '-1' ?>"><?= h($ad) ?><?php if ($say !== null): ?> <span class="sc-sayac"><?= (int)$say ?></span><?php endif; ?></button>
    <?php $ilk = false; endforeach; ?>
  </div>

  <?php /* ───────────── ÖZET ───────────── */ ?>
  <?= $panelBas('ozet', 'Özet', 'Para birimleri ayrı gösterilir, birbiriyle toplanmaz. Tüm tutarlar OGL iskontosu düşülmüş (net) tutarlardır.') ?>
    <?= $avizBant ?>
    <div class="sc-kartlar">
      <div class="sc-kart sc-kart-turuncu"><span class="sc-kart-etiket">Yüklenmemiş sipariş</span><span class="sc-kart-deger"><?= (int)$oY['sevkiyat'] ?> sevkiyat</span><span class="sc-kart-alt"><?= h(sipui_sayi($oY['palet'])) ?> palet · <?= h(sipui_sayi($oY['koli'])) ?> koli · <?= h(siparis_cari_kg($oY['gram'])) ?> kg</span><a class="sc-kart-git" href="#yuklenmemis" data-sc-git="yuklenmemis">Listeyi aç →</a></div>
      <div class="sc-kart sc-kart-yesil"><span class="sc-kart-etiket">Yüklenen sevkiyat</span><span class="sc-kart-deger"><?= (int)$oL['sevkiyat'] ?> sevkiyat</span><span class="sc-kart-alt"><?= h(sipui_sayi($oL['koli'])) ?> koli · <?= h(siparis_cari_kg($oL['gram'])) ?> kg<?= $oB['sevkiyat'] > 0 ? ' · ' . (int)$oB['sevkiyat'] . ' sevkiyatın fiyatı bekleniyor' : '' ?></span><a class="sc-kart-git" href="#yuklenen" data-sc-git="yuklenen">Listeyi aç →</a></div>
      <div class="sc-kart sc-kart-mavi"><span class="sc-kart-etiket">Gelen fiyat tutarı (net)</span><?= $pbSatir(array_map(static fn(array $c): int => $c['faturalanan'], array_filter($v['cari'], static fn(array $c): bool => $c['brut'] !== 0))) ?><span class="sc-kart-alt"><?= (int)count($v['fiyatli']) ?> fiyatlı sevkiyat<?php foreach ($v['cari'] as $pb => $c): if ((int)$c['iskonto'] === 0) continue; $im = $iskMetin((string)$pb); ?> · brüt <?= h($para((int)$c['brut'], (string)$pb)) ?> − iskonto<?= $im !== '' ? ' ' . h($im) : '' ?> <?= h($para((int)$c['iskonto'], (string)$pb)) ?><?php endforeach; ?></span><?php if ($v['iskonto']['varsayilan_sevkiyat'] > 0 && $v['iskonto']['varsayilan_100'] > 0): ?><span class="sc-kart-alt"><?= (int)$v['iskonto']['varsayilan_sevkiyat'] ?> sevkiyatta invoice yok — varsayılan iskonto <?= h($iskYuzde((int)$v['iskonto']['varsayilan_100'])) ?> uygulandı</span><?php endif; ?><a class="sc-kart-git" href="#fiyatli" data-sc-git="fiyatli">Fiyatlandırılmışları aç →</a></div>
      <div class="sc-kart"><span class="sc-kart-etiket">Tahsilat (dönem)</span><?= $tahsilatYok ? '<span class="sc-kart-deger">—</span>' : $pbSatir($odemeTop) ?><span class="sc-kart-alt"><?= $tahsilatYok ? ($aliciSuzgec ? 'alıcıya göre ayrılamaz' : 'depoya göre ayrılamaz') : count($odemeler) . ' ödeme · tüm alıcılar ve depolar' ?></span><a class="sc-kart-git" href="#odemeler" data-sc-git="odemeler">Ödemeleri aç →</a></div>
      <div class="sc-kart sc-kart-bakiye"><span class="sc-kart-etiket">Bakiye (OGL'nin bize borcu)</span><?= $bakiyeYok !== '' ? '<span class="sc-kart-deger">—</span><span class="sc-kart-alt">' . h($bakiyeYok) . '</span>' : $pbSatir(array_map(static fn(array $b): int => $b['kapanis'], $bakiye)) . '<span class="sc-kart-alt">' . ($devir !== null ? 'Devir (' . h(sipui_tarih($devir['tarih'])) . ' sonu) + dönem satışı (net) − dönem tahsilatı − diğer OGL kesintileri' : ($f['bit'] !== '' ? h(sipui_tarih($f['bit'])) . ' tarihine kadar' : 'Tüm') . ' sevkiyatlar (net) − tahsilat − diğer OGL kesintileri') . '</span>' ?></div>
      <div class="sc-kart"><span class="sc-kart-etiket">Kesilen fatura tutarı (net, bilgi)</span><?= $pbSatir($kEur) ?><span class="sc-kart-alt"><?= $k['sevkiyat'] > 0 ? (int)$k['sevkiyat'] . ' sevkiyat · aynı sevkiyatların gelen tutarı ' . h($para((int)$k['gelen_net_kurus'], 'EUR')) . ' (net, invoice kg\'ı ile) · bakiyeye girmez' : ((int)$k['pc_yok'] > 0 ? 'karşılaştırılan sevkiyat yok' : 'üretilmiş invoice yok') ?><?= (int)$k['pc_yok'] > 0 ? ' · ' . (int)$k['pc_yok'] . ' invoice\'lu sevkiyatta EUR gelen fiyat (PC) henüz yok — tutara girmedi' : '' ?></span></div>
      <div class="sc-kart <?= $k['sevkiyat'] > 0 && (int)$k['kalan_fark_net_kurus'] < 0 ? 'sc-kart-kirmizi' : '' ?>"><span class="sc-kart-etiket">Kalan fiyat farkı (net)</span><span class="sc-kart-deger <?= $k['sevkiyat'] > 0 ? $isaretSinif((int)$k['kalan_fark_net_kurus']) : '' ?>"><?= $k['sevkiyat'] > 0 ? h(siparis_cari_para_isaretli((int)$k['kalan_fark_net_kurus']) . ' EUR') : '—' ?></span><span class="sc-kart-alt"><?= $k['sevkiyat'] > 0 ? 'fark ' . h(siparis_cari_para_isaretli((int)$k['fark_net_kurus'])) . ' + OGL debit ' . h($para((int)$k['debit_kurus'])) . ' EUR' : 'karşılaştırılacak invoice yok' ?><?= (int)$k['kismi_fiyat'] > 0 ? ' · <span class="sc-eksi">' . (int)$k['kismi_fiyat'] . ' sevkiyat kısmen fiyatlı</span>' : '' ?><?= (int)$k['kg_sapma'] > 0 ? ' · <span class="sc-eksi">' . (int)$k['kg_sapma'] . ' sevkiyatta invoice kg\'ı sipariş kg\'ından %15+ farklı (kısmi invoice?)</span>' : '' ?></span><a class="sc-kart-git" href="#fiyat-farki" data-sc-git="fiyat-farki">Fiyat farkını aç →</a></div>
      <div class="sc-kart <?= $dbtAcik['adet'] > 0 ? 'sc-kart-kirmizi' : '' ?>"><span class="sc-kart-etiket">OGL kesintileri (debit note)</span><span class="sc-kart-deger"><?php $dbtTop = (int)$dbt['kurus'] + (int)($digerKesinti['EUR'] ?? 0); ?><?= $dbtTop > 0 ? h($para($dbtTop, 'EUR')) : '—' ?></span><span class="sc-kart-alt"><?= $dbt['sevkiyat'] > 0 ? 'fiyat farkı ' . h($para((int)$dbt['kurus'], 'EUR')) . ' (' . (int)$dbt['sevkiyat'] . ' sevkiyat)' : 'bu dönemin sevkiyatlarında fiyat farkı debit\'i yok' ?><?= $digerKesinti ? ' · diğer kesintiler (kalite / analiz / düzeltme, belge tarihi dönemde) ' . h(implode(' + ', array_map(static fn($pb, $kr): string => siparis_cari_para((int)$kr) . ' ' . $pb, array_keys($digerKesinti), $digerKesinti))) . ' — bakiyeden düşüldü' : ((int)$dbt['diger_kurus'] > 0 ? ' · ' . (int)$dbt['diger_sevkiyat'] . ' sevkiyatta diğer kesinti ' . h($para((int)$dbt['diger_kurus'], 'EUR')) : '') ?><?= $dbtAcik['adet'] > 0 ? ' · <span class="sc-eksi">tüm dönemlerde ' . (int)$dbtAcik['adet'] . ' fiyat farkı kesintisi sevkiyata eşleşmedi (' . h($para($dbtAcik['kurus'], 'EUR')) . ')</span>' : '' ?></span><a class="sc-kart-git" href="#kesintiler" data-sc-git="kesintiler">Kesintileri aç →</a></div>
    </div>

    <h3 class="sc-alt-baslik">Cari özet (para birimi başına)</h3>
    <div class="sc-tablo-kap"><table class="sc-tablo">
      <thead><tr><th>Para birimi</th><th class="num">Devir<?= $devir !== null ? ' (' . h(sipui_tarih($devir['tarih'])) . ')' : '' ?></th><th class="num">Yüklenen (net)</th><th class="num">Yüklenmemiş fiyatlı (net)</th><th class="num">Dönem satışı (net)</th><th class="num">Tahsilat (dönem)</th><th class="num">Diğer OGL kesintisi (dönem)</th><th class="num">Kapanış bakiyesi</th><th class="num">Brüt / iskonto</th><th class="num">Kesilen fatura (net, bilgi)</th></tr></thead>
      <tbody>
      <?php foreach ($pbTum as $pb): $c = $v['cari'][$pb] ?? ['faturalanan' => 0, 'tahsilat' => 0, 'kesinti' => 0, 'bakiye' => 0, 'brut' => 0, 'iskonto' => 0, 'yuklenen_net' => 0, 'yuklenmemis_net' => 0]; $b = $bakiye[$pb]; ?>
        <tr><td><strong><?= h((string)$pb) ?></strong></td>
          <td class="num"><?= $bakiyeYok !== '' || $devir === null ? '—' : h($para($b['devir'])) ?></td>
          <td class="num"><?= h($para((int)$c['yuklenen_net'])) ?></td>
          <td class="num"><?= (int)$c['yuklenmemis_net'] !== 0 ? h($para((int)$c['yuklenmemis_net'])) : '—' ?></td>
          <td class="num"><strong><?= h($para((int)$c['faturalanan'])) ?></strong></td>
          <td class="num"><?= $tahsilatYok ? '—' : h($para((int)$c['tahsilat'])) ?></td>
          <td class="num"><?= $tahsilatYok ? '—' : ((int)$c['kesinti'] !== 0 ? '−' . h($para((int)$c['kesinti'])) : '0,00') ?></td>
          <td class="num <?= $bakiyeYok === '' && $b['kapanis'] < 0 ? 'sc-eksi' : '' ?>"><strong><?= $bakiyeYok !== '' ? '—' : h($para($b['kapanis'])) ?></strong></td>
          <td class="num"><?= h($para((int)$c['brut'])) ?><?= (int)$c['iskonto'] !== 0 ? '<span class="sc-alt">iskonto −' . h($para((int)$c['iskonto'])) . '</span>' : '' ?></td>
          <td class="num"><?= ((string)$pb === 'EUR' && $k['sevkiyat'] > 0) ? h($para((int)$k['kesilen_net_kurus'])) : '—' ?></td></tr>
      <?php endforeach; ?>
      <?php if (!$pbTum): ?><tr><td colspan="10" class="sc-bos">Fiyatlandırılmış sevkiyat ve tahsilat yok.</td></tr><?php endif; ?>
      </tbody>
    </table></div>
    <ul class="sc-aciklama">
      <li>Kapanış bakiyesi = Devir + Dönem satışı (net) − Tahsilat (dönem) − Diğer OGL kesintisi (dönem). Devir = yükleme tarihi, yükleme başından ÖNCE olan fiyatlı sevkiyatların net tutarı − o tarihten önceki tahsilatlar ve diğer kesintiler. Eksi bakiye OGL'nin fazla ödediğini gösterir.</li>
      <li>Diğer OGL kesintisi = fiyat farkı OLMAYAN kesintiler (kalite / analiz / hesap düzeltme; belge tarihine göre): OGL bunları ödemeden düşer, gelen fiyat değişmez. Fiyat farkı debit'i bakiyeden düşülmez — bakiye zaten anlaşılan (gelen) fiyatla hesaplanır.</li>
      <li>Dönem satışı yüklenen ve henüz yüklenmemiş (fiyatı gelmiş) sevkiyatları birlikte kapsar (gelen fiyat OGL malı aldıktan sonra gelir); ayrımı ayrı sütunlarda görünür.</li>
      <li>OGL ödemeleri ve kesintileri alıcı ya da depo ayrımı taşımaz: alıcı süzgeci seçilince ya da başka depoda da OGL sevkiyatı varken bakiye hesaplanmaz.</li>
      <li>İskonto oranı sevkiyatın üretilmiş invoice'undan, invoice yoksa Invoice ayarındaki varsayılan orandan alınır; birim fiyatlar (/ kg) iskonto öncesidir.</li>
      <li>Tahsilat (dönem) ödeme tarihi seçilen aralıkta olan ödemelerdir; tarihsiz siparişler dönem bugünü kapsıyorsa dönemde sayılır, devre girmez.</li>
      <li>Fiyatı eksik yüklenmiş sevkiyatlar (<?= (int)$oB['sevkiyat'] ?> sevkiyat · fiyatsız <?= h(sipui_sayi($oB['koli'])) ?> koli / <?= h(siparis_cari_kg($oB['gram'])) ?> kg) tutara dahil değildir.</li>
      <li>Kesilen fatura yalnız üretilmiş invoice'u olan EUR sevkiyatları kapsar (invoice'un gerçek net kg'ı ile), bilgi amaçlıdır ve bakiyeye girmez.</li>
      <?php if ($v['varsayilan_kg']): ?><li>* işaretli satırlarda koli ağırlığı belgeden okunamadı, 3,5 kg varsayıldı.</li><?php endif; ?>
      <?php if ($partiYetkisiz): ?><li>Parti no görmek için beyan okuma yetkisi gerekir.</li><?php endif; ?>
    </ul>
  </section>

  <?php /* ───────────── YÜKLENMEMİŞ ───────────── */ ?>
  <?= $panelBas('yuklenmemis', 'Yüklenmemiş siparişler', (int)$oY['sevkiyat'] . ' sevkiyat · ' . h(sipui_sayi($oY['palet'])) . ' palet · ' . h(sipui_sayi($oY['koli'])) . ' koli · ' . h(siparis_cari_kg($oY['gram'])) . ' kg') ?>
    <div class="sc-tablo-kap"><table class="sc-tablo">
      <thead><tr><th>Planlanan yükleme</th><?= $kimlikBas ?><th>Ürün / çeşit</th><th>Kalibre</th><th class="num">Palet</th><th class="num">Koli</th><th class="num">Kg</th></tr></thead>
      <?php if (!$v['yuklenmemis']): ?>
      <tbody><tr><td colspan="10" class="sc-bos">Yüklenmemiş sipariş yok.</td></tr></tbody>
      <?php else: ?>
      <?php foreach ($v['yuklenmemis'] as $s): ?>
      <tbody class="sc-grup">
        <?php if (!$s['satirlar']): ?>
        <tr><td class="sc-nw"><?= h($tarih($s['tarih'])) ?></td><?= $kimlik($s) ?><td colspan="5" class="sc-bos">Kalem yok</td></tr>
        <?php endif; ?>
        <?php foreach ($s['satirlar'] as $i => $l): ?>
        <tr>
          <?php if ($i === 0): ?><td class="sc-nw"><?= h($tarih($s['tarih'])) ?></td><?= $kimlik($s) ?><?php else: ?><td></td><?= $kimlikBos ?><?php endif; ?>
          <td><?= h($bos($l['urun'])) ?></td><td><?= h($bos($l['kalibre'])) ?></td>
          <td class="num"><?= $l['palet'] === null ? '—' : h(sipui_sayi($l['palet'])) ?></td>
          <td class="num"><?= h(sipui_sayi($l['koli'])) ?></td>
          <td class="num"><?= h(siparis_cari_kg($l['gram'])) ?><?= $yildiz($l['kg_varsayilan']) ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if (count($s['satirlar']) > 1): ?>
        <tr class="sc-ara"><td colspan="7">Sevkiyat toplamı</td><td class="num"><?= h(sipui_sayi($s['toplam']['palet'])) ?></td><td class="num"><?= h(sipui_sayi($s['toplam']['koli'])) ?></td><td class="num"><?= h(siparis_cari_kg($s['toplam']['gram'])) ?></td></tr>
        <?php endif; ?>
      </tbody>
      <?php endforeach; ?>
      <tbody class="sc-toplam"><tr><td colspan="7">TOPLAM — <?= (int)$oY['sevkiyat'] ?> sevkiyat</td><td class="num"><?= h(sipui_sayi($oY['palet'])) ?></td><td class="num"><?= h(sipui_sayi($oY['koli'])) ?></td><td class="num"><?= h(siparis_cari_kg($oY['gram'])) ?></td></tr></tbody>
      <?php endif; ?>
    </table></div>
    <p class="sc-bilgi">Yüklenmiş sayılan: "Mail gönderildi" ya da "Evrak takımı" adımına gelmiş sevkiyat. Palet sütunu ürün kalemlerindeki palet sayısıdır.</p>
  </section>

  <?php /* ───────────── YÜKLENEN ───────────── */ ?>
  <?= $panelBas('yuklenen', 'Yüklenen sevkiyatlar', (int)$oL['sevkiyat'] . ' sevkiyat · ' . h(sipui_sayi($oL['koli'])) . ' koli · ' . h(siparis_cari_kg($oL['gram'])) . ' kg' . ($oB['sevkiyat'] > 0 ? ' · fiyat bekleyen ' . (int)$oB['sevkiyat'] : '')) ?>
    <div class="sc-tablo-kap"><table class="sc-tablo">
      <thead><tr><th>Yükleme tarihi</th><?= $kimlikBas ?><th>Nakliyeci</th><th>Fatura no</th><th>Kalibre</th><th class="num">Koli</th><th class="num">Kg</th><th class="num">Gelen fiyat / kg</th><th class="num">Tutar (brüt)</th></tr></thead>
      <?php if (!$v['yuklenen']): ?>
      <tbody><tr><td colspan="12" class="sc-bos">Yüklenen sevkiyat yok.</td></tr></tbody>
      <?php else: ?>
      <?php foreach ($v['yuklenen'] as $s): ?>
      <tbody class="sc-grup">
        <?php if (!$s['satirlar']): ?>
        <tr><td class="sc-nw"><?= h($tarih($s['tarih'])) ?></td><?= $kimlik($s) ?><td><?= h($bos($s['nakliyeci'])) ?></td><?= $faturaNoTd($s) ?><td colspan="5" class="sc-bos">Kalem yok</td></tr>
        <?php endif; ?>
        <?php foreach ($s['satirlar'] as $i => $l): ?>
        <tr>
          <?php if ($i === 0): ?><td class="sc-nw"><?= h($tarih($s['tarih'])) ?></td><?= $kimlik($s) ?><td><?= h($bos($s['nakliyeci'])) ?></td><?= $faturaNoTd($s) ?><?php else: ?><td></td><?= $kimlikBos ?><td></td><td></td><?php endif; ?>
          <td><?= h($bos($l['kalibre'])) ?></td>
          <td class="num"><?= h(sipui_sayi($l['koli'])) ?></td>
          <td class="num"><?= h(siparis_cari_kg($l['gram'])) ?><?= $yildiz($l['kg_varsayilan']) ?></td>
          <?php if ($l['fiyatli']): ?>
          <td class="num"><?= h($fiyatKg((int)$l['fiyat_kg']) . ' ' . $l['pb']) ?></td>
          <td class="num"><?= h($para((int)$l['tutar'], (string)$l['pb'])) ?></td>
          <?php else: ?>
          <td class="num" colspan="2"><span class="sc-etiket">Fiyat bekleniyor</span></td>
          <?php endif; ?>
        </tr>
        <?php endforeach; ?>
        <?php if (count($s['satirlar']) > 1): ?>
        <tr class="sc-ara"><td colspan="8">Sevkiyat toplamı</td><td class="num"><?= h(sipui_sayi($s['toplam']['koli'])) ?></td><td class="num"><?= h(siparis_cari_kg($s['toplam']['gram'])) ?></td><td></td><td class="num"><?= $s['tutar'] ? implode('<br>', array_map(static fn($pb, $kr): string => h(siparis_cari_para((int)$kr) . ' ' . $pb), array_keys($s['tutar']), $s['tutar'])) : '—' ?></td></tr>
        <?php endif; ?>
      </tbody>
      <?php endforeach; ?>
      <tbody class="sc-toplam"><tr><td colspan="8">TOPLAM — <?= (int)$oL['sevkiyat'] ?> sevkiyat · fiyat bekleyen: <?= (int)$oB['sevkiyat'] ?></td><td class="num"><?= h(sipui_sayi($oL['koli'])) ?></td><td class="num"><?= h(siparis_cari_kg($oL['gram'])) ?></td><td></td><td class="num"><?= $yukTutar ? implode('<br>', array_map(static fn($pb, $kr): string => h(siparis_cari_para((int)$kr) . ' ' . $pb), array_keys($yukTutar), $yukTutar)) : '—' ?></td></tr></tbody>
      <?php endif; ?>
    </table></div>
    <p class="sc-bilgi">Gelen fiyat = OGL'nin Price Confirmation ile gönderdiği fiyat (iskonto öncesi). İnvoice karşılaştırması ve OGL debit note'ları "Fiyat farkı" sekmesindedir.</p>
  </section>

  <?php /* ───────────── FİYAT FARKI ───────────── */ ?>
  <?= $panelBas('fiyat-farki', 'Fiyat farkı — gelen fiyat ile kesilen fatura', count($farkSev) . ' sevkiyat · tutarlar iskonto SONRASI (net) EUR' . ($faturasiz > 0 ? ' · ' . $faturasiz . ' yüklenmiş fiyatlı sevkiyatın invoice\'u henüz üretilmedi' : '')) ?>
    <div class="sc-tablo-kap"><table class="sc-tablo">
      <thead><tr><th>Yükleme tarihi</th><?= $kimlikBas ?><th>Fatura no</th><th class="num">Kg</th><th class="num">Gelen / kg</th><th class="num">Kesilen / kg</th><th class="num">Fark / kg</th><th class="num">İskonto</th><th class="num">Gelen tutar</th><th class="num">Kesilen tutar</th><th class="num">Fark (gelen − kesilen)</th><th class="num">OGL debit note</th><th class="num">Kalan fark</th></tr></thead>
      <tbody>
      <?php if (!$farkSev): ?><tr><td colspan="16" class="sc-bos">Karşılaştırılacak sevkiyat yok — invoice'u üretilmiş ya da OGL debit note'u eşleşmiş sevkiyat bulunmuyor.</td></tr><?php endif; ?>
      <?php foreach ($farkSev as $s): $kk = $s['karsilastirma']; $d = $s['debit']; ?>
        <?php $gelenKg = $kk !== null ? $agirlikliKg((int)$kk['pc_kurus'], (int)$kk['gram']) : null; $kesKg = $s['fatura']['fiyat'] ?? null; ?>
        <tr>
          <td class="sc-nw"><?= h($tarih($s['tarih'])) ?><?= $s['yuklendi'] ? '' : '<span class="sc-alt"><span class="sc-etiket">Yüklenmedi</span></span>' ?></td><?= $kimlik($s) ?>
          <td class="sc-nw"><?= $s['fatura'] !== null ? $faturaNoDetay($s['fatura']) : '<span class="sc-bos">invoice yok</span>' ?></td>
          <td class="num"><?= $kk !== null ? h(siparis_cari_kg((int)$kk['gram'])) . (($kk['kg_kaynak'] ?? '') === 'invoice' ? '' : '<span class="sc-alt">sipariş kg\'ı</span>') . (!empty($kk['kismi_fiyat']) ? '<span class="sc-alt"><span class="sc-etiket">kısmen fiyatlı</span></span>' : '') . (($kk['kg_sapma_yuzde'] ?? null) !== null && $kk['kg_sapma_yuzde'] > 15 ? '<span class="sc-alt"><span class="sc-etiket">invoice kg %' . (int)$kk['kg_sapma_yuzde'] . ' farklı</span></span>' : '') : '—' ?></td>
          <td class="num"><?= $gelenKg !== null ? h($fiyatKg($gelenKg)) : '—' ?></td>
          <td class="num"><?= $kesKg !== null ? h($fiyatKg((int)$kesKg)) : '—' ?></td>
          <?php if ($gelenKg !== null && $kesKg !== null): $fk = $gelenKg - (int)$kesKg; ?><td class="num <?= $isaretSinif($fk) ?>"><?= h(siparis_cari_fark_metin($fk)) ?></td><?php else: ?><td class="num">—</td><?php endif; ?>
          <td class="num"><?= $kk !== null && (int)$kk['iskonto_100'] > 0 ? h($iskYuzde((int)$kk['iskonto_100'])) : '—' ?></td>
          <td class="num"><?= $kk !== null ? h($para((int)$kk['pc_net_kurus'])) : '—' ?></td>
          <td class="num"><?= $kk !== null ? h($para((int)$kk['fatura_net_kurus'])) : '—' ?></td>
          <td class="num <?= $kk !== null ? $isaretSinif((int)$kk['fark_net_kurus']) : '' ?>"><?= $kk !== null ? h(siparis_cari_para_isaretli((int)$kk['fark_net_kurus'])) : '—' ?></td>
          <td class="num"><?= $d !== null && (int)$d['kurus'] > 0 ? h($para((int)$d['kurus'])) : ($d !== null && (int)$d['diger_kurus'] > 0 ? '' : '—') ?><?php if ($d !== null): ?><?= (int)$d['diger_kurus'] > 0 ? '<span class="sc-alt">diğer nedenli ' . h($para((int)$d['diger_kurus'])) . ' (kalan farka girmez, bakiyeden düşülür)</span>' : '' ?><span class="sc-alt"><?= h(implode(', ', array_map(static fn(array $x): string => (string)($x['no'] ?? ''), (array)$d['liste']))) ?></span><?php endif; ?></td>
          <td class="num <?= $kk !== null ? $isaretSinif((int)$kk['kalan_fark_net_kurus']) : '' ?>"><strong><?= $kk !== null ? h(siparis_cari_para_isaretli((int)$kk['kalan_fark_net_kurus'])) : '—' ?></strong></td>
        </tr>
      <?php endforeach; ?>
      <?php if ($farkSev): ?>
        <tr class="sc-toplam"><td colspan="6">TOPLAM — <?= count($farkSev) ?> sevkiyat (EUR)</td><td class="num"><?= h(siparis_cari_kg($farkTop['gram'])) ?></td><td class="num"><?= ($g = $agirlikliKg((int)$k['gelen_kurus'], (int)$k['gram'])) !== null ? h($fiyatKg($g)) : '—' ?></td><td class="num"><?= ($g2 = $agirlikliKg((int)$k['kesilen_kurus'], (int)$k['gram'])) !== null ? h($fiyatKg($g2)) : '—' ?></td><td class="num"><?= $g !== null && $g2 !== null ? h(siparis_cari_fark_metin($g - $g2)) : '—' ?></td><td></td>
          <td class="num"><?= h($para($farkTop['pc'])) ?></td><td class="num"><?= h($para($farkTop['fa'])) ?></td><td class="num <?= $isaretSinif($farkTop['fark']) ?>"><?= h(siparis_cari_para_isaretli($farkTop['fark'])) ?></td><td class="num"><?= h($para($farkTop['debit'])) ?></td><td class="num <?= $isaretSinif($farkTop['kalan']) ?>"><?= h(siparis_cari_para_isaretli($farkTop['kalan'])) ?></td></tr>
      <?php endif; ?>
      </tbody>
    </table></div>
    <ul class="sc-aciklama">
      <li>Gelen = OGL'nin gönderdiği fiyat (Price Confirmation); Kesilen = Invoice (OGL) ekranında üretilen invoice'taki birim fiyat (sevkiyata birden çok fatura girildiyse — Invoice › Faturalar — faturaların toplamı; Kesilen / kg ağırlıklı ortalamadır, her fatura numarasının altında kendi kg × fiyatı yazar). Birim fiyatlar iskonto öncesidir; Gelen / kg sevkiyatın ağırlıklı ortalamasıdır (Σ tutar ÷ Σ kg).</li>
      <li>Fark = gelen − kesilen: kesilen fatura gelen fiyattan yüksekse EKSİ (fazla faturalanmış), düşükse artı.</li>
      <li>OGL debit note = OGL'nin fiyat farkı için ödemeden düştüğü tutar (iskonto sonrası keser). Kalan fark = fark + debit: sıfır = fark OGL tarafından kapatılmış, eksi = hâlâ fazla faturalanmış.</li>
      <li>Kg = invoice'un net kg'ı (PKL ya da elle girilen net); okunamazsa sipariş kalemlerinden hesaplanan kg kullanılır ve "sipariş kg'ı" yazar. Gelen tutar ağırlıklı gelen fiyat × bu kg'dır.</li>
      <li>Yalnız EUR fiyatlı satırlar karşılaştırılır. Diğer nedenli kesintiler (kalite vb.) kalan farka girmez. "Kısmen fiyatlı" sevkiyatta yalnız fiyatı gelen kalemler sipariş kg'ı ile karşılaştırılır (invoice kg'ına ölçeklenmez).</li>
      <?php if ($farkTop['debit_disi'] > 0): ?><li>TOPLAM'daki OGL debit yalnız karşılaştırılan sevkiyatlarınkidir (Fark + debit = Kalan fark). Karşılaştırılamayan <?= (int)$farkTop['debit_disi_sev'] ?> sevkiyatın (invoice ya da gelen fiyat eksik) fiyat farkı debit'i: <?= h($para($farkTop['debit_disi'], 'EUR')) ?>.</li><?php endif; ?>
    </ul>
  </section>

  <?php /* ───────────── FİYATLANDIRILMIŞ ───────────── */ ?>
  <?= $panelBas('fiyatli', 'Fiyatlandırılmış sevkiyatlar', count($v['fiyatli']) . ' sevkiyat · yüklenmemiş fiyatlı sevkiyatlar dahil ("Yüklenmedi" ile işaretli)') ?>
    <div class="sc-tablo-kap"><table class="sc-tablo">
      <thead><tr><th>Kalibre</th><th>Ürün</th><th class="num">Koli</th><th class="num">Koli kg</th><th class="num">Kg</th><th class="num">Fiyat / koli</th><th class="num">Fiyat / kg</th><th class="num">Tutar</th></tr></thead>
      <?php if (!$v['fiyatli']): ?>
      <tbody><tr><td colspan="8" class="sc-bos">Fiyatlandırılmış sevkiyat yok.</td></tr></tbody>
      <?php else: ?>
      <?php foreach ($v['fiyatli'] as $s): ?>
      <tbody class="sc-grup">
        <tr class="sc-grup-bas"><td colspan="8"><strong>Parti no:</strong> <?= implode(' / ', array_map(static fn($x): string => h((string)$x), (array)($s['parti'] ?? []))) ?: '—' ?> · <strong>Sipariş no:</strong> <?= h($s['order_ref']) ?> · <strong>Alıcı ülke:</strong> <?= h($bos((string)$s['ulke'])) ?> · <strong>Plaka:</strong> <?= h($bos(str_replace("\n", ' / ', siparis_yazdir_plakalar((string)$s['plaka'])))) ?> · Yükleme <?= h($tarih($s['tarih'])) ?> · Fiyat tarihi <?= h($tarih($s['fiyat_tarihi'])) ?><?= ($fnl = siparis_cari_fatura_nolar($s['fatura'] ?? null)) ? ' · <strong>Fatura no:</strong> ' . implode(' / ', array_map(static fn(string $x): string => h($x), $fnl)) : '' ?><?= $s['yuklendi'] ? '' : ' · <span class="sc-etiket">Yüklenmedi</span>' ?></td></tr>
        <?php foreach ($s['satirlar'] as $l): ?>
        <tr>
          <td><?= h($bos($l['kalibre'])) ?></td><td><?= h($bos($l['urun'])) ?></td>
          <td class="num"><?= h(sipui_sayi($l['koli'])) ?></td>
          <td class="num"><?= h(siparis_cari_kg_metin($l['koli_kg'])) ?><?= $yildiz($l['kg_varsayilan']) ?></td>
          <td class="num"><?= h(siparis_cari_kg($l['gram'])) ?></td>
          <?php if ($l['fiyatli']): ?>
          <td class="num<?= $l['baz'] === 'koli' ? ' sc-esas' : '' ?>"><?= h(siparis_cari_fiyat_kisa((int)$l['fiyat_koli']) . ' ' . $l['pb'] . ' / koli') ?></td>
          <td class="num<?= $l['baz'] === 'kg' ? ' sc-esas' : '' ?>"><?= h($fiyatKg((int)$l['fiyat_kg']) . ' ' . $l['pb'] . ' / kg') ?></td>
          <td class="num"><?= h($para((int)$l['tutar'], (string)$l['pb'])) ?></td>
          <?php else: ?>
          <td colspan="3" class="sc-bos">Fiyat yok — tutara dahil değil</td>
          <?php endif; ?>
        </tr>
        <?php endforeach; ?>
        <?php foreach ($s['tutar'] as $pb => $kurus): $ik = (int)($s['iskonto'][$pb] ?? 0);
          $pbS = array_filter($s['satirlar'], static fn(array $l): bool => $l['fiyatli'] && $l['pb'] === $pb);   // v628: yalnız bu PB'nin fiyatlı kalemleri ?>
        <tr class="sc-ara"><td colspan="2">Sevkiyat ara toplamı (<?= h((string)$pb) ?>)</td>
          <td class="num"><?= h(sipui_sayi(array_sum(array_column($pbS, 'koli')))) ?></td><td></td>
          <td class="num"><?= h(siparis_cari_kg(array_sum(array_column($pbS, 'gram')))) ?></td><td colspan="2"></td>
          <td class="num"><?= h($para((int)$kurus, (string)$pb)) ?></td></tr>
        <?php if ($ik !== 0): ?>
        <tr><td colspan="7">İskonto <?= h($iskYuzde((int)$s['iskonto_100'])) ?><?= $s['iskonto_kaynak'] === 'fatura' ? ' (invoice)' : ' (varsayılan)' ?></td><td class="num sc-eksi">−<?= h($para($ik, (string)$pb)) ?></td></tr>
        <tr class="sc-net"><td colspan="7">Net tutar (<?= h((string)$pb) ?>)</td><td class="num"><?= h($para((int)$s['net'][$pb], (string)$pb)) ?></td></tr>
        <?php endif; ?>
        <?php endforeach; ?>
      </tbody>
      <?php endforeach; ?>
      <tbody class="sc-toplam">
      <?php foreach ($v['cari'] as $pb => $c): if ((int)$c['brut'] === 0) continue; ?>
        <tr><td colspan="7">TOPLAM (<?= h((string)$pb) ?>) — brüt <?= h($para((int)$c['brut'], (string)$pb)) ?><?= (int)$c['iskonto'] !== 0 ? ' · iskonto −' . h($para((int)$c['iskonto'], (string)$pb)) : '' ?></td><td class="num"><?= h($para((int)$c['faturalanan'], (string)$pb)) ?></td></tr>
      <?php endforeach; ?>
      </tbody>
      <?php endif; ?>
    </table></div>
    <p class="sc-bilgi">Kalın fiyat belgedeki fiyattır; diğeri koli ağırlığından türetilmiştir. Koli fiyatlı kalemde tutar = koli × belgedeki koli fiyatı (OGL'nin anlaştığı ve ödediği tutar; kg fiyatı yalnız bilgi amaçlı, 4 ondalık); kg fiyatlı kalemde tutar = kg × belgedeki kg fiyatı. Ara toplamın koli/kg'ı yalnız o para biriminin fiyatlı kalemleridir. Satır tutarı kuruşa yuvarlanır; toplamlar yuvarlanmış satırların toplamıdır. İskonto sevkiyat ara toplamına uygulanır (invoice ile aynı: kuruşa yarım yukarı). TOPLAM satırı net tutardır.</p>
  </section>

  <?php /* ───────────── ÖDEMELER ───────────── */ ?>
  <?= $panelBas('odemeler', 'Ödemeler (OGL\'den gelen tahsilatlar)', count($odemeler) . ' ödeme · ödeme tarihi seçilen aralıkta') ?>
    <?= $avizBant ?>
    <p class="sc-bilgi no-print"><?= h(siparis_odeme_aviz_kapsam_notu()) ?></p>
    <?php if ($tahsilatYok): ?><p class="sc-not sc-not-uyari" role="note">Bu liste TÜM alıcıların ve depoların ödemeleridir (OGL ödemeleri alıcıya / depoya ayrılmaz) — <?= $aliciSuzgec ? 'seçili alıcının' : 'bu deponun' ?> tahsilatı değildir.</p><?php endif; ?>
    <div class="sc-tablo-kap"><table class="sc-tablo">
      <thead><tr><th>Tarih</th><th>Açıklama</th><th>Dekont no</th><th class="num">Tutar</th></tr></thead>
      <tbody>
      <?php if (!$odemeler): ?><tr><td colspan="4" class="sc-bos">Bu dönemde ödeme yok.</td></tr><?php endif; ?>
      <?php foreach ($odemeler as $o): ?>
        <tr><td class="sc-nw"><?= h($tarih((string)$o['odeme_tarihi'])) ?></td><td><?= h($bos((string)$o['aciklama'])) ?></td><td class="sc-nw"><?= h($bos((string)$o['dekont_no'])) ?></td>
          <td class="num"><?= h($para((int)$o['tutar_kurus'], (string)$o['para_birimi'])) ?></td></tr>
      <?php endforeach; ?>
      <?php foreach ($odemeTop as $pb => $kr): ?>
        <tr class="sc-toplam"><td colspan="3">TOPLAM (<?= h((string)$pb) ?>)</td><td class="num"><?= h($para((int)$kr, (string)$pb)) ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php if (siparis_odeme_yetkili() && icerik_can('siparis.odeme')): ?><p class="sc-bilgi no-print">Ödeme girişi / iptali: <a href="siparis_odemeler.php">💳 Ödemeler</a> sayfası.</p><?php endif; ?>
  </section>

  <?php /* ───────────── KESİNTİLER ───────────── */ ?>
  <?= $panelBas('kesintiler', 'OGL kesintileri (debit note)', 'Tüm kayıtlı kesintiler — tarih filtresinden bağımsız. Fiyat farkı kesintisi yalnız sevkiyata eşleşince kalan farka girer ve bakiyeyi değiştirmez; diğer nedenli kesintiler (kalite / analiz / düzeltme) belge tarihine göre bakiyeden düşülür.') ?>
    <?= sipui_debit_html($pdo, 300, false, false, $dbtTum, $dbtEsl) ?>
    <?php if (siparis_odeme_yetkili() && icerik_can('siparis.odeme')): ?><p class="sc-bilgi no-print">Kesinti ekleme / sevkiyata bağlama / iptal: <a href="siparis_odemeler.php#odDebit">💳 Ödemeler › OGL kesintileri</a>.</p><?php endif; ?>
  </section>
</div>
<script src="assets/siparis_cari.js?v=<?= $jsV ?>" defer></script>
<?php render_footer(); ?>
