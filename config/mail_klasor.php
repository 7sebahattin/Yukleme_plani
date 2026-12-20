<?php
// =========================================================
// config/mail_klasor.php — Webmail (v2): IMAP klasör kaydı, ek klasör senkronu, sunucu uzlaşması ve
// kullanıcı işlemleri (okundu/okunmadı, yıldız, taşı, sil).
//
// Sahip kararı (2026-12-19): silme / taşıma / okundu işaretleri GERÇEK mail sunucusuna da yansır (Roundcube ile aynı görünür).
//  • Senkron yolu (mail_sync.php) salt okunur kalır (EXAMINE + BODY.PEEK). Sunucuya yazan komutlar YALNIZ
//    config/mail_imap_yaz.php içindedir; bu dosya onları yalnız kullanıcı işlemlerinde (mail_islem_*) çağırır.
//  • Satır SİLİNMEZ: taşımada satır YERİNDE güncellenir (COPYUID → yeni klasör/uidvalidity/uid) — sipariş defteri,
//    audit birleştirmeleri ve "Maili aç" bağlantıları mail id'sine bağlıdır. Eşleme yoksa / kalıcı silmede deleted_at dolar.
//  • Her şey mail_v2_hazir() ile korunur: şema kurulmadan hiçbir şey çalışmaz, eski davranış aynen sürer.
// =========================================================
declare(strict_types=1);

require_once __DIR__ . '/mail_v2_sema.php';
if (is_file(__DIR__ . '/mail_imap_yaz.php')) require_once __DIR__ . '/mail_imap_yaz.php';

const MAIL_KLASOR_LISTE_SN  = 21600;  // klasör listesi en çok 6 saatte bir tazelenir
const MAIL_UZLAS_SN         = 600;    // bayrak/silinme uzlaşması klasör başına en çok 10 dk'da bir
const MAIL_UZLAS_GUN        = 60;     // uzlaşma penceresi (son N gün)
const MAIL_EK_KLASOR_LIMIT  = 40;     // ek klasör başına çalıştırmada en çok mesaj
const MAIL_ISLEM_MAX        = 500;    // tek işlemde en çok mesaj

function mail_klasor_hazir(PDO $pdo): bool
{
    return function_exists('mail_v2_hazir') && mail_v2_hazir($pdo);
}

/** @return array<string,string> rol → ekran adı (sıra = ekrandaki sıra) */
function mail_klasor_rolleri(): array
{
    return ['inbox' => 'Gelen', 'drafts' => 'Taslaklar', 'sent' => 'Gönderilmiş', 'archive' => 'Arşiv', 'junk' => 'İstenmeyen', 'trash' => 'Çöp'];
}

function mail_klasor_rol_sira(string $rol): int
{
    $i = array_search($rol, array_keys(mail_klasor_rolleri()), true);
    return $i === false ? 50 : (int)$i;
}

/** Klasör adından rol tahmini (SPECIAL-USE yoksa). mail_imap_yaz.php'deki tahmin varsa onu kullanır. */
function mail_klasor_rol(string $ad, ?string $ozel): string
{
    if (function_exists('mail_klasor_rol_tahmin')) return mail_klasor_rol_tahmin($ad, $ozel);
    if ($ozel !== null && isset(mail_klasor_rolleri()[$ozel])) return $ozel;
    $son = mb_strtolower((string)preg_replace('/^.*[.\/]/u', '', $ad));
    if (strcasecmp($ad, 'INBOX') === 0) return 'inbox';
    $tablo = ['sent' => ['sent', 'sent items', 'sent messages', 'gönderilmiş', 'gönderilenler', 'gönderilen'], 'trash' => ['trash', 'deleted items', 'deleted messages', 'çöp', 'çöp kutusu'],
        'drafts' => ['drafts', 'draft', 'taslak', 'taslaklar'], 'junk' => ['junk', 'spam', 'istenmeyen', 'junk e-mail'], 'archive' => ['archive', 'archives', 'arşiv']];
    foreach ($tablo as $rol => $adlar) if (in_array($son, $adlar, true)) return $rol;
    return 'custom';
}

/** Ekranda gösterilecek klasör adı: rol adı ya da son bileşen (INBOX. öneki atılır). */
function mail_klasor_gorunen_ad(array $k): string
{
    $roller = mail_klasor_rolleri();
    if (isset($roller[$k['role'] ?? ''])) return $roller[$k['role']];
    $ad = (string)$k['name'];
    $ay = (string)($k['delimiter'] ?? '');
    if ($ay !== '' && stripos($ad, 'INBOX' . $ay) === 0) $ad = substr($ad, 5 + strlen($ay));
    return $ad;
}

/**
 * Hesabın klasörleri (ekran sırası: roller, sonra özel klasörler ada göre). Hazır değilse [].
 * @return list<array<string,mixed>>
 */
function mail_klasorler(PDO $pdo, int $hesapId): array
{
    if (!mail_klasor_hazir($pdo)) return [];
    $st = $pdo->prepare('SELECT * FROM mail_folders WHERE account_id = ? ORDER BY sort_order, name');
    $st->execute([$hesapId]);
    $r = $st->fetchAll(PDO::FETCH_ASSOC);
    usort($r, static fn($a, $b) => [mail_klasor_rol_sira((string)$a['role']), mb_strtolower((string)$a['name'])] <=> [mail_klasor_rol_sira((string)$b['role']), mb_strtolower((string)$b['name'])]);
    return $r;
}

/** Hesabın rolü $rol olan klasör adı (hesap kolonları önce, sonra mail_folders). Yoksa null. */
function mail_klasor_rol_adi(PDO $pdo, int $hesapId, string $rol): ?string
{
    $kolon = ['inbox' => 'sync_folder', 'sent' => 'sent_folder', 'trash' => 'trash_folder', 'drafts' => 'drafts_folder', 'junk' => 'junk_folder', 'archive' => 'archive_folder'][$rol] ?? null;
    if ($kolon !== null && ($kolon === 'sync_folder' || $kolon === 'sent_folder' || mail_klasor_hazir($pdo))) {
        $st = $pdo->prepare("SELECT $kolon FROM mail_accounts WHERE id = ?");
        $st->execute([$hesapId]);
        $v = trim((string)$st->fetchColumn());
        if ($v !== '') return $v;
    }
    if (!mail_klasor_hazir($pdo)) return null;
    $st = $pdo->prepare('SELECT name FROM mail_folders WHERE account_id = ? AND role = ? ORDER BY id LIMIT 1');
    $st->execute([$hesapId, $rol]);
    $v = $st->fetchColumn();
    return $v === false ? null : (string)$v;
}

/**
 * Sunucudaki klasör listesini mail_folders'a işler (ekle/güncelle/sunucuda olmayanı sil). Rolü belli olup hesapta boş olan
 * trash/drafts/junk/archive (ve sent) kolonlarını doldurur. Yeni klasör varsayılan sync_enabled=1.
 * @param list<array{ad:string,ayirac:?string,nitelik?:list<string>,ozel:?string,secilebilir:bool}> $liste
 * @return array{eklenen:int,guncellenen:int,silinen:int}
 */
function mail_klasor_kaydet(PDO $pdo, array $h, array $liste, string $simdi): array
{
    $hid = (int)$h['id'];
    $sonuc = ['eklenen' => 0, 'guncellenen' => 0, 'silinen' => 0];
    $mevcut = [];
    $st = $pdo->prepare('SELECT id, name_hash, role FROM mail_folders WHERE account_id = ?');
    $st->execute([$hid]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $mevcut[$r['name_hash']] = $r;
    $gorulen = [];
    $rolKolon = ['sent' => 'sent_folder', 'trash' => 'trash_folder', 'drafts' => 'drafts_folder', 'junk' => 'junk_folder', 'archive' => 'archive_folder'];
    $hesapKol = [];
    foreach ($liste as $k) {
        $ad = (string)($k['ad'] ?? '');
        if ($ad === '' || mb_strlen($ad) > 190 || preg_match('/[\r\n\0]/', $ad)) continue;
        $hash = mail_v2_klasor_hash($ad);
        if (isset($gorulen[$hash])) continue;
        $gorulen[$hash] = true;
        $ozel = $k['ozel'] ?? null;
        $rol = strcasecmp($ad, (string)$h['sync_folder']) === 0 ? 'inbox' : mail_klasor_rol($ad, $ozel);
        $secilebilir = !empty($k['secilebilir']) ? 1 : 0;
        $ay = $k['ayirac'] ?? null;
        if (isset($mevcut[$hash])) {
            $pdo->prepare('UPDATE mail_folders SET name = ?, delimiter = ?, special_use = ?, role = ?, selectable = ?, last_list_at = ? WHERE id = ?')
                ->execute([$ad, $ay, $ozel, $rol, $secilebilir, $simdi, (int)$mevcut[$hash]['id']]);
            $sonuc['guncellenen']++;
        } else {
            $pdo->prepare('INSERT INTO mail_folders (account_id, name, name_hash, delimiter, special_use, role, sync_enabled, selectable, sort_order, last_list_at, created_at) VALUES (?, ?, ?, ?, ?, ?, 1, ?, 0, ?, ?)')
                ->execute([$hid, $ad, $hash, $ay, $ozel, $rol, $secilebilir, $simdi, $simdi]);
            $sonuc['eklenen']++;
        }
        if (isset($rolKolon[$rol]) && $secilebilir && !isset($hesapKol[$rolKolon[$rol]])) $hesapKol[$rolKolon[$rol]] = $ad;
    }
    // Sunucuda artık olmayan klasör kaydı silinir (mesaj satırlarına DOKUNULMAZ; uzlaşma onları deleted_at ile işaretler).
    foreach ($mevcut as $hash => $r) {
        if (isset($gorulen[$hash])) continue;
        $pdo->prepare('DELETE FROM mail_folders WHERE id = ?')->execute([(int)$r['id']]);
        $sonuc['silinen']++;
    }
    // Hesapta boş olan rol kolonları doldurulur (kullanıcının elle yazdığı değer EZİLMEZ).
    foreach ($hesapKol as $kol => $ad) {
        $pdo->prepare("UPDATE mail_accounts SET $kol = ? WHERE id = ? AND ($kol IS NULL OR $kol = '')")->execute([$ad, $hid]);
    }
    return $sonuc;
}

/** Yazıcı (yazma komutları olan) IMAP istemcisine bağlan — test enjeksiyonu $opt['yazici']. */
function mail_klasor_yazici(array $h, array $opt = [])
{
    if (isset($opt['yazici'])) return ($opt['yazici'])($h);
    if (function_exists('mail_imap_yazici_baglan')) return mail_imap_yazici_baglan($h);
    throw new RuntimeException('IMAP yazma katmanı yüklü değil.');
}

/** @internal küçük durum dosyası (klasör listesi / uzlaşma zamanları) — şema gerektirmez. */
function mail_klasor_zaman_yolu(int $hesapId, ?string $dizin): string
{
    return rtrim($dizin ?? mail_depo_dizini(), '/') . '/.klasor_' . $hesapId . '.json';
}
function mail_klasor_zaman_oku(int $hesapId, ?string $dizin): array
{
    $y = mail_klasor_zaman_yolu($hesapId, $dizin);
    $v = is_file($y) ? json_decode((string)@file_get_contents($y), true) : null;
    return is_array($v) ? $v : [];
}
function mail_klasor_zaman_yaz(int $hesapId, array $v, ?string $dizin): void
{
    @file_put_contents(mail_klasor_zaman_yolu($hesapId, $dizin), json_encode($v), LOCK_EX);
}

/**
 * mail_sync_hesap() tarafından gelen kutusu + Gönderilenler'den SONRA çağrılır. Hata yutulur (not yazılır).
 *  1) klasör listesi (6 saatte bir ya da hiç yoksa) · 2) ek klasörlerin yeni mailleri · 3) bayrak + silinme uzlaşması.
 */
function mail_sync_ek_klasorler(PDO $pdo, array $h, array &$s, &$isaret, ?string $isaretDizin, int $simdiTs, string $simdi, float $bitis, array $opt): void
{
    if (!mail_klasor_hazir($pdo)) return;
    $hid = (int)$h['id'];
    $zaman = mail_klasor_zaman_oku($hid, $isaretDizin);
    // 1) klasör listesi
    $sayi = (int)$pdo->query('SELECT COUNT(*) FROM mail_folders WHERE account_id = ' . $hid)->fetchColumn();
    if ($sayi === 0 || $simdiTs - (int)($zaman['liste'] ?? 0) >= MAIL_KLASOR_LISTE_SN || !empty($opt['klasor_tazele'])) {
        $y = null;
        try {
            $y = mail_klasor_yazici($h, $opt);
            mail_klasor_kaydet($pdo, $h, $y->klasorListe(), $simdi);
            $zaman['liste'] = $simdiTs;
            mail_klasor_zaman_yaz($hid, $zaman, $isaretDizin);
        } catch (Throwable $e) {
            $s['notlar'][] = 'Klasör listesi alınamadı (gelen kutusu etkilenmedi): ' . mail_hata_metni($e);
        } finally {
            if (is_object($y) && method_exists($y, 'cikis')) $y->cikis();
        }
    }
    // 2) ek klasörler + 3) uzlaşma (tek bağlantı, salt okunur istemci)
    $atla = array_filter([strtolower((string)$h['sync_folder']), strtolower((string)($h['sent_folder'] ?? ''))]);
    $c = null;
    try {
        $c = isset($opt['istemci']) ? ($opt['istemci'])($h) : mail_imap_baglan($h);
        foreach (mail_klasorler($pdo, $hid) as $k) {
            if (microtime(true) > $bitis) { $s['notlar'][] = 'Zaman bütçesi doldu; diğer klasörler sonraki çalıştırmada okunacak.'; break; }
            $ad = (string)$k['name'];
            if ((int)$k['selectable'] !== 1) continue;
            $ana = in_array(strtolower($ad), $atla, true);
            if (!$ana && (int)$k['sync_enabled'] === 1) {
                $ks = ['fetched' => 0, 'inserted' => 0, 'skipped' => 0, 'kalan' => 0, 'notlar' => []];
                $ctx = ['klasor' => $ad, 'uidv' => 0, 'imlec' => null];
                try {
                    mail_sync_durum_oku($pdo, $hid, $ad);
                    mail_sync_klasor_isle($pdo, $h, $c, $ad, (string)$k['role'] === 'drafts', $ks, $isaret, $isaretDizin, $ctx, $simdiTs, $simdi, MAIL_EK_KLASOR_LIMIT, $bitis, true);
                    $pdo->prepare('UPDATE mail_sync_state SET last_ok_at = ?, last_error = NULL, consecutive_failures = 0 WHERE account_id = ? AND folder = ?')->execute([$simdi, $hid, $ad]);
                    $s['fetched'] += $ks['fetched']; $s['inserted'] += $ks['inserted']; $s['skipped'] += $ks['skipped'];
                } catch (Throwable $e) {
                    $s['notlar'][] = '"' . mail_klasor_gorunen_ad($k) . '" klasörü okunamadı: ' . mail_hata_metni($e);
                    try {
                        if ($ctx['imlec'] !== null && $ctx['uidv'] > 0 && $ctx['imlec'] > 0) mail_sync_imlec_yaz($pdo, $hid, $ad, (int)$ctx['uidv'], (int)$ctx['imlec'], $simdi);
                        $pdo->prepare('UPDATE mail_sync_state SET last_error = ?, consecutive_failures = consecutive_failures + 1, last_sync_at = ? WHERE account_id = ? AND folder = ?')->execute([mail_hata_metni($e), $simdi, $hid, $ad]);
                    } catch (Throwable $e2) { /* durum yazılamadı */ }
                    if (str_contains(strtolower(get_class($e)), 'imap') && !($e instanceof MailImapException && $e->kind === 'no')) throw $e;   // bağlantı koptu → diğerlerini deneme
                    continue;
                }
            }
            if ($ana || (int)$k['sync_enabled'] === 1) {
                $son = (int)($zaman['uzlas'][$ad] ?? 0);
                if ($simdiTs - $son >= MAIL_UZLAS_SN || !empty($opt['uzlas_zorla'])) {
                    try {
                        mail_klasor_uzlas($pdo, $h, $c, $ad, $simdiTs);
                        $zaman['uzlas'][$ad] = $simdiTs;
                    } catch (Throwable $e) {
                        $s['notlar'][] = '"' . mail_klasor_gorunen_ad($k) . '" sunucu durumu okunamadı: ' . mail_hata_metni($e);
                    }
                }
            }
        }
    } catch (Throwable $e) {
        $s['notlar'][] = 'Ek klasörler okunamadı (gelen kutusu etkilenmedi): ' . mail_hata_metni($e);
    } finally {
        if ($c instanceof MailImapClient) $c->cikis();
        mail_klasor_zaman_yaz($hid, $zaman, $isaretDizin);
    }
}

/**
 * Sunucu ↔ DB uzlaşması (son MAIL_UZLAS_GUN gün): sunucuda artık olmayan satır deleted_at alır (SİLİNMEZ), \Seen ve \Flagged
 * sunucudan okunur (Roundcube'da okunan mail burada da okundu görünür). Salt okunur komutlar (EXAMINE + UID SEARCH + FETCH FLAGS).
 * @return array{silinen:int,bayrak:int}
 */
function mail_klasor_uzlas(PDO $pdo, array $h, $c, string $klasor, int $simdiTs): array
{
    $hid = (int)$h['id'];
    $k = $c->klasorAc($klasor);
    $uidv = (int)$k['uidvalidity'];
    $st = $pdo->prepare('SELECT id, uid, imap_seen, is_read, flagged FROM mail_messages WHERE account_id = ? AND folder = ? AND uidvalidity = ? AND deleted_at IS NULL AND received_at >= ? ORDER BY uid');
    $st->execute([$hid, $klasor, $uidv, date('Y-m-d H:i:s', $simdiTs - MAIL_UZLAS_GUN * 86400)]);
    $satirlar = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $satirlar[(int)$r['uid']] = $r;
    if (!$satirlar) return ['silinen' => 0, 'bayrak' => 0];
    $sunucu = array_flip(array_map('intval', $c->uidAra('UID ' . min(array_keys($satirlar)) . ':*')));
    $silinen = 0; $bayrak = 0; $simdi = date('Y-m-d H:i:s', $simdiTs);
    $sil = $pdo->prepare('UPDATE mail_messages SET deleted_at = ? WHERE id = ? AND deleted_at IS NULL');
    $var = [];
    foreach ($satirlar as $uid => $r) {
        if (isset($sunucu[$uid])) { $var[] = $uid; continue; }
        $sil->execute([$simdi, (int)$r['id']]); $silinen += $sil->rowCount();
    }
    $guncelle = $pdo->prepare('UPDATE mail_messages SET imap_seen = ?, is_read = ?, flagged = ? WHERE id = ?');
    foreach (array_chunk($var, 300) as $parca) {
        foreach ($c->uidMeta($parca) as $uid => $meta) {
            if (!isset($satirlar[$uid])) continue;
            $fl = array_map('strtolower', (array)$meta['flags']);
            $seen = in_array('\\seen', $fl, true) ? 1 : 0;
            $yildiz = in_array('\\flagged', $fl, true) ? 1 : 0;
            $r = $satirlar[$uid];
            if ((int)$r['imap_seen'] === $seen && (int)$r['is_read'] === $seen && (int)$r['flagged'] === $yildiz) continue;
            $guncelle->execute([$seen, $seen, $yildiz, (int)$r['id']]); $bayrak++;
        }
    }
    return ['silinen' => $silinen, 'bayrak' => $bayrak];
}

// ─────────────────────────── Kullanıcı işlemleri (sunucuya YAZAR) ───────────────────────────

/**
 * İşlem için mesajları ACL ile yükler ve (hesap, klasör, uidvalidity) grubuna ayırır.
 * @param list<int> $ids @return array<string,array{hesap:int,klasor:string,uidv:int,satirlar:list<array>}>
 */
function mail_islem_gruplar(PDO $pdo, array $ids, array $hesapIds): array
{
    $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', $ids), static fn($i) => $i > 0))), 0, MAIL_ISLEM_MAX);
    $hesapIds = array_values(array_map('intval', $hesapIds));
    if (!$ids || !$hesapIds) return [];
    $st = $pdo->prepare('SELECT id, account_id, folder, uidvalidity, uid, is_read, flagged, message_id_hash FROM mail_messages WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')
        AND account_id IN (' . implode(',', array_fill(0, count($hesapIds), '?')) . ') AND deleted_at IS NULL');
    $st->execute(array_merge($ids, $hesapIds));
    $g = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $a = $r['account_id'] . '|' . $r['folder'] . '|' . $r['uidvalidity'];
        $g[$a] ??= ['hesap' => (int)$r['account_id'], 'klasor' => (string)$r['folder'], 'uidv' => (int)$r['uidvalidity'], 'satirlar' => []];
        $g[$a]['satirlar'][] = $r;
    }
    return $g;
}

/** @internal grup başına yazıcı bağlantısı + işlem; hesap kimliği çözülemezse istisna. */
function mail_islem_grup_calistir(PDO $pdo, array $grup, callable $is, array $opt)
{
    $h = isset($opt['hesap_cred']) ? ($opt['hesap_cred'])($grup['hesap']) : mail_hesap_cred_oku($grup['hesap'], $pdo);
    if ($h === null) throw new RuntimeException('Hesap kimlik bilgisi çözülemedi.');
    $y = mail_klasor_yazici($h, $opt);
    try {
        return $is($y, $h);
    } finally {
        if (is_object($y) && method_exists($y, 'cikis')) $y->cikis();
    }
}

/**
 * Okundu / okunmadı: sunucuda \Seen eklenir/kaldırılır, DB is_read + imap_seen güncellenir.
 * Sunucu hatası DB'yi DEĞİŞTİRMEZ (ekran ile Roundcube ayrışmasın); mesaj döner.
 * @return array{ok:bool,mesaj:string,sayi:int}
 */
function mail_islem_okundu(PDO $pdo, array $ids, array $hesapIds, int $uid, bool $okundu, array $opt = []): array
{
    return mail_islem_bayrak($pdo, $ids, $hesapIds, $uid, '\\Seen', $okundu, $opt);
}

function mail_islem_yildiz(PDO $pdo, array $ids, array $hesapIds, int $uid, bool $yildiz, array $opt = []): array
{
    return mail_islem_bayrak($pdo, $ids, $hesapIds, $uid, '\\Flagged', $yildiz, $opt);
}

/** @internal */
function mail_islem_bayrak(PDO $pdo, array $ids, array $hesapIds, int $uid, string $bayrak, bool $ekle, array $opt): array
{
    if (!mail_klasor_hazir($pdo)) return ['ok' => false, 'mesaj' => 'Webmail şeması kurulu değil (migrate.php › Mail Merkezi — Webmail).', 'sayi' => 0];
    $gruplar = mail_islem_gruplar($pdo, $ids, $hesapIds);
    if (!$gruplar) return ['ok' => false, 'mesaj' => 'Mail bulunamadı.', 'sayi' => 0];
    $n = 0; $hatalar = [];
    foreach ($gruplar as $g) {
        $uidler = array_map(static fn($r) => (int)$r['uid'], array_filter($g['satirlar'], static fn($r) => (int)$r['uid'] > 0));
        try {
            if ($uidler) mail_islem_grup_calistir($pdo, $g, static function ($y) use ($g, $uidler, $bayrak, $ekle) { $y->bayrakDegistir($g['klasor'], $uidler, $ekle, [$bayrak]); }, $opt);
        } catch (Throwable $e) {
            $hatalar[] = mail_hata_metni($e);
            continue;
        }
        $idler = array_map(static fn($r) => (int)$r['id'], $g['satirlar']);
        $in = implode(',', array_fill(0, count($idler), '?'));
        if ($bayrak === '\\Seen') {
            $pdo->prepare("UPDATE mail_messages SET is_read = ?, imap_seen = ?, read_by = ?, read_at = ? WHERE id IN ($in)")
                ->execute(array_merge([$ekle ? 1 : 0, $ekle ? 1 : 0, $ekle ? $uid : null, $ekle ? date('Y-m-d H:i:s') : null], $idler));
        } else {
            $pdo->prepare("UPDATE mail_messages SET flagged = ? WHERE id IN ($in)")->execute(array_merge([$ekle ? 1 : 0], $idler));
        }
        $n += count($idler);
    }
    if ($n > 0 && count($ids) > 1) audit_log_event($bayrak === '\\Seen' ? 'mail_mark_read' : 'mail_mark_flag', 'mail_messages', null, null, ['sayi' => $n, 'deger' => $ekle ? 1 : 0]);
    if ($hatalar) return ['ok' => $n > 0, 'mesaj' => ($n > 0 ? "$n mail işaretlendi; bazıları " : '') . 'sunucuya yazılamadı: ' . $hatalar[0], 'sayi' => $n];
    $et = $bayrak === '\\Seen' ? ($ekle ? 'okundu' : 'okunmadı') : ($ekle ? 'yıldızlı' : 'yıldızsız');
    return ['ok' => true, 'mesaj' => "$n mail $et olarak işaretlendi.", 'sayi' => $n];
}

/**
 * Taşı: sunucuda UID MOVE (yoksa COPY + \Deleted + UID EXPUNGE). COPYUID varsa satır yerinde güncellenir (id korunur);
 * yoksa satır deleted_at alır, hedef klasör senkronu maili yeniden içe alır.
 * @return array{ok:bool,mesaj:string,sayi:int}
 */
function mail_islem_tasi(PDO $pdo, array $ids, array $hesapIds, int $uid, string $hedef, array $opt = []): array
{
    if (!mail_klasor_hazir($pdo)) return ['ok' => false, 'mesaj' => 'Webmail şeması kurulu değil.', 'sayi' => 0];
    $hedef = trim($hedef);
    $gruplar = mail_islem_gruplar($pdo, $ids, $hesapIds);
    if (!$gruplar) return ['ok' => false, 'mesaj' => 'Mail bulunamadı.', 'sayi' => 0];
    $n = 0; $hatalar = [];
    foreach ($gruplar as $g) {
        $fk = $pdo->prepare('SELECT name FROM mail_folders WHERE account_id = ? AND name_hash = ? AND selectable = 1');
        $fk->execute([$g['hesap'], mail_v2_klasor_hash($hedef)]);
        if ($fk->fetchColumn() === false) { $hatalar[] = 'Hedef klasör bu hesapta yok.'; continue; }
        if ($g['klasor'] === $hedef) continue;
        $n += mail_islem_tasi_grup($pdo, $g, $hedef, $opt, $hatalar);
    }
    if ($n > 0) audit_log_event('mail_move', 'mail_messages', null, null, ['sayi' => $n, 'kullanici' => $uid]);
    if ($hatalar) return ['ok' => $n > 0, 'mesaj' => ($n > 0 ? "$n mail taşındı; " : '') . 'taşınamayanlar var: ' . $hatalar[0], 'sayi' => $n];
    return ['ok' => true, 'mesaj' => "$n mail taşındı.", 'sayi' => $n];
}

/** @internal bir (hesap, klasör) grubunu $hedef'e taşır ve DB'yi eşler. @return int taşınan satır */
function mail_islem_tasi_grup(PDO $pdo, array $g, string $hedef, array $opt, array &$hatalar): int
{
    $uidler = array_values(array_filter(array_map(static fn($r) => (int)$r['uid'], $g['satirlar']), static fn($u) => $u > 0));
    $sonuc = ['eslesme' => [], 'hedef_uidv' => null];
    try {
        if ($uidler) $sonuc = mail_islem_grup_calistir($pdo, $g, static fn($y) => $y->tasi($g['klasor'], $uidler, $hedef), $opt);
    } catch (Throwable $e) {
        $hatalar[] = mail_hata_metni($e);
        return 0;
    }
    $simdi = date('Y-m-d H:i:s'); $n = 0;
    $yerinde = $pdo->prepare('UPDATE mail_messages SET folder = ?, uidvalidity = ?, uid = ?, needs_reply = 0 WHERE id = ?');
    $gizle = $pdo->prepare('UPDATE mail_messages SET deleted_at = ? WHERE id = ?');
    foreach ($g['satirlar'] as $r) {
        $yeni = $sonuc['eslesme'][(int)$r['uid']] ?? null;
        $ok = false;
        if ($yeni !== null && !empty($sonuc['hedef_uidv'])) {
            try { $yerinde->execute([$hedef, (int)$sonuc['hedef_uidv'], (int)$yeni, (int)$r['id']]); $ok = true; }
            catch (PDOException $e) { /* hedefte aynı UID zaten senkronlanmış (yarış) → eski satır gizlenir */ }
        }
        if (!$ok) $gizle->execute([$simdi, (int)$r['id']]);
        $n++;
    }
    return $n;
}

/**
 * Sil: Çöp dışındaysa Çöp'e TAŞI (Roundcube gibi). Çöp'teyse (ya da hesapta Çöp yoksa) $kalici=true ile KALICI siler
 * (\Deleted + UID EXPUNGE yalnız UIDPLUS ile); satır deleted_at alır, SİLİNMEZ.
 * @return array{ok:bool,mesaj:string,sayi:int}
 */
function mail_islem_sil(PDO $pdo, array $ids, array $hesapIds, int $uid, bool $kalici = false, array $opt = []): array
{
    if (!mail_klasor_hazir($pdo)) return ['ok' => false, 'mesaj' => 'Webmail şeması kurulu değil.', 'sayi' => 0];
    $gruplar = mail_islem_gruplar($pdo, $ids, $hesapIds);
    if (!$gruplar) return ['ok' => false, 'mesaj' => 'Mail bulunamadı.', 'sayi' => 0];
    $tasinan = 0; $silinen = 0; $hatalar = []; $onayGerek = false;
    foreach ($gruplar as $g) {
        $cop = mail_klasor_rol_adi($pdo, $g['hesap'], 'trash');
        if ($cop !== null && $g['klasor'] !== $cop) { $tasinan += mail_islem_tasi_grup($pdo, $g, $cop, $opt, $hatalar); continue; }
        if (!$kalici) { $onayGerek = true; continue; }
        $uidler = array_values(array_filter(array_map(static fn($r) => (int)$r['uid'], $g['satirlar']), static fn($u) => $u > 0));
        try {
            $ok = !$uidler || mail_islem_grup_calistir($pdo, $g, static fn($y) => $y->kaliciSil($g['klasor'], $uidler), $opt);
        } catch (Throwable $e) { $hatalar[] = mail_hata_metni($e); continue; }
        // UIDPLUS yoksa sunucuya HİÇBİR komut gitmez (kaliciSil false): satır İŞARETLENMEZ, mail listede kalır — ekrandan kaybolup
        // sunucuda kalan "hayalet" silme olmasın (uzlaşma deleted_at'li satırı geri getirmez).
        if (!$ok) { $hatalar[] = 'Mail sunucusu güvenli kalıcı silmeyi desteklemiyor (UIDPLUS yok); mail SİLİNMEDİ. Sağlayıcının kendi webmail\'inden silin.'; continue; }
        $idler = array_map(static fn($r) => (int)$r['id'], $g['satirlar']);
        $pdo->prepare('UPDATE mail_messages SET deleted_at = ? WHERE id IN (' . implode(',', array_fill(0, count($idler), '?')) . ')')->execute(array_merge([date('Y-m-d H:i:s')], $idler));
        $silinen += count($idler);
    }
    if ($tasinan + $silinen > 0) audit_log_event('mail_delete', 'mail_messages', null, null, ['cope' => $tasinan, 'kalici' => $silinen, 'kullanici' => $uid]);
    if ($onayGerek && $tasinan + $silinen === 0) return ['ok' => false, 'mesaj' => 'Bu mailler Çöp klasöründe; kalıcı silmek için onaylayın.', 'sayi' => 0, 'onay' => true];
    $parca = [];
    if ($tasinan) $parca[] = "$tasinan mail Çöp'e taşındı";
    if ($silinen) $parca[] = "$silinen mail kalıcı silindi";
    if ($hatalar) return ['ok' => ($tasinan + $silinen) > 0, 'mesaj' => ($parca ? implode(', ', $parca) . '; ' : '') . 'hata: ' . $hatalar[0], 'sayi' => $tasinan + $silinen];
    return ['ok' => true, 'mesaj' => implode(', ', $parca) . '.', 'sayi' => $tasinan + $silinen];
}
