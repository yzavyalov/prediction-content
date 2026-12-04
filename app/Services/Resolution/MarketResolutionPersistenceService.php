<?php

namespace App\Services\Resolution;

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

                'gemini_stage' => 'starting',
                'gemini_started_at' => now(),

                'started_at' => $run->started_at ?? now(),
                'finished_at' => null,
                'error_message' => null,
            ]);

        return $claimed === 1;
    }

    public function markWaiting(
        MarketResolutionRun $run,
        array $response,
        int $pollInterval = 60,
    ): MarketResolutionRun {
        $interactionId = $response['id'] ?? null;

        if (
            !is_string($interactionId)
            || !preg_match(
                '/^[A-Za-z0-9_-]+$/',
                $interactionId
            )
        ) {
            throw new RuntimeException(
                'Invalid Gemini interaction ID.'
            );
        }

        return DB::transaction(function () use (
            $run,
            $response,
            $interactionId,
            $pollInterval
        ) {
            $locked = MarketResolutionRun::query()
                ->lockForUpdate()
                ->findOrFail($run->id);

            if (
                $locked->status
                !== MarketResolutionRun::STATUS_PROCESSING
            ) {
                return $locked;
            }

            $locked->update([
                'status' => MarketResolutionRun::STATUS_WAITING,

                'gemini_interaction_id' => $interactionId,
                'gemini_stage' => 'google_search',

                'gemini_response' => $response,
                'gemini_last_checked_at' => null,

                'next_check_at' => now()->addSeconds(
                    $pollInterval
                ),

                'error_message' => null,
            ]);

            return $locked->refresh();
        });
    }

    public function scheduleNextPoll(
        MarketResolutionRun $run,
        int $pollInterval = 60,
    ): void {
        MarketResolutionRun::query()
            ->whereKey($run->id)
            ->where(
                'status',
                MarketResolutionRun::STATUS_WAITING
            )
            ->update([
                'gemini_last_checked_at' => now(),

                'next_check_at' => now()->addSeconds(
                    $pollInterval
                ),

                'error_message' => null,
            ]);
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

    public function markSubmissionUncertain(
        MarketResolutionRun $run,
        string $message,
    ): void {
        MarketResolutionRun::query()
            ->whereKey($run->id)
            ->where(
                'status',
                MarketResolutionRun::STATUS_PROCESSING
            )
            ->whereNull('gemini_interaction_id')
            ->update([
                'gemini_stage' => 'submission_uncertain',
                'error_message' => $message,
                'next_check_at' => null,
            ]);
    }

    public function savePollingError(
        MarketResolutionRun $run,
        string $message,
        int $retryAfter = 60,
    ): void {
        MarketResolutionRun::query()
            ->whereKey($run->id)
            ->where(
                'status',
                MarketResolutionRun::STATUS_WAITING
            )
            ->update([
                'error_message' => $message,

                'gemini_last_checked_at' => now(),

                'next_check_at' => now()->addSeconds(
                    $retryAfter
                ),
            ]);
    }
}
