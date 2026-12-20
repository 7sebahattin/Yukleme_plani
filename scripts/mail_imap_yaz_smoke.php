<?php
// =========================================================
// scripts/mail_imap_yaz_smoke.php — IMAP YAZMA katmanı (config/mail_imap_yaz.php, webmail F2), SAHTE sunucuyla.
// LIST (+SPECIAL-USE, ad yedeği, boşluklu/literal/Türkçe ad, NIL ayırıcı) · SELECT · UID STORE · UID MOVE /
// COPY+STORE+UID EXPUNGE (MOVE yok / UIDPLUS yok yedekleri) · COPYUID aralık açma · kalıcı silme · STATUS ·
// APPEND bayrak + APPENDUID · bayrak beyaz listesi · rol tahmini.
//   php scripts/mail_imap_yaz_smoke.php   → çıkış kodu 0 = tüm testler geçti
// =========================================================
require_once __DIR__ . '/_mail_test_lib.php';
require_once $ROOT . '/config/mail_imap_yaz.php';
require_once __DIR__ . '/_mail_fake_imap.php';

function yazici(array $cfg): array {
    $s = new FakeMailStream($cfg);
    $c = new MailImapYazici($s);
    $c->baslat(false); $c->girisYap('u', 'p');
    return [$c, $s];
}
function hata(callable $f): ?MailImapException {
    try { $f(); } catch (MailImapException $e) { return $e; }
    return null;
}
function msj(string $konu, array $flags = []): array {
    return ['raw' => mail_test_raw(['subject' => $konu]), 'flags' => $flags, 'date' => '2026-12-01 10:00:00'];
}
/** Gönderilen komutlar (etiketsiz). */
function komutlar(FakeMailStream $s): array {
    return array_values(array_map(fn($x) => preg_replace('/^A\d+ /', '', $x), array_filter($s->received, fn($x) => preg_match('/^A\d+ /', $x))));
}
function duz_expunge_yok(FakeMailStream $s): bool {
    return !preg_grep('/^EXPUNGE\b/i', komutlar($s));
}

$GON = mail_imap_utf7_encode('Gönderilmiş');
$COP = mail_imap_utf7_encode('Çöp');
$FRG = 'INBOX.Frugro 2026-2027';
$ARS = mail_imap_utf7_encode('Arşiv/Müşteri Ağustos');
ok('mUTF-7 kablo adı: Gönderilmiş → G&APY-nderilmi&AV8-', $GON === 'G&APY-nderilmi&AV8-', $GON);

function klasorler(): array {
    global $GON, $COP, $FRG, $ARS;
    return [
        'INBOX' => ['mesajlar' => [4 => msj('A'), 5 => msj('B'), 6 => msj('C', ['\Seen']), 9 => msj('D'), 12 => msj('E', ['\Deleted'])], 'uidvalidity' => 500],
        $GON => ['mesajlar' => [], 'nitelik' => ['\Sent'], 'uidvalidity' => 501],
        $COP => ['mesajlar' => [1 => msj('eski')], 'nitelik' => ['\Trash'], 'uidvalidity' => 502, 'uidnext' => 21],
        'Drafts' => ['mesajlar' => [], 'nitelik' => ['\Drafts'], 'uidvalidity' => 503],
        $FRG => ['mesajlar' => [], 'uidvalidity' => 504, 'uidnext' => 40],
        $ARS => ['mesajlar' => [], 'uidvalidity' => 505],
        'Spam' => ['mesajlar' => [], 'uidvalidity' => 506],
        '[Ust]' => ['mesajlar' => [], 'nitelik' => ['\Noselect']],
    ];
}

echo "=== 1. untagged LIST/STATUS ayrıştırma (belirtecle) ===\n";
$t = MailImapClient::belirtecle('(\HasNoChildren \Sent) "." "INBOX.Frugro 2026-2027"', []);
ok('boşluklu quoted ad tek belirteç', $t[0] === ['\HasNoChildren', '\Sent'] && $t[1] === '.' && $t[2] === 'INBOX.Frugro 2026-2027', json_encode($t));
$t = MailImapClient::belirtecle('(\Noselect) NIL ' . "\x01L0\x01", ['Ad "tırnak" boşluk']);
ok('NIL ayırıcı → null, literal ad', $t[1] === null && $t[2] === 'Ad "tırnak" boşluk', json_encode($t, JSON_UNESCAPED_UNICODE));

echo "\n=== 2. klasorListe — SPECIAL-USE VAR ===\n";
[$c, $s] = yazici(['caps' => ['IMAP4rev1', 'AUTH=PLAIN', 'UIDPLUS', 'MOVE', 'SPECIAL-USE'], 'klasorler' => klasorler(),
    'liste_ham' => ["* LIST (\\HasNoChildren) NIL {" . strlen('Literal Klasör') . "}\r\nLiteral Klasör"]]);
$l = $c->klasorListe();
$byAd = []; foreach ($l as $k) $byAd[$k['ad']] = $k;
ok('LIST … RETURN (SPECIAL-USE) gönderildi', (bool)preg_grep('/^LIST "" "\*" RETURN \(SPECIAL-USE\)$/', komutlar($s)), json_encode(komutlar($s)));
ok('tüm klasörler listelendi (8 + literal)', count($l) === 9, (string)count($l));
ok('Türkçe ad UTF-8 çözüldü + ham mUTF-7 korunur', isset($byAd['Gönderilmiş']) && $byAd['Gönderilmiş']['ham'] === $GON);
ok('\Sent → ozel=sent, rol=sent', ($byAd['Gönderilmiş']['ozel'] ?? '') === 'sent' && $byAd['Gönderilmiş']['rol'] === 'sent');
ok('\Trash → Çöp ozel=trash', ($byAd['Çöp']['ozel'] ?? '') === 'trash');
ok('\Drafts → ozel=drafts', ($byAd['Drafts']['ozel'] ?? '') === 'drafts');
ok('boşluklu ad bölünmedi', isset($byAd[$FRG]) && $byAd[$FRG]['ayirac'] === '.' && $byAd[$FRG]['rol'] === 'custom');
ok('alt klasör (Arşiv/Müşteri Ağustos) → custom, Türkçe çözüldü', ($byAd['Arşiv/Müşteri Ağustos']['rol'] ?? '') === 'custom');
ok('literal ad + NIL ayırıcı', isset($byAd['Literal Klasör']) && $byAd['Literal Klasör']['ayirac'] === null, json_encode(array_keys($byAd), JSON_UNESCAPED_UNICODE));
ok('\Noselect → secilebilir=false', isset($byAd['[Ust]']) && $byAd['[Ust]']['secilebilir'] === false && $byAd['INBOX']['secilebilir'] === true);
ok('INBOX rol=inbox, nitelik listesi', $byAd['INBOX']['rol'] === 'inbox' && in_array('\HasNoChildren', $byAd['INBOX']['nitelik'], true));
ok('SPECIAL-USE niteliği olmayan "Spam" ad yedeğiyle junk', $byAd['Spam']['ozel'] === null && $byAd['Spam']['rol'] === 'junk');
ok('LIST yazma değil: SELECT/STORE gönderilmedi', !preg_grep('/^(SELECT|UID STORE)/', komutlar($s)));

echo "\n=== 3. klasorListe — SPECIAL-USE YOK (ad yedeği) ===\n";
[$c, $s] = yazici(['caps' => ['IMAP4rev1', 'AUTH=PLAIN'], 'klasorler' => klasorler(), 'ayirac' => '/']);
$l = $c->klasorListe(); $byAd = []; foreach ($l as $k) $byAd[$k['ad']] = $k;
ok('düz LIST (RETURN yok)', (bool)preg_grep('/^LIST "" "\*"$/', komutlar($s)));
ok('ozel=null (sunucu niteliği gizledi)', $byAd['Gönderilmiş']['ozel'] === null && $byAd['Çöp']['ozel'] === null);
ok('ad yedeği: Gönderilmiş→sent, Çöp→trash, Drafts→drafts, Spam→junk', $byAd['Gönderilmiş']['rol'] === 'sent' && $byAd['Çöp']['rol'] === 'trash' && $byAd['Drafts']['rol'] === 'drafts' && $byAd['Spam']['rol'] === 'junk');
ok('ayırıcı "/" okundu', $byAd['INBOX']['ayirac'] === '/');

echo "\n=== 4. Rol tahmini (mail_klasor_rol_tahmin) ===\n";
$vakalar = [
    ['INBOX', null, 'inbox'], ['inbox', null, 'inbox'], ['Sent', null, 'sent'], ['Sent Items', null, 'sent'], ['Sent Messages', null, 'sent'],
    ['INBOX.Sent', null, 'sent'], ['INBOX/Sent', null, 'sent'], ['Gönderilmiş', null, 'sent'], ['GÖNDERİLENLER', null, 'sent'], ['gonderilmis', null, 'sent'],
    ['Trash', null, 'trash'], ['Deleted Items', null, 'trash'], ['Deleted Messages', null, 'trash'], ['Çöp', null, 'trash'], ['INBOX.Trash', null, 'trash'],
    ['Drafts', null, 'drafts'], ['Taslak', null, 'drafts'], ['INBOX.Taslaklar', null, 'drafts'], ['Junk', null, 'junk'], ['SPAM', null, 'junk'],
    ['İstenmeyen', null, 'junk'], ['istenmeyen', null, 'junk'], ['Archive', null, 'archive'], ['Arşiv', null, 'archive'], ['INBOX|Arşiv', null, 'archive'],
    ['[Gmail]/Sent Mail', null, 'sent'], ['Frugro', null, 'custom'], ['Archive/2024', null, 'custom'], ['Projeler.Trash', null, 'custom'],
    ['Herhangi', 'trash', 'trash'], ['Kutu', 'archive', 'archive'], ['Sent', 'bilinmeyen', 'sent'], ['INBOX', 'sent', 'sent'],
];
$yanlis = [];
foreach ($vakalar as [$ad, $oz, $bek]) { $g = mail_klasor_rol_tahmin($ad, $oz); if ($g !== $bek) $yanlis[] = "$ad/" . ($oz ?? '-') . "→$g≠$bek"; }
ok('rol tahmini ' . count($vakalar) . ' vaka (büyük/küçük, Türkçe, INBOX. ön eki, ayırıcı, SPECIAL-USE önceliği)', $yanlis === [], implode('; ', $yanlis));

echo "\n=== 5. klasorSec (SELECT) ===\n";
[$c, $s] = yazici(['klasorler' => klasorler()]);
$d = $c->klasorSec('INBOX');
ok('SELECT gönderildi (EXAMINE değil)', (bool)preg_grep('/^SELECT "INBOX"$/', komutlar($s)) && !preg_grep('/^EXAMINE/', komutlar($s)));
ok('uidvalidity/exists/uidnext', $d['uidvalidity'] === 500 && $d['exists'] === 5 && $d['uidnext'] === 13, json_encode($d));
ok('Türkçe klasör SELECT mUTF-7 kablo adıyla', $c->klasorSec('Çöp')['uidvalidity'] === 502 && (bool)preg_grep('/^SELECT "' . preg_quote($COP, '/') . '"$/', komutlar($s)));
ok('yok olan klasör → no', hata(fn() => $c->klasorSec('Yok'))?->kind === 'no');
ok('CRLF enjeksiyonu reddedilir', hata(fn() => $c->klasorSec("INBOX\r\nA9 DELETE INBOX"))?->kind === 'bad' && !preg_grep('/DELETE/', $s->received));
[$c, $s] = yazici(['klasorler' => klasorler(), 'select_salt_okunur' => true]);
ok('sunucu READ-ONLY açarsa → no (yazma denenmez)', hata(fn() => $c->bayrakDegistir('INBOX', [4], true, ['\Seen']))?->kind === 'no' && !preg_grep('/^UID STORE/', komutlar($s)));

echo "\n=== 6. bayrakDegistir (UID STORE ±FLAGS.SILENT) ===\n";
[$c, $s] = yazici(['klasorler' => klasorler()]);
$c->bayrakDegistir('INBOX', [4, 5, '9'], true, ['\Seen']);
ok('+FLAGS.SILENT (\Seen) aralıkla', (bool)preg_grep('/^UID STORE 4:5,9 \+FLAGS\.SILENT \(\\\\Seen\)$/', komutlar($s)), json_encode(komutlar($s)));
$in = $s->cfg['klasorler']['INBOX']['mesajlar'];
ok('sunucuda \Seen eklendi (4,5,9), diğerine dokunulmadı', in_array('\Seen', $in[4]['flags'], true) && in_array('\Seen', $in[9]['flags'], true) && $in[12]['flags'] === ['\Deleted']);
$c->bayrakDegistir('INBOX', [6], false, ['\seen', '\FLAGGED']);
$in = $s->cfg['klasorler']['INBOX']['mesajlar'];
ok('-FLAGS.SILENT + kanonik yazım (\seen→\Seen, \FLAGGED→\Flagged)', (bool)preg_grep('/^UID STORE 6 -FLAGS\.SILENT \(\\\\Seen \\\\Flagged\)$/', komutlar($s)) && !in_array('\Seen', $in[6]['flags'], true));
$c->bayrakDegistir('INBOX', [5], true, ['\Flagged', '\Answered', '\Draft']);
ok('\Flagged \Answered \Draft izinli', in_array('\Flagged', $s->cfg['klasorler']['INBOX']['mesajlar'][5]['flags'], true));
$once = count($s->received);
foreach (['\Recent', '$Label1', 'Seen', '\Seen) {5}', '\Seen \Deleted', '', 7] as $kotu) {
    ok('beyaz liste dışı bayrak reddedilir: ' . json_encode($kotu), hata(fn() => $c->bayrakDegistir('INBOX', [4], true, [$kotu]))?->kind === 'bad');
}
ok('boş bayrak listesi reddedilir', hata(fn() => $c->bayrakDegistir('INBOX', [4], true, []))?->kind === 'bad');
foreach ([0, -3, '1:*', '5,6', 1.5, '', null, '00x', 4294967296] as $kotu) {
    ok('geçersiz UID reddedilir: ' . json_encode($kotu), hata(fn() => $c->bayrakDegistir('INBOX', [$kotu], true, ['\Seen']))?->kind === 'bad');
}
ok('reddedilen isteklerde sunucuya HİÇ komut gitmedi', count($s->received) === $once);
$c->bayrakDegistir('INBOX', [], true, ['\Seen']);
ok('boş UID listesi → komut yok', count($s->received) === $once);
$cok = range(1, 2400, 2);   // 1200 UID, aralıksız → 3 parça (500/500/200)
$c->bayrakDegistir('INBOX', $cok, true, ['\Seen']);
$k = komutlar($s); $sonSec = max(array_keys(preg_grep('/^SELECT /', $k)));
$st = array_values(preg_grep('/^UID STORE /', array_slice($k, $sonSec + 1)));
ok('≤500 UID parçalama: 1200 UID → 3 STORE komutu', count($st) === 3 && substr_count(explode(' ', $st[0])[2], ',') === 499, (string)count($st));
ok('bayrak işlemi düz EXPUNGE göndermedi', duz_expunge_yok($s));

echo "\n=== 7. tasi — MOVE + UIDPLUS (COPYUID aralık açma) ===\n";
[$c, $s] = yazici(['caps' => ['IMAP4rev1', 'AUTH=PLAIN', 'UIDPLUS', 'MOVE'], 'klasorler' => klasorler()]);
$r = $c->tasi('INBOX', [9, 4, 5, 6], 'Çöp');
ok('UID MOVE 4:6,9 "Çöp(mUTF-7)"', (bool)preg_grep('/^UID MOVE 4:6,9 "' . preg_quote($COP, '/') . '"$/', komutlar($s)), json_encode(komutlar($s)));
ok('COPYUID 4:6,9 → 21:24 açıldı (kaynak→hedef eşleşmesi)', $r['eslesme'] === [4 => 21, 5 => 22, 6 => 23, 9 => 24], json_encode($r));
ok('hedef_uidv = hedefin UIDVALIDITY', $r['hedef_uidv'] === 502 && $r['yontem'] === 'move' && $r['kaynakta_isaretli'] === []);
$in = $s->cfg['klasorler']['INBOX']['mesajlar']; $cp = $s->cfg['klasorler'][$COP]['mesajlar'];
ok('sunucuda kaynaktan çıktı, hedefe girdi', !isset($in[4]) && !isset($in[9]) && isset($in[12]) && isset($cp[21], $cp[24]) && count($cp) === 5);
ok('MOVE yolunda COPY/STORE/EXPUNGE yok', !preg_grep('/^UID (COPY|STORE|EXPUNGE)|^EXPUNGE/', komutlar($s)));
[$c, $s] = yazici(['caps' => ['IMAP4rev1', 'AUTH=PLAIN', 'UIDPLUS', 'MOVE'], 'klasorler' => klasorler(), 'copyuid_etiketli' => true]);
$r = $c->tasi('INBOX', [5], $FRG);
ok('COPYUID etiketli OK içinde de okunur + boşluklu hedef', $r['eslesme'] === [5 => 40] && $r['hedef_uidv'] === 504 && (bool)preg_grep('/^UID MOVE 5 "INBOX\.Frugro 2026-2027"$/', komutlar($s)));
[$c, $s] = yazici(['caps' => ['IMAP4rev1', 'AUTH=PLAIN', 'MOVE'], 'klasorler' => klasorler()]);
$r = $c->tasi('INBOX', [4], 'Drafts');
ok('MOVE var, UIDPLUS yok → taşınır, eşleşme boş (yeniden senkron)', $r['eslesme'] === [] && $r['hedef_uidv'] === null && !isset($s->cfg['klasorler']['INBOX']['mesajlar'][4]));
ok('kaynak = hedef reddedilir', hata(fn() => $c->tasi('INBOX', [5], 'INBOX'))?->kind === 'bad');
ok('hedef klasör yok → no', hata(fn() => $c->tasi('INBOX', [5], 'Yok Klasör'))?->kind === 'no');
ok('hedefte CRLF reddedilir', hata(fn() => $c->tasi('INBOX', [5], "X\r\nA1 LOGOUT"))?->kind === 'bad');
ok('boş UID → komut yok, boş sonuç', $c->tasi('INBOX', [], 'Drafts')['eslesme'] === []);

echo "\n=== 8. tasi — MOVE YOK, UIDPLUS VAR (COPY + STORE + UID EXPUNGE) ===\n";
[$c, $s] = yazici(['caps' => ['IMAP4rev1', 'AUTH=PLAIN', 'UIDPLUS'], 'klasorler' => klasorler()]);
$r = $c->tasi('INBOX', [4, 5], 'Gönderilmiş');
$k = komutlar($s);
ok('UID COPY → UID STORE +FLAGS.SILENT (\Deleted) → UID EXPUNGE sırası', (bool)preg_grep('/^UID COPY 4:5 "' . preg_quote($GON, '/') . '"$/', $k) && (bool)preg_grep('/^UID STORE 4:5 \+FLAGS\.SILENT \(\\\\Deleted\)$/', $k) && (bool)preg_grep('/^UID EXPUNGE 4:5$/', $k), json_encode($k));
ok('düz EXPUNGE GÖNDERİLMEDİ', duz_expunge_yok($s));
$in = $s->cfg['klasorler']['INBOX']['mesajlar'];
ok('başka istemcinin \Deleted işaretlediği UID 12 KORUNDU (yalnız verilen UID silindi)', isset($in[12]) && !isset($in[4]) && !isset($in[5]));
ok('COPYUID eşleşmesi + yontem=copy', $r['eslesme'] === [4 => 1, 5 => 2] && $r['hedef_uidv'] === 501 && $r['yontem'] === 'copy' && $r['kaynakta_isaretli'] === []);
ok('hedefe giden kopyada \Deleted yok', !in_array('\Deleted', $s->cfg['klasorler'][$GON]['mesajlar'][1]['flags'], true));

echo "\n=== 9. tasi — MOVE YOK, UIDPLUS YOK (yalnız \\Deleted işareti) ===\n";
[$c, $s] = yazici(['caps' => ['IMAP4rev1', 'AUTH=PLAIN'], 'klasorler' => klasorler()]);
$r = $c->tasi('INBOX', [6, 9], 'Spam');
ok('EXPUNGE türü HİÇBİR komut yok', !preg_grep('/EXPUNGE/i', komutlar($s)), json_encode(komutlar($s)));
ok('kaynakta \Deleted işaretli kaldı ve raporlandı', $r['kaynakta_isaretli'] === [6, 9] && in_array('\Deleted', $s->cfg['klasorler']['INBOX']['mesajlar'][9]['flags'], true));
ok('kopya hedefte, eşleşme boş (COPYUID yok)', count($s->cfg['klasorler']['Spam']['mesajlar']) === 2 && $r['eslesme'] === [] && $r['hedef_uidv'] === null);

echo "\n=== 10. kaliciSil ===\n";
[$c, $s] = yazici(['caps' => ['IMAP4rev1', 'AUTH=PLAIN', 'UIDPLUS'], 'klasorler' => klasorler()]);
ok('UIDPLUS ile kalıcı silme → true', $c->kaliciSil('Çöp', [1]) === true && $s->cfg['klasorler'][$COP]['mesajlar'] === []);
ok('STORE \Deleted + UID EXPUNGE, düz EXPUNGE yok', (bool)preg_grep('/^UID EXPUNGE 1$/', komutlar($s)) && duz_expunge_yok($s));
$c->kaliciSil('INBOX', [4]);
ok('kalıcı silme yalnız verilen UID (12 korunur)', isset($s->cfg['klasorler']['INBOX']['mesajlar'][12]) && !isset($s->cfg['klasorler']['INBOX']['mesajlar'][4]));
[$c, $s] = yazici(['caps' => ['IMAP4rev1', 'AUTH=PLAIN'], 'klasorler' => klasorler()]);
$once = count($s->received);
ok('UIDPLUS yok → false ve sunucuya HİÇ komut gitmez', $c->kaliciSil('Çöp', [1]) === false && count($s->received) === $once && count($s->cfg['klasorler'][$COP]['mesajlar']) === 1);
ok('kaliciSil geçersiz UID → bad', hata(fn() => $c->kaliciSil('Çöp', ['1:*']))?->kind === 'bad');

echo "\n=== 11. durum (STATUS) ===\n";
[$c, $s] = yazici(['klasorler' => klasorler()]);
$d = $c->durum('INBOX');
ok('STATUS (MESSAGES UNSEEN UIDNEXT UIDVALIDITY)', (bool)preg_grep('/^STATUS "INBOX" \(MESSAGES UNSEEN UIDNEXT UIDVALIDITY\)$/', komutlar($s)));
ok('sayaçlar doğru', $d === ['messages' => 5, 'unseen' => 4, 'uidnext' => 13, 'uidvalidity' => 500], json_encode($d));
$d = $c->durum('INBOX.Frugro 2026-2027');
ok('boşluklu ad STATUS yanıtı bölünmeden okunur', $d['uidvalidity'] === 504 && $d['uidnext'] === 40, json_encode($d));
ok('Türkçe ad STATUS', $c->durum('Çöp')['messages'] === 1);
ok('STATUS SELECT yapmaz', !preg_grep('/^SELECT/', komutlar($s)));
[$c, $s] = yazici(['klasorler' => klasorler(), 'status_literal' => true]);
ok('literal adlı STATUS yanıtı', $c->durum('INBOX.Frugro 2026-2027')['uidvalidity'] === 504);
ok('yok olan klasör → no', hata(fn() => $c->durum('Yok'))?->kind === 'no');

echo "\n=== 12. ekle (APPEND) bayrak seçeneği + APPENDUID ===\n";
[$c, $s] = yazici(['klasorler' => klasorler()]);
$au = $c->ekle('Drafts', "Subject: taslak\r\n\r\ngövde\r\n", '\Draft \Seen');
ok('APPEND (\Draft \Seen) → APPENDUID [uidv, uid]', $au === [503, 1] && ($s->eklenen[0]['bayrak'] ?? '') === '\Draft \Seen', json_encode($au));
ok('taslak sunucuda bayraklı', $s->cfg['klasorler']['Drafts']['mesajlar'][1]['flags'] === ['\Draft', '\Seen']);
$au = $c->ekle('Gönderilmiş', "Subject: x\r\n\r\ny\r\n");
ok('varsayılan \Seen + Türkçe klasör mUTF-7', $au === [501, 1] && $s->eklenen[1]['klasor'] === $GON);
ok('bayraksız ekleme ("" → ())', $c->ekle('Drafts', "Subject: z\r\n\r\nz\r\n", '') === [503, 2] && $s->eklenen[2]['bayrak'] === '');
ok('bayrak enjeksiyonu reddedilir', hata(fn() => $c->ekle('Drafts', 'x', '\Seen) {5}'))?->kind === 'bad' && hata(fn() => $c->ekle('Drafts', 'x', "\\Seen\r\nA1 X"))?->kind === 'bad');
[$c0, $s0] = yazici([]);
ok('tek klasörlü eski sunucu: APPENDUID 1 1 (geriye uyumlu)', $c0->ekle('Sent', "Subject: q\r\n\r\nq\r\n") === [1, 1]);

echo "\n=== 13. COPYUID / sequence-set yardımcıları ===\n";
ok('kume_ac 4:6,9', mail_imap_kume_ac('4:6,9') === [4, 5, 6, 9]);
ok('kume_ac ters aralık 6:4', mail_imap_kume_ac('6:4') === [4, 5, 6]);
ok('kume_ac * ve bozuk → null', mail_imap_kume_ac('4:*') === null && mail_imap_kume_ac('a,1') === null && mail_imap_kume_ac('') === null);
ok('kume_ac dev aralık sınırı → null', mail_imap_kume_ac('1:4000000000') === null);
ok('copyuid sayı uyuşmazlığı → null', mail_imap_copyuid_coz('[COPYUID 7 1:3 10:11] x') === null);
ok('copyuid metin içinde', mail_imap_copyuid_coz('OK [COPYUID 7 1,3 10:11] Moved')['eslesme'] === [1 => 10, 3 => 11]);
ok('uidKumesi ile uidDogrula birlikte', MailImapClient::uidKumesi(MailImapYazici::uidDogrula(['9', 4, 5, 6, 4])) === '4:6,9');

echo "\n=== 14. Salt okunur senkron yolu ayrı kaldı ===\n";
$cs = new FakeMailStream(['klasorler' => klasorler()]);
$okuyucu = new MailImapClient($cs);
$okuyucu->baslat(false); $okuyucu->girisYap('u', 'p'); $okuyucu->klasorAc('INBOX');
ok('MailImapClient hâlâ EXAMINE (READ-ONLY) kullanır', (bool)preg_grep('/^A\d+ EXAMINE "INBOX"$/', $cs->received) && !$cs->yazilabilir);
ok('MailImapClient\'ta yazma metodu yok (bayrakDegistir/tasi/kaliciSil)', !method_exists($okuyucu, 'bayrakDegistir') && !method_exists($okuyucu, 'tasi') && !method_exists($okuyucu, 'kaliciSil'));
ok('EXAMINE ile açılmış klasöre STORE sunucuda reddedilir (sahte sunucu READ-ONLY taklidi)', (function () use ($cs) {
    $cs->write("Z1 UID STORE 4 +FLAGS.SILENT (\\Seen)\r\n"); $l = ''; while (($x = $cs->readLine(1000)) !== null) $l = $x; return str_starts_with($l, 'Z1 NO');
})());

mail_test_bitir();
