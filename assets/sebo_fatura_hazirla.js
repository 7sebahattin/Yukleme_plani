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
    // İhracat ve Maliyet: K/Z KDV dahil — Tutar (TL) = tutar × kur + KDV (oran form[data-kdv]; sunucu im_taslak_toplam() ile aynı)
    var kdvOran = parseFloat(form.getAttribute('data-kdv'));
    var kdv = kurVar && !isNaN(kdvOran) ? yuvarla(tutarT * kdvOran / 100, 2) : null;
    var satisTl = kurVar ? yuvarla(yuvarla(tutarT * kur, 2) + (kdv || 0), 2) : null;
    var kar = satisTl == null ? null : yuvarla(satisTl - maliyet, 2);
    yaz('net', kg(netT) + ' kg'); yaz('net2', kg(netT)); yaz('fire', kg(fireT)); yaz('fire2', kg(fireT));
    yaz('tutar', para(tutarT) + (dovKodu ? ' ' + dovKodu : '')); yaz('tutar2', para(tutarT));
    yaz('kdv', kdv == null ? '—' : para(kdv));
    yaz('satis_tl', satisTl == null ? 'kur yok' : para(satisTl));
    yaz('maliyet', para(maliyet));
    yaz('kar', kar == null ? '—' : para(kar) + (satisTl ? ' (%' + ondalik(yuvarla(kar / satisTl * 100, 2), 2) + ')' : ''));
    yaz('kg_maliyet', (safiT > 0 ? ondalik(yuvarla(maliyet / safiT, 4)) : '—') + ' TL');
    yaz('kg_satis_tl', (satisTl != null && netT > 0 ? ondalik(yuvarla(satisTl / netT, 4)) : '—') + ' TL');
    ['A', 'B', 'C', 'D', 'E'].forEach(function (g) { yaz('grup_' + g, para(grup[g])); });
  }

  // A1.5: Fiyatı bulunamayan maliyet satırına fiyat yazılınca işareti ve üst uyarıyı anında güncelle.
  function eksikFiyatGuncelle(tr) {
    if (!tr || tr.getAttribute('data-eksik-fiyat') !== '1') return;
    var mf = q(tr, 'mfiyat');
    var v = mf ? sayi(mf.value) : null;
    if (v == null || isNaN(v) || v <= 0) return;
    tr.removeAttribute('data-eksik-fiyat');
    tr.classList.remove('im-eksik-satir');
    var u = tr.querySelector('[data-sfh="fiyat_uyari"]');
    if (u) u.remove();
    var kalanlar = form.querySelectorAll('tr[data-eksik-fiyat="1"]');
    var uyari = form.querySelector('[data-sfh-eksik-uyari]');
    var rozet = form.querySelector('[data-sfh-eksik-rozet]');
    if (kalanlar.length === 0) {
      if (uyari) uyari.hidden = true;
      if (rozet) rozet.hidden = true;
    } else if (uyari) {
      var a = uyari.querySelector('[data-sfh-eksik-git]');
      var metin = '⚠ ' + kalanlar.length + ' maliyet kaleminin fiyatı bulunamadı (0 yazıldı); kontrol edin.';
      if (a) {
        if (kalanlar[0].id) a.setAttribute('href', '#' + kalanlar[0].id);
        a.textContent = metin;
      } else {
        uyari.textContent = metin;
      }
    }
  }

  // Üstteki eksik fiyat uyarısı ilk eksik satıra götürür ve kapalı grubu açar.
  form.addEventListener('click', function (e) {
    var a = e.target && e.target.closest ? e.target.closest('[data-sfh-eksik-git]') : null;
    if (!a) return;
    var hedefId = (a.getAttribute('href') || '').replace(/^#/, '');
    var tr = hedefId ? document.getElementById(hedefId) : form.querySelector('tr[data-eksik-fiyat="1"]');
    if (!tr) return;
    e.preventDefault();
    var det = tr.closest('details');
    if (det && !det.open) det.open = true;
    tr.scrollIntoView({ behavior: 'smooth', block: 'center' });
    var mf = q(tr, 'mfiyat');
    if (mf && !mf.disabled) mf.focus();
  });

  form.addEventListener('input', function (e) {
    var el = e.target, k = el.getAttribute && el.getAttribute('data-sfh');
    if (!k) return;
    var tr = el.closest('tr');
    if (tr && tr.hasAttribute('data-satir') && (k === 'fire' || k === 'fiyat' || k === 'tutar')) satirGuncelle(tr, k);
    else if (tr && tr.hasAttribute('data-maliyet') && (k === 'mmiktar' || k === 'mfiyat' || k === 'mtutar')) {
      maliyetGuncelle(tr, k);
      eksikFiyatGuncelle(tr);
    }
    toplamlar();
  });

  // A1.4 (K2): "1.250" gibi tek noktalı belirsiz sayılarda kaydetmeden önce <dialog> ile sor;
  // birden çok nokta ("1.234.567") tek anlamlıdır, sormadan noktasız yazılır.
  var ALAN_ADLARI = { kur: 'Kur', fire: 'Fire', fiyat: 'Fiyat', tutar: 'Tutar', mmiktar: 'Miktar', mfiyat: 'Fiyat', mtutar: 'Tutar' };
  function alanEtiketi(el) {
    var k = el.getAttribute('data-sfh') || '';
    var etiket = ALAN_ADLARI[k] || k;
    if (k === 'kur') return etiket;
    var tr = el.closest('tr');
    if (!tr) return etiket;
    if (tr.hasAttribute('data-satir')) {
      var h = tr.querySelectorAll('td');
      var sNo = h[0] ? h[0].textContent.trim() : '';
      var urun = h[1] ? h[1].textContent.trim() : '';
      return 'Satır ' + sNo + (urun ? ' · ' + urun : '') + ' — ' + etiket;
    }
    if (tr.hasAttribute('data-maliyet')) {
      var grup = tr.getAttribute('data-grup') || '';
      var td0 = tr.querySelector('td');
      var kalem = td0 ? td0.textContent.trim().replace(/\s+/g, ' ') : '';
      return (grup ? grup + ' · ' : '') + kalem + ' — ' + etiket;
    }
    return etiket;
  }

  var belirsizDialog = null;
  function dialogHazirla() {
    if (belirsizDialog) return belirsizDialog;
    var d = document.createElement('dialog');
    d.className = 'pm-dialog im-belirsiz-dialog';
    d.setAttribute('aria-labelledby', 'imBelirsizBaslik');
    d.innerHTML = '<div class="pm-header"><h2 class="pm-title" id="imBelirsizBaslik">Sayı yazımını doğrulayın</h2>'
      + '<button type="button" class="pm-close" data-belirsiz-vazgec aria-label="Kapat">✕</button></div>'
      + '<div class="pm-body"><p class="muted" style="margin:0">Nokta binlik ayıracı mı, ondalık mı? Her satır için doğru değeri seçin; hepsi seçilince kayıt yapılır.</p>'
      + '<ul class="im-belirsiz-liste" data-belirsiz-liste></ul></div>'
      + '<div class="pm-footer"><button type="button" class="btn" data-belirsiz-vazgec>Vazgeç</button></div>';
    document.body.appendChild(d);
    belirsizDialog = d;
    return d;
  }

  var gonderOnayli = false;
  form.addEventListener('submit', function (e) {
    if (gonderOnayli) return;
    var kutular = form.querySelectorAll('[data-sfh="kur"], [data-sfh="fire"], [data-sfh="fiyat"], [data-sfh="tutar"], [data-sfh="mmiktar"], [data-sfh="mfiyat"], [data-sfh="mtutar"]');
    var belirsizler = [];
    kutular.forEach(function (el) {
      if (el.disabled) return;
      var ham = String(el.value || '');
      var temiz = ham.replace(/[\s\u00A0]/g, '');
      if (temiz === '' || temiz.indexOf(',') !== -1) return;
      if (/^\d{1,3}(\.\d{3}){2,}$/.test(temiz)) {
        var duz = temiz.replace(/\./g, '').replace(/^0+(?=\d)/, '');
        el.value = duz;
        el.dispatchEvent(new Event('input', { bubbles: true }));
        return;
      }
      if (/^\d{1,3}\.\d{3}$/.test(temiz)) {
        var binlik = temiz.replace('.', '').replace(/^0+(?=\d)/, '');
        var ondalik = temiz.replace('.', ',').replace(/0+$/, '').replace(/,$/, '') || '0';
        if (binlik === ondalik) {
          el.value = ondalik;
          el.dispatchEvent(new Event('input', { bubbles: true }));
          return;
        }
        belirsizler.push({ el: el, orig: ham, temiz: temiz, ad: alanEtiketi(el), binlik: binlik, ondalik: ondalik, secildi: false });
      }
    });
    if (belirsizler.length === 0) return;
    e.preventDefault();

    var d = dialogHazirla();
    var liste = d.querySelector('[data-belirsiz-liste]');
    liste.innerHTML = '';

    function vazgec() {
      belirsizler.forEach(function (it) {
        if (it.secildi) {
          it.el.value = it.orig;
          it.el.dispatchEvent(new Event('input', { bubbles: true }));
        }
      });
      if (d.open) d.close();
      if (belirsizler[0] && belirsizler[0].el) belirsizler[0].el.focus();
    }

    belirsizler.forEach(function (it, idx) {
      var li = document.createElement('li');
      li.className = 'im-belirsiz-satir';
      var bilgi = document.createElement('div');
      bilgi.className = 'im-belirsiz-bilgi';
      var baslik = document.createElement('strong');
      baslik.textContent = it.ad;
      var alt = document.createElement('span');
      alt.textContent = 'Yazılan: "' + it.temiz + '"';
      bilgi.appendChild(baslik);
      bilgi.appendChild(alt);
      var secim = document.createElement('div');
      secim.className = 'im-belirsiz-secim';
      [it.binlik, it.ondalik].forEach(function (deger) {
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'btn btn-sm';
        btn.textContent = deger;
        btn.addEventListener('click', function () {
          it.secildi = true;
          it.el.value = deger;
          it.el.dispatchEvent(new Event('input', { bubbles: true }));
          secim.querySelectorAll('button').forEach(function (b) {
            b.classList.toggle('btn-primary', b === btn);
            b.setAttribute('aria-pressed', b === btn ? 'true' : 'false');
          });
          var siradaki = belirsizler.findIndex(function (x) { return !x.secildi; });
          if (siradaki === -1) {
            gonderOnayli = true;
            if (d.open) d.close();
            form.submit();
          } else {
            var sonrakiSatir = liste.children[siradaki];
            var ilkBtn = sonrakiSatir && sonrakiSatir.querySelector('button');
            if (ilkBtn) ilkBtn.focus();
          }
        });
        secim.appendChild(btn);
      });
      li.appendChild(bilgi);
      li.appendChild(secim);
      liste.appendChild(li);
    });

    d.querySelectorAll('[data-belirsiz-vazgec]').forEach(function (b) { b.onclick = vazgec; });
    d.oncancel = function (ev) { ev.preventDefault(); vazgec(); };
    if (typeof d.showModal === 'function') d.showModal();
    else d.setAttribute('open', '');
    var ilk = liste.querySelector('button');
    if (ilk) ilk.focus();
  });
})();
