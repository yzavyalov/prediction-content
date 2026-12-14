<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GeminiBackgroundRequest extends Model
{
    public const TYPE_DISCOVERY = 'discovery';
    public const TYPE_EXTRACTION = 'extraction';
    public const TYPE_DEDUPLICATION = 'deduplication';
    public const TYPE_GENERATION = 'generation';
    public const TYPE_RESOLUTION = 'resolution';

    public const STATUS_PENDING = 'pending';
    public const STATUS_RESERVED = 'reserved';
    public const STATUS_SUBMITTING = 'submitting';
    public const STATUS_RUNNING = 'running';
    public const STATUS_UNCERTAIN = 'uncertain';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_FAILED = 'failed';
    public const STATUS_CANCELLED = 'cancelled';

    public const ACTIVE_STATUSES = [
        self::STATUS_RESERVED,
        self::STATUS_SUBMITTING,
        self::STATUS_RUNNING,
        self::STATUS_UNCERTAIN,
    ];

    public const TERMINAL_STATUSES = [
        self::STATUS_COMPLETED,
        self::STATUS_FAILED,
        self::STATUS_CANCELLED,
    ];

    public const REQUEST_TYPES = [
        self::TYPE_DISCOVERY,
        self::TYPE_EXTRACTION,
        self::TYPE_DEDUPLICATION,
        self::TYPE_GENERATION,
        self::TYPE_RESOLUTION,
    ];

    protected $fillable = [
        'request_type',
        'owner_id',
        'stage',
        'model',
        'request_key',
        'interaction_id',
        'status',
        'reservation_token',
        'network_attempts',
        'reserved_at',
        'submitted_at',
        'last_checked_at',
        'next_check_at',
        'finished_at',
        'input_tokens',
        'output_tokens',
        'total_tokens',
        'error_message',
    ];

    protected function casts(): array
    {
        return [
            'owner_id' => 'integer',
            'reservation_token' => 'string',
            'network_attempts' => 'integer',

            'reserved_at' => 'datetime',
            'submitted_at' => 'datetime',
            'last_checked_at' => 'datetime',
            'next_check_at' => 'datetime',
            'finished_at' => 'datetime',

            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'total_tokens' => 'integer',
        ];
    }

    public function occupiesSlot(): bool
    {
        return in_array(
            $this->status,
            self::ACTIVE_STATUSES,
            true
        );
    }

    public function isTerminal(): bool
    {
        return in_array(
            $this->status,
            self::TERMINAL_STATUSES,
            true
        );
    }

    public function hasInteraction(): bool
    {
        return filled($this->interaction_id);
    }
}
