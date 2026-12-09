/* =========================================================
   assets/beyan_kalem.js — KALEMLİ BEYAN formu (v644)
   Yalnız beyan oluştur/düzenle sayfalarında yüklenir (_beyan_form.php, kalem tablosu kuruluysa).
   • "＋ Ürün ekle": ek kalem blokları (items[N][alan]); her blokta Kaldır; canlı toplam şeridi.
   • Ek kalemde HKS ürün kutusu: ana alanın v348-v350 mantığının AYNASI (assets/app.js — PHP kuralı
     beyan_hks_urun_otomatik / bb_urun_benzer değişirse app.js ile BURASI da değişir). Kayıtta kararı
     yine SUNUCU verir (beyan_kalem_dogrula).
   • Metni Ayrıştır: beyan_parse.php cevabındaki `kalemler` (≥2) ek blokları OTOMATİK açıp doldurur;
     app.js'e dokunulmaz — fetch cevabı gözlenir, app.js kendi doldurmasını bitirince biz uygularız.
   ========================================================= */
(function () {
    'use strict';
    var kap = document.querySelector('[data-bk2]');
    if (!kap) return;
    var form = kap.closest('form');
    if (!form) return;
    var liste = kap.querySelector('[data-bk2-liste]');
    var sablon = kap.querySelector('template[data-bk2-sablon]');
    var ekleBtn = kap.querySelector('[data-bk2-ekle]');
    var toplamKap = kap.querySelector('[data-bk2-toplam]');
    var ilkBaslik = document.querySelector('[data-bk2-ilk]');
    var MAX = parseInt(kap.getAttribute('data-bk2-max') || '20', 10);
    var sayac = parseInt(kap.getAttribute('data-bk2-sonraki') || '1', 10);
    if (!liste || !sablon || !ekleBtn) return;
    var anaSelect = form.querySelector('select[name="hks_urun_id"]');
    var uid = 0;

    /* ── Sayı yardımcıları (sunucu beyan_num_or_null ile aynı yorum: nokta yalnız üçlü gruplarda binlik) ── */
    function sayi(v) {
        v = String(v == null ? '' : v).trim();
        if (v === '') return 0;
        if (/^\d{1,3}(?:\.\d{3})+(?:,\d{1,3})?$/.test(v)) v = v.replace(/\./g, '');
        v = v.replace(',', '.');
        var n = parseFloat(v);
        return isFinite(n) ? n : 0;
    }
    function bin(n) { return String(Math.round(n)).replace(/\B(?=(\d{3})+(?!\d))/g, '.'); }
    function gosterKg(v) {   // ayrıştırılan kg → kutuya: tam sayı ya da virgüllü (binlik noktası yok)
        if (v == null || v === '') return '';
        var n = Number(v);
        if (!isFinite(n)) return String(v);
        return (Math.round(n * 1000) / 1000).toString().replace('.', ',');
    }

    /* ── Ana (1. ürün) alan erişimi ── */
    function ana(ad) { return form.querySelector('[name="' + ad + '"]'); }
    function bloklar() { return Array.prototype.slice.call(liste.querySelectorAll('[data-bk2-blok]')); }
    function alan(blok, ad) { return blok.querySelector('[data-bk2-alan="' + ad + '"]'); }

    /* ── Toplam şeridi + numaralama ── */
    function guncelle() {
        var bl = bloklar();
        var t = { pallet_count: 0, crate_count: 0, gross_kg: 0, net_kg: 0 };
        Object.keys(t).forEach(function (ad) {
            var e = ana(ad);
            if (e && !e.disabled) t[ad] += sayi(e.value);
        });
        bl.forEach(function (b, i) {
            Object.keys(t).forEach(function (ad) { var e = alan(b, ad); if (e) t[ad] += sayi(e.value); });
            var bas = b.querySelector('[data-bk2-baslik]');
            if (bas) bas.textContent = (i + 2) + '. Ürün';
            var k = b.querySelector('[data-bk2-kaldir]');
            if (k) k.setAttribute('aria-label', (i + 2) + '. ürünü kaldır');
        });
        if (toplamKap) {
            toplamKap.hidden = bl.length === 0;
            Object.keys(t).forEach(function (ad) {
                var el = toplamKap.querySelector('[data-bk2-t="' + ad + '"]');
                if (el) el.textContent = bin(t[ad]);
            });
        }
        if (ilkBaslik) ilkBaslik.hidden = bl.length === 0;
        kap.classList.toggle('bk2-coklu', bl.length > 0);
        ekleBtn.disabled = bl.length >= MAX - 1;
    }
    function kirlet() { liste.dispatchEvent(new Event('input', { bubbles: true })); }

    /* ── HKS ürün kutusu: katalog = ana select'in option'ları ── */
    function katalog() {
        if (!anaSelect) return [];
        return Array.prototype.filter.call(anaSelect.options, function (o) {
            return o.value !== '' && !o.hasAttribute('data-katalog-disi');
        }).map(function (o) { return { id: o.value, ad: o.textContent }; });
    }
    var urunNorm = function (s) {   // hks_eslesme_norm(): İ→i, I→ı, küçük harf
        return String(s == null ? '' : s).trim().replace(/İ/g, 'i').replace(/I/g, 'ı').toLowerCase();
    };
    var urunTok = function (s) {
        return urunNorm(s).replace(/[^\p{L}\p{N}]+/gu, ' ').split(' ').filter(function (t) { return t !== ''; });
    };
    var urunBenzer = function (metin, lst) {   // bb_urun_benzer() aynası (app.js ile aynı)
        var q = urunTok(metin).filter(function (t) { return Array.from(t).length >= 3; });
        if (!q.length) return '';
        var adaylar = [];
        lst.forEach(function (x) {
            var ct = urunTok(x.ad);
            if (!ct.length) return;
            var tamam = q.every(function (qt) {
                return ct.some(function (c) { return c === qt || (Array.from(qt).length >= 4 && c.indexOf(qt) === 0); });
            });
            if (tamam) adaylar.push({ id: x.id, fazla: ct.length - q.length });
        });
        if (!adaylar.length) return '';
        adaylar.sort(function (a, b) { return a.fazla - b.fazla; });
        if (adaylar.length > 1 && adaylar[0].fazla === adaylar[1].fazla) return '';
        return adaylar[0].id;
    };
    var otomatik = function (ad) {   // beyan_hks_urun_otomatik() aynası
        var lst = katalog(), n = urunNorm(ad);
        if (n === '') return '';
        for (var i = 0; i < lst.length; i++) if (urunNorm(lst[i].ad) === n) return lst[i].id;
        return urunBenzer(ad, lst);
    };

    /* ── Yazarak aranabilir select (app.js araSelect* aynası; asıl <select> DOM'da KALIR ve değeri o taşır) ── */
    var araNorm = function (s) {
        return String(s == null ? '' : s).replace(/İ/g, 'i').replace(/I/g, 'ı').toLocaleLowerCase('tr-TR')
            .replace(/ş/g, 's').replace(/ğ/g, 'g').replace(/ü/g, 'u').replace(/ö/g, 'o').replace(/ç/g, 'c').replace(/ı/g, 'i').trim();
    };
    function araTazele(sel) {
        var dl = sel._bkDl, inp = sel._bkInp;
        if (!dl || !inp) return;
        dl.innerHTML = '';
        Array.prototype.forEach.call(sel.options, function (o) {
            if (o.value === '') return;
            var opt = document.createElement('option');
            opt.value = o.textContent;
            dl.appendChild(opt);
        });
        var secili = sel.options[sel.selectedIndex];
        var yeni = (secili && secili.value !== '') ? secili.textContent : '';
        if (inp.value !== yeni) { inp.value = yeni; inp.classList.remove('ara-sec-bos'); }
    }
    function araEslestir(sel, metin) {
        var n = araNorm(metin), bulunan = '';
        if (n !== '') {
            for (var i = 0; i < sel.options.length; i++) {
                var o = sel.options[i];
                if (o.value !== '' && araNorm(o.textContent) === n) { bulunan = o.value; break; }
            }
        }
        var inp = sel._bkInp;
        if (inp) {
            var yok = n !== '' && bulunan === '';
            inp.classList.toggle('ara-sec-bos', yok);
            inp.title = yok ? 'Listede böyle bir kayıt yok' : '';
        }
        if (sel.value !== bulunan) { sel.value = bulunan; sel.dispatchEvent(new Event('change', { bubbles: true })); }
    }
    function araKur(sel) {
        if (!sel || sel._bkInp) return;
        var dl = document.createElement('datalist');
        dl.id = 'bk2Ara_' + (++uid);
        var inp = document.createElement('input');
        inp.type = 'text';
        inp.id = (sel.id || dl.id) + '_ara';
        inp.className = (sel.className || '') + ' ara-sec';
        inp.setAttribute('list', dl.id);
        inp.autocomplete = 'off';
        inp.placeholder = 'Ürün yazın veya listeden seçin';
        sel.parentNode.insertBefore(inp, sel);
        sel.parentNode.insertBefore(dl, sel);
        sel.classList.add('ara-sec-gizli');
        var lbl = sel.parentNode.querySelector('label');
        if (lbl) lbl.setAttribute('for', inp.id);
        sel._bkInp = inp;
        sel._bkDl = dl;
        inp.addEventListener('input', function () { araEslestir(sel, inp.value); });
        inp.addEventListener('change', function () { araEslestir(sel, inp.value); });
        araTazele(sel);
    }
    function secenekleriDoldur(sel) {   // sunucu yalnız seçili option'ı çizer; kalanı ana katalogdan
        var onceki = sel.value;
        var lst = katalog();
        Array.prototype.slice.call(sel.options).forEach(function (o) { if (o.value !== '') sel.removeChild(o); });
        lst.forEach(function (x) {
            var o = document.createElement('option');
            o.value = x.id; o.textContent = x.ad;
            sel.appendChild(o);
        });
        sel.value = onceki;
        if (sel.value !== onceki) sel.value = '';
    }
    function hksDurum(sel, hal, id) {   // hal: 'kilit' | 'serbest' (app.js durum() aynası)
        var kilitli = hal === 'kilit';
        sel.value = id || '';
        sel.disabled = kilitli;
        if (kilitli) { sel.setAttribute('data-hks-kilit', '1'); sel.removeAttribute('data-hks-serbest'); }
        else { sel.removeAttribute('data-hks-kilit'); sel.setAttribute('data-hks-serbest', '1'); }
        if (sel._bkInp) {
            sel._bkInp.disabled = kilitli;
            sel._bkInp.classList.toggle('hks-serbest', !kilitli);
            araTazele(sel);
        }
    }
    function secenekVar(sel, id) {
        return !!id && Array.prototype.some.call(sel.options, function (o) { return o.value === id; });
    }
    function hksEsle(blok) {
        var sel = alan(blok, 'hks_urun_id');
        var giris = alan(blok, 'product_name');
        if (!sel || !giris) return;
        var ad = giris.value.trim();
        var no = (blok._bkNo = (blok._bkNo || 0) + 1);
        if (ad === '') { hksDurum(sel, 'kilit', ''); return; }
        var id = otomatik(ad);
        if (id) { hksDurum(sel, 'kilit', id); return; }
        hksDurum(sel, 'serbest', '');
        fetch('api_beyan_urun_esle.php?ad=' + encodeURIComponent(ad), { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); })
            .then(function (j) {
                if (no !== blok._bkNo || !j || !j.ok || sel.getAttribute('data-hks-serbest') !== '1') return;
                var sid = String(j.id || '');
                if (secenekVar(sel, sid)) { hksDurum(sel, 'kilit', sid); return; }
                var oneri = String(j.oneri || '');
                if (sel.value === '' && secenekVar(sel, oneri)) hksDurum(sel, 'serbest', oneri);
            })
            .catch(function () { /* öneri alınamadı — alan açık ve boş kalır */ });
    }

    /* ── Blok bağlama ── */
    function bagla(blok) {
        var sel = alan(blok, 'hks_urun_id');
        if (sel) {
            var kilitliBaslangic = sel.hasAttribute('data-hks-kilit');
            var serbestBaslangic = sel.hasAttribute('data-hks-serbest');
            secenekleriDoldur(sel);
            araKur(sel);
            if (kilitliBaslangic) { sel._bkInp.disabled = true; }
            if (serbestBaslangic) { sel._bkInp.classList.add('hks-serbest'); }
        }
        var k = blok.querySelector('[data-bk2-kaldir]');
        if (k) k.addEventListener('click', function () {
            var odakta = blok.contains(document.activeElement);
            blok.parentNode.removeChild(blok);
            guncelle(); kirlet();
            if (odakta) ekleBtn.focus();
        });
        ['pallet_count', 'crate_count', 'gross_kg', 'net_kg'].forEach(function (ad) {
            var e = alan(blok, ad);
            if (e) { e.addEventListener('input', guncelle); e.addEventListener('change', guncelle); }
        });
        var ad = alan(blok, 'product_name');
        if (ad) ad.addEventListener('change', function () { hksEsle(blok); });
    }

    function ekle(veri, odak) {
        if (bloklar().length >= MAX - 1) return null;
        var kok = document.createElement('div');
        kok.innerHTML = sablon.innerHTML.replace(/__N__/g, String(sayac++));
        var blok = kok.firstElementChild;
        if (!blok) return null;
        liste.appendChild(blok);
        bagla(blok);
        if (veri) blokDoldur(blok, veri);
        guncelle();
        if (odak !== false) { var g = alan(blok, 'product_name'); if (g) g.focus(); }
        return blok;
    }

    /* ── Değer atama (ayrıştırılan kalem → blok / ana alanlar) ── */
    function deger(v) { return v == null ? '' : String(v); }
    function kutuYaz(el, v) {
        if (!el || el.disabled) return;
        el.value = v;
        el.dispatchEvent(new Event('input', { bubbles: true }));
        el.dispatchEvent(new Event('change', { bubbles: true }));
    }
    function blokDoldur(blok, k) {
        kutuYaz(alan(blok, 'product_variety'), deger(k.product_variety));
        kutuYaz(alan(blok, 'pallet_count'), deger(k.pallet_count));
        kutuYaz(alan(blok, 'crate_count'), deger(k.crate_count));
        kutuYaz(alan(blok, 'crate_type'), deger(k.crate_type));
        kutuYaz(alan(blok, 'gross_kg'), gosterKg(k.gross_kg));
        kutuYaz(alan(blok, 'net_kg'), gosterKg(k.net_kg));
        kutuYaz(alan(blok, 'product_name'), deger(k.product_name));   // en sonda: HKS eşlemesi diğer alanlardan bağımsız
    }
    function anaDoldur(k) {
        kutuYaz(ana('product_variety'), deger(k.product_variety));
        kutuYaz(ana('pallet_count'), deger(k.pallet_count));
        kutuYaz(ana('crate_count'), deger(k.crate_count));
        kutuYaz(ana('crate_type'), deger(k.crate_type));
        kutuYaz(ana('gross_kg'), gosterKg(k.gross_kg));
        kutuYaz(ana('net_kg'), gosterKg(k.net_kg));
        kutuYaz(ana('product_name'), deger(k.product_name));
    }
    function hepsiniKaldir() { bloklar().forEach(function (b) { b.parentNode.removeChild(b); }); }

    /* ── Metni Ayrıştır entegrasyonu ── */
    var bekleyen = null;
    var durumKutu = document.getElementById('beyanParseStatus');
    var sonBildirimler = [];
    function uygulaBekleyen() {
        var kalemler = bekleyen;
        bekleyen = null;
        if (!kalemler || kalemler.length < 2) return;
        var kc = document.getElementById('beyanParseCompare');   // app.js'in "mevcut değerleri karşılaştırın" paneli — ürün alanları için gereksiz
        if (kc) kc.parentNode.removeChild(kc);
        hepsiniKaldir();
        anaDoldur(kalemler[0]);
        for (var i = 1; i < kalemler.length; i++) ekle(kalemler[i], false);
        guncelle();
        var msg = kalemler.length + ' ürün (kalem) algılandı; ürün blokları otomatik dolduruldu. Lütfen kontrol edin.';
        if (durumKutu) { durumKutu.className = 'beyan-parse-alert beyan-parse-alert-ok'; durumKutu.textContent = msg; durumKutu.hidden = false; }
        var ozet = document.querySelector('[data-beyan-parse-summary]');
        if (ozet) { ozet.hidden = false; ozet.textContent = msg; }
        var ws = document.querySelector('[data-beyan-workspace]');
        if (ws) ws.dispatchEvent(new CustomEvent('beyan:activate', { detail: 'beyan' }));
        try { kap.scrollIntoView({ block: 'nearest', behavior: 'smooth' }); } catch (_) {}
    }
    function bekle(n) {   // app.js kendi doldurmasını bitirince (durum kutusu görünür + metinli) uygula
        if (!bekleyen) return;
        if (!durumKutu || (!durumKutu.hidden && durumKutu.textContent)) { uygulaBekleyen(); return; }
        if (n <= 0) { uygulaBekleyen(); return; }
        setTimeout(function () { bekle(n - 1); }, 30);
    }
    if (typeof window.fetch === 'function') {
        var asilFetch = window.fetch;
        window.fetch = function (girdi) {
            var p = asilFetch.apply(this, arguments);
            try {
                var url = typeof girdi === 'string' ? girdi : (girdi && girdi.url) || '';
                if (url.indexOf('beyan_parse.php') !== -1) {
                    p.then(function (r) { return r.clone().json(); }).then(function (d) {
                        var dek = (d && d.declarations) || [];
                        sonBildirimler = dek;
                        if (dek.length === 1 && dek[0].kalemler && dek[0].kalemler.length >= 2) { bekleyen = dek[0].kalemler; bekle(60); }
                    }).catch(function () {});
                }
            } catch (_) {}
            return p;
        };
    }
    // Toplu önizlemeden "Bu beyanı tekli düzenle": o beyanın kalemleri de açılsın.
    document.addEventListener('click', function (e) {
        var t = e.target && e.target.closest ? e.target.closest('[data-bulk-single]') : null;
        if (!t) return;
        var satir = t.closest('[data-bulk-row]');
        var d = satir ? sonBildirimler[Number(satir.getAttribute('data-bulk-row'))] : null;
        if (d && d.kalemler && d.kalemler.length >= 2) { bekleyen = d.kalemler; setTimeout(function () { bekle(60); }, 0); }
    }, true);
    // Toplu önizleme satırlarına "+N ürün" notu (app.js satırı kalem bilmez; kalemler kayıt payload'ında parsed.items ile gider).
    var bulk = document.getElementById('beyanBulkPreview');
    if (bulk && typeof MutationObserver === 'function') {
        new MutationObserver(function () {
            Array.prototype.forEach.call(bulk.querySelectorAll('[data-bulk-row]'), function (satir) {
                var d = sonBildirimler[Number(satir.getAttribute('data-bulk-row'))];
                var bas = satir.querySelector('.beyan-bulk-item-head span');
                if (!d || !d.kalemler || d.kalemler.length < 2 || !bas || bas.querySelector('.bk2-rozet')) return;
                var r = document.createElement('em');
                r.className = 'bk2-rozet';
                r.textContent = ' +' + (d.kalemler.length - 1) + ' ürün';
                bas.appendChild(r);
            });
        }).observe(bulk, { childList: true, subtree: true });
    }

    /* ── Başlangıç ── */
    ekleBtn.addEventListener('click', function () {
        if (ekle(null, true)) kirlet();
    });
    ['pallet_count', 'crate_count', 'gross_kg', 'net_kg'].forEach(function (ad) {
        var e = ana(ad);
        if (e) { e.addEventListener('input', guncelle); e.addEventListener('change', guncelle); }
    });
    bloklar().forEach(bagla);
    guncelle();
})();
