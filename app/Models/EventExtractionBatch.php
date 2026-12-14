<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EventExtractionBatch extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_RUNNING = 'running';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_FAILED = 'failed';
    public const STATUS_CANCELLED = 'cancelled';

    public const ACTIVE_STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_RUNNING,
    ];

    public const TERMINAL_STATUSES = [
        self::STATUS_COMPLETED,
        self::STATUS_FAILED,
        self::STATUS_CANCELLED,
    ];

    protected $fillable = [
        'discovery_run_id',
        'batch_number',

        // Extraction
        'status',
        'articles_count',
        'events_count',
        'input_tokens',
        'output_tokens',
        'total_tokens',
        'error_message',
        'started_at',
        'finished_at',

        // Deduplication
        'deduplication_status',
        'deduplication_next_index',
        'deduplication_new_count',
        'deduplication_duplicate_count',
        'deduplication_failed_count',
        'deduplication_input_tokens',
        'deduplication_output_tokens',
        'deduplication_total_tokens',
        'deduplication_error_message',
        'deduplication_started_at',
        'deduplication_finished_at',
    ];

    protected function casts(): array
    {
        return [
            'discovery_run_id' => 'integer',
            'batch_number' => 'integer',

            // Extraction
            'articles_count' => 'integer',
            'events_count' => 'integer',
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'total_tokens' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',

            // Deduplication
            'deduplication_next_index' => 'integer',
            'deduplication_new_count' => 'integer',
            'deduplication_duplicate_count' => 'integer',
            'deduplication_failed_count' => 'integer',
            'deduplication_input_tokens' => 'integer',
            'deduplication_output_tokens' => 'integer',
            'deduplication_total_tokens' => 'integer',
            'deduplication_started_at' => 'datetime',
            'deduplication_finished_at' => 'datetime',
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Relationships
    |--------------------------------------------------------------------------
    */

    public function discoveryRun(): BelongsTo
    {
        return $this->belongsTo(DiscoveryRun::class);
    }

    public function sourceArticles(): BelongsToMany
    {
        return $this->belongsToMany(
            SourceArticle::class,
            'discovery_run_articles',
            'event_extraction_batch_id',
            'source_article_id'
        )->withPivot([
            'discovery_run_id',
            'created_at',
        ]);
    }

    public function geminiBackgroundRequests(): HasMany
    {
        return $this->hasMany(
            GeminiBackgroundRequest::class,
            'owner_id'
        )->where(
            'request_type',
            GeminiBackgroundRequest::TYPE_EXTRACTION
        );
    }

    public function deduplicationBackgroundRequests(): HasMany
    {
        return $this->hasMany(
            GeminiBackgroundRequest::class,
            'owner_id'
        )->where(
            'request_type',
            GeminiBackgroundRequest::TYPE_DEDUPLICATION
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Extraction status
    |--------------------------------------------------------------------------
    */

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isRunning(): bool
    {
        return $this->status === self::STATUS_RUNNING;
    }

    public function isCompleted(): bool
    {
        return $this->status === self::STATUS_COMPLETED;
    }

    public function isFailed(): bool
    {
        return $this->status === self::STATUS_FAILED;
    }

    public function isCancelled(): bool
    {
        return $this->status === self::STATUS_CANCELLED;
    }

    public function isActive(): bool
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

    /*
    |--------------------------------------------------------------------------
    | Deduplication status
    |--------------------------------------------------------------------------
    */

    public function isDeduplicationPending(): bool
    {
        return $this->deduplication_status === self::STATUS_PENDING;
    }

    public function isDeduplicationRunning(): bool
    {
        return $this->deduplication_status === self::STATUS_RUNNING;
    }

    public function isDeduplicationCompleted(): bool
    {
        return $this->deduplication_status === self::STATUS_COMPLETED;
    }

    public function isDeduplicationFailed(): bool
    {
        return $this->deduplication_status === self::STATUS_FAILED;
    }

    public function isDeduplicationCancelled(): bool
    {
        return $this->deduplication_status === self::STATUS_CANCELLED;
    }

    public function isDeduplicationActive(): bool
    {
        return in_array(
            $this->deduplication_status,
            self::ACTIVE_STATUSES,
            true
        );
    }

    public function isDeduplicationTerminal(): bool
    {
        return in_array(
            $this->deduplication_status,
            self::TERMINAL_STATUSES,
            true
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Deduplication progress
    |--------------------------------------------------------------------------
    */

    public function canStartDeduplication(): bool
    {
        return $this->isCompleted()
            && $this->isDeduplicationPending();
    }

    public function getDeduplicationProcessedCount(): int
    {
        return (int) $this->deduplication_new_count
            + (int) $this->deduplication_duplicate_count
            + (int) $this->deduplication_failed_count;
    }

    public function getDeduplicationRemainingCount(): int
    {
        return max(
            0,
            (int) $this->events_count
            - (int) $this->deduplication_next_index
        );
    }

    public function hasRemainingDeduplicationEvents(): bool
    {
        return $this->getDeduplicationRemainingCount() > 0;
    }

    /*
    |--------------------------------------------------------------------------
    | Extraction scopes
    |--------------------------------------------------------------------------
    */

    public function scopePending(Builder $query): Builder
    {
        return $query->where(
            'status',
            self::STATUS_PENDING
        );
    }

    public function scopeRunning(Builder $query): Builder
    {
        return $query->where(
            'status',
            self::STATUS_RUNNING
        );
    }

    public function scopeCompleted(Builder $query): Builder
    {
        return $query->where(
            'status',
            self::STATUS_COMPLETED
        );
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereIn(
            'status',
            self::ACTIVE_STATUSES
        );
    }

    public function scopeTerminal(Builder $query): Builder
    {
        return $query->whereIn(
            'status',
            self::TERMINAL_STATUSES
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Deduplication scopes
    |--------------------------------------------------------------------------
    */

    public function scopeDeduplicationPending(Builder $query): Builder
    {
        return $query->where(
            'deduplication_status',
            self::STATUS_PENDING
        );
    }

    public function scopeDeduplicationRunning(Builder $query): Builder
    {
        return $query->where(
            'deduplication_status',
            self::STATUS_RUNNING
        );
    }

    public function scopeDeduplicationCompleted(Builder $query): Builder
    {
        return $query->where(
            'deduplication_status',
            self::STATUS_COMPLETED
        );
    }

    public function scopeDeduplicationActive(Builder $query): Builder
    {
        return $query->whereIn(
            'deduplication_status',
            self::ACTIVE_STATUSES
        );
    }

    public function scopeDeduplicationTerminal(Builder $query): Builder
    {
        return $query->whereIn(
            'deduplication_status',
            self::TERMINAL_STATUSES
        );
    }

    public function scopeReadyForDeduplication(Builder $query): Builder
    {
        return $query
            ->where('status', self::STATUS_COMPLETED)
            ->where(
                'deduplication_status',
                self::STATUS_PENDING
            );
    }
}
