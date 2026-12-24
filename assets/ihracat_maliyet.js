/* ihracat_maliyet.js — İhracat ve Maliyet (v709): fatura satırına dokununca "Satır maliyet dağılımı" kartını o satırla doldurur; Yazdır düğmesi.
 * Tüm liste satırı tıklanması ortak .row-link (assets/app.js) ile yapılır; burada yalnız fatura içi satır seçimi var. */
(function () {
  'use strict';
  document.querySelectorAll('[data-im-yazdir]').forEach(function (b) {
    b.addEventListener('click', function () { window.print(); });
  });
  var kart = document.querySelector('[data-im-dagilim]');
  var tablo = document.querySelector('[data-im-dagilim-tablo]');
  if (!kart || !tablo) return;
  var alanlar = { urun: 'imUrun', a: 'imA', b: 'imB', c: 'imC', d: 'imD', fiyat: 'imFiyat', maliyet: 'imMaliyet', kz: 'imKz' };
  function sec(tr) {
    tablo.querySelectorAll('tr.im-secili').forEach(function (x) { x.classList.remove('im-secili'); });
    tr.classList.add('im-secili');
    Object.keys(alanlar).forEach(function (k) {
      var el = kart.querySelector('[data-im-alan="' + k + '"]');
      if (el) el.textContent = tr.dataset[alanlar[k]] || '';
    });
  }
  tablo.querySelectorAll('tr.im-secilir').forEach(function (tr) {
    tr.addEventListener('click', function () { sec(tr); });
    tr.addEventListener('keydown', function (e) {
      if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); sec(tr); }
    });
  });
})();
