<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MarketGenerationRun extends Model
{
    protected $fillable = [
        'event_id',
        'generation_run_id',
        'status',
        'markets_count',
        'input_tokens',
        'output_tokens',
        'error_message',
        'started_at',
        'finished_at',
        'gemini_interaction_id',
        'gemini_stage',
        'gemini_started_at',
        'gemini_last_checked_at',
        'gemini_first_response',
        'gemini_first_usage',
    ];

    protected function casts(): array
    {
        return [
            'event_id' => 'integer',
            'generation_run_id' => 'integer',
            'markets_count' => 'integer',
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'gemini_started_at' => 'datetime',
            'gemini_last_checked_at' => 'datetime',
            'gemini_first_response' => 'array',
            'gemini_first_usage' => 'array',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function generationRun(): BelongsTo
    {
        return $this->belongsTo(GenerationRun::class);
    }

    public function generationRuns(): BelongsToMany
    {
        return $this->belongsToMany(
            GenerationRun::class,
            'generation_run_market_generation_run'
        )->withTimestamps();
    }

    public function geminiBackgroundRequests(): HasMany
    {
        return $this->hasMany(
            GeminiBackgroundRequest::class,
            'owner_id'
        )->where(
            'request_type',
            GeminiBackgroundRequest::TYPE_GENERATION
        );
    }
}
