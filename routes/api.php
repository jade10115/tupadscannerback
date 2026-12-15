<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BarangayOfficialController;
use App\Http\Controllers\Api\CalendarEventController;
use App\Http\Controllers\Api\ChatbotController;
use App\Http\Controllers\Api\CsmController;
use App\Http\Controllers\Api\LandingContentController;
use App\Http\Controllers\Api\FormScanController;
use App\Http\Controllers\Api\ScannerController;
use App\Http\Controllers\Api\TupadBeneficiaryController;
use App\Http\Controllers\Api\PpeInventoryController;
use App\Http\Controllers\Api\TupadProjectController;
use App\Http\Controllers\Api\ProjectExportController;
use Illuminate\Support\Facades\Route;

Route::post('/login', [AuthController::class, 'login'])->name('login');

// PUBLIC READ-ONLY PPE INVENTORY
Route::get('/public/ppe-inventory', [PpeInventoryController::class, 'index']);

// PUBLIC LANDING PAGE CONTENT (news, programs, jobs, offices, org chart)
Route::get('/public/landing', [LandingContentController::class, 'publicIndex']);
Route::post('/public/chat', [ChatbotController::class, 'ask'])->middleware('throttle:12,1');
Route::get('/health', fn () => response()->json(['ok' => true]));

// PUBLIC CLIENT SATISFACTION MEASUREMENT (walk-in clients, no login)
Route::get('/public/csm/options', [CsmController::class, 'options']);
Route::get('/public/csm/summary', [CsmController::class, 'publicSummary'])->middleware('throttle:60,1');
Route::post('/public/csm', [CsmController::class, 'store'])->middleware('throttle:30,1');

// PUBLIC SECRET-KEY PROJECT BENEFICIARY ENCODING (OUTSIDERS / FIELD OFFICE)
Route::prefix('public/projects')->group(function () {
    Route::post('/verify-key', [TupadProjectController::class, 'verifySecretKey']);
    Route::post('/beneficiaries', [TupadProjectController::class, 'publicStoreBeneficiary']);
    Route::put('/beneficiaries/{beneficiaryId}', [TupadProjectController::class, 'publicUpdateBeneficiary']);
    Route::delete('/beneficiaries/{beneficiaryId}', [TupadProjectController::class, 'publicDestroyBeneficiary']);
});

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/me', [AuthController::class, 'me']);

    // Scanner & Stats Routes
    Route::get('/scanner/stats', [ScannerController::class, 'getStats']);
    Route::post('/scanner/scan-officials', [ScannerController::class, 'scanBarangayOfficials']);
    Route::post('/scanner/scan-tupad-dupes', [ScannerController::class, 'scanTupadDuplicates']);

    Route::get('/stats', [ScannerController::class, 'getStats']);
    Route::post('/scan-officials', [ScannerController::class, 'scanBarangayOfficials']);
    Route::post('/scan-tupad-duplicates', [ScannerController::class, 'scanTupadDuplicates']);
    Route::post('/upload-tupad-beneficiaries', [ScannerController::class, 'importTupadBeneficiaries']);

    // Landing Page Editor (admin only - checked in the controller)
    Route::get('/landing-contents', [LandingContentController::class, 'index']);
    Route::post('/landing-contents', [LandingContentController::class, 'store']);
    Route::put('/landing-contents/{id}', [LandingContentController::class, 'update']);
    Route::patch('/landing-contents/{id}/toggle', [LandingContentController::class, 'toggle']);
    Route::delete('/landing-contents/{id}', [LandingContentController::class, 'destroy']);

    // CSM results (daily / weekly / monthly)
    Route::get('/csm/summary', [CsmController::class, 'summary']);
    Route::get('/csm/export', [CsmController::class, 'export']);
    Route::get('/csm/responses/{id}', [CsmController::class, 'show']);
    Route::delete('/csm/responses/{id}', [CsmController::class, 'destroy']);

    // Calendar of Activities
    Route::get('/calendar-events', [CalendarEventController::class, 'index']);
    Route::post('/calendar-events', [CalendarEventController::class, 'store']);
    Route::put('/calendar-events/{id}', [CalendarEventController::class, 'update']);
    Route::delete('/calendar-events/{id}', [CalendarEventController::class, 'destroy']);

    // Barangay Officials Routes
    Route::get('/barangay-officials/provinces', [BarangayOfficialController::class, 'provinceSummary']);
    Route::get('/barangay-officials', [BarangayOfficialController::class, 'index']);
    Route::post('/barangay-officials', [BarangayOfficialController::class, 'store']);
    Route::put('/barangay-officials/{id}', [BarangayOfficialController::class, 'update']);
    Route::delete('/barangay-officials/{id}', [BarangayOfficialController::class, 'destroy']);
    Route::post('/barangay-officials/import', [BarangayOfficialController::class, 'import']);

    // Admin & Beneficiary Resources
    Route::get('/users', [AuthController::class, 'indexUsers']);
    Route::post('/users', [AuthController::class, 'storeUser']);
    Route::apiResource('/tupad-beneficiaries', TupadBeneficiaryController::class);

    // PPE Inventory Routes
    Route::prefix('ppe-inventory')->group(function () {
        Route::get('/', [PpeInventoryController::class, 'index']);
        Route::post('/releases', [PpeInventoryController::class, 'storeRelease']);
        Route::delete('/releases/{id}', [PpeInventoryController::class, 'destroyRelease']);
        Route::post('/deliveries', [PpeInventoryController::class, 'storeDelivery']);
        Route::post('/signatories', [PpeInventoryController::class, 'updateSignatories']);
    });

    // TUPAD Projects, Beneficiary Encoding, LOB Import, Eligibility Check, Signatories & Exports
    Route::prefix('projects')->group(function () {
        Route::get('/', [TupadProjectController::class, 'index']);
        Route::post('/', [TupadProjectController::class, 'store']);
        Route::get('/{id}', [TupadProjectController::class, 'show']);
        Route::put('/{id}', [TupadProjectController::class, 'update']);
        Route::delete('/{id}', [TupadProjectController::class, 'destroy']);

        // Editable document signatories
        Route::put('/{id}/signatories', [TupadProjectController::class, 'updateSignatories']);

        // Project Beneficiary CRUD
        Route::post('/{id}/beneficiaries', [TupadProjectController::class, 'storeBeneficiary']);
        Route::put('/{id}/beneficiaries/{beneficiaryId}', [TupadProjectController::class, 'updateBeneficiary']);
        Route::delete('/{id}/beneficiaries/{beneficiaryId}', [TupadProjectController::class, 'destroyBeneficiary']);
        Route::post('/{id}/beneficiaries/bulk-delete', [TupadProjectController::class, 'bulkDestroyBeneficiaries']);

        // Existing synchronous walk-in scanner and approved-record saver.
        // Keep these routes because the review/save flow still uses bulkStore.
        Route::post('/{id}/scan-forms', [FormScanController::class, 'scan'])->middleware('throttle:60,1');
        Route::post('/{id}/beneficiaries/bulk-store', [FormScanController::class, 'bulkStore']);

        // NEW: queued bulk walk-in form scanner.
        // These endpoints create a scan session, upload page batches,
        // dispatch background OCR jobs, report progress, cancel, and clean up.
        Route::post('/{projectId}/scan-forms/batches', [FormScanController::class, 'createBulkScanBatch']);
        Route::post('/{projectId}/scan-forms/batches/{batchId}/pages', [FormScanController::class, 'uploadBulkScanPage']);
        Route::post('/{projectId}/scan-forms/batches/{batchId}/complete', [FormScanController::class, 'completeBulkScanUpload']);
        Route::get('/{projectId}/scan-forms/batches/{batchId}', [FormScanController::class, 'bulkScanStatus']);
        Route::post('/{projectId}/scan-forms/batches/{batchId}/cancel', [FormScanController::class, 'cancelBulkScan']);
        Route::delete('/{projectId}/scan-forms/batches/{batchId}', [FormScanController::class, 'deleteBulkScanBatch']);

        // Import LOB Excel & Check 1-Year TUPAD + Barangay Officials
        Route::post('/{id}/import-lob', [TupadProjectController::class, 'importLob']);
        Route::post('/{id}/check-eligibility', [TupadProjectController::class, 'checkEligibility']);

        // Document Exports
        Route::get('/{id}/export/lob', [ProjectExportController::class, 'exportLob']);
        Route::get('/{id}/export/cos', [ProjectExportController::class, 'exportCos']);
        Route::get('/{id}/export/gsis', [ProjectExportController::class, 'exportGsis']);
        Route::get('/{id}/export/appraisal', [ProjectExportController::class, 'exportAppraisal']);
        Route::get('/{id}/export/work-program', [ProjectExportController::class, 'exportWorkProgram']);
        Route::get('/{id}/export/payroll', [ProjectExportController::class, 'exportPayroll']);
    });
});