<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use ZipArchive;

/**
 * Writes every record and uploaded file to database/snapshot/ so that another
 * laptop can load exactly the same cases and accounts after a git pull.
 *
 * Only rows are exported. The tables themselves are rebuilt from the
 * migrations on import, which keeps the snapshot portable between MySQL 8 and
 * the MariaDB that ships with XAMPP.
 */
class DataExport extends Command
{
    protected $signature = 'etpb:data-export {--to= : Folder to write to (default: database/snapshot at the repo root)}';

    protected $description = 'Save all records and uploaded files so another laptop can load them';

    /** Runtime tables: rebuilt on their own and meaningless on another machine. */
    public const SKIP = [
        'migrations', 'sessions', 'cache', 'cache_locks', 'jobs', 'job_batches',
        'failed_jobs', 'login_attempts', 'password_reset_tokens',
    ];

    /** Skip tooling / non-app tables that may sit in the same MySQL database. */
    public static function shouldSkipTable(string $table): bool
    {
        if (in_array($table, self::SKIP, true)) {
            return true;
        }

        // phpMyAdmin metadata (pma__*), MySQL system leftovers, etc.
        return str_starts_with($table, 'pma__')
            || str_starts_with($table, 'mysql.')
            || str_starts_with($table, 'information_schema.');
    }

    public function handle(): int
    {
        $dir = $this->option('to') ?: self::defaultPath();
        File::ensureDirectoryExists($dir);

        $data = [];
        $counts = [];
        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            if (self::shouldSkipTable($table)) {
                continue;
            }
            try {
                $query = DB::table($table);
                if (Schema::hasColumn($table, 'id')) {
                    $query->orderBy('id');
                }
                $rows = $query->get()->map(fn ($r) => (array) $r)->all();
            } catch (\Throwable $e) {
                $this->warn("Skipping unreadable table {$table}: ".$e->getMessage());

                continue;
            }
            $data[$table] = $rows;
            $counts[$table] = count($rows);
        }

        File::put($dir.'/data.json.gz', gzencode(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 9));

        $files = $this->zipUploads($dir.'/storage.zip');

        File::put($dir.'/manifest.json', json_encode([
            'exported_at' => now()->toIso8601String(),
            'source' => DB::connection()->getDriverName().' '.DB::scalar('select version()').' / '.DB::getDatabaseName(),
            'migrations' => DB::table('migrations')->orderBy('id')->pluck('migration')->all(),
            'files' => $files,
            'counts' => $counts,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        $this->info(sprintf('Saved %d records from %d tables and %d uploaded files to %s',
            array_sum($counts), count($counts), $files, $dir));
        $this->line('  users: '.($counts['users'] ?? 0).', applications: '.($counts['applications'] ?? 0));

        return self::SUCCESS;
    }

    public static function defaultPath(): string
    {
        return dirname(base_path()).DIRECTORY_SEPARATOR.'database'.DIRECTORY_SEPARATOR.'snapshot';
    }

    /** Evidence, thumb impressions and generated sheets under storage/app. */
    private function zipUploads(string $target): int
    {
        File::delete($target);
        $root = storage_path('app');
        $files = collect(['private', 'public'])
            ->map(fn ($d) => $root.DIRECTORY_SEPARATOR.$d)
            ->filter(fn ($d) => is_dir($d))
            ->flatMap(fn ($d) => File::allFiles($d))
            ->reject(fn ($f) => $f->getFilename() === '.gitignore'
                || str_starts_with(str_replace('\\', '/', $f->getRelativePathname()), DataImport::BACKUP_DIR.'/'));

        if ($files->isEmpty()) {
            return 0;
        }

        $zip = new ZipArchive;
        $zip->open($target, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($files as $f) {
            $zip->addFile($f->getPathname(), str_replace('\\', '/', substr($f->getPathname(), strlen($root) + 1)));
        }
        $zip->close();

        return $files->count();
    }
}
