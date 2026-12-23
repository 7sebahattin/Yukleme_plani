<?php
// =========================================================
// scripts/siparis_gate_static_smoke.php — Siparişler (v371) STATİK değişmezleri
// Kaynak koda bakar (sayfa çalıştırmaz): kapı tek kaynak, her uç oturum + kapı +
// (POST'ta) CSRF ister, migrate yalnız migrate.php'de, dosya sunumu başlıkları,
// SW siparis*.php'yi önbelleğe almaz, sürüm eşitliği. CLI; DB'ye dokunmaz.
//   php scripts/siparis_gate_static_smoke.php
// =========================================================
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
$ROOT = dirname(__DIR__);
$pass = 0; $fail = 0;
function ok(string $n, bool $v, string $d = ''): void { global $pass, $fail; if ($v) { $pass++; echo "PASS $n\n"; } else { $fail++; echo "FAIL $n" . ($d !== '' ? " :: $d" : '') . "\n"; } }
function oku(string $f): string { global $ROOT; return is_file($ROOT . '/' . $f) ? (string)file_get_contents($ROOT . '/' . $f) : ''; }
/** PHP yorumlarını atar (yorumdaki ad/anahtar sözcük yanlış alarm vermesin); HTML/string içeriği kalır. */
function kod_oku(string $f): string {
    $src = oku($f);
    $out = '';
    foreach (token_get_all($src) as $t) {
        if (is_array($t)) { if ($t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT) continue; $out .= $t[1]; }
        else $out .= $t;
    }
    return $out;
}

$helpers = oku('config/helpers.php'); $index = oku('index.php'); $sw = oku('sw.js');
$core = oku('config/siparis_core.php'); $migrate = oku('migrate.php'); $auth = oku('config/auth.php');

// Kök dizindeki tüm sipariş uç/sayfaları (partial `_siparis_liste.php` "_" ile başlar, eşleşmez)
$sayfalar = [];
foreach (glob($ROOT . '/siparis*.php') ?: [] as $f) {
    if (str_contains((string)file_get_contents($f), 'http_response_code(410)')) continue;   // v627: 410 tombstone (siparis_vade.php) — rol_kapilari_smoke denetler
    $sayfalar[] = basename($f);
}
sort($sayfalar);
$BEKLENEN = ['siparis_ayarlar.php', 'siparis_belge.php', 'siparis_beyan_bagla.php', 'siparis_cari.php', 'siparis_denge.php', 'siparis_dosya.php', 'siparis_eml.php', 'siparis_invoice.php', 'siparis_kaydet.php', 'siparis_kesinti.php',
             'siparis_mail.php', 'siparis_odeme.php', 'siparis_odemeler.php', 'siparis_paylas.php', 'siparis_pkl.php', 'siparis_push.php', 'siparis_view.php', 'siparis_yazdir.php', 'siparis_yukle.php', 'siparis_zip.php', 'siparisler.php'];

echo "=== Kapı tek kaynak ===\n";
ok('helpers.php can_siparis() tanımlı', str_contains($helpers, 'function can_siparis(string $perm): bool'));
ok('can_siparis fail-closed (can() yoksa false)', (bool)preg_match("/function can_siparis[^{]*\{\s*if \(!function_exists\('can'\)\) return false;/", $helpers));
$a = strpos($helpers, 'function nav_ptak_sayfalari(): array {'); $b = strpos($helpers, 'function render_desktop_sidebar(');
$c = strpos($helpers, 'function can_siparis(');
ok('can_siparis nav_ptak_sayfalari ile render_desktop_sidebar ARASINDA (rol_kapilari_smoke eval bölgesi)',
    $a !== false && $b !== false && $c !== false && $a < $c && $c < $b);
ok("sidebar OGL sayfa izni", str_contains($helpers, "\$p_sip   = role_matrix_page_can('siparis','ogl');"));
ok('sidebar sipariş bağlantısı $p_sip kapılı', str_contains($helpers, "if (\$p_sip)  \$o[] = \$ge('siparisler.php'"));
$topnavStart = strpos($helpers, '<nav class="topnav">');
$topnavGate = $topnavStart === false ? false : strpos($helpers, "<?php if (role_matrix_page_can('siparis','ogl')): ?>", $topnavStart);
$topnavLink = $topnavStart === false ? false : strpos($helpers, 'siparisler.php', $topnavStart);
ok('topnav OGL bağlantısı bağımsız sayfa kapılı', $topnavGate !== false && $topnavLink !== false && $topnavGate < $topnavLink);
ok('Ürün Siparişler ayrı sayfa kapısı kullanır', str_contains($helpers, "role_matrix_page_can('siparis','urun')") && str_contains(oku('urun_siparis.php'), "require_siparis('read', 'urun');"));
ok('OGL route kapısı açık sayfa parametresi ve gerçek read kontrolü içerir', str_contains($core, "string \$page = 'ogl'") && str_contains($core, "role_matrix_page_can('siparis',\$page,'read')"));
ok("nav_alt_izinler OGL bağımsız sayfa izni", str_contains($helpers, "'siparis' => \$fn && role_matrix_page_can('siparis','ogl')"));
ok('nav_alt_sayfalar siparis kaydı (siparisler.php, 3B ikon (v580), grup Operasyon)',
    (bool)preg_match("/'siparis' => \['href' => 'siparisler\.php',[^\n]*'grup' => 'Operasyon', 'ikon' => 'assets\/nav-icons\/3d\/siparisler\.png'\]/", $helpers));
ok("first_allowed_page OGL bağımsız sayfa izni", str_contains($helpers, "'siparisler.php'     => role_matrix_page_can('siparis','ogl')"));
ok('nav_aktif_anahtar siparis bölümü', str_contains($helpers, "'siparis' => \$a_sip") && str_contains($helpers, "\$a_sip   = in_array(\$cur, ['siparisler.php'"));
ok('index.php OGL kartı tek kaynak nav_menu_modeli() ile (sidebar bağımsız sayfa kapısıyla aynı)', str_contains($index, "nav_menu_modeli('')") && !str_contains($index, '<a href="siparisler.php"'));
ok('index.php bölüm görünürlüğü nav_menu_modeli() üzerinden çizilir (elle kopya kapı yok)', str_contains($index, "nav_menu_modeli('')") && str_contains($index, "empty(\$__hg['ogeler'])"));
ok('siparis.* yetkileri helpers.php\'de YALNIZ can_siparis içinde okunuyor (4 çağrı)', substr_count($helpers, "can('siparis.") === 4,
    'sayım: ' . substr_count($helpers, "can('siparis."));
foreach (['index.php', 'migrate.php'] as $f) {
    ok("$f kapıyı can('siparis.*') ile KOPYALAMIYOR", preg_match("/\bcan\('siparis\./", oku($f)) === 0);
}
ok('sipariş sayfa/uçları sayısı beklenenle aynı (Paket 2 dosyaları mevcut)', $sayfalar === $BEKLENEN,
    'bulunan: ' . implode(',', $sayfalar) . ' | eksik: ' . implode(',', array_diff($BEKLENEN, $sayfalar)));
foreach ($sayfalar as $f) {
    $k = kod_oku($f);
    ok("$f require_login() çağırıyor", str_contains($k, 'require_login()'));
    ok("$f require_siparis( kapısı var", str_contains($k, 'require_siparis('));
    ok("$f kapıyı can('siparis.*') ile KOPYALAMIYOR", preg_match("/\bcan\('siparis\./", $k) === 0);
}
ok("siparisler.php birebir require_siparis('read'); satırı (bottomnav kapı iğnesi)", str_contains(oku('siparisler.php'), "require_siparis('read');"));

echo "\n=== POST uçlarında CSRF mutasyondan ÖNCE ===\n";
$MUT = ['siparis_alan_elle', 'siparis_alan_kilidi_kaldir', 'siparis_catisma_coz', 'siparis_durum_degistir', 'siparis_durum_ilerlet',
        'siparis_sevkiyat_elle_ac', 'siparis_sevkiyat_sil', 'siparis_belge_sil', 'siparis_dosya_kaydet', 'siparis_belge_isle',
        'siparis_pkl_kaydet_taslak', 'siparis_pkl_uret', 'siparis_profil_kaydet', 'siparis_profil_sil', 'siparis_sayac_ayarla',
        'siparis_beyan_bagla', 'siparis_beyan_bag_kaldir', 'siparis_sevkiyat_yenile',
        // v378: siparis_yukle.php döngüsü ortak fonksiyona taşındı (dosyada siparis_dosya_kaydet( artık geçmez → bu ad olmadan CSRF denetimi sessizce düşerdi)
        'siparis_dosya_yukle_isle', 'siparis_mail_baslat', 'siparis_mail_adim', 'siparis_mail_vazgec', 'siparis_mail_ayar_kaydet',
        // v400: tek seferlik veri geçişi (UPDATE yazar) — yalnız config/siparis_evrak.php + migrate.php çağırır
        'siparis_evrak_gecis_uygula',
        // v411: evrak takımı mail alıcıları (hks_kv) — yalnız siparis_ayarlar.php POST'u
        'siparis_evrak_mail_ayar_kaydet',
        // v442: OGL invoice — PDF üretimi / e-fatura yükleme (belge + dosya yazar) / ayar (hks_kv) — yalnız siparis_invoice.php + siparis_ayarlar.php POST'u
        'siparis_inv_uret', 'siparis_inv_efatura_yukle', 'siparis_inv_ayar_kaydet',
        // v490: OGL ödeme avizosu → ödeme yazar (siparis_odeme_ekle) — görünüm sayfaları çağırmaz; yalnız config/siparis_mail.php (uç: siparis_mail.php CSRF ister)
        'siparis_odeme_aviz_isle'];
$mutRe = '/\b(' . implode('|', $MUT) . ')\s*\(/';
foreach ($sayfalar as $f) {
    $k = kod_oku($f);
    if (!preg_match($mutRe, $k, $m, PREG_OFFSET_CAPTURE)) continue;
    $ilk = $m[0][1];
    $cs = strpos($k, 'csrf_check(');
    ok("$f: csrf_check( var ve ilk mutasyon ({$m[1][0]}) öncesinde", $cs !== false && $cs < $ilk);
    ok("$f: mutasyon POST'a bağlı", (bool)preg_match("/REQUEST_METHOD'\]\s*(!==|===)\s*'POST'/", $k));
    ok("$f: yazma kapısı require_siparis('write'|'delete'|'match') içeriyor", (bool)preg_match("/require_siparis\('(write|delete|match)'\)|can_siparis\('(write|delete|match)'\)/", $k));
}
foreach (['siparis_dosya.php', 'siparis_eml.php', 'siparis_zip.php', 'siparis_belge.php', 'siparis_view.php', 'siparisler.php', 'siparis_ayarlar.php', 'siparis_yazdir.php', 'siparis_paylas.php', 'siparis_cari.php', 'siparis_odemeler.php', 'siparis_denge.php'] as $f) {
    $k = kod_oku($f);
    if ($k === '') continue;
    // GET-only görünüm sayfaları (POST'u siparis_kaydet/… uçlarına gider): ayarlar sayfası profil/sayaç formu içerebilir → muaf.
    if ($f === 'siparis_ayarlar.php') continue;
    ok("$f: doğrudan veri değiştiren çekirdek çağrısı YOK", preg_match($mutRe, $k) === 0);
}

echo "\n=== Yetki kataloğu ve seed ===\n";
foreach (['siparis.read', 'siparis.write', 'siparis.delete', 'siparis.match'] as $p) {
    ok("katalogda $p", str_contains($auth, "'$p'"));
    ok("admin seed listesinde $p", str_contains($helpers, "'$p'"));
}
ok("katalog grubu 'Siparişler'", str_contains($auth, "'Siparişler' => ["));
ok('operator seed: siparis.read/write/match', (bool)preg_match("/'operator' => \[[^\]]*'siparis\.read','siparis\.write','siparis\.match'\]/", $helpers));
ok('operator seed siparis.delete İÇERMİYOR', (bool)preg_match("/'operator' => \[[^\]]*\]/", $helpers, $om) && !str_contains($om[0], 'siparis.delete'));
ok('viewer + muhasebe seed: yalnız siparis.read',
    (bool)preg_match("/'viewer'   => \[[^\]]*'siparis\.read'\]/", $helpers) && (bool)preg_match("/'muhasebe' => \[[^\]]*'siparis\.read'/", $helpers));
ok('sync_depot_name_in_data siparis_sevkiyatlar + siparis_belgeler', str_contains($helpers, "['siparis_sevkiyatlar',      'depo']") && str_contains($helpers, "['siparis_belgeler',         'depo']"));

echo "\n=== Şema yalnız migrate.php'den ===\n";
$cagiran = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($ROOT, FilesystemIterator::SKIP_DOTS)) as $f) {
    $yol = str_replace('\\', '/', (string)$f);
    if (!str_ends_with($yol, '.php') || str_contains($yol, '/vendor/') || str_contains($yol, '/scripts/') || str_contains($yol, '/.git/')) continue;
    if (preg_match('/\bsiparis_migrate\s*\(/', kod_oku(substr($yol, strlen($ROOT) + 1)))) $cagiran[] = substr($yol, strlen($ROOT) + 1);
}
sort($cagiran);
ok('siparis_migrate() yalnız tanım + migrate.php', $cagiran === ['config/siparis_core.php', 'migrate.php'], implode(',', $cagiran));
ok('migrate.php sipariş kartı: CSRF + audit + id="siparis" (v388: kart mg_kart_ac(\'siparis\') ile açılır, render çıktısı migrate_panel_smoke.php\'de)',
    str_contains($migrate, "'ne'] ?? '') === 'siparis'") && str_contains($migrate, "audit_log_event('migrate', 'siparis'") && str_contains($migrate, "mg_kart_ac('siparis')"));
ok('migrate.php kartı ne=siparis formu + 10 tabloyu siparis_tablolar() ile listeler', str_contains($migrate, 'name="ne" value="siparis"') && str_contains($migrate, 'siparis_tablolar()'));
ok('db.php siparis_ tablosunu auto-migration\'a eklemiyor', !str_contains(oku('config/db.php'), 'siparis_'));
ok('helpers.php siparis_tablolar içermiyor (IIFE migrasyonuna eklenmedi)', !str_contains($helpers, 'siparis_tablolar'));
ok('DDL\'de ALTER yok', stripos($core, 'ALTER TABLE') === false);
ok('DDL\'de FOREIGN KEY yok (bütünlük uygulama kodunda)', stripos($core, 'FOREIGN KEY') === false);

echo "\n=== Güvenlik: PKL / ayrıştırıcı / dosya sunumu ===\n";
$pkl = kod_oku('config/siparis_pkl.php');
ok('siparis_pkl.php mevcut', $pkl !== '');
ok('siparis_pkl.php PhpOffice kullanmıyor (doğrudan XML yamalama)', $pkl !== '' && stripos($pkl, 'PhpOffice') === false);
ok('siparis_pkl.php exec/shell_exec/eval/popen YOK', $pkl !== '' && preg_match('/\b(exec|shell_exec|passthru|system|popen|proc_open|eval)\s*\(/', $pkl) === 0);
$pdf = kod_oku('config/siparis_pdf.php');
ok('siparis_pdf.php strict_types DEĞİL (gevşek tip dönüşümüne dayanır)', $pdf !== '' && !preg_match('/declare\s*\(\s*strict_types\s*=\s*1/', $pdf));
ok('siparis_pdf.php exec/shell_exec/eval YOK', $pdf !== '' && preg_match('/\b(exec|shell_exec|passthru|system|popen|proc_open|eval)\s*\(/', $pdf) === 0);
$dosya = oku('siparis_dosya.php');
ok('siparis_dosya.php nosniff', str_contains($dosya, 'nosniff'));
ok('siparis_dosya.php no-store', str_contains($dosya, 'no-store'));
ok('siparis_dosya.php session_write_close', str_contains($dosya, 'session_write_close'));
ok('siparis_dosya.php belge görünürlük (depo) kapısı', str_contains($dosya, 'siparis_belge_gorunur('));
ok('siparis_zip.php belge görünürlük (depo) kapısı', str_contains(oku('siparis_zip.php'), 'siparis_belge_gorunur('));
ok('storage/siparis/.htaccess "Require all denied"', str_contains(oku('storage/siparis/.htaccess'), 'Require all denied'));
$gi = oku('.gitignore');
ok('.gitignore storage/siparis/* + !storage/siparis/.htaccess', str_contains($gi, 'storage/siparis/*') && str_contains($gi, '!storage/siparis/.htaccess'));
ok('PKL şablonu templates/excel/pkl_v14_blank.xlsx mevcut', is_file($ROOT . '/templates/excel/pkl_v14_blank.xlsx'));

echo "\n=== v378: Mailden al — tek yazma yolu, salt okunur posta kutusu, adres repoda yok ===\n";
$yukle = kod_oku('siparis_yukle.php'); $esl = kod_oku('config/siparis_eslestir.php'); $sm = kod_oku('config/siparis_mail.php'); $smUc = kod_oku('siparis_mail.php');
ok('siparis_dosya_yukle_isle() config/siparis_eslestir.php\'de tanımlı', str_contains($esl, 'function siparis_dosya_yukle_isle('));
ok('siparis_yukle.php ortak fonksiyonu çağırıyor, siparis_dosya_kaydet / siparis_belge_isle\'yi DOĞRUDAN çağırmıyor (tek yol)',
    str_contains($yukle, 'siparis_dosya_yukle_isle(') && !preg_match('/\b(siparis_dosya_kaydet|siparis_belge_isle)\s*\(/', $yukle));
ok('siparis_mail.php (config) tek yazma yolu: siparis_dosya_kaydet / siparis_belge_isle doğrudan çağrılmıyor, siparis_dosya_yukle_isle çağrılıyor',
    $sm !== '' && str_contains($sm, 'siparis_dosya_yukle_isle(') && !preg_match('/\b(siparis_dosya_kaydet|siparis_belge_isle)\s*\(/', $sm));
ok('siparis_dosya_kaydet kaynak beyaz listesi [\'yukleme\', \'mail\']', str_contains($core, "in_array(\$kaynak, ['yukleme', 'mail'], true)"));
ok('mail yolu silinmiş belgeyi geri getirmez (silineni_geri_getir => false)', str_contains($sm, "'silineni_geri_getir' => false"));
ok('config/siparis_mail.php: eval/exec/shell_exec/system/unserialize YOK', $sm !== '' && !preg_match('/\b(eval|exec|shell_exec|passthru|system|popen|proc_open|unserialize)\s*\(/', preg_replace('/\$(?:pdo|db)->exec\(/', '', $sm)));
ok('config/siparis_mail.php: IMAP istemci metodu çağrılmıyor (posta kutusuna yalnız mail_ek_hazirla ile gidilir)',
    $sm !== '' && !preg_match('/->(uidAra|uidMesaj|uidParca|klasorAc|komut|ekle|girisYap|baslat)\s*\(/', $sm) && !preg_match('/\bmail_imap_baglan\s*\(/', $sm) && str_contains($sm, 'mail_ek_hazirla('));
ok('config/siparis_mail.php: gelen-kutusu sorgusu mail_gonderilen_disla_sql() içeriyor', str_contains($sm, 'mail_gonderilen_disla_sql()'));
ok('config/siparis_mail.php: şemasız (CREATE/ALTER/DROP TABLE yok; ayar hks_kv\'de)', $sm !== '' && !preg_match('/\b(CREATE|ALTER|DROP)\s+TABLE\b/i', $sm) && str_contains($sm, "'siparis_mail_ayar'"));
ok('config/siparis_mail.php: kapıyı can(\'mail.*\') / can(\'siparis.*\') ile KOPYALAMIYOR', preg_match("/\bcan\('(mail|siparis)\./", $sm) === 0 && str_contains($sm, "can_siparis('write') && can_mail('read')"));
ok('config/siparis_mail.php: Reply-To ile eşleştirme YOK (reply_to_addr sorguda geçmez)', !str_contains($sm, 'reply_to'));
preg_match_all('/error_log\(([^;]*)\);/', $sm, $em);
ok('config/siparis_mail.php: error_log yalnız sabit metin / mail_redact / sınıf adı', !array_filter($em[1], fn($a) => !str_contains($a, 'mail_redact(') && !preg_match("/^'[^']*'(?: \. get_class\(\\\$e\))?$/", trim($a))), json_encode($em[1]));
ok('siparis_mail.php (uç): require_siparis(\'write\') + siparis_mail_yetkisi() + mail_no_store()', str_contains($smUc, "require_siparis('write')") && str_contains($smUc, 'siparis_mail_yetkisi()') && str_contains($smUc, 'mail_no_store()'));
ok('siparis_mail.php (uç): session_write_close (IMAP beklerken oturum kilidi tutulmaz)', str_contains($smUc, 'session_write_close()'));
$cs = strpos($smUc, 'csrf_check('); $ilk = preg_match('/\bsiparis_mail_(baslat|adim|vazgec)\s*\(/', $smUc, $mm0, PREG_OFFSET_CAPTURE) ? $mm0[0][1] : false;
ok('siparis_mail.php (uç): csrf_check ilk mutasyondan ÖNCE', $cs !== false && $ilk !== false && $cs < $ilk);
ok('siparis_mail.php (uç): GET → 405, yalnız POST', (bool)preg_match("/REQUEST_METHOD'\]\s*!==\s*'POST'/", $smUc) && str_contains($smUc, '405'));
$swKural = preg_match('#(/\\\\/siparis\(ler\|_\[a-z\]\+\)\?\\\\\.php\(\\\\/\|\$\)/)\.test\(u\.pathname\)#', $sw, $swm) ? $swm[1] : '';
$swPcre = $swKural !== '' ? '#' . str_replace('\\/', '/', trim($swKural, '/')) . '#' : '#^$#';
ok('sw.js bypass regex\'i siparis_mail.php\'yi KAPSIYOR (uç adı tek alt çizgili ek olmalı)', $swKural !== '' && preg_match($swPcre, '/siparis_mail.php') === 1 && preg_match($swPcre, '/siparis_mail_tara.php') === 0, $swPcre);
$epostaRe = '/[a-z0-9._%+-]+@(?!ornek\.test\b)[a-z0-9-]+(?:\.[a-z0-9-]+)*\.[a-z]{2,}/i';
foreach (['config/siparis_mail.php', 'siparis_mail.php', 'siparisler.php', 'siparis_ayarlar.php', '_siparis_ortak.php', 'assets/siparis.js', 'assets/siparis.css', 'scripts/siparis_mail_smoke.php', 'scripts/_siparis_mail_test_lib.php', 'scripts/siparis_ui_render.php',
    'siparis_yazdir.php', 'config/siparis_yazdir.php', 'assets/siparis_yazdir.js', 'scripts/siparis_yazdir_smoke.php', 'scripts/siparis_yazdir_smoke.js',
    'siparis_paylas.php', 'config/siparis_wp.php', 'assets/siparis_wp.js',
    'siparis_cari.php', 'siparis_odemeler.php', 'siparis_denge.php', 'config/siparis_cari.php', 'config/siparis_denge.php', 'scripts/siparis_cari_smoke.php', 'scripts/siparis_denge_ui_smoke.php',
    'siparis_eml.php', 'config/siparis_pkl.php', 'siparis_view.php', 'scripts/siparis_pkl_mail_smoke.php',
    'siparis_invoice.php', 'config/siparis_invoice.php', 'scripts/siparis_invoice_ui_smoke.php',
    'config/siparis_odeme_aviz.php', 'scripts/siparis_odeme_aviz_smoke.php'] as $f) {
    $t = str_ends_with($f, '.php') ? kod_oku($f) : oku($f);
    ok("$f: gerçek e-posta adresi YOK (yalnız @ornek.test)", $t !== '' && preg_match($epostaRe, $t, $em2) === 0, $em2[0] ?? '');
}
ok('siparis_ayarlar.php: "X adına Y" yönlendirmesi + mail_ayar POST (siparis.delete kapısı)', str_contains(oku('siparis_ayarlar.php'), "Mailde 'X adına Y' görünüyorsa iki adresi de ekleyin.") && str_contains(oku('siparis_ayarlar.php'), "\$islem === 'mail_ayar'") && (bool)preg_match("/'mail_ayar'\) \{\s*require_siparis\('delete'\)/", oku('siparis_ayarlar.php')));
ok('belge kökeni rozeti: siparis_view.php + siparis_belge.php kaynak=mail', str_contains(oku('siparis_view.php'), "\$b['kaynak'] === 'mail'") && str_contains(oku('siparis_belge.php'), "\$b['kaynak'] === 'mail'"));
ok('siparis_bag_yaz olay metni "(mailden)"', str_contains($esl, "' (mailden)'"));

echo "\n=== v411: Evrak takımı mail taslağı (siparis_eml.php) ===\n";
$emlUc = kod_oku('siparis_eml.php'); $ayr = kod_oku('siparis_ayarlar.php');
ok('uç adı TEK alt çizgili: siparis_eml.php; sw.js bypass regex\'i kapsar; config/ altında aynı ad YOK (v385 basename kuralı)', is_file($ROOT . '/siparis_eml.php') && !is_file($ROOT . '/config/siparis_eml.php') && $swKural !== '' && preg_match($swPcre, '/siparis_eml.php') === 1, $swPcre);
ok('uç: require_siparis(\'read\') + siparis_no_store() + session_write_close() + GET dışı 405 + depo kapısı', str_contains($emlUc, "require_siparis('read');") && str_contains($emlUc, 'siparis_no_store();') && str_contains($emlUc, 'session_write_close();')
    && (bool)preg_match("/REQUEST_METHOD'\] \?\? 'GET'\) !== 'GET'/", $emlUc) && str_contains($emlUc, '405') && str_contains($emlUc, 'siparis_gorunur($sev)'));
ok('uç: nosniff + no-store + CSP sandbox + message/rfc822; CSRF/mutasyon yok', str_contains($emlUc, 'nosniff') && str_contains($emlUc, 'private, no-store') && str_contains($emlUc, "sandbox; default-src 'none'") && str_contains($emlUc, 'message/rfc822') && !str_contains($emlUc, 'csrf_check(') && preg_match($mutRe, $emlUc) === 0);
ok('uç: audit siparis_evrak_eml yalnız alıcı SAYISI', (bool)preg_match("/audit_log_event\('siparis_evrak_eml', 'siparis', \(int\)\\\$sev\['id'\], null, \['alici' => count\(\\\$taslak\['kime'\]\)\]\)/", $emlUc));
ok('siparis_ayarlar.php: evrak_mail_ayar POST require_siparis(\'delete\') ile', (bool)preg_match("/'evrak_mail_ayar'\) \{\s*require_siparis\('delete'\)/", $ayr));
ok('evrak taslağı ayarı şemasız (config/siparis_pkl.php CREATE/ALTER TABLE yok; anahtar siparis_evrak_mail_ayar)', !preg_match('/\b(CREATE|ALTER|DROP)\s+TABLE\b/i', $pkl) && str_contains($pkl, "'siparis_evrak_mail_ayar'"));

echo "\n=== v382: Açık Sevkiyatlar yazdırma ===\n";
$yzUc = kod_oku('siparis_yazdir.php'); $yzCfg = kod_oku('config/siparis_yazdir.php'); $yzJs = oku('assets/siparis_yazdir.js');
ok('uç adı TEK alt çizgili: siparis_yazdir.php (sw bypass regex\'i kapsar); iki ekli ad (siparis_acik_yazdir.php) YOK', is_file($ROOT . '/siparis_yazdir.php') && !glob($ROOT . '/siparis_*_*yazdir*.php') && !glob($ROOT . '/siparis_*_*_*.php'));
ok('uç: require_siparis(\'read\') + siparis_no_store() + session_write_close() + GET dışı 405', str_contains($yzUc, "require_siparis('read');") && str_contains($yzUc, 'siparis_no_store();') && str_contains($yzUc, 'session_write_close();')
    && (bool)preg_match("/REQUEST_METHOD'\] \?\? 'GET'\) !== 'GET'/", $yzUc) && str_contains($yzUc, '405'));
ok('uç: JSON + nosniff başlıkları; yazan uç DEĞİL (CSRF gerekmez: yalnız GET) — yalnız audit yazar', str_contains($yzUc, 'application/json') && str_contains($yzUc, 'nosniff') && !str_contains($yzUc, 'csrf_check(') && preg_match($mutRe, $yzUc) === 0);
ok('sw.js bypass regex\'i /siparis_yazdir.php\'yi KAPSIYOR (şoför verisi önbelleğe girmez), siparis_acik_yazdir.php\'yi KAPSAMAZ (bu yüzden ad yasak)', $swKural !== '' && preg_match($swPcre, '/siparis_yazdir.php') === 1 && preg_match($swPcre, '/siparis_acik_yazdir.php') === 0, $swPcre);
ok('siparis_yazdir.js sw SHELL\'de DEĞİL (siparis.js emsali: modül JS\'i önbelleğe alınmaz)', !str_contains($sw, 'siparis_yazdir'));
ok('config/siparis_yazdir.php: yalnız SELECT; çıktı/exit/DDL yok; kapıyı can(\'siparis.*\') ile kopyalamıyor', $yzCfg !== '' && !preg_match('/\b(INSERT|UPDATE|DELETE|ALTER|CREATE|DROP)\s/', $yzCfg) && !preg_match('/\b(echo|print|die)\b/', $yzCfg) && preg_match("/\bcan\('siparis\./", $yzCfg) === 0);
ok('audit: siparis_yazdir eylemi, ad/telefon/arama metni YAZILMAZ (yalnız adet/amac/kapsam/kesildi/arama bayrağı)', str_contains($yzUc, "siparis_audit('siparis_yazdir', null, null, ['adet' => ") && str_contains($yzUc, "'amac' => \$amac, 'kapsam' => \$okunan['kapsam'], 'kesildi' =>") && str_contains($yzUc, "'arama' => \$F['q'] !== ''") && !preg_match('/siparis_audit\([^;]*(sofor|telefon)/i', $yzUc));
ok('v403: şoför telefonu + yurt içi gümrük yalnız *_hazir() ile SELECT\'e eklenir (kolon yokken SQL hatası olmasın); şoför ADI basılmaz', str_contains($yzCfg, 'siparis_sofor_hazir($pdo)') && str_contains($yzCfg, 'siparis_yurtici_gumruk_hazir($pdo)') && substr_count($yzCfg, 's.sofor_telefon') === 1 && substr_count($yzCfg, 's.yurtici_gumruk') === 1 && !str_contains($yzCfg, 's.sofor_adi'));
ok('v403: siparisler.php her bölümde üç yazdırma düğmesi (yazdir/pdf/resim) + bolum parametresi', str_contains(oku('siparisler.php'), 'data-sip-yazdir="resim"') && str_contains(oku('siparisler.php'), "'bolum' => \$bolumAdi") && str_contains(oku('siparisler.php'), "'sipEvrak' => 'evrak', 'sipKapali' => 'kapali'"));
ok('ülke haritası siparis_yazdir_ulke_haritasi(): 12 mal alıcı ID', substr_count(preg_replace('/\s+/', ' ', (string)substr($yzCfg, (int)strpos($yzCfg, 'function siparis_yazdir_ulke_haritasi'), 1800)), "' => ['kod' =>") === 12);
ok('beyan driver_* / hks_ulke_ad / PO dosya adı YOK (şoför kaynağı yalnız sevkiyat; ülke yalnız alici_kodu/adı)', !preg_match('/driver_|hks_ulke|orijinal_ad|disk_adi/', $yzCfg));
ok('planlanan_* basılmaz (SELECT\'te yok)', !str_contains($yzCfg, 'planlanan_'));
ok('liste/yazdırma filtresi TEK fonksiyon: siparis_liste_filtre() siparisler.php + siparis_yazdir.php\'de çağrılır; WHERE kopyası yok', str_contains(kod_oku('siparisler.php'), 'siparis_liste_filtre($_GET)') && str_contains($yzUc, 'siparis_liste_filtre($_GET)')
    && !str_contains(kod_oku('siparisler.php'), 's.deleted_at IS NULL\'') && !str_contains($yzCfg, "LIKE :q") && str_contains($core, 'function siparis_liste_filtre(array $get): array'));
ok('siparis_url() geriye uyumlu 2. parametre ($sayfa = \'siparisler.php\')', str_contains($core, "function siparis_url(array \$override, string \$sayfa = 'siparisler.php'): string"));
ok('siparis_yazdir.js: kullanıcı verisi esc() ile; innerHTML yalnız esc\'li rapor dizgisi; fetch same-origin + no-store; window.open fetch\'ten ÖNCE', str_contains($yzJs, 'function esc(') && str_contains($yzJs, "credentials: 'same-origin'") && str_contains($yzJs, "cache: 'no-store'")
    && strpos($yzJs, "window.open('', '_blank')") !== false && strpos($yzJs, "window.open('', '_blank')") < strpos($yzJs, "getir(btn, 'yazdir')") && !preg_match('/eval\s*\(|new Function\(/', $yzJs));
ok('siparis_yazdir.js: toplam satırı tbody sonunda (tfoot yok), @page A4 yatay', !str_contains($yzJs, '<tfoot') && str_contains($yzJs, '@page{size:A4 landscape'));
ok('siparisler.php: yazdırma düğmeleri data-sip-yazdir ile (satır içi onclick yok), script defer', str_contains(oku('siparisler.php'), 'data-sip-yazdir="yazdir"') && str_contains(oku('siparisler.php'), 'siparis_yazdir.js?v=') && !preg_match('/onclick=.*sip-yazdir|data-sip-yazdir[^>]*onclick/', oku('siparisler.php')));
ok('yükleme kartı native <details> (v382); eski <section class="card sip-yukle"> YOK', str_contains(oku('siparisler.php'), '<details class="card sip-yukle" id="yukle" data-sip-yukle') && !str_contains(oku('siparisler.php'), '<section class="card sip-yukle"'));

echo "\n=== v394: WP Paylaş ===\n";
$wpUc = kod_oku('siparis_paylas.php'); $wpCfg = kod_oku('config/siparis_wp.php'); $wpJs = oku('assets/siparis_wp.js'); $lst = oku('_siparis_liste.php');
ok('uç: require_siparis(\'read\') + siparis_no_store() + session_write_close() + GET dışı 405', str_contains($wpUc, "require_siparis('read');") && str_contains($wpUc, 'siparis_no_store();') && str_contains($wpUc, 'session_write_close();')
    && (bool)preg_match("/REQUEST_METHOD'\] \?\? 'GET'\) !== 'GET'/", $wpUc) && str_contains($wpUc, '405'));
ok('uç: JSON + nosniff; yalnız GET (csrf_check yok); doğrudan veri değiştiren çekirdek çağrısı yok', str_contains($wpUc, 'application/json') && str_contains($wpUc, 'nosniff') && !str_contains($wpUc, 'csrf_check(') && preg_match($mutRe, $wpUc) === 0);
ok('uç adı TEK alt çizgili: siparis_paylas.php; sw.js bypass regex\'i kapsar', is_file($ROOT . '/siparis_paylas.php') && !glob($ROOT . '/siparis_*_*_*.php') && $swKural !== '' && preg_match($swPcre, '/siparis_paylas.php') === 1, $swPcre);
ok('siparis_wp.js / siparis_paylas sw SHELL\'de DEĞİL', !str_contains($sw, 'siparis_wp') && !str_contains($sw, 'siparis_paylas'));
ok('config/siparis_wp.php: yalnız SELECT; çıktı/DDL yok; kapıyı can(\'siparis.*\') ile kopyalamıyor; depo + görünürlük kapısı', $wpCfg !== '' && !preg_match('/\b(INSERT|UPDATE|DELETE|ALTER|CREATE|DROP)\s/', $wpCfg) && !preg_match('/\b(echo|print|die)\b/', $wpCfg)
    && preg_match("/\bcan\('siparis\./", $wpCfg) === 0 && str_contains($wpCfg, 'depo_sql_column(') && str_contains($wpCfg, 'siparis_gorunur('));
ok('config/siparis_wp.php: planlanan_* okunmaz, tur no\'ya düşülmez', !str_contains($wpCfg, 'planlanan_') && !str_contains($wpCfg, 'tur_no'));
ok('audit: siparis_wp_paylas, ad/telefon/plaka/nakliyeci YAZILMAZ (yalnız kalem sayısı)', str_contains($wpUc, "siparis_audit('siparis_wp_paylas',") && !preg_match('/siparis_audit\([^;]*(sofor|telefon|plaka|nakliyeci)/i', $wpUc));
ok('liste: her iki menüde (masaüstü + mobil) PKL\'den SONRA data-sip-wp düğmesi; kişisel veri / data-sip-yazdir YOK', substr_count($lst, 'data-sip-wp="') === 2
    && preg_match_all('~siparis_pkl\.php\?id=<\?= \$__id \?>">📄 PKL</a><\?php endif; \?>\s*<\?php if \(icerik_can\(\'siparis\.wp_paylas\'\)\): \?><button type="button" data-sip-wp="<\?= \$__id \?>"~', $lst) === 2
    && !preg_match('/sofor_adi/i', $lst) && !str_contains($lst, 'data-sip-yazdir')
    && !preg_match('/data-[a-z-]*\s*=\s*"<\?=[^"]*sofor/i', $lst));   // v440: yalnız şoför TELEFONU görünür metin olarak (Lojistik hücresi); ad / data-* yok
ok('siparisler.php: siparis_wp.js defer yüklenir; şoför kolonu sayfa sorgusuna girmez', str_contains(oku('siparisler.php'), 'assets/siparis_wp.js?v=') && str_contains(oku('siparisler.php'), 'defer></script>') && !str_contains(kod_oku('siparisler.php'), 'sofor_adi'));   // v440: listeye yalnız sofor_telefon (Lojistik hücresi)
ok('siparis_wp.js: esc(), same-origin + no-store, ClipboardItem + Web Share + NotAllowedError, html2canvas tembel, PNG; jsPDF/eval/localStorage/onclick YOK',
    str_contains($wpJs, 'function esc(') && str_contains($wpJs, "credentials: 'same-origin'") && str_contains($wpJs, "cache: 'no-store'") && str_contains($wpJs, "'siparis_paylas.php?id='")
    && str_contains($wpJs, 'ClipboardItem') && str_contains($wpJs, 'navigator.share') && str_contains($wpJs, 'NotAllowedError') && str_contains($wpJs, "'halkayit/html2canvas.min.js'")
    && str_contains($wpJs, 'toBlob(') && str_contains($wpJs, "'image/png'") && !str_contains($wpJs, 'jspdf') && !preg_match('/eval\s*\(|new Function\(/', $wpJs)
    && !str_contains($wpJs, 'localStorage') && !preg_match('/\sonclick=/', $wpJs));

echo "\n=== v397: Sipariş Cari Dökümü ===\n";
$caUc = kod_oku('siparis_cari.php'); $caCfg = kod_oku('config/siparis_cari.php'); $caHam = oku('config/siparis_cari.php');
ok('v397 sayfa: require_siparis(read) + siparis_cari_yetkili() kapısı forbidden ile + no-store; csrf yok; mutasyon yok',
    str_contains($caUc, "require_siparis('read');") && str_contains($caUc, 'if (!siparis_cari_yetkili()) forbidden(') && str_contains($caUc, 'siparis_no_store();')
    && !str_contains($caUc, 'csrf_check(') && preg_match($mutRe, $caUc) === 0);
ok('v397/v627 sayfa: kapı çıktıdan ÖNCE (uygulama kabuğu render_header)', strpos($caUc, 'siparis_cari_yetkili()') !== false && strpos($caUc, 'render_header(') !== false && strpos($caUc, 'siparis_cari_yetkili()') < strpos($caUc, 'render_header(') && !str_contains($caUc, 'render_print_page_start('));
ok('v397 sayfa: fonksiyon tanımlamaz; satır içi onclick yok; tfoot yok', !preg_match('/^\s*function\s+\w+/m', $caUc) && !preg_match('/\sonclick=/i', $caUc) && !str_contains($caUc, '<tfoot'));
ok('v397 sw.js bypass /siparis_cari.php\'yi kapsar', $swKural !== '' && preg_match($swPcre, '/siparis_cari.php') === 1, $swPcre);
ok('v397 config: yalnız SELECT; tam yol koruması; çıktı yok; can(siparis.*) yok; kapı TEK yerde can(\'reports.export\')',
    $caHam !== '' && !preg_match('/\b(INSERT|UPDATE|DELETE|ALTER|CREATE|DROP)\s/', $caHam)
    && str_contains($caHam, "if (realpath((string)(\$_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }")
    && !preg_match('/\b(echo|print|die)\b/', $caCfg) && preg_match("/\bcan\('siparis\./", $caCfg) === 0 && substr_count($caCfg, "can('reports.export')") === 1);
ok('v397 config: tahsilat kancası siparis_cari_tahsilat_toplam()', str_contains($caCfg, 'function siparis_cari_tahsilat_toplam(PDO $pdo, array $f): array'));
ok('v397 siparisler.php: Cari Döküm bağlantısı siparis_cari_yetkili() kapılı', (bool)preg_match('/<\?php if \(siparis_cari_yetkili\(\) && icerik_can\(\'siparis\.cari\'\)\): \?>\s*<a class="btn btn-lg" href="siparis_cari\.php">📒 Cari Döküm<\/a>/u', oku('siparisler.php')));
ok('v397 nav_aktif_anahtar $a_sip siparis_cari.php içerir', (bool)preg_match("/\\\$a_sip\s+= in_array\(\\\$cur, \[[^\]]*'siparis_cari\.php'/", $helpers));

echo "\n=== v401: Ödemeler sayfası (giriş Cari Döküm'den taşındı) ===\n";
$odSy = kod_oku('siparis_odemeler.php'); $odUc = kod_oku('siparis_odeme.php'); $sl = oku('siparisler.php');
ok('v401 sayfa: read + siparis_cari_yetkili() forbidden + no-store; csrf/mutasyon yok', str_contains($odSy, "require_siparis('read');") && str_contains($odSy, 'if (!siparis_cari_yetkili()) forbidden(') && str_contains($odSy, 'siparis_no_store();')
    && !str_contains($odSy, 'csrf_check(') && preg_match($mutRe, $odSy) === 0 && !preg_match('/\bsiparis_odeme_(ekle|iptal)\s*\(/', $odSy));
ok('v401 sayfa: kapı render_header öncesi; fonksiyon tanımlamaz; satır içi olay yok', strpos($odSy, 'siparis_cari_yetkili()') < strpos($odSy, 'render_header(') && !preg_match('/^\s*function\s+\w+/m', $odSy) && !preg_match('/\son(click|submit|change)=/i', $odSy));
ok('v401 sayfa: 2 form → siparis_odeme.php, siparis_odeme_yetkili() kapılı, native dialog + data-od-yazdir', substr_count($odSy, 'action="siparis_odeme.php"') === 2 && str_contains($odSy, 'siparis_odeme_yetkili()')
    && str_contains($odSy, '<dialog id="odEkleDlg"') && str_contains($odSy, '<dialog id="odIptalDlg"') && str_contains($odSy, 'data-od-yazdir'));
ok('v401 uç: PRG → siparis_odemeler.php (2 yer), cari\'ye dönmez; sıra csrf → read → yetki → mutasyon', substr_count($odUc, 'Location: siparis_odemeler.php') === 2 && !str_contains($odUc, 'Location: siparis_cari.php')
    && strpos($odUc, 'csrf_check(') < strpos($odUc, "require_siparis('read')") && strpos($odUc, "require_siparis('read')") < strpos($odUc, 'siparis_odeme_yetkili()') && strpos($odUc, 'siparis_odeme_yetkili()') < strpos($odUc, 'siparis_odeme_ekle('));
ok('v401 Cari Döküm: ödeme formu/iptal yok, liste + tahsilat kalır', !str_contains($caUc, 'siparis_odeme.php') && !str_contains($caUc, 'method="post"') && str_contains($caUc, 'siparis_odeme_oku(') && str_contains($caUc, "'tahsilat' =>"));
ok('v401 siparisler.php: Ödeme ekle → siparis_odemeler.php (siparis_cari_yetkili kapılı); "+ Belge yükle" yok; #yukle kartı duruyor',
    (bool)preg_match('/<\?php if \(siparis_cari_yetkili\(\) && icerik_can\(\'siparis\.odeme\'\)\): \?>\s*<a class="btn btn-primary btn-lg" href="siparis_odemeler\.php">/u', $sl) && !str_contains($sl, '+ Belge yükle') && str_contains($sl, 'id="yukle"'));
ok('v401 sw bypass + $a_sip', preg_match($swPcre, '/siparis_odemeler.php') === 1 && (bool)preg_match("/\\\$a_sip\s+= in_array\(\\\$cur, \[[^\]]*'siparis_odemeler\.php'/", $helpers));
ok('v401 siparis.js data-od-* delege + afterprint; css od-yazdir-modu', str_contains(oku('assets/siparis.js'), "'[data-od-ac],[data-od-kapat],[data-od-iptal],[data-od-yazdir],[data-od-kesinti]'") && str_contains(oku('assets/siparis.js'), 'afterprint')
    && str_contains(oku('assets/siparis.css'), 'body.od-yazdir-modu #odYazdirAlan'));

echo "\n=== v448: Fiyat Dengeleme (siparis_denge.php) + Cari Döküm fatura sütunları ===\n";
$dnUc = kod_oku('siparis_denge.php'); $dnCfg = kod_oku('config/siparis_denge.php'); $dnHam = oku('config/siparis_denge.php');
ok('v448 sayfa adı TEK alt çizgili (siparis_denge.php): sw.js bypass regex\'i kapsar; iki ekli ad yok; config/ altındaki aynı adlı dosya tam yol korumalı', is_file($ROOT . '/siparis_denge.php') && $swKural !== '' && preg_match($swPcre, '/siparis_denge.php') === 1 && !glob($ROOT . '/siparis_*_*_*.php'), $swPcre);
ok('v448 sayfa: require_siparis(read) + siparis_cari_yetkili() forbidden + no-store + session_write_close; csrf yok; mutasyon yok',
    str_contains($dnUc, "require_siparis('read');") && str_contains($dnUc, 'if (!siparis_cari_yetkili()) forbidden(') && str_contains($dnUc, 'siparis_no_store();') && str_contains($dnUc, 'session_write_close();')
    && !str_contains($dnUc, 'csrf_check(') && preg_match($mutRe, $dnUc) === 0 && !str_contains($dnUc, 'method="post"') && !preg_match('/\$_POST\b/', $dnUc));
ok('v448 sayfa: kapı çıktıdan ÖNCE (render_print_page_start öncesi)', strpos($dnUc, 'siparis_cari_yetkili()') !== false && strpos($dnUc, 'siparis_cari_yetkili()') < strpos($dnUc, 'render_print_page_start('));
ok('v448 sayfa: fonksiyon tanımlamaz; satır içi olay yok; tfoot yok; A4 yatay; yazdır data-sc-yazdir', !preg_match('/^\s*function\s+\w+/m', $dnUc) && !preg_match('/\son(click|submit|change|input)=/i', $dnUc) && !str_contains($dnUc, '<tfoot')
    && str_contains($dnUc, 'size: A4 landscape') && str_contains($dnUc, 'data-sc-yazdir'));
ok('v448 sayfa: kullanıcı çıktısı h() ile (ham echo $_GET yok); GET formları (method="get")', !preg_match('/<\?=\s*\$_(GET|POST|REQUEST)\b/', $dnUc) && substr_count($dnUc, 'method="get" action="siparis_denge.php"') === 2);
ok('v448 sayfa: audit siparis_denge_goruntule yalnız SAYILAR (sevkiyat/n/kesildi)', str_contains($dnUc, "siparis_audit('siparis_denge_goruntule', null, null, ['sevkiyat' => (int)\$o['adet'], 'n' => (int)\$param['n'], 'kesildi' => ") && !preg_match('/siparis_audit\(\'siparis_denge_goruntule\'[^;]*(kurus|fiyat|tutar|hedef|\bkg\b)/', $dnUc));
ok('v448 sayfa: hesap yalnız config fonksiyonlarında (sayfada kendi çarpma/yuvarlama yok)', str_contains($dnUc, 'siparis_denge_hesapla(') && str_contains($dnUc, 'siparis_denge_param(') && str_contains($dnUc, 'siparis_cari_fatura_fiyatlari(') && !preg_match('/\bround\(|\bfloor\(|\bceil\(|intdiv\([^)]*\*/', $dnUc));
ok('v448 config: SAF — DB/çıktı/DDL/h() yok; tam yol koruması; kapıyı can() ile kopyalamıyor', $dnHam !== ''
    && str_contains($dnHam, "if (realpath((string)(\$_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }")
    && !preg_match('/\b(INSERT|UPDATE|DELETE|ALTER|CREATE|DROP|SELECT)\s/', $dnCfg) && !preg_match('/\b(echo|print|die)\b/', $dnCfg) && !preg_match('/\bh\(/', $dnCfg) && !preg_match('/\bcan\(/', $dnCfg) && !str_contains($dnCfg, '$pdo') && !str_contains($dnCfg, 'PDO'));
ok('v448 nav_aktif_anahtar $a_sip siparis_denge.php içerir', (bool)preg_match("/\\\$a_sip\s+= in_array\(\\\$cur, \[[^\]]*'siparis_denge\.php'/", $helpers));
ok('v448 siparisler.php\'ye Fiyat dengeleme bağlantısı EKLENMEDİ (döküm içinden girilir)', !str_contains(oku('siparisler.php'), 'siparis_denge.php'));
ok('v448/v627 Cari Döküm: Fiyat dengeleme bağlantısı başlık eylemlerinde (filtre taşır); Fiyat farkı sekmesi Gelen / Kesilen / Fark / kg + dipnot', (bool)preg_match('~href="siparis_denge\.php\?[^"]*">📊 Fiyat dengeleme</a>~su', $caUc)
    && str_contains($caUc, 'Gelen / kg') && str_contains($caUc, 'Kesilen / kg') && str_contains($caUc, 'Fark / kg') && str_contains($caUc, 'sc-eksi') && str_contains($caUc, 'sc-arti')
    && str_contains($caUc, 'Fark = gelen − kesilen: kesilen fatura gelen fiyattan yüksekse EKSİ')
    && str_contains($caUc, 'Gelen fiyat tutarı') && str_contains($caUc, 'Kesilen fatura tutarı') && str_contains($caUc, "\$v['kesilen']"));
ok('v448 Cari Döküm: veri siparis_cari_fatura_fiyatlari() ile bağlanır; kapı/CSRF/mutasyon değişmedi (v397/v401 denetimleri yukarıda)', str_contains($caUc, "'fatura' => \$faturaFiyat") && str_contains($caUc, 'siparis_cari_fatura_fiyatlari('));
ok('v448 config/siparis_cari.php: fatura okuma yalnız SELECT (hks_kv), 500\'lük parça, fail soft', str_contains($caHam, 'function siparis_cari_fatura_fiyatlari(PDO $pdo, array $sevIds): array') && str_contains($caHam, 'array_chunk($ids, 500)') && str_contains($caHam, 'catch (Throwable'));
$deUc = kod_oku('siparis_denge.php');
ok('v449 config/siparis_cari.php: kimlik bloğu yardımcıları (parti/plaka/kimlik/başlık) + parti haritası TEK kaynak siparis_beyan_parti_haritasi (ikinci SQL yok)',
    str_contains($caHam, 'function siparis_cari_kimlik_html(array $s): string') && str_contains($caHam, 'function siparis_cari_kimlik_baslik(): string') && str_contains($caHam, 'function siparis_cari_plaka_html(string $p): string')
    && str_contains($caHam, 'function siparis_cari_parti_haritasi(PDO $pdo, array $sevIds): array') && str_contains($caHam, 'siparis_beyan_parti_haritasi($pdo, $sevIds)') && !str_contains($caHam, 'FROM siparis_beyan'));
ok('v449/v627 Cari Döküm: Yüklenmemiş, Yüklenen, Fiyat farkı tablolarının başlığında kimlik bloğu (Parti no · Sipariş no · Alıcı ülke · Plaka); satırlar siparis_cari_kimlik_html; Fiyatlandırılmış grup başlığında dört etiketli alan; veri parti haritasıyla bağlanır',
    substr_count($caUc, '<?= $kimlikBas ?>') === 3 && str_contains($caUc, 'siparis_cari_kimlik_html($s)') && str_contains($caUc, "'parti' => \$partiHarita") && str_contains($caUc, 'siparis_cari_parti_haritasi(')
    && str_contains($caUc, '<strong>Parti no:</strong>') && str_contains($caUc, '<strong>Alıcı ülke:</strong>') && str_contains($caUc, '<strong>Plaka:</strong>'));
ok('v449 Fiyat Dengeleme: karşılaştırma tablosunda aynı kimlik bloğu (siparis_cari_kimlik_baslik / _html) + parti haritası', str_contains($deUc, 'siparis_cari_kimlik_baslik()') && str_contains($deUc, 'siparis_cari_kimlik_html($s)') && str_contains($deUc, 'siparis_cari_parti_haritasi('));

ok('v489 Fiyat Dengeleme: plan kaynağı (yüklenmemiş/elle) config\'te; sayfa kimlik bloğunu siparis_cari_kimlik_* ile basar (kopya yok), hesap sayfada YOK',
    str_contains($dnHam, 'function siparis_denge_yuklenmemis(array $cariVeri): array') && str_contains($dnHam, 'function siparis_denge_pay(') && str_contains($dnHam, "'kaynak_girilen'")
    && str_contains($deUc, 'siparis_denge_yuklenmemis($v)') && substr_count($deUc, 'siparis_cari_kimlik_baslik()') === 2 && str_contains($deUc, 'siparis_cari_kimlik_html($p[\'sev\'])') && str_contains($deUc, 'name="kaynak" id="sdKaynak"')
    && !preg_match('/\bround\(|\bfloor\(|\bceil\(|intdiv\([^)]*\*/', $deUc));
ok('v489/v627 filtre: Cari Döküm kendi araç çubuğu (sc-arac + GET form + iki yazdırma düğmesi); Fiyat Dengeleme .sc-filtrebar (2 GET formu) korunur', str_contains($caUc, 'class="sc-arac no-print"') && str_contains($caUc, 'method="get" action="siparis_cari.php"') && str_contains($caUc, 'data-sc-yazdir="sekme"') && str_contains($caUc, 'data-sc-yazdir="tumu"')
    && str_contains($deUc, 'class="sc-filtrebar"') && str_contains($deUc, 'class="sc-fb-eylem"') && str_contains($deUc, '<p class="sc-fb-baslik">Plan ayarları</p>') && substr_count($deUc, 'method="get" action="siparis_denge.php"') === 2);

echo "\n=== v442: OGL Invoice (siparis_invoice.php) ===\n";
$ivUc = kod_oku('siparis_invoice.php'); $ivCfg = kod_oku('config/siparis_invoice.php'); $ivHam = oku('config/siparis_invoice.php'); $ivJs = oku('assets/siparis.js'); $ivCss = oku('assets/siparis.css');
$ivView = kod_oku('siparis_view.php');
ok('v442 sayfa adı TEK alt çizgili (siparis_invoice.php): sw.js bypass regex\'i kapsar; iki ekli ad yok', is_file($ROOT . '/siparis_invoice.php') && $swKural !== '' && preg_match($swPcre, '/siparis_invoice.php') === 1 && !glob($ROOT . '/siparis_*_*_*.php'), $swPcre);
ok('v442 sayfa: require_login + require_siparis(read) birebir + siparis_no_store() + depo kapısı siparis_gorunur()', str_contains($ivUc, 'require_login()') && str_contains($ivUc, "require_siparis('read');") && str_contains($ivUc, 'siparis_no_store();') && str_contains($ivUc, 'siparis_gorunur($sev)'));
ok('v442 sayfa: POST dalı csrf_check → require_siparis(write) sırasıyla, mutasyondan önce', (bool)preg_match("/REQUEST_METHOD'\]\s*===\s*'POST'\)\s*\{\s*csrf_check\([^;]*;\s*require_siparis\('write'\);/", $ivUc)
    && strpos($ivUc, 'csrf_check(') < strpos($ivUc, 'siparis_inv_uret(') && strpos($ivUc, 'csrf_check(') < strpos($ivUc, 'siparis_inv_efatura_yukle('));
ok('v442 sayfa: PRG (üç işlem de Location ile döner), fonksiyon tanımlamaz, satır içi olay yok', str_contains($ivUc, "header('Location: '") && !preg_match('/^\s*function\s+\w+/m', $ivUc) && !preg_match('/\son(click|submit|change|input)=/i', $ivUc));
ok('v442 sayfa: kullanıcı çıktısı h() ile (ham echo $_GET/$_POST yok)', !preg_match('/<\?=\s*\$_(GET|POST|REQUEST)\b/', $ivUc));
ok('v442 sayfa: tutar hesabı sunucuda siparis_inv_hesapla() (sayfada kendi çarpma/yuvarlama yok)', str_contains($ivUc, 'siparis_inv_hesapla(') && !preg_match('/\*\s*\$netKg|\$netKg\s*\*/', $ivUc));
ok('v442 sayfa: menşe beyanı bilgi satırı + REX boşsa kırmızı uyarı + eksik izni onay kutusu (name=eksik_izin)', str_contains($ivUc, 'Menşe beyanı (REX)') && str_contains($ivUc, 'name="eksik_izin"') && str_contains($ivUc, 'siparis_inv_ayar_eksikler('));
ok('v442 sayfa: Oluştur engel varken pasif + sip-pasif-neden (aria-describedby)', str_contains($ivUc, 'aria-describedby="sipInvNeden"') && str_contains($ivUc, 'class="sip-pasif-neden"'));
ok('v442 sayfa: "Kontrol et" ve e-fatura düğmeleri formnovalidate (required alanlar engellemez)', substr_count($ivUc, 'formnovalidate') >= 2);
ok('v442 nav_aktif_anahtar $a_sip siparis_invoice.php içerir', (bool)preg_match("/\\\$a_sip\s+= in_array\(\\\$cur, \[[^\]]*'siparis_invoice\.php'/", $helpers));
ok('v442 config/siparis_invoice.php: tam yol koruması (basename DEĞİL — kökte aynı adlı sayfa var, v385 kuralı)', $ivHam !== '' && !str_contains($ivHam, 'basename(') );
ok('v442 config: sayfa kapısını can(\'siparis.*\') ile KOPYALAMIYOR; çıktı basmaz', $ivCfg !== '' && preg_match("/\bcan\('siparis\./", $ivCfg) === 0 && !preg_match('/\b(echo|print|die)\b/', $ivCfg));
ok('v442 config: şemasız (CREATE/ALTER/DROP TABLE yok) + dompdf uzak kaynak/PHP kapalı', $ivCfg !== '' && !preg_match('/\b(CREATE|ALTER|DROP)\s+TABLE\b/i', $ivCfg) && str_contains($ivCfg, 'isRemoteEnabled') && str_contains($ivCfg, 'isPhpEnabled'));
ok('v442 config: menşe beyanı metni şablonda koşulsuz (Customs Authorisation No.)', str_contains($ivHam, 'Customs Authorisation No.'));
ok('v442 view: Invoice kartı (#invoice) PKL kartından SONRA; yalnız siparis_inv_durum okunur (mutasyon çağrısı yok)', str_contains($ivView, 'id="invoice"') && strpos($ivView, 'id="invoice"') > strpos($ivView, 'id="pkl"') && str_contains($ivView, 'siparis_inv_durum(') && preg_match($mutRe, $ivView) === 0);
ok('v442 view: PKL yoksa Invoice düğmesi pasif + sebep; yalnız-okuma kullanıcıda hazırla düğmesi yok', str_contains($ivView, 'aria-describedby="sipInvNeden"') && (bool)preg_match("/if \(\\\$yazInv\): \?>\s*<\?php if \(\\\$pklHazir\)/", $ivView));
ok('v442 view: belge türü sırasında invoice + efatura', str_contains($ivView, "'pkl', 'invoice', 'efatura', 'diger'"));
ok('v442 siparis_belge.php: "Yeniden işle" invoice/efatura için gizli; siparis_kaydet.php belge_bagla/yeniden_isle bu türleri reddeder; yetim kutusu hariç tutar',
    (bool)preg_match("/if \(\\\$yaz && !in_array\(\(string\)\\\$b\['tur'\], \['invoice', 'efatura'\], true\)\)/", oku('siparis_belge.php'))
    && (bool)preg_match("/in_array\(\(string\)\\\$b\['tur'\], \['invoice', 'efatura'\], true\)\) \\\$hata\(/", oku('siparis_kaydet.php'))
    && str_contains(oku('siparisler.php'), "b.tur NOT IN ('invoice', 'efatura')"));
ok('v442 siparis.js invCoz: binlik-grup doğrulaması (PHP siparis_inv_ondalik_coz aynası)', substr_count($ivJs, '\\d{3}$/.test(') >= 2);
$ay442 = kod_oku('siparis_ayarlar.php');
ok('v442 ayarlar: invoice_ayar POST require_siparis(delete) ile; REX/IBAN değeri set_flash/audit\'e yazılmaz', (bool)preg_match("/'invoice_ayar'\) \{\s*require_siparis\('delete'\)/", $ay442) && !preg_match('/set_flash\([^;]*(rex_no|iban)/i', $ay442));
ok('v442 ayarlar: salt okunur kullanıcıya IBAN/REX değeri basılmaz (yalnız tanımlı/eksik durumu)', str_contains($ay442, 'sip-inv-ayar-durum') && str_contains($ay442, 'siparis.delete yetkisi gerekir'));
ok('v442 siparis.js: invoice önizleme data-* kancaları (satır içi onclick yok), sunucu aynası uyarısı', str_contains($ivJs, 'form[data-sip-inv]') && str_contains($ivJs, 'data-sip-inv-onizle') && str_contains($ivJs, 'siparis_inv_ondalik_coz'));
ok('v442 siparis.css: v442 bloğu + mobilde PDF iframe gizli', str_contains($ivCss, 'v442: Invoice (OGL)') && (bool)preg_match('/@media \(max-width: 767px\) \{\s*\.sip-inv-onizle \{ display: none; \}/', $ivCss));

echo "\n=== v400: Evrak takımı adımı (tek seferlik veri geçişi) ===\n";
$evCfg = kod_oku('config/siparis_evrak.php');
$evKod = '';
foreach (token_get_all('<?php ' . $evCfg) as $__t) if (!is_array($__t) || !in_array($__t[0], [T_COMMENT, T_DOC_COMMENT], true)) $evKod .= is_array($__t) ? $__t[1] : $__t;
$evCag = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($ROOT, FilesystemIterator::SKIP_DOTS)) as $__f) {
    $yol = str_replace('\\', '/', (string)$__f);
    if (!str_ends_with($yol, '.php') || str_contains($yol, '/vendor/') || str_contains($yol, '/scripts/') || str_contains($yol, '/.git/')) continue;
    if (preg_match('/\bsiparis_evrak_gecis_uygula\s*\(/', kod_oku(substr($yol, strlen($ROOT) + 1)))) $evCag[] = substr($yol, strlen($ROOT) + 1);
}
sort($evCag);
ok('siparis_evrak_gecis_uygula() yalnız tanım (config/siparis_evrak.php) + migrate.php\'de geçer', $evCag === ['config/siparis_evrak.php', 'migrate.php'], implode(',', $evCag));
ok('migrate.php: ne=siparis_evrak_gecis POST dalı (csrf_check) + kart mg_kart_ac(\'siparis-evrak-gecis\') + form alanı',
    (bool)preg_match("/'ne'\] \?\? ''\) === 'siparis_evrak_gecis'\) \{\s*csrf_check\(/", $migrate) && str_contains($migrate, "mg_kart_ac('siparis-evrak-gecis')") && str_contains($migrate, 'name="ne" value="siparis_evrak_gecis"'));
ok('siparis_core.php siparis_evrak.php\'yi yükler', str_contains($core, "require_once __DIR__ . '/siparis_evrak.php'"));
ok('siparis_evrak.php şema değiştirmez (ALTER / CREATE TABLE / DROP yok)', $evKod !== '' && !preg_match('/\b(ALTER|CREATE|DROP)\s+TABLE\b/i', $evKod));
$sabitler = [];
foreach (array_merge(glob($ROOT . '/*.php') ?: [], glob($ROOT . '/config/*.php') ?: []) as $__y) {
    if (basename($__y) === 'siparis_core.php') continue;
    if (str_contains((string)@file_get_contents($__y), "'mail_gonderildi','iptal'")) $sabitler[] = basename($__y);
}
ok("kapalı durum listesi sabit yazılmaz: kök/config PHP'de 'mail_gonderildi','iptal' YOK (siparis_kapali_durumlar()/siparis_kapanmamis_sql())", $sabitler === [], implode(',', $sabitler));
ok('siparis_belge.php açık sevkiyat sorgusu siparis_kapanmamis_sql() kullanır', str_contains(kod_oku('siparis_belge.php'), 'siparis_kapanmamis_sql()'));

echo "\n=== v490: Ödeme sorgula — tek yazma yolu, belge satırı yok, tür-başı yetki ===\n";
$av = kod_oku('config/siparis_odeme_aviz.php'); $core490 = oku('config/siparis_pdf.php'); $eslKod = oku('config/siparis_eslestir.php');
// v634: ödeme dalı ortak closure'da ($odemeIsle; Ödeme düğmesi + otomatik tarama aynı yolu kullanır)
$smOdeme = (function () use ($sm): string { $i = strpos($sm, '$odemeIsle = static function'); $j = $i === false ? false : strpos($sm, 'SELECT id, deleted_at FROM siparis_belgeler WHERE sha256', $i); return $i === false || $j === false ? '' : substr($sm, $i, $j - $i); })();
ok('siparis_mail.php (uç) siparis_cari.php\'yi yüklüyor ve siparis_mail_tur_yetkisi( ile tür-başı yetki soruyor', str_contains($smUc, "config/siparis_cari.php") && str_contains($smUc, 'siparis_mail_tur_yetkisi('));
ok('config/siparis_mail.php siparis_odeme_aviz_isle( çağırıyor; ödeme dalında siparis_odeme_ekle / siparis_dosya_yukle_isle / siparis_belgeler yazımı YOK', str_contains($sm, 'siparis_odeme_aviz_isle(') && $smOdeme !== '' && !preg_match('/siparis_odeme_ekle\(|siparis_dosya_yukle_isle\(|INSERT\s+INTO\s+siparis_belgeler/i', $smOdeme));
ok('config/siparis_odeme_aviz.php: ödemeyi YALNIZ siparis_odeme_ekle( ile yazar; siparis_odemeler\'e doğrudan INSERT/UPDATE/DELETE YOK', str_contains($av, 'siparis_odeme_ekle(') && !preg_match('/\b(INSERT\s+INTO|UPDATE|DELETE\s+FROM)\s+`?siparis_odemeler/i', $av));
ok('config/siparis_odeme_aviz.php: mail_ek_hazirla( / CREATE|ALTER TABLE / eval / exec YOK', !str_contains($av, 'mail_ek_hazirla(') && !preg_match('/\b(CREATE|ALTER|DROP)\s+TABLE\b/i', $av) && !preg_match('/\b(eval|exec|shell_exec|passthru|system|popen|proc_open|unserialize)\s*\(/', preg_replace('/\$(?:pdo|db)->exec\(/', '', $av)));
ok('config/siparis_odeme_aviz.php: dosyaya/diske yazmaz (file_put_contents / fopen YOK), doğrudan istek → 404 (tam yol)', !preg_match('/\b(file_put_contents|fopen|unlink)\s*\(/', $av) && str_contains(oku('config/siparis_odeme_aviz.php'), 'realpath((string)($_SERVER[\'SCRIPT_FILENAME\']'));
ok('mail_ek_hazirla( çağıran dosya listesi DEĞİŞMEDİ: config/siparis_odeme_aviz.php çağırmıyor', !str_contains(oku('config/siparis_odeme_aviz.php'), 'mail_ek_hazirla('));
// v492: OGL debit note — ödeme/belge YAZMAZ; yalnız hks_kv
$dbk = oku('config/siparis_debit.php');
ok('v492 config/siparis_debit.php: siparis_odemeler/belgeler/sevkiyatlar yazımı, siparis_odeme_ekle(, siparis_dosya_yukle_isle(, mail_ek_hazirla(, CREATE|ALTER TABLE YOK', !preg_match('/\b(INSERT\s+INTO|UPDATE|DELETE\s+FROM)\s+`?siparis_(odemeler|belgeler|sevkiyatlar)/i', $dbk) && !str_contains($dbk, 'siparis_odeme_ekle(') && !str_contains($dbk, 'siparis_dosya_yukle_isle(') && !str_contains($dbk, 'mail_ek_hazirla(') && !preg_match('/\b(CREATE|ALTER|DROP)\s+TABLE\b/i', $dbk));
ok('v492 config/siparis_debit.php: doğrudan istek → 404 (tam yol), e-posta literali yok', str_contains($dbk, "realpath((string)(\$_SERVER['SCRIPT_FILENAME']") && !preg_match('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[a-z]{2,}/', $dbk));
ok('v492 siparis_mail.php debit dalı: siparis_debit_isle( ya da _dosyali( çağırıyor, ödeme dalında siparis_odeme_ekle( YOK', (str_contains($sm, 'siparis_debit_isle(') || str_contains($sm, 'siparis_debit_isle_dosyali(')) && !preg_match('/siparis_odeme_ekle\(/', $smOdeme));
preg_match('/function siparis_pdf_tur_kodu\b.*?\n\}/s', $eslKod, $tk);
ok('siparis_pdf_tur_kodu() payment_advice / odeme İÇERMİYOR (odeme mail-katmanı tür kodu: siparis_mail_belge_tur_kodu)', !empty($tk[0]) && !str_contains($tk[0], 'payment_advice') && !str_contains($tk[0], "'odeme'") && str_contains($sm, "['payment_advice', 'debit_note'], true) ? 'odeme'"));   // v492: debit note da 'odeme' mail-katmanı türü
ok("SIPARIS_PDF_SURUM hâlâ 'v4' (bump edilmedi; avizo sürümü SIPARIS_ODEME_AVIZO_SURUM ayrı)", str_contains($core490, "const SIPARIS_PDF_SURUM = 'v4'") && str_contains($av, "const SIPARIS_ODEME_AVIZO_SURUM = 'a5'"));   // v492: debit note → a2; v529 → a3; v635: eksi fiyatlı yuvarlama satırı → a4; v642: tanınmayan PDF odeme_ipucu → a5
ok('baslat/adim/vazgec ödeme kapısı fail-closed: siparis_mail_odeme_yetkisi( en az 3 yerde çağrılıyor + function_exists korumalı', substr_count($sm, 'siparis_mail_odeme_yetkisi()') >= 4 && str_contains($sm, "function_exists('siparis_cari_yetkili') && function_exists('siparis_odeme_yetkili')"));
ok('siparisler.php: düğme/son sonuç/yarım tarama yalnız siparis_mail_tur_yetkisi( ile süzülmüş türler için', str_contains(kod_oku('siparisler.php'), 'siparis_mail_tur_yetkisi($t)') && str_contains(kod_oku('siparisler.php'), 'in_array($mY[\'tur\'], $mTurler, true)'));
ok('siparis_ayarlar.php: g_odeme post\'u + textarea (listeyi sessizce boşaltmaz)', str_contains(oku('siparis_ayarlar.php'), "'odeme' => (string)(\$_POST['g_odeme'] ?? '')") && str_contains(oku('siparis_ayarlar.php'), "'g_odeme'"));
ok('siparis_odemeler.php: avizo paneli GET, fonksiyon tanımlamaz, panel yazdırma alanı DIŞINDA', str_contains(oku('siparis_odemeler.php'), 'sipui_odeme_aviz_html(') && !preg_match('/^function\s/m', oku('siparis_odemeler.php')) && strpos(oku('siparis_odemeler.php'), 'id="odAviz"') > strpos(oku('siparis_odemeler.php'), 'id="odYazdirAlan"'));

echo "\n=== Audit eylem adları ≤ 40 karakter ===\n";
$uzun = []; $sayi = 0;
$dosyalar = array_merge(['config/siparis_core.php', 'config/siparis_eslestir.php', 'config/siparis_pkl.php', 'config/siparis_beyan.php', 'config/siparis_pdf.php', 'config/siparis_mail.php', 'config/siparis_sofor.php', 'config/siparis_yazdir.php', 'config/siparis_wp.php', 'config/siparis_cari.php', 'config/siparis_denge.php', 'config/siparis_invoice.php', 'config/siparis_odeme_aviz.php', 'migrate.php'], $sayfalar, ['_siparis_liste.php']);
foreach ($dosyalar as $f) {
    $k = kod_oku($f);
    if (preg_match_all("/\b(?:siparis_audit|audit_log_event)\(\s*'([^']+)'/", $k, $mm)) {
        foreach ($mm[1] as $act) { $sayi++; if (strlen($act) > 40) $uzun[] = "$f:$act"; }
    }
}
ok("audit eylem sabitleri bulundu ($sayi) ve hepsi ≤ 40 karakter", $sayi > 0 && !$uzun, implode(', ', $uzun));

echo "\n=== Service Worker + sürüm ===\n";
ok('sw.js siparis bypass kuralı', str_contains($sw, "/\\/siparis(ler|_[a-z]+)?\\.php(\\/|\$)/.test(u.pathname)"));
ok('sw.js urun_siparis bypass kuralı (v409)', str_contains($sw, "/\\/urun_siparis(_[a-z]+)?\\.php(\\/|\$)/.test(u.pathname)"));
ok('sw.js SHELL siparis.svg', str_contains($sw, "'./assets/nav-icons/siparis.svg'"));
ok('siparis.css/js SHELL\'de DEĞİL (mail emsali)', !str_contains($sw, 'siparis.css') && !str_contains($sw, 'siparis.js'));
ok('assets/nav-icons/siparis.svg mevcut + geçerli SVG', is_file($ROOT . '/assets/nav-icons/siparis.svg') && str_contains(oku('assets/nav-icons/siparis.svg'), '<svg') && str_contains(oku('assets/nav-icons/siparis.svg'), 'viewBox="0 0 64 64"'));
preg_match("/define\('APP_SURUM', '(v\d+)'\)/", $helpers, $m1);
preg_match("/CACHE_NAME = 'yukleme-plani-(v\d+)'/", $sw, $m2);
ok('APP_SURUM == sw.js CACHE_NAME', ($m1[1] ?? 'a') === ($m2[1] ?? 'b'), (($m1[1] ?? '?') . ' / ' . ($m2[1] ?? '?')));
ok('sürüm ≥ v371 (Siparişler modülünün sürümü)', (int)ltrim($m1[1] ?? 'v0', 'v') >= 371);
ok('CLAUDE.md üst satırı aynı sürümü taşıyor', str_contains(oku('CLAUDE.md'), '`yukleme-plani-' . ($m1[1] ?? '?') . '`'));

echo "\n=== v529: OGL kesintisi elle (siparis_kesinti.php) ===\n";
$kes = kod_oku('siparis_kesinti.php');
$kesMut = min(array_filter([strpos($kes, 'siparis_debit_elle_ekle('), strpos($kes, 'siparis_debit_bagla('), strpos($kes, 'siparis_debit_iptal(')], 'is_int'));
ok('v529 uç: sıra csrf → read → cari+ödeme yetkisi → mutasyon', strpos($kes, 'csrf_check(') !== false && strpos($kes, 'csrf_check(') < $kesMut
    && strpos($kes, 'siparis_odeme_yetkili()') !== false && strpos($kes, 'siparis_odeme_yetkili()') < $kesMut && strpos($kes, 'siparis_cari_yetkili()') < $kesMut);
ok('v529 uç: mutasyon yalnız POST dalında (GET yalnız PDF sunar)', (bool)preg_match("/REQUEST_METHOD'\]\s*!==\s*'POST'/", $kes) && strpos($kes, 'readfile(') < strpos($kes, 'csrf_check('));
ok('v529 uç: PRG → siparis_odemeler.php#odDebit; fonksiyon tanımlamaz', str_contains($kes, "Location: siparis_odemeler.php") && str_contains($kes, "'#odDebit'") && !preg_match('/\bfunction\s+\w+\s*\(/', $kes));
ok('v529 sw bypass siparis_kesinti.php (finansal veri SW önbelleğine yazılmaz)', preg_match($swPcre, '/siparis_kesinti.php') === 1);
$dbtK = kod_oku('config/siparis_debit.php');
ok('v529 debit: ödeme/belge satırı açmaz (siparis_odeme_ekle / siparis_belgeler INSERT yok)', !str_contains($dbtK, 'siparis_odeme_ekle(') && !preg_match('/INSERT\s+INTO\s+siparis_belgeler/i', $dbtK));
ok('v529 Ödemeler sayfası kesinti formu siparis_kesinti.php\'ye multipart POST', str_contains(oku('siparis_odemeler.php'), 'action="siparis_kesinti.php" enctype="multipart/form-data"'));

echo "\n=== Mail şirket içi modeli (2026-12-20): sipariş taraması + Maili aç ===\n";
$frgK = kod_oku('config/frugro_mail.php'); $ortK = kod_oku('_siparis_ortak.php'); $otoK = kod_oku('config/siparis_mail_oto.php');
ok('tarama kapsamı TEK yardımcıda: siparis_mail_tarama_kapsami → siparis_mail_kutu_idleri (kullanıcıdan bağımsız)',
    (bool)preg_match('/function siparis_mail_tarama_kapsami\(PDO \$pdo, int \$uid\): array\s*\{\s*return siparis_mail_kutu_idleri\(\$pdo\);\s*\}/', $sm) && str_contains($sm, '$ids = mail_siparis_hesap_idleri($pdo);'));
ok('OGL + Frugro adım fonksiyonları kapsamı her adımda siparis_mail_tarama_kapsami ile yeniden hesaplar (kullanıcı görünürlüğü değil)',
    substr_count($sm, 'siparis_mail_tarama_kapsami($pdo, $uid)') >= 2 && str_contains($frgK, 'siparis_mail_tarama_kapsami($pdo, $uid)') && !str_contains($frgK, '$gorunur = mail_gorunur_hesap_idleri('));
ok('ayar listesi + cron taranan kutularla sınırlı (siparis_mail_hesaplar)', str_contains($sm, '$kutular = siparis_mail_kutu_idleri($pdo);') && str_contains($otoK, 'siparis_mail_hesaplar($pdo)'));
ok('işaretli kutular OTOMATİK: OGL + Frugro ayar_oku hesaplar = siparis_mail_kutu_idleri (v2)', substr_count($sm, '$isaretli = mail_hesap_v2_mi($pdo) ? siparis_mail_kutu_idleri($pdo) : null;') === 1
    && str_contains($frgK, '$isaretli = mail_hesap_v2_mi($pdo) ? siparis_mail_kutu_idleri($pdo) : null;'));
ok('"Maili aç" yalnız Mail Merkezi\'nde görene; değilse "Mail Merkezi izniniz yok" (OGL + Frugro sonuç kartı)', str_contains($ortK, 'Mail Merkezi izniniz yok') && str_contains($ortK, 'siparis_mail_kutu_idleri($pdo)')
    && str_contains($frgK, 'Mail Merkezi izniniz yok') && str_contains($frgK, 'siparis_mail_kutu_idleri($pdo)') && !str_contains($ortK . $frgK, 'mail_kisisel_mi'));

echo "\n";
printf("%d geçti, %d başarısız\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
