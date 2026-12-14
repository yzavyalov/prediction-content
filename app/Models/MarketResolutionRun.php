<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MarketResolutionRun extends Model
{
    // Resolution statuses.
    public const STATUS_PENDING = 'pending';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_WAITING = 'waiting';
    public const STATUS_RESOLVED = 'resolved';
    public const STATUS_UNRESOLVED = 'unresolved';
    public const STATUS_NO_MATCHING_OUTCOME = 'no_matching_outcome';
    public const STATUS_FAILED = 'failed';

    // Callback statuses.
    public const CALLBACK_PENDING = 'pending';
    public const CALLBACK_SENDING = 'sending';
    public const CALLBACK_DELIVERED = 'delivered';
    public const CALLBACK_FAILED = 'failed';

    protected $fillable = [
        'request_id',
        'remote_market_id',
        'question',
        'description',
        'outcomes',

        'status',
        'attempts',

        'gemini_interaction_id',
        'gemini_stage',
        'gemini_started_at',
        'gemini_last_checked_at',
        'next_check_at',
        'gemini_response',

        'input_tokens',
        'output_tokens',

        'winning_outcome_id',
        'sources',

        'error_message',
        'started_at',
        'finished_at',

        'callback_status',
        'callback_attempts',
        'callback_http_status',
        'callback_error_message',
        'callback_last_attempted_at',
        'callback_next_attempt_at',
        'callback_sent_at',
    ];

    protected $attributes = [
        'status' => self::STATUS_PENDING,
        'attempts' => 0,
        'input_tokens' => 0,
        'output_tokens' => 0,
        'callback_status' => self::CALLBACK_PENDING,
        'callback_attempts' => 0,
    ];

    protected function casts(): array
    {
        return [
            'remote_market_id' => 'integer',
            'winning_outcome_id' => 'integer',

            'outcomes' => 'array',
            'sources' => 'array',
            'gemini_response' => 'array',

            'attempts' => 'integer',
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',

            'callback_attempts' => 'integer',
            'callback_http_status' => 'integer',

            'gemini_started_at' => 'datetime',
            'gemini_last_checked_at' => 'datetime',
            'next_check_at' => 'datetime',

            'started_at' => 'datetime',
            'finished_at' => 'datetime',

            'callback_last_attempted_at' => 'datetime',
            'callback_next_attempt_at' => 'datetime',
            'callback_sent_at' => 'datetime',
        ];
    }

    public function geminiBackgroundRequests(): HasMany
    {
        return $this->hasMany(
            GeminiBackgroundRequest::class,
            'owner_id'
        )->where(
            'request_type',
            GeminiBackgroundRequest::TYPE_RESOLUTION
        );
    }

    public static function activeStatuses(): array
    {
        return [
            self::STATUS_PENDING,
            self::STATUS_PROCESSING,
            self::STATUS_WAITING,
        ];
    }

    public static function terminalStatuses(): array
    {
        return [
            self::STATUS_RESOLVED,
            self::STATUS_UNRESOLVED,
            self::STATUS_NO_MATCHING_OUTCOME,
            self::STATUS_FAILED,
        ];
    }

    public function isActive(): bool
    {
        return in_array(
            $this->status,
            self::activeStatuses(),
            true
        );
    }

    public function isFinished(): bool
    {
        return in_array(
            $this->status,
            self::terminalStatuses(),
            true
        );
    }

    public function isResolved(): bool
    {
        return $this->status === self::STATUS_RESOLVED;
    }

    public function isCallbackDelivered(): bool
    {
        return $this->callback_status === self::CALLBACK_DELIVERED;
    }

    public function hasOutcome(int $outcomeId): bool
    {
        foreach ($this->outcomes ?? [] as $outcome) {
            if (($outcome['id'] ?? null) === $outcomeId) {
                return true;
            }
        }

        return false;
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereIn(
            'status',
            self::activeStatuses()
        );
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->where(
            'status',
            self::STATUS_PENDING
        );
    }

    public function scopeFinished(Builder $query): Builder
    {
        return $query->whereIn(
            'status',
            self::terminalStatuses()
        );
    }

    public function scopeDueForPolling(Builder $query): Builder
    {
        return $query
            ->where('status', self::STATUS_WAITING)
            ->whereNotNull('gemini_interaction_id')
            ->where(function (Builder $query) {
                $query
                    ->whereNull('next_check_at')
                    ->orWhere('next_check_at', '<=', now());
            });
    }

    public function scopeDueForCallback(Builder $query): Builder
    {
        return $query
            ->whereIn('status', self::terminalStatuses())
            ->whereIn('callback_status', [
                self::CALLBACK_PENDING,
                self::CALLBACK_FAILED,
            ])
            ->where(function (Builder $query) {
                $query
                    ->whereNull('callback_next_attempt_at')
                    ->orWhere(
                        'callback_next_attempt_at',
                        '<=',
                        now()
                    );
            });
    }
}
