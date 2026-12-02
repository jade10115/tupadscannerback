<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BarangayOfficialController;
use App\Http\Controllers\Api\ScannerController;
use App\Http\Controllers\Api\TupadBeneficiaryController;
use App\Http\Controllers\Api\PpeInventoryController;
use App\Http\Controllers\Api\TupadProjectController;
use App\Http\Controllers\Api\ProjectExportController;
use Illuminate\Support\Facades\Route;

Route::post('/login', [AuthController::class, 'login'])->name('login');

// PUBLIC READ-ONLY PPE INVENTORY
Route::get('/public/ppe-inventory', [PpeInventoryController::class, 'index']);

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

        // Update Editable Document Signatories (Appraisal, GSIS, COS, Work Program)
        Route::put('/{id}/signatories', [TupadProjectController::class, 'updateSignatories']);

        // Project Beneficiary CRUD
        Route::post('/{id}/beneficiaries', [TupadProjectController::class, 'storeBeneficiary']);
        Route::put('/{id}/beneficiaries/{beneficiaryId}', [TupadProjectController::class, 'updateBeneficiary']);
        Route::delete('/{id}/beneficiaries/{beneficiaryId}', [TupadProjectController::class, 'destroyBeneficiary']);

        // Import LOB Excel & Check 1-Year TUPAD + Barangay Officials
        Route::post('/{id}/import-lob', [TupadProjectController::class, 'importLob']);
        Route::post('/{id}/check-eligibility', [TupadProjectController::class, 'checkEligibility']);

        // Document Exports (LOB.xlsx, COS.docx, GSIS.xlsx, Appraisal.docx, workprogram.xlsx)
        Route::get('/{id}/export/lob', [ProjectExportController::class, 'exportLob']);
        Route::get('/{id}/export/cos', [ProjectExportController::class, 'exportCos']);
        Route::get('/{id}/export/gsis', [ProjectExportController::class, 'exportGsis']);
        Route::get('/{id}/export/appraisal', [ProjectExportController::class, 'exportAppraisal']);
        Route::get('/{id}/export/work-program', [ProjectExportController::class, 'exportWorkProgram']);
        // Document Exports (LOB, COS, GSIS, Appraisal, Work Program, Payroll)
        Route::get('/{id}/export/lob', [ProjectExportController::class, 'exportLob']);
        Route::get('/{id}/export/cos', [ProjectExportController::class, 'exportCos']);
        Route::get('/{id}/export/gsis', [ProjectExportController::class, 'exportGsis']);
        Route::get('/{id}/export/appraisal', [ProjectExportController::class, 'exportAppraisal']);
        Route::get('/{id}/export/work-program', [ProjectExportController::class, 'exportWorkProgram']);
        Route::get('/{id}/export/payroll', [ProjectExportController::class, 'exportPayroll']);
    });
});