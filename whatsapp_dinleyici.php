<?php
// whatsapp_dinleyici.php — v683: WhatsApp Dinleyici paneli WhatsApp Beyan sayfasının "Dinleyici" sekmesine taşındı.
// Eski bağlantılar ve yer imleri bozulmasın diye yalnız yönlendirir (DB/oturum yok; kapı hedef sayfadadır).
declare(strict_types=1);
header('Location: whatsapp_beyan_aktar.php?sekme=dinleyici', true, 302);
header('Cache-Control: no-store');
