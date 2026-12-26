// =========================================================
// assets/ihracat-maliyet-fatura-pencere.js — "İhracat Faturası" penceresi (SEBO gibi: liste arkada durur, fatura üstünde açılır)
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
    if (!pencere || typeof pencere.showModal !== 'function') return;
    const kap = document.getElementById('imfKap');
    const durum = document.getElementById('imfDurum');
    const genis = window.matchMedia('(min-width: 900px)');

    let cerceve = null;
    let yuklenme = 0;       // çerçevede açılan sayfa sayısı (kaydet, düzenle… her biri yeniden yükler)
    let ilk = '';           // pencerenin açıldığı kayıt: "ref=800" / "taslak=4"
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

    function yuklendi() {
        const w = icPencere();
        let konum;
        try { konum = w.location; if (konum.href === 'about:blank') return; } catch (e) { window.location.reload(); return; }
        yuklenme++;
        const sayfa = konum.pathname.split('/').pop();
        const no = sayfa === 'ihracat_maliyet.php' ? kayitNo(konum.search) : '';
        if (/^login/.test(sayfa)) { window.location.reload(); return; }              // oturum kapandı: giriş tam sayfada
        if (sayfa === 'ihracat_maliyet.php' && no === '') {                           // silindi ya da açılamadı: listeye dönülür
            const f = w.document.querySelector('.flash');
            try { if (f) sessionStorage.setItem(MESAJ, JSON.stringify({ metin: f.textContent, hata: f.classList.contains('flash-error') })); } catch (e) {}
            window.location.reload();
            return;
        }
        if (ilk === '') ilk = no;
        durum.hidden = true;
        cerceve.classList.add('imf-hazir');
        try { w.focus(); } catch (e) {}
    }

    function hazirla() {
        if (cerceve) cerceve.remove();
        yuklenme = 0;
        ilk = '';
        formdan = false;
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
        if (pencere.open && !birakilsin()) return true;
        hazirla();
        cerceve.src = url;
        if (!pencere.open) pencere.showModal();
        return true;
    }

    /** "Fatura aç" formunu pencerede gönderir (sunucu taslağı hazırlayıp ?taslak= adresine yönlendirir). */
    function formGonder(form) {
        if (!genis.matches) return false;
        if (pencere.open && !birakilsin()) return true;
        hazirla();
        formdan = true;
        form.target = 'imFatura';
        form.submit();
        window.setTimeout(() => form.removeAttribute('target'), 0);
        if (!pencere.open) pencere.showModal();
        return true;
    }

    function kapat() {
        if (pencere.open && birakilsin()) pencere.close();
    }

    pencere.addEventListener('close', () => {
        if (!cerceve) return;
        let son = '';
        try { son = kayitNo(cerceve.contentWindow.location.search); } catch (e) {}
        const yenile = formdan || (ilk !== '' && son !== ilk);   // taslak açıldı / silindi: sekme sayıları da değişti
        const degisti = yuklenme > 1;
        cerceve.remove();
        cerceve = null;
        if (yenile) window.location.reload();
        else if (degisti) document.dispatchEvent(new CustomEvent('im:liste-yenile'));
    });
    pencere.addEventListener('cancel', e => { e.preventDefault(); kapat(); });
    pencere.querySelectorAll('[data-imf-kapat]').forEach(b => b.addEventListener('click', kapat));
    // Odak pencere başlığındayken de F9 / F10 / F2 faturaya gider
    pencere.addEventListener('keydown', e => {
        e.stopPropagation();
        if (['F2', 'F9', 'F10'].indexOf(e.key) === -1) return;
        e.preventDefault();
        const w = icPencere();
        try { if (w) w.document.dispatchEvent(new w.KeyboardEvent('keydown', { key: e.key, bubbles: true, cancelable: true })); } catch (x) {}
    });

    // Listede faturaya giden bağlantılar (belge no) da pencerede açılır; Ctrl / ⌘ / orta tık yeni sekme kalır
    document.addEventListener('click', e => {
        if (e.defaultPrevented || e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return;
        const a = e.target.closest && e.target.closest('#imTable a.row-link-a, #imTable a.im-satir-btn');
        if (a && ac(a.getAttribute('href'))) e.preventDefault();
    });

    window.imFaturaPencere = { ac, formGonder, kapat, acilir: () => genis.matches };
})();
