<?php

namespace App\Jobs;

use App\Services\Generation\DiscoveryPipelineService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ProcessDiscoveryEvents implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;
    public int $timeout = 120;
    public int $backoff = 60;

    public function __construct(
        public readonly int $discoveryRunId,
        public bool $generateMarkets = true,
    ) { $this->onQueue('event-extraction'); }

    public function handle(DiscoveryPipelineService $pipeline): void
    {
        $pipeline->advance($this->discoveryRunId);
    }
}
