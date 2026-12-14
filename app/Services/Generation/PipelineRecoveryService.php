<?php

namespace App\Services\Generation;

use App\Jobs\{ExecuteDiscoveryRun, PollEventExtractionBatch, PollEventDeduplicationBatch, PollGeminiMarketGeneration, CheckMarketResolution};
use App\Models\{GenerationRun, DiscoveryRun, EventExtractionBatch, MarketGenerationRun, MarketResolutionRun, GeminiBackgroundRequest};
use App\Services\AI\{GeminiConcurrencyService, GeminiBackgroundCheckpointService};
use Illuminate\Support\Facades\{DB, Log, Cache};
use Throwable;

class PipelineRecoveryService
{
    public function recover(): void
    {
        app(GeminiConcurrencyService::class)->releaseExpiredReservations();
        GenerationRun::query()->where('status', 'stopping')->eachById(fn ($run) => $this->attempt(fn () => app(GenerationStopService::class)->advance($run->id)));
        DiscoveryRun::query()->whereHas('generationRun', fn ($q) => $q->whereIn('status', ['pending', 'running']))->eachById(function ($run) {
            $this->attempt(function () use ($run) {
                if ($run->status === 'running') {
                    $lock = Cache::lock('discovery:execution:' . $run->id, 1860);
                    if ($lock->get()) {
                        try { DiscoveryRun::query()->whereKey($run->id)->where('status', 'running')->update(['status' => 'pending']); }
                        finally { $lock->release(); }
                    }
                }
                if ($run->refresh()->status === 'pending') {
                    $this->enqueue(ExecuteDiscoveryRun::class, 'discoveryRunId', $run->id);
                }
                app(DiscoveryPipelineService::class)->advance($run->id);
            });
        });
        if (\Illuminate\Support\Facades\Schema::hasTable('discovery_source_analyses')) {
            \App\Models\DiscoverySourceAnalysis::query()->whereIn('status', ['pending', 'running'])->eachById(function ($analysis) {
                $this->attempt(function () use ($analysis) {
                    // The service selects Google Search first, then URL Context.
                    // Terminal URL Context must be replayed to register the next stage.
                    $request = app(\App\Services\Discovery\SourceAnalysisService::class)->findRequest($analysis->id);
                    if ($this->due($request)) {
                        $this->enqueue(\App\Jobs\PollSourceAnalysis::class, 'sourceAnalysisId', $analysis->id,
                            [\App\Jobs\ProcessSourceAnalysis::class]);
                    }
                });
            });
        }
        EventExtractionBatch::query()->active()->eachById(function ($batch) {
            $this->attempt(function () use ($batch) {
                $request = $batch->geminiBackgroundRequests()->latest('id')->first();
                if ($this->due($request)) $this->enqueue(PollEventExtractionBatch::class, 'eventExtractionBatchId', $batch->id, [\App\Jobs\ProcessEventExtractionBatch::class]);
            });
        });
        $this->attempt(fn () => app(DeduplicationDispatcher::class)->dispatchDue());
        MarketGenerationRun::query()->whereIn('status', ['pending','running'])->eachById(function ($run) {
            $this->attempt(function () use ($run) {
                if ($this->due($run->geminiBackgroundRequests()->latest('id')->first())) $this->enqueue(PollGeminiMarketGeneration::class, 'marketGenerationRunId', $run->id, [\App\Jobs\ProcessEventMarkets::class]);
            });
        });
        GenerationRun::query()->whereIn('status', ['running', 'stopping'])->eachById(function ($run) {
            $this->attempt(fn () => app(GenerationRunService::class)->syncProgress($run));
        });
        MarketResolutionRun::query()->active()->eachById(function ($run) {
            $this->attempt(function () use ($run) {
                $request = GeminiBackgroundRequest::query()->where('request_type', GeminiBackgroundRequest::TYPE_RESOLUTION)->where('owner_id', $run->id)->latest('id')->first();
                if ($this->due($request)) $this->enqueue(CheckMarketResolution::class, 'marketResolutionRunId', $run->id, [\App\Jobs\ProcessMarketResolution::class]);
            });
        });
    }

    private function due(?GeminiBackgroundRequest $request): bool
    {
        if (!$request || $request->isTerminal()) return true;
        $files = app(GeminiBackgroundCheckpointService::class);
        if (in_array($request->status, ['submitting','uncertain'], true)) return $files->hasSubmission($request->request_key) || ($request->status === 'submitting' && $request->updated_at->lt(now()->subMinutes(5)));
        if ($request->status === 'running') return $files->hasResponse($request->request_key) || ($request->next_check_at && $request->next_check_at->lte(now()));
        return !$request->next_check_at || $request->next_check_at->lte(now());
    }

    private function enqueue(string $class, string $property, int $id, array $equivalentClasses = []): void
    {
        $classes = array_merge([$class], $equivalentClasses);
        $needle = 's:' . strlen($property) . ':"' . $property . '";i:' . $id . ';';
        foreach (DB::connection(config('queue.connections.database.connection'))->table(config('queue.connections.database.table', 'jobs'))->select('id','payload')->lazyById(200) as $job) {
            $data = json_decode($job->payload, true)['data'] ?? [];
            if (in_array($data['commandName'] ?? null, $classes, true) && str_contains((string) ($data['command'] ?? ''), $needle)) return;
        }
        $class::dispatch($id);
    }

    private function attempt(callable $callback): void
    {
        try { $callback(); } catch (Throwable $e) { Log::error('Pipeline recovery failed', ['exception' => $e::class]); }
    }
}
