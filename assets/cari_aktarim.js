// assets/cari_aktarim.js — Cari Aktarım (Hal Bildirimi kişi havuzu → cari kart). Yalnız cari_aktarim.php yükler.
// Süzgeç + arama + seçim + iki aşamalı "Aktar" (ilk basış onay ister) + partili gönderim (data-parti, sunucu sınırı).
// Yazma: POST cari_kaydet.php islem=hks_aktar, secim=JSON [{id, unvan, tur}] — yalnız SEÇİLİ satırlar gider
// (max_input_vars sınırına takılmasın diye satır girdileri ad taşımaz). Kullanıcı verisi DOM'a yalnız textContent ile.
(function () {
  'use strict';
  var kok = document.getElementById('cak');
  var form = document.getElementById('cakForm');
  if (!kok || !form) return;
  var parti = parseInt(kok.getAttribute('data-parti'), 10) || 200;
  var liste = document.getElementById('cakListe');
  var satirlar = Array.prototype.slice.call(liste.querySelectorAll('.cak-satir[data-cak-id]'));
  var ara = document.getElementById('cakAra');
  var bilgi = document.getElementById('cakBilgi');
  var bos = document.getElementById('cakBos');
  var aktarBtn = form.querySelector('[data-cak-eylem="aktar"]');
  var suzgec = 'hazir';
  var onayBekliyor = false;
  var calisiyor = false;

  function trKucuk(s) { return String(s || '').replace(/İ/g, 'i').replace(/I/g, 'ı').toLowerCase(); }
  function kutu(li) { return li.querySelector('.cak-kutu'); }
  function secililer() { return satirlar.filter(function (li) { var k = kutu(li); return k && k.checked && !k.disabled; }); }

  function onayiBirak() {
    onayBekliyor = false;
    aktarBtn.textContent = 'Seçilenleri aktar';
    aktarBtn.classList.remove('cak-onay');
  }

  function sayaclar() {
    var s = secililer();
    var firma = s.filter(function (li) { return li.querySelector('.cak-tur').value === 'firma'; }).length;
    bilgi.textContent = s.length + ' kişi seçili' + (s.length ? ' (' + firma + ' firma, ' + (s.length - firma) + ' müstahsil)' : '');
    aktarBtn.disabled = calisiyor || s.length === 0;
    if (!s.length) onayiBirak();
    var say = { hazir: 0, mevcut: 0 };
    satirlar.forEach(function (li) { var d = li.getAttribute('data-durum'); if (d in say) say[d]++; });
    Object.keys(say).forEach(function (k) { var el = kok.querySelector('[data-cak-say="' + k + '"]'); if (el) el.textContent = say[k]; });
  }

  function suz() {
    var q = trKucuk(ara.value).trim().split(/\s+/).filter(Boolean);
    var gorunen = 0;
    satirlar.forEach(function (li) {
      var tur = li.getAttribute('data-tur'), durum = li.getAttribute('data-durum');
      var ok = suzgec === '' || suzgec === tur || suzgec === durum;
      if (ok && q.length) {
        var metin = trKucuk(li.getAttribute('data-ara') + ' ' + li.querySelector('.cak-unvan').value);
        ok = q.every(function (p) { return metin.indexOf(p) !== -1; });
      }
      li.hidden = !ok;
      if (ok) gorunen++;
    });
    bos.hidden = gorunen > 0;
  }

  kok.querySelectorAll('[data-cak-suz]').forEach(function (b) {
    b.addEventListener('click', function () {
      suzgec = b.getAttribute('data-cak-suz');
      kok.querySelectorAll('[data-cak-suz]').forEach(function (x) { x.setAttribute('aria-pressed', x === b ? 'true' : 'false'); });
      suz();
    });
  });
  var zam;
  ara.addEventListener('input', function () { clearTimeout(zam); zam = setTimeout(suz, 150); });

  liste.addEventListener('change', function (e) {
    var li = e.target.closest('.cak-satir');
    if (!li) return;
    if (e.target.classList.contains('cak-tur')) li.setAttribute('data-tur', e.target.value);
    onayiBirak();
    sayaclar();
  });
  liste.addEventListener('input', function (e) {
    if (e.target.classList.contains('cak-unvan')) e.target.classList.remove('cak-hata');
  });

  form.addEventListener('click', function (e) {
    var b = e.target.closest('[data-cak-eylem]');
    if (!b) return;
    var ey = b.getAttribute('data-cak-eylem');
    if (ey === 'gorunen') {
      satirlar.forEach(function (li) { var k = kutu(li); if (!li.hidden && k && !k.disabled) k.checked = true; });
      onayiBirak(); sayaclar();
    } else if (ey === 'temizle') {
      satirlar.forEach(function (li) { var k = kutu(li); if (k) k.checked = false; });
      onayiBirak(); sayaclar();
    } else if (ey === 'aktar') {
      aktarBasla();
    }
  });
  form.addEventListener('submit', function (e) { e.preventDefault(); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && onayBekliyor) onayiBirak(); });

  function durumYaz(li, sinif, metin, cari) {
    var d = li.querySelector('.cak-durum');
    d.className = 'cak-durum cak-durum--' + sinif;
    d.textContent = '';
    if (cari && cari.id && kok.getAttribute('data-kart-bag') === '1') {
      var a = document.createElement('a');
      a.href = 'cari_kartlari.php?id=' + encodeURIComponent(cari.id);
      a.textContent = metin + ' · ' + (cari.kod || '');
      d.appendChild(a);
    } else {
      d.textContent = metin + (cari && cari.kod ? ' · ' + cari.kod : '');
    }
  }

  function kilitle(li) {
    li.setAttribute('data-durum', 'mevcut');
    li.querySelectorAll('input,select').forEach(function (el) { el.disabled = true; if (el.type === 'checkbox') el.checked = false; });
  }

  function aktarBasla() {
    if (calisiyor) return;
    var s = secililer();
    if (!s.length) return;
    var eksik = s.filter(function (li) { return li.querySelector('.cak-unvan').value.trim().length < 2; });
    if (eksik.length) {
      eksik.forEach(function (li) { li.querySelector('.cak-unvan').classList.add('cak-hata'); durumYaz(li, 'gecersiz', 'Ünvan en az 2 karakter'); });
      eksik[0].querySelector('.cak-unvan').focus();
      bilgi.textContent = eksik.length + ' seçili satırda ünvan eksik.';
      return;
    }
    if (!onayBekliyor) {   // iki aşamalı: ilk basış onay ister
      onayBekliyor = true;
      aktarBtn.textContent = 'Onayla: ' + s.length + ' cari açılsın';
      aktarBtn.classList.add('cak-onay');
      return;
    }
    onayiBirak();
    gonder(s);
  }

  function gonder(s) {
    calisiyor = true;
    aktarBtn.disabled = true;
    var toplam = { eklenen: 0, atlanan: 0, hatali: 0 };
    var partiler = [];
    for (var i = 0; i < s.length; i += parti) partiler.push(s.slice(i, i + parti));
    var n = 0;

    function sonraki() {
      if (n >= partiler.length) {
        calisiyor = false;
        sayaclar();
        bilgi.textContent = 'Bitti: ' + toplam.eklenen + ' cari açıldı · ' + toplam.atlanan + ' zaten caride · ' + toplam.hatali + ' hatalı';
        return;
      }
      var p = partiler[n++];
      bilgi.textContent = 'Aktarılıyor… ' + (n - 1) * parti + ' / ' + s.length;
      var harita = {};
      var secim = p.map(function (li) {
        var id = li.getAttribute('data-cak-id');
        harita[id] = li;
        return { id: parseInt(id, 10), unvan: li.querySelector('.cak-unvan').value.trim(), tur: li.querySelector('.cak-tur').value };
      });
      var fd = new FormData(form);
      fd.set('secim', JSON.stringify(secim));
      fetch('cari_kaydet.php', { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } })
        .then(function (r) { return r.json().catch(function () { return { ok: false, hata: 'Sunucu yanıtı okunamadı (' + r.status + ').' }; }); })
        .then(function (j) {
          if (!j || !j.ok) {
            calisiyor = false;
            sayaclar();
            bilgi.textContent = (j && j.hata) ? j.hata : 'Aktarım yapılamadı.';
            return;
          }
          (j.sonuclar || []).forEach(function (r) {
            var li = harita[String(r.id)];
            if (!li) return;
            if (r.sonuc === 'eklendi') { durumYaz(li, 'eklendi', 'Cari açıldı', r.cari); kilitle(li); toplam.eklenen++; }
            else if (r.sonuc === 'atlandi') { durumYaz(li, 'mevcut', 'Zaten caride', r.cari); kilitle(li); toplam.atlanan++; }
            else { durumYaz(li, 'gecersiz', r.mesaj || 'Hata'); toplam.hatali++; }
          });
          sonraki();
        })
        .catch(function () {
          calisiyor = false;
          sayaclar();
          bilgi.textContent = 'Bağlantı hatası — aktarılanlar işaretlendi, kalanlar için tekrar deneyin.';
        });
    }
    sonraki();
  }

  suz();
  sayaclar();
})();
