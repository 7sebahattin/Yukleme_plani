// assets/sebo_gonderim.js — SEBO Gönderim taslak formu: satır ekle/sil, ambalaj/palet darası önerisi, dara önerisi, safi.
// Yalnız kolaylık: sunucu (config/sebo_gonderim_core.php) her şeyi yeniden hesaplar ve denetler.
(function () {
  'use strict';
  var form = document.getElementById('seboGonderimForm');
  var govde = document.getElementById('seboSatirlar');
  var sablon = document.getElementById('seboSatirSablon');
  if (!form || !govde || !sablon) return;
  var sayac = govde.querySelectorAll('tr.sebo-satir').length;

  function sayi(v) {
    v = String(v == null ? '' : v).replace(/\s/g, '');
    if (v === '') return null;
    if (v.indexOf(',') >= 0 && v.indexOf('.') >= 0) return null;
    var n = Number(v.replace(',', '.'));
    return isFinite(n) ? n : null;
  }
  function yaz(n, h) { return n == null ? '' : String(Math.round(n * Math.pow(10, h)) / Math.pow(10, h)).replace('.', ','); }
  function agirlik(sel) { var o = sel && sel.options[sel.selectedIndex]; return o && o.dataset.agirlik ? Number(o.dataset.agirlik) : null; }
  function pltDara() { return sayi(form.querySelector('[name="plt_dara"]').value) || 0; }

  function siraNo() {
    govde.querySelectorAll('tr.sebo-satir').forEach(function (tr, i) { var td = tr.querySelector('.sebo-sira'); if (td) td.textContent = String(i + 1); });
  }
  function safi(tr) {
    var d = sayi(tr.querySelector('.sg-darali').value), r = sayi(tr.querySelector('.sg-dara').value);
    var o = tr.querySelector('.sg-safi');
    var s = d != null && r != null ? d - r : null;
    o.textContent = s == null ? '' : yaz(s, 4);
    o.classList.toggle('sebo-eksik', s != null && s <= 0);
  }
  // Dara önerisi: kullanıcı elle yazmadıysa (data-elle yok) adet × ambalaj darası (+ ilk satıra palet darası), tam kg.
  function daraOner(tr) {
    var dara = tr.querySelector('.sg-dara');
    if (dara.dataset.elle === '1') return;
    var adet = sayi(tr.querySelector('.sg-adet').value), amb = sayi(tr.querySelector('.sg-amb').value);
    if (adet == null || amb == null) return;
    var ilk = govde.querySelector('tr.sebo-satir') === tr;
    dara.value = yaz(Math.round(adet * amb + (ilk ? pltDara() : 0)), 0);
    safi(tr);
  }
  function bagla(tr) {
    var ambSel = tr.querySelector('select[name$="[ambalaj_id]"]');
    if (ambSel) ambSel.addEventListener('change', function () {
      var a = agirlik(ambSel), inp = tr.querySelector('.sg-amb');
      if (a != null && inp.value.trim() === '') inp.value = yaz(a, 2);
      daraOner(tr);
    });
    tr.querySelector('.sg-amb').addEventListener('input', function () { daraOner(tr); });
    tr.querySelector('.sg-adet').addEventListener('input', function () { daraOner(tr); });
    tr.querySelector('.sg-darali').addEventListener('input', function () { safi(tr); });
    tr.querySelector('.sg-dara').addEventListener('input', function () { this.dataset.elle = this.value.trim() === '' ? '' : '1'; safi(tr); });
    var sil = tr.querySelector('.sg-sil');
    if (sil) sil.addEventListener('click', function () {
      if (govde.querySelectorAll('tr.sebo-satir').length <= 1) { tr.querySelectorAll('input').forEach(function (i) { i.value = ''; }); tr.querySelectorAll('select').forEach(function (s) { s.value = ''; }); safi(tr); return; }
      tr.remove(); siraNo();
    });
    // Var olan (kayıtlı) satırlarda dara elle yazılmış sayılır: kayıtlı değeri öneri ezmez.
    if (tr.querySelector('.sg-dara').value.trim() !== '') tr.querySelector('.sg-dara').dataset.elle = '1';
    safi(tr);
  }
  govde.querySelectorAll('tr.sebo-satir').forEach(bagla);
  siraNo();
  document.getElementById('seboSatirEkle').addEventListener('click', function () {
    var html = sablon.innerHTML.replace(/__N__/g, 'y' + (sayac++));
    var t = document.createElement('tbody');
    t.innerHTML = html;
    var tr = t.firstElementChild;
    // Yeni satır öncekinin müstahsil/ürün/ambalaj seçimini devralır (çoğu fişte aynı).
    var onceki = govde.querySelector('tr.sebo-satir:last-child');
    govde.appendChild(tr);
    if (window.tabloKartEtiketle) window.tabloKartEtiketle(govde.closest('.table-wrap') || document);   // mobil kart başlıkları
    if (onceki) ['mustahsil_id', 'stok_id', 'ambalaj_id'].forEach(function (k) {
      var a = onceki.querySelector('select[name$="[' + k + ']"]'), b = tr.querySelector('select[name$="[' + k + ']"]');
      if (a && b) b.value = a.value;
    });
    var amb = onceki ? onceki.querySelector('.sg-amb').value : '';
    if (amb) tr.querySelector('.sg-amb').value = amb;
    bagla(tr);
    siraNo();
  });
  var palet = form.querySelector('select[name="palet_id"]'), pd = form.querySelector('[name="plt_dara"]');
  if (palet && pd) palet.addEventListener('change', function () { var a = agirlik(palet); if (a != null && pd.value.trim() === '') { pd.value = yaz(a, 4); } var ilk = govde.querySelector('tr.sebo-satir'); if (ilk) daraOner(ilk); });
  if (pd) pd.addEventListener('input', function () { var ilk = govde.querySelector('tr.sebo-satir'); if (ilk) daraOner(ilk); });
})();

// Araç yükleme taslağı: palet fişi arama (satır gizler; seçili satır hep görünür) + seçilenlerin canlı toplamı.
// Yalnız kolaylık: SEBO'ya gidecek değerleri sunucu (sebo_yukleme_gonderim_hazirla) ve ajan yeniden hesaplar.
(function () {
  'use strict';
  var govde = document.getElementById('seboYukPaletler');
  var toplam = document.getElementById('seboYukToplam');
  var ara = document.getElementById('seboYukAra');
  if (!govde || !toplam) return;
  var ilk = toplam.textContent;
  // sunucudaki sebo_fold ile aynı: Türkçe harfleri sadeleştir, harf/rakam dışını boşluk yap
  var TR = { 'İ': 'i', 'I': 'i', 'Ş': 's', 'Ğ': 'g', 'Ü': 'u', 'Ö': 'o', 'Ç': 'c', 'ı': 'i', 'ş': 's', 'ğ': 'g', 'ü': 'u', 'ö': 'o', 'ç': 'c' };
  function katla(s) {
    return String(s || '').replace(/[İIŞĞÜÖÇışğüöç]/g, function (h) { return TR[h]; }).toLowerCase().replace(/[^a-z0-9]+/g, ' ').trim();
  }
  function hesapla() {
    var p = 0, adet = 0, darali = 0, dara = 0;
    govde.querySelectorAll('tr').forEach(function (tr) {
      var k = tr.querySelector('input[type="checkbox"]');
      var secili = k ? k.checked : true;
      tr.classList.toggle('sebo-secili', !!(k && k.checked));
      if (!secili) return;
      p++; adet += Number(tr.dataset.adet || 0); darali += Number(tr.dataset.darali || 0); dara += Number(tr.dataset.dara || 0);
    });
    toplam.textContent = p ? 'Seçilen: ' + p + ' palet · ' + adet + ' adet · daralı ' + darali + ' · dara ' + dara + ' · safi ' + (darali - dara) + ' kg. ' + ilk : ilk;
  }
  govde.addEventListener('change', hesapla);
  if (ara) {
    ara.addEventListener('input', function () {
      var q = katla(ara.value);
      govde.querySelectorAll('tr').forEach(function (tr) {
        var k = tr.querySelector('input[type="checkbox"]');
        tr.hidden = !!q && !(k && k.checked) && (tr.dataset.ara || '').indexOf(q) < 0;
      });
    });
  }
  hesapla();
})();
