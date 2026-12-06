// Logo Aktarım (cari_logo_aktarim.php): gönderilen formun düğmesini kilitler (çift basış / uzun işlem). Sunucu zaten tekrarsızdır.
(function () {
  'use strict';
  document.querySelectorAll('form.logo-form[method="post"]').forEach(function (f) {
    f.addEventListener('submit', function () {
      var b = f.querySelector('button[type="submit"]');
      if (!b) return;
      setTimeout(function () { b.disabled = true; b.textContent = 'İşleniyor… lütfen bekleyin'; }, 0);
    });
  });
})();
