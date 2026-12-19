/* =========================================================
   assets/isci_takip.js — İşçi Takip Modülü Etkileşim Katmanı
   Kapsam:
     - Mesai Girişi (#itMesaiKok)
     - İşçi Listesi (#itListeKok)
     - Ücret Girişi (#itUcretForm / #itUcretKok)
     - Ödeme Girişi (#itOdemeKok)
     - Cari Döküm + WhatsApp Ekstre PNG (#itCariKok)
     - Aylık Puantaj (#itPuantajKok)
   Kurallar:
     - Saf vanilla JS (çerçeve yok)
     - Türkçe BÜYÜK HARF arama: toLocaleUpperCase('tr-TR')
     - Tüm yazmalar fetch('isci_takip_kaydet.php', JSON + CSRF)
     - Sınıf/ID/data-* adlarında reklam engelleyici alt dizeleri YOKTUR.
   ========================================================= */
(function () {
    'use strict';

    var FLASH_KEY = 'it_js_sonuc_mesaj';

    function qs(sel, root) {
        return (root || document).querySelector(sel);
    }
    function qsa(sel, root) {
        return Array.prototype.slice.call((root || document).querySelectorAll(sel));
    }
    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    function trUpper(v) {
        return String(v == null ? '' : v).replace(/[iI]\u0307/g, 'İ').toLocaleUpperCase('tr-TR');
    }
    function csrfToken() {
        var m = qs('meta[name="csrf-token"]');
        if (m && m.content) return m.content;
        var inp = qs('input[name="csrf"]');
        return inp ? inp.value : '';
    }
    function cavusUid(kok) {
        var el = kok || qs('[data-it-cavus-uid]');
        if (el) {
            var v = parseInt(el.getAttribute('data-it-cavus-uid') || '0', 10);
            if (v > 0) return v;
        }
        var sec = qs('#itCavusSec');
        if (sec) {
            var sv = parseInt(sec.value || '0', 10);
            if (sv > 0) return sv;
        }
        return 0;
    }
    function tutarCoz(ham) {
        if (typeof ham === 'number') return isFinite(ham) ? Math.round(ham * 100) / 100 : 0;
        var s = String(ham == null ? '' : ham).replace(/[₺$€\s\u00A0\u202F]/g, '').replace(/(TRY|TL)/gi, '').trim();
        if (!s) return 0;
        var neg = false;
        if (s.charAt(0) === '-') { neg = true; s = s.slice(1); }
        else if (s.charAt(0) === '+') { s = s.slice(1); }
        if (!/^[0-9.,]+$/.test(s) || !/[0-9]/.test(s)) return 0;
        var nDot = (s.match(/\./g) || []).length;
        var nComma = (s.match(/,/g) || []).length;
        var val = 0;
        if (nDot === 0 && nComma === 0) {
            val = parseFloat(s);
        } else if (nDot > 0 && nComma > 0) {
            var decPos = Math.max(s.lastIndexOf('.'), s.lastIndexOf(','));
            var decSep = s.charAt(decPos);
            var binSep = decSep === '.' ? ',' : '.';
            var intStr = s.slice(0, decPos).split(binSep).join('');
            var tail = s.slice(decPos + 1);
            val = parseFloat((intStr || '0') + '.' + (tail || '0'));
        } else {
            var sep = nDot > 0 ? '.' : ',';
            var parts = s.split(sep);
            if (parts.length > 2) {
                val = parseFloat(parts.join(''));
            } else {
                var a = parts[0], b = parts[1];
                if (b.length === 3 && /^[1-9][0-9]{0,2}$/.test(a)) {
                    val = parseFloat(a + b);
                } else {
                    val = parseFloat((a || '0') + '.' + (b || '0'));
                }
            }
        }
        if (!isFinite(val)) return 0;
        return Math.round((neg ? -val : val) * 100) / 100;
    }
    function paraFmt(n) {
        var v = Number(n) || 0;
        if (Math.abs(v) < 0.005) v = 0;
        return v.toLocaleString('tr-TR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' ₺';
    }
    function tarihTr(iso) {
        if (!iso) return '';
        var m = String(iso).match(/^(\d{4})-(\d{2})-(\d{2})/);
        return m ? (m[3] + '.' + m[2] + '.' + m[1]) : String(iso);
    }

    // ── Ortak Toast / Durum Çubuğu ──
    var durumKutu = null, durumMetin = null, durumEylem = null, durumTimer = null;
    function durumGizle() {
        if (durumTimer) { clearTimeout(durumTimer); durumTimer = null; }
        if (durumKutu) durumKutu.hidden = true;
    }
    function durumHazirla() {
        if (durumKutu) return;
        durumKutu = document.createElement('div');
        durumKutu.id = 'itWpDurum';
        durumKutu.className = 'it-wp-durum';
        durumKutu.setAttribute('role', 'status');
        durumKutu.setAttribute('aria-live', 'polite');
        durumKutu.hidden = true;
        durumMetin = document.createElement('span');
        durumMetin.className = 'it-wp-durum-metin';
        durumEylem = document.createElement('span');
        durumEylem.className = 'it-wp-durum-eylem';
        var kapat = document.createElement('button');
        kapat.type = 'button';
        kapat.className = 'it-wp-durum-kapat';
        kapat.setAttribute('aria-label', 'Kapat');
        kapat.textContent = '✕';
        kapat.addEventListener('click', durumGizle);
        durumKutu.appendChild(durumMetin);
        durumKutu.appendChild(durumEylem);
        durumKutu.appendChild(kapat);
        document.body.appendChild(durumKutu);
    }
    function durum(metin, tur, eylemler) {
        durumHazirla();
        if (durumTimer) { clearTimeout(durumTimer); durumTimer = null; }
        tur = tur || 'bilgi';
        durumKutu.className = 'it-wp-durum' + (tur === 'bilgi' ? '' : ' it-wp-durum--' + tur);
        durumMetin.textContent = metin;
        durumEylem.textContent = '';
        (eylemler || []).forEach(function (e, i) {
            var b = document.createElement('button');
            b.type = 'button';
            b.className = 'btn btn-sm' + (i === 0 ? ' btn-primary' : ' btn-ghost');
            b.textContent = e.etiket;
            b.addEventListener('click', function () {
                qsa('button', durumEylem).forEach(function (x) { x.disabled = true; });
                try { Promise.resolve(e.fn()).catch(function () {}); } catch (_) {}
            });
            durumEylem.appendChild(b);
        });
        durumKutu.hidden = false;
        if (!eylemler || !eylemler.length) {
            if (tur === 'ok') durumTimer = setTimeout(durumGizle, 4200);
            else if (tur === 'hata' || tur === 'uyari') durumTimer = setTimeout(durumGizle, 6500);
        }
    }

    function flashKaydet(tur, mesaj, ek) {
        try {
            window.sessionStorage.setItem(FLASH_KEY, JSON.stringify({ tur: tur, mesaj: mesaj, ek: ek || [] }));
        } catch (_) {}
    }
    function flashGoster() {
        var raw = null;
        try {
            raw = window.sessionStorage.getItem(FLASH_KEY);
            if (raw) window.sessionStorage.removeItem(FLASH_KEY);
        } catch (_) { raw = null; }
        if (!raw) return;
        try {
            var d = JSON.parse(raw);
            if (!d || !d.mesaj) return;
            var msgEl = qs('#itMesaiMesaj');
            if (msgEl) {
                msgEl.className = 'it-uyari-kutu ' + (d.tur === 'hata' ? 'it-uyari-kutu--hata' : (d.tur === 'uyari' ? '' : 'it-uyari-kutu--basari'));
                var html = '<strong>' + esc(d.mesaj) + '</strong>';
                if (Array.isArray(d.ek) && d.ek.length) {
                    html += '<ul class="it-uyari-liste">' + d.ek.map(function (x) { return '<li>' + esc(x) + '</li>'; }).join('') + '</ul>';
                }
                msgEl.innerHTML = html;
                msgEl.hidden = false;
            }
            durum(d.mesaj, d.tur === 'hata' ? 'hata' : (d.tur === 'uyari' ? 'uyari' : 'ok'));
        } catch (_) {}
    }

    function jsonYanitCoz(res) {
        var ct = res.headers.get('Content-Type') || '';
        if (ct.indexOf('json') < 0) {
            if (res.ok || res.redirected) {
                throw new Error('Oturum süresi dolmuş olabilir — sayfayı yenileyin.');
            }
            throw new Error('Sunucudan beklenmeyen yanıt (HTTP ' + res.status + ').');
        }
        return res.json().then(function (j) {
            return { status: res.status, httpOk: res.ok, json: j || {} };
        });
    }
    function apiPostRaw(payload) {
        var body = Object.assign({}, payload || {});
        if (!body.csrf) body.csrf = csrfToken();
        if (!body.cavus_uid) {
            var cu = cavusUid();
            if (cu > 0) body.cavus_uid = cu;
        }
        return fetch('isci_takip_kaydet.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-Requested-With': 'fetch',
                'X-CSRF-Token': body.csrf || ''
            },
            body: JSON.stringify(body)
        }).then(jsonYanitCoz);
    }
    function apiFormPostRaw(formData) {
        var tok = csrfToken();
        if (tok && !formData.has('csrf')) formData.append('csrf', tok);
        if (!formData.has('cavus_uid')) {
            var cu = cavusUid();
            if (cu > 0) formData.append('cavus_uid', String(cu));
        }
        return fetch('isci_takip_kaydet.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'fetch',
                'X-CSRF-Token': tok || ''
            },
            body: formData
        }).then(jsonYanitCoz);
    }
    function apiPost(payload) {
        return apiPostRaw(payload).then(function (r) {
            var j = r.json;
            if (!r.httpOk || !j || !j.ok) {
                throw new Error((j && (j.hata || j.error)) || 'İşlem tamamlanamadı.');
            }
            return j;
        });
    }

    // ── Ortak Modal Kapatma ──
    function modalKapat(modal) {
        if (!modal) return;
        modal.hidden = true;
        modal.setAttribute('aria-hidden', 'true');
        if (typeof modal._untrap === 'function') {
            modal._untrap();
            modal._untrap = null;
        }
    }
    function modalAc(modal, focusTarget) {
        if (!modal) return;
        modal.hidden = false;
        modal.setAttribute('aria-hidden', 'false');
        if (typeof window.asyaFocusTrap === 'function') {
            if (typeof modal._untrap === 'function') modal._untrap();
            modal._untrap = window.asyaFocusTrap(modal);
        }
        if (focusTarget) {
            setTimeout(function () { try { focusTarget.focus(); } catch (_) {} }, 30);
        }
    }
    document.addEventListener('click', function (e) {
        var kapatBtn = e.target && e.target.closest ? e.target.closest('[data-it-modal-kapat]') : null;
        if (kapatBtn) {
            e.preventDefault();
            modalKapat(kapatBtn.closest('.pm-overlay'));
            return;
        }
        if (e.target && e.target.classList && e.target.classList.contains('pm-overlay') && e.target.id && e.target.id.indexOf('it') === 0) {
            modalKapat(e.target);
        }
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            qsa('.pm-overlay[id^="it"]:not([hidden])').forEach(modalKapat);
        }
    });

    // ── 1. Mesai Girişi (#itMesaiKok) ──
    function initMesai() {
        var kok = qs('#itMesaiKok');
        if (!kok) return;

        var tipInput = qs('#itMesaiTip', kok);
        var fazlaKutu = qs('#itFazlaSaatKutu', kok);
        var fazlaSelect = qs('#itFazlaSaat', kok);
        var sadeceFazla = qs('#itSadeceFazla', kok);
        var sadeceNot = qs('#itSadeceFazlaNot', kok);
        var tarihInput = qs('#itMesaiTarih', kok);
        var araInput = qs('#itMesaiAra', kok);
        var tumSecBtn = qs('#itMesaiTumSec', kok);
        var seciliSayEl = qs('#itMesaiSeciliSay', kok);
        var kaydetBtn = qs('#itMesaiKaydetBtn', kok);
        var mesajKutu = qs('#itMesaiMesaj', kok);

        function kuralDenetle(g, f, tip, saat) {
            if (tip === 'tam') {
                if (g === 'tam') return 'Bu tarihte zaten Tam Mesai girilmiş.';
                if (g === 'cift') return 'Bu tarihte zaten Çift Yevmiye (2x Tam) girilmiş.';
                if (g === 'yarim') return 'Bu tarihte Yarım Mesai var; aynı güne Tam Mesai girilemez.';
                return '';
            }
            if (tip === 'yarim') {
                if (g === 'yarim') return 'Bu tarihte zaten Yarım Mesai girilmiş.';
                if (g === 'tam' || g === 'cift') return 'Bu tarihte Tam Mesai / Çift Yevmiye var; aynı güne Yarım Mesai girilemez.';
                return '';
            }
            if (tip === 'cift') {
                if (g === 'cift') return 'Bu tarihte zaten Çift Yevmiye girilmiş.';
                if (g !== 'tam') return 'Çift Yevmiye için önce Tam Mesai girilmiş olmalıdır.';
                return '';
            }
            if (tip === 'fazla') {
                if (saat < 1 || saat > 7) return 'Fazla mesai saati 1 ile 7 arasında olmalıdır.';
                if (f > 0) return 'Bu tarihte zaten Fazla Mesai (F' + f + ') girilmiş.';
                return '';
            }
            return 'Geçersiz mesai tipi.';
        }

        function uyariGoster(metin, tur) {
            if (mesajKutu) {
                mesajKutu.className = 'it-uyari-kutu' + (tur === 'hata' ? ' it-uyari-kutu--hata' : (tur === 'basari' ? ' it-uyari-kutu--basari' : ''));
                mesajKutu.textContent = metin;
                mesajKutu.hidden = false;
            }
            durum(metin, tur === 'hata' ? 'hata' : (tur === 'basari' ? 'ok' : 'uyari'));
        }

        function satirGorunumGuncelle(tr, cb) {
            var secili = !!(cb && cb.checked && !cb.disabled);
            tr.classList.toggle('it-secili', secili);
        }

        function seciliSayisiniGuncelle() {
            var cbs = qsa('input[data-it-mesai-sec]', kok);
            var secili = 0;
            var gorunurUygun = 0;
            var gorunurSecili = 0;
            cbs.forEach(function (cb) {
                var tr = cb.closest('.it-mesai-satir');
                satirGorunumGuncelle(tr, cb);
                if (cb.checked && !cb.disabled) secili++;
                if (tr && !tr.hidden && !cb.disabled) {
                    gorunurUygun++;
                    if (cb.checked) gorunurSecili++;
                }
            });
            if (seciliSayEl) seciliSayEl.textContent = String(secili);
            if (tumSecBtn) {
                tumSecBtn.disabled = gorunurUygun === 0;
                tumSecBtn.textContent = (gorunurUygun > 0 && gorunurSecili === gorunurUygun)
                    ? 'Seçimi Kaldır'
                    : 'Tüm Uygunları Seç';
            }
        }

        function uygunlukYenile() {
            var tip = tipInput ? tipInput.value : 'tam';
            var saat = fazlaSelect ? parseInt(fazlaSelect.value || '1', 10) : 1;
            var canCreate = kok.getAttribute('data-it-can-create') !== '0';
            var otoTam = tip === 'fazla' && !(sadeceFazla && sadeceFazla.checked);
            if (sadeceNot) {
                sadeceNot.textContent = otoTam
                    ? 'Günlük mesaisi olmayan işçiye Tam Mesai (X) de otomatik eklenir.'
                    : 'Tam mesai eklenmez; yalnız fazla saat yazılır.';
            }
            qsa('.it-mesai-satir', kok).forEach(function (tr) {
                if (!tr.hasAttribute('data-gun-tipi')) return;
                var g = tr.getAttribute('data-gun-tipi') || '';
                var f = parseInt(tr.getAttribute('data-fazla-saat') || '0', 10);
                var neden = kuralDenetle(g, f, tip, saat);
                var cb = qs('input[data-it-mesai-sec]', tr);
                var rozetHucre = qs('[data-it-durum-hucre]', tr);
                if (neden) {
                    tr.classList.add('it-engelli');
                    tr.classList.remove('it-secili');
                    tr.setAttribute('data-uygun', '0');
                    tr.setAttribute('data-engel-neden', neden);
                    if (cb) { cb.checked = false; cb.disabled = true; }
                    if (rozetHucre) rozetHucre.innerHTML = '<span class="it-rozet it-rozet-uyari">' + esc(neden) + '</span>';
                } else {
                    tr.classList.remove('it-engelli');
                    tr.setAttribute('data-uygun', '1');
                    tr.removeAttribute('data-engel-neden');
                    if (cb) cb.disabled = !canCreate;
                    if (rozetHucre) rozetHucre.innerHTML = '<span class="it-rozet it-rozet-aktif">'
                        + (otoTam && g === '' ? 'Uygun · Tam Mesai da eklenir' : 'Uygun') + '</span>';
                }
            });
            seciliSayisiniGuncelle();
        }

        qsa('[data-it-tip-btn]', kok).forEach(function (btn) {
            btn.addEventListener('click', function () {
                var tip = btn.getAttribute('data-tip') || 'tam';
                if (tipInput) tipInput.value = tip;
                qsa('[data-it-tip-btn]', kok).forEach(function (b) {
                    var akt = b === btn;
                    b.classList.toggle('is-aktif', akt);
                    b.setAttribute('aria-pressed', akt ? 'true' : 'false');
                });
                if (fazlaKutu) fazlaKutu.hidden = tip !== 'fazla';
                uygunlukYenile();
            });
        });

        if (fazlaSelect) {
            fazlaSelect.addEventListener('change', uygunlukYenile);
        }
        if (sadeceFazla) {
            sadeceFazla.addEventListener('change', uygunlukYenile);
        }

        if (tarihInput) {
            tarihInput.addEventListener('change', function () {
                var listTarih = kok.getAttribute('data-it-listelenen-tarih') || '';
                if (listTarih && tarihInput.value !== listTarih) {
                    uyariGoster('Tarih değişti — seçilen günün kayıtlarını görmek için "Listele" butonuna basın.', 'uyari');
                }
            });
        }

        if (araInput) {
            araInput.addEventListener('input', function () {
                var q = trUpper(araInput.value).trim();
                qsa('.it-mesai-satir', kok).forEach(function (tr) {
                    var isim = trUpper(tr.getAttribute('data-isim') || '');
                    tr.hidden = q !== '' && isim.indexOf(q) < 0;
                });
                seciliSayisiniGuncelle();
            });
        }

        kok.addEventListener('click', function (e) {
            var silBtn = e.target && e.target.closest ? e.target.closest('[data-it-mesai-sil]') : null;
            if (silBtn) {
                e.preventDefault();
                e.stopPropagation();
                var isciId = parseInt(silBtn.getAttribute('data-isci-id') || '0', 10);
                var tarih = silBtn.getAttribute('data-tarih') || '';
                var parca = silBtn.getAttribute('data-parca') || 'tumu';
                var etiket = silBtn.getAttribute('data-etiket') || 'bu mesai kaydını';
                if (!isciId || !tarih) return;
                if (!window.confirm(etiket + ' silmek istediğinize emin misiniz?')) return;
                silBtn.disabled = true;
                apiPost({
                    action: 'mesai_sil',
                    isci_id: isciId,
                    tarih: tarih,
                    parca: parca,
                    cavus_uid: cavusUid(kok)
                }).then(function (j) {
                    flashKaydet('basari', j.mesaj || 'Mesai kaydı silindi.');
                    window.location.reload();
                }).catch(function (err) {
                    silBtn.disabled = false;
                    uyariGoster(err.message || 'Mesai silinemedi.', 'hata');
                });
                return;
            }

            var tr = e.target && e.target.closest ? e.target.closest('.it-mesai-satir') : null;
            if (!tr) return;
            if (e.target.closest('a, button')) return;

            var cb = qs('input[data-it-mesai-sec]', tr);
            if (!cb) return;

            if (tr.classList.contains('it-engelli') || tr.getAttribute('data-uygun') === '0') {
                e.preventDefault();
                var neden = tr.getAttribute('data-engel-neden') || 'Bu işçi seçilen mesai tipi için uygun değil.';
                uyariGoster(neden, 'uyari');
                return;
            }
            if (cb.disabled) {
                e.preventDefault();
                return;
            }

            if (e.target !== cb && !e.target.closest('label.it-mesai-secim')) {
                cb.checked = !cb.checked;
            }
            setTimeout(seciliSayisiniGuncelle, 0);
        });

        kok.addEventListener('change', function (e) {
            if (e.target && e.target.matches && e.target.matches('input[data-it-mesai-sec]')) {
                seciliSayisiniGuncelle();
            }
        });

        if (tumSecBtn) {
            tumSecBtn.addEventListener('click', function () {
                var uygunlar = qsa('.it-mesai-satir', kok).filter(function (tr) {
                    if (tr.hidden) return false;
                    var cb = qs('input[data-it-mesai-sec]', tr);
                    return cb && !cb.disabled;
                });
                if (!uygunlar.length) return;
                var hepsiSecili = uygunlar.every(function (tr) {
                    return qs('input[data-it-mesai-sec]', tr).checked;
                });
                uygunlar.forEach(function (tr) {
                    qs('input[data-it-mesai-sec]', tr).checked = !hepsiSecili;
                });
                seciliSayisiniGuncelle();
            });
        }

        if (kaydetBtn) {
            kaydetBtn.addEventListener('click', function () {
                var seciliIds = qsa('input[data-it-mesai-sec]:checked', kok)
                    .filter(function (cb) { return !cb.disabled; })
                    .map(function (cb) { return parseInt(cb.value, 10); })
                    .filter(function (n) { return n > 0; });
                if (!seciliIds.length) {
                    uyariGoster('Lütfen mesai eklenecek en az bir işçi seçin.', 'uyari');
                    return;
                }
                var tip = tipInput ? tipInput.value : 'tam';
                var tarih = tarihInput ? tarihInput.value : '';
                var fazlaSaat = (tip === 'fazla' && fazlaSelect) ? parseInt(fazlaSelect.value || '1', 10) : 0;
                var sadeceF = tip === 'fazla' && !!(sadeceFazla && sadeceFazla.checked);

                kaydetBtn.disabled = true;
                var eskiYazi = kaydetBtn.textContent;
                kaydetBtn.textContent = 'Kaydediliyor…';

                apiPost({
                    action: 'mesai_toplu_ekle',
                    tarih: tarih,
                    tip: tip,
                    fazla_saat: fazlaSaat,
                    sadece_fazla: sadeceF ? 1 : 0,
                    isci_ids: seciliIds,
                    cavus_uid: cavusUid(kok)
                }).then(function (j) {
                    var engList = Array.isArray(j.engellenen) ? j.engellenen.map(function (x) {
                        return (x.ad_soyad ? x.ad_soyad + ': ' : '') + (x.neden || '');
                    }) : [];
                    var tur = (j.eklenen && j.eklenen.length > 0) ? (engList.length ? 'uyari' : 'basari') : 'hata';
                    flashKaydet(tur, j.mesaj || 'Mesai işlemi tamamlandı.', engList);
                    window.location.href = 'isci_takip_mesai.php?tarih=' + encodeURIComponent(tarih)
                        + '&tip=' + encodeURIComponent(tip)
                        + (tip === 'fazla' ? '&saat=' + encodeURIComponent(fazlaSaat) : '')
                        + (sadeceF ? '&sadece=1' : '')
                        + '&listele=1'
                        + (cavusUid(kok) > 0 ? '&cavus_uid=' + encodeURIComponent(cavusUid(kok)) : '');
                }).catch(function (err) {
                    kaydetBtn.disabled = false;
                    kaydetBtn.textContent = eskiYazi;
                    uyariGoster(err.message || 'Mesai kaydedilemedi.', 'hata');
                });
            });
        }

        seciliSayisiniGuncelle();
    }

    // ── 2. İşçi Listesi (#itListeKok) ──
    function initListe() {
        var kok = qs('#itListeKok');
        if (!kok) return;

        kok.addEventListener('click', function (e) {
            var btn = e.target && e.target.closest ? e.target.closest('[data-it-durum-btn]') : null;
            if (!btn) return;
            e.preventDefault();
            var isciId = parseInt(btn.getAttribute('data-isci-id') || '0', 10);
            var yeniAktif = parseInt(btn.getAttribute('data-aktif') || '0', 10) === 1 ? 1 : 0;
            var isim = btn.getAttribute('data-isim') || 'Bu işçiyi';
            if (!isciId) return;
            var soru = isim + ' isimli işçiyi ' + (yeniAktif === 1 ? 'AKTİF' : 'PASİF') + ' duruma almak istiyor musunuz?';
            if (!window.confirm(soru)) return;

            btn.disabled = true;
            apiPost({
                action: 'isci_durum',
                isci_id: isciId,
                aktif: yeniAktif,
                cavus_uid: cavusUid(kok)
            }).then(function (j) {
                flashKaydet('basari', j.mesaj || 'İşçi durumu güncellendi.');
                window.location.reload();
            }).catch(function (err) {
                btn.disabled = false;
                durum(err.message || 'Durum değiştirilemedi.', 'hata');
            });
        });
    }

    // ── 3. Ücret Girişi (#itUcretForm / #itUcretKok) ──
    function initUcret() {
        var form = qs('#itUcretForm');
        var kok = qs('#itUcretKok') || (form ? form.closest('[data-it-cavus-uid]') : null);
        if (!form && !kok) return;

        var kapsamKutu = form || kok;
        var kapsamEls = qsa('[data-it-ucret-kapsam]', kapsamKutu);
        var kapsamHidden = qs('#itUcretKapsam', kapsamKutu) || qs('input[type="hidden"][name="kapsam"]', kapsamKutu);
        var tipAlani = qs('#itUcretTipAlani', kapsamKutu);
        var tipSelect = qs('#itUcretTipSec', kapsamKutu) || (tipAlani ? qs('select', tipAlani) : null);
        var tumuneCb = qs('#itUcretTumune', kapsamKutu);
        var isciAlani = qs('#itUcretIsciAlani', kapsamKutu);
        var araInput = qs('#itUcretIsciAra', kapsamKutu);
        var tamInput = qs('#itUcretTam', kapsamKutu);
        var ciftOnizleme = qs('#itUcretCiftOnizleme', kapsamKutu);

        function aktifKapsamBul() {
            if (kapsamEls.length) {
                for (var i = 0; i < kapsamEls.length; i++) {
                    var el = kapsamEls[i];
                    if (el.tagName === 'INPUT' && el.checked) {
                        return el.value || 'tumu';
                    }
                    if (el.tagName !== 'INPUT' && (el.classList.contains('is-aktif') || el.getAttribute('aria-pressed') === 'true')) {
                        return el.getAttribute('data-it-ucret-kapsam') || el.getAttribute('data-kapsam') || 'tumu';
                    }
                }
                if (kapsamHidden && kapsamHidden.value) return kapsamHidden.value;
            }
            if (tumuneCb) return tumuneCb.checked ? 'tumu' : 'isci';
            return 'tumu';
        }

        function kapsamDurumGuncelle(secilen) {
            var k = secilen || aktifKapsamBul();
            if (k !== 'tip' && k !== 'tumu' && k !== 'isci') k = 'tumu';
            if (kapsamHidden) kapsamHidden.value = k;

            kapsamEls.forEach(function (el) {
                if (el.tagName === 'INPUT') {
                    var akt = (el.value || '') === k;
                    el.checked = akt;
                    var kart = el.closest('.it-kapsam-sec');
                    if (kart) kart.classList.toggle('is-aktif', akt);
                } else {
                    var dv = el.getAttribute('data-it-ucret-kapsam') || el.getAttribute('data-kapsam') || '';
                    var aktBtn = dv === k;
                    el.classList.toggle('is-aktif', aktBtn);
                    el.setAttribute('aria-pressed', aktBtn ? 'true' : 'false');
                }
            });

            if (tipAlani) tipAlani.hidden = (k !== 'tip');
            if (tipSelect) tipSelect.required = (k === 'tip');
            if (isciAlani) isciAlani.hidden = (k !== 'isci');
        }

        if (kapsamEls.length) {
            kapsamEls.forEach(function (el) {
                if (el.tagName === 'INPUT') {
                    el.addEventListener('change', function () {
                        if (el.checked) kapsamDurumGuncelle(el.value);
                    });
                } else {
                    el.addEventListener('click', function () {
                        kapsamDurumGuncelle(el.getAttribute('data-it-ucret-kapsam') || el.getAttribute('data-kapsam') || 'tumu');
                    });
                }
            });
            kapsamDurumGuncelle();
        } else if (tumuneCb) {
            tumuneCb.addEventListener('change', function () {
                kapsamDurumGuncelle(tumuneCb.checked ? 'tumu' : 'isci');
            });
            kapsamDurumGuncelle(tumuneCb.checked ? 'tumu' : 'isci');
        }

        if (araInput) {
            araInput.addEventListener('input', function () {
                var q = trUpper(araInput.value).trim();
                qsa('[data-it-ucret-isci]').forEach(function (el) {
                    var isim = trUpper(el.getAttribute('data-isim') || el.textContent || '');
                    el.hidden = q !== '' && isim.indexOf(q) < 0;
                });
            });
        }

        function ciftGuncelle() {
            if (!tamInput || !ciftOnizleme) return;
            var tam = tutarCoz(tamInput.value);
            ciftOnizleme.textContent = paraFmt(tam > 0 ? tam * 2 : 0);
        }
        if (tamInput) {
            tamInput.addEventListener('input', ciftGuncelle);
            tamInput.addEventListener('change', ciftGuncelle);
            ciftGuncelle();
        }

        document.addEventListener('click', function (e) {
            var silBtn = e.target && e.target.closest ? e.target.closest('[data-it-ucret-sil]') : null;
            if (!silBtn) return;
            e.preventDefault();
            var uid = parseInt(silBtn.getAttribute('data-ucret-id') || silBtn.getAttribute('data-it-ucret-sil') || '0', 10);
            if (!uid) return;
            if (!window.confirm('Bu ücret tanımını silmek istediğinize emin misiniz?')) return;
            silBtn.disabled = true;
            apiPost({
                action: 'ucret_sil',
                ucret_id: uid,
                cavus_uid: cavusUid(kok)
            }).then(function (j) {
                flashKaydet('basari', j.mesaj || 'Ücret tanımı silindi.');
                window.location.reload();
            }).catch(function (err) {
                silBtn.disabled = false;
                durum(err.message || 'Ücret tanımı silinemedi.', 'hata');
            });
        });
    }

    // ── 4. Ödeme Girişi (#itOdemeKok) ──
    function initOdeme() {
        var kok = qs('#itOdemeKok');
        if (!kok) return;

        var modal = qs('#itOdemeModal');
        var form = qs('#itOdemeForm');
        var isciIdInput = qs('#itOdemeIsciId');
        var isciBaslik = qs('#itOdemeIsciBaslik');
        var kalanBilgi = qs('#itOdemeKalanBilgi');
        var tutarInput = qs('#itOdemeTutar');
        var hataKutu = qs('#itOdemeHata');

        var iptalModal = qs('#itOdemeIptalModal');
        var iptalForm = qs('#itOdemeIptalForm');
        var iptalIdInput = qs('#itOdemeIptalId');
        var iptalBilgi = qs('#itOdemeIptalBilgi');
        var iptalNedenInput = qs('#itOdemeIptalNeden');
        var iptalHata = qs('#itOdemeIptalHata');

        kok.addEventListener('click', function (e) {
            var acBtn = e.target && e.target.closest ? e.target.closest('[data-it-odeme-ac]') : null;
            if (acBtn && modal) {
                e.preventDefault();
                var iid = acBtn.getAttribute('data-isci-id') || '';
                var isim = acBtn.getAttribute('data-isim') || '';
                var kalan = acBtn.getAttribute('data-kalan') || '';
                if (isciIdInput) isciIdInput.value = iid;
                if (isciBaslik) isciBaslik.textContent = isim;
                if (kalanBilgi) {
                    if (kalanBilgi.classList.contains('pm-calc-val')) {
                        kalanBilgi.textContent = kalan !== '' ? kalan : '0,00 ₺';
                    } else {
                        kalanBilgi.textContent = kalan !== '' ? ('Kalan Alacak: ' + kalan) : '';
                    }
                }
                if (hataKutu) { hataKutu.textContent = ''; hataKutu.hidden = true; }
                if (tutarInput) {
                    var hamTutar = acBtn.getAttribute('data-kalan-tutar') || '';
                    tutarInput.value = hamTutar;
                }
                modalAc(modal, tutarInput);
                return;
            }

            var iptalBtn = e.target && e.target.closest ? e.target.closest('[data-it-odeme-iptal]') : null;
            if (iptalBtn) {
                e.preventDefault();
                var odemeId = parseInt(iptalBtn.getAttribute('data-odeme-id') || iptalBtn.getAttribute('data-it-odeme-iptal') || '0', 10);
                if (!odemeId) return;
                var bilgi = iptalBtn.getAttribute('data-etiket') || iptalBtn.getAttribute('data-isim') || '';
                if (iptalModal && iptalForm) {
                    if (iptalIdInput) iptalIdInput.value = String(odemeId);
                    if (iptalBilgi) iptalBilgi.textContent = bilgi;
                    if (iptalNedenInput) iptalNedenInput.value = '';
                    if (iptalHata) { iptalHata.textContent = ''; iptalHata.hidden = true; }
                    modalAc(iptalModal, iptalNedenInput);
                    return;
                }
                var neden = window.prompt((bilgi ? bilgi + '\n' : '') + 'Ödeme iptal nedenini yazın (zorunlu):');
                if (neden === null) return;
                neden = trUpper(neden).trim();
                if (!neden) {
                    durum('İptal nedeni zorunludur.', 'uyari');
                    return;
                }
                iptalBtn.disabled = true;
                apiPost({
                    action: 'odeme_iptal',
                    odeme_id: odemeId,
                    iptal_nedeni: neden,
                    cavus_uid: cavusUid(kok)
                }).then(function (j) {
                    flashKaydet('basari', j.mesaj || 'Ödeme iptal edildi.');
                    window.location.reload();
                }).catch(function (err) {
                    iptalBtn.disabled = false;
                    durum(err.message || 'Ödeme iptal edilemedi.', 'hata');
                });
            }
        });

        if (form) {
            form.addEventListener('submit', function (e) {
                e.preventDefault();
                if (hataKutu) { hataKutu.textContent = ''; hataKutu.hidden = true; }
                var submitBtn = qs('button[type="submit"]', form);
                var fd = new FormData(form);
                var payload = {
                    action: 'odeme_kaydet',
                    isci_id: parseInt(fd.get('isci_id') || '0', 10),
                    odeme_tarihi: String(fd.get('odeme_tarihi') || ''),
                    tutar: String(fd.get('tutar') || ''),
                    odeme_tipi: String(fd.get('odeme_tipi') || 'NAKIT'),
                    aciklama: String(fd.get('aciklama') || ''),
                    cavus_uid: cavusUid(kok)
                };
                if (submitBtn) submitBtn.disabled = true;
                apiPost(payload).then(function (j) {
                    modalKapat(modal);
                    flashKaydet('basari', j.mesaj || 'Ödeme kaydedildi.');
                    window.location.reload();
                }).catch(function (err) {
                    if (submitBtn) submitBtn.disabled = false;
                    if (hataKutu) {
                        hataKutu.textContent = err.message || 'Ödeme kaydedilemedi.';
                        hataKutu.hidden = false;
                    } else {
                        durum(err.message || 'Ödeme kaydedilemedi.', 'hata');
                    }
                });
            });
        }

        if (iptalForm) {
            iptalForm.addEventListener('submit', function (e) {
                e.preventDefault();
                if (iptalHata) { iptalHata.textContent = ''; iptalHata.hidden = true; }
                var submitBtn = qs('button[type="submit"]', iptalForm);
                var odemeId = parseInt((iptalIdInput && iptalIdInput.value) || '0', 10);
                var neden = iptalNedenInput ? trUpper(iptalNedenInput.value).trim() : '';
                if (!neden) {
                    if (iptalHata) { iptalHata.textContent = 'İptal nedeni zorunludur.'; iptalHata.hidden = false; }
                    return;
                }
                if (submitBtn) submitBtn.disabled = true;
                apiPost({
                    action: 'odeme_iptal',
                    odeme_id: odemeId,
                    iptal_nedeni: neden,
                    cavus_uid: cavusUid(kok)
                }).then(function (j) {
                    modalKapat(iptalModal);
                    flashKaydet('basari', j.mesaj || 'Ödeme iptal edildi.');
                    window.location.reload();
                }).catch(function (err) {
                    if (submitBtn) submitBtn.disabled = false;
                    if (iptalHata) {
                        iptalHata.textContent = err.message || 'Ödeme iptal edilemedi.';
                        iptalHata.hidden = false;
                    }
                });
            });
        }
    }

    // ── 5. Cari Döküm + WhatsApp Resim Gönder (#itCariKok) ──
    function mobilMi() {
        var ua = navigator.userAgent || '';
        return /Android|iPhone|iPod|iPad/i.test(ua) || (/Macintosh/.test(ua) && (navigator.maxTouchPoints || 0) > 1);
    }
    function betikYukle(src) {
        return new Promise(function (ok, hata) {
            var s = document.createElement('script');
            s.src = src;
            s.onload = ok;
            s.onerror = function () { hata(new Error(src + ' yüklenemedi.')); };
            document.head.appendChild(s);
        });
    }
    function indirPng(blob, dosya) {
        var url = URL.createObjectURL(blob);
        var a = document.createElement('a');
        a.href = url;
        a.download = dosya + '.png';
        document.body.appendChild(a);
        a.click();
        a.remove();
        setTimeout(function () { URL.revokeObjectURL(url); }, 4000);
    }
    function panoVar() {
        return !!(window.isSecureContext && navigator.clipboard && navigator.clipboard.write && window.ClipboardItem);
    }
    function panoyaYaz(blobVeyaSoz) {
        return navigator.clipboard.write([new window.ClipboardItem({ 'image/png': blobVeyaSoz })]);
    }

    function wpKartHtml(v) {
        var isci = v.isci || {};
        var ozet = v.ozet || {};
        var hareketler = Array.isArray(v.hareketler) ? v.hareketler : [];
        var fDeger = function (x) {
            return typeof x === 'number' ? paraFmt(x) : String(x == null ? '0,00 ₺' : x);
        };
        var donem = v.donem || v.tarih_araligi || ((v.baslangic || v.bitis) ? (tarihTr(v.baslangic) + ' — ' + tarihTr(v.bitis)) : 'Tüm Zamanlar');
        var kimlikMetin = isci.kimlik || (isci.tc ? ('TC: ' + isci.tc) : (isci.yabanci ? (isci.pasaport_no ? ('PASAPORT: ' + isci.pasaport_no) : 'YABANCI') : '—'));
        var tipMetin = isci.tip || isci.isci_tipi_ad || '';
        var ustMetaParcalar = [kimlikMetin, 'Tel: ' + (isci.telefon || '—')];
        if (tipMetin) ustMetaParcalar.push('Tip: ' + tipMetin);

        var html = '<div class="it-wp-kart" style="box-sizing:border-box;width:720px;padding:24px 26px 20px;background:#ffffff;color:#111827;font-family:-apple-system,Segoe UI,Roboto,Arial,sans-serif;font-size:14px;line-height:1.4;border-top:8px solid #1d6cf0;text-align:left;">';
        html += '<table style="width:100%;border-collapse:collapse;margin-bottom:14px;"><tbody><tr>';
        html += '<td style="border:0;padding:0;background:#ffffff;vertical-align:top;"><div style="font-size:11px;font-weight:700;letter-spacing:.08em;color:#1d6cf0;text-transform:uppercase;">İŞÇİ CARİ EKSTRESİ</div>';
        html += '<div style="font-size:21px;font-weight:800;color:#111827;margin-top:2px;">' + esc(isci.ad_soyad || '') + '</div>';
        html += '<div style="font-size:13px;color:#4b5563;margin-top:3px;">' + esc(ustMetaParcalar.join(' · ')) + '</div></td>';
        html += '<td style="border:0;padding:0;background:#ffffff;text-align:right;vertical-align:top;">';
        if (v.cavus) html += '<div style="font-size:13px;font-weight:700;color:#111827;">Çavuş: ' + esc(v.cavus) + '</div>';
        html += '<div style="font-size:12px;color:#4b5563;margin-top:2px;">Dönem: ' + esc(donem) + '</div>';
        html += '<div style="font-size:11px;color:#6b7280;margin-top:2px;">' + esc(v.olusturma || '') + '</div></td>';
        html += '</tr></tbody></table>';

        // 4 Özet Kutusu (html2canvas uyumlu tablo düzeni)
        html += '<table style="width:100%;border-collapse:separate;border-spacing:8px 0;margin:0 -8px 16px;"><tbody><tr>';
        var kutular = [
            { l: 'DEVİR BAKİYE', d: fDeger(ozet.devir), c: '#111827', bg: '#f8fafc', bc: '#cbd5e1' },
            { l: 'DÖNEM HAKEDİŞ', d: fDeger(ozet.donem_hakedis), c: '#15803d', bg: '#f0fdf4', bc: '#86efac' },
            { l: 'DÖNEM ÖDEME', d: fDeger(ozet.donem_odeme), c: '#1d4ed8', bg: '#eff6ff', bc: '#93c5fd' },
            { l: 'KALAN ALACAK', d: fDeger(ozet.kalan_alacak), c: '#b45309', bg: '#fffbeb', bc: '#fcd34d' }
        ];
        kutular.forEach(function (k) {
            html += '<td style="width:25%;padding:10px 10px;border:1px solid ' + k.bc + ';background:' + k.bg + ';border-radius:8px;vertical-align:top;">';
            html += '<div style="font-size:10px;font-weight:700;color:#4b5563;letter-spacing:.04em;">' + esc(k.l) + '</div>';
            html += '<div style="font-size:15px;font-weight:800;color:' + k.c + ';margin-top:3px;font-variant-numeric:tabular-nums;">' + esc(k.d) + '</div>';
            html += '</td>';
        });
        html += '</tr></tbody></table>';

        // Hareket Tablosu
        html += '<table style="width:100%;border-collapse:collapse;font-size:13px;">';
        html += '<thead><tr>';
        html += '<th style="padding:8px 8px;background:#f1f5f9;color:#1e293b;border-bottom:2px solid #1d6cf0;text-align:left;width:88px;">Tarih</th>';
        html += '<th style="padding:8px 8px;background:#f1f5f9;color:#1e293b;border-bottom:2px solid #1d6cf0;text-align:left;width:68px;">Kod</th>';
        html += '<th style="padding:8px 8px;background:#f1f5f9;color:#1e293b;border-bottom:2px solid #1d6cf0;text-align:left;">Açıklama</th>';
        html += '<th style="padding:8px 8px;background:#f1f5f9;color:#1e293b;border-bottom:2px solid #1d6cf0;text-align:right;width:96px;">Hakediş</th>';
        html += '<th style="padding:8px 8px;background:#f1f5f9;color:#1e293b;border-bottom:2px solid #1d6cf0;text-align:right;width:96px;">Ödeme</th>';
        html += '<th style="padding:8px 8px;background:#f1f5f9;color:#1e293b;border-bottom:2px solid #1d6cf0;text-align:right;width:104px;">Bakiye</th>';
        html += '</tr></thead><tbody>';
        if (!hareketler.length) {
            html += '<tr><td colspan="6" style="padding:14px 8px;text-align:center;color:#6b7280;border-bottom:1px solid #e5e7eb;">Bu dönemde hareket bulunmuyor.</td></tr>';
        } else {
            hareketler.forEach(function (h) {
                var hak = Number(h.hakedis || 0);
                var ode = Number(h.odeme || 0);
                var bak = Number(h.bakiye || 0);
                html += '<tr>';
                html += '<td style="padding:7px 8px;border-bottom:1px solid #e5e7eb;white-space:nowrap;">' + esc(tarihTr(h.tarih)) + '</td>';
                html += '<td style="padding:7px 8px;border-bottom:1px solid #e5e7eb;font-weight:700;">' + esc(h.kod || '') + '</td>';
                html += '<td style="padding:7px 8px;border-bottom:1px solid #e5e7eb;">' + esc(h.aciklama || '') + '</td>';
                html += '<td style="padding:7px 8px;border-bottom:1px solid #e5e7eb;text-align:right;font-variant-numeric:tabular-nums;color:#15803d;">' + (hak > 0 ? esc(paraFmt(hak)) : '—') + '</td>';
                html += '<td style="padding:7px 8px;border-bottom:1px solid #e5e7eb;text-align:right;font-variant-numeric:tabular-nums;color:#1d4ed8;">' + (ode > 0 ? esc(paraFmt(ode)) : '—') + '</td>';
                html += '<td style="padding:7px 8px;border-bottom:1px solid #e5e7eb;text-align:right;font-weight:700;font-variant-numeric:tabular-nums;">' + esc(paraFmt(bak)) + '</td>';
                html += '</tr>';
            });
        }
        html += '</tbody></table>';
        html += '<div style="margin-top:12px;padding-top:8px;border-top:1px solid #e5e7eb;font-size:11px;color:#6b7280;text-align:right;">İşçi Takip · Oluşturulma: ' + esc(v.olusturma || new Date().toLocaleString('tr-TR')) + '</div>';
        html += '</div>';
        return html;
    }

    async function wpPngUret(v) {
        if (!window.html2canvas) {
            await betikYukle('halkayit/html2canvas.min.js');
        }
        var tutucu = document.createElement('div');
        tutucu.setAttribute('aria-hidden', 'true');
        tutucu.style.cssText = 'position:fixed;left:-100000px;top:0;width:720px;background:#ffffff;z-index:-1;pointer-events:none;';
        tutucu.innerHTML = wpKartHtml(v);
        document.body.appendChild(tutucu);
        try {
            if (document.fonts && document.fonts.ready) {
                try { await document.fonts.ready; } catch (_) {}
            }
            var kart = qs('.it-wp-kart', tutucu);
            var kanvas = await window.html2canvas(kart, { scale: 2, backgroundColor: '#ffffff', logging: false });
            return await new Promise(function (ok, hata) {
                kanvas.toBlob(function (b) {
                    if (b) ok(b);
                    else hata(new Error('Ekstre görseli oluşturulamadı.'));
                }, 'image/png');
            });
        } finally {
            tutucu.remove();
        }
    }

    function initCari() {
        var kok = qs('#itCariKok');
        if (!kok) return;

        var araInput = qs('#itCariIsciAra', kok);
        var secSelect = qs('#itCariIsciSec', kok);
        var sorgulaBtn = qs('#itCariSorgulaBtn', kok);
        var listeKutu = qs('#itCariIsciListe', kok);

        if (araInput && secSelect) {
            var tumSecenekler = Array.prototype.slice.call(secSelect.options).map(function (o) {
                return { value: o.value, text: o.textContent, selected: o.selected };
            });

            if (!listeKutu) {
                listeKutu = document.createElement('div');
                listeKutu.id = 'itCariIsciListe';
                listeKutu.className = 'it-cari-sec-liste';
                listeKutu.hidden = true;
                araInput.parentNode.insertBefore(listeKutu, araInput.nextSibling);
            }

            function sorgulaDurum() {
                if (sorgulaBtn) sorgulaBtn.disabled = !secSelect.value;
            }

            function filtreUygula(listeAcik) {
                var q = trUpper(araInput.value).trim();
                var seciliDeger = secSelect.value;
                secSelect.innerHTML = '';
                var eslesenler = [];

                tumSecenekler.forEach(function (opt) {
                    if (!opt.value) {
                        var o0 = document.createElement('option');
                        o0.value = opt.value;
                        o0.textContent = opt.text;
                        secSelect.appendChild(o0);
                        return;
                    }
                    if (q === '' || trUpper(opt.text).indexOf(q) >= 0) {
                        var o = document.createElement('option');
                        o.value = opt.value;
                        o.textContent = opt.text;
                        if (opt.value === seciliDeger) o.selected = true;
                        secSelect.appendChild(o);
                        eslesenler.push(opt);
                    }
                });

                if (listeKutu) {
                    if (listeAcik && q !== '') {
                        listeKutu.innerHTML = eslesenler.length
                            ? eslesenler.map(function (item) {
                                var cls = 'it-cari-sec-oge' + (item.value === secSelect.value ? ' is-secili' : '');
                                return '<button type="button" class="' + cls + '" data-it-cari-sec-item="' + esc(item.value) + '">' + esc(item.text) + '</button>';
                            }).join('')
                            : '<div class="it-cari-sec-oge muted">Eşleşen işçi bulunamadı.</div>';
                        listeKutu.hidden = false;
                    } else {
                        listeKutu.hidden = true;
                    }
                }
                sorgulaDurum();
            }

            araInput.addEventListener('input', function () { filtreUygula(true); });
            araInput.addEventListener('focus', function () {
                if (araInput.value.trim() !== '') filtreUygula(true);
            });
            secSelect.addEventListener('change', sorgulaDurum);

            listeKutu.addEventListener('click', function (e) {
                var btn = e.target && e.target.closest ? e.target.closest('[data-it-cari-sec-item]') : null;
                if (!btn) return;
                var val = btn.getAttribute('data-it-cari-sec-item') || '';
                if (!val) return;
                secSelect.innerHTML = '';
                tumSecenekler.forEach(function (opt) {
                    var o = document.createElement('option');
                    o.value = opt.value;
                    o.textContent = opt.text;
                    if (opt.value === val) o.selected = true;
                    secSelect.appendChild(o);
                });
                secSelect.value = val;
                araInput.value = btn.textContent || '';
                listeKutu.hidden = true;
                sorgulaDurum();
                var f = secSelect.form;
                if (f) f.submit();
            });

            document.addEventListener('click', function (e) {
                if (listeKutu && !listeKutu.hidden && !araInput.contains(e.target) && !listeKutu.contains(e.target)) {
                    listeKutu.hidden = true;
                }
            });
            sorgulaDurum();
        }

        // WhatsApp Resim Gönder
        var wpBtn = qs('#itCariWpBtn', kok);
        var wpVeriEl = qs('#itCariWpVeri', kok);
        var wpMesgul = false;
        var PANO_OK = "✅ Ekstre resmi panoya kopyalandı — WhatsApp'ta yapıştırın (Ctrl+V)";
        var INDI_OK = "⬇️ PNG indirildi — WhatsApp'a ekleyin.";

        if (wpBtn && wpVeriEl) {
            wpBtn.addEventListener('click', async function () {
                if (wpMesgul) return;
                var veri = null;
                try {
                    veri = JSON.parse(wpVeriEl.textContent || '{}');
                } catch (_) {
                    durum('Ekstre verisi okunamadı.', 'hata');
                    return;
                }
                var dosyaAd = (veri.dosya || 'isci_cari_ekstre').replace(/[^A-Za-z0-9_.-]+/g, '_');
                var mobil = mobilMi();

                wpMesgul = true;
                wpBtn.disabled = true;
                durum('⏳ Ekstre görseli hazırlanıyor…', 'bilgi');

                var uretim = wpPngUret(veri);
                uretim.catch(function () {});

                try {
                    if (!mobil && panoVar()) {
                        var panoSoz = null;
                        try {
                            panoSoz = panoyaYaz(uretim);
                            panoSoz.catch(function () {});
                        } catch (_) {
                            panoSoz = null;
                        }
                        var blobMasa = await uretim;
                        try {
                            if (panoSoz) await panoSoz;
                            else await panoyaYaz(blobMasa);
                            durum(PANO_OK, 'ok', [
                                { etiket: '⬇️ PNG İndir', fn: function () { indirPng(blobMasa, dosyaAd); durum(INDI_OK, 'ok'); } }
                            ]);
                        } catch (_) {
                            durum('Ekstre görseli hazır — panoya otomatik kopyalanamadı.', 'uyari', [
                                { etiket: '📋 Kopyala', fn: function () {
                                    return panoyaYaz(blobMasa).then(function () { durum(PANO_OK, 'ok'); }, function () { indirPng(blobMasa, dosyaAd); durum(INDI_OK, 'ok'); });
                                } },
                                { etiket: '⬇️ PNG İndir', fn: function () { indirPng(blobMasa, dosyaAd); durum(INDI_OK, 'ok'); } }
                            ]);
                        }
                        return;
                    }

                    var blob = await uretim;
                    var dosyaObj = new File([blob], dosyaAd + '.png', { type: 'image/png' });
                    var paylasVeri = { files: [dosyaObj], title: veri.baslik || 'İşçi Cari Ekstresi' };

                    if (mobil && navigator.share && (!navigator.canShare || navigator.canShare({ files: [dosyaObj] }))) {
                        try {
                            await navigator.share(paylasVeri);
                            durumGizle();
                        } catch (err) {
                            if (err && err.name === 'NotAllowedError') {
                                durum('Ekstre görseli hazır.', 'uyari', [
                                    { etiket: '📤 WhatsApp ile Paylaş', fn: function () {
                                        return navigator.share(paylasVeri).then(durumGizle, function (e2) {
                                            if (e2 && e2.name === 'AbortError') durumGizle();
                                            else { indirPng(blob, dosyaAd); durum(INDI_OK, 'ok'); }
                                        });
                                    } },
                                    { etiket: '⬇️ PNG İndir', fn: function () { indirPng(blob, dosyaAd); durum(INDI_OK, 'ok'); } }
                                ]);
                            } else if (err && err.name === 'AbortError') {
                                durumGizle();
                            } else {
                                indirPng(blob, dosyaAd);
                                durum(INDI_OK, 'ok');
                            }
                        }
                        return;
                    }

                    indirPng(blob, dosyaAd);
                    durum(INDI_OK, 'ok');
                } catch (err) {
                    if (err && err.name === 'AbortError') { durumGizle(); return; }
                    durum('Ekstre paylaşılamadı: ' + (err && err.message ? err.message : err), 'hata');
                } finally {
                    wpMesgul = false;
                    wpBtn.disabled = false;
                }
            });
        }
    }

    // ── 6. Aylık Puantaj (#itPuantajKok) ──
    function initPuantaj() {
        var kok = qs('#itPuantajKok');
        if (!kok) return;

        var modal = qs('#itHucreModal');
        var form = qs('#itHucreForm');
        var isciIdInput = qs('#itHucreIsciId');
        var tarihInput = qs('#itHucreTarih');
        var gunTipiInput = qs('#itHucreGunTipi');
        var fazlaSelect = qs('#itHucreFazla');
        var notInput = qs('#itHucreNot');
        var baslikEl = qs('#itHucreBaslik');
        var temizleBtn = qs('#itHucreTemizleBtn');
        var hucreHata = qs('#itHucreHata');

        function hucreGunTipiSec(tip) {
            if (gunTipiInput) gunTipiInput.value = tip;
            qsa('[data-it-hucre-gun]', modal || kok).forEach(function (b) {
                var akt = (b.getAttribute('data-tip') || '') === tip;
                b.classList.toggle('is-aktif', akt);
                b.setAttribute('aria-pressed', akt ? 'true' : 'false');
            });
        }

        kok.addEventListener('click', function (e) {
            var gunBtn = e.target && e.target.closest ? e.target.closest('[data-it-hucre-gun]') : null;
            if (gunBtn) {
                e.preventDefault();
                hucreGunTipiSec(gunBtn.getAttribute('data-tip') || '');
                return;
            }

            var hucre = e.target && e.target.closest ? e.target.closest('[data-it-hucre]') : null;
            if (hucre && modal) {
                e.preventDefault();
                var iid = hucre.getAttribute('data-isci-id') || '';
                var isim = hucre.getAttribute('data-isim') || '';
                var tarih = hucre.getAttribute('data-tarih') || '';
                var gunTipi = hucre.getAttribute('data-gun-tipi') || '';
                var fazlaSaat = hucre.getAttribute('data-fazla-saat') || '0';
                var notlar = hucre.getAttribute('data-notlar') || '';

                if (isciIdInput) isciIdInput.value = iid;
                if (tarihInput) tarihInput.value = tarih;
                if (baslikEl) baslikEl.textContent = (isim ? isim + ' · ' : '') + tarihTr(tarih);
                hucreGunTipiSec(gunTipi);
                if (fazlaSelect) fazlaSelect.value = String(fazlaSaat);
                if (notInput) notInput.value = notlar;
                if (hucreHata) { hucreHata.textContent = ''; hucreHata.hidden = true; }
                modalAc(modal, fazlaSelect);
            }
        });

        if (modal && !kok.contains(modal)) {
            modal.addEventListener('click', function (e) {
                var gunBtn = e.target && e.target.closest ? e.target.closest('[data-it-hucre-gun]') : null;
                if (gunBtn) {
                    e.preventDefault();
                    hucreGunTipiSec(gunBtn.getAttribute('data-tip') || '');
                }
            });
        }

        if (form) {
            form.addEventListener('submit', function (e) {
                e.preventDefault();
                if (hucreHata) { hucreHata.textContent = ''; hucreHata.hidden = true; }
                var submitBtn = qs('button[type="submit"]', form);
                if (submitBtn) submitBtn.disabled = true;
                apiPost({
                    action: 'puantaj_hucre_kaydet',
                    isci_id: parseInt((isciIdInput && isciIdInput.value) || '0', 10),
                    tarih: (tarihInput && tarihInput.value) || '',
                    gun_tipi: (gunTipiInput && gunTipiInput.value) || '',
                    fazla_saat: parseInt((fazlaSelect && fazlaSelect.value) || '0', 10),
                    notlar: (notInput && notInput.value) || '',
                    zorla: 1,
                    cavus_uid: cavusUid(kok)
                }).then(function (j) {
                    modalKapat(modal);
                    flashKaydet('basari', j.mesaj || 'Puantaj hücresi güncellendi.');
                    window.location.reload();
                }).catch(function (err) {
                    if (submitBtn) submitBtn.disabled = false;
                    if (hucreHata) { hucreHata.textContent = err.message || 'Güncellenemedi.'; hucreHata.hidden = false; }
                    else durum(err.message || 'Güncellenemedi.', 'hata');
                });
            });
        }

        if (temizleBtn) {
            temizleBtn.addEventListener('click', function () {
                if (hucreHata) { hucreHata.textContent = ''; hucreHata.hidden = true; }
                temizleBtn.disabled = true;
                apiPost({
                    action: 'puantaj_hucre_kaydet',
                    isci_id: parseInt((isciIdInput && isciIdInput.value) || '0', 10),
                    tarih: (tarihInput && tarihInput.value) || '',
                    gun_tipi: '',
                    fazla_saat: 0,
                    notlar: '',
                    zorla: 1,
                    cavus_uid: cavusUid(kok)
                }).then(function (j) {
                    modalKapat(modal);
                    flashKaydet('basari', j.mesaj || 'Hücre temizlendi.');
                    window.location.reload();
                }).catch(function (err) {
                    temizleBtn.disabled = false;
                    if (hucreHata) { hucreHata.textContent = err.message || 'Temizlenemedi.'; hucreHata.hidden = false; }
                    else durum(err.message || 'Temizlenemedi.', 'hata');
                });
            });
        }

        // Toplu İşçi × Gün Seçimi ve Çubuk (#itPntCubuk)
        var cubuk = qs('#itPntCubuk', kok);
        var sayacEl = qs('#itPntSayac', kok);
        var tumIscilerCb = qs('#itPntTumIsciler', kok);
        var tipHidden = qs('#itPntTip', kok);
        var pntFazla = qs('#itPntFazlaSaat', kok);
        var pntFazlaKutu = qs('#itPntFazlaKutu', kok);
        var pntUstune = qs('#itPntUstuneYaz', kok);
        var uygulaBtn = qs('#itPntUygulaBtn', kok);
        var pntTip = (tipHidden && tipHidden.value) || 'tam';

        function seciliIsciIdleri() {
            var set = {};
            qsa('[data-it-pnt-isci]:checked', kok).forEach(function (cb) {
                var id = parseInt(cb.value || cb.getAttribute('data-isci-id') || '0', 10);
                if (id > 0) set[id] = true;
            });
            return Object.keys(set).map(Number);
        }
        function seciliTarihler() {
            var set = {};
            qsa('[data-it-pnt-gun]:checked', kok).forEach(function (cb) {
                var t = cb.value || cb.getAttribute('data-tarih') || '';
                if (t) set[t] = true;
            });
            return Object.keys(set).sort();
        }
        function pntCubukGuncelle() {
            var isciler = seciliIsciIdleri();
            var gunler = seciliTarihler();
            var isciSet = {};
            isciler.forEach(function (id) { isciSet[String(id)] = true; });
            var gunSet = {};
            gunler.forEach(function (t) { gunSet[t] = true; });

            qsa('tr[data-isci-id]', kok).forEach(function (tr) {
                tr.classList.toggle('it-pnt-ksec', !!isciSet[tr.getAttribute('data-isci-id')]);
            });
            qsa('.it-pnt-kisi[data-isci-id]', kok).forEach(function (card) {
                card.classList.toggle('it-pnt-ksec', !!isciSet[card.getAttribute('data-isci-id')]);
            });
            qsa('[data-tarih]', kok).forEach(function (el) {
                if (el.matches('th, td, button')) {
                    el.classList.toggle('it-pnt-gsec', !!gunSet[el.getAttribute('data-tarih')]);
                }
            });

            if (sayacEl) {
                sayacEl.textContent = isciler.length + ' işçi × ' + gunler.length + ' gün seçili';
            }
            if (cubuk) {
                cubuk.hidden = isciler.length === 0 && gunler.length === 0;
            }
            if (uygulaBtn) {
                uygulaBtn.disabled = isciler.length === 0 || gunler.length === 0;
            }
        }

        if (tumIscilerCb) {
            tumIscilerCb.addEventListener('change', function () {
                var cek = !!tumIscilerCb.checked;
                qsa('[data-it-pnt-isci]', kok).forEach(function (cb) {
                    var satir = cb.closest('tr, .it-pnt-kisi');
                    if (satir && satir.hidden) return;
                    cb.checked = cek;
                });
                pntCubukGuncelle();
            });
        }

        kok.addEventListener('change', function (e) {
            if (!e.target || !e.target.matches) return;
            if (e.target.matches('[data-it-pnt-isci]')) {
                var val = e.target.value || e.target.getAttribute('data-isci-id') || '';
                var c = e.target.checked;
                qsa('[data-it-pnt-isci]', kok).forEach(function (other) {
                    if ((other.value || other.getAttribute('data-isci-id') || '') === val) other.checked = c;
                });
                pntCubukGuncelle();
            } else if (e.target.matches('[data-it-pnt-gun]')) {
                var t = e.target.value || e.target.getAttribute('data-tarih') || '';
                var c2 = e.target.checked;
                qsa('[data-it-pnt-gun]', kok).forEach(function (other) {
                    if ((other.value || other.getAttribute('data-tarih') || '') === t) other.checked = c2;
                });
                pntCubukGuncelle();
            }
        });

        kok.addEventListener('click', function (e) {
            var gunSec = e.target && e.target.closest ? e.target.closest('[data-it-pnt-gunsec]') : null;
            if (gunSec) {
                e.preventDefault();
                var mod = gunSec.getAttribute('data-it-pnt-gunsec') || gunSec.getAttribute('data-mod') || 'tum';
                qsa('[data-it-pnt-gun]', kok).forEach(function (cb) {
                    var hs = cb.getAttribute('data-hs') === '1';
                    if (mod === 'tum') cb.checked = true;
                    else if (mod === 'haftaici') cb.checked = !hs;
                    else if (mod === 'haftasonu') cb.checked = hs;
                    else cb.checked = false;
                });
                pntCubukGuncelle();
                return;
            }

            var tipBtn = e.target && e.target.closest ? e.target.closest('[data-it-pnt-tip]') : null;
            if (tipBtn) {
                e.preventDefault();
                pntTip = tipBtn.getAttribute('data-it-pnt-tip') || tipBtn.getAttribute('data-tip') || 'tam';
                if (tipHidden) tipHidden.value = pntTip;
                qsa('[data-it-pnt-tip]', kok).forEach(function (b) {
                    var akt = b === tipBtn;
                    b.classList.toggle('is-aktif', akt);
                    b.setAttribute('aria-pressed', akt ? 'true' : 'false');
                });
                var fazlaMi = pntTip === 'fazla';
                if (pntFazlaKutu) pntFazlaKutu.hidden = !fazlaMi;
                else if (pntFazla) pntFazla.hidden = !fazlaMi;
            }
        });

        if (uygulaBtn) {
            uygulaBtn.addEventListener('click', function () {
                var isciIds = seciliIsciIdleri();
                var tarihler = seciliTarihler();
                if (!isciIds.length || !tarihler.length) {
                    durum('En az bir işçi ve bir gün seçin.', 'uyari');
                    return;
                }
                var saat = (pntTip === 'fazla' && pntFazla) ? parseInt(pntFazla.value || '1', 10) : 0;
                var ustune = pntUstune ? !!pntUstune.checked : false;
                if (pntTip === 'temizle' && !window.confirm(isciIds.length + ' işçi × ' + tarihler.length + ' gün için mevcut kayıtları temizlemek istiyor musunuz?')) {
                    return;
                }
                uygulaBtn.disabled = true;
                var eski = uygulaBtn.textContent;
                uygulaBtn.textContent = 'Uygulanıyor…';
                apiPost({
                    action: 'puantaj_toplu_uygula',
                    isci_ids: isciIds,
                    tarihler: tarihler,
                    tip: pntTip,
                    fazla_saat: saat,
                    ustune_yaz: ustune ? 1 : 0,
                    cavus_uid: cavusUid(kok)
                }).then(function (j) {
                    flashKaydet('basari', j.mesaj || 'Toplu puantaj uygulandı.');
                    window.location.reload();
                }).catch(function (err) {
                    uygulaBtn.disabled = false;
                    uygulaBtn.textContent = eski;
                    durum(err.message || 'Toplu işlem başarısız.', 'hata');
                });
            });
        }

        pntCubukGuncelle();
    }

    // ── 7. Tekil İşçi Formu: Yabancı / Kimlik Geçişi (#itIsciYabanci) ──
    function initKimlikSecim() {
        var yabanciCb = qs('#itIsciYabanci');
        var kimlikInp = qs('#itIsciTc') || qs('#itIsciKimlik');
        if (!yabanciCb || !kimlikInp) return;

        var etiket = qs('#itKimlikEtiket');
        var yardim = qs('#itKimlikYardim');

        function guncelle() {
            var yab = !!yabanciCb.checked;
            if (yab) {
                if (etiket) {
                    etiket.innerHTML = 'Pasaport No <span class="muted">(İsteğe Bağlı)</span>';
                }
                kimlikInp.required = false;
                kimlikInp.removeAttribute('required');
                kimlikInp.removeAttribute('minlength');
                kimlikInp.removeAttribute('pattern');
                kimlikInp.maxLength = 40;
                kimlikInp.setAttribute('inputmode', 'text');
                kimlikInp.setAttribute('data-buyuk-harf', 'ascii');
                kimlikInp.placeholder = 'Pasaport no (isteğe bağlı)';
                if (yardim) {
                    yardim.textContent = 'Yabancı uyruklu işçi için pasaport no isteğe bağlıdır (4–40 harf/rakam).';
                }
            } else {
                if (etiket) {
                    etiket.innerHTML = 'TC Kimlik No <span class="it-zorunlu" aria-hidden="true">*</span>';
                }
                kimlikInp.required = true;
                kimlikInp.setAttribute('required', 'required');
                kimlikInp.setAttribute('minlength', '11');
                kimlikInp.maxLength = 11;
                kimlikInp.setAttribute('pattern', '[1-9][0-9]{10}');
                kimlikInp.setAttribute('inputmode', 'numeric');
                kimlikInp.setAttribute('data-buyuk-harf', 'hayir');
                kimlikInp.placeholder = '11 haneli TC Kimlik No';
                if (yardim) {
                    yardim.textContent = '0 ile başlamayan 11 haneli geçerli TC Kimlik Numarası.';
                }
            }
        }

        yabanciCb.addEventListener('change', guncelle);
        guncelle();
    }

    // ── 8. İşçi Tipi Ayar Modalı (#itTipAyarModal) ──
    function initTipAyarModal() {
        var modal = qs('#itTipAyarModal');
        var form = modal ? qs('#itTipAyarForm', modal) : null;
        var listeEl = modal ? qs('#itTipAyarListe', modal) : null;
        if (!modal || !form || !listeEl) return;

        var kok = modal.closest('[data-it-cavus-uid]') || qs('[data-it-cavus-uid]');
        var veriEl = qs('#itTipAyarVeri');
        var tipler = [];
        if (veriEl && veriEl.textContent) {
            try {
                var parsed = JSON.parse(veriEl.textContent);
                if (Array.isArray(parsed)) tipler = parsed;
            } catch (_) { tipler = []; }
        }

        var idInput = qs('#itTipAyarId', form);
        var isimInput = qs('#itTipAyarIsim', form);
        var kaydetBtn = qs('#itTipAyarKaydetBtn', form);
        var vazgecBtn = qs('#itTipAyarVazgecBtn', form);
        var hataKutu = qs('#itTipAyarHata', modal);
        var canEdit = modal.getAttribute('data-it-can-edit') === '1';
        var canDelete = modal.getAttribute('data-it-can-delete') === '1';

        function modalHataGoster(msg) {
            if (!hataKutu) return;
            if (!msg) {
                hataKutu.textContent = '';
                hataKutu.hidden = true;
                return;
            }
            hataKutu.textContent = msg;
            hataKutu.hidden = false;
        }

        function tipBul(id) {
            var n = parseInt(id || '0', 10);
            for (var i = 0; i < tipler.length; i++) {
                if (parseInt(tipler[i].id, 10) === n) return tipler[i];
            }
            return null;
        }

        function formSifirla() {
            if (idInput) idInput.value = '0';
            if (isimInput) isimInput.value = '';
            if (kaydetBtn) kaydetBtn.textContent = 'Kaydet';
            if (vazgecBtn) vazgecBtn.hidden = true;
        }

        function secimleriYenile(yeniTumTipler, yeniAktifTipler, secilecekYeniId) {
            var aktifListe = Array.isArray(yeniAktifTipler)
                ? yeniAktifTipler
                : (yeniTumTipler || []).filter(function (t) { return parseInt(t.aktif, 10) === 1; });

            qsa('[data-it-tip-select], #itIsciTipiSec, #itUcretTipSec').forEach(function (sel) {
                if (!sel || sel.tagName !== 'SELECT') return;
                var mevcut = String(sel.value || '');
                if (secilecekYeniId > 0 && (sel.id === 'itIsciTipiSec' || sel.id === 'itUcretTipSec')) {
                    mevcut = String(secilecekYeniId);
                }
                var ilkEtiket = '— Seçilmedi —';
                if (sel.options && sel.options.length && sel.options[0].value === '') {
                    ilkEtiket = sel.options[0].textContent || ilkEtiket;
                }
                var html = '<option value="">' + esc(ilkEtiket) + '</option>';
                var seciliBulundu = (mevcut === '');
                aktifListe.forEach(function (t) {
                    var tid = String(t.id);
                    if (tid === mevcut) seciliBulundu = true;
                    html += '<option value="' + esc(tid) + '">' + esc(t.ad || '') + '</option>';
                });
                if (!seciliBulundu && mevcut !== '' && sel.getAttribute('data-it-pasif-koru') === '1') {
                    var pasifTip = tipBul(mevcut);
                    if (pasifTip) {
                        html += '<option value="' + esc(String(pasifTip.id)) + '">' + esc((pasifTip.ad || '') + ' (Pasif)') + '</option>';
                        seciliBulundu = true;
                    }
                }
                sel.innerHTML = html;
                sel.value = seciliBulundu ? mevcut : '';
            });

            if (typeof window.__itTopluTiplerGuncelle === 'function') {
                window.__itTopluTiplerGuncelle(aktifListe);
            }
        }

        function listeCiz() {
            if (!tipler.length) {
                listeEl.innerHTML = '<p class="muted">Henüz işçi tipi tanımlanmamış.</p>';
                return;
            }
            listeEl.innerHTML = tipler.map(function (t) {
                var tid = parseInt(t.id, 10) || 0;
                var aktifMi = parseInt(t.aktif, 10) === 1;
                var say = parseInt(t.aktif_isci_say || 0, 10) || 0;
                var html = '<div class="it-tip-oge" data-tip-id="' + tid + '">';
                html += '<div class="it-tip-oge-bilgi">';
                html += '<span class="it-tip-oge-isim">' + esc(t.ad || '') + '</span>';
                html += '<span class="it-rozet ' + (aktifMi ? 'it-rozet-aktif' : 'it-rozet-pasif') + '">' + (aktifMi ? 'Aktif' : 'Pasif') + '</span>';
                html += '<span class="it-tip-oge-say">' + say + ' işçi</span>';
                html += '</div>';
                html += '<div class="it-tip-oge-islem">';
                if (canEdit) {
                    html += '<button type="button" class="btn btn-sm btn-ghost" data-tip-duzenle="' + tid + '">Düzenle</button>';
                    html += '<button type="button" class="btn btn-sm btn-ghost" data-tip-durum="' + tid + '">' + (aktifMi ? 'Pasif Yap' : 'Aktif Yap') + '</button>';
                }
                if (canDelete) {
                    html += '<button type="button" class="btn btn-sm btn-danger" data-tip-sil="' + tid + '">Sil</button>';
                }
                html += '</div></div>';
                return html;
            }).join('');
        }

        qsa('#itTipAyarAcBtn, [data-it-tip-ayar-ac]').forEach(function (btn) {
            btn.addEventListener('click', function (e) {
                e.preventDefault();
                modalHataGoster('');
                formSifirla();
                listeCiz();
                modalAc(modal, isimInput || modal);
            });
        });

        if (vazgecBtn) {
            vazgecBtn.addEventListener('click', function () {
                modalHataGoster('');
                formSifirla();
                if (isimInput) isimInput.focus();
            });
        }

        form.addEventListener('submit', function (e) {
            e.preventDefault();
            modalHataGoster('');
            var id = idInput ? (parseInt(idInput.value || '0', 10) || 0) : 0;
            var isim = isimInput ? trUpper(isimInput.value).trim() : '';
            if (!isim) {
                modalHataGoster('İşçi tipi adı boş bırakılamaz.');
                if (isimInput) isimInput.focus();
                return;
            }
            var mevcutTip = id > 0 ? tipBul(id) : null;
            var aktifVal = mevcutTip ? (parseInt(mevcutTip.aktif, 10) === 1 ? 1 : 0) : 1;

            if (kaydetBtn) kaydetBtn.disabled = true;
            apiPost({
                action: 'isci_tipi_kaydet',
                id: id,
                ad: isim,
                aktif: aktifVal,
                cavus_uid: cavusUid(kok)
            }).then(function (j) {
                tipler = Array.isArray(j.tipler) ? j.tipler : tipler;
                listeCiz();
                secimleriYenile(tipler, j.aktif_tipler, id === 0 ? parseInt(j.id || '0', 10) : 0);
                formSifirla();
                durum(j.mesaj || 'İşçi tipi kaydedildi.', 'ok');
            }).catch(function (err) {
                modalHataGoster(err.message || 'İşçi tipi kaydedilemedi.');
            }).finally(function () {
                if (kaydetBtn) kaydetBtn.disabled = false;
            });
        });

        listeEl.addEventListener('click', function (e) {
            var duzBtn = e.target && e.target.closest ? e.target.closest('[data-tip-duzenle]') : null;
            if (duzBtn) {
                var tid = parseInt(duzBtn.getAttribute('data-tip-duzenle') || '0', 10);
                var tip = tipBul(tid);
                if (!tip) return;
                modalHataGoster('');
                if (idInput) idInput.value = String(tid);
                if (isimInput) {
                    isimInput.value = tip.ad || '';
                    isimInput.focus();
                }
                if (kaydetBtn) kaydetBtn.textContent = 'Güncelle';
                if (vazgecBtn) vazgecBtn.hidden = false;
                return;
            }

            var durBtn = e.target && e.target.closest ? e.target.closest('[data-tip-durum]') : null;
            if (durBtn) {
                var dId = parseInt(durBtn.getAttribute('data-tip-durum') || '0', 10);
                var dTip = tipBul(dId);
                if (!dTip) return;
                var yeniAktif = parseInt(dTip.aktif, 10) === 1 ? 0 : 1;
                modalHataGoster('');
                durBtn.disabled = true;
                apiPost({
                    action: 'isci_tipi_kaydet',
                    id: dId,
                    ad: dTip.ad || '',
                    aktif: yeniAktif,
                    cavus_uid: cavusUid(kok)
                }).then(function (j) {
                    tipler = Array.isArray(j.tipler) ? j.tipler : tipler;
                    listeCiz();
                    secimleriYenile(tipler, j.aktif_tipler, 0);
                    durum(j.mesaj || 'İşçi tipi güncellendi.', 'ok');
                }).catch(function (err) {
                    durBtn.disabled = false;
                    modalHataGoster(err.message || 'Durum güncellenemedi.');
                });
                return;
            }

            var silBtn = e.target && e.target.closest ? e.target.closest('[data-tip-sil]') : null;
            if (silBtn) {
                var sId = parseInt(silBtn.getAttribute('data-tip-sil') || '0', 10);
                var sTip = tipBul(sId);
                if (!sTip) return;
                if (!window.confirm((sTip.ad || 'Bu') + ' işçi tipini silmek istediğinize emin misiniz?')) return;
                modalHataGoster('');
                silBtn.disabled = true;
                apiPost({
                    action: 'isci_tipi_sil',
                    tip_id: sId,
                    cavus_uid: cavusUid(kok)
                }).then(function (j) {
                    tipler = Array.isArray(j.tipler) ? j.tipler : tipler;
                    if (idInput && parseInt(idInput.value || '0', 10) === sId) {
                        formSifirla();
                    }
                    listeCiz();
                    secimleriYenile(tipler, j.aktif_tipler, 0);
                    durum(j.mesaj || 'İşçi tipi silindi.', 'ok');
                }).catch(function (err) {
                    silBtn.disabled = false;
                    modalHataGoster(err.message || 'İşçi tipi silinemedi.');
                });
            }
        });
    }

    // ── 9. Toplu İşçi Ekle: Excel + Tablo (#itTopluKok) ──
    function initTopluEkle() {
        var kok = qs('#itTopluKok');
        if (!kok) return;

        var meta = { tipler: [], medeni: [], egitim: [] };
        var metaEl = qs('#itTopluMeta');
        if (metaEl && metaEl.textContent) {
            try {
                var m = JSON.parse(metaEl.textContent);
                if (m && typeof m === 'object') {
                    meta.tipler = Array.isArray(m.tipler) ? m.tipler : [];
                    meta.medeni = Array.isArray(m.medeni) ? m.medeni : [];
                    meta.egitim = Array.isArray(m.egitim) ? m.egitim : [];
                }
            } catch (_) {}
        }

        window.__itTopluTiplerGuncelle = function (yeniTipler) {
            meta.tipler = Array.isArray(yeniTipler) ? yeniTipler : [];
        };

        var excelDosya = qs('#itExcelDosya', kok);
        var excelYukleBtn = qs('#itExcelYukleBtn', kok);
        var excelSonuc = qs('#itExcelSonuc', kok);
        var topluSonuc = qs('#itTopluSonuc', kok);
        var tablo = qs('#itTopluTablo', kok);
        var tbody = qs('#itTopluTbody', kok);
        var satirEkleBtn = qs('#itTopluSatirEkleBtn', kok);
        var kontrolBtn = qs('#itTopluKontrolBtn', kok);
        var kaydetBtn = qs('#itTopluKaydetBtn', kok);
        if (!tbody) return;

        var MAX_SATIR = 200;

        function kutuMesaj(kutu, tur, baslik, ekListe) {
            if (!kutu) return;
            if (!baslik) {
                kutu.innerHTML = '';
                kutu.hidden = true;
                return;
            }
            kutu.className = 'it-uyari-kutu' +
                (tur === 'basari' ? ' it-uyari-kutu--basari' : (tur === 'hata' ? ' it-uyari-kutu--hata' : ''));
            var html = '<strong>' + esc(baslik) + '</strong>';
            if (Array.isArray(ekListe) && ekListe.length) {
                html += '<ul class="it-uyari-liste">' + ekListe.map(function (x) { return '<li>' + esc(x) + '</li>'; }).join('') + '</ul>';
            }
            kutu.innerHTML = html;
            kutu.hidden = false;
        }

        function tabloKartYenile() {
            if (tablo && typeof window.tabloKartEtiketle === 'function') {
                window.tabloKartEtiketle(tablo);
            }
        }

        function satirKimlikModuUygula(tr) {
            var yabCb = qs('[data-toplu-alan="yabanci"]', tr);
            var kimlikInp = qs('[data-toplu-alan="kimlik"]', tr);
            if (!yabCb || !kimlikInp) return;
            if (yabCb.checked) {
                kimlikInp.maxLength = 40;
                kimlikInp.setAttribute('inputmode', 'text');
                kimlikInp.setAttribute('data-buyuk-harf', 'ascii');
                kimlikInp.placeholder = 'Pasaport (isteğe bağlı)';
            } else {
                kimlikInp.maxLength = 11;
                kimlikInp.setAttribute('inputmode', 'numeric');
                kimlikInp.setAttribute('data-buyuk-harf', 'hayir');
                kimlikInp.placeholder = '11 haneli TC';
            }
        }

        function satirCiftleri() {
            return qsa('tr.it-toplu-satir', tbody).map(function (satirTr) {
                var sonraki = satirTr.nextElementSibling;
                var durumTr = (sonraki && sonraki.classList.contains('it-toplu-durum-satir')) ? sonraki : null;
                return { satirTr: satirTr, durumTr: durumTr };
            });
        }

        function satirlariNumarala() {
            satirCiftleri().forEach(function (cift, idx) {
                var no = idx + 1;
                var siraEl = qs('[data-toplu-sira]', cift.satirTr);
                if (siraEl) siraEl.textContent = String(no);
                var yabCb = qs('[data-toplu-alan="yabanci"]', cift.satirTr);
                if (yabCb) yabCb.setAttribute('aria-label', 'Satır ' + no + ' Yabancı');
                var kimInp = qs('[data-toplu-alan="kimlik"]', cift.satirTr);
                if (kimInp) kimInp.setAttribute('aria-label', 'Satır ' + no + ' TC veya Pasaport No');
                var isimInp = qs('[data-toplu-alan="isim"]', cift.satirTr);
                if (isimInp) isimInp.setAttribute('aria-label', 'Satır ' + no + ' Ad Soyad');
                var telInp = qs('[data-toplu-alan="telefon"]', cift.satirTr);
                if (telInp) telInp.setAttribute('aria-label', 'Satır ' + no + ' Telefon');
                var tipSel = qs('[data-toplu-alan="isci_tipi_id"]', cift.satirTr);
                if (tipSel) tipSel.setAttribute('aria-label', 'Satır ' + no + ' İşçi Tipi');
                var medSel = qs('[data-toplu-alan="medeni_durum"]', cift.satirTr);
                if (medSel) medSel.setAttribute('aria-label', 'Satır ' + no + ' Medeni Durum');
                var egSel = qs('[data-toplu-alan="egitim_durum"]', cift.satirTr);
                if (egSel) egSel.setAttribute('aria-label', 'Satır ' + no + ' Eğitim Durumu');
                var acInp = qs('[data-toplu-alan="aciklama"]', cift.satirTr);
                if (acInp) acInp.setAttribute('aria-label', 'Satır ' + no + ' Açıklama');
                var silBtn = qs('[data-toplu-sil]', cift.satirTr);
                if (silBtn) silBtn.setAttribute('aria-label', 'Satır ' + no + ' kaldır');
            });
        }

        function secenekHtml(liste, seciliDeger, bosEtiket, tipModu) {
            var html = '<option value="">' + esc(bosEtiket) + '</option>';
            var sec = seciliDeger == null ? '' : String(seciliDeger);
            (liste || []).forEach(function (oge) {
                var val = tipModu ? String(oge.id) : String(oge);
                var lbl = tipModu ? String(oge.ad || '') : String(oge);
                var selected = (sec !== '' && val === sec) ? ' selected' : '';
                html += '<option value="' + esc(val) + '"' + selected + '>' + esc(lbl) + '</option>';
            });
            return html;
        }

        function satirOlustur(no, veri) {
            var v = veri || {};
            var yab = !!v.yabanci;
            var kimlik = v.kimlik_girdi != null ? String(v.kimlik_girdi) : (yab ? String(v.pasaport_no || '') : String(v.tc || ''));
            var isim = String(v.ad_soyad || '');
            var tel = String(v.telefon || '');
            var tipId = v.isci_tipi_id && parseInt(v.isci_tipi_id, 10) > 0 ? String(v.isci_tipi_id) : '';
            var med = String(v.medeni_durum || '');
            var eg = String(v.egitim_durum || '');
            var ac = String(v.aciklama || '');

            var satirTr = document.createElement('tr');
            satirTr.className = 'it-toplu-satir';
            satirTr.innerHTML =
                '<td class="it-toplu-sira-hucre"><strong data-toplu-sira>' + no + '</strong></td>' +
                '<td class="it-toplu-yab-hucre"><input type="checkbox" data-toplu-alan="yabanci" value="1"' + (yab ? ' checked' : '') + ' aria-label="Satır ' + no + ' Yabancı"></td>' +
                '<td class="tk-dikey"><input type="text" data-toplu-alan="kimlik" value="' + esc(kimlik) + '" autocomplete="off" aria-label="Satır ' + no + ' TC veya Pasaport No"></td>' +
                '<td class="tk-dikey"><input type="text" data-toplu-alan="isim" value="' + esc(isim) + '" maxlength="150" autocomplete="off" placeholder="AD SOYAD" aria-label="Satır ' + no + ' Ad Soyad"></td>' +
                '<td class="tk-dikey"><input type="tel" data-toplu-alan="telefon" value="' + esc(tel) + '" maxlength="20" inputmode="tel" data-buyuk-harf="hayir" autocomplete="off" placeholder="05XX XXX XX XX" aria-label="Satır ' + no + ' Telefon"></td>' +
                '<td><select data-toplu-alan="isci_tipi_id" data-it-tip-select aria-label="Satır ' + no + ' İşçi Tipi">' + secenekHtml(meta.tipler, tipId, '— Seçilmedi —', true) + '</select></td>' +
                '<td><select data-toplu-alan="medeni_durum" aria-label="Satır ' + no + ' Medeni Durum">' + secenekHtml(meta.medeni, med, '— Seçiniz —', false) + '</select></td>' +
                '<td><select data-toplu-alan="egitim_durum" aria-label="Satır ' + no + ' Eğitim Durumu">' + secenekHtml(meta.egitim, eg, '— Seçiniz —', false) + '</select></td>' +
                '<td class="tk-dikey"><input type="text" data-toplu-alan="aciklama" value="' + esc(ac) + '" maxlength="2000" autocomplete="off" placeholder="Not..." aria-label="Satır ' + no + ' Açıklama"></td>' +
                '<td class="actions-col"><button type="button" class="it-toplu-sil" data-toplu-sil title="Satırı kaldır" aria-label="Satır ' + no + ' kaldır">×</button></td>';
            satirKimlikModuUygula(satirTr);

            var durumTr = document.createElement('tr');
            durumTr.className = 'it-toplu-durum-satir';
            durumTr.hidden = true;
            durumTr.innerHTML = '<td colspan="10" class="tk-tek" data-toplu-durum></td>';

            return { satirTr: satirTr, durumTr: durumTr };
        }

        function bosSatirlaraSifirla(adet) {
            tbody.innerHTML = '';
            for (var i = 1; i <= (adet || 3); i++) {
                var c = satirOlustur(i, null);
                tbody.appendChild(c.satirTr);
                tbody.appendChild(c.durumTr);
            }
            tabloKartYenile();
        }

        function satirVerisiOku(satirTr, no) {
            var yabCb = qs('[data-toplu-alan="yabanci"]', satirTr);
            var kimInp = qs('[data-toplu-alan="kimlik"]', satirTr);
            var isimInp = qs('[data-toplu-alan="isim"]', satirTr);
            var telInp = qs('[data-toplu-alan="telefon"]', satirTr);
            var tipSel = qs('[data-toplu-alan="isci_tipi_id"]', satirTr);
            var medSel = qs('[data-toplu-alan="medeni_durum"]', satirTr);
            var egSel = qs('[data-toplu-alan="egitim_durum"]', satirTr);
            var acInp = qs('[data-toplu-alan="aciklama"]', satirTr);

            var yab = !!(yabCb && yabCb.checked);
            var kimlik = kimInp ? kimInp.value.trim() : '';
            var isim = isimInp ? isimInp.value.trim() : '';
            var tel = telInp ? telInp.value.trim() : '';
            var tipVal = tipSel ? tipSel.value.trim() : '';
            var med = medSel ? medSel.value.trim() : '';
            var eg = egSel ? egSel.value.trim() : '';
            var ac = acInp ? acInp.value.trim() : '';

            var bosMu = !yab && !kimlik && !isim && !tel && !tipVal && !med && !eg && !ac;
            return {
                bosMu: bosMu,
                veri: {
                    satir_no: no,
                    yabanci: yab ? 1 : 0,
                    tc: yab ? '' : kimlik,
                    pasaport_no: yab ? kimlik : '',
                    ad_soyad: isim,
                    telefon: tel,
                    isci_tipi_id: tipVal ? parseInt(tipVal, 10) : 0,
                    medeni_durum: med,
                    egitim_durum: eg,
                    aciklama: ac
                }
            };
        }

        function ciftDurumTemizle(cift) {
            qsa('.is-hata', cift.satirTr).forEach(function (el) { el.classList.remove('is-hata'); });
            cift.satirTr.classList.remove('is-durumlu');
            if (cift.durumTr) {
                var hucre = qs('[data-toplu-durum]', cift.durumTr);
                if (hucre) hucre.innerHTML = '';
                cift.durumTr.hidden = true;
            }
        }

        function alanHataSinifUygula(satirTr, alanHatalari) {
            if (!alanHatalari || typeof alanHatalari !== 'object') return;
            var esleme = {
                yabanci: '[data-toplu-alan="yabanci"]',
                tc: '[data-toplu-alan="kimlik"]',
                pasaport_no: '[data-toplu-alan="kimlik"]',
                ad_soyad: '[data-toplu-alan="isim"]',
                telefon: '[data-toplu-alan="telefon"]',
                isci_tipi_id: '[data-toplu-alan="isci_tipi_id"]',
                medeni_durum: '[data-toplu-alan="medeni_durum"]',
                egitim_durum: '[data-toplu-alan="egitim_durum"]',
                aciklama: '[data-toplu-alan="aciklama"]'
            };
            Object.keys(alanHatalari).forEach(function (key) {
                var sel = esleme[key];
                var inp = sel ? qs(sel, satirTr) : null;
                if (inp) inp.classList.add('is-hata');
            });
        }

        function ciftDurumYaz(cift, sonucSatir) {
            ciftDurumTemizle(cift);
            if (!sonucSatir || !cift.durumTr) return;
            var hucre = qs('[data-toplu-durum]', cift.durumTr);
            if (!hucre) return;

            if (sonucSatir.ok) {
                cift.satirTr.classList.add('is-durumlu');
                cift.durumTr.hidden = false;
                hucre.innerHTML = '<span class="it-satir-tamam">✓ Geçerli</span>';
                return;
            }

            alanHataSinifUygula(cift.satirTr, sonucSatir.alan_hatalari);
            var hatalar = Array.isArray(sonucSatir.hatalar) && sonucSatir.hatalar.length
                ? sonucSatir.hatalar
                : ['Satır verisi geçersiz.'];
            cift.satirTr.classList.add('is-durumlu');
            cift.durumTr.hidden = false;
            hucre.innerHTML = hatalar.map(function (h) {
                return '<div class="it-satir-hata">• ' + esc(h) + '</div>';
            }).join('');
        }

        function butonKilitle(kilitli, aktifMod) {
            [satirEkleBtn, kontrolBtn, kaydetBtn, excelYukleBtn].forEach(function (b) {
                if (b) b.disabled = !!kilitli;
            });
            if (kontrolBtn) {
                kontrolBtn.textContent = (kilitli && aktifMod === 'kontrol') ? 'Kontrol ediliyor…' : 'Kontrol et';
            }
            if (kaydetBtn) {
                kaydetBtn.textContent = (kilitli && aktifMod === 'kaydet') ? 'Kaydediliyor…' : 'Kaydet';
            }
            if (excelYukleBtn) {
                excelYukleBtn.textContent = (kilitli && aktifMod === 'excel') ? 'Okunuyor…' : 'Yükle ve kontrol et';
            }
        }

        tbody.addEventListener('change', function (e) {
            var target = e.target;
            if (!target) return;
            if (target.matches && target.matches('[data-toplu-alan="yabanci"]')) {
                var tr = target.closest('tr.it-toplu-satir');
                if (tr) satirKimlikModuUygula(tr);
            }
        });

        tbody.addEventListener('input', function (e) {
            var target = e.target;
            if (target && target.classList && target.classList.contains('is-hata')) {
                target.classList.remove('is-hata');
            }
        });

        tbody.addEventListener('click', function (e) {
            var silBtn = e.target && e.target.closest ? e.target.closest('[data-toplu-sil]') : null;
            if (!silBtn) return;
            var satirTr = silBtn.closest('tr.it-toplu-satir');
            if (!satirTr) return;
            var ciftler = satirCiftleri();
            if (ciftler.length <= 1) {
                bosSatirlaraSifirla(1);
                return;
            }
            var sonraki = satirTr.nextElementSibling;
            if (sonraki && sonraki.classList.contains('it-toplu-durum-satir')) {
                sonraki.remove();
            }
            satirTr.remove();
            satirlariNumarala();
            tabloKartYenile();
        });

        if (satirEkleBtn) {
            satirEkleBtn.addEventListener('click', function () {
                var ciftler = satirCiftleri();
                if (ciftler.length >= MAX_SATIR) {
                    kutuMesaj(topluSonuc, 'uyari', 'Tek seferde en fazla ' + MAX_SATIR + ' satır girilebilir.');
                    return;
                }
                var c = satirOlustur(ciftler.length + 1, null);
                tbody.appendChild(c.satirTr);
                tbody.appendChild(c.durumTr);
                satirlariNumarala();
                tabloKartYenile();
                var odak = qs('[data-toplu-alan="kimlik"]', c.satirTr);
                if (odak) odak.focus();
            });
        }

        if (excelYukleBtn) {
            excelYukleBtn.addEventListener('click', function () {
                kutuMesaj(excelSonuc, '', '');
                kutuMesaj(topluSonuc, '', '');
                if (!excelDosya || !excelDosya.files || !excelDosya.files.length) {
                    kutuMesaj(excelSonuc, 'uyari', 'Önce bir Excel (.xlsx, .xls veya .csv) dosyası seçin.');
                    return;
                }
                var fd = new FormData();
                fd.append('action', 'isci_excel_kontrol');
                fd.append('excel', excelDosya.files[0]);

                butonKilitle(true, 'excel');
                apiFormPostRaw(fd).then(function (r) {
                    var j = r.json || {};
                    if (!r.httpOk || !j.ok || !Array.isArray(j.satirlar)) {
                        kutuMesaj(excelSonuc, 'hata', j.hata || 'Excel dosyası okunamadı.');
                        durum(j.hata || 'Excel dosyası okunamadı.', 'hata');
                        return;
                    }
                    tbody.innerHTML = '';
                    j.satirlar.forEach(function (s, idx) {
                        var c = satirOlustur(idx + 1, s);
                        tbody.appendChild(c.satirTr);
                        tbody.appendChild(c.durumTr);
                        ciftDurumYaz(c, s);
                    });
                    if (!j.satirlar.length) {
                        bosSatirlaraSifirla(3);
                    } else {
                        satirlariNumarala();
                        tabloKartYenile();
                    }
                    var gecerliSay = parseInt(j.gecerli_say || '0', 10);
                    var hataliSay = parseInt(j.hatali_say || '0', 10);
                    var toplamSay = parseInt(j.toplam_say || String(j.satirlar.length), 10);
                    var dosyaEtiket = j.dosya_adi ? (' (' + j.dosya_adi + ')') : '';
                    var ozet = 'Excel okundu' + dosyaEtiket + ': ' + toplamSay + ' satır — ' +
                        gecerliSay + ' geçerli' + (hataliSay > 0 ? ', ' + hataliSay + ' hatalı' : '') +
                        '. «Kaydet»e basmadan kimse eklenmez.';
                    kutuMesaj(excelSonuc, hataliSay > 0 ? 'uyari' : 'basari', ozet);
                    durum(gecerliSay + ' satır hazırlandı' + (hataliSay > 0 ? ', ' + hataliSay + ' satırda hata var.' : '.'), hataliSay > 0 ? 'uyari' : 'ok');
                }).catch(function (err) {
                    kutuMesaj(excelSonuc, 'hata', err.message || 'Excel yüklenemedi.');
                    durum(err.message || 'Excel yüklenemedi.', 'hata');
                }).finally(function () {
                    butonKilitle(false, '');
                });
            });
        }

        function topluGonder(sadeceKontrol) {
            kutuMesaj(topluSonuc, '', '');
            var ciftler = satirCiftleri();
            var doluKayitlar = [];

            ciftler.forEach(function (cift, idx) {
                ciftDurumTemizle(cift);
                var no = idx + 1;
                var okunan = satirVerisiOku(cift.satirTr, no);
                if (!okunan.bosMu) {
                    doluKayitlar.push({ cift: cift, satirNo: no, veri: okunan.veri });
                }
            });

            if (!doluKayitlar.length) {
                kutuMesaj(topluSonuc, 'uyari', 'En az bir işçi satırı doldurun.');
                return;
            }

            butonKilitle(true, sadeceKontrol ? 'kontrol' : 'kaydet');
            apiPostRaw({
                action: 'isci_toplu_kaydet',
                sadece_kontrol: sadeceKontrol ? 1 : 0,
                satirlar: doluKayitlar.map(function (k) { return k.veri; }),
                cavus_uid: cavusUid(kok)
            }).then(function (r) {
                var j = r.json || {};
                var sonucSatirlar = Array.isArray(j.satirlar) ? j.satirlar : [];
                if (!sonucSatirlar.length && !j.ok) {
                    kutuMesaj(topluSonuc, 'hata', j.hata || 'İşlem tamamlanamadı.');
                    durum(j.hata || 'İşlem tamamlanamadı.', 'hata');
                    return;
                }

                var sonucByNo = {};
                sonucSatirlar.forEach(function (s, idx) {
                    var sno = parseInt(s.satir_no || '0', 10);
                    if (sno > 0) sonucByNo[sno] = s;
                    else if (doluKayitlar[idx]) sonucByNo[doluKayitlar[idx].satirNo] = s;
                });

                var gecerliSay = parseInt(j.gecerli_say || '0', 10);
                var hataliSay = parseInt(j.hatali_say || '0', 10);
                var eklenenSay = parseInt(j.eklenen_say || '0', 10);

                if (sadeceKontrol) {
                    doluKayitlar.forEach(function (k, idx) {
                        var s = sonucByNo[k.satirNo] || sonucSatirlar[idx] || null;
                        ciftDurumYaz(k.cift, s);
                    });
                    var kontrolMesaj = gecerliSay + ' satır geçerli' + (hataliSay > 0 ? ', ' + hataliSay + ' satır hatalı.' : '. Kaydetmek için «Kaydet»e basın.');
                    kutuMesaj(topluSonuc, hataliSay > 0 ? 'uyari' : 'basari', kontrolMesaj);
                    durum(kontrolMesaj, hataliSay > 0 ? 'uyari' : 'ok');
                    return;
                }

                var hataliCiftler = [];
                doluKayitlar.forEach(function (k, idx) {
                    var s = sonucByNo[k.satirNo] || sonucSatirlar[idx] || null;
                    if (s && !s.ok) {
                        ciftDurumYaz(k.cift, s);
                        hataliCiftler.push(k.cift);
                    }
                });

                if (hataliCiftler.length === 0 && eklenenSay > 0) {
                    bosSatirlaraSifirla(3);
                    if (excelDosya) excelDosya.value = '';
                    kutuMesaj(excelSonuc, '', '');
                    var tamMesaj = eklenenSay + ' işçi eklendi.';
                    kutuMesaj(topluSonuc, 'basari', tamMesaj);
                    durum(tamMesaj, 'ok');
                } else if (hataliCiftler.length > 0) {
                    tbody.innerHTML = '';
                    hataliCiftler.forEach(function (cift) {
                        tbody.appendChild(cift.satirTr);
                        if (cift.durumTr) tbody.appendChild(cift.durumTr);
                    });
                    satirlariNumarala();
                    tabloKartYenile();
                    var kismiMesaj = eklenenSay > 0
                        ? (eklenenSay + ' işçi eklendi, ' + hataliCiftler.length + ' satır hatalı olduğu için tabloda bırakıldı.')
                        : ('Kayıt yapılmadı: ' + hataliCiftler.length + ' satırda hata bulundu.');
                    kutuMesaj(topluSonuc, eklenenSay > 0 ? 'uyari' : 'hata', kismiMesaj);
                    durum(eklenenSay > 0 ? (eklenenSay + ' işçi eklendi, ' + hataliCiftler.length + ' hatalı.') : 'Hatalı satırları düzeltin.', eklenenSay > 0 ? 'uyari' : 'hata');
                } else {
                    kutuMesaj(topluSonuc, 'hata', j.hata || 'İşçiler kaydedilemedi.');
                    durum(j.hata || 'İşçiler kaydedilemedi.', 'hata');
                }
            }).catch(function (err) {
                kutuMesaj(topluSonuc, 'hata', err.message || 'Sunucu iletişim hatası.');
                durum(err.message || 'Sunucu iletişim hatası.', 'hata');
            }).finally(function () {
                butonKilitle(false, '');
            });
        }

        if (kontrolBtn) {
            kontrolBtn.addEventListener('click', function () {
                topluGonder(true);
            });
        }
        if (kaydetBtn) {
            kaydetBtn.addEventListener('click', function () {
                topluGonder(false);
            });
        }

        satirCiftleri().forEach(function (c) {
            satirKimlikModuUygula(c.satirTr);
        });
        satirlariNumarala();
        tabloKartYenile();
    }

    function init() {
        flashGoster();
        initMesai();
        initListe();
        initUcret();
        initOdeme();
        initCari();
        initPuantaj();
        initKimlikSecim();
        initTipAyarModal();
        initTopluEkle();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
