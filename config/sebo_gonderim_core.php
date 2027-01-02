<?php
// =========================================================
// config/sebo_gonderim_core.php — SEBO Faz 3: yerel palet fişi taslağı + kontrollü "SEBO'ya gönder" kuyruğu (include-only)
//
// Akış: taslak (bizim kartlar) → yetkili kullanıcı "SEBO'ya gönder" → denetim (eşleme birincil SEBO kartı, kullanıcı
// eşlemesi, hesap) → dondurulmuş yük + sebo_sync_jobs işi (kuyrukta) → köprü ajanı (gonderim_al) → Firebird'e tek
// transaction (config/sebo_firebird_yazici.php; REF commit'ten ÖNCE gonderim_rezerv ile buraya bildirilir) → SEBO'dan
// tekrar okuma → gonderim_sonuc: eşit = esitlendi, farklı = inceleme_gerekli.
//
// GÜVENLİK KİLİTLERİ (hepsi gerekir):
//   1) Gönderim anahtarı (sebo_gonderim_ayar.acik) VARSAYILAN KAPALI; yalnız yönetici açar. Kapalıyken ne kuyruğa iş
//      girer ne de ajana iş verilir.
//   2) Hedef veritabanı adı (hedef_db) zorunlu: ajanın bağlı olduğu FDB dosya adı bununla AYNI değilse iş verilmez
//      (ajan da ayrıca karşılaştırır). Test günü hedef = test kopyası; canlı FDB'ye yanlışlıkla yazılmaz.
//   3) Kullanıcı: "SEBO'ya gönder" = sayfa izni + içerik anahtarı ui.sebo.gonder (VARSAYILAN KAPALI).
//   4) Eşlemesiz kart / eşlemesiz kullanıcı → reddedilir (varsayımla eşleme YOK).
//   5) Belirsiz sonuç (commit yanıtı kayıp) körlemesine yeniden yazılmaz: REF ile SEBO'da aranır.
// SEBO'dan silme YOK; var olan kaydı düzeltme ayrı modüldür (config/sebo_duzeltme_core.php; aynı kuyruk ve kilitler). Yazan fonksiyonlar yetki KONTROL ETMEZ (uçların işi) ve audit yazar.
// Test: php scripts/sebo_gonderim_smoke.php
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

require_once __DIR__ . '/sebo_kopru_sema.php';
require_once __DIR__ . '/sebo_senkron.php';
require_once __DIR__ . '/sebo_gonderim_ortak.php';
require_once __DIR__ . '/buyuk_harf.php';

const SEBO_GONDERIM_MODUL = 'palet_fisi';
const SEBO_GONDERIM_MODUL_YUKLEME = 'arac_yukleme';   // araç yükleme gönderimi (config/sebo_yukleme_gonderim_core.php)
const SEBO_GONDERIM_IS_AZAMI = 5;              // ajana tek seferde verilen iş
const SEBO_GONDERIM_KILIT_SN = 900;            // calisiyor iş bu süreden eskiyse ajan yanıtı kaybolmuş sayılır
const SEBO_GONDERIM_TEKRAR_SN = 60;            // tekrar_dene işi deneme × bu süre bekler
const SEBO_GONDERIM_LISTE_AZAMI = 300;

/**
 * Gönderim modülleri → yerel taslak tablosu + ayar anahtarı + audit modülü. Kuyruk (sebo_sync_jobs.modul) ve köprü ucu
 * (gonderim_al / rezerv / sonuc) bu listeden çalışır; ajan hangi modülleri yazabildiğini gonderim_al isteğinde bildirir
 * (bildirmeyen eski ajan yalnız palet fişi alır).
 * @return array<string,array{tablo:string,anahtar:string,audit:string,etiket:string}>
 */
function sebo_gonderim_moduller(): array
{
    return [
        SEBO_GONDERIM_MODUL => ['tablo' => 'sebo_gonderim_fisleri', 'anahtar' => 'acik', 'audit' => 'sebo_gonderim', 'etiket' => 'Palet fişi'],
        SEBO_GONDERIM_MODUL_YUKLEME => ['tablo' => 'sebo_yukleme_gonderimleri', 'anahtar' => 'yukleme_acik', 'audit' => 'sebo_yukleme_gonderim', 'etiket' => 'Araç yükleme'],
    ] + array_fill_keys(array_keys(SEBO_DUZELTME_TANIM), ['tablo' => 'sebo_duzeltmeler', 'anahtar' => 'duzeltme_acik', 'audit' => 'sebo_duzeltme', 'etiket' => 'Kayıt düzeltme']);
}

/** SEBO'ya yazan işler yalnız bu ve üstü ajana verilir: öncekiler yarım kalan yazmayı geri alamıyor, belge no sayacını ilerletmiyordu. */
const SEBO_GONDERIM_ASGARI_AJAN = '1.16.0';
const SEBO_KASA_AJAN = '1.29.0';              // kasa fişini düzelten ve kasa virmanı yazan ilk köprü sürümü
const SEBO_KASA_EK_AJAN = '1.36.0';           // kasa Özel Kodu yazma, ikinci Sil ve çoğaltmada BELGE_REF taşıyan ilk köprü sürümü
const SEBO_STOK_FIS_DUZELT_AJAN = '1.22.0';   // stok giriş / transfer fişini düzeltebilen (islem 'duzelt') ilk köprü sürümü

const SEBO_FISSIZ_AJAN = '1.35.0';            // araç yüklemesine palet fişsiz satır yazabilen ilk köprü sürümü
const SEBO_FATURA_DUZELT_AJAN = '1.27.0';      // ihracat faturasını düzeltebilen (islem 'duzelt') ilk köprü sürümü

/** Bağlanan köprü programı yazmak için eski mi? (sürüm bilinmiyorsa hayır) */
function sebo_gonderim_ajan_eski(PDO $pdo, string $enAz = SEBO_GONDERIM_ASGARI_AJAN): bool
{
    try {
        $s = trim((string)$pdo->query('SELECT ajan_surum FROM sebo_kopru WHERE id = 1')->fetchColumn());
    } catch (PDOException) {
        return false;
    }
    return $s !== '' && version_compare($s, $enAz, '<');
}

/** Tablosu kurulu modüller (kurulmamış modülün işi olamaz). @return list<string> */
function sebo_gonderim_kurulu_moduller(PDO $pdo): array
{
    $o = [SEBO_GONDERIM_MODUL];
    if (sebo_yukleme_gonderim_hazir($pdo)) $o[] = SEBO_GONDERIM_MODUL_YUKLEME;
    if (sebo_duzeltme_hazir($pdo)) $o = array_merge($o, array_keys(SEBO_DUZELTME_TANIM));
    return $o;
}

function sebo_gonderim_modul(string $modul): array
{
    $m = sebo_gonderim_moduller()[$modul] ?? null;
    if ($m === null) throw new LogicException('Bilinmeyen gönderim modülü: ' . $modul);
    return $m;
}

/** Anahtarı açık modüller (hedef veritabanı adı dolu olmalı). @return list<string> */
function sebo_gonderim_acik_moduller(array $ayar): array
{
    if ($ayar['hedef_db'] === '') return [];
    $o = [];
    foreach (sebo_gonderim_moduller() as $m => $t) if (($ayar[$t['anahtar']] ?? '0') === '1') $o[] = $m;
    return $o;
}

/** Modülün yerel kaydı (taslak başlığı) ya da null. */
function sebo_gonderim_kayit_satir(PDO $pdo, string $modul, int $id): ?array
{
    $st = $pdo->prepare('SELECT * FROM ' . sebo_gonderim_modul($modul)['tablo'] . ' WHERE id = ?');
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}

/** `modul IN (?, ?)` parçası + parametreleri. @param list<string> $moduller */
function sebo_gonderim_modul_in(array $moduller): array
{
    return ['modul IN (' . implode(', ', array_fill(0, count($moduller), '?')) . ')', $moduller];
}

// ---------------------------------------------------------------------------
// Kapılar (TEK yer; sayfa, yazma ucu ve menü aynı kapıyı çağırır)
// ---------------------------------------------------------------------------

/** Sayfa: yönetici ya da muhasebe.sebo_gonderim.read (VARSAYILAN KAPALI). */
function sebo_gonderim_can(): bool
{
    return function_exists('muhasebe_sayfa_can') && muhasebe_sayfa_can('sebo_gonderim');
}

/** Taslak işlemleri: create (yeni) · edit (düzelt) · delete (sil) — muhasebe.sebo_gonderim.<eylem>. */
function sebo_gonderim_islem_can(string $eylem): bool
{
    return function_exists('muhasebe_sayfa_islem_can') && muhasebe_sayfa_islem_can('sebo_gonderim', $eylem);
}

/** "SEBO'ya gönder" / "geri al" / "incelendi": sayfa + içerik anahtarı ui.sebo.gonder (VARSAYILAN KAPALI). */
function sebo_gonderim_gonder_can(): bool
{
    return sebo_gonderim_can() && function_exists('icerik_can') && icerik_can('sebo.gonder');
}

/** Gönderim ayarları (anahtar, hedef veritabanı): YALNIZ yönetici. */
function sebo_gonderim_ayar_can(): bool
{
    return function_exists('is_admin') && is_admin();
}

// ---------------------------------------------------------------------------
// Ayar
// ---------------------------------------------------------------------------

/**
 * gunluk_sinir (Faz 4 pilot): bir günde kuyruğa alınabilecek en çok gönderim ('0' = sınırsız). Pilot süresince küçük tutulur.
 * duzeltme_acik: SEBO'daki var olan kaydı düzeltme anahtarı (v701; diğerlerinden AYRI, VARSAYILAN KAPALI).
 * @return array{acik:string,hedef_db:string,user_act:string,belge_kapsam:string,gunluk_sinir:string,yukleme_acik:string,duzeltme_acik:string}
 */
function sebo_gonderim_ayar_varsayilan(): array
{
    return ['acik' => '0', 'hedef_db' => '', 'user_act' => 'Eklendi', 'belge_kapsam' => 'sube', 'gunluk_sinir' => '0', 'yukleme_acik' => '0', 'duzeltme_acik' => '0', 'palet_oto' => '0', 'yukleme_oto' => '0', 'kart_oto' => '0', 'stok_giris_oto' => '0', 'stok_giris_bas' => '', 'transfer_oto' => '0', 'transfer_bas' => '',
        'kasa_oto' => '0', 'kasa_bas' => '', 'kasa_esleme' => '', 'kasa_tip' => '1', 'dovizli_oto' => '0', 'dovizli_bas' => '', 'dekont_oto' => '0', 'dekont_bas' => '', 'alis_fatura_oto' => '0', 'alis_fatura_bas' => '', 'satis_fatura_oto' => '0', 'satis_fatura_bas' => '', 'cek_oto' => '0', 'cek_bas' => '', 'ihracat_fatura_oto' => '0'];
}

/**
 * yukleme_acik: araç yükleme gönderim anahtarı (palet fişinden AYRI; VARSAYILAN KAPALI — palet pilotu kabul edilmeden açılmaz).
 * @return array{acik:string,hedef_db:string,user_act:string,belge_kapsam:string,gunluk_sinir:string,yukleme_acik:string}
 */
function sebo_gonderim_ayar(PDO $pdo): array
{
    $a = sebo_gonderim_ayar_varsayilan();
    try {
        foreach ($pdo->query('SELECT anahtar, deger FROM sebo_gonderim_ayar')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (array_key_exists((string)$r['anahtar'], $a)) $a[(string)$r['anahtar']] = (string)$r['deger'];
        }
    } catch (PDOException $e) {
        return sebo_gonderim_ayar_varsayilan();
    }
    return $a;
}

function sebo_gonderim_acik(PDO $pdo): bool
{
    $a = sebo_gonderim_ayar($pdo);
    return $a['acik'] === '1' && $a['hedef_db'] !== '';
}

/** Yönetici ayarı kaydeder. Anahtar AÇIK için hedef veritabanı adı zorunlu. @param array<string,mixed> $g */
function sebo_gonderim_ayar_kaydet(PDO $pdo, array $g, int $uid): array
{
    $eski = sebo_gonderim_ayar($pdo);
    $yeni = $eski;
    if (array_key_exists('hedef_db', $g)) {
        $db = basename(str_replace('\\', '/', trim((string)$g['hedef_db'])));
        if ($db !== '' && !preg_match('/^[A-Za-z0-9_.\-]{1,80}$/', $db)) throw new InvalidArgumentException('Hedef veritabanı adı geçersiz (yalnız dosya adı, ör. ASYAFRESH_TEST.FDB).');
        $yeni['hedef_db'] = $db;
    }
    if (array_key_exists('user_act', $g)) {
        $ua = trim((string)$g['user_act']);
        if (!in_array($ua, SEBO_YAZMA_USER_ACT_IZINLI, true)) throw new InvalidArgumentException('USER_ACT değeri izinli listede değil.');
        $yeni['user_act'] = $ua;
    }
    if (array_key_exists('belge_kapsam', $g)) {
        $bk = (string)$g['belge_kapsam'];
        if (!in_array($bk, SEBO_YAZMA_BELGE_KAPSAM, true)) throw new InvalidArgumentException('Belge no kapsamı geçersiz.');
        $yeni['belge_kapsam'] = $bk;
    }
    if (array_key_exists('gunluk_sinir', $g)) {
        $gs = trim((string)$g['gunluk_sinir']);
        if ($gs === '') $gs = '0';
        if (!ctype_digit($gs) || (int)$gs > 1000) throw new InvalidArgumentException('Günlük gönderim sınırı 0–1000 arası tam sayı olmalı (0 = sınırsız).');
        $yeni['gunluk_sinir'] = (string)(int)$gs;
    }
    if (array_key_exists('acik', $g)) $yeni['acik'] = ((string)$g['acik'] === '1') ? '1' : '0';
    if (array_key_exists('yukleme_acik', $g)) $yeni['yukleme_acik'] = ((string)$g['yukleme_acik'] === '1') ? '1' : '0';
    if (array_key_exists('duzeltme_acik', $g)) $yeni['duzeltme_acik'] = ((string)$g['duzeltme_acik'] === '1') ? '1' : '0';
    if (array_key_exists('palet_oto', $g)) $yeni['palet_oto'] = ((string)$g['palet_oto'] === '1') ? '1' : '0';
    if ($eski['palet_oto'] === '1' && ($yeni['acik'] !== '1' || $yeni['duzeltme_acik'] !== '1')) $yeni['palet_oto'] = '0';   // yazmayı durduran yönetici engellenmez
    if ($yeni['palet_oto'] === '1' && ($yeni['acik'] !== '1' || $yeni['duzeltme_acik'] !== '1')) {   // düzeltme kapalıyken yazılmış fişin sonraki değişikliği SEBO'ya gitmez, kaybolurdu
        throw new InvalidArgumentException("Yeni palet fişinin kendiliğinden gitmesi için önce «SEBO'ya gönderim açık» ve «SEBO kayıtlarını buradan düzeltme açık» işaretlenmeli.");
    }
    if (array_key_exists('yukleme_oto', $g)) $yeni['yukleme_oto'] = ((string)$g['yukleme_oto'] === '1') ? '1' : '0';   // v708: aynı kural, araç yükleme fişi
    if ($eski['yukleme_oto'] === '1' && ($yeni['yukleme_acik'] !== '1' || $yeni['duzeltme_acik'] !== '1')) $yeni['yukleme_oto'] = '0';
    if ($yeni['yukleme_oto'] === '1' && ($yeni['yukleme_acik'] !== '1' || $yeni['duzeltme_acik'] !== '1')) {
        throw new InvalidArgumentException("Yeni araç yükleme fişinin kendiliğinden gitmesi için önce «Araç yükleme gönderimi açık» ve «SEBO kayıtlarını buradan düzeltme açık» işaretlenmeli.");
    }
    if (array_key_exists('kart_oto', $g)) $yeni['kart_oto'] = ((string)$g['kart_oto'] === '1') ? '1' : '0';   // v710: cari ve stok kartları iki yönlü eşitlensin
    if ($eski['kart_oto'] === '1' && $yeni['duzeltme_acik'] !== '1') $yeni['kart_oto'] = '0';
    if ($yeni['kart_oto'] === '1' && $yeni['duzeltme_acik'] !== '1') {
        throw new InvalidArgumentException("Kart eşitlemesi için önce «SEBO kayıtlarını buradan düzeltme açık» işaretlenmeli.");
    }
    if (array_key_exists('kasa_esleme', $g)) $yeni['kasa_esleme'] = sebo_kf_esleme_dogrula($pdo, $g['kasa_esleme']);   // v719: SEBO kasası → bizim kasa
    if (array_key_exists('kasa_tip', $g)) {
        if (!isset(sebo_kf_tipler($pdo)[(int)$g['kasa_tip']]) && (string)$g['kasa_tip'] !== $eski['kasa_tip']) throw new InvalidArgumentException('SEBO kasa hareket tipi listede yok.');
        $yeni['kasa_tip'] = (string)(int)$g['kasa_tip'];
    }
    foreach (SEBO_STOK_FIS as $t) {   // v712 stok giriş · v714 transfer: başlangıç tarihinden önceki fişler eşitlenmez
        ['oto' => $oto, 'bas' => $bas, 'ad' => $ad] = $t;
        if (array_key_exists($bas, $g)) {
            $yeni[$bas] = trim((string)$g[$bas]);
            if ($yeni[$bas] !== '') sebo_duzeltme_deger("$ad eşitleme başlangıcı", ['tarih', 0], $yeni[$bas]);
        }
        if (array_key_exists($oto, $g)) $yeni[$oto] = ((string)$g[$oto] === '1') ? '1' : '0';
        if ($eski[$oto] === '1' && $yeni['duzeltme_acik'] !== '1') $yeni[$oto] = '0';
        if ($yeni[$oto] === '1' && ($yeni['duzeltme_acik'] !== '1' || $yeni[$bas] === '')) {
            throw new InvalidArgumentException(mb_convert_case(mb_substr($ad, 0, 1), MB_CASE_TITLE) . mb_substr($ad, 1) . ' eşitlemesi için «SEBO kayıtlarını buradan düzeltme açık» işaretlenmeli ve eşitleme başlangıç tarihi yazılmalı.');
        }
    }
    if (array_key_exists('ihracat_fatura_oto', $g)) {
        $yeni['ihracat_fatura_oto'] = (string)$g['ihracat_fatura_oto'] === '1' ? '1' : '0';
        if ($yeni['ihracat_fatura_oto'] === '1' && $yeni['duzeltme_acik'] !== '1') throw new InvalidArgumentException('İhracat faturası yazma için «SEBO kayıtlarını buradan düzeltme açık» işaretlenmeli.');
    }
    if ($yeni['duzeltme_acik'] !== '1') $yeni['ihracat_fatura_oto'] = '0';
    if (array_key_exists('cek_bas', $g)) {   // çek: SEBO → biz tek başına çalışır; bizden yazma ayrıca düzeltme anahtarı ister
        $yeni['cek_bas'] = trim((string)$g['cek_bas']);
        if ($yeni['cek_bas'] !== '') sebo_duzeltme_deger('Çek eşitleme başlangıcı', ['tarih', 0], $yeni['cek_bas']);
    }
    if (array_key_exists('cek_oto', $g)) $yeni['cek_oto'] = ((string)$g['cek_oto'] === '1') ? '1' : '0';
    if ($yeni['cek_oto'] === '1' && $yeni['cek_bas'] === '') throw new InvalidArgumentException('Çek eşitlemesi için başlangıç tarihi yazılmalı.');
    if ($yeni['kasa_oto'] === '1' && $yeni['kasa_esleme'] === '') throw new InvalidArgumentException('Kasa fişi eşitlemesi için en az bir SEBO kasasının karşılığı seçilmeli.');
    if (($yeni['acik'] === '1' || $yeni['yukleme_acik'] === '1' || $yeni['duzeltme_acik'] === '1') && $yeni['hedef_db'] === '') throw new InvalidArgumentException('Gönderimi açmadan önce hedef veritabanı adını yazın.');
    $simdi = date('Y-m-d H:i:s');
    foreach ($yeni as $k => $v) {
        if ($v === $eski[$k] && sebo_gonderim_ayar_satir_var($pdo, $k)) continue;
        $st = $pdo->prepare('UPDATE sebo_gonderim_ayar SET deger = ?, updated_at = ?, updated_by = ? WHERE anahtar = ?');
        $st->execute([$v, $simdi, $uid ?: null, $k]);
        if ($st->rowCount() === 0 && !sebo_gonderim_ayar_satir_var($pdo, $k)) {
            $pdo->prepare('INSERT INTO sebo_gonderim_ayar (anahtar, deger, updated_at, updated_by) VALUES (?, ?, ?, ?)')->execute([$k, $v, $simdi, $uid ?: null]);
        }
    }
    if ($eski['duzeltme_acik'] === '1' && $yeni['duzeltme_acik'] === '0' && function_exists('sebo_pdz_bekleyenleri_birak')) sebo_pdz_bekleyenleri_birak($pdo);
    $degisen = array_diff_assoc($yeni, $eski);
    if ($degisen && function_exists('audit_log_event')) audit_log_event('ayar', 'sebo_gonderim', null, array_intersect_key($eski, $degisen), $degisen);
    return $yeni;
}

function sebo_gonderim_ayar_satir_var(PDO $pdo, string $k): bool
{
    $st = $pdo->prepare('SELECT COUNT(*) FROM sebo_gonderim_ayar WHERE anahtar = ?');
    $st->execute([$k]);
    return (int)$st->fetchColumn() > 0;
}

// ---------------------------------------------------------------------------
// Eşleme çözümü (yerel kart → birincil SEBO kartı)
// ---------------------------------------------------------------------------

/**
 * Tür için gönderimde kullanılabilen yerel kartlar: birincil eşlemesi olan ve SEBO'da silinmemiş.
 * @return array<int,array{yerel_id:int,ad:string,sebo_ref:?int,sebo_anahtar:string,sebo_ad:string,agirlik:?string,pasif:bool}>
 */
function sebo_gonderim_secenekler(PDO $pdo, string $tur): array
{
    if (!sebo_kart_tur_gecerli($tur)) return [];
    try {
        $st = $pdo->prepare('SELECT e.yerel_id, e.sebo_anahtar, k.sebo_ref, k.kod, k.ad, k.agirlik, k.pasif FROM sebo_esleme e'
            . ' JOIN sebo_kartlar k ON k.tur = e.tur AND k.sebo_anahtar = e.sebo_anahtar WHERE e.tur = ? AND e.birincil = 1 AND k.silindi = 0');
        $st->execute([$tur]);
        $esl = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        return [];
    }
    $yerel = function_exists('sebo_yerel_secenekler') ? sebo_yerel_secenekler($pdo, $tur) : [];
    $o = [];
    foreach ($esl as $r) {
        $id = (int)$r['yerel_id'];
        $sad = trim((string)$r['ad']) !== '' ? trim((string)$r['ad']) : trim((string)$r['kod']);
        $o[$id] = [
            'yerel_id' => $id, 'ad' => (string)($yerel[$id]['ad'] ?? ('#' . $id)), 'sebo_ref' => $r['sebo_ref'] !== null ? (int)$r['sebo_ref'] : null,
            'sebo_anahtar' => (string)$r['sebo_anahtar'], 'sebo_ad' => $sad, 'agirlik' => $r['agirlik'] !== null ? (string)$r['agirlik'] : null,
            'pasif' => (int)$r['pasif'] === 1,
        ];
    }
    uasort($o, static fn(array $a, array $b): int => strcmp(sebo_fold($a['ad']), sebo_fold($b['ad'])));
    return $o;
}

/** Web kullanıcısının SEBO kullanıcı adı (birincil kullanıcı eşlemesi) ya da null. */
function sebo_gonderim_kullanici(PDO $pdo, int $uid): ?string
{
    if ($uid <= 0) return null;
    try {
        $st = $pdo->prepare("SELECT sebo_anahtar FROM sebo_esleme WHERE tur = 'kullanici' AND yerel_id = ? AND birincil = 1");
        $st->execute([$uid]);
        $v = $st->fetchColumn();
    } catch (PDOException $e) {
        return null;
    }
    $v = trim((string)$v);
    return $v !== '' ? $v : null;
}

// ---------------------------------------------------------------------------
// Taslak (yerel fiş)
// ---------------------------------------------------------------------------

/** Metin sayıyı (virgül ya da nokta ondalık; binlik ayırıcı yok) ayrıştırır. Boş → null. */
function sebo_gonderim_sayi(mixed $v, string $alan, int $ondalik): ?string
{
    $s = trim(str_replace(' ', '', (string)($v ?? '')));
    if ($s === '') return null;
    if (str_contains($s, ',') && str_contains($s, '.')) throw new InvalidArgumentException("$alan: sayıda hem virgül hem nokta var (binlik ayırıcı kullanmayın).");
    $s = str_replace(',', '.', $s);
    if (!preg_match('/^\d{1,9}(\.\d+)?$/', $s)) throw new InvalidArgumentException("$alan: geçersiz sayı.");
    $p = explode('.', $s);
    if (isset($p[1]) && strlen(rtrim($p[1], '0')) > $ondalik) throw new InvalidArgumentException("$alan: en çok $ondalik ondalık hane.");
    return number_format((float)$s, $ondalik, '.', '');
}

/** @return array{fis:array<string,mixed>,satirlar:list<array<string,mixed>>}|null */
function sebo_gonderim_fis_getir(PDO $pdo, int $id): ?array
{
    $st = $pdo->prepare('SELECT * FROM sebo_gonderim_fisleri WHERE id = ?');
    $st->execute([$id]);
    $f = $st->fetch(PDO::FETCH_ASSOC);
    if (!$f) return null;
    $st = $pdo->prepare('SELECT * FROM sebo_gonderim_satirlari WHERE fis_id = ? ORDER BY sira, id');
    $st->execute([$id]);
    return ['fis' => $f, 'satirlar' => $st->fetchAll(PDO::FETCH_ASSOC)];
}

/** Taslak düzenlenebilir mi (henüz SEBO'ya gitmemiş ya da hatayla dönmüş, SEBO REF'i yok)? */
function sebo_gonderim_duzenlenebilir(array $fis): bool
{
    return in_array((string)$fis['durum'], SeboKayitDurumu::GONDERILEBILIR, true) && ($fis['sebo_ref'] ?? null) === null;
}

/**
 * Fişin hâlâ bekleyen (kuyrukta / tekrar_dene) eski işini iptal eder: taslak düzeltilir, silinir ya da yeniden gönderilirse
 * ajan ESKİ dondurulmuş yükü göndermesin. Ajan işi almışsa (calisiyor) fiş artık gonderiliyor'dadır ve çağıranın koşullu
 * güncellemesi zaten başarısız olur.
 */
function sebo_gonderim_eski_is_iptal(PDO $pdo, array $fis): void
{
    if (($fis['son_is_id'] ?? null) === null) return;
    $pdo->prepare('UPDATE sebo_sync_jobs SET durum = ?, guncelleme = ? WHERE id = ? AND durum IN (?, ?)')
        ->execute([SeboIsDurumu::IPTAL, date('Y-m-d H:i:s'), (int)$fis['son_is_id'], SeboIsDurumu::KUYRUKTA, SeboIsDurumu::TEKRAR_DENE]);
}

/**
 * Formdan gelen taslağı ayrıştırır (eşleme DENETLENMEZ — o gönderimde). @param array<string,mixed> $g
 * @return array{fis:array<string,mixed>,satirlar:list<array<string,mixed>>}
 */
function sebo_gonderim_girdi(array $g): array
{
    $tarih = trim((string)($g['tarih'] ?? ''));
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $tarih);
    if (!$dt || $dt->format('Y-m-d') !== $tarih) throw new InvalidArgumentException('Tarih geçersiz.');
    $metin = static function (mixed $v, int $uz, string $alan): string {
        $s = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string)($v ?? '')) ?? '');
        $s = tr_buyuk($s);
        if (mb_strlen($s) > $uz) throw new InvalidArgumentException("$alan en çok $uz karakter olabilir (SEBO sınırı).");
        return $s;
    };
    $id = static fn(mixed $v): ?int => is_numeric($v) && (int)$v > 0 ? (int)$v : null;
    $fis = [
        'tarih' => $tarih,
        'parti_no' => $metin($g['parti_no'] ?? '', SEBO_YAZMA_SINIR['parti_no'], 'Parti no'),
        'cari_id' => $id($g['cari_id'] ?? null),
        'palet_id' => $id($g['palet_id'] ?? null),
        'plt_dara' => sebo_gonderim_sayi($g['plt_dara'] ?? null, 'Palet darası', 4),
        'sube_id' => $id($g['sube_id'] ?? null),
        'aciklama' => $metin($g['aciklama'] ?? '', SEBO_YAZMA_SINIR['aciklama'], 'Açıklama'),
        'aciklama2' => $metin($g['aciklama2'] ?? '', SEBO_YAZMA_SINIR['aciklama2'], 'Açıklama 2'),
    ];
    $satirlar = [];
    $ham = is_array($g['satir'] ?? null) ? $g['satir'] : [];
    foreach (array_values($ham) as $i => $s) {
        if (!is_array($s)) continue;
        $n = $i + 1;
        $alanlar = ['mustahsil_id', 'stok_id', 'ambalaj_id', 'amb_dara', 'adet', 'darali', 'dara'];
        $bos = true;
        foreach ($alanlar as $a) if (trim((string)($s[$a] ?? '')) !== '') { $bos = false; break; }
        if ($bos) continue;   // tamamen boş satır atlanır
        $adet = sebo_gonderim_sayi($s['adet'] ?? null, "Satır $n adet", 0);
        $darali = sebo_gonderim_sayi($s['darali'] ?? null, "Satır $n daralı", 4);
        $dara = sebo_gonderim_sayi($s['dara'] ?? null, "Satır $n dara", 4);
        $safi = ($darali !== null && $dara !== null) ? number_format((float)$darali - (float)$dara, 4, '.', '') : null;
        if ($safi !== null && (float)$safi < 0) throw new InvalidArgumentException("Satır $n: dara daralıdan büyük olamaz.");
        $satirlar[] = [
            'sira' => count($satirlar) + 1, 'mustahsil_id' => $id($s['mustahsil_id'] ?? null), 'stok_id' => $id($s['stok_id'] ?? null),
            'ambalaj_id' => $id($s['ambalaj_id'] ?? null), 'amb_dara' => sebo_gonderim_sayi($s['amb_dara'] ?? null, "Satır $n ambalaj darası", 2),
            'adet' => $adet !== null ? (int)$adet : null, 'darali' => $darali, 'dara' => $dara, 'safi' => $safi,
        ];
    }
    if (count($satirlar) > SEBO_YAZMA_SINIR['detay_azami']) throw new InvalidArgumentException('Çok fazla satır.');
    return ['fis' => $fis, 'satirlar' => $satirlar];
}

/** Taslak ekle (id = 0) ya da düzelt. @return int fiş id */
function sebo_gonderim_fis_kaydet(PDO $pdo, int $id, array $girdi, int $uid): int
{
    $simdi = date('Y-m-d H:i:s');
    $f = $girdi['fis'];
    $icte = $pdo->inTransaction();   // çağıranın transaction'ı varsa onu kullanır (sebo_palet_yeni.php)
    if (!$icte) $pdo->beginTransaction();
    try {
        if ($id > 0) {
            $eski = sebo_gonderim_fis_getir($pdo, $id);
            if ($eski === null) throw new InvalidArgumentException('Fiş bulunamadı.');
            if (!sebo_gonderim_duzenlenebilir($eski['fis'])) throw new InvalidArgumentException('Bu fiş SEBO\'ya gönderim sürecinde; düzenlenemez.');
            // Hatalı fiş düzeltilince taslağa döner (bekleyen yeniden deneme iptal; yeni içerik ancak yeniden "gönder" ile gider).
            $st = $pdo->prepare('UPDATE sebo_gonderim_fisleri SET tarih = ?, parti_no = ?, cari_id = ?, palet_id = ?, plt_dara = ?, sube_id = ?, aciklama = ?, aciklama2 = ?,'
                . ' durum = ?, updated_at = ?, updated_by = ? WHERE id = ? AND durum = ? AND sebo_ref IS NULL');
            $st->execute([$f['tarih'], $f['parti_no'], $f['cari_id'], $f['palet_id'], $f['plt_dara'], $f['sube_id'], $f['aciklama'], $f['aciklama2'],
                SeboKayitDurumu::YEREL_TASLAK, $simdi, $uid ?: null, $id, $eski['fis']['durum']]);
            if ($st->rowCount() !== 1) throw new InvalidArgumentException('Fiş bu arada değişti; sayfayı yenileyin.');
            sebo_gonderim_eski_is_iptal($pdo, $eski['fis']);
            $pdo->prepare('DELETE FROM sebo_gonderim_satirlari WHERE fis_id = ?')->execute([$id]);
        } else {
            $pdo->prepare('INSERT INTO sebo_gonderim_fisleri (tarih, parti_no, cari_id, palet_id, plt_dara, sube_id, aciklama, aciklama2, durum, created_at, created_by)'
                . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$f['tarih'], $f['parti_no'], $f['cari_id'], $f['palet_id'], $f['plt_dara'], $f['sube_id'], $f['aciklama'], $f['aciklama2'], SeboKayitDurumu::YEREL_TASLAK, $simdi, $uid ?: null]);
            $id = (int)$pdo->lastInsertId();
            $eski = null;
        }
        $ins = $pdo->prepare('INSERT INTO sebo_gonderim_satirlari (fis_id, sira, mustahsil_id, stok_id, ambalaj_id, amb_dara, adet, darali, dara, safi) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($girdi['satirlar'] as $s) {
            $ins->execute([$id, $s['sira'], $s['mustahsil_id'], $s['stok_id'], $s['ambalaj_id'], $s['amb_dara'], $s['adet'], $s['darali'], $s['dara'], $s['safi']]);
        }
        if (!$icte) $pdo->commit();
    } catch (Throwable $e) {
        if (!$icte && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    if (function_exists('audit_log_event')) {
        audit_log_event($eski ? 'update' : 'create', 'sebo_gonderim', $id, $eski ? ['fis' => $eski['fis'], 'satir_say' => count($eski['satirlar'])] : null,
            ['fis' => $f, 'satir_say' => count($girdi['satirlar'])]);
    }
    return $id;
}

function sebo_gonderim_fis_sil(PDO $pdo, int $id, int $uid): void
{
    $eski = sebo_gonderim_fis_getir($pdo, $id);
    if ($eski === null) throw new InvalidArgumentException('Fiş bulunamadı.');
    if (!sebo_gonderim_duzenlenebilir($eski['fis'])) throw new InvalidArgumentException('SEBO\'ya gönderim sürecindeki ya da gönderilmiş fiş silinemez.');
    $icte = $pdo->inTransaction();   // çağıranın transaction'ı varsa onu kullanır (sebo_palet_yeni.php)
    if (!$icte) $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('DELETE FROM sebo_gonderim_fisleri WHERE id = ? AND durum = ? AND sebo_ref IS NULL');
        $st->execute([$id, $eski['fis']['durum']]);
        if ($st->rowCount() !== 1) throw new InvalidArgumentException('Fiş bu arada değişti; sayfayı yenileyin.');
        $pdo->prepare('DELETE FROM sebo_gonderim_satirlari WHERE fis_id = ?')->execute([$id]);
        sebo_gonderim_eski_is_iptal($pdo, $eski['fis']);
        if (!$icte) $pdo->commit();
    } catch (Throwable $e) {
        if (!$icte && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    if (function_exists('audit_log_event')) audit_log_event('delete', 'sebo_gonderim', $id, ['fis' => $eski['fis'], 'satir_say' => count($eski['satirlar'])], null);
}

// ---------------------------------------------------------------------------
// Gönderime hazırlık (denetim + yük)
// ---------------------------------------------------------------------------

/**
 * Taslağı SEBO yüküne çevirir; eksik/yanlış her şeyi listeler (varsayım YOK).
 * @return array{hatalar:list<string>,yuk:?array<string,mixed>}
 */
function sebo_gonderim_hazirla(PDO $pdo, array $kayit, int $uid, array $ayar): array
{
    $h = [];
    $f = $kayit['fis'];
    $sec = [];
    foreach (['cari', 'stok', 'ambalaj', 'palet', 'sube'] as $t) $sec[$t] = sebo_gonderim_secenekler($pdo, $t);
    $ref = static function (string $tur, mixed $yerelId, string $etiket) use ($sec, &$h): ?int {
        if ($yerelId === null || $yerelId === '' || (int)$yerelId <= 0) { $h[] = "$etiket seçilmemiş."; return null; }
        $k = $sec[$tur][(int)$yerelId] ?? null;
        if ($k === null) { $h[] = "$etiket için birincil SEBO eşlemesi yok (SEBO Eşleme ekranından eşleyin)."; return null; }
        if ($k['sebo_ref'] === null) { $h[] = "$etiket: SEBO kartının REF'i bilinmiyor."; return null; }
        return $k['sebo_ref'];
    };
    $kullanici = sebo_gonderim_kullanici($pdo, $uid);
    if ($kullanici === null) $h[] = 'Kullanıcınızın SEBO karşılığı yok (SEBO Eşleme › Kullanıcı sekmesinde birincil olarak eşleyin).';
    elseif (mb_strlen($kullanici) > SEBO_YAZMA_SINIR['user_name']) $h[] = 'SEBO kullanıcı adı 10 karakterden uzun.';
    if ((string)$f['parti_no'] === '') $h[] = 'Parti no boş.';
    $baslik = [
        'tarih' => (string)$f['tarih'], 'parti_no' => (string)$f['parti_no'],
        'cari_ref' => $ref('cari', $f['cari_id'], 'Müşteri'), 'palet_ref' => $ref('palet', $f['palet_id'], 'Palet'),
        'plt_dara' => $f['plt_dara'] !== null ? (string)$f['plt_dara'] : null,
        'aciklama' => (string)$f['aciklama'], 'aciklama2' => (string)$f['aciklama2'],
        'sube_ref' => $ref('sube', $f['sube_id'], 'Şube'),
        'user_name' => (string)$kullanici, 'user_act' => (string)$ayar['user_act'],
    ];
    if ($baslik['plt_dara'] === null) $h[] = 'Palet darası boş.';
    $detay = [];
    if (!$kayit['satirlar']) $h[] = 'En az bir satır gerekli.';
    foreach ($kayit['satirlar'] as $i => $s) {
        $n = 'Satır ' . ($i + 1);
        $d = [
            'cari_ref' => $ref('cari', $s['mustahsil_id'], "$n müstahsil"), 'stok_ref' => $ref('stok', $s['stok_id'], "$n ürün"),
            'ambalaj_ref' => $ref('ambalaj', $s['ambalaj_id'], "$n ambalaj"),
            'amb_dara' => $s['amb_dara'] !== null ? (string)$s['amb_dara'] : null,
            'adet' => $s['adet'] !== null ? (int)$s['adet'] : null, 'darali' => $s['darali'] !== null ? (string)$s['darali'] : null,
            'dara' => $s['dara'] !== null ? (string)$s['dara'] : null, 'safi' => $s['safi'] !== null ? (string)$s['safi'] : null,
        ];
        foreach (['amb_dara' => 'ambalaj darası', 'adet' => 'adet', 'darali' => 'daralı', 'dara' => 'dara'] as $k => $ad) if ($d[$k] === null) $h[] = "$n: $ad boş.";
        if ($d['adet'] !== null && $d['adet'] <= 0) $h[] = "$n: adet sıfırdan büyük olmalı.";
        if ($d['darali'] !== null && $d['dara'] !== null && abs((float)$d['darali'] - (float)$d['dara'] - (float)$d['safi']) > 0.00005) $h[] = "$n: safi = daralı − dara tutmuyor.";
        if ($d['safi'] !== null && (float)$d['safi'] <= 0) $h[] = "$n: safi sıfırdan büyük olmalı.";
        $detay[] = $d;
    }
    if ($h) return ['hatalar' => array_values(array_unique($h)), 'yuk' => null];
    $yuk = ['baslik' => $baslik, 'detay' => $detay, 'belge_kapsam' => (string)$ayar['belge_kapsam']];
    try {
        $yuk = sebo_gonderim_yuk_dogrula($yuk);   // ajanla AYNI kural (SEBO kolon sınırları)
    } catch (InvalidArgumentException $e) {
        return ['hatalar' => [$e->getMessage()], 'yuk' => null];
    }
    return ['hatalar' => [], 'yuk' => $yuk];
}

/**
 * Fiş durumunu sırayla geçirir (her adım SeboKayitDurumu::GECISLER'de izinli olmalı); koşullu UPDATE (yarış güvenli).
 * @param list<string> $yol [şimdiki, ara..., hedef]  @param array<string,mixed> $ek ek kolonlar
 */
function sebo_gonderim_durum_yaz(PDO $pdo, int $fisId, array $yol, array $ek = [], string $modul = SEBO_GONDERIM_MODUL): bool
{
    for ($i = 1; $i < count($yol); $i++) {
        if (!sebo_gecis_izinli(SeboKayitDurumu::GECISLER, $yol[$i - 1], $yol[$i])) throw new LogicException('İzinsiz durum geçişi: ' . $yol[$i - 1] . ' → ' . $yol[$i]);
    }
    $set = ['durum = ?']; $p = [end($yol)];
    foreach ($ek as $k => $v) {
        if (!preg_match('/^[a-z_]{2,30}$/', $k)) throw new LogicException('Geçersiz kolon.');
        $set[] = "$k = ?"; $p[] = $v;
    }
    $p[] = $fisId; $p[] = $yol[0];
    $st = $pdo->prepare('UPDATE ' . sebo_gonderim_modul($modul)['tablo'] . ' SET ' . implode(', ', $set) . ' WHERE id = ? AND durum = ?');
    $st->execute($p);
    return $st->rowCount() === 1;
}

/** Yetkili kullanıcı: "SEBO'ya gönder" → denetim + dondurulmuş yük + kuyruk işi. @return int iş id */
function sebo_gonderim_gonder(PDO $pdo, int $fisId, int $uid): int
{
    $ayar = sebo_gonderim_ayar($pdo);
    if ($ayar['acik'] !== '1' || $ayar['hedef_db'] === '') throw new InvalidArgumentException('SEBO gönderimi kapalı (yönetici: SEBO Gönderim › Ayarlar).');
    $kayit = sebo_gonderim_fis_getir($pdo, $fisId);
    if ($kayit === null) throw new InvalidArgumentException('Fiş bulunamadı.');
    $durum = (string)$kayit['fis']['durum'];
    if (!sebo_gonderim_duzenlenebilir($kayit['fis'])) throw new InvalidArgumentException('Bu fiş şu durumda gönderilemez: ' . sebo_gonderim_durum_etiket($durum) . '.');
    $hz = sebo_gonderim_hazirla($pdo, $kayit, $uid, $ayar);
    if ($hz['hatalar']) throw new InvalidArgumentException("Gönderilemez:\n• " . implode("\n• ", $hz['hatalar']));
    $sinir = (int)$ayar['gunluk_sinir'];
    if ($sinir > 0 && sebo_gonderim_bugun_sayisi($pdo) >= $sinir) {
        throw new InvalidArgumentException("Pilot günlük gönderim sınırı doldu ($sinir). Yarın tekrar deneyin ya da yönetici sınırı değiştirsin.");
    }
    $no = (int)$kayit['fis']['gonderim_no'] + 1;
    $idem = sebo_idempotency_anahtari(SEBO_GONDERIM_MODUL, $fisId, $hz['yuk'] + ['gonderim_no' => $no]);
    $simdi = date('Y-m-d H:i:s');
    $icte = $pdo->inTransaction();   // çağıranın transaction'ı varsa onu kullanır (sebo_palet_yeni.php)
    if (!$icte) $pdo->beginTransaction();
    try {
        sebo_gonderim_eski_is_iptal($pdo, $kayit['fis']);
        $pdo->prepare('INSERT INTO sebo_sync_jobs (yon, modul, yerel_id, idempotency, durum, deneme, isteyen_user_id, olusturma, guncelleme) VALUES (?, ?, ?, ?, ?, 0, ?, ?, ?)')
            ->execute([SeboYon::GONDERIM, SEBO_GONDERIM_MODUL, $fisId, $idem, SeboIsDurumu::KUYRUKTA, $uid ?: null, $simdi, $simdi]);
        $isId = (int)$pdo->lastInsertId();
        $ok = sebo_gonderim_durum_yaz($pdo, $fisId, [$durum, SeboKayitDurumu::GONDERIM_BEKLIYOR], [
            'gonderim_no' => $no, 'son_is_id' => $isId, 'gonderim_yuku' => json_encode($hz['yuk'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'gonderen_id' => $uid ?: null, 'gonderim_zamani' => $simdi, 'son_mesaj' => null, 'sebo_belge_no' => null,
        ]);
        if (!$ok) throw new InvalidArgumentException('Fiş bu arada değişti; sayfayı yenileyin.');
        if (!$icte) $pdo->commit();
    } catch (Throwable $e) {
        if (!$icte && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    if (function_exists('audit_log_event')) audit_log_event('sebo_gonder', 'sebo_gonderim', $fisId, ['durum' => $durum],
        ['durum' => SeboKayitDurumu::GONDERIM_BEKLIYOR, 'is_id' => $isId, 'idempotency' => $idem, 'hedef_db' => $ayar['hedef_db']]);
    return $isId;
}

/** Bugün kuyruğa alınmış (geri alınmamış) gönderim sayısı — pilot günlük sınırı için. */
function sebo_gonderim_bugun_sayisi(PDO $pdo, string $modul = SEBO_GONDERIM_MODUL): int
{
    $st = $pdo->prepare('SELECT COUNT(*) FROM sebo_sync_jobs WHERE yon = ? AND modul = ? AND olusturma >= ? AND durum <> ?');
    $st->execute([SeboYon::GONDERIM, $modul, date('Y-m-d 00:00:00'), SeboIsDurumu::IPTAL]);
    return (int)$st->fetchColumn();
}

/** Kuyruktaki (ajan henüz almamış) ya da tekrar bekleyen işi iptal eder; fiş taslağa döner. */
function sebo_gonderim_geri_al(PDO $pdo, int $fisId, int $uid, string $modul = SEBO_GONDERIM_MODUL): void
{
    $f = sebo_gonderim_kayit_satir($pdo, $modul, $fisId);
    if ($f === null) throw new InvalidArgumentException('Fiş bulunamadı.');
    $durum = (string)$f['durum'];
    if (!in_array($durum, [SeboKayitDurumu::GONDERIM_BEKLIYOR, SeboKayitDurumu::GONDERIM_HATASI], true)) throw new InvalidArgumentException('Yalnız kuyrukta bekleyen gönderim geri alınabilir.');
    $icte = $pdo->inTransaction();   // çağıranın transaction'ı varsa onu kullanır (sebo_palet_yeni.php)
    if (!$icte) $pdo->beginTransaction();
    try {
        if ($f['son_is_id'] !== null) {
            $st = $pdo->prepare('UPDATE sebo_sync_jobs SET durum = ?, guncelleme = ? WHERE id = ? AND durum IN (?, ?)');
            $st->execute([SeboIsDurumu::IPTAL, date('Y-m-d H:i:s'), (int)$f['son_is_id'], SeboIsDurumu::KUYRUKTA, SeboIsDurumu::TEKRAR_DENE]);
            if ($st->rowCount() !== 1 && $durum === SeboKayitDurumu::GONDERIM_BEKLIYOR) throw new InvalidArgumentException('Köprü ajanı işi aldı; artık geri alınamaz.');
        }
        if (!sebo_gonderim_durum_yaz($pdo, $fisId, [$durum, SeboKayitDurumu::YEREL_TASLAK], ['son_mesaj' => 'Gönderim geri alındı.'], $modul)) {
            throw new InvalidArgumentException('Fiş bu arada değişti; sayfayı yenileyin.');
        }
        if (!$icte) $pdo->commit();
    } catch (Throwable $e) {
        if (!$icte && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    if (function_exists('audit_log_event')) audit_log_event('sebo_geri_al', sebo_gonderim_modul($modul)['audit'], $fisId, ['durum' => $durum], ['durum' => SeboKayitDurumu::YEREL_TASLAK]);
}

/** İnceleme gerekli fiş: insan SEBO'daki kaydı kontrol etti → eşit kabul (REF varsa) ya da taslağa al (REF yoksa). */
function sebo_gonderim_incelendi(PDO $pdo, int $fisId, int $uid, string $modul = SEBO_GONDERIM_MODUL): string
{
    $f = sebo_gonderim_kayit_satir($pdo, $modul, $fisId);
    if ($f === null) throw new InvalidArgumentException('Fiş bulunamadı.');
    if ((string)$f['durum'] !== SeboKayitDurumu::INCELEME_GEREKLI) throw new InvalidArgumentException('Fiş inceleme beklemiyor.');
    $hedef = $f['sebo_ref'] !== null ? SeboKayitDurumu::ESITLENDI : SeboKayitDurumu::YEREL_TASLAK;
    $ek = $hedef === SeboKayitDurumu::ESITLENDI ? ['esitlenme_zamani' => date('Y-m-d H:i:s'), 'son_mesaj' => 'İnceleme sonrası eşit kabul edildi.'] : ['son_mesaj' => 'İnceleme sonrası taslağa alındı.'];
    if (!sebo_gonderim_durum_yaz($pdo, $fisId, [SeboKayitDurumu::INCELEME_GEREKLI, $hedef], $ek, $modul)) throw new InvalidArgumentException('Fiş bu arada değişti; sayfayı yenileyin.');
    if (function_exists('audit_log_event')) audit_log_event('sebo_incelendi', sebo_gonderim_modul($modul)['audit'], $fisId, ['durum' => SeboKayitDurumu::INCELEME_GEREKLI], ['durum' => $hedef]);
    return $hedef;
}

// ---------------------------------------------------------------------------
// Köprü ucu (ajan): gonderim_al · gonderim_rezerv · gonderim_sonuc  (sebo_kopru_istek içinden; imza doğrulanmış)
// ---------------------------------------------------------------------------

/** Nabız yanıtına eklenen gönderim bilgisi (ajan buna göre gonderim_al ister). */
function sebo_gonderim_nabiz(PDO $pdo): array
{
    if (!sebo_gonderim_hazir($pdo)) return ['hazir' => false, 'acik' => false];
    $a = sebo_gonderim_ayar($pdo);
    $moduller = sebo_gonderim_acik_moduller($a);
    $acik = $moduller !== [];
    $bekleyen = 0;
    if ($acik) {
        [$in, $mp] = sebo_gonderim_modul_in($moduller);
        $st = $pdo->prepare('SELECT COUNT(*) FROM sebo_sync_jobs WHERE yon = ? AND ' . $in . ' AND durum IN (?, ?, ?, ?)');
        $st->execute([SeboYon::GONDERIM, ...$mp, SeboIsDurumu::KUYRUKTA, SeboIsDurumu::TEKRAR_DENE, SeboIsDurumu::BELIRSIZ, SeboIsDurumu::CALISIYOR]);
        $bekleyen = (int)$st->fetchColumn();
    }
    // Anahtarı KAPALI modülde de çözülmesi gereken işler (belirsiz → SEBO'da salt okuma kontrolü; bayat calisiyor → sitede çözülür).
    $kapali = array_values(array_diff(array_keys(sebo_gonderim_moduller()), $moduller));
    $kontrol = 0;
    if ($kapali && $a['hedef_db'] !== '') {
        [$in, $mp] = sebo_gonderim_modul_in($kapali);
        try {
            $st = $pdo->prepare('SELECT COUNT(*) FROM sebo_sync_jobs WHERE yon = ? AND ' . $in . ' AND durum IN (?, ?)');
            $st->execute([SeboYon::GONDERIM, ...$mp, SeboIsDurumu::BELIRSIZ, SeboIsDurumu::CALISIYOR]);
            $kontrol = (int)$st->fetchColumn();
        } catch (PDOException $e) {
            $kontrol = 0;
        }
    }
    return ['hazir' => true, 'acik' => $acik, 'hedef_db' => ($acik || $kontrol > 0) ? $a['hedef_db'] : '', 'bekleyen' => $bekleyen, 'moduller' => $moduller, 'kontrol' => $kontrol,
            'son_is' => sebo_kopru_bekleyen($pdo)['son_is']];
}

/**
 * Ajanın turlar arasındaki ucuz sorusu (ajan 1.16.0 › hizliBak; birkaç saniyede bir): kuyruktaki en yeni iş hangisi? Yalnız okur.
 * @return array{son_is:int}
 */
function sebo_kopru_bekleyen(PDO $pdo): array
{
    if (!sebo_gonderim_hazir($pdo)) return ['son_is' => 0];
    $moduller = sebo_gonderim_acik_moduller(sebo_gonderim_ayar($pdo));
    if (!$moduller) return ['son_is' => 0];
    [$in, $mp] = sebo_gonderim_modul_in($moduller);
    $st = $pdo->prepare('SELECT MAX(id) FROM sebo_sync_jobs WHERE yon = ? AND ' . $in . ' AND durum = ?');
    $st->execute([SeboYon::GONDERIM, ...$mp, SeboIsDurumu::KUYRUKTA]);
    return ['son_is' => (int)$st->fetchColumn()];
}

/** Ajanın son bildirdiği bağlı veritabanı adı (nabız durumu). */
function sebo_gonderim_ajan_db(PDO $pdo): string
{
    try {
        $d = json_decode((string)$pdo->query('SELECT ajan_durum FROM sebo_kopru WHERE id = 1')->fetchColumn(), true);
    } catch (PDOException $e) {
        return '';
    }
    return is_array($d) ? (string)($d['db'] ?? '') : '';
}

/** @return array<string,mixed>|null iş satırı (yalnız gönderim yönü, bilinen gönderim modülleri) */
function sebo_gonderim_is(PDO $pdo, int $isId): ?array
{
    [$in, $mp] = sebo_gonderim_modul_in(array_keys(sebo_gonderim_moduller()));
    $st = $pdo->prepare('SELECT * FROM sebo_sync_jobs WHERE id = ? AND yon = ? AND ' . $in);
    $st->execute([$isId, SeboYon::GONDERIM, ...$mp]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}

/** İş durumunu koşullu geçirir (SeboIsDurumu::GECISLER). @param array<string,mixed> $ek */
function sebo_gonderim_is_durum(PDO $pdo, int $isId, string $kaynak, string $hedef, array $ek = []): bool
{
    if (!sebo_gecis_izinli(SeboIsDurumu::GECISLER, $kaynak, $hedef)) throw new LogicException("İzinsiz iş geçişi: $kaynak → $hedef");
    $set = ['durum = ?', 'guncelleme = ?']; $p = [$hedef, date('Y-m-d H:i:s')];
    foreach ($ek as $k => $v) {
        if (!preg_match('/^[a-z_]{2,30}$/', $k)) throw new LogicException('Geçersiz kolon.');
        $set[] = "$k = ?"; $p[] = $v;
    }
    $p[] = $isId; $p[] = $kaynak;
    $st = $pdo->prepare('UPDATE sebo_sync_jobs SET ' . implode(', ', $set) . ' WHERE id = ? AND durum = ?');
    $st->execute($p);
    return $st->rowCount() === 1;
}

function sebo_gonderim_kisa(string $m): string
{
    return mb_substr(trim(preg_replace('/\s+/u', ' ', $m) ?? ''), 0, 380);
}

/**
 * Ajan iş ister. Kilitler: modülün anahtarı açık + hedef_db ayarlı + ajanın bildirdiği veritabanı adı hedefle aynı + ajan modülü
 * yazabildiğini bildirmiş (`moduller`; bildirmeyen eski ajan yalnız palet fişi alır).
 * Önce bayat (yanıtı kaybolmuş) işleri çözer, sonra belirsiz işleri "kontrol" kipinde, kuyruktakileri "yaz" kipinde verir.
 * Her iş `modul` taşır; ajan yazıcıyı ve karşılaştırmayı ona göre seçer.
 */
function sebo_kopru_gonderim_al(PDO $pdo, array $veri): array
{
    if (!sebo_gonderim_hazir($pdo)) return ['isler' => [], 'neden' => 'kurulum'];
    $ayar = sebo_gonderim_ayar($pdo);
    $acik = sebo_gonderim_acik_moduller($ayar);
    $bilinen = sebo_gonderim_kurulu_moduller($pdo);
    $simdi = time();
    $tarih = static fn(int $t): string => date('Y-m-d H:i:s', $t);
    // 1) Bayat calisiyor (yalnız DB; ANAHTAR KAPALI modülde de — yoksa kapatılınca kayıt 'gonderiliyor'da sonsuza dek kalır):
    //    REF ayrılmadıysa hiçbir şey yazılmamıştır → tekrar_dene; ayrıldıysa sonuç bilinmiyor → belirsiz. İş + kayıt TEK transaction.
    [$inB, $mpB] = sebo_gonderim_modul_in($bilinen);
    $st = $pdo->prepare('SELECT * FROM sebo_sync_jobs WHERE yon = ? AND ' . $inB . ' AND durum = ? AND kilit_zamani < ?');
    $st->execute([SeboYon::GONDERIM, ...$mpB, SeboIsDurumu::CALISIYOR, $tarih($simdi - SEBO_GONDERIM_KILIT_SN)]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $j) {
        if ($j['sebo_ref'] === null || $j['sebo_ref'] === '') {
            $hedef = sebo_hata_is_durumu(true, (int)$j['deneme']);
            $pdo->beginTransaction();
            try {
                if (sebo_gonderim_is_durum($pdo, (int)$j['id'], SeboIsDurumu::CALISIYOR, $hedef, ['hata_kategori' => 'zaman_asimi', 'hata_ozet' => 'Ajan yanıtı gelmedi (REF ayrılmadan).'])) {
                    sebo_gonderim_durum_yaz($pdo, (int)$j['yerel_id'], [SeboKayitDurumu::GONDERILIYOR, SeboKayitDurumu::GONDERIM_HATASI],
                        ['son_mesaj' => 'Ajan yanıtı gelmedi; ' . ($hedef === SeboIsDurumu::TEKRAR_DENE ? 'yeniden denenecek.' : 'deneme sınırı doldu.')], (string)$j['modul']);
                }
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }
            if ($j['modul'] === 'palet_duzelt') sebo_pdz_birak($pdo, (int)$j['yerel_id']);
        } else {
            sebo_gonderim_is_durum($pdo, (int)$j['id'], SeboIsDurumu::CALISIYOR, SeboIsDurumu::BELIRSIZ, ['hata_kategori' => 'zaman_asimi', 'hata_ozet' => 'Ajan yanıtı gelmedi; REF ' . $j['sebo_ref'] . ' SEBO\'da aranacak.']);
        }
    }
    $ajanDb = (string)($veri['db'] ?? '');
    if (!sebo_gonderim_db_ayni($ajanDb, $ayar['hedef_db']) || !sebo_gonderim_db_ayni(sebo_gonderim_ajan_db($pdo), $ayar['hedef_db'])) {
        return ['isler' => [], 'neden' => $acik ? 'hedef_db' : 'kapali', 'hedef_db' => $ayar['hedef_db']];
    }
    if (sebo_gonderim_ajan_eski($pdo)) return ['isler' => [], 'neden' => $acik ? 'ajan_eski' : 'kapali'];
    $istenen = is_array($veri['moduller'] ?? null) ? array_values(array_filter($veri['moduller'], 'is_string')) : [SEBO_GONDERIM_MODUL];
    // Kontrol (belirsiz; SEBO'ya YAZMAZ) anahtar kapalı modülde de yapılır; yeni yazma yalnız anahtarı açık modülde.
    $kontrolModul = array_values(array_intersect($bilinen, $istenen));
    $moduller = array_values(array_intersect($acik, $kontrolModul));
    if ($kontrolModul === []) return ['isler' => [], 'neden' => $acik ? 'modul' : 'kapali'];
    $isler = [];
    $yukGetir = static function (string $modul, int $fisId) use ($pdo): ?array {
        $s = $pdo->prepare('SELECT gonderim_yuku FROM ' . sebo_gonderim_modul($modul)['tablo'] . ' WHERE id = ?');
        $s->execute([$fisId]);
        $y = json_decode((string)$s->fetchColumn(), true);
        return is_array($y) ? $y : null;
    };
    // 2) Belirsiz: yalnız kontrol (SEBO'da REF aranır; yeniden YAZILMAZ).
    [$inK, $mpK] = sebo_gonderim_modul_in($kontrolModul);
    $st = $pdo->prepare('SELECT * FROM sebo_sync_jobs WHERE yon = ? AND ' . $inK . ' AND durum = ? ORDER BY id LIMIT ' . SEBO_GONDERIM_IS_AZAMI);
    $st->execute([SeboYon::GONDERIM, ...$mpK, SeboIsDurumu::BELIRSIZ]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $j) {
        $yuk = $yukGetir((string)$j['modul'], (int)$j['yerel_id']);
        if ($yuk === null) {
            // Yükü/kaydı olmayan belirsiz iş her turda yeniden verilemez (sonsuz 'gonderiliyor'): kalıcı hata + kayıt incelemeye.
            $pdo->beginTransaction();
            try {
                if (sebo_gonderim_is_durum($pdo, (int)$j['id'], SeboIsDurumu::BELIRSIZ, SeboIsDurumu::KALICI_HATA, ['hata_kategori' => 'veri', 'hata_ozet' => 'Belirsiz iş: yük bulunamadı; REF ' . $j['sebo_ref'] . ' SEBO\'da elle kontrol edilmeli.'])) {
                    sebo_gonderim_durum_yaz($pdo, (int)$j['yerel_id'], [SeboKayitDurumu::GONDERILIYOR, SeboKayitDurumu::INCELEME_GEREKLI],
                        ['son_mesaj' => 'Sonuç bilinmiyor ve gönderilen yük bulunamadı: SEBO\'da REF ' . $j['sebo_ref'] . ' elle kontrol edilmeli.'], (string)$j['modul']);
                }
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }
            continue;
        }
        $isler[] = ['is_id' => (int)$j['id'], 'modul' => (string)$j['modul'], 'idempotency' => (string)$j['idempotency'], 'mod' => 'kontrol',
                    'sebo_ref' => (int)$j['sebo_ref'], 'sebo_belge_no' => $j['sebo_belge_no'] !== null ? (int)$j['sebo_belge_no'] : null, 'yuk' => $yuk];
    }
    // 3) Kuyruktaki / bekleme süresi dolmuş tekrar_dene işleri: calisiyor + fiş gonderiliyor.
    $kalan = SEBO_GONDERIM_IS_AZAMI - count($isler);
    if ($kalan > 0 && $moduller !== []) {
        [$in, $mp] = sebo_gonderim_modul_in($moduller);
        // Yeni (kuyrukta) işler bekleme süresindeki tekrar_dene işlerinin ARKASINDA kalmasın (aç kalma): önce kuyrukta.
        $st = $pdo->prepare('SELECT * FROM sebo_sync_jobs WHERE yon = ? AND ' . $in . ' AND durum IN (?, ?) ORDER BY CASE WHEN durum = ? THEN 0 ELSE 1 END, id LIMIT 50');
        $st->execute([SeboYon::GONDERIM, ...$mp, SeboIsDurumu::KUYRUKTA, SeboIsDurumu::TEKRAR_DENE, SeboIsDurumu::KUYRUKTA]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $j) {
            if ($kalan <= 0) break;
            if ($j['durum'] === SeboIsDurumu::TEKRAR_DENE && strtotime((string)$j['guncelleme']) > $simdi - SEBO_GONDERIM_TEKRAR_SN * max(1, (int)$j['deneme'])) continue;
            $modul = (string)$j['modul'];
            $yuk = $yukGetir($modul, (int)$j['yerel_id']);
            if ($modul === 'kasa' && ($ka = sebo_kasa_gereken_ajan($yuk)) !== '' && sebo_gonderim_ajan_eski($pdo, $ka)) continue;
            if (in_array($modul, ['stok_giris', 'transfer'], true) && ($yuk['islem'] ?? '') === 'duzelt' && sebo_gonderim_ajan_eski($pdo, SEBO_STOK_FIS_DUZELT_AJAN)) continue;   // eski köprü düzeltmeyi bilmez: iş yenisini bekler
            if ($modul === 'ihracat_fatura' && ($yuk['islem'] ?? '') === 'duzelt' && sebo_gonderim_ajan_eski($pdo, SEBO_FATURA_DUZELT_AJAN)) continue;
            if (sebo_yuk_fissiz_mi($yuk) && sebo_gonderim_ajan_eski($pdo, SEBO_FISSIZ_AJAN)) continue;   // eski köprü palet fişsiz satırı yazamaz
            if ($modul === 'palet_duzelt' && ($yuk['islem'] ?? '') === 'sil' && sebo_gonderim_ajan_eski($pdo, defined('SEBO_PDZ_SIL_AJAN') ? SEBO_PDZ_SIL_AJAN : '1.33.0')) continue;   // v755: eski köprü palet silmeyi bilmez
            $pdo->beginTransaction();
            try {
                if ($yuk === null) {
                    sebo_gonderim_is_durum($pdo, (int)$j['id'], (string)$j['durum'], SeboIsDurumu::CALISIYOR);
                    sebo_gonderim_is_durum($pdo, (int)$j['id'], SeboIsDurumu::CALISIYOR, SeboIsDurumu::KALICI_HATA, ['hata_kategori' => 'veri', 'hata_ozet' => 'Fiş ya da yükü bulunamadı.']);
                    $pdo->commit();
                    continue;
                }
                $alindi = sebo_gonderim_is_durum($pdo, (int)$j['id'], (string)$j['durum'], SeboIsDurumu::CALISIYOR,
                    ['deneme' => (int)$j['deneme'] + 1, 'kilit_sahibi' => 'ajan', 'kilit_zamani' => $tarih($simdi), 'sebo_ref' => null, 'sebo_belge_no' => null]);
                if (!$alindi) { $pdo->rollBack(); continue; }
                $fd = (string)(sebo_gonderim_kayit_satir($pdo, $modul, (int)$j['yerel_id'])['durum'] ?? '');
                $yol = $fd === SeboKayitDurumu::GONDERIM_HATASI
                    ? [SeboKayitDurumu::GONDERIM_HATASI, SeboKayitDurumu::GONDERIM_BEKLIYOR, SeboKayitDurumu::GONDERILIYOR]
                    : [SeboKayitDurumu::GONDERIM_BEKLIYOR, SeboKayitDurumu::GONDERILIYOR];
                if (!in_array($fd, [SeboKayitDurumu::GONDERIM_HATASI, SeboKayitDurumu::GONDERIM_BEKLIYOR], true) || !sebo_gonderim_durum_yaz($pdo, (int)$j['yerel_id'], $yol, ['sebo_ref' => null], $modul)) {
                    $pdo->rollBack();   // fiş beklenmeyen durumda: işi verme
                    continue;
                }
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }
            $isler[] = ['is_id' => (int)$j['id'], 'modul' => $modul, 'idempotency' => (string)$j['idempotency'], 'mod' => 'yaz', 'sebo_ref' => null, 'sebo_belge_no' => null, 'yuk' => $yuk];
            $kalan--;
        }
    }
    return ['isler' => $isler, 'neden' => $isler || $moduller ? '' : ($acik ? 'modul' : 'kapali')];
}

/** @return array<string,mixed> doğrulanmış iş (kimlik + idempotency eşleşmeli) */
function sebo_gonderim_is_dogrula(PDO $pdo, array $veri): array
{
    $isId = (int)($veri['is_id'] ?? 0);
    $j = $isId > 0 ? sebo_gonderim_is($pdo, $isId) : null;
    if ($j === null || !hash_equals((string)$j['idempotency'], (string)($veri['idempotency'] ?? ''))) throw new InvalidArgumentException('İş bulunamadı ya da idempotency anahtarı uyuşmuyor.');
    return $j;
}

/** Ajan REF'i ve belge no'yu commit'ten ÖNCE bildirir (kayıp yanıtta REF ile aranabilsin). */
function sebo_kopru_gonderim_rezerv(PDO $pdo, array $veri): array
{
    $j = sebo_gonderim_is_dogrula($pdo, $veri);
    $ref = (int)($veri['sebo_ref'] ?? 0);
    $bn = (int)($veri['belge_no'] ?? 0);
    if ($ref <= 0 || $bn <= 0 || $bn > SEBO_YAZMA_SINIR['belge_no_azami']) throw new InvalidArgumentException('REF / belge no geçersiz.');
    if ($j['durum'] !== SeboIsDurumu::CALISIYOR || ($j['sebo_ref'] !== null && $j['sebo_ref'] !== '')) throw new InvalidArgumentException('İş rezerv beklemiyor (durum: ' . $j['durum'] . ').');
    $st = $pdo->prepare('UPDATE sebo_sync_jobs SET sebo_ref = ?, sebo_belge_no = ?, kilit_zamani = ?, guncelleme = ? WHERE id = ? AND durum = ? AND sebo_ref IS NULL');
    $simdi = date('Y-m-d H:i:s');
    $st->execute([(string)$ref, (string)$bn, $simdi, $simdi, (int)$j['id'], SeboIsDurumu::CALISIYOR]);
    if ($st->rowCount() !== 1) throw new InvalidArgumentException('İş bu arada değişti.');
    $pdo->prepare('UPDATE ' . sebo_gonderim_modul((string)$j['modul'])['tablo'] . ' SET sebo_ref = ?, sebo_belge_no = ? WHERE id = ? AND durum = ?')->execute([$ref, $bn, (int)$j['yerel_id'], SeboKayitDurumu::GONDERILIYOR]);
    if ($j['modul'] === SEBO_GONDERIM_MODUL) sebo_py_rezerv($pdo, (int)$j['yerel_id'], $ref, $bn);   // v706
    if ($j['modul'] === SEBO_GONDERIM_MODUL_YUKLEME) sebo_yn_rezerv($pdo, (int)$j['yerel_id'], $ref);   // v708
    if ($j['modul'] === 'cek') { require_once __DIR__ . '/sebo_cek.php'; sebo_ck_rezerv($pdo, (int)$j['yerel_id'], $ref, $bn); }   // v725
    if (isset(SEBO_STOK_FIS[$j['modul']])) sebo_sg_rezerv($pdo, (string)$j['modul'], (int)$j['yerel_id'], $ref, $bn);   // v712
    return ['kabul' => true];
}

/**
 * Ajanın sonuç bildirimi. sonuc: yazildi (commit + tekrar okuma; farklar boşsa eşit) · hata (geri alındı; yazılmadı) ·
 * belirsiz (commit sonucu bilinmiyor) · yok (kontrol: REF SEBO'da yok → yazılmamış).
 */
function sebo_kopru_gonderim_sonuc(PDO $pdo, array $veri): array
{
    $j = sebo_gonderim_is_dogrula($pdo, $veri);
    $isId = (int)$j['id'];
    $fisId = (int)$j['yerel_id'];
    $modul = (string)$j['modul'];
    $sonuc = (string)($veri['sonuc'] ?? '');
    $simdi = date('Y-m-d H:i:s');
    $mesaj = sebo_gonderim_kisa((string)($veri['mesaj'] ?? ''));
    $farklar = array_values(array_filter(array_map(static fn($f): string => sebo_gonderim_kisa((string)$f), is_array($veri['farklar'] ?? null) ? array_slice($veri['farklar'], 0, 20) : []), 'strlen'));
    $durum = (string)$j['durum'];
    $pdo->beginTransaction();
    try {
        switch ($sonuc) {
            case 'yazildi':
                $ref = (int)($veri['sebo_ref'] ?? 0);
                $bn = (int)($veri['belge_no'] ?? 0);
                if ($ref <= 0 || ($j['sebo_ref'] !== null && $j['sebo_ref'] !== '' && (int)$j['sebo_ref'] !== $ref)) throw new InvalidArgumentException('REF rezervle uyuşmuyor.');
                if (!in_array($durum, [SeboIsDurumu::CALISIYOR, SeboIsDurumu::BELIRSIZ], true)) throw new InvalidArgumentException('İş sonuç beklemiyor (durum: ' . $durum . ').');
                sebo_gonderim_is_durum($pdo, $isId, $durum, SeboIsDurumu::BASARILI, ['sebo_ref' => (string)$ref, 'sebo_belge_no' => $bn > 0 ? (string)$bn : $j['sebo_belge_no'],
                    'hata_kategori' => $farklar ? 'fark' : null, 'hata_ozet' => $farklar ? mb_substr(implode(' · ', $farklar), 0, 400) : null]);
                $hedef = $farklar ? SeboKayitDurumu::INCELEME_GEREKLI : SeboKayitDurumu::ESITLENDI;
                $ek = ['sebo_ref' => $ref, 'sebo_belge_no' => $bn > 0 ? $bn : ($j['sebo_belge_no'] !== null ? (int)$j['sebo_belge_no'] : null),
                       'son_mesaj' => $farklar ? mb_substr('SEBO\'ya yazıldı ama tekrar okumada fark var: ' . implode(' · ', $farklar), 0, 400) : 'SEBO\'ya yazıldı ve tekrar okuma eşit.'];
                if (!$farklar) $ek['esitlenme_zamani'] = $simdi;
                if (!sebo_gonderim_durum_yaz($pdo, $fisId, [SeboKayitDurumu::GONDERILIYOR, SeboKayitDurumu::DOGRULANIYOR, $hedef], $ek, $modul)) throw new InvalidArgumentException('Fiş beklenen durumda değil.');
                if (isset(SEBO_DUZELTME_TANIM[$modul])) sebo_duzeltme_aynaya_isle($pdo, $modul, $fisId);
                break;
            case 'hata':
                if ($durum !== SeboIsDurumu::CALISIYOR) throw new InvalidArgumentException('İş hata beklemiyor (durum: ' . $durum . ').');
                $kat = preg_match('/^[a-z_]{1,16}$/', (string)($veri['kategori'] ?? '')) ? (string)$veri['kategori'] : 'bilinmeyen';
                $hedefIs = sebo_hata_is_durumu(!empty($veri['yeniden']), (int)$j['deneme']);
                sebo_gonderim_is_durum($pdo, $isId, $durum, $hedefIs, ['sebo_ref' => null, 'sebo_belge_no' => null, 'hata_kategori' => $kat, 'hata_ozet' => $mesaj]);
                if (!sebo_gonderim_durum_yaz($pdo, $fisId, [SeboKayitDurumu::GONDERILIYOR, SeboKayitDurumu::GONDERIM_HATASI], ['sebo_ref' => null, 'sebo_belge_no' => null,
                    'son_mesaj' => mb_substr('SEBO\'ya yazılamadı (geri alındı' . ($hedefIs === SeboIsDurumu::TEKRAR_DENE ? '; yeniden denenecek' : '') . '): ' . $mesaj, 0, 400)], $modul)) {
                    throw new InvalidArgumentException('Fiş beklenen durumda değil.');
                }
                break;
            case 'belirsiz':
                if ($durum !== SeboIsDurumu::CALISIYOR) throw new InvalidArgumentException('İş belirsiz beklemiyor (durum: ' . $durum . ').');
                if ($j['sebo_ref'] === null || $j['sebo_ref'] === '') throw new InvalidArgumentException('REF ayrılmadan belirsiz olamaz.');
                sebo_gonderim_is_durum($pdo, $isId, $durum, SeboIsDurumu::BELIRSIZ, ['hata_kategori' => 'belirsiz', 'hata_ozet' => $mesaj]);
                $pdo->prepare('UPDATE ' . sebo_gonderim_modul($modul)['tablo'] . ' SET son_mesaj = ? WHERE id = ?')->execute(['Commit sonucu bilinmiyor; REF ' . $j['sebo_ref'] . ' SEBO\'da aranıyor (yeniden yazılmaz).', $fisId]);
                break;
            case 'yok':
                if ($durum !== SeboIsDurumu::BELIRSIZ) throw new InvalidArgumentException('İş kontrol beklemiyor (durum: ' . $durum . ').');
                sebo_gonderim_is_durum($pdo, $isId, $durum, SeboIsDurumu::KALICI_HATA, ['hata_kategori' => 'yazilmadi', 'hata_ozet' => 'REF ' . $j['sebo_ref'] . ' SEBO\'da yok (yazılmamış).']);
                if (!sebo_gonderim_durum_yaz($pdo, $fisId, [SeboKayitDurumu::GONDERILIYOR, SeboKayitDurumu::GONDERIM_HATASI], ['sebo_ref' => null, 'sebo_belge_no' => null,
                    'son_mesaj' => 'Kontrol: kayıt SEBO\'ya yazılmamış (REF ' . $j['sebo_ref'] . ' yok). Yeniden gönderebilirsiniz.'], $modul)) {
                    throw new InvalidArgumentException('Fiş beklenen durumda değil.');
                }
                break;
            default:
                throw new InvalidArgumentException('Bilinmeyen sonuç.');
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    if ($modul === 'palet_duzelt') sebo_pdz_birak($pdo, $fisId);
    if (sebo_kart_modul_tur($modul) !== null) sebo_kart_sonuc($pdo, $modul, $fisId);   // v710
    if ($modul === SEBO_GONDERIM_MODUL) sebo_py_sonuc($pdo, $fisId);   // v706
    if ($modul === SEBO_GONDERIM_MODUL_YUKLEME) sebo_yn_sonuc($pdo, $fisId);   // v708
    if ($modul === 'ihracat_fatura') { require_once __DIR__ . '/sebo_fatura_yaz.php'; sfy_sonuc($pdo, $fisId); }
    if ($modul === 'cek') { require_once __DIR__ . '/sebo_cek.php'; sebo_ck_sonuc($pdo, $fisId); }   // v725
    if (isset(SEBO_STOK_FIS[$modul])) sebo_sg_sonuc($pdo, $modul, $fisId);   // v712
    if (function_exists('audit_log_event')) {
        audit_log_event('sebo_sonuc', sebo_gonderim_modul($modul)['audit'], $fisId, ['is_durum' => $durum], ['sonuc' => $sonuc, 'is_id' => $isId, 'sebo_ref' => $veri['sebo_ref'] ?? $j['sebo_ref'], 'fark_say' => count($farklar)]);
    }
    return ['kabul' => true];
}

// ---------------------------------------------------------------------------
// Ekran yardımcıları
// ---------------------------------------------------------------------------

function sebo_gonderim_durum_etiket(string $d): string
{
    return [
        SeboKayitDurumu::YEREL_TASLAK => 'Taslak', SeboKayitDurumu::GONDERIM_BEKLIYOR => 'Kuyrukta', SeboKayitDurumu::GONDERILIYOR => 'Gönderiliyor',
        SeboKayitDurumu::DOGRULANIYOR => 'Doğrulanıyor', SeboKayitDurumu::ESITLENDI => 'SEBO\'da (eşit)', SeboKayitDurumu::INCELEME_GEREKLI => 'İnceleme gerekli',
        SeboKayitDurumu::CAKISMA => 'Çakışma', SeboKayitDurumu::GONDERIM_HATASI => 'Gönderim hatası', SeboKayitDurumu::SEBO_SILINDI => 'SEBO\'da silindi',
    ][$d] ?? $d;
}

/** Liste (en yeniden). @return list<array<string,mixed>> */
function sebo_gonderim_liste(PDO $pdo, string $durum = ''): array
{
    $w = ''; $p = [];
    if ($durum !== '' && isset(SeboKayitDurumu::GECISLER[$durum])) { $w = ' WHERE f.durum = ?'; $p[] = $durum; }
    $st = $pdo->prepare('SELECT f.*, (SELECT COUNT(*) FROM sebo_gonderim_satirlari s WHERE s.fis_id = f.id) AS satir_say,'
        . ' (SELECT SUM(s.safi) FROM sebo_gonderim_satirlari s WHERE s.fis_id = f.id) AS safi_top,'
        . ' (SELECT SUM(s.adet) FROM sebo_gonderim_satirlari s WHERE s.fis_id = f.id) AS adet_top'
        . ' FROM sebo_gonderim_fisleri f' . $w . ' ORDER BY f.id DESC LIMIT ' . SEBO_GONDERIM_LISTE_AZAMI);
    $st->execute($p);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** İş satırı (fişin son işi) — ekranda deneme sayısı ve hata özeti için. */
function sebo_gonderim_son_is(PDO $pdo, ?int $isId): ?array
{
    return $isId ? sebo_gonderim_is($pdo, $isId) : null;
}

/** Kasa işi 1.29.0 ister mi (düzeltme ya da virman)? Eski köprüye verilmez, yenisini bekler. */
function sebo_kasa_yeni_ajan_ister(mixed $yuk): bool
{
    return is_array($yuk) && (($yuk['islem'] ?? '') === 'duzelt' || (int)($yuk['fis']['virman_kasa_ref'] ?? $yuk['virman_kasa_ref'] ?? 0) > 0);
}

/** Kasa işinin gerektirdiği en düşük köprü sürümü (boş = temel kasa sürümü). */
function sebo_kasa_gereken_ajan(mixed $yuk): string
{
    if (!is_array($yuk)) return '';
    $islem = (string)($yuk['islem'] ?? '');
    if ($islem === 'sil') return SEBO_KASA_EK_AJAN;
    $ozel = trim((string)($yuk['fis']['ozel_kodu'] ?? ''));
    $eskiOzel = trim((string)($yuk['eski']['fis']['ozel_kodu'] ?? ''));
    if ($ozel !== '' || $eskiOzel !== '') return SEBO_KASA_EK_AJAN;
    if ($islem === 'ekle' && (int)($yuk['fis']['belge_ref'] ?? 0) > 0) return SEBO_KASA_EK_AJAN;
    if (sebo_kasa_yeni_ajan_ister($yuk)) return SEBO_KASA_AJAN;
    return '';
}
