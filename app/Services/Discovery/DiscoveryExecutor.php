<?php

namespace App\Services\Discovery;

use App\Jobs\ExecuteDiscoveryRun;
use App\Jobs\ProcessDiscoveryEvents;
use App\Models\DiscoveryRun;
use App\Models\SourceArticle;
use App\Services\Generation\GenerationRunService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use App\Models\SourceDiscoveryStrategy;
use InvalidArgumentException;
use Throwable;

class DiscoveryExecutor
{
    public function __construct(
        private readonly DiscoveryRunService $runService,
        private readonly SourceDiscoveryService $sourceDiscovery,
        private readonly GenerationRunService $generationRunService,
    ) {
    }

    public function execute(
        DiscoveryRun $run,
        string $discoveryMode = 'full',
        bool $extractEvents = true,
        bool $generateMarkets = true,
    ): DiscoveryRun {
        if (!in_array($discoveryMode, ['full', 'existing'], true)) {
            throw new InvalidArgumentException(
                'Invalid discovery mode.'
            );
        }

        if ($generateMarkets && !$extractEvents) {
            throw new InvalidArgumentException(
                'Market generation requires event extraction.'
            );
        }

        // Protect the automatic Generation Run workflow.
        if (
            $run->generation_run_id !== null
            && (
                $discoveryMode !== 'full'
                || !$extractEvents
                || !$generateMarkets
            )
        ) {
            throw new InvalidArgumentException(
                'Automatic Generation Runs require the full workflow.'
            );
        }

        $run = $this->runService->markRunning($run);

        try {
            // Reuse previously stored articles.
            $reusedCount = $this->reuseStoredArticles($run);
            if ($extractEvents) {
                app(\App\Services\Generation\DiscoveryPipelineService::class)->advance($run->id);
            }

            Log::info('Discovery started or resumed', [
                'discovery_run_id' => $run->id,
                'source_id' => $run->source_id,
                'window_from' => $run->window_from->toDateTimeString(),
                'window_to' => $run->window_to->toDateTimeString(),
                'reused_articles' => $reusedCount,
                'discovery_mode' => $discoveryMode,
                'extract_events' => $extractEvents,
                'generate_markets' => $generateMarkets,
            ]);

            $usage = [];

            // Crawl websites only in full discovery mode.
            if ($discoveryMode === 'full') {
                $adaptive = config('discovery.adaptive_enabled') && $run->generation_run_id !== null;
                $engine = app(AdaptiveCrawlerService::class);
                $stage = $adaptive ? ($run->adaptive_stage ?? 'universal') : 'universal';
                if ($stage === 'analysis') {
                    $analysis = $engine->analysis($run);
                    if (in_array($analysis->status,['pending','running'],true)) return $this->resume($run,$discoveryMode,$extractEvents,$generateMarkets,60);
                    $stage = 'adaptive';
                    $run->update(['adaptive_stage'=>$stage]);
                }
                $strategy = null;
                $identity = $run->id . ':' . $stage;
                $strategies = $adaptive ? $engine->strategies($run, false) : [];
                if ($adaptive && $stage === 'adaptive') {
                    $done = $run->crawl_diagnostics['adaptive_progress']['completed_ids'] ?? [];
                    $analysis = $engine->analysis($run);
                    $ids = $analysis->status === 'completed' ? ($analysis->result['strategy_ids'] ?? []) : [];
                    $strategy = collect($engine->strategies($run, true))
                        ->filter(fn ($item) => in_array($item['id'], $ids, true)
                            && in_array($item['verification_results']['result'] ?? null, ['partial', 'verified'], true))
                        ->first(fn ($item) => !in_array($item['id'], $done, true));
                    $strategies = $strategy ? [$strategy] : [];
                    if ($strategy) {
                        $identity .= ':' . $strategy['id'];
                    }
                }
                $before = $run->sourceArticles()->count();
                $result = $this->sourceDiscovery->discover(
                    source: $run->source,
                    from: $run->window_from,
                    to: $run->window_to,
                    onArticle: function (array $article) use ($run, $extractEvents): bool {
                        $accepted = $this->runService->processArticle($run, $article);
                        if ($accepted && $extractEvents) {
                            app(\App\Services\Generation\DiscoveryPipelineService::class)->advance($run->id);
                        }
                        return $accepted;
                    },
                    strategies: $strategies,
                    crawlIdentity: $identity,
                    universal: $stage === 'universal',
                    shouldContinue: fn()=> !$run->generation_run_id || $run->generationRun()->whereIn('status',['pending','running'])->exists(),
                );

                $raw = $result['raw_response'] ?? [];

                if ($adaptive) {
                    app(DiscoveryDiagnosticsService::class)->record($run, $stage, $raw);
                    if ($strategy) {
                        $data = $run->crawl_diagnostics ?? [];
                        $progress = $data['adaptive_progress'] ?? [];
                        $progress['completed_ids'] ??= [];
                        $progress['strategies'] ??= [];
                        $entry = $progress['strategies'][$strategy['id']] ?? [];
                        $entry['new_articles'] = ($entry['new_articles'] ?? 0)
                            + max(0, $run->sourceArticles()->count() - $before);
                        $entry['last_cycle'] = $raw;
                        $progress['strategies'][$strategy['id']] = $entry;
                        $data['adaptive_progress'] = $progress;
                        $run->update(['crawl_diagnostics' => $data]);
                    }
                }
                // Preserve progress and resume unfinished crawling.
                if (!(bool) ($raw['crawl_complete'] ?? false)) {
                    $run = $this->runService->markPending($run);

                    $nextAttemptAt = (int) (
                        $raw['next_attempt_at'] ?? time()
                    );

                    $job = ExecuteDiscoveryRun::dispatch(
                        discoveryRunId: $run->id,
                        discoveryMode: $discoveryMode,
                        extractEvents: $extractEvents,
                        generateMarkets: $generateMarkets,
                    );

                    if ($nextAttemptAt > time()) {
                        $job->delay(
                            Carbon::createFromTimestamp($nextAttemptAt)
                        );
                    }

                    return $run;
                }

                $usage = $result['usage'] ?? [];
                if ($adaptive) {
                    DB::transaction(function () use ($run, $raw, $strategy): void {
                        $locked = DiscoveryRun::query()->lockForUpdate()->findOrFail($run->id);
                        $data = $locked->crawl_diagnostics ?? [];
                        $progress = $data['adaptive_progress'] ?? [];
                        $done = $progress['completed_ids'] ?? [];
                        $results = $raw['strategy_results'] ?? [];
                        if ($strategy && !array_key_exists($strategy['id'], $results)) {
                            // No conclusive verification: keep the current status.
                            $results[$strategy['id']] = null;
                        }
                        foreach ($results as $id => $valid) {
                            if ($strategy && in_array((int) $id, $done, true)) continue;
                            $record = SourceDiscoveryStrategy::query()
                                ->where('source_id', $run->source_id)->lockForUpdate()->find($id);
                            if (!$record || $record->status === 'disabled') continue;
                            $record->last_checked_at = now();
                            if ($valid === true) {
                                $record->status = 'active';
                                $record->last_success_at = now();
                                $record->last_error = null;
                                $record->success_count++;
                            } elseif ($valid === false) {
                                $record->status = 'failed';
                                $record->last_error = 'Entry point verification failed.';
                                $record->failure_count++;
                            } else {
                                $record->last_error = 'Verification inconclusive.';
                            }
                            if ($strategy) {
                                $record->articles_found_count += (int) ($progress['strategies'][$id]['new_articles'] ?? 0);
                            }
                            $record->save();
                        }
                        if ($strategy) {
                            $done[] = $strategy['id'];
                            $progress['completed_ids'] = array_values(array_unique($done));
                            $progress['strategies'][$strategy['id']]['verified'] = $results[$strategy['id']] ?? null;
                            $data['adaptive_progress'] = $progress;
                            $locked->update(['crawl_diagnostics' => $data]);
                        }
                    }, 3);
                    $run->refresh();
                    if ($stage === 'universal' && $engine->needsAnalysis($run)) {
                        $run->update(['adaptive_stage'=>'analysis']);
                        $engine->analysis($run);
                        return $this->resume($run,$discoveryMode,$extractEvents,$generateMarkets,60);
                    }
                    if ($stage === 'adaptive' && $strategy) {
                        $done = $run->crawl_diagnostics['adaptive_progress']['completed_ids'] ?? [];
                        $remaining = collect($engine->strategies($run, true))
                            ->filter(fn ($item) => in_array($item['id'], $ids ?? [], true) && in_array($item['verification_results']['result'] ?? null, ['partial', 'verified'], true))
                            ->contains(fn ($item) => !in_array($item['id'], $done, true));
                        if ($remaining) {
                            return $this->resume($run, $discoveryMode, $extractEvents, $generateMarkets, 1);
                        }
                    }
                    $usage = ['total_input_tokens'=>$run->input_tokens,'total_output_tokens'=>$run->output_tokens,'total_tokens'=>$run->total_tokens,'google_search_count'=>$run->google_search_count];
                    if ((int) $run->accepted_count === 0) {
                        $run->update(['adaptive_stage' => 'failed']);
                        $run = $this->runService->markFailed($run, 'Source cannot be processed.');
                        if ($extractEvents) {
                            ProcessDiscoveryEvents::dispatch($run->id, $generateMarkets);
                        }
                        if ($run->generation_run_id !== null) {
                            $this->generationRunService->syncProgress($run->generationRun);
                        }
                        return $run;
                    }
                    $run->update(['adaptive_stage'=>'completed']);
                }
            }

            // Complete discovery.
            // In existing mode, crawling is intentionally skipped.
            $run = $this->runService->markCompleted(
                run: $run,
                usage: $usage,
                crawlComplete: true,
            );

            Log::info('Discovery completed', [
                'discovery_run_id' => $run->id,
                'source_id' => $run->source_id,
                'discovery_mode' => $discoveryMode,
                'found_count' => $run->found_count,
                'accepted_count' => $run->accepted_count,
                'rejected_count' => $run->rejected_count,
                'extract_events' => $extractEvents,
                'generate_markets' => $generateMarkets,
            ]);

        } catch (Throwable $e) {
            if ($run->fresh()?->status === 'running') {
                $run = $this->runService->markFailed(
                    $run,
                    $e->getMessage(),
                );
            }

            if ($run->generation_run_id !== null) {
                $this->generationRunService->syncProgress(
                    $run->generationRun,
                );
            }

            if ($extractEvents) {
                ProcessDiscoveryEvents::dispatch($run->id, $generateMarkets);
            }
            throw $e;
        }

        // Synchronize the parent generation progress.
        if ($run->generation_run_id !== null) {
            $this->generationRunService->syncProgress(
                $run->generationRun,
            );
        }

        // Start event extraction only when requested.
        if ($extractEvents) {
            ProcessDiscoveryEvents::dispatch(
                discoveryRunId: $run->id,
                generateMarkets: $generateMarkets,
            );
        }

        return $run;
    }

    private function resume(DiscoveryRun $run,string $mode,bool $extract,bool $markets,int $delay): DiscoveryRun
    {
        $run = $this->runService->markPending($run);
        ExecuteDiscoveryRun::dispatch($run->id,$mode,$extract,$markets)->delay(now()->addSeconds($delay));
        return $run;
    }

    /**
     * Reuse previously stored articles from the same source
     * whose publication dates match the fixed Discovery window.
     *
     * Articles already attached to this run are excluded.
     * Processing in chunks avoids loading all articles into memory.
     */
    private function reuseStoredArticles(DiscoveryRun $run): int
    {
        $reusedCount = 0;

        SourceArticle::query()
            ->where('source_id', $run->source_id)
            ->whereNotNull('published_at')
            ->whereBetween('published_at', [
                $run->window_from,
                $run->window_to,
            ])
            ->whereNotIn(
                'id',
                $run->sourceArticles()
                    ->select('source_articles.id')
                    ->getQuery()
            )
            ->chunkById(
                200,
                function ($articles) use ($run, &$reusedCount): void {
                    foreach ($articles as $article) {
                        $accepted = $this->runService->processArticle(
                            $run,
                            [
                                'url' => $article->url,
                                'title' => $article->title,
                                'published_at' => $article->published_at
                                instanceof \DateTimeInterface
                                    ? $article->published_at->format(DATE_ATOM)
                                    : (string) $article->published_at,
                                'summary' => $article->summary,
                                'content' => $article->content,
                            ],
                        );

                        if ($accepted) {
                            $reusedCount++;
                        }
                    }
                },
            );

        return $reusedCount;
    }
}
