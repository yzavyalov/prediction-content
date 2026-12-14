<?php

namespace App\Jobs;

use App\Models\EventExtractionBatch;
use App\Models\GeminiBackgroundRequest;
use App\Services\Events\EventProcessingService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Throwable;

class PollEventExtractionBatch implements ShouldQueue, \Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing
{
    use Queueable;

    public function uniqueId(): string
    {
        return (string) $this->eventExtractionBatchId;
    }


    public int $tries = 3;

    public int $timeout = 120;

    public int $backoff = 60;

    public function __construct(
        public readonly int $eventExtractionBatchId
    ) {
        $this->onQueue('event-extraction-polling');
    }

    public function middleware(): array
    {
        return [
            (new WithoutOverlapping(
                'event-extraction-poll:'
                . $this->eventExtractionBatchId
            ))
                ->dontRelease()
                ->expireAfter(180),
        ];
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

    /*
    |--------------------------------------------------------------------------
    | Schedule next polling attempt
    |--------------------------------------------------------------------------
    */

    private function scheduleNextPoll(
        EventExtractionBatch $batch
    ): void {
        $request = $batch->geminiBackgroundRequests()
            ->orderByDesc('id')
            ->first();

        /*
         * Never repeat an uncertain Gemini submission.
         * Recovery must use the existing checkpoint.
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
                'Extraction submission requires recovery',
                [
                    'batch_id' => $batch->id,
                    'background_request_id' => $request->id,
                    'request_status' => $request->status,
                ]
            );

            return;
        }

        /*
         * Do not restart suspended polling automatically.
         */

        if (
            $request !== null
            && $request->status ===
            GeminiBackgroundRequest::STATUS_RUNNING
            && $request->next_check_at === null
        ) {
            Log::warning(
                'Extraction polling is suspended',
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

        /*
         * Respect delays imposed by Gemini load control
         * and background request scheduling.
         */

        if (
            $request !== null
            && $request->next_check_at !== null
            && $request->next_check_at->gt($nextCheckAt)
        ) {
            $nextCheckAt = $request->next_check_at;
        }

        self::dispatch(
            $batch->id
        )->delay($nextCheckAt);
    }

    /*
    |--------------------------------------------------------------------------
    | Job failure
    |--------------------------------------------------------------------------
    */

    public function failed(
        ?Throwable $exception
    ): void {
        Log::error(
            'PollEventExtractionBatch job failed',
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
