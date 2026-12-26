/* ihracat_maliyet.js — İhracat ve Maliyet: fatura ve taslak ekranında satıra dokununca altındaki maliyet şeridini o satırla doldurur (v740);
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

  // Belge ve sevk bilgileri: geniş ekranda hep açık, telefonda kapalı başlar (geri dönen yazılanlar varsa açık kalır)
  var belge = document.querySelector('details[data-im-belge]');
  if (belge && window.matchMedia) {
    var dar = window.matchMedia('(max-width: 767px)');
    var belgeAyar = function () { belge.open = !dar.matches || belge.getAttribute('data-im-belge') === 'acik'; };
    belgeAyar();
    dar.addEventListener('change', belgeAyar);
    // Kapalı bölümdeki zorunlu kutu boşsa tarayıcı uyaramaz, kayıt sessizce durur: bölümü aç
    belge.addEventListener('invalid', function () { belge.open = true; }, true);
  }

  // Satır maliyet dağılımı: seçili satırın data-im-* değerleri şeride, her satırınki telefon kartındaki kutulara yazılır
  var kart = document.querySelector('[data-im-dagilim]');
  var tablo = document.querySelector('[data-im-dagilim-tablo]');
  if (!kart || !tablo) return;
  function deger(tr, k) { return tr.getAttribute('data-im-' + k) || ''; }
  function yazGrup(el, kutu, tr, k) {
    var eksik = (' ' + deger(tr, 'eksik') + ' ').indexOf(' ' + k + ' ') !== -1;
    el.textContent = eksik && deger(tr, k) === '0' ? 'fiyat yok' : deger(tr, k);
    if (kutu && 'abcd'.indexOf(k) !== -1) kutu.classList.toggle('im-fiyatsiz', eksik);
  }
  function serit(tr) {
    kart.querySelectorAll('[data-im-alan]').forEach(function (el) { yazGrup(el, el.closest('li'), tr, el.getAttribute('data-im-alan')); });
  }
  function kutular(tr) {
    tr.querySelectorAll('[data-im-kutu]').forEach(function (el) { yazGrup(el.querySelector('b') || el, el, tr, el.getAttribute('data-im-kutu')); });
  }
  function sec(tr) {
    if (tr.classList.contains('im-secili')) return;
    tablo.querySelectorAll('tr.im-secili').forEach(function (x) { x.classList.remove('im-secili'); });
    tr.classList.add('im-secili');
    serit(tr);
  }
  tablo.querySelectorAll('tr.im-secilir').forEach(function (tr) {
    tr.addEventListener('click', function () { sec(tr); });
    tr.addEventListener('focusin', function () { sec(tr); });
    tr.addEventListener('keydown', function (e) {
      // Kutu içindeki boşluk / Enter tuşuna karışılmaz
      if (e.target === tr && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); sec(tr); }
    });
  });
  // Yazdıkça assets/sebo_fatura_hazirla.js değerleri tazeler
  document.addEventListener('im:dagilim', function () {
    tablo.querySelectorAll('tr.im-secilir').forEach(kutular);
    var s = tablo.querySelector('tr.im-secili');
    if (s) serit(s);
  });
})();
