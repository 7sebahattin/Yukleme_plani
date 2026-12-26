<?php
// =========================================================
// config/sebo_duzeltme_core.php — SEBO'daki VAR OLAN kaydı buradan düzeltme (v701; ilk tür: araç yükleme başlığı, 'yukleme_duzelt')
//
// Akış: form kaydedilir → değişen alanlar (eski → yeni) sebo_duzeltmeler satırı + sebo_sync_jobs işi olur (ayrı "gönder" düğmesi yok)
//   → köprü ajanı birkaç saniye içinde alır → SEBO'daki kaydı kilitleyip yeniden okur → eski değerler tutuyorsa yazar
//   (SeboDuzeltYazici) → sonuç. O arada SEBO'da başkası değiştirmişse YAZILMAZ; kullanıcı formda "SEBO'da değişti" mesajını görür.
// Bekleyen düzeltme ekranda hemen görünür (sebo_duzeltme_bekleyen_uygula), kesinleşince SEBO aynasına işlenir (sebo_duzeltme_aynaya_isle).
// Kilitler: yönetici anahtarı `duzeltme_acik` + hedef veritabanı adı (Faz 3 ile aynı) · içerik izni ui.sebo.duzelt (VARSAYILAN KAPALI) ·
//   kullanıcının SEBO karşılığı eşlenmiş · düzeltilebilir alanlar yalnız SEBO_DUZELTME_TANIM.
// Yazan fonksiyonlar yetki KONTROL ETMEZ (uçların işi). Audit'e yalnız alan ADLARI yazılır (şoför adı / telefonu yazılmaz).
// Test: php scripts/sebo_duzeltme_smoke.php
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

require_once __DIR__ . '/sebo_kopru_core.php';
require_once __DIR__ . '/sebo_gonderim_core.php';

const SEBO_DUZELTME_YUKLEME = 'yukleme_duzelt';

/** Alan etiketleri (ekran + mesajlar; Kayıt Düzenle'deki adlar). */
const SEBO_DUZELTME_ETIKET = [
    'cari_ref' => 'Firma', 'tarih' => 'Tarih', 'parti_no' => 'Parti No', 'depo_ref' => 'Depo', 'aciklama' => 'Açıklama', 'aciklama2' => 'Açıklama-2',
    'nakliyatci_ref' => 'Nakliye Şirketi', 'sofor' => 'Şoför Adı', 'sofor_tel' => 'Telefon', 'plaka' => 'Ön Plaka No', 'dorse' => 'Arka Plaka No', 'sofor_not' => 'Şoför Notu',
];

function sebo_duzeltme_etiket(string $modul, string $alan): string
{
    return (sebo_kart_modul_tur($modul) !== null ? SEBO_KART_ETIKET : SEBO_DUZELTME_ETIKET)[$alan] ?? $alan;
}

/** İçerik izni (yönetici her zaman; diğer rollerde VARSAYILAN KAPALI). */
function sebo_duzeltme_can(): bool
{
    return function_exists('icerik_can') && icerik_can('sebo.duzelt');
}

/** Bu kullanıcı şu an SEBO kaydını düzeltebilir mi? '' = evet; değilse kullanıcıya gösterilecek neden. */
function sebo_duzeltme_engel(PDO $pdo, int $uid): string
{
    if (!sebo_duzeltme_hazir($pdo)) return 'SEBO\'ya yazma için kurulum gerekli (yönetici: Şema Migrasyon › SEBO Köprüsü).';
    $a = sebo_gonderim_ayar($pdo);
    if ($a['duzeltme_acik'] !== '1' || $a['hedef_db'] === '') return 'SEBO\'ya yazma kapalı (yönetici: SEBO Gönderim › Ayarlar).';
    if (!sebo_duzeltme_can()) return 'SEBO kaydını düzeltme yetkiniz yok.';
    if (sebo_gonderim_kullanici($pdo, $uid) === null) return 'Kullanıcınızın SEBO karşılığı yok (SEBO Eşleme › Kullanıcı sekmesinde eşleyin).';
    return '';
}

/** Alan değerini tipine göre normalleştirir; geçersiz okunan değer '' / 0 sayılır (karşılaştırma için). */
function sebo_duzeltme_normal(string $modul, string $alan, mixed $v): string|int
{
    $t = SEBO_DUZELTME_TANIM[$modul][$alan];
    try {
        return sebo_duzeltme_deger($alan, $t, is_float($v) ? (int)$v : $v, false);
    } catch (InvalidArgumentException) {
        return $t[0] === 'ref' || $t[0] === 'ref0' ? 0 : '';
    }
}

/**
 * Kaydedilen düzeltmeyi kuyruğa koyar. $eski = formun açıldığı andaki, $yeni = gönderilen değerler (ikisi de alan → değer).
 * Henüz ajanın almadığı önceki düzeltme bununla BİRLEŞTİRİLİR. @return list<string> değişen alanlar (boş = kuyruğa iş girmedi)
 * @throws InvalidArgumentException geçersiz değer / kapalı / önceki düzeltme şu an yazılıyor
 */
function sebo_duzeltme_kaydet(PDO $pdo, string $modul, int $ref, int $belgeNo, array $eski, array $yeni, int $uid, bool $sirala = false): array
{
    $ayar = sebo_gonderim_ayar($pdo);
    if ($ayar['duzeltme_acik'] !== '1' || $ayar['hedef_db'] === '' || !sebo_duzeltme_hazir($pdo)) throw new InvalidArgumentException('SEBO\'ya yazma kapalı.');
    $kul = sebo_gonderim_kullanici($pdo, $uid);
    if ($kul === null) throw new InvalidArgumentException('Kullanıcınızın SEBO karşılığı yok (SEBO Eşleme › Kullanıcı sekmesinde eşleyin).');
    $degisen = [];
    foreach (SEBO_DUZELTME_TANIM[$modul] as $alan => $t) {
        if (!array_key_exists($alan, $yeni) || !array_key_exists($alan, $eski)) continue;
        $e = sebo_duzeltme_normal($modul, $alan, $eski[$alan]);
        if (sebo_duzeltme_normal($modul, $alan, $yeni[$alan]) === $e) continue;   // değişmedi (eski uzun metin de serbest)
        try {
            $y = sebo_duzeltme_deger($alan, $t, $yeni[$alan]);
        } catch (InvalidArgumentException $x) {
            $uz = $t[0] === 'metin' && mb_strlen((string)$yeni[$alan]) > $t[1];
            throw new InvalidArgumentException(sebo_duzeltme_etiket($modul, $alan) . ($uz ? " en çok {$t[1]} karakter olabilir (SEBO sınırı)." : ' geçersiz ya da boş.'));
        }
        if ($y !== $e) $degisen[$alan] = ['eski' => $e, 'yeni' => $y];
    }
    if (!$degisen) return [];
    $alanlar = array_keys($degisen);
    $simdi = date('Y-m-d H:i:s');
    $pdo->beginTransaction();
    try {
        // Aynı anda kaydeden iki kişi sıraya girsin (ortak ayar satırında yazma kilidi; SQLite zaten tek yazar).
        $pdo->prepare('UPDATE sebo_gonderim_ayar SET deger = deger WHERE anahtar = ?')->execute(['duzeltme_acik']);
        foreach (sebo_duzeltme_acik_satirlar($pdo, $modul, [$ref]) as $r) {
            // İşi iptal edilebilen (ajan almamış) düzeltme bununla birleşir; alınmışsa beklenir.
            $st = $pdo->prepare('UPDATE sebo_sync_jobs SET durum = ?, guncelleme = ? WHERE id = ? AND durum IN (?, ?)');
            $st->execute([SeboIsDurumu::IPTAL, $simdi, (int)$r['son_is_id'], SeboIsDurumu::KUYRUKTA, SeboIsDurumu::TEKRAR_DENE]);
            if ($sirala && $st->rowCount() !== 1) continue;   // kartlar: yazılmakta olanın ARKASINA ayrı iş olarak girer (kart bizde zaten kaydedildi)
            if ($st->rowCount() !== 1 || !sebo_gonderim_durum_yaz($pdo, (int)$r['id'], [(string)$r['durum'], SeboKayitDurumu::YEREL_TASLAK], ['son_mesaj' => 'Yeni düzeltmeyle birleştirildi.'], $modul)) {
                throw new InvalidArgumentException('Önceki düzeltme şu an SEBO\'ya yazılıyor; birkaç saniye sonra yeniden kaydedin.');
            }
            foreach ($r['yuk']['degisen'] as $alan => $v) {
                // Form, bekleyen düzeltmeden önce açılmışsa başkasının kaydettiği değer sessizce ezilmez.
                if (isset($degisen[$alan]) && $degisen[$alan]['eski'] !== $v['yeni'] && $degisen[$alan]['yeni'] !== $v['yeni']) {
                    throw new InvalidArgumentException(sebo_duzeltme_etiket($modul, $alan) . ' siz düzenlerken başkası tarafından değiştirildi. Sayfayı yenileyip yeniden düzeltin.');
                }
                $degisen[$alan] = ['eski' => $v['eski'], 'yeni' => $degisen[$alan]['yeni'] ?? $v['yeni']];
            }
        }
        $degisen = array_filter($degisen, static fn(array $v): bool => $v['eski'] !== $v['yeni']);
        if (!$degisen) { $pdo->commit(); return $alanlar; }   // bekleyen düzeltme geri alınmış oldu
        $yuk = sebo_duzeltme_yuk_dogrula($modul, ['hedef_ref' => $ref, 'belge_no' => $belgeNo, 'degisen' => $degisen, 'user_name' => $kul]);
        $pdo->prepare('INSERT INTO sebo_duzeltmeler (modul, hedef_ref, durum, gonderim_no, gonderim_yuku, gonderen_id, gonderim_zamani, created_at) VALUES (?, ?, ?, 1, ?, ?, ?, ?)')
            ->execute([$modul, $ref, SeboKayitDurumu::GONDERIM_BEKLIYOR, json_encode($yuk, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $uid ?: null, $simdi, $simdi]);
        $id = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO sebo_sync_jobs (yon, modul, yerel_id, idempotency, durum, deneme, isteyen_user_id, olusturma, guncelleme) VALUES (?, ?, ?, ?, ?, 0, ?, ?, ?)')
            ->execute([SeboYon::GONDERIM, $modul, $id, sebo_idempotency_anahtari($modul, $id, $yuk), SeboIsDurumu::KUYRUKTA, $uid ?: null, $simdi, $simdi]);
        $pdo->prepare('UPDATE sebo_duzeltmeler SET son_is_id = ? WHERE id = ?')->execute([(int)$pdo->lastInsertId(), $id]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    if (function_exists('audit_log_event')) audit_log_event('sebo_duzelt', 'sebo_duzeltme', $id, null, ['tur' => $modul, 'sebo_ref' => $ref, 'alanlar' => array_keys($degisen), 'hedef_db' => $ayar['hedef_db']]);
    return $alanlar;
}

/** Sonucu bekleyen düzeltmeler (kuyrukta, yazılıyor ya da yeniden denenecek), eskiden yeniye; 'yuk' çözülmüş. @param list<int> $refler @return list<array<string,mixed>> */
function sebo_duzeltme_acik_satirlar(PDO $pdo, string $modul, array $refler): array
{
    if (!$refler) return [];
    $st = $pdo->prepare('SELECT d.* FROM sebo_duzeltmeler d LEFT JOIN sebo_sync_jobs j ON j.id = d.son_is_id WHERE d.modul = ? AND d.hedef_ref IN ('
        . implode(',', array_fill(0, count($refler), '?')) . ') AND (d.durum IN (?, ?) OR (d.durum = ? AND j.durum = ?)) ORDER BY d.id');
    $st->execute([$modul, ...array_values($refler), SeboKayitDurumu::GONDERIM_BEKLIYOR, SeboKayitDurumu::GONDERILIYOR, SeboKayitDurumu::GONDERIM_HATASI, SeboIsDurumu::TEKRAR_DENE]);
    $o = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $y = json_decode((string)$r['gonderim_yuku'], true);
        if (!is_array($y) || !is_array($y['degisen'] ?? null)) continue;
        $o[] = ['yuk' => $y] + $r;
    }
    return $o;
}

/**
 * Bekleyen düzeltmeleri SEBO aynasından okunan başlıkların ÜSTÜNE yazar (yalnız bellekte): kaydedilen değer SEBO'ya yazılana kadar da
 * görünür, eski değere geri dönmez. @param array<int,array<string,mixed>> $basliklar sebo_ref → satır
 */
function sebo_duzeltme_bekleyen_uygula(PDO $pdo, string $modul, array &$basliklar): void
{
    if (!$basliklar || !sebo_duzeltme_hazir($pdo)) return;
    foreach (sebo_duzeltme_acik_satirlar($pdo, $modul, array_keys($basliklar)) as $r) {
        $ref = (int)$r['hedef_ref'];
        foreach ($r['yuk']['degisen'] as $alan => $v) if (isset(SEBO_DUZELTME_TANIM[$modul][$alan])) $basliklar[$ref][$alan] = $v['yeni'];
        $basliklar[$ref]['duzeltme_bekliyor'] = true;
    }
}

/** Kaydın son düzeltmesinin ekrandaki durumu. @return array{tur:string,metin:string,id?:int}|null (id = 'görüldü' ile kapatılabilen uyarı; null = söylenecek bir şey yok) */
function sebo_duzeltme_durumu(PDO $pdo, string $modul, int $ref): ?array
{
    if (!sebo_duzeltme_hazir($pdo)) return null;
    if (sebo_duzeltme_acik_satirlar($pdo, $modul, [$ref])) {
        if (sebo_gonderim_ajan_eski($pdo)) return ['tur' => 'error', 'metin' => 'Son düzeltmeniz SEBO\'ya yazılamıyor: köprü programı eski. Yönetici SEBO Eşleme › Köprü sekmesinden yeni paketi (' . SEBO_GONDERIM_ASGARI_AJAN . ') kurunca kendiliğinden yazılır.'];
        return ['tur' => 'info', 'metin' => 'Son düzeltmeniz SEBO\'ya yazılmayı bekliyor. Köprü programı açıksa birkaç saniye sürer.'];
    }
    $st = $pdo->prepare('SELECT * FROM sebo_duzeltmeler WHERE modul = ? AND hedef_ref = ? AND durum <> ? ORDER BY id DESC LIMIT 1');
    $st->execute([$modul, $ref, SeboKayitDurumu::YEREL_TASLAK]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r || !in_array($r['durum'], [SeboKayitDurumu::GONDERIM_HATASI, SeboKayitDurumu::INCELEME_GEREKLI], true)) return null;
    $y = json_decode((string)$r['gonderim_yuku'], true);
    $degisen = is_array($y['degisen'] ?? null) ? $y['degisen'] : [];
    if ($degisen && sebo_duzeltme_aynada($pdo, $modul, $ref, $degisen)) return null;   // SEBO'da artık istenen değerler var (elle düzeltilmiş ya da yazılmış)
    $ad = array_map(static fn(string $a): string => SEBO_DUZELTME_ETIKET[$a] ?? $a, array_keys($degisen));
    $neden = strtr((string)$r['son_mesaj'], SEBO_DUZELTME_ETIKET);
    $sonuc = $r['durum'] === SeboKayitDurumu::INCELEME_GEREKLI ? 'SEBO\'ya gönderildi ama SEBO\'daki değer farklı görünüyor' : 'SEBO\'ya işlenmedi';
    return ['tur' => 'error', 'id' => (int)$r['id'], 'metin' => 'Son düzeltme (' . implode(', ', $ad) . ') ' . $sonuc . '. Aşağıda SEBO\'daki değerler var; gerekirse yeniden düzeltin, doğruysa Kayıt Düzenle\'de Güncelle\'ye basmanız yeterli. Neden: ' . $neden];
}

/** İstenen yeni değerlerin hepsi SEBO aynasında var mı? @param array<string,array{eski:mixed,yeni:mixed}> $degisen */
function sebo_duzeltme_aynada(PDO $pdo, string $modul, int $ref, array $degisen): bool
{
    if ($modul !== SEBO_DUZELTME_YUKLEME) return false;
    $oku = static function (string $tablo) use ($pdo, $ref): array {
        $st = $pdo->prepare("SELECT * FROM $tablo WHERE sebo_ref = ?");
        $st->execute([$ref]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: [];
    };
    $s = $oku('sebo_yukleme_fisleri') + (sebo_yukleme_ek_hazir($pdo) ? $oku('sebo_yukleme_ek') : []);
    foreach ($degisen as $alan => $v) {
        if (!isset(SEBO_DUZELTME_TANIM[$modul][$alan]) || !array_key_exists($alan, $s)) return false;
        if (sebo_duzeltme_normal($modul, $alan, $s[$alan]) !== sebo_duzeltme_normal($modul, $alan, $v['yeni'])) return false;
    }
    return true;
}

/** Kullanıcı uyarıyı ekranda görüp kaydetti: o ve daha eski sonuçlanmış hatalı düzeltmeler kapanır (yeniden denenecek iş kapanmaz). */
function sebo_duzeltme_goruldu(PDO $pdo, string $modul, int $ref, int $id): void
{
    if ($id <= 0 || !sebo_duzeltme_hazir($pdo)) return;
    $acik = array_map(static fn(array $r): int => (int)$r['id'], sebo_duzeltme_acik_satirlar($pdo, $modul, [$ref]));
    $st = $pdo->prepare('SELECT id, durum FROM sebo_duzeltmeler WHERE modul = ? AND hedef_ref = ? AND id <= ? AND durum IN (?, ?)');
    $st->execute([$modul, $ref, $id, SeboKayitDurumu::GONDERIM_HATASI, SeboKayitDurumu::INCELEME_GEREKLI]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if (!in_array((int)$r['id'], $acik, true)) sebo_gonderim_durum_yaz($pdo, (int)$r['id'], [(string)$r['durum'], SeboKayitDurumu::YEREL_TASLAK], [], $modul);
    }
}

/** Ajan "yazıldı" dedi ve tekrar okuma eşit: yeni değerler aynaya da işlenir (ajanın sıradaki okuması zaten aynısını getirir). */
function sebo_duzeltme_aynaya_isle(PDO $pdo, string $modul, int $id): void
{
    if ($modul === 'palet_duzelt') { sebo_pdz_aynaya_isle($pdo, $id); return; }
    if (sebo_kart_modul_tur($modul) !== null) { sebo_kart_aynaya_isle($pdo, $modul, $id); return; }
    if ($modul === 'yukleme_palet') {   // satırlar SEBO'dan okununca gelir; boş özet = henüz okunmadı (sebo_ypl_bekleyen 'okunuyor')
        $pdo->prepare("UPDATE sebo_yukleme_fisleri SET ozet_hash = '' WHERE sebo_ref = (SELECT hedef_ref FROM sebo_duzeltmeler WHERE id = ? AND durum = ?)")->execute([$id, SeboKayitDurumu::ESITLENDI]);
        return;
    }
    if ($modul === 'ihracat_fatura') {   // iptal hemen görünür; yeni fatura SEBO'dan okununca gelir
        $r = sebo_gonderim_kayit_satir($pdo, $modul, $id);
        if ($r === null || $r['durum'] !== SeboKayitDurumu::ESITLENDI) return;
        $islem = json_decode((string)$r['gonderim_yuku'], true)['islem'] ?? '';
        if ($islem === 'duzelt') $pdo->prepare("UPDATE sebo_ihracat_faturalari SET ozet_hash = '' WHERE sebo_ref = ?")->execute([(int)$r['hedef_ref']]);
        if ($islem !== 'iptal') return;
        $pdo->prepare("UPDATE sebo_ihracat_faturalari SET iptal = 1, user_act = 'İptal', ozet_hash = '' WHERE sebo_ref = ?")->execute([(int)$r['hedef_ref']]);
        return;
    }
    if ($modul === 'cek') {   // iptal hemen görünür; yeni çek ve ciro SEBO'dan okununca gelir
        $r = sebo_gonderim_kayit_satir($pdo, $modul, $id);
        if ($r === null || $r['durum'] !== SeboKayitDurumu::ESITLENDI || (json_decode((string)$r['gonderim_yuku'], true)['islem'] ?? '') !== 'iptal') return;
        $pdo->prepare("UPDATE sebo_cek_dekontlari SET user_act = 'İptal', ozet_hash = '' WHERE sebo_ref = ?")->execute([(int)$r['hedef_ref']]);
        return;
    }
    if (isset(SEBO_STOK_FIS[$modul])) {   // iptal hemen görünür; yeni fiş ve düzeltme SEBO'dan okununca gelir (boş özet = henüz okunmadı)
        $r = sebo_gonderim_kayit_satir($pdo, $modul, $id);
        if ($r === null || $r['durum'] !== SeboKayitDurumu::ESITLENDI || (int)$r['hedef_ref'] <= 0) return;
        $iptal = (json_decode((string)$r['gonderim_yuku'], true)['islem'] ?? '') === 'iptal';
        $alan = (SEBO_STOK_FIS[$modul]['ek'] ?? null ? '' : 'iptal = 1, ') . "user_act = 'İptal', ";
        $pdo->prepare('UPDATE ' . SEBO_STOK_FIS[$modul]['ayna'] . ' SET ' . ($iptal ? $alan : '') . "ozet_hash = '' WHERE sebo_ref = ?")->execute([(int)$r['hedef_ref']]);
        return;
    }
    if ($modul !== SEBO_DUZELTME_YUKLEME) return;
    $r = sebo_gonderim_kayit_satir($pdo, $modul, $id);
    $y = $r !== null && $r['durum'] === SeboKayitDurumu::ESITLENDI ? json_decode((string)$r['gonderim_yuku'], true) : null;
    if (!is_array($y) || !is_array($y['degisen'] ?? null)) return;
    $ana = []; $ek = [];
    foreach ($y['degisen'] as $alan => $v) {
        if (!isset(SEBO_DUZELTME_TANIM[$modul][$alan])) continue;
        if ($alan === 'sofor_tel' || $alan === 'sofor_not') $ek[$alan] = $v['yeni']; else $ana[$alan] = $v['yeni'];
    }
    // ozet_hash boşaltılır: ajanın okuduğu satır "değişmemiş" sayılıp atlanmasın.
    if ($ana) $pdo->prepare('UPDATE sebo_yukleme_fisleri SET ' . implode(', ', array_map(static fn(string $k): string => "$k = ?", array_keys($ana))) . ", ozet_hash = '' WHERE sebo_ref = ?")
        ->execute([...array_values($ana), (int)$r['hedef_ref']]);
    if ($ek && sebo_yukleme_ek_hazir($pdo)) $pdo->prepare('UPDATE sebo_yukleme_ek SET ' . implode(', ', array_map(static fn(string $k): string => "$k = ?", array_keys($ek))) . ' WHERE sebo_ref = ?')
        ->execute([...array_values($ek), (int)$r['hedef_ref']]);
}

/**
 * SEBO kart listesi (seçim kutuları): SEBO'nun kendi kartları; eşlenmişse bizim kart adımız (ekranların geri kalanıyla aynı ad).
 * Pasif / silinmiş kart yalnız kayıtta zaten seçiliyse gelir. @return array<int,string> sebo_ref → ad, ada göre sıralı
 */
function sebo_duzeltme_kartlar(PDO $pdo, string $tur, int $secili = 0): array
{
    $st = $pdo->prepare('SELECT sebo_ref FROM sebo_kartlar WHERE tur = ? AND sebo_ref > 0 AND ((silindi = 0 AND pasif = 0) OR sebo_ref = ?)');
    $st->execute([$tur, $secili]);
    $refler = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    $o = [];
    foreach (array_chunk($refler, 500) as $p) {
        $k = sebo_palet_kart_cozum($pdo, array_map(static fn(int $r): array => ['k' => $r], $p), [[$tur, 'k']])[$tur] ?? [];
        foreach ($k as $r => $v) $o[(int)$r] = (string)($v['eslesen'] ?? '') !== '' ? (string)$v['eslesen'] : ($v['ad'] !== '' ? $v['ad'] : $v['kod']);
    }
    // Aynı ada düşen farklı kartlar ayırt edilebilsin.
    $say = array_count_values($o);
    foreach ($o as $r => $ad) if ($say[$ad] > 1) $o[$r] = $ad . ' (#' . $r . ')';
    if ($secili > 0 && !isset($o[$secili])) $o[$secili] = '#' . $secili;
    uasort($o, static fn(string $a, string $b): int => strcmp(sebo_fold($a), sebo_fold($b)));
    return $o;
}
