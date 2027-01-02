/* =========================================================
   assets/stok-giris-duzen.js — Stok Giriş Fişleri: sütun ayarı (genişlik, sıra, Sütunlar menüsü) + taşınabilir / boyutlanabilir fiş penceresi.
   stok-giris.js'ten ÖNCE yüklenir. Tercihler stok_kaydet.php (islem=tercih_kaydet) ile kullanıcı bazında saklanır.
   ========================================================= */
(function () {
    'use strict';
    var sayfa = document.getElementById('sgPage'), T = document.getElementById('sgListe'), P = document.getElementById('sgPencere');
    if (!sayfa || !T || !P) return;
    var genis = matchMedia('(min-width: 768px)');
    function sinirla(v, a, u) { return Math.max(a, Math.min(u, v)); }

    /* ═════════ Sütunlar ═════════ */
    var kap = T.parentNode, baslik = T.tHead.rows[0], D = {};
    try { D = JSON.parse(T.getAttribute('data-duzen')) || {}; } catch (x) { D = {}; }
    var GEN = D.gen || {}, VARS_GIZLI = Array.isArray(D.varsayilanGizli) ? D.varsayilanGizli : [];
    var tercih = { genislik: (D.tercih || {}).genislik || {}, sira: [], gizli: (D.tercih || {}).gizli || [] }, gizli = {}, stil = document.getElementById('sgGizliStil');
    if (!D.sunucu) {
        try {
            var y = JSON.parse(localStorage.getItem(D.yerel) || 'null');
            if (y && typeof y === 'object') tercih = { genislik: y.genislik || {}, sira: Array.isArray(y.sira) ? y.sira : [], gizli: Array.isArray(y.gizli) ? y.gizli : [] };
        } catch (x) { /* depolama kapalı */ }
    }
    function basliklar() { return Array.prototype.slice.call(baslik.children); }
    function sutunlar() { return basliklar().map(function (t) { return t.getAttribute('data-col'); }); }
    function ad(th) { return (th.childNodes[0] && th.childNodes[0].textContent || '').trim(); }
    function gizliMi(k) { return !!gizli[k]; }

    var zaman = 0;
    function kaydet() {
        clearTimeout(zaman);
        zaman = setTimeout(function () {
            var j = JSON.stringify({ genislik: tercih.genislik, sira: tercih.sira.length ? tercih.sira : sutunlar(), gizli: tercih.gizli });
            if (!D.sunucu) { try { localStorage.setItem(D.yerel, j); } catch (x) {} return; }
            var v = new FormData();
            v.append('islem', 'tercih_kaydet');
            v.append('anahtar', D.anahtar);
            v.append('deger', j);
            v.append('csrf', sayfa.getAttribute('data-csrf') || '');
            fetch('stok_kaydet.php', { method: 'POST', body: v, headers: { 'X-Requested-With': 'fetch', 'Accept': 'application/json' }, credentials: 'same-origin', keepalive: true })
                .then(function (r) { return r.json(); })
                .then(function (s) { if (!s.ok) throw new Error(s.hata || ''); })
                .catch(function () { try { localStorage.setItem(D.yerel, j); } catch (x) {} });
        }, 450);
    }

    function sirala(govde, hedef) {
        hedef = hedef || sutunlar();
        Array.prototype.forEach.call(govde.rows, function (tr) {
            var c = tr.cells, esit = c.length === hedef.length, m = {}, i;
            for (i = 0; esit && i < c.length; i++) esit = c[i].getAttribute('data-col') === hedef[i];
            if (esit || c.length !== hedef.length) return;
            for (i = 0; i < c.length; i++) m[c[i].getAttribute('data-col')] = c[i];
            hedef.forEach(function (k) { if (m[k]) tr.appendChild(m[k]); });
        });
    }
    function siraUygula(hedef) {
        var m = {}; basliklar().forEach(function (t) { m[t.getAttribute('data-col')] = t; });
        hedef.forEach(function (k) { if (m[k]) baslik.appendChild(m[k]); });
        sirala(T.tBodies[0], hedef);
    }
    function genislikUygula() {
        if (!genis.matches) { T.style.width = ''; basliklar().forEach(function (t) { t.style.width = t.style.minWidth = t.style.maxWidth = ''; }); return; }
        var top = 0;
        basliklar().forEach(function (t) {
            var k = t.getAttribute('data-col'); if (gizli[k]) return;
            var w = tercih.genislik[k] || GEN[k] || 112;
            t.style.width = t.style.minWidth = t.style.maxWidth = w + 'px'; top += w;
        });
        T.style.width = top + 'px';
    }
    function gizliUygula() {
        if (stil) stil.textContent = Object.keys(gizli).map(function (k) { return '#sgListe [data-col="' + k + '"]{display:none}'; }).join('');
        genislikUygula();
        if (window.sgEkran && window.sgEkran.hucreDuzelt) window.sgEkran.hucreDuzelt();
    }
    function varsayilanGen() {
        var k = sutunlar().filter(function (c) { return !gizli[c]; }), top = k.reduce(function (s, c) { return s + (GEN[c] || 112); }, 0);
        var oran = top > 0 ? Math.max(1, (kap.clientWidth - 20) / top) : 1;
        k.forEach(function (c) { if (!tercih.genislik[c]) tercih.genislik[c] = Math.round((GEN[c] || 112) * oran); });
    }
    function hepsiniDaralt() {
        var o = document.createElement('canvas').getContext('2d'), tr = T.tBodies[0].rows;
        basliklar().forEach(function (t, i) {
            var k = t.getAttribute('data-col'), s = getComputedStyle(t), h = tr[0] && getComputedStyle(tr[0].cells[i]), en, j;
            o.font = s.fontWeight + ' ' + s.fontSize + ' ' + s.fontFamily; en = o.measureText(ad(t)).width + 28;
            if (h) {
                o.font = h.fontWeight + ' ' + h.fontSize + ' ' + h.fontFamily;
                for (j = 0; j < tr.length; j++) en = Math.max(en, o.measureText(tr[j].cells[i].textContent).width + 22);
            }
            tercih.genislik[k] = sinirla(Math.ceil(en), 44, 1200);
        });
        genislikUygula(); kaydet();
    }

    /* Genişlik tutacı */
    basliklar().forEach(function (th) {
        var i = document.createElement('i'), k = th.getAttribute('data-col');
        i.className = 'pf-rs'; i.title = 'Sürükleyin: genişlik · Çift tık: hepsini içeriğe göre daralt';
        th.appendChild(i);
        i.addEventListener('dblclick', function (e) { e.stopPropagation(); hepsiniDaralt(); });
        i.addEventListener('pointerdown', function (e) {
            if (e.button !== 0 || !genis.matches) return;
            e.preventDefault(); e.stopPropagation();
            var x0 = e.clientX, w0 = th.getBoundingClientRect().width;
            i.setPointerCapture(e.pointerId); document.body.classList.add('pf-boyutlaniyor');
            function hareket(m) { tercih.genislik[k] = sinirla(Math.round(w0 + m.clientX - x0), 44, 1200); genislikUygula(); }
            function bitti() { i.removeEventListener('pointermove', hareket); i.removeEventListener('pointerup', bitti); i.removeEventListener('pointercancel', bitti); document.body.classList.remove('pf-boyutlaniyor'); kaydet(); }
            i.addEventListener('pointermove', hareket); i.addEventListener('pointerup', bitti); i.addEventListener('pointercancel', bitti);
        });
    });

    /* Sütunlar penceresi */
    var SD = document.getElementById('sgSutunDialog'), SL = SD && SD.querySelector('.pf-sutun-liste');
    function sutunCiz() {
        SL.textContent = '';
        var n = sutunlar().length;
        basliklar().forEach(function (th) {
            var k = th.getAttribute('data-col'), l = document.createElement('label'), c = document.createElement('input'), s = document.createElement('span');
            l.className = 'pf-sutun-satir'; c.type = 'checkbox'; c.checked = !gizli[k]; c.disabled = c.checked && n - Object.keys(gizli).length <= 1; s.textContent = ad(th);
            c.addEventListener('change', function () {
                if (c.checked) delete gizli[k]; else gizli[k] = 1;
                tercih.gizli = Object.keys(gizli); varsayilanGen(); gizliUygula(); kaydet();
                Array.prototype.forEach.call(SL.querySelectorAll('input'), function (x) { x.disabled = x.checked && n - Object.keys(gizli).length <= 1; });
            });
            l.appendChild(c); l.appendChild(s); SL.appendChild(l);
        });
    }
    function sutunAc() { if (!SD || SD.open || !genis.matches) return; sutunCiz(); SD.showModal(); var i = SL.querySelector('input:not(:disabled)'); if (i) i.focus(); }
    if (SD) SD.addEventListener('click', function (e) {
        var b = e.target.closest('[data-sutun]');
        if (e.target === SD || (b && b.getAttribute('data-sutun') === 'kapat')) { SD.close(); return; }
        if (b && b.getAttribute('data-sutun') === 'hepsi') { gizli = {}; tercih.gizli = []; varsayilanGen(); gizliUygula(); kaydet(); sutunCiz(); }
        if (b && b.getAttribute('data-sutun') === 'varsayilan') { gizli = {}; VARS_GIZLI.forEach(function (k) { gizli[k] = 1; }); tercih.gizli = Object.keys(gizli); varsayilanGen(); gizliUygula(); kaydet(); sutunCiz(); }
    });
    baslik.addEventListener('dblclick', function (e) { if (e.target.closest('.pf-rs')) return; e.preventDefault(); sutunAc(); });

    /* Sütun taşıma */
    var S = null;
    function basla(th, x) {
        var r = th.getBoundingClientRect(), g = document.createElement('div'), c = document.createElement('div'), k = th.getAttribute('data-col');
        g.className = 'pf-hayalet'; g.textContent = ad(th); g.style.width = r.width + 'px'; g.style.height = r.height + 'px'; c.className = 'pf-birak';
        document.body.appendChild(g); document.body.appendChild(c); document.body.classList.add('pf-suruklen'); th.classList.add('pf-drag-armed');
        T.querySelectorAll('tbody td[data-col="' + k + '"]').forEach(function (t) { t.classList.add('pf-kol-soluk'); });
        S = { th: th, k: k, g: g, c: c, once: null, dx: x - r.left, x: x, raf: 0 };
        konum(x); kaydirDongu();
    }
    function konum(x) {
        if (!S) return;
        S.x = x; S.g.style.left = (x - S.dx) + 'px'; S.g.style.top = baslik.getBoundingClientRect().top + 'px';
        var gor = basliklar().filter(function (t) { return !gizli[t.getAttribute('data-col')]; }), w = kap.getBoundingClientRect(), i, r, cx;
        if (!gor.length) return;
        S.once = null; cx = gor[gor.length - 1].getBoundingClientRect().right;
        for (i = 0; i < gor.length; i++) { r = gor[i].getBoundingClientRect(); if (x < r.left + r.width / 2) { S.once = gor[i]; cx = r.left; break; } }
        S.son = gor[gor.length - 1];
        S.c.style.left = (sinirla(cx, w.left, w.right - 3) - 1) + 'px'; S.c.style.top = w.top + 'px'; S.c.style.height = kap.clientHeight + 'px';
    }
    function kaydirDongu() {
        if (!S) return;
        var w = kap.getBoundingClientRect();
        if (S.x > w.right - 50) kap.scrollLeft += 14; else if (S.x < w.left + 50) kap.scrollLeft -= 14;
        konum(S.x); S.raf = requestAnimationFrame(kaydirDongu);
    }
    function bitir(uygula) {
        var d = S; if (!d) return;
        cancelAnimationFrame(d.raf); S = null; d.g.remove(); d.c.remove(); document.body.classList.remove('pf-suruklen'); d.th.classList.remove('pf-drag-armed');
        T.querySelectorAll('.pf-kol-soluk').forEach(function (t) { t.classList.remove('pf-kol-soluk'); });
        if (!uygula || d.once === d.th) return;
        var l = sutunlar().filter(function (k) { return k !== d.k; }), i = d.once ? l.indexOf(d.once.getAttribute('data-col')) : l.indexOf(d.son.getAttribute('data-col')) + 1;
        if (!d.once && d.son === d.th) return;
        l.splice(i, 0, d.k);
        if (l.join() === sutunlar().join()) return;
        siraUygula(l); tercih.sira = l; kaydet();
    }
    baslik.addEventListener('pointerdown', function (e) {
        if (e.button !== 0 || !genis.matches || e.target.closest('.pf-rs')) return;
        var th = e.target.closest('th[data-col]'); if (!th) return;
        var x0 = e.clientX, y0 = e.clientY, dok = e.pointerType !== 'mouse', oldu = false, tut = 0;
        function temizle() { clearTimeout(tut); window.removeEventListener('pointermove', hareket); window.removeEventListener('pointerup', bitti); window.removeEventListener('pointercancel', iptal); window.removeEventListener('keydown', tus, true); }
        function hareket(m) {
            if (!oldu) {
                if (dok) { if (Math.abs(m.clientX - x0) > 10 || Math.abs(m.clientY - y0) > 10) temizle(); return; }
                if (Math.abs(m.clientX - x0) < 6) return;
                oldu = true; basla(th, m.clientX); return;
            }
            m.preventDefault(); konum(m.clientX);
        }
        function bitti() { temizle(); bitir(true); }
        function iptal() { temizle(); bitir(false); }
        function tus(k) { if (k.key === 'Escape' && oldu) { k.preventDefault(); k.stopPropagation(); iptal(); } }
        if (dok) tut = setTimeout(function () { oldu = true; basla(th, x0); }, 380);
        window.addEventListener('pointermove', hareket); window.addEventListener('pointerup', bitti); window.addEventListener('pointercancel', iptal); window.addEventListener('keydown', tus, true);
    });

    tercih.gizli.filter(function (k) { return sutunlar().indexOf(k) >= 0; }).forEach(function (k) { gizli[k] = 1; });
    if (Object.keys(gizli).length >= sutunlar().length) gizli = {};
    if (tercih.sira.length) { var mv = sutunlar(), hd = tercih.sira.filter(function (k) { return mv.indexOf(k) >= 0; }); siraUygula(hd.concat(mv.filter(function (k) { return hd.indexOf(k) < 0; }))); }
    if (genis.matches) varsayilanGen();
    if (!D.sunucu || !genis.matches) gizliUygula();
    genis.addEventListener('change', function () { if (genis.matches) varsayilanGen(); genislikUygula(); });

    /* ═════════ Taşınabilir / Boyutlanabilir Pencere ═════════ */
    var K = P.querySelector('.sg-pencere'), cubuk = K.querySelector('.pm-header'), bMax = K.querySelector('[data-pencere="buyut"]'), dok = document.getElementById('sgDok');
    var EN = 680, BOY = 420, YER = 'sgPencereYer', r = null, eski = null, max = false;
    try { var kd = JSON.parse(sessionStorage.getItem(YER) || 'null'); if (kd && kd.r) { r = kd.r; max = !!kd.max; } } catch (x) {}
    function yaz() { try { sessionStorage.setItem(YER, JSON.stringify({ r: r, max: max })); } catch (x) {} }
    function uygula() {
        K.classList.toggle('is-max', max && genis.matches);
        if (bMax) { bMax.textContent = max ? '❐' : '□'; bMax.setAttribute('aria-label', max ? 'Önceki boyut' : 'Tam ekran'); }
        if (!genis.matches || max) { K.style.left = K.style.top = K.style.width = K.style.height = ''; return; }
        K.style.left = Math.round(r.left) + 'px'; K.style.top = Math.round(r.top) + 'px'; K.style.width = Math.round(r.width) + 'px'; K.style.height = Math.round(r.height) + 'px';
    }
    function kis(a) {
        var vw = window.innerWidth, vh = window.innerHeight, w = sinirla(a.width, Math.min(EN, vw - 16), vw), h = sinirla(a.height, Math.min(BOY, vh - 16), vh);
        return { left: sinirla(a.left, Math.min(0, 120 - w), Math.max(0, vw - 120)), top: sinirla(a.top, 0, Math.max(0, vh - 44)), width: w, height: h };
    }
    function ortala() { var vw = window.innerWidth, vh = window.innerHeight, w = Math.min(1260, vw - 28), h = Math.min(860, vh - 24); return kis({ left: (vw - w) / 2, top: (vh - h) / 2, width: w, height: h }); }
    function yerlestir() { if (dok) dok.hidden = true; P.removeAttribute('data-kucuk'); P.classList.toggle('sg-yuzer', genis.matches); K.setAttribute('aria-modal', genis.matches ? 'false' : 'true'); r = r ? kis(r) : ortala(); uygula(); }
    function buyut() { if (!genis.matches) return; if (max) { max = false; r = kis(eski || r || ortala()); } else { eski = r; max = true; } uygula(); yaz(); }
    function kucult() {
        if (P.hidden || !dok) return;
        P.setAttribute('data-kucuk', ''); P.hidden = true; dok.hidden = false;
        var a = K.querySelector('.pm-title'); dok.querySelector('[data-pencere="ac"]').textContent = a ? a.textContent : 'Stok Giriş Fişi';
        kap.focus({ preventScroll: true });
    }
    function geriAc() { P.hidden = false; yerlestir(); K.focus({ preventScroll: true }); }
    function izle(hareket) {
        document.body.classList.add('mk-win-dragging');
        function bitti() { document.body.classList.remove('mk-win-dragging'); window.removeEventListener('pointermove', hareket); window.removeEventListener('pointerup', bitti); window.removeEventListener('pointercancel', bitti); yaz(); }
        window.addEventListener('pointermove', hareket); window.addEventListener('pointerup', bitti); window.addEventListener('pointercancel', bitti);
    }
    cubuk.addEventListener('dblclick', function (e) { if (!e.target.closest('button, a')) buyut(); });
    cubuk.addEventListener('pointerdown', function (e) {
        if (e.button !== 0 || !genis.matches || e.target.closest('button, a')) return;
        e.preventDefault();
        var x0 = e.clientX, y0 = e.clientY, o = r || ortala(), tam = max;
        izle(function (m) {
            var dx = m.clientX - x0, dy = m.clientY - y0;
            if (tam) { if (Math.abs(dx) + Math.abs(dy) < 6) return; tam = max = false; var b = eski || ortala(); o = r = kis({ left: x0 - b.width * (x0 / Math.max(1, window.innerWidth)), top: 0, width: b.width, height: b.height }); }
            r = kis({ left: o.left + dx, top: o.top + dy, width: o.width, height: o.height }); uygula();
        });
    });
    Array.prototype.forEach.call(K.querySelectorAll('.mk-win-rh'), function (h) {
        h.addEventListener('pointerdown', function (e) {
            if (e.button !== 0 || !genis.matches || max) return;
            e.preventDefault();
            var yon = h.getAttribute('data-dir'), x0 = e.clientX, y0 = e.clientY, o = r || ortala();
            izle(function (m) {
                var dx = m.clientX - x0, dy = m.clientY - y0, n = { left: o.left, top: o.top, width: o.width, height: o.height };
                if (yon.indexOf('e') >= 0) n.width = o.width + dx;
                if (yon.indexOf('s') >= 0) n.height = o.height + dy;
                if (yon.indexOf('w') >= 0) { n.width = Math.max(EN, o.width - dx); n.left = o.left + o.width - n.width; }
                if (yon.indexOf('n') >= 0) { n.height = Math.max(BOY, o.height - dy); n.top = Math.max(0, o.top + o.height - n.height); n.height = o.top + o.height - n.top; }
                r = kis(n); uygula();
            });
        });
    });
    document.addEventListener('click', function (e) {
        var b = e.target.closest ? e.target.closest('[data-pencere]') : null; if (!b) return;
        var k = b.getAttribute('data-pencere');
        if (k === 'buyut') buyut();
        else if (k === 'kucult') kucult();
        else if (k === 'ac') geriAc();
        else if (k === 'kapat' && window.sgEkran) { e.preventDefault(); window.sgEkran.kapat(); }
    });
    var rz = 0;
    window.addEventListener('resize', function () { cancelAnimationFrame(rz); rz = requestAnimationFrame(function () { if (!P.hidden) yerlestir(); }); });
    if (!P.hidden) yerlestir();

    window.sgDuzen = { gizliMi: gizliMi, sirala: sirala, yerlestir: yerlestir, dokKapat: function () { if (dok) dok.hidden = true; P.removeAttribute('data-kucuk'); } };
})();
