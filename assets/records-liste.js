// Yükleme Planları listesi (records.php) — v680: Palet Fişleri tablosuyla aynı davranış.
// Hücre seçimi + ok tuşları, Bul (Boşluk) ve süzgeç göstergeleri, Yazdır, Düzelt (F4), F2 - Ekle, çift tık / Enter: aç,
// başlıktan sürükle: sütun taşı, kenardan sürükle: genişlik, başlığa çift tık: Sütunlar penceresi (kullanıcı bazında kayıt).
// En soldaki ▸ alt palet listesini açar; liste tıklanınca sunucudan istenir (records.php?detay=…) ve bir kez alınır.
// v767: alt listede palet satırına tıklayınca (ya da Enter) düzenleme penceresi listenin üstünde açılır (yukleme_palet_pencere.php).
(function () {
    'use strict';
    const page = document.getElementById('recPage');
    const table = document.getElementById('recTable');
    const body = document.getElementById('recBody');
    if (!page || !table || !body) return;
    const wrap = document.getElementById('recWrap');
    const status = document.getElementById('recStatus');
    const empty = document.getElementById('recEmpty');
    const VERI = window.RECORDS_LISTE || {};
    const SABIT = '_detay';                 // ▸ sütunu: hep en solda, taşınmaz, gizlenmez
    let selectedCell = null;
    let holdTimer = 0;
    const gizli = new Set();
    const anaSatirlar = () => Array.from(body.querySelectorAll('tr.rec-main-row'));
    const gorHuc = row => Array.from(row.children).filter(c => c.classList.contains('pf-cell') && !gizli.has(c.dataset.col));
    const ilkHucre = row => gorHuc(row)[0] || row.querySelector('td.pf-cell');
    function setStatus(message) { if (status) status.textContent = message; }

    async function send(action, data) {
        const fd = new FormData();
        fd.append('csrf', page.dataset.csrf || '');
        fd.append('action', action);
        Object.entries(data || {}).forEach(([key, value]) => fd.append(key, value == null ? '' : String(value)));
        const response = await fetch(location.pathname, { method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' } });
        const result = await response.json().catch(() => ({ ok: false, hata: 'Sunucudan geçerli yanıt alınamadı.' }));
        if (!response.ok || !result.ok) throw new Error(result.hata || 'İşlem tamamlanamadı.');
        return result;
    }

    // ───────── Seçim ─────────
    function visibleRows() { return anaSatirlar().filter(row => !row.hidden); }
    function selectCell(cell) {
        if (!cell || cell.tagName !== 'TD' || !cell.classList.contains('pf-cell')) return;
        if (selectedCell) { selectedCell.classList.remove('pf-cell-selected'); selectedCell.parentElement.classList.remove('pf-row-selected'); }
        cell.classList.add('pf-cell-selected');
        cell.parentElement.classList.add('pf-row-selected');
        selectedCell = cell;
    }
    function moveSelection(rowDelta, colDelta) {
        const rows = visibleRows();
        if (!rows.length) return;
        if (!selectedCell || selectedCell.parentElement.hidden) { const h = ilkHucre(rows[0]); selectCell(h); h?.scrollIntoView({ block: 'nearest', inline: 'nearest' }); return; }
        let ri = rows.indexOf(selectedCell.parentElement);
        let ci = gorHuc(selectedCell.parentElement).indexOf(selectedCell);
        ri = Math.max(0, Math.min(rows.length - 1, ri + rowDelta));
        const hucreler = gorHuc(rows[ri]);
        ci = Math.max(0, Math.min(Math.max(0, hucreler.length - 1), ci + colDelta));
        const target = hucreler[ci] || ilkHucre(rows[ri]);
        selectCell(target);
        target?.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    }
    const sayi = v => { const n = Number(String(v ?? '').replace(',', '.')); return Number.isFinite(n) ? n : 0; };
    const fmt0 = v => Math.round(Number(v) || 0).toLocaleString('tr-TR');

    // ───────── Aç / Düzelt / Ekle ─────────
    function seciliSatir() { return selectedCell ? selectedCell.parentElement : null; }
    function ac(row) {
        if (!row) return;
        if (row.dataset.href) window.location.href = row.dataset.href;
        else setStatus('Bu satırın ayrıntı sayfası yok; paletler için ▸ düğmesini kullanın.');
    }
    function duzelt() {
        const row = seciliSatir();
        if (!row) { setStatus('Önce düzeltilecek satırı seçin.'); return; }
        if (!row.dataset.duzelt) { setStatus('Düzeltme için yetkiniz yok.'); return; }
        window.location.href = row.dataset.duzelt;
    }
    function ekle() { const a = document.getElementById('recAddBtn'); if (a) window.location.href = a.href; }

    // ───────── ▸ alt palet listesi (tıklanınca istenir) ─────────
    const detayOnbellek = new Map();   // anahtar → html
    const detayBekleyen = new Map();   // anahtar → sürmekte olan istek (aynı satır ikinci kez istenmez; liste değişince eski yanıt atılır)
    function detaySatiri(row) { const n = row.nextElementSibling; return n && n.classList.contains('rec-detail-row') ? n : null; }
    async function detayAcKapa(row) {
        const btn = row.querySelector('.rec-exp-btn');
        let det = detaySatiri(row);
        if (det && !det.hidden) {
            det.hidden = true; btn?.classList.remove('is-open'); btn?.setAttribute('aria-expanded', 'false'); row.classList.remove('rec-row-expanded');
            return;
        }
        if (!det) {
            det = document.createElement('tr');
            det.className = 'rec-detail-row';
            const td0 = document.createElement('td');
            td0.colSpan = Number(VERI.kolonSayisi) || row.children.length;
            det.appendChild(td0);
            row.after(det);
        }
        det.hidden = false; btn?.classList.add('is-open'); btn?.setAttribute('aria-expanded', 'true'); row.classList.add('rec-row-expanded');
        const anahtar = row.dataset.recordId;
        const td = det.firstElementChild;
        if (td.dataset.dolu) return;
        if (detayOnbellek.has(anahtar)) { td.innerHTML = detayOnbellek.get(anahtar); td.dataset.dolu = '1'; window.tabloKartEtiketle?.(td); return; }
        if (detayBekleyen.has(anahtar)) return;
        const istek = {};
        detayBekleyen.set(anahtar, istek);
        td.innerHTML = '<span class="rec-detail-empty">Yükleniyor…</span>';
        try {
            const res = await fetch('records.php?detay=' + encodeURIComponent(anahtar), { headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' } });
            const r = await res.json().catch(() => null);
            if (!res.ok || !r || !r.ok) throw new Error((r && r.hata) || 'Alt liste alınamadı.');
            if (detayBekleyen.get(anahtar) !== istek) return;
            detayOnbellek.set(anahtar, r.html);
            td.innerHTML = r.html; td.dataset.dolu = '1';
            window.tabloKartEtiketle?.(td);
        } catch (error) {
            if (detayBekleyen.get(anahtar) !== istek) return;
            td.innerHTML = '';
            const s = document.createElement('span'); s.className = 'rec-detail-empty'; s.textContent = error.message + ' Yeniden denemek için ▸ düğmesini kapatıp açın.';
            td.appendChild(s);
        } finally { if (detayBekleyen.get(anahtar) === istek) detayBekleyen.delete(anahtar); }
    }

    // ───────── Palet satırı → düzenleme penceresi (v767) ─────────
    // Pencere tüm ekranı kaplayan saydam çerçevede açılır; kapanınca liste olduğu yerde kalır (kaydırma, açık satırlar, süzgeç).
    let canli = null;
    let pencere = null;   // { cerceve, satir (ana satır), palet (▸ satırı) }
    function paletPencereAc(palet) {
        const det = palet.closest('tr.rec-detail-row');
        const satir = det?.previousElementSibling;
        if (pencere || !satir) return;
        const cerceve = document.createElement('iframe');
        cerceve.className = 'rec-palet-cerceve';
        cerceve.title = 'Palet düzenleme penceresi';
        cerceve.src = 'yukleme_palet_pencere.php?' + palet.dataset.paletPencere;
        pencere = { cerceve, satir, palet };
        palet.classList.add('is-acik');
        setStatus('Palet penceresi açılıyor…');
        cerceve.addEventListener('load', () => {
            if (!pencere || pencere.cerceve !== cerceve) return;
            // Oturum kapandıysa ya da sunucu hata verdiyse çerçevede pencere yoktur: saydam çerçeve ekranı kilitlemesin
            let dolu = false;
            try { dolu = !!cerceve.contentDocument.getElementById('pmOverlay'); } catch (_) { /* başka sayfa */ }
            if (!dolu) { paletPencereKapat(); setStatus('Palet penceresi açılamadı. Sayfayı yenileyip yeniden deneyin.'); return; }
            cerceve.classList.add('is-hazir'); setStatus('');
            cerceve.contentWindow.focus();
        });
        document.body.appendChild(cerceve);
    }
    function paletPencereKapat() {
        if (!pencere) return null;
        const p = pencere; pencere = null;
        p.cerceve.remove();
        p.palet.classList.remove('is-acik');
        if (p.palet.isConnected) p.palet.focus({ preventScroll: true });
        return p;
    }
    window.addEventListener('message', event => {
        if (event.origin !== location.origin || !pencere || event.source !== pencere.cerceve.contentWindow) return;
        const olay = event.data && event.data.paletPencere;
        if (olay !== 'kapandi' && olay !== 'kaydedildi') return;
        const p = paletPencereKapat();
        if (olay === 'kapandi') return;
        setStatus(event.data.degisti ? 'Palet güncellendi.' : 'Palette değişiklik yok.');
        if (!event.data.degisti) return;
        detayOnbellek.delete(p.satir.dataset.recordId);   // açık alt liste yeni değerlerle yeniden istenir; üst satırı canlı yenileme tazeler
        detayBekleyen.delete(p.satir.dataset.recordId);
        const det = detaySatiri(p.satir);
        if (det) { det.remove(); detayAcKapa(p.satir); }
        canli?.sor();
    });

    // ───────── Fare + klavye ─────────
    body.addEventListener('click', event => {
        const palet = event.target.closest('tr[data-palet-pencere]');
        if (palet) {
            if (!event.target.closest('a, button') && String(window.getSelection ? window.getSelection() : '') === '') paletPencereAc(palet);   // metin seçiyorsa açılmaz
            return;
        }
        const exp = event.target.closest('.rec-exp-btn, td.rec-exp-td');
        if (exp) { event.preventDefault(); detayAcKapa(exp.closest('tr.rec-main-row')); return; }
        if (event.target.closest('a, button')) return;
        const cell = event.target.closest('td.pf-cell');
        if (cell && cell.closest('tr.rec-main-row')) selectCell(cell);
    });
    body.addEventListener('dblclick', event => {
        const row = event.target.closest('tr.rec-main-row');
        if (!row || event.target.closest('.rec-exp-td, a, button')) return;
        ac(row);
    });
    wrap.addEventListener('keydown', event => {
        if (event.target.matches('input,select,textarea')) return;
        if (event.target.matches('tr[data-palet-pencere]')) {
            if (event.key === 'Enter') { event.preventDefault(); paletPencereAc(event.target); return; }
            if (event.key === 'Tab') return;   // palet satırları arasında gezinir
        }
        if (event.key === 'F4') { event.preventDefault(); duzelt(); return; }
        if (event.key === 'Enter' && selectedCell) { event.preventDefault(); ac(seciliSatir()); return; }
        if (event.key === 'ArrowDown') { event.preventDefault(); moveSelection(1, 0); }
        else if (event.key === 'ArrowUp') { event.preventDefault(); moveSelection(-1, 0); }
        else if (event.key === 'ArrowRight' || event.key === 'Tab') { event.preventDefault(); moveSelection(0, 1); }
        else if (event.key === 'ArrowLeft') { event.preventDefault(); moveSelection(0, -1); }
        else if ((event.key === '+' || event.key === '-') && selectedCell) {   // + / - : seçili satırın alt listesini aç / kapat
            event.preventDefault();
            const row = seciliSatir(); const det = detaySatiri(row); const acik = !!det && !det.hidden;
            if ((event.key === '+') !== acik) detayAcKapa(row);
        }
        else if (event.key === 'c' && event.ctrlKey && selectedCell) {
            event.preventDefault();
            navigator.clipboard?.writeText(selectedCell.dataset.value ?? '').then(() => setStatus('Hücre panoya kopyalandı.')).catch(() => setStatus('Pano erişimi için HTTPS gerekir.'));
        }
    });
    document.addEventListener('keydown', event => {
        if (event.key !== 'F2' || !VERI.canCreate || document.querySelector('dialog[open]')) return;
        event.preventDefault(); ekle();
    });

    // ───────── Bul: seçili hücrenin SÜTUNUNDA süzgeç (Boşluk tuşu ya da Bul düğmesi) ─────────
    const bulDialog = document.getElementById('recBulDialog');
    const bulMod = document.getElementById('recBulMod');
    const bulMetin = document.getElementById('recBulMetin');
    const filtreKutu = document.getElementById('recFiltreler');
    const MOD_ADI = { basla: 'Başlayan', icinde: 'İçinde geçen', esit: 'Eşit Olan', basla_degil: 'İle Başlamayan', icinde_degil: 'İçinde Geçmeyen', akilli: 'Akıllı arama', bos: 'Boş Olan', dolu: 'Dolu Olan', esit_degil: 'Eşit Olmayan' };
    const filtreler = new Map();
    const kucuk = v => String(v ?? '').trim().toLocaleLowerCase('tr-TR');
    function filtreEslesir(deger, f) {
        const d = kucuk(deger), m = kucuk(f.metin);
        switch (f.mod) {
            case 'basla': return d.startsWith(m);
            case 'icinde': return d.includes(m);
            case 'esit': return d === m;
            case 'basla_degil': return !d.startsWith(m);
            case 'icinde_degil': return !d.includes(m);
            case 'akilli': return m.split(/\s+/).filter(Boolean).every(k => d.includes(k));
            case 'bos': return d === '';
            case 'dolu': return d !== '';
            case 'esit_degil': return d !== m;
            default: return true;
        }
    }
    const headers = document.getElementById('recHead');
    function sutunAdi(col) { return headers.querySelector(`th[data-col="${col}"]`)?.childNodes[0]?.textContent.trim() || col; }
    function filtreUygula(canli) {
        let say = 0;
        anaSatirlar().forEach(row => {
            let gorunur = true;
            for (const [col, f] of filtreler) { if (!filtreEslesir(row.querySelector(`[data-col="${col}"]`)?.textContent, f)) { gorunur = false; break; } }
            row.hidden = !gorunur;
            const det = detaySatiri(row);
            if (det && !gorunur) {
                det.hidden = true; row.classList.remove('rec-row-expanded');
                const b = row.querySelector('.rec-exp-btn'); b?.classList.remove('is-open'); b?.setAttribute('aria-expanded', 'false');
            }
            if (gorunur) say++;
        });
        const sayac = document.getElementById('recCount'); if (sayac) sayac.textContent = say.toLocaleString('tr-TR');
        empty.hidden = say > 0;
        if (!say) empty.textContent = filtreler.size ? 'Süzgece uyan kayıt yok. Süzgeci kaldırmak için alttaki × işaretine basın.' : 'Seçilen tarihten sonra yükleme planı yok.';
        if (filtreKutu) {
            filtreKutu.innerHTML = ''; filtreKutu.hidden = !filtreler.size;
            filtreler.forEach((f, col) => {
                const chip = document.createElement('span'); chip.className = 'pf-filtre-chip';
                const bos = f.mod === 'bos' || f.mod === 'dolu';
                chip.textContent = `${sutunAdi(col)}: ${MOD_ADI[f.mod]}${bos ? '' : ' “' + f.metin + '”'} `;
                const x = document.createElement('button'); x.type = 'button'; x.textContent = '×'; x.title = 'Süzgeci kaldır'; x.setAttribute('aria-label', `${sutunAdi(col)} süzgecini kaldır`);
                x.addEventListener('click', () => { filtreler.delete(col); filtreUygula(); });
                chip.appendChild(x); filtreKutu.appendChild(chip);
            });
        }
        const gorunen = visibleRows()[0];
        if (canli !== true && selectedCell && selectedCell.parentElement.hidden && gorunen) selectCell(gorHuc(gorunen)[gorHuc(selectedCell.parentElement).indexOf(selectedCell)] || ilkHucre(gorunen));
    }
    let bulSutun = 'parti_no';
    function bulMetinDurumu() { const metinsiz = bulMod.value === 'bos' || bulMod.value === 'dolu'; bulMetin.disabled = metinsiz; if (metinsiz) bulMetin.value = ''; }
    function bulAc() {
        if (!bulDialog || bulDialog.open) return;
        bulSutun = selectedCell?.dataset.col || 'parti_no';
        const var_ = filtreler.get(bulSutun);
        document.getElementById('recBulBaslik').textContent = sutunAdi(bulSutun);
        bulMod.value = var_ ? var_.mod : 'akilli';
        bulMetin.value = var_ ? var_.metin : '';
        bulMetinDurumu();
        bulDialog.showModal();
        window.setTimeout(() => { (bulMetin.disabled ? bulMod : bulMetin).focus(); bulMetin.select(); }, 30);
    }
    if (bulDialog) {
        bulMod.addEventListener('change', () => { bulMetinDurumu(); if (!bulMetin.disabled) bulMetin.focus(); });
        document.getElementById('recBulIptal').addEventListener('click', () => bulDialog.close());
        bulDialog.addEventListener('keydown', event => { if (event.key === 'Enter' && event.target.tagName !== 'BUTTON') { event.preventDefault(); document.getElementById('recBulForm').requestSubmit(); } });
        document.getElementById('recBulForm').addEventListener('submit', event => {
            event.preventDefault();
            const mod = bulMod.value, metin = bulMetin.value.trim();
            if ((mod === 'bos' || mod === 'dolu') || metin !== '') filtreler.set(bulSutun, { mod, metin });
            else filtreler.delete(bulSutun);
            bulDialog.close();
            filtreUygula();
            setStatus(filtreler.size ? `${sutunAdi(bulSutun)} sütununda süzgeç uygulandı.` : 'Süzgeç kaldırıldı.');
            wrap.focus({ preventScroll: true });
        });
    }
    document.addEventListener('keydown', event => {
        if (event.key !== ' ' || event.ctrlKey || event.altKey || event.metaKey || event.repeat) return;
        if (document.querySelector('dialog[open]')) return;
        if (event.target.closest?.('input,select,textarea,button,a,summary,[contenteditable="true"]')) return;
        event.preventDefault();
        bulAc();
    });

    // ───────── Yazdır (görünen liste; gizli çerçeve ile, açılır pencere yok) ─────────
    const esc = v => String(v ?? '').replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
    function yazdir() {
        const basliklar = Array.from(headers.children).filter(th => th.dataset.col !== SABIT && !gizli.has(th.dataset.col));
        const satirlar = visibleRows();
        if (!satirlar.length) { setStatus('Yazdırılacak kayıt yok.'); return; }
        const toplam = { palet: 0, adet: 0, brut: 0, dara: 0, net: 0 };
        let govde = '';
        satirlar.forEach(r => {
            govde += '<tr>' + basliklar.map(th => { const col = th.dataset.col; const td = r.querySelector(`[data-col="${col}"]`); if (col in toplam) toplam[col] += sayi(td?.dataset.value); return `<td${col in toplam ? ' class="n"' : ''}>${esc(td?.textContent.trim())}</td>`; }).join('') + '</tr>';
        });
        const alt = '<tr class="t">' + basliklar.map((th, i) => { const col = th.dataset.col; return col in toplam ? `<td class="n">${fmt0(toplam[col])}</td>` : `<td>${i === 0 ? 'TOPLAM' : ''}</td>`; }).join('') + '</tr>';
        const bas = VERI.baslangic ? VERI.baslangic.split('-').reverse().join('.') : '';
        const html = `<!doctype html><html lang="tr"><head><meta charset="utf-8"><title>Yükleme Planları</title><style>
@page{size:A4 landscape;margin:10mm}body{font:10px/1.35 system-ui,Arial,sans-serif;color:#111}h1{font-size:16px;margin:0 0 2px}p{margin:0 0 8px;color:#555}
table{width:100%;border-collapse:collapse}th,td{border:1px solid #999;padding:3px 5px;text-align:left;white-space:nowrap}th{background:#e8eef5;text-align:center}thead{display:table-header-group}tr{break-inside:avoid}
td.n{text-align:right}tr.t td{font-weight:700;background:#f1f5f9}</style></head><body><h1>Yükleme Planları</h1>
<p>${bas ? 'Başlangıç: ' + bas + ' · ' : ''}${satirlar.length.toLocaleString('tr-TR')} kayıt · ${new Date().toLocaleString('tr-TR')}</p>
<table><thead><tr>${basliklar.map(th => `<th>${esc(th.childNodes[0]?.textContent)}</th>`).join('')}</tr></thead><tbody>${govde}${alt}</tbody></table></body></html>`;
        const cerceve = document.createElement('iframe');
        cerceve.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0';
        cerceve.srcdoc = html;
        cerceve.onload = () => { try { cerceve.contentWindow.focus(); cerceve.contentWindow.print(); } finally { setTimeout(() => cerceve.remove(), 60000); } };
        document.body.appendChild(cerceve);
    }

    // ───────── Araç çubuğu ─────────
    const araclar = { yazdir, bul: bulAc, duzelt };
    page.querySelectorAll('[data-rec]').forEach(btn => btn.addEventListener('click', () => araclar[btn.dataset.rec]?.()));

    // ───────── Sütun sırası + genişliği + görünürlüğü (kullanıcı bazında sunucuda; tablo kurulu değilse bu tarayıcıda) ─────────
    const TERCIH_ANAHTAR = VERI.anahtar || 'records.tablo.v3';
    const YEREL_ANAHTAR = 'asya.records.tablo.v3';
    const tercihSunucu = !!VERI.tercihSunucu;
    const VARSAYILAN_GEN = VERI.varsayilanGen || {};   // v764: records.php ile aynı kaynak (sayfa bu genişliklerle hazır gelir)
    let tercih = { genislik: {}, sira: [], gizli: [] };
    (function tercihYukle() {
        let ham = tercihSunucu ? VERI.tercih : null;
        if (!tercihSunucu) { try { ham = JSON.parse(localStorage.getItem(YEREL_ANAHTAR) || 'null'); } catch (_) { ham = null; } }
        if (ham && typeof ham === 'object') tercih = { genislik: ham.genislik || {}, sira: Array.isArray(ham.sira) ? ham.sira : [], gizli: Array.isArray(ham.gizli) ? ham.gizli : [] };
        tercih.genislik[SABIT] = VARSAYILAN_GEN[SABIT] || 34;
    })();
    let tercihZamani = 0;
    function tercihKaydet() {
        clearTimeout(tercihZamani);
        tercihZamani = window.setTimeout(async () => {
            if (!tercihSunucu) { try { localStorage.setItem(YEREL_ANAHTAR, JSON.stringify(tercih)); } catch (_) { /* depolama kapalı */ } return; }
            try { await send('tercih_kaydet', { anahtar: TERCIH_ANAHTAR, deger: JSON.stringify(tercih) }); }
            catch (error) { setStatus('Sütun ayarı kaydedilemedi: ' + error.message); }
        }, 500);
    }
    const sutunSatirlari = () => [headers, ...anaSatirlar()];   // alt detay satırları (tek hücre) taşınmaz
    function moveColumn(from, to) {
        if (from === to || from < 1 || to < 1) return;            // 0 = ▸ sütunu
        sutunSatirlari().forEach(row => {
            const items = Array.from(row.children);
            const item = items[from];
            const ref = items[to];
            if (item && ref) row.insertBefore(item, from < to ? ref.nextSibling : ref);
        });
    }
    function siraKaydet() { tercih.sira = Array.from(headers.children).map(th => th.dataset.col).filter(c => c !== SABIT); tercihKaydet(); }
    function siraUygula() {
        const mevcut = Array.from(headers.children).map(th => th.dataset.col).filter(c => c !== SABIT);
        const hedef = tercih.sira.filter(c => mevcut.includes(c));
        // Kayıtlı sırada olmayan (sonradan eklenen) sütun varsayılan solundaki sütunun hemen sağına girsin, en sona düşmesin
        mevcut.forEach((c, i) => {
            if (hedef.includes(c)) return;
            const sol = i > 0 ? hedef.indexOf(mevcut[i - 1]) : -1;
            if (i === 0) hedef.unshift(c); else if (sol >= 0) hedef.splice(sol + 1, 0, c); else hedef.push(c);
        });
        hedef.forEach((col, i) => {
            const simdi = Array.from(headers.children).findIndex(th => th.dataset.col === col);
            if (simdi !== i + 1) moveColumn(simdi, i + 1);
        });
    }
    function genislikUygula() {
        let toplam = 0;
        Array.from(headers.children).forEach(th => {
            if (gizli.has(th.dataset.col)) return;
            const w = tercih.genislik[th.dataset.col] || 120;
            th.style.width = th.style.minWidth = th.style.maxWidth = w + 'px';
            toplam += w;
        });
        table.style.width = toplam + 'px';
    }
    function varsayilanGenislikler() {
        const cols = Array.from(headers.children).map(th => th.dataset.col).filter(c => !gizli.has(c) && c !== SABIT);
        const toplam = cols.reduce((s, c) => s + (VARSAYILAN_GEN[c] || 120), 0);
        const oran = Math.max(1, (wrap.clientWidth - tercih.genislik[SABIT] - 24) / toplam);
        cols.forEach(c => { if (!tercih.genislik[c]) tercih.genislik[c] = Math.round((VARSAYILAN_GEN[c] || 120) * oran); });
    }
    const olcum = document.createElement('canvas').getContext('2d');
    function icerikGenisligi(col) {
        const th = headers.querySelector(`th[data-col="${col}"]`);
        const ornek = body.querySelector(`td[data-col="${col}"]`);
        const stilT = getComputedStyle(th), stilH = ornek ? getComputedStyle(ornek) : stilT;
        olcum.font = `${stilT.fontWeight} ${stilT.fontSize} ${stilT.fontFamily}`;
        let en = olcum.measureText(th.childNodes[0]?.textContent || '').width + 30;
        olcum.font = `${stilH.fontWeight} ${stilH.fontSize} ${stilH.fontFamily}`;
        body.querySelectorAll(`tr.rec-main-row > td[data-col="${col}"]`).forEach(td => { en = Math.max(en, olcum.measureText(td.textContent.trim()).width + 22); });
        return Math.max(44, Math.min(1200, Math.ceil(en)));
    }
    function hepsiniDaralt() {
        Array.from(headers.children).forEach(th => { if (th.dataset.col !== SABIT) tercih.genislik[th.dataset.col] = icerikGenisligi(th.dataset.col); });
        genislikUygula(); tercihKaydet();
        setStatus('Sütunlar içeriğe göre daraltıldı.');
    }
    Array.from(headers.children).forEach(th => {
        if (th.dataset.col === SABIT) return;
        const tutac = document.createElement('i'); tutac.className = 'pf-rs'; tutac.title = 'Sürükleyin: genişlik · Çift tık: tüm sütunları içeriğe göre daralt'; th.appendChild(tutac);
        tutac.addEventListener('dblclick', event => { event.stopPropagation(); hepsiniDaralt(); });
        tutac.addEventListener('pointerdown', event => {
            if (event.button !== 0) return;
            event.preventDefault(); event.stopPropagation();
            const x0 = event.clientX, w0 = th.getBoundingClientRect().width, col = th.dataset.col;
            tutac.setPointerCapture(event.pointerId); document.body.classList.add('pf-boyutlaniyor');
            const hareket = e => { tercih.genislik[col] = Math.max(44, Math.min(1200, Math.round(w0 + e.clientX - x0))); genislikUygula(); };
            const bitti = () => { tutac.removeEventListener('pointermove', hareket); tutac.removeEventListener('pointerup', bitti); tutac.removeEventListener('pointercancel', bitti); document.body.classList.remove('pf-boyutlaniyor'); tercihKaydet(); };
            tutac.addEventListener('pointermove', hareket); tutac.addEventListener('pointerup', bitti); tutac.addEventListener('pointercancel', bitti);
        });
    });
    const sutunDialog = document.getElementById('recSutunDialog');
    const sutunListe = document.getElementById('recSutunListe');
    const gizliStil = document.getElementById('recGizliStil') || document.head.appendChild(document.createElement('style'));   // v764: gizli sütunlar sayfayla gizli gelir
    function gizliUygula() {
        gizliStil.textContent = Array.from(gizli).map(c => `#recTable [data-col="${c}"]{display:none}`).join('');
        genislikUygula();
        if (selectedCell && gizli.has(selectedCell.dataset.col)) selectCell(ilkHucre(selectedCell.parentElement));
    }
    const mevcutSutunlar = () => Array.from(headers.children).map(th => th.dataset.col).filter(c => c !== SABIT);
    (tercih.gizli || []).filter(c => mevcutSutunlar().includes(c)).forEach(c => gizli.add(c));
    if (gizli.size >= mevcutSutunlar().length) gizli.clear();
    function sutunListeCiz() {
        sutunListe.innerHTML = '';
        const toplam = mevcutSutunlar().length;
        Array.from(headers.children).forEach(th => {
            const col = th.dataset.col;
            if (col === SABIT) return;
            const satir = document.createElement('label'); satir.className = 'pf-sutun-satir';
            const kutu = document.createElement('input'); kutu.type = 'checkbox'; kutu.checked = !gizli.has(col);
            kutu.disabled = kutu.checked && toplam - gizli.size <= 1;
            kutu.addEventListener('change', () => {
                if (kutu.checked) gizli.delete(col); else gizli.add(col);
                tercih.gizli = Array.from(gizli); gizliUygula(); tercihKaydet(); sutunListeCiz();
            });
            const ad = document.createElement('span'); ad.textContent = th.childNodes[0]?.textContent.trim() || col;
            satir.append(kutu, ad); sutunListe.appendChild(satir);
        });
    }
    function sutunPenceresiAc() { if (!sutunDialog || sutunDialog.open) return; sutunListeCiz(); sutunDialog.showModal(); sutunListe.querySelector('input:not(:disabled)')?.focus(); }
    headers.addEventListener('dblclick', event => { if (event.target.closest('.pf-rs') || event.target.closest('th')?.dataset.col === SABIT) return; event.preventDefault(); sutunPenceresiAc(); });
    document.getElementById('recSutunTamam')?.addEventListener('click', () => sutunDialog.close());
    document.getElementById('recSutunKapat')?.addEventListener('click', () => sutunDialog.close());
    document.getElementById('recSutunHepsi')?.addEventListener('click', () => { gizli.clear(); tercih.gizli = []; gizliUygula(); tercihKaydet(); sutunListeCiz(); });
    siraUygula();
    varsayilanGenislikler();
    gizliUygula();

    // Sütun taşıma: başlığı tutup sürükle (hayalet başlık + mavi bırakma çizgisi; Esc: vazgeç). ▸ sütunu taşınmaz ve önüne bırakılmaz.
    let surukle = null;
    function suruklemeBaslat(th, event) {
        const r = th.getBoundingClientRect();
        const ghost = document.createElement('div');
        ghost.className = 'pf-hayalet'; ghost.textContent = th.childNodes[0]?.textContent || '';
        ghost.style.width = r.width + 'px'; ghost.style.height = r.height + 'px';
        const cizgi = document.createElement('div'); cizgi.className = 'pf-birak';
        document.body.append(ghost, cizgi);
        document.body.classList.add('pf-suruklen');
        const col = th.dataset.col;
        th.classList.add('pf-drag-armed');
        body.querySelectorAll(`td[data-col="${col}"]`).forEach(td => td.classList.add('pf-kol-soluk'));
        surukle = { th, from: Array.from(headers.children).indexOf(th), ghost, cizgi, sinir: 1, dx: event.clientX - r.left, x: event.clientX, raf: 0 };
        setStatus('Sütun taşınıyor — bırakılacak yeri mavi çizgi gösterir, Esc: vazgeç.');
        suruklemeKonum(event.clientX);
        surukleKaydir();
    }
    function suruklemeKonum(x) {
        const d = surukle; if (!d) return;
        d.x = x;
        d.ghost.style.left = (x - d.dx) + 'px'; d.ghost.style.top = (headers.getBoundingClientRect().top) + 'px';
        const tum = Array.from(headers.children);
        const gor = tum.filter(t => !gizli.has(t.dataset.col) && t.dataset.col !== SABIT).map(t => ({ i: tum.indexOf(t), r: t.getBoundingClientRect() }));
        let b = gor[gor.length - 1].i + 1, cx = gor[gor.length - 1].r.right;
        for (const g of gor) { if (x < g.r.left + g.r.width / 2) { b = g.i; cx = g.r.left; break; } }
        d.sinir = Math.max(1, b);
        const w = wrap.getBoundingClientRect();
        d.cizgi.style.left = (Math.max(w.left, Math.min(w.right - 3, cx)) - 1) + 'px';
        d.cizgi.style.top = w.top + 'px'; d.cizgi.style.height = wrap.clientHeight + 'px';
    }
    function surukleKaydir() {
        const d = surukle; if (!d) return;
        const w = wrap.getBoundingClientRect();
        if (d.x > w.right - 50) wrap.scrollLeft += 14; else if (d.x < w.left + 50) wrap.scrollLeft -= 14;
        suruklemeKonum(d.x);
        d.raf = requestAnimationFrame(surukleKaydir);
    }
    function suruklemeBitir(uygula) {
        const d = surukle; if (!d) return;
        cancelAnimationFrame(d.raf); surukle = null;
        d.ghost.remove(); d.cizgi.remove();
        document.body.classList.remove('pf-suruklen');
        d.th.classList.remove('pf-drag-armed');
        body.querySelectorAll('.pf-kol-soluk').forEach(td => td.classList.remove('pf-kol-soluk'));
        const hedef = d.sinir > d.from ? d.sinir - 1 : d.sinir;
        if (uygula && hedef !== d.from) { moveColumn(d.from, hedef); siraKaydet(); setStatus('Sütun sırası kaydedildi.'); }
        else setStatus(uygula ? '' : 'Sütun taşıma vazgeçildi.');
    }
    headers.addEventListener('pointerdown', event => {
        if (event.button !== 0 || event.target.closest('.pf-rs')) return;
        const th = event.target.closest('th[data-col]'); if (!th || th.dataset.col === SABIT) return;
        const x0 = event.clientX, y0 = event.clientY, dokunmatik = event.pointerType !== 'mouse';
        let basladi = false;
        const temizle = () => { clearTimeout(holdTimer); window.removeEventListener('pointermove', hareket); window.removeEventListener('pointerup', bitti); window.removeEventListener('pointercancel', iptal); window.removeEventListener('keydown', tus, true); };
        const hareket = e => {
            if (!basladi) {
                if (dokunmatik) { if (Math.abs(e.clientX - x0) > 10 || Math.abs(e.clientY - y0) > 10) temizle(); return; }
                if (Math.abs(e.clientX - x0) < 6) return;
                basladi = true; suruklemeBaslat(th, e); return;
            }
            e.preventDefault(); suruklemeKonum(e.clientX);
        };
        const bitti = () => { temizle(); suruklemeBitir(true); };
        const iptal = () => { temizle(); suruklemeBitir(false); };
        const tus = e => { if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); iptal(); } };
        if (dokunmatik) holdTimer = window.setTimeout(() => { basladi = true; suruklemeBaslat(th, { clientX: x0, clientY: y0 }); }, 380);
        window.addEventListener('pointermove', hareket); window.addEventListener('pointerup', bitti); window.addEventListener('pointercancel', iptal); window.addEventListener('keydown', tus, true);
    });
    headers.addEventListener('contextmenu', event => { if (surukle) event.preventDefault(); });

    // Başlangıç tarihi değişince liste kendiliğinden yenilenir (Getir düğmesi yok).
    const filtre = document.getElementById('recFiltre');
    filtre?.querySelector('input[name="baslangic"]')?.addEventListener('change', () => { if (filtre.reportValidity()) filtre.requestSubmit(); });
    { const first = visibleRows()[0]; if (first) selectCell(ilkHucre(first)); }
    // Sayfa pencere yüksekliğine ölçeklenir: tablo kalan alanı doldurur.
    function fitPage() {
        const top = page.getBoundingClientRect().top + window.scrollY;
        if (window.innerWidth < 768) {
            const probe = document.createElement('div');
            probe.style.cssText = 'position:fixed;left:-9999px;bottom:0;height:0;padding-bottom:calc(var(--bn-h, 0px) + env(safe-area-inset-bottom, 0px))';
            document.body.appendChild(probe);
            const alt = parseFloat(getComputedStyle(probe).paddingBottom) || 0;
            probe.remove();
            page.style.height = Math.max(240, window.innerHeight - top - alt - 8) + 'px';
            return;
        }
        page.style.height = Math.max(320, window.innerHeight - top - 12) + 'px';
    }
    fitPage();
    window.addEventListener('resize', fitPage);
    window.addEventListener('load', fitPage);
    wrap.addEventListener('click', event => { if (!event.target.closest('a, button, tr[data-palet-pencere]')) wrap.focus({ preventScroll: true }); });

    // v707: SEBO'dan / başka kullanıcıdan gelen değişiklik kendiliğinden listeye düşer (assets/canli-liste.js).
    canli = window.canliListe?.({
        body, baslik: headers, satir: 'tr.rec-main-row', iz: page.dataset.canliIz, anahtar: tr => tr.dataset.recordId,
        sayac: () => 0, mesgul: () => !!surukle, atla: () => false,
        depo: page.dataset.canliDepo, durdu: setStatus,
        uygulandi: s => {
            const alt = document.getElementById('recAlt'); if (alt && alt.innerHTML !== s.alt) alt.innerHTML = s.alt;
            if (!s.eklenen && !s.silinen && !s.degisen.length) return;
            detayOnbellek.clear();
            s.degisen.forEach(row => {   // değişen satırın alt listesi yeniden istenir; açıksa hemen
                const det = detaySatiri(row); if (!det) return;
                const acik = !det.hidden; det.remove(); detayBekleyen.delete(row.dataset.recordId);
                if (acik) detayAcKapa(row);
            });
            filtreUygula(true);
            if (selectedCell && (!selectedCell.isConnected || selectedCell.parentElement.hidden)) {   // seçim başka satıra kaymaz
                selectedCell.classList.remove('pf-cell-selected'); selectedCell.parentElement?.classList.remove('pf-row-selected');
                selectedCell = null;
                setStatus('Seçili satır listeden çıktı; yeniden satır seçin.');
            }
        },
    });
})();
