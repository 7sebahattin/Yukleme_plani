// =========================================================
// assets/ihracat-maliyet-yukleme-sec.js — "Yükleme seç" penceresi (F2 / Ekle)
//   Liste ihracat_maliyet.php?secim=1 ucundan gelir; eski üstte, en yeni altta ve seçili (SEBO gibi).
//   Bilgisayarda çift tık · Enter · Seç; telefonda karta dokunmak faturayı açar.
//   Taslağı olan yükleme o taslağa gider, ötekinde fatura hazırlanır (sebo_fatura_hazirla_kaydet.php › olustur).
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
    const telefon = window.matchMedia('(max-width: 767px)');

    let istek = 0;
    let gidiyor = false;

    const satirlar = () => Array.from(govde.rows);
    const secili = () => govde.querySelector('tr.pf-row-selected');

    function satirSec(tr, kaydir) {
        const eski = secili();
        if (eski && eski !== tr) { eski.classList.remove('pf-row-selected'); eski.removeAttribute('aria-selected'); }
        if (tr) {
            tr.classList.add('pf-row-selected');
            tr.setAttribute('aria-selected', 'true');
            if (kaydir) tr.scrollIntoView({ block: 'nearest' });
        }
        sec.disabled = !tr || gidiyor;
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
        mesajYaz('Yükleniyor…');
        const q = new URLSearchParams(new FormData(suz));
        q.set('secim', '1');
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
        mesajYaz(y.say ? '' : 'Bu süzgeçte faturası kesilmemiş yükleme yok. Başlangıç tarihini geri alabilirsiniz.');
        say.textContent = y.say ? (y.sinir ? 'En yeni ' + y.sinir + ' yükleme' : y.say + ' yükleme') : '';
        if (y.say && !telefon.matches) {
            satirSec(tum[tum.length - 1], false);
            kap.scrollTop = kap.scrollHeight;
            if (!suz.contains(document.activeElement) || document.activeElement.type === 'submit') kap.focus({ preventScroll: true });
        } else {
            kap.scrollTop = 0;
        }
    }

    function ac() {
        if (pencere.open) return;
        gidiyor = false;
        sec.textContent = 'Seç';
        pencere.showModal();
        kap.focus({ preventScroll: true });
        getir();
    }

    function faturaAc(tr) {
        if (!tr || gidiyor) return;
        satirSec(tr);
        form.elements.yukleme_ref.value = tr.dataset.ref;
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
    pencere.querySelectorAll('[data-imys="kapat"]').forEach(b => b.addEventListener('click', () => pencere.close()));
    pencere.addEventListener('close', () => { istek++; });
    govde.addEventListener('click', e => {
        const tr = e.target.closest('tr');
        if (!tr) return;
        if (telefon.matches) faturaAc(tr);
        else { satirSec(tr); kap.focus({ preventScroll: true }); }
    });
    govde.addEventListener('dblclick', e => faturaAc(e.target.closest('tr')));

    pencere.addEventListener('keydown', e => {
        e.stopPropagation();   // listenin kısayolları (ok, Boşluk, Enter) pencere açıkken çalışmaz
        if (e.key === 'F2') { e.preventDefault(); return; }
        const suzde = suz.contains(e.target);
        if (suzde && e.key !== 'ArrowDown') return;                       // kutuda Enter = Getir
        if (suzde && e.target.type === 'date') return;                    // tarih kutusunda ok tuşu tarihi değiştirir
        if (e.target.closest('button')) return;
        const tum = satirlar();
        if (!tum.length) return;
        if (suzde) { e.preventDefault(); kap.focus({ preventScroll: true }); return; }
        const i = tum.indexOf(secili());
        const adim = { ArrowDown: 1, ArrowUp: -1, PageDown: 10, PageUp: -10, Home: -tum.length, End: tum.length }[e.key];
        if (adim) {
            e.preventDefault();
            satirSec(tum[Math.max(0, Math.min(tum.length - 1, i + adim))], true);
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
