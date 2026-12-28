// =========================================================
// assets/ihracat-maliyet-yukleme-sec.js — "Yükleme seç" penceresi (F2 / Ekle)
//   Liste ihracat_maliyet.php?secim=1 ucundan gelir; eski üstte, en yeni altta ve seçili (SEBO gibi).
//   Bilgisayarda çift tık · Enter · Seç; telefonda karta dokunmak faturayı açar.
//   Taslağı olan yükleme o taslağa gider, ötekinde fatura hazırlanır (sebo_fatura_hazirla_kaydet.php › olustur).
//   v747: satır başındaki kutuyla (ya da Boşluk) aynı müşterinin birkaç yüklemesi işaretlenir; Seç hepsini tek faturaya alır.
//   Çoğalt (ac({ kopya, ad })): aynı pencere; yeni fatura seçili faturanın bilgileriyle açılır (fatura_ref).
//   data-ekle varsa pencere taslak ekranındadır: seçilenler o faturaya eklenir, telefonda dokunmak yalnız işaretler.
// =========================================================
(function () {
    'use strict';

    const pencere = document.getElementById('imysDialog');
    if (!pencere || typeof pencere.showModal !== 'function') return;
    const suz = document.getElementById('imysSuz');
    const kap = document.getElementById('imysKap');
    const govde = document.getElementById('imysGovde');
    const bos = document.getElementById('imysBos');
    const say = document.getElementById('imysSay');
    const sec = document.getElementById('imysSec');
    const form = document.getElementById('imysForm');
    const ekle = pencere.dataset.ekle || '';
    const secAd = sec.textContent;
    const baslik = document.getElementById('imysBaslik');
    const baslikAd = baslik ? baslik.textContent : '';
    const telefon = window.matchMedia('(max-width: 767px)');

    let istek = 0;
    let gidiyor = false;

    const satirlar = () => Array.from(govde.rows);
    const secili = () => govde.querySelector('tr.pf-row-selected');
    const kutu = tr => tr.querySelector('.imys-isaret input');
    const isaretliler = () => satirlar().filter(tr => kutu(tr) && kutu(tr).checked);

    // İşaret değişince: bir faturada tek müşteri ve tek döviz olur, uymayan satırların kutusu kapanır
    function isaretYaz() {
        const secilen = isaretliler();
        const grup = secilen.length ? secilen[0].dataset.grup : '';
        satirlar().forEach(tr => {
            const k = kutu(tr);
            if (!k) return;
            k.disabled = !!grup && tr.dataset.grup !== grup;
            k.title = k.disabled ? 'Müşterisi ya da dövizi farklı' : '';
            tr.classList.toggle('imys-isaretli', k.checked);
        });
        pencere.classList.toggle('imys-cok', secilen.length > 0);
        sec.textContent = secilen.length ? secAd + ' (' + secilen.length + ')' : secAd;
        sec.disabled = gidiyor || !(secilen.length || secili());
    }

    function isaretle(tr) {
        const k = tr && kutu(tr);
        if (!k || k.disabled) return;
        k.checked = !k.checked;
        isaretYaz();
    }

    function satirSec(tr, kaydir) {
        const eski = secili();
        if (eski && eski !== tr) { eski.classList.remove('pf-row-selected'); eski.removeAttribute('aria-selected'); }
        if (tr) {
            tr.classList.add('pf-row-selected');
            tr.setAttribute('aria-selected', 'true');
            if (kaydir) tr.scrollIntoView({ block: 'nearest' });
        }
        sec.disabled = gidiyor || !(tr || isaretliler().length);
    }

    function mesajYaz(metin) {
        bos.textContent = metin || '';
        bos.hidden = !metin;
    }

    async function getir() {
        const no = ++istek;
        govde.textContent = '';
        say.textContent = '';
        satirSec(null);
        isaretYaz();
        mesajYaz('Yükleniyor…');
        const q = new URLSearchParams(new FormData(suz));
        q.set('secim', '1');
        if (ekle) q.set('ekle', ekle);
        let y = null;
        try {
            const r = await fetch('ihracat_maliyet.php?' + q.toString(), { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            y = await r.json();
        } catch (e) { y = null; }
        if (no !== istek || !pencere.open) return;
        if (!y || !y.ok) {
            mesajYaz((y && y.mesaj) || 'Liste okunamadı. Getir düğmesine yeniden basın.');
            return;
        }
        govde.innerHTML = y.html;
        const tum = satirlar();
        if (telefon.matches) tum.reverse().forEach(tr => govde.appendChild(tr));   // telefonda en yeni üstte
        mesajYaz(y.say ? '' : ekle ? 'Bu müşterinin faturaya eklenebilecek yüklemesi yok. Başlangıç tarihini geri alabilirsiniz.' : 'Bu süzgeçte faturası kesilmemiş yükleme yok. Başlangıç tarihini geri alabilirsiniz.');
        say.textContent = y.say ? (y.sinir ? 'En yeni ' + y.sinir + ' yükleme' : y.say + ' yükleme') : '';
        if (y.say && !telefon.matches) {
            satirSec(tum[tum.length - 1], false);
            kap.scrollTop = kap.scrollHeight;
            if (!suz.contains(document.activeElement) || document.activeElement.type === 'submit') kap.focus({ preventScroll: true });
        } else {
            kap.scrollTop = 0;
        }
    }

    function ac(secenek) {
        if (pencere.open) return;
        const kopya = secenek && secenek.kopya ? String(secenek.kopya) : '';
        const alan = form.querySelector('input[name="fatura_ref"]');
        if (alan) alan.value = kopya;
        if (baslik) baslik.textContent = kopya ? 'Çoğalt: ' + (secenek.ad ? secenek.ad + ' numaralı faturadan' : 'seçili faturadan') + ' yeni fatura, yükleme seç' : baslikAd;
        gidiyor = false;
        sec.textContent = secAd;
        pencere.showModal();
        kap.focus({ preventScroll: true });
        getir();
    }

    // Forma tek ref (yukleme_ref) ya da işaretlenenler (yukleme_ref[]) yazılır
    function formaYaz(refler) {
        form.querySelectorAll('input[name="yukleme_ref"], input[name="yukleme_ref[]"]').forEach(i => i.remove());
        refler.forEach(ref => {
            const i = document.createElement('input');
            i.type = 'hidden';
            i.name = refler.length > 1 ? 'yukleme_ref[]' : 'yukleme_ref';
            i.value = ref;
            form.appendChild(i);
        });
    }

    // tr: çift tıklanan ya da seçili satır. İşaretli satır varsa onlar gider.
    function faturaAc(tr) {
        if (gidiyor) return;
        const secilen = isaretliler();
        if (secilen.length === 1) tr = secilen[0];
        if (!tr && !secilen.length) return;
        if (secilen.length > 1) {
            const refler = secilen.map(s => s.dataset.ref);
            formaYaz(telefon.matches ? refler.reverse() : refler);   // faturada hep eskiden yeniye (telefonda en yeni üsttedir)
            tr = secilen[0];
        } else {
            satirSec(tr);
            formaYaz([tr.dataset.ref]);
        }
        if (ekle) { gidiyor = true; pencere.close(); form.submit(); return; }
        const fatura = window.imFaturaPencere;
        if (fatura && fatura.acilir()) {   // SEBO gibi: seçince pencere kapanır, fatura listenin üstünde açılır
            pencere.close();
            if (tr.dataset.taslak) fatura.ac(tr.dataset.taslak);
            else fatura.formGonder(form);
            return;
        }
        gidiyor = true;
        sec.textContent = 'Açılıyor…';
        pencere.setAttribute('aria-busy', 'true');
        if (tr.dataset.taslak) { window.location.href = tr.dataset.taslak; return; }
        form.submit();
    }

    suz.addEventListener('submit', e => { e.preventDefault(); getir(); });
    sec.addEventListener('click', () => faturaAc(secili()));
    govde.addEventListener('change', e => { if (e.target.closest('.imys-isaret')) isaretYaz(); });
    pencere.querySelectorAll('[data-imys="kapat"]').forEach(b => b.addEventListener('click', () => pencere.close()));
    pencere.addEventListener('close', () => { if (!pencere.open) istek++; });   // 'close' geç gelir; pencere yeniden açıldıysa yeni istek düşmesin
    govde.addEventListener('click', e => {
        const tr = e.target.closest('tr');
        if (!tr || e.target.closest('td[data-col="isaret"]')) return;
        if (e.ctrlKey || e.metaKey) { satirSec(tr); isaretle(tr); return; }
        if (telefon.matches) { if (ekle || isaretliler().length) isaretle(tr); else faturaAc(tr); }
        else { satirSec(tr); kap.focus({ preventScroll: true }); }
    });
    govde.addEventListener('dblclick', e => { if (!e.target.closest('td[data-col="isaret"]') && !e.ctrlKey && !e.metaKey) {
        const tr = e.target.closest('tr'), k = tr && kutu(tr);
        if (isaretliler().length && k && !k.checked) isaretle(tr);
        faturaAc(tr);
    } });

    pencere.addEventListener('keydown', e => {
        e.stopPropagation();   // listenin kısayolları (ok, Boşluk, Enter) pencere açıkken çalışmaz
        if (e.key === 'F2') { e.preventDefault(); return; }
        const suzde = suz.contains(e.target);
        if (suzde && e.key !== 'ArrowDown') return;                       // kutuda Enter = Getir
        if (suzde && e.target.type === 'date') return;                    // tarih kutusunda ok tuşu tarihi değiştirir
        if (e.target.closest('button') || (e.key === ' ' && e.target.closest('.imys-isaret'))) return;
        const tum = satirlar();
        if (!tum.length) return;
        if (suzde) { e.preventDefault(); kap.focus({ preventScroll: true }); return; }
        const i = tum.indexOf(secili());
        const adim = { ArrowDown: 1, ArrowUp: -1, PageDown: 10, PageUp: -10, Home: -tum.length, End: tum.length }[e.key];
        if (adim) {
            e.preventDefault();
            satirSec(tum[Math.max(0, Math.min(tum.length - 1, i + adim))], true);
        } else if (e.key === ' ' && secili() && kutu(secili())) {
            e.preventDefault();
            isaretle(secili());
        } else if (e.key === 'Enter') {
            e.preventDefault();
            faturaAc(secili());
        }
    });

    // Geri tuşuyla dönülünce pencere kilitli kalmasın
    window.addEventListener('pageshow', e => {
        if (!e.persisted) return;
        gidiyor = false;
        pencere.removeAttribute('aria-busy');
        if (pencere.open) pencere.close();
    });

    window.imYuklemeSec = { ac };
    document.addEventListener('click', e => {
        const a = e.target.closest('[data-yukleme-sec]');
        if (!a || e.ctrlKey || e.metaKey || e.shiftKey) return;
        e.preventDefault();
        ac();
    });
})();
