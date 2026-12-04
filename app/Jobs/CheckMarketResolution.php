<?php

namespace App\Jobs;

use App\Models\MarketResolutionRun;
use App\Services\Resolution\MarketResolutionService;
use App\Services\Resolution\MarketResolutionValidationService;
use App\Services\Resolution\MarketResolutionPersistenceService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Throwable;

class CheckMarketResolution implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 120;

    public int $backoff = 60;

    public function __construct(
        public readonly int $marketResolutionRunId
    ) {
        $this->onQueue('resolution-polling');
    }

    public function middleware(): array
    {
        return [
            (new WithoutOverlapping(
                'market-resolution-poll-'
                . $this->marketResolutionRunId
            ))
                ->releaseAfter(30)
                ->expireAfter(180),
        ];
    }

    public function handle(
        MarketResolutionService $resolution,
        MarketResolutionValidationService $validation,
        MarketResolutionPersistenceService $persistence,
    ): void {
        $run = MarketResolutionRun::findOrFail(
            $this->marketResolutionRunId
        );

        if (
            $run->status
            !== MarketResolutionRun::STATUS_WAITING
        ) {
            return;
        }

        /*
         * Ignore duplicate jobs that arrived before
         * the next scheduled polling time.
         */

        if (
            $run->next_check_at !== null
            && $run->next_check_at->isFuture()
        ) {
            return;
        }

        if (empty($run->gemini_interaction_id)) {
            $this->failResolution(
                $run,
                $persistence,
                'Waiting resolution has no Gemini interaction ID.'
            );

            return;
        }

        $pollInterval = $this->pollInterval();

        try {
            $response = $resolution->getBackground($run);

        } catch (Throwable $e) {
            Log::warning(
                'Gemini market resolution polling failed',
                [
                    'market_resolution_run_id' => $run->id,

                    'gemini_interaction_id' =>
                        $run->gemini_interaction_id,

                    'message' => $e->getMessage(),
                ]
            );

            if ($this->isTimedOut($run)) {
                $this->failResolution(
                    $run,
                    $persistence,
                    'Gemini resolution polling exceeded '
                    . 'the configured waiting time. '
                    . $e->getMessage()
                );

                return;
            }

            $persistence->savePollingError(
                $run,
                $e->getMessage(),
                $pollInterval
            );

            $this->scheduleNextPoll($run);

            return;
        }

        /*
         * Check the actual Gemini status before
         * applying the local waiting timeout.
         *
         * A completed result must not be discarded
         * simply because the queue was delayed.
         */

        if ($resolution->isWaiting($response)) {
            if ($this->isTimedOut($run)) {
                $this->failResolution(
                    $run,
                    $persistence,
                    'Gemini background resolution exceeded '
                    . $this->maxWaitSeconds()
                    . ' seconds.',
                    $response
                );

                return;
            }

            $persistence->scheduleNextPoll(
                $run,
                $pollInterval
            );

            $this->scheduleNextPoll($run);

            return;
        }

        if (!$resolution->isCompleted($response)) {
            $this->failResolution(
                $run,
                $persistence,
                $resolution->extractError($response),
                $response
            );

            return;
        }

        /*
         * Gemini completed the interaction.
         *
         * Extract and validate the result before
         * allowing it to be persisted.
         */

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
         * Persistence errors are not validation errors.
         *
         * Let Laravel retry the job if the database
         * is temporarily unavailable.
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
                'status' => $run->status,
                'winning_outcome_id' => $run->winning_outcome_id,
                'input_tokens' => $run->input_tokens,
                'output_tokens' => $run->output_tokens,
            ]
        );

        SendMarketResolutionResult::dispatch($run->id);
    }

    private function scheduleNextPoll(
        MarketResolutionRun $run
    ): void {
        $run->refresh();

        if (
            $run->status
            !== MarketResolutionRun::STATUS_WAITING
        ) {
            return;
        }

        self::dispatch($run->id)
            ->delay(
                $run->next_check_at
                ?? now()->addSeconds(
                $this->pollInterval()
            )
            );
    }

    private function pollInterval(): int
    {
        return max(
            10,
            (int) config(
                'services.gemini.resolution_poll_interval',
                60
            )
        );
    }

    private function maxWaitSeconds(): int
    {
        return max(
            60,
            (int) config(
                'services.gemini.resolution_max_wait_seconds',
                7200
            )
        );
    }

    private function isTimedOut(
        MarketResolutionRun $run
    ): bool {
        $startedAt = $run->gemini_started_at
            ?? $run->started_at;

        if ($startedAt === null) {
            return true;
        }

        return $startedAt
            ->copy()
            ->addSeconds($this->maxWaitSeconds())
            ->isPast();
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

                'message' => $exception?->getMessage(),
            ]
        );

        /*
         * Keep the persisted resolution state.
         *
         * The recovery scheduler will resume polling
         * if the run is still waiting.
         */
    }
}
