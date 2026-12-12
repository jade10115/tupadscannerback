<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BarangayOfficialProfile;
use App\Jobs\ProcessTupadFormScanBatch;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

class FormScanController extends Controller
{
    private const ID_TYPES = [
        'NATIONAL ID', "VOTER'S ID", 'SENIOR ID', 'BARANGAY ID',
        "DRIVER'S LICENSE", 'PHILHEALTH', 'POSTAL ID', 'UMID', 'OTHERS',
    ];

    private const DATA_KEYS = [
        'last_name', 'first_name', 'middle_name', 'extension_name',
        'birthdate', 'age', 'sex', 'civil_status', 'occupation', 'avg_monthly_income',
        'barangay', 'city_municipality', 'province', 'district',
        'id_type', 'id_number', 'contact_number', 'epayment_account',
        'beneficiary_type', 'is_4ps', 'exited_4ps',
        'dependent_name', 'interested_wage_employment', 'skills_training',
    ];

    // =========================================================================
    // 1. SCAN: read handwriting from a PDF/image batch (does NOT save anything)
    // =========================================================================
    public function scan(Request $request, $projectId)
    {
        set_time_limit(300);

        $project = DB::table('tupad_projects')->where('id', $projectId)->first();
        if (!$project) {
            return response()->json(['message' => 'Project not found.'], 404);
        }

        $request->validate([
            'scan_file'   => 'required|file|mimes:pdf,jpg,jpeg,png|max:20480',
            'page_offset' => 'nullable|integer|min:0|max:5000',
        ]);

        $file   = $request->file('scan_file');
        $offset = (int) $request->input('page_offset', 0);
        $mime   = $file->getMimeType() ?: '';

        if (!in_array($mime, ['application/pdf', 'image/jpeg', 'image/png'], true)) {
            return response()->json(['message' => 'Unsupported file type. Use PDF, JPG or PNG.'], 422);
        }

        $b64      = base64_encode(file_get_contents($file->getRealPath()));
        $provider = strtolower((string) config('services.ocr_provider', 'gemini'));

        try {
            $forms = $provider === 'anthropic'
                ? $this->readWithClaude($mime, $b64, $project)
                : $this->readWithGemini($mime, $b64, $project);
        } catch (\RuntimeException $e) {
            $code = in_array($e->getCode(), [422, 500, 502], true) ? $e->getCode() : 502;
            return response()->json(['message' => $e->getMessage()], $code);
        }

        $known        = $this->knownBarangays($project);
        $existingKeys = DB::table('project_beneficiaries')
            ->where('tupad_project_id', $project->id)
            ->get(['first_name', 'middle_name', 'last_name'])
            ->map(fn ($b) => strtolower(trim($b->first_name) . '|' . trim($b->middle_name ?? '') . '|' . trim($b->last_name)))
            ->flip()
            ->all();

        $out   = [];
        $blank = 0;
        foreach ($forms as $f) {
            if (!is_array($f)) {
                continue;
            }
            if (!empty($f['is_blank'])) {
                $blank++;
                continue;
            }
            $out[] = $this->processForm($f, $project, $offset, $known, $existingKeys);
        }

        return response()->json([
            'forms'       => $out,
            'blank_pages' => $blank,
        ]);
    }

    // =========================================================================
    // READER A: Google Gemini via Interactions API (gemini-3.5-flash-lite)
    // =========================================================================
    private function readWithGemini(string $mime, string $b64, object $project): array
    {
        $key = config('services.gemini.key')
            ?: env('GEMINI_API_KEY')
            ?: env('GOOGLE_API_KEY');

        if (!$key) {
            throw new \RuntimeException(
                'The AI reader is not configured: set GEMINI_API_KEY (in .env locally, or under Environment on Render), or use manual entry.',
                500
            );
        }

        $model = config('services.gemini.model')
            ?: env('GEMINI_MODEL', 'gemini-3.5-flash-lite');

        $inputs = $this->buildGeminiInputs($mime, $b64, $project);

        $payload = [
            'model'              => $model,
            'system_instruction' => $this->systemPrompt(),
            'input'              => $inputs,
            'response_format'    => [
                'type'      => 'text',
                'mime_type' => 'application/json',
                'schema'    => $this->formsJsonSchema(),
            ],
            'store' => false,
        ];

        $response = null;
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $response = Http::withHeaders([
                'x-goog-api-key' => $key,
                'Content-Type'   => 'application/json',
            ])
                ->timeout(240)
                ->acceptJson()
                ->post('https://generativelanguage.googleapis.com/v1beta/interactions', $payload);

            if (!in_array($response->status(), [429, 500, 503], true)) {
                break;
            }
            sleep(5 * $attempt);
        }

        if ($response->failed()) {
            Log::warning('Gemini Interactions scan error', [
                'status' => $response->status(),
                'body'   => mb_substr($response->body(), 0, 800),
            ]);
            $hint = $response->status() === 429 ? ' (rate limit; wait a minute and retry)' : '';
            throw new \RuntimeException(
                'Handwriting reader failed (HTTP ' . $response->status() . ')' . $hint . '. '
                . ($response->json('error.message') ?? ''),
                502
            );
        }

        $bodyJson = $response->json() ?? [];
        $text = $this->extractInteractionText($bodyJson);

        if (!is_string($text) || trim($text) === '') {
            // Log response structure only. Do not log OCR text or beneficiary PII.
            $steps = $bodyJson['steps'] ?? [];
            $stepTypes = [];

            if (is_array($steps)) {
                foreach ($steps as $step) {
                    if (is_array($step)) {
                        $stepTypes[] = $step['type'] ?? 'unknown';
                    }
                }
            }

            Log::warning('Gemini Interactions returned no text output', [
                'status'      => $bodyJson['status'] ?? null,
                'keys'        => array_keys($bodyJson),
                'step_types'  => $stepTypes,
                'error'       => $bodyJson['error']['message'] ?? null,
            ]);

            throw new \RuntimeException(
                'Gemini returned no readable text. Check the Laravel log for the response status and step types, then retry the page.',
                502
            );
        }

        // Remove optional Markdown JSON fences before decoding.
        $text = trim($text);
        $text = preg_replace('/^\s*```(?:json)?\s*/i', '', $text) ?? $text;
        $text = preg_replace('/\s*```\s*$/', '', $text) ?? $text;
        $text = trim($text);
        $data  = json_decode($text, true);
        $forms = is_array($data) ? ($data['forms'] ?? (array_is_list($data) ? $data : null)) : null;

        if (!is_array($forms)) {
            Log::warning('Gemini Interactions invalid JSON payload', [
                'text' => mb_substr($text, 0, 800),
            ]);
            throw new \RuntimeException('Reader returned an unexpected format. Try fewer pages or retry.', 502);
        }

        return $forms;
    }

    private function buildGeminiInputs(string $mime, string $b64, object $project): array
    {
        $promptText = "Read every page shown, one entry per page, in page order.\n"
            . "Context only (do NOT fill in anything that is not actually written on the form): "
            . $this->projectContext($project) . "\n\n"
            . $this->jsonShapePrompt();

        $parts = [];

        if ($mime === 'application/pdf') {
            $tmpDir = storage_path('app/scan_tmp_' . uniqid());
            @mkdir($tmpDir, 0755, true);
            $pdfPath = $tmpDir . '/scan.pdf';
            file_put_contents($pdfPath, base64_decode($b64));

            $pngs = $this->renderPdfToPngs($pdfPath, $tmpDir);
            foreach ($pngs as $idx => $pngPath) {
                $parts[] = [
                    'type'      => 'image',
                    'data'      => base64_encode(file_get_contents($pngPath)),
                    'mime_type' => 'image/png',
                ];
                $parts[] = [
                    'type' => 'text',
                    'text' => 'Page ' . ($idx + 1),
                ];
            }

            foreach (@glob($tmpDir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($tmpDir);
        }

        if (empty($parts)) {
            $parts[] = [
                'type'      => $mime === 'application/pdf' ? 'document' : 'image',
                'data'      => $b64,
                'mime_type' => $mime,
            ];
        }

        $parts[] = [
            'type' => 'text',
            'text' => $promptText,
        ];

        return $parts;
    }

    private function renderPdfToPngs(string $pdfPath, string $tmpDir): array
    {
        $prefix = $tmpDir . '/page';
        @exec('pdftoppm -png -r 200 ' . escapeshellarg($pdfPath) . ' ' . escapeshellarg($prefix) . ' 2>&1');
        $files = glob($tmpDir . '/page*.png') ?: [];
        sort($files, SORT_NATURAL);
        if (!empty($files)) {
            return $files;
        }

        if (class_exists(\Imagick::class)) {
            try {
                $im = new \Imagick();
                $im->setResolution(200, 200);
                $im->readImage($pdfPath);
                foreach ($im as $i => $page) {
                    $page->setImageFormat('png');
                    $out = $tmpDir . sprintf('/page-%03d.png', $i + 1);
                    $page->writeImage($out);
                    $files[] = $out;
                }
                $im->clear();
                $im->destroy();
            } catch (\Throwable $e) {
                return [];
            }
        }

        return $files;
    }

    private function extractInteractionText(array $data): string
    {
        // Compatibility with SDK-style responses.
        if (isset($data['output_text']) && is_string($data['output_text'])) {
            $outputText = trim($data['output_text']);
            if ($outputText !== '') {
                return $outputText;
            }
        }

        // Current Gemini Interactions API REST response:
        // steps -> model_output -> content -> text
        $steps = $data['steps'] ?? [];
        $texts = [];

        if (is_array($steps)) {
            foreach ($steps as $step) {
                if (!is_array($step) || ($step['type'] ?? '') !== 'model_output') {
                    continue;
                }

                $content = $step['content'] ?? [];
                if (!is_array($content)) {
                    continue;
                }

                foreach ($content as $part) {
                    if (
                        is_array($part)
                        && ($part['type'] ?? '') === 'text'
                        && isset($part['text'])
                        && is_string($part['text'])
                    ) {
                        $texts[] = $part['text'];
                    }
                }
            }
        }

        if (!empty($texts)) {
            return trim(implode("\n", $texts));
        }

        // Backward compatibility with older Interactions API response shapes.
        $outputs = $data['outputs'] ?? $data['output'] ?? [];
        if (is_array($outputs)) {
            foreach ($outputs as $item) {
                if (!is_array($item)) {
                    continue;
                }

                if (
                    in_array(($item['type'] ?? ''), ['text', 'model_output'], true)
                    && isset($item['text'])
                    && is_string($item['text'])
                ) {
                    $texts[] = $item['text'];
                }

                $content = $item['content'] ?? [];
                if (is_array($content)) {
                    foreach ($content as $part) {
                        if (
                            is_array($part)
                            && isset($part['text'])
                            && is_string($part['text'])
                        ) {
                            $texts[] = $part['text'];
                        }
                    }
                }
            }
        }

        return trim(implode("\n", $texts));
    }

    // =========================================================================
    // READER B: Claude (needs API credits)
    // =========================================================================
    private function readWithClaude(string $mime, string $b64, object $project): array
    {
        $apiKey = config('services.anthropic.key');
        if (!$apiKey) {
            throw new \RuntimeException(
                'The AI reader is not configured: set ANTHROPIC_API_KEY (or GEMINI_API_KEY) in .env, or use manual entry.',
                500
            );
        }

        $sourceBlock = $mime === 'application/pdf'
            ? ['type' => 'document', 'source' => ['type' => 'base64', 'media_type' => 'application/pdf', 'data' => $b64]]
            : ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $mime, 'data' => $b64]];

        $payload = [
            'model'       => config('services.anthropic.model', 'claude-sonnet-5-5'),
            'max_tokens'  => 8000,
            'system'      => $this->systemPrompt(),
            'tools'       => [$this->extractionTool()],
            'tool_choice' => ['type' => 'tool', 'name' => 'record_forms'],
            'messages'    => [[
                'role'    => 'user',
                'content' => [
                    $sourceBlock,
                    [
                        'type' => 'text',
                        'text' => "Read every page of the attached file and call record_forms with one entry per page, in page order.\n"
                            . "Context only (do NOT fill in anything that is not actually written on the form): "
                            . $this->projectContext($project),
                    ],
                ],
            ]],
        ];

        $response = Http::withHeaders([
            'x-api-key'         => $apiKey,
            'anthropic-version' => '2023-06-01',
        ])->timeout(240)->acceptJson()->post('https://api.anthropic.com/v1/messages', $payload);

        if ($response->failed()) {
            Log::warning('Claude scan error', [
                'status' => $response->status(),
                'body'   => mb_substr($response->body(), 0, 500),
            ]);
            throw new \RuntimeException(
                'Handwriting reader failed (HTTP ' . $response->status() . '). ' . ($response->json('error.message') ?? ''),
                502
            );
        }

        $body  = $response->json();
        $forms = null;
        foreach (($body['content'] ?? []) as $block) {
            if (($block['type'] ?? '') === 'tool_use' && ($block['name'] ?? '') === 'record_forms') {
                $forms = $block['input']['forms'] ?? null;
                break;
            }
        }

        if (!is_array($forms)) {
            $msg = ($body['stop_reason'] ?? '') === 'max_tokens'
                ? 'Reader output was cut off. Upload fewer pages at a time.'
                : 'Reader returned no usable result.';
            throw new \RuntimeException($msg, 502);
        }

        return $forms;
    }

    // =========================================================================
    // 2. BULK STORE: save the records approved on the review screen
    // =========================================================================
    public function bulkStore(Request $request, $projectId)
    {
        $project = DB::table('tupad_projects')->where('id', $projectId)->first();
        if (!$project) {
            return response()->json(['message' => 'Project not found.'], 404);
        }

        $request->validate([
            'records'       => 'required|array|min:1|max:200',
            'records.*.uid' => 'required|string|max:64',
        ]);

        $encoder      = ($request->user()?->name ?? 'DOLE Staff') . ' (Walk-in Form Scan)';
        $currentCount = DB::table('project_beneficiaries')->where('tupad_project_id', $project->id)->count();
        $existingKeys = DB::table('project_beneficiaries')
            ->where('tupad_project_id', $project->id)
            ->get(['first_name', 'middle_name', 'last_name'])
            ->map(fn ($b) => strtolower(trim($b->first_name) . '|' . trim($b->middle_name ?? '') . '|' . trim($b->last_name)))
            ->flip()
            ->all();

        $defaultWage = (float) $project->days * (float) $project->daily_wage;
        $defaultPpe  = (float) $project->ppe_rate;

        $rows   = [];
        $failed = [];

        foreach ($request->input('records', []) as $rec) {
            $uid = (string) ($rec['uid'] ?? '');

            foreach (self::DATA_KEYS as $k) {
                if (in_array($k, ['birthdate', 'contact_number', 'epayment_account', 'avg_monthly_income', 'age'], true)) {
                    $rec[$k] = trim((string) ($rec[$k] ?? ''));
                } else {
                    $rec[$k] = mb_strtoupper(trim((string) ($rec[$k] ?? '')));
                }
            }
            // Only fill from the project when the project is tied to that level.
            $scope = $this->scopeOf($project);
            if ($rec['city_municipality'] === '' && $scope === 'lgu')    $rec['city_municipality'] = mb_strtoupper($project->location);
            if ($rec['province'] === ''          && $scope !== 'region') $rec['province']          = mb_strtoupper($project->province);
            if ($rec['district'] === ''          && $scope === 'lgu')    $rec['district']          = mb_strtoupper($project->district ?? '');

            $v = Validator::make($rec, $this->recordRules());
            if ($v->fails()) {
                $failed[] = [
                    'uid'    => $uid,
                    'errors' => collect($v->errors()->toArray())->map(fn ($m) => $m[0])->all(),
                ];
                continue;
            }

            if (($currentCount + count($rows)) >= (int) $project->target_beneficiaries) {
                $failed[] = ['uid' => $uid, 'errors' => ['target' => "Target limit reached ({$project->target_beneficiaries} beneficiaries)."]];
                continue;
            }

            $key = strtolower("{$rec['first_name']}|{$rec['middle_name']}|{$rec['last_name']}");
            if (isset($existingKeys[$key])) {
                $failed[] = ['uid' => $uid, 'errors' => ['first_name' => 'Already encoded in this project (or duplicated in this batch).']];
                continue;
            }
            $existingKeys[$key] = true;

            $age = (int) $rec['age'];
            if ($age < 15) {
                $age = Carbon::parse($rec['birthdate'])->age;
            }

            $rows[] = [
                'tupad_project_id'           => $project->id,
                'first_name'                 => $rec['first_name'],
                'middle_name'                => $rec['middle_name'],
                'last_name'                  => $rec['last_name'],
                'extension_name'             => $rec['extension_name'],
                'birthdate'                  => Carbon::parse($rec['birthdate'])->format('Y-m-d'),
                'age'                        => $age,
                'barangay'                   => $rec['barangay'],
                'city_municipality'          => $rec['city_municipality'],
                'province'                   => $rec['province'],
                'district'                   => $rec['district'],
                'id_type'                    => $rec['id_type'],
                'id_number'                  => $rec['id_number'],
                'contact_number'             => $rec['contact_number'],
                'epayment_account'           => $rec['epayment_account'],
                'beneficiary_type'           => $rec['beneficiary_type'] ?: 'TUPAD',
                'is_4ps'                     => $rec['is_4ps'] ?: 'NO',
                'exited_4ps'                 => $rec['exited_4ps'] ?: 'NO',
                'occupation'                 => $rec['occupation'] ?: 'LABORER',
                'sex'                        => $rec['sex'],
                'civil_status'               => $rec['civil_status'],
                'avg_monthly_income'         => is_numeric($rec['avg_monthly_income']) ? (float) $rec['avg_monthly_income'] : 3000.00,
                'dependent_name'             => $rec['dependent_name'],
                'interested_wage_employment' => $rec['interested_wage_employment'] ?: 'YES',
                'skills_training'            => $rec['skills_training'] ?: 'NONE',
                'wage'                       => $defaultWage,
                'ppe'                        => $defaultPpe,
                'encoded_by'                 => $encoder,
                'created_at'                 => now(),
                'updated_at'                 => now(),
            ];
        }

        DB::transaction(function () use ($rows) {
            foreach (array_chunk($rows, 200) as $chunk) {
                DB::table('project_beneficiaries')->insert($chunk);
            }
        });

        return response()->json([
            'success'       => true,
            'saved'         => count($rows),
            'failed'        => $failed,
            'encoded_count' => $currentCount + count($rows),
            'message'       => 'Saved ' . count($rows) . ' beneficiaries from scanned forms.',
        ]);
    }

    // =========================================================================
    // 3. QUEUED BULK SCAN API
    // The browser splits PDFs into small page batches, uploads them, and this
    // controller dispatches one background job per batch.
    // =========================================================================

    public function createBulkScanBatch(Request $request, $projectId)
    {
        $project = DB::table('tupad_projects')->where('id', $projectId)->first();
        if (!$project) {
            return response()->json(['message' => 'Project not found.'], 404);
        }

        $validated = $request->validate([
            'total_pages'  => 'required|integer|min:1|max:5000',
            'total_batches'=> 'required|integer|min:1|max:1000',
        ]);

        $batchId = DB::table('tupad_form_scan_batches')->insertGetId([
            'project_id'       => $project->id,
            'user_id'          => $request->user()?->id,
            'status'           => 'uploading',
            'total_pages'      => (int) $validated['total_pages'],
            'total_batches'    => (int) $validated['total_batches'],
            'uploaded_batches' => 0,
            'completed_batches'=> 0,
            'failed_batches'   => 0,
            'processed_pages'  => 0,
            'failed_pages'     => 0,
            'blank_pages'      => 0,
            'uploads_completed'=> 0,
            'created_at'       => now(),
            'updated_at'       => now(),
        ]);

        return response()->json([
            'success'   => true,
            'batch_id'  => $batchId,
            'status'    => 'uploading',
            'message'   => 'Bulk scan batch created. Upload the page batches next.',
        ], 201);
    }

    public function uploadBulkScanPage(Request $request, $projectId, $batchId)
    {
        $batch = $this->findOwnedBulkScanBatch($request, $projectId, $batchId);
        if (!$batch) {
            return response()->json(['message' => 'Scan batch not found.'], 404);
        }
        if ($batch->status === 'cancelled' || $batch->uploads_completed) {
            return response()->json(['message' => 'This scan batch is no longer accepting uploads.'], 409);
        }

        $validated = $request->validate([
            'scan_file'   => 'required|file|mimes:pdf,jpg,jpeg,png|max:20480',
            'client_key'  => ['required', 'string', 'max:80', 'regex:/^[A-Za-z0-9_-]+$/'],
            'source_name' => 'required|string|max:255',
            'page_offset' => 'required|integer|min:0|max:4999',
            'page_count'  => 'required|integer|min:1|max:10',
        ]);

        if (((int) $validated['page_offset'] + (int) $validated['page_count']) > (int) $batch->total_pages) {
            return response()->json(['message' => 'The page range exceeds the declared batch size.'], 422);
        }

        // Idempotency: a retried HTTP upload must not enqueue the same client batch twice.
        $existing = DB::table('tupad_form_scan_batch_pages')
            ->where('scan_batch_id', $batch->id)
            ->where('client_key', $validated['client_key'])
            ->first();

        if ($existing) {
            return response()->json([
                'success' => true,
                'page_batch_id' => $existing->id,
                'status' => $existing->status,
                'duplicate_upload' => true,
            ]);
        }

        $file = $request->file('scan_file');
        $mime = $file->getMimeType() ?: '';
        if (!in_array($mime, ['application/pdf', 'image/jpeg', 'image/png'], true)) {
            return response()->json(['message' => 'Unsupported file type. Use PDF, JPG or PNG.'], 422);
        }

        $extension = match ($mime) {
            'application/pdf' => 'pdf',
            'image/jpeg'      => 'jpg',
            'image/png'       => 'png',
            default           => 'bin',
        };

        $storagePath = $file->storeAs(
            'tupad-form-scans/' . $batch->id,
            $validated['client_key'] . '.' . $extension,
            'local'
        );

        if (!$storagePath) {
            return response()->json(['message' => 'Could not store the uploaded scan batch.'], 500);
        }

        try {
            $pageBatchId = DB::table('tupad_form_scan_batch_pages')->insertGetId([
                'scan_batch_id' => $batch->id,
                'client_key'    => $validated['client_key'],
                'source_name'   => $validated['source_name'],
                'storage_path'  => $storagePath,
                'mime_type'     => $mime,
                'page_offset'   => (int) $validated['page_offset'],
                'page_count'    => (int) $validated['page_count'],
                'blank_pages'   => 0,
                'status'        => 'queued',
                'result_json'   => null,
                'error_message' => null,
                'created_at'    => now(),
                'updated_at'    => now(),
            ]);

            DB::table('tupad_form_scan_batches')->where('id', $batch->id)->increment('uploaded_batches');

          ProcessTupadFormScanBatch::dispatch($pageBatchId)->onQueue('tupad-scans');
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($storagePath);
            if (isset($pageBatchId)) {
                DB::table('tupad_form_scan_batch_pages')->where('id', $pageBatchId)->update([
                    'status'        => 'failed',
                    'error_message' => 'The page batch could not be added to the queue.',
                    'updated_at'    => now(),
                ]);
                $this->refreshBulkScanBatch((int) $batch->id);
            }
            Log::error('Could not dispatch TUPAD form scan job', [
                'batch_id' => $batch->id,
                'message'  => $e->getMessage(),
            ]);
            return response()->json(['message' => 'The scan batch could not be queued. Please retry this batch.'], 500);
        }

        return response()->json([
            'success'        => true,
            'page_batch_id'  => $pageBatchId,
            'status'         => 'queued',
        ], 202);
    }

    public function completeBulkScanUpload(Request $request, $projectId, $batchId)
    {
        $batch = $this->findOwnedBulkScanBatch($request, $projectId, $batchId);
        if (!$batch) {
            return response()->json(['message' => 'Scan batch not found.'], 404);
        }

        if ($batch->status !== 'cancelled') {
            DB::table('tupad_form_scan_batches')->where('id', $batch->id)->update([
                'uploads_completed' => 1,
                'updated_at'        => now(),
            ]);
            $this->refreshBulkScanBatch($batch->id);
        }

        return response()->json(['success' => true, 'status' => 'processing']);
    }

    public function bulkScanStatus(Request $request, $projectId, $batchId)
    {
        $batch = $this->findOwnedBulkScanBatch($request, $projectId, $batchId);
        if (!$batch) {
            return response()->json(['message' => 'Scan batch not found.'], 404);
        }

        $this->refreshBulkScanBatch($batch->id);
        $batch = DB::table('tupad_form_scan_batches')->where('id', $batch->id)->first();

        $terminal = in_array($batch->status, ['completed', 'partial', 'failed', 'cancelled'], true);
        $results = [];

        if ($terminal) {
            $rows = DB::table('tupad_form_scan_batch_pages')
                ->where('scan_batch_id', $batch->id)
                ->orderBy('id')
                ->get();

            foreach ($rows as $row) {
                $decoded = $row->result_json ? json_decode($row->result_json, true) : null;
                $results[] = [
                    'client_key'    => $row->client_key,
                    'source_name'   => $row->source_name,
                    'page_offset'   => (int) $row->page_offset,
                    'page_count'    => (int) $row->page_count,
                    'status'        => $row->status,
                    'forms'         => is_array($decoded['forms'] ?? null) ? $decoded['forms'] : [],
                    'blank_pages'   => (int) $row->blank_pages,
                    'error_message' => $row->error_message,
                ];
            }
        }

        return response()->json([
            'batch_id'         => (int) $batch->id,
            'status'           => $batch->status,
            'total_pages'      => (int) $batch->total_pages,
            'total_batches'    => (int) $batch->total_batches,
            'uploaded_batches' => (int) $batch->uploaded_batches,
            'completed_batches'=> (int) $batch->completed_batches,
            'failed_batches'   => (int) $batch->failed_batches,
            'processed_pages'  => (int) $batch->processed_pages,
            'failed_pages'     => (int) $batch->failed_pages,
            'blank_pages'      => (int) $batch->blank_pages,
            'results'          => $results,
        ]);
    }

    public function cancelBulkScan(Request $request, $projectId, $batchId)
    {
        $batch = $this->findOwnedBulkScanBatch($request, $projectId, $batchId);
        if (!$batch) {
            return response()->json(['message' => 'Scan batch not found.'], 404);
        }

        DB::table('tupad_form_scan_batches')->where('id', $batch->id)->update([
            'status'     => 'cancelled',
            'updated_at' => now(),
        ]);

        DB::table('tupad_form_scan_batch_pages')
            ->where('scan_batch_id', $batch->id)
            ->whereIn('status', ['queued', 'processing'])
            ->update(['status' => 'cancelled', 'updated_at' => now()]);

        return response()->json(['success' => true, 'status' => 'cancelled']);
    }

    public function deleteBulkScanBatch(Request $request, $projectId, $batchId)
    {
        $batch = $this->findOwnedBulkScanBatch($request, $projectId, $batchId);
        if (!$batch) {
            return response()->json(['success' => true]);
        }

        $paths = DB::table('tupad_form_scan_batch_pages')
            ->where('scan_batch_id', $batch->id)
            ->whereNotNull('storage_path')
            ->pluck('storage_path')
            ->all();

        if (!empty($paths)) {
            Storage::disk('local')->delete($paths);
        }
        Storage::disk('local')->deleteDirectory('tupad-form-scans/' . $batch->id);

        DB::table('tupad_form_scan_batch_pages')->where('scan_batch_id', $batch->id)->delete();
        DB::table('tupad_form_scan_batches')->where('id', $batch->id)->delete();

        return response()->json(['success' => true]);
    }

    /**
     * Called by the queue job. It reuses the existing Gemini/Claude readers and
     * the same beneficiary validation/deduplication rules as the synchronous scan.
     */
    public function processQueuedScanFile(int $projectId, string $storagePath, string $mime, int $pageOffset): array
    {
        $project = DB::table('tupad_projects')->where('id', $projectId)->first();
        if (!$project) {
            throw new \RuntimeException('Project not found while processing the queued scan.', 404);
        }

        $contents = Storage::disk('local')->get($storagePath);
        if (!is_string($contents) || $contents === '') {
            throw new \RuntimeException('The stored scan file is missing or empty. Upload this page batch again.', 500);
        }

        $b64 = base64_encode($contents);
        $provider = strtolower((string) config('services.ocr_provider', 'gemini'));
        $forms = $provider === 'anthropic'
            ? $this->readWithClaude($mime, $b64, $project)
            : $this->readWithGemini($mime, $b64, $project);

        $known = $this->knownBarangays($project);
        $existingKeys = DB::table('project_beneficiaries')
            ->where('tupad_project_id', $project->id)
            ->get(['first_name', 'middle_name', 'last_name'])
            ->map(fn ($b) => strtolower(trim($b->first_name) . '|' . trim($b->middle_name ?? '') . '|' . trim($b->last_name)))
            ->flip()
            ->all();

        $out = [];
        $blank = 0;
        foreach ($forms as $form) {
            if (!is_array($form)) {
                continue;
            }
            if (!empty($form['is_blank'])) {
                $blank++;
                continue;
            }
            $out[] = $this->processForm($form, $project, $pageOffset, $known, $existingKeys);
        }

        return ['forms' => $out, 'blank_pages' => $blank];
    }

    /** Recalculate batch counters from the page rows; safe for parallel workers. */
    public function refreshBulkScanBatch(int $batchId): void
    {
        $batch = DB::table('tupad_form_scan_batches')->where('id', $batchId)->first();
        if (!$batch || $batch->status === 'cancelled') {
            return;
        }

        $rows = DB::table('tupad_form_scan_batch_pages')->where('scan_batch_id', $batchId);
        $uploaded = (clone $rows)->count();
        $completed = (clone $rows)->where('status', 'completed')->count();
        $failed = (clone $rows)->where('status', 'failed')->count();
        $processing = (clone $rows)->whereIn('status', ['queued', 'processing'])->count();
        $processedPages = (int) (clone $rows)->whereIn('status', ['completed', 'failed'])->sum('page_count');
        $failedPages = (int) (clone $rows)->where('status', 'failed')->sum('page_count');
        $blankPages = (int) (clone $rows)->sum('blank_pages');

        $terminal = (int) $batch->uploads_completed === 1 && $processing === 0;
        if ($terminal) {
            $status = $uploaded === 0
                ? 'failed'
                : (($failed > 0 || $uploaded < (int) $batch->total_batches) ? 'partial' : 'completed');
        } else {
            $status = $processing > 0 ? 'processing' : 'uploading';
        }

        DB::table('tupad_form_scan_batches')->where('id', $batchId)->update([
            'status'            => $status,
            'uploaded_batches'  => $uploaded,
            'completed_batches' => $completed,
            'failed_batches'    => $failed,
            'processed_pages'   => $processedPages,
            'failed_pages'      => $failedPages,
            'blank_pages'       => $blankPages,
            'updated_at'        => now(),
        ]);
    }

    private function findOwnedBulkScanBatch(Request $request, $projectId, $batchId): ?object
    {
        $batch = DB::table('tupad_form_scan_batches')
            ->where('id', $batchId)
            ->where('project_id', $projectId)
            ->first();

        if (!$batch) {
            return null;
        }

        $userId = $request->user()?->id;
        if ($batch->user_id !== null && (int) $batch->user_id !== (int) $userId) {
            abort(403, 'You do not have access to this scan batch.');
        }

        return $batch;
    }

    private function recordRules(): array
    {
        return [
            'first_name'                 => 'required|string|max:120',
            'middle_name'                => 'nullable|string|max:120',
            'last_name'                  => 'required|string|max:120',
            'extension_name'             => 'nullable|string|max:30',
            'birthdate'                  => 'required|date|before_or_equal:today',
            'age'                        => 'nullable|integer|min:0|max:110',
            'barangay'                   => 'required|string|max:150',
            'city_municipality'          => 'required|string|max:150',
            'province'                   => 'required|string|max:120',
            'district'                   => 'nullable|string|max:50',
            'id_type'                    => 'required|string|max:80',
            'id_number'                  => 'required|string|max:100',
            'contact_number'             => 'nullable|string|max:50',
            'epayment_account'           => 'nullable|string|max:100',
            'beneficiary_type'           => 'nullable|string|max:50',
            'is_4ps'                     => 'nullable|string|max:10',
            'exited_4ps'                 => 'nullable|string|max:10',
            'occupation'                 => 'nullable|string|max:100',
            'sex'                        => 'required|in:MALE,FEMALE',
            'civil_status'               => 'required|string|max:30',
            'avg_monthly_income'         => 'nullable|numeric|min:0',
            'dependent_name'             => 'required|string|max:180',
            'interested_wage_employment' => 'nullable|string|max:10',
            'skills_training'            => 'nullable|string|max:120',
        ];
    }

    // =========================================================================
    // Per-form cleaning + cross-checks
    // =========================================================================
    private function processForm(array $f, object $project, int $pageOffset, array $known, array $existingKeys): array
    {
        $issues = [];
        $add = function (string $field, string $level, string $message) use (&$issues) {
            $issues[] = ['field' => $field, 'level' => $level, 'message' => $message];
        };
        $str = fn (string $k) => trim((string) ($f[$k] ?? ''));
        $d   = array_fill_keys(self::DATA_KEYS, '');

        // ---- Names ----
        foreach (['last_name', 'first_name', 'middle_name'] as $k) {
            $raw = $str($k);
            if (preg_match('/\d/', $raw)) {
                $add($k, 'warn', 'Contains a digit, which is likely a misread letter.');
            }
            $d[$k] = $this->cleanName($raw);
        }
        $ext = mb_strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $str('extension_name')) ?? '');
        $ext = ['JUNIOR' => 'JR', 'SENIOR' => 'SR'][$ext] ?? $ext;
        $d['extension_name'] = $ext;

        if ($d['last_name'] === '')  $add('last_name', 'error', 'Last name is required.');
        if ($d['first_name'] === '') $add('first_name', 'error', 'First name is required.');

        // ---- Birthdate & age cross-check ----
        $birth = null;
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $str('birthdate'), $m)
            && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            $birth = Carbon::create((int) $m[1], (int) $m[2], (int) $m[3], 0, 0, 0);
        }
        if (!$birth || $birth->isFuture()) {
            $add('birthdate', 'error', 'Birthdate is missing or not a valid date.');
        } else {
            $now = Carbon::now('Asia/Manila');
            $age = $now->year - $birth->year
                - (($now->month < $birth->month || ($now->month === $birth->month && $now->day < $birth->day)) ? 1 : 0);
            $d['birthdate'] = $birth->format('Y-m-d');
            $d['age']       = (string) $age;

            if ($age < 15 || $age > 110) {
                $add('birthdate', 'error', "Age computes to {$age}, which is outside the allowed range. Check the year.");
            } elseif ($age < 18) {
                $add('birthdate', 'warn', "Age computes to {$age}. Confirm the beneficiary meets the minimum age.");
            }

            $written = (int) preg_replace('/\D/', '', $str('age'));
            if ($written > 0 && abs($written - $age) > 1) {
                $add('birthdate', 'warn', "Age written on form ({$written}) does not match the birthdate (computes to {$age}). One of them may be misread.");
            }
        }

        // ---- Sex / civil status ----
        $sex = mb_strtoupper($str('sex'));
        $d['sex'] = in_array($sex, ['MALE', 'FEMALE'], true) ? $sex : '';
        if ($d['sex'] === '') $add('sex', 'error', 'Sex is not clearly ticked.');

        $cs = mb_strtoupper($str('civil_status'));
        $cs = ['WIDOW/ER' => 'WIDOW', 'WIDOWER' => 'WIDOW', 'WIDOWED' => 'WIDOW'][$cs] ?? $cs;
        $d['civil_status'] = in_array($cs, ['SINGLE', 'MARRIED', 'WIDOW', 'SEPARATED'], true) ? $cs : '';
        if ($d['civil_status'] === '') $add('civil_status', 'error', 'Civil status is not clearly ticked.');

        $d['occupation'] = mb_strtoupper($str('occupation'));

        $income = preg_replace('/[^\d.]/', '', $str('avg_monthly_income')) ?? '';
        $d['avg_monthly_income'] = is_numeric($income) ? (string) (float) $income : '';

        // ---- Address ----
        $scope = $this->scopeOf($project);

        $city = mb_strtoupper($str('city_municipality'));
        if ($scope === 'lgu') {
            if ($city === '') {
                $city = mb_strtoupper($project->location);
            } else {
                $a = $this->lguKey($city);
                $b = $this->lguKey($project->location);
                if ($a !== $b) {
                    if ($this->ratio($a, $b) >= 0.8) {
                        $add('city_municipality', 'warn', "Read as “{$city}”, corrected to project location “{$project->location}”.");
                        $city = mb_strtoupper($project->location);
                    } else {
                        $add('city_municipality', 'warn', "Differs from the project location ({$project->location}). Confirm the beneficiary lives in this LGU.");
                    }
                }
            }
        } elseif ($city === '') {
            $add('city_municipality', 'error', 'City / municipality is required (this project accepts walk-ins from any LGU).');
        }
        $d['city_municipality'] = $city;

        // Barangay list: the project LGU, or the LGU written on this form.
        $brgyList = $scope === 'lgu' ? $known : $this->knownBarangays($project, $city);
        [$brgy, $brgyNote] = $this->snapBarangay(mb_strtoupper($str('barangay')), $brgyList);
        $d['barangay'] = $brgy;
        if ($brgy === '') {
            $add('barangay', 'error', 'Barangay is required.');
        } elseif ($brgyNote) {
            $add('barangay', 'warn', $brgyNote);
        }

        $prov = mb_strtoupper($str('province'));
        if ($scope === 'region') {
            if ($prov === '') $add('province', 'error', 'Province is required (this project accepts walk-ins from any province in Region VIII).');
        } else {
            if ($prov === '') {
                $prov = mb_strtoupper($project->province);
            } elseif (in_array($scope, ['province', 'district'], true) && $this->ratio($this->key($prov), $this->key($project->province)) < 0.8) {
                $add('province', 'warn', "Outside the project province ({$project->province}). Confirm this beneficiary is allowed.");
            }
        }
        $d['province'] = $prov;

        // District
        $dist = $this->normDistrict($str('district'));
        if ($scope === 'lgu') {
            $dist = $dist ?: mb_strtoupper($project->district ?? '');
        } elseif ($scope === 'district') {
            $allowed = $this->allowedDistricts($project);
            if ($dist === '' && count($allowed) === 1) {
                $dist = $allowed[0];
            }
            if ($dist === '') {
                $add('district', 'error', 'District is required (this project only covers ' . implode(' / ', $allowed) . ' district).');
            } elseif (!in_array($dist, $allowed, true)) {
                $add('district', 'warn', "District {$dist} is outside this project's district(s): " . implode(', ', $allowed) . '. Confirm before including.');
            }
        }
        $d['district'] = $dist;

        // ---- ID ----
        $idType = mb_strtoupper(str_replace(['’', '`'], "'", $str('id_type')));
        if ($idType !== '' && !in_array($idType, self::ID_TYPES, true)) {
            $idType = 'OTHERS';
        }
        $d['id_type'] = $idType;
        if ($idType === '') $add('id_type', 'warn', 'No ID type ticked.');

        $idNo = mb_strtoupper(preg_replace('/\s+/', '', $str('id_number')) ?? '');
        if ($idType === 'NATIONAL ID' && $idNo !== '') {
            $digits = preg_replace('/\D/', '', $idNo) ?? '';
            if (strlen($digits) === 16) {
                $idNo = implode('-', str_split($digits, 4));
            } else {
                $add('id_number', 'warn', 'National ID numbers have 16 digits; ' . strlen($digits) . ' were read.');
            }
        }
        $d['id_number'] = $idNo;
        if ($idNo === '') $add('id_number', 'error', 'ID number is required.');

        // ---- Contact ----
        $phone = preg_replace('/\D/', '', $str('contact_number')) ?? '';
        if (str_starts_with($phone, '63') && strlen($phone) === 12) $phone = '0' . substr($phone, 2);
        if (strlen($phone) === 10 && $phone[0] === '9')            $phone = '0' . $phone;
        $d['contact_number'] = $phone;
        if ($phone !== '' && !preg_match('/^09\d{9}$/', $phone)) {
            $add('contact_number', 'warn', 'Expected 11 digits starting with 09. Check for a misread digit.');
        }
        $d['epayment_account'] = trim(preg_replace('/\s+/', '', $str('epayment_account')) ?? '');

        // ---- Program fields ----
        $d['beneficiary_type'] = mb_strtoupper($str('beneficiary_type'));

        $yn = fn (string $v) => in_array(mb_strtoupper($v), ['YES', 'NO'], true) ? mb_strtoupper($v) : '';
        $d['is_4ps'] = $yn($str('is_4ps'));
        if ($d['is_4ps'] === '') $add('is_4ps', 'warn', 'Not ticked. It will be saved as NO.');
        $ex = mb_strtoupper($str('exited_4ps'));
        $d['exited_4ps'] = in_array($ex, ['YES', 'NO', 'N/A'], true) ? $ex : '';

        $d['dependent_name'] = $this->cleanName($str('dependent_name'));
        if ($d['dependent_name'] === '') $add('dependent_name', 'error', 'Dependent name is required (GSIS micro-insurance).');

        $d['interested_wage_employment'] = $yn($str('interested_wage_employment'));
        if ($d['interested_wage_employment'] === '') $add('interested_wage_employment', 'warn', 'Not ticked. It will be saved as YES.');
        $d['skills_training'] = mb_strtoupper($str('skills_training'));

        // ---- Duplicate in this project ----
        $dupKey = strtolower("{$d['first_name']}|{$d['middle_name']}|{$d['last_name']}");
        if ($d['first_name'] !== '' && $d['last_name'] !== '' && isset($existingKeys[$dupKey])) {
            $add('first_name', 'error', 'Already encoded in this project.');
        }

        // ---- Form code must belong to this project ----
        $code = mb_strtoupper($str('form_code'));
        if (preg_match('/TUPAD[-\s]*(\d+)[-\s]*(\d+)/', $code, $cm) && (int) $cm[1] !== (int) $project->id) {
            $add('_form', 'error', "This form was printed for project #{$cm[1]}, not this project.");
        }

        // ---- Reader's own uncertainty flags ----
        $flagged = array_column($issues, 'field');
        foreach (($f['uncertain_fields'] ?? []) as $uf) {
            if (is_string($uf) && array_key_exists($uf, $d) && !in_array($uf, $flagged, true)) {
                $add($uf, 'warn', 'Handwriting unclear. Compare with the scanned page.');
                $flagged[] = $uf;
            }
        }
        if (!empty($f['notes'])) {
            $add('_note', 'warn', 'Reader note: ' . mb_substr((string) $f['notes'], 0, 300));
        }

        return [
            'page'      => $pageOffset + max(1, (int) ($f['page'] ?? 1)),
            'form_code' => $code,
            'data'      => $d,
            'issues'    => $issues,
        ];
    }

    // =========================================================================
    // Helpers
    // =========================================================================
    private function cleanName(string $v): string
    {
        $v = mb_strtoupper(trim($v));
        $v = preg_replace('/[^\p{L}\s\.\'\-]/u', '', $v) ?? '';
        $v = preg_replace('/\s+/u', ' ', $v) ?? '';
        return trim($v);
    }

    private function key(string $v): string
    {
        return preg_replace('/[^a-z0-9]/', '', strtolower($v)) ?? '';
    }

    private function lguKey(string $v): string
    {
        $s = strtolower(trim($v));
        $s = preg_replace('/\b(city of|municipality of|city|municipality)\b/i', '', $s) ?? $s;
        return preg_replace('/[^a-z0-9]/', '', $s) ?? '';
    }

    private function ratio(string $a, string $b): float
    {
        $a = substr($a, 0, 200);
        $b = substr($b, 0, 200);
        $max = max(strlen($a), strlen($b));
        return $max === 0 ? 1.0 : 1 - (levenshtein($a, $b) / $max);
    }

    /** @return array{0:string,1:?string} */
    private function snapBarangay(string $brgy, array $known): array
    {
        $brgy = trim($brgy);
        if ($brgy === '' || empty($known)) {
            return [$brgy, null];
        }

        $key = $this->key($brgy);
        $best = null;
        $bestRatio = 0.0;
        foreach ($known as $name) {
            $nk = $this->key($name);
            if ($nk === $key) {
                return [$name, null];
            }
            $r = $this->ratio($key, $nk);
            if ($r > $bestRatio) {
                $bestRatio = $r;
                $best = $name;
            }
        }

        if ($best !== null && $bestRatio >= 0.85) {
            return [$best, "Read as “{$brgy}”, matched to known barangay “{$best}”. Confirm."];
        }
        return [$brgy, 'Not in the known barangay list for this LGU. Check the spelling.'];
    }

    /** @var array<string, array> */
    private array $knownCache = [];

    private function knownBarangays(object $project, ?string $city = null): array
    {
        $cacheKey = $project->id . '|' . ($city === null ? '' : $this->lguKey($city));
        if (isset($this->knownCache[$cacheKey])) {
            return $this->knownCache[$cacheKey];
        }

        // $city = null means "the project LGU"; otherwise the LGU written on the form.
        $lguName = $city === null ? $project->location : $city;
        if ($city !== null && trim($city) === '') {
            return $this->knownCache[$cacheKey] = [];
        }

        $names = [];

        try {
            $q = DB::table('project_beneficiaries')
                ->whereNotNull('barangay');
            if ($city === null) {
                $q->where('tupad_project_id', $project->id);
            } else {
                $q->whereRaw('LOWER(city_municipality) LIKE ?', ['%' . strtolower(trim($city)) . '%']);
            }
            $names = $q->distinct()->pluck('barangay')->all();
        } catch (\Throwable $e) {
            // ignore
        }

        try {
            if (class_exists(BarangayOfficialProfile::class)) {
                $table = (new BarangayOfficialProfile())->getTable();
                if (Schema::hasTable($table) && Schema::hasColumn($table, 'barangay')) {
                    $lguCol = null;
                    foreach (['city_municipality', 'municipality', 'lgu', 'city'] as $c) {
                        if (Schema::hasColumn($table, $c)) {
                            $lguCol = $c;
                            break;
                        }
                    }
                    if ($lguCol) {
                        $rows = DB::table($table)
                            ->where($lguCol, 'like', '%' . $lguName . '%')
                            ->distinct()
                            ->pluck('barangay')
                            ->all();
                        $names = array_merge($names, $rows);
                    }
                }
            }
        } catch (\Throwable $e) {
            // ignore
        }

        $names = array_map(fn ($n) => mb_strtoupper(trim((string) $n)), $names);
        $names = array_filter($names, fn ($n) => $n !== '' && $n !== 'VARIOUS');
        return $this->knownCache[$cacheKey] = array_values(array_unique($names));
    }

    /** "1st", "2ND", "second", "2" -> 2ND ; "lone district" -> LONE */
    private function normDistrict(string $v): string
    {
        $v = mb_strtoupper(trim($v));
        if ($v === '') {
            return '';
        }
        if (preg_match('/^(\d)/', $v, $m)) {
            $n = (int) $m[1];
            $suffix = [1 => 'ST', 2 => 'ND', 3 => 'RD'][$n] ?? 'TH';
            return $n . $suffix;
        }
        if (str_contains($v, 'LONE')) {
            return 'LONE';
        }
        foreach (['FIRST' => '1ST', 'SECOND' => '2ND', 'THIRD' => '3RD', 'FOURTH' => '4TH', 'FIFTH' => '5TH'] as $word => $ord) {
            if (str_contains($v, $word)) {
                return $ord;
            }
        }
        return $v;
    }

    /** Districts a "district" project covers, e.g. "2ND" or "1ST,2ND". */
    private function allowedDistricts(object $project): array
    {
        $parts = array_map(fn ($x) => $this->normDistrict($x), explode(',', (string) ($project->district ?? '')));
        return array_values(array_unique(array_filter($parts, fn ($x) => $x !== '')));
    }

    /** lgu (default) | district | province | region */
    private function scopeOf(object $project): string
    {
        $s = strtolower((string) ($project->location_scope ?? 'lgu'));
        return in_array($s, ['lgu', 'district', 'province', 'region'], true) ? $s : 'lgu';
    }

    private function projectContext(object $project): string
    {
        return match ($this->scopeOf($project)) {
            'district' => "this project covers any city/municipality in {$project->province} province, district(s) " . ($project->district ?? '') . ' only, so the beneficiary\'s own address on the form is what counts.',
            'province' => "this project covers any city/municipality in {$project->province} province, so the beneficiary's own address on the form is what counts.",
            'region'   => "this project accepts walk-ins from any province in Region VIII (Eastern Visayas), so the beneficiary's own address on the form is what counts.",
            default    => "this project is located in {$project->location}, {$project->province}.",
        };
    }

    // =========================================================================
    // Reader prompt + schemas
    // =========================================================================
    private function systemPrompt(): string
    {
        return <<<'PROMPT'
You transcribe handwritten Philippine DOLE "TUPAD Beneficiary Profiling Forms". Each page is ONE beneficiary.
Pages use one-letter-per-box fields and tick squares, or an older layout of handwritten lines with the same field names.

Rules:
1. Transcribe exactly what is written. NEVER guess, invent or "correct" a name. If a value is unreadable, return "" and list the field in uncertain_fields.
2. If a value is readable but you are not fully sure of every character, return your best reading AND list the field in uncertain_fields. It is far better to flag than to be silently wrong.
3. Handwriting disambiguation:
  - In numeric fields (birthdate, age, contact number, ID digits, income) read letter-like shapes as digits: O->0, I or l->1, Z->2, S->5, B->8, G->6. Zeros may be slashed; sevens may have a crossbar.
  - In name, place and occupation fields read digit-like shapes as letters.
  - Boxes are read one box per character; an empty box is a gap, not a character.
4. Tick squares: only a clear mark (X, check, fill) inside a square counts. If none or more than one is marked, return "" and flag the field.
5. If an entry is crossed out and rewritten, use the corrected entry and flag it.
6. Names, places and occupations in UPPERCASE. Keep Ñ. Birthdate as YYYY-MM-DD (the form shows YYYY / MM / DD). Contact number digits only.
7. form_code is the printed code like TUPAD-12-004 near the page title; "" if absent.
8. A page that is blank (no handwriting at all) or is not a beneficiary profiling form must have is_blank: true.
PROMPT;
    }

    private function jsonShapePrompt(): string
    {
        return 'Return valid JSON matching this structure: {"forms":[{"page":1,"is_blank":false,"form_code":"","uncertain_fields":[],"notes":"","last_name":"","first_name":"","middle_name":"","extension_name":"","birthdate":"","age":"","sex":"","civil_status":"","occupation":"","avg_monthly_income":"","barangay":"","city_municipality":"","province":"","district":"","id_type":"","id_number":"","contact_number":"","epayment_account":"","beneficiary_type":"","is_4ps":"","exited_4ps":"","dependent_name":"","interested_wage_employment":"","skills_training":""}]}';
    }

    private function formItemProperties(): array
    {
        return [
            'page'                       => ['type' => 'integer'],
            'is_blank'                   => ['type' => 'boolean'],
            'form_code'                  => ['type' => 'string'],
            'uncertain_fields'           => ['type' => 'array', 'items' => ['type' => 'string']],
            'notes'                      => ['type' => 'string'],
            'last_name'                  => ['type' => 'string'],
            'first_name'                 => ['type' => 'string'],
            'middle_name'                => ['type' => 'string'],
            'extension_name'             => ['type' => 'string'],
            'birthdate'                  => ['type' => 'string'],
            'age'                        => ['type' => 'string'],
            'sex'                        => ['type' => 'string'],
            'civil_status'               => ['type' => 'string'],
            'occupation'                 => ['type' => 'string'],
            'avg_monthly_income'         => ['type' => 'string'],
            'barangay'                   => ['type' => 'string'],
            'city_municipality'          => ['type' => 'string'],
            'province'                   => ['type' => 'string'],
            'district'                   => ['type' => 'string'],
            'id_type'                    => ['type' => 'string'],
            'id_number'                  => ['type' => 'string'],
            'contact_number'             => ['type' => 'string'],
            'epayment_account'           => ['type' => 'string'],
            'beneficiary_type'           => ['type' => 'string'],
            'is_4ps'                     => ['type' => 'string'],
            'exited_4ps'                 => ['type' => 'string'],
            'dependent_name'             => ['type' => 'string'],
            'interested_wage_employment' => ['type' => 'string'],
            'skills_training'            => ['type' => 'string'],
        ];
    }

    private function formsJsonSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'forms' => [
                    'type'  => 'array',
                    'items' => [
                        'type'       => 'object',
                        'properties' => $this->formItemProperties(),
                    ],
                ],
            ],
            'required' => ['forms'],
        ];
    }

    private function extractionTool(): array
    {
        return [
            'name'         => 'record_forms',
            'description'  => 'Record transcribed beneficiary profiling forms page by page.',
            'input_schema' => $this->formsJsonSchema(),
        ];
    }
}