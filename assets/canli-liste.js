// Canlı liste (v707): Palet Fişleri ve Yükleme Planları tablolarında SEBO'dan / başka kullanıcıdan gelen değişiklik sayfa yenilenmeden görünür.
// Sayfa açıkken birkaç saniyede bir AYNI adresin ?canli=<iz> ucu sorulur (yalnız GET, yalnız okur). İz aynıysa kısa yanıt döner; değiştiyse
// sunucu tbody satırlarını verir, burada yalnız FARKLI hücreler değiştirilir: seçim, sütun sırası/genişliği, süzgeç ve kaydırma korunur.
(function () {
    'use strict';
    const ARALIK = 5000, HATA_ARALIK = 30000;

    /**
     * a: { body, baslik (thead tr), iz, anahtar(tr) → string, satir (tr seçici), atla(tr) → bool (üzerinde çalışılan satır dokunulmaz),
     *      mesgul() → bool, sayac() → number (yerel işlem sayısı; istek sürerken değişirse yanıt atılır), uygulandi({eklenen, degisen, silinen, alt}), depo, durdu(mesaj), aralik (ms; verilmezse 5 sn) }
     */
    window.canliListe = function (a) {
        const aralik = a.aralik || ARALIK;
        let iz = a.iz || '', zaman = 0, suruyor = false, bitti = false;
        let bekleyen = null;   // üzerinde çalışılan satır atlandıysa son yanıt: satır boşalınca yeniden uygulanır (yeniden indirilmez)
        const satirlar = kok => Array.from(kok.querySelectorAll(a.satir));

        function hucreFarkli(x, y) { return x.dataset.value !== y.dataset.value || x.textContent !== y.textContent || x.innerHTML !== y.innerHTML; }
        function satirFarkli(eski, yeni) {
            if (Array.from(yeni.attributes).some(n => n.name.startsWith('data-') && eski.getAttribute(n.name) !== n.value)) return true;   // iz, kart kimlikleri, kilit
            return Array.from(yeni.children).some(y => { const x = eski.querySelector(`:scope > td[data-col="${y.dataset.col}"]`); return x && y.classList.contains('pf-cell') && hucreFarkli(x, y); });
        }
        function satirYaz(eski, yeni) {
            // Sil durumu sunucudan gelir (Palet Fişleri): satır kırmızıya döner ya da kırmızılığı kalkar. Yalnız ekrandaki yerel işarete (data-silme yok) dokunulmaz.
            if (eski.dataset.silme || yeni.dataset.silme) eski.classList.toggle('pf-row-silinecek', yeni.classList.contains('pf-row-silinecek'));
            Array.from(eski.attributes).forEach(n => { if ((n.name.startsWith('data-') || n.name === 'title') && !yeni.hasAttribute(n.name)) eski.removeAttribute(n.name); });
            Array.from(yeni.attributes).forEach(n => { if (n.name !== 'class' && eski.getAttribute(n.name) !== n.value) eski.setAttribute(n.name, n.value); });
            let fark = false;
            Array.from(yeni.children).forEach(y => {
                const x = eski.querySelector(`:scope > td[data-col="${y.dataset.col}"]`);
                if (!x || !y.classList.contains('pf-cell') || !hucreFarkli(x, y)) return;
                if (x.textContent !== y.textContent) fark = true;   // yalnız görünen değişiklik parlar (yerelde eklenen satırda 767 / 767.000 farkı değil)
                x.dataset.value = y.dataset.value || '';
                x.innerHTML = y.innerHTML;
                x.classList.toggle('pf-bekliyor', y.classList.contains('pf-bekliyor'));
            });
            return fark;
        }
        function parlat(tr) { tr.classList.remove('pf-canli'); void tr.offsetWidth; tr.classList.add('pf-canli'); window.setTimeout(() => tr.classList.remove('pf-canli'), 2600); }

        function uygula(html, alt) {
            const t = document.createElement('template');
            t.innerHTML = '<table><tbody>' + html + '</tbody></table>';
            const eskiler = new Map(satirlar(a.body).map(tr => [a.anahtar(tr), tr]));
            const sutunlar = Array.from(a.baslik.children).map(th => th.dataset.col);
            const s = { eklenen: 0, degisen: [], silinen: 0, alt };
            const tutulan = new Set();   // sunucuda artık yok ama üzerinde çalışılıyor: yerinde kalır
            let atlandi = false, once = null;   // once: sıradaki satırın hemen ardına geleceği satır
            const ardina = tr => {
                let yer = once ? once.nextSibling : a.body.firstChild;
                while (yer && (tutulan.has(yer) || !(yer.matches && yer.matches(a.satir)))) yer = yer.nextSibling;   // açık alt liste satırı kendi satırının altında kalır
                if (yer === tr) return;
                const alt = tr.isConnected && tr.nextElementSibling && !tr.nextElementSibling.matches(a.satir) ? tr.nextElementSibling : null;
                a.body.insertBefore(tr, yer);
                if (alt) tr.after(alt);
            };
            // Önce silinenler: kalan satırlar yerinden oynatılmasın
            const yeniler = satirlar(t.content), anahtarlar = new Set(yeniler.map(a.anahtar));
            eskiler.forEach((tr, k) => {
                if (anahtarlar.has(k)) return;
                if (a.atla(tr)) { atlandi = true; tutulan.add(tr); return; }
                const altSatir = tr.nextElementSibling;
                if (altSatir && !altSatir.matches(a.satir)) altSatir.remove();
                tr.remove(); s.silinen++;
            });
            yeniler.forEach(yeni => {
                let tr = eskiler.get(a.anahtar(yeni));
                if (tr) {
                    if (a.atla(tr)) { if (satirFarkli(tr, yeni)) atlandi = true; }
                    else if (satirYaz(tr, yeni)) { s.degisen.push(tr); parlat(tr); }
                } else {
                    tr = document.importNode(yeni, true);
                    Array.from(tr.children).sort((x, y) => sutunlar.indexOf(x.dataset.col) - sutunlar.indexOf(y.dataset.col)).forEach(td => tr.appendChild(td));
                    s.eklenen++; parlat(tr);
                }
                ardina(tr); once = tr;
            });
            a.uygulandi(s);
            return !atlandi;
        }

        async function sor() {
            if (suruyor || bitti) return;
            clearTimeout(zaman);
            if (document.hidden) return;   // sekme öne gelince hemen sorulur
            suruyor = true;
            let bekle = aralik;
            try {
                if (!a.mesgul()) {
                    const once = a.sayac();
                    const u = new URL(location.href); u.hash = ''; u.searchParams.set('canli', iz || '-'); u.searchParams.set('canli_depo', a.depo || '');
                    const y = await fetch(u, { headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }, cache: 'no-store' });
                    const r = y.ok && !y.redirected ? await y.json().catch(() => null) : null;
                    if (!r || !r.ok) bekle = HATA_ARALIK;   // oturum kapalı / ekran kilitli / sunucu hatası: liste olduğu gibi kalır
                    else if (r.depo_degisti) { bitti = true; a.durdu('Depo başka sekmede değiştirildi; güncel listeyi görmek için sayfayı yenileyin.'); return; }
                    else if (a.sayac() === once && !a.mesgul()) {
                        if (!r.ayni) { bekleyen = r; iz = r.iz; }
                        if (bekleyen && uygula(bekleyen.html, bekleyen.alt)) bekleyen = null;
                    }
                }
            } catch (_) { bekle = HATA_ARALIK; }
            suruyor = false;
            zaman = window.setTimeout(sor, bekle);
        }
        document.addEventListener('visibilitychange', () => { if (!document.hidden) sor(); });
        zaman = window.setTimeout(sor, aralik);
        return { sor };
    };
})();
