<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use Carbon\Carbon;
use ZipArchive;
use DOMDocument;
use DOMXPath;
use DOMElement;

class ProjectExportController extends Controller
{
    /**
     * 1. Export Annex B: LOB.xlsx
     */
   /**
     * 1. Export Annex B: LOB.xlsx
     * - Writes Province & City/Municipality into Column C (C9, C10)
     * - Updates Row 12 with the Project Name
     * - Dynamically scales rows so N beneficiaries = N exact rows
     */
    public function exportLob($id)
    {
        [$project, $beneficiaries] = $this->loadProjectAndBeneficiaries($id);
        $templatePath = $this->resolveTemplate('LOB.xlsx');

        if ($templatePath) {
            $spreadsheet = IOFactory::load($templatePath);
            $sheet = $spreadsheet->getActiveSheet();

            // Locate header row containing "First Name" in Column B (usually row 14)
            $headerRow = 14;
            for ($r = 1; $r <= 25; $r++) {
                $val = strtolower(trim((string) $sheet->getCell("B{$r}")->getValue()));
                if (str_contains($val, 'first name')) {
                    $headerRow = $r;
                    break;
                }
            }

            // Fill Province & City/Municipality in Column C (never Column B), and replace IA NAME row
            for ($r = 1; $r < $headerRow; $r++) {
                $labelA = strtolower(trim((string) $sheet->getCell("A{$r}")->getValue()));
                if (str_contains($labelA, 'province')) {
                    $sheet->setCellValue("C{$r}", strtoupper($project->province));
                } elseif (str_contains($labelA, 'city') || str_contains($labelA, 'municipality')) {
                    $sheet->setCellValue("C{$r}", strtoupper($project->location));
                } elseif (str_contains($labelA, 'ia name')) {
                    $sheet->setCellValue("A{$r}", 'PROJECT NAME: ' . strtoupper($project->project_name));
                }
            }

            $startRow   = $headerRow + 1;
            $highestRow = $sheet->getHighestRow();
            $neededRows = max(1, $beneficiaries->count());

            // Check if there is a footer/signatory row below the data block
            $footerRow = null;
            for ($r = $startRow; $r <= $highestRow; $r++) {
                for ($c = 1; $c <= 6; $c++) {
                    $col = Coordinate::stringFromColumnIndex($c);
                    $val = strtolower(trim((string) $sheet->getCell("{$col}{$r}")->getValue()));
                    if (str_contains($val, 'prepared by') || str_contains($val, 'certified') || str_contains($val, 'submitted by')) {
                        $footerRow = $r;
                        break 2;
                    }
                }
            }

            // Dynamically scale rows so N beneficiaries = N exact rows
            if ($footerRow !== null) {
                $spacerRows    = 2;
                $existingSlots = max(1, ($footerRow - $spacerRows) - $startRow);

                if ($neededRows < $existingSlots) {
                    $sheet->removeRow($startRow + $neededRows, $existingSlots - $neededRows);
                } elseif ($neededRows > $existingSlots) {
                    $sheet->insertNewRowBefore($footerRow - $spacerRows, $neededRows - $existingSlots);
                }
            } else {
                $existingSlots = max(1, $highestRow - $startRow + 1);
                if ($neededRows < $existingSlots) {
                    $sheet->removeRow($startRow + $neededRows, $existingSlots - $neededRows);
                }
            }

            $templateRowHeight = $sheet->getRowDimension($startRow)->getRowHeight();

            foreach ($beneficiaries as $idx => $b) {
                $r = $startRow + $idx;
                if ($r > $startRow) {
                    $sheet->duplicateStyle($sheet->getStyle("A{$startRow}:AA{$startRow}"), "A{$r}:AA{$r}");
                    if ($templateRowHeight > 0) {
                        $sheet->getRowDimension($r)->setRowHeight($templateRowHeight);
                    }
                }

                $bDate = $b->birthdate ? Carbon::parse($b->birthdate)->format('Y/m/d') : '';

                $sheet->setCellValue("A{$r}", $idx + 1);
                $sheet->setCellValue("B{$r}", $b->first_name);
                $sheet->setCellValue("C{$r}", $b->middle_name);
                $sheet->setCellValue("D{$r}", $b->last_name);
                $sheet->setCellValue("E{$r}", $b->extension_name);
                $sheet->setCellValue("F{$r}", $bDate);
                $sheet->setCellValue("G{$r}", $b->barangay);
                $sheet->setCellValue("H{$r}", $b->city_municipality);
                $sheet->setCellValue("I{$r}", $b->province);
                $sheet->setCellValue("J{$r}", $b->district);
                $sheet->setCellValue("K{$r}", $b->id_type);
                $sheet->setCellValue("L{$r}", $b->id_number);
                $sheet->setCellValue("M{$r}", $b->contact_number);
                $sheet->setCellValue("N{$r}", $b->epayment_account);
                $sheet->setCellValue("O{$r}", $b->beneficiary_type ?: 'TUPAD');
                $sheet->setCellValue("P{$r}", $b->is_4ps ?: 'NO');
                $sheet->setCellValue("Q{$r}", $b->exited_4ps ?: 'NO');
                $sheet->setCellValue("R{$r}", $b->occupation);
                $sheet->setCellValue("S{$r}", $b->sex);
                $sheet->setCellValue("T{$r}", $b->civil_status);
                $sheet->setCellValue("U{$r}", (int) $b->age);
                $sheet->setCellValue("V{$r}", (float) $b->avg_monthly_income);
                $sheet->setCellValue("W{$r}", $b->dependent_name);
                $sheet->setCellValue("X{$r}", $b->interested_wage_employment ?: 'YES');
                $sheet->setCellValue("Y{$r}", $b->skills_training ?: 'NONE');
                $sheet->setCellValue("Z{$r}", (float) $b->wage);
                $sheet->setCellValue("AA{$r}", (float) $b->ppe);
            }

            $newHighestRow = $sheet->getHighestRow();
            $sheet->getPageSetup()->setPrintArea("A1:AA{$newHighestRow}");
        } else {
            $spreadsheet = new Spreadsheet();
            $sheet = $spreadsheet->getActiveSheet();
            $sheet->setTitle('LOB');

            $sheet->setCellValue('A1', 'Annex B - Profile of TUPAD Beneficiaries');
            $sheet->setCellValue('A2', 'Project: ' . $project->project_name);
            $sheet->setCellValue('A3', 'Province: ' . $project->province . ' | Location: ' . $project->location);

            $headers = [
                'No.', 'First Name', 'Middle Name', 'Last Name', 'Extension Name',
                'Birthdate (YYYY/MM/DD)', 'Brgy.', 'City/Municipality', 'Province', 'District',
                'Type of ID', 'ID No.', 'Contact No.', 'E-payment/Account No.', 'Type of Beneficiary',
                '4Ps Beneficiary', '4Ps Exited', 'Occupation', 'Sex', 'Civil Status',
                'Age', 'Average Monthly Income', 'Dependent', 'Interested in Wage Employment',
                'Skills Training Needed', 'Wage', 'PPE'
            ];
            $sheet->fromArray($headers, null, 'A5');
            $sheet->getStyle('A5:AA5')->getFont()->setBold(true);
            $startRow = 6;

            foreach ($beneficiaries as $idx => $b) {
                $r = $startRow + $idx;
                $bDate = $b->birthdate ? Carbon::parse($b->birthdate)->format('Y/m/d') : '';

                $sheet->setCellValue("A{$r}", $idx + 1);
                $sheet->setCellValue("B{$r}", $b->first_name);
                $sheet->setCellValue("C{$r}", $b->middle_name);
                $sheet->setCellValue("D{$r}", $b->last_name);
                $sheet->setCellValue("E{$r}", $b->extension_name);
                $sheet->setCellValue("F{$r}", $bDate);
                $sheet->setCellValue("G{$r}", $b->barangay);
                $sheet->setCellValue("H{$r}", $b->city_municipality);
                $sheet->setCellValue("I{$r}", $b->province);
                $sheet->setCellValue("J{$r}", $b->district);
                $sheet->setCellValue("K{$r}", $b->id_type);
                $sheet->setCellValue("L{$r}", $b->id_number);
                $sheet->setCellValue("M{$r}", $b->contact_number);
                $sheet->setCellValue("N{$r}", $b->epayment_account);
                $sheet->setCellValue("O{$r}", $b->beneficiary_type ?: 'TUPAD');
                $sheet->setCellValue("P{$r}", $b->is_4ps ?: 'NO');
                $sheet->setCellValue("Q{$r}", $b->exited_4ps ?: 'NO');
                $sheet->setCellValue("R{$r}", $b->occupation);
                $sheet->setCellValue("S{$r}", $b->sex);
                $sheet->setCellValue("T{$r}", $b->civil_status);
                $sheet->setCellValue("U{$r}", (int) $b->age);
                $sheet->setCellValue("V{$r}", (float) $b->avg_monthly_income);
                $sheet->setCellValue("W{$r}", $b->dependent_name);
                $sheet->setCellValue("X{$r}", $b->interested_wage_employment ?: 'YES');
                $sheet->setCellValue("Y{$r}", $b->skills_training ?: 'NONE');
                $sheet->setCellValue("Z{$r}", (float) $b->wage);
                $sheet->setCellValue("AA{$r}", (float) $b->ppe);
            }
        }

        $filename = 'LOB_' . $this->slugName($project->project_name) . '.xlsx';
        return $this->downloadSpreadsheet($spreadsheet, $filename);
    }

    /**
     * 2. Export Annex A: GSIS.xlsx
     * - Dynamically scales rows so N beneficiaries = N exact rows (e.g., 10 beneficiaries = 10 rows)
     * - Pulls the Signatories block directly underneath the last beneficiary row
     */
    public function exportGsis($id)
    {
        [$project, $beneficiaries] = $this->loadProjectAndBeneficiaries($id);
        $templatePath = $this->resolveTemplate('GSIS.xlsx');

        if ($templatePath) {
            $spreadsheet = IOFactory::load($templatePath);
            $sheet = $spreadsheet->getActiveSheet();

            $headerRow = 15;
            for ($r = 1; $r <= 25; $r++) {
                $val = strtolower(trim((string) $sheet->getCell("B{$r}")->getValue()));
                if (str_contains($val, 'first name')) {
                    $headerRow = $r;
                    break;
                }
            }

            if (!empty($project->period_coverage)) {
                $sheet->setCellValue('C12', $project->period_coverage);
            }

            $startRow = $headerRow + 1;

            // Locate the "Prepared By:" signatory footer row
            $highestRow = $sheet->getHighestRow();
            $footerRow  = null;
            for ($r = $startRow; $r <= $highestRow; $r++) {
                for ($c = 1; $c <= 6; $c++) {
                    $col = Coordinate::stringFromColumnIndex($c);
                    $val = strtolower(trim((string) $sheet->getCell("{$col}{$r}")->getValue()));
                    if (str_contains($val, 'prepared by')) {
                        $footerRow = $r;
                        break 2;
                    }
                }
            }

            $neededRows = max(1, $beneficiaries->count());

            // Dynamically trim or expand rows between $startRow and $footerRow (leaving 2 blank spacer rows)
            if ($footerRow !== null) {
                $spacerRows    = 2;
                $existingSlots = max(1, ($footerRow - $spacerRows) - $startRow);

                if ($neededRows < $existingSlots) {
                    $removeCount = $existingSlots - $neededRows;
                    $sheet->removeRow($startRow + $neededRows, $removeCount);
                    $footerRow -= $removeCount;
                } elseif ($neededRows > $existingSlots) {
                    $extra = $neededRows - $existingSlots;
                    $sheet->insertNewRowBefore($footerRow - $spacerRows, $extra);
                    $footerRow += $extra;
                }
            }

            $templateRowHeight = $sheet->getRowDimension($startRow)->getRowHeight();

            foreach ($beneficiaries as $idx => $b) {
                $r = $startRow + $idx;
                if ($r > $startRow) {
                    $sheet->duplicateStyle($sheet->getStyle("A{$startRow}:M{$startRow}"), "A{$r}:M{$r}");
                    if ($templateRowHeight > 0) {
                        $sheet->getRowDimension($r)->setRowHeight($templateRowHeight);
                    }
                }

                $bDate = $b->birthdate ? Carbon::parse($b->birthdate)->format('Y/m/d') : '';

                $sheet->setCellValue("A{$r}", $idx + 1);
                $sheet->setCellValue("B{$r}", $b->first_name);
                $sheet->setCellValue("C{$r}", $b->middle_name);
                $sheet->setCellValue("D{$r}", $b->last_name);
                $sheet->setCellValue("E{$r}", $b->extension_name);
                $sheet->setCellValue("F{$r}", $bDate);
                $sheet->setCellValue("G{$r}", (int) $b->age);
                $sheet->setCellValue("H{$r}", $b->barangay);
                $sheet->setCellValue("I{$r}", $b->city_municipality);
                $sheet->setCellValue("J{$r}", $b->province);
                $sheet->setCellValue("K{$r}", $b->district);
                $sheet->setCellValue("L{$r}", $b->dependent_name);
                $sheet->setCellValue("M{$r}", 'UNEMPLOYED/SELF-EMPLOYED WORKERS');
            }

            // Apply Editable GSIS Signatories
            $sig = $this->getProjectSignatories($project)['gsis'];
            $newHighestRow = $sheet->getHighestRow();
            $sigSearchStart = $footerRow !== null ? max(1, $footerRow - 2) : max(1, $newHighestRow - 30);
            $this->replaceExcelSignatories($sheet, $sigSearchStart, $newHighestRow, [
                'leah a. bidua'            => strtoupper($sig['prepared_name']),
                'leo iii'                  => $sig['prepared_desig'],
                'shirley ann b. nebrija'   => strtoupper($sig['submitted_name']),
                'sr. leo/nlfo - caretaker' => $sig['submitted_desig'],
            ]);

            // Update print area so it doesn't print 30 blank pages
            $sheet->getPageSetup()->setPrintArea("A1:M{$newHighestRow}");
        } else {
            $spreadsheet = new Spreadsheet();
            $sheet = $spreadsheet->getActiveSheet();
            $sheet->setTitle('GSIS');

            $sheet->setCellValue('A1', 'ANNEX A - ENROLLMENT FORM TO GROUP PERSONAL ACCIDENT INSURANCE (GSIS)');
            $sheet->setCellValue('A2', "DOLE's Program: TULONG PANGHANAPBUHAY SA ATING DISADVANTAGE/WORKERS - TUPAD");
            $sheet->setCellValue('A3', 'Name of Employer: Department of Labor and Employment - REGIONAL OFFICE VIII');
            $sheet->setCellValue('A4', 'Period of Coverage: ' . ($project->period_coverage ?: 'N/A'));

            $headers = [
                'S/No.', 'First Name', 'Middle Name', 'Surname', 'Extension Name',
                'Date of Birth', 'Age', 'Barangay', 'City/Municipality', 'Province',
                'District', 'Dependent Name', 'Remarks'
            ];
            $sheet->fromArray($headers, null, 'A6');
            $sheet->getStyle('A6:M6')->getFont()->setBold(true);
            $startRow = 7;

            foreach ($beneficiaries as $idx => $b) {
                $r = $startRow + $idx;
                $bDate = $b->birthdate ? Carbon::parse($b->birthdate)->format('Y/m/d') : '';

                $sheet->setCellValue("A{$r}", $idx + 1);
                $sheet->setCellValue("B{$r}", $b->first_name);
                $sheet->setCellValue("C{$r}", $b->middle_name);
                $sheet->setCellValue("D{$r}", $b->last_name);
                $sheet->setCellValue("E{$r}", $b->extension_name);
                $sheet->setCellValue("F{$r}", $bDate);
                $sheet->setCellValue("G{$r}", (int) $b->age);
                $sheet->setCellValue("H{$r}", $b->barangay);
                $sheet->setCellValue("I{$r}", $b->city_municipality);
                $sheet->setCellValue("J{$r}", $b->province);
                $sheet->setCellValue("K{$r}", $b->district);
                $sheet->setCellValue("L{$r}", $b->dependent_name);
                $sheet->setCellValue("M{$r}", 'UNEMPLOYED/SELF-EMPLOYED WORKERS');
            }
        }

        $filename = 'GSIS_' . $this->slugName($project->project_name) . '.xlsx';
        return $this->downloadSpreadsheet($spreadsheet, $filename);
    }

    /**
     * 3. Export TUPAD Work Program (workprogram.xlsx)
     * - Dynamically scales rows so N barangays = N exact rows (e.g., 2 barangays = 2 rows)
     * - Pulls the TOTAL row and Signatories directly underneath the last barangay row
     */
    public function exportWorkProgram($id)
    {
        [$project, $beneficiaries] = $this->loadProjectAndBeneficiaries($id);
        $natureList       = json_decode($project->nature_of_work, true) ?: [];
        $natureOfWorkText = strtoupper(implode(', ', $natureList));
        $projectNameText  = strtoupper($project->project_name);
        $acpDecimal       = (float) $project->acp_percentage / 100;

        if ($beneficiaries->count() > 0) {
            $rowsData = $beneficiaries->groupBy('barangay')->values()->map(function ($rows) use ($project) {
                $count = $rows->count();
                $first = $rows->first();
                return [
                    'barangay'          => strtoupper($first->barangay),
                    'city_municipality' => strtoupper($first->city_municipality ?: $project->location),
                    'province'          => strtoupper($first->province ?: $project->province),
                    'district'          => strtoupper($first->district ?: ($project->district ?? '')),
                    'beneficiaries'     => $count,
                    'wages'             => (float) $rows->sum('wage'),
                    'ppe'               => (float) $rows->sum('ppe'),
                    'gsis'              => $count * (float) $project->gsis_rate,
                ];
            })->all();
        } else {
            $count = (int) $project->target_beneficiaries;
            $rowsData = [[
                'barangay'          => 'VARIOUS',
                'city_municipality' => strtoupper($project->location),
                'province'          => strtoupper($project->province),
                'district'          => strtoupper($project->district ?? ''),
                'beneficiaries'     => $count,
                'wages'             => $count * (int) $project->days * (float) $project->daily_wage,
                'ppe'               => $count * (float) $project->ppe_rate,
                'gsis'              => $count * (float) $project->gsis_rate,
            ]];
        }

        $templatePath = $this->resolveTemplate('workprogram.xlsx');

        if ($templatePath) {
            $spreadsheet = IOFactory::load($templatePath);
            $sheet = $spreadsheet->getActiveSheet();

            $sheet->setCellValue('A6', 'Proponent: DOLE REGIONAL OFFICE VIII - ' . strtoupper($project->division));
            $sheet->setCellValue('A7', 'Nature of Work: ' . $natureOfWorkText);
            $sheet->setCellValue('A8', 'Mode of Implementation: ' . strtoupper($project->mode_of_implementation ?: 'DIRECT ADMINISTRATION'));

            $colMap = [];
            $headerBottomRow = 13;

            for ($r = 9; $r <= 15; $r++) {
                for ($c = 1; $c <= 32; $c++) {
                    $colLetter = Coordinate::stringFromColumnIndex($c);
                    $raw = strtolower(trim(preg_replace('/\s+/', ' ', (string) $sheet->getCell("{$colLetter}{$r}")->getValue())));
                    if ($raw === '') {
                        continue;
                    }

                    $key = null;
                    if (str_contains($raw, 'brgy')) $key = 'brgy';
                    elseif (str_contains($raw, 'municipality')) $key = 'municipality';
                    elseif (str_contains($raw, 'province')) $key = 'province';
                    elseif (str_contains($raw, 'district')) $key = 'district';
                    elseif (str_contains($raw, 'beneficiar')) $key = 'beneficiaries';
                    elseif (str_contains($raw, 'days')) $key = 'days';
                    elseif (str_contains($raw, 'activit')) $key = 'activities';
                    elseif ($raw === 'q3') $key = 'q3';
                    elseif ($raw === 'q4') $key = 'q4';
                    elseif (str_contains($raw, 'wages')) $key = 'wages';
                    elseif ($raw === 'ppe') $key = 'ppe';
                    elseif (str_contains($raw, 'micro-insurance') || str_contains($raw, 'insurance')) $key = 'gsis';
                    elseif (str_contains($raw, 'admin')) $key = 'admin';
                    elseif (str_contains($raw, 'amount requested')) $key = 'requested';
                    elseif (str_contains($raw, 'co-partner') || str_contains($raw, 'counterpart') || str_contains($raw, 'equity')) $key = 'equity';
                    elseif ($raw === 'total') $key = 'total';

                    if ($key && !isset($colMap[$key])) {
                        $colMap[$key] = $colLetter;
                        $bounds = $this->getMergeBounds($sheet, "{$colLetter}{$r}");
                        if ($bounds['r2'] > $headerBottomRow) {
                            $headerBottomRow = $bounds['r2'];
                        }
                    }
                }
            }

            $startRow = $headerBottomRow + 1;

            $totalRow = 26;
            for ($r = $startRow; $r <= 45; $r++) {
                $val = strtolower(trim((string) $sheet->getCell("A{$r}")->getValue()));
                if (str_starts_with($val, 'total')) {
                    $totalRow = $r;
                    break;
                }
            }

            // Capture horizontal merge patterns on $startRow and safely unmerge vertical spans in the data block
            $rowHorizontalMerges = [];
            $verticalActivityMerge = null;
            foreach (array_keys($sheet->getMergeCells()) as $range) {
                if (!str_contains($range, ':')) {
                    continue;
                }
                [$mStart, $mEnd] = explode(':', $range);
                $s = Coordinate::coordinateFromString($mStart);
                $e = Coordinate::coordinateFromString($mEnd);
                $r1 = (int) $s[1];
                $r2 = (int) $e[1];

                if ($r1 === $startRow && $r2 === $startRow) {
                    $rowHorizontalMerges[] = [$s[0], $e[0]];
                } elseif ($r1 >= $startRow && $r1 < $totalRow && $r2 > $r1) {
                    // Unmerge vertical spans (like Activities column) before removing/inserting rows
                    $sheet->unmergeCells($range);
                    if ($r1 === $startRow) {
                        $verticalActivityMerge = [$s[0], $e[0]];
                    }
                }
            }

            // Scale data rows so N barangays = N exact rows
            $existingSlots = max(1, $totalRow - $startRow);
            $neededRows    = max(1, count($rowsData));

            if ($neededRows < $existingSlots) {
                $removeCount = $existingSlots - $neededRows;
                $sheet->removeRow($startRow + $neededRows, $removeCount);
                $totalRow -= $removeCount;
            } elseif ($neededRows > $existingSlots) {
                $extra = $neededRows - $existingSlots;
                $sheet->insertNewRowBefore($totalRow, $extra);
                $totalRow += $extra;
            }

            $templateRowHeight = $sheet->getRowDimension($startRow)->getRowHeight();
            if ($templateRowHeight <= 0) {
                $templateRowHeight = 24;
            }

            $usedRows = [];
            foreach ($rowsData as $idx => $item) {
                $r = $startRow + $idx;
                $usedRows[] = $r;

                $sheet->getRowDimension($r)->setRowHeight($templateRowHeight);

                if ($r > $startRow) {
                    $sheet->duplicateStyle($sheet->getStyle("A{$startRow}:AC{$startRow}"), "A{$r}:AC{$r}");
                    foreach ($rowHorizontalMerges as [$cStart, $cEnd]) {
                        $mergeRange = "{$cStart}{$r}:{$cEnd}{$r}";
                        if (!isset($sheet->getMergeCells()[$mergeRange])) {
                            $sheet->mergeCells($mergeRange);
                        }
                    }
                }

                $this->writeToTopLeft($sheet, $colMap['brgy'] ?? 'A', $r, $item['barangay'], 'text');
                $this->writeToTopLeft($sheet, $colMap['municipality'] ?? 'C', $r, $item['city_municipality'], 'text');
                $this->writeToTopLeft($sheet, $colMap['province'] ?? 'E', $r, $item['province'], 'text');
                $this->writeToTopLeft($sheet, $colMap['district'] ?? 'G', $r, $item['district'], 'text');
                $this->writeToTopLeft($sheet, $colMap['beneficiaries'] ?? 'I', $r, (int) $item['beneficiaries'], 'int');
                $this->writeToTopLeft($sheet, $colMap['days'] ?? 'K', $r, (int) $project->days, 'int');

                if (!$verticalActivityMerge || $idx === 0) {
                    $this->writeToTopLeft($sheet, $colMap['activities'] ?? 'L', $r, $projectNameText, 'text');
                }

                $qCol = ($project->quarter === 'Q3') ? ($colMap['q3'] ?? 'N') : ($colMap['q4'] ?? 'O');
                $this->writeToTopLeft($sheet, $qCol, $r, '/', 'text');

                $wCol   = $colMap['wages'] ?? 'P';
                $pCol   = $colMap['ppe'] ?? 'S';
                $gCol   = $colMap['gsis'] ?? 'U';
                $aCol   = $colMap['admin'] ?? 'W';
                $reqCol = $colMap['requested'] ?? 'Y';
                $eqCol  = $colMap['equity'] ?? 'AA';
                $totCol = $colMap['total'] ?? 'AC';

                $wCell   = $this->writeToTopLeft($sheet, $wCol, $r, $item['wages'], 'money');
                $pCell   = $this->writeToTopLeft($sheet, $pCol, $r, $item['ppe'], 'money');
                $gCell   = $this->writeToTopLeft($sheet, $gCol, $r, $item['gsis'], 'money');
                $aCell   = $this->writeToTopLeft($sheet, $aCol, $r, 0, 'money');
                $reqCell = $this->writeToTopLeft($sheet, $reqCol, $r, "={$wCell}+{$pCell}+{$gCell}+{$aCell}", 'money');
                $eqCell  = $this->writeToTopLeft($sheet, $eqCol, $r, "={$reqCell}*{$acpDecimal}", 'money');
                $this->writeToTopLeft($sheet, $totCol, $r, "={$reqCell}+{$eqCell}", 'money');
            }

            // Re-merge the vertical Activities cell cleanly across the exact used rows
            if ($verticalActivityMerge && count($usedRows) > 0) {
                $firstR = $usedRows[0];
                $lastR  = $usedRows[count($usedRows) - 1];
                $sheet->mergeCells("{$verticalActivityMerge[0]}{$firstR}:{$verticalActivityMerge[1]}{$lastR}");
            }

            if (count($usedRows) > 0) {
                $firstR = $usedRows[0];
                $lastR  = $usedRows[count($usedRows) - 1];

                $sumCols = [
                    'beneficiaries' => 'int',
                    'wages'         => 'money',
                    'ppe'           => 'money',
                    'gsis'          => 'money',
                    'admin'         => 'money',
                    'requested'     => 'money',
                    'equity'        => 'money',
                    'total'         => 'money',
                ];

                foreach ($sumCols as $key => $fmt) {
                    if (!isset($colMap[$key])) {
                        continue;
                    }
                    $col = $colMap[$key];
                    $topCell    = $this->getTopLeftCoordinate($sheet, "{$col}{$firstR}");
                    $bottomCell = $this->getTopLeftCoordinate($sheet, "{$col}{$lastR}");
                    $this->writeToTopLeft($sheet, $col, $totalRow, "=SUM({$topCell}:{$bottomCell})", $fmt, true);
                }
            }

            // Apply Editable Work Program Signatories
            $sig = $this->getProjectSignatories($project)['work_program'];
            $this->replaceExcelSignatories($sheet, $totalRow + 1, $totalRow + 15, [
                'leah a. bidua'                         => strtoupper($sig['prepared_name']),
                'dole po/fo focal person or co-partner' => $sig['prepared_desig'],
                'shirley ann b. nebrija'                => strtoupper($sig['certified_name']),
                'sr. leo/nlfo caretaker'                => $sig['certified_desig'],
            ]);
        } else {
            $spreadsheet = new Spreadsheet();
            $sheet = $spreadsheet->getActiveSheet();
            $sheet->setTitle('Work Program');
            $sheet->setCellValue('A1', 'TUPAD Work Program - ' . $projectNameText);
        }

        $filename = 'WorkProgram_' . $this->slugName($project->project_name) . '.xlsx';
        return $this->downloadSpreadsheet($spreadsheet, $filename);
    }

    /**
     * 4. Export Annex E-1: Contract of Service (COS.docx with editable signatories)
     */
    public function exportCos($id)
    {
        [$project, $beneficiaries] = $this->loadProjectAndBeneficiaries($id);
        $natureList = json_decode($project->nature_of_work, true) ?: [];
        $natureText = implode(', ', $natureList);
        $templatePath = $this->resolveTemplate('COS.docx');

        $outPath = storage_path('app/temp_cos_' . uniqid() . '.docx');

        if ($templatePath && class_exists(ZipArchive::class)) {
            copy($templatePath, $outPath);
            $zip = new ZipArchive();
            if ($zip->open($outPath) === true) {
                $xml = $zip->getFromName('word/document.xml');
                if ($xml !== false) {
                    $sig = $this->getProjectSignatories($project)['cos'];

                    $replacements = [
                        '${PROVINCE}'       => htmlspecialchars($project->province, ENT_XML1),
                        '${DISTRICT}'       => htmlspecialchars($project->district ?: '1ST', ENT_XML1),
                        '${NATURE_OF_WORK}' => htmlspecialchars($natureText, ENT_XML1),
                        '${DAYS}'           => (string) $project->days,
                        '${PERIOD}'         => htmlspecialchars($project->period_coverage ?: '__________', ENT_XML1),
                        '${WAGE_RATE}'      => number_format((float) $project->daily_wage, 2),
                        '${DIRECTOR}'       => htmlspecialchars(strtoupper($sig['rd_name']), ENT_XML1),
                    ];
                    $xml = str_replace(array_keys($replacements), array_values($replacements), $xml);
                    $xml = $this->populateCosDocxXml($xml, $beneficiaries);

                    $xml = $this->replaceDocxParagraphText($xml, [
                        'imelda e. romanillos'     => strtoupper($sig['rd_name']),
                        'regional director'        => $sig['rd_desig'],
                        'authorized coordinator'   => $sig['coordinator_name']
                            ? strtoupper($sig['coordinator_name']) . ' — ' . $sig['coordinator_desig']
                            : $sig['coordinator_desig'],
                        'shirley ann b. nebrija'   => strtoupper($sig['witness_name']),
                        'sr. leo/nlfo - caretaker' => $sig['witness_desig'],
                    ]);

                    $zip->addFromString('word/document.xml', $xml);
                }
                $zip->close();
            }
        } else {
            $this->buildFallbackCosDocx($outPath, $project, $beneficiaries, $natureText);
        }

        $filename = 'COS_' . $this->slugName($project->project_name) . '.docx';
        return response()->download($outPath, $filename)->deleteFileAfterSend(true);
    }

    /**
     * 5. Export Annex H: TUPAD Program Appraisal (Appraisal.docx with editable signatories)
     */
    public function exportAppraisal($id)
    {
        [$project, $beneficiaries] = $this->loadProjectAndBeneficiaries($id);
        $natureList = json_decode($project->nature_of_work, true) ?: [];
        $natureText = strtoupper(implode(', ', $natureList));

        $encodedCount = $beneficiaries->count();
        $count        = (int) $project->target_beneficiaries;

        if ($encodedCount > 0 && $encodedCount >= $count) {
            $count      = $encodedCount;
            $totalWages = (float) $beneficiaries->sum('wage');
            $totalPpe   = (float) $beneficiaries->sum('ppe');
        } else {
            $totalWages = $count * (int) $project->days * (float) $project->daily_wage;
            $totalPpe   = $count * (float) $project->ppe_rate;
        }

        $totalGsis       = $count * (float) $project->gsis_rate;
        $amountRequested = $totalWages + $totalPpe + $totalGsis;
        $equityAmount    = $amountRequested * ((float) $project->acp_percentage / 100);

        $templatePath = $this->resolveTemplate('Appraisal.docx');
        $outPath = storage_path('app/temp_appraisal_' . uniqid() . '.docx');

        if ($templatePath && class_exists(ZipArchive::class)) {
            copy($templatePath, $outPath);
            $zip = new ZipArchive();
            if ($zip->open($outPath) === true) {
                $xml = $zip->getFromName('word/document.xml');
                if ($xml !== false) {
                    $titleText = strtoupper($project->project_name);
                    if (!empty($project->adl_number)) {
                        $titleText .= ' - ADL NO. ' . strtoupper($project->adl_number);
                    }
                    $proponentText = 'DOLE REGIONAL OFFICE 8 - ' . strtoupper($project->division);
                    $coveredText   = strtoupper(trim($project->location . ($project->district ? ', ' . $project->district . ' DISTRICT OF ' : ', ') . $project->province));
                    $benText       = number_format($count);
                    $reqText       = 'PHP ' . number_format($amountRequested, 2);
                    $eqText        = 'PHP ' . number_format($equityAmount, 2);

                    $replacements = [
                        '${PROJECT_TITLE}'    => htmlspecialchars($titleText, ENT_XML1),
                        '${PROPONENT}'        => htmlspecialchars($proponentText, ENT_XML1),
                        '${COVERED_AREAS}'    => htmlspecialchars($coveredText, ENT_XML1),
                        '${BENEFICIARIES}'    => htmlspecialchars($benText, ENT_XML1),
                        '${AMOUNT_REQUESTED}' => htmlspecialchars($reqText, ENT_XML1),
                        '${EQUITY}'           => htmlspecialchars($eqText, ENT_XML1),
                    ];
                    $xml = str_replace(array_keys($replacements), array_values($replacements), $xml);

                    $xml = $this->populateAppraisalTableCells($xml, [
                        'project title'                  => $titleText,
                        'project proponent'              => $proponentText,
                        'covered areas'                  => $coveredText,
                        'number of beneficiaries'        => $benText,
                        'amount of assistance requested' => $reqText,
                        'equity of proponent'            => $eqText,
                    ]);

                    // Apply Editable Appraisal Signatories
                    $sig = $this->getProjectSignatories($project)['appraisal'];
                    $xml = $this->replaceDocxParagraphText($xml, [
                        'shirley ann b. nebrija'            => strtoupper($sig['reviewed_name']),
                        'sr. leo/nlfo - caretaker'          => $sig['reviewed_desig'],
                        'virgilio a. doroja'                => strtoupper($sig['tssd_name']),
                        'chief leo/head, tssd'              => $sig['tssd_desig'],
                        'elwin a. cervantes'                => strtoupper($sig['accountant_name']),
                        'accountant iii/imsd - caretaker'   => $sig['accountant_desig'],
                        'engr. martin t. jequinto'          => strtoupper($sig['ard_name']),
                        'oic - assistant regional director' => $sig['ard_desig'],
                        'imelda e. romanillos'              => strtoupper($sig['rd_name']),
                        'regional director'                 => $sig['rd_desig'],
                    ]);

                    $zip->addFromString('word/document.xml', $xml);
                }
                $zip->close();
            }
        } else {
            $this->buildFallbackAppraisalDocx(
                $outPath,
                $project,
                $natureText,
                $count,
                $amountRequested,
                $equityAmount
            );
        }

        $filename = 'Appraisal_' . $this->slugName($project->project_name) . '.docx';
        return response()->download($outPath, $filename)->deleteFileAfterSend(true);
    }

    /**
     * 6. Export TUPAD Payroll (payroll.xlsx)
     * - Dynamically updates Field Office, Address, Province, Division & Period of Coverage headers
     * - Dynamically scales rows so N beneficiaries = N exact rows
     */
    public function exportPayroll($id)
    {
        [$project, $beneficiaries] = $this->loadProjectAndBeneficiaries($id);
        $templatePath = $this->resolveTemplate('payroll.xlsx');

        $division   = strtoupper(trim($project->division ?: 'NLFO'));
        $province   = strtoupper(trim($project->province ?: 'LEYTE'));
        $period     = trim((string) ($project->period_coverage ?? '')) ?: '______________________';
        $office     = $this->getDivisionOfficeMeta($division);
        $agencyText = 'DOLE-' . $division;

        if ($templatePath) {
            $spreadsheet = IOFactory::load($templatePath);
            $sheet = $spreadsheet->getActiveSheet();

            // Dynamically replace Field Office, Address, Province & Period of Coverage in header rows (1–12)
            for ($r = 1; $r <= 12; $r++) {
                for ($c = 1; $c <= 16; $c++) {
                    $col = Coordinate::stringFromColumnIndex($c);
                    $val = trim((string) $sheet->getCell("{$col}{$r}")->getValue());
                    if ($val === '') {
                        continue;
                    }
                    $norm = strtolower(preg_replace('/\s+/', ' ', $val));

                    if (str_contains($norm, 'north leyte field office') && str_contains($norm, 'employer')) {
                        $sheet->setCellValue(
                            "{$col}{$r}",
                            "{$office['name']} ({$office['short_address']}), (Employer) - Tulong Panghanap Buhay Para Sa Ating mga Displaced/Disadvantage Workers (TUPAD)"
                        );
                    } elseif (str_contains($norm, 'north leyte field office')) {
                        $sheet->setCellValue("{$col}{$r}", $office['name']);
                    } elseif (str_contains($norm, 'leyte academic center')) {
                        $sheet->setCellValue("{$col}{$r}", $office['address_line1']);
                    } elseif (str_contains($norm, 'pawing, palo, leyte')) {
                        $sheet->setCellValue("{$col}{$r}", $office['address_line2']);
                    } elseif (str_contains($norm, 'full compensation for our services')) {
                        $sheet->setCellValue(
                            "{$col}{$r}",
                            "We hereby acknowledge to have received from {$agencyText}, {$province} the sum opposite our respective names as full compensation for our services for the period {$period}."
                        );
                    }
                }
            }

            // Locate start data row (row right after "NAME OF EMPLOYEE" header, usually row 13)
            $startRow = 13;
            for ($r = 1; $r <= 25; $r++) {
                $val = strtolower(trim((string) $sheet->getCell("C{$r}")->getValue()));
                if (str_contains($val, 'name of employee')) {
                    $bounds = $this->getMergeBounds($sheet, "C{$r}");
                    $startRow = $bounds['r2'] + 1;
                    break;
                }
            }

            // Locate TOTAL row (usually row 63 in a 50-row template)
            $totalRow = $startRow + 50;
            for ($r = $startRow; $r <= $startRow + 200; $r++) {
                $val = strtolower(trim((string) $sheet->getCell("C{$r}")->getValue()));
                if ($val === 'total') {
                    $totalRow = $r;
                    break;
                }
            }

            $existingSlots = max(1, $totalRow - $startRow);
            $neededRows    = max(1, $beneficiaries->count());

            // Adjust row count so N beneficiaries = N exact rows
            if ($neededRows > $existingSlots) {
                $extra = $neededRows - $existingSlots;
                $sheet->insertNewRowBefore($totalRow, $extra);
                $totalRow += $extra;
            } elseif ($neededRows < $existingSlots) {
                $removeCount = $existingSlots - $neededRows;
                $sheet->removeRow($startRow + $neededRows, $removeCount);
                $totalRow -= $removeCount;
            }

            $templateRowHeight = $sheet->getRowDimension($startRow)->getRowHeight();
            if ($templateRowHeight <= 0) {
                $templateRowHeight = 32;
            }

            foreach ($beneficiaries as $idx => $b) {
                $r = $startRow + $idx;
                $sheet->getRowDimension($r)->setRowHeight($templateRowHeight);

                if ($r > $startRow) {
                    $sheet->duplicateStyle($sheet->getStyle("B{$startRow}:O{$startRow}"), "B{$r}:O{$r}");
                }

                $fullName = trim("{$b->first_name} {$b->middle_name} {$b->last_name} {$b->extension_name}");

                $sheet->setCellValue("B{$r}", $idx + 1);
                $sheet->setCellValue("C{$r}", $fullName);
                $sheet->setCellValue("D{$r}", (string) ($b->contact_number ?? ''));
                $sheet->setCellValue("E{$r}", $agencyText);
                $sheet->setCellValue("F{$r}", (float) $project->daily_wage);
                $sheet->setCellValue("G{$r}", (int) $project->days);
                $sheet->setCellValue("I{$r}", "=F{$r}*G{$r}");
                $sheet->setCellValue("J{$r}", '');
                $sheet->setCellValue("K{$r}", '');
                $sheet->setCellValue("L{$r}", 0);
                $sheet->setCellValue("M{$r}", "=I{$r}-L{$r}");
                $sheet->setCellValue("O{$r}", '');
            }

            $lastDataRow = $startRow + $neededRows - 1;

            // Update TOTAL row formulas
            $sheet->setCellValue("I{$totalRow}", "=SUM(I{$startRow}:I{$lastDataRow})");
            $sheet->setCellValue("L{$totalRow}", "=SUM(L{$startRow}:L{$lastDataRow})");
            $sheet->setCellValue("M{$totalRow}", "=SUM(M{$startRow}:M{$lastDataRow})");

            // Apply Editable Payroll Signatories & Division tag below the TOTAL row
            $sig = $this->getProjectSignatories($project)['payroll'];
            $this->replaceExcelSignatories($sheet, $totalRow + 1, $totalRow + 30, [
                '(nlfo)'                    => "({$division})",
                'emmanuel y. de la cruz'    => strtoupper($sig['certified_name']),
                'chief leo/head'            => $sig['certified_desig'],
                'atty. dax b. villaruel'    => strtoupper($sig['approved_name']),
                'regional director'         => $sig['approved_desig'],
                'wayne luisito c. velasco'  => strtoupper($sig['cashier_name']),
                'leo iii/cashier designate' => $sig['cashier_desig'],
            ]);
        } else {
            $spreadsheet = new Spreadsheet();
            $sheet = $spreadsheet->getActiveSheet();
            $sheet->setTitle('Payroll');
            $sheet->setCellValue('A1', $office['name'] . ' - TUPAD Payroll (' . $period . ')');
            $sheet->fromArray(['No.', 'Name of Employee', 'Contact Number', 'LGU/Agency', 'Rate/Day', 'Days', 'Gross Pay', 'Net Pay'], null, 'A3');
            foreach ($beneficiaries as $idx => $b) {
                $r = 4 + $idx;
                $fullName = trim("{$b->first_name} {$b->middle_name} {$b->last_name} {$b->extension_name}");
                $sheet->setCellValue("A{$r}", $idx + 1);
                $sheet->setCellValue("B{$r}", $fullName);
                $sheet->setCellValue("C{$r}", $b->contact_number);
                $sheet->setCellValue("D{$r}", $agencyText);
                $sheet->setCellValue("E{$r}", (float) $project->daily_wage);
                $sheet->setCellValue("F{$r}", (int) $project->days);
                $sheet->setCellValue("G{$r}", "=E{$r}*F{$r}");
                $sheet->setCellValue("H{$r}", "=G{$r}");
            }
        }

        $filename = 'Payroll_' . $this->slugName($project->project_name) . '.xlsx';
        return $this->downloadSpreadsheet($spreadsheet, $filename);
    }

    // =========================================================================
    // HELPERS FOR SIGNATORIES, TEMPLATES, MERGE RESOLUTION & DOCX XML
    // =========================================================================

    private function getDivisionOfficeMeta(string $division): array
    {
        $map = [
            'NLFO' => [
                'name'          => 'North Leyte Field Office',
                'address_line1' => '1st Floor, Leyte Academic Center',
                'address_line2' => 'Pawing, Palo, Leyte',
                'short_address' => 'Pawing, Palo, Leyte',
            ],
            'WLFO' => [
                'name'          => 'Western Leyte Field Office',
                'address_line1' => 'DOLE Western Leyte Field Office',
                'address_line2' => 'Ormoc City, Leyte',
                'short_address' => 'Ormoc City, Leyte',
            ],
            'SLFO' => [
                'name'          => 'Southern Leyte Field Office',
                'address_line1' => 'DOLE Southern Leyte Field Office',
                'address_line2' => 'Maasin City, Southern Leyte',
                'short_address' => 'Maasin City, Southern Leyte',
            ],
            'SFO' => [
                'name'          => 'Samar Field Office',
                'address_line1' => 'DOLE Samar Field Office',
                'address_line2' => 'Catbalogan City, Samar',
                'short_address' => 'Catbalogan City, Samar',
            ],
            'ESFO' => [
                'name'          => 'Eastern Samar Field Office',
                'address_line1' => 'DOLE Eastern Samar Field Office',
                'address_line2' => 'Borongan City, Eastern Samar',
                'short_address' => 'Borongan City, Eastern Samar',
            ],
            'NSFO' => [
                'name'          => 'Northern Samar Field Office',
                'address_line1' => 'DOLE Northern Samar Field Office',
                'address_line2' => 'Catarman, Northern Samar',
                'short_address' => 'Catarman, Northern Samar',
            ],
            'REGION' => [
                'name'          => 'Regional Office No. VIII',
                'address_line1' => 'DOLE Compound, Trece Martires St.',
                'address_line2' => 'Tacloban City, Leyte',
                'short_address' => 'Tacloban City, Leyte',
            ],
        ];

        return $map[strtoupper($division)] ?? [
            'name'          => "DOLE {$division} Field Office",
            'address_line1' => 'Department of Labor and Employment',
            'address_line2' => 'Region VIII, Eastern Visayas',
            'short_address' => 'Region VIII',
        ];
    }

    private function getProjectSignatories(object $project): array
    {
        $defaults = [
            'appraisal' => [
                'reviewed_name'    => $project->reviewed_by_name ?: 'SHIRLEY ANN B. NEBRIJA',
                'reviewed_desig'   => $project->reviewed_by_designation ?: 'Sr. LEO/NLFO - Caretaker',
                'tssd_name'        => 'VIRGILIO A. DOROJA, JR.',
                'tssd_desig'       => 'Chief LEO/Head, TSSD',
                'accountant_name'  => 'ELWIN A. CERVANTES',
                'accountant_desig' => 'Accountant III/IMSD - Caretaker',
                'ard_name'         => 'ENGR. MARTIN T. JEQUINTO',
                'ard_desig'        => 'OIC - Assistant Regional Director',
                'rd_name'          => 'IMELDA E. ROMANILLOS, CESO IV',
                'rd_desig'         => 'Regional Director',
            ],
            'gsis' => [
                'prepared_name'   => 'LEAH A. BIDUA',
                'prepared_desig'  => 'LEO III',
                'submitted_name'  => 'SHIRLEY ANN B. NEBRIJA',
                'submitted_desig' => 'Sr. LEO/NLFO - Caretaker',
            ],
            'cos' => [
                'rd_name'           => 'IMELDA E. ROMANILLOS, CESO IV',
                'rd_desig'          => 'Regional Director',
                'coordinator_name'  => '',
                'coordinator_desig' => 'Authorized Coordinator',
                'witness_name'      => 'SHIRLEY ANN B. NEBRIJA',
                'witness_desig'     => 'Sr. LEO/NLFO - Caretaker',
            ],
            'work_program' => [
                'prepared_name'   => 'LEAH A. BIDUA',
                'prepared_desig'  => 'DOLE PO/FO Focal Person or Co-Partner',
                'certified_name'  => 'SHIRLEY ANN B. NEBRIJA',
                'certified_desig' => 'Sr. LEO/NLFO Caretaker',
            ],
            'payroll' => [
                'certified_name'  => 'EMMANUEL Y. DE LA CRUZ, PME - MME',
                'certified_desig' => 'CHIEF LEO/Head - NLFO',
                'approved_name'   => 'ATTY. DAX B. VILLARUEL',
                'approved_desig'  => 'Regional Director',
                'cashier_name'    => 'WAYNE LUISITO C. VELASCO',
                'cashier_desig'   => 'LEO III/Cashier Designate',
            ],
        ];

        $saved = is_string($project->signatories ?? null)
            ? (json_decode($project->signatories, true) ?: [])
            : ($project->signatories ?? []);

        return [
            'appraisal'    => array_merge($defaults['appraisal'], $saved['appraisal'] ?? []),
            'gsis'         => array_merge($defaults['gsis'], $saved['gsis'] ?? []),
            'cos'          => array_merge($defaults['cos'], $saved['cos'] ?? []),
            'work_program' => array_merge($defaults['work_program'], $saved['work_program'] ?? []),
            'payroll'      => array_merge($defaults['payroll'], $saved['payroll'] ?? []),
        ];
    }

    private function replaceDocxParagraphText(string $xml, array $replacements): string
    {
        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = true;
        if (!@$dom->loadXML($xml)) {
            return $xml;
        }

        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');

        foreach ($xpath->query('//w:p') as $p) {
            $raw  = str_replace(["\xC2\xA0", "\r", "\n", "\t"], ' ', $p->textContent);
            $norm = strtolower(trim(preg_replace('/\s+/u', ' ', $raw)));

            if ($norm === '') {
                continue;
            }

            foreach ($replacements as $needle => $newValue) {
                if (str_contains($norm, strtolower($needle))) {
                    $this->replaceSingleParagraphContent($dom, $xpath, $p, $newValue);
                    break;
                }
            }
        }

        return $dom->saveXML() ?: $xml;
    }

    private function replaceSingleParagraphContent(DOMDocument $dom, DOMXPath $xpath, $p, string $text): void
    {
        $wNs  = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
        $runs = $xpath->query('./w:r', $p);
        $firstRPr = null;

        if ($runs->length > 0) {
            $rPrNodes = $xpath->query('./w:rPr', $runs->item(0));
            if ($rPrNodes->length > 0) {
                $firstRPr = $rPrNodes->item(0)->cloneNode(true);
            }
        }

        for ($i = $runs->length - 1; $i >= 0; $i--) {
            $p->removeChild($runs->item($i));
        }

        $newRun = $dom->createElementNS($wNs, 'w:r');
        if ($firstRPr) {
            $newRun->appendChild($firstRPr);
        }
        $newText = $dom->createElementNS($wNs, 'w:t', $text);
        $newRun->appendChild($newText);
        $p->appendChild($newRun);
    }

    private function replaceExcelSignatories($sheet, int $startSearchRow, int $endSearchRow, array $replacements): void
    {
        $maxCol = Coordinate::columnIndexFromString($sheet->getHighestColumn());
        $maxCol = min($maxCol, 32);

        for ($r = $startSearchRow; $r <= $endSearchRow; $r++) {
            for ($c = 1; $c <= $maxCol; $c++) {
                $col = Coordinate::stringFromColumnIndex($c);
                $val = trim((string) $sheet->getCell("{$col}{$r}")->getValue());
                if ($val === '') {
                    continue;
                }
                $norm = strtolower(preg_replace('/\s+/', ' ', $val));

                foreach ($replacements as $needle => $newValue) {
                    if (str_contains($norm, strtolower($needle))) {
                        $sheet->setCellValue("{$col}{$r}", $newValue);
                        break;
                    }
                }
            }
        }
    }

    private function getMergeBounds($sheet, string $coord): array
    {
        $parsed = Coordinate::coordinateFromString($coord);
        $colIdx = Coordinate::columnIndexFromString($parsed[0]);
        $rowIdx = (int) $parsed[1];

        foreach (array_keys($sheet->getMergeCells()) as $range) {
            if (!str_contains($range, ':')) {
                continue;
            }
            [$start, $end] = explode(':', $range);
            $s = Coordinate::coordinateFromString($start);
            $e = Coordinate::coordinateFromString($end);

            $c1 = Coordinate::columnIndexFromString($s[0]);
            $r1 = (int) $s[1];
            $c2 = Coordinate::columnIndexFromString($e[0]);
            $r2 = (int) $e[1];

            if ($colIdx >= $c1 && $colIdx <= $c2 && $rowIdx >= $r1 && $rowIdx <= $r2) {
                return ['topLeft' => $start, 'c1' => $c1, 'r1' => $r1, 'c2' => $c2, 'r2' => $r2];
            }
        }

        return ['topLeft' => $coord, 'c1' => $colIdx, 'r1' => $rowIdx, 'c2' => $colIdx, 'r2' => $rowIdx];
    }

    private function getTopLeftCoordinate($sheet, string $coord): string
    {
        return $this->getMergeBounds($sheet, $coord)['topLeft'];
    }

    private function writeToTopLeft($sheet, string $col, int $row, $value, string $format = 'text', bool $bold = false): string
    {
        $topLeft = $this->getTopLeftCoordinate($sheet, "{$col}{$row}");
        $sheet->setCellValue($topLeft, $value);

        $style = $sheet->getStyle($topLeft);
        $style->applyFromArray([
            'font' => [
                'name'  => 'Arial',
                'size'  => 9,
                'bold'  => $bold,
                'color' => ['rgb' => '000000'],
            ],
            'alignment' => [
                'vertical'    => Alignment::VERTICAL_CENTER,
                'horizontal'  => $format === 'money' ? Alignment::HORIZONTAL_RIGHT : Alignment::HORIZONTAL_CENTER,
                'wrapText'    => $format === 'text',
                'shrinkToFit' => $format === 'money',
            ],
        ]);

        if ($format === 'int') {
            $style->getNumberFormat()->setFormatCode('#,##0');
        } elseif ($format === 'money') {
            $style->getNumberFormat()->setFormatCode('#,##0.00');
        } else {
            $style->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_GENERAL);
        }

        return $topLeft;
    }

    private function loadProjectAndBeneficiaries($id): array
    {
        $project = DB::table('tupad_projects')->where('id', $id)->first();
        if (!$project) {
            abort(404, 'Project not found.');
        }

        $beneficiaries = DB::table('project_beneficiaries')
            ->where('tupad_project_id', $id)
            ->orderBy('barangay')
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->get();

        return [$project, $beneficiaries];
    }

    private function resolveTemplate(string $filename): ?string
    {
        $candidates = [
            storage_path("app/templates/{$filename}"),
            base_path("src/assets/docs/{$filename}"),
            "D:\\Web Dev\\tupad-system\\src\\assets\\docs\\{$filename}",
            "D:\\tupad-system\\src\\assets\\docs\\{$filename}",
            public_path("docs/{$filename}"),
        ];

        foreach ($candidates as $path) {
            if (file_exists($path)) {
                return $path;
            }
        }

        return null;
    }

    private function downloadSpreadsheet(Spreadsheet $spreadsheet, string $filename)
    {
        $tempPath = storage_path('app/temp_export_' . uniqid() . '.xlsx');
        $writer = new Xlsx($spreadsheet);
        $writer->save($tempPath);

        return response()->download($tempPath, $filename)->deleteFileAfterSend(true);
    }

    private function populateCosDocxXml(string $xml, $beneficiaries): string
    {
        if (str_contains($xml, '${BENEFICIARY_NAME}')) {
            if (preg_match('/<w:tr\b[^>]*>.*?\$\{BENEFICIARY_NAME\}.*?<\/w:tr>/s', $xml, $matches)) {
                $templateRow = $matches[0];
                $rowsXml = '';

                foreach ($beneficiaries as $idx => $b) {
                    $fullName = trim("{$b->first_name} {$b->middle_name} {$b->last_name} {$b->extension_name}");
                    $address  = trim("{$b->barangay}, {$b->city_municipality}, {$b->province}");

                    $rowsXml .= str_replace(
                        ['${NO}', '${BENEFICIARY_NAME}', '${ADDRESS}'],
                        [
                            (string) ($idx + 1),
                            htmlspecialchars(($idx + 1) . '. ' . $fullName, ENT_XML1),
                            htmlspecialchars($address, ENT_XML1),
                        ],
                        $templateRow
                    );
                }

                return str_replace($templateRow, $rowsXml, $xml);
            }
        }

        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = true;
        if (!@$dom->loadXML($xml)) {
            return $xml;
        }

        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');

        foreach ($xpath->query('//w:tbl') as $tbl) {
            $rows = $xpath->query('./w:tr', $tbl);
            if ($rows->length < 2) {
                continue;
            }

            $headerRaw  = str_replace(["\xC2\xA0", "\r", "\n", "\t"], ' ', $rows->item(0)->textContent);
            $headerText = strtolower(trim(preg_replace('/\s+/u', ' ', $headerRaw)));

            if (str_contains($headerText, 'name') && str_contains($headerText, 'address')) {
                /** @var DOMElement $templateRow */
                $templateRow = $rows->item(1)->cloneNode(true);

                for ($i = $rows->length - 1; $i >= 1; $i--) {
                    $tbl->removeChild($rows->item($i));
                }

                foreach ($beneficiaries as $idx => $b) {
                    /** @var DOMElement $newRow */
                    $newRow   = $templateRow->cloneNode(true);
                    $cells    = $xpath->query('./w:tc', $newRow);
                    $fullName = ($idx + 1) . '. ' . trim("{$b->first_name} {$b->middle_name} {$b->last_name} {$b->extension_name}");
                    $address  = trim("{$b->barangay}, {$b->city_municipality}, {$b->province}");

                    if ($cells->length >= 1) {
                        $this->setCellText($dom, $xpath, $cells->item(0), $fullName);
                    }
                    if ($cells->length >= 2) {
                        $this->setCellText($dom, $xpath, $cells->item(1), $address);
                    }
                    if ($cells->length >= 3) {
                        $this->setCellText($dom, $xpath, $cells->item(2), '');
                    }

                    $tbl->appendChild($newRow);
                }
                break;
            }
        }

        return $dom->saveXML() ?: $xml;
    }

    private function populateAppraisalTableCells(string $xml, array $labelValueMap): string
    {
        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = true;
        if (!@$dom->loadXML($xml)) {
            return $xml;
        }

        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');

        foreach ($xpath->query('//w:tr') as $tr) {
            $cells = $xpath->query('./w:tc', $tr);
            if ($cells->length < 2) {
                continue;
            }

            if ($xpath->query('.//w:tbl', $cells->item(0))->length > 0) {
                continue;
            }

            $rawLabel  = str_replace(["\xC2\xA0", "\r", "\n", "\t"], ' ', $cells->item(0)->textContent);
            $labelText = strtolower(trim(preg_replace('/\s+/u', ' ', $rawLabel)));

            foreach ($labelValueMap as $needle => $newValue) {
                if (str_contains($labelText, $needle)) {
                    $targetCell = $cells->item(1);
                    if ($cells->length > 2 && trim($targetCell->textContent) === '' && trim($cells->item(2)->textContent) !== '') {
                        $targetCell = $cells->item(2);
                    }
                    $this->setCellText($dom, $xpath, $targetCell, $newValue);
                    break;
                }
            }
        }

        return $dom->saveXML() ?: $xml;
    }

    private function setCellText(DOMDocument $dom, DOMXPath $xpath, $cell, string $text): void
    {
        $wNs = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
        $paragraphs = $xpath->query('./w:p', $cell);

        if ($paragraphs->length === 0) {
            $p = $dom->createElementNS($wNs, 'w:p');
            $r = $dom->createElementNS($wNs, 'w:r');
            $t = $dom->createElementNS($wNs, 'w:t', $text);
            $r->appendChild($t);
            $p->appendChild($r);
            $cell->appendChild($p);
            return;
        }

        $firstP = $paragraphs->item(0);
        for ($i = $paragraphs->length - 1; $i >= 1; $i--) {
            $cell->removeChild($paragraphs->item($i));
        }

        $runs = $xpath->query('./w:r', $firstP);
        $firstRPr = null;
        if ($runs->length > 0) {
            $rPrNodes = $xpath->query('./w:rPr', $runs->item(0));
            if ($rPrNodes->length > 0) {
                $firstRPr = $rPrNodes->item(0)->cloneNode(true);
            }
        }

        for ($i = $runs->length - 1; $i >= 0; $i--) {
            $firstP->removeChild($runs->item($i));
        }

        $newRun = $dom->createElementNS($wNs, 'w:r');
        if ($firstRPr) {
            $newRun->appendChild($firstRPr);
        }
        $newText = $dom->createElementNS($wNs, 'w:t', $text);
        $newRun->appendChild($newText);
        $firstP->appendChild($newRun);
    }

    private function buildFallbackCosDocx(string $outPath, object $project, $beneficiaries, string $natureText): void
    {
        $sig = $this->getProjectSignatories($project)['cos'];
        $rows = '';
        foreach ($beneficiaries as $idx => $b) {
            $fullName = htmlspecialchars(trim("{$b->first_name} {$b->middle_name} {$b->last_name} {$b->extension_name}"), ENT_XML1);
            $address  = htmlspecialchars(trim("{$b->barangay}, {$b->city_municipality}, {$b->province}"), ENT_XML1);
            $num      = $idx + 1;

            $rows .= "
            <w:tr>
              <w:tc><w:p><w:r><w:t>{$num}. {$fullName}</w:t></w:r></w:p></w:tc>
              <w:tc><w:p><w:r><w:t>{$address}</w:t></w:r></w:p></w:tc>
              <w:tc><w:p><w:r><w:t></w:t></w:r></w:p></w:tc>
            </w:tr>";
        }

        $prov     = htmlspecialchars($project->province, ENT_XML1);
        $dist     = htmlspecialchars($project->district ?: '1ST', ENT_XML1);
        $works    = htmlspecialchars($natureText, ENT_XML1);
        $days     = (int) $project->days;
        $wage     = number_format((float) $project->daily_wage, 2);
        $director = htmlspecialchars(strtoupper($sig['rd_name']), ENT_XML1);

        $documentXml = <<<XML
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">
  <w:body>
    <w:p><w:r><w:rPr><w:b/></w:rPr><w:t>Annex E-1 — CONTRACT OF SERVICE (DOLE Regional Office No. VIII)</w:t></w:r></w:p>
    <w:p><w:r><w:t>Province of {$prov} | District: {$dist} | Regional Director: {$director}</w:t></w:r></w:p>
    <w:p><w:r><w:t>Nature of Work: {$works} | Duration: {$days} days | Daily Wage Rate: PHP {$wage}</w:t></w:r></w:p>
    <w:p><w:r><w:rPr><w:b/></w:rPr><w:t>Second Party (Names of TUPAD Program Beneficiaries):</w:t></w:r></w:p>
    <w:tbl>
      <w:tblPr><w:tblBorders><w:top w:val="single" w:sz="4"/><w:left w:val="single" w:sz="4"/><w:bottom w:val="single" w:sz="4"/><w:right w:val="single" w:sz="4"/><w:insideH w:val="single" w:sz="4"/><w:insideV w:val="single" w:sz="4"/></w:tblBorders></w:tblPr>
      <w:tr>
        <w:tc><w:p><w:r><w:rPr><w:b/></w:rPr><w:t>Name</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:rPr><w:b/></w:rPr><w:t>Address</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:rPr><w:b/></w:rPr><w:t>Signature</w:t></w:r></w:p></w:tc>
      </w:tr>
      {$rows}
    </w:tbl>
  </w:body>
</w:document>
XML;

        $this->writeMinimalDocx($outPath, $documentXml);
    }

    private function buildFallbackAppraisalDocx(
        string $outPath,
        object $project,
        string $natureText,
        int $count,
        float $amountRequested,
        float $equityAmount
    ): void {
        $sig       = $this->getProjectSignatories($project)['appraisal'];
        $title     = htmlspecialchars(strtoupper($project->project_name), ENT_XML1);
        $proponent = htmlspecialchars('DOLE REGIONAL OFFICE 8 - ' . strtoupper($project->division), ENT_XML1);
        $areas     = htmlspecialchars(strtoupper("{$project->location}, {$project->district} DISTRICT OF {$project->province}"), ENT_XML1);
        $benCount  = number_format($count);
        $reqFmt    = 'PHP ' . number_format($amountRequested, 2);
        $eqFmt     = 'PHP ' . number_format($equityAmount, 2);
        $eqPct     = (float) $project->acp_percentage;
        $revName   = htmlspecialchars(strtoupper($sig['reviewed_name']), ENT_XML1);
        $revDesig  = htmlspecialchars($sig['reviewed_desig'], ENT_XML1);
        $tssdName  = htmlspecialchars(strtoupper($sig['tssd_name']), ENT_XML1);
        $tssdDesig = htmlspecialchars($sig['tssd_desig'], ENT_XML1);

        $documentXml = <<<XML
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">
  <w:body>
    <w:p><w:r><w:rPr><w:b/></w:rPr><w:t>Annex H — TUPAD Program Appraisal</w:t></w:r></w:p>
    <w:p><w:r><w:rPr><w:b/></w:rPr><w:t>A. Project Profile</w:t></w:r></w:p>
    <w:tbl>
      <w:tblPr><w:tblBorders><w:top w:val="single" w:sz="4"/><w:left w:val="single" w:sz="4"/><w:bottom w:val="single" w:sz="4"/><w:right w:val="single" w:sz="4"/><w:insideH w:val="single" w:sz="4"/><w:insideV w:val="single" w:sz="4"/></w:tblBorders></w:tblPr>
      <w:tr><w:tc><w:p><w:r><w:rPr><w:b/></w:rPr><w:t>Project Title:</w:t></w:r></w:p></w:tc><w:tc><w:p><w:r><w:t>{$title}</w:t></w:r></w:p></w:tc></w:tr>
      <w:tr><w:tc><w:p><w:r><w:rPr><w:b/></w:rPr><w:t>Project Proponent:</w:t></w:r></w:p></w:tc><w:tc><w:p><w:r><w:t>{$proponent}</w:t></w:r></w:p></w:tc></w:tr>
      <w:tr><w:tc><w:p><w:r><w:rPr><w:b/></w:rPr><w:t>Covered Areas:</w:t></w:r></w:p></w:tc><w:tc><w:p><w:r><w:t>{$areas}</w:t></w:r></w:p></w:tc></w:tr>
      <w:tr><w:tc><w:p><w:r><w:rPr><w:b/></w:rPr><w:t>Number of Beneficiaries:</w:t></w:r></w:p></w:tc><w:tc><w:p><w:r><w:t>{$benCount}</w:t></w:r></w:p></w:tc></w:tr>
      <w:tr><w:tc><w:p><w:r><w:rPr><w:b/></w:rPr><w:t>Amount of Assistance Requested (Wages + PPE + GSIS):</w:t></w:r></w:p></w:tc><w:tc><w:p><w:r><w:t>{$reqFmt}</w:t></w:r></w:p></w:tc></w:tr>
      <w:tr><w:tc><w:p><w:r><w:rPr><w:b/></w:rPr><w:t>Source of Funds:</w:t></w:r></w:p></w:tc><w:tc><w:p><w:r><w:t>REGULAR GAA</w:t></w:r></w:p></w:tc></w:tr>
      <w:tr><w:tc><w:p><w:r><w:rPr><w:b/></w:rPr><w:t>Equity of Proponent ({$eqPct}% ACP Counterpart):</w:t></w:r></w:p></w:tc><w:tc><w:p><w:r><w:t>{$eqFmt}</w:t></w:r></w:p></w:tc></w:tr>
    </w:tbl>
    <w:p><w:r><w:t></w:t></w:r></w:p>
    <w:p><w:r><w:rPr><w:b/></w:rPr><w:t>Reviewed/Evaluated by: {$revName} ({$revDesig})</w:t></w:r></w:p>
    <w:p><w:r><w:rPr><w:b/></w:rPr><w:t>Recommending Approval: {$tssdName} ({$tssdDesig})</w:t></w:r></w:p>
  </w:body>
</w:document>
XML;

        $this->writeMinimalDocx($outPath, $documentXml);
    }

    private function writeMinimalDocx(string $outPath, string $documentXml): void
    {
        $zip = new ZipArchive();
        if ($zip->open($outPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true) {
            $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
            $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>');
            $zip->addFromString('word/document.xml', $documentXml);
            $zip->close();
        }
    }

    private function slugName(string $text): string
    {
        return preg_replace('/[^A-Za-z0-9_\-]/', '_', trim($text)) ?: 'Project';
    }
}