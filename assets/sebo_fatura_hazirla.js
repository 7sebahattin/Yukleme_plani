/* sebo_fatura_hazirla.js — İhracat ve Maliyet taslak editörü (ihracat_maliyet.php?taslak=; eski adı SEBO Fatura Hazırlama): canlı hesap (sunucu kuralının aynası, config/sebo_fatura_hazirla_core.php).
 * Satır: net = safi − fire; fiyat yazılırsa tutar = net × fiyat; tutar yazılırsa (tutar_elle=1) fiyat = tutar ÷ net.
 * Maliyet: aynı kural (miktar × fiyat), D grubunda miktar da değişebilir.
 * Kg başı maliyet (SEBO MALIYET_FIYAT): A(ürün) ÷ ürün safi + (B(ürün, satırın ambalajı) + C(ürün)) ÷ satır safi + D ÷ toplam safi; döviz = TL ÷ kur.
 * Kaydedilen değerleri sunucu yeniden hesaplar; burası yalnız gösterimdir. Onaylı işlem formları: form[data-onay]. */
(function () {
  'use strict';

  function sayi(v) {
    var s = String(v == null ? '' : v).replace(/[\s ]/g, '');
    if (s === '') return null;
    if (s.indexOf(',') !== -1) s = s.replace(/\./g, '').replace(',', '.');
    if (!/^\d+(\.\d+)?$/.test(s)) return NaN;
    return parseFloat(s);
  }
  function yuvarla(v, h) { var k = Math.pow(10, h); return Math.round(v * k) / k; }
  function para(v) { return v.toLocaleString('tr-TR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  function ondalik(v, h) { return v.toLocaleString('tr-TR', { minimumFractionDigits: 0, maximumFractionDigits: h == null ? 4 : h }); }
  function giris(v, h) { return String(yuvarla(v, h)).replace('.', ','); }
  function kg(v) { return String(Math.round(v)); }

  document.querySelectorAll('form[data-onay]').forEach(function (f) {
    f.addEventListener('submit', function (e) { if (!window.confirm(f.getAttribute('data-onay'))) e.preventDefault(); });
  });

  var form = document.getElementById('sfhForm');
  if (!form) return;
  var kurInput = form.querySelector('[data-sfh="kur"]');
  var dovKodu = (function () {
    var b = document.querySelector('[data-oz="tutar"]');
    var m = b ? b.textContent.trim().split(' ') : [];
    return m.length > 1 ? m[m.length - 1] : '';
  })();

  function satirlar() { return Array.prototype.slice.call(form.querySelectorAll('tr[data-satir]')); }
  function maliyetler() { return Array.prototype.slice.call(form.querySelectorAll('tr[data-maliyet]')); }
  function q(tr, k) { return tr.querySelector('[data-sfh="' + k + '"]'); }

  function satirNet(tr) {
    var safi = parseFloat(tr.getAttribute('data-safi')) || 0;
    var f = sayi(q(tr, 'fire').value);
    return safi - (f && f > 0 ? f : 0);
  }
  function maliyetMiktar(tr) {
    var i = q(tr, 'mmiktar');
    if (i) { var v = sayi(i.value); return v && v > 0 ? v : 0; }
    var s = q(tr, 'mmiktar_metin');
    return s ? (parseFloat(s.getAttribute('data-deger')) || 0) : 0;
  }

  // Bir alan değişince karşılığını güncelle (fiyat ↔ tutar), sonra toplamları.
  function satirGuncelle(tr, kaynak) {
    var net = satirNet(tr);
    var netH = q(tr, 'net');
    if (netH) netH.textContent = kg(net);
    var fiyat = q(tr, 'fiyat'), tutar = q(tr, 'tutar'), elle = q(tr, 'tutar_elle');
    if (kaynak === 'tutar') elle.value = '1';
    if (kaynak === 'fiyat') elle.value = '0';
    if (elle.value === '1') {
      var t = sayi(tutar.value);
      fiyat.value = t == null || isNaN(t) ? '' : giris(net > 0 ? t / net : 0, 4);
    } else {
      var p = sayi(fiyat.value);
      tutar.value = p == null || isNaN(p) ? '' : giris(net * p, 2);
    }
  }
  function maliyetGuncelle(tr, kaynak) {
    var m = maliyetMiktar(tr);
    var fiyat = q(tr, 'mfiyat'), tutar = q(tr, 'mtutar'), elle = q(tr, 'mtutar_elle');
    if (kaynak === 'mtutar') elle.value = '1';
    if (kaynak === 'mfiyat') elle.value = '0';
    if (elle.value === '1') {
      var t = sayi(tutar.value);
      fiyat.value = t == null || isNaN(t) ? '' : giris(m > 0 ? t / m : 0, 4);
    } else {
      var p = sayi(fiyat.value);
      tutar.value = p == null || isNaN(p) ? '' : giris(m * p, 2);
    }
  }

  function yaz(k, metin) {
    form.ownerDocument.querySelectorAll('[data-oz="' + k + '"]').forEach(function (el) { el.textContent = metin; });
  }

  function toplamlar() {
    var kur = sayi(kurInput ? kurInput.value : '');
    var kurVar = kur != null && !isNaN(kur) && kur > 0;
    var safiT = 0, netT = 0, fireT = 0, tutarT = 0, urunSafi = {};
    satirlar().forEach(function (tr) {
      var safi = parseFloat(tr.getAttribute('data-safi')) || 0;
      var net = satirNet(tr);
      var t = sayi(q(tr, 'tutar').value);
      safiT += safi; netT += net; fireT += safi - net;
      tutarT += t && !isNaN(t) ? t : 0;
      var u = tr.getAttribute('data-stok');
      urunSafi[u] = (urunSafi[u] || 0) + safi;
    });
    var grup = { A: 0, B: 0, C: 0, D: 0, E: 0 }, A = {}, B = {}, C = {};
    maliyetler().forEach(function (tr) {
      var g = tr.getAttribute('data-grup'), u = tr.getAttribute('data-urun');
      var t = sayi(q(tr, 'mtutar').value);
      t = t && !isNaN(t) ? t : 0;
      grup[g] = (grup[g] || 0) + t;
      if (g === 'A') A[u] = (A[u] || 0) + t;
      else if (g === 'B') { var k = u + '|' + tr.getAttribute('data-tanim'); B[k] = (B[k] || 0) + t; }
      else if (g === 'C') C[u] = (C[u] || 0) + t;
    });
    var maliyet = grup.A + grup.B + grup.C + grup.D + grup.E;
    var dKg = safiT > 0 ? grup.D / safiT : 0;
    satirlar().forEach(function (tr) {
      var u = tr.getAttribute('data-stok'), sf = parseFloat(tr.getAttribute('data-safi')) || 0;
      var tl = (urunSafi[u] > 0 ? (A[u] || 0) / urunSafi[u] : 0) + (sf > 0 ? ((B[u + '|' + tr.getAttribute('data-amb')] || 0) + (C[u] || 0)) / sf : 0) + dKg;
      var h = q(tr, 'kg_maliyet');
      if (h) h.textContent = kurVar ? ondalik(yuvarla(tl / kur, 4)) : '';
      var h2 = q(tr, 'kg_maliyet_tl');
      if (h2) h2.textContent = ondalik(yuvarla(tl, 4));
      var h3 = q(tr, 'satir_maliyet');
      if (h3) h3.textContent = para(yuvarla(yuvarla(tl, 4) * sf, 2));
    });
    // İhracat ve Maliyet (v710): K/Z KDV dahil — Tutar (TL) = tutar × kur + KDV (oran form[data-kdv]; yeni taslakta boş → KDV yok)
    var kdvOran = parseFloat(form.getAttribute('data-kdv'));
    var kdv = kurVar && !isNaN(kdvOran) ? yuvarla(tutarT * kdvOran / 100, 2) : null;
    var satisTl = kurVar ? tutarT * kur + (kdv || 0) : null;
    var kar = satisTl == null ? null : satisTl - maliyet;
    yaz('net', kg(netT) + ' kg'); yaz('net2', kg(netT)); yaz('fire', kg(fireT)); yaz('fire2', kg(fireT));
    yaz('tutar', para(tutarT) + (dovKodu ? ' ' + dovKodu : '')); yaz('tutar2', para(tutarT));
    if (kdv != null) yaz('kdv', para(kdv));
    yaz('satis_tl', satisTl == null ? 'kur yok' : para(satisTl));
    yaz('maliyet', para(maliyet));
    yaz('kar', kar == null ? '—' : para(kar) + (satisTl ? ' (%' + ondalik(yuvarla(kar / satisTl * 100, 2), 2) + ')' : ''));
    yaz('kg_maliyet', (safiT > 0 ? ondalik(yuvarla(maliyet / safiT, 4)) : '—') + ' TL');
    yaz('kg_satis_tl', (satisTl != null && netT > 0 ? ondalik(yuvarla(satisTl / netT, 4)) : '—') + ' TL');
    ['A', 'B', 'C', 'D', 'E'].forEach(function (g) { yaz('grup_' + g, para(grup[g])); });
  }

  form.addEventListener('input', function (e) {
    var el = e.target, k = el.getAttribute && el.getAttribute('data-sfh');
    if (!k) return;
    var tr = el.closest('tr');
    if (tr && tr.hasAttribute('data-satir') && (k === 'fire' || k === 'fiyat' || k === 'tutar')) satirGuncelle(tr, k);
    else if (tr && tr.hasAttribute('data-maliyet') && (k === 'mmiktar' || k === 'mfiyat' || k === 'mtutar')) maliyetGuncelle(tr, k);
    toplamlar();
  });
})();
