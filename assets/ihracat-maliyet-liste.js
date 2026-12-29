// =========================================================
// assets/ihracat-maliyet-liste.js — İhracat ve Maliyet liste istemcisi (Aşama 2: Palet Fişleri düzeni)
//   Tek tık hücreyi seçer, çift tık / Enter / F4 açar (telefonda dokunuş açar) · Boşluk: seçili SÜTUNDA Bul
//   Bul kuralı palet-fisleri.js ve config/palet_fisleri_core.php pf_bul_* ile AYNIDIR; liste çok sayfaysa sunucu süzer (?k[sütun]=)
//   Üst çubuk Yükleme Planları'ndaki gibi, düğmeler sağda; Çoğalt · F3 Sil · Düzelt seçili satırda çalışır
//   F2 Yükleme seç penceresini açar · Sütun taşıma / genişlik / gizleme (ihracat_maliyet_tercih.php + localStorage)
//   Yazdır (görünür satırlar + toplamlar) · Canlı yenileme (canli-liste.js ile 5 sn)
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
    const statusEl = document.getElementById('imStatus');
    const filtreForm = document.getElementById('imFiltre');
    const filtrelerEl = document.getElementById('imFiltreler');
    const kzNotEl = document.getElementById('imKzNot');
    const bulDialog = document.getElementById('imBulDialog');
    const bulForm = document.getElementById('imBulForm');
    const bulMod = document.getElementById('imBulMod');
    const bulMetin = document.getElementById('imBulMetin');
    const sutunDialog = document.getElementById('imSutunDialog');
    const sutunListe = document.getElementById('imSutunListe');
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
    let durumZaman = null;
    let sunucuZaman = null;
    let faturaAciliyor = false;
    window.addEventListener('pageshow', () => { faturaAciliyor = false; });

    // ── Yardımcılar ──────────────────────────────────────────────────────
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

    // İçeriğe göre daralt: sütundaki en uzun yazı (başlık dahil) kadar
    function hepsiniDaralt() {
        const olcum = document.createElement('canvas').getContext('2d');
        const yaz = el => { const st = getComputedStyle(el); return st.fontWeight + ' ' + st.fontSize + ' ' + st.fontFamily; };
        basliklar().filter(th => !th.hidden).forEach(th => {
            const col = th.dataset.col;
            const hucreler = tbody.querySelectorAll('td[data-col="' + col + '"]');
            olcum.font = yaz(th);
            let en = olcum.measureText((KOLON_META.get(col) || {}).ad || '').width + 30;
            if (hucreler[0]) olcum.font = yaz(hucreler[0]);
            hucreler.forEach(td => { en = Math.max(en, olcum.measureText(td.textContent).width + 22); });
            tercih.genislik[col] = Math.max(46, Math.min(800, Math.ceil(en)));
        });
        genislikUygula();
        tercihKaydet();
        durumYaz('Sütunlar içeriğe göre daraltıldı.');
    }

    // ── Sütun boyutlandırma tutamakları + sürükle-bırak taşıma ───────────
    function baslikTutamaklariKur() {
        basliklar().forEach(th => {
            if (th.querySelector('.pf-rs')) return;
            const rs = document.createElement('span');
            rs.className = 'pf-rs';
            rs.title = 'Sürükleyin: genişlik · Çift tık: tüm sütunları içeriğe göre daralt';
            th.appendChild(rs);
            rs.addEventListener('dblclick', e => { e.preventDefault(); e.stopPropagation(); hepsiniDaralt(); });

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

    // ── Hücre seçimi + ok tuşları + çift tık / Enter / F4 (Palet Fişleri düzeni) ──
    const telefon = () => window.matchMedia('(max-width: 767px)').matches;
    const seciliSatir = () => (seciliHucre && tbody.contains(seciliHucre) ? seciliHucre.parentElement : tbody.querySelector('.pf-row-selected'));

    function hucreSec(td, kaydir) {
        if (!td || td.hidden) return;
        const tr = td.parentElement;
        if (!tr || tr.hidden) return;
        tbody.querySelectorAll('.pf-row-selected').forEach(r => r.classList.remove('pf-row-selected'));
        tbody.querySelectorAll('.pf-cell-selected').forEach(c => c.classList.remove('pf-cell-selected'));
        tr.classList.add('pf-row-selected');
        td.classList.add('pf-cell-selected');
        seciliHucre = td;
        geriDugme(tr);
        if (kaydir !== false && td.scrollIntoView) td.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    }

    function acikHucreler(tr) { return Array.from(tr.children).filter(td => !td.hidden); }

    function satirAc(tr, yeniSekme) {
        if (!tr || tr.hidden) { durumYaz('Önce açılacak satırı seçin.'); return; }
        if (faturaAc(tr)) return;
        const href = tr.dataset.href;
        if (!href) { durumYaz('Bu satırda açılacak kayıt yok.'); return; }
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

    // ── Seçili satırın işlemleri: Düzelt · Çoğalt · Sil (yetki ve asıl denetim sunucuda) ──
    const ISLEM = CFG.islem || {};
    const islemForm = document.getElementById('imIslemForm');
    const belgeNo = tr => (tr.querySelector('td[data-col="belge_no"]')?.dataset.value || '').trim();
    const kayitNo = tr => (/^[a-z](\d+)$/.exec(tr.dataset.recordId || '') || [])[1] || '';
    let islemde = false;

    function satirIste(is) {
        const tr = seciliSatir();
        if (tr && !tr.hidden) return tr;
        durumYaz('Önce ' + is + ' satırı seçin.');
        return null;
    }

    // Düzelt: fatura düzenlenebilir açılır; iptal / silinmiş faturada ve yetki yoksa yalnız görüntü
    function duzelt() {
        const tr = satirIste('düzeltilecek');
        if (!tr) return;
        if (!ISLEM.duzelt || !islemForm) { satirAc(tr); return; }
        if (tr.dataset.etkin === '0') { satirAc(tr); durumYaz('Bu fatura iptal ya da silinmiş; yalnız görüntülenir.'); return; }
        islemForm.elements.islem.value = 'duzelt';
        islemForm.elements.fatura_ref.value = kayitNo(tr);
        islemForm.elements.id.value = '';
        if (window.imFaturaPencere && window.imFaturaPencere.formGonder(islemForm)) return;
        islemForm.submit();
    }

    function cogalt() {
        const tr = satirIste('çoğaltılacak');
        if (tr && window.imYuklemeSec) window.imYuklemeSec.ac({ kopya: kayitNo(tr), ad: belgeNo(tr) });
    }

    // İptal faturada Sil'in yerinde Geri al durur
    function geriDugme(tr) {
        const g = document.querySelector('[data-im="geri_al"]'), s = document.querySelector('[data-im="sil"]');
        if (!g) return;
        g.hidden = !(tr && tr.classList.contains('sebo-iptal') && !tr.classList.contains('sebo-silindi'));
        if (s) s.hidden = !g.hidden;
    }

    // Geri al: sunucu faturayı yeniden keser; sonucu (ya da kontrol edilecek taslağı) fatura penceresinde açar
    function geriAl() {
        const s = ISLEM.geri_al, tr = s && islemForm ? satirIste('geri alınacak') : null;
        if (!tr || islemde) return;
        if (!tr.classList.contains('sebo-iptal') || tr.classList.contains('sebo-silindi')) { durumYaz('Bu fatura iptal değil.'); return; }
        if (s.neden) { durumYaz(s.neden); return; }
        const p = window.imFaturaPencere, no = belgeNo(tr);
        if (p && p.kirli && p.kirli()) { p.goster(); durumYaz('Önce açık faturayı kaydedin ya da kapatın.'); return; }
        if (!window.confirm((no ? no + ' numaralı fatura' : 'Bu fatura') + ' geri alınacak: aynı bilgilerle yeniden kesilir ve yeni belge numarası alır. Devam edilsin mi?')) return;
        islemForm.elements.islem.value = 'geri_al';
        islemForm.elements.fatura_ref.value = kayitNo(tr);
        islemForm.elements.id.value = '';
        islemForm.elements.onay.value = '1';
        const gitti = p && p.formGonder(islemForm);
        if (!gitti) islemForm.submit();
        islemForm.elements.onay.value = '';
    }

    async function sil() {
        const s = ISLEM.sil, tr = s && islemForm ? satirIste('silinecek') : null;
        if (!tr || islemde) return;
        const fatura = s.islem === 'sebo_iptal', no = belgeNo(tr);
        if (fatura && tr.dataset.etkin === '0') { durumYaz(tr.classList.contains('sebo-silindi') ? 'Bu fatura zaten silinmiş.' : 'Bu fatura zaten iptal.' + (ISLEM.geri_al ? ' Geri getirmek için Geri al.' : '')); return; }
        if (s.neden) { durumYaz(s.neden); return; }
        const p = window.imFaturaPencere;
        if (p && p.kirli && p.kirli()) { p.goster(); durumYaz('Önce açık faturayı kaydedin ya da kapatın.'); return; }
        tr.classList.add('pf-row-silinecek');
        const onay = window.confirm(fatura
            ? (no ? no + ' numaralı fatura' : 'Bu fatura') + ' iptal edilecek; satırları ve maliyet dökümü silinir. Sonradan Geri al ile yeni numarayla geri getirilebilir. Devam edilsin mi?'
            : (no ? no + ' numaralı yüklemenin taslağı' : 'Bu taslak') + ' silinecek. Devam edilsin mi?');
        tr.classList.remove('pf-row-silinecek');
        if (!onay) return;
        islemde = true;
        durumYaz(fatura ? 'İptal ediliyor…' : 'Siliniyor…');
        islemForm.elements.islem.value = s.islem;
        islemForm.elements.fatura_ref.value = fatura ? kayitNo(tr) : '';
        islemForm.elements.id.value = fatura ? '' : kayitNo(tr);
        let mesaj = null;
        const veri = new FormData(islemForm);
        veri.set('onay', '1');   // yukarıda soruldu; sunucu faturayı onaysız iptal etmez
        try {
            const r = await fetch(islemForm.action, { method: 'POST', body: veri, credentials: 'same-origin' });
            const f = new DOMParser().parseFromString(await r.text(), 'text/html').querySelector('.flash');
            if (f) mesaj = { metin: f.textContent.trim(), hata: f.classList.contains('flash-error') };
            else if (r.ok) mesaj = { metin: '', hata: false };
        } catch (e) { mesaj = null; }
        islemde = false;
        if (!mesaj) { durumYaz('İşlem tamamlanamadı. Sayfayı yenileyip yeniden deneyin.'); return; }
        try { sessionStorage.setItem('im.liste_mesaj', JSON.stringify(mesaj)); } catch (e) { /* özel pencere */ }
        window.imListeYenidenAc();
    }

    // Satırın kendi kaydına giden Belge No bağlantısı (Yüklemeler sekmesindeki bağlantı araç yüklemesine gider, o bağlantı olarak kalır)
    function satirBaglantisi(e) {
        const a = e.target.closest('a.row-link-a'), tr = a && a.closest('tr');
        return tr && a.getAttribute('href') === tr.dataset.href ? a : null;
    }
    // Tek tık: hücreyi seçer (bilgisayar); Belge No bağlantısı da yalnız seçer, Ctrl / orta tık yeni sekmede açar.
    tbody.addEventListener('click', e => {
        const bag = satirBaglantisi(e);
        if (e.ctrlKey || e.metaKey || (bag && (telefon() || e.shiftKey))) return;
        if (!bag && e.target.closest('a, button, input, select, textarea, label, form')) return;
        if (bag) e.preventDefault();
        const td = e.target.closest('td.pf-cell');
        if (!td) return;
        e.stopPropagation();   // app.js'in genel tr.row-link kuralı tek tıkta sayfayı açmasın
        hucreSec(td, false);
        if (telefon()) { const tr = td.parentElement; if (tr.classList.contains('row-link')) satirAc(tr); return; }
        if (!String(window.getSelection ? window.getSelection() : '')) wrap.focus({ preventScroll: true });
    });
    // Çift tık: seçili satırı pencerede açar
    tbody.addEventListener('dblclick', e => {
        if (telefon() || (!satirBaglantisi(e) && e.target.closest('a, button, form'))) return;
        const td = e.target.closest('td.pf-cell');
        if (!td) return;
        if (window.getSelection) window.getSelection().removeAllRanges();   // çift tıkın seçtiği sözcük boyalı kalmasın
        hucreSec(td, false);
        satirAc(td.parentElement);
    });
    // "Fatura aç" düğmesinin kendisi de pencerede açar
    tbody.addEventListener('submit', e => {
        const f = e.target.closest('form.sebo-satir-form');
        if (f && window.imFaturaPencere && window.imFaturaPencere.formGonder(f)) e.preventDefault();
    });

    // Klavye kısayolları: ok tuşları, Enter / F4 (aç), Boşluk (Bul), Ctrl+C (hücre), F2 (Yükleme seç), Esc
    document.addEventListener('keydown', e => {
        const acikDialog = (bulDialog && bulDialog.open) || (sutunDialog && sutunDialog.open) || Boolean(document.querySelector('dialog[open]'));
        if (e.key === 'Escape') {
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

        if (e.key === 'F4') { e.preventDefault(); satirAc(seciliSatir()); return; }
        const yalin = !e.ctrlKey && !e.altKey && !e.metaKey && !e.shiftKey;
        if (yalin && (e.key === 'F3' || e.key === 'Delete') && ISLEM.sil) { e.preventDefault(); if (!e.repeat) sil(); return; }
        if (e.ctrlKey && e.shiftKey && e.key.toLowerCase() === 'd' && ISLEM.cogalt) { e.preventDefault(); if (!e.repeat) cogalt(); return; }
        if ((e.ctrlKey || e.metaKey) && !e.altKey && e.key.toLowerCase() === 'c') {
            if (!seciliHucre || String(window.getSelection ? window.getSelection() : '') || !navigator.clipboard) return;
            navigator.clipboard.writeText(seciliHucre.dataset.value ?? seciliHucre.textContent.trim()).then(() => durumYaz('Hücre kopyalandı.'), () => {});
            return;
        }
        if (e.key === ' ' || e.code === 'Space') {
            if (e.ctrlKey || e.altKey || e.metaKey || e.repeat) return;
            if (e.target && e.target.closest && e.target.closest('button, a, summary')) return;
            e.preventDefault();
            bulDialogAc();
            return;
        }
        if (e.key === 'Enter') {
            if (e.target && e.target.closest && e.target.closest('button, a')) return;
            const tr = seciliSatir();
            if (tr) { e.preventDefault(); satirAc(tr, e.ctrlKey || e.metaKey); }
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

    // ── Üst çubuk: tarih değişince kendiliğinden süzer (elle yazarken her hane sayfayı yenilemesin), kutu hemen ───
    if (filtreForm) {
        let filtreZaman = 0;
        const gonder = () => { if (!filtreForm.reportValidity || filtreForm.reportValidity()) filtreForm.requestSubmit(); };
        filtreForm.querySelectorAll('[data-im-oto]').forEach(el => {
            el.addEventListener('change', () => {
                window.clearTimeout(filtreZaman);
                if (el.type !== 'date') { gonder(); return; }
                if (el.value !== '' && el.value < '2000-01-01') return;   // yıl yazılırken geçen ara değerler
                filtreZaman = window.setTimeout(gonder, 700);
            });
        });
        // Ekrandaki sütun aramaları tarih değişince de sürer
        filtreForm.addEventListener('submit', () => {
            filtreForm.querySelectorAll('input[name^="k["]').forEach(i => i.remove());
            filtreler.forEach((f, col) => {
                const i = document.createElement('input');
                i.type = 'hidden'; i.name = 'k[' + col + ']'; i.value = f.mod + ':' + f.metin;
                filtreForm.appendChild(i);
            });
        });
    }

    // Döviz toplamları açılır bölmesi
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

    // ── Bul: seçili hücrenin SÜTUNUNDA arama (Boşluk tuşu ya da Bul düğmesi) ─────
    const MOD_AD = {
        basla: 'Başlayan', icinde: 'İçinde geçen', esit: 'Eşit Olan',
        basla_degil: 'İle Başlamayan', icinde_degil: 'İçinde Geçmeyen', akilli: 'Akıllı arama',
        bos: 'Boş Olan', dolu: 'Dolu Olan', esit_degil: 'Eşit Olmayan'
    };
    const filtreler = new Map(Object.entries(CFG.suz || {}));   // sütun → { mod, metin }: her sütunda bir arama, sütunlar birlikte uygulanır
    const suzSunucu = filtreler.size > 0;                        // sayfa zaten süzülmüş geldi
    const kismi = () => suzSunucu || Boolean(CFG.sayfali);       // birden çok sayfa: aramayı sunucu yapar, toplamlar da uyar
    const kucuk = v => String(v ?? '').trim().toLocaleLowerCase('tr-TR');
    const ayracsiz = (v, esit) => { const x = v.replace(/\.(?=\d{3}(?!\d))/g, ''); return esit ? x.replace(/,0+$/, '') : x; };
    const sutunAdi = col => (KOLON_META.get(col) || {}).ad || col;

    function filtreBak(mod, d, m) {
        switch (mod) {
            case 'basla': return d.startsWith(m);
            case 'icinde': return d.includes(m);
            case 'esit': return d === m;
            case 'akilli': return m.split(/\s+/).filter(Boolean).every(k => d.includes(k));
            case 'bos': return d === '';
            case 'dolu': return d !== '';
            default: return true;
        }
    }
    function filtreEslesir(deger, f, col) {
        const ters = f.mod.endsWith('_degil'), mod = ters ? f.mod.slice(0, -6) : f.mod;
        const d = kucuk(deger), m = kucuk(f.metin), sayi = Boolean((KOLON_META.get(col) || {}).sayi);
        return (filtreBak(mod, d, m) || (sayi && filtreBak(mod, ayracsiz(d, mod === 'esit'), ayracsiz(m, mod === 'esit')))) !== ters;
    }

    const SECIM_ANAHTAR = 'im.secim.' + SEKME;
    function adresSuzgecle(adres) {
        const u = new URL(adres, location.href);
        Array.from(u.searchParams.keys()).forEach(k => { if (k === 'sayfa' || k.startsWith('k[')) u.searchParams.delete(k); });
        filtreler.forEach((f, col) => u.searchParams.set('k[' + col + ']', f.mod + ':' + f.metin));
        return u;
    }
    // Fatura penceresi kapanınca liste yeniden açılır: ekrandaki aramalar ve seçili satır korunur
    window.imListeYenidenAc = () => {
        const tr = seciliSatir();
        try { sessionStorage.setItem(SECIM_ANAHTAR, JSON.stringify({ col: seciliHucre ? seciliHucre.dataset.col : '', id: tr ? tr.dataset.recordId : '' })); } catch (e) { /* özel pencere */ }
        if (!kismi() && filtreler.size) location.assign(adresSuzgecle(location.href)); else location.reload();
    };
    // Sunucuda arama sayfayı yeniler: pencerede yazılanlar kaybolmasın
    function girisAcik() {
        const p = window.imFaturaPencere;
        if (!kismi() || !p || !p.kirli || !p.kirli()) return false;
        p.goster();
        durumYaz('Arama sayfayı yeniler. Önce açık faturayı kaydedin ya da kapatın.');
        return true;
    }
    function filtreAdreseGit(col) {
        const u = adresSuzgecle(location.href); u.hash = '';
        try { sessionStorage.setItem(SECIM_ANAHTAR, JSON.stringify({ col })); } catch (e) { /* özel pencere */ }
        durumYaz('Liste yenileniyor…');
        location.assign(u);
    }

    let bulSutun = CFG.bulVarsayilan || 'cari';
    function bulMetinDurumu() {
        const metinsiz = bulMod.value === 'bos' || bulMod.value === 'dolu';
        bulMetin.disabled = metinsiz;
        if (metinsiz) bulMetin.value = '';
    }
    function bulDialogAc() {
        if (!bulDialog || !bulForm || bulDialog.open || girisAcik()) return;
        const sec = seciliHucre && !seciliHucre.hidden ? seciliHucre.dataset.col : '';
        bulSutun = sec && sec !== 'islem' ? sec : (CFG.bulVarsayilan || 'cari');
        const f = filtreler.get(bulSutun);
        document.getElementById('imBulBaslik').textContent = sutunAdi(bulSutun);
        bulMod.value = f ? f.mod : 'akilli';
        bulMetin.value = f ? f.metin : '';
        bulMetinDurumu();
        bulDialog.showModal();
        setTimeout(() => { (bulMetin.disabled ? bulMod : bulMetin).focus(); bulMetin.select(); }, 30);
    }

    if (bulDialog && bulForm) {
        bulMod.addEventListener('change', () => { bulMetinDurumu(); if (!bulMetin.disabled) bulMetin.focus(); });
        document.getElementById('imBulIptal')?.addEventListener('click', () => bulDialog.close());
        // Enter seçim kutusundayken de uygular
        bulDialog.addEventListener('keydown', e => { if (e.key === 'Enter' && e.target.tagName !== 'BUTTON') { e.preventDefault(); bulForm.requestSubmit(); } });
        bulForm.addEventListener('submit', e => {
            e.preventDefault();
            const mod = bulMod.value;
            const metin = bulMetin.value.trim();
            if (mod === 'bos' || mod === 'dolu' || metin !== '') filtreler.set(bulSutun, { mod, metin });
            else filtreler.delete(bulSutun);   // metin boş: bu sütunun aramasını kaldırır
            bulDialog.close();
            if (kismi()) { filtreAdreseGit(bulSutun); return; }
            filtreUygula();
            durumYaz(filtreler.size ? sutunAdi(bulSutun) + ' sütununda filtre uygulandı.' : 'Filtre kaldırıldı.');
            wrap.focus({ preventScroll: true });
        });
    }

    function filtreCipCiz() {
        if (!filtrelerEl) return;
        filtrelerEl.innerHTML = '';
        filtrelerEl.hidden = filtreler.size === 0;
        filtreler.forEach((f, col) => {
            const chip = document.createElement('span');
            chip.className = 'pf-filtre-chip';
            const bos = f.mod === 'bos' || f.mod === 'dolu';
            chip.textContent = sutunAdi(col) + ': ' + (MOD_AD[f.mod] || f.mod) + (bos ? '' : ' “' + f.metin + '”') + ' ';
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.textContent = '×';
            btn.title = 'Filtreyi kaldır';
            btn.setAttribute('aria-label', sutunAdi(col) + ' filtresini kaldır');
            btn.addEventListener('click', () => {
                if (girisAcik()) return;
                filtreler.delete(col);
                if (kismi()) filtreAdreseGit(col); else filtreUygula();
            });
            chip.appendChild(btn);
            filtrelerEl.appendChild(chip);
        });
        // Excel, ekranda ne süzülüyse onu indirir
        page.querySelectorAll('a[href*="export="]').forEach(a => { const u = adresSuzgecle(a.href); a.href = u.pathname + u.search; });
    }

    // Toplamlar ekranda gösterilmez (v767); #imOzet gizlidir, Yazdır çıktısının başlığında kullanılır.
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
            if (!suzSunucu) {
                for (const [col, f] of filtreler) {
                    if (!filtreEslesir(tr.querySelector('td[data-col="' + col + '"]')?.dataset.value, f, col)) { ok = false; break; }
                }
            }
            tr.hidden = !ok;
            if (ok) { gorunur++; gorunurListe.push(tr); }
        });

        if (countEl) countEl.textContent = String(gorunur);
        if (emptyEl) {
            emptyEl.hidden = gorunur > 0;
            if (!gorunur && filtreler.size) emptyEl.textContent = 'Filtreye uyan kayıt yok. Filtreyi kaldırmak için alttaki × işaretine basın.';
        }
        filtreCipCiz();

        if (filtreler.size > 0 && !suzSunucu) {
            kartGuncelle(gorunurSatirOzetHesapla(gorunurListe));
        } else {
            kartGuncelle(sunucuOzet);
        }
        // Seçili satır süzüldüyse seçim, aynı sütunda görünen ilk satıra geçer
        if (seciliHucre && seciliHucre.parentElement && seciliHucre.parentElement.hidden && gorunurListe[0]) {
            hucreSec(gorunurListe[0].querySelector('td[data-col="' + seciliHucre.dataset.col + '"]') || acikHucreler(gorunurListe[0])[0]);
        }
    }

    // ── Yazdır (gizli iframe: görünür sütunlar + görünür satırlar + toplamlar) ──
    async function yazdirSatirlari() {
        if (!CFG.sayfali) return gorunurSatirlar();
        const u = new URL(location.href); u.hash = '';
        u.searchParams.delete('sayfa');
        u.searchParams.set('tum', '1'); u.searchParams.set('canli', 'yazdir'); u.searchParams.set('canli_depo', page.dataset.canliDepo || '');
        const y = await fetch(u, { headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }, cache: 'no-store' });
        const c = y.ok && !y.redirected ? await y.json().catch(() => null) : null;
        if (!c || !c.ok || typeof c.html !== 'string') throw new Error('Listenin tamamı alınamadı. Sayfayı yenileyip yeniden deneyin.');
        const t = document.createElement('template');
        t.innerHTML = '<table><tbody>' + c.html + '</tbody></table>';
        return Array.from(t.content.querySelectorAll('tr'));
    }
    async function yazdir() {
        let kaynak;
        durumYaz('Yazdırma hazırlanıyor…');
        try { kaynak = await yazdirSatirlari(); } catch (e) { durumYaz(e.message || 'Liste yazdırılamadı.'); return; }
        durumYaz('');
        const acik = basliklar().filter(th => !th.hidden && th.dataset.col !== 'islem');
        const cols = acik.map(th => th.dataset.col);
        const bas = acik.map(th => '<th>' + esc((KOLON_META.get(th.dataset.col) || {}).ad || th.textContent.trim()) + '</th>').join('');
        const satirlar = kaynak.map(tr => '<tr>' + cols.map(c => {
            const td = tr.querySelector('td[data-col="' + c + '"]');
            const num = td && td.classList.contains('pf-num') ? ' class="n"' : '';
            return '<td' + num + '>' + esc(td ? td.textContent.trim() : '') + '</td>';
        }).join('') + '</tr>').join('');
        const toplamlar = Array.from(page.querySelectorAll('#imOzet [data-sum]'))
            .map(k => '<span><b>' + esc(k.dataset.etiket || '') + ':</b> ' + esc(k.textContent.trim()) + '</span>').join(' · ');
        const sekmeAd = page.querySelector('.im-pf-sekmeler a.aktif')?.textContent?.trim() || 'İhracat ve Maliyet';
        const notMetin = kzNotEl && !kzNotEl.hidden ? '<p class="not">' + esc(kzNotEl.textContent.trim()) + '</p>' : '';

        const html = '<!doctype html><html lang="tr"><head><meta charset="utf-8"><title>İhracat ve Maliyet — ' + esc(sekmeAd) + '</title>'
            + '<style>@page{size:A4 landscape;margin:10mm}body{font:11px/1.35 system-ui,sans-serif;color:#111}'
            + 'h1{font-size:15px;margin:0 0 4px}.oz{margin:0 0 8px;font-size:11px;color:#333}.not{font-size:10px;color:#555;margin:6px 0 0}'
            + 'table{width:100%;border-collapse:collapse}th,td{border:1px solid #999;padding:3px 5px;text-align:left;white-space:nowrap}'
            + 'th{background:#e8eef5;font-weight:700}td.n{text-align:right;font-variant-numeric:tabular-nums}</style></head>'
            + '<body><h1>İhracat ve Maliyet — ' + esc(sekmeAd) + '</h1><div class="oz">' + toplamlar + '</div>'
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
    page.querySelector('[data-im="duzelt"]')?.addEventListener('click', duzelt);
    page.querySelector('[data-im="cogalt"]')?.addEventListener('click', cogalt);
    page.querySelector('[data-im="sil"]')?.addEventListener('click', sil);
    page.querySelector('[data-im="geri_al"]')?.addEventListener('click', geriAl);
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

    if (filtreler.size) filtreUygula();
    // Açılışta seçim: aramadan önce seçili olan sütun, ilk satır (telefonda seçim gösterilmez)
    if (!telefon()) {
        let sec = {};
        try { sec = JSON.parse(sessionStorage.getItem(SECIM_ANAHTAR) || '{}') || {}; sessionStorage.removeItem(SECIM_ANAHTAR); } catch (e) { /* özel pencere */ }
        const ilk = gorunurSatirlar().find(tr => sec.id && tr.dataset.recordId === sec.id) || gorunurSatirlar()[0];
        if (ilk) hucreSec((sec.col && acikHucreler(ilk).find(td => td.dataset.col === sec.col)) || acikHucreler(ilk)[0], Boolean(sec.col));
        if (sec.col) wrap.focus({ preventScroll: true });
    }

    if (typeof window.canliListe === 'function' && page.dataset.canliIz) {
        const canli = window.canliListe({
            body: tbody,
            baslik: headRow,
            iz: page.dataset.canliIz || '',
            depo: page.dataset.canliDepo || '',
            satir: 'tr[data-record-id]',
            anahtar: tr => tr.dataset.recordId || '',
            atla: () => false,
            mesgul: () => Boolean((bulDialog && bulDialog.open) || (sutunDialog && sutunDialog.open)),
            sayac: () => 0,
            uygulandi: s => {
                if (altEl && s && typeof s.alt === 'string') altEl.innerHTML = s.alt;
                canliOzetOku();
                gizliUygula();
                filtreUygula();
                if (seciliHucre && (!tbody.contains(seciliHucre) || seciliHucre.hidden || seciliHucre.parentElement.hidden)) {
                    seciliHucre = null;
                }
                geriDugme(seciliSatir());   // seçili fatura bu arada iptal olduysa Sil'in yerine Geri al gelir
            },
            durdu: msg => { if (statusEl) statusEl.textContent = msg || ''; }
        });
        // Fatura penceresinde bir şey kaydedildi: liste beklemeden tazelenir
        document.addEventListener('im:liste-yenile', () => { if (canli && canli.sor) canli.sor(); });
    }
})();
