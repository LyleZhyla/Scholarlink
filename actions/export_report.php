<?php
// ✨ SYSTEM REPORTS: preview (html), PDF or Excel (.xlsx)
// Same filters as the Generate Reports window on the Masterlist (GET), see includes/reports.php.
session_start();
require '../includes/db_connect.php';
require '../vendor/autoload.php';
require_once '../includes/reports.php';

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use Dompdf\Dompdf;
use Dompdf\Options;

if (!isset($_SESSION['logged_in']) || !in_array($_SESSION['role'], ['Internal_Admin', 'External_Admin', 'Super_Admin'], true)) {
    http_response_code(403);
    exit('Unauthorized access.');
}

$format = in_array($_GET['format'] ?? '', ['pdf', 'xlsx', 'html'], true) ? $_GET['format'] : 'pdf';
try {
    $report = runReport($pdo, $_GET, $_SESSION['role'], (int) $_SESSION['user_id']);
} catch (RuntimeException $e) {
    http_response_code(400);
    exit($e->getMessage());
}

$generated = date('F j, Y g:i A');
$default_signatory = trim(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? ''));
$filters_line = $report['filters'] ? implode(' · ', $report['filters']) : 'All records';
$total_rows = array_sum(array_map(fn($s) => count($s['rows']), $report['sections']));
$multi = count($report['sections']) > 1 || $report['type'] === 'scholars_per_scholarship' && !$report['scholarship'];
$file_base = 'ScholarLink_' . preg_replace('/[^A-Za-z0-9]+/', '_', $report['title']) . '_' . date('Y-m-d');

if ($format !== 'html') {
    $pdo->prepare("INSERT INTO audit_log (UserID, ActionPerformed, ActionDate, Description, IPAddress) VALUES (?, 'Report Generated', NOW(), ?, ?)")
        ->execute([$_SESSION['user_id'], "Generated \"{$report['title']}\" (" . strtoupper($format) . ", $total_rows rows) — $filters_line", $_SERVER['REMOTE_ADDR'] ?? 'Unknown']);
}

// What a scholarship with no rows has none of
$empty_word = ($report['type'] ?? '') === 'applicants' ? 'applicants' : 'scholars';

// =====================================================================
// EXCEL: clean cross-app .xlsx (LibreOffice Calc, Microsoft Excel, Google Sheets, WPS)
// =====================================================================
if ($format === 'xlsx') {
    $book = new Spreadsheet();
    $book->getProperties()
        ->setCreator('TAU ScholarLink')
        ->setLastModifiedBy($default_signatory ?: 'TAU ScholarLink')
        ->setTitle($report['title'])
        ->setSubject('Tarlac Agricultural University Scholarship Report');
    $book->getDefaultStyle()->getFont()->setName('Arial')->setSize(10);
    $book->getDefaultStyle()->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);
    $book->removeSheetByIndex(0);

    $used_names = ['summary' => true];
    $tabs = [];   // [sheet name, scholarship, rows] for the Summary's list of tabs

    // Tab names: Excel/Calc allow 31 characters, unique, without []:*?/\ — long names are shortened word by word
    $sheet_name = function (string $full) use (&$used_names): string {
        $name = trim(preg_replace('/\s+/', ' ', preg_replace('/[\[\]:*?\/\\\\]/', '', $full))) ?: 'Report';
        $short = ['/\bScholarships?\b/i' => 'Sch.', '/\bPrograms?\b/i' => 'Prog.', '/\bFoundation\b/i' => 'Fdn.', '/\bIncorporated\b/i' => 'Inc.',
                  '/\bPhilippines\b/i' => 'Phil.', '/\bAllowance\b/i' => 'Allow.', '/\bIntegrated\b/i' => 'Integ.', '/\bTraining\b/i' => 'Trng.',
                  '/\bRegular\b/i' => 'Reg.', '/\bAssociation\b/i' => 'Assoc.', '/\bUniversity\b/i' => 'Univ.', '/\bAgriculture\b/i' => 'Agri.',
                  '/\bEducational\b/i' => 'Educ.', '/\bEngineers\b/i' => 'Engrs.', '/\bIncentives?\b/i' => 'Incent.', '/\s+and\s+/i' => ' & '];
        foreach ($short as $pattern => $abbr) {
            if (mb_strlen($name) <= 31) break;
            $name = preg_replace($pattern, $abbr, $name);
        }
        if (mb_strlen($name) > 31) $name = rtrim(mb_substr($name, 0, 30)) . '…';
        $base = $name;
        for ($n = 2; isset($used_names[mb_strtolower($name)]); $n++) $name = rtrim(mb_substr($base, 0, 26)) . " ($n)";
        $used_names[mb_strtolower($name)] = true;
        return $name;
    };

    $center_cols  = ['no', 'sex', 'age', 'college', 'year_level', 'gwa', 'min_gwa', 'units', 'zip', 'status', 'date_applied', 'academic_year', 'semester', 'score', 'slots', 'scholars', 'remaining', 'applicants', 'deadline'];
    $int_cols     = ['no', 'age', 'units', 'slots', 'scholars', 'remaining', 'applicants'];
    $currency_cols = ['award'];
    $decimal_cols  = ['gwa', 'min_gwa', 'score'];
    $col_bounds = [
        'no' => [6, 7], 'sex' => [8, 10], 'age' => [7, 8], 'college' => [9, 11],
        'gwa' => [9, 11], 'min_gwa' => [10, 12], 'units' => [8, 10], 'score' => [10, 12],
        'student_id' => [15, 18], 'year_level' => [12, 15], 'status' => [13, 18],
        'date_applied' => [13, 15], 'deadline' => [13, 15], 'birthdate' => [13, 15],
        'award' => [14, 18], 'contact' => [15, 18], 'zip' => [9, 11],
        'full_name' => [24, 34], 'program' => [24, 36], 'scholarship' => [24, 36],
        'sponsor' => [20, 32], 'email' => [24, 34], 'address' => [26, 42],
        'rejection_reason' => [26, 42], 'multi_grant' => [22, 38], 'programs' => [26, 42],
    ];
    $thin_border_color = 'CBD5E1';

    $sections = $report['sections'] ?: [['title' => $report['title'], 'subtitle' => '', 'prepared_by' => '', 'columns' => [['key' => 'none', 'label' => 'Result']], 'rows' => [], 'scholarship' => null]];
    foreach ($sections as $section) {
        $name = $sheet_name($section['scholarship']['Name'] ?? preg_replace('/^List of (All )?/i', '', explode(' — ', $section['title'])[0]));
        $tabs[] = [$name, $section['scholarship']['Name'] ?? $section['title'], count($section['rows'])];

        $sheet = $book->createSheet();
        $sheet->setTitle($name);
        $sheet->setShowGridlines(true);
        $col_count = max(1, count($section['columns']));
        $last_col = Coordinate::stringFromColumnIndex($col_count);

        // Letterhead block with explicit row heights (prevents collapsed merged rows in LibreOffice Calc)
        $header = [
            ['Republic of the Philippines', 9.5, false, '475569', 16],
            ['TARLAC AGRICULTURAL UNIVERSITY', 14, true, '0B3D2A', 22],
            ['Office of Student Services and Development · Camiling, Tarlac', 9.5, false, '475569', 16],
            ['', 6, false, '475569', 8],
            [mb_strtoupper($section['title']), 12.5, true, '0F172A', 21],
        ];
        if ($section['subtitle'] !== '') $header[] = [$section['subtitle'], 10.5, true, '1E293B', 18];
        $header[] = [$filters_line . '   ·   Generated ' . $generated, 9, false, '64748B', 16];

        $row = 1;
        foreach ($header as [$text, $size, $bold, $rgb, $height]) {
            $sheet->setCellValue("A$row", $text);
            if ($col_count > 1) $sheet->mergeCells("A$row:$last_col$row");
            $sheet->getStyle("A$row")->applyFromArray([
                'font' => ['name' => 'Arial', 'size' => $size, 'bold' => $bold, 'color' => ['rgb' => $rgb]],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            ]);
            $sheet->getRowDimension($row)->setRowHeight($height);
            $row++;
        }
        // Subtle green rule under letterhead
        $sheet->getStyle("A" . ($row - 1) . ":$last_col" . ($row - 1))->getBorders()->getBottom()
            ->setBorderStyle(Border::BORDER_MEDIUM)->getColor()->setRGB('0B3D2A');
        $sheet->getRowDimension($row)->setRowHeight(8);
        $row++;

        // Table Header Row
        $head_row = $row;
        $col_max_lens = [];
        foreach ($section['columns'] as $i => $c) {
            $col_letter = Coordinate::stringFromColumnIndex($i + 1);
            $sheet->setCellValue($col_letter . $row, $c['label']);
            $col_max_lens[$i] = mb_strlen((string) $c['label']);
        }
        $sheet->getStyle("A$head_row:$last_col$head_row")->applyFromArray([
            'font' => ['name' => 'Arial', 'size' => 9.5, 'bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '0B3D2A']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => '0B3D2A']]],
        ]);
        $sheet->getRowDimension($head_row)->setRowHeight(28);

        // Pre-compute clean column widths from actual values before setting row heights
        foreach ($section['rows'] as $r) {
            foreach ($section['columns'] as $i => $c) {
                $len = mb_strlen(trim((string) ($r[$c['key']] ?? '')));
                if ($len > $col_max_lens[$i]) $col_max_lens[$i] = $len;
            }
        }
        $col_widths = [];
        foreach ($section['columns'] as $i => $c) {
            $key = $c['key'];
            [$minW, $maxW] = $col_bounds[$key] ?? [12, 30];
            $measured = max($minW, min($maxW, (int) ceil($col_max_lens[$i] * 1.15) + 4));
            $col_widths[$i] = $measured;
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($i + 1))->setWidth($measured);
        }

        // Data Rows (with typed numerics, clean wrapping, zebra striping, and explicit heights for LibreOffice)
        $data_start = $head_row + 1;
        foreach ($section['rows'] as $idx => $r) {
            $row++;
            $max_lines = 1;
            foreach ($section['columns'] as $i => $c) {
                $key = $c['key'];
                $cell_ref = Coordinate::stringFromColumnIndex($i + 1) . $row;
                $raw = (string) ($r[$key] ?? '');
                $clean_num = str_replace(',', '', trim($raw));

                if (in_array($key, $int_cols, true) && $clean_num !== '' && is_numeric($clean_num)) {
                    $sheet->setCellValueExplicit($cell_ref, (int) $clean_num, DataType::TYPE_NUMERIC);
                    $sheet->getStyle($cell_ref)->getNumberFormat()->setFormatCode('#,##0');
                } elseif (in_array($key, $currency_cols, true) && $clean_num !== '' && is_numeric($clean_num)) {
                    $sheet->setCellValueExplicit($cell_ref, (float) $clean_num, DataType::TYPE_NUMERIC);
                    $sheet->getStyle($cell_ref)->getNumberFormat()->setFormatCode('#,##0.00');
                } elseif (in_array($key, $decimal_cols, true) && $clean_num !== '' && is_numeric($clean_num)) {
                    $sheet->setCellValueExplicit($cell_ref, (float) $clean_num, DataType::TYPE_NUMERIC);
                    $sheet->getStyle($cell_ref)->getNumberFormat()->setFormatCode('0.00');
                } else {
                    $sheet->setCellValueExplicit($cell_ref, $raw, DataType::TYPE_STRING);
                }

                // Estimate wrapped lines so LibreOffice Calc never clips multi-line cells
                $avail = max(8, $col_widths[$i] - 3);
                $lines = 0;
                foreach (explode("\n", $raw) as $seg) {
                    $lines += max(1, (int) ceil(mb_strlen($seg) / $avail));
                }
                if ($lines > $max_lines) $max_lines = $lines;
            }
            $sheet->getRowDimension($row)->setRowHeight(max(20, min(72, $max_lines * 15 + 6)));
            if ($idx % 2 === 1) {
                $sheet->getStyle("A$row:$last_col$row")->getFill()
                    ->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F4F9F6');
            }
        }

        if (!$section['rows']) {
            $row++;
            $sheet->setCellValue("A$row", 'No records match the selected filters.');
            if ($col_count > 1) $sheet->mergeCells("A$row:$last_col$row");
            $sheet->getStyle("A$row:$last_col$row")->applyFromArray([
                'font' => ['italic' => true, 'color' => ['rgb' => '64748B']],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            ]);
            $sheet->getRowDimension($row)->setRowHeight(26);
        }
        $data_end = $row;

        // Data table borders & per-column horizontal alignment (applied by range for speed & compact XML)
        if ($data_end >= $data_start) {
            $sheet->getStyle("A$data_start:$last_col$data_end")->applyFromArray([
                'font' => ['name' => 'Arial', 'size' => 9.5, 'color' => ['rgb' => '0F172A']],
                'alignment' => ['vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
                'borders' => [
                    'allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => $thin_border_color]],
                    'outline'    => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['rgb' => '0B3D2A']],
                ],
            ]);
            foreach ($section['columns'] as $i => $c) {
                $col_letter = Coordinate::stringFromColumnIndex($i + 1);
                $align = in_array($c['key'], $currency_cols, true)
                    ? Alignment::HORIZONTAL_RIGHT
                    : (in_array($c['key'], $center_cols, true) ? Alignment::HORIZONTAL_CENTER : Alignment::HORIZONTAL_LEFT);
                $sheet->getStyle("{$col_letter}{$data_start}:{$col_letter}{$data_end}")
                    ->getAlignment()->setHorizontal($align);
            }
        }

        // Enable AutoFilter & freeze header row
        if ($section['rows']) {
            $sheet->setAutoFilter("A$head_row:$last_col$data_end");
        }
        $sheet->freezePane('A' . ($head_row + 1));

        // Clean Total & Signatory Footer
        $row += 2;
        $sheet->setCellValue("A$row", 'Total Records: ' . number_format(count($section['rows'])));
        if ($col_count > 1) $sheet->mergeCells("A$row:" . Coordinate::stringFromColumnIndex(min(3, $col_count)) . $row);
        $sheet->getStyle("A$row")->applyFromArray([
            'font' => ['name' => 'Arial', 'size' => 10, 'bold' => true, 'color' => ['rgb' => '0B3D2A']],
        ]);
        $sheet->getRowDimension($row)->setRowHeight(20);

        $row += 2;
        $sheet->setCellValue("A$row", 'Prepared by:');
        $sheet->getStyle("A$row")->getFont()->setSize(9.5)->getColor()->setRGB('475569');
        $sheet->getRowDimension($row)->setRowHeight(16);

        $sig_row = $row + 2;
        $sig_end = Coordinate::stringFromColumnIndex(min(3, $col_count));
        $sheet->setCellValue("A$sig_row", $section['prepared_by'] ?: $default_signatory);
        if ($col_count > 1) $sheet->mergeCells("A$sig_row:$sig_end$sig_row");
        $sheet->getStyle("A$sig_row:$sig_end$sig_row")->applyFromArray([
            'font' => ['name' => 'Arial', 'size' => 10, 'bold' => true, 'color' => ['rgb' => '0F172A']],
            'borders' => ['top' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => '0F172A']]],
        ]);
        $sheet->getRowDimension($sig_row)->setRowHeight(20);

        if (count($sections) > 1) {
            $back_row = $sig_row + 2;
            $sheet->setCellValue("A$back_row", '← Back to Summary');
            $sheet->getCell("A$back_row")->getHyperlink()->setUrl("sheet://'Summary'!A1");
            $sheet->getStyle("A$back_row")->getFont()->setUnderline(true)->setBold(true)->getColor()->setRGB('1D4ED8');
            $sheet->getRowDimension($back_row)->setRowHeight(18);
        }

        // Cross-app Print / Page Setup (setFitToPage(true) is required for LibreOffice Calc!)
        $setup = $sheet->getPageSetup();
        $setup->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)
              ->setPaperSize($col_count > 11 ? PageSetup::PAPERSIZE_LEGAL : PageSetup::PAPERSIZE_A4)
              ->setFitToPage(true)
              ->setFitToWidth(1)
              ->setFitToHeight(0)
              ->setHorizontalCentered(true)
              ->setRowsToRepeatAtTopByStartAndEnd($head_row, $head_row);
        $sheet->getPageMargins()->setTop(0.45)->setBottom(0.45)->setLeft(0.35)->setRight(0.35)->setHeader(0.2)->setFooter(0.2);
        $sheet->getHeaderFooter()->setOddFooter('&LTAU ScholarLink · ' . str_replace('&', '&&', $section['title']) . '&RPage &P of &N');
    }

    if ($report['summary'] || !empty($report['empty_scholarships']) || count($sections) > 1) {
        $sum = $book->createSheet();
        $sum->setTitle('Summary');
        $sum->setShowGridlines(true);

        $sum_cols = count($sections) > 1 ? 'C' : 'B';
        $sum->setCellValue('A1', 'TARLAC AGRICULTURAL UNIVERSITY — REPORT SUMMARY');
        $sum->mergeCells("A1:{$sum_cols}1");
        $sum->getStyle("A1:{$sum_cols}1")->applyFromArray([
            'font' => ['name' => 'Arial', 'size' => 13, 'bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '0B3D2A']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_LEFT, 'vertical' => Alignment::VERTICAL_CENTER, 'indent' => 1],
        ]);
        $sum->getRowDimension(1)->setRowHeight(28);

        $sum->setCellValue('A2', mb_strtoupper($report['title']));
        $sum->mergeCells("A2:{$sum_cols}2");
        $sum->getStyle("A2:{$sum_cols}2")->applyFromArray([
            'font' => ['name' => 'Arial', 'size' => 10.5, 'bold' => true, 'color' => ['rgb' => '0F172A']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F1F5F9']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_LEFT, 'vertical' => Alignment::VERTICAL_CENTER, 'indent' => 1],
        ]);
        $sum->getRowDimension(2)->setRowHeight(22);

        $sum->setCellValue('A3', $filters_line . '   ·   Total records: ' . number_format($total_rows) . '   ·   Generated ' . $generated);
        $sum->mergeCells("A3:{$sum_cols}3");
        $sum->getStyle("A3:{$sum_cols}3")->applyFromArray([
            'font' => ['name' => 'Arial', 'size' => 9, 'color' => ['rgb' => '475569']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_LEFT, 'vertical' => Alignment::VERTICAL_CENTER, 'indent' => 1],
            'borders' => ['bottom' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['rgb' => '0B3D2A']]],
        ]);
        $sum->getRowDimension(3)->setRowHeight(19);
        $sum->getRowDimension(4)->setRowHeight(10);

        $r = 5;
        $max_a = 38;
        $max_c = 22;

        // One tab per scholarship: list them, each name opens its tab
        if (count($sections) > 1) {
            $sum->setCellValue("A$r", 'Scholarship (click to open tab)');
            $sum->setCellValue("B$r", 'Records');
            $sum->setCellValue("C$r", 'Sheet Tab');
            $sum->getStyle("A$r:C$r")->applyFromArray([
                'font' => ['name' => 'Arial', 'size' => 9.5, 'bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '0B3D2A']],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_LEFT, 'vertical' => Alignment::VERTICAL_CENTER],
            ]);
            $sum->getStyle("B$r")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
            $sum->getRowDimension($r)->setRowHeight(24);
            $start = $r;
            foreach ($tabs as $idx => [$tab, $full, $count]) {
                $r++;
                $sum->setCellValueExplicit("A$r", $full, DataType::TYPE_STRING);
                $sum->getCell("A$r")->getHyperlink()->setUrl("sheet://'" . str_replace("'", "''", $tab) . "'!A1");
                $sum->getStyle("A$r")->getFont()->setUnderline(true)->getColor()->setRGB('1D4ED8');
                $sum->setCellValueExplicit("B$r", (int) $count, DataType::TYPE_NUMERIC);
                $sum->getStyle("B$r")->getNumberFormat()->setFormatCode('#,##0');
                $sum->getStyle("B$r")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
                $sum->setCellValueExplicit("C$r", $tab, DataType::TYPE_STRING);
                $sum->getStyle("C$r")->getFont()->getColor()->setRGB('475569');
                $sum->getRowDimension($r)->setRowHeight(20);
                if ($idx % 2 === 1) {
                    $sum->getStyle("A$r:C$r")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F4F9F6');
                }
                $max_a = max($max_a, mb_strlen($full) + 4);
                $max_c = max($max_c, mb_strlen($tab) + 4);
            }
            $r++;
            $sum->setCellValue("A$r", 'Total Across All Scholarships');
            $sum->setCellValueExplicit("B$r", (int) $total_rows, DataType::TYPE_NUMERIC);
            $sum->setCellValue("C$r", count($tabs) . ' sheet(s)');
            $sum->getStyle("A$r:C$r")->applyFromArray([
                'font' => ['bold' => true, 'color' => ['rgb' => '0B3D2A']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'E2EFDA']],
            ]);
            $sum->getStyle("B$r")->getNumberFormat()->setFormatCode('#,##0');
            $sum->getStyle("B$r")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
            $sum->getRowDimension($r)->setRowHeight(22);
            $sum->getStyle("A$start:C$r")->getBorders()->applyFromArray([
                'allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => $thin_border_color]],
                'outline'    => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['rgb' => '0B3D2A']],
            ]);
            $r += 2;
        }

        foreach ($report['summary'] as $dimension => $counts) {
            $sum->setCellValue("A$r", "By $dimension");
            $sum->setCellValue("B$r", 'Count');
            $sum->getStyle("A$r:B$r")->applyFromArray([
                'font' => ['name' => 'Arial', 'size' => 9.5, 'bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '198754']],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_LEFT, 'vertical' => Alignment::VERTICAL_CENTER],
            ]);
            $sum->getStyle("B$r")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
            $sum->getRowDimension($r)->setRowHeight(23);
            $start = $r;
            $idx = 0;
            foreach ($counts as $value => $count) {
                $r++;
                $val_str = (string) $value;
                $sum->setCellValueExplicit("A$r", $val_str, DataType::TYPE_STRING);
                $sum->setCellValueExplicit("B$r", (int) $count, DataType::TYPE_NUMERIC);
                $sum->getStyle("B$r")->getNumberFormat()->setFormatCode('#,##0');
                $sum->getStyle("B$r")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
                $sum->getRowDimension($r)->setRowHeight(19);
                if ($idx % 2 === 1) {
                    $sum->getStyle("A$r:B$r")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F4F9F6');
                }
                $max_a = max($max_a, mb_strlen($val_str) + 4);
                $idx++;
            }
            $r++;
            $sum->setCellValue("A$r", 'Total');
            $sum->setCellValueExplicit("B$r", (int) array_sum($counts), DataType::TYPE_NUMERIC);
            $sum->getStyle("A$r:B$r")->applyFromArray([
                'font' => ['bold' => true, 'color' => ['rgb' => '0B3D2A']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'E2EFDA']],
            ]);
            $sum->getStyle("B$r")->getNumberFormat()->setFormatCode('#,##0');
            $sum->getStyle("B$r")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
            $sum->getRowDimension($r)->setRowHeight(21);
            $sum->getStyle("A$start:B$r")->getBorders()->applyFromArray([
                'allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => $thin_border_color]],
                'outline'    => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['rgb' => '198754']],
            ]);
            $r += 2;
        }

        if (!empty($report['empty_scholarships'])) {
            $sum->setCellValue("A$r", 'Scholarships with no ' . $empty_word . ' for these filters (' . count($report['empty_scholarships']) . ')');
            $sum->mergeCells("A$r:{$sum_cols}$r");
            $sum->getStyle("A$r:{$sum_cols}$r")->applyFromArray([
                'font' => ['bold' => true, 'size' => 9.5, 'color' => ['rgb' => '475569']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F8FAFC']],
            ]);
            $sum->getRowDimension($r)->setRowHeight(21);
            foreach ($report['empty_scholarships'] as $ename) {
                $r++;
                $sum->setCellValueExplicit("A$r", '• ' . $ename, DataType::TYPE_STRING);
                $sum->getStyle("A$r")->getFont()->setSize(9)->getColor()->setRGB('64748B');
                $sum->getRowDimension($r)->setRowHeight(18);
                $max_a = max($max_a, mb_strlen($ename) + 6);
            }
        }

        $sum->getColumnDimension('A')->setWidth(min(56, max(36, $max_a)));
        $sum->getColumnDimension('B')->setWidth(14);
        if (count($sections) > 1) $sum->getColumnDimension('C')->setWidth(min(34, max(20, $max_c)));
        $sum->freezePane('A5');

        $sum_setup = $sum->getPageSetup();
        $sum_setup->setOrientation(PageSetup::ORIENTATION_PORTRAIT)
                  ->setPaperSize(PageSetup::PAPERSIZE_A4)
                  ->setFitToPage(true)
                  ->setFitToWidth(1)
                  ->setFitToHeight(0)
                  ->setHorizontalCentered(true);
        $sum->getPageMargins()->setTop(0.5)->setBottom(0.5)->setLeft(0.5)->setRight(0.5);
        $sum->getHeaderFooter()->setOddFooter('&LTAU ScholarLink · Summary&RPage &P of &N');

        if (count($sections) > 1) $book->setIndexByName('Summary', 0);
    }
    $book->setActiveSheetIndex(0);

    while (ob_get_level() > 0) ob_end_clean();
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $file_base . '.xlsx"');
    header('Cache-Control: max-age=0');
    (new Xlsx($book))->save('php://output');
    exit();
}

// =====================================================================
// PDF / HTML PREVIEW: same page; each scholarship starts on a new page for "all scholarships"
// =====================================================================
$e = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$logo_path = __DIR__ . '/../assets/img/tau_logo.png';
$logo = is_file($logo_path) ? 'data:image/png;base64,' . base64_encode(file_get_contents($logo_path)) : '';
$max_cols = max(1, ...array_map(fn($s) => count($s['columns']), $report['sections'] ?: [['columns' => []]]));
$font = $max_cols > 12 ? 6.5 : ($max_cols > 9 ? 7.5 : 8.5);
$preview = $format === 'html';

ob_start(); ?>
<!DOCTYPE html>
<html><head><meta charset="utf-8"><title><?= $e($report['title']) ?></title><style>
    @page { margin: 28px 30px 40px; }
    body { font-family: DejaVu Sans, Arial, sans-serif; font-size: <?= $font ?>pt; color: #111; <?= $preview ? 'background:#e2e8f0; margin:0; padding:20px;' : '' ?> }
    <?php if ($preview): ?>.sheet { background: #fff; max-width: 1100px; margin: 0 auto 20px; padding: 28px 30px; box-shadow: 0 4px 20px rgba(0,0,0,0.12); }<?php endif; ?>
    .letterhead { text-align: center; border-bottom: 2px solid #0b3d2a; padding-bottom: 6px; margin-bottom: 8px; position: relative; }
    .letterhead img { height: 46px; <?= $preview ? 'position:absolute; left:0; top:0;' : 'float:left;' ?> }
    .letterhead .rp { font-size: 8pt; } .letterhead .uni { font-size: 13pt; font-weight: bold; color: #0b3d2a; } .letterhead .office { font-size: 8pt; }
    h1 { font-size: 12pt; text-align: center; margin: 6px 0 2px; text-transform: uppercase; }
    .subtitle { text-align: center; font-size: 10pt; font-weight: bold; margin-bottom: 2px; }
    .filters { text-align: center; font-size: 7.5pt; color: #555; margin-bottom: 8px; }
    table.data { width: 100%; border-collapse: collapse; }
    table.data th { background: #0b3d2a; color: #fff; padding: 4px 3px; border: 0.5px solid #0b3d2a; font-size: <?= $font ?>pt; }
    table.data td { border: 0.5px solid #999; padding: 3px; vertical-align: top; }
    table.data tr:nth-child(even) td { background: #f3f8f5; }
    .total { margin-top: 6px; font-weight: bold; }
    .summary { margin-top: 14px; page-break-inside: avoid; }
    .summary h2 { font-size: 10pt; margin: 0 0 4px; }
    .summary table { border-collapse: collapse; margin: 0 10px 8px 0; display: inline-table; vertical-align: top; }
    .summary th { background: #198754; color: #fff; padding: 3px 8px; text-align: left; font-size: 7.5pt; }
    .summary td { border: 0.5px solid #bbb; padding: 2px 8px; font-size: 7.5pt; }
    .signature { margin-top: 22px; width: 240px; }
    .signature .line { border-top: 1px solid #111; margin-top: 26px; padding-top: 2px; font-weight: bold; }
    .page-break { page-break-after: always; }
</style></head><body>
<?php
$letterhead = fn() => '<div class="letterhead">' . ($logo ? '<img src="' . $logo . '">' : '')
    . '<div class="rp">Republic of the Philippines</div><div class="uni">TARLAC AGRICULTURAL UNIVERSITY</div>'
    . '<div class="office">Office of Student Services and Development · Camiling, Tarlac</div></div>';

if (!$report['sections']): ?>
    <div class="sheet"><?= $letterhead() ?><h1><?= $e($report['title']) ?></h1>
        <div class="filters"><?= $e($filters_line) ?> · Generated <?= $e($generated) ?></div>
        <p style="text-align:center;padding:20px">No records match the selected filters.</p></div>
<?php endif;

foreach ($report['sections'] as $i => $section): $cols = count($section['columns']); ?>
    <div class="sheet <?= $i < count($report['sections']) - 1 || $report['summary'] ? 'page-break' : '' ?>">
        <?= $letterhead() ?>
        <h1><?= $e($section['title']) ?></h1>
        <?php if ($section['subtitle'] !== ''): ?><div class="subtitle"><?= $e($section['subtitle']) ?></div><?php endif; ?>
        <div class="filters"><?= $e($filters_line) ?> · <?= $e($section['format']) ?> · Generated <?= $e($generated) ?></div>
        <table class="data">
            <thead><tr><?php foreach ($section['columns'] as $c): ?><th><?= $e($c['label']) ?></th><?php endforeach; ?></tr></thead>
            <tbody>
                <?php foreach ($section['rows'] as $r): ?>
                    <tr><?php foreach ($section['columns'] as $c): ?><td><?= $e($r[$c['key']] ?? '') ?></td><?php endforeach; ?></tr>
                <?php endforeach; ?>
                <?php if (!$section['rows']): ?><tr><td colspan="<?= $cols ?>" style="text-align:center;padding:12px">No records match the selected filters.</td></tr><?php endif; ?>
            </tbody>
        </table>
        <div class="total">Total: <?= count($section['rows']) ?></div>
        <div class="signature">Prepared by:<div class="line"><?= $e($section['prepared_by'] ?: $default_signatory) ?></div></div>
    </div>
<?php endforeach; ?>

<?php if ($report['summary'] || !empty($report['empty_scholarships'])): ?>
    <div class="sheet">
        <?php if ($multi || $report['sections']): ?><?= $multi ? $letterhead() . '<h1>Summary — ' . $e($report['title']) . '</h1><div class="filters">' . $e($filters_line) . ' · Total records: ' . $total_rows . '</div>' : '' ?><?php endif; ?>
        <div class="summary">
            <?php if (!$multi): ?><h2>Summary</h2><?php endif; ?>
            <?php foreach ($report['summary'] as $dimension => $counts): ?>
                <table>
                    <tr><th>By <?= $e($dimension) ?></th><th>Count</th></tr>
                    <?php foreach ($counts as $value => $count): ?><tr><td><?= $e($value) ?></td><td style="text-align:right"><?= $count ?></td></tr><?php endforeach; ?>
                    <tr><td><b>Total</b></td><td style="text-align:right"><b><?= array_sum($counts) ?></b></td></tr>
                </table>
            <?php endforeach; ?>
        </div>
        <?php if (!empty($report['empty_scholarships'])): ?>
            <p style="font-size:7.5pt;color:#555;margin-top:10px"><b>Scholarships with no <?= $e($empty_word) ?> for these filters (<?= count($report['empty_scholarships']) ?>):</b> <?= $e(implode(', ', $report['empty_scholarships'])) ?></p>
        <?php endif; ?>
    </div>
<?php endif; ?>
</body></html>
<?php
$html = ob_get_clean();

if ($preview) {
    // Single-column sections lose their page break gap in the browser, so the .sheet cards carry it
    echo $html;
    exit();
}

$options = new Options();
$options->set('isRemoteEnabled', false);
$options->set('defaultFont', 'DejaVu Sans');
$dompdf = new Dompdf($options);
$dompdf->loadHtml($html, 'UTF-8');
$dompdf->setPaper($max_cols > 12 ? 'legal' : 'A4', 'landscape');
$dompdf->render();
$dompdf->getCanvas()->page_text(30, $dompdf->getCanvas()->get_height() - 28, "ScholarLink · " . $report['title'] . " · Page {PAGE_NUM} of {PAGE_COUNT}", null, 7, [0.4, 0.4, 0.4]);
$dompdf->stream($file_base . '.pdf', ['Attachment' => ($_GET['download'] ?? '0') === '1']);
