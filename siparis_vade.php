<?php
// siparis_vade.php — KALDIRILDI (v627, sahip kararı: OGL Siparişler'deki "Haftalık ödeme" alanı kaldırıldı).
// Deploy repodan silinen dosyayı sunucudan SİLMEZ → 410 tombstone. DB/oturum/kabuk erişimi YOK.
// Kalıcı yol: siparisler.php
declare(strict_types=1);
http_response_code(410);
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
echo '<!doctype html><meta charset="utf-8"><title>Kaldırıldı</title>'
    . '<p>Haftalık ödeme sayfası kaldırıldı. <a href="siparisler.php">OGL Siparişler</a></p>';
