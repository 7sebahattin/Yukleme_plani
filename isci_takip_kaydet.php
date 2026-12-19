<?php
// =========================================================
// isci_takip_kaydet.php — İşçi Takip modülü: TÜM yazmaların TEK ucu (yalnız POST)
//
// Desteklenen işlemler (`action` veya `islem`):
//   isci_kaydet          (create|edit)   — İşçi ekle/güncelle (TC veya yabancı/pasaport + tip)
//   isci_durum           (edit)          — İşçi aktif/pasif yap
//   isci_tipi_kaydet     (create|edit)   — İşçi tipi ekle/güncelle
//   isci_tipi_sil        (delete)        — İşçi tipi sil
//   isci_toplu_kaydet    (create)        — Toplu işçi doğrulama / kaydetme (en çok 200)
//   isci_excel_kontrol   (create)        — Excel/CSV bellek içi okuma + doğrulama JSON
//   mesai_toplu_ekle     (create)        — Seçilen işçilere toplu mesai ekle (tam/yarim/cift/fazla)
//   mesai_sil            (delete)        — Mesai veya parçasını sil (tumu/gun/fazla)
//   puantaj_hucre_kaydet (edit)          — Aylık puantaj tek hücre güncelle/temizle
//   puantaj_toplu_uygula (edit)          — Aylık puantaj çoklu işçi × gün toplu uygula
//   ucret_kaydet         (create)        — Geçerlilik tarihli ücret tanımı ekle (tumu/tip/isci)
//   ucret_sil            (delete)        — Ücret tanımı sil
//   odeme_kaydet         (create)        — İşçi ödemesi kaydet
//   odeme_iptal          (delete)        — Ödeme iptal et (neden zorunlu)
//
// Hem JSON body hem klasik form POST desteklenir. AJAX/JSON istekte JSON,
// form POST'ta set_flash + 303 yönlendirme döner.
// =========================================================
declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/isci_takip_core.php';

/**
 * Form POST sonrası güvenli dönüş adresi (yalnız isci_takip*.php yerel sayfaları).
 */
function it_geri_guvenli(mixed $raw): string
{
    if (!is_string($raw)) {
        return 'isci_takip.php';
    }
    $s = str_replace(["\r", "\n", "\0"], '', trim($raw));
    if (preg_match('/^isci_takip(?:_[a-z0-9_]+)?\.php(?:\?[A-Za-z0-9_=&%.-]*)?$/', $s) === 1) {
        return $s;
    }
    return 'isci_takip.php';
}

function it_kaydet_yanit(array $veri, int $kod, bool $isAjax, string $geri, string $basariMesaji = ''): never
{
    if ($isAjax) {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store, private');
        }
        if (empty($veri['ok'])) {
            $msg = (string)($veri['hata'] ?? ($veri['error'] ?? 'İşlem başarısız.'));
            $veri['hata'] = $msg;
            $veri['error'] = $msg;
        } elseif (!isset($veri['mesaj']) && $basariMesaji !== '') {
            $veri['mesaj'] = $basariMesaji;
        }
        http_response_code($kod);
        echo json_encode($veri, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    if (!empty($veri['ok'])) {
        $msg = (string)($veri['mesaj'] ?? $basariMesaji);
        if ($msg === '') {
            $msg = 'İşlem tamamlandı.';
        }
        if (function_exists('set_flash')) {
            set_flash('success', $msg);
        }
    } else {
        $msg = (string)($veri['hata'] ?? ($veri['error'] ?? 'İşlem başarısız.'));
        if (function_exists('set_flash')) {
            set_flash('error', $msg);
        }
    }

    header('Location: ' . $geri, true, 303);
    exit;
}

$contentType = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
$isJsonBody = str_contains($contentType, 'application/json');
$isAjax = $isJsonBody
    || (function_exists('is_json_request') && is_json_request())
    || (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch')
    || (($_GET['ajax'] ?? $_POST['ajax'] ?? '') === '1');

if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
    if ($isAjax) {
        if (!headers_sent()) {
            header('Allow: POST');
            header('Content-Type: application/json; charset=utf-8');
        }
        http_response_code(405);
        echo json_encode(['ok' => false, 'hata' => 'Yalnızca POST istekleri kabul edilir.', 'error' => 'Yalnızca POST istekleri kabul edilir.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    http_response_code(405);
    header('Allow: POST');
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Yalnızca POST.';
    exit;
}

$authUser = require_login();

if ($isJsonBody) {
    $rawBody = (string)file_get_contents('php://input');
    $decoded = json_decode($rawBody, true);
    $jsonValid = is_array($decoded) && ($decoded === [] || !array_is_list($decoded));
    $in = $jsonValid ? $decoded : [];
} else {
    $jsonValid = true;
    $in = $_POST;
}

$action = trim((string)($in['action'] ?? ($in['islem'] ?? '')));
if (!$isAjax && (((string)($in['ajax'] ?? '')) === '1' || $action === 'isci_excel_kontrol')) {
    $isAjax = true;
}

if ($isAjax && !headers_sent()) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, private');
}

$csrfToken = is_string($in['csrf'] ?? null)
    ? $in['csrf']
    : (is_string($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null) ? $_SERVER['HTTP_X_CSRF_TOKEN'] : null);
csrf_check($csrfToken);

$geri = it_geri_guvenli($in['geri'] ?? ($_POST['geri'] ?? ''));

if (!$jsonValid) {
    it_kaydet_yanit(['ok' => false, 'hata' => 'Geçersiz JSON istek gövdesi.'], 400, $isAjax, $geri);
}

$pdo = db();
if (!isci_takip_hazir($pdo)) {
    it_kaydet_yanit(
        ['ok' => false, 'hata' => 'İşçi Takip tabloları kurulmamış veya güncel değil. Yönetici: Şema Migrasyon › İşçi Takip.'],
        503,
        $isAjax,
        $geri
    );
}

$kayitId = (int)($in['id'] ?? 0);

$gerekliYetki = match ($action) {
    'isci_kaydet'          => $kayitId > 0 ? 'edit' : 'create',
    'isci_durum'           => 'edit',
    'isci_tipi_kaydet'     => $kayitId > 0 ? 'edit' : 'create',
    'isci_tipi_sil'        => 'delete',
    'isci_toplu_kaydet'    => 'create',
    'isci_excel_kontrol'   => 'create',
    'mesai_toplu_ekle'     => 'create',
    'mesai_sil'            => 'delete',
    'puantaj_hucre_kaydet' => 'edit',
    'puantaj_toplu_uygula' => 'edit',
    'ucret_kaydet'         => 'create',
    'ucret_sil'            => 'delete',
    'odeme_kaydet'         => 'create',
    'odeme_iptal'          => 'delete',
    default                => null,
};

if ($gerekliYetki === null) {
    it_kaydet_yanit(['ok' => false, 'hata' => 'Geçersiz işlem.'], 400, $isAjax, $geri);
}

if (!isci_takip_can($gerekliYetki)) {
    it_kaydet_yanit(['ok' => false, 'hata' => 'Bu işlem için yetkiniz yok.', 'code' => 403], 403, $isAjax, $geri);
}

$istekCavus = null;
$hamCavus = $in['cavus_uid'] ?? ($_GET['cavus_uid'] ?? null);
if (is_scalar($hamCavus) && ctype_digit(trim((string)$hamCavus)) && (int)$hamCavus > 0) {
    $istekCavus = (int)$hamCavus;
}
$ownerBilgi = isci_takip_owner_coz($pdo, $istekCavus);
$ownerUid = (int)$ownerBilgi['owner_uid'];
$actorUid = (int)($authUser['id'] ?? 0);

if ($ownerUid <= 0) {
    it_kaydet_yanit(['ok' => false, 'hata' => 'Geçerli çavuş hesabı çözümlenemedi.'], 403, $isAjax, $geri);
}

try {
    switch ($action) {
        case 'isci_kaydet':
            $isciVeri = $in;
            $isciVeri['yabanci'] = $in['yabanci'] ?? 0;
            $isciVeri['pasaport_no'] = $in['pasaport_no'] ?? '';
            if (array_key_exists('isci_tipi_id', $in)) {
                $isciVeri['isci_tipi_id'] = $in['isci_tipi_id'];
            }
            $sonuc = it_isci_kaydet($pdo, $ownerUid, $actorUid, $isciVeri);
            $mesaj = $kayitId > 0 ? 'İşçi bilgileri güncellendi.' : 'Yeni işçi kaydedildi.';
            it_kaydet_yanit($sonuc, !empty($sonuc['ok']) ? 200 : 422, $isAjax, $geri, $mesaj);

        case 'isci_durum':
            $isciId = (int)($in['isci_id'] ?? ($in['id'] ?? 0));
            $aktif = (int)($in['aktif'] ?? 0);
            $sonuc = it_isci_durum_degistir($pdo, $ownerUid, $actorUid, $isciId, $aktif);
            $mesaj = ((int)($sonuc['aktif'] ?? 0) === 1) ? 'İşçi aktif duruma alındı.' : 'İşçi pasif duruma alındı.';
            it_kaydet_yanit($sonuc, !empty($sonuc['ok']) ? 200 : 422, $isAjax, $geri, $mesaj);

        case 'isci_tipi_kaydet':
            $tipVeri = [
                'id' => (int)($in['id'] ?? 0),
                'ad' => (string)($in['ad'] ?? ''),
            ];
            if (array_key_exists('sira', $in)) {
                $tipVeri['sira'] = (int)$in['sira'];
            }
            if (array_key_exists('aktif', $in)) {
                $tipVeri['aktif'] = $in['aktif'];
            }
            $sonuc = it_isci_tipi_kaydet($pdo, $ownerUid, $actorUid, $tipVeri);
            $tumTipler = it_isci_tipi_listele($pdo, $ownerUid, false);
            $sonuc['tipler'] = $tumTipler;
            $sonuc['aktif_tipler'] = array_values(array_filter(
                $tumTipler,
                static fn(array $t): bool => (int)$t['aktif'] === 1
            ));
            $mesaj = $kayitId > 0 ? 'İşçi tipi güncellendi.' : 'Yeni işçi tipi kaydedildi.';
            it_kaydet_yanit($sonuc, !empty($sonuc['ok']) ? 200 : 422, $isAjax, $geri, $mesaj);

        case 'isci_tipi_sil':
            $tipId = (int)($in['tip_id'] ?? ($in['isci_tipi_id'] ?? ($in['id'] ?? 0)));
            $sonuc = it_isci_tipi_sil($pdo, $ownerUid, $actorUid, $tipId);
            $tumTipler = it_isci_tipi_listele($pdo, $ownerUid, false);
            $sonuc['tipler'] = $tumTipler;
            $sonuc['aktif_tipler'] = array_values(array_filter(
                $tumTipler,
                static fn(array $t): bool => (int)$t['aktif'] === 1
            ));
            it_kaydet_yanit($sonuc, !empty($sonuc['ok']) ? 200 : 422, $isAjax, $geri, 'İşçi tipi silindi.');

        case 'isci_toplu_kaydet':
            $satirlar = $in['satirlar'] ?? [];
            if (is_string($satirlar)) {
                $cozulenSatir = json_decode($satirlar, true);
                $satirlar = is_array($cozulenSatir) ? $cozulenSatir : [];
            }
            if (!is_array($satirlar)) {
                $satirlar = [];
            }
            $sadeceKontrol = filter_var($in['sadece_kontrol'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $sonuc = it_isci_toplu_kaydet($pdo, $ownerUid, $actorUid, array_values($satirlar), $sadeceKontrol);
            $eklenenSay = (int)($sonuc['eklenen_say'] ?? 0);
            $gecerliSay = (int)($sonuc['gecerli_say'] ?? 0);
            $hataliSay = (int)($sonuc['hatali_say'] ?? 0);
            $mesaj = $sadeceKontrol
                ? ($gecerliSay . ' satır geçerli' . ($hataliSay > 0 ? ", {$hataliSay} satır hatalı." : '.'))
                : ($eklenenSay . ' işçi kaydedildi' . ($hataliSay > 0 ? " ({$hataliSay} satır hatalı)." : '.'));
            it_kaydet_yanit($sonuc, !empty($sonuc['ok']) ? 200 : 422, $isAjax, $geri, $mesaj);

        case 'isci_excel_kontrol':
            $dosya = $_FILES['excel'] ?? null;
            if (!is_array($dosya) || is_array($dosya['error'] ?? null)) {
                it_kaydet_yanit(['ok' => false, 'hata' => 'Excel dosyası seçilmedi.'], 422, true, $geri);
            }
            $err = (int)($dosya['error'] ?? UPLOAD_ERR_NO_FILE);
            if ($err !== UPLOAD_ERR_OK) {
                $yuklemeHata = match ($err) {
                    UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE    => 'Dosya çok büyük (en çok 2 MB).',
                    UPLOAD_ERR_PARTIAL                           => 'Dosya yarım yüklendi — tekrar deneyin.',
                    UPLOAD_ERR_NO_FILE                           => 'Excel dosyası seçilmedi.',
                    UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE => 'Sunucu geçici dosyayı okuyamadı.',
                    UPLOAD_ERR_EXTENSION                         => 'Dosya yüklemesi sunucu tarafından engellendi.',
                    default                                      => 'Dosya yüklenemedi.',
                };
                it_kaydet_yanit(['ok' => false, 'hata' => $yuklemeHata], 422, true, $geri);
            }
            $tmpPath = (string)($dosya['tmp_name'] ?? '');
            $yuklemeKontrol = (PHP_SAPI === 'cli' && isset($GLOBALS['_it_yukleme_denetimi']) && is_callable($GLOBALS['_it_yukleme_denetimi']))
                ? $GLOBALS['_it_yukleme_denetimi']
                : 'is_uploaded_file';
            if ($tmpPath === '' || !is_file($tmpPath) || !$yuklemeKontrol($tmpPath)) {
                it_kaydet_yanit(['ok' => false, 'hata' => 'Yüklenen dosya doğrulanamadı — tekrar deneyin.'], 422, true, $geri);
            }
            $bayt = (int)@filesize($tmpPath);
            if ($bayt < 1) {
                it_kaydet_yanit(['ok' => false, 'hata' => 'Yüklenen dosya boş.'], 422, true, $geri);
            }
            if ($bayt > IT_EXCEL_MAX_BAYT) {
                it_kaydet_yanit(['ok' => false, 'hata' => 'Dosya çok büyük (en çok 2 MB).'], 422, true, $geri);
            }
            $sonuc = it_isci_excel_oku($pdo, $ownerUid, $tmpPath, (string)($dosya['name'] ?? ''));
            $gecerliSay = (int)($sonuc['gecerli_say'] ?? 0);
            $hataliSay = (int)($sonuc['hatali_say'] ?? 0);
            $mesaj = !empty($sonuc['ok'])
                ? ($gecerliSay . ' satır geçerli' . ($hataliSay > 0 ? ", {$hataliSay} satır hatalı." : '.'))
                : '';
            it_kaydet_yanit($sonuc, !empty($sonuc['ok']) ? 200 : 422, true, $geri, $mesaj);

        case 'mesai_toplu_ekle':
            $tarih = trim((string)($in['tarih'] ?? ''));
            $tip = trim((string)($in['tip'] ?? ''));
            $isciIds = is_array($in['isci_ids'] ?? null) ? $in['isci_ids'] : [];
            $fazlaSaat = (int)($in['fazla_saat'] ?? 0);
            // Fazla mesai: "Sadece fazla mesai gir" işaretli değilse günlük kaydı olmayan işçiye Tam Mesai da eklenir.
            $sadeceFazla = filter_var($in['sadece_fazla'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $sonuc = it_mesai_toplu_ekle($pdo, $ownerUid, $actorUid, $tarih, $tip, $isciIds, $fazlaSaat, !$sadeceFazla);
            $eklenenSay = count((array)($sonuc['eklenen'] ?? []));
            $engellenenSay = count((array)($sonuc['engellenen'] ?? []));
            $otoTamSay = count(array_filter((array)($sonuc['eklenen'] ?? []), static fn($e): bool => !empty($e['oto_tam'])));
            $mesaj = $eklenenSay > 0
                ? ($eklenenSay . ' işçi için mesai kaydedildi'
                    . ($otoTamSay > 0 ? " ($otoTamSay işçiye Tam Mesai de otomatik eklendi)" : '')
                    . ($engellenenSay > 0 ? " ($engellenenSay işçi kural nedeniyle atlandı)." : '.'))
                : ($engellenenSay > 0 ? "Hiçbir işçi eklenemedi ($engellenenSay işçi kural nedeniyle engellendi)." : 'İşlem tamamlandı.');
            it_kaydet_yanit($sonuc, !empty($sonuc['ok']) ? 200 : 422, $isAjax, $geri, $mesaj);

        case 'mesai_sil':
            $isciId = (int)($in['isci_id'] ?? 0);
            $tarih = trim((string)($in['tarih'] ?? ''));
            $parca = trim((string)($in['parca'] ?? 'tumu'));
            $sonuc = it_mesai_sil($pdo, $ownerUid, $actorUid, $isciId, $tarih, $parca);
            it_kaydet_yanit($sonuc, !empty($sonuc['ok']) ? 200 : 422, $isAjax, $geri, 'Mesai kaydı silindi.');

        case 'puantaj_hucre_kaydet':
            $isciId = (int)($in['isci_id'] ?? 0);
            $tarih = trim((string)($in['tarih'] ?? ''));
            $gunTipi = trim((string)($in['gun_tipi'] ?? ''));
            $fazlaSaat = (int)($in['fazla_saat'] ?? 0);
            $zorla = !array_key_exists('zorla', $in) || filter_var($in['zorla'], FILTER_VALIDATE_BOOLEAN);
            $notlar = array_key_exists('notlar', $in) ? (string)$in['notlar'] : null;
            $sonuc = it_puantaj_hucre_kaydet($pdo, $ownerUid, $actorUid, $isciId, $tarih, $gunTipi, $fazlaSaat, $zorla, $notlar);
            it_kaydet_yanit($sonuc, !empty($sonuc['ok']) ? 200 : 422, $isAjax, $geri, 'Puantaj hücresi güncellendi.');

        case 'puantaj_toplu_uygula':
            $isciIds = is_array($in['isci_ids'] ?? null) ? $in['isci_ids'] : [];
            $tarihler = is_array($in['tarihler'] ?? null) ? $in['tarihler'] : [];
            $tip = trim((string)($in['tip'] ?? ''));
            $fazlaSaat = (int)($in['fazla_saat'] ?? 0);
            $ustuneYaz = filter_var($in['ustune_yaz'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $sonuc = it_puantaj_toplu_uygula($pdo, $ownerUid, $actorUid, $isciIds, $tarihler, $tip, $fazlaSaat, $ustuneYaz);
            $mesaj = (int)($sonuc['yazilan'] ?? 0) . ' hücre güncellendi.';
            it_kaydet_yanit($sonuc, !empty($sonuc['ok']) ? 200 : 422, $isAjax, $geri, $mesaj);

        case 'ucret_kaydet':
            $ucretVeri = $in;
            if (array_key_exists('kapsam', $in)) {
                $ucretVeri['kapsam'] = $in['kapsam'];
            }
            if (array_key_exists('isci_tipi_id', $in)) {
                $ucretVeri['isci_tipi_id'] = $in['isci_tipi_id'];
            }
            $ucretVeri['tumune'] = $in['tumune'] ?? false;
            if (array_key_exists('isci_ids', $in)) {
                $ucretVeri['isci_ids'] = is_array($in['isci_ids']) ? $in['isci_ids'] : [];
            }
            $sonuc = it_ucret_kaydet($pdo, $ownerUid, $actorUid, $ucretVeri);
            $mesaj = (int)($sonuc['eklenen_say'] ?? 0) . ' ücret tanımı kaydedildi.';
            it_kaydet_yanit($sonuc, !empty($sonuc['ok']) ? 200 : 422, $isAjax, $geri, $mesaj);

        case 'ucret_sil':
            $ucretId = (int)($in['ucret_id'] ?? ($in['id'] ?? 0));
            $sonuc = it_ucret_sil($pdo, $ownerUid, $actorUid, $ucretId);
            it_kaydet_yanit($sonuc, !empty($sonuc['ok']) ? 200 : 422, $isAjax, $geri, 'Ücret tanımı silindi.');

        case 'odeme_kaydet':
            $sonuc = it_odeme_kaydet($pdo, $ownerUid, $actorUid, $in);
            it_kaydet_yanit($sonuc, !empty($sonuc['ok']) ? 200 : 422, $isAjax, $geri, 'Ödeme kaydedildi.');

        case 'odeme_iptal':
            $odemeId = (int)($in['odeme_id'] ?? ($in['id'] ?? 0));
            $neden = (string)($in['iptal_nedeni'] ?? ($in['neden'] ?? ''));
            $sonuc = it_odeme_iptal($pdo, $ownerUid, $actorUid, $odemeId, $neden);
            it_kaydet_yanit($sonuc, !empty($sonuc['ok']) ? 200 : 422, $isAjax, $geri, 'Ödeme iptal edildi.');
    }
} catch (PDOException $e) {
    error_log('[isci_takip_kaydet] ' . $action . ': ' . $e->getMessage());
    it_kaydet_yanit(['ok' => false, 'hata' => 'İşlem sırasında veritabanı hatası oluştu.'], 500, $isAjax, $geri);
} catch (Throwable $e) {
    error_log('[isci_takip_kaydet] ' . $action . ': ' . $e->getMessage());
    it_kaydet_yanit(['ok' => false, 'hata' => 'İşlem tamamlanamadı.'], 500, $isAjax, $geri);
}
