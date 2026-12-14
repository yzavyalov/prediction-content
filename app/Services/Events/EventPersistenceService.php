<?php

namespace App\Services\Events;

use App\Models\DiscoveryRun;
use App\Models\Event;
use App\Models\EventExtractionBatch;
use App\Models\GenerationRun;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

class EventPersistenceService
{
    public function __construct(
        private readonly EventDeduplicationKey $deduplicationKey,
        private readonly EventCategoryResolver $categoryResolver,
    ) {
    }

    /*
    |--------------------------------------------------------------------------
    | Persist one deduplicated event
    |--------------------------------------------------------------------------
    */

    public function persist(
        EventExtractionBatch $batch,
        array $eventData,
        array $decision
    ): array {
        $this->validateDecision($decision);

        return DB::transaction(
            function () use (
                $batch,
                $eventData,
                $decision
            ) {
                $lockedBatch = EventExtractionBatch::query()
                    ->lockForUpdate()
                    ->findOrFail($batch->id);

                if (
                    !$lockedBatch->isCompleted()
                    || !$lockedBatch->isDeduplicationRunning()
                ) {
                    throw new RuntimeException(
                        'Extraction batch is not available for event persistence.'
                    );
                }

                $run = DiscoveryRun::query()
                    ->findOrFail(
                        $lockedBatch->discovery_run_id
                    );

                /*
                 * Only articles assigned to this extraction
                 * batch may be attached to the event.
                 */

                $allowedArticleIds = $run->sourceArticles()
                    ->wherePivot(
                        'event_extraction_batch_id',
                        $lockedBatch->id
                    )
                    ->pluck('source_articles.id')
                    ->map(fn ($id) => (int) $id)
                    ->all();

                $allowedArticleIds = array_fill_keys(
                    $allowedArticleIds,
                    true
                );

                $this->validateEvent(
                    $eventData,
                    $allowedArticleIds
                );

                $data = $this->prepareEvent($eventData, $decision);

                /*
                 * Existing events retain their original
                 * category, locale and event data.
                 */

                $result = $this->findOrCreateEvent($run, $data);
                $event = $result['event'];
                $created = $result['created'];

                /*
                 * Attach supporting articles without
                 * removing previously saved references.
                 */

                $attached = $event->sourceArticles()
                    ->syncWithoutDetaching(
                        $data['article_ids']
                    );

                /*
                 * Link the canonical event to the current
                 * Discovery Run.
                 */

                $run->events()->syncWithoutDetaching([
                    $event->id,
                ]);

                return [
                    'event' => $event,

                    'created' => $created,

                    'created_count' =>
                        $created ? 1 : 0,

                    'existing_count' =>
                        $created ? 0 : 1,

                    'attached_articles_count' =>
                        count($attached['attached'] ?? []),
                ];
            },
            3
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Find or create a canonical event
    |--------------------------------------------------------------------------
    */

    private function findOrCreateEvent(
        DiscoveryRun $run,
        array $data
    ): array {
        $key = $data['deduplication_key'];
        if ($key !== null) {
            $candidates = Event::query()->where('deduplication_key', $key)->lockForUpdate()->get();
            $incoming = $data['identity'];
            $incoming['event_date'] ??= $data['event_date'];
            $compatible = $candidates->filter(function (Event $event) use ($incoming) {
                $existing = $event->metadata['canonical_identity'] ?? [];
                $existing['event_date'] ??= $event->event_date?->format('Y-m-d');
                return $this->identitiesCompatible($existing, $incoming);
            });
            if ($compatible->count() === 1) {
                $event = $compatible->first();
                $metadata = $event->metadata ?? [];
                $identity = $metadata['canonical_identity'] ?? [];
                $identity['event_date'] ??= $event->event_date?->format('Y-m-d');
                foreach (['event_date', 'location'] as $field) {
                    $identity[$field] ??= $incoming[$field] ?? null;
                }
                $metadata['canonical_identity'] = $identity;
                $event->metadata = $metadata;
                if ($event->event_date === null && $identity['event_date'] !== null) {
                    $event->event_date = $identity['event_date'];
                }
                if ($event->isDirty()) {
                    $event->save();
                }
                return ['event' => $event, 'created' => false];
            }
        }
        $attributes = [
            'category_id' => $this->categoryResolver->resolve($run, $data),
            'title' => $data['title'],
            'description' => $data['description'],
            'status' => 'draft',
            'event_type' => $data['event_type'],
            'event_date' => $data['event_date'] ?? $data['identity']['event_date'],
            'event_at' => $data['event_at'],
            'source_locale' => $this->resolveSourceLocale($run),
            'metadata' => ['canonical_identity' => $data['identity'], 'identity_version' => 2],
        ];
        $event = Event::query()->create($attributes + ['deduplication_key' => $key]);
        return ['event' => $event, 'created' => $event->wasRecentlyCreated];
    }

    public function identitiesCompatible(array $existing, array $incoming): bool
    {
        foreach (['event_date', 'location'] as $field) {
            $old = $existing[$field] ?? null;
            $new = $incoming[$field] ?? null;
            if ($old !== null && $new !== null && $old !== $new) {
                return false;
            }
        }
        return true;
    }

    /*
    |--------------------------------------------------------------------------
    | Resolve source locale from generation snapshot
    |--------------------------------------------------------------------------
    */

    private function resolveSourceLocale(
        DiscoveryRun $run
    ): string {
        if ($run->generation_run_id === null) {
            throw new RuntimeException(
                'Discovery Run has no parent Generation Run.'
            );
        }

        $generation = GenerationRun::query()
            ->findOrFail($run->generation_run_id);

        $settings = collect(
            $generation->source_settings['sources'] ?? []
        )->firstWhere(
            'source_id',
            $run->source_id
        );

        if (!is_array($settings)) {
            throw new RuntimeException(
                'Source settings snapshot is missing.'
            );
        }

        $locale = $settings['language'] ?? null;

        if (
            !is_string($locale)
            || trim($locale) === ''
        ) {
            throw new RuntimeException(
                'Source locale is missing from generation snapshot.'
            );
        }

        return trim($locale);
    }

    /*
    |--------------------------------------------------------------------------
    | Prepare normalized event data
    |--------------------------------------------------------------------------
    */

    private function prepareEvent(
        array $data, array $decision
    ): array {
        $title = trim($data['title']);

        $description = trim(
            $data['description']
        );

        $eventAt = $data['event_at'] !== null
            ? CarbonImmutable::parse($data['event_at'])
                ->utc()
                ->toIso8601String()
            : null;

        $eventDate = $data['event_date'];

        $identity = $this->deduplicationKey->normalize($decision['identity']);
        $key = $this->deduplicationKey->make($identity);
        if ($key !== ($decision['key'] ?? null)) {
            throw new RuntimeException('Identity key mismatch.');
        }

        return [
            'title' => $title,

            'description' => $description,

            'event_type' => $data['event_type'],

            'event_date' => $eventDate,

            'event_at' => $eventAt,

            'article_ids' => array_values(
                array_unique($data['article_ids'])
            ),

            'deduplication_key' => $key,
            'identity' => $identity,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Validate deduplication decision
    |--------------------------------------------------------------------------
    */

    private function validateDecision(
        array $decision
    ): void {
        $type = $decision['decision'] ?? null;

        if ($type === 'uncertain') {
            throw new RuntimeException(
                'Uncertain event cannot be persisted.'
            );
        }

        if (!in_array(
            $type,
            ['new', 'existing'],
            true
        )) {
            throw new InvalidArgumentException(
                'Invalid event deduplication decision.'
            );
        }

        if (!array_key_exists(
            'event_id',
            $decision
        )) {
            throw new InvalidArgumentException(
                'Deduplication decision has no event_id field.'
            );
        }

        $reason = $decision['reason'] ?? null;

        if (
            !is_string($reason)
            || trim($reason) === ''
        ) {
            throw new InvalidArgumentException(
                'Deduplication decision has no explanation.'
            );
        }

        $eventId = $decision['event_id'];

        if ($type === 'new') {
            if ($eventId !== null) {
                throw new InvalidArgumentException(
                    'New event must not have a target ID.'
                );
            }

            return;
        }

        if (
            !is_int($eventId)
            || $eventId <= 0
        ) {
            throw new InvalidArgumentException(
                'Invalid existing event ID.'
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Validate event data
    |--------------------------------------------------------------------------
    */

    private function validateEvent(
        mixed $data,
        array $allowedArticleIds
    ): void {
        if (
            !is_array($data)
            || !is_string($data['title'] ?? null)
            || trim($data['title']) === ''
            || mb_strlen(trim($data['title'])) > 500
            || !is_string($data['description'] ?? null)
            || !array_key_exists('event_at', $data)
            || (
                $data['event_at'] !== null
                && !is_string($data['event_at'])
            )
            || !isset($data['article_ids'])
            || !is_array($data['article_ids'])
            || !array_is_list($data['article_ids'])
            || $data['article_ids'] === []
        ) {
            throw new InvalidArgumentException(
                'Invalid event data.'
            );
        }

        if (
            !isset($data['event_type'])
            || !in_array(
                $data['event_type'],
                ['future', 'ongoing', 'observed'],
                true
            )
        ) {
            throw new InvalidArgumentException(
                'Invalid event_type.'
            );
        }

        if (
            !array_key_exists('event_date', $data)
            || (
                $data['event_date'] !== null
                && !is_string($data['event_date'])
            )
        ) {
            throw new InvalidArgumentException(
                'Invalid event_date.'
            );
        }

        if ($data['event_date'] !== null) {
            if (
                !preg_match(
                    '/^\d{4}-\d{2}-\d{2}$/',
                    $data['event_date']
                )
            ) {
                throw new InvalidArgumentException(
                    'event_date must use YYYY-MM-DD format.'
                );
            }

            [$year, $month, $day] = array_map(
                'intval',
                explode('-', $data['event_date'])
            );

            if (!checkdate($month, $day, $year)) {
                throw new InvalidArgumentException(
                    'Invalid event_date calendar date.'
                );
            }
        }

        foreach ($data['article_ids'] as $articleId) {
            if (
                !is_int($articleId)
                || !isset($allowedArticleIds[$articleId])
            ) {
                throw new RuntimeException(
                    'Event references an article outside this Extraction Batch.'
                );
            }
        }

        if ($data['event_at'] !== null) {
            if (
                !preg_match(
                    '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/',
                    $data['event_at']
                )
            ) {
                throw new InvalidArgumentException(
                    'event_at must be ISO 8601 with timezone.'
                );
            }

            try {
                $eventAt = CarbonImmutable::parse(
                    $data['event_at']
                );
            } catch (\Throwable $e) {
                throw new InvalidArgumentException(
                    'Invalid event_at timestamp.',
                    previous: $e
                );
            }

            if (
                $data['event_date'] !== null
                && $eventAt->format('Y-m-d')
                !== $data['event_date']
            ) {
                throw new InvalidArgumentException(
                    'event_date does not match event_at local date.'
                );
            }
        }

    }
}
