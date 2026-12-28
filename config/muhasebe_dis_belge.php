<?php
// =========================================================
// config/muhasebe_dis_belge.php — "dışarıda zaten kesilmiş belge" işareti (include-only; yan etkisiz)
// SEBO belgesi bizde açılırken belge çekirdekleri PASİF cari / stok kartını kabul eder: belge SEBO'da kesilmiş, kart sonradan
// pasife alınmış ya da silinmiştir (28.12.2026: SEBO ana sistem). Yalnız sebo_sg_esitle() ve sebo_ck_esitle() açar; istekten GELMEZ.
// Elle girilen belgede kural aynıdır (pasif kart seçilemez).
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

function muhasebe_dis_belge(?bool $ayarla = null): bool
{
    static $acik = false;
    if ($ayarla !== null) $acik = $ayarla;
    return $acik;
}

/** $is'i işaret açıkken çalıştırır; hata olsa da eski hâline döner. */
function muhasebe_dis_belge_ile(callable $is): mixed
{
    $eski = muhasebe_dis_belge();
    muhasebe_dis_belge(true);
    try {
        return $is();
    } finally {
        muhasebe_dis_belge($eski);
    }
}

/** Kart bu belgede kullanılabilir mi? (aktif ya da dış belge) */
function muhasebe_kart_uygun(array $kart): bool
{
    return (int)($kart['aktif'] ?? 0) === 1 || muhasebe_dis_belge();
}
