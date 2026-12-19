<?php
// =========================================================
// config/yukleme_plani_sebo_satir.php — Yükleme Planları (records.php) tablosunda BİR SEBO araç yüklemesi satırı + ▸ detayı.
// YALNIZ records.php döngüsünden (require); $r = sebo_ye_plan_satirlari() satırı. Sütunlar records.php $REC_KOLONLAR sırasıyla
// aynıdır (v676, sahip kararı "Araç yüklemesi başına"). SEBO'da olmayan eski alanlar (Ürün Sahibi, Alıcı, Bölge, Casus No) boş kalır.
// Yalnız gösterir; düzenleme/silme yok.
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }
if (!isset($r, $rec_colspan)) return;

$_sref      = (int)$r['sebo_ref'];
$_skey      = 's' . $_sref;
$_tarih     = fmt_date_short($r['tarih'] ?? null);
$_tarihSort = (string)(strtotime((string)($r['tarih'] ?? '')) ?: 0);
$_firma     = (string)$r['cari_ad'];
$_parti     = (string)($r['parti_no'] ?? '');
$_urun      = (string)$r['urun_ad'];
$_palet     = (int)round((float)($r['palet'] ?? 0));
$_kasa      = (int)round((float)($r['adet'] ?? 0));
$_brut      = (float)($r['darali'] ?? 0);
$_dara      = (float)($r['dara'] ?? 0);
$_net       = (float)($r['safi'] ?? 0);
$_n         = (int)$r['pf_say'];
$_m         = (int)$r['pf_bizde_say'];
$_belge     = (string)($r['belge_no'] ?? '');
if ($_n > 0 && $_m === $_n) { $_kutuSinif = 'sebo-cevrimici'; $_kutu = 'Eşleşti · ' . $_belge; $_kutuBaslik = 'Araç yüklemesindeki ' . $_n . ' palet fişinin hepsi bizde'; }
elseif ($_n > 0)            { $_kutuSinif = 'sebo-gecikmeli'; $_kutu = 'Eksik ' . $_m . '/' . $_n . ' · ' . $_belge; $_kutuBaslik = ($_n - $_m) . ' palet fişi bizde eşleşmedi ya da yok'; }
else                        { $_kutuSinif = 'sebo-yok';       $_kutu = 'Palet fişi yok · ' . $_belge; $_kutuBaslik = 'Araç yüklemesinin satırlarında palet fişi bağı yok'; }
$_href = $rec_bag_can ? ' data-href="sebo_yukleme_bag.php?ref=' . $_sref . '"' : '';

$_det = [];
$_ekle = static function (string $l, mixed $v) use (&$_det): void { $v = trim((string)$v); if ($v !== '') $_det[] = [$l, $v]; };
$_ekle('SEBO Belge No', $_belge);
$_ekle('SEBO Ref', (string)$_sref);
$_ekle('Nakliyeci', $r['nakliyatci_ad']);
$_ekle('Şoför', $r['sofor'] ?? '');
$_ekle('Plaka', trim((string)($r['plaka'] ?? '') . ' / ' . (string)($r['dorse'] ?? ''), ' /'));
$_ekle('Depo', $r['depo_ad']);
$_ekle('İF Ref', (int)($r['ftr_ref'] ?? 0) > 0 ? (string)(int)$r['ftr_ref'] : '');
$_ekle('Açıklama', $r['aciklama'] ?? '');
$_ekle('Açıklama-2', $r['aciklama2'] ?? '');
$_ekle('Şube', $r['sube_ad']);
$_ekle('İşlem', trim((string)($r['user_act'] ?? '') . ' · ' . (string)($r['user_name'] ?? '') . ' · ' . fmt_dt_short($r['user_time'] ?? null), ' ·'));
?>
                <tr class="rec-main-row rec-sebo-row" data-record-id="<?= h($_skey) ?>"<?= $_href ?> tabindex="0" title="<?= $_href !== '' ? 'Ayrıntı için satıra tıklayın' : 'Paletler için ▸' ?>">
                    <td class="pf-cell td-tarih-cell" data-col="tarih" data-value="<?= h($_tarih) ?>" data-sort="<?= h($_tarihSort) ?>"><span><?= $_tarih !== '' ? h($_tarih) : '—' ?></span></td>
                    <td class="pf-cell td-urun-sahibi" data-col="urun_sahibi" data-value=""><span class="muted">—</span></td>
                    <td class="pf-cell" data-col="firma" data-value="<?= h($_firma) ?>"><?= h($_firma) ?></td>
                    <td class="pf-cell" data-col="parti_no" data-value="<?= h($_parti) ?>"><?= h($_parti) ?></td>
                    <td class="pf-cell" data-col="alici" data-value=""></td>
                    <td class="pf-cell" data-col="bolge" data-value=""></td>
                    <td class="pf-cell td-urun-cell" data-col="urun" data-value="<?= h($_urun) ?>"><?= h($_urun) ?></td>
                    <td class="pf-cell td-casus-no" data-col="casus_no" data-value=""></td>
                    <td class="pf-cell pf-num" data-col="palet" data-value="<?= $_palet ?>" data-sort="<?= $_palet ?>"><?= $_palet ?></td>
                    <td class="pf-cell pf-num" data-col="kasa" data-value="<?= $_kasa ?>" data-sort="<?= $_kasa ?>"><?= $_kasa ?></td>
                    <td class="pf-cell pf-num" data-col="brut" data-value="<?= h(fmt_kg($_brut)) ?>" data-sort="<?= h((string)$_brut) ?>"><?= h(fmt_kg($_brut)) ?></td>
                    <td class="pf-cell pf-num" data-col="dara" data-value="<?= h(fmt_kg($_dara)) ?>" data-sort="<?= h((string)$_dara) ?>"><?= h(fmt_kg($_dara)) ?></td>
                    <td class="pf-cell pf-num strong" data-col="net" data-value="<?= h(fmt_kg($_net)) ?>" data-sort="<?= h((string)$_net) ?>"><?= h(fmt_kg($_net)) ?></td>
                    <td class="pf-cell" data-col="sebo" data-value="<?= h($_kutu) ?>"><span class="sebo-rozet <?= $_kutuSinif ?>" title="<?= h($_kutuBaslik) ?>"><?= h($_kutu) ?></span></td>
                    <td class="rec-exp-td" data-col="_detay"><button type="button" class="rec-exp-btn" aria-expanded="false" aria-label="Paletleri aç/kapat" title="Paletleri aç/kapat">▸</button></td>
                </tr>
                <tr class="rec-detail-row" data-detail-for="<?= h($_skey) ?>" hidden>
                    <td colspan="<?= (int)$rec_colspan ?>">
                        <div class="rec-detail-wrap">
                            <?php foreach ($_det as [$_l, $_v]): ?>
                            <div class="rec-detail-item"><span class="rdi-label"><?= h($_l) ?></span><span class="rdi-value"><?= h($_v) ?></span></div>
                            <?php endforeach; ?>
                        </div>
                        <?php if ($r['satirlar']): ?>
                        <div class="rec-detail-stok rec-sebo-paletler">
                            <div class="table-wrap"><table class="data-table tablo-kart rec-sebo-palet-tablo">
                                <thead><tr><th>Pl.No</th><th>Palet Fişi (SEBO)</th><th>Bizdeki palet fişi</th><th>Ürün</th><th>Ambalaj</th><th class="sayi">Adet</th><th class="sayi">Daralı</th><th class="sayi">Dara</th><th class="sayi">Safi</th></tr></thead>
                                <tbody>
                                <?php foreach ($r['satirlar'] as $_s):
                                    $_pf = (int)($_s['paletfisi_ref'] ?? 0);
                                    $_rid = $_s['pf_bizde'] === null ? 0 : (int)$_s['pf_bizde'];
                                    $_bd = (string)($_s['pf_bag_durum'] ?? '');
                                    $_bdRozet = ['eslesti' => ['sebo-cevrimici', 'eşleşti', ''], 'eslesmedi' => ['sebo-gecikmeli', 'eşleşmedi', 'Palet fişinin kartları bizde eşlenmemiş'],
                                        'hatali' => ['sebo-gecikmeli', 'hatalı', 'Eşlemede hata var; palet fişinden düzeltilip yeniden eşlenebilir'],
                                        'iptal' => ['sebo-yok', 'SEBO\'da iptal', ''], 'silindi' => ['sebo-yok', 'SEBO\'da silindi', '']][$_bd] ?? null;
                                    $_rozetHtml = $_bdRozet ? ' <span class="sebo-rozet ' . $_bdRozet[0] . '"' . ($_bdRozet[2] !== '' ? ' title="' . h($_bdRozet[2]) . '"' : '') . '>' . h($_bdRozet[1]) . '</span>' : '';
                                    if ($_pf <= 0) $_biz = '<span class="muted">bağsız</span>';
                                    elseif ($_rid > 0) $_biz = '<a href="record_view.php?id=' . $_rid . '">' . $_rid . '</a>' . $_rozetHtml;
                                    elseif ($_bdRozet) $_biz = ltrim($_rozetHtml);
                                    else $_biz = '<span class="sebo-rozet sebo-yok">bizde yok</span>';
                                ?>
                                <tr><td class="sayi" data-label="Pl.No"><?= h((string)($_s['satir_no'] ?? '')) ?></td><td data-label="Palet Fişi (SEBO)"><?= $_pf > 0 ? h((string)($_s['pf_belge_no'] ?? ('ref ' . $_pf))) : '—' ?></td><td data-label="Bizdeki palet fişi"><?= $_biz ?></td>
                                    <td data-label="Ürün"><?= h((string)$_s['stok_ad']) ?></td><td data-label="Ambalaj"><?= h((string)$_s['ambalaj_ad']) ?></td>
                                    <td class="sayi" data-label="Adet"><?= h(fmt_kg($_s['adet'] ?? 0)) ?></td><td class="sayi" data-label="Daralı"><?= h(fmt_kg($_s['darali'] ?? 0)) ?></td><td class="sayi" data-label="Dara"><?= h(fmt_kg($_s['dara'] ?? 0)) ?></td><td class="sayi" data-label="Safi"><?= h(fmt_kg($_s['safi'] ?? 0)) ?></td></tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table></div>
                        </div>
                        <?php endif; ?>
                    </td>
                </tr>
