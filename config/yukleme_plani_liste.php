<?php
// =========================================================
// config/yukleme_plani_liste.php — Yükleme Planları (records.php) liste satırları ve ▸ alt detayları (v680).
// Tablo Palet Fişleri ile aynı yapıdadır; sütunlar SEBO araç yüklemesinin (IHRACATYUKLEME) alanlarıdır.
// SEBO dışı (bizdeki) yükleme planları aynı sütunlara eşlenir; SEBO'da karşılığı olmayan eski alanlar (Ürün Sahibi,
// Alıcı, Bölge, Casus No ve diğerleri) tabloda değil ▸ detayında görünür. Veri silinmez, SEBO'ya yazılmaz; yalnız gösterir.
// ▸ detayı sayfayla birlikte basılmaz: tıklanınca records.php?detay=… ile istenir (sayfa ağırlığı).
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

/**
 * Tablo sütunları (▸ sütunu hariç; o her zaman en soldadır). [anahtar, başlık, sayısal mı, yalnız SEBO görünümünde mi]
 * @return list<array{0:string,1:string,2:bool,3:bool}>
 */
function ypl_kolonlar(bool $sebo, bool $durum = false): array
{
    $hepsi = [
        ['belge_no',    'Belge No',     false, false],
        ['sebo_ref',    'Ref',          false, true],
        ['tarih',       'Tarih',        false, false],
        ['parti_no',    'Parti No',     false, false],
        ['firma',       'Firma',        false, false],
        ['nakliyeci',   'Nakliye Şirketi', false, false],
        ['plaka',       'Ön Plaka No',  false, false],
        ['dorse',       'Arka Plaka No', false, false],
        ['sofor',       'Şoför Adı',    false, false],
        ['sofor_tel',   'Telefon',      false, false],   // v682: SEBO SOFOR_TEL (yerel: telefon)
        ['urun',        'Ürün',         false, false],
        ['palet',       'Palet Sayısı', true,  false],
        ['adet',        'Kasa Adeti',   true,  false],
        ['brut',        'Brüt KG',      true,  false],
        ['dara',        'Dara KG',      true,  false],
        ['net',         'Net KG',       true,  false],
        ['depo',        'Depo',         false, true],
        ['ftr_ref',     'Fatura Ref',   false, true],
        ['bek_ref',     'Bek.Ref',      false, true],
        ['doviz',       'Döviz/Kur',    false, true],
        ['aciklama',    'Açıklama',     false, false],
        ['aciklama2',   'Açıklama-2',   false, false],
        ['notlar',      'Not',          false, false],   // v682: SEBO NOTLAR (yerel: Not / etiket)
        ['islem',       'İşlem',        false, false],
        ['islem_zaman', 'İşlem Tarihi', false, false],
        ['kullanici',   'Kullanıcı',    false, false],
        ['sube',        'Şube',         false, true],
        ['sebo',        'SEBO',         false, true],
    ];
    return array_values(array_filter($hepsi, static fn(array $k): bool => $sebo || !$k[3] || ($durum && $k[0] === 'sebo')));
}

function ypl_tarih(?string $d, bool $saat = false): string
{
    $t = $d ? strtotime($d) : false;
    return $t ? date($saat ? 'd.m.Y H:i' : 'd.m.Y', $t) : '';
}

/** Çok satırlı not → tablo hücresi için tek satır (satır sonları " · "). */
function ypl_tek_satir(string $s): string
{
    $p = array_values(array_filter(array_map('trim', preg_split('/\R/u', $s) ?: []), static fn(string $x): bool => $x !== ''));
    return implode(' · ', $p);
}

function ypl_tam(mixed $v): string { return $v === null || $v === '' || (int)$v === 0 ? '' : (string)(int)$v; }

/**
 * SEBO kullanıcı adı → bizdeki kullanıcının adı (Palet Fişleri ile aynı kural: sebo_esleme 'kullanici'). Eşlenmemişse SEBO adı kalır.
 * @param list<string> $kullanicilar
 * @return array<string,string>
 */
function ypl_kullanici_adlari(PDO $pdo, array $kullanicilar): array
{
    $kullanicilar = array_values(array_unique(array_filter(array_map('trim', $kullanicilar), static fn(string $k): bool => $k !== '')));
    if (!$kullanicilar) return [];
    $o = [];
    try {
        $ph = implode(',', array_fill(0, count($kullanicilar), '?'));
        $st = $pdo->prepare("SELECT e.sebo_anahtar, COALESCE(NULLIF(u.display_name, ''), u.username, '') AS ad
            FROM sebo_esleme e INNER JOIN users u ON u.id = e.yerel_id
            WHERE e.tur = 'kullanici' AND e.yerel_tablo = 'users' AND e.sebo_anahtar IN ($ph)");
        $st->execute($kullanicilar);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $a) if ((string)$a['ad'] !== '') $o[(string)$a['sebo_anahtar']] = (string)$a['ad'];
    } catch (Throwable $e) {
        // eşleme okunamazsa SEBO'daki kullanıcı adı yazılır
    }
    return $o;
}

/** SEBO eşleme kutusu: [metin, css sınıfı, açıklama] */
function ypl_sebo_kutu(array $b): array
{
    $n = (int)($b['pf_say'] ?? 0);
    $m = (int)($b['pf_bizde_say'] ?? 0);
    $belge = ypl_tam($b['belge_no'] ?? null);
    if ($n > 0 && $m === $n) return ['Eşleşti · ' . $belge, 'sebo-cevrimici', 'Araç yüklemesindeki ' . $n . ' palet fişinin hepsi bizde'];
    if ($n > 0) return ['Eksik ' . $m . '/' . $n . ' · ' . $belge, 'sebo-gecikmeli', ($n - $m) . ' palet fişi bizde eşleşmedi ya da yok'];
    return ['Palet fişi yok · ' . $belge, 'sebo-yok', 'Araç yüklemesinin satırlarında palet fişi bağı yok'];
}

/**
 * Bir SEBO araç yüklemesi satırı (sebo_ye_plan_satirlari() satırından).
 * @param array<string,string> $kulAd
 * @return array<string,mixed>
 */
function ypl_satir_sebo(array $b, array $kulAd, bool $duzeltCan = false): array
{
    $ref = (int)$b['sebo_ref'];
    $kul = trim((string)($b['user_name'] ?? ''));
    $dov = (int)($b['dov_ref'] ?? 0);
    $kur = (float)($b['dov_kuru'] ?? 0);
    $v = [
        'belge_no'    => ypl_tam($b['belge_no'] ?? null),
        'sebo_ref'    => (string)$ref,
        'tarih'       => ypl_tarih($b['tarih'] ?? null),
        'parti_no'    => (string)($b['parti_no'] ?? ''),
        'firma'       => (string)($b['cari_ad'] ?? ''),
        'nakliyeci'   => (string)($b['nakliyatci_ad'] ?? ''),
        'plaka'       => (string)($b['plaka'] ?? ''),
        'dorse'       => (string)($b['dorse'] ?? ''),
        'sofor'       => (string)($b['sofor'] ?? ''),
        'sofor_tel'   => (string)($b['sofor_tel'] ?? ''),
        'urun'        => (string)($b['urun_ad'] ?? ''),
        'palet'       => (float)($b['palet'] ?? 0),
        'adet'        => (float)($b['adet'] ?? 0),
        'brut'        => (float)($b['darali'] ?? 0),
        'dara'        => (float)($b['dara'] ?? 0),
        'net'         => (float)($b['safi'] ?? 0),
        'depo'        => (string)($b['depo_ad'] ?? ''),
        'ftr_ref'     => ypl_tam($b['ftr_ref'] ?? null),
        'bek_ref'     => ypl_tam($b['bek_ref'] ?? null),
        'doviz'       => $dov > 0 ? ('#' . $dov . ($kur > 0 ? ' · ' . number_format($kur, 4, ',', '.') : '')) : '',
        'aciklama'    => (string)($b['aciklama'] ?? ''),
        'aciklama2'   => (string)($b['aciklama2'] ?? ''),
        'notlar'      => ypl_tek_satir((string)($b['notlar'] ?? '')),
        'islem'       => trim((string)($b['user_act'] ?? '')),
        'islem_zaman' => ypl_tarih($b['user_time'] ?? null, true),
        'kullanici'   => $kulAd[$kul] ?? $kul,
        'sube'        => (string)($b['sube_ad'] ?? ''),
    ];
    return ['tur' => 'S', 'anahtar' => 's' . $ref, 'href' => 'record_view.php?sebo=' . $ref,   // v681: Kayıt Görünümü (eski: Araç Yükleme Bağları)
            'duzelt' => $duzeltCan ? 'record_view.php?sebo=' . $ref . '&duzelt=1' : '',   // v766: SEBO'dan gelen yükleme de buradan düzeltilir (ikiz)
            'v' => $v, 'sebo' => ypl_sebo_kutu($b)];
}

/**
 * SEBO dışı planların son işlemi (Eklendi / Düzeltildi + zaman + kullanıcı) audit_log'tan, tek toplu sorguyla
 * (Palet Fişleri ile aynı yöntem; updated_at otomatik güncellemelerle — ör. yükleme kilidi — değişebildiği için kullanılmaz).
 * audit_log / users okunamazsa boş döner, liste yine çalışır.
 * @param list<int> $ids
 * @return array<int, array{islem_kod:string, islem_zaman:?string, islem_kullanici:string}>
 */
function ypl_yerel_islemler(PDO $pdo, array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    $map = [];
    if (!$ids) return $map;
    try {
        foreach (array_chunk($ids, 500) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            $st = $pdo->prepare("SELECT al.record_id, al.action AS islem_kod, al.created_at AS islem_zaman,
                        COALESCE(NULLIF(u.display_name, ''), u.username, '') AS islem_kullanici
                 FROM audit_log al
                 INNER JOIN (SELECT record_id, MAX(id) AS max_id FROM audit_log
                             WHERE module = 'records' AND action IN ('create', 'update') AND record_id IN ($ph) GROUP BY record_id) mx ON mx.max_id = al.id
                 LEFT JOIN users u ON u.id = al.user_id");
            $st->execute($chunk);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $a) {
                $map[(int)$a['record_id']] = ['islem_kod' => (string)$a['islem_kod'], 'islem_zaman' => $a['islem_zaman'], 'islem_kullanici' => (string)$a['islem_kullanici']];
            }
        }
    } catch (Throwable $e) {
        return [];
    }
    return $map;
}

/**
 * Bir SEBO dışı yükleme planı satırı (loading_records + palet toplamları).
 * @return array<string,mixed>
 */
function ypl_satir_yerel(array $r, bool $duzeltCan): array
{
    $id = (int)$r['id'];
    $urun = trim((string)($r['urun'] ?? ''));
    $cesit = isset($r['urun_cesidi']) ? trim((string)$r['urun_cesidi']) : '';
    $kod = (string)($r['islem_kod'] ?? '');
    $v = [
        'belge_no'    => (string)$id,
        'sebo_ref'    => '',
        'tarih'       => ypl_tarih($r['tarih'] ?? null),
        'parti_no'    => (string)($r['parti_no'] ?? ''),
        'firma'       => (string)($r['firma'] ?? ''),
        'nakliyeci'   => (string)($r['nakliye_sirketi'] ?? ''),
        'plaka'       => (string)($r['on_plaka'] ?? ''),
        'dorse'       => (string)($r['arka_plaka'] ?? ''),
        'sofor'       => (string)($r['sofor_adi'] ?? ''),
        'sofor_tel'   => (string)($r['telefon'] ?? ''),
        'urun'        => trim($urun . ($cesit !== '' ? ' ' . $cesit : '')),
        'palet'       => (float)($r['toplam_palet'] ?? 0),
        'adet'        => (float)($r['toplam_kasa'] ?? 0),
        'brut'        => (float)($r['toplam_brut'] ?? 0),
        'dara'        => (float)($r['toplam_dara'] ?? 0),
        'net'         => (float)($r['toplam_net'] ?? 0),
        'depo'        => '',
        'ftr_ref'     => '',
        'bek_ref'     => '',
        'doviz'       => '',
        'aciklama'    => '',
        'aciklama2'   => '',
        'notlar'      => ypl_tek_satir((string)($r['etiket'] ?? '')),
        'islem'       => $kod === 'update' ? 'Düzeltildi' : ($kod === 'create' ? 'Eklendi' : ''),
        'islem_zaman' => $kod !== '' ? ypl_tarih($r['islem_zaman'] ?? null, true) : '',
        'kullanici'   => (string)($r['islem_kullanici'] ?? ''),
        'sube'        => '',
    ];
    $sebo = isset($r['sebo_durum']) ? $r['sebo_durum'] : (!empty($r['yy'])   // v693: bizde Palet Fişinden Yükle ile açılan araç yükleme fişi
        ? ['Bizde açıldı', '', "Bizde palet fişlerinden açılan araç yükleme fişi. SEBO'ya yazma kapalı olduğu için yalnız burada."]
        : ['SEBO dışı', '', 'SEBO araç yüklemesine bağlı olmayan yükleme planı']);
    return ['tur' => 'R', 'anahtar' => 'r' . $id, 'href' => 'record_view.php?id=' . $id, 'duzelt' => $duzeltCan ? 'record_edit.php?id=' . $id : '',
            'v' => $v, 'sebo' => $sebo];
}

/** Tablo hücresinin görünen metni (sayılar Palet Fişleri gibi tam sayı, binlik noktalı). */
function ypl_hucre_metin(array $satir, string $col): string
{
    $x = $satir['v'][$col] ?? '';
    if (in_array($col, ['palet', 'adet', 'brut', 'dara', 'net'], true)) return number_format((float)$x, 0, ',', '.');
    return (string)$x;
}

/** @param list<array{0:string,1:string}> $ciftler */
function ypl_ciftler_html(array $ciftler): string
{
    $h = '<div class="rec-detail-wrap">';
    $var = false;
    foreach ($ciftler as [$l, $v]) {
        $v = trim((string)$v);
        if ($v === '') continue;
        $var = true;
        $h .= '<div class="rec-detail-item"><span class="rdi-label">' . h($l) . '</span><span class="rdi-value">' . h($v) . '</span></div>';
    }
    if (!$var) $h .= '<span class="rec-detail-empty">Ek bilgi bulunmuyor.</span>';
    return $h . '</div>';
}

/**
 * v697: SEBO yükleme satırının "Palet Fişi" hücresi — SEBO palet fişi belge no (kullanıcı kararı 2026-12-24: bizdeki numara gösterilmez,
 * SEBO baz alınır). Bizde bağlı kayıt varsa numara o fişe bağlantıdır; SEBO'da iptal/silinmişse yalnız o rozet eklenir.
 * $baglanti = false: numara düz yazıdır (v767, ▸ listesi: fiş sayfası açılmaz, satır düzenleme penceresini açar).
 */
function ypl_palet_fisi_hucre(array $s, string $fissizUrl = '', bool $baglanti = true): string
{
    $pf = (int)($s['paletfisi_ref'] ?? 0);
    if ($pf <= 0) return $fissizUrl === '' ? '—' : '<a href="' . h($fissizUrl) . '">Fişsiz</a>';
    $no = h((string)($s['pf_belge_no'] ?? ('ref ' . $pf)));
    $rid = ($s['pf_bizde'] ?? null) === null ? 0 : (int)$s['pf_bizde'];
    $html = $rid > 0 && $baglanti ? '<a href="record_view.php?id=' . $rid . '">' . $no . '</a>' : $no;
    $d = (string)($s['pf_bag_durum'] ?? '');
    if ($d === 'iptal' || $d === 'silindi') $html .= ' <span class="sebo-rozet sebo-yok">' . ($d === 'iptal' ? 'İptal' : 'Silindi') . '</span>';
    return $html;
}

/** v700: bizde düzeltilmiş palet satırının işareti (üzerine gelince önceki değerler). */
function ypl_duzeltildi(array $s): string
{
    $d = (string)($s['duzeltildi'] ?? '');
    return $d !== '' ? ' <span class="ysg-duz" title="Önceki: ' . h($d) . '">düzeltildi</span>' : '';
}

/** v767: ▸ listesinde tıklanınca düzenleme penceresini açan satırın öznitelikleri ($sorgu → yukleme_palet_pencere.php). */
function ypl_satir_pencere(string $sorgu): string
{
    return ' class="rec-palet-satir" data-palet-pencere="' . h($sorgu) . '" tabindex="0" title="Düzenlemek için tıklayın"';
}

/**
 * SEBO araç yüklemesinin ▸ detayı: alt palet listesi (v697: tek "Palet Fişi" sütunu, SEBO numarası).
 * $duzenle (v767): satırın tamamı düzenleme penceresini açar; düzenlenemeyen satırda pencere nedenini yazar.
 */
function ypl_detay_sebo(array $b, bool $duzenle = false): string
{
    $ref = (int)$b['sebo_ref'];
    $h = ypl_ciftler_html([['Belge No', ypl_tam($b['belge_no'] ?? null)], ['Ref', (string)(int)$b['sebo_ref']]]);
    if (!$b['satirlar']) return $h . '<div class="rec-detail-stok"><span class="rec-detail-empty">Bu araç yüklemesinde palet satırı yok.</span></div>';
    $h .= '<div class="rec-detail-stok rec-sebo-paletler"><div class="table-wrap"><table class="data-table tablo-kart rec-sebo-palet-tablo">'
        . '<thead><tr><th>Palet No</th><th>Palet Fişi</th><th>Ürün</th><th>Kasa Cinsi</th><th class="sayi">Kasa Adeti</th><th class="sayi">Brüt KG</th><th class="sayi">Dara KG</th><th class="sayi">Net KG</th></tr></thead><tbody>';
    foreach ($b['satirlar'] as $s) {
        $h .= '<tr' . ($duzenle ? ypl_satir_pencere('sebo=' . $ref . '&satir=' . (int)($s['sebo_ref'] ?? 0)) : '') . '><td class="sayi" data-label="Palet No">' . h((string)($s['satir_no'] ?? '')) . '</td>'
            . '<td data-label="Palet Fişi">' . ypl_palet_fisi_hucre($s, '', false) . ypl_duzeltildi($s) . '</td>'
            . '<td data-label="Ürün">' . h((string)($s['stok_ad'] ?? '')) . '</td><td data-label="Kasa Cinsi">' . h((string)($s['ambalaj_ad'] ?? '')) . '</td>'
            . '<td class="sayi" data-label="Kasa Adeti">' . h(fmt_kg($s['adet'] ?? 0)) . '</td><td class="sayi" data-label="Brüt KG">' . h(fmt_kg($s['darali'] ?? 0)) . '</td>'
            . '<td class="sayi" data-label="Dara KG">' . h(fmt_kg($s['dara'] ?? 0)) . '</td><td class="sayi" data-label="Net KG">' . h(fmt_kg($s['safi'] ?? 0)) . '</td></tr>';
    }
    return $h . '</tbody></table></div></div>';
}

/**
 * v693: bizde açılan araç yükleme fişinin ▸ palet listesi (bağlı palet fişlerinin paletleri; syk_kayit_paletleri biçimi).
 * @param list<array<string,mixed>> $pl
 * @param int $duzenle yükleme kaydı (satır tıklanınca düzenleme penceresi açılır); 0 = satırlar tıklanmaz
 */
function ypl_palet_tablosu(array $pl, int $duzenle = 0): string
{
    if (!$pl) return '<div class="rec-detail-stok"><span class="rec-detail-empty">Bu araç yüklemesine henüz palet fişi alınmadı.</span></div>';
    $h = '<div class="rec-detail-stok rec-sebo-paletler"><div class="table-wrap"><table class="data-table tablo-kart rec-sebo-palet-tablo">'
        . '<thead><tr><th>Palet No</th><th>Palet fişi</th><th>Ürün</th><th>Kasa Cinsi</th><th class="sayi">Kasa Adeti</th><th class="sayi">Brüt KG</th><th class="sayi">Dara KG</th><th class="sayi">Net KG</th></tr></thead><tbody>';
    foreach ($pl as $s) {
        $rid = (int)($s['loading_record_id'] ?? 0);
        $h .= '<tr' . ($duzenle > 0 ? ypl_satir_pencere('yukleme=' . $duzenle . '&palet=' . (int)($s['id'] ?? 0)) : '') . '><td class="sayi" data-label="Palet No">' . h((string)($s['palet_no'] ?? '')) . '</td>'
            . '<td data-label="Palet fişi">' . $rid . '</td>'
            . '<td data-label="Ürün">' . h((string)($s['urun_cinsi'] ?? '')) . '</td><td data-label="Kasa Cinsi">' . h((string)($s['kasa_cinsi_adi'] ?? '')) . '</td>'
            . '<td class="sayi" data-label="Kasa Adeti">' . h(fmt_kg($s['kasa_adeti'] ?? 0)) . '</td><td class="sayi" data-label="Brüt KG">' . h(fmt_kg($s['brut_kg'] ?? 0)) . '</td>'
            . '<td class="sayi" data-label="Dara KG">' . h(fmt_kg($s['dara_kg'] ?? 0)) . '</td><td class="sayi" data-label="Net KG">' . h(fmt_kg($s['net_kg'] ?? 0)) . '</td></tr>';
    }
    return $h . '</tbody></table></div></div>';
}

/**
 * SEBO dışı yükleme planının ▸ detayı: tablodan kaldırılan eski alanlar + kasa dağılımı + ek malzemeler.
 * @return string|null null = kayıt yok ya da kullanıcının deposunda değil
 */
function ypl_detay_yerel(PDO $pdo, int $rid, bool $duzenle = false): ?string
{
    $cols = ['r.id', 'r.tarih', 'r.alici', 'r.bolge', 'r.casus_no', 'r.gumruk', 'r.ulasim', 'r.gidecek_ulke', 'r.telefon', 'r.fatura_no',
             'r.nakliye_bedeli', 'r.avans', 'r.created_at', 'r.updated_at', 'r.urun_sahibi_id'];
    foreach (['brand', 'etiket', 'locked_at', 'revision_reason'] as $c) if (db_has_column('loading_records', $c)) $cols[] = 'r.' . $c;
    [$dSql, $dPar] = depo_sql_records('r');
    $st = $pdo->prepare('SELECT ' . implode(', ', $cols) . ", us.name AS urun_sahibi_adi FROM loading_records r
        LEFT JOIN material_definitions us ON us.id = r.urun_sahibi_id AND us.type = 'firma'
        WHERE r.type = 'yukleme' AND r.id = :rid $dSql");
    $st->bindValue(':rid', $rid, PDO::PARAM_INT);
    foreach ($dPar as $k => $v) $st->bindValue($k, $v);
    $st->execute();
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) return null;
    $markalar = ['ASYA' => 'ASYA FRESH', 'URAL' => 'URAL', 'URAS' => 'URAS ENERGY', 'AGRO' => 'AGRONATURAL'];
    $marka = strtoupper(trim((string)($r['brand'] ?? '')));
    $h = ypl_ciftler_html([
        ['Ürün Sahibi', (string)($r['urun_sahibi_adi'] ?? '')],
        ['Alıcı', (string)($r['alici'] ?? '')],
        ['Bölge', (string)($r['bolge'] ?? '')],
        ['Casus No', (string)($r['casus_no'] ?? '')],
        ['Gümrük', (string)($r['gumruk'] ?? '')],
        ['Ulaşım', (string)($r['ulasim'] ?? '')],
        ['Gideceği Ülke', (string)($r['gidecek_ulke'] ?? '')],
        ['Telefon', (string)($r['telefon'] ?? '')],
        ['Fatura No', (string)($r['fatura_no'] ?? '')],
        ['Nakliye Bedeli', (float)($r['nakliye_bedeli'] ?? 0) > 0 ? fmt_money($r['nakliye_bedeli']) : ''],
        ['Avans', (float)($r['avans'] ?? 0) > 0 ? fmt_money($r['avans']) : ''],
        ['Marka', $marka !== '' ? ($markalar[$marka] ?? $marka) : ''],
        ['Not', (string)($r['etiket'] ?? '')],
        ['Oluşturma', ypl_tarih($r['created_at'] ?? null, true)],
        ['Son Düzenleme', ypl_tarih($r['updated_at'] ?? null, true)],
        ['Revizyon Nedeni', !empty($r['locked_at']) ? (string)($r['revision_reason'] ?? '') : ''],
    ]);
    // Kasa dağılımı + ek malzemeler (kasa bazlı: miktar × kasa adedi; palet bazlı: miktar)
    // v693: bizde açılan araç yükleme fişinde paletler bağlı palet fişlerindedir; ▸ detayı palet listesini de gösterir.
    $yy = function_exists('yy_baslik_mi') && yy_baslik_mi($pdo, $rid);
    $kayitlar = $yy ? yy_palet_kayitlari($pdo, $rid) : [$rid];
    if ($yy) {   // v749: + yüklemenin kendi (palet fişsiz) paletleri, varsa
        $_fz = $pdo->prepare('SELECT 1 FROM loading_pallets WHERE loading_record_id = ? LIMIT 1');
        $_fz->execute([$rid]);
        if ($_fz->fetchColumn() !== false) $kayitlar[] = $rid;
    }
    $kasa = [];
    if ($yy) {
        $pl = $kayitlar ? syk_kayit_paletleri($pdo, $kayitlar) : [];
        foreach ($pl as $x) if ((int)$x['kasa_adeti'] > 0) { $ad = trim((string)($x['kasa_cinsi_adi'] ?? '')) ?: '—'; $kasa[$ad] = ($kasa[$ad] ?? 0) + (int)$x['kasa_adeti']; }
        $h .= ypl_palet_tablosu($pl, $duzenle ? $rid : 0);
    } else {
        $st = $pdo->prepare("SELECT p.kasa_adeti, COALESCE(kc.name, '—') AS ad FROM loading_pallets p
            LEFT JOIN material_definitions kc ON kc.id = p.kasa_cinsi_id WHERE p.loading_record_id = ? AND p.kasa_adeti > 0");
        $st->execute([$rid]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $x) { $ad = trim((string)$x['ad']) ?: '—'; $kasa[$ad] = ($kasa[$ad] ?? 0) + (int)$x['kasa_adeti']; }
    }
    $em = [];
    if (!$kayitlar) $kayitlar = [0];
    $ph = implode(',', array_fill(0, count($kayitlar), '?'));
    $st = $pdo->prepare("SELECT p.kasa_adeti, pm.material_id, pm.quantity, m.name AS ad, m.type AS tur FROM pallet_materials pm
        JOIN loading_pallets p ON p.id = pm.loading_pallet_id JOIN material_definitions m ON m.id = pm.material_id
        WHERE p.loading_record_id IN ($ph) AND pm.quantity > 0");
    $st->execute($kayitlar);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $x) {
        $kid = (int)$x['material_id'];
        $etk = material_calc_basis((string)$x['tur'], (string)$x['ad']) === 'kasa' ? (float)$x['quantity'] * (int)$x['kasa_adeti'] : (float)$x['quantity'];
        $em[$kid] ??= ['ad' => (string)$x['ad'], 'palet' => 0, 'miktar' => 0.0];
        $em[$kid]['palet']++;
        $em[$kid]['miktar'] += $etk;
    }
    if ($kasa || $em) {
        $h .= '<div class="rec-detail-stok">';
        if ($kasa) {
            $h .= '<div class="rds-block"><div class="rds-title">Kasa Dağılımı</div>';
            foreach ($kasa as $ad => $n) $h .= '<div class="rds-row"><span>' . h((string)$ad) . '</span><strong>' . (int)$n . '</strong></div>';
            $h .= '<div class="rds-row rds-total"><span>Toplam</span><strong>' . array_sum($kasa) . '</strong></div></div>';
        }
        if ($em) {
            $h .= '<div class="rds-block rds-block-em"><div class="rds-title">Ek Malzemeler</div><div class="rds-em-grid">';
            foreach ($em as $x) $h .= '<div class="rds-em-item"><span class="rds-em-name">' . h($x['ad']) . '</span><span class="rds-em-meta">' . (int)$x['palet'] . ' palet · ' . h(fmt_kg($x['miktar'])) . ' adet</span></div>';
            $h .= '</div></div>';
        }
        $h .= '</div>';
    }
    return $h;
}
