<?php

namespace App\Jobs;

use App\Models\EventExtractionBatch;
use App\Models\GeminiBackgroundRequest;
use App\Services\Events\EventDeduplicationProcessingService;
use App\Services\Events\EventDeduplicationService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

class PollEventDeduplicationBatch implements ShouldQueue
{
    use Queueable;

    public int $tries = 0;
    public int $maxExceptions = 3;
    public int $timeout = 120;
    public int $backoff = 60;

    public function __construct(public readonly int $eventExtractionBatchId)
    {
        $this->onQueue('event-deduplication-polling');
    }

    public function handle(EventDeduplicationProcessingService $processor, EventDeduplicationService $deduplication): void
    {
        $batch = EventExtractionBatch::query()->find($this->eventExtractionBatchId);
        if (!$batch || !$batch->isCompleted() || !$batch->isDeduplicationActive()) {
            return;
        }
        $batch = $processor->process($batch);
        app(\App\Services\Generation\DiscoveryPipelineService::class)->advance($batch->discovery_run_id);
        if (!$batch->isDeduplicationRunning()) {
            return;
        }
        $request = $deduplication->findBackgroundRequest($batch, (int) $batch->deduplication_next_index);
        if ($request && (in_array($request->status, [GeminiBackgroundRequest::STATUS_SUBMITTING, GeminiBackgroundRequest::STATUS_UNCERTAIN], true)
                || ($request->status === GeminiBackgroundRequest::STATUS_RUNNING && $request->next_check_at === null))) {
            Log::warning('Deduplication requires recovery', ['batch_id' => $batch->id, 'request_id' => $request->id]);
            return;
        }
        $delay = now()->addSeconds($request ? max(1, (int) config('services.gemini.background.poll_interval', 60)) : 2);
        if ($request?->next_check_at && $request->next_check_at->gt($delay)) {
            $delay = $request->next_check_at;
        }
        $this->release(max(1, $delay->getTimestamp() - now()->getTimestamp()));
    }

    public function failed(Throwable $exception): void
    {
        Log::error('Deduplication job failed', ['batch_id' => $this->eventExtractionBatchId, 'exception' => $exception::class]);
    }
}
