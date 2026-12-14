<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GeminiConcurrencyState extends Model
{
    public const STATE_ID = 1;

    public const PAUSE_REASON_RATE_LIMIT = 'rate_limit';
    public const PAUSE_REASON_BILLING = 'billing';
    public const PAUSE_REASON_OVERLOAD = 'overload';
    public const PAUSE_REASON_MANUAL = 'manual';

    protected $table = 'gemini_concurrency_state';

    public $incrementing = false;

    protected $keyType = 'int';

    protected $fillable = [
        'effective_limit',
        'is_paused',
        'paused_until',
        'pause_reason',
        'consecutive_errors',
        'consecutive_successes',
        'last_http_status',
        'last_error_at',
        'last_success_at',
        'last_limit_changed_at',
    ];

    protected function casts(): array
    {
        return [
            'effective_limit' => 'integer',
            'is_paused' => 'boolean',
            'paused_until' => 'datetime',

            'consecutive_errors' => 'integer',
            'consecutive_successes' => 'integer',
            'last_http_status' => 'integer',

            'last_error_at' => 'datetime',
            'last_success_at' => 'datetime',
            'last_limit_changed_at' => 'datetime',
        ];
    }

    public function isPaused(): bool
    {
        if (!$this->is_paused) {
            return false;
        }

        if ($this->paused_until === null) {
            return true;
        }

        return $this->paused_until->isFuture();
    }

    public function hasExpiredPause(): bool
    {
        return $this->is_paused
            && $this->paused_until !== null
            && !$this->paused_until->isFuture();
    }

    public function getEffectiveLimit(): int
    {
        $configuredLimit = max(
            1,
            (int) config(
                'services.gemini.concurrency.total',
                10
            )
        );

        return max(
            1,
            min(
                (int) $this->effective_limit,
                $configuredLimit
            )
        );
    }
}
