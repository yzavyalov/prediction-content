<?php

namespace App\Jobs;

use App\Models\EventExtractionBatch;
use App\Models\GeminiBackgroundRequest;
use App\Services\Events\EventProcessingService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

class ProcessEventExtractionBatch implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public int $uniqueFor = 300;

    public function __construct(
        public readonly int $eventExtractionBatchId
    ) {
        $this->onQueue('event-extraction');
    }

    public function uniqueId(): string
    {
        return 'event-extraction-batch:'
            . $this->eventExtractionBatchId;
    }

    public function handle(
        EventProcessingService $processor
    ): void {
        $batch = EventExtractionBatch::query()
            ->findOrFail($this->eventExtractionBatchId);

        if (!$batch->isActive()) {
            return;
        }

        $batch = $processor->process($batch);
        app(\App\Services\Generation\DiscoveryPipelineService::class)->advance($batch->discovery_run_id);

        if ($batch->isActive()) {
            $this->scheduleNextPoll($batch);
        }
    }

    private function scheduleNextPoll(
        EventExtractionBatch $batch
    ): void {
        $request = $batch->geminiBackgroundRequests()
            ->orderByDesc('id')
            ->first();

        /*
         * An uncertain submission must be recovered
         * without sending a new Gemini request.
         */

        if (
            $request !== null
            && in_array(
                $request->status,
                [
                    GeminiBackgroundRequest::STATUS_SUBMITTING,
                    GeminiBackgroundRequest::STATUS_UNCERTAIN,
                ],
                true
            )
        ) {
            Log::warning(
                'Extraction batch requires submission recovery',
                [
                    'batch_id' => $batch->id,
                    'background_request_id' => $request->id,
                    'request_status' => $request->status,
                ]
            );

            return;
        }

        /*
         * Polling has been suspended after repeated
         * network errors or requires manual recovery.
         */

        if (
            $request !== null
            && $request->status ===
            GeminiBackgroundRequest::STATUS_RUNNING
            && $request->next_check_at === null
        ) {
            Log::warning(
                'Extraction batch polling is suspended',
                [
                    'batch_id' => $batch->id,
                    'background_request_id' => $request->id,
                ]
            );

            return;
        }

        $pollInterval = max(
            1,
            (int) config(
                'services.gemini.background.poll_interval',
                60
            )
        );

        $nextCheckAt = now()->addSeconds(
            $pollInterval
        );

        if (
            $request !== null
            && $request->next_check_at !== null
            && $request->next_check_at->gt($nextCheckAt)
        ) {
            $nextCheckAt = $request->next_check_at;
        }

        PollEventExtractionBatch::dispatch(
            $batch->id
        )->delay($nextCheckAt);
    }

    public function failed(
        ?Throwable $exception
    ): void {
        Log::error(
            'ProcessEventExtractionBatch job failed',
            [
                'batch_id' =>
                    $this->eventExtractionBatchId,

                'exception' =>
                    $exception !== null
                        ? $exception::class
                        : null,
            ]
        );
    }
}
