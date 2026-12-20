<?php
// =========================================================
// config/mail_view.php — Mail Merkezi ortak yardımcılar: tek mesaj + ACL, durum değişiklikleri, biçimlendirme (liste: mail_webmail.php)
//
// HER sorgu çağıranın verdiği görünür hesap listesiyle ($hesapIds) sınırlıdır — bu liste
// mail_gorunur_hesap_idleri()'nden gelir (fail-closed). Boş liste = hiçbir şey döner.
// Mesaj id → hesap → ACL zinciri mail_mesaj_getir()'de; yetkisiz erişim "yok" gibi görünür (varlık sızmaz).
// =========================================================
declare(strict_types=1);

const MAIL_SAYFA_BOYUTU = 30;

/** LIKE joker karakterlerini kaçırır (kaçış karakteri '!'). */
function mail_like(string $q): string { return '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q) . '%'; }

/**
 * Önceden senkron edilmiş kayıtları DB'de değiştirmeden ekranda UTF-8 düzeltmesiyle göster.
 * MIME çözücüdeki aynı dar kapsamlı onarım; hesap ACL/filtre/UID alanları etkilenmez.
 */
function mail_gorunum_charset_duzelt(array $satir, array $alanlar): array
{
    foreach ($alanlar as $alan) {
        if (isset($satir[$alan]) && is_string($satir[$alan])) {
            $satir[$alan] = mail_mime_mojibake_duzelt($satir[$alan]);
        }
    }
    return $satir;
}

/** Gövde özeti: tek satır, kısaltılmış. */
function mail_oz(?string $metin, int $n = 110): string
{
    $t = trim((string)preg_replace('/\s+/u', ' ', (string)$metin));
    $t = (string)preg_replace('/^(>\s*)+/', '', $t);
    return mb_strlen($t) > $n ? mb_substr($t, 0, $n - 1) . '…' : $t;
}

function mail_boyut_fmt(int $b): string
{
    if ($b >= 1048576) return number_format($b / 1048576, 1, ',', '.') . ' MB';
    if ($b >= 1024) return number_format($b / 1024, 0, ',', '.') . ' KB';
    return $b . ' B';
}

/** Çalıştırılabilir / betik / aktif içerik taşıyabilen ek türleri (indirmede uyarı + octet-stream zorlaması). */
function mail_ek_tehlikeli(string $ad, string $mime = ''): bool
{
    static $uzanti = ['exe', 'com', 'bat', 'cmd', 'scr', 'pif', 'msi', 'msp', 'js', 'jse', 'vbs', 'vbe', 'wsf', 'wsh', 'ps1', 'psm1', 'jar',
        'hta', 'cpl', 'lnk', 'reg', 'dll', 'sys', 'html', 'htm', 'xhtml', 'svg', 'xml', 'iso', 'img', 'dmg', 'apk', 'docm', 'xlsm', 'pptm',
        'dotm', 'xlam', 'ppam', 'sh', 'py', 'pl', 'php', 'asp', 'aspx', 'jsp', 'chm', 'inf', 'gadget', 'app', 'command', 'url', 'one', 'swf'];
    // Windows sondaki nokta/boşluğu kaydederken atar: "fatura.exe." / "fatura.exe  " → fatura.exe. pathinfo() bunlarda uzantıyı
    // BOŞ döndürüp uyarıyı atlatıyordu. Sıfır genişlikli / yön karakterleri de (eski kayıtlarda temizlenmemiş olabilir) atılır.
    $ad = (string)preg_replace('/[\x{200b}-\x{200f}\x{202a}-\x{202e}\x{2066}-\x{2069}\x{feff}]/u', '', mb_scrub($ad, 'UTF-8'));
    $ad = (string)preg_replace('/[\s.\x{00a0}\x{3000}]+$/u', '', $ad);
    $uz = strtolower((string)pathinfo($ad, PATHINFO_EXTENSION));
    if (in_array($uz, $uzanti, true)) return true;
    return (bool)preg_match('#^(text/html|application/(x-)?(msdownload|javascript|x-sh|x-executable|vnd\.microsoft\.portable-executable|xhtml\+xml)|image/svg\+xml)#i', $mime);
}

/**
 * Tek mesaj + ACL. Hesap görünür değilse null (404 gibi davranılır — varlık sızmaz).
 * @param list<int> $hesapIds
 */
function mail_mesaj_getir(PDO $pdo, int $id, array $hesapIds): ?array
{
    if ($id <= 0 || !$hesapIds) return null;
    $st = $pdo->prepare('SELECT * FROM mail_messages WHERE id = ?');
    $st->execute([$id]);
    $m = $st->fetch(PDO::FETCH_ASSOC);
    if (!$m || !in_array((int)$m['account_id'], array_map('intval', $hesapIds), true)) return null;
    $m = mail_gorunum_charset_duzelt($m, ['subject', 'from_name', 'body_text', 'body_html_safe']);
    $m['to_list'] = json_decode((string)$m['to_addrs'], true) ?: [];
    $m['cc_list'] = json_decode((string)$m['cc_addrs'], true) ?: [];
    $m['ekler']   = json_decode((string)$m['attachments_json'], true) ?: [];
    return $m;
}

/** Aynı konuşmadaki (thread) diğer mesajlar. */
function mail_thread_mesajlari(PDO $pdo, array $m, int $limit = 25): array
{
    if (empty($m['thread_id'])) return [];
    $st = $pdo->prepare('SELECT id, from_name, from_addr, subject, received_at FROM mail_messages
        WHERE account_id = ? AND thread_id = ? AND id <> ? ORDER BY received_at DESC, id DESC LIMIT ' . (int)$limit);
    $st->execute([(int)$m['account_id'], (int)$m['thread_id'], (int)$m['id']]);
    return array_map(static fn(array $r): array => mail_gorunum_charset_duzelt($r, ['subject', 'from_name']), $st->fetchAll(PDO::FETCH_ASSOC));
}

/** Okundu/okunmadı. Yalnız görünür hesaptaki mesaj; etkilenen satır sayısı döner. */
function mail_okundu_yaz(PDO $pdo, int $id, int $userId, bool $okundu, array $hesapIds): bool
{
    if (!mail_mesaj_getir($pdo, $id, $hesapIds)) return false;
    if ($okundu) {
        $pdo->prepare('UPDATE mail_messages SET is_read = 1, read_by = ?, read_at = ? WHERE id = ? AND is_read = 0')->execute([$userId, date('Y-m-d H:i:s'), $id]);
    } else {
        $pdo->prepare('UPDATE mail_messages SET is_read = 0, read_by = NULL, read_at = NULL WHERE id = ?')->execute([$id]);
    }
    return true;
}

/** "Cevap bekliyor" ↔ "cevaplandı say" (elle). */
function mail_cevap_durumu_yaz(PDO $pdo, int $id, bool $bekliyor, array $hesapIds): bool
{
    if (!mail_mesaj_getir($pdo, $id, $hesapIds)) return false;
    if ($bekliyor) $pdo->prepare('UPDATE mail_messages SET needs_reply = 1, replied_at = NULL WHERE id = ?')->execute([$id]);
    else $pdo->prepare('UPDATE mail_messages SET needs_reply = 0, replied_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s'), $id]);
    return true;
}

/**
 * Toplu "cevaplandı say": yalnız görünür hesaptaki ve HÂLÂ cevap bekleyen mesajlar işaretlenir (başka durumdakilere dokunulmaz).
 * Tek tek mail_cevap_durumu_yaz() kullanılır (ACL orada); hepsi tek transaction.
 * @param list<int> $ids  @param list<int> $hesapIds
 * @return array{degisen:list<int>,atlanan:int}
 */
function mail_cevaplandi_toplu(PDO $pdo, array $ids, array $hesapIds, int $en = 200): array
{
    $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $i): bool => $i > 0))), 0, $en);
    $degisen = [];
    $own = !$pdo->inTransaction();
    if ($own) $pdo->beginTransaction();
    try {
        foreach ($ids as $id) {
            $m = mail_mesaj_getir($pdo, $id, $hesapIds);
            if ($m === null || (int)$m['needs_reply'] !== 1 || $m['replied_at'] !== null) continue;
            if (mail_cevap_durumu_yaz($pdo, $id, false, $hesapIds)) $degisen[] = $id;
        }
        if ($own) $pdo->commit();
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    return ['degisen' => $degisen, 'atlanan' => count($ids) - count($degisen)];
}

/** Hesap başına son senkron durumu (yalnız görünür hesaplar). @return array<int,array> */
function mail_senkron_durumlari(PDO $pdo, array $hesapIds): array
{
    if (!$hesapIds || !mail_tablo_var($pdo, 'mail_sync_state')) return [];
    $in = implode(',', array_fill(0, count($hesapIds), '?'));
    // Hesap başına YALNIZ gelen kutusu (sync_folder) durumu: Gönderilenler klasörü ayrı satırdır ve burayı ezmemeli.
    $st = $pdo->prepare("SELECT s.account_id, s.last_ok_at, s.last_error, s.consecutive_failures FROM mail_sync_state s
        JOIN mail_accounts a ON a.id = s.account_id AND a.sync_folder = s.folder WHERE s.account_id IN ($in)");
    $st->execute(array_map('intval', $hesapIds));
    $o = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $o[(int)$r['account_id']] = $r;
    return $o;
}


/** Liste zamanı: bugün → "14:05", bu yıl → "05.10 14:05", eski → "05.10.2025". */
function mail_zaman_fmt(?string $z): string
{
    $t = $z ? strtotime($z) : false;
    if ($t === false) return '';
    if (date('Y-m-d', $t) === date('Y-m-d')) return date('H:i', $t);
    if (date('Y', $t) === date('Y')) return date('d.m H:i', $t);
    return date('d.m.Y', $t);
}

/** Gönderen görünen adı. */
function mail_gonderen_adi(array $m): string
{
    $ad = trim((string)($m['from_name'] ?? ''));
    return $ad !== '' ? $ad : ((string)($m['from_addr'] ?? '') ?: '(bilinmeyen)');
}


/** mail.css / mail.js — yalnız mail sayfalarında (hesap_assets() emsali; style.css/app.js'e dokunmaz). */
function mail_assets(): void
{
    $v = @filemtime(dirname(__DIR__) . '/assets/mail.css') ?: time();
    echo '<link rel="stylesheet" href="assets/mail.css?v=' . $v . '">' . "\n";
}
function mail_scripts(): void
{
    $v = @filemtime(dirname(__DIR__) . '/assets/mail.js') ?: time();
    echo '<script src="assets/mail.js?v=' . $v . '" defer></script>' . "\n";
}

/** PRG yönlendirmesi (testte scripts/_mail_test_lib.php bunu istisna fırlatan sürümle önceden tanımlar; exit testi öldürürdü). */
if (!function_exists('mail_yonlendir')) {
    function mail_yonlendir(string $url): never { header('Location: ' . $url); exit; }
}

/**
 * Yanıtla / Tümünü yanıtla ön koşulları: sağlanmıyorsa kullanıcıya NEDEN söylenir, düğme çizilmez. Boş dize = yazılabilir.
 * (Gönderilmiş klasöründeki kendi mailine yanıt = asıl alıcılara gider; adres geçersizse yazma penceresi uyarır.)
 */
function mail_cevap_engeli(PDO $pdo, array $m): string
{
    $a = $pdo->prepare('SELECT is_active, smtp_pass_enc FROM mail_accounts WHERE id = ?'); $a->execute([(int)$m['account_id']]);
    $h = $a->fetch(PDO::FETCH_ASSOC);
    if (!$h || (int)$h['is_active'] !== 1) return 'Hesap pasif. Önce Hesaplar ekranından hesabı etkinleştirin.';
    if (($h['smtp_pass_enc'] ?? '') === '') return 'Hesapta SMTP şifresi tanımlı değil. Hesaplar ekranından SMTP şifresini girin.';
    return '';
}


/** Kullanıcı Mail Merkezi'ni açabilir mi (mail.read / mail.admin / admin rolü)? Bilinemiyorsa null (rozet gösterilmez). */
function mail_kullanici_okuyabilir_mi(int $userId, PDO $pdo): ?bool
{
    if (!function_exists('user_permissions')) return null;
    $p = user_permissions($userId);
    if (in_array('mail.read', $p, true) || in_array('mail.admin', $p, true)) return true;
    try {
        $st = $pdo->prepare("SELECT 1 FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ? AND r.slug = 'admin' LIMIT 1");
        $st->execute([$userId]);
        return (bool)$st->fetchColumn();
    } catch (PDOException $e) {
        return null;
    }
}

/**
 * mail.php POST işlemleri (CSRF mail.php'de ÖNCEDEN doğrulanır). exit/header YOK → testte doğrudan çağrılır.
 * @param array{uid:int,hesapIds:list<int>,yonetici:bool,cevap:bool,send:bool,a:int,m:int,o:int} $c bağlam
 * @param array $g POST girdisi (güvenilmez; her alan ilgili fonksiyonda doğrulanır)
 * @param array $opt smtp/imap (test enjeksiyonu), simdi
 * @return array{ok:bool,mesaj:string,yasak:?string,o:?int} yasak doluysa çağıran forbidden() verir; o doluysa o giden kaydına yönlendir
 */
function mail_post_isle(PDO $pdo, array $c, string $islem, array $g = [], array $opt = []): array
{
    $uid = (int)$c['uid']; $hesapIds = $c['hesapIds']; $mId = (int)($c['m'] ?? 0); $oId = (int)($c['o'] ?? 0); $aSecili = (int)($c['a'] ?? 0);
    $ok = false; $mesaj = ''; $yonlendirO = null;
    $yasak = static fn(string $m): array => ['ok' => false, 'mesaj' => '', 'yasak' => $m, 'o' => null];

    if ($islem === 'oku' || $islem === 'okunmadi') {
        $ok = mail_okundu_yaz($pdo, $mId, $uid, $islem === 'oku', $hesapIds);
        $mesaj = $ok ? ($islem === 'oku' ? 'Okundu olarak işaretlendi.' : 'Okunmadı olarak işaretlendi.') : 'Mesaj bulunamadı.';
    } elseif ($islem === 'cevap_bekliyor' || $islem === 'cevaplandi') {
        if (!$c['cevap']) return $yasak('Bu işlem için mail.reply yetkisi gerekir.');
        $ok = mail_cevap_durumu_yaz($pdo, $mId, $islem === 'cevap_bekliyor', $hesapIds);
        $mesaj = $ok ? ($islem === 'cevap_bekliyor' ? 'Cevap bekleyen olarak işaretlendi.' : 'Cevaplandı olarak işaretlendi.') : 'Mesaj bulunamadı.';
    } elseif ($islem === 'cevaplandi_toplu') {
        // "Cevap Bekleyen" klasörü: seçilenleri (ya da sayfadakilerin hepsini) tek seferde cevaplandı say.
        if (!$c['cevap']) return $yasak('Bu işlem için mail.reply yetkisi gerekir.');
        $ham = ($g['kapsam'] ?? '') === 'sayfa' ? explode(',', (string)($g['ids_sayfa'] ?? '')) : (array)($g['ids'] ?? []);
        $r = mail_cevaplandi_toplu($pdo, array_map('intval', array_filter($ham, 'is_scalar')), $hesapIds);
        $n = count($r['degisen']);
        $ok = $n > 0;
        $mesaj = $n > 0 ? "$n mail cevaplandı olarak işaretlendi." . ($r['atlanan'] > 0 ? " ({$r['atlanan']} mail zaten cevaplanmıştı ya da bulunamadı)" : '') : 'İşaretlenecek cevap bekleyen mail seçilmedi.';
        if ($n > 0) audit_log_event('mail_reply_mark_bulk', 'mail_messages', null, null, ['mesaj_idleri' => $r['degisen'], 'adet' => $n]);
    } elseif ($islem === 'cevap_gonder_onayli') {
        // Onaylanmış ama gönderim başlamamış (süreç kesilmiş) kaydı gönder — atomik sahiplenme yine uygulanır.
        if (!$c['send']) return $yasak('Göndermek için mail.send yetkisi gerekir.');
        if (mail_outbox_getir($pdo, $oId, $hesapIds) === null) return ['ok' => false, 'mesaj' => 'Kayıt bulunamadı.', 'yasak' => null, 'o' => null];
        mail_outbox_takili_isaretle($pdo, isset($opt['simdi']) ? (int)$opt['simdi'] : null);   // bayat onay (30 dk) önce geri alınır: eski formla gönderilemez
        $r = mail_outbox_gonder($pdo, $oId, $opt);
        $ok = $r['ok']; $mesaj = $r['mesaj']; $yonlendirO = $oId;
    } elseif ($islem === 'cevap_tekrar') {
        if (!$c['send']) return $yasak('Göndermek için mail.send yetkisi gerekir.');
        $r = mail_outbox_tekrar($pdo, $oId, $hesapIds, $uid, true, $opt);
        $ok = $r['ok']; $mesaj = $r['mesaj']; $yonlendirO = $oId;
    } elseif ($islem === 'cevap_belirsiz_gonderildi' || $islem === 'cevap_belirsiz_gonderilmedi') {
        if (!$c['send']) return $yasak('Bu karar için mail.send yetkisi gerekir.');
        $r = mail_outbox_belirsiz_coz($pdo, $oId, $hesapIds, $uid, true, $islem === 'cevap_belirsiz_gonderildi' ? 'gonderildi' : 'gonderilmedi');
        $ok = $r['ok']; $mesaj = $r['mesaj']; $yonlendirO = $oId;
    } elseif ($islem === 'cevap_iptal') {
        if (!$c['cevap'] && !$c['send']) return $yasak('Bu işlem için mail.reply veya mail.send yetkisi gerekir.');
        $r = mail_outbox_iptal($pdo, $oId, $hesapIds, $uid);
        $ok = $r['ok']; $mesaj = $r['mesaj'];
    } elseif ($islem === 'senkron') {
        // Kullanıcı yalnız KENDİ görünür hesabını senkronlar (senkron salt okunur; ACL = $hesapIds).
        if ($aSecili && in_array($aSecili, $hesapIds, true) && mail_crypto_hazir()) {
            $r = mail_sync_hesap($pdo, $aSecili, ['sure' => 20.0, 'limit' => 100, 'zorla' => true] + array_intersect_key($opt, ['istemci' => 1, 'kilit_dizin' => 1, 'simdi' => 1]));
            $ok = $r['ok'];
            $mesaj = $r['busy'] ? 'Bu hesap şu an başka bir süreç tarafından senkronlanıyor.'
                : ($r['ok'] ? "Senkron tamam: {$r['inserted']} yeni mail." . ($r['kalan'] > 0 ? " ({$r['kalan']} mail sonraki turda)" : '') : 'Senkron başarısız: ' . ($r['error'] ?? '?'));
            audit_log_event('mail_sync_manual', 'mail_accounts', $aSecili, null, ['inserted' => $r['inserted'], 'ok' => $r['ok'] ? 1 : 0]);
        } else {
            $mesaj = ($aSecili && in_array($aSecili, $hesapIds, true)) ? 'MAIL_MASTER_KEY tanımlı değil.' : 'Önce bir hesap seçin.';
        }
    }
    return ['ok' => $ok, 'mesaj' => $mesaj, 'yasak' => null, 'o' => $yonlendirO];
}
