<?php
// =========================================================
// config/fatura_ikiz.php — v754: Alış Faturaları ile Satış Faturaları'nın ORTAK ikiz ekranının sınıf bilgisi.
//   Liste, fatura penceresi, kayıt ve çıktı TEK kod: fsa_* fal_* fao_* fak_* faf_* (dosya adlarındaki "alis" tarihseldir).
//   İki ekran arasında değişen ne varsa (tablo, sayfa, tür, metin, adres parametresi) yalnız BURADADIR; kod fik('anahtar') ile okur.
//   Sınıf istek başına bir kez seçilir: fik_sinif('satis') — sayfa, kayıt ucu ve çıktı en başta çağırır. Çağrılmazsa 'alis'.
//   Yeni bir farkı koda "if satış" diye yazma; buraya anahtar ekle.
//   Üçüncü sınıf 'irsaliye' (Sevk İrsaliyeleri): aynası, iadesi, ödemesi ve e-belge alanı YOKTUR (o anahtarlar null); fiyat isteğe bağlı,
//   satırda stok kartı zorunludur, sevk adresi / kg / kap / lot alanları vardır (fik('sevk')). Ekran metinleri fik_metin() ile irsaliyeye döner.
// =========================================================
declare(strict_types=1);

/** Bu isteğin sınıfı ('alis' | 'satis' | 'irsaliye'); değer verilirse değiştirir. Tanınmayan değer yok sayılır. */
function fik_sinif(?string $yeni = null): string
{
    static $sinif = 'alis';
    if (in_array($yeni, ['alis', 'satis', 'irsaliye'], true)) $sinif = $yeni;
    return $sinif;
}

/** Geçerli sınıfın bilgisi. */
function fik(string $anahtar): mixed
{
    static $t = null;
    $t ??= [
        'alis' => [
            'sayfa' => 'alis_faturalari.php', 'baslik' => 'Alış Faturaları', 'tekil' => 'Alış Faturası', 'kisa' => 'alış faturası',
            'ayna' => 'sebo_alis_faturalari', 'ayna_detay' => 'sebo_alis_fatura_detaylari', 'bag' => 'sebo_alis_fatura_bag', 'modul' => 'alis_fatura', 'kayit' => 'fatura_alis_kayitlari',
            'tur' => 'alis', 'tur_iade' => 'alis_iade', 'tur_ozel' => 'alis_mustahsil', 'ozel_ad' => 'MÜSTAHSİL', 'ozel_engel' => 'Müstahsil makbuzu bu pencerede düzeltilmez; iptal edip kopyalayın.',
            'ozel_bag' => 'Müstahsil makbuzu, tevkifat ya da siparişten açma…',
            'ref' => 'sebo', 'belge_tipi' => 'AF', 'yon' => 1,
            'ad' => 'Alış', 'iade_ad' => 'Alış iadesi', 'basim' => 'ALIŞ FATURASI', 'basim_iade' => 'ALIŞ İADE FATURASI', 'taraf' => 'SATICI', 'taraf_iade' => 'SAYIN / ALICI',
            'odeme' => ['belge_odemesi' => 'Belge Ödemesi', 'diger_odeme' => 'Diğer Ödemeler', 'toplam_odeme' => 'Toplam Ödeme', 'kalan' => 'Kalan'],
            'uretici' => false, 'tercih' => 'alis_faturalari.tablo', 'tercih_yerel' => 'asya.alis-faturalari.tablo.v1', 'denetim' => 'fatura_alis_ayna', 'sil' => 'alis_sil', 'kaydet' => 'alis_kaydet',
            'sevk' => false, 'yetki' => 'alis_faturalari',
        ],
        'satis' => [
            'sayfa' => 'satis_faturalari.php', 'baslik' => 'Satış Faturaları', 'tekil' => 'Satış Faturası', 'kisa' => 'satış faturası',
            'ayna' => 'sebo_satis_faturalari', 'ayna_detay' => 'sebo_satis_fatura_detaylari', 'bag' => 'sebo_satis_fatura_bag', 'modul' => 'satis_fatura', 'kayit' => 'fatura_satis_kayitlari',
            'tur' => 'satis', 'tur_iade' => 'satis_iade', 'tur_ozel' => 'satis_ihracat', 'ozel_ad' => 'İHRACAT', 'ozel_engel' => 'İhracat faturası bu pencerede düzeltilmez; iptal edip kopyalayın.',
            'ozel_bag' => 'İhracat faturası, tevkifat ya da siparişten açma…',
            // ?sebo= bu sayfada eski ihracat bağlarının yönlendirmesidir (fsi_eski_bag_yonlendir); ayna faturası ?ref= ile açılır.
            'ref' => 'ref', 'belge_tipi' => 'SF', 'yon' => -1,
            'ad' => 'Satış', 'iade_ad' => 'Satış iadesi', 'basim' => 'SATIŞ FATURASI', 'basim_iade' => 'SATIŞ İADE FATURASI', 'taraf' => 'SAYIN / ALICI', 'taraf_iade' => 'İADE EDEN',
            'odeme' => ['belge_odemesi' => 'Belge Tahsilatı', 'diger_odeme' => 'Diğer Tahsilatlar', 'toplam_odeme' => 'Toplam Tahsilat', 'kalan' => 'Kalan'],
            'uretici' => true, 'tercih' => 'satis_faturalari.tablo', 'tercih_yerel' => 'asya.satis-faturalari.tablo.v1', 'denetim' => 'fatura_satis_ayna', 'sil' => 'satis_sil', 'kaydet' => 'satis_kaydet',
            'sevk' => false, 'yetki' => 'satis_faturalari',
        ],
        'irsaliye' => [
            'sayfa' => 'sevk_irsaliyeleri.php', 'baslik' => 'Sevk İrsaliyeleri', 'tekil' => 'Sevk İrsaliyesi', 'kisa' => 'sevk irsaliyesi',
            'ayna' => null, 'ayna_detay' => null, 'bag' => null, 'modul' => null, 'kayit' => 'fatura_irsaliye_kayitlari',
            'tur' => 'irsaliye', 'tur_iade' => null, 'tur_ozel' => null, 'ozel_ad' => '', 'ozel_engel' => '', 'ozel_bag' => 'Satış siparişinden açma…',
            'ref' => 'ref', 'belge_tipi' => '', 'yon' => -1,
            'ad' => 'İrsaliye', 'iade_ad' => '', 'basim' => 'SEVK İRSALİYESİ', 'basim_iade' => '', 'taraf' => 'SAYIN / ALICI', 'taraf_iade' => '',
            'odeme' => null,
            'uretici' => false, 'tercih' => 'sevk_irsaliyeleri.tablo', 'tercih_yerel' => 'asya.sevk-irsaliyeleri.tablo.v1', 'denetim' => 'fatura_irsaliye', 'sil' => 'irsaliye_sil', 'kaydet' => 'irsaliye_kaydet',
            'sevk' => true, 'yetki' => 'sevk_irsaliyeleri',
        ],
    ];
    if (!array_key_exists($anahtar, $t[fik_sinif()])) throw new InvalidArgumentException('fik: ' . $anahtar);
    return $t[fik_sinif()][$anahtar];
}

/** Ortak ekranın kendi metni: irsaliye sınıfında "fatura" sözü çekimiyle irsaliyeye döner. Yalnız SABİT metne uygulanır, kullanıcı verisine asla. */
function fik_metin(string $s): string
{
    if (!fik('sevk')) return $s;
    static $c = null;
    if ($c === null) {
        $c = [];
        foreach (['' => '', 'nın' => 'nin', 'yı' => 'yi', 'ya' => 'ye', 'da' => 'de', 'dan' => 'den', 'sı' => 'si', 'sını' => 'sini', 'sına' => 'sine', 'sında' => 'sinde', 'lar' => 'ler', 'ları' => 'leri', 'ların' => 'lerin', 'larını' => 'lerini', 'larda' => 'lerde', 'lara' => 'lere'] as $f => $i) {
            $c['fatura' . $f] = 'irsaliye' . $i; $c['Fatura' . $f] = 'İrsaliye' . $i;
        }
    }
    return preg_replace_callback('/[Ff]atura(?:\p{L}*)/u', static fn(array $m): string => $c[$m[0]] ?? $m[0], $s) ?? $s;
}
