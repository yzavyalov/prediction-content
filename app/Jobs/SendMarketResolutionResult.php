<?php

namespace App\Jobs;

use App\Models\MarketResolutionRun;
use App\Services\Resolution\MarketResolutionCallbackService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Throwable;

class SendMarketResolutionResult implements ShouldQueue, \Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing
{
    use Queueable;

    public function uniqueId(): string
    {
        return (string) $this->marketResolutionRunId;
    }


    public int $tries = 3;

    public int $timeout = 60;

    public int $backoff = 60;

    public function __construct(
        public readonly int $marketResolutionRunId
    ) {
        $this->onQueue('resolution-callbacks');
    }

    public function middleware(): array
    {
        return [
            (new WithoutOverlapping(
                'market-resolution-callback-'
                . $this->marketResolutionRunId
            ))
                ->releaseAfter(30)
                ->expireAfter(120),
        ];
    }

    public function handle(
        MarketResolutionCallbackService $callback
    ): void {
        $run = MarketResolutionRun::findOrFail(
            $this->marketResolutionRunId
        );

        if (!$run->isFinished()) {
            return;
        }

        if ($run->isCallbackDelivered()) {
            return;
        }

        if (!in_array(
            $run->callback_status,
            [
                MarketResolutionRun::CALLBACK_PENDING,
                MarketResolutionRun::CALLBACK_FAILED,
            ],
            true
        )) {
            return;
        }

        if (
            $run->callback_next_attempt_at !== null
            && $run->callback_next_attempt_at->isFuture()
        ) {
            return;
        }

        if (
            $run->callback_attempts
            >= $this->maxAttempts()
        ) {
            return;
        }

        try {
            $callback->send($run);

        } catch (Throwable $e) {
            $run->refresh();

            Log::warning(
                'Market resolution callback delivery failed',
                [
                    'market_resolution_run_id' => $run->id,
                    'remote_market_id' => $run->remote_market_id,
                    'callback_attempts' => $run->callback_attempts,
                    'message' => $e->getMessage(),
                ]
            );

            /*
             * The callback service already persisted
             * the failure and the next retry time.
             */

            if (
                $run->callback_status
                === MarketResolutionRun::CALLBACK_FAILED
            ) {
                $this->scheduleRetry($run);

                return;
            }

            /*
             * Configuration or persistence errors may
             * occur before the callback attempt is saved.
             */

            throw $e;
        }

        $run->refresh();

        if ($run->isCallbackDelivered()) {
            Log::info(
                'Market resolution callback delivered',
                [
                    'market_resolution_run_id' => $run->id,
                    'remote_market_id' => $run->remote_market_id,
                    'callback_attempts' => $run->callback_attempts,
                    'http_status' => $run->callback_http_status,
                ]
            );

            return;
        }

        if (
            $run->callback_status
            === MarketResolutionRun::CALLBACK_FAILED
        ) {
            $this->scheduleRetry($run);
        }
    }

    private function scheduleRetry(
        MarketResolutionRun $run
    ): void {
        if ($run->isCallbackDelivered()) {
            return;
        }

        if (
            $run->callback_attempts
            >= $this->maxAttempts()
        ) {
            Log::error(
                'Market resolution callback attempts exhausted',
                [
                    'market_resolution_run_id' => $run->id,
                    'remote_market_id' => $run->remote_market_id,
                    'callback_attempts' => $run->callback_attempts,
                ]
            );

            return;
        }

        self::dispatch($run->id)
            ->delay(
                $run->callback_next_attempt_at
                ?? now()->addSeconds(60)
            );
    }

    private function maxAttempts(): int
    {
        return max(
            1,
            (int) config(
                'services.wrangle.resolution_callback_max_attempts',
                10
            )
        );
    }

    public function failed(?Throwable $exception): void
    {
        Log::error(
            'SendMarketResolutionResult job failed',
            [
                'market_resolution_run_id' =>
                    $this->marketResolutionRunId,

                'message' => $exception?->getMessage(),
            ]
        );

        /*
         * The resolution result remains in the database.
         *
         * The recovery scheduler will resume delivery
         * when the callback becomes eligible again.
         */
    }
}
