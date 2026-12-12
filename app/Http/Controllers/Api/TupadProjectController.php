<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BarangayOfficialProfile;
use App\Models\TupadBeneficiaryProfile;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

class TupadProjectController extends Controller
{
    public function index(Request $request)
    {
        $projects = DB::table('tupad_projects')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        $enriched = $projects->map(function ($p) {
            return $this->attachProjectMetrics($p);
        });

        return response()->json($enriched);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'project_name'            => 'required|string|max:255',
            'nature_of_work'          => 'required|array|min:1',
            'nature_of_work.*'        => 'required|string|max:255',
            'location_scope'          => 'nullable|in:lgu,district,province,region',
            'location'                => 'nullable|string|max:255',
            'province'                => 'nullable|string|max:120',
            'district'                => 'nullable|string|max:50',
            'division'                => 'required|string|max:50',
            'target_beneficiaries'    => 'required|integer|min:1|max:50000',
            'secret_key'              => 'nullable|string|max:64|unique:tupad_projects,secret_key',
            'allow_public_encoding'   => 'boolean',
            'days'                    => 'required|integer|min:1|max:120',
            'daily_wage'              => 'required|numeric|min:0',
            'ppe_rate'                => 'required|numeric|min:0',
            'gsis_rate'               => 'required|numeric|min:0',
            'acp_percentage'          => 'required|numeric|min:0|max:100',
            'adl_number'              => 'nullable|string|max:100',
            'period_coverage'         => 'nullable|string|max:150',
            'quarter'                 => 'nullable|string|max:20',
            'mode_of_implementation'  => 'nullable|string|max:120',
            'regional_director'       => 'nullable|string|max:150',
            'prepared_by_name'        => 'nullable|string|max:150',
            'prepared_by_designation' => 'nullable|string|max:150',
            'reviewed_by_name'        => 'nullable|string|max:150',
            'reviewed_by_designation' => 'nullable|string|max:150',
            'approved_by_name'        => 'nullable|string|max:150',
            'approved_by_designation' => 'nullable|string|max:150',
        ]);

        $loc = $this->resolveLocation($validated);

        $secretKey = !empty($validated['secret_key'])
            ? strtoupper(trim($validated['secret_key']))
            : strtoupper($validated['division'] . '-' . date('Y') . '-' . Str::random(6));

        $id = DB::table('tupad_projects')->insertGetId([
            'project_name'            => $validated['project_name'],
            'nature_of_work'          => json_encode(array_values($validated['nature_of_work'])),
            'location_scope'          => $loc['location_scope'],
            'location'                => $loc['location'],
            'province'                => $loc['province'],
            'district'                => $loc['district'],
            'division'                => $validated['division'],
            'target_beneficiaries'    => (int) $validated['target_beneficiaries'],
            'secret_key'              => $secretKey,
            'allow_public_encoding'   => $validated['allow_public_encoding'] ?? true,
            'days'                    => (int) $validated['days'],
            'daily_wage'              => (float) $validated['daily_wage'],
            'ppe_rate'                => (float) $validated['ppe_rate'],
            'gsis_rate'               => (float) $validated['gsis_rate'],
            'acp_percentage'          => (float) $validated['acp_percentage'],
            'adl_number'              => $validated['adl_number'] ?? null,
            'period_coverage'         => $validated['period_coverage'] ?? null,
            'quarter'                 => $validated['quarter'] ?? 'Q4',
            'mode_of_implementation'  => $validated['mode_of_implementation'] ?? 'DIRECT ADMINISTRATION',
            'regional_director'       => $validated['regional_director'] ?? 'IMELDA E. ROMANILLOS, CESO IV',
            'prepared_by_name'        => $validated['prepared_by_name'] ?? null,
            'prepared_by_designation' => $validated['prepared_by_designation'] ?? 'DOLE PO/FO Focal Person',
            'reviewed_by_name'        => $validated['reviewed_by_name'] ?? 'SHIRLEY ANN B. NEBRIJA',
            'reviewed_by_designation' => $validated['reviewed_by_designation'] ?? 'Sr. LEO/NLFO - Caretaker',
            'approved_by_name'        => $validated['approved_by_name'] ?? 'VIRGILIO A. DOROJA, JR.',
            'approved_by_designation' => $validated['approved_by_designation'] ?? 'Chief LEO/Head, TSSD',
            'created_by'              => $request->user()?->id,
            'created_at'              => now(),
            'updated_at'              => now(),
        ]);

        $project = DB::table('tupad_projects')->where('id', $id)->first();

        return response()->json([
            'success' => true,
            'message' => 'TUPAD Project created successfully.',
            'project' => $this->attachProjectMetrics($project),
        ], 201);
    }

    public function show($id)
    {
        $project = DB::table('tupad_projects')->where('id', $id)->first();
        if (!$project) {
            return response()->json(['message' => 'Project not found.'], 404);
        }

        $beneficiaries = DB::table('project_beneficiaries')
            ->where('tupad_project_id', $id)
            ->orderBy('barangay')
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->get();

        return response()->json([
            'project'       => $this->attachProjectMetrics($project),
            'beneficiaries' => $beneficiaries,
        ]);
    }

    public function update(Request $request, $id)
    {
        $project = DB::table('tupad_projects')->where('id', $id)->first();
        if (!$project) {
            return response()->json(['message' => 'Project not found.'], 404);
        }

        $validated = $request->validate([
            'project_name'            => 'required|string|max:255',
            'nature_of_work'          => 'required|array|min:1',
            'nature_of_work.*'        => 'required|string|max:255',
            'location_scope'          => 'nullable|in:lgu,district,province,region',
            'location'                => 'nullable|string|max:255',
            'province'                => 'nullable|string|max:120',
            'district'                => 'nullable|string|max:50',
            'division'                => 'required|string|max:50',
            'target_beneficiaries'    => 'required|integer|min:1|max:50000',
            'secret_key'              => "required|string|max:64|unique:tupad_projects,secret_key,{$id}",
            'allow_public_encoding'   => 'boolean',
            'days'                    => 'required|integer|min:1|max:120',
            'daily_wage'              => 'required|numeric|min:0',
            'ppe_rate'                => 'required|numeric|min:0',
            'gsis_rate'               => 'required|numeric|min:0',
            'acp_percentage'          => 'required|numeric|min:0|max:100',
            'adl_number'              => 'nullable|string|max:100',
            'period_coverage'         => 'nullable|string|max:150',
            'quarter'                 => 'nullable|string|max:20',
            'mode_of_implementation'  => 'nullable|string|max:120',
            'regional_director'       => 'nullable|string|max:150',
            'prepared_by_name'        => 'nullable|string|max:150',
            'prepared_by_designation' => 'nullable|string|max:150',
            'reviewed_by_name'        => 'nullable|string|max:150',
            'reviewed_by_designation' => 'nullable|string|max:150',
            'approved_by_name'        => 'nullable|string|max:150',
            'approved_by_designation' => 'nullable|string|max:150',
        ]);

        $loc = $this->resolveLocation($validated);

        DB::table('tupad_projects')->where('id', $id)->update([
            'project_name'            => $validated['project_name'],
            'nature_of_work'          => json_encode(array_values($validated['nature_of_work'])),
            'location_scope'          => $loc['location_scope'],
            'location'                => $loc['location'],
            'province'                => $loc['province'],
            'district'                => $loc['district'],
            'division'                => $validated['division'],
            'target_beneficiaries'    => (int) $validated['target_beneficiaries'],
            'secret_key'              => strtoupper(trim($validated['secret_key'])),
            'allow_public_encoding'   => $validated['allow_public_encoding'] ?? true,
            'days'                    => (int) $validated['days'],
            'daily_wage'              => (float) $validated['daily_wage'],
            'ppe_rate'                => (float) $validated['ppe_rate'],
            'gsis_rate'               => (float) $validated['gsis_rate'],
            'acp_percentage'          => (float) $validated['acp_percentage'],
            'adl_number'              => $validated['adl_number'] ?? null,
            'period_coverage'         => $validated['period_coverage'] ?? null,
            'quarter'                 => $validated['quarter'] ?? 'Q4',
            'mode_of_implementation'  => $validated['mode_of_implementation'] ?? 'DIRECT ADMINISTRATION',
            'regional_director'       => $validated['regional_director'] ?? 'IMELDA E. ROMANILLOS, CESO IV',
            'prepared_by_name'        => $validated['prepared_by_name'] ?? null,
            'prepared_by_designation' => $validated['prepared_by_designation'] ?? 'DOLE PO/FO Focal Person',
            'reviewed_by_name'        => $validated['reviewed_by_name'] ?? 'SHIRLEY ANN B. NEBRIJA',
            'reviewed_by_designation' => $validated['reviewed_by_designation'] ?? 'Sr. LEO/NLFO - Caretaker',
            'approved_by_name'        => $validated['approved_by_name'] ?? 'VIRGILIO A. DOROJA, JR.',
            'approved_by_designation' => $validated['approved_by_designation'] ?? 'Chief LEO/Head, TSSD',
            'updated_at'              => now(),
        ]);

        $updated = DB::table('tupad_projects')->where('id', $id)->first();

        return response()->json([
            'success' => true,
            'message' => 'Project updated successfully.',
            'project' => $this->attachProjectMetrics($updated),
        ]);
    }

    /**
     * Where may this project's beneficiaries live?
     *   lgu      one municipality/city (location + province + district required)
     *   district any LGU inside one province, limited to chosen district(s) e.g. Samar 2nd
     *   province any LGU inside one province (province required)
     *   region   any LGU in Region VIII
     */
    private function resolveLocation(array $v): array
    {
        $scope    = $v['location_scope'] ?? 'lgu';
        $location = trim((string) ($v['location'] ?? ''));
        $province = trim((string) ($v['province'] ?? ''));

        $errors = [];
        if ($scope === 'lgu' && $location === '') {
            $errors['location'] = ['Municipality is required for a single-LGU project.'];
        }
        if ($scope !== 'region' && $province === '') {
            $errors['province'] = ['Province is required.'];
        }

        // district scope: normalise "2nd, 1ST" -> "1ST,2ND"
        $districts = collect(explode(',', (string) ($v['district'] ?? '')))
            ->map(fn ($d) => strtoupper(trim($d)))
            ->filter()
            ->unique()
            ->sort()
            ->values()
            ->implode(',');
        if ($scope === 'district' && $districts === '') {
            $errors['district'] = ['Choose at least one district.'];
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'location_scope' => $scope,
            'location'       => $scope === 'lgu' ? $location : 'ALL LGUS',
            'province'       => $scope === 'region' ? 'REGION VIII' : strtoupper($province),
            'district'       => $scope === 'lgu'
                ? strtoupper(trim((string) ($v['district'] ?? '')))
                : ($scope === 'district' ? $districts : ''),
        ];
    }

    private function scopeOf(object $project): string
    {
        $s = strtolower((string) ($project->location_scope ?? 'lgu'));
        return in_array($s, ['lgu', 'district', 'province', 'region'], true) ? $s : 'lgu';
    }

    public function updateSignatories(Request $request, $id)
    {
        $project = DB::table('tupad_projects')->where('id', $id)->first();
        if (!$project) {
            return response()->json(['message' => 'Project not found.'], 404);
        }

        $validated = $request->validate([
            'signatories' => 'required|array',
        ]);

        DB::table('tupad_projects')
            ->where('id', $id)
            ->update([
                'signatories' => json_encode($validated['signatories']),
                'updated_at'  => now(),
            ]);

        $updated = DB::table('tupad_projects')->where('id', $id)->first();

        return response()->json([
            'success' => true,
            'message' => 'Document signatories saved successfully.',
            'project' => $this->attachProjectMetrics($updated),
        ]);
    }

    public function destroy($id)
    {
        $deleted = DB::table('tupad_projects')->where('id', $id)->delete();
        if (!$deleted) {
            return response()->json(['message' => 'Project not found.'], 404);
        }

        return response()->json([
            'success' => true,
            'message' => 'Project deleted successfully.',
        ]);
    }

    public function storeBeneficiary(Request $request, $projectId)
    {
        $project = DB::table('tupad_projects')->where('id', $projectId)->first();
        if (!$project) {
            return response()->json(['message' => 'Project not found.'], 404);
        }

        $encoder = $request->user()?->name ?? 'DOLE Staff';
        return $this->insertBeneficiaryRecord($request, $project, $encoder);
    }

    public function updateBeneficiary(Request $request, $projectId, $beneficiaryId)
    {
        $project = DB::table('tupad_projects')->where('id', $projectId)->first();
        if (!$project) {
            return response()->json(['message' => 'Project not found.'], 404);
        }

        return $this->modifyBeneficiaryRecord($request, $project, $beneficiaryId);
    }

    public function destroyBeneficiary($projectId, $beneficiaryId)
    {
        $deleted = DB::table('project_beneficiaries')
            ->where('tupad_project_id', $projectId)
            ->where('id', $beneficiaryId)
            ->delete();

        if (!$deleted) {
            return response()->json(['message' => 'Beneficiary not found.'], 404);
        }

        return response()->json([
            'success' => true,
            'message' => 'Beneficiary removed from project.',
        ]);
    }

    public function bulkDestroyBeneficiaries(Request $request, $projectId)
    {
        $validated = $request->validate([
            'ids'   => 'required|array|min:1',
            'ids.*' => 'integer',
        ]);

        $deleted = DB::table('project_beneficiaries')
            ->where('tupad_project_id', $projectId)
            ->whereIn('id', $validated['ids'])
            ->delete();

        return response()->json([
            'success' => true,
            'deleted' => $deleted,
            'message' => "Removed {$deleted} flagged beneficiary record(s).",
        ]);
    }

    /**
     * Import LOB Excel (.xlsx / .xls) AND run fast 1-Year TUPAD + Barangay Officials check immediately
     */
    public function importLob(Request $request, $projectId)
    {
        set_time_limit(300);
        ini_set('memory_limit', '384M');

        $project = DB::table('tupad_projects')->where('id', $projectId)->first();
        if (!$project) {
            return response()->json(['message' => 'Project not found.'], 404);
        }

        $request->validate([
            'lob_file' => 'required|file|mimes:xlsx,xls|max:15360',
        ]);

        $file = $request->file('lob_file');
        $spreadsheet = IOFactory::load($file->getPathname());
        $sheet = $spreadsheet->getActiveSheet();
        $highestRow = $sheet->getHighestDataRow();

        $headerRow = 12;
        for ($r = 1; $r <= min(25, $highestRow); $r++) {
            $val = strtolower(trim((string) $sheet->getCell("B{$r}")->getValue()));
            if (str_contains($val, 'first name')) {
                $headerRow = $r;
                break;
            }
        }

        $currentCount = DB::table('project_beneficiaries')
            ->where('tupad_project_id', $projectId)
            ->count();

        $existingKeys = DB::table('project_beneficiaries')
            ->where('tupad_project_id', $projectId)
            ->get(['first_name', 'middle_name', 'last_name'])
            ->map(fn ($b) => strtolower(trim($b->first_name) . '|' . trim($b->middle_name ?? '') . '|' . trim($b->last_name)))
            ->flip()
            ->all();

        $defaultWage = (float) $project->days * (float) $project->daily_wage;
        $defaultPpe  = (float) $project->ppe_rate;
        $encoder     = $request->user()?->name ?? 'DOLE Staff (Excel Import)';
        $scope       = $this->scopeOf($project);
        $defCity     = $scope === 'lgu' ? strtoupper($project->location) : '';
        $defProv     = $scope === 'region' ? '' : strtoupper($project->province);
        $defDist     = $scope === 'lgu' ? strtoupper($project->district ?? '') : '';

        $toInsert     = [];
        $skippedDupes = 0;
        $skippedLimit = 0;

        for ($r = $headerRow + 1; $r <= $highestRow; $r++) {
            $firstName = strtoupper(trim((string) $sheet->getCell("B{$r}")->getValue()));
            $lastName  = strtoupper(trim((string) $sheet->getCell("D{$r}")->getValue()));

            if ($firstName === '' || $lastName === '') {
                continue;
            }

            if (($currentCount + count($toInsert)) >= $project->target_beneficiaries) {
                $skippedLimit++;
                continue;
            }

            $middleName = strtoupper(trim((string) $sheet->getCell("C{$r}")->getValue()));
            $extName    = strtoupper(trim((string) $sheet->getCell("E{$r}")->getValue()));
            $key        = strtolower("{$firstName}|{$middleName}|{$lastName}");

            if (isset($existingKeys[$key])) {
                $skippedDupes++;
                continue;
            }
            $existingKeys[$key] = true;

            $rawDate   = $sheet->getCell("F{$r}")->getValue();
            $birthdate = null;
            if (is_numeric($rawDate) && $rawDate > 0) {
                try {
                    $birthdate = ExcelDate::excelToDateTimeObject($rawDate)->format('Y-m-d');
                } catch (\Throwable $e) {
                    $birthdate = null;
                }
            } elseif (!empty($rawDate)) {
                try {
                    $birthdate = Carbon::parse((string) $rawDate)->format('Y-m-d');
                } catch (\Throwable $e) {
                    $birthdate = null;
                }
            }

            $rawAge = (int) $sheet->getCell("U{$r}")->getCalculatedValue();
            $age    = $rawAge > 0 ? $rawAge : ($birthdate ? Carbon::parse($birthdate)->age : 0);

            $rawWage = $sheet->getCell("Z{$r}")->getCalculatedValue();
            $rawPpe  = $sheet->getCell("AA{$r}")->getCalculatedValue();

            $toInsert[] = [
                'tupad_project_id'           => $project->id,
                'first_name'                 => $firstName,
                'middle_name'                => $middleName,
                'last_name'                  => $lastName,
                'extension_name'             => $extName,
                'birthdate'                  => $birthdate,
                'age'                        => $age,
                'barangay'                   => strtoupper(trim((string) $sheet->getCell("G{$r}")->getValue())) ?: 'VARIOUS',
                'city_municipality'          => strtoupper(trim((string) $sheet->getCell("H{$r}")->getValue())) ?: $defCity,
                'province'                   => strtoupper(trim((string) $sheet->getCell("I{$r}")->getValue())) ?: $defProv,
                'district'                   => strtoupper(trim((string) $sheet->getCell("J{$r}")->getValue())) ?: $defDist,
                'id_type'                    => strtoupper(trim((string) $sheet->getCell("K{$r}")->getValue())) ?: 'NATIONAL ID',
                'id_number'                  => strtoupper(trim((string) $sheet->getCell("L{$r}")->getValue())),
                'contact_number'             => trim((string) $sheet->getCell("M{$r}")->getValue()),
                'epayment_account'           => trim((string) $sheet->getCell("N{$r}")->getValue()),
                'beneficiary_type'           => strtoupper(trim((string) $sheet->getCell("O{$r}")->getValue())) ?: 'TUPAD',
                'is_4ps'                     => strtoupper(trim((string) $sheet->getCell("P{$r}")->getValue())) ?: 'NO',
                'exited_4ps'                 => strtoupper(trim((string) $sheet->getCell("Q{$r}")->getValue())) ?: 'NO',
                'occupation'                 => strtoupper(trim((string) $sheet->getCell("R{$r}")->getValue())) ?: 'LABORER',
                'sex'                        => strtoupper(trim((string) $sheet->getCell("S{$r}")->getValue())) ?: 'MALE',
                'civil_status'               => strtoupper(trim((string) $sheet->getCell("T{$r}")->getValue())) ?: 'SINGLE',
                'avg_monthly_income'         => (float) ($sheet->getCell("V{$r}")->getCalculatedValue() ?: 3000),
                'dependent_name'             => strtoupper(trim((string) $sheet->getCell("W{$r}")->getValue())),
                'interested_wage_employment' => strtoupper(trim((string) $sheet->getCell("X{$r}")->getValue())) ?: 'YES',
                'skills_training'            => strtoupper(trim((string) $sheet->getCell("Y{$r}")->getValue())) ?: 'NONE',
                'wage'                       => is_numeric($rawWage) && $rawWage > 0 ? (float) $rawWage : $defaultWage,
                'ppe'                        => is_numeric($rawPpe) && $rawPpe > 0 ? (float) $rawPpe : $defaultPpe,
                'encoded_by'                 => $encoder,
                'created_at'                 => now(),
                'updated_at'                 => now(),
            ];
        }

        foreach (array_chunk($toInsert, 200) as $chunk) {
            DB::table('project_beneficiaries')->insert($chunk);
        }

        $allBeneficiaries = DB::table('project_beneficiaries')
            ->where('tupad_project_id', $projectId)
            ->orderBy('barangay')
            ->orderBy('last_name')
            ->get();

        $eligibilityReport = $this->evaluateBeneficiariesEligibility($project, $allBeneficiaries);

        return response()->json([
            'success'            => true,
            'imported'           => count($toInsert),
            'skipped_dupes'      => $skippedDupes,
            'skipped_limit'      => $skippedLimit,
            'eligibility_report' => $eligibilityReport,
            'message'            => 'Imported ' . count($toInsert) . ' beneficiaries from LOB Excel.',
        ]);
    }

    /**
     * Manual Eligibility Check button endpoint
     */
    public function checkEligibility(Request $request, $projectId)
    {
        set_time_limit(300);

        $project = DB::table('tupad_projects')->where('id', $projectId)->first();
        if (!$project) {
            return response()->json(['message' => 'Project not found.'], 404);
        }

        $beneficiaries = DB::table('project_beneficiaries')
            ->where('tupad_project_id', $projectId)
            ->orderBy('barangay')
            ->orderBy('last_name')
            ->get();

        $report = $this->evaluateBeneficiariesEligibility($project, $beneficiaries);
        return response()->json($report);
    }

    /**
     * Fast Eligibility Engine:
     * 1. 1-Year TUPAD Availment (Master DB + Other Projects)
     * 2. Barangay Officials: uses ONLY first_name, middle_name, last_name, and LGU
     *    - HARD MATCH: First + Middle + Last + LGU match
     *    - SOFT MATCH: First + Last + LGU match (when middle name is missing)
     */
    private function evaluateBeneficiariesEligibility(object $project, $beneficiaries): array
    {
        $now = Carbon::now();
        $oneYearCutoffDate = $now->copy()->subDays(365)->format('Y-m-d');
        $oneYearCutoffTs   = $now->copy()->subDays(365)->format('Y-m-d H:i:s');

        if ($beneficiaries->isEmpty()) {
            return [
                'total_checked'  => 0,
                'flagged_count'  => 0,
                'clean_count'    => 0,
                'reference_date' => $now->format('Y-m-d'),
                'cutoff_date'    => $oneYearCutoffDate,
                'tupad_dupes'    => [],
                'officials'      => [],
                'flagged_map'    => (object) [],
            ];
        }

        $lastNames = $beneficiaries
            ->map(fn ($b) => $this->normName($b->last_name ?? ''))
            ->filter(fn ($l) => $l !== '')
            ->unique()
            ->values()
            ->all();

        $tupadLookup = [];

        // 1A. Check TUPAD Master Table
        $tupadTable = null;
        foreach (['tupad_beneficiaries_prorfile', 'tupad_beneficiary_profiles', 'tupad_beneficiaries'] as $cand) {
            if (Schema::hasTable($cand)) {
                $tupadTable = $cand;
                break;
            }
        }
        if (!$tupadTable && class_exists(TupadBeneficiaryProfile::class)) {
            $t = (new TupadBeneficiaryProfile())->getTable();
            if (Schema::hasTable($t)) {
                $tupadTable = $t;
            }
        }

        if ($tupadTable && !empty($lastNames)) {
            $extCol  = Schema::hasColumn($tupadTable, 'ext_name') ? 'ext_name'
                : (Schema::hasColumn($tupadTable, 'extension_name') ? 'extension_name'
                : (Schema::hasColumn($tupadTable, 'suffix') ? 'suffix' : null));
            $bdayCol = Schema::hasColumn($tupadTable, 'birth_date') ? 'birth_date'
                : (Schema::hasColumn($tupadTable, 'birthdate') ? 'birthdate' : null);

            $hasCreatedAt = Schema::hasColumn($tupadTable, 'created_at');
            $hasStartDate = Schema::hasColumn($tupadTable, 'start_date');

            $cols = ['first_name', 'middle_name', 'last_name'];
            if ($extCol) $cols[] = "{$extCol} as ext_val";
            if ($bdayCol) $cols[] = "{$bdayCol} as bday_val";
            if ($hasCreatedAt) $cols[] = 'created_at';
            if ($hasStartDate) $cols[] = 'start_date';

            foreach (array_chunk($lastNames, 300) as $chunk) {
                $placeholders = implode(',', array_fill(0, count($chunk), '?'));
                $query = DB::table($tupadTable)
                    ->select($cols)
                    ->whereRaw("LOWER(TRIM(last_name)) IN ({$placeholders})", $chunk);

                if ($hasCreatedAt && $hasStartDate) {
                    $query->where(function ($q) use ($oneYearCutoffTs, $oneYearCutoffDate) {
                        $q->where('created_at', '>=', $oneYearCutoffTs)
                          ->orWhere('start_date', '>=', $oneYearCutoffDate);
                    });
                } elseif ($hasCreatedAt) {
                    $query->where('created_at', '>=', $oneYearCutoffTs);
                } elseif ($hasStartDate) {
                    $query->where('start_date', '>=', $oneYearCutoffDate);
                }

                foreach ($query->get() as $t) {
                    $f = $this->normName($t->first_name ?? '');
                    $l = $this->normName($t->last_name ?? '');
                    if ($f !== '' && $l !== '') {
                        $refDate = $t->start_date ?? ($t->created_at ?? null);
                        $tupadLookup["{$f}|{$l}"][] = [
                            'm'      => $this->normName($t->middle_name ?? ''),
                            'ext'    => $this->normName($t->ext_val ?? ''),
                            'bday'   => $this->normDate($t->bday_val ?? null),
                            'date'   => $this->normDate($refDate),
                            'source' => 'TUPAD Master DB',
                        ];
                    }
                }
            }
        }

        // 1B. Cross-check OTHER TUPAD Projects in project_beneficiaries
        if (!empty($lastNames)) {
            foreach (array_chunk($lastNames, 300) as $chunk) {
                $placeholders = implode(',', array_fill(0, count($chunk), '?'));
                $otherProjRows = DB::table('project_beneficiaries as pb')
                    ->join('tupad_projects as tp', 'tp.id', '=', 'pb.tupad_project_id')
                    ->select(
                        'pb.first_name',
                        'pb.middle_name',
                        'pb.last_name',
                        'pb.extension_name',
                        'pb.birthdate',
                        'pb.created_at',
                        'tp.id as project_id',
                        'tp.project_name'
                    )
                    ->where('pb.tupad_project_id', '!=', $project->id)
                    ->where('pb.created_at', '>=', $oneYearCutoffTs)
                    ->whereRaw("LOWER(TRIM(pb.last_name)) IN ({$placeholders})", $chunk)
                    ->get();

                foreach ($otherProjRows as $row) {
                    $f = $this->normName($row->first_name ?? '');
                    $l = $this->normName($row->last_name ?? '');
                    if ($f !== '' && $l !== '') {
                        $tupadLookup["{$f}|{$l}"][] = [
                            'm'      => $this->normName($row->middle_name ?? ''),
                            'ext'    => $this->normName($row->extension_name ?? ''),
                            'bday'   => $this->normDate($row->birthdate ?? null),
                            'date'   => $this->normDate($row->created_at ?? null),
                            'source' => "Project #{$row->project_id}: {$row->project_name}",
                            'project_id'   => (int) $row->project_id,
                            'project_name' => $row->project_name,
                        ];
                    }
                }
            }
        }

        // 2. Check Barangay Officials using ONLY first_name, middle_name, last_name, and LGU
        $officialsLookup = [];
        $offTable = null;
        if (class_exists(BarangayOfficialProfile::class)) {
            $t = (new BarangayOfficialProfile())->getTable();
            if (Schema::hasTable($t)) {
                $offTable = $t;
            }
        } elseif (Schema::hasTable('barangay_official_profiles')) {
            $offTable = 'barangay_official_profiles';
        }

        $compactLastNames = collect($lastNames)
            ->map(fn ($l) => $this->normKey($l))
            ->filter(fn ($l) => $l !== '')
            ->unique()
            ->values()
            ->all();

        if ($offTable && !empty($compactLastNames)) {
            $lguCol = null;
            foreach (['city_municipality', 'municipality', 'lgu', 'city'] as $candCol) {
                if (Schema::hasColumn($offTable, $candCol)) {
                    $lguCol = $candCol;
                    break;
                }
            }

            $offCols = ['first_name', 'middle_name', 'last_name', 'position'];
            if ($lguCol) $offCols[] = "{$lguCol} as lgu_val";
            if (Schema::hasColumn($offTable, 'barangay')) $offCols[] = 'barangay';

            foreach (array_chunk($compactLastNames, 300) as $chunk) {
                $placeholders = implode(',', array_fill(0, count($chunk), '?'));
                $rows = DB::table($offTable)
                    ->select($offCols)
                    ->whereRaw("REPLACE(REPLACE(LOWER(TRIM(last_name)), ' ', ''), '-', '') IN ({$placeholders})", $chunk)
                    ->get();

                foreach ($rows as $off) {
                    $f   = $this->normKey($off->first_name ?? '');
                    $l   = $this->normKey($off->last_name ?? '');
                    $lgu = $this->normLgu($off->lgu_val ?? '');

                    if ($f !== '' && $l !== '') {
                        $officialsLookup["{$f}|{$l}"][] = [
                            'm'       => $this->normKey($off->middle_name ?? ''),
                            'lgu'     => $lgu,
                            'lgu_raw' => $off->lgu_val ?? '',
                            'brgy'    => $off->barangay ?? '',
                            'pos'     => $off->position ?? 'Barangay Official',
                        ];
                    }
                }
            }
        }

        // 3. Evaluate each beneficiary in O(1)
        $tupadDupes = [];
        $officials  = [];
        $flaggedMap = [];

        foreach ($beneficiaries as $b) {
            $fClean   = $this->normName($b->first_name ?? '');
            $mClean   = $this->normName($b->middle_name ?? '');
            $lClean   = $this->normName($b->last_name ?? '');
            $extClean = $this->normName($b->extension_name ?? '');
            $bday     = $this->normDate($b->birthdate ?? null);

            if ($fClean === '' || $lClean === '') {
                continue;
            }

            $lookupKey = "{$fClean}|{$lClean}";
            $fullName  = trim("{$b->first_name} {$b->middle_name} {$b->last_name} {$b->extension_name}");
            $flags     = [];

            // CHECK 1: 1-Year TUPAD Availment (Master DB + Other Projects)
            if (isset($tupadLookup[$lookupKey])) {
                $matchType  = null;
                $matchedHit = null;

                foreach ($tupadLookup[$lookupKey] as $t) {
                    $extMatch     = ($t['ext'] === $extClean);
                    $bdayMatch    = ($bday !== '' && $t['bday'] !== '' && $bday === $t['bday']);
                    $midExact     = ($mClean !== '' && $t['m'] !== '' && $mClean === $t['m']);
                    $midBothEmpty = ($mClean === '' && $t['m'] === '');

                    if (($midExact || $midBothEmpty) && $extMatch && ($bdayMatch || $t['bday'] === '' || $bday === '')) {
                        $matchType  = 'HARD MATCH';
                        $matchedHit = $t;
                        break;
                    }

                    if ($bdayMatch || !$matchedHit) {
                        $matchType  = 'SOFT MATCH';
                        $matchedHit = $t;
                    }
                }

                if ($matchedHit) {
                    $dateStr = $matchedHit['date'] ?: 'within 1 year';
                    $src     = $matchedHit['source'] ?? 'TUPAD DB';
                    $reason  = "[{$matchType}] Availed TUPAD on {$dateStr} ({$src})";
                    $tupadDupes[] = [
                        'id'         => $b->id,
                        'full_name'  => $fullName,
                        'barangay'   => $b->barangay,
                        'match_type' => $matchType,
                        'reason'     => $reason,
                        'project_id'   => $matchedHit['project_id'] ?? null,
                        'project_name' => $matchedHit['project_name'] ?? null,
                    ];
                    $flags[] = $reason;
                }
            }

            // CHECK 2: Barangay Officials (ONLY first_name, middle_name, last_name, and LGU)
            $offLookupKey = $this->normKey($b->first_name ?? '') . '|' . $this->normKey($b->last_name ?? '');
            $offMidClean  = $this->normKey($b->middle_name ?? '');
            $benLgu       = $this->normLgu($b->city_municipality ?: $project->location);

            if (isset($officialsLookup[$offLookupKey])) {
                $hardHit = null;
                $softHit = null;

                foreach ($officialsLookup[$offLookupKey] as $off) {
                    // Require LGU match (if LGU data exists on both sides)
                    $lguMatches = ($benLgu === '' || $off['lgu'] === '' || $benLgu === $off['lgu']);
                    if (!$lguMatches) {
                        continue;
                    }

                    if ($offMidClean !== '' && $off['m'] !== '' && $offMidClean === $off['m']) {
                        // First + Middle + Last + LGU match => HARD MATCH
                        $hardHit = $off;
                        break;
                    } elseif ($offMidClean === '' || $off['m'] === '') {
                        // First + Last + LGU match, no middle name => SOFT MATCH
                        $softHit = $off;
                    }
                }

                $hit = $hardHit ?: $softHit;
                if ($hit) {
                    $matchType = $hardHit ? 'HARD MATCH' : 'SOFT MATCH';
                    $loc       = trim(implode(', ', array_filter([$hit['brgy'], $hit['lgu_raw']])));
                    $reason    = "[{$matchType}] {$hit['pos']}" . ($loc ? " ({$loc})" : '');

                    $officials[] = [
                        'id'         => $b->id,
                        'full_name'  => $fullName,
                        'barangay'   => $b->barangay,
                        'match_type' => $matchType,
                        'reason'     => $reason,
                    ];
                    $flags[] = $reason;
                }
            }

            if (!empty($flags)) {
                $flaggedMap[$b->id] = $flags;
            }
        }

        $flaggedCount = count($flaggedMap);

        return [
            'total_checked'  => $beneficiaries->count(),
            'flagged_count'  => $flaggedCount,
            'clean_count'    => $beneficiaries->count() - $flaggedCount,
            'reference_date' => $now->format('Y-m-d'),
            'cutoff_date'    => $oneYearCutoffDate,
            'tupad_dupes'    => $tupadDupes,
            'officials'      => $officials,
            'flagged_map'    => (object) $flaggedMap,
        ];
    }

    private function normName(?string $val): string
    {
        return strtolower(trim(preg_replace('/\s+/', ' ', (string) $val)));
    }

    private function normKey(?string $val): string
    {
        return preg_replace('/[^a-z0-9]/', '', strtolower((string) $val));
    }

    private function normLgu(?string $val): string
    {
        $s = strtolower(trim((string) $val));
        $s = preg_replace('/\b(city of|municipality of|city|municipality)\b/i', '', $s);
        return preg_replace('/[^a-z0-9]/', '', $s);
    }

    private function normDate($val): string
    {
        if (empty($val)) {
            return '';
        }
        try {
            return Carbon::parse((string) $val)->format('Y-m-d');
        } catch (\Throwable $e) {
            return '';
        }
    }

    // =========================================================================
    // PUBLIC SECRET-KEY ENDPOINTS
    // =========================================================================

    public function verifySecretKey(Request $request)
    {
        $request->validate(['secret_key' => 'required|string']);

        $key = strtoupper(trim($request->secret_key));
        $project = DB::table('tupad_projects')->where('secret_key', $key)->first();

        if (!$project) {
            return response()->json(['message' => 'Invalid Secret Key.'], 404);
        }
        if (!$project->allow_public_encoding) {
            return response()->json(['message' => 'Public encoding for this project has been locked.'], 403);
        }

        $beneficiaries = DB::table('project_beneficiaries')
            ->where('tupad_project_id', $project->id)
            ->orderByDesc('id')
            ->get();

        return response()->json([
            'success'       => true,
            'project'       => $this->attachProjectMetrics($project),
            'beneficiaries' => $beneficiaries,
        ]);
    }

    public function publicStoreBeneficiary(Request $request)
    {
        $request->validate([
            'secret_key'   => 'required|string',
            'encoder_name' => 'nullable|string|max:120',
        ]);

        $project = DB::table('tupad_projects')
            ->where('secret_key', strtoupper(trim($request->secret_key)))
            ->first();

        if (!$project || !$project->allow_public_encoding) {
            return response()->json(['message' => 'Invalid or locked Secret Key.'], 403);
        }

        $encoder = $request->filled('encoder_name')
            ? 'FO/LGU: ' . trim($request->encoder_name)
            : 'FO/LGU Encoder';

        return $this->insertBeneficiaryRecord($request, $project, $encoder);
    }

    public function publicUpdateBeneficiary(Request $request, $beneficiaryId)
    {
        $request->validate(['secret_key' => 'required|string']);

        $project = DB::table('tupad_projects')
            ->where('secret_key', strtoupper(trim($request->secret_key)))
            ->first();

        if (!$project || !$project->allow_public_encoding) {
            return response()->json(['message' => 'Invalid or locked Secret Key.'], 403);
        }

        return $this->modifyBeneficiaryRecord($request, $project, $beneficiaryId);
    }

    public function publicDestroyBeneficiary(Request $request, $beneficiaryId)
    {
        $request->validate(['secret_key' => 'required|string']);

        $project = DB::table('tupad_projects')
            ->where('secret_key', strtoupper(trim($request->secret_key)))
            ->first();

        if (!$project || !$project->allow_public_encoding) {
            return response()->json(['message' => 'Invalid or locked Secret Key.'], 403);
        }

        $deleted = DB::table('project_beneficiaries')
            ->where('tupad_project_id', $project->id)
            ->where('id', $beneficiaryId)
            ->delete();

        if (!$deleted) {
            return response()->json(['message' => 'Beneficiary record not found.'], 404);
        }

        return response()->json(['success' => true, 'message' => 'Beneficiary deleted.']);
    }

    // =========================================================================
    // INTERNAL HELPERS
    // =========================================================================

    private function insertBeneficiaryRecord(Request $request, object $project, string $encodedBy)
    {
        $currentCount = DB::table('project_beneficiaries')
            ->where('tupad_project_id', $project->id)
            ->count();

        if ($currentCount >= $project->target_beneficiaries) {
            return response()->json([
                'message' => "Target limit reached ({$currentCount} / {$project->target_beneficiaries} beneficiaries already encoded)."
            ], 422);
        }

        $data = $this->validateBeneficiaryPayload($request, $project);

        $duplicate = DB::table('project_beneficiaries')
            ->where('tupad_project_id', $project->id)
            ->whereRaw('LOWER(first_name) = ?', [strtolower($data['first_name'])])
            ->whereRaw('LOWER(last_name) = ?', [strtolower($data['last_name'])])
            ->whereRaw('LOWER(COALESCE(middle_name, "")) = ?', [strtolower($data['middle_name'] ?? '')])
            ->exists();

        if ($duplicate) {
            return response()->json([
                'message' => "{$data['first_name']} {$data['last_name']} is already encoded in this project."
            ], 422);
        }

        $id = DB::table('project_beneficiaries')->insertGetId(array_merge($data, [
            'tupad_project_id' => $project->id,
            'encoded_by'       => $encodedBy,
            'created_at'       => now(),
            'updated_at'       => now(),
        ]));

        $newCount = $currentCount + 1;

        return response()->json([
            'success'       => true,
            'id'            => $id,
            'encoded_count' => $newCount,
            'message'       => "Beneficiary encoded ({$newCount} / {$project->target_beneficiaries}).",
        ], 201);
    }

    private function modifyBeneficiaryRecord(Request $request, object $project, $beneficiaryId)
    {
        $exists = DB::table('project_beneficiaries')
            ->where('tupad_project_id', $project->id)
            ->where('id', $beneficiaryId)
            ->exists();

        if (!$exists) {
            return response()->json(['message' => 'Beneficiary not found in this project.'], 404);
        }

        $data = $this->validateBeneficiaryPayload($request, $project);

        DB::table('project_beneficiaries')
            ->where('id', $beneficiaryId)
            ->update(array_merge($data, ['updated_at' => now()]));

        return response()->json(['success' => true, 'message' => 'Beneficiary updated successfully.']);
    }

    private function validateBeneficiaryPayload(Request $request, object $project): array
    {
        $validated = $request->validate([
            'first_name'                 => 'required|string|max:120',
            'middle_name'                => 'nullable|string|max:120',
            'last_name'                  => 'required|string|max:120',
            'extension_name'             => 'nullable|string|max:30',
            'birthdate'                  => 'required|date',
            'age'                        => 'nullable|integer|min:15|max:110',
            'barangay'                   => 'required|string|max:150',
            'city_municipality'          => 'required|string|max:150',
            'province'                   => 'nullable|string|max:120',
            'district'                   => 'nullable|string|max:50',
            'id_type'                    => 'required|string|max:80',
            'id_number'                  => 'required|string|max:100',
            'contact_number'             => 'nullable|string|max:50',
            'epayment_account'           => 'nullable|string|max:100',
            'beneficiary_type'           => 'nullable|string|max:50',
            'is_4ps'                     => 'nullable|string|max:10',
            'exited_4ps'                 => 'nullable|string|max:10',
            'occupation'                 => 'nullable|string|max:100',
            'sex'                        => 'required|string|max:20',
            'civil_status'               => 'required|string|max:30',
            'avg_monthly_income'         => 'nullable|numeric|min:0',
            'dependent_name'             => 'required|string|max:180',
            'interested_wage_employment' => 'nullable|string|max:10',
            'skills_training'            => 'nullable|string|max:120',
            'wage'                       => 'required|numeric|min:0',
            'ppe'                        => 'required|numeric|min:0',
        ]);

        $age = !empty($validated['age'])
            ? (int) $validated['age']
            : Carbon::parse($validated['birthdate'])->age;

        return [
            'first_name'                 => strtoupper(trim($validated['first_name'])),
            'middle_name'                => strtoupper(trim($validated['middle_name'] ?? '')),
            'last_name'                  => strtoupper(trim($validated['last_name'])),
            'extension_name'             => strtoupper(trim($validated['extension_name'] ?? '')),
            'birthdate'                  => $validated['birthdate'],
            'age'                        => $age,
            'barangay'                   => strtoupper(trim($validated['barangay'])),
            'city_municipality'          => strtoupper(trim($validated['city_municipality'] ?: $project->location)),
            'province'                   => strtoupper(trim($validated['province'] ?: $project->province)),
            'district'                   => strtoupper(trim($validated['district'] ?: ($project->district ?? ''))),
            'id_type'                    => strtoupper(trim($validated['id_type'])),
            'id_number'                  => strtoupper(trim($validated['id_number'])),
            'contact_number'             => trim($validated['contact_number'] ?? ''),
            'epayment_account'           => trim($validated['epayment_account'] ?? ''),
            'beneficiary_type'           => strtoupper(trim($validated['beneficiary_type'] ?? 'TUPAD')),
            'is_4ps'                     => strtoupper(trim($validated['is_4ps'] ?? 'NO')),
            'exited_4ps'                 => strtoupper(trim($validated['exited_4ps'] ?? 'NO')),
            'occupation'                 => strtoupper(trim($validated['occupation'] ?? 'LABORER')),
            'sex'                        => strtoupper(trim($validated['sex'])),
            'civil_status'               => strtoupper(trim($validated['civil_status'])),
            'avg_monthly_income'         => (float) ($validated['avg_monthly_income'] ?? 3000.00),
            'dependent_name'             => strtoupper(trim($validated['dependent_name'])),
            'interested_wage_employment' => strtoupper(trim($validated['interested_wage_employment'] ?? 'YES')),
            'skills_training'            => strtoupper(trim($validated['skills_training'] ?? 'NONE')),
            'wage'                       => (float) $validated['wage'],
            'ppe'                        => (float) $validated['ppe'],
        ];
    }

    private function attachProjectMetrics(object $project): array
    {
        $arr = (array) $project;
        $arr['nature_of_work'] = is_string($project->nature_of_work)
            ? (json_decode($project->nature_of_work, true) ?: [])
            : ($project->nature_of_work ?? []);

        $beneficiaries = DB::table('project_beneficiaries')
            ->where('tupad_project_id', $project->id)
            ->get();

        $encodedCount = $beneficiaries->count();
        $targetCount  = (int) $project->target_beneficiaries;
        $totalWages   = $targetCount * (int) $project->days * (float) $project->daily_wage;
        $totalPpe     = $targetCount * (float) $project->ppe_rate;
        $totalGsis    = $targetCount * (float) $project->gsis_rate;
        $amountReq    = $totalWages + $totalPpe + $totalGsis;
        $acpEquity    = $amountReq * ((float) $project->acp_percentage / 100);
        $grandTotal   = $amountReq + $acpEquity;

        $barangayGroups = $beneficiaries->groupBy('barangay')->map(function ($rows, $brgy) use ($project) {
            $count = $rows->count();
            $wages = (float) $rows->sum('wage');
            $ppe   = (float) $rows->sum('ppe');
            $gsis  = $count * (float) $project->gsis_rate;
            $req   = $wages + $ppe + $gsis;
            $eq    = $req * ((float) $project->acp_percentage / 100);

            return [
                'barangay'          => $brgy,
                'city_municipality' => $rows->first()->city_municipality ?? $project->location,
                'province'          => $rows->first()->province ?? $project->province,
                'district'          => $rows->first()->district ?? $project->district,
                'beneficiaries'     => $count,
                'days'              => (int) $project->days,
                'wages'             => $wages,
                'ppe'               => $ppe,
                'gsis'              => $gsis,
                'amount_requested'  => $req,
                'equity'            => $eq,
                'total'             => $req + $eq,
            ];
        })->values();

        $arr['encoded_count'] = $encodedCount;
        $arr['financials'] = [
            'total_wages'        => $totalWages,
            'total_ppe'          => $totalPpe,
            'total_gsis'         => $totalGsis,
            'amount_requested'   => $amountReq,
            'acp_counterpart'    => $acpEquity,
            'total_project_cost' => $grandTotal,
        ];
        $arr['barangay_summary'] = $barangayGroups;

        $defaultSignatories = [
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

        $savedSig = is_string($project->signatories ?? null)
            ? (json_decode($project->signatories, true) ?: [])
            : ($project->signatories ?? []);

        $arr['signatories'] = [
            'appraisal'    => array_merge($defaultSignatories['appraisal'], $savedSig['appraisal'] ?? []),
            'gsis'         => array_merge($defaultSignatories['gsis'], $savedSig['gsis'] ?? []),
            'cos'          => array_merge($defaultSignatories['cos'], $savedSig['cos'] ?? []),
            'work_program' => array_merge($defaultSignatories['work_program'], $savedSig['work_program'] ?? []),
            'payroll'      => array_merge($defaultSignatories['payroll'], $savedSig['payroll'] ?? []),
        ];

        return $arr;
    }
}