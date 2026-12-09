<?php
// =============================================================================
// api_beyan_bildirim.php — Beyan → Hal Kayıt (HKS) bildirim köprüsü (JSON)
// Sprint Beyan-Bildirim-01
// =============================================================================
// İKİ EYLEM:
//   action=hazirla        → modalin ihtiyacı olan her şey (önizleme + katalog
//                           listeleri + öğrenilmiş eşlemeler + eksik alanlar)
//   action=taslak_olustur → doğrulayıp HKS TASLAĞI yazar ve bağ kaydını açar
//
// TASARIM KARARLARI — değiştirmeden önce okuyun:
//  • BU UÇ HKS'E HİÇBİR ŞEY GÖNDERMEZ. BildirimKaydet geri alınamaz ve rüsum
//    doğurur; gönderim kararı yalnız Hal Kayıt ekranında, oradaki atomik
//    mükerrer-gönderim koruması ile verilir. Buradan yalnız TASLAK açılır.
//  • Canlı SOAP çağrısı YAPILMAZ. Katalog listeleri hks_kv'deki `listeler_cache`
//    önbelleğinden okunur → modal anında açılır. Önbellek boşsa özellik
//    fail-closed davranır ve kullanıcıyı "Listeleri Güncelle"ye yönlendirir.
//  • Taslak PLAN TASLAĞI olarak yazılır (künye YOK, planKg VAR): künyeler
//    gönderim anında canlı stoktan çözülür (halkayit/api.php hks_plan_kunye_coz).
//    Beyan ekranında künye seçtirmek 300 sn'lik SOAP turları demekti.
//  • v644 KALEMLİ BEYAN: bir beyanda ≥2 ürün (kalem) varsa (config/beyan_kalem.php) HER KALEM için AYRI
//    taslak + bağ (beyan_hks_bildirim.kalem_id) açılır; AYNI PLAKA ile bile. Mükerrer koruması kalem
//    başına (aynı kalem için ikinci aktif bağ 409). `kalem_id` kolonu kurulu değilse kalemli beyan için
//    bildirim KAPALI (fail-closed, açıklayıcı hata) — kalemsiz/tek kalemli beyan eskisi gibi çalışır.
//  • v498: BİRİM FİYAT burada girilmez/önerilmez. Taslak fiyatsız yazılır
//    (ortak.fiyatBekliyor=true); fiyat Hal Kayıt'ta GÖNDERİM anında girilir
//    (halkayit/api.php taslak_fiyat_yaz). Fiyatsız taslak gönderilemez (fail-closed).
// =============================================================================
declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/halkayit/taslak_lib.php';   // TEK yazma yolu + doğrulama

header('Content-Type: application/json; charset=utf-8');

// Toplu işlemde tek istekte işlenecek üst sınır. HKS'in kendi 100 bildirim
// sınırıyla ilgisi yoktur (her satır AYRI taslak olur); buradaki sınır isteğin
// makul sürede bitmesi içindir.
const BB_TOPLU_LIMIT = 50;

function bb_cikti(array $veri, int $kod = 200): void {
    http_response_code($kod);
    echo json_encode($veri, JSON_UNESCAPED_UNICODE);
    exit;
}

// ── Oturum + yetki (JSON-güvenli: redirect etmez) ─────────────────────────
$auth_user = function_exists('current_user') ? current_user() : null;
if ($auth_user === null) bb_cikti(['hata' => 'Oturum gerekli. Lütfen tekrar giriş yapın.'], 401);

// ÇİFT KAPI: beyanı düzenleme yetkisi TEK BAŞINA yetmez. Bildirim, HKS'te
// rüsum doğuran bir zincirin ilk halkasıdır; Hal Kayıt panelinin kapısı olan
// records.write da aranır. (Aksi hâlde yalnız beyan.read+write olan bir rol
// bildirim üretebilirdi.)
if (!(can_beyan('notify') && can_beyan('hks.write') && (can('records.write') || is_admin()))) {
    bb_cikti(['hata' => 'Bu işlem için yetkiniz yok (beyan.notify + beyan.hks.write + records.write gerekli).'], 403);
}

$govde = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($govde)) $govde = [];
$action = (string)($_GET['action'] ?? ($govde['action'] ?? ''));
// v507 — içerik (düğme) yetkisi: eyleme göre
$__icerik = $action === 'eslestir' ? 'beyan.hks_eslestir' : (in_array($action, ['toplu_hazirla', 'toplu_olustur'], true) ? 'beyan.toplu_bildirim' : 'beyan.hks_taslak');
if (!icerik_can($__icerik)) bb_cikti(['hata' => 'Bu işlem için yetkiniz yok.'], 403);

// ── Beyanı yükle ──────────────────────────────────────────────────────────
// Tekil eylemler tek beyanla çalışır; toplu eylemler kendi id listesini okur.
function bb_beyan_yukle(int $id): array {
    $st = db()->prepare("SELECT * FROM customs_declarations WHERE id = ?");
    $st->execute([$id]);
    $b = $st->fetch();
    if (!$b) bb_cikti(['hata' => 'Beyan bulunamadı.'], 404);
    if (!empty($b['deleted_at'])) bb_cikti(['hata' => 'Arşivlenmiş beyan için bildirim yapılamaz.'], 400);
    return $b;
}

$topluMu  = in_array($action, ['toplu_hazirla', 'toplu_olustur'], true);
$beyan_id = 0;
$beyan    = [];
if (!$topluMu) {
    $beyan_id = (int)($govde['beyan_id'] ?? $_GET['beyan_id'] ?? 0);
    if ($beyan_id <= 0) bb_cikti(['hata' => 'Geçersiz beyan.'], 400);
    $beyan = bb_beyan_yukle($beyan_id);
}

// ── Ortak ön koşullar ─────────────────────────────────────────────────────
// Sırayla kontrol edilir; ilk eksik olan kullanıcıya söylenir.
// v644: $kalem verilirse (kalemli beyan) net KG / ürün / HKS ürünü O KALEMDEN okunur; firma + ülke beyandan.
function bb_on_kosul(array $beyan, ?array $kalem = null): ?string {
    if (!in_array((string)$beyan['status'], beyan_hks_uygun_durumlar(), true)) {
        return 'Bu beyan durumunda (' . ($beyan['status'] ?? '') . ') bildirim yapılamaz.';
    }
    if (trim((string)($beyan['vehicle_plate'] ?? '')) === '') {
        return 'Araç plakası girilmeden bildirim yapılamaz. Beyanı düzenleyip plakayı girin.';
    }
    if ($kalem !== null) {
        $on = 'Ürün ' . (int)($kalem['sira'] ?? 0) . ': ';
        if ((float)($kalem['net_kg'] ?? 0) <= 0) return $on . 'Net KG girilmeden bildirim yapılamaz (brüt kullanılmaz — rüsum net üzerinden hesaplanır).';
        if (trim((string)($kalem['product_name'] ?? '')) === '') return $on . 'Ürün adı boş — bildirim yapılamaz.';
        if (trim((string)($beyan['hks_firma_id'] ?? '')) === '' || trim((string)($beyan['hks_ulke_id'] ?? '')) === ''
            || trim((string)($kalem['hks_urun_id'] ?? '')) === '') {
            return $on . 'Hal Bildirim bilgileri eksik (HKS firması / bu ürünün HKS ürünü / ülke). '
                 . 'Beyanı düzenleyip "🏛 Hal Bildirim Bilgileri" bölümünü doldurun.';
        }
        return null;
    }
    if (beyan_kalemli_mi($beyan)) return 'Kalemli beyanda bildirim ürün (kalem) başına açılır — kalem belirtilmedi.';
    $kg = (float)($beyan['net_kg'] ?? 0);
    // Brüte DÜŞÜLMEZ: bildirim net üzerinden yapılır, brütle göndermek yanlış
    // rüsum demektir. Net yoksa kullanıcı beyanı düzeltmelidir.
    if ($kg <= 0) return 'Net KG girilmeden bildirim yapılamaz (brüt kullanılmaz — rüsum net üzerinden hesaplanır).';
    if (trim((string)($beyan['product_name'] ?? '')) === '') return 'Ürün adı boş — bildirim yapılamaz.';
    // Plaka DOLU olsa bile eşleştirme eksikse geçilmez (beyan formundaki
    // "🏛 Hal Bildirim Bilgileri" bölümü). Sunucu tarafındaki kapı budur;
    // beyan_view'daki buton kapısı bunun görsel karşılığıdır.
    if (!beyan_hks_eslesme_tam($beyan)) {
        return 'Hal Bildirim bilgileri eksik (HKS firması / ürünü / ülke). '
             . 'Beyanı düzenleyip "🏛 Hal Bildirim Bilgileri" bölümünü doldurun.';
    }
    return null;
}

// NOT: HKS katalog/eşleştirme yardımcıları (bb_katalog, bb_varsayilanlar,
// bb_tahmin, bb_alim_turu_mu, bb_son_firma...) config/helpers.php'ye TAŞINDI —
// beyan FORMLARI da aynı listeleri kullanıyor (kalıcı eşleştirme alanları).

// NOT: bb_bagli_plan / bb_ulke_adaylari / bb_ulke_tahmin de helpers.php'de —
// beyan formu ülke alanını aynı ipucu zinciriyle ön-dolduruyor.

// ── TASLAK KURULUMU — tekil ve toplu akışın ORTAK gövdesi ────────────────
// Tek beyan için: ön koşul → mükerrer kontrolü → doğrulama → taslak → bağ →
// audit. Toplu akış bunu satır satır çağırır; İKİNCİ BİR KOPYA ÇIKARMAYIN.
// Dönüş: ['tamam' => true, 'taslakId' => ...] veya ['hata' => ..., 'kod' => ...]
//
// v644 — $kalem: kalemli beyanda (≥2 kalem) AÇILACAK kalem (yalnız `id` esas alınır; ürün/net KG/HKS ürünü
// DB'deki güncel kalemden okunur — istemci/çağıran değeri güvenilmez). null (ya da id'siz sentetik tek
// kalem) = eski tek-ürün davranışı. Aktif-bağ kapısı KALEM BAŞINA: aynı beyan+kalem için ikinci aktif
// bağ açılmaz; aynı beyanın farklı kalemleri aynı plakayla ayrı taslak olabilir.
function bb_taslak_kur(array $beyan, string $sifatId, string $turId, int $userId, ?array $kalem = null): array {
    $bid = (int)$beyan['id'];
    $kalemId = ($kalem !== null && ($kalem['id'] ?? null) !== null) ? (int)$kalem['id'] : null;
    $kalem = null;
    $kalemSonek = '';
    if ($kalemId !== null) {
        // Kalemli yol: kolon yoksa kalem başına bağ tutulamaz → mükerrer koruması işlemez → KAPALI.
        if (!beyan_kalem_bag_kolonu_var()) {
            return ['kod' => 409, 'hata' => 'Kalemli beyan için bildirim kapalı: beyan_hks_bildirim.kalem_id kolonu kurulu değil. '
                . 'Yönetici migrate.php › "Beyan Kalemleri" kartını çalıştırmalı.'];
        }
        $kalemler = beyan_kalemleri($beyan);
        foreach ($kalemler as $x) if ((int)($x['id'] ?? 0) === $kalemId) { $kalem = $x; break; }
        if ($kalem === null || count($kalemler) < 2) return ['kod' => 400, 'hata' => 'Kalem bulunamadı (beyan kalemleri değişmiş olabilir — sayfayı yenileyin).'];
        $kalemSonek = ' (' . (int)$kalem['sira'] . '. ürün)';
    }
    $hata = bb_on_kosul($beyan, $kalem);
    if ($hata) return ['kod' => 400, 'hata' => $hata];

    // "Her ürün için 1 kez bildirim" — aktif (taslak|gonderildi|silindi) bir bağ varsa ikincisi açılmaz
    // (kalemli beyanda KALEM başına). İptal/hata satırları aktif sayılmaz; kullanıcı düzeltip yeniden deneyebilir.
    if ($kalemId !== null) {
        $coz = beyan_hks_kalem_bag_coz($bid, $kalemler, false);
        if ($coz['yetim']) {
            // Kalemler bildirimden sonra düzenlenmiş ve eski bağ hiçbir kaleme eşlenemiyor: hangi ürünün
            // bildirildiği belirsiz → yeni taslak AÇILMAZ (mükerrer rüsum riski).
            return ['kod' => 409, 'hata' => 'Bu beyanın kalemleri bildirimden sonra değiştirilmiş; önceki bildirim bağı hiçbir ürünle ' .
                'eşleştirilemedi. Mükerrer bildirim rüsum doğurur — taslak açılmadı. Bildirim geçmişini ve Hal Kayıt taslaklarını kontrol edin.'];
        }
        $aktif = $coz['harita'][$kalemId] ?? null;
    } else {
        $aktif = beyan_hks_aktif($bid);
    }
    if ($aktif) {
        $nesne = $kalemId !== null ? 'Bu ürün' . $kalemSonek : 'Bu beyan';
        return [
            'kod'   => 409,
            'hata'  => $aktif['durum'] === 'gonderildi'
                ? $nesne . ' için bildirim ZATEN GÖNDERİLDİ (' . fmt_datetime($aktif['created_at']) .
                  '). Mükerrer bildirim rüsum doğurur — tekrar gönderilmedi.'
                : $nesne . ' için bekleyen bir HKS taslağı var. Hal Kayıt ekranından gönderin ' .
                  'ya da silin, sonra tekrar deneyin.',
            'aktif' => $aktif,
        ];
    }

    // ── EŞLEŞTİRME: BEYANDAN okunur, istemciden DEĞİL ────────────────────
    // Kalıcı alanlar beyan formunda girilir. İstemcinin gönderdiği bir firma/
    // ürün/ülke kabul edilseydi, beyanda görünenden BAŞKA bir bildirim
    // oluşturulabilirdi — geri alınamaz bir çağrıda bu kabul edilemez.
    // (bb_on_kosul üçünün de dolu olduğunu yukarıda doğruladı.)
    // Kalemli beyanda ürün (ve net KG) KALEMDEN gelir; firma + ülke beyandan.
    $firmaId = trim((string)$beyan['hks_firma_id']);
    $urunId  = trim((string)($kalem !== null ? $kalem['hks_urun_id'] : $beyan['hks_urun_id']));
    $ulkeId  = trim((string)$beyan['hks_ulke_id']);

    $plaka = beyan_plaka_normalize((string)($beyan['vehicle_plate'] ?? ''));
    $kg    = round((float)($kalem !== null ? $kalem['net_kg'] : $beyan['net_kg']), 3);

    if ($sifatId === '') return ['kod' => 400, 'hata' => 'Bildirimci sıfatı seçilmedi.'];
    if ($turId   === '') return ['kod' => 400, 'hata' => 'Bildirim türü seçilmedi.'];

    $katalog = bb_katalog();
    if (!$katalog) return ['kod' => 409, 'hata' => 'HKS katalog listeleri yok — Hal Kayıt panelinden güncelleyin.'];

    // "Alım" türü bu ekranda seçilemez (bb_katalog listeden çıkarır); gövdeden
    // elle gönderilmiş bir id de kabul edilmemeli — liste dışı id reddedilir.
    $katalogda = function (array $liste, string $id): bool {
        foreach ($liste as $x) if ((string)$x['id'] === $id) return true;
        return false;
    };
    if (!$katalogda($katalog['sifatlar'], $sifatId)) {
        return ['kod' => 400, 'hata' => 'Geçersiz bildirimci sıfatı — listeleri güncelleyin.'];
    }
    if (!$katalogda($katalog['bildirimTurleri'], $turId)) {
        return ['kod' => 400, 'hata' => 'Bu bildirim türü beyan ekranından kullanılamaz ' .
                            '(alım türleri referanssızdır — Hal Kayıt panelinden yapılır).'];
    }

    // Ürün/ülke ADI beyanda saklı; katalog güncellendiyse tazelenir.
    $ad = function (array $liste, string $id, string $yedek): string {
        foreach ($liste as $x) if ((string)$x['id'] === $id) return (string)$x['ad'];
        return $yedek;
    };
    $urunAd = $ad($katalog['urunler'], $urunId, (string)($kalem !== null ? $kalem['hks_urun_ad'] : $beyan['hks_urun_ad']));
    $ulkeAd = $ad($katalog['ulkeler'], $ulkeId, (string)$beyan['hks_ulke_ad']);
    if ($urunAd === '') return ['kod' => 400, 'hata' => 'Beyandaki HKS ürünü katalogda bulunamadı — beyanı düzenleyip yeniden seçin.'];
    if ($ulkeAd === '') return ['kod' => 400, 'hata' => 'Beyandaki ülke katalogda bulunamadı — beyanı düzenleyip yeniden seçin.'];

    // İşletme türü: yurt dışı ihracat akışında app.html'in `oto.isletmeTuruId`
    // ile yaptığının aynısı (kural helpers.php'de — teşhis sayfası da AYNI
    // fonksiyonu kullanır, iki taraf ayrışmasın).
    $isletmeTuruId = bb_yurtdisi_isletme_turu($katalog);
    if ($isletmeTuruId === '') {
        return ['kod' => 409, 'hata' => 'Katalogda "Yurt Dışı" işletme türü bulunamadı — Hal Kayıt panelinden listeleri güncelleyin.'];
    }

    // KÖPRÜ İZİ: taslak gönderilince satır silinip yeni id ile `gonderilenler`e doğar. Beyan bağı bu yüzden
    // taslağın İÇİNDE taşınır; halkayit/api.php gönderim sonunda bunu okur. Kalemli beyanda kalemId de taşınır.
    $kaynak = ['tip' => 'beyan', 'beyanId' => $bid, 'partiNo' => (string)($beyan['party_no'] ?? '')];
    if ($kalemId !== null) $kaynak = ['tip' => 'beyan', 'beyanId' => $bid, 'kalemId' => $kalemId, 'partiNo' => (string)($beyan['party_no'] ?? '')];

    // PLAN TASLAĞI gövdesi — halkayit SPA'sındaki btnPlanKaydet ile AYNI şekil.
    $g = [
        'firmaId'  => $firmaId,
        'satirlar' => [],                     // künyeler gönderim anında çözülür
        'ortak'    => [
            'sifatId'        => $sifatId,
            'bildirimTuruId' => $turId,
            'urunId'         => $urunId,
            'urunAd'         => $urunAd,
            'plaka'          => $plaka,
            'belgeNo'        => '',
            'belgeTipiId'    => 0,
            // v498: fiyat artık Hal Kayıt'ta GÖNDERİM anında girilir; taslak fiyatsız yazılır.
            'fiyatBekliyor'  => true,
            'isletmeTuruId'  => $isletmeTuruId,
            'ulkeId'         => $ulkeId,
            'ulkeAd'         => $ulkeAd,
            'planKg'         => $kg,
            'planSorgu'      => [
                'urunId'        => $urunId,
                'aySayisi'      => 12,
                'isletmeTuruId' => 0,
                'sirala'        => 'azalan',
            ],
            'kaynak' => $kaynak,
        ],
    ];

    // TEK yazma yolu — doğrulama dahil (halkayit/taslak_lib.php)
    $sonuc = hks_taslak_olustur($g);
    if (!empty($sonuc['hata'])) return ['kod' => $sonuc['kod'] ?? 400, 'hata' => $sonuc['hata']];

    // Bağ kaydı
    if ($kalemId !== null) {
        // v644: kalem başına bağ (kalem_id kolonu yukarıda doğrulandı)
        $ins = db()->prepare("INSERT INTO beyan_hks_bildirim
            (beyan_id, kalem_id, hks_firma_id, hks_firma_ad, taslak_id, durum,
             urun_id, urun_ad, ulke_id, ulke_ad, plaka, kg, created_by, created_at)
            VALUES (?,?,?,?,?,'taslak',?,?,?,?,?,?,?,NOW())");
        $ins->execute([$bid, $kalemId, $firmaId, $sonuc['firmaAd'], $sonuc['id'],
            $urunId, $urunAd, $ulkeId, $ulkeAd, $plaka, $kg,
            $userId]);
    } else {
        $ins = db()->prepare("INSERT INTO beyan_hks_bildirim
            (beyan_id, hks_firma_id, hks_firma_ad, taslak_id, durum,
             urun_id, urun_ad, ulke_id, ulke_ad, plaka, kg, created_by, created_at)
            VALUES (?,?,?,?,'taslak',?,?,?,?,?,?,?,NOW())");
        $ins->execute([$bid, $firmaId, $sonuc['firmaAd'], $sonuc['id'],
            $urunId, $urunAd, $ulkeId, $ulkeAd, $plaka, $kg,
            $userId]);
    }
    beyan_hks_durum_tazele($bid);

    // NOT: Eşleme öğrenmesi (hks_eslesme) artık BEYAN KAYDEDİLİRKEN yapılıyor
    // (beyan_create.php / beyan_edit.php) — seçim orada yapıldığı için. Burada
    // tekrarlanmaz; iki yazıcı olsa aynı anahtar farklı anlarda ezilirdi.

    // Rüsum doğuran zincirin ilk halkası — audit ŞART.
    $auditDeger = [
        'taslak_id' => $sonuc['id'], 'firma_id' => $firmaId,
        'urun' => $urunAd, 'ulke' => $ulkeAd, 'plaka' => $plaka,
        'kg' => $kg,
    ];
    if ($kalemId !== null) { $auditDeger['kalem_id'] = $kalemId; $auditDeger['kalem_sira'] = (int)$kalem['sira']; }
    audit_log_event('hks_taslak_olustur', 'beyan', $bid, null, $auditDeger);

    return ['tamam' => true, 'taslakId' => $sonuc['id']];
}

// ── v644 — bir beyan için TASLAK(LAR): kalemsiz/tek kalemli = tek taslak (eskisi gibi); kalemli = KALEM kalem.
// Tekil (taslak_olustur) ve toplu (toplu_olustur) akış İKİSİ de BUNU çağırır (bb_taslak_kur'un TEK çağıranı).
// $kalemIdleri: istenen kalemler; null/boş = bağı olmayan TÜM kalemler (aktif bağlı kalemler atlanır).
// Dönüş: [['kalem' => kalem|null, 'sonuc' => bb_taslak_kur sonucu], ...] — kısmi başarı mümkün, hatalar YAZILIR.
function bb_beyan_taslaklari_kur(array $beyan, string $sifatId, string $turId, int $userId, ?array $kalemIdleri = null): array {
    $kalemler = beyan_kalemleri($beyan);
    if (count($kalemler) < 2) {
        return [['kalem' => null, 'sonuc' => bb_taslak_kur($beyan, $sifatId, $turId, $userId)]];
    }
    $harita = beyan_hks_kalem_bag_coz((int)$beyan['id'], $kalemler, true)['harita'];
    $hedef = [];
    if ($kalemIdleri) {
        $bilinen = [];
        foreach ($kalemler as $k) $bilinen[(int)$k['id']] = $k;
        foreach (array_values(array_unique(array_map('intval', $kalemIdleri))) as $kid) {
            if (isset($bilinen[$kid])) $hedef[] = $bilinen[$kid];
            else $hedef[] = ['id' => $kid, 'sira' => 0, 'gecersiz' => true];
        }
    } else {
        foreach ($kalemler as $k) if (!isset($harita[(int)$k['id']])) $hedef[] = $k;
        if (!$hedef) {
            return [['kalem' => null, 'sonuc' => ['kod' => 409, 'hata' => 'Bu beyanın tüm ürünleri (kalemleri) için bildirim zaten açık — yeni taslak açılmadı.']]];
        }
    }
    $out = [];
    foreach ($hedef as $k) {
        if (!empty($k['gecersiz'])) { $out[] = ['kalem' => $k, 'sonuc' => ['kod' => 400, 'hata' => 'Geçersiz kalem (beyan kalemleri değişmiş olabilir).']]; continue; }
        $out[] = ['kalem' => $k, 'sonuc' => bb_taslak_kur($beyan, $sifatId, $turId, $userId, $k)];
    }
    return $out;
}

// v644 — kalem sonuçlarını istemciye uygun biçime çevirir (kalem kalem; hata metinleri YAZILIR).
function bb_kalem_sonuclari(array $liste): array {
    $out = [];
    foreach ($liste as $x) {
        $k = $x['kalem'];
        $r = $x['sonuc'];
        $out[] = [
            'kalemId'  => $k !== null ? (int)$k['id'] : null,
            'sira'     => $k !== null ? (int)($k['sira'] ?? 0) : null,
            'urunAd'   => $k !== null ? trim((string)($k['product_name'] ?? '') . ' ' . (string)($k['product_variety'] ?? '')) : '',
            'netKg'    => $k !== null && isset($k['net_kg']) ? (float)$k['net_kg'] : null,
            'tamam'    => !empty($r['tamam']),
            'taslakId' => $r['taslakId'] ?? null,
            'hata'     => $r['hata'] ?? null,
            'kod'      => $r['kod'] ?? null,
        ];
    }
    return $out;
}

// v644 — kalemli beyan için kalem satırları (hazirla / toplu_hazirla): ad, net KG, HKS ürün, aktif bağ durumu, engel.
function bb_kalem_satirlari(array $beyan, array $kalemler, array $coz): array {
    $out = [];
    foreach ($kalemler as $k) {
        $kid = (int)$k['id'];
        $bag = $coz['harita'][$kid] ?? null;
        $engel = $bag ? 'Bu ürün için zaten bildirim var (' . beyan_hks_durum_etiket((string)$bag['durum']) . ').' : bb_on_kosul($beyan, $k);
        if (!$bag && $coz['yetim']) $engel = 'Kalem bağları eşleşmiyor — taslak açılamaz.';
        $out[] = [
            'id' => $kid, 'sira' => (int)$k['sira'],
            'urunAdi' => (string)$k['product_name'], 'cesit' => (string)$k['product_variety'],
            'netKg' => $k['net_kg'] !== null ? (float)$k['net_kg'] : 0.0,
            'brutKg' => $k['gross_kg'] !== null ? (float)$k['gross_kg'] : 0.0,
            'palet' => $k['pallet_count'], 'kasa' => $k['crate_count'],
            'hksUrunId' => (string)$k['hks_urun_id'], 'hksUrunAd' => (string)$k['hks_urun_ad'],
            'durum' => $bag['durum'] ?? null,
            'durumEtiket' => $bag ? beyan_hks_durum_etiket((string)$bag['durum']) : '',
            'taslakId' => $bag['taslak_id'] ?? null,
            'uygun' => $engel === null,
            'engel' => $engel,
        ];
    }
    return $out;
}

// =============================================================================
switch ($action) {

// ── HAZIRLA: modalin gösterdiği her şey ───────────────────────────────────
case 'hazirla': {
    $katalog = bb_katalog();
    if (!$katalog) {
        bb_cikti([
            'hata'          => 'HKS katalog listeleri henüz indirilmemiş. Hal Kayıt panelini açıp ' .
                               'bir firma seçin ve "Listeleri Güncelle"ye basın.',
            'katalogYok'    => true,
        ], 409);
    }

    $plan = bb_bagli_plan($beyan);
    $ulkeMetni = trim((string)($plan['gidecek_ulke'] ?? ''));
    if ($ulkeMetni === '') {
        $ulkeMetni = trim((string)($beyan['hks_ulke_ad'] ?? ''));
    }

    // Eşleştirme BEYANDAN gelir (kalıcı alanlar) — bu ekranda seçilmez.
    // Firma adı hks_firmalar'dan çözülür; firma silinmişse id gösterilir.
    $firmaAd = '';
    try {
        $on = defined('HKS_TABLO_ON') ? HKS_TABLO_ON : 'hks_';
        $fs = db()->prepare("SELECT ad FROM `{$on}firmalar` WHERE id = ?");
        $fs->execute([(string)$beyan['hks_firma_id']]);
        $firmaAd = (string)($fs->fetchColumn() ?: '');
    } catch (PDOException $e) {}

    // v644 — kalemli beyan: kalem satırları (ad, net KG, HKS ürün, durum); onKosul = hiç uygun kalem yoksa ilk engel.
    $kalemler = beyan_kalemleri($beyan);
    $kalemli  = count($kalemler) >= 2;
    $kalemSatirlari = [];
    $onKosul = null;
    $aktifBag = null;
    if ($kalemli) {
        $coz = beyan_hks_kalem_bag_coz($beyan_id, $kalemler, true);
        $kalemSatirlari = bb_kalem_satirlari($beyan, $kalemler, $coz);
        if (!beyan_kalem_bag_kolonu_var()) {
            $onKosul = 'Kalemli beyan için bildirim kapalı: beyan_hks_bildirim.kalem_id kolonu kurulu değil (migrate.php › "Beyan Kalemleri" kartı).';
        } elseif (!array_filter($kalemSatirlari, fn($x) => $x['uygun'])) {
            $onKosul = (string)($kalemSatirlari[0]['engel'] ?? 'Bildirim yapılabilir ürün yok.');
            foreach ($kalemSatirlari as $x) if (!$x['durum'] && $x['engel']) { $onKosul = (string)$x['engel']; break; }
        }
    } else {
        $onKosul  = bb_on_kosul($beyan);
        $aktifBag = beyan_hks_aktif($beyan_id);
    }

    bb_cikti([
        'kalemli'   => $kalemli,
        'kalemler'  => $kalemSatirlari,
        'beyan' => [
            'id'        => (int)$beyan['id'],
            'partiNo'   => (string)($beyan['party_no'] ?? ''),
            'urunAdi'   => (string)($beyan['product_name'] ?? ''),
            'cesit'     => (string)($beyan['product_variety'] ?? ''),
            'netKg'     => (float)($beyan['net_kg'] ?? 0),
            'brutKg'    => (float)($beyan['gross_kg'] ?? 0),
            'palet'     => $beyan['pallet_count'] !== null ? (int)$beyan['pallet_count'] : null,
            'kasa'      => $beyan['crate_count']  !== null ? (int)$beyan['crate_count']  : null,
            'plaka'     => trim((string)($beyan['vehicle_plate'] ?? '')),
            'alici'     => (string)($beyan['buyer_name'] ?? ''),
            'marka'     => (string)($beyan['brand'] ?? ''),
            'depo'      => (string)($beyan['exit_depot'] ?? ''),
            'durum'     => (string)($beyan['status'] ?? ''),
        ],
        'plan'    => $plan ? ['id' => (int)$plan['id'], 'partiNo' => $plan['parti_no'],
                              'ulke' => $ulkeMetni, 'plaka' => $plan['on_plaka']] : null,
        'onKosul' => $onKosul,                            // null = bildirim yapılabilir
        'aktif'   => $aktifBag,                           // doluysa "zaten bildirim var" (kalemli: kalem satırlarında)
        'gecmis'  => beyan_hks_gecmis($beyan_id),
        'katalog' => $katalog,
        'eslesme' => [
            'firmaId' => (string)$beyan['hks_firma_id'],
            'firmaAd' => $firmaAd !== '' ? $firmaAd : ('#' . $beyan['hks_firma_id']),
            'urunId'  => (string)$beyan['hks_urun_id'],
            'urunAd'  => $kalemli
                ? implode(' + ', array_filter(array_map(fn($k) => (string)$k['hks_urun_ad'], $kalemler), fn($v) => $v !== ''))
                : (string)$beyan['hks_urun_ad'],
            'ulkeId'  => (string)$beyan['hks_ulke_id'],
            'ulkeAd'  => (string)$beyan['hks_ulke_ad'],
        ],
        // Ön-seçimler: sıfat/tür kural tabanlı.
        'varsayilan'    => bb_varsayilanlar($katalog),
    ]);
}

// ── TASLAK OLUŞTUR ────────────────────────────────────────────────────────
case 'taslak_olustur': {
    csrf_check($govde['csrf'] ?? null);   // JSON-aware: 403 + JSON döner

    // v644: kalemli beyanda `kalemler: [id,...]` (boş = bağı olmayan TÜM kalemler) — kalem kalem taslak.
    $istenen = isset($govde['kalemler']) && is_array($govde['kalemler']) ? $govde['kalemler'] : null;
    $liste = bb_beyan_taslaklari_kur(
        $beyan,
        trim((string)($govde['sifatId'] ?? '')),
        trim((string)($govde['bildirimTuruId'] ?? '')),
        (int)($auth_user['id'] ?? 0),
        $istenen
    );
    // Kalemsiz / tek kalemli beyan: eski yanıt şekli BİREBİR.
    if (count($liste) === 1 && $liste[0]['kalem'] === null && !beyan_kalemli_mi($beyan)) {
        $sonuc = $liste[0]['sonuc'];
        if (!empty($sonuc['hata'])) bb_cikti($sonuc, $sonuc['kod'] ?? 400);
        bb_cikti([
            'tamam'    => true,
            'taslakId' => $sonuc['taslakId'],
            'mesaj'    => 'HKS taslağı oluşturuldu. Gönderim Hal Kayıt ekranından yapılır — ' .
                          'bildirim GÖNDERİLMEDİ.',
        ]);
    }
    $sonuclar = bb_kalem_sonuclari($liste);
    $basarili = count(array_filter($sonuclar, fn($x) => $x['tamam']));
    $hatalar  = array_values(array_filter($sonuclar, fn($x) => !$x['tamam']));
    $hataMetni = implode("\n", array_map(fn($x) => ($x['sira'] ? $x['sira'] . '. ürün: ' : '') . (string)$x['hata'], $hatalar));
    if ($basarili === 0) {
        // Hiçbiri açılmadı: ilk hatanın durum kodu + kalem kalem sonuç (hata YAZILIR).
        bb_cikti(['hata' => $hataMetni, 'sonuclar' => $sonuclar, 'basarili' => 0, 'toplam' => count($sonuclar)],
                 (int)($hatalar[0]['kod'] ?? 400) ?: 400);
    }
    $ilk = null;
    foreach ($sonuclar as $x) if ($x['tamam']) { $ilk = $x['taslakId']; break; }
    bb_cikti([
        'tamam'    => true,
        'kismi'    => $basarili < count($sonuclar),
        'taslakId' => $ilk,
        'basarili' => $basarili,
        'toplam'   => count($sonuclar),
        'sonuclar' => $sonuclar,
        'hata'     => $hataMetni !== '' ? $hataMetni : null,
        'mesaj'    => $basarili . ' / ' . count($sonuclar) . ' ürün için HKS taslağı oluşturuldu. Gönderim Hal Kayıt ekranından yapılır — ' .
                      'bildirim GÖNDERİLMEDİ.' . ($hataMetni !== '' ? "\n\nOluşturulamayanlar:\n" . $hataMetni : ''),
    ]);
}

// ── ESLESTIR: eksik HKS eşleştirmesini beyan verisinden doldurur ──────────
// Yalnız BOŞ alanlar tahminle doldurulur (beyan_hks_otomatik_eslestir); kayıtlı
// değer ezilmez. HKS'e hiçbir şey gönderilmez. Hâlâ eksik kalan varsa yanıt
// söyler — kullanıcı beyanı düzenleyip elle seçer.
case 'eslestir': {
    csrf_check($govde['csrf'] ?? null);
    $oto = beyan_hks_otomatik_eslestir($beyan);
    if (!empty($oto['katalogYok']) && $oto['firma_id'] === '') {
        bb_cikti(['hata' => 'HKS katalog listeleri henüz indirilmemiş. Hal Kayıt panelini açıp ' .
                            'bir firma seçin ve "Listeleri Güncelle"ye basın.', 'katalogYok' => true], 409);
    }
    if ($oto['degisen']) {
        // Kalemli beyanda ana satırın hks_urun_id'si NULL kalır (ürün kalem başına); $oto['urun_id'] boştur.
        $up = db()->prepare("UPDATE customs_declarations
            SET hks_firma_id = ?, hks_urun_id = ?, hks_urun_ad = ?, hks_ulke_id = ?, hks_ulke_ad = ?,
                updated_by = ?, updated_at = NOW() WHERE id = ?");
        $up->execute([$oto['firma_id'] ?: null, $oto['urun_id'] ?: null, $oto['urun_ad'] ?: null,
                      $oto['ulke_id'] ?: null, $oto['ulke_ad'] ?: null,
                      (int)($auth_user['id'] ?? 0), $beyan_id]);
        if (!empty($oto['kalem_urunleri'])) {
            // Kalem başına HKS ürünü: kalem tablosuna yazmanın TEK yolu beyan_kalem_kaydet (doğrulama + toplam).
            try {
                $yeni = [];
                foreach (beyan_kalemleri($beyan) as $k) {
                    $e = $oto['kalem_urunleri'][(int)$k['id']] ?? null;
                    if ($e) { $k['hks_urun_id'] = $e['id']; $k['hks_urun_ad'] = $e['ad']; }
                    $yeni[] = $k;
                }
                beyan_kalem_kaydet(db(), $beyan_id, $yeni, (int)($auth_user['id'] ?? 0));
                beyan_hks_kalem_senkron($beyan_id);   // kalem id'leri yenilendi → mevcut bağları içerikle yeniden eşle
            } catch (Throwable $e) {
                error_log('[beyan-hks] kalem eslestir: ' . get_class($e));
                bb_cikti(['hata' => 'Ürün eşleştirmesi kaydedilemedi: ' . ($e instanceof InvalidArgumentException ? $e->getMessage() : 'beklenmeyen hata')], 500);
            }
        }
        audit_log_event('beyan_hks_eslestir', 'declarations', $beyan_id, null, [
            'doldurulan' => $oto['degisen'], 'eksik' => $oto['eksik'],
        ]);
    }
    bb_cikti([
        'tamam' => true,
        'tam'   => !$oto['eksik'],
        'eksik' => $oto['eksik'],
        'mesaj' => $oto['eksik']
            ? 'Eşleştirilemeyen: ' . implode(', ', $oto['eksik']) . '. Beyanı düzenleyip elle seçin.'
            : 'HKS eşleştirmesi tamamlandı.',
    ]);
}

// ── TOPLU HAZIRLA: seçilen beyanların önizlemesi ─────────────────────────
// Her satır kendi uygunluğunu taşır; uygun OLMAYANLAR da
// döner (sebebiyle birlikte) — sessizce listeden düşürmek, kullanıcının neyi
// kaçırdığını göremediği için daha kötüdür.
case 'toplu_hazirla': {
    $idler = array_values(array_unique(array_filter(
        array_map('intval', (array)($govde['beyan_ids'] ?? [])), fn($i) => $i > 0)));
    if (!$idler) bb_cikti(['hata' => 'Beyan seçilmedi.'], 400);
    if (count($idler) > BB_TOPLU_LIMIT) {
        bb_cikti(['hata' => 'Tek seferde en fazla ' . BB_TOPLU_LIMIT . ' beyan seçilebilir.'], 400);
    }

    $katalog = bb_katalog();
    if (!$katalog) {
        bb_cikti(['hata' => 'HKS katalog listeleri henüz indirilmemiş. Hal Kayıt panelini açıp ' .
                            'bir firma seçin ve "Listeleri Güncelle"ye basın.', 'katalogYok' => true], 409);
    }

    $satirlar = [];
    foreach ($idler as $bid) {
        $b = bb_beyan_yukle($bid);
        $kalemler = beyan_kalemleri($b);
        $urunAd = (string)($b['hks_urun_ad'] ?? '');
        $netKg  = (float)($b['net_kg'] ?? 0);
        $kalemSayisi = 0;
        if (count($kalemler) >= 2) {
            // v644 kalemli: bağı olmayan kalemlerden en az biri açılabilirse beyan uygundur (kısmi bildirilmiş beyan da).
            $coz = beyan_hks_kalem_bag_coz($bid, $kalemler, false);
            $engel = null;
            if (!beyan_kalem_bag_kolonu_var()) {
                $engel = 'Kalemli beyan için bildirim kapalı: kalem bağ kolonu kurulu değil (migrate.php › Beyan Kalemleri).';
            } elseif ($coz['yetim']) {
                $engel = 'Kalem bağları eşleşmiyor — taslak açılamaz (bildirim geçmişini kontrol edin).';
            } else {
                $aday = array_values(array_filter($kalemler, fn($k) => !isset($coz['harita'][(int)$k['id']])));
                $ad = [];
                $netKg = 0.0;
                if (!$aday) {
                    $engel = 'Bu beyanın tüm ürünleri için zaten bildirim var.';
                } else {
                    $ilkEngel = null;
                    foreach ($aday as $k) {
                        $e = bb_on_kosul($b, $k);
                        if ($e === null) { $kalemSayisi++; $ad[] = (string)$k['hks_urun_ad']; $netKg += (float)$k['net_kg']; }
                        elseif ($ilkEngel === null) $ilkEngel = $e;
                    }
                    if ($kalemSayisi === 0) $engel = $ilkEngel;
                }
                $urunAd = implode(' + ', $ad);
            }
        } else {
            $engel = bb_on_kosul($b);
            if (!$engel && beyan_hks_aktif($bid)) $engel = 'Bu beyan için zaten bir bildirim var.';
        }
        $satirlar[] = [
            'id'       => $bid,
            'partiNo'  => (string)($b['party_no'] ?? ''),
            'urunAd'   => $urunAd,
            'ulkeAd'   => (string)($b['hks_ulke_ad'] ?? ''),
            'plaka'    => (string)($b['vehicle_plate'] ?? ''),
            'netKg'    => $netKg,
            'kalemSayisi' => $kalemSayisi,
            'engel'    => $engel,
        ];
    }
    bb_cikti([
        'satirlar'   => $satirlar,
        'katalog'    => ['sifatlar' => $katalog['sifatlar'], 'bildirimTurleri' => $katalog['bildirimTurleri']],
        'varsayilan' => bb_varsayilanlar($katalog),
    ]);
}

// ── TOPLU OLUŞTUR ────────────────────────────────────────────────────────
// Her satır BAĞIMSIZ değerlendirilir: biri başarısız olursa diğerleri devam
// eder ve sonuç satır satır döner. "Hep ya da hiç" DEĞİLDİR — her taslak ayrı
// bir HKS bildirimine karşılık gelir; birini kurmamak diğerini geçersiz kılmaz
// ve zaten hiçbiri GÖNDERİLMEZ (gönderim Hal Kayıt ekranında).
case 'toplu_olustur': {
    csrf_check($govde['csrf'] ?? null);

    $sifatId = trim((string)($govde['sifatId'] ?? ''));
    $turId   = trim((string)($govde['bildirimTuruId'] ?? ''));
    $girdi   = (array)($govde['satirlar'] ?? []);
    if (!$girdi) bb_cikti(['hata' => 'Beyan seçilmedi.'], 400);
    if (count($girdi) > BB_TOPLU_LIMIT) {
        bb_cikti(['hata' => 'Tek seferde en fazla ' . BB_TOPLU_LIMIT . ' beyan işlenebilir.'], 400);
    }

    $userId  = (int)($auth_user['id'] ?? 0);
    $sonuclar = [];
    $basarili = 0;
    $kismi    = 0;
    foreach ($girdi as $satir) {
        $bid = (int)($satir['beyan_id'] ?? 0);
        if ($bid <= 0) continue;
        $b = bb_beyan_yukle($bid);
        // v644: kalemli beyanda TÜM uygun (bağı olmayan) kalemler açılır; kalemsiz/tek kalemli = tek taslak (eskisi gibi).
        $liste = bb_beyan_taslaklari_kur($b, $sifatId, $turId, $userId);
        if (count($liste) === 1 && $liste[0]['kalem'] === null && !beyan_kalemli_mi($b)) {
            $r = $liste[0]['sonuc'];
            if (!empty($r['tamam'])) $basarili++;
            $sonuclar[] = [
                'id'       => $bid,
                'partiNo'  => (string)($b['party_no'] ?? ''),
                'tamam'    => !empty($r['tamam']),
                'taslakId' => $r['taslakId'] ?? null,
                'hata'     => $r['hata'] ?? null,
            ];
            continue;
        }
        $kalemSonuc = bb_kalem_sonuclari($liste);
        $ok = count(array_filter($kalemSonuc, fn($x) => $x['tamam']));
        $hatalar = array_values(array_filter($kalemSonuc, fn($x) => !$x['tamam']));
        $tamam = $ok === count($kalemSonuc);
        if ($tamam) $basarili++; elseif ($ok > 0) $kismi++;
        $ilk = null;
        foreach ($kalemSonuc as $x) if ($x['tamam']) { $ilk = $x['taslakId']; break; }
        $sonuclar[] = [
            'id'       => $bid,
            'partiNo'  => (string)($b['party_no'] ?? ''),
            'tamam'    => $tamam,
            'kismi'    => !$tamam && $ok > 0,
            'taslakId' => $ilk,
            'kalemler' => $kalemSonuc,
            'hata'     => $hatalar
                ? ($ok > 0 ? $ok . ' / ' . count($kalemSonuc) . ' ürün için taslak açıldı; ' : '')
                  . implode(' | ', array_map(fn($x) => ($x['sira'] ? $x['sira'] . '. ürün: ' : '') . (string)$x['hata'], $hatalar))
                : null,
        ];
    }
    bb_cikti([
        'tamam'    => true,
        'basarili' => $basarili,
        'kismi'    => $kismi,
        'toplam'   => count($sonuclar),
        'sonuclar' => $sonuclar,
        'mesaj'    => $basarili . ' / ' . count($sonuclar) . ' beyan için HKS taslağı oluşturuldu' .
                      ($kismi > 0 ? ' (' . $kismi . ' beyanda yalnız bazı ürünler)' : '') . '. ' .
                      'Gönderim Hal Kayıt ekranından yapılır — bildirim GÖNDERİLMEDİ.',
    ]);
}

default:
    bb_cikti(['hata' => 'Bilinmeyen eylem.'], 400);
}
