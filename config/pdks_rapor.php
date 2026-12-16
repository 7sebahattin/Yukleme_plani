<?php
// =========================================================
// config/pdks_rapor.php — YÖNETİM RAPORLAMA MERKEZİ (Günlük İşçi, Faz 6) ÇEKİRDEĞİ
//
// ⚠ MİMARİ İLKE (kullanıcının açık talimatı): "Phase 1-5 are the
// authoritative operational and financial sources. Phase 6 must be
// READ-ONLY reporting." Bu dosya HİÇBİR TABLO/KOLON oluşturmaz — yalnız
// Faz 2-5'in ZATEN VAR OLAN, otoriter tablolarını (daily_work_sessions,
// daily_worker_card_events, foreman_daily_entitlements, foreman_payments,
// worker_types, foremen) toplu/agregat SORGULARLA okur. Yeni bir yoklama
// hesabı, yeni bir hakediş hesabı, ikinci bir bakiye defteri — HİÇBİRİ YOK.
//
// ⚠ BU DOSYA config/db.php / config/helpers.php TARAFINDAN YÜKLENMEZ —
//    diğer pdks_*.php modülleriyle AYNI gerekçe. Yalnız raporlar.php'den
//    require edilir. Migrasyon YOK (kendiliğinden veya kontrollü) — çünkü
//    YENİ hiçbir tablo/index YOK (bkz. dosya sonu, "MİGRASYON GEREKMİYOR").
//
// ⚠ SERT BAĞIMLILIK (TEK YÖNLÜ): config/pdks_gunluk.php + config/pdks_hakedis.php
//    + config/pdks_cari.php'yi hard-require eder — Faz 6 dört fazın ÜZERİNDE
//    oturur, hiçbiri Faz 6'ya bağımlı DEĞİLDİR (ters yön yok, tek yönlü
//    bağımlılık zinciri Faz 1→2→3→4→5→6 ile tutarlı).
//
// ⚠ PARA ARİTMETİĞİ (kullanıcının açık talimatı: "Reuse Phase 5 balance
// helpers. Do not reimplement accounting math."): TÜM para toplamları Faz
// 4/5'in AYNI TAM SAYI KURUŞ stratejisiyle (pdks_hakedis_tl_kurus() /
// pdks_hakedis_kurus_tl()) PHP TARAFINDA yapılır — SQL SUM(decimal_kolonu)
// BİLEREK KULLANILMAZ. Sebep: DECIMAL kolonlarının PHP tarafında STRING
// olarak gelmesi (MySQL PDO) production'da SUM() dahi olsa kesin olurdu,
// ama bu proje test altyapısı GERÇEK MySQL DDL'ini SQLite'a çevirip
// koşuyor ve SQLite DECIMAL(...) sütunlara NUMERIC affinity uygular —
// tam sayı olmayan değerleri REAL (IEEE754 float) olarak saklar; SQLite'ın
// kendi SUM()'ı bu durumda ARTIK KESİN DEĞİLDİR (Faz 4 test turunda
// belgelenen, bilinen bir farklılık). pdks_cari_bakiye()/pdks_cari_ekstre()
// AYNI nedenle SQL SUM() KULLANMAZ — bu dosya o kanıtlanmış deseni TEK
// TİP OLARAK sürdürür: HER YERDE ham (currency, tutar) satırları çekilir,
// kuruşa çevrilip PHP'de TOPLANIR. N+1 DEĞİLDİR — sorgu sayısı O(1)'dir
// (aralık başına tek SELECT), yalnız satır sayısı bir SUM()'a göre daha
// fazladır; bu değiş tokuş kesinlik için BİLİNÇLİ olarak kabul edilmiştir.
//
// ⚠ TARİH ANLAMBİLİMİ (kullanıcının açık talimatı, görev madde 17):
//   Yoklama  → work_date / work_date_snapshot (session'ın GERÇEK iş günü)
//   Hakediş  → work_date (dönemsel operasyonel raporlama İÇİN — calculated_at/
//              finalized_at DEĞİL; o alanlar yalnız Faz 5'in ekstre SIRALAMASI
//              için kullanılır, "hangi döneme ait" sorusu İÇİN DEĞİL)
//   Ödeme    → payment_date
//   Güncel bakiye → TÜM ZAMANLARIN KESİN hakedişi - TÜM ZAMANLARIN GEÇERLİ
//              ödemesi, ŞU AN itibarıyla — seçili dönemden BAĞIMSIZDIR.
//
// ⚠ TARİHSEL BÜTÜNLÜK (görev madde 16): tüm sorgular Faz 2-5'in KENDİ
// snapshot sütunlarını (worker_type_name_snapshot, foreman_name_snapshot,
// depo_snapshot, work_date_snapshot) okur — worker_types/foremen'in GÜNCEL
// adına asla geri dönmez. Çavuş/tip sonradan yeniden adlandırılsa bile
// GEÇMİŞ rapor satırları değişmez.
// =========================================================

declare(strict_types=1);
require_once __DIR__ . '/role_pdks_matrix.php';

// ⚠ Faz 9A / T-01 düzeltmesi: dosya başlığı bu üç modülü "hard-require eder"
// diye belgeliyordu ama gerçek kodda hiç require_once YOKTU — yalnız
// çağıranların (raporlar.php, cavus_toplu_dokum*.php, rapor_yazdir.php)
// doğru sırada yüklemesine güveniyordu. scripts/pdks_faz8d_toplu_dokum_smoke.php
// bu dosyayı TEK BAŞINA require ettiğinde pdks_gunluk_faz8j_etkin_kosul()
// (pdks_gunluk.php'de tanımlı) bulunamıyor ve fatal veriyordu. Üretim
// sayfaları zaten doğru sırayla yüklüyordu, bu yüzden üretimde belirti
// yoktu — ama belgelenen sözleşme gerçek DEĞİLDİ. require_once İDEMPOTENT
// olduğu için üretim sayfalarındaki kendi require'larını YİNELEMEK ZARARSIZ.
require_once __DIR__ . '/pdks_gunluk.php';
require_once __DIR__ . '/pdks_hakedis.php';
require_once __DIR__ . '/pdks_cari.php';

defined('PDKS_RAPOR_AKTIF') || define('PDKS_RAPOR_AKTIF', true);

// =========================================================
// YETKİ KAPISI — sayfa seviyesi: attendance.management_reports.
// Finansal BÖLÜMLER için AYRICA attendance.foreman_accounts gerekir (Faz 5'in
// KENDİ izni, kullanıcının açık talimatı — YENİ bir finansal izin İCAT
// EDİLMEDİ). Bölüm-seviyesi uygulama: raporlar.php finansal blokları
// pdks_rapor_can('financial') ile SARAR, ayrı bir "ik-görmez" sayfa
// KOPYASI AÇMAZ (görev talimatı: "Prefer section-level permission
// enforcement rather than duplicating pages.").
// =========================================================

function pdks_rapor_can(string $eylem): bool
{
    if (!function_exists('can')) return false;
    if (function_exists('is_admin') && is_admin()) return true;

    return match ($eylem) {
        'view'      => can('attendance.management_reports'),
        'financial' => can('attendance.foreman_accounts'),
        default     => false,
    };
}

function require_pdks_rapor(): void
{
    role_pdks_require_request();
    if (!PDKS_RAPOR_AKTIF) {
        if (function_exists('forbidden')) forbidden('Raporlama merkezi şu anda kapalıdır.');
        http_response_code(503);
        exit('Raporlama merkezi kapalı.');
    }
    if (function_exists('current_user') && current_user() === null) {
        $next = urlencode($_SERVER['REQUEST_URI'] ?? '');
        header('Location: ' . (function_exists('base_url') ? base_url() : '') . 'login.php' . ($next ? '?next=' . $next : ''));
        exit;
    }
    if (function_exists('enforce_active_depot')) enforce_active_depot();
    if (!pdks_rapor_can('view')) {
        forbidden('Bu sayfaya erişim yetkiniz yok. (Gerekli yetki: attendance.management_reports)');
    }
}

/**
 * Bu sayfanın dayandığı Faz 2/4/5 tabloları hazır mı? YENİ bir "sayfa
 * kapısı" şeması YOK (Faz 6 kendi tablosunu tanımlamıyor) — ama Faz 4/5
 * migrasyonu henüz çalıştırılmamış bir ortamda finansal sorguların "tablo
 * yok" PDOException'ıyla ÇÖKMESİNİ önlemek için modül bazında AYRI AYRI
 * kontrol edilir; raporlar.php buna göre finansal bölümleri GÜVENLE
 * "henüz kullanılamıyor" notuyla ATLAR (sayfanın TAMAMI ENGELLENMEZ —
 * operasyonel bölümler Faz 4/5'ten bağımsızdır).
 */
function pdks_rapor_sema_durumu(?PDO $pdo = null): array
{
    $pdo = $pdo ?? db();
    return [
        'gunluk'   => function_exists('pdks_gunluk_sema_hazir') && pdks_gunluk_sema_hazir($pdo),
        'hakedis'  => function_exists('pdks_hakedis_sema_hazir') && pdks_hakedis_sema_hazir($pdo),
        'cari'     => function_exists('pdks_cari_sema_hazir') && pdks_cari_sema_hazir($pdo),
    ];
}

// =========================================================
// TARİH ARALIĞI PRESETLERİ (görev madde 1) — sunucu-yetkili date(), hafta
// PAZARTESİ'nden başlar (TR takvim konvansiyonu). "Bu Hafta"/"Bu Ay" TAM
// takvim aralığıdır (gelecek günler dahil olsa da sorgu doğal olarak boş
// döner — zararsız).
// =========================================================

function pdks_rapor_presetler(): array
{
    return [
        'bugun'       => 'Bugün',
        'dun'         => 'Dün',
        'bu_hafta'    => 'Bu Hafta',
        'gecen_hafta' => 'Geçen Hafta',
        'bu_ay'       => 'Bu Ay',
        'gecen_ay'    => 'Geçen Ay',
        'ozel'        => 'Özel Tarih Aralığı',
    ];
}

function pdks_rapor_tarih_araligi(string $preset, ?string $start = null, ?string $end = null): array
{
    $presetler = pdks_rapor_presetler();
    if (!isset($presetler[$preset])) $preset = 'bugun';
    $bugun = date('Y-m-d');

    switch ($preset) {
        case 'dun': {
            $d = date('Y-m-d', strtotime($bugun . ' -1 day'));
            $s = $e = $d;
            break;
        }
        case 'bu_hafta': {
            $dow = (int)date('N', strtotime($bugun));   // 1=Pzt..7=Paz
            $s = date('Y-m-d', strtotime($bugun . ' -' . ($dow - 1) . ' days'));
            $e = date('Y-m-d', strtotime($s . ' +6 days'));
            break;
        }
        case 'gecen_hafta': {
            $dow = (int)date('N', strtotime($bugun));
            $buHaftaPzt = date('Y-m-d', strtotime($bugun . ' -' . ($dow - 1) . ' days'));
            $s = date('Y-m-d', strtotime($buHaftaPzt . ' -7 days'));
            $e = date('Y-m-d', strtotime($s . ' +6 days'));
            break;
        }
        case 'bu_ay': {
            $s = date('Y-m-01', strtotime($bugun));
            $e = date('Y-m-t', strtotime($bugun));
            break;
        }
        case 'gecen_ay': {
            $ref = date('Y-m-d', strtotime(date('Y-m-01', strtotime($bugun)) . ' -1 day'));
            $s = date('Y-m-01', strtotime($ref));
            $e = date('Y-m-t', strtotime($ref));
            break;
        }
        case 'ozel': {
            $s = ($start !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $start) && strtotime($start)) ? $start : $bugun;
            $e = ($end   !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $end)   && strtotime($end))   ? $end   : $bugun;
            if (strtotime($e) < strtotime($s)) { [$s, $e] = [$e, $s]; }
            break;
        }
        case 'bugun':
        default: {
            $s = $e = $bugun;
            break;
        }
    }

    return ['preset' => $preset, 'start' => $s, 'end' => $e, 'label' => $presetler[$preset]];
}

/**
 * KARŞILAŞTIRMA için "önceki dönem" (görev madde 10). Ay presetleri (bu_ay/
 * gecen_ay) GERÇEK takvim ayı öncesine kayar (kullanıcının "This Month vs
 * Previous Month" örneğiyle BİREBİR); diğer TÜM presetler (hafta/gün/özel)
 * AYNI UZUNLUKTA, doğrudan öncesindeki aralığa kayar — bu formül hafta
 * presetleri için de zaten doğru takvim haftasını verir (7 gün sabit).
 */
function pdks_rapor_onceki_donem(string $preset, string $start, string $end): array
{
    if ($preset === 'bu_ay' || $preset === 'gecen_ay') {
        $ref = date('Y-m-d', strtotime($start . ' -1 day'));
        return ['start' => date('Y-m-01', strtotime($ref)), 'end' => date('Y-m-t', strtotime($ref))];
    }
    $gunSayisi = (int)round((strtotime($end) - strtotime($start)) / 86400) + 1;
    $oncekiEnd = date('Y-m-d', strtotime($start . ' -1 day'));
    $oncekiStart = date('Y-m-d', strtotime($oncekiEnd . ' -' . ($gunSayisi - 1) . ' days'));
    return ['start' => $oncekiStart, 'end' => $oncekiEnd];
}

/**
 * Görüntüleme-amaçlı yüzde değişim (görev madde: "Percentage is
 * display-only... Financial calculations must still never use float.").
 * Girdiler HER ZAMAN tam sayıdır (kuruş VEYA baş sayısı) — yalnız BURADA,
 * son adımda, ekranda gösterilecek YÜZDEYİ üretmek için ondalık bölme
 * yapılır; bu sonuç hiçbir yerde finansal hesaba GERİ BESLENMEZ.
 * Önceki değer 0 ise bölme YAPILMAZ (kullanıcının açık talimatı: "Avoid
 * misleading percentage when previous value is zero") — 'yeni_mi' bayrağı
 * döner, sayfa "Yeni" ya da "-" yazar.
 */
function pdks_rapor_yuzde_degisim(int $eski, int $yeni): array
{
    $fark = $yeni - $eski;
    if ($eski === 0) {
        return ['fark' => $fark, 'yuzde' => null, 'yeni_mi' => $yeni !== 0];
    }
    return ['fark' => $fark, 'yuzde' => ($fark / $eski) * 100, 'yeni_mi' => false];
}

// =========================================================
// OPERASYONEL KPI (görev madde 2) — TEK GEÇİŞTE toplu sorgular, N+1 YOK.
// =========================================================

/**
 * "Toplam Çalışan" = BENZERSİZ (işçi kartı, iş günü) çifti — GİRİŞ+ÇIKIŞ
 * İKİ işçi SAYILMAZ (görev talimatı), aynı kart FARKLI günlerde AYRI AYRI
 * sayılır (görev talimatı, test #2). Çok-sütunlu COUNT(DISTINCT a,b) MySQL'e
 * ÖZGÜDÜR (SQLite kabul ETMEZ, test altyapısı KIRILIR) — bu yüzden HER
 * YERDE taşınabilir "iç sorguda DISTINCT çifti seç, dışarıda say" deseni
 * kullanılır.
 */
function pdks_rapor_operasyonel_kpi(string $start, string $end, ?string $depo, ?int $foremanId, ?int $workerTypeId, ?PDO $pdo = null): array
{
    $pdo = $pdo ?? db();
    // ⚠ FAZ 8A (görev talimatı §21 — "İşçi Katılımı" ≠ "benzersiz çalışan"):
    // şema hazırsa bu metrik `daily_worker_work_periods` ÜZERİNDEN, KATILIM
    // (dönem) sayısı olarak hesaplanır — aynı kart aynı gün iki kez
    // kullanıldıysa BUGÜN İKİ katılım sayılır (eski COUNT(DISTINCT
    // worker_card_id, work_date) modeli bunu YANLIŞLIKLA BİR sayardı, bkz.
    // pdks_rapor_faz8a_operasyonel_kpi()).
    if (pdks_gunluk_faz8a_sema_hazir($pdo)) {
        return pdks_rapor_faz8a_operasyonel_kpi($start, $end, $depo, $foremanId, $workerTypeId, $pdo);
    }

    $whereEv = ["event_type = 'GIRIS'", 'work_date_snapshot BETWEEN ? AND ?'];
    $parEv = [$start, $end];
    $joinEv = '';
    if ($depo !== null && $depo !== '') { $whereEv[] = 'depo_snapshot = ?'; $parEv[] = $depo; }
    if ($workerTypeId !== null) { $whereEv[] = 'worker_type_id_snapshot = ?'; $parEv[] = $workerTypeId; }
    if ($foremanId !== null) {
        $joinEv = ' JOIN daily_work_sessions s ON s.id = daily_worker_card_events.session_id';
        $whereEv[] = 's.foreman_id = ?'; $parEv[] = $foremanId;
    }

    // Toplam çalışan (benzersiz kart × gün).
    $stToplam = $pdo->prepare(
        "SELECT COUNT(*) FROM (
            SELECT DISTINCT worker_card_id, work_date_snapshot
              FROM daily_worker_card_events" . $joinEv . "
             WHERE " . implode(' AND ', $whereEv) . "
         ) x"
    );
    $stToplam->execute($parEv);
    $toplamCalisan = (int)$stToplam->fetchColumn();

    // İşçi tipi kırılımı (benzersiz kart × gün × tip).
    $stTip = $pdo->prepare(
        "SELECT ad, COUNT(*) AS n FROM (
            SELECT DISTINCT worker_card_id, work_date_snapshot, worker_type_name_snapshot AS ad
              FROM daily_worker_card_events" . $joinEv . "
             WHERE " . implode(' AND ', $whereEv) . "
         ) x GROUP BY ad"
    );
    $stTip->execute($parEv);
    $tipDagilimi = [];
    foreach ($stTip->fetchAll() as $r) $tipDagilimi[(string)$r['ad']] = (int)$r['n'];

    // Oturum bazlı sayaçlar (session/mesai düzeyinde — çavuş/tamamlanan/açık/eksik).
    $whereS = ['work_date BETWEEN ? AND ?']; $parS = [$start, $end];
    if ($depo !== null && $depo !== '') { $whereS[] = 'depo = ?'; $parS[] = $depo; }
    if ($foremanId !== null) { $whereS[] = 'foreman_id = ?'; $parS[] = $foremanId; }
    if ($workerTypeId !== null) {
        $whereS[] = "EXISTS (SELECT 1 FROM daily_worker_card_events g WHERE g.session_id = daily_work_sessions.id AND g.event_type = 'GIRIS' AND g.worker_type_id_snapshot = ?)";
        $parS[] = $workerTypeId;
    }
    $whereSql = implode(' AND ', $whereS);

    $stCavus = $pdo->prepare("SELECT COUNT(DISTINCT foreman_id) FROM daily_work_sessions WHERE $whereSql");
    $stCavus->execute($parS);
    $aktifCavus = (int)$stCavus->fetchColumn();

    $stDurum = $pdo->prepare("SELECT status, COUNT(*) AS n FROM daily_work_sessions WHERE $whereSql GROUP BY status");
    $stDurum->execute($parS);
    $durumSayim = ['open' => 0, 'closed' => 0];
    foreach ($stDurum->fetchAll() as $r) $durumSayim[(string)$r['status']] = (int)$r['n'];

    // Migrasyon öncesinde de KPI, kendi ayrıntı listesiyle aynı kartları sayar.
    $eksikSatirlar = pdks_rapor_eksik_cikislar_araligi($start, $end, $depo, $foremanId, $pdo, $workerTypeId);
    $acikSatirlar = pdks_rapor_acik_mesailer_araligi($start, $end, $depo, $foremanId, $pdo, $workerTypeId);
    $eksikOturumSayisi = count(array_unique(array_column($eksikSatirlar, 'session_id')));

    return [
        'toplam_calisan'   => $toplamCalisan,
        'tip_dagilimi'     => $tipDagilimi,
        'aktif_cavus'      => $aktifCavus,
        'acik_mesai'       => count($acikSatirlar),
        'eksik_cikis_mesai'=> count($eksikSatirlar),
        'tamamlanan_mesai' => max(0, $durumSayim['closed'] - $eksikOturumSayisi),
    ];
}

/**
 * FAZ 8A period-tabanlı operasyonel KPI — bkz. pdks_rapor_operasyonel_kpi()
 * yukarısındaki çağırma noktası. "İşçi Katılımı" (`toplam_calisan` — anahtar
 * adı geriye dönük tüketiciler için KORUNUR, ANLAMI değişir) artık
 * `daily_worker_work_periods` satır sayısıdır: aynı fiziksel kart aynı gün
 * iki kez kullanıldıysa BURADA İKİ katılım sayılır. `fiziksel_kart_kullanimi`
 * AYRI, KARIŞTIRILMAYAN bir metriktir (görev talimatı §21) — DISTINCT
 * fiziksel kart sayısıdır.
 */
function pdks_rapor_faz8a_operasyonel_kpi(string $start, string $end, ?string $depo, ?int $foremanId, ?int $workerTypeId, ?PDO $pdo = null): array
{
    $pdo = $pdo ?? db();
    $where = ['p.work_date_snapshot BETWEEN ? AND ?', pdks_gunluk_faz8j_etkin_kosul($pdo, 'p')]; $params = [$start, $end];
    $join = ' JOIN daily_work_sessions s ON s.id = p.session_id';
    if ($depo !== null && $depo !== '') { $where[] = 'p.depo_snapshot = ?'; $params[] = $depo; }
    if ($workerTypeId !== null) { $where[] = 'p.worker_type_id_snapshot = ?'; $params[] = $workerTypeId; }
    if ($foremanId !== null) { $where[] = 's.foreman_id = ?'; $params[] = $foremanId; }
    $whereSql = implode(' AND ', $where);

    $stToplam = $pdo->prepare("SELECT COUNT(*) FROM daily_worker_work_periods p" . $join . " WHERE $whereSql");
    $stToplam->execute($params);
    $toplamKatilim = (int)$stToplam->fetchColumn();

    // Kartsız mesai kayıtlarının SANAL kartları (enrolled_source='kartsiz',
    // config/pdks_faz8j.php) fiziksel kart DEĞİLDİR — bu metrikte sayılmaz.
    $kartsizHaric = pdks_gunluk_kolon_var($pdo, 'worker_cards', 'enrolled_source')
        ? " AND NOT EXISTS (SELECT 1 FROM worker_cards wk WHERE wk.id = p.worker_card_id AND wk.enrolled_source = 'kartsiz')" : '';
    $stFiziksel = $pdo->prepare("SELECT COUNT(DISTINCT p.worker_card_id) FROM daily_worker_work_periods p" . $join . " WHERE $whereSql" . $kartsizHaric);
    $stFiziksel->execute($params);
    $fizikselKart = (int)$stFiziksel->fetchColumn();

    $stTip = $pdo->prepare("SELECT p.worker_type_name_snapshot AS ad, COUNT(*) AS n FROM daily_worker_work_periods p" . $join . " WHERE $whereSql GROUP BY p.worker_type_name_snapshot");
    $stTip->execute($params);
    $tipDagilimi = [];
    foreach ($stTip->fetchAll() as $r) $tipDagilimi[(string)$r['ad']] = (int)$r['n'];

    $stCavus = $pdo->prepare("SELECT COUNT(DISTINCT s.foreman_id) FROM daily_worker_work_periods p" . $join . " WHERE $whereSql");
    $stCavus->execute($params);
    $aktifCavus = (int)$stCavus->fetchColumn();

    // KPI ve ayrıntı listesi aynı işçi dönemlerini sayar; açık oturum tek
    // başına "içeride işçi" değildir. Kapalı oturumdaki çıkışsız açık dönem
    // ve tarihsel legacy_unresolved dönem eksiktir.
    $stDurum = $pdo->prepare(
        "SELECT
            SUM(CASE WHEN s.status = 'open' AND p.status = 'open' THEN 1 ELSE 0 END) AS acik,
            SUM(CASE WHEN p.status = 'legacy_unresolved' OR (s.status = 'closed' AND p.status = 'open') THEN 1 ELSE 0 END) AS eksik
           FROM daily_worker_work_periods p" . $join . "
          WHERE $whereSql AND p.exit_time IS NULL"
    );
    $stDurum->execute($params);
    $durumSayim = $stDurum->fetch();

    $whereTam = $where;
    $whereTam[] = "s.status = 'closed'";
    $whereTam[] = "NOT EXISTS (SELECT 1 FROM daily_worker_work_periods q
        WHERE q.session_id = s.id AND " . pdks_gunluk_faz8j_etkin_kosul($pdo, 'q') . " AND q.exit_time IS NULL
          AND q.status IN ('open','legacy_unresolved')" .
          ($workerTypeId !== null ? ' AND q.worker_type_id_snapshot = ?' : '') . ')';
    $parTam = $params;
    if ($workerTypeId !== null) $parTam[] = $workerTypeId;
    $stTam = $pdo->prepare("SELECT COUNT(DISTINCT s.id) FROM daily_worker_work_periods p" . $join . " WHERE " . implode(' AND ', $whereTam));
    $stTam->execute($parTam);
    $tamamlananMesai = (int)$stTam->fetchColumn();

    return [
        'toplam_calisan'          => $toplamKatilim,
        'fiziksel_kart_kullanimi' => $fizikselKart,
        'tip_dagilimi'            => $tipDagilimi,
        'aktif_cavus'             => $aktifCavus,
        'acik_mesai'              => (int)$durumSayim['acik'],
        'eksik_cikis_mesai'       => (int)$durumSayim['eksik'],
        'tamamlanan_mesai'        => $tamamlananMesai,
    ];
}

/**
 * İŞÇİ TİPİ DAĞILIMI (görev madde 7) — worker_types'tan DİNAMİK, yalnız
 * KADIN/ERKEK hardcode EDİLMEZ. sort_order'a göre sıralanır; seçili
 * dönemde HİÇ katılımı olmayan tip bile 0 ile GÖRÜNÜR (yönetim için
 * "bu tip hiç kullanılmadı" bilgisi de anlamlıdır, sessizce GİZLENMEZ).
 */
function pdks_rapor_isci_tipi_dagilimi(string $start, string $end, ?string $depo, ?int $foremanId, ?PDO $pdo = null, ?int $workerTypeId = null): array
{
    $pdo = $pdo ?? db();
    $kpi = pdks_rapor_operasyonel_kpi($start, $end, $depo, $foremanId, $workerTypeId, $pdo);
    $tipDagilimi = $kpi['tip_dagilimi'];
    $toplam = $kpi['toplam_calisan'];

    if ($workerTypeId !== null) {
        $stTipler = $pdo->prepare('SELECT id, code, name FROM worker_types WHERE id = ? ORDER BY sort_order ASC, name ASC');
        $stTipler->execute([$workerTypeId]);
        $tipler = $stTipler->fetchAll();
    } else {
        $tipler = $pdo->query("SELECT id, code, name FROM worker_types ORDER BY sort_order ASC, name ASC")->fetchAll();
    }
    $sonuc = [];
    foreach ($tipler as $t) {
        $ad = (string)$t['name'];
        $adet = $tipDagilimi[$ad] ?? 0;
        $sonuc[] = [
            'id' => (int)$t['id'], 'kod' => (string)$t['code'], 'ad' => $ad,
            'adet' => $adet, 'yuzde' => $toplam > 0 ? ($adet / $toplam) * 100 : 0.0,
        ];
        unset($tipDagilimi[$ad]);
    }
    // worker_types'ta artık bulunmayan (silinmiş/yeniden adlandırılmış) ama
    // geçmiş olay snapshot'larında hâlâ görünen bir ad varsa (tarihsel
    // bütünlük — görev madde 16) sessizce KAYBOLMAZ, listenin sonuna eklenir.
    foreach ($tipDagilimi as $ad => $adet) {
        $sonuc[] = ['id' => null, 'kod' => '', 'ad' => (string)$ad, 'adet' => $adet, 'yuzde' => $toplam > 0 ? ($adet / $toplam) * 100 : 0.0];
    }
    return $sonuc;
}

// =========================================================
// FİNANSAL KPI (görev madde 3/4) — PARA BİRİMİ ASLA TOPLANMAZ.
// =========================================================

/**
 * DÖNEM finansal özeti: work_date/payment_date aralığa göre filtrelenir.
 * "Güncel Cari Bakiye" burada YOKTUR — bkz. pdks_rapor_bakiye_toplu()
 * (kasıtlı olarak AYRI fonksiyon: dönem hareketi ile güncel borç FARKLI
 * kavramlardır, kullanıcının açık talimatı — karıştırılmasın diye kod
 * seviyesinde de AYRIŞTIRILDI).
 */
function pdks_rapor_finansal_kpi(string $start, string $end, ?string $depo, ?int $foremanId, ?PDO $pdo = null): array
{
    $pdo = $pdo ?? db();
    $sonuc = [];   // currency => ['hakedis_kurus'=>,'odeme_kurus'=>]

    $whereH = ["status = 'final'", 'work_date BETWEEN ? AND ?']; $parH = [$start, $end];
    if ($depo !== null && $depo !== '') { $whereH[] = 'depo = ?'; $parH[] = $depo; }
    if ($foremanId !== null) { $whereH[] = 'foreman_id = ?'; $parH[] = $foremanId; }
    $stH = $pdo->prepare("SELECT currency, total_amount FROM foreman_daily_entitlements WHERE " . implode(' AND ', $whereH));
    $stH->execute($parH);
    foreach ($stH->fetchAll() as $r) {
        $cur = (string)$r['currency'];
        if (!isset($sonuc[$cur])) $sonuc[$cur] = ['hakedis_kurus' => 0, 'odeme_kurus' => 0];
        $sonuc[$cur]['hakedis_kurus'] += pdks_hakedis_tl_kurus((string)$r['total_amount']);
    }

    // ⚠ foreman_payments'ta DEPO KOLONU YOK (Faz 5 şeması — bkz. dosya
    // başlığı, "Do not redesign existing modules"). Depo filtresi bu
    // yüzden yalnız hakediş tarafına uygulanır; ödeme tarafı depodan
    // bağımsız TÜM ödemeleri kapsar. Bu, Faz 5'in KENDİ, mevcut şema
    // sınırlamasıdır — Faz 6 onu GENİŞLETMEZ/DEĞİŞTİRMEZ.
    $whereP = ["status = 'valid'", 'payment_date BETWEEN ? AND ?']; $parP = [$start, $end];
    if ($foremanId !== null) { $whereP[] = 'foreman_id = ?'; $parP[] = $foremanId; }
    $stP = $pdo->prepare("SELECT currency, amount FROM foreman_payments WHERE " . implode(' AND ', $whereP));
    $stP->execute($parP);
    foreach ($stP->fetchAll() as $r) {
        $cur = (string)$r['currency'];
        if (!isset($sonuc[$cur])) $sonuc[$cur] = ['hakedis_kurus' => 0, 'odeme_kurus' => 0];
        $sonuc[$cur]['odeme_kurus'] += pdks_hakedis_tl_kurus((string)$r['amount']);
    }

    // Çavuş Ücreti Yöntem B — dönem hakedişine kapanışlar da girer (kullanıcı
    // cevabı: raporlar.php dönem göstergeleri B'yi İÇERSİN). Tarih filtresi
    // closure_date; depo filtresi UYGULANMAZ (bkz. pdks_rapor_bakiye_toplu()).
    if (pdks_gunluk_tablo_var($pdo, 'foreman_period_closures')) {
        $whereK = ["status = 'valid'", 'closure_date BETWEEN ? AND ?']; $parK = [$start, $end];
        if ($foremanId !== null) { $whereK[] = 'foreman_id = ?'; $parK[] = $foremanId; }
        $stK = $pdo->prepare("SELECT currency, amount FROM foreman_period_closures WHERE " . implode(' AND ', $whereK));
        $stK->execute($parK);
        foreach ($stK->fetchAll() as $r) {
            $cur = (string)$r['currency'];
            if (!isset($sonuc[$cur])) $sonuc[$cur] = ['hakedis_kurus' => 0, 'odeme_kurus' => 0];
            $sonuc[$cur]['hakedis_kurus'] += pdks_hakedis_tl_kurus((string)$r['amount']);
        }
    }

    foreach ($sonuc as $cur => &$s) {
        $s['net_kurus'] = $s['hakedis_kurus'] - $s['odeme_kurus'];
        $s['hakedis'] = pdks_hakedis_kurus_tl($s['hakedis_kurus']);
        $s['odeme']   = pdks_hakedis_kurus_tl($s['odeme_kurus']);
        $s['net']     = pdks_hakedis_kurus_tl($s['net_kurus']);
        $s['currency'] = $cur;
    }
    unset($s);
    return $sonuc;
}

/**
 * GÜNCEL (ŞU AN itibarıyla, TÜM ZAMANLARIN) cari bakiyesi — dönem
 * FİLTRESİNDEN BAĞIMSIZ. pdks_cari_bakiye()'NİN AYNI FORMÜLÜ (Σ KESİN
 * hakediş + Σ GEÇERLİ düzeltme - Σ GEÇERLİ ödeme, para birimi başına) —
 * yalnız TEK bir çavuş yerine, seçili foreman/depo kapsamındaki TÜM
 * hakediş/düzeltme/ödeme satırları ÜZERİNDEN, TEK SORGUYLA (dashboard
 * için N+1 pdks_cari_bakiye() çağrısı YOK — görev talimatı madde 33).
 *
 * ⚠ Faz 9D / H-03 kapanışı: "GÜNCEL bakiye" iddia eden HER fonksiyon AYNI
 * üç terimli formülü kullanmalı (görev talimatı madde 7/10) — bu
 * fonksiyon TAM OLARAK budur, bkz. pdks_cari_bakiye()'deki AYNI yorum.
 * Düzeltme tablosu henüz migrate edilmemişse (pdks_gunluk_tablo_var
 * false) o terim SESSİZCE 0'dır.
 */
function pdks_rapor_bakiye_toplu(?string $depo, ?int $foremanId, ?PDO $pdo = null): array
{
    $pdo = $pdo ?? db();
    $sonuc = [];

    $whereH = ["status = 'final'"]; $parH = [];
    if ($depo !== null && $depo !== '') { $whereH[] = 'depo = ?'; $parH[] = $depo; }
    if ($foremanId !== null) { $whereH[] = 'foreman_id = ?'; $parH[] = $foremanId; }
    $sqlH = "SELECT currency, total_amount FROM foreman_daily_entitlements" . ($whereH ? ' WHERE ' . implode(' AND ', $whereH) : '');
    $stH = $pdo->prepare($sqlH);
    $stH->execute($parH);
    foreach ($stH->fetchAll() as $r) {
        $cur = (string)$r['currency'];
        if (!isset($sonuc[$cur])) $sonuc[$cur] = ['hakedis_kurus' => 0, 'duzeltme_kurus' => 0, 'odeme_kurus' => 0];
        $sonuc[$cur]['hakedis_kurus'] += pdks_hakedis_tl_kurus((string)$r['total_amount']);
    }

    if (pdks_gunluk_tablo_var($pdo, 'foreman_entitlement_adjustments')) {
        $whereD = ["status = 'valid'"]; $parD = [];
        if ($foremanId !== null) { $whereD[] = 'foreman_id = ?'; $parD[] = $foremanId; }
        $sqlD = "SELECT currency, signed_amount FROM foreman_entitlement_adjustments" . ($whereD ? ' WHERE ' . implode(' AND ', $whereD) : '');
        $stD = $pdo->prepare($sqlD);
        $stD->execute($parD);
        foreach ($stD->fetchAll() as $r) {
            $cur = (string)$r['currency'];
            if (!isset($sonuc[$cur])) $sonuc[$cur] = ['hakedis_kurus' => 0, 'duzeltme_kurus' => 0, 'odeme_kurus' => 0];
            $sonuc[$cur]['duzeltme_kurus'] += pdks_hakedis_tl_kurus((string)$r['signed_amount']);
        }
    }

    $whereP = ["status = 'valid'"]; $parP = [];
    if ($foremanId !== null) { $whereP[] = 'foreman_id = ?'; $parP[] = $foremanId; }
    $sqlP = "SELECT currency, amount FROM foreman_payments" . ($whereP ? ' WHERE ' . implode(' AND ', $whereP) : '');
    $stP = $pdo->prepare($sqlP);
    $stP->execute($parP);
    foreach ($stP->fetchAll() as $r) {
        $cur = (string)$r['currency'];
        if (!isset($sonuc[$cur])) $sonuc[$cur] = ['hakedis_kurus' => 0, 'duzeltme_kurus' => 0, 'odeme_kurus' => 0];
        $sonuc[$cur]['odeme_kurus'] += pdks_hakedis_tl_kurus((string)$r['amount']);
    }

    // Çavuş Ücreti Yöntem B — dönem kapanışları cariye AYNI hakediş
    // formülüne (ALACAK) girer. Depo filtresi UYGULANMAZ: bir kapanış
    // birden çok gün/depoyu kapsayabilir, tekil depoya damgalanamaz.
    if (pdks_gunluk_tablo_var($pdo, 'foreman_period_closures')) {
        $whereK = ["status = 'valid'"]; $parK = [];
        if ($foremanId !== null) { $whereK[] = 'foreman_id = ?'; $parK[] = $foremanId; }
        $sqlK = "SELECT currency, amount FROM foreman_period_closures" . ($whereK ? ' WHERE ' . implode(' AND ', $whereK) : '');
        $stK = $pdo->prepare($sqlK);
        $stK->execute($parK);
        foreach ($stK->fetchAll() as $r) {
            $cur = (string)$r['currency'];
            if (!isset($sonuc[$cur])) $sonuc[$cur] = ['hakedis_kurus' => 0, 'duzeltme_kurus' => 0, 'odeme_kurus' => 0];
            $sonuc[$cur]['hakedis_kurus'] += pdks_hakedis_tl_kurus((string)$r['amount']);
        }
    }

    foreach ($sonuc as $cur => &$s) {
        $s['bakiye_kurus'] = $s['hakedis_kurus'] + $s['duzeltme_kurus'] - $s['odeme_kurus'];
        $s['hakedis']  = pdks_hakedis_kurus_tl($s['hakedis_kurus']);
        $s['duzeltme'] = pdks_hakedis_kurus_tl($s['duzeltme_kurus']);
        $s['odeme']    = pdks_hakedis_kurus_tl($s['odeme_kurus']);
        $s['bakiye']   = pdks_hakedis_kurus_tl($s['bakiye_kurus']);
        $s['durum'] = $s['bakiye_kurus'] > 0 ? 'borc' : ($s['bakiye_kurus'] < 0 ? 'avans' : 'kapali');
        $s['durum_etiket'] = match ($s['durum']) {
            'borc'  => 'Çavuşa Borcumuz',
            'avans' => 'Çavuş Avansı / Fazla Ödeme',
            default => 'Hesap Kapalı',
        };
        $s['currency'] = $cur;
    }
    unset($s);
    return $sonuc;
}

/**
 * TÜM (veya belirli) çavuşların TÜM-ZAMAN bakiyeleri — TEK GEÇİŞTE, foreman_id
 * başına AYRI pdks_cari_bakiye() ÇAĞRISI YOK (görev talimatı madde 33: "no
 * N+1 calls to balance helpers inside large loops"). Aynı Σhakediş-Σödeme
 * formülü, yalnız GROUP BY foreman_id ile.
 */
function pdks_rapor_cavus_bakiye_toplu(?array $foremanIds = null, ?PDO $pdo = null): array
{
    $pdo = $pdo ?? db();
    $sonuc = [];   // foreman_id => currency => ['hakedis_kurus'=>,'duzeltme_kurus'=>,'odeme_kurus'=>]

    $ph = '';
    if ($foremanIds !== null) {
        if ($foremanIds === []) return [];
        $ph = ' AND foreman_id IN (' . implode(',', array_fill(0, count($foremanIds), '?')) . ')';
    }

    $stH = $pdo->prepare("SELECT foreman_id, currency, total_amount FROM foreman_daily_entitlements WHERE status = 'final'" . $ph);
    $stH->execute($foremanIds ?? []);
    foreach ($stH->fetchAll() as $r) {
        $fid = (int)$r['foreman_id']; $cur = (string)$r['currency'];
        if (!isset($sonuc[$fid][$cur])) $sonuc[$fid][$cur] = ['hakedis_kurus' => 0, 'duzeltme_kurus' => 0, 'odeme_kurus' => 0];
        $sonuc[$fid][$cur]['hakedis_kurus'] += pdks_hakedis_tl_kurus((string)$r['total_amount']);
    }

    // ⚠ Faz 9D / H-03 kapanışı: AYNI üç terimli formül (bkz. pdks_cari_bakiye()
    // ve pdks_rapor_bakiye_toplu()'nun AYNI yorumu) — düzeltme tablosu henüz
    // migrate edilmemişse SESSİZCE atlanır.
    if (pdks_gunluk_tablo_var($pdo, 'foreman_entitlement_adjustments')) {
        $stD = $pdo->prepare("SELECT foreman_id, currency, signed_amount FROM foreman_entitlement_adjustments WHERE status = 'valid'" . $ph);
        $stD->execute($foremanIds ?? []);
        foreach ($stD->fetchAll() as $r) {
            $fid = (int)$r['foreman_id']; $cur = (string)$r['currency'];
            if (!isset($sonuc[$fid][$cur])) $sonuc[$fid][$cur] = ['hakedis_kurus' => 0, 'duzeltme_kurus' => 0, 'odeme_kurus' => 0];
            $sonuc[$fid][$cur]['duzeltme_kurus'] += pdks_hakedis_tl_kurus((string)$r['signed_amount']);
        }
    }

    $stP = $pdo->prepare("SELECT foreman_id, currency, amount FROM foreman_payments WHERE status = 'valid'" . $ph);
    $stP->execute($foremanIds ?? []);
    foreach ($stP->fetchAll() as $r) {
        $fid = (int)$r['foreman_id']; $cur = (string)$r['currency'];
        if (!isset($sonuc[$fid][$cur])) $sonuc[$fid][$cur] = ['hakedis_kurus' => 0, 'duzeltme_kurus' => 0, 'odeme_kurus' => 0];
        $sonuc[$fid][$cur]['odeme_kurus'] += pdks_hakedis_tl_kurus((string)$r['amount']);
    }

    // Çavuş Ücreti Yöntem B — bkz. pdks_rapor_bakiye_toplu()'nun AYNI yorumu.
    if (pdks_gunluk_tablo_var($pdo, 'foreman_period_closures')) {
        $stK = $pdo->prepare("SELECT foreman_id, currency, amount FROM foreman_period_closures WHERE status = 'valid'" . $ph);
        $stK->execute($foremanIds ?? []);
        foreach ($stK->fetchAll() as $r) {
            $fid = (int)$r['foreman_id']; $cur = (string)$r['currency'];
            if (!isset($sonuc[$fid][$cur])) $sonuc[$fid][$cur] = ['hakedis_kurus' => 0, 'duzeltme_kurus' => 0, 'odeme_kurus' => 0];
            $sonuc[$fid][$cur]['hakedis_kurus'] += pdks_hakedis_tl_kurus((string)$r['amount']);
        }
    }

    foreach ($sonuc as $fid => &$curMap) {
        foreach ($curMap as $cur => &$s) {
            $s['bakiye_kurus'] = $s['hakedis_kurus'] + $s['duzeltme_kurus'] - $s['odeme_kurus'];
            $s['hakedis']  = pdks_hakedis_kurus_tl($s['hakedis_kurus']);
            $s['duzeltme'] = pdks_hakedis_kurus_tl($s['duzeltme_kurus']);
            $s['odeme']    = pdks_hakedis_kurus_tl($s['odeme_kurus']);
            $s['bakiye']   = pdks_hakedis_kurus_tl($s['bakiye_kurus']);
            $s['durum'] = $s['bakiye_kurus'] > 0 ? 'borc' : ($s['bakiye_kurus'] < 0 ? 'avans' : 'kapali');
            $s['durum_etiket'] = match ($s['durum']) {
                'borc'  => 'Çavuşa Borcumuz',
                'avans' => 'Çavuş Avansı / Fazla Ödeme',
                default => 'Hesap Kapalı',
            };
            $s['currency'] = $cur;
        }
        unset($s);
    }
    unset($curMap);
    return $sonuc;
}

// =========================================================
// GÜNLÜK TREND (görev madde 5) — aralıktaki HER gün, boş günler de dahil
// (sessiz bir gün hata gibi GÖRÜNMEMELİ — görev madde 19).
// =========================================================

function pdks_rapor_gunluk_trend(string $start, string $end, ?string $depo, ?int $foremanId, ?int $workerTypeId, ?PDO $pdo = null): array
{
    $pdo = $pdo ?? db();
    $gunler = [];
    $cursor = $start;
    while (strtotime($cursor) <= strtotime($end)) {
        $gunler[$cursor] = [
            'tarih' => $cursor, 'toplam_calisan' => 0, 'aktif_cavus' => 0, 'eksik_cikis' => 0,
            'hakedis' => [], 'odeme' => [], 'net' => [],
        ];
        $cursor = date('Y-m-d', strtotime($cursor . ' +1 day'));
    }

    // ⚠ FAZ 8A (görev talimatı §21): şema hazırsa günlük "toplam_calisan"
    // (İşçi Katılımı) `daily_worker_work_periods` satır sayısıdır — eski
    // `SELECT DISTINCT worker_card_id, work_date_snapshot` deseni AYNI kart
    // AYNI gün iki kez kullanıldığında (Faz 8A same-day reuse) BİR sayardı,
    // bu YANLIŞTI. Eksik çıkış kapalı oturumdaki çıkışsız açık dönem veya
    // tarihsel legacy_unresolved dönemdir.
    if (pdks_gunluk_faz8a_sema_hazir($pdo)) {
        $whereP = ['p.work_date_snapshot BETWEEN ? AND ?', pdks_gunluk_faz8j_etkin_kosul($pdo, 'p')]; $parP = [$start, $end];
        $joinP = ' JOIN daily_work_sessions s ON s.id = p.session_id';
        if ($depo !== null && $depo !== '') { $whereP[] = 'p.depo_snapshot = ?'; $parP[] = $depo; }
        if ($workerTypeId !== null) { $whereP[] = 'p.worker_type_id_snapshot = ?'; $parP[] = $workerTypeId; }
        if ($foremanId !== null) { $whereP[] = 's.foreman_id = ?'; $parP[] = $foremanId; }
        $stGunP = $pdo->prepare("SELECT p.work_date_snapshot AS gun, COUNT(*) AS n FROM daily_worker_work_periods p" . $joinP . " WHERE " . implode(' AND ', $whereP) . " GROUP BY p.work_date_snapshot");
        $stGunP->execute($parP);
        foreach ($stGunP->fetchAll() as $r) {
            if (isset($gunler[$r['gun']])) $gunler[$r['gun']]['toplam_calisan'] = (int)$r['n'];
        }
        $whereEk = $whereP;
        $whereEk[] = "(p.status = 'legacy_unresolved' OR (s.status = 'closed' AND p.status = 'open'))";
        $whereEk[] = 'p.exit_time IS NULL';
        $stEkP = $pdo->prepare("SELECT p.work_date_snapshot AS gun, COUNT(*) AS n FROM daily_worker_work_periods p" . $joinP . " WHERE " . implode(' AND ', $whereEk) . " GROUP BY p.work_date_snapshot");
        $stEkP->execute($parP);
        foreach ($stEkP->fetchAll() as $r) {
            if (isset($gunler[$r['gun']])) $gunler[$r['gun']]['eksik_cikis'] = (int)$r['n'];
        }
    } else {

    $whereEv = ["event_type = 'GIRIS'", 'work_date_snapshot BETWEEN ? AND ?']; $parEv = [$start, $end];
    $joinEv = '';
    if ($depo !== null && $depo !== '') { $whereEv[] = 'depo_snapshot = ?'; $parEv[] = $depo; }
    if ($workerTypeId !== null) { $whereEv[] = 'worker_type_id_snapshot = ?'; $parEv[] = $workerTypeId; }
    if ($foremanId !== null) {
        $joinEv = ' JOIN daily_work_sessions s ON s.id = daily_worker_card_events.session_id';
        $whereEv[] = 's.foreman_id = ?'; $parEv[] = $foremanId;
    }
    $stGun = $pdo->prepare(
        "SELECT work_date_snapshot AS gun, COUNT(*) AS n FROM (
            SELECT DISTINCT worker_card_id, work_date_snapshot
              FROM daily_worker_card_events" . $joinEv . "
             WHERE " . implode(' AND ', $whereEv) . "
         ) x GROUP BY work_date_snapshot"
    );
    $stGun->execute($parEv);
    foreach ($stGun->fetchAll() as $r) {
        if (isset($gunler[$r['gun']])) $gunler[$r['gun']]['toplam_calisan'] = (int)$r['n'];
    }

    $whereEksik = ["g.event_type = 'GIRIS'", 'g.work_date_snapshot BETWEEN ? AND ?', "s.status = 'closed'"]; $parEksik = [$start, $end];
    $joinEksik = ' JOIN daily_work_sessions s ON s.id = g.session_id';
    if ($depo !== null && $depo !== '') { $whereEksik[] = 'g.depo_snapshot = ?'; $parEksik[] = $depo; }
    if ($workerTypeId !== null) { $whereEksik[] = 'g.worker_type_id_snapshot = ?'; $parEksik[] = $workerTypeId; }
    if ($foremanId !== null) { $whereEksik[] = 's.foreman_id = ?'; $parEksik[] = $foremanId; }
    $stEksik = $pdo->prepare(
        "SELECT work_date_snapshot AS gun, COUNT(*) AS n FROM (
            SELECT DISTINCT g.worker_card_id, g.work_date_snapshot
              FROM daily_worker_card_events g" . $joinEksik . "
             WHERE " . implode(' AND ', $whereEksik) . "
               AND NOT EXISTS (
                    SELECT 1 FROM daily_worker_card_events c
                     WHERE c.session_id = g.session_id AND c.worker_card_id = g.worker_card_id AND c.event_type = 'CIKIS'
               )
         ) x GROUP BY work_date_snapshot"
    );
    $stEksik->execute($parEksik);
    foreach ($stEksik->fetchAll() as $r) {
        if (isset($gunler[$r['gun']])) $gunler[$r['gun']]['eksik_cikis'] = (int)$r['n'];
    }
    }

    if (pdks_gunluk_faz8a_sema_hazir($pdo)) {
        $stCavus = $pdo->prepare("SELECT p.work_date_snapshot AS gun, COUNT(DISTINCT s.foreman_id) AS n FROM daily_worker_work_periods p" . $joinP . " WHERE " . implode(' AND ', $whereP) . " GROUP BY p.work_date_snapshot");
        $stCavus->execute($parP);
    } elseif ($workerTypeId !== null) {
        $whereC = ["g.event_type = 'GIRIS'", 'g.work_date_snapshot BETWEEN ? AND ?', 'g.worker_type_id_snapshot = ?'];
        $parC = [$start, $end, $workerTypeId];
        if ($depo !== null && $depo !== '') { $whereC[] = 'g.depo_snapshot = ?'; $parC[] = $depo; }
        if ($foremanId !== null) { $whereC[] = 's.foreman_id = ?'; $parC[] = $foremanId; }
        $stCavus = $pdo->prepare("SELECT g.work_date_snapshot AS gun, COUNT(DISTINCT s.foreman_id) AS n FROM daily_worker_card_events g JOIN daily_work_sessions s ON s.id = g.session_id WHERE " . implode(' AND ', $whereC) . ' GROUP BY g.work_date_snapshot');
        $stCavus->execute($parC);
    } else {
        $whereS = ['work_date BETWEEN ? AND ?']; $parS = [$start, $end];
        if ($depo !== null && $depo !== '') { $whereS[] = 'depo = ?'; $parS[] = $depo; }
        if ($foremanId !== null) { $whereS[] = 'foreman_id = ?'; $parS[] = $foremanId; }
        $stCavus = $pdo->prepare("SELECT work_date AS gun, COUNT(DISTINCT foreman_id) AS n FROM daily_work_sessions WHERE " . implode(' AND ', $whereS) . " GROUP BY work_date");
        $stCavus->execute($parS);
    }
    foreach ($stCavus->fetchAll() as $r) {
        if (isset($gunler[$r['gun']])) $gunler[$r['gun']]['aktif_cavus'] = (int)$r['n'];
    }

    $whereH = ["status = 'final'", 'work_date BETWEEN ? AND ?']; $parH = [$start, $end];
    if ($depo !== null && $depo !== '') { $whereH[] = 'depo = ?'; $parH[] = $depo; }
    if ($foremanId !== null) { $whereH[] = 'foreman_id = ?'; $parH[] = $foremanId; }
    $stH = $pdo->prepare("SELECT work_date AS gun, currency, total_amount FROM foreman_daily_entitlements WHERE " . implode(' AND ', $whereH));
    $stH->execute($parH);
    $hakedisKurusGunCur = [];
    foreach ($stH->fetchAll() as $r) {
        $hakedisKurusGunCur[$r['gun']][$r['currency']] = ($hakedisKurusGunCur[$r['gun']][$r['currency']] ?? 0) + pdks_hakedis_tl_kurus((string)$r['total_amount']);
    }

    // Çavuş Ücreti Yöntem B — gün anahtarı closure_date; depo filtresi YOK.
    if (pdks_gunluk_tablo_var($pdo, 'foreman_period_closures')) {
        $whereK = ["status = 'valid'", 'closure_date BETWEEN ? AND ?']; $parK = [$start, $end];
        if ($foremanId !== null) { $whereK[] = 'foreman_id = ?'; $parK[] = $foremanId; }
        $stK = $pdo->prepare("SELECT closure_date AS gun, currency, amount FROM foreman_period_closures WHERE " . implode(' AND ', $whereK));
        $stK->execute($parK);
        foreach ($stK->fetchAll() as $r) {
            $hakedisKurusGunCur[$r['gun']][$r['currency']] = ($hakedisKurusGunCur[$r['gun']][$r['currency']] ?? 0) + pdks_hakedis_tl_kurus((string)$r['amount']);
        }
    }

    // ⚠ Depo filtresi ödeme tarafına uygulanmaz (bkz. pdks_rapor_finansal_kpi() notu — foreman_payments'ta depo kolonu yok).
    $whereP = ["status = 'valid'", 'payment_date BETWEEN ? AND ?']; $parP = [$start, $end];
    if ($foremanId !== null) { $whereP[] = 'foreman_id = ?'; $parP[] = $foremanId; }
    $stP = $pdo->prepare("SELECT payment_date AS gun, currency, amount FROM foreman_payments WHERE " . implode(' AND ', $whereP));
    $stP->execute($parP);
    $odemeKurusGunCur = [];
    foreach ($stP->fetchAll() as $r) {
        $odemeKurusGunCur[$r['gun']][$r['currency']] = ($odemeKurusGunCur[$r['gun']][$r['currency']] ?? 0) + pdks_hakedis_tl_kurus((string)$r['amount']);
    }

    foreach ($gunler as $gun => &$g) {
        $paraBirimleri = array_unique(array_merge(array_keys($hakedisKurusGunCur[$gun] ?? []), array_keys($odemeKurusGunCur[$gun] ?? [])));
        foreach ($paraBirimleri as $cur) {
            $hk = $hakedisKurusGunCur[$gun][$cur] ?? 0;
            $ok = $odemeKurusGunCur[$gun][$cur] ?? 0;
            $g['hakedis'][$cur] = pdks_hakedis_kurus_tl($hk);
            $g['odeme'][$cur]   = pdks_hakedis_kurus_tl($ok);
            $g['net'][$cur]     = pdks_hakedis_kurus_tl($hk - $ok);
        }
    }
    unset($g);

    return array_values($gunler);
}

// =========================================================
// ÇAVUŞ BAZLI ÖZET (görev madde 6) — N+1 YOK, TEK GEÇİŞTE toplu sorgular.
// =========================================================

function pdks_rapor_cavus_ozeti(string $start, string $end, ?string $depo, ?int $foremanId, ?int $workerTypeId, ?PDO $pdo = null): array
{
    $pdo = $pdo ?? db();

    $faz8a = pdks_gunluk_faz8a_sema_hazir($pdo);
    $whereS = ['work_date BETWEEN ? AND ?']; $parS = [$start, $end];
    if ($depo !== null && $depo !== '') { $whereS[] = 'depo = ?'; $parS[] = $depo; }
    if ($foremanId !== null) { $whereS[] = 'foreman_id = ?'; $parS[] = $foremanId; }
    if ($workerTypeId !== null) {
        $whereS[] = $faz8a
            ? 'EXISTS (SELECT 1 FROM daily_worker_work_periods p WHERE p.session_id = daily_work_sessions.id AND ' . pdks_gunluk_faz8j_etkin_kosul($pdo, 'p') . ' AND p.worker_type_id_snapshot = ?)'
            : "EXISTS (SELECT 1 FROM daily_worker_card_events g WHERE g.session_id = daily_work_sessions.id AND g.event_type = 'GIRIS' AND g.worker_type_id_snapshot = ?)";
        $parS[] = $workerTypeId;
    }
    $stS = $pdo->prepare("SELECT id, foreman_id FROM daily_work_sessions WHERE " . implode(' AND ', $whereS));
    $stS->execute($parS);
    $sessionRows = $stS->fetchAll();
    if (!$sessionRows) return [];

    $sessionIds = array_map(fn($r) => (int)$r['id'], $sessionRows);
    $sidToFid = [];
    foreach ($sessionRows as $r) $sidToFid[(int)$r['id']] = (int)$r['foreman_id'];
    $ph = implode(',', array_fill(0, count($sessionIds), '?'));

    // Çalışılan gün (benzersiz work_date, session üzerinden çavuşa bağlı).
    $calisilanGun = [];   // foreman_id => set(work_date)
    $stCg = $pdo->prepare("SELECT foreman_id, work_date FROM daily_work_sessions WHERE id IN ($ph)");
    $stCg->execute($sessionIds);
    foreach ($stCg->fetchAll() as $r) $calisilanGun[(int)$r['foreman_id']][(string)$r['work_date']] = true;

    // ⚠ FAZ 8A (görev talimatı §21/§49): şema hazırsa "toplam işçi" bir
    // çavuşun KATILIM (dönem) sayısıdır — aynı kart aynı gün İKİ kez o
    // çavuşta kullanıldıysa İKİ katılım. Eski DISTINCT kart×gün deseni bunu
    // BİR sayardı (Faz 8A'nın same-day reuse'uyla artık YANLIŞ).
    if ($faz8a) {
        $whereP = ["session_id IN ($ph)", pdks_gunluk_faz8j_etkin_kosul($pdo)]; $parP = $sessionIds;
        if ($workerTypeId !== null) { $whereP[] = 'worker_type_id_snapshot = ?'; $parP[] = $workerTypeId; }
        $stP = $pdo->prepare("SELECT session_id, worker_type_name_snapshot AS tip, COUNT(*) AS n FROM daily_worker_work_periods WHERE " . implode(' AND ', $whereP) . " GROUP BY session_id, worker_type_name_snapshot");
        $stP->execute($parP);
        $toplamIsci = []; $tipKirilimi = [];
        foreach ($stP->fetchAll() as $r) {
            $fid = $sidToFid[(int)$r['session_id']] ?? null;
            if ($fid === null) continue;
            $toplamIsci[$fid] = ($toplamIsci[$fid] ?? 0) + (int)$r['n'];
            $tipKirilimi[$fid][$r['tip']] = ($tipKirilimi[$fid][$r['tip']] ?? 0) + (int)$r['n'];
        }
        $whereEkP = ["p.session_id IN ($ph)", pdks_gunluk_faz8j_etkin_kosul($pdo, 'p'), "(p.status = 'legacy_unresolved' OR (s.status = 'closed' AND p.status = 'open'))", 'p.exit_time IS NULL'];
        $parEkP = $sessionIds;
        if ($workerTypeId !== null) { $whereEkP[] = 'p.worker_type_id_snapshot = ?'; $parEkP[] = $workerTypeId; }
        $stEksikP = $pdo->prepare("SELECT p.session_id, COUNT(*) AS n FROM daily_worker_work_periods p JOIN daily_work_sessions s ON s.id = p.session_id WHERE " . implode(' AND ', $whereEkP) . " GROUP BY p.session_id");
        $stEksikP->execute($parEkP);
        $eksikCikis = [];
        foreach ($stEksikP->fetchAll() as $r) {
            $fid = $sidToFid[(int)$r['session_id']] ?? null;
            if ($fid === null) continue;
            $eksikCikis[$fid] = ($eksikCikis[$fid] ?? 0) + (int)$r['n'];
        }
    } else {

    // İşçi/tip kırılımı + toplam (benzersiz kart × gün, session_id → foreman_id eşlemesiyle).
    $whereEv = ["event_type = 'GIRIS'", "session_id IN ($ph)"]; $parEv = $sessionIds;
    if ($workerTypeId !== null) { $whereEv[] = 'worker_type_id_snapshot = ?'; $parEv[] = $workerTypeId; }
    $stEv = $pdo->prepare(
        "SELECT session_id, worker_card_id, work_date_snapshot, worker_type_name_snapshot AS tip
           FROM daily_worker_card_events WHERE " . implode(' AND ', $whereEv)
    );
    $stEv->execute($parEv);
    $gorulenKartGun = [];   // foreman_id => "cardid|gun" => tip  (DISTINCT güvencesi)
    foreach ($stEv->fetchAll() as $r) {
        $fid = $sidToFid[(int)$r['session_id']] ?? null;
        if ($fid === null) continue;
        $anahtar = $r['worker_card_id'] . '|' . $r['work_date_snapshot'];
        $gorulenKartGun[$fid][$anahtar] = (string)$r['tip'];
    }
    $toplamIsci = []; $tipKirilimi = [];
    foreach ($gorulenKartGun as $fid => $liste) {
        $toplamIsci[$fid] = count($liste);
        foreach ($liste as $tip) $tipKirilimi[$fid][$tip] = ($tipKirilimi[$fid][$tip] ?? 0) + 1;
    }

    // Eksik çıkış (benzersiz kart × gün, GİRİŞ var ÇIKIŞ yok).
    $stEksik = $pdo->prepare(
        "SELECT g.session_id, COUNT(*) AS n FROM (
            SELECT DISTINCT g.session_id, g.worker_card_id, g.work_date_snapshot
              FROM daily_worker_card_events g
             JOIN daily_work_sessions s ON s.id = g.session_id
             WHERE g.event_type = 'GIRIS' AND s.status = 'closed' AND g.session_id IN ($ph)" .
               ($workerTypeId !== null ? ' AND g.worker_type_id_snapshot = ?' : '') . "
               AND NOT EXISTS (
                    SELECT 1 FROM daily_worker_card_events c
                     WHERE c.session_id = g.session_id AND c.worker_card_id = g.worker_card_id AND c.event_type = 'CIKIS'
               )
         ) g GROUP BY g.session_id"
    );
    $stEksik->execute($workerTypeId !== null ? array_merge($sessionIds, [$workerTypeId]) : $sessionIds);
    $eksikCikis = [];   // foreman_id => n
    foreach ($stEksik->fetchAll() as $r) {
        $fid = $sidToFid[(int)$r['session_id']] ?? null;
        if ($fid === null) continue;
        $eksikCikis[$fid] = ($eksikCikis[$fid] ?? 0) + (int)$r['n'];
    }
    }

    $foremanIds = array_values(array_unique(array_map(fn($r) => (int)$r['foreman_id'], $sessionRows)));

    // Dönem hakediş/ödeme — foreman bazlı, para birimi ayrı.
    $donemHakedis = []; $donemOdeme = [];
    $fph = implode(',', array_fill(0, count($foremanIds), '?'));
    $whereH = ["status = 'final'", 'work_date BETWEEN ? AND ?', "foreman_id IN ($fph)"];
    $parH = array_merge([$start, $end], $foremanIds);
    if ($depo !== null && $depo !== '') { $whereH[] = 'depo = ?'; $parH[] = $depo; }
    $stH = $pdo->prepare("SELECT foreman_id, currency, total_amount FROM foreman_daily_entitlements WHERE " . implode(' AND ', $whereH));
    $stH->execute($parH);
    foreach ($stH->fetchAll() as $r) {
        $fid = (int)$r['foreman_id']; $cur = (string)$r['currency'];
        $donemHakedis[$fid][$cur] = ($donemHakedis[$fid][$cur] ?? 0) + pdks_hakedis_tl_kurus((string)$r['total_amount']);
    }
    $stP = $pdo->prepare("SELECT foreman_id, currency, amount FROM foreman_payments WHERE status = 'valid' AND payment_date BETWEEN ? AND ? AND foreman_id IN ($fph)");
    $stP->execute(array_merge([$start, $end], $foremanIds));
    foreach ($stP->fetchAll() as $r) {
        $fid = (int)$r['foreman_id']; $cur = (string)$r['currency'];
        $donemOdeme[$fid][$cur] = ($donemOdeme[$fid][$cur] ?? 0) + pdks_hakedis_tl_kurus((string)$r['amount']);
    }

    // Çavuş Ücreti Yöntem B — dönem hakedişine kapanışlar da girer; tarih
    // filtresi closure_date, depo filtresi UYGULANMAZ.
    if (pdks_gunluk_tablo_var($pdo, 'foreman_period_closures')) {
        $stK = $pdo->prepare("SELECT foreman_id, currency, amount FROM foreman_period_closures WHERE status = 'valid' AND closure_date BETWEEN ? AND ? AND foreman_id IN ($fph)");
        $stK->execute(array_merge([$start, $end], $foremanIds));
        foreach ($stK->fetchAll() as $r) {
            $fid = (int)$r['foreman_id']; $cur = (string)$r['currency'];
            $donemHakedis[$fid][$cur] = ($donemHakedis[$fid][$cur] ?? 0) + pdks_hakedis_tl_kurus((string)$r['amount']);
        }
    }

    $guncelBakiye = pdks_rapor_cavus_bakiye_toplu($foremanIds, $pdo);

    $stF = $pdo->prepare("SELECT id, code, name, is_active FROM foremen WHERE id IN ($fph) ORDER BY name ASC");
    $stF->execute($foremanIds);
    $foremenler = $stF->fetchAll();

    $sonuc = [];
    foreach ($foremenler as $f) {
        $fid = (int)$f['id'];
        $hkArr = []; foreach (($donemHakedis[$fid] ?? []) as $cur => $k) $hkArr[$cur] = pdks_hakedis_kurus_tl($k);
        $odArr = []; foreach (($donemOdeme[$fid] ?? []) as $cur => $k) $odArr[$cur] = pdks_hakedis_kurus_tl($k);
        $sonuc[] = [
            'foreman' => $f,
            'calisilan_gun' => count($calisilanGun[$fid] ?? []),
            'toplam_isci' => $toplamIsci[$fid] ?? 0,
            'tip_dagilimi' => $tipKirilimi[$fid] ?? [],
            'eksik_cikis' => $eksikCikis[$fid] ?? 0,
            'donem_hakedis' => $hkArr,
            'donem_odeme' => $odArr,
            'guncel_bakiye' => $guncelBakiye[$fid] ?? [],
        ];
    }
    usort($sonuc, fn($a, $b) => strcmp((string)$a['foreman']['name'], (string)$b['foreman']['name']));
    return $sonuc;
}

// =========================================================
// ÇAVUŞ CARİ SIRALAMASI (görev madde 9) — GÜNCEL (tüm-zaman) bakiye,
// para birimi başına AYRI liste, pozitif borç AZALAN sırada.
// =========================================================

function pdks_rapor_cavus_bakiye_siralamasi(?string $depo, ?int $foremanId, ?PDO $pdo = null): array
{
    $pdo = $pdo ?? db();

    // Hangi çavuşların en az bir hakediş/ödeme hareketi var? (depo filtresi
    // yalnız hakediş tarafına — foreman_payments'ta depo kolonu YOK, bkz.
    // pdks_rapor_finansal_kpi() notu.)
    $whereH = ["e.status = 'final'"]; $parH = [];
    if ($depo !== null && $depo !== '') { $whereH[] = 'e.depo = ?'; $parH[] = $depo; }
    if ($foremanId !== null) { $whereH[] = 'e.foreman_id = ?'; $parH[] = $foremanId; }
    $sqlIdsH = "SELECT DISTINCT e.foreman_id FROM foreman_daily_entitlements e WHERE " . implode(' AND ', $whereH);

    $wp = "p.status = 'valid'" . ($foremanId !== null ? ' AND p.foreman_id = ?' : '');
    $parP = $foremanId !== null ? [$foremanId] : [];
    $sqlIdsP = "SELECT DISTINCT p.foreman_id FROM foreman_payments p WHERE $wp";

    $stIds = $pdo->prepare("$sqlIdsH UNION $sqlIdsP");
    $stIds->execute(array_merge($parH, $parP));
    $foremanIds = array_map('intval', array_column($stIds->fetchAll(), 'foreman_id'));
    if (!$foremanIds) return [];

    $bakiyeler = pdks_rapor_cavus_bakiye_toplu($foremanIds, $pdo);
    // ⚠ depo filtresi TÜM-ZAMAN bakiyesine de uygulanmalı (yalnız listeleme
    // kapsamına DEĞİL) — pdks_rapor_cavus_bakiye_toplu() depo bilmez
    // (tasarım gereği, foreman bazlı toplu), bu yüzden depo filtreliyken
    // bakiye AYRICA pdks_rapor_bakiye_toplu(depo, foremanId) ile TEK TEK
    // değil, foreman başına YİNE toplu biçimde yeniden hesaplanır.
    if ($depo !== null && $depo !== '') {
        $bakiyeler = [];
        foreach ($foremanIds as $fid) {
            $bakiyeler[$fid] = pdks_rapor_bakiye_toplu($depo, $fid, $pdo);
        }
    }

    $ph = implode(',', array_fill(0, count($foremanIds), '?'));
    $stF = $pdo->prepare("SELECT id, code, name, is_active FROM foremen WHERE id IN ($ph)");
    $stF->execute($foremanIds);
    $foremenMap = [];
    foreach ($stF->fetchAll() as $f) $foremenMap[(int)$f['id']] = $f;

    $paraBazinda = [];   // currency => [ ['foreman'=>,'hakedis'=>,'odeme'=>,'bakiye'=>,'bakiye_kurus'=>,'durum'=>,'durum_etiket'=>], ... ]
    foreach ($foremanIds as $fid) {
        if (!isset($foremenMap[$fid])) continue;
        foreach (($bakiyeler[$fid] ?? []) as $cur => $b) {
            $paraBazinda[$cur][] = array_merge($b, ['foreman' => $foremenMap[$fid]]);
        }
    }
    foreach ($paraBazinda as $cur => &$liste) {
        usort($liste, fn($a, $b) => $b['bakiye_kurus'] <=> $a['bakiye_kurus']);
    }
    unset($liste);
    return $paraBazinda;
}

// =========================================================
// İSTİSNALAR (görev madde 8) — aralık bazlı, GÜNDE BİR N+1 sorgu YOK
// (pdks_gunluk_eksik_cikislar() TEK GÜN alır; burada TÜM aralık TEK
// sorguda — AYNI iş kuralı/JOIN deseni, yalnız work_date yerine BETWEEN).
// =========================================================

function pdks_rapor_eksik_cikislar_araligi(string $start, string $end, ?string $depo, ?int $foremanId, ?PDO $pdo = null, ?int $workerTypeId = null): array
{
    return pdks_rapor_istisna_satirlari($start, $end, $depo, $foremanId, 'closed', $pdo, $workerTypeId);
}

function pdks_rapor_acik_mesailer_araligi(string $start, string $end, ?string $depo, ?int $foremanId, ?PDO $pdo = null, ?int $workerTypeId = null): array
{
    return pdks_rapor_istisna_satirlari($start, $end, $depo, $foremanId, 'open', $pdo, $workerTypeId);
}

/**
 * Ortak gövde — 'closed' → kapalı oturumdaki çıkışsız açık dönemler ve
 * oturum durumundan bağımsız tarihsel legacy_unresolved dönemler;
 * 'open' → açık oturumda hâlâ İÇERİDE olan çıkışsız açık dönemler.
 * UYDURMA ÇIKIŞ YOK, oturum OTOMATİK KAPATILMAZ (görev talimatı).
 */
function pdks_rapor_istisna_satirlari(string $start, string $end, ?string $depo, ?int $foremanId, string $oturumDurumu, ?PDO $pdo = null, ?int $workerTypeId = null): array
{
    $pdo = $pdo ?? db();

    // Faz 8A: eksik çıkışın doğruluk kaynağı tek tek mesai dönemleridir.
    // Aynı kart aynı oturumda kapanıp yeniden açılmış olabilir; event bazlı
    // "herhangi bir ÇIKIŞ var mı" kontrolü bu ikinci açık dönemi gizleyemez.
    if (pdks_gunluk_faz8a_sema_hazir($pdo)) {
        $where = [
            'p.work_date_snapshot BETWEEN ? AND ?',
            pdks_gunluk_faz8j_etkin_kosul($pdo, 'p'),
            $oturumDurumu === 'open'
                ? "s.status = 'open' AND p.status = 'open'"
                : "(p.status = 'legacy_unresolved' OR (s.status = 'closed' AND p.status = 'open'))",
            'p.exit_time IS NULL',
        ];
        $params = [$start, $end];

        if ($depo !== null && $depo !== '') {
            $where[] = 'p.depo_snapshot = ?';
            $params[] = $depo;
        }
        if ($foremanId !== null) {
            $where[] = 's.foreman_id = ?';
            $params[] = $foremanId;
        }
        if ($workerTypeId !== null) {
            $where[] = 'p.worker_type_id_snapshot = ?';
            $params[] = $workerTypeId;
        }

        $st = $pdo->prepare(
            "SELECT p.session_id, p.worker_card_id, w.card_no,
                    p.worker_type_name_snapshot AS tip,
                    p.entry_time AS giris_saat,
                    p.work_date_snapshot AS tarih,
                    p.depo_snapshot AS depo,
                    s.status AS oturum_durumu,
                    s.notes AS kapanis_notu,
                    s.foreman_name_snapshot AS cavus_adi
               FROM daily_worker_work_periods p
               JOIN daily_work_sessions s ON s.id = p.session_id
               JOIN worker_cards w ON w.id = p.worker_card_id
              WHERE " . implode(' AND ', $where) . "
              ORDER BY p.work_date_snapshot DESC, p.entry_time ASC"
        );
        $st->execute($params);
        $satirlar = $st->fetchAll();

        foreach ($satirlar as &$r) {
            $r['oturum_kapali_mesaji'] =
                ($r['oturum_durumu'] === 'closed')
                    ? 'Mesai eksik çıkışla kapatıldı.'
                    : null;
        }
        unset($r);

        return $satirlar;
    }

    // Faz 8A migrasyonu öncesindeki legacy davranış.
    $where = ['g.event_type = \'GIRIS\'', 'g.work_date_snapshot BETWEEN ? AND ?', 's.status = ?'];
    $params = [$start, $end, $oturumDurumu];

    if ($depo !== null && $depo !== '') {
        $where[] = 'g.depo_snapshot = ?';
        $params[] = $depo;
    }
    if ($foremanId !== null) {
        $where[] = 's.foreman_id = ?';
        $params[] = $foremanId;
    }
    if ($workerTypeId !== null) {
        $where[] = 'g.worker_type_id_snapshot = ?';
        $params[] = $workerTypeId;
    }

    $st = $pdo->prepare(
        "SELECT g.session_id, g.worker_card_id, w.card_no, g.worker_type_name_snapshot AS tip,
                g.server_event_time AS giris_saat, g.work_date_snapshot AS tarih, g.depo_snapshot AS depo,
                s.status AS oturum_durumu, s.notes AS kapanis_notu, s.foreman_name_snapshot AS cavus_adi
           FROM daily_worker_card_events g
           JOIN daily_work_sessions s ON s.id = g.session_id
           JOIN worker_cards w ON w.id = g.worker_card_id
          WHERE " . implode(' AND ', $where) . "
            AND NOT EXISTS (
                 SELECT 1 FROM daily_worker_card_events c
                  WHERE c.session_id = g.session_id
                    AND c.worker_card_id = g.worker_card_id
                    AND c.event_type = 'CIKIS'
            )
          ORDER BY g.work_date_snapshot DESC, g.server_event_time ASC"
    );
    $st->execute($params);
    $satirlar = $st->fetchAll();

    foreach ($satirlar as &$r) {
        $r['oturum_kapali_mesaji'] =
            ($r['oturum_durumu'] === 'closed')
                ? 'Mesai eksik çıkışla kapatıldı.'
                : null;
    }
    unset($r);

    return $satirlar;
}

// =========================================================
// DÖNEM KARŞILAŞTIRMASI (görev madde 10)
// =========================================================

function pdks_rapor_karsilastirma(string $preset, string $start, string $end, ?string $depo, ?int $foremanId, ?int $workerTypeId, ?PDO $pdo = null): array
{
    $pdo = $pdo ?? db();
    $onceki = pdks_rapor_onceki_donem($preset, $start, $end);

    $simdiKpi = pdks_rapor_operasyonel_kpi($start, $end, $depo, $foremanId, $workerTypeId, $pdo);
    $oncekiKpi = pdks_rapor_operasyonel_kpi($onceki['start'], $onceki['end'], $depo, $foremanId, $workerTypeId, $pdo);
    $simdiFin = pdks_rapor_finansal_kpi($start, $end, $depo, $foremanId, $pdo);
    $oncekiFin = pdks_rapor_finansal_kpi($onceki['start'], $onceki['end'], $depo, $foremanId, $pdo);

    $calisanDegisim = pdks_rapor_yuzde_degisim($oncekiKpi['toplam_calisan'], $simdiKpi['toplam_calisan']);

    $paraBirimleri = array_values(array_unique(array_merge(array_keys($simdiFin), array_keys($oncekiFin))));
    $hakedisDegisim = []; $odemeDegisim = [];
    foreach ($paraBirimleri as $cur) {
        $hakedisDegisim[$cur] = pdks_rapor_yuzde_degisim($oncekiFin[$cur]['hakedis_kurus'] ?? 0, $simdiFin[$cur]['hakedis_kurus'] ?? 0);
        $odemeDegisim[$cur]   = pdks_rapor_yuzde_degisim($oncekiFin[$cur]['odeme_kurus'] ?? 0, $simdiFin[$cur]['odeme_kurus'] ?? 0);
    }

    return [
        'onceki_araligi' => $onceki,
        'simdi_calisan' => $simdiKpi['toplam_calisan'], 'onceki_calisan' => $oncekiKpi['toplam_calisan'],
        'calisan_degisim' => $calisanDegisim,
        'simdi_finansal' => $simdiFin, 'onceki_finansal' => $oncekiFin,
        'hakedis_degisim' => $hakedisDegisim, 'odeme_degisim' => $odemeDegisim,
    ];
}

/**
 * DECIMAL-string tutarı TR biçimine çevirir — raporlar.php'nin KENDİ bare
 * fonksiyonu OLARAK TANIMLANMADI (pdks_gunluk_kullanici_adi()'nin AYNI
 * gerekçesi: sayfa test harness'inde birden çok GET/POST kombinasyonuyla
 * art arda include edilebiliyor, page-local bare fonksiyon "Cannot
 * redeclare" fatal'ına düşer — paylaşılan modül fonksiyonu TEK sefer
 * require_once ile yüklenir, bu sorunu YAŞAMAZ).
 */
function pdks_rapor_para_formatla($tl): string
{
    return number_format((float)$tl, 2, ',', '.');
}


// =========================================================
// FAZ 8D — ÇAVUŞ TOPLU DÖKÜM
// Salt-okunur raporlama. Yeni muhasebe/yoklama doğruluk kaynağı üretmez.
// =========================================================

/**
 * v512: Servis (Büyük / Küçük) oturum bazlı adet + tutar — Toplu Döküm ekran/yazdırma/XLSX/detay TEK kaynağı.
 * Adet = daily_session_services (iptal edilmemiş, pdks_servis_toplamlar_toplu ile AYNI kural, oturum başına);
 * tutar (yalnız $finansal) = hakedişin DONDURULMUŞ SERVIS_* satırı (line_total) → hakedişin total_amount'u
 * ile aynı kaynaktan gelir. Tek sorgu / kaynak (N+1 yok). Servis tabloları yoksa boş dizi.
 * @return array<int, array<string, array{adet:int, tutar:?string}>> [session_id => [BUYUK|KUCUK => ...]]
 */
function pdks_rapor_servis_oturum_toplu(array $sessionIds, bool $finansal, PDO $pdo): array
{
    $sessionIds = array_values(array_unique(array_filter(array_map('intval', $sessionIds), static fn($i) => $i > 0)));
    if (!$sessionIds || !function_exists('pdks_servis_turleri') || !function_exists('pdks_servis_tablo_var')
        || !pdks_servis_tablo_var($pdo, 'daily_session_services')) {
        return [];
    }
    $turler = pdks_servis_turleri();
    $bos = [];
    foreach ($turler as $t => $_) $bos[$t] = ['adet' => 0, 'tutar' => null];
    $out = [];
    $ph = implode(',', array_fill(0, count($sessionIds), '?'));
    $st = $pdo->prepare("SELECT session_id, service_type, COALESCE(SUM(quantity),0) AS n
                           FROM daily_session_services
                          WHERE is_voided = 0 AND session_id IN ($ph) GROUP BY session_id, service_type");
    $st->execute($sessionIds);
    foreach ($st->fetchAll() as $r) {
        $sid = (int)$r['session_id']; $t = (string)$r['service_type'];
        if (!isset($turler[$t])) continue;
        $out[$sid] = $out[$sid] ?? $bos;
        $out[$sid][$t]['adet'] = (int)$r['n'];
    }
    if ($finansal && $out && pdks_servis_tablo_var($pdo, 'foreman_daily_entitlement_lines')) {
        $kodTur = [];
        foreach ($turler as $t => $d) $kodTur[$d['kod']] = $t;
        $stL = $pdo->prepare("SELECT e.session_id, l.worker_type_code_snapshot AS kod, l.line_total
                                FROM foreman_daily_entitlement_lines l
                                JOIN foreman_daily_entitlements e ON e.id = l.entitlement_id
                               WHERE e.session_id IN ($ph)
                                 AND l.worker_type_code_snapshot IN ('" . implode("','", array_keys($kodTur)) . "')");
        $stL->execute($sessionIds);
        foreach ($stL->fetchAll() as $l) {
            $sid = (int)$l['session_id']; $t = $kodTur[(string)$l['kod']] ?? null;
            if ($t === null || !isset($out[$sid])) continue;
            $out[$sid][$t]['tutar'] = number_format((float)($out[$sid][$t]['tutar'] ?? 0) + (float)$l['line_total'], 2, '.', '');
        }
    }
    return $out;
}

/**
 * Çift yevmiye (kişi başı bayrak) oturum bazlı KİŞİ sayısı — Toplu Döküm ekran/yazdırma/XLSX/detay TEK kaynağı.
 * Sayım = TEK sınıflandırıcının (pdks_faz8b_donem_sorgu üzerinden) faz8b['cift'] === true dediği ETKİN dönemler; Rampacı
 * yevmiye önceliği ve diğer kurallar orada (burada kopyalanmaz). Ön süzgeç: bayrağı 1 olan etkin dönemi bulunan
 * oturumlar tek sorguda bulunur, YALNIZ onlar için tek sınıflandırıcı sorgusu çalışır (N+1 yok; çiftsiz ayda
 * sınıflandırıcı hiç çalışmaz). Toplam İşçi'ye EKLENMEZ ("bunların kaçı çift" bilgisi). Finansal yetkiye bağlı değil.
 * $tipIds = [tip kodu => worker_types.id] (pdks_gunluk_tip_kayit() kodları); verilmeyen tip kırılıma girmez.
 * Kapı: çift kolonu + Faz 8B şeması hazır değilse boş dizi. SALT OKUNUR.
 * @return array<int, array{toplam:int, tipler:array<string,int>}> [session_id => ...] (yalnız çifti olan oturumlar)
 */
function pdks_rapor_cift_oturum_toplu(array $sessionIds, array $tipIds, PDO $pdo): array
{
    $sessionIds = array_values(array_unique(array_filter(array_map('intval', $sessionIds), static fn($i) => $i > 0)));
    if (!$sessionIds || !function_exists('pdks_cift_hazir') || !function_exists('pdks_faz8b_sema_hazir')
        || !defined('PDKS_CIFT_KOLON') || !pdks_cift_hazir($pdo) || !pdks_faz8b_sema_hazir($pdo)) {
        return [];
    }
    $etkin = pdks_gunluk_faz8j_etkin_kosul($pdo, 'p');
    $ph = implode(',', array_fill(0, count($sessionIds), '?'));
    $st = $pdo->prepare('SELECT DISTINCT p.session_id FROM daily_worker_work_periods p
                          WHERE p.session_id IN (' . $ph . ') AND p.' . PDKS_CIFT_KOLON . ' = 1 AND ' . $etkin);
    $st->execute($sessionIds);
    $adaylar = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    if (!$adaylar) return [];

    $tipKayit = function_exists('pdks_gunluk_tip_kayit') ? pdks_gunluk_tip_kayit() : [];
    $idSutun = [];
    foreach ($tipIds as $kod => $id) {
        if ((int)$id > 0 && isset($tipKayit[$kod]['sutun'])) $idSutun[(int)$id] = (string)$tipKayit[$kod]['sutun'];
    }

    $phA = implode(',', array_fill(0, count($adaylar), '?'));
    $out = [];
    foreach (pdks_faz8b_donem_sorgu($pdo, 'p.session_id IN (' . $phA . ') AND p.' . PDKS_CIFT_KOLON . ' = 1', $adaylar) as $d) {
        if (($d['faz8b']['cift'] ?? false) !== true) continue;
        $sid = (int)$d['session_id'];
        $out[$sid] ??= ['toplam' => 0, 'tipler' => []];
        $out[$sid]['toplam']++;
        $sutun = $idSutun[(int)($d['worker_type_id_snapshot'] ?? 0)] ?? null;
        if ($sutun !== null) $out[$sid]['tipler'][$sutun] = ($out[$sid]['tipler'][$sutun] ?? 0) + 1;
    }
    return $out;
}

/**
 * Tip kayıt defteri kodları → worker_types.id ([kod => id]; satırı olmayan kod 0). Toplu Döküm ve
 * kart dökümü detayı (Yarım Gün sayacı) TEK kaynağı. Kodlar sabit kayıttan gelir.
 * @return array<string,int>
 */
function pdks_rapor_toplu_dokum_tip_idleri(PDO $pdo): array
{
    $tipKayit = function_exists('pdks_gunluk_tip_kayit') ? pdks_gunluk_tip_kayit() : [];
    $tipIds = array_fill_keys(array_keys($tipKayit), 0);
    if (!$tipKayit) return $tipIds;
    $kodPh = implode(',', array_fill(0, count($tipKayit), '?'));
    $stTip = $pdo->prepare("SELECT id, code FROM worker_types WHERE code IN ($kodPh)");
    $stTip->execute(array_keys($tipKayit));
    foreach ($stTip->fetchAll() as $t) {
        if (isset($tipIds[$t['code']])) $tipIds[$t['code']] = (int)$t['id'];
    }
    return $tipIds;
}

/**
 * v661 — YARIM GÜN (Yarım Mesai) oturum bazlı KİŞİ sayısı — Toplu Döküm ekran/yazdırma/XLSX/detay TEK kaynağı.
 * Sahip şikâyeti: Toplu Döküm yarım günü listelemiyor, Kadın/Erkek sütununda Tam gibi görünüyordu.
 * Sayım = TEK sınıflandırıcının etkin_sinif === 'yarim' dediği, yevmiyesiz, süresi bilinen (çıkışlı) dönemler —
 * Mesai Detayı › Mesai Özeti "Yarım" sütunuyla AYNI kural (çıkışsız onaylı Yarım orada da "Eksik Çıkış"/"İçeride"
 * sayılır). Otomatik Yarım YOKTUR (yalnız onaylı sınıf), bu yüzden ön süzgeç approved_attendance_class = 'yarim'
 * olan etkin dönemi bulunan oturumlardır; YALNIZ onlar için tek sınıflandırıcı sorgusu çalışır (N+1 yok; Yarımsız
 * ayda sınıflandırıcı hiç çalışmaz). Sistem tipi olmayan / atanmamış Karışık dönem sayılmaz. Yarım < 3 sa (ücret 0)
 * yine Yarım sayılır (ekranda etiket aynı). Toplam İşçi'ye EKLENMEZ ("bunların kaçı yarım" bilgisi).
 * $tipIds = [tip kodu => worker_types.id]. Kapı: Faz 8B şeması hazır değilse boş dizi. SALT OKUNUR.
 * @return array<int, array{toplam:int, tipler:array<string,int>}> [session_id => ...] (yalnız Yarımı olan oturumlar)
 */
function pdks_rapor_yarim_oturum_toplu(array $sessionIds, array $tipIds, PDO $pdo): array
{
    $sessionIds = array_values(array_unique(array_filter(array_map('intval', $sessionIds), static fn($i) => $i > 0)));
    if (!$sessionIds || !function_exists('pdks_faz8b_sema_hazir') || !pdks_faz8b_sema_hazir($pdo)) {
        return [];
    }
    $etkin = pdks_gunluk_faz8j_etkin_kosul($pdo, 'p');
    $ph = implode(',', array_fill(0, count($sessionIds), '?'));
    $st = $pdo->prepare("SELECT DISTINCT p.session_id FROM daily_worker_work_periods p
                          WHERE p.session_id IN ($ph) AND p.approved_attendance_class = 'yarim' AND " . $etkin);
    $st->execute($sessionIds);
    $adaylar = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    if (!$adaylar) return [];

    $tipKayit = function_exists('pdks_gunluk_tip_kayit') ? pdks_gunluk_tip_kayit() : [];
    $sistem = [];
    foreach (pdks_gunluk_tip_sistem_sutunlari() as $tc) $sistem[(string)$tc['sutun']] = true;
    $idSutun = [];
    foreach ($tipIds as $kod => $id) {
        $sutun = (string)($tipKayit[$kod]['sutun'] ?? '');
        if ((int)$id > 0 && isset($sistem[$sutun])) $idSutun[(int)$id] = $sutun;
    }
    if (!$idSutun) return [];

    $phA = implode(',', array_fill(0, count($adaylar), '?'));
    $out = [];
    foreach (pdks_faz8b_donem_sorgu($pdo, "p.session_id IN ($phA) AND p.approved_attendance_class = 'yarim'", $adaylar) as $d) {
        $f = $d['faz8b'];
        if (($f['etkin_sinif'] ?? null) !== 'yarim' || (int)($f['yevmiye'] ?? 0) > 0 || $f['toplam_dk'] === null) continue;
        $sutun = $idSutun[(int)($d['worker_type_id_snapshot'] ?? 0)] ?? null;
        if ($sutun === null) continue;
        $sid = (int)$d['session_id'];
        $out[$sid] ??= ['toplam' => 0, 'tipler' => []];
        $out[$sid]['toplam']++;
        $out[$sid]['tipler'][$sutun] = ($out[$sid]['tipler'][$sutun] ?? 0) + 1;
    }
    return $out;
}

/**
 * Çift yevmiye tip kırılımı metni: [sutun => n] → "Kadın 37 · Erkek 21" (tip kayıt defteri sırasıyla).
 * Birden az tip varsa '' (tek tipte kırılım gereksiz — sayfa göstermez).
 */
function pdks_rapor_cift_tip_metni(array $tipler): string
{
    $tipler = array_filter(array_map('intval', $tipler), static fn($n) => $n > 0);
    if (count($tipler) < 2) return '';
    $p = [];
    foreach (pdks_gunluk_tip_sutunlari() as $tc) {
        if (isset($tipler[$tc['sutun']])) $p[] = $tc['kisa'] . ' ' . $tipler[$tc['sutun']];
    }
    return implode(' · ', $p);
}

/** Toplu Döküm gün aralığı üst sınırı (gün) — çok geniş aralık tek sorguyu şişirmesin. */
const PDKS_RAPOR_TOPLU_DOKUM_MAX_GUN = 366;

/** 'YYYY-AA-GG' geçerli bir takvim günü mü? */
function pdks_rapor_gecerli_gun(?string $g): bool
{
    if ($g === null || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $g, $m)) return false;
    return checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
}

/**
 * v618 — Çavuş Toplu Döküm tarih süzgeci (ekran, yazdır, XLSX, detay dönüşü TEK kural).
 * Varsayılan: seçili ayın tamamı (ay yoksa bu ay). `bas`/`bit` (YYYY-AA-GG) verilirse o gün aralığı
 * (aylar arası olabilir; ters girilirse yer değiştirir; en çok PDKS_RAPOR_TOPLU_DOKUM_MAX_GUN gün).
 * Yalnız biri verilirse diğeri ayın sınırıdır. `ay` açıkça verilmiş ama ne bas ne bit o ayda ise
 * (JS'siz ay değiştirme) ayın tamamı alınır. Dönüş: ay (bas'ın ayı), bas, bit, tam_ay, etiket.
 * @return array{ay:string,bas:string,bit:string,tam_ay:bool,etiket:string}
 */
function pdks_rapor_toplu_dokum_aralik(array $get): array
{
    $ayGirdi = trim((string)($get['ay'] ?? ''));
    $ayGecerli = (bool)preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', $ayGirdi);
    $ay = $ayGecerli ? $ayGirdi : date('Y-m');
    $ayBas = $ay . '-01';
    $ayBit = date('Y-m-t', strtotime($ayBas));

    $bas = trim((string)($get['bas'] ?? ''));
    $bit = trim((string)($get['bit'] ?? ''));
    $basOk = pdks_rapor_gecerli_gun($bas);
    $bitOk = pdks_rapor_gecerli_gun($bit);
    if ($ayGecerli && ($basOk || $bitOk)
        && !($basOk && substr($bas, 0, 7) === $ay) && !($bitOk && substr($bit, 0, 7) === $ay)) {
        $basOk = $bitOk = false;   // ay değişti, eski gün aralığı o aya ait değil → ayın tamamı
    }
    if (!$basOk) $bas = $ayBas;
    if (!$bitOk) $bit = $ayBit;
    if ($bas > $bit) { [$bas, $bit] = [$bit, $bas]; }
    $sinir = date('Y-m-d', strtotime($bas . ' +' . (PDKS_RAPOR_TOPLU_DOKUM_MAX_GUN - 1) . ' day'));
    if ($bit > $sinir) $bit = $sinir;

    $ay = substr($bas, 0, 7);
    $tamAy = $bas === $ay . '-01' && $bit === date('Y-m-t', strtotime($bas));
    if ($tamAy) {
        $etiket = date('m/Y', strtotime($bas));
    } elseif ($bas === $bit) {
        $etiket = date('d.m.Y', strtotime($bas));
    } else {
        $etiket = date('d.m.Y', strtotime($bas)) . ' – ' . date('d.m.Y', strtotime($bit));
    }
    return ['ay' => $ay, 'bas' => $bas, 'bit' => $bit, 'tam_ay' => $tamAy, 'etiket' => $etiket];
}

/**
 * Bir ay (ya da v618: $bas–$bit gün aralığı) içindeki çavuş/gün oturumlarını tek toplu sorguda döndürür.
 * İşçi sayısı Faz 8A work-period katılımlarından gelir.
 *
 * $finansal=false olduğunda hakediş tablosuna dahi sorgu yapılmaz.
 * $bas ve $bit ikisi de geçerli gün ise ay yerine o aralık kullanılır ($ay yine geçerli olmalı).
 */
function pdks_rapor_cavus_toplu_dokum(
    string $ay,
    ?string $depo = null,
    ?int $foremanId = null,
    bool $finansal = false,
    ?PDO $pdo = null,
    ?string $bas = null,
    ?string $bit = null
): array {
    $pdo = $pdo ?? db();

    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $ay)) {
        return [];
    }

    $start = $ay . '-01';
    $ts = strtotime($start);
    if ($ts === false) return [];
    $end = date('Y-m-t', $ts);
    if (pdks_rapor_gecerli_gun($bas) && pdks_rapor_gecerli_gun($bit)) {
        $start = $bas <= $bit ? $bas : $bit;
        $end   = $bas <= $bit ? $bit : $bas;
    }

    // Tip sütunları master ID'lerini mevcut master tablodan al.
    // Toplam sayı yalnız bu tiplere bağlı DEĞİLDİR; bütün katılımları sayar.
    // v295: KARISIK (atanmamış Karışık giriş) AYRI sayılır — Kadın+Erkek+Karışık = toplam
    // (Karışık eskiden hiçbir cinsiyet sütununa düşmüyordu, sessizce kayboluyordu).
    // v299: sütunlar TİP KAYIT DEFTERİNDEN (pdks_gunluk_tip_kayit — Kadın, Erkek, Rampacı, Karışık)
    // döngüyle üretilir; satır anahtarı = kayıttaki 'sutun' (kadin/erkek/rampaci/seritci/karisik).
    $tipKayit = function_exists('pdks_gunluk_tip_kayit') ? pdks_gunluk_tip_kayit() : [];
    $tipIds = pdks_rapor_toplu_dokum_tip_idleri($pdo);
    $tipSutunSql = '';
    foreach ($tipKayit as $kod => $k) {
        // id sistemde (int) → SQL'e güvenle gömülür; satır yoksa 0 hiçbir dönemle eşleşmez.
        $tipSutunSql .= "SUM(CASE WHEN p.worker_type_id_snapshot = " . (int)$tipIds[$kod] . " THEN 1 ELSE 0 END) AS " . $k['sutun'] . ",\n            ";
    }

    $where = ['s.work_date BETWEEN ? AND ?'];
    $params = [$start, $end];

    if ($depo !== null && $depo !== '') {
        $where[] = 's.depo = ?';
        $params[] = $depo;
    }

    if ($foremanId !== null) {
        $where[] = 's.foreman_id = ?';
        $params[] = $foremanId;
    }

    $sql =
        "SELECT
            s.id AS session_id,
            s.foreman_id,
            s.foreman_name_snapshot AS cavus_adi,
            s.foreman_code_snapshot AS cavus_kodu,
            s.work_date AS tarih,
            s.depo,
            s.status AS oturum_durumu,
            COUNT(p.id) AS toplam_isci,
            {$tipSutunSql}            MIN(p.entry_time) AS ilk_giris,
            MAX(p.exit_time) AS son_cikis,
            SUM(
                CASE
                    WHEN p.status IN ('open','legacy_unresolved') AND p.exit_time IS NULL THEN 1
                    ELSE 0
                END
            ) AS eksik_cikis
         FROM daily_work_sessions s
         LEFT JOIN daily_worker_work_periods p
                ON p.session_id = s.id AND " . pdks_gunluk_faz8j_etkin_kosul($pdo, 'p') . "
        WHERE " . implode(' AND ', $where) . "
        GROUP BY
            s.id,
            s.foreman_id,
            s.foreman_name_snapshot,
            s.foreman_code_snapshot,
            s.work_date,
            s.depo,
            s.status
        ORDER BY s.work_date DESC, s.foreman_name_snapshot ASC, s.id ASC";

    $st = $pdo->prepare($sql);
    $st->execute($params);
    $satirlar = $st->fetchAll();

    foreach ($satirlar as &$r) {
        $r['session_id']   = (int)$r['session_id'];
        $r['foreman_id']   = (int)$r['foreman_id'];
        $r['toplam_isci']  = (int)$r['toplam_isci'];
        foreach ($tipKayit as $k) $r[$k['sutun']] = (int)($r[$k['sutun']] ?? 0);
        $r['eksik_cikis']  = (int)$r['eksik_cikis'];
        $r['hakedis']      = null;
    }
    unset($r);

    // v407: Fazla mesai (FM) — hesap YALNIZ sınıflandırıcıda; tek sorgu (N+1 yok).
    // Finansal kapıya bağlı DEĞİL (saat bilgisidir, tutar değil).
    $fmMap = [];
    if ($satirlar && function_exists('pdks_faz8b_ay_fm_dagilimi') && pdks_faz8b_sema_hazir($pdo)) {
        $fmMap = pdks_faz8b_ay_fm_dagilimi($start, $end, $depo, $foremanId, $pdo);
    }
    foreach ($satirlar as &$r) {
        $fm = $fmMap[$r['session_id']] ?? null;
        $r['fm_saat']    = $fm ? (int)$fm['saat'] : 0;
        $r['fm_kisi']    = $fm ? (int)$fm['kisi'] : 0;
        $r['fm_dagilim'] = $fm ? $fm['dagilim'] : [];
    }
    unset($r);

    // v512: Servis — Büyük / Küçük (adet + finansal yetkide tutar). Toplam İşçi'ye KATILMAZ.
    $svMap = $satirlar ? pdks_rapor_servis_oturum_toplu(array_column($satirlar, 'session_id'), $finansal, $pdo) : [];
    foreach ($satirlar as &$r) {
        $sv = $svMap[$r['session_id']] ?? null;
        foreach (['BUYUK' => 'buyuk', 'KUCUK' => 'kucuk'] as $tur => $an) {
            $r['servis_' . $an] = $sv ? (int)$sv[$tur]['adet'] : 0;
            $r['servis_' . $an . '_tutar'] = $sv ? $sv[$tur]['tutar'] : null;
        }
    }
    unset($r);

    // Çift yevmiye — kişi sayısı + tip kırılımı (Toplam İşçi'ye KATILMAZ; finansal kapıya bağlı değil).
    $ciftMap = $satirlar ? pdks_rapor_cift_oturum_toplu(array_column($satirlar, 'session_id'), $tipIds, $pdo) : [];
    foreach ($satirlar as &$r) {
        $c = $ciftMap[$r['session_id']] ?? null;
        $r['cift'] = $c ? (int)$c['toplam'] : 0;
        $r['cift_tipler'] = $c ? $c['tipler'] : [];
    }
    unset($r);

    // v661: Yarım gün — kişi sayısı + tip kırılımı (Toplam İşçi'ye KATILMAZ; finansal kapıya bağlı değil).
    $yarimMap = $satirlar ? pdks_rapor_yarim_oturum_toplu(array_column($satirlar, 'session_id'), $tipIds, $pdo) : [];
    foreach ($satirlar as &$r) {
        $y = $yarimMap[$r['session_id']] ?? null;
        $r['yarim'] = $y ? (int)$y['toplam'] : 0;
        $r['yarim_tipler'] = $y ? $y['tipler'] : [];
    }
    unset($r);

    if (!$finansal || !$satirlar) {
        return $satirlar;
    }

    // Hakedişi yeniden HESAPLAMIYORUZ.
    // Faz 4/8B'nin otoriter entitlement snapshot'ını salt-okunur okuyoruz.
    $sessionIds = array_column($satirlar, 'session_id');
    $ph = implode(',', array_fill(0, count($sessionIds), '?'));

    $stH = $pdo->prepare(
        "SELECT session_id, status, total_amount, currency
           FROM foreman_daily_entitlements
          WHERE session_id IN ($ph)"
    );
    $stH->execute($sessionIds);

    $hakedisMap = [];
    foreach ($stH->fetchAll() as $h) {
        $hakedisMap[(int)$h['session_id']] = [
            'status'       => (string)$h['status'],
            'total_amount' => (string)$h['total_amount'],
            'currency'     => (string)$h['currency'],
        ];
    }

    foreach ($satirlar as &$r) {
        $r['hakedis'] = $hakedisMap[$r['session_id']] ?? null;
    }
    unset($r);

    return $satirlar;
}

/**
 * Tek günlük oturumun kart/work-period dökümü.
 * Kart No + okutulan UID + giriş/çıkış gerçek zamanları gösterilir.
 */
function pdks_rapor_cavus_kart_dokumu(
    int $sessionId,
    ?string $depo = null,
    ?PDO $pdo = null
): array {
    $pdo = $pdo ?? db();

    if ($sessionId <= 0) {
        return ['session' => null, 'cards' => []];
    }

    $where = ['s.id = ?'];
    $params = [$sessionId];

    if ($depo !== null && $depo !== '') {
        $where[] = 's.depo = ?';
        $params[] = $depo;
    }

    $stS = $pdo->prepare(
        "SELECT
            s.id,
            s.foreman_id,
            s.foreman_name_snapshot AS cavus_adi,
            s.foreman_code_snapshot AS cavus_kodu,
            s.work_date AS tarih,
            s.depo,
            s.status AS oturum_durumu,
            s.notes
         FROM daily_work_sessions s
        WHERE " . implode(' AND ', $where) . "
        LIMIT 1"
    );
    $stS->execute($params);
    $session = $stS->fetch();

    if (!$session) {
        return ['session' => null, 'cards' => []];
    }

    $hasExitEvents = function_exists('pdks_gunluk_tablo_var')
        && pdks_gunluk_tablo_var($pdo, 'daily_worker_card_events');
    $exitSourceSelect = $hasExitEvents ? 'e.source AS exit_source' : 'NULL AS exit_source';
    $exitJoin = $hasExitEvents ? 'LEFT JOIN daily_worker_card_events e ON e.id = p.exit_event_id' : '';
    $st = $pdo->prepare(
        "SELECT
            p.id AS period_id,
            w.card_no,
            w.uid_decimal,
            w.canonical_uid,
            p.worker_type_name_snapshot AS isci_tipi,
            p.entry_time,
            p.exit_time,
            p.status AS period_status,
            p.source,
            $exitSourceSelect
         FROM daily_worker_work_periods p
         JOIN worker_cards w ON w.id = p.worker_card_id
         $exitJoin
        WHERE p.session_id = ? AND " . pdks_gunluk_faz8j_etkin_kosul($pdo, 'p') . "
        ORDER BY p.entry_time ASC, p.id ASC"
    );
    $st->execute([$sessionId]);

    $cards = $st->fetchAll();

    foreach ($cards as &$c) {
        $c['period_id'] = (int)$c['period_id'];
        $c['eksik_cikis'] = $c['exit_time'] === null && in_array(
            $c['period_status'],
            ['open', 'legacy_unresolved'],
            true
        );
        $c['okunan_uid'] =
            trim((string)($c['uid_decimal'] ?? '')) !== ''
                ? (string)$c['uid_decimal']
                : (string)$c['canonical_uid'];
    }
    unset($c);

    $session['id'] = (int)$session['id'];
    $session['foreman_id'] = (int)$session['foreman_id'];

    return [
        'session' => $session,
        'cards'   => $cards,
    ];
}

// =========================================================
// MİGRASYON GEREKMİYOR (görev madde 22 talimatının açık kaçış yolu):
// Bu dosya HİÇBİR CREATE TABLE / ALTER TABLE / CREATE INDEX İÇERMEZ.
// Mevcut indeksler (idx_dwce_workdate_depo_type, idx_dwce_session,
// idx_dws_date, idx_fde_date, idx_fde_status, idx_fp_date, idx_fp_status)
// bu dosyanın TÜM sorgularını zaten karşılıyor — EXPLAIN ile doğrulanan
// (bkz. Faz 6 raporu) hiçbir sorgu YENİ, spekülatif bir indeks GEREKTİRMEDİ.
// =========================================================
