<?php

namespace App\Services\Generation;

use App\Models\GenerationProfile;
use App\Models\Source;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

class GenerationSourceSelector
{
    public function select(GenerationProfile $profile): Collection
    {
        $profile->load('sources');

        $sourceIds = $profile->sources
            ->pluck('id')
            ->all();

        return Source::query()
            ->where('status', 'active')

            /*
             * Source must have an active language.
             */
            ->whereHas('language', function (Builder $query) {
                $query->where('is_active', true);
            })

            /*
             * Source must have at least one active category.
             */
            ->whereHas('categories', function (Builder $query) {
                $query->where('categories.is_active', true);
            })

            /*
             * Source must have at least one active country,
             * directly or through an active country group.
             */
            ->where(function (Builder $query) {
                $query->whereHas(
                    'countries',
                    function (Builder $countryQuery) {
                        $countryQuery
                            ->where('countries.is_active', true);
                    }
                );

                $query->orWhereHas(
                    'countryGroups',
                    function (Builder $groupQuery) {
                        $groupQuery
                            ->where('country_groups.is_active', true)
                            ->whereHas(
                                'countries',
                                function (Builder $countryQuery) {
                                    $countryQuery
                                        ->where('countries.is_active', true);
                                }
                            );
                    }
                );
            })

            /*
             * Empty profile sources means all active sources.
             * Otherwise use only explicitly selected sources.
             */
            ->when(
                !empty($sourceIds),
                function (Builder $query) use ($sourceIds) {
                    $query->whereIn('sources.id', $sourceIds);
                }
            )

            /*
             * Load source settings for inheritance.
             */
            ->with([
                'language',

                'categories' => function ($query) {
                    $query->where('categories.is_active', true);
                },

                'countries' => function ($query) {
                    $query->where('countries.is_active', true);
                },

                'countryGroups' => function ($query) {
                    $query
                        ->where('country_groups.is_active', true)
                        ->whereHas(
                            'countries',
                            function (Builder $countryQuery) {
                                $countryQuery
                                    ->where('countries.is_active', true);
                            }
                        );
                },

                'countryGroups.countries' => function ($query) {
                    $query->where('countries.is_active', true);
                },
            ])

            ->orderByDesc('priority')
            ->orderBy('name')
            ->get();
    }
}
