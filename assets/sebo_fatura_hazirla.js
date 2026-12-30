/* sebo_fatura_hazirla.js — İhracat ve Maliyet taslak editörü (ihracat_maliyet.php?taslak=; eski adı SEBO Fatura Hazırlama): canlı hesap (sunucu kuralının aynası, config/sebo_fatura_hazirla_core.php).
 * Satır: net = safi − fire; fiyat yazılırsa tutar = net × fiyat; tutar yazılırsa (tutar_elle=1) fiyat = tutar ÷ net.
 * Maliyet: aynı kural (miktar × fiyat), A ve D grubunda miktar da değişebilir.
 * Maliyet kutuları Maliyetler penceresindedir (<dialog id="immDialog"> formun içinde); fiyatı boş kalem "girilmemiş" sayılır, 0 bilerek girilmiştir.
 * Kg başı maliyet (SEBO MALIYET_FIYAT): (A(ürün) + E(ürün)) ÷ ürün safi + (B(ürün, satırın ambalajı) + C(satırın palet tanımları)) ÷ satır safi + D ÷ toplam safi; döviz = TL ÷ kur.
 * Kaydedilen değerleri sunucu yeniden hesaplar; burası yalnız gösterimdir. Onaylı işlem formlarını (form[data-onay]) assets/ihracat_maliyet.js sorar. */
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
  function dort(v) { return v.toLocaleString('tr-TR', { minimumFractionDigits: 4, maximumFractionDigits: 4 }); }
  function giris(v, h) { return String(yuvarla(v, h)).replace('.', ','); }
  function kg(v) { return String(Math.round(v)); }

  var form = document.getElementById('sfhForm');
  if (!form) return;
  var kurInput = form.querySelector('[data-sfh="kur"]');
  var dovSelect = form.querySelector('select[data-sfh="doviz"]');
  var dovKodu = (function () {
    if (dovSelect && dovSelect.value) {
      var opt = dovSelect.options[dovSelect.selectedIndex];
      return opt ? (opt.getAttribute('data-kod') || opt.textContent || '').trim() : '';
    }
    var b = document.querySelector('[data-oz="tutar"]');
    var m = b ? b.textContent.trim().split(' ') : [];
    return m.length > 1 ? m[m.length - 1] : '';
  })();
  function dovizGuncelle(kurAyarla) {
    if (!dovSelect) return;
    var opt = dovSelect.value ? dovSelect.options[dovSelect.selectedIndex] : null;
    dovKodu = opt ? (opt.getAttribute('data-kod') || opt.textContent || '').trim() : '';
    form.querySelectorAll('[data-sfh-doviz-etiket]').forEach(function (el) { el.textContent = dovKodu; });
    if (kurAyarla && kurInput) {
      if (dovKodu === 'TL') kurInput.value = '1';
      else if (dovKodu !== '') {
        var kv = sayi(kurInput.value);
        if (kv != null && !isNaN(kv) && Math.abs(kv - 1) < 1e-9) kurInput.value = '';
      }
    }
    toplamlar();
  }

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
    tr.setAttribute('data-miktar', String(m));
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
  function yazHtml(k, html) {
    form.ownerDocument.querySelectorAll('[data-oz="' + k + '"]').forEach(function (el) { el.innerHTML = html; });
  }

  // Fiyatı girilmemiş kalemi olan gruplar (im_satir_eksik_gruplar() ile aynı: A ve E ürüne, B ürün + ambalaja, C satırın palet tanımlarına, D bütün satırlara)
  function eksikGruplar(liste) {
    var o = { A: {}, B: {}, C: {}, D: false, E: {} };
    liste.forEach(function (tr) {
      if (tr.getAttribute('data-eksik-fiyat') !== '1') return;
      var g = tr.getAttribute('data-grup'), u = tr.getAttribute('data-urun');
      if (g === 'A' || g === 'E') o[g][u] = true;
      else if (g === 'C') (o.C[u] = o.C[u] || []).push(tr);
      else if (g === 'B') o.B[u + '|' + tr.getAttribute('data-tanim')] = true;
      else if (g === 'D') o.D = true;
    });
    return o;
  }

  // Satırın palet tanımları (tr[data-palet]="12|13"); öznitelik yoksa bağ bilinmiyor, ürünün bütün palet kalemleri sayılır
  function paletSatirinda(tr, tanim) {
    var p = tr.getAttribute('data-palet');
    return p == null || p.split('|').indexOf(String(tanim)) !== -1;
  }
  // Çok yüklemeli fatura: aynı ürün + ambalaj / palet tanımı başka yüklemenin satırında da varsa kalem ortaktır (sunucu sfh_satir_kg() ile aynı kural)
  function ortakSafi(tr, paylasir) {
    var u = tr.getAttribute('data-stok'), yk = tr.getAttribute('data-yk');
    return satirlar().reduce(function (n, d) {
      return d !== tr && d.getAttribute('data-stok') === u && d.getAttribute('data-yk') !== yk && paylasir(d) ? n + (parseFloat(d.getAttribute('data-safi')) || 0) : n;
    }, 0);
  }
  // Yazılan sayı; kutu yoksa formun data-* değeri (ek alan tablosu kurulmamış)
  function kutuSayi(ad) {
    var el = form.querySelector('[data-sfh="' + ad + '"]');
    var v = el ? sayi(el.value) : parseFloat(form.getAttribute('data-' + ad));
    return v == null || isNaN(v) ? 0 : v;
  }

  function toplamlar() {
    var kur = sayi(kurInput ? kurInput.value : '');
    var kurVar = kur != null && !isNaN(kur) && kur > 0;
    var safiT = 0, netT = 0, fireT = 0, tutarT = 0, eksikSatis = 0, urunSafi = {};
    satirlar().forEach(function (tr) {
      var safi = parseFloat(tr.getAttribute('data-safi')) || 0;
      var net = satirNet(tr);
      var fEl = q(tr, 'fiyat'), tEl = q(tr, 'tutar');
      var fBos = !fEl || fEl.value.trim() === '';
      var tBos = !tEl || tEl.value.trim() === '';
      if (fBos && tBos) eksikSatis++;
      var t = tEl ? sayi(tEl.value) : null;
      safiT += safi; netT += net; fireT += safi - net;
      tutarT += t && !isNaN(t) ? t : 0;
      var u = tr.getAttribute('data-stok');
      urunSafi[u] = (urunSafi[u] || 0) + safi;
    });
    var malListe = maliyetler();
    var grup = { A: 0, B: 0, C: 0, D: 0, E: 0 }, grupMiktar = { A: 0, B: 0, C: 0, D: 0, E: 0 }, A = {}, B = {}, C = {}, E = {};
    malListe.forEach(function (tr) {
      var g = tr.getAttribute('data-grup'), u = tr.getAttribute('data-urun');
      var t = sayi(q(tr, 'mtutar').value);
      t = t && !isNaN(t) ? t : 0;
      grup[g] = (grup[g] || 0) + t;
      grupMiktar[g] = (grupMiktar[g] || 0) + (maliyetMiktar(tr) || 0);
      if (g === 'A') A[u] = (A[u] || 0) + t;
      else if (g === 'B') { var k = u + '|' + tr.getAttribute('data-tanim'); B[k] = (B[k] || 0) + t; }
      else if (g === 'C') (C[u] = C[u] || []).push([tr.getAttribute('data-tanim'), t]);
      else if (g === 'E') E[u] = (E[u] || 0) + t;
    });
    var maliyet = grup.A + grup.B + grup.C + grup.D + grup.E;
    var dKg = safiT > 0 ? grup.D / safiT : 0;
    var eksik = eksikGruplar(malListe);
    satirlar().forEach(function (tr) {
      var u = tr.getAttribute('data-stok'), sf = parseFloat(tr.getAttribute('data-safi')) || 0, ua = u + '|' + tr.getAttribute('data-amb');
      var kgA = urunSafi[u] > 0 ? (A[u] || 0) / urunSafi[u] : 0;
      var amb = tr.getAttribute('data-amb');
      var kgB = sf > 0 ? (B[u + '|' + amb] || 0) / (sf + ortakSafi(tr, function (d) { return d.getAttribute('data-amb') === amb; })) : 0;
      var kgC = sf > 0 ? (C[u] || []).reduce(function (n, x) { return n + (paletSatirinda(tr, x[0]) ? x[1] / (sf + ortakSafi(tr, function (d) { return paletSatirinda(d, x[0]); })) : 0); }, 0) : 0;
      var kgE = urunSafi[u] > 0 ? (E[u] || 0) / urunSafi[u] : 0;
      var tl = kgA + kgB + kgC + dKg + kgE;
      var h = q(tr, 'kg_maliyet');
      if (h) h.textContent = kurVar ? ondalik(yuvarla(tl / kur, 4)) : '';
      var h2 = q(tr, 'kg_maliyet_tl');
      if (h2) h2.textContent = ondalik(yuvarla(tl, 4));
      // Satır maliyeti + satır K/Z (KDV satıra dağılmaz; im_satir_dagilim() ile aynı) ve şeridin okuduğu data-im-* değerleri
      var satirMal = yuvarla(yuvarla(tl, 4) * sf, 2);
      var tEl = q(tr, 'tutar'), tut = tEl ? sayi(tEl.value) : null;
      var tutVar = tut != null && !isNaN(tut);
      var kz = kurVar && tutVar ? yuvarla(yuvarla(tut * kur, 2) - satirMal, 2) : null;
      var kzMetin = kz != null ? para(kz) : (tutVar ? 'kur yok' : 'fiyat yok');
      var kzEl = q(tr, 'satir_kz');
      if (kzEl) {
        var ic = document.createElement('span');
        ic.className = kz == null ? 'sebo-rozet sebo-gecikmeli' : (kz < 0 ? 'im-eksi' : 'im-arti');
        ic.textContent = kzMetin;
        kzEl.replaceChildren(ic);
      }
      var veri = { a: ondalik(yuvarla(kgA, 4)), b: ondalik(yuvarla(kgB, 4)), c: ondalik(yuvarla(kgC, 4)), d: ondalik(yuvarla(dKg, 4)), e: ondalik(yuvarla(kgE, 4)), fiyat: ondalik(yuvarla(tl, 4)), maliyet: para(satirMal), kz: kzMetin };
      Object.keys(veri).forEach(function (k) { tr.setAttribute('data-im-' + k, veri[k]); });
      tr.setAttribute('data-im-eksik', [eksik.A[u] ? 'a' : '', eksik.B[ua] ? 'b' : '', (eksik.C[u] || []).some(function (x) { return paletSatirinda(tr, x.getAttribute('data-tanim')); }) ? 'c' : '', eksik.D ? 'd' : '', eksik.E[u] ? 'e' : ''].filter(Boolean).join(' '));
    });
    document.dispatchEvent(new CustomEvent('im:dagilim'));
    // İhracat ve Maliyet: K/Z KDV dahil — Tutar (TL) = tutar × kur + KDV (oran KDV % kutusundan; sunucu im_taslak_toplam() ile aynı)
    var kdvOran = kutuSayi('kdv');
    var kdv = kurVar ? yuvarla(tutarT * kdvOran / 100, 2) : null;
    var satisTl = kurVar ? yuvarla(yuvarla(tutarT * kur, 2) + (kdv || 0), 2) : null;
    var kzDurum = !kurVar ? 'kur_yok' : (eksikSatis > 0 ? 'fiyat_yok' : (malListe.length === 0 ? 'maliyet_yok' : 'var'));
    var kar = kzDurum === 'var' ? yuvarla(satisTl - maliyet, 2) : null;
    yaz('net', kg(netT)); yaz('net2', kg(netT)); yaz('fire', kg(fireT)); yaz('fire2', kg(fireT));
    yaz('tutar', para(tutarT) + (dovKodu ? ' ' + dovKodu : '')); yaz('tutar2', para(tutarT));
    yaz('net_tutar', para(tutarT - kutuSayi('masraf')) + (dovKodu ? ' ' + dovKodu : ''));
    yaz('kdv', kdv == null ? '—' : para(kdv));
    yaz('satis_tl', satisTl == null ? 'kur yok' : para(satisTl));
    yaz('maliyet', para(maliyet));
    if (kzDurum === 'kur_yok') {
      yazHtml('kar', '<span class="sebo-rozet sebo-gecikmeli" title="Kur girilmemiş">kur yok</span>');
    } else if (kzDurum === 'fiyat_yok') {
      yazHtml('kar', '<span class="sebo-rozet sebo-gecikmeli" title="Satış fiyatı boş satır var">fiyat yok</span>');
    } else if (kzDurum === 'maliyet_yok') {
      yazHtml('kar', '<span class="sebo-rozet sebo-gecikmeli" title="Maliyeti girilmemiş">maliyet yok</span>');
    } else {
      yazHtml('kar', '<span class="' + (kar < 0 ? 'im-eksi' : 'im-arti') + '">' + para(kar) + '</span>');
    }
    yaz('kg_maliyet', (safiT > 0 ? ondalik(yuvarla(maliyet / safiT, 4)) : '—') + ' TL');
    yaz('kg_satis_tl', (satisTl != null && netT > 0 ? ondalik(yuvarla(satisTl / netT, 4)) : '—') + ' TL');
    ['A', 'B', 'C', 'D', 'E'].forEach(function (g) {
      yaz('grup_' + g, para(grup[g]));
      yaz('grupm_' + g, ondalik(yuvarla(grupMiktar[g], 4)));
      yaz('grupo_' + g, dort(grupMiktar[g] > 0 ? grup[g] / grupMiktar[g] : 0));   // Ort. fiyat = tutar toplamı ÷ miktar toplamı
    });
  }

  // A3.2: Kaydedilmemiş değişiklik uyarısı
  var degisti = form.getAttribute('data-sfh-kirli') === '1';
  var kaydediliyor = false;
  window.imKirli = function () { return degisti && !kaydediliyor; };   // fatura penceresi kapanmadan önce sorar (assets/ihracat-maliyet-fatura-pencere.js)
  function durumGuncelle() {
    form.ownerDocument.querySelectorAll('[data-sfh-durum]').forEach(function (el) {
      el.hidden = !degisti;
    });
  }
  function kirliIsaretle() {
    if (!degisti) {
      degisti = true;
      durumGuncelle();
    }
  }
  durumGuncelle();
  window.addEventListener('beforeunload', function (e) {
    if (!degisti || kaydediliyor) return;
    e.preventDefault();
    e.returnValue = '';
  });

  // A3.6: Açıklama canlı karakter sayacı (100 karakter SEBO sınırı)
  var aciklamaEl = form.querySelector('[data-sfh-aciklama]');
  function aciklamaGuncelle() {
    if (!aciklamaEl) return;
    var sinir = parseInt(aciklamaEl.getAttribute('data-sfh-sinir') || '100', 10) || 100;
    var len = Array.from(String(aciklamaEl.value || '')).length;
    var sayac = form.querySelector('[data-sfh-aciklama-sayac]');
    var uyari = form.querySelector('[data-sfh-aciklama-uyari]');
    if (sayac) {
      sayac.textContent = len + ' / ' + sinir;
      sayac.classList.toggle('im-sayac-asim', len > sinir);
    }
    if (uyari) uyari.hidden = len <= sinir;
  }
  if (aciklamaEl) {
    aciklamaEl.addEventListener('input', aciklamaGuncelle);
    aciklamaGuncelle();
  }

  // A3.3: F10 (SEBO alışkanlığı için F9 da) kaydet kısayolu + telefonda ekran klavyesi açılınca sabit şeridi gizle
  var kaydetBtn = document.querySelector('[data-sfh-kaydet]');
  document.addEventListener('keydown', function (e) {
    if ((e.key !== 'F10' && e.key !== 'F9') || e.ctrlKey || e.altKey || e.metaKey || e.shiftKey) return;
    if (!kaydetBtn || kaydetBtn.disabled) return;
    if (document.querySelector('dialog[open]:not(#immDialog):not(#imnDialog)')) return;   // Maliyetler ve Notlar formun parçası: orada da kaydeder
    e.preventDefault();
    if (typeof form.requestSubmit === 'function') form.requestSubmit();
    else form.dispatchEvent(new Event('submit', { cancelable: true }));
  });
  var taslakBar = document.getElementById('imTaslakBar');
  if (taslakBar && window.visualViewport) {
    window.visualViewport.addEventListener('resize', function () {
      var klavyeAcik = window.innerWidth < 768 && window.visualViewport.height < window.innerHeight - 120;
      taslakBar.classList.toggle('im-klavye-acik', klavyeAcik);
    });
  }

  // Maliyetler penceresi: fiyatı boş kalem sayısı, son fiyat önerileri ve Fark sütunu yazdıkça güncellenir (config/ihracat_maliyet_pencere.php ile aynı metinler)
  function eksikMi(tr) { var mf = q(tr, 'mfiyat'); return !!mf && mf.value.trim() === ''; }
  function farkYaz(tr) {
    var el = q(tr, 'mfark'), mf = q(tr, 'mfiyat');
    if (!el || !mf) return;
    var v = sayi(mf.value), hes = parseFloat(tr.getAttribute('data-hes')), metin = '', farkli = v == null;
    if (el.getAttribute('data-ilk') == null) el.setAttribute('data-ilk', el.textContent);
    if (v != null && !isNaN(v)) {
      if (hes > 0) {
        farkli = Math.abs(v - hes) >= 0.00005;
        metin = farkli ? (v > hes ? '+' : '−') + ondalik(yuvarla(Math.abs(v - hes), 4)) : 'aynı';
      } else {
        metin = mf.value.trim() === tr.getAttribute('data-fiyat') ? el.getAttribute('data-ilk') : 'elle';
      }
    }
    el.textContent = metin;
    el.classList.toggle('imm-ayni', metin === 'aynı');
    if (farkli) tr.setAttribute('data-fark', '1'); else tr.removeAttribute('data-fark');
  }
  function eksikFiyatGuncelle() {
    var kalan = [], son = 0;
    maliyetler().forEach(function (tr) {
      var eksik = eksikMi(tr);
      tr.classList.toggle('im-eksik-satir', eksik);
      if (!eksik) { tr.removeAttribute('data-eksik-fiyat'); return; }
      tr.setAttribute('data-eksik-fiyat', '1');
      kalan.push(tr);
      if (tr.querySelector('[data-sfh-son]')) son++;
    });
    form.querySelectorAll('[data-sfh-eksik-say]').forEach(function (el) { el.textContent = kalan.length + ' fiyat eksik'; el.hidden = !kalan.length; });
    form.querySelectorAll('[data-sfh-eksik-rozet], [data-sfh-eksik-uyari], [data-sfh-eksik-serit]').forEach(function (el) { el.hidden = !kalan.length; });
    form.querySelectorAll('[data-sfh-eksik-serit]').forEach(function (el) { el.setAttribute('data-son', String(son)); });
    form.querySelectorAll('[data-sfh-son-say]').forEach(function (el) { el.textContent = String(son); });
    form.querySelectorAll('[data-sfh-son-hepsi]').forEach(function (el) { el.hidden = !son; });
    form.querySelectorAll('[data-sfh-eksik-git]').forEach(function (a) {
      if (!kalan.length) return;
      a.setAttribute('href', '#' + kalan[0].id);
      a.textContent = '⚠ ' + kalan.length + ' maliyet kaleminin fiyatı girilmemiş.';
    });
  }
  function maliyetPenceresi(odak) { document.dispatchEvent(new CustomEvent('im:maliyet-ac', { detail: { odak: odak || null } })); }   // assets/ihracat_maliyet.js açar
  function sonFiyatYaz(btn) {
    var mf = q(btn.closest('tr'), 'mfiyat');
    if (!mf || mf.disabled) return null;
    mf.value = btn.getAttribute('data-sfh-son');
    mf.dispatchEvent(new Event('input', { bubbles: true }));
    return mf;
  }
  form.addEventListener('click', function (e) {
    var t = e.target && e.target.closest ? e.target : null;
    if (!t) return;
    var git = t.closest('[data-sfh-eksik-git]');
    if (git) {   // uyarı pencereyi ilk eksik kalemde açar
      e.preventDefault();
      var ilk = form.querySelector('tr[data-eksik-fiyat="1"]');
      maliyetPenceresi(ilk ? q(ilk, 'mfiyat') : null);
      return;
    }
    if (t.closest('[data-sfh-son-hepsi]')) {
      form.querySelectorAll('tr[data-eksik-fiyat="1"] [data-sfh-son]').forEach(sonFiyatYaz);
      return;
    }
    var son = t.closest('[data-sfh-son]');
    if (son) {
      var kutu = sonFiyatYaz(son);
      if (kutu && window.innerWidth >= 768) kutu.focus();   // telefonda klavye açılmasın
    }
  });
  // Pencerede Enter kaydetmez: ↓ gibi ekranda bir sonraki kalemin aynı kutusuna geçer, ↑ öncekine
  form.addEventListener('keydown', function (e) {
    var el = e.target;
    if (e.isComposing || e.ctrlKey || e.altKey || e.metaKey || ['Enter', 'ArrowDown', 'ArrowUp'].indexOf(e.key) === -1) return;
    if (!el || !el.matches || !el.matches('#immDialog input[data-sfh]')) return;
    e.preventDefault();
    var ust = function (x) { return x.getBoundingClientRect().top; };
    var kutular = Array.prototype.slice.call(form.querySelectorAll('#immDialog tr:not([hidden]) input[data-sfh="' + el.getAttribute('data-sfh') + '"]:not(:disabled)'));
    kutular.sort(function (a, b) { return ust(a) - ust(b); });
    var hedef = kutular[kutular.indexOf(el) + (e.key === 'ArrowUp' || (e.key === 'Enter' && e.shiftKey) ? -1 : 1)];
    if (!hedef) return;
    hedef.focus();
    hedef.select();
    hedef.closest('tr').scrollIntoView({ block: 'nearest' });
  });
  if (dovSelect && dovSelect.value) dovizGuncelle(false);
  if (degisti) { maliyetler().forEach(farkYaz); eksikFiyatGuncelle(); toplamlar(); }   // geri dönen yazılanlar

  form.addEventListener('change', function (e) {
    if (e.target && e.target.name) kirliIsaretle();
    if (dovSelect && e.target === dovSelect) dovizGuncelle(true);
  });

  form.addEventListener('input', function (e) {
    var el = e.target;
    if (el && el.name) kirliIsaretle();
    var k = el.getAttribute && el.getAttribute('data-sfh');
    if (!k || k === 'avans') return;
    var tr = el.closest('tr');
    if (tr && tr.hasAttribute('data-satir') && (k === 'fire' || k === 'fiyat' || k === 'tutar')) satirGuncelle(tr, k);
    else if (tr && tr.hasAttribute('data-maliyet') && (k === 'mmiktar' || k === 'mfiyat' || k === 'mtutar')) {
      maliyetGuncelle(tr, k);
      farkYaz(tr);
      eksikFiyatGuncelle();
    }
    toplamlar();
  });

  // A1.4 (K2): "1.250" gibi tek noktalı belirsiz sayılarda kaydetmeden önce <dialog> ile sor;
  // birden çok nokta ("1.234.567") tek anlamlıdır, sormadan noktasız yazılır.
  var ALAN_ADLARI = { kur: 'Kur', avans: 'Avans', masraf: 'Masraf', fire: 'Fire', fiyat: 'Fiyat', tutar: 'Tutar', mmiktar: 'Miktar', mfiyat: 'Fiyat', mtutar: 'Tutar' };
  function alanEtiketi(el) {
    var k = el.getAttribute('data-sfh') || '';
    var etiket = ALAN_ADLARI[k] || k;
    if (k === 'kur' || k === 'avans' || k === 'masraf') return etiket;
    var tr = el.closest('tr');
    if (!tr) return etiket;
    if (tr.hasAttribute('data-satir')) {
      var sNo = tr.getAttribute('data-no') || '';
      var uEl = tr.querySelector('.im-h-urun');
      var urun = uEl ? uEl.textContent.trim() : '';
      return 'Satır ' + sNo + (urun ? ' · ' + urun : '') + ' — ' + etiket;
    }
    if (tr.hasAttribute('data-maliyet')) {
      var grup = tr.getAttribute('data-grup') || '';
      var td0 = tr.querySelector('.imm-h-kalem b');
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
    if (gonderOnayli) {
      kaydediliyor = true;
      return;
    }
    var kutular = form.querySelectorAll('[data-sfh="kur"], [data-sfh="avans"], [data-sfh="masraf"], [data-sfh="fire"], [data-sfh="fiyat"], [data-sfh="tutar"], [data-sfh="mmiktar"], [data-sfh="mfiyat"], [data-sfh="mtutar"]');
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
    if (belirsizler.length === 0) {
      kaydediliyor = true;
      return;
    }
    e.preventDefault();

    var d = dialogHazirla();
    var liste = d.querySelector('[data-belirsiz-liste]');
    liste.innerHTML = '';

    function vazgec() {
      kaydediliyor = false;
      belirsizler.forEach(function (it) {
        if (it.secildi) {
          it.el.value = it.orig;
          it.el.dispatchEvent(new Event('input', { bubbles: true }));
        }
      });
      if (d.open) d.close();
      var ilkKutu = belirsizler[0] && belirsizler[0].el;
      if (!ilkKutu) return;
      if (ilkKutu.closest('#immDialog')) maliyetPenceresi(ilkKutu);
      else ilkKutu.focus();
    }

    belirsizler.forEach(function (it) {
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
            kaydediliyor = true;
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
