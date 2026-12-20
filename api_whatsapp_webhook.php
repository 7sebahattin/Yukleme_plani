<?php
// api_whatsapp_webhook.php — KALDIRILDI (v681, sahip kararı: Evolution API WhatsApp Senkron webhook'u kaldırıldı).
// Deploy repodan silinen dosyayı sunucudan SİLMEZ → 410 tombstone. DB/oturum/kabuk erişimi YOK.
// Kalıcı yol: whatsapp_beyan_aktar.php (WhatsApp Beyan; mesajlar şirket sunucusundaki dinleyiciden gelir)
declare(strict_types=1);
http_response_code(410);
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
echo '<!doctype html><meta charset="utf-8"><title>Kaldırıldı</title>'
    . '<p>Bu WhatsApp bağlantısı kaldırıldı. <a href="whatsapp_beyan_aktar.php">WhatsApp Beyan</a></p>';
