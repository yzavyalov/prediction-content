<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Builder;

class SourceDiscoveryStrategy extends Model
{
    public const TYPES = [
        'rss',
        'atom',
        'sitemap',
        'news_sitemap',
        'chronological_listing',
        'category_listing',
        'pagination',
        'date_archive',
        'public_api',
        'search_listing',
    ];

    public const ORIGINS = [
        'universal',
        'gemini',
        'manual',
    ];

    public const STATUS_PENDING = 'pending';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_FAILED = 'failed';

    public const STATUS_DISABLED = 'disabled';

    public const ROLE_PRIMARY = 'primary';

    public const ROLE_FALLBACK = 'fallback';

    public const ROLE_SUPPLEMENTARY = 'supplementary';

    public const ROLE_UNKNOWN = 'unknown';

    public const ROLES = [
        self::ROLE_PRIMARY,
        self::ROLE_FALLBACK,
        self::ROLE_SUPPLEMENTARY,
        self::ROLE_UNKNOWN,
    ];

    public const RESPONSE_FORMATS = [
        'html',
        'xml',
        'json',
        'unknown',
    ];

    public const RENDERING_TYPES = [
        'ssr',
        'csr',
        'hybrid',
        'unknown',
    ];

    public const SORT_ORDERS = [
        'newest_first',
        'oldest_first',
        'unknown',
    ];

    public const COVERAGE_POTENTIALLY_FULL = 'potentially_full';

    public const COVERAGE_PARTIAL = 'partial';

    public const COVERAGE_NONE = 'none';

    public const COVERAGE_UNKNOWN = 'unknown';

    public const COVERAGE_ASSESSMENTS = [
        self::COVERAGE_POTENTIALLY_FULL,
        self::COVERAGE_PARTIAL,
        self::COVERAGE_NONE,
        self::COVERAGE_UNKNOWN,
    ];

    public const EVIDENCE_TYPES = [
        'observed_in_search',
        'retrieved_and_confirmed',
        'previously_verified_by_crawler',
        'previously_failed',
        'unknown',
    ];

    protected $fillable = [
        'source_id',
        'type',
        'url',
        'strategy_key',
        'configuration',
        'research_evidence',
        'verification_results',
        'role',
        'status',
        'origin',
        'priority',
        'success_count',
        'failure_count',
        'articles_found_count',
        'last_checked_at',
        'last_success_at',
        'last_error',
    ];

    protected $attributes = [
        'status' => self::STATUS_PENDING,
        'role' => self::ROLE_UNKNOWN,
        'priority' => 50,
    ];

    protected function casts(): array
    {
        return [
            'configuration' => 'array',
            'research_evidence' => 'array',
            'verification_results' => 'array',

            'priority' => 'integer',
            'success_count' => 'integer',
            'failure_count' => 'integer',
            'articles_found_count' => 'integer',

            'last_checked_at' => 'datetime',
            'last_success_at' => 'datetime',
        ];
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(Source::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where(
            'status',
            self::STATUS_ACTIVE
        );
    }

    public function scopePrimary(Builder $query): Builder
    {
        return $query->where(
            'role',
            self::ROLE_PRIMARY
        );
    }

    public function scopeFallback(Builder $query): Builder
    {
        return $query->where(
            'role',
            self::ROLE_FALLBACK
        );
    }

    public function scopeSupplementary(Builder $query): Builder
    {
        return $query->where(
            'role',
            self::ROLE_SUPPLEMENTARY
        );
    }
}
