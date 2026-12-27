/* =========================================================
   assets/fatura-alis-duzenle.js — v752: Alış ve Satış Faturaları'nda düzenlenebilir pencere + Sil (config/fatura_alis_form.php çizer). fatura-alis.js'ten SONRA yüklenir.
   Hesap sunucudakiyle aynıdır (fak_satir_hesapla: tam sayı kuruş); buradaki rakam yalnız gösterimdir, kaydedilen tutarı sunucu hesaplar. Rakamı değişmeyen satır ilk tutarlarını korur.
   F2 - Ekle pencerede en alttaki boş satırın Ürün kutusuna gider (yeni fatura listedeki F2'dir) · Enter sonraki kutu · yukarı / aşağı aynı sütunda satır · Ctrl+S kaydet · son satır dolunca yeni boş satır açılır.
   ========================================================= */
(function () {
    'use strict';
    var A = window.ftAl, P = document.getElementById('ftAlPencere');
    if (!A || !P) return;
    var F = null, ilkHal = '', gonderiliyor = false, listeIstendi = false, satirIste = false, IRS = !!document.querySelector('#fatura[data-sinif="irsaliye"]');
    function $(s, k) { return (k || document).querySelector(s); }
    function $$(s, k) { return Array.prototype.slice.call((k || document).querySelectorAll(s)); }

    /* ── Sayı: "1.250,5" · "1250,5" · "1250.5" · "1.250" (bin) → tam sayı; okunamazsa null (fak_sayi ile aynı) ── */
    function sayi(ham, hane) {
        var s = String(ham == null ? '' : ham).replace(/[\s\u00a0₺%]+/g, '');
        if (s === '') return 0;
        if (s.indexOf(',') >= 0) s = s.replace(/\./g, '').replace(',', '.');
        else if (/^\d{1,3}(\.\d{3})+$/.test(s)) s = s.replace(/\./g, '');
        var m = s.match(/^(\d{1,11})(?:\.(\d+))?$/);
        if (!m || (m[2] || '').length > hane) return null;
        return parseInt(m[1], 10) * Math.pow(10, hane) + (hane ? parseInt(((m[2] || '') + '000000').slice(0, hane), 10) : 0);
    }
    function binlik(n) { return String(n).replace(/\B(?=(\d{3})+(?!\d))/g, '.'); }
    function para(k) { var e = k < 0, a = Math.abs(k); return (e ? '-' : '') + binlik(Math.floor(a / 100)) + ',' + ('0' + a % 100).slice(-2); }
    function miktarYaz(m, birim) {
        if (birim === 'KG') return binlik(Math.round(m / 1000));
        var o = ('00' + m % 1000).slice(-3).replace(/0+$/, '');
        return binlik(Math.floor(m / 1000)) + (o ? ',' + o : '');
    }

    /* ── Satırlar ── */
    var HESAP = ['miktar', 'fiyat', 'isk1', 'isk2', 'isk3', 'rusum_oran', 'kdv_oran', 'tev_oran'], KOLLAR = ['urun', 'miktar', 'birim', 'fiyat', 'parca', 'isk1', 'isk2', 'isk3', 'rusum_oran', 'kdv_oran', 'a_kunye', 's_kunye', 'uretici', 'kar_orani', 'tev_kod', 'tev_oran', 'kap', 'marka', 'parti_no', 'lot', 'brut_kg', 'net_kg', 'kap_adedi', 'aciklama'];
    function satirlar() { return F ? $$('tr[data-dz-satir]', F) : []; }
    function kutu(tr, k) { return $('[data-dz="' + k + '"]', tr); }
    function deger(tr, k) { var i = kutu(tr, k); return i ? i.value.trim() : ''; }
    function bosMu(tr) { return KOLLAR.every(function (k) { return deger(tr, k) === ''; }); }
    function imza(tr) { return HESAP.map(function (k) { return sayi(deger(tr, k), k === 'miktar' ? 3 : k === 'fiyat' ? 4 : 2); }).join('|'); }
    /* [brüt, isk1, isk2, isk3, rüsum, matrah, kdv, net, tevkifat] kuruş */
    function hesapla(tr) {
        if (tr.getAttribute('data-eski') !== '' && tr.dzIlk === imza(tr)) return tr.getAttribute('data-tutar').split(',').map(Number);
        var n = HESAP.map(function (k) { return sayi(deger(tr, k), k === 'miktar' ? 3 : k === 'fiyat' ? 4 : 2) || 0; });
        var brut = Math.round(n[0] * n[1] / 100000), kalan = brut, isk = [2, 3, 4].map(function (i) { var t = Math.round(kalan * n[i] / 10000); kalan -= t; return t; });
        var rusum = Math.round(kalan * n[5] / 10000), matrah = kalan + rusum, kdv = Math.round(matrah * n[6] / 10000);
        return [brut, isk[0], isk[1], isk[2], rusum, matrah, kdv, matrah + kdv, Math.round(kdv * n[7] / 10000)];
    }
    /* Ödenecek: tevkifat düşülür; net'ten zaten düşülmüşse yeniden düşülmez (fak_odenecek ile aynı). */
    function odenecek(net, matrahKdv, tev) { return tev && Math.abs(net - matrahKdv) <= 1 ? net - tev : net; }
    /* "Seçili satır" kutuları ve künye sekmesi seçili satırın kutularını gösterir; yazılan o satıra geçer. */
    function seciliSatir() { return F ? $('tr[data-dz-satir][aria-selected="true"]', F) : null; }
    function secKutular(tr) { $$('[data-dz-sec]', F).forEach(function (e) { if (e !== document.activeElement) { e.value = tr ? deger(tr, e.getAttribute('data-dz-sec')) : ''; e.disabled = !tr; } }); }
    function yaz(s, m) { $$(s, F).forEach(function (e) { e.textContent = m; }); }
    function topla() {
        if (!F) return;
        var t = [0, 0, 0, 0, 0, 0, 0, 0, 0], gr = {}, mik = {}, parca = 0, sira = [];
        satirlar().forEach(function (tr) {
            var bos = bosMu(tr), h = hesapla(tr);
            [['brut', 0], ['net', 7], ['kdv', 6], ['tutar', 5], ['tev', 8]].forEach(function (x) { var td = $('[data-dz-hesap="' + x[0] + '"]', tr); if (td) td.textContent = bos || (x[1] === 8 && !h[8]) ? '' : para(h[x[1]]); });
            tr.setAttribute('data-kdv', bos ? '' : para(h[6]));
            [['a-kunye', 'a_kunye'], ['s-kunye', 's_kunye'], ['isk1', 'isk1'], ['rusum-oran', 'rusum_oran'], ['kdv-oran', 'kdv_oran']].forEach(function (x) { tr.setAttribute('data-' + x[0], deger(tr, x[1])); });
            if (bos) return;
            t = t.map(function (v, i) { return v + h[i]; });
            var o = sayi(deger(tr, 'kdv_oran'), 2) || 0, b = deger(tr, 'birim').toLocaleUpperCase('tr'), m = sayi(deger(tr, 'miktar'), 3) || 0;
            gr[o] = gr[o] || [0, 0]; gr[o][0] += h[5]; gr[o][1] += h[6];
            if (!(b in mik)) { mik[b] = 0; sira.push(b); }
            mik[b] += m; parca += sayi(deger(tr, 'parca'), 3) || 0;
        });
        var pbK = F.elements.para_birimi, pb = pbK && pbK.value !== 'TRY' ? ' ' + pbK.value : '';
        var ts = F.elements.tevkifat_id, to = ts && ts.selectedOptions[0];   // bizim belgede tevkifat belgenin tanımından (pay / payda) hesaplanır
        if (ts) t[8] = Number(to && to.getAttribute('data-d2')) > 0 ? Math.round(t[6] * Number(to.getAttribute('data-d1')) / Number(to.getAttribute('data-d2'))) : 0;
        var ode = odenecek(t[7], t[5] + t[6], t[8]);
        yaz('[data-al-t-tevkifat]', para(t[8]));
        [['ode', ode], ['brut', t[0]], ['isk', t[1] + t[2] + t[3]], ['rusum', t[4]], ['matrah', t[5]], ['kdv', t[6]], ['net', t[7]]].forEach(function (x) { yaz('.ft-dz-t-' + x[0] + ' > dd', para(x[1]) + pb); });
        var od = $('.ft-dz-t-odeme > dd', F);   // ödeme bu pencerede değişmez; Kalan yeni toplamdan hesaplanır
        if (od && !od.classList.contains('ft-al-k--yok')) yaz('.ft-dz-t-kalan > dd', para(ode - (sayi(od.textContent.replace('-', ''), 2) || 0) * (od.textContent.indexOf('-') < 0 ? 1 : -1)) + pb);
        yaz('[data-al-t-isk1]', para(t[1])); yaz('[data-al-t-isk2]', para(t[2])); yaz('[data-al-t-isk3]', para(t[3]));
        yaz('[data-al-t-parca]', miktarYaz(parca, '')); yaz('[data-al-t-miktar]', sira.map(function (b) { return (miktarYaz(mik[b], b) + ' ' + b).trim(); }).join(' · '));
        var kap = $('.ft-al-bloklar', F), dl = $('.ft-al-kdvler', F), or = Object.keys(gr).map(Number).sort(function (a, b) { return a - b; });
        if (!dl && kap && or.length) { dl = document.createElement('dl'); dl.className = 'ft-al-kdvler'; dl.setAttribute('aria-label', 'KDV dökümü'); kap.appendChild(dl); }
        if (dl) {
            dl.textContent = '';
            or.forEach(function (o) {
                var d = document.createElement('div'); d.setAttribute('data-kdv-grup', String(o / 100));
                [['dt', '', 'KDV %' + String(o / 100).replace('.', ',')], ['dd', '', para(gr[o][1]) + pb], ['dd', 'ft-al-matrah', 'matrah ' + para(gr[o][0]) + pb]].forEach(function (x) { var e = document.createElement(x[0]); if (x[1]) e.className = x[1]; e.textContent = x[2]; d.appendChild(e); });
                dl.appendChild(d);
            });
        }
        var s = seciliSatir(); if (s) A.kalemSec(s);
        secKutular(s);
    }
    function bosSatir() {
        var tr = document.importNode($('template[data-dz-bos]', F).content.querySelector('tr'), true);
        $('[data-dz-govde]', F).appendChild(tr); tr.dzIlk = ''; return tr;
    }
    function sonuBosTut() { var l = satirlar(); if (!l.length || !bosMu(l[l.length - 1])) bosSatir(); }

    /* ── Listeler: ilk düzenlemede bir kez istenir ── */
    function listeler() {
        if (listeIstendi) return; listeIstendi = true;
        fetch(location.pathname + '?parca=dz_listeler', { headers: { 'X-Requested-With': 'fetch', 'Accept': 'text/html' }, credentials: 'same-origin' })
            .then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.text(); })
            .then(function (h) { var d = new DOMParser().parseFromString(h, 'text/html').getElementById('ftDzListeler'); if (d) document.body.appendChild(document.importNode(d, true)); })
            .catch(function () { listeIstendi = false; });
    }
    function secenek(input) {
        var l = input.getAttribute('list'), d = l && document.getElementById(l), v = input.value;
        return d ? Array.prototype.filter.call(d.options, function (o) { return o.value === v; })[0] || null : null;
    }
    function urunSecildi(tr) {
        var o = secenek(kutu(tr, 'urun')); if (!o) return;
        if (deger(tr, 'birim') === '' && o.getAttribute('data-birim')) kutu(tr, 'birim').value = o.getAttribute('data-birim').toLocaleUpperCase('tr');
        if (deger(tr, 'kdv_oran') === '' && o.getAttribute('data-kdv')) kutu(tr, 'kdv_oran').value = String(parseFloat(o.getAttribute('data-kdv'))).replace('.', ',');
    }

    /* ── Hatalar ── */
    function hataSil() { var k = $('[data-dz-hata]', F); k.hidden = true; k.textContent = ''; $$('[aria-invalid]', F).forEach(function (e) { e.removeAttribute('aria-invalid'); e.removeAttribute('title'); }); }
    function hataYaz(metin, alanlar, satirH, sira) {
        var m = [metin], ilk = null;
        function isaret(e, t) { if (m.indexOf(t) < 0) m.push(t); if (!e) return; e.setAttribute('aria-invalid', 'true'); e.title = t; ilk = ilk || e; }
        Object.keys(alanlar || {}).forEach(function (a) { var e = F.elements[a]; if (e && e.type === 'hidden') e = null; isaret(e && e.nodeType ? e : null, String(alanlar[a])); });
        Object.keys(satirH || {}).forEach(function (i) { var tr = sira[i], h = satirH[i]; Object.keys(h).forEach(function (k) { isaret(tr ? kutu(tr, k) || kutu(tr, 'urun') : null, (Number(i) + 1) + '. satır: ' + h[k]); }); });
        var k = $('[data-dz-hata]', F); k.textContent = m.filter(Boolean).join(' '); k.hidden = false;
        if (ilk) { var s = ilk.closest('.ft-al-sekme'); if (s) { var r = document.getElementById({ nakliye: 'ftAlSNakliye', not: 'ftAlSNot' }[(s.className.match(/ft-al-sekme--(\w+)/) || [])[1]] || ''); if (r) r.checked = true; } ilk.focus(); }
        try { k.scrollIntoView({ block: 'nearest' }); } catch (x) { /* eski tarayıcı */ }
    }

    /* ── Gönderme ── */
    function istek(veri) {
        return fetch('fatura_kaydet.php', { method: 'POST', body: veri, headers: { 'X-Requested-With': 'fetch', 'Accept': 'application/json' }, credentials: 'same-origin' })
            .then(function (r) { return r.json().catch(function () { throw new Error('HTTP ' + r.status); }); });
    }
    function listeyeDon(anahtar) {
        ilkHal = ''; F = null;
        A.kapat(); A.listeYukle(A.listeUrl, { anahtar: anahtar, yerinde: true });
    }
    function halOku() { return F ? JSON.stringify([$$('input:not([type=hidden]):not([name=ftAlSekme]):not([data-dz-sec]), select, textarea', F).filter(function (e) { return !e.closest('tr[data-dz-satir]'); }).map(function (e) { return e.type === 'checkbox' ? e.checked : e.value; }), satirlar().filter(function (tr) { return !bosMu(tr); }).map(function (tr) { return KOLLAR.map(function (k) { return deger(tr, k); }); })]) : ''; }
    function degistiMi() { return !!F && document.contains(F) && !gonderiliyor && halOku() !== ilkHal; }
    function birakilsinMi() { return !degistiMi() || window.confirm('Kaydedilmemiş değişiklik var. Vazgeçilsin mi?'); }
    function kaydet() {
        if (gonderiliyor || !F) return;
        hataSil();
        var form = F, sira = satirlar().filter(function (tr) { return !bosMu(tr); });
        if (!sira.length) { hataYaz((IRS ? 'İrsaliyeye' : 'Faturaya') + ' en az bir satır girin.', {}, { 0: {} }, []); var l0 = satirlar()[0] || bosSatir(); kutu(l0, 'urun').focus(); return; }
        form.elements.satirlar.value = JSON.stringify(sira.map(function (tr) {
            var o = { kart: tr.getAttribute('data-kart') || '', eski: tr.getAttribute('data-eski') || '' };
            if (tr.getAttribute('data-kaynak')) o.kaynak = tr.getAttribute('data-kaynak');   // siparişten gelen satır
            KOLLAR.forEach(function (k) { if (kutu(tr, k)) o[k] = deger(tr, k); });   // çizilmeyen sütun gönderilmez, eski değeri korunur
            return o;
        }));
        gonderiliyor = true;
        var d = $('button[type=submit]', form), m = d.textContent; d.disabled = true; d.textContent = 'Kaydediliyor…';
        function birak() { gonderiliyor = false; d.disabled = false; d.textContent = m; }
        istek(new FormData(form)).then(function (s) {
            if (s.ok) { listeyeDon(form.elements.sebo ? 'sebo:' + form.elements.sebo.value : 'id:' + s.id); return; }
            birak();
            if (s.kod === 'yetersiz_stok' && form.elements.eksiye_izin.value !== '1' && window.confirm((s.hata || 'Stok yetmiyor.') + '\n\nStok eksiye düşse de kaydedilsin mi?')) { form.elements.eksiye_izin.value = '1'; kaydet(); return; }
            form.elements.eksiye_izin.value = '0';
            hataYaz(s.hata || 'Kaydedilemedi.', s.alanlar, s.satir_hatalari, sira);
        }).catch(function () { birak(); hataYaz('Kaydedilip kaydedilmediği anlaşılamadı. Bağlantıyı kontrol edip yeniden deneyin; aynı ' + (IRS ? 'irsaliye' : 'fatura') + ' iki kez açılmaz.', {}, {}, []); });
    }
    function sil(d) {
        if (gonderiliyor || d.disabled) return;
        var no = d.getAttribute('data-no') || '', kaldir = d.getAttribute('data-adim') === 'kaldir';
        if (!window.confirm(kaldir ? 'Belge No ' + no + ' iptal durumda. Listeden kaldırılsın mı?' : 'Belge No ' + no + ' iptal edilsin mi?\n\n' + (IRS ? 'İrsaliye' : 'Fatura') + ' listede iptal olarak kalır; bir kez daha Sil derseniz listeden kalkar.')) return;
        var v = new FormData(), sebo = d.getAttribute('data-sebo');
        var anh = document.getElementById('ftDzAnahtar');
        v.append('islem', anh.getAttribute('data-sil') || 'alis_sil'); v.append('csrf', anh.value); v.append('damga', d.getAttribute('data-damga') || ''); v.append('geri', A.listeUrl);
        if (sebo) v.append('sebo', sebo); else v.append('id', d.getAttribute('data-id'));
        d.disabled = true;
        istek(v).then(function (s) {
            if (s.ok) { listeyeDon(sebo ? 'sebo:' + sebo : 'id:' + d.getAttribute('data-id')); return; }
            d.disabled = false; window.alert(s.hata || 'Silinemedi.');
        }).catch(function () { d.disabled = false; window.alert('Silinip silinmediği anlaşılamadı. Listeyi yenileyip bakın.'); });
    }

    /* F2 - Ekle: en alttaki boş satırın Ürün kutusuna gider. */
    function satiraGit() {
        sonuBosTut();
        var l = satirlar(), i = kutu(l[l.length - 1], 'urun');
        i.focus(); try { i.scrollIntoView({ block: 'nearest', inline: 'nearest' }); } catch (x) { /* eski tarayıcı */ }
    }
    function satirEkle() {
        if (F && document.contains(F)) { satiraGit(); return true; }
        var d = $('[data-dz-ekle]', P); if (!d) return false;
        satirIste = true; A.degistir(d.getAttribute('href')); return true;      // okuma penceresi: önce düzenlemeye geçer
    }
    A.satirEkle = satirEkle;

    /* ── Pencereye form gelince bağla ── */
    function bagla() {
        var f = document.getElementById('ftDzForm');
        if (f === F) return;
        F = f; ilkHal = ''; gonderiliyor = false;
        if (!F) return;
        satirlar().forEach(function (tr) { tr.dzIlk = imza(tr); });
        sonuBosTut(); ilkHal = halOku(); listeler();
        var s = satirlar()[0]; if (s) { A.kalemSec(s); secKutular(s); }
        if (satirIste) { satirIste = false; satiraGit(); return; }
        if (matchMedia('(min-width: 768px)').matches) { var i = F.elements.sebo || F.elements.id ? kutu(s, 'miktar') : F.elements.cari_ara; if (i) { i.focus({ preventScroll: true }); if (i.select) i.select(); } }
    }
    new MutationObserver(bagla).observe($('[data-al-govde]', P), { childList: true });
    A.birakilsinMi = birakilsinMi;

    P.addEventListener('input', function (e) {
        if (!F || !F.contains(e.target)) return;
        var es = e.target.getAttribute('data-dz-es'), tr = e.target.closest('tr[data-dz-satir]');
        if (e.target.hasAttribute('aria-invalid')) { e.target.removeAttribute('aria-invalid'); e.target.removeAttribute('title'); }
        if (es) $$('[data-dz-es="' + es + '"]', F).forEach(function (x) { if (x !== e.target) x.value = e.target.value; });
        if (e.target.name === 'cari_ara') $$('[data-dz-cari]', F).forEach(function (x) { x.textContent = ''; });
        var sk = e.target.getAttribute('data-dz-sec'), st = sk && seciliSatir();
        if (st) { kutu(st, sk).value = e.target.value; tr = st; }
        if (tr) { if (e.target.getAttribute('data-dz') === 'urun') { tr.setAttribute('data-kart', ''); urunSecildi(tr); } sonuBosTut(); topla(); }
    });
    P.addEventListener('change', function (e) { if (F && (e.target.name === 'para_birimi' || e.target.name === 'tevkifat_id')) topla(); });
    P.addEventListener('focusin', function (e) { var tr = F && F.contains(e.target) ? e.target.closest('tr[data-dz-satir]') : null; if (tr) { A.kalemSec(tr); secKutular(tr); if (e.target.select && e.target.hasAttribute('data-dz')) e.target.select(); } });
    P.addEventListener('submit', function (e) { if (F && e.target === F) { e.preventDefault(); kaydet(); } });
    P.addEventListener('click', function (e) {
        var t = e.target.closest ? e.target.closest('[data-dz-sil], [data-dz-satirsil], [data-dz-satirekle], [data-dz-vazgec], [data-dz-ac], [data-dz-ekle]') : null;
        if (!t) return;
        if (t.hasAttribute('data-dz-sil')) { e.preventDefault(); sil(t); return; }
        if (t.hasAttribute('data-dz-satirsil')) { var tr = t.closest('tr'), y = tr.nextElementSibling || tr.previousElementSibling; tr.remove(); sonuBosTut(); topla(); y = y && document.contains(y) ? y : satirlar()[0]; kutu(y, 'urun').focus(); return; }
        if (t.hasAttribute('data-dz-satirekle')) { satirEkle(); return; }
        if (t.hasAttribute('data-dz-vazgec')) { e.preventDefault(); A.kapat(); return; }
        if (e.ctrlKey || e.metaKey || e.shiftKey || e.button !== 0) return;
        e.preventDefault(); if (t.hasAttribute('data-dz-ekle')) satirEkle(); else A.degistir(t.getAttribute('href'));
    });
    document.addEventListener('keydown', function (e) {
        if (!F || P.hidden || !document.contains(F) || document.querySelector('dialog[open]')) return;
        if ((e.ctrlKey || e.metaKey) && !e.altKey && (e.key === 's' || e.key === 'S')) { e.preventDefault(); kaydet(); return; }
        var a = document.activeElement, tr = a && F.contains(a) ? a.closest('tr[data-dz-satir]') : null;
        if (e.isComposing || e.ctrlKey || e.metaKey || e.altKey || !a || !F.contains(a)) return;
        if (e.key === 'Enter' && (a.tagName === 'INPUT' || a.tagName === 'SELECT')) {
            e.preventDefault();
            var l = $$(tr ? 'tr[data-dz-satir] [data-dz]' : 'input:not([type=hidden]):not([name=ftAlSekme]), select, textarea, tr[data-dz-satir] [data-dz]', F).filter(function (x) { return !x.disabled && x.getClientRects().length; }), y = l[l.indexOf(a) + (e.shiftKey ? -1 : 1)];
            if (y) y.focus();
            return;
        }
        if (tr && (e.key === 'ArrowDown' || e.key === 'ArrowUp') && a.hasAttribute('data-dz') && !a.hasAttribute('list')) {
            var h = tr[e.key === 'ArrowDown' ? 'nextElementSibling' : 'previousElementSibling'], k = h && kutu(h, a.getAttribute('data-dz'));
            e.preventDefault(); if (k) k.focus();
        }
    });
    window.addEventListener('beforeunload', function (e) { if (degistiMi()) { e.preventDefault(); e.returnValue = ''; } });

    bagla();
})();
