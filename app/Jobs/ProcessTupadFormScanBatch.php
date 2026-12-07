<?php

namespace App\Jobs;

use App\Http\Controllers\Api\FormScanController;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

class ProcessTupadFormScanBatch implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Gemini can take several minutes for image-heavy batches. */
    public int $timeout = 360;
    public int $tries = 3;
    public array $backoff = [10, 30, 60];

    public function __construct(public int $pageBatchId)
    {
        $this->afterCommit();
    }

    public function handle(): void
    {
        $page = DB::table('tupad_form_scan_batch_pages')->where('id', $this->pageBatchId)->first();
        if (!$page) {
            return;
        }

        $batch = DB::table('tupad_form_scan_batches')->where('id', $page->scan_batch_id)->first();
        if (!$batch || $batch->status === 'cancelled' || $page->status === 'cancelled') {
            if (!empty($page->storage_path)) {
                Storage::disk('local')->delete($page->storage_path);
            }
            return;
        }

        if ($page->status === 'completed' || $page->status === 'failed') {
            return;
        }

        DB::table('tupad_form_scan_batch_pages')->where('id', $page->id)->update([
            'status'     => 'processing',
            'updated_at' => now(),
        ]);
        DB::table('tupad_form_scan_batches')->where('id', $batch->id)->where('status', '!=', 'cancelled')->update([
            'status'     => 'processing',
            'updated_at' => now(),
        ]);

        try {
            $result = app(FormScanController::class)->processQueuedScanFile(
                (int) $batch->project_id,
                (string) $page->storage_path,
                (string) $page->mime_type,
                (int) $page->page_offset
            );

            // A user may cancel while the provider request is running.
            $latestBatch = DB::table('tupad_form_scan_batches')->where('id', $batch->id)->first();
            if (!$latestBatch || $latestBatch->status === 'cancelled') {
                DB::table('tupad_form_scan_batch_pages')->where('id', $page->id)->update([
                    'status'     => 'cancelled',
                    'updated_at' => now(),
                ]);
                Storage::disk('local')->delete($page->storage_path);
                return;
            }

            DB::table('tupad_form_scan_batch_pages')->where('id', $page->id)->update([
                'status'        => 'completed',
                'blank_pages'   => (int) ($result['blank_pages'] ?? 0),
                'result_json'   => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'error_message' => null,
                'updated_at'    => now(),
            ]);

            // The original upload is no longer needed after successful extraction.
            Storage::disk('local')->delete($page->storage_path);
            app(FormScanController::class)->refreshBulkScanBatch((int) $batch->id);
        } catch (Throwable $e) {
            // Keep the source file so Laravel's automatic retry can read it again.
            Log::warning('TUPAD bulk scan page batch attempt failed', [
                'scan_batch_id' => $batch->id,
                'page_batch_id' => $page->id,
                'attempt'       => $this->attempts(),
                'message'       => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    public function failed(Throwable $exception): void
    {
        $page = DB::table('tupad_form_scan_batch_pages')->where('id', $this->pageBatchId)->first();
        if (!$page) {
            return;
        }

        $batch = DB::table('tupad_form_scan_batches')->where('id', $page->scan_batch_id)->first();
        if ($batch && $batch->status !== 'cancelled') {
            DB::table('tupad_form_scan_batch_pages')->where('id', $page->id)->update([
                'status'        => 'failed',
                'error_message' => mb_substr($exception->getMessage(), 0, 1500),
                'updated_at'    => now(),
            ]);
            app(FormScanController::class)->refreshBulkScanBatch((int) $batch->id);
        }

        if (!empty($page->storage_path)) {
            Storage::disk('local')->delete($page->storage_path);
        }

        Log::error('TUPAD bulk scan page batch permanently failed', [
            'scan_batch_id' => $page->scan_batch_id,
            'page_batch_id' => $page->id,
            'message'       => $exception->getMessage(),
        ]);
    }
}
