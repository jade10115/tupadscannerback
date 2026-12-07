TUPAD BULK FORM SCANNER - EXISTING DATABASE INSTALLATION
=========================================================

IMPORTANT: This package is adapted to the api.php you supplied and to the
existing TUPAD database shown in your phpMyAdmin screenshot.

YOUR EXISTING DATABASE
----------------------
Your screenshot already shows Laravel's standard queue tables:
- jobs
- job_batches
- failed_jobs

Therefore, DO NOT run:
    php artisan make:queue-table
    php artisan make:queue-failed-table

Do not create those standard tables again. The package does not replace or
modify your existing project_beneficiaries table.

The included application migration creates ONLY these two new temporary OCR
tracking tables:
- tupad_form_scan_batches
- tupad_form_scan_batch_pages

The existing project_beneficiaries table remains the destination for approved
beneficiaries, using your existing bulkStore method and columns.

FILES TO COPY
-------------
1. app/Http/Controllers/Api/FormScanController.php
   Replace your current FormScanController.php with the included full file.

2. app/Jobs/ProcessTupadFormScanBatch.php
   Create this new file at the included path.

3. database/migrations/2026_12_04_000000_create_tupad_form_scan_tables.php
   Copy this file into database/migrations. This is the only new migration
   supplied by this package.

4. resources/js/components/WalkInFormScanModal.vue
   Replace the Vue component currently showing "Upload Filled Walk-in Forms".
   If your project uses another filename/path, keep your existing path and
   replace that component's contents with this file.

5. routes/api.php
   The included full api.php is based on the exact route file you pasted.
   Back up your existing routes/api.php, then replace it with this included
   file. It keeps your existing route definitions and adds the six queued
   bulk-scan endpoints inside your existing auth:sanctum and projects groups.

DATABASE MIGRATION
------------------
After copying the files, run:

    php artisan migrate
    php artisan optimize:clear

The migration will create the two tupad_form_scan_* application tables only.
It will not recreate jobs, job_batches, failed_jobs, or project_beneficiaries.

QUEUE CONFIGURATION
-------------------
Your existing .env already has:
    QUEUE_CONNECTION=database

Keep it.

In config/queue.php, find the database queue connection and set:
    'retry_after' => 420,

Do not replace the entire config/queue.php file. Only change retry_after in
the database connection. The OCR job timeout is 360 seconds, so retry_after
must be longer than the job timeout.

START TWO QUEUE WORKERS
-----------------------
Open TWO terminal windows in your Laravel backend directory. Run this in
BOTH windows:

    php artisan queue:work database --queue=default --sleep=1 --tries=3 --timeout=360

Keep both workers running while scanning. `php artisan serve` does not start
queue workers. After code deployment, restart workers with:

    php artisan queue:restart

For a production server, configure a process manager such as Supervisor so
workers restart automatically.

SCANNER SETTINGS
----------------
In WalkInFormScanModal.vue:
- BATCH_PAGES = 5: browser creates OCR batches of up to five pages.
- UPLOAD_CONCURRENCY = 3: browser uploads up to three chunks at a time.

The number of actual simultaneous OCR jobs is controlled by the number of
running Laravel queue worker processes. Start with two workers, check your
Gemini quota, and only then consider adding another worker.

REQUIREMENTS
------------
- PHP upload_max_filesize at least 25M.
- PHP post_max_size at least 30M.
- pdftoppm (Poppler) or Imagick with PDF support for PDF rendering.
- Laravel local private storage writable by both the web process and workers.
- Web process and workers must share the same storage and database.

TEST IN THIS ORDER
------------------
1. Start Laravel.
2. Start both queue workers.
3. Upload 5-10 pages first.
4. Confirm queue workers process jobs and progress advances.
5. Confirm review screen shows scan previews and extracted data.
6. Compare the records with the original scans.
7. Save approved records and confirm they appear in the existing project.
8. Test 20-30 pages before attempting 100-500 pages.

If Gemini returns HTTP 429, reduce the worker count or change BATCH_PAGES
from 5 to 3. Never increase worker count without checking the API quota.

SECURITY AND DATA HANDLING
--------------------------
The scans and OCR drafts contain beneficiary personal information. Keep the
API routes protected by auth:sanctum and appropriate project authorization.
This package temporarily stores OCR drafts in database rows and uploaded
scans in Laravel's private local storage. Follow your office's data-protection
requirements and retention policy. Revoke any API key that was exposed and
replace it in .env before testing.

LIMITATIONS
-----------
This version supports queue retries and progress polling while the browser
scanner remains open. It does not yet include browser-reload resume or a
manual retry button for a permanently failed page batch.
