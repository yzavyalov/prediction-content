<?php

namespace App\Jobs;

use App\Models\GeminiBackgroundRequest;
use App\Models\MarketGenerationRun;
use App\Services\Generation\GenerationRunService;
use App\Services\Markets\MarketProcessingService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

class PollGeminiMarketGeneration implements ShouldQueue, \Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing
{
    use Queueable;

    public function uniqueId(): string
    {
        return (string) $this->marketGenerationRunId;
    }


    public int $tries = 3;

    public int $timeout = 120;

    public int $backoff = 60;

    public function __construct(
        public readonly int $marketGenerationRunId,
    ) {
        $this->onQueue('market-generation-polling');
    }

    public function middleware(): array
    {
        return [
            (new WithoutOverlapping(
                'gemini-market-poll-'
                . $this->marketGenerationRunId
            ))
                ->dontRelease()
                ->expireAfter(180),
        ];
    }

    public function handle(
        MarketProcessingService $processor,
        GenerationRunService $generationRunService,
    ): void {
        $run = MarketGenerationRun::query()
            ->findOrFail(
                $this->marketGenerationRunId
            );

        if (!in_array($run->status, [
            'pending',
            'running',
        ], true)) {
            return;
        }

        try {
            $processor->process($run);
        } finally {
            $run->refresh();

            $this->syncProgress(
                $run,
                $generationRunService
            );
        }

        if (in_array($run->status, [
            'pending',
            'running',
        ], true)) {
            $this->scheduleNextPoll($run);
        }
    }

    private function scheduleNextPoll(
        MarketGenerationRun $run
    ): void {
        $interval = max(
            1,
            (int) config(
                'services.gemini.background.poll_interval',
                60
            )
        );

        $request = $run->geminiBackgroundRequests()
            ->orderByDesc('id')
            ->first();

        $delay = now()->addSeconds($interval);

        if ($request !== null) {
            /*
             * An uncertain submission must not be repeated.
             * Recovery will be handled separately.
             */
            if (in_array($request->status, [
                GeminiBackgroundRequest::STATUS_SUBMITTING,
                GeminiBackgroundRequest::STATUS_UNCERTAIN,
            ], true)) {
                return;
            }

            /*
             * Polling has been suspended after exhausting
             * the configured network retry limit.
             */
            if (
                $request->status
                === GeminiBackgroundRequest::STATUS_RUNNING
                && $request->next_check_at === null
            ) {
                return;
            }

            /*
             * Respect the next check time calculated
             * by the Gemini coordinator.
             */
            if (
                $request->next_check_at !== null
                && $request->next_check_at->greaterThan($delay)
            ) {
                $delay = $request->next_check_at;
            }
        }

        self::dispatch($run->id)
            ->onQueue('market-generation-polling')
            ->delay($delay);
    }

    private function syncProgress(
        MarketGenerationRun $run,
        GenerationRunService $generationRunService,
    ): void {
        $generationRuns = $run->generationRuns()
            ->get();

        if ($run->generation_run_id !== null) {
            $generationRuns = $generationRuns
                ->merge(
                    $run->generationRun()->get()
                )
                ->unique('id');
        }

        foreach ($generationRuns as $generationRun) {
            $generationRunService->syncProgress(
                $generationRun
            );
        }
    }
}
