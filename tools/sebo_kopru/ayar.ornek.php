<?php
// SEBO Köprü ajanı — ELLE (komut satırı) kurulum için ayar örneği. Normal kurulumda SEBO Köprü programı (SeboKopru.vbs)
// ayar.php'yi kendisi yazar ve sırları ortam değişkeniyle verir; bu dosya pakete girmez. Elle yazılan ayar.php SIR içerir.
// Klasörü yalnız sizin hesabınızın okuyabileceği bir yerde tutun (ör. %LOCALAPPDATA%\SeboKopru).
return [
    // Site ucu ve anahtar (SEBO Eşleme › Köprü sekmesinde "Anahtar üret" → bir kez gösterilir).
    'site_url' => 'https://asya.scai.tr/sebo_kopru.php',
    'anahtar'  => '',

    // Firebird SUNUCUSU üzerinden bağlantı (canlı FDB dosyasını doğrudan açmayın).
    'host'     => 'localhost',          // SEBO veritabanı bu makinedeyse localhost; değilse sunucu adı / IP
    'port'     => '3050',
    'db'       => 'D:\\SEBO\\DATA\\ASYAFRESH.FDB',   // sunucudaki tam yol ya da Firebird alias adı
    'user'     => '',                   // SEBO'nun Firebird kullanıcısı (tercihen yalnız okuma yetkili ayrı hesap)
    'pass'     => '',
    'charset'  => 'UTF8',

    // İsteğe bağlı:
    // 'veri_klasoru' => '',            // günlük + durum dosyası (boş = bu dosyanın klasörü)
    // 'ca_dosyasi'   => '',            // HTTPS sertifika paketi (Windows sertifika deposu yetmezse cacert.pem yolu)
];
