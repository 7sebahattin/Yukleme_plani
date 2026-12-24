<?php
// =========================================================
// config/yp_baslik_kart.php — v701: SEBO araç yüklemesi Kayıt Düzenle'sinde Genel Bilgiler + Nakliye Bilgileri kartları
//   Yalnız çizer (okuma: ysg_veri + kayıt). Eski form alanları (Bölge, Alıcı, Cinsi, Ürün Sahibi, Marka, Gümrük, Casus No, Ulaşım,
//   Gideceği Ülke, Ürün) SEBO araç yüklemesinde yok → ekranda da yok; kayıtlı değerleri korunur (record_edit.php).
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

/**
 * v701: SEBO araç yüklemesi başlığında Genel Bilgiler + Nakliye Bilgileri: yalnız SEBO araç yüklemesinin alanları, salt okunur.
 * $ysg = ysg_veri() sonucu (okunamazsa null → yalnız kayıttaki SEBO alanları). Kilitli başlıkta kayıttaki (kilit anındaki) değerler gösterilir.
 * Ürün SEBO başlığında yok (palet satırlarından gelir), bu yüzden burada da yok.
 */
function ypsf_baslik_kartlari(array $record, ?array $ysg): void
{
    $y = $ysg ?? [];
    $kilitli = !empty($record['locked_at']);
    $k = static fn(string $a): string => trim((string)($record[$a] ?? ''));
    $s = static fn(string $a): string => trim((string)($y[$a] ?? ''));
    $tam = static fn(string $a): string => (int)($y[$a] ?? 0) > 0 ? (string)(int)$y[$a] : '';
    $kur = (float)($y['dov_kuru'] ?? 0);
    $doviz = $tam('dov_ref') === '' ? '' : '#' . $tam('dov_ref') . ($kur > 0 ? ' · ' . number_format($kur, 4, ',', '.') : '');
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
            ['Döviz / Kur', $doviz, 'doviz', false],
            ['Fatura Ref', $tam('ftr_ref'), 'ftr_ref', false],
            ['Bek.Ref', $tam('bek_ref'), 'bek_ref', false],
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
    foreach ($kartlar as $baslik => $alanlar): ?>
<section class="card collapsible-card ypsf-baslik">
    <div class="card-head card-head-toggle">
        <h2><?= h($baslik) ?></h2>
        <button type="button" class="toggle-arrow" aria-label="Aç/Kapat">▾</button>
    </div>
    <div class="card-body">
        <div class="grid<?= $baslik === 'Nakliye Bilgileri' ? ' grid-nakliye' : '' ?>">
            <?php foreach ($alanlar as [$et, $deg, $alan, $genis]): ?>
            <label<?= $genis ? ' class="span-2"' : '' ?>><?= h($et) ?>
                <?php if ($genis && str_contains($deg, "\n")): ?>
                <textarea rows="<?= min(6, substr_count($deg, "\n") + 1) ?>" readonly data-sebo-alan="<?= h($alan) ?>"><?= h($deg) ?></textarea>
                <?php else: ?>
                <input type="text" value="<?= h($deg) ?>" placeholder="—" readonly data-sebo-alan="<?= h($alan) ?>">
                <?php endif; ?>
            </label>
            <?php endforeach; ?>
        </div>
    </div>
</section>
<?php endforeach;
}
