<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class DiscoveryRun extends Model
{
    protected $fillable = [
        'generation_run_id',
        'generation_profile_id',
        'source_id',
        'window_from',
        'window_to',
        'status',
        'started_at',
        'finished_at',
        'found_count',
        'accepted_count',
        'rejected_count',
        'google_search_count',
        'input_tokens',
        'output_tokens',
        'total_tokens',
        'error_message',
        'adaptive_stage',
        'crawl_diagnostics',

        // Event Processing
        'events_status',
        'events_count',
        'events_existing_count',
        'events_started_at',
        'events_finished_at',
        'events_error_message',
        'events_input_tokens',
        'events_output_tokens',
        'markets_dispatched_at',
    ];

    protected function casts(): array
    {
        return [
            'generation_run_id' => 'integer',
            'crawl_diagnostics' => 'array',
            'window_from' => 'datetime',
            'window_to' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'found_count' => 'integer',
            'accepted_count' => 'integer',
            'rejected_count' => 'integer',
            'google_search_count' => 'integer',
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'total_tokens' => 'integer',

            // Event Processing
            'events_count' => 'integer',
            'events_existing_count' => 'integer',
            'events_started_at' => 'datetime',
            'events_finished_at' => 'datetime',
            'markets_dispatched_at' => 'datetime',
            'events_input_tokens' => 'integer',
            'events_output_tokens' => 'integer',
        ];
    }

    public function generationRun(): BelongsTo
    {
        return $this->belongsTo(GenerationRun::class);
    }

    public function generationProfile(): BelongsTo
    {
        return $this->belongsTo(GenerationProfile::class);
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(Source::class);
    }

    public function sourceArticles(): BelongsToMany
    {
        return $this->belongsToMany(
            SourceArticle::class,
            'discovery_run_articles'
        )->withPivot([
            'created_at',
            'event_extraction_batch_id',
        ]);
    }

    public function sourceAnalysis(): HasOne
    {
        return $this->hasOne(DiscoverySourceAnalysis::class);
    }

    public function extractionBatches(): HasMany
    {
        return $this->hasMany(
            EventExtractionBatch::class,
            'discovery_run_id'
        );
    }

    public function events(): BelongsToMany
    {
        return $this->belongsToMany(
            Event::class,
            'discovery_run_event'
        )->withTimestamps();
    }
}
