<?php
// =========================================================
// config/sebo_transfer.php — Transfer Fişleri ↔ SEBO transfer fişi: alan çevirileri (v713; include-only; yalnız fonksiyon bildirir)
//
// Akış (sıra, bağ, kuyruk, iptal, ekran) config/sebo_stok_giris.php motorundadır; burada yalnız transferin farkı durur.
// SEBO'da transferin carisi yoktur; satır STOK_REF + MIKTAR taşır, fiyat çoğunlukla 0'dır (biz 0 yazarız, SEBO'daki fiyat bizde gösterilmez).
// Depolar SEBO Eşleme › Depo sekmesinden bulunur. Birim kartın kendisindedir: iki kartın birimi farklıysa fiş işlenmez, nedeni söylenir.
// Test: php scripts/sebo_transfer_e2e_smoke.php
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

/** İçerik özeti (ayna satırı ve gönderdiğimiz yük AYNI alanlardan). */
function sebo_tr_icerik(array $b, array $satirlar): string
{
    $h = [substr((string)$b['tarih'], 0, 10), (int)$b['gonderen_depo_ref'], (int)$b['alan_depo_ref'], trim((string)$b['aciklama'])];
    foreach ($satirlar as $s) $h[] = [(int)$s['stok_ref'], number_format((float)($s['miktar'] ?? 0), 2, '.', ''), trim((string)$s['parti_no']), trim((string)$s['aciklama'])];
    return sha1((string)json_encode($h, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
}

/**
 * Başlığı aynı kalıp yalnız satırı değişen fişleri yeniden eşitlemeye bırakır (ayna özeti başlığa aittir). Aynanın bütün olduğu tam okuma
 * bitince çalışır; işaretlenen bağı sebo_sg_sira alır.
 */
function sebo_tr_satir_farklari(PDO $pdo): void
{
    if (!sebo_sg_hazir($pdo, 'transfer')) return;
    $kosul = "FROM sebo_transfer_bag b JOIN sebo_transfer_fisleri h ON h.sebo_ref = b.sebo_ref AND h.ozet_hash = b.ayna_hash";
    $satirlar = [];
    foreach ($pdo->query("SELECT d.* $kosul JOIN sebo_transfer_detaylari d ON d.belge_ref = h.sebo_ref WHERE b.durum = 'esit' ORDER BY d.belge_ref, d.satir_no, d.sebo_ref")->fetchAll(PDO::FETCH_ASSOC) as $d) {
        $satirlar[(int)$d['belge_ref']][] = $d;
    }
    $isaretle = $pdo->prepare("UPDATE sebo_transfer_bag SET ayna_hash = 'satir' WHERE id = ? AND durum = 'esit'");
    foreach ($pdo->query("SELECT h.*, b.id AS bag_id, b.icerik AS bag_icerik $kosul WHERE b.durum = 'esit'")->fetchAll(PDO::FETCH_ASSOC) as $h) {
        if (sebo_tr_icerik($h, $satirlar[(int)$h['sebo_ref']] ?? []) !== (string)$h['bag_icerik']) $isaretle->execute([(int)$h['bag_id']]);
    }
}

/** SEBO stok kartlarının birimi: REF → BIRIMLER.REF (kart bilgisi henüz okunmadıysa 0). @param list<int> $refler @return array<int,int> */
function sebo_tr_birimler(PDO $pdo, array $refler): array
{
    if (!$refler) return [];
    $st = $pdo->prepare("SELECT sebo_ref, ek FROM sebo_kartlar WHERE tur = 'stok' AND sebo_ref IN (" . implode(',', array_fill(0, count($refler), '?')) . ')');
    $st->execute($refler);
    $o = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $o[(int)$r['sebo_ref']] = (int)((json_decode((string)$r['ek'], true) ?: [])['birim_ref'] ?? 0);
    return $o;
}

/** @throws InvalidArgumentException bizim kartın birimi SEBO kartınınkiyle aynı değilse */
function sebo_tr_birim_denetle(int $seboBirim, int $bizimBirim, int $no, string $kart): void
{
    if ($seboBirim === 0) throw new InvalidArgumentException("satır $no: SEBO kartının birimi henüz okunmadı ($kart); köprü programı 1.19.0 ya da üstü olmalı.");
    if ($seboBirim !== $bizimBirim) throw new InvalidArgumentException("satır $no: SEBO kartının birimi bizdeki kartın birimiyle aynı değil ($kart).");
}

/**
 * SEBO transfer fişini stok_fis_kaydet girdisine çevirir. SEBO'da olmuş bir taşıma olduğu için depo eksiye düşse de kaydedilir (fişte uyarı kalır).
 * @param array<string,mixed>|null $eski bizdeki önceki sürüm (evrak no SEBO'da yoktur, korunur)
 * @return array{0:array<string,mixed>,1:array<string,mixed>} [girdi, iç seçenekler] @throws InvalidArgumentException fişin neden açılamadığı
 */
function sebo_tr_cevir(PDO $pdo, array $b, array $satirlar, ?array $eski): array
{
    if (!$satirlar) throw new InvalidArgumentException('Fişin satırı yok.');
    $refler = array_values(array_unique(array_map(static fn(array $s): int => (int)$s['stok_ref'], $satirlar)));
    $depo = [(string)(int)$b['gonderen_depo_ref'] => true, (string)(int)$b['alan_depo_ref'] => true];
    $bul = sebo_sg_kart_bul($pdo, ['depo' => $depo, 'stok' => array_fill_keys(array_map('strval', $refler), true)]);
    $gonderen = $bul('depo', (int)$b['gonderen_depo_ref'], 'Gönderen depo');
    $alan = $bul('depo', (int)$b['alan_depo_ref'], 'Alan depo');
    if ((int)$gonderen['id'] === (int)$alan['id']) throw new InvalidArgumentException('Gönderen ve alan depo bizde aynı depoya eşlenmiş (' . $alan['ad'] . ').');
    $birimler = $pdo->query('SELECT id, ana_birim FROM stok_kartlar')->fetchAll(PDO::FETCH_KEY_PAIR);
    $sebo = sebo_tr_birimler($pdo, $refler);
    $g = [];
    foreach (array_values($satirlar) as $i => $s) {
        $kart = $bul('stok', (int)$s['stok_ref'], 'Stok kartı');
        sebo_tr_birim_denetle($sebo[(int)$s['stok_ref']] ?? 0, SEBO_SG_BIRIM[(string)($birimler[$kart['id']] ?? '')] ?? -1, $i + 1, (string)$kart['ad']);
        $g[] = ['kart_id' => (string)$kart['id'], 'miktar' => sebo_sg_miktar($s['miktar']), 'lot' => (string)$s['parti_no'], 'satir_aciklama' => (string)$s['aciklama']];
    }
    return [['tur' => 'transfer', 'tarih' => substr((string)$b['tarih'], 0, 10), 'depo' => $gonderen['ad'], 'hedef_depo' => $alan['ad'], 'evrak_no' => (string)($eski['evrak_no'] ?? ''),
        'aciklama' => (string)$b['aciklama'], 'eksiye_izin' => '1', 'satir' => $g], ['depolar' => depo_aktif_adlar($pdo)]];
}

/** $koru: bkz. sebo_sg_koru. Bizdeki transfer fişinden SEBO yükü. Fişin SUBE_REF'i (belge no sayacı) gönderen deponun şubesidir. @throws InvalidArgumentException fişin neden yazılamadığı */
function sebo_tr_yuk(PDO $pdo, array $f, string $kul, array $koru = []): array
{
    $gid = sebo_sg_depo_id($pdo, (string)$f['depo']); $aid = sebo_sg_depo_id($pdo, (string)$f['hedef_depo']);
    $gonderen = sebo_sg_sebo_ref($pdo, 'depo', $gid, 'kaynak depo (' . $f['depo'] . ')', $koru);
    $alan = sebo_sg_sebo_ref($pdo, 'depo', $aid, 'hedef depo (' . $f['hedef_depo'] . ')', $koru);
    if ($gonderen === $alan) throw new InvalidArgumentException('iki depo SEBO\'da aynı depoya eşlenmiş.');
    $gSube = sebo_sg_sebo_ref($pdo, 'sube', $gid, 'kaynak deponun şubesi (' . $f['depo'] . ')', $koru);
    try { $aSube = sebo_sg_sebo_ref($pdo, 'sube', $aid, '', $koru); } catch (InvalidArgumentException) { $aSube = $gSube; }   // SEBO'da deponun ayrı şubesi olmayabilir
    $o = [];
    foreach ($f['satirlar'] as $i => $s) {
        [$birim, $miktar] = sebo_sg_satir_miktar($s, $i + 1);
        $ref = sebo_sg_sebo_ref($pdo, 'stok', (int)$s['kart_id'], 'stok kartı (' . $s['ad'] . ')', ['stok' => ($koru['satir'][$i] ?? []) + ($koru['stok'] ?? [])]);
        sebo_tr_birim_denetle(sebo_tr_birimler($pdo, [$ref])[$ref] ?? 0, $birim, $i + 1, (string)$s['ad']);
        $o[] = ['satir_no' => $i + 1, 'stok_ref' => $ref, 'miktar' => $miktar, 'parti_no' => sebo_sg_kes($s['lot'] ?? '', 15), 'aciklama' => sebo_sg_kes($s['aciklama'] ?? '', 60)];
    }
    $a = sebo_gonderim_ayar($pdo);
    return ['islem' => 'ekle', 'hedef_ref' => -(int)$f['id'], 'user_name' => $kul, 'user_act' => $a['user_act'], 'belge_kapsam' => $a['belge_kapsam'],
        'fis' => ['tarih' => substr((string)$f['tarih'], 0, 10), 'gonderen_sube_ref' => $gSube, 'gonderen_depo_ref' => $gonderen, 'alan_sube_ref' => $aSube, 'alan_depo_ref' => $alan, 'sube_ref' => $gSube,
            'aciklama' => sebo_sg_kes($f['aciklama'] ?? '', 100)],
        'satirlar' => $o];
}
