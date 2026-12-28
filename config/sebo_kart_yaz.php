<?php
// =========================================================
// config/sebo_kart_yaz.php — Cari ve stok kartlarının SEBO ile iki yönlü eşitlenmesi (v710; ajan 1.19.0; include-only)
//
// Bizden SEBO'ya: Cari / Stok Kartları'nda (ve Hızlı ekle'de) kaydedilen kart → yalnız DEĞİŞEN alanlar sebo_duzeltmeler + sebo_sync_jobs işi olur
//   (modül kart_cari · kart_stok · kart_ambalaj · kart_palet) → ajan SEBO kartını kilitleyip yazar (SeboKartYazici). Yeni kartta SEBO kartı da açılır:
//   kod SEBO'nun kendi sayacından, SEBO REF'i gelince kart kendiliğinden eşlenir. SEBO'da aynı kart zaten varsa yenisi açılmaz, ona eşlenir.
// SEBO'dan bize: eşli SEBO kartında değişen alan, bizdeki değer SEBO'nun ESKİ değeriyse (ya da boşsa) bizim karta işlenir (sebo_kart_gelen).
//   İki tarafta da değişmişse dokunulmaz. Eşlemesi olmayan SEBO kartı burada AÇILMAZ (SEBO Eşleme'deki onaylı akış, sahip kararı 2026-12-21).
// Kilitler: yönetici anahtarları `duzeltme_acik` + `kart_oto` (VARSAYILAN KAPALI) + hedef veritabanı adı · bizden yazma için içerik izni ui.sebo.kart
//   (VARSAYILAN KAPALI) + SEBO kullanıcı eşlemesi. Bizim karta yalnız modülün kendi çekirdeği yazar (cari_kart_kaydet / stok_kart_kaydet).
// Toplu aktarımlar (Logo) ve SEBO'dan otomatik açılan kartlar bu kancadan geçmez. Audit'e alan ADLARI yazılır, değer yazılmaz.
// Test: php scripts/sebo_kart_smoke.php (gerçek ajan + sentetik Firebird)
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

require_once __DIR__ . '/sebo_duzeltme_core.php';
require_once __DIR__ . '/sebo_oto_esleme.php';

const SEBO_KART_ASGARI_AJAN = '1.19.0';

/** Bizim cari tipi → SEBO cari tipi (CARITIP: 1 müşteri · 2 üretici · 3 diğer · 4 satıcı · 7 personel). Bilinmeyen tip = diğer. */
const SEBO_KART_CARI_TIP = ['musteri' => 1, 'ikisi' => 1, 'mustahsil' => 2, 'tedarikci' => 4, 'personel' => 7];

/** Bizim ana birim → SEBO birimi (BIRIMLER: 1 ADET · 2 KG · 3 MT). Diğer birimlerin SEBO karşılığı yok. */
const SEBO_KART_BIRIM = ['adet' => 1, 'kg' => 2, 'm' => 3];

/** İçerik izni (yönetici her zaman; diğer rollerde VARSAYILAN KAPALI). */
function sebo_kart_can(): bool
{
    return function_exists('icerik_can') && icerik_can('sebo.kart');
}

/** Kart eşitlemesi açık mı? (tablolar + iki yönetici anahtarı + hedef veritabanı) */
function sebo_kart_acik(PDO $pdo): bool
{
    if (!sebo_duzeltme_hazir($pdo)) return false;
    $a = sebo_gonderim_ayar($pdo);
    return $a['kart_oto'] === '1' && $a['duzeltme_acik'] === '1' && $a['hedef_db'] !== '';
}

/** Kartın SEBO türü: cari · stok (ürün) · ambalaj (kasa) · palet; null = SEBO'da karşılığı olmayan kart. */
function sebo_kart_tur(PDO $pdo, string $modul, array $kart): ?string
{
    if ($modul === 'cari') return 'cari';
    if (($kart['tip'] ?? '') === 'urun') return 'stok';
    if (empty($kart['ambalaj_tip_id'])) return null;
    $st = $pdo->prepare("SELECT kod FROM stok_tanimlar WHERE id = ? AND tur = 'ambalaj_tip'");
    $st->execute([(int)$kart['ambalaj_tip_id']]);
    return ['kasa' => 'ambalaj', 'palet' => 'palet'][(string)$st->fetchColumn()] ?? null;
}

/** @return array<string,mixed>|null */
function sebo_kart_yerel(PDO $pdo, string $modul, int $id): ?array
{
    if ($id <= 0) return null;
    sebo_oto_cekirdekleri_yukle();
    return $modul === 'cari' ? cari_kart_oku($pdo, $id) : stok_kart_oku($pdo, $id);
}

/** Adres (bizde tek alan) → SEBO'nun iki 80 karakterlik satırı; sığmayan kısım ikinci satırda kalır ve uzunluk denetiminde söylenir. @return array{0:string,1:string} */
function sebo_kart_adres_bol(string $adres): array
{
    $s = trim(preg_replace('/\s+/u', ' ', $adres) ?? '');
    if (mb_strlen($s) <= 80) return [$s, ''];
    $k = mb_strrpos(mb_substr($s, 0, 81), ' ');
    $k = $k === false || $k < 40 ? 80 : $k;
    return [trim(mb_substr($s, 0, $k)), trim(mb_substr($s, $k))];
}

/** Bizim kartın SEBO'daki karşılığı: alan → değer (SEBO_DUZELTME_TANIM alanları; birim_ref null = SEBO'da yok). @return array<string,string|int|null> */
function sebo_kart_hedef(string $tur, array $k): array
{
    $m = static fn(string $a): string => trim((string)($k[$a] ?? ''));
    $pasif = (int)($k['aktif'] ?? 1) === 1 ? '0' : '1';
    if ($tur === 'cari') {
        $tel = $m('telefon');
        if (mb_strlen($tel) > 15) $tel = preg_replace('/[^0-9+]/', '', $tel) ?? '';
        [$a1, $a2] = sebo_kart_adres_bol($m('adres'));
        return ['unvan' => $m('unvan'), 'vtck' => $m('vergi_no') !== '' ? $m('vergi_no') : $m('tckn'), 'vergi_dairesi' => $m('vergi_dairesi'), 'gsm' => $tel,
                'e_posta' => $m('eposta'), 'adres1' => $a1, 'adres2' => $a2, 'pasif' => $pasif];
    }
    if ($tur === 'stok') {
        return ['adi' => $m('ad'), 'yabanci_adi' => $m('ingilizce_ad'), 'gtip' => $m('gtip'), 'kdv' => (string)(int)($k['kdv_orani'] ?? 0),
                'birim_ref' => SEBO_KART_BIRIM[$m('ana_birim')] ?? null, 'pasif' => $pasif];
    }
    return ['adi' => $m('ad'), 'agirlik' => number_format((float)($k['birim_dara_kg'] ?? 0), 2, '.', ''), 'yabanci_adi' => $m('ingilizce_ad'), 'pasif' => $pasif];
}

/** SEBO aynasındaki kart (sebo_kartlar satırı) → alan → değer; null = köprü bu alanı henüz okumadı. @return array<string,string|int|null> */
function sebo_kart_ayna(string $tur, array $r): array
{
    $ek = json_decode((string)($r['ek'] ?? ''), true) ?: [];
    $tam = ($ek['tam'] ?? '') === '1';
    $o = [];
    foreach (SEBO_DUZELTME_TANIM['kart_' . $tur] as $alan => $t) {
        $v = match ($alan) {
            'unvan', 'adi' => (string)$r['ad'],
            'pasif'        => (string)(int)$r['pasif'],
            'agirlik'      => (string)($r['agirlik'] ?? '0'),
            default        => $tam ? ($ek[$alan] ?? '') : null,
        };
        $o[$alan] = $v === null ? null : sebo_duzeltme_normal('kart_' . $tur, $alan, $v);
    }
    return $o;
}

/** Yerel kartın birincil SEBO kartı (aynadaki satır) ya da null. @return array<string,mixed>|null */
function sebo_kart_bagli(PDO $pdo, string $tur, int $yerelId): ?array
{
    $st = $pdo->prepare('SELECT k.* FROM sebo_esleme e JOIN sebo_kartlar k ON k.tur = e.tur AND k.sebo_anahtar = e.sebo_anahtar WHERE e.tur = ? AND e.yerel_id = ? ORDER BY e.birincil DESC, e.id LIMIT 1');
    $st->execute([$tur, $yerelId]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

// ---------------------------------------------------------------------------
// Bizden SEBO'ya
// ---------------------------------------------------------------------------

/** Kaydetmeden ÖNCE çağrılır: kartın eski hâli (eşitleme kapalıysa ya da yeni kartsa null). */
function sebo_kart_once(PDO $pdo, string $modul, int $id): ?array
{
    try {
        return $id > 0 && sebo_kart_acik($pdo) ? sebo_kart_yerel($pdo, $modul, $id) : null;
    } catch (Throwable $e) {
        error_log('[sebo_kart] ' . $e->getMessage());
        return null;
    }
}

/**
 * Kaydettikten SONRA çağrılır: değişikliği SEBO kuyruğuna koyar ve ne olduğunu $s['uyari'] metnine ekler. Kart bizde zaten kaydedilmiştir;
 * SEBO tarafındaki bir sorun kaydı bozmaz, yalnız söylenir. @param array<string,mixed> $s çekirdeğin sonucu @return array<string,mixed>
 */
function sebo_kart_sonra(PDO $pdo, string $modul, array $s, ?array $once, int $uid): array
{
    if (empty($s['ok']) || (int)($s['id'] ?? 0) <= 0) return $s;
    try {
        if (!sebo_kart_acik($pdo)) return $s;
        $m = sebo_kart_isle($pdo, $modul, (int)$s['id'], $once, $uid);
    } catch (InvalidArgumentException $e) {
        $m = 'SEBO\'ya yazılmadı: ' . $e->getMessage();
    } catch (Throwable $e) {
        error_log('[sebo_kart] ' . $e->getMessage());
        $m = 'SEBO\'ya yazılmadı: sunucu hatası. Kartı yeniden kaydetmeyi deneyin.';
    }
    if ($m !== '') $s['uyari'] = trim((string)($s['uyari'] ?? '')) !== '' ? $s['uyari'] . ' · ' . $m : $m;
    return $s;
}

/** @return string kullanıcıya söylenecek sonuç ('' = SEBO'yu ilgilendirmeyen değişiklik) @throws InvalidArgumentException */
function sebo_kart_isle(PDO $pdo, string $modul, int $id, ?array $once, int $uid): string
{
    $kart = sebo_kart_yerel($pdo, $modul, $id);
    $tur = $kart !== null ? sebo_kart_tur($pdo, $modul, $kart) : null;
    if ($tur === null) return '';
    $m = 'kart_' . $tur;
    $bag = sebo_kart_bagli($pdo, $tur, $id);
    if ($bag === null) {
        // Eşi olmayan ESKİ kart kendiliğinden gönderilmez (kart ekranındaki "SEBO'da aç" ile gönderilir); yeni kart ve bekleyen yeni kart gider.
        if ($once !== null && !sebo_duzeltme_acik_satirlar($pdo, $m, [-$id])) return '';
        if (!sebo_kart_can()) return $once === null ? 'Kart SEBO\'da açılmadı: SEBO\'ya kart yazma izniniz yok.' : '';
        return sebo_kart_ac($pdo, $modul, $id, $uid);
    }
    $yeni = sebo_kart_hedef($tur, $kart);
    $eski = $once !== null ? sebo_kart_hedef($tur, $once) : [];
    $delta = array_keys(array_filter($yeni, static fn($v, string $a): bool => $v !== ($eski[$a] ?? null), ARRAY_FILTER_USE_BOTH));
    if (array_intersect($delta, ['adres1', 'adres2'])) $delta = array_unique([...$delta, 'adres1', 'adres2']);   // iki satır birlikte yazılır
    if (!$delta) return '';
    if (!sebo_kart_can()) return 'Değişiklik SEBO\'ya yazılmadı: SEBO\'ya kart yazma izniniz yok.';
    if ((int)$bag['silindi'] === 1) throw new InvalidArgumentException('kartın SEBO karşılığı silinmiş (SEBO Eşleme\'den yeniden eşleyin).');
    $ref = (int)$bag['sebo_ref'];
    $ayna = sebo_kart_ayna($tur, $bag);
    foreach (sebo_duzeltme_acik_satirlar($pdo, $m, [$ref]) as $r) foreach ($r['yuk']['degisen'] as $a => $v) $ayna[$a] = $v['yeni'];   // bekleyen değişikliğin üstüne
    $e = []; $y = [];
    foreach ($delta as $a) {
        if ($yeni[$a] === null) throw new InvalidArgumentException(SEBO_KART_ETIKET[$a] . ' SEBO\'da yok (kg, adet ya da m olmalı).');
        if ($ayna[$a] === null) throw new InvalidArgumentException('köprü programı ' . SEBO_KART_ASGARI_AJAN . ' ya da üstü olmalı (yönetici: SEBO Eşleme › Köprü).');
        $e[$a] = $ayna[$a]; $y[$a] = $yeni[$a];
    }
    return sebo_duzeltme_kaydet($pdo, $m, $ref, min($ref, SEBO_YAZMA_SINIR['belge_no_azami']), $e, $y, $uid, true) ? 'SEBO\'ya da yazılıyor.' : '';
}

/**
 * Eşi olmayan kart için SEBO kartı: SEBO'da aynı kart varsa ona eşlenir, yoksa yeni kart işi kuyruğa girer (bekleyen eski iş yenilenir).
 * @throws InvalidArgumentException kullanıcıya gösterilecek neden
 */
function sebo_kart_ac(PDO $pdo, string $modul, int $id, int $uid): string
{
    if (!sebo_kart_acik($pdo)) throw new InvalidArgumentException('kart eşitlemesi kapalı (yönetici: SEBO Gönderim › Ayarlar).');
    $kart = sebo_kart_yerel($pdo, $modul, $id);
    $tur = $kart !== null ? sebo_kart_tur($pdo, $modul, $kart) : null;
    if ($tur === null) throw new InvalidArgumentException('bu kart türünün SEBO karşılığı yok.');
    if (sebo_kart_bagli($pdo, $tur, $id) !== null) return 'Kart zaten SEBO ile eşli.';
    $h = sebo_kart_hedef($tur, $kart);
    if (array_key_exists('birim_ref', $h) && $h['birim_ref'] === null) throw new InvalidArgumentException('ana birim SEBO\'da yok (kg, adet ya da m olmalı).');
    if (($ayni = sebo_kart_ayni($pdo, $tur, $h)) !== null) {
        sebo_esleme_kaydet($pdo, $tur, $ayni, $id, false, 'AYNI KART SEBO\'DA VARDI', $uid);
        return 'SEBO\'da aynı kart vardı; ona eşlendi.';
    }
    $kul = sebo_gonderim_kullanici($pdo, $uid);
    if ($kul === null) throw new InvalidArgumentException('kullanıcınızın SEBO karşılığı yok (SEBO Eşleme › Kullanıcı sekmesinde eşleyin).');
    $m = 'kart_' . $tur;
    $degisen = [];
    foreach (SEBO_DUZELTME_TANIM[$m] as $alan => $t) {
        try {
            $degisen[$alan] = ['eski' => '', 'yeni' => sebo_duzeltme_deger($alan, $t, $h[$alan])];
        } catch (InvalidArgumentException) {
            throw new InvalidArgumentException(SEBO_KART_ETIKET[$alan] . ($t[0] === 'metin' ? ' en çok ' . ($alan === 'adres2' ? 160 : $t[1]) . ' karakter olabilir (SEBO sınırı).' : ' geçersiz.'));
        }
    }
    $yuk = sebo_duzeltme_yuk_dogrula($m, ['islem' => 'ekle', 'hedef_ref' => -$id, 'yerel_id' => $id, 'tip' => $tur === 'cari' ? (SEBO_KART_CARI_TIP[(string)$kart['tip']] ?? 3) : 0,
        'user_name' => $kul, 'degisen' => $degisen]);
    $simdi = date('Y-m-d H:i:s');
    $pdo->beginTransaction();
    try {
        $pdo->prepare('UPDATE sebo_gonderim_ayar SET deger = deger WHERE anahtar = ?')->execute(['duzeltme_acik']);   // aynı anda kaydedenler sıraya girsin
        foreach (sebo_duzeltme_acik_satirlar($pdo, $m, [-$id]) as $r) {
            $st = $pdo->prepare('UPDATE sebo_sync_jobs SET durum = ?, guncelleme = ? WHERE id = ? AND durum IN (?, ?)');
            $st->execute([SeboIsDurumu::IPTAL, $simdi, (int)$r['son_is_id'], SeboIsDurumu::KUYRUKTA, SeboIsDurumu::TEKRAR_DENE]);
            if ($st->rowCount() !== 1 || !sebo_gonderim_durum_yaz($pdo, (int)$r['id'], [(string)$r['durum'], SeboKayitDurumu::YEREL_TASLAK], ['son_mesaj' => 'Kartın yeni hâliyle değiştirildi.'], $m)) {
                $pdo->rollBack();
                return 'Kart şu an SEBO\'da açılıyor; son değişiklik kart açılınca yazılacak.';   // sebo_kart_sonuc
            }
        }
        if (sebo_kart_bagli($pdo, $tur, $id) !== null) { $pdo->commit(); return 'Kart zaten SEBO ile eşli.'; }
        $pdo->prepare('INSERT INTO sebo_duzeltmeler (modul, hedef_ref, durum, gonderim_no, gonderim_yuku, gonderen_id, gonderim_zamani, created_at) VALUES (?, ?, ?, 1, ?, ?, ?, ?)')
            ->execute([$m, -$id, SeboKayitDurumu::GONDERIM_BEKLIYOR, json_encode($yuk, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $uid ?: null, $simdi, $simdi]);
        $did = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO sebo_sync_jobs (yon, modul, yerel_id, idempotency, durum, deneme, isteyen_user_id, olusturma, guncelleme) VALUES (?, ?, ?, ?, ?, 0, ?, ?, ?)')
            ->execute([SeboYon::GONDERIM, $m, $did, sebo_idempotency_anahtari($m, $did, $yuk), SeboIsDurumu::KUYRUKTA, $uid ?: null, $simdi, $simdi]);
        $pdo->prepare('UPDATE sebo_duzeltmeler SET son_is_id = ? WHERE id = ?')->execute([(int)$pdo->lastInsertId(), $did]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    if (function_exists('audit_log_event')) audit_log_event('sebo_duzelt', 'sebo_duzeltme', $did, null, ['tur' => $m, 'islem' => 'ekle', 'yerel_id' => $id]);
    return 'SEBO\'da da açılıyor.';
}

/** SEBO'da bu kartın aynısı (aynı vergi no, yoksa aynı ad) → SEBO anahtarı; null = yok. @throws InvalidArgumentException belirsiz ya da başka karta bağlı */
function sebo_kart_ayni(PDO $pdo, string $tur, array $h): ?string
{
    $st = $pdo->prepare('SELECT k.*, e.yerel_id FROM sebo_kartlar k LEFT JOIN sebo_esleme e ON e.tur = k.tur AND e.sebo_anahtar = k.sebo_anahtar WHERE k.tur = ? AND k.silindi = 0');
    $st->execute([$tur]);
    $vtck = (string)($h['vtck'] ?? '');
    if (sebo_kart_vtck_ortak($vtck)) $vtck = '';
    $isim = sebo_fold((string)($h['unvan'] ?? $h['adi']));
    $no = []; $ad = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $v = $tur === 'cari' ? (string)(sebo_kart_ayna($tur, $r)['vtck'] ?? '') : '';
        if ($vtck !== '' && $v === $vtck) $no[] = $r;
        elseif (sebo_fold((string)$r['ad']) === $isim) {
            if ($vtck !== '' && !sebo_kart_vtck_ortak($v)) throw new InvalidArgumentException('SEBO\'da aynı ünvanla ama başka vergi no ile bir kart var (' . trim((string)$r['kod']) . '); önce hangisinin doğru olduğunu düzeltin.');
            $ad[] = $r;
        }
    }
    $bul = $no ?: $ad;
    if (!$bul) return null;
    if (count($bul) > 1) throw new InvalidArgumentException('SEBO\'da aynı ' . ($no ? 'vergi no' : 'ad') . ' ile ' . count($bul) . ' kart var; SEBO Eşleme\'den doğru olanı seçin.');
    if ((int)($bul[0]['yerel_id'] ?? 0) > 0) throw new InvalidArgumentException('SEBO\'da aynı ' . ($no ? 'vergi no' : 'ad') . ' ile bir kart var ve başka bir kartımıza eşli (' . trim((string)$bul[0]['kod'] . ' #' . $bul[0]['sebo_ref']) . ').');
    return (string)$bul[0]['sebo_anahtar'];
}

/** Ajanın sonucu işlenirken (aynı transaction): yeni kart aynaya eklenip eşlenir, düzeltilen alanlar aynaya yazılır. */
function sebo_kart_aynaya_isle(PDO $pdo, string $modul, int $id): void
{
    $tur = sebo_kart_modul_tur($modul);
    $r = sebo_gonderim_kayit_satir($pdo, $modul, $id);
    $y = $r !== null ? json_decode((string)$r['gonderim_yuku'], true) : null;
    if ($tur === null || !is_array($y) || !is_array($y['degisen'] ?? null)) return;
    $ekle = ($y['islem'] ?? '') === 'ekle';
    if (!$ekle && $r['durum'] !== SeboKayitDurumu::ESITLENDI) return;   // farklı okundu: SEBO'nun değeri sıradaki kart okumasıyla gelir
    $ref = $ekle ? (int)$r['sebo_ref'] : (int)$r['hedef_ref'];
    if ($ref <= 0) return;
    $simdi = date('Y-m-d H:i:s');
    $st = $pdo->prepare('SELECT * FROM sebo_kartlar WHERE tur = ? AND sebo_anahtar = ?');
    $st->execute([$tur, (string)$ref]);
    $k = $st->fetchAll(PDO::FETCH_ASSOC)[0] ?? null;
    $ek = $k !== null ? (json_decode((string)($k['ek'] ?? ''), true) ?: []) : ['tam' => '1'];
    $ana = ['ad' => (string)($k['ad'] ?? ''), 'pasif' => (int)($k['pasif'] ?? 0), 'agirlik' => $k['agirlik'] ?? null];
    foreach ($y['degisen'] as $alan => $v) {
        if ($alan === 'unvan' || $alan === 'adi') $ana['ad'] = (string)$v['yeni'];
        elseif ($alan === 'pasif') $ana['pasif'] = (int)$v['yeni'];
        elseif ($alan === 'agirlik') $ana['agirlik'] = $v['yeni'];
        elseif ((string)$v['yeni'] === '') unset($ek[$alan]);
        else $ek[$alan] = (string)$v['yeni'];
    }
    ksort($ek);
    $p = [$ana['ad'], $ana['pasif'], $ana['agirlik'], json_encode($ek, JSON_UNESCAPED_UNICODE), $simdi];
    // ozet_hash boş: ajanın sıradaki kart okuması (SEBO kodu dahil) "değişmemiş" sayılıp atlanmasın.
    if ($k !== null) $pdo->prepare("UPDATE sebo_kartlar SET ad = ?, pasif = ?, agirlik = ?, ek = ?, ozet_hash = '', silindi = 0, updated_at = ? WHERE id = ?")->execute([...$p, (int)$k['id']]);
    else $pdo->prepare("INSERT INTO sebo_kartlar (ad, pasif, agirlik, ek, updated_at, tur, sebo_anahtar, sebo_ref, kod, tip, ozet_hash, ilk_gorulme, son_gorulme) VALUES (?, ?, ?, ?, ?, ?, ?, ?, '', ?, '', ?, ?)")
        ->execute([...$p, $tur, (string)$ref, $ref, (int)($y['tip'] ?? 0) ?: null, $simdi, $simdi]);
    if (!$ekle || sebo_esleme_getir($pdo, $tur, (string)$ref) !== null) return;
    $yid = (int)$y['yerel_id'];
    if (sebo_yerel_secenekler($pdo, $tur, $yid) === []) return;   // kart bu arada bizde silinmiş: SEBO kartı eşleme ekranında bekler
    $birincil = sebo_kart_bagli($pdo, $tur, $yid) === null ? 1 : 0;
    $pdo->prepare('INSERT INTO sebo_esleme (tur, sebo_anahtar, yerel_tablo, yerel_id, birincil, notu, created_at, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$tur, (string)$ref, sebo_kart_turleri()[$tur][2], $yid, $birincil, 'KART BİZDE AÇILDI', $simdi, $r['gonderen_id'] ?: null]);
}

/** Yeni kart SEBO'da açıldıktan sonra: açılırken bizde yapılan değişiklik ayrıca yazılır (hata fırlatmaz). */
function sebo_kart_sonuc(PDO $pdo, string $modul, int $id): void
{
    try {
        $r = sebo_gonderim_kayit_satir($pdo, $modul, $id);
        $y = $r !== null && $r['durum'] === SeboKayitDurumu::ESITLENDI ? json_decode((string)$r['gonderim_yuku'], true) : null;
        if (!is_array($y) || ($y['islem'] ?? '') !== 'ekle' || !sebo_kart_acik($pdo)) return;
        $tur = (string)sebo_kart_modul_tur($modul);
        $kart = sebo_kart_yerel($pdo, $tur === 'cari' ? 'cari' : 'stok', (int)$y['yerel_id']);
        if ($kart === null || sebo_kart_tur($pdo, $tur === 'cari' ? 'cari' : 'stok', $kart) !== $tur) return;
        $h = array_filter(sebo_kart_hedef($tur, $kart), static fn($v): bool => $v !== null);
        $ref = (int)$r['sebo_ref'];
        sebo_duzeltme_kaydet($pdo, $modul, $ref, min($ref, SEBO_YAZMA_SINIR['belge_no_azami']), array_map(static fn(array $v): string|int => $v['yeni'], $y['degisen']), $h, (int)$r['gonderen_id'], true);
    } catch (Throwable $e) {
        error_log('[sebo_kart] sonuç: ' . $e->getMessage());
    }
}

// ---------------------------------------------------------------------------
// SEBO'dan bize
// ---------------------------------------------------------------------------

/**
 * Köprünün getirdiği değişen kartlar (ayna yazıldıktan sonra). Hata fırlatmaz: kart eşitlemesi köprüyü durdurmaz.
 * @param list<array{0:array<string,mixed>,1:array<string,mixed>}> $degisen [eski ayna satırı, yeni ayna satırı]
 * @return array{islenen:int,farkli:int}
 */
function sebo_kart_gelen(PDO $pdo, string $tur, array $degisen): array
{
    $o = ['islenen' => 0, 'farkli' => 0];
    if (!$degisen || !isset(SEBO_DUZELTME_TANIM['kart_' . $tur])) return $o;
    try {
        if (!sebo_kart_acik($pdo)) return $o;
        $modul = $tur === 'cari' ? 'cari' : 'stok';
        foreach ($degisen as [$eski, $yeni]) {
            $e = sebo_esleme_getir($pdo, $tur, (string)$eski['sebo_anahtar']);
            if ($e === null || (int)$e['birincil'] !== 1) continue;
            $kart = sebo_kart_yerel($pdo, $modul, (int)$e['yerel_id']);
            if ($kart === null || sebo_kart_tur($pdo, $modul, $kart) !== $tur) continue;
            $E = sebo_kart_birlestir(sebo_kart_ayna($tur, $eski)); $Y = sebo_kart_birlestir(sebo_kart_ayna($tur, $yeni)); $B = sebo_kart_birlestir(sebo_kart_hedef($tur, $kart));
            $al = [];
            foreach ($Y as $a => $v) {
                if ($v === null || $E[$a] === null || $v === $E[$a] || sebo_kart_ayni_deger($a, $B[$a], $v)) continue;
                if ((string)$B[$a] === '' || sebo_kart_ayni_deger($a, $B[$a], $E[$a])) $al[$a] = $v; else $o['farkli']++;
            }
            $o['islenen'] += count(sebo_kart_uygula($pdo, $tur, (int)$e['yerel_id'], $al, 0)['islenen']);
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('[sebo_kart] gelen: ' . $e->getMessage());
    }
    return $o;
}

/** İki adres satırı tek alan olarak karşılaştırılır. */
function sebo_kart_birlestir(array $d): array
{
    if (!array_key_exists('adres1', $d)) return $d;
    $d['adres'] = $d['adres1'] === null || $d['adres2'] === null ? null : trim($d['adres1'] . ' ' . $d['adres2']);
    unset($d['adres1'], $d['adres2']);
    return $d;
}

/** Aynı değer mi? (telefon: yalnız rakamlar; metin: Türkçe harf-duyarsız) */
function sebo_kart_ayni_deger(string $alan, mixed $a, mixed $b): bool
{
    $n = static fn(mixed $v): string => $alan === 'gsm' ? (preg_replace('/\D+/', '', (string)$v) ?? '') : sebo_fold((string)$v);
    return $n($a) === $n($b);
}

/**
 * SEBO'daki değerleri bizim karta yazar (alan alan; biri geçersizse diğerleri yine yazılır). Yalnız modülün kendi çekirdeğiyle.
 * @param array<string,string|int> $degerler adres tek alan ('adres') @return array{islenen:list<string>,kalan:array<string,string>}
 */
function sebo_kart_uygula(PDO $pdo, string $tur, int $id, array $degerler, int $uid): array
{
    $o = ['islenen' => [], 'kalan' => []];
    $modul = $tur === 'cari' ? 'cari' : 'stok';
    foreach ($degerler as $alan => $v) {
        $k = sebo_kart_yerel($pdo, $modul, $id);
        if ($k === null) break;
        $v = (string)$v;
        if ($alan === 'pasif') {
            $s = $modul === 'cari' ? cari_kart_durum($pdo, $id, $v === '0', $uid) : stok_kart_durum($pdo, $id, $v === '0', $uid);
        } else {
            $g = $k;
            // Defterdeki noktalı ondalık forma virgüllü verilir (nokta formda binlik ayırıcıdır: 1000.000 → 1.000.000 olmasın).
            foreach (['cevrim_katsayi', 'kritik_seviye', 'birim_dara_kg'] as $x) if (isset($g[$x])) $g[$x] = str_replace('.', ',', (string)$g[$x]);
            unset($g['hks_urun_id'], $g['hks_urun_ad'], $g['hizli']);
            switch ($alan) {
                case 'unvan':         $g['unvan'] = $v; break;
                case 'vtck':
                    if ($v === '') { $g['vergi_no'] = ''; $g['tckn'] = ''; }
                    elseif (strlen($v) === 11 && array_key_exists('tckn', $k)) { $g['tckn'] = $v; $g['vergi_no'] = ''; }
                    else { $g['vergi_no'] = $v; if (array_key_exists('tckn', $k)) $g['tckn'] = ''; }
                    break;
                case 'gsm':           $g['telefon'] = $v; break;
                case 'e_posta':       $g['eposta'] = $v; break;
                case 'vergi_dairesi': $g['vergi_dairesi'] = $v; break;
                case 'adres':         $g['adres'] = $v; break;
                case 'adi':           $g['ad'] = $v; break;
                case 'yabanci_adi':   $g['ingilizce_ad'] = $v; break;
                case 'gtip':          $g['gtip'] = $v; break;
                case 'kdv':           $g['kdv_orani'] = $v; break;
                case 'birim_ref':
                    $eskiBirim = (string)($k['ana_birim'] ?? '');
                    $g['ana_birim'] = array_search((int)$v, SEBO_KART_BIRIM, true) ?: '';
                    // Çevrim birimi yeni ana birimse yer değiştirir (1 adet = 5 kg → 1 kg = 0,2 adet); 3 ondalığa tam sığmayan çevrim kalkar.
                    if ($g['ana_birim'] !== '' && ($k['cevrim_birim'] ?? null) === $g['ana_birim']) {
                        $kat = (float)$k['cevrim_katsayi'];
                        $ters = $kat > 0 ? round(1 / $kat, 3) : 0.0;
                        $tam = $ters > 0 && abs($ters * $kat - 1) < 1e-9;
                        $g['cevrim_birim'] = $tam ? $eskiBirim : '';
                        $g['cevrim_katsayi'] = $tam ? str_replace('.', ',', (string)$ters) : '';
                    }
                    break;
                case 'agirlik':       $g['birim_dara_kg'] = str_replace('.', ',', $v); break;
            }
            $s = $modul === 'cari' ? cari_kart_kaydet($pdo, $g, $uid, $id) : stok_kart_kaydet($pdo, $g, $uid, $id);
        }
        if (!empty($s['ok'])) $o['islenen'][] = $alan;
        else $o['kalan'][$alan] = (string)($s['hata'] ?? '');
    }
    return $o;
}

// ---------------------------------------------------------------------------
// Kart ekranındaki durum
// ---------------------------------------------------------------------------

/** @return array{tur:string,metin:string,id?:int,ac?:bool,al?:bool,neden?:string}|null null = söylenecek bir şey yok */
function sebo_kart_durumu(PDO $pdo, string $modul, array $kart): ?array
{
    if (!sebo_kart_acik($pdo) || ($tur = sebo_kart_tur($pdo, $modul, $kart)) === null) return null;
    $m = 'kart_' . $tur;
    $id = (int)$kart['id'];
    $bag = sebo_kart_bagli($pdo, $tur, $id);
    $hedef = $bag !== null ? (int)$bag['sebo_ref'] : -$id;
    if (sebo_duzeltme_acik_satirlar($pdo, $m, [$hedef])) {
        $s = trim((string)$pdo->query('SELECT ajan_surum FROM sebo_kopru WHERE id = 1')->fetchColumn());
        if ($s !== '' && version_compare($s, SEBO_KART_ASGARI_AJAN, '<')) {
            return ['tur' => 'error', 'metin' => 'Kart SEBO\'ya yazılamıyor: köprü programı eski. Yönetici SEBO Eşleme › Köprü sekmesinden yeni paketi (' . SEBO_KART_ASGARI_AJAN . ') kurunca kendiliğinden yazılır.'];
        }
        return ['tur' => 'info', 'metin' => ($bag === null ? 'Kart SEBO\'da açılmayı' : 'Değişiklik SEBO\'ya yazılmayı') . ' bekliyor. Köprü programı açıksa birkaç saniye sürer.'];
    }
    $st = $pdo->prepare('SELECT * FROM sebo_duzeltmeler WHERE modul = ? AND hedef_ref = ? AND durum <> ? ORDER BY id DESC LIMIT 1');
    $st->execute([$m, $hedef, SeboKayitDurumu::YEREL_TASLAK]);
    $r = $st->fetchAll(PDO::FETCH_ASSOC)[0] ?? null;
    if ($r !== null && in_array($r['durum'], [SeboKayitDurumu::GONDERIM_HATASI, SeboKayitDurumu::INCELEME_GEREKLI], true)) {
        $alanlar = sebo_kart_fark_alanlari($tur, $kart, $bag, $r);
        if ($bag === null || $alanlar) {
            $isim = implode(', ', array_unique(array_map(static fn(string $a): string => SEBO_KART_ETIKET[$a] ?? $a, $alanlar)));
            $neden = trim(preg_replace('/^SEBO\'ya yazılamadı \(geri alındı\):\s*/u', '', (string)$r['son_mesaj']) ?? '');
            return ['tur' => 'error', 'id' => (int)$r['id'], 'ac' => $bag === null, 'al' => $bag !== null, 'neden' => $neden,
                'metin' => $bag === null ? 'Kart SEBO\'da açılmadı.' : $isim . ' SEBO\'ya yazılmadı; SEBO\'daki bilgi farklı.'];
        }
    }
    if ($bag !== null) return trim((string)$bag['kod']) !== '' ? ['tur' => 'ok', 'metin' => 'SEBO kartı: ' . trim((string)$bag['kod'])] : null;
    return (int)($kart['aktif'] ?? 1) === 1 ? ['tur' => 'info', 'metin' => 'Bu kart SEBO\'da yok.', 'ac' => true] : null;
}

/** Yazılamayan düzeltmenin bizde hâlâ SEBO'dan farklı duran alanları. @return list<string> */
function sebo_kart_fark_alanlari(string $tur, array $kart, ?array $bag, array $satir): array
{
    $y = json_decode((string)$satir['gonderim_yuku'], true);
    if ($bag === null || !is_array($y['degisen'] ?? null)) return [];
    $ayna = sebo_kart_ayna($tur, $bag); $biz = sebo_kart_hedef($tur, $kart);
    return array_values(array_filter(array_keys($y['degisen']), static fn(string $a): bool => array_key_exists($a, $ayna) && $ayna[$a] !== null && !sebo_kart_ayni_deger($a, $biz[$a], $ayna[$a])));
}

/** Kart ayrıntısındaki durum satırı + düğmeler (sebo_kart_kaydet.php). */
function sebo_kart_durum_html(PDO $pdo, string $modul, array $kart): string
{
    try {
        $d = sebo_kart_durumu($pdo, $modul, $kart);
    } catch (Throwable $e) {
        error_log('[sebo_kart] durum: ' . $e->getMessage());
        return '';
    }
    if ($d === null) return '';
    if ($d['tur'] === 'ok') return '<p class="sebo-kart-kod">' . h($d['metin']) . '</p>';
    $dugme = '';
    if (sebo_kart_can() && ($modul === 'cari' ? cari_can('edit') : stok_can('edit'))) {
        $form = static fn(string $islem, string $etiket): string => '<form method="post" action="sebo_kart_kaydet.php"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="islem" value="' . $islem . '">'
            . '<input type="hidden" name="modul" value="' . h($modul) . '"><input type="hidden" name="id" value="' . (int)$kart['id'] . '"><input type="hidden" name="duzeltme" value="' . (int)($d['id'] ?? 0) . '">'
            . '<button type="submit" class="btn btn-sm">' . h($etiket) . '</button></form>';
        if (!empty($d['ac'])) $dugme .= $form('ac', isset($d['id']) ? 'Yeniden dene' : 'SEBO\'da aç');
        if (!empty($d['al'])) $dugme .= $form('al', 'SEBO\'daki bilgiyi al');
        if (isset($d['id'])) $dugme .= $form('tamam', 'Tamam');
    }
    return '<div class="sebo-kart-durum' . ($d['tur'] === 'error' ? ' sebo-kart-durum--hata' : '') . '" role="status"><p><b>' . h($d['metin']) . '</b></p>'
        . (($d['neden'] ?? '') !== '' ? '<p>Neden: ' . h($d['neden']) . '</p>' : '')
        . ($dugme !== '' ? '<div class="sebo-kart-durum-islem">' . $dugme . '</div>' : '') . '</div>';
}
