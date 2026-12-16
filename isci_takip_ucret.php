<?php
// =========================================================
// isci_takip_ucret.php — İşçi Takip: 4. Ücret Girişi
//
// Geçerlilik tarihli genel (tüm işçiler) veya kişiye özel
// tam / yarım / fazla mesai saat ücretlerini tanımlar;
// bugünkü geçerli işçi ücretlerini ve ücret geçmişini listeler.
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
$deleteCan = isci_takip_can('delete');

$bugun = date('Y-m-d');
$geriUrl = 'isci_takip_ucret.php' . (!empty($ownerBilgi['tum_yetki']) && $ownerUid > 0 ? ('?cavus_uid=' . $ownerUid) : '');

$aktifIsciler = [];
$ucretGecmisi = [];
if ($hazir && $ownerUid > 0) {
    $aktifIsciler = it_isci_listele($pdo, $ownerUid, ['aktif' => '1']);
    $ucretGecmisi = it_ucret_listele($pdo, $ownerUid);
}

render_header('Ücret Girişi');
?>
<link rel="stylesheet" href="assets/isci_takip.css?v=<?= @filemtime(__DIR__ . '/assets/isci_takip.css') ?: 1 ?>">
<style>
.it-tumune-kutu{margin-top:14px;padding:10px 12px;border-radius:var(--radius-sm);background:var(--surface-2);border:1px solid var(--border)}
.it-ucret-isci-satir{display:flex;align-items:center;gap:8px;padding:8px 10px;border-radius:var(--radius-sm);border:1px solid var(--border);background:var(--card);cursor:pointer;font-size:.88rem;font-weight:600;min-height:40px}
.it-ucret-isci-satir[hidden]{display:none}
.it-ucret-isci-satir input[type="checkbox"]{width:18px;height:18px;flex:none}
.it-isci-link{font-weight:600;color:var(--primary)}
</style>
<script defer src="assets/isci_takip.js?v=<?= @filemtime(__DIR__ . '/assets/isci_takip.js') ?: 1 ?>"></script>
<?php render_flash(); ?>

<div class="it-sayfa it-kok" id="itUcretKok" data-it-cavus-uid="<?= (int)$ownerUid ?>">
    <?php isci_takip_ust_bar('ucret', 'Ücret Girişi', $ownerBilgi, 'Tam, yarım ve fazla mesai saat ücretlerini tanımlayın'); ?>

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
                        <input type="date" name="gecerlilik_tarihi" id="itUcretTarih" value="<?= h($bugun) ?>" required>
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

                <div class="it-tumune-kutu">
                    <label class="switch">
                        <input type="checkbox" id="itUcretTumune" name="tumune" value="1" checked>
                        <span><strong>Tümüne Uygula</strong> <span class="muted">(tüm işçiler için genel fiyat tanımlar)</span></span>
                    </label>
                </div>

                <div id="itUcretIsciAlani" class="it-ucret-isci-kutu" hidden>
                    <?php if ($aktifIsciler === []): ?>
                        <div class="empty">
                            <p>Aktif işçi bulunamadı. Önce <a href="isci_takip_ekle.php">İşçi Ekle</a> sayfasından işçi ekleyin.</p>
                        </div>
                    <?php else: ?>
                        <div class="it-alan">
                            <label for="itUcretIsciAra">Ücretin Uygulanacağı İşçiler</label>
                            <input type="search" id="itUcretIsciAra" placeholder="İşçi adı yazın..." autocomplete="off">
                        </div>
                        <div class="it-ucret-isci-liste">
                            <?php foreach ($aktifIsciler as $isci): ?>
                                <label class="it-ucret-isci-satir" data-it-ucret-isci data-isim="<?= h($isci['ad_soyad']) ?>">
                                    <input type="checkbox" name="isci_ids[]" value="<?= (int)$isci['id'] ?>">
                                    <span><?= h($isci['ad_soyad']) ?></span>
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
                    <p>Henüz aktif işçi kaydı yok. Yeni işçi eklemek için <a href="isci_takip_ekle.php">İşçi Ekle</a> ekranını kullanın.</p>
                </div>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="data-table tablo-kart it-tablo">
                        <thead>
                            <tr>
                                <th>İşçi</th>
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
                                $g = it_ucret_coz($ucretGecmisi, $iid, $bugun);
                            ?>
                                <tr>
                                    <td>
                                        <a href="isci_takip_cari.php?isci_id=<?= $iid ?>" class="it-isci-link"><?= h($isci['ad_soyad']) ?></a>
                                    </td>
                                    <?php if ($g === null): ?>
                                        <td class="num muted">—</td>
                                        <td class="num muted">—</td>
                                        <td class="num muted">—</td>
                                        <td class="num muted">—</td>
                                        <td><span class="it-rozet it-rozet-uyari">Tanımsız</span></td>
                                    <?php else:
                                        $ozelMi = $g['isci_id'] !== null;
                                        $ciftTutar = round(2.0 * (float)$g['tam_ucret'], 2);
                                    ?>
                                        <td class="num"><?= h(it_para_fmt((float)$g['tam_ucret'])) ?></td>
                                        <td class="num"><?= h(it_para_fmt((float)$g['yarim_ucret'])) ?></td>
                                        <td class="num"><?= h(it_para_fmt($ciftTutar)) ?></td>
                                        <td class="num"><?= h(it_para_fmt((float)$g['fazla_saat_ucret'])) ?></td>
                                        <td>
                                            <div class="it-kaynak-bilgi">
                                                <span class="it-rozet <?= $ozelMi ? 'it-rozet-cift' : 'it-rozet-tam' ?>">
                                                    <?= $ozelMi ? 'Kişiye Özel' : 'Genel' ?>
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
                                $genelMi = $u['isci_id'] === null;
                                $cift = round(2.0 * (float)$u['tam_ucret'], 2);
                            ?>
                                <tr>
                                    <td><strong><?= h(fmt_date((string)$u['gecerlilik_tarihi'])) ?></strong></td>
                                    <td>
                                        <div class="it-kaynak-bilgi">
                                        <?php if ($genelMi): ?>
                                            <span class="it-rozet it-rozet-tam">TÜM İŞÇİLER</span>
                                        <?php else: ?>
                                            <span class="it-rozet it-rozet-cift">Kişiye Özel</span>
                                            <strong><?= h((string)$u['hedef_ad']) ?></strong>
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

    <?php endif; ?>
</div>

<?php render_footer(); ?>
