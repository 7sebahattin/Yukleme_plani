<?php
// malzeme_stok.php — KALDIRILDI (v697, sahip kararı: tüm süreç Stok Kartları üzerinden yürür).
// Deploy repodan silinen dosyayı sunucudan SİLMEZ → 410 tombstone. DB/oturum/kabuk erişimi YOK.
// Kalıcı yol: stok_kartlari.php
declare(strict_types=1);
http_response_code(410);
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
echo '<!doctype html><meta charset="utf-8"><title>Kaldırıldı</title>'
    . '<p>Malzeme Stok sayfası kaldırıldı; süreç Stok Kartları üzerinden yürütülür. <a href="stok_kartlari.php">Stok Kartları</a></p>';
