<?php

namespace App\Services\Events;

use App\Models\EventExtractionBatch;
use App\Models\GeminiBackgroundRequest;
use App\Models\GenerationRun;
use App\Services\AI\GeminiBackgroundCheckpointService;
use App\Services\AI\GeminiBackgroundCoordinator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class EventDeduplicationProcessingService
{
    public function __construct(
        private readonly EventDeduplicationService $deduplication,
        private readonly EventIdentityDictionaryService $dictionary,
        private readonly EventPersistenceService $persistence,
        private readonly EventExtractionService $extraction,
        private readonly GeminiBackgroundCheckpointService $checkpoints,
        private readonly GeminiBackgroundCoordinator $coordinator,
    ) {}

    public function process(EventExtractionBatch $batch): EventExtractionBatch
    {
        $lock = Cache::lock('event-deduplication-global', 300);
        if (!$lock->get()) {
            return $batch->refresh();
        }
        try {
            $batch = $this->claim($batch->id);
            if (!$batch->isDeduplicationRunning()) {
                return $batch;
            }
            return $this->processCurrent($batch);
        } finally {
            $lock->release();
        }
    }

    private function claim(int $id): EventExtractionBatch
    {
        return DB::transaction(function () use ($id) {
            $owners = EventExtractionBatch::query()->deduplicationRunning()
                ->orderBy('id')->lockForUpdate()->get();
            if ($owners->count() > 1) {
                throw new RuntimeException('Multiple global deduplication owners.');
            }
            $batch = EventExtractionBatch::query()->lockForUpdate()->findOrFail($id);
            if ($owners->isNotEmpty()) {
                return $batch;
            }
            if ($batch->canStartDeduplication() && $this->canStart($batch, true)) {
                $batch->update([
                    'deduplication_status' => EventExtractionBatch::STATUS_RUNNING,
                    'deduplication_started_at' => $batch->deduplication_started_at ?? now(),
                    'deduplication_finished_at' => null,
                ]);
            }
            return $batch;
        }, 3);
    }

    private function canStart(EventExtractionBatch $batch, bool $lock = false): bool
    {
        $run = $batch->discoveryRun()->first();
        if (!$run || !$run->generation_run_id || !in_array($run->status, ['pending','running','completed','failed'], true)) {
            return false;
        }
        $query = GenerationRun::query()->whereKey($run->generation_run_id);
        $generation = ($lock ? $query->lockForUpdate() : $query)->first();
        return $generation && in_array($generation->status, ['pending','running'], true);
    }

    private function processCurrent(EventExtractionBatch $batch): EventExtractionBatch
    {
        $index = (int) $batch->deduplication_next_index;
        if (!$batch->isCompleted() || $index < 0 || $index >= $batch->events_count
            || $index !== $batch->getDeduplicationProcessedCount()) {
            throw new RuntimeException('Invalid deduplication cursor.');
        }
        $request = $this->deduplication->findBackgroundRequest($batch, $index);
        if (!$this->canStart($batch)) {
            if ($request && in_array($request->status, [GeminiBackgroundRequest::STATUS_PENDING, GeminiBackgroundRequest::STATUS_RESERVED], true)) {
                $this->coordinator->cancelPending($request->id);
                $request->refresh();
            }
            if (!$request || $request->status === GeminiBackgroundRequest::STATUS_CANCELLED) {
                return $this->cancelBatch($batch, $index);
            }
        }
        $extraction = $this->extraction->findBackgroundRequest($batch);
        if (!$extraction || $extraction->status !== GeminiBackgroundRequest::STATUS_COMPLETED) {
            throw new RuntimeException('Completed extraction request missing.');
        }
        $events = $this->checkpoints->loadEvents($extraction->request_key);
        if ($events === null || count($events) !== (int) $batch->events_count) {
            throw new RuntimeException('Extraction events checkpoint missing or inconsistent.');
        }
        $data = $events[$index];
        if (!$request) {
            $request = $this->deduplication->registerBackgroundRequest($batch, $index, $data);
            if (!$request) {
                throw new RuntimeException('Identity request was not registered.');
            }
        }
        $request = $this->deduplication->advanceBackgroundRequest($batch, $index, $request);
        if ($request->status === GeminiBackgroundRequest::STATUS_COMPLETED) {
            // Infrastructure/checkpoint errors propagate; never submit another paid request.
            $decision = $this->deduplication->extractResult($batch, $index, $request);
            return $this->commitDecision($batch, $index, $data, $decision, $request);
        }
        if ($request->status === GeminiBackgroundRequest::STATUS_FAILED) {
            return $this->commitDecision($batch, $index, $data, [
                'decision' => 'uncertain', 'event_id' => null,
                'reason' => $request->error_message ?? 'Gemini request failed.',
            ], $request);
        }
        if ($request->status === GeminiBackgroundRequest::STATUS_CANCELLED) {
            return $this->cancelBatch($batch, $index);
        }
        return $batch->refresh();
    }

    private function commitDecision(EventExtractionBatch $batch, int $index, array $data, array $decision, ?GeminiBackgroundRequest $request): EventExtractionBatch
    {
        return DB::transaction(function () use ($batch, $index, $data, $decision, $request) {
            $locked = EventExtractionBatch::query()->lockForUpdate()->findOrFail($batch->id);
            if (!$locked->isDeduplicationRunning() || (int) $locked->deduplication_next_index !== $index) {
                return $locked;
            }
            // Local decisions must not create new work after stop.
            if (!$request && !$this->canStart($locked, true)) {
                return $this->cancelBatch($locked, $index);
            }
            $failed = $decision['decision'] === 'uncertain';
            if ($failed) {
                $decision = array_replace($decision, [
                    'decision' => 'new', 'event_id' => null,
                    'identity' => array_fill_keys(EventDeduplicationKey::FIELDS, null), 'key' => null,
                ]);
            } else {
                $this->dictionary->record($decision['identity']);
            }
            $created = false;
            $eventId = null;
            {
                $saved = $this->persistence->persist($locked, $data, $decision);
                $created = $saved['created'];
                $eventId = $saved['event']->id;
                app(\App\Services\Generation\DiscoveryPipelineService::class)->scheduleMarket(
                    $locked->discoveryRun()->firstOrFail(), $saved['event']
                );
            }
            DB::table('event_deduplication_audits')->insert([
                'event_extraction_batch_id' => $locked->id,
                'event_index' => $index,
                'event_id' => $eventId,
                'request_key' => $request?->request_key,
                'prompt' => $request ? $this->coordinator->getInput($request->id)['prompt'] : null,
                'identity' => isset($decision['identity']) ? json_encode($decision['identity'], JSON_THROW_ON_ERROR) : null,
                'deduplication_key' => $decision['key'] ?? null,
                'decision' => $failed ? 'fallback' : ($created ? 'new' : 'existing'),
                'created_at' => now(),
            ]);
            $next = $index + 1;
            $failures = (int) $locked->deduplication_failed_count ; 
            $done = $next === (int) $locked->events_count;
            $locked->update([
                'deduplication_next_index' => $next,
                'deduplication_new_count' => (int) $locked->deduplication_new_count + (int) $created,
                'deduplication_duplicate_count' => (int) $locked->deduplication_duplicate_count + (int) !$created,
                'deduplication_failed_count' => $failures,
                'deduplication_input_tokens' => (int) $locked->deduplication_input_tokens + (int) ($request?->input_tokens ?? 0),
                'deduplication_output_tokens' => (int) $locked->deduplication_output_tokens + (int) ($request?->output_tokens ?? 0),
                'deduplication_total_tokens' => (int) $locked->deduplication_total_tokens + (int) ($request?->total_tokens ?? 0),
                'deduplication_error_message' => $failed ? $decision['reason'] : $locked->deduplication_error_message,
                'deduplication_status' => $done ? ($failures > 0 ? EventExtractionBatch::STATUS_FAILED : EventExtractionBatch::STATUS_COMPLETED) : EventExtractionBatch::STATUS_RUNNING,
                'deduplication_finished_at' => $done ? now() : null,
            ]);
            DB::afterCommit(static function () use ($batch, $index, $eventId, $failed) {
                Log::info('Deduplication event processed', ['batch_id' => $batch->id, 'index' => $index, 'event_id' => $eventId, 'failed' => $failed]);
            });
            return $locked->refresh();
        }, 3);
    }

    private function cancelBatch(EventExtractionBatch $batch, int $index): EventExtractionBatch
    {
        return DB::transaction(function () use ($batch, $index) {
            $locked = EventExtractionBatch::query()->lockForUpdate()->findOrFail($batch->id);
            if ($locked->isDeduplicationRunning() && (int) $locked->deduplication_next_index === $index) {
                $locked->update([
                    'deduplication_status' => EventExtractionBatch::STATUS_CANCELLED,
                    'deduplication_finished_at' => now(),
                    'deduplication_error_message' => 'Deduplication stopped before remaining events were processed.',
                ]);
            }
            return $locked;
        }, 3);
    }
}
