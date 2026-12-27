<?php
// =========================================================
// config/fatura_alis_kayit.php — v752: Alış Faturaları'nda ekleme / düzeltme / silme (kayıt çekirdeği). Ekranı config/fatura_alis_form.php çizer.
// Tek yeni tablo: fatura_alis_kayitlari; satışta aynı kolonlarla fatura_satis_kayitlari, sevk irsaliyesinde fatura_irsaliye_kayitlari (fik('kayit'); şema: config/sebo_kopru_sema.php). İki tür fatura vardır:
//   AYNA (köprüden okunan): düzeltme yalnız bu tabloda durur; ayna tablolarına ve karşı programa DOKUNULMAZ, cari / stok hareketi doğmaz.
//     Kayıt okuma anında aynanın üstüne giydirilir (fak_ez). Aynadaki fatura sonradan değişirse karşı taraf kazanır: bizim kayıt silinmez, uygulanmaz.
//   BİZİM (fatura_belgeler): yeni belge ve düzeltme fatura_core ile yazılır (cari dekontu + stok girişi aynen). Düzeltme = eski sürüm iptal + yeni sürüm,
//     tek transaction. Tablo yalnız fatura_belgeler'de yeri olmayan alanları (2. ve 3. indirim, rüsum, künye, nakliye …) tutar.
// Silme karşı programdaki gibi iki adımdır: ilk silmede fatura iptal olur, ikinci silmede listeden kalkar (kayıt veritabanında durur).
// Hiçbir şey gönderilmez. Şoför TC alanı YOKTUR, gelirse okunmaz. Para tam sayıdır: kuruş, miktar ×1000, fiyat ×10000, oran ×100.
// =========================================================
declare(strict_types=1);

const FAK_DURUMLAR = ['eklendi', 'duzeltildi', 'iptal', 'silindi'];
/** Başlıktaki metin alanları → en çok uzunluk (ayna kolonlarıyla aynı). */
const FAK_METINLER = ['seri' => 10, 'e_profil' => 30, 'e_belgetipi' => 30, 'irsaliye_no' => 50, 'iade_belge_no' => 16, 'teslim_kodu' => 20, 'plaka' => 20, 'aciklama' => 100, 'cikis_yeri' => 120,
    'teslim_yeri' => 120, 'nakliyatci' => 80, 'sofor' => 60, 'sofor_tel' => 40, 'sofor_not' => 160, 'notlar' => 4000];
/** Bizde karşılığı olan alan bizim sınırla denetlenir (açıklama 1000, teslim yeri 150). */
const FAK_METIN_BIZDE = ['aciklama' => 1000, 'teslim_yeri' => 150, 'plaka' => 60];

/** Tablo kurulu mu? (kurulu değilse ekran eskisi gibi salt okunur çalışır.) */
function fak_hazir(PDO $pdo): bool
{
    static $var = [];
    $k = spl_object_id($pdo) . fik('kayit');
    if (isset($var[$k])) return true;
    try {
        $pdo->query('SELECT id, belge_id, sebo_ref, durum, icerik, ayna_ozet, surum, updated_by, updated_at FROM ' . fik('kayit') . ' LIMIT 0');
        return $var[$k] = true;
    } catch (PDOException $e) {
        return false;
    }
}

// ── Okuma ───────────────────────────────────────────────────────────────────

/** Aynadaki başlığın özeti: karşı tarafta değişiklik olunca değişir (kolon eklenmesi değiştirmez). */
function fak_ayna_ozet(array $h): string
{
    $o = [];
    foreach (['sebo_ref', 'tarih', 'belge_no', 'cari_ref', 'depo_ref', 'sube_ref', 'iade', 'iptal', 'silindi', 'vade', 'irsaliye_no', 'aciklama', 'user_act', 'user_time'] as $k) $o[] = (string)($h[$k] ?? '');
    foreach (['burut_toplam', 'indirim_toplami', 'rusum_toplami', 'matrah_toplami', 'kdv_toplami', 'fatura_toplami', 'belge_toplami'] as $k) $o[] = isset($h[$k]) ? number_format((float)$h[$k], 2, '.', '') : '';
    return sha1(implode("\x1f", $o));
}

function fak_icerik(mixed $ham): array
{
    $i = is_string($ham) ? json_decode($ham, true) : null;
    return ['b' => is_array($i['b'] ?? null) ? $i['b'] : [], 's' => array_values(array_filter(is_array($i['s'] ?? null) ? $i['s'] : [], 'is_array'))];
}

/** Aynadaki faturalar için kayıtlar. $refler null = hepsi. @return array<int,array<string,mixed>> sebo_ref → kayıt (icerik çözülmüş, kisi: düzelten) */
function fak_ayna_kayitlari(PDO $pdo, ?array $refler = null): array
{
    if (!fak_hazir($pdo) || $refler === []) return [];
    $o = [];
    foreach ($refler === null ? [null] : array_chunk(array_values(array_unique(array_map('intval', $refler))), 500) as $g) {
        $st = $pdo->prepare('SELECT * FROM ' . fik('kayit') . ' WHERE sebo_ref IS NOT NULL' . ($g !== null ? ' AND sebo_ref IN (' . implode(',', array_fill(0, count($g), '?')) . ')' : ''));
        $st->execute($g ?? []);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $o[(int)$r['sebo_ref']] = ['icerik' => fak_icerik($r['icerik'])] + $r;
    }
    $kul = $o ? fal_kullanicilar($pdo, array_column($o, 'updated_by')) : [];
    foreach ($o as $ref => $r) $o[$ref]['kisi'] = (string)($kul[(int)$r['updated_by']] ?? '');
    return $o;
}

/** Bizim belgelerin ek alanları. @return array<int,array<string,mixed>> belge_id → kayıt */
function fak_belge_kayitlari(PDO $pdo, array $idler): array
{
    $idler = array_values(array_unique(array_filter(array_map('intval', $idler), static fn(int $i): bool => $i > 0)));
    if (!$idler || !fak_hazir($pdo)) return [];
    $o = [];
    foreach (array_chunk($idler, 500) as $g) {
        $st = $pdo->prepare('SELECT * FROM ' . fik('kayit') . ' WHERE belge_id IN (' . implode(',', array_fill(0, count($g), '?')) . ')');
        $st->execute($g);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $o[(int)$r['belge_id']] = ['icerik' => fak_icerik($r['icerik'])] + $r;
    }
    return $o;
}

/**
 * Bizim belgelerin pencere / liste için başlığı: bağlı aynanın alanları + burada girilen alanlar (ayna kolon adlarıyla). Kayıt varsa '_kayit' => true ve '_satirlar'.
 * @param array<int,array<string,mixed>> $belgeler id → fatura_belgeler satırı @return array<int,array<string,mixed>>
 */
function fak_basliklar(PDO $pdo, array $belgeler): array
{
    $o = fal_bagli_aynalar($pdo, array_keys($belgeler));
    $kay = fak_belge_kayitlari($pdo, array_keys($belgeler));
    $kay = array_filter($kay, static fn(array $k): bool => $k['icerik']['s'] !== []);
    $kul = $kay ? fal_kullanicilar($pdo, array_column($kay, 'created_by')) : [];
    foreach ($kay as $id => $k) {
        $bag = $o[$id] ?? [];
        $iz = $belgeler[$id]['durum'] === 'iptal' ? ['user_act' => '', 'user_name' => '', 'user_time' => '']
            : ($k['durum'] === 'duzeltildi' ? ['user_act' => 'DEGISTI', 'user_name' => (string)($kul[(int)$k['created_by']] ?? ''), 'user_time' => (string)$k['created_at']] : ['user_act' => '', 'user_name' => '', 'user_time' => '']);
        $o[$id] = ['_kayit' => true, '_satirlar' => $k['icerik']['s']] + $iz + $k['icerik']['b'] + $bag
            + ['sebo_ref' => 0, 'cari_ref' => 0, 'cari_sube_ref' => 0, 'plasiyer_ref' => 0, 'mh_fis_ref' => 0, 'e_fatura_ref' => 0, 'ilk_tahsilat' => 0];
    }
    return $o;
}

/** Bizim belgenin 2. / 3. indirim ve rüsum hücreleri (biçimlenmiş). */
function fak_satir_ek(array $r): array
{
    $f = static fn(string $k, callable $b): string => (float)($r[$k] ?? 0) != 0.0 ? $b($r[$k]) : '';
    return ['isk2' => $f('indirim_orani2', 'sebo_alis_oran'), 'isk3' => $f('indirim_orani3', 'sebo_alis_oran'), 'rusum_oran' => $f('rusum_orani', 'sebo_alis_oran'), 'rusum' => $f('rusum_tutari', 'sebo_alis_para')];
}

/** Kayıt aynadaki bu fatura için hâlâ geçerli mi? (karşı tarafta değiştiyse hayır) */
function fak_gecerli(array $h, ?array $k): bool
{
    return $k !== null && hash_equals((string)$k['ayna_ozet'], fak_ayna_ozet($h));
}

/** Ayna başlığının ekranda görünecek hâli (düzeltme / iptal / silme giydirilmiş). */
function fak_ez(array $h, ?array $k): array
{
    if (!fak_gecerli($h, $k)) return $h;
    $b = array_diff_key($k['icerik']['b'], ['sebo_ref' => 1, 'ozet_hash' => 1, 'silindi' => 1, 'iptal' => 1]);
    $iptal = $k['durum'] === 'iptal' || $k['durum'] === 'silindi';
    return ['silindi' => $k['durum'] === 'silindi' ? 1 : (int)($h['silindi'] ?? 0), 'iptal' => $iptal ? 1 : (int)$h['iptal'], 'user_act' => $iptal ? 'IPTAL' : 'DEGISTI', 'user_name' => $k['kisi'], 'user_time' => $k['updated_at']] + $b + $h;
}

/** sebo_alis_detay sonucunun giydirilmiş hâli (iptalde satır yoktur; karşı program da siler). */
function fak_detay_ez(?array $y, ?array $k): ?array
{
    if ($y === null || !fak_gecerli($y['baslik'], $k)) return $y;
    $b = fak_ez($y['baslik'], $k);
    $s = (int)$b['iptal'] === 1 ? [] : $k['icerik']['s'];
    $bos = array_fill_keys(array_merge(sebo_alis_detay_kolonlar(), ['kar_orani', 'kdv_tev_ref', 'a_kunye', 's_kunye']), null);
    foreach ($s as $i => $r) $s[$i] = $r + ['belge_ref' => (int)$b['sebo_ref'], 'satir_no' => $i + 1] + $bos;
    return ['baslik' => $b, 'satirlar' => $s, 'denetim' => sebo_alis_denetim($b, $s)];
}

/** Süzgeç, düzeltilmiş ayna faturasına uyuyor mu? (fsa_kosul'un PHP karşılığı; düzeltilen tarih / cari / numara süzgeçte de geçerlidir.) */
function fak_suz(array $h, array $satirlar, array $f, array $kart, array $cariRefler): bool
{
    if ((int)$h['silindi'] === 1) return false;
    $tur = (string)($f['tur'] ?? '');
    if ($tur !== '' && $tur !== fsa_tur($h)) return false;
    $durum = (string)($f['durum'] ?? 'tumu');
    if (($durum === 'gecerli' && (int)$h['iptal'] === 1) || ($durum === 'iptal' && (int)$h['iptal'] !== 1)) return false;
    $belge = trim((string)($f['belge'] ?? ''));
    if ($belge !== '' && (!ctype_digit($belge) || (int)$belge !== (int)$h['belge_no'])) return false;
    [$bas, $bit] = $belge !== '' ? ['', ''] : fatura_donem_araligi($f);
    $gun = substr((string)$h['tarih'], 0, 10);
    if (($bas !== '' && $gun < $bas) || ($bit !== '' && $gun > $bit)) return false;
    if ((int)($f['cari_id'] ?? 0) > 0 && !in_array((int)$h['cari_ref'], $cariRefler, true)) return false;
    $ara = trim((string)($f['ara'] ?? ''));
    if ($ara === '') return true;
    $c = $kart['cari'][(string)(int)($h['cari_ref'] ?? 0)] ?? ['kod' => '', 'ad' => ''];
    $yer = [$h['irsaliye_no'] ?? '', $c['kod']];
    if (ctype_digit($ara)) { if ((int)$ara === (int)$h['belge_no']) return true; }
    else {
        array_push($yer, $h['aciklama'] ?? '', $c['ad']);
        foreach ($satirlar as $r) { $k = $kart['stok'][(string)(int)($r['stok_ref'] ?? 0)] ?? null; if ($k !== null) array_push($yer, $k['ad'], $k['kod']); }
    }
    foreach ($yer as $y) if (str_contains(cari_fold((string)$y), cari_fold($ara))) return true;
    return false;
}

/** Düzeltilmiş / iptal edilmiş ayna faturalarının liste anahtarları. @return array{0:array<int,true>,1:list<array<string,mixed>>} [ana sorgudan düşecek refler, uyan başlıklar] */
function fak_liste_ek(PDO $pdo, array $f): array
{
    $k = fak_ayna_kayitlari($pdo);
    if (!$k) return [[], []];
    $dus = []; $ezik = [];
    // Bizde belge olarak açılmış (bağlı) ya da silinmiş fatura burada da çıkmaz: koşul boş süzgeçle aynı yerden gelir.
    foreach (fsa_anahtarlar($pdo, ['donem' => 'tumu', 'durum' => 'tumu']) as $r) if (isset($k[(int)$r['sebo_ref']])) $ezik[(int)$r['sebo_ref']] = true;
    $ham = $ezik ? fsa_satirlar($pdo, array_keys($ezik)) : [];
    $ezik = [];
    foreach ($ham as $ref => $h) if (fak_gecerli($h, $k[$ref])) { $dus[$ref] = true; $ezik[$ref] = fak_ez($h, $k[$ref]); }
    if (!$ezik) return [[], []];
    $satir = []; $hepsi = array_values($ezik);
    foreach ($ezik as $ref => $h) { $satir[$ref] = $k[$ref]['icerik']['s']; $hepsi = array_merge($hepsi, $satir[$ref]); }
    $kart = trim((string)($f['ara'] ?? '')) !== '' ? sebo_palet_kart_cozum($pdo, $hepsi, sebo_alis_kart_alanlari()) : [];
    $cr = [];
    if ((int)($f['cari_id'] ?? 0) > 0) {
        $st = $pdo->prepare("SELECT sebo_anahtar FROM sebo_esleme WHERE tur = 'cari' AND yerel_tablo = 'cari_kartlar' AND yerel_id = ?");
        $st->execute([(int)$f['cari_id']]);
        $cr = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    }
    return [$dus, array_values(array_filter($ezik, static fn(array $h): bool => fak_suz($h, $satir[(int)$h['sebo_ref']], $f, $kart, $cr)))];
}

/** Listede gösterilmeyecek bizim belgeler: yerini yeni sürümü alan ve ikinci kez silinenler. */
function fak_belge_kosul(PDO $pdo): array
{
    $w = '(b.iptal_neden IS NULL OR b.iptal_neden NOT IN (?, ?))';
    if (fak_hazir($pdo)) $w .= " AND NOT EXISTS (SELECT 1 FROM " . fik('kayit') . " fk WHERE fk.belge_id = b.id AND fk.durum = 'silindi')";
    return [$w, [STOK_FIS_ESKI_SURUM, STOK_FIS_DUZELTILDI]];
}

/** Düzeltilmiş eski sürümün yerine geçen belge (0 = yok): açık kalmış pencere / eski bağ yeni sürüme gider. */
function fak_yeni_surum(PDO $pdo, int $id): int
{
    if (!fak_hazir($pdo)) return 0;
    $st = $pdo->prepare('SELECT belge_id FROM ' . fik('kayit') . ' WHERE onceki_id = ? ORDER BY id DESC LIMIT 1');
    for ($i = 0, $son = 0; $i < 100; $i++) {
        $st->execute([$id]);
        $y = (int)$st->fetchColumn();
        if ($y <= 0) break;
        $son = $id = $y;
    }
    return $son;
}

// ── Sayılar ─────────────────────────────────────────────────────────────────

/** "1.250,5" / "1250.5" → tam sayı (hane kadar ölçekli). Boş = 0; geçersiz / negatif = null. */
function fak_sayi(mixed $ham, int $hane, int $basamak = 11): ?int
{
    if (!is_scalar($ham) || is_bool($ham)) return null;
    $s = preg_replace('/[\s\x{00A0}₺%]+/u', '', trim((string)$ham)) ?? '';
    if ($s === '') return 0;
    if (str_contains($s, ',')) $s = str_replace(',', '.', str_replace('.', '', $s));
    elseif (preg_match('/^\d{1,3}(\.\d{3})+$/', $s)) $s = str_replace('.', '', $s);
    if (!preg_match('/^(\d{1,' . $basamak . '})(?:\.(\d{1,' . $hane . '}))?$/', $s, $m)) return null;
    return (int)$m[1] * 10 ** $hane + (int)str_pad($m[2] ?? '', $hane, '0');
}

/** Binlik noktalı ya da düz tam sayı metni → rakamlar ('' = boş); geçersiz = null. */
function fak_tam(string $s, int $hane): ?string
{
    $s = preg_replace('/\s+/u', '', $s) ?? '';
    if (preg_match('/^\d{1,3}(\.\d{3})+$/', $s)) $s = str_replace('.', '', $s);
    return $s === '' || preg_match('/^\d{1,' . $hane . '}$/', $s) ? $s : null;
}

/** Tam sayı → veritabanı ondalığı ("12.50"). */
function fak_db(int $v, int $hane): string
{
    return number_format($v / 10 ** $hane, $hane, '.', '');
}

/**
 * Bir satırın tutarları (kuruş). Brüt = miktar × fiyat; indirimler kademelidir (2. indirim kalandan); rüsum = kalan × oran; KDV = (brüt − indirim + rüsum) × oran.
 * @return array{brut:int,isk:array{0:int,1:int,2:int},ara:int,rusum:int,matrah:int,kdv:int,net:int}
 */
function fak_satir_hesapla(int $milli, int $f4, array $isk, int $rusumBp, int $kdvBp): array
{
    $brut = (int)round($milli * $f4 / 100000);
    $kalan = $brut; $i = [0, 0, 0];
    foreach ([0, 1, 2] as $n) { $i[$n] = (int)round($kalan * (int)($isk[$n] ?? 0) / 10000); $kalan -= $i[$n]; }
    $rusum = (int)round($kalan * $rusumBp / 10000);
    $matrah = $kalan + $rusum;
    $kdv = (int)round($matrah * $kdvBp / 10000);
    return ['brut' => $brut, 'isk' => $i, 'ara' => $kalan, 'rusum' => $rusum, 'matrah' => $matrah, 'kdv' => $kdv, 'net' => $matrah + $kdv];
}

/** Ödenecek = net − tevkifat. Net'ten tevkifat zaten düşülmüşse (net ≠ matrah + KDV) ikinci kez düşülmez. Hepsi kuruş. */
function fak_odenecek(int $net, int $matrahKdv, int $tev): int
{
    return $tev !== 0 && abs($net - $matrahKdv) <= 1 ? $net - $tev : $net;
}

// ── Form çözümü ─────────────────────────────────────────────────────────────

/** "KOD — Ad" metni ya da numara → köprü kartı. @return array{ref:int,kod:string,ad:string}|null */
function fak_kart_bul(PDO $pdo, string $tur, int $ref, string $metin): ?array
{
    $metin = trim($metin);
    $al = static fn(array $r): array => ['ref' => (int)$r['sebo_anahtar'], 'kod' => (string)$r['kod'], 'ad' => (string)$r['ad']];
    if ($ref > 0) {
        $st = $pdo->prepare('SELECT sebo_anahtar, kod, ad FROM sebo_kartlar WHERE tur = ? AND sebo_anahtar = ?');
        $st->execute([$tur, (string)$ref]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if ($r && ($metin === '' || in_array(cari_fold($metin), [cari_fold(fak_kart_metin($r['kod'], $r['ad'])), cari_fold((string)$r['ad']), cari_fold((string)$r['kod'])], true))) return $al($r);
        if (!$r && $metin === '#' . $ref) return ['ref' => $ref, 'kod' => '', 'ad' => $metin];   // kartı henüz okunmamış numara aynen korunur
    }
    if ($metin === '') return null;
    $kod = trim(explode(' — ', $metin)[0]);
    $st = $pdo->prepare('SELECT sebo_anahtar, kod, ad FROM sebo_kartlar WHERE tur = ? AND (kod = ? OR ad = ?) ORDER BY pasif, id');
    $st->execute([$tur, $kod, $metin]);
    $l = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($l as $r) if (cari_fold(fak_kart_metin($r['kod'], $r['ad'])) === cari_fold($metin)) return $al($r);
    return count($l) === 1 ? $al($l[0]) : null;
}

function fak_kart_metin(mixed $kod, mixed $ad): string
{
    $kod = trim((string)$kod); $ad = trim((string)$ad);
    return $kod !== '' && $ad !== '' ? $kod . ' — ' . $ad : $kod . $ad;
}

/**
 * Formdan başlık + satırlar (YAZMAZ). $eski: fatura_alis_form'un gönderdiği hâl (satır eşleşmesi ve formda olmayan alanların korunması için); $bizde: bizim belge mi.
 * @return array{b:array<string,mixed>,s:list<array<string,mixed>>,h:array<string,string>,sh:array<int,array<string,string>>}
 */
function fak_coz(PDO $pdo, array $P, array $eski, bool $bizde): array
{
    $h = []; $sh = []; $b = [];
    $al = static fn(string $k): string => is_scalar($P[$k] ?? '') ? trim((string)($P[$k] ?? '')) : '';
    $gun = static function (string $k, bool $zorunlu = false) use ($al, &$h): ?string {
        $s = $al($k);
        if ($s === '') { if ($zorunlu) $h[$k] = 'Tarih girin.'; return null; }
        $t = stok_tarih_coz($s);
        if ($t === null) $h[$k] = 'Geçerli bir tarih girin.';
        return $t;
    };
    $b['tarih'] = $gun('tarih', true);
    $b['vade'] = $gun('vade');
    if ($b['vade'] !== null && $b['tarih'] !== null && $b['vade'] < $b['tarih']) $h['vade'] = fik_metin('Vade, fatura tarihinden önce olamaz.');
    $b['irsaliye_tarihi'] = $gun('irsaliye_tarihi');
    $b['iade'] = $al('iade') === '1' && fik('tur_iade') !== null ? 1 : 0;
    $b['iade_belge_tarihi'] = $gun('iade_belge_tarihi');
    foreach (FAK_METINLER as $k => $max) {
        $s = in_array($k, ['aciklama', 'sofor_not', 'notlar'], true) ? tr_buyuk($al($k), true) : tr_buyuk($al($k));
        if ($bizde) $max = FAK_METIN_BIZDE[$k] ?? $max;
        if (mb_strlen($s) > $max && $s !== tr_buyuk(trim((string)($eski['b'][$k] ?? '')), in_array($k, ['aciklama', 'sofor_not', 'notlar'], true))) $h[$k] = "En çok $max karakter.";   // dokunulmamış uzun metin engel olmaz
        $b[$k] = $s;
    }
    if (fik('sevk')) {
        $b['sevk_adresi'] = tr_buyuk($al('sevk_adresi'), true);
        if (mb_strlen($b['sevk_adresi']) > 500) $h['sevk_adresi'] = 'En çok 500 karakter.';
        foreach (['brut_kg' => 'Kiloyu tam sayı girin.', 'net_kg' => 'Kiloyu tam sayı girin.', 'kap_adedi' => 'Kap adedi 0–999999.'] as $k => $msj) { $b[$k] = fak_tam($al($k), $k === 'kap_adedi' ? 6 : 9); if ($b[$k] === null) $h[$k] = $msj; }
    }
    $no = $al('belge_no');
    if ($bizde) $b['belge_no'] = tr_buyuk($no);
    elseif (!preg_match('/^\d{1,15}$/', $no)) $h['belge_no'] = 'Belge numarası yalnız rakamdan oluşur.';
    else $b['belge_no'] = (int)$no;
    if ($bizde && $no === '' && (fatura_tur_bilgi(fik($b['iade'] && fik('tur_iade') !== null ? 'tur_iade' : 'tur'))['duzenleyen'] ?? '') !== 'biz') $h['belge_no'] = 'Belge numarasını girin.';
    $tip = $al('fatura_tipi');
    if ($tip !== '' && !ctype_digit($tip)) $h['fatura_tipi'] = 'Geçersiz seçim.';
    $b['fatura_tipi'] = $tip === '' ? null : (int)$tip;
    foreach (['hks_bildirim_turu', 'hks_isyeri_id', 'hks_sifat', 'gonderim_sekli'] as $k) {
        $s = $al($k);
        if ($s !== '' && !preg_match('/^\d{1,15}$/', $s)) $h[$k] = 'Yalnız rakam girin.';
        $b[$k] = $s === '' ? 0 : (int)$s;
    }
    // Karşı programda kartı okunmayan numaralar: ekranda "#12" yazar, burada 12 olarak durur.
    foreach (['cari_sube_ref' => 'cari_sube', 'plasiyer_ref' => 'plasiyer'] as $k => $f) {
        $s = ltrim($al($f), '#');
        if ($s !== '' && !preg_match('/^\d{1,9}$/', $s)) $h[$f] = 'Yalnız numara girin.';
        $b[$k] = (int)$s;
    }
    $b['hks_ihracat'] = $al('ihracat') === '1' ? 1 : 0;
    foreach (['navlun', 'sigorta'] as $k) { $v = fak_sayi($al($k), 2); if ($v === null) $h[$k] = 'Geçerli bir tutar girin.'; $b[$k] = fak_db((int)$v, 2); }
    $kur = fak_sayi($al('doviz_kuru'), 4, 6);
    if ($kur === null) $h['doviz_kuru'] = 'Geçerli bir kur girin.';
    $b['doviz_kuru'] = fak_db((int)$kur, 4);
    if (!$bizde) {
        $c = fak_kart_bul($pdo, 'cari', (int)$al('cari_id'), $al('cari_ara'));
        if ($c === null) $h['cari_ara'] = $al('cari_ara') === '' ? 'Cari seçin.' : 'Bu cari bulunamadı; listeden seçin.';
        else $b['cari_ref'] = $c['ref'];
        $d = fak_kart_bul($pdo, 'depo', (int)$al('depo_id'), $al('depo'));
        if ($d === null && $al('depo') !== '') $h['depo'] = 'Bu depo bulunamadı; listeden seçin.';
        $b['depo_ref'] = $d['ref'] ?? null;
        if (array_key_exists('sube', $P)) {
            $d = fak_kart_bul($pdo, 'sube', (int)($eski['b']['sube_ref'] ?? 0), $al('sube'));
            if ($al('sube') === '') $b['sube_ref'] = isset($eski['b']['sube_ref']) ? 0 : null;
            elseif ($d === null) $h['sube'] = 'Bu şube bulunamadı; listeden seçin.';
            else $b['sube_ref'] = $d['ref'];
        }
        // Formu bu alanlardan önce açmış pencere göndermez: numara aynen korunur.
        foreach (['cari_sube_ref' => 'cari_sube', 'plasiyer_ref' => 'plasiyer'] as $k => $f) if (!array_key_exists($f, $P)) $b[$k] = $eski['b'][$k] ?? null;
    }
    if (!$bizde) foreach (['nakliyatci' => 'nakliyatci', 'seri' => 'seri', 'plaka' => 'plaka', 'teslim_kodu' => 'teslim_kodu', 'cikis_yeri' => 'cikis_yeri', 'teslim_yeri' => 'teslim_yeri', 'sofor' => 'sofor', 'sofor_tel' => 'sofor_tel', 'sofor_not' => 'sofor_not', 'notlar' => 'notlar',
        'navlun' => 'navlun', 'sigorta' => 'sigorta', 'gonderim_sekli' => 'gonderim_sekli', 'hks_bildirim_turu' => 'hks_bildirim_turu', 'hks_isyeri_id' => 'hks_isyeri_id', 'hks_sifat' => 'hks_sifat', 'hks_ihracat' => 'ihracat', 'cari_sube_ref' => 'cari_sube', 'plasiyer_ref' => 'plasiyer'] as $k => $f) if ($al($f) === '' && ($eski['b'][$k] ?? null) === null) $b[$k] = null;   // henüz okunmamış alan boş gönderildiyse "okunmadı" kalır
    // Nakliyatçı aynada cari numarası olabilir; ekranda adı yazılıdır. Ad değişmediyse numara korunur.
    if (isset($eski['nak_ad']) && $b['nakliyatci'] !== null && cari_fold((string)$b['nakliyatci']) === cari_fold((string)$eski['nak_ad'])) $b['nakliyatci'] = (string)$eski['b']['nakliyatci'];

    $ham = json_decode(is_string($P['satirlar'] ?? null) ? $P['satirlar'] : '', true);
    $s = []; $top = ['brut' => 0, 'isk' => 0, 'rusum' => 0, 'matrah' => 0, 'kdv' => 0, 'net' => 0, 'tev' => 0];
    foreach (is_array($ham) ? array_values($ham) : [] as $i => $r) {
        if (!is_array($r)) continue;
        $x = static fn(string $k): string => is_scalar($r[$k] ?? '') ? trim((string)($r[$k] ?? '')) : '';
        if ($x('urun') === '' && $x('miktar') === '' && $x('fiyat') === '') continue;
        $e = [];
        $o = ctype_digit($x('eski')) ? ($eski['s'][(int)$x('eski')] ?? null) : null;
        $y = [];
        if ($bizde) {
            $y['urun_metin'] = $x('urun'); $y['kart_id'] = ctype_digit($x('kart')) ? (int)$x('kart') : 0;
            if ($x('urun') === '') $e['urun'] = 'Ürün seçin.';
        } else {
            $k = fak_kart_bul($pdo, 'stok', ctype_digit($x('kart')) ? (int)$x('kart') : 0, $x('urun'));
            if ($k === null) $e['urun'] = $x('urun') === '' ? 'Ürün seçin.' : 'Bu ürün bulunamadı; listeden seçin.';
            $y['stok_ref'] = $k['ref'] ?? null;
        }
        // Üretici ve kap karşı programın kartlarından seçilir; gelmeyen alan eski satırdan korunur.
        foreach (['uretici' => ['cari', 'mustahsil_ref', 'Bu üretici bulunamadı; listeden seçin.'], 'kap' => ['ambalaj', 'kap_ref', 'Bu kap bulunamadı; listeden seçin.']] as $a => [$t, $kol, $msj]) {
            if (!array_key_exists($a, $r)) continue;
            $k = fak_kart_bul($pdo, $t, (int)($o[$kol] ?? 0), $x($a));
            if ($x($a) === '') $y[$kol] = 0;
            elseif ($k === null) $e[$a] = $msj;
            else $y[$kol] = $k['ref'];
        }
        $n = ['miktar' => fak_sayi($x('miktar'), 3, 9), 'fiyat' => fak_sayi($x('fiyat'), 4, 9), 'parca' => fak_sayi($x('parca'), 3, 9)];
        foreach (['isk1', 'isk2', 'isk3', 'rusum_oran', 'kdv_oran', 'kar_orani', 'tev_oran'] as $a) $n[$a] = fak_sayi($x($a), 2, 3);
        if (!$n['miktar']) $e['miktar'] = 'Miktar girin.';
        if ($n['fiyat'] === null || ($bizde && $n['fiyat'] === 0 && !fik('sevk'))) $e['fiyat'] = 'Fiyat girin.';
        if ($n['parca'] === null) $e['parca'] = 'Geçerli bir sayı girin.';
        foreach (['isk1' => 9999, 'isk2' => 9999, 'isk3' => 9999, 'rusum_oran' => 9999, 'kdv_oran' => 10000, 'kar_orani' => 99999, 'tev_oran' => 10000] as $a => $max) if ($n[$a] === null || $n[$a] > $max) $e[$a] = 'Geçerli bir yüzde girin.';
        foreach (['a_kunye' => 40, 's_kunye' => 40, 'aciklama' => 100, 'marka' => 30, 'parti_no' => 15] as $a => $max) if (array_key_exists($a, $r)) { $y[$a] = tr_buyuk($x($a)); if (mb_strlen($y[$a]) > $max && $y[$a] !== tr_buyuk(trim((string)($o[$a] ?? '')))) $e[$a] = "En çok $max karakter."; }
        if (array_key_exists('tev_kod', $r)) {
            $m = ltrim($x('tev_kod'), '#');
            if ($m !== '' && !preg_match('/^\d{1,9}$/', $m)) $e['tev_kod'] = 'Tevkifat kodunun numarasını girin.';
            $y['kdv_tev_ref'] = (int)$m;
        }
        $kay = [];
        if (fik('sevk')) {   // irsaliye satırı: lot, kilo, kap ve açıldığı sipariş satırı (kaynağı kayıtta çekirdek denetler)
            if (array_key_exists('lot', $r)) { $kay['lot'] = tr_buyuk($x('lot')); if (mb_strlen($kay['lot']) > 60) $e['lot'] = 'En çok 60 karakter.'; }
            foreach (['brut_kg' => 'Kiloyu tam sayı girin.', 'net_kg' => 'Kiloyu tam sayı girin.', 'kap_adedi' => 'Kap adedi 0–999999.'] as $a => $msj) if (array_key_exists($a, $r)) { $kay[$a] = fak_tam($x($a), $a === 'kap_adedi' ? 6 : 9); if ($kay[$a] === null) $e[$a] = $msj; }
            if ($o === null && ctype_digit($x('kaynak'))) $kay['kaynak_satir_id'] = (int)$x('kaynak');
        }
        $birim = mb_substr($x('birim'), 0, 10);
        if ($e) { $sh[$i] = $e; continue; }
        $t = fak_satir_hesapla((int)$n['miktar'], (int)$n['fiyat'], [$n['isk1'], $n['isk2'], $n['isk3']], (int)$n['rusum_oran'], (int)$n['kdv_oran']);
        $y += ['adet' => fak_db((int)$n['parca'], 3), 'birim_kodu' => $bizde ? $birim : tr_buyuk($birim), 'miktar' => fak_db((int)$n['miktar'], 3), 'fiyat' => fak_db((int)$n['fiyat'], 4),
            'indirim_orani1' => fak_db((int)$n['isk1'], 2), 'indirim_orani2' => fak_db((int)$n['isk2'], 2), 'indirim_orani3' => fak_db((int)$n['isk3'], 2),
            'indirim_tutari1' => fak_db($t['isk'][0], 2), 'indirim_tutari2' => fak_db($t['isk'][1], 2), 'indirim_tutari3' => fak_db($t['isk'][2], 2),
            'rusum_orani' => fak_db((int)$n['rusum_oran'], 2), 'rusum_tutari' => fak_db($t['rusum'], 2), 'kdv_orani' => fak_db((int)$n['kdv_oran'], 2), 'kdv_tutari' => fak_db($t['kdv'], 2),
            'burut_tutar' => fak_db($t['brut'], 2), 'net_tutar' => fak_db($t['net'], 2)];
        if (array_key_exists('kar_orani', $r)) $y['kar_orani'] = fak_db((int)$n['kar_orani'], 2);
        if (array_key_exists('tev_oran', $r)) $y += ['kdv_tev_orani' => fak_db((int)$n['tev_oran'], 2), 'kdv_tev_tutari' => fak_db((int)round($t['kdv'] * (int)$n['tev_oran'] / 10000), 2)];
        // Henüz okunmamış alan boş gönderildiyse "okunmadı" kalır.
        if ($o !== null && !$bizde) foreach (['kar_orani' => 'kar_orani', 'kdv_tev_ref' => 'tev_kod', 'a_kunye' => 'a_kunye', 's_kunye' => 's_kunye'] as $k => $f) if ($x($f) === '' && ($o[$k] ?? null) === null) $y[$k] = null;
        // Sayıları değişmeyen satırın tutarları da değişmez (karşı programın yuvarlaması korunur).
        $ayni = $o !== null;
        foreach (['miktar', 'fiyat', 'indirim_orani1', 'indirim_orani2', 'indirim_orani3', 'rusum_orani', 'kdv_orani'] as $a) if ($ayni && abs((float)($o[$a] ?? 0) - (float)$y[$a]) > 0.00001) $ayni = false;
        $tevAyni = $ayni && (!isset($y['kdv_tev_orani']) || abs((float)($o['kdv_tev_orani'] ?? 0) - (float)$y['kdv_tev_orani']) < 0.00001);
        if ($tevAyni && isset($o['kdv_tev_tutari'])) $y['kdv_tev_tutari'] = $o['kdv_tev_tutari'];
        if ($ayni) foreach (['indirim_tutari1', 'indirim_tutari2', 'indirim_tutari3', 'rusum_tutari', 'kdv_tutari', 'burut_tutar', 'net_tutar'] as $a) if (isset($o[$a])) $y[$a] = $o[$a];
        // Formda olmayan satır alanları (üretici, kap, marka, parti …) eski satırdan gelir; ürün değiştiyse gelmez.
        if ($o !== null && ($bizde || (int)($o['stok_ref'] ?? 0) === (int)$y['stok_ref'])) $y += $o;
        elseif ($o !== null) unset($y['kaynak']);
        if ($kay) $y['kaynak'] = $kay + ($y['kaynak'] ?? []);
        $kr = static fn(string $a): int => (int)round((float)($y[$a] ?? 0) * 100);
        $isk = $kr('indirim_tutari1') + $kr('indirim_tutari2') + $kr('indirim_tutari3'); $tev = $kr('kdv_tev_tutari');
        foreach (['brut' => $kr('burut_tutar'), 'isk' => $isk, 'rusum' => $kr('rusum_tutari'), 'kdv' => $kr('kdv_tutari'), 'tev' => $tev, 'matrah' => $kr('burut_tutar') - $isk + $kr('rusum_tutari'), 'net' => $kr('net_tutar')] as $a => $v) $top[$a] += $v;
        unset($y['sebo_ref'], $y['belge_ref'], $y['satir_no'], $y['id']);
        $y['_i'] = $i;
        $s[] = $y;
    }
    if (!$s && !$sh) $h['satirlar'] = 'En az bir satır girin.';
    if (count($s) > FATURA_SATIR_MAX) $h['satirlar'] = fik_metin('Bir faturada') . ' en çok ' . FATURA_SATIR_MAX . ' satır olabilir.';
    $b += ['burut_toplam' => fak_db($top['brut'], 2), 'indirim_toplami' => fak_db($top['isk'], 2), 'ara_toplam' => fak_db($top['brut'] - $top['isk'], 2), 'rusum_toplami' => fak_db($top['rusum'], 2),
        'matrah_toplami' => fak_db($top['matrah'], 2), 'kdv_toplami' => fak_db($top['kdv'], 2), 'kdv_tev_toplami' => fak_db($top['tev'], 2), 'net_toplam' => fak_db($top['net'], 2),
        'fatura_toplami' => fak_db($top['net'], 2), 'belge_toplami' => fak_db(fak_odenecek($top['net'], $top['matrah'] + $top['kdv'], $top['tev']), 2)];
    return ['b' => $b, 's' => $s, 'h' => $h, 'sh' => $sh];
}

function fak_form_hatasi(array $c): array
{
    if ($c['h']) $ilk = (string)reset($c['h']);
    else { $i = array_key_first($c['sh']); $ilk = 'Satır ' . ($i + 1) . ': ' . reset($c['sh'][$i]); }
    return fatura_hata($ilk, ['alanlar' => $c['h'], 'satir_hatalari' => $c['sh']]);
}

// ── Aynadaki fatura ─────────────────────────────────────────────────────────

/** Formun açıldığı hâlin damgası: başka biri ya da karşı taraf arada değiştirdiyse kayıt reddedilir. */
function fak_damga(array $h, ?array $k): string
{
    return substr(fak_ayna_ozet($h), 0, 20) . '-' . ($k !== null && fak_gecerli($h, $k) ? (int)$k['surum'] : 0);
}

/** Aynadaki faturanın formu için bugünkü hâli. $kendi: uygulanmayan (karşı tarafta değişmiş) kaydımızı form olarak aç. @return array<string,mixed>|null */
function fak_ayna_oku(PDO $pdo, int $ref, bool $kendi = false): ?array
{
    $y = sebo_alis_detay($pdo, $ref, fik('tur'));
    if ($y === null || (int)($y['baslik']['silindi'] ?? 0) === 1) return null;
    $k = fak_ayna_kayitlari($pdo, [$ref])[$ref] ?? null;
    $gecerli = fak_gecerli($y['baslik'], $k);
    $e = fak_detay_ez($y, $k);
    if ((int)$e['baslik']['silindi'] === 1) return null;
    if ($kendi && !$gecerli && $k !== null && $k['icerik']['s']) $e = fak_detay_ez($y, ['ayna_ozet' => fak_ayna_ozet($y['baslik']), 'durum' => 'duzeltildi'] + $k);
    return ['b' => $e['baslik'], 's' => $e['satirlar'], 'damga' => fak_damga($y['baslik'], $k), 'ham' => $y['baslik'], 'kayit' => $k, 'gecerli' => $gecerli];
}

/** Bağlıysa (bizde belge olarak açılmışsa) aynadaki kopya buradan değiştirilmez. */
function fak_ayna_bagli(PDO $pdo, int $ref): bool
{
    if (!fal_bag_var($pdo)) return false;
    $st = $pdo->prepare('SELECT 1 FROM ' . fik('bag') . ' WHERE sebo_ref = ? AND fis_id IS NOT NULL');
    $st->execute([$ref]);
    return (bool)$st->fetchColumn();
}

/** Kaydı yazar (ekle ya da sürümü ilerlet). false = araya başka kayıt girdi. */
function fak_ayna_yaz(PDO $pdo, int $ref, ?array $k, string $durum, array $icerik, string $ozet, int $uid): bool
{
    $j = json_encode($icerik, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR); $simdi = date('Y-m-d H:i:s');
    if ($k === null) {
        try {
            $pdo->prepare('INSERT INTO ' . fik('kayit') . ' (sebo_ref, durum, icerik, ayna_ozet, surum, created_by, created_at, updated_by, updated_at) VALUES (?, ?, ?, ?, 1, ?, ?, ?, ?)')
                ->execute([$ref, $durum, $j, $ozet, $uid, $simdi, $uid, $simdi]);
            return true;
        } catch (PDOException $e) {
            if ((string)$e->getCode() === '23000') return false;
            throw $e;
        }
    }
    $st = $pdo->prepare('UPDATE ' . fik('kayit') . ' SET durum = ?, icerik = ?, ayna_ozet = ?, surum = surum + 1, updated_by = ?, updated_at = ? WHERE id = ? AND surum = ?');
    $st->execute([$durum, $j, $ozet, $uid, $simdi, (int)$k['id'], (int)$k['surum']]);
    return $st->rowCount() === 1;
}

const FAK_ARADA_DEGISTI = 'Bu fatura siz açtıktan sonra değişti. Pencereyi kapatıp yeniden açın.';

/** Aynadaki faturayı düzeltir (yalnız bizde). */
function fak_ayna_kaydet(PDO $pdo, int $ref, array $P, int $uid): array
{
    if (!fak_hazir($pdo)) return fatura_hata('Düzeltme tablosu kurulmamış; yöneticiye bildirin.', ['kod' => 'kurulum']);
    $o = fsa_kullanilir($pdo) && !fak_ayna_bagli($pdo, $ref) ? fak_ayna_oku($pdo, $ref, (string)($P['kendi'] ?? '') === '1') : null;
    if ($o === null) return fatura_hata('Bu fatura bulunamadı.');
    if ((int)$o['b']['iptal'] === 1) return fatura_hata('İptal edilmiş fatura düzeltilemez.');
    if (!hash_equals($o['damga'], (string)($P['damga'] ?? ''))) return fatura_hata(FAK_ARADA_DEGISTI, ['kod' => 'degisti']);
    $c = fak_coz($pdo, $P, ['b' => $o['b'], 's' => $o['s'], 'nak_ad' => fak_nak_ad($pdo, $o['b']['nakliyatci'] ?? null)], false);
    if ($c['h'] || $c['sh']) return fak_form_hatasi($c);
    foreach ($c['s'] as $i => $r) unset($c['s'][$i]['_i']);
    $once = ['belge_no' => $o['b']['belge_no'], 'fatura_toplami' => $o['b']['fatura_toplami'], 'satir' => count($o['s'])];
    if (!fak_ayna_yaz($pdo, $ref, $o['kayit'], 'duzeltildi', ['b' => $c['b'], 's' => $c['s']], fak_ayna_ozet($o['ham']), $uid)) return fatura_hata(FAK_ARADA_DEGISTI, ['kod' => 'degisti']);
    audit_log_event('update', fik('denetim'), $ref, $once, ['belge_no' => $c['b']['belge_no'], 'fatura_toplami' => $c['b']['fatura_toplami'], 'satir' => count($c['s'])]);
    return ['ok' => true, 'hata' => null, 'id' => $ref, 'belge_no' => (string)$c['b']['belge_no']];
}

/** Nakliyatçı alanının ekrandaki adı (cari numarası tutuyorsa kartın adı); düz metinse null. */
function fak_nak_ad(PDO $pdo, mixed $v): ?string
{
    $v = trim((string)($v ?? ''));
    if (!preg_match('/^\d+$/', $v)) return null;
    if ((int)$v === 0) return '';
    $k = fak_kart_bul($pdo, 'cari', (int)$v, '');
    return $k === null ? '#' . (int)$v : ($k['ad'] !== '' ? $k['ad'] : $k['kod']);
}

/** Aynadaki faturayı siler: geçerliyse iptal eder, iptalse listeden kaldırır (yalnız bizde). */
function fak_ayna_sil(PDO $pdo, int $ref, string $damga, int $uid): array
{
    if (!fak_hazir($pdo)) return fatura_hata('Düzeltme tablosu kurulmamış; yöneticiye bildirin.', ['kod' => 'kurulum']);
    $o = fsa_kullanilir($pdo) && !fak_ayna_bagli($pdo, $ref) ? fak_ayna_oku($pdo, $ref) : null;
    if ($o === null) return fatura_hata('Bu fatura bulunamadı.');
    if (!hash_equals($o['damga'], $damga)) return fatura_hata(FAK_ARADA_DEGISTI, ['kod' => 'degisti']);
    $durum = (int)$o['b']['iptal'] === 1 ? 'silindi' : 'iptal';
    $icerik = $o['gecerli'] ? $o['kayit']['icerik'] : ['b' => [], 's' => []];   // geçersiz kalmış eski düzeltme iptalle birlikte yenisine yol verir
    if (!fak_ayna_yaz($pdo, $ref, $o['kayit'], $durum, $icerik, fak_ayna_ozet($o['ham']), $uid)) return fatura_hata(FAK_ARADA_DEGISTI, ['kod' => 'degisti']);
    audit_log_event($durum === 'iptal' ? 'cancel' : 'delete', fik('denetim'), $ref, ['belge_no' => $o['b']['belge_no'], 'fatura_toplami' => $o['b']['fatura_toplami']], ['durum' => $durum]);
    return ['ok' => true, 'hata' => null, 'id' => $ref, 'belge_no' => (string)$o['b']['belge_no'], 'durum' => $durum];
}

// ── Bizim belge ─────────────────────────────────────────────────────────────

function fak_belge_damga(array $b, ?array $k): string
{
    return (int)$b['id'] . '-' . $b['durum'] . '-' . (int)($k['surum'] ?? 0);
}

/** Bizim belge bu pencerede düzeltilebilir mi? null = evet, metin = nedeni. */
function fak_belge_engel(PDO $pdo, array $b): ?string
{
    if ($b['durum'] !== 'gecerli') return fik_metin('İptal edilmiş fatura düzeltilemez.');
    if (!in_array($b['tur'], [fik('tur'), fik('tur_iade')], true)) return fik('ozel_engel');
    if ($bl = fatura_bagli_belgeler($pdo, (int)$b['id'])) return fik_metin('Bu faturaya bağlı belge var: ') . implode(', ', array_column($bl, 'belge_no')) . '.';
    // Eşitleme açıkken düzeltme karşı tarafa yazılacak demektir; bu ekran hiçbir şey göndermez.
    if (fik('modul') !== null && function_exists('sebo_sg_acik') && sebo_sg_hazir($pdo, fik('modul')) && sebo_sg_bag($pdo, fik('modul'), (int)$b['id']) !== null && sebo_sg_acik($pdo, fik('modul')) !== null) return 'Eşitleme açıkken bağlı fatura buradan düzeltilemez.';
    return null;
}

/** Bizim belgenin formu için hâli: ayna biçiminde başlık + satırlar. @return array{b:array<string,mixed>,s:list<array<string,mixed>>,damga:string,kayit:?array} */
function fak_belge_hal(PDO $pdo, array $b): array
{
    $k = fak_belge_kayitlari($pdo, [(int)$b['id']])[(int)$b['id']] ?? null;
    $bag = fal_bagli_aynalar($pdo, [(int)$b['id']])[(int)$b['id']] ?? [];
    $ks = $k['icerik']['s'] ?? []; $kb = $k['icerik']['b'] ?? [];
    $as = !$ks && $bag ? (sebo_alis_detay($pdo, (int)$bag['sebo_ref'], fik('tur'))['satirlar'] ?? []) : $ks;
    if (count($as) !== count($b['satirlar'])) $as = [];
    $s = [];
    foreach ($b['satirlar'] as $i => $x) {
        $r = $as[$i] ?? [];
        if ($r && abs((float)$r['miktar'] - $x['milli'] / 1000) > 0.0005) $r = [];
        $s[] = ['kart_id' => (int)($x['kart_id'] ?? 0), 'urun_metin' => fak_kart_metin($x['kart_id'] !== null ? $x['kart_kod'] ?? '' : '', $x['urun_adi']), 'birim_kodu' => (string)$x['birim'],
            'miktar' => fak_db((int)$x['milli'], 3), 'fiyat' => $x['f4'] !== null ? fak_db((int)$x['f4'], 4) : null, 'kdv_orani' => $x['kdv_orani'] !== null ? fak_db((int)$x['kdv_orani'] * 100, 2) : null, 'kdv_tutari' => fak_db((int)$x['kdv_tutar_kurus'], 2),
            'burut_tutar' => $x['brut_tutar_kurus'] === null ? null : fak_db((int)$x['brut_tutar_kurus'], 2), 'net_tutar' => $x['tutar_kurus'] === null ? null : fak_db((int)$x['tutar_kurus'] + (int)$x['kdv_tutar_kurus'], 2),
            'indirim_orani1' => $r['indirim_orani1'] ?? fak_db((int)$x['iskonto_bp'], 2), 'indirim_tutari1' => $r['indirim_tutari1'] ?? fak_db((int)$x['iskonto_tutar_kurus'], 2), 'aciklama' => (string)($x['aciklama'] ?? ''),
            'kaynak' => ['kaynak_satir_id' => $x['kaynak_satir_id'], 'gtip' => (string)($x['gtip'] ?? ''), 'lot' => (string)($x['lot'] ?? ''), 'brut_kg' => $x['brut_kg'], 'net_kg' => $x['net_kg'], 'kap_adedi' => $x['kap_adedi']]]
            + array_intersect_key($r, array_flip(['adet', 'indirim_orani2', 'indirim_orani3', 'indirim_tutari2', 'indirim_tutari3', 'rusum_orani', 'rusum_tutari', 'a_kunye', 's_kunye', 'kar_orani', 'mustahsil_ref', 'kap_ref', 'marka', 'parti_no']));
    }
    $no = fal_fatura_no($b['fatura_no'] ?? '');
    $bas = ['tarih' => substr((string)$b['tarih'], 0, 10), 'vade' => substr((string)($b['vade_tarihi'] ?? ''), 0, 10), 'belge_no' => $no, 'iade' => $b['tur'] === fik('tur_iade') ? 1 : 0, 'aciklama' => (string)($b['aciklama'] ?? ''),
        'doviz_kuru' => (string)($b['kur'] ?? '')] + array_filter(['plaka' => (string)($b['plaka'] ?? ''), 'teslim_yeri' => (string)($b['teslim_yeri'] ?? ''), 'sofor' => (string)($b['sofor_adi'] ?? '')], static fn(string $v): bool => $v !== '');
    if (fik('sevk')) $bas += ['sevk_adresi' => (string)($b['sevk_adresi'] ?? ''), 'brut_kg' => fak_tam_metin($b['brut_kg'] ?? null), 'net_kg' => fak_tam_metin($b['net_kg'] ?? null), 'kap_adedi' => fak_tam_metin($b['kap_adedi'] ?? null)];
    return ['b' => $bas + $kb + $bag, 's' => $s, 'damga' => fak_belge_damga($b, $k), 'kayit' => $k];
}

/** Veritabanındaki kilo / kap → kutudaki tam sayı ('' = boş). */
function fak_tam_metin(mixed $v): string
{
    return $v === null || $v === '' ? '' : (string)(int)round((float)$v);
}

/** Form → fatura_kaydet girdisi. @return array{0:array<string,mixed>,1:array<string,mixed>} [girdi, iç parametre] */
function fak_belge_girdi(PDO $pdo, array $c, array $P, ?array $eskiB): array
{
    $b = $c['b']; $tur = $b['iade'] ? fik('tur_iade') : fik('tur');
    $g = $eskiB !== null ? array_diff_key(fatura_kopya_eslestir(fatura_kopya($eskiB), fatura_tanimlar_paket($pdo)), ['satirlar' => 1, 'kopya_no' => 1]) : [];
    $al = static fn(string $k): string => is_scalar($P[$k] ?? '') ? trim((string)($P[$k] ?? '')) : '';
    $pb = $al('para_birimi') !== '' ? $al('para_birimi') : 'TRY';
    $kur = (float)$b['doviz_kuru'];
    $g = ['tur' => $tur, 'tarih' => (string)$b['tarih'], 'vade_tarihi' => (string)$b['vade'], 'depo' => $al('depo'), 'cari_id' => ctype_digit($al('cari_id')) && $al('cari_id') !== '0' ? $al('cari_id') : '', 'cari_ara' => $al('cari_ara'),
        'para_birimi' => $pb, 'kur' => $pb === 'TRY' || $kur <= 0 ? '' : $b['doviz_kuru'], 'fatura_no' => (string)$b['belge_no'], 'stok_etkisi' => $al('stok_etkisi') === '1' ? '1' : '0', 'teslim_yeri' => (string)$b['teslim_yeri'],
        'plaka' => (string)$b['plaka'], 'sofor_adi' => (string)$b['sofor'], 'aciklama' => (string)$b['aciklama'], 'istek_anahtari' => $al('istek_anahtari'), 'eksiye_izin' => $al('eksiye_izin') === '1' ? '1' : '0'] + $g;
    foreach (['tevkifat_id', 'istisna_id', 'odeme_sekli'] as $a) if (array_key_exists($a, $P)) $g[$a] = $al($a);   // çekirdeğin tanım seçimleri
    if (fik('sevk')) $g = ['sevk_adresi' => $b['sevk_adresi'], 'brut_kg' => $b['brut_kg'], 'net_kg' => $b['net_kg'], 'kap_adedi' => $b['kap_adedi']] + $g;
    if ($eskiB !== null && $eskiB['tur'] !== $tur) unset($g['seri_id']);
    $g['satir'] = []; $tutar = []; $ek = false;
    $kartlar = [];
    foreach (stok_kart_secenekleri($pdo) as $k) $kartlar[$k['id']] = $k;
    foreach ($c['s'] as $n => $r) {
        $k = $kartlar[(int)$r['kart_id']] ?? null;
        if ($k !== null && !in_array(cari_fold((string)$r['urun_metin']), [cari_fold(fak_kart_metin($k['kod'], $k['ad'])), cari_fold($k['ad'])], true)) $k = null;   // metin sonradan değişmiş
        if ($k === null) foreach ($kartlar as $x) if (cari_fold(fak_kart_metin($x['kod'], $x['ad'])) === cari_fold((string)$r['urun_metin']) || cari_fold($x['kod']) === cari_fold((string)$r['urun_metin'])) { $k = $x; break; }
        $kay = $r['kaynak'] ?? [];
        $kgm = static fn(mixed $v): string => $v !== null && $v !== '' ? stok_miktar_bicim(stok_milli($v), 'kg') : '';
        $fiyatsiz = fik('sevk') && (float)$r['fiyat'] == 0.0;   // irsaliyede fiyat isteğe bağlı: boş kutu 0 değil "fiyat yok"tur
        // Kartsız satır: karttan gelmeyen metin ürün adı olarak yazılır (stok hareketi doğmaz); bu, Yeni formundaki davranıştır.
        $g['satir'][] = ['kart_id' => $k !== null ? (string)$k['id'] : '', 'kart_ara' => '', 'urun_adi' => $k !== null ? '' : (string)$r['urun_metin'], 'miktar' => str_replace('.', ',', rtrim(rtrim((string)$r['miktar'], '0'), '.')),
            'birim' => fak_birim((string)$r['birim_kodu'], $k), 'birim_fiyat' => $fiyatsiz ? '' : str_replace('.', ',', (string)$r['fiyat']), 'iskonto' => (float)$r['indirim_orani1'] > 0 ? str_replace('.', ',', (string)$r['indirim_orani1']) : '',
            'kdv_orani' => $fiyatsiz && (float)$r['kdv_orani'] == 0.0 ? '' : (string)(int)round((float)$r['kdv_orani']), 'gtip' => (string)($kay['gtip'] ?? ''), 'satir_brut_kg' => $kgm($kay['brut_kg'] ?? null), 'satir_net_kg' => $kgm($kay['net_kg'] ?? null), 'satir_kap' => (string)($kay['kap_adedi'] ?? ''),
            'lot' => (string)($kay['lot'] ?? ''), 'satir_aciklama' => (string)$r['aciklama'], 'kaynak_satir_id' => ($eskiB !== null ? $eskiB['tur'] === $tur : fik('sevk')) ? (string)($kay['kaynak_satir_id'] ?? '') : ''];
        $kr = static fn(string $a): int => (int)round((float)($r[$a] ?? 0) * 100);
        if ($kr('indirim_tutari2') || $kr('indirim_tutari3') || $kr('rusum_tutari')) $ek = true;
        $tutar[$n] = [$kr('burut_tutar') - $kr('indirim_tutari1') - $kr('indirim_tutari2') - $kr('indirim_tutari3') + $kr('rusum_tutari'), $kr('kdv_tutari')];
    }
    $ic = $ek ? ['tutar' => $tutar] : [];
    // Numarası bizim serimizden gelen türde (satış, alış iadesi) yazılan numara olduğu gibi kalır; kutu boşsa seriden verilir.
    if ((fatura_tur_bilgi($tur)['duzenleyen'] ?? '') === 'biz' && (string)$b['belge_no'] !== '') $ic['fatura_no'] = (string)$b['belge_no'];
    return [$g, $ic];
}

/** Yazılan birim → kartın birim anahtarı (KG → kg); tanınmayan aynen gider, denetimi çekirdek yapar. */
function fak_birim(string $b, ?array $kart): string
{
    foreach ($kart !== null ? array_filter([$kart['birim'], $kart['cevrim_birim']]) : array_keys(stok_birimler()) as $a) if (cari_fold((string)$a) === cari_fold($b)) return (string)$a;
    return $b;
}

/** Yeni fatura ($id = 0) ya da bizim belgenin düzeltilmesi. */
function fak_belge_kaydet(PDO $pdo, int $id, array $P, int $uid): array
{
    if (!fak_hazir($pdo)) return fatura_hata('Düzeltme tablosu kurulmamış; yöneticiye bildirin.', ['kod' => 'kurulum']);
    $eskiB = null; $hal = ['b' => [], 's' => [], 'kayit' => null];
    if ($id > 0) {
        $ik = trim((string)($P['istek_anahtari'] ?? ''));
        if ($ik !== '' && preg_match('/^[A-Za-z0-9_-]{1,40}$/', $ik) && ($var = fatura_istek_bul($pdo, $ik)) !== null) return ['ok' => true, 'hata' => null, 'id' => (int)$var['id'], 'belge_no' => (string)$var['belge_no'], 'fatura_no' => $var['fatura_no'], 'tekrar' => true];
        $eskiB = fatura_oku($pdo, $id);
        if ($eskiB === null || fatura_tur_bilgi((string)$eskiB['tur'])['sinif'] !== fik_sinif() || !fatura_gorunur($eskiB)) return fatura_hata(fik_metin('Bu fatura bulunamadı.'));
        if (($n = fak_belge_engel($pdo, $eskiB)) !== null) return fatura_hata($n, ['kod' => 'bagli_belge']);
        $hal = fak_belge_hal($pdo, $eskiB);
        if (!hash_equals($hal['damga'], (string)($P['damga'] ?? ''))) return fatura_hata(fik_metin(FAK_ARADA_DEGISTI), ['kod' => 'degisti']);
    }
    $c = fak_coz($pdo, $P, ['b' => $hal['b'], 's' => $hal['s'], 'nak_ad' => fak_nak_ad($pdo, $hal['b']['nakliyatci'] ?? null)], true);
    if ($c['h'] || $c['sh']) return fak_form_hatasi($c);
    [$g, $ic] = fak_belge_girdi($pdo, $c, $P, $eskiB);
    if (isset($ic['tutar']) && !empty($g['tevkifat_id'])) return fatura_hata('Tevkifatlı faturada 2. ve 3. indirim ile rüsum girilemez.');
    $satirNo = array_column($c['s'], '_i');
    foreach ($c['s'] as $i => $r) unset($c['s'][$i]['_i'], $c['s'][$i]['kaynak']);
    // Bizde kolonu olan alanlar fatura_belgeler'de durur; tabloya yalnız kalanı yazılır.
    $icerik = ['b' => array_diff_key($c['b'], ['cari_ref' => 1, 'depo_ref' => 1, 'aciklama' => 1, 'iade' => 1, 'tarih' => 1] + (fik('sevk') ? ['sevk_adresi' => 1, 'brut_kg' => 1, 'net_kg' => 1, 'kap_adedi' => 1] : [])), 's' => array_map(static fn(array $r): array => array_diff_key($r, ['kart_id' => 1, 'urun_metin' => 1]), $c['s'])];
    $ilkS = null;
    $pdo->beginTransaction();
    try {
        if ($eskiB !== null) {
            $s = fatura_iptal($pdo, $id, STOK_FIS_DUZELTILDI, $uid);
            if (empty($s['ok'])) throw new DomainException('', 1);
        }
        $s = $ilkS = fatura_kaydet($pdo, $g, $uid, $ic);
        if (empty($s['ok'])) throw new DomainException('', 1);
        $yeni = (int)$s['id'];
        if (empty($s['tekrar'])) {
            if ((string)$icerik['b']['belge_no'] === '') $icerik['b']['belge_no'] = (string)($s['fatura_no'] ?? '');
            $simdi = date('Y-m-d H:i:s');
            $pdo->prepare('INSERT INTO ' . fik('kayit') . ' (belge_id, onceki_id, durum, icerik, surum, created_by, created_at, updated_by, updated_at) VALUES (?, ?, ?, ?, 1, ?, ?, ?, ?)')
                ->execute([$yeni, $eskiB !== null ? $id : null, $eskiB !== null ? 'duzeltildi' : 'eklendi', json_encode($icerik, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $uid, $simdi, $uid, $simdi]);
            // Bağlı faturada bağ yeni sürüme geçer; eşitleme kapalı olduğu için (fak_belge_engel) kuyruğa hiçbir şey girmez.
            if ($eskiB !== null && fik('modul') !== null && function_exists('sebo_sg_hazir') && sebo_sg_hazir($pdo, fik('modul')) && ($bag = sebo_sg_bag($pdo, fik('modul'), $id)) !== null) sebo_sg_bag_yaz($pdo, fik('modul'), (int)$bag['id'], ['fis_id' => $yeni, 'durum' => 'farkli', 'icerik' => '']);
        }
        $pdo->commit();
    } catch (DomainException $e) {
        $pdo->rollBack();
        // Çekirdeğin satır numarası → ekrandaki satır; alan adları → formdaki adlar.
        $sh = []; $h = [];
        $sad = ['kart_id' => 'urun', 'urun_adi' => 'urun', 'birim_fiyat' => 'fiyat', 'iskonto' => 'isk1', 'kdv_orani' => 'kdv_oran', 'kaynak_satir_id' => 'urun', 'satir_brut_kg' => 'brut_kg', 'satir_net_kg' => 'net_kg', 'satir_kap' => 'kap_adedi', 'satir_aciklama' => 'aciklama'];
        foreach ($s['satir_hatalari'] ?? [] as $i => $l) foreach ((array)$l as $a => $m) $sh[$satirNo[(int)$i] ?? (int)$i][$sad[$a] ?? $a] = $m;
        $bad = ['cari_id' => 'cari_ara', 'vade_tarihi' => 'vade', 'fatura_no' => 'belge_no', 'seri_id' => 'belge_no', 'kur' => 'doviz_kuru', 'sofor_adi' => 'sofor'];
        foreach ($s['alanlar'] ?? [] as $a => $m) $h[$bad[$a] ?? $a] = $m;
        return ['alanlar' => $h, 'satir_hatalari' => $sh] + $s;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    if ($eskiB !== null && empty($s['tekrar'])) audit_log_event('update', 'fatura', $yeni, ['id' => $id, 'belge_no' => $eskiB['belge_no'], 'fatura_no' => $eskiB['fatura_no'], 'genel_toplam' => $eskiB['genel_toplam']], ['belge_no' => $s['belge_no'], 'fatura_no' => $s['fatura_no'], 'toplam' => $c['b']['fatura_toplami']]);
    return $s;
}

/** İptal edilmiş bizim belgeyi listeden kaldırır (ikinci silme; kayıt durur). */
function fak_belge_sil(PDO $pdo, int $id, int $uid): array
{
    if (!fak_hazir($pdo)) return fatura_hata('Düzeltme tablosu kurulmamış; yöneticiye bildirin.', ['kod' => 'kurulum']);
    $b = fatura_ham($pdo, $id);
    if ($b === null || fatura_tur_bilgi((string)$b['tur'])['sinif'] !== fik_sinif() || !fatura_gorunur($b)) return fatura_hata(fik_metin('Bu fatura bulunamadı.'));
    if ($b['durum'] !== 'iptal') return fatura_hata(fik_metin('Önce faturayı iptal edin.'));
    $simdi = date('Y-m-d H:i:s');
    $st = $pdo->prepare('UPDATE ' . fik('kayit') . " SET durum = 'silindi', surum = surum + 1, updated_by = ?, updated_at = ? WHERE belge_id = ?");
    $st->execute([$uid, $simdi, $id]);
    if ($st->rowCount() === 0) $pdo->prepare('INSERT INTO ' . fik('kayit') . " (belge_id, durum, icerik, surum, created_by, created_at, updated_by, updated_at) VALUES (?, 'silindi', '{}', 1, ?, ?, ?, ?)")->execute([$id, $uid, $simdi, $uid, $simdi]);
    audit_log_event('delete', 'fatura', $id, ['belge_no' => $b['belge_no'], 'fatura_no' => $b['fatura_no']], ['liste' => 'kaldırıldı']);
    return ['ok' => true, 'hata' => null, 'id' => $id, 'belge_no' => (string)$b['belge_no'], 'durum' => 'silindi'];
}

/** Bizim belgede Sil: geçerliyse iptal (cari / stok geri alınır), iptalse listeden kaldırma. */
function fak_belge_silme(PDO $pdo, int $id, string $damga, int $uid): array
{
    $b = fatura_ham($pdo, $id);
    if ($b === null || fatura_tur_bilgi((string)$b['tur'])['sinif'] !== fik_sinif() || !fatura_gorunur($b)) return fatura_hata(fik_metin('Bu fatura bulunamadı.'));
    if (!hash_equals(fak_belge_damga($b, fak_belge_kayitlari($pdo, [$id])[$id] ?? null), $damga)) return fatura_hata(fik_metin(FAK_ARADA_DEGISTI), ['kod' => 'degisti']);
    if ($b['durum'] === 'iptal') return fak_belge_sil($pdo, $id, $uid);
    // Eşitleme açıkken iptal karşı tarafa yazılırdı; bu ekran hiçbir şey göndermez.
    if (fik('modul') !== null && sebo_sg_hazir($pdo, fik('modul')) && sebo_sg_bag($pdo, fik('modul'), $id) !== null && sebo_sg_acik($pdo, fik('modul')) !== null) return fatura_hata('Eşitleme açıkken bağlı fatura buradan silinemez.');
    $s = (fik('modul') !== null ? sebo_sg_iptal($pdo, $id, 'SİLİNDİ', $uid, 'fatura') : null) ?? fatura_iptal($pdo, $id, 'SİLİNDİ', $uid);
    if (!empty($s['mesaj'])) $s['uyari'] = $s['mesaj'];
    return $s + ['durum' => 'iptal'];
}
