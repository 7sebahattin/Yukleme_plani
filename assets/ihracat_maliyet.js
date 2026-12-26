/* ihracat_maliyet.js — İhracat ve Maliyet (v711): fatura satırına dokununca "Satır maliyet dağılımı" kartını o satırla doldurur;
 * geri bağlantılarında (← Liste / ← Taslaklar) süzgeci sessionStorage'dan korur (A4.2); Yazdır menüsü (A4.4). */
(function () {
  'use strict';

  // A4.2: ← Liste ve ← Taslaklar son süzgeçli adrese döner (yalnız ihracat_maliyet.php ile başlayan adres)
  document.querySelectorAll('a[data-im-geri]').forEach(function (a) {
    try {
      var anahtar = a.getAttribute('data-im-geri') === 'taslaklar' ? 'im.son_taslaklar' : 'im.son_liste';
      var kayitli = sessionStorage.getItem(anahtar);
      if (kayitli && /^ihracat_maliyet\.php(\?[^\r\n]*)?$/.test(kayitli)) {
        a.setAttribute('href', kayitli);
      }
    } catch (e) {}
  });

  // A4.4: Yazdır menüsü dışa tıklayınca / Esc ile kapanır; kirli taslakta uyarı gösterir
  var yazdirMenuler = Array.prototype.slice.call(document.querySelectorAll('details.im-yazdir-menu'));
  function taslakKirliMi() {
    var d = document.querySelector('[data-sfh-durum]');
    return !!(d && !d.hidden);
  }
  yazdirMenuler.forEach(function (det) {
    function notGuncelle() {
      var notEl = det.querySelector('[data-im-yazdir-kirli-not]');
      if (notEl) notEl.hidden = !taslakKirliMi();
    }
    notGuncelle();
    var sum = det.querySelector('summary');
    if (sum) sum.addEventListener('click', notGuncelle);
    det.addEventListener('toggle', notGuncelle);
    det.querySelectorAll('[data-im-yazdir-link]').forEach(function (lnk) {
      lnk.addEventListener('click', function (e) {
        if (taslakKirliMi()) {
          if (!window.confirm('Kaydedilmemiş değişiklikler var. Taslağın KAYDEDİLMİŞ hâli yazdırılır. Devam edilsin mi?')) {
            e.preventDefault();
            return;
          }
        }
        det.open = false;
      });
    });
  });
  if (yazdirMenuler.length) {
    document.addEventListener('click', function (e) {
      yazdirMenuler.forEach(function (det) {
        if (det.open && !det.contains(e.target)) det.open = false;
      });
    });
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') yazdirMenuler.forEach(function (det) { det.open = false; });
    });
  }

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
