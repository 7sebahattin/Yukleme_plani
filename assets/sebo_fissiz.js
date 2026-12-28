// =========================================================
// assets/sebo_fissiz.js — SEBO araç yüklemesinin palet fişsiz paletleri (v762; yalnız sebo_yukleme_palet.php)
// Satıra ya da "+ Fişsiz palet ekle"ye basınca pencere açılır. Değişiklikler listede işaretli bekler, sayfadaki Kaydet ile gider (gizli "fissiz" alanı).
// Dara SEBO'daki gibi: kasa adeti × kasa darası + palet darası; elle yazılınca ya da kayıtlı satırda kasa / palet yeniden seçilmedikçe değişmez.
// =========================================================
(function () {
    'use strict';
    var pen = document.getElementById('yplPen'), tb = document.querySelector('#yplFz tbody');
    if (!pen || !tb) return;
    var eski = {}, liste = JSON.parse(document.getElementById('yplFzJson').textContent).map(function (s) { eski[s.ref] = Object.assign({}, s); s.sil = false; return s; });
    var ALAN = ['satir_no', 'stok_ref', 'ambalaj_ref', 'palet_ref', 'adet', 'darali', 'dara', 'aciklama'];
    var al = function (a) { return pen.querySelector('[data-a="' + a + '"]'); };
    var hata = document.getElementById('yplPenHata'), net = document.getElementById('yplPenNet'), silB = document.getElementById('yplPenSil');
    var acik = null, elle = false, odak = null;
    var kg = function (n) { return Math.round(n).toLocaleString('tr-TR').replace(/\./g, ' '); };
    var tam = function (a) { var v = al(a).value.trim(); return v === '' ? 0 : (/^\d+$/.test(v) ? parseInt(v, 10) : NaN); };
    var ad = function (a, v) { var o = v ? al(a).querySelector('option[value="' + v + '"]') : null; return o ? o.textContent : (v ? '#' + v : '—'); };
    var birim = function (a) { var o = al(a).selectedOptions[0]; return o ? parseFloat(o.dataset.kg || 0) : 0; };
    var degisti = function (s) { return ALAN.some(function (a) { return String(s[a]) !== String(eski[s.ref][a]); }); };
    var durum = function (s) { return s.sil ? 'sil' : (!s.ref ? 'ekle' : (degisti(s) ? 'duzelt' : '')); };

    window.yplFissiz = function () {
        var o = { ekle: 0, duzelt: 0, sil: 0 };
        liste.forEach(function (s) { var d = durum(s); if (d) o[d]++; });
        return o;
    };
    function ciz() {
        tb.textContent = '';
        liste.forEach(function (s, i) {
            var tr = tb.insertRow(), d = durum(s);
            tr.className = d === 'sil' ? 'ypl-cikar' : (d ? 'ypl-ekle' : '');
            var h = [null, ad('stok_ref', s.stok_ref), ad('ambalaj_ref', s.ambalaj_ref), ad('palet_ref', s.palet_ref), kg(s.adet), kg(s.darali), kg(s.dara), kg(s.darali - s.dara), s.aciklama];
            var et = ['', 'Ürün', 'Kasa cinsi', 'Palet tipi', 'Kasa', 'Brüt KG', 'Dara KG', 'Net KG', 'Açıklama'];
            h.forEach(function (m, j) {
                var td = tr.insertCell();
                td.dataset.label = et[j];
                if (j > 3 && j < 8) td.className = 'sayi';
                if (j) { td.textContent = m; return; }
                var b = document.createElement('button');
                b.type = 'button'; b.className = 'ypl-no'; b.dataset.i = i;
                b.textContent = (s.satir_no || 'Yeni') + ({ sil: ' · silinecek', ekle: ' · yeni', duzelt: ' · düzeltildi' }[d] || '');
                td.appendChild(b);
            });
            tr.dataset.i = i;
        });
        var bos = !liste.length;
        document.getElementById('yplFzYok').hidden = !bos;
        document.getElementById('yplFzKap').hidden = bos;
        document.getElementById('yplFzSay').textContent = liste.length;
        document.getElementById('yplFzVeri').value = JSON.stringify(liste.filter(durum).map(function (s) {
            var o = { islem: durum(s), ref: s.ref };
            ALAN.forEach(function (a) { o[a] = s[a]; });
            return o;
        }));
        window.yplGuncelle();
    }
    function hesapla(daraYaz) {
        if (daraYaz && !elle && (tam('adet') || acik.yeni)) al('dara').value = Math.floor((tam('adet') || 0) * acik.amb + acik.plt + 0.5 + 1e-9);
        var n = (tam('darali') || 0) - (tam('dara') || 0);
        net.textContent = kg(n);
    }
    function ac(i) {
        var s = i === null ? null : liste[i];
        if (s && s.sil) { s.sil = false; ciz(); return; }   // silinecek satıra basınca silmekten vazgeçilir
        var son = liste.filter(function (x) { return !x.sil; }).pop() || {};
        // SEBO'daki F2 gibi: yeni satır son satırın kopyasıdır, palet no bir sonrakidir.
        var no = Math.max.apply(null, [ENB].concat(liste.map(function (x) { return x.satir_no; }))) + 1;
        var v = s || { satir_no: no, stok_ref: son.stok_ref || 0, ambalaj_ref: son.ambalaj_ref || 0, palet_ref: son.palet_ref || 0, adet: son.adet || '', darali: '', dara: son.dara || '', aciklama: '' };
        acik = { i: i, yeni: !s || !s.ref, amb: s ? s.amb_dara : 0, plt: s ? s.plt_dara : 0 };
        elle = !!(s && s.ref);   // kayıtlı satırın darası kasa / palet yeniden seçilene kadar kalır
        ALAN.forEach(function (a) { al(a).value = v[a] || ''; });
        pen.querySelectorAll('select').forEach(function (x) { if (x._arama) x._arama.tazele(); });
        if (!s) { acik.amb = birim('ambalaj_ref'); acik.plt = birim('palet_ref'); }
        document.getElementById('yplPenBas').textContent = s ? 'Fişsiz palet ' + (s.satir_no || '') : 'Fişsiz palet ekle';
        silB.style.display = s ? '' : 'none';
        hata.hidden = true;
        hesapla(!s);
        odak = document.activeElement;
        pen.style.display = 'flex';
        document.body.style.overflow = 'hidden';
        al(s ? 'adet' : 'darali').focus();
    }
    function kapat() { pen.style.display = 'none'; document.body.style.overflow = ''; acik = null; if (odak && odak.isConnected) odak.focus(); }
    function tamam() {
        var y = {}, m = '';
        ALAN.forEach(function (a) { y[a] = a === 'aciklama' ? al(a).value.trim() : (/_ref$/.test(a) ? parseInt(al(a).value || 0, 10) : tam(a)); });
        if (['satir_no', 'adet', 'darali', 'dara'].some(function (a) { return isNaN(y[a]); })) m = 'Palet no, kasa adeti ve kilolar tam sayı olmalı.';
        else if (!y.satir_no) m = 'Palet no yazın.';
        else if (!y.stok_ref) m = 'Ürün seçin.';
        else if (!y.adet) m = 'Kasa adetini yazın.';
        else if (!y.darali) m = 'Brüt kiloyu yazın.';
        else if (y.dara > y.darali) m = 'Dara brüt kilodan büyük olamaz.';
        hata.textContent = m; hata.hidden = !m;
        if (m) return;
        y.amb_dara = acik.amb; y.plt_dara = acik.plt;
        if (acik.i === null) liste.push(Object.assign({ ref: 0, sil: false }, y)); else Object.assign(liste[acik.i], y);
        kapat(); ciz();
    }
    var ENB = parseInt(pen.dataset.enb || 0, 10);
    tb.addEventListener('click', function (e) { var tr = e.target.closest('tr'); if (tr) ac(parseInt(tr.dataset.i, 10)); });
    document.getElementById('yplFzEkle').addEventListener('click', function () { ac(null); });
    silB.addEventListener('click', function () { var s = liste[acik.i]; if (s.ref) { Object.assign(s, eski[s.ref]); s.sil = true; } else liste.splice(acik.i, 1); kapat(); ciz(); });
    document.getElementById('yplPenTamam').addEventListener('click', tamam);
    pen.querySelectorAll('[data-kapat]').forEach(function (b) { b.addEventListener('click', kapat); });
    pen.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && !e.defaultPrevented) kapat();
        else if (e.key === 'Enter' && e.target.matches('input[data-a]')) { e.preventDefault(); tamam(); }
    });
    al('dara').addEventListener('input', function () { elle = true; hesapla(false); });
    ['adet', 'darali'].forEach(function (a) { al(a).addEventListener('input', function () { hesapla(a === 'adet'); }); });
    ['ambalaj_ref', 'palet_ref'].forEach(function (a) { al(a).addEventListener('change', function () { acik[a === 'palet_ref' ? 'plt' : 'amb'] = birim(a); elle = false; hesapla(true); }); });
    ciz();
    var ilk = liste.findIndex(function (s) { return String(s.ref) === new URLSearchParams(location.search).get('satir'); });
    if (ilk >= 0) ac(ilk);
})();
