<?php

namespace App\Services\AI;

use App\Models\GeminiBackgroundRequest;
use App\Models\GeminiConcurrencyState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

class GeminiConcurrencyService
{
    private const DEFAULT_RESERVATION_TIMEOUT = 300;

    public function register(
        string $requestType,
        int $ownerId,
        string $stage,
        string $model,
        string $requestKey,
    ): GeminiBackgroundRequest {
        $this->validateRequestType($requestType);

        if ($ownerId <= 0) {
            throw new InvalidArgumentException(
                'Invalid Gemini request owner ID.'
            );
        }

        if (trim($stage) === '' || strlen($stage) > 50) {
            throw new InvalidArgumentException(
                'Invalid Gemini request stage.'
            );
        }

        if (trim($model) === '' || strlen($model) > 100) {
            throw new InvalidArgumentException(
                'Invalid Gemini model.'
            );
        }

        if (!preg_match('/\A[a-f0-9]{64}\z/', $requestKey)) {
            throw new InvalidArgumentException(
                'Invalid Gemini request key.'
            );
        }

        return DB::transaction(function () use (
            $requestType,
            $ownerId,
            $stage,
            $model,
            $requestKey
        ) {
            $this->lockState();

            $request = GeminiBackgroundRequest::query()
                ->where('request_key', $requestKey)
                ->lockForUpdate()
                ->first();

            if ($request !== null) {
                if (
                    $request->request_type !== $requestType
                    || $request->owner_id !== $ownerId
                    || $request->stage !== $stage
                    || $request->model !== $model
                ) {
                    throw new RuntimeException(
                        'Gemini request key conflict.'
                    );
                }

                return $request;
            }

            return GeminiBackgroundRequest::query()->create([
                'request_type' => $requestType,
                'owner_id' => $ownerId,
                'stage' => $stage,
                'model' => $model,
                'request_key' => $requestKey,
                'status' => GeminiBackgroundRequest::STATUS_PENDING,
            ]);
        }, 3);
    }

    public function reserve(
        int $requestId
    ): ?GeminiBackgroundRequest {
        return DB::transaction(function () use ($requestId) {
            $state = $this->lockState();

            $request = GeminiBackgroundRequest::query()
                ->lockForUpdate()
                ->findOrFail($requestId);

            if (
                $request->status
                !== GeminiBackgroundRequest::STATUS_PENDING
            ) {
                return null;
            }

            if ($request->hasInteraction()) {
                throw new RuntimeException(
                    'Cannot reserve a Gemini request with an existing interaction ID.'
                );
            }

            if (
                $request->next_check_at !== null
                && $request->next_check_at->isFuture()
            ) {
                return null;
            }

            if ($state->hasExpiredPause()) {
                $state->update([
                    'is_paused' => false,
                    'paused_until' => null,
                    'pause_reason' => null,
                ]);
            }

            if ($state->isPaused()) {
                return null;
            }

            $totalActive = GeminiBackgroundRequest::query()
                ->whereIn(
                    'status',
                    GeminiBackgroundRequest::ACTIVE_STATUSES
                )
                ->count();

            if ($totalActive >= $state->getEffectiveLimit()) {
                return null;
            }

            $typeLimit = $this->getTypeLimit(
                $request->request_type
            );

            if ($typeLimit === 0) {
                return null;
            }

            $typeActive = GeminiBackgroundRequest::query()
                ->where(
                    'request_type',
                    $request->request_type
                )
                ->whereIn(
                    'status',
                    GeminiBackgroundRequest::ACTIVE_STATUSES
                )
                ->count();

            if ($typeActive >= $typeLimit) {
                return null;
            }

            $request->update([
                'status' => GeminiBackgroundRequest::STATUS_RESERVED,
                'reservation_token' => (string) Str::uuid(),
                'reserved_at' => now(),
                'next_check_at' => null,
                'error_message' => null,
            ]);

            return $request->refresh();
        }, 3);
    }

    public function releaseExpiredReservations(): int
    {
        return DB::transaction(function () {
            $this->lockState();

            $expiredAt = now()->subSeconds(
                $this->getReservationTimeout()
            );

            return GeminiBackgroundRequest::query()
                ->where(
                    'status',
                    GeminiBackgroundRequest::STATUS_RESERVED
                )
                ->whereNull('interaction_id')
                ->whereNotNull('reserved_at')
                ->where('reserved_at', '<=', $expiredAt)
                ->update([
                    'status' => GeminiBackgroundRequest::STATUS_PENDING,
                    'reservation_token' => null,
                    'reserved_at' => null,
                    'next_check_at' => null,
                    'error_message' => 'Expired Gemini reservation released.',
                ]);
        }, 3);
    }

    public function getReservationTimeout(): int
    {
        return max(
            1,
            (int) config(
                'services.gemini.background.reservation_timeout',
                self::DEFAULT_RESERVATION_TIMEOUT
            )
        );
    }

    public function getTypeLimit(string $requestType): int
    {
        $this->validateRequestType($requestType);

        if ($requestType === GeminiBackgroundRequest::TYPE_DISCOVERY) {
            return max(0, (int) config('discovery.analysis_concurrency', 1));
        }

        $default = match ($requestType) {
            GeminiBackgroundRequest::TYPE_EXTRACTION => 1,
            GeminiBackgroundRequest::TYPE_DEDUPLICATION => 1,
            GeminiBackgroundRequest::TYPE_GENERATION => 5,
            GeminiBackgroundRequest::TYPE_RESOLUTION => 3,
        };

        return max(
            0,
            (int) config(
                'services.gemini.concurrency.' . $requestType,
                $default
            )
        );
    }

    public function getSnapshot(): array
    {
        return DB::transaction(function () {
            $state = $this->lockState();

            $counts = GeminiBackgroundRequest::query()
                ->whereIn(
                    'status',
                    GeminiBackgroundRequest::ACTIVE_STATUSES
                )
                ->selectRaw('request_type, COUNT(*) as total')
                ->groupBy('request_type')
                ->pluck('total', 'request_type');

            $totalActive = (int) $counts->sum();

            $effectiveLimit = $state->getEffectiveLimit();

            $isPaused = $state->isPaused();

            $globalAvailable = $isPaused
                ? 0
                : max(0, $effectiveLimit - $totalActive);

            $types = [];

            foreach (
                GeminiBackgroundRequest::REQUEST_TYPES
                as $requestType
            ) {
                $active = (int) $counts->get(
                    $requestType,
                    0
                );

                $limit = $this->getTypeLimit($requestType);

                $typeAvailable = max(
                    0,
                    $limit - $active
                );

                $types[$requestType] = [
                    'limit' => $limit,
                    'active' => $active,
                    'available' => min(
                        $typeAvailable,
                        $globalAvailable
                    ),
                ];
            }

            return [
                'configured_limit' => max(
                    1,
                    (int) config(
                        'services.gemini.concurrency.total',
                        10
                    )
                ),

                'effective_limit' => $effectiveLimit,

                'active' => $totalActive,

                'available' => $globalAvailable,

                'is_paused' => $isPaused,

                'paused_until' => $isPaused
                    ? $state->paused_until?->toIso8601String()
                    : null,

                'pause_reason' => $isPaused
                    ? $state->pause_reason
                    : null,

                'types' => $types,
            ];
        }, 3);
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

    private function validateRequestType(
        string $requestType
    ): void {
        if (!in_array(
            $requestType,
            GeminiBackgroundRequest::REQUEST_TYPES,
            true
        )) {
            throw new InvalidArgumentException(
                'Unsupported Gemini request type: ' . $requestType
            );
        }
    }
}
