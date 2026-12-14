<?php

namespace App\Services\Generation;

use App\Jobs\ProcessEventExtractionBatch;
use App\Jobs\ProcessEventMarkets;
use App\Models\DiscoveryRun;
use App\Models\Event;
use App\Models\GenerationRun;
use App\Services\Events\EventExtractionBatchService;
use App\Services\Markets\MarketGenerationRunService;
use Illuminate\Support\Facades\DB;

class DiscoveryPipelineService
{
    public function __construct(
        private readonly EventExtractionBatchService $batches,
        private readonly MarketGenerationRunService $markets,
    ) {}

    public function advance(int $id): void
    {
        $run = DiscoveryRun::findOrFail($id);
        if (!$run->generation_run_id || !GenerationRun::query()->whereKey($run->generation_run_id)
            ->whereIn('status', ['pending', 'running'])->exists()) {
            return;
        }
        if ($run->events_status === 'completed' && !$run->extractionBatches()->exists()) {
            // Legacy completed extraction: reuse saved events, never replay articles.
            foreach ($run->events()->lazyById(100, 'events.id', 'id') as $event) {
                $this->scheduleMarket($run, $event);
            }
            $run->update(['markets_dispatched_at' => now()]);
        } else {
            if (!$this->batches->hasActiveBatches($id)) {
                $batch = $this->batches->createNextBatch($id);
                if ($batch) {
                    ProcessEventExtractionBatch::dispatch($batch->id)->afterCommit();
                }
            }
            $this->refreshDiscovery($id);
        }
        app(GenerationRunService::class)->syncProgress($run->generationRun);
    }

    // Called inside the event/cursor transaction: the durable market run and
    // its generation link commit together with the event.
    public function scheduleMarket(DiscoveryRun $run, Event $event): void
    {
        if (!in_array($event->event_type, ['future', 'ongoing'], true)) {
            return;
        }
        if ($event->event_type === 'future' && (
            ($event->event_at && $event->event_at->isPast()) ||
            (!$event->event_at && $event->event_date && $event->event_date->format('Y-m-d') < now('UTC')->format('Y-m-d'))
        )) {
            return;
        }
        DB::transaction(function () use ($run, $event) {
            $generation = GenerationRun::query()->lockForUpdate()->find($run->generation_run_id);
            if (!$generation || !in_array($generation->status, ['pending', 'running'], true)) {
                return;
            }
            $market = $this->markets->create($event, $generation->id);
            if ($market->status === 'pending') {
                ProcessEventMarkets::dispatch($market->id)->afterCommit();
            }
        }, 3);
    }

    private function refreshDiscovery(int $id): void
    {
        DB::transaction(function () use ($id) {
            $run = DiscoveryRun::query()->lockForUpdate()->findOrFail($id);
            // Reuse canonical events from articles excluded from extraction.
            // Assigned batches retain their original processing lifecycle.
            $reused = Event::query()->whereIn('events.id', function ($query) use ($id) {
                $query->select('esa.event_id')
                    ->from('event_source_article as esa')
                    ->join('discovery_run_articles as dra', 'dra.source_article_id', '=', 'esa.source_article_id')
                    ->where('dra.discovery_run_id', $id)
                    ->whereNull('dra.event_extraction_batch_id');
            })->whereNotExists(function ($query) use ($id) {
                $query->selectRaw('1')->from('discovery_run_event as dre')
                    ->where('dre.discovery_run_id', $id)
                    ->whereColumn('dre.event_id', 'events.id');
            })->get();

            foreach ($reused as $event) {
                $run->events()->syncWithoutDetaching([$event->id]);
                $this->scheduleMarket($run, $event);
            }

            $batches = $run->extractionBatches()->get();
            $finished = in_array($run->status, ['completed', 'failed'], true)
                && !$this->batches->hasUnassignedArticles($id)
                && !$batches->contains(fn ($b) => $b->isActive() || $b->isDeduplicationActive());
            $failed = $batches->contains(fn ($b) => $b->isFailed() || $b->isCancelled()
                || $b->isDeduplicationFailed() || $b->isDeduplicationCancelled());
            $run->update([
                'events_status' => $finished ? ($failed ? 'failed' : 'completed') : 'running',
                'events_started_at' => $run->events_started_at ?? now(),
                'events_finished_at' => $finished ? ($run->events_finished_at ?? now()) : null,
                'events_count' => $batches->sum('deduplication_new_count'),
                'events_existing_count' => max(0, $run->events()->count() - $batches->sum('deduplication_new_count')),
                'events_input_tokens' => $batches->sum('input_tokens') + $batches->sum('deduplication_input_tokens'),
                'events_output_tokens' => $batches->sum('output_tokens') + $batches->sum('deduplication_output_tokens'),
                'events_error_message' => $failed ? 'One or more event batches failed or were cancelled.' : null,
                'markets_dispatched_at' => $finished ? ($run->markets_dispatched_at ?? now()) : null,
            ]);
        }, 3);
    }
}
