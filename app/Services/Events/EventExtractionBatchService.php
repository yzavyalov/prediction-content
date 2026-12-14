<?php

namespace App\Services\Events;

use App\Models\DiscoveryRun;
use App\Models\EventExtractionBatch;
use App\Models\GenerationRun;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class EventExtractionBatchService
{
    public function createNextBatch(
        int $discoveryRunId
    ): ?EventExtractionBatch {
        return DB::transaction(function () use (
            $discoveryRunId
        ): ?EventExtractionBatch {
            $run = DiscoveryRun::query()
                ->whereKey($discoveryRunId)
                ->lockForUpdate()
                ->firstOrFail();

            if (!$this->canCreateBatch($run) || $run->extractionBatches()->active()->exists()) {
                return null;
            }

            $batchSize = $this->getBatchSize();

            $discoveryFinished = in_array(
                $run->status,
                ['completed', 'failed'],
                true
            );

            /*
             * Select only articles that have not yet
             * been assigned to an extraction batch.
             */

            $query = $run->sourceArticles()
                ->wherePivotNull(
                    'event_extraction_batch_id'
                )
                ->whereNotExists(static function ($query) {
                    $query->selectRaw('1')
                        ->from('event_source_article')
                        ->whereColumn('event_source_article.source_article_id', 'source_articles.id');
                });

            /*
             * While discovery is still running,
             * process only articles with available content.
             *
             * After discovery finishes, include articles
             * without full content as well.
             */

            if (!$discoveryFinished) {
                $query
                    ->whereNotNull(
                        'source_articles.content'
                    )
                    ->whereRaw(
                        "TRIM(source_articles.content) <> ''"
                    );
            }

            $articleIds = $query
                ->orderBy('source_articles.id')
                ->limit($batchSize)
                ->pluck('source_articles.id')
                ->map(
                    static fn ($id): int => (int) $id
                )
                ->values()
                ->all();

            $articlesCount = count($articleIds);

            if ($articlesCount === 0) {
                return null;
            }

            /*
             * Do not create incomplete batches
             * while discovery is still running.
             */

            if (
                !$discoveryFinished
                && $articlesCount < $batchSize
            ) {
                return null;
            }

            $batchNumber = (int) $run
                    ->extractionBatches()
                    ->max('batch_number') + 1;

            $batch = $run->extractionBatches()->create([
                'batch_number' => $batchNumber,

                'status' =>
                    EventExtractionBatch::STATUS_PENDING,

                'articles_count' => $articlesCount,
                'events_count' => 0,

                'input_tokens' => 0,
                'output_tokens' => 0,
                'total_tokens' => 0,

                'error_message' => null,
                'started_at' => null,
                'finished_at' => null,
            ]);

            /*
             * Assign articles atomically.
             *
             * The discovery run lock prevents concurrent
             * batch creation for the same discovery run.
             */

            $assignedCount = DB::table(
                'discovery_run_articles'
            )
                ->where(
                    'discovery_run_id',
                    $run->id
                )
                ->whereIn(
                    'source_article_id',
                    $articleIds
                )
                ->whereNull(
                    'event_extraction_batch_id'
                )
                ->update([
                    'event_extraction_batch_id' =>
                        $batch->id,
                ]);

            if ($assignedCount !== $articlesCount) {
                throw new RuntimeException(
                    'Failed to assign all articles '
                    . 'to the extraction batch.'
                );
            }

            return $batch;

        }, 3);
    }

    public function countUnassignedArticles(
        int $discoveryRunId
    ): int {
        return DB::table('discovery_run_articles')
            ->where(
                'discovery_run_id',
                $discoveryRunId
            )
            ->whereNull(
                'event_extraction_batch_id'
            )
            ->whereNotExists(static function ($query) {
                $query->selectRaw('1')->from('event_source_article')
                    ->whereColumn('event_source_article.source_article_id', 'discovery_run_articles.source_article_id');
            })
            ->count();
    }

    public function hasUnassignedArticles(
        int $discoveryRunId
    ): bool {
        return DB::table('discovery_run_articles')
            ->where(
                'discovery_run_id',
                $discoveryRunId
            )
            ->whereNull(
                'event_extraction_batch_id'
            )
            ->whereNotExists(static function ($query) {
                $query->selectRaw('1')->from('event_source_article')
                    ->whereColumn('event_source_article.source_article_id', 'discovery_run_articles.source_article_id');
            })
            ->exists();
    }

    public function hasActiveBatches(
        int $discoveryRunId
    ): bool {
        return EventExtractionBatch::query()
            ->where(
                'discovery_run_id',
                $discoveryRunId
            )
            ->active()
            ->exists();
    }

    public function getBatchSize(): int
    {
        return max(
            1,
            (int) config(
                'services.gemini.batches.extraction',
                10
            )
        );
    }

    private function canCreateBatch(
        DiscoveryRun $run
    ): bool {
        /*
         * Allow processing available articles
         * during discovery and after its completion.
         */

        if (!in_array(
            $run->status,
            ['running', 'completed', 'failed'],
            true
        )) {
            return false;
        }

        /*
         * Do not automatically reprocess discovery runs
         * completed by the legacy extraction pipeline.
         */

        if ($run->events_status === 'completed') {
            return false;
        }

        /*
         * Extraction belongs to a Generation Run.
         */

        if ($run->generation_run_id === null) {
            return false;
        }

        $generationRun = GenerationRun::query()
            ->whereKey($run->generation_run_id)
            ->lockForUpdate()
            ->first();

        if ($generationRun === null) {
            return false;
        }

        /*
         * Do not create new extraction batches
         * for stopping or terminal generation runs.
         */

        return in_array(
            $generationRun->status,
            ['pending', 'running'],
            true
        );
    }
}
