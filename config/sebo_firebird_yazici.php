<?php
// =========================================================
// config/sebo_firebird_yazici.php — SEBO Faz 3: Yukleme_plani → SEBO palet fişi + araç yükleme YAZMA yolu (YALNIZ köprü ajanı yükler)
//
// Okuma adaptöründen (config/sebo_firebird.php, SeboSqlBekcisi = yalnız SELECT) AYRIDIR: ayrı sınıf, ayrı bağlantı.
// - Sitede yüklenmez (sitede Firebird yok); ajan yalnız site "gönderim açık" dediğinde VE hedef veritabanı adı tutunca çağırır.
// - Çalıştırılabilen SQL YALNIZ SEBO_YAZMA_SQL sabitindeki deyimlerdir (ad ile seçilir; serbest SQL yolu YOK):
//   belge no (SEBO'nun PARAMS sayacından; sayaç aynı transaction'da 1 ilerletilir), REF ayırma (GEN_ID — SEBO'nun BEFORE INSERT tetikleyicisi verilen REF'i korur),
//   başlık + detay INSERT, belge no çakışma sayımı. DDL YOK; UPDATE yalnız kayıt düzeltmede (aşağıda) ve belge no sayacında;
//   DELETE yalnız belgeden çıkan satır içindir: yük satırı (yk_satir_sil), düzeltilen stok giriş / transfer fişinin satırı (sg_satir_sil, tr_satir_sil).
//   Tek istisna (ajan 1.33.0): SEBO'da İPTAL edilmiş, araca yüklenmemiş palet fişinin kayıt satırı (palet_sil) — SEBO'daki "iptal fiş ikinci kez silinir" adımı.
// - Kayıt düzeltme (SeboDuzeltYazici; ajan 1.16.0): var olan kaydın yalnız SEBO_DUZELTME_TANIM'daki alanları, tek sabit UPDATE ile.
//   Kayıt tx İÇİNDE kilitlenip yeniden okunur; değişen alanın eski değeri SEBO'da artık farklıysa YAZILMAZ (çakışma, kalıcı hata).
// - Araç yükleme (SeboYuklemeYazici): satırlar ÖNCE (BELGE_REF = ayrılan REF), başlık SONRA eklenir; böylece SEBO'nun KENDİ
//   AFTER INSERT tetikleyicisi (IHRACATYUKLEME_AI0 → yuklemedenpaletisaretle) palet fişlerine YUKLEME_REF'i işaretler ve GUNCE'ye
//   'AY' satırı yazar — SEBO uygulamasının yaptığıyla aynı sonuç; biz UPDATE çalıştırmayız. Palet fişleri tx İÇİNDE yeniden
//   okunur (var mı, iptal mi, başka yüklemede mi, değerler yükle aynı mı); yazdıktan sonra çift kullanım ve işaret sayılır.
// - Stok giriş fişi (SeboStokGirisYazici; ajan 1.20.0): yeni fiş (satırlar + başlık), düzeltme (1.22.0) ve iptal (USER_ACT = 'İptal'). Cari hareketini ve GUNCE satırını SEBO'nun
//   KENDİ tetikleyicileri yazar / siler; CARIHAREKET'e hiçbir yazıcı dokunmaz.
// - Transfer fişi (SeboTransferYazici; ajan 1.21.0): yeni fiş, düzeltme (1.22.0) ve iptal; cari / kasa etkisi yoktur, GUNCE 'TR' satırını SEBO'nun tetikleyicisi yazar.
// - Kasa fişi (SeboKasaYazici; ajan 1.23.0): yeni tahsil / tediye fişi ve iptal; virman yazılmaz. Cari hareketini ve GUNCE 'KF' satırını SEBO'nun tetikleyicisi yazar / siler.
// - Yazmadan önce sayaç denetimi (sayacDenetle, salt okuma): üreteç tablosunun en büyük REF'inin gerisindeyse yazılmaz (kalıcı hata).
// - Tek fiş = tek Firebird transaction: başlık + tüm detaylar birlikte commit edilir ya da hiçbiri (yarım kayıt yok).
// - REF commit'ten ÖNCE ayrılır ve siteye bildirilir (çağıranın işi): commit yanıtı kaybolursa REF ile SEBO'da ARANIR,
//   körlemesine yeniden yazılmaz (idempotency; SeboIsDurumu::BELIRSIZ).
// - Yük ajan tarafında YENİDEN denetlenir (sebo_gonderim_yuk_dogrula; config/sebo_gonderim_ortak.php — site de aynı kuralı kullanır).
// Test: php scripts/sebo_gonderim_smoke.php · php scripts/sebo_firebird_sentetik_smoke.php (gerçek pdo_firebird)
// =========================================================
declare(strict_types=1);

require_once __DIR__ . '/sebo_gonderim_ortak.php';   // yük denetimi + karşılaştırma (site de kullanır)

/** Yazma yolunun çalıştırabildiği TÜM deyimler (başka SQL çalıştırılamaz). */
const SEBO_YAZMA_SQL = [
    // Belge no sayacı: SEBO yeni belgenin numarasını buradan alır (DEGER = SIRADAKİ numara; şube başına satır). Biz de ilerletmezsek
    // SEBO bir sonraki belgeye bizimkiyle AYNI numarayı verir (gerçek kopyada doğrulandı, 2026-12-24).
    'belge_sayac_kilitle' => 'SELECT REF, DEGER FROM PARAMS WHERE ADI = ? AND SUBE = ? WITH LOCK',
    'belge_sayac_yaz'     => 'UPDATE PARAMS SET DEGER = ? WHERE REF = ?',
    'belge_max_sube' => 'SELECT COALESCE(MAX(BELGE_NO), 0) AS M FROM IHRACATPALET WHERE SUBE_REF = ? AND TRN_SUBE_REF IS NULL',
    'belge_max_tum'  => 'SELECT COALESCE(MAX(BELGE_NO), 0) AS M FROM IHRACATPALET',
    'belge_say_sube' => 'SELECT COUNT(*) AS N FROM IHRACATPALET WHERE BELGE_NO = ? AND SUBE_REF = ? AND TRN_SUBE_REF IS NULL',
    'belge_say_tum'  => 'SELECT COUNT(*) AS N FROM IHRACATPALET WHERE BELGE_NO = ?',
    'ref_ayir'       => 'SELECT GEN_ID(GEN_IHRACATPALET, 1) AS R FROM RDB$DATABASE',
    'baslik_ekle'    => 'INSERT INTO IHRACATPALET (REF, TARIH, BELGE_NO, PARTI_NO, CARI_REF, PALET_REF, PLT_DARA, ACIKLAMA, ACIKLAMA2,'
                      . ' YUKLEME_REF, SUBE_REF, TRN_SUBE_REF, USER_NAME, USER_ACT, USER_TIME) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, ?, NULL, ?, ?, CURRENT_TIMESTAMP)',
    'detay_ekle'     => 'INSERT INTO IHRACATPALETDETAY (BELGE_REF, CARI_REF, STOK_REF, AMBALAJ_REF, AMB_DARA, ADET, DARALI, DARA, SAFI)'
                      . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
    // --- Araç yükleme (IHRACATYUKLEME + IHRACATYUKLEMEDETAY) ---
    'yk_belge_max_sube' => 'SELECT COALESCE(MAX(BELGE_NO), 0) AS M FROM IHRACATYUKLEME WHERE SUBE_REF = ?',
    'yk_belge_max_tum'  => 'SELECT COALESCE(MAX(BELGE_NO), 0) AS M FROM IHRACATYUKLEME',
    'yk_belge_say_sube' => 'SELECT COUNT(*) AS N FROM IHRACATYUKLEME WHERE BELGE_NO = ? AND SUBE_REF = ?',
    'yk_belge_say_tum'  => 'SELECT COUNT(*) AS N FROM IHRACATYUKLEME WHERE BELGE_NO = ?',
    'yk_ref_ayir'       => 'SELECT GEN_ID(GEN_IHRACATYUKLEME, 1) AS R FROM RDB$DATABASE',
    'yk_palet_oku'      => 'SELECT P.REF, P.YUKLEME_REF, P.PALET_REF, P.PLT_DARA, P.USER_ACT, COUNT(D.REF) AS N, COUNT(DISTINCT D.STOK_REF) AS NS,'
                         . ' COUNT(DISTINCT D.AMBALAJ_REF) AS NA, MIN(D.STOK_REF) AS STOK_REF, MIN(D.AMBALAJ_REF) AS AMBALAJ_REF, MIN(D.AMB_DARA) AS AMB_MIN,'
                         . ' MAX(D.AMB_DARA) AS AMB_MAX, SUM(D.ADET) AS ADET, SUM(D.DARALI) AS DARALI FROM IHRACATPALET P'
                         . ' LEFT JOIN IHRACATPALETDETAY D ON D.BELGE_REF = P.REF WHERE P.REF = ? GROUP BY P.REF, P.YUKLEME_REF, P.PALET_REF, P.PLT_DARA, P.USER_ACT',
    'yk_palet_kullanim' => 'SELECT COUNT(*) AS N FROM IHRACATYUKLEMEDETAY WHERE PALETFISI_REF = ?',
    'yk_detay_ekle'     => 'INSERT INTO IHRACATYUKLEMEDETAY (BELGE_REF, SATIR_NO, STOK_REF, AMBALAJ_REF, PALET_REF, PALETFISI_REF, ADET, DARALI, DARA, PLT_DARA, AMB_DARA, SAFI, ACIKLAMA)'
                         . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, (SELECT SUBSTRING(P.ACIKLAMA FROM 1 FOR 60) FROM IHRACATPALET P WHERE P.REF = ?))',   // SEBO satıra palet fişinin açıklamasını kopyalar (kopyada 7246 satırın hepsi)
    // Palet fişsiz satır (v762 / ajan 1.35.0): PALETFISI_REF = 0. UPDATE yalnız fişsiz satıra: fişli satırın UPDATE'i SEBO tetikleyicisiyle fişin YUKLEME_REF'ini boşaltırdı.
    'yk_fissiz_ekle'    => 'INSERT INTO IHRACATYUKLEMEDETAY (BELGE_REF, SATIR_NO, STOK_REF, AMBALAJ_REF, PALET_REF, ADET, DARALI, DARA, PLT_DARA, AMB_DARA, SAFI, ACIKLAMA, PALETFISI_REF)'
                         . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0)',
    'yk_fissiz_guncelle' => 'UPDATE IHRACATYUKLEMEDETAY SET SATIR_NO = ?, STOK_REF = ?, AMBALAJ_REF = ?, PALET_REF = ?, ADET = ?, DARALI = ?, DARA = ?, PLT_DARA = ?, AMB_DARA = ?, SAFI = ?, ACIKLAMA = ?'
                         . ' WHERE REF = ? AND BELGE_REF = ? AND COALESCE(PALETFISI_REF, 0) = 0',
    'yk_baslik_ekle'    => 'INSERT INTO IHRACATYUKLEME (REF, TARIH, BELGE_NO, PARTI_NO, CARI_REF, PALET, ADET, DARALI, DARA, SAFI, NAKLIYATCI_REF, PLAKA, DORSE, SOFOR,'
                         . ' ACIKLAMA, ACIKLAMA2, DEPO_REF, SUBE_REF, USER_NAME, USER_ACT, USER_TIME)'
                         . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)',
    'yk_palet_isaret'   => 'SELECT COUNT(*) AS N FROM IHRACATPALET WHERE YUKLEME_REF = ?',
    'yk_palet_cift'     => 'SELECT COUNT(*) AS N FROM IHRACATYUKLEMEDETAY A WHERE A.BELGE_REF <> ? AND A.PALETFISI_REF > 0'
                         . ' AND A.PALETFISI_REF IN (SELECT B.PALETFISI_REF FROM IHRACATYUKLEMEDETAY B WHERE B.BELGE_REF = ?)',
    // --- Kayıt düzeltme: araç yükleme başlığı. UPDATE'te SEBO tetikleyicisi IHRACATYUKLEME_AU0 GUNCE'ye 'AY' yazar ve palet fişlerinin
    //     YUKLEME_REF'ini yeniden koyar (gerçek kopyada denendi, 2026-12-24); satırlara ve toplamlara dokunulmaz.
    'yukleme_duzelt_kilitle'  => 'SELECT REF, BELGE_NO, CARI_REF, TARIH, PARTI_NO, DEPO_REF, ACIKLAMA, ACIKLAMA2, NAKLIYATCI_REF, SOFOR, SOFOR_TEL, PLAKA, DORSE,'
                               . ' SOFOR_NOT, FTR_REF, USER_ACT FROM IHRACATYUKLEME WHERE REF = ? WITH LOCK',
    'yukleme_duzelt_guncelle' => 'UPDATE IHRACATYUKLEME SET CARI_REF = ?, TARIH = ?, PARTI_NO = ?, DEPO_REF = ?, ACIKLAMA = ?, ACIKLAMA2 = ?, NAKLIYATCI_REF = ?,'
                               . ' SOFOR = ?, SOFOR_TEL = ?, PLAKA = ?, DORSE = ?, SOFOR_NOT = ?, USER_NAME = ?, USER_ACT = ?, USER_TIME = CURRENT_TIMESTAMP WHERE REF = ?',
    // --- Kayıt düzeltme: palet fişi (SeboPaletDuzeltYazici; ajan 1.17.0). SEBO programının sırası: önce satırlar, sonra başlık (başlık
    //     UPDATE'i GUNCE'ye 'PF' yazar). İptalde satırları SEBO'nun KENDİ tetikleyicisi siler (IHRACATPALET_AU0); biz silmeyiz.
    'palet_duzelt_kilitle'  => 'SELECT REF, BELGE_NO, TARIH, PARTI_NO, CARI_REF, PALET_REF, PLT_DARA, ACIKLAMA, ACIKLAMA2, YUKLEME_REF, USER_ACT FROM IHRACATPALET WHERE REF = ? WITH LOCK',
    'palet_duzelt_satirlar' => 'SELECT REF, CARI_REF, STOK_REF, AMBALAJ_REF, AMB_DARA, ADET, DARALI, DARA, SAFI FROM IHRACATPALETDETAY WHERE BELGE_REF = ? ORDER BY REF WITH LOCK',
    'palet_duzelt_satir'    => 'UPDATE IHRACATPALETDETAY SET CARI_REF = ?, STOK_REF = ?, AMBALAJ_REF = ?, AMB_DARA = ?, ADET = ?, DARALI = ?, DARA = ?, SAFI = ? WHERE REF = ? AND BELGE_REF = ?',
    'palet_duzelt_guncelle' => 'UPDATE IHRACATPALET SET TARIH = ?, PARTI_NO = ?, CARI_REF = ?, PALET_REF = ?, PLT_DARA = ?, ACIKLAMA = ?, ACIKLAMA2 = ?,'
                             . ' USER_NAME = ?, USER_ACT = ?, USER_TIME = CURRENT_TIMESTAMP WHERE REF = ?',
    'palet_duzelt_iptal'    => 'UPDATE IHRACATPALET SET USER_NAME = ?, USER_ACT = ?, USER_TIME = CURRENT_TIMESTAMP WHERE REF = ?',
    // v755 (ajan 1.33.0): SEBO'da silmenin 2. adımı — İptal edilmiş fişin kayıt satırı silinir (SEBO programı da böyle yapar).
    //     Satırları iptalde SEBO tetikleyicisi zaten sildi; silmede IHRACATPALET_AD0 kalanları siler. Yalnız USER_ACT = 'İptal' satır silinir.
    'palet_sil'             => "DELETE FROM IHRACATPALET WHERE REF = ? AND USER_ACT = 'İptal' AND COALESCE(YUKLEME_REF, 0) = 0",
    // --- Araç yüklemesine palet ekleme / çıkarma, yükleme iptali (SeboYuklemePaletYazici; ajan 1.18.0). Tek DELETE'i yüklemeden çıkan
    //     paletin yükleme satırı (palet fişi SİLİNMEZ). Satır silinince SEBO tetikleyicisi (_BD0) o paletin YUKLEME_REF'ini boşaltır; ardından
    //     başlık UPDATE'i kalan satırların paletlerini yeniden işaretler. İptalde satırları SEBO'nun KENDİ tetikleyicisi siler.
    'yk_satirlar'           => 'SELECT REF, PALETFISI_REF, SATIR_NO, STOK_REF, AMBALAJ_REF, PALET_REF, ADET, DARALI, DARA, PLT_DARA, AMB_DARA, SAFI, ACIKLAMA FROM IHRACATYUKLEMEDETAY WHERE BELGE_REF = ? ORDER BY SATIR_NO, REF WITH LOCK',
    'yk_satir_sil'          => 'DELETE FROM IHRACATYUKLEMEDETAY WHERE REF = ? AND BELGE_REF = ?',
    'yk_toplam_guncelle'    => 'UPDATE IHRACATYUKLEME SET PALET = ?, ADET = ?, DARALI = ?, DARA = ?, SAFI = ?, USER_NAME = ?, USER_ACT = ?, USER_TIME = CURRENT_TIMESTAMP WHERE REF = ?',
    'yk_iptal'              => 'UPDATE IHRACATYUKLEME SET USER_NAME = ?, USER_ACT = ?, USER_TIME = CURRENT_TIMESTAMP WHERE REF = ?',
    // --- Kartlar (SeboKartYazici; ajan 1.19.0). Yeni kartın kodu SEBO'nun sayacından: cari → CARITIP (ön kod + sayaç), stok → PARAMS
    //     STOK_KAYIT. Alan varsayılanları SEBO'nun kendi "yeni kart" kaydıyla aynıdır (program kaynağı + kopyadaki son kartlar, 2026-12-24).
    'kart_cari_kilitle'     => 'SELECT REF, UNVANI, VTCK_NO, VERGI_DAIRESI, GSM, E_POSTA, ADRES1, ADRES2, PASIF FROM CARIKART WHERE REF = ? WITH LOCK',
    'kart_cari_guncelle'    => 'UPDATE CARIKART SET UNVANI = ?, VTCK_NO = ?, VERGI_DAIRESI = ?, GSM = ?, E_POSTA = ?, ADRES1 = ?, ADRES2 = ?, PASIF = ?,'
                             . ' USER_NAME = ?, USER_ACT = ?, USER_TIME = CURRENT_TIMESTAMP WHERE REF = ?',
    'kart_cari_ayni_isim'   => 'SELECT FIRST 1 REF, KODU FROM CARIKART WHERE UNVANI = ? AND REF <> ?',
    'kart_cari_ayni_vtck'   => 'SELECT FIRST 1 REF, KODU FROM CARIKART WHERE VTCK_NO = ? AND REF <> ?',
    'kart_cari_kod_say'     => 'SELECT COUNT(*) AS N FROM CARIKART WHERE KODU = ?',
    'kart_cari_sayac'       => 'SELECT REF, ON_KOD, SAYAC FROM CARITIP WHERE REF = ? WITH LOCK',
    'kart_cari_sayac_yaz'   => 'UPDATE CARITIP SET SAYAC = ? WHERE REF = ?',
    'kart_cari_ref_ayir'    => 'SELECT GEN_ID(GEN_CARIKART, 1) AS R, (SELECT MIN(S.REF) FROM SUBELER S) AS SUBE, (SELECT K.KOMISYON FROM HALKESINTITANIM K WHERE K.REF = 1) AS KOMISYON FROM RDB$DATABASE',
    'kart_cari_ekle'        => 'INSERT INTO CARIKART (REF, TIP_REF, KODU, KISAKOD, SUBE_REF, KOMISYON_ORANI, UNVANI, VTCK_NO, VERGI_DAIRESI, GSM, E_POSTA, ADRES1, ADRES2, PASIF, USER_NAME, USER_ACT, USER_TIME,'
                             . ' FATURA_TIPI, ODEME_SEKLI, BELGE_SEKLI, SATIS_TIPI, VERGI_TIPI, IRSALIYE_TIPI, SATIS_FIYATI, DOVIZ_REF, STOK_ARTIKEL, VCARD, VADE, MUTABAKAT, TOPLAMA_MAL, HKS_KAYITLI,'
                             . ' HKS_STOK_YASI, URUN_SON_FIYAT, RISK_LIMITI, DIGER_KESINTI_ORANI1, DIGER_KESINTI_ORANI2, GIZLI, KILITLI, UYARI)'
                             . " VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP, 1, 1, 2, 1, 1, 1, 1, 1, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, '')",
    'kart_stok_kilitle'     => 'SELECT REF, ADI, YABANCI_ADI, GTIP_NO, KDV_ORANI, BIRIM_REF, PASIF FROM STOKKART WHERE REF = ? WITH LOCK',
    'kart_stok_guncelle'    => 'UPDATE STOKKART SET ADI = ?, YABANCI_ADI = ?, GTIP_NO = ?, KDV_ORANI = ?, BIRIM_REF = ?, PASIF = ?, USER_NAME = ?, USER_ACT = ?, USER_TIME = CURRENT_TIMESTAMP WHERE REF = ?',
    'kart_stok_ayni_isim'   => 'SELECT FIRST 1 REF, KODU FROM STOKKART WHERE ADI = ? AND REF <> ?',
    'kart_stok_kod_say'     => 'SELECT COUNT(*) AS N FROM STOKKART WHERE KODU = ?',
    'kart_stok_ref_ayir'    => 'SELECT GEN_ID(GEN_STOKKART, 1) AS R FROM RDB$DATABASE',
    'kart_stok_ekle'        => 'INSERT INTO STOKKART (REF, TIP_REF, KODU, KISAKOD, ADI, YABANCI_ADI, GTIP_NO, KDV_ORANI, BIRIM_REF, PASIF, USER_NAME, USER_ACT, USER_TIME,'
                             . ' SF_KDV, AF_KDV, SF_DOVIZ, AF_DOVIZ, BIRIM2_CARPAN, HKS_BIRIMI_HANGISI, HAL_KDV_OTO, ADETKILOORAN, FATURA_BIRIMI_HANGISI, PBDARAYOK, FIRE_ORANI, PBDARA, MALIYET_REFERANSI, S_FIYATI2, S_FIYATI3, TERAZI)'
                             . " VALUES (?, 1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP, 'H', 'H', 1, 1, 0, 1, 1, 1, 1, 0, 0, 0, 0, 0, 0, 0)",
    'kart_ambalaj_kilitle'  => 'SELECT REF, ADI, AGIRLIK, YABANCI_ADI, PASIF FROM AMBALAJTANIM WHERE REF = ? WITH LOCK',
    'kart_ambalaj_guncelle' => 'UPDATE AMBALAJTANIM SET ADI = ?, AGIRLIK = ?, YABANCI_ADI = ?, PASIF = ? WHERE REF = ?',
    'kart_ambalaj_ayni_isim' => "SELECT FIRST 1 REF, '' AS KODU FROM AMBALAJTANIM WHERE ADI = ? AND REF <> ?",
    'kart_ambalaj_ref_ayir' => 'SELECT GEN_ID(GEN_AMBALAJTANIM, 1) AS R FROM RDB$DATABASE',
    'kart_ambalaj_ekle'     => 'INSERT INTO AMBALAJTANIM (REF, ADI, AGIRLIK, YABANCI_ADI, PASIF) VALUES (?, ?, ?, ?, ?)',
    'kart_palet_kilitle'    => 'SELECT REF, ADI, AGIRLIK, YABANCI_ADI, PASIF FROM PALETTANIM WHERE REF = ? WITH LOCK',
    'kart_palet_guncelle'   => 'UPDATE PALETTANIM SET ADI = ?, AGIRLIK = ?, YABANCI_ADI = ?, PASIF = ? WHERE REF = ?',
    'kart_palet_ayni_isim'  => "SELECT FIRST 1 REF, '' AS KODU FROM PALETTANIM WHERE ADI = ? AND REF <> ?",
    'kart_palet_ref_ayir'   => 'SELECT GEN_ID(GEN_PALETTANIM, 1) AS R FROM RDB$DATABASE',
    'kart_palet_ekle'       => 'INSERT INTO PALETTANIM (REF, ADI, AGIRLIK, YABANCI_ADI, PASIF) VALUES (?, ?, ?, ?, ?)',
    // --- Stok giriş fişi (SeboStokGirisYazici; ajan 1.20.0): yeni fiş, düzeltme ve iptal. Cari hareketi (CARIHAREKET, alacak) ve GUNCE 'SG' satırını SEBO'nun
    //     tetikleyicisi yazar; iptalde satırları ve cari hareketini yine SEBO siler. Sabit değerler programın kendi yeni fişiyle aynıdır (kopyadaki 443 fiş).
    'sg_belge_max_sube' => 'SELECT COALESCE(MAX(BELGE_NO), 0) AS M FROM STOKGIRISFISI WHERE SUBE_REF = ?',
    'sg_belge_max_tum'  => 'SELECT COALESCE(MAX(BELGE_NO), 0) AS M FROM STOKGIRISFISI',
    'sg_belge_say_sube' => 'SELECT COUNT(*) AS N FROM STOKGIRISFISI WHERE BELGE_NO = ? AND SUBE_REF = ?',
    'sg_belge_say_tum'  => 'SELECT COUNT(*) AS N FROM STOKGIRISFISI WHERE BELGE_NO = ?',
    'sg_ref_ayir'       => 'SELECT GEN_ID(GEN_STOKGIRISFISI, 1) AS R FROM RDB$DATABASE',
    'sg_baslik_ekle'    => 'INSERT INTO STOKGIRISFISI (REF, BELGE_NO, TARIH, IRSALIYE_TARIHI, VADE, CARI_REF, DEPO_REF, SUBE_REF, IRSALIYE_NO, ACIKLAMA,'
                         . ' BURUT_TOPLAM, INDIRIM_TOPLAMI, ARA_TOPLAM, MATRAH_TOPLAMI, KDV_TOPLAMI, NET_TOPLAM, FATURA_TOPLAMI, BELGE_TOPLAMI, USER_NAME, USER_ACT, USER_TIME,'
                         . ' CARI_SUBE_REF, FATURA_TIPI, RUSUM_TOPLAMI, ILK_TAHSILAT, TAHSIL_KASA_REF, TAHSIL_POS_REF, PLASIYER_REF, HKS_BILDIRIM_TURU, HKS_ISYERI_ID, SAYFA, IADE,'
                         . ' HKS_IHRACAT, GONDERIM_SEKLI, TESLIM_KODU, DOVIZ_KURU, HKS_SIFAT, NAVLUN, SIGORTA, KDV_TEV_TOPLAMI)'
                         . " VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP, 0, 1, 0, 0, 0, 0, 0, 195, 0, 1, 0, 0, 0, 'YOK', 0, 0, 0, 0, 0)",
    'sg_satir_ekle'     => 'INSERT INTO STOKGIRISFISIDETAY (BELGE_REF, SATIR_NO, STOK_REF, BIRIM_REF, MIKTAR, FIYAT, ILK_FIYAT, INDIRIM_ORANI1, INDIRIM_TUTARI1, KDV_ORANI, KDV_TUTARI,'
                         . ' BURUT_TUTAR, NET_TUTAR, PARTI_NO, ACIKLAMA, MUSTAHSIL_REF, ADET, BRM_CARPAN, INDIRIM_ORANI2, INDIRIM_ORANI3, INDIRIM_TUTARI2, INDIRIM_TUTARI3,'
                         . ' RUSUM_ORANI, RUSUM_TUTARI, KAR_ORANI, BILDIRIM, KDV_TEV_REF, KDV_TEV_ORANI, KDV_TEV_TUTARI)'
                         . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0)',
    'sg_kilitle'        => 'SELECT REF, BELGE_NO, TARIH, CARI_REF, DEPO_REF, SUBE_REF, IRSALIYE_NO, ACIKLAMA, BURUT_TOPLAM, INDIRIM_TOPLAMI, ARA_TOPLAM, KDV_TOPLAMI, FATURA_TOPLAMI,'
                         . ' E_FATURA_REF, FTR_REF, USER_ACT FROM STOKGIRISFISI WHERE REF = ? WITH LOCK',
    'sg_satirlar'       => 'SELECT REF, SATIR_NO, STOK_REF, BIRIM_REF, MIKTAR, FIYAT, INDIRIM_ORANI1, INDIRIM_TUTARI1, KDV_ORANI, KDV_TUTARI, BURUT_TUTAR, NET_TUTAR, PARTI_NO, ACIKLAMA'
                         . ' FROM STOKGIRISFISIDETAY WHERE BELGE_REF = ? ORDER BY SATIR_NO, REF WITH LOCK',
    'sg_iptal'          => 'UPDATE STOKGIRISFISI SET USER_NAME = ?, USER_ACT = ?, USER_TIME = CURRENT_TIMESTAMP WHERE REF = ?',
    //     Düzeltme (1.22.0) SEBO programının sırasıyla: önce satırlar, sonra başlık; başlık UPDATE'i cari hareketini yeniden kurar. Eşleşen satır yerinde
    //     güncellenir (adet, müstahsil gibi bizim bilmediğimiz alanları kalır), fişten çıkan satır silinir. Vade / irsaliye tarihi fiş tarihiyle aynıysa onu izler.
    'sg_satir_guncelle' => 'UPDATE STOKGIRISFISIDETAY SET SATIR_NO = ?, STOK_REF = ?, BIRIM_REF = ?, MIKTAR = ?, FIYAT = ?, ILK_FIYAT = ?, INDIRIM_ORANI1 = ?, INDIRIM_TUTARI1 = ?,'
                         . ' KDV_ORANI = ?, KDV_TUTARI = ?, BURUT_TUTAR = ?, NET_TUTAR = ?, PARTI_NO = ?, ACIKLAMA = ? WHERE REF = ? AND BELGE_REF = ?',
    'sg_satir_sil'      => 'DELETE FROM STOKGIRISFISIDETAY WHERE REF = ? AND BELGE_REF = ?',
    'sg_guncelle'       => 'UPDATE STOKGIRISFISI SET IRSALIYE_TARIHI = CASE WHEN IRSALIYE_TARIHI = TARIH THEN CAST(? AS DATE) ELSE IRSALIYE_TARIHI END,'
                         . ' VADE = CASE WHEN VADE = TARIH THEN CAST(? AS DATE) ELSE VADE END, TARIH = ?, CARI_REF = ?, DEPO_REF = ?, IRSALIYE_NO = ?, ACIKLAMA = ?,'
                         . ' BURUT_TOPLAM = ?, INDIRIM_TOPLAMI = ?, ARA_TOPLAM = ?, MATRAH_TOPLAMI = ?, KDV_TOPLAMI = ?, NET_TOPLAM = ?, FATURA_TOPLAMI = ?, BELGE_TOPLAMI = ?,'
                         . ' USER_NAME = ?, USER_ACT = ?, USER_TIME = CURRENT_TIMESTAMP WHERE REF = ?',
    // --- Alış / satış faturası (SeboAlisYazici / SeboSatisYazici; ajan 1.28.0): yalnız KAĞIT fatura (FATURA_TIPI 1; e-fatura türleri gönderim kuyruğuna girer,
    //     ASLA yazılmaz). Cari hareketi (alışta alacak, satışta borç) ve GUNCE 'AF' / 'SF' SEBO'nun tetikleyicisinden; tahsilat alanları 0 (kasa satırı doğmaz).
    'af_belge_max_sube' => 'SELECT COALESCE(MAX(BELGE_NO), 0) AS M FROM ALISFATURASI WHERE SUBE_REF = ?',
    'af_belge_max_tum'  => 'SELECT COALESCE(MAX(BELGE_NO), 0) AS M FROM ALISFATURASI',
    'af_belge_say_sube' => 'SELECT COUNT(*) AS N FROM ALISFATURASI WHERE BELGE_NO = ? AND SUBE_REF = ?',
    'af_belge_say_tum'  => 'SELECT COUNT(*) AS N FROM ALISFATURASI WHERE BELGE_NO = ?',
    'af_ref_ayir'       => 'SELECT GEN_ID(GEN_ALISFATURASI, 1) AS R FROM RDB$DATABASE',
    'af_baslik_ekle'    => 'INSERT INTO ALISFATURASI (REF, BELGE_NO, TARIH, IRSALIYE_TARIHI, VADE, CARI_REF, DEPO_REF, SUBE_REF, IRSALIYE_NO, ACIKLAMA,'
                         . ' BURUT_TOPLAM, INDIRIM_TOPLAMI, ARA_TOPLAM, MATRAH_TOPLAMI, KDV_TOPLAMI, NET_TOPLAM, FATURA_TOPLAMI, BELGE_TOPLAMI, USER_NAME, USER_ACT, USER_TIME,'
                         . ' CARI_SUBE_REF, FATURA_TIPI, RUSUM_TOPLAMI, ILK_TAHSILAT, TAHSIL_KASA_REF, TAHSIL_POS_REF, PLASIYER_REF, HKS_BILDIRIM_TURU, HKS_ISYERI_ID, SAYFA, IADE,'
                         . ' HKS_IHRACAT, GONDERIM_SEKLI, TESLIM_KODU, DOVIZ_KURU, HKS_SIFAT, NAVLUN, SIGORTA, KDV_TEV_TOPLAMI)'
                         . " VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP, 0, 1, 0, 0, 0, 0, 0, 195, 0, 1, 0, 0, 0, 'YOK', 0, 0, 0, 0, 0)",
    'af_satir_ekle'     => 'INSERT INTO ALISFATURADETAY (BELGE_REF, SATIR_NO, STOK_REF, BIRIM_REF, MIKTAR, FIYAT, ILK_FIYAT, INDIRIM_ORANI1, INDIRIM_TUTARI1, KDV_ORANI, KDV_TUTARI,'
                         . ' BURUT_TUTAR, NET_TUTAR, PARTI_NO, ACIKLAMA, MUSTAHSIL_REF, ADET, BRM_CARPAN, INDIRIM_ORANI2, INDIRIM_ORANI3, INDIRIM_TUTARI2, INDIRIM_TUTARI3,'
                         . ' RUSUM_ORANI, RUSUM_TUTARI, KAR_ORANI, BILDIRIM, KDV_TEV_REF, KDV_TEV_ORANI, KDV_TEV_TUTARI)'
                         . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0)',
    'af_kilitle'        => 'SELECT REF, BELGE_NO, TARIH, CARI_REF, DEPO_REF, SUBE_REF, IRSALIYE_NO, ACIKLAMA, BURUT_TOPLAM, INDIRIM_TOPLAMI, ARA_TOPLAM, KDV_TOPLAMI, FATURA_TOPLAMI,'
                         . ' E_FATURA_REF, FTR_REF, USER_ACT, FATURA_TIPI, ILK_TAHSILAT, MH_FIS_REF, IADE FROM ALISFATURASI WHERE REF = ? WITH LOCK',
    'af_satirlar'       => 'SELECT REF, SATIR_NO, STOK_REF, BIRIM_REF, MIKTAR, FIYAT, INDIRIM_ORANI1, INDIRIM_TUTARI1, KDV_ORANI, KDV_TUTARI, BURUT_TUTAR, NET_TUTAR, PARTI_NO, ACIKLAMA'
                         . ' FROM ALISFATURADETAY WHERE BELGE_REF = ? ORDER BY SATIR_NO, REF WITH LOCK',
    'af_iptal'          => 'UPDATE ALISFATURASI SET USER_NAME = ?, USER_ACT = ?, USER_TIME = CURRENT_TIMESTAMP WHERE REF = ?',
    'af_satir_guncelle' => 'UPDATE ALISFATURADETAY SET SATIR_NO = ?, STOK_REF = ?, BIRIM_REF = ?, MIKTAR = ?, FIYAT = ?, ILK_FIYAT = ?, INDIRIM_ORANI1 = ?, INDIRIM_TUTARI1 = ?,'
                         . ' KDV_ORANI = ?, KDV_TUTARI = ?, BURUT_TUTAR = ?, NET_TUTAR = ?, PARTI_NO = ?, ACIKLAMA = ? WHERE REF = ? AND BELGE_REF = ?',
    'af_satir_sil'      => 'DELETE FROM ALISFATURADETAY WHERE REF = ? AND BELGE_REF = ?',
    'af_guncelle'       => 'UPDATE ALISFATURASI SET IRSALIYE_TARIHI = CASE WHEN IRSALIYE_TARIHI = TARIH THEN CAST(? AS DATE) ELSE IRSALIYE_TARIHI END,'
                         . ' VADE = CASE WHEN VADE = TARIH THEN CAST(? AS DATE) ELSE VADE END, TARIH = ?, CARI_REF = ?, DEPO_REF = ?, IRSALIYE_NO = ?, ACIKLAMA = ?,'
                         . ' BURUT_TOPLAM = ?, INDIRIM_TOPLAMI = ?, ARA_TOPLAM = ?, MATRAH_TOPLAMI = ?, KDV_TOPLAMI = ?, NET_TOPLAM = ?, FATURA_TOPLAMI = ?, BELGE_TOPLAMI = ?,'
                         . ' USER_NAME = ?, USER_ACT = ?, USER_TIME = CURRENT_TIMESTAMP WHERE REF = ?',
    'sf_belge_max_sube' => 'SELECT COALESCE(MAX(BELGE_NO), 0) AS M FROM SATISFATURASI WHERE SUBE_REF = ?',
    'sf_belge_max_tum'  => 'SELECT COALESCE(MAX(BELGE_NO), 0) AS M FROM SATISFATURASI',
    'sf_belge_say_sube' => 'SELECT COUNT(*) AS N FROM SATISFATURASI WHERE BELGE_NO = ? AND SUBE_REF = ?',
    'sf_belge_say_tum'  => 'SELECT COUNT(*) AS N FROM SATISFATURASI WHERE BELGE_NO = ?',
    'sf_ref_ayir'       => 'SELECT GEN_ID(GEN_SATISFATURASI, 1) AS R FROM RDB$DATABASE',
    'sf_baslik_ekle'    => 'INSERT INTO SATISFATURASI (REF, BELGE_NO, TARIH, IRSALIYE_TARIHI, VADE, CARI_REF, DEPO_REF, SUBE_REF, IRSALIYE_NO, ACIKLAMA,'
                         . ' BURUT_TOPLAM, INDIRIM_TOPLAMI, ARA_TOPLAM, MATRAH_TOPLAMI, KDV_TOPLAMI, NET_TOPLAM, FATURA_TOPLAMI, BELGE_TOPLAMI, USER_NAME, USER_ACT, USER_TIME,'
                         . ' CARI_SUBE_REF, FATURA_TIPI, RUSUM_TOPLAMI, ILK_TAHSILAT, TAHSIL_KASA_REF, TAHSIL_POS_REF, PLASIYER_REF, HKS_BILDIRIM_TURU, HKS_ISYERI_ID, SAYFA, IADE,'
                         . ' HKS_IHRACAT, GONDERIM_SEKLI, TESLIM_KODU, DOVIZ_KURU, HKS_SIFAT, NAVLUN, SIGORTA, KDV_TEV_TOPLAMI)'
                         . " VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP, 0, 1, 0, 0, 0, 0, 0, 197, 0, 1, 0, 0, 0, 'YOK', 0, 0, 0, 0, 0)",
    'sf_satir_ekle'     => 'INSERT INTO SATISFATURADETAY (BELGE_REF, SATIR_NO, STOK_REF, BIRIM_REF, MIKTAR, FIYAT, ILK_FIYAT, INDIRIM_ORANI1, INDIRIM_TUTARI1, KDV_ORANI, KDV_TUTARI,'
                         . ' BURUT_TUTAR, NET_TUTAR, PARTI_NO, ACIKLAMA, MUSTAHSIL_REF, ADET, BRM_CARPAN, INDIRIM_ORANI2, INDIRIM_ORANI3, INDIRIM_TUTARI2, INDIRIM_TUTARI3,'
                         . ' RUSUM_ORANI, RUSUM_TUTARI, KAR_ORANI, BILDIRIM, KDV_TEV_REF, KDV_TEV_ORANI, KDV_TEV_TUTARI)'
                         . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0)',
    'sf_kilitle'        => 'SELECT REF, BELGE_NO, TARIH, CARI_REF, DEPO_REF, SUBE_REF, IRSALIYE_NO, ACIKLAMA, BURUT_TOPLAM, INDIRIM_TOPLAMI, ARA_TOPLAM, KDV_TOPLAMI, FATURA_TOPLAMI,'
                         . ' E_FATURA_REF, FTR_REF, USER_ACT, FATURA_TIPI, ILK_TAHSILAT, MH_FIS_REF, IADE FROM SATISFATURASI WHERE REF = ? WITH LOCK',
    'sf_satirlar'       => 'SELECT REF, SATIR_NO, STOK_REF, BIRIM_REF, MIKTAR, FIYAT, INDIRIM_ORANI1, INDIRIM_TUTARI1, KDV_ORANI, KDV_TUTARI, BURUT_TUTAR, NET_TUTAR, PARTI_NO, ACIKLAMA'
                         . ' FROM SATISFATURADETAY WHERE BELGE_REF = ? ORDER BY SATIR_NO, REF WITH LOCK',
    'sf_iptal'          => 'UPDATE SATISFATURASI SET USER_NAME = ?, USER_ACT = ?, USER_TIME = CURRENT_TIMESTAMP WHERE REF = ?',
    'sf_satir_guncelle' => 'UPDATE SATISFATURADETAY SET SATIR_NO = ?, STOK_REF = ?, BIRIM_REF = ?, MIKTAR = ?, FIYAT = ?, ILK_FIYAT = ?, INDIRIM_ORANI1 = ?, INDIRIM_TUTARI1 = ?,'
                         . ' KDV_ORANI = ?, KDV_TUTARI = ?, BURUT_TUTAR = ?, NET_TUTAR = ?, PARTI_NO = ?, ACIKLAMA = ? WHERE REF = ? AND BELGE_REF = ?',
    'sf_satir_sil'      => 'DELETE FROM SATISFATURADETAY WHERE REF = ? AND BELGE_REF = ?',
    'sf_guncelle'       => 'UPDATE SATISFATURASI SET IRSALIYE_TARIHI = CASE WHEN IRSALIYE_TARIHI = TARIH THEN CAST(? AS DATE) ELSE IRSALIYE_TARIHI END,'
                         . ' VADE = CASE WHEN VADE = TARIH THEN CAST(? AS DATE) ELSE VADE END, TARIH = ?, CARI_REF = ?, DEPO_REF = ?, IRSALIYE_NO = ?, ACIKLAMA = ?,'
                         . ' BURUT_TOPLAM = ?, INDIRIM_TOPLAMI = ?, ARA_TOPLAM = ?, MATRAH_TOPLAMI = ?, KDV_TOPLAMI = ?, NET_TOPLAM = ?, FATURA_TOPLAMI = ?, BELGE_TOPLAMI = ?,'
                         . ' USER_NAME = ?, USER_ACT = ?, USER_TIME = CURRENT_TIMESTAMP WHERE REF = ?',
    // --- Transfer fişi (SeboTransferYazici; ajan 1.21.0; düzeltme 1.22.0): yeni fiş, düzeltme ve iptal. İptalde satırları SEBO'nun tetikleyicisi siler. Fiyat 0 yazılır (SEBO da fiyatsız transferi kabul eder).
    'tr_belge_max_sube' => 'SELECT COALESCE(MAX(BELGE_NO), 0) AS M FROM TRANSFERFISI WHERE SUBE_REF = ?',
    'tr_belge_max_tum'  => 'SELECT COALESCE(MAX(BELGE_NO), 0) AS M FROM TRANSFERFISI',
    'tr_belge_say_sube' => 'SELECT COUNT(*) AS N FROM TRANSFERFISI WHERE BELGE_NO = ? AND SUBE_REF = ?',
    'tr_belge_say_tum'  => 'SELECT COUNT(*) AS N FROM TRANSFERFISI WHERE BELGE_NO = ?',
    'tr_ref_ayir'       => 'SELECT GEN_ID(GEN_TRANSFERFISI, 1) AS R FROM RDB$DATABASE',
    'tr_baslik_ekle'    => 'INSERT INTO TRANSFERFISI (REF, BELGE_NO, TARIH, GONDEREN_SUBE_REF, GONDEREN_DEPO_REF, ALAN_SUBE_REF, ALAN_DEPO_REF, SUBE_REF, ACIKLAMA, USER_NAME, USER_ACT, USER_TIME, BELGE_TOPLAMI)'
                         . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP, 0)',
    'tr_satir_ekle'     => 'INSERT INTO TRANSFERFISIDETAY (BELGE_REF, SATIR_NO, STOK_REF, MIKTAR, PARTI_NO, ACIKLAMA, ADET, ILK_FIYAT, FIYAT, NET_TUTAR) VALUES (?, ?, ?, ?, ?, ?, 0, 0, 0, 0)',
    'tr_kilitle'        => 'SELECT REF, BELGE_NO, TARIH, GONDEREN_SUBE_REF, GONDEREN_DEPO_REF, ALAN_SUBE_REF, ALAN_DEPO_REF, SUBE_REF, ACIKLAMA, USER_ACT FROM TRANSFERFISI WHERE REF = ? WITH LOCK',
    'tr_satirlar'       => 'SELECT REF, SATIR_NO, STOK_REF, MIKTAR, PARTI_NO, ACIKLAMA FROM TRANSFERFISIDETAY WHERE BELGE_REF = ? ORDER BY SATIR_NO, REF WITH LOCK',
    'tr_iptal'          => 'UPDATE TRANSFERFISI SET USER_NAME = ?, USER_ACT = ?, USER_TIME = CURRENT_TIMESTAMP WHERE REF = ?',
    'tr_satir_guncelle' => 'UPDATE TRANSFERFISIDETAY SET SATIR_NO = ?, STOK_REF = ?, NET_TUTAR = FIYAT * CAST(? AS NUMERIC(10, 2)), MIKTAR = ?, PARTI_NO = ?, ACIKLAMA = ? WHERE REF = ? AND BELGE_REF = ?',
    'tr_satir_sil'      => 'DELETE FROM TRANSFERFISIDETAY WHERE REF = ? AND BELGE_REF = ?',
    'tr_guncelle'       => 'UPDATE TRANSFERFISI SET TARIH = ?, GONDEREN_SUBE_REF = ?, GONDEREN_DEPO_REF = ?, ALAN_SUBE_REF = ?, ALAN_DEPO_REF = ?, ACIKLAMA = ?,'
                         . ' BELGE_TOPLAMI = COALESCE((SELECT NULLIF(SUM(D.NET_TUTAR), 0) FROM TRANSFERFISIDETAY D WHERE D.BELGE_REF = TRANSFERFISI.REF), BELGE_TOPLAMI),'
                         . ' USER_NAME = ?, USER_ACT = ?, USER_TIME = CURRENT_TIMESTAMP WHERE REF = ?',
    // --- Kasa fişi (SeboKasaYazici; ajan 1.23.0): tahsil (GIREN) ve tediye (CIKAN); numara SEBO'daki gibi yön + şube sayacından gelir.
    //     SEBO'da tediyeden tahsile çevrilen fiş eski numarasını korur, yani aynı numara tekrarlanabilir: en büyük numaraya BAKILMAZ (sayaç 400 atlardı).
    'kf_ref_ayir'       => 'SELECT GEN_ID(GEN_KASAHAREKET, 1) AS R FROM RDB$DATABASE',
    'kf_ekle'           => 'INSERT INTO KASAHAREKET (REF, TARIH, BELGE_NO, BELGE_TIPI, BELGE_REF, CARI_REF, GIREN, CIKAN, OZEL_KODU, KASA_REF, VIRMAN_KASA_REF, HAREKET_TIPI_REF, SUBE_REF, ACIKLAMA, ACIKLAMA2,'
                         . ' HAREKET_SINIFI, ETKISIZ, ILGI_BT, ILGI_REF, USER_NAME, USER_ACT, USER_TIME) VALUES (?, ?, ?, ?, ?, NULLIF(CAST(? AS INTEGER), 0), ?, ?, ?, ?, NULLIF(CAST(? AS INTEGER), 0), ?, ?, ?, ?, 0, 0, ?, 0, ?, ?, CURRENT_TIMESTAMP)',
    'kf_kilitle'        => 'SELECT REF, TARIH, BELGE_NO, BELGE_TIPI, BELGE_REF, CARI_REF, GIREN, CIKAN, OZEL_KODU, KASA_REF, VIRMAN_KASA_REF, HAREKET_TIPI_REF, MH_FIS_REF, TERS_REF, SUBE_REF, ACIKLAMA, ACIKLAMA2, ILGI_BT, ETKISIZ, USER_ACT FROM KASAHAREKET WHERE REF = ? WITH LOCK',
    'kf_es'             => 'SELECT REF, KASA_REF, GIREN FROM KASAHAREKET WHERE BELGE_REF = ? AND BELGE_TIPI = \'KV\' AND ETKISIZ = 1',
    'kf_guncelle'       => 'UPDATE KASAHAREKET SET TARIH = ?, CARI_REF = NULLIF(CAST(? AS INTEGER), 0), GIREN = ?, CIKAN = ?, OZEL_KODU = ?, KASA_REF = ?, VIRMAN_KASA_REF = NULLIF(CAST(? AS INTEGER), 0), HAREKET_TIPI_REF = ?,'
                         . ' ACIKLAMA = ?, ACIKLAMA2 = ?, USER_NAME = ?, USER_ACT = ?, USER_TIME = CURRENT_TIMESTAMP WHERE REF = ?',
    'kf_iptal'          => 'UPDATE KASAHAREKET SET USER_NAME = ?, USER_ACT = ?, USER_TIME = CURRENT_TIMESTAMP WHERE REF = ?',
    'kf_sil'            => "DELETE FROM KASAHAREKET WHERE REF = ? AND USER_ACT = 'İptal' AND COALESCE(MH_FIS_REF, 0) = 0 AND COALESCE(TERS_REF, 0) = 0 AND COALESCE(ETKISIZ, 0) = 0",
    // --- Dövizli cari fişi (SeboDovizliYazici) ve cari dekontu (SeboCariDekontYazici; ajan 1.24.0). CARIHAREKET'i SEBO tetikleyicisi yazar.
    'cf_cari_dov'       => 'SELECT DOVIZ_REF FROM CARIKART WHERE REF = ?',
    'dc_ref_ayir'       => 'SELECT GEN_ID(GEN_DOVIZLIFISHAREKET, 1) AS R FROM RDB$DATABASE',
    'dc_ekle'           => 'INSERT INTO DOVIZLIFISHAREKET (REF, TARIH, BELGE_NO, BELGE_TIPI, BELGE_REF, CARI_REF, GIREN, CIKAN, OZEL_KODU, TANIM_REF, SUBE_REF, ACIKLAMA, ACIKLAMA2,'
                         . ' HAREKET_SINIFI, ETKISIZ, ILGI_BT, ILGI_REF, USER_NAME, USER_ACT, USER_TIME, DOV_REF, DOV_KURU, DOV_GIREN, DOV_CIKAN)'
                         . ' VALUES (?, ?, ?, \'DC\', ?, ?, ?, ?, \'\', ?, ?, ?, ?, 0, 0, \'DC\', 0, ?, ?, CURRENT_TIMESTAMP, ?, 1, ?, ?)',
    'dc_kilitle'        => 'SELECT REF, TARIH, BELGE_NO, CARI_REF, TANIM_REF, SUBE_REF, ACIKLAMA, ACIKLAMA2, MH_FIS_REF, DOV_REF, DOV_GIREN, DOV_CIKAN, USER_ACT FROM DOVIZLIFISHAREKET WHERE REF = ? WITH LOCK',
    'dc_iptal'          => 'UPDATE DOVIZLIFISHAREKET SET USER_NAME = ?, USER_ACT = ?, USER_TIME = CURRENT_TIMESTAMP WHERE REF = ?',
    'cd_ref_ayir'       => 'SELECT GEN_ID(GEN_CARIDEKONT, 1) AS R FROM RDB$DATABASE',
    'cd_satir_ref_ayir' => 'SELECT GEN_ID(GEN_CARIDEKONTDETAY, 1) AS R FROM RDB$DATABASE',
    'cd_ekle'           => 'INSERT INTO CARIDEKONT (REF, TARIH, BELGE_NO, TIP_REF, OZEL_KODU, ACIKLAMA, BORC, ALACAK, SUBE_REF, USER_NAME, USER_ACT, USER_TIME) VALUES (?, ?, ?, 1, \'\', ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)',
    'cd_satir_ekle'     => 'INSERT INTO CARIDEKONTDETAY (REF, BELGE_REF, TARIH, CARI_REF, BELGE_TIPI_REF, EVRAK_NO, EVRAK_TARIHI, BORC, ALACAK, MIKTAR, SUBE_REF, ACIKLAMA, HAREKET_SINIFI, ILGI_BT, ILGI_REF, SATIR_NO, KREDI)'
                         . ' VALUES (?, ?, ?, ?, 8, ?, ?, ?, ?, 0, ?, ?, 0, \'CD\', ?, ?, 0)',
    'cd_kilitle'        => 'SELECT REF, TARIH, BELGE_NO, ACIKLAMA, BORC, ALACAK, TERS_REF, MH_FIS_REF, SUBE_REF, USER_ACT FROM CARIDEKONT WHERE REF = ? WITH LOCK',
    'cd_satirlar'       => 'SELECT REF, SATIR_NO, CARI_REF, BORC, ALACAK, ACIKLAMA, EVRAK_NO FROM CARIDEKONTDETAY WHERE BELGE_REF = ? ORDER BY SATIR_NO, REF WITH LOCK',
    'cd_iptal'          => 'UPDATE CARIDEKONT SET USER_NAME = ?, USER_ACT = ?, USER_TIME = CURRENT_TIMESTAMP WHERE REF = ?',
    // --- Çek dekontu (SeboCekYazici; ajan 1.25.0). İlk hareket satırını ve CARIHAREKET'i SEBO tetikleyicileri yazar.
    'ck_ref_ayir'       => 'SELECT GEN_ID(GEN_CEKDEKONT, 1) AS R FROM RDB$DATABASE',
    'ck_ekle'           => 'INSERT INTO CEKDEKONT (REF, TARIH, BELGE_NO, BELGE_TIPI, CARI_REF, GIREN, CIKAN, BANKA_REF, VADE, EVRAK_NO, SUBE_REF, ACIKLAMA, USER_NAME, USER_ACT, USER_TIME, DEVIR, ACIKLAMA2)'
                         . ' VALUES (?, ?, ?, \'CK\', ?, ?, ?, 0, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP, 0, \'\')',
    'ck_kilitle'        => 'SELECT REF, TARIH, BELGE_NO, CARI_REF, GIREN, CIKAN, VADE, EVRAK_NO, SUBE_REF, ACIKLAMA, USER_ACT FROM CEKDEKONT WHERE REF = ? WITH LOCK',
    'ck_hareketler'     => 'SELECT REF, ISLEM_TIPI, CARI_REF, TARIH, ILKDEKONT, MH_FIS_REF FROM CEKDEKONTDETAY WHERE BELGE_REF = ? ORDER BY REF WITH LOCK',
    'ck_ciro_ekle'      => 'INSERT INTO CEKDEKONTDETAY (REF, BELGE_REF, TARIH, ISLEM_TIPI, CARI_REF, KASA_REF, TANIM_MH_REF, ILKDEKONT, ACIKLAMA, SUBE_REF, USER_NAME, USER_ACT, USER_TIME)'
                         . ' VALUES (0, ?, ?, 8, ?, 0, 0, 0, \'\', ?, ?, ?, CURRENT_TIMESTAMP)',
    'ck_iptal'          => 'UPDATE CEKDEKONT SET USER_NAME = ?, USER_ACT = ?, USER_TIME = CURRENT_TIMESTAMP WHERE REF = ?',
    // --- İhracat faturası (SeboFaturaYazici): başlık + satır + maliyet; yükleme FTR_REF ile bağlanır. Cari satırlarını SEBO tetikleyicisi yazar.
    'fa_ref_ayir'       => 'SELECT GEN_ID(GEN_IHRACATFATURASI, 1) AS R FROM RDB$DATABASE',
    'fa_ekle'           => 'INSERT INTO IHRACATFATURASI (REF, TARIH, BELGE_NO, FATURA_NO, CARI_REF, PALET, ADET, DARALI, DARA, SAFI, FIRE, NET, TUTAR, MALIYET_TUTAR, DOV_REF, DOV_KURU, GONDERIM_SEKLI,'
                         . ' TESLIM_KODU, TESLIM_YERI, CIKIS_YERI, ACIKLAMA, SUBE_REF, USER_NAME, USER_ACT, USER_TIME, AVANS, GCB_NO, GONDERICI, TAKIP_NO, KDV_ORANI, KDV_TUTARI, NET_TUTAR, MASRAF_TUTAR)'
                         . " VALUES (?, ?, ?, 0, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 'YOK', '', '', ?, ?, ?, ?, CURRENT_TIMESTAMP, 0, '', '', '', ?, ?, ?, 0)",
    'fa_satir_ekle'     => 'INSERT INTO IHRACATFATURADETAY (REF, BELGE_REF, STOK_REF, AMBALAJ_REF, PALET, ADET, DARALI, DARA, SAFI, FIRE, NET, FIYAT, TUTAR, MALIYET_FIYAT, PALET_REFLERI, YUKLEME_REF)'
                         . ' VALUES (0, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
    'fa_maliyet_ekle'   => 'INSERT INTO IHRACATFATURAMALIYET (REF, BELGE_REF, GRUBU, TANIM_REF, STOK_REF, URUN_REF, MIKTAR, FIYAT, TUTAR, HESAPLANAN_FIYAT) VALUES (0, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
    'fa_yk_kilitle'     => 'SELECT REF, FTR_REF, USER_ACT FROM IHRACATYUKLEME WHERE REF = ? WITH LOCK',
    'fa_yk_bagla'       => 'UPDATE IHRACATYUKLEME SET FTR_REF = ? WHERE REF = ?',
    'fa_kilitle'        => 'SELECT REF, TARIH, BELGE_NO, CARI_REF, TUTAR, MALIYET_TUTAR, USER_ACT, KDV_ORANI, MASRAF_TUTAR, DOV_KURU, ACIKLAMA FROM IHRACATFATURASI WHERE REF = ? WITH LOCK',
    'fa_say'            => 'SELECT (SELECT COUNT(*) FROM IHRACATFATURADETAY WHERE BELGE_REF = ?) AS S, (SELECT COUNT(*) FROM IHRACATFATURAMALIYET WHERE BELGE_REF = ?) AS M FROM RDB$DATABASE',
    'fa_iptal'          => 'UPDATE IHRACATFATURASI SET USER_NAME = ?, USER_ACT = ?, USER_TIME = CURRENT_TIMESTAMP WHERE REF = ?',
    'fa_duzelt'         => 'UPDATE IHRACATFATURASI SET TARIH = ?, DOV_KURU = ?, ACIKLAMA = ?, FIRE = ?, NET = ?, TUTAR = ?, MALIYET_TUTAR = ?, KDV_TUTARI = ?, NET_TUTAR = ?, USER_NAME = ?, USER_ACT = ?, USER_TIME = CURRENT_TIMESTAMP WHERE REF = ?',
    'fa_satirlar'       => 'SELECT REF, STOK_REF, AMBALAJ_REF, YUKLEME_REF, SAFI, FIRE, NET, FIYAT, TUTAR, MALIYET_FIYAT FROM IHRACATFATURADETAY WHERE BELGE_REF = ? ORDER BY REF',
    'fa_satir_guncelle' => 'UPDATE IHRACATFATURADETAY SET FIRE = ?, NET = ?, FIYAT = ?, TUTAR = ?, MALIYET_FIYAT = ? WHERE REF = ? AND BELGE_REF = ?',
    'fa_maliyetler'     => 'SELECT REF, GRUBU, TANIM_REF, STOK_REF, URUN_REF, MIKTAR, FIYAT, TUTAR FROM IHRACATFATURAMALIYET WHERE BELGE_REF = ? ORDER BY REF',
    'fa_maliyet_guncelle' => 'UPDATE IHRACATFATURAMALIYET SET MIKTAR = ?, FIYAT = ?, TUTAR = ? WHERE REF = ? AND BELGE_REF = ?',
    // --- Sayaç (üreteç) denetimi: GEN_ID(..., 0) DEĞER OKUR, artırmaz. Yazmadan önce her üreteç tablosundaki en büyük REF'in
    //     altında mı bakılır (veritabanı SEBO açıkken kopyalanınca üreteç geride kalır → SEBO'nun kendi tetikleyicisi PK hatası verir).
    'sayac_gunce'      => 'SELECT GEN_ID(GEN_GUNCE_ID, 0) AS G, (SELECT COALESCE(MAX(REF), 0) FROM GUNCE) AS M FROM RDB$DATABASE',
    'sayac_palet'      => 'SELECT GEN_ID(GEN_IHRACATPALET, 0) AS G, (SELECT COALESCE(MAX(REF), 0) FROM IHRACATPALET) AS M FROM RDB$DATABASE',
    'sayac_palet_dty'  => 'SELECT GEN_ID(GEN_IHRACATPALETDETAY, 0) AS G, (SELECT COALESCE(MAX(REF), 0) FROM IHRACATPALETDETAY) AS M FROM RDB$DATABASE',
    'sayac_yukleme'    => 'SELECT GEN_ID(GEN_IHRACATYUKLEME, 0) AS G, (SELECT COALESCE(MAX(REF), 0) FROM IHRACATYUKLEME) AS M FROM RDB$DATABASE',
    'sayac_yukleme_dty'=> 'SELECT GEN_ID(GEN_IHRACATYUKLEMEDETAY, 0) AS G, (SELECT COALESCE(MAX(REF), 0) FROM IHRACATYUKLEMEDETAY) AS M FROM RDB$DATABASE',
    'sayac_kart_cari'    => 'SELECT GEN_ID(GEN_CARIKART, 0) AS G, (SELECT COALESCE(MAX(REF), 0) FROM CARIKART) AS M FROM RDB$DATABASE',
    'sayac_kart_stok'    => 'SELECT GEN_ID(GEN_STOKKART, 0) AS G, (SELECT COALESCE(MAX(REF), 0) FROM STOKKART) AS M FROM RDB$DATABASE',
    'sayac_kart_ambalaj' => 'SELECT GEN_ID(GEN_AMBALAJTANIM, 0) AS G, (SELECT COALESCE(MAX(REF), 0) FROM AMBALAJTANIM) AS M FROM RDB$DATABASE',
    'sayac_kart_palet'   => 'SELECT GEN_ID(GEN_PALETTANIM, 0) AS G, (SELECT COALESCE(MAX(REF), 0) FROM PALETTANIM) AS M FROM RDB$DATABASE',
    'sayac_sg'           => 'SELECT GEN_ID(GEN_STOKGIRISFISI, 0) AS G, (SELECT COALESCE(MAX(REF), 0) FROM STOKGIRISFISI) AS M FROM RDB$DATABASE',
    'sayac_sg_dty'       => 'SELECT GEN_ID(GEN_STOKGIRISFISIDETAY, 0) AS G, (SELECT COALESCE(MAX(REF), 0) FROM STOKGIRISFISIDETAY) AS M FROM RDB$DATABASE',
    'sayac_af'       => 'SELECT GEN_ID(GEN_ALISFATURASI, 0) AS G, (SELECT COALESCE(MAX(REF), 0) FROM ALISFATURASI) AS M FROM RDB$DATABASE',
    'sayac_af_dty'       => 'SELECT GEN_ID(GEN_ALISFATURADETAY, 0) AS G, (SELECT COALESCE(MAX(REF), 0) FROM ALISFATURADETAY) AS M FROM RDB$DATABASE',
    'sayac_sf'       => 'SELECT GEN_ID(GEN_SATISFATURASI, 0) AS G, (SELECT COALESCE(MAX(REF), 0) FROM SATISFATURASI) AS M FROM RDB$DATABASE',
    'sayac_sf_dty'       => 'SELECT GEN_ID(GEN_SATISFATURADETAY, 0) AS G, (SELECT COALESCE(MAX(REF), 0) FROM SATISFATURADETAY) AS M FROM RDB$DATABASE',
    'sayac_tr'           => 'SELECT GEN_ID(GEN_TRANSFERFISI, 0) AS G, (SELECT COALESCE(MAX(REF), 0) FROM TRANSFERFISI) AS M FROM RDB$DATABASE',
    'sayac_tr_dty'       => 'SELECT GEN_ID(GEN_TRANSFERFISIDETAY, 0) AS G, (SELECT COALESCE(MAX(REF), 0) FROM TRANSFERFISIDETAY) AS M FROM RDB$DATABASE',
    'sayac_kasa'         => 'SELECT GEN_ID(GEN_KASAHAREKET, 0) AS G, (SELECT COALESCE(MAX(REF), 0) FROM KASAHAREKET) AS M FROM RDB$DATABASE',
    'sayac_dovizli'      => 'SELECT GEN_ID(GEN_DOVIZLIFISHAREKET, 0) AS G, (SELECT COALESCE(MAX(REF), 0) FROM DOVIZLIFISHAREKET) AS M FROM RDB$DATABASE',
    'sayac_cd'           => 'SELECT GEN_ID(GEN_CARIDEKONT, 0) AS G, (SELECT COALESCE(MAX(REF), 0) FROM CARIDEKONT) AS M FROM RDB$DATABASE',
    'sayac_cd_dty'       => 'SELECT GEN_ID(GEN_CARIDEKONTDETAY, 0) AS G, (SELECT COALESCE(MAX(REF), 0) FROM CARIDEKONTDETAY) AS M FROM RDB$DATABASE',
    'sayac_ck'           => 'SELECT GEN_ID(GEN_CEKDEKONT, 0) AS G, (SELECT COALESCE(MAX(REF), 0) FROM CEKDEKONT) AS M FROM RDB$DATABASE',
    'sayac_ck_dty'       => 'SELECT GEN_ID(GEN_CEKDEKONTDETAY, 0) AS G, (SELECT COALESCE(MAX(REF), 0) FROM CEKDEKONTDETAY) AS M FROM RDB$DATABASE',
    'sayac_fa'           => 'SELECT GEN_ID(GEN_IHRACATFATURASI, 0) AS G, (SELECT COALESCE(MAX(REF), 0) FROM IHRACATFATURASI) AS M FROM RDB$DATABASE',
    'sayac_fa_dty'       => 'SELECT GEN_ID(GEN_IHRACATFATURADETAY, 0) AS G, (SELECT COALESCE(MAX(REF), 0) FROM IHRACATFATURADETAY) AS M FROM RDB$DATABASE',
    'sayac_fa_mal'       => 'SELECT GEN_ID(GEN_IHRACATFATURAMALIYET, 0) AS G, (SELECT COALESCE(MAX(REF), 0) FROM IHRACATFATURAMALIYET) AS M FROM RDB$DATABASE',
    'sayac_cari_hareket' => 'SELECT GEN_ID(GEN_CARIHAREKET, 0) AS G, (SELECT COALESCE(MAX(REF), 0) FROM CARIHAREKET) AS M FROM RDB$DATABASE',
];

/** Sayaç denetimi: deyim adı → [üreteç, tablo] (kullanıcı mesajı için). */
const SEBO_YAZMA_SAYACLAR = [
    'sayac_gunce'       => ['GEN_GUNCE_ID', 'GUNCE'],
    'sayac_palet'       => ['GEN_IHRACATPALET', 'IHRACATPALET'],
    'sayac_palet_dty'   => ['GEN_IHRACATPALETDETAY', 'IHRACATPALETDETAY'],
    'sayac_yukleme'     => ['GEN_IHRACATYUKLEME', 'IHRACATYUKLEME'],
    'sayac_yukleme_dty' => ['GEN_IHRACATYUKLEMEDETAY', 'IHRACATYUKLEMEDETAY'],
    'sayac_kart_cari'    => ['GEN_CARIKART', 'CARIKART'],
    'sayac_kart_stok'    => ['GEN_STOKKART', 'STOKKART'],
    'sayac_kart_ambalaj' => ['GEN_AMBALAJTANIM', 'AMBALAJTANIM'],
    'sayac_kart_palet'   => ['GEN_PALETTANIM', 'PALETTANIM'],
    'sayac_sg'           => ['GEN_STOKGIRISFISI', 'STOKGIRISFISI'],
    'sayac_sg_dty'       => ['GEN_STOKGIRISFISIDETAY', 'STOKGIRISFISIDETAY'],
    'sayac_af'           => ['GEN_ALISFATURASI', 'ALISFATURASI'],
    'sayac_af_dty'       => ['GEN_ALISFATURADETAY', 'ALISFATURADETAY'],
    'sayac_sf'           => ['GEN_SATISFATURASI', 'SATISFATURASI'],
    'sayac_sf_dty'       => ['GEN_SATISFATURADETAY', 'SATISFATURADETAY'],
    'sayac_tr'           => ['GEN_TRANSFERFISI', 'TRANSFERFISI'],
    'sayac_tr_dty'       => ['GEN_TRANSFERFISIDETAY', 'TRANSFERFISIDETAY'],
    'sayac_kasa'         => ['GEN_KASAHAREKET', 'KASAHAREKET'],
    'sayac_dovizli'      => ['GEN_DOVIZLIFISHAREKET', 'DOVIZLIFISHAREKET'],
    'sayac_cd'           => ['GEN_CARIDEKONT', 'CARIDEKONT'],
    'sayac_cd_dty'       => ['GEN_CARIDEKONTDETAY', 'CARIDEKONTDETAY'],
    'sayac_ck'           => ['GEN_CEKDEKONT', 'CEKDEKONT'],
    'sayac_ck_dty'       => ['GEN_CEKDEKONTDETAY', 'CEKDEKONTDETAY'],
    'sayac_fa'           => ['GEN_IHRACATFATURASI', 'IHRACATFATURASI'],
    'sayac_fa_dty'       => ['GEN_IHRACATFATURADETAY', 'IHRACATFATURADETAY'],
    'sayac_fa_mal'       => ['GEN_IHRACATFATURAMALIYET', 'IHRACATFATURAMALIYET'],
    'sayac_cari_hareket' => ['GEN_CARIHAREKET', 'CARIHAREKET'],
];

/** Commit belirsizliği: yazma çağrısı commit'e ulaştı ama sonuç bilinmiyor (bağlantı koptu). REF siteye bildirilmiştir. */
final class SeboYazmaBelirsiz extends RuntimeException
{
    public function __construct(string $mesaj, public readonly int $ref, public readonly int $belgeNo)
    {
        parent::__construct($mesaj);
    }
}

/** Ajanın gönderim turunun kullandığı yazıcı sözleşmesi (modül başına bir sınıf). */
interface SeboYazici
{
    /** @return array{ref:int,belge_no:int} @throws InvalidArgumentException|SeboHata|SeboYazmaBelirsiz */
    public function yaz(array $yuk, callable $rezerv): array;
    public function kapat(): void;
}

/** Ortak bağlantı + sabit deyim çalıştırıcı (yalnız SEBO_YAZMA_SQL). */
abstract class SeboYaziciTaban implements SeboYazici
{
    protected ?PDO $pdo = null;

    /** @param array<string,string> $ayar sebo_ayar_yukle() çıktısı */
    public function __construct(#[\SensitiveParameter] protected readonly array $ayar) {}

    /** Hedef veritabanı dosya adı (yol değil): sitenin beklediği hedefle karşılaştırılır. */
    final public static function dbAdi(array $ayar): string
    {
        return basename(str_replace('\\', '/', (string)($ayar['db'] ?? '')));
    }

    final protected function pdo(): PDO
    {
        if ($this->pdo !== null) return $this->pdo;
        if (!extension_loaded('pdo_firebird')) throw new SeboHata(SeboHata::SURUCU, 'pdo_firebird eklentisi yüklü değil.');
        try {
            $p = new PDO(sebo_dsn($this->ayar), $this->ayar['user'], $this->ayar['pass'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_CASE => PDO::CASE_UPPER,
                // ŞART: pdo_firebird (PHP 8.3) otomatik kayıt açıkken beginTransaction içinde bile her deyimi ayrı ayrı kesinleştirir →
                // rollBack hiçbir şeyi geri almaz, WITH LOCK kilidi hemen bırakılır. (Denendi, 2026-12-24.)
                PDO::ATTR_AUTOCOMMIT => 0,
            ]);
            $p->setAttribute(PDO::FB_ATTR_DATE_FORMAT, '%Y-%m-%d');
            $p->setAttribute(PDO::FB_ATTR_TIMESTAMP_FORMAT, '%Y-%m-%d %H:%M:%S');
        } catch (PDOException $e) {
            throw sebo_pdo_hatasi($e, $this->ayar, 'yazma_baglanti');
        }
        return $this->pdo = $p;
    }

    /** Yalnız adı verilen sabit deyim. @return list<array<string,mixed>> (SELECT) ya da [] */
    final protected function calistir(string $ad, array $param = []): array
    {
        if (!isset(SEBO_YAZMA_SQL[$ad])) throw new SeboHata(SeboHata::BEKCI, 'Yazma yolunda tanımsız deyim: ' . $ad);
        $sql = SEBO_YAZMA_SQL[$ad];
        $st = $this->pdo()->prepare($sql);
        $st->execute(array_values($param));
        if (str_starts_with($sql, 'SELECT')) { $r = $st->fetchAll(PDO::FETCH_ASSOC); $st->closeCursor(); return $r; }
        return [];
    }

    /** tx içindeki hatada geri al + PDO hatasını sınıflandır (çağıran yeniden atar). */
    final protected function geriAl(Throwable $e): Throwable
    {
        try { if ($this->pdo !== null && $this->pdo->inTransaction()) $this->pdo->rollBack(); } catch (PDOException) {}
        return $e instanceof PDOException ? sebo_pdo_hatasi($e, $this->ayar, 'yazma') : $e;
    }

    /**
     * Yazmadan ÖNCE (salt okuma): her üreteç kendi tablosundaki en büyük REF'e ulaşmış mı? Geride kalan varsa SEBO'nun kendi
     * tetikleyicisi (ör. GUNCE_BI) var olan bir REF'i yeniden verir ve yazma PK hatasıyla düşer. Kalıcı hata: SEBO yöneticisi
     * sayacı düzeltmeden (ya da veritabanı SEBO kapalıyken yeniden kopyalanmadan) gönderim yapılmaz. Üreteci biz DÜZELTMEYİZ.
     * @param list<string> $adlar SEBO_YAZMA_SAYACLAR anahtarları
     */
    final protected function sayacDenetle(array $adlar): void
    {
        $geri = [];
        foreach ($adlar as $ad) {
            $r = $this->calistir($ad)[0] ?? [];
            $g = (int)($r['G'] ?? 0); $m = (int)($r['M'] ?? 0);
            if ($g < $m) {
                [$uretec, $tablo] = SEBO_YAZMA_SAYACLAR[$ad];
                $geri[] = "$uretec = $g, $tablo en büyük REF = $m";
            }
        }
        if ($geri) {
            throw new SeboHata(SeboHata::SEMA, 'SEBO veritabanında sayaç geride kalmış (' . implode('; ', $geri) . '). Hiçbir şey yazılmadı. '
                . 'Veritabanı büyük olasılıkla SEBO açıkken kopyalanmış: SEBO kapalıyken yeniden kopyalayın ya da SEBO yöneticisi sayacı en büyük REF\'e getirsin.');
        }
    }

    /**
     * Belge no: SEBO'nun şube sayacındaki sıradaki numara (geride kalmışsa $max + 1); sayaç aynı transaction'da bir sonrakine ilerletilir.
     * Satır kilitlenir: aynı anda SEBO da numara alıyorsa kilit hatası (geri alınır, yeniden denenir).
     */
    final protected function belgeNoAl(string $param, int $sube, int $max): int
    {
        $r = $this->calistir('belge_sayac_kilitle', [$param, $sube]);
        $d = trim((string)($r[0]['DEGER'] ?? ''));
        if (count($r) !== 1 || !ctype_digit($d)) {
            throw new SeboHata(SeboHata::SEMA, "SEBO'nun belge no sayacı okunamadı ($param, şube $sube). Hiçbir şey yazılmadı.");
        }
        $no = max((int)$d, $max + 1);
        if ($no > SEBO_YAZMA_SINIR['belge_no_azami']) throw new SeboHata(SeboHata::SORGU, 'Belge no sınırı (999999) aşıldı.');
        $this->calistir('belge_sayac_yaz', [(string)($no + 1), (int)$r[0]['REF']]);
        return $no;
    }

    /** Palet fişi SEBO'da (bu transaction'ın gördüğü hâliyle) yükteki satırla aynı ve boşta mı? Değilse InvalidArgumentException (kalıcı). */
    final protected function paletDenetle(array $d): void
    {
        $pf = (int)$d['paletfisi_ref'];
        $r = $this->calistir('yk_palet_oku', [$pf])[0] ?? null;
        $ad = "Palet fişi (SEBO REF $pf)";
        if ($r === null) throw new InvalidArgumentException("$ad SEBO'da yok; taslağı yenileyin.");
        if (trim((string)($r['USER_ACT'] ?? '')) === 'İptal' || (int)$r['N'] === 0) throw new InvalidArgumentException("$ad iptal edilmiş ya da satırı yok.");
        if ((int)($r['YUKLEME_REF'] ?? 0) !== 0 || (int)($this->calistir('yk_palet_kullanim', [$pf])[0]['N'] ?? 0) !== 0) {
            throw new InvalidArgumentException("$ad SEBO'da zaten bir araç yüklemesinde.");
        }
        if ((int)$r['NS'] !== 1 || (int)$r['NA'] !== 1 || abs((float)$r['AMB_MIN'] - (float)$r['AMB_MAX']) > 0.00001) {
            throw new InvalidArgumentException("$ad birden çok ürün/ambalaj içeriyor; yükleme satırına çevrilemez.");
        }
        $esit = static fn(mixed $a, mixed $b): bool => abs((float)$a - (float)$b) < 0.00005;
        $farklar = [];
        foreach (['stok_ref' => 'STOK_REF', 'ambalaj_ref' => 'AMBALAJ_REF', 'palet_ref' => 'PALET_REF', 'adet' => 'ADET', 'darali' => 'DARALI',
                  'plt_dara' => 'PLT_DARA', 'amb_dara' => 'AMB_MIN'] as $k => $kol) {
            if (!$esit($r[$kol] ?? 0, $d[$k])) $farklar[] = $kol;
        }
        if ($farklar) throw new InvalidArgumentException("$ad SEBO'da değişmiş (" . implode(', ', $farklar) . "); aynayı yenileyip taslağı yeniden kaydedin.");
    }

    final protected function yuklemeSatirEkle(int $ref, int $satirNo, array $d): void
    {
        if (!empty($d['fissiz'])) {
            $this->calistir('yk_fissiz_ekle', [$ref, $satirNo, $d['stok_ref'], $d['ambalaj_ref'], $d['palet_ref'], $d['adet'], $d['darali'], $d['dara'], $d['plt_dara'], $d['amb_dara'], $d['safi'], $d['aciklama']]);
            return;
        }
        $this->calistir('yk_detay_ekle', [$ref, $satirNo, $d['stok_ref'], $d['ambalaj_ref'], $d['palet_ref'], $d['paletfisi_ref'],
            $d['adet'], $d['darali'], $d['dara'], $d['plt_dara'], $d['amb_dara'], $d['safi'], $d['paletfisi_ref']]);
    }

    final protected function txBaslat(): PDO
    {
        $pdo = $this->pdo();
        try {
            $pdo->beginTransaction();
        } catch (PDOException $e) {
            throw sebo_pdo_hatasi($e, $this->ayar, 'yazma_tx');
        }
        return $pdo;
    }

    /** Commit; yanıt alınamazsa sonuç BİLİNMEZ (SeboYazmaBelirsiz: REF ile aranır, yeniden yazılmaz). */
    final protected function txBitir(PDO $pdo, int $ref, int $belgeNo): void
    {
        try {
            $pdo->commit();
        } catch (PDOException $e) {
            $this->pdo = null;   // bağlantı durumu belirsiz; bir sonraki iş yeni bağlantı açar
            throw new SeboYazmaBelirsiz('Commit sonucu bilinmiyor: ' . sebo_mesaj_temizle($e->getMessage(), $this->ayar), $ref, $belgeNo);
        }
    }

    public function kapat(): void
    {
        $this->pdo = null;
    }
}

/**
 * Palet fişi yazıcısı. Kendi bağlantısını açar (okuyucudan ayrı); yalnız SEBO_YAZMA_SQL deyimlerini çalıştırır.
 * Akış (yaz): tx başlat → belge no (SEBO sayacı) → REF ayır (GEN_ID) → $rezerv(ref, belge_no) geri çağrısı (site REF'i
 * kaydeder; hata atarsa geri alınır, hiçbir şey yazılmaz) → başlık + detay INSERT → belge no çakışma sayımı → commit.
 */
final class SeboPaletYazici extends SeboYaziciTaban
{
    /**
     * Tek fişi tek transaction'da yazar. $rezerv(int $ref, int $belgeNo): void — INSERT'ten ÖNCE çağrılır (site REF'i saklar).
     * @return array{ref:int,belge_no:int}
     * @throws InvalidArgumentException yük geçersiz (hiçbir şey yazılmadı) · SeboHata (geri alındı) · SeboYazmaBelirsiz (commit sonucu bilinmiyor)
     */
    public function yaz(array $yuk, callable $rezerv): array
    {
        $y = sebo_gonderim_yuk_dogrula($yuk);
        $b = $y['baslik'];
        $pdo = $this->txBaslat();
        $ref = 0; $belgeNo = 0;
        try {
            $this->sayacDenetle(['sayac_palet', 'sayac_palet_dty', 'sayac_gunce']);
            $max = $y['belge_kapsam'] === 'tum' ? $this->calistir('belge_max_tum') : $this->calistir('belge_max_sube', [$b['sube_ref']]);
            $belgeNo = $this->belgeNoAl('PALET_FISI_NO', (int)$b['sube_ref'], (int)($max[0]['M'] ?? 0));
            $ref = (int)($this->calistir('ref_ayir')[0]['R'] ?? 0);
            if ($ref <= 0) throw new SeboHata(SeboHata::SEMA, 'GEN_IHRACATPALET üreteci REF vermedi.');
            $rezerv($ref, $belgeNo);   // site REF'i kaydeder; atarsa aşağıda geri alınır (yazılmamış olur)
            $this->calistir('baslik_ekle', [$ref, $b['tarih'], $belgeNo, $b['parti_no'], $b['cari_ref'], $b['palet_ref'], $b['plt_dara'],
                $b['aciklama'], $b['aciklama2'], $b['sube_ref'], $b['user_name'], $b['user_act']]);
            foreach ($y['detay'] as $d) {
                $this->calistir('detay_ekle', [$ref, $d['cari_ref'], $d['stok_ref'], $d['ambalaj_ref'], $d['amb_dara'], $d['adet'], $d['darali'], $d['dara'], $d['safi']]);
            }
            $say = $y['belge_kapsam'] === 'tum' ? $this->calistir('belge_say_tum', [$belgeNo]) : $this->calistir('belge_say_sube', [$belgeNo, $b['sube_ref']]);
            if ((int)($say[0]['N'] ?? 0) !== 1) {
                throw new SeboHata(SeboHata::KILIT, 'Belge no ' . $belgeNo . ' aynı anda SEBO\'da da kullanıldı; geri alındı, yeniden denenecek.', null, true);
            }
        } catch (Throwable $e) {
            throw $this->geriAl($e);
        }
        $this->txBitir($pdo, $ref, $belgeNo);
        return ['ref' => $ref, 'belge_no' => $belgeNo];
    }
}

/**
 * Araç yükleme yazıcısı (IHRACATYUKLEME + IHRACATYUKLEMEDETAY). Tek yükleme = tek transaction.
 * Akış: tx → her palet fişini SEBO'da yeniden oku ve yükle karşılaştır (var, iptal değil, tek ürün/ambalaj, başka yüklemede değil,
 * değerler aynı) → belge no (SEBO sayacı) → REF ayır → $rezerv → satırlar (BELGE_REF = REF) → başlık (SEBO tetikleyicisi palet fişlerini
 * işaretler) → denetim: belge no tekil, işaretli palet sayısı = satır sayısı, palet fişi başka yüklemede yok → commit.
 * Palet fişi uyuşmazlığı KALICI hata (taslak yenilenmeli); belge no / işaret çakışması geçici (kilit, yeniden denenir).
 */
final class SeboYuklemeYazici extends SeboYaziciTaban
{
    /**
     * @return array{ref:int,belge_no:int}
     * @throws InvalidArgumentException yük geçersiz ya da palet fişi SEBO'da uyuşmuyor (hiçbir şey yazılmadı) · SeboHata · SeboYazmaBelirsiz
     */
    public function yaz(array $yuk, callable $rezerv): array
    {
        $y = sebo_yukleme_yuk_dogrula($yuk);
        $b = $y['baslik']; $t = $y['toplam'];
        $pdo = $this->txBaslat();
        $ref = 0; $belgeNo = 0;
        try {
            $this->sayacDenetle(['sayac_yukleme', 'sayac_yukleme_dty', 'sayac_gunce']);
            $fisli = array_values(array_filter($y['detay'], static fn(array $d): bool => empty($d['fissiz'])));
            foreach ($fisli as $d) $this->paletDenetle($d);
            $max = $y['belge_kapsam'] === 'tum' ? $this->calistir('yk_belge_max_tum') : $this->calistir('yk_belge_max_sube', [$b['sube_ref']]);
            $belgeNo = $this->belgeNoAl('ARAC_YUKLEME_NO', (int)$b['sube_ref'], (int)($max[0]['M'] ?? 0));
            $ref = (int)($this->calistir('yk_ref_ayir')[0]['R'] ?? 0);
            if ($ref <= 0) throw new SeboHata(SeboHata::SEMA, 'GEN_IHRACATYUKLEME üreteci REF vermedi.');
            $rezerv($ref, $belgeNo);   // site REF'i kaydeder; atarsa geri alınır (yazılmamış olur)
            foreach ($y['detay'] as $d) {
                $this->yuklemeSatirEkle($ref, (int)$d['satir_no'], $d);
            }
            $this->calistir('yk_baslik_ekle', [$ref, $b['tarih'], $belgeNo, $b['parti_no'], $b['cari_ref'], $t['palet'], $t['adet'], $t['darali'], $t['dara'], $t['safi'],
                $b['nakliyatci_ref'], $b['plaka'], $b['dorse'], $b['sofor'], $b['aciklama'], $b['aciklama2'], $b['depo_ref'], $b['sube_ref'], $b['user_name'], $b['user_act']]);
            $say = $y['belge_kapsam'] === 'tum' ? $this->calistir('yk_belge_say_tum', [$belgeNo]) : $this->calistir('yk_belge_say_sube', [$belgeNo, $b['sube_ref']]);
            if ((int)($say[0]['N'] ?? 0) !== 1) {
                throw new SeboHata(SeboHata::KILIT, 'Yükleme belge no ' . $belgeNo . ' aynı anda SEBO\'da da kullanıldı; geri alındı, yeniden denenecek.', null, true);
            }
            $isaret = (int)($this->calistir('yk_palet_isaret', [$ref])[0]['N'] ?? 0);
            if ($isaret !== count($fisli)) {
                throw new SeboHata(SeboHata::SEMA, "SEBO tetikleyicisi palet fişlerini işaretlemedi ($isaret / " . count($fisli) . "); geri alındı. SEBO şeması beklenenden farklı olabilir.");
            }
            if ((int)($this->calistir('yk_palet_cift', [$ref, $ref])[0]['N'] ?? 0) !== 0) {
                throw new SeboHata(SeboHata::KILIT, 'Palet fişlerinden biri aynı anda SEBO\'da başka yüklemeye eklendi; geri alındı.', null, true);
            }
        } catch (Throwable $e) {
            throw $this->geriAl($e);
        }
        $this->txBitir($pdo, $ref, $belgeNo);
        return ['ref' => $ref, 'belge_no' => $belgeNo];
    }
}

/**
 * Kayıt düzeltme yazıcısı: SEBO'da VAR OLAN tek kaydın izinli alanları (SEBO_DUZELTME_TANIM[$modul]). Tek kayıt = tek transaction.
 * Akış: tx → kaydı KİLİTLE ve oku (WITH LOCK: SEBO'da o an düzenlenen kayıt → kilit hatası, yeniden denenir) → yoksa / iptalse / değişen
 * alanın eski değeri artık farklıysa kalıcı hata (hiçbir şey yazılmaz) → $rezerv (REF = kaydın kendi REF'i) → tek UPDATE: değişen alanlar
 * yeni değer, diğerleri az önce okunan değer → tekrar oku → commit. Yeni REF / belge no üretilmez.
 */
final class SeboDuzeltYazici extends SeboYaziciTaban
{
    /** modül → [kilitle+oku deyimi, güncelle deyimi, yazmadan önce denetlenen sayaçlar] */
    private const DEYIMLER = [
        'yukleme_duzelt' => ['yukleme_duzelt_kilitle', 'yukleme_duzelt_guncelle', ['sayac_gunce']],
    ];

    /** @param array<string,string> $ayar */
    public function __construct(#[\SensitiveParameter] array $ayar, private readonly string $modul)
    {
        if (!isset(self::DEYIMLER[$modul], SEBO_DUZELTME_TANIM[$modul])) throw new SeboHata(SeboHata::BEKCI, 'Bilinmeyen düzeltme türü: ' . $modul);
        parent::__construct($ayar);
    }

    /** @return array{ref:int,belge_no:int} */
    public function yaz(array $yuk, callable $rezerv): array
    {
        $y = sebo_duzeltme_yuk_dogrula($this->modul, $yuk);
        [$oku, $guncelle, $sayaclar] = self::DEYIMLER[$this->modul];
        $ref = $y['hedef_ref'];
        $pdo = $this->txBaslat();
        try {
            $this->sayacDenetle($sayaclar);
            $r = $this->calistir($oku, [$ref])[0] ?? null;
            if ($r === null) throw new InvalidArgumentException('Kayıt SEBO\'da bulunamadı (silinmiş).');
            if (trim((string)($r['USER_ACT'] ?? '')) === 'İptal') throw new InvalidArgumentException('Kayıt SEBO\'da iptal edilmiş.');
            if ((int)($r['FTR_REF'] ?? 0) > 0) throw new InvalidArgumentException('Bu yüklemenin SEBO\'da ihracat faturası var; değiştirilemez.');   // SEBO bütün fişi kilitler (ajan 1.35.0)
            $cakisan = sebo_duzeltme_farklar($this->modul, $y, $r, 'eski');
            if ($cakisan) throw new InvalidArgumentException('Kayıt bu arada SEBO\'da değişti (' . implode(', ', $cakisan) . '); sayfayı yenileyip yeniden düzeltin.');
            $belgeNo = (int)$r['BELGE_NO'];
            $rezerv($ref, $belgeNo);
            $p = [];
            foreach (SEBO_DUZELTME_TANIM[$this->modul] as $alan => $t) $p[] = isset($y['degisen'][$alan]) ? $y['degisen'][$alan]['yeni'] : ($r[$t[2]] ?? null);
            $this->calistir($guncelle, [...$p, $y['user_name'], SEBO_DUZELTME_USER_ACT, $ref]);
            $son = $this->calistir($oku, [$ref])[0] ?? [];
            $fark = sebo_duzeltme_farklar($this->modul, $y, $son, 'yeni');
            if ($fark) throw new SeboHata(SeboHata::SEMA, 'Yazılan değer SEBO\'da farklı okundu (' . implode(', ', $fark) . '); geri alındı.');
        } catch (Throwable $e) {
            throw $this->geriAl($e);
        }
        $this->txBitir($pdo, $ref, $belgeNo);
        return ['ref' => $ref, 'belge_no' => $belgeNo];
    }
}

/**
 * Palet fişi düzeltme / iptal yazıcısı (IHRACATPALET + IHRACATPALETDETAY). Tek fiş = tek transaction.
 * Akış: tx → başlığı ve satırları KİLİTLE + oku → yok / iptal / araca yüklenmişse ya da değişen alanın eski değeri artık farklıysa kalıcı
 * hata → $rezerv → satır UPDATE'leri → başlık UPDATE'i (iptalde yalnız USER_ACT) → tekrar oku → commit. Satır eklenmez, biz satır silmeyiz.
 */
final class SeboPaletDuzeltYazici extends SeboYaziciTaban
{
    /** @return array{ref:int,belge_no:int} */
    public function yaz(array $yuk, callable $rezerv): array
    {
        $y = sebo_palet_duzelt_yuk_dogrula($yuk);
        $ref = $y['hedef_ref'];
        $pdo = $this->txBaslat();
        try {
            $this->sayacDenetle(['sayac_gunce']);
            $b = $this->calistir('palet_duzelt_kilitle', [$ref])[0] ?? null;
            if ($y['islem'] === 'sil') {
                // Silme (2. adım): fiş zaten yoksa iş tamamdır (SEBO'dan elle silinmiş); İptal edilmemiş ya da araca yüklenmiş fiş silinmez.
                if ($b === null) {
                    $rezerv($ref, $y['belge_no']);
                    $this->txBitir($pdo, $ref, $y['belge_no']);
                    return ['ref' => $ref, 'belge_no' => $y['belge_no']];
                }
                if (trim((string)($b['USER_ACT'] ?? '')) !== 'İptal') throw new InvalidArgumentException('Palet fişi SEBO\'da iptal edilmemiş; önce iptal edilmeli.');
                if ((int)($b['YUKLEME_REF'] ?? 0) > 0 || (int)($this->calistir('yk_palet_kullanim', [$ref])[0]['N'] ?? 0) > 0) {
                    throw new InvalidArgumentException('Palet fişi SEBO\'da araca yüklenmiş; silinemez.');
                }
                $belgeNo = (int)$b['BELGE_NO'];
                $rezerv($ref, $belgeNo);
                $this->calistir('palet_sil', [$ref]);
                if ($this->calistir('palet_duzelt_kilitle', [$ref]) || $this->calistir('palet_duzelt_satirlar', [$ref])) {
                    throw new SeboHata(SeboHata::SEMA, 'Palet fişi SEBO\'da silinemedi (kayıt duruyor); geri alındı.');
                }
                $this->txBitir($pdo, $ref, $belgeNo);
                return ['ref' => $ref, 'belge_no' => $belgeNo];
            }
            if ($b === null) throw new InvalidArgumentException('Palet fişi SEBO\'da bulunamadı (silinmiş).');
            if (trim((string)($b['USER_ACT'] ?? '')) === 'İptal') throw new InvalidArgumentException('Palet fişi SEBO\'da iptal edilmiş.');
            if ((int)($b['YUKLEME_REF'] ?? 0) > 0 || (int)($this->calistir('yk_palet_kullanim', [$ref])[0]['N'] ?? 0) > 0) {
                throw new InvalidArgumentException('Palet fişi SEBO\'da araca yüklenmiş; önce araç yüklemesinden çıkarılmalı.');
            }
            $satirlar = $this->calistir('palet_duzelt_satirlar', [$ref]);
            $cakisan = sebo_palet_duzelt_farklar($y, $b, $satirlar, 'eski');
            if ($cakisan) throw new InvalidArgumentException('Fiş bu arada SEBO\'da değişti (' . implode(', ', $cakisan) . ').');
            $belgeNo = (int)$b['BELGE_NO'];
            $rezerv($ref, $belgeNo);
            $deger = static function (array $tanim, array $degisen, array $satir): array {
                $p = [];
                foreach ($tanim as $alan => $t) $p[] = isset($degisen[$alan]) ? $degisen[$alan]['yeni'] : ($satir[$t[2]] ?? null);
                return $p;
            };
            if ($y['islem'] === 'iptal') {
                $this->calistir('palet_duzelt_iptal', [$y['user_name'], 'İptal', $ref]);
            } else {
                foreach ($satirlar as $s) {
                    $d = $y['detay'][(int)$s['REF']] ?? null;
                    if ($d !== null) $this->calistir('palet_duzelt_satir', [...$deger(SEBO_PALET_DUZELT_DETAY, $d, $s), (int)$s['REF'], $ref]);
                }
                $this->calistir('palet_duzelt_guncelle', [...$deger(SEBO_DUZELTME_TANIM['palet_duzelt'], $y['degisen'], $b), $y['user_name'], SEBO_DUZELTME_USER_ACT, $ref]);
            }
            $son = $this->calistir('palet_duzelt_satirlar', [$ref]);
            $fark = sebo_palet_duzelt_farklar($y, $this->calistir('palet_duzelt_kilitle', [$ref])[0] ?? [], $son, 'yeni');
            if ($y['islem'] === 'iptal' && $son) $fark[] = 'iptal edilen fişin satırları kaldı';
            if ($fark) throw new SeboHata(SeboHata::SEMA, 'Yazılan değer SEBO\'da farklı okundu (' . implode(', ', $fark) . '); geri alındı.');
        } catch (Throwable $e) {
            throw $this->geriAl($e);
        }
        $this->txBitir($pdo, $ref, $belgeNo);
        return ['ref' => $ref, 'belge_no' => $belgeNo];
    }
}

/**
 * Araç yüklemesine palet ekleme / çıkarma ve yükleme iptali (IHRACATYUKLEME + IHRACATYUKLEMEDETAY). Tek yükleme = tek transaction.
 * Akış: tx → başlığı ve satırları KİLİTLE + oku → yok / iptal / faturalı ise ya da palet artık beklenen yerde değilse kalıcı hata → $rezerv →
 * çıkan satırlar silinir, yeni satırlar eklenir, palet fişsiz satırlar eklenir / düzeltilir / silinir (1.35.0) → başlık toplamları (SEBO tetikleyicisi kalan paletleri yeniden işaretler) → denetim → commit.
 */
final class SeboYuklemePaletYazici extends SeboYaziciTaban
{
    /** @return array{ref:int,belge_no:int} */
    public function yaz(array $yuk, callable $rezerv): array
    {
        $y = sebo_yukleme_palet_yuk_dogrula($yuk);
        $ref = $y['hedef_ref'];
        $pdo = $this->txBaslat();
        try {
            $this->sayacDenetle(['sayac_yukleme_dty', 'sayac_gunce']);
            $b = $this->calistir('yukleme_duzelt_kilitle', [$ref])[0] ?? null;
            if ($b === null) throw new InvalidArgumentException('Araç yüklemesi SEBO\'da bulunamadı (silinmiş).');
            if (trim((string)($b['USER_ACT'] ?? '')) === 'İptal') throw new InvalidArgumentException('Araç yüklemesi SEBO\'da iptal edilmiş.');
            if ((int)($b['FTR_REF'] ?? 0) > 0) throw new InvalidArgumentException('Bu yüklemenin SEBO\'da ihracat faturası var; paletleri değiştirilemez, iptal edilemez.');
            $belgeNo = (int)$b['BELGE_NO'];
            $satirlar = $this->calistir('yk_satirlar', [$ref]);
            if ($y['islem'] === 'iptal') {
                $rezerv($ref, $belgeNo);
                $this->calistir('yk_iptal', [$y['user_name'], 'İptal', $ref]);
            } else {
                $sil = [];
                foreach ($y['cikan'] as $pf) {
                    $s = array_values(array_filter($satirlar, static fn(array $s): bool => (int)$s['PALETFISI_REF'] === $pf));
                    if (!$s) throw new InvalidArgumentException("Palet fişi (SEBO REF $pf) bu yüklemeden SEBO'da zaten çıkarılmış.");
                    foreach ($s as $x) $sil[] = (int)$x['REF'];
                }
                foreach ($y['eklenen'] as $d) $this->paletDenetle($d);
                $fissiz = $y['fissiz'] ?? [];
                if ($fissiz) {
                    $var = [];
                    foreach ($satirlar as $s) if ((int)$s['PALETFISI_REF'] === 0) $var[(int)$s['REF']] = sebo_fissiz_oku($s);
                    $degisti = count($var) !== $y['fissiz_once'];
                    foreach ($fissiz as $x) $degisti = $degisti || ($x['islem'] !== 'ekle' && (!isset($var[$x['ref']]) || !sebo_fissiz_ayni($x['eski'], $var[$x['ref']])));
                    if ($degisti) throw new InvalidArgumentException('Yüklemenin palet fişsiz satırları bu arada SEBO\'da değişti; SEBO\'daki hâli geçerli. Sayfayı yenileyip yeniden deneyin.');
                }
                $fek = array_values(array_filter($fissiz, static fn(array $x): bool => $x['islem'] === 'ekle'));
                foreach ($fissiz as $x) if ($x['islem'] === 'sil') $sil[] = $x['ref'];
                if (count($satirlar) - count($sil) + count($y['eklenen']) + count($fek) < 1) throw new InvalidArgumentException('Yüklemede en az bir palet kalmalı; hepsini çıkarmak için yüklemeyi iptal edin.');
                $rezerv($ref, $belgeNo);
                foreach ($sil as $x) $this->calistir('yk_satir_sil', [$x, $ref]);
                $no = $satirlar ? max(array_map(static fn(array $s): int => (int)$s['SATIR_NO'], $satirlar)) : 0;
                foreach ($fissiz as $x) if ($x['islem'] !== 'sil') $no = max($no, $x['yeni']['satir_no']);
                foreach ($y['eklenen'] as $d) $this->yuklemeSatirEkle($ref, ++$no, $d);
                foreach ($fek as $x) $this->yuklemeSatirEkle($ref, $x['yeni']['satir_no'] ?: ++$no, ['fissiz' => 1] + $x['yeni']);
                foreach ($fissiz as $x) {
                    if ($x['islem'] !== 'duzelt') continue;
                    $v = $x['yeni'];
                    $this->calistir('yk_fissiz_guncelle', [$v['satir_no'], $v['stok_ref'], $v['ambalaj_ref'], $v['palet_ref'], $v['adet'], $v['darali'], $v['dara'], $v['plt_dara'], $v['amb_dara'], $v['safi'], $v['aciklama'], $x['ref'], $ref]);
                }
                $son = $this->calistir('yk_satirlar', [$ref]);
                $top = static fn(string $k): int => (int)round(array_sum(array_map(static fn(array $s): float => (float)$s[$k], $son)));
                if ($top('ADET') > SEBO_YUKLEME_SINIR['toplam_azami']) throw new InvalidArgumentException('Toplam adet SEBO sınırını (999999) aşıyor.');
                $this->calistir('yk_toplam_guncelle', [count(array_unique(array_map(static fn(array $s): int => (int)$s['SATIR_NO'], $son))), $top('ADET'), $top('DARALI'), $top('DARA'), $top('SAFI'), $y['user_name'], SEBO_DUZELTME_USER_ACT, $ref]);
            }
            $son = $this->calistir('yk_satirlar', [$ref]);
            $fark = sebo_yukleme_palet_farklar($y, $this->calistir('yukleme_duzelt_kilitle', [$ref])[0] ?? [], $son);
            $isaret = (int)($this->calistir('yk_palet_isaret', [$ref])[0]['N'] ?? 0);
            $bagli = count(array_unique(array_filter(array_map(static fn(array $s): int => (int)$s['PALETFISI_REF'], $son))));
            if ($isaret !== $bagli) $fark[] = "SEBO palet işaretleri tutmuyor ($isaret / $bagli)";
            if ($fark) throw new SeboHata(SeboHata::SEMA, 'Yazılan değişiklik SEBO\'da farklı okundu (' . implode(', ', $fark) . '); geri alındı.');
            if ($y['eklenen'] && (int)($this->calistir('yk_palet_cift', [$ref, $ref])[0]['N'] ?? 0) !== 0) {
                throw new SeboHata(SeboHata::KILIT, 'Palet fişlerinden biri aynı anda SEBO\'da başka yüklemeye eklendi; geri alındı.', null, true);
            }
        } catch (Throwable $e) {
            throw $this->geriAl($e);
        }
        $this->txBitir($pdo, $ref, $belgeNo);
        return ['ref' => $ref, 'belge_no' => $belgeNo];
    }
}

/**
 * Düzeltilen fişin SEBO satırlarını yeni satırlarla eşler: önce stok + parti, sonra yalnız stok. Eşleşen satır yerinde güncellenir.
 * @param list<array<string,mixed>> $var SEBO satırları @param list<array<string,mixed>> $yeni yük satırları
 * @return array{0:array<int,int>,1:list<int>} [yeni satır sırası → SEBO satır REF, silinecek REF'ler]
 */
function sebo_stok_fis_satir_esle(array $var, array $yeni): array
{
    $es = [];
    foreach ([true, false] as $partiyle) {
        foreach ($yeni as $i => $y) {
            if (isset($es[$i])) continue;
            foreach ($var as $j => $v) {
                if ((int)$v['STOK_REF'] !== $y['stok_ref'] || ($partiyle && trim((string)($v['PARTI_NO'] ?? '')) !== $y['parti_no'])) continue;
                $es[$i] = (int)$v['REF'];
                unset($var[$j]);
                break;
            }
        }
    }
    return [$es, array_values(array_map(static fn(array $v): int => (int)$v['REF'], $var))];
}

/**
 * Stok giriş fişi yazıcısı (STOKGIRISFISI + STOKGIRISFISIDETAY). Tek fiş = tek transaction.
 * Yeni fiş: belge no (SEBO sayacı) → REF ayır → $rezerv → başlık → satırlar → belge no tekil mi → tekrar oku → commit.
 * İptal: fişi KİLİTLE + oku → yok / zaten iptal / faturalanmış / bizim gördüğümüzden farklıysa kalıcı hata → $rezerv → USER_ACT = İptal → tekrar oku → commit.
 * Düzeltme: aynı kilit ve denetimler (karşılaştırma yükteki `eski` ile alan alan) → $rezerv → satırlar → başlık → tekrar oku → commit.
 */
final class SeboStokGirisYazici extends SeboYaziciTaban
{
    /** @return array{ref:int,belge_no:int} */
    public function yaz(array $yuk, callable $rezerv): array
    {
        $y = sebo_stok_giris_yuk_dogrula($yuk);
        $pdo = $this->txBaslat();
        try {
            $this->sayacDenetle(['sayac_sg', 'sayac_sg_dty', 'sayac_gunce', 'sayac_cari_hareket']);
            [$ref, $belgeNo] = match ($y['islem']) { 'iptal' => $this->iptal($y, $rezerv), 'duzelt' => $this->duzelt($y, $rezerv), default => $this->ekle($y, $rezerv) };
            $fark = sebo_stok_giris_farklar($y, $this->calistir('sg_kilitle', [$ref])[0] ?? [], $this->calistir('sg_satirlar', [$ref]));
            if ($fark) throw new SeboHata(SeboHata::SEMA, 'Yazılan stok giriş fişi SEBO\'da farklı okundu (' . implode(', ', $fark) . '); geri alındı.');
        } catch (Throwable $e) {
            throw $this->geriAl($e);
        }
        $this->txBitir($pdo, $ref, $belgeNo);
        return ['ref' => $ref, 'belge_no' => $belgeNo];
    }

    /** @return array{0:int,1:int} [REF, belge no] */
    private function ekle(array $y, callable $rezerv): array
    {
        $f = $y['fis'];
        $tum = $y['belge_kapsam'] === 'tum';
        $max = $tum ? $this->calistir('sg_belge_max_tum') : $this->calistir('sg_belge_max_sube', [$f['sube_ref']]);
        $belgeNo = $this->belgeNoAl('STOK_GIRIS_FISI_NO', $f['sube_ref'], (int)($max[0]['M'] ?? 0));
        $ref = (int)($this->calistir('sg_ref_ayir')[0]['R'] ?? 0);
        if ($ref <= 0) throw new SeboHata(SeboHata::SEMA, 'GEN_STOKGIRISFISI üreteci REF vermedi.');
        $rezerv($ref, $belgeNo);
        $this->calistir('sg_baslik_ekle', [$ref, $belgeNo, $f['tarih'], $f['tarih'], $f['tarih'], $f['cari_ref'], $f['depo_ref'], $f['sube_ref'], $f['irsaliye_no'], $f['aciklama'],
            $f['burut_toplam'], $f['indirim_toplami'], $f['ara_toplam'], $f['ara_toplam'], $f['kdv_toplami'], $f['fatura_toplami'], $f['fatura_toplami'], $f['fatura_toplami'], $y['user_name'], $y['user_act']]);
        foreach ($y['satirlar'] as $s) {
            $this->calistir('sg_satir_ekle', [$ref, $s['satir_no'], $s['stok_ref'], $s['birim_ref'], $s['miktar'], $s['fiyat'], $s['fiyat'], $s['indirim_orani1'], $s['indirim_tutari1'],
                $s['kdv_orani'], $s['kdv_tutari'], $s['burut_tutar'], $s['net_tutar'], $s['parti_no'], $s['aciklama']]);
        }
        $say = $tum ? $this->calistir('sg_belge_say_tum', [$belgeNo]) : $this->calistir('sg_belge_say_sube', [$belgeNo, $f['sube_ref']]);
        if ((int)($say[0]['N'] ?? 0) !== 1) throw new SeboHata(SeboHata::KILIT, 'Belge no ' . $belgeNo . ' aynı anda SEBO\'da da kullanıldı; geri alındı, yeniden denenecek.', null, true);
        return [$ref, $belgeNo];
    }

    /** @return array{0:int,1:int} */
    private function iptal(array $y, callable $rezerv): array
    {
        $ref = $y['hedef_ref'];
        $b = $this->kilitle($ref, 'iptal edilemez');
        if ((int)$b['CARI_REF'] !== $y['cari_ref'] || abs((float)$b['FATURA_TOPLAMI'] - (float)$y['fatura_toplami']) > 0.00005 || count($this->calistir('sg_satirlar', [$ref])) !== $y['satir_say']) {
            throw new InvalidArgumentException('Fiş bu arada SEBO\'da değişti; güncel hâli gelince yeniden deneyin.');
        }
        $rezerv($ref, (int)$b['BELGE_NO']);
        $this->calistir('sg_iptal', [$y['user_name'], 'İptal', $ref]);
        return [$ref, (int)$b['BELGE_NO']];
    }

    /** Kilitli başlık. @return array<string,mixed> */
    private function kilitle(int $ref, string $faturali): array
    {
        $b = $this->calistir('sg_kilitle', [$ref])[0] ?? null;
        if ($b === null) throw new InvalidArgumentException('Stok giriş fişi SEBO\'da bulunamadı (silinmiş).');
        if (trim((string)($b['USER_ACT'] ?? '')) === 'İptal') throw new InvalidArgumentException('Stok giriş fişi SEBO\'da zaten iptal.');
        if ((int)($b['FTR_REF'] ?? 0) > 0 || (int)($b['E_FATURA_REF'] ?? 0) > 0) throw new InvalidArgumentException("Fiş SEBO'da faturaya dönüştürülmüş; $faturali.");
        return $b;
    }

    /** @return array{0:int,1:int} */
    private function duzelt(array $y, callable $rezerv): array
    {
        $ref = $y['hedef_ref']; $f = $y['fis'];
        $b = $this->kilitle($ref, 'düzeltilemez');
        $var = $this->calistir('sg_satirlar', [$ref]);
        if (sebo_stok_giris_farklar(['islem' => 'duzelt'] + $y['eski'], $b, $var)) throw new InvalidArgumentException('Fiş bu arada SEBO\'da değişti; SEBO\'daki hâli geçerli.');
        $rezerv($ref, (int)$b['BELGE_NO']);
        [$es, $sil] = sebo_stok_fis_satir_esle($var, $y['satirlar']);
        foreach ($sil as $r) $this->calistir('sg_satir_sil', [$r, $ref]);
        foreach ($y['satirlar'] as $i => $s) {
            $d = [$s['satir_no'], $s['stok_ref'], $s['birim_ref'], $s['miktar'], $s['fiyat'], $s['fiyat'], $s['indirim_orani1'], $s['indirim_tutari1'],
                $s['kdv_orani'], $s['kdv_tutari'], $s['burut_tutar'], $s['net_tutar'], $s['parti_no'], $s['aciklama']];
            isset($es[$i]) ? $this->calistir('sg_satir_guncelle', [...$d, $es[$i], $ref]) : $this->calistir('sg_satir_ekle', [$ref, ...$d]);
        }
        $this->calistir('sg_guncelle', [$f['tarih'], $f['tarih'], $f['tarih'], $f['cari_ref'], $f['depo_ref'], $f['irsaliye_no'], $f['aciklama'], $f['burut_toplam'], $f['indirim_toplami'], $f['ara_toplam'],
            $f['ara_toplam'], $f['kdv_toplami'], $f['fatura_toplami'], $f['fatura_toplami'], $f['fatura_toplami'], $y['user_name'], SEBO_DUZELTME_USER_ACT, $ref]);
        return [$ref, (int)$b['BELGE_NO']];
    }
}

/** Alış / satış faturası yazıcılarının ortağı: yük ve sıra stok giriş fişiyle aynıdır (sebo_stok_giris_yuk_dogrula). */
abstract class SeboBelgeFaturaYazici extends SeboYaziciTaban
{
    /** @return array{ref:int,belge_no:int} */
    public function yaz(array $yuk, callable $rezerv): array
    {
        $y = sebo_stok_giris_yuk_dogrula($yuk);
        $on = static::ON;
        $pdo = $this->txBaslat();
        try {
            $this->sayacDenetle(["sayac_$on", "sayac_{$on}_dty", 'sayac_gunce', 'sayac_cari_hareket']);
            [$ref, $belgeNo] = match ($y['islem']) { 'iptal' => $this->iptal($y, $rezerv), 'duzelt' => $this->duzelt($y, $rezerv), default => $this->ekle($y, $rezerv) };
            $fark = sebo_stok_giris_farklar($y, $this->calistir(static::ON . '_kilitle', [$ref])[0] ?? [], $this->calistir(static::ON . '_satirlar', [$ref]));
            if ($fark) throw new SeboHata(SeboHata::SEMA, 'Yazılan ' . static::AD . ' SEBO\'da farklı okundu (' . implode(', ', $fark) . '); geri alındı.');
        } catch (Throwable $e) {
            throw $this->geriAl($e);
        }
        $this->txBitir($pdo, $ref, $belgeNo);
        return ['ref' => $ref, 'belge_no' => $belgeNo];
    }

    /** @return array{0:int,1:int} [REF, belge no] */
    private function ekle(array $y, callable $rezerv): array
    {
        $f = $y['fis'];
        $tum = $y['belge_kapsam'] === 'tum';
        $max = $tum ? $this->calistir(static::ON . '_belge_max_tum') : $this->calistir(static::ON . '_belge_max_sube', [$f['sube_ref']]);
        $belgeNo = $this->belgeNoAl(static::SAYAC, $f['sube_ref'], (int)($max[0]['M'] ?? 0));
        $ref = (int)($this->calistir(static::ON . '_ref_ayir')[0]['R'] ?? 0);
        if ($ref <= 0) throw new SeboHata(SeboHata::SEMA, 'SEBO üreteci REF vermedi.');
        $rezerv($ref, $belgeNo);
        $this->calistir(static::ON . '_baslik_ekle', [$ref, $belgeNo, $f['tarih'], $f['tarih'], $f['tarih'], $f['cari_ref'], $f['depo_ref'], $f['sube_ref'], $f['irsaliye_no'], $f['aciklama'],
            $f['burut_toplam'], $f['indirim_toplami'], $f['ara_toplam'], $f['ara_toplam'], $f['kdv_toplami'], $f['fatura_toplami'], $f['fatura_toplami'], $f['fatura_toplami'], $y['user_name'], $y['user_act']]);
        foreach ($y['satirlar'] as $s) {
            $this->calistir(static::ON . '_satir_ekle', [$ref, $s['satir_no'], $s['stok_ref'], $s['birim_ref'], $s['miktar'], $s['fiyat'], $s['fiyat'], $s['indirim_orani1'], $s['indirim_tutari1'],
                $s['kdv_orani'], $s['kdv_tutari'], $s['burut_tutar'], $s['net_tutar'], $s['parti_no'], $s['aciklama']]);
        }
        $say = $tum ? $this->calistir(static::ON . '_belge_say_tum', [$belgeNo]) : $this->calistir(static::ON . '_belge_say_sube', [$belgeNo, $f['sube_ref']]);
        if ((int)($say[0]['N'] ?? 0) !== 1) throw new SeboHata(SeboHata::KILIT, 'Belge no ' . $belgeNo . ' aynı anda SEBO\'da da kullanıldı; geri alındı, yeniden denenecek.', null, true);
        return [$ref, $belgeNo];
    }

    /** @return array{0:int,1:int} */
    private function iptal(array $y, callable $rezerv): array
    {
        $ref = $y['hedef_ref'];
        $b = $this->kilitle($ref, 'iptal edilemez');
        if ((int)$b['CARI_REF'] !== $y['cari_ref'] || abs((float)$b['FATURA_TOPLAMI'] - (float)$y['fatura_toplami']) > 0.00005 || count($this->calistir(static::ON . '_satirlar', [$ref])) !== $y['satir_say']) {
            throw new InvalidArgumentException('Fiş bu arada SEBO\'da değişti; güncel hâli gelince yeniden deneyin.');
        }
        $rezerv($ref, (int)$b['BELGE_NO']);
        $this->calistir(static::ON . '_iptal', [$y['user_name'], 'İptal', $ref]);
        return [$ref, (int)$b['BELGE_NO']];
    }

    /** Kilitli başlık. @return array<string,mixed> */
    private function kilitle(int $ref, string $faturali): array
    {
        $b = $this->calistir(static::ON . '_kilitle', [$ref])[0] ?? null;
        if ($b === null) throw new InvalidArgumentException(ucfirst(static::AD) . ' SEBO\'da bulunamadı (silinmiş).');
        if (trim((string)($b['USER_ACT'] ?? '')) === 'İptal') throw new InvalidArgumentException(ucfirst(static::AD) . ' SEBO\'da zaten iptal.');
        if ((int)($b['FTR_REF'] ?? 0) > 0 || (int)($b['E_FATURA_REF'] ?? 0) > 0) throw new InvalidArgumentException("Fatura SEBO'da e-fatura / bağlı belge durumunda; $faturali.");
        if ((int)($b['FATURA_TIPI'] ?? 1) !== 1 || (int)($b['MH_FIS_REF'] ?? 0) > 0 || (float)($b['ILK_TAHSILAT'] ?? 0) > 0 || (int)($b['IADE'] ?? 0) !== 0) {
            throw new InvalidArgumentException("Fatura SEBO'da e-fatura, iade, peşin tahsilatlı ya da muhasebeleşmiş; $faturali.");
        }
        return $b;
    }

    /** @return array{0:int,1:int} */
    private function duzelt(array $y, callable $rezerv): array
    {
        $ref = $y['hedef_ref']; $f = $y['fis'];
        $b = $this->kilitle($ref, 'düzeltilemez');
        $var = $this->calistir(static::ON . '_satirlar', [$ref]);
        if (sebo_stok_giris_farklar(['islem' => 'duzelt'] + $y['eski'], $b, $var)) throw new InvalidArgumentException('Fiş bu arada SEBO\'da değişti; SEBO\'daki hâli geçerli.');
        $rezerv($ref, (int)$b['BELGE_NO']);
        [$es, $sil] = sebo_stok_fis_satir_esle($var, $y['satirlar']);
        foreach ($sil as $r) $this->calistir(static::ON . '_satir_sil', [$r, $ref]);
        foreach ($y['satirlar'] as $i => $s) {
            $d = [$s['satir_no'], $s['stok_ref'], $s['birim_ref'], $s['miktar'], $s['fiyat'], $s['fiyat'], $s['indirim_orani1'], $s['indirim_tutari1'],
                $s['kdv_orani'], $s['kdv_tutari'], $s['burut_tutar'], $s['net_tutar'], $s['parti_no'], $s['aciklama']];
            isset($es[$i]) ? $this->calistir(static::ON . '_satir_guncelle', [...$d, $es[$i], $ref]) : $this->calistir(static::ON . '_satir_ekle', [$ref, ...$d]);
        }
        $this->calistir(static::ON . '_guncelle', [$f['tarih'], $f['tarih'], $f['tarih'], $f['cari_ref'], $f['depo_ref'], $f['irsaliye_no'], $f['aciklama'], $f['burut_toplam'], $f['indirim_toplami'], $f['ara_toplam'],
            $f['ara_toplam'], $f['kdv_toplami'], $f['fatura_toplami'], $f['fatura_toplami'], $f['fatura_toplami'], $y['user_name'], SEBO_DUZELTME_USER_ACT, $ref]);
        return [$ref, (int)$b['BELGE_NO']];
    }
}

final class SeboAlisYazici extends SeboBelgeFaturaYazici
{
    protected const ON = 'af';
    protected const AD = 'alış faturası';
    protected const SAYAC = 'ALIS_FATURASI_NO';
}

final class SeboSatisYazici extends SeboBelgeFaturaYazici
{
    protected const ON = 'sf';
    protected const AD = 'satış faturası';
    protected const SAYAC = 'SATIS_FATURASI_NO';
}

/**
 * Transfer fişi yazıcısı (TRANSFERFISI + TRANSFERFISIDETAY). Sıra ve kilitler SeboStokGirisYazici ile aynıdır; cari / kasa etkisi yoktur.
 */
final class SeboTransferYazici extends SeboYaziciTaban
{
    /** @return array{ref:int,belge_no:int} */
    public function yaz(array $yuk, callable $rezerv): array
    {
        $y = sebo_transfer_yuk_dogrula($yuk);
        $pdo = $this->txBaslat();
        try {
            $this->sayacDenetle(['sayac_tr', 'sayac_tr_dty', 'sayac_gunce']);
            [$ref, $belgeNo] = match ($y['islem']) { 'iptal' => $this->iptal($y, $rezerv), 'duzelt' => $this->duzelt($y, $rezerv), default => $this->ekle($y, $rezerv) };
            $fark = sebo_transfer_farklar($y, $this->calistir('tr_kilitle', [$ref])[0] ?? [], $this->calistir('tr_satirlar', [$ref]));
            if ($fark) throw new SeboHata(SeboHata::SEMA, 'Yazılan transfer fişi SEBO\'da farklı okundu (' . implode(', ', $fark) . '); geri alındı.');
        } catch (Throwable $e) {
            throw $this->geriAl($e);
        }
        $this->txBitir($pdo, $ref, $belgeNo);
        return ['ref' => $ref, 'belge_no' => $belgeNo];
    }

    /** @return array{0:int,1:int} [REF, belge no] */
    private function ekle(array $y, callable $rezerv): array
    {
        $f = $y['fis'];
        $tum = $y['belge_kapsam'] === 'tum';
        $max = $tum ? $this->calistir('tr_belge_max_tum') : $this->calistir('tr_belge_max_sube', [$f['sube_ref']]);
        $belgeNo = $this->belgeNoAl('TRANSFER_FISI_NO', $f['sube_ref'], (int)($max[0]['M'] ?? 0));
        $ref = (int)($this->calistir('tr_ref_ayir')[0]['R'] ?? 0);
        if ($ref <= 0) throw new SeboHata(SeboHata::SEMA, 'GEN_TRANSFERFISI üreteci REF vermedi.');
        $rezerv($ref, $belgeNo);
        $this->calistir('tr_baslik_ekle', [$ref, $belgeNo, $f['tarih'], $f['gonderen_sube_ref'], $f['gonderen_depo_ref'], $f['alan_sube_ref'], $f['alan_depo_ref'], $f['sube_ref'], $f['aciklama'], $y['user_name'], $y['user_act']]);
        foreach ($y['satirlar'] as $s) $this->calistir('tr_satir_ekle', [$ref, $s['satir_no'], $s['stok_ref'], $s['miktar'], $s['parti_no'], $s['aciklama']]);
        $say = $tum ? $this->calistir('tr_belge_say_tum', [$belgeNo]) : $this->calistir('tr_belge_say_sube', [$belgeNo, $f['sube_ref']]);
        if ((int)($say[0]['N'] ?? 0) !== 1) throw new SeboHata(SeboHata::KILIT, 'Belge no ' . $belgeNo . ' aynı anda SEBO\'da da kullanıldı; geri alındı, yeniden denenecek.', null, true);
        return [$ref, $belgeNo];
    }

    /** @return array{0:int,1:int} */
    private function iptal(array $y, callable $rezerv): array
    {
        $ref = $y['hedef_ref'];
        $b = $this->kilitle($ref);
        if ((int)$b['GONDEREN_DEPO_REF'] !== $y['gonderen_depo_ref'] || (int)$b['ALAN_DEPO_REF'] !== $y['alan_depo_ref'] || count($this->calistir('tr_satirlar', [$ref])) !== $y['satir_say']) {
            throw new InvalidArgumentException('Fiş bu arada SEBO\'da değişti; güncel hâli gelince yeniden deneyin.');
        }
        $rezerv($ref, (int)$b['BELGE_NO']);
        $this->calistir('tr_iptal', [$y['user_name'], 'İptal', $ref]);
        return [$ref, (int)$b['BELGE_NO']];
    }

    /** Kilitli başlık. @return array<string,mixed> */
    private function kilitle(int $ref): array
    {
        $b = $this->calistir('tr_kilitle', [$ref])[0] ?? null;
        if ($b === null) throw new InvalidArgumentException('Transfer fişi SEBO\'da bulunamadı (silinmiş).');
        if (trim((string)($b['USER_ACT'] ?? '')) === 'İptal') throw new InvalidArgumentException('Transfer fişi SEBO\'da zaten iptal.');
        return $b;
    }

    /** @return array{0:int,1:int} */
    private function duzelt(array $y, callable $rezerv): array
    {
        $ref = $y['hedef_ref']; $f = $y['fis'];
        $b = $this->kilitle($ref);
        $var = $this->calistir('tr_satirlar', [$ref]);
        if (sebo_transfer_farklar(['islem' => 'duzelt'] + $y['eski'], $b, $var)) throw new InvalidArgumentException('Fiş bu arada SEBO\'da değişti; SEBO\'daki hâli geçerli.');
        $rezerv($ref, (int)$b['BELGE_NO']);
        [$es, $sil] = sebo_stok_fis_satir_esle($var, $y['satirlar']);
        foreach ($sil as $r) $this->calistir('tr_satir_sil', [$r, $ref]);
        foreach ($y['satirlar'] as $i => $s) {
            if (isset($es[$i])) $this->calistir('tr_satir_guncelle', [$s['satir_no'], $s['stok_ref'], $s['miktar'], $s['miktar'], $s['parti_no'], $s['aciklama'], $es[$i], $ref]);
            else $this->calistir('tr_satir_ekle', [$ref, $s['satir_no'], $s['stok_ref'], $s['miktar'], $s['parti_no'], $s['aciklama']]);
        }
        $this->calistir('tr_guncelle', [$f['tarih'], $f['gonderen_sube_ref'], $f['gonderen_depo_ref'], $f['alan_sube_ref'], $f['alan_depo_ref'], $f['aciklama'], $y['user_name'], SEBO_DUZELTME_USER_ACT, $ref]);
        return [$ref, (int)$b['BELGE_NO']];
    }
}

/**
 * Kasa fişi yazıcısı (KASAHAREKET): yeni tahsil / tediye / virman fişi, düzeltme (aynı satır), iptal ve ikinci Sil (ajan 1.36.0). Virmanın karşı satırını SEBO tetikleyicisi yazar ve siler. Sıra ve kilitler SeboStokGirisYazici ile aynıdır.
 */
final class SeboKasaYazici extends SeboYaziciTaban
{
    /** @return array{ref:int,belge_no:int} */
    public function yaz(array $yuk, callable $rezerv): array
    {
        $y = sebo_kasa_yuk_dogrula($yuk);
        $pdo = $this->txBaslat();
        try {
            $this->sayacDenetle(['sayac_kasa', 'sayac_cari_hareket', 'sayac_gunce']);
            [$ref, $belgeNo] = match ($y['islem']) { 'sil' => $this->sil($y, $rezerv), 'iptal' => $this->iptal($y, $rezerv), 'duzelt' => $this->duzelt($y, $rezerv), default => $this->ekle($y, $rezerv) };
            $fark = sebo_kasa_farklar($y, $this->calistir('kf_kilitle', [$ref])[0] ?? []);
            if (!$fark) $fark = $this->esFarki($ref, $y);
            if ($fark) throw new SeboHata(SeboHata::SEMA, 'Yazılan kasa fişi SEBO\'da farklı okundu (' . implode(', ', $fark) . '); geri alındı.');
        } catch (Throwable $e) {
            throw $this->geriAl($e);
        }
        $this->txBitir($pdo, $ref, $belgeNo);
        return ['ref' => $ref, 'belge_no' => $belgeNo];
    }

    /** @return array{0:int,1:int} [REF, belge no] */
    private function ekle(array $y, callable $rezerv): array
    {
        $f = $y['fis'];
        $virman = $f['virman_kasa_ref'] > 0;
        $belgeNo = $this->belgeNoAl($virman ? 'KASA_VIRMAN_NO' : ((float)$f['giren'] > 0 ? 'KASA_TAHSIL_NO' : 'KASA_TEDIYE_NO'), $f['sube_ref'], 0);
        $ref = (int)($this->calistir('kf_ref_ayir')[0]['R'] ?? 0);
        if ($ref <= 0) throw new SeboHata(SeboHata::SEMA, 'GEN_KASAHAREKET üreteci REF vermedi.');
        $rezerv($ref, $belgeNo);
        $tip = $virman ? 'KV' : 'KF';
        $belgeRef = !$virman && !empty($f['belge_ref']) ? (int)$f['belge_ref'] : $ref;
        $this->calistir('kf_ekle', [$ref, $f['tarih'], $belgeNo, $tip, $belgeRef, $f['cari_ref'], $f['giren'], $f['cikan'], $f['ozel_kodu'], $f['kasa_ref'], $f['virman_kasa_ref'], $f['hareket_tipi_ref'], $f['sube_ref'], $f['aciklama'], $f['aciklama2'], $tip, $y['user_name'], $y['user_act']]);
        return [$ref, $belgeNo];
    }

    /** Aynı fiş güncellenir (belge no ve şube değişmez). @return array{0:int,1:int} */
    private function duzelt(array $y, callable $rezerv): array
    {
        $ref = $y['hedef_ref'];
        $f = $y['fis'];
        $b = $this->degisebilir($ref);
        if (sebo_kasa_farklar(['islem' => 'duzelt'] + $y['eski'], $b)) throw new InvalidArgumentException('Fiş bu arada SEBO\'da değişti; SEBO\'daki hâli geçerli.');
        if ((trim((string)$b['BELGE_TIPI']) === 'KV') !== ($f['virman_kasa_ref'] > 0)) throw new InvalidArgumentException('Kasa fişi virmana, virman fişe çevrilemez.');
        $rezerv($ref, (int)$b['BELGE_NO']);
        $this->calistir('kf_guncelle', [$f['tarih'], $f['cari_ref'], $f['giren'], $f['cikan'], $f['ozel_kodu'], $f['kasa_ref'], $f['virman_kasa_ref'], $f['hareket_tipi_ref'], $f['aciklama'], $f['aciklama2'], $y['user_name'], 'Değişti', $ref]);
        return [$ref, (int)$b['BELGE_NO']];
    }

    /** Fiş var, iptal değil, başka belgeye bağlı değil, muhasebeleşmemiş (virmanda yalnız kaynak satır). @return array<string,mixed> kilitli satır */
    private function degisebilir(int $ref): array
    {
        $b = $this->calistir('kf_kilitle', [$ref])[0] ?? null;
        if ($b === null) throw new InvalidArgumentException('Kasa fişi SEBO\'da bulunamadı (silinmiş).');
        if (trim((string)($b['USER_ACT'] ?? '')) === 'İptal') throw new InvalidArgumentException('Kasa fişi SEBO\'da zaten iptal.');
        $tip = trim((string)$b['BELGE_TIPI']);
        if (!in_array($tip, ['KF', 'KV'], true) || !in_array(trim((string)($b['ILGI_BT'] ?? '')), ['', $tip], true)) throw new InvalidArgumentException('Fiş SEBO\'da başka bir belgeye bağlı; oradan değiştirilmeli.');
        if ($tip === 'KV' && ((float)$b['CIKAN'] <= 0 || (int)($b['ETKISIZ'] ?? 0) !== 0)) throw new InvalidArgumentException('Virmanın karşı satırı değiştirilemez.');
        if ((int)($b['MH_FIS_REF'] ?? 0) > 0) throw new InvalidArgumentException('Fiş SEBO\'da muhasebeleştirilmiş; değiştirilemez.');
        return $b;
    }

    /** Virmanın karşı satırı tetikleyiciyle tam bir tane (iptal / silmede hiç) olmalı. @return list<string> */
    private function esFarki(int $ref, array $y): array
    {
        if ($y['islem'] === 'sil') return $this->calistir('kf_es', [$ref]) ? ['virmanın karşı satırı kaldı'] : [];
        $b = $this->calistir('kf_kilitle', [$ref])[0] ?? [];
        if (trim((string)($b['BELGE_TIPI'] ?? '')) !== 'KV') return [];
        $es = $this->calistir('kf_es', [$ref]);
        if ($y['islem'] === 'iptal') return $es ? ['virmanın karşı satırı kaldı'] : [];
        if (count($es) !== 1) return ['virmanın karşı satırı'];
        return (int)$es[0]['KASA_REF'] === $y['fis']['virman_kasa_ref'] && abs((float)$es[0]['GIREN'] - (float)$y['fis']['cikan']) < 0.00005 ? [] : ['virmanın karşı satırı'];
    }

    /** @return array{0:int,1:int} */
    private function iptal(array $y, callable $rezerv): array
    {
        $ref = $y['hedef_ref'];
        $b = $this->degisebilir($ref);
        if ((int)$b['CARI_REF'] !== $y['cari_ref'] || (int)($b['VIRMAN_KASA_REF'] ?? 0) !== $y['virman_kasa_ref']
            || abs((float)$b['GIREN'] - (float)$y['giren']) >= 0.00005 || abs((float)$b['CIKAN'] - (float)$y['cikan']) >= 0.00005) {
            throw new InvalidArgumentException('Fiş bu arada SEBO\'da değişti; güncel hâli gelince yeniden deneyin.');
        }
        $rezerv($ref, (int)$b['BELGE_NO']);
        $this->calistir('kf_iptal', [$y['user_name'], 'İptal', $ref]);
        return [$ref, (int)$b['BELGE_NO']];
    }

    /**
     * İkinci Sil (ajan 1.36.0): yalnız USER_ACT = 'İptal' olan satır silinir; zaten yoksa hatasız biter.
     * MH_FIS_REF > 0, TERS_REF > 0, başka belgeye bağlı (ILGI_BT farklı) ve virman karşı satırı (ETKISIZ = 1) reddedilir.
     * @return array{0:int,1:int}
     */
    private function sil(array $y, callable $rezerv): array
    {
        $ref = $y['hedef_ref'];
        $b = $this->calistir('kf_kilitle', [$ref])[0] ?? null;
        if ($b === null) {
            $rezerv($ref, $y['belge_no']);
            return [$ref, $y['belge_no']];
        }
        if (trim((string)($b['USER_ACT'] ?? '')) !== 'İptal') throw new InvalidArgumentException('Kasa fişi SEBO\'da iptal edilmemiş; önce iptal edilmeli.');
        if ((int)($b['MH_FIS_REF'] ?? 0) > 0) throw new InvalidArgumentException('Fiş SEBO\'da muhasebeleştirilmiş; silinemez.');
        if ((int)($b['TERS_REF'] ?? 0) > 0) throw new InvalidArgumentException('Fişin SEBO\'da ters kaydı var; silinemez.');
        $tip = trim((string)($b['BELGE_TIPI'] ?? ''));
        if (!in_array($tip, ['KF', 'KV'], true) || !in_array(trim((string)($b['ILGI_BT'] ?? '')), ['', $tip], true)) {
            throw new InvalidArgumentException('Fiş SEBO\'da başka bir belgeye bağlı; oradan silinmeli.');
        }
        if ((int)($b['ETKISIZ'] ?? 0) !== 0 || ($tip === 'KV' && (float)$b['CIKAN'] <= 0)) {
            throw new InvalidArgumentException('Virmanın karşı satırı doğrudan silinemez.');
        }
        $belgeNo = (int)$b['BELGE_NO'];
        $rezerv($ref, $belgeNo);
        $this->calistir('kf_sil', [$ref]);
        return [$ref, $belgeNo];
    }
}

/** Cari kartının dövizi fişin dövizi olmalı: SEBO ekranı da fişi kartın döviziyle açar; farklıysa GIREN / CIKAN kurla hesaplanırdı. */
trait SeboCariDovizDenetimi
{
    private function dovizDenetle(int $cariRef, int $dovRef): void
    {
        $r = $this->calistir('cf_cari_dov', [$cariRef])[0] ?? null;
        if ($r === null) throw new InvalidArgumentException('Cari kart SEBO\'da bulunamadı (silinmiş).');
        if ((int)$r['DOVIZ_REF'] !== $dovRef) throw new InvalidArgumentException('Fişin para birimi SEBO\'daki cari kartın dövizinden farklı; bu fiş SEBO\'ya yazılamaz.');
    }

    private function iptalDenetle(?array $b, string $ad): array
    {
        if ($b === null) throw new InvalidArgumentException("$ad SEBO'da bulunamadı (silinmiş).");
        if (trim((string)($b['USER_ACT'] ?? '')) === 'İptal') throw new InvalidArgumentException("$ad SEBO'da zaten iptal.");
        if ((int)($b['MH_FIS_REF'] ?? 0) > 0) throw new InvalidArgumentException("$ad SEBO'da muhasebeleştirilmiş; iptal edilemez.");
        return $b;
    }
}

/**
 * Dövizli cari fişi yazıcısı (DOVIZLIFISHAREKET; ajan 1.24.0): yeni fiş ve iptal. Tek fiş = tek tx; CARIHAREKET'i SEBO tetikleyicisi yazar.
 * Numara DOVIZLI_FIS_NO şube sayacından gelir (en büyük numaraya bakılmaz).
 */
final class SeboDovizliYazici extends SeboYaziciTaban
{
    use SeboCariDovizDenetimi;

    /** @return array{ref:int,belge_no:int} */
    public function yaz(array $yuk, callable $rezerv): array
    {
        $y = sebo_dovizli_yuk_dogrula($yuk);
        $pdo = $this->txBaslat();
        try {
            $this->sayacDenetle(['sayac_dovizli', 'sayac_cari_hareket', 'sayac_gunce']);
            [$ref, $belgeNo] = $y['islem'] === 'iptal' ? $this->iptal($y, $rezerv) : $this->ekle($y, $rezerv);
            $fark = sebo_dovizli_farklar($y, $this->calistir('dc_kilitle', [$ref])[0] ?? []);
            if ($fark) throw new SeboHata(SeboHata::SEMA, 'Yazılan dövizli cari fişi SEBO\'da farklı okundu (' . implode(', ', $fark) . '); geri alındı.');
        } catch (Throwable $e) {
            throw $this->geriAl($e);
        }
        $this->txBitir($pdo, $ref, $belgeNo);
        return ['ref' => $ref, 'belge_no' => $belgeNo];
    }

    /** @return array{0:int,1:int} [REF, belge no] */
    private function ekle(array $y, callable $rezerv): array
    {
        $f = $y['fis'];
        $this->dovizDenetle($f['cari_ref'], $f['dov_ref']);
        $belgeNo = $this->belgeNoAl('DOVIZLI_FIS_NO', $f['sube_ref'], 0);
        $ref = (int)($this->calistir('dc_ref_ayir')[0]['R'] ?? 0);
        if ($ref <= 0) throw new SeboHata(SeboHata::SEMA, 'GEN_DOVIZLIFISHAREKET üreteci REF vermedi.');
        $rezerv($ref, $belgeNo);
        $this->calistir('dc_ekle', [$ref, $f['tarih'], $belgeNo, $ref, $f['cari_ref'], $f['dov_giren'], $f['dov_cikan'], $f['tanim_ref'], $f['sube_ref'], $f['aciklama'], $f['aciklama2'],
            $y['user_name'], $y['user_act'], $f['dov_ref'], $f['dov_giren'], $f['dov_cikan']]);
        return [$ref, $belgeNo];
    }

    /** @return array{0:int,1:int} */
    private function iptal(array $y, callable $rezerv): array
    {
        $ref = $y['hedef_ref'];
        $b = $this->iptalDenetle($this->calistir('dc_kilitle', [$ref])[0] ?? null, 'Dövizli cari fişi');
        if ((int)$b['CARI_REF'] !== $y['cari_ref'] || (int)$b['DOV_REF'] !== $y['dov_ref'] || abs((float)$b['DOV_GIREN'] - (float)$y['dov_giren']) >= 0.00005 || abs((float)$b['DOV_CIKAN'] - (float)$y['dov_cikan']) >= 0.00005) {
            throw new InvalidArgumentException('Fiş bu arada SEBO\'da değişti; güncel hâli gelince yeniden deneyin.');
        }
        $rezerv($ref, (int)$b['BELGE_NO']);
        $this->calistir('dc_iptal', [$y['user_name'], 'İptal', $ref]);
        return [$ref, (int)$b['BELGE_NO']];
    }
}

/**
 * Cari dekontu yazıcısı (CARIDEKONT + CARIDEKONTDETAY; ajan 1.24.0): yeni dekont (virman = iki satır) ve iptal.
 * CARIHAREKET'i satır tetikleyicileri yazar; iptalde satırları SEBO tetikleyicisi siler. Numara CARI_FIS_NO şube sayacındandır.
 */
final class SeboCariDekontYazici extends SeboYaziciTaban
{
    use SeboCariDovizDenetimi;

    /** @return array{ref:int,belge_no:int} */
    public function yaz(array $yuk, callable $rezerv): array
    {
        $y = sebo_dekont_yuk_dogrula($yuk);
        $pdo = $this->txBaslat();
        try {
            $this->sayacDenetle(['sayac_cd', 'sayac_cd_dty', 'sayac_cari_hareket', 'sayac_gunce']);
            [$ref, $belgeNo] = $y['islem'] === 'iptal' ? $this->iptal($y, $rezerv) : $this->ekle($y, $rezerv);
            $fark = sebo_dekont_farklar($y, $this->calistir('cd_kilitle', [$ref])[0] ?? [], $this->calistir('cd_satirlar', [$ref]));
            if ($fark) throw new SeboHata(SeboHata::SEMA, 'Yazılan cari dekontu SEBO\'da farklı okundu (' . implode(', ', $fark) . '); geri alındı.');
        } catch (Throwable $e) {
            throw $this->geriAl($e);
        }
        $this->txBitir($pdo, $ref, $belgeNo);
        return ['ref' => $ref, 'belge_no' => $belgeNo];
    }

    /** @return array{0:int,1:int} */
    private function ekle(array $y, callable $rezerv): array
    {
        $f = $y['fis'];
        foreach ($y['satirlar'] as $s) $this->dovizDenetle($s['cari_ref'], $f['dov_ref']);
        $belgeNo = $this->belgeNoAl('CARI_FIS_NO', $f['sube_ref'], 0);
        $ref = (int)($this->calistir('cd_ref_ayir')[0]['R'] ?? 0);
        if ($ref <= 0) throw new SeboHata(SeboHata::SEMA, 'GEN_CARIDEKONT üreteci REF vermedi.');
        $rezerv($ref, $belgeNo);
        $this->calistir('cd_ekle', [$ref, $f['tarih'], $belgeNo, $f['aciklama'], $f['borc'], $f['alacak'], $f['sube_ref'], $y['user_name'], $y['user_act']]);
        foreach ($y['satirlar'] as $s) {
            $sref = (int)($this->calistir('cd_satir_ref_ayir')[0]['R'] ?? 0);
            if ($sref <= 0) throw new SeboHata(SeboHata::SEMA, 'GEN_CARIDEKONTDETAY üreteci REF vermedi.');
            $this->calistir('cd_satir_ekle', [$sref, $ref, $f['tarih'], $s['cari_ref'], $s['evrak_no'], $f['tarih'], $s['borc'], $s['alacak'], $f['sube_ref'], $s['aciklama'], $ref, $s['satir_no']]);
        }
        return [$ref, $belgeNo];
    }

    /** @return array{0:int,1:int} */
    private function iptal(array $y, callable $rezerv): array
    {
        $ref = $y['hedef_ref'];
        $b = $this->iptalDenetle($this->calistir('cd_kilitle', [$ref])[0] ?? null, 'Cari dekontu');
        if ((int)($b['TERS_REF'] ?? 0) > 0) throw new InvalidArgumentException('Cari dekontu SEBO\'da başka bir belgeye bağlı; oradan iptal edilmeli.');
        if (abs((float)$b['BORC'] - (float)$y['borc']) >= 0.005 || abs((float)$b['ALACAK'] - (float)$y['alacak']) >= 0.005 || count($this->calistir('cd_satirlar', [$ref])) !== $y['satir_say']) {
            throw new InvalidArgumentException('Fiş bu arada SEBO\'da değişti; güncel hâli gelince yeniden deneyin.');
        }
        $rezerv($ref, (int)$b['BELGE_NO']);
        $this->calistir('cd_iptal', [$y['user_name'], 'İptal', $ref]);
        return [$ref, (int)$b['BELGE_NO']];
    }
}

/**
 * Çek dekontu yazıcısı (CEKDEKONT + CEKDEKONTDETAY; ajan 1.25.0): yeni çek, ciro ve iptal. Tek işlem = tek tx.
 * Numara CEK_FIS_NO şube sayacındandır. Ciro GERİ ALMA yoktur (satır silmek gerekir; SEBO'dan yapılır).
 */
final class SeboCekYazici extends SeboYaziciTaban
{
    use SeboCariDovizDenetimi;

    /** @return array{ref:int,belge_no:int} */
    public function yaz(array $yuk, callable $rezerv): array
    {
        $y = sebo_cek_yuk_dogrula($yuk);
        $pdo = $this->txBaslat();
        try {
            $this->sayacDenetle(['sayac_ck', 'sayac_ck_dty', 'sayac_cari_hareket', 'sayac_gunce']);
            [$ref, $belgeNo] = match ($y['islem']) { 'iptal' => $this->iptal($y, $rezerv), 'ciro' => $this->ciro($y, $rezerv), default => $this->ekle($y, $rezerv) };
            $fark = sebo_cek_farklar($y, $this->calistir('ck_kilitle', [$ref])[0] ?? [], $this->calistir('ck_hareketler', [$ref]));
            if ($fark) throw new SeboHata(SeboHata::SEMA, 'Yazılan çek dekontu SEBO\'da farklı okundu (' . implode(', ', $fark) . '); geri alındı.');
        } catch (Throwable $e) {
            throw $this->geriAl($e);
        }
        $this->txBitir($pdo, $ref, $belgeNo);
        return ['ref' => $ref, 'belge_no' => $belgeNo];
    }

    /** @return array{0:int,1:int} */
    private function ekle(array $y, callable $rezerv): array
    {
        $f = $y['fis'];
        $this->dovizDenetle($f['cari_ref'], 1);
        $belgeNo = $this->belgeNoAl('CEK_FIS_NO', $f['sube_ref'], 0);
        $ref = (int)($this->calistir('ck_ref_ayir')[0]['R'] ?? 0);
        if ($ref <= 0) throw new SeboHata(SeboHata::SEMA, 'GEN_CEKDEKONT üreteci REF vermedi.');
        $rezerv($ref, $belgeNo);
        $this->calistir('ck_ekle', [$ref, $f['tarih'], $belgeNo, $f['cari_ref'], $f['giren'], $f['cikan'], $f['vade'], $f['evrak_no'], $f['sube_ref'], $f['aciklama'], $y['user_name'], $y['user_act']]);
        return [$ref, $belgeNo];
    }

    /** @return array{0:int,1:int} */
    private function ciro(array $y, callable $rezerv): array
    {
        $ref = $y['hedef_ref'];
        $b = $this->iptalDenetle($this->calistir('ck_kilitle', [$ref])[0] ?? null, 'Çek dekontu');
        if (abs((float)$b['GIREN'] - (float)$y['giren']) >= 0.00005 || (float)$b['GIREN'] <= 0) throw new InvalidArgumentException('Çek bu arada SEBO\'da değişti; güncel hâli gelince yeniden deneyin.');
        foreach ($this->calistir('ck_hareketler', [$ref]) as $h) {
            if ((int)$h['ILKDEKONT'] !== 1) throw new InvalidArgumentException('Çekte SEBO\'da zaten bir hareket var; ciro yazılmadı.');
        }
        $this->dovizDenetle($y['cari_ref'], 1);
        $rezerv($ref, (int)$b['BELGE_NO']);
        $this->calistir('ck_ciro_ekle', [$ref, $y['tarih'], $y['cari_ref'], $y['sube_ref'], $y['user_name'], $y['user_act']]);
        return [$ref, (int)$b['BELGE_NO']];
    }

    /** @return array{0:int,1:int} */
    private function iptal(array $y, callable $rezerv): array
    {
        $ref = $y['hedef_ref'];
        $b = $this->iptalDenetle($this->calistir('ck_kilitle', [$ref])[0] ?? null, 'Çek dekontu');
        foreach ($this->calistir('ck_hareketler', [$ref]) as $h) {
            if ((int)$h['ILKDEKONT'] !== 1) throw new InvalidArgumentException('Çekte SEBO\'da başka hareket var; önce SEBO\'da geri alın.');
            if ((int)($h['MH_FIS_REF'] ?? 0) > 0) throw new InvalidArgumentException('Çek SEBO\'da muhasebeleştirilmiş; iptal edilemez.');
        }
        if ((int)$b['CARI_REF'] !== $y['cari_ref'] || abs((float)$b['GIREN'] - (float)$y['giren']) >= 0.00005 || abs((float)$b['CIKAN'] - (float)$y['cikan']) >= 0.00005) {
            throw new InvalidArgumentException('Çek bu arada SEBO\'da değişti; güncel hâli gelince yeniden deneyin.');
        }
        $rezerv($ref, (int)$b['BELGE_NO']);
        $this->calistir('ck_iptal', [$y['user_name'], 'İptal', $ref]);
        return [$ref, (int)$b['BELGE_NO']];
    }
}

/**
 * Kart yazıcısı: CARIKART · STOKKART · AMBALAJTANIM · PALETTANIM — yeni kart (islem 'ekle') ya da var olan kartın düzeltilmesi. Tek kart = tek tx.
 * Düzeltme: kartı KİLİTLE + oku → yoksa ya da değişen alanın eski değeri artık farklıysa kalıcı hata → $rezerv → UPDATE → tekrar oku → commit.
 * Yeni kart: aynı ad / aynı vergi no varsa kalıcı hata → kod SEBO'nun sayacından (sayaç ilerletilir) → REF ayır → $rezerv → INSERT → tekrar oku → commit.
 * Dönen belge_no kartın REF'idir (kartların belge numarası yoktur).
 */
final class SeboKartYazici extends SeboYaziciTaban
{
    private readonly string $tur;

    /** @param array<string,string> $ayar */
    public function __construct(#[\SensitiveParameter] array $ayar, private readonly string $modul)
    {
        $this->tur = sebo_kart_modul_tur($modul) ?? throw new SeboHata(SeboHata::BEKCI, 'Bilinmeyen kart türü: ' . $modul);
        parent::__construct($ayar);
    }

    /** @return array{ref:int,belge_no:int} */
    public function yaz(array $yuk, callable $rezerv): array
    {
        $y = sebo_duzeltme_yuk_dogrula($this->modul, $yuk);
        $ekle = ($y['islem'] ?? '') === 'ekle';
        $ref = $ekle ? 0 : $y['hedef_ref'];
        $yeni = array_map(static fn(array $v): string|int => $v['yeni'], $y['degisen']);
        $pdo = $this->txBaslat();
        try {
            $r = null;
            if (!$ekle) {
                $r = $this->calistir("kart_{$this->tur}_kilitle", [$ref])[0] ?? null;
                if ($r === null) throw new InvalidArgumentException('Kart SEBO\'da bulunamadı (silinmiş).');
                $cakisan = sebo_duzeltme_farklar($this->modul, $y, $r, 'eski');
                if ($cakisan) throw new InvalidArgumentException('Kart bu arada SEBO\'da değişti (' . self::adlar($cakisan) . ').');
            }
            $this->tekrarDenetle($yeni, $ref);
            if ($ekle) {
                $ref = $this->ekle($y, $yeni, $rezerv);
            } else {
                $rezerv($ref, self::no($ref));
                $p = [];
                foreach (SEBO_DUZELTME_TANIM[$this->modul] as $alan => $t) $p[] = $yeni[$alan] ?? ($r[$t[2]] ?? null);
                if ($this->tur === 'cari' || $this->tur === 'stok') array_push($p, $y['user_name'], SEBO_KART_USER_ACT['duzelt']);
                $this->calistir("kart_{$this->tur}_guncelle", [...$p, $ref]);
            }
            $fark = sebo_duzeltme_farklar($this->modul, $y, $this->calistir("kart_{$this->tur}_kilitle", [$ref])[0] ?? [], 'yeni');
            if ($fark) throw new SeboHata(SeboHata::SEMA, 'Yazılan değer SEBO\'da farklı okundu (' . self::adlar($fark) . '); geri alındı.');
        } catch (Throwable $e) {
            throw $this->geriAl($e);
        }
        $this->txBitir($pdo, $ref, self::no($ref));
        return ['ref' => $ref, 'belge_no' => self::no($ref)];
    }

    /** SEBO da aynı ünvan / vergi no ile ikinci kart açtırmaz (CARI_MUKERRER_* ayarları). */
    private function tekrarDenetle(array $yeni, int $haric): void
    {
        $isim = (string)($yeni[$this->tur === 'cari' ? 'unvan' : 'adi'] ?? '');
        if ($isim !== '' && ($k = $this->calistir("kart_{$this->tur}_ayni_isim", [$isim, $haric])[0] ?? null) !== null) {
            throw new InvalidArgumentException('SEBO\'da aynı adlı başka bir kart var (' . trim((string)$k['KODU'] . ' #' . $k['REF']) . ').');
        }
        $no = (string)($yeni['vtck'] ?? '');
        if (!sebo_kart_vtck_ortak($no) && ($k = $this->calistir('kart_cari_ayni_vtck', [$no, $haric])[0] ?? null) !== null) {
            throw new InvalidArgumentException('SEBO\'da aynı vergi no / TCKN ile başka bir kart var (' . trim((string)$k['KODU'] . ' #' . $k['REF']) . ').');
        }
    }

    private function ekle(array $y, array $yeni, callable $rezerv): int
    {
        $this->sayacDenetle(['sayac_kart_' . $this->tur]);
        $bas = [];
        if ($this->tur === 'cari') {
            $kod = $this->cariKod($y['tip']);
        } elseif ($this->tur === 'stok') {
            $no = $this->belgeNoAl('STOK_KAYIT', -1, 0);
            $kod = str_pad((string)$no, 6, '0', STR_PAD_LEFT);
            if ((int)($this->calistir('kart_stok_kod_say', [$kod])[0]['N'] ?? 0) > 0) throw new SeboHata(SeboHata::SEMA, "SEBO'nun sıradaki stok kodu ($kod) zaten kullanılmış. Hiçbir şey yazılmadı.");
        }
        $a = $this->calistir("kart_{$this->tur}_ref_ayir")[0] ?? [];
        $ref = (int)($a['R'] ?? 0);
        if ($ref <= 0) throw new SeboHata(SeboHata::SEMA, 'SEBO yeni kart için REF vermedi.');
        $rezerv($ref, self::no($ref));   // site REF'i kaydeder; atarsa geri alınır (yazılmamış olur)
        if ($this->tur === 'cari') {
            if ((int)($a['SUBE'] ?? 0) <= 0) throw new SeboHata(SeboHata::SEMA, 'SEBO\'da şube bulunamadı.');
            $bas = [$y['tip'], $kod, $ref, (int)$a['SUBE'], $y['tip'] === 2 ? (string)($a['KOMISYON'] ?? '0') : '0'];
        } elseif ($this->tur === 'stok') {
            $bas = [$kod, $no];
        }
        $son = $bas ? [$y['user_name'], SEBO_KART_USER_ACT['ekle']] : [];
        $this->calistir("kart_{$this->tur}_ekle", [$ref, ...$bas, ...array_values($yeni), ...$son]);
        return $ref;
    }

    /** Cari kodu: tipin ön kodu + sıradaki sayaç (SEBO'nun kuralı); sayaç aynı transaction'da bir ilerletilir. */
    private function cariKod(int $tip): string
    {
        $s = $this->calistir('kart_cari_sayac', [$tip])[0] ?? null;
        $sayac = trim((string)($s['SAYAC'] ?? ''));
        if (!ctype_digit($sayac)) throw new SeboHata(SeboHata::SEMA, "SEBO'nun cari kod sayacı okunamadı (tip $tip). Hiçbir şey yazılmadı.");
        $kod = trim((string)$s['ON_KOD']) . $sayac;
        if ((int)($this->calistir('kart_cari_kod_say', [$kod])[0]['N'] ?? 0) > 0) throw new SeboHata(SeboHata::SEMA, "SEBO'nun sıradaki cari kodu ($kod) zaten kullanılmış. Hiçbir şey yazılmadı.");
        $this->calistir('kart_cari_sayac_yaz', [str_pad((string)((int)$sayac + 1), strlen($sayac), '0', STR_PAD_LEFT), $tip]);
        return $kod;
    }

    private static function no(int $ref): int
    {
        return min($ref, SEBO_YAZMA_SINIR['belge_no_azami']);
    }

    /** @param list<string> $alanlar */
    private static function adlar(array $alanlar): string
    {
        return implode(', ', array_unique(array_map(static fn(string $a): string => SEBO_KART_ETIKET[$a] ?? $a, $alanlar)));
    }
}

/** İhracat faturası: yeni (yüklemeye bağlı, maliyet satırlarıyla), düzeltme (satırlar yerinde; kalem yapısı değişmez) ve iptal. */
final class SeboFaturaYazici extends SeboYaziciTaban
{
    /** @return array{ref:int,belge_no:int} */
    public function yaz(array $yuk, callable $rezerv): array
    {
        $y = sebo_ihracat_fatura_yuk_dogrula($yuk);
        $pdo = $this->txBaslat();
        try {
            $this->sayacDenetle(['sayac_fa', 'sayac_fa_dty', 'sayac_fa_mal', 'sayac_cari_hareket', 'sayac_gunce']);
            [$ref, $belgeNo] = match ($y['islem']) { 'iptal' => $this->iptal($y, $rezerv), 'duzelt' => $this->duzelt($y, $rezerv), default => $this->ekle($y, $rezerv) };
        } catch (Throwable $e) {
            throw $this->geriAl($e);
        }
        $this->txBitir($pdo, $ref, $belgeNo);
        return ['ref' => $ref, 'belge_no' => $belgeNo];
    }

    /** @return array{0:int,1:int} */
    private function ekle(array $y, callable $rezerv): array
    {
        $f = $y['fis'];
        $yk = $this->calistir('fa_yk_kilitle', [$f['yukleme_ref']])[0] ?? null;
        if ($yk === null || trim((string)($yk['USER_ACT'] ?? '')) === 'İptal') throw new InvalidArgumentException('Araç yüklemesi SEBO\'da yok ya da iptal edilmiş.');
        if ((int)($yk['FTR_REF'] ?? 0) > 0) throw new InvalidArgumentException('Bu araç yüklemesinin faturası SEBO\'da zaten kesilmiş.');
        $belgeNo = $this->belgeNoAl('IHRACAT_FATURA_NO', $f['sube_ref'], 0);
        $ref = (int)($this->calistir('fa_ref_ayir')[0]['R'] ?? 0);
        if ($ref <= 0) throw new SeboHata(SeboHata::SEMA, 'GEN_IHRACATFATURASI üreteci REF vermedi.');
        $rezerv($ref, $belgeNo);
        $t = sebo_ihracat_fatura_toplam($y);
        $this->calistir('fa_ekle', [$ref, $f['tarih'], $belgeNo, $f['cari_ref'], $t['palet'], $t['adet'], $t['darali'], $t['dara'], $t['safi'], $t['fire'], $t['net'],
            $t['tutar'], $t['maliyet'], $f['dov_ref'], $f['dov_kuru'], $f['aciklama'], $f['sube_ref'], $y['user_name'], $y['user_act'], $f['kdv_orani'], $t['kdv'], $t['tutar']]);
        foreach ($y['satirlar'] as $s) {
            $this->calistir('fa_satir_ekle', [$ref, $s['stok_ref'], $s['ambalaj_ref'], $s['palet'], $s['adet'], $s['darali'], $s['dara'], $s['safi'], $s['fire'], $s['net'],
                $s['fiyat'], $s['tutar'], $s['maliyet_fiyat'], $s['palet_refleri'], $f['yukleme_ref']]);
        }
        foreach ($y['maliyet'] as $m) {
            $this->calistir('fa_maliyet_ekle', [$ref, $m['grubu'], $m['tanim_ref'], $m['stok_ref'], $m['urun_ref'], $m['miktar'], $m['fiyat'], $m['tutar'], $m['hesaplanan_fiyat']]);
        }
        $this->calistir('fa_yk_bagla', [$ref, $f['yukleme_ref']]);
        $b = $this->calistir('fa_kilitle', [$ref])[0] ?? [];
        $say = $this->calistir('fa_say', [$ref, $ref])[0] ?? [];
        if ((int)($b['BELGE_NO'] ?? 0) !== $belgeNo || abs((float)($b['TUTAR'] ?? 0) - (float)$t['tutar']) >= 0.00005 || (int)($say['S'] ?? 0) !== count($y['satirlar']) || (int)($say['M'] ?? 0) !== count($y['maliyet'])) {
            throw new SeboHata(SeboHata::SEMA, 'Yazılan ihracat faturası SEBO\'da farklı okundu; geri alındı.');
        }
        return [$ref, $belgeNo];
    }

    /** @return array{0:int,1:int} */
    private function iptal(array $y, callable $rezerv): array
    {
        $ref = $y['hedef_ref'];
        $b = $this->calistir('fa_kilitle', [$ref])[0] ?? null;
        if ($b === null) throw new InvalidArgumentException('İhracat faturası SEBO\'da bulunamadı (silinmiş).');
        if (trim((string)($b['USER_ACT'] ?? '')) === 'İptal') throw new InvalidArgumentException('İhracat faturası SEBO\'da zaten iptal.');
        if ((int)$b['CARI_REF'] !== $y['cari_ref'] || abs((float)$b['TUTAR'] - (float)$y['tutar']) >= 0.00005) throw new InvalidArgumentException('Fatura bu arada SEBO\'da değişti; güncel hâli gelince yeniden deneyin.');
        $rezerv($ref, (int)$b['BELGE_NO']);
        $this->calistir('fa_iptal', [$y['user_name'], 'İptal', $ref]);
        return [$ref, (int)$b['BELGE_NO']];
    }

    /** Satırlar ve maliyet satırları YERİNDE güncellenir (SEBO programı da REF'leri korur). Kalem yapısı farklıysa yazılmaz. @return array{0:int,1:int} */
    private function duzelt(array $y, callable $rezerv): array
    {
        $ref = $y['hedef_ref'];
        $b = $this->calistir('fa_kilitle', [$ref])[0] ?? null;
        if ($b === null) throw new InvalidArgumentException('İhracat faturası SEBO\'da bulunamadı (silinmiş).');
        if (trim((string)($b['USER_ACT'] ?? '')) === 'İptal') throw new InvalidArgumentException('İhracat faturası SEBO\'da iptal.');
        $seboSat = $this->calistir('fa_satirlar', [$ref]);
        $seboMal = $this->calistir('fa_maliyetler', [$ref]);
        $degisen = (int)$b['CARI_REF'] !== $y['cari_ref'] ? ['cari'] : sebo_ihracat_fatura_farklar($y['eski'], $b, $seboSat, $seboMal);
        if ($degisen) throw new InvalidArgumentException('Fatura bu arada SEBO\'da değişti (' . implode(', ', $degisen) . '); güncel hâlinden yeniden düzeltin.');
        $eslestir = function (array $sebo, array $bizde, callable $anahtar, callable $seboAnahtar, string $ad): array {
            $h = [];
            foreach ($sebo as $r) $h[$seboAnahtar($r)][] = (int)$r['REF'];
            $o = [];
            foreach ($bizde as $s) {
                $k = $anahtar($s);
                if (empty($h[$k])) throw new InvalidArgumentException("Faturanın $ad SEBO'dakinden farklı; yazılmadı.");
                $o[] = [array_shift($h[$k]), $s];
            }
            if (count($sebo) !== count($bizde)) throw new InvalidArgumentException("Faturanın $ad SEBO'dakinden farklı; yazılmadı.");
            return $o;
        };
        $satirlar = $eslestir($seboSat, $y['satirlar'],
            static fn(array $s): string => $s['stok_ref'] . '|' . $s['ambalaj_ref'], static fn(array $r): string => (int)$r['STOK_REF'] . '|' . (int)$r['AMBALAJ_REF'], 'satırları');
        $maliyet = $eslestir($seboMal, $y['maliyet'],
            static fn(array $m): string => $m['grubu'] . '|' . $m['tanim_ref'] . '|' . $m['stok_ref'] . '|' . $m['urun_ref'],
            static fn(array $r): string => trim((string)$r['GRUBU']) . '|' . (int)$r['TANIM_REF'] . '|' . (int)$r['STOK_REF'] . '|' . (int)$r['URUN_REF'], 'maliyet kalemleri');
        $rezerv($ref, (int)$b['BELGE_NO']);
        $top = static fn(array $l, string $k): string => number_format(array_sum(array_map('floatval', array_column($l, $k))), 4, '.', '');
        $tutar = $top($y['satirlar'], 'tutar');
        $mtop = $top($y['maliyet'], 'tutar');
        foreach ($satirlar as [$sref, $s]) $this->calistir('fa_satir_guncelle', [$s['fire'], $s['net'], $s['fiyat'], $s['tutar'], $s['maliyet_fiyat'], $sref, $ref]);
        foreach ($maliyet as [$mref, $m]) $this->calistir('fa_maliyet_guncelle', [$m['miktar'], $m['fiyat'], $m['tutar'], $mref, $ref]);
        $f = $y['fis'];
        $this->calistir('fa_duzelt', [$f['tarih'], $f['dov_kuru'], $f['aciklama'], $top($y['satirlar'], 'fire'), $top($y['satirlar'], 'net'), $tutar, $mtop,
            number_format((float)$tutar * (float)$b['KDV_ORANI'] / 100, 4, '.', ''), number_format((float)$tutar - (float)$b['MASRAF_TUTAR'], 4, '.', ''), $y['user_name'], $y['user_act'], $ref]);
        $s = $this->calistir('fa_kilitle', [$ref])[0] ?? [];
        if (abs((float)($s['TUTAR'] ?? -1) - (float)$tutar) >= 0.01 || abs((float)($s['MALIYET_TUTAR'] ?? -1) - (float)$mtop) >= 0.01
            || sebo_ihracat_fatura_farklar($y, $s, $this->calistir('fa_satirlar', [$ref]), $this->calistir('fa_maliyetler', [$ref]))) {
            throw new SeboHata(SeboHata::SEMA, 'Düzeltilen ihracat faturası SEBO\'da farklı okundu; geri alındı.');
        }
        return [$ref, (int)$b['BELGE_NO']];
    }
}
