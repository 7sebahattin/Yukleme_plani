/* =========================================================
   assets/invoice.js — Invoice Hazırla (v647; invoice_hazirla.php)
   Şablon v5 (agronatural_invoice_sablon_v5.html) editör mantığı: collectState/applyState, Oto Hesap (parseNum/formatUSD),
   satır ekle/sil, logo/alt bilgi/kaşe/oto hesap anahtarları, beforeprint/afterprint (contenteditable geçici kaldırma),
   JSON kaydet/yükle — localStorage yerine veritabanına (invoice_kaydet.php) bağlandı.
   + Kayıtlı faturalar listesi (sil) + e-fatura PDF → önizleme → birleştirme (eşleşen kayıt/alıcı şablonu).
   ⚠ HTML alanlar applyState'te temizle() beyaz listesinden geçer (sunucu invoice_html_temizle aynası).
   ⚠ parseNum sunucu invoice_sayi_coz ile AYNA; birini değiştirirsen ötekini de değiştir.
   ========================================================= */
(function () {
  'use strict';

  var UC = 'invoice_kaydet.php';
  var LISTE = 'invoice_hazirla.php';
  var EF_KEY = 'asya_invoice_ef';
  var TASLAK_KEY = 'asya_invoice_taslak_v1';

  function $(id) { return document.getElementById(id); }
  function csrf() { var m = document.querySelector('meta[name="csrf-token"]'); return m ? m.getAttribute('content') || '' : ''; }
  function esc(s) {
    return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  }
  function post(fd) {
    return fetch(UC, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } })
      .then(function (r) {
        return r.json().catch(function () { return { ok: false, hata: 'Sunucu yanıtı okunamadı (' + r.status + ').' }; })
          .then(function (j) { j = j || {}; j._kod = r.status; return j; });
      })
      .catch(function () { return { ok: false, hata: 'Bağlantı hatası — internet bağlantınızı kontrol edin.', _kod: 0 }; });
  }

  /* ── HTML beyaz liste (sunucu invoice_html_temizle aynası) ── */
  var IZINLI = { BR: 1, B: 1, STRONG: 1, I: 1, EM: 1, U: 1, SPAN: 1, DIV: 1, P: 1, SUB: 1, SUP: 1 };
  var AT = { SCRIPT: 1, STYLE: 1, IFRAME: 1, OBJECT: 1, EMBED: 1, TEMPLATE: 1, SVG: 1, MATH: 1, NOSCRIPT: 1, TEXTAREA: 1, SELECT: 1,
    BUTTON: 1, INPUT: 1, IMG: 1, VIDEO: 1, AUDIO: 1, CANVAS: 1, LINK: 1, META: 1, HEAD: 1, TITLE: 1, FORM: 1 };
  var STIL = { 'font-size': 1, 'font-weight': 1, 'font-style': 1, 'text-decoration': 1, 'text-align': 1 };
  function stilTemizle(s) {
    var out = [];
    String(s || '').split(';').forEach(function (p) {
      var i = p.indexOf(':'); if (i < 0) return;
      var k = p.slice(0, i).trim().toLowerCase(), v = p.slice(i + 1).trim();
      if (!STIL[k] || !v || v.length > 40 || !/^[a-z0-9.,%\s-]+$/i.test(v) || /expression|url|javascript/i.test(v)) return;
      out.push(k + ': ' + v);
    });
    return out.length ? out.join('; ') + ';' : '';
  }
  function dugum(n, d) {
    var s = '';
    for (var c = n.firstChild; c; c = c.nextSibling) {
      if (c.nodeType === 3) { s += esc(c.nodeValue); continue; }
      if (c.nodeType !== 1) continue;
      var t = String(c.nodeName);          // HTML belgesinde nodeName zaten BÜYÜK (BR, SPAN…)
      if (AT[t]) continue;
      if (d > 12 || !IZINLI[t]) { s += dugum(c, d + 1); continue; }
      if (t === 'BR') { s += '<br>'; continue; }
      var st = stilTemizle(c.getAttribute('style'));
      var tl = t.toLowerCase();
      s += '<' + tl + (st ? ' style="' + esc(st) + '"' : '') + '>' + dugum(c, d + 1) + '</' + tl + '>';
    }
    return s;
  }
  function temizle(html) {
    if (html == null) return '';
    html = String(html);
    if (!/[<>&"']/.test(html)) return html;
    var doc = new DOMParser().parseFromString('<!doctype html><body>' + html + '</body>', 'text/html');
    return dugum(doc.body, 0);
  }
  function duz(html) {
    var d = document.createElement('div');
    d.innerHTML = temizle(String(html || '').replace(/<\s*br\s*\/?>/gi, ' '));
    return (d.textContent || '').replace(/ /g, ' ').replace(/\s+/g, ' ').trim();
  }
  function anahtar(s) {
    return String(s || '').toLocaleUpperCase('tr-TR')
      .replace(/İ/g, 'I').replace(/Ş/g, 'S').replace(/Ğ/g, 'G').replace(/Ü/g, 'U').replace(/Ö/g, 'O').replace(/Ç/g, 'C')
      .replace(/[^A-Z0-9]/g, '');
  }
  function benzer(a, b) {
    a = anahtar(a); b = anahtar(b);
    if (!a || !b) return false;
    if (a === b) return true;
    return Math.min(a.length, b.length) >= 8 && (a.indexOf(b) === 0 || b.indexOf(a) === 0);
  }

  /* ── Modal ───────────────────────────────────────────── */
  function modalAc(baslik, govdeHtml, dugmeler) {
    var ovl = $('invEfModal'); if (!ovl) return;
    $('invEfBaslik').textContent = baslik;
    $('invEfGovde').innerHTML = govdeHtml;
    var alt = $('invEfAlt'); alt.innerHTML = '';
    (dugmeler || []).forEach(function (d) {
      var b = document.createElement('button');
      b.type = 'button'; b.className = 'btn ' + (d.sinif || 'btn-secondary'); b.textContent = d.etiket;
      b.addEventListener('click', d.tik);
      alt.appendChild(b);
    });
    ovl.hidden = false;
    var ilk = alt.querySelector('.btn-primary') || alt.querySelector('button'); if (ilk) ilk.focus();
  }
  function modalKapat() { var ovl = $('invEfModal'); if (ovl) ovl.hidden = true; }
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && $('invEfModal') && !$('invEfModal').hidden) modalKapat(); });

  /* ── E-fatura: yükle → önizle ────────────────────────── */
  function efOnizleHtml(j) {
    var s = j.sonuc || {}, A = s.alanlar || {}, es = j.eslesme || {};
    var satir = function (et, v) { return v ? '<tr><th>' + esc(et) + '</th><td>' + esc(v) + '</td></tr>' : ''; };
    var h = '';
    if (es.mevcut) h += '<div class="inv-esles var">Bu fatura numarası zaten kayıtlı: <strong>#' + esc(es.mevcut.id) + ' · ' + esc(es.mevcut.invoice_number) + '</strong> (' + esc(es.mevcut.invoice_date || '') + ', ' + esc(es.mevcut.buyer_name || '') + ').</div>';
    if (es.sablon && (!es.mevcut || es.sablon.id !== es.mevcut.id)) {
      h += '<div class="inv-esles">Adres, e-posta, banka ve notlar ' + (es.sablon.neden === 'alici' ? 'aynı alıcının' : 'aynı ihracatçının') + ' son faturasından alınacak: <strong>' + esc(es.sablon.invoice_number || ('#' + es.sablon.id)) + '</strong> (' + esc(es.sablon.buyer_name || '') + ').</div>';
    } else if (!es.mevcut) {
      h += '<div class="inv-esles">Bu alıcıya ait kayıtlı fatura yok: alıcı adresi e-faturadan alınacak, kontrol edin.</div>';
    }
    h += '<table class="inv-onizle">' + satir('Fatura No', A.invoiceNumber) + satir('Fatura Tarihi', A.invoiceDate) + satir('Parti No', s.parti_no)
      + satir('Alıcı', A.buyerName) + satir('Teslim Şartı', A.deliveryTerms) + satir('HS Code', A.hsCode) + satir('IBAN (USD)', A.ibanUsd)
      + satir('Swift', A.swiftCode) + satir('Genel Toplam', A.grandTotal) + '</table>';
    if ((s.satirlar || []).length) {
      h += '<div style="overflow-x:auto"><table class="inv-onizle kalem"><thead><tr><th>No</th><th>Palet</th><th>Koli</th><th>Ürün</th><th>Brüt</th><th>Net</th><th>Fiyat</th><th>Tutar</th></tr></thead><tbody>';
      s.satirlar.forEach(function (r) {
        h += '<tr><td>' + esc(r.no) + '</td><td>' + esc(r.pallets || '') + '</td><td>' + esc(r.boxes || '') + '</td><td>' + esc(r.desc || '') + '</td><td>' + esc(r.gross || '')
          + '</td><td>' + esc(r.net || '') + '</td><td>' + esc(r.price || '') + '</td><td>' + esc(r.total || '') + '</td></tr>';
      });
      h += '</tbody></table></div>';
    }
    var u = (s.uyarilar || []).slice();
    u.push('Konteyner no e-faturada yer almaz; yeni faturada elle girin.');
    h += '<ul class="inv-uyarilar">' + u.map(function (x) { return '<li>' + esc(x) + '</li>'; }).join('') + '</ul>';
    return h;
  }

  function efDosyaBagla(onizle) {
    document.querySelectorAll('[data-inv-ef-dosya]').forEach(function (inp) {
      inp.addEventListener('change', function () {
        var f = inp.files && inp.files[0];
        inp.value = '';
        if (!f) return;
        if (f.size > 8 * 1024 * 1024) { alert('PDF en çok 8 MB olabilir.'); return; }
        var fd = new FormData();
        fd.append('islem', 'efatura_oku'); fd.append('csrf', csrf()); fd.append('pdf', f, f.name);
        modalAc('E-fatura okunuyor…', '<p>“' + esc(f.name) + '” okunuyor, lütfen bekleyin…</p>', []);
        post(fd).then(function (j) {
          if (!j.ok) { modalAc('E-fatura okunamadı', '<p>' + esc(j.hata || 'Bilinmeyen hata.') + '</p>', [{ etiket: 'Kapat', tik: modalKapat }]); return; }
          onizle(j);
        });
      });
    });
  }

  function efStash(j, secim, hedef) {
    try { sessionStorage.setItem(EF_KEY, JSON.stringify({ sonuc: j.sonuc, eslesme: j.eslesme, secim: secim })); } catch (e) { alert('Tarayıcı depolaması kullanılamıyor.'); return; }
    location.href = hedef;
  }

  /* ── LİSTE GÖRÜNÜMÜ ──────────────────────────────────── */
  function listeBaslat() {
    document.addEventListener('click', function (e) {
      var b = e.target.closest('[data-inv-sil]');
      if (!b) return;
      var id = b.getAttribute('data-inv-sil'), no = b.getAttribute('data-inv-no') || ('#' + id);
      if (!confirm('“' + no + '” numaralı fatura KALICI olarak silinsin mi?\n\nBu işlem geri alınamaz.')) return;
      var fd = new FormData(); fd.append('islem', 'sil'); fd.append('csrf', csrf()); fd.append('id', id);
      b.disabled = true;
      post(fd).then(function (j) {
        if (!j.ok) { b.disabled = false; alert(j.hata || 'Silinemedi.'); return; }
        document.querySelectorAll('[data-inv-satir="' + id + '"]').forEach(function (r) { r.remove(); });
      });
    });
    efDosyaBagla(function (j) {
      var es = j.eslesme || {}, d = [];
      d.push({ etiket: 'Yeni fatura olarak doldur', sinif: 'btn-primary', tik: function () { efStash(j, 'yeni', LISTE + '?yeni=1&ef=1'); } });
      if (es.mevcut) d.push({ etiket: 'Kayıtlı #' + es.mevcut.id + ' faturayı güncelle', tik: function () { efStash(j, 'mevcut', LISTE + '?id=' + es.mevcut.id + '&ef=1'); } });
      d.push({ etiket: 'Vazgeç', tik: modalKapat });
      modalAc('E-faturadan invoice', efOnizleHtml(j), d);
    });
  }

  /* ── EDİTÖR ──────────────────────────────────────────── */
  function editorBaslat(B) {
    var izin = B.izin || {};
    var curId = B.id || 0;
    var kopyaId = B.kopya || 0;
    var autoCalcEnabled = true, logoVisible = true, footerVisible = true, firma = '';
    var FIRMALAR = B.firmalar || {};
    var efDolduruldu = false, kaydediliyor = false, sonKaydedilen = '', baslangicState = null;
    var page = $('invoicePage');
    var yazabilir = function () { return curId > 0 ? !!izin.edit : !!izin.create; };

    // Yazdırma: atalar işaretlenir (CSS yalnız .inv-yol + #invoicePage basar)
    (function invYolIsaretle() {
      var el = page.parentElement;
      while (el && el !== document.body) { el.classList.add('inv-yol'); el = el.parentElement; }
    })();

    /* ---- şablon v5 mantığı ---- */
    function parseNum(str) {
      if (!str) return NaN;
      var cleaned = str.replace(/[^0-9.,-]/g, '').trim();
      if (!cleaned) return NaN;
      if (cleaned.indexOf('.') >= 0 && cleaned.indexOf(',') >= 0) {
        cleaned = cleaned.replace(/\./g, '').replace(',', '.');
      } else if (cleaned.indexOf(',') >= 0) {
        cleaned = cleaned.replace(',', '.');
      } else if (cleaned.indexOf('.') >= 0) {
        var parts = cleaned.split('.');
        if (parts.length > 1 && parts[parts.length - 1].length === 3) cleaned = cleaned.replace(/\./g, '');
      }
      return parseFloat(cleaned);
    }
    function paraSimge() {
      var t = ($('grandTotalField').innerText || '') + ' ' + ((document.querySelector('#goodsBody .col-total') || {}).innerText || '');
      return t.indexOf('€') >= 0 ? '€' : (t.indexOf('£') >= 0 ? '£' : '$');
    }
    function formatUSD(amount, simge) {
      if (isNaN(amount)) return (simge || '$') + '0,00';
      return (simge || '$') + amount.toLocaleString('tr-TR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }
    function recalculateTotals() {
      ozetGuncelle();
      if (!autoCalcEnabled) return;
      var simge = paraSimge();
      var grandTotal = 0;
      document.querySelectorAll('#goodsBody .goods-row').forEach(function (row) {
        var netText = (row.querySelector('.col-net') || {}).innerText || '';
        var priceText = (row.querySelector('.col-price') || {}).innerText || '';
        var totalCell = row.querySelector('.col-total');
        var netVal = parseNum(netText), priceVal = parseNum(priceText);
        if (!isNaN(netVal) && !isNaN(priceVal)) {
          var rowTotal = netVal * priceVal;
          grandTotal += rowTotal;
          if (document.activeElement !== totalCell) totalCell.innerText = formatUSD(rowTotal, simge);
        } else {
          var manualTotal = parseNum(totalCell ? totalCell.innerText : '');
          if (!isNaN(manualTotal)) grandTotal += manualTotal;
        }
      });
      var grandEl = $('grandTotalField');
      if (document.activeElement !== grandEl) grandEl.innerText = formatUSD(grandTotal, simge);
    }
    function silDugmesi() {
      var b = document.createElement('button');
      b.type = 'button'; b.className = 'row-delete-btn no-print'; b.title = 'Satırı Sil'; b.textContent = '×';
      b.setAttribute('contenteditable', 'false');
      return b;
    }
    function addGoodsRow(data, sessiz) {
      var tbody = $('goodsBody');
      var nextNo = tbody.querySelectorAll('.goods-row').length + 1;
      var v = function (k, vars) { return data ? temizle(data[k]) : vars; };
      var tr = document.createElement('tr');
      tr.className = 'goods-row';
      tr.innerHTML =
        '<td contenteditable="true" class="col-no">' + (data ? temizle(data.no) : nextNo) + '</td>' +
        '<td contenteditable="true" class="col-pallets">' + v('pallets', '') + '</td>' +
        '<td contenteditable="true" class="col-boxes">' + v('boxes', '') + '</td>' +
        '<td contenteditable="true" class="col-packing">' + v('packing', 'WOODEN<br>BOXES') + '</td>' +
        '<td contenteditable="true" class="col-desc">' + v('desc', '') + '</td>' +
        '<td contenteditable="true" class="col-gross">' + v('gross', '0 KG') + '</td>' +
        '<td contenteditable="true" class="col-net">' + v('net', '0 KG') + '</td>' +
        '<td contenteditable="true" class="col-price">' + v('price', '$0,00') + '</td>' +
        '<td contenteditable="true" class="col-total">' + v('total', '$0,00') + '</td>';
      tr.querySelector('.col-no').appendChild(silDugmesi());
      tbody.appendChild(tr);
      if (!sessiz) { recalculateTotals(); degisti(); }
    }
    function deleteGoodsRow(btn) {
      var tbody = $('goodsBody');
      if (tbody.querySelectorAll('.goods-row').length <= 1) { alert('En az 1 ürün satırı bulunmalıdır.'); return; }
      btn.closest('tr').remove();
      tbody.querySelectorAll('.goods-row').forEach(function (row, idx) {
        var noCell = row.querySelector('.col-no');
        var delBtn = noCell.querySelector('.row-delete-btn');
        if (noCell.childNodes[0] && noCell.childNodes[0].nodeType === 3) noCell.childNodes[0].textContent = String(idx + 1);
        else noCell.insertBefore(document.createTextNode(String(idx + 1)), noCell.firstChild);
        if (!delBtn) noCell.appendChild(silDugmesi());
      });
      recalculateTotals();
      degisti();
    }
    $('goodsBody').addEventListener('click', function (e) {
      var b = e.target.closest('.row-delete-btn');
      if (b) { e.preventDefault(); deleteGoodsRow(b); }
    });
    // İlk (şablon) satırın düğmesi de düzenlenemez olsun
    document.querySelectorAll('#goodsBody .row-delete-btn').forEach(function (b) { b.setAttribute('contenteditable', 'false'); });

    function dugmeDurum(id, acik, acikMetin, kapaliMetin) {
      var b = $(id); if (!b) return;
      b.classList.toggle('inv-btn-active', acik);
      b.textContent = acik ? acikMetin : kapaliMetin;
    }
    function updateHeaderFooterUI() {
      $('headerLogoWrap').classList.toggle('is-hidden', !logoVisible);
      page.classList.toggle('no-logo', !logoVisible);
      dugmeDurum('btnLogo', logoVisible, 'Üst Logo: Açık', 'Üst Logo: Kapalı');
      $('footerWrap').classList.toggle('is-hidden', !footerVisible);
      $('footerBarWrap').classList.toggle('is-hidden', !footerVisible);
      page.classList.toggle('no-footer', !footerVisible);
      dugmeDurum('btnFooter', footerVisible, 'Alt Bilgi: Açık', 'Alt Bilgi: Kapalı');
      firmaGorunum();
      dugmeDurum('btnAutoCalc', autoCalcEnabled, 'Oto Hesap: Açık', 'Oto Hesap: Kapalı');
    }
    $('btnLogo').addEventListener('click', function () { logoVisible = !logoVisible; updateHeaderFooterUI(); degisti(); });
    $('btnFooter').addEventListener('click', function () { footerVisible = !footerVisible; updateHeaderFooterUI(); degisti(); });
    $('btnAutoCalc').addEventListener('click', function () { autoCalcEnabled = !autoCalcEnabled; updateHeaderFooterUI(); if (autoCalcEnabled) recalculateTotals(); degisti(); });
    $('btnSatirEkle').addEventListener('click', function () { addGoodsRow(null); });
    $('btnSatirKopya').addEventListener('click', function () {
      var son = document.querySelector('#goodsBody .goods-row:last-child');
      if (!son) { addGoodsRow(null); return; }
      var r = rowState(son); r.no = String(document.querySelectorAll('#goodsBody .goods-row').length + 1); addGoodsRow(r);
    });

    /* ---- v667: firma profili (logo + alt bilgi + ihracatçı/banka alanları) ---- */
    function firmaGorunum() {
      var f = FIRMALAR[firma] || FIRMALAR.asya || {};        // firma seçilmemiş eski kayıt = eski (Asya) görünüm
      var img = $('invLogoImg'); if (img && f.logo && img.getAttribute('src') !== f.logo) img.setAttribute('src', f.logo);
      var am = $('invAmblem'); if (am) { am.hidden = !f.amblem; if (f.amblem && am.getAttribute('src') !== f.amblem) am.setAttribute('src', f.amblem); }
      var c = f.cubuk || ['#9a0300', '#016700'];
      $('footerBarWrap').style.background = 'linear-gradient(90deg, ' + c[0] + ' 0%, ' + c[0] + ' 44%, ' + c[1] + ' 47.5%, ' + c[1] + ' 100%)';
      var sec = $('invFirma'); if (sec && sec.value !== firma) sec.value = firma;
    }
    function firmaAlanlariYaz(kod) {
      var f = FIRMALAR[kod]; if (!f) return 0;
      var n = 0;
      Object.keys(f.alanlar || {}).forEach(function (k) {
        var v = f.alanlar[k]; if (v == null) return;
        var el = page.querySelector('[data-field="' + k + '"]'); if (el) { el.innerHTML = temizle(v); n++; }
      });
      return n;
    }
    function firmaSec(kod, alanlariYaz) {
      firma = FIRMALAR[kod] ? kod : '';
      var n = alanlariYaz && firma ? firmaAlanlariYaz(firma) : 0;
      updateHeaderFooterUI();
      if (alanlariYaz && firma) bant('<strong>' + esc(FIRMALAR[firma].ad) + '</strong> seçildi: logo, alt bilgi ve ihracatçı/banka bilgileri yazıldı (' + n + ' alan). Gerekirse sayfada düzenleyebilirsiniz.', false);
      degisti();
    }
    $('invFirma').addEventListener('change', function () { firmaSec(this.value, true); });
    $('btnFirmaYaz').addEventListener('click', function () {
      if (!firma) { alert('Önce firma seçin.'); return; }
      firmaSec(firma, true);
    });

    /* ---- v667: para birimi ---- */
    function paraDegistir(simge) {
      var kod = { '$': 'USD', '€': 'EUR', '£': 'GBP' }[simge] || 'USD';
      document.querySelectorAll('#goodsBody .col-price, #goodsBody .col-total, #grandTotalField').forEach(function (el) {
        el.innerHTML = el.innerHTML.replace(/[$€£]/g, simge);
      });
      var th = page.querySelector('[data-field="thPrice"]');
      if (th) th.innerHTML = th.innerHTML.replace(/\b(USD|EUR|GBP)\b/g, kod);
      var lb = page.querySelector('[data-field="lblIban"]');
      if (lb) lb.innerHTML = lb.innerHTML.replace(/\b(USD|EUR|GBP)\b/g, kod);
      recalculateTotals(); degisti();
    }
    $('invPara').addEventListener('change', function () { paraDegistir(this.value); });
    function paraSecimGuncelle() { var p = $('invPara'); if (p) p.value = paraSimge(); }

    /* ---- v667: satır toplamları (palet / koli / net kg) ---- */
    function ozetGuncelle() {
      var el = $('invOzet'); if (!el) return;
      var p = 0, k = 0, n = 0, g = 0;
      document.querySelectorAll('#goodsBody .goods-row').forEach(function (row) {
        var t = function (c) { var v = parseNum((row.querySelector(c) || {}).innerText || ''); return isNaN(v) ? 0 : v; };
        p += t('.col-pallets'); k += t('.col-boxes'); n += t('.col-net'); g += t('.col-gross');
      });
      var f = function (x) { return Math.round(x).toLocaleString('tr-TR'); };
      el.textContent = 'Toplam: ' + f(p) + ' palet · ' + f(k) + ' koli · ' + f(g) + ' kg brüt · ' + f(n) + ' kg net';
    }
    /* ---- yazdırma (şablon mantığı aynen) ---- */
    function disableEditingForPrint() {
      if (document.activeElement && typeof document.activeElement.blur === 'function') document.activeElement.blur();
      if (window.getSelection) window.getSelection().removeAllRanges();
      document.querySelectorAll('#invoicePage [contenteditable="true"]').forEach(function (el) {
        el.setAttribute('data-was-editable', 'true');
        el.removeAttribute('contenteditable');
      });
    }
    function restoreEditingAfterPrint() {
      document.querySelectorAll('#invoicePage [data-was-editable="true"]').forEach(function (el) {
        el.setAttribute('contenteditable', 'true');
        el.removeAttribute('data-was-editable');
      });
    }
    window.addEventListener('beforeprint', disableEditingForPrint);
    window.addEventListener('afterprint', restoreEditingAfterPrint);
    function resimlerHazir() {
      var imgs = Array.prototype.slice.call(page.querySelectorAll('img'));
      return Promise.all(imgs.map(function (i) {
        return i.complete ? Promise.resolve() : new Promise(function (r) { i.addEventListener('load', r, { once: true }); i.addEventListener('error', r, { once: true }); });
      }));
    }
    function printInvoice() {
      var invNo = ($('invoiceNumberField').innerText || 'Invoice').trim() || 'Invoice';
      document.title = invNo;
      disableEditingForPrint();
      resimlerHazir().then(function () {
        setTimeout(function () { window.print(); restoreEditingAfterPrint(); }, 30);
      });
    }
    $('btnYazdir').addEventListener('click', printInvoice);

    /* ---- state ---- */
    function rowState(row) {
      var noClone = row.querySelector('.col-no').cloneNode(true);
      var b = noClone.querySelector('.row-delete-btn'); if (b) b.remove();
      return {
        no: noClone.innerHTML.trim(),
        pallets: row.querySelector('.col-pallets').innerHTML,
        boxes: row.querySelector('.col-boxes').innerHTML,
        packing: row.querySelector('.col-packing').innerHTML,
        desc: row.querySelector('.col-desc').innerHTML,
        gross: row.querySelector('.col-gross').innerHTML,
        net: row.querySelector('.col-net').innerHTML,
        price: row.querySelector('.col-price').innerHTML,
        total: row.querySelector('.col-total').innerHTML
      };
    }
    function collectState() {
      var fields = {};
      document.querySelectorAll('#invoicePage [data-field]').forEach(function (el) { fields[el.getAttribute('data-field')] = el.innerHTML; });
      var rows = [];
      document.querySelectorAll('#goodsBody .goods-row').forEach(function (row) { rows.push(rowState(row)); });
      return { fields: fields, rows: rows, firma: firma, autoCalcEnabled: autoCalcEnabled, logoVisible: logoVisible, footerVisible: footerVisible,
        partiNo: ($('invPartiNo').value || '').trim() };
    }
    function applyState(state) {
      if (!state) return;
      if (state.fields) {
        Object.keys(state.fields).forEach(function (k) {
          var el = page.querySelector('[data-field="' + (window.CSS && CSS.escape ? CSS.escape(k) : k) + '"]');
          if (el) el.innerHTML = temizle(state.fields[k]);
        });
      }
      if (typeof state.firma === 'string') firma = FIRMALAR[state.firma] ? state.firma : '';
      if (typeof state.autoCalcEnabled === 'boolean') autoCalcEnabled = state.autoCalcEnabled;
      if (typeof state.logoVisible === 'boolean') logoVisible = state.logoVisible;
      if (typeof state.footerVisible === 'boolean') footerVisible = state.footerVisible;
      if (Array.isArray(state.rows) && state.rows.length > 0) {
        $('goodsBody').innerHTML = '';
        state.rows.forEach(function (r) { addGoodsRow(r, true); });
      }
      $('invPartiNo').value = typeof state.partiNo === 'string' ? state.partiNo : '';
      updateHeaderFooterUI();
      recalculateTotals();
      paraSecimGuncelle();
    }
    function stateMetni() { return JSON.stringify(collectState()); }

    /* ---- değişiklik takibi + yerel taslak yedeği ---- */
    var degistiZaman = null;
    function kirli() { return stateMetni() !== sonKaydedilen; }
    function durumYaz(metin, sinif) { var d = $('invDurum'); if (!d) return; d.textContent = metin; d.className = 'inv-durum ' + (sinif || ''); }
    function degisti() {
      clearTimeout(degistiZaman);
      degistiZaman = setTimeout(function () {
        if (kirli()) {
          durumYaz(yazabilir() ? '● Kaydedilmemiş değişiklik' : '● Değişiklik (kaydetme yetkiniz yok)', 'kirli');
          try { localStorage.setItem(TASLAK_KEY, JSON.stringify({ id: curId, kopya: kopyaId, state: collectState(), zaman: Date.now() })); } catch (e) { /* depolama yok */ }
        } else {
          durumYaz(curId > 0 ? '✓ Kayıtlı' : '', 'temiz');
          taslakSil();
        }
      }, 200);
    }
    function taslakSil() { try { localStorage.removeItem(TASLAK_KEY); } catch (e) { /* yok */ } }
    page.addEventListener('input', function (e) {
      if (e.target.closest && e.target.closest('#goodsBody')) recalculateTotals();
      degisti();
    });
    $('invPartiNo').addEventListener('input', degisti);
    window.addEventListener('beforeunload', function (e) {
      if (yazabilir() && kirli()) { e.preventDefault(); e.returnValue = ''; }
    });

    function bant(html, uyari, dugmeler) {
      var kap = $('invBantlar'); if (!kap) return null;
      var d = document.createElement('div');
      d.className = 'inv-bant' + (uyari ? ' uyari' : '');
      d.innerHTML = '<div>' + html + '</div>';
      var g = document.createElement('div'); g.style.display = 'flex'; g.style.gap = '6px';
      (dugmeler || []).concat([{ etiket: 'Kapat', tik: function () { d.remove(); } }]).forEach(function (x) {
        var b = document.createElement('button'); b.type = 'button'; b.className = 'inv-btn'; b.textContent = x.etiket;
        b.addEventListener('click', function () { x.tik(); if (x.kapat !== false) d.remove(); });
        g.appendChild(b);
      });
      d.appendChild(g);
      kap.appendChild(d);
      return d;
    }
    function kayitBilgi(metin) { var k = $('invKayitBilgi'); if (k) k.textContent = metin; }

    /* ---- kaydet / sil ---- */
    function kaydet(ayniOnay) {
      if (!yazabilir()) { alert('Bu faturayı kaydetme yetkiniz yok.'); return; }
      if (kaydediliyor) return;
      recalculateTotals();
      var fd = new FormData();
      fd.append('islem', 'kaydet'); fd.append('csrf', csrf()); fd.append('id', String(curId));
      fd.append('payload', stateMetni());
      if (ayniOnay) fd.append('ayni_no_onay', '1');
      if (!curId && kopyaId) fd.append('kaynak_id', String(kopyaId));
      if (efDolduruldu) fd.append('efatura', '1');
      kaydediliyor = true;
      var btn = $('btnKaydet'); if (btn) btn.disabled = true;
      durumYaz('Kaydediliyor…', '');
      post(fd).then(function (j) {
        kaydediliyor = false; if (btn) btn.disabled = false;
        if (j._kod === 409 && j.ayni_no) {
          degisti();
          if (confirm((j.hata || 'Bu fatura numarası başka kayıtta var.') + '\n\nYine de kaydedilsin mi?')) kaydet(true);
          return;
        }
        if (!j.ok) { degisti(); alert(j.hata || 'Kaydedilemedi.'); return; }
        var yeniMi = !curId;
        curId = j.id; kopyaId = 0; efDolduruldu = false;
        sonKaydedilen = stateMetni();
        baslangicState = JSON.parse(sonKaydedilen);
        taslakSil();
        try { history.replaceState(null, '', LISTE + '?id=' + curId); } catch (e) { /* eski tarayıcı */ }
        kayitBilgi('Kayıt #' + curId);
        var saat = new Date().toLocaleTimeString('tr-TR', { hour: '2-digit', minute: '2-digit' });
        durumYaz('✓ ' + (yeniMi ? 'Kaydedildi' : 'Güncellendi') + ' · ' + saat, 'temiz');
        if (btn) { btn.textContent = '💾 Güncelle'; btn.hidden = !izin.edit; }
        silDugmesiGoster();
      });
    }
    if ($('btnKaydet')) $('btnKaydet').addEventListener('click', function () { kaydet(false); });
    document.addEventListener('keydown', function (e) {
      if ((e.ctrlKey || e.metaKey) && (e.key === 's' || e.key === 'S')) { e.preventDefault(); if (yazabilir()) kaydet(false); }
    });
    function silDugmesiGoster() {
      if (!izin.delete || $('btnSil') || !curId) return;
      var b = document.createElement('button');
      b.type = 'button'; b.className = 'inv-btn inv-btn-danger'; b.id = 'btnSil'; b.textContent = 'Sil';
      var liste = $('btnListe'); liste.parentNode.insertBefore(b, liste);
      b.addEventListener('click', sil);
    }
    function sil() {
      if (!curId) return;
      var no = duz($('invoiceNumberField').innerHTML) || ('#' + curId);
      if (!confirm('“' + no + '” numaralı fatura KALICI olarak silinsin mi?\n\nBu işlem geri alınamaz.')) return;
      var fd = new FormData(); fd.append('islem', 'sil'); fd.append('csrf', csrf()); fd.append('id', String(curId));
      post(fd).then(function (j) {
        if (!j.ok) { alert(j.hata || 'Silinemedi.'); return; }
        sonKaydedilen = stateMetni(); taslakSil();
        location.href = LISTE;
      });
    }
    if ($('btnSil')) $('btnSil').addEventListener('click', sil);

    /* ---- JSON kaydet / yükle (yedek) ---- */
    $('btnJsonKaydet').addEventListener('click', function () {
      var state = collectState();
      var invNo = ($('invoiceNumberField').innerText || 'invoice').trim().replace(/[^a-zA-Z0-9_-]/g, '_') || 'invoice';
      var blob = new Blob([JSON.stringify(state, null, 2)], { type: 'application/json' });
      var url = URL.createObjectURL(blob);
      var a = document.createElement('a'); a.href = url; a.download = invNo + '.json';
      document.body.appendChild(a); a.click(); a.remove();
      setTimeout(function () { URL.revokeObjectURL(url); }, 1000);
    });
    $('jsonImportInput').addEventListener('change', function (event) {
      var file = event.target.files[0];
      if (!file) return;
      var reader = new FileReader();
      reader.onload = function (e) {
        try { applyState(JSON.parse(e.target.result)); degisti(); }
        catch (err) { alert('Geçersiz JSON dosyası.'); }
      };
      reader.readAsText(file);
      event.target.value = '';
    });
    $('btnSifirla').addEventListener('click', function () {
      if (!confirm(curId ? 'Kaydedilmemiş değişiklikler atılıp faturanın kayıtlı hâline dönülsün mü?' : 'Tüm değişiklikler sıfırlanıp başlangıç şablonuna dönülsün mü?')) return;
      applyState(baslangicState);
      degisti();
    });

    /* ---- e-fatura birleştirme ---- */
    function birlestir(base, sonuc, yeniKayit) {
      var st = JSON.parse(JSON.stringify(base));
      st.fields = st.fields || {};
      var A = sonuc.alanlar || {};
      var aliciAyni = !!A.buyerName && benzer(duz(st.fields.buyerName || ''), A.buyerName);
      Object.keys(A).forEach(function (k) {
        var v = A[k];
        if (!v || (k === 'buyerName' && aliciAyni)) return;
        if (anahtar(duz(st.fields[k] || '')) === anahtar(v)) return;     // aynı değer: biçimli (span) hâli korunur
        st.fields[k] = esc(v);
      });
      if (A.buyerName && !aliciAyni) {
        var L = sonuc.adres_satirlari || [];
        st.fields.buyerAddr1 = esc(L[0] || '');
        st.fields.buyerAddr2 = esc((L.length > 2 ? L.slice(1, -1) : L.slice(1)).join(' '));
        st.fields.buyerCity = esc(L.length > 2 ? L[L.length - 1] : '');
        st.fields.buyerEmail = '';
      }
      var p0 = (st.rows && st.rows[0]) || {};
      var e = function (x) { return x == null ? '' : esc(x); };
      var rows = (sonuc.satirlar || []).map(function (r, i) {
        return { no: String(i + 1), pallets: e(r.pallets), boxes: e(r.boxes), packing: r.packing ? temizle(r.packing) : (p0.packing || 'PLASTIC<br>CASE'),
          desc: e(r.desc), gross: e(r.gross), net: e(r.net), price: e(r.price), total: e(r.total) };
      });
      if (rows.length) st.rows = rows;
      if (yeniKayit) st.fields.containerNo = '';
      st.partiNo = sonuc.parti_no || (yeniKayit ? '' : (st.partiNo || ''));
      return st;
    }
    function efUygula(sonuc, es, secim) {
      es = es || {};
      var base, yeniKayit = secim === 'yeni';
      if (yeniKayit) base = es.sablon && es.sablon.payload ? es.sablon.payload : yeniSablonState();
      else base = collectState();
      applyState(birlestir(base, sonuc, yeniKayit));
      if (yeniKayit) {
        curId = 0; kopyaId = 0;
        try { history.replaceState(null, '', LISTE + '?yeni=1'); } catch (e) { /* yok */ }
        kayitBilgi('Yeni kayıt (e-faturadan)');
        var bs = $('btnSil'); if (bs) bs.remove();
        var bk = $('btnKaydet'); if (bk) { bk.textContent = '💾 Veritabanına Kaydet'; bk.hidden = !izin.create; }
      }
      efDolduruldu = true;
      var A = sonuc.alanlar || {};
      var mesaj = '<strong>E-faturadan dolduruldu</strong>: ' + esc(A.invoiceNumber || '') + (sonuc.parti_no ? ' · Parti ' + esc(sonuc.parti_no) : '')
        + (yeniKayit && es.sablon ? ' · adres/banka bilgileri ' + esc(es.sablon.invoice_number || ('#' + es.sablon.id)) + ' faturasından' : '')
        + '. Kontrol edip 💾 Kaydet\'e basın.';
      var u = (sonuc.uyarilar || []).slice();
      if (yeniKayit) u.push('Konteyner no e-faturada yok — CONTAINER NO alanını doldurun.');
      if (u.length) mesaj += '<ul>' + u.map(function (x) { return '<li>' + esc(x) + '</li>'; }).join('') + '</ul>';
      bant(mesaj, u.length > 0);
      degisti();
    }
    efDosyaBagla(function (j) {
      var es = j.eslesme || {}, d = [];
      if (izin.create) d.push({ etiket: 'Yeni fatura olarak doldur', sinif: 'btn-primary', tik: function () { modalKapat(); efUygula(j.sonuc, es, 'yeni'); } });
      if (es.mevcut && izin.edit) {
        if (es.mevcut.id === curId) d.push({ etiket: 'Bu faturayı (#' + curId + ') güncelle', sinif: izin.create ? 'btn-secondary' : 'btn-primary', tik: function () { modalKapat(); efUygula(j.sonuc, es, 'acik'); } });
        else d.push({ etiket: 'Kayıtlı #' + es.mevcut.id + ' faturayı aç ve güncelle', tik: function () { modalKapat(); efStash(j, 'mevcut', LISTE + '?id=' + es.mevcut.id + '&ef=1'); } });
      }
      if (curId > 0 && izin.edit && !(es.mevcut && es.mevcut.id === curId)) d.push({ etiket: 'Açık faturaya uygula (#' + curId + ')', tik: function () { modalKapat(); efUygula(j.sonuc, es, 'acik'); } });
      d.push({ etiket: 'Vazgeç', tik: modalKapat });
      modalAc('E-faturadan invoice', efOnizleHtml(j), d);
    });

    /* ---- başlangıç ---- */
    var VARSAYILAN = collectState();      // şablonun HTML'deki varsayılan içeriği (yeni fatura tabanı)
    function yeniSablonState() {
      var s = JSON.parse(JSON.stringify(VARSAYILAN));
      s.fields.invoiceNumber = ''; s.fields.invoiceDate = esc(B.bugun || ''); s.fields.harvest = esc(B.yil || '');
      s.partiNo = '';
      s.firma = FIRMALAR.agronatural ? 'agronatural' : '';
      var pa = (FIRMALAR[s.firma] || {}).alanlar || {};
      Object.keys(pa).forEach(function (k) { if (pa[k]) s.fields[k] = pa[k]; });
      return s;
    }
    if (B.payload) {
      applyState(B.payload);
      if (kopyaId) {
        var s = collectState();
        s.fields.invoiceNumber = ''; s.fields.invoiceDate = esc(B.bugun || ''); s.fields.harvest = esc(B.yil || ''); s.partiNo = '';
        applyState(s);
      }
    } else {
      applyState(yeniSablonState());
    }
    baslangicState = collectState();
    sonKaydedilen = stateMetni();          // açılış hâli 'temiz' (yalnız kullanıcı değişikliği / e-fatura doldurma kirletir)
    if (curId > 0) { durumYaz('✓ Kayıtlı', 'temiz'); if ($('btnKaydet')) $('btnKaydet').textContent = '💾 Güncelle'; }
    else if (kopyaId) bant('Bu, <strong>#' + esc(kopyaId) + '</strong> faturasının kopyası — fatura no, tarih ve miktarları güncelleyip kaydedin (yeni kayıt açılır).', false);

    var efVeri = null;
    if (B.ef) { try { efVeri = JSON.parse(sessionStorage.getItem(EF_KEY) || 'null'); sessionStorage.removeItem(EF_KEY); } catch (e) { efVeri = null; } }
    if (efVeri && efVeri.sonuc) {
      efUygula(efVeri.sonuc, efVeri.eslesme, efVeri.secim === 'mevcut' ? 'acik' : 'yeni');
    } else if (!B.yazdir) {
      var t = null;
      try { t = JSON.parse(localStorage.getItem(TASLAK_KEY) || 'null'); } catch (e) { t = null; }
      if (t && t.state && (t.id || 0) === curId && (t.kopya || 0) === kopyaId && JSON.stringify(t.state) !== stateMetni()) {
        var zaman = new Date(t.zaman || Date.now()).toLocaleString('tr-TR', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' });
        bant('Bu faturanın <strong>kaydedilmemiş bir taslağı</strong> bulundu (' + esc(zaman) + ').', true, [
          { etiket: 'Taslağı geri yükle', tik: function () { applyState(t.state); degisti(); } },
          { etiket: 'Taslağı sil', tik: taslakSil }
        ]);
      }
    }
    if (B.yazdir) setTimeout(printInvoice, 350);
  }

  function baslat() {
    var b = $('invBaslangic');
    if (b && $('invoicePage')) {
      var B = {};
      try { B = JSON.parse(b.textContent || '{}'); } catch (e) { B = {}; }
      editorBaslat(B);
    } else {
      listeBaslat();
    }
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', baslat); else baslat();
})();
