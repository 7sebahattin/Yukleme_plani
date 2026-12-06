<?php
// cari_aktarim.php — KALDIRILDI (v621, sahip kararı: Hal Bildirimi "Kişi Seç" artık doğrudan cari kartları listeler).
// Deploy repodan silinen dosyayı sunucudan SİLMEZ → 410 tombstone. DB/oturum/kabuk erişimi YOK.
// Kalıcı yol: cari_kartlari.php
declare(strict_types=1);
http_response_code(410);
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
echo '<!doctype html><meta charset="utf-8"><title>Kaldırıldı</title>'
    . '<p>Cari Aktarım kaldırıldı (Hal Bildirimi kişi seçimi artık cari kartlardan yapılır). <a href="cari_kartlari.php">Cari Kartları</a></p>';
