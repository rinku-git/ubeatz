<?php

namespace App\Console\Commands;

use App\Enums\ImportRunStatus;
use App\Models\ImportRun;
use App\Services\CatalogImporter;
use App\Services\ImportRunner;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use RuntimeException;

#[Signature('catalog:import
    {--path= : Root directory of the music library}
    {--dry-run : Report what would be imported without uploading or deleting anything}
    {--delete : Delete local source files after a successful upload}
    {--sync : Run upload jobs inline instead of dispatching to the queue}')]
#[Description('Import the local music library into the catalog and upload files to Backblaze B2')]
class CatalogImportCommand extends Command
{
    public function handle(CatalogImporter $importer, ImportRunner $runner): int
    {
        $root = $this->option('path') ?: config('ubeatz.library.path');

        if (blank($root) || ! is_dir($root)) {
            $this->error('Library path not found: '.($root ?: '(empty)'));

            return self::FAILURE;
        }

        $root = rtrim((string) $root, '/\\');

        if ($this->option('dry-run')) {
            $stats = $importer->preview($root);

            $this->info("Dry run: {$stats['artists']} artists, {$stats['albums']} albums, {$stats['songs']} songs ({$stats['lyrics']} with lyrics) would be imported.");

            return self::SUCCESS;
        }

        $delete = (bool) $this->option('delete');
        $sync = (bool) $this->option('sync');

        try {
            $run = $runner->createRun($root, $delete);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $pending = $runner->prepare($run);

        if ($run->status === ImportRunStatus::Failed) {
            $this->error('Import failed while scanning: '.($run->error ?? 'unknown error'));

            return self::FAILURE;
        }

        $total = $run->total_songs;
        $this->info("Import started: {$total} songs pending.");

        if ($total > 0) {
            if ($sync) {
                $bar = $this->output->createProgressBar($total);
                $bar->start();

                $runner->processSync($run, $pending, function () use ($bar): void {
                    $bar->advance();
                });

                $bar->finish();
                $this->newLine();
            } else {
                $runner->processQueued($run, $pending);

                $this->warn('Song processing is queued. Run `php artisan queue:work` to process the jobs.');
            }
        }

        $this->printSummary($run->fresh());

        return self::SUCCESS;
    }

    private function printSummary(ImportRun $run): void
    {
        $this->info(sprintf(
            'Import finished: %d processed, %d failed, %d with lyrics.',
            $run->processed_songs,
            $run->failed_songs,
            $run->lyrics_songs,
        ));
    }
}
