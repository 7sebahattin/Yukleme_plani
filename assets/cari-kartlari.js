/* =========================================================
 * assets/cari-kartlari.js — Cari Kayıt Kartları SEBO ikizi (v781)
 * Palet Fişleri liste davranışı + SEBO 8 sekmeli taşınabilir kart penceresi + Enter ilerletme + sağ tık menüsü.
 * ========================================================= */
(function () {
    'use strict';
    var page = document.getElementById('ckPage');
    if (!page) return;

    var csrf      = page.getAttribute('data-csrf') || '';
    var canCreate = page.getAttribute('data-can-create') === '1';
    var canEdit   = page.getAttribute('data-can-edit') === '1';
    var canDel    = page.getAttribute('data-can-delete') === '1';

    var filtreForm = document.getElementById('ckFiltreForm');
    var tipSec     = document.getElementById('ckTipSec');
    var pasifChk   = document.getElementById('ckPasifChk');
    var tablo      = document.getElementById('ckListe');
    var tbody      = document.getElementById('ckListeGovde');
    var altAck     = document.getElementById('ckAltAciklama');
    var altSube    = document.getElementById('ckAltSube');
    var topSayi    = document.getElementById('ckToplamSayi');
    var bulCipler  = document.getElementById('ckBulCipler');

    var pencereOrtu   = document.getElementById('ckPencere');
    var pencereKutu   = pencereOrtu ? pencereOrtu.querySelector('.ck-pencere') : null;
    var pencereBaslik = document.getElementById('ckPencereBaslik');
    var pencereGovde  = document.getElementById('ckPencereGovde');
    var surukleBar    = document.getElementById('ckPencereSurukle');

    var bulDlg   = document.getElementById('ckBulDialog');
    var bulForm  = document.getElementById('ckBulForm');
    var bulKol   = document.getElementById('ckBulKolon');
    var bulMod   = document.getElementById('ckBulMod');
    var bulMetin = document.getElementById('ckBulMetin');

    var sutunDlg   = document.getElementById('ckSutunDialog');
    var sutunListe = document.getElementById('ckSutunListe');
    var baglam     = document.getElementById('ckBaglamMenu');

    var aktifFiltreler = {};   // kolon => { mod, metin }
    var seciliKolon = 'kod';

    function trKucuk(s) {
        return String(s || '').replace(/İ/g, 'i').replace(/I/g, 'ı').toLowerCase().trim();
    }
    // Bul › içerir/başlar: Türkçe harf ve ı/i farkı aranmaz ("cavus" → ÇAVUŞ); "eşit" harfi harfine kalır
    function aramaSade(s) {
        return trKucuk(s).replace(/\u0307/g, '').replace(/ı/g, 'i').replace(/ş/g, 's').replace(/ğ/g, 'g').replace(/ü/g, 'u').replace(/ö/g, 'o').replace(/ç/g, 'c');
    }
    function satirlar() {
        return Array.prototype.filter.call(tbody.querySelectorAll('tr[data-id]'), function (tr) { return !tr.hidden; });
    }
    function seciliSatir() {
        return tbody.querySelector('tr.ck-row-selected:not([hidden])') || satirlar()[0] || null;
    }
    function gorunurHucreler(tr) {
        return Array.prototype.filter.call(tr.querySelectorAll('td[data-col]'), function (td) { return !td.hidden; });
    }
    function pencereAcikMi() { return !!(pencereOrtu && !pencereOrtu.hidden); }
    function baskaModalAcikMi() {
        var hm = document.getElementById('crModalHareket');
        var im = document.getElementById('crModalIptal');
        if (hm && !hm.hidden) return true;
        if (im && !im.hidden) return true;
        if (bulDlg && bulDlg.open) return true;
        if (sutunDlg && sutunDlg.open) return true;
        return false;
    }

    // ── Üst çubuk otomatik yenileme (Tip / Pasif) ──
    if (tipSec) tipSec.addEventListener('change', function () { filtreForm.submit(); });
    if (pasifChk) pasifChk.addEventListener('change', function () { filtreForm.submit(); });

    // ── Satır & hücre seçimi ──
    function sec(tr, kol, kaydir) {
        if (!tr || !tr.hasAttribute('data-id')) return;
        tbody.querySelectorAll('tr.ck-row-selected').forEach(function (x) {
            x.classList.remove('ck-row-selected');
            x.setAttribute('aria-selected', 'false');
        });
        tbody.querySelectorAll('td.ck-cell-selected').forEach(function (x) { x.classList.remove('ck-cell-selected'); });
        tr.classList.add('ck-row-selected');
        tr.setAttribute('aria-selected', 'true');
        var td = (kol && tr.querySelector('td[data-col="' + kol + '"]:not([hidden])')) || gorunurHucreler(tr)[0];
        if (td) {
            td.classList.add('ck-cell-selected');
            seciliKolon = td.getAttribute('data-col') || 'kod';
        }
        if (altAck) altAck.textContent = tr.getAttribute('data-aciklama') || '';
        if (altSube) altSube.textContent = tr.getAttribute('data-sube') || '';
        if (kaydir && tr.scrollIntoView) tr.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    }

    tbody.addEventListener('click', function (e) {
        baglamKapat();
        var td = e.target.closest('td[data-col]');
        var tr = e.target.closest('tr[data-id]');
        if (!tr) return;
        sec(tr, td ? td.getAttribute('data-col') : seciliKolon, false);
    });
    tbody.addEventListener('dblclick', function (e) {
        var tr = e.target.closest('tr[data-id]');
        if (!tr) return;
        sec(tr, seciliKolon, false);
        pencereAcId(parseInt(tr.getAttribute('data-id') || '0', 10));
    });

    // ── Sağ tık bağlam menüsü ──
    function baglamKapat() { if (baglam) baglam.hidden = true; }
    tbody.addEventListener('contextmenu', function (e) {
        var tr = e.target.closest('tr[data-id]');
        if (!tr || !baglam) return;
        e.preventDefault();
        var td = e.target.closest('td[data-col]');
        sec(tr, td ? td.getAttribute('data-col') : seciliKolon, false);
        var aktif = tr.getAttribute('data-aktif') === '1';
        var btnDur = document.getElementById('ckCtxDurum');
        if (btnDur) btnDur.textContent = aktif ? '⏸ Pasifleştir' : '▶ Aktifleştir';
        baglam.hidden = false;
        var w = baglam.offsetWidth || 200, h = baglam.offsetHeight || 280;
        var x = Math.min(e.clientX, window.innerWidth - w - 8);
        var y = Math.min(e.clientY, window.innerHeight - h - 8);
        baglam.style.left = Math.max(8, x) + 'px';
        baglam.style.top  = Math.max(8, y) + 'px';
    });
    document.addEventListener('click', function (e) {
        if (baglam && !baglam.hidden && !e.target.closest('#ckBaglamMenu')) baglamKapat();
    });

    function hareketModalAc(tur, cariId) {
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.hidden = true;
        btn.setAttribute('data-cr-modal', 'hareket');
        btn.setAttribute('data-tur', tur || 'tahsilat');
        if (cariId) btn.setAttribute('data-cari', String(cariId));
        page.appendChild(btn);
        btn.click();
        btn.remove();
    }

    function cariPost(fd, okFn) {
        fd.set('csrf', csrf);
        fetch('cari_kaydet.php', {
            method: 'POST',
            headers: { 'X-Requested-With': 'fetch', 'Accept': 'application/json' },
            body: fd
        }).then(function (r) { return r.json().catch(function () { return { ok: false, hata: 'Sunucu yanıtı okunamadı.' }; }); })
          .then(function (j) {
              if (!j.ok) { alert(j.hata || 'İşlem yapılamadı.'); return; }
              if (okFn) okFn(j);
              else location.reload();
          }).catch(function () { alert('Bağlantı hatası.'); });
    }

    function kartSilBaslat(id, unvan) {
        if (!canDel || !id) return;
        if (!window.confirm('"' + (unvan || ('#' + id)) + '" cari kartı kalıcı olarak silinecek. Emin misiniz?')) return;
        var fd = new URLSearchParams();
        fd.set('islem', 'kart_sil');
        fd.set('id', String(id));
        fd.set('geri', 'cari_kartlari.php');
        cariPost(fd, function () { location.href = 'cari_kartlari.php'; });
    }

    if (baglam) {
        baglam.addEventListener('click', function (e) {
            var btn = e.target.closest('button[data-ck-act]');
            if (!btn) return;
            baglamKapat();
            var tr = seciliSatir();
            if (!tr) return;
            var id = parseInt(tr.getAttribute('data-id') || '0', 10);
            var unvan = tr.getAttribute('data-unvan') || '';
            var aktif = tr.getAttribute('data-aktif') === '1';
            var act = btn.getAttribute('data-ck-act');
            if (act === 'ac') pencereAcId(id);
            else if (act === 'cogalt') pencereAcUrl('cari_kartlari.php?parca=detay&kopya=' + id, 'Cari Kayıt Kartı — Çoğalt', 'cari_kartlari.php?kopya=' + id);
            else if (act === 'ekstre') pencereAcId(id, 'ek');
            else if (act === 'ekstre_yazdir') window.open('cari_ekstre.php?id=' + id + '&bicim=yazdir', '_blank', 'noopener');
            else if (act === 'ekstre_xlsx') location.href = 'cari_ekstre.php?id=' + id + '&bicim=xlsx';
            else if (act === 'durum') {
                var fd = new URLSearchParams();
                fd.set('islem', 'kart_durum'); fd.set('id', String(id)); fd.set('aktif', aktif ? '0' : '1');
                cariPost(fd);
            } else if (act === 'sil') kartSilBaslat(id, unvan);
            else if (['tahsilat', 'odeme', 'borc_dekont', 'alacak_dekont', 'virman', 'acilis'].indexOf(act) >= 0) {
                if (!aktif) { alert('Pasif cariye yeni hareket girilemez.'); return; }
                hareketModalAc(act, id);
            }
        });
    }

    // ── Üst araç çubuğu düğmeleri ──
    var btnDuzelt = document.getElementById('ckBtnDuzelt');
    var btnBul    = document.getElementById('ckBtnBul');
    var btnSil    = document.getElementById('ckBtnSil');
    var btnCogalt = document.getElementById('ckBtnCogalt');
    var btnEkle   = document.getElementById('ckBtnEkle');

    if (btnDuzelt) btnDuzelt.addEventListener('click', function () {
        var tr = seciliSatir(); if (tr) pencereAcId(parseInt(tr.getAttribute('data-id') || '0', 10));
    });
    if (btnBul) btnBul.addEventListener('click', function () { bulAc(); });
    if (btnSil) btnSil.addEventListener('click', function () {
        var tr = seciliSatir(); if (tr) kartSilBaslat(parseInt(tr.getAttribute('data-id') || '0', 10), tr.getAttribute('data-unvan') || '');
    });
    if (btnCogalt) btnCogalt.addEventListener('click', function () {
        var tr = seciliSatir(); if (!tr) return;
        var id = parseInt(tr.getAttribute('data-id') || '0', 10);
        pencereAcUrl('cari_kartlari.php?parca=detay&kopya=' + id, 'Cari Kayıt Kartı — Çoğalt', 'cari_kartlari.php?kopya=' + id);
    });
    if (btnEkle) btnEkle.addEventListener('click', function () {
        if (canCreate) pencereAcUrl('cari_kartlari.php?parca=detay&yeni=1', 'Cari Kayıt Kartı — Yeni', 'cari_kartlari.php?yeni=1');
    });

    // ── Bul (sütun süzgeci) ──
    function bulUygula() {
        var gorunen = 0;
        tbody.querySelectorAll('tr[data-id]').forEach(function (tr) {
            var ok = true;
            Object.keys(aktifFiltreler).forEach(function (k) {
                if (!ok) return;
                var f = aktifFiltreler[k];
                var td = tr.querySelector('td[data-col="' + k + '"]');
                var sade = f.mod === 'esit' ? trKucuk : aramaSade;
                var v = sade(td ? td.getAttribute('data-val') : '');
                var q = sade(f.metin);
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
                chip.className = 'ck-filtre-chip';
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
    var btnBulKapat = document.getElementById('ckBulKapat');
    var btnBulTemiz = document.getElementById('ckBulTemizle');
    if (btnBulKapat) btnBulKapat.addEventListener('click', function () { bulDlg.close(); });
    if (btnBulTemiz) btnBulTemiz.addEventListener('click', function () { aktifFiltreler = {}; bulUygula(); bulDlg.close(); });

    // ── Sütun görünürlüğü & genişlik kaydı (localStorage: kullanıcı genişliği değiştirirse hatırlanır) ──
    var TERCIH_ANAHTAR = 'cari_kartlari_tablo_v1';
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
        if (e.target.classList.contains('ck-rs')) return;
        if (sutunDlg && !sutunDlg.open) sutunDlg.showModal();
    });
    var btnSutKapat = document.getElementById('ckSutunKapat');
    var btnSutUyg   = document.getElementById('ckSutunUygula');
    var btnSutSifir = document.getElementById('ckSutunSifirla');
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
        sutunListe.querySelectorAll('input[type="checkbox"]').forEach(function (cb) { cb.checked = true; });
        tablo.querySelectorAll('[data-col]').forEach(function (el) { el.hidden = false; });
        tablo.querySelectorAll('colgroup col[data-col]').forEach(function (c) {
            var dw = parseInt(c.getAttribute('data-def-w') || '0', 10);
            if (dw > 0) c.style.width = dw + 'px';
        });
        try { if (window.localStorage) window.localStorage.removeItem(TERCIH_ANAHTAR); } catch (x) {}
        sutunDlg.close();
    });

    // Sütun genişlik sürükleme (18px - 600px arası)
    tablo.querySelector('thead').addEventListener('mousedown', function (e) {
        var rs = e.target.closest('.ck-rs');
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

    // ── Kart Penceresi: açma, kapatma, sürükleme, büyütme ──
    function pencereGoster(baslik, html, pushUrl) {
        if (!pencereOrtu || !pencereGovde) return;
        if (pencereBaslik) pencereBaslik.textContent = baslik || 'Cari Kayıt Kartı';
        pencereGovde.innerHTML = html;
        pencereOrtu.hidden = false;
        if (pencereKutu) { pencereKutu.style.transform = ''; pencereKutu.classList.remove('is-max'); }
        if (pushUrl && history.replaceState) {
            try { history.replaceState({ ck: true }, '', pushUrl); } catch (x) {}
        }
        pencereBagla();
    }
    function pencereKapat() {
        if (!pencereOrtu) return;
        pencereOrtu.hidden = true;
        if (pencereGovde) pencereGovde.innerHTML = '';
        if (history.replaceState) {
            var u = new URL(location.href);
            u.searchParams.delete('id'); u.searchParams.delete('yeni'); u.searchParams.delete('kopya'); u.searchParams.delete('sekme');
            try { history.replaceState({}, '', u.pathname + (u.search || '')); } catch (x) {}
        }
    }
    function pencereAcUrl(url, baslik, gorUrl) {
        pencereGoster(baslik, '<p class="ck-bos-not">Yükleniyor…</p>', gorUrl);
        fetch(url, { headers: { 'X-Requested-With': 'fetch' } })
            .then(function (r) { return r.text(); })
            .then(function (html) { pencereGoster(baslik, html, gorUrl); })
            .catch(function () { pencereGovde.innerHTML = '<div class="flash flash-error">Kart yüklenemedi.</div>'; });
    }
    function pencereAcId(id, sekme) {
        if (!id) return;
        var tr = tbody.querySelector('tr[data-id="' + id + '"]');
        var baslik = tr ? ('Cari Kayıt Kartı — ' + (tr.getAttribute('data-kod') || '') + ' · ' + (tr.getAttribute('data-unvan') || '')) : 'Cari Kayıt Kartı';
        var s = sekme ? ('&sekme=' + encodeURIComponent(sekme)) : '';
        pencereAcUrl('cari_kartlari.php?parca=detay&id=' + id + s, baslik, 'cari_kartlari.php?id=' + id + s);
    }

    if (pencereOrtu) {
        pencereOrtu.addEventListener('click', function (e) {
            if (e.target.closest('[data-pencere="kapat"]')) { pencereKapat(); return; }
            if (e.target.closest('[data-pencere="buyut"]') && pencereKutu) {
                pencereKutu.classList.toggle('is-max');
                if (pencereKutu.classList.contains('is-max')) pencereKutu.style.transform = '';
            }
        });
    }

    // Pencere sürükleme (başlıktan tutup taşıma)
    if (surukleBar && pencereKutu) {
        var dx = 0, dy = 0;
        surukleBar.addEventListener('mousedown', function (e) {
            if (e.target.closest('button') || pencereKutu.classList.contains('is-max') || window.innerWidth <= 767) return;
            e.preventDefault();
            var sx = e.clientX, sy = e.clientY, ox = dx, oy = dy;
            function mm(ev) {
                dx = ox + (ev.clientX - sx);
                dy = oy + (ev.clientY - sy);
                pencereKutu.style.transform = 'translate(' + dx + 'px,' + dy + 'px)';
            }
            function mu() { document.removeEventListener('mousemove', mm); document.removeEventListener('mouseup', mu); }
            document.addEventListener('mousemove', mm);
            document.addEventListener('mouseup', mu);
        });
    }

    // ── Kart Penceresi içi etkileşimler (8 sekme, Enter ilerletme, Bahçe/Sera, Özel Gruplar, Kaydet) ──
    function pencereBagla() {
        var detay = document.getElementById('ckDetay');
        var fm = document.getElementById('ckKartForm');
        if (!detay || !fm) return;
        var cardId = parseInt(detay.getAttribute('data-id') || '0', 10);

        // 1) Sekme geçişi + HKS tembel yükleme + Ek Bilgiler dış paneli (Ekstre/Bakiyeler)
        var hksYuklendi = false;
        var ekDis = document.getElementById('ckPanelEkDis');
        function sekmeAc(ad, odakla) {
            var btn = fm.querySelector('.ck-sekme-btn[data-ck-tab="' + ad + '"]');
            if (!btn || btn.disabled) return;
            fm.querySelectorAll('.ck-sekme-btn').forEach(function (b) { b.setAttribute('aria-selected', b === btn ? 'true' : 'false'); });
            fm.querySelectorAll('.ck-tab-panel').forEach(function (p) { p.hidden = p.getAttribute('data-ck-panel') !== ad; });
            if (odakla) btn.focus();
            if (ekDis) {
                ekDis.hidden = (ad !== 'ek');
                var ep = ekDis.querySelector('#crPanelEkstre');
                if (ep) ep.hidden = (ad !== 'ek');
            }
            var crHks = document.getElementById('crPanelHks');
            if (crHks) crHks.hidden = (ad !== 'hks');
            if (cardId > 0 && window.history && history.replaceState) {
                try {
                    var u = new URL(location.href);
                    if (u.searchParams.has('id')) {
                        if (ad === 'genel') u.searchParams.delete('sekme');
                        else u.searchParams.set('sekme', ad);
                        history.replaceState(null, '', u.pathname + u.search);
                    }
                } catch (x) {}
            }
            if (ad === 'hks' && cardId > 0 && !hksYuklendi && crHks && crHks.hasAttribute('data-cr-hks-yukle')) {
                hksYuklendi = true;
                var hksP = document.getElementById('ckPanelHks');
                if (hksP) {
                    fetch('cari_kartlari.php?parca=hks&id=' + cardId, { headers: { 'X-Requested-With': 'fetch' } })
                        .then(function (r) { if (!r.ok) throw new Error('http' + r.status); return r.text(); })
                        .then(function (h) { hksP.innerHTML = h; })
                        .catch(function () {
                            // Yer tutucu (data-cr-hks-yukle) durur: sekmeye yeniden basınca tekrar denenir
                            hksYuklendi = false;
                            var nt = crHks.querySelector('.cari-hks-bekle');
                            if (nt) { nt.textContent = 'HKS bildirimleri yüklenemedi. Yeniden denemek için sekmeye tekrar basın.'; nt.setAttribute('role', 'alert'); }
                        });
                }
            }
        }
        var sekmeDugmeler = Array.prototype.slice.call(fm.querySelectorAll('.ck-sekme-btn'));
        sekmeDugmeler.forEach(function (b) {
            b.addEventListener('click', function () { sekmeAc(b.getAttribute('data-ck-tab')); });
            b.addEventListener('keydown', function (e) {
                if (e.key !== 'ArrowRight' && e.key !== 'ArrowLeft') return;
                var aciklar = sekmeDugmeler.filter(function (x) { return !x.disabled && !x.hidden; });   // gizli sekme odak alamaz → klavye takılırdı
                var i = aciklar.indexOf(b);
                if (i < 0) return;
                e.preventDefault();
                var hedef = aciklar[(i + (e.key === 'ArrowRight' ? 1 : -1) + aciklar.length) % aciklar.length];
                sekmeAc(hedef.getAttribute('data-ck-tab'), true);
            });
        });

        // 2) Cari Tipi değişince Müşteri / Üretici sekmelerini aç/kapa + yeni kartta SEBO ön ekli kodu güncelle
        var tipEl = document.getElementById('ckFormTip');
        function tipSekmeGuncelle() {
            if (!tipEl) return;
            var t = tipEl.value;
            var mDolu = detay.getAttribute('data-musteri-dolu') === '1';
            var uDolu = detay.getAttribute('data-uretici-dolu') === '1';
            var mAcik = (t !== 'mustahsil') || mDolu;
            var uAcik = (t !== 'musteri') || uDolu;
            var bM = fm.querySelector('.ck-sekme-btn[data-ck-tab="musteri"]');
            var bU = fm.querySelector('.ck-sekme-btn[data-ck-tab="uretici"]');
            if (bM) bM.disabled = !mAcik;
            if (bU) bU.disabled = !uAcik;
            if (bM && bM.disabled && bM.getAttribute('aria-selected') === 'true') sekmeAc('genel');
            if (bU && bU.disabled && bU.getAttribute('aria-selected') === 'true') sekmeAc('genel');
            var dg = fm.querySelector('[data-ck-dogum-sar]');
            if (dg) dg.hidden = (t !== 'mustahsil');
            if (cardId === 0) {
                var kodEl = document.getElementById('ckKod');
                var rawMap = tipEl.getAttribute('data-ck-kodlar');
                if (kodEl && rawMap) {
                    try {
                        var kodMap = JSON.parse(rawMap);
                        if (kodMap && kodMap[t]) kodEl.value = kodMap[t];
                    } catch (x) {}
                }
            }
        }
        if (tipEl) tipEl.addEventListener('change', tipSekmeGuncelle);

        // 2b) İl / İlçe / Belde kademeli açılır listeleri (SEBO HKS kataloğu; listede olmayan eski metin korunur)
        var ilSel = document.getElementById('ckIl');
        var ilceSel = document.getElementById('ckIlce');
        var beldeSel = document.getElementById('ckBelde');
        if (ilSel && ilSel.tagName === 'SELECT') {
            var hidIl = fm.querySelector('input[name="sebo_il_id"]');
            var hidIlce = fm.querySelector('input[name="sebo_ilce_id"]');
            var hidBelde = fm.querySelector('input[name="sebo_belde_id"]');

            function yerDoldur(sel, liste, secMetin, secId) {
                if (!sel) return null;
                var hedef = trKucuk(secMetin);
                var hedefId = secId ? String(secId) : '';
                var eslesenId = null;
                var eslesenVar = false;
                var frag = document.createDocumentFragment();
                var bos = document.createElement('option');
                bos.value = '';
                frag.appendChild(bos);
                (liste || []).forEach(function (og) {
                    var idStr = String(og[0]), ad = String(og[1]);
                    var opt = document.createElement('option');
                    opt.value = ad;
                    opt.textContent = ad;
                    opt.setAttribute('data-yer-id', idStr);
                    if (!eslesenVar && ((hedef !== '' && trKucuk(ad) === hedef) || (hedef === '' && hedefId !== '' && idStr === hedefId))) {
                        opt.selected = true;
                        eslesenVar = true;
                        eslesenId = idStr;
                    }
                    frag.appendChild(opt);
                });
                // Listede olmayan eski metin varsa ASLA silme, seçili olarak koru
                if (!eslesenVar && secMetin && String(secMetin).trim() !== '') {
                    var eskiOpt = document.createElement('option');
                    eskiOpt.value = String(secMetin);
                    eskiOpt.textContent = String(secMetin);
                    eskiOpt.selected = true;
                    frag.insertBefore(eskiOpt, bos.nextSibling);
                }
                sel.innerHTML = '';
                sel.appendChild(frag);
                return eslesenId;
            }
            function seciliYerId(sel) {
                if (!sel || sel.selectedIndex < 0) return '';
                var opt = sel.options[sel.selectedIndex];
                return (opt && opt.getAttribute('data-yer-id')) || '';
            }
            function yerBagla(kat) {
                if (!kat || !Array.isArray(kat.iller)) return;
                var basIl = ilSel.getAttribute('data-secili') || ilSel.value || '';
                var basIlId = ilSel.getAttribute('data-secili-id') || '';
                var ilId = yerDoldur(ilSel, kat.iller, basIl, basIlId);

                var basIlce = ilceSel ? (ilceSel.getAttribute('data-secili') || ilceSel.value || '') : '';
                var basIlceId = ilceSel ? (ilceSel.getAttribute('data-secili-id') || '') : '';
                var ilceList = (ilId && kat.ilceler && kat.ilceler[ilId]) ? kat.ilceler[ilId] : [];
                var ilceId = ilceSel ? yerDoldur(ilceSel, ilceList, basIlce, basIlceId) : null;

                var basBelde = beldeSel ? (beldeSel.getAttribute('data-secili') || beldeSel.value || '') : '';
                var basBeldeId = beldeSel ? (beldeSel.getAttribute('data-secili-id') || '') : '';
                var beldeList = (ilceId && kat.beldeler && kat.beldeler[ilceId]) ? kat.beldeler[ilceId] : [];
                if (beldeSel) yerDoldur(beldeSel, beldeList, basBelde, basBeldeId);

                ilSel.addEventListener('change', function () {
                    var nid = seciliYerId(ilSel);
                    if (hidIl) hidIl.value = nid;
                    if (hidIlce) hidIlce.value = '';
                    if (hidBelde) hidBelde.value = '';
                    if (ilceSel) yerDoldur(ilceSel, (nid && kat.ilceler && kat.ilceler[nid]) ? kat.ilceler[nid] : [], '', '');
                    if (beldeSel) yerDoldur(beldeSel, [], '', '');
                });
                if (ilceSel) {
                    ilceSel.addEventListener('change', function () {
                        var cid = seciliYerId(ilceSel);
                        if (hidIlce) hidIlce.value = cid;
                        if (hidBelde) hidBelde.value = '';
                        if (beldeSel) yerDoldur(beldeSel, (cid && kat.beldeler && kat.beldeler[cid]) ? kat.beldeler[cid] : [], '', '');
                    });
                }
                if (beldeSel) {
                    beldeSel.addEventListener('change', function () {
                        if (hidBelde) hidBelde.value = seciliYerId(beldeSel);
                    });
                }
            }
            if (window._ckYerKatalog) {
                yerBagla(window._ckYerKatalog);
            } else {
                if (!window._ckYerPromise) {
                    window._ckYerPromise = fetch('assets/tr-il-ilce-belde.json', { cache: 'force-cache' })
                        .then(function (r) { return r.ok ? r.json() : null; })
                        .then(function (d) { window._ckYerKatalog = d; return d; })
                        .catch(function () { return null; });
                }
                window._ckYerPromise.then(function (d) { if (d && document.getElementById('ckIl') === ilSel) yerBagla(d); });
            }
        }

        // 3) Ortak alanların çift yönlü senkronu (Müşteri ↔ Üretici: iskonto, kesinti, vergi_tipi, vade)
        fm.addEventListener('input', function (e) {
            var es = e.target.getAttribute && e.target.getAttribute('data-ck-es');
            if (!es) return;
            fm.querySelectorAll('[data-ck-es="' + es + '"]').forEach(function (x) {
                if (x !== e.target) x.value = e.target.value;
            });
        });
        fm.addEventListener('change', function (e) {
            var es = e.target.getAttribute && e.target.getAttribute('data-ck-es');
            if (!es) return;
            fm.querySelectorAll('[data-ck-es="' + es + '"]').forEach(function (x) {
                if (x !== e.target) x.value = e.target.value;
            });
        });

        // 4) Bahçe / Sera Tanımları aç/kapa, satır ekle, satır sil
        var bsPanel = document.getElementById('ckBahcePanel');
        var bsGovde = document.getElementById('ckBahceGovde');
        var bsSay   = document.getElementById('ckBahceSay');
        function bsSayGuncelle() { if (bsSay && bsGovde) bsSay.textContent = String(bsGovde.querySelectorAll('tr').length); }
        fm.addEventListener('click', function (e) {
            if (e.target.closest('[data-ck-bahce-ac]') && bsPanel) { bsPanel.hidden = !bsPanel.hidden; return; }
            if (e.target.closest('[data-ck-bahce-ekle]') && bsGovde) {
                var tr = document.createElement('tr');
                tr.innerHTML = '<td><input type="hidden" name="bs_sebo_ref[]" value=""><input type="text" name="bs_adi[]" class="ck-girdi"></td>'
                    + '<td><input type="text" name="bs_aciklama[]" class="ck-girdi"></td>'
                    + '<td><input type="text" name="bs_adet[]" class="ck-girdi ck-sayi" inputmode="numeric"></td>'
                    + '<td><input type="text" name="bs_kilo[]" class="ck-girdi ck-sayi" inputmode="decimal"></td>'
                    + '<td><input type="text" name="bs_fiyat[]" class="ck-girdi ck-sayi" inputmode="decimal"></td>'
                    + '<td><input type="text" name="bs_tutar[]" class="ck-girdi ck-sayi" inputmode="decimal"></td>'
                    + '<td><input type="date" name="bs_tarih[]" class="ck-girdi"></td>'
                    + '<td><button type="button" class="ck-satir-sil" data-ck-bahce-sil title="Satırı sil">✕</button></td>';
                bsGovde.appendChild(tr);
                bsSayGuncelle();
                var inp = tr.querySelector('input[name="bs_adi[]"]'); if (inp) inp.focus();
                return;
            }
            if (e.target.closest('[data-ck-bahce-sil]')) {
                var r = e.target.closest('tr'); if (r) r.remove();
                bsSayGuncelle();
                return;
            }
            if (e.target.closest('[data-ck-og-tanim-ac]')) {
                var ekKutu = document.getElementById('ckOgEkleKutu');
                if (ekKutu) { ekKutu.hidden = !ekKutu.hidden; if (!ekKutu.hidden) { var gi = document.getElementById('ckOgYeniAd'); if (gi) gi.focus(); } }
                return;
            }
            if (e.target.closest('[data-ck-og-ekle-kaydet]')) {
                var adInp = document.getElementById('ckOgYeniAd');
                var ad = (adInp && adInp.value || '').trim();
                if (!ad) return;
                var fd = new URLSearchParams();
                fd.set('islem', 'tanim_kaydet'); fd.set('tur', 'ozel_grup'); fd.set('ad', ad); fd.set('sira', '10');
                cariPost(fd, function () {
                    var buyuk = ad.toLocaleUpperCase('tr-TR');
                    fm.querySelectorAll('[data-ck-og-liste]').forEach(function (l) {
                        var bos = l.querySelector('.ck-bos-not'); if (bos) bos.remove();
                        var lbl = document.createElement('label');
                        lbl.className = 'ck-og-satir';
                        lbl.innerHTML = '<input type="checkbox"><span></span>';
                        lbl.querySelector('input').value = buyuk;
                        lbl.querySelector('span').textContent = buyuk;
                        l.appendChild(lbl);
                    });
                    if (adInp) adInp.value = '';
                });
                return;
            }
        });
        detay.addEventListener('click', function (e) {
            var silBtn = e.target.closest('[data-ck-kart-sil]');
            if (silBtn) {
                var u = (document.getElementById('ckUnvan') || {}).value || '';
                kartSilBaslat(parseInt(silBtn.getAttribute('data-ck-kart-sil') || '0', 10), u);
            }
        });

        // 5) Özel Gruplar checkbox → gizli textarea senkronu
        function ogSenkron() {
            [1, 2].forEach(function (no) {
                var l = fm.querySelector('[data-ck-og-liste="' + no + '"]');
                var ta = document.getElementById('ckOg' + no + 'Val');
                if (!l || !ta) return;
                var arr = [];
                l.querySelectorAll('input[type="checkbox"]:checked').forEach(function (c) { arr.push(c.value); });
                ta.value = arr.join('\n');
            });
        }
        fm.addEventListener('change', function (e) {
            if (e.target.closest && e.target.closest('[data-ck-og-liste]')) ogSenkron();
        });

        // 6) Enter tuşu: sonraki açık kutuya geçer, ASLA formu kaydetmez! (Kaydetme yalnız F9 / Ctrl+S / Kaydet düğmesi)
        function odaklanabilir() {
            return Array.prototype.filter.call(
                fm.querySelectorAll('input:not([type=hidden]):not([type=submit]):not([type=button]):not([type=checkbox]):not([type=radio]), select'),
                function (el) {
                    return !el.disabled && !el.readOnly && (!el.closest || !el.closest('[hidden]')) && (!el.getClientRects || el.getClientRects().length > 0);
                }
            );
        }
        fm.addEventListener('keydown', function (e) {
            var t = e.target;
            if ((e.ctrlKey || e.metaKey) && (e.key === 's' || e.key === 'S')) {
                e.preventDefault(); fm.requestSubmit(); return;
            }
            if (e.key === 'Enter' && !e.shiftKey && !e.altKey && !e.ctrlKey && !e.metaKey && t && t.matches &&
                t.matches('input:not([type=submit]):not([type=button]):not([type=checkbox]):not([type=radio]), select')) {
                e.preventDefault();
                var list = odaklanabilir();
                var idx = list.indexOf(t);
                if (idx >= 0 && idx < list.length - 1) {
                    list[idx + 1].focus();
                    if (list[idx + 1].select && list[idx + 1].tagName === 'INPUT') { try { list[idx + 1].select(); } catch (x) {} }
                }
            }
        });

        // 7) AJAX Kaydet
        fm.addEventListener('submit', function (e) {
            e.preventDefault();
            ogSenkron();
            var hataEl = fm.querySelector('.ck-form-hata');
            if (hataEl) { hataEl.hidden = true; hataEl.textContent = ''; }
            fm.querySelectorAll('.ck-hatali').forEach(function (x) { x.classList.remove('ck-hatali'); });
            var btn = detay.querySelector('[data-ck-kaydet]');
            if (btn) btn.disabled = true;

            var fd = new FormData(fm);
            fetch('cari_kaydet.php', {
                method: 'POST',
                headers: { 'X-Requested-With': 'fetch', 'Accept': 'application/json' },
                body: fd
            }).then(function (r) { return r.json().catch(function () { return { ok: false, hata: 'Sunucu yanıtı okunamadı.' }; }); })
              .then(function (j) {
                  if (btn) btn.disabled = false;
                  if (!j.ok) {
                      if (hataEl) { hataEl.textContent = j.hata || 'Kaydedilemedi.'; hataEl.hidden = false; }
                      if (j.alanlar) {
                          var ilkHata = null;
                          Object.keys(j.alanlar).forEach(function (a) {
                              var sel = a === 'vergi_no' || a === 'tckn' ? '[name="vtck_no"]'
                                  : (a.indexOf('bs_') === 0 ? '[name="' + a + '[]"]' : '[name="' + a + '"]');
                              var el = fm.querySelector(sel);
                              if (el) { el.classList.add('ck-hatali'); if (!ilkHata) ilkHata = el; }
                          });
                          if (ilkHata) {
                              var p = ilkHata.closest('.ck-tab-panel');
                              if (p && p.hidden) sekmeAc(p.getAttribute('data-ck-panel'));
                              if (ilkHata.closest('#ckBahcePanel') && bsPanel) bsPanel.hidden = false;
                              ilkHata.focus();
                          }
                      }
                      return;
                  }
                  if (j.uyari) alert(j.uyari);
                  var hedef = new URL(location.href);
                  hedef.searchParams.delete('id'); hedef.searchParams.delete('yeni'); hedef.searchParams.delete('kopya'); hedef.searchParams.delete('sekme');
                  location.href = hedef.pathname + (hedef.search || '');
              }).catch(function () {
                  if (btn) btn.disabled = false;
                  if (hataEl) { hataEl.textContent = 'Bağlantı hatası.'; hataEl.hidden = false; }
              });
        });

        var uInp = document.getElementById('ckUnvan');
        if (uInp && cardId === 0) setTimeout(function () { uInp.focus(); }, 30);
    }

    // ── Global Klavye Kısayolları (F2, F3, F4, F9, Ctrl+S, Esc, Boşluk, Oklar) ──
    document.addEventListener('keydown', function (e) {
        if (e.defaultPrevented) return;
        if (baskaModalAcikMi()) return;

        if (e.key === 'Escape') {
            if (baglam && !baglam.hidden) { e.preventDefault(); baglamKapat(); return; }
            if (pencereAcikMi()) { e.preventDefault(); pencereKapat(); return; }
        }
        if (((e.key === 'F9' && !e.repeat) || ((e.ctrlKey || e.metaKey) && (e.key === 's' || e.key === 'S'))) && pencereAcikMi()) {
            var fm = document.getElementById('ckKartForm');
            if (fm) { e.preventDefault(); fm.requestSubmit(); }
            return;
        }
        if (pencereAcikMi()) return;

        var tag = (document.activeElement && document.activeElement.tagName) || '';
        if (tag === 'INPUT' || tag === 'SELECT' || tag === 'TEXTAREA') return;

        var rows = satirlar(), tr = seciliSatir(), idx = rows.indexOf(tr);
        if (e.key === 'ArrowDown' && rows.length) { e.preventDefault(); sec(rows[Math.min(rows.length - 1, idx < 0 ? 0 : idx + 1)], seciliKolon, true); }
        else if (e.key === 'ArrowUp' && rows.length) { e.preventDefault(); sec(rows[Math.max(0, idx < 0 ? 0 : idx - 1)], seciliKolon, true); }
        else if ((e.key === 'ArrowRight' || e.key === 'ArrowLeft') && tr) {
            var cs = gorunurHucreler(tr);
            var cur = tr.querySelector('td.ck-cell-selected');
            var ci = cs.indexOf(cur);
            var next = cs[e.key === 'ArrowRight' ? Math.min(cs.length - 1, ci + 1) : Math.max(0, ci - 1)];
            if (next) { e.preventDefault(); sec(tr, next.getAttribute('data-col'), true); }
        }
        else if (e.key === ' ' && !e.repeat) { e.preventDefault(); bulAc(); }
        else if ((e.key === 'Enter' || e.key === 'F4') && tr) { e.preventDefault(); pencereAcId(parseInt(tr.getAttribute('data-id') || '0', 10)); }
        else if (e.key === 'F2' && !e.repeat && canCreate) { e.preventDefault(); pencereAcUrl('cari_kartlari.php?parca=detay&yeni=1', 'Cari Kayıt Kartı — Yeni', 'cari_kartlari.php?yeni=1'); }
        else if (e.key === 'F3' && !e.repeat && tr && canDel) { e.preventDefault(); kartSilBaslat(parseInt(tr.getAttribute('data-id') || '0', 10), tr.getAttribute('data-unvan') || ''); }
    });

    // ── İlk açılışta sunucudan açık gelen pencere varsa etkileşimlerini hemen bağla (kayma/zıplama yok) ──
    if (pencereOrtu && !pencereOrtu.hidden && document.getElementById('ckDetay')) {
        pencereBagla();
    }
})();
