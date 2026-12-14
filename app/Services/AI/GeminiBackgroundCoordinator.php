<?php

namespace App\Services\AI;

use App\Exceptions\GeminiApiException;
use App\Models\GeminiBackgroundRequest;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class GeminiBackgroundCoordinator
{
    private const LOCK_SECONDS = 300;

    public function __construct(
        private readonly GeminiService $gemini,
        private readonly GeminiConcurrencyService $concurrency,
        private readonly GeminiBackgroundRequestService $requests,
        private readonly GeminiBackgroundCheckpointService $checkpoints,
        private readonly GeminiLoadControlService $loadControl,
    ) {
    }

    public function register(
        string $requestType,
        int $ownerId,
        string $stage,
        string $model,
        string $prompt,
        bool $googleSearch = false,
        bool $urlContext = false,
        array $context = [],
    ): GeminiBackgroundRequest {
        if (trim($prompt) === '') {
            throw new InvalidArgumentException(
                'Gemini prompt must not be empty.'
            );
        }

        $requestKey = $this->makeRequestKey(
            $requestType,
            $ownerId,
            $stage
        );

        $request = $this->concurrency->register(
            requestType: $requestType,
            ownerId: $ownerId,
            stage: $stage,
            model: $model,
            requestKey: $requestKey,
        );

        $this->checkpoints->saveInput(
            requestKey: $requestKey,
            model: $model,
            prompt: $prompt,
            googleSearch: $googleSearch,
            urlContext: $urlContext,
            context: $context,
        );

        return $request->refresh();
    }

    public function submit(
        int $requestId,
        Closure $canSubmit,
    ): GeminiBackgroundRequest {
        return $this->withRequestLock(
            $requestId,
            function () use (
                $requestId,
                $canSubmit
            ) {
                return $this->submitLocked(
                    $requestId,
                    $canSubmit
                );
            }
        );
    }

    private function submitLocked(
        int $requestId,
        Closure $canSubmit,
    ): GeminiBackgroundRequest {
        $request = $this->findRequest($requestId);

        if ($request->isTerminal()) {
            return $request;
        }

        if ($request->hasInteraction()) {
            return $request;
        }

        if (in_array($request->status, [
            GeminiBackgroundRequest::STATUS_SUBMITTING,
            GeminiBackgroundRequest::STATUS_UNCERTAIN,
        ], true)) {
            return $this->requests->recoverSubmission(
                $requestId
            ) ?? $request->refresh();
        }

        if (
            $request->status
            !== GeminiBackgroundRequest::STATUS_PENDING
        ) {
            return $request;
        }

        $input = $this->checkpoints->loadInput(
            $request->request_key
        );

        if ($input === null) {
            throw new RuntimeException(
                'Gemini input checkpoint is missing.'
            );
        }

        if (($input['model'] ?? null) !== $request->model) {
            throw new RuntimeException(
                'Gemini checkpoint model mismatch.'
            );
        }

        if ($this->checkpoints->hasSubmission(
            $request->request_key
        )) {
            throw new RuntimeException(
                'Pending Gemini request already has a submission checkpoint.'
            );
        }

        $reserved = $this->concurrency->reserve(
            $requestId
        );

        if ($reserved === null) {
            return $request->refresh();
        }

        $reservationToken = $reserved->reservation_token;

        if (
            !is_string($reservationToken)
            || $reservationToken === ''
        ) {
            throw new RuntimeException(
                'Gemini reservation token is missing.'
            );
        }

        if (!$this->requests->markSubmitting(
            $requestId,
            $reservationToken,
            $canSubmit
        )) {
            return $request->refresh();
        }

        try {
            $response = $this->gemini->startBackground(
                model: $input['model'],
                prompt: $input['prompt'],
                googleSearch: (bool) (
                    $input['google_search'] ?? false
                ),
                urlContext: (bool) (
                    $input['url_context'] ?? false
                ),
            );

        } catch (GeminiApiException $exception) {
            return $this->handleSubmissionApiError(
                $requestId,
                $reservationToken,
                $exception
            );

        } catch (ConnectionException $exception) {
            $this->requests->markUncertain(
                $requestId,
                'Connection interrupted during Gemini submission.'
            );

            $this->loadControl->recordNetworkError();

            return $request->refresh();

        } catch (Throwable $exception) {
            return $this->requests->markUncertain(
                $requestId,
                'Gemini submission outcome could not be confirmed.'
            );
        }

        try {
            $this->checkpoints->saveSubmission(
                $request->request_key,
                $response
            );

            $request = $this->requests->markRunning(
                $requestId,
                $response['id']
            );

        } catch (Throwable $exception) {
            Log::error(
                'Failed to persist Gemini background submission',
                [
                    'gemini_background_request_id' => $requestId,
                    'interaction_id' => $response['id'] ?? null,
                    'exception_type' => get_class($exception),
                ]
            );

            $request->refresh();

            if (
                $request->status
                === GeminiBackgroundRequest::STATUS_SUBMITTING
            ) {
                $this->requests->markUncertain(
                    $requestId,
                    'Gemini submission persistence failed.'
                );
            }

            throw $exception;
        }

        Log::info('Gemini background request submitted', [
            'gemini_background_request_id' => $request->id,
            'request_type' => $request->request_type,
            'owner_id' => $request->owner_id,
            'stage' => $request->stage,
            'interaction_id' => $request->interaction_id,
        ]);

        return $request;
    }

    public function poll(
        int $requestId
    ): GeminiBackgroundRequest {
        return $this->withRequestLock(
            $requestId,
            fn () => $this->pollLocked($requestId)
        );
    }

    private function pollLocked(
        int $requestId
    ): GeminiBackgroundRequest {
        $request = $this->findRequest($requestId);

        if ($request->isTerminal()) {
            return $request;
        }

        if (in_array($request->status, [
            GeminiBackgroundRequest::STATUS_SUBMITTING,
            GeminiBackgroundRequest::STATUS_UNCERTAIN,
        ], true)) {
            $recovered = $this->requests->recoverSubmission(
                $requestId
            );

            if ($recovered === null) {
                return $request->refresh();
            }

            $request = $recovered;
        }

        if (
            $request->status
            !== GeminiBackgroundRequest::STATUS_RUNNING
        ) {
            return $request;
        }

        if (!$request->hasInteraction()) {
            throw new RuntimeException(
                'Running Gemini request has no interaction ID.'
            );
        }

        $savedResponse = $this->checkpoints->loadResponse(
            $request->request_key
        );

        if ($savedResponse !== null) {
            return $this->completeRequest($requestId);
        }

        if (
            $request->next_check_at === null
            || $request->next_check_at->isFuture()
        ) {
            return $request;
        }

        try {
            $response = $this->gemini->getBackground(
                $request->interaction_id
            );

        } catch (GeminiApiException $exception) {
            return $this->handlePollingApiError(
                $requestId,
                $exception
            );

        } catch (ConnectionException $exception) {
            $this->loadControl->recordNetworkError();

            return $this->requests->recordNetworkError(
                $requestId,
                'Network error while polling Gemini.'
            );

        } catch (Throwable $exception) {
            Log::warning('Gemini polling response error', [
                'gemini_background_request_id' => $requestId,
                'exception_type' => get_class($exception),
            ]);

            return $this->requests->recordNetworkError(
                $requestId,
                'Failed to retrieve a valid Gemini response.'
            );
        }

        if (
            ($response['id'] ?? null)
            !== $request->interaction_id
        ) {
            return $this->requests->recordNetworkError(
                $requestId,
                'Gemini polling interaction ID mismatch.'
            );
        }

        $status = $response['status'] ?? null;

        if ($status === 'completed') {
            $this->checkpoints->saveResponse(
                $request->request_key,
                $response
            );

            return $this->completeRequest($requestId);
        }

        if (in_array($status, [
            'failed',
            'cancelled',
            'canceled',
        ], true)) {
            return $this->requests->markFailed(
                $requestId,
                'Gemini interaction ended with status: ' . $status
            );
        }

        if (in_array($status, [
            'queued',
            'in_progress',
        ], true)) {
            if ($this->requests->hasExceededWaitTime(
                $request
            )) {
                Log::warning(
                    'Gemini interaction exceeded configured wait time',
                    [
                        'gemini_background_request_id' => $requestId,
                        'interaction_id' => $request->interaction_id,
                    ]
                );

                return $this->requests->deferPolling(
                    $requestId,
                    'Gemini interaction is still active after maximum wait time.',
                    max(
                        $this->getExtendedPollInterval(),
                        $this->requests->getPollInterval()
                    )
                );
            }

            return $this->requests->markChecked(
                $requestId
            );
        }

        return $this->requests->recordNetworkError(
            $requestId,
            'Unknown Gemini interaction status.'
        );
    }

    private function completeRequest(
        int $requestId
    ): GeminiBackgroundRequest {
        return DB::transaction(function () use ($requestId) {
            $request = $this->findRequest($requestId);

            if (
                $request->status
                === GeminiBackgroundRequest::STATUS_COMPLETED
            ) {
                return $request;
            }

            $completed = $this->requests->markCompleted(
                $requestId
            );

            $this->loadControl->recordSuccess();

            return $completed;
        }, 3);
    }

    private function handleSubmissionApiError(
        int $requestId,
        string $reservationToken,
        GeminiApiException $exception,
    ): GeminiBackgroundRequest {
        $status = $exception->getHttpStatus();

        if (in_array($status, [402, 429], true)) {
            return DB::transaction(function () use (
                $requestId,
                $reservationToken,
                $exception
            ) {
                $this->loadControl->recordApiError(
                    $exception
                );

                return $this->requests->returnRejectedToPending(
                    $requestId,
                    $reservationToken,
                    $exception
                );
            }, 3);
        }

        $this->loadControl->recordApiError(
            $exception
        );

        if (in_array($status, [
            400,
            401,
            403,
            404,
            405,
            413,
            415,
            422,
        ], true)) {
            return $this->requests->markFailed(
                $requestId,
                $exception->getMessage()
            );
        }

        return $this->requests->markUncertain(
            $requestId,
            $exception->getMessage()
        );
    }

    private function handlePollingApiError(
        int $requestId,
        GeminiApiException $exception,
    ): GeminiBackgroundRequest {
        $this->loadControl->recordApiError(
            $exception
        );

        $status = $exception->getHttpStatus();

        if (in_array($status, [
            401,
            402,
            403,
            404,
            429,
        ], true)) {
            return $this->requests->deferPolling(
                $requestId,
                $exception->getMessage(),
                max(
                    $this->getExtendedPollInterval(),
                    $this->requests->getPollInterval(),
                    $exception->getRetryAfter() ?? 0
                )
            );
        }

        if ($status === 503) {
            return $this->requests->deferPolling(
                $requestId,
                $exception->getMessage(),
                max(
                    $this->loadControl->getPauseSeconds(),
                    $this->requests->getPollInterval(),
                    $exception->getRetryAfter() ?? 0
                )
            );
        }

        return $this->requests->recordNetworkError(
            $requestId,
            $exception->getMessage()
        );
    }

    public function getExtendedPollInterval(): int
    {
        return max(
            1,
            (int) config(
                'services.gemini.background.extended_poll_interval',
                300
            )
        );
    }

    public function getInput(
        int $requestId
    ): array {
        $request = $this->findRequest($requestId);

        $input = $this->checkpoints->loadInput(
            $request->request_key
        );

        if ($input === null) {
            throw new RuntimeException(
                'Gemini input checkpoint is missing.'
            );
        }

        return $input;
    }

    public function getResult(
        int $requestId
    ): ?array {
        $request = $this->findRequest($requestId);

        if (
            $request->status
            !== GeminiBackgroundRequest::STATUS_COMPLETED
        ) {
            return null;
        }

        $response = $this->checkpoints->loadResponse(
            $request->request_key
        );

        if (
            $response === null
            || ($response['status'] ?? null) !== 'completed'
            || ($response['id'] ?? null) !== $request->interaction_id
        ) {
            throw new RuntimeException(
                'Completed Gemini response is missing or invalid.'
            );
        }

        return $response;
    }

    public function recover(
        int $requestId
    ): GeminiBackgroundRequest {
        return $this->withRequestLock(
            $requestId,
            function () use ($requestId) {
                $request = $this->findRequest($requestId);

                if ($request->isTerminal()) {
                    return $request;
                }

                if (in_array($request->status, [
                    GeminiBackgroundRequest::STATUS_SUBMITTING,
                    GeminiBackgroundRequest::STATUS_UNCERTAIN,
                ], true)) {
                    $recovered = $this->requests->recoverSubmission(
                        $requestId
                    );

                    if ($recovered !== null) {
                        $request = $recovered;
                    } elseif (
                        $request->status
                        === GeminiBackgroundRequest::STATUS_SUBMITTING
                    ) {
                        return $this->requests->markUncertain(
                            $requestId,
                            'Interrupted Gemini submission requires reconciliation.'
                        );
                    }
                }

                if (
                    $request->status
                    === GeminiBackgroundRequest::STATUS_RUNNING
                    && $this->checkpoints->hasResponse(
                        $request->request_key
                    )
                ) {
                    return $this->completeRequest(
                        $requestId
                    );
                }

                return $request->refresh();
            }
        );
    }

    public function cancelPending(
        int $requestId
    ): bool {
        $lock = Cache::lock(
            $this->makeLockKey($requestId),
            self::LOCK_SECONDS
        );

        if (!$lock->get()) {
            return false;
        }

        try {
            return $this->requests->cancelPending(
                $requestId
            );
        } finally {
            $lock->release();
        }
    }

    public function resumePolling(
        int $requestId
    ): GeminiBackgroundRequest {
        return $this->withRequestLock(
            $requestId,
            fn () => $this->requests->resumePolling(
                $requestId
            )
        );
    }

    public function makeRequestKey(
        string $requestType,
        int $ownerId,
        string $stage,
    ): string {
        return hash(
            'sha256',
            json_encode([
                'version' => 1,
                'request_type' => $requestType,
                'owner_id' => $ownerId,
                'stage' => $stage,
            ], JSON_THROW_ON_ERROR)
        );
    }

    private function withRequestLock(
        int $requestId,
        Closure $callback,
    ): GeminiBackgroundRequest {
        $lock = Cache::lock(
            $this->makeLockKey($requestId),
            self::LOCK_SECONDS
        );

        if (!$lock->get()) {
            return $this->findRequest($requestId);
        }

        try {
            return $callback();
        } finally {
            $lock->release();
        }
    }

    private function makeLockKey(
        int $requestId
    ): string {
        return 'gemini-background-request:' . $requestId;
    }

    private function findRequest(
        int $requestId
    ): GeminiBackgroundRequest {
        return GeminiBackgroundRequest::query()
            ->findOrFail($requestId);
    }
}
