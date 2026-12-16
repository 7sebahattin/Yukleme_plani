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

    function apiPost(payload) {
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
        }).then(function (res) {
            var ct = res.headers.get('Content-Type') || '';
            if (ct.indexOf('json') < 0) {
                if (res.ok || res.redirected) {
                    throw new Error('Oturum süresi dolmuş olabilir — sayfayı yenileyin.');
                }
                throw new Error('Sunucudan beklenmeyen yanıt (HTTP ' + res.status + ').');
            }
            return res.json().then(function (j) {
                if (!res.ok || !j || !j.ok) {
                    throw new Error((j && (j.hata || j.error)) || 'İşlem tamamlanamadı.');
                }
                return j;
            });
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
                    if (rozetHucre) rozetHucre.innerHTML = '<span class="it-rozet it-rozet-aktif">Uygun</span>';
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

                kaydetBtn.disabled = true;
                var eskiYazi = kaydetBtn.textContent;
                kaydetBtn.textContent = 'Kaydediliyor…';

                apiPost({
                    action: 'mesai_toplu_ekle',
                    tarih: tarih,
                    tip: tip,
                    fazla_saat: fazlaSaat,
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

        var tumuneCb = qs('#itUcretTumune');
        var isciAlani = qs('#itUcretIsciAlani');
        var araInput = qs('#itUcretIsciAra');
        var tamInput = qs('#itUcretTam');
        var ciftOnizleme = qs('#itUcretCiftOnizleme');

        function tumuneDurumGuncelle() {
            if (tumuneCb && isciAlani) {
                isciAlani.hidden = !!tumuneCb.checked;
            }
        }
        if (tumuneCb) {
            tumuneCb.addEventListener('change', tumuneDurumGuncelle);
            tumuneDurumGuncelle();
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
        var html = '<div class="it-wp-kart" style="box-sizing:border-box;width:720px;padding:24px 26px 20px;background:#ffffff;color:#111827;font-family:-apple-system,Segoe UI,Roboto,Arial,sans-serif;font-size:14px;line-height:1.4;border-top:8px solid #1d6cf0;text-align:left;">';
        html += '<table style="width:100%;border-collapse:collapse;margin-bottom:14px;"><tbody><tr>';
        html += '<td style="border:0;padding:0;background:#ffffff;vertical-align:top;"><div style="font-size:11px;font-weight:700;letter-spacing:.08em;color:#1d6cf0;text-transform:uppercase;">ASYA FRESH · İŞÇİ CARİ EKSTRESİ</div>';
        html += '<div style="font-size:21px;font-weight:800;color:#111827;margin-top:2px;">' + esc(isci.ad_soyad || '') + '</div>';
        html += '<div style="font-size:13px;color:#4b5563;margin-top:3px;">TC: ' + esc(isci.tc || '—') + ' · Tel: ' + esc(isci.telefon || '—') + '</div></td>';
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
        html += '<div style="margin-top:12px;padding-top:8px;border-top:1px solid #e5e7eb;font-size:11px;color:#6b7280;text-align:right;">Asya Fresh İşçi Takip · Oluşturulma: ' + esc(v.olusturma || new Date().toLocaleString('tr-TR')) + '</div>';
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

    function init() {
        flashGoster();
        initMesai();
        initListe();
        initUcret();
        initOdeme();
        initCari();
        initPuantaj();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
