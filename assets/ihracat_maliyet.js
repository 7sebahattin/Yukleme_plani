/* ihracat_maliyet.js — İhracat ve Maliyet: fatura ve taslak ekranında satıra dokununca altındaki maliyet şeridini o satırla doldurur (v740);
 * geri bağlantılarında (← Liste / ← Taslaklar) süzgeci sessionStorage'dan korur (A4.2); Yazdır menüsü (A4.4);
 * Maliyetler penceresini açar / kapatır, fiyatları karşılaştırır (v741). */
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

  // Maliyetler penceresi (fatura ve taslak). Kapat / Esc yazılanları silmez: taslakta kutular formun parçasıdır, Kaydet'te gider.
  var imm = document.getElementById('immDialog');
  if (imm) {
    var genis = window.matchMedia ? window.matchMedia('(min-width: 768px)') : { matches: true };
    var farkBtn = imm.querySelector('[data-imm-fark]'), ayniNot = imm.querySelector('[data-imm-ayni]');
    var karsilastir = function (acik) {
      var kalan = 0;
      imm.querySelectorAll('.imm-tablo tbody tr').forEach(function (tr) {
        tr.hidden = acik && tr.getAttribute('data-fark') !== '1';
        if (!tr.hidden) kalan++;
      });
      if (farkBtn) farkBtn.setAttribute('aria-pressed', acik ? 'true' : 'false');
      if (ayniNot) ayniNot.hidden = !acik || kalan > 0;
    };
    var ac = function (odak) {
      if (!imm.open) {
        karsilastir(false);
        // Telefonda fiyatı girilmemiş kalemler öne gelir; yazarken yer değiştirmesinler diye sıra açılışta belirlenir
        imm.querySelectorAll('.imm-tablo tbody tr').forEach(function (tr) { tr.classList.toggle('imm-once', tr.getAttribute('data-eksik-fiyat') === '1'); });
        imm.showModal();
      } else if (odak && odak.closest('tr[hidden]')) {
        karsilastir(false);
      }
      if (!odak && genis.matches) odak = imm.querySelector('tr[data-eksik-fiyat="1"] [data-sfh="mfiyat"]:not(:disabled)') || imm.querySelector('[data-sfh="mfiyat"]:not(:disabled)');
      if (!odak) { imm.focus(); return; }
      odak.closest('tr').scrollIntoView({ block: 'center' });
      odak.focus({ preventScroll: true });
    };
    document.addEventListener('im:maliyet-ac', function (e) { ac(e.detail && e.detail.odak); });
    document.addEventListener('click', function (e) {
      var b = e.target && e.target.closest ? e.target.closest('[data-im-maliyet-ac]') : null;
      if (b) { e.preventDefault(); ac(null); }
    });
    imm.querySelectorAll('[data-imm-kapat]').forEach(function (b) { b.addEventListener('click', function () { imm.close(); }); });
    if (farkBtn) farkBtn.addEventListener('click', function () { karsilastir(farkBtn.getAttribute('aria-pressed') !== 'true'); });
    var excel = imm.querySelector('[data-imm-excel]');
    if (excel) excel.addEventListener('click', function (e) {
      if (taslakKirliMi() && !window.confirm('Kaydedilmemiş değişiklikler var. Excel, taslağın KAYDEDİLMİŞ hâlinden hazırlanır. Devam edilsin mi?')) e.preventDefault();
    });
    // Pencereden Kaydet'e basınca arkadaki bir kutu geçersizse (ör. tarih boş) tarayıcı uyarısı pencerenin altında kalmasın
    if (imm.closest('form')) imm.closest('form').addEventListener('invalid', function (e) { if (imm.open && !imm.contains(e.target)) imm.close(); }, true);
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
