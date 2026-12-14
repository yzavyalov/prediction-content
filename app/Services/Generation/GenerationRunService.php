<?php

namespace App\Services\Generation;

use App\Models\GenerationProfile;
use App\Models\GenerationRun;
use App\Services\Discovery\DiscoveryRunService;
use App\Jobs\ExecuteDiscoveryRun;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class GenerationRunService
{
    public function __construct(
        private readonly GenerationSourceSelector $sourceSelector,
        private readonly DiscoveryRunService $discoveryRunService,
    ) {
    }

    public function preview(GenerationProfile $profile): array
    {
        $sources = $this->sourceSelector->select($profile);

        return [
            'sources_count' => $sources->count(),
            'discovery_runs_count' => $sources->count(),
            'sources' => $sources,
            'source_settings' => $this->buildSourceSettings($sources),
        ];
    }

    public function create(GenerationProfile $profile): GenerationRun
    {
        $sources = $this->sourceSelector->select($profile);

        if ($sources->isEmpty()) {
            throw new InvalidArgumentException(
                'No eligible active sources found.'
            );
        }

        $sourceSettings = $this->buildSourceSettings($sources);
        $windowTo = now();
        $windowFrom = $windowTo->copy()->subMinutes(
            $profile->freshness_minutes
        );

        return DB::transaction(function () use (
            $profile,
            $sources,
            $sourceSettings,
            $windowFrom,
            $windowTo
        ) {
            $generationRun = GenerationRun::create([
                'generation_profile_id' => $profile->id,
                'source_settings' => $sourceSettings,
                'status' => 'pending',
                'sources_count' => $sources->count(),
                'discovery_runs_count' => $sources->count(),
            ]);

            foreach ($sources as $source) {
                $this->discoveryRunService->create(
                    profile: $profile,
                    source: $source,
                    from: $windowFrom,
                    to: $windowTo,
                    generationRunId: $generationRun->id,
                );
            }

            return $generationRun->refresh();
        });
    }

    public function dispatch(GenerationRun $generationRun): int
    {
        return DB::transaction(function () use ($generationRun) {
            $run = GenerationRun::query()
                ->lockForUpdate()
                ->findOrFail($generationRun->id);

            if ($run->status !== 'pending') {
                throw new InvalidArgumentException(
                    'Only pending generation runs can be dispatched.'
                );
            }

            $discoveryRuns = $run->discoveryRuns()
                ->where('status', 'pending')
                ->get();

            if ($discoveryRuns->isEmpty()) {
                throw new InvalidArgumentException(
                    'No pending Discovery Runs found.'
                );
            }

            $run->update([
                'status' => 'running',
                'started_at' => now(),
            ]);

            foreach ($discoveryRuns as $discoveryRun) {
                ExecuteDiscoveryRun::dispatch(
                    $discoveryRun->id
                )->afterCommit();
            }

            return $discoveryRuns->count();
        });
    }

    public function syncProgress(GenerationRun $generationRun): GenerationRun
    {
        return DB::transaction(function () use ($generationRun) {
            $run = GenerationRun::query()->lockForUpdate()->findOrFail($generationRun->id);
            if (!in_array($run->status, ['pending', 'running', 'stopping', 'stopped'], true)) {
                return $run;
            }
            $discoveries = $run->discoveryRuns()->get();
            $markets = $run->linkedMarketGenerationRuns()->get()->merge($run->marketGenerationRuns()->get())->unique('id');
            $owned = $markets->filter(fn ($m) => (int) $m->generation_run_id === (int) $run->id);
            $finished = $discoveries->isNotEmpty() && $discoveries->every(fn ($d) =>
                    in_array($d->status, ['completed', 'failed'], true)
                    && in_array($d->events_status, ['completed', 'failed'], true)
                    && $d->markets_dispatched_at !== null)
                && $markets->every(fn ($m) => in_array($m->status, ['completed', 'failed', 'cancelled'], true));
            $failed = $discoveries->contains(fn ($d) => $d->status === 'failed' || $d->events_status === 'failed')
                || $markets->contains(fn ($m) => in_array($m->status, ['failed', 'cancelled'], true));
            $success = $discoveries->contains(fn ($d) => $d->status === 'completed' && ($d->events_status === 'completed' || $d->events_count > 0 || $d->events_existing_count > 0))
                || $markets->contains(fn ($m) => $m->status === 'completed');
            $batches = \App\Models\EventExtractionBatch::query()->whereIn('discovery_run_id', $discoveries->pluck('id'))->get();
            $legacy = $discoveries->whereNotIn('id', $batches->pluck('discovery_run_id')->unique());
            $analyses = \Illuminate\Support\Facades\Schema::hasTable('discovery_source_analyses')
                ? \App\Models\DiscoverySourceAnalysis::query()->whereIn('discovery_run_id', $discoveries->pluck('id'))->get()
                : collect();
            $usage = \App\Models\GeminiBackgroundRequest::query()->where(function ($q) use ($batches, $owned, $analyses) {
                $q->where(function ($q) use ($batches) {
                    $q->whereIn('request_type', ['extraction', 'deduplication'])->whereIn('owner_id', $batches->pluck('id'));
                })->orWhere(function ($q) use ($owned) {
                    $q->where('request_type', 'generation')->whereIn('owner_id', $owned->pluck('id'));
                })->orWhere(function ($q) use ($analyses) {
                    $q->where('request_type', 'discovery')->whereIn('owner_id', $analyses->pluck('id'));
                });
            })->get();
            $legacyMarkets = $owned->whereNotIn('id', $usage->where('request_type', 'generation')->pluck('owner_id'));
            $analysisRunIds = $analyses->whereIn('id', $usage->where('request_type', 'discovery')->pluck('owner_id'))->pluck('discovery_run_id');
            $legacyDiscovery = $discoveries->whereNotIn('id', $analysisRunIds);
            $finished = $finished && !$analyses->contains(fn ($a) => in_array($a->status, ['pending', 'running'], true))
                && !$usage->contains(fn ($r) => $r->request_type === 'discovery' && !$r->isTerminal());
            $input = $legacyDiscovery->sum('input_tokens') + $legacy->sum('events_input_tokens') + $legacyMarkets->sum('input_tokens') + $usage->sum('input_tokens');
            $output = $legacyDiscovery->sum('output_tokens') + $legacy->sum('events_output_tokens') + $legacyMarkets->sum('output_tokens') + $usage->sum('output_tokens');
            $total = $input + $output + $legacyDiscovery->sum(fn ($d) => max(0, $d->total_tokens - $d->input_tokens - $d->output_tokens)) + $usage->sum(fn ($r) => max(0, $r->total_tokens - $r->input_tokens - $r->output_tokens));
            $attributes = [
                'discovery_runs_count' => $discoveries->count(),
                'completed_discovery_runs_count' => $discoveries->where('status', 'completed')->count(),
                'failed_discovery_runs_count' => $discoveries->where('status', 'failed')->count(),
                'articles_count' => $discoveries->sum('accepted_count'),
                'events_count' => $legacy->sum('events_count') + $batches->sum('deduplication_new_count'),
                'markets_count' => $run->markets()->count(),
                'google_search_count' => $discoveries->sum('google_search_count'),
                'input_tokens' => $input,
                'output_tokens' => $output,
                'total_tokens' => $total,
            ];
            if ($run->status === 'running' && $finished) {
                $attributes['status'] = !$failed ? 'completed' : ($success ? 'partially_completed' : 'failed');
                $attributes['finished_at'] = now();
            }
            $run->update($attributes);
            return $run->refresh();
        }, 3);
    }

    private function buildSourceSettings(Collection $sources): array
    {
        $settings = $sources->map(function ($source): array {
            $categories = $source->categories;
            $groups = $source->countryGroups;
            $countries = $source->countries
                ->concat($groups->flatMap(fn ($group) => $group->countries))
                ->unique('id')
                ->values();

            return [
                'source_id' => $source->id,
                'language' => $source->language->code,
                'category_ids' => $categories->pluck('id')->sort()->values()->all(),
                'country_ids' => $countries->pluck('id')->sort()->values()->all(),
                'country_group_ids' => $groups->pluck('id')->sort()->values()->all(),
                'categories' => $categories->map(fn ($category) => [
                    'id' => $category->id,
                    'name' => $category->name,
                ])->values()->all(),
                'countries' => $countries->map(fn ($country) => [
                    'id' => $country->id,
                    'name' => $country->name,
                ])->values()->all(),
                'country_groups' => $groups->map(fn ($group) => [
                    'id' => $group->id,
                    'name' => $group->name,
                    'country_ids' => $group->countries->pluck('id')->sort()->values()->all(),
                ])->values()->all(),
            ];
        })->values();

        return [
            'sources' => $settings->all(),
            'category_ids' => $settings->pluck('category_ids')->flatten()->unique()->sort()->values()->all(),
            'country_ids' => $settings->pluck('country_ids')->flatten()->unique()->sort()->values()->all(),
            'country_group_ids' => $settings->pluck('country_group_ids')->flatten()->unique()->sort()->values()->all(),
        ];
    }
}
