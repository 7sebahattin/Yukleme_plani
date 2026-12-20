/* assets/mail.js — Mail Merkezi (yalnız mail.php). JS yalnız KOLAYLIKTIR: kapalıyken sayfa tam çalışır
   (klasörler açık listelenir, "Okundu yap" düğmesi her zaman var). GET hiçbir şeyi değiştirmez; işaretler POST + CSRF ile gider. */
(function () {
    'use strict';
    document.documentElement.classList.add('mail-js');   // telefonda klasör listesi açılır kutuya dönüşür (JS yoksa açık kalır)

    function csrf() {
        var m = document.querySelector('meta[name="csrf-token"]');
        if (m) return m.getAttribute('content');
        var i = document.querySelector('input[name="csrf"]');
        return i ? i.value : '';
    }

    // Rozet sayısını bir azalt; 0'a inerse rozeti kaldır.
    function sayacAzalt(el) {
        if (!el) return;
        var n = parseInt(el.textContent, 10);
        if (isNaN(n)) return;
        if (n <= 1) el.remove(); else el.textContent = String(n - 1);
    }

    // Telefon: klasör seçici aç/kapa
    var kAc = document.querySelector('[data-klasor-ac]');
    if (kAc) {
        kAc.addEventListener('click', function () {
            var nav = kAc.closest('[data-klasorler]');
            var acik = nav.classList.toggle('acik');
            kAc.setAttribute('aria-expanded', acik ? 'true' : 'false');
        });
    }

    // Açılan mesajı kısa bir bekleyişten sonra okundu işaretle (POST; sunucuda \Seen de yazılır).
    var oku = document.querySelector('[data-okundu-gonder]');
    if (oku && window.fetch) {
        var id = oku.getAttribute('data-okundu-gonder');
        var hesap = oku.getAttribute('data-okundu-hesap');
        setTimeout(function () {
            var body = new URLSearchParams({ csrf: csrf(), islem: 'oku', m: id });
            fetch('mail.php', { method: 'POST', body: body, credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' } })
                .then(function (r) { return r.ok ? r.json() : null; })
                .then(function (j) {
                    if (!j || !j.ok) return;
                    var sec = document.querySelector('.mail-oge-sar.secili');
                    if (sec) {
                        sec.classList.remove('okunmamis');
                        var n = sec.querySelector('.mail-nokta'); if (n) n.remove();
                        var g = sec.querySelector('.mail-gizli'); if (g) g.remove();
                    }
                    oku.removeAttribute('data-okundu-gonder');
                    var btn = document.querySelector('.mail-okuyucu-arac button[value="okundu"]');
                    if (btn) { btn.value = 'okunmadi'; btn.title = 'Okunmadı yap'; btn.setAttribute('aria-label', 'Okunmadı yap'); btn.innerHTML = '●<span class="mail-gizli-dar"> Okunmadı yap</span>'; }
                    sayacAzalt(document.querySelector('.mail-hsekme[data-hesap="0"] .mail-rozet'));
                    if (hesap) sayacAzalt(document.querySelector('.mail-hsekme[data-hesap="' + hesap + '"] .mail-rozet'));
                    sayacAzalt(document.querySelector('.mail-k[data-filtre="okunmamis"] .mail-say'));
                    sayacAzalt(document.querySelector('.mail-k[data-filtre="gelen"] .mail-say'));
                })
                .catch(function () { /* sessiz: düğme ile elle işaretlenebilir */ });
        }, 1200);
    }

    // Çift tık / çift gönderim: ilk gönderimden sonra düğmeleri kilitle (asıl koruma sunucuda: form anahtarı + atomik sahiplenme).
    document.addEventListener('submit', function (e) {
        var f = e.target;
        if (!f || !f.hasAttribute || !f.hasAttribute('data-tek-gonderim')) return;
        if (f.getAttribute('data-gonderildi') === '1') { e.preventDefault(); return; }
        f.setAttribute('data-gonderildi', '1');
        setTimeout(function () {
            f.querySelectorAll('button[type="submit"], input[type="submit"]').forEach(function (b) { b.disabled = true; });
        }, 0);
    });

    // Riskli ek türleri: indirmeden önce onay.
    document.addEventListener('click', function (e) {
        var a = e.target.closest ? e.target.closest('a[data-tehlikeli]') : null;
        if (a && !window.confirm('Bu dosya türü çalıştırılabilir ya da aktif içerik taşıyabilir. Göndericiye güveniyor musunuz? İndirmek istediğinize emin misiniz?')) {
            e.preventDefault();
        }
    });

    // data-gerek-secim: toplu işlemde kutu seçilmediyse uyar · data-onay="soru": onaylanmazsa gönderim iptal.
    // Taşı: hedef klasör seçilmediyse uyar.
    document.addEventListener('click', function (e) {
        var b = e.target.closest ? e.target.closest('button[data-gerek-secim], button[data-onay], button[value="tasi"]') : null;
        if (!b) return;
        if (b.hasAttribute('data-gerek-secim') && !document.querySelector('input[name="ids[]"]:checked')) {
            e.preventDefault();
            window.alert('Önce mail seçin.');
            return;
        }
        if (b.value === 'tasi') {
            var f = b.form, s = f ? f.querySelector('select[name="hedef"]') : null;
            if (s && s.value === '') { e.preventDefault(); window.alert('Taşınacak klasörü seçin.'); s.focus(); return; }
        }
        if (b.hasAttribute('data-onay') && !window.confirm(b.getAttribute('data-onay'))) e.preventDefault();
    });

    // "Tümünü seç" ↔ satır kutuları.
    var tumu = document.querySelector('input[data-toplu-tumu]');
    if (tumu) {
        var kutular = function () { return Array.prototype.slice.call(document.querySelectorAll('input[name="ids[]"]')); };
        tumu.addEventListener('change', function () { kutular().forEach(function (k) { k.checked = tumu.checked; }); });
        document.addEventListener('change', function (e) {
            if (!e.target || e.target.name !== 'ids[]') return;
            var ks = kutular(), n = ks.filter(function (k) { return k.checked; }).length;
            tumu.checked = n === ks.length && n > 0;
            tumu.indeterminate = n > 0 && n < ks.length;
        });
    }

    // Yazma yedeği: oturum süresi dolup gönderim reddedilirse (ya da sekme kapanırsa) yazılan metin kaybolmasın.
    // YALNIZ bu tarayıcıda (localStorage), form anahtarı başına; sunucuya gitmez. Gönderimden sonra yazma penceresi
    // yeniden açılmadıysa (= başarılı) yedek silinir; 7 günden eskiler temizlenir. Depolama yoksa sessizce atlanır.
    var ONEK = 'mail_yaz_', OMUR = 7 * 24 * 3600 * 1000, BEKLEYEN = 'mail_yaz_gonderilen';
    function depo() { try { return window.localStorage || null; } catch (e) { return null; } }
    function oturumDepo() { try { return window.sessionStorage || null; } catch (e) { return null; } }
    function yedekOku(k) {
        try { var s = depo(); if (!s) return null; var j = JSON.parse(s.getItem(ONEK + k) || 'null'); return j && typeof j.v === 'string' && j.v !== '' ? j : null; }
        catch (e) { return null; }
    }
    function yedekSil(k) { try { var s = depo(); if (s) s.removeItem(ONEK + k); } catch (e) { /* yoksay */ } }
    try {
        var st = depo();
        if (st) {
            for (var i = st.length - 1; i >= 0; i--) {
                var key = st.key(i);
                if (!key || (key.indexOf(ONEK) !== 0 && key.indexOf('mail_taslak_') !== 0)) continue;
                var j0 = null; try { j0 = JSON.parse(st.getItem(key) || 'null'); } catch (e) { /* bozuk → sil */ }
                if (key.indexOf('mail_taslak_') === 0 || !j0 || !j0.t || Date.now() - j0.t > OMUR) st.removeItem(key);   // eski çeviri dönemi yedekleri de
            }
        }
    } catch (e) { /* yoksay */ }

    var yazForm = document.querySelector('form[data-taslak-anahtar]');
    var os = oturumDepo(), bekleyen = os ? os.getItem(BEKLEYEN) : null;
    if (bekleyen && (!yazForm || yazForm.getAttribute('data-taslak-anahtar') !== bekleyen)) yedekSil(bekleyen);   // gönderim başarılı: pencere kapandı
    if (os && bekleyen) os.removeItem(BEKLEYEN);

    if (yazForm) {
        var anahtar = yazForm.getAttribute('data-taslak-anahtar');
        var ta = yazForm.querySelector('textarea[name="govde"]');
        var konu = yazForm.querySelector('input[name="konu"]');
        var kime = yazForm.querySelector('input[name="to"]');
        if (ta) {
            var kayit = yedekOku(anahtar);
            if (kayit && kayit.v !== ta.value) {
                var not = document.createElement('div');
                not.className = 'mail-bilgi';
                not.setAttribute('role', 'status');
                not.appendChild(document.createTextNode('Bu tarayıcıda gönderilmemiş bir yedek var. '));
                var geri = document.createElement('button');
                geri.type = 'button'; geri.className = 'btn btn-sm'; geri.textContent = 'Yedeği geri yükle';
                geri.addEventListener('click', function () {
                    ta.value = kayit.v; if (konu && kayit.k) konu.value = kayit.k; if (kime && kayit.a) kime.value = kayit.a;
                    not.remove(); ta.focus();
                });
                var sil = document.createElement('button');
                sil.type = 'button'; sil.className = 'btn btn-sm'; sil.textContent = 'Yedeği sil';
                sil.addEventListener('click', function () { yedekSil(anahtar); not.remove(); });
                not.appendChild(geri); not.appendChild(document.createTextNode(' ')); not.appendChild(sil);
                yazForm.parentNode.insertBefore(not, yazForm);
            }
            var zaman = null;
            var kaydet = function () {
                try {
                    var s = depo(); if (!s) return;
                    s.setItem(ONEK + anahtar, JSON.stringify({ t: Date.now(), v: ta.value.slice(0, 20000), k: konu ? konu.value : '', a: kime ? kime.value : '' }));
                } catch (e) { /* kota/erişim hatası: yedek yok, form yine çalışır */ }
            };
            [ta, konu, kime].forEach(function (el) {
                if (el) el.addEventListener('input', function () { clearTimeout(zaman); zaman = setTimeout(kaydet, 400); });
            });
            yazForm.addEventListener('submit', function () { kaydet(); if (os) os.setItem(BEKLEYEN, anahtar); });
            document.querySelectorAll('[data-yaz-vazgec]').forEach(function (v) {
                v.addEventListener('click', function () { clearTimeout(zaman); yedekSil(anahtar); });
            });
        }
    }

    // Seçili liste öğesini görünür tut (masaüstü uzun liste).
    var secili = document.querySelector('.mail-oge-sar.secili, .mail-oge--giden.secili');
    if (secili && secili.scrollIntoView && window.matchMedia('(min-width: 1180px)').matches) {
        secili.scrollIntoView({ block: 'nearest' });
    }
})();
