/* =========================================================
 * assets/kasa-fisleri.js — v783 Kasa Fişleri: Palet Fişleri liste davranışı + Kasa Fişi, Virman, Özetler ve Ekstre pencereleri
 * F2 Ekle · F3 Sil · F4 / Enter / çift tık Aç · Boşluk Bul · F9 / Ctrl+S Kaydet · Esc Kapat. Enter yalnız sonraki kutuya geçer, kaydetmez.
 * ========================================================= */
(function () {
    'use strict';
    var page = document.getElementById('kfPage');
    if (!page) return;
    function el(id) { return document.getElementById(id); }

    var csrf = page.getAttribute('data-csrf') || '';
    var canCreate = page.getAttribute('data-can-create') === '1', canDel = page.getAttribute('data-can-delete') === '1';
    var GIZLI = (page.getAttribute('data-gizli') || '').split(',');
    var VERI = {};
    try { VERI = JSON.parse((el('kfVeri') || {}).textContent || '{}'); } catch (x) { VERI = {}; }
    var filtreForm = el('kfFiltreForm'), tablo = el('kfListe'), tbody = el('kfGovde'), altAck = el('kfAltAciklama'), topSayi = el('kfToplam'), bulCipler = el('kfCipler');
    var ortu = el('kfPencere'), kutu = ortu.querySelector('.kf-pencere'), baslikEl = el('kfPencereBaslik'), govde = el('kfPencereGovde'), surukle = el('kfSurukle');
    var bulDlg = el('kfBulDialog'), bulForm = el('kfBulForm'), bulKol = el('kfBulKolon'), bulMod = el('kfBulMod'), bulMetin = el('kfBulMetin');
    var sutunDlg = el('kfSutunDialog'), sutunListe = el('kfSutunListe'), silDlg = el('kfSilDialog'), baglam = el('kfBaglam');
    var aktifFiltreler = {}, seciliKolon = 'tarih', ilkHal = '';

    function trKucuk(s) {
        return String(s || '').replace(/İ/g, 'i').replace(/I/g, 'ı').toLowerCase().trim();
    }
    function satirlar() { return Array.prototype.filter.call(tbody.querySelectorAll('tr[data-id]'), function (tr) { return !tr.hidden; }); }
    function seciliSatir() { return tbody.querySelector('tr.kf-row-selected:not([hidden])') || satirlar()[0] || null; }
    function gorunurHucreler(tr) { return Array.prototype.filter.call(tr.querySelectorAll('td[data-col]'), function (td) { return !td.hidden; }); }
    function satirId(tr) { return tr ? parseInt(tr.getAttribute('data-id') || '0', 10) : 0; }
    function pencereAcikMi() { return !ortu.hidden; }
    function dialogAcikMi() { return bulDlg.open || sutunDlg.open || silDlg.open; }

    // ── Süzgeç ──
    el('kfKasa').addEventListener('change', function () { filtreForm.submit(); });

    // ── Satır ve hücre seçimi ──
    function sec(tr, kol, kaydir) {
        if (!tr || !tr.hasAttribute('data-id')) return;
        tbody.querySelectorAll('tr.kf-row-selected').forEach(function (x) { x.classList.remove('kf-row-selected'); x.setAttribute('aria-selected', 'false'); });
        tbody.querySelectorAll('td.kf-cell-selected').forEach(function (x) { x.classList.remove('kf-cell-selected'); });
        tr.classList.add('kf-row-selected');
        tr.setAttribute('aria-selected', 'true');
        var td = (kol && tr.querySelector('td[data-col="' + kol + '"]:not([hidden])')) || gorunurHucreler(tr)[0];
        if (td) { td.classList.add('kf-cell-selected'); seciliKolon = td.getAttribute('data-col') || 'tarih'; }
        altAck.textContent = tr.getAttribute('data-aciklama') || '';
        if (kaydir && tr.scrollIntoView) tr.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    }
    tbody.addEventListener('click', function (e) {
        var td = e.target.closest('td[data-col]'), tr = e.target.closest('tr[data-id]');
        if (tr) sec(tr, td ? td.getAttribute('data-col') : seciliKolon, false);
    });
    tbody.addEventListener('dblclick', function (e) { var tr = e.target.closest('tr[data-id]'); if (tr) { sec(tr, seciliKolon, false); islem('duzelt'); } });

    // ── Sağ tık menüsü ──
    function baglamKapat() { baglam.hidden = true; }
    tbody.addEventListener('contextmenu', function (e) {
        var tr = e.target.closest('tr[data-id]');
        if (!tr) return;
        e.preventDefault();
        var td = e.target.closest('td[data-col]');
        sec(tr, td ? td.getAttribute('data-col') : seciliKolon, false);
        baglam.hidden = false;
        baglam.style.left = Math.max(8, Math.min(e.clientX, window.innerWidth - (baglam.offsetWidth || 200) - 8)) + 'px';
        baglam.style.top = Math.max(8, Math.min(e.clientY, window.innerHeight - (baglam.offsetHeight || 240) - 8)) + 'px';
    });
    document.addEventListener('click', function (e) { if (!baglam.hidden && !e.target.closest('#kfBaglam')) baglamKapat(); });

    // ── İşlemler: üst çubuk, sağ tık ve kısayollar aynı yoldan ──
    function kasaId() { return el('kfKasa').value || '0'; }
    function islem(ad) {
        var tr = seciliSatir(), id = satirId(tr);
        if (ad === 'bul') bulAc();
        else if (ad === 'ekle') { if (canCreate) pencereAc({ tur: 'fis', kasa: kasaId() }, 'Kasa Fişi (Yeni)'); }
        else if (ad === 'virman') { if (canCreate) pencereAc({ tur: 'virman', kasa: kasaId() }, 'Kasa Virman Fişi (Yeni)'); }
        else if (ad === 'cogalt') { if (canCreate && id) pencereAc({ kopya: id }, 'Kasa Fişi (Çoğalt)'); }
        else if (ad === 'duzelt') { if (id) pencereAc({ id: id }, 'Kasa Fişi', true); }
        else if (ad === 'ozet') pencereAc({ tur: 'ozet' }, 'Kasa Özetleri');
        else if (ad === 'ekstre') {
            var b = new Date(), iki = function (n) { return (n < 10 ? '0' : '') + n; };
            pencereAc({ tur: 'ekstre', kasa: kasaId(), bas: el('kfBas').value, bit: b.getFullYear() + '-' + iki(b.getMonth() + 1) + '-' + iki(b.getDate()) }, 'Kasa Ekstresi');
        }
        else if (ad === 'sil') silAc();
    }
    page.addEventListener('click', function (e) {
        var b = e.target.closest('[data-kf]');
        if (!b || b.disabled) return;
        baglamKapat();
        islem(b.getAttribute('data-kf'));
    });

    // ── Sil: geçerli fişte iptal eder, iptal edilmiş fişte listeden kaldırır ──
    var silId = 0, silIkinci = false;
    function silAc() {
        if (!canDel || silDlg.open) return;
        var d = pencereAcikMi() ? el('kfDetay') : null, id = d ? parseInt(d.getAttribute('data-id') || '0', 10) : satirId(seciliSatir());
        if (!id) return;
        var tr = tbody.querySelector('tr[data-id="' + id + '"]');
        if (tr && tr.getAttribute('data-kaynakli') === '1') { bildir('Bu hareket başka bir belgeye bağlı; o belgeden silinir.'); return; }
        silId = id; silIkinci = !!tr && tr.getAttribute('data-iptal') === '1';
        var no = tr ? tr.getAttribute('data-belge') : '';
        el('kfSilMetin').textContent = silIkinci ? (no + ' numaralı fiş zaten iptal. Listeden de kaldırılsın mı?') : (no + ' numaralı fiş iptal edilsin mi? Fiş kırmızı görünür ve bakiyeden çıkar.');
        el('kfSilHata').hidden = true;
        el('kfSilOnay').disabled = false;
        silDlg.showModal();
        el('kfSilOnay').focus();
    }
    el('kfSilForm').addEventListener('submit', function (e) {
        e.preventDefault();
        var btn = el('kfSilOnay'); btn.disabled = true;
        var fd = new URLSearchParams();
        fd.set('csrf', csrf); fd.set('islem', 'hareket_iptal'); fd.set('id', String(silId)); fd.set('geri', 'kasa_fisleri.php');
        if (silIkinci) fd.set('ikinci', '1'); else fd.set('neden', 'SİLİNDİ');
        gonder(fd).then(function (j) {
            if (!j.ok) { btn.disabled = false; el('kfSilHata').textContent = j.hata || 'Silinemedi.'; el('kfSilHata').hidden = false; return; }
            if (j.uyari) window.alert(j.uyari);
            yenile();
        });
    });
    el('kfSilVazgec').addEventListener('click', function () { silDlg.close(); });
    el('kfSilKapat').addEventListener('click', function () { silDlg.close(); });
    function bildir(m) {
        el('kfSilMetin').textContent = m; el('kfSilHata').hidden = true; el('kfSilOnay').disabled = true;
        if (!silDlg.open) silDlg.showModal();
    }
    function gonder(fd) {
        return fetch('kasa_kaydet.php', { method: 'POST', credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch', 'Accept': 'application/json' }, body: fd })
            .then(function (r) { return r.json().catch(function () { return { ok: false, hata: 'Sunucu yanıtı okunamadı.' }; }); })
            .catch(function () { return { ok: false, hata: 'Bağlantı hatası.' }; });
    }
    /** Kayıttan sonra aynı süzgeçle liste (kayıt görünsün diye başlangıç tarihi gerekirse geriye alınır). */
    function yenile(tarih) {
        var u = new URL(location.href);
        ['id', 'yeni', 'kopya', 'virman'].forEach(function (k) { u.searchParams.delete(k); });
        u.searchParams.set('kasa', kasaId());
        var bas = el('kfBas').value;
        u.searchParams.set('bas', tarih && bas && tarih < bas ? tarih : bas);
        if (u.href === location.href) location.reload(); else location.href = u.pathname + u.search;
    }

    // ── Bul (sütun süzgeci) ──
    function bulUygula() {
        var gorunen = 0;
        tbody.querySelectorAll('tr[data-id]').forEach(function (tr) {
            var ok = true;
            Object.keys(aktifFiltreler).forEach(function (k) {
                if (!ok) return;
                var f = aktifFiltreler[k];
                var td = tr.querySelector('td[data-col="' + k + '"]');
                var v = trKucuk(td ? td.getAttribute('data-val') : '');
                var q = trKucuk(f.metin);
                if (f.mod === 'dolu') ok = v !== '';
                else if (f.mod === 'bos') ok = v === '';
                else if (f.mod === 'esit') ok = v === q;
                else if (f.mod === 'baslar') ok = v.indexOf(q) === 0;
                else ok = v.indexOf(q) >= 0;
            });
            tr.hidden = !ok;
            if (ok) gorunen++;
        });
        if (topSayi) topSayi.textContent = String(gorunen);
        if (bulCipler) {
            bulCipler.innerHTML = '';
            Object.keys(aktifFiltreler).forEach(function (k) {
                var f = aktifFiltreler[k];
                var th = tablo.querySelector('thead th[data-col="' + k + '"]');
                var ad = th ? th.textContent.trim() : k;
                var chip = document.createElement('span');
                chip.className = 'kf-filtre-chip';
                chip.textContent = ad + ': ' + (f.mod === 'dolu' ? 'Dolu' : (f.mod === 'bos' ? 'Boş' : f.metin)) + ' ';
                var b = document.createElement('button');
                b.type = 'button'; b.textContent = '×'; b.title = 'Kaldır';
                b.addEventListener('click', function () { delete aktifFiltreler[k]; bulUygula(); });
                chip.appendChild(b);
                bulCipler.appendChild(chip);
            });
        }
        var s = seciliSatir();
        if (s) sec(s, seciliKolon, false);
    }

    function bulAc() {
        if (!bulDlg) return;
        if (bulKol && seciliKolon) bulKol.value = seciliKolon;
        var mevcut = aktifFiltreler[bulKol.value];
        if (bulMod) bulMod.value = mevcut ? mevcut.mod : 'icerir';
        if (bulMetin) {
            bulMetin.value = mevcut ? mevcut.metin : '';
            bulMetin.disabled = (bulMod.value === 'dolu' || bulMod.value === 'bos');
        }
        if (!bulDlg.open) bulDlg.showModal();
        if (bulMetin && !bulMetin.disabled) { bulMetin.focus(); bulMetin.select(); }
    }
    if (bulMod) bulMod.addEventListener('change', function () {
        if (bulMetin) bulMetin.disabled = (bulMod.value === 'dolu' || bulMod.value === 'bos');
    });
    if (bulForm) bulForm.addEventListener('submit', function (e) {
        e.preventDefault();
        var k = bulKol.value, m = bulMod.value, t = (bulMetin.value || '').trim();
        if (m !== 'dolu' && m !== 'bos' && t === '') delete aktifFiltreler[k];
        else aktifFiltreler[k] = { mod: m, metin: t };
        bulUygula();
        bulDlg.close();
    });
    var btnBulKapat = document.getElementById('kfBulKapat');
    var btnBulTemiz = document.getElementById('kfBulTemizle');
    if (btnBulKapat) btnBulKapat.addEventListener('click', function () { bulDlg.close(); });
    if (btnBulTemiz) btnBulTemiz.addEventListener('click', function () { aktifFiltreler = {}; bulUygula(); bulDlg.close(); });

    // ── Sütun görünürlüğü & genişlik kaydı (localStorage: kullanıcı genişliği değiştirirse hatırlanır) ──
    var TERCIH_ANAHTAR = 'kasa_fisleri_tablo_v1';
    function tercihYukle() {
        var raw = null;
        try { raw = window.localStorage && window.localStorage.getItem(TERCIH_ANAHTAR); } catch (x) {}
        if (!raw) return;
        var t = null;
        try { t = JSON.parse(raw); } catch (x) { return; }
        if (!t || typeof t !== 'object') return;
        if (t.genislik && typeof t.genislik === 'object') {
            Object.keys(t.genislik).forEach(function (k) {
                var w = parseInt(t.genislik[k], 10);
                if (w >= 18 && w <= 600) {
                    var c = tablo.querySelector('colgroup col[data-col="' + k + '"]');
                    if (c) c.style.width = w + 'px';
                }
            });
        }
        if (Array.isArray(t.gizli)) {
            var gMap = {};
            t.gizli.forEach(function (k) { gMap[k] = true; });
            var gorunurVar = false;
            tablo.querySelectorAll('colgroup col[data-col]').forEach(function (c) {
                if (!gMap[c.getAttribute('data-col')]) gorunurVar = true;
            });
            if (gorunurVar) {
                tablo.querySelectorAll('[data-col]').forEach(function (el) { el.hidden = !!gMap[el.getAttribute('data-col')]; });
                if (sutunListe) {
                    sutunListe.querySelectorAll('input[type="checkbox"]').forEach(function (cb) { cb.checked = !gMap[cb.value]; });
                }
            }
        }
    }
    function tercihKaydet() {
        var gen = {}, gizli = [], sira = [];
        tablo.querySelectorAll('colgroup col[data-col]').forEach(function (c) {
            var k = c.getAttribute('data-col');
            sira.push(k);
            if (c.hidden) gizli.push(k);
            var w = parseInt(c.style.width, 10);
            if (w > 0) gen[k] = w;
        });
        try {
            if (window.localStorage) window.localStorage.setItem(TERCIH_ANAHTAR, JSON.stringify({ sira: sira, gizli: gizli, genislik: gen }));
        } catch (x) {}
    }
    tercihYukle();

    tablo.querySelector('thead').addEventListener('dblclick', function (e) {
        if (e.target.classList.contains('kf-rs')) return;
        if (sutunDlg && !sutunDlg.open) sutunDlg.showModal();
    });
    var btnSutKapat = document.getElementById('kfSutunKapat');
    var btnSutUyg   = document.getElementById('kfSutunUygula');
    var btnSutSifir = document.getElementById('kfSutunSifirla');
    if (btnSutKapat) btnSutKapat.addEventListener('click', function () { sutunDlg.close(); });
    if (btnSutUyg) btnSutUyg.addEventListener('click', function () {
        var secilen = {};
        sutunListe.querySelectorAll('input[type="checkbox"]').forEach(function (cb) { if (cb.checked) secilen[cb.value] = true; });
        if (Object.keys(secilen).length === 0) return;
        tablo.querySelectorAll('[data-col]').forEach(function (el) { el.hidden = !secilen[el.getAttribute('data-col')]; });
        tercihKaydet();
        sutunDlg.close();
    });
    if (btnSutSifir) btnSutSifir.addEventListener('click', function () {
        sutunListe.querySelectorAll('input[type="checkbox"]').forEach(function (cb) { cb.checked = GIZLI.indexOf(cb.value) < 0; });
        tablo.querySelectorAll('[data-col]').forEach(function (el) { el.hidden = GIZLI.indexOf(el.getAttribute('data-col')) >= 0; });
        tablo.querySelectorAll('colgroup col[data-col]').forEach(function (c) {
            var dw = parseInt(c.getAttribute('data-def-w') || '0', 10);
            if (dw > 0) c.style.width = dw + 'px';
        });
        try { if (window.localStorage) window.localStorage.removeItem(TERCIH_ANAHTAR); } catch (x) {}
        sutunDlg.close();
    });

    // Sütun genişlik sürükleme (18px - 600px arası)
    tablo.querySelector('thead').addEventListener('mousedown', function (e) {
        var rs = e.target.closest('.kf-rs');
        if (!rs) return;
        e.preventDefault();
        var k = rs.getAttribute('data-rs');
        var col = tablo.querySelector('colgroup col[data-col="' + k + '"]');
        if (!col) return;
        var x0 = e.clientX, w0 = parseInt(col.style.width, 10) || rs.parentElement.offsetWidth;
        function mm(ev) { col.style.width = Math.max(18, Math.min(600, w0 + (ev.clientX - x0))) + 'px'; }
        function mu() { document.removeEventListener('mousemove', mm); document.removeEventListener('mouseup', mu); tercihKaydet(); }
        document.addEventListener('mousemove', mm);
        document.addEventListener('mouseup', mu);
    });

    // ── Pencere: açma, kapatma, sürükleme, büyütme ──
    function sorgu(p) { return Object.keys(p).map(function (k) { return encodeURIComponent(k) + '=' + encodeURIComponent(p[k] === null || p[k] === undefined ? '' : p[k]); }).join('&'); }
    function goster(baslik, html) {
        baslikEl.textContent = baslik;
        govde.innerHTML = html;
        ortu.hidden = false;
        var d = el('kfDetay');
        kutu.setAttribute('data-tur', d ? d.getAttribute('data-tur') : '');
        bagla();
    }
    function pencereAc(p, baslik, adres) {
        if (!pencereAcikMi()) { kutu.style.transform = ''; dx = dy = 0; }
        goster(baslik, '<p class="kf-ipucu" style="padding:18px;text-align:center">Yükleniyor…</p>');
        var s = sorgu(p);
        if (history.replaceState) { try { var u = new URL(location.href); u.searchParams.delete('id'); if (adres) u.searchParams.set('id', p.id); history.replaceState({}, '', u.pathname + u.search); } catch (x) { /* yok */ } }
        istekNo++;
        var no = istekNo;
        fetch('kasa_fisleri.php?parca=pencere&' + s, { credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } }).then(function (r) {
            return r.text().then(function (h) {
                if (no !== istekNo || ortu.hidden) return;
                var b = r.headers.get('X-Pencere-Baslik');
                goster(b ? decodeURIComponent(b) : baslik, h);
            });
        }).catch(function () { if (no === istekNo) govde.innerHTML = '<div class="flash flash-error">Pencere açılamadı. Bağlantınızı denetleyin.</div>'; });
    }
    var istekNo = 0;
    function formHali() { var f = el('kfForm'); return f ? new URLSearchParams(new FormData(f)).toString() : ''; }
    function pencereKapat(zorla) {
        var f = el('kfForm');
        if (!zorla && f && f.querySelector('[data-kf-kaydet]') && formHali() !== ilkHal && !window.confirm('Kaydedilmemiş değişiklik var. Pencere kapatılsın mı?')) return;
        istekNo++;
        ortu.hidden = true;
        govde.innerHTML = '';
        if (history.replaceState) { try { var u = new URL(location.href); ['id', 'yeni', 'kopya', 'virman'].forEach(function (k) { u.searchParams.delete(k); }); history.replaceState({}, '', u.pathname + u.search); } catch (x) { /* yok */ } }
        el('kfListeKol').focus({ preventScroll: true });
    }
    ortu.addEventListener('click', function (e) {
        if (e.target.closest('[data-pencere="kapat"]')) { pencereKapat(false); return; }
        if (e.target.closest('[data-pencere="buyut"]')) { kutu.classList.toggle('is-max'); if (kutu.classList.contains('is-max')) { kutu.style.transform = ''; dx = dy = 0; } }
    });
    var dx = 0, dy = 0;
    surukle.addEventListener('mousedown', function (e) {
        if (e.target.closest('button') || kutu.classList.contains('is-max') || window.innerWidth <= 767) return;
        e.preventDefault();
        var sx = e.clientX, sy = e.clientY, ox = dx, oy = dy;
        function mm(ev) { dx = ox + ev.clientX - sx; dy = oy + ev.clientY - sy; kutu.style.transform = 'translate(' + dx + 'px,' + dy + 'px)'; }
        function mu() { document.removeEventListener('mousemove', mm); document.removeEventListener('mouseup', mu); }
        document.addEventListener('mousemove', mm);
        document.addEventListener('mouseup', mu);
    });

    // ── Pencere içi ──
    function kurusCoz(s) {   // yalnız ekrandaki önizleme için; kaydı sunucu çözer
        s = String(s || '').replace(/[^\d.,]/g, '');
        if (s === '') return null;
        var n = s.indexOf(',') >= 0 ? s.replace(/\./g, '').replace(',', '.') : (/^\d{1,3}(\.\d{3})+$/.test(s) ? s.replace(/\./g, '') : s);
        n = Number(n);
        return isFinite(n) ? Math.round(n * 100) : null;
    }
    function para(k) { return (k / 100).toLocaleString('tr-TR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
    var CIKAN = { cari_odeme: 1, gider: 1, virman: 1 };
    function bagla() {
        var ek = el('kfEkstreForm');
        if (ek) { ekstreBagla(ek); return; }
        var f = el('kfForm');
        if (!f) return;
        var tur = f.elements.tur, kasa = f.elements.kasa_id || f.elements.kaynak_kasa_id, kurOto = null, eskiId = f.elements.id.value;
        function kasaBilgi() {
            var o = kasa.tagName === 'SELECT' ? kasa.options[kasa.selectedIndex] : kasa;
            var b = null;
            (VERI.kasalar || []).forEach(function (k) { if (String(k.id) === String(kasa.value)) b = k; });
            return { id: kasa.value, pb: (o && o.getAttribute('data-pb')) || '', esli: !!o && o.getAttribute('data-esli') === '1', b: b };
        }
        function guncelle() {
            var k = kasaBilgi(), t = tur.value;
            if (tur.tagName === 'SELECT') {
                Array.prototype.forEach.call(tur.options, function (o) { if (o.hasAttribute('data-essiz')) { o.hidden = k.esli; o.disabled = k.esli; } });
                if (tur.selectedIndex < 0 || tur.options[tur.selectedIndex].disabled) tur.value = 'cari_tahsilat';
                t = tur.value;
            }
            f.setAttribute('data-yon', CIKAN[t] ? 'C' : 'G');
            f.querySelectorAll('[data-turler]').forEach(function (x) {
                var acik = x.getAttribute('data-turler').split(' ').indexOf(t) >= 0;
                x.hidden = !acik;
                x.querySelectorAll('input, select').forEach(function (i) { if (acik) { if (i.hasAttribute('data-kapali')) { i.disabled = false; i.removeAttribute('data-kapali'); } } else if (!i.disabled) { i.disabled = true; i.setAttribute('data-kapali', ''); } });
            });
            f.querySelectorAll('[data-pb]').forEach(function (x) { if (x.tagName === 'SMALL') x.textContent = k.pb; });
            var kur = f.querySelector('[data-kur]');
            if (kur) { kur.hidden = k.pb === '' || k.pb === 'TRY'; if (kur.hidden) f.elements.kur.value = ''; }
            if (f.elements.hedef_kasa_id && kasa.tagName === 'SELECT') Array.prototype.forEach.call(f.elements.hedef_kasa_id.options, function (o) { o.hidden = o.disabled = o.value !== '' && o.value === kasa.value; });
            if (kurOto) kurOto.guncelle(false);
            var ku = kurusCoz(f.elements.tutar.value), ip = f.querySelector('[data-tutar-ipucu]'), tv = f.querySelector('[data-tevsik]');
            ip.textContent = k.b && ku && !eskiId ? 'Kasa bakiyesi: ' + para(k.b.bakiye) + ' → ' + para(k.b.bakiye + (CIKAN[t] ? -ku : ku)) + ' ' + k.pb : '';
            if (tv) tv.hidden = !(k.b && k.b.tip === 'nakit' && k.pb === 'TRY' && (t === 'cari_tahsilat' || t === 'cari_odeme') && ku !== null && ku >= VERI.tevsik);
        }
        function cariSec(c) {
            f.elements.cari_id.value = c ? String(c.id) : '';
            f.querySelector('[data-cari-kod]').value = c ? c.kod : '';
            if (c) f.elements.cari_ara.value = c.unvan;
            f.querySelector('[data-cari-git]').setAttribute('href', 'cari_kartlari.php' + (c ? '?id=' + c.id : ''));
        }
        function cariCoz() {
            var v = f.elements.cari_ara.value.trim(), q = trKucuk(v), l = VERI.cariler || [];
            if (v === '') { cariSec(null); return; }
            var es = l.filter(function (c) { return c.kod + ' — ' + c.unvan === v; });
            if (es.length !== 1) es = l.filter(function (c) { return trKucuk(c.kod) === q; });
            if (es.length !== 1) es = l.filter(function (c) { return trKucuk(c.unvan) === q; });
            if (es.length !== 1) es = l.filter(function (c) { return trKucuk(c.kod + ' ' + c.unvan).indexOf(q) >= 0; });   // tek eşleşme kaldıysa odur
            if (es.length === 1) cariSec(es[0]);
            else { f.elements.cari_id.value = ''; f.querySelector('[data-cari-kod]').value = ''; }
        }
        if (f.elements.cari_ara) {
            f.elements.cari_ara.addEventListener('input', function () {
                var v = this.value, l = VERI.cariler || [];
                f.elements.cari_id.value = '';
                for (var i = 0; i < l.length; i++) if (l[i].kod + ' — ' + l[i].unvan === v) { cariSec(l[i]); return; }
                f.querySelector('[data-cari-kod]').value = '';
            });
            f.elements.cari_ara.addEventListener('change', function () { if (!f.elements.cari_id.value) cariCoz(); });
            var hk = f.querySelector('[data-hk-ac]');
            if (hk && window.HizliKart) hk.addEventListener('click', function (e) {
                e.preventDefault(); e.stopPropagation();
                window.HizliKart.ac({ tur: 'cari', ad: f.elements.cari_id.value ? '' : f.elements.cari_ara.value.trim(), acan: hk, sonra: function (k) {
                    var c = { id: k.id, kod: k.kod || '', unvan: k.unvan || k.ad || '' };
                    (VERI.cariler = VERI.cariler || []).push(c); cariSec(c); f.elements.tutar.focus();
                } });
            });
        }
        if (window.DovizOto && f.elements.kur && !f.elements.kur.disabled) kurOto = window.DovizOto.bagla({ form: f, tarihEl: f.elements.tarih, kurEl: f.elements.kur, pbFn: function () { return kasaBilgi().pb || 'TRY'; } });
        f.addEventListener('change', guncelle);
        f.elements.tutar.addEventListener('input', guncelle);
        f.elements.tutar.addEventListener('focus', function () { this.select(); });
        f.addEventListener('keydown', function (e) {
            var t = e.target;
            if (e.key !== 'Enter' || e.shiftKey || e.altKey || e.ctrlKey || e.metaKey || !t.matches || !t.matches('input:not([type=checkbox]), select')) return;
            e.preventDefault();
            var l = Array.prototype.filter.call(f.querySelectorAll('input:not([type=hidden]):not([type=checkbox]), select'), function (x) { return !x.disabled && !x.readOnly && !x.closest('[hidden]'); });
            var i = l.indexOf(t), s = l[i + 1] || f.querySelector('[data-kf-kaydet]');
            if (s) { s.focus(); if (s.select) { try { s.select(); } catch (x) { /* tarih kutusu */ } } }
        });
        f.addEventListener('submit', function (e) { e.preventDefault(); kaydet(f); });
        var eks = f.querySelector('.kf-eksik');
        eks.addEventListener('click', function (e) {
            var b = e.target.closest('[data-eksik]');
            if (!b) return;
            eks.hidden = true;
            if (b.getAttribute('data-eksik') === 'kaydet') { f.elements.eksiye_izin.value = '1'; kaydet(f); } else f.elements.tutar.focus();
        });
        guncelle();
        ilkHal = formHali();
        if (!eskiId && window.innerWidth > 767) { var ilk = kasa.tagName === 'SELECT' ? kasa : (f.elements.cari_ara && !f.elements.cari_ara.disabled ? f.elements.cari_ara : (f.elements.hedef_kasa_id || f.elements.tutar)); setTimeout(function () { ilk.focus(); }, 30); }
    }
    function kaydet(f) {
        var btn = f.querySelector('[data-kf-kaydet]');
        if (!btn || btn.disabled) return;
        if (f.elements.cari_ara && !f.elements.cari_ara.disabled && !f.elements.cari_id.value) f.elements.cari_ara.dispatchEvent(new Event('change', { bubbles: true }));
        var he = f.querySelector('.kf-form-hata');
        he.hidden = true;
        f.querySelectorAll('.kf-hatali').forEach(function (x) { x.classList.remove('kf-hatali'); });
        btn.disabled = true;
        gonder(new FormData(f)).then(function (j) {
            btn.disabled = false;
            f.elements.eksiye_izin.value = '0';
            if (j.ok) { if (j.uyari) window.alert(j.uyari); ilkHal = formHali(); yenile(f.elements.tarih.value); return; }
            if (j.kod === 'yetersiz_bakiye') {
                var eks = f.querySelector('.kf-eksik');
                eks.querySelector('[data-eksik-metin]').textContent = j.hata || 'Bu çıkış kasayı eksiye düşürecek.';
                eks.hidden = false; eks.querySelector('[data-eksik="duzelt"]').focus();
                return;
            }
            var al = j.alanlar || {}, ilk = null, msg = [];
            Object.keys(al).forEach(function (a) {
                var ad = a === 'cari_id' ? 'cari_ara' : a, x = null;
                f.querySelectorAll('[name="' + ad + '"]').forEach(function (i) { if (!i.disabled && i.type !== 'hidden') x = i; });
                msg.push(String(al[a]));
                if (x) { x.classList.add('kf-hatali'); ilk = ilk || x; }
            });
            he.textContent = msg.length ? msg.join(' ') : (j.hata || 'Kaydedilemedi.');
            he.hidden = false;
            if (ilk) ilk.focus(); else if (he.scrollIntoView) he.scrollIntoView({ block: 'nearest' });
        });
    }
    function ekstreBagla(f) {
        f.addEventListener('submit', function (e) { e.preventDefault(); pencereAc({ tur: 'ekstre', kasa: f.elements.kasa.value, bas: f.elements.bas.value, bit: f.elements.bit.value }, 'Kasa Ekstresi'); });
        var t = el('kfEkstreTablo');
        if (t) t.addEventListener('click', function (e) {
            var tr = e.target.closest('tr[data-aciklama]');
            if (!tr) return;
            t.querySelectorAll('.kf-row-selected').forEach(function (x) { x.classList.remove('kf-row-selected'); });
            tr.classList.add('kf-row-selected');
            govde.querySelector('[data-ek-aciklama]').textContent = tr.getAttribute('data-aciklama');
            govde.querySelector('[data-ek-sube]').textContent = tr.getAttribute('data-sube');
        });
    }

    // ── Kısayollar ──
    document.addEventListener('keydown', function (e) {
        if (e.defaultPrevented || dialogAcikMi()) return;
        var hk = el('hkModal');
        if (hk && !hk.hidden) return;
        if (e.key === 'Escape') {
            if (!baglam.hidden) { e.preventDefault(); baglamKapat(); return; }
            if (pencereAcikMi()) { e.preventDefault(); pencereKapat(false); return; }
        }
        if (pencereAcikMi()) {
            if ((e.key === 'F9' && !e.repeat) || ((e.ctrlKey || e.metaKey) && (e.key === 's' || e.key === 'S' || e.key === 'Enter'))) { var f = el('kfForm'); if (f) { e.preventDefault(); kaydet(f); } }
            else if (e.key === 'F3' && !e.repeat && govde.querySelector('[data-kf="sil"]')) { e.preventDefault(); silAc(); }
            return;
        }
        if (e.ctrlKey || e.metaKey || e.altKey) return;
        if (e.key === 'F2' && !e.repeat) { e.preventDefault(); islem('ekle'); return; }
        if (e.key === 'F3' && !e.repeat) { e.preventDefault(); islem('sil'); return; }
        var a = document.activeElement, tag = (a && a.tagName) || '';
        if (tag === 'INPUT' || tag === 'SELECT' || tag === 'TEXTAREA') return;
        if (e.key === 'F4') { e.preventDefault(); islem('duzelt'); return; }
        if ((e.key === 'Enter' || e.key === ' ') && (tag === 'BUTTON' || tag === 'A')) return;   // odaktaki düğme kendi işini yapar
        var rows = satirlar(), tr = seciliSatir(), idx = rows.indexOf(tr), git = { ArrowDown: 1, ArrowUp: -1, PageDown: 15, PageUp: -15 }[e.key];
        if (git && rows.length) { e.preventDefault(); sec(rows[Math.max(0, Math.min(rows.length - 1, idx + git))], seciliKolon, true); }
        else if ((e.key === 'ArrowRight' || e.key === 'ArrowLeft') && tr) {
            var cs = gorunurHucreler(tr), ci = cs.indexOf(tr.querySelector('td.kf-cell-selected')), n = cs[Math.max(0, Math.min(cs.length - 1, ci + (e.key === 'ArrowRight' ? 1 : -1)))];
            if (n) { e.preventDefault(); sec(tr, n.getAttribute('data-col'), true); }
        }
        else if (e.key === ' ' && !e.repeat) { e.preventDefault(); bulAc(); }
        else if (e.key === 'Enter' && tr) { e.preventDefault(); islem('duzelt'); }
    });

    // ── Kendiliğinden yenileme (SEBO eşitlemesi açıkken): pencere, menü ya da süzgeç kutusu kullanılırken beklenir ──
    if (page.hasAttribute('data-canli')) {
        var iz = '';
        setInterval(function () {
            if (document.hidden || pencereAcikMi() || dialogAcikMi() || !baglam.hidden || filtreForm.contains(document.activeElement)) return;
            var u = new URL(location.href);
            u.searchParams.set('parca', 'canli'); u.searchParams.set('iz', iz); u.searchParams.set('kasa', kasaId()); u.searchParams.set('bas', el('kfBas').value);
            fetch(u.pathname + u.search, { credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } }).then(function (r) {
                if (r.status !== 200) return null;
                var yeniIz = r.headers.get('X-Canli-Iz') || '', ilk = iz === '';
                return r.text().then(function (h) {
                    iz = yeniIz;
                    if (ilk || pencereAcikMi() || dialogAcikMi()) return;
                    var id = satirId(seciliSatir()), d = document.createElement('div');
                    d.innerHTML = h;
                    var yg = d.querySelector('tbody'), yb = d.querySelector('[data-bekleyen]');
                    if (yg) tbody.innerHTML = yg.innerHTML;
                    if (yb) el('kfBekleyen').innerHTML = yb.innerHTML;
                    tablo.querySelectorAll('colgroup col[data-col]').forEach(function (c) { if (c.hidden) tbody.querySelectorAll('td[data-col="' + c.getAttribute('data-col') + '"]').forEach(function (x) { x.hidden = true; }); else tbody.querySelectorAll('td[data-col="' + c.getAttribute('data-col') + '"]').forEach(function (x) { x.hidden = false; }); });
                    var k = seciliKolon; sec(tbody.querySelector('tr[data-id="' + id + '"]') || satirlar()[0], k, false);
                    bulUygula();
                });
            }).catch(function () { /* bir sonraki turda yeniden */ });
        }, 5000);
    }

    if (pencereAcikMi()) { var d0 = el('kfDetay'); kutu.setAttribute('data-tur', d0 ? d0.getAttribute('data-tur') : ''); bagla(); }
})();
