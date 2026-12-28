// =========================================================
// assets/ihracat-maliyet-fatura-pencere.js — "İhracat Faturası" penceresi (Palet Fişi penceresi gibi: başlığından tutulup taşınır, küçülür, büyür)
//   Liste arkada açık ve kullanılır durur; yer ve boy bu oturumda hatırlanır. Görünüm: style.css .mk-win (Palet Fişleri ile ortak).
//   Pencerenin içi ihracat_maliyet.php?ref= / ?taslak= sayfasının kendisidir (iframe "imFatura"); çerçevedeki görünüm: html.im-cercevede.
//   Yalnız geniş ekranda (≥ 900px); telefonda fatura eskisi gibi tam sayfa açılır.
//   Kapanınca bir şey değiştiyse liste tazelenir. Kaydedilmemiş değişiklik varsa önce sorulur (window.imKirli, sebo_fatura_hazirla.js).
// =========================================================
(function () {
    'use strict';

    const MESAJ = 'im.liste_mesaj';

    // Pencerede yapılan işin mesajı (ör. "Taslak silindi.") liste yenilenince burada görünür
    try {
        const m = JSON.parse(sessionStorage.getItem(MESAJ) || 'null');
        sessionStorage.removeItem(MESAJ);
        const sayfa = document.getElementById('imPage');
        if (m && m.metin && sayfa) {
            const d = document.createElement('div');
            d.className = 'flash ' + (m.hata ? 'flash-error' : 'flash-success');
            d.setAttribute('role', m.hata ? 'alert' : 'status');
            d.textContent = m.metin;
            sayfa.before(d);
        }
    } catch (e) { /* sessionStorage kapalı: mesajsız devam */ }

    const pencere = document.getElementById('imfDialog');
    if (!pencere) return;
    const cubuk = document.getElementById('imfCubuk');
    const baslik = document.getElementById('imfBaslik');
    const dok = document.getElementById('imfDok');
    const dokBaslik = document.getElementById('imfDokBaslik');
    const buyutBtn = pencere.querySelector('[data-imf-buyut]');
    const kap = document.getElementById('imfKap');
    const durum = document.getElementById('imfDurum');
    const genis = window.matchMedia('(min-width: 900px)');

    let cerceve = null;
    let ilk = '';           // pencerenin açıldığı kayıt: "ref=800" / "taslak=4"
    let son = '';           // çerçevede şu an duran kayıt
    let kucuk = false;      // küçültüldü (sağ alttaki düğmede bekler)
    let formdan = false;    // yeni fatura hazırlanarak açıldı: listedeki sayılar değişti

    const uygunMu = url => /^ihracat_maliyet\.php\?(ref|taslak)=\d+$/.test(String(url || ''));
    const icPencere = () => { try { return cerceve && cerceve.contentWindow; } catch (e) { return null; } };
    const kayitNo = sorgu => { const q = new URLSearchParams(sorgu); return q.get('ref') ? 'ref=' + q.get('ref') : (q.get('taslak') ? 'taslak=' + q.get('taslak') : ''); };

    function kirli() {
        try { const w = icPencere(); return Boolean(w && typeof w.imKirli === 'function' && w.imKirli()); } catch (e) { return false; }
    }
    function birakilsin() {
        return !kirli() || window.confirm('Kaydedilmemiş değişiklikler var. Kaydetmeden kapatılsın mı?');
    }

    // Sekme sayıları da değiştiyse sayfa yenilenir (ekrandaki sütun aramaları korunur)
    function listeyiYenidenAc() {
        if (typeof window.imListeYenidenAc === 'function') window.imListeYenidenAc();
        else window.location.reload();
    }

    // ── Yer ve boy (Palet Fişi penceresiyle aynı davranış) ──
    const YER = 'im.pencere', EN = 640, BOY = 380;
    let kutu = null, onceki = null, tam = false;
    try { const k = JSON.parse(sessionStorage.getItem(YER) || 'null'); if (k && k.r && k.r.width > 0 && k.r.height > 0) { kutu = k.r; tam = Boolean(k.tam); } } catch (e) { /* özel pencere */ }
    const yerYaz = () => { try { sessionStorage.setItem(YER, JSON.stringify({ r: kutu, tam })); } catch (e) { /* özel pencere */ } };
    const sinirla = (v, a, b) => Math.min(Math.max(v, a), b);
    // Başlık çubuğu hep tutulabilir kalır: yanda en az 120, altta 44 piksel görünür
    function kis(a) {
        const vw = window.innerWidth, vh = window.innerHeight;
        const width = sinirla(a.width, Math.min(EN, vw - 16), vw), height = sinirla(a.height, Math.min(BOY, vh - 16), vh);
        return { left: sinirla(a.left, Math.min(0, 120 - width), Math.max(0, vw - 120)), top: sinirla(a.top, 0, Math.max(0, vh - 44)), width, height };
    }
    function ortala() {
        const vw = window.innerWidth, vh = window.innerHeight, width = Math.min(1320, vw - 40), height = Math.min(940, vh - 32);
        return kis({ left: (vw - width) / 2, top: (vh - height) / 2, width, height });
    }
    function uygula() {
        pencere.classList.toggle('is-max', tam);
        if (buyutBtn) buyutBtn.textContent = tam ? '❐' : '□';
        ['left', 'top', 'width', 'height'].forEach(k => { pencere.style[k] = tam || window.innerWidth < 768 ? '' : Math.round(kutu[k]) + 'px'; });
    }
    function goster() {
        kucuk = false;
        dok.hidden = true;
        pencere.hidden = false;
        kutu = kutu ? kis(kutu) : ortala();
        uygula();
        const w = icPencere();
        if (cerceve && cerceve.classList.contains('imf-hazir')) { try { w.focus(); } catch (e) {} } else pencere.focus({ preventScroll: true });
    }
    function kucult() {
        if (!cerceve || kucuk) return;
        kucuk = true;
        pencere.hidden = true;
        dokBaslik.textContent = baslik.textContent;
        dok.hidden = false;
        document.getElementById('imWrap')?.focus({ preventScroll: true });
    }
    function buyut() {
        if (!genis.matches) return;
        if (tam) { tam = false; kutu = kis(onceki || kutu || ortala()); } else { onceki = kutu; tam = true; }
        uygula();
        yerYaz();
    }
    function izle(hareket) {
        document.body.classList.add('mk-win-dragging');   // sürüklerken içteki sayfa fareyi yutmasın (ihracat_maliyet.css)
        const bitti = () => {
            document.body.classList.remove('mk-win-dragging');
            window.removeEventListener('pointermove', hareket);
            window.removeEventListener('pointerup', bitti);
            window.removeEventListener('pointercancel', bitti);
            yerYaz();
        };
        window.addEventListener('pointermove', hareket);
        window.addEventListener('pointerup', bitti);
        window.addEventListener('pointercancel', bitti);
    }
    cubuk.addEventListener('dblclick', e => { if (!e.target.closest('button')) buyut(); });
    cubuk.addEventListener('pointerdown', e => {
        if (e.button !== 0 || !genis.matches || e.target.closest('button')) return;
        e.preventDefault();
        pencere.focus({ preventScroll: true });
        const x0 = e.clientX, y0 = e.clientY;
        let o = kutu, buyuktu = tam;
        izle(m => {
            const dx = m.clientX - x0, dy = m.clientY - y0;
            if (buyuktu) {   // büyükken çekilirse eski boyuna döner ve farenin altında kalır
                if (Math.abs(dx) + Math.abs(dy) < 6) return;
                buyuktu = tam = false;
                const b = onceki || ortala();
                o = kis({ left: x0 - b.width * (x0 / Math.max(1, window.innerWidth)), top: 0, width: b.width, height: b.height });
            }
            kutu = kis({ left: o.left + dx, top: o.top + dy, width: o.width, height: o.height });
            uygula();
        });
    });
    pencere.querySelectorAll('.mk-win-rh').forEach(h => h.addEventListener('pointerdown', e => {
        if (e.button !== 0 || !genis.matches || tam) return;
        e.preventDefault();
        const yon = h.dataset.dir, x0 = e.clientX, y0 = e.clientY, o = kutu;
        izle(m => {
            const dx = m.clientX - x0, dy = m.clientY - y0, n = { ...o };
            if (yon.includes('e')) n.width = o.width + dx;
            if (yon.includes('s')) n.height = o.height + dy;
            if (yon.includes('w')) { n.width = Math.max(EN, o.width - dx); n.left = o.left + o.width - n.width; }
            if (yon.includes('n')) { n.top = sinirla(o.top + dy, 0, o.top + o.height - BOY); n.height = o.top + o.height - n.top; }
            kutu = kis(n);
            uygula();
        });
    }));
    let boyKare = 0;
    window.addEventListener('resize', () => {
        cancelAnimationFrame(boyKare);
        boyKare = requestAnimationFrame(() => { if (kutu && !pencere.hidden) { kutu = kis(kutu); uygula(); } });
    });

    function yuklendi() {
        const w = icPencere();
        let konum;
        try { konum = w.location; if (konum.href === 'about:blank') return; } catch (e) { window.location.reload(); return; }
        const sayfa = konum.pathname.split('/').pop();
        const no = sayfa === 'ihracat_maliyet.php' ? kayitNo(konum.search) : '';
        if (/^login/.test(sayfa)) { window.location.reload(); return; }              // oturum kapandı: giriş tam sayfada
        if (sayfa === 'ihracat_maliyet.php' && no === '') {                           // silindi ya da açılamadı: listeye dönülür
            const f = w.document.querySelector('.flash');
            try { if (f) sessionStorage.setItem(MESAJ, JSON.stringify({ metin: f.textContent, hata: f.classList.contains('flash-error') })); } catch (e) {}
            listeyiYenidenAc();
            return;
        }
        if (ilk === '') ilk = no;
        else document.dispatchEvent(new CustomEvent('im:liste-yenile'));   // kaydedildi / düzenlendi: arkadaki liste beklemeden tazelensin
        son = no;
        const ad = w.document.querySelector('.im-ust h1');
        baslik.textContent = (ad && ad.textContent.trim().replace(/\s+/g, ' ')) || 'İhracat Faturası';
        durum.hidden = true;
        cerceve.classList.add('imf-hazir');
        if (!kucuk && !document.querySelector('dialog[open]')) { try { w.focus(); } catch (e) {} }
    }

    const degisti = () => ilk !== '' && son !== '' && son !== ilk;
    function hazirla() {
        if (degisti()) formdan = true;   // önceki kayıt taslağa döndüyse kapanınca liste yine yenilenir
        if (cerceve) cerceve.remove();
        ilk = son = '';
        baslik.textContent = 'İhracat Faturası';
        durum.hidden = false;
        cerceve = document.createElement('iframe');
        cerceve.name = 'imFatura';
        cerceve.title = 'İhracat faturası';
        cerceve.addEventListener('load', yuklendi);
        kap.appendChild(cerceve);
    }

    /** Faturayı pencerede açar; pencere kullanılamıyorsa (telefon, başka adres) false döner ve çağıran sayfayı açar. */
    function ac(url) {
        if (!genis.matches || !uygunMu(url)) return false;
        if (cerceve && son !== '' && url.split('?')[1] === son) { goster(); return true; }   // zaten açık kayıt: öne gelir, yazılanlar durur
        if (cerceve && !birakilsin()) { goster(); return true; }
        hazirla();
        cerceve.src = url;
        goster();
        return true;
    }

    /** "Fatura aç" formunu pencerede gönderir (sunucu taslağı hazırlayıp ?taslak= adresine yönlendirir). */
    function formGonder(form) {
        if (!genis.matches) return false;
        if (cerceve && !birakilsin()) { goster(); return true; }
        hazirla();
        formdan = true;
        form.target = 'imFatura';
        form.submit();
        window.setTimeout(() => form.removeAttribute('target'), 0);
        goster();
        return true;
    }

    function kapat() {
        if (!cerceve) return;
        if (kirli()) { goster(); if (!birakilsin()) return; }
        const yenile = formdan || degisti();   // taslak açıldı / silindi: sekme sayıları da değişti
        cerceve.remove();
        cerceve = null;
        formdan = kucuk = false;
        pencere.hidden = true;
        dok.hidden = true;
        if (yenile) listeyiYenidenAc();
        else document.getElementById('imWrap')?.focus({ preventScroll: true });
    }
    document.addEventListener('keydown', e => {   // odak listedeyken de Esc pencereyi kapatır (Palet Fişleri gibi)
        if (e.key !== 'Escape' || e.defaultPrevented || !cerceve || kucuk || document.querySelector('dialog[open]')) return;
        if (e.target.closest && e.target.closest('input, textarea, select')) return;
        kapat();
    });
    pencere.querySelector('[data-imf-kucult]').addEventListener('click', kucult);
    buyutBtn.addEventListener('click', buyut);
    dok.querySelector('[data-imf-geri]').addEventListener('click', goster);
    document.querySelectorAll('[data-imf-kapat]').forEach(b => b.addEventListener('click', kapat));
    // Odak pencere başlığındayken de F9 / F10 / F2 faturaya gider
    pencere.addEventListener('keydown', e => {
        e.stopPropagation();   // listenin tuşları (ok, Enter, Boşluk) pencerede çalışmasın
        if (e.key === 'Escape') { e.preventDefault(); kapat(); return; }
        if (['F2', 'F9', 'F10'].indexOf(e.key) === -1) return;
        e.preventDefault();
        const w = icPencere();
        try { if (w) w.document.dispatchEvent(new w.KeyboardEvent('keydown', { key: e.key, bubbles: true, cancelable: true })); } catch (x) {}
    });

    // Satırdaki "Taslağı aç" düğmesi tek tıkla pencerede açar (Belge No bağlantısı yalnız seçer); Ctrl / ⌘ / orta tık yeni sekme kalır
    document.addEventListener('click', e => {
        if (e.defaultPrevented || e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return;
        const a = e.target.closest && e.target.closest('#imTable a.im-satir-btn');
        if (a && ac(a.getAttribute('href'))) e.preventDefault();
    });

    window.imFaturaPencere = { ac, formGonder, kapat, acilir: () => genis.matches, acik: () => Boolean(cerceve) && !kucuk, kirli, goster };
})();
