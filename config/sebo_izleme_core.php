<?php
// =========================================================
// config/sebo_izleme_core.php — SEBO köprüsü Faz 4: Palet Fişleri kullanıcı kabul testi ve İZLEME (include-only)
//
// Yol haritası Faz 4 göstergeleri, mevcut tablolardan OKUNARAK üretilir (yeni kolon yok):
//   • içe alma: ajan nabzı, son senkron damgası, son tam okuma, ayna sayıları, son hata
//   • gönderim: dönemdeki işler (başarılı / tekrar deneme / belirsiz / kalıcı hata / iptal), başarı oranı, ortalama süre
//   • fiş durumları (taslak … eşitlendi / inceleme / çakışma / hata / SEBO'da silindi)
//   • FARK RAPORU: SEBO'ya gönderilmiş (REF'i olan) her fiş, SEBO aynasındaki (sebo_palet_fisleri/detaylari) hâliyle
//     gönderilen yük üzerinden karşılaştırılır (sebo_gonderim_karsilastir — ajanla AYNI kural). Fark türleri:
//       ayna_yok (SEBO'da yazıldı ama ayna okumasında görünmedi) · sebo_silindi · sebo_iptal · deger (alan farkı) · yuk (yük okunamadı)
//   • açık sorunlar: inceleme gerekli / çakışma / gönderim hatası / yanıtı bekleyen (takılı) fişler
//   • KABUL ÖLÇÜTÜ: açıklanmamış fark = 0 ve açık sorun = 0 (yol haritası: "fark raporu sıfır veya açıklanmış").
// Açıklama (sebo_izleme_aciklama) farkın İMZASINA bağlıdır: fark değişirse eski açıklama geçmez, yeniden açıklanır.
// Uzlaştırma (yalnız açık POST): SEBO'da silinen fiş → sebo_silindi; aynada geri gelip eşit olan → esitlendi. Alan farkında
// durum DEĞİŞMEZ (SEBO esastır; fark açıklanır). SEBO'ya hiçbir şey yazmaz, Firebird'e bağlanmaz.
// Yazan fonksiyonlar yetki KONTROL ETMEZ (uç: sebo_izleme_kaydet.php) ve audit yazar.
// Test: php scripts/sebo_izleme_smoke.php
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

require_once __DIR__ . '/sebo_kopru_core.php';   // Faz 1 köprü durumu + Faz 2 ayna + Faz 3 gönderim (hepsini yükler)

const SEBO_IZLEME_DONEMLER = [1, 7, 30, 90];     // gün
const SEBO_IZLEME_AYNA_BEKLEME_SN = 900;         // eşitlenen fiş bu süre içinde aynada yoksa henüz fark sayılmaz (ajan okuması bekleniyor)
const SEBO_IZLEME_FIS_AZAMI = 1000;              // fark raporunda bakılan en yeni gönderilmiş fiş
const SEBO_IZLEME_IS_LISTE = 50;                 // ekranda son işler

// ---------------------------------------------------------------------------
// Kapılar (TEK yer; sayfa, yazma ucu ve menü aynı kapıyı çağırır)
// ---------------------------------------------------------------------------

/** Sayfa: yönetici ya da muhasebe.sebo_izleme.read (VARSAYILAN KAPALI). */
function sebo_izleme_can(): bool
{
    return function_exists('muhasebe_sayfa_can') && muhasebe_sayfa_can('sebo_izleme');
}

/** Fark açıkla + durumları uzlaştır: muhasebe.sebo_izleme.edit (VARSAYILAN KAPALI). */
function sebo_izleme_yaz_can(): bool
{
    return function_exists('muhasebe_sayfa_islem_can') && muhasebe_sayfa_islem_can('sebo_izleme', 'edit');
}

function sebo_izleme_donem(mixed $v): int
{
    $g = (int)$v;
    return in_array($g, SEBO_IZLEME_DONEMLER, true) ? $g : 7;
}

// ---------------------------------------------------------------------------
// Fark raporu
// ---------------------------------------------------------------------------

/** Fark imzası: tür + fark satırları (sıralı). Fark değişirse imza değişir → eski açıklama geçmez. */
function sebo_izleme_imza(string $tur, array $farklar): string
{
    return sha1($tur . "\n" . implode("\n", $farklar));
}

/** Ayna başlık satırını sebo_gonderim_karsilastir'ın beklediği BÜYÜK harfli SEBO kolon biçimine çevirir. */
function sebo_izleme_ayna_baslik(array $r): array
{
    return ['REF' => (int)$r['sebo_ref'], 'TARIH' => $r['tarih'], 'BELGE_NO' => $r['belge_no'], 'PARTI_NO' => $r['parti_no'], 'CARI_REF' => $r['cari_ref'],
        'PALET_REF' => $r['palet_ref'], 'PLT_DARA' => $r['plt_dara'], 'ACIKLAMA' => $r['aciklama'], 'ACIKLAMA2' => $r['aciklama2'],
        'SUBE_REF' => $r['sube_ref'], 'USER_NAME' => $r['user_name']];
}

/** @return list<array<string,mixed>> */
function sebo_izleme_ayna_detay(array $satirlar): array
{
    return array_map(static fn(array $d): array => ['REF' => (int)$d['sebo_ref'], 'CARI_REF' => $d['cari_ref'], 'STOK_REF' => $d['stok_ref'], 'AMBALAJ_REF' => $d['ambalaj_ref'],
        'AMB_DARA' => $d['amb_dara'], 'ADET' => $d['adet'], 'DARALI' => $d['darali'], 'DARA' => $d['dara'], 'SAFI' => $d['safi']], $satirlar);
}

/**
 * SEBO'ya gönderilmiş (REF'i bilinen) fişlerin SEBO aynasıyla karşılaştırması. Ayna tabloları yoksa boş.
 * @return list<array{fis_id:int,tarih:string,parti_no:string,durum:string,sebo_ref:int,sebo_belge_no:?int,esitlenme:?string,
 *                    tur:string,farklar:list<string>,imza:string,aciklama:?array<string,mixed>,ayna_degisme:?string}>
 *         Yalnız farkı olan fişler döner (eşit ve henüz beklenen fişler dönmez). $hepsi=true: eşit olanlar da 'tur' => 'esit' ile döner.
 */
function sebo_izleme_farklar(PDO $pdo, bool $hepsi = false, ?int $simdi = null): array
{
    if (!sebo_gonderim_hazir($pdo) || !sebo_palet_hazir($pdo)) return [];
    $simdi ??= time();
    $fisler = $pdo->query('SELECT id, tarih, parti_no, durum, sebo_ref, sebo_belge_no, gonderim_yuku, gonderim_zamani, esitlenme_zamani FROM sebo_gonderim_fisleri'
        . ' WHERE sebo_ref IS NOT NULL ORDER BY id DESC LIMIT ' . SEBO_IZLEME_FIS_AZAMI)->fetchAll(PDO::FETCH_ASSOC);
    if (!$fisler) return [];
    $refler = array_values(array_unique(array_map(static fn(array $f): int => (int)$f['sebo_ref'], $fisler)));
    $ayna = $detay = [];
    foreach (array_chunk($refler, 500) as $parca) {
        $yer = implode(',', array_fill(0, count($parca), '?'));
        $st = $pdo->prepare("SELECT * FROM sebo_palet_fisleri WHERE sebo_ref IN ($yer)");
        $st->execute($parca);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $ayna[(int)$r['sebo_ref']] = $r;
        $st = $pdo->prepare("SELECT * FROM sebo_palet_detaylari WHERE belge_ref IN ($yer) ORDER BY sebo_ref");
        $st->execute($parca);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $detay[(int)$r['belge_ref']][] = $r;
    }
    $aciklamalar = [];
    if (sebo_izleme_hazir($pdo)) {
        $ids = array_map(static fn(array $f): int => (int)$f['id'], $fisler);
        foreach (array_chunk($ids, 500) as $parca) {
            $st = $pdo->prepare('SELECT * FROM sebo_izleme_aciklama WHERE fis_id IN (' . implode(',', array_fill(0, count($parca), '?')) . ')');
            $st->execute($parca);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $aciklamalar[(int)$r['fis_id']][(string)$r['imza']] = $r;
        }
    }
    $o = [];
    foreach ($fisler as $f) {
        $ref = (int)$f['sebo_ref'];
        $a = $ayna[$ref] ?? null;
        $tur = 'esit';
        $farklar = [];
        $yuk = json_decode((string)$f['gonderim_yuku'], true);
        if (!is_array($yuk) || !is_array($yuk['baslik'] ?? null) || !is_array($yuk['detay'] ?? null)) {
            $tur = 'yuk';
            $farklar = ['Gönderilen yük okunamadı; karşılaştırma yapılamıyor.'];
        } elseif ($a === null) {
            // Henüz aynada değil: yeni gönderildiyse ajan okuması bekleniyor (fark değil); süre geçtiyse fark.
            $t = (string)($f['esitlenme_zamani'] ?: $f['gonderim_zamani']);
            if ($t !== '' && $simdi - (int)strtotime($t) <= SEBO_IZLEME_AYNA_BEKLEME_SN) {
                $tur = 'bekleniyor';
            } else {
                $tur = 'ayna_yok';
                $farklar = ['REF ' . $ref . ' SEBO palet fişi aynasında yok (ajan okuması gecikti ya da kayıt SEBO\'da görünmüyor).'];
            }
        } elseif ((int)$a['silindi'] === 1) {
            $tur = 'sebo_silindi';
            $farklar = ['Fiş SEBO\'da silinmiş (ayna ' . ($a['degisme'] ? date('d.m.Y H:i', (int)strtotime((string)$a['degisme'])) : '') . ').'];
        } else {
            $farklar = sebo_gonderim_karsilastir($yuk, sebo_izleme_ayna_baslik($a), sebo_izleme_ayna_detay($detay[$ref] ?? []),
                $f['sebo_belge_no'] !== null ? (int)$f['sebo_belge_no'] : null);
            if ((int)$a['iptal'] === 1) { $tur = 'sebo_iptal'; array_unshift($farklar, 'Fiş SEBO\'da iptal işaretli (USER_ACT ' . trim((string)$a['user_act']) . ').'); }
            elseif ($farklar) $tur = 'deger';
        }
        if (!$hepsi && in_array($tur, ['esit', 'bekleniyor'], true)) continue;
        $imza = sebo_izleme_imza($tur, $farklar);
        $o[] = [
            'fis_id' => (int)$f['id'], 'tarih' => (string)$f['tarih'], 'parti_no' => (string)$f['parti_no'], 'durum' => (string)$f['durum'],
            'sebo_ref' => $ref, 'sebo_belge_no' => $f['sebo_belge_no'] !== null ? (int)$f['sebo_belge_no'] : null,
            'esitlenme' => $f['esitlenme_zamani'] !== null ? (string)$f['esitlenme_zamani'] : null,
            'tur' => $tur, 'farklar' => $farklar, 'imza' => $imza,
            'aciklama' => in_array($tur, ['esit', 'bekleniyor'], true) ? null : ($aciklamalar[(int)$f['id']][$imza] ?? null),
            'ayna_degisme' => $a['degisme'] ?? null,
        ];
    }
    return $o;
}

function sebo_izleme_tur_etiket(string $t): string
{
    return ['esit' => 'Eşit', 'bekleniyor' => 'Ayna bekleniyor', 'ayna_yok' => 'Aynada yok', 'sebo_silindi' => 'SEBO\'da silindi',
            'sebo_iptal' => 'SEBO\'da iptal', 'deger' => 'Alan farkı', 'yuk' => 'Yük okunamadı'][$t] ?? $t;
}

/**
 * Açık sorunlar (insan işi bekleyen fişler): inceleme gerekli · çakışma · gönderim hatası · yanıtı beklenen (takılı) gönderim.
 * @return list<array{fis_id:int,tarih:string,parti_no:string,durum:string,mesaj:string,is_durum:?string,deneme:int,hata:string}>
 */
function sebo_izleme_sorunlar(PDO $pdo, ?int $simdi = null): array
{
    if (!sebo_gonderim_hazir($pdo)) return [];
    $simdi ??= time();
    $st = $pdo->prepare('SELECT f.id, f.tarih, f.parti_no, f.durum, f.son_mesaj, f.gonderim_zamani, j.durum AS is_durum, j.deneme, j.hata_ozet, j.guncelleme AS is_guncelleme'
        . ' FROM sebo_gonderim_fisleri f LEFT JOIN sebo_sync_jobs j ON j.id = f.son_is_id'
        . ' WHERE f.durum IN (?, ?, ?, ?, ?) ORDER BY f.id DESC LIMIT 500');
    $st->execute([SeboKayitDurumu::INCELEME_GEREKLI, SeboKayitDurumu::CAKISMA, SeboKayitDurumu::GONDERIM_HATASI, SeboKayitDurumu::GONDERILIYOR, SeboKayitDurumu::DOGRULANIYOR]);
    $o = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $d = (string)$r['durum'];
        if (in_array($d, [SeboKayitDurumu::GONDERILIYOR, SeboKayitDurumu::DOGRULANIYOR], true)) {
            // Süren gönderim sorun değil; ajan yanıtı kilit süresini aştıysa (ya da iş belirsizse) takılı sayılır.
            $t = (string)($r['is_guncelleme'] ?: $r['gonderim_zamani']);
            if ((string)$r['is_durum'] !== SeboIsDurumu::BELIRSIZ && ($t === '' || $simdi - (int)strtotime($t) <= SEBO_GONDERIM_KILIT_SN)) continue;
        }
        $o[] = ['fis_id' => (int)$r['id'], 'tarih' => (string)$r['tarih'], 'parti_no' => (string)$r['parti_no'], 'durum' => $d,
                'mesaj' => (string)($r['son_mesaj'] ?? ''), 'is_durum' => $r['is_durum'] !== null ? (string)$r['is_durum'] : null,
                'deneme' => (int)($r['deneme'] ?? 0), 'hata' => (string)($r['hata_ozet'] ?? '')];
    }
    return $o;
}

// ---------------------------------------------------------------------------
// Göstergeler
// ---------------------------------------------------------------------------

/** @return array<string,mixed> */
function sebo_izleme_gostergeler(PDO $pdo, int $gun, ?int $simdi = null): array
{
    $simdi ??= time();
    $gun = sebo_izleme_donem($gun);
    $bas = date('Y-m-d H:i:s', $simdi - $gun * 86400);
    $o = ['gun' => $gun, 'baslangic' => $bas];

    // Köprü / içe alma
    $k = sebo_kopru_hazir($pdo) ? (sebo_kopru_satir($pdo) ?? []) : [];
    $nabiz = (string)($k['son_nabiz'] ?? '');
    $o['kopru'] = [
        'canli' => sebo_kopru_ajan_canli($k ?: null, $simdi),
        'calis' => ($k['durum_istek'] ?? 'dur') === 'calis',
        'son_nabiz' => $nabiz !== '' ? $nabiz : null,
        'nabiz_yas_sn' => $nabiz !== '' ? max(0, $simdi - (int)strtotime($nabiz)) : null,
        'ajan_surum' => (string)($k['ajan_surum'] ?? ''),
        'son_hata' => (string)($k['son_hata'] ?? ''),
        'son_hata_zaman' => $k['son_hata_zaman'] ?? null,
        'ajan_db' => sebo_kopru_hazir($pdo) ? sebo_gonderim_ajan_db($pdo) : '',
    ];
    $o['okuma'] = ['hazir' => sebo_palet_hazir($pdo)];
    if ($o['okuma']['hazir']) {
        $st = $pdo->prepare('SELECT son_ref, son_damga, son_uzlastirma, ozet FROM sebo_sync_state WHERE kapsam = ?');
        $st->execute(['palet']);
        $s = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        $say = static fn(string $q, array $p = []): int => (function () use ($pdo, $q, $p): int { $x = $pdo->prepare($q); $x->execute($p); return (int)$x->fetchColumn(); })();
        $o['okuma'] += [
            'son_damga' => $s['son_damga'] ?? null,
            'damga_yas_sn' => !empty($s['son_damga']) ? max(0, $simdi - (int)strtotime((string)$s['son_damga'])) : null,
            'son_tam' => $s['son_uzlastirma'] ?? null,
            'gunce' => isset($s['son_ref']) ? (int)$s['son_ref'] : null,
            'ozet' => (string)($s['ozet'] ?? ''),
            'aktif' => $say('SELECT COUNT(*) FROM sebo_palet_fisleri WHERE silindi = 0'),
            'silinen' => $say('SELECT COUNT(*) FROM sebo_palet_fisleri WHERE silindi = 1'),
            'donem_yeni' => $say('SELECT COUNT(*) FROM sebo_palet_fisleri WHERE ilk_gorulme >= ?', [$bas]),
            'donem_degisen' => $say('SELECT COUNT(*) FROM sebo_palet_fisleri WHERE degisme >= ? AND ilk_gorulme < ?', [$bas, $bas]),
        ];
    }

    // Gönderim (dönem: işin oluşturulma zamanı)
    $o['gonderim'] = ['hazir' => sebo_gonderim_hazir($pdo)];
    if ($o['gonderim']['hazir']) {
        $st = $pdo->prepare('SELECT durum, deneme, olusturma, guncelleme FROM sebo_sync_jobs WHERE yon = ? AND modul = ? AND olusturma >= ?');
        $st->execute([SeboYon::GONDERIM, SEBO_GONDERIM_MODUL, $bas]);
        $durum = array_fill_keys(array_keys(SeboIsDurumu::GECISLER), 0);
        $tekrarli = $denemeTop = 0;
        $sure = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $j) {
            $d = (string)$j['durum'];
            $durum[$d] = ($durum[$d] ?? 0) + 1;
            $denemeTop += (int)$j['deneme'];
            if ((int)$j['deneme'] > 1) $tekrarli++;
            if ($d === SeboIsDurumu::BASARILI) $sure[] = max(0, (int)strtotime((string)$j['guncelleme']) - (int)strtotime((string)$j['olusturma']));
        }
        $toplam = array_sum($durum);
        $biten = $durum[SeboIsDurumu::BASARILI] + $durum[SeboIsDurumu::KALICI_HATA];
        $fd = array_fill_keys(array_keys(SeboKayitDurumu::GECISLER), 0);
        foreach ($pdo->query('SELECT durum, COUNT(*) AS n FROM sebo_gonderim_fisleri GROUP BY durum')->fetchAll(PDO::FETCH_ASSOC) as $r) $fd[(string)$r['durum']] = (int)$r['n'];
        $ayar = sebo_gonderim_ayar($pdo);
        $o['gonderim'] += [
            'acik' => $ayar['acik'] === '1' && $ayar['hedef_db'] !== '', 'hedef_db' => $ayar['hedef_db'],
            'gunluk_sinir' => (int)$ayar['gunluk_sinir'], 'bugun' => sebo_gonderim_bugun_sayisi($pdo),
            'is_toplam' => $toplam, 'is_durum' => $durum, 'tekrarli' => $tekrarli, 'deneme_toplam' => $denemeTop,
            'basari_orani' => $biten > 0 ? round(100 * $durum[SeboIsDurumu::BASARILI] / $biten, 1) : null,
            'ort_sure_sn' => $sure ? (int)round(array_sum($sure) / count($sure)) : null,
            'fis_durum' => $fd,
            'cakisma_orani' => array_sum($fd) > 0 ? round(100 * $fd[SeboKayitDurumu::CAKISMA] / array_sum($fd), 1) : null,
        ];
    }

    // Fark + sorunlar + kabul ölçütü
    $farklar = sebo_izleme_farklar($pdo, false, $simdi);
    $acik = count(array_filter($farklar, static fn(array $f): bool => $f['aciklama'] === null));
    $sorun = sebo_izleme_sorunlar($pdo, $simdi);
    $o['fark'] = ['toplam' => count($farklar), 'acik' => $acik, 'aciklanmis' => count($farklar) - $acik];
    $o['sorun'] = count($sorun);
    $esitSay = ($o['gonderim']['fis_durum'][SeboKayitDurumu::ESITLENDI] ?? 0);
    $o['kabul'] = [
        'karsilaniyor' => $acik === 0 && count($sorun) === 0 && $esitSay > 0,
        'neden' => $esitSay === 0 ? 'Henüz SEBO\'ya gönderilip eşitlenen fiş yok.'
            : ($acik > 0 ? "$acik açıklanmamış fark var." : (count($sorun) > 0 ? count($sorun) . ' açık sorun var.' : 'Fark raporu sıfır ya da tamamı açıklanmış; açık sorun yok.')),
    ];
    return $o;
}

/** Son gönderim işleri (ekran için). @return list<array<string,mixed>> */
function sebo_izleme_son_isler(PDO $pdo, int $azami = SEBO_IZLEME_IS_LISTE): array
{
    if (!sebo_gonderim_hazir($pdo)) return [];
    $st = $pdo->prepare('SELECT j.id, j.yerel_id, j.durum, j.deneme, j.sebo_ref, j.sebo_belge_no, j.hata_kategori, j.hata_ozet, j.olusturma, j.guncelleme, f.parti_no'
        . ' FROM sebo_sync_jobs j LEFT JOIN sebo_gonderim_fisleri f ON f.id = j.yerel_id WHERE j.yon = ? AND j.modul = ? ORDER BY j.id DESC LIMIT ' . max(1, min(500, $azami)));
    $st->execute([SeboYon::GONDERIM, SEBO_GONDERIM_MODUL]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

// ---------------------------------------------------------------------------
// Yazanlar (yetki uçta; audit burada)
// ---------------------------------------------------------------------------

/** Farkı açıklar (fiş + o anki fark imzası). İmza artık güncel değilse reddeder (fark değişmiş). Boş açıklama = kaldır. */
function sebo_izleme_aciklama_kaydet(PDO $pdo, int $fisId, string $imza, string $aciklama, int $uid): string
{
    if (!sebo_izleme_hazir($pdo)) throw new InvalidArgumentException('Faz 4 tablosu kurulu değil (Şema Migrasyon › SEBO Köprüsü kartını yeniden çalıştırın).');
    if (!preg_match('/^[0-9a-f]{40}$/', $imza)) throw new InvalidArgumentException('Geçersiz fark imzası.');
    $guncel = null;
    foreach (sebo_izleme_farklar($pdo) as $f) if ($f['fis_id'] === $fisId) { $guncel = $f; break; }
    if ($guncel === null || $guncel['imza'] !== $imza) throw new InvalidArgumentException('Bu fark artık güncel değil (SEBO aynası değişti); sayfayı yenileyip yeniden açıklayın.');
    $metin = tr_buyuk(trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $aciklama) ?? ''));
    if (mb_strlen($metin) > 400) throw new InvalidArgumentException('Açıklama en çok 400 karakter.');
    $simdi = date('Y-m-d H:i:s');
    $eski = $guncel['aciklama'];
    if ($metin === '') {
        if ($eski === null) throw new InvalidArgumentException('Açıklama boş.');
        $pdo->prepare('DELETE FROM sebo_izleme_aciklama WHERE fis_id = ? AND imza = ?')->execute([$fisId, $imza]);
        if (function_exists('audit_log_event')) audit_log_event('sebo_fark_aciklama_sil', 'sebo_izleme', $fisId, ['aciklama' => (string)$eski['aciklama'], 'tur' => $guncel['tur']], null);
        return 'silindi';
    }
    if ($eski !== null) {
        $pdo->prepare('UPDATE sebo_izleme_aciklama SET aciklama = ?, updated_at = ?, updated_by = ? WHERE fis_id = ? AND imza = ?')->execute([$metin, $simdi, $uid ?: null, $fisId, $imza]);
    } else {
        $pdo->prepare('INSERT INTO sebo_izleme_aciklama (fis_id, imza, aciklama, created_at, created_by) VALUES (?, ?, ?, ?, ?)')->execute([$fisId, $imza, $metin, $simdi, $uid ?: null]);
    }
    if (function_exists('audit_log_event')) audit_log_event('sebo_fark_aciklama', 'sebo_izleme', $fisId, $eski !== null ? ['aciklama' => (string)$eski['aciklama']] : null,
        ['aciklama' => $metin, 'tur' => $guncel['tur'], 'sebo_ref' => $guncel['sebo_ref']]);
    return $eski !== null ? 'guncellendi' : 'eklendi';
}

/**
 * Durum uzlaştırması (yalnız açık POST): ayna SEBO'da silindi diyorsa esitlendi → sebo_silindi; fiş aynada geri gelip
 * eşitse sebo_silindi → esitlendi. Alan farkında durum değişmez. @return array{silindi:int,geri:int}
 */
function sebo_izleme_uzlastir(PDO $pdo, int $uid): array
{
    $silindi = $geri = 0;
    foreach (sebo_izleme_farklar($pdo, true) as $f) {
        $yol = null;
        if ($f['tur'] === 'sebo_silindi' && $f['durum'] === SeboKayitDurumu::ESITLENDI) $yol = [SeboKayitDurumu::ESITLENDI, SeboKayitDurumu::SEBO_SILINDI];
        elseif ($f['tur'] === 'esit' && $f['durum'] === SeboKayitDurumu::SEBO_SILINDI) $yol = [SeboKayitDurumu::SEBO_SILINDI, SeboKayitDurumu::ESITLENDI];
        if ($yol === null) continue;
        $mesaj = $yol[1] === SeboKayitDurumu::SEBO_SILINDI ? 'Uzlaştırma: fiş SEBO\'da silinmiş.' : 'Uzlaştırma: fiş SEBO\'da yeniden görüldü ve eşit.';
        if (!sebo_gonderim_durum_yaz($pdo, $f['fis_id'], $yol, ['son_mesaj' => $mesaj])) continue;
        $yol[1] === SeboKayitDurumu::SEBO_SILINDI ? $silindi++ : $geri++;
        if (function_exists('audit_log_event')) audit_log_event('sebo_uzlastir', 'sebo_izleme', $f['fis_id'], ['durum' => $yol[0]], ['durum' => $yol[1], 'sebo_ref' => $f['sebo_ref']]);
    }
    return ['silindi' => $silindi, 'geri' => $geri];
}

/** Süreyi okunur yazar (sn → "45 sn" / "12 dk" / "3 sa" / "2 gün"). */
function sebo_izleme_sure(?int $sn): string
{
    if ($sn === null) return '—';
    if ($sn < 60) return $sn . ' sn';
    if ($sn < 3600) return (int)floor($sn / 60) . ' dk';
    if ($sn < 172800) return (int)floor($sn / 3600) . ' sa';
    return (int)floor($sn / 86400) . ' gün';
}
