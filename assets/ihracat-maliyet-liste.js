// =========================================================
// assets/ihracat-maliyet-liste.js — İhracat ve Maliyet liste istemcisi (Aşama 2: Palet Fişleri düzeni)
//   Tek tık satırı açar (K6) · Ok tuşları + Enter seçili satırı açar · Boşluk / Bul (sütun seçimli)
//   F2 Yükleme seç penceresini açar · Sütun taşıma / genişlik / gizleme (ihracat_maliyet_tercih.php + localStorage)
//   Yazdır (görünür satırlar + toplamlar) · Canlı yenileme (canli-liste.js ile 5 sn, kartlar dahil)
// =========================================================
(function () {
    'use strict';

    const page = document.getElementById('imPage');
    const wrap = document.getElementById('imWrap');
    const table = document.getElementById('imTable');
    const headRow = document.getElementById('imHead');
    const tbody = document.getElementById('imBody');
    const emptyEl = document.getElementById('imEmpty');
    const countEl = document.getElementById('imCount');
    const altEl = document.getElementById('imAlt');
    const bulSayEl = document.getElementById('imBulSay');
    const statusEl = document.getElementById('imStatus');
    const filtreForm = document.getElementById('imFiltre');
    const filtrelerEl = document.getElementById('imFiltreler');
    const kzNotEl = document.getElementById('imKzNot');
    const bulDialog = document.getElementById('imBulDialog');
    const bulForm = document.getElementById('imBulForm');
    const bulKolon = document.getElementById('imBulKolon');
    const bulMod = document.getElementById('imBulMod');
    const bulMetin = document.getElementById('imBulMetin');
    const sutunDialog = document.getElementById('imSutunDialog');
    const sutunListe = document.getElementById('imSutunListe');
    const suzgecBtn = document.getElementById('imSuzgecBtn');
    const suzgecPanel = document.getElementById('imSuzgecPanel');
    const dovizBtn = document.getElementById('imDovizBtn');
    const dovizPanel = document.getElementById('imDovizPanel');
    const dovizBody = document.getElementById('imDovizBody');

    if (!page || !table || !headRow || !tbody) return;

    const CFG = window.IM_LISTE || {};
    const SEKME = CFG.sekme || page.dataset.sekme || 'faturalar';
    try {
        const rel = 'ihracat_maliyet.php' + (window.location.search || '');
        if (SEKME === 'taslaklar') sessionStorage.setItem('im.son_taslaklar', rel);
        else if (SEKME === 'faturalar') sessionStorage.setItem('im.son_liste', rel);
    } catch (e) {}
    const MALIYET_CAN = Boolean(CFG.maliyetCan);
    const CSRF = page.dataset.csrf || '';
    const LS_KEY = CFG.lsAnahtar || ('asya.ihracat-maliyet.' + SEKME + '.v1');
    const KOLON_META = new Map((CFG.kolonlar || []).map(k => [k.k, k]));
    const VARS_GEN = Object.fromEntries((CFG.kolonlar || []).map(k => [k.k, k.w || 110]));
    const VARS_SIRA = (CFG.kolonlar || []).map(k => k.k);

    let sunucuOzet = CFG.ozet || {};
    let seciliHucre = null;
    let aktifFiltreler = [];
    let durumZaman = null;
    let sunucuZaman = null;
    let faturaAciliyor = false;
    window.addEventListener('pageshow', () => { faturaAciliyor = false; });

    // ── Yardımcılar ──────────────────────────────────────────────────────
    const trNorm = s => String(s || '').replace(/İ/g, 'i').replace(/I/g, 'ı').toLowerCase().trim();
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const fmtKg = v => String(Math.round(Number(v) || 0));
    const fmtPara = v => (Number(v) || 0).toLocaleString('tr-TR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const kzHtml = v => {
        const n = Number(v) || 0;
        const cls = n < 0 ? 'im-eksi' : 'im-arti';
        return '<span class="' + cls + '">' + esc(fmtPara(n)) + '</span>';
    };

    function durumYaz(metin) {
        if (!statusEl) return;
        statusEl.textContent = metin || '';
        clearTimeout(durumZaman);
        if (metin) durumZaman = setTimeout(() => { statusEl.textContent = ''; }, 3500);
    }

    // ── Ekran yüksekliği (sayfa kaymaz, yalnız tablo kayar) ──────────────
    function fitPage() {
        const top = page.getBoundingClientRect().top + window.scrollY;
        if (window.innerWidth < 900) {
            const p = document.createElement('div');
            p.style.cssText = 'position:fixed;left:-9999px;bottom:0;height:0;padding-bottom:calc(var(--bn-h, 0px) + env(safe-area-inset-bottom, 0px))';
            document.body.appendChild(p);
            const bn = parseFloat(getComputedStyle(p).paddingBottom) || 0;
            p.remove();
            page.style.height = Math.max(240, window.innerHeight - top - bn - 10) + 'px';
        } else {
            page.style.height = Math.max(320, window.innerHeight - top - 12) + 'px';
        }
    }
    fitPage();
    window.addEventListener('resize', fitPage);
    window.addEventListener('orientationchange', () => setTimeout(fitPage, 120));

    // ── Sütun tercihleri (sunucu + localStorage yedeği) ──────────────────
    function lsOku() {
        try {
            const raw = localStorage.getItem(LS_KEY);
            return raw ? JSON.parse(raw) : null;
        } catch (e) { return null; }
    }
    function lsYaz(obj) {
        try { localStorage.setItem(LS_KEY, JSON.stringify(obj)); } catch (e) {}
    }

    function tercihBaslat() {
        const srv = CFG.tercih || {};
        const srvDolu = (srv.genislik && Object.keys(srv.genislik).length > 0)
            || (Array.isArray(srv.gizli) && srv.gizli.length > 0)
            || (Array.isArray(srv.sira) && srv.sira.length > 0 && srv.sira.join(',') !== VARS_SIRA.join(','));
        const ls = !srvDolu ? lsOku() : null;
        const src = (ls && typeof ls === 'object') ? ls : srv;
        const gen = Object.assign({}, src.genislik || {});
        const siraHam = Array.isArray(src.sira) ? src.sira.filter(c => KOLON_META.has(c)) : [];
        const sira = [...new Set([...siraHam, ...VARS_SIRA])];
        let gizli = Array.isArray(src.gizli) ? src.gizli.filter(c => KOLON_META.has(c)) : [];
        if (gizli.length >= VARS_SIRA.length) gizli = [];
        return { genislik: gen, sira, gizli };
    }
    const tercih = tercihBaslat();

    function tercihKaydet() {
        const paket = { genislik: tercih.genislik, sira: tercih.sira, gizli: tercih.gizli };
        lsYaz(paket);
        if (!CFG.tercihSunucu || !CFG.tercihUrl || !CSRF) return;
        clearTimeout(sunucuZaman);
        sunucuZaman = setTimeout(() => {
            const fd = new FormData();
            fd.append('csrf', CSRF);
            fd.append('anahtar', CFG.anahtar || '');
            fd.append('deger', JSON.stringify(paket));
            fetch(CFG.tercihUrl, { method: 'POST', body: fd, credentials: 'same-origin' }).catch(() => {});
        }, 220);
    }

    function basliklar() { return Array.from(headRow.children); }
    function gorunurSatirlar() { return Array.from(tbody.children).filter(tr => tr.tagName === 'TR' && !tr.hidden); }

    function gizliUygula() {
        const ilkStil = document.getElementById('imGizliIlk');
        if (ilkStil) ilkStil.remove();
        const gSet = new Set(tercih.gizli);
        basliklar().forEach(th => { th.hidden = gSet.has(th.dataset.col); });
        Array.from(tbody.children).forEach(tr => {
            Array.from(tr.children).forEach(td => { td.hidden = gSet.has(td.dataset.col); });
        });
        genislikUygula();
        bulKolonGuncelle();
    }

    function siraUygula(sadeceGovde) {
        const sira = tercih.sira;
        if (!sadeceGovde) {
            const map = new Map(basliklar().map(th => [th.dataset.col, th]));
            sira.forEach(c => { const th = map.get(c); if (th) headRow.appendChild(th); });
        }
        Array.from(tbody.children).forEach(tr => {
            const map = new Map(Array.from(tr.children).map(td => [td.dataset.col, td]));
            sira.forEach(c => { const td = map.get(c); if (td) tr.appendChild(td); });
        });
    }

    function genislikUygula() {
        const acik = basliklar().filter(th => !th.hidden);
        if (!acik.length) return;
        let topVars = 0;
        acik.forEach(th => { topVars += VARS_GEN[th.dataset.col] || 110; });
        const kapsayici = wrap ? Math.max(0, wrap.clientWidth - 20) : 0;
        const olcek = kapsayici > 0 && topVars > 0 ? Math.max(1, kapsayici / topVars) : 1;
        let toplam = 0;
        acik.forEach(th => {
            const c = th.dataset.col;
            const w = tercih.genislik[c] || Math.round((VARS_GEN[c] || 110) * olcek);
            th.style.width = th.style.minWidth = th.style.maxWidth = w + 'px';
            toplam += w;
        });
        table.style.width = toplam + 'px';
    }

    function bulKolonGuncelle() {
        if (!bulKolon) return;
        const onceki = bulKolon.value;
        const gSet = new Set(tercih.gizli);
        bulKolon.innerHTML = '';
        tercih.sira.forEach(c => {
            if (c === 'islem' || gSet.has(c)) return;
            const m = KOLON_META.get(c);
            if (!m) return;
            const opt = document.createElement('option');
            opt.value = c;
            opt.textContent = m.ad;
            bulKolon.appendChild(opt);
        });
        const hedef = Array.from(bulKolon.options).some(o => o.value === onceki)
            ? onceki
            : (Array.from(bulKolon.options).some(o => o.value === (CFG.bulVarsayilan || 'cari'))
                ? (CFG.bulVarsayilan || 'cari')
                : (bulKolon.options[0] ? bulKolon.options[0].value : ''));
        if (hedef) bulKolon.value = hedef;
    }

    // ── Sütun boyutlandırma tutamakları + sürükle-bırak taşıma ───────────
    function baslikTutamaklariKur() {
        basliklar().forEach(th => {
            if (th.querySelector('.pf-rs')) return;
            const rs = document.createElement('span');
            rs.className = 'pf-rs';
            rs.title = 'Sütun genişliğini değiştir';
            th.appendChild(rs);

            rs.addEventListener('mousedown', e => {
                e.preventDefault();
                e.stopPropagation();
                const col = th.dataset.col;
                const x0 = e.clientX;
                const w0 = th.getBoundingClientRect().width;
                document.body.classList.add('pf-boyutlaniyor');
                function onMove(ev) {
                    const nw = Math.max(46, Math.min(800, Math.round(w0 + ev.clientX - x0)));
                    tercih.genislik[col] = nw;
                    genislikUygula();
                }
                function onUp() {
                    document.body.classList.remove('pf-boyutlaniyor');
                    document.removeEventListener('mousemove', onMove);
                    document.removeEventListener('mouseup', onUp);
                    tercihKaydet();
                }
                document.addEventListener('mousemove', onMove);
                document.addEventListener('mouseup', onUp);
            });

            // Sütun sürükleyerek taşıma
            th.addEventListener('mousedown', e => {
                if (e.button !== 0 || e.target.closest('.pf-rs')) return;
                const srcCol = th.dataset.col;
                const x0 = e.clientX, y0 = e.clientY;
                let surukleniyor = false, hayalet = null, birak = null, hedefIdx = -1;

                function acikBasliklar() { return basliklar().filter(h => !h.hidden); }

                function onMove(ev) {
                    if (!surukleniyor && Math.hypot(ev.clientX - x0, ev.clientY - y0) < 6) return;
                    if (!surukleniyor) {
                        surukleniyor = true;
                        document.body.classList.add('pf-suruklen');
                        th.classList.add('pf-drag-armed');
                        hayalet = document.createElement('div');
                        hayalet.className = 'pf-hayalet';
                        hayalet.textContent = (KOLON_META.get(srcCol) || {}).ad || th.textContent.trim();
                        hayalet.style.height = th.offsetHeight + 'px';
                        document.body.appendChild(hayalet);
                        birak = document.createElement('div');
                        birak.className = 'pf-birak';
                        const rT = table.getBoundingClientRect();
                        birak.style.top = rT.top + 'px';
                        birak.style.height = Math.min(rT.height, wrap.clientHeight) + 'px';
                        document.body.appendChild(birak);
                    }
                    hayalet.style.left = (ev.clientX - 40) + 'px';
                    hayalet.style.top = (ev.clientY - 16) + 'px';
                    const acik = acikBasliklar();
                    hedefIdx = acik.length;
                    let cizgiX = acik.length ? acik[acik.length - 1].getBoundingClientRect().right : ev.clientX;
                    for (let i = 0; i < acik.length; i++) {
                        const r = acik[i].getBoundingClientRect();
                        if (ev.clientX < r.left + r.width / 2) {
                            hedefIdx = i;
                            cizgiX = r.left;
                            break;
                        }
                    }
                    birak.style.left = Math.round(cizgiX - 1) + 'px';
                }

                function onUp() {
                    document.removeEventListener('mousemove', onMove);
                    document.removeEventListener('mouseup', onUp);
                    if (!surukleniyor) return;
                    document.body.classList.remove('pf-suruklen');
                    th.classList.remove('pf-drag-armed');
                    if (hayalet) hayalet.remove();
                    if (birak) birak.remove();
                    const acik = acikBasliklar();
                    const hedefCol = hedefIdx < acik.length ? acik[hedefIdx].dataset.col : null;
                    if (hedefCol !== srcCol) {
                        const yeni = tercih.sira.filter(c => c !== srcCol);
                        if (hedefCol === null) yeni.push(srcCol);
                        else {
                            const idx = yeni.indexOf(hedefCol);
                            yeni.splice(idx < 0 ? yeni.length : idx, 0, srcCol);
                        }
                        tercih.sira = yeni;
                        siraUygula(false);
                        gizliUygula();
                        tercihKaydet();
                    }
                }
                document.addEventListener('mousemove', onMove);
                document.addEventListener('mouseup', onUp);
            });

            // Başlığa çift tık → Sütunlar (gizle/göster) penceresi
            th.addEventListener('dblclick', e => {
                if (e.target.closest('.pf-rs')) return;
                sutunDialogAc();
            });
        });
    }

    function sutunDialogAc() {
        if (!sutunDialog || !sutunListe) return;
        const gSet = new Set(tercih.gizli);
        sutunListe.innerHTML = '';
        tercih.sira.forEach(c => {
            const m = KOLON_META.get(c);
            if (!m) return;
            const lbl = document.createElement('label');
            lbl.className = 'pf-sutun-satir';
            const chk = document.createElement('input');
            chk.type = 'checkbox';
            chk.value = c;
            chk.checked = !gSet.has(c);
            chk.addEventListener('change', () => {
                const isaretli = Array.from(sutunListe.querySelectorAll('input:checked'));
                if (isaretli.length === 0) { chk.checked = true; return; }
                tercih.gizli = Array.from(sutunListe.querySelectorAll('input')).filter(i => !i.checked).map(i => i.value);
                gizliUygula();
                tercihKaydet();
            });
            lbl.appendChild(chk);
            lbl.appendChild(document.createTextNode(m.ad));
            sutunListe.appendChild(lbl);
        });
        if (typeof sutunDialog.showModal === 'function') sutunDialog.showModal();
        else sutunDialog.setAttribute('open', '');
    }

    if (sutunDialog) {
        const kapat = () => { if (sutunDialog.open) sutunDialog.close(); else sutunDialog.removeAttribute('open'); };
        document.getElementById('imSutunKapat')?.addEventListener('click', kapat);
        document.getElementById('imSutunTamam')?.addEventListener('click', kapat);
        document.getElementById('imSutunHepsi')?.addEventListener('click', () => {
            tercih.gizli = [];
            sutunListe.querySelectorAll('input').forEach(i => { i.checked = true; });
            gizliUygula();
            tercihKaydet();
        });
    }

    // ── Hücre seçimi + ok tuşları + Enter + Tek tık (K6) ─────────────────
    function hucreSec(td, kaydir) {
        if (!td || td.hidden) return;
        const tr = td.parentElement;
        if (!tr || tr.hidden) return;
        tbody.querySelectorAll('.pf-row-selected').forEach(r => r.classList.remove('pf-row-selected'));
        tbody.querySelectorAll('.pf-cell-selected').forEach(c => c.classList.remove('pf-cell-selected'));
        tr.classList.add('pf-row-selected');
        td.classList.add('pf-cell-selected');
        seciliHucre = td;
        if (kaydir !== false && td.scrollIntoView) td.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    }

    function acikHucreler(tr) { return Array.from(tr.children).filter(td => !td.hidden); }

    function seciliSatiriAc(yeniSekme) {
        const tr = seciliHucre ? seciliHucre.parentElement : tbody.querySelector('.pf-row-selected');
        if (!tr || tr.hidden) return;
        const href = tr.dataset.href;
        if (!href) return;
        if (yeniSekme) window.open(href, '_blank');
        else sayfaAc(href);
    }

    // Fatura SEBO gibi listenin üstünde pencerede açılır (v741); telefonda ve başka sayfalarda tam sayfa
    function sayfaAc(href) {
        if (window.imFaturaPencere && window.imFaturaPencere.ac(href)) return;
        window.location.href = href;
    }

    // Faturası açılmamış yükleme: satırdaki "Fatura aç" formu gönderilir (bir kez)
    function faturaAc(tr) {
        if (!tr.dataset.faturaAc) return false;
        const f = tr.querySelector('form.sebo-satir-form');
        if (f && !faturaAciliyor) {
            if (window.imFaturaPencere && window.imFaturaPencere.formGonder(f)) return true;
            faturaAciliyor = true;
            durumYaz('Fatura açılıyor…');
            f.submit();
        }
        return true;
    }

    // Tek tık satırı açar (K6); düğme/bağlantı/form veya metin seçimi satır tıklamasını tetiklemez
    tbody.addEventListener('click', e => {
        if (e.target.closest('a, button, input, select, textarea, label, form')) return;
        const sel = window.getSelection && String(window.getSelection());
        if (sel) return;
        const tr = e.target.closest('tr.row-link');
        if (!tr) return;
        if (faturaAc(tr)) { e.stopPropagation(); return; }
        const href = tr.dataset.href;
        if (!href) return;
        e.stopPropagation();
        if (e.ctrlKey || e.metaKey) window.open(href, '_blank');
        else sayfaAc(href);
    });
    // "Fatura aç" düğmesinin kendisi de pencerede açar
    tbody.addEventListener('submit', e => {
        const f = e.target.closest('form.sebo-satir-form');
        if (f && window.imFaturaPencere && window.imFaturaPencere.formGonder(f)) e.preventDefault();
    });

    // Klavye kısayolları: ok tuşları, Enter, Boşluk (Bul), F2 (Yükleme seç), Esc
    document.addEventListener('keydown', e => {
        const acikDialog = (bulDialog && bulDialog.open) || (sutunDialog && sutunDialog.open) || Boolean(document.querySelector('dialog[open]'));
        if (e.key === 'Escape') {
            if (suzgecPanel && !suzgecPanel.hidden) suzgecKapat();
            if (dovizPanel && !dovizPanel.hidden) dovizKapat();
            return;
        }
        if (acikDialog) return;

        const girdi = e.target && e.target.closest && e.target.closest('input, textarea, select, [contenteditable="true"]');
        if (e.key === 'F2' && CFG.taslakCan) {
            e.preventDefault();
            if (window.imYuklemeSec) window.imYuklemeSec.ac();
            else if (CFG.yuklemelerUrl && SEKME !== 'yuklemeler') window.location.href = CFG.yuklemelerUrl;
            return;
        }
        if (girdi) return;

        if (e.key === ' ' || e.code === 'Space') {
            if (e.target && e.target.closest && e.target.closest('button, a')) return;
            e.preventDefault();
            bulDialogAc();
            return;
        }
        if (e.key === 'Enter') {
            if (e.target && e.target.closest && e.target.closest('button, a')) return;
            const tr = seciliHucre ? seciliHucre.parentElement : tbody.querySelector('.pf-row-selected');
            if (tr && faturaAc(tr)) {
                e.preventDefault();
            } else if (tr && tr.dataset.href) {
                e.preventDefault();
                seciliSatiriAc(e.ctrlKey || e.metaKey);
            }
            return;
        }
        if (!['ArrowDown', 'ArrowUp', 'ArrowLeft', 'ArrowRight', 'Home', 'End', 'PageDown', 'PageUp'].includes(e.key)) return;
        const satirlar = gorunurSatirlar();
        if (!satirlar.length) return;
        e.preventDefault();

        if (!seciliHucre || !tbody.contains(seciliHucre) || seciliHucre.hidden || seciliHucre.parentElement.hidden) {
            const ilk = acikHucreler(satirlar[0])[0];
            if (ilk) hucreSec(ilk);
            return;
        }
        const tr = seciliHucre.parentElement;
        const rIdx = satirlar.indexOf(tr);
        const hucreler = acikHucreler(tr);
        const cIdx = Math.max(0, hucreler.indexOf(seciliHucre));

        let nr = rIdx, nc = cIdx;
        if (e.key === 'ArrowDown') nr = Math.min(satirlar.length - 1, rIdx + 1);
        else if (e.key === 'ArrowUp') nr = Math.max(0, rIdx - 1);
        else if (e.key === 'PageDown') nr = Math.min(satirlar.length - 1, rIdx + 12);
        else if (e.key === 'PageUp') nr = Math.max(0, rIdx - 12);
        else if (e.key === 'ArrowRight') nc = Math.min(hucreler.length - 1, cIdx + 1);
        else if (e.key === 'ArrowLeft') nc = Math.max(0, cIdx - 1);
        else if (e.key === 'Home') nc = 0;
        else if (e.key === 'End') nc = hucreler.length - 1;

        const hedefSatir = satirlar[nr];
        const hedefHucreler = acikHucreler(hedefSatir);
        hucreSec(hedefHucreler[Math.min(nc, hedefHucreler.length - 1)]);
    });

    // ── Üst çubuk otomatik gönderim & Süzgeç / Döviz açılır bölmeleri ────
    if (filtreForm) {
        filtreForm.querySelectorAll('[data-im-oto]').forEach(el => {
            el.addEventListener('change', () => filtreForm.submit());
        });
    }

    function suzgecKapat() {
        if (!suzgecPanel || !suzgecBtn) return;
        suzgecPanel.hidden = true;
        suzgecBtn.setAttribute('aria-expanded', 'false');
        fitPage();
    }
    if (suzgecBtn && suzgecPanel) {
        suzgecBtn.addEventListener('click', e => {
            e.stopPropagation();
            const ac = suzgecPanel.hidden;
            suzgecPanel.hidden = !ac;
            suzgecBtn.setAttribute('aria-expanded', ac ? 'true' : 'false');
            fitPage();
            if (ac) {
                const ilk = suzgecPanel.querySelector('input, select');
                if (ilk) ilk.focus();
            }
        });
        document.addEventListener('click', e => {
            if (!suzgecPanel.hidden && !suzgecPanel.contains(e.target) && e.target !== suzgecBtn && !suzgecBtn.contains(e.target)) {
                suzgecKapat();
            }
        });
    }

    function dovizKapat() {
        if (!dovizPanel || !dovizBtn) return;
        dovizPanel.hidden = true;
        dovizBtn.setAttribute('aria-expanded', 'false');
    }
    if (dovizBtn && dovizPanel) {
        dovizBtn.addEventListener('click', e => {
            e.stopPropagation();
            const ac = dovizPanel.hidden;
            dovizPanel.hidden = !ac;
            dovizBtn.setAttribute('aria-expanded', ac ? 'true' : 'false');
        });
        document.addEventListener('click', e => {
            if (!dovizPanel.hidden && !dovizPanel.contains(e.target) && e.target !== dovizBtn && !dovizBtn.contains(e.target)) {
                dovizKapat();
            }
        });
    }

    // ── Bul (istemci süzgeci + sütun seçimi + 3 grup kuralıyla kart hesabı) ──
    const MOD_AD = {
        basla: 'başlayan', icinde: 'içinde', esit: 'eşit',
        basla_degil: 'başlamayan', icinde_degil: 'içinde olmayan', akilli: 'akıllı',
        bos: 'boş', dolu: 'dolu', esit_degil: 'eşit değil'
    };

    function eslesirMi(deger, mod, aranan) {
        const v = trNorm(deger);
        const q = trNorm(aranan);
        if (mod === 'bos') return v === '';
        if (mod === 'dolu') return v !== '';
        if (q === '') return true;
        if (mod === 'basla') return v.startsWith(q);
        if (mod === 'icinde') return v.includes(q);
        if (mod === 'esit') return v === q;
        if (mod === 'basla_degil') return !v.startsWith(q);
        if (mod === 'icinde_degil') return !v.includes(q);
        if (mod === 'esit_degil') return v !== q;
        // akilli: boşlukla ayrılan tüm parçalar hücrede geçmeli
        return q.split(/\s+/).filter(Boolean).every(p => v.includes(p));
    }

    function bulDialogAc() {
        if (!bulDialog || !bulForm) return;
        bulKolonGuncelle();
        const secCol = seciliHucre && !seciliHucre.hidden ? seciliHucre.dataset.col : '';
        if (secCol && Array.from(bulKolon.options).some(o => o.value === secCol)) {
            bulKolon.value = secCol;
        } else if (CFG.bulVarsayilan && Array.from(bulKolon.options).some(o => o.value === CFG.bulVarsayilan)) {
            bulKolon.value = CFG.bulVarsayilan;
        }
        bulMetin.value = '';
        bulMetin.disabled = bulMod.value === 'bos' || bulMod.value === 'dolu';
        if (typeof bulDialog.showModal === 'function') bulDialog.showModal();
        else bulDialog.setAttribute('open', '');
        setTimeout(() => { if (!bulMetin.disabled) bulMetin.focus(); else bulMod.focus(); }, 20);
    }

    if (bulDialog && bulForm) {
        bulMod.addEventListener('change', () => {
            bulMetin.disabled = bulMod.value === 'bos' || bulMod.value === 'dolu';
            if (!bulMetin.disabled) bulMetin.focus();
        });
        document.getElementById('imBulIptal')?.addEventListener('click', () => {
            if (bulDialog.open) bulDialog.close(); else bulDialog.removeAttribute('open');
        });
        bulForm.addEventListener('submit', e => {
            e.preventDefault();
            const col = bulKolon.value;
            const mod = bulMod.value;
            const metin = bulMetin.value.trim();
            if (col && (mod === 'bos' || mod === 'dolu' || metin !== '')) {
                aktifFiltreler.push({ col, mod, metin });
                filtreUygula();
            }
            if (bulDialog.open) bulDialog.close(); else bulDialog.removeAttribute('open');
        });
    }

    function filtreCipCiz() {
        if (!filtrelerEl) return;
        filtrelerEl.innerHTML = '';
        filtrelerEl.hidden = aktifFiltreler.length === 0;
        aktifFiltreler.forEach((f, idx) => {
            const chip = document.createElement('span');
            chip.className = 'pf-filtre-chip';
            const colAd = (KOLON_META.get(f.col) || {}).ad || f.col;
            const yazi = colAd + ' ' + (MOD_AD[f.mod] || f.mod) + (f.metin ? ': ' + f.metin : '');
            chip.appendChild(document.createTextNode(yazi + ' '));
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.textContent = '×';
            btn.setAttribute('aria-label', 'Süzgeci kaldır');
            btn.addEventListener('click', () => {
                aktifFiltreler.splice(idx, 1);
                filtreUygula();
            });
            chip.appendChild(btn);
            filtrelerEl.appendChild(chip);
        });
    }

    function kartGuncelle(veri) {
        const setTxt = (k, txt) => {
            const el = page.querySelector('[data-sum="' + k + '"]');
            if (el) el.textContent = txt;
        };
        const setHtml = (k, html) => {
            const el = page.querySelector('[data-sum="' + k + '"]');
            if (el) el.innerHTML = html;
        };

        if (SEKME === 'yuklemeler') {
            setTxt('yukleme', String(veri.yukleme || 0));
            setTxt('palet', fmtKg(veri.palet || 0));
            setTxt('safi', fmtKg(veri.safi || 0));
            return;
        }
        if (SEKME === 'taslaklar') {
            setTxt('taslak', String(veri.taslak || 0));
            setTxt('net', fmtKg(veri.net || 0));
            setTxt('maliyet', fmtPara(veri.maliyet || 0));
            setHtml('kz', veri.kz === null || veri.kz === undefined ? '<span class="muted">—</span>' : kzHtml(veri.kz));
            if (kzNotEl) {
                const parca = [];
                if ((veri.kur_yok || 0) > 0) parca.push('kuru girilmemiş ' + veri.kur_yok);
                if ((veri.fiyat_yok || 0) > 0) parca.push('satış fiyatı boş ' + veri.fiyat_yok);
                if ((veri.maliyet_yok || 0) > 0) parca.push('maliyeti olmayan ' + veri.maliyet_yok);
                if (parca.length > 0) {
                    const m = parca.join(', ') + ' taslak K/Z toplamına girmedi.';
                    kzNotEl.textContent = m.charAt(0).toLocaleUpperCase('tr-TR') + m.slice(1);
                    kzNotEl.hidden = false;
                } else {
                    kzNotEl.textContent = '';
                    kzNotEl.hidden = true;
                }
            }
            return;
        }

        // Faturalar
        setTxt('fatura', String(veri.fatura || 0));
        setTxt('net', fmtKg(veri.net || 0));
        setTxt('tl_tutar', fmtPara(veri.tl_tutar || 0));
        if (MALIYET_CAN) {
            setTxt('maliyet', fmtPara(veri.kz_maliyet || 0));
            setHtml('kz', kzHtml(veri.kz || 0));
        }
        if (kzNotEl) {
            if (MALIYET_CAN) {
                const malSay = Number(veri.maliyetsiz || 0);
                const kurSay = Number(veri.kur_yok || 0);
                if (malSay > 0 || kurSay > 0) {
                    const disi = [];
                    if (malSay > 0) {
                        const url = veri.maliyetsiz_url || '';
                        const bag = url
                            ? '<a href="' + esc(url) + '">' + malSay + ' faturanın maliyeti yok</a>'
                            : (malSay + ' faturanın maliyeti yok');
                        disi.push(bag + ' (tutarı ' + esc(fmtPara(veri.maliyetsiz_tutar || 0)) + ')');
                    }
                    if (kurSay > 0) {
                        disi.push(kurSay + ' faturanın kuru yok (maliyeti ' + esc(fmtPara(veri.kur_yok_maliyet || 0)) + ')');
                    }
                    kzNotEl.innerHTML = 'K/Z hesabı: ' + esc(fmtPara(veri.kz_tutar || 0)) + ' tutar eksi ' + esc(fmtPara(veri.kz_maliyet || 0))
                        + ' maliyet · ' + Number(veri.kz_fatura || 0) + ' fatura. Hesap dışı: ' + disi.join(', ') + '.';
                    kzNotEl.hidden = false;
                } else {
                    kzNotEl.innerHTML = '';
                    kzNotEl.hidden = true;
                }
            } else {
                const kurSay = Number(veri.kur_yok || 0);
                if (kurSay > 0) {
                    kzNotEl.textContent = 'Kuru girilmemiş ' + kurSay + ' döviz faturası TL tutara girmedi.';
                    kzNotEl.hidden = false;
                } else {
                    kzNotEl.textContent = '';
                    kzNotEl.hidden = true;
                }
            }
        }
    }

    function gorunurSatirOzetHesapla(satirlar) {
        if (SEKME === 'yuklemeler') {
            let palet = 0, safi = 0;
            satirlar.forEach(tr => {
                palet += parseFloat(tr.dataset.palet || '0') || 0;
                safi += parseFloat(tr.dataset.safi || '0') || 0;
            });
            return { yukleme: satirlar.length, palet, safi };
        }
        if (SEKME === 'taslaklar') {
            let net = 0, maliyet = 0, kz = 0, kzSay = 0, kur_yok = 0, fiyat_yok = 0, maliyet_yok = 0;
            satirlar.forEach(tr => {
                net += parseFloat(tr.dataset.net || '0') || 0;
                maliyet += parseFloat(tr.dataset.mal || '0') || 0;
                const d = tr.dataset.kzDurum || (tr.dataset.kurYok === '1' || tr.dataset.kz === '' ? 'kur_yok' : 'var');
                if (d === 'var' && tr.dataset.kz !== '') {
                    kz += parseFloat(tr.dataset.kz || '0') || 0;
                    kzSay++;
                } else if (d === 'fiyat_yok') {
                    fiyat_yok++;
                } else if (d === 'maliyet_yok') {
                    maliyet_yok++;
                } else {
                    kur_yok++;
                }
            });
            return { taslak: satirlar.length, net, maliyet, kz: kzSay > 0 ? kz : null, kur_yok, fiyat_yok, maliyet_yok };
        }
        // Faturalar: Aşama 1 üç grup kuralı (kur_yok / maliyetsiz / kz_dahil)
        let fatura = 0, net = 0, tl_tutar = 0;
        let kz_fatura = 0, kz_tutar = 0, kz_maliyet = 0, kz = 0;
        let maliyetsiz = 0, maliyetsiz_tutar = 0;
        let kur_yok = 0, kur_yok_maliyet = 0;

        satirlar.forEach(tr => {
            if (tr.dataset.etkin !== '1') return;
            fatura++;
            net += parseFloat(tr.dataset.net || '0') || 0;
            const kurYok = tr.dataset.kurYok === '1';
            const tl = kurYok ? 0 : (parseFloat(tr.dataset.tl || '0') || 0);
            if (!kurYok) tl_tutar += tl;

            if (!MALIYET_CAN) {
                if (kurYok) kur_yok++;
                return;
            }
            const mal = parseFloat(tr.dataset.mal || '0') || 0;
            const malYok = tr.dataset.malYok === '1';
            if (kurYok) {
                kur_yok++;
                kur_yok_maliyet += mal;
            } else if (malYok) {
                maliyetsiz++;
                maliyetsiz_tutar += tl;
            } else {
                kz_fatura++;
                kz_tutar += tl;
                kz_maliyet += mal;
                kz += (tl - mal);
            }
        });
        const r2 = n => Math.round(n * 100) / 100;
        const sonuc = { fatura, net, tl_tutar: r2(tl_tutar), kur_yok };
        if (MALIYET_CAN) {
            Object.assign(sonuc, {
                kz_fatura, kz_tutar: r2(kz_tutar), kz_maliyet: r2(kz_maliyet), kz: r2(kz),
                maliyetsiz, maliyetsiz_tutar: r2(maliyetsiz_tutar), kur_yok_maliyet: r2(kur_yok_maliyet),
                maliyetsiz_url: sunucuOzet.maliyetsiz_url || ''
            });
        }
        return sonuc;
    }

    function filtreUygula() {
        const tum = Array.from(tbody.children).filter(tr => tr.tagName === 'TR');
        let gorunur = 0;
        const gorunurListe = [];
        tum.forEach(tr => {
            let ok = true;
            for (let i = 0; i < aktifFiltreler.length; i++) {
                const f = aktifFiltreler[i];
                const td = tr.querySelector('td[data-col="' + f.col + '"]');
                const val = td ? (td.dataset.value !== undefined ? td.dataset.value : td.textContent) : '';
                if (!eslesirMi(val, f.mod, f.metin)) { ok = false; break; }
            }
            tr.hidden = !ok;
            if (ok) { gorunur++; gorunurListe.push(tr); }
        });

        if (countEl) countEl.textContent = String(gorunur);
        if (emptyEl) emptyEl.hidden = gorunur > 0;
        if (bulSayEl) {
            if (aktifFiltreler.length > 0) {
                bulSayEl.textContent = 'Bul: ' + gorunur + ' satır';
                bulSayEl.hidden = false;
            } else {
                bulSayEl.textContent = '';
                bulSayEl.hidden = true;
            }
        }
        filtreCipCiz();

        if (aktifFiltreler.length > 0) {
            kartGuncelle(gorunurSatirOzetHesapla(gorunurListe));
        } else {
            kartGuncelle(sunucuOzet);
        }
    }

    // ── Yazdır (gizli iframe: görünür sütunlar + görünür satırlar + toplamlar) ──
    function yazdir() {
        const acik = basliklar().filter(th => !th.hidden && th.dataset.col !== 'islem');
        const cols = acik.map(th => th.dataset.col);
        const bas = acik.map(th => '<th>' + esc((KOLON_META.get(th.dataset.col) || {}).ad || th.textContent.trim()) + '</th>').join('');
        const satirlar = gorunurSatirlar().map(tr => '<tr>' + cols.map(c => {
            const td = tr.querySelector('td[data-col="' + c + '"]');
            const num = td && td.classList.contains('pf-num') ? ' class="n"' : '';
            return '<td' + num + '>' + esc(td ? td.textContent.trim() : '') + '</td>';
        }).join('') + '</tr>').join('');
        const kartlar = Array.from(page.querySelectorAll('#imOzet .pf-kart')).map(k => {
            const ad = (k.querySelector('.pf-u') || k.querySelector('span'))?.textContent?.trim() || '';
            const deg = k.querySelector('strong')?.textContent?.trim() || '';
            return '<span><b>' + esc(ad) + ':</b> ' + esc(deg) + '</span>';
        }).join(' · ');
        const sekmeAd = page.querySelector('.im-pf-sekmeler a.aktif')?.textContent?.trim() || 'İhracat ve Maliyet';
        const notMetin = kzNotEl && !kzNotEl.hidden ? '<p class="not">' + esc(kzNotEl.textContent.trim()) + '</p>' : '';

        const html = '<!doctype html><html lang="tr"><head><meta charset="utf-8"><title>İhracat ve Maliyet — ' + esc(sekmeAd) + '</title>'
            + '<style>@page{size:A4 landscape;margin:10mm}body{font:11px/1.35 system-ui,sans-serif;color:#111}'
            + 'h1{font-size:15px;margin:0 0 4px}.oz{margin:0 0 8px;font-size:11px;color:#333}.not{font-size:10px;color:#555;margin:6px 0 0}'
            + 'table{width:100%;border-collapse:collapse}th,td{border:1px solid #999;padding:3px 5px;text-align:left;white-space:nowrap}'
            + 'th{background:#e8eef5;font-weight:700}td.n{text-align:right;font-variant-numeric:tabular-nums}</style></head>'
            + '<body><h1>İhracat ve Maliyet — ' + esc(sekmeAd) + '</h1><div class="oz">' + kartlar + '</div>'
            + '<table><thead><tr>' + bas + '</tr></thead><tbody>' + satirlar + '</tbody></table>' + notMetin + '</body></html>';

        const fr = document.createElement('iframe');
        fr.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0;visibility:hidden';
        document.body.appendChild(fr);
        const doc = fr.contentWindow.document;
        doc.open(); doc.write(html); doc.close();
        setTimeout(() => {
            try { fr.contentWindow.focus(); fr.contentWindow.print(); } catch (e) {}
            setTimeout(() => fr.remove(), 1200);
        }, 120);
    }

    // Araç çubuğu düğmeleri
    page.querySelector('[data-im="bul"]')?.addEventListener('click', bulDialogAc);
    page.querySelector('[data-im="yazdir"]')?.addEventListener('click', yazdir);

    // ── Canlı yenileme (5 sn · canli-liste.js) ───────────────────────────
    function canliOzetOku() {
        if (!altEl) return;
        const el = altEl.querySelector('[data-im-canli-ozet]');
        if (!el) return;
        try {
            const yeni = JSON.parse(el.getAttribute('data-im-canli-ozet') || '{}');
            if (yeni && typeof yeni === 'object') {
                sunucuOzet = yeni;
                if (dovizBody && Array.isArray(yeni.doviz)) {
                    dovizBody.innerHTML = yeni.doviz.map(d => '<tr><td>' + esc(d.dov_kodu || '—') + '</td>'
                        + '<td class="pf-num">' + Number(d.fatura || 0) + '</td>'
                        + '<td class="pf-num">' + esc(fmtPara(d.tutar || 0)) + '</td>'
                        + '<td class="pf-num">' + esc(fmtPara(d.kdv || 0)) + '</td>'
                        + '<td class="pf-num">' + esc(fmtPara(d.avans || 0)) + '</td></tr>').join('');
                }
            }
        } catch (e) {}
    }

    // İlk kurulum
    baslikTutamaklariKur();
    siraUygula(false);
    gizliUygula();
    bulKolonGuncelle();

    if (typeof window.canliListe === 'function' && page.dataset.canliIz) {
        const canli = window.canliListe({
            body: tbody,
            baslik: headRow,
            iz: page.dataset.canliIz || '',
            depo: page.dataset.canliDepo || '',
            satir: 'tr[data-record-id]',
            anahtar: tr => tr.dataset.recordId || '',
            atla: () => false,
            mesgul: () => Boolean((bulDialog && bulDialog.open) || (sutunDialog && sutunDialog.open) || (suzgecPanel && !suzgecPanel.hidden)),
            sayac: () => 0,
            uygulandi: s => {
                if (altEl && s && typeof s.alt === 'string') altEl.innerHTML = s.alt;
                canliOzetOku();
                gizliUygula();
                filtreUygula();
                if (seciliHucre && (!tbody.contains(seciliHucre) || seciliHucre.hidden || seciliHucre.parentElement.hidden)) {
                    seciliHucre = null;
                }
            },
            durdu: msg => { if (statusEl) statusEl.textContent = msg || ''; }
        });
        // Fatura penceresinde bir şey kaydedildi: liste beklemeden tazelenir
        document.addEventListener('im:liste-yenile', () => { if (canli && canli.sor) canli.sor(); });
    }
})();
