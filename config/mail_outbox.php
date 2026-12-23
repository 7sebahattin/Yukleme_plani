<?php
// =========================================================
// config/mail_outbox.php — Giden ileti (yeni / cevap / tümünü cevapla / ilet) → ONAY → gönderim durum makinesi (M5, F4)
//
// DOĞRUDAN GÖNDER (sahip kararı 2026-12-19): "Gönder" tek tık = satır kur → hash hesapla → onayla (approved_by = gönderen)
// → mail_outbox_gonder, hepsi TEK çağrıda (config/mail_yaz.php). Ayrı önizle/onayla adımı arayüzden kalktı; durum makinesi
// ve aşağıdaki değişmezler AYNEN geçerlidir. Çeviri KALDIRILDI: gönderilen metin = yazılan metin (body_out = body).
// 'translated' durum adı geriye uyum için saklandı (eski satırlar çalışsın); anlamı artık "Hazır" (hash'li, onaya hazır).
//
// DURUMLAR:  draft → translated(=Hazır) → approved → sending → sent
//                                               ↘ failed   (kabul EDİLMEDİ — kullanıcı açıkça tekrar dener)
//                                               ↘ unknown  (kabul edilmiş OLABİLİR — otomatik tekrar YOK; insan doğrular)
//            iptal: cancelled (draft | translated | approved | failed'dan)
//
// DEĞİŞMEZLER (docs/MAIL_CENTER_AGENT_BRIDGE.md AD-6/AD-7, ChatGPT M0 onayı):
//  1. SMTP'ye giden TEK yol mail_outbox_gonder(); o da yalnız status='approved' ∧ approved_by dolu ∧ Message-ID atanmış
//     satırı ATOMİK sahiplenir (UPDATE … WHERE status='approved' → rowCount=1). Onaysız hiçbir kod SMTP çağırmaz.
//  2. Onay, kullanıcının GÖRDÜĞÜ içeriğe bağlıdır: content_hash (alıcılar + konu + gövde + alıntı + thread başlıkları + ekler).
//     v2 hash (tek alıcı, eksiz, eski satırlar) DEĞİŞMEDİ; çoklu alıcı/Cc/Bcc/tür/ek kullanan satır v3 hash alır.
//     İstemci hash'i, saklı hash'i ve DB'deki içeriğin yeniden hesaplanmış hash'i eşit olmalı (TOCTOU/kurcalama yok).
//  3. Çift gönderim yok: UNIQUE(hesap, idempotency_key) + atomik sahiplenme + aynı içerik için ikinci onay reddi.
//  4. Belirsizlikte (son "." sonrası yanıt yok / süreç ölümü) satır 'unknown' olur; Message-ID ve send_token korunur;
//     ASLA otomatik yeniden gönderilmez. 'sending'de takılı kalan satır 20 dk sonra 'unknown' sayılır.
//  5. Ekler: yüklenen dosya storage (web'e kapalı) altında rastgele adla durur, hash'e (ad, boyut, sha256) girer; iletilen ek
//     (kaynak mesaj + parça) yalnız gönderim ANINDA IMAP'tan çekilir. KESİN 'sent' sonrası yüklenen dosyalar silinir.
//  6. Audit'e yalnız id/durum/sayı yazılır (gövde, adres, şifre YOK).
//  7. 'approved' ve sonrası satır ÖNİZLEMEYLE yeniden yazılamaz (her yazma status+content_hash koşulludur); talep, ONAYLANAN
//     hash'e (approved_hash) bağlıdır ve talepten sonra satır token ile yeniden okunur → "onaylanan = gönderilen" yapısaldır.
//  8. Aynı cevabın (hesap+ebeveyn+içerik) ikinci kez onaylanması UNIQUE dedupe_key ile YAPISAL olarak engellenir.
//     Ebeveynsiz ileti (yeni / ilet) için anahtar form anahtarını (idempotency_key) da kapsar: aynı form iki kez gitmez.
//  9. Gizli alıcı (Bcc) hiçbir başlığa yazılmaz; yalnız SMTP zarfında (RCPT TO). Audit'e adres/gövde/dosya adı yazılmaz.
// =========================================================
declare(strict_types=1);

// 'sending'de bu süreden uzun takılı kalan satır 'unknown' sayılır. MailSmtpClient'ın TOPLAM duvar saati bütçesi
// (MAIL_SMTP_TOPLAM_SN = 300) bunun ÇOK altındadır → süpürme hâlâ süren bir gönderimi asla 'süreç öldü' diye işaretlemez.
const MAIL_OUTBOX_TAKILI_SN   = 1200;
// 'approved'da (onay ile atomik sahiplenme arasında süreç ölmüş) bu süreden uzun bekleyen onay GEÇERSİZ sayılır:
// satır 'translated'a döner, yeniden onay gerekir (günler sonra sessizce gönderim yok).
const MAIL_OUTBOX_ONAY_OMRU_SN = 1800;
const MAIL_CEVAP_MAX = 20000;

/** @return array<string,string> durum → etiket */
function mail_outbox_durumlari(): array
{
    return ['draft' => 'Taslak', 'translated' => 'Hazır — gönderilmeyi bekliyor', 'approved' => 'Onaylandı — gönderilmeyi bekliyor', 'sending' => 'Gönderiliyor',
        'sent' => 'Gönderildi', 'failed' => 'Gönderilemedi', 'unknown' => 'Belirsiz — kontrol edin', 'cancelled' => 'İptal edildi'];
}

/** Gönderimde kullanılan hesap kimliği (From / ad / Reply-To). Onay hash'ine DAHİLDİR. */
function mail_outbox_hesap_kimligi(PDO $pdo, int $hesapId): array
{
    $a = $pdo->prepare('SELECT email, display_name, reply_to, is_active, append_sent, sent_folder FROM mail_accounts WHERE id = ?');
    $a->execute([$hesapId]);
    return $a->fetch(PDO::FETCH_ASSOC) ?: ['email' => '', 'display_name' => '', 'reply_to' => '', 'is_active' => 0, 'append_sent' => 0, 'sent_folder' => ''];
}

/**
 * Webmail v2 şeması (config/mail_v2_sema.php, migrate.php kartı) giden tarafta hazır mı: çoklu alıcı/Cc/Bcc/tür/ilet
 * kolonları + mail_outbox_ekler tablosu. Yoksa tek alıcılı, eksiz kip (yeni ileti + cevap + eksiz ilet yine çalışır).
 */
function mail_outbox_v2(PDO $pdo): bool
{
    if (!function_exists('mail_v2_kolon_var')) return false;
    foreach (['to_addrs', 'cc_addrs', 'bcc_addrs', 'kind', 'fwd_msg_id'] as $k) if (!mail_v2_kolon_var($pdo, 'mail_outbox', $k)) return false;
    return mail_tablo_var($pdo, 'mail_outbox_ekler');
}

/** JSON adres listesi → list<{name,email}> (geçersizler atılır, e-posta küçük harf). */
function mail_outbox_adres_listesi(?string $json): array
{
    $out = [];
    foreach ((array)(json_decode((string)$json, true) ?: []) as $a) {
        if (!is_array($a)) continue;
        $e = strtolower(trim((string)($a['email'] ?? '')));
        if ($e === '') continue;
        $out[] = ['name' => (string)($a['name'] ?? ''), 'email' => $e];
    }
    return $out;
}

/** Satır v3 (çoklu alıcı / tür / ilet / ek) mi? Değilse v2 hash formülü (eski satırlar) kullanılır. */
function mail_outbox_v3_mi(array $o, array $ekMeta = []): bool
{
    foreach (['to_addrs', 'cc_addrs', 'bcc_addrs', 'kind'] as $k) if (trim((string)($o[$k] ?? '')) !== '') return true;
    return (int)($o['fwd_msg_id'] ?? 0) > 0 || $ekMeta !== [];
}

/**
 * Satırın alıcıları. v3: to_addrs/cc_addrs/bcc_addrs JSON; v2: tek to_addr.
 * @return array{to:list<array{name:string,email:string}>,cc:list<array>,bcc:list<array>,zarf:list<string>} zarf = tekilleştirilmiş RCPT listesi
 */
function mail_outbox_alicilar(array $o): array
{
    if (trim((string)($o['to_addrs'] ?? '')) !== '' || trim((string)($o['cc_addrs'] ?? '')) !== '' || trim((string)($o['bcc_addrs'] ?? '')) !== '') {
        $to = mail_outbox_adres_listesi($o['to_addrs'] ?? null); $cc = mail_outbox_adres_listesi($o['cc_addrs'] ?? null); $bcc = mail_outbox_adres_listesi($o['bcc_addrs'] ?? null);
    } else {
        $to = trim((string)$o['to_addr']) !== '' ? [['name' => '', 'email' => strtolower(trim((string)$o['to_addr']))]] : []; $cc = []; $bcc = [];
    }
    $zarf = [];
    foreach ([$to, $cc, $bcc] as $l) foreach ($l as $a) if (!in_array($a['email'], $zarf, true)) $zarf[] = $a['email'];
    return ['to' => $to, 'cc' => $cc, 'bcc' => $bcc, 'zarf' => $zarf];
}

/**
 * Onaylanan içeriğin parmak izi: kullanıcının GÖRDÜĞÜ her şey + thread başlıkları + GÖNDEREN KİMLİĞİ (hesap adresi, görünen ad,
 * Reply-To) — onay ile gönderim arasında bir yönetici hesabı değiştirirse hash tutmaz, gönderim yapılmaz.
 * v2 (eski satırlar: tek alıcı, eksiz, tür yok) formülü DEĞİŞMEZ → eski 'failed' satırlar yeniden denenebilir.
 * v3: alıcı listeleri (To/Cc/Bcc, ad dahil), tür, iletilen mesaj, ek listesi (ad, boyut, sha256 | kaynak ref).
 * @param list<array{ad:string,boyut:int,sha:string,ref:string}> $ekMeta mail_outbox_ek_meta() çıktısı
 */
function mail_outbox_hash(array $o, array $kimlik, array $ekMeta = []): string
{
    $bayrak = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
    if (!mail_outbox_v3_mi($o, $ekMeta)) {
        return hash('sha256', json_encode([
            'v' => 2, 'hesap' => (int)$o['account_id'], 'from' => strtolower((string)($kimlik['email'] ?? '')), 'ad' => (string)($kimlik['display_name'] ?? ''), 'rt' => strtolower((string)($kimlik['reply_to'] ?? '')),
            'to' => strtolower((string)$o['to_addr']), 'cc' => (string)($o['cc_addr'] ?? ''),
            'konu' => (string)$o['subject'], 'govde' => (string)$o['body_out'], 'alinti' => (string)($o['quote_text'] ?? ''),
            'hedef' => (string)($o['target_lang'] ?? ''), 'ebeveyn' => (int)($o['in_reply_to_msg_id'] ?? 0),
            'irt' => (string)($o['hdr_in_reply_to'] ?? ''), 'refs' => (string)($o['hdr_references'] ?? ''),
        ], $bayrak));
    }
    $al = mail_outbox_alicilar($o);
    $liste = static fn(array $l): array => array_map(static fn(array $a): array => [$a['email'], $a['name']], $l);
    return hash('sha256', json_encode([
        'v' => 3, 'hesap' => (int)$o['account_id'], 'from' => strtolower((string)($kimlik['email'] ?? '')), 'ad' => (string)($kimlik['display_name'] ?? ''), 'rt' => strtolower((string)($kimlik['reply_to'] ?? '')),
        'to' => $liste($al['to']), 'cc' => $liste($al['cc']), 'bcc' => $liste($al['bcc']),
        'konu' => (string)$o['subject'], 'govde' => (string)$o['body_out'], 'alinti' => (string)($o['quote_text'] ?? ''),
        'tur' => (string)($o['kind'] ?? ''), 'ebeveyn' => (int)($o['in_reply_to_msg_id'] ?? 0), 'fwd' => (int)($o['fwd_msg_id'] ?? 0),
        'irt' => (string)($o['hdr_in_reply_to'] ?? ''), 'refs' => (string)($o['hdr_references'] ?? ''),
        'ekler' => array_map(static fn(array $e): array => [(string)$e['ad'], (int)$e['boyut'], (string)$e['sha'], (string)$e['ref']], $ekMeta),
    ], $bayrak));
}

// ── Giden ekler (mail_outbox_ekler; v2) ─────────────────────────────────

/** Giden ek dosyalarının kök dizini (storage/mail/outbox — .htaccess ile web'e kapalı, mail_depo_dizini()). */
function mail_outbox_ek_kok(): string
{
    $d = function_exists('mail_depo_dizini') ? mail_depo_dizini() : (defined('MAIL_STORAGE_DIR') ? (string)MAIL_STORAGE_DIR : dirname(__DIR__) . '/storage/mail');
    return rtrim($d, '/') . '/outbox';
}

/** Saklı göreli yol (outbox/<id>/<32 hex>) → mutlak yol; biçim dışıysa null (yol geçişi / dışarıdan yol enjeksiyonu yok). */
function mail_outbox_ek_yolu(?string $rel, int $outboxId): ?string
{
    if ($rel === null || !preg_match('#^outbox/(\d+)/([a-f0-9]{32})$#', $rel, $m) || (int)$m[1] !== $outboxId) return null;
    return mail_outbox_ek_kok() . '/' . $m[1] . '/' . $m[2];
}

/** @return list<array> satırın ek kayıtları (id sırasıyla); tablo yoksa []. */
function mail_outbox_ek_satirlari(PDO $pdo, int $outboxId): array
{
    if ($outboxId <= 0 || !mail_tablo_var($pdo, 'mail_outbox_ekler')) return [];
    $st = $pdo->prepare('SELECT * FROM mail_outbox_ekler WHERE outbox_id = ? ORDER BY id');
    $st->execute([$outboxId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Ek kayıtlarının hash meta verisi. Yüklenen dosya: sha256 DİSKTEN hesaplanır (dosya kurcalanmış / yoksa hash tutmaz).
 * İletilen ek: ref = "msg:<id>:<parça>" (bayt'lar gönderimde IMAP'tan çekilir).
 * @param bool $veriOku true → yüklenen dosyanın baytları da 'veri' anahtarında döner (gönderim için)
 * @return list<array{id:int,ad:string,mime:string,boyut:int,sha:string,ref:string,kaynak_msg_id:int,kaynak_part:string,veri?:?string}>
 */
function mail_outbox_ek_meta(array $satirlar, bool $veriOku = false): array
{
    $out = [];
    foreach ($satirlar as $r) {
        $e = ['id' => (int)$r['id'], 'ad' => (string)$r['dosya_adi'], 'mime' => (string)($r['mime'] ?? ''), 'boyut' => (int)$r['boyut'], 'sha' => '', 'ref' => '',
            'kaynak_msg_id' => (int)($r['kaynak_msg_id'] ?? 0), 'kaynak_part' => (string)($r['kaynak_part'] ?? '')];
        if ($e['kaynak_msg_id'] > 0) {
            $e['ref'] = 'msg:' . $e['kaynak_msg_id'] . ':' . $e['kaynak_part'];
        } else {
            $yol = mail_outbox_ek_yolu($r['depo_yolu'] ?? null, (int)$r['outbox_id']);
            $veri = $yol !== null && is_file($yol) ? file_get_contents($yol) : false;
            $e['sha'] = $veri === false ? 'YOK' : hash('sha256', $veri);
            if ($veriOku) $e['veri'] = $veri === false ? null : $veri;
        }
        $out[] = $e;
    }
    return $out;
}

/** Satırın (DB + diskteki ekler dahil) GÜNCEL içerik hash'i. */
function mail_outbox_satir_hash(PDO $pdo, array $o, array $kimlik): string
{
    return mail_outbox_hash($o, $kimlik, mail_outbox_ek_meta(mail_outbox_ek_satirlari($pdo, (int)$o['id'])));
}

/** Satırın YÜKLENEN ek dosyalarını diskten siler (DB satırları kalır). Kesin 'sent' / iptal sonrası çağrılır; hata sessiz. */
function mail_outbox_dosyalari_sil(PDO $pdo, int $outboxId): int
{
    $n = 0;
    try {
        foreach (mail_outbox_ek_satirlari($pdo, $outboxId) as $r) {
            $yol = mail_outbox_ek_yolu($r['depo_yolu'] ?? null, $outboxId);
            if ($yol !== null && is_file($yol) && @unlink($yol)) $n++;
        }
        $dz = mail_outbox_ek_kok() . '/' . $outboxId;
        if (is_dir($dz)) @rmdir($dz);   // boşsa
    } catch (Throwable $e) { /* temizlik gönderim sonucunu etkilemez */ }
    return $n;
}

/** Yapısal ikizlik anahtarı: aynı hesap + aynı ebeveyn + aynı onaylı içerik → TEK satır onaylanabilir (UNIQUE).
 *  Ebeveynsiz (yeni ileti / ilet): form anahtarı da dahil — bilinçli olarak aynı metni yeniden göndermek mümkün,
 *  aynı formun ikinci gönderimi değil (o zaten UNIQUE(hesap, idempotency_key) ile tek satırdır). */
function mail_outbox_dedupe_anahtari(array $o, string $hash): string
{
    if ((int)($o['in_reply_to_msg_id'] ?? 0) <= 0) {   // eski satırların hepsi cevaptı (ebeveyn zorunluydu) → formül onları etkilemez
        return substr(sha1((int)$o['account_id'] . '|0|' . $hash . '|' . (string)($o['idempotency_key'] ?? '')), 0, 40);
    }
    return substr(sha1((int)$o['account_id'] . '|' . (int)($o['in_reply_to_msg_id'] ?? 0) . '|' . $hash), 0, 40);
}

/** ACL'li giden kayıt (hesap görünür değilse null). */
function mail_outbox_getir(PDO $pdo, int $id, array $hesapIds, ?int $uid = null): ?array
{
    if ($id <= 0 || !$hesapIds) return null;
    $st = $pdo->prepare('SELECT * FROM mail_outbox WHERE id = ?');
    $st->execute([$id]);
    $o = $st->fetch(PDO::FETCH_ASSOC);
    if (!$o || !in_array((int)$o['account_id'], array_map('intval', $hesapIds), true)) return null;
    if (!mail_taslak_erisir_mi($o, $uid)) return null;   // başkasının taslağı: varlığı da sızdırılmaz ($uid yoksa oturumdaki kullanıcı)
    return $o;
}

/** Oturumdaki kullanıcı id'si (yoksa 0). */
function mail_taslak_uid(): int
{
    $u = function_exists('current_user') ? current_user() : null;
    return (int)($u['id'] ?? 0);
}

/**
 * TASLAK (status='draft') yalnız YAZANINA (created_by) ve yöneticiye (can_mail('admin')) açıktır — şirket içi modelde posta
 * kutusu ortak, taslak kişiseldir (sahip kararı 2026-12-20). Yazanı bilinmeyen eski taslak yalnız yöneticiye.
 * Taslak dışındaki giden kayıtları (hatalı/belirsiz/gönderildi) kutuyu gören herkese açıktır.
 */
function mail_taslak_erisir_mi(array $o, ?int $uid = null): bool
{
    if ((string)($o['status'] ?? '') !== 'draft') return true;
    if (function_exists('mail_tum_hesaplar_mi') && mail_tum_hesaplar_mi()) return true;
    $uid = $uid ?? mail_taslak_uid();
    return $uid > 0 && (int)($o['created_by'] ?? 0) === $uid;
}

/** mail_outbox liste/sayaç sorguları için taslak süzgeci (yönetici: süzgeç yok). @return array{0:string,1:list<int>} [" AND …", parametreler] */
function mail_taslak_kapsam_sql(?int $uid = null): array
{
    if (function_exists('mail_tum_hesaplar_mi') && mail_tum_hesaplar_mi()) return ['', []];
    return [" AND (status <> 'draft' OR created_by = ?)", [$uid ?? mail_taslak_uid()]];
}

/**
 * Koşullu satır yazımı. $kosul: status (string|list) · send_token · content_hash (null → IS NULL). Hiç koşul yoksa YAZMAZ
 * (koşulsuz yazım, durum makinesini delen "önizleme ezme" hatasının kaynağıydı).
 * @return bool tam 1 satır etkilendi mi
 */
function mail_outbox_yaz(PDO $pdo, int $id, array $set, array $kosul): bool
{
    if (!$kosul) throw new LogicException('mail_outbox_yaz: koşulsuz yazım yasak.');
    $kol = []; $par = [];
    foreach ($set as $k => $v) { $kol[] = "$k = ?"; $par[] = $v; }
    $kol[] = 'updated_at = ?'; $par[] = date('Y-m-d H:i:s');
    $sql = 'UPDATE mail_outbox SET ' . implode(', ', $kol) . ' WHERE id = ?'; $par[] = $id;
    if (array_key_exists('status', $kosul)) {
        $d = (array)$kosul['status'];
        $sql .= ' AND status IN (' . implode(',', array_fill(0, count($d), '?')) . ')'; $par = array_merge($par, $d);
    }
    if (array_key_exists('send_token', $kosul)) { $sql .= ' AND send_token = ?'; $par[] = $kosul['send_token']; }
    if (array_key_exists('content_hash', $kosul)) {
        if ($kosul['content_hash'] === null) $sql .= ' AND content_hash IS NULL'; else { $sql .= ' AND content_hash = ?'; $par[] = $kosul['content_hash']; }
    }
    $st = $pdo->prepare($sql); $st->execute($par);
    if ($st->rowCount() === 1) return true;
    // MySQL rowCount() = DEĞİŞEN satır sayısıdır (bulunan değil): aynı değerlerle yazım 0 döner. Koşullar hâlâ sağlanıyor ve
    // yazılacak her değer zaten satırdaysa bu bir ÇAKIŞMA değil, no-op başarıdır (SQLite bulunan satırı sayar — iki motor aynı davransın).
    if ($st->rowCount() !== 0) return false;
    $sel = 'SELECT ' . implode(', ', array_keys($set)) . ' FROM mail_outbox WHERE id = ?'; $sp = [$id];
    if (array_key_exists('status', $kosul)) {
        $d = (array)$kosul['status'];
        $sel .= ' AND status IN (' . implode(',', array_fill(0, count($d), '?')) . ')'; $sp = array_merge($sp, $d);
    }
    if (array_key_exists('send_token', $kosul)) { $sel .= ' AND send_token = ?'; $sp[] = $kosul['send_token']; }
    if (array_key_exists('content_hash', $kosul)) {
        if ($kosul['content_hash'] === null) $sel .= ' AND content_hash IS NULL'; else { $sel .= ' AND content_hash = ?'; $sp[] = $kosul['content_hash']; }
    }
    $q = $pdo->prepare($sel); $q->execute($sp);
    $mevcut = $q->fetch(PDO::FETCH_ASSOC);
    if (!$mevcut) return false;   // koşullar artık sağlanmıyor → gerçek çakışma
    foreach ($set as $k => $v) {
        if (($mevcut[$k] === null) !== ($v === null) || ($v !== null && (string)$mevcut[$k] !== (string)$v)) return false;
    }
    return true;
}

/**
 * 1. adım: cevap taslağı. Aynı (hesap, idempotency_key) ikinci kez gelirse YENİ satır açmaz, mevcudu döner.
 * @param array $in body_tr, target_lang?, quote?
 * @return array{ok:bool,id:int,mesaj:string,mevcut?:bool}
 */
function mail_outbox_taslak(PDO $pdo, int $msgId, array $hesapIds, int $uid, string $idemKey, array $in): array
{
    $hata = static fn(string $m): array => ['ok' => false, 'id' => 0, 'mesaj' => $m];
    if (!preg_match('/^[A-Za-z0-9_-]{16,64}$/', $idemKey)) return $hata('Form anahtarı geçersiz; sayfayı yenileyin.');
    $m = mail_mesaj_getir($pdo, $msgId, $hesapIds);
    if ($m === null) return $hata('Mesaj bulunamadı.');
    $a = $pdo->prepare('SELECT id, email, is_active, smtp_pass_enc FROM mail_accounts WHERE id = ?'); $a->execute([(int)$m['account_id']]);
    $hesap = $a->fetch(PDO::FETCH_ASSOC);
    if (!$hesap || (int)$hesap['is_active'] !== 1) return $hata('Hesap pasif.');
    if (($hesap['smtp_pass_enc'] ?? '') === '') return $hata('Hesapta SMTP şifresi tanımlı değil.');
    if (mail_mesaj_gonderilen_mi($pdo, $m)) return $hata('Gönderilenler klasöründeki kendi mailinize cevap yazılamaz.');

    $var = $pdo->prepare('SELECT id, in_reply_to_msg_id FROM mail_outbox WHERE account_id = ? AND idempotency_key = ?');
    $var->execute([(int)$m['account_id'], $idemKey]);
    if ($r = $var->fetch(PDO::FETCH_ASSOC)) {
        return (int)$r['in_reply_to_msg_id'] === $msgId ? ['ok' => true, 'id' => (int)$r['id'], 'mesaj' => 'Taslak zaten kayıtlı.', 'mevcut' => true] : $hata('Form anahtarı başka bir cevaba ait.');
    }
    $govde = trim(mail_mime_temiz((string)($in['body_tr'] ?? '')));
    if ($govde === '') return $hata('Cevap metni boş olamaz.');
    if (mb_strlen($govde) > MAIL_CEVAP_MAX) return $hata('Cevap en çok ' . MAIL_CEVAP_MAX . ' karakter olabilir.');
    $hedef = strtolower(trim((string)($in['target_lang'] ?? '')));
    if ($hedef === '') $hedef = (string)($m['lang'] ?: 'en');
    if (!preg_match('/^[a-z]{2,3}(-[a-z0-9]{2,8})?$/', $hedef)) return $hata('Hedef dil kodu geçersiz.');
    $to = trim((string)($m['reply_to_addr'] ?: $m['from_addr']));
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return $hata('Cevaplanacak adres geçersiz ya da yok.');

    $irt = $m['message_id'] !== null ? '<' . $m['message_id'] . '>' : null;
    $refler = $m['message_id'] !== null ? mail_references_zinciri(array_filter(explode(' ', (string)$m['references_hdr'])), (string)$m['message_id']) : [];
    try {
        $pdo->prepare('INSERT INTO mail_outbox (account_id, in_reply_to_msg_id, thread_id, idempotency_key, status, to_addr, subject, body_tr, target_lang, quote_original, hdr_in_reply_to, hdr_references, created_by, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([(int)$m['account_id'], $msgId, $m['thread_id'] !== null ? (int)$m['thread_id'] : null, $idemKey, 'draft', strtolower($to), mb_substr(mail_yanit_konusu((string)$m['subject']), 0, 500),
                $govde, $hedef, !empty($in['quote']) ? 1 : 0, $irt, $refler ? implode(' ', $refler) : null, $uid, date('Y-m-d H:i:s'), date('Y-m-d H:i:s')]);
    } catch (PDOException $e) {
        // Yarış: aynı anahtarla eşzamanlı ikinci istek UNIQUE'e çarptı → mevcut satırı döndür (çift taslak yok).
        $var->execute([(int)$m['account_id'], $idemKey]);
        if ($r = $var->fetch(PDO::FETCH_ASSOC)) return ['ok' => true, 'id' => (int)$r['id'], 'mesaj' => 'Taslak zaten kayıtlı.', 'mevcut' => true];
        error_log('[mail_outbox_taslak] ' . mail_redact($e->getMessage()));
        return $hata('Taslak kaydedilemedi.');
    }
    $id = (int)$pdo->lastInsertId();
    audit_log_event('mail_reply_draft', 'mail_outbox', $id, null, ['mesaj_id' => $msgId, 'karakter' => mb_strlen($govde)]);
    return ['ok' => true, 'id' => $id, 'mesaj' => 'Taslak kaydedildi.'];
}

/**
 * 2. adım (eski cevap akışı): taslağı "Hazır" (translated) yapar — gönderilecek metin = yazılan metin (çeviri YOK).
 * HER yazma `status IN (draft, translated)` + okunan content_hash'e KOŞULLUDUR: satır bu arada onaylanıp gönderilmişse
 * (ya da başkası değiştirmişse) önizleme satırı EZEMEZ.
 * GERİYE UYUM: eski imza (…, $uid, $ceviriSaglayici, $in) de kabul edilir — 5. argüman dizi değilse yok sayılır, girdi 6.'dır.
 * @param array|mixed $in body_tr? (cevap metni), quote?   (target_lang / body_out_manual artık kullanılmaz)
 * @return array{ok:bool,mesaj:string,hash?:string}
 */
function mail_outbox_onizle(PDO $pdo, int $id, array $hesapIds, int $uid, $in = [], array $inEski = []): array
{
    if (!is_array($in)) $in = $inEski;   // eski çağıran: 5. argüman çeviri sağlayıcısıydı
    $o = mail_outbox_getir($pdo, $id, $hesapIds, $uid);
    if ($o === null) return ['ok' => false, 'mesaj' => 'Taslak bulunamadı.'];
    if (!in_array($o['status'], ['draft', 'translated'], true)) return ['ok' => false, 'mesaj' => 'Bu cevap artık düzenlenemez (durum: ' . (mail_outbox_durumlari()[$o['status']] ?? $o['status']) . ').'];
    $m = mail_mesaj_getir($pdo, (int)$o['in_reply_to_msg_id'], $hesapIds);
    if ($m === null) return ['ok' => false, 'mesaj' => 'Cevaplanan mesaj bulunamadı.'];
    $once = ['status' => ['draft', 'translated'], 'content_hash' => $o['content_hash']];   // yalnız okuduğumuz sürümü yazabiliriz
    $degisti = ['ok' => false, 'mesaj' => 'Bu cevap bu arada değiştirildi ya da gönderildi. Sayfayı yenileyip güncel hâli kontrol edin (hiçbir şey ezilmedi).'];

    $govde = array_key_exists('body_tr', $in) ? trim(mail_mime_temiz((string)$in['body_tr'])) : (string)$o['body_tr'];
    if ($govde === '') return ['ok' => false, 'mesaj' => 'Cevap metni boş olamaz.'];
    if (mb_strlen($govde) > MAIL_CEVAP_MAX) return ['ok' => false, 'mesaj' => 'Cevap çok uzun.'];

    $alinti = !empty($in['quote']) || (!array_key_exists('quote', $in) && (int)$o['quote_original'] === 1) ? mail_alinti_olustur($m) : null;
    $kimlik = mail_outbox_hesap_kimligi($pdo, (int)$o['account_id']);
    $yeni = ['body_tr' => $govde, 'body_out' => $govde, 'quote_text' => $alinti, 'quote_original' => $alinti !== null ? 1 : 0, 'tr_provider' => 'none', 'last_error' => null] + $o;
    $hash = mail_outbox_satir_hash($pdo, $yeni, $kimlik);
    $ok = mail_outbox_yaz($pdo, $id, ['body_tr' => $govde, 'body_out' => $govde, 'quote_text' => $alinti, 'quote_original' => $alinti !== null ? 1 : 0,
        'tr_provider' => 'none', 'content_hash' => $hash, 'status' => 'translated', 'last_error' => null,
        'approved_by' => null, 'approved_at' => null], $once);
    if (!$ok) return $degisti;
    audit_log_event('mail_reply_preview', 'mail_outbox', $id, null, ['karakter' => mb_strlen($govde)]);
    return ['ok' => true, 'mesaj' => 'Cevap gönderilmeye hazır.', 'hash' => $hash];
}

/** Aynı cevabın (aynı ebeveyn + aynı içerik) başka satırda zaten onaylı/gönderilmiş/belirsiz olup olmadığı (dostça ön kontrol; YAPISAL koruma UNIQUE dedupe_key). */
function mail_outbox_ikiz_var(PDO $pdo, array $o): bool
{
    $st = $pdo->prepare("SELECT 1 FROM mail_outbox WHERE account_id = ? AND in_reply_to_msg_id = ? AND content_hash = ? AND id <> ? AND status IN ('approved','sending','sent','unknown') LIMIT 1");
    $st->execute([(int)$o['account_id'], (int)$o['in_reply_to_msg_id'], (string)$o['content_hash'], (int)$o['id']]);
    return (bool)$st->fetchColumn();
}

/**
 * 3. adım: onay + gönderim (Doğrudan Gönder'de mail_yaz_gonder() bunu hemen çağırır; approved_by = gönderen).
 * Yalnız $sendYetkisi=true (can_mail('send')) ile. Onay + gönderim TEK çağrı, ama onay ile SMTP arasında atomik
 * sahiplenme vardır. İkinci çağrı hiçbir şey göndermez.
 * @param array $opt smtp: callable(array $hesapCred): MailSmtpClient · imap: callable (APPEND) · simdi
 * @return array{ok:bool,durum:string,mesaj:string}
 */
function mail_outbox_onayla(PDO $pdo, int $id, array $hesapIds, int $uid, bool $sendYetkisi, string $istemciHash, array $opt = []): array
{
    if (!$sendYetkisi) return ['ok' => false, 'durum' => '', 'mesaj' => 'Göndermek için mail.send yetkisi gerekir.'];
    $o = mail_outbox_getir($pdo, $id, $hesapIds, $uid);
    if ($o === null) return ['ok' => false, 'durum' => '', 'mesaj' => 'Taslak bulunamadı.'];
    if ($o['status'] !== 'translated') {
        $d = mail_outbox_durumlari()[$o['status']] ?? $o['status'];
        return ['ok' => false, 'durum' => (string)$o['status'], 'mesaj' => "Bu cevap zaten işleme alınmış ya da onaya hazır değil (durum: $d). Tekrar gönderilmedi."];
    }
    if ($istemciHash === '' || !hash_equals((string)$o['content_hash'], $istemciHash)) {
        return ['ok' => false, 'durum' => 'translated', 'mesaj' => 'Ekrandaki içerik değişmiş; güncel metni kontrol edip yeniden onaylayın (gönderilmedi).'];
    }
    $kimlik = mail_outbox_hesap_kimligi($pdo, (int)$o['account_id']);
    if (!hash_equals(mail_outbox_satir_hash($pdo, $o, $kimlik), (string)$o['content_hash'])) {
        return ['ok' => false, 'durum' => 'translated', 'mesaj' => 'Kayıtlı içerik ya da gönderen kimliği (hesap adresi/adı/Reply-To) hazırlandıktan sonra değişmiş (gönderilmedi). İletiyi yeniden açıp gönderin.'];
    }
    if (trim((string)$o['body_out']) === '' && trim((string)($o['quote_text'] ?? '')) === '' && !mail_outbox_ek_satirlari($pdo, $id)) return ['ok' => false, 'durum' => 'translated', 'mesaj' => 'Gönderilecek metin boş.'];
    if ((int)$kimlik['is_active'] !== 1) return ['ok' => false, 'durum' => 'translated', 'mesaj' => 'Hesap pasif.'];
    if (mail_outbox_ikiz_var($pdo, $o)) return ['ok' => false, 'durum' => 'translated', 'mesaj' => 'Aynı cevap zaten onaylanmış/gönderilmiş. Çift gönderim engellendi.'];
    if (isset($opt['_kanca_onay_oncesi'])) ($opt['_kanca_onay_oncesi'])();   // YALNIZ test: ön kontrol ile onay yazımı arasındaki yarış penceresi

    $mid = mail_yeni_message_id((string)$kimlik['email']);
    try {
        $ok = mail_outbox_yaz($pdo, $id, ['status' => 'approved', 'approved_by' => $uid, 'approved_at' => date('Y-m-d H:i:s', (int)($opt['simdi'] ?? time())),
            'out_message_id' => $mid, 'approved_hash' => $istemciHash, 'dedupe_key' => mail_outbox_dedupe_anahtari($o, $istemciHash)],
            ['status' => 'translated', 'content_hash' => $istemciHash]);
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') return ['ok' => false, 'durum' => 'translated', 'mesaj' => 'Aynı cevap zaten onaylanmış/gönderilmiş (eşzamanlı onay). Çift gönderim engellendi.'];
        throw $e;
    }
    if (!$ok) return ['ok' => false, 'durum' => '', 'mesaj' => 'Bu cevap başka bir istekle işleme alındı ya da değiştirildi. Tekrar gönderilmedi.'];
    audit_log_event('mail_send_approve', 'mail_outbox', $id, null, ['onaylayan' => $uid]);
    return mail_outbox_gonder($pdo, $id, $opt);
}

/**
 * İletilen (orijinal mesajdaki) eki gönderim anında IMAP'tan çeker — TEK yol mail_ek_hazirla() (parça beyaz listesi,
 * UIDVALIDITY ve boyut denetimi orada). ACL: kaynak mesajın hesabı (yazma anında kullanıcının görünür hesabı olduğu
 * mail_yaz_gonder()'de doğrulandı; satır hash'i ref'i kapsar). Test: $opt['ek_istemci'] = callable(array $hesapCred): MailImapClient.
 * @return array{ok:bool,kod?:int,mesaj?:string,veri?:string,mime?:string}
 */
function mail_outbox_iletilen_ek_al(PDO $pdo, array $e, array $opt = []): array
{
    if (!function_exists('mail_ek_hazirla')) require_once __DIR__ . '/mail_attach.php';
    if (!function_exists('mail_mesaj_getir')) require_once __DIR__ . '/mail_view.php';
    $st = $pdo->prepare('SELECT account_id FROM mail_messages WHERE id = ?');
    $st->execute([(int)$e['kaynak_msg_id']]);
    $hesap = (int)$st->fetchColumn();
    if ($hesap <= 0) return ['ok' => false, 'kod' => 404, 'mesaj' => 'İletilen mesaj bulunamadı'];
    $r = mail_ek_hazirla($pdo, (int)$e['kaynak_msg_id'], (string)$e['kaynak_part'], [$hesap], isset($opt['ek_istemci']) ? ['istemci' => $opt['ek_istemci']] : []);
    if (!$r['ok']) return ['ok' => false, 'kod' => (int)$r['kod'], 'mesaj' => (string)$r['mesaj']];
    return ['ok' => true, 'veri' => (string)$r['veri'], 'mime' => (string)$r['mime']];
}

/** Gönderilen kopyayı KENDİSİ yazan sağlayıcılar (IMAP APPEND çift kopya olurdu) — "kopya kapalı" notu bunlarda gösterilmez. */
function mail_outbox_sunucu_kopyalar(string $smtpHost): bool
{
    return (bool)preg_match('/(^|\.)(gmail\.com|googlemail\.com|office365\.com|outlook\.com)$/i', trim($smtpHost));
}

/** Sunucunun kabul yanıtı: sırlar + e-posta adresleri temizlenir, 120 karakter (audit + giden ayrıntısı). */
function mail_outbox_sunucu_yaniti(string $yanit): string
{
    $s = preg_replace('/[^\s<>@]+@[^\s<>@]+/u', '***', mail_redact($yanit)) ?? '';
    return mb_substr(trim(preg_replace('/\s+/u', ' ', $s) ?? ''), 0, 120);
}

/**
 * Gönderilmiş iletinin teslim bilgisi (audit'ten; şema yok). Eski gönderimlerde yanıt kaydı yoktur → '' / null.
 * @return array{yanit:string,kopya:?bool} kopya: true yazıldı · false yazılamadı · null kapalı/bilinmiyor
 */
function mail_outbox_gonderim_bilgisi(PDO $pdo, int $id): array
{
    $b = ['yanit' => '', 'kopya' => null];
    try {
        $st = $pdo->prepare("SELECT action, new_values FROM audit_log WHERE module = 'mail_outbox' AND record_id = ? AND action IN ('mail_send', 'mail_send_append', 'mail_send_append_failed') ORDER BY id");
        $st->execute([$id]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if ($r['action'] === 'mail_send') $b['yanit'] = (string)(json_decode((string)$r['new_values'], true)['yanit'] ?? '');
            else $b['kopya'] = $r['action'] === 'mail_send_append';
        }
    } catch (Throwable $e) { /* bilgi satırı — ekran bozulmasın */ }
    return $b;
}

/**
 * SMTP'ye giden TEK yol. status='approved' ∧ approved_by dolu ∧ Message-ID atanmış ∧ content_hash = ONAYLANAN hash ∧ hesap aktif
 * satırı atomik sahiplenir; sahiplenme sonrası satır token ile YENİDEN okunur ve içerik onaylanan hash'le doğrulanır.
 * Koşullar sağlanmazsa HİÇBİR ŞEY yapmaz (SMTP çağrılmaz).
 * @return array{ok:bool,durum:string,mesaj:string}
 */
function mail_outbox_gonder(PDO $pdo, int $id, array $opt = []): array
{
    $simdi = (int)($opt['simdi'] ?? time());
    $token = bin2hex(random_bytes(16));
    $st = $pdo->prepare("UPDATE mail_outbox SET status = 'sending', send_token = ?, send_started_at = ?, attempts = attempts + 1, updated_at = ?
        WHERE id = ? AND status = 'approved' AND approved_by IS NOT NULL AND out_message_id IS NOT NULL AND approved_hash IS NOT NULL AND content_hash = approved_hash
          AND EXISTS (SELECT 1 FROM mail_accounts a WHERE a.id = mail_outbox.account_id AND a.is_active = 1)");
    $st->execute([$token, date('Y-m-d H:i:s', $simdi), date('Y-m-d H:i:s', $simdi), $id]);
    if ($st->rowCount() !== 1) return ['ok' => false, 'durum' => '', 'mesaj' => 'Gönderim için uygun (onaylı, hesabı aktif) kayıt yok ya da başka süreç gönderiyor. Hiçbir şey gönderilmedi.'];
    if (isset($opt['_kanca_talep_sonrasi'])) ($opt['_kanca_talep_sonrasi'])();   // YALNIZ test: sahiplenme ile yeniden okuma arası

    // Sahiplenmenin SAHİBİ olduğumuzu doğrulayarak oku (başka bir süreç satırı değiştirmişse token tutmaz → ABORT).
    $q = $pdo->prepare("SELECT * FROM mail_outbox WHERE id = ? AND status = 'sending' AND send_token = ?"); $q->execute([$id, $token]);
    $o = $q->fetch(PDO::FETCH_ASSOC);
    if (!$o) {
        audit_log_event('mail_send_failed', 'mail_outbox', $id, null, ['neden' => 'sahiplik_kayip']);
        return ['ok' => false, 'durum' => '', 'mesaj' => 'Kayıt sahiplenildikten sonra başka bir süreç tarafından değiştirildi; hiçbir şey gönderilmedi.'];
    }
    $sonlandir = function (string $durum, string $mesaj, ?string $hata = null, array $ek = []) use ($pdo, $id, $token): array {
        // Başarısızlık/belirsizlik yazımı yalnız hâlâ BİZİM token'ımızla ve sending/unknown iken (insan kararını ezme).
        // 'failed' = KESİN gönderilmedi (SMTP'ye hiç ulaşılmadı / DATA öncesi hata / sunucu "." sonrası açıkça reddetti) →
        // dedupe_key serbest kalır (iptal ile aynı ilke): yoksa aynı içerikli YENİ taslak onaylanamıyor ve yanıltıcı
        // "eşzamanlı onay" mesajı alıyordu. 'unknown'/'sending'/'sent' anahtarı KORUR — at-most-once yalnız bunlara dayanır.
        $alan = ['status' => $durum, 'last_error' => $hata !== null ? mb_substr(mail_redact($hata), 0, 250) : null] + $ek;
        if ($durum === 'failed') $alan['dedupe_key'] = null;
        $ok = mail_outbox_yaz($pdo, $id, $alan, ['status' => ['sending', 'unknown'], 'send_token' => $token]);
        return ['ok' => $durum === 'sent', 'durum' => $durum, 'mesaj' => $mesaj, '_yazildi' => $ok];
    };
    $kimlik = mail_outbox_hesap_kimligi($pdo, (int)$o['account_id']);
    // Ekler: yüklenen dosyalar diskten (sha256 hash'e girer), iletilenler yalnız ref ile — bayt'ları aşağıda IMAP'tan.
    $ekler = mail_outbox_ek_meta(mail_outbox_ek_satirlari($pdo, $id), true);
    // Gönderilecek bayt'lar = ONAYLANAN hash'in baytları (kayıt / ek dosyası kurcalanmışsa, hesap kimliği değişmişse HİÇ gönderme).
    if (!hash_equals(mail_outbox_hash($o, $kimlik, $ekler), (string)$o['approved_hash'])) {
        audit_log_event('mail_send_failed', 'mail_outbox', $id, null, ['neden' => 'butunluk']);
        return $sonlandir('failed', 'Gönderilmedi: içerik, ekler ya da gönderen kimliği onaylanandan farklı (bütünlük). Bu iletiyi iptal edip yeniden hazırlayın.', 'İçerik/ek/gönderen kimliği onaydan sonra değişmiş (bütünlük).');
    }
    $h = mail_hesap_cred_oku((int)$o['account_id'], $pdo);
    if ($h === null) {
        audit_log_event('mail_send_failed', 'mail_outbox', $id, null, ['neden' => 'kimlik_bilgisi']);
        return $sonlandir('failed', 'Gönderilmedi: hesap kimlik bilgisi çözülemedi (MAIL_MASTER_KEY).', 'Kimlik bilgisi çözülemedi.');
    }
    // İletilen ekler: GÖNDERİM ANINDA, mail_ek_hazirla() ile (ACL + parça beyaz listesi + UIDVALIDITY denetimi orada).
    // Alınamazsa SMTP'ye hiç gidilmez → 'failed' (kesin gönderilmedi; dosyalar ve satır yeniden denemeye hazır kalır).
    $giden = [];
    foreach ($ekler as $e) {
        if ($e['kaynak_msg_id'] > 0) {
            $r = mail_outbox_iletilen_ek_al($pdo, $e, $opt);
            if (!$r['ok']) {
                audit_log_event('mail_send_failed', 'mail_outbox', $id, null, ['neden' => 'iletilen_ek', 'kod' => (int)$r['kod']]);
                return $sonlandir('failed', 'Gönderilmedi: iletilen ek alınamadı (' . $r['mesaj'] . '). Daha sonra "Tekrar dene" ile deneyebilirsiniz.', 'İletilen ek alınamadı: ' . $r['mesaj']);
            }
            $giden[] = ['ad' => $e['ad'], 'mime' => $e['mime'] !== '' ? $e['mime'] : $r['mime'], 'veri' => $r['veri']];
        } else {
            $giden[] = ['ad' => $e['ad'], 'mime' => $e['mime'], 'veri' => (string)$e['veri']];
        }
    }
    $al = mail_outbox_alicilar($o);
    try {
        $ham = mail_giden_mesaj(['from_email' => $kimlik['email'], 'from_name' => (string)($kimlik['display_name'] ?? ''), 'to' => $al['to'], 'cc' => $al['cc'],
            'alici_gizli' => $al['to'] === [] && $al['zarf'] !== [],
            'reply_to' => $kimlik['reply_to'] ?: null, 'subject' => $o['subject'], 'body' => $o['body_out'], 'quote' => $o['quote_text'],
            'message_id' => $o['out_message_id'], 'in_reply_to' => $o['hdr_in_reply_to'],
            'references' => $o['hdr_references'] ? explode(' ', (string)$o['hdr_references']) : [], 'date' => $simdi, 'ekler' => $giden]);
    } catch (InvalidArgumentException $e) {
        audit_log_event('mail_send_failed', 'mail_outbox', $id, null, ['neden' => 'mesaj_olusturma']);
        return $sonlandir('failed', 'Gönderilmedi: mesaj oluşturulamadı (' . $e->getMessage() . ').', $e->getMessage());
    }
    unset($giden, $ekler);   // büyük ek baytları bellekten bırak (ham mesajda zaten var)

    $smtp = null;
    try {
        $smtp = isset($opt['smtp']) ? ($opt['smtp'])($h) : mail_smtp_baglan($h, 20.0);
        $r = $smtp->gonder((string)$kimlik['email'], $al['zarf'], $ham);
    } catch (Throwable $e) {
        $dataFazi = $smtp instanceof MailSmtpClient && $smtp->dataFazi;
        $belirsiz = ($e instanceof MailSmtpException && $e->kind === 'unknown') || ($dataFazi && !($e instanceof MailSmtpException && $e->kind === 'data_reject'));
        if ($smtp instanceof MailSmtpClient) $smtp->kapatZorla();
        $mesaj = mail_hata_metni($e);
        if ($belirsiz) {
            audit_log_event('mail_send_unknown', 'mail_outbox', $id, null, ['neden' => $e instanceof MailSmtpException ? $e->kind : 'baglanti']);
            return $sonlandir('unknown', 'Belirsiz: mesaj sunucuya iletilmiş olabilir. OTOMATİK TEKRAR GÖNDERİLMEZ — Gönderilenler klasörünü/müşteriyi kontrol edin.', $mesaj);
        }
        audit_log_event('mail_send_failed', 'mail_outbox', $id, null, ['tur' => $e instanceof MailSmtpException ? $e->kind : 'baglanti']);
        return $sonlandir('failed', 'Gönderilemedi (mesaj sunucu tarafından kabul EDİLMEDİ): ' . $mesaj, $mesaj);
    } finally {
        if ($smtp instanceof MailSmtpClient) $smtp->cikis();
    }

    // Mesaj GİTTİ. Sonucu yaz: süpürme satırı 'unknown'a çevirmiş olabilir (token hâlâ bizim) → 'sent' yine yazılır.
    // v696: sunucunun KABUL ETMEDİĞİ alıcılar kullanıcıya açıkça söylenir (eskiden yalnız audit'te sayıydı; ekran "Gönderildi" diyordu).
    $redMetin = $r['red'] ? 'Sunucu şu alıcıları KABUL ETMEDİ, onlara gitmedi: ' . implode(', ', $r['red']) : null;
    $sonuc = $sonlandir('sent', ($o['in_reply_to_msg_id'] ? 'Cevap gönderildi.' : 'İleti gönderildi.') . ($redMetin !== null ? ' DİKKAT — ' . $redMetin : ''), $redMetin, ['sent_at' => date('Y-m-d H:i:s', $simdi)]);
    if (empty($sonuc['_yazildi'])) {
        // Başka biri (insan çözümü + yeni token) satırı almış: mesaj gitti ama kayıt bizim değil → SESLİCE geçme.
        audit_log_event('mail_send_sahiplik_kaybi', 'mail_outbox', $id, null, ['mesaj_gitti' => 1]);
        error_log('[mail_outbox_gonder] KRITIK: mesaj iletildi ancak satir sahipligi kaybedildi id=' . (int)$id);
        $sonuc['mesaj'] = 'Cevap gönderildi AMA kayıt bu arada başka biri tarafından değiştirildi — durumu elle kontrol edin (çift gönderim riski).';
    }
    unset($sonuc['_yazildi']);
    audit_log_event('mail_send', 'mail_outbox', $id, null, ['mesaj_id' => (int)$o['in_reply_to_msg_id'], 'alici_sayisi' => count($al['zarf']), 'red' => count($r['red']),
        'yanit' => mail_outbox_sunucu_yaniti((string)($r['yanit'] ?? ''))]);   // v696: sunucunun kabul yanıtı (kuyruk no) — teslim sorusunda sunucu yöneticisine verilir
    if (!empty($sonuc['ok'])) mail_outbox_dosyalari_sil($pdo, $id);   // KESİN gönderildi → yüklenen ek dosyaları silinir (DB satırları kalır)
    if ($o['in_reply_to_msg_id']) {   // orijinal "cevaplandı" sayılır
        try { $pdo->prepare('UPDATE mail_messages SET needs_reply = 0, replied_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', $simdi), (int)$o['in_reply_to_msg_id']]); } catch (Throwable $e) { /* gönderim sonucu bozulmasın */ }
    }
    // Gönderilen kopya: best-effort, YALNIZ hesapta açıksa. Hata gönderimi geri almaz/etkilemez.
    // v696: klasör adı boşsa keşfedilen Gönderilenler klasörü kullanılır; kopya yazılamadıysa / kapalıysa SESSİZ kalınmaz.
    $klasor = trim((string)$kimlik['sent_folder']);
    if ($klasor === '' && function_exists('mail_klasor_rol_adi')) $klasor = (string)mail_klasor_rol_adi($pdo, (int)$o['account_id'], 'sent');
    if ((int)$kimlik['append_sent'] !== 1) {
        if (!mail_outbox_sunucu_kopyalar((string)($h['smtp_host'] ?? ''))) $sonuc['mesaj'] .= ' Kopyası Gönderilenler klasörüne yazılmadı (Mail Hesapları\'nda kapalı).';
    } elseif ($klasor === '') {
        $sonuc['mesaj'] .= ' Kopyası yazılamadı: Gönderilenler klasörü bilinmiyor (Mail Hesapları\'nda yazın).';
        audit_log_event('mail_send_append_failed', 'mail_outbox', $id, null, ['neden' => 'klasor_yok']);
    } else {
        $imap = null;
        try {
            $imap = isset($opt['imap']) ? ($opt['imap'])($h) : mail_imap_baglan($h, 15.0);
            $imap->ekle($klasor, $ham, '\\Seen');
            audit_log_event('mail_send_append', 'mail_outbox', $id, null, ['tamam' => 1]);
        } catch (Throwable $e) {
            $sonuc['mesaj'] .= ' Ancak kopyası Gönderilenler klasörüne yazılamadı.';
            audit_log_event('mail_send_append_failed', 'mail_outbox', $id, null, ['neden' => mb_substr(mail_hata_metni($e), 0, 80)]);
        } finally { if ($imap instanceof MailImapClient) $imap->cikis(); }
    }
    return $sonuc;
}

/** failed → kullanıcı AÇIKÇA tekrar dener (aynı onaylı içerik + aynı Message-ID). */
function mail_outbox_tekrar(PDO $pdo, int $id, array $hesapIds, int $uid, bool $sendYetkisi, array $opt = []): array
{
    if (!$sendYetkisi) return ['ok' => false, 'durum' => '', 'mesaj' => 'Göndermek için mail.send yetkisi gerekir.'];
    $o = mail_outbox_getir($pdo, $id, $hesapIds, $uid);
    if ($o === null) return ['ok' => false, 'durum' => '', 'mesaj' => 'Kayıt bulunamadı.'];
    if ($o['status'] !== 'failed') return ['ok' => false, 'durum' => (string)$o['status'], 'mesaj' => 'Yalnız "Gönderilemedi" durumundaki ileti yeniden denenebilir.'];
    $kimlik = mail_outbox_hesap_kimligi($pdo, (int)$o['account_id']);
    if (!$o['out_message_id'] || !$o['content_hash'] || !hash_equals(mail_outbox_satir_hash($pdo, $o, $kimlik), (string)$o['content_hash'])) {
        return ['ok' => false, 'durum' => 'failed', 'mesaj' => 'Kayıtlı içerik, ekler ya da gönderen kimliği doğrulanamadı; iletiyi iptal edip yeniden yazın.'];
    }
    if ((int)$kimlik['is_active'] !== 1) return ['ok' => false, 'durum' => 'failed', 'mesaj' => 'Hesap pasif.'];
    if (mail_outbox_ikiz_var($pdo, $o)) return ['ok' => false, 'durum' => 'failed', 'mesaj' => 'Aynı cevap zaten onaylanmış/gönderilmiş. Çift gönderim engellendi.'];
    try {
        $ok = mail_outbox_yaz($pdo, $id, ['status' => 'approved', 'approved_by' => $uid, 'approved_at' => date('Y-m-d H:i:s', (int)($opt['simdi'] ?? time())),
            'approved_hash' => $o['content_hash'], 'dedupe_key' => mail_outbox_dedupe_anahtari($o, (string)$o['content_hash'])],
            ['status' => 'failed', 'content_hash' => $o['content_hash']]);
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') return ['ok' => false, 'durum' => 'failed', 'mesaj' => 'Aynı cevap zaten onaylanmış/gönderilmiş. Çift gönderim engellendi.'];
        throw $e;
    }
    if (!$ok) return ['ok' => false, 'durum' => '', 'mesaj' => 'Kayıt başka bir istekle değiştirildi.'];
    audit_log_event('mail_send_approve', 'mail_outbox', $id, null, ['onaylayan' => $uid, 'tekrar' => 1]);
    return mail_outbox_gonder($pdo, $id, $opt);
}

/**
 * 'unknown' çözümü — İNSAN kararı: "Gönderildi" ya da "Gönderilmedi (tekrar denenebilir)".
 * @param string $karar gonderildi | gonderilmedi
 */
function mail_outbox_belirsiz_coz(PDO $pdo, int $id, array $hesapIds, int $uid, bool $sendYetkisi, string $karar): array
{
    if (!$sendYetkisi) return ['ok' => false, 'mesaj' => 'Bu karar için mail.send yetkisi gerekir.'];
    $o = mail_outbox_getir($pdo, $id, $hesapIds, $uid);
    if ($o === null) return ['ok' => false, 'mesaj' => 'Kayıt bulunamadı.'];
    if ($o['status'] !== 'unknown') return ['ok' => false, 'mesaj' => 'Yalnız "Belirsiz" durumdaki kayıt çözülebilir.'];
    if ($karar === 'gonderildi') {
        $ok = mail_outbox_yaz($pdo, $id, ['status' => 'sent', 'sent_at' => date('Y-m-d H:i:s'), 'last_error' => 'Belirsizlik, kullanıcı tarafından "gönderildi" olarak doğrulandı.'], ['status' => 'unknown']);
        if ($ok && $o['in_reply_to_msg_id']) $pdo->prepare('UPDATE mail_messages SET needs_reply = 0, replied_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s'), (int)$o['in_reply_to_msg_id']]);
        if ($ok) mail_outbox_dosyalari_sil($pdo, $id);   // insan "gönderildi" dedi = kesin; yüklenen ekler artık gerekmez
    } elseif ($karar === 'gonderilmedi') {
        // İnsan "gönderilmedi" dedi → 'failed' ile aynı kural: dedupe_key serbest (tekrar dene anahtarı yeniden alır).
        $ok = mail_outbox_yaz($pdo, $id, ['status' => 'failed', 'dedupe_key' => null, 'last_error' => 'Belirsizlik, kullanıcı tarafından "gönderilmedi" olarak doğrulandı; tekrar denenebilir.'], ['status' => 'unknown']);
    } else return ['ok' => false, 'mesaj' => 'Geçersiz karar.'];
    if ($ok) audit_log_event('mail_send_resolve', 'mail_outbox', $id, null, ['karar' => $karar, 'kullanici' => $uid]);
    return ['ok' => $ok, 'mesaj' => $ok ? ($karar === 'gonderildi' ? 'Gönderildi olarak işaretlendi.' : 'Gönderilmedi olarak işaretlendi; yeniden deneyebilirsiniz.') : 'Kayıt başka bir istekle değiştirildi.'];
}

function mail_outbox_iptal(PDO $pdo, int $id, array $hesapIds, int $uid): array
{
    $o = mail_outbox_getir($pdo, $id, $hesapIds, $uid);
    if ($o === null) return ['ok' => false, 'mesaj' => 'Kayıt bulunamadı.'];
    foreach (['draft', 'translated', 'approved', 'failed'] as $d) {
        // dedupe_key serbest bırakılır: iptal edilen (hiç iletilmemiş) içerik sonradan yeniden onaylanabilsin.
        if ($o['status'] === $d && mail_outbox_yaz($pdo, $id, ['status' => 'cancelled', 'approved_by' => null, 'dedupe_key' => null], ['status' => $d])) {
            audit_log_event('mail_reply_cancel', 'mail_outbox', $id, null, ['onceki' => $d, 'kullanici' => $uid]);
            mail_outbox_dosyalari_sil($pdo, $id);
            return ['ok' => true, 'mesaj' => 'İleti iptal edildi (gönderilmedi).'];
        }
    }
    return ['ok' => false, 'mesaj' => 'Bu durumdaki ileti iptal edilemez (' . (mail_outbox_durumlari()[$o['status']] ?? $o['status']) . ').'];
}

/**
 * Bakım (cron + okuyucu görünümü):
 *  • 'sending'de MAIL_OUTBOX_TAKILI_SN'den uzun takılı kalan (süreç ölümü) → 'unknown'. Otomatik TEKRAR YOK.
 *    (SMTP istemcisinin toplam bütçesi bunun çok altında; süren bir gönderim bu eşiğe ulaşamaz.)
 *  • 'approved'da MAIL_OUTBOX_ONAY_OMRU_SN'den uzun bekleyen onay GEÇERSİZ → 'translated' (yeniden onay şart; hiç gönderilmemişti).
 * @return int etkilenen satır sayısı
 */
function mail_outbox_takili_isaretle(PDO $pdo, ?int $simdi = null): int
{
    if (!mail_tablo_var($pdo, 'mail_outbox')) return 0;
    $t = $simdi ?? time(); $n = 0;
    $st = $pdo->prepare("SELECT id FROM mail_outbox WHERE status = 'sending' AND send_started_at < ?");
    $st->execute([date('Y-m-d H:i:s', $t - MAIL_OUTBOX_TAKILI_SN)]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
        if (mail_outbox_yaz($pdo, (int)$id, ['status' => 'unknown', 'last_error' => 'Gönderim ' . intdiv(MAIL_OUTBOX_TAKILI_SN, 60) . ' dakikadan uzun süre "gönderiliyor" durumunda kaldı; sonucu belirsiz — Gönderilenler klasörünü/müşteriyi kontrol edip elle çözün.'], ['status' => 'sending'])) {
            $n++; audit_log_event('mail_send_unknown', 'mail_outbox', (int)$id, null, ['neden' => 'takili_surec']);
        }
    }
    $st = $pdo->prepare("SELECT id FROM mail_outbox WHERE status = 'approved' AND approved_at < ?");
    $st->execute([date('Y-m-d H:i:s', $t - MAIL_OUTBOX_ONAY_OMRU_SN)]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
        if (mail_outbox_yaz($pdo, (int)$id, ['status' => 'translated', 'approved_by' => null, 'approved_at' => null, 'approved_hash' => null, 'dedupe_key' => null, 'out_message_id' => null,
            'last_error' => 'Onay süresi doldu (gönderim başlamamıştı); yeniden onaylayın.'], ['status' => 'approved'])) {
            $n++; audit_log_event('mail_approval_expired', 'mail_outbox', (int)$id);
        }
    }
    return $n;
}
