<?php
/**
 * Export data PSB ke Excel (.xlsx multi-sheet) atau PDF landscape (multi-halaman).
 * Dipanggil oleh admin/psb.php setelah auth & $where/$params terbentuk.
 */
if (!defined('ROOT_PATH') || !isset($pdo, $where, $params, $exportFmt)) {
    http_response_code(403);
    exit;
}

$sqlExport = "SELECT p.*, u.email AS user_email, pg.label AS gelombang_label
              FROM pendaftaran p
              LEFT JOIN users u ON u.id = p.user_id
              LEFT JOIN pendaftaran_gelombang pg ON pg.id = p.gelombang_id
              $where
              ORDER BY FIELD(p.status, 'menunggu-verifikasi', 'tes-selesai', 'pending', 'diterima', 'daftar-ulang', 'ditolak'), p.created_at DESC";
$stExp = $pdo->prepare($sqlExport);
$stExp->execute($params);
$rows = $stExp->fetchAll();

$labelJenjangExp = ['smp' => 'SMP', 'sma' => 'SMA'];
$labelJalurExp   = jalurPendaftaran();
$labelQuranExp   = [
    'belum-bisa'   => 'Belum Bisa Membaca',
    'bisa-membaca' => 'Bisa Membaca',
    'tartil'       => 'Tartil',
    'hafal-juz-30' => 'Hafal Juz 30',
    'hafal-lebih'  => 'Hafal Lebih dari Juz 30',
];
$filterInfo = [];
if (!empty($filterStat)) $filterInfo[] = 'Status: ' . statusLabel($filterStat);
if (!empty($cari))       $filterInfo[] = 'Cari: ' . $cari;
if (!empty($filterJenjang)) $filterInfo[] = 'Jenjang: ' . strtoupper($filterJenjang);
if (!empty($filterJk))      $filterInfo[] = 'Jenis Kelamin: ' . (($filterJk === 'P') ? 'Perempuan' : 'Laki-laki');
$filterText = $filterInfo ? implode(' | ', $filterInfo) : 'Semua Pendaftar';
$dateSlug   = date('Ymd-Hi');

// ── EXPORT EXCEL (.xlsx multi-sheet, hanya untuk export) ──────
// 9 sheet: Semua, per jenjang, per jenis kelamin, dan kombinasi keduanya.
// Isi tiap sheet adalah pecahan dari $rows (mengikuti filter aktif di halaman).
if ($exportFmt === 'excel') {
    if (!class_exists('ZipArchive')) {
        error_log('Export Excel PSB gagal: ekstensi ZipArchive tidak tersedia.');
        http_response_code(500);
        exit('Export Excel tidak tersedia di server ini (ZipArchive tidak aktif).');
    }

    $headers = [
        'No', 'Nomor Pendaftaran', 'Nomor Induk (NIPD)', 'Nama Lengkap', 'Tempat Lahir',
        'Tanggal Lahir', 'Jenis Kelamin', 'Jenjang', 'Jalur', 'Gelombang',
        'No. WhatsApp', 'Email Akun', 'Nama Ayah', 'Nama Ibu', 'HP Orang Tua',
        'Pekerjaan Orang Tua', 'Alamat', 'Asal Sekolah', 'Tahun Lulus',
        'Kemampuan Al-Qur\'an', 'Jumlah Hafalan', 'Status', 'Tanggal Daftar',
    ];

    // Nama sheet => kriteria pecahan (null = tanpa kriteria tsb)
    $sheetDefs = [
        'Semua'           => [null, null],
        'SMP'             => ['smp', null],
        'SMA'             => ['sma', null],
        'Laki-laki'       => [null, 'L'],
        'Perempuan'       => [null, 'P'],
        'SMP Laki-laki'   => ['smp', 'L'],
        'SMP Perempuan'   => ['smp', 'P'],
        'SMA Laki-laki'   => ['sma', 'L'],
        'SMA Perempuan'   => ['sma', 'P'],
    ];

    $rowCells = static function (array $r, int $i) use ($labelJenjangExp, $labelJalurExp, $labelQuranExp): array {
        $jk  = ($r['jenis_kelamin'] ?? '') === 'P' ? 'Perempuan' : 'Laki-laki';
        $tglLahir = !empty($r['tanggal_lahir']) ? date('d/m/Y', strtotime($r['tanggal_lahir'])) : '-';
        $tglDaftar = !empty($r['created_at']) ? date('d/m/Y H:i', strtotime($r['created_at'])) : '-';
        $jalurTxt = $labelJalurExp[$r['jalur'] ?? 'reguler'] ?? ($r['jalur'] ?? '-');
        if (!empty($r['jalur_detail'])) $jalurTxt .= ' (' . $r['jalur_detail'] . ')';

        return [
            (string) ($i + 1),
            (string) ($r['nomor_daftar'] ?? ''),
            (string) ($r['nomor_induk'] ?: '-'),
            (string) ($r['nama_lengkap'] ?? ''),
            (string) ($r['tempat_lahir'] ?? ''),
            $tglLahir,
            $jk,
            (string) ($labelJenjangExp[$r['jenjang']] ?? $r['jenjang'] ?? ''),
            $jalurTxt,
            (string) ($r['gelombang_label'] ?: '-'),
            (string) ($r['whatsapp'] ?? ''),
            (string) ($r['user_email'] ?: '-'),
            (string) ($r['nama_ayah'] ?? ''),
            (string) ($r['nama_ibu'] ?? ''),
            (string) ($r['hp_ortu'] ?: '-'),
            (string) ($r['pekerjaan_ortu'] ?: '-'),
            (string) ($r['alamat'] ?? ''),
            (string) ($r['asal_sekolah'] ?: '-'),
            (string) ($r['tahun_lulus'] ?: '-'),
            (string) ($labelQuranExp[$r['kemampuan_quran']] ?? $r['kemampuan_quran'] ?? ''),
            (string) ($r['jumlah_hafalan'] ?: '-'),
            statusLabel((string) ($r['status'] ?? '')),
            $tglDaftar,
        ];
    };

    $xmlText = static function (string $v): string {
        $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $v) ?? $v;
        if ($v !== '' && in_array($v[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            $v = "'" . $v;
        }
        return htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    };
    $colLetter = static function (int $idx): string {
        $s = '';
        $idx++;
        while ($idx > 0) {
            $idx--;
            $s = chr(65 + ($idx % 26)) . $s;
            $idx = intdiv($idx, 26);
        }
        return $s;
    };
    $cellXml = static function (int $col, int $row, string $val, int $style = 0) use ($colLetter, $xmlText): string {
        $ref = $colLetter($col) . $row;
        $sAttr = $style > 0 ? ' s="' . $style . '"' : '';
        return '<c r="' . $ref . '" t="inlineStr"' . $sAttr . '><is><t xml:space="preserve">'
            . $xmlText($val) . '</t></is></c>';
    };

    $colWidths = [5, 18, 18, 26, 16, 14, 15, 11, 16, 14, 16, 24, 20, 20, 15, 20, 34, 20, 12, 20, 14, 16, 15];
    $lastCol = $colLetter(count($headers) - 1);

    $sheetXmls = [];
    foreach ($sheetDefs as $sheetName => [$cJenjang, $cJk]) {
        $sheetRows = array_values(array_filter($rows, static fn($r) =>
            ($cJenjang === null || ($r['jenjang'] ?? '') === $cJenjang)
            && ($cJk === null || ($r['jenis_kelamin'] ?? '') === $cJk)
        ));

        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
        $xml .= '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetViews><sheetView workbookViewId="0"><pane ySplit="3" topLeftCell="A4" activePane="bottomLeft" state="frozen"/><selection pane="bottomLeft" activeCell="A4" sqref="A4"/></sheetView></sheetViews><cols>';
        foreach ($colWidths as $ci => $w) {
            $xml .= '<col min="' . ($ci + 1) . '" max="' . ($ci + 1) . '" width="' . $w . '" customWidth="1"/>';
        }
        $xml .= '</cols><sheetData>';

        // Baris 1-2: judul & keterangan, baris 3: header tabel
        $xml .= '<row r="1">' . $cellXml(0, 1, 'REKAP DATA PENDAFTAR PSB — ' . APP_NAME, 2) . '</row>';
        $xml .= '<row r="2">' . $cellXml(0, 2, 'Filter: ' . $filterText . ' | Sheet: ' . $sheetName
            . ' | Total: ' . count($sheetRows) . ' pendaftar | Dicetak: ' . date('d/m/Y H:i') . ' WIB') . '</row>';
        $xml .= '<row r="3">';
        foreach ($headers as $ci => $h) {
            $xml .= $cellXml($ci, 3, $h, 1);
        }
        $xml .= '</row>';

        $rowIdx = 4;
        if (empty($sheetRows)) {
            $xml .= '<row r="' . $rowIdx . '">' . $cellXml(0, $rowIdx, 'Tidak ada data pendaftaran.') . '</row>';
        } else {
            foreach ($sheetRows as $i => $r) {
                $xml .= '<row r="' . $rowIdx . '">';
                foreach ($rowCells($r, $i) as $ci => $val) {
                    $xml .= $cellXml($ci, $rowIdx, $val);
                }
                $xml .= '</row>';
                $rowIdx++;
            }
        }
        $xml .= '</sheetData>'
            . '<autoFilter ref="A3:' . $lastCol . '3"/>'
            . '<mergeCells count="2"><mergeCell ref="A1:' . $lastCol . '1"/><mergeCell ref="A2:' . $lastCol . '2"/></mergeCells>'
            . '</worksheet>';
        $sheetXmls[] = $xml;
    }

    $workbookXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
        . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>';
    $wbRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
    $ctParts = '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';
    $sid = 0;
    foreach (array_keys($sheetDefs) as $sheetName) {
        $sid++;
        $workbookXml .= '<sheet name="' . htmlspecialchars($sheetName, ENT_QUOTES, 'UTF-8') . '" sheetId="' . $sid . '" r:id="rId' . $sid . '"/>';
        $wbRels .= '<Relationship Id="rId' . $sid . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $sid . '.xml"/>';
        $ctParts .= '<Override PartName="/xl/worksheets/sheet' . $sid . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
    }
    $workbookXml .= '</sheets></workbook>';
    $wbRels .= '<Relationship Id="rId' . ($sid + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>';
    $contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
        . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">' . $ctParts . '</Types>';
    $rootRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>';
    $stylesXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
        . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<fonts count="3"><font><sz val="11"/><name val="Calibri"/></font><font><b/><color rgb="FFFFFFFF"/><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
        . '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF0D7A4A"/><bgColor indexed="64"/></patternFill></fill></fills>'
        . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="3"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
        . '<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/>'
        . '<xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1"/></cellXfs>'
        . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';

    $tmpFile = tempnam(sys_get_temp_dir(), 'psb_xlsx_');
    if ($tmpFile === false) {
        http_response_code(500);
        exit('Gagal membuat file export.');
    }
    $zip = new ZipArchive();
    if ($zip->open($tmpFile, ZipArchive::OVERWRITE) !== true) {
        @unlink($tmpFile);
        http_response_code(500);
        exit('Gagal membuat file export.');
    }
    $zip->addFromString('[Content_Types].xml', $contentTypes);
    $zip->addFromString('_rels/.rels', $rootRels);
    $zip->addFromString('xl/workbook.xml', $workbookXml);
    $zip->addFromString('xl/_rels/workbook.xml.rels', $wbRels);
    $zip->addFromString('xl/styles.xml', $stylesXml);
    foreach ($sheetXmls as $i => $sheetXml) {
        $zip->addFromString('xl/worksheets/sheet' . ($i + 1) . '.xml', $sheetXml);
    }
    $zip->close();
    $xlsx = (string) file_get_contents($tmpFile);
    @unlink($tmpFile);

    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="data-psb-' . $dateSlug . '.xlsx"');
    header('Cache-Control: no-store');
    header('Content-Length: ' . strlen($xlsx));
    echo $xlsx;
    exit;
}

// ── EXPORT PDF (A4 Landscape, multi-halaman) ──────────────────
$W = 842.0; $H = 595.0; $M = 30.0; $MB = 36.0;
$colHeaders = ['No', 'Nomor', 'Nama Santri', 'JK', 'Jenjang', 'Jalur', 'Gelombang', 'WhatsApp', 'Asal Sekolah', 'Status', 'Tgl Daftar'];
$colWidths  = [26, 68, 130, 24, 46, 78, 74, 82, 116, 78, 60]; // total = 782pt

$widthsTbl = [
    278,278,355,556,556,889,667,191,333,333,389,584,278,333,278,278,
    556,556,556,556,556,556,556,556,556,556,278,278,584,584,584,556,
    1015,667,667,722,722,667,611,778,722,278,500,667,556,833,722,778,
    667,778,722,667,611,722,667,944,667,667,611,278,278,278,469,556,
    333,556,556,500,556,556,278,556,556,222,222,500,222,833,556,556,
    556,556,333,500,278,556,500,722,500,500,500,334,260,334,584,
];
$win = static function (string $t): string {
    $t = str_replace(["\r", "\n"], ' ', $t);
    if (function_exists('mb_detect_encoding') && mb_detect_encoding($t, 'UTF-8', true) !== 'UTF-8') return $t;
    return function_exists('mb_convert_encoding') ? (string) mb_convert_encoding($t, 'Windows-1252', 'UTF-8') : $t;
};
$esc = static fn(string $s): string => strtr($s, ['\\' => '\\\\', '(' => '\(', ')' => '\)']);
$txtW = static function (string $t, float $size) use ($widthsTbl): float {
    $w = 0; $ln = strlen($t);
    for ($i = 0; $i < $ln; $i++) {
        $c = ord($t[$i]);
        $w += ($c >= 32 && $c <= 126) ? $widthsTbl[$c - 32] : 500;
    }
    return $w / 1000 * $size;
};
$wrap = static function (string $t, float $size, float $maxW) use ($win, $txtW): array {
    $t = $win($t);
    $words = explode(' ', $t);
    $lines = []; $cur = '';
    foreach ($words as $wd) {
        $cand = $cur === '' ? $wd : $cur . ' ' . $wd;
        if ($cur !== '' && $txtW($cand, $size) > $maxW) {
            $lines[] = $cur; $cur = $wd;
        } else {
            $cur = $cand;
        }
    }
    if ($cur !== '') $lines[] = $cur;
    return $lines ?: [''];
};

$pages = [];
$cur = '';
$y = $H - 36;

$drawRow = static function (array $cells, bool $isHead = false) use (&$cur, &$y, $M, $colWidths, $wrap, $esc): float {
    $size = $isHead ? 8.5 : 8.0;
    $lineH = $size * 1.25;
    $pad = 4.0;
    $wrapped = [];
    $maxL = 1;
    foreach ($cells as $i => $val) {
        $lns = $wrap((string) $val, $size, $colWidths[$i] - 2 * $pad);
        $wrapped[$i] = $lns;
        $maxL = max($maxL, count($lns));
    }
    $rowH = $maxL * $lineH + 2 * $pad;
    $x = $M;
    $fill = $isHead ? '0.051 0.478 0.290 rg' : '1 1 1 rg';
    $txtRgb = $isHead ? '1 1 1 rg' : '0 0 0 rg';
    $font = $isHead ? 'F2' : 'F1';

    for ($i = 0; $i < count($cells); $i++) {
        $cw = $colWidths[$i];
        $cur .= sprintf("%s %.1f %.1f %.1f %.1f re f n\n", $fill, $x, $y - $rowH, $cw, $rowH);
        $cur .= sprintf("0.80 0.84 0.82 RG 0.5 w %.1f %.1f %.1f %.1f re S n\n", $x, $y - $rowH, $cw, $rowH);
        $ty = $y - $pad - $size;
        foreach ($wrapped[$i] as $ln) {
            $cur .= sprintf("%s BT /%s %.1f Tf 1 0 0 1 %.1f %.1f Tm (%s) Tj ET\n", $txtRgb, $font, $size, $x + $pad, $ty, $esc($ln));
            $ty -= $lineH;
        }
        $x += $cw;
    }
    $y -= $rowH;
    return $rowH;
};

$startPage = static function (bool $first = false) use (&$pages, &$cur, &$y, $H, $M, $W, $win, $esc, $filterText, $rows, $colHeaders, $drawRow): void {
    if ($cur !== '') $pages[] = $cur;
    $cur = '';
    $y = $H - 34;
    if ($first) {
        $cur .= sprintf("0.051 0.478 0.290 rg BT /F2 13 Tf 1 0 0 1 %.1f %.1f Tm (%s) Tj ET\n", $M, $y, $esc($win('REKAP DATA PENDAFTAR PSB — PONDOK PESANTREN ASH-SHIDDIQ')));
        $y -= 15;
        $meta = 'Filter: ' . $filterText . '  |  Total: ' . count($rows) . ' pendaftar  |  Dicetak: ' . date('d/m/Y H:i') . ' WIB';
        $cur .= sprintf("0.35 0.35 0.35 rg BT /F1 8.5 Tf 1 0 0 1 %.1f %.1f Tm (%s) Tj ET\n", $M, $y, $esc($win($meta)));
        $y -= 14;
    }
    $drawRow($colHeaders, true);
};

$startPage(true);
if (empty($rows)) {
    $cur .= sprintf("0.4 0.4 0.4 rg BT /F1 9.5 Tf 1 0 0 1 %.1f %.1f Tm (%s) Tj ET\n", $M, $y - 16, $esc($win('Tidak ada data pendaftaran sesuai filter.')));
} else {
    foreach ($rows as $i => $r) {
        $jalurTxt = $labelJalurExp[$r['jalur'] ?? 'reguler'] ?? ($r['jalur'] ?? '-');
        $cells = [
            (string) ($i + 1),
            (string) $r['nomor_daftar'],
            (string) $r['nama_lengkap'],
            (string) ($r['jenis_kelamin'] ?? '-'),
            (string) ($labelJenjangExp[$r['jenjang']] ?? $r['jenjang']),
            (string) $jalurTxt,
            (string) ($r['gelombang_label'] ?: '-'),
            (string) $r['whatsapp'],
            (string) ($r['asal_sekolah'] ?: '-'),
            statusLabel((string) $r['status']),
            !empty($r['created_at']) ? date('d/m/Y', strtotime($r['created_at'])) : '-',
        ];
        // Estimasi tinggi baris sebelum gambar agar pindah halaman rapi
        $estLines = 1;
        foreach ($cells as $ci => $cv) {
            $estLines = max($estLines, count($wrap($cv, 8.0, $colWidths[$ci] - 8)));
        }
        $estH = $estLines * 10.0 + 8.0;
        if ($y - $estH < $MB) {
            $startPage(false);
        }
        $drawRow($cells, false);
    }
}
if ($cur !== '') $pages[] = $cur;

$np = count($pages);
for ($pi = 0; $pi < $np; $pi++) {
    $pages[$pi] .= sprintf("0.45 0.45 0.45 rg BT /F1 8 Tf 1 0 0 1 %.1f 18 Tm (%s) Tj ET\n", $W - $M - 68, $esc($win('Halaman ' . ($pi + 1) . ' / ' . $np)));
}

$firstPg = 5;
$firstSt = $firstPg + $np;
$objs = [];
$objs[1] = '<< /Type /Catalog /Pages 2 0 R >>';
$kids = [];
for ($i = 0; $i < $np; $i++) $kids[] = ($firstPg + $i) . ' 0 R';
$objs[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . $np . ' >>';
$objs[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
$objs[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
for ($i = 0; $i < $np; $i++) {
    $objs[$firstPg + $i] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 842 595] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents ' . ($firstSt + $i) . ' 0 R >>';
    $objs[$firstSt + $i] = '<< /Length ' . strlen($pages[$i]) . " >>\nstream\n" . $pages[$i] . 'endstream';
}

$pdf = "%PDF-1.4\n";
$offs = [];
ksort($objs);
foreach ($objs as $num => $body) {
    $offs[$num] = strlen($pdf);
    $pdf .= $num . " 0 obj\n" . $body . "\nendobj\n";
}
$xref = strlen($pdf);
$pdf .= "xref\n0 " . (count($objs) + 1) . "\n0000000000 65535 f \n";
for ($i = 1; $i <= count($objs); $i++) {
    $pdf .= sprintf("%010d 00000 n \n", $offs[$i]);
}
$pdf .= "trailer\n<< /Size " . (count($objs) + 1) . " /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF";

while (ob_get_level()) ob_end_clean();
header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="data-psb-' . $dateSlug . '.pdf"');
header('Content-Length: ' . strlen($pdf));
header('Cache-Control: no-store');
echo $pdf;
exit;
