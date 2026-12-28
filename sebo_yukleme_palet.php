<?php
// =========================================================
// sebo_yukleme_palet.php?ref=REF — SEBO araç yüklemesine palet ekle / çıkar, palet fişsiz palet ekle / düzelt / sil (v762), yüklemeyi iptal et (v709)
// GET: ekran · POST (CSRF): islem = degistir | iptal | geri_al | goruldu → config/sebo_yukleme_palet.php (kuyruk → köprü → SEBO).
// Kapı: sebo_ypl_can() (içerik izni ui.sebo.yukleme_palet, VARSAYILAN KAPALI) + SEBO yüklemesini görme kapısı (syk_gorebilir) + kayıt kilidi.
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/helpers.php';
require_once __DIR__ . '/config/sebo_yukleme_kayit.php';
require_once __DIR__ . '/config/sebo_yukleme_palet.php';
$auth_user = require_login();
$pdo = db();
if (!syk_gorebilir($pdo) || !sebo_ypl_can()) forbidden('SEBO araç yüklemesinin paletlerini değiştirme yetkiniz yok.');
$post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$ref = (int)($post ? ($_POST['ref'] ?? 0) : ($_GET['ref'] ?? 0));
$b = sebo_yukleme_hazir($pdo) ? sebo_ypl_baslik($pdo, $ref) : null;
if ($b === null) { http_response_code(404); render_header('Araç yüklemesi'); echo '<div class="card empty">Araç yüklemesi bulunamadı. <a href="records.php">Yükleme Planları</a></div>'; render_footer(); exit; }
$yerel = syk_kayit_id($pdo, $ref);
$kilitli = false;
if ($yerel !== null && !can('records.unlock')) {
    $st = $pdo->prepare('SELECT locked_at FROM loading_records WHERE id = ?');
    $st->execute([$yerel]);
    $kilitli = !empty($st->fetchColumn());
}
$gorunum = 'record_view.php?sebo=' . $ref;
$uid = (int)$auth_user['id'];

if ($post) {
    csrf_check($_POST['csrf'] ?? null);
    $islem = (string)($_POST['islem'] ?? '');
    $tam = static fn(mixed $x): array => is_array($x) ? array_values(array_filter(array_map(static fn(mixed $v): int => is_scalar($v) ? (int)$v : 0, $x), static fn(int $v): bool => $v > 0)) : [];
    try {
        if ($kilitli) throw new InvalidArgumentException('Bu kayıt kilitli. Önce kilidini açtırın.');
        if ($islem === 'geri_al') {
            if (!sebo_ypl_geri_al($pdo, $ref)) throw new InvalidArgumentException('Değişiklik şu an SEBO\'ya yazılıyor; geri alınamadı.');
            set_flash('success', 'Değişiklik geri alındı, SEBO\'ya yazılmayacak.');
        } elseif ($islem === 'goruldu') {
            sebo_duzeltme_goruldu($pdo, SEBO_YPL_MODUL, $ref, (int)($_POST['id'] ?? 0));
        } elseif ($islem === 'degistir') {
            sebo_ypl_kaydet($pdo, $ref, 'degistir', $tam($_POST['cikan'] ?? null), $tam($_POST['eklenen'] ?? null), $uid, is_array($_fz = json_decode(is_string($_POST['fissiz'] ?? null) ? $_POST['fissiz'] : '[]', true)) ? $_fz : []);
        } elseif ($islem === 'iptal') {
            if (($_POST['onay'] ?? '') !== '1') throw new InvalidArgumentException('Yüklemeyi iptal etmek için onay kutusunu işaretleyin.');
            sebo_ypl_kaydet($pdo, $ref, 'iptal', [], [], $uid);
        } else {
            throw new InvalidArgumentException('Bilinmeyen işlem.');
        }
        header('Location: ' . ($islem === 'degistir' || $islem === 'iptal' ? $gorunum : 'sebo_yukleme_palet.php?ref=' . $ref));
    } catch (InvalidArgumentException $e) {
        set_flash('error', $e->getMessage());
        header('Location: sebo_yukleme_palet.php?ref=' . $ref);
    }
    exit;
}

$kapali = $kilitli ? 'Bu kayıt kilitli. Önce kilidini açtırın.' : (!sebo_ypl_acik($pdo) ? 'SEBO\'ya yazma kapalı (yönetici: SEBO Gönderim › Ayarlar).' : sebo_ypl_kapali($b));
if ($kapali === '' && sebo_gonderim_kullanici($pdo, $uid) === null) $kapali = 'Kullanıcınızın SEBO karşılığı yok (SEBO Eşleme › Kullanıcı sekmesinde eşleyin).';
$durum = sebo_ypl_durumu($pdo, $ref);
$acik = $kapali === '' && !isset($durum['asama']);
$satirlar = sebo_ypl_satirlar($pdo, $ref);
$adaylar = $acik ? sebo_yukleme_palet_adaylari($pdo) : [];
$mesgul = $adaylar ? sebo_ypl_mesgul($pdo, array_map(static fn(array $a): int => (int)$a['sebo_ref'], $adaylar)) : [];
$adaylar = array_values(array_filter($adaylar, static fn(array $a): bool => $a['kilitli_gonderim'] === null && !isset($mesgul[(int)$a['sebo_ref']])));
$parti = (string)$b['parti_no'];
usort($adaylar, static fn(array $x, array $y): int => [(string)$y['parti_no'] === $parti, (string)$y['tarih'], (int)$y['belge_no']] <=> [(string)$x['parti_no'] === $parti, (string)$x['tarih'], (int)$x['belge_no']]);
$fis = sebo_yukleme_palet_ozetleri($pdo, array_map(static fn(array $s): int => (int)($s['paletfisi_ref'] ?? 0), $satirlar));
$kart = sebo_palet_kart_cozum($pdo, array_merge([$b], $satirlar, $adaylar), [['cari', 'cari_ref'], ['stok', 'stok_ref'], ['ambalaj', 'ambalaj_ref'], ['palet', 'palet_ref']]);
$kad = static function (string $tur, mixed $r) use ($kart): string {
    $k = $kart[$tur][(string)(int)$r] ?? null;
    return $k === null ? ((int)$r > 0 ? '#' . (int)$r : '—') : ((string)($k['eslesen'] ?? '') !== '' ? (string)$k['eslesen'] : ((string)$k['ad'] !== '' ? (string)$k['ad'] : (string)$k['kod']));
};
$fissiz = array_values(array_filter($satirlar, static fn(array $s): bool => (int)($s['paletfisi_ref'] ?? 0) === 0));
$fisli = array_values(array_filter($satirlar, static fn(array $s): bool => (int)($s['paletfisi_ref'] ?? 0) > 0));
$fzKart = $acik ? sebo_ypl_kartlar($pdo, $fissiz) : [];
$tarih = static fn(mixed $t): string => ($z = strtotime((string)$t)) ? date('d.m.Y', $z) : '—';

header('Cache-Control: no-store');
render_header('Paletleri Değiştir');
?>
<link rel="stylesheet" href="assets/sebo_esleme.css?v=<?= h(APP_SURUM) ?>">
<div class="sebo-sayfa ypl-sayfa">
<div class="page-head">
    <div>
        <h1>Paletleri Değiştir</h1>
        <p class="muted">Araç yüklemesi <?= (int)$b['belge_no'] ?> · <?= h($kad('cari', $b['cari_ref'])) ?> · <?= h($tarih($b['tarih'])) ?> · Parti <?= h($parti !== '' ? $parti : '—') ?> · <?= h((string)$b['plaka']) ?></p>
    </div>
    <div class="page-head-actions"><a class="btn" href="<?= h($gorunum) ?>">← Yükleme</a></div>
</div>
<?php render_flash(); ?>
<?php if ($durum !== null): ?>
<div class="flash flash-<?= h($durum['tur']) ?>" data-ypl-durum="<?= h($durum['asama'] ?? 'hata') ?>"><?= h($durum['metin']) ?>
    <?php if (($durum['asama'] ?? '') === 'kuyrukta' || isset($durum['id'])): ?>
    <form method="post" class="sebo-satir-form"><input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>"><input type="hidden" name="ref" value="<?= $ref ?>">
        <?php if (isset($durum['id'])): ?><input type="hidden" name="id" value="<?= $durum['id'] ?>"><button class="btn btn-sm" name="islem" value="goruldu">Tamam</button>
        <?php else: ?><button class="btn btn-sm" name="islem" value="geri_al">Değişikliği geri al</button><?php endif; ?>
    </form>
    <?php endif; ?>
</div>
<?php endif; ?>
<?php if ($kapali !== ''): ?><div class="flash flash-error"><?= h($kapali) ?></div><?php endif; ?>

<form method="post" id="yplForm">
<input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>"><input type="hidden" name="ref" value="<?= $ref ?>">
<div class="card">
    <h2>Palet fişli paletler (<?= count($fisli) ?>)</h2>
    <?php if ($acik && $fisli): ?><p class="muted">Çıkarmak istediğiniz paletleri işaretleyin. Palet fişi silinmez, yeniden yüklenebilir hâle gelir.</p><?php endif; ?>
    <?php if (!$fisli): ?><p class="empty">Bu yüklemede palet fişli palet yok.</p><?php else: ?>
    <div class="table-wrap"><table class="data-table tablo-kart ypl-tablo">
        <thead><tr><th>Palet fişi</th><th>Ürün</th><th>Kasa cinsi</th><th class="sayi">Kasa</th><th class="sayi">Brüt KG</th><th class="sayi">Net KG</th></tr></thead>
        <tbody>
        <?php foreach ($fisli as $s): $pf = (int)($s['paletfisi_ref'] ?? 0); $no = (string)($fis[$pf]['belge_no'] ?? ''); ?>
        <tr><td data-label=""><label class="ypl-sec"><?php if ($acik && $pf > 0): ?><input type="checkbox" name="cikan[]" value="<?= $pf ?>" data-net="<?= (float)$s['safi'] ?>"><?php endif; ?><span><?= h($no !== '' ? $no : 'REF ' . $pf) ?></span></label></td>
            <td><?= h($kad('stok', $s['stok_ref'])) ?></td><td><?= h($kad('ambalaj', $s['ambalaj_ref'])) ?></td>
            <td class="sayi"><?= h(fmt_kg((float)$s['adet'])) ?></td><td class="sayi"><?= h(fmt_kg((float)$s['darali'])) ?></td><td class="sayi"><?= h(fmt_kg((float)$s['safi'])) ?></td></tr>
        <?php endforeach; ?>
        </tbody></table></div>
    <?php endif; ?>
</div>
<?php if ($fissiz || $acik): ?>
<div class="card" id="fissiz">
    <div class="ypl-bas"><h2>Palet fişsiz paletler (<span id="yplFzSay"><?= count($fissiz) ?></span>)</h2>
        <?php if ($acik): ?><button type="button" class="btn" id="yplFzEkle">+ Fişsiz palet ekle</button><?php endif; ?></div>
    <p class="empty" id="yplFzYok"<?= $fissiz ? ' hidden' : '' ?>>Bu yüklemede palet fişsiz palet yok.</p>
    <div class="table-wrap"<?= $fissiz ? '' : ' hidden' ?> id="yplFzKap"><table class="data-table tablo-kart ypl-tablo" id="yplFz">
        <thead><tr><th>Palet no</th><th>Ürün</th><th>Kasa cinsi</th><th>Palet tipi</th><th class="sayi">Kasa</th><th class="sayi">Brüt KG</th><th class="sayi">Dara KG</th><th class="sayi">Net KG</th><th>Açıklama</th></tr></thead>
        <tbody>
        <?php foreach ($fissiz as $s): ?>
        <tr data-ref="<?= (int)$s['sebo_ref'] ?>"><td data-label=""><?php if ($acik): ?><button type="button" class="ypl-no"><?= (int)$s['satir_no'] ?></button><?php else: ?><?= (int)$s['satir_no'] ?><?php endif; ?></td>
            <td><?= h($kad('stok', $s['stok_ref'])) ?></td><td><?= h($kad('ambalaj', $s['ambalaj_ref'])) ?></td><td><?= h($kad('palet', $s['palet_ref'])) ?></td>
            <td class="sayi"><?= h(fmt_kg((float)$s['adet'])) ?></td><td class="sayi"><?= h(fmt_kg((float)$s['darali'])) ?></td><td class="sayi"><?= h(fmt_kg((float)$s['dara'])) ?></td><td class="sayi"><?= h(fmt_kg((float)$s['safi'])) ?></td>
            <td><?= h((string)$s['aciklama']) ?></td></tr>
        <?php endforeach; ?>
        </tbody></table></div>
    <input type="hidden" name="fissiz" id="yplFzVeri" value="[]">
</div>
<?php endif; ?>
<?php if ($acik): ?>
<div class="card">
    <h2>Eklenebilecek paletler (<?= count($adaylar) ?>)</h2>
    <?php if (!$adaylar): ?><p class="empty">Boşta palet fişi yok. Yeni fişi Palet Fişleri'nden ekleyin; SEBO'ya yazılınca burada görünür.</p><?php else: ?>
    <p><input type="search" id="yplAra" class="ypl-ara" placeholder="FİŞ NO, PARTİ, ÜRÜN, MÜŞTERİ" aria-label="Palet ara"></p>
    <div class="table-wrap ypl-kaydir"><table class="data-table tablo-kart ypl-tablo" id="yplAday">
        <thead><tr><th>Palet fişi</th><th>Tarih</th><th>Parti</th><th>Müşteri</th><th>Ürün</th><th>Kasa cinsi</th><th class="sayi">Kasa</th><th class="sayi">Brüt KG</th><th class="sayi">Net KG</th></tr></thead>
        <tbody>
        <?php foreach ($adaylar as $a): ?>
        <tr><td data-label=""><label class="ypl-sec"><input type="checkbox" name="eklenen[]" value="<?= (int)$a['sebo_ref'] ?>" data-net="<?= (float)$a['safi'] ?>"><span><?= (int)$a['belge_no'] ?></span></label></td>
            <td><?= h($tarih($a['tarih'])) ?></td><td><?= h((string)$a['parti_no']) ?></td><td><?= h($kad('cari', $a['cari_ref'])) ?></td>
            <td><?= h($kad('stok', $a['stok_ref'])) ?></td><td><?= h($kad('ambalaj', $a['ambalaj_ref'])) ?></td>
            <td class="sayi"><?= h(fmt_kg((float)$a['adet'])) ?></td><td class="sayi"><?= h(fmt_kg((float)$a['darali'])) ?></td><td class="sayi"><?= h(fmt_kg((float)$a['safi'])) ?></td></tr>
        <?php endforeach; ?>
        </tbody></table></div>
    <p class="empty" id="yplYok" hidden>Aramaya uyan palet yok.</p>
    <?php endif; ?>
</div>
<div class="ypl-cubuk"><span id="yplOzet" aria-live="polite">Seçim yok</span><button class="btn btn-primary" name="islem" value="degistir" id="yplKaydet" disabled>Kaydet</button></div>
<?php endif; ?>
</form>
<?php if ($acik): ?>
<form method="post" class="card ypl-iptal"><input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>"><input type="hidden" name="ref" value="<?= $ref ?>">
    <h2>Yüklemeyi iptal et</h2>
    <p class="muted">Yükleme SEBO'da İptal olur, paletlerin hepsi boşa çıkar. Bu işlem geri alınamaz.</p>
    <div class="sebo-dugmeler"><label class="ypl-sec"><input type="checkbox" name="onay" value="1" required><span>İptal etmek istiyorum</span></label>
    <button class="btn btn-danger" name="islem" value="iptal">Yüklemeyi iptal et</button></div>
</form>
<div id="yplPen" class="pm-overlay" data-enb="<?= $satirlar ? max(array_map(static fn(array $s): int => (int)$s['satir_no'], $satirlar)) : 0 ?>" style="display:none" role="dialog" aria-modal="true" aria-labelledby="yplPenBas">
  <div class="pm-dialog pm-palet">
    <div class="pm-header"><h2 class="pm-title" id="yplPenBas">Fişsiz palet</h2><button type="button" class="pm-close" data-kapat aria-label="Kapat">✕</button></div>
    <div class="pm-body">
      <div class="pm-grid">
        <label class="pm-label"><span>Palet No</span><input type="text" inputmode="numeric" data-a="satir_no" maxlength="5"></label>
        <?php foreach (['palet' => 'Palet Tipi', 'ambalaj' => 'Kasa Cinsi', 'stok' => 'Ürün'] as $tur => $et): ?>
        <div class="pm-label"><span><?= $et ?><?= $tur === 'stok' ? ' <span class="req">*</span>' : '' ?></span>
          <select data-a="<?= $tur ?>_ref" data-arama aria-label="<?= $et ?>"><option value="">-- seçiniz --</option><?php foreach ($fzKart[$tur] as $r => $k): ?><option value="<?= $r ?>" data-kg="<?= h($k['kg']) ?>"><?= h($k['ad']) ?></option><?php endforeach; ?></select></div>
        <?php endforeach; ?>
        <label class="pm-label pm-span2"><span>Açıklama</span><input type="text" data-a="aciklama" maxlength="<?= SEBO_FISSIZ_ACIKLAMA ?>"></label>
      </div>
      <div class="pm-tartim">
        <label class="pm-label"><span>Kasa Adeti <span class="req">*</span></span><input type="text" inputmode="numeric" class="num kasa-adeti" data-a="adet" maxlength="6"></label>
        <label class="pm-label"><span>Brüt KG <span class="req">*</span></span><input type="text" inputmode="numeric" class="num brut-kg" data-a="darali" maxlength="8"></label>
        <label class="pm-label"><span>Dara KG</span><input type="text" inputmode="numeric" class="num" data-a="dara" maxlength="8"></label>
        <div class="pm-label"><span>Net KG</span><output class="pm-sonuc pm-sonuc-net" id="yplPenNet">0</output></div>
      </div>
      <div class="pm-hata" id="yplPenHata" role="alert" hidden></div>
    </div>
    <div class="pm-footer"><button type="button" class="btn btn-danger pm-del-btn" id="yplPenSil">✕ Paleti Sil</button><button type="button" class="btn btn-ghost" data-kapat>Vazgeç</button><button type="button" class="btn btn-primary" id="yplPenTamam">Tamam</button></div>
  </div>
</div>
<script id="yplFzJson" type="application/json"><?= json_encode(array_map(static fn(array $s): array => ['ref' => (int)$s['sebo_ref'], 'satir_no' => (int)$s['satir_no'], 'stok_ref' => (int)$s['stok_ref'], 'ambalaj_ref' => (int)$s['ambalaj_ref'], 'palet_ref' => (int)$s['palet_ref'],
    'adet' => (int)round((float)$s['adet']), 'darali' => (int)round((float)$s['darali']), 'dara' => (int)round((float)$s['dara']), 'plt_dara' => (float)$s['plt_dara'], 'amb_dara' => (float)$s['amb_dara'], 'aciklama' => (string)$s['aciklama']], $fissiz), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?></script>
<script>
(function () {
    var f = document.getElementById('yplForm'), oz = document.getElementById('yplOzet'), k = document.getElementById('yplKaydet');
    var kg = function (n) { return Math.round(n).toLocaleString('tr-TR').replace(/\./g, ' '); };
    var say = function (ad) { var l = [].slice.call(f.querySelectorAll('input[name="' + ad + '[]"]')); var s = l.filter(function (x) { return x.checked; });
        return { n: s.length, hepsi: l.length, net: s.reduce(function (t, x) { return t + parseFloat(x.dataset.net || 0); }, 0) }; };
    var toplam = <?= count($satirlar) ?>;
    function guncelle() {
        var c = say('cikan'), e = say('eklenen'), p = [], z = window.yplFissiz ? window.yplFissiz() : { ekle: 0, duzelt: 0, sil: 0 };
        if (e.n) p.push(e.n + ' palet eklenecek (' + kg(e.net) + ' kg)');
        if (c.n) p.push(c.n + ' palet çıkacak (' + kg(c.net) + ' kg)');
        if (z.ekle) p.push(z.ekle + ' fişsiz palet eklenecek');
        if (z.duzelt) p.push(z.duzelt + ' fişsiz palet düzeltilecek');
        if (z.sil) p.push(z.sil + ' fişsiz palet silinecek');
        var bos = toplam - c.n + e.n + z.ekle - z.sil < 1;
        oz.textContent = bos ? 'En az bir palet kalmalı' : (p.join(' · ') || 'Seçim yok');
        k.disabled = bos || !p.length;
        f.querySelectorAll('input[type=checkbox]').forEach(function (x) { x.closest('tr').classList.toggle(x.name === 'cikan[]' ? 'ypl-cikar' : 'ypl-ekle', x.checked); });
    }
    f.addEventListener('change', guncelle);
    var ara = document.getElementById('yplAra');
    if (ara) {
        var tr = [].slice.call(document.querySelectorAll('#yplAday tbody tr')), up = function (s) { return s.toLocaleUpperCase('tr-TR'); };
        tr.forEach(function (r) { r._m = up(r.textContent); });
        ara.addEventListener('input', function () {
            var q = up(ara.value.trim()).split(/\s+/), g = 0;
            tr.forEach(function (r) { r.hidden = !q.every(function (w) { return r._m.indexOf(w) >= 0; }); if (!r.hidden) g++; });
            document.getElementById('yplYok').hidden = g > 0;
        });
        ara.addEventListener('keydown', function (e) { if (e.key === 'Enter') e.preventDefault(); });
    }
    window.yplGuncelle = guncelle;
    guncelle();
})();
</script>
<script src="assets/sebo_fissiz.js?v=<?= h(APP_SURUM) ?>" defer></script>
<?php elseif (isset($durum['asama'])): ?>
<script>setTimeout(function () { location.reload(); }, 5000);</script>
<?php endif; ?>
</div>
<?php render_footer(); ?>
