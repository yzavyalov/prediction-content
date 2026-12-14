<?php

namespace App\Jobs;

use App\Services\Discovery\SourceAnalysisService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ProcessSourceAnalysis implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;
    public int $timeout = 600;
    public int $backoff = 60;

    public function __construct(
        public int $sourceAnalysisId
    ) {
        $this->onQueue('source-analysis');
    }

    public function handle(SourceAnalysisService $service): void
    {
        $service->process($this->sourceAnalysisId);
    }
}
