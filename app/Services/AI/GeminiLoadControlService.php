<?php

namespace App\Services\AI;

use App\Exceptions\GeminiApiException;
use App\Models\GeminiConcurrencyState;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class GeminiLoadControlService
{
    public function recordApiError(
        GeminiApiException $exception
    ): void {
        DB::transaction(function () use ($exception) {
            $state = $this->lockState();

            $state->consecutive_errors++;
            $state->consecutive_successes = 0;
            $state->last_http_status = $exception->getHttpStatus();
            $state->last_error_at = now();

            if ($exception->isBillingError()) {
                if (
                    $state->pause_reason
                    !== GeminiConcurrencyState::PAUSE_REASON_MANUAL
                ) {
                    $state->is_paused = true;
                    $state->paused_until = null;
                    $state->pause_reason =
                        GeminiConcurrencyState::PAUSE_REASON_BILLING;
                }
            } elseif ($exception->isRateLimitError()) {
                $this->applyTemporaryPause(
                    $state,
                    GeminiConcurrencyState::PAUSE_REASON_RATE_LIMIT,
                    $this->resolvePauseSeconds($exception)
                );
            } elseif ($exception->isOverloadError()) {
                $this->reduceLimit($state);

                $this->applyTemporaryPause(
                    $state,
                    GeminiConcurrencyState::PAUSE_REASON_OVERLOAD,
                    $this->resolvePauseSeconds($exception)
                );
            }

            $state->save();
        }, 3);
    }

    public function recordNetworkError(): void
    {
        DB::transaction(function () {
            $state = $this->lockState();

            $state->consecutive_errors++;
            $state->consecutive_successes = 0;
            $state->last_http_status = null;
            $state->last_error_at = now();

            $state->save();
        }, 3);
    }

    public function recordSuccess(): void
    {
        DB::transaction(function () {
            $state = $this->lockState();

            $state->consecutive_errors = 0;
            $state->last_success_at = now();

            if ($state->isPaused()) {
                $state->consecutive_successes = 0;
                $state->save();

                return;
            }

            if ($state->hasExpiredPause()) {
                $state->is_paused = false;
                $state->paused_until = null;
                $state->pause_reason = null;
            }

            $configuredLimit = $this->getConfiguredLimit();
            $effectiveLimit = $state->getEffectiveLimit();

            if ($effectiveLimit >= $configuredLimit) {
                $state->effective_limit = $configuredLimit;
                $state->consecutive_successes = 0;
                $state->save();

                return;
            }

            $successThreshold = $this->getRecoverySuccessThreshold();

            $state->consecutive_successes = min(
                $successThreshold,
                $state->consecutive_successes + 1
            );

            if (
                $state->consecutive_successes >= $successThreshold
                && $this->canRecoverLimit($state)
            ) {
                $state->effective_limit = min(
                    $configuredLimit,
                    $effectiveLimit + 1
                );

                $state->consecutive_successes = 0;
                $state->last_limit_changed_at = now();
            }

            $state->save();
        }, 3);
    }

    public function pauseManually(): void
    {
        DB::transaction(function () {
            $state = $this->lockState();

            $state->update([
                'is_paused' => true,
                'paused_until' => null,
                'pause_reason' =>
                    GeminiConcurrencyState::PAUSE_REASON_MANUAL,
                'consecutive_successes' => 0,
            ]);
        }, 3);
    }

    public function resume(): void
    {
        DB::transaction(function () {
            $state = $this->lockState();

            $state->update([
                'is_paused' => false,
                'paused_until' => null,
                'pause_reason' => null,
                'consecutive_errors' => 0,
                'consecutive_successes' => 0,
            ]);
        }, 3);
    }

    public function resetLimit(): void
    {
        DB::transaction(function () {
            $state = $this->lockState();

            $state->update([
                'effective_limit' => $this->getConfiguredLimit(),
                'consecutive_successes' => 0,
                'last_limit_changed_at' => now(),
            ]);
        }, 3);
    }

    public function getPauseSeconds(): int
    {
        return max(
            1,
            (int) config(
                'services.gemini.load_control.pause_seconds',
                60
            )
        );
    }

    public function getRecoverySuccessThreshold(): int
    {
        return max(
            1,
            (int) config(
                'services.gemini.load_control.recovery_success_threshold',
                10
            )
        );
    }

    public function getRecoveryIntervalSeconds(): int
    {
        return max(
            1,
            (int) config(
                'services.gemini.load_control.recovery_interval_seconds',
                60
            )
        );
    }

    private function reduceLimit(
        GeminiConcurrencyState $state
    ): void {
        $currentLimit = $state->getEffectiveLimit();

        $newLimit = max(
            1,
            (int) floor($currentLimit / 2)
        );

        if ($newLimit >= $currentLimit) {
            return;
        }

        $state->effective_limit = $newLimit;
        $state->last_limit_changed_at = now();
        $state->consecutive_successes = 0;
    }

    private function applyTemporaryPause(
        GeminiConcurrencyState $state,
        string $reason,
        int $seconds
    ): void {
        // Never replace an indefinite pause
        // with a temporary one.
        if (
            $state->is_paused
            && $state->paused_until === null
        ) {
            return;
        }

        $pausedUntil = now()->addSeconds(
            max(1, $seconds)
        );

        // Never shorten an existing pause.
        if (
            $state->isPaused()
            && $state->paused_until !== null
            && $state->paused_until->greaterThan($pausedUntil)
        ) {
            return;
        }

        $state->is_paused = true;
        $state->paused_until = $pausedUntil;
        $state->pause_reason = $reason;
    }

    private function resolvePauseSeconds(
        GeminiApiException $exception
    ): int {
        return max(
            $this->getPauseSeconds(),
            $exception->getRetryAfter() ?? 0
        );
    }

    private function canRecoverLimit(
        GeminiConcurrencyState $state
    ): bool {
        if ($state->last_limit_changed_at === null) {
            return true;
        }

        return !$state->last_limit_changed_at
            ->copy()
            ->addSeconds(
                $this->getRecoveryIntervalSeconds()
            )
            ->isFuture();
    }

    private function getConfiguredLimit(): int
    {
        return max(
            1,
            (int) config(
                'services.gemini.concurrency.total',
                10
            )
        );
    }

    private function lockState(): GeminiConcurrencyState
    {
        $state = GeminiConcurrencyState::query()
            ->lockForUpdate()
            ->find(GeminiConcurrencyState::STATE_ID);

        if ($state === null) {
            throw new RuntimeException(
                'Gemini concurrency state is not initialized.'
            );
        }

        return $state;
    }
}
