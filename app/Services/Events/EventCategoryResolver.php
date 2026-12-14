<?php

namespace App\Services\Events;

use App\Models\Category;
use App\Models\DiscoveryRun;
use App\Models\GenerationRun;
use RuntimeException;

class EventCategoryResolver
{
    public function resolve(
        DiscoveryRun $discoveryRun,
        array $eventData
    ): int {
        $generationRun = GenerationRun::query()
            ->findOrFail(
                $discoveryRun->generation_run_id
            );

        $sourceSettings = collect(
            $generationRun->source_settings['sources'] ?? []
        )->firstWhere(
            'source_id',
            $discoveryRun->source_id
        );

        if (!is_array($sourceSettings)) {
            throw new RuntimeException(
                'Source settings not found in generation snapshot.'
            );
        }

        $categoryIds = $sourceSettings['category_ids'] ?? [];

        if (
            !is_array($categoryIds)
            || $categoryIds === []
        ) {
            throw new RuntimeException(
                'Source has no configured categories.'
            );
        }

        /*
         * Current strategy:
         * Use the first category from the source snapshot.
         *
         * Future strategies may analyze eventData,
         * select another existing category,
         * or create a new category.
         */

        $categoryId = (int) reset($categoryIds);

        if (
            $categoryId <= 0
            || !Category::query()
                ->whereKey($categoryId)
                ->exists()
        ) {
            throw new RuntimeException(
                'Source category does not exist.'
            );
        }

        return $categoryId;
    }
}
