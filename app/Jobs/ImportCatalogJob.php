<?php

namespace App\Jobs;

use App\Services\CatalogImporter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ImportCatalogJob implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new job instance.
     */
    public function __construct(
        public string $root,
        public bool $deleteSource,
    ) {}

    /**
     * Execute the job.
     */
    public function handle(CatalogImporter $importer): void
    {
        $importer->run($this->root, $this->deleteSource);
    }
}
