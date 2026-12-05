/* assets/siparis_cari.js — Sipariş Cari Dökümü rapor önizlemesi (v627)
 * Erişilebilir sekmeler (WAI-ARIA APG tabs: tablist/tab/tabpanel, roving tabindex, ok/Home/End, otomatik etkinleştirme),
 * adres çubuğu hash'i ile sekme (#ozet, #odemeler …; history.replaceState → Geri düğmesi her sekmede birikmez),
 * yazdırma: "Bu sekmeyi yazdır" yalnız açık paneli, "Tümünü yazdır" tüm panelleri ayrı sayfalarda basar.
 * JS yoksa tüm paneller alt alta görünür (sunucu hiçbir paneli gizlemez). Satır içi olay YOK. */
(function () {
  'use strict';
  var kok = document.querySelector('[data-sc-rapor]');
  if (!kok) return;
  var liste = kok.querySelector('[data-sc-sekmeler]');
  if (!liste) return;
  var sekmeler = [].slice.call(liste.querySelectorAll('[role="tab"]'));
  if (!sekmeler.length) return;
  var panel = function (s) { return document.getElementById(s.getAttribute('aria-controls')); };
  kok.classList.add('sc-js');

  function sec(t, odak, hashYaz) {
    sekmeler.forEach(function (s) {
      var acik = s === t, p = panel(s);
      s.setAttribute('aria-selected', acik ? 'true' : 'false');
      s.tabIndex = acik ? 0 : -1;
      if (p) p.hidden = !acik;
    });
    if (odak) t.focus();
    if (hashYaz && window.history && history.replaceState) {
      try { history.replaceState(null, '', '#' + t.getAttribute('data-sc-hash')); } catch (e) { /* file:// vb. */ }
    }
    try { t.scrollIntoView({ block: 'nearest', inline: 'nearest' }); } catch (e) { /* eski tarayıcı */ }
  }
  function hashten() {
    var id = (location.hash || '').replace(/^#/, '');
    var t = null;
    sekmeler.forEach(function (s) { if (s.getAttribute('data-sc-hash') === id) t = s; });
    sec(t || sekmeler[0], false, false);
  }
  liste.addEventListener('click', function (e) {
    var t = e.target.closest ? e.target.closest('[role="tab"]') : null;
    if (t) sec(t, false, true);
  });
  liste.addEventListener('keydown', function (e) {
    var i = sekmeler.indexOf(document.activeElement), n = sekmeler.length, j = null;
    if (i < 0) return;
    if (e.key === 'ArrowRight') j = (i + 1) % n;
    else if (e.key === 'ArrowLeft') j = (i - 1 + n) % n;
    else if (e.key === 'Home') j = 0;
    else if (e.key === 'End') j = n - 1;
    if (j !== null) { e.preventDefault(); sec(sekmeler[j], true, true); }
  });
  window.addEventListener('hashchange', hashten);
  hashten();

  // v628: filtre "Uygula" açık sekmeyi korur (GET formunun action'ına #hash eklenir; sorgu dizesi değişir, fragment kalır)
  var form = kok.querySelector('form.sc-filtre');
  if (form) form.addEventListener('submit', function () {
    var acik = null;
    sekmeler.forEach(function (s) { if (s.getAttribute('aria-selected') === 'true') acik = s; });
    if (acik) form.setAttribute('action', (form.getAttribute('action') || '').split('#')[0] + '#' + acik.getAttribute('data-sc-hash'));
  });

  // Rapor içi bağlantılar (Özet kartlarından sekmeye geçiş): data-sc-git="<hash>"
  kok.addEventListener('click', function (e) {
    var a = e.target.closest ? e.target.closest('[data-sc-git]') : null;
    if (!a) return;
    var h = a.getAttribute('data-sc-git'), t = null;
    sekmeler.forEach(function (s) { if (s.getAttribute('data-sc-hash') === h) t = s; });
    if (!t) return;
    e.preventDefault();
    sec(t, true, true);
    try { liste.scrollIntoView({ block: 'start' }); } catch (x) { /* yok say */ }
  });

  // Yazdırma: tumu → body.sc-yazdir-tumu (CSS gizli panelleri açar, her biri yeni sayfa); afterprint temizler
  var temizle = function () { document.body.classList.remove('sc-yazdir-tumu', 'sc-yazdir-sekme'); };
  kok.addEventListener('click', function (e) {
    var b = e.target.closest ? e.target.closest('[data-sc-yazdir]') : null;
    if (!b) return;
    var tumu = b.getAttribute('data-sc-yazdir') === 'tumu';
    temizle();
    document.body.classList.add(tumu ? 'sc-yazdir-tumu' : 'sc-yazdir-sekme');
    window.print();   // afterprint gelmezse (bazı mobil tarayıcılar) sınıf bir sonraki tıkta temizlenir — baskı sürerken KALDIRILMAZ
  });
  window.addEventListener('afterprint', temizle);
})();
