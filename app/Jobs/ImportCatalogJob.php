<?php

namespace App\Jobs;

use App\Models\ImportRun;
use App\Services\ImportRunner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ImportCatalogJob implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new job instance.
     */
    public function __construct(public int $importRunId) {}

    /**
     * Execute the job.
     */
    public function handle(ImportRunner $runner): void
    {
        $run = ImportRun::query()->find($this->importRunId);

        if ($run === null) {
            return;
        }

        $runner->executeQueued($run);
    }
}
