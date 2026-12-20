<?php
// =========================================================
// config/mail_yaz.php — Webmail YAZMA servisi (F4): yeni ileti · cevap · tümünü cevapla · ilet · taslak
//
// DOĞRUDAN GÖNDER (sahip kararı 2026-12-19): "Gönder" tek çağrı = doğrula → satır kur/güncelle → ekleri sakla →
// hash → onay (approved_by = gönderen) → mail_outbox_gonder(). SMTP'ye giden TEK yol yine mail_outbox_gonder()'dir;
// at-most-once değişmezleri (atomik sahiplenme, content_hash/approved_hash, dedupe_key, 'unknown' asla otomatik
// yeniden gönderilmez) config/mail_outbox.php'dedir ve burada DEĞİŞTİRİLMEZ.
//
// Kurallar:
//  • ACL: her işlem çağıranın verdiği $hesapIds (kullanıcının KENDİ görünür hesapları) ile sınırlıdır; yabancı hesap /
//    yabancı mesaj "bulunamadı" gibi davranır.
//  • Çift gönderim: form anahtarı (idempotency_key, 16-64) — aynı form ikinci kez gelirse mevcut satır döner, YENİDEN
//    GÖNDERİLMEZ ('failed' de otomatik denenmez; kullanıcı "Tekrar dene"ye basar).
//  • Yüklenen ek: storage/mail/outbox/<id>/<rastgele> (web'e kapalı), MIME türü finfo ile (istemciye güvenilmez),
//    çalıştırılabilir uzantılar reddedilir; kesin 'sent' sonrası dosyalar silinir ('failed' tekrar için saklar).
//  • İletilen ek: yalnız kaynak mesaj + parça referansı saklanır; baytlar gönderim anında IMAP'tan çekilir.
//  • Konu/gövde BÜYÜK HARFE ÇEVRİLMEZ (Mail Merkezi giden metinleri Türkçe büyük harf kuralının açık istisnasıdır).
//  • Webmail v2 şeması yoksa (mail_outbox_v2() false): tek alıcı, Cc/Bcc ve ek yok; yeni ileti + cevap + eksiz ilet çalışır.
//  • Audit'e adres / gövde / konu / dosya adı YAZILMAZ (yalnız id, tür, sayılar).
// =========================================================
declare(strict_types=1);

const MAIL_YAZ_MAX_ALICI        = 50;
const MAIL_YAZ_EK_DOSYA_MAX     = 15728640;   // 15 MB / dosya
const MAIL_YAZ_EK_TOPLAM_MAX    = 20971520;   // 20 MB / ileti (base64 ile ~27 MB < SMTP 25 MB sınırına yakın; çoğu sağlayıcı 25 MB)
const MAIL_YAZ_EK_ADET_MAX      = 20;
const MAIL_YAZ_KONU_MAX         = 500;
const MAIL_YAZ_ILET_METIN_MAX   = 100000;     // iletilen orijinal metnin üst sınırı (karakter)

/** @return list<string> */
function mail_yaz_turleri(): array { return ['new', 'reply', 'replyall', 'forward']; }

/** Yüklenmesi / iletilmesi YASAK uzantılar (çalıştırılabilir / betik; Gmail'in engellediklerinin alt kümesi). */
function mail_yaz_engelli_uzanti(string $ad): bool
{
    static $yasak = ['exe', 'com', 'bat', 'cmd', 'scr', 'pif', 'msi', 'msp', 'mst', 'msc', 'js', 'jse', 'vbs', 'vbe', 'vb', 'wsf', 'wsh', 'wsc',
        'ps1', 'psm1', 'psd1', 'jar', 'jnlp', 'hta', 'cpl', 'lnk', 'reg', 'dll', 'sys', 'drv', 'ocx', 'scf', 'sct', 'shb', 'inf', 'ins', 'isp',
        'gadget', 'application', 'appx', 'appxbundle', 'msix', 'msixbundle', 'apk', 'xll', 'vxd', 'cab', 'chm', 'hlp', 'mde', 'ade', 'adp', 'diagcab'];
    $ad = (string)preg_replace('/[\x{200b}-\x{200f}\x{202a}-\x{202e}\x{2066}-\x{2069}\x{feff}]/u', '', mb_scrub($ad, 'UTF-8'));
    $ad = (string)preg_replace('/[\s.\x{00a0}\x{3000}]+$/u', '', $ad);   // "fatura.exe." / "fatura.exe  " → Windows .exe kaydeder
    return in_array(strtolower((string)pathinfo($ad, PATHINFO_EXTENSION)), $yasak, true);
}

/** finfo'nun çalıştırılabilir dediği içerik (uzantısı değiştirilmiş .exe vb.). */
function mail_yaz_engelli_mime(string $mime): bool
{
    return (bool)preg_match('#^application/(x-dosexec|x-msdownload|x-executable|x-sharedlib|x-mach-binary|vnd\.microsoft\.portable-executable|x-msi|x-ms-shortcut|java-archive|x-java-archive)\b#i', $mime);
}

/** Dosya adı temizliği (yön/sıfır genişlik karakteri, yol ayracı, kontrol karakteri, sondaki nokta yok; ≤180). */
function mail_yaz_dosya_adi(string $ad): string
{
    $ad = mail_mime_gonder_adi($ad);
    $ad = trim((string)preg_replace('/[\x00-\x1f\x7f]/u', '', $ad));
    return $ad !== '' ? $ad : 'ek';
}

/**
 * Alıcı alanı → adres listesi. Girdi: "a@b.com, Ad Soyad <c@d.com>; \"Soyad, Ad\" <e@f.com>" ya da dizi.
 * @return array{liste:list<array{name:string,email:string}>,gecersiz:list<string>}
 */
function mail_yaz_adres_coz($v): array
{
    $parcalar = [];
    foreach (is_array($v) ? $v : [$v] as $s) {
        if (!is_scalar($s)) continue;
        $s = (string)$s; $buf = ''; $tirnak = false; $aci = 0;
        for ($i = 0, $n = strlen($s); $i < $n; $i++) {
            $c = $s[$i];
            if ($c === '"' && ($i === 0 || $s[$i - 1] !== '\\')) $tirnak = !$tirnak;
            elseif (!$tirnak && $c === '<') $aci++;
            elseif (!$tirnak && $c === '>' && $aci) $aci--;
            elseif (!$tirnak && !$aci && ($c === ',' || $c === ';' || $c === "\n" || $c === "\r")) { $parcalar[] = $buf; $buf = ''; continue; }
            $buf .= $c;
        }
        $parcalar[] = $buf;
    }
    $liste = []; $gecersiz = []; $goruldu = [];
    foreach ($parcalar as $t) {
        $t = trim(mail_mime_temiz($t));
        if ($t === '') continue;
        $ad = ''; $email = $t;
        if (preg_match('/^(.*)<([^<>]*)>\s*$/s', $t, $m)) { $ad = trim($m[1]); $email = trim($m[2]); }
        $ad = trim(stripcslashes(trim($ad, " \t\"")));
        $ad = mb_substr(trim((string)preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $ad)), 0, 150);
        $email = strtolower($email);
        if (preg_match('/[\s\x00-\x1f\x7f<>",;]/', $email) || strlen($email) > 190 || !filter_var($email, FILTER_VALIDATE_EMAIL)) { $gecersiz[] = mb_substr($t, 0, 80); continue; }
        if (isset($goruldu[$email])) continue;
        $goruldu[$email] = true;
        $liste[] = ['name' => $ad, 'email' => $email];
    }
    return ['liste' => $liste, 'gecersiz' => $gecersiz];
}

/** list<{name,email}> → "Ad <e>, e2" (form alanına geri basmak için). */
function mail_yaz_adres_metni(array $liste): string
{
    return implode(', ', array_map(static function (array $a): string {
        $ad = trim((string)($a['name'] ?? ''));
        if ($ad === '') return (string)$a['email'];
        return (preg_match('/[",;<>@]/', $ad) ? '"' . addcslashes($ad, '"\\') . '"' : $ad) . ' <' . $a['email'] . '>';
    }, $liste));
}

/** "Fwd: " + normalize konu (Re/Fwd önekleri tekrarlanmaz). */
function mail_ilet_konusu(string $konu): string
{
    $n = function_exists('mail_konu_norm') ? mail_konu_norm($konu) : trim($konu);
    return 'Fwd: ' . ($n !== '' ? $n : '(konu yok)');
}

/** İletilen ileti bloğu: başlık satırları (Kimden/Tarih/Konu/Kime/Bilgi) + orijinal düz metin. */
function mail_yaz_ilet_blogu(array $m): string
{
    $adres = static fn(array $l): string => implode(', ', array_map(static fn($a) => trim(((string)($a['name'] ?? '') !== '' ? $a['name'] . ' ' : '') . '<' . ($a['email'] ?? '') . '>'), $l));
    $kimden = trim(((string)($m['from_name'] ?? '') !== '' ? $m['from_name'] . ' ' : '') . '<' . ($m['from_addr'] ?? '') . '>');
    $t = strtotime((string)($m['received_at'] ?? ''));
    $metin = trim((string)($m['body_text'] ?? ''));
    if ($metin === '' && trim((string)($m['body_html_safe'] ?? '')) !== '' && function_exists('mail_html_to_text')) $metin = trim(mail_html_to_text((string)$m['body_html_safe']));
    $tek = static fn(string $s): string => (string)preg_replace('/[\r\n]+/', ' ', $s);
    $s = "---------- İletilen ileti ----------\n"
        . 'Kimden: ' . $tek($kimden) . "\n"
        . 'Tarih: ' . ($t ? date('d.m.Y H:i', $t) : '') . "\n"
        . 'Konu: ' . $tek((string)($m['subject'] ?? '')) . "\n"
        . 'Kime: ' . $tek($adres((array)($m['to_list'] ?? []))) . "\n";
    if (!empty($m['cc_list'])) $s .= 'Bilgi: ' . $tek($adres((array)$m['cc_list'])) . "\n";
    return $s . "\n" . mb_substr($metin, 0, MAIL_YAZ_ILET_METIN_MAX);
}

/** Hesap imzası (v2 kolonu `signature`; yoksa boş). */
function mail_yaz_imza(PDO $pdo, int $hesapId): string
{
    if ($hesapId <= 0 || !function_exists('mail_v2_kolon_var') || !mail_v2_kolon_var($pdo, 'mail_accounts', 'signature')) return '';
    $st = $pdo->prepare('SELECT signature FROM mail_accounts WHERE id = ?');
    $st->execute([$hesapId]);
    return trim(str_replace(["\r\n", "\r"], "\n", (string)$st->fetchColumn()));
}

/** Gövde şablonu: boş satırlar + (varsa) imza. */
function mail_yaz_govde_sablonu(PDO $pdo, int $hesapId): string
{
    $imza = mail_yaz_imza($pdo, $hesapId);
    return $imza !== '' ? "\n\n" . $imza : '';
}

/**
 * Kullanıcının GÖNDEREBİLECEĞİ hesaplar (görünür ∧ aktif ∧ SMTP şifresi tanımlı) — "Kimden" seçicisi.
 * @return list<array{id:int,email:string,label:string,display_name:string}>
 */
function mail_yaz_gonderilebilir_hesaplar(PDO $pdo, array $hesapIds): array
{
    $ids = array_values(array_filter(array_map('intval', $hesapIds), static fn(int $i): bool => $i > 0));
    if (!$ids) return [];
    $st = $pdo->prepare('SELECT id, email, label, display_name FROM mail_accounts WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ") AND is_active = 1 AND smtp_pass_enc IS NOT NULL AND smtp_pass_enc <> '' ORDER BY label, id");
    $st->execute($ids);
    return array_map(static fn(array $r): array => ['id' => (int)$r['id'], 'email' => (string)$r['email'], 'label' => (string)$r['label'], 'display_name' => (string)($r['display_name'] ?? '')], $st->fetchAll(PDO::FETCH_ASSOC));
}

/** İletilebilir ekler listesi (orijinal attachments_json'dan). */
function mail_yaz_iletilebilir_ekler(array $m): array
{
    $out = [];
    foreach ((array)($m['ekler'] ?? []) as $e) {
        $part = (string)($e['part'] ?? '');
        if (!preg_match('/^\d+(\.\d+)*$/', $part)) continue;
        $ad = (string)($e['filename'] ?? 'ek');
        $boyut = (int)($e['size'] ?? 0);
        $engelli = mail_yaz_engelli_uzanti($ad);
        $buyuk = $boyut > MAIL_YAZ_EK_DOSYA_MAX;
        $out[] = ['part' => $part, 'filename' => $ad, 'mime' => (string)($e['mime'] ?? ''), 'size' => $boyut, 'inline' => !empty($e['inline']),
            'engelli' => $engelli, 'buyuk' => $buyuk, 'secili' => !$engelli && !$buyuk && empty($e['inline'])];
    }
    return $out;
}

/**
 * Yazma penceresi ön dolgusu.
 * @param string $tur new | reply | replyall | forward  (new için $msgId yok sayılır)
 * @return array{ok:bool,mesaj:string,tur:string,msg_id:int,account_id:int,hesaplar:list<array>,to:list<array>,cc:list<array>,bcc:list<array>,
 *   to_metin:string,cc_metin:string,bcc_metin:string,konu:string,govde:string,alinti:?string,alinti_ekle:bool,ilet_ekler:list<array>,
 *   v2:bool,idem:string,uyari:string}
 *   govde = düzenlenebilir metin şablonu (imza dahil). alinti = cevap alıntısı / iletilen ileti bloğu (salt okunur önizleme;
 *   gönderimde SUNUCUDA kaynak mesajdan yeniden üretilir — istemciden alınmaz).
 */
function mail_yaz_hazirla(PDO $pdo, int $msgId, string $tur, array $hesapIds, int $uid): array
{
    $v2 = mail_outbox_v2($pdo);
    $hesaplar = mail_yaz_gonderilebilir_hesaplar($pdo, $hesapIds);
    $bos = ['ok' => false, 'mesaj' => '', 'tur' => $tur, 'msg_id' => 0, 'account_id' => 0, 'hesaplar' => $hesaplar, 'to' => [], 'cc' => [], 'bcc' => [],
        'to_metin' => '', 'cc_metin' => '', 'bcc_metin' => '', 'konu' => '', 'govde' => '', 'alinti' => null, 'alinti_ekle' => false, 'ilet_ekler' => [],
        'v2' => $v2, 'idem' => bin2hex(random_bytes(16)), 'uyari' => ''];
    if (!in_array($tur, mail_yaz_turleri(), true)) return ['mesaj' => 'Geçersiz işlem türü.'] + $bos;
    if ($tur === 'new') {
        $hid = $hesaplar[0]['id'] ?? 0;
        $r = ['ok' => true, 'account_id' => $hid, 'govde' => mail_yaz_govde_sablonu($pdo, $hid)] + $bos;
        if (!$hesaplar) $r['uyari'] = 'Gönderim yapılabilecek (aktif, SMTP şifresi tanımlı) bir hesabınız yok.';
        return $r;
    }
    $m = mail_mesaj_getir($pdo, $msgId, $hesapIds);
    if ($m === null) return ['mesaj' => 'Mesaj bulunamadı.'] + $bos;
    $hid = (int)$m['account_id'];
    $kimlik = mail_outbox_hesap_kimligi($pdo, $hid);
    $kendi = array_values(array_filter([strtolower(trim((string)$kimlik['email'])), strtolower(trim((string)($kimlik['reply_to'] ?? '')))]));
    $r = ['ok' => true, 'msg_id' => $msgId, 'account_id' => $hid, 'govde' => mail_yaz_govde_sablonu($pdo, $hid)] + $bos;
    if ($tur === 'forward') {
        $r['konu'] = mail_ilet_konusu((string)$m['subject']);
        $r['alinti'] = mail_yaz_ilet_blogu($m); $r['alinti_ekle'] = true;
        $r['ilet_ekler'] = $v2 ? mail_yaz_iletilebilir_ekler($m) : [];
        if (!$v2 && !empty($m['ekler'])) $r['uyari'] = 'Ekler iletilemiyor: veritabanı güncellemesi (migrate.php › Mail Webmail kartı) gerekli.';
        return $r;
    }
    $r['konu'] = mail_yanit_konusu((string)$m['subject']);
    $r['alinti'] = mail_alinti_olustur($m); $r['alinti_ekle'] = true;
    $gonderilen = mail_mesaj_gonderilen_mi($pdo, $m);
    if ($gonderilen) {
        $to = array_values((array)$m['to_list']);   // kendi gönderdiğimiz maile cevap = asıl alıcılara (Gmail davranışı)
    } else {
        $adr = strtolower(trim((string)($m['reply_to_addr'] ?: $m['from_addr'])));
        $to = filter_var($adr, FILTER_VALIDATE_EMAIL) ? [['name' => (string)($m['reply_to_addr'] ? '' : ($m['from_name'] ?? '')), 'email' => $adr]] : [];
        if (!$to) $r['uyari'] = 'Cevaplanacak adres geçersiz ya da yok; alıcıyı elle yazın.';
    }
    $cc = [];
    if ($tur === 'replyall') {
        if (!$gonderilen) foreach ((array)$m['to_list'] as $a) $to[] = $a;
        $cc = array_values((array)$m['cc_list']);
    }
    // Tekilleştir + kendi hesap adresimizi çıkar (tümünü cevapla kendimize gitmesin); Cc'de To'dakiler tekrar etmez.
    $goruldu = array_fill_keys($kendi, true);
    $temiz = static function (array $l) use (&$goruldu): array {
        $o = [];
        foreach ($l as $a) {
            $e = strtolower(trim((string)($a['email'] ?? '')));
            if ($e === '' || isset($goruldu[$e]) || !filter_var($e, FILTER_VALIDATE_EMAIL)) continue;
            $goruldu[$e] = true; $o[] = ['name' => (string)($a['name'] ?? ''), 'email' => $e];
        }
        return $o;
    };
    $to = $temiz($to); $cc = $temiz($cc);
    if (!$v2 && ($cc || count($to) > 1)) {
        $r['uyari'] = 'Tek alıcılı kip: Bilgi (Cc) ve çoklu alıcı için veritabanı güncellemesi (migrate.php › Mail Webmail kartı) gerekli; yalnız ilk alıcı kaldı.';
        $to = array_slice($to, 0, 1); $cc = [];
    }
    $r['to'] = $to; $r['cc'] = $cc; $r['to_metin'] = mail_yaz_adres_metni($to); $r['cc_metin'] = mail_yaz_adres_metni($cc);
    return $r;
}

/**
 * $_FILES['ekler'] (çoklu ya da tekil) → normalize liste; YALNIZ gerçekten yüklenmiş (is_uploaded_file) dosyalar.
 * @return list<array{name:string,tmp_name:string,size:int,error:int}>
 */
function mail_yaz_dosyalar_normalize(?array $f): array
{
    if (!$f || !isset($f['name'])) return [];
    $out = [];
    $coklu = is_array($f['name']);
    $n = $coklu ? count($f['name']) : 1;
    for ($i = 0; $i < $n; $i++) {
        $al = static fn(string $k) => $coklu ? ($f[$k][$i] ?? null) : ($f[$k] ?? null);
        $err = (int)($al('error') ?? UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_NO_FILE) continue;
        $tmp = (string)($al('tmp_name') ?? '');
        if ($err === UPLOAD_ERR_OK && ($tmp === '' || !is_uploaded_file($tmp))) continue;
        $out[] = ['name' => (string)($al('name') ?? ''), 'tmp_name' => $tmp, 'size' => (int)($al('size') ?? 0), 'error' => $err];
    }
    return $out;
}

/** Hesap gönderime uygun mu (görünür + aktif + SMTP şifresi). @return string hata metni, uygunsa '' */
function mail_yaz_hesap_engeli(PDO $pdo, int $hesapId, array $hesapIds, bool $gonderim): string
{
    if ($hesapId <= 0 || !in_array($hesapId, array_map('intval', $hesapIds), true)) return 'Gönderen hesap bulunamadı.';
    $st = $pdo->prepare('SELECT is_active, smtp_pass_enc FROM mail_accounts WHERE id = ?');
    $st->execute([$hesapId]);
    $h = $st->fetch(PDO::FETCH_ASSOC);
    if (!$h) return 'Gönderen hesap bulunamadı.';
    if (!$gonderim) return '';
    if ((int)$h['is_active'] !== 1) return 'Hesap pasif.';
    if (($h['smtp_pass_enc'] ?? '') === '') return 'Hesapta SMTP şifresi tanımlı değil.';
    return '';
}

/** Form anahtarıyla (kullanıcının görünür hesaplarında) mevcut satır. */
function mail_yaz_anahtar_satiri(PDO $pdo, string $idem, array $hesapIds): ?array
{
    $ids = array_values(array_filter(array_map('intval', $hesapIds), static fn(int $i): bool => $i > 0));
    if (!$ids) return null;
    $st = $pdo->prepare('SELECT * FROM mail_outbox WHERE idempotency_key = ? AND account_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY id LIMIT 1');
    $st->execute(array_merge([$idem], $ids));
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/**
 * Ortak: doğrula → satır kur/güncelle (status='draft') → ekleri sakla. SMTP YOK.
 * @return array{ok:bool,mesaj:string,id:int,durum?:string,mevcut?:bool}
 */
function mail_yaz_kaydet_ic(PDO $pdo, array $ctx, array $in, array $dosyalar, array $opt, bool $gonderim): array
{
    $hata = static fn(string $m, int $id = 0): array => ['ok' => false, 'mesaj' => $m, 'id' => $id, 'durum' => ''];
    $uid = (int)($ctx['uid'] ?? 0);
    $hesapIds = array_values(array_map('intval', (array)($ctx['hesapIds'] ?? [])));
    $idem = (string)($in['idem'] ?? '');
    if (!preg_match('/^[A-Za-z0-9_-]{16,64}$/', $idem)) return $hata('Form anahtarı geçersiz; sayfayı yenileyin.');
    $v2 = mail_outbox_v2($pdo);

    // Aynı form ikinci kez: taslak değilse ASLA yeniden işleme (çift tık / geri tuşu / yeniden gönderim).
    $mevcut = mail_yaz_anahtar_satiri($pdo, $idem, $hesapIds);
    if ($mevcut !== null && !mail_taslak_erisir_mi($mevcut, $uid)) return $hata('Taslak bulunamadı.');   // başkasının taslağı
    if ($mevcut !== null && $mevcut['status'] !== 'draft') {
        $d = (string)$mevcut['status'];
        return ['ok' => $d === 'sent', 'mesaj' => 'Bu ileti zaten işleme alınmış (durum: ' . (mail_outbox_durumlari()[$d] ?? $d) . '). Tekrar gönderilmedi.', 'id' => (int)$mevcut['id'], 'durum' => $d, 'mevcut' => true];
    }
    $taslakId = (int)($in['taslak_id'] ?? 0);
    if ($taslakId > 0 && ($mevcut === null || (int)$mevcut['id'] !== $taslakId)) return $hata('Taslak bulunamadı ya da form anahtarı bu taslağa ait değil.');

    $tur = (string)($in['tur'] ?? ($mevcut['kind'] ?? '') ?: 'new');
    if (!in_array($tur, mail_yaz_turleri(), true)) return $hata('Geçersiz işlem türü.');
    $kaynak = null; $msgId = (int)($in['msg_id'] ?? 0);
    if ($tur !== 'new') {
        if ($msgId <= 0 && $mevcut !== null) $msgId = (int)($tur === 'forward' ? ($mevcut['fwd_msg_id'] ?? 0) : ($mevcut['in_reply_to_msg_id'] ?? 0));
        $kaynak = mail_mesaj_getir($pdo, $msgId, $hesapIds);
        if ($kaynak === null) return $hata($tur === 'forward' ? 'İletilecek mesaj bulunamadı.' : 'Cevaplanan mesaj bulunamadı.');
    }
    $hesapId = (int)($in['account_id'] ?? 0);
    if ($hesapId <= 0) $hesapId = $kaynak !== null ? (int)$kaynak['account_id'] : (int)($mevcut['account_id'] ?? 0);
    if (($e = mail_yaz_hesap_engeli($pdo, $hesapId, $hesapIds, $gonderim)) !== '') return $hata($e);

    // Alıcılar
    $al = [];
    foreach (['to', 'cc', 'bcc'] as $k) {
        $c = mail_yaz_adres_coz($in[$k] ?? '');
        if ($c['gecersiz']) return $hata('Geçersiz e-posta adresi: ' . $c['gecersiz'][0]);
        $al[$k] = $c['liste'];
    }
    $goruldu = [];
    foreach (['to', 'cc', 'bcc'] as $k) {   // aynı adres iki listede olmaz (öncelik To > Cc > Bcc)
        $al[$k] = array_values(array_filter($al[$k], static function (array $a) use (&$goruldu): bool { if (isset($goruldu[$a['email']])) return false; $goruldu[$a['email']] = true; return true; }));
    }
    $toplamAlici = count($goruldu);
    if ($toplamAlici > MAIL_YAZ_MAX_ALICI) return $hata('En çok ' . MAIL_YAZ_MAX_ALICI . ' alıcı yazılabilir.');
    if ($gonderim && $toplamAlici === 0) return $hata('En az bir alıcı yazın.');
    if (!$v2 && ($al['cc'] || $al['bcc'] || count($al['to']) > 1)) return $hata('Bilgi (Cc), Gizli (Bcc) ve birden çok alıcı için veritabanı güncellemesi gerekir (migrate.php › Mail Webmail kartı). Şimdilik tek alıcı yazın.');

    // Konu + gövde (BÜYÜK HARFE ÇEVRİLMEZ — giden mail metni istisnası)
    $konu = trim(mail_mime_temiz((string)preg_replace('/[\r\n\t]+/', ' ', (string)($in['konu'] ?? ''))));
    if (mb_strlen($konu) > MAIL_YAZ_KONU_MAX) return $hata('Konu en çok ' . MAIL_YAZ_KONU_MAX . ' karakter olabilir.');
    $govde = rtrim(mail_mime_temiz(str_replace(["\r\n", "\r"], "\n", (string)($in['govde'] ?? ''))));
    $govde = (string)preg_replace('/^\n+/', '', $govde);
    if (mb_strlen($govde) > MAIL_CEVAP_MAX) return $hata('İleti metni en çok ' . MAIL_CEVAP_MAX . ' karakter olabilir.');
    $alintiEkle = $kaynak !== null && (array_key_exists('alinti', $in) ? !empty($in['alinti']) : true);
    $alinti = null;
    if ($alintiEkle) $alinti = $tur === 'forward' ? mail_yaz_ilet_blogu($kaynak) : mail_alinti_olustur($kaynak);   // istemciden ALINMAZ

    // Ekler: mevcut (taslak) − silinenler + iletilenler + yüklenenler
    $mevcutEkler = $mevcut !== null ? mail_outbox_ek_satirlari($pdo, (int)$mevcut['id']) : [];
    $silinecek = array_map('intval', array_filter((array)($in['ek_sil'] ?? []), 'is_scalar'));
    $kalanEkler = array_values(array_filter($mevcutEkler, static fn(array $r): bool => !in_array((int)$r['id'], $silinecek, true)));
    $toplam = 0; $adet = count($kalanEkler);
    foreach ($kalanEkler as $r) $toplam += (int)$r['boyut'];

    $iletSecim = [];
    if ($tur === 'forward' && $kaynak !== null) {
        if (array_key_exists('ilet_ekler', $in)) $iletSecim = array_values(array_unique(array_map('strval', array_filter((array)$in['ilet_ekler'], 'is_scalar'))));
        elseif ($v2 && empty($in['ilet_ekler_form']) && $mevcut === null) {
            foreach (mail_yaz_iletilebilir_ekler($kaynak) as $e) if ($e['secili']) $iletSecim[] = $e['part'];
        }
    }
    if ($iletSecim && !$v2) return $hata('Ekleri iletmek için veritabanı güncellemesi gerekir (migrate.php › Mail Webmail kartı).');
    $iletEklenecek = [];
    if ($iletSecim) {
        $liste = [];
        foreach (mail_yaz_iletilebilir_ekler($kaynak) as $e) $liste[$e['part']] = $e;
        $varolan = [];
        foreach ($kalanEkler as $r) if ((int)($r['kaynak_msg_id'] ?? 0) === $msgId) $varolan[(string)$r['kaynak_part']] = true;
        foreach ($iletSecim as $part) {
            if (!isset($liste[$part])) return $hata('İletilecek ek bulunamadı.');
            if (isset($varolan[$part])) continue;
            $e = $liste[$part];
            if ($e['engelli']) return $hata('Bu tür dosya güvenlik nedeniyle iletilemez: ' . mail_yaz_dosya_adi($e['filename']));
            if ($e['size'] > MAIL_YAZ_EK_DOSYA_MAX) return $hata('Ek çok büyük (dosya başına en çok ' . mail_boyut_fmt(MAIL_YAZ_EK_DOSYA_MAX) . '): ' . mail_yaz_dosya_adi($e['filename']));
            $toplam += $e['size']; $adet++;
            $iletEklenecek[] = $e;
        }
    }
    $yuklenecek = [];
    if ($dosyalar && !$v2) return $hata('Dosya eklemek için veritabanı güncellemesi gerekir (migrate.php › Mail Webmail kartı).');
    $finfo = class_exists('finfo') ? new finfo(FILEINFO_MIME_TYPE) : null;
    foreach ($dosyalar as $f) {
        $err = (int)($f['error'] ?? UPLOAD_ERR_OK);
        $ad = mail_yaz_dosya_adi((string)($f['name'] ?? ''));
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) return $hata('Dosya çok büyük: ' . $ad);
        if ($err !== UPLOAD_ERR_OK) return $hata('Dosya yüklenemedi (' . $ad . '). Tekrar deneyin.');
        $tmp = (string)($f['tmp_name'] ?? '');
        if ($tmp === '' || !is_file($tmp) || !(is_uploaded_file($tmp) || !empty($opt['_test_yerel_dosya']))) return $hata('Dosya yüklenemedi (' . $ad . ').');
        if (mail_yaz_engelli_uzanti($ad)) return $hata('Bu tür dosya güvenlik nedeniyle gönderilemez: ' . $ad);
        $boyut = (int)filesize($tmp);   // istemcinin bildirdiği boyuta güvenilmez
        if ($boyut > MAIL_YAZ_EK_DOSYA_MAX) return $hata('Dosya çok büyük (dosya başına en çok ' . mail_boyut_fmt(MAIL_YAZ_EK_DOSYA_MAX) . '): ' . $ad);
        $mime = $finfo ? (string)$finfo->file($tmp) : 'application/octet-stream';   // istemcinin bildirdiği türe güvenilmez
        if (mail_yaz_engelli_mime($mime)) return $hata('Bu dosyanın içeriği çalıştırılabilir program; güvenlik nedeniyle gönderilemez: ' . $ad);
        $toplam += $boyut; $adet++;
        $yuklenecek[] = ['ad' => $ad, 'tmp' => $tmp, 'boyut' => $boyut, 'mime' => mail_giden_mime($mime)];
    }
    if ($adet > MAIL_YAZ_EK_ADET_MAX) return $hata('En çok ' . MAIL_YAZ_EK_ADET_MAX . ' ek eklenebilir.');
    if ($toplam > MAIL_YAZ_EK_TOPLAM_MAX) return $hata('Eklerin toplamı en çok ' . mail_boyut_fmt(MAIL_YAZ_EK_TOPLAM_MAX) . ' olabilir.');
    if ($gonderim && $govde === '' && $alinti === null && $adet === 0) return $hata('İleti boş olamaz.');

    // Thread başlıkları (cevap). İlette In-Reply-To YOK (yeni konuşma).
    $irt = null; $refler = null; $ebeveyn = null; $thread = null; $fwd = null;
    if ($kaynak !== null && $tur !== 'forward') {
        $ebeveyn = $msgId; $thread = $kaynak['thread_id'] !== null ? (int)$kaynak['thread_id'] : null;
        if ($kaynak['message_id'] !== null) {
            $irt = '<' . $kaynak['message_id'] . '>';
            $z = mail_references_zinciri(array_filter(explode(' ', (string)$kaynak['references_hdr'])), (string)$kaynak['message_id']);
            $refler = $z ? implode(' ', $z) : null;
        }
    } elseif ($tur === 'forward') {
        $fwd = $msgId;
    }
    $simdi = date('Y-m-d H:i:s', (int)($opt['simdi'] ?? time()));
    $ilkAdres = $al['to'][0]['email'] ?? ($al['cc'][0]['email'] ?? ($al['bcc'][0]['email'] ?? ''));
    $alan = ['account_id' => $hesapId, 'in_reply_to_msg_id' => $ebeveyn, 'thread_id' => $thread, 'to_addr' => mb_substr($ilkAdres, 0, 255), 'subject' => $konu,
        'body_tr' => $govde, 'body_out' => $govde, 'quote_text' => $alinti, 'quote_original' => $alinti !== null ? 1 : 0, 'target_lang' => null, 'tr_provider' => 'none',
        'hdr_in_reply_to' => $irt, 'hdr_references' => $refler, 'content_hash' => null, 'last_error' => null];
    if ($v2) {
        $j = static fn(array $l): ?string => $l ? json_encode($l, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
        $alan += ['to_addrs' => $j($al['to']), 'cc_addrs' => $j($al['cc']), 'bcc_addrs' => $j($al['bcc']), 'kind' => $tur, 'fwd_msg_id' => $fwd];
    }

    $yeni = false;
    if ($mevcut === null) {
        $kol = array_merge(array_keys($alan), ['idempotency_key', 'status', 'created_by', 'created_at', 'updated_at']);
        $deg = array_merge(array_values($alan), [$idem, 'draft', $uid, $simdi, $simdi]);
        try {
            $pdo->prepare('INSERT INTO mail_outbox (' . implode(', ', $kol) . ') VALUES (' . implode(', ', array_fill(0, count($kol), '?')) . ')')->execute($deg);
        } catch (PDOException $e) {
            // Yarış: aynı form anahtarıyla eşzamanlı ikinci istek UNIQUE'e çarptı → mevcut satır (çift satır / çift gönderim yok).
            $r = mail_yaz_anahtar_satiri($pdo, $idem, $hesapIds);
            if ($r !== null) return ['ok' => $r['status'] === 'sent', 'mesaj' => 'Bu ileti zaten işleme alınmış. Tekrar gönderilmedi.', 'id' => (int)$r['id'], 'durum' => (string)$r['status'], 'mevcut' => true];
            error_log('[mail_yaz] ' . mail_redact($e->getMessage()));
            return $hata('İleti kaydedilemedi.');
        }
        $id = (int)$pdo->lastInsertId(); $yeni = true;
    } else {
        $id = (int)$mevcut['id'];
        if (!mail_outbox_yaz($pdo, $id, $alan, ['status' => 'draft'])) return $hata('Taslak bu arada değiştirildi ya da gönderildi; sayfayı yenileyin (hiçbir şey ezilmedi).', $id);
    }

    // Ek kayıtları (yalnız taslak satıra; gönderim aşağıda bunlarla hash'lenir)
    try {
        if ($v2) {
            foreach ($mevcutEkler as $r) {
                if (!in_array((int)$r['id'], $silinecek, true)) continue;
                $yol = mail_outbox_ek_yolu($r['depo_yolu'] ?? null, $id);
                if ($yol !== null && is_file($yol)) @unlink($yol);
                $pdo->prepare('DELETE FROM mail_outbox_ekler WHERE id = ? AND outbox_id = ?')->execute([(int)$r['id'], $id]);
            }
            $ekle = $pdo->prepare('INSERT INTO mail_outbox_ekler (outbox_id, dosya_adi, mime, boyut, depo_yolu, kaynak_msg_id, kaynak_part, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
            foreach ($iletEklenecek as $e) {
                $ekle->execute([$id, mb_substr(mail_yaz_dosya_adi($e['filename']), 0, 255), mail_giden_mime($e['mime']), $e['size'], null, $msgId, $e['part'], $simdi]);
            }
            if ($yuklenecek) {
                $dz = mail_outbox_ek_kok() . '/' . $id;
                if (!is_dir($dz) && !@mkdir($dz, 0750, true) && !is_dir($dz)) throw new RuntimeException('Ek dizini oluşturulamadı (storage/mail yazılabilir mi?).');
                foreach ($yuklenecek as $f) {
                    $rel = 'outbox/' . $id . '/' . bin2hex(random_bytes(16));
                    $hedef = (string)mail_outbox_ek_yolu($rel, $id);
                    $ok = is_uploaded_file($f['tmp']) ? move_uploaded_file($f['tmp'], $hedef) : (!empty($opt['_test_yerel_dosya']) && copy($f['tmp'], $hedef));
                    if (!$ok) throw new RuntimeException('Dosya saklanamadı.');
                    @chmod($hedef, 0640);
                    $ekle->execute([$id, mb_substr($f['ad'], 0, 255), $f['mime'], $f['boyut'], $rel, null, null, $simdi]);
                }
            }
        }
    } catch (Throwable $e) {
        error_log('[mail_yaz] ek: ' . mail_redact($e->getMessage()));
        return $hata('Ekler kaydedilemedi: ' . mail_redact($e->getMessage()) . ' İleti taslak olarak kaldı.', $id);
    }
    audit_log_event($yeni ? 'mail_compose_create' : 'mail_compose_update', 'mail_outbox', $id, null,
        ['tur' => $tur, 'alici_sayisi' => $toplamAlici, 'ek_sayisi' => $adet, 'karakter' => mb_strlen($govde)]);
    return ['ok' => true, 'mesaj' => 'Taslak kaydedildi.', 'id' => $id, 'durum' => 'draft'];
}

/**
 * DOĞRUDAN GÖNDER: doğrula → kaydet → hash → onay (approved_by = gönderen) → mail_outbox_gonder (SMTP'ye TEK yol).
 * @param array $ctx uid:int, hesapIds:list<int>, sendYetki:bool (can_mail('send'))
 * @param array $in  idem (16-64), tur (new|reply|replyall|forward), msg_id (cevap/ilet kaynağı), account_id, to, cc, bcc
 *                   (metin "a@b, Ad <c@d>" ya da dizi), konu, govde, alinti (bool; cevap/ilette varsayılan açık),
 *                   ilet_ekler (list<parça>; anahtar yoksa ve ilet_ekler_form boşsa iletilebilir eklerin hepsi),
 *                   taslak_id (kayıtlı taslaktan gönderim), ek_sil (list<ek id>)
 * @param array $dosyalar mail_yaz_dosyalar_normalize() çıktısı
 * @param array $opt smtp / imap / ek_istemci (test enjeksiyonu), simdi
 * @return array{ok:bool,mesaj:string,id:int,durum:string,mevcut?:bool}
 */
function mail_yaz_gonder(PDO $pdo, array $ctx, array $in, array $dosyalar = [], array $opt = []): array
{
    $send = (bool)($ctx['sendYetki'] ?? ($ctx['send'] ?? false));
    if (!$send) return ['ok' => false, 'mesaj' => 'Göndermek için mail.send yetkisi gerekir.', 'id' => 0, 'durum' => ''];
    $k = mail_yaz_kaydet_ic($pdo, $ctx, $in, $dosyalar, $opt, true);
    if (!$k['ok'] || !empty($k['mevcut'])) return $k + ['durum' => ''];
    $id = $k['id']; $uid = (int)($ctx['uid'] ?? 0); $hesapIds = array_values(array_map('intval', (array)$ctx['hesapIds']));
    $o = mail_outbox_getir($pdo, $id, $hesapIds, $uid);
    if ($o === null || $o['status'] !== 'draft') return ['ok' => false, 'mesaj' => 'İleti bulunamadı.', 'id' => $id, 'durum' => (string)($o['status'] ?? '')];
    $hash = mail_outbox_satir_hash($pdo, $o, mail_outbox_hesap_kimligi($pdo, (int)$o['account_id']));
    if (!mail_outbox_yaz($pdo, $id, ['content_hash' => $hash, 'status' => 'translated', 'approved_by' => null, 'approved_at' => null, 'last_error' => null], ['status' => 'draft'])) {
        return ['ok' => false, 'mesaj' => 'İleti bu arada değiştirildi; tekrar gönderilmedi.', 'id' => $id, 'durum' => ''];
    }
    $r = mail_outbox_onayla($pdo, $id, $hesapIds, $uid, true, $hash, $opt);
    if (!$r['ok'] && ($r['durum'] ?? '') === 'translated') {
        // Onay VERİLMEDİ (hiç gönderilmedi: ikiz / pasif hesap / içerik değişti): satır taslağa döner → kullanıcı düzenleyip
        // aynı formla yeniden gönderebilir ("Hazır" durumunda sahipsiz satır kalmaz). Koşullu: yalnız bizim hash'imizle.
        mail_outbox_yaz($pdo, $id, ['status' => 'draft', 'content_hash' => null], ['status' => 'translated', 'content_hash' => $hash]);
        $r['durum'] = 'draft';
    }
    return ['ok' => (bool)$r['ok'], 'mesaj' => (string)$r['mesaj'], 'id' => $id, 'durum' => (string)($r['durum'] ?: (mail_outbox_getir($pdo, $id, $hesapIds, $uid)['status'] ?? ''))];
}

/**
 * Yerel taslak kaydet (GÖNDERMEZ). Aynı form anahtarıyla tekrar çağrılırsa aynı taslağı günceller.
 * Taslak sunucunun Taslaklar klasörüne YAZILMAZ (yalnız bu programda; IMAP yazma katmanı ayrı faz).
 * @param array $ctx uid, hesapIds  @param array $in mail_yaz_gonder() ile aynı alanlar
 * @return array{ok:bool,mesaj:string,id:int,durum:string,mevcut?:bool}
 */
function mail_yaz_taslak_kaydet(PDO $pdo, array $ctx, array $in, array $dosyalar = [], array $opt = []): array
{
    return mail_yaz_kaydet_ic($pdo, $ctx, $in, $dosyalar, $opt, false);
}

/**
 * Kayıtlı taslağı düzenlemek için açar (yalnız status='draft'). Dönen yapı mail_yaz_hazirla() ile aynı anahtarları
 * + taslak_id, mevcut_ekler (list<{id,ad,boyut,mime,tur:'yukleme'|'ilet'}>) taşır; idem = taslağın form anahtarı.
 */
function mail_yaz_taslak_ac(PDO $pdo, int $id, array $hesapIds): array
{
    $o = mail_outbox_getir($pdo, $id, $hesapIds);
    if ($o === null || $o['status'] !== 'draft') return ['ok' => false, 'mesaj' => 'Taslak bulunamadı.'];
    $v2 = mail_outbox_v2($pdo);
    $al = mail_outbox_alicilar($o);
    $tur = (string)($o['kind'] ?? '') ?: ((int)($o['in_reply_to_msg_id'] ?? 0) > 0 ? 'reply' : 'new');
    $msg = $tur === 'forward' ? (int)($o['fwd_msg_id'] ?? 0) : (int)($o['in_reply_to_msg_id'] ?? 0);
    $ekler = [];
    foreach (mail_outbox_ek_satirlari($pdo, $id) as $r) {
        $ekler[] = ['id' => (int)$r['id'], 'ad' => (string)$r['dosya_adi'], 'boyut' => (int)$r['boyut'], 'mime' => (string)$r['mime'], 'tur' => (int)($r['kaynak_msg_id'] ?? 0) > 0 ? 'ilet' : 'yukleme'];
    }
    return ['ok' => true, 'mesaj' => '', 'tur' => $tur, 'msg_id' => $msg, 'account_id' => (int)$o['account_id'], 'hesaplar' => mail_yaz_gonderilebilir_hesaplar($pdo, $hesapIds),
        'to' => $al['to'], 'cc' => $al['cc'], 'bcc' => $al['bcc'], 'to_metin' => mail_yaz_adres_metni($al['to']), 'cc_metin' => mail_yaz_adres_metni($al['cc']), 'bcc_metin' => mail_yaz_adres_metni($al['bcc']),
        'konu' => (string)$o['subject'], 'govde' => (string)($o['body_out'] ?? $o['body_tr'] ?? ''), 'alinti' => $o['quote_text'], 'alinti_ekle' => (int)$o['quote_original'] === 1,
        'ilet_ekler' => [], 'v2' => $v2, 'idem' => (string)$o['idempotency_key'], 'uyari' => '', 'taslak_id' => $id, 'mevcut_ekler' => $ekler];
}

/** Taslağı siler (iptal: satır 'cancelled' olarak KALIR — id'ye bağlı audit kopmasın; yüklenen dosyalar silinir). */
function mail_yaz_taslak_sil(PDO $pdo, int $id, array $hesapIds, int $uid): array
{
    $o = mail_outbox_getir($pdo, $id, $hesapIds, $uid);
    if ($o === null || $o['status'] !== 'draft') return ['ok' => false, 'mesaj' => 'Taslak bulunamadı.'];
    $r = mail_outbox_iptal($pdo, $id, $hesapIds, $uid);
    return ['ok' => $r['ok'], 'mesaj' => $r['ok'] ? 'Taslak silindi.' : $r['mesaj']];
}
