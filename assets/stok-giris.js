/* =========================================================
   assets/stok-giris.js — Stok Giriş Fişleri: Palet Fişleri / SEBO ikizi etkileşimleri (liste, Bul, pencere, canlı hesap, iki adımlı Sil, Kantardan Doldur).
   stok-giris-duzen.js'ten SONRA yüklenir. Tüm yazmalar stok_kaydet.php üzerindendir.
   ========================================================= */
(function () {
    'use strict';
    var SAYFA = document.getElementById('sgPage'), T = document.getElementById('sgListe'), P = document.getElementById('sgPencere');
    if (!SAYFA || !T || !P) return;

    var govde = P.querySelector('[data-sg-govde]'), kutu = P.querySelector('.sg-pencere'), baslikEl = document.getElementById('sgPencereBaslik');
    var carpi = P.querySelector('.pm-close'), listeUrl = SAYFA.getAttribute('data-liste-url') || 'stok_giris_fisleri.php';
    var kaydir = document.getElementById('sgTabloKap'), Duzen = window.sgDuzen || null, genis = matchMedia('(min-width: 768px)');
    var KOL = 'cari_unvan', istek = 0, listeNo = 0, degisti = false, atlaPop = false;
    var izinEkle = SAYFA.getAttribute('data-izin-ekle') === '1', izinSil = SAYFA.getAttribute('data-izin-sil') === '1', izinDuzelt = SAYFA.getAttribute('data-izin-duzelt') === '1';

    /* ── Liste yüksekliği (Palet Fişleri ile aynı: kaymasız tam ekran) ── */
    function boyAyarla() {
        if (!genis.matches) { SAYFA.style.height = ''; return; }
        var top = SAYFA.getBoundingClientRect().top;
        SAYFA.style.height = Math.max(360, window.innerHeight - Math.max(0, top) - 6) + 'px';
    }
    boyAyarla();
    window.addEventListener('resize', boyAyarla);

    function satirlar() { return Array.prototype.slice.call(T.querySelectorAll('tbody tr[data-sg-satir]')); }
    function secili() { return T.querySelector('tr[aria-selected="true"]'); }
    function acikMi() { return !P.hidden; }
    function kucukMu() { return P.hasAttribute('data-kucuk'); }
    function penceredeMi() { return acikMi() && !(genis.matches && kaydir && kaydir.contains(document.activeElement)); }
    function baskaModal() { return !!document.querySelector('.pm-overlay:not([hidden]):not(#sgPencere), dialog[open]'); }
    function durumYaz(msg, uyari) { var s = document.getElementById('sgDurumMesaj'); if (s) { s.textContent = msg; s.classList.toggle('sg-durum-mesaj--uyari', !!uyari); clearTimeout(s._t); s._t = setTimeout(function () { s.textContent = ''; s.classList.remove('sg-durum-mesaj--uyari'); }, uyari ? 8000 : 4000); } }

    /* ── Seçili satır + alt mavi şerit + araç düğmeleri ── */
    function seritYaz(tr) {
        var a = document.querySelector('[data-sg-aciklama]'), v = document.querySelector('[data-sg-veresiye]'), o = ((tr && tr.getAttribute('data-odeme')) || '').split('|');
        if (a) a.textContent = (tr && tr.getAttribute('data-aciklama')) || '—';
        document.querySelectorAll('[data-sg-odeme]').forEach(function (x, i) { x.textContent = o[i] || '—'; });
        if (v) v.hidden = !(tr && tr.hasAttribute('data-veresiye'));
        aracDurumu(tr);
    }
    function aracDurumu(tr) {
        var salt = !tr || tr.hasAttribute('data-salt-okunur'), iptal = tr && tr.getAttribute('data-durum') === 'iptal';
        var bDz = document.querySelector('[data-sg-arac="duzelt"]'), bSil = document.querySelector('[data-sg-arac="sil"]'), bCog = document.querySelector('[data-sg-arac="cogalt"]');
        if (bDz) { bDz.disabled = !izinDuzelt || salt || iptal; bDz.title = salt ? 'Eşitleme dışı eski SEBO fişi düzeltilemez' : (iptal ? 'İptal edilmiş fiş düzeltilemez' : 'Seçili fişi düzeltir (F4 / çift tık)'); }
        if (bSil) {
            var kHazir = SAYFA.getAttribute('data-kayit-hazir') === '1';
            bSil.disabled = !izinSil || salt || (iptal && !kHazir);
            bSil.title = salt ? 'Eşitleme dışı eski SEBO fişi silinemez' : (iptal ? 'İkinci Sil: iptal edilmiş fişi listeden kaldırır' : 'İlk Sil: fişi iptal eder (F3)');
        }
        if (bCog) bCog.disabled = !izinEkle || !tr || tr.getAttribute('data-kaynak') !== 'yerel';
    }
    function hucre() { return T.querySelector('td.sg-hucre'); }
    function gorunurHucreler(tr) { return Array.prototype.filter.call(tr.cells, function (c) { return !Duzen || !Duzen.gizliMi(c.getAttribute('data-col')); }); }
    function sec(tr, kaydirsin, kol) {
        satirlar().forEach(function (x) { x.setAttribute('aria-selected', x === tr ? 'true' : 'false'); });
        var e = hucre(); if (e) e.classList.remove('sg-hucre');
        seritYaz(tr);
        if (!tr) return;
        if (kol) { KOL = kol; try { sessionStorage.setItem('sgKol', kol); } catch (x) {} }
        var td = tr.querySelector('td[data-col="' + KOL + '"]') || tr.cells[0];
        if (Duzen && Duzen.gizliMi(td.getAttribute('data-col'))) td = gorunurHucreler(tr)[0] || td;
        if (td) {
            td.classList.add('sg-hucre');
            if (kaydirsin) { try { td.scrollIntoView({ block: 'nearest', inline: 'nearest' }); } catch (x) {} }
        }
    }
    function odakla() { if (kaydir && genis.matches) kaydir.focus({ preventScroll: true }); }

    /* ── Başlangıç Tarihi değişince liste kendiliğinden yenilenir (Getir düğmesi yok) ── */
    function sorguOku() {
        var b = document.getElementById('sgBul');
        try { return JSON.parse((b && b.getAttribute('data-sorgu')) || '{}') || {}; } catch (x) { return {}; }
    }
    function adresKur(q) {
        var p = new URLSearchParams();
        Object.keys(q).forEach(function (a) {
            if (a === 'k') Object.keys(q.k || {}).forEach(function (c) { p.set('k[' + c + ']', q.k[c]); });
            else if (q[a] !== '' && q[a] != null) p.set(a, q[a]);
        });
        var s = p.toString();
        return 'stok_giris_fisleri.php' + (s ? '?' + s : '');
    }
    document.getElementById('sgListeKol').addEventListener('change', function (e) {
        if (e.target && e.target.id === 'sgBasTarih') {
            var q = sorguOku(); q.bas = e.target.value; delete q.s;
            listeAc(adresKur(q));
        }
    });

    /* ── Bul penceresi (Boşluk tuşu / Bul düğmesi) ── */
    function bulAc() {
        var B = document.getElementById('sgBul'); if (!B || B.open) return;
        var bKol = B.querySelector('[data-bul-kol]'), bMod = B.querySelector('[data-bul-mod]'), bMetin = B.querySelector('[data-bul-metin]'), sorgu = sorguOku();
        function tarihMod() { return bMod.value === 'itibaren' || bMod.value === 'kadar'; }
        function metinDurum() {
            var kapali = bMod.value === 'bos' || bMod.value === 'dolu', tur = tarihMod() ? 'date' : 'text';
            if (bMetin.type !== tur) { bMetin.value = ''; bMetin.type = tur; }
            bMetin.disabled = kapali; if (kapali) bMetin.value = '';
        }
        function kolDurum() {
            var k = bKol.value, tarih = k === 'tarih', her = k === '*', var_ = (sorgu.k || {})[k];
            Array.prototype.forEach.call(bMod.options, function (o) {
                var giz = her ? o.value !== 'akilli' : !!o.getAttribute('data-yalniz') && !tarih;
                o.hidden = giz; o.disabled = giz;
            });
            bMetin.type = 'text'; bMod.value = 'akilli'; bMetin.value = her ? sorgu.ara || '' : '';
            if (tarih && !var_ && (sorgu.bas || sorgu.bit)) { bMod.value = sorgu.bas ? 'itibaren' : 'kadar'; metinDurum(); bMetin.value = sorgu.bas || sorgu.bit; }
            if (var_) { var i = var_.indexOf(':'); bMod.value = var_.slice(0, i); metinDurum(); bMetin.value = var_.slice(i + 1); }
            metinDurum();
        }
        if (!B._bagli) {
            B._bagli = true;
            bKol.addEventListener('change', function () { kolDurum(); if (!bMetin.disabled) bMetin.focus(); });
            bMod.addEventListener('change', function () { metinDurum(); if (!bMetin.disabled) bMetin.focus(); });
            B.querySelector('[data-bul-iptal]').addEventListener('click', function () { B.close(); });
            B.addEventListener('close', odakla);
            B.addEventListener('click', function (ev) { if (ev.target === B) B.close(); });
            B.querySelector('form').addEventListener('submit', function (ev) {
                ev.preventDefault();
                var k = bKol.value, mod = bMod.value, metin = bMetin.value.trim(), q = sorguOku();
                q.k = q.k && !Array.isArray(q.k) ? q.k : {};
                delete q.s;
                if (k === '*') q.ara = metin;
                else if (k === 'tarih' && (mod === 'itibaren' || mod === 'kadar')) { q[mod === 'itibaren' ? 'bas' : 'bit'] = metin; delete q.k.tarih; }
                else if (mod === 'bos' || mod === 'dolu' || metin !== '') q.k[k] = mod + ':' + metin;
                else delete q.k[k];
                B.close(); listeAc(adresKur(q));
            });
        }
        var h = hucre();
        bKol.value = h ? h.getAttribute('data-col') : KOL;
        if (!bKol.value) bKol.value = 'cari_unvan';
        kolDurum(); B.showModal();
        setTimeout(function () { (bMetin.disabled ? bMod : bMetin).focus(); if (!bMetin.disabled && bMetin.type === 'text') bMetin.select(); }, 25);
    }

    /* ── Listeyi yerinde yenile (?parca=liste) ── */
    function degisen(kapEl, yeniEl, sel) {
        var e = kapEl.querySelector(sel), y = yeniEl.querySelector(sel);
        if (e && y) e.replaceWith(document.importNode(y, true));
        else if (e) e.remove();
        else if (y && sel === '#sgSonucYok') kaydir.after(document.importNode(y, true));
        else if (y && sel === '.sg-bekleyen-kap') kapEl.querySelector('.sg-top').after(document.importNode(y, true));
    }
    function listeYukle(url, secenek) {
        var no = ++listeNo, L = document.getElementById('sgListeKol'), o = secenek || {}, eski = secili();
        var anahtar = o.anahtar || (eski ? (eski.getAttribute('data-id') ? 'id:' + eski.getAttribute('data-id') : 'sebo:' + eski.getAttribute('data-sebo-ref')) : '');
        L.setAttribute('aria-busy', 'true');
        return fetch(url + (url.indexOf('?') < 0 ? '?' : '&') + 'parca=liste', { headers: { 'X-Requested-With': 'fetch', 'Accept': 'text/html' }, credentials: 'same-origin' })
            .then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.text(); })
            .then(function (h) {
                if (no !== listeNo) return;
                var d = new DOMParser().parseFromString(h, 'text/html'), y = d.getElementById('sgListeKol'), g = y && y.querySelector('#sgListe tbody');
                if (!g) throw new Error('liste yok');
                g = document.importNode(g, true);
                if (Duzen) Duzen.sirala(g);
                T.tBodies[0].replaceWith(g);
                kaydir.hidden = y.querySelector('#sgTabloKap').hidden;
                if (!o.yerinde) kaydir.scrollTop = 0;
                ['.sg-top', '.sg-bekleyen-kap', '#sgSonucYok', '.sg-alt', '#sgBul'].forEach(function (s) { degisen(L, y, s); });
                Array.prototype.forEach.call(y.querySelectorAll('#sgListe thead th'), function (th) {
                    var e = T.querySelector('thead th[data-col="' + th.getAttribute('data-col') + '"]'); if (!e) return;
                    if (th.hasAttribute('data-suzulu')) { e.setAttribute('data-suzulu', ''); e.title = th.title; }
                    else { e.removeAttribute('data-suzulu'); e.removeAttribute('title'); }
                });
                listeUrl = url; carpi.setAttribute('href', url);
                L.removeAttribute('aria-busy');
                var p = anahtar.split(':'), tr = p[1] ? T.querySelector('tr[data-sg-satir][' + (p[0] === 'sebo' ? 'data-sebo-ref' : 'data-id') + '="' + parseInt(p[1], 10) + '"]') : null;
                sec(tr || satirlar()[0] || null, !!tr);
            })
            .catch(function () { if (no === listeNo) location.assign(url); });
    }
    function listeAc(url) {
        if ((acikMi() || kucukMu()) && !birak()) return;
        if (acikMi() || kucukMu()) gizle();
        history.pushState(null, '', url);
        listeYukle(url).then(odakla);
    }

    /* ── Pencere aç / kapat ── */
    function birak() { return !degisti || window.confirm('Kaydedilmemiş değişiklikler var. Kapatmak istiyor musunuz?'); }
    function goster() {
        P.hidden = false; if (!genis.matches) document.body.classList.add('sg-kilit');
        if (Duzen) Duzen.yerlestir();
    }
    function gizle() {
        istek++; degisti = false; govde.textContent = '';
        if (Duzen) Duzen.dokKapat();
        P.hidden = true; document.body.classList.remove('sg-kilit');
        odakla();
    }
    function pencereYukle(url, it) {
        var no = ++istek; degisti = false;
        govde.textContent = '';
        var b = document.createElement('p'); b.className = 'sg-bekle'; b.setAttribute('role', 'status'); b.textContent = 'Fiş açılıyor…'; govde.appendChild(b);
        goster(); kutu.focus({ preventScroll: true });
        return fetch(url + (url.indexOf('?') < 0 ? '?' : '&') + 'parca=detay', { headers: { 'X-Requested-With': 'fetch', 'Accept': 'text/html' }, credentials: 'same-origin' })
            .then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.text(); })
            .then(function (h) {
                if (no !== istek) return;
                var d = new DOMParser().parseFromString(h, 'text/html').getElementById('sgDetay');
                if (!d) throw new Error('detay yok');
                govde.textContent = '';
                govde.appendChild(document.importNode(d, true));
                var bt = govde.querySelector('#sgDetay').getAttribute('data-baslik');
                if (bt && baslikEl) baslikEl.textContent = bt;
                govde.scrollTop = 0;
                formuBagla();
                if (it) history.pushState({ sgP: 1 }, '', url);
            })
            .catch(function () { if (no === istek) location.assign(url); });
    }
    function pencereGit(url) {
        if ((acikMi() || kucukMu()) && !birak()) return;
        if (acikMi() || kucukMu()) {
            if (history.state && history.state.sgP) { history.replaceState({ sgP: 1 }, '', url); pencereYukle(url, false); }
            else pencereYukle(url, true);
        } else pencereYukle(url, true);
    }
    function satirAc(tr, duzeltZorla) {
        if (!tr) return;
        sec(tr, true);
        var u = tr.getAttribute('data-url');
        var duz = !tr.hasAttribute('data-salt-okunur') && tr.getAttribute('data-durum') === 'gecerli' && izinDuzelt;
        if (duz && (duzeltZorla || genis.matches)) u = 'stok_giris_fisleri.php?duzelt=' + tr.getAttribute('data-id');
        pencereGit(u);
    }
    function kapat() {
        if (!birak()) return;
        degisti = false;
        if (history.state && history.state.sgP) { history.back(); return; }
        history.replaceState(null, '', listeUrl); gizle();
    }

    /* ── İki Adımlı Sil (1. Sil = İptal, 2. Sil = Listeden Kaldır) ── */
    var IM = document.getElementById('sgModalIptal'), IF = document.getElementById('sgIptalForm');
    function silBaslat(id, durum, belgeNo) {
        if (!izinSil || !id) return;
        if (durum === 'iptal') {
            if (SAYFA.getAttribute('data-kayit-hazir') !== '1') { durumYaz('Ek bilgi tablosu kurulmadığı için ikinci Sil kapalı.'); return; }
            if (!window.confirm('İptal edilmiş ' + (belgeNo || ('#' + id)) + ' numaralı fiş listeden kaldırılacak (stok ve cari hareketleri korunur). Devam edilsin mi?')) return;
            var fd = new FormData();
            fd.append('csrf', SAYFA.getAttribute('data-csrf') || '');
            fd.append('islem', 'fis_iptal');
            fd.append('adim', 'kaldir');
            fd.append('id', String(id));
            fetch('stok_kaydet.php', { method: 'POST', body: fd, headers: { 'X-Requested-With': 'fetch', 'Accept': 'application/json' }, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (s) {
                    if (!s.ok) { window.alert(s.hata || 'Fiş kaldırılamadı.'); return; }
                    if (acikMi()) { degisti = false; gizle(); history.replaceState(null, '', listeUrl); }
                    durumYaz(s.mesaj || 'Fiş listeden kaldırıldı.');
                    listeYukle(listeUrl, { yerinde: true });
                })
                .catch(function () { window.alert('Sunucuya ulaşılamadı.'); });
            return;
        }
        if (!IM || !IF) return;
        IM.querySelector('[data-iptal-no]').textContent = belgeNo || ('#' + id);
        IF.querySelector('input[name="id"]').value = String(id);
        IF.querySelector('textarea[name="neden"]').value = '';
        var he = IF.querySelector('.sg-form-hata'); if (he) { he.hidden = true; he.textContent = ''; }
        IM.hidden = false;
        setTimeout(function () { IF.querySelector('textarea[name="neden"]').focus(); }, 25);
    }
    if (IF) {
        IF.addEventListener('submit', function (e) {
            e.preventDefault();
            var he = IF.querySelector('.sg-form-hata'), ned = IF.querySelector('textarea[name="neden"]').value.trim();
            if (ned.length < 3) { he.textContent = 'İptal nedeni en az 3 karakter olmalı.'; he.hidden = false; return; }
            he.hidden = true;
            var btn = IF.querySelector('button[type="submit"]'); if (btn) btn.disabled = true;
            fetch('stok_kaydet.php', { method: 'POST', body: new FormData(IF), headers: { 'X-Requested-With': 'fetch', 'Accept': 'application/json' }, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (s) {
                    if (btn) btn.disabled = false;
                    if (!s.ok) { he.textContent = s.hata || 'İptal edilemedi.'; he.hidden = false; return; }
                    IM.hidden = true;
                    if (acikMi()) { degisti = false; gizle(); history.replaceState(null, '', listeUrl); }
                    durumYaz(s.mesaj || 'Fiş iptal edildi.');
                    listeYukle(listeUrl, { yerinde: true, anahtar: 'id:' + IF.querySelector('input[name="id"]').value });
                })
                .catch(function () { if (btn) btn.disabled = false; he.textContent = 'Sunucuya ulaşılamadı.'; he.hidden = false; });
        });
    }
    document.addEventListener('click', function (e) {
        if (e.target.closest && e.target.closest('[data-sg-modal-kapat]')) { if (IM) IM.hidden = true; return; }
        if (IM && e.target === IM) { IM.hidden = true; return; }
        var km = document.getElementById('stModalKantar');
        if (km && (e.target === km || (e.target.closest && e.target.closest('[data-st-kapat]')))) { km.hidden = true; }
    });

    /* ── Kantar Modalı (Kantardan Doldur) ── */
    var KM = document.getElementById('stModalKantar');
    if (KM) {
        var kAra = KM.querySelector('#stKantarAra');
        if (kAra) kAra.addEventListener('input', function () {
            var v = kAra.value.trim().toLocaleLowerCase('tr-TR');
            KM.querySelectorAll('.st-kaynak-satir').forEach(function (el) { el.parentElement.hidden = v !== '' && (el.getAttribute('data-ara') || '').indexOf(v) < 0; });
        });
        var kForm = KM.querySelector('[data-st-kantar-form]');
        if (kForm) kForm.addEventListener('submit', function (e) {
            e.preventDefault();
            var r = KM.querySelector('input[name="kantar_id"]:checked'); if (!r) return;
            KM.hidden = true;
            degisti = false;
            pencereGit('stok_giris_fisleri.php?yeni=1&kantar_id=' + encodeURIComponent(r.value));
        });
    }

    /* ── Fiş Formu: Cari / Ürün seçimi, canlı SEBO hesapları, kaydetme ── */
    function sayiOku(s) {
        s = String(s || '').replace(/[\s\u00A0₺%]+/g, '');
        if (!s) return 0;
        if (s.indexOf(',') >= 0) s = s.replace(/\./g, '').replace(',', '.');
        else if (/^\d{1,3}(\.\d{3})+$/.test(s)) s = s.replace(/\./g, '');
        var n = parseFloat(s);
        return isFinite(n) && n >= 0 ? n : 0;
    }
    function paraBicim(v, pb) {
        var sim = { TRY: '₺', USD: '$', EUR: '€', GBP: '£' }[pb || 'TRY'] || ((pb || 'TRY') + ' ');
        var s = Math.abs(v).toLocaleString('tr-TR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        return (v < 0 ? '−' : '') + (pb === 'TRY' || !pb ? s + ' ' + sim : sim + s);
    }
    function katla(s) { return String(s || '').trim().toLocaleLowerCase('tr-TR'); }

    function formuBagla() {
        var d = govde.querySelector('#sgDetay'); if (!d) return;
        var bt = d.getAttribute('data-baslik'); if (bt && baslikEl) baslikEl.textContent = bt;
        var fm = d.tagName === 'FORM' ? d : d.querySelector('form.sg-form-kok');
        // Okuma penceresinde kalem satırı tıklaması orta kutuları günceller
        if (!fm) {
            d.addEventListener('click', function (e) {
                var tr = e.target.closest ? e.target.closest('tr[data-sg-kalem]') : null;
                if (!tr) return;
                d.querySelectorAll('tr[data-sg-kalem]').forEach(function (x) { x.setAttribute('aria-selected', x === tr ? 'true' : 'false'); });
                ['ko', 'isk1', 'rusum', 'kdv-oran', 'kdv', 'tev-kod', 'parca', 'parti', 'marka', 'uretici', 'kap'].forEach(function (k) {
                    var el = d.querySelector('[data-sg-s-' + k + ']');
                    if (el) el.textContent = tr.getAttribute('data-' + k) || '';
                });
            });
            return;
        }
        var veri = { cariler: [], kartlar: [], pb: 'TRY' };
        var sc = fm.querySelector('#sgFormVeri');
        try { veri = JSON.parse(sc ? sc.textContent : '{}') || veri; } catch (x) {}
        var cariAra = fm.querySelector('#sgCariAra'), cariId = fm.querySelector('#sgCariId'), pbEl = fm.querySelector('[data-sg-pb]'), kurEl = fm.querySelector('[data-sg-kur]');
        var tbody = fm.querySelector('#sgSatirGovde'), sablon = fm.querySelector('#sgSatirSablon');

        function cariCoz() {
            if (!cariAra || !cariId) return;
            var ar = katla(cariAra.value), bul = null;
            if (ar !== '') {
                for (var i = 0; i < veri.cariler.length; i++) {
                    var c = veri.cariler[i];
                    if (katla(c.etiket) === ar || katla(c.kod) === ar || katla(c.unvan) === ar) { bul = c; break; }
                }
            }
            cariId.value = bul ? String(bul.id) : '';
            ['kod', 'vergi_d', 'vergi_no', 'adres', 'ilce', 'il'].forEach(function (k) {
                var el = fm.querySelector('[data-sg-cari="' + k + '"]');
                if (el) el.textContent = bul ? (bul[k] || '') : '';
            });
            var refEl = fm.querySelector('[data-sg-cari="ref"]');
            if (refEl) refEl.textContent = bul ? String(bul.id) : '';
        }
        if (cariAra) { cariAra.addEventListener('change', cariCoz); cariAra.addEventListener('blur', cariCoz); }

        function kurDurum() {
            if (!pbEl || !kurEl) return;
            var tryMi = pbEl.value === 'TRY';
            kurEl.disabled = tryMi;
            if (tryMi) kurEl.value = '';
        }
        if (pbEl) { kurDurum(); pbEl.addEventListener('change', function () { kurDurum(); hesapla(); }); }

        function kartCoz(tr, kullaniciDegistirdi, metinYaz) {
            var inp = tr.querySelector('input[name="kart_ara[]"]'), hid = tr.querySelector('input[name="kart_id[]"]');
            var br = tr.querySelector('input[name="birim[]"]'), kdv = tr.querySelector('select[name="kdv_orani[]"]');
            if (!inp || !hid) return;
            var eskiId = hid.value;
            var ar = katla(inp.value), kodAday = katla(String(inp.value || '').split(' — ')[0]), bul = null;
            if (ar !== '') {
                for (var i = 0; i < veri.kartlar.length; i++) {
                    var k = veri.kartlar[i];
                    if (katla(k.etiket) === ar || katla(k.kod) === ar || katla(k.ad) === ar || (kodAday !== '' && katla(k.kod) === kodAday)) { bul = k; break; }
                }
            }
            var yeniId = bul ? String(bul.id) : '';
            hid.value = yeniId;
            if (bul && metinYaz) inp.value = bul.etiket;
            if (kullaniciDegistirdi && bul && yeniId !== eskiId) {
                if (br) br.value = bul.birim;
                if (kdv) kdv.value = String(bul.kdv);
            }
        }

        function hesapla() {
            var pb = pbEl ? pbEl.value : 'TRY', brutT = 0, indT = 0, matT = 0, kdvT = 0, parcaT = 0, birimTop = {};
            var secTr = tbody.querySelector('tr[aria-selected="true"]') || tbody.rows[0];
            Array.prototype.forEach.call(tbody.rows, function (tr) {
                var mik = sayiOku(tr.querySelector('input[name="miktar[]"]').value);
                var fiy = sayiOku(tr.querySelector('input[name="birim_fiyat[]"]').value);
                var prc = sayiOku((tr.querySelector('input[name="ek_parca[]"]') || {}).value);
                var iskO = sayiOku((tr.querySelector('input[name="indirim_orani[]"]') || {}).value);
                var kdvO = sayiOku((tr.querySelector('select[name="kdv_orani[]"]') || {}).value);
                var br = (tr.querySelector('input[name="birim[]"]').value || '').trim().toLocaleUpperCase('tr-TR');
                var brut = Math.round(mik * fiy * 100) / 100;
                var isk = Math.round(brut * iskO) / 100;
                var mat = Math.max(0, Math.round((brut - isk) * 100) / 100);
                var kdv = Math.round(mat * kdvO) / 100;
                var net = Math.round((mat + kdv) * 100) / 100;
                var hBr = tr.querySelector('[data-sg-h="brut"]'), hNet = tr.querySelector('[data-sg-h="net"]');
                if (hBr) hBr.textContent = brut > 0 ? paraBicim(brut, pb) : '';
                if (hNet) hNet.textContent = net > 0 ? paraBicim(net, pb) : '';
                if (prc > 0) parcaT += prc;
                if (mik > 0 && br) birimTop[br] = (birimTop[br] || 0) + mik;
                if (fiy > 0 && mik > 0) {
                    brutT += brut; indT += isk; matT += mat; kdvT += kdv;
                }
                if (tr === secTr) {
                    var setS = function (k, v) { var el = fm.querySelector('[data-sg-s-' + k + ']'); if (el) el.textContent = v; };
                    setS('ko', '0,0');
                    setS('isk1', iskO.toLocaleString('tr-TR', { minimumFractionDigits: 1, maximumFractionDigits: 2 }));
                    setS('rusum', '0,0');
                    setS('kdv-oran', String(kdvO));
                    setS('kdv', paraBicim(kdv, pb));
                    setS('parti', (tr.querySelector('input[name="lot[]"]') || {}).value || '');
                    setS('marka', (tr.querySelector('input[name="ek_marka[]"]') || {}).value || '');
                }
            });
            var netT = Math.round((matT + kdvT) * 100) / 100;
            var setT = function (k, v) { var el = fm.querySelector('[data-sg-top="' + k + '"]'); if (el) el.textContent = paraBicim(v, pb); };
            setT('brut', brutT); setT('indirim', indT); setT('rusum', 0); setT('matrah', matT);
            setT('kdv', kdvT); setT('fatura', netT); setT('odenecek', netT);
            var pt = fm.querySelector('[data-sg-top-parca]');
            if (pt) pt.textContent = parcaT > 0 ? parcaT.toLocaleString('tr-TR', { maximumFractionDigits: 3 }) : '0';
            var i1 = fm.querySelector('[data-sg-top-isk1]'); if (i1) i1.textContent = paraBicim(indT, pb);
            var i2 = fm.querySelector('[data-sg-top-isk2]'); if (i2) i2.textContent = paraBicim(0, pb);
            var i3 = fm.querySelector('[data-sg-top-isk3]'); if (i3) i3.textContent = paraBicim(0, pb);
            var tv = fm.querySelector('[data-sg-top-tev]'); if (tv) tv.textContent = paraBicim(0, pb);
            var mt = fm.querySelector('[data-sg-top-miktar]');
            if (mt) {
                var parts = Object.keys(birimTop).map(function (b) { return (b === 'KG' ? Math.round(birimTop[b]).toLocaleString('tr-TR') : birimTop[b].toLocaleString('tr-TR', { maximumFractionDigits: 3 })) + ' ' + b; });
                mt.textContent = parts.length ? parts.join(' · ') : '0';
            }
            var ss = fm.querySelector('[data-sg-satir-say]');
            if (ss) ss.textContent = '(' + tbody.rows.length + ') (1)';
        }

        function satirEkle(odak) {
            if (!sablon || !tbody) return false;
            var klon = document.importNode(sablon.content, true), tr = klon.querySelector('tr');
            tbody.appendChild(tr);
            Array.prototype.forEach.call(tbody.rows, function (x) { x.setAttribute('aria-selected', x === tr ? 'true' : 'false'); });
            degisti = true;
            hesapla();
            if (odak) { var inp = tr.querySelector('input[name="kart_ara[]"]'); if (inp) inp.focus(); }
            return true;
        }
        fm._satirEkle = satirEkle;

        function odaklanabilir(kok) {
            if (!kok) return [];
            return Array.prototype.filter.call(kok.querySelectorAll('input:not([type=hidden]):not([type=radio]):not([type=checkbox]), select'), function (x) {
                return !x.disabled && (!x.getClientRects || x.getClientRects().length > 0) && (!x.closest || !x.closest('[hidden]'));
            });
        }
        function satirDolu(tr) {
            var h = tr.querySelector('input[name="kart_id[]"]'), a = tr.querySelector('input[name="kart_ara[]"]'), m = tr.querySelector('input[name="miktar[]"]');
            return !!((h && h.value) || (a && a.value.trim()) || (m && m.value.trim()));
        }
        function odakVer(el) {
            if (!el) return;
            el.focus();
            if (el.select && el.tagName === 'INPUT') { try { el.select(); } catch (x) {} }
        }
        function sonraki(t) {
            var tr = t.closest && t.closest('#sgSatirGovde tr');
            if (tr) {
                var h = odaklanabilir(tr), i = h.indexOf(t);
                if (i >= 0 && i < h.length - 1) { odakVer(h[i + 1]); return; }
                if (tr === tbody.rows[tbody.rows.length - 1]) { if (satirDolu(tr)) satirEkle(true); return; }
                var n = odaklanabilir(tr.nextElementSibling)[0];
                if (n) odakVer(n);
                return;
            }
            var kap = (t.closest && (t.closest('.sg-form') || t.closest('.sg-sekme'))) || fm;
            var tum = odaklanabilir(kap), j = tum.indexOf(t);
            if (j >= 0 && j < tum.length - 1) { odakVer(tum[j + 1]); return; }
            if (t.closest && t.closest('.sg-form') && tbody.rows.length) {
                odakVer(odaklanabilir(tbody.rows[0])[0]);
            }
        }

        // Plaka senkronu (üst kutu ↔ Nakliye sekmesi)
        fm.addEventListener('input', function (e) {
            degisti = true;
            var es = e.target.getAttribute && e.target.getAttribute('data-sg-es');
            if (es) fm.querySelectorAll('[data-sg-es="' + es + '"]').forEach(function (x) { if (x !== e.target) x.value = e.target.value; });
            if (e.target.closest && e.target.closest('#sgSatirGovde')) {
                if (e.target.name === 'kart_ara[]') kartCoz(e.target.closest('tr'), true, false);
                hesapla();
            }
        });
        fm.addEventListener('change', function (e) {
            degisti = true;
            if (e.target.closest && e.target.closest('#sgSatirGovde')) {
                if (e.target.name === 'kart_ara[]') kartCoz(e.target.closest('tr'), true, true);
                hesapla();
            }
        });
        fm.addEventListener('keydown', function (e) {
            var t = e.target;
            if ((e.ctrlKey || e.metaKey) && (e.key === 's' || e.key === 'S')) {
                e.preventDefault(); fm.requestSubmit(); return;
            }
            if (e.key === 'Enter' && !e.shiftKey && !e.altKey && !e.ctrlKey && !e.metaKey && t && t.matches && t.matches('input:not([type=submit]):not([type=button]):not([type=checkbox]):not([type=radio]), select')) {
                e.preventDefault();
                if (t.name === 'kart_ara[]') { kartCoz(t.closest('tr'), true, true); hesapla(); }
                else if (t.id === 'sgCariAra') cariCoz();
                sonraki(t);
            }
        });
        tbody.addEventListener('click', function (e) {
            var tr = e.target.closest('tr'); if (!tr) return;
            if (e.target.closest('[data-sg-satir-sil]')) {
                if (tbody.rows.length <= 1) {
                    tr.querySelectorAll('input[type="text"], input[type="hidden"][name="kart_id[]"], input[type="hidden"][name="ek_satir_id[]"]').forEach(function (x) { x.value = ''; });
                } else tr.remove();
                degisti = true; hesapla(); return;
            }
            Array.prototype.forEach.call(tbody.rows, function (x) { x.setAttribute('aria-selected', x === tr ? 'true' : 'false'); });
            hesapla();
        });
        fm.addEventListener('click', function (e) {
            if (e.target.closest('[data-sg-satir-ekle]')) { satirEkle(true); return; }
            if (e.target.closest('[data-sg-kantar-ac]') && KM) { KM.hidden = false; var a = KM.querySelector('#stKantarAra'); if (a) a.focus(); return; }
            if (e.target.closest('[data-sg-eksi-onay]')) { fm.querySelector('input[name="eksiye_izin"]').value = '1'; fm.requestSubmit(); }
        });

        fm.addEventListener('submit', function (e) {
            e.preventDefault();
            cariCoz();
            Array.prototype.forEach.call(tbody.rows, function (tr) { kartCoz(tr, false, false); });
            var hataEl = fm.querySelector('.sg-form-hata'), eksikEl = fm.querySelector('#stEksik');
            if (hataEl) { hataEl.hidden = true; hataEl.textContent = ''; }
            if (eksikEl) eksikEl.hidden = true;
            fm.querySelectorAll('.sg-hatali').forEach(function (x) { x.classList.remove('sg-hatali'); });
            var btn = fm.querySelector('[data-sg-kaydet]'); if (btn) btn.disabled = true;
            fetch('stok_kaydet.php', { method: 'POST', body: new FormData(fm), headers: { 'X-Requested-With': 'fetch', 'Accept': 'application/json' }, credentials: 'same-origin' })
                .then(function (r) { return r.json().then(function (j) { return { status: r.status, body: j }; }); })
                .then(function (res) {
                    if (btn) btn.disabled = false;
                    var s = res.body || {};
                    if (res.status === 409 && s.kod === 'yetersiz_stok' && eksikEl) {
                        var t = (s.eksikler || []).map(function (x) { return x.ad + ' (' + x.mevcut + ' / ' + x.istenen + ')'; }).join(', ');
                        eksikEl.querySelector('[data-eksik-metin]').textContent = t || (s.hata || 'Stok eksiye düşecek.');
                        eksikEl.hidden = false; return;
                    }
                    if (!s.ok) {
                        if (hataEl) { hataEl.textContent = s.hata || 'Kaydedilemedi.'; hataEl.hidden = false; }
                        Object.keys(s.alanlar || {}).forEach(function (a) { var el = fm.querySelector('[name="' + a + '"]'); if (el) el.classList.add('sg-hatali'); });
                        Object.keys(s.satir_hatalari || {}).forEach(function (ri) {
                            var tr = tbody.rows[parseInt(ri, 10)]; if (!tr) return;
                            Object.keys(s.satir_hatalari[ri] || {}).forEach(function (a) { var el = tr.querySelector('[name="' + a + '[]"]'); if (el) el.classList.add('sg-hatali'); });
                        });
                        return;
                    }
                    degisti = false;
                    gizle();
                    history.replaceState(null, '', listeUrl);
                    var msg = s.mesaj || 'Fiş kaydedildi.';
                    durumYaz(msg, /ek bilgiler kaydedilemedi/i.test(msg));
                    listeYukle(listeUrl, { yerinde: true, anahtar: 'id:' + s.id });
                })
                .catch(function () { if (btn) btn.disabled = false; if (hataEl) { hataEl.textContent = 'Sunucuya ulaşılamadı.'; hataEl.hidden = false; } });
        });

        hesapla();
    }

    /* ── Tıklama ve Klavye Olayları ── */
    T.addEventListener('click', function (e) {
        var tr = e.target.closest ? e.target.closest('tr[data-sg-satir]') : null;
        if (!tr || e.button !== 0) return;
        var a = e.target.closest('a'), td = e.target.closest('td');
        if (a && (e.ctrlKey || e.metaKey || e.shiftKey)) return;
        e.preventDefault();
        if (!genis.matches) { satirAc(tr, false); return; }
        sec(tr, false, td ? td.getAttribute('data-col') : '');
        odakla();
    });
    T.addEventListener('dblclick', function (e) {
        var tr = e.target.closest ? e.target.closest('tr[data-sg-satir]') : null;
        if (tr && genis.matches) { e.preventDefault(); satirAc(tr, false); }
    });

    document.getElementById('sgListeKol').addEventListener('click', function (e) {
        var chip = e.target.closest ? e.target.closest('#sgSuzgecler a, .sg-sayfalar a, #sgSonucYok a') : null;
        if (chip && e.button === 0 && !e.ctrlKey && !e.metaKey && !e.shiftKey) { e.preventDefault(); listeAc(chip.getAttribute('href')); return; }
        var b = e.target.closest ? e.target.closest('[data-sg-arac]') : null; if (!b) return;
        var k = b.getAttribute('data-sg-arac'), tr = secili();
        if (k === 'bul') { e.preventDefault(); bulAc(); }
        else if (k === 'ekle' && izinEkle) { e.preventDefault(); pencereGit('stok_giris_fisleri.php?yeni=1'); }
        else if (k === 'duzelt' && tr && !b.disabled) { e.preventDefault(); satirAc(tr, true); }
        else if (k === 'cogalt' && tr && !b.disabled) { e.preventDefault(); pencereGit('stok_giris_fisleri.php?kopya=' + tr.getAttribute('data-id')); }
        else if (k === 'sil' && tr && !b.disabled) { e.preventDefault(); silBaslat(parseInt(tr.getAttribute('data-id') || '0', 10), tr.getAttribute('data-durum'), tr.getAttribute('data-belge-no')); }
    });

    govde.addEventListener('click', function (e) {
        var g = e.target.closest ? e.target.closest('[data-sg-pencere-git]') : null;
        if (g && e.button === 0 && !e.ctrlKey && !e.metaKey && !e.shiftKey) { e.preventDefault(); pencereGit(g.getAttribute('href')); return; }
        var s = e.target.closest ? e.target.closest('[data-sg-sil]') : null;
        if (s) { e.preventDefault(); silBaslat(parseInt(s.getAttribute('data-id') || '0', 10), s.getAttribute('data-durum'), s.getAttribute('data-belge-no')); }
    });

    P.addEventListener('click', function (e) { if (e.target === P && !genis.matches) kapat(); });

    window.addEventListener('popstate', function () {
        if (atlaPop) { atlaPop = false; return; }
        if ((acikMi() || kucukMu()) && !birak()) { atlaPop = true; history.forward(); return; }
        var q = new URLSearchParams(location.search);
        if (q.get('id') || q.get('duzelt') || q.get('sebo') || q.get('yeni') || q.get('kopya')) { pencereYukle(location.href, false); }
        else {
            if (acikMi() || kucukMu()) gizle();
            var cur = location.pathname + location.search;
            var prev = new URL(listeUrl, location.href);
            if (cur !== prev.pathname + prev.search) listeYukle(cur);
        }
    });

    document.addEventListener('keydown', function (e) {
        if (e.defaultPrevented) return;
        if (e.key === 'Escape') {
            if (IM && !IM.hidden) { e.preventDefault(); IM.hidden = true; return; }
            if (KM && !KM.hidden) { e.preventDefault(); KM.hidden = true; return; }
        }
        if (baskaModal()) return;
        if (e.key === 'F2' && !e.repeat) {
            e.preventDefault();
            var f = govde.querySelector('#sgDetay form.sg-form-kok, form#sgDetay');
            if (penceredeMi() && f && f._satirEkle) { f._satirEkle(true); return; }
            if (izinEkle) pencereGit('stok_giris_fisleri.php?yeni=1');
            return;
        }
        if (((e.key === 'F9' && !e.repeat) || ((e.ctrlKey || e.metaKey) && (e.key === 's' || e.key === 'S'))) && penceredeMi()) {
            var fm = govde.querySelector('#sgDetay form.sg-form-kok, form#sgDetay');
            if (fm) { e.preventDefault(); fm.requestSubmit(); }
            return;
        }
        if (penceredeMi()) {
            if (e.key === 'Escape') { e.preventDefault(); kapat(); }
            return;
        }
        // Liste klavye kısayolları
        var tag = (document.activeElement && document.activeElement.tagName) || '';
        if (tag === 'INPUT' || tag === 'SELECT' || tag === 'TEXTAREA') return;
        var rows = satirlar(), tr = secili(), idx = rows.indexOf(tr);
        if (e.key === 'ArrowDown' && rows.length) { e.preventDefault(); sec(rows[Math.min(rows.length - 1, idx < 0 ? 0 : idx + 1)], true); }
        else if (e.key === 'ArrowUp' && rows.length) { e.preventDefault(); sec(rows[Math.max(0, idx < 0 ? 0 : idx - 1)], true); }
        else if ((e.key === 'ArrowRight' || e.key === 'ArrowLeft') && tr) {
            var cs = gorunurHucreler(tr), ci = cs.indexOf(hucre());
            var next = cs[e.key === 'ArrowRight' ? Math.min(cs.length - 1, ci + 1) : Math.max(0, ci - 1)];
            if (next) { e.preventDefault(); sec(tr, true, next.getAttribute('data-col')); }
        }
        else if (e.key === ' ' && !e.repeat) { e.preventDefault(); bulAc(); }
        else if ((e.key === 'Enter' || e.key === 'F4') && tr) { e.preventDefault(); satirAc(tr, e.key === 'F4'); }
        else if (e.key === 'F3' && tr && !tr.hasAttribute('data-salt-okunur') && izinSil) { e.preventDefault(); silBaslat(parseInt(tr.getAttribute('data-id') || '0', 10), tr.getAttribute('data-durum'), tr.getAttribute('data-belge-no')); }
        else if (e.ctrlKey && e.shiftKey && (e.key === 'D' || e.key === 'd') && tr && tr.getAttribute('data-kaynak') === 'yerel' && izinEkle) { e.preventDefault(); pencereGit('stok_giris_fisleri.php?kopya=' + tr.getAttribute('data-id')); }
    });

    // İlk yükleme durumu
    try { var kk = sessionStorage.getItem('sgKol'); if (kk) KOL = kk; } catch (x) {}
    var ilk = secili() || satirlar()[0] || null;
    if (ilk) sec(ilk, false);
    else aracDurumu(null);
    if (acikMi()) formuBagla();

    // SEBO eşitlemesi açıkken canlı yenileme (form açıkken sormaz)
    if (SAYFA.hasAttribute('data-canli')) {
        var canliIz = '', canliSn = 5000;
        var canliMesgul = function () {
            if (document.hidden || baskaModal()) return true;
            if (acikMi() && govde.querySelector('form.sg-form-kok')) return true;
            return false;
        };
        var canliSor = function () {
            if (canliMesgul()) { setTimeout(canliSor, canliSn); return; }
            var adres = location.search;
            var q = new URLSearchParams(adres);
            q.set('parca', 'canli'); q.set('iz', canliIz);
            fetch(location.pathname + '?' + q.toString(), { headers: { 'X-Requested-With': 'fetch', 'Accept': 'application/json' }, credentials: 'same-origin' })
                .then(function (r) { return r.status === 204 ? null : (r.ok ? r.json() : Promise.reject(r.status)); })
                .then(function (o) {
                    canliSn = 5000;
                    if (!o || !o.ok || location.search !== adres || canliMesgul()) return;
                    canliIz = o.iz || '';
                    if (o.liste) {
                        var doc = new DOMParser().parseFromString(o.liste, 'text/html');
                        var y = doc.getElementById('sgListeKol'), g = y && y.querySelector('#sgListe tbody');
                        if (g) {
                            var eski = secili();
                            var anahtar = eski ? (eski.getAttribute('data-id') ? 'id:' + eski.getAttribute('data-id') : 'sebo:' + eski.getAttribute('data-sebo-ref')) : '';
                            g = document.importNode(g, true);
                            if (Duzen) Duzen.sirala(g);
                            T.tBodies[0].replaceWith(g);
                            kaydir.hidden = y.querySelector('#sgTabloKap').hidden;
                            ['.sg-bekleyen-kap', '#sgSonucYok', '.sg-alt'].forEach(function (sel) { degisen(document.getElementById('sgListeKol'), y, sel); });
                            var p = anahtar.split(':'), tr = p[1] ? T.querySelector('tr[data-sg-satir][' + (p[0] === 'sebo' ? 'data-sebo-ref' : 'data-id') + '="' + parseInt(p[1], 10) + '"]') : null;
                            sec(tr || satirlar()[0] || null, false);
                        }
                    }
                    if (o.detay && acikMi() && !govde.querySelector('form.sg-form-kok')) {
                        var dd = new DOMParser().parseFromString(o.detay, 'text/html').getElementById('sgDetay');
                        if (dd) { govde.textContent = ''; govde.appendChild(document.importNode(dd, true)); formuBagla(); }
                    }
                })
                .catch(function () { canliSn = 30000; })
                .then(function () { setTimeout(canliSor, canliSn); });
        };
        setTimeout(canliSor, canliSn);
    }

    window.sgEkran = { kapat: kapat, hucreDuzelt: function () { var tr = secili(); if (tr) sec(tr, false); } };
})();
