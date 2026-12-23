<?php
// =========================================================
// config/siparis_mail.php — Siparişler ← Mail Merkezi: "Sipariş / Lojistik / Ödeme sorgula" (v378; v381: Fiyat düğmesi Sipariş ile birleşti; v490: Ödeme sorgula)
//
// Tek tık = tara + içe aktar (önizleme adımı YOK). Mail Merkezi'nin DB'deki kayıtlarından (cron doldurur) son 15 günün
// aday mailleri seçilir (ayarlı posta kutusu + From TAM adres allowlist), PDF ekleri mail_ek_hazirla() ile o an IMAP'tan
// çekilir ve İKİNCİ YOL AÇILMADAN siparis_dosya_yukle_isle() (siparis_yukle.php ile ORTAK) ile içe aktarılır.
//
// Değişmezler (değiştirmeden önce oku):
//  • ŞEMA YOK: ayar + çalışan tarama + son sonuç hks_kv'de (siparis_mail_ayar / _tarama / _son_<tur>); defter = audit_log
//    'siparis_mail_ek' (module siparis_mail, record_id = mail id). Gerçek adres/hesap repoya GİRMEZ (ayar DB'de).
//  • Buton YALNIZ filtredir (gönderen listesi + beklenen belge türü); kesin tür PDF İÇERİĞİNDEN gelir. Türü uyuşmayan,
//    tanınmayan ya da okunamayan PDF için belge satırı AÇILMAZ; silinmiş belge GERİ GETİRİLMEZ (elle yükleme getirir).
//  • Eşleşme yalnız mail_messages.from_addr TAM adres (alan adı / Reply-To YOK). "X adına Y" için iki adres de listeye girer.
//  • Posta kutusuna YAZMA yok: IMAP'a yalnız mail_ek_hazirla() (EXAMINE + BODY.PEEK) üzerinden gidilir; bu dosyada
//    IMAP istemci metodu çağrılmaz (statik test denetler). \Seen / is_read değişmez.
//  • YENİ gelen-kutusu sorgusu mail_gonderilen_disla_sql() içermeli (siparis_mail_adaylar).
//  • Çıktı basmaz / exit etmez; kullanıcı yetkisi uç dosyada + siparis_mail_yetkisi() ile.
//  • v490 "Ödeme sorgula": OGL ödeme avizosu PDF'i PDF İÇERİĞİNDEN tanınır (doc_type payment_advice) ve belge satırı AÇILMADAN
//    config/siparis_odeme_aviz.php ile ödemeye yazılır (siparis_dosya_yukle_isle / siparis_belgeler YOK). 'odeme' bir MAİL-KATMANI tür
//    kodudur (siparis_mail_belge_tur_kodu), siparis_pdf_tur_kodu()'na girmez. Tür-başı yetki: siparis_mail_tur_yetkisi().
// =========================================================
declare(strict_types=1);

require_once __DIR__ . '/siparis_core.php';
require_once __DIR__ . '/siparis_eslestir.php';
require_once __DIR__ . '/mail_core.php';
require_once __DIR__ . '/mail_mime.php';   // mail_view.php'nin mail_gorunum_charset_duzelt() çağrısı mail_mime_mojibake_duzelt() ister (sayfa render'ında da yüklü olmalı)
require_once __DIR__ . '/mail_view.php';
require_once __DIR__ . '/siparis_odeme_aviz.php';   // v490: avizo → ödeme (mail_ek_hazirla çağırmaz)
require_once __DIR__ . '/siparis_debit.php';          // v492: debit note → hks_kv (ödeme YAZMAZ)
require_once __DIR__ . '/siparis_bildirim.php';        // v529: 🔔 bildirim akışı (tarama bitince yeni gelenler)

const SIPARIS_MAIL_GUN = 90;            // sabit pencere (ekranda yazar; v634: 15 → 90 gün, sahip kararı)
const SIPARIS_MAIL_ADIM_SN = 20;        // tek HTTP adımının süre bütçesi
const SIPARIS_MAIL_ADIM_EK = 6;         // tek adımda en çok ek
const SIPARIS_MAIL_MAX_MAIL = 300;      // aday mail sınırı
const SIPARIS_MAIL_MAX_EK = 100;        // tek taramada indirilecek en çok ek
const SIPARIS_MAIL_KIRA_SN = 120;       // başka kullanıcının taraması en az bu kadar sessizse devralınabilir
const SIPARIS_MAIL_SON_SATIR = 150;     // saklanan sonuç satırı sınırı
const SIPARIS_MAIL_BAYAT_DK = 30;       // posta kutusu senkronu bundan eskiyse uyarı
const SIPARIS_MAIL_GONDEREN_MAX = 25;   // tür başına en çok gönderen adresi (v634: 10 → 25; keşfedilen adresler eklenebilsin)
const SIPARIS_MAIL_KESIF_MAX = 30;      // v634: Ayarlar › Keşfedilen adresler listesinde en çok satır
const SIPARIS_MAIL_KV_AYAR = 'siparis_mail_ayar';
const SIPARIS_MAIL_KV_TARAMA = 'siparis_mail_tarama';   // son sonuç: 'siparis_mail_son_<tur>'
const SIPARIS_MAIL_KV_SON = 'siparis_mail_son_';

// ── TÜRLER + YETKİ ─────────────────────────────────────────────────────

/**
 * @return array<string,array{etiket:string,dugme:string,belgeler:list<string>}> tur → etiketler + bu düğmenin ALDIĞI belge türleri (po|ll|pc|odeme).
 * v381: Fiyat düğmesi kalktı — Price Confirmation Sipariş düğmesiyle (aynı gönderen) alınır.
 * v490: `odeme` bir doc_type DEĞİL, mail-katmanı tür kodudur (siparis_mail_belge_tur_kodu: payment_advice → odeme).
 */
function siparis_mail_turleri(): array
{
    return [
        'siparis'  => ['etiket' => 'Sipariş',  'dugme' => '📥 Sipariş sorgula',  'belgeler' => ['po', 'pc']],
        'lojistik' => ['etiket' => 'Lojistik', 'dugme' => '🚚 Lojistik sorgula', 'belgeler' => ['ll']],
        'odeme'    => ['etiket' => 'Ödeme',    'dugme' => '💶 Ödeme sorgula',    'belgeler' => ['odeme']],
    ];
}

/** Ödeme sorgusu: mail yetkisine EK olarak Cari Döküm (reports.export) + ödeme yazma (admin | hesap.pay). Fail-closed. */
function siparis_mail_odeme_yetkisi(): bool
{
    return function_exists('siparis_cari_yetkili') && function_exists('siparis_odeme_yetkili') && siparis_cari_yetkili() && siparis_odeme_yetkili();
}

/** Tür-başı kapı: bilinen tür + mail yetkisi (+ ödeme için ek yetki). Düğme/son sonuç/yarım tarama/uç hep BUNU kullanır. */
function siparis_mail_tur_yetkisi(string $tur): bool
{
    if (!isset(siparis_mail_turleri()[$tur]) || !siparis_mail_yetkisi()) return false;
    return $tur !== 'odeme' || siparis_mail_odeme_yetkisi();
}

/** Mail katmanı tür kodu: payment_advice → odeme, diğerleri siparis_pdf_tur_kodu() (po|ll|pc|bilinmiyor). */
function siparis_mail_belge_tur_kodu(array $doc): string
{
    return in_array(($doc['doc_type'] ?? ''), ['payment_advice', 'debit_note'], true) ? 'odeme' : siparis_pdf_tur_kodu($doc);   // v492: debit note da Ödeme sorgusunun konusu
}

/** Belge türü koduna (po/ll/pc) karşılık gelen düğmenin türü; yoksa null. */
function siparis_mail_belge_turu(string $belge): ?string
{
    foreach (siparis_mail_turleri() as $t => $m) if (in_array($belge, $m['belgeler'], true)) return $t;
    return null;
}

/** Mailden alma yetkisi: sipariş yazma + Mail Merkezi okuma (yeni yetki YOK, sessiz köprü YOK; fail-closed). */
function siparis_mail_yetkisi(): bool
{
    return function_exists('can_siparis') && function_exists('can_mail') && can_siparis('write') && can_mail('read');
}

/** Ayar düzenleme: sipariş silme (= yönetici düzeyi) + Mail Merkezi yönetimi. */
function siparis_mail_ayar_yetkisi(): bool
{
    return function_exists('can_siparis') && function_exists('can_mail') && can_siparis('delete') && can_mail('admin');
}

// ── hks_kv (şemasız saklama) ───────────────────────────────────────────

/** KV tablo adı — beyan_suggest_kv_table() emsali (HKS_TABLO_ON önekli). */
function siparis_mail_kv_tablo(): string
{
    $on = defined('HKS_TABLO_ON') ? (string)HKS_TABLO_ON : 'hks_';
    if (!preg_match('/^[a-zA-Z0-9_]+$/D', $on)) throw new RuntimeException('Geçersiz KV tablo adı.');
    return $on . 'kv';
}

function siparis_mail_kv_oku(PDO $pdo, string $anahtar): ?array
{
    try {
        $st = $pdo->prepare('SELECT deger FROM `' . siparis_mail_kv_tablo() . '` WHERE anahtar = ?');
        $st->execute([$anahtar]);
        $d = $st->fetchColumn();
        if ($d === false || $d === null) return null;
        $j = json_decode((string)$d, true);
        return is_array($j) ? $j : null;
    } catch (Throwable $e) {
        return null;
    }
}

function siparis_mail_kv_yaz(PDO $pdo, string $anahtar, array $deger): bool
{
    try {
        $pdo->prepare('REPLACE INTO `' . siparis_mail_kv_tablo() . '` (anahtar, deger) VALUES (?, ?)')
            ->execute([$anahtar, siparis_json($deger)]);
        return true;
    } catch (Throwable $e) {
        error_log('[siparis_mail] kv yazılamadı: ' . get_class($e));
        return false;
    }
}

function siparis_mail_kv_sil(PDO $pdo, string $anahtar): void
{
    try {
        $pdo->prepare('DELETE FROM `' . siparis_mail_kv_tablo() . '` WHERE anahtar = ?')->execute([$anahtar]);
    } catch (Throwable $e) {
        error_log('[siparis_mail] kv silinemedi: ' . get_class($e));
    }
}

/** Özellik kurulu mu: sipariş + mail şeması, MAIL_MASTER_KEY, hks_kv tablosu. Kurulu değilse düğmeler HİÇ çizilmez. */
function siparis_mail_hazir(PDO $pdo): bool
{
    try {
        if (!siparis_sema_hazir($pdo) || !mail_sema_hazir($pdo) || !mail_crypto_hazir()) return false;
        $pdo->query('SELECT 1 FROM `' . siparis_mail_kv_tablo() . '` LIMIT 0');
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

// ── AYAR ───────────────────────────────────────────────────────────────

/** Satır/virgül/noktalı virgül/boşlukla ayrılmış metin ya da dizi → ham öğe listesi. */
function siparis_mail_liste_ayir(mixed $girdi): array
{
    if (is_array($girdi)) $parcalar = array_map('strval', $girdi);
    else $parcalar = preg_split('/[\s,;]+/u', (string)$girdi) ?: [];
    return array_values(array_filter(array_map('trim', $parcalar), static fn(string $s): bool => $s !== ''));
}

/** Kayıtlı ayardaki (hks_kv) posta kutusu seçimi — v2'de ekranda gösterilmez ama geri düşüş için SAKLANIR. @return list<int> */
function siparis_mail_kayitli_secim(?array $j): array
{
    $h = [];
    foreach ((array)($j['hesaplar'] ?? []) as $v) if (is_numeric($v) && (int)$v > 0) $h[(int)$v] = true;
    return array_keys($h);
}

/**
 * v696 — v2 şeması kurulduğunda TÜM kutular "Sipariş taramasına aç" işaretsiz başlar (siparis_tara = 0) ve eski seçim okunmazdı →
 * tarama sessizce durdu. Yönetici işareti HİÇ kullanmadıysa (audit'te siparis_tara = 1 izi yok) eski düzen sürer:
 *   OGL / Frugro ayarında kayıtlı seçim; o ayar boşaltılmışsa daha önce eki taranmış kutular (defter: audit 'siparis_mail_ek' / 'frugro_mail_ek').
 * İşaret bir kez kullanıldıktan sonra yalnız işaret geçerlidir (işaretin kaldırılması taramayı kapatır). Audit okunamazsa → [] (fail-closed).
 * @return list<int> aktif hesaplar
 */
function siparis_mail_eski_kutular(PDO $pdo): array
{
    try {
        $st = $pdo->query("SELECT 1 FROM audit_log WHERE module = 'mail_accounts' AND action IN ('mail_account_create', 'mail_account_update')
                           AND (new_values LIKE '%\"siparis_tara\":\"1\"%' OR old_values LIKE '%\"siparis_tara\":\"1\"%') LIMIT 1");
        if ($st->fetchColumn() !== false) return [];
        $ids = [];
        foreach ([[SIPARIS_MAIL_KV_AYAR, 'siparis_mail', 'siparis_mail_ek'], ['frugro_mail_ayar', 'frugro_mail', 'frugro_mail_ek']] as [$anahtar, $modul, $eylem]) {
            $secim = siparis_mail_kayitli_secim(siparis_mail_kv_oku($pdo, $anahtar));
            if (!$secim) {
                $q = $pdo->prepare('SELECT DISTINCT m.account_id FROM audit_log a JOIN mail_messages m ON m.id = a.record_id WHERE a.module = ? AND a.action = ?');
                $q->execute([$modul, $eylem]);
                $secim = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
            }
            foreach ($secim as $i) $ids[$i] = true;
        }
        if (!$ids) return [];
        $aktif = array_map('intval', $pdo->query('SELECT id FROM mail_accounts WHERE is_active = 1 ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
        return array_values(array_filter($aktif, static fn(int $i): bool => isset($ids[$i])));
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * OGL + Frugro + cron taramasının okuyacağı posta kutuları — TEK KAYNAK. v2: işaretli aktif kutular; hiç işaretli yoksa eski seçim
 * (siparis_mail_eski_kutular). v2 öncesi: tüm aktif kutular (ayardaki seçim ayrıca uygulanır).
 * @return list<int>
 */
function siparis_mail_kutu_idleri(PDO $pdo): array
{
    $ids = mail_siparis_hesap_idleri($pdo);
    return $ids || !mail_hesap_v2_mi($pdo) ? $ids : siparis_mail_eski_kutular($pdo);
}

/** v2'de işaretli kutu yok ve eski seçim mi kullanılıyor (ayar ekranları + Mail Hesapları bilgi notu). */
function siparis_mail_eski_secim_mi(PDO $pdo): bool
{
    return mail_hesap_v2_mi($pdo) && !mail_siparis_hesap_idleri($pdo) && siparis_mail_eski_kutular($pdo) !== [];
}

/**
 * @return array{hesaplar:list<int>,gonderen:array<string,list<string>>} okunamayan/bozuk ayar → boş yapı (fail-closed).
 * Mail v2 şeması kuruluysa 'hesaplar' kayıttan OKUNMAZ: yöneticinin "Sipariş taramasına aç" işaretlediği aktif kutular
 * (siparis_mail_kutu_idleri; hiç işaret yoksa eski seçim) OTOMATİK taranır (sahip kararı 2026-12-20). v2 öncesi ayardaki kutu seçimi geçerlidir.
 */
function siparis_mail_ayar_oku(PDO $pdo): array
{
    $isaretli = mail_hesap_v2_mi($pdo) ? siparis_mail_kutu_idleri($pdo) : null;
    $bos = ['hesaplar' => $isaretli ?? [], 'gonderen' => array_fill_keys(array_keys(siparis_mail_turleri()), [])];
    $j = siparis_mail_kv_oku($pdo, SIPARIS_MAIL_KV_AYAR);
    if ($j === null) return $bos;
    $out = ['hesaplar' => $isaretli ?? siparis_mail_kayitli_secim($j), 'gonderen' => $bos['gonderen']];
    foreach (array_keys($out['gonderen']) as $t) {
        $l = [];
        // v381: kaldırılan 'fiyat' listesi (v378-v380) Sipariş listesine katılır — aynı gönderenden gelen PC kaybolmasın
        $kaynak = (array)($j['gonderen'][$t] ?? []);
        if ($t === 'siparis') $kaynak = array_merge($kaynak, (array)($j['gonderen']['fiyat'] ?? []));
        foreach ($kaynak as $a) {
            $a = strtolower(trim((string)$a));
            if ($a !== '' && filter_var($a, FILTER_VALIDATE_EMAIL) !== false) $l[$a] = true;
        }
        $out['gonderen'][$t] = array_slice(array_keys($l), 0, SIPARIS_MAIL_GONDEREN_MAX);
    }
    return $out;
}

/**
 * Ayar ekranı + otomatik tarama için seçilebilir (aktif) posta kutuları.
 * Mail v2 şeması (mail_hesap_v2_mi): YALNIZ siparis_mail_kutu_idleri() ("Sipariş taramasına aç" işaretli aktif hesaplar; hiç işaret yoksa eski seçim).
 * @return list<array{id:int,label:string,email:string}>
 */
function siparis_mail_hesaplar(PDO $pdo): array
{
    try {
        $kutular = siparis_mail_kutu_idleri($pdo);
        $r = array_filter($pdo->query('SELECT id, label, email FROM mail_accounts WHERE is_active = 1 ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
            static fn(array $x): bool => in_array((int)$x['id'], $kutular, true));
    } catch (Throwable $e) {
        return [];
    }
    return array_map(static fn(array $x): array => ['id' => (int)$x['id'], 'label' => (string)$x['label'], 'email' => (string)$x['email']], array_values($r));
}

/**
 * Ayarı doğrular ve yazar. $girdi: ['hesaplar'=>[id…], 'gonderen'=>[tur => metin|dizi]].
 * Gönderen adresleri küçük harfe çevrilir, tekilleştirilir, tür başına ≤ SIPARIS_MAIL_GONDEREN_MAX (25); geçersiz e-posta / olmayan (pasif) hesap REDDEDİLİR.
 * Audit yalnız SAYILARI yazar (adres YAZILMAZ).
 * @return array{ok:bool,hata?:string}
 */
function siparis_mail_ayar_kaydet(PDO $pdo, array $girdi, int $uid): array
{
    if (!siparis_mail_ayar_yetkisi()) return ['ok' => false, 'hata' => 'Mail sorgu ayarlarını değiştirme yetkiniz yok.'];
    $aktif = array_column(siparis_mail_hesaplar($pdo), 'id');
    $hesaplar = [];
    $isaretli = mail_hesap_v2_mi($pdo);   // v2: kutu seçimi YOK — işaretli kutular otomatik (girdideki 'hesaplar' yok sayılır)
    if (!$isaretli) foreach ((array)($girdi['hesaplar'] ?? []) as $v) {
        if (!is_numeric($v) || !in_array((int)$v, $aktif, true)) return ['ok' => false, 'hata' => 'Geçersiz posta kutusu seçimi.'];
        $hesaplar[(int)$v] = true;
    }
    $gonderen = [];
    foreach (siparis_mail_turleri() as $tur => $m) {
        $l = [];
        foreach (siparis_mail_liste_ayir($girdi['gonderen'][$tur] ?? '') as $a) {
            $a = strtolower($a);
            if (filter_var($a, FILTER_VALIDATE_EMAIL) === false || strlen($a) > 255) {
                return ['ok' => false, 'hata' => $m['etiket'] . ' için geçersiz e-posta adresi: ' . siparis_kirp($a, 60)];
            }
            $l[$a] = true;
        }
        if (count($l) > SIPARIS_MAIL_GONDEREN_MAX) return ['ok' => false, 'hata' => $m['etiket'] . ' için en çok ' . SIPARIS_MAIL_GONDEREN_MAX . ' gönderen adresi girilebilir.'];
        $gonderen[$tur] = array_keys($l);
    }
    // v2: ekranda seçim yok → kayıtlı eski seçim KORUNUR (boş yazılırsa siparis_mail_eski_kutular geri düşüşü kaybolurdu)
    $kayitli = $isaretli ? siparis_mail_kayitli_secim(siparis_mail_kv_oku($pdo, SIPARIS_MAIL_KV_AYAR)) : array_keys($hesaplar);
    if (!siparis_mail_kv_yaz($pdo, SIPARIS_MAIL_KV_AYAR, ['hesaplar' => $kayitli, 'gonderen' => $gonderen])) {
        return ['ok' => false, 'hata' => 'Ayar kaydedilemedi (hks_kv tablosu yazılamadı).'];
    }
    siparis_audit('siparis_mail_ayar', null, null, ['hesap_sayisi' => $isaretli ? count($aktif) : count($hesaplar), 'gonderen_sayisi' => array_map('count', $gonderen)], $uid);
    return ['ok' => true];
}

/**
 * v634 — KEŞFEDİLEN ADRESLER: otomatik (göndericiden bağımsız) tarama ya da düğmeyle içe aktarılmış OGL belgesi gelen,
 * ama o türün gönderen listesinde OLMAYAN adresler. Kaynak = defter (audit 'siparis_mail_ek': alindi / zaten / adres_onay)
 * + mail_messages.from_addr. Kendi posta kutularımızın adresleri listelenmez. Yalnız okur; adres audit'e YAZILMAZ.
 * @return list<array{adres:string,turler:array<string,int>,son:string,onay:bool}> en yeni önce, en çok SIPARIS_MAIL_KESIF_MAX
 */
function siparis_mail_kesif(PDO $pdo, ?array $ayar = null, ?int $simdi = null): array
{
    $ayar ??= siparis_mail_ayar_oku($pdo);
    $baslangic = date('Y-m-d H:i:s', ($simdi ?? time()) - SIPARIS_MAIL_GUN * 86400);
    try {
        $st = $pdo->prepare("SELECT a.new_values, m.from_addr, m.received_at FROM audit_log a JOIN mail_messages m ON m.id = a.record_id
                             WHERE a.module = 'siparis_mail' AND a.action = 'siparis_mail_ek' AND m.received_at >= ? ORDER BY a.id DESC LIMIT 5000");
        $st->execute([$baslangic]);
        $satirlar = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }
    $kendi = [];   // kendi posta kutularımız keşif listesine girmez — sipariş taramasına kapalı (v2) hesaplar dahil TÜM aktif hesaplar
    try {
        foreach ($pdo->query('SELECT email FROM mail_accounts WHERE is_active = 1')->fetchAll(PDO::FETCH_COLUMN) as $e) $kendi[strtolower(trim((string)$e))] = true;
    } catch (Throwable $e) { /* tablo yoksa liste boş kalır */ }
    $out = [];
    foreach ($satirlar as $r) {
        $j = json_decode((string)$r['new_values'], true);
        if (!is_array($j) || !in_array((string)($j['sonuc'] ?? ''), ['alindi', 'zaten', 'adres_onay'], true)) continue;
        $tur = siparis_mail_belge_turu((string)($j['tur'] ?? ''));
        $adres = strtolower(trim((string)$r['from_addr']));
        if ($tur === null || $adres === '' || isset($kendi[$adres]) || filter_var($adres, FILTER_VALIDATE_EMAIL) === false) continue;
        if (in_array($adres, $ayar['gonderen'][$tur] ?? [], true)) continue;
        $o = $out[$adres] ?? ['adres' => $adres, 'turler' => [], 'son' => '', 'onay' => false];
        $o['turler'][$tur] = ($o['turler'][$tur] ?? 0) + 1;
        if ((string)$r['received_at'] > $o['son']) $o['son'] = (string)$r['received_at'];
        if (($j['sonuc'] ?? '') === 'adres_onay') $o['onay'] = true;
        $out[$adres] = $o;
    }
    $out = array_values($out);
    usort($out, static fn(array $a, array $b): int => [$b['onay'], $b['son']] <=> [$a['onay'], $a['son']]);
    return array_slice($out, 0, SIPARIS_MAIL_KESIF_MAX);
}

/**
 * v634 — keşfedilen adresi o türün gönderen listesine ekler (tek tık). Yalnız KEŞİF LİSTESİNDE o türle görünen adres eklenebilir
 * (serbest adres girişi ayar formundan). Yazma siparis_mail_ayar_kaydet() üzerinden (yetki + doğrulama + audit yalnız sayılar).
 * @return array{ok:bool,hata?:string}
 */
function siparis_mail_kesif_ekle(PDO $pdo, string $adres, string $tur, int $uid): array
{
    if (!siparis_mail_ayar_yetkisi()) return ['ok' => false, 'hata' => 'Mail sorgu ayarlarını değiştirme yetkiniz yok.'];
    $adres = strtolower(trim($adres));
    if (!array_key_exists($tur, siparis_mail_turleri())) return ['ok' => false, 'hata' => 'Geçersiz belge türü.'];
    $ayar = siparis_mail_ayar_oku($pdo);
    $bulundu = false;
    foreach (siparis_mail_kesif($pdo, $ayar) as $k) if ($k['adres'] === $adres && isset($k['turler'][$tur])) { $bulundu = true; break; }
    if (!$bulundu) return ['ok' => false, 'hata' => 'Bu adres keşfedilen adresler listesinde yok (ya da zaten ekli).'];
    $ayar['gonderen'][$tur][] = $adres;
    return siparis_mail_ayar_kaydet($pdo, $ayar, $uid);
}

function siparis_mail_ayarli_mi(array $ayar, string $tur): bool
{
    return !empty($ayar['hesaplar']) && !empty($ayar['gonderen'][$tur]);
}

// ── ADAY SEÇİMİ + PDF EKLERİ ───────────────────────────────────────────

/**
 * Pencere içindeki aday mailler (Gönderilenler klasörü DIŞLANIR — mail_gonderilen_disla_sql ZORUNLU; v2'de ayrıca
 * mail_siparis_klasor_sql: silinmiş satırlar + Çöp/İstenmeyen/Taslaklar dışlanır, gelen/arşiv/özel klasörler taranır).
 * From TAM adres eşleşmesi (küçük harf); Reply-To / alan adı kullanılmaz.
 * v634: $gonderenler === null → GÖNDERİCİDEN BAĞIMSIZ (otomatik tarama): ek listesinde PDF/iletilmiş mail izi olan tüm mailler.
 * v634: sınır aşılırsa EN YENİLER seçilir (eskiden en eskiler seçiliyordu → 90 günlük pencerede yeni mail hiç sıraya girmezdi);
 *       dönen liste yine eskiden yeniye sıralıdır (işleme sırası değişmedi).
 * @param list<int> $hesapIds @param list<string>|null $gonderenler @return list<array<string,mixed>>
 */
function siparis_mail_adaylar(PDO $pdo, array $hesapIds, ?array $gonderenler, string $baslangic, int $limit): array
{
    $hesapIds = array_values(array_unique(array_map('intval', $hesapIds)));
    if (!$hesapIds) return [];
    $inH = implode(',', array_fill(0, count($hesapIds), '?'));
    $parametre = array_merge($hesapIds, [$baslangic]);
    if ($gonderenler === null) {
        // ucuz ön süzgeç: ek listesinde "pdf" ya da iletilmiş mail (rfc822) geçmeyen mail hiç okunmaz; kesin karar siparis_mail_pdf_ekleri()
        // v638: octet-stream (uzantısız/garip adlı PDF) ve ms-tnef (winmail.dat) de aday; kesin karar siparis_mail_pdf_ekleri() (cron'da yalnız Ödeme göndericisi olanlar indirilir)
        $kosul = " AND (LOWER(attachments_json) LIKE '%pdf%' OR LOWER(attachments_json) LIKE '%rfc822%' OR LOWER(attachments_json) LIKE '%octet%' OR LOWER(attachments_json) LIKE '%tnef%' OR body_truncated = 1)";
    } else {
        $gonderenler = array_values(array_unique(array_map(static fn($a): string => strtolower(trim((string)$a)), $gonderenler)));
        if (!$gonderenler) return [];
        $kosul = ' AND LOWER(from_addr) IN (' . implode(',', array_fill(0, count($gonderenler), '?')) . ')';
        $parametre = array_merge($parametre, $gonderenler);
    }
    $st = $pdo->prepare("SELECT id, account_id, folder, message_id_hash, from_addr, subject, received_at, attachments_json, body_truncated, has_attachments
        FROM mail_messages
        WHERE account_id IN ($inH) AND has_attachments = 1 AND received_at >= ?" . $kosul
        . mail_gonderilen_disla_sql() . mail_siparis_klasor_sql($pdo) . ' ORDER BY received_at DESC, id DESC LIMIT ' . max(1, $limit));
    $st->execute($parametre);
    return array_reverse($st->fetchAll(PDO::FETCH_ASSOC));
}

/**
 * Mailin ek listesinden PDF'leri seçer (SAF; DB/IMAP yok). PDF ⇔ mime application/pdf|x-pdf VEYA ad .pdf ile biter
 * (octet-stream dahil). `inline` bayrağına BAKILMAZ (bazı istemciler PDF'i inline gönderir).
 * 'iletilen' = message/rfc822 parçaları (bu sürümde açılmaz). 'sorun' = 'ek_eksik': PDF/iletilen yok ama mail kesik okunmuş
 * (>10 MB ya da çökme yer tutucusu) — ek listesi eksik olabilir.
 * v638: 'olasi' = PDF OLABİLECEK ekler (mime octet-stream/binary/boş vb. VE adı uzantısız ya da bilinen belge/resim uzantısı DEĞİL; 20 B..SIPARIS_MAX_DOSYA) —
 *       indirilir, ilk 1024 baytta "%PDF-" varsa PDF gibi işlenir, yoksa defter `pdf_degil` (belge satırı AÇILMAZ). Resim/Word/Excel asla PDF sayılmaz.
 *       'tnef' = Outlook winmail.dat (application/ms-tnef) — AÇILMAZ, görünür neden satırı. 'diger' = PDF/olası/tnef/iletilen olmayan, inline resim OLMAYAN ekler (kart satırı için).
 * @return array{ekler:list<array{part:string,filename:string,size:int,mime:string}>,iletilen:list<array{part:string,filename:string}>,olasi:list<array{part:string,filename:string,size:int,mime:string}>,tnef:list<array{part:string,filename:string,size:int,mime:string}>,diger:list<array{part:string,filename:string,size:int,mime:string}>,sorun:?string}
 */
function siparis_mail_pdf_ekleri(array $mail): array
{
    $ekler = []; $iletilen = []; $olasi = []; $tnef = []; $diger = [];
    $octet = ['', 'application/octet-stream', 'binary/octet-stream', 'application/octetstream', 'application/x-octet-stream', 'application/force-download',
              'application/download', 'application/x-download', 'application/unknown', 'application/x-unknown'];
    $bilinenUzanti = '/\.(jpe?g|png|gif|bmp|tiff?|webp|svg|heic|ico|docx?|xlsx?|xlsm|xlsb|pptx?|zip|rar|7z|gz|tar|txt|csv|xml|html?|eml|msg|p7s|p7m|ics|vcf|rtf|odt|ods|json|dat|exe|js)\s*$/i';
    $maxDosya = defined('SIPARIS_MAX_DOSYA') ? (int)SIPARIS_MAX_DOSYA : 15 * 1048576;
    $liste = json_decode((string)($mail['attachments_json'] ?? ''), true);
    foreach (is_array($liste) ? $liste : [] as $e) {
        if (!is_array($e)) continue;
        $part = (string)($e['part'] ?? '');
        if (!preg_match('/^\d+(\.\d+)*$/', $part)) continue;
        $mime = strtolower(trim((string)($e['mime'] ?? '')));
        $ad = (string)($e['filename'] ?? '');
        $boy = (int)($e['size'] ?? 0);
        $kayit = ['part' => $part, 'filename' => $ad, 'size' => $boy, 'mime' => $mime];
        if ($mime === 'message/rfc822') { $iletilen[] = ['part' => $part, 'filename' => $ad]; continue; }
        if (in_array($mime, ['application/pdf', 'application/x-pdf'], true) || preg_match('/\.pdf\s*$/i', $ad)) { $ekler[] = $kayit; continue; }
        if (in_array($mime, ['application/ms-tnef', 'application/vnd.ms-tnef'], true) || preg_match('/^winmail\.dat$/i', trim($ad))) { $tnef[] = $kayit; continue; }
        if (in_array($mime, $octet, true) && !preg_match($bilinenUzanti, $ad) && $boy >= 20 && $boy <= $maxDosya) { $olasi[] = $kayit; continue; }
        if (str_starts_with($mime, 'image/') && (!empty($e['inline']) || !empty($e['cid']))) continue;   // imza/logo görseli: gürültü
        $diger[] = $kayit;
    }
    $sorun = null;
    $yerTutucu = str_starts_with(trim((string)($mail['subject'] ?? '')), '(işlenemedi');
    if (!$ekler && !$iletilen && !$olasi && !$tnef && ((int)($mail['body_truncated'] ?? 0) === 1 || $yerTutucu)) $sorun = 'ek_eksik';
    return ['ekler' => $ekler, 'iletilen' => $iletilen, 'olasi' => $olasi, 'tnef' => $tnef, 'diger' => $diger, 'sorun' => $sorun];
}

/** Kart satırı için kısa ek özeti: "ad (mime); ad2 (mime2)" — en çok 3 ek, 120 karakter. */
function siparis_mail_ek_ozet(array $liste): string
{
    $p = [];
    foreach (array_slice($liste, 0, 3) as $e) {
        $ad = trim((string)($e['filename'] ?? ''));
        $m = trim((string)($e['mime'] ?? ''));
        $p[] = ($ad !== '' ? $ad : '(adsız)') . ($m !== '' ? ' (' . $m . ')' : '');
    }
    if (count($liste) > 3) $p[] = '+' . (count($liste) - 3);
    return siparis_kirp(implode('; ', $p), 120);
}

// ── DEFTER (audit_log 'siparis_mail_ek') ───────────────────────────────

/**
 * Mail başına ek kararları: [mailId][parca] => {sonuc, belge_id, tur, surum, mesaj} (aynı ek için SON kayıt geçerli).
 * @param list<int> $mailIds
 */
function siparis_mail_defter(PDO $pdo, array $mailIds): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $mailIds), static fn(int $i): bool => $i > 0 && $i <= 2147483647)));
    $out = [];
    foreach (array_chunk($ids, 400) as $parca) {
        $in = implode(',', array_fill(0, count($parca), '?'));
        $st = $pdo->prepare("SELECT record_id, new_values FROM audit_log WHERE module = 'siparis_mail' AND action = 'siparis_mail_ek' AND record_id IN ($in) ORDER BY id ASC");
        $st->execute($parca);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $j = json_decode((string)$r['new_values'], true);
            if (!is_array($j) || !isset($j['parca'])) continue;
            $yeni = [
                'sonuc' => (string)($j['sonuc'] ?? ''), 'belge_id' => isset($j['belge_id']) ? (int)$j['belge_id'] : null,
                'tur' => isset($j['tur']) ? (string)$j['tur'] : null, 'surum' => isset($j['surum']) ? (string)$j['surum'] : null,
                'mesaj' => isset($j['mesaj']) ? (string)$j['mesaj'] : null,
                'aviz_surum' => isset($j['aviz_surum']) ? (string)$j['aviz_surum'] : null,
                'odeme_ipucu' => array_key_exists('odeme_ipucu', $j) ? (bool)$j['odeme_ipucu'] : null,   // v642: null = eski kayıt (bilinmiyor)
                'odeme' => is_array($j['odeme'] ?? null) ? $j['odeme'] : null,
            ];
            // v643: içeriği DAHA ÖNCE görülmüş ek (taninmadi/alindi/okunamadi…) sonradan sunucudan silinmişse (Ödeme sorgula yeniden indirirken 404 → ek_yok)
            //       eski karar KORUNUR (yalnız sürüm alanları yenilenir → yeniden indirilmez); aksi halde "tanınmadı" sonucu "ek sunucuda yok" ile ezilip bant yanlış alarm verirdi.
            //       adres_onay korunmaz (ödemeye hiç yazılmadı: dosya gittiyse gerçek eksik, bant uyarmalı). İlk kez 404 alan ek (önceki karar yok) ek_yok kalır.
            $onc = $out[(int)$r['record_id']][(string)$j['parca']] ?? null;
            if ($onc !== null && $yeni['sonuc'] === 'ek_yok' && in_array($onc['sonuc'], ['taninmadi', 'alindi', 'zaten', 'baska_tur', 'okunamadi', 'silinmis', 'pdf_degil', 'gecersiz'], true)) {
                $yeni = ['surum' => $yeni['surum'], 'aviz_surum' => $yeni['aviz_surum']] + $onc;
            }
            $out[(int)$r['record_id']][(string)$j['parca']] = $yeni;
        }
    }
    return $out;
}

/** Kararı deftere yazar (kişisel veri YOK: adres/konu/dosya adı yazılmaz). id > INT sınırı → atlanır (her taramada yeniden indirilir; zararsız). */
function siparis_mail_defter_yaz(int $mailId, string $parca, string $sonuc, int $hesapId, int $uid, array $ek = []): void
{
    if ($mailId <= 0 || $mailId > 2147483647) return;
    audit_log_event('siparis_mail_ek', 'siparis_mail', $mailId, null, [
        'parca' => $parca, 'sonuc' => $sonuc, 'surum' => SIPARIS_PDF_SURUM, 'aviz_surum' => SIPARIS_ODEME_AVIZO_SURUM, 'hesap_id' => $hesapId,
    ] + $ek, $uid);
}

/**
 * Defter kaydı bu düğme için SON karar mı? (değilse ek yeniden indirilir/denenir)
 * alindi/zaten/silinmis/gecersiz/ek_yok → evet · taninmadi → yalnız aynı ayrıştırıcı sürümüyle (Ödeme düğmesi için ayrıca avizo sürümü) ·
 * okunamadi (v490: tanınmış ama doğrulanamayan avizo) → Ödeme dışındaki düğmeler için evet, Ödeme için yalnız aynı avizo sürümüyle ·
 * alindi ama bazı debit sayfaları okunamamış (v635: odeme.sayfa_hata > 0) → Ödeme için yalnız aynı avizo sürümüyle ·
 * baska_tur → yalnız defterdeki tür bu düğmenin ALDIĞI türlerden biri DEĞİLSE (öyleyse bu düğmede alınabilir) · hata/diğer → hayır.
 * adres_onay (v634) → ödeme almayan tarama için evet; ödeme alan tarama için gönderen hâlâ onaysızsa evet, onaylandıysa hayır.
 * @param list<string> $beklenenler
 */
function siparis_mail_defter_son_mu(array $d, array $beklenenler, bool $odemeOnayli = true): bool
{
    $s = (string)($d['sonuc'] ?? '');
    // v634: listede olmayan adresten gelen ödeme belgesi (otomatik tarama) — adres onaylanınca (ya da Ödeme düğmesinde) yeniden denenir
    if ($s === 'adres_onay') return !in_array('odeme', $beklenenler, true) || !$odemeOnayli;
    $odemeDugmesi = in_array('odeme', $beklenenler, true);
    $avizoGuncel = (string)($d['aviz_surum'] ?? '') === SIPARIS_ODEME_AVIZO_SURUM;
    // v635: sayfalarından bazıları okunamadan alınmış debit (alindi + sayfa_hata > 0) ayrıştırıcı düzelince ödeme taramasında bir kez yeniden denenir
    //       (okunmuş belgeler `zaten` olur, kalanlar eklenir; yeni kayıt güncel sürümle yazılır → bir daha denenmez)
    if ($s === 'alindi' && $odemeDugmesi && !$avizoGuncel && (int)($d['odeme']['sayfa_hata'] ?? 0) > 0) return false;
    if (in_array($s, ['alindi', 'zaten', 'silinmis', 'gecersiz', 'ek_yok', 'pdf_degil'], true)) return true;   // v638: pdf_degil = indirilen olası-PDF ekin içeriği PDF değil (kalıcı)
    // Eski `taninmadi` kayıtlarında aviz_surum YOKTUR: avizo olabilir → Ödeme düğmesi bir kez yeniden indirir (Sipariş/Lojistik için kayıt hâlâ son).
    if ($s === 'taninmadi') return (string)($d['surum'] ?? '') === SIPARIS_PDF_SURUM && (!$odemeDugmesi || $avizoGuncel);
    if ($s === 'okunamadi') return !$odemeDugmesi || $avizoGuncel;
    if ($s === 'baska_tur') return isset($d['tur']) && $d['tur'] !== null && !in_array($d['tur'], $beklenenler, true);
    return false;
}

// ── PLAN ───────────────────────────────────────────────────────────────

function siparis_mail_sayac_bos(): array
{
    return ['mail' => 0, 'pdf' => 0, 'alindi' => 0, 'zaten' => 0, 'onceden' => 0, 'atlandi' => 0, 'hata' => 0];
}

/** Sonuç durumunu sayaç anahtarına çevirir. */
function siparis_mail_sayac_anahtari(string $durum): string
{
    return match ($durum) {
        'alindi' => 'alindi', 'zaten' => 'zaten', 'onceden' => 'onceden', 'hata' => 'hata',
        default => 'atlandi',
    };
}

function siparis_mail_satir(array $oge, string $durum, array $ek = []): array
{
    return $ek + [
        'm' => (int)$oge['m'], 'p' => (string)$oge['p'], 'dosya' => (string)($oge['dosya'] ?? ''), 'durum' => $durum, 'tur' => null,
        'belge_id' => null, 'sevkiyatlar' => [], 'catisma' => 0, 'uyari' => 0, 'mesajlar' => [], 'hata' => null, 'kopya' => (int)($oge['kopya'] ?? 1), 'odeme' => null,
        'yeni_adres' => !empty($oge['yeni_adres']),
    ];
}

/**
 * Planı DB'den kurar (IMAP YOK, anında). Dönüş:
 *  oge[]     indirilecek ekler (en çok 100): {m,h,p,dosya,size,alt:[{m,h,p}…],kopya}
 *  satirlar  ön-çözülmüş satırlar (onceden / iletilmis / ek_eksik / cok_buyuk / defterden gelen atlananlar)
 *  sayac, uyarilar
 * @param list<int> $hesapIds ayar ∩ görünür hesaplar (ayar sırası korunur)
 */
function siparis_mail_plan(PDO $pdo, string $tur, array $hesapIds, array $ayar, string $simdi): array
{
    $turler = siparis_mail_turleri();
    $beklenen = $turler[$tur]['belgeler'] ?? [];
    if (!$beklenen) return ['oge' => [], 'satirlar' => [], 'sayac' => siparis_mail_sayac_bos(), 'uyarilar' => []];
    $t = strtotime($simdi);
    $bas = date('Y-m-d 00:00:00', strtotime('-' . SIPARIS_MAIL_GUN . ' days', $t !== false ? $t : time()));
    $satirlar = siparis_mail_adaylar($pdo, $hesapIds, (array)($ayar['gonderen'][$tur] ?? []), $bas, SIPARIS_MAIL_MAX_MAIL);
    $plan = siparis_mail_plan_kur($pdo, $beklenen, $satirlar, $hesapIds, []);
    if (count($satirlar) >= SIPARIS_MAIL_MAX_MAIL) array_unshift($plan['uyarilar'], 'Son ' . SIPARIS_MAIL_GUN . ' günde ' . SIPARIS_MAIL_MAX_MAIL . ' mailden fazlası var; en yeni ' . SIPARIS_MAIL_MAX_MAIL . ' mail tarandı (daha eskiler taranmadı).');
    return $plan;
}

/**
 * Aday maillerden planı kurar (SAF DB; IMAP yok). Düğme taraması (siparis_mail_plan) ve otomatik tarama (siparis_mail_oto_*) ORTAK.
 * $opt: odeme_gonderen (list<string>|null — ödeme belgesine onaylı adresler; null = hepsi onaylı) ·
 *       bilinen (list<string>|null — listelerdeki tüm adresler; verilirse dışındaki göndericinin ekleri `yeni_adres` işaretlenir) ·
 *       max_ek (int; varsayılan SIPARIS_MAIL_MAX_EK) · atla (callable(array $oge): bool — true dönen öğe indirilmez, plana girmez)
 * @param list<string> $beklenen @param list<array<string,mixed>> $satirlar siparis_mail_adaylar çıktısı (eskiden yeniye)
 */
function siparis_mail_plan_kur(PDO $pdo, array $beklenen, array $satirlar, array $hesapIds, array $opt): array
{
    $plan = ['oge' => [], 'satirlar' => [], 'sayac' => siparis_mail_sayac_bos(), 'uyarilar' => []];
    $maxEk = max(1, (int)($opt['max_ek'] ?? SIPARIS_MAIL_MAX_EK));
    $kucuk = static fn($l): ?array => $l === null ? null : array_flip(array_map(static fn($a): string => strtolower(trim((string)$a)), (array)$l));
    $odemeOnay = $kucuk($opt['odeme_gonderen'] ?? null);
    $bilinen = $kucuk($opt['bilinen'] ?? null);
    $atla = isset($opt['atla']) && is_callable($opt['atla']) ? $opt['atla'] : null;

    // Aynı Message-ID birden çok kutuda/klasörde: ilk (ayar sırasındaki) hesap asıl, diğerleri yedek kopya
    $sira = array_flip(array_map('intval', $hesapIds));
    usort($satirlar, static function (array $a, array $b) use ($sira): int {
        return [(string)$a['received_at'], (int)($sira[(int)$a['account_id']] ?? 99), (int)$a['id']] <=> [(string)$b['received_at'], (int)($sira[(int)$b['account_id']] ?? 99), (int)$b['id']];
    });
    $gruplar = [];
    foreach ($satirlar as $s) $gruplar[(string)$s['message_id_hash'] . '|' . (string)($s['message_id_hash'] === '' ? $s['id'] : '')][] = $s;
    $defter = siparis_mail_defter($pdo, array_map(static fn(array $s): int => (int)$s['id'], $satirlar));
    $fazla = 0;

    foreach ($gruplar as $kopyalar) {
        // asıl kopya: hesap sırası önce gelen
        usort($kopyalar, static fn(array $a, array $b): int => ((int)($sira[(int)$a['account_id']] ?? 99) <=> (int)($sira[(int)$b['account_id']] ?? 99)) ?: ((int)$a['id'] <=> (int)$b['id']));
        $asil = $kopyalar[0];
        $gonderen = strtolower(trim((string)($asil['from_addr'] ?? '')));
        $onayli = $odemeOnay === null || isset($odemeOnay[$gonderen]);
        $yeniAdres = $bilinen !== null && !isset($bilinen[$gonderen]);
        $plan['sayac']['mail']++;
        $ekSec = siparis_mail_pdf_ekleri($asil);
        if ($ekSec['sorun'] === 'ek_eksik') {
            $plan['satirlar'][] = siparis_mail_satir(['m' => $asil['id'], 'p' => '', 'dosya' => '(ek listesi eksik)'], 'ek_eksik');
            continue;
        }
        // v638: olası PDF (octet-stream/uzantısız) yalnız onaylı göndericide indirilir (cron'da Ödeme göndericisi; düğme taramasında zaten süzülü gönderen)
        $olasiEk = $onayli ? $ekSec['olasi'] : [];
        $tnefEk = $onayli ? $ekSec['tnef'] : [];
        if (!$ekSec['ekler'] && !$ekSec['iletilen'] && !$olasiEk && !$tnefEk) {
            $plan['pdfsiz'] = ($plan['pdfsiz'] ?? 0) + 1;
            $dg = array_merge($ekSec['diger'], $onayli ? [] : $ekSec['olasi'], $onayli ? [] : $ekSec['tnef']);
            if ($onayli && $dg) $plan['satirlar'][] = siparis_mail_satir(['m' => $asil['id'], 'p' => '', 'dosya' => siparis_mail_ek_ozet($dg), 'kopya' => count($kopyalar)], 'pdfsiz');   // v638: PDF yok ama başka ek var → görünür
            continue;
        }
        foreach ($ekSec['iletilen'] as $il) {
            $plan['satirlar'][] = siparis_mail_satir(['m' => $asil['id'], 'p' => $il['part'], 'dosya' => $il['filename'], 'kopya' => count($kopyalar)], 'iletilmis');
        }
        foreach ($tnefEk as $tn) {   // v638: winmail.dat AÇILMAZ; defter YOK (iletilmis gibi her taramada görünür)
            $plan['satirlar'][] = siparis_mail_satir(['m' => $asil['id'], 'p' => $tn['part'], 'dosya' => siparis_kirp($tn['filename'], 120), 'kopya' => count($kopyalar)], 'tnef');
        }
        foreach (array_merge($ekSec['ekler'], array_map(static fn(array $e): array => $e + ['olasi' => true], $olasiEk)) as $ek) {
            $plan['sayac']['pdf']++;
            $ad = $ek['filename'] !== '' ? $ek['filename'] : ('ek-' . $ek['part'] . '.pdf');
            $oge = ['m' => (int)$asil['id'], 'h' => (int)$asil['account_id'], 'p' => $ek['part'], 'dosya' => siparis_kirp(basename(str_replace('\\', '/', $ad)), 120),
                    'size' => $ek['size'], 'alt' => [], 'kopya' => count($kopyalar), 'odeme_onay' => $onayli, 'yeni_adres' => $yeniAdres, 'olasi' => !empty($ek['olasi'])];
            // yedek kopyalar: aynı parça numarasında PDF taşıyan kopyalar
            foreach (array_slice($kopyalar, 1) as $k) {
                $kk = siparis_mail_pdf_ekleri($k);
                foreach (array_merge($kk['ekler'], $kk['olasi']) as $ke) {
                    if ($ke['part'] === $ek['part']) { $oge['alt'][] = ['m' => (int)$k['id'], 'h' => (int)$k['account_id'], 'p' => $ke['part']]; break; }
                }
            }
            if ($ek['size'] > SIPARIS_MAX_DOSYA) { $plan['satirlar'][] = siparis_mail_satir($oge, 'cok_buyuk'); continue; }
            // defter: grubun herhangi bir kopyasında bu tarama için SON karar varsa indirme YOK
            $karar = null;
            foreach ($kopyalar as $k) {
                $d = $defter[(int)$k['id']][$ek['part']] ?? null;
                if ($d !== null && siparis_mail_defter_son_mu($d, $beklenen, $onayli)) { $karar = $d; break; }
            }
            if ($karar !== null) {
                $durum = in_array($karar['sonuc'], ['alindi', 'zaten'], true) ? 'onceden' : $karar['sonuc'];
                $plan['satirlar'][] = siparis_mail_satir($oge, $durum, ['tur' => $karar['tur'], 'belge_id' => $karar['belge_id'], 'hata' => $karar['mesaj'], 'odeme' => $karar['odeme'] ?? null]);
                continue;
            }
            if ($atla !== null && $atla($oge)) continue;
            $plan['oge'][] = $oge;
        }
    }
    if (count($plan['oge']) > $maxEk) {
        $fazla = count($plan['oge']) - $maxEk;
        $plan['uyarilar'][] = 'İlk ' . $maxEk . ' ek işlendi; kalanlar için düğmeye yeniden basın.';
        $plan['oge'] = array_slice($plan['oge'], 0, $maxEk);
    }
    $plan['kalan'] = $fazla;
    foreach ($plan['satirlar'] as $s) $plan['sayac'][siparis_mail_sayac_anahtari($s['durum'])]++;
    return $plan;
}

// ── TEK EKİN İŞLENİŞİ ──────────────────────────────────────────────────

/** Ek adı .pdf ile bitmiyorsa ekler (siparis_dosya_dogrula uzantıyı DOSYA ADINDAN okur; adsız parçalara 'ek-N' verilir). */
function siparis_mail_pdf_adi(string $ad): string
{
    $ad = trim(basename(str_replace('\\', '/', $ad)));
    if ($ad === '') $ad = 'ek';
    return preg_match('/\.pdf$/i', $ad) ? $ad : ($ad . '.pdf');
}

/**
 * Tek eki işler (sıra SABİT): boyut → mail_ek_hazirla (+yedek kopya) → geçici dosya → doğrulama → sha (silinmiş/var) →
 * ayrıştır + tür kapısı → ortak yükleme fonksiyonu → defter.
 * @param array $oge {m,h,p,dosya,alt[],kopya,size} @param list<int> $hesapIds görünür hesaplar
 * @param array $opt istemci: callable (mail_ek_hazirla test kancası)
 * @return array satır (siparis_mail_satir biçimi)
 */
function siparis_mail_ek_isle(PDO $pdo, array $oge, array $beklenen, int $uid, string $depo, array $hesapIds, array $opt = []): array
{
    $m = (int)$oge['m']; $h = (int)($oge['h'] ?? 0); $p = (string)$oge['p'];
    if ((int)($oge['size'] ?? 0) > SIPARIS_MAX_DOSYA) return siparis_mail_satir($oge, 'cok_buyuk');   // IMAP'a hiç gidilmez

    // 2) IMAP'tan tek parça (asıl kopya, olmazsa yedek kopyalar)
    $hazirOpt = isset($opt['istemci']) ? ['istemci' => $opt['istemci']] : [];
    $denemeler = array_merge([['m' => $m, 'h' => $h, 'p' => $p]], (array)($oge['alt'] ?? []));
    $r = ['ok' => false, 'kod' => 404, 'mesaj' => 'Ek bulunamadı.'];
    foreach ($denemeler as $d) {
        $r = mail_ek_hazirla($pdo, (int)$d['m'], (string)$d['p'], $hesapIds, $hazirOpt);
        if ($r['ok']) { $m = (int)$d['m']; $h = (int)$d['h']; break; }
        if (($r['kod'] ?? 0) === 413) break;
    }
    if (!$r['ok']) {
        if (($r['kod'] ?? 0) === 413) return siparis_mail_satir($oge, 'cok_buyuk');
        // 404 (ek sunucuda yok/silinmiş) KALICIDIR: deftere yazılır, her sorguda IMAP'a yeniden gidilmez. 409 (yeniden tarama sürüyor),
        // 502/503 (bağlantı/kimlik) geçicidir: defter YOK, sonraki sorguda yeniden denenir.
        if ((int)($r['kod'] ?? 0) === 404) {
            $satir = siparis_mail_satir($oge, 'ek_yok', ['hata' => (string)$r['mesaj']]);
            siparis_mail_defter_yaz($m, $p, 'ek_yok', $h, $uid, ['mesaj' => siparis_kirp((string)$r['mesaj'], 120)]);
            return $satir;
        }
        return siparis_mail_satir($oge, 'hata', ['hata' => (string)$r['mesaj']]);   // defter YOK: sonraki sorguda yeniden denenir
    }

    $ad = siparis_mail_pdf_adi((string)($r['ad'] ?? ''));
    $olasiDegil = !empty($oge['olasi']) && !str_contains(substr((string)$r['veri'], 0, 1024), '%PDF-');   // v638: olası-PDF (octet-stream) gerçekten PDF mi
    $tmp = (string)tempnam(sys_get_temp_dir(), 'sipm');
    try {
        if ($tmp === '' || file_put_contents($tmp, (string)$r['veri']) === false) return siparis_mail_satir($oge, 'hata', ['hata' => 'Geçici dosya yazılamadı.']);
        unset($r['veri']);
        $dosya = ['name' => $ad, 'type' => 'application/pdf', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => (int)filesize($tmp)];
        $kaydet = static function (string $sonuc, array $ek = [], array $defterEk = []) use ($oge, $m, $p, $h, $uid, $ad): array {
            $satir = siparis_mail_satir($oge, $sonuc, ['dosya' => siparis_kirp($ad, 120)] + $ek);
            siparis_mail_defter_yaz($m, $p, $sonuc, $h, $uid, $defterEk + ['belge_id' => $satir['belge_id'], 'tur' => $satir['tur']]);
            return $satir;
        };

        if ($olasiDegil) return $kaydet('pdf_degil', ['hata' => 'Ek PDF değil (içerik %PDF- ile başlamıyor) — alınmadı.'], ['mesaj' => 'PDF değil']);
        // 3) geçerli PDF mi (boyut, uzantı, finfo, %PDF-)
        $dg = siparis_dosya_dogrula($dosya);
        if (!$dg['ok']) return $kaydet('gecersiz', ['hata' => (string)($dg['hata'] ?? 'Geçerli bir PDF değil.')], ['mesaj' => siparis_kirp((string)($dg['hata'] ?? ''), 120)]);

        // 3b) v490 ÖDEME: avizo/debit siparis_belgeler'e HİÇ girmez (belge satırı / sha sorgusu / siparis_dosya_yukle_isle YOK)
        //     Ödeme düğmesi (yalnız 'odeme' bekler) burada karar verir; v634 otomatik tarama (hepsini bekler) içerik ödeme çıkarsa buraya döner.
        $sha = (string)hash_file('sha256', $tmp);
        $odemeIsle = static function (array $doc) use ($pdo, $oge, $m, $h, $p, $uid, $ad, $sha, $kaydet, $tmp): array {
            if (array_key_exists('odeme_onay', $oge) && !$oge['odeme_onay']) {
                // v634: listede olmayan adresten ödeme/kesinti belgesi ÖDEMEYE YAZILMAZ; adres onaylanınca bir sonraki taramada yeniden denenir
                return $kaydet('adres_onay', ['tur' => 'odeme', 'hata' => 'Gönderen adres ödeme listesinde değil — Sipariş ayarlarından onaylayın.'], ['sha256' => $sha, 'mesaj' => 'adres onay bekliyor']);
            }
            $x = ($doc['doc_type'] ?? '') === 'debit_note'
                ? siparis_debit_isle_dosyali($pdo, $doc, ['m' => $m, 'h' => $h, 'p' => $p], $uid, $tmp, $ad)   // v492: debit note → hks_kv (ödeme yazılmaz); v638: kaynak PDF de saklanır
                : siparis_odeme_aviz_isle($pdo, $doc, ['m' => $m, 'h' => $h, 'p' => $p], $uid);
            $ek = ['tur' => 'odeme', 'odeme' => $x['odeme'], 'hata' => $x['sonuc'] === 'okunamadi' ? $x['mesaj'] : null];
            if ($x['sonuc'] === 'hata') return siparis_mail_satir($oge, 'hata', ['dosya' => siparis_kirp($ad, 120), 'hata' => $x['mesaj']] + $ek);   // defter YOK → sonraki sorguda yeniden denenir
            return $kaydet($x['sonuc'], $ek, ['sha256' => $sha, 'mesaj' => siparis_kirp($x['mesaj'], 120), 'odeme' => $x['odeme']]);
        };
        // v635: ödeme bekleniyorsa içerik, sha kaydından (4) ÖNCE okunur — aynı baytlar siparis_belgeler'de olabilir (ör. avizo önce elle
        //       yüklenip "Tanınmayan" kaldı ya da o satır silindi); sha kısa devresi avizoyu `zaten`/`silinmis` diye yutuyordu.
        $doc = null;
        if (in_array('odeme', $beklenen, true)) {
            $override = $GLOBALS['_siparis_parse_override'] ?? null;     // YALNIZ TEST KANCASI
            $doc = is_callable($override) ? (array)$override($tmp) : siparis_pdf_isle($tmp);
            if (($doc['doc_type'] ?? '') === 'error') return $kaydet('gecersiz', ['hata' => 'PDF okunamadı (bozuk, şifreli ya da desteklenmeyen biçim).'], ['sha256' => $sha, 'mesaj' => 'PDF okunamadı']);
            $t = siparis_mail_belge_tur_kodu($doc);
            if ($t === 'odeme') return $odemeIsle($doc);
            if ($beklenen === ['odeme']) {
                if ($t === 'bilinmiyor') return $kaydet('taninmadi', ['tur' => null], ['sha256' => $sha, 'odeme_ipucu' => !empty($doc['odeme_ipucu'])]);   // v642: ipucu yalnız uyarı bandı içindir
                return $kaydet('baska_tur', ['tur' => $t], ['sha256' => $sha]);
            }
        }

        // 4) aynı içerik zaten var mı
        $o = $pdo->prepare('SELECT id, deleted_at FROM siparis_belgeler WHERE sha256 = ?');
        $o->execute([$sha]);
        $var = $o->fetch(PDO::FETCH_ASSOC);
        if ($var && $var['deleted_at'] !== null) return $kaydet('silinmis', ['belge_id' => (int)$var['id']], ['sha256' => $sha]);

        // 5) yeni içerik: tür kapısı (belge satırı AÇILMADAN)
        if (!$var) {
            $override = $GLOBALS['_siparis_parse_override'] ?? null;     // YALNIZ TEST KANCASI (siparis_belge_isle ile aynı)
            $doc = $doc ?? (is_callable($override) ? (array)$override($tmp) : siparis_pdf_isle($tmp));   // v635: ödeme yolunda zaten okunduysa yeniden okunmaz
            if (($doc['doc_type'] ?? '') === 'error') {
                return $kaydet('gecersiz', ['hata' => 'PDF okunamadı (bozuk, şifreli ya da desteklenmeyen biçim).'], ['sha256' => $sha, 'mesaj' => 'PDF okunamadı']);
            }
            $t = siparis_mail_belge_tur_kodu($doc);   // v490: avizo burada `odeme` çıkar → Sipariş/Lojistik taramasında baska_tur (belge satırı açılmaz)
            if ($t === 'bilinmiyor') return $kaydet('taninmadi', ['tur' => null], ['sha256' => $sha, 'odeme_ipucu' => !empty($doc['odeme_ipucu'])]);   // v642: ipucu yalnız uyarı bandı içindir
            if (!in_array($t, $beklenen, true)) return $kaydet('baska_tur', ['tur' => $t], ['sha256' => $sha]);
        }

        // 6) ORTAK yazma yolu (siparis_yukle.php ile aynı fonksiyon)
        $x = siparis_dosya_yukle_isle($pdo, $dosya, $uid, $depo, null, 'copy', [
            'kaynak' => 'mail', 'islem' => 'mail', 'silineni_geri_getir' => false,
            'audit_ek' => ['mail_id' => $m, 'hesap_id' => $h, 'parca' => $p],
        ]);
        $ortak = ['tur' => $x['tur'], 'belge_id' => $x['belge_id'], 'sevkiyatlar' => $x['sevkiyatlar'], 'catisma' => $x['catisma'], 'uyari' => $x['uyari'],
                  'mesajlar' => array_slice($x['mesajlar'], 0, 3)];
        return match ($x['durum']) {
            'islendi' => $kaydet('alindi', $ortak, ['sha256' => $sha]),
            'zaten' => $kaydet('zaten', $ortak, ['sha256' => $sha]),
            'silinmis' => $kaydet('silinmis', $ortak, ['sha256' => $sha]),
            default => siparis_mail_satir($oge, 'hata', ['dosya' => siparis_kirp($ad, 120), 'hata' => (string)($x['hata'] ?? 'Belge işlenemedi.')] + $ortak),
        };
    } catch (Throwable $e) {
        error_log('[siparis_mail] ek işlenemedi: ' . get_class($e) . ': ' . mail_redact($e->getMessage()));
        return siparis_mail_satir($oge, 'hata', ['hata' => 'Ek işlenemedi. Teknik ayrıntılar sunucu günlüğüne kaydedildi.']);
    } finally {
        if ($tmp !== '') @unlink($tmp);
    }
}

// ── TARAMA (parçalı yürütme) ───────────────────────────────────────────

/** @return array{ok:false,http:int,kod:string,mesaj:string} */
function siparis_mail_hata(int $http, string $kod, string $mesaj): array
{
    return ['ok' => false, 'http' => $http, 'kod' => $kod, 'mesaj' => $mesaj];
}

/** Tarama gövdesini 'siparis_mail' dosya kilidi içinde çalıştırır (aynı anda tek tarama adımı). Kilit alınamazsa 409. */
function siparis_mail_kilitli(callable $fn): array
{
    try {
        $fh = mail_kilit_al('siparis_mail');
    } catch (MailKilitHatasi $e) {
        return siparis_mail_hata(503, 'kilit', 'Kilit dosyası açılamadı (storage/mail yazılabilir mi?).');
    }
    if ($fh === null) return siparis_mail_hata(409, 'mesgul', 'Başka bir mail sorgusu şu an çalışıyor. Birkaç saniye sonra yeniden deneyin.');
    try {
        return $fn();
    } finally {
        mail_kilit_birak($fh);
    }
}

function siparis_mail_kullanici_adi(PDO $pdo, int $uid): string
{
    try {
        $st = $pdo->prepare('SELECT display_name, username FROM users WHERE id = ?');
        $st->execute([$uid]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if ($r) return trim((string)($r['display_name'] ?? '')) !== '' ? (string)$r['display_name'] : (string)($r['username'] ?? ('#' . $uid));
    } catch (Throwable $e) {}
    return '#' . $uid;
}

/**
 * Sipariş taramasının okuyabileceği hesaplar — taramayı KİMİN başlattığından bağımsız (sistem taraması; sipariş kullanıcısının
 * Mail Merkezi izni GEREKMEZ): siparis_mail_kutu_idleri() (v2: aktif + "Sipariş taramasına aç", hiç işaret yoksa eski seçim; öncesi: tüm aktifler).
 * @return list<int>
 */
function siparis_mail_tarama_kapsami(PDO $pdo, int $uid): array
{
    return siparis_mail_kutu_idleri($pdo);
}

function siparis_mail_tarama_hesaplari(PDO $pdo, array $ayar, int $uid): array
{
    $gorunur = siparis_mail_tarama_kapsami($pdo, $uid);
    return array_values(array_filter(array_map('intval', (array)$ayar['hesaplar']), static fn(int $i): bool => in_array($i, $gorunur, true)));
}

/** Kullanıcıya gösterilecek "hesap taranamıyor" metinleri. @return array{hic:string,eksik:string,dustu:string} */
function siparis_mail_kapsam_metinleri(PDO $pdo): array
{
    if (mail_hesap_v2_mi($pdo)) return [
        'hic'   => 'Sipariş taramasına açık posta kutusu yok (yönetici Mail Hesapları\'nda "Sipariş taramasına aç" kutusunu işaretlemeli).',
        'eksik' => ' posta kutusu sipariş taramasına kapalı ya da pasif — taranmadı.',
        'dustu' => 'Posta kutusu artık sipariş taramasına açık değil.',
    ];
    return ['hic' => 'Ayarlı posta kutularından hiçbiri aktif değil.', 'eksik' => ' posta kutusu pasif — taranmadı.', 'dustu' => 'Posta kutusu artık aktif değil.'];
}

/** Son senkron bayatlığı uyarısı (cron durduysa DB bayattır). @return list<string> */
function siparis_mail_bayatlik_uyarilari(PDO $pdo, array $hesapIds, int $simdiTs): array
{
    $d = mail_senkron_durumlari($pdo, $hesapIds);
    $enEski = null; $hic = false;
    foreach ($hesapIds as $id) {
        $ok = $d[$id]['last_ok_at'] ?? null;
        $t = $ok ? strtotime((string)$ok) : false;
        if ($t === false) { $hic = true; continue; }
        if ($enEski === null || $t < $enEski) $enEski = $t;
    }
    if ($hic) return ['Posta kutusu henüz hiç senkronlanmamış görünüyor — yeni mailler henüz gelmemiş olabilir.'];
    if ($enEski !== null && $simdiTs - $enEski > SIPARIS_MAIL_BAYAT_DK * 60) {
        return ['Posta kutusu en son ' . max(1, intdiv($simdiTs - $enEski, 60)) . ' dk önce senkronlandı — yeni mailler henüz gelmemiş olabilir.'];
    }
    return [];
}

function siparis_mail_yanit(array $k, bool $bitti): array
{
    return ['ok' => true, 'http' => 200, 'tarama_id' => (string)$k['id'], 'tur' => (string)$k['tur'], 'i' => (int)$k['i'], 'toplam' => count($k['oge']),
            'sayac' => $k['sayac'], 'uyarilar' => $k['uyarilar'], 'bitti' => $bitti];
}

/** Son sonuç kaydını yazar, çalışan tarama kaydını siler, audit atar. */
function siparis_mail_bitir(PDO $pdo, array $k, string $durum, int $simdiTs): array
{
    $satirlar = $k['satirlar'];
    $gizli = 0;
    if (count($satirlar) > SIPARIS_MAIL_SON_SATIR) {   // önce "daha önce alınmış" satırları budanır
        $onemli = array_values(array_filter($satirlar, static fn(array $s): bool => $s['durum'] !== 'onceden'));
        $onceden = array_values(array_filter($satirlar, static fn(array $s): bool => $s['durum'] === 'onceden'));
        $kes = array_slice(array_merge($onemli, $onceden), 0, SIPARIS_MAIL_SON_SATIR);
        $gizli = count($satirlar) - count($kes);
        $satirlar = $kes;
    }
    $uyarilar = $k['uyarilar'];
    if ($gizli > 0) $uyarilar[] = $gizli . ' satır gösterilmiyor (en çok ' . SIPARIS_MAIL_SON_SATIR . ' satır saklanır).';
    if ($durum === 'yarim') $uyarilar[] = 'Sorgu tamamlanmadan bırakıldı; kalan ekler için düğmeye yeniden basın.';
    if ($durum === 'vazgecildi') $uyarilar[] = 'Sorgu yarıda bırakıldı; kalan ekler için düğmeye yeniden basın.';
    $son = ['tarama_id' => $k['id'], 'uid' => (int)$k['uid'], 'depo' => $k['depo'], 'tur' => $k['tur'], 'basla' => (int)$k['basla'], 'bitis' => $simdiTs,
            'durum' => $durum, 'sayac' => $k['sayac'], 'pdfsiz' => (int)($k['pdfsiz'] ?? 0), 'uyarilar' => $uyarilar, 'satirlar' => $satirlar, 'i' => (int)$k['i'], 'toplam' => count($k['oge'])];
    siparis_mail_kv_yaz($pdo, SIPARIS_MAIL_KV_SON . $k['tur'], $son);
    siparis_mail_kv_sil($pdo, SIPARIS_MAIL_KV_TARAMA);
    // v529: yeni gelenler 🔔 akışına (budanmamış TÜM satırlardan; kilit altında). Hata taramayı bozmaz.
    siparis_bildirim_ekle($pdo, siparis_bildirim_ogeleri((string)$k['tur'], (array)$k['satirlar']), (string)$k['depo'], $simdiTs);
    siparis_audit('siparis_mail_tara', null, null, ['tur' => $k['tur'], 'gun' => SIPARIS_MAIL_GUN, 'hesap_sayisi' => count((array)$k['hesaplar']), 'sayac' => $k['sayac'],
        'sure_sn' => max(0, $simdiTs - (int)$k['basla']), 'durum' => $durum], (int)$k['uid']);
    return $son;
}

/**
 * Taramayı başlatır: kapı (ayar/hesap) → kilit → kira → DB'den plan (IMAP yok). Plan boşsa anında biter.
 * @param array $opt simdi ('Y-m-d H:i:s')
 * @return array {ok,http?,kod?,mesaj?} | {ok:true,tarama_id,tur,i,toplam,sayac,uyarilar,bitti,son?}
 */
function siparis_mail_baslat(PDO $pdo, string $tur, int $uid, string $depo, array $opt = []): array
{
    if (!isset(siparis_mail_turleri()[$tur])) return siparis_mail_hata(400, 'tur', 'Geçersiz sorgu türü.');
    $etiket = siparis_mail_turleri()[$tur]['etiket'];
    if ($tur === 'odeme' && !siparis_mail_odeme_yetkisi()) return siparis_mail_hata(403, 'yetki', 'Ödeme sorgusu için ödeme yazma (hesap.pay / yönetici) ve Cari Döküm (reports.export) yetkisi gerekir.');
    $ayar = siparis_mail_ayar_oku($pdo);
    if (!$ayar['hesaplar'] && !empty($ayar['gonderen'][$tur]) && mail_hesap_v2_mi($pdo)) return siparis_mail_hata(400, 'hesap', siparis_mail_kapsam_metinleri($pdo)['hic']);   // v2: işaretli kutu yok
    if (!siparis_mail_ayarli_mi($ayar, $tur)) return siparis_mail_hata(400, 'ayarsiz', $etiket . ' sorgusu için gönderen adresi ya da posta kutusu ayarlanmadı.');
    $hesapIds = siparis_mail_tarama_hesaplari($pdo, $ayar, $uid);
    $kapsamMetin = siparis_mail_kapsam_metinleri($pdo);
    if (!$hesapIds) return siparis_mail_hata(400, 'hesap', $kapsamMetin['hic']);
    if ($tur === 'odeme' && !siparis_odeme_hazir($pdo)) return siparis_mail_hata(409, 'kurulmadi', 'Ödeme tablosu kurulmadı (migrate.php › Sipariş ödemeleri).');
    $simdi = (string)($opt['simdi'] ?? date('Y-m-d H:i:s'));
    $ts = strtotime($simdi) ?: time();

    return siparis_mail_kilitli(function () use ($pdo, $tur, $uid, $depo, $ayar, $hesapIds, $simdi, $ts, $etiket, $kapsamMetin): array {
        $eski = siparis_mail_kv_oku($pdo, SIPARIS_MAIL_KV_TARAMA);
        if ($eski !== null) {
            $yas = $ts - (int)($eski['guncel'] ?? 0);
            if ((int)$eski['uid'] !== $uid && $yas < SIPARIS_MAIL_KIRA_SN) {
                return siparis_mail_hata(409, 'mesgul', 'Başka bir mail sorgusu şu an çalışıyor (' . siparis_mail_kullanici_adi($pdo, (int)$eski['uid']) . ', ' . max(0, $yas) . ' sn önce). Bitince yeniden deneyin.');
            }
            siparis_mail_bitir($pdo, $eski, 'yarim', $ts);   // yarım kalan eski tarama sonuç olarak saklanır
        }
        $plan = siparis_mail_plan($pdo, $tur, $hesapIds, $ayar, $simdi);
        $uyarilar = $plan['uyarilar'];
        $atanmamis = count(array_diff(array_map('intval', $ayar['hesaplar']), $hesapIds));
        if ($atanmamis > 0) array_unshift($uyarilar, 'Ayarlı ' . $atanmamis . $kapsamMetin['eksik']);
        foreach (siparis_mail_bayatlik_uyarilari($pdo, $hesapIds, $ts) as $u) array_unshift($uyarilar, $u);
        $k = ['id' => bin2hex(random_bytes(8)), 'tur' => $tur, 'uid' => $uid, 'depo' => $depo, 'hesaplar' => $hesapIds, 'basla' => $ts, 'guncel' => $ts, 'i' => 0,
              'oge' => $plan['oge'], 'satirlar' => $plan['satirlar'], 'sayac' => $plan['sayac'], 'uyarilar' => $uyarilar, 'pdfsiz' => (int)($plan['pdfsiz'] ?? 0)];
        if (!$k['oge']) {
            $son = siparis_mail_bitir($pdo, $k, 'bitti', $ts);
            return siparis_mail_yanit($k, true) + ['son' => $son];
        }
        if (!siparis_mail_kv_yaz($pdo, SIPARIS_MAIL_KV_TARAMA, $k)) return siparis_mail_hata(500, 'kv', 'Tarama durumu kaydedilemedi (hks_kv).');
        return siparis_mail_yanit($k, false);
    });
}

/**
 * Bir adım ilerletir (≤ SIPARIS_MAIL_ADIM_SN sn / ≤ SIPARIS_MAIL_ADIM_EK ek). Her adımda görünür hesaplar yeniden hesaplanır.
 * @param array $opt istemci (mail_ek_hazirla kancası), saat (callable(): float), simdi (string)
 */
function siparis_mail_adim(PDO $pdo, string $taramaId, int $uid, string $depo, array $opt = []): array
{
    return siparis_mail_kilitli(function () use ($pdo, $taramaId, $uid, $depo, $opt): array {
        $k = siparis_mail_kv_oku($pdo, SIPARIS_MAIL_KV_TARAMA);
        if ($k === null || (string)$k['id'] !== $taramaId || (int)$k['uid'] !== $uid) {
            return siparis_mail_hata(409, 'sona_erdi', 'Bu sorgu başka bir kullanıcıya ait ya da sona ermiş.');
        }
        if (($k['tur'] ?? '') === 'odeme' && !siparis_mail_odeme_yetkisi()) return siparis_mail_hata(403, 'yetki', 'Ödeme sorgusu için yetkiniz kalmadı.');   // yetki sürerken düşse de ödeme yazılamaz
        if ((string)$k['depo'] !== $depo) return siparis_mail_hata(409, 'depo', 'Aktif depo değişti — sorguyu yeniden başlatın.');
        $saat = isset($opt['saat']) && is_callable($opt['saat']) ? $opt['saat'] : static fn(): float => microtime(true);
        $t0 = (float)$saat();
        $simdi = isset($opt['simdi']) ? (strtotime((string)$opt['simdi']) ?: time()) : time();
        $gorunur = siparis_mail_tarama_kapsami($pdo, $uid);   // kullanıcıdan bağımsız (siparis_mail_kutu_idleri)
        $hesapIds = array_values(array_filter(array_map('intval', (array)$k['hesaplar']), static fn(int $i): bool => in_array($i, $gorunur, true)));
        $dustuMetin = siparis_mail_kapsam_metinleri($pdo)['dustu'];
        $beklenen = siparis_mail_turleri()[$k['tur']]['belgeler'];
        $bu = 0;
        while ($k['i'] < count($k['oge'])) {
            if ($bu > 0 && ($bu >= SIPARIS_MAIL_ADIM_EK || (float)$saat() - $t0 >= SIPARIS_MAIL_ADIM_SN)) break;
            $oge = $k['oge'][$k['i']];
            $satir = $hesapIds
                ? siparis_mail_ek_isle($pdo, $oge, $beklenen, $uid, $depo, $hesapIds, $opt)
                : siparis_mail_satir($oge, 'hata', ['hata' => $dustuMetin]);
            $k['satirlar'][] = $satir;
            $k['sayac'][siparis_mail_sayac_anahtari($satir['durum'])]++;
            $k['i']++; $bu++;
        }
        $k['guncel'] = $simdi;
        if ($k['i'] >= count($k['oge'])) {
            $son = siparis_mail_bitir($pdo, $k, 'bitti', $simdi);
            return siparis_mail_yanit($k, true) + ['son' => $son];
        }
        if (!siparis_mail_kv_yaz($pdo, SIPARIS_MAIL_KV_TARAMA, $k)) return siparis_mail_hata(500, 'kv', 'Tarama durumu kaydedilemedi (hks_kv).');
        return siparis_mail_yanit($k, false);
    });
}

/** Taramayı bırakır: o ana kadarki sonuç saklanır. */
function siparis_mail_vazgec(PDO $pdo, string $taramaId, int $uid): array
{
    return siparis_mail_kilitli(function () use ($pdo, $taramaId, $uid): array {
        $k = siparis_mail_kv_oku($pdo, SIPARIS_MAIL_KV_TARAMA);
        if ($k === null || (string)$k['id'] !== $taramaId || (int)$k['uid'] !== $uid) {
            return siparis_mail_hata(409, 'sona_erdi', 'Bu sorgu başka bir kullanıcıya ait ya da sona ermiş.');
        }
        if (($k['tur'] ?? '') === 'odeme' && !siparis_mail_odeme_yetkisi()) return siparis_mail_hata(403, 'yetki', 'Ödeme sorgusu için yetkiniz kalmadı.');
        $son = siparis_mail_bitir($pdo, $k, 'vazgecildi', time());
        return siparis_mail_yanit($k, true) + ['son' => $son];
    });
}

/** Son sonuç (düğme türü başına). */
function siparis_mail_son(PDO $pdo, string $tur): ?array
{
    return isset(siparis_mail_turleri()[$tur]) ? siparis_mail_kv_oku($pdo, SIPARIS_MAIL_KV_SON . $tur) : null;
}

/** Bu kullanıcının yarım kalmış taraması (başkası devralmadıysa kayıt durur; tarama kaydı tek). */
function siparis_mail_yarim(PDO $pdo, int $uid): ?array
{
    $k = siparis_mail_kv_oku($pdo, SIPARIS_MAIL_KV_TARAMA);
    if ($k === null || (int)($k['uid'] ?? 0) !== $uid || !isset(siparis_mail_turleri()[(string)($k['tur'] ?? '')])) return null;
    if (time() - (int)($k['guncel'] ?? 0) > 86400) return null;
    return ['tarama_id' => (string)$k['id'], 'tur' => (string)$k['tur'], 'i' => (int)$k['i'], 'toplam' => count((array)$k['oge']), 'depo' => (string)$k['depo']];
}
