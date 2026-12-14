<?php

namespace App\Services\Generation;

use App\Jobs\PollSourceAnalysis;
use App\Models\DiscoverySourceAnalysis;
use App\Models\GenerationRun;
use App\Services\AI\GeminiBackgroundCoordinator;
use App\Services\Events\EventDeduplicationService;
use Illuminate\Support\Facades\Cache;

class GenerationStopService
{
    public function stop(int $id): void
    {
        GenerationRun::query()
            ->whereKey($id)
            ->whereIn('status', ['pending', 'running'])
            ->update([
                'status' => 'stopping',
            ]);
    }

    public function advance(int $id): void
    {
        $run = GenerationRun::findOrFail($id);

        if ($run->status !== 'stopping') {
            return;
        }

        $busy = false;

        foreach ($run->discoveryRuns as $discovery) {
            $this->locked(
                'discovery:execution:' . $discovery->id,
                1860,
                $busy,
                function () use ($discovery): void {
                    $discovery->refresh();

                    if (in_array(
                        $discovery->status,
                        ['pending', 'running'],
                        true
                    )) {
                        $discovery->update([
                            'status' => 'cancelled',
                            'finished_at' => now(),
                        ]);
                    }
                }
            );

            /*
             * Existing source analyses must be reconciled
             * even when Adaptive Discovery is disabled.
             */
            $analysis = DiscoverySourceAnalysis::query()
                ->where(
                    'discovery_run_id',
                    $discovery->id
                )
                ->first();

            if (
                $analysis
                && in_array(
                    $analysis->status,
                    ['pending', 'running'],
                    true
                )
            ) {
                $busy = true;

                PollSourceAnalysis::dispatch(
                    $analysis->id
                );
            }

            foreach ($discovery->extractionBatches as $batch) {
                $this->locked(
                    'event-extraction-processing:' . $batch->id,
                    300,
                    $busy,
                    function () use ($batch, &$busy): void {
                        $batch->refresh();

                        if (!$batch->isActive()) {
                            return;
                        }

                        if (!$this->cancelUnsent(
                            $batch->geminiBackgroundRequests()->get(),
                            true
                        )) {
                            $busy = true;

                            return;
                        }

                        $batch->update([
                            'status' => 'cancelled',
                            'finished_at' => now(),

                            'deduplication_status' =>
                                'cancelled',

                            'deduplication_finished_at' =>
                                now(),
                        ]);
                    }
                );

                $this->locked(
                    'event-deduplication-global',
                    300,
                    $busy,
                    function () use ($batch, &$busy): void {
                        $batch->refresh();

                        if (
                            !$batch->isCompleted()
                            || !$batch->isDeduplicationActive()
                        ) {
                            return;
                        }

                        $request = app(
                            EventDeduplicationService::class
                        )->findBackgroundRequest(
                            $batch,
                            (int) $batch->deduplication_next_index
                        );

                        if (
                            $request
                            && !$this->cancelUnsent(
                                collect([$request]),
                                true
                            )
                        ) {
                            $busy = true;

                            return;
                        }

                        $batch->update([
                            'deduplication_status' =>
                                'cancelled',

                            'deduplication_finished_at' =>
                                now(),
                        ]);
                    }
                );
            }
        }

        $markets = $run->linkedMarketGenerationRuns
            ->merge($run->marketGenerationRuns)
            ->unique('id');

        foreach ($markets as $market) {
            $this->locked(
                'market-generation-processing:' . $market->id,
                300,
                $busy,
                function () use (
                    $market,
                    &$busy,
                    $id
                ): void {
                    $market->refresh();

                    if (!in_array(
                        $market->status,
                        ['pending', 'running'],
                        true
                    )) {
                        return;
                    }

                    /*
                     * Do not cancel market generation
                     * shared with another active generation.
                     */
                    if (
                        $market->generationRuns()
                            ->where(
                                'generation_runs.id',
                                '!=',
                                $id
                            )
                            ->whereIn(
                                'generation_runs.status',
                                ['pending', 'running']
                            )
                            ->exists()

                        || (
                            $market->generation_run_id !== $id

                            && $market->generationRun()
                                ->whereIn(
                                    'status',
                                    ['pending', 'running']
                                )
                                ->exists()
                        )
                    ) {
                        return;
                    }

                    $requests = $market
                        ->geminiBackgroundRequests()
                        ->get();

                    /*
                     * Legacy interactions must be
                     * reconciled before stopping.
                     */
                    if (
                        $requests->isEmpty()
                        && (
                            filled(
                                $market->gemini_interaction_id
                            )
                            || in_array(
                                $market->gemini_stage,
                                [
                                    'starting',
                                    'search_starting',
                                    'url_context',
                                    'google_search',
                                ],
                                true
                            )
                        )
                    ) {
                        $busy = true;

                        return;
                    }

                    if (!$this->cancelUnsent(
                        $requests,
                        true
                    )) {
                        $busy = true;

                        return;
                    }

                    $market->update([
                        'status' => 'cancelled',
                        'gemini_stage' => 'cancelled',
                        'finished_at' => now(),
                    ]);
                }
            );
        }

        if (!$busy) {
            app(GenerationRunService::class)
                ->syncProgress($run);

            GenerationRun::query()
                ->whereKey($id)
                ->where('status', 'stopping')
                ->update([
                    'status' => 'stopped',
                    'finished_at' => now(),
                ]);
        }
    }

    private function cancelUnsent(
        $requests,
        bool $preserveCompleted
    ): bool {
        foreach ($requests as $request) {
            if (in_array(
                $request->status,
                ['pending', 'reserved'],
                true
            )) {
                app(GeminiBackgroundCoordinator::class)
                    ->cancelPending($request->id);
            }

            $request->refresh();

            if (
                !in_array(
                    $request->status,
                    ['cancelled', 'failed'],
                    true
                )
                && !(
                    !$preserveCompleted
                    && $request->status === 'completed'
                )
            ) {
                return false;
            }
        }

        return true;
    }

    private function locked(
        string $key,
        int $seconds,
        bool &$busy,
        callable $callback
    ): void {
        $lock = Cache::lock(
            $key,
            $seconds
        );

        if (!$lock->get()) {
            $busy = true;

            return;
        }

        try {
            $callback();
        } finally {
            $lock->release();
        }
    }
}
