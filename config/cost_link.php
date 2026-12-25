<?php
// =========================================================
// config/cost_link.php — Maliyet ↔ Yükleme Planı bağlantısı
//
// Tek yönlü ÖN-DOLDURMA katmanı. Senkronizasyon YOKTUR:
//   - Bu dosyadaki fonksiyonlar yalnız OKUR, hiçbir loading_* tablosuna yazmaz.
//   - cost_sheets'e yazma işi burada değil, maliyet_form.php'nin kendi
//     kaydetme akışındadır (yalnız İLK OLUŞTURMADA çağrılır).
//   - cost_compute() TEK hesap otoritesidir; bu dosya hiçbir tutar hesaplamaz,
//     yalnız "hangi kalemin miktarı ne olsun" haritalamasını yapar.
// =========================================================

declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/sebo_yukleme_kayit.php';   // v686: başlık kayıtları maliyet aramasından çıkar
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/cost_calc.php';

// material_definitions içindeki saf lookup tipleri — malzeme/dara değildir,
// gruplama sorgusuna asla kalem olarak sızmamalı (bkz. CLAUDE.md: de265a4 emsali).
function cost_link_lookup_types(): array
{
    return ['firma', 'depo', 'bolge', 'urun', 'marka', 'cikis_nedeni'];
}

/**
 * Parti No / firma / plaka / ürün üzerinde canlı arama.
 * Yalnız type='yukleme', aktif kullanıcının depo kapsamına uygun kayıtlar.
 * Dönen: ['items' => [...], 'truncated' => bool]
 */
function cost_link_search(string $q, int $limit = 20): array
{
    if (function_exists('can') && !can('records.loading.read')) return ['items'=>[], 'truncated'=>false];
    $q = trim($q);
    if (mb_strlen($q, 'UTF-8') < 2) return ['items' => [], 'truncated' => false];

    // LIKE joker karakterlerini kaçır — aksi halde "%" yazan kullanıcı tüm tabloyu çeker
    $esc  = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q);
    $like = '%' . $esc . '%';

    // Pozisyonel (?) parametreler kullanılır — db.php PDO::ATTR_EMULATE_PREPARES=false
    // ile çalıştığı için aynı NAMED parametreyi (:q) birden çok yerde kullanmak
    // "SQLSTATE[HY093]" hatası verir (bkz. CLAUDE.md Yaygın Hatalar tablosu).
    $where  = "r.type = 'yukleme' AND (
        r.parti_no   LIKE ? OR
        r.firma      LIKE ? OR
        r.on_plaka   LIKE ? OR
        r.arka_plaka LIKE ? OR
        r.urun       LIKE ?
    )";
    $params = [$like, $like, $like, $like, $like];
    // v686: SEBO araç yüklemesi başlık kaydı maliyete bağlanmaz (Maliyet Oluştur için ayrı iş yapılacak)
    if (function_exists('syk_haric_sql')) $where .= syk_haric_sql(db(), 'r');

    [$depo_sql, $depo_params] = depo_sql_records_in('r');
    if ($depo_sql !== '') {
        $where .= ' AND ' . $depo_sql;
        $params = array_merge($params, $depo_params);
    }

    $lim = max(1, min(100, $limit));

    try {
        $st = db()->prepare("SELECT r.id, r.parti_no, r.tarih, r.firma, r.on_plaka, r.arka_plaka, r.urun
                             FROM loading_records r
                             WHERE $where
                             ORDER BY r.tarih DESC, r.id DESC
                             LIMIT " . ($lim + 1));
        $st->execute($params);
        $rows = $st->fetchAll();
    } catch (PDOException $e) {
        error_log('[cost_link_search] ' . $e->getMessage());
        return ['items' => [], 'truncated' => false];
    }

    $truncated = count($rows) > $lim;
    if ($truncated) $rows = array_slice($rows, 0, $lim);

    $items = array_map(static function (array $r): array {
        $on   = trim((string)$r['on_plaka']);
        $arka = trim((string)$r['arka_plaka']);
        $plaka = $on . ($arka !== '' ? ' / ' . $arka : '');
        return [
            'id'       => (int)$r['id'],
            'parti_no' => (string)$r['parti_no'],
            'tarih'    => $r['tarih'],
            'firma'    => (string)$r['firma'],
            'plaka'    => $plaka,
            'urun'     => (string)$r['urun'],
        ];
    }, $rows);

    return ['items' => $items, 'truncated' => $truncated];
}

/**
 * Bir loading_record'un başlık bilgileri + palet toplamları.
 * type != 'yukleme' veya kayıt yoksa null döner.
 *
 * DİKKAT: dönen dizide 'sheet_no' ANAHTARI YOKTUR ve olmamalıdır — Sheet No
 * (cost_sheets.sheet_no, belge no) ile Parti No (loading_records.parti_no)
 * ayrı kavramlardır. Parti No burada yalnız gösterim amaçlı 'parti_no' ile
 * döner; cost_sheets'e YAZILMAZ, maliyet ekranlarında record_id üzerinden
 * JOIN ile gösterilir.
 */
function cost_link_record_summary(int $record_id): ?array
{
    if ($record_id <= 0 || (function_exists('can') && !can('records.loading.read'))) return null;
    [$scopeSql,$scopeParams] = depo_sql_records_in('r');

    try {
        $st = db()->prepare("SELECT r.*,
                COUNT(p.id)                   AS toplam_palet,
                COALESCE(SUM(p.kasa_adeti),0) AS toplam_kasa,
                COALESCE(SUM(p.brut_kg),0)    AS toplam_brut,
                COALESCE(SUM(p.net_kg),0)     AS toplam_net
            FROM loading_records r
            LEFT JOIN loading_pallets p ON p.loading_record_id = r.id
            WHERE r.id = ? AND r.type = 'yukleme'" . ($scopeSql !== '' ? ' AND ' . $scopeSql : '') . "
            GROUP BY r.id");
        $st->execute(array_merge([$record_id], $scopeParams));
        $r = $st->fetch();
    } catch (PDOException $e) {
        error_log('[cost_link_record_summary] ' . $e->getMessage());
        return null;
    }
    if (!$r) return null;

    // Depo türetmesi: kaydın paletlerinde en sık geçen boş-olmayan depo.
    // Boşsa aktif depoya düşer — hiçbir palet depo bilgisi taşımıyor olabilir.
    $depo = '';
    try {
        $st2 = db()->prepare("SELECT depo, COUNT(*) c FROM loading_pallets
                              WHERE loading_record_id = ? AND TRIM(COALESCE(depo,'')) <> ''
                              GROUP BY depo ORDER BY c DESC LIMIT 1");
        $st2->execute([$record_id]);
        $depo_row = $st2->fetch();
        $depo = $depo_row ? (string)$depo_row['depo'] : '';
    } catch (PDOException $e) { /* atlanır, aşağıda active_depot()'a düşer */ }
    if ($depo === '') $depo = (string)(active_depot() ?? '');

    $on   = trim((string)($r['on_plaka'] ?? ''));
    $arka = trim((string)($r['arka_plaka'] ?? ''));
    $plaka = $on . ($arka !== '' ? ' / ' . $arka : '');

    return [
        'record_id'  => (int)$r['id'],
        'parti_no'   => (string)($r['parti_no'] ?? ''),   // yalnız gösterim — sheet_no'ya yazılmaz
        'product'    => (string)($r['urun'] ?? ''),
        'firma'      => (string)($r['firma'] ?? ''),
        'alici'      => (string)($r['alici'] ?? ''),
        'brand'      => (string)($r['brand'] ?? ''),
        'gumruk'     => (string)($r['gumruk'] ?? ''),
        'plaka'      => $plaka,
        'sheet_date' => $r['tarih'],
        'depo'       => $depo,
        'net_kg'     => (float)$r['toplam_net'],
        'brut_kg'    => (float)$r['toplam_brut'],
    ];
}

/**
 * Bir cost_templates id'sinden $sections/$items dizilerini, maliyet_form.php'nin
 * !$is_edit bloğundaki AYNI biçimde (form anahtarları 's1'/'n1' vb.) kurar.
 * cost_link_apply()'ın beklediği girdi budur. Şablon bulunamazsa boş diziler döner
 * (çağıran taraf hata üretmeli — bu fonksiyon sessizce boş sayfa varsaymaz).
 *
 * NOT: Bu, maliyet_form.php'deki şablon-yükleme mantığının BİREBİR aynısıdır —
 * iki yerde ayrı ayrı yazılmasın diye buraya taşınmıştır (api_maliyet_link.php
 * ve maliyet_form.php aynı fonksiyonu çağırır).
 */
function cost_link_load_template(int $template_id): array
{
    $sections = [];
    $code_key = [];
    if ($template_id > 0) {
        try {
            $st = db()->prepare("SELECT * FROM cost_template_sections WHERE template_id=? ORDER BY sort_order ASC, id ASC");
            $st->execute([$template_id]);
            foreach ($st->fetchAll() as $i => $ts) {
                $key = 's' . ($i + 1);
                $code_key[$ts['code']] = $key;
                $ts['id'] = $key;
                $sections[] = $ts;
            }
        } catch (PDOException $e) {
            error_log('[cost_link_load_template] ' . $e->getMessage());
        }
    }

    $items = [];
    if ($template_id > 0) {
        try {
            $st = db()->prepare("SELECT * FROM cost_template_items WHERE template_id=? ORDER BY sort_order ASC, id ASC");
            $st->execute([$template_id]);
            foreach ($st->fetchAll() as $i => $ti) {
                $ti['id']          = 'n' . ($i + 1);
                $ti['section_key'] = $code_key[$ti['section_code']] ?? ($sections[0]['id'] ?? 's1');
                $items[] = $ti;
            }
        } catch (PDOException $e) {
            error_log('[cost_link_load_template] ' . $e->getMessage());
        }
    }

    return ['sections' => $sections, 'items' => $items];
}

/**
 * Bir malzeme tanımı için eşleşme anahtarını üretir.
 *
 * GELECEK KANCASI: material_definitions.cost_item_code alanı eklendiğinde
 * (bugün YOK — YAGNI) birebir eşleştirme burada devreye girer. Çağıran hiçbir
 * yer (cost_link_apply, api_maliyet_link.php) değişmeden bu tek fonksiyon
 * güncellenir. Bugün isim normalizasyonu ile çalışır (cost_normalize_var).
 */
function cost_link_match_key(array $material_def): string
{
    if (!empty($material_def['cost_item_code'])) {
        return cost_normalize_var((string)$material_def['cost_item_code']);
    }
    return cost_normalize_var((string)($material_def['name'] ?? ''));
}

/**
 * material_definitions.type → şablon kalem KODU adayları.
 *
 * Eşleştirmenin BİRİNCİL anahtarı budur; isim değil. Sebebi: malzeme adları
 * kuruluma göre serbestçe değişir ("30X50X14 CEKOK A-9" vs şablondaki
 * "PLASTİK KASA 30X40X18") ve isim eşleştirmesi gerçek veride pratikte hiç
 * tutmaz. Tip ise yapısal bir bilgidir — kasa/palet zaten TİPLİ FK'lardır
 * (loading_pallets.kasa_cinsi_id / palet_tipi_id) ve şablonun hazır kodları
 * (kasa, palet, kosebent, sapka, serit…) tip adlarıyla neredeyse birebir örtüşür.
 * Yalnız yazım farkı olan birkaç tip için burada takma ad tanımlanır.
 */
function cost_link_type_aliases(): array
{
    return [
        'kasa_cinsi'    => ['kasa', 'kasa_cinsi'],
        'palet_tipi'    => ['palet', 'palet_tipi'],
        'kasa_etiketi'  => ['kasa_etiket', 'kasa_etiketi', 'etiket'],
        'taban_kagidi'  => ['taban_kagit', 'taban_kagidi'],
        'kenar_kartonu' => ['kenar_karton', 'kenar_kartonu'],
        'kose_karton'   => ['kose_karton', 'kose_kartonu'],
        'kraft_kagit'   => ['kraft_kagit', 'kraft_kagidi'],
    ];
}

/** Bir malzeme satırı için denenecek şablon kodu adayları (öncelik sırasıyla) */
function cost_link_code_candidates(array $material_def): array
{
    $type = cost_normalize_var((string)($material_def['type'] ?? ''));
    if ($type === '') return [];
    $aliases = cost_link_type_aliases();
    $cands   = $aliases[$type] ?? [$type];
    if (!in_array($type, $cands, true)) $cands[] = $type;
    return array_values(array_unique(array_filter($cands)));
}

/**
 * Bir loading_record'a bağlı malzemeleri gruplayıp toplar: kasa cinsi,
 * palet tipi ve pallet_materials — üçü de material_definitions'a bağlı
 * "malzeme" satırlarıdır (lookup tipleri hariç tutulur).
 * Aynı malzeme birden çok palette geçiyorsa TEK satırda toplanır.
 */
function cost_link_materials(int $record_id): array
{
    if (cost_link_record_summary($record_id) === null) return [];
    if ($record_id <= 0) return [];

    $lookup_types = cost_link_lookup_types();
    $ph = implode(',', array_fill(0, count($lookup_types), '?'));

    // Hem ham toplam hem KASA-çarpanlı toplam çekilir; hangisinin geçerli
    // olduğunu material_calc_basis() belirler (aşağıda). Bazı malzemeler
    // (etiket, şale, taban kâğıdı, kenar kartonu) palet başına DEĞİL kasa
    // başına kullanılır — record_view.php'nin sağ paneli de aynı mantığı
    // uygular. Ham toplam bunları kasa sayısı katı kadar EKSİK gösterirdi.
    $sql = "SELECT md.id AS material_id, md.name, md.type,
                   SUM(x.qty) AS qty_raw, SUM(x.qty_kasa) AS qty_kasa
            FROM (
                SELECT kasa_cinsi_id AS material_id, kasa_adeti AS qty, kasa_adeti AS qty_kasa
                FROM loading_pallets
                WHERE loading_record_id = ? AND kasa_cinsi_id IS NOT NULL AND kasa_adeti > 0

                UNION ALL

                SELECT palet_tipi_id AS material_id, 1 AS qty, 1 AS qty_kasa
                FROM loading_pallets
                WHERE loading_record_id = ? AND palet_tipi_id IS NOT NULL

                UNION ALL

                SELECT pm.material_id AS material_id, pm.quantity AS qty,
                       pm.quantity * lp.kasa_adeti AS qty_kasa
                FROM pallet_materials pm
                JOIN loading_pallets lp ON lp.id = pm.loading_pallet_id
                WHERE lp.loading_record_id = ?
            ) x
            JOIN material_definitions md ON md.id = x.material_id
            WHERE md.type NOT IN ($ph)
            GROUP BY md.id, md.name, md.type
            HAVING SUM(x.qty) > 0
            ORDER BY md.name";

    try {
        $st = db()->prepare($sql);
        $st->execute(array_merge([$record_id, $record_id, $record_id], $lookup_types));
        $rows = $st->fetchAll();
    } catch (PDOException $e) {
        error_log('[cost_link_materials] ' . $e->getMessage());
        return [];
    }

    $out = [];
    foreach ($rows as $r) {
        // Kasa bazlı malzemelerde miktar = birim × kasa adedi (helpers.php'deki
        // material_calc_basis() tek otoritedir — stok/görüntüleme ile tutarlı kalsın).
        $basis = function_exists('material_calc_basis')
            ? material_calc_basis((string)$r['type'], (string)$r['name'])
            : 'palet';
        $qty = ($basis === 'kasa') ? (float)$r['qty_kasa'] : (float)$r['qty_raw'];

        $out[] = [
            'material_id' => (int)$r['material_id'],
            'name'        => (string)$r['name'],
            'type'        => (string)$r['type'],
            'qty'         => $qty,
            'key'         => cost_link_match_key($r),
            'code_keys'   => cost_link_code_candidates($r),
        ];
    }

    // v715: Yeni Palet Fişleri / Yükleme kayıtları kasa_stok_id ve palet_stok_id (stok_kartlar)
    // tutar; kolonlar ve stok_kartlar mevcutsa onları da maliyet eşlemesine dahil et.
    try {
        $pdo = db();
        $pdo->query('SELECT kasa_stok_id, palet_stok_id FROM loading_pallets LIMIT 0');
        $pdo->query('SELECT id, ad FROM stok_kartlar LIMIT 0');
        $stSk = $pdo->prepare("
            SELECT k.id AS kart_id, k.ad AS name, x.tip AS type, SUM(x.qty) AS qty
            FROM (
                SELECT kasa_stok_id AS kart_id, 'kasa_cinsi' AS tip, kasa_adeti AS qty
                FROM loading_pallets
                WHERE loading_record_id = ? AND kasa_stok_id IS NOT NULL AND kasa_adeti > 0
                UNION ALL
                SELECT palet_stok_id AS kart_id, 'palet_tipi' AS tip, 1 AS qty
                FROM loading_pallets
                WHERE loading_record_id = ? AND palet_stok_id IS NOT NULL
            ) x
            JOIN stok_kartlar k ON k.id = x.kart_id
            GROUP BY k.id, k.ad, x.tip
            HAVING SUM(x.qty) > 0
            ORDER BY k.ad
        ");
        $stSk->execute([$record_id, $record_id]);
        foreach ($stSk->fetchAll() as $sr) {
            $rowLike = ['name' => (string)$sr['name'], 'type' => (string)$sr['type']];
            $out[] = [
                'material_id' => -(int)$sr['kart_id'],
                'stok_kart_id'=> (int)$sr['kart_id'],
                'name'        => (string)$sr['name'],
                'type'        => (string)$sr['type'],
                'qty'         => (float)$sr['qty'],
                'key'         => cost_link_match_key($rowLike),
                'code_keys'   => cost_link_code_candidates($rowLike),
            ];
        }
    } catch (PDOException $e) {
        // Eski şemada kasa_stok_id / stok_kartlar yoksa sessizce atla
    }

    return $out;
}

/** cost_packaging_prices'ta ada göre en güncel aktif fiyatı arar. Bulamazsa 0. */
function cost_link_packaging_price(string $urun_adi): float
{
    $urun_adi = trim($urun_adi);
    if ($urun_adi === '') return 0.0;
    try {
        $st = db()->prepare("SELECT fiyat FROM cost_packaging_prices
                             WHERE is_active = 1 AND urun = ?
                             ORDER BY price_date DESC, id DESC LIMIT 1");
        $st->execute([$urun_adi]);
        $v = $st->fetchColumn();
        return $v !== false ? (float)$v : 0.0;
    } catch (PDOException $e) {
        return 0.0;
    }
}

/**
 * Şablondan kurulmuş $sections/$items dizilerine (maliyet_form.php'nin
 * !$is_edit bloğundaki biçimiyle) yükleme planı verisini uygular:
 *   - Eşleşen şablon kalemi → miktarı (qty) ezilir
 *     (yalnız calc_type='qty_price' VE qty_formula boş olan kalemlerde —
 *      formüllü/per_kg/fixed/percent kalemlerin miktar kavramı farklıdır,
 *      ezmek onları bozar)
 *   - Eşleşmeyen malzeme → yeni bir qty_price kalemi olarak eklenir
 *     (ilk include_in_total=1 bölüme; fiyatı varsa cost_packaging_prices'tan)
 *
 * Dönen: ['sections'=>..., 'items'=>..., 'matched'=>int, 'unmatched'=>int,
 *         'matched_codes'=>string[]] — matched_codes, gerçekten bir malzemeyle
 * eşleşmiş kalem kodlarıdır (çağıran taraf "hangi alan yükleme planından
 * geldi" ayrımını buradan yapar — calc_type='qty_price' olan HER kalemi değil).
 * Hiçbir DB yazımı yapmaz.
 */
function cost_link_apply(array $sections, array $items, array $materials): array
{
    // Bölüm yoksa (ör. "Boş sayfa" / tpl=-1) ERKEN ÇIKILMAZ — aksi halde
    // malzemeler sessizce kaybolur. Yerine maliyet_form.php/cost_compute()'daki
    // AYNI varsayılan-tek-bölüm deseni fabrikatörlenir; eşleşecek kalem
    // olmadığı için tüm malzemeler doğal olarak YENİ satır olarak eklenir.
    if (!$sections) {
        $sections = [[
            'id' => 's1', 'code' => 'genel', 'title' => 'Maliyet Kalemleri', 'basis_type' => 'sheet',
            'basis_value' => 0, 'basis_formula' => '', 'basis_label' => 'NET KG',
            'include_in_total' => 1, 'sort_order' => 1,
        ]];
    }

    // Eşleşmeye açık şablon kalemleri iki ayrı indekste tutulur:
    //   1) KOD indeksi  → birincil eşleştirme (malzeme TİPİ üzerinden, güvenilir)
    //   2) ETİKET indeksi → yedek (kullanıcı şablon kalemini malzeme adıyla
    //      birebir adlandırdıysa yine tutar)
    // Yalnız qty_price + qty_formula'sı boş kalemler adaydır; formüllü/per_kg/
    // fixed/percent kalemlerin miktar kavramı farklıdır, ezmek onları bozar.
    $code_to_key   = [];
    $label_to_key  = [];
    $formula_codes = []; // miktarı FORMÜLLE türeyen kalemler — ezilmez ama "sahiplenir"
    foreach ($items as $ikey => $it) {
        if ((string)($it['calc_type'] ?? 'qty_price') !== 'qty_price') continue;
        $code_key  = cost_normalize_var((string)($it['code'] ?? ''));
        $has_qtyf  = trim((string)($it['qty_formula'] ?? '')) !== '';
        if ($has_qtyf) {
            // Miktarı [kasa.miktar] gibi bir formülden gelir → miktarına DOKUNULMAZ,
            // ama malzemeyi temsil ettiği için mükerrer yeni satır da açılmamalı.
            if ($code_key !== '' && !isset($formula_codes[$code_key])) $formula_codes[$code_key] = $ikey;
            continue;
        }
        if ($code_key !== '' && !isset($code_to_key[$code_key])) $code_to_key[$code_key] = $ikey;
        $label_key = cost_normalize_var((string)($it['label'] ?? ''));
        if ($label_key !== '' && !isset($label_to_key[$label_key])) $label_to_key[$label_key] = $ikey;
    }

    // Yeni kalemlerin düşeceği bölüm: ilk include_in_total=1, yoksa ilk bölüm
    $target_section = (string)$sections[0]['id'];
    foreach ($sections as $s) {
        if ((int)($s['include_in_total'] ?? 1) === 1) { $target_section = (string)$s['id']; break; }
    }

    $matched = 0;
    $unmatched = 0;
    $tmp = 0;
    $matched_codes = []; // hangi kalem KODLARI gerçekten bir malzemeyle eşleşti (çağıran taraf için)
    $used_keys     = []; // bir şablon satırı yalnız BİR malzemeye verilir (aynı tipten
                         // iki malzeme varsa ikincisi yeni satır olur — veri kaybı yok)

    foreach ($materials as $m) {
        $ikey = null;

        // 1) TİP bazlı eşleştirme (birincil)
        foreach (($m['code_keys'] ?? []) as $cand) {
            if (isset($code_to_key[$cand]) && !isset($used_keys[$code_to_key[$cand]])) {
                $ikey = $code_to_key[$cand];
                break;
            }
        }

        // 2) İSİM bazlı eşleştirme (yedek)
        if ($ikey === null) {
            $key = (string)$m['key'];
            if ($key !== '' && isset($label_to_key[$key]) && !isset($used_keys[$label_to_key[$key]])) {
                $ikey = $label_to_key[$key];
            }
        }

        if ($ikey !== null) {
            $used_keys[$ikey] = true;
            $items[$ikey]['qty'] = $m['qty'];
            // Etiket, sevkiyatta GERÇEKTEN kullanılan malzemenin adına çekilir —
            // aksi halde belge "PLASTİK KASA 30X40X18" derken 2.696 adet
            // "30X50X14 CEKOK A-9" faturalanmış olur (yanıltıcı kayıt).
            // Kod ve birim fiyat şablondan KORUNUR (formüller ve fiyat listesi bozulmasın).
            $items[$ikey]['label'] = $m['name'];
            $matched_codes[] = (string)($items[$ikey]['code'] ?? '');
            $matched++;
            continue;
        }

        // 3) Formüllü kalem SAHİPLENMESİ — miktara dokunulmaz (formül yönetir),
        //    ama malzeme sayfada zaten temsil edildiği için mükerrer satır açılmaz.
        $claimed = null;
        foreach (($m['code_keys'] ?? []) as $cand) {
            if (isset($formula_codes[$cand]) && !isset($used_keys[$formula_codes[$cand]])) {
                $claimed = $formula_codes[$cand];
                break;
            }
        }
        if ($claimed !== null) {
            $used_keys[$claimed] = true;
            $items[$claimed]['label'] = $m['name'];
            $matched_codes[] = (string)($items[$claimed]['code'] ?? '');
            $matched++;
            continue;
        }

        $unmatched++;
        $tmp++;
        $items[] = [
            'id'           => 'ml' . $tmp,
            'section_key'  => $target_section,
            'code'         => cost_slug($m['name']),
            'label'        => $m['name'],
            'calc_type'    => 'qty_price',
            'qty'          => $m['qty'],
            'qty_formula'  => '',
            'unit'         => 'adet',
            'unit_price'   => cost_link_packaging_price($m['name']),
            'percent'      => 0,
            'percent_base' => 'ust_toplam',
            'formula'      => '',
            'is_income'    => 0,
            'note'         => '',
        ];
    }

    return [
        'sections'      => $sections,
        'items'         => $items,
        'matched'       => $matched,
        'unmatched'     => $unmatched,
        'matched_codes' => $matched_codes,
    ];
}

/**
 * Bir maliyet sayfası oluşturulduktan (linked_at) SONRA kaynak yükleme
 * kaydında değişiklik olup olmadığını tespit eder. Bu bir BULUŞSAL YÖNTEMDİR
 * — kesin garanti değildir (bkz. mimari notu: bir satırın silinmesi ve aynı
 * işlemde başka hiçbir satırın güncellenmemesi tespit edilemez).
 *
 * Hiçbir alanı değiştirmez, hiçbir şeyi kilitlemez — yalnız bilgi amaçlı
 * bir uyarı göstermek isteyen ekranlar için ['changed_at'=>...] ya da null döner.
 */
function cost_link_stale_info(int $record_id, ?string $linked_at): ?array
{
    if ($record_id <= 0 || !$linked_at || cost_link_record_summary($record_id) === null) return null;

    // NOT: fallback değeri lr.updated_at DEĞİL lr.created_at'tır — updated_at
    // hiç düzenlenmemiş kayıtlarda NULL kalır (migration DEFAULT NULL ekledi) ve
    // MySQL GREATEST() tek bir NULL argümanla TÜM sonucu NULL yapar; bu da
    // palet/malzeme değişse bile uyarıyı sessizce hep devre dışı bırakırdı.
    // created_at her zaman NOT NULL (DEFAULT CURRENT_TIMESTAMP) — güvenli taban.
    try {
        $st = db()->prepare("SELECT GREATEST(
                COALESCE(lr.updated_at, lr.created_at),
                COALESCE((SELECT MAX(lp.updated_at) FROM loading_pallets lp
                          WHERE lp.loading_record_id = lr.id), lr.created_at),
                COALESCE((SELECT MAX(pm.created_at) FROM pallet_materials pm
                          JOIN loading_pallets lp2 ON lp2.id = pm.loading_pallet_id
                          WHERE lp2.loading_record_id = lr.id), lr.created_at)
            ) AS son_degisim
            FROM loading_records lr WHERE lr.id = ?");
        $st->execute([$record_id]);
        $row = $st->fetch();
    } catch (PDOException $e) {
        return null;
    }
    if (!$row || !$row['son_degisim']) return null;

    if (strtotime((string)$row['son_degisim']) > strtotime($linked_at)) {
        return ['changed_at' => $row['son_degisim']];
    }
    return null;
}
