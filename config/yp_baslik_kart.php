<?php
// =========================================================
// config/yp_baslik_kart.php — v701: SEBO araç yüklemesi Kayıt Düzenle'sinde Genel Bilgiler + Nakliye Bilgileri kartları
//   Çizer + form girdisini okur (yazma: config/sebo_duzeltme_core.php; SEBO'ya köprü ajanı yazar). Eski form alanları (Bölge, Alıcı, Cinsi, Ürün Sahibi, Marka, Gümrük, Casus No, Ulaşım,
//   Gideceği Ülke, Ürün) SEBO araç yüklemesinde yok → ekranda da yok; kayıtlı değerleri korunur (record_edit.php).
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

require_once __DIR__ . '/sebo_duzeltme_core.php';

/** Ekrandaki alan → SEBO'da düzeltilen alan (SEBO_DUZELTME_TANIM['yukleme_duzelt']; kart alanları seçim kutusudur). */
const YPSF_BASLIK_ALAN = [
    'firma' => 'cari_ref', 'tarih' => 'tarih', 'parti_no' => 'parti_no', 'depo' => 'depo_ref', 'aciklama' => 'aciklama', 'aciklama2' => 'aciklama2',
    'nakliye_sirketi' => 'nakliyatci_ref', 'sofor_adi' => 'sofor', 'telefon' => 'sofor_tel', 'on_plaka' => 'plaka', 'arka_plaka' => 'dorse', 'sofor_not' => 'sofor_not',
];

/**
 * v761: SEBO'daki "Düzeltme/Değişiklik Yapılamaz!" kilidi: yüklemenin ihracat faturası (maliyeti) varsa BÜTÜN fiş kapalıdır, başlık da
 * paletler de. Fatura SEBO'da silinince / iptal edilince FTR_REF boşalır, kilit kendiliğinden kalkar. '' = kilit yok; değilse ekrandaki neden.
 */
function ypsf_fatura_kilidi(?array $ysg): string
{
    $no = (int)($ysg['ftr_ref'] ?? 0);
    return $no > 0 ? 'Düzeltme / değişiklik yapılamaz: bu yüklemenin ihracat faturası (maliyeti) var, Fatura Ref ' . $no . '. Fatura silinir ya da iptal edilirse açılır.' : '';
}

/** Kilit nedeni kutusu (+ faturayı görebilene bağlantı). Kilit yoksa boş. */
function ypsf_fatura_kilidi_kutusu(?array $ysg): string
{
    $neden = ypsf_fatura_kilidi($ysg);
    if ($neden === '') return '';
    require_once __DIR__ . '/ihracat_maliyet_core.php';
    return '<div class="lock-banner no-print" data-fatura-kilidi><span class="lock-banner-icon" aria-hidden="true">🔒</span><div class="lock-banner-body">' . h($neden) . '</div>'
        . (im_fatura_can() ? '<a class="btn btn-sm" href="ihracat_maliyet.php?ref=' . (int)$ysg['ftr_ref'] . '">Faturayı aç</a>' : '') . '</div>';
}

/** Başlık bu kullanıcı için şu an düzeltilebilir mi? '' = evet; değilse ekranda yazılacak neden. */
function ypsf_baslik_engel(PDO $pdo, array $record, ?array $ysg, int $uid): string
{
    if ($ysg === null) return 'SEBO\'daki yükleme bulunamadı.';
    if ((int)($ysg['silindi'] ?? 0) === 1 || (int)($ysg['iptal'] ?? 0) === 1) return 'Yükleme silinmiş ya da iptal edilmiş.';
    if (($kilit = ypsf_fatura_kilidi($ysg)) !== '') return $kilit;
    if (!empty($record['locked_at']) || ($record['durum'] ?? '') === 'yuklendi') return 'Kayıt kilitli.';
    return sebo_duzeltme_engel($pdo, $uid);
}

/** Alanın ekrandaki (SEBO aynası + bekleyen düzeltme) değeri, karşılaştırma biçiminde. */
function ypsf_baslik_deger(array $ysg, string $alan): string
{
    return (string)sebo_duzeltme_normal(SEBO_DUZELTME_YUKLEME, $alan, $ysg[$alan] ?? null);
}

/**
 * Formdan gelen başlık: [eski, yeni] (alan → değer). Dokunulmayan metin olduğu gibi kalır, değişen metin BÜYÜK HARF olur.
 * @return array{0:array<string,string>,1:array<string,string>}
 */
function ypsf_baslik_istek(array $post): array
{
    $e = is_array($post['sebo_eski'] ?? null) ? $post['sebo_eski'] : [];
    $y = is_array($post['sebo_yeni'] ?? null) ? $post['sebo_yeni'] : [];
    $eski = []; $yeni = [];
    foreach (SEBO_DUZELTME_TANIM[SEBO_DUZELTME_YUKLEME] as $alan => $t) {
        if (!is_string($e[$alan] ?? null) || !is_string($y[$alan] ?? null)) continue;
        $eski[$alan] = trim($e[$alan]);
        $yeni[$alan] = trim($y[$alan]);
        if ($t[0] === 'metin' && $yeni[$alan] !== $eski[$alan]) $yeni[$alan] = tr_buyuk($yeni[$alan]);
    }
    return [$eski, $yeni];
}

/**
 * v701: SEBO araç yüklemesi başlığında Genel Bilgiler + Nakliye Bilgileri: yalnız SEBO araç yüklemesinin alanları.
 * $ysg = ysg_veri() sonucu (okunamazsa null → yalnız kayıttaki SEBO alanları). Kilitli başlıkta kayıttaki (kilit anındaki) değerler gösterilir.
 * Ürün SEBO başlığında yok (palet satırlarından gelir), bu yüzden burada da yok.
 * $yaz = true: YPSF_BASLIK_ALAN kutuları yazılabilir (Kaydet'te SEBO'ya gider; faturalı yüklemede çağıran $yaz = false verir: ypsf_baslik_engel);
 * $istek = kaydedilemeyen formun [eski, yeni] değerleri (yazılanlar kaybolmasın).
 */
function ypsf_baslik_kartlari(array $record, ?array $ysg, bool $yaz = false, ?array $istek = null): void
{
    $y = $ysg ?? [];
    $kilitli = !empty($record['locked_at']);
    $k = static fn(string $a): string => trim((string)($record[$a] ?? ''));
    $s = static fn(string $a): string => trim((string)($y[$a] ?? ''));
    $tam = static fn(string $a): string => (int)($y[$a] ?? 0) > 0 ? (string)(int)$y[$a] : '';
    // v742: Döviz / Kur ve Bek.Ref SEBO araç yükleme ekranında yok; başlıkta gösterilmez (aynadaki değerleri durur).
    $not = $kilitli || $s('notlar') === '' ? $k('etiket') : $s('notlar');
    $tarih = $k('tarih') !== '' && strtotime($k('tarih')) ? date('d.m.Y', strtotime($k('tarih'))) : '';
    // [etiket, değer, alan (test / bağ), geniş mi]
    $kartlar = [
        'Genel Bilgiler' => [
            ['Firma', $k('firma'), 'firma', false],
            ['Firma Kodu', $s('cari_kod'), 'cari_kod', false],
            ['Tarih', $tarih, 'tarih', false],
            ['Belge No', $tam('belge_no'), 'belge_no', false],
            ['Parti No', $k('parti_no'), 'parti_no', false],
            ['Depo', $s('depo_ad'), 'depo', false],
            ['Şube', $s('sube_ad'), 'sube', false],
            ['Fatura Ref', $tam('ftr_ref'), 'ftr_ref', false],
            ['Açıklama', $s('aciklama'), 'aciklama', false],
            ['Açıklama-2', $s('aciklama2'), 'aciklama2', false],
            ['Not', $not, 'notlar', true],
        ],
        'Nakliye Bilgileri' => [
            ['Nakliye Şirketi', $k('nakliye_sirketi'), 'nakliye_sirketi', false],
            ['Şoför Adı', $k('sofor_adi'), 'sofor_adi', false],
            ['Telefon', $k('telefon'), 'telefon', false],
            ['Ön Plaka No', $k('on_plaka'), 'on_plaka', false],
            ['Arka Plaka No', $k('arka_plaka'), 'arka_plaka', false],
            ['Şoför Notu', $s('sofor_not'), 'sofor_not', false],
        ],
    ];
    // v749: iki bölüm tek kartta yan yana (arası çizgi + ton farkı; telefonda alt alta)
    ?>
<section class="card collapsible-card ypsf-baslik ikili-kart">
    <div class="card-head card-head-toggle">
        <h2>Genel ve Nakliye Bilgileri</h2>
        <button type="button" class="toggle-arrow" aria-label="Aç/Kapat">▾</button>
    </div>
    <div class="card-body ikili">
    <?php foreach ($kartlar as $baslik => $alanlar): ?>
        <div class="ikili-yari<?= $baslik === 'Nakliye Bilgileri' ? ' ikili-nakliye' : '' ?>">
        <h3 class="ikili-baslik"><?= h($baslik) ?></h3>
        <div class="grid<?= $baslik === 'Nakliye Bilgileri' ? ' grid-nakliye' : '' ?>">
            <?php foreach ($alanlar as [$et, $deg, $alan, $genis]): ?>
            <label<?= $genis ? ' class="span-2 yk-genis"' : (in_array($et, ['Firma', 'Nakliye Şirketi'], true) ? ' class="yk-genis"' : '') ?>><span class="pt-et"><?= h($et) ?></span>
                <?php if ($yaz && isset(YPSF_BASLIK_ALAN[$alan])): ypsf_baslik_kutu($alan, $y, $istek); ?>
                <?php elseif ($alan === 'ftr_ref'):
                    require_once __DIR__ . '/ihracat_maliyet_core.php';
                    $ftrNo = (int)($y['ftr_ref'] ?? 0);
                    $ykRef = (int)($y['sebo_ref'] ?? 0);
                    $ftrLink = '';
                    $ftrLinkYazi = '';
                    if ($ftrNo > 0 && im_fatura_can()) {
                        $ftrLink = 'ihracat_maliyet.php?ref=' . $ftrNo;
                        $ftrLinkYazi = 'Faturayı aç →';
                    } elseif ($ftrNo <= 0 && $ykRef > 0 && sfh_can()) {
                        $tMap = im_yukleme_taslak_haritasi(db(), [$ykRef]);
                        if (($tid = $tMap[$ykRef] ?? 0) > 0) {
                            $ftrLink = 'ihracat_maliyet.php?taslak=' . $tid;
                            $ftrLinkYazi = 'Taslak #' . $tid . ' →';
                        }
                    } ?>
                <span class="im-ftr-satir"><input type="text" value="<?= h($deg) ?>" placeholder="—" readonly data-sebo-alan="ftr_ref"><?php if ($ftrLink !== ''): ?><a class="im-ftr-bag" href="<?= h($ftrLink) ?>"><?= h($ftrLinkYazi) ?></a><?php endif; ?></span>
                <?php elseif ($genis && str_contains($deg, "\n")): ?>
                <textarea rows="<?= min(6, substr_count($deg, "\n") + 1) ?>" readonly data-sebo-alan="<?= h($alan) ?>"><?= h($deg) ?></textarea>
                <?php else: ?>
                <input type="text" value="<?= h($deg) ?>" placeholder="—" readonly data-sebo-alan="<?= h($alan) ?>">
                <?php endif; ?>
            </label>
            <?php endforeach; ?>
        </div>
        </div>
    <?php endforeach; ?>
    </div>
</section>
<?php
}

/** Yazılabilir tek kutu: ekranda görülen değer sebo_eski'de de gider (o arada SEBO'da değişen alan ezilmesin). */
function ypsf_baslik_kutu(string $alan, array $ysg, ?array $istek): void
{
    $sa = YPSF_BASLIK_ALAN[$alan];
    [$tip, $uz] = SEBO_DUZELTME_TANIM[SEBO_DUZELTME_YUKLEME][$sa];
    $eski = $istek[0][$sa] ?? ypsf_baslik_deger($ysg, $sa);
    $deg = $istek[1][$sa] ?? $eski;
    $ad = 'name="sebo_yeni[' . $sa . ']" data-sebo-alan="' . h($alan) . '" data-sebo-yaz="1"';
    echo '<input type="hidden" name="sebo_eski[' . $sa . ']" value="' . h($eski) . '">';
    if ($tip === 'ref' || $tip === 'ref0') {
        echo '<select ' . $ad . ' data-arama><option value="">— Yazarak seçin —</option>';
        foreach (sebo_duzeltme_kartlar(db(), $sa === 'depo_ref' ? 'depo' : 'cari', (int)$eski) as $r => $kart) {
            echo '<option value="' . (int)$r . '"' . ((int)$deg === (int)$r ? ' selected' : '') . '>' . h($kart) . '</option>';
        }
        echo '</select>';
    } elseif ($tip === 'tarih') {
        echo '<input type="date" ' . $ad . ' value="' . h($deg) . '" required>';
    } else {
        // SEBO'daki uzun eski değer kesilmesin: sınır en az mevcut uzunluk (yeni değerin sınırını sunucu denetler).
        echo '<input type="text" ' . $ad . ' value="' . h($deg) . '" maxlength="' . max($uz, mb_strlen($deg)) . '" autocomplete="off"' . ($sa === 'sofor_tel' ? ' inputmode="tel"' : '') . '>';
    }
}
