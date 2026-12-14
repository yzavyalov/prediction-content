<?php

namespace App\Services\AI;

use App\Exceptions\GeminiApiException;
use App\Models\GeminiBackgroundRequest;
use App\Models\GeminiConcurrencyState;
use Closure;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

class GeminiBackgroundRequestService
{
    public function __construct(
        private readonly GeminiBackgroundCheckpointService $checkpoints,
        private readonly GeminiConcurrencyService $concurrency,
    ) {
    }

    public function markSubmitting(
        int $requestId,
        string $reservationToken,
        ?Closure $canSubmit = null,
    ): bool {
        return DB::transaction(function () use (
            $requestId,
            $reservationToken,
            $canSubmit
        ) {
            $state = $this->lockState();
            $request = $this->lockRequest($requestId);

            if (
                $request->status
                !== GeminiBackgroundRequest::STATUS_RESERVED
                || !$this->matchesReservation(
                    $request,
                    $reservationToken
                )
                || $request->hasInteraction()
            ) {
                return false;
            }

            if (
                $state->isPaused()
                || $request->reserved_at === null
                || $request->reserved_at->copy()
                    ->addSeconds(
                        $this->concurrency->getReservationTimeout()
                    )
                    ->lessThanOrEqualTo(now())
            ) {
                $this->resetReservation($request);

                return false;
            }

            $totalActive = GeminiBackgroundRequest::query()
                ->whereIn(
                    'status',
                    GeminiBackgroundRequest::ACTIVE_STATUSES
                )
                ->count();

            $typeActive = GeminiBackgroundRequest::query()
                ->where('request_type', $request->request_type)
                ->whereIn(
                    'status',
                    GeminiBackgroundRequest::ACTIVE_STATUSES
                )
                ->count();

            if (
                $totalActive > $state->getEffectiveLimit()
                || $typeActive > $this->concurrency->getTypeLimit(
                    $request->request_type
                )
            ) {
                $this->resetReservation($request);

                return false;
            }

            if (!$this->checkpoints->hasInput(
                $request->request_key
            )) {
                throw new RuntimeException(
                    'Gemini request input checkpoint is missing.'
                );
            }

            if ($this->checkpoints->hasSubmission(
                $request->request_key
            )) {
                throw new RuntimeException(
                    'Gemini submission checkpoint already exists.'
                );
            }

            // The guard must lock the relevant owner rows in this transaction.
            // A denied reservation is released, not permanently cancelled.
            if ($canSubmit !== null && !$canSubmit()) {
                $this->resetReservation($request);

                return false;
            }

            $request->update([
                'status' => GeminiBackgroundRequest::STATUS_SUBMITTING,
                'error_message' => null,
            ]);

            return true;
        }, 3);
    }

    public function markRunning(
        int $requestId,
        string $interactionId,
    ): GeminiBackgroundRequest {
        if (
            strlen($interactionId) > 255
            || !preg_match(
                '/\A[A-Za-z0-9_-]+\z/',
                $interactionId
            )
        ) {
            throw new InvalidArgumentException(
                'Invalid Gemini interaction ID.'
            );
        }

        return DB::transaction(function () use (
            $requestId,
            $interactionId
        ) {
            $this->lockState();
            $request = $this->lockRequest($requestId);

            if ($request->hasInteraction()) {
                if ($request->interaction_id !== $interactionId) {
                    throw new RuntimeException(
                        'Gemini interaction ID conflict.'
                    );
                }

                return $request;
            }

            $this->ensureStatus($request, [
                GeminiBackgroundRequest::STATUS_SUBMITTING,
                GeminiBackgroundRequest::STATUS_UNCERTAIN,
            ]);

            $submission = $this->checkpoints->loadSubmission(
                $request->request_key
            );

            if (
                $submission === null
                || ($submission['id'] ?? null) !== $interactionId
            ) {
                throw new RuntimeException(
                    'Gemini submission checkpoint is missing or invalid.'
                );
            }

            $request->update([
                'status' => GeminiBackgroundRequest::STATUS_RUNNING,
                'interaction_id' => $interactionId,
                'reservation_token' => null,
                'submitted_at' => $request->submitted_at ?? now(),
                'network_attempts' => 0,
                'next_check_at' => now()->addSeconds(
                    $this->getPollInterval()
                ),
                'error_message' => null,
            ]);

            return $request->refresh();
        }, 3);
    }

    public function recoverSubmission(
        int $requestId
    ): ?GeminiBackgroundRequest {
        $request = GeminiBackgroundRequest::query()
            ->findOrFail($requestId);

        if ($request->hasInteraction()) {
            return $request;
        }

        if (!in_array($request->status, [
            GeminiBackgroundRequest::STATUS_SUBMITTING,
            GeminiBackgroundRequest::STATUS_UNCERTAIN,
        ], true)) {
            return null;
        }

        $submission = $this->checkpoints->loadSubmission(
            $request->request_key
        );

        if ($submission === null) {
            return null;
        }

        return $this->markRunning(
            $requestId,
            $submission['id']
        );
    }

    public function returnRejectedToPending(
        int $requestId,
        string $reservationToken,
        GeminiApiException $exception,
    ): GeminiBackgroundRequest {
        if (!in_array(
            $exception->getHttpStatus(),
            [402, 429],
            true
        )) {
            throw new InvalidArgumentException(
                'Gemini rejection is not eligible for automatic resubmission.'
            );
        }

        return DB::transaction(function () use (
            $requestId,
            $reservationToken,
            $exception
        ) {
            $this->lockState();
            $request = $this->lockRequest($requestId);

            $this->ensureStatus($request, [
                GeminiBackgroundRequest::STATUS_SUBMITTING,
            ]);

            if (!$this->matchesReservation(
                $request,
                $reservationToken
            )) {
                throw new RuntimeException(
                    'Gemini reservation token mismatch.'
                );
            }

            if (
                $request->hasInteraction()
                || $this->checkpoints->hasSubmission(
                    $request->request_key
                )
            ) {
                throw new RuntimeException(
                    'Cannot retry an accepted Gemini request.'
                );
            }

            $delay = max(
                $this->getPollInterval(),
                $exception->getRetryAfter() ?? 0
            );

            $request->update([
                'status' => GeminiBackgroundRequest::STATUS_PENDING,
                'reservation_token' => null,
                'reserved_at' => null,
                'submitted_at' => null,
                'network_attempts' => 0,
                'next_check_at' => now()->addSeconds($delay),
                'error_message' => $exception->getMessage(),
            ]);

            return $request->refresh();
        }, 3);
    }

    public function markChecked(
        int $requestId
    ): GeminiBackgroundRequest {
        return DB::transaction(function () use ($requestId) {
            $this->lockState();
            $request = $this->lockRequest($requestId);

            $this->ensureStatus($request, [
                GeminiBackgroundRequest::STATUS_RUNNING,
            ]);

            $request->update([
                'last_checked_at' => now(),
                'next_check_at' => now()->addSeconds(
                    $this->getPollInterval()
                ),
                'network_attempts' => 0,
                'error_message' => null,
            ]);

            return $request->refresh();
        }, 3);
    }

    public function recordNetworkError(
        int $requestId,
        string $message,
    ): GeminiBackgroundRequest {
        return DB::transaction(function () use (
            $requestId,
            $message
        ) {
            $this->lockState();
            $request = $this->lockRequest($requestId);

            $this->ensureStatus($request, [
                GeminiBackgroundRequest::STATUS_RUNNING,
            ]);

            $attempts = $request->network_attempts + 1;

            $request->update([
                'network_attempts' => $attempts,
                'last_checked_at' => now(),
                'next_check_at' => $attempts > $this->getNetworkRetries()
                    ? null
                    : now()->addSeconds(
                        $this->getPollInterval()
                    ),
                'error_message' => $message,
            ]);

            return $request->refresh();
        }, 3);
    }

    public function deferPolling(
        int $requestId,
        string $message,
        int $delay,
    ): GeminiBackgroundRequest {
        return DB::transaction(function () use (
            $requestId,
            $message,
            $delay
        ) {
            $this->lockState();
            $request = $this->lockRequest($requestId);

            $this->ensureStatus($request, [
                GeminiBackgroundRequest::STATUS_RUNNING,
            ]);

            $request->update([
                'last_checked_at' => now(),
                'next_check_at' => now()->addSeconds(
                    max(1, $delay)
                ),
                'error_message' => $message,
            ]);

            return $request->refresh();
        }, 3);
    }

    public function resumePolling(
        int $requestId
    ): GeminiBackgroundRequest {
        return DB::transaction(function () use ($requestId) {
            $this->lockState();
            $request = $this->lockRequest($requestId);

            $this->ensureStatus($request, [
                GeminiBackgroundRequest::STATUS_RUNNING,
            ]);

            if (!$request->hasInteraction()) {
                throw new RuntimeException(
                    'Cannot resume polling without an interaction ID.'
                );
            }

            $request->update([
                'network_attempts' => 0,
                'next_check_at' => now(),
                'error_message' => null,
            ]);

            return $request->refresh();
        }, 3);
    }

    public function markUncertain(
        int $requestId,
        string $message,
    ): GeminiBackgroundRequest {
        return DB::transaction(function () use (
            $requestId,
            $message
        ) {
            $this->lockState();
            $request = $this->lockRequest($requestId);

            if (
                $request->status
                === GeminiBackgroundRequest::STATUS_UNCERTAIN
            ) {
                return $request;
            }

            $this->ensureStatus($request, [
                GeminiBackgroundRequest::STATUS_SUBMITTING,
            ]);

            $request->update([
                'status' => GeminiBackgroundRequest::STATUS_UNCERTAIN,
                'next_check_at' => null,
                'error_message' => $message,
            ]);

            return $request->refresh();
        }, 3);
    }

    public function markCompleted(
        int $requestId,
        array $usage = [],
    ): GeminiBackgroundRequest {
        return DB::transaction(function () use (
            $requestId,
            $usage
        ) {
            $this->lockState();
            $request = $this->lockRequest($requestId);

            if (
                $request->status
                === GeminiBackgroundRequest::STATUS_COMPLETED
            ) {
                return $request;
            }

            $this->ensureStatus($request, [
                GeminiBackgroundRequest::STATUS_RUNNING,
            ]);

            $response = $this->checkpoints->loadResponse(
                $request->request_key
            );

            if (
                $response === null
                || ($response['status'] ?? null) !== 'completed'
                || ($response['id'] ?? null) !== $request->interaction_id
            ) {
                throw new RuntimeException(
                    'Completed Gemini response checkpoint is missing or invalid.'
                );
            }

            $usage = $response['usage'] ?? $usage;

            $inputTokens = max(
                0,
                (int) ($usage['total_input_tokens'] ?? 0)
            );

            $outputTokens = max(
                0,
                (int) ($usage['total_output_tokens'] ?? 0)
            );

            $totalTokens = max(
                $inputTokens + $outputTokens,
                (int) ($usage['total_tokens'] ?? 0)
            );

            $request->update([
                'status' => GeminiBackgroundRequest::STATUS_COMPLETED,
                'reservation_token' => null,
                'input_tokens' => $inputTokens,
                'output_tokens' => $outputTokens,
                'total_tokens' => $totalTokens,
                'network_attempts' => 0,
                'last_checked_at' => now(),
                'next_check_at' => null,
                'finished_at' => now(),
                'error_message' => null,
            ]);

            return $request->refresh();
        }, 3);
    }

    public function markFailed(
        int $requestId,
        string $message,
    ): GeminiBackgroundRequest {
        return DB::transaction(function () use (
            $requestId,
            $message
        ) {
            $this->lockState();
            $request = $this->lockRequest($requestId);

            if (
                $request->status
                === GeminiBackgroundRequest::STATUS_FAILED
            ) {
                return $request;
            }

            $this->ensureStatus($request, [
                GeminiBackgroundRequest::STATUS_PENDING,
                GeminiBackgroundRequest::STATUS_RESERVED,
                GeminiBackgroundRequest::STATUS_SUBMITTING,
                GeminiBackgroundRequest::STATUS_RUNNING,
            ]);

            if ($this->checkpoints->hasResponse(
                $request->request_key
            )) {
                throw new RuntimeException(
                    'Cannot mark a request with a completed response as failed.'
                );
            }

            $request->update([
                'status' => GeminiBackgroundRequest::STATUS_FAILED,
                'reservation_token' => null,
                'next_check_at' => null,
                'finished_at' => now(),
                'error_message' => $message,
            ]);

            return $request->refresh();
        }, 3);
    }

    public function cancelPending(
        int $requestId
    ): bool {
        return DB::transaction(function () use ($requestId) {
            $this->lockState();
            $request = $this->lockRequest($requestId);

            if (
                !in_array($request->status, [
                    GeminiBackgroundRequest::STATUS_PENDING,
                    GeminiBackgroundRequest::STATUS_RESERVED,
                ], true)
                || $request->hasInteraction()
            ) {
                return false;
            }

            $request->update([
                'status' => GeminiBackgroundRequest::STATUS_CANCELLED,
                'reservation_token' => null,
                'next_check_at' => null,
                'finished_at' => now(),
            ]);

            return true;
        }, 3);
    }

    public function releaseReservation(
        int $requestId,
        string $reservationToken,
    ): bool {
        return DB::transaction(function () use (
            $requestId,
            $reservationToken
        ) {
            $this->lockState();
            $request = $this->lockRequest($requestId);

            if (
                $request->status
                !== GeminiBackgroundRequest::STATUS_RESERVED
                || !$this->matchesReservation(
                    $request,
                    $reservationToken
                )
                || $request->hasInteraction()
            ) {
                return false;
            }

            $this->resetReservation($request);

            return true;
        }, 3);
    }

    public function hasExhaustedNetworkRetries(
        GeminiBackgroundRequest $request
    ): bool {
        return $request->network_attempts
            > $this->getNetworkRetries();
    }

    public function hasExceededWaitTime(
        GeminiBackgroundRequest $request
    ): bool {
        if ($request->submitted_at === null) {
            return false;
        }

        return $request->submitted_at
            ->copy()
            ->addSeconds($this->getMaxWaitSeconds())
            ->lessThanOrEqualTo(now());
    }

    public function getPollInterval(): int
    {
        return max(
            1,
            (int) config(
                'services.gemini.background.poll_interval',
                60
            )
        );
    }

    public function getMaxWaitSeconds(): int
    {
        return max(
            1,
            (int) config(
                'services.gemini.background.max_wait_seconds',
                7200
            )
        );
    }

    public function getNetworkRetries(): int
    {
        return max(
            1,
            (int) config(
                'services.gemini.background.network_retries',
                3
            )
        );
    }

    private function resetReservation(
        GeminiBackgroundRequest $request
    ): void {
        $request->update([
            'status' => GeminiBackgroundRequest::STATUS_PENDING,
            'reservation_token' => null,
            'reserved_at' => null,
            'next_check_at' => null,
        ]);
    }

    private function matchesReservation(
        GeminiBackgroundRequest $request,
        string $reservationToken,
    ): bool {
        return $reservationToken !== ''
            && is_string($request->reservation_token)
            && hash_equals(
                $request->reservation_token,
                $reservationToken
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

    private function lockRequest(
        int $requestId
    ): GeminiBackgroundRequest {
        return GeminiBackgroundRequest::query()
            ->lockForUpdate()
            ->findOrFail($requestId);
    }

    private function ensureStatus(
        GeminiBackgroundRequest $request,
        array $allowedStatuses,
    ): void {
        if (!in_array(
            $request->status,
            $allowedStatuses,
            true
        )) {
            throw new RuntimeException(
                sprintf(
                    'Invalid Gemini request status: %s. Request ID: %d.',
                    $request->status,
                    $request->id
                )
            );
        }
    }
}
