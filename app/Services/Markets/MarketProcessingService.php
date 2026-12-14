<?php

namespace App\Services\Markets;

use App\Models\GeminiBackgroundRequest;
use App\Models\GenerationRun;
use App\Models\MarketGenerationRun;
use App\Services\AI\GeminiBackgroundCoordinator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class MarketProcessingService
{
    private const STAGE_URL_CONTEXT = 'url_context';

    private const STAGE_GOOGLE_SEARCH = 'google_search';

    private const LOCK_SECONDS = 300;

    public function __construct(
        private readonly MarketGenerationService $generation,
        private readonly MarketPersistenceService $persistence,
        private readonly GeminiBackgroundCoordinator $coordinator,
    ) {
    }

    public function process(
        MarketGenerationRun $run
    ): MarketGenerationRun {
        $lock = Cache::lock(
            'market-generation-processing:' . $run->id,
            self::LOCK_SECONDS
        );

        if (!$lock->get()) {
            return $run->refresh();
        }

        try {
            return $this->processLocked($run->id);
        } catch (Throwable $e) {
            Log::error('Market generation processing error', [
                'market_generation_run_id' => $run->id,
                'exception' => get_class($e),
            ]);

            throw $e;
        } finally {
            $lock->release();
        }
    }

    private function processLocked(
        int $runId
    ): MarketGenerationRun {
        $run = MarketGenerationRun::query()
            ->findOrFail($runId);

        if (!in_array($run->status, [
            'pending',
            'running',
        ], true)) {
            return $run;
        }

        $firstRequest = $this->findRequest(
            $run,
            self::STAGE_URL_CONTEXT
        );

        $searchRequest = $this->findRequest(
            $run,
            self::STAGE_GOOGLE_SEARCH
        );

        /*
         * Never submit a new request for a legacy interaction
         * that has not been registered in the coordinator.
         */
        if (
            $firstRequest === null
            && $searchRequest === null
            && (
                filled($run->gemini_interaction_id)
                || in_array($run->gemini_stage, [
                    'starting',
                    'search_starting',
                    'url_context',
                    'google_search',
                ], true)
            )
        ) {
            Log::warning(
                'Legacy market generation requires reconciliation',
                [
                    'market_generation_run_id' => $run->id,
                ]
            );

            return $run;
        }

        if ($run->status === 'pending') {
            $run = $this->claim($run);

            if ($run->status !== 'running') {
                return $run;
            }
        }

        /*
         * Resume the fallback stage first if it already exists.
         */
        if ($searchRequest !== null) {
            return $this->processSearchRequest(
                $run,
                $searchRequest
            );
        }

        if ($firstRequest === null) {
            if (!$this->canSubmit($run->id)) {
                return $run->refresh();
            }

            $input = $this->generation
                ->prepareBackgroundInput(
                    event: $run->event,
                    generatedAt: $run->gemini_started_at
                        ->toImmutable(),
                );

            if ($input === null) {
                return $this->saveResult($run, [
                    'markets' => [],
                    'usage' => [],
                ]);
            }

            $firstRequest = $this->registerRequest(
                $run,
                self::STAGE_URL_CONTEXT,
                $input
            );
        }

        return $this->processFirstRequest(
            $run,
            $firstRequest
        );
    }

    private function claim(
        MarketGenerationRun $run
    ): MarketGenerationRun {
        return DB::transaction(function () use ($run) {
            $locked = MarketGenerationRun::query()
                ->lockForUpdate()
                ->findOrFail($run->id);

            if ($locked->status !== 'pending') {
                return $locked;
            }

            $locked->update([
                'status' => 'running',
                'started_at' => $locked->started_at ?? now(),
                'finished_at' => null,
                'error_message' => null,
                'gemini_stage' => 'preparing',
                'gemini_started_at' =>
                    $locked->gemini_started_at ?? now(),
            ]);

            return $locked->refresh();
        }, 3);
    }

    private function processFirstRequest(
        MarketGenerationRun $run,
        GeminiBackgroundRequest $request
    ): MarketGenerationRun {
        $request = $this->advanceRequest(
            $run,
            $request
        );

        $this->syncRequestState($run, $request);

        if (
            $request->status
            === GeminiBackgroundRequest::STATUS_FAILED
        ) {
            return $this->failRun($run, $request);
        }

        if (
            $request->status
            === GeminiBackgroundRequest::STATUS_CANCELLED
        ) {
            return $this->cancelRun($run);
        }

        if (
            $request->status
            !== GeminiBackgroundRequest::STATUS_COMPLETED
        ) {
            return $run->refresh();
        }

        $input = $this->coordinator->getInput(
            $request->id
        );

        $response = $this->getCompletedResponse(
            $request
        );

        $result = $this->generation
            ->handlePreparedFirstResponse(
                event: $run->event,
                response: $response,
                input: $input,
            );

        if (!($result['needs_search'] ?? false)) {
            return $this->saveResult(
                $run,
                $result['result']
            );
        }

        /*
         * The first response remains available in its checkpoint.
         * Do not repeat the URL Context interaction.
         */
        if (!$this->canSubmit($run->id)) {
            return $this->cancelRun($run);
        }

        $searchRequest = $this->findRequest(
            $run,
            self::STAGE_GOOGLE_SEARCH
        );

        if ($searchRequest === null) {
            $searchInput = $result['search_input'] ?? null;

            if (!is_array($searchInput)) {
                throw new RuntimeException(
                    'Missing prepared Google Search input.'
                );
            }

            $searchRequest = $this->registerRequest(
                $run,
                self::STAGE_GOOGLE_SEARCH,
                $searchInput
            );
        }

        /*
         * Submit the fallback during the next processing cycle.
         * This keeps each worker execution bounded.
         */
        $this->syncRequestState(
            $run,
            $searchRequest
        );

        return $run->refresh();
    }

    private function processSearchRequest(
        MarketGenerationRun $run,
        GeminiBackgroundRequest $request
    ): MarketGenerationRun {
        $request = $this->advanceRequest(
            $run,
            $request
        );

        $this->syncRequestState($run, $request);

        if (
            $request->status
            === GeminiBackgroundRequest::STATUS_FAILED
        ) {
            return $this->failRun($run, $request);
        }

        if (
            $request->status
            === GeminiBackgroundRequest::STATUS_CANCELLED
        ) {
            return $this->cancelRun($run);
        }

        if (
            $request->status
            !== GeminiBackgroundRequest::STATUS_COMPLETED
        ) {
            return $run->refresh();
        }

        $input = $this->coordinator->getInput(
            $request->id
        );

        $response = $this->getCompletedResponse(
            $request
        );

        $result = $this->generation
            ->handlePreparedSearchResponse(
                event: $run->event,
                response: $response,
                input: $input,
            );

        return $this->saveResult($run, $result);
    }

    private function advanceRequest(
        MarketGenerationRun $run,
        GeminiBackgroundRequest $request
    ): GeminiBackgroundRequest {
        return match ($request->status) {
            GeminiBackgroundRequest::STATUS_PENDING,
            GeminiBackgroundRequest::STATUS_RESERVED =>
            $this->coordinator->submit(
                requestId: $request->id,
                canSubmit: fn (): bool =>
                $this->canSubmit(
                    $run->id,
                    true
                ),
            ),

            GeminiBackgroundRequest::STATUS_SUBMITTING,
            GeminiBackgroundRequest::STATUS_UNCERTAIN =>
            $this->coordinator->recover(
                $request->id
            ),

            GeminiBackgroundRequest::STATUS_RUNNING =>
            $this->coordinator->poll(
                $request->id
            ),

            default => $request,
        };
    }

    private function findRequest(
        MarketGenerationRun $run,
        string $stage
    ): ?GeminiBackgroundRequest {
        $key = $this->coordinator->makeRequestKey(
            requestType: GeminiBackgroundRequest::TYPE_GENERATION,
            ownerId: $run->id,
            stage: $stage,
        );

        return GeminiBackgroundRequest::query()
            ->where('request_key', $key)
            ->first();
    }

    private function registerRequest(
        MarketGenerationRun $run,
        string $stage,
        array $input
    ): GeminiBackgroundRequest {
        $existing = $this->findRequest(
            $run,
            $stage
        );

        if ($existing !== null) {
            return $existing;
        }

        return $this->coordinator->register(
            requestType: GeminiBackgroundRequest::TYPE_GENERATION,
            ownerId: $run->id,
            stage: $stage,
            model: $input['model'],
            prompt: $input['prompt'],
            googleSearch: $input['google_search'],
            urlContext: $input['url_context'],
            context: $input['context'],
        );
    }

    private function canSubmit(
        int $runId,
        bool $lockForUpdate = false
    ): bool {
        $query = MarketGenerationRun::query();

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        $run = $query->findOrFail($runId);

        if ($run->status !== 'running') {
            return false;
        }

        $generationIds = DB::table(
            'generation_run_market_generation_run'
        )
            ->where('market_generation_run_id', $run->id)
            ->pluck('generation_run_id')
            ->all();

        if ($run->generation_run_id !== null) {
            $generationIds[] = $run->generation_run_id;
        }

        $generationIds = array_values(
            array_unique($generationIds)
        );

        /*
         * A standalone market generation has no parent run.
         */
        if ($generationIds === []) {
            return true;
        }

        $parentsQuery = GenerationRun::query()
            ->whereIn('id', $generationIds)
            ->orderBy('id');

        if ($lockForUpdate) {
            $parentsQuery->lockForUpdate();
        }

        $parents = $parentsQuery->get();

        return $parents->contains(
            fn (GenerationRun $parent): bool =>
            in_array($parent->status, [
                'pending',
                'running',
            ], true)
        );
    }

    private function getCompletedResponse(
        GeminiBackgroundRequest $request
    ): array {
        $response = $this->coordinator->getResult(
            $request->id
        );

        if ($response === null) {
            throw new RuntimeException(
                'Completed Gemini response is unavailable.'
            );
        }

        return $response;
    }

    private function syncRequestState(
        MarketGenerationRun $run,
        GeminiBackgroundRequest $request
    ): void {
        MarketGenerationRun::query()
            ->whereKey($run->id)
            ->where('status', 'running')
            ->update([
                'gemini_stage' => $request->stage,
                'gemini_interaction_id' =>
                    $request->interaction_id,
                'gemini_last_checked_at' =>
                    $request->last_checked_at,
                'error_message' =>
                    $request->error_message,
            ]);
    }

    private function saveResult(
        MarketGenerationRun $run,
        array $result
    ): MarketGenerationRun {
        return DB::transaction(function () use (
            $run,
            $result
        ) {
            $locked = MarketGenerationRun::query()
                ->lockForUpdate()
                ->findOrFail($run->id);

            if ($locked->status !== 'running') {
                return $locked;
            }

            if (
                !isset($result['markets'])
                || !is_array($result['markets'])
            ) {
                throw new RuntimeException(
                    'Invalid market generation result.'
                );
            }

            $persistenceResult = $this->persistence
                ->persist(
                    $locked->event,
                    $result['markets'],
                    $locked->generation_run_id
                );

            $usage = $result['usage'] ?? [];

            $locked->update([
                'status' => 'completed',
                'markets_count' =>
                    $persistenceResult['created_count'],
                'input_tokens' => max(
                    0,
                    (int) ($usage['total_input_tokens'] ?? 0)
                ),
                'output_tokens' => max(
                    0,
                    (int) ($usage['total_output_tokens'] ?? 0)
                ),
                'finished_at' => now(),
                'error_message' => null,
                'gemini_stage' => 'completed',
            ]);

            return $locked->refresh();
        }, 3);
    }

    private function failRun(
        MarketGenerationRun $run,
        GeminiBackgroundRequest $request
    ): MarketGenerationRun {
        return DB::transaction(function () use (
            $run,
            $request
        ) {
            $locked = MarketGenerationRun::query()
                ->lockForUpdate()
                ->findOrFail($run->id);

            if ($locked->status !== 'running') {
                return $locked;
            }

            $usage = $this->getRecordedUsage($locked);

            $locked->update([
                'status' => 'failed',
                'gemini_stage' => 'failed',
                'finished_at' => now(),
                'input_tokens' => $usage['input_tokens'],
                'output_tokens' => $usage['output_tokens'],
                'error_message' =>
                    $request->error_message
                    ?? 'Gemini background request failed.',
            ]);

            return $locked->refresh();
        }, 3);
    }

    private function cancelRun(
        MarketGenerationRun $run
    ): MarketGenerationRun {
        return DB::transaction(function () use ($run) {
            $locked = MarketGenerationRun::query()
                ->lockForUpdate()
                ->findOrFail($run->id);

            if ($locked->status !== 'running') {
                return $locked;
            }

            $usage = $this->getRecordedUsage($locked);

            $locked->update([
                'status' => 'cancelled',
                'gemini_stage' => 'cancelled',
                'finished_at' => now(),
                'input_tokens' => $usage['input_tokens'],
                'output_tokens' => $usage['output_tokens'],
                'error_message' => null,
            ]);

            return $locked->refresh();
        }, 3);
    }

    private function getRecordedUsage(
        MarketGenerationRun $run
    ): array {
        $requests = $run->geminiBackgroundRequests()
            ->get();

        return [
            'input_tokens' => (int) $requests
                ->sum('input_tokens'),
            'output_tokens' => (int) $requests
                ->sum('output_tokens'),
        ];
    }
}
