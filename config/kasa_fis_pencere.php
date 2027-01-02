<?php
// =========================================================
// config/kasa_fis_pencere.php — v783: Kasa Fişleri pencereleri (include-only, YALNIZ okur; kayıt kasa_kaydet.php'de)
//   Kasa Fişi (Tahsilat / Tediye) · Kasa Virman Fişi · Kasa Özetleri · Kasa Ekstresi
// SEBO'da eşi olan kasada yalnız Tahsilat, Tediye ve Virman seçilir; Gelir, Gider ve Açılış eşi olmayan kasada açıktır.
// Eski kayıt kendi türünde açılır. kasa_hareket_ek kurulmadıysa Özel Kodu ve Hareket Tipi kapalıdır, pencere yine açılır.
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

/** Form satırı: etiket + kutu. */
function kfp_al(string $etiket, string $kutu, string $sinif = '', string $ek = ''): string
{
    return '<label class="kf-al' . ($sinif !== '' ? ' ' . $sinif : '') . '"' . $ek . '><span class="kf-al-et">' . $etiket . '</span>' . $kutu . '</label>';
}

/** @param array<int|string,string> $liste */
function kfp_secenek(array $liste, string $secili, string $bos = ''): string
{
    $o = $bos !== '' ? '<option value="">' . h($bos) . '</option>' : '';
    foreach ($liste as $k => $ad) $o .= '<option value="' . h((string)$k) . '"' . ((string)$k === $secili ? ' selected' : '') . '>' . h($ad) . '</option>';
    return $o;
}

/** Fişin ekranda görünen alanları (SEBO bağı, ek alanlar, eski kaydın evrak no'su). @return array<string,mixed> */
function kfp_degerler(PDO $pdo, array $h): array
{
    $sahip = kf_ek_sahibi($h);
    $ek = kf_ek_oku($pdo, $sahip) ?? [];
    $bag = kfl_bag($pdo, $sahip);
    $a = $bag['ayna'] ?? null;
    $a2 = (string)($ek['aciklama2'] ?? $a['aciklama2'] ?? $h['evrak_no'] ?? '');
    $ac = (string)$h['aciklama'];
    // v783 öncesi 60 karakteri aşan Açıklama-2, açıklamanın sonuna eklenmişti: pencere SEBO'daki iki satırı ayrı gösterir
    if ($a !== null && mb_strlen($a2) > 60 && $ac === trim(trim((string)$a['aciklama']) . ' ' . $a2)) $ac = trim((string)$a['aciklama']);
    $ozel = array_key_exists('ozel_kodu', $ek) && $ek['ozel_kodu'] !== null ? (string)$ek['ozel_kodu'] : (string)($a['ozel_kodu'] ?? '');
    return ['ref' => $bag !== null ? (string)(int)$bag['sebo_ref'] : '', 'belge_no' => $bag !== null && $bag['belge_no'] !== null ? (string)(int)$bag['belge_no'] : (string)$h['belge_no'],
        'belge_ref' => $a !== null ? (string)((int)$a['belge_ref'] ?: '') : '', 'aciklama' => $ac, 'aciklama2' => $a2,
        'ozel_kodu' => $ozel, 'hareket_tipi' => (string)((int)($ek['hareket_tipi_ref'] ?? 0) ?: (int)($a['hareket_tipi_ref'] ?? 0) ?: '')];
}

/** Ortak gizli alanlar + uyarı kutuları. */
function kfp_form_bas(string $islem, int $id, string $tur): string
{
    $g = ['csrf' => csrf_token(), 'islem' => $islem, 'id' => $id > 0 ? (string)$id : '', 'kf_pencere' => '1', 'eksiye_izin' => '0', 'istek_anahtari' => bin2hex(random_bytes(12)), 'geri' => 'kasa_fisleri.php'];
    $o = '<form class="kf-form" id="kfForm" method="post" action="kasa_kaydet.php" data-tur="' . h($tur) . '" novalidate>';
    foreach ($g as $k => $v) $o .= '<input type="hidden" name="' . $k . '" value="' . h($v) . '">';
    return $o . '<div class="kf-detay-ic"><div class="flash flash-error kf-form-hata" role="alert" hidden></div>'
        . '<div class="kf-uyari kf-uyari--uyari kf-eksik" role="alertdialog" hidden><p><b>Yetersiz bakiye.</b> <span data-eksik-metin></span></p><div><button type="button" class="btn btn-sm" data-eksik="duzelt">Düzelt</button> <button type="button" class="btn btn-danger btn-sm" data-eksik="kaydet">Yine de kaydet</button></div></div>';
}

/** Düğmeler + "(Kullanıcı) Tarih Saat İşlem | Şube" durum çubuğu. */
function kfp_form_son(PDO $pdo, ?array $h, bool $yaz, string $ekDugme = ''): string
{
    $durum = '(Yeni kayıt)'; $sube = '';
    if ($h !== null) {
        $c = (kfl_hucreler($pdo, [$h])[0] ?? [])['hucre'] ?? [];
        $durum = trim('(' . ($c['kullanici'] ?? '') . ') ' . ($c['zaman'] ?? '') . ' ' . ($c['islem'] ?? ''));
        $sube = (string)($c['sube'] ?? '');
    }
    return '<div class="kf-detay-alt"><div class="kf-pencere-alt-dugme">' . $ekDugme
        . ($yaz ? '<button type="submit" class="btn btn-primary" data-kf-kaydet>F9 - Kaydet</button>' : '') . '<button type="button" class="btn" data-pencere="kapat">Esc - Kapat</button></div>'
        . '<div class="kf-durum-cubuk"><span class="kf-durum-unlem">!</span><span class="kf-durum-kim">' . h($durum) . '</span><span class="kf-durum-sube">' . h($sube) . '</span></div></div></form>';
}

function kfp_gecmis(PDO $pdo, ?array $h): string
{
    $g = $h !== null ? kfl_onceki_halleri($pdo, $h) : [];
    if (!$g) return '';
    $o = '<details class="kf-gecmis"><summary>Önceki hâlleri (' . count($g) . ')</summary><ul>';
    foreach ($g as $r) $o .= '<li>' . h(kasa_tarih_tr((string)$r['tarih']) . ' · ' . ($r['yon'] === 'G' ? 'Tahsilat' : 'Tediye') . ' · ' . kasa_para(cari_kurus($r['tutar']), (string)$r['para_birimi']) . ((string)$r['aciklama'] !== '' ? ' · ' . $r['aciklama'] : '')) . '</li>';
    return $o . '</ul></details>';
}

/** Hareket Tipi + Özel Kodu. */
function kfp_ek_alanlar(PDO $pdo, array $v, bool $yaz, bool $virman): string
{
    $hazir = kf_ek_hazir($pdo);
    $tipler = kfl_hareket_tipleri($pdo);
    if (!$virman) unset($tipler[5]);
    $secili = (string)$v['hareket_tipi'] !== '' ? (string)$v['hareket_tipi'] : ($virman ? '5' : '');
    $k = $yaz && $hazir ? '' : ' disabled';
    return '<div class="kf-satir-grid kf-sg-2">'
        . kfp_al('Özel Kodu', '<input type="text" name="ozel_kodu" class="kf-girdi" maxlength="' . KF_EK_OZEL_KODU_AZAMI . '" value="' . h((string)$v['ozel_kodu']) . '" autocomplete="off"' . $k . '>')
        . kfp_al('Hareket Tipi', '<select name="sebo_tip" class="kf-girdi"' . $k . '>' . kfp_secenek($tipler, $secili, $virman ? '' : 'Varsayılan') . '</select>')
        . '</div>' . ($hazir || !$yaz ? '' : '<p class="kf-ipucu">Özel Kodu ve Hareket Tipi, Veritabanı Güncelleme sayfasındaki "Kasa Fişi Ek Alanları" kartı çalıştırılınca açılır.</p>');
}

/** Kasa Fişi. $h düzeltilen ya da ($kopya ise) çoğaltılan kayıt. @return array{0:string,1:string} [başlık, html] */
function kfp_fis(PDO $pdo, array $kasalar, ?array $h, bool $kopya, int $kasaId): array
{
    $v = $h !== null ? kfp_degerler($pdo, $h) : ['ref' => '', 'belge_no' => '', 'belge_ref' => '', 'aciklama' => '', 'aciklama2' => '', 'ozel_kodu' => '', 'hareket_tipi' => ''];
    $duzelt = $h !== null && !$kopya;
    $engel = $duzelt ? kasa_duzelt_engeli($pdo, $h) : null;
    $yaz = $duzelt ? $engel === null : kasa_can('create');
    if ($h !== null) $kasaId = (int)$h['kasa_id'];
    $tur = (string)($h['tur'] ?? 'cari_tahsilat');
    $kalemId = (int)($h['kalem_id'] ?? 0);
    $cariId = (int)($h['cari_id'] ?? 0);
    if ($kalemId > 0 && in_array($tur, ['gelir', 'gider'], true)) {   // cariye bağlı kalem SEBO'da cari fişidir
        $kc = (int)(kasa_tanim_bul($pdo, $kalemId)['cari_id'] ?? 0);
        if ($kc > 0) { $cariId = $kc; $tur = $tur === 'gelir' ? 'cari_tahsilat' : 'cari_odeme'; }
    }
    if (!in_array($tur, ['cari_tahsilat', 'cari_odeme', 'gelir', 'gider', 'acilis'], true)) $tur = $h['yon'] === 'G' ? 'cari_tahsilat' : 'cari_odeme';
    if ($kopya && kfl_kasa_esli($pdo, $kasaId) && !str_starts_with($tur, 'cari_')) $tur = $h['yon'] === 'G' ? 'cari_tahsilat' : 'cari_odeme';
    $cari = $cariId > 0 ? kasa_cari_ad($pdo, $cariId) : null;
    $k = $yaz ? '' : ' disabled';

    $kasa = null; $kasaOpt = '';
    foreach ($kasalar as $x) {
        $esli = kfl_kasa_esli($pdo, (int)$x['id']);
        if ((int)$x['id'] === $kasaId) $kasa = $x + ['esli' => $esli];
        if ((int)$x['aktif'] === 1) $kasaOpt .= '<option value="' . (int)$x['id'] . '" data-esli="' . ($esli ? '1' : '0') . '" data-pb="' . h((string)$x['para_birimi']) . '">' . h((string)$x['ad']) . '</option>';
    }
    $kasaKutu = $kasa !== null
        ? '<input type="hidden" name="kasa_id" value="' . $kasaId . '" data-esli="' . ($kasa['esli'] ? '1' : '0') . '" data-pb="' . h((string)$kasa['para_birimi']) . '"><input type="text" class="kf-girdi kf-salt-girdi" value="' . h((string)$kasa['ad']) . '" readonly tabindex="-1">'
        : '<select name="kasa_id" class="kf-girdi"><option value="">Kasa seçin</option>' . $kasaOpt . '</select>';
    $turler = '';
    $esli = $kasa !== null && $kasa['esli'];
    foreach (['cari_tahsilat' => 'Tahsilat (Giriş)', 'cari_odeme' => 'Tediye (Çıkış)', 'gelir' => 'Gelir', 'gider' => 'Gider', 'acilis' => 'Açılış'] as $t => $ad) {
        $yerel = !str_starts_with($t, 'cari_');
        if ($yerel && $t !== $tur && $esli) continue;
        $turler .= '<option value="' . $t . '"' . ($t === $tur ? ' selected' : '') . ($yerel && $t !== $tur ? ' data-essiz' : '') . '>' . $ad . '</option>';
    }
    $kalem = static function (string $tr) use ($pdo, $kalemId, $tur, $k): string {
        $l = [];
        foreach (kasa_tanim_listesi($pdo, $tr) as $t) if ((int)$t['aktif'] === 1 || (int)$t['id'] === $kalemId) $l[(int)$t['id']] = (string)$t['ad'];
        return kfp_al($tr === 'gelir' ? 'Gelir Kalemi' : 'Gider Kalemi', '<select name="kalem_id" class="kf-girdi"' . $k . '>' . kfp_secenek($l, $tur === $tr ? (string)$kalemId : '', 'Seçiniz') . '</select>', '', ' data-turler="' . $tr . '"');
    };
    $hk = function_exists('hizli_kart_dugme_html') ? hizli_kart_dugme_html('cari', ['sinif' => 'kf-mini'], $pdo) : '';
    $tarih = $h !== null && !$kopya ? substr((string)$h['tarih'], 0, 10) : date('Y-m-d');
    $tutar = $h !== null ? number_format(cari_kurus($h['tutar']) / 100, 2, ',', '.') : '';
    $kur = $h !== null && !$kopya && (string)($h['kur'] ?? '') !== '' ? rtrim(rtrim((string)$h['kur'], '0'), '.') : '';
    $belge = 'KF' . ($duzelt && ($v['belge_ref'] !== '' || $v['ref'] !== '') ? ' | ' . ($v['belge_ref'] !== '' ? $v['belge_ref'] : $v['ref']) : '');

    $kopyaBelgeRef = $kopya ? (int)($v['belge_ref'] !== '' ? $v['belge_ref'] : $v['ref']) : 0;
    $o = '<div class="kf-detay" id="kfDetay" data-tur="fis" data-id="' . ($duzelt ? (int)$h['id'] : 0) . '">' . kfp_form_bas($duzelt ? 'hareket_duzelt' : 'hareket_ekle', $duzelt ? (int)$h['id'] : 0, 'fis')
        . ($kopyaBelgeRef > 0 ? '<input type="hidden" name="kopya_belge_ref" value="' . $kopyaBelgeRef . '">' : '')
        . ($duzelt ? kfp_durum($pdo, $h, $engel) : '')
        . '<div class="kf-ust-serit">' . kfp_al('Kasa', $kasaKutu) . kfp_al('Belge', '<input type="text" class="kf-girdi kf-salt-girdi" value="' . h($belge) . '" readonly tabindex="-1">', 'kf-al--dar') . '</div>'
        . '<div class="kf-ust-panel">'
        . '<div class="kf-satir-grid kf-sg-2">' . kfp_al('İşlem Tipi', '<select name="tur" class="kf-girdi kf-islem-tipi"' . $k . '>' . $turler . '</select>')
        . kfp_al('Tarih', '<input type="date" name="tarih" class="kf-girdi" value="' . h($tarih) . '" required' . $k . '>') . '</div>'
        . '<div class="kf-cari" data-turler="cari_tahsilat cari_odeme"><input type="hidden" name="cari_id" value="' . ($cariId > 0 ? $cariId : '') . '">'
        . kfp_al('Cari Kodu', '<input type="text" class="kf-girdi kf-salt-girdi" data-cari-kod value="' . h((string)($cari['kod'] ?? '')) . '" readonly tabindex="-1">', 'kf-al--kod')
        . kfp_al('<a class="kf-etiket-link" data-cari-git href="cari_kartlari.php' . ($cariId > 0 ? '?id=' . $cariId : '') . '" target="_blank" rel="noopener" title="Cari kartını aç">Cari Ünvanı</a>',
            '<input type="text" name="cari_ara" list="kfCariListe" class="kf-girdi kf-unvan-girdi" value="' . h((string)($cari['unvan'] ?? '')) . '" placeholder="Kod ya da ünvan yazın" autocomplete="off" spellcheck="false"' . $k . '>')
        . ($yaz ? $hk : '') . '</div>'
        . $kalem('gelir') . $kalem('gider') . '</div>'
        . '<div class="kf-ust-panel"><div class="kf-satir-grid kf-sg-2">'
        . kfp_al('Belge No', '<input type="text" class="kf-girdi kf-salt-girdi" value="' . h($duzelt ? (string)$v['belge_no'] : 'Kayıtta verilir') . '" readonly tabindex="-1">')
        . kfp_al('Ref', '<input type="text" class="kf-girdi kf-salt-girdi" value="' . h($duzelt ? (string)$v['ref'] : '') . '" readonly tabindex="-1">') . '</div>'
        . kfp_ek_alanlar($pdo, $v, $yaz, false)
        . kfp_al('Açıklama-1', '<input type="text" name="aciklama" class="kf-girdi" maxlength="' . max(100, mb_strlen((string)$v['aciklama'])) . '" value="' . h((string)$v['aciklama']) . '" autocomplete="off"' . $k . '>')
        . kfp_al('Açıklama-2', '<input type="text" name="aciklama2" class="kf-girdi" maxlength="' . (kf_ek_hazir($pdo) ? KF_EK_ACIKLAMA_AZAMI : 60) . '" value="' . h((string)$v['aciklama2']) . '" autocomplete="off"' . $k . '>') . '</div>'
        . '<div class="kf-tutar-sar"><label class="kf-tutar"><span>Tutar <small data-pb>' . h((string)($kasa['para_birimi'] ?? '')) . '</small></span><input type="text" name="tutar" inputmode="decimal" value="' . h($tutar) . '" placeholder="0,00" autocomplete="off" required' . $k . '></label>'
        . '<label class="kf-tutar kf-tutar--kur" data-kur hidden><span>Kur</span><input type="text" name="kur" inputmode="decimal" value="' . h($kur) . '" autocomplete="off"' . $k . '></label></div>'
        . '<p class="kf-ipucu" data-tutar-ipucu aria-live="polite"></p>'
        . '<p class="kf-uyari kf-uyari--bilgi" data-tevsik hidden>30.000 TL ve üzeri nakit tahsilat ve ödemeler banka aracılığıyla yapılmalıdır (VUK GT 575). Kayıt yine de yapılır.</p>'
        . ($duzelt ? kfp_gecmis($pdo, $h) : '') . '</div>'
        . kfp_form_son($pdo, $duzelt ? $h : null, $yaz, $duzelt ? kfp_sil_dugme($pdo, $h) : '') . '</div>';
    return [$duzelt ? 'Kasa Fişi: ' . $v['belge_no'] : ($kopya ? 'Kasa Fişi (Çoğalt)' : 'Kasa Fişi (Yeni)'), $o];
}

/** Kasa Virman Fişi. @return array{0:string,1:string} */
function kfp_virman(PDO $pdo, array $kasalar, ?array $h, bool $kopya, int $kasaId): array
{
    $es = $h !== null && !empty($h['bagli_id']) ? kasa_hareket_oku($pdo, (int)$h['bagli_id']) : null;
    $cikan = $h !== null && $h['yon'] !== 'C' && $es !== null ? $es : $h;   // hangi bacağından açılırsa açılsın kaynak → hedef
    $giren = $h !== null && $h['yon'] === 'C' ? $es : $h;
    $v = $cikan !== null ? kfp_degerler($pdo, $cikan) : ['ref' => '', 'belge_no' => '', 'belge_ref' => '', 'aciklama' => '', 'aciklama2' => '', 'ozel_kodu' => '', 'hareket_tipi' => ''];
    $duzelt = $h !== null && !$kopya;
    $engel = $duzelt ? kasa_duzelt_engeli($pdo, $h) : null;
    $yaz = $duzelt ? $engel === null : kasa_can('create');
    $kaynak = $cikan !== null ? (int)$cikan['kasa_id'] : $kasaId;
    $hedef = (int)($giren['kasa_id'] ?? 0);
    $k = $yaz ? '' : ' disabled';
    $ks = null; $opt = '';
    foreach ($kasalar as $x) if ((int)$x['id'] === $kaynak) $ks = $x;
    foreach ($kasalar as $x) if ((int)$x['aktif'] === 1 || (int)$x['id'] === $hedef) $opt .= '<option value="' . (int)$x['id'] . '" data-pb="' . h((string)$x['para_birimi']) . '"%' . (int)$x['id'] . '%>' . h((string)$x['ad']) . '</option>';
    $sec = static fn(int $id, bool $haric): string => (string)preg_replace_callback('/<option[^>]*?%(\d+)%>.*?<\/option>/u', static fn(array $m): string => $haric && $ks !== null && (int)$m[1] === (int)$ks['id'] ? '' : str_replace('%' . $m[1] . '%', (int)$m[1] === $id ? ' selected' : '', $m[0]), $opt);
    $kasaKutu = $ks !== null
        ? '<input type="hidden" name="kaynak_kasa_id" value="' . $kaynak . '" data-pb="' . h((string)$ks['para_birimi']) . '"><input type="text" class="kf-girdi kf-salt-girdi" value="' . h((string)$ks['ad']) . '" readonly tabindex="-1">'
        : '<select name="kaynak_kasa_id" class="kf-girdi"><option value="">Kasa seçin</option>' . $sec(0, false) . '</select>';
    $tarih = $cikan !== null && !$kopya ? substr((string)$cikan['tarih'], 0, 10) : date('Y-m-d');
    $tutar = $cikan !== null ? number_format(cari_kurus($cikan['tutar']) / 100, 2, ',', '.') : '';
    $o = '<div class="kf-detay" id="kfDetay" data-tur="virman" data-id="' . ($duzelt ? (int)$h['id'] : 0) . '">' . kfp_form_bas($duzelt ? 'hareket_duzelt' : 'virman_ekle', $duzelt ? (int)$h['id'] : 0, 'virman') . '<input type="hidden" name="tur" value="virman">'
        . ($duzelt ? kfp_durum($pdo, $h, $engel) : '')
        . '<div class="kf-ust-serit">' . kfp_al('Kasa', $kasaKutu) . kfp_al('Belge', '<input type="text" class="kf-girdi kf-salt-girdi" value="KV' . ($duzelt && $v['ref'] !== '' ? ' | ' . h((string)$v['ref']) : '') . '" readonly tabindex="-1">', 'kf-al--dar') . '</div>'
        . '<div class="kf-ust-panel">' . kfp_al('Virman Kasa', '<select name="hedef_kasa_id" class="kf-girdi kf-unvan-girdi"' . $k . '><option value="">Kasa seçin</option>' . $sec($hedef, true) . '</select>')
        . '<div class="kf-satir-grid kf-sg-2">' . kfp_al('Tarih', '<input type="date" name="tarih" class="kf-girdi" value="' . h($tarih) . '" required' . $k . '>')
        . kfp_al('Belge No', '<input type="text" class="kf-girdi kf-salt-girdi" value="' . h($duzelt ? (string)$v['belge_no'] : 'Kayıtta verilir') . '" readonly tabindex="-1">') . '</div>'
        . kfp_ek_alanlar($pdo, $v, $yaz, true)
        . kfp_al('Açıklama', '<input type="text" name="aciklama" class="kf-girdi" maxlength="' . max(100, mb_strlen((string)$v['aciklama'])) . '" value="' . h((string)$v['aciklama']) . '" autocomplete="off"' . $k . '>') . '</div>'
        . '<div class="kf-tutar-sar"><label class="kf-tutar"><span>Virman Tutar <small data-pb>' . h((string)($ks['para_birimi'] ?? '')) . '</small></span><input type="text" name="tutar" inputmode="decimal" value="' . h($tutar) . '" placeholder="0,00" autocomplete="off" required' . $k . '></label></div>'
        . '<p class="kf-ipucu" data-tutar-ipucu aria-live="polite"></p>'
        . ($duzelt ? kfp_gecmis($pdo, $h) : '') . '</div>'
        . kfp_form_son($pdo, $duzelt ? $cikan : null, $yaz, $duzelt ? kfp_sil_dugme($pdo, $h) : '') . '</div>';
    return [$duzelt ? 'Kasa Virman Fişi: ' . $v['belge_no'] : ($kopya ? 'Kasa Virman Fişi (Çoğalt)' : 'Kasa Virman Fişi (Yeni)'), $o];
}

/** İptal şeridi, düzeltme engeli, SEBO'ya yazılamadıysa nedeni. */
function kfp_durum(PDO $pdo, array $h, ?string $engel): string
{
    $o = '';
    if ($h['durum'] === 'iptal') $o .= '<p class="kf-uyari kf-uyari--iptal"><b>İptal edildi:</b> ' . h((string)$h['iptal_neden'] . ' · ' . kasa_tarih_tr((string)$h['iptal_at'])) . '</p>';
    elseif ($engel !== null) $o .= '<p class="kf-uyari kf-uyari--bilgi">' . h($engel) . '</p>';
    return $o;   // SEBO durumu form içermesin diye pencerenin üstünde ayrı basılır (kfp_sebo_durum)
}

function kfp_sebo_durum(PDO $pdo, array $h): string
{
    $d = function_exists('sebo_sg_durum_html') ? sebo_sg_durum_html($pdo, $h) : '';
    return str_contains($d, 'sebo-kart-durum"') || str_contains($d, 'sebo-kart-durum ') ? '<div class="kf-sebo-durum">' . $d . '</div>' : '';   // eşitse bir şey yazılmaz
}

function kfp_sil_dugme(PDO $pdo, array $h): string
{
    if (!kasa_can('delete') || !empty($h['kaynak_modul'])) return '';
    return '<button type="button" class="btn btn-danger kf-sol-sil" data-kf="sil">F3 - Sil</button>';
}

/** Kasa Özetleri. @return array{0:string,1:string} */
function kfp_ozet(PDO $pdo, array $kasalar): array
{
    $para = static fn(int $k): string => number_format($k / 100, 2, ',', '.');
    $tr = static fn(string $ad, int $g, int $c, string $sinif): string => '<tr class="' . $sinif . '"><td>' . h($ad) . '</td><td class="kf-num">' . $para($g) . '</td><td class="kf-num">' . $para($c) . '</td><td class="kf-num' . ($g < $c ? ' kf-eksi' : '') . '">' . $para($g - $c) . '</td></tr>';
    $o = '';
    foreach (kfl_ozet($pdo, $kasalar) as $pb => $siniflar) {
        $tg = $tc = 0; $b = '';
        foreach ($siniflar as $ad => $s) {
            $tg += $s['giren']; $tc += $s['cikan'];
            $b .= $tr($ad, $s['giren'], $s['cikan'], 'kf-oz-sinif');
            foreach ($s['kasalar'] as $k) $b .= $tr($k['ad'], $k['giren'], $k['cikan'], 'kf-oz-kasa');
        }
        $o .= '<div class="table-wrap kf-oz-wrap"><table class="data-table kf-ic-tablo"><thead><tr><th>Kasa Sınıfı' . ($pb !== 'TRY' ? ' (' . h($pb) . ')' : '') . '</th><th class="kf-num">Giren</th><th class="kf-num">Çıkan</th><th class="kf-num">Kalan</th></tr></thead><tbody>' . $b . $tr('GENEL TOPLAM', $tg, $tc, 'kf-oz-toplam') . '</tbody></table></div>';
    }
    return ['Kasa Özetleri', '<div class="kf-detay" id="kfDetay" data-tur="ozet"><div class="kf-detay-ic">' . ($o !== '' ? $o : '<p class="kf-ipucu">Kasa yok.</p>') . '</div><div class="kf-detay-alt"><div class="kf-pencere-alt-dugme">'
        . (can('reports.export') ? '<a class="btn kf-sol-sil" href="kasa_fisleri.php?cikti=ozet">📊 Excel</a>' : '') . '<button type="button" class="btn" data-pencere="kapat">Esc - Kapat</button></div></div></div>'];
}

/** Kasa Ekstresi (kasa_defter; A4 ve Excel kasa_cikti.php'den). @return array{0:string,1:string} */
function kfp_ekstre(PDO $pdo, array $kasalar, int $kasaId, string $bas, string $bit): array
{
    if ($kasaId <= 0) $kasaId = (int)($kasalar[0]['id'] ?? 0);
    $d = kasa_defter($pdo, $kasaId, $bas, $bit);
    if ($d === null) return ['Kasa Ekstresi', '<p class="flash flash-error">Kasa bulunamadı.</p>'];
    $para = static fn(int $k): string => number_format($k / 100, 2, ',', '.');
    $ba = static fn(int $k): string => $k > 0 ? 'B' : ($k < 0 ? 'A' : '');
    $onceki = $bas !== '' ? kasa_defter($pdo, $kasaId, '', date('Y-m-d', strtotime($bas . ' -1 day'))) : null;
    $dg = (int)($onceki['donem_giris'] ?? 0); $dc = (int)($onceki['donem_cikis'] ?? 0);
    $opt = [];
    foreach ($kasalar as $k) $opt[(int)$k['id']] = (string)$k['ad'];
    $sube = ''; $tb = ''; $ilk = '';
    foreach (kfl_hucreler($pdo, $d['satirlar']) as $i => $s) {
        $c = $s['hucre']; $yur = (int)$d['satirlar'][$i]['yurume'];
        $ac = trim($c['aciklama'] . ($s['aciklama2'] !== '' && $s['aciklama2'] !== $c['aciklama'] ? ' · ' . $s['aciklama2'] : ''));
        if ($i === 0) $ilk = $ac;
        $sube = $c['sube'] !== '' ? $c['sube'] : $sube;
        $tb .= '<tr data-aciklama="' . h($ac) . '" data-sube="' . h($c['sube']) . '"><td>' . h($c['tarih']) . '</td><td class="kf-num">' . h($c['belge_no']) . '</td><td>' . h($c['ilgi']) . '</td><td>' . h($c['unvan']) . '</td><td>' . h($c['aciklama']) . '</td><td class="kf-num kf-giris">' . h($c['giren']) . '</td><td class="kf-num kf-cikis">' . h($c['cikan'])
            . '</td><td class="kf-num' . ($yur < 0 ? ' kf-eksi' : '') . '">' . $para(abs($yur)) . '</td><td>' . $ba($yur) . '</td></tr>';
    }
    $q = 'kasa_cikti.php?' . http_build_query(array_filter(['kasa' => $kasaId, 'bas' => $bas, 'bit' => $bit]));
    $toplam = static fn(string $ad, int $g, int $c, int $b): string => '<div class="kf-ek-toplam"><b>' . $ad . '</b><span>Giren <b>' . $para($g) . '</b></span><span>Çıkan <b>' . $para($c) . '</b></span><span>Bakiye <b>' . $para(abs($b)) . ' ' . $ba($b) . '</b></span></div>';
    $o = '<div class="kf-detay" id="kfDetay" data-tur="ekstre"><form class="kf-ek-suzgec" id="kfEkstreForm">'
        . kfp_al('Kasa', '<select name="kasa" class="kf-girdi">' . kfp_secenek($opt, (string)$kasaId) . '</select>')
        . kfp_al('Başlangıç Tarihi', '<input type="date" name="bas" class="kf-girdi" value="' . h($bas) . '">') . kfp_al('Bitiş Tarihi', '<input type="date" name="bit" class="kf-girdi" value="' . h($bit) . '">')
        . '<button type="submit" class="btn btn-primary btn-sm">Getir</button><a class="btn btn-sm" href="' . h($q) . '" target="_blank" rel="noopener">🖨 Yazdır</a>' . (can('reports.export') ? '<a class="btn btn-sm" href="' . h($q . '&bicim=xlsx') . '">📊 Excel</a>' : '') . '</form>'
        . '<div class="kf-devir"><b>Devir</b><span>Giren <b>' . $para($dg) . '</b></span><span>Çıkan <b>' . $para($dc) . '</b></span><span>Bakiye <b>' . $para(abs((int)$d['devir'])) . ' ' . $ba((int)$d['devir']) . '</b></span></div>'
        . '<div class="table-wrap kf-ek-wrap"><table class="data-table kf-ic-tablo" id="kfEkstreTablo"><thead><tr><th>Tarih</th><th class="kf-num">Belge</th><th>İlgi</th><th>Adı</th><th>Açıklama</th><th class="kf-num">Giren</th><th class="kf-num">Çıkan</th><th class="kf-num">Bakiye</th><th>B</th></tr></thead><tbody>'
        . ($tb !== '' ? $tb : '<tr class="kf-bos-satir"><td colspan="9">Bu tarihlerde hareket yok.</td></tr>') . '</tbody></table></div>'
        . '<div class="kf-alt-bar"><span class="kf-alt-aciklama">Açıklama: <b data-ek-aciklama>' . h($ilk) . '</b></span><span data-ek-sube>' . h($sube) . '</span></div>'
        . '<div class="kf-detay-alt"><div class="kf-ek-toplamlar"><span>T.Kayıt: <b>' . count($d['satirlar']) . '</b></span>' . $toplam('Toplam', (int)$d['donem_giris'], (int)$d['donem_cikis'], (int)$d['donem_giris'] - (int)$d['donem_cikis'])
        . $toplam('Genel Toplam', $dg + (int)$d['donem_giris'], $dc + (int)$d['donem_cikis'], (int)$d['kapanis']) . '</div><div class="kf-pencere-alt-dugme"><button type="button" class="btn" data-pencere="kapat">Esc - Kapat</button></div></div></div>';
    return ['Kasa Ekstresi: ' . $d['kasa']['ad'] . ($sube !== '' ? ' / ' . $sube : ''), $o];
}

/** ?parca=pencere ya da sayfa açılışı: hangi pencere? @param array<string,mixed> $g @return array{0:string,1:string}|null null = kayıt yok */
function kfp_html(PDO $pdo, array $kasalar, array $g): ?array
{
    $kasa = (int)($g['kasa'] ?? 0);
    if (!in_array($kasa, array_map(static fn(array $k): int => (int)$k['id'], $kasalar), true)) $kasa = 0;
    $tur = (string)($g['tur'] ?? 'fis');
    if ($tur === 'ozet') return kfp_ozet($pdo, $kasalar);
    if ($tur === 'ekstre') return kfp_ekstre($pdo, $kasalar, $kasa, kasa_tarih_coz($g['bas'] ?? '') ?? '', kasa_tarih_coz($g['bit'] ?? '') ?? '');
    $kopya = (int)($g['kopya'] ?? 0); $id = $kopya ?: (int)($g['id'] ?? 0);
    $h = null;
    if ($id > 0) {
        $h = kasa_hareket_gorunur_oku($pdo, $id);
        if ($h === null || kfl_silinmis($pdo, $h)) return null;
    } elseif (!kasa_can('create')) return null;
    $virman = $h !== null ? $h['tur'] === 'virman' : $tur === 'virman';
    [$b, $html] = $virman ? kfp_virman($pdo, $kasalar, $h, $kopya > 0, $kasa) : kfp_fis($pdo, $kasalar, $h, $kopya > 0, $kasa);
    return [$b, ($h !== null && $kopya === 0 ? kfp_sebo_durum($pdo, $h) : '') . $html];
}
