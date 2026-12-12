<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CopyLocalDataToRemote extends Command
{
    protected $signature = 'tupad:copy-local-data
                            {--dry-run : Only show row counts, change nothing}
                            {--only= : Comma-separated table names to copy}';

    protected $description = 'Copy data from the local MySQL (local_source) into the current DB_* database';

    private const SKIP = [
        'migrations', 'cache', 'cache_locks', 'sessions', 'jobs', 'job_batches',
        'failed_jobs', 'password_reset_tokens', 'personal_access_tokens',
        'tupad_form_scan_batches', 'tupad_form_scan_batch_pages',
    ];

    public function handle(): int
    {
        $targetName = config('database.default');
        $t = config("database.connections.{$targetName}");
        $s = config('database.connections.local_source');

        if (!$s) {
            $this->error('Add the "local_source" connection to config/database.php first.');
            return 1;
        }

        if (($t['host'] ?? '') === ($s['host'] ?? '')
            && (string) ($t['port'] ?? '') === (string) ($s['port'] ?? '')
            && ($t['database'] ?? '') === ($s['database'] ?? '')) {
            $this->error('DB_HOST in .env is your LOCAL database. Point .env at Aiven first, otherwise this would wipe the source.');
            return 1;
        }

        $src = DB::connection('local_source');
        $dst = DB::connection($targetName);

        try {
            $src->getPdo();
        } catch (\Throwable $e) {
            $this->error('Cannot reach the local MySQL: ' . $e->getMessage());
            return 1;
        }

        $only = array_filter(array_map('trim', explode(',', (string) $this->option('only'))));

        $tables = collect($src->select('SHOW TABLES'))
            ->map(fn ($r) => (string) array_values((array) $r)[0])
            ->reject(fn ($n) => in_array($n, self::SKIP, true))
            ->when($only, fn ($c) => $c->filter(fn ($n) => in_array($n, $only, true)))
            ->values();

        $rows = [];
        foreach ($tables as $tbl) {
            $exists = Schema::connection($targetName)->hasTable($tbl);
            $rows[] = [
                $tbl,
                $src->table($tbl)->count(),
                $exists ? $dst->table($tbl)->count() : 'MISSING',
            ];
        }

        $this->info("Source: {$s['host']} / {$s['database']}");
        $this->info("Target: {$t['host']} / {$t['database']}");
        $this->table(['Table', 'Local rows', 'Target rows now'], $rows);

        if ($this->option('dry-run')) {
            $this->comment('Dry run only. Nothing was changed.');
            return 0;
        }

        if (!$this->confirm("This REPLACES the data in these tables on {$t['host']}. Continue?")) {
            return 1;
        }

        $dst->statement('SET FOREIGN_KEY_CHECKS=0');
        $exit = 0;

        try {
            foreach ($tables as $tbl) {
                                if (!Schema::connection($targetName)->hasTable($tbl)) {
                    // Create the missing table using the structure from the local database.
                    $create = (array) $src->selectOne("SHOW CREATE TABLE `{$tbl}`");
                    $dst->statement($create['Create Table']);
                    $this->line("{$tbl}: table was missing, created from local structure.");
                }

                $cols = array_flip(Schema::connection($targetName)->getColumnListing($tbl));
                $dst->table($tbl)->truncate();

                $buffer = [];
                $copied = 0;
                foreach ($src->table($tbl)->cursor() as $row) {
                    $buffer[] = array_intersect_key((array) $row, $cols);
                    if (count($buffer) >= 300) {
                        $dst->table($tbl)->insert($buffer);
                        $copied += count($buffer);
                        $buffer = [];
                    }
                }
                if ($buffer) {
                    $dst->table($tbl)->insert($buffer);
                    $copied += count($buffer);
                }

                $this->line("{$tbl}: copied {$copied}");
            }
        } catch (\Throwable $e) {
            $this->error('Stopped: ' . $e->getMessage());
            $exit = 1;
        } finally {
            $dst->statement('SET FOREIGN_KEY_CHECKS=1');
        }

        if ($exit === 0) {
            $this->info('Done. Run with --dry-run again to compare local and target counts.');
        }

        return $exit;
    }
}