(function () {
    'use strict';
    const page = document.getElementById('pfPage');
    const table = document.getElementById('pfTable');
    const body = document.getElementById('pfBody');
    if (!page || !table || !body) return;
    const wrap = document.getElementById('pfTableWrap');
    const dialog = document.getElementById('pfDialog');
    const form = document.getElementById('pfForm');
    const status = document.getElementById('pfStatus');
    const empty = document.getElementById('pfEmpty');
    let selectedCell = null;
    let editor = null;
    let holdTimer = 0;
    const gizli = new Set();   // kullanıcının gizlediği sütunlar (data-col)
    // v550: yetki bayrakları sunucudan (data-izin-*): ekle / duzelt / sil / mus (yeni müstahsil kartı = cari ekle). Yönetici hepsi "1". Asıl koruma sunucuda.
    const izin = ad => (page.dataset['izin' + ad] ?? '1') !== '0';
    const gorHuc = row => Array.from(row.children).filter(c => !gizli.has(c.dataset.col));
    const ilkHucre = row => gorHuc(row)[0] || row.children[0];
    const editable = new Set(['parti_no', 'firma', 'kasa_adeti', 'brut_kg', 'dara_kg', 'aciklama1', 'aciklama2']);   // v612: palet yalnız Düzelt penceresinden (stok kartı)

    let islemSayaci = 0, islemSuruyor = 0;   // v707: istek sürerken yerel işlem olursa canlı yanıt atılır
    async function send(action, data) {
        islemSayaci++; islemSuruyor++;
        try { return await gonder(action, data); } finally { islemSayaci++; islemSuruyor--; }
    }
    async function gonder(action, data) {
        const fd = new FormData();
        fd.append('csrf', page.dataset.csrf || '');
        fd.append('pf_action', action);
        Object.entries(data || {}).forEach(([key, value]) => fd.append(key, value == null ? '' : String(value)));
        const response = await fetch(location.href, { method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' } });
        const result = await response.json().catch(() => ({ ok: false, error: 'Sunucudan geçerli yanıt alınamadı.' }));
        if (!response.ok || !result.ok) throw new Error(result.error || 'İşlem tamamlanamadı.');
        return result;
    }

    function cells() { return Array.from(body.querySelectorAll('td.pf-cell')); }
    function visibleRows() { return Array.from(body.querySelectorAll('tr')).filter(row => !row.hidden); }
    function selectCell(cell) {
        if (!cell || cell.tagName !== 'TD') return;
        // v680 (kasma): her ok tuşunda tüm tabloyu taramak yerine yalnız önceki seçimi temizle
        if (selectedCell && selectedCell !== cell) { selectedCell.classList.remove('pf-cell-selected'); selectedCell.parentElement?.classList.remove('pf-row-selected'); }
        else if (!selectedCell) {
            body.querySelectorAll('.pf-cell-selected').forEach(node => node.classList.remove('pf-cell-selected'));
            body.querySelectorAll('.pf-row-selected').forEach(node => node.classList.remove('pf-row-selected'));
        }
        cell.classList.add('pf-cell-selected');
        cell.parentElement.classList.add('pf-row-selected');
        selectedCell = cell;
        refreshTotals();
    }
    function selectionPosition() {
        if (!selectedCell) return [0, 0];
        return [visibleRows().indexOf(selectedCell.parentElement), gorHuc(selectedCell.parentElement).indexOf(selectedCell)];
    }
    function moveSelection(rowDelta, colDelta) {
        const rows = visibleRows();
        if (!rows.length) return;
        if (!selectedCell) { const h = ilkHucre(rows[0]); selectCell(h); h.scrollIntoView({ block: 'nearest', inline: 'nearest' }); return; }
        let [ri, ci] = selectionPosition();
        ri = Math.max(0, Math.min(rows.length - 1, ri + rowDelta));
        const hucreler = gorHuc(rows[ri]);
        ci = Math.max(0, Math.min(Math.max(0, hucreler.length - 1), ci + colDelta));
        const target = hucreler[ci] || rows[ri].children[0];
        selectCell(target);
        target.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    }
    function getValue(cell) { return cell?.dataset.value ?? ''; }
    function setStatus(message, hata) { if (!status) return; status.textContent = message; status.classList.toggle('pf-status-uyari', hata === true); }
    const uyar = message => setStatus(message, true);   // iş YAPILMADI: neden gözden kaçmasın
    function formatNumber(value, decimals) { return Number(value || 0).toLocaleString('tr-TR', { minimumFractionDigits: decimals, maximumFractionDigits: decimals }); }
    function parseDecimal(value) {
        let s = String(value ?? '').replace(/[\s\u00a0]/g, '');
        const comma = s.includes(','); const dot = s.includes('.');
        if (comma && dot) s = s.lastIndexOf('.') > s.lastIndexOf(',') ? s.replace(/,/g, '') : s.replace(/\./g, '').replace(',', '.');
        else if (comma) s = s.replace(',', '.');
        const n = Number(s);
        return Number.isFinite(n) ? n : 0;
    }
    function fmt0(value) { return Math.round(Number(value) || 0).toLocaleString('tr-TR'); }
    // v680 (kasma): parti toplamı yalnız parti değişince ya da satırlar değişince (toplamKirli) yeniden hesaplanır;
    // aynı partide ok tuşuyla gezerken binlerce satır yeniden taranmaz.
    let toplamParti = null;
    function toplamKirli() { toplamParti = null; }
    function refreshTotals() {
        const set = (key, text) => { const el = document.querySelector(`[data-sum="${key}"]`); if (el) el.textContent = text; };
        const cell = selectedCell;
        if (!cell) { toplamParti = null; partiNo++; set('parti', '—'); ['palet', 'adet', 'brut', 'dara', 'net'].forEach(k => set(k, '0')); set('ort', '0'); return; }
        const parti = cell.parentElement.querySelector('[data-col="parti_no"]')?.dataset.value ?? '';
        if (toplamParti === parti) return;
        toplamParti = parti;
        if (toplamTam !== parti || !kismi()) toplamYaz(Array.from(body.querySelectorAll('tr')), parti);   // bütün sayfaların toplamı yazılıyken araya eksik toplam girmez
        partiSatirlariIste(parti);
    }
    function toplamYaz(satirlar, parti) {
        const set = (key, text) => { const el = document.querySelector(`[data-sum="${key}"]`); if (el) el.textContent = text; };
        let palet = 0, adet = 0, brut = 0, dara = 0, net = 0;
        satirlar.forEach(row => {
            if ((row.querySelector('[data-col="parti_no"]')?.dataset.value ?? '') !== parti) return;
            if (row.dataset.silme) return;   // v755: iptal edilen / edilmekte olan fiş toplama girmez
            const num = name => parseDecimal(row.querySelector(`[data-col="${name}"]`)?.dataset.value);
            palet++; adet += num('kasa_adeti'); brut += num('brut_kg'); dara += num('dara_kg'); net += num('net_kg');
        });
        set('parti', parti || '—'); set('palet', fmt0(palet)); set('adet', fmt0(adet));
        set('brut', fmt0(brut)); set('dara', fmt0(dara)); set('net', fmt0(net));
        set('ort', adet > 0 ? (brut / adet).toLocaleString('tr-TR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) : '0');
    }
    // Liste birden çok sayfaysa (ya da sunucuda süzülmüşse) ekrandaki satırlar partinin tamamı olmayabilir: alt toplamlar ve parti penceresi
    // partinin BÜTÜN satırlarını sunucudan ister. Tek sayfada istek yapılmaz.
    const kismi = () => suzSunucu || !!document.querySelector('#pfAlt .pf-sayfalama');
    const suzSunucu = Object.keys(window.PALET_FISLERI?.suz || {}).length > 0;   // Bul süzgeci adreste (?k[sütun]=mod:metin)
    let partiNo = 0, partiZaman = 0, toplamTam = null;   // toplamTam: bütün sayfaların toplamı yazılı olan parti
    async function tumSatirlar(parti) {
        const u = new URL(location.href); u.hash = '';
        u.searchParams.delete('sayfa'); u.searchParams.set('tum', '1'); u.searchParams.set('canli_depo', page.dataset.canliDepo || '');
        if (parti !== undefined) u.searchParams.set('parti', parti);
        const y = await fetch(u, { headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }, cache: 'no-store' });
        const r = y.ok && !y.redirected ? await y.json().catch(() => null) : null;
        if (!r || !r.ok) throw new Error(r?.error || 'Listenin tamamı alınamadı. Sayfayı yenileyip yeniden deneyin.');
        const t = document.createElement('template'); t.innerHTML = '<table><tbody>' + r.html + '</tbody></table>';
        return Array.from(t.content.querySelectorAll('tr'));
    }
    function partiSatirlariIste(parti) {
        window.clearTimeout(partiZaman); const no = ++partiNo;
        if (toplamTam !== parti) toplamTam = null;
        if (!kismi()) return;
        partiZaman = window.setTimeout(async () => {   // ok tuşuyla gezerken her satır için istek yapılmaz
            try { const s = await tumSatirlar(parti); if (no === partiNo && toplamParti === parti) { toplamYaz(s, parti); toplamTam = parti; } }
            catch (_) { if (no === partiNo) { toplamKirli(); toplamTam = null; toplamYaz(Array.from(body.querySelectorAll('tr')), parti); uyar('Parti toplamı alınamadı; alttaki toplamlar yalnız bu sayfadaki fişlerindir.'); } }   // sonraki seçimde yeniden denenir
        }, 250);
    }
    function rowData(row) {
        const get = name => row.querySelector(`[data-col="${name}"]`)?.dataset.value ?? '';
        return { id: row.dataset.id, firma: get('firma'), parti_no: get('parti_no'), kasa_adeti: get('kasa_adeti'), brut_kg: get('brut_kg'), dara_kg: get('dara_kg'), aciklama1: get('aciklama1'), aciklama2: get('aciklama2') };
    }

    function beginEdit(cell) {
        if (!cell || !editable.has(cell.dataset.col) || editor) return;
        if (iptalEngel(cell.parentElement)) return;
        selectCell(cell);
        const row = cell.parentElement;
        const col = cell.dataset.col;
        const oldValue = getValue(cell);
        const input = document.createElement('input');
        input.type = (col === 'kasa_adeti') ? 'number' : 'text';
        if (col === 'kasa_adeti') { input.min = '0'; input.step = '1'; input.inputMode = 'numeric'; }
        if (['brut_kg', 'dara_kg'].includes(col)) input.inputMode = 'decimal';
        input.value = oldValue;
        input.className = 'pf-editor';
        input.setAttribute('aria-label', cell.dataset.col);
        cell.textContent = '';
        cell.classList.add('pf-editing');
        cell.appendChild(input);
        editor = { cell, row, col, input, oldValue };
        input.focus();
        if (input.select) input.select();
    }

    async function finishEdit(save, nextCol) {
        if (!editor) return;
        const current = editor;
        editor = null;
        if (!save) {
            current.cell.classList.remove('pf-editing');
            current.cell.textContent = displayValue(current.col, current.oldValue);
            setTimeout(() => current.cell.dataset.value = current.oldValue, 0);
            return;
        }
        const data = rowData(current.row);
        const value = current.input.value;
        data[current.col] = value;
        current.cell.classList.remove('pf-editing');
        current.cell.textContent = value;
        current.cell.dataset.value = value;
        try {
            await send('save', data);
            current.cell.dataset.value = value;
            current.cell.textContent = displayValue(current.col, value);
            current.cell.title = value;
            if (['firma', 'parti_no'].includes(current.col)) {
                body.querySelectorAll(`tr[data-record-id="${CSS.escape(current.row.dataset.recordId)}"]`).forEach(sibling => {
                    const target = sibling.querySelector(`[data-col="${current.col}"]`);
                    if (target) { target.dataset.value = value; target.textContent = value; }
                });
            }
            if (['brut_kg', 'dara_kg'].includes(current.col)) {
                const brut = parseDecimal(current.row.querySelector('[data-col="brut_kg"]').dataset.value);
                const dara = parseDecimal(current.row.querySelector('[data-col="dara_kg"]').dataset.value);
                const net = Math.max(0, brut - dara);
                const netCell = current.row.querySelector('[data-col="net_kg"]');
                netCell.dataset.value = String(net);
                netCell.textContent = displayValue('net_kg', net);
            }
            if (current.col === 'firma' || current.col === 'parti_no') {
                const pno = current.row.querySelector('[data-col="parti_no"]')?.dataset.value || '';
                const firma = current.row.querySelector('[data-col="firma"]')?.dataset.value || '';
                body.querySelectorAll(`tr[data-record-id="${CSS.escape(current.row.dataset.recordId)}"]`).forEach(sibling => {
                    const hucre = c => sibling.querySelector(`[data-col="${c}"]`);
                    sibling.dataset.search = [hucre('belge_no')?.dataset.value || 'bekliyor', pno, hucre('palet_adi')?.textContent || '', firma, sibling.dataset.urun || ''].join(' ').toLocaleLowerCase('tr-TR');
                });
            }
            toplamKirli();
            if (['kasa_adeti', 'brut_kg', 'dara_kg'].includes(current.col)) refreshTotals();
            setStatus('Değişiklik kaydedildi.');
            selectCell(current.cell);
        } catch (error) {
            current.cell.textContent = displayValue(current.col, current.oldValue);
            current.cell.dataset.value = current.oldValue;
            setStatus(error.message);
            current.cell.focus();
        }
        if (nextCol) moveSelection(0, 1);
    }
    function displayValue(col, value) {
        if (['kasa_adeti'].includes(col)) return Number(value || 0).toLocaleString('tr-TR');
        if (['brut_kg', 'dara_kg', 'net_kg'].includes(col)) return Number(value || 0).toLocaleString('tr-TR', { minimumFractionDigits: 0, maximumFractionDigits: 0 });
        return value;
    }

    body.addEventListener('click', event => {
        const cell = event.target.closest('td.pf-cell');
        if (cell && !editor) selectCell(cell);
    });
    // Satıra çift tık: Düzelt penceresi (hücre içinde düzenleme YOK).
    body.addEventListener('dblclick', event => {
        const cell = event.target.closest('td.pf-cell');
        if (!cell) return;
        selectCell(cell);
        openDialog('duzelt');
    });
    body.addEventListener('keydown', event => {
        if (!editor) return;
        if (event.key === 'Escape') { event.preventDefault(); finishEdit(false); }
        else if (event.key === 'Enter') { event.preventDefault(); finishEdit(true, true); }
        else if (event.key === 'Tab') { event.preventDefault(); finishEdit(true, true); }
    });

    function seciliSatir() { return selectedCell ? selectedCell.parentElement : null; }
    function sayacDegis(delta) {
        const sayac = document.getElementById('pfCount');
        if (sayac) sayac.textContent = Math.max(0, Number(String(sayac.textContent).replace(/\./g, '')) + delta).toLocaleString('tr-TR');
    }
    // Çoğalt: seçili satır hemen kopyalanır (yeni belge no) ve kopya Düzelt penceresinde açılır;
    // gerekirse değiştirip Güncelle ile kaydedilir, kapatılırsa kopya olduğu gibi kalır.
    // v685: Belge No = SEBO belge no; SEBO henüz numara vermediyse "bekliyor".
    function belgeAdi(no) { return no && no !== 'bekliyor' ? `${no} numaralı palet fişi` : 'Belge numarası beklenen palet fişi'; }
    async function coglat() {
        const row = seciliSatir();
        if (!izin('Ekle')) { setStatus('Çoğaltma için yetkiniz yok.'); return; }
        if (!row) { uyar('Önce çoğaltılacak satırı seçin.'); return; }
        if (dialog?.open) return;
        if (pfMinimized) { openDialog('duzelt'); return; }
        if (iptalEngel(row)) return;
        try {
            const r = await send('duplicate', { id: row.dataset.id });
            satirEkle(r.row);
            nextBelge = r.next_belge || nextBelge;
            setStatus(`Fiş kopyalandı (Belge No birkaç saniye içinde gelir); gerekirse düzeltip Güncelle'ye basın.`);
            openDialog('duzelt');
            if (!dialog?.open) seboTaslakGonder(body.querySelector(`tr[data-id="${r.row.id}"]`));
        } catch (error) { uyar(error.message); }
    }
    // v706: kopya SEBO'ya pencere kaydedilince (save) ya da değiştirilmeden kapatılınca gider; değiştirilecek kopya eski değerlerle gitmez.
    async function seboTaslakGonder(tr) {
        if (!tr || tr.dataset.seboTaslak !== '1') return;
        tr.dataset.seboTaslak = '';
        try {
            const r = await send('sebo_gonder', { id: tr.dataset.id });
            satirOznitelik(tr, r.row);
            const td = tr.querySelector('[data-col="islem"]');
            if (td) { td.dataset.value = r.row.islem; td.textContent = r.row.islem; }
        } catch (error) { uyar(`Kopya kaydedilemedi: ${error.message}`); }
    }
    // Sil SEBO'daki gibi iki adımdır (v755). 1. Sil (onaylanınca): SEBO'ya bağlı fiş SEBO'da İPTAL edilir ve listede KIRMIZI kalır
    // (sayfa yenilense de; durum sunucudan gelir: data-silme). 2. Sil (kırmızı İptal satırında, onaylanınca): SEBO'dan da silinir, kayıt 30 gün
    // çöp kutusunda durur. SEBO'ya bağlı olmayan fiş: ilk basış satırı kırmızı işaretler, ikinci basış Sil · Geri Al · İptal penceresini açar
    // (bu işaret yalnız ekrandadır). Pencere açıkken Enter / Delete / F3 = Sil, Esc = Vazgeç.
    const silDialog = document.getElementById('pfSilDialog');
    let silHedef = null, silMod = '';
    const silmeDurumu = row => row?.dataset.silme || '';
    // Silinemezse neden pencerenin İÇİNDE yazar ve pencere açık kalır
    function silHata(metin) { const el = document.getElementById('pfSilHata'); if (el) el.textContent = metin || ''; }
    function silPencere(row, mod) {
        silHedef = row; silMod = mod;
        const belge = row.querySelector('[data-col="belge_no"]')?.textContent.trim();
        const ozet = ['parti_no', 'firma', 'brut_kg'].map(c => row.querySelector(`[data-col="${c}"]`)?.textContent.trim()).filter(Boolean).join(' · ');
        const seboBagli = mod === 'iptal';
        const geriAl = document.getElementById('pfSilGeriAl');
        if (geriAl) geriAl.hidden = mod !== 'yerel';
        const baslik = silDialog.querySelector('h2');
        if (baslik) baslik.textContent = mod === 'kalici' ? 'Palet fişi kalıcı silinsin mi?' : 'Palet fişi silinsin mi?';
        const metin = document.getElementById('pfSilMetin');
        metin.innerHTML = '';
        const b = document.createElement('b'); b.textContent = belgeAdi(belge);
        const ek = mod === 'kalici'
            ? " kalıcı silinir. Kayıt 30 gün çöp kutusunda durur."
            : (seboBagli ? " iptal edilir ve listede kırmızı kalır. Kalıcı silmek için kırmızı satırda Sil'e yeniden basın." : ' silinir. Bu işlem geri alınamaz.');
        metin.append(b, ek + (ozet ? ' (' + ozet + ')' : ''));
        silHata(mod === 'kalici' ? wrap.dataset.silEngel : '');   // köprü programı ikinci Sil için eski: neden baştan görünür (son söz yine sunucuda)
        silDialog.showModal();
        document.getElementById('pfSilOnay')?.focus();
    }
    async function sil() {
        const row = seciliSatir();
        if (!izin('Sil')) { uyar('Silme için yetkiniz yok.'); return; }
        if (!row) { uyar('Önce silinecek satırı seçin.'); return; }
        if (silDialog?.open) return;
        const belge = row.querySelector('[data-col="belge_no"]')?.textContent.trim();
        const durum = silmeDurumu(row);
        if (durum === 'iptal_bekliyor') { uyar(`${belgeAdi(belge)} iptal ediliyor. Kalıcı silmek için birkaç saniye sonra Sil'e yeniden basın.`); return; }
        if (durum === 'sil_bekliyor') { uyar(`${belgeAdi(belge)} siliniyor; birkaç saniye içinde listeden kalkar.`); return; }
        if (durum === 'iptal') { silPencere(row, 'kalici'); return; }
        if (wrap.dataset.seboIptal && row.querySelector('[data-col="sebo_ref"]')?.dataset.value) { silPencere(row, 'iptal'); return; }   // SEBO'ya yazma kapalıysa eski davranış (yalnız bizde silinir)
        if (!row.classList.contains('pf-row-silinecek')) {
            row.classList.add('pf-row-silinecek');
            setStatus(`${belgeAdi(belge)} silinmek üzere işaretlendi — silmek için Sil'e tekrar basın.`);
            return;
        }
        silPencere(row, 'yerel');
    }
    function satirKaldir(row) {
        const secili = row === seciliSatir();
        const komsuBul = yon => { let r = row[yon]; while (r && r.hidden) r = r[yon]; return r; };   // Bul'un gizlediği satır seçilmez
        const komsu = komsuBul('nextElementSibling') || komsuBul('previousElementSibling');
        row.remove(); sayacDegis(-1); toplamKirli();
        if (secili) { selectedCell = null; if (komsu) selectCell(ilkHucre(komsu)); else refreshTotals(); }
        else refreshTotals();
        empty.hidden = body.children.length > 0;
    }
    function silmeIsaretle(row, durum, islem) {
        row.dataset.silme = durum; row.classList.add('pf-row-silinecek');
        const td = row.querySelector('[data-col="islem"]');
        if (td && islem) { td.dataset.value = islem; td.textContent = islem; }
        toplamKirli(); refreshTotals();   // kırmızı satır toplama girmez
    }
    async function silOnayla() {
        const row = silHedef; if (!row) return;
        const dugme = document.getElementById('pfSilOnay');
        if (dugme?.disabled) return;   // istek sürerken ikinci onay yok
        const mod = silMod;
        const belge = row.querySelector('[data-col="belge_no"]')?.textContent.trim();
        if (dugme) dugme.disabled = true;
        silHata('');
        try {
            if (mod === 'kalici') {
                await send('kalici_sil', { rid: row.dataset.recordId });
                silmeIsaretle(row, 'sil_bekliyor', "İptal · Siliniyor");
                setStatus(`${belgeAdi(belge)} siliniyor; birkaç saniye içinde listeden kalkar ve 30 gün çöp kutusunda durur.`);
            } else {
                const sonuc = await send('delete', { id: row.dataset.id, iz: row.dataset.iz || '' });
                if (sonuc.sebo_iptal) {
                    silmeIsaretle(row, 'iptal_bekliyor', sonuc.islem || "İptal ediliyor");
                    setStatus(`${belgeAdi(belge)} iptal ediliyor; satır kırmızı kalır. Kalıcı silmek için birkaç saniye sonra Sil'e yeniden basın.`);
                } else {
                    satirKaldir(row);
                    setStatus(`${belgeAdi(belge)} silindi.`);
                }
            }
            if (silHedef === row) silDialog.close();
        } catch (error) {
            uyar(error.message);
            if (silDialog.open && silHedef === row) silHata(error.message);
        } finally { if (dugme) { dugme.disabled = false; if (silDialog.open) dugme.focus(); } }
    }
    document.getElementById('pfSilOnay')?.addEventListener('click', silOnayla);
    document.getElementById('pfSilGeriAl')?.addEventListener('click', () => {
        if (silHedef && !silmeDurumu(silHedef)) { silHedef.classList.remove('pf-row-silinecek'); setStatus('Silme geri alındı.'); }
        silHedef = null; silDialog.close();
    });
    document.getElementById('pfSilIptal')?.addEventListener('click', () => { silHedef = null; silDialog.close(); });
    silDialog?.addEventListener('keydown', event => {
        if (event.key === 'Delete' || event.key === 'F3') { event.preventDefault(); if (!event.repeat) silOnayla(); }
    });
    silDialog?.addEventListener('close', () => { silHedef = null; silMod = ''; });
    // İptal edilmiş (kırmızı) fiş düzeltilmez, çoğaltılmaz (SEBO'da da öyle)
    function iptalEngel(row) {
        const d = silmeDurumu(row);
        if (!d) return false;
        uyar(d === 'iptal_bekliyor' ? "Bu fiş iptal ediliyor; değiştirilemez." : "Bu fiş iptal edilmiş; değiştirilemez, yalnız kalıcı silinebilir.");
        return true;
    }
    wrap.addEventListener('keydown', event => {
        if (editor || event.target.matches('input,select,textarea')) return;
        if (event.key === 'ArrowDown') { event.preventDefault(); moveSelection(1, 0); }
        else if (event.key === 'ArrowUp') { event.preventDefault(); moveSelection(-1, 0); }
        else if (event.key === 'ArrowRight' || event.key === 'Tab') { event.preventDefault(); moveSelection(0, 1); }
        else if (event.key === 'ArrowLeft') { event.preventDefault(); moveSelection(0, -1); }
        else if (event.key === 'c' && event.ctrlKey && selectedCell) {
            event.preventDefault();
            navigator.clipboard?.writeText(getValue(selectedCell)).then(() => setStatus('Hücre panoya kopyalandı.')).catch(() => setStatus('Pano erişimi için HTTPS gerekir.'));
        }
    });

    // Satır tuşları F2 gibi sayfanın her yerinde çalışır (tablo odakta olmasa da: sayfa yeni açıldı, düğmeye basıldı, pencere kapandı).
    document.addEventListener('keydown', event => {
        if (event.defaultPrevented || editor || dialog?.open || document.querySelector('dialog[open]')) return;
        if (event.target.closest?.('input,select,textarea,[contenteditable="true"]')) return;
        const yalin = !event.ctrlKey && !event.altKey && !event.metaKey && !event.shiftKey;   // Alt+F4 / Ctrl+F4 tarayıcınındır
        const is = yalin && (event.key === 'F3' || event.key === 'Delete') ? sil : yalin && event.key === 'F4' ? () => openDialog('duzelt')
            : event.ctrlKey && event.shiftKey && event.key.toLowerCase() === 'd' ? coglat : null;
        if (!is) return;
        event.preventDefault();   // F3 tarayıcının kendi aramasını açmasın
        if (!event.repeat) is();
    });

    // ───────── Ekle penceresi (kantar girişi) ─────────
    const L = () => window.PALET_FISLERI?.listeler || {};
    const trUp = v => String(v ?? '').trim().replace(/\s+/g, ' ').toLocaleUpperCase('tr-TR');
    const PF = () => window.PALET_FISLERI || {};
    // v612: "⚡ Hızlı ekle" — ortak bileşen (assets/hizli_kart.js; sayfaya izin + şema varsa basılır). Yoksa öğe hiç çizilmez.
    const HIZLI = { firma: { tur: 'cari', tip: 'musteri' }, urun: { tur: 'stok', kartTip: 'urun' }, palet: { tur: 'stok', kartTip: 'malzeme', ambalajKod: 'palet' }, kasa: { tur: 'stok', kartTip: 'malzeme', ambalajKod: 'kasa' } };
    function hizliVar(kind) {
        const h = HIZLI[kind];
        if (!h || !window.HizliKart || typeof window.HizliKart.kullanilabilir !== 'function') return false;
        if (h.ambalajKod && !PF().ambalajAktif) return false;
        try { return !!window.HizliKart.kullanilabilir(h.tur); } catch (_) { return false; }
    }
    // Hızlı eklenen stok kartının birim darası ("1,8" biçimi) → sayı
    const daraSayi = v => { const n = Number(String(v ?? '').replace(/\./g, '').replace(',', '.')); return Number.isFinite(n) ? n : 0; };
    const errorBox = document.getElementById('pfFormError');
    const saveBtn = document.getElementById('pfSave');
    const uyari = document.getElementById('pfUyari');
    const netBox = document.getElementById('pfNet');
    // v613: liste boşken açılır kutuda gösterilen bilgi (ürün / palet / kasa = stok kartları)
    const BOS_NOT = {
        urun: 'Stok kartlarında tipi “Ürün” olan aktif kart yok.',
        palet: 'Stok kartlarında ambalaj tipi “Palet” olan aktif kart yok.',
        kasa: 'Stok kartlarında ambalaj tipi “Kasa” olan aktif kart yok.',
    };
    const alanSirasi = ['tarih', 'parti_no', 'firma', 'palet', 'kasa', 'urun', 'mustahsil', 'kasa_adeti', 'brut_kg', 'aciklama1', 'aciklama2'];
    let nextBelge = window.PALET_FISLERI?.sonrakiBelge || 'bekliyor';

    function mesaj(text, ok) { errorBox.textContent = text || ''; errorBox.classList.toggle('pf-ok', !!ok); }

    // Müstahsil için yeni cari kartı: yazma, Cari modülünün TEK ucu cari_kaydet.php üzerinden (kendi yetki + audit kapısıyla).
    async function cariKartEkle(ad) {
        const fd = new FormData();
        fd.append('csrf', page.dataset.csrf || ''); fd.append('islem', 'kart_kaydet'); fd.append('unvan', ad); fd.append('tip', PF().mustahsilTip || 'tedarikci'); fd.append('aktif', '1');   // v612: cari ek şema + 'mustahsil' tipi varsa mustahsil, yoksa tedarikci
        const response = await fetch('cari_kaydet.php', { method: 'POST', body: fd, headers: { 'X-Requested-With': 'fetch', 'Accept': 'application/json' } });
        const r = await response.json().catch(() => ({ ok: false, hata: 'Sunucudan geçerli yanıt alınamadı.' }));
        if (!response.ok || !r.ok) throw new Error(r.hata || 'Cari kartı açılamadı.');
        return { id: Number(r.id), name: ad };
    }

    const fold = v => String(v ?? '')
        .replace(/İ/g, 'i').replace(/I/g, 'i').replace(/Ş/g, 's').replace(/Ğ/g, 'g')
        .replace(/Ü/g, 'u').replace(/Ö/g, 'o').replace(/Ç/g, 'c')
        .replace(/ı/g, 'i').replace(/ş/g, 's').replace(/ğ/g, 'g')
        .replace(/ü/g, 'u').replace(/ö/g, 'o').replace(/ç/g, 'c')
        .toLowerCase().trim();

    // v680 (kasma): kart adlarının arama biçimi bir kez hesaplanır (her tuşta 2000 adı yeniden dönüştürmez)
    const foldOnbellek = new WeakMap();
    function foldAd(x) {
        const c = foldOnbellek.get(x);
        if (c && c.ad === x.name) return c.f;
        const f = fold(x.name);
        foldOnbellek.set(x, { ad: x.name, f });
        return f;
    }

    // İmleç gelince (focus/click) + yazdıkça bul: en son 3 işlem üstte, kalanı alfabetik; listede yoksa müstahsilde "+ ekle", diğerlerinde "⚡ Hızlı ekle"
    function makeCombo(input) {
        const kind = input.dataset.cb;
        const canAdd = kind === 'mustahsil' && izin('Mus');   // yeni müstahsil = cari_kaydet (cari Ekle yetkisi); müşteri/ürün/palet/kasa → Hızlı ekle
        const box = document.createElement('ul');
        box.className = 'pf-cb-list'; box.hidden = true; box.setAttribute('role', 'listbox');
        input.parentElement.appendChild(box);
        let items = [], active = -1, oncekiAktif = -1;
        const kaynak = () => L()[kind] || [];
        function close() { box.hidden = true; active = -1; oncekiAktif = -1; }
        // v680 (kasma): yalnız eski ve yeni etkin satır değişir (tüm listeyi dolaşmaz)
        function updateActive() {
            const lis = box.children;
            if (oncekiAktif >= 0 && lis[oncekiAktif]) lis[oncekiAktif].classList.remove('pf-cb-aktif');
            const li = active >= 0 ? lis[active] : null;
            if (li) { li.classList.add('pf-cb-aktif'); if (typeof li.scrollIntoView === 'function') li.scrollIntoView({ block: 'nearest' }); }
            oncekiAktif = active;
        }
        // Ok tuşları bilgi satırının (seçilemez) üstünden atlar
        function adim(yon) {
            let i = active;
            do { i += yon; } while (i >= 0 && i < items.length && items[i].type === 'bos');
            if (i >= 0 && i < items.length) active = i;
        }
        // Tek dinleyici: liste her çizildiğinde satır başına dinleyici bağlanmaz
        box.addEventListener('pointerdown', e => {
            e.preventDefault();
            const li = e.target.closest('li[data-i]');
            if (!li) return;
            const it = items[Number(li.dataset.i)];
            if (it && it.type !== 'bos') choose(it);
        });
        function draw() {
            box.textContent = '';
            oncekiAktif = active;
            const parca = document.createDocumentFragment();
            items.forEach((it, i) => {
                const li = document.createElement('li');
                li.setAttribute('role', 'option');
                const cls = [];
                if (it.type === 'ekle' || it.type === 'hizli') cls.push('pf-cb-ekle');
                if (it.type === 'hizli') cls.push('pf-cb-hizli');
                if (it.sonBitis) cls.push('pf-cb-son-bitis');
                if (i === active) cls.push('pf-cb-aktif');
                li.className = cls.join(' ');
                li.dataset.i = String(i);
                if (it.type === 'bos') { cls.length = 0; cls.push('pf-cb-bos'); li.className = cls.join(' '); li.setAttribute('aria-disabled', 'true'); li.textContent = it.ad; parca.appendChild(li); return; }
                li.textContent = it.type === 'ekle' ? `+ “${it.ad}” ekle` : it.type === 'hizli' ? `⚡ Hızlı ekle: ${it.ad}` : it.x.name;
                parca.appendChild(li);
            });
            box.appendChild(parca);
            box.hidden = !items.length;
        }
        // v680 (kasma): liste en çok GOSTER_EN satır çizer (1000 müşteri / 2000 ürünün hepsi değil); kalanı için bilgi satırı.
        // Arama kalanların içinde de yapılır, yalnız çizim sınırlıdır.
        const GOSTER_EN = 80;
        function kirp(liste) {
            if (liste.length <= GOSTER_EN) return liste;
            const kalan = liste.length - GOSTER_EN;
            return liste.slice(0, GOSTER_EN).concat([{ type: 'bos', ad: `${kalan.toLocaleString('tr-TR')} kayıt daha — aramayı daraltmak için yazmaya devam edin.` }]);
        }
        function render() {
            if (input.disabled || input.readOnly) { close(); return; }
            const raw = input.value.trim();
            const q = fold(raw);
            const all = kaynak();
            items = [];
            if (!q) {
                let lastRecentIdx = -1;
                const sinir = Math.min(all.length, GOSTER_EN + 1);
                for (let i = 0; i < sinir; i++) {
                    if (all[i].recent) lastRecentIdx = i;
                    items.push({ type: 'var', x: all[i] });
                }
                if (lastRecentIdx >= 0 && lastRecentIdx < items.length - 1) {
                    items[lastRecentIdx].sonBitis = true;
                }
                if (all.length > GOSTER_EN) { items.length = GOSTER_EN; items.push({ type: 'bos', ad: `${(all.length - GOSTER_EN).toLocaleString('tr-TR')} kayıt daha — aramak için yazın.` }); }
                // v613: liste stok kartlarından gelir — boşsa nedenini söyle (seçilemez bilgi satırı)
                if (!all.length && BOS_NOT[kind]) items.push({ type: 'bos', ad: BOS_NOT[kind] + (hizliVar(kind) ? ' Adı yazıp “⚡ Hızlı ekle” ile açabilirsiniz.' : '') });
                active = -1;
            } else {
                const skor = n => n === q ? 0 : n.startsWith(q) ? 1 : 2;
                let tam = false;
                const matched = [];
                for (let idx = 0; idx < all.length; idx++) {
                    const n = foldAd(all[idx]);
                    if (n === q) tam = true;
                    if (n.includes(q)) matched.push({ x: all[idx], idx, s: skor(n) });
                }
                matched.sort((a, b) => (a.s - b.s) || (a.idx - b.idx));
                items = kirp(matched.map(m => ({ type: 'var', x: m.x })));
                if (canAdd && !tam) items.push({ type: 'ekle', ad: trUp(raw) });
                else if (!tam && hizliVar(kind)) items.push({ type: 'hizli', ad: raw.replace(/\s+/g, ' ') });
                active = -1;
            }
            draw();
        }
        function hizliAc(it) {
            const h = HIZLI[kind];
            close();
            const acildi = window.HizliKart.ac({ tur: h.tur, ad: it.ad, tip: h.tip || '', kartTip: h.kartTip || '', ambalajKod: h.ambalajKod || '', acan: input, sonra: kart => {
                const tipId = h.ambalajKod ? Number(PF().ambalajTip?.[h.ambalajKod] || 0) : 0;
                if (h.ambalajKod && tipId && Number(kart.ambalaj_tip_id || 0) !== tipId) { mesaj(`“${kart.ad}” stok kartı açıldı ama ambalaj tipi ${h.ambalajKod === 'palet' ? 'Palet' : 'Kasa'} değil; alana yazılmadı.`); return; }
                if (kind === 'urun' && kart.tip && kart.tip !== 'urun') { mesaj(`“${kart.ad}” stok kartı açıldı ama kart tipi Ürün değil; alana yazılmadı.`); return; }
                const x = { id: Number(kart.id), name: String(kart.ad || it.ad) };
                if (h.ambalajKod) x.unit = daraSayi(kart.birim_dara_kg);
                const list = L()[kind] || (L()[kind] = []);
                if (!list.some(y => y.id === x.id)) list.push(x);
                secimUygula(x);
                mesaj(`“${x.name}” hızlı eklendi — eksikleri kart ekranından tamamlayın.`, true);
                setTimeout(() => siradaki(input), 0);   // bileşen odağı alana geri verdikten sonra bir sonraki alana geç
            } });
            if (!acildi) mesaj('Hızlı ekleme şu an kullanılamıyor.');
        }
        function secimUygula(x) {
            input.value = x.name;
            if (x.id) { input.dataset.id = x.id; input.dataset.ad = x.name; } else { delete input.dataset.id; delete input.dataset.ad; }
            if (x.unit !== undefined) input.dataset.unit = String(Number(x.unit) || 0); else delete input.dataset.unit;
            delete input.dataset.eski;
            daraOtomatik();
        }
        async function choose(it) {
            if (it.type === 'bos') return false;
            if (it.type === 'var') { secimUygula(it.x); close(); return true; }
            if (it.type === 'hizli') { hizliAc(it); return false; }
            try {
                if (kind === 'mustahsil') {
                    const r = await cariKartEkle(it.ad);
                    const list = L().mustahsil; if (list && !list.some(x => x.id === r.id)) list.push({ id: r.id, name: r.name });
                    input.value = r.name; input.dataset.id = r.id; close(); mesaj(`“${r.name}” cari kartı açıldı (tedarikçi).`, true);
                    return true;
                }
                return false;
            } catch (error) { mesaj(error.message); return false; }
        }
        // Uzak arama: müstahsil her zaman; müşteri yalnız peşin liste sınırı dolduysa (v612 firmaUzak).
        const uzak = kind === 'mustahsil' || (kind === 'firma' && !!PF().firmaUzak);
        let mustTimer = null, mustSeq = 0;
        async function mustahsilAra(qRaw) {
            const seq = ++mustSeq;
            try {
                const res = await fetch('palet_fisleri.php?' + (kind === 'firma' ? 'musteri_ara=' : 'mustahsil_ara=') + encodeURIComponent(qRaw), {
                    headers: { 'X-Requested-With': 'XMLHttpRequest' },
                });
                const r = await res.json().catch(() => null);
                if (seq !== mustSeq || !r || !r.ok || !Array.isArray(r.items)) return;
                const list = L()[kind] || (L()[kind] = []);
                r.items.forEach(it => {
                    if (!list.some(x => x.id === it.id)) list.push({ id: it.id, name: it.name });
                });
                if (document.activeElement === input) render();
            } catch (_) { /* ağ hatasında yerel liste/ekleme yine çalışır */ }
        }
        input.addEventListener('focus', render);
        input.addEventListener('click', () => { if (box.hidden) render(); });
        input.addEventListener('input', () => {
            delete input.dataset.id;
            render();
            if (uzak) {
                clearTimeout(mustTimer);
                const qRaw = input.value.trim();
                if (qRaw.length >= 1) mustTimer = setTimeout(() => mustahsilAra(qRaw), 180);
            }
        });
        input.addEventListener('blur', () => setTimeout(close, 150));
        input.addEventListener('keydown', async event => {
            if (box.hidden) {
                if (event.key === 'ArrowDown') { event.preventDefault(); render(); }
                return;
            }
            if (event.key === 'ArrowDown') { event.preventDefault(); adim(1); updateActive(); }
            else if (event.key === 'ArrowUp') { event.preventDefault(); if (active > 0) adim(-1); else if (active < 0) adim(1); updateActive(); }
            else if (event.key === 'Escape') { event.preventDefault(); event.stopPropagation(); close(); }
            else if (event.key === 'Enter' && active >= 0 && items[active]) { event.preventDefault(); event.stopPropagation(); if (await choose(items[active])) siradaki(input); }
        });
    }
    function alan(name) { return form.elements[name]; }
    function siradaki(from) {
        let i = alanSirasi.indexOf(from.name) + 1;
        while (i < alanSirasi.length && (!alan(alanSirasi[i]) || alan(alanSirasi[i]).disabled)) i++;
        const next = alan(alanSirasi[i]);
        if (next) { next.focus(); if (next.select) next.select(); } else submitForm();
    }
    form.querySelectorAll('input[data-cb]').forEach(makeCombo);
    form.addEventListener('keydown', event => {
        const t = event.target;
        if (event.key === 'F10') { event.preventDefault(); submitForm(); return; }
        if (event.key === 'Enter' && t.tagName === 'INPUT' && alanSirasi.includes(t.name) && !event.defaultPrevented) { event.preventDefault(); siradaki(t); }
    });

    function sayi(v) { return parseDecimal(v); }
    // Dara = kasa adedi × kasa darası + palet darası (Yükleme Planı ile aynı formül; tanımlardaki birim dara).
    function tanimBul(kind) {
        const input = alan(kind);
        const girilen = trUp(input.value);
        if (!girilen) return null;
        // Seçili kart (pasif olsa da) ya da eski satırın değişmemiş paleti: kendi birim darası (satırdan / seçimden gelir)
        if ((input.dataset.id || input.dataset.eski) && input.dataset.ad && trUp(input.dataset.ad) === girilen && input.dataset.unit !== undefined) return { unit: Number(input.dataset.unit) || 0 };
        return (L()[kind] || []).find(x => trUp(x.name) === girilen) || null;
    }
    // Seçilen palet / ambalajın birim darası, kutunun yanında gösterilir.
    function birimGoster() {
        const yaz = (kind, ek) => {
            const el = form.querySelector(`[data-birim="${kind}"]`); if (!el) return;
            const u = tanimBul(kind)?.unit;
            const var_ = Number(u) > 0;
            const sayi_ = Number(u).toLocaleString('tr-TR', { maximumFractionDigits: 3 });
            el.textContent = var_ ? `Dara ${sayi_} kg${ek}` : '';
            el.dataset.kisa = var_ ? `${sayi_} kg${ek}` : '';   // dar ekranda "Dara" sözü düşer
            el.hidden = !var_;
        };
        yaz('palet', ''); yaz('kasa', '/adet');
    }
    function daraOtomatik() {
        const adet = Math.max(0, parseInt(alan('kasa_adeti').value, 10) || 0);
        const dara = adet * (Number(tanimBul('kasa')?.unit) || 0) + (Number(tanimBul('palet')?.unit) || 0);
        alan('dara_kg').value = String(Math.round(dara * 1000) / 1000).replace('.', ',');   // ham saklanır (yuvarlama yalnız gösterimde)
        birimGoster();
        hesapla();
    }
    function hesapla() {
        const brut = sayi(alan('brut_kg').value), dara = sayi(alan('dara_kg').value);
        const net = brut - dara;
        netBox.value = fmt0(Math.max(0, net));
        let u = '';
        const daraAsti = brut > 0 && dara > brut;
        if (daraAsti) u = 'Dara, brüt ağırlıktan büyük olamaz.';
        else if (brut > 0) {
            const parti = alan('parti_no').value.trim();
            const ornek = parti ? Array.from(body.querySelectorAll('tr')).filter(r => (r.querySelector('[data-col="parti_no"]')?.dataset.value ?? '') === parti && !r.dataset.silme).map(r => parseDecimal(r.querySelector('[data-col="brut_kg"]')?.dataset.value)).filter(n => n > 0).slice(0, 30) : [];
            if (ornek.length >= 5) {
                const ort = ornek.reduce((s, n) => s + n, 0) / ornek.length;
                if (Math.abs(brut - ort) / ort > 0.4) u = `Dikkat: bu partinin ortalama brütü yaklaşık ${fmt0(ort)} kg; girilen değer çok farklı.`;
            }
        }
        uyari.textContent = u;
        uyari.classList.toggle('pf-uyari-hata', daraAsti);
        saveBtn.disabled = daraAsti;
    }
    ['brut_kg', 'parti_no'].forEach(n => alan(n).addEventListener('input', hesapla));
    ['palet', 'kasa', 'kasa_adeti'].forEach(n => alan(n).addEventListener('input', daraOtomatik));
    // v770: boş rakam kutusunda 0 yazar; içine girilince 0 kaybolur, boş bırakılırsa geri gelir (hesap değişmez: boş = 0)
    ['kasa_adeti', 'brut_kg'].forEach(n => {
        const kutu = alan(n);
        kutu.addEventListener('focus', () => { if (kutu.value !== '' && sayi(kutu.value) === 0) kutu.value = ''; });
        kutu.addEventListener('blur', () => { if (kutu.value.trim() === '') kutu.value = '0'; });
    });

    // ── Windows-tarzı yüzen pencere yönetimi (#pfDialog / #pfWinDock) ──
    const pfWinBar = document.getElementById('pfWinBar');
    const pfWinDock = document.getElementById('pfWinDock');
    const pfMaxBtn = dialog?.querySelector('[data-pf-win-max]');
    const pfDockTitle = document.getElementById('pfWinDockTitle');
    const PF_MIN_W = 380, PF_MIN_H = 340;
    let pfMinimized = false, pfMaximized = false, pfHasRect = false;
    let pfRect = { left: 0, top: 0, width: 0, height: 0 }, pfSavedRect = null;
    if (dialog && typeof dialog.open === 'undefined') {
        Object.defineProperty(dialog, 'open', { get() { return !dialog.hidden; } });
    }
    const pfIsMobile = () => window.innerWidth < 768;
    const pfApplyRect = r => {
        dialog.style.left = Math.round(r.left) + 'px';
        dialog.style.top = Math.round(r.top) + 'px';
        dialog.style.width = Math.round(r.width) + 'px';
        dialog.style.height = Math.round(r.height) + 'px';
    };
    const pfClearRect = () => { dialog.style.left = dialog.style.top = dialog.style.width = dialog.style.height = ''; };
    const pfClampRect = r => {
        const vw = window.innerWidth, vh = window.innerHeight;
        const minW = Math.min(PF_MIN_W, Math.max(320, vw - 16));
        const minH = Math.min(PF_MIN_H, Math.max(240, vh - 16));
        const w = Math.max(minW, Math.min(r.width, vw));
        const h = Math.max(minH, Math.min(r.height, vh));
        const left = Math.max(Math.min(0, 120 - w), Math.min(r.left, Math.max(0, vw - 120)));
        const top = Math.max(0, Math.min(r.top, Math.max(0, vh - 44)));
        return { left, top, width: w, height: h };
    };
    // v704: pencere içeriğinin tamamı kadar açılır (kaydırma yok); ekran kısaysa ekrana kadar. Birim dara satırları için yer ayrılır.
    const pfTamBoy = width => {
        const govde = dialog.querySelector('.pf-win-scroll');
        const birimler = Array.from(dialog.querySelectorAll('.pf-birim')).map(b => [b, b.hidden, b.textContent]);
        birimler.forEach(([b, , metin]) => { b.hidden = false; if (!metin) b.textContent = 'Dara 0 kg'; });
        dialog.style.width = width + 'px';
        dialog.style.height = PF_MIN_H + 'px';
        const boy = dialog.offsetHeight - govde.clientHeight + govde.scrollHeight;
        birimler.forEach(([b, gizli, metin]) => { b.hidden = gizli; if (!metin) b.textContent = ''; });
        return Math.min(boy + 2, window.innerHeight - 16);
    };
    const pfCenterWin = () => {
        const vw = window.innerWidth, vh = window.innerHeight;
        const width = Math.min(960, Math.max(PF_MIN_W, vw - 40));
        const height = pfTamBoy(width);
        pfRect = pfClampRect({ left: Math.round((vw - width) / 2), top: Math.round((vh - height) / 2), width, height });
        pfHasRect = true;
        pfApplyRect(pfRect);
    };
    const pfSyncMaxIcon = () => { if (pfMaxBtn) pfMaxBtn.textContent = pfMaximized ? '❐' : '□'; };
    function pfShowWin() {
        pfMinimized = false;
        if (pfWinDock) pfWinDock.hidden = true;
        dialog.hidden = false;
        if (pfIsMobile()) { pfClearRect(); }
        else if (pfMaximized) { dialog.classList.add('is-max'); pfClearRect(); }
        else { dialog.classList.remove('is-max'); if (!pfHasRect) pfCenterWin(); else { pfRect = pfClampRect(pfRect); pfApplyRect(pfRect); } }
        pfSyncMaxIcon();
    }
    function closePfWin() {
        dialog.hidden = true;
        pfMinimized = false;
        if (pfWinDock) pfWinDock.hidden = true;
        if (mod === 'duzelt') { const tr = duzenlenen; mod = 'ekle'; duzenlenen = null; formSifirla(); seboTaslakGonder(tr); }
    }
    function pfMinimizeWin() {
        if (!dialog.open) return;
        pfMinimized = true;
        dialog.hidden = true;
        if (pfWinDock) pfWinDock.hidden = false;
    }
    function pfToggleMax() {
        if (pfIsMobile()) return;
        if (pfMaximized) {
            pfMaximized = false;
            dialog.classList.remove('is-max');
            pfRect = pfClampRect(pfSavedRect || pfRect);
            pfApplyRect(pfRect);
        } else {
            pfSavedRect = { ...pfRect };
            pfMaximized = true;
            dialog.classList.add('is-max');
            pfClearRect();
        }
        pfSyncMaxIcon();
    }
    if (dialog) {
        dialog.close = closePfWin;
        dialog.querySelector('[data-pf-win-min]')?.addEventListener('click', pfMinimizeWin);
        pfMaxBtn?.addEventListener('click', pfToggleMax);
        pfWinDock?.querySelector('[data-pf-win-restore]')?.addEventListener('click', pfShowWin);
        pfWinDock?.querySelector('[data-pf-win-close]')?.addEventListener('click', closePfWin);
        pfWinBar?.addEventListener('dblclick', e => { if (!e.target.closest('button')) pfToggleMax(); });
        // Başlık çubuğundan sürükleme
        pfWinBar?.addEventListener('pointerdown', e => {
            if (e.button !== 0 || pfIsMobile() || e.target.closest('button')) return;
            e.preventDefault();
            if (pfMaximized) {
                const ratio = e.clientX / Math.max(1, window.innerWidth);
                const r = pfSavedRect || { width: Math.min(960, window.innerWidth - 40), height: window.innerHeight - 16 };
                pfMaximized = false;
                dialog.classList.remove('is-max');
                pfRect = pfClampRect({ left: e.clientX - r.width * ratio, top: Math.max(0, e.clientY - 18), width: r.width, height: r.height });
                pfApplyRect(pfRect);
                pfSyncMaxIcon();
            }
            const sx = e.clientX, sy = e.clientY, orig = { ...pfRect };
            document.body.classList.add('mk-win-dragging');
            const onMove = ev => {
                pfRect = pfClampRect({ left: orig.left + (ev.clientX - sx), top: orig.top + (ev.clientY - sy), width: orig.width, height: orig.height });
                pfApplyRect(pfRect);
            };
            const onUp = () => {
                document.body.classList.remove('mk-win-dragging');
                window.removeEventListener('pointermove', onMove);
                window.removeEventListener('pointerup', onUp);
            };
            window.addEventListener('pointermove', onMove);
            window.addEventListener('pointerup', onUp);
        });
        // 8 yönlü boyutlandırma
        dialog.querySelectorAll('.mk-win-rh').forEach(rh => {
            rh.addEventListener('pointerdown', e => {
                if (e.button !== 0 || pfIsMobile() || pfMaximized) return;
                e.preventDefault();
                const dir = rh.dataset.dir || '';
                const sx = e.clientX, sy = e.clientY, orig = { ...pfRect };
                document.body.classList.add('mk-win-dragging');
                const onMove = ev => {
                    const dx = ev.clientX - sx, dy = ev.clientY - sy;
                    let { left, top, width, height } = orig;
                    if (dir.includes('e')) width = orig.width + dx;
                    if (dir.includes('s')) height = orig.height + dy;
                    if (dir.includes('w')) {
                        const nw = Math.max(PF_MIN_W, orig.width - dx);
                        left = orig.left + (orig.width - nw);
                        width = nw;
                    }
                    if (dir.includes('n')) {
                        const nh = Math.max(PF_MIN_H, orig.height - dy);
                        top = Math.max(0, orig.top + (orig.height - nh));
                        height = orig.top + orig.height - top;
                    }
                    pfRect = pfClampRect({ left, top, width, height });
                    pfApplyRect(pfRect);
                };
                const onUp = () => {
                    document.body.classList.remove('mk-win-dragging');
                    window.removeEventListener('pointermove', onMove);
                    window.removeEventListener('pointerup', onUp);
                };
                window.addEventListener('pointermove', onMove);
                window.addEventListener('pointerup', onUp);
            });
        });
        window.addEventListener('resize', () => {
            if (!dialog.open) return;
            if (pfIsMobile()) pfClearRect();
            else if (!pfMaximized) { pfRect = pfClampRect(pfRect); pfApplyRect(pfRect); }
        });
        document.addEventListener('keydown', e => {
            if (e.key === 'Escape' && dialog.open && !dialog.querySelector('.pf-cb-list:not([hidden])')) {
                e.preventDefault();
                closePfWin();
            }
        });
    }

    let mod = 'ekle';          // 'ekle' | 'duzelt'
    let duzenlenen = null;     // Düzelt modunda satır (tr)
    let orijinal = {};         // Düzelt: değişmemiş müşteri/ürün kayıtlı tanım olmasa da kabul edilir (eski serbest metin kayıtlar)
    const baslikEl = document.getElementById('pfWinTitle');
    function bugun() { const d = new Date(); return new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().slice(0, 10); }
    function formSifirla() {
        form.reset();
        alan('tarih').value = bugun();
        form.querySelectorAll('input[data-cb]').forEach(i => { delete i.dataset.id; delete i.dataset.ad; delete i.dataset.unit; delete i.dataset.eski; });
        alan('belge_no').value = String(nextBelge);
        mesaj(''); daraOtomatik();
    }
    function formDoldur(tr) {
        const c = n => tr.querySelector(`[data-col="${n}"]`);
        const v = n => c(n)?.dataset.value ?? '';
        const kg = n => { const x = parseDecimal(v(n)); return x ? String(x) : ''; };
        const ata = (name, text, id) => { const a = alan(name); a.value = text; delete a.dataset.ad; delete a.dataset.unit; delete a.dataset.eski; if (id) { a.dataset.id = id; a.dataset.ad = text; } else delete a.dataset.id; };
        // v612: palet / kasa = stok kartı (data-palet-id / data-kasa-id); eski satırda yeni kolon boş → ad yalnız gösterilir (eski), birim dara satırdan.
        const ambalaj = (name, text, id, birim, eski) => {
            const a = alan(name); ata(name, a.disabled ? '' : text, a.disabled ? 0 : id);
            if (a.disabled || !text) return;
            a.dataset.ad = text; a.dataset.unit = String(Number(birim) || 0);
            if (!id && eski) a.dataset.eski = '1';
        };
        alan('tarih').value = tr.dataset.tarih || bugun();
        alan('belge_no').value = v('belge_no') || 'bekliyor';
        alan('parti_no').value = v('parti_no');
        const paletId = Number(tr.dataset.paletId || 0), paletEski = tr.dataset.paletEski === '1';
        ambalaj('palet', (paletId || paletEski) ? v('palet_adi') : '', paletId, tr.dataset.paletBirim, paletEski);
        ata('firma', v('firma'), 0);
        ata('urun', tr.dataset.urun || '', 0);
        const kasaId = Number(tr.dataset.kasaId || 0), kasaEski = tr.dataset.kasaEski === '1';
        ambalaj('kasa', (kasaId || kasaEski) ? v('kasa_adi') : '', kasaId, tr.dataset.kasaBirim, kasaEski);
        alan('kasa_adeti').value = String(parseDecimal(v('kasa_adeti')) || 0);
        const mustId = Number(tr.dataset.mustId || 0);
        ata('mustahsil', mustId ? v('mustahsil_ad') : '', mustId);
        alan('brut_kg').value = kg('brut_kg') || '0'; alan('dara_kg').value = kg('dara_kg') || '0';
        alan('aciklama1').value = v('aciklama1'); alan('aciklama2').value = v('aciklama2');
        orijinal = { firma: v('firma'), urun: tr.dataset.urun || '' };
        birimGoster();
        hesapla();
    }
    function openDialog(istenen) {
        if (!dialog) return;
        if (dialog.open) return;
        if (pfMinimized) { pfShowWin(); setStatus('Küçültülmüş pencere açıldı; önce onu kaydedin ya da kapatın.'); return; }   // yarım kalan giriş ezilmesin
        if (!izin(istenen === 'duzelt' ? 'Duzelt' : 'Ekle')) { uyar('Bu işlem için yetkiniz yok.'); return; }
        mod = istenen === 'duzelt' ? 'duzelt' : 'ekle';
        if (mod === 'duzelt') {
            const tr = seciliSatir();
            if (!tr) { uyar('Önce düzeltilecek satırı seçin.'); mod = 'ekle'; return; }
            if (iptalEngel(tr)) { mod = 'ekle'; return; }
            duzenlenen = tr;
            formDoldur(tr);
            if (baslikEl) baslikEl.textContent = 'Palet Fişi Düzelt';
            if (pfDockTitle) pfDockTitle.textContent = 'Palet Fişi Düzelt';
            saveBtn.innerHTML = '✓ Güncelle <span class="pf-shortcut">F10</span>';
        } else {
            duzenlenen = null;
            if (baslikEl) baslikEl.textContent = 'Palet Fişi Ekle';
            if (pfDockTitle) pfDockTitle.textContent = 'Palet Fişi Ekle';
            saveBtn.innerHTML = '✓ Kaydet <span class="pf-shortcut">F10</span>';
            alan('belge_no').value = String(nextBelge);
        }
        mesaj('');
        pfShowWin();
        const hazir = alan('parti_no').value && alan('firma').value;
        const hedef = (mod === 'duzelt' || hazir) ? alan('brut_kg') : alan('parti_no');
        hedef.focus(); if (hedef.select) hedef.select();
    }
    document.getElementById('pfAdd')?.addEventListener('click', () => openDialog('ekle'));
    document.addEventListener('keydown', event => {
        if (event.key === 'F2' && !dialog.open && !event.target.matches('input,textarea,select')) { event.preventDefault(); openDialog('ekle'); }
    });
    document.getElementById('pfClose').addEventListener('click', closePfWin);
    document.getElementById('pfCancel').addEventListener('click', closePfWin);

    // Listede yok mu? Tam eşleşme varsa id'yi bul. Müşteri metin olarak saklanır: listede yoksa serbest metin kabul (serbest=true).
    // v613: ürün de liste ister (stok kartı, tip Ürün); kayda kartın adı yazılır. Düzelt'te değişmeyen eski ürün metni kabul.
    // Palet/kasa stok kartı ister: eski satırın değişmemiş paleti {id:0} (sunucu dokunmaz); aksi halde hata (listeden seç ya da ⚡ Hızlı ekle).
    function coz(name, zorunlu, etiket, serbest) {
        const input = alan(name);
        const text = input.value.trim();
        if (!text) {
            if (zorunlu) throw new Error(`${etiket} zorunludur.`);
            if (input.dataset.eski) throw new Error(`${etiket}: eski tanımlı değer bu sayfadan boşaltılamaz; yeni bir ${etiket.toLocaleLowerCase('tr-TR')} seçin.`);
            return null;
        }
        if (input.dataset.id && (!input.dataset.ad || trUp(input.dataset.ad) === trUp(text))) return { id: Number(input.dataset.id), name: text };
        if (input.dataset.eski && input.dataset.ad && trUp(input.dataset.ad) === trUp(text)) return { id: 0, name: text, eski: true };
        if (mod === 'duzelt' && orijinal[name] !== undefined && trUp(orijinal[name]) === trUp(text)) return { id: 0, name: text };
        const bulunan = (L()[input.dataset.cb] || []).find(x => trUp(x.name) === trUp(text));
        if (bulunan) { input.dataset.id = bulunan.id; input.dataset.ad = bulunan.name; input.value = bulunan.name; return { id: bulunan.id, name: bulunan.name }; }
        if (serbest) return { id: 0, name: text };
        const yol = hizliVar(input.dataset.cb) ? 'Listeden seçin ya da “⚡ Hızlı ekle” ile stok kartı açın.' : (input.dataset.cb === 'mustahsil' && izin('Mus') ? 'Listeden seçin ya da “+ ekle” ile tanımlayın.' : 'Listeden seçin.');
        throw new Error(`${etiket}: “${text}” kayıtlı değil. ${yol}`);
    }
    function fmt2(v) { return v === null || v === undefined || v === '' ? '' : Number(v).toLocaleString('tr-TR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
    function trTarih(iso) { const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(iso || '')); return m ? `${m[3]}.${m[2]}.${m[1]}` : ''; }
    function degerler(r) {
        return { belge_no: [r.belge_no || '', r.belge_no || 'bekliyor'], parti_no: [r.parti_no, r.parti_no], palet_adi: [r.palet_adi, r.palet_adi], firma: [r.firma, r.firma], kasa_adi: [r.kasa_adi, r.kasa_adi],
            kasa_adeti: [r.kasa_adeti, fmt0(r.kasa_adeti)], brut_kg: [r.brut_kg, fmt0(r.brut_kg)], dara_kg: [r.dara_kg, fmt0(r.dara_kg)], net_kg: [r.net_kg, fmt0(r.net_kg)],
            mustahsil_ad: [r.mustahsil_ad, r.mustahsil_ad], aciklama1: [r.aciklama1, r.aciklama1], aciklama2: [r.aciklama2, r.aciklama2],
            tarih: [trTarih(r.tarih), trTarih(r.tarih)], islem: [r.islem, r.islem], islem_zaman: [r.islem_zaman, r.islem_zaman], kullanici: [r.kullanici, r.kullanici], sube: [r.sube, r.sube],
            urun: [r.urun, r.urun], sebo_ref: [r.sebo_ref, r.sebo_ref], yukleme_ref: [r.yukleme_ref, r.yukleme_ref], trn_sube: [r.trn_sube, r.trn_sube],
            plt_dara: [r.plt_dara ?? '', fmt2(r.plt_dara)], amb_dara: [r.amb_dara ?? '', fmt2(r.amb_dara)] };
    }
    function satirOznitelik(tr, r) {
        tr.dataset.id = r.id; tr.dataset.iz = r.iz || ''; tr.dataset.seboTaslak = r.sebo_taslak ? 1 : ''; tr.dataset.recordId = r.loading_record_id;
        tr.dataset.urun = r.urun || ''; tr.dataset.tarih = r.tarih || ''; tr.dataset.paletId = r.palet_stok_id || 0; tr.dataset.paletBirim = r.palet_birim || 0; tr.dataset.paletEski = r.palet_eski ? 1 : 0;
        tr.dataset.kasaId = r.kasa_stok_id || 0; tr.dataset.kasaBirim = r.kasa_birim || 0; tr.dataset.kasaEski = r.kasa_eski ? 1 : 0; tr.dataset.mustId = r.mustahsil_id || 0; tr.dataset.kilit = r.kilit ? 1 : 0; if (r.kilit) tr.title = 'Araç yüklemesine alındı; kilitli'; else tr.removeAttribute('title');
        tr.dataset.silme = r.silme || ''; tr.classList.toggle('pf-row-silinecek', !!r.silme);
        tr.dataset.search = [r.belge_no || 'bekliyor', r.parti_no, r.palet_adi, r.firma, r.urun].join(' ').toLocaleLowerCase('tr-TR');
    }
    function satirEkle(r) {
        const tr = document.createElement('tr');
        satirOznitelik(tr, r);
        const deger = degerler(r);
        Array.from(table.tHead.rows[0].children).forEach(th => {
            const col = th.dataset.col; const [raw, shown] = deger[col] || ['', ''];
            const td = document.createElement('td');
            td.className = 'pf-cell' + (['kasa_adeti', 'brut_kg', 'dara_kg', 'net_kg', 'plt_dara', 'amb_dara'].includes(col) ? ' pf-num' : '') + (col === 'belge_no' && !raw ? ' pf-bekliyor' : '');
            td.dataset.col = col; td.dataset.value = String(raw ?? ''); td.textContent = String(shown ?? '');
            if (col === 'belge_no') td.title = `İç kayıt no: ${r.loading_record_id}`;
            tr.appendChild(td);
        });
        body.insertBefore(tr, body.firstChild);
        toplamKirli();
        empty.hidden = true;
        sayacDegis(1);
        selectCell(ilkHucre(tr));
        wrap.scrollTop = 0;
    }
    function satirGuncelle(tr, r) {
        toplamKirli();
        satirOznitelik(tr, r);
        const deger = degerler(r);
        tr.querySelectorAll('td.pf-cell').forEach(td => { const d = deger[td.dataset.col]; if (d) { td.dataset.value = String(d[0] ?? ''); td.textContent = String(d[1] ?? ''); if (td.dataset.col === 'belge_no') td.classList.toggle('pf-bekliyor', !d[0]); } });
        selectCell(ilkHucre(tr));
    }
    let kaydediyor = false;
    async function submitForm() {
        if (kaydediyor || saveBtn.disabled) return;
        mesaj('');
        try {
            const brut = sayi(alan('brut_kg').value), dara = sayi(alan('dara_kg').value);
            if (!(brut > 0)) { alan('brut_kg').focus(); throw new Error('Brüt ağırlık girin.'); }
            if (dara > brut) throw new Error('Dara, brüt ağırlıktan büyük olamaz.');
            const firma = coz('firma', true, 'Müşteri', true);
            const urun = coz('urun', true, 'Ürün');   // v613: ürün = stok kartı (tip Ürün), listeden seçim zorunlu
            const palet = alan('palet').disabled ? null : coz('palet', false, 'Palet');
            const kasa = alan('kasa').disabled ? null : coz('kasa', false, 'Kasa ambalaj');
            const mustahsil = alan('mustahsil').disabled ? null : coz('mustahsil', false, 'Müstahsil');
            if (mod === 'duzelt') {
                kaydediyor = true; saveBtn.disabled = true;
                const hedef = duzenlenen;   // istek sürerken pencere kapatılabilir
                const sonuc = await send('save', { id: hedef.dataset.id, iz: hedef.dataset.iz || '', tam: 1, tarih: alan('tarih').value, parti_no: trUp(alan('parti_no').value), firma: firma.name, urun: urun.name, urun_stok_id: urun.id || '',
                    palet_stok_id: palet && palet.id ? palet.id : '', kasa_stok_id: kasa && kasa.id ? kasa.id : '', mustahsil_id: mustahsil ? mustahsil.id : '', mustahsil_duzenle: alan('mustahsil').disabled ? '' : 1,
                    kasa_adeti: alan('kasa_adeti').value || 0, brut_kg: brut, dara_kg: dara, aciklama1: alan('aciklama1').value, aciklama2: alan('aciklama2').value });
                satirGuncelle(hedef, sonuc.row);
                setStatus(`${belgeAdi(sonuc.row.belge_no)} güncellendi.`);
                if (duzenlenen === hedef) dialog.close();
                return;
            }
            kaydediyor = true; saveBtn.disabled = true;
            const r = await send('create', { tarih: alan('tarih').value, parti_no: trUp(alan('parti_no').value), firma: firma.name, urun: urun.name, urun_stok_id: urun.id || '',
                palet_stok_id: palet && palet.id ? palet.id : '', kasa_stok_id: kasa && kasa.id ? kasa.id : '', mustahsil_id: mustahsil ? mustahsil.id : '', kasa_adeti: alan('kasa_adeti').value || 0, brut_kg: brut, dara_kg: dara,
                aciklama1: alan('aciklama1').value, aciklama2: alan('aciklama2').value });
            satirEkle(r.row);
            const parti = trUp(alan('parti_no').value);
            alan('parti_no').value = parti;
            nextBelge = r.next_belge; alan('belge_no').value = String(nextBelge);
            ['brut_kg', 'aciklama1', 'aciklama2', 'mustahsil'].forEach(n => { alan(n).value = ''; });
            delete alan('mustahsil').dataset.id;   // müstahsil palet başınadır, bir sonrakine taşınmaz
            daraOtomatik();   // palet/kasa/adet korunur → dara aynı kalır
            mesaj(r.row.belge_no ? `${r.row.belge_no} numaralı belge kaydedildi.` : 'Palet fişi kaydedildi; Belge No birkaç saniye içinde gelir.', true);
            alan('brut_kg').focus();
        } catch (error) { mesaj(error.message); }
        finally { kaydediyor = false; hesapla(); }
    }
    form.addEventListener('submit', event => { event.preventDefault(); submitForm(); });

    // ───────── Bul: seçili hücrenin SÜTUNUNDA filtre (Boşluk tuşu ya da Bul düğmesi) ─────────
    const bulDialog = document.getElementById('pfBulDialog');
    const bulMod = document.getElementById('pfBulMod');
    const bulMetin = document.getElementById('pfBulMetin');
    const filtreKutu = document.getElementById('pfFiltreler');
    const MOD_ADI = { basla: 'Başlayan', icinde: 'İçinde geçen', esit: 'Eşit Olan', basla_degil: 'İle Başlamayan', icinde_degil: 'İçinde Geçmeyen', akilli: 'Akıllı arama', bos: 'Boş Olan', dolu: 'Dolu Olan', esit_degil: 'Eşit Olmayan' };
    const filtreler = new Map();      // sütun → { mod, metin }  (her sütunda bir filtre; sütunlar birlikte uygulanır)
    const kucuk = v => String(v ?? '').trim().toLocaleLowerCase('tr-TR');
    // Kural sunucudakiyle AYNIDIR (config/palet_fisleri_core.php pf_bul_uyar): liste birden çok sayfaysa süzmeyi sunucu yapar.
    const SAYI_SUTUN = ['kasa_adeti', 'brut_kg', 'dara_kg', 'net_kg', 'plt_dara', 'amb_dara'];
    const ayracsiz = (v, esit) => { const s = v.replace(/\.(?=\d{3}(?!\d))/g, ''); return esit ? s.replace(/,0+$/, '') : s; };   // "1.050" → "1050"; tam eşitlikte "25,00" → "25"
    function filtreBak(mod, d, m) {
        switch (mod) {
            case 'basla': return d.startsWith(m);
            case 'icinde': return d.includes(m);
            case 'esit': return d === m;
            case 'akilli': return m.split(/\s+/).filter(Boolean).every(k => d.includes(k));   // yazılan her sözcük, sırası önemsiz
            case 'bos': return d === '';
            case 'dolu': return d !== '';
            default: return true;
        }
    }
    function filtreEslesir(deger, f, col) {
        const ters = f.mod.endsWith('_degil'), mod = ters ? f.mod.slice(0, -6) : f.mod;
        const d = kucuk(deger), m = kucuk(f.metin);
        return (filtreBak(mod, d, m) || (SAYI_SUTUN.includes(col) && filtreBak(mod, ayracsiz(d, mod === 'esit'), ayracsiz(m, mod === 'esit')))) !== ters;
    }
    // Sunucuda süzmek sayfayı yeniden açar: yarım kalan Ekle / Düzelt girişi kaybolmasın.
    function girisAcik() {
        if (!kismi() || !(dialog?.open || pfMinimized)) return false;
        uyar('Liste birden çok sayfa; süzgeç sayfayı yeniler. Önce açık giriş penceresini kaydedin ya da kapatın.');
        return true;
    }
    // Sunucuda süz: süzgeçler adrese yazılır, sayfa 1'den gelir. secim: açılınca seçilecek { id, col }.
    const SECIM_ANAHTAR = 'pf.secim';
    function filtreAdreseGit(secim) {
        const u = new URL(location.href); u.hash = '';
        Array.from(u.searchParams.keys()).forEach(k => { if (k === 'sayfa' || k.startsWith('k[')) u.searchParams.delete(k); });
        filtreler.forEach((f, col) => u.searchParams.set(`k[${col}]`, `${f.mod}:${f.metin}`));
        try { sessionStorage.setItem(SECIM_ANAHTAR, JSON.stringify(secim || {})); } catch (_) { /* özel pencere */ }
        setStatus('Liste yenileniyor…');
        location.assign(u);
    }
    function sutunAdi(col) { return table.tHead.rows[0].querySelector(`th[data-col="${col}"]`)?.childNodes[0]?.textContent.trim() || col; }
    function filtreUygula(canli) {
        let say = 0;
        body.querySelectorAll('tr').forEach(row => {
            let gorunur = true;
            if (!suzSunucu) for (const [col, f] of filtreler) { if (!filtreEslesir(row.querySelector(`[data-col="${col}"]`)?.textContent, f, col)) { gorunur = false; break; } }
            row.hidden = !gorunur;
            if (gorunur) say++;
        });
        const sayac = document.getElementById('pfCount'); if (sayac) sayac.textContent = say.toLocaleString('tr-TR');
        empty.hidden = say > 0;
        if (!say) empty.textContent = filtreler.size ? 'Filtreye uyan kayıt yok. Filtreyi kaldırmak için alttaki × işaretine basın.' : 'Seçilen filtreye uyan palet fişi yok.';
        // Göstergeler (× ile tek tek kaldırılır)
        if (filtreKutu) {
            filtreKutu.innerHTML = ''; filtreKutu.hidden = !filtreler.size;
            filtreler.forEach((f, col) => {
                const chip = document.createElement('span'); chip.className = 'pf-filtre-chip';
                const bos = f.mod === 'bos' || f.mod === 'dolu';
                chip.textContent = `${sutunAdi(col)}: ${MOD_ADI[f.mod]}${bos ? '' : ' “' + f.metin + '”'} `;
                const x = document.createElement('button'); x.type = 'button'; x.textContent = '×'; x.title = 'Filtreyi kaldır'; x.setAttribute('aria-label', `${sutunAdi(col)} filtresini kaldır`);
                x.addEventListener('click', () => { if (girisAcik()) return; filtreler.delete(col); if (kismi()) filtreAdreseGit({ col }); else filtreUygula(); });
                chip.appendChild(x); filtreKutu.appendChild(chip);
            });
        }
        const gorunen = body.querySelector('tr:not([hidden])');
        if (canli !== true && selectedCell && selectedCell.parentElement.hidden && gorunen) selectCell(gorHuc(gorunen)[gorHuc(selectedCell.parentElement).indexOf(selectedCell)] || ilkHucre(gorunen));
    }
    let bulSutun = 'parti_no';
    function bulAc() {
        if (!bulDialog || bulDialog.open || girisAcik()) return;
        bulSutun = selectedCell?.dataset.col || 'parti_no';
        const var_ = filtreler.get(bulSutun);
        document.getElementById('pfBulBaslik').textContent = sutunAdi(bulSutun);
        bulMod.value = var_ ? var_.mod : 'akilli';   // her açılışta Akıllı arama (ters anlamlı biçimler yanlışlıkla kalıcı olmasın)
        bulMetin.value = var_ ? var_.metin : '';
        bulMetinDurumu();
        bulDialog.showModal();
        window.setTimeout(() => { (bulMetin.disabled ? bulMod : bulMetin).focus(); bulMetin.select(); }, 30);
    }
    function bulMetinDurumu() { const metinsiz = bulMod.value === 'bos' || bulMod.value === 'dolu'; bulMetin.disabled = metinsiz; if (metinsiz) bulMetin.value = ''; }
    bulMod.addEventListener('change', () => { bulMetinDurumu(); if (!bulMetin.disabled) bulMetin.focus(); });
    document.getElementById('pfBulIptal').addEventListener('click', () => bulDialog.close());
    // Enter seçim kutusundayken de uygular (tarayıcı varsayılanı seçim kutusunda formu göndermez; Boş/Dolu biçiminde metin kutusu kapalıdır).
    bulDialog.addEventListener('keydown', event => { if (event.key === 'Enter' && event.target.tagName !== 'BUTTON') { event.preventDefault(); document.getElementById('pfBulForm').requestSubmit(); } });
    document.getElementById('pfBulForm').addEventListener('submit', event => {
        event.preventDefault();
        const mod = bulMod.value, metin = bulMetin.value.trim();
        if ((mod === 'bos' || mod === 'dolu') || metin !== '') filtreler.set(bulSutun, { mod, metin });
        else filtreler.delete(bulSutun);        // metin boş + metin gerektiren biçim = bu sütunun filtresini kaldır
        bulDialog.close();
        if (kismi()) { filtreAdreseGit({ col: bulSutun }); return; }
        filtreUygula();
        setStatus(filtreler.size ? `${sutunAdi(bulSutun)} sütununda filtre uygulandı.` : 'Filtre kaldırıldı.');
        wrap.focus({ preventScroll: true });
    });
    // Boşluk tuşu: Bul penceresi (yazı alanında/düğmede/pencere açıkken değil)
    document.addEventListener('keydown', event => {
        if (event.key !== ' ' || event.ctrlKey || event.altKey || event.metaKey || event.repeat) return;
        if (document.querySelector('dialog[open]')) return;
        if (event.target.closest?.('input,select,textarea,button,a,summary,[contenteditable="true"]')) return;
        event.preventDefault();
        bulAc();
    });

    // ───────── Parti palet listesi (alttaki kartlara tıklayınca) ─────────
    const ozetDialog = document.getElementById('pfOzetDialog');
    function satirDeger(row, name) { return row.querySelector(`[data-col="${name}"]`)?.dataset.value ?? ''; }
    async function partiListesiAc() {
        if (!ozetDialog || ozetDialog.open) return;
        const row = seciliSatir();
        if (!row) { setStatus('Önce bir satır seçin.'); return; }
        const parti = satirDeger(row, 'parti_no');
        let kaynak = Array.from(body.querySelectorAll('tr'));
        if (kismi()) {
            try { kaynak = await tumSatirlar(parti); } catch (error) { uyar(error.message); return; }
            if (ozetDialog.open) return;
        }
        const satirlar = kaynak.filter(r => satirDeger(r, 'parti_no') === parti && !r.dataset.silme);   // v755: iptal edilen fiş sayılmaz
        ozetDialog.dataset.parti = parti;
        const kolonlar = ['belge_no', 'palet_adi', 'firma', 'kasa_adi', 'kasa_adeti', 'brut_kg', 'dara_kg', 'net_kg', 'mustahsil_ad']
            .filter(c => !gizli.has(c) && table.tHead.rows[0].querySelector(`th[data-col="${c}"]`));
        const sayisal = ['kasa_adeti', 'brut_kg', 'dara_kg', 'net_kg', 'plt_dara', 'amb_dara'];
        const ad = c => table.tHead.rows[0].querySelector(`th[data-col="${c}"]`).childNodes[0]?.textContent.trim() || c;
        const hr = ozetDialog.querySelector('thead tr'), tb = ozetDialog.querySelector('tbody'), tf = ozetDialog.querySelector('tfoot');
        hr.innerHTML = ''; tb.innerHTML = ''; tf.innerHTML = '';
        kolonlar.forEach(c => { const th = document.createElement('th'); th.textContent = ad(c); hr.appendChild(th); });
        const T = { kasa_adeti: 0, brut_kg: 0, dara_kg: 0, net_kg: 0 };
        satirlar.forEach(r => {
            const tr = document.createElement('tr'); tr.tabIndex = 0; tr.dataset.id = r.dataset.id;
            kolonlar.forEach(c => {
                const td = document.createElement('td'); td.textContent = r.querySelector(`[data-col="${c}"]`)?.textContent.trim() || '';
                if (sayisal.includes(c)) { td.className = 'pf-num'; T[c] += parseDecimal(satirDeger(r, c)); }
                tr.appendChild(td);
            });
            tb.appendChild(tr);
        });
        const ft = document.createElement('tr');
        kolonlar.forEach((c, i) => { const td = document.createElement('td'); if (sayisal.includes(c)) { td.className = 'pf-num'; td.textContent = fmt0(T[c]); } else if (i === 0) td.textContent = `Toplam (${satirlar.length.toLocaleString('tr-TR')} palet)`; ft.appendChild(td); });
        tf.appendChild(ft);
        ozetDialog.querySelector('#pfOzetBaslik').textContent = `Parti: ${parti || '—'}`;
        ozetDialog.querySelector('#pfOzetAlt').textContent = `${satirlar.length.toLocaleString('tr-TR')} palet · Bir satıra tıklarsanız listede o palete gidilir.`;
        ozetDialog.showModal();
    }
    function paleteGit(tr) {
        if (!tr || !tr.dataset.id) return;
        const hedef = Array.from(body.querySelectorAll('tr')).find(r => r.dataset.id === tr.dataset.id);
        ozetDialog.close();
        if (hedef) { hedef.hidden = false; selectCell(ilkHucre(hedef)); hedef.scrollIntoView({ block: 'center' }); return; }
        if (!kismi() || girisAcik()) return;
        const parti = ozetDialog.dataset.parti || '';   // palet başka sayfada: liste o partiyle süzülüp palet seçilir
        filtreler.clear(); filtreler.set('parti_no', parti ? { mod: 'esit', metin: parti } : { mod: 'bos', metin: '' });
        filtreAdreseGit({ id: tr.dataset.id, col: 'parti_no' });
    }
    ozetDialog?.querySelector('tbody').addEventListener('click', event => paleteGit(event.target.closest('tr')));
    ozetDialog?.querySelector('tbody').addEventListener('keydown', event => { if (event.key === 'Enter') paleteGit(event.target.closest('tr')); });
    document.getElementById('pfOzetKapat')?.addEventListener('click', () => ozetDialog.close());
    document.querySelectorAll('[data-pf-liste]').forEach(kart => {
        kart.addEventListener('click', partiListesiAc);
        kart.addEventListener('keydown', event => { if (event.key === 'Enter' || event.key === ' ') { event.preventDefault(); partiListesiAc(); } });
    });

    // ───────── Yazdır (görünen liste; gizli çerçeve ile, açılır pencere yok) ─────────
    const esc = v => String(v ?? '').replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
    let yazdiriliyor = false;
    async function yazdir() {
        const basliklar = Array.from(table.tHead.rows[0].children).filter(th => !gizli.has(th.dataset.col));
        let satirlar = visibleRows();
        if (document.querySelector('#pfAlt .pf-sayfalama')) {   // yalnız ekrandaki sayfa değil, listenin tamamı yazdırılır
            if (yazdiriliyor) return;
            yazdiriliyor = true; setStatus('Liste yazdırılmaya hazırlanıyor…');
            try { satirlar = await tumSatirlar(); setStatus(''); } catch (error) { uyar(error.message); return; } finally { yazdiriliyor = false; }
        }
        if (!satirlar.length) { setStatus('Yazdırılacak kayıt yok.'); return; }
        const sayisal = ['kasa_adeti', 'brut_kg', 'dara_kg', 'net_kg', 'plt_dara', 'amb_dara'];
        const toplam = { kasa_adeti: 0, brut_kg: 0, dara_kg: 0, net_kg: 0 };
        let govde = '';
        satirlar.forEach(r => {
            govde += '<tr>' + basliklar.map(th => { const col = th.dataset.col; const td = r.querySelector(`[data-col="${col}"]`); if (col in toplam && !r.dataset.silme) toplam[col] += parseDecimal(td?.dataset.value); return `<td${sayisal.includes(col) ? ' class="n"' : ''}>${esc(td?.textContent)}</td>`; }).join('') + '</tr>';
        });
        const alt = '<tr class="t">' + basliklar.map((th, i) => { const col = th.dataset.col; return col in toplam ? `<td class="n">${fmt0(toplam[col])}</td>` : `<td>${i === 0 ? 'TOPLAM' : ''}</td>`; }).join('') + '</tr>';
        const veri = window.PALET_FISLERI || {};
        const bas = veri.baslangic ? veri.baslangic.split('-').reverse().join('.') : '';
        const html = `<!doctype html><html lang="tr"><head><meta charset="utf-8"><title>Palet Fişleri</title><style>
@page{size:A4 landscape;margin:10mm}body{font:11px/1.35 system-ui,Arial,sans-serif;color:#111}h1{font-size:16px;margin:0 0 2px}p{margin:0 0 8px;color:#555}
table{width:100%;border-collapse:collapse}th,td{border:1px solid #999;padding:3px 5px;text-align:left;white-space:nowrap}th{background:#e8eef5;text-align:center}thead{display:table-header-group}tr{break-inside:avoid}
td.n{text-align:right}tr.t td{font-weight:700;background:#f1f5f9}</style></head><body><h1>Palet Fişleri</h1>
<p>${bas ? 'Başlangıç: ' + bas + ' · ' : ''}${veri.yuklenen ? 'Yüklenen paletler dahil' : 'Yüklenen paletler hariç'} · ${satirlar.length.toLocaleString('tr-TR')} kayıt · ${new Date().toLocaleString('tr-TR')}</p>
<table><thead><tr>${basliklar.map(th => `<th>${esc(th.textContent)}</th>`).join('')}</tr></thead><tbody>${govde}${alt}</tbody></table></body></html>`;
        const cerceve = document.createElement('iframe');
        cerceve.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0';
        cerceve.srcdoc = html;
        cerceve.onload = () => { try { cerceve.contentWindow.focus(); cerceve.contentWindow.print(); } finally { setTimeout(() => cerceve.remove(), 60000); } };
        document.body.appendChild(cerceve);
    }

    // ───────── Araç çubuğu ─────────
    const araclar = { coglat, sil, bul: bulAc, duzelt: () => openDialog('duzelt'), yazdir };
    document.querySelectorAll('[data-pf]').forEach(btn => btn.addEventListener('click', () => araclar[btn.dataset.pf]?.()));

    // ───────── Sütun sırası + genişliği (kullanıcı bazında sunucuda; tablo kurulu değilse bu tarayıcıda) ─────────
    const TERCIH_ANAHTAR = 'palet_fisleri.tablo';
    const YEREL_ANAHTAR = 'asya.palet-fisleri.tablo.v2';
    const tercihSunucu = !!window.PALET_FISLERI?.tercihSunucu;
    const VARSAYILAN_GEN = window.PALET_FISLERI?.varsayilanGen || {};   // v722: tek kaynak palet_fisleri.php; ilk çizim de aynı değerleri kullanır
    const headers = table.tHead.rows[0];
    let tercih = { genislik: {}, sira: [], gizli: [] };
    (function tercihYukle() {
        let ham = tercihSunucu ? window.PALET_FISLERI?.tercih : null;
        if (!tercihSunucu) { try { ham = JSON.parse(localStorage.getItem(YEREL_ANAHTAR) || 'null'); } catch (_) { ham = null; } }
        if (ham && typeof ham === 'object') tercih = { genislik: ham.genislik || {}, sira: Array.isArray(ham.sira) ? ham.sira : [], gizli: Array.isArray(ham.gizli) ? ham.gizli : [] };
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
    function moveColumn(from, to) {
        if (from === to || from < 0 || to < 0) return;
        table.querySelectorAll('tr').forEach(row => {
            const items = Array.from(row.children);
            const item = items[from];
            const ref = items[to];
            if (item && ref) row.insertBefore(item, from < to ? ref.nextSibling : ref);
        });
    }
    function siraKaydet() { tercih.sira = Array.from(headers.children).map(th => th.dataset.col); tercihKaydet(); }
    function siraUygula() {
        const mevcut = Array.from(headers.children).map(th => th.dataset.col);
        const hedef = tercih.sira.filter(c => mevcut.includes(c)).concat(mevcut.filter(c => !tercih.sira.includes(c)));
        hedef.forEach((col, i) => {
            const simdi = Array.from(headers.children).findIndex(th => th.dataset.col === col);
            if (simdi !== i) moveColumn(simdi, i);
        });
    }
    const KOSE = 0;   // sol şerit kaldırıldı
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
    // İlk açılış (kayıtlı genişlik yoksa): varsayılanlar, boş alanı dolduracak şekilde ölçeklenir.
    function varsayilanGenislikler() {
        const cols = Array.from(headers.children).map(th => th.dataset.col).filter(c => !gizli.has(c));
        const toplam = cols.reduce((s, c) => s + (VARSAYILAN_GEN[c] || 120), 0);
        const oran = Math.max(1, (wrap.clientWidth - KOSE - 24) / toplam);
        cols.forEach(c => { if (!tercih.genislik[c]) tercih.genislik[c] = Math.round((VARSAYILAN_GEN[c] || 120) * oran); });
    }
    // İçeriğe göre daralt: sütundaki en uzun yazı (başlık dahil) kadar.
    const olcum = document.createElement('canvas').getContext('2d');
    function icerikGenisligi(col) {
        const th = headers.querySelector(`th[data-col="${col}"]`);
        const ornek = body.querySelector(`td[data-col="${col}"]`);
        const stilT = getComputedStyle(th), stilH = ornek ? getComputedStyle(ornek) : stilT;
        let en = 0;
        olcum.font = `${stilT.fontWeight} ${stilT.fontSize} ${stilT.fontFamily}`;
        en = olcum.measureText(th.childNodes[0]?.textContent || '').width + 30;
        olcum.font = `${stilH.fontWeight} ${stilH.fontSize} ${stilH.fontFamily}`;
        body.querySelectorAll(`td[data-col="${col}"]`).forEach(td => { en = Math.max(en, olcum.measureText(td.textContent).width + 22); });
        return Math.max(44, Math.min(1200, Math.ceil(en)));
    }
    function hepsiniDaralt() {
        Array.from(headers.children).forEach(th => { tercih.genislik[th.dataset.col] = icerikGenisligi(th.dataset.col); });
        genislikUygula(); tercihKaydet();
        setStatus('Sütunlar içeriğe göre daraltıldı.');
    }
    // Başlık kenarından sürükle (Excel gibi); sütun birleşimine (kenara) çift tık: TÜM sütunları içeriğe göre daralt.
    Array.from(headers.children).forEach(th => {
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
    // ── Sütun görünürlüğü: başlığa çift tık → Sütunlar penceresi (aç/kapa, kullanıcı bazlı kayıt) ──
    const sutunDialog = document.getElementById('pfSutunDialog');
    const sutunListe = document.getElementById('pfSutunListe');
    const gizliStil = document.getElementById('pfGizliStil') || document.head.appendChild(document.createElement('style'));   // v722: sunucunun ilk çizimde bastığı stil sürdürülür
    function gizliUygula() {
        gizliStil.textContent = Array.from(gizli).map(c => `#pfTable [data-col="${c}"]{display:none}`).join('');
        genislikUygula();
        if (selectedCell && gizli.has(selectedCell.dataset.col)) selectCell(ilkHucre(selectedCell.parentElement));
    }
    const mevcutSutunlar = () => Array.from(headers.children).map(th => th.dataset.col);
    (tercih.gizli || []).filter(c => mevcutSutunlar().includes(c)).forEach(c => gizli.add(c));
    if (gizli.size >= mevcutSutunlar().length) gizli.clear();
    function sutunListeCiz() {
        sutunListe.innerHTML = '';
        const toplam = mevcutSutunlar().length;
        Array.from(headers.children).forEach(th => {
            const col = th.dataset.col;
            const satir = document.createElement('label'); satir.className = 'pf-sutun-satir';
            const kutu = document.createElement('input'); kutu.type = 'checkbox'; kutu.checked = !gizli.has(col);
            kutu.disabled = kutu.checked && toplam - gizli.size <= 1;   // en az bir sütun görünür kalır
            kutu.addEventListener('change', () => {
                if (kutu.checked) gizli.delete(col); else gizli.add(col);
                tercih.gizli = Array.from(gizli); gizliUygula(); tercihKaydet(); sutunListeCiz();
            });
            const ad = document.createElement('span'); ad.textContent = th.childNodes[0]?.textContent.trim() || col;
            satir.append(kutu, ad); sutunListe.appendChild(satir);
        });
    }
    function sutunPenceresiAc() { if (!sutunDialog || sutunDialog.open) return; sutunListeCiz(); sutunDialog.showModal(); sutunListe.querySelector('input:not(:disabled)')?.focus(); }
    headers.addEventListener('dblclick', event => { if (event.target.closest('.pf-rs')) return; event.preventDefault(); sutunPenceresiAc(); });
    document.getElementById('pfSutunTamam')?.addEventListener('click', () => sutunDialog.close());
    document.getElementById('pfSutunKapat')?.addEventListener('click', () => sutunDialog.close());
    document.getElementById('pfSutunHepsi')?.addEventListener('click', () => { gizli.clear(); tercih.gizli = []; gizliUygula(); tercihKaydet(); sutunListeCiz(); });
    siraUygula();
    varsayilanGenislikler();
    gizliUygula();

    // Sütun sırası: başlığı tutup sürükle. Sürüklerken yarı saydam bir "hayalet" başlık imleci izler, sütun soluklaşır,
    // bırakılacak yer mavi çizgiyle gösterilir; sütun yalnız BIRAKINCA taşınır (Esc: vazgeç). Fare: 6px hareketle başlar;
    // dokunmatik: kısa basılı tutma (kaydırmayla karışmasın).
    let surukle = null;   // { th, from, ghost, cizgi, sinir, x, raf }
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
        surukle = { th, from: Array.from(headers.children).indexOf(th), ghost, cizgi, sinir: 0, dx: event.clientX - r.left, x: event.clientX, raf: 0 };
        setStatus('Sütun taşınıyor — bırakılacak yeri mavi çizgi gösterir, Esc: vazgeç.');
        suruklemeKonum(event.clientX, event.clientY);
        surukleKaydir();
    }
    function suruklemeKonum(x, y) {
        const d = surukle; if (!d) return;
        d.x = x;
        d.ghost.style.left = (x - d.dx) + 'px'; d.ghost.style.top = (headers.getBoundingClientRect().top) + 'px';
        const tum = Array.from(headers.children);
        const gor = tum.filter(t => !gizli.has(t.dataset.col)).map(t => ({ i: tum.indexOf(t), r: t.getBoundingClientRect() }));   // gizli sütunlar sayılmaz
        let b = gor[gor.length - 1].i + 1, cx = gor[gor.length - 1].r.right;
        for (const g of gor) { if (x < g.r.left + g.r.width / 2) { b = g.i; cx = g.r.left; break; } }
        d.sinir = b;
        const w = wrap.getBoundingClientRect();
        d.cizgi.style.left = (Math.max(w.left, Math.min(w.right - 3, cx)) - 1) + 'px';
        d.cizgi.style.top = w.top + 'px'; d.cizgi.style.height = wrap.clientHeight + 'px';
    }
    function surukleKaydir() {   // kenara yaklaşınca tablo yatay kayar
        const d = surukle; if (!d) return;
        const w = wrap.getBoundingClientRect();
        if (d.x > w.right - 50) wrap.scrollLeft += 14; else if (d.x < w.left + 50) wrap.scrollLeft -= 14;
        suruklemeKonum(d.x, 0);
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
        const th = event.target.closest('th[data-col]'); if (!th) return;
        const x0 = event.clientX, y0 = event.clientY, dokunmatik = event.pointerType !== 'mouse';
        let basladi = false;
        const temizle = () => { clearTimeout(holdTimer); window.removeEventListener('pointermove', hareket); window.removeEventListener('pointerup', bitti); window.removeEventListener('pointercancel', iptal); window.removeEventListener('keydown', tus, true); };
        const hareket = e => {
            if (!basladi) {
                if (dokunmatik) { if (Math.abs(e.clientX - x0) > 10 || Math.abs(e.clientY - y0) > 10) temizle(); return; }   // kaydırıyor: taşıma değil
                if (Math.abs(e.clientX - x0) < 6) return;
                basladi = true; suruklemeBaslat(th, e); return;
            }
            e.preventDefault(); suruklemeKonum(e.clientX, e.clientY);
        };
        const bitti = () => { temizle(); suruklemeBitir(true); };
        const iptal = () => { temizle(); suruklemeBitir(false); };
        const tus = e => { if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); iptal(); } };
        if (dokunmatik) holdTimer = window.setTimeout(() => { basladi = true; suruklemeBaslat(th, { clientX: x0, clientY: y0 }); }, 380);
        window.addEventListener('pointermove', hareket); window.addEventListener('pointerup', bitti); window.addEventListener('pointercancel', iptal); window.addEventListener('keydown', tus, true);
    });
    headers.addEventListener('contextmenu', event => { if (surukle) event.preventDefault(); });

    // Tarih / "Yüklenen" değişince liste otomatik yenilenir (Getir düğmesi yok).
    const filtre = document.getElementById('pfFiltre');
    let filtreZaman = 0;
    filtre?.querySelectorAll('input[name="baslangic"], input[name="yuklenen"]').forEach(i => i.addEventListener('change', () => {
        window.clearTimeout(filtreZaman);
        if (i.type !== 'date') { if (filtre.reportValidity()) filtre.requestSubmit(); return; }
        if (!i.value || i.value < '2000-01-01') return;   // yıl daha yazılıyor (0002, 0020, 0202)
        filtreZaman = window.setTimeout(() => { if (filtre.reportValidity()) filtre.requestSubmit(); }, 700);   // elle yazarken her hane sayfayı yenilemesin
    }));
    // İstenen palet süzülen listenin de başka sayfasındaysa o sayfa açılır; bulunamazsa BAŞKA satır seçilmez (Sil / Düzelt yanlış fişte çalışırdı).
    async function secimSayfasi(istenen) {
        try {
            const sira = istenen.arandi || !kismi() ? -1 : (await tumSatirlar()).findIndex(r => r.dataset.id === istenen.id);
            if (sira >= 0) {
                sessionStorage.setItem(SECIM_ANAHTAR, JSON.stringify({ ...istenen, arandi: 1 }));
                const u = new URL(location.href); u.hash = ''; u.searchParams.set('sayfa', String(Math.floor(sira / (window.PALET_FISLERI?.sayfaBoy || 250)) + 1));
                location.assign(u); return;
            }
        } catch (_) { /* aşağıda söylenir */ }
        if (!selectedCell) uyar('Palet listede bulunamadı; satırı elle seçin.');
    }
    // Süzgeç adresteyse (?k[sütun]=…) göstergeleri çizilir; Bul / × / parti penceresinden gelindiyse aynı sütun (ya da palet) seçilir.
    Object.entries(window.PALET_FISLERI?.suz || {}).forEach(([col, f]) => filtreler.set(col, f));
    if (filtreler.size) filtreUygula(true);
    {
        let istenen = null;
        try { istenen = JSON.parse(sessionStorage.getItem(SECIM_ANAHTAR) || 'null'); sessionStorage.removeItem(SECIM_ANAHTAR); } catch (_) { /* özel pencere */ }
        const satir = istenen?.id ? visibleRows().find(r => r.dataset.id === istenen.id) : visibleRows()[0];
        if (!satir && istenen?.id) secimSayfasi(istenen);
        if (satir) {
            selectCell(gorHuc(satir).find(c => c.dataset.col === istenen?.col) || ilkHucre(satir));
            if (istenen) { selectedCell.scrollIntoView({ block: 'nearest', inline: 'nearest' }); wrap.focus({ preventScroll: true }); }
        }
    }
    // Sayfa, pencere yüksekliğine ölçeklenir: tablo kalan alanı doldurur, altta boşluk kalmaz.
    function fitPage() {
        const top = page.getBoundingClientRect().top + window.scrollY;
        if (window.innerWidth < 768) {
            // Mobil: sayfa kaymaz; alt çubuğun (--bn-h + güvenli alan) üstünde biter, yalnız tablo kayar.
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
    wrap.addEventListener('click', () => wrap.focus({ preventScroll: true }));

    // v707: SEBO'dan / başka kullanıcıdan gelen değişiklik kendiliğinden listeye düşer (assets/canli-liste.js).
    // Düzelt ya da Sil penceresinde açık satıra dokunulmaz: eski izle kaydedilirse sunucu "fiş değişti" der, değişiklik ezilmez.
    window.canliListe?.({
        body, baslik: table.tHead.rows[0], satir: 'tr', iz: page.dataset.canliIz, anahtar: tr => tr.dataset.id,
        sayac: () => islemSayaci,
        mesgul: () => islemSuruyor > 0 || !!surukle || !!editor,
        atla: tr => (tr === duzenlenen && (!!dialog?.open || pfMinimized)) || (tr === silHedef && !!silDialog?.open),
        depo: page.dataset.canliDepo, durdu: uyar, aralik: suzSunucu ? 15000 : 0,   // süzgeçliyken sunucu bütün listeyi okur
        uygulandi: s => {
            const alt = document.getElementById('pfAlt'); if (alt && alt.innerHTML !== s.alt) alt.innerHTML = s.alt;
            if (!s.eklenen && !s.silinen && !s.degisen.length) { if (kismi()) { toplamKirli(); refreshTotals(); } return; }   // değişiklik öbür sayfada: parti toplamı yine de tazelenir
            toplamKirli();
            filtreUygula(true);
            // SEBO iptali onayladı: aynı paletin satırı kırmızı İptal satırıyla değişti; seçim onda kalır (ikinci Sil hemen basılabilir)
            const eski = selectedCell && !selectedCell.isConnected ? selectedCell.parentElement : null;
            const iptalSatiri = eski && body.querySelector(`tr[data-id="${CSS.escape(`i${eski.dataset.recordId}-${eski.dataset.id}`)}"]`);
            if (iptalSatiri && !iptalSatiri.hidden) selectCell(gorHuc(iptalSatiri).find(c => c.dataset.col === selectedCell.dataset.col) || ilkHucre(iptalSatiri));
            // Seçili fiş listeden çıktıysa seçim BAŞKA satıra kaymaz: sıradaki düğme yanlış fişte çalışırdı
            if (selectedCell && (!selectedCell.isConnected || selectedCell.parentElement.hidden)) {
                selectedCell.classList.remove('pf-cell-selected'); selectedCell.parentElement?.classList.remove('pf-row-selected');
                selectedCell = null;
                uyar('Seçili fiş listeden çıktı; yeniden satır seçin.');
            }
            refreshTotals();
        },
    });
})();
