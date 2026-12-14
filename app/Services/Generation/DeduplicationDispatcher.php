<?php

namespace App\Services\Generation;

use App\Jobs\PollEventDeduplicationBatch;
use App\Models\EventExtractionBatch;
use App\Services\AI\GeminiBackgroundCheckpointService;
use App\Services\Events\EventDeduplicationService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class DeduplicationDispatcher
{
    public function dispatchDue(): void
    {
        $lock = Cache::lock('deduplication:dispatch', 120);
        if (!$lock->get()) return;
        try {
            $jobs = DB::connection(config('queue.connections.database.connection'))
                ->table(config('queue.connections.database.table', 'jobs'));
            // Include delayed and reserved rows: a running job releases itself.
            if ($jobs->whereIn('queue', ['event-deduplication', 'event-deduplication-polling'])->exists()) return;
            $owner = EventExtractionBatch::query()->deduplicationRunning()->oldest('id')->first();
            $owner ??= EventExtractionBatch::query()->readyForDeduplication()
                ->whereHas('discoveryRun.generationRun', fn ($q) => $q->whereIn('status', ['pending', 'running']))
                ->oldest('id')->first();
            if (!$owner) return;
            $request = app(EventDeduplicationService::class)->findBackgroundRequest($owner, (int) $owner->deduplication_next_index);
            if ($request && !$request->isTerminal()) {
                $files = app(GeminiBackgroundCheckpointService::class);
                if (in_array($request->status, ['submitting', 'uncertain'], true)) {
                    if (!$files->hasSubmission($request->request_key) && !($request->status === 'submitting' && $request->updated_at->lt(now()->subMinutes(5)))) return;
                } elseif ($request->status === 'running') {
                    if (!$files->hasResponse($request->request_key) && (!$request->next_check_at || $request->next_check_at->isFuture())) return;
                } elseif ($request->next_check_at && $request->next_check_at->isFuture()) return;
            }
            PollEventDeduplicationBatch::dispatch($owner->id)->onConnection('database');
        } finally {
            $lock->release();
        }
    }
}
