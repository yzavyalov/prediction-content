<?php

namespace App\Jobs;

use App\Models\MarketResolutionRun;
use App\Services\Resolution\MarketResolutionService;
use App\Services\Resolution\MarketResolutionPersistenceService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;
use Throwable;

class ProcessMarketResolution implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public int $uniqueFor = 300;

    public function __construct(
        public readonly int $marketResolutionRunId
    ) {
        $this->onQueue('resolution');
    }

    public function uniqueId(): string
    {
        return 'market-resolution-run:'
            . $this->marketResolutionRunId;
    }

    public function handle(
        MarketResolutionService $resolution,
        MarketResolutionPersistenceService $persistence,
    ): void {
        $run = MarketResolutionRun::findOrFail(
            $this->marketResolutionRunId
        );

        if (
            $run->status
            !== MarketResolutionRun::STATUS_PENDING
        ) {
            return;
        }

        if (!$persistence->claim($run)) {
            return;
        }

        $run->refresh();

        $pollInterval = max(
            10,
            (int) config(
                'services.gemini.resolution_poll_interval',
                60
            )
        );

        try {
            $response = $resolution->startBackground($run);

        } catch (ConnectionException $e) {
            /*
             * Gemini may have accepted the paid request
             * before the connection was interrupted.
             *
             * Do not submit another request automatically.
             */

            $persistence->markSubmissionUncertain(
                $run,
                $e->getMessage()
            );

            Log::warning(
                'Market resolution submission uncertain',
                [
                    'market_resolution_run_id' => $run->id,
                    'remote_market_id' => $run->remote_market_id,
                    'message' => $e->getMessage(),
                ]
            );

            return;

        } catch (Throwable $e) {
            /*
             * A confirmed client-side HTTP rejection
             * can be marked as failed.
             *
             * Other submission errors are treated
             * conservatively as uncertain.
             */

            if (preg_match(
                '/Gemini API request failed with HTTP 4\d{2}:/',
                $e->getMessage()
            )) {
                $persistence->markFailed(
                    $run,
                    $e->getMessage()
                );

                SendMarketResolutionResult::dispatch($run->id);

                return;
            }

            $persistence->markSubmissionUncertain(
                $run,
                $e->getMessage()
            );

            Log::error(
                'Market resolution background start uncertain',
                [
                    'market_resolution_run_id' => $run->id,
                    'remote_market_id' => $run->remote_market_id,
                    'message' => $e->getMessage(),
                ]
            );

            return;
        }

        try {
            $run = $persistence->markWaiting(
                $run,
                $response,
                $pollInterval
            );

        } catch (Throwable $e) {
            $persistence->markSubmissionUncertain(
                $run,
                $e->getMessage()
            );

            Log::error(
                'Failed to persist Gemini resolution interaction',
                [
                    'market_resolution_run_id' => $run->id,
                    'gemini_interaction_id' => $response['id'] ?? null,
                    'message' => $e->getMessage(),
                ]
            );

            throw $e;
        }

        if (
            $run->status
            !== MarketResolutionRun::STATUS_WAITING
        ) {
            return;
        }

        CheckMarketResolution::dispatch($run->id)
            ->delay($run->next_check_at);

        Log::info(
            'Market resolution background started',
            [
                'market_resolution_run_id' => $run->id,
                'remote_market_id' => $run->remote_market_id,
                'gemini_interaction_id' =>
                    $run->gemini_interaction_id,
            ]
        );
    }

    public function failed(?Throwable $exception): void
    {
        Log::error(
            'ProcessMarketResolution job failed',
            [
                'market_resolution_run_id' =>
                    $this->marketResolutionRunId,

                'message' => $exception?->getMessage(),
            ]
        );

        /*
         * Do not automatically reset the run to pending.
         *
         * The Gemini submission may already have succeeded.
         * Recovery must inspect the persisted state.
         */
    }
}
