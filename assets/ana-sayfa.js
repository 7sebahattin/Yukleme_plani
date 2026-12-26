/* Masaüstü ana sayfa panosu (v746): kümeleri sütunlara dağıtır, satır/ikon boyunu ekrana göre hesaplar (kaydırma yok), favori yuvaları. */
(function () {
    'use strict';
    var pano = document.getElementById('asPano');
    if (!pano) return;
    var alan = document.getElementById('asKumeler'), favAlan = document.getElementById('asFavoriler');
    var kumeler = [].slice.call(alan.querySelectorAll('.as-kume'));
    var MQ = window.matchMedia('(min-width: 900px)');
    var BANT = 22, IC = 6, BOSLUK = 8, SATIR_EN_AZ = 25, SATIR_EN_COK = 60;
    var sonSutun = 0, duzen = {};
    try { duzen = JSON.parse(pano.dataset.duzen) || {}; } catch (e) {}
    var arac = document.getElementById('asArac'), duzenHata = document.getElementById('asDuzenHata'), otomatik = document.getElementById('asOtomatik');
    function adet(k) { return k.querySelectorAll('.as-oge').length; }

    /* Büyük kümeden küçüğe, her seferinde en boş sütuna; sütunlar menü sırasıyla dizilir. */
    function dagit(sayi) {
        if (sayi === sonSutun) return;
        sonSutun = sayi;
        var s = [];
        for (var i = 0; i < sayi; i++) s.push({ t: 0, k: [] });
        var elle = duzen[sayi], yeri = {};
        if (elle) elle.forEach(function (d, i) { d.forEach(function (x, j) { yeri[x] = [i, j]; }); });
        /* Elle düzende yeri belli kümeler önce; sonradan eklenen küme aşağıda en boş sütunun sonuna düşer. */
        if (elle) kumeler.forEach(function (k, i) {
            var y = yeri[k.dataset.kume];
            if (y) { s[y[0]].t += adet(k) + 1; s[y[0]].k.push({ e: k, i: y[1] }); }
        });
        kumeler.map(function (k, i) { return { e: k, i: i + 100, a: adet(k) + 1 }; })
            .filter(function (k) { return !yeri[k.e.dataset.kume]; })
            .sort(function (a, b) { return b.a - a.a || a.i - b.i; })
            .forEach(function (k) {
                var h = s.reduce(function (x, y) { return y.t < x.t ? y : x; });
                h.t += k.a; h.k.push(k);
            });
        s.forEach(function (x) { x.k.sort(function (a, b) { return a.i - b.i; }); });
        if (!elle) s.sort(function (a, b) { return a.k[0].i - b.k[0].i; });
        alan.textContent = '';
        s.forEach(function (x) {
            var d = document.createElement('div');
            d.className = 'as-sutun';
            x.k.forEach(function (k) { d.appendChild(k.e); });
            alan.appendChild(d);
        });
    }

    function yerlestir() {
        if (!MQ.matches || !kumeler.length) return;
        dagit(Math.min(kumeler.length, Math.max(3, Math.min(6, Math.floor(pano.clientWidth / 135)))));
        otomatik.hidden = !duzen[sonSutun];
        arac.hidden = otomatik.hidden && !duzenHata.textContent;
        var ust = pano.getBoundingClientRect().top + window.scrollY;
        var boy = Math.max(200, window.innerHeight - ust - 9);
        var ic = boy - favAlan.offsetHeight - BOSLUK - (arac.hidden ? 0 : arac.offsetHeight + BOSLUK), enKucuk = 1e9, gerek = 0;
        var sutunlar = [].slice.call(alan.children).map(function (d) {
            var ks = [].slice.call(d.children), n = 0;
            ks.forEach(function (k) { n += adet(k); });
            var sabit = ks.length * (BANT + IC) + (ks.length - 1) * BOSLUK, satir = n ? (ic - sabit) / n : 1e9;
            enKucuk = Math.min(enKucuk, satir);
            gerek = Math.max(gerek, sabit + n * SATIR_EN_AZ);
            return { ks: ks, satir: satir };
        });
        /* Çok alçak pencerede okunmaz boya inmek yerine pano kendi içinde kayar. */
        var kayar = enKucuk < SATIR_EN_AZ;
        if (kayar) enKucuk = SATIR_EN_AZ;
        pano.classList.toggle('as-kayar', kayar);
        pano.style.height = boy + 'px';
        alan.style.flex = kayar ? '0 0 ' + Math.ceil(gerek) + 'px' : '';
        sutunlar.forEach(function (s) {
            s.ks.forEach(function (k) {
                var n = adet(k);
                k.style.flex = s.satir > SATIR_EN_COK ? '0 0 ' + (BANT + IC + n * SATIR_EN_COK) + 'px' : n + ' 1 ' + (BANT + IC) + 'px';
            });
        });
        var satir = Math.min(SATIR_EN_COK, enKucuk);
        pano.style.setProperty('--as-ikon', Math.round(Math.min(44, satir * 0.82)) + 'px');
        pano.style.setProperty('--as-yazi', Math.max(11, Math.min(14, satir * 0.34)).toFixed(1) + 'px');
    }

    /* ── Favoriler ── */
    var favori = [];
    try { favori = JSON.parse(pano.dataset.favori) || []; } catch (e) {}
    var secici = document.getElementById('asSecici'), ara = document.getElementById('asAra'), sonuc = document.getElementById('asSonuc'), hata = document.getElementById('asHata');
    var acikYuva = -1;
    function sayfaBul(href) {
        return [].slice.call(alan.querySelectorAll('.as-oge')).filter(function (a) { return a.getAttribute('href') === href; })[0] || null;
    }
    function dugme(yazi, etiket, is) {
        var b = document.createElement('button');
        b.type = 'button'; b.textContent = yazi; b.title = etiket; b.setAttribute('aria-label', etiket);
        b.addEventListener('click', is);
        return b;
    }
    function favCiz() {
        favAlan.textContent = '';
        for (var i = 0; i < 6; i++) (function (i) {
            var d = document.createElement('div'), s = favori[i] ? sayfaBul(favori[i]) : null;
            d.className = 'as-fav';
            if (s) {
                var ad = s.querySelector('.as-yazi').textContent, is = document.createElement('span');
                d.appendChild(s.cloneNode(true));
                is.className = 'as-fav-islem';
                is.appendChild(dugme('✕', ad + ' favorisini kaldır', function () { kaydet(i, ''); }));
                is.appendChild(dugme('✎', ad + ' favorisini değiştir', function () { ac(i); }));
                d.appendChild(is);
            } else {
                var b = dugme('＋ Favori ekle', (i + 1) + '. sütuna favori ekle', function () { ac(i); });
                b.className = 'as-fav-bos';
                d.appendChild(b);
            }
            favAlan.appendChild(d);
        })(i);
    }
    function hataYaz(m) { hata.textContent = m || ''; hata.hidden = !m; }
    function kaydet(yuva, href) {
        var g = new FormData(), m = document.querySelector('meta[name="csrf-token"]');
        g.append('csrf', m ? m.content : ''); g.append('islem', 'favori'); g.append('yuva', yuva); g.append('href', href);
        fetch('ana_sayfa_tercih.php', { method: 'POST', body: g, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (j) {
                if (!j.ok) throw new Error(j.hata || j.error || 'Favori kaydedilemedi.');
                favori = j.favori; favCiz(); kapat(yuva);
            })
            .catch(function (e) {
                if (secici.hidden) ac(yuva);
                hataYaz(e instanceof SyntaxError || e instanceof TypeError ? 'Favori kaydedilemedi. Sayfayı yenileyip tekrar deneyin.' : e.message);
            });
    }
    function kucuk(s) { return s.toLocaleLowerCase('tr-TR'); }
    function listele() {
        var q = kucuk(ara.value.trim());
        sonuc.textContent = '';
        kumeler.forEach(function (k) {
            var kap = document.createElement('div');
            [].slice.call(k.querySelectorAll('.as-oge')).forEach(function (a) {
                var ad = a.querySelector('.as-yazi').textContent;
                if (q && kucuk(ad).indexOf(q) < 0) return;
                var b = document.createElement('button');
                b.type = 'button';
                [].slice.call(a.children).forEach(function (c) { b.appendChild(c.cloneNode(true)); });
                b.addEventListener('click', function () { kaydet(acikYuva, a.getAttribute('href')); });
                kap.appendChild(b);
            });
            if (!kap.children.length) return;
            var h = document.createElement('h3');
            h.textContent = k.querySelector('h2').textContent;
            sonuc.appendChild(h); sonuc.appendChild(kap);
        });
        if (!sonuc.children.length) sonuc.textContent = 'Bu adda sayfa yok.';
    }
    function ac(yuva) { acikYuva = yuva; ara.value = ''; hataYaz(''); listele(); secici.hidden = false; ara.focus(); }
    function kapat(yuva) {
        secici.hidden = true;
        var d = favAlan.children[yuva];
        if (d) { var o = d.querySelector('a, button'); if (o) o.focus({ preventScroll: true }); }
    }
    /* ── Sürükle-bırak (v748): küme başlığı başka sütuna/sıraya, favori kartı başka yuvaya. Fare 6px, dokunmatik 350ms basılı tutma, Esc vazgeçer. ── */
    var kuyruk = Promise.resolve();
    function gonder(alanlar) {   // sıraya alınır: art arda taşımalar sunucuya karışık varmasın
        var g = new FormData(), m = document.querySelector('meta[name="csrf-token"]');
        g.append('csrf', m ? m.content : '');
        Object.keys(alanlar).forEach(function (k) { g.append(k, alanlar[k]); });
        var is = kuyruk.then(function () { return fetch('ana_sayfa_tercih.php', { method: 'POST', body: g, credentials: 'same-origin' }); })
            .then(function (r) { return r.json(); })
            .then(function (j) { if (!j.ok) throw new Error(j.hata || j.error || 'Düzen kaydedilemedi.'); return j; });
        kuyruk = is.catch(function () {});
        return is;
    }
    function duzenHataYaz(e) {
        duzenHata.textContent = !e ? '' : (e instanceof SyntaxError || e instanceof TypeError ? 'Düzen kaydedilemedi. Sayfayı yenileyip tekrar deneyin.' : e.message);
        yerlestir();
    }
    function duzenKoy(n, yeni) {
        if (yeni) duzen[n] = yeni; else delete duzen[n];
        sonSutun = 0;
        duzenHataYaz(null);
        gonder({ islem: 'duzen', sayi: n, sutunlar: yeni ? JSON.stringify(yeni) : '' }).catch(duzenHataYaz);
    }
    otomatik.addEventListener('click', function () { duzenKoy(sonSutun, null); });

    var tut = null, yutTik = false;
    function kumeHedef(x, y) {
        var en = null, uzak = 1e9;
        [].slice.call(alan.children).forEach(function (d, i) {
            var r = d.getBoundingClientRect(), u = Math.max(r.left - x, x - r.right, 0);
            if (u < uzak) { uzak = u; en = { d: d, i: i, r: r }; }
        });
        var ks = [].slice.call(en.d.children).filter(function (k) { return k !== tut.e; }), j = 0;
        while (j < ks.length) { var r = ks[j].getBoundingClientRect(); if (y < r.top + r.height / 2) break; j++; }
        var ust = j < ks.length ? ks[j].getBoundingClientRect().top - 6 : ks.length ? ks[j - 1].getBoundingClientRect().bottom + 2 : en.r.top;
        return { sutun: en.i, sira: j, kutu: [en.r.left, Math.min(ust, window.innerHeight - 6), en.r.width, 4] };
    }
    function favHedef(x, y) {
        var h = null;
        [].slice.call(favAlan.children).forEach(function (d, i) {
            var r = d.getBoundingClientRect();
            if (x >= r.left && x <= r.right && y >= r.top - 20 && y <= r.bottom + 20) h = { yuva: i, kutu: [r.left, r.top, r.width, r.height] };
        });
        return h;
    }
    function basla() {
        tut.surer = true;
        var r = tut.e.getBoundingClientRect(), g = tut.g = tut.e.cloneNode(true);
        g.classList.add('as-hayalet');
        g.style.width = r.width + 'px'; g.style.height = Math.min(r.height, 180) + 'px';
        tut.dx = tut.x - r.left; tut.dy = tut.y - r.top;
        tut.c = document.createElement('div');
        tut.c.className = 'as-birak' + (tut.fav ? ' as-birak-fav' : '');
        pano.appendChild(g); pano.appendChild(tut.c);
        tut.e.classList.add('as-tasinan');
        document.documentElement.classList.add('as-surukle');
        tasi();
    }
    function tasi() {
        tut.g.style.transform = 'translate(' + (tut.x - tut.dx) + 'px,' + (tut.y - tut.dy) + 'px)';
        if (pano.classList.contains('as-kayar')) {
            var p = pano.getBoundingClientRect();
            if (tut.y > p.bottom - 30) pano.scrollTop += 14; else if (tut.y < p.top + 30) pano.scrollTop -= 14;
        }
        tut.h = tut.fav ? favHedef(tut.x, tut.y) : kumeHedef(tut.x, tut.y);
        tut.c.hidden = !tut.h;
        if (tut.h) ['left', 'top', 'width', 'height'].forEach(function (k, i) { tut.c.style[k] = tut.h.kutu[i] + 'px'; });
    }
    function bitir(birak) {
        if (!tut) return;
        var t = tut; tut = null;
        clearTimeout(t.zaman);
        if (!t.surer) return;
        t.g.remove(); t.c.remove();
        t.e.classList.remove('as-tasinan');
        document.documentElement.classList.remove('as-surukle');
        yutTik = true;   // bırakınca oluşan tık sayfa açmasın (sonraki basışta sıfırlanır)
        if (!birak || !t.h) return;
        if (t.fav) {
            if (t.h.yuva === t.yuva) return;
            var eski = favori.slice(), yeni = favori.slice();
            yeni[t.yuva] = favori[t.h.yuva] || ''; yeni[t.h.yuva] = favori[t.yuva];
            favori = yeni; favCiz(); duzenHataYaz(null);
            gonder({ islem: 'favori_tasi', yuva: t.yuva, hedef: t.h.yuva }).catch(function (e) { favori = eski; favCiz(); duzenHataYaz(e); });
            return;
        }
        var oku = function (d) { return [].slice.call(d.children).map(function (k) { return k.dataset.kume; }); };
        var once = [].slice.call(alan.children).map(oku), ad = t.e.dataset.kume;
        var sonra = once.map(function (d) { return d.filter(function (x) { return x !== ad; }); });
        sonra[t.h.sutun].splice(t.h.sira, 0, ad);
        if (JSON.stringify(once) !== JSON.stringify(sonra)) duzenKoy(sonSutun, sonra);
    }
    window.addEventListener('pointerdown', function () { yutTik = false; }, true);
    window.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') yutTik = false; }, true);
    pano.addEventListener('pointerdown', function (e) {
        if (tut || e.button || !e.isPrimary || !e.target.closest) return;
        var f = e.target.closest('.as-fav > .as-oge'), h = e.target.closest('.as-kume > h2');
        if (!f && !h) return;
        var kutu = f ? f.parentNode : h.parentNode;
        tut = { e: kutu, fav: !!f, yuva: f ? [].indexOf.call(favAlan.children, kutu) : -1, id: e.pointerId, x: e.clientX, y: e.clientY, x0: e.clientX, y0: e.clientY, dok: e.pointerType === 'touch' };
        if (tut.dok) tut.zaman = setTimeout(basla, 350);
        else if (h) e.preventDefault();   // yazı seçilmesin
    });
    document.addEventListener('pointermove', function (e) {
        if (!tut || e.pointerId !== tut.id) return;
        tut.x = e.clientX; tut.y = e.clientY;
        if (tut.surer) return tasi();
        var uzak = Math.max(Math.abs(tut.x - tut.x0), Math.abs(tut.y - tut.y0));
        if (tut.dok ? uzak > 10 : uzak >= 6) { if (tut.dok) bitir(false); else basla(); }
    });
    document.addEventListener('pointerup', function (e) { if (tut && e.pointerId === tut.id) bitir(true); });
    document.addEventListener('pointercancel', function () { bitir(false); });
    window.addEventListener('blur', function () { bitir(false); });
    window.addEventListener('resize', function () { bitir(false); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') bitir(false); });
    document.addEventListener('touchmove', function (e) { if (tut && tut.surer) e.preventDefault(); }, { passive: false });
    pano.addEventListener('contextmenu', function (e) { if (tut && tut.dok) e.preventDefault(); });
    pano.addEventListener('dragstart', function (e) { if (e.target.closest && e.target.closest('.as-fav')) e.preventDefault(); });
    window.addEventListener('click', function (e) { if (yutTik) { yutTik = false; e.preventDefault(); e.stopPropagation(); } }, true);

    ara.addEventListener('input', listele);
    secici.addEventListener('click', function (e) { if (e.target === secici || e.target.closest('[data-as-kapat]')) kapat(acikYuva); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !secici.hidden) kapat(acikYuva); });

    favCiz();
    yerlestir();
    window.addEventListener('resize', yerlestir);
    /* Üstteki bildirim kapanınca/yer değiştirince yeniden sığdır. */
    if (window.ResizeObserver) [].slice.call(pano.parentNode.children).forEach(function (e) {
        if (e.classList.contains('flash')) new ResizeObserver(yerlestir).observe(e);
    });
})();
