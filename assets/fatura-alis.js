/* =========================================================
   assets/fatura-alis.js — v750: Alış Faturaları tek liste + fatura penceresi (config/fatura_alis_liste.php). fatura.js'ten SONRA yüklenir, ona dokunmaz.
   Satıra tıklama / ↑ ↓ + Enter → pencere (?parca=detay); adres çubuğu ?id= / ?sebo= olur, Geri tuşu pencereyi kapatır.
   Script çalışmazsa satırdaki Belge No bağı aynı pencereyi sunucuda açık çizer, kapatma düğmesi de gerçek bağdır.
   Hiçbir yazma yapmaz; içerik yalnız kendi sayfamızın kısmi yanıtından gelir (DOMParser ile çözülür).
   ========================================================= */
(function () {
    'use strict';
    var KOK = document.getElementById('fatura'), P = document.getElementById('ftAlPencere'), T = document.getElementById('ftAlListe');
    if (!KOK || !P || !T) return;
    var govde = P.querySelector('[data-al-govde]'), kutu = P.querySelector('.ft-al-pencere'), listeUrl = P.querySelector('.pm-close').getAttribute('href');
    var acan = null, istek = 0;

    function satirlar() { return Array.prototype.slice.call(T.querySelectorAll('tbody tr[data-al-satir]')); }
    function secili() { return T.querySelector('tr[aria-selected="true"]'); }
    function acikMi() { return !P.hidden; }
    function baskaModal() { return !!document.querySelector('.pm-overlay:not([hidden]):not(#ftAlPencere)'); }

    /* ── Seçili satır + alt şerit ── */
    function seritYaz(tr) {
        var a = document.querySelector('[data-al-aciklama]'), o = document.querySelector('[data-al-odeme]');
        if (a) a.textContent = (tr && tr.getAttribute('data-aciklama')) || '—';
        if (o) o.textContent = (tr && tr.getAttribute('data-odeme')) || '—';
    }
    function sec(tr, kaydir) {
        satirlar().forEach(function (x) { x.setAttribute('aria-selected', x === tr ? 'true' : 'false'); });
        seritYaz(tr);
        if (tr && kaydir) { try { tr.scrollIntoView({ block: 'nearest' }); } catch (x) { /* eski tarayıcı */ } }
    }
    function adresSatiri() {
        var q = new URLSearchParams(location.search), id = q.get('id'), sb = q.get('sebo');
        if (!id && !sb) return null;
        return satirlar().filter(function (tr) { return id ? tr.getAttribute('data-id') === id : tr.getAttribute('data-sebo-ref') === sb; })[0] || null;
    }

    /* ── Süzgeç paneli ("Süz") ── */
    var S = document.getElementById('ftAlSuz');
    function suzKapat(odak) { if (S && S.open) { S.open = false; if (odak) S.querySelector('summary').focus(); } }
    if (S) {
        S.addEventListener('toggle', function () { var ar = document.getElementById('ftArama'); if (S.open && ar && matchMedia('(min-width: 768px)').matches) ar.focus(); });
        document.addEventListener('click', function (e) { if (S.open && !S.contains(e.target)) S.open = false; });
    }

    /* ── Pencere ── */
    function goster() {
        P.hidden = false; document.body.classList.add('ft-al-kilit'); KOK.setAttribute('data-sayfa', 'detay');
    }
    function gizle() {
        istek++;
        P.hidden = true; document.body.classList.remove('ft-al-kilit'); KOK.setAttribute('data-sayfa', 'liste');
        var a = acan; acan = null;
        if (a && document.contains(a)) a.focus({ preventScroll: true });
    }
    function yukle(url, it) {
        var no = ++istek;
        govde.textContent = '';
        var b = document.createElement('p'); b.className = 'ft-al-bekle'; b.setAttribute('role', 'status'); b.textContent = 'Fatura açılıyor…'; govde.appendChild(b);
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
        sec(tr, false);
        acan = tr.querySelector('a[href]');
        yukle(tr.getAttribute('data-url'), true);
    }
    function kapat() {
        if (history.state && history.state.ftAl) { history.back(); return; }
        history.replaceState(null, '', listeUrl); gizle();
    }

    T.addEventListener('click', function (e) {
        var tr = e.target.closest ? e.target.closest('tr[data-al-satir]') : null;
        if (!tr || e.button !== 0) return;
        var a = e.target.closest('a');
        if (a && (e.ctrlKey || e.metaKey || e.shiftKey)) return;             // yeni sekme: tarayıcının işi
        if (!a && String(window.getSelection ? window.getSelection() : '')) return;   // metin seçiyor
        e.preventDefault(); ac(tr);
    });
    T.addEventListener('mouseover', function (e) { var tr = e.target.closest ? e.target.closest('tr[data-al-satir]') : null; if (tr) seritYaz(tr); });
    T.addEventListener('mouseleave', function () { seritYaz(secili()); });
    P.addEventListener('click', function (e) {
        var k = e.target.closest ? e.target.closest('[data-al-kapat]') : null;
        if (e.target !== P && !k) return;
        if (k && (e.ctrlKey || e.metaKey || e.shiftKey)) return;
        e.preventDefault(); kapat();
    });
    window.addEventListener('popstate', function () {
        var tr = adresSatiri(), q = new URLSearchParams(location.search);
        if (q.get('id') || q.get('sebo')) { if (tr) sec(tr, true); yukle(location.href, false); } else if (acikMi()) gizle(); else location.reload();
    });
    document.addEventListener('keydown', function (e) {
        if (e.defaultPrevented || baskaModal()) return;
        if (acikMi()) {
            if (e.key === 'Escape') { e.preventDefault(); kapat(); return; }
            if (e.key !== 'Tab') return;
            var od = Array.prototype.filter.call(P.querySelectorAll('button, input:not([type=hidden]), select, textarea, a[href], summary'), function (x) { return !x.disabled && x.getClientRects().length; });
            if (!od.length) return;
            var i = od.indexOf(document.activeElement);
            if (e.shiftKey && i <= 0) { e.preventDefault(); od[od.length - 1].focus(); }
            else if (!e.shiftKey && i === od.length - 1) { e.preventDefault(); od[0].focus(); }
            return;
        }
        if (S && e.key === 'Escape' && S.open) { e.preventDefault(); suzKapat(true); return; }
        if (S && e.key === '/' && !/^(INPUT|TEXTAREA|SELECT)$/.test((document.activeElement || {}).tagName || '')) { e.preventDefault(); S.open = true; document.getElementById('ftArama').focus(); return; }
        var a = document.activeElement, alan = !a || a === document.body || (a.closest && a.closest('.ft-al-kaydir')) || a.id === 'ftArama';
        if (!alan || e.ctrlKey || e.metaKey || e.altKey) return;
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            var l = satirlar(); if (!l.length) return;
            var j = l.indexOf(secili());
            j = e.key === 'ArrowDown' ? Math.min(l.length - 1, j + 1) : Math.max(0, j - 1);
            e.preventDefault(); sec(l[j], true); l[j].querySelector('a[href]').focus({ preventScroll: true });
        } else if (e.key === 'Enter' && secili() && a && a.id !== 'ftArama') {
            e.preventDefault(); ac(secili());
        }
    }, true);   // yakalama: üstteki iptal penceresi Esc ile kapanırken bu pencere de kapanmasın (fatura.js'ten ÖNCE bakılır)

    /* Doğrudan ?id= / ?sebo= ile gelindi: pencere sunucuda açık çizildi. */
    if (acikMi()) { document.body.classList.add('ft-al-kilit'); acan = secili() ? secili().querySelector('a[href]') : null; if (secili()) sec(secili(), true); kutu.focus({ preventScroll: true }); }
})();
