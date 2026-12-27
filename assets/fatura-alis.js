/* =========================================================
   assets/fatura-alis.js — v750: Alış ve Satış Faturaları'nda tek liste + fatura penceresi (config/fatura_alis_liste.php). fatura.js'ten SONRA yüklenir, ona dokunmaz.
   Palet fişi gibi (kullanıcı 27.12.2026): tek tık hücreyi seçer, çift tık / Enter / F4 faturayı açar; oklar hücre gezdirir, Boşluk (ya da Bul) seçili sütunda arama penceresini açar, F2 yeni fatura.
   Telefonda (768 altı) dokununca fatura açılır. Pencere ?parca=detay ile dolar; adres çubuğu ?id= / ?sebo= olur, Geri tuşu pencereyi kapatır.
   Script çalışmazsa satırdaki Belge No bağı aynı pencereyi sunucuda açık çizer, kapatma düğmesi de gerçek bağdır.
   v756: pencere masaüstünde listeyi kilitlemez (taşıma / boyut: assets/fatura-liste-duzen.js); süzgeç, sayfa ve kayıt sonrası liste ?parca=liste ile yerinde yenilenir, sayfa baştan yüklenmez.
   v752: düzeltilebilir satır masaüstünde doğrudan düzenlenebilir açılır (?duzenle=1; assets/fatura-alis-duzenle.js).
   Hiçbir yazma yapmaz; içerik yalnız kendi sayfamızın kısmi yanıtından gelir (DOMParser ile çözülür).
   ========================================================= */
(function () {
    'use strict';
    var KOK = document.getElementById('fatura'), P = document.getElementById('ftAlPencere'), T = document.getElementById('ftAlListe');
    if (!KOK || !P || !T) return;
    var govde = P.querySelector('[data-al-govde]'), kutu = P.querySelector('.ft-al-pencere'), carpi = P.querySelector('.pm-close'), listeUrl = carpi.getAttribute('href'), Y = window.ftDuzen || null;
    var acan = null, istek = 0, kaydir = T.closest('.ft-al-kaydir'), genis = matchMedia('(min-width: 768px)'), KOL = 'cari_unvan', REF = (document.getElementById('fatura') || T).getAttribute('data-ref-ad') || 'sebo', ANAHTAR = 'ftAlKol', atla = false;

    function satirlar() { return Array.prototype.slice.call(T.querySelectorAll('tbody tr[data-al-satir]')); }
    function secili() { return T.querySelector('tr[aria-selected="true"]'); }
    function acikMi() { return !P.hidden; }
    function kucukMu() { return P.hasAttribute('data-kucuk'); }                 // altta bekleyen (küçültülmüş) pencere
    /* Tuşlar pencereye mi ait? Masaüstünde pencere açıkken liste de kullanılır: odak listedeyse listenindir. */
    function penceredeMi() { return acikMi() && !(genis.matches && kaydir && kaydir.contains(document.activeElement)); }
    function baskaModal() { return !!document.querySelector('.pm-overlay:not([hidden]):not(#ftAlPencere)'); }

    /* ── Seçili satır + alt şerit ── */
    function seritYaz(tr) {
        var a = document.querySelector('[data-al-aciklama]'), v = document.querySelector('[data-al-veresiye]'), o = ((tr && tr.getAttribute('data-odeme')) || '').split('|');
        if (a) a.textContent = (tr && tr.getAttribute('data-aciklama')) || '—';
        document.querySelectorAll('[data-al-odeme]').forEach(function (x, i) { x.textContent = o[i] || '—'; });
        if (v) v.hidden = !(tr && tr.hasAttribute('data-veresiye'));
    }
    function hucre() { return T.querySelector('td.ft-al-hucre'); }
    function hucreler(tr) { return Array.prototype.filter.call(tr.cells, function (c) { return !Y || !Y.gizliMi(c.getAttribute('data-col')); }); }
    /* Satırı ve hücresini seçer. kol: sütun adı (boşsa en son seçili sütun). */
    function sec(tr, kaydirsin, kol) {
        satirlar().forEach(function (x) { x.setAttribute('aria-selected', x === tr ? 'true' : 'false'); });
        var e = hucre(); if (e) e.classList.remove('ft-al-hucre');
        seritYaz(tr);
        if (!tr) return;
        if (kol) { KOL = kol; try { sessionStorage.setItem(ANAHTAR, kol); } catch (x) { /* özel pencere */ } }
        var td = tr.querySelector('td[data-col="' + KOL + '"]') || tr.cells[0];
        if (Y && Y.gizliMi(td.getAttribute('data-col'))) td = hucreler(tr)[0] || td;   // seçili sütun gizlenmiş
        td.classList.add('ft-al-hucre');
        if (kaydirsin) { try { td.scrollIntoView({ block: 'nearest', inline: 'nearest' }); } catch (x) { /* eski tarayıcı */ } }
    }
    function odakla() { if (kaydir) kaydir.focus({ preventScroll: true }); }
    function adresSatiri() {
        var q = new URLSearchParams(location.search), id = q.get('id'), sb = q.get(REF);
        if (!id && !sb) return null;
        return satirlar().filter(function (tr) { return id ? tr.getAttribute('data-id') === id : tr.getAttribute('data-sebo-ref') === sb; })[0] || null;
    }

    /* ── Bul: seçili hücrenin sütununda süzgeç (palet fişindeki pencere; süzme sunucuda, bütün sayfalarda) ── */
    var B = document.getElementById('ftAlBul'), bKol = B && B.querySelector('[data-bul-kol]'), bMod = B && B.querySelector('[data-bul-mod]'), bMetin = B && B.querySelector('[data-bul-metin]');
    var sorgu = {}; try { sorgu = JSON.parse(B.getAttribute('data-sorgu')) || {}; } catch (x) { sorgu = {}; }
    function tarihMod() { return bMod.value === 'itibaren' || bMod.value === 'kadar'; }
    function bulMetinDurumu() {
        var kapali = bMod.value === 'bos' || bMod.value === 'dolu', tur = tarihMod() ? 'date' : 'text';
        if (bMetin.type !== tur) { bMetin.value = ''; bMetin.type = tur; }
        bMetin.disabled = kapali; if (kapali) bMetin.value = '';
    }
    function bulKolDurumu() {
        var k = bKol.value, tarih = k === 'tarih', her = k === '*', var_ = (sorgu.k || {})[k];
        Array.prototype.forEach.call(bMod.options, function (o) {
            var gizli = her ? o.value !== 'akilli' : !!o.getAttribute('data-yalniz') && !tarih;
            o.hidden = gizli; o.disabled = gizli;
        });
        bMetin.type = 'text'; bMod.value = 'akilli'; bMetin.value = her ? sorgu.ara || '' : '';
        if (tarih && !var_ && (sorgu.bas || sorgu.bit)) { bMod.value = sorgu.bas ? 'itibaren' : 'kadar'; bulMetinDurumu(); bMetin.value = sorgu.bas || sorgu.bit; }
        if (var_) { var i = var_.indexOf(':'); bMod.value = var_.slice(0, i); bulMetinDurumu(); bMetin.value = var_.slice(i + 1); }
        bulMetinDurumu();
    }
    function bulAc() {
        if (!B || B.open || (acikMi() && !genis.matches)) return;
        var h = hucre();
        bKol.value = h ? h.getAttribute('data-col') : KOL;
        if (!bKol.value) bKol.value = 'cari_unvan';
        bulKolDurumu(); B.showModal();
        setTimeout(function () { (bMetin.disabled ? bMod : bMetin).focus(); if (!bMetin.disabled && bMetin.type === 'text') bMetin.select(); }, 30);
    }
    function adresKur(q) {
        var p = new URLSearchParams();
        Object.keys(q).forEach(function (a) {
            if (a === 'k') Object.keys(q.k || {}).forEach(function (c) { p.set('k[' + c + ']', q.k[c]); });
            else if (q[a] !== '' && q[a] != null) p.set(a, q[a]);
        });
        var t = p.toString();
        return location.pathname + (t ? '?' + t : '');
    }
    function bulUygula() {
        var k = bKol.value, mod = bMod.value, metin = bMetin.value.trim(), q = JSON.parse(JSON.stringify(sorgu));
        q.k = q.k && !Array.isArray(q.k) ? q.k : {};
        if (k === '*') q.ara = metin;
        else if (k === 'tarih' && tarihMod()) { q[mod === 'itibaren' ? 'bas' : 'bit'] = metin; q.donem = ''; delete q.k.tarih; }
        else if (mod === 'bos' || mod === 'dolu' || metin !== '') q.k[k] = mod + ':' + metin;
        else { delete q.k[k]; if (k === 'tarih') { q.bas = ''; q.bit = ''; q.donem = ''; } }
        if (k !== '*') { try { sessionStorage.setItem(ANAHTAR, k); } catch (x) { /* özel pencere */ } }
        B.close(); listeAc(adresKur(q));
    }
    if (B) {
        bKol.addEventListener('change', function () { bulKolDurumu(); if (!bMetin.disabled) bMetin.focus(); });
        bMod.addEventListener('change', function () { bulMetinDurumu(); if (!bMetin.disabled) bMetin.focus(); });
        B.querySelector('[data-bul-iptal]').addEventListener('click', function () { B.close(); });
        B.addEventListener('close', odakla);
        B.addEventListener('keydown', function (e) { if (e.key === 'Enter' && e.target.tagName !== 'BUTTON') { e.preventDefault(); bulUygula(); } });
        B.querySelector('form').addEventListener('submit', function (e) { e.preventDefault(); bulUygula(); });
        B.addEventListener('click', function (e) { if (e.target === B) B.close(); });
    }

    /* ── Listeyi yerinde yeniler (süzgeç, sayfa, kayıt sonrası). Olmazsa sayfa normal açılır. ── */
    var listeNo = 0;
    function degisen(kapsam, yeni, s) {
        var e = kapsam.querySelector(s), y = yeni.querySelector(s);
        if (e && y) e.replaceWith(document.importNode(y, true)); else if (e) e.remove(); else if (y && s === '#ftSonucYok') kaydir.after(document.importNode(y, true));
    }
    function listeYukle(url, secenek) {
        var no = ++listeNo, L = document.getElementById('ftListeKol'), o = secenek || {}, eski = secili(), anahtar = o.anahtar || (eski ? (eski.getAttribute('data-id') ? 'id:' + eski.getAttribute('data-id') : 'sebo:' + eski.getAttribute('data-sebo-ref')) : '');
        L.setAttribute('aria-busy', 'true');
        return fetch(url + (url.indexOf('?') < 0 ? '?' : '&') + 'parca=liste', { headers: { 'X-Requested-With': 'fetch', 'Accept': 'text/html' }, credentials: 'same-origin' })
            .then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.text(); })
            .then(function (h) {
                if (no !== listeNo) return;
                var d = new DOMParser().parseFromString(h, 'text/html'), y = d.getElementById('ftListeKol'), g = y && y.querySelector('#ftAlListe tbody');
                if (!g) throw new Error('liste yok');
                g = document.importNode(g, true); if (Y) Y.sirala(g);
                T.tBodies[0].replaceWith(g);
                kaydir.hidden = y.querySelector('.ft-al-kaydir').hidden; if (!o.yerinde) kaydir.scrollTop = 0;
                ['.ft-al-arac', '#ftSonucYok', '.ft-al-alt'].forEach(function (s) { degisen(L, y, s); });
                Array.prototype.forEach.call(y.querySelectorAll('#ftAlListe thead th'), function (th) {
                    var e = T.querySelector('thead th[data-col="' + th.getAttribute('data-col') + '"]'); if (!e) return;
                    if (th.hasAttribute('data-suzulu')) { e.setAttribute('data-suzulu', ''); e.title = th.title; } else { e.removeAttribute('data-suzulu'); e.removeAttribute('title'); }
                });
                try { sorgu = JSON.parse(y.querySelector('#ftAlBul').getAttribute('data-sorgu')) || {}; } catch (x) { sorgu = {}; }
                listeUrl = url; window.ftAl.listeUrl = url; carpi.setAttribute('href', url);
                L.removeAttribute('aria-busy');
                var p = anahtar.split(':'), tr = p[1] ? T.querySelector('tr[data-al-satir][' + (p[0] === 'sebo' ? 'data-sebo-ref' : 'data-id') + '="' + parseInt(p[1], 10) + '"]') : null;
                if (genis.matches) sec(tr || satirlar()[0] || null, !!tr);
            })
            .catch(function () { if (no === listeNo) location.assign(url); });
    }
    /* Kullanıcı süzgeci / sayfayı değiştirdi: adres de değişir, Geri tuşu önceki listeyi getirir. */
    function listeAc(url) {
        if (acikMi() || kucukMu()) { if (!birak()) return; P.removeAttribute('data-kucuk'); gizle(); history.replaceState(null, '', url); } else history.pushState(null, '', url);
        listeYukle(url).then(function () { if (genis.matches) odakla(); });
    }
    document.getElementById('ftListeKol').addEventListener('click', function (e) {
        var a = e.target.closest ? e.target.closest('#ftAlSuzgecler a, .ft-al-sayfalar a, #ftSonucYok > a') : null;
        if (!a || e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey) return;
        e.preventDefault(); listeAc(a.getAttribute('href'));
    });

    /* ── Pencere ── */
    function goster() {
        P.hidden = false; if (!genis.matches) document.body.classList.add('ft-al-kilit'); KOK.setAttribute('data-sayfa', 'detay');
        if (Y) Y.yerlestir();
    }
    function gizle() {
        istek++; govde.textContent = '';
        if (Y) Y.dokKapat();
        P.hidden = true; document.body.classList.remove('ft-al-kilit'); KOK.setAttribute('data-sayfa', 'liste');
        var a = acan; acan = null;
        if (genis.matches) odakla(); else if (a && document.contains(a)) a.focus({ preventScroll: true });
    }
    function yukle(url, it) {
        var no = ++istek;
        govde.textContent = '';
        var b = document.createElement('p'); b.className = 'ft-al-bekle'; b.setAttribute('role', 'status'); b.textContent = KOK.getAttribute('data-sinif') === 'irsaliye' ? 'İrsaliye açılıyor…' : 'Fatura açılıyor…'; govde.appendChild(b);
        goster(); kutu.focus({ preventScroll: true });
        return fetch(url + (url.indexOf('?') < 0 ? '?' : '&') + 'parca=detay', { headers: { 'X-Requested-With': 'fetch', 'Accept': 'text/html' }, credentials: 'same-origin' })
            .then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.text(); })
            .then(function (h) {
                if (no !== istek) return;
                var d = new DOMParser().parseFromString(h, 'text/html').getElementById('ftDetay');
                if (!d) throw new Error('detay yok');
                govde.textContent = ''; govde.appendChild(document.importNode(d, true)); govde.scrollTop = 0;
                if (it) history.pushState({ ftAl: 1 }, '', url);
            })
            .catch(function () { if (no === istek) location.assign(url); });
    }
    function ac(tr) {
        if ((acikMi() || kucukMu()) && !birak()) return;
        sec(tr, true);
        acan = tr.querySelector('a[href]');
        var u = tr.getAttribute('data-url');
        if (tr.hasAttribute('data-dz') && genis.matches) u += (u.indexOf('?') < 0 ? '?' : '&') + 'duzenle=1';
        gec(u);   // v752: masaüstünde çift tık doğrudan düzenlenebilir açar
    }
    /* v752: düzenleme penceresinde kaydedilmemiş değişiklik varsa sorar (assets/fatura-alis-duzenle.js). */
    function birak() { return !window.ftAl.birakilsinMi || window.ftAl.birakilsinMi(); }
    /* Açık pencerede başka görünüme geçer (Düzelt / F2 / başka satır); geri tuşu listeye döner. */
    function degistir(url) { if (birak()) gec(url); }
    function gec(url) {
        if (!acikMi() && !kucukMu()) { yukle(url, true); return; }
        govde.textContent = '';
        if (history.state && history.state.ftAl) { history.replaceState({ ftAl: 1 }, '', url); yukle(url, false); } else yukle(url, true);
    }
    function kapat() {
        if (!birak()) return;
        govde.textContent = '';   // soruldu: geri dönüşte yeniden sorulmaz
        if (history.state && history.state.ftAl) { history.back(); return; }
        history.replaceState(null, '', listeUrl); gizle();
    }

    T.addEventListener('click', function (e) {
        var tr = e.target.closest ? e.target.closest('tr[data-al-satir]') : null;
        if (!tr || e.button !== 0) return;
        var td = e.target.closest('td'), a = e.target.closest('a');
        if (a && (e.ctrlKey || e.metaKey || e.shiftKey)) return;             // yeni sekme: tarayıcının işi
        e.preventDefault();
        if (!genis.matches) { ac(tr); return; }                             // telefon: dokununca açılır
        sec(tr, false, td ? td.getAttribute('data-col') : ''); odakla();
    });
    T.addEventListener('dblclick', function (e) {
        var tr = e.target.closest ? e.target.closest('tr[data-al-satir]') : null;
        if (tr && genis.matches) { e.preventDefault(); ac(tr); }
    });
    document.addEventListener('click', function (e) { if (e.target.closest && e.target.closest('[data-al-bul]')) bulAc(); });
    /* Pencerede kalem satırı seçimi: oranlar ortadaki "seçili satır" kutularına yazılır. */
    function kalemSec(tr) {
        Array.prototype.forEach.call(govde.querySelectorAll('tr[data-al-kalem]'), function (x) { x.setAttribute('aria-selected', x === tr ? 'true' : 'false'); });
        var bos = { 'kar-orani': '', 'tev-kod': '', 'a-kunye': '', 's-kunye': '', kdv: '0,00' };
        ['kar-orani', 'tev-kod', 'a-kunye', 's-kunye', 'isk1', 'rusum-oran', 'kdv-oran', 'kdv'].forEach(function (k) { var y = govde.querySelector('[data-al-s-' + k + ']'); if (y && !y.firstElementChild) y.textContent = tr.getAttribute('data-' + k) || (k in bos ? bos[k] : '0'); });
    }
    govde.addEventListener('click', function (e) { var tr = e.target.closest ? e.target.closest('tr[data-al-kalem]') : null; if (tr) kalemSec(tr); });
    P.addEventListener('click', function (e) {
        var k = e.target.closest ? e.target.closest('[data-al-kapat]') : null;
        if (!k && (e.target !== P || genis.matches)) return;
        if (k && (e.ctrlKey || e.metaKey || e.shiftKey)) return;
        e.preventDefault(); kapat();
    });
    window.addEventListener('popstate', function () {
        if (atla) { atla = false; return; }
        if ((acikMi() || kucukMu()) && !birak()) { atla = true; history.forward(); return; }   // Geri tuşu: değişiklik bırakılmadı, pencere yerinde kalır
        var tr = adresSatiri(), q = new URLSearchParams(location.search);
        if (q.get('id') || q.get(REF) || q.get('duzenle')) { if (tr) sec(tr, true); yukle(location.href, false); } else {
            var u = location.pathname + location.search;
            if (acikMi() || kucukMu()) gizle();
            if (u !== new URL(listeUrl, location.href).pathname + new URL(listeUrl, location.href).search) listeYukle(u);
        }
    });
    document.addEventListener('keydown', function (e) {
        if (e.defaultPrevented || baskaModal() || document.querySelector('dialog[open]')) return;
        if (e.key === 'F2' && !e.repeat) { if (penceredeMi() && window.ftAl.satirEkle && window.ftAl.satirEkle()) { e.preventDefault(); return; } var y = document.querySelector('[data-yeni-belge]'); if (y) { e.preventDefault(); if (y.href.indexOf('duzenle=yeni') > 0) degistir(y.getAttribute('href')); else if (birak()) location.assign(y.href); } return; }
        if (penceredeMi()) {
            if (e.key === 'Escape') { e.preventDefault(); kapat(); return; }
            if (e.key !== 'Tab' || genis.matches) return;
            var od = Array.prototype.filter.call(P.querySelectorAll('button, input:not([type=hidden]), select, textarea, a[href], summary'), function (x) { return !x.disabled && x.getClientRects().length; });
            if (!od.length) return;
            var i = od.indexOf(document.activeElement);
            if (e.shiftKey && i <= 0) { e.preventDefault(); od[od.length - 1].focus(); }
            else if (!e.shiftKey && i === od.length - 1) { e.preventDefault(); od[0].focus(); }
            return;
        }
        var a = document.activeElement;
        if (a && a !== document.body && a.closest && a.closest('input, select, textarea, button, summary, [contenteditable="true"]')) return;
        if (a && a.closest && a.closest('a') && !T.contains(a)) return;     // başka bir bağ odakta: Enter / Boşluk onun
        if (e.key === ' ' && !e.repeat && !e.ctrlKey && !e.metaKey && !e.altKey) { e.preventDefault(); bulAc(); return; }
        var tr = secili(), h = hucre();
        if ((e.ctrlKey || e.metaKey) && (e.key === 'c' || e.key === 'C') && h && !String(window.getSelection ? window.getSelection() : '')) {
            if (navigator.clipboard) { e.preventDefault(); navigator.clipboard.writeText(h.textContent.trim()).catch(function () { /* izin yok */ }); }
            return;
        }
        if (e.ctrlKey || e.metaKey || e.altKey) return;
        var l = satirlar(); if (!l.length) return;
        if ((e.key === 'Enter' || e.key === 'F4') && tr) { e.preventDefault(); ac(tr); return; }
        var j = l.indexOf(tr), yon = { ArrowDown: 1, ArrowUp: -1, PageDown: 15, PageUp: -15 }[e.key];
        if (yon) { e.preventDefault(); sec(l[Math.max(0, Math.min(l.length - 1, j + yon))], true); odakla(); return; }
        if (!tr || !genis.matches) return;
        var c = hucreler(tr), i2 = c.indexOf(h), n = -1;
        if (e.key === 'ArrowRight') n = Math.min(c.length - 1, i2 + 1); else if (e.key === 'ArrowLeft') n = Math.max(0, i2 - 1); else if (e.key === 'Home') n = 0; else if (e.key === 'End') n = c.length - 1;
        if (n >= 0) { e.preventDefault(); sec(tr, true, c[n].getAttribute('data-col')); odakla(); }
    }, true);   // yakalama: üstteki iptal penceresi Esc ile kapanırken bu pencere de kapanmasın (fatura.js'ten ÖNCE bakılır)

    window.ftAl = { kapat: kapat, degistir: degistir, sec: sec, kalemSec: kalemSec, listeUrl: listeUrl, listeYukle: listeYukle, gizle: gizle, hucreDuzelt: function () { var t = secili(), h = hucre(); if (t && h && Y && Y.gizliMi(h.getAttribute('data-col'))) sec(t, false); } };
    /* Üst çubuktaki F2 - Ekle ve boş listedeki düğme aynı pencerede açılır. */
    document.addEventListener('click', function (e) {
        var a = e.target.closest ? e.target.closest('a[data-yeni-belge], a[href*="duzenle=yeni"]') : null;
        if (!a || P.contains(a) || e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || a.getAttribute('href').indexOf('duzenle=yeni') < 0) return;
        e.preventDefault(); degistir(a.getAttribute('href'));
    });

    /* Açılışta ilk satırın (varsa adresteki faturanın) hücresi seçili gelir; sütun bu oturumda en son seçilendir. */
    try { KOL = sessionStorage.getItem(ANAHTAR) || KOL; } catch (x) { /* özel pencere */ }
    if (genis.matches) sec(secili() || satirlar()[0] || null, !!secili());
    /* Doğrudan ?id= / ?sebo= ile gelindi: pencere sunucuda açık çizildi. */
    if (acikMi()) { if (!genis.matches) document.body.classList.add('ft-al-kilit'); acan = secili() ? secili().querySelector('a[href]') : null; kutu.focus({ preventScroll: true }); }
    else if (genis.matches && (!document.activeElement || document.activeElement === document.body)) odakla();
})();
