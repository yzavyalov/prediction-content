<?php

namespace App\Jobs;

use App\Models\MarketResolutionRun;
use App\Services\Resolution\MarketResolutionService;
use App\Services\Resolution\MarketResolutionPersistenceService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class ProcessMarketResolution implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    private const LOCK_SECONDS = 300;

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
                $persistence
            );
        } finally {
            $lock->release();
        }
    }

    private function process(
        MarketResolutionService $resolution,
        MarketResolutionPersistenceService $persistence,
    ): void {
        $run = MarketResolutionRun::findOrFail(
            $this->marketResolutionRunId
        );

        if (!$run->isActive()) {
            return;
        }

        /*
         * Never automatically resubmit a legacy
         * Gemini interaction that is missing
         * from the new background request registry.
         */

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

        /*
         * All further processing is handled by
         * CheckMarketResolution, including terminal
         * Gemini responses that still need business
         * validation and persistence.
         */

        $delay = now();

        if (
            !$request->isTerminal()
            && $request->next_check_at !== null
            && $request->next_check_at->isFuture()
        ) {
            $delay = $request->next_check_at;
        }

        CheckMarketResolution::dispatch($run->id)
            ->onQueue('resolution-polling')
            ->delay($delay);

        Log::info(
            'Market resolution background processing initialized',
            [
                'market_resolution_run_id' => $run->id,
                'remote_market_id' => $run->remote_market_id,
                'gemini_background_request_id' => $request->id,
                'gemini_interaction_id' => $request->interaction_id,
                'gemini_request_status' => $request->status,
                'resolution_status' => $run->status,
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

                'exception_type' => $exception !== null
                    ? get_class($exception)
                    : null,
            ]
        );

        /*
         * Do not reset the resolution to pending.
         *
         * The background request registry and
         * checkpoints must be inspected before
         * any further submission attempt.
         */
    }
}
