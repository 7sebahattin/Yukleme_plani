<?php
declare(strict_types=1);
// =============================================================================
// config/cari_hks.php — Cari Kayıt Kartları › "HKS Bildirim" sekmesi (v629, SALT OKUNUR)
// =============================================================================
// Carinin Hal Bildirimi (HKS) gönderimlerini TÜM HKS firmalarından listeler:
// kaynak `hks_gonderilenler` (Hal Kayıt › Gönderilenler ile aynı kayıtlar).
// Eşleşme carinin VKN/TCKN'siyle (cari_hks_kimlikler):
//   • yeni kayıt: veri.kopya.ortak.ikinciTc (v305'ten beri saklanan form kopyası)
//   • eski kayıt: ulke_ad metnindeki numara ("Yurt içi → 1234567890")
// SQL LIKE yalnız ön süzgeçtir; her satır PHP'de KESİN eşleşmeyle doğrulanır
// (künye no gibi uzun sayıların içinde geçen kimlik yanlış eşleşmesin).
//
// KURALLAR
//  • HİÇBİR TABLOYA YAZMAZ, HKS'e bağlanmaz, migration YOK. Tablo yoksa `hazir=false`.
//  • Kapı TEK fonksiyon: cari_hks_can() = Roller › Cari İşlemler › "HKS Bildirim sekmesi"
//    (ui.cari.hks_bildirim; yöneticiye açık, diğer rollerde VARSAYILAN KAPALI, since = 0).
//    Sekme, kısmi yanıt (?parca=hks) ve ?sekme=hks aynı kapıdan geçer.
//  • Kilo/künye yalnız BAŞARILI sonuç satırlarından (Gönderilenler kuralı); tamamen
//    başarısız gönderim toplamlara girmez, satırda "Hatalı" görünür.
//  • Tür ayrıştırması halkayit/gonderim_rapor_lib.php hks_grapor_tur_coz() (TEK kopya;
//    app.html gonderilenUlkeParcala aynası) — burada yeniden yazılmaz.
//  • Kişisel veri: kopyada doğum/cep YOKTUR (beyaz liste); ekranda yalnız carinin zaten
//    Bilgiler sekmesinde görünen kimliği kullanılır, metne basılmaz.
// =============================================================================

require_once __DIR__ . '/../halkayit/gonderim_rapor_lib.php';   // hks_grapor_tur_coz / hks_grapor_turler (saf)

const CARI_HKS_LIMIT = 500;   // tek carinin ekranında en çok gösterilen gönderim

/** TEK kapı: sekme + kısmi yanıt + ?sekme=hks. Yönetici her zaman; diğer roller Roller'den. */
function cari_hks_can(): bool
{
    return function_exists('icerik_can') && icerik_can('cari.hks_bildirim');
}

/** Gönderilenler tablosunun adı (halkayit/config.php öneki yüklenmediyse varsayılan). */
function cari_hks_tablo(): string
{
    return (defined('HKS_TABLO_ON') ? (string)HKS_TABLO_ON : 'hks_') . 'gonderilenler';
}

/**
 * Carinin HKS'te kullanılabilecek kimlikleri (yalnız rakam, 10 ya da 11 hane).
 * Yurt dışı ortak VKN'si (2222222222) ve tek rakam tekrarı (1111111111 vb.) HARİÇ —
 * bunlar birden çok cariye ait olabilir, yanlış bildirimleri bağlardı.
 */
function cari_hks_kimlikler(array $kart): array
{
    $o = [];
    foreach (['vergi_no', 'tckn'] as $alan) {
        $v = (string)preg_replace('/\D+/', '', (string)($kart[$alan] ?? ''));
        if (strlen($v) !== 10 && strlen($v) !== 11) continue;
        if ($v === (defined('CARI_YURTDISI_VKN') ? CARI_YURTDISI_VKN : '2222222222')) continue;
        if (preg_match('/^(\d)\1+$/D', $v)) continue;
        $o[$v] = true;
    }
    return array_map('strval', array_keys($o));   // sayısal dizgi anahtarlar PHP'de int'e döner → metne geri çevir (katı karşılaştırma)
}

/** Satır gerçekten bu kimliklerden birine mi ait? (kopyadaki ikinciTc ya da eski ulke_ad numarası) */
function cari_hks_eslesir(array $r, array $veri, array $kimlikler): bool
{
    $tc = $veri['kopya']['ortak']['ikinciTc'] ?? null;
    if (is_string($tc) || is_int($tc)) {
        $tc = (string)preg_replace('/\D+/', '', (string)$tc);
        if ($tc !== '' && in_array($tc, $kimlikler, true)) return true;
    }
    $ulke = (string)($r['ulke_ad'] ?? '');
    foreach ($kimlikler as $k) if (preg_match('/(?<!\d)' . $k . '(?!\d)/', $ulke)) return true;
    return false;
}

/** Sonuç satırı başarılı mı (künye oluştu, hata yok) — Gönderilenler kuralının aynası. */
function cari_hks_basarili(mixed $s): bool
{
    if (!is_array($s)) return false;
    $no = (string)($s['yeniKunyeNo'] ?? '');
    return $no !== '' && $no !== '0' && empty($s['hataKodu']);
}

/** Ham satır → ekran satırı. $unvan: karşı taraf metnindeki numaranın yerine yazılır. */
function cari_hks_satir(array $r, array $veri, array $kimlikler, string $unvan): array
{
    $sonuclar = is_array($veri['sonuclar'] ?? null) ? array_values($veri['sonuclar']) : [];
    $kunyeler = [];
    $kg = 0.0; $adet = 0; $rusum = 0.0;
    foreach ($sonuclar as $s) {
        if (!is_array($s)) continue;
        $ok = cari_hks_basarili($s);
        $k = [
            'no' => (string)($s['yeniKunyeNo'] ?? ''),
            'miktar' => (float)($s['miktar'] ?? 0),
            'rusum' => (float)($s['rusum'] ?? 0),
            'hata_kodu' => (int)($s['hataKodu'] ?? 0),
            'mesaj' => trim((string)($s['mesaj'] ?? '')),
            'ok' => $ok,
        ];
        if ($k['no'] === '0') $k['no'] = '';
        $kunyeler[] = $k;
        if ($ok) { $kg += $k['miktar']; $adet++; $rusum += $k['rusum']; }
    }
    if (!$sonuclar) {   // sonuç ayrıntısı saklanmamış eski kayıt: kayıtlı özet + künye numaraları
        foreach ((array)($veri['yeniKunyeler'] ?? []) as $no) {
            $no = (string)$no;
            if ($no !== '' && $no !== '0') $kunyeler[] = ['no' => $no, 'miktar' => null, 'rusum' => null, 'hata_kodu' => 0, 'mesaj' => '', 'ok' => true];
        }
        $kg = (float)($r['toplam_kg'] ?? 0); $adet = max(count($kunyeler), (int)($r['adet'] ?? 0)); $rusum = (float)($r['rusum'] ?? 0);
    } elseif ($adet > 0 && $kg <= 0) {
        $kg = (float)($r['toplam_kg'] ?? 0);   // sonuçta miktar yoksa kayıtlı (başarılı) toplam
    }
    $hataVar = (int)($r['hata_sayisi'] ?? 0) > 0 || trim((string)($r['genel_hata'] ?? '')) !== '';
    $durum = $adet <= 0 ? 'basarisiz' : ($hataVar ? 'kismi' : 'tam');

    // Karşı taraf metni: numara → cari ünvanı (yalnız görüntü)
    $ulke = (string)($r['ulke_ad'] ?? '');
    foreach ($kimlikler as $kim) $ulke = (string)preg_replace('/(?<!\d)' . $kim . '(?!\d)/', $unvan, $ulke);
    $tur = hks_grapor_tur_coz($ulke, $r['bildirim_turu'] ?? null);
    $ortak = is_array($veri['kopya']['ortak'] ?? null) ? $veri['kopya']['ortak'] : [];
    $turAd = is_string($ortak['turAd'] ?? null) ? trim($ortak['turAd']) : '';
    if ($tur['etiket'] === '' && $turAd !== '') $tur['etiket'] = $turAd;

    return [
        'id' => (string)($r['id'] ?? ''),
        'zaman' => (string)($r['zaman'] ?? ''),
        'firma' => trim((string)($r['firma_ad'] ?? '')),
        'firma_id' => (string)($r['firma_id'] ?? ''),
        'plaka' => trim((string)($r['plaka'] ?? '')),
        'belge_no' => trim((string)($r['belge_no'] ?? '')),
        'urun' => trim((string)($r['urun_ad'] ?? '')),
        'tur' => $tur['kod'], 'tur_etiket' => $tur['etiket'], 'tur_ad' => $turAd,
        'karsi' => trim($ulke),
        'fiyat' => (float)($r['fiyat'] ?? 0),
        'kg' => $durum === 'basarisiz' ? 0.0 : $kg,
        'adet' => $durum === 'basarisiz' ? 0 : $adet,
        'rusum' => $durum === 'basarisiz' ? 0.0 : $rusum,
        'durum' => $durum,
        'genel_hata' => trim((string)($r['genel_hata'] ?? '')),
        'parti_no' => is_string($veri['partiNo'] ?? null) ? trim($veri['partiNo']) : '',
        'gonderen' => is_string($veri['gonderen']['ad'] ?? null) ? trim($veri['gonderen']['ad']) : '',
        'kunyeler' => $kunyeler,
    ];
}

/**
 * Carinin HKS gönderimleri (yeni → eski).
 * Döner: ['hazir' => bool, 'kimlik' => bool, 'satirlar' => [...], 'kesildi' => bool,
 *         'firmalar' => [firma => sayı], 'toplam' => ['adet','kg','kunye','rusum','hatali']]
 */
function cari_hks_bildirimler(PDO $pdo, array $kart, int $limit = CARI_HKS_LIMIT): array
{
    $bos = ['hazir' => true, 'kimlik' => false, 'satirlar' => [], 'kesildi' => false, 'firmalar' => [],
        'toplam' => ['adet' => 0, 'kg' => 0.0, 'kunye' => 0, 'rusum' => 0.0, 'hatali' => 0]];
    $kimlikler = cari_hks_kimlikler($kart);
    if (!$kimlikler) return $bos;
    $bos['kimlik'] = true;
    $w = []; $p = [];
    foreach ($kimlikler as $k) {
        $w[] = 'veri LIKE ?'; $p[] = '%"ikinciTc":"' . $k . '"%';
        $w[] = 'veri LIKE ?'; $p[] = '%"ikinciTc":' . $k . '%';
        $w[] = 'ulke_ad LIKE ?'; $p[] = '%' . $k . '%';
    }
    $limit = max(1, $limit);
    try {
        // Ön süzgeç geniş olabilir (ulke_ad LIKE); kesin eşleşme PHP'de — bu yüzden payla okunur.
        $st = $pdo->prepare('SELECT id, zaman, firma_id, firma_ad, plaka, belge_no, ulke_ad, urun_ad, adet, toplam_kg, fiyat, rusum,
            hata_sayisi, genel_hata, bildirim_turu, veri FROM ' . cari_hks_tablo() . ' WHERE ' . implode(' OR ', $w)
            . ' ORDER BY zaman DESC, id DESC LIMIT ' . ($limit * 2 + 1));
        $st->execute($p);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return ['hazir' => false] + $bos;
    }
    $unvan = trim((string)($kart['unvan'] ?? ''));
    $o = [];
    foreach ($rows as $r) {
        $veri = json_decode((string)($r['veri'] ?? ''), true);
        if (!is_array($veri)) $veri = [];
        if (!cari_hks_eslesir($r, $veri, $kimlikler)) continue;
        $o[] = cari_hks_satir($r, $veri, $kimlikler, $unvan);
    }
    $kesildi = count($o) > $limit || count($rows) > $limit * 2;
    if (count($o) > $limit) $o = array_slice($o, 0, $limit);
    $bos['satirlar'] = $o;
    $bos['kesildi'] = $kesildi;
    foreach ($o as $s) {
        $f = $s['firma'] !== '' ? $s['firma'] : '—';
        $bos['firmalar'][$f] = ($bos['firmalar'][$f] ?? 0) + 1;
        $bos['toplam']['adet']++;
        $bos['toplam']['kg'] += $s['kg'];
        $bos['toplam']['kunye'] += $s['adet'];
        $bos['toplam']['rusum'] += $s['rusum'];
        if ($s['durum'] === 'basarisiz') $bos['toplam']['hatali']++;
    }
    ksort($bos['firmalar'], SORT_STRING);
    return $bos;
}

// ── İşaretleme ───────────────────────────────────────────────────────────────

/** Plaka / parti no arama anahtarı: boşluk/tire yok, ASCII büyük harf ("34 abc 12" → "34ABC12"; İ/ı → I). */
function cari_hks_ara_anahtar(string $p): string
{
    $p = strtr($p, ['İ' => 'I', 'ı' => 'I', 'i' => 'I', 'Ş' => 'S', 'ş' => 'S', 'Ğ' => 'G', 'ğ' => 'G', 'Ü' => 'U', 'ü' => 'U', 'Ö' => 'O', 'ö' => 'O', 'Ç' => 'C', 'ç' => 'C']);
    return (string)preg_replace('/[^A-Z0-9]/', '', strtoupper($p));
}

/** KG ekranda tam sayı, binlik noktalı (virgülsüz). */
function cari_hks_kg(?float $n): string
{
    return $n === null ? '—' : number_format((float)round($n), 0, ',', '.');
}

function cari_hks_tl(float $n): string
{
    return number_format($n, 2, ',', '.');
}

/** "2026-12-05 14:30:00" → "05.12.2026 14:30". */
function cari_hks_zaman(string $z): string
{
    return preg_match('/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/', $z, $m) ? "$m[3].$m[2].$m[1] $m[4]:$m[5]"
        : (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $z, $m) ? "$m[3].$m[2].$m[1]" : $z);
}

/** Tek gönderim: <details> — özet TEK satır, açılınca firma + bildirim bilgisi + künyeler. */
function cari_hks_satir_html(array $s): string
{
    $durumEt = ['tam' => '', 'kismi' => 'Kısmi', 'basarisiz' => 'Hatalı'][$s['durum']] ?? '';
    $durumRoz = $durumEt !== '' ? '<span class="cari-hks-durum cari-hks-durum--' . h($s['durum']) . '">' . h($durumEt) . '</span>' : '';
    $tur = $s['tur_etiket'] !== '' ? '<span class="cari-hks-tur cari-hks-tur--' . h($s['tur']) . '">' . h($s['tur_etiket']) . '</span>' : '';
    $ozet = '<summary class="cari-hks-ozet">'
        . '<span class="cari-hks-h cari-hks-h--tarih">' . h(cari_hks_zaman($s['zaman'])) . '</span>'
        . '<span class="cari-hks-h cari-hks-h--tur">' . $tur . $durumRoz . '</span>'
        . '<span class="cari-hks-h cari-hks-h--firma" title="' . h($s['firma']) . '">' . h($s['firma'] !== '' ? $s['firma'] : '—') . '</span>'
        . '<span class="cari-hks-h cari-hks-h--urun">' . h($s['urun'] !== '' ? $s['urun'] : '—') . '</span>'
        . '<span class="cari-hks-h cari-hks-h--plaka">' . h($s['plaka'] !== '' ? $s['plaka'] : '—') . '</span>'
        . '<span class="cari-hks-h cari-hks-h--parti" title="Parti no">' . h($s['parti_no'] !== '' ? $s['parti_no'] : '—') . '</span>'
        . '<span class="cari-hks-h cari-hks-h--fiyat" title="Birim fiyat">' . ($s['fiyat'] > 0 ? h(cari_hks_tl($s['fiyat'])) . ' <small>₺/kg</small>' : '—') . '</span>'
        . '<span class="cari-hks-h cari-hks-h--kg">' . h(cari_hks_kg($s['kg'])) . ' <small>kg</small></span>'
        . '<span class="cari-hks-h cari-hks-h--rusum" title="Rüsum">' . h(cari_hks_tl($s['rusum'])) . ' <small>₺</small></span>'
        . '<span class="cari-hks-h cari-hks-h--kunye">' . (int)$s['adet'] . ' <small>künye</small></span>'
        . '</summary>';

    $yok = '<span class="cari-ipucu">—</span>';
    $dl = '<dl class="cari-bilgi cari-hks-bilgi">'
        . cari_bilgi_oge('HKS firması', $s['firma'] !== '' ? h($s['firma']) : $yok)
        . cari_bilgi_oge('Bildirim türü', h(trim($s['tur_ad'] !== '' ? $s['tur_ad'] : $s['tur_etiket'])) ?: $yok)
        . cari_bilgi_oge('Karşı taraf', $s['karsi'] !== '' ? h($s['karsi']) : $yok)
        . cari_bilgi_oge('Ürün', $s['urun'] !== '' ? h($s['urun']) : $yok)
        . cari_bilgi_oge('Plaka', $s['plaka'] !== '' ? h($s['plaka']) : $yok)
        . cari_bilgi_oge('Belge no', $s['belge_no'] !== '' ? h($s['belge_no']) : $yok)
        . cari_bilgi_oge('Toplam', h(cari_hks_kg($s['kg'])) . ' kg · ' . (int)$s['adet'] . ' künye')
        . cari_bilgi_oge('Gönderen', $s['gonderen'] !== '' ? h($s['gonderen']) : $yok)
        . ($s['genel_hata'] !== '' ? cari_bilgi_oge('HKS hatası', '<span class="cari-hks-hata">' . h($s['genel_hata']) . '</span>', true) : '')
        . '</dl>';

    $trs = ''; $i = 0;
    foreach ($s['kunyeler'] as $k) {
        $i++;
        $durum = $k['ok'] ? '<span class="cari-hks-ok">Oluştu</span>'
            : '<span class="cari-hks-hata">' . h(($k['hata_kodu'] ? 'Hata ' . $k['hata_kodu'] : 'Hata') . ($k['mesaj'] !== '' ? ' · ' . $k['mesaj'] : '')) . '</span>';
        $trs .= '<tr' . ($k['ok'] ? '' : ' class="cari-hks-kunye--hata"') . '><td class="cari-tut">' . $i . '</td>'
            . '<td class="cari-hks-kno">' . ($k['no'] !== '' ? h($k['no']) : $yok) . '</td>'
            . '<td class="cari-tut">' . h(cari_hks_kg($k['miktar'])) . '</td>'
            . '<td class="cari-tut">' . ($k['rusum'] === null ? '—' : h(cari_hks_tl((float)$k['rusum']))) . '</td>'
            . '<td>' . $durum . '</td></tr>';
    }
    $kunye = $trs !== ''
        ? '<div class="table-wrap cari-hks-kunyeler"><table class="data-table cari-tablo"><caption class="cari-hks-baslik">Künyeler (' . count($s['kunyeler']) . ')</caption>'
            . '<thead><tr><th class="cari-tut">#</th><th>Künye no</th><th class="cari-tut">Kg</th><th class="cari-tut">Rüsum (TL)</th><th>Durum</th></tr></thead><tbody>' . $trs . '</tbody></table></div>'
        : '<p class="cari-ipucu cari-hks-yok">Bu gönderimin künye ayrıntısı kayıtlı değil.</p>';

    // Süzgeç + canlı toplam için ham değerler (istemci yalnız GÖRÜNEN satırları toplar)
    $tarih = preg_match('/^\d{4}-\d{2}-\d{2}/', $s['zaman'], $tm) ? $tm[0] : '';
    return '<details class="cari-hks-satir' . ($s['durum'] === 'basarisiz' ? ' cari-hks-satir--hatali' : '') . '" data-hks-firma="' . h($s['firma'] !== '' ? $s['firma'] : '—') . '" data-id="' . h($s['id']) . '"'
        . ' data-tarih="' . h($tarih) . '" data-urun="' . h($s['urun'] !== '' ? $s['urun'] : '—') . '" data-plaka="' . h(cari_hks_ara_anahtar($s['plaka'])) . '" data-parti="' . h(cari_hks_ara_anahtar($s['parti_no'])) . '"'
        . ' data-kg="' . h((string)round((float)$s['kg'], 3)) . '" data-kunye="' . (int)$s['adet'] . '" data-rusum="' . h((string)round((float)$s['rusum'], 2)) . '">'
        . $ozet . '<div class="cari-hks-detay">' . $dl . $kunye . '</div></details>';
}

/**
 * HKS Bildirim paneli (#crPanelHks). $yukle=false → yalnız yer tutucu (JS sekme açılınca ?parca=hks ister;
 * cari seçimi her açılışta Gönderilenler tablosunu taramasın).
 */
function cari_hks_panel_html(PDO $pdo, array $kart, bool $gizli = false, bool $yukle = true): string
{
    $id = (int)$kart['id'];
    $ac = '<div class="cari-panel cari-hks" id="crPanelHks" role="tabpanel" aria-labelledby="crSekmeHks"' . ($gizli ? ' hidden' : '');
    if (!$yukle) {
        return $ac . ' data-cr-hks-yukle="cari_kartlari.php?id=' . $id . '&amp;parca=hks"><p class="cari-ipucu cari-hks-bekle">HKS bildirimleri yükleniyor…</p></div>';
    }
    $B = cari_hks_bildirimler($pdo, $kart);
    $ac .= '>';
    if (!$B['hazir']) {
        return $ac . '<div class="cari-bos" style="margin-top:12px"><h3>Hal Bildirimi kayıtları okunamadı</h3><p>Bu sunucuda Hal Kayıt gönderim tablosu bulunamadı.</p></div></div>';
    }
    if (!$B['kimlik']) {
        return $ac . '<div class="cari-bos" style="margin-top:12px"><h3>Carinin VKN / TCKN bilgisi yok</h3><p>HKS bildirimleri vergi ya da TC kimlik numarasıyla eşleştirilir. Kartı düzenleyip kimlik bilgisini girin.</p>'
            . '<button type="button" class="btn" data-cr-modal="kart" data-duzenle="1">Düzenle</button></div></div>';
    }
    if (!$B['satirlar']) {
        return $ac . '<div class="cari-bos" style="margin-top:12px"><h3>Bu cariyle yapılmış HKS bildirimi yok</h3><p>Hal Bildirimi’nden bu carinin VKN / TCKN’siyle gönderim yapıldığında burada listelenir.</p></div></div>';
    }
    $T = $B['toplam'];
    $ozet = '<div class="cari-hks-kartlar" role="group" aria-label="HKS özeti">'
        . '<div><span>Bildirim</span><strong data-hks-say>' . (int)$T['adet'] . '</strong></div>'
        . '<div><span>Toplam kg</span><strong data-hks-kg>' . h(cari_hks_kg($T['kg'])) . '</strong></div>'
        . '<div><span>Künye</span><strong data-hks-kunye>' . (int)$T['kunye'] . '</strong></div>'
        . '<div><span>Rüsum (TL)</span><strong data-hks-rusum>' . h(cari_hks_tl($T['rusum'])) . '</strong></div></div>';
    // Süzgeç çubuğu (istemcide): tarih aralığı · HKS firması · ürün · plaka · parti no — birlikte uygulanır, toplamlar yeniden hesaplanır
    $urunler = []; $tarihler = [];
    foreach ($B['satirlar'] as $s) {
        $u = $s['urun'] !== '' ? $s['urun'] : '—';
        $urunler[$u] = ($urunler[$u] ?? 0) + 1;
        if (preg_match('/^\d{4}-\d{2}-\d{2}/', $s['zaman'], $tm)) $tarihler[] = $tm[0];
    }
    ksort($urunler, SORT_STRING);
    $min = $tarihler ? min($tarihler) : ''; $max = $tarihler ? max($tarihler) : '';
    $secim = static function (string $etiket, string $sinif, string $attr, string $hepsi, array $liste): string {
        $o = '<label class="pm-label ' . $sinif . '"><span>' . h($etiket) . '</span><select ' . $attr . '><option value="">' . h($hepsi) . '</option>';
        foreach ($liste as $v => $n) $o .= '<option value="' . h((string)$v) . '">' . h((string)$v) . ' (' . (int)$n . ')</option>';
        return $o . '</select></label>';
    };
    $metin = static fn(string $etiket, string $sinif, string $attr, string $ornek): string =>
        '<label class="pm-label ' . $sinif . '"><span>' . h($etiket) . '</span><input type="search" ' . $attr
        . ' data-buyuk-harf="ascii" inputmode="text" autocomplete="off" spellcheck="false" placeholder="' . h($ornek) . '"></label>';
    $suz = '<div class="cari-hks-suzgec" role="search" aria-label="HKS bildirim süzgeci">'
        . '<label class="pm-label cari-hks-suz-tarih"><span>Başlangıç</span><input type="date" data-hks-bas min="' . h($min) . '" max="' . h($max) . '"></label>'
        . '<label class="pm-label cari-hks-suz-tarih"><span>Bitiş</span><input type="date" data-hks-bit min="' . h($min) . '" max="' . h($max) . '"></label>'
        . $secim('HKS firması', 'cari-hks-suz-firma', 'data-hks-firma-sec', 'Tüm firmalar', $B['firmalar'])
        . $secim('Ürün', 'cari-hks-suz-urun', 'data-hks-urun', 'Tüm ürünler', $urunler)
        . $metin('Plaka', 'cari-hks-suz-plaka', 'data-hks-plaka', '34 ABC 12')
        . $metin('Parti no', 'cari-hks-suz-parti', 'data-hks-parti', 'Parti no')
        . '<button type="button" class="btn cari-hks-temizle" data-hks-temizle hidden>Temizle</button>'
        . '</div>';
    $not = '<p class="cari-ekstre-ozet cari-hks-not"><span>'
        . ($T['hatali'] ? (int)$T['hatali'] . ' hatalı gönderim toplamlara girmez · ' : '')
        . 'Satıra dokunun: HKS firması ve künyeler açılır.</span>'
        . ($B['kesildi'] ? '<span>Son ' . CARI_HKS_LIMIT . ' gönderim gösteriliyor.</span>' : '')
        . '<span class="cari-hks-suz-bilgi" data-hks-suz-bilgi hidden></span></p>';
    $bas = '<div class="cari-hks-bas" aria-hidden="true"><span>Tarih</span><span>Tür</span><span>HKS firması</span><span>Ürün</span><span>Plaka</span><span>Parti no</span><span title="Birim fiyat (₺/kg)">Fiyat</span><span>Kg</span><span title="Rüsum (₺)">Rüsum</span><span>Künye</span></div>';
    $liste = '';
    foreach ($B['satirlar'] as $s) $liste .= cari_hks_satir_html($s);
    return $ac . $ozet . $suz . $not . '<div class="cari-hks-liste">' . $bas . $liste . '</div>'
        . '<p class="cari-ipucu cari-hks-bos" hidden>Seçili süzgeçlerde bildirim yok.</p></div>';
}
