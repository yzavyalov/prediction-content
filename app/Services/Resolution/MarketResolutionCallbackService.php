<?php

namespace App\Services\Resolution;

use App\Models\MarketResolutionRun;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class MarketResolutionCallbackService
{

    public function prepareRedelivery(
        MarketResolutionRun $run
    ): bool {
        $now = now();
        $retryBefore = $now->copy()->subHour();

        $maxAttempts = max(
            1,
            (int) config(
                'services.wrangle.resolution_callback_max_attempts',
                10
            )
        );

        $updated = MarketResolutionRun::query()
            ->whereKey($run->id)
            ->whereIn(
                'status',
                MarketResolutionRun::terminalStatuses()
            )
            ->where(function ($query) use (
                $retryBefore,
                $maxAttempts
            ) {
                $query
                    ->where(function ($query) use ($retryBefore) {
                        $query
                            ->where(
                                'callback_status',
                                MarketResolutionRun::CALLBACK_DELIVERED
                            )
                            ->where(
                                'callback_sent_at',
                                '<=',
                                $retryBefore
                            );
                    })
                    ->orWhere(function ($query) use (
                        $retryBefore,
                        $maxAttempts
                    ) {
                        $query
                            ->where(
                                'callback_status',
                                MarketResolutionRun::CALLBACK_FAILED
                            )
                            ->where(
                                'callback_attempts',
                                '>=',
                                $maxAttempts
                            )
                            ->where(
                                'callback_last_attempted_at',
                                '<=',
                                $retryBefore
                            );
                    });
            })
            ->update([
                'callback_status' =>
                    MarketResolutionRun::CALLBACK_PENDING,

                'callback_attempts' => 0,
                'callback_http_status' => null,
                'callback_error_message' => null,
                'callback_last_attempted_at' => null,
                'callback_next_attempt_at' => $now,
                'callback_sent_at' => null,
            ]);

        return $updated === 1;
    }

    public function send(
        MarketResolutionRun $run
    ): void {
        $run->refresh();

        if (!$run->isFinished()) {
            return;
        }

        if ($run->isCallbackDelivered()) {
            return;
        }

        $url = (string) config(
            'services.wrangle.resolution_callback_url'
        );

        $secret = (string) config(
            'services.wrangle.import_secret'
        );

        if (
            !filter_var($url, FILTER_VALIDATE_URL)
            || parse_url($url, PHP_URL_SCHEME) !== 'https'
        ) {
            throw new RuntimeException(
                'Wrangle resolution callback URL is invalid.'
            );
        }

        if ($secret === '') {
            throw new RuntimeException(
                'Wrangle resolution callback secret is not configured.'
            );
        }

        if (!$this->claimCallback($run)) {
            return;
        }

        $run->refresh();

        $attempt = $run->callback_attempts;
        $httpStatus = null;

        try {
            $payload = $this->buildPayload($run);

            $body = json_encode(
                $payload,
                JSON_UNESCAPED_UNICODE
                | JSON_UNESCAPED_SLASHES
                | JSON_THROW_ON_ERROR
            );

            $timestamp = (string) now()->timestamp;

            $signature = hash_hmac(
                'sha256',
                $timestamp . '.' . $body,
                $secret
            );

            $response = Http::withHeaders([
                'X-Wrangle-Timestamp' => $timestamp,
                'X-Wrangle-Signature' => $signature,
                'Accept' => 'application/json',
            ])
                ->withoutRedirecting()
                ->connectTimeout(10)
                ->timeout(30)
                ->withBody(
                    $body,
                    'application/json'
                )
                ->post($url);

            $httpStatus = $response->status();

            if (!$response->successful()) {
                throw new RuntimeException(
                    'Wrangle callback failed with HTTP '
                    . $httpStatus
                );
            }

            $this->markDelivered(
                $run,
                $attempt,
                $httpStatus
            );
        } catch (Throwable $e) {
            $this->markFailed(
                $run,
                $attempt,
                $e->getMessage(),
                $httpStatus
            );

            throw $e;
        }
    }

    public function buildPayload(
        MarketResolutionRun $run
    ): array {
        if (!$run->isFinished()) {
            throw new RuntimeException(
                'Cannot send an unfinished resolution result.'
            );
        }

        $winningOutcomeId = $run->winning_outcome_id;

        if ($run->isResolved()) {
            if (
                !is_int($winningOutcomeId)
                || $winningOutcomeId <= 0
                || !$run->hasOutcome($winningOutcomeId)
            ) {
                throw new RuntimeException(
                    'Cannot send an invalid winning outcome.'
                );
            }
        } elseif ($winningOutcomeId !== null) {
            throw new RuntimeException(
                'Only resolved markets may have a winning outcome.'
            );
        }

        $sources = $run->sources ?? [];

        if (
            !is_array($sources)
            || !array_is_list($sources)
            || count($sources) > 2
        ) {
            throw new RuntimeException(
                'Cannot send invalid resolution sources.'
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

        $requiresSources = in_array($run->status, [
            MarketResolutionRun::STATUS_RESOLVED,
            MarketResolutionRun::STATUS_NO_MATCHING_OUTCOME,
        ], true);

        if ($requiresSources && $sources === []) {
            throw new RuntimeException(
                'Confirmed resolution requires at least one source.'
            );
        }

        if (
            $run->status === MarketResolutionRun::STATUS_FAILED
            && $sources !== []
        ) {
            throw new RuntimeException(
                'Failed resolution must not contain sources.'
            );
        }

        return [
            'request_id' => $run->request_id,

            'market_id' => $run->remote_market_id,

            'status' => $run->status,

            'winning_outcome_id' => $winningOutcomeId,

            'sources' => $sources,

            'error_code' => $run->status
            === MarketResolutionRun::STATUS_FAILED
                ? 'resolution_failed'
                : null,

            'finished_at' => $run->finished_at
                ?->copy()
                ->utc()
                ->toIso8601String(),
        ];
    }

    private function claimCallback(
        MarketResolutionRun $run
    ): bool {
        $maxAttempts = max(
            1,
            (int) config(
                'services.wrangle.resolution_callback_max_attempts',
                10
            )
        );

        $claimed = MarketResolutionRun::query()
            ->whereKey($run->id)
            ->whereIn(
                'status',
                MarketResolutionRun::terminalStatuses()
            )
            ->whereIn('callback_status', [
                MarketResolutionRun::CALLBACK_PENDING,
                MarketResolutionRun::CALLBACK_FAILED,
            ])
            ->where('callback_attempts', '<', $maxAttempts)
            ->where(function ($query) {
                $query
                    ->whereNull('callback_next_attempt_at')
                    ->orWhere(
                        'callback_next_attempt_at',
                        '<=',
                        now()
                    );
            })
            ->update([
                'callback_status' =>
                    MarketResolutionRun::CALLBACK_SENDING,

                'callback_attempts' =>
                    DB::raw('callback_attempts + 1'),

                'callback_last_attempted_at' => now(),
                'callback_next_attempt_at' => null,

                'callback_error_message' => null,
                'callback_http_status' => null,
            ]);

        return $claimed === 1;
    }

    private function markDelivered(
        MarketResolutionRun $run,
        int $attempt,
        int $httpStatus,
    ): void {
        MarketResolutionRun::query()
            ->whereKey($run->id)
            ->where(
                'callback_status',
                MarketResolutionRun::CALLBACK_SENDING
            )
            ->where('callback_attempts', $attempt)
            ->update([
                'callback_status' =>
                    MarketResolutionRun::CALLBACK_DELIVERED,

                'callback_http_status' => $httpStatus,

                'callback_sent_at' => now(),
                'callback_next_attempt_at' => null,
                'callback_error_message' => null,
            ]);
    }

    private function markFailed(
        MarketResolutionRun $run,
        int $attempt,
        string $message,
        ?int $httpStatus = null,
    ): void {
        $delay = $this->retryDelay($attempt);

        MarketResolutionRun::query()
            ->whereKey($run->id)
            ->where(
                'callback_status',
                MarketResolutionRun::CALLBACK_SENDING
            )
            ->where('callback_attempts', $attempt)
            ->update([
                'callback_status' =>
                    MarketResolutionRun::CALLBACK_FAILED,

                'callback_http_status' => $httpStatus,

                'callback_error_message' => $message,

                'callback_next_attempt_at' =>
                    now()->addSeconds($delay),
            ]);
    }

    private function retryDelay(int $attempt): int
    {
        return match (true) {
            $attempt <= 1 => 60,
            $attempt === 2 => 300,
            $attempt === 3 => 900,
            $attempt === 4 => 1800,
            default => 3600,
        };
    }
}
