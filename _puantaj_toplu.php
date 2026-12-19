<?php
// =========================================================
// _puantaj_toplu.php — "Toplu İşlem" penceresi (v294, YALNIZ yönetici)
//
// gunluk_isci_puantaj_detay.php (sabit çavuş) ve gunluk_isci_puantaj.php (çavuş
// seçilir) include eder. Partial fonksiyon TANIMLAMAZ, DB'ye dokunmaz. Yazma işi
// pdks_faz8j_toplu_ekle()'dedir (kurallar orada; UI yalnız sunar): önce ÖNİZLEME
// (?ajax=toplu_onizle, yan etkisiz), temiz önizleme olmadan Kaydet açılmaz,
// Kaydet ?ajax=toplu_ekle (hep-ya-hiç). Uçlar _puantaj_toplu_ajax.php'dedir.
//
// Beklenen değişkenler:
//   $topluWorkDate   — 'Y-m-d' mesai günü
//   $topluKartlar    — [['id'=>,'card_no'=>,'worker_type_id'=>, 'tanim_foreman_id'=>?, 'tanim_worker_type_id'=>?], …]
//                      o gün BOŞ kartlar (v303: tanımlı kart YALNIZ kendi çavuşu seçiliyken görünür —
//                      data-tanim-foreman; tanım tipi grubunda öne alınır; sunucu ayrıca reddeder)
//   $topluTipler     — [['id'=>,'name'=>], …] KADIN/ERKEK (tek politika)
//   $topluSabitCavus — ['id'=>,'name'=>] (detay) YA DA null
//   $topluCavuslar   — [['id'=>,'name'=>,'is_active'=>], …] ($topluSabitCavus null iken)
//   $topluUrlOnizle / $topluUrlEkle — ajax uç adresleri
// =========================================================
if (!isset($topluWorkDate, $topluKartlar, $topluTipler, $topluUrlOnizle, $topluUrlEkle)) { http_response_code(404); exit; }
$topluSabitCavus = $topluSabitCavus ?? null;
$topluCavuslar   = $topluCavuslar ?? [];
$topluTrTarih    = date('d.m.Y', strtotime($topluWorkDate));
$topluBugun      = ($topluWorkDate === date('Y-m-d'));
// v560: servis alanı yalnız Servis Ücreti tabloları kuruluysa görünür (kurulu değilse sessizce yok; istek gelirse sunucu da reddeder).
if (!isset($topluServisHazir)) {
    $topluServisHazir = false;
    try {
        if (!function_exists('pdks_servis_sema_hazir')) require_once __DIR__ . '/config/pdks_servis.php';
        $topluServisHazir = isset($pdo) && $pdo instanceof PDO && pdks_servis_sema_hazir($pdo);
    } catch (Throwable $e) { $topluServisHazir = false; }
}
$topluLimit      = defined('PDKS_FAZ8J_TOPLU_LIMIT') ? (int)PDKS_FAZ8J_TOPLU_LIMIT : 250;
?>
<?php
// v297-B: satır içi SVG simgeleri (stroke currentColor, harici varlık YOK). Fonksiyon TANIMLAMAZ — kapanış
// (sayfa partial'ı iki kez include edebilir). Ayrı değişken: _puantaj_ekle.php'nin $ekleIk'ine bağımlı değil.
$topluIk = function (string $ad): string {
    static $y = [
        'takvim-arti' => '<rect x="3" y="4.5" width="18" height="16" rx="3"/><path d="M8 2.5v4M16 2.5v4M3 9.5h18M12 12.5v5M9.5 15h5"/>',
        'takvim'      => '<rect x="3" y="4.5" width="18" height="16" rx="3"/><path d="M8 2.5v4M16 2.5v4M3 9.5h18"/>',
        'saat'        => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3.2 2"/>',
        'kart'        => '<rect x="2.5" y="5" width="19" height="14" rx="3"/><path d="M2.5 10h19M6.5 15h4"/>',
        'kisiler'     => '<circle cx="9" cy="8" r="3.2"/><path d="M3 20c0-3.3 2.7-6 6-6s6 2.7 6 6"/><path d="M16 5.2a3.2 3.2 0 0 1 0 5.6M18.5 14.4c1.6.9 2.5 2.7 2.5 5.6"/>',
        'belge'       => '<path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5M9 13h6M9 17h6"/>',
        'balon'       => '<path d="M4 5.5A2.5 2.5 0 0 1 6.5 3h11A2.5 2.5 0 0 1 20 5.5v8a2.5 2.5 0 0 1-2.5 2.5H11l-4.5 4v-4h0A2.5 2.5 0 0 1 4 13.5z"/>',
        'bilgi'       => '<circle cx="12" cy="12" r="9"/><path d="M12 11v5.5M12 7.6v.2"/>',
        'kapat'       => '<path d="M6 6l12 12M18 6L6 18"/>',
        'kadin'       => '<circle cx="12" cy="5.5" r="3"/><path d="M12 9c-2.4 0-4 1.6-4.4 4l-1.1 5.5h3.1V22h4.8v-3.5h3.1L16.4 13C16 10.6 14.4 9 12 9z"/>',
        'erkek'       => '<circle cx="12" cy="5.5" r="3"/><path d="M7 21v-8c0-2.2 1.3-4 3.3-4h3.4c2 0 3.3 1.8 3.3 4v8M12 14v7"/>',
        'rampaci'     => '<path d="M5 9.5a7 7 0 0 1 14 0M3.5 9.5h17M12 2.5v4"/><circle cx="12" cy="14.2" r="2.6"/><path d="M6.5 21.5c0-3 2.4-5 5.5-5s5.5 2 5.5 5"/>',
        'seritci'     => '<path d="M3 17c3-6 6-6 9 0s6 6 9 0"/><path d="M3 12c3-6 6-6 9 0s6 6 9 0"/><path d="M3 7c3-6 6-6 9 0s6 6 9 0"/>',
        'ara'         => '<circle cx="11" cy="11" r="6.5"/><path d="M20 20l-4.2-4.2"/>',
        'kaydet'      => '<path d="M5 3h11l4 4v13a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1z"/><path d="M8 3v5h7V3M8 21v-7h8v7"/>',
        'cop'         => '<path d="M4 7h16M10 11v6M14 11v6M6 7l1 13h10l1-13M9 7V4h6v3"/>',
    ];
    return '<svg class="tv-ik" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . ($y[$ad] ?? '') . '</svg>';
};
?>
<dialog id="toplu" class="pm-dialog isk-card-modal isk-toplu toplu-v2" aria-labelledby="topluBaslik"
        data-csrf="<?= h(csrf_token()) ?>" data-work-date="<?= h($topluWorkDate) ?>" data-bugun="<?= $topluBugun ? '1' : '0' ?>" data-today="<?= h(date('Y-m-d')) ?>"
        data-limit="<?= (int)$topluLimit ?>" data-url-onizle="<?= h($topluUrlOnizle) ?>" data-url-ekle="<?= h($topluUrlEkle) ?>"
        data-cavus-sabit="<?= $topluSabitCavus ? (int)$topluSabitCavus['id'] : 0 ?>"
        data-istek-id="<?= h(bin2hex(random_bytes(16))) ?>">
<div class="pm-header tv-head">
    <span class="tv-rozet"><?= $topluIk('takvim-arti') ?></span>
    <h2 class="pm-title" id="topluBaslik">Toplu İşlem</h2>
    <button type="button" class="pm-close tv-kapat" aria-label="Kapat" onclick="this.closest('dialog').close()"><?= $topluIk('kapat') ?></button>
</div>
<form class="isk-card-modal-body tv-form" onsubmit="return false" autocomplete="off">
    <div class="tv-bilgi">
        <?= $topluIk('bilgi') ?>
        <p>
            Mesai günü: <strong id="tpGunEt"><?= h($topluTrTarih) ?></strong> (aşağıdaki <strong>Tarih</strong> kutusundan değiştirilebilir). Kadın ve erkek için tek seferde kart seçerek ve/veya <strong>kartsız</strong> kişi sayısı girerek
            kayıt ekleyin. Önce <strong>Önizle</strong>; hata yoksa <strong>Kaydet</strong> açılır. Tek satır bile hatalıysa hiçbir kayıt yazılmaz.
            <span id="tpBugunNot"<?= $topluBugun ? '' : ' hidden' ?>>Bugün için çıkış boş bırakılırsa kartlı kişiler içeride yazılır (kartsızda çıkış zorunludur).</span>
        </p>
    </div>
    <div class="pdks-form-grid tv-ust">
        <?php if ($topluSabitCavus): ?>
        <div class="tv-cavus"><span class="tv-avatar"><?= $topluIk('kisiler') ?></span><div><span class="tv-cavus-et">Çavuş</span><strong><?= h($topluSabitCavus['name']) ?></strong></div></div>
        <?php else: ?>
        <label class="tv-cavus"><span class="tv-avatar"><?= $topluIk('kisiler') ?></span>
            <span class="tv-cavus-kap"><span class="tv-cavus-et">Çavuş <span class="tv-gerekli">*</span></span>
            <select id="tpCavus">
                <option value="">— Çavuş seçin —</option>
                <?php foreach ($topluCavuslar as $c): ?>
                <option value="<?= (int)$c['id'] ?>"><?= h($c['name']) ?><?= empty($c['is_active']) ? ' (pasif)' : '' ?></option>
                <?php endforeach; ?>
            </select></span>
        </label>
        <?php endif; ?>
        <label class="tv-tarih"><span class="form-label"><?= $topluIk('takvim') ?>Tarih <span class="tv-gerekli">*</span></span>
            <input type="date" id="tpTarih" value="<?= h($topluWorkDate) ?>" max="<?= h(date('Y-m-d')) ?>" required></label>
        <p class="muted span-2 tv-tarih-not" id="tpTarihNot" hidden>Kartlı giriş listesi pencerenin açıldığı güne göre hazırlanmıştır; farklı bir gün seçtiyseniz kart çakışmaları kayıtta sunucuda denetlenir.</p>
        <label class="span-2 tv-neden"><span class="form-label"><?= $topluIk('belge') ?>Ekleme nedeni <span class="tv-gerekli">*</span></span><input type="text" id="tpReason" maxlength="500" placeholder="Örn. Kart okutma cihazı arızalıydı"></label>
    </div>

    <section class="tv-hizli" id="tpHizli" aria-label="Kişi sayısı ile hızlı giriş">
        <h3 class="tv-hizli-bas"><?= $topluIk('kisiler') ?><span>Kişi sayısı</span></h3>
        <p class="muted tv-hizli-not">Kişi sayısını girin: <strong>Tam</strong> 08:00–17:00 (9 saat), <strong>Yarım</strong> 08:00–12:30 otomatik yazılır. <strong>Çift yevmiye</strong> kutusu Tam sayısına <em>ek</em> kişidir (08:00–17:00, fazla mesaiye girmez). Saat/kartlı giriş için aşağıdaki «Gelişmiş» bölümünü kullanın.</p>
        <div class="tv-hizli-izgara">
        <?php
        // v504: her işçi tipi KENDİ satırında (Kadın · Erkek · Rampacı · Şeritçi); satırın solunda tip başlığı.
        $hSira = ['KADIN' => 1, 'ERKEK' => 2, 'RAMPACI' => 3, 'SERITCI' => 4];
        $hTipler = array_values($topluTipler);
        usort($hTipler, static function ($x, $y) use ($hSira) {
            $kx = pdks_gunluk_tip_kod_adindan((string)$x['name']) ?? pdks_gunluk_tip_kod_adindan((string)($x['code'] ?? ''));
            $ky = pdks_gunluk_tip_kod_adindan((string)$y['name']) ?? pdks_gunluk_tip_kod_adindan((string)($y['code'] ?? ''));
            return [$hSira[$kx] ?? 9, (int)$x['id']] <=> [$hSira[$ky] ?? 9, (int)$y['id']];
        });
        foreach ($hTipler as $t):
            $hKod = pdks_gunluk_tip_kod_adindan((string)$t['name']) ?? pdks_gunluk_tip_kod_adindan((string)($t['code'] ?? ''));
            $hRenk = $hKod !== null ? pdks_gunluk_tip_renk($hKod) : 'diger';
            $hAd = $hKod !== null ? (pdks_gunluk_tip_kayit_ad($hKod) ?? (string)$t['name']) : (string)$t['name'];
        ?>
            <div class="tv-hizli-satir tv-grup-<?= h($hRenk) ?>" data-hizli-satir="<?= h((string)$hKod) ?>">
                <div class="tv-hizli-tip"><?= h(mb_strtoupper($hAd, 'UTF-8')) ?></div>
                <div class="tv-hizli-kutular">
                    <label class="tv-hizli-kutu"><span class="form-label"><em>Tam</em></span>
                        <input type="number" min="0" max="<?= (int)$topluLimit ?>" step="1" inputmode="numeric" value="0" aria-label="<?= h($hAd) ?> Tam" data-hizli-tam="<?= (int)$t['id'] ?>" data-hizli-kod="<?= h((string)$hKod) ?>"></label>
                    <?php if ($hKod === 'KADIN' || $hKod === 'ERKEK'): ?>
                    <label class="tv-hizli-kutu"><span class="form-label"><em>Yarım</em></span>
                        <input type="number" min="0" max="<?= (int)$topluLimit ?>" step="1" inputmode="numeric" value="0" aria-label="<?= h($hAd) ?> Yarım" data-hizli-yarim="<?= (int)$t['id'] ?>" data-hizli-kod="<?= h((string)$hKod) ?>"></label>
                    <?php endif; ?>
                    <?php if (in_array($hKod, ['KADIN', 'ERKEK', 'RAMPACI', 'SERITCI'], true)): ?>
                    <label class="tv-hizli-kutu tv-hizli-cift"><span class="form-label"><em>Çift yevmiye</em></span>
                        <input type="number" min="0" max="<?= (int)$topluLimit ?>" step="1" inputmode="numeric" value="0" aria-label="<?= h($hAd) ?> Çift yevmiye" data-hizli-cift="<?= (int)$t['id'] ?>" data-hizli-kod="<?= h((string)$hKod) ?>"></label>
                    <?php endif; ?>
                </div>
            </div>
        <?php endforeach; ?>
        </div>
        <div class="tv-fm">
            <h4 class="tv-fm-bas"><?= $topluIk('saat') ?><span>Fazla mesai</span></h4>
            <p class="muted tv-fm-not">Her satır: kaç kişi kaç saat fazla mesai yaptı. Bir kişi yalnız tek satırda sayılır; satırlar sırayla (yukarıdan aşağı) havuzdan düşer. Toplam, Çift yevmiye hariç çalışan sayısını aşamaz.</p>
            <div class="tv-fm-satirlar" id="tpFmSatirlar">
                <div class="tv-fm-satir" data-fm-satir>
                    <label><span class="form-label">Kişi sayısı</span><input type="number" min="0" max="<?= (int)$topluLimit ?>" step="1" inputmode="numeric" value="0" data-fm-kisi id="tpFmKisi"></label>
                    <label><span class="form-label">Saat</span><input type="text" inputmode="decimal" placeholder="Örn. 3" data-fm-saat id="tpFmSaat" maxlength="5"></label>
                    <button type="button" class="btn btn-sm btn-ghost tv-fm-sil" data-fm-sil aria-label="Satırı sil" title="Satırı sil" hidden>&times;</button>
                </div>
            </div>
            <button type="button" class="btn btn-sm tv-fm-ekle" id="tpFmEkle">+ Ekle</button>
            <p class="muted tv-fm-onizleme" id="tpFmOnizleme" aria-live="polite">Fazla mesai kişileri Kadın/Erkek (Tam, Yarım) ve Şeritçi sayısına orantılı dağıtılır.</p>
        </div>
        <?php if (!empty($topluServisHazir)): ?>
        <div class="tv-servis" id="tpServis">
            <h4 class="tv-fm-bas"><?= $topluIk('kisiler') ?><span>Servis</span></h4>
            <p class="muted tv-fm-not">Bu günün servis adedi (Büyük / Küçük). Kişi kayıtlarıyla <strong>aynı anda</strong> yazılır; mesaide önceden girilmiş servise <em>eklenir</em>.</p>
            <?php $svFiyatB = !empty($servisGoster) ? ((isset($servisFiyat) && is_array($servisFiyat)) ? $servisFiyat : []) : null; /* yalnız Mesai Detayı: o günün servis fiyatı; diğer sayfalarda fiyat satırı yok */ ?>
            <div class="sv-sayaclar">
            <?php foreach ([['BUYUK', 'Büyük', '🚌', 'tpSvBuyuk', 'big_rate'], ['KUCUK', 'Küçük', '🚐', 'tpSvKucuk', 'small_rate']] as [$svTur, $svAd, $svIk, $svId, $svKol]):
                $svF = is_array($svFiyatB) ? ($svFiyatB[$svKol] ?? null) : null; ?>
                <div class="sv-sayac" data-tp-sv="<?= h($svTur) ?>">
                    <div class="sv-sayac-ust">
                        <span class="sv-ad"><span aria-hidden="true"><?= $svIk ?></span> <?= h($svAd) ?></span>
                        <?php if (is_array($svFiyatB)): ?><span class="sv-fiyat"><?= ($svF !== null && (float)$svF > 0) ? h(number_format((float)$svF, 2, ',', '.') . ' ' . (trim((string)($svFiyatB['currency'] ?? '')) ?: 'TRY')) : 'fiyat henüz yok' ?></span><?php endif; ?>
                    </div>
                    <div class="sv-kontrol">
                        <button type="button" class="btn sv-eksi" aria-label="<?= h($svAd) ?> azalt">−</button>
                        <input type="number" min="0" max="99" step="1" inputmode="numeric" value="0" id="<?= h($svId) ?>" aria-label="<?= h($svAd) ?> servis adedi">
                        <button type="button" class="btn sv-arti" aria-label="<?= h($svAd) ?> artır">+</button>
                    </div>
                </div>
            <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>
    </section>
    <details class="tv-gelismis"><summary>Gelişmiş: saat ve kartlı giriş</summary>
        <?php
        // v560 (sahip kararı): «Sadece fazla mesai» — yalnız mesai için gelip birkaç saat çalışıp giden kişiler.
        $sfmTipler = [];
        foreach ($hTipler as $t) {
            $sk = pdks_gunluk_tip_kod_adindan((string)$t['name']) ?? pdks_gunluk_tip_kod_adindan((string)($t['code'] ?? ''));
            if (in_array($sk, ['KADIN', 'ERKEK', 'SERITCI'], true)) $sfmTipler[] = [$t, $sk];
        }
        ?>
        <?php if ($sfmTipler): ?>
        <div class="tv-sfm" id="tpSfm">
            <h4 class="tv-fm-bas"><?= $topluIk('saat') ?><span>Sadece fazla mesai</span></h4>
            <p class="muted tv-fm-not">Yalnız mesai için gelip birkaç saat çalışıp giden kişiler (ör. 17:00–18:00). <strong>Tam/Yarım ücreti almazlar</strong>, yalnız çalıştıkları süre kadar fazla mesai ücreti alırlar. Yukarıdaki Tam/Yarım/Fazla mesai sayılarından <em>düşmezler</em> (ayrı kişilerdir); giriş 17:00 yazılır, çıkış = 17:00 + saat.</p>
            <?php foreach ($sfmTipler as [$t, $sk]):
                $sAd = pdks_gunluk_tip_kayit_ad($sk) ?? (string)$t['name'];
                $sRenk = pdks_gunluk_tip_renk($sk);
            ?>
            <div class="tv-sfm-satir tv-grup-<?= h($sRenk) ?>">
                <div class="tv-sfm-tip"><?= h(mb_strtoupper($sAd, 'UTF-8')) ?></div>
                <div class="tv-sfm-kutular">
                    <label class="tv-sfm-kutu"><span class="form-label"><em>Kişi</em></span>
                        <input type="number" min="0" max="<?= (int)$topluLimit ?>" step="1" inputmode="numeric" value="0" aria-label="<?= h($sAd) ?> sadece fazla mesai kişi sayısı" data-sfm-kisi="<?= (int)$t['id'] ?>"></label>
                    <label class="tv-sfm-kutu"><span class="form-label"><em>Saat</em></span>
                        <input type="text" inputmode="decimal" maxlength="5" placeholder="Örn. 1" aria-label="<?= h($sAd) ?> sadece fazla mesai saati" data-sfm-saat="<?= (int)$t['id'] ?>"></label>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    <?php foreach ($topluTipler as $t):
        $tid = (int)$t['id'];
        $esles = []; $digerleri = [];
        // v303: tanımlı kartta öne alma ölçütü TANIM tipi (yoksa kartın eski tipi).
        $kTipi = static fn(array $k): int => (int)(($k['tanim_worker_type_id'] ?? null) ?: ($k['worker_type_id'] ?? 0));
        foreach ($topluKartlar as $k) { if ($kTipi($k) === $tid) $esles[] = $k; else $digerleri[] = $k; }
        $sirali = array_merge($esles, $digerleri);
        // Renk/simge işçi tipinden — tip kayıt defteri (pdks_gunluk_tip_kayit; ad/kod TR-duyarsız); tanınmazsa nötr.
        $tKod = pdks_gunluk_tip_kod_adindan((string)$t['name']) ?? pdks_gunluk_tip_kod_adindan((string)($t['code'] ?? ''));
        $tRenk = $tKod !== null ? pdks_gunluk_tip_renk($tKod) : 'diger';
        $tBaslik = $tKod !== null ? (pdks_gunluk_tip_kayit_ad($tKod) ?? (string)$t['name']) : (string)$t['name'];
    ?>
    <section class="tp-grup tv-grup tv-grup-<?= $tRenk ?>" data-tip="<?= $tid ?>" data-ad="<?= h($t['name']) ?>">
        <h3 class="tp-grup-baslik tv-grup-bas"><span class="tv-grup-ikon"><?= $topluIk(in_array($tRenk, ['erkek', 'rampaci', 'seritci'], true) ? $tRenk : 'kadin') ?></span><span class="tv-grup-ad"><?= h($tBaslik) ?></span> <span class="tp-sayac">0 kartlı + 0 kartsız = 0 kişi</span></h3>
        <div class="tv-grup-govde">
        <div class="pdks-form-grid tv-alanlar">
            <div><span class="form-label">Giriş günü</span><div class="tv-ro"><?= $topluIk('takvim') ?><span class="tp-giris-gun"><?= h($topluTrTarih) ?></span></div></div>
            <label><span class="form-label">Çıkış günü</span><span class="tv-in"><?= $topluIk('takvim') ?><input type="date" value="<?= h($topluWorkDate) ?>" data-f="exit_date"></span></label>
            <label><span class="form-label">Giriş saati</span><span class="tv-in"><?= $topluIk('saat') ?><input type="time" data-f="entry_clock"></span></label>
            <label><span class="form-label">Çıkış saati</span><span class="tv-in"><?= $topluIk('saat') ?><input type="time" data-f="exit_clock"></span></label>
            <label class="span-2"><span class="form-label">Kartsız kişi sayısı</span><span class="tv-in"><?= $topluIk('kisiler') ?><input type="number" min="0" max="<?= (int)$topluLimit ?>" step="1" inputmode="numeric" value="0" data-f="kartsiz_adet"></span></label>
        </div>
        <label class="tv-toggle"><input type="checkbox" data-tp="kartli"><span class="tv-toggle-kutu"><?= $topluIk('kart') ?><span>Kartlı giriş ekle</span></span></label>
        <div class="tp-kartli" hidden>
            <div class="tp-kart-arac">
                <label class="tp-ilkn">İlk <input type="number" min="1" max="<?= (int)$topluLimit ?>" value="10" inputmode="numeric" data-f="ilkn"> boş kartı seç</label>
                <button type="button" class="btn btn-sm tv-sec" data-tp="sec">Seç</button>
                <button type="button" class="btn btn-sm btn-ghost tv-temizle" data-tp="temizle"><?= $topluIk('cop') ?>Temizle</button>
            </div>
            <?php if ($sirali): ?>
            <div class="tp-kartlar" role="group" aria-label="<?= h($t['name']) ?> için boş kartlar">
                <?php foreach ($sirali as $k): ?>
                <?php $kTf = (int)($k['tanim_foreman_id'] ?? 0); ?>
                <label class="tp-kart<?= $kTipi($k) === $tid ? ' tp-kart-esles' : '' ?>"<?= $kTf > 0 ? ' data-tanim-foreman="' . $kTf . '"' : '' ?>><input type="checkbox" value="<?= (int)$k['id'] ?>"><?= $topluIk('kart') ?><span><?= h($k['card_no']) ?><?= $kTf > 0 ? ' 🏷' : '' ?></span></label>
                <?php endforeach; ?>
            </div>
            <?php else: ?>
            <p class="muted tp-bos">Bu gün için boş kart yok; yalnız kartsız kişi ekleyebilirsiniz.</p>
            <?php endif; ?>
        </div>
        </div>
    </section>
    <?php endforeach; ?>
    </details>

    <div class="tp-toplam" aria-live="polite"><strong>Toplam:</strong> <span id="tpToplam">0</span> kişi <span class="tp-asim" id="tpAsim" hidden>— en fazla <?= (int)$topluLimit ?> kayıt eklenebilir</span></div>
    <div class="tp-mesaj" id="tpMesaj" role="alert" hidden></div>
    <div class="tp-onizle" id="tpOnizle" hidden></div>

    <div class="isk-card-form-actions tp-aksiyon tv-foot">
        <button type="button" class="btn btn-primary tv-btn" id="tpOnizleBtn"><?= $topluIk('ara') ?><span class="tv-bt">Önizle</span></button>
        <button type="button" class="btn tv-btn tv-kaydet" id="tpKaydetBtn" disabled><?= $topluIk('kaydet') ?><span class="tv-bt">Kaydet</span></button>
        <button type="button" class="btn btn-ghost tv-btn tv-vazgec" onclick="this.closest('dialog').close()"><?= $topluIk('kapat') ?><span class="tv-bt">Vazgeç</span></button>
    </div>
</form>
<script>
// Servis sayaçları: − / + düğmeleri (Servis Ücreti penceresindeki görünümle aynı). Değer değişince önizleme/Kaydet kapısı input olayıyla sıfırlanır.
(function () {
    document.querySelectorAll('#tpServis .sv-sayac').forEach(function (s) {
        var inp = s.querySelector('input'), max = parseInt(inp.max, 10) || 99;
        function v() { var n = parseInt(inp.value, 10); return isFinite(n) && n > 0 ? n : 0; }
        function yaz(n) { inp.value = Math.max(0, Math.min(max, n)); inp.dispatchEvent(new Event('input', { bubbles: true })); inp.dispatchEvent(new Event('change', { bubbles: true })); }
        s.querySelector('.sv-eksi').addEventListener('click', function () { yaz(v() - 1); });
        s.querySelector('.sv-arti').addEventListener('click', function () { yaz(v() + 1); });
    });
})();
</script>
<script>
// v294 — Toplu İşlem penceresi. Veri sunucudadır: burada yalnız toplama, önizleme
// çağrısı ve "temiz önizleme olmadan Kaydet yok" kapısı vardır.
(function () {
    var dlg = document.getElementById('toplu');
    var form = dlg.querySelector('form');
    var limit = parseInt(dlg.getAttribute('data-limit'), 10) || 250;
    var bugun = dlg.getAttribute('data-bugun') === '1';
    var gun = dlg.getAttribute('data-work-date');   // v560: tarih kutusuyla değişir
    var gunIlk = gun, bugunTarih = dlg.getAttribute('data-today') || '';
    var tarihEl = document.getElementById('tpTarih');
    var sabitCavus = parseInt(dlg.getAttribute('data-cavus-sabit'), 10) || 0;
    var cavusSel = document.getElementById('tpCavus');
    var gruplar = [].slice.call(dlg.querySelectorAll('.tp-grup'));
    var btnOn = document.getElementById('tpOnizleBtn'), btnKay = document.getElementById('tpKaydetBtn');
    var elMesaj = document.getElementById('tpMesaj'), elOn = document.getElementById('tpOnizle');
    var elTop = document.getElementById('tpToplam'), elAsim = document.getElementById('tpAsim');
    var onizlemeImza = null, kaydediyor = false, tumunuGoster = false, sonYanit = null;
    // v560: «Sadece fazla mesai» kutuları, servis adetleri ve «aynı güne daha önce ekleme» onayı.
    var sfmKisiEls = [].slice.call(dlg.querySelectorAll('[data-sfm-kisi]'));
    var svBuyukEl = document.getElementById('tpSvBuyuk'), svKucukEl = document.getElementById('tpSvKucuk');
    var tekrarGerekli = false;
    function sfmSaatEl(tid) { return dlg.querySelector('[data-sfm-saat="' + tid + '"]'); }
    function svAdet(el) { if (!el) return 0; var n = parseInt(el.value, 10); return isFinite(n) && n > 0 ? n : 0; }
    function sfmToplam() { return sfmKisiEls.reduce(function (t, c) { return t + tamsayi(c.value); }, 0); }
    function trTarih(iso) { return iso.slice(8, 10) + '.' + iso.slice(5, 7) + '.' + iso.slice(0, 4); }

    function btnYaz(b, m) { var sp = b.querySelector('.tv-bt'); (sp || b).textContent = m; }
    function alan(g, f) { return g.querySelector('[data-f="' + f + '"]'); }
    function kutular(g) { return [].slice.call(g.querySelectorAll('.tp-kartlar input[type=checkbox]')); }
    function adet(g) { var n = parseInt(alan(g, 'kartsiz_adet').value, 10); return isFinite(n) && n > 0 ? n : 0; }
    function secili(g) { return kutular(g).filter(function (c) { return c.checked; }); }
    // v504: kişi sayısı ile hızlı giriş (Tam + Fazla mesai). Sunucu gruplarını KENDİ üretir; buradaki hesap yalnız önizleme.
    var hizliKutular = [].slice.call(dlg.querySelectorAll('[data-hizli-tam],[data-hizli-yarim],[data-hizli-cift]'));
    var fmKapEl = document.getElementById('tpFmSatirlar'), fmEkleEl = document.getElementById('tpFmEkle'), fmOnEl = document.getElementById('tpFmOnizleme');
    var FM_SATIR_UST = 20;
    function fmSatirlari() { return [].slice.call(fmKapEl.querySelectorAll('[data-fm-satir]')); }
    // Satır girdisi: [{kisi, saat}] — boş (kişi 0) satır sunucuda da yok sayılır.
    function fmOku() { return fmSatirlari().map(function (r) { return { kisi: tamsayi(r.querySelector('[data-fm-kisi]').value), saat: r.querySelector('[data-fm-saat]').value.trim() }; }); }
    function tamsayi(x) { var n = parseInt(x, 10); return isFinite(n) && n > 0 ? n : 0; }
    function hizliToplam() { return hizliKutular.reduce(function (t, c) { return t + tamsayi(c.value); }, 0); }
    // pdks_toplu_fm_dagit() aynası: en büyük kalan; beraberlikte büyük kalan > büyük mevcut > sıra; mevcudu aşmaz.
    function fmDagit(mevcut, kisi) {
        var anah = Object.keys(mevcut), toplam = 0, dag = {}, kalan = {};
        anah.forEach(function (k) { toplam += mevcut[k]; });
        anah.forEach(function (k) { dag[k] = 0; });
        if (kisi < 1) return { ok: true, dagilim: dag };
        if (kisi > toplam) return { ok: false, dagilim: dag, hata: 'Fazla mesai kişi sayısı (' + kisi + ') çalışan sayısını (' + toplam + ') aşıyor.' };
        var sira = {}; anah.forEach(function (k, i) { sira[k] = i; });
        var dagTop = 0;
        anah.forEach(function (k) { dag[k] = Math.floor(kisi * mevcut[k] / toplam); kalan[k] = (kisi * mevcut[k]) % toplam; dagTop += dag[k]; });
        var artan = kisi - dagTop;
        anah.slice().sort(function (a, b) { return (kalan[b] - kalan[a]) || (mevcut[b] - mevcut[a]) || (sira[a] - sira[b]); })
            .forEach(function (k) { if (artan > 0 && dag[k] < mevcut[k]) { dag[k]++; artan--; } });
        return { ok: artan === 0, dagilim: dag };
    }
    function fmDakika(s) {
        s = String(s || '').trim().replace(',', '.');
        if (s === '' || isNaN(Number(s))) return null;
        var dk = Math.round(Number(s) * 60);
        return (dk < 15 || dk > 720 || dk % 15 !== 0) ? null : dk;
    }
    // Havuz kategori sırası = PHP PDKS_TOPLU_FM_HAVUZ (beraberlik sırası). Rampacı havuza girmez.
    var HAVUZ = ['KADIN_TAM', 'ERKEK_TAM', 'KADIN_YARIM', 'ERKEK_YARIM', 'SERITCI'];
    var HAVUZ_AD = { KADIN_TAM: 'Kadın Tam', ERKEK_TAM: 'Erkek Tam', KADIN_YARIM: 'Kadın Yarım', ERKEK_YARIM: 'Erkek Yarım', SERITCI: 'Şeritçi' };
    function katOf(c) {
        var k = c.getAttribute('data-hizli-kod'), tur = c.hasAttribute('data-hizli-yarim') ? 'YARIM' : 'TAM';
        return (k === 'KADIN' || k === 'ERKEK') ? k + '_' + tur : (k === 'SERITCI' ? 'SERITCI' : null);
    }
    function fmHavuz() {
        var h = {};
        HAVUZ.forEach(function (k) { h[k] = 0; });
        hizliKutular.forEach(function (c) { if (c.hasAttribute('data-hizli-cift')) return; var k = katOf(c); if (k) h[k] += tamsayi(c.value); });
        return h;
    }
    // pdks_toplu_fm_coklu_dagit() aynası: satırlar GİRİŞ SIRASIYLA, her biri kalan havuzdan fmDagit ile; toplam havuzu aşamaz.
    function fmCokluDagit(mevcut, satirlar) {
        var kalan = {}, toplam = {}, havuz = 0, istenen = 0, cikti = [];
        Object.keys(mevcut).forEach(function (k) { kalan[k] = mevcut[k]; toplam[k] = 0; havuz += mevcut[k]; });
        satirlar.forEach(function (r) { istenen += r.kisi; });
        if (istenen > havuz) return { ok: false, hata: 'Fazla mesai satırlarındaki toplam kişi (' + istenen + ') fazla mesai havuzunu (' + havuz + ' kişi) aşıyor; bir kişi yalnız tek satıra yazılabilir.' };
        for (var i = 0; i < satirlar.length; i++) {
            var d = fmDagit(kalan, satirlar[i].kisi);
            if (!d.ok) return { ok: false, hata: 'Fazla mesai ' + (i + 1) + '. satır: ' + (d.hata || 'dağıtım yapılamadı.') };
            Object.keys(d.dagilim).forEach(function (k) { kalan[k] -= d.dagilim[k]; toplam[k] += d.dagilim[k]; });
            cikti.push(d.dagilim);
        }
        return { ok: true, satirlar: cikti, toplam: toplam };
    }
    // Kişisi olan satırların saat/dağıtım denetimi. {ok, hata, satirlar:[{kisi,saat,dk}], dagit}
    function fmDurum() {
        var ham = fmOku().filter(function (r) { return r.kisi > 0; });
        for (var i = 0; i < ham.length; i++) {
            ham[i].dk = fmDakika(ham[i].saat);
            if (ham[i].dk === null) return { ok: false, hata: 'Fazla mesai ' + (i + 1) + '. satır: saat geçersiz (0,25 saat adımıyla, en çok 12 saat).', satirlar: ham };
        }
        if (!ham.length) return { ok: true, satirlar: ham, dagit: null };
        var d = fmCokluDagit(fmHavuz(), ham);
        return d.ok ? { ok: true, satirlar: ham, dagit: d } : { ok: false, hata: d.hata, satirlar: ham };
    }
    function fmOnizle() {
        var st = fmSatirlari();
        st.forEach(function (r) { var sil = r.querySelector('[data-fm-sil]'); if (sil) sil.hidden = st.length < 2; });
        fmEkleEl.disabled = st.length >= FM_SATIR_UST;
        var vars = 'Fazla mesai kişileri Kadın/Erkek (Tam, Yarım) ve Şeritçi sayısına orantılı dağıtılır.';
        var du = fmDurum();
        if (!du.satirlar.length) { fmOnEl.textContent = vars; return; }
        if (!du.ok) { fmOnEl.textContent = du.hata; return; }
        function sa(c) { var hh = Math.floor(c / 60) % 24, mm = c % 60; return (hh < 10 ? '0' : '') + hh + ':' + (mm < 10 ? '0' : '') + mm + (c >= 1440 ? ' (+1 gün)' : ''); }
        var satirlar = [], genel = 0;
        du.satirlar.forEach(function (r, i) {
            var p = [];
            Object.keys(du.dagit.satirlar[i]).forEach(function (k) {
                var n = du.dagit.satirlar[i][k];
                if (n < 1) return;
                var baz = k.slice(-5) === 'YARIM' ? 12 * 60 + 30 : 17 * 60;
                p.push(n + ' ' + HAVUZ_AD[k] + ' → ' + sa(baz + r.dk));
            });
            genel += r.kisi;
            satirlar.push((i + 1) + '. satır (' + r.kisi + ' kişi × ' + r.saat + ' sa): ' + p.join(' · '));
        });
        fmOnEl.textContent = satirlar.join('\n') + '\nToplam FM: ' + genel + ' kişi / havuz ' + HAVUZ.reduce(function (t, k) { return t + fmHavuz()[k]; }, 0);
    }
    function fmSatirEkle() {
        if (fmSatirlari().length >= FM_SATIR_UST) return;
        var ilk = fmKapEl.querySelector('[data-fm-satir]'), y = ilk.cloneNode(true);
        y.querySelectorAll('input').forEach(function (i) { i.removeAttribute('id'); i.value = i.hasAttribute('data-fm-kisi') ? '0' : ''; });
        fmKapEl.appendChild(y); fmOnizle();
        var g = y.querySelector('[data-fm-kisi]'); if (g) g.focus();
    }
    fmEkleEl.addEventListener('click', fmSatirEkle);
    fmKapEl.addEventListener('click', function (e) {
        var b = e.target.closest ? e.target.closest('[data-fm-sil]') : null;
        if (!b || fmSatirlari().length < 2) return;
        b.closest('[data-fm-satir]').remove(); fmOnizle(); sayaclar(); gecersiz();
    });
    function toplamKisi() { return gruplar.reduce(function (t, g) { return t + secili(g).length + adet(g); }, hizliToplam() + sfmToplam()); }

    // v303: tanımlı kart (label[data-tanim-foreman]) yalnız tanımlı olduğu çavuş seçiliyken görünür;
    // başka çavuşta gizlenir, seçimi kalkar ve "İlk N" seçimine girmez. Sunucu ayrıca reddeder.
    function cavusId() { return String(cavusSel ? (parseInt(cavusSel.value, 10) || 0) : sabitCavus); }
    function tanimGizli(c) { var t = c.parentNode.getAttribute('data-tanim-foreman'); return t !== null && t !== cavusId(); }
    // Bir kart yalnız TEK grupta seçilebilir: başka grupta işaretliyse bu grupta pasif.
    function kartKilitleri() {
        var alinan = {};
        gruplar.forEach(function (g) { kutular(g).forEach(function (c) { if (tanimGizli(c)) c.checked = false; }); });
        gruplar.forEach(function (g, i) { secili(g).forEach(function (c) { alinan[c.value] = i; }); });
        gruplar.forEach(function (g, i) {
            kutular(g).forEach(function (c) {
                var gizli = tanimGizli(c);
                var baska = alinan.hasOwnProperty(c.value) && alinan[c.value] !== i;
                c.disabled = baska || gizli;
                c.parentNode.hidden = gizli; c.parentNode.style.display = gizli ? 'none' : '';   // CSS display kuralı [hidden]'ı ezebilir
                c.parentNode.classList.toggle('tp-kart-pasif', baska);
            });
        });
    }
    function sayaclar() {
        gruplar.forEach(function (g) {
            var k = secili(g).length, m = adet(g);
            g.querySelector('.tp-sayac').textContent = k + ' kartlı + ' + m + ' kartsız = ' + (k + m) + ' kişi';
        });
        var t = toplamKisi();
        elTop.textContent = t;
        elAsim.hidden = t <= limit;
        btnOn.disabled = t > limit;
    }
    function mesaj(satirlar) {
        elMesaj.textContent = '';
        if (!satirlar || !satirlar.length) { elMesaj.hidden = true; return; }
        var ul = document.createElement('ul');
        satirlar.forEach(function (s) { var li = document.createElement('li'); li.textContent = s; ul.appendChild(li); });
        elMesaj.appendChild(ul); elMesaj.hidden = false;
    }
    function veri() {
        var gr = [];
        gruplar.forEach(function (g) {
            var ids = secili(g).map(function (c) { return parseInt(c.value, 10); });
            var m = adet(g);
            if (!ids.length && !m) return;
            gr.push({ worker_type_id: parseInt(g.getAttribute('data-tip'), 10), entry_clock: alan(g, 'entry_clock').value,
                      exit_date: alan(g, 'exit_date').value, exit_clock: alan(g, 'exit_clock').value, kart_ids: ids, kartsiz_adet: m });
        });
        // istek_id: sayfa/pencere çizilirken sunucuda üretilir; Kaydet tekrarlanırsa AYNI değer gider (tekrar gönderim koruması).
        var hz = { tam: {}, yarim: {}, cift: {}, sadece_fm: {}, fm: fmOku().filter(function (r) { return r.kisi > 0; }) };
        sfmKisiEls.forEach(function (c) { var n = tamsayi(c.value); if (!n) return; var tid = c.getAttribute('data-sfm-kisi'); hz.sadece_fm[tid] = { kisi: n, saat: (sfmSaatEl(tid).value || '').trim() }; });
        hizliKutular.forEach(function (c) { var n = tamsayi(c.value); if (!n) return; if (c.hasAttribute('data-hizli-cift')) hz.cift[c.getAttribute('data-hizli-cift')] = n; else if (c.hasAttribute('data-hizli-yarim')) hz.yarim[c.getAttribute('data-hizli-yarim')] = n; else hz.tam[c.getAttribute('data-hizli-tam')] = n; });
        return { hizli: hz, csrf: dlg.getAttribute('data-csrf'), istek_id: dlg.getAttribute('data-istek-id'), foreman_id: cavusSel ? (parseInt(cavusSel.value, 10) || 0) : sabitCavus,
                 work_date: gun, servis: { buyuk: svAdet(svBuyukEl), kucuk: svAdet(svKucukEl) }, reason: document.getElementById('tpReason').value.trim(), note: '', gruplar: gr };
    }
    function istemciHatalari(v) {
        var h = [];
        if (v.foreman_id < 1) h.push('Çavuş seçin.');
        if (!v.reason) h.push('Ekleme nedeni zorunludur.');
        var t = toplamKisi();
        if (t < 1) h.push('En az bir kişi sayısı girin ya da kart seçin.');
        var fd = fmDurum();
        if (!fd.ok) h.push(fd.hata);
        sfmKisiEls.forEach(function (c) {
            if (!tamsayi(c.value)) return;
            var tid = c.getAttribute('data-sfm-kisi'), ad = (c.getAttribute('aria-label') || '').replace(' sadece fazla mesai kişi sayısı', '');
            if (fmDakika(sfmSaatEl(tid).value) === null) h.push(ad + ' sadece fazla mesai: saat geçersiz (0,25 saat adımıyla, en çok 12 saat).');
        });
        if (!tarihEl || !/^\d{4}-\d{2}-\d{2}$/.test(gun) || (bugunTarih && gun > bugunTarih)) h.push('Geçerli bir mesai tarihi seçin (gelecek tarih olamaz).');
        if (t > limit) h.push('Bir toplu işlemde en fazla ' + limit + ' kayıt eklenebilir (seçilen: ' + t + ').');
        v.gruplar.forEach(function (g) {
            var ad = (dlg.querySelector('.tp-grup[data-tip="' + g.worker_type_id + '"]') || {getAttribute: function () { return ''; }}).getAttribute('data-ad');
            if (!g.entry_clock) h.push(ad + ': giriş saati zorunludur.');
            var cikisVar = g.exit_clock !== '' || g.exit_date !== '';
            if (cikisVar && (g.exit_clock === '' || g.exit_date === '')) h.push(ad + ': çıkış tarihi ve saati birlikte girilmelidir.');
            if (!cikisVar) {
                if (!bugun) h.push(ad + ': geçmiş günde çıkış tarihi ve saati zorunludur.');
                else if (g.kartsiz_adet > 0) h.push(ad + ': kartsız kişide çıkış zorunludur.');
            }
        });
        return h;
    }
    // Çıkış saati boşsa (yalnız bugün için geçerli) çıkış gününü de boş gönder.
    function temizVeri() {
        var v = veri();
        v.gruplar.forEach(function (g) { if (g.exit_clock === '') g.exit_date = ''; });
        return v;
    }
    function imza() { return JSON.stringify(temizVeri()); }
    function gecersiz() {
        if (!elOn.hidden) elOn.classList.add('tp-eski');
        onizlemeImza = null; btnKay.disabled = true;
    }
    // v560: Kaydet = temiz önizleme VAR ve (daha önce ekleme uyarısı varsa) «Yine de ekle» işaretli.
    function kaydetDurum() {
        var cb = document.getElementById('tpTekrarOnay');
        btnKay.disabled = onizlemeImza === null || kaydediyor || (tekrarGerekli && !(cb && cb.checked));
    }

    function saat(s) {
        if (!s) return null;
        var d = s.slice(0, 10), h = s.slice(11, 16);
        return d === gun ? h : d.slice(8, 10) + '.' + d.slice(5, 7) + ' ' + h;
    }
    function td(tr, metin, sinif) { var c = document.createElement('td'); c.textContent = metin; if (sinif) c.className = sinif; tr.appendChild(c); return c; }
    function onizleCiz(y) {
        elOn.textContent = ''; elOn.classList.remove('tp-eski'); elOn.hidden = false;
        var satirlar = y.satirlar || [], hatalar = y.hatalar || [];
        // Engellemeyen uyarılar (ör. aynı saatlerde kartsız kayıt zaten var) — sarı kutu, Kaydet'i kapatmaz.
        if ((y.uyarilar || []).length) {
            var uk = document.createElement('div'); uk.className = 'tp-uyari'; uk.setAttribute('role', 'status');
            var uu = document.createElement('ul');
            y.uyarilar.forEach(function (s) { var li = document.createElement('li'); li.textContent = s; uu.appendChild(li); });
            uk.appendChild(uu); elOn.appendChild(uk);
        }
        // v560: aynı çavuş + günde DAHA ÖNCE elle eklenmiş kayıt → sarı uyarı + «Yine de ekle» onayı (işaretlenmeden Kaydet kapalı).
        tekrarGerekli = false;
        var onc = y.onceki_ekleme || null;
        if (onc && onc.adet > 0 && satirlar.length) {
            tekrarGerekli = true;
            var ok = document.createElement('div'); ok.className = 'tp-uyari tp-tekrar'; ok.setAttribute('role', 'alert');
            var dagilim = Object.keys(onc.tipler || {}).map(function (k) { return k + ' ' + onc.tipler[k]; }).join(', ');
            var son = onc.son ? ' Son ekleme: ' + onc.son.slice(8, 10) + '.' + onc.son.slice(5, 7) + '.' + onc.son.slice(0, 4) + ' ' + onc.son.slice(11, 16) + '.' : '';
            var pm = document.createElement('p'); pm.style.margin = '0 0 6px';
            pm.textContent = '⚠ Bu çavuşun ' + trTarih(gun) + ' gününe daha önce ' + onc.adet + ' elle kayıt eklenmiş (' + dagilim + ').' + son + ' Üstüne tekrar eklemek istediğinizden emin olun.';
            var lb = document.createElement('label'); lb.className = 'tp-tekrar-onay';
            var cb = document.createElement('input'); cb.type = 'checkbox'; cb.id = 'tpTekrarOnay';
            cb.addEventListener('change', function () { kaydetDurum(); });
            lb.appendChild(cb); lb.appendChild(document.createTextNode(' Yine de ekle'));
            ok.appendChild(pm); ok.appendChild(lb); elOn.appendChild(ok);
        }
        var sv = y.servis || null;
        if (sv && (sv.buyuk > 0 || sv.kucuk > 0) && satirlar.length) {
            var sp = document.createElement('p'); sp.className = 'muted tp-yeni';
            sp.textContent = 'Servis: ' + [sv.buyuk > 0 ? sv.buyuk + ' Büyük' : '', sv.kucuk > 0 ? sv.kucuk + ' Küçük' : ''].filter(Boolean).join(' + ') + ' — kayıtla birlikte eklenecek.';
            elOn.appendChild(sp);
        }
        if (hatalar.length) {
            var kutu = document.createElement('div'); kutu.className = 'tp-genel-hata';
            var ul = document.createElement('ul');
            hatalar.forEach(function (s) { var li = document.createElement('li'); li.textContent = s; ul.appendChild(li); });
            kutu.appendChild(ul); elOn.appendChild(kutu);
        }
        if (y.yeni_mesai && satirlar.length) {
            var p = document.createElement('p'); p.className = 'muted tp-yeni'; p.textContent = 'Bu çavuş için bu gün mesai yok: kayıtla birlikte yeni mesai açılacak.'; elOn.appendChild(p);
        }
        (y.ozet || []).forEach(function (o) {
            var d = document.createElement('div'); d.className = 'tp-ozet';
            d.textContent = o.tip + ': ' + o.kartli + ' kartlı + ' + o.kartsiz + ' kartsız = ' + o.toplam + ' kişi'; elOn.appendChild(d);
        });
        if (!satirlar.length) return;
        var hataSayisi = satirlar.filter(function (s) { return s.durum !== 'ok'; }).length;
        var uzun = satirlar.length > 30;
        var goster = satirlar.filter(function (s) { return !uzun || tumunuGoster || s.durum !== 'ok'; });
        if (uzun) {
            var b = document.createElement('button'); b.type = 'button'; b.className = 'btn btn-sm tp-hepsi';
            b.textContent = tumunuGoster ? 'Yalnız hatalıları göster' : 'Tümünü göster (' + satirlar.length + ' satır)';
            b.addEventListener('click', function () { tumunuGoster = !tumunuGoster; onizleCiz(y); });
            var n = document.createElement('p'); n.className = 'muted tp-yeni';
            n.textContent = satirlar.length + ' satır, ' + hataSayisi + ' hatalı' + (tumunuGoster || hataSayisi ? '' : ' — ayrıntı için tümünü gösterin') + '.';
            elOn.appendChild(n); elOn.appendChild(b);
        }
        if (!goster.length) return;
        var w = document.createElement('div'); w.className = 'tp-tablo-kap';
        var t = document.createElement('table'); t.className = 'data-table tp-tablo';
        var hd = document.createElement('thead'), hr = document.createElement('tr');
        ['Tip', 'Kart', 'Giriş', 'Çıkış', 'Durum'].forEach(function (s) { var th = document.createElement('th'); th.textContent = s; hr.appendChild(th); });
        hd.appendChild(hr); t.appendChild(hd);
        var tb = document.createElement('tbody');
        goster.forEach(function (s) {
            var tr = document.createElement('tr'); if (s.durum !== 'ok') tr.className = 'tp-satir-hata';
            td(tr, s.tip || '—'); td(tr, s.kartsiz ? 'Kartsız' : (s.kart_no || '—'));
            td(tr, saat(s.giris) || '—'); td(tr, saat(s.cikis) || 'içeride');
            td(tr, s.durum === 'ok' ? '✓ Uygun' : (s.hata || 'Hata'), s.durum === 'ok' ? 'tp-ok' : 'tp-hata-metin');
            tb.appendChild(tr);
        });
        t.appendChild(tb); w.appendChild(t); elOn.appendChild(w);
    }
    function temizMi(y) {
        return !!y && y.ok === true && !(y.hatalar || []).length && (y.satirlar || []).length > 0
            && (y.satirlar || []).every(function (s) { return s.durum === 'ok'; });
    }
    function istek(url, v) {
        return fetch(url, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' }, body: JSON.stringify(v) })
            .then(function (r) { return r.json().catch(function () { return { ok: false, hatalar: ['Sunucu yanıtı okunamadı.'] }; }); })
            .catch(function () { return { ok: false, hatalar: ['Sunucuya ulaşılamadı. Bağlantınızı kontrol edin.'] }; });
    }

    btnOn.addEventListener('click', function () {
        if (kaydediyor) return;
        var v = temizVeri(), h = istemciHatalari(v);
        mesaj(h); gecersiz(); elOn.hidden = true;
        if (h.length) return;
        btnOn.disabled = true; btnYaz(btnOn, 'Önizleniyor…');
        istek(dlg.getAttribute('data-url-onizle'), v).then(function (y) {
            btnYaz(btnOn, 'Önizle'); sayaclar();
            if (y.error) { mesaj([y.error]); return; }
            sonYanit = y; onizleCiz(y);
            if (temizMi(y)) { onizlemeImza = JSON.stringify(v); kaydetDurum(); mesaj([]); }
            else if (!(y.satirlar || []).length && (y.hatalar || []).length) { elOn.hidden = false; }
            elOn.scrollIntoView({ block: 'nearest' });
        });
    });
    btnKay.addEventListener('click', function () {
        if (kaydediyor || btnKay.disabled) return;
        var v = temizVeri();
        if (onizlemeImza === null || JSON.stringify(v) !== onizlemeImza) { gecersiz(); mesaj(['Girdiler değişti — önce yeniden önizleyin.']); return; }
        kaydediyor = true; btnKay.disabled = true; btnOn.disabled = true; btnYaz(btnKay, 'Kaydediliyor…');
        var cbOnay = document.getElementById('tpTekrarOnay');
        if (tekrarGerekli && !(cbOnay && cbOnay.checked)) { btnKay.disabled = true; mesaj(['Bu güne daha önce kayıt eklenmiş — «Yine de ekle» kutusunu işaretleyin.']); return; }
        v.onceki_onay = !!(cbOnay && cbOnay.checked);
        istek(dlg.getAttribute('data-url-ekle'), v).then(function (y) {
            if (y && y.ok === true && y.redirect) { location.href = y.redirect; return; }
            kaydediyor = false; btnYaz(btnKay, 'Kaydet'); gecersiz(); sayaclar();
            if (y && y.error) mesaj([y.error]); else { sonYanit = y || {}; if ((y.satirlar || []).length || (y.hatalar || []).length) onizleCiz(y); else mesaj(['Kayıt yapılamadı.']); }
        });
    });

    form.addEventListener('input', function (e) { if (e.target.getAttribute('data-f') === 'ilkn' || e.target.id === 'tpTekrarOnay') return; fmOnizle(); kartKilitleri(); sayaclar(); gecersiz(); });
    form.addEventListener('change', function (e) { if (e.target.getAttribute('data-f') === 'ilkn' || e.target.id === 'tpTekrarOnay') return; fmOnizle(); kartKilitleri(); sayaclar(); gecersiz(); });
    // v560: mesai tarihi seçimi — çıkış günü kutuları ve etiketler yeni güne çekilir; önizleme geçersiz olur.
    if (tarihEl) tarihEl.addEventListener('change', function () {
        var yeni = tarihEl.value;
        if (!/^\d{4}-\d{2}-\d{2}$/.test(yeni) || (bugunTarih && yeni > bugunTarih)) { tarihEl.value = gun; mesaj(['Geçerli bir mesai tarihi seçin (gelecek tarih olamaz).']); return; }
        gruplar.forEach(function (g) { var ex = alan(g, 'exit_date'); if (ex && (ex.value === gun || ex.value === '')) ex.value = yeni; });
        gun = yeni; bugun = (bugunTarih !== '' && gun === bugunTarih);
        var et = document.getElementById('tpGunEt'); if (et) et.textContent = trTarih(gun);
        [].slice.call(dlg.querySelectorAll('.tp-giris-gun')).forEach(function (sp) { sp.textContent = trTarih(gun); });
        var bn = document.getElementById('tpBugunNot'); if (bn) bn.hidden = !bugun;
        var tn = document.getElementById('tpTarihNot'); if (tn) tn.hidden = gun === gunIlk;
        mesaj([]); elOn.hidden = true; elOn.textContent = ''; gecersiz();
    });
    gruplar.forEach(function (g) {
        // v297: kart listesi varsayılan GİZLİ. Kapatınca bu grubun seçili kartları temizlenir
        // (change olayı form dinleyicisine de ulaşır: kilitler/sayaç/önizleme geçersizliği güncellenir).
        var anahtar = g.querySelector('[data-tp="kartli"]'), kartli = g.querySelector('.tp-kartli');
        anahtar.addEventListener('change', function () {
            kartli.hidden = !anahtar.checked;
            g.classList.toggle('tv-kartli-acik', anahtar.checked);
            if (!anahtar.checked) kutular(g).forEach(function (c) { c.checked = false; });
        });
        g.querySelector('[data-tp="sec"]').addEventListener('click', function () {
            var n = parseInt(alan(g, 'ilkn').value, 10) || 0;
            kutular(g).forEach(function (c) { if (!c.disabled) c.checked = false; });
            kartKilitleri();
            kutular(g).filter(function (c) { return !c.disabled; }).slice(0, n).forEach(function (c) { c.checked = true; });
            kartKilitleri(); sayaclar(); gecersiz();
        });
        g.querySelector('[data-tp="temizle"]').addEventListener('click', function () {
            kutular(g).forEach(function (c) { c.checked = false; });
            kartKilitleri(); sayaclar(); gecersiz();
        });
    });
    kartKilitleri(); sayaclar(); fmOnizle();
})();
</script>
</dialog>
