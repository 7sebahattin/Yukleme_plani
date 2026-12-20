<?php
// =========================================================
// config/mail_webmail.php — Webmail ekranı (mail.php) veri katmanı: gezinme modeli (hesap sekmeleri + klasör ağacı),
// liste sorgusu, sayaçlar. HER sorgu çağıranın görünür hesap listesiyle ($hesapIds, mail_gorunur_hesap_idleri) sınırlıdır.
//
// Görünümler (URL ?f=): gelen · okunmamis · yildiz · cevap · giden (yerel giden kutusu: taslak/hatalı/belirsiz) ·
//   rol:<drafts|sent|archive|junk|trash> (hesapların o roldeki klasörü) · ?k=<mail_folders.id> (tek klasör).
// Webmail şeması (mail_v2) kurulu değilse yalnız gelen/okunmamis/cevap/giden çalışır (eski davranış).
// =========================================================
declare(strict_types=1);

require_once __DIR__ . '/mail_klasor.php';
require_once __DIR__ . '/mail_outbox.php';   // taslak süzgeci (mail_taslak_kapsam_sql)

/** Sanal görünümler (klasörden bağımsız). @return array<string,string> */
function mail_web_gorunumler(bool $v2): array
{
    $g = ['gelen' => 'Gelen', 'okunmamis' => 'Okunmamış'];
    if ($v2) $g['yildiz'] = 'Yıldızlı';
    $g['cevap'] = 'Cevap Bekleyen';
    $g['giden'] = 'Giden Kutusu';
    return $g;
}

/** Klasör rolü → URL anahtarı ('rol:trash' …). */
function mail_web_rol_anahtar(string $rol): string { return 'rol:' . $rol; }

/** ?f= değerini doğrular. */
function mail_web_gorunum_gecerli(string $f, bool $v2): string
{
    if (isset(mail_web_gorunumler($v2)[$f])) return $f;
    if ($v2 && preg_match('/^rol:(drafts|sent|archive|junk|trash)$/', $f)) return $f;
    if (!$v2 && $f === 'rol:sent') return $f;   // şema öncesi: yalnız eski "Gönderilenler" (sent_folder)
    if ($f === 'taslak' || $f === 'hatali') return 'giden';   // eski bağlantılar
    if ($f === 'gonderilen') return $v2 ? 'rol:sent' : 'giden';
    return 'gelen';
}

/** "Gelen" satırı koşulu: yalnız hesabın gelen kutusu klasörü (Arşiv/Çöp/İstenmeyen/özel klasörler sayılmaz). */
function mail_web_gelen_sql(string $t = 'm'): string
{
    return " AND $t.folder = (SELECT _ia.sync_folder FROM mail_accounts _ia WHERE _ia.id = $t.account_id)";
}

/**
 * Liste: @return array{satirlar:list<array>,toplam:int}
 * @param ?array $klasor tek klasör görünümü (mail_folders satırı) ya da null
 */
function mail_web_listele(PDO $pdo, array $hesapIds, string $gorunum, ?array $klasor, string $q, int $sayfa, int $limit = MAIL_SAYFA_BOYUTU): array
{
    $hesapIds = array_values(array_map('intval', $hesapIds));
    if (!$hesapIds) return ['satirlar' => [], 'toplam' => 0];
    $v2 = mail_klasor_hazir($pdo);
    $in = implode(',', array_fill(0, count($hesapIds), '?'));
    $w = "m.account_id IN ($in)"; $p = $hesapIds;
    if ($v2) $w .= ' AND m.deleted_at IS NULL';
    if ($klasor !== null) {
        $w .= ' AND m.account_id = ? AND m.folder = ?'; array_push($p, (int)$klasor['account_id'], (string)$klasor['name']);
    } elseif (str_starts_with($gorunum, 'rol:')) {
        $rol = substr($gorunum, 4);
        if (!$v2) {
            $w .= ' AND m.folder = (SELECT _s.sent_folder FROM mail_accounts _s WHERE _s.id = m.account_id AND _s.sent_folder <> _s.sync_folder)';
        } else {
            $w .= ' AND (m.folder IN (SELECT _f.name FROM mail_folders _f WHERE _f.account_id = m.account_id AND _f.role = ?)';
            $p[] = $rol;
            if ($rol === 'sent') $w .= ' OR m.folder = (SELECT _s.sent_folder FROM mail_accounts _s WHERE _s.id = m.account_id)';
            $w .= ')';
        }
    } elseif ($gorunum === 'yildiz') {
        $w .= ' AND m.flagged = 1';
    } else {
        $w .= mail_web_gelen_sql('m') . mail_gonderilen_disla_sql('m');
        if ($gorunum === 'okunmamis') $w .= ' AND m.is_read = 0';
        elseif ($gorunum === 'cevap') $w .= ' AND m.needs_reply = 1 AND m.replied_at IS NULL';
    }
    if ($q !== '') {
        $w .= " AND (m.subject LIKE ? ESCAPE '!' OR m.from_addr LIKE ? ESCAPE '!' OR m.from_name LIKE ? ESCAPE '!' OR m.to_addrs LIKE ? ESCAPE '!')";
        $l = mail_like($q); array_push($p, $l, $l, $l, $l);
    }
    $c = $pdo->prepare("SELECT COUNT(*) FROM mail_messages m WHERE $w");
    $c->execute($p);
    $toplam = (int)$c->fetchColumn();
    $off = max(0, ($sayfa - 1) * $limit);
    $yildiz = $v2 ? 'm.flagged' : '0 AS flagged';
    $st = $pdo->prepare("SELECT m.id, m.account_id, m.thread_id, m.folder, m.from_name, m.from_addr, m.to_addrs, m.subject, m.received_at, m.is_read, m.has_attachments,
            m.needs_reply, m.replied_at, $yildiz, SUBSTR(m.body_text, 1, 300) AS ozet
        FROM mail_messages m WHERE $w ORDER BY m.received_at DESC, m.id DESC LIMIT " . (int)$limit . ' OFFSET ' . (int)$off);
    $st->execute($p);
    return ['satirlar' => array_map(static fn(array $r): array => mail_gorunum_charset_duzelt($r, ['subject', 'from_name', 'ozet']), $st->fetchAll(PDO::FETCH_ASSOC)), 'toplam' => $toplam];
}

/**
 * Sol ağaç sayaçları (kapsamdaki hesaplar): gelen okunmamış, cevap bekleyen, yıldızlı, giden kutusu (taslak + hatalı + belirsiz),
 * klasör başına okunmamış. @return array{gelen:int,okunmamis:int,cevap:int,yildiz:int,giden:int,giden_hata:int,klasor:array<int,int>,rol:array<string,int>}
 */
function mail_web_sayaclar(PDO $pdo, array $hesapIds): array
{
    $s = ['gelen' => 0, 'okunmamis' => 0, 'cevap' => 0, 'yildiz' => 0, 'giden' => 0, 'giden_hata' => 0, 'klasor' => [], 'rol' => []];
    $hesapIds = array_values(array_map('intval', $hesapIds));
    if (!$hesapIds) return $s;
    $v2 = mail_klasor_hazir($pdo);
    $in = implode(',', array_fill(0, count($hesapIds), '?'));
    $sil = $v2 ? ' AND m.deleted_at IS NULL' : '';
    try {
        $st = $pdo->prepare("SELECT SUM(CASE WHEN m.is_read = 0 THEN 1 ELSE 0 END) ok, SUM(CASE WHEN m.needs_reply = 1 AND m.replied_at IS NULL THEN 1 ELSE 0 END) cv
            FROM mail_messages m WHERE m.account_id IN ($in)$sil" . mail_web_gelen_sql('m') . mail_gonderilen_disla_sql('m'));
        $st->execute($hesapIds);
        $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        $s['okunmamis'] = $s['gelen'] = (int)($r['ok'] ?? 0);
        $s['cevap'] = (int)($r['cv'] ?? 0);
        if ($v2) {
            $st = $pdo->prepare("SELECT COUNT(*) FROM mail_messages m WHERE m.account_id IN ($in)$sil AND m.flagged = 1");
            $st->execute($hesapIds); $s['yildiz'] = (int)$st->fetchColumn();
            $st = $pdo->prepare("SELECT f.id, f.role, COUNT(m.id) c FROM mail_folders f JOIN mail_messages m ON m.account_id = f.account_id AND m.folder = f.name AND m.is_read = 0 AND m.deleted_at IS NULL
                WHERE f.account_id IN ($in) GROUP BY f.id, f.role");
            $st->execute($hesapIds);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $s['klasor'][(int)$r['id']] = (int)$r['c'];
                if ($r['role'] !== 'inbox' && $r['role'] !== 'custom') $s['rol'][$r['role']] = ($s['rol'][$r['role']] ?? 0) + (int)$r['c'];
            }
        }
        if (mail_tablo_var($pdo, 'mail_outbox')) {
            [$tSql, $tPar] = mail_taslak_kapsam_sql();   // başkasının taslağı sayılmaz
            $st = $pdo->prepare("SELECT SUM(CASE WHEN status IN ('failed','unknown') THEN 1 ELSE 0 END) h, COUNT(*) t FROM mail_outbox WHERE account_id IN ($in) AND status IN ('draft','translated','approved','sending','failed','unknown')$tSql");
            $st->execute(array_merge($hesapIds, $tPar));
            $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
            $s['giden'] = (int)($r['t'] ?? 0); $s['giden_hata'] = (int)($r['h'] ?? 0);
        }
    } catch (Throwable $e) { /* sayaç ekranı bozmasın */ }
    return $s;
}

/** Giden kutusu (yerel): taslak + gönderiliyor + hatalı + belirsiz; son gönderilenler de (7 gün). */
function mail_web_giden_listele(PDO $pdo, array $hesapIds, string $q, int $sayfa, int $limit = MAIL_SAYFA_BOYUTU): array
{
    if (!$hesapIds || !mail_tablo_var($pdo, 'mail_outbox')) return ['satirlar' => [], 'toplam' => 0];
    $in = implode(',', array_fill(0, count($hesapIds), '?'));
    $w = "account_id IN ($in) AND (status IN ('draft','translated','approved','sending','failed','unknown') OR (status = 'sent' AND sent_at >= ?))";
    $p = array_merge(array_map('intval', $hesapIds), [date('Y-m-d H:i:s', time() - 7 * 86400)]);
    [$tSql, $tPar] = mail_taslak_kapsam_sql();   // taslak yalnız yazanına (+ yönetici)
    $w .= $tSql; $p = array_merge($p, $tPar);
    if ($q !== '') { $w .= " AND (subject LIKE ? ESCAPE '!' OR to_addr LIKE ? ESCAPE '!')"; $l = mail_like($q); array_push($p, $l, $l); }
    $c = $pdo->prepare("SELECT COUNT(*) FROM mail_outbox WHERE $w"); $c->execute($p);
    $off = max(0, ($sayfa - 1) * $limit);
    $st = $pdo->prepare("SELECT *, COALESCE(sent_at, updated_at, created_at) AS zaman FROM mail_outbox WHERE $w
        ORDER BY CASE WHEN status IN ('failed','unknown') THEN 0 WHEN status = 'draft' THEN 1 ELSE 2 END, COALESCE(sent_at, updated_at, created_at) DESC, id DESC LIMIT " . (int)$limit . ' OFFSET ' . (int)$off);
    $st->execute($p);
    return ['satirlar' => $st->fetchAll(PDO::FETCH_ASSOC), 'toplam' => (int)$c->fetchColumn()];
}

/**
 * Klasör ağacı modeli. Tek hesap seçiliyse o hesabın klasörleri (roller + özel), "Tümü"de roller birleşik + her hesabın
 * özel klasörleri hesap adı altında. @return array{roller:list<array{anahtar:string,ad:string,say:int}>,ozel:list<array{hesap:string,klasorler:list<array>}>}
 */
function mail_web_agac(PDO $pdo, array $hesapSatirlari, int $aSecili, array $sayac): array
{
    $model = ['roller' => [], 'ozel' => []];
    if (!mail_klasor_hazir($pdo)) {
        $model['roller'][] = ['anahtar' => 'rol:sent', 'rol' => 'sent', 'ad' => 'Gönderilmiş', 'say' => 0];
        return $model;
    }
    $rolVar = [];
    foreach ($hesapSatirlari as $h) {
        if ($aSecili && (int)$h['id'] !== $aSecili) continue;
        $ozel = [];
        foreach (mail_klasorler($pdo, (int)$h['id']) as $k) {
            if ((int)$k['selectable'] !== 1) continue;
            if ($k['role'] === 'custom') { $ozel[] = $k + ['ad' => mail_klasor_gorunen_ad($k), 'say' => (int)($sayac['klasor'][(int)$k['id']] ?? 0)]; }
            elseif ($k['role'] !== 'inbox') $rolVar[$k['role']] = true;
        }
        if ($ozel) $model['ozel'][] = ['hesap' => (string)$h['label'], 'hesap_id' => (int)$h['id'], 'klasorler' => $ozel];
    }
    foreach (mail_klasor_rolleri() as $rol => $ad) {
        if ($rol === 'inbox' || empty($rolVar[$rol])) continue;
        $model['roller'][] = ['anahtar' => mail_web_rol_anahtar($rol), 'rol' => $rol, 'ad' => $ad, 'say' => in_array($rol, ['junk', 'trash', 'sent'], true) ? 0 : (int)($sayac['rol'][$rol] ?? 0)];
    }
    return $model;
}

/** Taşıma hedefleri: hesap başına seçilebilir klasörler. @return array<int,list<array{name:string,ad:string}>> */
function mail_web_tasima_hedefleri(PDO $pdo, array $hesapIds): array
{
    $o = [];
    if (!mail_klasor_hazir($pdo)) return $o;
    foreach ($hesapIds as $hid) {
        foreach (mail_klasorler($pdo, (int)$hid) as $k) {
            if ((int)$k['selectable'] === 1) $o[(int)$hid][] = ['name' => (string)$k['name'], 'ad' => mail_klasor_gorunen_ad($k), 'role' => (string)$k['role']];
        }
    }
    return $o;
}

/** Görünür hesaptaki klasör (?k=). */
function mail_web_klasor_getir(PDO $pdo, int $id, array $hesapIds): ?array
{
    if ($id <= 0 || !$hesapIds || !mail_klasor_hazir($pdo)) return null;
    $st = $pdo->prepare('SELECT * FROM mail_folders WHERE id = ?');
    $st->execute([$id]);
    $k = $st->fetch(PDO::FETCH_ASSOC);
    return $k && in_array((int)$k['account_id'], array_map('intval', $hesapIds), true) ? $k : null;
}

/** Mesajın bulunduğu klasörün rolü (okuyucu: "Çöp'teyse kalıcı sil" vb.). */
function mail_web_mesaj_rolu(PDO $pdo, array $m): string
{
    $st = $pdo->prepare('SELECT sync_folder FROM mail_accounts WHERE id = ?');
    $st->execute([(int)$m['account_id']]);
    if ((string)$m['folder'] === (string)$st->fetchColumn()) return 'inbox';
    if (!mail_klasor_hazir($pdo)) return mail_mesaj_gonderilen_mi($pdo, $m) ? 'sent' : 'inbox';
    $st = $pdo->prepare('SELECT role FROM mail_folders WHERE account_id = ? AND name_hash = ?');
    $st->execute([(int)$m['account_id'], mail_v2_klasor_hash((string)$m['folder'])]);
    $r = $st->fetchColumn();
    if ($r !== false) return (string)$r;
    return mail_mesaj_gonderilen_mi($pdo, $m) ? 'sent' : 'inbox';
}

/** POST'tan seçili mesaj id'leri: ids[] (liste) ya da tek m. */
function mail_web_post_idler(array $g, int $mId): array
{
    $ham = isset($g['ids']) ? (array)$g['ids'] : [];
    $ids = array_values(array_unique(array_filter(array_map('intval', array_filter($ham, 'is_scalar')), static fn($i) => $i > 0)));
    if (!$ids && $mId > 0) $ids = [$mId];
    return array_slice($ids, 0, MAIL_ISLEM_MAX);
}

/**
 * Webmail POST işlemleri (CSRF mail.php'de ÖNCEDEN doğrulanır; exit/header YOK → testte doğrudan çağrılır).
 * Yeni işlemler: isaret (okundu|okunmadi|yildiz|yildiz_kaldir) · tasi · sil · sil_kalici · yaz_gonder · yaz_taslak · taslak_sil.
 * Diğerleri (cevaplandı say, giden kutusu kararları, senkron) mail_post_isle()'ye gider.
 * @param array $c uid, hesapIds, yonetici, cevap, send, a, m, o
 * @return array{ok:bool,mesaj:string,yasak:?string,o:?int,onay?:bool,yaz?:bool}
 */
function mail_web_post_isle(PDO $pdo, array $c, string $islem, array $g = [], array $dosyalar = [], array $opt = []): array
{
    $uid = (int)$c['uid']; $hesapIds = array_values(array_map('intval', $c['hesapIds'])); $mId = (int)($c['m'] ?? 0);
    $sonuc = static fn(array $r, ?int $o = null): array => ['ok' => (bool)$r['ok'], 'mesaj' => (string)$r['mesaj'], 'yasak' => null, 'o' => $o] + (!empty($r['onay']) ? ['onay' => true] : []);
    $v2Gerek = ['ok' => false, 'mesaj' => 'Bu işlem için veritabanı güncellemesi gerekli (migrate.php › "Mail Merkezi — Webmail (v2)" kartı).', 'yasak' => null, 'o' => null];

    $kisa = ['oku' => 'okundu', 'okundu' => 'okundu', 'okunmadi' => 'okunmadi', 'yildiz' => 'yildiz', 'yildiz_kaldir' => 'yildiz_kaldir'];
    if (isset($kisa[$islem])) { $g['tur'] = $kisa[$islem]; $islem = 'isaret'; }
    if ($islem === 'isaret') {
        $tur = (string)($g['tur'] ?? '');
        $ids = mail_web_post_idler($g, $mId);
        if (!$ids) return ['ok' => false, 'mesaj' => 'Mail seçilmedi.', 'yasak' => null, 'o' => null];
        if (!mail_klasor_hazir($pdo)) {
            // Şema öncesi: yalnız yerel okundu/okunmadı (eski davranış)
            if ($tur !== 'okundu' && $tur !== 'okunmadi') return $v2Gerek;
            $n = 0;
            foreach ($ids as $id) $n += mail_okundu_yaz($pdo, $id, $uid, $tur === 'okundu', $hesapIds) ? 1 : 0;
            return ['ok' => $n > 0, 'mesaj' => $n > 0 ? ($tur === 'okundu' ? 'Okundu olarak işaretlendi.' : 'Okunmadı olarak işaretlendi.') : 'Mail bulunamadı.', 'yasak' => null, 'o' => null];
        }
        if ($tur === 'okundu' || $tur === 'okunmadi') return $sonuc(mail_islem_okundu($pdo, $ids, $hesapIds, $uid, $tur === 'okundu', $opt));
        if ($tur === 'yildiz' || $tur === 'yildiz_kaldir') return $sonuc(mail_islem_yildiz($pdo, $ids, $hesapIds, $uid, $tur === 'yildiz', $opt));
        return ['ok' => false, 'mesaj' => 'Geçersiz işlem.', 'yasak' => null, 'o' => null];
    }
    if ($islem === 'tasi') {
        if (!mail_klasor_hazir($pdo)) return $v2Gerek;
        $hedef = trim((string)($g['hedef'] ?? ''));
        if ($hedef === '' || mb_strlen($hedef) > 190) return ['ok' => false, 'mesaj' => 'Hedef klasör seçilmedi.', 'yasak' => null, 'o' => null];
        $ids = mail_web_post_idler($g, $mId);
        if (!$ids) return ['ok' => false, 'mesaj' => 'Mail seçilmedi.', 'yasak' => null, 'o' => null];
        $plan = mail_web_tasima_plani($pdo, $ids, $hesapIds, $hedef);
        if (!$plan) return ['ok' => false, 'mesaj' => 'Seçili mailler için bu klasör bulunamadı.', 'yasak' => null, 'o' => null];
        $top = 0; $msj = [];
        foreach ($plan as $p) {
            $r = mail_islem_tasi($pdo, $p['ids'], $hesapIds, $uid, $p['klasor'], $opt);
            $top += (int)($r['sayi'] ?? 0);
            if (!$r['ok'] || count($plan) === 1) $msj[] = (string)$r['mesaj'];
        }
        return ['ok' => $top > 0, 'mesaj' => $msj ? implode(' ', array_unique($msj)) : "$top mail taşındı.", 'yasak' => null, 'o' => null];
    }
    if ($islem === 'sil' || $islem === 'sil_kalici') {
        if (!mail_klasor_hazir($pdo)) return $v2Gerek;
        $ids = mail_web_post_idler($g, $mId);
        if (!$ids) return ['ok' => false, 'mesaj' => 'Mail seçilmedi.', 'yasak' => null, 'o' => null];
        return $sonuc(mail_islem_sil($pdo, $ids, $hesapIds, $uid, $islem === 'sil_kalici', $opt));
    }
    if ($islem === 'yaz_gonder' || $islem === 'yaz_taslak') {
        $tur = (string)($g['tur'] ?? 'new');
        $cevapTur = $tur === 'reply' || $tur === 'replyall';
        // Cevap: mail.reply · Gönder: ayrıca mail.send (mail_yaz_gonder de denetler) · yeni/ilet taslağı: reply ya da send yeter.
        if ($cevapTur && !$c['cevap']) return ['ok' => false, 'mesaj' => '', 'yasak' => 'Cevap yazmak için mail.reply yetkisi gerekir.', 'o' => null];
        if ($islem === 'yaz_gonder' && !$c['send']) return ['ok' => false, 'mesaj' => '', 'yasak' => 'Göndermek için mail.send yetkisi gerekir.', 'o' => null];
        if (!$cevapTur && !$c['send'] && !$c['cevap']) return ['ok' => false, 'mesaj' => '', 'yasak' => 'Mail yazmak için mail.send yetkisi gerekir.', 'o' => null];
        $ctx = ['uid' => $uid, 'hesapIds' => $hesapIds, 'sendYetki' => (bool)$c['send']];
        $r = $islem === 'yaz_gonder' ? mail_yaz_gonder($pdo, $ctx, $g, $dosyalar, $opt) : mail_yaz_taslak_kaydet($pdo, $ctx, $g, $dosyalar, $opt);
        $id = (int)($r['id'] ?? 0);
        // Gönderim sorunluysa (hatalı/belirsiz) giden kaydına yönlendir: kullanıcı durumu görür, "Tekrar dene" kararını verir.
        $sorunlu = $islem === 'yaz_gonder' && $id > 0 && in_array((string)($r['durum'] ?? ''), ['failed', 'unknown', 'approved', 'sending'], true);
        return ['ok' => (bool)$r['ok'], 'mesaj' => (string)$r['mesaj'], 'yasak' => null, 'o' => $sorunlu ? $id : null, 'yaz' => !$r['ok'] && !$sorunlu];
    }
    if ($islem === 'taslak_sil') {
        if (!$c['cevap'] && !$c['send']) return ['ok' => false, 'mesaj' => '', 'yasak' => 'Bu işlem için mail.reply veya mail.send yetkisi gerekir.', 'o' => null];
        return $sonuc(mail_yaz_taslak_sil($pdo, (int)($g['taslak_id'] ?? 0), $hesapIds, $uid));
    }
    return mail_post_isle($pdo, $c, $islem, $g, $opt);
}

/**
 * Taşıma hedefi → hesap başına plan. Hedef biçimi: 'rol:<inbox|archive|junk|trash|drafts|sent>' (her hesabın o roldeki klasörü)
 * ya da 'h<hesapId>:<klasör adı>' (yalnız o hesabın seçili mailleri). @return list<array{klasor:string,ids:list<int>}>
 */
function mail_web_tasima_plani(PDO $pdo, array $ids, array $hesapIds, string $hedef): array
{
    $hesapIds = array_values(array_map('intval', $hesapIds));
    if (!$ids || !$hesapIds) return [];
    $st = $pdo->prepare('SELECT id, account_id FROM mail_messages WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')
        AND account_id IN (' . implode(',', array_fill(0, count($hesapIds), '?')) . ')');
    $st->execute(array_merge(array_map('intval', $ids), $hesapIds));
    $hesapta = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $hesapta[(int)$r['account_id']][] = (int)$r['id'];
    $plan = [];
    if (preg_match('/^rol:(inbox|archive|junk|trash|drafts|sent)$/', $hedef, $mm)) {
        foreach ($hesapta as $hid => $idler) {
            $ad = mail_klasor_rol_adi($pdo, $hid, $mm[1]);
            if ($ad === null && $mm[1] === 'inbox') {
                $q = $pdo->prepare('SELECT sync_folder FROM mail_accounts WHERE id = ?'); $q->execute([$hid]);
                $ad = (string)$q->fetchColumn() ?: null;
            }
            if ($ad !== null) $plan[] = ['klasor' => $ad, 'ids' => $idler];
        }
    } elseif (preg_match('/^h(\d+):(.+)$/s', $hedef, $mm) && isset($hesapta[(int)$mm[1]])) {
        $hid = (int)$mm[1];
        $q = $pdo->prepare('SELECT name FROM mail_folders WHERE account_id = ? AND name_hash = ? AND selectable = 1');
        $q->execute([$hid, mail_v2_klasor_hash($mm[2])]);
        $ad = $q->fetchColumn();
        if ($ad !== false) $plan[] = ['klasor' => (string)$ad, 'ids' => $hesapta[$hid]];
    }
    return $plan;
}

/** Başarısız gönderimde yazılan metin kaybolmasın: tek seferlik oturum yedeği (gövde sunucuda, yalnız bu oturumda). */
function mail_web_yaz_sakla(array $g): void
{
    if (!isset($_SESSION) || !is_array($_SESSION)) return;   // oturum yoksa yedek de yok (form yine çalışır)
    $al = ['tur', 'msg_id', 'taslak_id', 'account_id', 'to', 'cc', 'bcc', 'konu', 'govde', 'alinti', 'idem'];
    $o = [];
    foreach ($al as $k) if (isset($g[$k]) && is_scalar($g[$k])) $o[$k] = mb_substr((string)$g[$k], 0, $k === 'govde' ? 200000 : 5000);
    $_SESSION['mail_yaz_geri'] = $o;
}

/** @return ?array tek seferlik (okununca silinir) */
function mail_web_yaz_al(): ?array
{
    if (!isset($_SESSION) || !is_array($_SESSION) || empty($_SESSION['mail_yaz_geri']) || !is_array($_SESSION['mail_yaz_geri'])) return null;
    $g = $_SESSION['mail_yaz_geri'];
    unset($_SESSION['mail_yaz_geri']);
    return $g;
}

/** "Hesaplar" bağlantısı — mail_hesaplar.php kapısıyla AYNI: yalnız yönetici (can_mail('admin'); şirket içi model 2026-12-20). */
function mail_web_hesap_yonetebilir(PDO $pdo, bool $yonetici): bool
{
    return $yonetici;
}
