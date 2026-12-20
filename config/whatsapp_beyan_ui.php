<?php
// =========================================================
// config/whatsapp_beyan_ui.php — WhatsApp Beyan sayfasının (whatsapp_beyan_aktar.php) sekme çizimleri (v683)
//
// Yalnız HTML basar; veri ve yetki kararları sayfadan gelir ($c dizisi). Yazma YOK.
// Sekmeler: mesajlar (beyan inceleme kuyruğu + taslak onayı) · dinleyici (durum/QR, gruplar, dinleyici kaydı) ·
// ayarlar (yalnız yönetici: dinleyici anahtarı, mesajların düşeceği kullanıcı, yapay zekâ, Köprü programı).
// Sınıflar wad-/wab- önekli (reklam engelleyici süzgecine takılan ad/ads/banner parçası YOK). Stil: assets/wa_dinleyici.css.
// =========================================================
declare(strict_types=1);

const WAB_URL = 'whatsapp_beyan_aktar.php';

/** v690: çok ürünlü beyanda üst düzey formdan çıkan (kalem kartlarına taşınan) alanlar. */
const WAB_KALEM_UST_ALANLAR = ['product_name', 'product_variety', 'hks_urun_id', 'pallet_count', 'crate_count', 'crate_type', 'gross_kg', 'net_kg'];

/** cw_bridge_messages durumları: [etiket, rozet sınıfı]. */
function wab_mesaj_durumlari(): array
{
    return [
        'parsed'        => ['İnceleme bekliyor', 'wad-uyari'],
        'draft_created' => ['Taslak açıldı', 'wad-iyi'],
        'duplicate'     => ['Mükerrer', ''],
        'error'         => ['Hata', 'wad-kotu'],
        'rejected'      => ['Beyan değil', ''],
        'resim_bekliyor'=> ['Resim: beyan mesajı bekleniyor', 'wad-uyari'],   // v686
        'resim_birlesti'=> ['Resim beyana eklendi', ''],
    ];
}

function wab_tarih(?string $t): string
{
    $z = strtotime((string)$t);
    return $z ? date('d.m.Y H:i', $z) : '—';
}

/**
 * Liste önizlemesi: boş satırlar atılır, satırlar " · " ile tek satıra dizilir, boşluklar sadeleşir,
 * $azami karakterde kesilir (… eklenir). Tam metin İncele'de görünür.
 */
function wab_onizleme(string $metin, int $azami = 140): string
{
    if (!mb_check_encoding($metin, 'UTF-8')) $metin = mb_convert_encoding($metin, 'UTF-8', 'UTF-8');   // bozuk bayt önizlemeyi boşaltmasın
    $satirlar = preg_split('/\R/u', $metin) ?: [$metin];
    $satirlar = array_values(array_filter(array_map(static fn(string $x): string => trim((string)preg_replace('/\s+/u', ' ', $x)), $satirlar), static fn(string $x): bool => $x !== ''));
    $tek = implode(' · ', $satirlar);
    return mb_strlen($tek, 'UTF-8') > $azami ? rtrim(mb_substr($tek, 0, $azami, 'UTF-8')) . '…' : $tek;
}

/** Dinleyiciden son haberin üzerinden geçen süre ("3 saattir haber yok" gibi). */
function wab_haber_yok_metni(?string $sonNabiz, ?int $simdi = null): string
{
    $t = strtotime((string)$sonNabiz);
    if (!$t) return 'haber yok';
    $dk = max(0, intdiv(($simdi ?? time()) - $t, 60));
    if ($dk < 60) return $dk . ' dakikadır haber yok';
    if ($dk < 1440) return intdiv($dk, 60) . ' saattir haber yok';
    return intdiv($dk, 1440) . ' gündür haber yok';
}

function wab_csrf(): string
{
    return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
}

/** Mesajlar sekmesi: süzgeç çipleri + liste. */
function wab_mesajlar_sekme(array $c): void
{
    $durumlar = wab_mesaj_durumlari();
    $sayilar = $c['sayilar'];
    $toplam = array_sum($sayilar);
    ?>
<div class="card" id="mesajlar">
  <h2>Gelen beyan mesajları</h2>
  <p class="muted">Dinleyicinin yakalayıp yapay zekâ ile ayrıştırdığı mesajlar. <strong>İncele</strong> ile alanları kontrol edin; onayınızla beyan taslağı açılır (HKS'ye bildirim gitmez).</p>
  <div class="wad-suzgec" role="navigation" aria-label="Durum süzgeci">
    <?php foreach ($durumlar as $d => [$et]): ?>
      <a class="pill <?= $c['suzgec'] === $d ? 'active' : '' ?>" href="<?= WAB_URL ?>?durum=<?= h($d) ?>"><?= h($et) ?> <span class="wab-sayi"><?= (int)($sayilar[$d] ?? 0) ?></span></a>
    <?php endforeach; ?>
    <a class="pill <?= $c['suzgec'] === 'hepsi' ? 'active' : '' ?>" href="<?= WAB_URL ?>?durum=hepsi">Tümü <span class="wab-sayi"><?= (int)$toplam ?></span></a>
  </div>
  <div class="table-wrap"><table class="data-table tablo-kart">
    <thead><tr><th>Grup</th><th>Gönderen</th><th>Mesaj</th><th>Parti</th><th>Güven</th><th>Durum</th><th></th></tr></thead>
    <tbody>
    <?php if (!$c['mesajlar']): ?>
      <tr><td colspan="7" class="empty"><?= $c['suzgec'] === 'parsed'
          ? 'İnceleme bekleyen mesaj yok. Dinleyici seçili gruplarda yeni beyan yakaladığında burada görünür.'
          : 'Bu durumda mesaj yok.' ?></td></tr>
    <?php endif; ?>
    <?php foreach ($c['mesajlar'] as $m): [$dEt, $dSinif] = $durumlar[(string)$m['status']] ?? [(string)$m['status'], '']; ?>
      <tr>
        <td><strong><?= h((string)$m['chat_name']) ?></strong><div class="muted"><?= h(wab_tarih($m['message_timestamp'] ?: $m['created_at'])) ?></div></td>
        <td><?= h((string)($m['sender_name'] ?: '')) ?></td>
        <td><div class="wad-onizleme"><?= h(wab_onizleme((string)$m['raw_text'])) ?></div>
          <?php if ((string)($m['error_message'] ?? '') !== ''): ?><div class="wab-hata-yazi"><?= h((string)$m['error_message']) ?></div><?php endif; ?></td>
        <td><?= h((string)($m['reference_key'] ?? '')) ?></td>
        <td class="sayi"><?= $m['ai_confidence'] !== null ? '%' . (int)$m['ai_confidence'] : '' ?></td>
        <td><span class="wad-rozet <?= h($dSinif) ?>"><?= h($dEt) ?></span></td>
        <td>
          <?php if ($m['declaration_id'] !== null): ?>
            <a class="btn btn-sm" href="beyan_view.php?id=<?= (int)$m['declaration_id'] ?>">Beyan #<?= (int)$m['declaration_id'] ?></a>
          <?php else: ?>
            <a class="btn btn-sm <?= (string)$m['status'] === 'parsed' ? 'btn-primary' : '' ?>" href="<?= WAB_URL ?>?incele=<?= (int)$m['id'] ?>#inceleme"><?= (string)$m['status'] === 'parsed' ? 'İncele' : 'Ayrıntı' ?></a>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php if (count($c['mesajlar']) >= $c['limit']): ?><p class="muted" style="margin:10px 0 0;">En yeni <?= (int)$c['limit'] ?> mesaj gösteriliyor.</p><?php endif; ?>
</div>
<?php
}

/** v690: kalem (ürün satırı) alanları — inceleme ekranında çok ürünlü beyanın her ürünü bu alanlarla düzenlenir. */
function wab_kalem_alanlari(): array
{
    return [
        'product_name'    => ['Ürün Adı', ''],
        'product_variety' => ['Ürün Çeşidi', ''],
        'pallet_count'    => ['Palet', 'numeric'],
        'crate_count'     => ['Kasa Adedi', 'numeric'],
        'crate_type'      => ['Kasa Cinsi', ''],
        'gross_kg'        => ['Brüt KG', 'decimal'],
        'net_kg'          => ['Net KG', 'decimal'],
    ];
}

/** Kalem değeri → kutu metni (KG/adet tam sayıysa virgülsüz; boş/null → ''). */
function wab_kalem_deger($v): string
{
    if ($v === null || $v === '') return '';
    if (is_int($v) || (is_float($v) && floor($v) === $v)) return (string)(int)$v;
    if (is_float($v)) return str_replace('.', ',', (string)$v);   // 12.5 → "12,5" (nokta binlik sanılmasın)
    return is_scalar($v) ? trim((string)$v) : '';
}

/** Kalemlerin toplamı (palet/kasa/brüt/net); ekrandaki toplam şeridi için. Sayı olmayan değer atlanır. */
function wab_kalem_toplam(array $kalemler): array
{
    $t = ['pallet_count' => 0.0, 'crate_count' => 0.0, 'gross_kg' => 0.0, 'net_kg' => 0.0];
    foreach ($kalemler as $k) {
        foreach ($t as $a => $_) {
            try {   // kaydedilenle aynı kural (beyan_num_or_null): virgül ondalık, nokta yalnız üçlü gruplarda binlik
                $t[$a] += (float)(beyan_num_or_null(str_replace(' ', '', wab_kalem_deger($k[$a] ?? ''))) ?? 0);
            } catch (InvalidArgumentException $e) {
                // sayı değil → toplamda atlanır (kayıtta doğrulama hatası verir)
            }
        }
    }
    return $t;
}

/**
 * v690: Çok ürünlü beyanın kalem bölümü (her ürün ayrı kart; ekle/kaldır). Alan adları `k[N][alan]`;
 * sunucu beyan_kalem_ek_oku + beyan_kalem_listesi_dogrula ile okur (istemciye güvenilmez).
 * $hksGoster/$hksYaz: HKS ürün kutusu (beyanın hks yetki grubu).
 */
function wab_kalem_bolumu(array $kalemler, array $hksUrunler, bool $hksGoster, bool $hksYaz, bool $tabloHazir): void
{
    $alanlar = wab_kalem_alanlari();
    $kutu = static function (string $n, array $k) use ($alanlar, $hksUrunler, $hksGoster, $hksYaz): string {
        $h = '<div class="wab-kalem" data-wab-kalem><div class="wab-kalem-bas"><span class="wab-kalem-no" data-wab-kalem-no>Ürün</span>'
           . '<button type="button" class="btn btn-sm" data-wab-kalem-kaldir>Kaldır</button></div><div class="wab-form">';
        foreach ($alanlar as $a => [$etiket, $mod]) {
            $fid = 'wabk_' . $n . '_' . $a;
            $h .= '<div class="wab-alan"><label for="' . h($fid) . '">' . h($etiket) . '</label>'
                . '<input type="text" id="' . h($fid) . '" name="k[' . h($n) . '][' . h($a) . ']" value="' . h(wab_kalem_deger($k[$a] ?? '')) . '"'
                . ($mod !== '' ? ' inputmode="' . h($mod) . '" data-wab-toplam="' . h($a) . '"' : '') . ' autocomplete="off"></div>';
            if ($a === 'product_name' && $hksGoster) {
                $sec = (string)($k['hks_urun_id'] ?? '');
                $hid = 'wabk_' . $n . '_hks_urun_id';
                $h .= '<div class="wab-alan"><label for="' . h($hid) . '">HKS Ürün</label>'
                    . '<select id="' . h($hid) . '" name="k[' . h($n) . '][hks_urun_id]"' . ($hksYaz ? '' : ' disabled') . '>'
                    . '<option value="">— otomatik / seçilmedi —</option>';
                foreach ($hksUrunler as $u) {
                    $uid = (string)($u['id'] ?? '');
                    $h .= '<option value="' . h($uid) . '"' . ($uid !== '' && $uid === $sec ? ' selected' : '') . '>' . h((string)($u['ad'] ?? '')) . '</option>';
                }
                $h .= '</select></div>';
            }
        }
        return $h . '</div></div>';
    };
    $top = wab_kalem_toplam($kalemler);
    ?>
  <div class="wab-kalemler" data-wab-kalemler data-max="<?= (int)BEYAN_KALEM_MAX ?>">
    <?php if (!$tabloHazir): ?>
      <div class="flash flash-error" role="alert">Bu mesajda birden çok ürün var, ama beyan kalem tablosu kurulu değil.
        Taslak açmak için yönetici <strong>migrate.php › Beyan Kalemleri</strong> kartını çalıştırmalı
        (beklemeden açmak gerekirse fazla ürün kartlarını kaldırıp toplamı tek karta girin).</div>
    <?php endif; ?>
    <p class="muted wab-not">Mesajda <strong data-wab-kalem-sayi><?= count($kalemler) ?></strong> ürün bulundu. Her ürün beyana ayrı kalem olarak yazılır; kontrol edip düzeltin.</p>
    <div data-wab-kalem-liste>
      <?php foreach (array_values($kalemler) as $i => $k) echo $kutu((string)$i, is_array($k) ? $k : []); ?>
    </div>
    <template data-wab-kalem-sablon><?= $kutu('__N__', []) ?></template>
    <div class="wab-kalem-alt">
      <button type="button" class="btn btn-sm" data-wab-kalem-ekle>＋ Ürün ekle</button>
      <span class="wab-kalem-toplam" data-wab-kalem-toplam>Toplam:
        <span data-t="pallet_count"><?= (int)$top['pallet_count'] ?></span> palet ·
        <span data-t="crate_count"><?= (int)$top['crate_count'] ?></span> kasa ·
        brüt <span data-t="gross_kg"><?= (int)round($top['gross_kg']) ?></span> kg ·
        net <span data-t="net_kg"><?= (int)round($top['net_kg']) ?></span> kg</span>
    </div>
  </div>
  <script>
  (function () {
    var kap = document.querySelector('[data-wab-kalemler]');
    if (!kap) return;
    var liste = kap.querySelector('[data-wab-kalem-liste]');
    var sablon = kap.querySelector('[data-wab-kalem-sablon]');
    var sayac = liste.children.length;
    var max = parseInt(kap.getAttribute('data-max'), 10) || 20;
    function sayi(v) {
      // sunucuyla aynı kural (beyan_num_or_null): virgül ondalık, nokta yalnız üçlü gruplarda binlik
      v = String(v || '').replace(/\s/g, '');
      if (/^\d{1,3}(\.\d{3})+(,\d{1,3})?$/.test(v)) v = v.replace(/\./g, '');
      else if (!/^\d+([.,]\d{1,3})?$/.test(v)) return 0;
      var n = parseFloat(v.replace(',', '.')); return isNaN(n) ? 0 : n;
    }
    function yenile() {
      var bloklar = liste.querySelectorAll('[data-wab-kalem]');
      bloklar.forEach(function (b, i) {
        b.querySelector('[data-wab-kalem-no]').textContent = (i + 1) + '. ürün';
        b.querySelector('[data-wab-kalem-kaldir]').hidden = bloklar.length <= 1;
      });
      kap.querySelector('[data-wab-kalem-sayi]').textContent = bloklar.length;
      var ekle = kap.querySelector('[data-wab-kalem-ekle]');
      ekle.disabled = bloklar.length >= max;
      ekle.title = ekle.disabled ? 'Bir beyanda en fazla ' + max + ' ürün olabilir.' : '';
      ['pallet_count', 'crate_count', 'gross_kg', 'net_kg'].forEach(function (a) {
        var t = 0;
        liste.querySelectorAll('[data-wab-toplam="' + a + '"]').forEach(function (g) { t += sayi(g.value); });
        kap.querySelector('[data-t="' + a + '"]').textContent = Math.round(t);
      });
    }
    kap.addEventListener('click', function (e) {
      var kal = e.target.closest('[data-wab-kalem-kaldir]');
      if (kal) { kal.closest('[data-wab-kalem]').remove(); yenile(); return; }
      if (e.target.closest('[data-wab-kalem-ekle]')) {
        if (liste.querySelectorAll('[data-wab-kalem]').length >= max) return;
        var d = document.createElement('div');
        d.innerHTML = sablon.innerHTML.replace(/__N__/g, String(sayac++));
        var yeni = d.firstElementChild; liste.appendChild(yeni); yenile();
        var ilk = yeni.querySelector('input'); if (ilk) ilk.focus();
      }
    });
    kap.addEventListener('input', function (e) { if (e.target.matches('[data-wab-toplam]')) yenile(); });
    yenile();
  })();
  </script>
<?php
}

/** İnceleme kartı: kaynak mesaj + gerçek Yeni Beyan alanları + onay. */
function wab_inceleme_karti(array $c): void
{
    $row = $c['satir'];
    $ai = $c['ai'];
    $schema = $c['schema'];
    $degerler = $c['degerler'];
    $belirsiz = array_flip(is_array($ai['uncertain_fields'] ?? null) ? $ai['uncertain_fields'] : []);
    $celiski = is_array($ai['conflicts'] ?? null) ? $ai['conflicts'] : [];
    $eksik = is_array($ai['missing_required'] ?? null) ? $ai['missing_required'] : [];
    $aciklama = (string)($ai['explanation'] ?? '');
    $guven = (int)($ai['confidence'] ?? $row['ai_confidence'] ?? 0);
    $taslakVar = $row['declaration_id'] !== null;
    $id = (int)$row['id'];
    $kalemler = $c['kalemler'] ?? null;   // v690: ≥2 ürün → kalem kartları (null = tek ürünlü form)
    ?>
<div class="card" id="inceleme">
  <div class="wab-baslik">
    <h2>Mesajı incele #<?= $id ?></h2>
    <a class="btn btn-sm" href="<?= WAB_URL ?>">Kapat</a>
  </div>
  <?php if ($c['hatalar']): ?>
    <div class="flash flash-error" role="alert"><?php foreach ($c['hatalar'] as $e): ?><div><?= h((string)$e) ?></div><?php endforeach; ?></div>
  <?php endif; ?>
  <?php if ($c['ref_uyari']): ?>
    <div class="wad-uyari-kutu" role="status"><strong>Aynı parti numarası başka kayıtta var.</strong> Mevcut kayıtlar değiştirilmez:
      <ul class="wab-liste">
        <?php foreach ($c['ref_uyari'] as $w): ?>
          <li><?= $w['source'] === 'customs_declarations' ? 'Beyan #' . (int)$w['id'] : 'Mesaj #' . (int)$w['id'] ?> — <?= h((string)$w['party_no']) ?> (<?= h((string)$w['status']) ?>, <?= h(wab_tarih($w['created_at'] ?? null)) ?>)</li>
        <?php endforeach; ?>
      </ul>
    </div>
  <?php endif; ?>
  <?php if ($celiski): ?>
    <div class="wad-uyari-kutu"><strong>Kontrol edin:</strong><ul class="wab-liste"><?php foreach ($celiski as $x): ?><li><?= h((string)$x) ?></li><?php endforeach; ?></ul></div>
  <?php endif; ?>

  <div class="wab-inceleme">
    <div>
      <h3 class="wab-bolum">WhatsApp mesajı</h3>
      <dl class="wad-dl">
        <dt>Grup</dt><dd><?= h((string)$row['chat_name']) ?></dd>
        <dt>Gönderen</dt><dd><?= h((string)($row['sender_name'] ?: '—')) ?></dd>
        <dt>Zaman</dt><dd><?= h(wab_tarih($row['message_timestamp'] ?: $row['created_at'])) ?></dd>
        <dt>Yapay zekâ</dt><dd><?= h((string)($row['ai_provider'] ?: '—')) ?> · güven %<?= $guven ?>
          <?php if (is_array($ai['ai_gecis'] ?? null)): ?><div class="muted">Birincil (<?= h((string)($ai['ai_gecis']['birincil'] ?? '')) ?>) hata verdi; yedek kullanıldı.</div><?php endif; ?></dd>
      </dl>
      <div class="wab-ham"><?= h((string)$row['raw_text']) ?></div>
      <?php foreach ((is_array($ai['resim'] ?? null) ? $ai['resim'] : []) as $rsm):
          if (!is_array($rsm['alanlar'] ?? null)) continue; ?>
        <p class="wab-not"><span class="wad-rozet wad-uyari">Resimden</span> <?= h(wa_dinleyici_resim_ozet($rsm['alanlar'])) ?></p>
      <?php endforeach; ?>
      <?php if ($aciklama !== ''): ?><p class="muted wab-not"><strong>Açıklama:</strong> <?= h($aciklama) ?></p><?php endif; ?>
      <?php if ($eksik): ?><p class="wab-hata-yazi wab-not"><strong>Eksik zorunlu alanlar:</strong> <?= h(implode(', ', array_map('strval', $eksik))) ?></p><?php endif; ?>
    </div>

    <div>
      <h3 class="wab-bolum">Beyan bilgileri</h3>
      <?php if ($taslakVar): ?>
        <p class="wab-tamam">Bu mesajdan <strong>#<?= (int)$row['declaration_id'] ?></strong> numaralı beyan taslağı açıldı.
          <a class="btn btn-sm btn-primary" href="beyan_view.php?id=<?= (int)$row['declaration_id'] ?>">Beyanı aç</a></p>
      <?php else: ?>
      <form method="post" action="<?= WAB_URL ?>?incele=<?= $id ?>#inceleme">
        <?= wab_csrf() ?>
        <input type="hidden" name="op" value="approve_draft">
        <input type="hidden" name="bridge_message_id" value="<?= $id ?>">
        <?php if ($kalemler !== null): ?><input type="hidden" name="kalemli" value="1"><?php endif; ?>
        <datalist id="wabHksFirmalar">
          <?php foreach ($schema['hks_firmalar'] as $hf): ?><option value="<?= h((string)$hf['ad']) ?>"></option><?php endforeach; ?>
        </datalist>
        <?php foreach ($schema['sections'] as $secKey => $secTitle):
            $alanlar = array_values(array_filter($schema['fields'], static fn($x) => $x['section'] === $secKey));
            // v690: çok ürünlü beyanda ürün/miktar alanları kalem kartlarındadır (üst düzeyde birleşik ad/toplam GÖSTERİLMEZ).
            if ($kalemler !== null) $alanlar = array_values(array_filter($alanlar, static fn($x) => !in_array($x['name'], WAB_KALEM_UST_ALANLAR, true)));
            if (!$alanlar && !($kalemler !== null && $secKey === 'urun')) continue; ?>
          <div class="wab-alt-baslik"><?= h((string)$secTitle) ?></div>
          <?php if ($kalemler !== null && $secKey === 'urun') wab_kalem_bolumu($kalemler, $schema['hks_urunler'], can_beyan('hks.read'), can_beyan('hks.write'), $c['kalem_hazir']); ?>
          <?php if (!$alanlar) continue; ?>
          <div class="wab-form">
          <?php foreach ($alanlar as $fld):
              $name = (string)$fld['name'];
              $grp = $fld['permission_group'] ?? null;
              if ($grp !== null && !can_beyan($grp . '.read')) continue;
              $kapali = ($grp !== null && !can_beyan($grp . '.write')) || ($name === 'status' && !can_beyan('status'));
              $val = (string)($degerler[$name] ?? ($fld['default'] ?? ''));
              $unc = isset($belirsiz[$name]);
              $fid = 'wab_' . $name;
              $dis = $kapali ? ' disabled' : ''; ?>
            <div class="wab-alan<?= $unc ? ' wab-belirsiz' : '' ?><?= $fld['type'] === 'textarea' ? ' wab-genis' : '' ?>">
              <label for="<?= h($fid) ?>"><?= h((string)$fld['label']) ?><?= !empty($fld['required']) ? ' *' : '' ?><?php if ($unc): ?> <span class="wad-rozet wad-uyari">Kontrol et</span><?php endif; ?></label>
              <?php if ($name === 'status'): ?>
                <select id="<?= h($fid) ?>" name="f[status]"<?= $dis ?>>
                  <?php foreach ($fld['options'] as $opt): ?><option value="<?= h((string)$opt['value']) ?>"<?= $val === (string)$opt['value'] ? ' selected' : '' ?>><?= h((string)$opt['label']) ?></option><?php endforeach; ?>
                </select>
              <?php elseif ($name === 'hks_ulke_id' || $name === 'hks_urun_id'):
                  $liste = $name === 'hks_ulke_id' ? $schema['hks_ulkeler'] : $schema['hks_urunler']; ?>
                <select id="<?= h($fid) ?>" name="f[<?= h($name) ?>]"<?= $dis ?>>
                  <option value=""><?= $name === 'hks_ulke_id' ? '— seçilmedi —' : '— otomatik / seçilmedi —' ?></option>
                  <?php foreach ($liste as $u): ?><option value="<?= h((string)$u['id']) ?>"<?= $val === (string)$u['id'] ? ' selected' : '' ?>><?= h((string)$u['ad']) ?></option><?php endforeach; ?>
                </select>
              <?php elseif ($fld['type'] === 'textarea'): ?>
                <textarea id="<?= h($fid) ?>" name="f[<?= h($name) ?>]" rows="2"<?= $dis ?>><?= h($val) ?></textarea>
              <?php elseif ($fld['type'] === 'datetime'): ?>
                <input type="datetime-local" id="<?= h($fid) ?>" name="f[<?= h($name) ?>]" value="<?= h(str_replace(' ', 'T', substr($val, 0, 16))) ?>"<?= $dis ?>>
              <?php else: ?>
                <input type="<?= $fld['type'] === 'tel' ? 'tel' : 'text' ?>" id="<?= h($fid) ?>" name="f[<?= h($name) ?>]" value="<?= h($val) ?>"<?= $name === 'sender_company_name' ? ' list="wabHksFirmalar" required' : '' ?><?= $dis ?>>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
          </div>
        <?php endforeach; ?>
        <div class="wab-onay">
          <span class="muted">Onayınızla beyan taslağı açılır; HKS'ye bildirim gönderilmez.</span>
          <?php if ($c['taslak_can']): ?><button type="submit" class="btn btn-primary">Onayla ve taslak aç</button>
          <?php else: ?><span class="muted">Taslak açmak için Beyanlar › Ekle izni gerekir.</span><?php endif; ?>
        </div>
      </form>
      <?php endif; ?>
    </div>
  </div>
</div>
<?php
}

/** Dinleyici sekmesi: durum + QR, gruplar, dinleyici kaydı. */
function wab_dinleyici_sekme(array $c): void
{
    if (!$c['hazir']) {
        echo '<div class="card"><h2>Kurulum gerekli</h2><p class="empty">Dinleyici tabloları henüz kurulmadı. '
            . (is_admin() ? 'Şema panelinde <a href="migrate.php#wa-dinleyici">WhatsApp Dinleyici</a> kartını çalıştırın.' : 'Sistem yöneticisinden kurulum isteyin.')
            . '</p></div>';
        return;
    }
    $ayar = $c['ayar'];
    $istemci = (string)($ayar['istemci_durum'] ?? '');
    $istemciEt = wa_dinleyici_istemci_durumlari()[$istemci] ?? 'Bilinmiyor';
    $gruplar = $c['gruplar'];
    $aktif = count(array_filter($gruplar, static fn(array $g): bool => (int)$g['aktif'] === 1));
    $sayilar = $c['sayilar'];
    $durumlar = wa_dinleyici_mesaj_durumlari();
    $canEdit = $c['edit'];
    $url = WAB_URL . '?sekme=dinleyici';
    ?>
<div class="card" id="durum" <?= $c['yenile'] ? 'data-wad-yenile="15"' : '' ?>>
  <div class="wab-baslik">
    <h2>Durum</h2>
    <?php if ($canEdit): ?>
      <form method="post" action="<?= $url ?>">
        <?= wab_csrf() ?>
        <input type="hidden" name="op" value="durum">
        <?php if ($c['calisiyor']): ?>
          <input type="hidden" name="durum" value="dur"><button type="submit" class="btn btn-sm">İşlemeyi durdur</button>
        <?php else: ?>
          <input type="hidden" name="durum" value="calis"><button type="submit" class="btn btn-sm btn-primary">İşlemeyi başlat</button>
        <?php endif; ?>
      </form>
    <?php endif; ?>
  </div>
  <div class="wad-durum">
    <dl class="wad-dl">
      <dt>Dinleyici</dt>
      <dd>
        <?php if ($c['baglanti'] === 'canli'): ?><span class="wad-rozet wad-iyi">Bağlı</span>
        <?php elseif ($c['baglanti'] === 'kopuk'): ?><span class="wad-rozet wad-kotu">Bağlantı yok</span> <span class="muted">(<?= h(wab_haber_yok_metni($ayar['son_nabiz'] ?? null)) ?>)</span>
        <?php else: ?><span class="wad-rozet">Hiç bağlanmadı</span><?php endif; ?>
      </dd>
      <dt>WhatsApp</dt>
      <dd><?php if ($istemci === ''): ?>—<?php elseif ($c['baglanti'] !== 'canli'): ?><span class="wad-rozet">Bilinmiyor</span> <span class="muted">dinleyici haber vermiyor; son bildirdiği: <?= h($istemciEt) ?></span><?php else: ?><span class="wad-rozet <?= $istemci === 'HAZIR' ? 'wad-iyi' : (in_array($istemci, ['KOPUK', 'HATA'], true) ? 'wad-kotu' : 'wad-uyari') ?>"><?= h($istemciEt) ?></span><?php endif; ?></dd>
      <dt>İşleme</dt>
      <dd><?= $c['calisiyor'] ? '<span class="wad-rozet wad-iyi">Çalışıyor</span>' : '<span class="wad-rozet wad-uyari">Durduruldu</span> <span class="muted">yeni mesaj işlenmez</span>' ?></dd>
      <dt>Dinlenen grup</dt>
      <dd><?= (int)$aktif ?> / <?= count($gruplar) ?></dd>
      <dt>Numara</dt>
      <dd><?= (string)($ayar['wa_numara'] ?? '') !== '' ? '+' . h((string)$ayar['wa_numara']) : '—' ?></dd>
      <dt>Son haber</dt>
      <dd><?= h(wab_tarih($ayar['son_nabiz'] ?? null)) ?></dd>
      <dt>Son işlenen mesaj</dt>
      <dd><?= h(wab_tarih($ayar['son_mesaj'] ?? null)) ?></dd>
      <dt>Sürüm</dt>
      <dd><?= h(implode(' · ', array_filter([
          ($ayar['istemci_surum'] ?? '') ? 'Dinleyici ' . $ayar['istemci_surum'] : '',
          ($ayar['kutuphane_surum'] ?? '') ? 'whatsapp-web.js ' . $ayar['kutuphane_surum'] : '',
          ($ayar['waweb_surum'] ?? '') ? 'WhatsApp Web ' . $ayar['waweb_surum'] : '',
      ])) ?: '—') ?></dd>
      <?php if ((string)($ayar['son_hata'] ?? '') !== ''): ?>
        <dt>Son hata</dt>
        <dd><?= h((string)$ayar['son_hata']) ?> <span class="muted">(<?= h(wab_tarih($ayar['son_hata_zamani'] ?? null)) ?>)</span></dd>
      <?php endif; ?>
    </dl>
    <?php if ($c['qr'] !== ''): ?>
      <div class="wad-qr" data-wad-qr="<?= h($c['qr']) ?>">
        <noscript>QR için JavaScript gerekli.</noscript>
        <p>Telefonda WhatsApp › <strong>Bağlı cihazlar</strong> › <strong>Cihaz bağla</strong> ile okutun.</p>
      </div>
    <?php elseif ($istemci === 'QR_BEKLIYOR'): ?>
      <p class="wad-uyari-kutu">QR kodunun süresi doldu ya da henüz gelmedi. Dinleyici birkaç saniye içinde yenisini gönderir; sayfa kendiliğinden yenilenir.</p>
    <?php endif; ?>
  </div>
  <div class="wad-sayilar" aria-label="Son 24 saat">
    <div class="wad-sayi"><b><?= (int)($sayilar['ayristirildi'] ?? 0) ?></b><span>İnceleme bekliyor</span></div>
    <div class="wad-sayi"><b><?= (int)($sayilar['mukerrer'] ?? 0) ?></b><span>Mükerrer</span></div>
    <div class="wad-sayi"><b><?= (int)($sayilar['beyan_degil'] ?? 0) ?></b><span>Yapay zekâ: beyan değil</span></div>
    <div class="wad-sayi"><b><?= (int)($sayilar['hata'] ?? 0) ?></b><span>Hata</span></div>
    <div class="wad-sayi"><b><?= (int)($sayilar['aday_degil'] ?? 0) ?></b><span>Beyan adayı değil</span></div>
  </div>
  <p class="muted" style="margin:10px 0 0;">Sayılar son 24 saattir. Dinleyici şirket sunucusunda <strong>SEBO Köprü</strong> programının <strong>4 · WhatsApp</strong> sekmesinden çalışır.</p>
</div>

<div class="card" id="gruplar">
  <h2>Gruplar</h2>
  <p class="muted">Yalnız <strong>Dinle</strong> işaretli grupların mesajları işlenir; diğerleri siteye hiç gönderilmez.
    Tetik sözcüğü boşsa beyan mesajı otomatik tanınır; doluysa yalnız o sözcüğü içeren mesajlar işlenir (ör. <code>YENİ BEYAN</code>).</p>
  <div class="table-wrap"><table class="data-table tablo-kart">
    <thead><tr><th>Grup</th><th>Üye</th><th>Son görülme</th><th>Dinlenen</th><th>Tetik sözcüğü</th><?php if ($canEdit): ?><th></th><?php endif; ?></tr></thead>
    <tbody>
    <?php if (!$gruplar): ?>
      <tr><td colspan="<?= $canEdit ? 6 : 5 ?>" class="empty">Henüz grup yok. Dinleyici WhatsApp'a bağlandığında üye olduğu gruplar burada görünür.</td></tr>
    <?php endif; ?>
    <?php foreach ($gruplar as $g): $fid = 'wadg' . (int)$g['id']; ?>
      <tr>
        <td><strong><?= h((string)$g['grup_adi'] !== '' ? (string)$g['grup_adi'] : 'Adsız grup') ?></strong></td>
        <td class="sayi"><?= $g['uye_sayisi'] !== null ? (int)$g['uye_sayisi'] : '—' ?></td>
        <td><?= h(wab_tarih($g['son_gorulme'] ?? null)) ?></td>
        <td>
          <?php if ($canEdit): ?>
            <label class="wad-satir"><input type="checkbox" name="aktif" value="1" form="<?= $fid ?>" <?= (int)$g['aktif'] === 1 ? 'checked' : '' ?>> Dinle</label>
          <?php else: ?>
            <?= (int)$g['aktif'] === 1 ? '<span class="wad-rozet wad-iyi">Dinleniyor</span>' : '<span class="wad-rozet">Kapalı</span>' ?>
          <?php endif; ?>
        </td>
        <td>
          <?php if ($canEdit): ?>
            <input type="text" class="wad-tetik" name="tetik" maxlength="100" form="<?= $fid ?>" value="<?= h((string)$g['tetik']) ?>" placeholder="Otomatik" aria-label="Tetik sözcüğü">
          <?php else: ?>
            <?= (string)$g['tetik'] !== '' ? h((string)$g['tetik']) : '<span class="muted">Otomatik</span>' ?>
          <?php endif; ?>
        </td>
        <?php if ($canEdit): ?>
          <td>
            <form method="post" action="<?= $url ?>" id="<?= $fid ?>">
              <?= wab_csrf() ?>
              <input type="hidden" name="op" value="grup">
              <input type="hidden" name="grup_id" value="<?= (int)$g['id'] ?>">
              <button type="submit" class="btn btn-sm">Kaydet</button>
            </form>
          </td>
        <?php endif; ?>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</div>

<div class="card" id="kayit">
  <h2>Dinleyici kaydı</h2>
  <p class="muted">Dinleyiciye gelen her mesajın ne olduğu (beyan adayı olmayanların metni saklanmaz, 30 günde silinir).</p>
  <div class="wad-suzgec" role="navigation" aria-label="Kayıt süzgeci">
    <a class="pill <?= $c['suzgec'] === '' ? 'active' : '' ?>" href="<?= $url ?>#kayit">Beyan adayları</a>
    <?php foreach (['ayristirildi', 'hata', 'mukerrer', 'beyan_degil', 'aday_degil'] as $d): ?>
      <a class="pill <?= $c['suzgec'] === $d ? 'active' : '' ?>" href="<?= $url ?>&amp;kayit=<?= h($d) ?>#kayit"><?= h($durumlar[$d][0]) ?></a>
    <?php endforeach; ?>
  </div>
  <div class="table-wrap"><table class="data-table tablo-kart">
    <thead><tr><th>Zaman</th><th>Grup</th><th>Gönderen</th><th>Durum</th><th>Güven</th><th>Mesaj</th><th></th></tr></thead>
    <tbody>
    <?php if (!$c['kayitlar']): ?>
      <tr><td colspan="7" class="empty"><?= $c['suzgec'] === '' ? 'Henüz beyan adayı mesaj yok. Grupları seçip işlemeyi başlattığınızda burada görünür.' : 'Bu durumda mesaj yok.' ?></td></tr>
    <?php endif; ?>
    <?php foreach ($c['kayitlar'] as $m): [$dEt, $dSinif] = $durumlar[(string)$m['durum']] ?? [(string)$m['durum'], 'badge-muted']; ?>
      <tr>
        <td><?= h(wab_tarih($m['mesaj_zamani'] ?? null)) ?></td>
        <td><?= h((string)($m['grup_adi'] ?? '') !== '' ? (string)$m['grup_adi'] : (string)$m['grup_jid']) ?></td>
        <td><?= h((string)($m['sender_name'] ?? '')) ?></td>
        <td>
          <span class="wad-rozet <?= ['badge-info' => 'wad-bilgi', 'badge-danger' => 'wad-kotu', 'badge-warning' => 'wad-uyari'][$dSinif] ?? '' ?>"><?= h($dEt) ?></span>
          <?php if ((int)$m['declaration_id'] > 0): ?><span class="wad-rozet wad-iyi">Taslak #<?= (int)$m['declaration_id'] ?></span><?php endif; ?>
          <?php if ((int)$m['duzenlendi'] === 1): ?><span class="wad-rozet wad-uyari">Düzenlendi</span><?php endif; ?>
          <?php if ((int)$m['silindi'] === 1): ?><span class="wad-rozet wad-kotu">Silindi</span><?php endif; ?>
          <?php if ((string)($m['hata'] ?? '') !== ''): ?><div class="muted"><?= h((string)$m['hata']) ?></div><?php endif; ?>
        </td>
        <td class="sayi"><?= $m['ai_confidence'] !== null ? '%' . (int)$m['ai_confidence'] : '' ?></td>
        <td><?php if ((string)($m['onizleme'] ?? '') !== ''): ?><div class="wad-onizleme"><?= h(wab_onizleme((string)$m['onizleme'], 1000)) ?>…</div><?php endif; ?></td>
        <td>
          <div class="wad-satir">
            <?php if ($c['inceleyebilir'] && (int)$m['bridge_message_id'] > 0 && in_array($m['durum'], ['ayristirildi', 'mukerrer', 'beyan_degil'], true)): ?>
              <a class="btn btn-sm" href="<?= WAB_URL ?>?incele=<?= (int)$m['bridge_message_id'] ?>#inceleme">İncele</a>
            <?php endif; ?>
            <?php if ($canEdit && $m['durum'] === 'hata'): ?>
              <form method="post" action="<?= $url ?>">
                <?= wab_csrf() ?>
                <input type="hidden" name="op" value="yeniden_dene">
                <input type="hidden" name="kayit_id" value="<?= (int)$m['id'] ?>">
                <button type="submit" class="btn btn-sm">Yeniden dene</button>
              </form>
            <?php endif; ?>
          </div>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</div>
<?php
}

/** Ayarlar sekmesi (yalnız yönetici): dinleyici bağlantısı, yapay zekâ, Köprü programı. */
function wab_ayarlar_sekme(array $c): void
{
    $url = WAB_URL . '?sekme=ayarlar';
    if ($c['yeni_anahtar'] !== null): ?>
<div class="card" id="anahtar">
  <h2>Yeni dinleyici anahtarı</h2>
  <p class="wad-uyari-kutu">Bu anahtar <strong>yalnız şimdi</strong> gösterilir. Şirket sunucusunda SEBO Köprü › <strong>4 · WhatsApp</strong> sekmesindeki <strong>Dinleyici anahtarı</strong> kutusuna yapıştırın; eski anahtar artık çalışmaz.</p>
  <div class="wad-anahtar"><?= h((string)$c['yeni_anahtar']) ?></div>
</div>
<?php endif; ?>

<div class="card" id="baglanti">
  <h2>Dinleyici bağlantısı</h2>
  <?php if (!$c['hazir']): ?>
    <p class="empty">Dinleyici tabloları henüz kurulmadı. Şema panelinde <a href="migrate.php#wa-dinleyici">WhatsApp Dinleyici</a> kartını çalıştırın.</p>
  <?php else:
      $kaynak = $c['anahtar_kaynak']; ?>
  <dl class="wad-dl">
    <dt>Site adresi</dt>
    <dd><code><?= h($c['uc_adres']) ?></code></dd>
    <dt>Anahtar</dt>
    <dd><?= h(match ($kaynak) {
        'sabit' => 'Sunucu yapılandırmasında sabit (buradan değişmez).',
        'turetilmis' => 'Tanımlı (' . wab_tarih($c['ayar']['anahtar_tarih'] ?? null) . ').',
        'uretilmedi' => 'Henüz üretilmedi.',
        default => 'Sunucu ana anahtarı tanımlı değil; anahtar üretilemez.',
    }) ?></dd>
    <dt>Mesajlar kime düşer</dt>
    <dd>
      <form method="post" action="<?= $url ?>" class="wad-satir">
        <?= wab_csrf() ?>
        <input type="hidden" name="op" value="kullanici">
        <select name="kullanici_id" aria-label="Mesajların düşeceği kullanıcı" required>
          <option value="">Seçin…</option>
          <?php foreach ($c['kullanicilar'] as $k): ?>
            <option value="<?= (int)$k['id'] ?>" <?= (int)$k['id'] === $c['servis_id'] ? 'selected' : '' ?>><?= h((string)($k['display_name'] ?: $k['username'])) ?></option>
          <?php endforeach; ?>
        </select>
        <button type="submit" class="btn btn-sm">Kaydet</button>
      </form>
      <div class="muted">Ayrıştırılan mesajlar bu kullanıcının Mesajlar listesinde görünür; yönetici hepsini görür. Seçilmeden dinleyici beyan mesajı işlemez (mesajlar dinleyicide bekler).</div>
    </dd>
  </dl>
  <?php if (in_array($kaynak, ['uretilmedi', 'turetilmis'], true)): ?>
    <form method="post" action="<?= $url ?>" style="margin-top:12px;" onsubmit="return confirm('Yeni anahtar üretilsin mi? Dinleyici eski anahtarla bağlanamaz hale gelir.');">
      <?= wab_csrf() ?>
      <input type="hidden" name="op" value="anahtar_uret">
      <button type="submit" class="btn"><?= $kaynak === 'uretilmedi' ? 'Anahtar üret' : 'Yeni anahtar üret' ?></button>
    </form>
  <?php endif; ?>
  <?php endif; ?>
</div>

<div class="card" id="yapay-zeka">
  <h2>Yapay zekâ</h2>
  <?php $ai = $c['ai']; ?>
  <p class="muted">Beyan mesajlarını alanlara ayıran servis. Anahtar kaydedildikten sonra bir daha gösterilmez.</p>
  <dl class="wad-dl">
    <dt>Durum</dt>
    <dd><?= match ($ai['kaynak']) {
        'panel' => '<span class="wad-rozet wad-iyi">Anahtar tanımlı</span> <span class="muted">(bu ekrandan)</span>',
        'sunucu' => '<span class="wad-rozet wad-iyi">Anahtar tanımlı</span> <span class="muted">(sunucu yapılandırmasında)</span>',
        default => '<span class="wad-rozet wad-kotu">Anahtar yok</span> <span class="muted">mesajlar ayrıştırılamaz</span>',
    } ?></dd>
    <dt>Yedek</dt>
    <dd><?= $ai['yedek_var']
        ? '<span class="wad-rozet wad-iyi">Tanımlı</span> <span class="muted">' . h($ai['yedek_saglayici'] === 'gemini' ? 'Google Gemini' : 'Groq') . ' — birincil limit dolunca ya da hata verince kullanılır</span>'
        : '<span class="muted">Yok — birincil hata verirse mesaj "hata" olarak kalır</span>' ?></dd>
  </dl>
  <?php if (!$ai['tablo']): ?>
    <p class="empty">Ayar tablosu kurulmamış: Şema panelinde <a href="migrate.php#whatsapp">WhatsApp</a> kartını çalıştırın.</p>
  <?php else: ?>
  <form method="post" action="<?= $url ?>#yapay-zeka" class="wab-form wab-ai-form" autocomplete="off">
    <?= wab_csrf() ?>
    <input type="hidden" name="op" value="ai_ayar">
    <div class="wab-alan">
      <label for="wabAiSaglayici">Sağlayıcı</label>
      <select id="wabAiSaglayici" name="ai_saglayici">
        <option value="groq" <?= $ai['saglayici'] === 'groq' ? 'selected' : '' ?>>Groq</option>
        <option value="gemini" <?= $ai['saglayici'] === 'gemini' ? 'selected' : '' ?>>Google Gemini</option>
      </select>
    </div>
    <div class="wab-alan">
      <label for="wabAiAnahtar">API anahtarı</label>
      <input type="password" id="wabAiAnahtar" name="ai_api_key" maxlength="255" data-buyuk-harf="hayir" autocomplete="new-password" spellcheck="false"
             placeholder="<?= $ai['anahtar_var'] ? 'Değiştirmek için yeni anahtarı yapıştırın' : 'Anahtarı yapıştırın' ?>">
    </div>
    <?php $yedekAd = $ai['yedek_saglayici'] === 'gemini' ? 'Google Gemini' : 'Groq'; ?>
    <div class="wab-alan">
      <label for="wabAiYedek">Yedek anahtar (<?= h($yedekAd) ?>)</label>
      <?php if ($ai['yedek_kolon']): ?>
      <input type="password" id="wabAiYedek" name="ai_yedek_api_key" maxlength="255" data-buyuk-harf="hayir" autocomplete="new-password" spellcheck="false"
             placeholder="<?= $ai['yedek_var'] ? 'Değiştirmek için yeni anahtarı yapıştırın' : 'İsteğe bağlı' ?>">
      <?php else: ?>
      <p class="muted wab-not">Yedek anahtar için Şema panelinde <a href="migrate.php#whatsapp">WhatsApp</a> kartını çalıştırın.</p>
      <?php endif; ?>
    </div>
    <div class="wab-alan wab-genis">
      <?php if ($ai['kaynak'] === 'panel'): ?><label class="wad-satir"><input type="checkbox" name="ai_sil" value="1"> Bu ekrandaki anahtarı sil</label><?php endif; ?>
      <?php if ($ai['yedek_kaynak'] === 'panel'): ?><label class="wad-satir"><input type="checkbox" name="ai_yedek_sil" value="1"> Yedek anahtarı sil</label><?php endif; ?>
      <div><button type="submit" class="btn btn-primary btn-sm">Kaydet</button></div>
    </div>
  </form>
  <?php endif; ?>
</div>

<div class="card" id="resim">
  <h2>Resimden araç bilgisi</h2>
  <?php $rs = $c['resim']; ?>
  <p class="muted">Gruba atılan araç tablosu resminden (PLAKA / ŞOFÖR / TELEFON satırları, ÇEKİCİ / DORSE sütunları) çekici ve dorse plakası,
    şoför adı ve telefonu okunur, aynı gruptaki son beyan mesajına eklenir. Okuma Google Gemini ile yapılır; resim saklanmaz. Beyan mesajı gelmeyen okuma <?= (int)WA_DINLEYICI_RESIM_SAKLA_GUN ?> gün sonra silinir.</p>
  <?php if (!$rs['kolon']): ?>
    <p class="empty">Bu özellik için Şema panelinde <a href="migrate.php#wa-dinleyici">WhatsApp Dinleyici</a> kartını çalıştırın.</p>
  <?php else: ?>
  <dl class="wad-dl">
    <dt>Durum</dt>
    <dd><?= $rs['acik'] ? '<span class="wad-rozet wad-iyi">Açık</span>' : '<span class="wad-rozet">Kapalı</span>' ?>
      <?php if ($rs['acik'] && !$rs['gemini']): ?> <span class="wab-hata-yazi">Gemini anahtarı yok: resimler okunmuyor.</span><?php endif; ?></dd>
    <dt>Gemini anahtarı</dt>
    <dd><?= $rs['gemini'] ? 'Tanımlı (birincil ya da yedek)' : '<span class="muted">Yok — Yapay zekâ kartında Gemini anahtarı tanımlayın</span>' ?></dd>
    <dt>Günlük sınır</dt>
    <dd><?= (int)WA_DINLEYICI_RESIM_GUNLUK ?> resim · en çok <?= (int)round(WA_DINLEYICI_RESIM_BAYT / 1000000) ?> MB</dd>
  </dl>
  <form method="post" action="<?= $url ?>#resim" class="wad-satir" style="margin-top:12px;">
    <?= wab_csrf() ?>
    <input type="hidden" name="op" value="resim_ayar">
    <?php if ($rs['acik']): ?>
      <button type="submit" class="btn btn-sm">Resim okumayı kapat</button>
    <?php else: ?>
      <input type="hidden" name="resim_okuma" value="1">
      <button type="submit" class="btn btn-sm btn-primary"<?= $rs['gemini'] ? '' : ' disabled' ?>>Resim okumayı aç</button>
    <?php endif; ?>
  </form>
  <?php endif; ?>
</div>

<div class="card" id="kopru">
  <h2>Dinleyici programı</h2>
  <p>Dinleyici, şirketin Windows sunucusunda <strong>SEBO Köprü</strong> programının <strong>4 · WhatsApp</strong> sekmesinden kurulur ve
    penceresiz, arka planda çalışır (PowerShell penceresi gerekmez; SEBO ajanından bağımsızdır).</p>
  <ol class="wab-adimlar">
    <li>Köprü paketini indirip sunucuda açın; <strong>SeboKopru</strong> dosyasına çift tıklayın (kurulu programı günceller).</li>
    <li>Elle başlattığınız eski dinleyici penceresi açıksa kapatın (aynı anda iki dinleyici çalışmamalı).</li>
    <li>Köprü › <strong>4 · WhatsApp</strong> › <strong>Kur / güncelle</strong>: Node.js, whatsapp-web.js ve Chrome kendiliğinden indirilir.</li>
    <li>Bu sayfada anahtar üretin, Köprü'deki <strong>Dinleyici anahtarı</strong> kutusuna yapıştırıp <strong>Kaydet</strong>, sonra <strong>Başlat</strong>'a basın.
      Bilgisayar açılınca kendiliğinden başlaması için kutuyu işaretleyin.</li>
    <li>Dinleyici sekmesinde çıkan QR kodunu telefondan okutun, sonra dinlenecek grupları seçin.</li>
  </ol>
  <?php if ($c['kopru_paket']): ?><a class="btn" href="sebo_esleme.php?sekme=kopru&amp;paket=1">Köprü paketini indir</a><?php endif; ?>
</div>
<?php
}
