/* Masaüstü ana sayfa panosu (v744): kümeleri sütunlara dağıtır, satır/ikon boyunu ekrana göre hesaplar (kaydırma yok), favori yuvaları. */
(function () {
    'use strict';
    var pano = document.getElementById('asPano');
    if (!pano) return;
    var alan = document.getElementById('asKumeler'), favAlan = document.getElementById('asFavoriler');
    var kumeler = [].slice.call(alan.querySelectorAll('.as-kume'));
    var MQ = window.matchMedia('(min-width: 900px)');
    var BANT = 22, IC = 6, BOSLUK = 8, SATIR_EN_AZ = 25, SATIR_EN_COK = 60;
    var sonSutun = 0;
    function adet(k) { return k.querySelectorAll('.as-oge').length; }

    /* Büyük kümeden küçüğe, her seferinde en boş sütuna; sütunlar menü sırasıyla dizilir. */
    function dagit(sayi) {
        if (sayi === sonSutun) return;
        sonSutun = sayi;
        var s = [];
        for (var i = 0; i < sayi; i++) s.push({ t: 0, k: [] });
        kumeler.map(function (k, i) { return { e: k, i: i, a: adet(k) + 1 }; })
            .sort(function (a, b) { return b.a - a.a || a.i - b.i; })
            .forEach(function (k) {
                var h = s.reduce(function (x, y) { return y.t < x.t ? y : x; });
                h.t += k.a; h.k.push(k);
            });
        s.forEach(function (x) { x.k.sort(function (a, b) { return a.i - b.i; }); });
        s.sort(function (a, b) { return a.k[0].i - b.k[0].i; });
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
        var ust = pano.getBoundingClientRect().top + window.scrollY;
        var boy = Math.max(200, window.innerHeight - ust - 9);
        var ic = boy - favAlan.offsetHeight - BOSLUK, enKucuk = 1e9, gerek = 0;
        var sutunlar = [].slice.call(alan.children).map(function (d) {
            var ks = [].slice.call(d.children), n = 0;
            ks.forEach(function (k) { n += adet(k); });
            var sabit = ks.length * (BANT + IC) + (ks.length - 1) * BOSLUK, satir = (ic - sabit) / n;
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
