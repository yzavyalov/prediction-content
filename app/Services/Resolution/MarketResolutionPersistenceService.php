<?php

namespace App\Services\Resolution;

use App\Models\GeminiBackgroundRequest;
use App\Models\MarketResolutionRun;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class MarketResolutionPersistenceService
{
    public function claim(
        MarketResolutionRun $run
    ): bool {
        $claimed = MarketResolutionRun::query()
            ->whereKey($run->id)
            ->where(
                'status',
                MarketResolutionRun::STATUS_PENDING
            )
            ->whereNull('gemini_interaction_id')
            ->update([
                'status' => MarketResolutionRun::STATUS_PROCESSING,

                'attempts' => DB::raw('attempts + 1'),

                'gemini_stage' => 'preparing',
                'gemini_started_at' => now(),

                'started_at' => $run->started_at ?? now(),
                'finished_at' => null,
                'error_message' => null,
            ]);

        return $claimed === 1;
    }

    public function syncBackgroundRequest(
        MarketResolutionRun $run,
        GeminiBackgroundRequest $request,
    ): MarketResolutionRun {
        return DB::transaction(function () use ($run, $request) {
            $locked = MarketResolutionRun::query()
                ->lockForUpdate()
                ->findOrFail($run->id);

            if ($locked->isFinished()) {
                return $locked;
            }

            if (
                $request->request_type !== GeminiBackgroundRequest::TYPE_RESOLUTION
                || (int) $request->owner_id !== (int) $locked->id
            ) {
                throw new RuntimeException('Invalid resolution background request.');
            }

            if ($locked->status === MarketResolutionRun::STATUS_PENDING) {
                throw new RuntimeException('Resolution must be claimed before synchronization.');
            }

            if ($locked->gemini_interaction_id !== null
                && $locked->gemini_interaction_id !== $request->interaction_id) {
                throw new RuntimeException('Resolution interaction ID mismatch.');
            }

            $data = [
                'gemini_stage' => $request->status,
                'gemini_last_checked_at' => $request->last_checked_at,
                'next_check_at' => $request->next_check_at,
                'error_message' => $request->error_message,
                'input_tokens' => $request->input_tokens,
                'output_tokens' => $request->output_tokens,
            ];

            if ($request->hasInteraction()) {
                $data['status'] = MarketResolutionRun::STATUS_WAITING;
                $data['gemini_interaction_id'] = $request->interaction_id;
                $data['gemini_started_at'] = $request->submitted_at
                    ?? $locked->gemini_started_at;
            }

            $locked->update($data);

            return $locked->refresh();
        }, 3);
    }

    public function saveResult(
        MarketResolutionRun $run,
        array $result,
        array $geminiResponse,
        array $usage = [],
    ): MarketResolutionRun {
        return DB::transaction(function () use (
            $run,
            $result,
            $geminiResponse,
            $usage
        ) {
            $locked = MarketResolutionRun::query()
                ->lockForUpdate()
                ->findOrFail($run->id);

            if (
                $locked->status
                !== MarketResolutionRun::STATUS_WAITING
            ) {
                return $locked;
            }

            $status = $result['status'] ?? null;

            if (!in_array($status, [
                MarketResolutionRun::STATUS_RESOLVED,
                MarketResolutionRun::STATUS_UNRESOLVED,
                MarketResolutionRun::STATUS_NO_MATCHING_OUTCOME,
            ], true)) {
                throw new RuntimeException(
                    'Cannot persist an invalid resolution status.'
                );
            }

            if (!array_key_exists(
                'winning_outcome_id',
                $result
            )) {
                throw new RuntimeException(
                    'Winning outcome ID field is missing.'
                );
            }

            $winningOutcomeId = $result['winning_outcome_id'];

            if ($status === MarketResolutionRun::STATUS_RESOLVED) {
                if (
                    !is_int($winningOutcomeId)
                    || $winningOutcomeId <= 0
                    || !$locked->hasOutcome($winningOutcomeId)
                ) {
                    throw new RuntimeException(
                        'Cannot persist an invalid winning outcome.'
                    );
                }
            } elseif ($winningOutcomeId !== null) {
                throw new RuntimeException(
                    'Only resolved markets may have a winning outcome.'
                );
            }

            $sources = $result['sources'] ?? null;

            if (
                !is_array($sources)
                || !array_is_list($sources)
                || count($sources) > 2
            ) {
                throw new RuntimeException(
                    'Cannot persist invalid resolution sources.'
                );
            }

            foreach ($sources as $source) {
                if (
                    !is_string($source)
                    || trim($source) === ''
                ) {
                    throw new RuntimeException(
                        'Resolution sources must contain URL strings.'
                    );
                }
            }

            $requiresSources = in_array($status, [
                MarketResolutionRun::STATUS_RESOLVED,
                MarketResolutionRun::STATUS_NO_MATCHING_OUTCOME,
            ], true);

            if ($requiresSources && $sources === []) {
                throw new RuntimeException(
                    'Confirmed resolution requires at least one source.'
                );
            }

            $locked->update([
                'status' => $status,

                'winning_outcome_id' => $winningOutcomeId,
                'sources' => $sources,

                'gemini_stage' => 'completed',
                'gemini_response' => $geminiResponse,
                'gemini_last_checked_at' => now(),

                'input_tokens' => max(
                    0,
                    (int) ($usage['input_tokens'] ?? 0)
                ),

                'output_tokens' => max(
                    0,
                    (int) ($usage['output_tokens'] ?? 0)
                ),

                'next_check_at' => null,
                'finished_at' => now(),
                'error_message' => null,

                'callback_status' =>
                    MarketResolutionRun::CALLBACK_PENDING,

                'callback_next_attempt_at' => now(),
            ]);

            return $locked->refresh();
        });
    }

    public function markFailed(
        MarketResolutionRun $run,
        string $message,
        ?array $geminiResponse = null,
    ): MarketResolutionRun {
        return DB::transaction(function () use (
            $run,
            $message,
            $geminiResponse
        ) {
            $locked = MarketResolutionRun::query()
                ->lockForUpdate()
                ->findOrFail($run->id);

            if ($locked->isFinished()) {
                return $locked;
            }

            $data = [
                'status' => MarketResolutionRun::STATUS_FAILED,
                'gemini_stage' => 'failed',

                'winning_outcome_id' => null,
                'sources' => [],

                'error_message' => $message,

                'next_check_at' => null,
                'finished_at' => now(),

                'callback_status' =>
                    MarketResolutionRun::CALLBACK_PENDING,

                'callback_next_attempt_at' => now(),
            ];

            if ($geminiResponse !== null) {
                $data['gemini_response'] = $geminiResponse;

                $data['input_tokens'] = max(
                    0,
                    (int) (
                        $geminiResponse['usage']['total_input_tokens']
                        ?? 0
                    )
                );

                $data['output_tokens'] = max(
                    0,
                    (int) (
                        $geminiResponse['usage']['total_output_tokens']
                        ?? 0
                    )
                );
            }

            $locked->update($data);

            return $locked->refresh();
        });
    }

}
