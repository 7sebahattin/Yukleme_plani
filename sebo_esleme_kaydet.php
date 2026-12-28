<?php
// =========================================================
// sebo_esleme_kaydet.php — SEBO Eşleme: TÜM yazmaların TEK ucu (yalnız POST; GET → 405). Klasik form → set_flash + 303.
// Sıra: yöntem → require_login → csrf_check (yazmadan ÖNCE) → şema kapısı → sayfa kapısı → işleme göre kapı.
// İşlemler (`islem`): esle · kaldir (sebo_esleme_yaz_can = muhasebe.sebo_esleme.edit; esle + oto_esle sonrası o kartları bekleyen
//   eşleşmeyen palet fişleri yeniden denenir, don=palet_gecis → Palet geçişi sekmesine döner) ·
//   oto_esle (sebo_oto_esle_can = eşleme yazma + içerik ui.sebo.oto_esle; yeni kart açma ayrıca sebo_oto_izin(): cari/stok = hizli_kart_izin) ·
//   yeni_kart_ac (onaylı yeni kart: YALNIZ yönetici + eşleme yazma + kart açma izni; yalnız işaretlenen + onay penceresi onayı, sonra bekleyen fişler yeniden denenir) ·
//   ana_onay (kopma sonrası tek soru: hepsini aç) · ana_haric_temizle · ana_ac · ana_kapat (YALNIZ yönetici + eşleme yazma; config/sebo_ana_esleme.php) ·
//   kopru_calis · kopru_dur · kopru_tam · anahtar_uret (sebo_kopru_yonet_can = YALNIZ yönetici).
//   palet_gecis (temiz geçiş: yedek + "TEMİZ GEÇİŞ" onayı) · palet_esleme_ac / palet_esleme_kapat · palet_toplu_esle (YALNIZ yönetici; sekme palet_gecis).
// SEBO'ya (Firebird) hiçbir şey yazmaz; yalnız MySQL'deki sebo_esleme / sebo_kopru. Hepsi audit_log_event yazar (çekirdekte).
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/sebo_kopru_core.php';
require_once __DIR__ . '/config/sebo_oto_esleme.php';
require_once __DIR__ . '/config/sebo_ana_esleme.php';
require_once __DIR__ . '/config/sebo_palet_gecis.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Yalnızca POST.';
    exit;
}
$auth_user = require_login();
header('Cache-Control: no-store');
csrf_check($_POST['csrf'] ?? null);
if (!muhasebe_sayfa_can('sebo_esleme')) { forbidden(); }
$pdo = db();
$uid = (int)($auth_user['id'] ?? 0);
$islem = (string)($_POST['islem'] ?? '');
$tur = (string)($_POST['tur'] ?? '');
$git = static function (string $tip, string $mesaj, string $sekme) : never {
    set_flash($tip, $mesaj);
    $p = ['sekme' => $sekme];
    foreach (['suzgec', 'q'] as $k) if (isset($_POST[$k]) && is_string($_POST[$k]) && $_POST[$k] !== '') $p[$k] = mb_substr($_POST[$k], 0, 60);
    header('Location: sebo_esleme.php?' . http_build_query($p), true, 303);
    exit;
};
if (!sebo_kopru_hazir($pdo)) $git('error', 'SEBO köprüsü tabloları kurulmamış (Şema Migrasyon › SEBO Köprüsü).', 'ozet');

try {
    switch ($islem) {
        case 'esle':
            if (!sebo_esleme_yaz_can()) forbidden('SEBO eşlemesi düzenleme yetkiniz yok.');
            if (!sebo_kart_tur_gecerli($tur)) $git('error', 'Geçersiz tür.', 'ozet');
            $yerelId = (int)($_POST['yerel_id'] ?? 0);
            if ($yerelId <= 0 && preg_match('/#(\d{1,10})\s*$/', (string)($_POST['yerel'] ?? ''), $m)) $yerelId = (int)$m[1];
            if ($yerelId <= 0) $git('error', 'Listeden bir kart seçin.', $tur);
            $don = ($_POST['don'] ?? '') === 'palet_gecis' && sebo_kopru_yonet_can() ? 'palet_gecis' : $tur;
            $r = sebo_esleme_kaydet($pdo, $tur, (string)($_POST['anahtar'] ?? ''), $yerelId, ($_POST['birincil'] ?? '') === '1', (string)($_POST['notu'] ?? ''), $uid);
            sebo_ana_haric($pdo, $tur, (string)$r['yeni']['sebo_anahtar'], false);
            // Bu kartı bekleyen eşleşmeyen palet fişleri hemen yeniden denenir (eşleme kapalıysa dokunulmaz).
            $t = sebo_pe_eslesmeyen_tekrar($pdo, [[$tur, (string)$r['yeni']['sebo_anahtar']]], 8.0);
            $git('success', 'SEBO ' . (string)$r['yeni']['sebo_anahtar'] . ' eşlendi' . ((int)$r['yeni']['birincil'] === 1 ? ' (birincil).' : '.') . sebo_pe_tekrar_metni($t), $don);

        case 'oto_esle':
            if (!sebo_oto_esle_can()) forbidden('Otomatik eşleme yetkiniz yok.');
            $kapsam = (string)($_POST['kapsam'] ?? '');
            if (!isset(sebo_oto_kapsamlar()[$kapsam])) $git('error', 'Geçersiz kapsam.', 'ozet');
            @set_time_limit(300);
            $r = sebo_oto_esle($pdo, $kapsam, true, $uid, sebo_oto_izin());
            $t = $r['toplam'];
            $hatalar = [];
            foreach ($r['turler'] as $tt => $x) foreach ($x['hatalar'] as $hm) $hatalar[] = sebo_kart_turleri()[$tt][0] . ' · ' . $hm;
            $pt = $t['esle'] + $t['yeni'] > 0 ? sebo_pe_eslesmeyen_tekrar($pdo, null, 20.0) : ['aday' => 0];
            $git($t['hata'] > 0 ? 'error' : 'success', 'Otomatik eşleme: ' . $t['esle'] . ' kart mevcut karta eşlendi, ' . $t['yeni'] . ' yeni kart açılıp eşlendi'
                . ($t['atla'] > 0 ? ', ' . $t['atla'] . ' atlandı' : '') . ($t['hata'] > 0 ? ', ' . $t['hata'] . ' hata (' . implode(' · ', array_slice($hatalar, 0, 3)) . ')' : '') . '.'
                . sebo_pe_tekrar_metni($pt), 'ozet');

        case 'yeni_kart_ac':
            // Onaylı yeni kart: yalnız kullanıcının ekranda işaretleyip onay penceresinde onayladığı kartlar (onay=1 pencereden gelir).
            // Kapı: ekran (Palet geçişi sekmesi) gibi YALNIZ yönetici + eşleme yazma + kart açma izni (sebo_oto_izin, çekirdekte).
            if (!sebo_kopru_yonet_can() || !sebo_esleme_yaz_can()) forbidden('Yeni kartı yalnız yönetici açabilir.');
            $don = 'palet_gecis';
            if (($_POST['onay'] ?? '') !== '1') $git('error', 'Kartlar açılmadı: onay penceresi onaylanmadı.', $don);
            $secim = [];
            foreach (isset($_POST['sec']) && is_array($_POST['sec']) ? $_POST['sec'] : [] as $v) {
                if (!is_string($v) || !preg_match('/^([a-z]{2,12})\|([A-Za-z0-9._-]{1,40})$/', $v, $m)) continue;
                $secim[] = [$m[1], $m[2]];
            }
            if (!$secim) $git('error', 'Açılacak kart seçilmedi.', $don);
            @set_time_limit(120);
            $r = sebo_yeni_kart_ac_onayli($pdo, $secim, $uid, sebo_oto_izin());
            $t = $r['acilan'] ? sebo_pe_eslesmeyen_tekrar($pdo, array_map(static fn(array $a): array => [$a['tur'], $a['anahtar']], $r['acilan']), 20.0) : ['aday' => 0];
            $msj = count($r['acilan']) . ' kart bizde açıldı ve SEBO kartına bağlandı'
                . ($r['acilan'] ? ': ' . implode(', ', array_map(static fn(array $a): string => $a['ad'] . ($a['kod_farkli'] ? ' (SEBO kodu kullanılamadı, kod ' . $a['kod'] . ')' : ''), array_slice($r['acilan'], 0, 8))) . (count($r['acilan']) > 8 ? ' …' : '') : '') . '.'
                . ($r['hatalar'] ? ' Açılmayan ' . count($r['hatalar']) . ': ' . implode(' · ', array_slice($r['hatalar'], 0, 4)) . (count($r['hatalar']) > 4 ? ' …' : '') . '.' : '')
                . sebo_pe_tekrar_metni($t);
            $git($r['hatalar'] ? 'error' : 'success', $msj, $don);

        case 'kaldir':
            if (!sebo_esleme_yaz_can()) forbidden('SEBO eşlemesi düzenleme yetkiniz yok.');
            if (!sebo_kart_tur_gecerli($tur)) $git('error', 'Geçersiz tür.', 'ozet');
            $anahtar = trim((string)($_POST['anahtar'] ?? ''));
            $bagli = $pdo->prepare('SELECT sebo_anahtar FROM sebo_esleme WHERE tur = ? AND sebo_anahtar = ?');
            $bagli->execute([$tur, $anahtar]);
            $e = null;
            if (($a = $bagli->fetchColumn()) !== false) {
                sebo_ana_haric($pdo, $tur, (string)$a, true);   // bağ silinmeden ÖNCE: araya giren köprü turu yeniden bağlamasın
                try { $e = sebo_esleme_kaldir($pdo, $tur, (string)$a, $uid); } finally { if (!$e) sebo_ana_haric($pdo, $tur, (string)$a, false); }
            }
            $git($e ? 'success' : 'error', $e ? 'Eşleme kaldırıldı; bu kart kendiliğinden yeniden eşlenmez.' : 'Eşleme bulunamadı.', $tur);

        case 'ana_onay':
        case 'ana_haric_temizle':
        case 'ana_ac':
        case 'ana_kapat':
            if (!sebo_kopru_yonet_can() || !sebo_esleme_yaz_can()) forbidden('Yalnız yönetici.');
            if ($islem === 'ana_haric_temizle') {
                $n = sebo_ana_haric_temizle($pdo, $uid);
                $git('success', $n . ' kart yeniden kendiliğinden açılacaklar arasına alındı.', 'ozet');
            }
            if ($islem !== 'ana_onay') {
                sebo_ana_ac_kapat($pdo, $islem === 'ana_ac', $uid);
                $git('success', $islem === 'ana_ac' ? 'Kendiliğinden açma başlatıldı; köprünün sonraki turunda işlenir.' : 'Kendiliğinden açma durduruldu.', 'ozet');
            }
            @set_time_limit(120);
            $r = sebo_ana_soru_onayla($pdo, $uid);
            $git($r['hata'] > 0 ? 'error' : 'success', $r['acilan'] . ' kart bizde açıldı, ' . $r['eslenen'] . ' kart aynı adlı kartımıza bağlandı' . ($r['hata'] > 0 ? ', ' . $r['hata'] . ' kart açılamadı' : '')
                . ($r['kalan'] ? '. Süre yetmedi; kalanlar için yeniden basın.' : '.'), 'ozet');

        case 'kopru_calis':
        case 'kopru_dur':
            if (!sebo_kopru_yonet_can()) forbidden('Köprüyü yalnız yönetici çalıştırıp durdurabilir.');
            sebo_kopru_durum_ayarla($pdo, $islem === 'kopru_calis' ? 'calis' : 'dur', null, $uid);
            $git('success', $islem === 'kopru_calis' ? 'Köprü ÇALIŞ komutu verildi (ajan bir sonraki nabızda başlar).' : 'Köprü DUR komutu verildi (ajan Firebird okumayı bırakır).', 'kopru');

        case 'kopru_tam':
            if (!sebo_kopru_yonet_can()) forbidden('Yalnız yönetici.');
            sebo_kopru_durum_ayarla($pdo, null, true, $uid);
            $git('success', 'Tam yeniden okuma istendi.', 'kopru');

        case 'anahtar_uret':
            if (!sebo_kopru_yonet_can()) forbidden('Yalnız yönetici.');
            $anahtar = sebo_kopru_anahtar_uret($pdo, $uid);
            app_session_start();
            $_SESSION['sebo_kopru_yeni_anahtar'] = $anahtar;   // bir kez gösterilir (sayfa okuyup siler)
            $git('success', 'Yeni anahtar üretildi; eski anahtar geçersiz.', 'kopru');

        case 'palet_gecis':
            if (!sebo_kopru_yonet_can()) forbidden('Yalnız yönetici.');
            if (!sebo_pe_hazir($pdo)) $git('error', 'Palet eşleme tabloları kurulmamış (Şema Migrasyon › SEBO Palet Eşleme).', 'palet_gecis');
            @set_time_limit(300);
            $g = isset($_POST['g']) && is_array($_POST['g']) ? array_map('strval', $_POST['g']) : [];
            $r = sebo_gecis_calistir($pdo, $g, (string)($_POST['onay'] ?? ''), $uid, (string)($_POST['imza'] ?? ''));
            if (empty($r['ok'])) $git('error', 'Temiz geçiş yapılmadı: ' . (string)$r['hata'], 'palet_gecis');
            $parca = [];
            foreach ($r['silinen'] as $t => $n) $parca[] = $t . ' ' . (int)$n;
            $git(count($r['stok_iptal_hata']) > 0 ? 'error' : 'success', 'Temiz geçiş tamam. Silinen: ' . ($parca ? implode(', ', $parca) : 'yok')
                . ($r['stok_iptal'] > 0 ? '. İptal edilen stok giriş fişi: ' . (int)$r['stok_iptal'] : '')
                . (count($r['stok_iptal_hata']) > 0 ? '. İptal edilemeyen stok giriş fişi: ' . count($r['stok_iptal_hata']) : '') . '.', 'palet_gecis');

        case 'palet_esleme_ac':
        case 'palet_esleme_kapat':
        case 'palet_toplu_esle':
            if (!sebo_kopru_yonet_can()) forbidden('Yalnız yönetici.');
            if (!sebo_pe_hazir($pdo) || !sebo_palet_hazir($pdo)) $git('error', 'Palet eşleme tabloları kurulmamış (Şema Migrasyon › SEBO Palet Eşleme).', 'palet_gecis');
            if ($islem === 'palet_esleme_kapat') {
                sebo_pe_ayar_yaz($pdo, 'palet_esleme_acik', '0', $uid);
                audit_log_event('sebo_esleme_kapat', 'palet_fisleri', null, null, ['palet_esleme_acik' => 0]);
                $git('success', 'SEBO palet eşlemesi kapatıldı.', 'palet_gecis');
            }
            if ($islem === 'palet_esleme_ac') {
                if (!sebo_pe_yerel_kolonlar_var($pdo)) $git('error', 'Palet Fişleri kolonları eksik (Şema Migrasyon › Palet Fişleri).', 'palet_gecis');
                sebo_pe_ayar_yaz($pdo, 'palet_esleme_acik', '1', $uid);
                audit_log_event('sebo_esleme_ac', 'palet_fisleri', null, null, ['palet_esleme_acik' => 1]);
            } elseif (!sebo_pe_acik($pdo)) {
                $git('error', 'Önce eşlemeyi açın.', 'palet_gecis');
            }
            @set_time_limit(120);
            $top = ['islenen' => 0, 'eslesti' => 0, 'eslesmedi' => 0, 'hatali' => 0, 'iptal' => 0, 'silindi' => 0, 'diger' => 0];
            $bas = microtime(true);
            do {
                $r = sebo_pe_esle_bekleyen($pdo, SEBO_PE_TUR_AZAMI, max(1.0, 25 - (microtime(true) - $bas)));
                foreach ($top as $k => $_) $top[$k] += (int)$r[$k];
            } while ($r['kalan'] && $r['islenen'] > 0 && microtime(true) - $bas < 25);
            if ($r['kilitli']) $git('error', 'Eşleme şu an köprü tarafından çalışıyor; birkaç saniye sonra tekrar deneyin.', 'palet_gecis');
            // Toplu eşle: eşleşmeyen / hatalı kalan TÜM fişler zorla yeniden denenir (kart eşlemesi yeni düzeltilmiş olabilir).
            $son = 0;
            $tekrarKalan = true;
            while ($tekrarKalan && microtime(true) - $bas < 25) {
                $t = sebo_pe_isle($pdo, sebo_pe_tekrar_denenecekler($pdo, SEBO_PE_TUR_AZAMI + 1, $son), SEBO_PE_TUR_AZAMI, true, max(1.0, 25 - (microtime(true) - $bas)));
                foreach ($top as $k => $_) $top[$k] += (int)$t[$k];
                $tekrarKalan = $t['kalan'] && $t['islenen'] > 0;
                $son = $t['son_ref'];
            }
            $r['kalan'] = $r['kalan'] || $tekrarKalan;
            $git($top['hatali'] > 0 ? 'error' : 'success', ($islem === 'palet_esleme_ac' ? 'Eşleme açıldı. ' : '') . 'İşlenen ' . $top['islenen'] . ' fiş: ' . $top['eslesti'] . ' eşleşti, '
                . $top['eslesmedi'] . ' eşleşmedi (kart eşlemesi eksik), ' . $top['hatali'] . ' hatalı' . ($top['iptal'] + $top['silindi'] > 0 ? ', ' . ($top['iptal'] + $top['silindi']) . ' iptal/silindi' : '')
                . ($r['kalan'] ? '. Kalanlar köprünün sonraki turlarında işlenir (ya da tekrar Toplu eşle).' : '.'), 'palet_gecis');

        default:
            $git('error', 'Bilinmeyen işlem.', 'ozet');
    }
} catch (InvalidArgumentException | RuntimeException $e) {
    if ($e instanceof PDOException) {
        error_log('[sebo_esleme_kaydet] ' . $e->getMessage());
        $git('error', 'Veritabanı hatası (ayrıntı sunucu günlüğünde).', sebo_kart_tur_gecerli($tur) ? $tur : 'ozet');
    }
    $git('error', $e->getMessage(), sebo_kart_tur_gecerli($tur) ? $tur : (str_starts_with($islem, 'kopru') || $islem === 'anahtar_uret' ? 'kopru' : (str_starts_with($islem, 'palet_') ? 'palet_gecis' : 'ozet')));
}
