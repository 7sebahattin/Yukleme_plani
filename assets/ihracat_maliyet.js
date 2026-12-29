/* ihracat_maliyet.js — İhracat ve Maliyet: fatura ve taslak ekranında satıra dokununca altındaki maliyet şeridini o satırla doldurur (v740);
 * geri bağlantılarında (← Liste / ← Taslaklar) süzgeci sessionStorage'dan korur (A4.2); Yazdır menüsü (A4.4);
 * Maliyetler penceresini açar / kapatır, fiyatları karşılaştırır; liste üstündeki fatura penceresinin içindeyken Esc / F2 (v741). */
(function () {
  'use strict';

  // form[data-onay]: göndermeden önce pencereyle sorar; imleç Vazgeç'tedir. Fatura ve taslak ekranının ikisinde de çalışır (v778).
  // Sunucu sebo_iptal'i onay=1 gelmeden yapmaz: bu betik yüklenmezse fatura sorusuz iptal olmaz.
  function onaySor(form) {
    var d = document.createElement('dialog'), evet = form.getAttribute('data-onay-evet');
    if (!evet) { var btn = form.querySelector('button[type="submit"]'); evet = btn ? btn.textContent.trim() : 'Devam et'; }
    d.className = 'pm-dialog im-belirsiz-dialog im-onay-dialog';
    d.setAttribute('aria-labelledby', 'imOnayBaslik');
    d.setAttribute('aria-describedby', 'imOnayMetin');
    d.innerHTML = '<div class="pm-header"><h2 class="pm-title" id="imOnayBaslik"></h2></div><div class="pm-body"><p id="imOnayMetin" style="margin:0"></p></div>'
      + '<div class="pm-footer"><button type="button" class="btn" data-onay-hayir autofocus>Vazgeç</button><button type="button" class="btn btn-danger" data-onay-tamam></button></div>';
    d.querySelector('#imOnayBaslik').textContent = form.getAttribute('data-onay-baslik') || 'Emin misiniz?';
    d.querySelector('#imOnayMetin').textContent = form.getAttribute('data-onay');
    d.querySelector('[data-onay-tamam]').textContent = evet;
    if (form.getAttribute('data-onay-tur') === 'olumlu') d.querySelector('[data-onay-tamam]').className = 'btn btn-primary';
    function kapat() { if (d.open) d.close(); d.remove(); }
    d.querySelector('[data-onay-hayir]').addEventListener('click', kapat);
    // Esc yalnız soruyu, hemen kapatır; tarayıcının kendi kapatmasına bırakılmaz ki aynı Esc fatura penceresine de geçmesin
    d.addEventListener('keydown', function (e) { if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); kapat(); } });
    d.querySelector('[data-onay-tamam]').addEventListener('click', function () {
      var alan = form.querySelector('input[name="onay"]') || form.appendChild(document.createElement('input'));
      alan.type = 'hidden'; alan.name = 'onay'; alan.value = '1';
      kapat();
      form.submit();   // submit olayı yeniden doğmaz, ikinci kez sorulmaz
    });
    d.addEventListener('close', kapat);
    document.body.appendChild(d);
    d.showModal();
    d.querySelector('[data-onay-hayir]').focus();
  }
  document.addEventListener('submit', function (e) {
    var form = e.target;
    if (!form.matches || !form.matches('form[data-onay]')) return;
    e.preventDefault();
    if (!document.querySelector('.im-onay-dialog')) onaySor(form);
  }, true);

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

  // Belge ve sevk bilgileri: geniş ekranda bütün alanlar görünür; telefonda seyrek alanlar "Diğer alanlar"ın arkasında kapalı başlar
  // (geri dönen yazılanlar varsa açık kalır)
  var belge = document.querySelector('[data-im-belge]'), belgeBtn = belge && belge.querySelector('[data-im-belge-ac]');
  if (belgeBtn && window.matchMedia) {
    var dar = window.matchMedia('(max-width: 767px)');
    var belgeAc = function (acik) { belge.classList.toggle('im-kapali', !acik); belgeBtn.setAttribute('aria-expanded', acik ? 'true' : 'false'); };
    var belgeAyar = function () { belgeAc(!dar.matches || belge.getAttribute('data-im-belge') === 'acik'); };
    belgeAyar();
    dar.addEventListener('change', belgeAyar);
    belgeBtn.addEventListener('click', function () { belgeAc(belge.classList.contains('im-kapali')); });
    // Kapalı bölümdeki kutu geçersizse tarayıcı uyaramaz, kayıt sessizce durur: bölümü aç
    belge.addEventListener('invalid', function () { belgeAc(true); }, true);
  }

  // Telefonda alttaki düğme çubuğunun "⋯" düğmesi: Notlar ve İptal
  var ucNokta = document.querySelector('[data-im-uc-nokta]');
  if (ucNokta) {
    var ucAc = function (acik) { ucNokta.parentNode.classList.toggle('im-uc-acik', acik); ucNokta.setAttribute('aria-expanded', acik ? 'true' : 'false'); };
    document.addEventListener('click', function (e) { ucAc(ucNokta.contains(e.target) && !ucNokta.parentNode.classList.contains('im-uc-acik')); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') ucAc(false); });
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
      imm.classList.toggle('imm-kars', acik);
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
    // Seçili kalemin hesaplanan maliyeti (SEBO gibi fiyat ve tutar)
    var hesYaz = function (tr) {
      if (!tr) return;
      imm.querySelectorAll('.imm-tablo tr.imm-secili').forEach(function (x) { if (x !== tr) x.classList.remove('imm-secili'); });
      tr.classList.add('imm-secili');
      var f = parseFloat(tr.getAttribute('data-hes')) || 0, m = parseFloat(tr.getAttribute('data-miktar')) || 0;
      var bicim = function (n, h) { return n.toLocaleString('tr-TR', { minimumFractionDigits: h, maximumFractionDigits: h }); };
      var koy = function (k, metin) { var el = imm.querySelector('[data-imm-hes-' + k + ']'); if (el) el.textContent = metin; };
      var ad = tr.querySelector('.imm-h-kalem b');
      koy('kalem', ad ? ad.textContent : '');
      koy('fiyat', bicim(f, 4));
      koy('tutar', bicim(Math.round(f * m * 100) / 100, 2));
    };
    var satirOlayi = function (e) { hesYaz(e.target && e.target.closest ? e.target.closest('.imm-tablo tbody tr') : null); };
    imm.addEventListener('click', satirOlayi);
    imm.addEventListener('focusin', satirOlayi);
    document.addEventListener('input', function (e) { if (imm.contains(e.target)) satirOlayi(e); });
    hesYaz(imm.querySelector('.imm-tablo tbody tr'));
    if (farkBtn) farkBtn.addEventListener('click', function () { karsilastir(farkBtn.getAttribute('aria-pressed') !== 'true'); });
    var excel = imm.querySelector('[data-imm-excel]');
    if (excel) excel.addEventListener('click', function (e) {
      if (taslakKirliMi() && !window.confirm('Kaydedilmemiş değişiklikler var. Excel, taslağın KAYDEDİLMİŞ hâlinden hazırlanır. Devam edilsin mi?')) e.preventDefault();
    });
    // Pencereden Kaydet'e basınca arkadaki bir kutu geçersizse (ör. tarih boş) tarayıcı uyarısı pencerenin altında kalmasın
    if (imm.closest('form')) imm.closest('form').addEventListener('invalid', function (e) { if (imm.open && !imm.contains(e.target)) imm.close(); }, true);
  }

  // Notlar penceresi (SEBO'daki gibi). Taslakta kutu formun parçasıdır, Kaydet'te gider.
  var imn = document.getElementById('imnDialog');
  if (imn) {
    var notKutu = imn.querySelector('[data-im-not]');
    document.addEventListener('click', function (e) {
      if (!e.target || !e.target.closest) return;
      if (e.target.closest('[data-im-not-ac]')) { if (!imn.open) imn.showModal(); (notKutu && !notKutu.disabled ? notKutu : imn).focus(); }
      else if (e.target.closest('[data-imn-kapat]')) imn.close();
    });
    if (notKutu) notKutu.addEventListener('input', function () {
      var dolu = notKutu.value.trim() !== '';
      document.querySelectorAll('[data-im-not-ac]').forEach(function (b) { if (dolu) b.setAttribute('data-dolu', '1'); else b.removeAttribute('data-dolu'); });
    });
  }

  // Liste üstündeki fatura penceresinde (html.im-cercevede; assets/ihracat-maliyet-fatura-pencere.js)
  if (document.documentElement.classList.contains('im-cercevede')) {
    var liste = window.parent;
    var yeniFatura = function () { try { if (liste.imYuklemeSec) liste.imYuklemeSec.ac(); } catch (e) {} };
    document.addEventListener('keydown', function (e) {
      if (document.querySelector('dialog[open]')) return;   // Maliyetler gibi içteki pencere önce kapanır
      if (e.key === 'Escape') {
        var menu = document.querySelector('details.im-yazdir-menu[open]');
        if (menu) { menu.open = false; return; }
        e.preventDefault();
        try { liste.imFaturaPencere.kapat(); } catch (x) {}
      } else if (e.key === 'F2' && document.querySelector('[data-im-ekle]')) {
        e.preventDefault();
        yeniFatura();
      }
    }, true);
    document.addEventListener('click', function (e) {
      var t = e.target && e.target.closest ? e.target : null;
      if (!t) return;
      if (t.closest('[data-im-ekle]')) { yeniFatura(); return; }
      // Faturadan başka sayfaya giden bağlantı (araç yüklemesi, cari…) pencerenin içine değil yeni sekmeye açılır
      var a = t.closest('a[href]');
      if (a && !a.target && !a.hasAttribute('download') && !/^(#|javascript:)/.test(a.getAttribute('href')) && new URL(a.href, location.href).pathname !== location.pathname) a.target = '_blank';
    }, true);
  }

  // Satır maliyet dağılımı: seçili satırın data-im-* değerleri şeride, her satırınki telefon kartındaki kutulara yazılır
  var kart = document.querySelector('[data-im-dagilim]');
  var tablo = document.querySelector('[data-im-dagilim-tablo]');
  if (!kart || !tablo) return;
  function deger(tr, k) { return tr.getAttribute('data-im-' + k) || ''; }
  function yazGrup(el, kutu, tr, k) {
    var eksik = (' ' + deger(tr, 'eksik') + ' ').indexOf(' ' + k + ' ') !== -1;
    el.textContent = eksik && deger(tr, k) === '0' ? 'fiyat yok' : deger(tr, k);
    if (kutu && 'abcde'.indexOf(k) !== -1) kutu.classList.toggle('im-fiyatsiz', eksik);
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
