<?php
// =========================================================
// config/sebo_yukleme_gonderim_ui.php — SEBO Gönderim › Araç yüklemeleri sekmeleri (include-only; yalnız ÇİZER, yazmaz).
//   sebo_yukleme_liste_ciz()  ?sekme=yukleme&durum=          yerel araç yükleme taslakları + SEBO durumu
//   sebo_yukleme_form_ciz()   ?sekme=yukleme_form[&id=N]     başlık + SEBO palet fişi seçimi (aynadan) + hazırlık + işlemler
// Yazmalar sebo_gonderim_kaydet.php'de (yk_* işlemleri). Satır değerleri elle girilmez: gönderimde SEBO palet aynasından türetilir.
// $c (sayfanın ortak yardımcıları): url, csrf, rozet, islemForm, tarih, kg, ayar, uid.
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

require_once __DIR__ . '/sebo_yukleme_gonderim_core.php';

/** @param array<string,mixed> $c */
function sebo_yukleme_liste_ciz(PDO $pdo, array $c): void
{
    $durum = (string)($_GET['durum'] ?? '');
    $liste = sebo_yukleme_gonderim_liste($pdo, $durum);
    $cari = sebo_yerel_secenekler($pdo, 'cari');
    echo '<form method="get" class="card sebo-suzgec"><input type="hidden" name="sekme" value="yukleme"><label>Durum <select name="durum" onchange="this.form.submit()"><option value="">Tümü</option>';
    foreach (array_keys(SeboKayitDurumu::GECISLER) as $d) echo '<option value="' . h($d) . '"' . ($d === $durum ? ' selected' : '') . '>' . h(sebo_gonderim_durum_etiket($d)) . '</option>';
    echo '</select></label><span class="muted">' . count($liste) . ' yükleme</span>'
        . (sebo_gonderim_islem_can('create') && !(function_exists('sebo_yn_acik') && sebo_yn_acik($pdo)) ? '<a class="btn btn-primary" href="' . h(($c['url'])(['sekme' => 'yukleme_form'])) . '">+ Yeni araç yüklemesi</a>' : '') . '</form>';
    echo '<div class="card">';
    if (!$liste) {
        echo '<p class="muted">Henüz araç yükleme taslağı yok.</p>';
    } else {
        echo '<div class="table-wrap"><table class="data-table sebo-tablo tablo-kart sebo-yukleme-gonderim-liste"><thead><tr><th class="sayi">#</th><th>Tarih</th><th>Parti No</th><th>Müşteri</th><th>Plaka</th>'
            . '<th class="sayi">Palet</th><th class="sayi">Safi</th><th>Durum</th><th class="sayi">SEBO Belge No</th><th>Son mesaj</th><th></th></tr></thead><tbody>';
        foreach ($liste as $r) {
            $gid = (int)$r['id'];
            $yuk = json_decode((string)($r['gonderim_yuku'] ?? ''), true);
            $safi = is_array($yuk) ? ($yuk['toplam']['safi'] ?? null) : null;   // gönderilmiş yükten; taslakta aynadan hesaplanmaz
            $ac = ($c['url'])(['sekme' => 'yukleme_form', 'id' => $gid]);
            echo '<tr><td class="sayi"><a href="' . h($ac) . '">' . $gid . '</a></td>'
                . '<td>' . h(date('d.m.Y', (int)strtotime((string)$r['tarih']))) . '</td><td>' . h((string)$r['parti_no']) . '</td>'
                . '<td>' . h($r['cari_id'] !== null ? (string)($cari[(int)$r['cari_id']]['ad'] ?? '#' . (int)$r['cari_id']) : '—') . '</td>'
                . '<td>' . h((string)$r['plaka']) . ((string)$r['dorse'] !== '' ? ' / ' . h((string)$r['dorse']) : '') . '</td>'
                . '<td class="sayi">' . (int)$r['palet_say'] . '</td><td class="sayi"><b>' . h($safi !== null ? ($c['kg'])($safi) : '—') . '</b></td>'
                . '<td>' . ($c['rozet'])((string)$r['durum']) . '</td>'
                . '<td class="sayi">' . ($r['sebo_belge_no'] !== null ? (int)$r['sebo_belge_no'] : '—') . '</td>'
                . '<td class="muted">' . h(mb_substr((string)($r['son_mesaj'] ?? ''), 0, 90)) . '</td>'
                . '<td><a class="btn btn-sm" href="' . h($ac) . '">Aç</a></td></tr>';
        }
        echo '</tbody></table></div>';
    }
    echo '<p class="muted">En yeni ' . SEBO_GONDERIM_LISTE_AZAMI . ' taslak. Araç yüklemesi SEBO\'da ZATEN OLAN palet fişlerinden kurulur; '
        . 'eşitlenen yükleme SEBO Araç Yükleme Fişleri aynasında da görünür (ajanın bir sonraki okumasında).</p></div>';
}

/** @param array<string,mixed> $c */
function sebo_yukleme_form_ciz(PDO $pdo, array $c): void
{
    $url = $c['url'];
    $rozet = $c['rozet'];
    $islemForm = $c['islemForm'];
    $ayar = $c['ayar'];
    $kg = $c['kg'];
    $id = (int)($_GET['id'] ?? 0);
    $t = $id > 0 ? sebo_yukleme_gonderim_getir($pdo, $id) : null;
    if ($id > 0 && $t === null) {
        echo '<div class="card"><p>Araç yükleme taslağı bulunamadı.</p></div>';
        return;
    }
    $f = $t['kayit'] ?? ['id' => 0, 'tarih' => date('Y-m-d'), 'parti_no' => '', 'cari_id' => null, 'nakliyatci_id' => null, 'plaka' => '', 'dorse' => '', 'sofor' => '',
        'aciklama' => '', 'aciklama2' => '', 'depo_id' => null, 'sube_id' => null, 'durum' => SeboKayitDurumu::YEREL_TASLAK, 'sebo_ref' => null, 'sebo_belge_no' => null,
        'son_is_id' => null, 'gonderim_zamani' => null, 'son_mesaj' => null];
    $secili = $t['paletler'] ?? [];
    app_session_start();
    $geri = $_SESSION['sebo_yukleme_girdi'] ?? null;
    unset($_SESSION['sebo_yukleme_girdi']);
    if (is_array($geri) && (int)($geri['id'] ?? -1) === $id && is_array($geri['g'] ?? null)) {
        // Önceki kayıt denemesi doğrulamadan geçemedi: kullanıcının yazdıkları geri gelir (kaydedilmedi).
        foreach (['tarih', 'parti_no', 'cari_id', 'nakliyatci_id', 'plaka', 'dorse', 'sofor', 'aciklama', 'aciklama2', 'depo_id', 'sube_id'] as $k) {
            if (isset($geri['g'][$k]) && is_string($geri['g'][$k])) $f[$k] = $geri['g'][$k] === '' && str_ends_with($k, '_id') ? null : $geri['g'][$k];
        }
        $secili = array_values(array_filter(array_map('intval', (array)($geri['g']['palet'] ?? [])), static fn(int $r): bool => $r > 0));
    }
    $duzenlenir = $t === null ? sebo_gonderim_islem_can('create') : (sebo_gonderim_islem_can('edit') && sebo_gonderim_duzenlenebilir($f));
    $k = !$duzenlenir;
    $sec = [];
    foreach (['cari', 'depo', 'sube'] as $tur) $sec[$tur] = sebo_gonderim_secenekler($pdo, $tur);
    if ($t === null && $f['sube_id'] === null) {
        $aktif = function_exists('active_depot') ? (string)active_depot() : '';
        foreach ($sec['sube'] as $s) if ($aktif !== '' && sebo_fold($s['ad']) === sebo_fold($aktif)) $f['sube_id'] = $s['yerel_id'];
    }
    $secim = static function (string $ad, array $liste, mixed $deger, bool $kapali, string $bos = 'Seçin…'): string {
        $o = '<select name="' . h($ad) . '"' . ($kapali ? ' disabled' : '') . '><option value="">' . h($bos) . '</option>';
        $var = false;
        foreach ($liste as $s) {
            $sel = (int)$deger === $s['yerel_id'];
            $var = $var || $sel;
            $o .= '<option value="' . $s['yerel_id'] . '"' . ($sel ? ' selected' : '') . '>' . h($s['ad'] . ' — SEBO: ' . $s['sebo_ad'] . ($s['pasif'] ? ' (pasif)' : '')) . '</option>';
        }
        if ($deger !== null && $deger !== '' && !$var) $o .= '<option value="' . (int)$deger . '" selected>#' . (int)$deger . ' (SEBO eşlemesi yok)</option>';
        return $o . '</select>';
    };
    $bosTur = array_keys(array_filter($sec, static fn(array $l): bool => !$l));
    if ($bosTur && $duzenlenir) {
        $ad = array_map(static fn(string $tur): string => sebo_kart_turleri()[$tur][0], $bosTur);
        echo '<div class="card sebo-uyari">Şu türlerde birincil SEBO eşlemesi olan kart yok: <b>' . h(implode(', ', $ad)) . '</b>. Önce SEBO Eşleme ekranından eşleyin; yalnız eşlenmiş kartlar seçilebilir.</div>';
    }
    $inp = static fn(string $ad, string $deger, int $uz, string $ek = ''): string => '<input type="text" name="' . h($ad) . '" value="' . h($deger) . '" maxlength="' . $uz . '"' . $ek . ($k ? ' disabled' : '') . '>';
    $S = SEBO_YUKLEME_SINIR;
    echo ($k ? '<div class="card sebo-gonderim-form">'
            : '<form method="post" action="sebo_gonderim_kaydet.php" class="card sebo-gonderim-form" id="seboYuklemeForm">' . $c['csrf']
              . '<input type="hidden" name="islem" value="yk_kaydet"><input type="hidden" name="id" value="' . $id . '">')
        . '<h2>' . ($t === null ? 'Yeni araç yüklemesi (taslak)' : 'Araç yükleme taslağı #' . $id . ' ' . $rozet((string)$f['durum'])) . '</h2>'
        . '<div class="sebo-form-izgara">'
        . '<label>Tarih <input type="date" name="tarih" value="' . h((string)$f['tarih']) . '" required' . ($k ? ' disabled' : '') . '></label>'
        . '<label>Parti no ' . $inp('parti_no', (string)$f['parti_no'], $S['parti_no'], ' required') . '</label>'
        . '<label>Müşteri ' . $secim('cari_id', $sec['cari'], $f['cari_id'], $k) . '</label>'
        . '<label>Nakliyatçı ' . $secim('nakliyatci_id', $sec['cari'], $f['nakliyatci_id'], $k, 'Yok') . '</label>'
        . '<label>Plaka ' . $inp('plaka', (string)$f['plaka'], $S['plaka'], ' required autocomplete="off"') . '</label>'
        . '<label>Dorse ' . $inp('dorse', (string)$f['dorse'], $S['dorse'], ' autocomplete="off"') . '</label>'
        . '<label>Şoför ' . $inp('sofor', (string)$f['sofor'], $S['sofor'], ' autocomplete="off"') . '</label>'
        . '<label>Depo ' . $secim('depo_id', $sec['depo'], $f['depo_id'], $k) . '</label>'
        . '<label>Şube ' . $secim('sube_id', $sec['sube'], $f['sube_id'], $k) . '</label>'
        . '<label class="sebo-genis">Açıklama ' . $inp('aciklama', (string)$f['aciklama'], $S['aciklama']) . '</label>'
        . '<label class="sebo-genis">Açıklama 2 ' . $inp('aciklama2', (string)$f['aciklama2'], $S['aciklama2']) . '</label>'
        . '</div>';

    // --- Palet fişleri: seçililer (sırasıyla) + boştaki adaylar ---
    $suz = ['baslangic' => (string)($_GET['bas'] ?? ''), 'parti' => (string)($_GET['parti'] ?? '')];
    $adaylar = $k ? [] : sebo_yukleme_palet_adaylari($pdo, $suz, $id);
    $ozSecili = sebo_yukleme_palet_ozetleri($pdo, $secili);
    $satirlar = [];
    foreach ($secili as $r) $satirlar[$r] = ($ozSecili[$r] ?? ['sebo_ref' => $r]) + ['secili' => true];
    foreach ($adaylar as $a) if (!isset($satirlar[(int)$a['sebo_ref']])) $satirlar[(int)$a['sebo_ref']] = $a + ['secili' => false];
    $ad = sebo_palet_kart_cozum($pdo, array_values($satirlar), [['cari', 'cari_ref'], ['stok', 'stok_ref'], ['ambalaj', 'ambalaj_ref']]);
    $kart = static function (string $tur, mixed $ref) use ($ad): string {
        if ($ref === null || $ref === '') return '—';
        $x = $ad[$tur][(string)(int)$ref] ?? null;
        return $x === null ? '#' . (int)$ref : ($x['ad'] !== '' ? $x['ad'] : $x['kod']);
    };
    echo '<h3>Palet fişleri <small class="muted">(SEBO\'daki fişler; satır değerleri buradan alınır)</small></h3>';
    if (!$k) {
        echo '<p class="sebo-dugmeler"><label>Ara <input type="search" id="seboYukAra" placeholder="belge no, parti, müşteri, ürün" autocomplete="off"></label>'
            . '<span class="muted">Son ' . SEBO_YUKLEME_ADAY_GUN . ' günün boştaki fişleri (en çok ' . SEBO_YUKLEME_ADAY_AZAMI . '). Daha eskisi için <a href="'
            . h($url(['sekme' => 'yukleme_form', 'id' => $id ?: null, 'bas' => date('Y-m-d', strtotime('-180 days'))])) . '">son 180 gün</a> (kaydedilmemiş değişiklik kaybolur).</span></p>';
    }
    if (!$satirlar) {
        echo '<p class="muted">' . ($k ? 'Palet fişi seçilmemiş.' : 'Boşta palet fişi yok (SEBO palet aynası boş ya da hepsi bir yüklemede).') . '</p>';
    } else {
        echo '<div class="table-wrap"><table class="data-table sebo-tablo tablo-kart sebo-yukleme-paletler"><thead><tr>' . ($k ? '' : '<th></th>')
            . '<th class="sayi">Belge No</th><th>Tarih</th><th>Parti No</th><th>Müşteri</th><th>Ürün</th><th>Ambalaj</th><th class="sayi">Adet</th><th class="sayi">Daralı</th><th class="sayi">Dara*</th><th>Not</th></tr></thead>'
            . '<tbody id="seboYukPaletler">';
        foreach ($satirlar as $r => $s) {
            $not = [];
            if (!isset($s['belge_no'])) $not[] = 'aynada yok';
            if ((int)($s['iptal'] ?? 0) === 1 || (int)($s['silindi'] ?? 0) === 1) $not[] = 'SEBO\'da iptal/silinmiş';
            if (!empty($s['kilitli_gonderim'])) $not[] = 'başka gönderimde (#' . (int)$s['kilitli_gonderim'] . ')';
            if (isset($s['ns']) && ((int)$s['ns'] > 1 || (int)$s['na'] > 1)) $not[] = 'birden çok ürün/ambalaj';
            $dara = isset($s['adet'], $s['amb_min'], $s['plt_dara']) && $s['adet'] !== null && $s['amb_min'] !== null && $s['plt_dara'] !== null
                ? sebo_yukleme_dara((int)round((float)$s['adet']), number_format((float)$s['amb_min'], 4, '.', ''), number_format((float)$s['plt_dara'], 4, '.', '')) : null;
            $kilit = !$s['secili'] && !empty($s['kilitli_gonderim']);
            $metin = trim(($s['belge_no'] ?? '') . ' ' . ($s['parti_no'] ?? '') . ' ' . $kart('cari', $s['cari_ref'] ?? null) . ' ' . $kart('stok', $s['stok_ref'] ?? null));
            echo '<tr' . ($s['secili'] ? ' class="sebo-secili"' : '') . ' data-ara="' . h(sebo_fold($metin)) . '" data-adet="' . h((string)(int)round((float)($s['adet'] ?? 0)))
                . '" data-darali="' . h((string)(int)round((float)($s['darali'] ?? 0))) . '" data-dara="' . h((string)(int)($dara ?? 0)) . '">'
                . ($k ? '' : '<td><input type="checkbox" name="palet[]" value="' . (int)$r . '" aria-label="Palet fişi ' . h((string)($s['belge_no'] ?? $r)) . ' seç"'
                    . ($s['secili'] ? ' checked' : '') . ($kilit ? ' disabled' : '') . '></td>')
                . '<td class="sayi">' . h((string)($s['belge_no'] ?? '—')) . '</td>'
                . '<td>' . h(isset($s['tarih']) && $s['tarih'] ? date('d.m.Y', (int)strtotime((string)$s['tarih'])) : '—') . '</td>'
                . '<td>' . h((string)($s['parti_no'] ?? '')) . '</td>'
                . '<td>' . h($kart('cari', $s['cari_ref'] ?? null)) . '</td>'
                . '<td>' . h($kart('stok', $s['stok_ref'] ?? null)) . '</td>'
                . '<td>' . h($kart('ambalaj', $s['ambalaj_ref'] ?? null)) . '</td>'
                . '<td class="sayi">' . h($kg($s['adet'] ?? null)) . '</td><td class="sayi">' . h($kg($s['darali'] ?? null)) . '</td>'
                . '<td class="sayi">' . h($dara !== null ? (string)$dara : '') . '</td>'
                . '<td class="' . ($not ? 'sebo-eksik' : 'muted') . '">' . h(implode(' · ', $not)) . '</td></tr>';
        }
        echo '</tbody></table></div>';
    }
    echo '<p class="muted" id="seboYukToplam">* Dara = yuvarla(adet × ambalaj darası + palet darası), SEBO\'nun kendi kuralı; safi = daralı − dara. Satırlar SEBO\'ya bu listedeki sırayla yazılır.</p>';
    if (!$k) echo '<p class="sebo-dugmeler"><button class="btn btn-primary" type="submit">Taslağı kaydet</button></p>';
    echo $k ? '</div>' : '</form>';

    if ($t !== null) {
        // --- Gönderime hazırlık + işlemler ---
        $gonderCan = sebo_yukleme_gonder_can();
        $acik = $ayar['yukleme_acik'] === '1' && $ayar['hedef_db'] !== '';
        $hz = sebo_yukleme_gonderim_hazirla($pdo, $t, (int)$c['uid'], $ayar);
        $is = sebo_gonderim_son_is($pdo, $f['son_is_id'] !== null ? (int)$f['son_is_id'] : null);
        echo '<div class="card"><h2>SEBO durumu</h2><dl class="sebo-dl">'
            . '<dt>Durum</dt><dd>' . $rozet((string)$f['durum']) . '</dd>'
            . '<dt>SEBO belge no / REF</dt><dd>' . ($f['sebo_belge_no'] !== null ? '<b>' . (int)$f['sebo_belge_no'] . '</b>' : '—') . ' / ' . ($f['sebo_ref'] !== null ? '<code>' . (int)$f['sebo_ref'] . '</code>' : '—') . '</dd>'
            . '<dt>Son gönderim</dt><dd>' . h(($c['tarih'])($f['gonderim_zamani'])) . ($is ? ' · iş #' . (int)$is['id'] . ' (' . h((string)$is['durum']) . ', deneme ' . (int)$is['deneme'] . ')' : '') . '</dd>'
            . '<dt>Son mesaj</dt><dd>' . h((string)($f['son_mesaj'] ?? '—')) . '</dd></dl>';
        if (sebo_gonderim_duzenlenebilir($f)) {
            if ($hz['hatalar']) {
                echo '<h3>Gönderime hazır değil</h3><ul class="sebo-eksik-liste">';
                foreach ($hz['hatalar'] as $hh) echo '<li>' . h($hh) . '</li>';
                echo '</ul>';
            } else {
                $tp = $hz['yuk']['toplam'];
                echo '<p class="sebo-yerel">✓ Denetim tamam: kartlar ve kullanıcı eşlenmiş, palet fişleri boşta. SEBO\'ya gidecek: <b>' . (int)$tp['palet'] . '</b> palet · '
                    . (int)$tp['adet'] . ' adet · daralı ' . (int)$tp['darali'] . ' · dara ' . (int)$tp['dara'] . ' · safi <b>' . (int)$tp['safi'] . '</b> kg.</p>';
            }
        }
        echo '<p class="sebo-dugmeler">';
        if ($gonderCan && sebo_gonderim_duzenlenebilir($f)) {
            $onay = 'Bu araç yüklemesi köprü ajanı ile SEBO veritabanına (' . $ayar['hedef_db'] . ') YAZILACAK; seçilen palet fişleri SEBO\'da bu yüklemeye bağlanacak. Devam?';
            echo (!$acik || $hz['hatalar']) ? '<button class="btn" type="button" disabled title="' . h(!$acik ? 'Araç yükleme gönderimi kapalı' : 'Önce eksikleri giderin') . '">Gönder</button>'
                : $islemForm('yk_gonder', $id, 'Gönder', 'btn btn-primary', $onay);
        }
        if ($gonderCan && in_array((string)$f['durum'], [SeboKayitDurumu::GONDERIM_BEKLIYOR, SeboKayitDurumu::GONDERIM_HATASI], true) && $is && in_array((string)$is['durum'], [SeboIsDurumu::KUYRUKTA, SeboIsDurumu::TEKRAR_DENE], true)) {
            echo $islemForm('yk_geri_al', $id, 'Kuyruktan geri al', 'btn', 'Gönderim iptal edilsin ve yükleme taslağa dönsün mü?');
        }
        if ($gonderCan && (string)$f['durum'] === SeboKayitDurumu::INCELEME_GEREKLI) {
            echo $islemForm('yk_incelendi', $id, $f['sebo_ref'] !== null ? 'SEBO\'daki kaydı kontrol ettim — eşit kabul et' : 'Taslağa al', 'btn',
                $f['sebo_ref'] !== null ? 'SEBO\'daki REF ' . (int)$f['sebo_ref'] . ' yüklemesini kontrol ettiniz mi? Yükleme eşitlendi sayılacak.' : 'Yükleme taslağa dönsün mü?');
        }
        if (sebo_gonderim_islem_can('delete') && sebo_gonderim_duzenlenebilir($f)) echo $islemForm('yk_sil', $id, 'Taslağı sil', 'btn btn-danger', 'Taslak kalıcı olarak silinsin mi? (SEBO\'ya dokunulmaz)');
        echo '</p></div>';
    }
    if (!$k) echo '<script src="assets/sebo_gonderim.js?v=' . h(APP_SURUM) . '" defer></script>';
}
