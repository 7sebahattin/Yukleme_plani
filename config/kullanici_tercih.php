<?php
// =========================================================
// config/kullanici_tercih.php — Kullanıcıya özel arayüz tercihleri (v537)
//
// Sütun genişliği/sırası gibi tercihler KULLANICI BAZINDA sunucuda saklanır (hangi cihazdan girilirse aynı gelir).
// Şema: kullanici_tercihleri(user_id, anahtar, deger JSON) — YALNIZ migrate.php "Kullanıcı Tercihleri" kartından kurulur
// (CREATE TABLE IF NOT EXISTS); tablo yoksa sayfalar tarayıcıya (localStorage) düşer, hiçbir şey bozulmaz.
// Anahtarlar beyaz listededir; her anahtarın değeri kendi doğrulayıcısından geçer (kt_dogrula).
// =========================================================
declare(strict_types=1);

const KT_DEGER_MAX_BAYT = 4000;

function kt_ddl(): string
{
    return "CREATE TABLE IF NOT EXISTS `kullanici_tercihleri` (
  `user_id`    INT          NOT NULL,
  `anahtar`    VARCHAR(80)  NOT NULL,
  `deger`      TEXT         NOT NULL,
  `updated_at` DATETIME     NOT NULL,
  PRIMARY KEY (`user_id`, `anahtar`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
}

function kt_hazir(PDO $pdo): bool
{
    try { $pdo->query('SELECT 1 FROM `kullanici_tercihleri` LIMIT 0'); return true; }
    catch (PDOException $e) { return false; }
}

/** Yalnız migrate.php kartından çağrılır. @return list<array{tablo:string,durum:string,mesaj:string}> */
function kt_migrate(PDO $pdo): array
{
    if (kt_hazir($pdo)) return [['tablo' => 'kullanici_tercihleri', 'durum' => 'var', 'mesaj' => 'Tablo zaten mevcut.']];
    try {
        $pdo->exec(kt_ddl());
        return [['tablo' => 'kullanici_tercihleri', 'durum' => 'olusturuldu', 'mesaj' => 'Tablo oluşturuldu.']];
    } catch (PDOException $e) {
        error_log('[kt_migrate] ' . $e->getMessage());
        return [['tablo' => 'kullanici_tercihleri', 'durum' => 'hata', 'mesaj' => 'Tablo oluşturulamadı (ayrıntı sunucu günlüğünde).']];
    }
}

/** Tablo tercihi (genişlik/sıra/gizli) doğrulayıcısı: yalnız verilen sütun adları kabul edilir. */
function kt_tablo_temizle(mixed $deger, array $kolonlar): ?array
{
    if (!is_array($deger)) return null;
    $out = ['genislik' => [], 'sira' => [], 'gizli' => []];
    foreach ((array)($deger['genislik'] ?? []) as $k => $w) {
        if (in_array($k, $kolonlar, true) && is_numeric($w)) $out['genislik'][$k] = max(30, min(1200, (int)round((float)$w)));
    }
    foreach ((array)($deger['sira'] ?? []) as $k) {
        if (is_string($k) && in_array($k, $kolonlar, true) && !in_array($k, $out['sira'], true)) $out['sira'][] = $k;
    }
    foreach ((array)($deger['gizli'] ?? []) as $k) {
        if (is_string($k) && in_array($k, $kolonlar, true) && !in_array($k, $out['gizli'], true)) $out['gizli'][] = $k;
    }
    if (count($out['gizli']) >= count($kolonlar)) $out['gizli'] = [];   // en az bir sütun görünür kalır
    return $out;
}

function kt_sayfa_adresi_mi(mixed $x): bool
{
    return is_string($x) && strlen($x) <= 60 && preg_match('#^(?:[a-z0-9_]+/)?[a-z0-9_]+\.php$#D', $x) === 1;
}

/** Anahtar → doğrulayıcı. Değer geçerliyse temizlenmiş dizi, değilse null. */
function kt_dogrula(string $anahtar, mixed $deger): ?array
{
    if ($anahtar === 'palet_fisleri.tablo') {
        return kt_tablo_temizle($deger, ['belge_no', 'parti_no', 'palet_adi', 'firma', 'kasa_adi', 'kasa_adeti', 'brut_kg', 'dara_kg', 'net_kg', 'mustahsil_ad', 'aciklama1', 'aciklama2', 'tarih', 'islem', 'islem_zaman', 'kullanici', 'sube',
            'sebo_belge_no', 'sebo_ref', 'plt_dara', 'urun', 'amb_dara', 'trn_sube', 'yukleme_ref']);   // v674: SEBO sütunları
    }
    if ($anahtar === 'kantar.tablo') {
        return kt_tablo_temizle($deger, ['fis_no', 'tarih', 'plaka', 'sofor', 'firma', 'malin', 'mal_sahibi', 'mustahsil', 'bahce', 'geldigi', 'depo', 'palet', 'palet_cinsi', 'kasa', 'kasa_cinsi', 't1', 't2', 'brut', 'dara', 'net', 'aciklama', 'islem', 'islem_yapan', 'islem_zaman']);
    }
    if ($anahtar === 'records.tablo.v3') {   // v680: yeni sütun düzeni; v677'den kalan 'records.tablo' sırası/gizlileri yeni tabloyu karıştırmasın
        return kt_tablo_temizle($deger, ['belge_no', 'sebo_ref', 'tarih', 'parti_no', 'firma', 'nakliyeci', 'plaka', 'dorse', 'sofor', 'sofor_tel', 'urun', 'palet', 'adet', 'brut', 'dara', 'net',
            'depo', 'ftr_ref', 'bek_ref', 'doviz', 'aciklama', 'aciklama2', 'notlar', 'islem', 'islem_zaman', 'kullanici', 'sube', 'sebo']);   // v680: config/yukleme_plani_liste.php ypl_kolonlar
    }
    if ($anahtar === 'ihracat_maliyet.tablo') {
        return kt_tablo_temizle($deger, ['tarih', 'belge_no', 'cari', 'fatura_no', 'net', 'tutar', 'doviz', 'tl_tutar', 'maliyet', 'kz',
            'palet', 'adet', 'fire', 'takip_no', 'gonderici', 'cikis_teslim', 'avans', 'aciklama', 'sebo_ref']);
    }
    if ($anahtar === 'ihracat_maliyet.taslak') {
        return kt_tablo_temizle($deger, ['tarih', 'yukleme', 'cari', 'net', 'tutar', 'maliyet', 'kz', 'durum']);
    }
    if ($anahtar === 'ihracat_maliyet.yukleme') {
        return kt_tablo_temizle($deger, ['tarih', 'belge_no', 'cari', 'sofor', 'plaka', 'depo', 'palet', 'adet', 'darali', 'dara', 'safi', 'islem',
            'aciklama', 'sebo_ref', 'parti_no', 'nakliyeci', 'sube', 'kullanici']);
    }
    if ($anahtar === 'alis_faturalari.tablo' || $anahtar === 'satis_faturalari.tablo') {   // v756: config/fatura_alis_liste.php fal_kolonlar
        return kt_tablo_temizle($deger, ['tarih', 'seri', 'belge_no', 'sayfa', 'fatura_tipi', 'e_durum', 'iade', 'cari_kod', 'cari_unvan', 'fatura_toplami', 'odenecek', 'brut', 'indirim', 'matrah', 'rusum', 'kdv', 'kdv_tev', 'net', 'navlun',
            'sigorta', 'belge_odemesi', 'toplam_odeme', 'nakit', 'pos', 'banka', 'kalan', 'cari_sube', 'e_profil', 'e_belgetipi', 'plasiyer', 'muh_fis', 'ihracat', 'ref', 'vade', 'sube', 'islem', 'kullanici', 'zaman']);
    }
    if ($anahtar === 'sevk_irsaliyeleri.tablo') {   // aynı ekranın irsaliye kolonları (fal_kolonlar)
        return kt_tablo_temizle($deger, ['tarih', 'seri', 'belge_no', 'fatura_durum', 'cari_kod', 'cari_unvan', 'sevk_adresi', 'plaka', 'sofor', 'miktar', 'faturalanan', 'kalan_miktar', 'brut_kg', 'net_kg', 'kap_adedi',
            'net', 'brut', 'indirim', 'matrah', 'kdv', 'navlun', 'sigorta', 'cari_sube', 'plasiyer', 'aciklama', 'sube', 'islem', 'kullanici', 'zaman']);
    }
    if ($anahtar === 'stok_giris_fisleri.tablo') {   // config/stok_giris_liste.php sgl_kolonlar
        return kt_tablo_temizle($deger, ['zaman', 'belge_no', 'cari_unvan', 'islem', 'tarih', 'kullanici', 'cari_kod', 'fatura_toplami', 'odenecek', 'brut', 'indirim', 'matrah', 'kdv', 'net', 'kalan',
            'ref', 'vade', 'sube', 'aciklama', 'plaka', 'irsaliye_no', 'irsaliye_tarihi', 'neden', 'depo', 'seri', 'sayfa', 'fatura_tipi', 'iade', 'rusum', 'kdv_tev', 'navlun', 'sigorta',
            'belge_odemesi', 'toplam_odeme', 'cari_sube', 'plasiyer', 'muh_fis', 'teslim_yeri']);
    }
    if ($anahtar === 'cari_kartlari.tablo') {   // v781: config/cari_kart_liste.php ckl_kolonlar (27 SEBO + 1 bakiye)
        return kt_tablo_temizle($deger, ['kod', 'unvan', 'tip', 'ftr_tipi', 'grup', 'ozel_kod1', 'ozel_kod2', 'gsm', 'tel1', 'tel2', 'whatsapp', 'faks', 'vtck', 'il', 'ilce', 'ref', 'sinif', 'sube', 'p', 'kisa_kod', 'doviz', 'eposta', 'm', 'x', 'islem', 'kullanici', 'zaman', 'bakiye']);
    }
    if ($anahtar === 'ana_sayfa.favori') {   // v746: 6 favori yuvası ('' = boş); sayfanın menüde olması çizimde/uçta denetlenir
        if (!is_array($deger)) return null;
        $out = [];
        foreach (array_slice(array_values($deger), 0, 6) as $x) $out[] = kt_sayfa_adresi_mi($x) && !in_array($x, $out, true) ? $x : '';
        return array_pad($out, 6, '');
    }
    if ($anahtar === 'ana_sayfa.duzen') {    // v748: sütun sayısı => sütunlar => küme slug'ları (elle taşınan başlıklar)
        if (!is_array($deger)) return null;
        $out = [];
        foreach ($deger as $n => $sutunlar) {
            if (!is_int($n) || $n < 1 || $n > 6 || !is_array($sutunlar) || count($sutunlar) !== $n) continue;
            $gor = []; $d = [];
            foreach (array_values($sutunlar) as $i => $s) {
                $d[$i] = [];
                foreach (is_array($s) ? $s : [] as $x) {
                    if (!is_string($x) || preg_match('/^[a-z0-9_]{1,30}$/D', $x) !== 1 || isset($gor[$x]) || count($gor) >= 20) continue;
                    $gor[$x] = true; $d[$i][] = $x;
                }
            }
            if ($gor) $out[$n] = $d;
        }
        return $out;
    }
    if ($anahtar === 'ana_sayfa.sayac') {    // v746: sayfa => açılma sayısı
        if (!is_array($deger)) return null;
        $out = [];
        foreach ($deger as $k => $n) if (kt_sayfa_adresi_mi($k) && is_numeric($n) && (int)$n > 0) $out[$k] = min(100000, (int)$n);
        arsort($out);
        return array_slice($out, 0, 90, true);   // KT_DEGER_MAX_BAYT içinde kalsın
    }
    return null;
}

function kt_oku(PDO $pdo, int $uid, string $anahtar): ?array
{
    if ($uid <= 0 || !kt_hazir($pdo)) return null;
    try {
        $st = $pdo->prepare('SELECT deger FROM kullanici_tercihleri WHERE user_id = ? AND anahtar = ?');
        $st->execute([$uid, $anahtar]);
        $ham = $st->fetchColumn();
        if ($ham === false) return null;
        $j = json_decode((string)$ham, true);
        return kt_dogrula($anahtar, $j);
    } catch (PDOException $e) {
        return null;
    }
}

/**
 * v722: kayıtlı tablo tercihini sayfada VAR OLAN sütunlara uygular (assets/palet-fisleri.js siraUygula/gizli ile aynı kural).
 * Kayıtlı sıra önce gelir, sonradan eklenen sütunlar sona varsayılan sırasıyla konur; hepsi gizliyse hiçbiri gizlenmez.
 * v764: $yanina = true → kayıtta olmayan sütun varsayılan solundaki sütunun hemen sağına girer (assets/records-liste.js siraUygula ile aynı kural).
 * @param list<string> $mevcut @return array{sira:list<string>,gizli:list<string>,genislik:array<string,int>}
 */
function kt_tablo_duzen(array $mevcut, ?array $tercih, bool $yanina = false): array
{
    $sira = array_values(array_intersect($tercih['sira'] ?? [], $mevcut));
    if ($yanina) foreach (array_values($mevcut) as $i => $c) {
        if (in_array($c, $sira, true)) continue;
        array_splice($sira, $i === 0 ? 0 : (int)array_search($mevcut[$i - 1], $sira, true) + 1, 0, [$c]);
    }
    $gizli = array_values(array_intersect($tercih['gizli'] ?? [], $mevcut));
    return [
        'sira'     => array_merge($sira, array_values(array_diff($mevcut, $sira))),
        'gizli'    => count($gizli) >= count($mevcut) ? [] : $gizli,
        'genislik' => array_intersect_key($tercih['genislik'] ?? [], array_flip($mevcut)),
    ];
}

/**
 * v722: hazır tablo satırlarının hücrelerini (<td|th data-col="…">) verilen sıraya dizer; hücrelerin kendisi değişmez.
 * Tek bir satır bile beklenen sütunlara uymazsa null döner (başlık ile gövde kaymasın diye çağıran hiçbirini değiştirmez).
 * @param list<string> $mevcut HTML'deki sıra @param list<string> $sira istenen sıra
 */
function kt_satir_sirala(string $html, string $etiket, array $mevcut, array $sira): ?string
{
    if ($sira === $mevcut) return $html;
    $satirlar = explode('</tr>', $html);
    $son = array_pop($satirlar);
    $n = count($mevcut);
    foreach ($satirlar as $i => $satir) {
        $bas = strpos($satir, '<' . $etiket);
        if ($bas === false) return null;
        $parca = explode('</' . $etiket . '>', substr($satir, $bas));
        $kuyruk = array_pop($parca);
        if (count($parca) !== $n) return null;
        $hucre = [];
        foreach ($parca as $j => $h) {
            $h = ltrim($h);
            if (!str_starts_with($h, '<' . $etiket) || !str_contains(substr($h, 0, (int)strpos($h, '>')), ' data-col="' . $mevcut[$j] . '"')) return null;
            $hucre[$mevcut[$j]] = $h . '</' . $etiket . '>';
        }
        $yeni = '';
        foreach ($sira as $c) { if (!isset($hucre[$c])) return null; $yeni .= $hucre[$c]; }
        $satirlar[$i] = substr($satir, 0, $bas) . $yeni . $kuyruk;
    }
    return implode('</tr>', $satirlar) . ($satirlar ? '</tr>' : '') . $son;
}

/**
 * v722: sütun genişliklerini satırlar okunmadan önce ayarlayan betik; </thead> etiketinin hemen ardına basılır.
 * Kayıtlı genişlik aynen, kaydı olmayan sütun varsayılanla ve boş alanı dolduracak ölçekte gelir (JS'teki varsayilanGenislikler/genislikUygula aynası).
 * v756: $ortam verilirse (ör. "(min-width: 768px)") yalnız o ekranda uygulanır; telefonda liste kart kalır.
 * v764: $sabit verilirse (ör. "_detay") o sütun hep varsayılan genişliğindedir ve boş alan paylaştırılırken ölçeğe girmez.
 */
function kt_genislik_betigi(string $tabloId, array $duzen, array $varsayilan, string $ortam = '', string $sabit = ''): string
{
    $sg = $sabit !== '' ? (int)($varsayilan[$sabit] ?? 0) : 0;
    if ($sg > 0) $duzen['genislik'][$sabit] = $sg;
    $j = static fn(array $d): string => (string)json_encode((object)$d, JSON_HEX_TAG | JSON_HEX_AMP);
    return "<script>(function(t,g,v,z){if(!t" . ($ortam !== '' ? "||!matchMedia('" . $ortam . "').matches" : '') . ")return;try{var a=Array.from(t.tHead.rows[0].children).filter(function(h){return !z[h.dataset.col];}),s=0,n=0;"
        . "a.forEach(function(h){s+=v[h.dataset.col]||120;});"
        . 'var o=Math.max(1,(t.parentNode.clientWidth-' . (24 + $sg) . ')/' . ($sg > 0 ? "(s-$sg)" : 's') . ');'
        . "a.forEach(function(h){var c=h.dataset.col,w=g[c]||Math.round((v[c]||120)*o);h.style.width=h.style.minWidth=h.style.maxWidth=w+'px';n+=w;});"
        . "t.style.width=n+'px';}catch(e){}})(document.getElementById('" . preg_replace('/[^A-Za-z0-9_-]/', '', $tabloId) . "'),"
        . $j($duzen['genislik']) . ',' . $j($varsayilan) . ',' . $j(array_fill_keys($duzen['gizli'], 1)) . ');</script>';
}

/** Kayıtlı tercihi siler (varsayılana döner). Yalnız beyaz listedeki anahtarlar. @return bool başarılı mı (kayıt yoksa da true) */
function kt_sil(PDO $pdo, int $uid, string $anahtar): bool
{
    if ($uid <= 0 || !kt_hazir($pdo) || kt_dogrula($anahtar, []) === null) return false;
    try {
        $pdo->prepare('DELETE FROM kullanici_tercihleri WHERE user_id = ? AND anahtar = ?')->execute([$uid, $anahtar]);
        return true;
    } catch (PDOException $e) {
        error_log('[kt_sil] ' . $e->getMessage());
        return false;
    }
}

/** @return bool başarılı mı */
function kt_yaz(PDO $pdo, int $uid, string $anahtar, mixed $deger): bool
{
    if ($uid <= 0 || !kt_hazir($pdo)) return false;
    $temiz = kt_dogrula($anahtar, $deger);
    if ($temiz === null) return false;
    $json = json_encode($temiz, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false || strlen($json) > KT_DEGER_MAX_BAYT) return false;
    $simdi = date('Y-m-d H:i:s');
    try {
        $g = $pdo->prepare('UPDATE kullanici_tercihleri SET deger = ?, updated_at = ? WHERE user_id = ? AND anahtar = ?');
        $g->execute([$json, $simdi, $uid, $anahtar]);
        if ($g->rowCount() === 0) {
            $var = $pdo->prepare('SELECT 1 FROM kullanici_tercihleri WHERE user_id = ? AND anahtar = ?');
            $var->execute([$uid, $anahtar]);
            if ($var->fetchColumn() === false) {
                $pdo->prepare('INSERT INTO kullanici_tercihleri (user_id, anahtar, deger, updated_at) VALUES (?, ?, ?, ?)')->execute([$uid, $anahtar, $json, $simdi]);
            }
        }
        return true;
    } catch (PDOException $e) {
        error_log('[kt_yaz] ' . $e->getMessage());
        return false;
    }
}
