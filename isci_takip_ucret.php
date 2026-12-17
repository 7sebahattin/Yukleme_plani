<?php
// =========================================================
// isci_takip_ucret.php — İşçi Takip: 4. Ücret Girişi
//
// Geçerlilik tarihli işçi tipine göre, genel (tüm işçiler)
// veya kişiye özel tam / yarım / fazla mesai saat ücretlerini
// tanımlar; bugünkü geçerli işçi ücretlerini ve ücret geçmişini listeler.
// =========================================================
declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/isci_takip_core.php';

$authUser = require_isci_takip('read');
$pdo = db();
$hazir = isci_takip_sayfa_hazir_mi($pdo);
$ownerBilgi = isci_takip_owner_coz($pdo);
$ownerUid = (int)$ownerBilgi['owner_uid'];
$createCan = isci_takip_can('create');
$editCan = isci_takip_can('edit');
$deleteCan = isci_takip_can('delete');

$bugun = date('Y-m-d');
$cavusQueryEk = !empty($ownerBilgi['tum_yetki']) && $ownerUid > 0 ? ('?cavus_uid=' . $ownerUid) : '';
$cavusQueryAmp = !empty($ownerBilgi['tum_yetki']) && $ownerUid > 0 ? ('&cavus_uid=' . $ownerUid) : '';
$geriUrl = 'isci_takip_ucret.php' . $cavusQueryEk;

$seciliIsciParam = max(0, (int)($_GET['isci_id'] ?? 0));
$seciliTipParam = max(0, (int)($_GET['isci_tipi_id'] ?? 0));
$tarihParam = trim((string)($_GET['tarih'] ?? ''));
$varsayilanTarih = it_tarih_gecerli($tarihParam) ? $tarihParam : $bugun;

$aktifIsciler = [];
$ucretGecmisi = [];
$tumTipler = [];
$aktifTipler = [];
if ($hazir && $ownerUid > 0) {
    $aktifIsciler = it_isci_listele($pdo, $ownerUid, ['aktif' => '1']);
    $ucretGecmisi = it_ucret_listele($pdo, $ownerUid);
    $tumTipler = it_isci_tipi_listele($pdo, $ownerUid, false);
    foreach ($tumTipler as $tp) {
        if ((int)$tp['aktif'] === 1) {
            $aktifTipler[] = $tp;
        }
    }
}

$seciliIsciGecerli = false;
if ($seciliIsciParam > 0) {
    foreach ($aktifIsciler as $w) {
        if ((int)$w['id'] === $seciliIsciParam) {
            $seciliIsciGecerli = true;
            break;
        }
    }
}

$seciliTipGecerli = false;
if ($seciliTipParam > 0) {
    foreach ($aktifTipler as $tp) {
        if ((int)$tp['id'] === $seciliTipParam) {
            $seciliTipGecerli = true;
            break;
        }
    }
}

if ($seciliIsciGecerli) {
    $varsayilanKapsam = 'isci';
} elseif ($seciliTipGecerli || $aktifTipler !== []) {
    $varsayilanKapsam = 'tip';
} else {
    $varsayilanKapsam = 'tumu';
}

render_header('Ücret Girişi');
?>
<link rel="stylesheet" href="assets/isci_takip.css?v=<?= @filemtime(__DIR__ . '/assets/isci_takip.css') ?: 1 ?>">
<style>
.it-kapsam-kutu{margin-top:14px}
.it-kapsam-grup{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:8px;margin-top:6px}
.it-kapsam-sec{position:relative;display:flex;flex-direction:column;gap:2px;min-height:54px;padding:10px 12px;border-radius:var(--radius-sm);border:2px solid var(--border-strong);background:var(--surface-2);color:var(--text);cursor:pointer;transition:border-color .14s ease,background .14s ease}
.it-kapsam-sec:hover{border-color:var(--primary)}
.it-kapsam-sec.is-aktif{border-color:var(--primary);background:var(--primary-soft)}
.it-kapsam-sec input[type="radio"]{position:absolute;opacity:0;width:1px;height:1px;pointer-events:none}
.it-kapsam-baslik{font-size:.9rem;font-weight:700;line-height:1.25}
.it-kapsam-alt{font-size:.76rem;color:var(--muted);line-height:1.25}
.it-ucret-tip-kutu{margin-top:10px;padding:12px;border-radius:var(--radius-sm);border:1px solid var(--border);background:var(--surface-2)}
.it-tip-alan-satir{display:flex;flex-wrap:wrap;align-items:center;gap:8px;margin-top:4px}
.it-tip-alan-satir select{flex:1 1 220px;min-width:0}
#itTipAyarAcBtn{min-height:38px;white-space:nowrap}
.it-ucret-isci-satir{display:flex;align-items:center;flex-wrap:wrap;gap:6px 8px;padding:8px 10px;border-radius:var(--radius-sm);border:1px solid var(--border);background:var(--card);cursor:pointer;font-size:.88rem;font-weight:600;min-height:40px}
.it-ucret-isci-satir[hidden]{display:none}
.it-ucret-isci-satir input[type="checkbox"]{width:18px;height:18px;flex:none}
.it-isci-link{font-weight:600;color:var(--primary)}
.it-tip-etiket{font-size:.72rem;padding:2px 7px}
#itTipAyarModal .pm-close{min-width:38px;min-height:38px;display:inline-flex;align-items:center;justify-content:center}
.it-tip-modal-form{margin-bottom:14px}
.it-tip-form-satir{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-top:4px}
.it-tip-form-satir input[type="text"]{flex:1 1 200px;min-width:0}
.it-tip-modal-liste{display:flex;flex-direction:column;gap:8px}
.it-tip-modal-satir{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:8px;padding:10px 12px;border-radius:var(--radius-sm);border:1px solid var(--border);background:var(--surface-2)}
.it-tip-modal-bilgi{display:flex;flex-wrap:wrap;align-items:center;gap:6px 8px;min-width:0}
.it-tip-modal-islem{display:flex;flex-wrap:wrap;gap:6px;align-items:center}
.it-modal-bilgi-ok{margin-bottom:10px;padding:10px 12px;border-radius:var(--radius-sm);border:1px solid var(--success);background:var(--success-soft);color:var(--success);font-size:.88rem;font-weight:600}
@media (max-width:767px){
    .it-kapsam-grup{grid-template-columns:1fr}
    .it-tip-alan-satir .btn,#itTipAyarAcBtn{width:100%}
    .it-tip-form-satir .btn{flex:1 1 auto}
}
</style>
<script defer src="assets/isci_takip.js?v=<?= @filemtime(__DIR__ . '/assets/isci_takip.js') ?: 1 ?>"></script>
<?php render_flash(); ?>

<div class="it-sayfa it-kok" id="itUcretKok" data-it-cavus-uid="<?= (int)$ownerUid ?>">
    <?php isci_takip_ust_bar('ucret', 'Ücret Girişi', $ownerBilgi, 'İşçi tipine, tüm işçilere veya kişiye özel mesai ücretlerini tanımlayın'); ?>

    <?php if (!$hazir): ?>
        <?php isci_takip_kurulum_uyari_ciz(); ?>
    <?php else: ?>

        <?php if ($createCan): ?>
        <section class="card">
            <div class="card-head">
                <h2>Yeni Ücret Tanımı</h2>
                <span class="muted">Çavuş: <strong><?= h((string)$ownerBilgi['owner_ad']) ?></strong></span>
            </div>
            <form method="post" action="isci_takip_kaydet.php" id="itUcretForm">
                <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
                <input type="hidden" name="action" value="ucret_kaydet">
                <input type="hidden" name="cavus_uid" value="<?= (int)$ownerUid ?>">
                <input type="hidden" name="geri" value="<?= h($geriUrl) ?>">

                <div class="it-form-grid">
                    <div class="it-alan">
                        <label for="itUcretTarih">Geçerlilik Tarihi <span class="it-zorunlu">*</span></label>
                        <input type="date" name="gecerlilik_tarihi" id="itUcretTarih" value="<?= h($varsayilanTarih) ?>" required>
                        <small class="it-alan-yardim">Bu tarihten itibaren girilen mesailer bu fiyattan hesaplanır; geçmiş günler için tarihi geriye çekebilirsiniz.</small>
                    </div>

                    <div class="it-alan">
                        <label for="itUcretTam">Tam Mesai Ücreti (₺)</label>
                        <input type="text" name="tam_ucret" id="itUcretTam" inputmode="decimal" placeholder="ör. 1000 veya 1000,00" autocomplete="off">
                        <div class="it-ucret-onizleme">Çift Yevmiye (2x Tam): <strong id="itUcretCiftOnizleme">0,00 ₺</strong></div>
                    </div>

                    <div class="it-alan">
                        <label for="itUcretYarim">Yarım Mesai Ücreti (₺)</label>
                        <input type="text" name="yarim_ucret" id="itUcretYarim" inputmode="decimal" placeholder="ör. 500" autocomplete="off">
                    </div>

                    <div class="it-alan">
                        <label for="itUcretFazla">Fazla Mesai Saat Ücreti (₺)</label>
                        <input type="text" name="fazla_saat_ucret" id="itUcretFazla" inputmode="decimal" placeholder="ör. 150" autocomplete="off">
                    </div>

                    <div class="it-alan it-form-tam">
                        <label for="itUcretAciklama">Açıklama</label>
                        <input type="text" name="aciklama" id="itUcretAciklama" maxlength="200" placeholder="ör. ARALIK ZAMMI">
                    </div>
                </div>

                <div class="it-kapsam-kutu">
                    <span class="it-alan-etiket">Ücret Kapsamı <span class="it-zorunlu">*</span></span>
                    <div class="it-kapsam-grup" role="radiogroup" aria-label="Ücret kapsamı">
                        <label class="it-kapsam-sec<?= $varsayilanKapsam === 'tip' ? ' is-aktif' : '' ?>">
                            <input type="radio"
                                   name="kapsam"
                                   value="tip"
                                   data-it-ucret-kapsam="tip"<?= $varsayilanKapsam === 'tip' ? ' checked' : '' ?>>
                            <span class="it-kapsam-baslik">İşçi Tipine Göre</span>
                            <small class="it-kapsam-alt">Seçilen tipteki işçilere uygulanır</small>
                        </label>
                        <label class="it-kapsam-sec<?= $varsayilanKapsam === 'tumu' ? ' is-aktif' : '' ?>">
                            <input type="radio"
                                   name="kapsam"
                                   value="tumu"
                                   data-it-ucret-kapsam="tumu"<?= $varsayilanKapsam === 'tumu' ? ' checked' : '' ?>>
                            <span class="it-kapsam-baslik">Tüm İşçilere Uygula</span>
                            <small class="it-kapsam-alt">Genel taban fiyat tanımlar</small>
                        </label>
                        <label class="it-kapsam-sec<?= $varsayilanKapsam === 'isci' ? ' is-aktif' : '' ?>">
                            <input type="radio"
                                   name="kapsam"
                                   value="isci"
                                   data-it-ucret-kapsam="isci"<?= $varsayilanKapsam === 'isci' ? ' checked' : '' ?>>
                            <span class="it-kapsam-baslik">Seçili İşçilere Özel</span>
                            <small class="it-kapsam-alt">Yalnız işaretlenen işçilere özel</small>
                        </label>
                    </div>
                </div>

                <div id="itUcretTipAlani" class="it-ucret-tip-kutu"<?= $varsayilanKapsam === 'tip' ? '' : ' hidden' ?>>
                    <div class="it-alan">
                        <label for="itUcretTipSec">İşçi Tipi <span class="it-zorunlu">*</span></label>
                        <div class="it-tip-alan-satir">
                            <select name="isci_tipi_id" id="itUcretTipSec" data-it-tip-select<?= $varsayilanKapsam === 'tip' ? ' required' : '' ?>>
                                <option value="">— İşçi tipi seçin —</option>
                                <?php foreach ($aktifTipler as $tp):
                                    $tid = (int)$tp['id'];
                                ?>
                                    <option value="<?= $tid ?>"<?= $tid === $seciliTipParam ? ' selected' : '' ?>>
                                        <?= h((string)$tp['ad']) ?> (<?= (int)$tp['aktif_isci_say'] ?> aktif işçi)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <button type="button" class="btn btn-sm" id="itTipAyarAcBtn">⚙ İşçi Tipi Tanımla</button>
                        </div>
                        <small class="it-alan-yardim" id="itUcretTipYardim">
                            <?php if ($aktifTipler === []): ?>
                                Henüz aktif işçi tipi tanımlanmamış. "⚙ İşçi Tipi Tanımla" ile AYAKÇI, ŞERİTÇİ vb. tipler oluşturabilirsiniz.
                            <?php else: ?>
                                Öncelik sırası: Kişiye Özel &gt; İşçi Tipi &gt; Genel (daha yeni tarihli tanım her zaman önceliklidir).
                            <?php endif; ?>
                        </small>
                    </div>
                </div>

                <div id="itUcretIsciAlani" class="it-ucret-isci-kutu"<?= $varsayilanKapsam === 'isci' ? '' : ' hidden' ?>>
                    <?php if ($aktifIsciler === []): ?>
                        <div class="empty">
                            <p>Aktif işçi bulunamadı. Önce <a href="isci_takip_ekle.php<?= h($cavusQueryEk) ?>">İşçi Ekle</a> sayfasından işçi ekleyin.</p>
                        </div>
                    <?php else: ?>
                        <div class="it-alan">
                            <label for="itUcretIsciAra">Ücretin Uygulanacağı İşçiler</label>
                            <input type="search" id="itUcretIsciAra" placeholder="İşçi adı veya tipi yazın..." autocomplete="off">
                        </div>
                        <div class="it-ucret-isci-liste">
                            <?php foreach ($aktifIsciler as $isci):
                                $iid = (int)$isci['id'];
                                $tipAd = trim((string)($isci['isci_tipi_ad'] ?? ''));
                                $aramaMetin = trim((string)$isci['ad_soyad'] . ' ' . $tipAd);
                            ?>
                                <label class="it-ucret-isci-satir" data-it-ucret-isci data-isim="<?= h($aramaMetin) ?>">
                                    <input type="checkbox" name="isci_ids[]" value="<?= $iid ?>"<?= $iid === $seciliIsciParam ? ' checked' : '' ?>>
                                    <span><?= h($isci['ad_soyad']) ?></span>
                                    <?php if ($tipAd !== ''): ?>
                                        <span class="it-rozet it-rozet-cift it-tip-etiket"><?= h($tipAd) ?></span>
                                    <?php endif; ?>
                                    <small class="muted"><?= h($isci['telefon']) ?></small>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>

                <div class="it-form-eylem">
                    <button type="submit" class="btn btn-primary">Ücreti Kaydet</button>
                </div>
            </form>
        </section>
        <?php endif; ?>

        <section class="card">
            <div class="card-head">
                <h2>Güncel Geçerli İşçi Ücretleri</h2>
                <span class="muted">Bugün (<?= h(fmt_date($bugun)) ?>) · <?= count($aktifIsciler) ?> aktif işçi</span>
            </div>
            <?php if ($aktifIsciler === []): ?>
                <div class="empty">
                    <p>Henüz aktif işçi kaydı yok. Yeni işçi eklemek için <a href="isci_takip_ekle.php<?= h($cavusQueryEk) ?>">İşçi Ekle</a> ekranını kullanın.</p>
                </div>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="data-table tablo-kart it-tablo">
                        <thead>
                            <tr>
                                <th>İşçi</th>
                                <th>İşçi Tipi</th>
                                <th class="num">Tam Mesai</th>
                                <th class="num">Yarım Mesai</th>
                                <th class="num">Çift (2x)</th>
                                <th class="num">Fazla Saat</th>
                                <th>Geçerli Kaynak</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($aktifIsciler as $isci):
                                $iid = (int)$isci['id'];
                                $tipId = $isci['isci_tipi_id'] !== null ? (int)$isci['isci_tipi_id'] : null;
                                $tipAd = trim((string)($isci['isci_tipi_ad'] ?? ''));
                                $g = it_ucret_coz($ucretGecmisi, $iid, $bugun, $tipId);
                            ?>
                                <tr>
                                    <td>
                                        <a href="isci_takip_cari.php?isci_id=<?= $iid ?><?= h($cavusQueryAmp) ?>" class="it-isci-link"><?= h($isci['ad_soyad']) ?></a>
                                    </td>
                                    <td>
                                        <?php if ($tipAd !== ''): ?>
                                            <span class="it-rozet it-rozet-cift it-tip-etiket"><?= h($tipAd) ?></span>
                                        <?php else: ?>
                                            <span class="muted">—</span>
                                        <?php endif; ?>
                                    </td>
                                    <?php if ($g === null): ?>
                                        <td class="num muted">—</td>
                                        <td class="num muted">—</td>
                                        <td class="num muted">—</td>
                                        <td class="num muted">—</td>
                                        <td><span class="it-rozet it-rozet-uyari">Tanımsız</span></td>
                                    <?php else:
                                        $ciftTutar = round(2.0 * (float)$g['tam_ucret'], 2);
                                        if ($g['isci_id'] !== null) {
                                            $kaynakSinif = 'it-rozet-fazla';
                                            $kaynakEtiket = 'Kişiye Özel';
                                        } elseif (($g['isci_tipi_id'] ?? null) !== null) {
                                            $kaynakSinif = 'it-rozet-cift';
                                            $gTipAd = trim((string)($g['isci_tipi_ad'] ?? ''));
                                            if ($gTipAd === '') {
                                                $gTipAd = $tipAd !== '' ? $tipAd : ('#' . (int)$g['isci_tipi_id']);
                                            }
                                            $kaynakEtiket = 'Tip: ' . $gTipAd;
                                        } else {
                                            $kaynakSinif = 'it-rozet-tam';
                                            $kaynakEtiket = 'Genel';
                                        }
                                    ?>
                                        <td class="num"><?= h(it_para_fmt((float)$g['tam_ucret'])) ?></td>
                                        <td class="num"><?= h(it_para_fmt((float)$g['yarim_ucret'])) ?></td>
                                        <td class="num"><?= h(it_para_fmt($ciftTutar)) ?></td>
                                        <td class="num"><?= h(it_para_fmt((float)$g['fazla_saat_ucret'])) ?></td>
                                        <td>
                                            <div class="it-kaynak-bilgi">
                                                <span class="it-rozet <?= $kaynakSinif ?>">
                                                    <?= h($kaynakEtiket) ?>
                                                </span>
                                                <span class="muted it-tarih-sabit"><?= h(fmt_date((string)$g['gecerlilik_tarihi'])) ?></span>
                                                <?php if (!empty($g['aciklama'])): ?>
                                                    <small class="muted">· <?= h((string)$g['aciklama']) ?></small>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    <?php endif; ?>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <section class="card">
            <div class="card-head">
                <h2>Ücret Geçmişi</h2>
                <span class="muted"><?= count($ucretGecmisi) ?> kayıt</span>
            </div>
            <?php if ($ucretGecmisi === []): ?>
                <div class="empty">
                    <p>Henüz ücret tanımı girilmemiş. Yukarıdaki formdan tam, yarım ve fazla mesai ücretlerini kaydedin.</p>
                </div>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="data-table tablo-kart it-tablo">
                        <thead>
                            <tr>
                                <th>Geçerlilik Tarihi</th>
                                <th>Kapsam</th>
                                <th class="num">Tam Mesai</th>
                                <th class="num">Yarım Mesai</th>
                                <th class="num">Çift (2x)</th>
                                <th class="num">Fazla Saat</th>
                                <th>Açıklama</th>
                                <?php if ($deleteCan): ?><th class="actions-col">İşlem</th><?php endif; ?>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($ucretGecmisi as $u):
                                $kapsam = (string)($u['kapsam'] ?? ($u['isci_id'] !== null ? 'isci' : (($u['isci_tipi_id'] ?? null) !== null ? 'tip' : 'tumu')));
                                $kapsamEtiket = (string)($u['kapsam_etiket'] ?? ($u['hedef_ad'] ?? ''));
                                $cift = round(2.0 * (float)$u['tam_ucret'], 2);
                            ?>
                                <tr>
                                    <td><strong><?= h(fmt_date((string)$u['gecerlilik_tarihi'])) ?></strong></td>
                                    <td>
                                        <div class="it-kaynak-bilgi">
                                        <?php if ($kapsam === 'tumu'): ?>
                                            <span class="it-rozet it-rozet-tam">TÜM İŞÇİLER</span>
                                        <?php elseif ($kapsam === 'tip'): ?>
                                            <span class="it-rozet it-rozet-cift">İşçi Tipi</span>
                                            <strong><?= h($kapsamEtiket) ?></strong>
                                            <?php if (isset($u['isci_tipi_aktif']) && (int)$u['isci_tipi_aktif'] === 0): ?>
                                                <span class="it-rozet it-rozet-pasif">Pasif</span>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <span class="it-rozet it-rozet-fazla">Kişiye Özel</span>
                                            <strong><?= h($kapsamEtiket) ?></strong>
                                            <?php if ((int)($u['isci_aktif'] ?? 1) === 0): ?>
                                                <span class="it-rozet it-rozet-pasif">Pasif</span>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                        </div>
                                    </td>
                                    <td class="num"><?= h(it_para_fmt((float)$u['tam_ucret'])) ?></td>
                                    <td class="num"><?= h(it_para_fmt((float)$u['yarim_ucret'])) ?></td>
                                    <td class="num"><?= h(it_para_fmt($cift)) ?></td>
                                    <td class="num"><?= h(it_para_fmt((float)$u['fazla_saat_ucret'])) ?></td>
                                    <td><?= ($u['aciklama'] !== null && $u['aciklama'] !== '') ? h((string)$u['aciklama']) : '<span class="muted">—</span>' ?></td>
                                    <?php if ($deleteCan): ?>
                                        <td class="actions-col">
                                            <button type="button" class="btn btn-sm btn-danger" data-it-ucret-sil data-ucret-id="<?= (int)$u['id'] ?>">Sil</button>
                                        </td>
                                    <?php endif; ?>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <?php if ($createCan): ?>
        <div id="itTipAyarModal"
             class="pm-overlay"
             role="dialog"
             aria-modal="true"
             aria-labelledby="itTipAyarBaslik"
             data-edit-can="<?= $editCan ? '1' : '0' ?>"
             data-delete-can="<?= $deleteCan ? '1' : '0' ?>"
             hidden>
            <div class="pm-dialog">
                <div class="pm-header">
                    <h2 class="pm-title" id="itTipAyarBaslik">İşçi Tipleri</h2>
                    <button type="button" class="pm-close" data-it-modal-kapat aria-label="Kapat">×</button>
                </div>
                <div class="pm-body">
                    <div id="itTipModalMesaj" class="it-modal-hata" role="alert" hidden></div>

                    <form method="post" action="isci_takip_kaydet.php" id="itTipModalForm" class="it-tip-modal-form">
                        <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
                        <input type="hidden" name="action" value="isci_tipi_kaydet">
                        <input type="hidden" name="cavus_uid" value="<?= (int)$ownerUid ?>">
                        <input type="hidden" name="geri" value="<?= h($geriUrl) ?>">
                        <input type="hidden" name="id" id="itTipFormId" value="0">
                        <div class="it-alan">
                            <label for="itTipFormIsim" id="itTipFormEtiket">Yeni İşçi Tipi Adı</label>
                            <div class="it-tip-form-satir">
                                <input type="text"
                                       name="ad"
                                       id="itTipFormIsim"
                                       maxlength="80"
                                       placeholder="ör. AYAKÇI, ŞERİTÇİ, PAKETLEME"
                                       autocomplete="off"
                                       required>
                                <button type="submit" class="btn btn-primary" id="itTipFormKaydetBtn">Tip Ekle</button>
                                <button type="button" class="btn btn-ghost" id="itTipFormVazgecBtn" hidden>Vazgeç</button>
                            </div>
                        </div>
                    </form>

                    <div id="itTipModalListe" class="it-tip-modal-liste">
                        <?php if ($tumTipler === []): ?>
                            <div class="empty">
                                <p>Henüz işçi tipi tanımlanmamış. Yukarıdan AYAKÇI, ŞERİTÇİ gibi tipler ekleyebilirsiniz.</p>
                            </div>
                        <?php else: ?>
                            <?php foreach ($tumTipler as $tp):
                                $tpId = (int)$tp['id'];
                                $tpAktif = (int)$tp['aktif'] === 1;
                                $tpIsciSay = (int)$tp['isci_say'];
                                $tpUcretSay = (int)$tp['ucret_say'];
                                $silinebilir = $deleteCan && $tpIsciSay === 0 && $tpUcretSay === 0;
                            ?>
                                <div class="it-tip-modal-satir" data-tip-id="<?= $tpId ?>">
                                    <div class="it-tip-modal-bilgi">
                                        <strong><?= h((string)$tp['ad']) ?></strong>
                                        <span class="it-rozet <?= $tpAktif ? 'it-rozet-aktif' : 'it-rozet-pasif' ?>">
                                            <?= $tpAktif ? 'Aktif' : 'Pasif' ?>
                                        </span>
                                        <small class="muted"><?= $tpIsciSay ?> işçi · <?= $tpUcretSay ?> ücret</small>
                                    </div>
                                    <div class="it-tip-modal-islem">
                                        <?php $tpIsim = (string)$tp['ad']; ?>
                                        <?php if ($editCan): ?>
                                            <button type="button"
                                                    class="btn btn-sm btn-ghost"
                                                    data-it-ucret-tip-duzenle
                                                    data-tip-id="<?= $tpId ?>"
                                                    data-isim="<?= h($tpIsim) ?>">Düzenle</button>
                                            <button type="button"
                                                    class="btn btn-sm btn-ghost"
                                                    data-it-ucret-tip-durum
                                                    data-tip-id="<?= $tpId ?>"
                                                    data-isim="<?= h($tpIsim) ?>"
                                                    data-aktif="<?= $tpAktif ? '0' : '1' ?>">
                                                <?= $tpAktif ? 'Pasif Yap' : 'Aktif Yap' ?>
                                            </button>
                                        <?php endif; ?>
                                        <?php if ($silinebilir): ?>
                                            <button type="button"
                                                    class="btn btn-sm btn-danger"
                                                    data-it-ucret-tip-sil
                                                    data-tip-id="<?= $tpId ?>"
                                                    data-isim="<?= h($tpIsim) ?>">Sil</button>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="pm-footer">
                    <button type="button" class="btn btn-ghost" data-it-modal-kapat>Kapat</button>
                </div>
            </div>
        </div>
        <?php endif; ?>

    <?php endif; ?>
</div>

<?php if ($hazir && $createCan): ?>
<script>
(function () {
    'use strict';

    function trUpper(v) {
        return String(v == null ? '' : v).replace(/[iI]\u0307/g, 'İ').toLocaleUpperCase('tr-TR');
    }

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        var kok = document.getElementById('itUcretKok');
        var form = document.getElementById('itUcretForm');
        if (!kok || !form) return;

        var tipAlani = document.getElementById('itUcretTipAlani');
        var isciAlani = document.getElementById('itUcretIsciAlani');
        var tipSelect = form.querySelector('[data-it-tip-select]');
        var tipYardim = document.getElementById('itUcretTipYardim');
        var kapsamRadios = Array.prototype.slice.call(form.querySelectorAll('[data-it-ucret-kapsam]'));

        function seciliKapsam() {
            for (var i = 0; i < kapsamRadios.length; i++) {
                if (kapsamRadios[i].checked) return kapsamRadios[i].value;
            }
            return 'tumu';
        }

        function kapsamGuncelle() {
            var k = seciliKapsam();
            kapsamRadios.forEach(function (r) {
                var sec = r.closest('.it-kapsam-sec');
                if (sec) sec.classList.toggle('is-aktif', !!r.checked);
            });
            if (tipAlani) tipAlani.hidden = (k !== 'tip');
            if (isciAlani) isciAlani.hidden = (k !== 'isci');
            if (tipSelect) tipSelect.required = (k === 'tip');
        }

        kapsamRadios.forEach(function (r) {
            r.addEventListener('change', kapsamGuncelle);
        });
        kapsamGuncelle();

        form.addEventListener('submit', function (e) {
            var k = seciliKapsam();
            if (k === 'isci') {
                var checked = form.querySelectorAll('input[name="isci_ids[]"]:checked');
                if (!checked.length) {
                    e.preventDefault();
                    window.alert('Lütfen en az bir işçi seçin veya kapsamı değiştirin.');
                }
            }
        });

        // İşçi Tipi Tanımla Modalı
        var acBtn = document.getElementById('itTipAyarAcBtn');
        var modal = document.getElementById('itTipAyarModal');
        if (!acBtn || !modal) return;

        var modalMesaj = document.getElementById('itTipModalMesaj');
        var modalForm = document.getElementById('itTipModalForm');
        var modalListe = document.getElementById('itTipModalListe');
        var tipIdInput = document.getElementById('itTipFormId');
        var tipIsimInput = document.getElementById('itTipFormIsim');
        var tipEtiket = document.getElementById('itTipFormEtiket');
        var tipKaydetBtn = document.getElementById('itTipFormKaydetBtn');
        var tipVazgecBtn = document.getElementById('itTipFormVazgecBtn');
        var cavusId = parseInt(kok.getAttribute('data-it-cavus-uid') || '0', 10);
        var editCan = modal.getAttribute('data-edit-can') === '1';
        var deleteCan = modal.getAttribute('data-delete-can') === '1';

        function csrfDeger() {
            var m = document.querySelector('meta[name="csrf-token"]');
            if (m && m.content) return m.content;
            var i = modalForm ? modalForm.querySelector('input[name="csrf"]') : null;
            return i ? i.value : '';
        }

        function modalMesajGoster(metin, tur) {
            if (!modalMesaj) return;
            if (!metin) {
                modalMesaj.textContent = '';
                modalMesaj.hidden = true;
                return;
            }
            modalMesaj.className = tur === 'ok' ? 'it-modal-bilgi-ok' : 'it-modal-hata';
            modalMesaj.textContent = metin;
            modalMesaj.hidden = false;
        }

        function formSifirla() {
            if (tipIdInput) tipIdInput.value = '0';
            if (tipIsimInput) tipIsimInput.value = '';
            if (tipEtiket) tipEtiket.textContent = 'Yeni İşçi Tipi Adı';
            if (tipKaydetBtn) tipKaydetBtn.textContent = 'Tip Ekle';
            if (tipVazgecBtn) tipVazgecBtn.hidden = true;
        }

        function tipSelectYenile(aktifTipler, secilecekId) {
            if (!tipSelect) return;
            var onceki = secilecekId ? String(secilecekId) : tipSelect.value;
            tipSelect.innerHTML = '<option value="">— İşçi tipi seçin —</option>';
            (aktifTipler || []).forEach(function (tp) {
                var opt = document.createElement('option');
                opt.value = String(tp.id);
                opt.textContent = String(tp.ad) + ' (' + Number(tp.aktif_isci_say || 0) + ' aktif işçi)';
                if (String(tp.id) === onceki) opt.selected = true;
                tipSelect.appendChild(opt);
            });
            if (tipYardim) {
                tipYardim.textContent = (aktifTipler && aktifTipler.length)
                    ? 'Öncelik sırası: Kişiye Özel > İşçi Tipi > Genel (daha yeni tarihli tanım her zaman önceliklidir).'
                    : 'Henüz aktif işçi tipi tanımlanmamış. "⚙ İşçi Tipi Tanımla" ile AYAKÇI, ŞERİTÇİ vb. tipler oluşturabilirsiniz.';
            }
        }

        function tipListeYenile(tumTipler) {
            if (!modalListe) return;
            var liste = Array.isArray(tumTipler) ? tumTipler : [];
            if (!liste.length) {
                modalListe.innerHTML = '<div class="empty"><p>Henüz işçi tipi tanımlanmamış. Yukarıdan AYAKÇI, ŞERİTÇİ gibi tipler ekleyebilirsiniz.</p></div>';
                return;
            }
            modalListe.innerHTML = liste.map(function (tp) {
                var aktifMi = Number(tp.aktif) === 1;
                var isciSay = Number(tp.isci_say || 0);
                var ucretSay = Number(tp.ucret_say || 0);
                var tipIsim = String(tp.ad || '');
                var html = '<div class="it-tip-modal-satir" data-tip-id="' + Number(tp.id) + '">';
                html += '<div class="it-tip-modal-bilgi">';
                html += '<strong>' + esc(tipIsim) + '</strong>';
                html += '<span class="it-rozet ' + (aktifMi ? 'it-rozet-aktif' : 'it-rozet-pasif') + '">' + (aktifMi ? 'Aktif' : 'Pasif') + '</span>';
                html += '<small class="muted">' + isciSay + ' işçi · ' + ucretSay + ' ücret</small>';
                html += '</div><div class="it-tip-modal-islem">';
                if (editCan) {
                    html += '<button type="button" class="btn btn-sm btn-ghost" data-it-ucret-tip-duzenle data-tip-id="' + Number(tp.id) + '" data-isim="' + esc(tipIsim) + '">Düzenle</button>';
                    html += '<button type="button" class="btn btn-sm btn-ghost" data-it-ucret-tip-durum data-tip-id="' + Number(tp.id) + '" data-isim="' + esc(tipIsim) + '" data-aktif="' + (aktifMi ? '0' : '1') + '">' + (aktifMi ? 'Pasif Yap' : 'Aktif Yap') + '</button>';
                }
                if (deleteCan && isciSay === 0 && ucretSay === 0) {
                    html += '<button type="button" class="btn btn-sm btn-danger" data-it-ucret-tip-sil data-tip-id="' + Number(tp.id) + '" data-isim="' + esc(tipIsim) + '">Sil</button>';
                }
                html += '</div></div>';
                return html;
            }).join('');
        }

        function modalGonder(payload) {
            var govde = Object.assign({}, payload, {
                csrf: csrfDeger(),
                cavus_uid: cavusId
            });
            return fetch('isci_takip_kaydet.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-Requested-With': 'fetch',
                    'X-CSRF-Token': govde.csrf || ''
                },
                body: JSON.stringify(govde)
            }).then(function (res) {
                return res.json().then(function (j) {
                    if (!res.ok || !j || !j.ok) {
                        throw new Error((j && (j.hata || j.error)) || 'İşlem tamamlanamadı.');
                    }
                    return j;
                });
            });
        }

        acBtn.addEventListener('click', function () {
            formSifirla();
            modalMesajGoster('', '');
            modal.hidden = false;
            modal.setAttribute('aria-hidden', 'false');
            if (typeof modal._untrap === 'function') modal._untrap();
            var tusDinle = function (ev) {
                if (ev.key === 'Escape') {
                    var kapatBtn = modal.querySelector('[data-it-modal-kapat]');
                    if (kapatBtn) kapatBtn.click();
                    return;
                }
                if (ev.key !== 'Tab') return;
                var odaklar = Array.prototype.slice.call(modal.querySelectorAll('a[href],button:not([disabled]),input:not([disabled]),select:not([disabled]),textarea:not([disabled]),[tabindex]:not([tabindex="-1"])')).filter(function (el) {
                    return !el.hidden && el.offsetParent !== null;
                });
                if (!odaklar.length) return;
                var ilk = odaklar[0];
                var son = odaklar[odaklar.length - 1];
                if (ev.shiftKey && document.activeElement === ilk) {
                    ev.preventDefault();
                    son.focus();
                } else if (!ev.shiftKey && document.activeElement === son) {
                    ev.preventDefault();
                    ilk.focus();
                }
            };
            modal.addEventListener('keydown', tusDinle);
            modal._untrap = function () { modal.removeEventListener('keydown', tusDinle); };
            if (tipIsimInput) {
                setTimeout(function () { try { tipIsimInput.focus(); } catch (_) {} }, 30);
            }
        });

        if (tipVazgecBtn) {
            tipVazgecBtn.addEventListener('click', function () {
                formSifirla();
                modalMesajGoster('', '');
                if (tipIsimInput) tipIsimInput.focus();
            });
        }

        if (modalForm && modalForm.getAttribute('data-it-ucret-tip-bagli') !== '1') {
            modalForm.setAttribute('data-it-ucret-tip-bagli', '1');
            modalForm.addEventListener('submit', function (e) {
                e.preventDefault();
                modalMesajGoster('', '');
                var tid = parseInt((tipIdInput && tipIdInput.value) || '0', 10);
                var adVal = trUpper(tipIsimInput ? tipIsimInput.value : '').trim();
                if (!adVal) {
                    modalMesajGoster('İşçi tipi adı zorunludur.', 'hata');
                    return;
                }
                if (tipKaydetBtn) tipKaydetBtn.disabled = true;
                modalGonder({
                    action: 'isci_tipi_kaydet',
                    id: tid,
                    ad: adVal
                }).then(function (j) {
                    tipListeYenile(j.tipler);
                    tipSelectYenile(j.aktif_tipler, tid === 0 ? j.id : 0);
                    if (tid === 0 && j.id) {
                        kapsamRadios.forEach(function (r) {
                            if (r.value === 'tip') r.checked = true;
                        });
                        kapsamGuncelle();
                    }
                    formSifirla();
                    modalMesajGoster(j.mesaj || 'İşçi tipi kaydedildi.', 'ok');
                }).catch(function (err) {
                    modalMesajGoster(err.message || 'İşçi tipi kaydedilemedi.', 'hata');
                }).finally(function () {
                    if (tipKaydetBtn) tipKaydetBtn.disabled = false;
                });
            });
        }

        if (modalListe) {
            modalListe.addEventListener('click', function (e) {
                var duzBtn = e.target && e.target.closest ? e.target.closest('[data-it-ucret-tip-duzenle]') : null;
                if (duzBtn) {
                    var tid = duzBtn.getAttribute('data-tip-id') || '0';
                    var isim = duzBtn.getAttribute('data-isim') || '';
                    if (tipIdInput) tipIdInput.value = tid;
                    if (tipIsimInput) {
                        tipIsimInput.value = isim;
                        tipIsimInput.focus();
                    }
                    if (tipEtiket) tipEtiket.textContent = 'İşçi Tipi Düzenle';
                    if (tipKaydetBtn) tipKaydetBtn.textContent = 'Güncelle';
                    if (tipVazgecBtn) tipVazgecBtn.hidden = false;
                    modalMesajGoster('', '');
                    return;
                }

                var durBtn = e.target && e.target.closest ? e.target.closest('[data-it-ucret-tip-durum]') : null;
                if (durBtn) {
                    var dId = parseInt(durBtn.getAttribute('data-tip-id') || '0', 10);
                    var dAd = durBtn.getAttribute('data-isim') || '';
                    var yeniAktif = parseInt(durBtn.getAttribute('data-aktif') || '1', 10);
                    if (!dId) return;
                    durBtn.disabled = true;
                    modalMesajGoster('', '');
                    modalGonder({
                        action: 'isci_tipi_kaydet',
                        id: dId,
                        ad: dAd,
                        aktif: yeniAktif
                    }).then(function (j) {
                        tipListeYenile(j.tipler);
                        tipSelectYenile(j.aktif_tipler, 0);
                        modalMesajGoster(j.mesaj || 'İşçi tipi güncellendi.', 'ok');
                    }).catch(function (err) {
                        durBtn.disabled = false;
                        modalMesajGoster(err.message || 'Durum güncellenemedi.', 'hata');
                    });
                    return;
                }

                var silBtn = e.target && e.target.closest ? e.target.closest('[data-it-ucret-tip-sil]') : null;
                if (silBtn) {
                    var sId = parseInt(silBtn.getAttribute('data-tip-id') || '0', 10);
                    var sAd = silBtn.getAttribute('data-isim') || '';
                    if (!sId) return;
                    if (!window.confirm(sAd + ' işçi tipini silmek istediğinize emin misiniz?')) return;
                    silBtn.disabled = true;
                    modalMesajGoster('', '');
                    modalGonder({
                        action: 'isci_tipi_sil',
                        tip_id: sId
                    }).then(function (j) {
                        tipListeYenile(j.tipler);
                        tipSelectYenile(j.aktif_tipler, 0);
                        formSifirla();
                        modalMesajGoster(j.mesaj || 'İşçi tipi silindi.', 'ok');
                    }).catch(function (err) {
                        silBtn.disabled = false;
                        modalMesajGoster(err.message || 'İşçi tipi silinemedi.', 'hata');
                    });
                }
            });
        }
    });
})();
</script>
<?php endif; ?>

<?php render_footer(); ?>

