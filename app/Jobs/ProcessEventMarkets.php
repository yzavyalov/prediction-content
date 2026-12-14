<?php

namespace App\Jobs;

use App\Models\MarketGenerationRun;
use App\Services\Generation\GenerationRunService;
use App\Services\Markets\MarketProcessingService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ProcessEventMarkets implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public int $uniqueFor = 300;

    public function __construct(
        public readonly int $marketGenerationRunId
    ) {
        $this->onQueue('market-generation');
    }

    public function uniqueId(): string
    {
        return 'market-generation-run:'
            . $this->marketGenerationRunId;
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

            if (in_array($run->status, [
                'pending',
                'running',
            ], true)) {
                PollGeminiMarketGeneration::dispatch(
                    $run->id
                )
                    ->onQueue('market-generation-polling')
                    ->delay(
                        now()->addSeconds(
                            max(
                                1,
                                (int) config(
                                    'services.gemini.background.poll_interval',
                                    60
                                )
                            )
                        )
                    );
            }

            $generationRuns = $run->generationRuns()
                ->get();

            if ($run->generation_run_id !== null) {
                $generationRuns = $generationRuns
                    ->merge(
                        $run->generationRun()
                            ->get()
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
}
