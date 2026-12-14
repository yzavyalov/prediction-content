<?php

namespace App\Services\Discovery;

use App\Jobs\ProcessSourceAnalysis;
use App\Models\DiscoveryRun;
use App\Models\DiscoverySourceAnalysis;
use App\Models\SourceDiscoveryStrategy;
use Illuminate\Support\Carbon;

class AdaptiveCrawlerService
{
    private const TYPE_PRIORITIES = [
        'chronological_listing' => 100,
        'news_sitemap' => 90,
        'sitemap' => 85,
        'rss' => 80,
        'atom' => 80,
        'date_archive' => 75,
        'category_listing' => 60,
        'pagination' => 50,
        'search_listing' => 40,
    ];

    public function strategies(
        DiscoveryRun $run,
        bool $includePending
    ): array {
        $statuses = [
            SourceDiscoveryStrategy::STATUS_ACTIVE,
            SourceDiscoveryStrategy::STATUS_PENDING,
        ];

        if ($includePending) {
            $statuses[] = SourceDiscoveryStrategy::STATUS_PENDING;
            $statuses[] = SourceDiscoveryStrategy::STATUS_FAILED;
        }

        return SourceDiscoveryStrategy::query()
            ->where('source_id', $run->source_id)
            ->whereIn('status', $statuses)
            ->whereIn(
                'type',
                array_keys(self::TYPE_PRIORITIES)
            )
            ->get()
            ->filter(fn (SourceDiscoveryStrategy $strategy): bool =>
                $includePending
                ? ($strategy->status !== SourceDiscoveryStrategy::STATUS_FAILED || $this->verificationRank($strategy, $run) >= 3)
                : ($strategy->status === SourceDiscoveryStrategy::STATUS_ACTIVE
                    || ($strategy->status === SourceDiscoveryStrategy::STATUS_PENDING
                        && in_array($strategy->verification_results['result'] ?? null, ['partial', 'verified'], true)))
            )
            ->sort(function (
                SourceDiscoveryStrategy $first,
                SourceDiscoveryStrategy $second
            ) use ($run): int {
                $rank = $this->verificationRank($second, $run) <=> $this->verificationRank($first, $run);
                if ($rank !== 0) return $rank;
                return $this->compareStrategies(
                    $first,
                    $second
                );
            })
            ->unique(fn ($strategy) => $strategy->type . '|' . (
                in_array($strategy->verification_results['result'] ?? null, ['partial', 'verified'], true)
                    ? ($strategy->verification_results['entry_point']['final_url'] ?? $strategy->url)
                    : $strategy->url
            ))
            ->values()
            ->toArray();
    }

    private function verificationRank(SourceDiscoveryStrategy $strategy, DiscoveryRun $run): int
    {
        $v = $strategy->verification_results ?? [];
        if ((int) ($v['discovery_run_id'] ?? 0) !== (int) $run->id) return 2;
        if (!in_array($v['result'] ?? null, ['partial', 'verified'], true)) {
            return ($v['result'] ?? null) === 'failed' ? 0 : 1;
        }
        return match ($v['coverage']['assessment'] ?? 'unknown') {
            'potentially_full' => 5,
            'unknown' => 4,
            default => 3,
        };
    }

    private function compareStrategies(
        SourceDiscoveryStrategy $first,
        SourceDiscoveryStrategy $second
    ): int {
        $firstActive =
            $first->status ===
            SourceDiscoveryStrategy::STATUS_ACTIVE;

        $secondActive =
            $second->status ===
            SourceDiscoveryStrategy::STATUS_ACTIVE;

        /*
         * Previously verified strategies have priority
         * over newly discovered candidates.
         */
        if ($firstActive !== $secondActive) {
            return $secondActive <=> $firstActive;
        }

        if ($first->priority !== $second->priority) {
            return $second->priority <=> $first->priority;
        }

        $firstReliability =
            $this->reliability($first);

        $secondReliability =
            $this->reliability($second);

        if (
            $firstReliability !==
            $secondReliability
        ) {
            return $secondReliability
                <=> $firstReliability;
        }

        if (
            $first->success_count !==
            $second->success_count
        ) {
            return $second->success_count
                <=> $first->success_count;
        }

        return $first->id <=> $second->id;
    }

    private function reliability(
        SourceDiscoveryStrategy $strategy
    ): float {
        $successes = max(
            0,
            (int) $strategy->success_count
        );

        $failures = max(
            0,
            (int) $strategy->failure_count
        );

        /*
         * Smoothed success ratio prevents a strategy
         * with a single successful attempt from always
         * outranking an established reliable strategy.
         */
        return ($successes + 1)
            / ($successes + $failures + 2);
    }

    public function needsAnalysis(
        DiscoveryRun $run
    ): bool {
        return (int) $run->accepted_count === 0;
    }

    public function analysis(
        DiscoveryRun $run
    ): DiscoverySourceAnalysis {
        $analysis =
            DiscoverySourceAnalysis::firstOrCreate(
                [
                    'discovery_run_id' => $run->id,
                ],
                [
                    'diagnostics' =>
                        $run->crawl_diagnostics,
                ]
            );

        if ($analysis->wasRecentlyCreated) {
            ProcessSourceAnalysis::dispatch(
                $analysis->id
            )->afterCommit();
        }

        return $analysis;
    }
}
