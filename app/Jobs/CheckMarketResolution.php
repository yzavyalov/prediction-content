<?php

namespace App\Jobs;

use App\Models\GeminiBackgroundRequest;
use App\Models\MarketResolutionRun;
use App\Services\Resolution\MarketResolutionService;
use App\Services\Resolution\MarketResolutionValidationService;
use App\Services\Resolution\MarketResolutionPersistenceService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class CheckMarketResolution implements ShouldQueue, \Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing
{
    use Queueable;

    public function uniqueId(): string
    {
        return (string) $this->marketResolutionRunId;
    }


    private const LOCK_SECONDS = 300;

    public int $tries = 3;

    public int $timeout = 120;

    public int $backoff = 60;

    public function __construct(
        public readonly int $marketResolutionRunId
    ) {
        $this->onQueue('resolution-polling');
    }

    public function handle(
        MarketResolutionService $resolution,
        MarketResolutionValidationService $validation,
        MarketResolutionPersistenceService $persistence,
    ): void {
        $lock = Cache::lock(
            'market-resolution-processing:'
            . $this->marketResolutionRunId,
            self::LOCK_SECONDS
        );

        if (!$lock->get()) {
            return;
        }

        try {
            $this->process(
                $resolution,
                $validation,
                $persistence
            );
        } finally {
            $lock->release();
        }
    }

    private function process(
        MarketResolutionService $resolution,
        MarketResolutionValidationService $validation,
        MarketResolutionPersistenceService $persistence,
    ): void {
        $run = MarketResolutionRun::findOrFail(
            $this->marketResolutionRunId
        );

        if (!$run->isActive()) {
            return;
        }

        if ($resolution->requiresLegacyRecovery($run)) {
            Log::warning(
                'Legacy market resolution requires recovery',
                [
                    'market_resolution_run_id' => $run->id,
                    'remote_market_id' => $run->remote_market_id,
                    'gemini_interaction_id' =>
                        $run->gemini_interaction_id,
                    'gemini_stage' => $run->gemini_stage,
                ]
            );

            return;
        }

        if (
            $run->status
            === MarketResolutionRun::STATUS_PENDING
        ) {
            if (!$persistence->claim($run)) {
                return;
            }

            $run->refresh();
        }

        if (!$run->isActive()) {
            return;
        }

        $request = $resolution->findBackgroundRequest(
            $run
        );

        if ($request === null) {
            $request = $resolution->registerBackgroundRequest(
                $run
            );
        }

        /*
         * Ignore early polling jobs.
         *
         * The background request registry is the
         * authoritative source of polling time.
         */

        if (
            !$request->isTerminal()
            && $request->next_check_at !== null
            && $request->next_check_at->isFuture()
        ) {
            return;
        }

        $request = $resolution->advanceBackgroundRequest(
            $run,
            $request
        );

        $run = $persistence->syncBackgroundRequest(
            $run,
            $request
        );

        if (!$run->isActive()) {
            return;
        }

        if (
            $request->status
            === GeminiBackgroundRequest::STATUS_COMPLETED
        ) {
            $this->completeResolution(
                $run,
                $request,
                $resolution,
                $validation,
                $persistence
            );

            return;
        }

        if (
            $request->status
            === GeminiBackgroundRequest::STATUS_FAILED
        ) {
            $this->failResolution(
                $run,
                $persistence,
                $request->error_message
                ?? 'Gemini background resolution failed.'
            );

            return;
        }

        if (
            $request->status
            === GeminiBackgroundRequest::STATUS_CANCELLED
        ) {
            $this->failResolution(
                $run,
                $persistence,
                $request->error_message
                ?? 'Gemini background resolution cancelled.'
            );

            return;
        }

        $this->scheduleNextPoll(
            $run,
            $request
        );
    }

    private function completeResolution(
        MarketResolutionRun $run,
        GeminiBackgroundRequest $request,
        MarketResolutionService $resolution,
        MarketResolutionValidationService $validation,
        MarketResolutionPersistenceService $persistence,
    ): void {
        /*
         * Checkpoint retrieval errors are not
         * resolution validation errors.
         *
         * Allow Laravel to retry the job if the
         * stored response is temporarily unavailable.
         */

        $response = $resolution->getCompletedResponse(
            $run,
            $request
        );

        try {
            $result = $resolution->extractResult(
                $response
            );

            $validated = $validation->validate(
                $run,
                $result,
                $response
            );

            $usage = $resolution->extractUsage(
                $response
            );

        } catch (Throwable $e) {
            $this->failResolution(
                $run,
                $persistence,
                'Gemini resolution validation failed: '
                . $e->getMessage(),
                $response
            );

            return;
        }

        /*
         * Persistence errors must not cause
         * another paid Gemini submission.
         *
         * The completed response remains available
         * in the background checkpoint.
         */

        $run = $persistence->saveResult(
            $run,
            $validated,
            $response,
            $usage
        );

        if (!$run->isFinished()) {
            return;
        }

        Log::info(
            'Market resolution completed',
            [
                'market_resolution_run_id' => $run->id,
                'remote_market_id' => $run->remote_market_id,
                'gemini_background_request_id' => $request->id,
                'status' => $run->status,
                'winning_outcome_id' => $run->winning_outcome_id,
                'input_tokens' => $run->input_tokens,
                'output_tokens' => $run->output_tokens,
            ]
        );

        SendMarketResolutionResult::dispatch($run->id);
    }

    private function scheduleNextPoll(
        MarketResolutionRun $run,
        GeminiBackgroundRequest $request,
    ): void {
        if (!$run->isActive() || $request->isTerminal()) {
            return;
        }

        /*
         * Uncertain submissions require recovery.
         *
         * Never create an endless polling chain
         * for a request without a confirmed
         * interaction ID.
         */

        if (in_array(
            $request->status,
            [
                GeminiBackgroundRequest::STATUS_SUBMITTING,
                GeminiBackgroundRequest::STATUS_UNCERTAIN,
            ],
            true
        )) {
            Log::warning(
                'Market resolution requires submission recovery',
                [
                    'market_resolution_run_id' => $run->id,
                    'gemini_background_request_id' => $request->id,
                    'gemini_request_status' => $request->status,
                ]
            );

            return;
        }

        /*
         * A running request without next_check_at
         * has suspended polling.
         *
         * Recovery must explicitly resume it.
         */

        if (
            $request->status
            === GeminiBackgroundRequest::STATUS_RUNNING
            && $request->next_check_at === null
        ) {
            Log::warning(
                'Market resolution polling suspended',
                [
                    'market_resolution_run_id' => $run->id,
                    'gemini_background_request_id' => $request->id,
                    'gemini_interaction_id' => $request->interaction_id,
                    'network_attempts' => $request->network_attempts,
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

        $delay = now()->addSeconds(
            $pollInterval
        );

        if (
            $request->next_check_at !== null
            && $request->next_check_at->greaterThan($delay)
        ) {
            $delay = $request->next_check_at;
        }

        self::dispatch($run->id)
            ->onQueue('resolution-polling')
            ->delay($delay);
    }

    private function failResolution(
        MarketResolutionRun $run,
        MarketResolutionPersistenceService $persistence,
        string $message,
        ?array $response = null,
    ): void {
        $run = $persistence->markFailed(
            $run,
            $message,
            $response
        );

        Log::error(
            'Market resolution failed',
            [
                'market_resolution_run_id' => $run->id,
                'remote_market_id' => $run->remote_market_id,
                'gemini_interaction_id' =>
                    $run->gemini_interaction_id,
                'message' => $message,
            ]
        );

        if ($run->isFinished()) {
            SendMarketResolutionResult::dispatch($run->id);
        }
    }

    public function failed(?Throwable $exception): void
    {
        Log::error(
            'CheckMarketResolution job failed',
            [
                'market_resolution_run_id' =>
                    $this->marketResolutionRunId,

                'exception_type' => $exception !== null
                    ? get_class($exception)
                    : null,
            ]
        );

        /*
         * Preserve the business state and
         * the background request registry.
         *
         * The recovery scheduler must resume
         * unfinished resolution processing.
         */
    }
}
