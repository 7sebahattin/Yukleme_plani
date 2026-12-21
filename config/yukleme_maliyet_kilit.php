<?php
// =========================================================
// config/yukleme_maliyet_kilit.php — v693: araç yüklemesinin "maliyete alındı" kilidi (yalnız OKUR; köprü aynası tabloları)
// Kullanıcı kararı (2026-12-21): ihracat faturası maliyet kısmına alınınca araç yüklemesi değiştirilemez.
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

/**
 * v693: araç yükleme fişinin ihracat faturası maliyete alındı mı? (kullanıcı kararı: "ihracat faturası maliyet kısmına alınca" yükleme kilitlenir)
 * * Yüklemenin SEBO REF'i (SEBO başlığı ya da SEBO'ya eşitlenmiş yerel yükleme) üzerinden: araç yüklemesinin fatura REF'i (ftr_ref) ya da fatura detayındaki
 * YUKLEME_REF ile bağlı, silinmemiş ihracat faturasının maliyet satırı varsa true. Tablolar yoksa / SEBO REF'i yoksa false.
 */
function syk_maliyet_kilidi(PDO $pdo, int $rid): bool
{
    if ($rid <= 0) return false;
    $ref = syk_sebo_ref($pdo, $rid);
    if ($ref === null && yy_hazir($pdo)) {
        try {
            $st = $pdo->prepare('SELECT sebo_ref FROM `' . YY_KAYIT . '` WHERE loading_record_id = ?');
            $st->execute([$rid]);
            $v = $st->fetchColumn();
            $ref = ($v === false || $v === null) ? null : (int)$v;
        } catch (PDOException $e) { $ref = null; }
    }
    if ($ref === null || $ref <= 0) return false;
    try {
        $st = $pdo->prepare('SELECT 1 FROM sebo_ihracat_faturalari f
            WHERE f.silindi = 0
              AND (f.sebo_ref IN (SELECT y.ftr_ref FROM sebo_yukleme_fisleri y WHERE y.sebo_ref = ? AND y.ftr_ref IS NOT NULL)
                   OR f.sebo_ref IN (SELECT d.belge_ref FROM sebo_ihracat_fatura_detaylari d WHERE d.yukleme_ref = ?))
              AND EXISTS (SELECT 1 FROM sebo_ihracat_fatura_maliyetleri m WHERE m.belge_ref = f.sebo_ref)
            LIMIT 1');
        $st->execute([$ref, $ref]);
        return $st->fetchColumn() !== false;
    } catch (PDOException $e) {
        return false;   // köprü tabloları yok
    }
}
