<?php
// =========================================================
// siparis_kaydet.php — Sevkiyat / belge değişikliklerinin TEK POST ucu (PRG)
//
// islem (beyaz liste): alan · kilit_ac · durum · catisma · not · belge_bagla · yeniden_isle · yeni · kalem_ekle · yetim_ekle · eksik_okuma_tamam   → siparis.write
//                      belge_sil · sil                                                                → siparis.delete
// Sıra: csrf_check → kapı → kaydı yükle + görünürlük (depo) → kütüphane çağrısı → flash + yönlendirme.
// Mutasyonu ve audit'i kütüphane yapar (iki kez audit yazılmaz); burada yalnız belge bağlama/yeniden işleme audit'lenir.
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/siparis_core.php';
require_once __DIR__ . '/config/siparis_eslestir.php';
require_once __DIR__ . '/_siparis_ortak.php';
$auth_user = require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: siparisler.php'); exit; }
csrf_check($_POST['csrf'] ?? null);

$islem = (string)($_POST['islem'] ?? '');
$yazIslemleri = ['alan', 'kilit_ac', 'durum', 'catisma', 'not', 'belge_bagla', 'yeniden_isle', 'yeni', 'kalem_ekle', 'yetim_ekle', 'eksik_okuma_tamam'];
$silIslemleri = ['belge_sil', 'sil'];
if (in_array($islem, $silIslemleri, true)) require_siparis('delete');
else {
    require_siparis('write');
    if ($islem === 'yeni' ? !role_ogl_can('', 'create') : !role_ogl_any(in_array($islem, ['yetim_ekle'], true) ? 'create' : 'edit')) forbidden('Bu işlem için yetkiniz yok.');
}

// v507 — içerik (düğme) yetkisi: işlem türüne göre; durum değişiminde hedef duruma göre.
$icerikHarita = ['alan' => 'alan_duzenle', 'not' => 'alan_duzenle', 'kilit_ac' => 'alan_duzenle', 'eksik_okuma_tamam' => 'alan_duzenle',
    'kalem_ekle' => 'kalem_duzenle', 'catisma' => 'catisma_coz', 'belge_bagla' => 'belge_isle', 'yeniden_isle' => 'belge_isle', 'yetim_ekle' => 'belge_isle',
    'belge_sil' => 'belge_sil', 'sil' => 'sev_sil', 'yeni' => 'elle_ac'];
if ($islem === 'durum') {
    $__hedef = (string)($_POST['hedef'] ?? '');
    icerik_kapi('siparis.' . (['mail_gonderildi' => 'durum_mail', 'evrak_gonderildi' => 'durum_evrak', 'iptal' => 'durum_iptal'][$__hedef] ?? 'durum_degistir'));
} elseif (($islem === 'alan' || $islem === 'kilit_ac') && (string)($_POST['varlik'] ?? '') === 'kalem') {
    icerik_kapi('siparis.kalem_duzenle');
} elseif (isset($icerikHarita[$islem])) {
    icerik_kapi('siparis.' . $icerikHarita[$islem]);
}

$pdo = db();
$uid = (int)$auth_user['id'];
$anchorlar = ['bilgi', 'kalemler', 'belgeler', 'pkl', 'beyan', 'catismalar', 'gecmis', 'uyarilar'];
$anchor = (string)($_POST['donus'] ?? '');
$anchor = in_array($anchor, $anchorlar, true) ? $anchor : '';

$git = function (string $url): void { header('Location: ' . $url); exit; };
$hata = function (string $m, string $url = 'siparisler.php') use ($git): void { set_flash('error', $m); $git($url); };
$sevUrl = fn(int $sid): string => 'siparis_view.php?id=' . $sid . ($anchor !== '' ? '#' . $anchor : '');

if (!siparis_sema_hazir($pdo)) $hata('Sipariş modülü henüz kurulmadı.');
if (!in_array($islem, array_merge($yazIslemleri, $silIslemleri), true)) $hata('Geçersiz işlem.');

/** Sevkiyatı yükler; yoksa hata, depoda görünmüyorsa 403. */
$sevYukle = function (int $sid) use ($pdo, $hata, $islem, $silIslemleri): array {
    $sev = siparis_sevkiyat($pdo, $sid);
    if ($sev === null) $hata('Sevkiyat bulunamadı.');
    if (!siparis_gorunur($sev)) forbidden('Bu sevkiyat aktif depoda görünmüyor.');
    // v504 — işlem, sevkiyatın BULUNDUĞU bölümün (kart) yetkisine tabidir
    siparis_sev_kapi($sev, in_array($islem, $silIslemleri, true) ? 'delete' : ($islem === 'yetim_ekle' ? 'create' : 'edit'), 'Bu bölümdeki sevkiyatlar için bu işleme yetkiniz yok.');
    return $sev;
};
/** Belgeyi yükler; yoksa hata, görünmüyorsa 403. */
$belgeYukle = function (int $bid) use ($pdo, $hata): array {
    $st = $pdo->prepare('SELECT * FROM siparis_belgeler WHERE id = ? AND deleted_at IS NULL');
    $st->execute([$bid]);
    $b = $st->fetch(PDO::FETCH_ASSOC);
    if (!$b) $hata('Belge bulunamadı.');
    if (!siparis_belge_gorunur($pdo, $b)) forbidden('Bu belge aktif depoda görünmüyor.');
    return $b;
};

// ── alan / not / kilit_ac ───────────────────────────────
if ($islem === 'alan' || $islem === 'not' || $islem === 'kilit_ac') {
    $varlik = $islem === 'not' ? 'sevkiyat' : (string)($_POST['varlik'] ?? '');
    if (!in_array($varlik, ['sevkiyat', 'kalem'], true)) $hata('Geçersiz kayıt türü.');
    $id = $islem === 'not' ? (int)($_POST['sid'] ?? 0) : (int)($_POST['id'] ?? 0);
    $v = siparis_varlik_getir($pdo, $varlik, $id);
    if ($v === null) $hata('Kayıt bulunamadı.');
    $sid = (int)$v['sid'];
    if (!siparis_gorunur($v['sev'])) forbidden('Bu sevkiyat aktif depoda görünmüyor.');
    siparis_sev_kapi($v['sev'], 'edit', 'Bu bölümdeki sevkiyatlar için düzenleme yetkiniz yok.');   // v504
    $url = $sevUrl($sid);
    $tanimlar = siparis_alan_tanimlari()[$varlik];

    if ($islem === 'kilit_ac') {
        $alan = (string)($_POST['alan'] ?? '');
        $r = siparis_alan_kilidi_kaldir($pdo, $varlik, $id, $alan, $uid);
        set_flash($r['ok'] ? 'success' : 'error', $r['ok'] ? 'Elle kilit kaldırıldı; değer belgedeki kaynağa döndü.' : (string)($r['hata'] ?? 'Kilit kaldırılamadı.'));
        $git($url);
    }
    if ($islem === 'not') $alanlar = ['notlar' => $_POST['deger'] ?? ''];
    elseif (isset($_POST['alanlar']) && is_array($_POST['alanlar'])) $alanlar = $_POST['alanlar'];
    else $alanlar = [(string)($_POST['alan'] ?? '') => $_POST['deger'] ?? ''];

    $elle = siparis_json_coz($v['row']['elle_alanlar'] ?? null);
    $guncel = 0; $hatalar = []; $uyarilar = [];
    foreach ($alanlar as $alan => $deger) {
        $alan = (string)$alan;
        if (!isset($tanimlar[$alan]) || empty($tanimlar[$alan]['elle'])) { $hatalar[] = 'Bu alan düzenlenemez.'; continue; }
        if ($varlik === 'sevkiyat' && in_array($alan, siparis_sofor_alanlari(), true) && !siparis_sofor_hazir($pdo)) { $hatalar[] = 'Şoför alanları için şema güncellemesi gerekli (yönetici: Şema Güncelleme › Siparişler — Şoför alanları).'; continue; }
        if ($varlik === 'sevkiyat' && $alan === 'yurtici_gumruk' && !siparis_yurtici_gumruk_hazir($pdo)) { $hatalar[] = 'Yurt içi gümrük için şema güncellemesi gerekli (yönetici: Şema Güncelleme › Siparişler — Yurt içi gümrük).'; continue; }
        $tip = (string)$tanimlar[$alan]['tip'];
        $yeni = is_scalar($deger) ? siparis_deger_normalize(trim((string)$deger), $tip) : null;
        $mevcut = siparis_deger_normalize($v['row'][$alan] ?? null, $tip);
        $kilitli = isset($elle[$alan]);
        if ($yeni === null && $kilitli && in_array($alan, ['etkin_palet', 'etkin_koli'], true)) {      // boş = hesaplanana dön
            $r = siparis_alan_kilidi_kaldir($pdo, $varlik, $id, $alan, $uid);
            if ($r['ok']) $guncel++; else $hatalar[] = (string)($r['hata'] ?? 'Kilit kaldırılamadı.');
            continue;
        }
        if (siparis_deger_esit($mevcut, $yeni, $tip)) continue;          // değişmeyen alan kilitlenmez
        $r = siparis_alan_elle($pdo, $varlik, $id, $alan, is_scalar($deger) ? (string)$deger : '', $uid);
        if ($r['ok']) { $guncel++; if (!empty($r['uyari'])) $uyarilar[] = (string)$r['uyari']; }
        else $hatalar[] = (string)($r['hata'] ?? 'Değer kaydedilemedi.');
    }
    if ($hatalar) set_flash('error', implode(' ', array_unique($hatalar)));
    elseif ($guncel > 0) set_flash('success', ($guncel === 1 ? 'Alan güncellendi (elle girildi, kilitli).' : $guncel . ' alan güncellendi.') . ($uyarilar ? ' ' . implode(' ', $uyarilar) : ''));
    else set_flash('success', 'Değişiklik yok.');
    $git($url);
}

// ── durum ───────────────────────────────────────────────
if ($islem === 'durum') {
    $sid = (int)($_POST['sid'] ?? 0);
    $sev = $sevYukle($sid);
    $hedef = (string)($_POST['hedef'] ?? '');
    $gerekce = trim((string)($_POST['gerekce'] ?? ''));
    $url = $sevUrl($sid);
    // Mail onayı yalnız İLERİ işarette istenir; evrak takımından mail'e geri alma (gerekçeli) onay istemez (v400)
    if ($hedef === 'mail_gonderildi' && (string)$sev['durum'] !== 'evrak_gonderildi' && ($_POST['onay_gonderdim'] ?? '') !== '1') {
        $hata("PKL'yi müşteriye gönderdiğinizi onaylayın.", $url);
    }
    if ($hedef === 'evrak_gonderildi' && ($_POST['onay_evrak'] ?? '') !== '1') {
        $hata('Evrak takımını müşteriye gönderdiğinizi onaylayın.', $url);
    }
    if (!role_ogl_can($hedef, 'edit')) forbidden('Sevkiyatı hedef bölüme taşımak için o bölümde Düzenle yetkisi gerekir.');
    $r = siparis_durum_degistir($pdo, $sid, $hedef, $uid, $gerekce, ($_POST['onay_eksik'] ?? '') === '1');
    $mesaj = 'Durum güncellendi: ' . (siparis_durumlar()[$hedef]['etiket'] ?? $hedef) . '.';
    if ($hedef === 'mail_gonderildi') $mesaj = 'Mail gönderildi işaretlendi — sevkiyat evrak takımı bekliyor.';
    elseif ($hedef === 'evrak_gonderildi') $mesaj = 'Evrak takımı gönderildi işaretlendi; sevkiyat kapandı.';
    set_flash($r['ok'] ? 'success' : 'error', $r['ok'] ? $mesaj : (string)($r['hata'] ?? 'Durum değiştirilemedi.'));
    $git($url);
}

// ── çatışma kararı ──────────────────────────────────────
if ($islem === 'catisma') {
    $cid = (int)($_POST['catisma_id'] ?? 0);
    $st = $pdo->prepare('SELECT sevkiyat_id FROM siparis_catismalar WHERE id = ?');
    $st->execute([$cid]);
    $sid = (int)($st->fetchColumn() ?: 0);
    if ($sid < 1) $hata('Çatışma bulunamadı.');
    $sevYukle($sid);
    $karar = (string)($_POST['karar'] ?? '');
    $r = siparis_catisma_coz($pdo, $cid, $karar, $uid);
    set_flash($r['ok'] ? 'success' : 'error', $r['ok'] ? ($karar === 'kabul' ? 'Gelen değer kabul edildi.' : 'Mevcut değer korundu.') : (string)($r['hata'] ?? 'Çatışma çözülemedi.'));
    $git($sevUrl($sid));
}

// ── belge bağla / yeniden işle ──────────────────────────
if ($islem === 'belge_bagla' || $islem === 'yeniden_isle') {
    $b = $belgeYukle((int)($_POST['belge_id'] ?? 0));
    siparis_belge_kapi($pdo, (int)$b['id'], 'edit');   // v504
    // v442: invoice (sistemde üretilir) ve e-fatura (Invoice sayfasından yüklenir) içerikten sınıflanmaz; yeniden işleme / başka sevkiyata bağlama bu belgeleri bozardı
    if (in_array((string)$b['tur'], ['invoice', 'efatura'], true)) $hata('Invoice / e-fatura belgeleri yeniden işlenmez ya da başka sevkiyata bağlanmaz (Invoice sayfasından yönetilir).', (int)($_POST['donus_belge'] ?? 0) > 0 ? 'siparis_belge.php?id=' . (int)$_POST['donus_belge'] : 'siparisler.php#yetim');
    // v635: «Tanınmayan» olarak kalmış OGL ödeme avizosu / debit note → «Yeniden işle» Ödemeler'e yazar ve yetim satırı kaldırır
    // (sevkiyata BAĞLANMAZ; kapı elle yüklemeyle aynı: siparis_odeme_belge_yetkili). Ödeme belgesi değilse olağan yeniden işlemeye düşer.
    if ($islem === 'yeniden_isle' && (string)$b['tur'] === 'bilinmiyor' && ($yol = siparis_dosya_yolu($b)) !== null) {
        require_once __DIR__ . '/config/siparis_cari.php';
        require_once __DIR__ . '/config/siparis_debit.php';
        $od = siparis_odeme_belge_yukle($pdo, ['name' => (string)$b['orijinal_ad'], 'tmp_name' => $yol, 'error' => UPLOAD_ERR_OK, 'size' => (int)@filesize($yol)],
            $uid, siparis_odeme_belge_yetkili(), 'copy');
        if ($od !== null) {
            if ($od['durum'] === 'hata') $hata((string)$od['hata'], 'siparisler.php#yetim');
            // yetim satırı kaldırmak = belge silme: yalnız silme yetkisi olan (require_siparis('delete') koşulu + bölüm Sil) kaldırır, yoksa satır kalır
            $silebilir = can_siparis('delete') && role_matrix_page_can('siparis', 'ogl', 'delete') && role_ogl_can('', 'delete');
            $sil = $silebilir ? siparis_belge_sil($pdo, (int)$b['id'], $uid) : ['ok' => false];
            audit_log_event('siparis_belge_yukle', 'siparis', (int)$b['id'], null, [
                'belge_id' => (int)$b['id'], 'tur' => 'odeme', 'odeme_tur' => (string)$od['odeme_tur'], 'durum' => (string)$od['durum'],
                'islem' => $islem, 'yetim_silindi' => !empty($sil['ok']) ? 1 : 0,
            ]);
            set_flash('success', (string)$od['odeme_mesaj'] . (!empty($sil['ok']) ? ' Ödeme belgesi olduğu için «Eşleşmemiş belgeler»den kaldırıldı.'
                : ' Ödeme belgesidir — «Eşleşmemiş belgeler»deki satırı silme yetkisi olan biri kaldırabilir.'));
            $git('siparis_odemeler.php');
        }
    }
    $hedefSid = null;
    if ($islem === 'belge_bagla') {
        $hedefSid = (int)($_POST['sevkiyat_id'] ?? 0);
        if ($hedefSid < 1) $hata('Bir sevkiyat seçin.');
        $sevYukle($hedefSid);
    }
    @set_time_limit(60);
    $x = siparis_belge_isle($pdo, (int)$b['id'], $uid, $hedefSid);
    audit_log_event('siparis_belge_yukle', 'siparis', (int)$b['id'], null, [
        'belge_id' => (int)$b['id'], 'tur' => $x['tur'], 'yeni' => 0, 'ok' => $x['ok'] ? 1 : 0, 'islem' => $islem,
        'sevkiyat_ids' => array_map(fn($s) => (int)$s['id'], $x['sevkiyatlar']),
    ]);
    $donusBelge = (int)($_POST['donus_belge'] ?? 0);
    if (!$x['ok']) { set_flash('error', (string)($x['hata'] ?? 'Belge işlenemedi.')); $git($donusBelge > 0 ? 'siparis_belge.php?id=' . $donusBelge : 'siparisler.php#yetim'); }
    $msg = $x['ozet'] . ($x['mesajlar'] ? ' — ' . implode(' ', array_slice($x['mesajlar'], 0, 3)) : '');
    set_flash('success', $islem === 'belge_bagla' ? 'Belge bağlandı: ' . $msg : 'Belge yeniden işlendi: ' . $msg);
    if ($donusBelge > 0) $git('siparis_belge.php?id=' . $donusBelge);
    $git($hedefSid ? 'siparis_view.php?id=' . $hedefSid . '#belgeler' : ($x['sevkiyatlar'] ? 'siparis_view.php?id=' . (int)$x['sevkiyatlar'][0]['id'] . '#belgeler' : 'siparisler.php#yetim'));
}

// ── belge sil ───────────────────────────────────────────
if ($islem === 'belge_sil') {
    $b = $belgeYukle((int)($_POST['belge_id'] ?? 0));
    siparis_belge_kapi($pdo, (int)$b['id'], 'delete');   // v504
    $sidDonus = (int)($_POST['donus_sid'] ?? 0);
    $r = siparis_belge_sil($pdo, (int)$b['id'], $uid);
    set_flash($r['ok'] ? 'success' : 'error', $r['ok'] ? 'Belge silindi (uygulanmış değerler geri alınmadı).' : (string)($r['hata'] ?? 'Belge silinemedi.'));
    $git($sidDonus > 0 ? 'siparis_view.php?id=' . $sidDonus . '#belgeler' : 'siparisler.php');
}

// ── sevkiyat sil ────────────────────────────────────────
if ($islem === 'sil') {
    $sid = (int)($_POST['sid'] ?? 0);
    $sevYukle($sid);
    $r = siparis_sevkiyat_sil($pdo, $sid, $uid, (string)($_POST['gerekce'] ?? ''));
    if (!$r['ok']) $hata((string)($r['hata'] ?? 'Sevkiyat silinemedi.'), $sevUrl($sid));
    set_flash('success', 'Sevkiyat silindi.');
    $git('siparisler.php');
}

// ── elle sevkiyat aç ────────────────────────────────────
// ── kalem_ekle / yetim_ekle (v421) ──────────────────────
// kalem_ekle: ayrıştırıcının kaçırdığı kalemi ELLE ekler (palet/koli/PF elle kilitli). yetim_ekle: PO'da hiçbir siparişe bağlanamayan satırı sevkiyata ekler.
if ($islem === 'kalem_ekle') {
    $sid = (int)($_POST['sid'] ?? 0);
    $sev = $sevYukle($sid);
    $url = $sevUrl($sid);
    $r = siparis_kalem_elle_ekle($pdo, $sid, (string)($_POST['kalibre'] ?? ''), (string)($_POST['ian'] ?? ''), (string)($_POST['palet'] ?? ''), (string)($_POST['koli'] ?? ''), (string)($_POST['pf'] ?? ''), $uid);
    set_flash($r['ok'] ? 'success' : 'error', $r['ok'] ? 'Kalem eklendi (elle girildi, kilitli).' : (string)($r['hata'] ?? 'Kalem eklenemedi.'));
    $git($url);
}
if ($islem === 'eksik_okuma_tamam') {
    $sid = (int)($_POST['sid'] ?? 0);
    $sevYukle($sid);
    $r = siparis_eksik_okuma_onayla($pdo, $sid, $uid);
    set_flash($r['ok'] ? 'success' : 'error', $r['ok'] ? 'PO eksik okuma uyarısı onaylandı.' : (string)($r['hata'] ?? 'İşlem tamamlanamadı.'));
    $git($sevUrl($sid));
}
if ($islem === 'yetim_ekle') {
    $b = $belgeYukle((int)($_POST['belge_id'] ?? 0));
    $sid = (int)($_POST['sid'] ?? 0);
    $sevYukle($sid);
    $r = siparis_po_yetim_ekle($pdo, (int)$b['id'], (int)($_POST['idx'] ?? -1), $sid, $uid);
    set_flash($r['ok'] ? 'success' : 'error', $r['ok'] ? 'Kalibre ' . (string)$r['kalibre'] . ' kalemi sevkiyata eklendi.' : (string)($r['hata'] ?? 'Kalem eklenemedi.'));
    $git('siparis_belge.php?id=' . (int)$b['id'] . '#sipBYetim');
}

if ($islem === 'yeni') {
    $r = siparis_sevkiyat_elle_ac($pdo, (string)($_POST['order_ref'] ?? ''), (string)($_POST['tur_no'] ?? ''), (string)($_POST['yukleme_tarihi'] ?? ''), $uid);
    if (!$r['ok']) $hata((string)($r['hata'] ?? 'Sevkiyat açılamadı.'));
    set_flash('success', 'Sevkiyat açıldı. PO / Loading List yüklendiğinde aynı sipariş numarasıyla birleşir.');
    $git('siparis_view.php?id=' . (int)$r['id']);
}

$hata('İşlem tamamlanamadı.');
