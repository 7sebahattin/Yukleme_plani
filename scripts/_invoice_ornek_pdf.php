<?php
// =========================================================
// scripts/_invoice_ornek_pdf.php — Invoice testleri için SENTETİK e-fatura PDF'i üretir (include-only; test değil).
// Kaynak: scripts/fixtures/invoice_efatura_segmentler.json (anonim; gerçek firma/kişi verisi YOK). Her segment kendi
// koordinatında (Tm) yazılır; Type1 Helvetica + 2 baytlık ToUnicode CMap (kod = Unicode) → siparis_pdf_oku() aynı segmentleri okur.
// Kullanım: require; invoice_t_ornek_pdf('/tmp/x.pdf');  ya da CLI: php scripts/_invoice_ornek_pdf.php <hedef.pdf>
// =========================================================
declare(strict_types=1);

function invoice_t_ornek_pdf(string $hedef): string
{
    $seg = json_decode((string)file_get_contents(__DIR__ . '/fixtures/invoice_efatura_segmentler.json'), true);
    $kodlar = [];
    $icerik = '';
    foreach ($seg[1] ?? $seg['1'] ?? [] as $s) {
        $hex = '';
        foreach (preg_split('//u', (string)$s['text'], -1, PREG_SPLIT_NO_EMPTY) as $ch) {
            $u = mb_ord($ch, 'UTF-8');
            if ($u > 0xFFFF) continue;
            $kodlar[$u] = true;
            $hex .= sprintf('%04X', $u);
        }
        $icerik .= sprintf("BT /F1 %.1F Tf 1 0 0 1 %.2F %.2F Tm <%s> Tj ET\n", (float)$s['size'], (float)$s['x'], (float)$s['y'], $hex);
    }
    ksort($kodlar);
    $bf = '';
    foreach (array_chunk(array_keys($kodlar), 100) as $parca) {
        $bf .= count($parca) . " beginbfchar\n";
        foreach ($parca as $u) $bf .= sprintf("<%04X> <%04X>\n", $u, $u);
        $bf .= "endbfchar\n";
    }
    $cmap = "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n1 begincodespacerange\n<0000> <FFFF>\nendcodespacerange\n{$bf}endcmap\nend\nend\n";
    $nes = [
        1 => '<< /Type /Catalog /Pages 2 0 R >>',
        2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
        3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595.3 841.9] /Resources << /Font << /F1 5 0 R >> >> /Contents 4 0 R >>',
        4 => "<< /Length " . strlen($icerik) . " >>\nstream\n{$icerik}endstream",
        5 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /ToUnicode 6 0 R >>',
        6 => "<< /Length " . strlen($cmap) . " >>\nstream\n{$cmap}endstream",
        7 => '<< /Producer (Asya test) /CreationDate (D:20261201120000) >>',
    ];
    $pdf = "%PDF-1.4\n";
    $ofs = [];
    foreach ($nes as $n => $g) { $ofs[$n] = strlen($pdf); $pdf .= "$n 0 obj\n$g\nendobj\n"; }
    $xref = strlen($pdf);
    $pdf .= "xref\n0 " . (count($nes) + 1) . "\n0000000000 65535 f \n";
    foreach ($ofs as $o) $pdf .= sprintf("%010d 00000 n \n", $o);
    $pdf .= "trailer\n<< /Size " . (count($nes) + 1) . " /Root 1 0 R /Info 7 0 R >>\nstartxref\n$xref\n%%EOF\n";
    file_put_contents($hedef, $pdf);
    return $hedef;
}

if (PHP_SAPI === 'cli' && realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    $h = (string)($argv[1] ?? '');
    if ($h === '') { fwrite(STDERR, "Kullanım: php scripts/_invoice_ornek_pdf.php <hedef.pdf>\n"); exit(2); }
    invoice_t_ornek_pdf($h);
    echo $h, "\n";
}
