<?php
// =========================================================
// scripts/buyuk_harf_static_smoke.php — Kalıcı Türkçe BÜYÜK HARF kuralı statik kapı testi
// Her PR'da CI (scripts/tum_testler.sh) tarafından otomatik çalıştırılır.
// =========================================================
declare(strict_types=1);

$kok = dirname(__DIR__);
$pass = 0; $fail = 0;
function bhs_ok(string $ad, bool $kosul, string $detay = ''): void {
    global $pass, $fail;
    if ($kosul) { $pass++; echo "PASS $ad\n"; }
    else { $fail++; echo "FAIL $ad" . ($detay !== '' ? " :: $detay" : '') . "\n"; }
}
function bhs_oku(string $yol): string {
    global $kok;
    $tam = $kok . '/' . $yol;
    return is_file($tam) ? (string)file_get_contents($tam) : '';
}

echo "=== 1. Yönetişim ve Kural Belgeleri ===\n";
$claude = bhs_oku('CLAUDE.md');
bhs_ok('CLAUDE.md Critical Rules içinde Türkçe BÜYÜK HARF kuralı var', str_contains($claude, 'Türkçe BÜYÜK HARF') && str_contains($claude, 'buyuk-harf'));
bhs_ok('.claude/skills/buyuk-harf/SKILL.md mevcut', is_file($kok . '/.claude/skills/buyuk-harf/SKILL.md'));
$denetci = bhs_oku('.claude/agents/kural-denetcisi.md');
bhs_ok('kural-denetcisi.md içinde Türkçe BÜYÜK HARF maddesi var', str_contains($denetci, 'Türkçe BÜYÜK HARF') && str_contains($denetci, 'tr_buyuk'));

echo "\n=== 2. Çekirdek & Global İstemci Kapıları ===\n";
$helpers = bhs_oku('config/helpers.php');
bhs_ok('config/helpers.php → config/buyuk_harf.php otomatik yüklenir', str_contains($helpers, "require_once __DIR__ . '/buyuk_harf.php'"));

$appJs = bhs_oku('assets/app.js');
bhs_ok('assets/app.js global opt-out capture-phase input + compositionend + tr-TR içerir',
    str_contains($appJs, 'asyaTrBuyuk')
    && str_contains($appJs, 'asyaAsciiBuyuk')
    && str_contains($appJs, 'compositionend')
    && str_contains($appJs, "toLocaleUpperCase('tr-TR')")
    && str_contains($appJs, "data-buyuk-harf")
);

$hksHtml = bhs_oku('halkayit/app.html');
bhs_ok('halkayit/app.html bağımsız SPA global opt-out Türkçe BÜYÜK HARF + #fUser istisnası taşır',
    str_contains($hksHtml, 'asyaTrBuyuk')
    && str_contains($hksHtml, 'id="fUser" autocomplete="off" data-buyuk-harf="hayir"')
    && str_contains($hksHtml, 'id="oPlaka"') && str_contains($hksHtml, 'data-buyuk-harf="ascii"')
);

echo "\n=== 3. Teknik ve Mail Merkezi İstisnaları (data-buyuk-harf=\"hayir\" / \"ascii\") ===\n";
$bhsMail = bhs_oku('mail.php');
bhs_ok('mail.php: Mail Merkezi yazma formu + Kime/Cc/Bcc/Konu/Gövde + arama data-buyuk-harf="hayir"',
    (bool)preg_match('#<form method="post" class="mail-yaz"[^\n]*data-buyuk-harf="hayir"#', $bhsMail)
    && count(array_filter(['mail-kime', 'mail-cc', 'mail-bcc', 'mail-konu', 'mail-govde-yaz'], fn($id) => (bool)preg_match('#id="' . $id . '"[^\n]*data-buyuk-harf="hayir"#', $bhsMail))) === 5
    && (bool)preg_match('#type="search" name="q"[^\n]*data-buyuk-harf="hayir"#', $bhsMail));
bhs_ok('login.php: username data-buyuk-harf="hayir"', str_contains(bhs_oku('login.php'), 'data-buyuk-harf="hayir"'));
bhs_ok('users.php: c_username ve e_username data-buyuk-harf="hayir"', substr_count(bhs_oku('users.php'), 'name="username" data-buyuk-harf="hayir"') >= 2);
bhs_ok('mail_hesaplar.php: IMAP/SMTP teknik alanları data-buyuk-harf="hayir"', substr_count(bhs_oku('mail_hesaplar.php'), 'data-buyuk-harf="hayir"') >= 6);
bhs_ok('whatsapp_yonetim.php: kurulum kodu ve instance adı data-buyuk-harf="hayir"', substr_count(bhs_oku('whatsapp_yonetim.php'), 'data-buyuk-harf="hayir"') >= 2);
bhs_ok('config/muhasebe_ui.php: e-Logo servis_url ve kullanici_adi data-buyuk-harf="hayir"', substr_count(bhs_oku('config/muhasebe_ui.php'), 'data-buyuk-harf="hayir"') >= 2);
bhs_ok('config/stok_ui.php: ingilizce_ad data-buyuk-harf="ascii"', str_contains(bhs_oku('config/stok_ui.php'), 'name="ingilizce_ad" data-buyuk-harf="ascii"'));
bhs_ok('frugro_view.php: giden müşteri mail taslağı textarea data-buyuk-harf="hayir"', substr_count(bhs_oku('frugro_view.php'), 'data-sip-govde data-buyuk-harf="hayir"') >= 2);
bhs_ok('siparis_view.php: giden müşteri mail taslağı textarea data-buyuk-harf="hayir"', substr_count(bhs_oku('siparis_view.php'), 'data-sip-govde data-buyuk-harf="hayir"') >= 2);
bhs_ok('config/ekran_kilit.php: ekran kilidi PIN alanı data-buyuk-harf="hayir"', str_contains(bhs_oku('config/ekran_kilit.php'), 'data-pin-alan="1" data-buyuk-harf="hayir"'));

echo "\n=== 4. Backend Yazma Çekirdekleri Kapısı ===\n";
$zorunluDosyalar = [
    'config/cari_core.php',
    'config/stok_core.php',
    'config/fatura_core.php',
    'config/kasa_core.php',
    'config/ceksenet_core.php',
    'config/operasyon_tanim.php',
    'config/ajanda_core.php',
    'config/doviz_core.php',
    'config/muhasebe_core.php',
    'config/bi_rapor_core.php',
    'config/puantaj_giris.php',
    'config/pdks.php',
    'config/pdks_gunluk.php',
    'config/pdks_fis.php',
    'config/uretim.php',
    'palet_fisleri.php',
    'hesap_kayit.php',
    'users.php',
    'halkayit/taslak_lib.php',
    'halkayit/firma_yonetim_lib.php',
];
foreach ($zorunluDosyalar as $dosya) {
    $ic = bhs_oku($dosya);
    bhs_ok("$dosya: tr_buyuk / tr_buyuk_ascii çağırır", str_contains($ic, 'tr_buyuk(') || str_contains($ic, 'tr_buyuk_ascii('));
}

echo "\n=== 5. migrate.php Sabitleri Büyüt Kartı ve Sürüm Eşitliği ===\n";
$mig = bhs_oku('migrate.php');
bhs_ok('migrate.php: sabit-buyuk-harf kartı + CSRF + buyuk_harf_sabit_guncelle',
    str_contains($mig, "mg_kart_ac('sabit-buyuk-harf')")
    && str_contains($mig, "=== 'sabit_buyuk_harf'")
    && str_contains($mig, 'buyuk_harf_sabit_guncelle($pdo)')
);

preg_match("/define\('APP_SURUM',\s*'v(\d+)'\)/", $helpers, $mApp);
preg_match("/CACHE_NAME\s*=\s*'yukleme-plani-v(\d+)'/", bhs_oku('sw.js'), $mSw);
preg_match("/yukleme-plani-v(\d+)/", $claude, $mCl);
$vApp = (int)($mApp[1] ?? 0); $vSw = (int)($mSw[1] ?? 0); $vCl = (int)($mCl[1] ?? 0);
bhs_ok("Sürüm eşitliği (APP_SURUM=$vApp == sw.js=$vSw == CLAUDE.md=$vCl, ≥624)", $vApp >= 624 && $vApp === $vSw && $vSw === $vCl);

echo "\n$pass geçti, $fail kaldı\n";
exit($fail > 0 ? 1 : 0);
