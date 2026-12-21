<?php

namespace App\Console\Commands;

use App\Services\CatalogImporter;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('catalog:import
    {--path= : Root directory of the music library}
    {--dry-run : Report what would be imported without uploading or deleting anything}
    {--delete : Delete local source files after a successful upload}
    {--sync : Run upload jobs inline instead of dispatching to the queue}')]
#[Description('Import the local music library into the catalog and upload files to Backblaze B2')]
class CatalogImportCommand extends Command
{
    public function handle(CatalogImporter $importer): int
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

        $stats = $importer->run($root, $delete, $sync);

        $this->info("Import finished: {$stats['artists']} artists, {$stats['albums']} albums, {$stats['songs']} songs queued.");

        if (! $sync && $stats['songs'] > 0) {
            $this->warn('Song processing is queued. Run `php artisan queue:work` to process the jobs.');
        }

        return self::SUCCESS;
    }
}
