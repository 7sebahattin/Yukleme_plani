<?php
// =========================================================
// config/sebo_senkron.php — SEBO ↔ Yukleme_plani senkron YÖNLERİ ve DURUM MODELİ (Faz 0: yalnız sözleşme)
//
// İki yön birbirinden AYRIDIR ve ayrı kodla yürür:
//   SeboYon::ICE_ALMA  SEBO Firebird → Yukleme_plani MySQL   (okuma; config/sebo_firebird.php adaptörü)
//   SeboYon::GONDERIM  Yukleme_plani MySQL → SEBO Firebird   (yalnız yetkili, açık "SEBO'ya gönder" eylemi; kuyruk)
//
// Faz 0'da:
// - MySQL'e yazan / tablo kuran kod YOK (taslak şema: docs/SEBO_FAZ0_TEKNIK.md; uygulanması açık GO ister).
// - Gönderim kanalının TEK gerçeklemesi SeboGonderimKapali'dır: her çağrıda reddeder; Firebird'e bağlanmaz.
// - Durum geçiş tabloları saf fonksiyonlardır; ileride kuyruk/işçi bunlardan başka geçiş yazmaz.
// Test: php scripts/sebo_adaptor_smoke.php
// =========================================================
declare(strict_types=1);

final class SeboYon
{
    public const ICE_ALMA = 'sebo_to_mysql';
    public const GONDERIM = 'mysql_to_sebo';
    public const HEPSI = [self::ICE_ALMA, self::GONDERIM];
}

/**
 * Yerel kaydın SEBO ile eşleşme durumu (ör. ileride loading_pallets satırı başına `sebo_sync_status`).
 *  yerel_taslak          Yalnız Yukleme_plani'nda; SEBO'ya hiç gönderilmedi. Otomatik gönderilmez.
 *  gonderim_bekliyor     Yetkili kullanıcı "SEBO'ya gönder" dedi; iş kuyrukta.
 *  gonderiliyor          İşçi Firebird transaction'ını açtı (bu sırada yerel düzenleme kilitli).
 *  dogrulaniyor          Commit edildi; SEBO REF/belge no alındı, tekrar okuma bekleniyor.
 *  esitlendi             SEBO'dan tekrar okunan kayıt yerel görünümle aynı (ya da SEBO kaynaklı içe alındı).
 *  inceleme_gerekli      Tekrar okuma farklı çıktı / gönderim sonucu belirsiz; insan bakar.
 *  cakisma               Yerel bekleyen değişiklik varken SEBO tarafı değişti; otomatik ezme/birleştirme YOK.
 *  gonderim_hatasi       Gönderim başarısız (Firebird geri aldı); yerel veri durur, yeniden gönderilebilir.
 *  sebo_silindi          İçe almada SEBO kaydı bulunamadı; yerelde gizlenmez, işaretlenir (çift yönlü silme YOK).
 */
final class SeboKayitDurumu
{
    public const YEREL_TASLAK      = 'yerel_taslak';
    public const GONDERIM_BEKLIYOR = 'gonderim_bekliyor';
    public const GONDERILIYOR      = 'gonderiliyor';
    public const DOGRULANIYOR      = 'dogrulaniyor';
    public const ESITLENDI         = 'esitlendi';
    public const INCELEME_GEREKLI  = 'inceleme_gerekli';
    public const CAKISMA           = 'cakisma';
    public const GONDERIM_HATASI   = 'gonderim_hatasi';
    public const SEBO_SILINDI      = 'sebo_silindi';

    /** İzinli geçişler (kaynak → hedefler). Listede olmayan geçiş REDDEDİLİR. */
    public const GECISLER = [
        self::YEREL_TASLAK      => [self::GONDERIM_BEKLIYOR],
        self::GONDERIM_BEKLIYOR => [self::GONDERILIYOR, self::YEREL_TASLAK, self::CAKISMA],
        self::GONDERILIYOR      => [self::DOGRULANIYOR, self::GONDERIM_HATASI, self::INCELEME_GEREKLI],
        self::DOGRULANIYOR      => [self::ESITLENDI, self::INCELEME_GEREKLI],
        self::GONDERIM_HATASI   => [self::GONDERIM_BEKLIYOR, self::YEREL_TASLAK, self::CAKISMA],
        self::ESITLENDI         => [self::ESITLENDI, self::CAKISMA, self::INCELEME_GEREKLI, self::SEBO_SILINDI],
        self::INCELEME_GEREKLI  => [self::ESITLENDI, self::YEREL_TASLAK],
        self::CAKISMA           => [self::ESITLENDI, self::YEREL_TASLAK],
        self::SEBO_SILINDI      => [self::ESITLENDI, self::INCELEME_GEREKLI],
    ];

    /** Yalnız bu durumlarda SEBO'ya gönderim isteği oluşturulabilir. */
    public const GONDERILEBILIR = [self::YEREL_TASLAK, self::GONDERIM_HATASI];

    /** İçe alma (SEBO → MySQL) yerel kaydı yalnız bu durumlarda SEBO görünümüyle güncelleyebilir. */
    public const ICE_ALMA_GUNCELLEYEBILIR = [self::ESITLENDI, self::SEBO_SILINDI, self::INCELEME_GEREKLI];
}

/**
 * Gönderim/içe alma işi durumu (ileride `sebo_sync_jobs.durum`).
 *  kuyrukta       oluşturuldu, işçi almadı
 *  calisiyor      işçi kilitledi (kilit sahibi + zaman)
 *  basarili       commit + tekrar okuma tamam
 *  tekrar_dene    geçici hata (bağlantı/kilit); deneme sayısı < üst sınır
 *  belirsiz       commit isteği gitti ama yanıt gelmedi → idempotency anahtarıyla SEBO'da ARANIR, körlemesine yeniden YAZILMAZ
 *  kalici_hata    kalıcı hata (eşleme yok, yetki, şema) ya da deneme sınırı doldu
 *  iptal          yetkili kullanıcı iptal etti (yalnız kuyrukta/tekrar_dene iken)
 */
final class SeboIsDurumu
{
    public const KUYRUKTA    = 'kuyrukta';
    public const CALISIYOR   = 'calisiyor';
    public const BASARILI    = 'basarili';
    public const TEKRAR_DENE = 'tekrar_dene';
    public const BELIRSIZ    = 'belirsiz';
    public const KALICI_HATA = 'kalici_hata';
    public const IPTAL       = 'iptal';

    public const GECISLER = [
        self::KUYRUKTA    => [self::CALISIYOR, self::IPTAL],
        self::CALISIYOR   => [self::BASARILI, self::TEKRAR_DENE, self::BELIRSIZ, self::KALICI_HATA],
        self::TEKRAR_DENE => [self::CALISIYOR, self::KALICI_HATA, self::IPTAL],
        self::BELIRSIZ    => [self::BASARILI, self::KALICI_HATA],   // yalnız SEBO'da arama sonucuyla çözülür
        self::BASARILI    => [],
        self::KALICI_HATA => [],
        self::IPTAL       => [],
    ];

    /** Varsayılan deneme üst sınırı (geçici hatalar için). */
    public const AZAMI_DENEME = 5;
}

/** $gecisler tablosuna göre $kaynak → $hedef geçişi izinli mi? */
function sebo_gecis_izinli(array $gecisler, string $kaynak, string $hedef): bool
{
    return isset($gecisler[$kaynak]) && in_array($hedef, $gecisler[$kaynak], true);
}

/**
 * SeboHata::$yenidenDenenebilir + deneme sayısından iş durumunu türetir.
 * Geçici + deneme hakkı varsa tekrar_dene; aksi kalici_hata. Commit sonrası yanıtsızlık çağıran tarafından BELIRSIZ işaretlenir.
 */
function sebo_hata_is_durumu(bool $yenidenDenenebilir, int $denemeSayisi): string
{
    if ($yenidenDenenebilir && $denemeSayisi < SeboIsDurumu::AZAMI_DENEME) return SeboIsDurumu::TEKRAR_DENE;
    return SeboIsDurumu::KALICI_HATA;
}

/**
 * Gönderim için idempotency anahtarı: modül + yerel kayıt id + gönderilen içeriğin özeti.
 * Aynı içerik iki kez kuyruğa girerse aynı anahtar çıkar (ikinci SEBO belgesi oluşmaz; ileride UNIQUE).
 * İçerik değişirse anahtar değişir ama yerel kayıt GONDERILEBILIR durumda değilse yeni iş açılmaz.
 * @param array<string,mixed> $icerik
 */
function sebo_idempotency_anahtari(string $modul, int $yerelId, array $icerik): string
{
    if (!preg_match('/^[a-z][a-z0-9_]{1,30}$/', $modul) || $yerelId <= 0) {
        throw new InvalidArgumentException('Geçersiz modül / yerel id.');
    }
    $normal = static function (mixed $v) use (&$normal): mixed {
        if (is_array($v)) { ksort($v); return array_map($normal, $v); }
        return is_float($v) ? rtrim(rtrim(sprintf('%.6F', $v), '0'), '.') : $v;
    };
    $ozet = hash('sha256', json_encode($normal($icerik), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    return $modul . ':' . $yerelId . ':' . substr($ozet, 0, 32);
}

// ---------------------------------------------------------------------------
// Gönderim yönü (MySQL → SEBO) — Faz 0: YALNIZ ARAYÜZ, gerçekleme KAPALI
// ---------------------------------------------------------------------------

/** Faz 3'te kontrollü çevirici bunu gerçekleyecek (tek Firebird transaction, SEBO numaralama, tekrar okuma). */
interface SeboGonderimKanali
{
    /**
     * @param array{modul:string,yerel_id:int,idempotency:string,kullanici_id:int,icerik:array} $is
     * @return array{sebo_ref:string,sebo_belge_no:string}
     */
    public function gonder(array $is): array;
}

final class SeboGonderimKapali implements SeboGonderimKanali
{
    public function gonder(array $is): array
    {
        throw new LogicException('SEBO gönderimi kapalı (Faz 0): Firebird\'e yazma yolu yok; açılması Faz 3 ve açık GO ister.');
    }
}

/** Uygulamanın kullanacağı tek gönderim kanalı fabrikası. Faz 0'da her zaman KAPALI. */
function sebo_gonderim_kanali(): SeboGonderimKanali
{
    return new SeboGonderimKapali();
}

// ---------------------------------------------------------------------------
// Köprü ajanı ↔ site imza sözleşmesi (Faz 1). Ajan (tools/sebo_kopru) ve site ucu (sebo_kopru.php) AYNI fonksiyonu kullanır.
// İmza = HMAC-SHA256(paylaşılan anahtar, "sebo-kopru-v1\n<unix zaman>\n<sayaç>\n<sha256(gövde)>").
// Site: |şimdi − zaman| ≤ SEBO_KOPRU_ZAMAN_PENCERE ve sayaç kesin ARTAN (yeniden oynatma reddedilir). Anahtar ağdan GEÇMEZ.
// ---------------------------------------------------------------------------

const SEBO_KOPRU_ZAMAN_PENCERE = 300;

function sebo_kopru_imza(#[\SensitiveParameter] string $anahtar, int $zaman, int $sayac, string $govde): string
{
    return hash_hmac('sha256', "sebo-kopru-v1\n" . $zaman . "\n" . $sayac . "\n" . hash('sha256', $govde), $anahtar);
}
