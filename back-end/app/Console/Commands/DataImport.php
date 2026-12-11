<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use ZipArchive;

/**
 * Replaces this laptop's records and uploaded files with a snapshot written by
 * etpb:data-export. The current records are backed up first.
 *
 * Order matters: the tables are built with the migrations the snapshot was
 * taken under, the rows are loaded, and only then do any newer migrations run,
 * so that a migration which reshapes data finds the data it expects.
 */
class DataImport extends Command
{
    /** Under storage/app/private, and left out of every export. */
    public const BACKUP_DIR = 'db-backups';

    protected $signature = 'etpb:data-import
        {--from= : Snapshot folder (default: database/snapshot at the repo root)}
        {--no-backup : Do not back up the current records first}
        {--force : Do not ask for confirmation}';

    protected $description = 'Load the records and uploaded files saved by etpb:data-export';

    public function handle(): int
    {
        $dir = $this->option('from') ?: DataExport::defaultPath();
        $manifestPath = $dir.'/manifest.json';
        if (! is_file($manifestPath) || ! is_file($dir.'/data.json.gz')) {
            $this->error("No snapshot in {$dir}. Run php artisan etpb:data-export on the laptop that has the data.");

            return self::FAILURE;
        }
        $manifest = json_decode(File::get($manifestPath), true, flags: JSON_THROW_ON_ERROR);

        $migrationDir = database_path('migrations');
        $missing = array_filter($manifest['migrations'], fn ($m) => ! is_file("{$migrationDir}/{$m}.php"));
        if ($missing) {
            $this->error('The snapshot needs migrations this code does not have. Pull the latest code first:');
            foreach ($missing as $m) {
                $this->line("  {$m}");
            }

            return self::FAILURE;
        }

        $this->line("Snapshot taken {$manifest['exported_at']} from {$manifest['source']}");
        if (! $this->option('force') && ! $this->confirm('Replace the records on this laptop with this snapshot?')) {
            return self::FAILURE;
        }

        $hasData = Schema::hasTable('migrations') && Schema::hasTable('users');
        if ($hasData && ! $this->option('no-backup')) {
            $backup = storage_path('app/private/'.self::BACKUP_DIR.'/'.now()->format('Y-m-d_His'));
            $this->call('etpb:data-export', ['--to' => $backup]);
            $this->line("Previous records backed up. To put them back: php artisan etpb:data-import --from=\"{$backup}\"");
        }

        $this->info('Rebuilding tables...');
        Schema::dropAllTables();
        $this->callSilently('migrate', [
            '--path' => array_map(fn ($m) => "{$migrationDir}/{$m}.php", $manifest['migrations']),
            '--realpath' => true,
            '--force' => true,
        ]);

        $this->info('Loading records...');
        $data = json_decode(gzdecode(File::get($dir.'/data.json.gz')), true, flags: JSON_THROW_ON_ERROR);
        Schema::withoutForeignKeyConstraints(function () use ($data) {
            foreach ($data as $table => $rows) {
                if (DataExport::shouldSkipTable($table) || ! Schema::hasTable($table)) {
                    $this->warn("  skipped {$table}: not an application table in this code");

                    continue;
                }
                // Migrations may insert reference rows of their own; the snapshot is authoritative.
                DB::table($table)->delete();
                $columns = array_flip(Schema::getColumnListing($table));
                foreach (array_chunk($rows, 200) as $chunk) {
                    DB::table($table)->insert(array_map(fn ($r) => array_intersect_key($r, $columns), $chunk));
                }
            }
        });

        $this->info('Applying newer migrations, if any...');
        $this->call('migrate', ['--force' => true]);

        $files = $this->restoreUploads($dir.'/storage.zip');
        Cache::flush();

        $wrong = [];
        foreach ($manifest['counts'] as $table => $expected) {
            if (DataExport::shouldSkipTable($table) || ! Schema::hasTable($table)) {
                continue;
            }
            if (DB::table($table)->count() < $expected) {
                $wrong[] = $table;
            }
        }
        if ($wrong) {
            $this->error('Some tables have fewer records than the snapshot: '.implode(', ', $wrong));

            return self::FAILURE;
        }

        $this->info(sprintf('Loaded %d records and %d uploaded files.', array_sum($manifest['counts']), $files));
        $this->line('  users: '.DB::table('users')->count().', applications: '.DB::table('applications')->count());

        return self::SUCCESS;
    }

    private function restoreUploads(string $zipPath): int
    {
        if (! is_file($zipPath)) {
            return 0;
        }
        $zip = new ZipArchive;
        if ($zip->open($zipPath) !== true) {
            $this->warn('Could not open storage.zip; uploaded files were not restored.');

            return 0;
        }
        $zip->extractTo(storage_path('app'));
        $count = $zip->numFiles;
        $zip->close();

        return $count;
    }
}
