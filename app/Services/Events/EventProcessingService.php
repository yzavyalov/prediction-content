<?php

namespace App\Services\Events;

use App\Models\EventExtractionBatch;
use App\Models\GeminiBackgroundRequest;
use App\Models\GenerationRun;
use App\Services\AI\GeminiBackgroundCheckpointService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class EventProcessingService
{
    private const LOCK_SECONDS = 300;

    public function __construct(
        private readonly EventExtractionService $extraction,
        private readonly GeminiBackgroundCheckpointService $checkpoints,
    ) {
    }

    /*
    |--------------------------------------------------------------------------
    | Process extraction batch
    |--------------------------------------------------------------------------
    */

    public function process(
        EventExtractionBatch $batch
    ): EventExtractionBatch {
        $lock = Cache::lock(
            'event-extraction-processing:' . $batch->id,
            self::LOCK_SECONDS
        );

        if (!$lock->get()) {
            return $batch->refresh();
        }

        try {
            return $this->processLocked($batch->id);

        } catch (Throwable $e) {
            Log::error(
                'Event extraction batch processing error',
                [
                    'batch_id' => $batch->id,
                    'exception' => $e::class,
                ]
            );

            throw $e;

        } finally {
            $lock->release();
        }
    }

    private function processLocked(
        int $batchId
    ): EventExtractionBatch {
        $batch = EventExtractionBatch::query()
            ->findOrFail($batchId);

        if (!$batch->isActive()) {
            return $batch;
        }

        /*
         * Recover an existing request before attempting
         * to register a new one.
         */

        $request = $this->extraction
            ->findBackgroundRequest($batch);

        if ($batch->isPending()) {
            if (
                $request === null
                && !$this->canStart($batch)
            ) {
                return $batch;
            }

            $batch = $this->claim($batchId);
        }

        if (!$batch->isRunning()) {
            return $batch;
        }

        /*
         * Register a new request only when the parent
         * generation allows new submissions.
         */

        if ($request === null) {
            if (!$this->canStart($batch)) {
                return $batch;
            }

            $request = $this->extraction
                ->registerBackgroundRequest($batch);
        }

        /*
         * Submit, recover or poll the existing request.
         */

        $request = $this->extraction
            ->advanceBackgroundRequest(
                $batch,
                $request
            );

        $batch = $this->syncRequestUsage(
            $batch,
            $request
        );

        if (!$batch->isRunning()) {
            return $batch;
        }

        /*
         * Process terminal Gemini request states.
         */

        return match ($request->status) {
            GeminiBackgroundRequest::STATUS_COMPLETED =>
            $this->completeBatch(
                $batch,
                $request
            ),

            GeminiBackgroundRequest::STATUS_FAILED =>
            $this->failBatch(
                $batch,
                $request
            ),

            GeminiBackgroundRequest::STATUS_CANCELLED =>
            $this->cancelBatch(
                $batch,
                $request
            ),

            default => $batch,
        };
    }

    /*
    |--------------------------------------------------------------------------
    | Batch claim
    |--------------------------------------------------------------------------
    */

    private function claim(
        int $batchId
    ): EventExtractionBatch {
        return DB::transaction(
            function () use ($batchId) {
                $batch = EventExtractionBatch::query()
                    ->lockForUpdate()
                    ->findOrFail($batchId);

                if (!$batch->isPending()) {
                    return $batch;
                }

                $batch->update([
                    'status' =>
                        EventExtractionBatch::STATUS_RUNNING,

                    'started_at' =>
                        $batch->started_at ?? now(),

                    'finished_at' => null,
                    'error_message' => null,
                ]);

                return $batch->refresh();
            },
            3
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Generation availability
    |--------------------------------------------------------------------------
    */

    private function canStart(
        EventExtractionBatch $batch
    ): bool {
        if (!$batch->isActive()) {
            return false;
        }

        $run = $batch->discoveryRun()->first();

        if ($run === null) {
            return false;
        }

        if (!in_array(
            $run->status,
            [
                'pending',
                'running',
                'completed',
                'failed',
            ],
            true
        )) {
            return false;
        }

        if ($run->generation_run_id === null) {
            return false;
        }

        return GenerationRun::query()
            ->whereKey($run->generation_run_id)
            ->whereIn(
                'status',
                [
                    'pending',
                    'running',
                ]
            )
            ->exists();
    }

    /*
    |--------------------------------------------------------------------------
    | Gemini request statistics
    |--------------------------------------------------------------------------
    */

    private function syncRequestUsage(
        EventExtractionBatch $batch,
        GeminiBackgroundRequest $request
    ): EventExtractionBatch {
        return DB::transaction(
            function () use ($batch, $request) {
                $lockedBatch = EventExtractionBatch::query()
                    ->lockForUpdate()
                    ->findOrFail($batch->id);

                if (!$lockedBatch->isRunning()) {
                    return $lockedBatch;
                }

                $lockedBatch->update([
                    'input_tokens' =>
                        max(0, (int) $request->input_tokens),

                    'output_tokens' =>
                        max(0, (int) $request->output_tokens),

                    'total_tokens' =>
                        max(
                            (int) $request->input_tokens
                            + (int) $request->output_tokens,
                            (int) $request->total_tokens,
                            0
                        ),

                    'error_message' =>
                        $request->error_message,
                ]);

                return $lockedBatch->refresh();
            },
            3
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Complete extraction
    |--------------------------------------------------------------------------
    */

    private function completeBatch(
        EventExtractionBatch $batch,
        GeminiBackgroundRequest $request
    ): EventExtractionBatch {
        /*
         * Verify that the completed Gemini response
         * is available and belongs to this batch.
         */

        $response = $this->extraction
            ->getCompletedResponse(
                $batch,
                $request
            );

        /*
         * Reuse the normalized checkpoint whenever
         * it has already been created.
         */

        $events = $this->checkpoints
            ->loadEvents($request->request_key);

        if ($events === null) {
            $events = $this->extraction
                ->extractResult(
                    $batch,
                    $request
                );

            if (!array_is_list($events)) {
                throw new RuntimeException(
                    'Extraction result must be a sequential list.'
                );
            }

            $this->checkpoints->saveEvents(
                $request->request_key,
                $events
            );

            $events = $this->checkpoints
                ->loadEvents($request->request_key);

            if ($events === null) {
                throw new RuntimeException(
                    'Normalized extraction checkpoint is missing.'
                );
            }
        }

        $usage = $this->extraction
            ->extractUsage($response);

        $eventsCount = count($events);

        /*
         * The checkpoint must exist before the batch
         * is marked as completed.
         */

        return DB::transaction(
            function () use (
                $batch,
                $usage,
                $eventsCount
            ) {
                $lockedBatch = EventExtractionBatch::query()
                    ->lockForUpdate()
                    ->findOrFail($batch->id);

                if (!$lockedBatch->isRunning()) {
                    return $lockedBatch;
                }

                $finishedAt = now();

                $lockedBatch->update([
                    'status' =>
                        EventExtractionBatch::STATUS_COMPLETED,

                    'events_count' => $eventsCount,

                    'input_tokens' =>
                        $usage['input_tokens'],

                    'output_tokens' =>
                        $usage['output_tokens'],

                    'total_tokens' =>
                        $usage['total_tokens'],

                    'error_message' => null,

                    'finished_at' => $finishedAt,

                    'deduplication_status' =>
                        $eventsCount > 0
                            ? EventExtractionBatch::STATUS_PENDING
                            : EventExtractionBatch::STATUS_COMPLETED,

                    'deduplication_next_index' => 0,

                    'deduplication_error_message' => null,

                    'deduplication_started_at' =>
                        $eventsCount === 0
                            ? $finishedAt
                            : null,

                    'deduplication_finished_at' =>
                        $eventsCount === 0
                            ? $finishedAt
                            : null,
                ]);

                return $lockedBatch->refresh();
            },
            3
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Failed extraction
    |--------------------------------------------------------------------------
    */

    private function failBatch(
        EventExtractionBatch $batch,
        GeminiBackgroundRequest $request
    ): EventExtractionBatch {
        return $this->finishUnsuccessfulBatch(
            $batch,
            $request,
            EventExtractionBatch::STATUS_FAILED,
            $request->error_message
            ?? 'Gemini extraction request failed.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Cancelled extraction
    |--------------------------------------------------------------------------
    */

    private function cancelBatch(
        EventExtractionBatch $batch,
        GeminiBackgroundRequest $request
    ): EventExtractionBatch {
        return $this->finishUnsuccessfulBatch(
            $batch,
            $request,
            EventExtractionBatch::STATUS_CANCELLED,
            $request->error_message
            ?? 'Gemini extraction request was cancelled.'
        );
    }

    private function finishUnsuccessfulBatch(
        EventExtractionBatch $batch,
        GeminiBackgroundRequest $request,
        string $status,
        string $errorMessage
    ): EventExtractionBatch {
        return DB::transaction(
            function () use (
                $batch,
                $request,
                $status,
                $errorMessage
            ) {
                $lockedBatch = EventExtractionBatch::query()
                    ->lockForUpdate()
                    ->findOrFail($batch->id);

                if (!$lockedBatch->isRunning()) {
                    return $lockedBatch;
                }

                $finishedAt = now();

                $lockedBatch->update([
                    'status' => $status,

                    'input_tokens' =>
                        max(0, (int) $request->input_tokens),

                    'output_tokens' =>
                        max(0, (int) $request->output_tokens),

                    'total_tokens' =>
                        max(
                            (int) $request->input_tokens
                            + (int) $request->output_tokens,
                            (int) $request->total_tokens,
                            0
                        ),

                    'error_message' => $errorMessage,

                    'finished_at' => $finishedAt,

                    'deduplication_status' =>
                        EventExtractionBatch::STATUS_CANCELLED,

                    'deduplication_error_message' =>
                        'Extraction did not complete successfully.',

                    'deduplication_finished_at' =>
                        $finishedAt,
                ]);

                return $lockedBatch->refresh();
            },
            3
        );
    }
}
