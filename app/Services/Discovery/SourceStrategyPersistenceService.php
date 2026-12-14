<?php

namespace App\Services\Discovery;

use App\Models\Source;
use App\Models\SourceDiscoveryStrategy;
use Illuminate\Support\Facades\DB;

class SourceStrategyPersistenceService
{
    public function persist(
        Source $source,
        array $strategies
    ): array {
        return DB::transaction(function () use (
            $source,
            $strategies
        ): array {
            $ids = [];

            foreach ($strategies as $strategy) {
                $key = $this->buildStrategyKey(
                    $strategy
                );

                // Reuse existing entry points even when legacy configuration differs.
                $record = SourceDiscoveryStrategy::query()
                    ->where('source_id', $source->id)
                    ->where('type', $strategy['type'])
                    ->where('url', $strategy['url'])
                    ->orderByRaw("CASE WHEN status = 'disabled' THEN 0 WHEN origin = 'manual' THEN 1 WHEN status = 'active' THEN 2 ELSE 3 END")
                    ->orderBy('id')->lockForUpdate()->first();
                $record ??= SourceDiscoveryStrategy::query()
                    ->firstOrCreate(
                        [
                            'source_id' => $source->id,
                            'strategy_key' => $key,
                        ],
                        [
                            'type' => $strategy['type'],
                            'url' => $strategy['url'],
                            'configuration' => $strategy['configuration'],
                            'role' => $strategy['role']
                                ?? SourceDiscoveryStrategy::ROLE_UNKNOWN,
                            'research_evidence' => $strategy['research_evidence']
                                ?? null,
                            'origin' => 'gemini',
                            'status' => SourceDiscoveryStrategy::STATUS_PENDING,
                            'priority' => $strategy['priority'] ?? 50,
                        ]
                    );

                if (!$record->wasRecentlyCreated) {
                    $record = SourceDiscoveryStrategy::query()
                        ->lockForUpdate()
                        ->findOrFail($record->id);

                    $this->updateExisting(
                        $record,
                        $strategy
                    );
                }

                $ids[] = $record->id;
            }

            return array_values(
                array_unique($ids)
            );
        });
    }

    private function buildStrategyKey(
        array $strategy
    ): string {
        return hash(
            'sha256',
            json_encode(
                [
                    $strategy['type'],
                    $strategy['url'],
                    $strategy['configuration'],
                ],
                JSON_THROW_ON_ERROR
            )
        );
    }

    private function updateExisting(
        SourceDiscoveryStrategy $record,
        array $strategy
    ): void {
        /*
         * Disabled and manually managed strategies
         * must not be modified by Gemini research.
         */
        if (
            $record->status === SourceDiscoveryStrategy::STATUS_DISABLED
            || $record->origin === 'manual'
        ) {
            return;
        }

        $record->priority = $strategy['priority'] ?? $record->priority;
        $previousEvidence = $record->research_evidence ?? [];

        $incomingEvidence = $strategy['research_evidence'] ?? [];

        $mergedEvidence = $this->mergeResearchEvidence(
            $previousEvidence,
            $incomingEvidence
        );

        $role = $strategy['role']
            ?? SourceDiscoveryStrategy::ROLE_UNKNOWN;

        if (
            $role !== SourceDiscoveryStrategy::ROLE_UNKNOWN
            && in_array(
                $role,
                SourceDiscoveryStrategy::ROLES,
                true
            )
        ) {
            $record->role = $role;
        }

        if ($mergedEvidence !== $previousEvidence) {
            $record->research_evidence = $mergedEvidence;
        }

        /*
         * Failed strategies remain failed until
         * the PHP verification service determines
         * that another attempt is justified.
         *
         * Gemini evidence alone is not sufficient
         * to reset verification status.
         */

        if ($record->isDirty()) {
            $record->save();
        }
    }

    private function mergeResearchEvidence(
        array $previous,
        array $incoming
    ): array {
        $result = $previous;

        foreach ([
                     'response_format',
                     'rendering',
                     'coverage',
                     'evidence_type',
                 ] as $field) {
            $value = $incoming[$field] ?? null;

            if (
                is_string($value)
                && $value !== ''
                && $value !== 'unknown'
            ) {
                $result[$field] = $value;
            } elseif (!array_key_exists($field, $result)) {
                $result[$field] = 'unknown';
            }
        }

        foreach ([
                     'verified_facts',
                     'requires_verification',
                 ] as $field) {
            $result[$field] = $this->mergeTextLists(
                $previous[$field] ?? [],
                $incoming[$field] ?? []
            );
        }

        $result['extraction'] = $this->mergeExtraction(
            $previous['extraction'] ?? [],
            $incoming['extraction'] ?? []
        );

        return $result;
    }

    private function mergeExtraction(
        array $previous,
        array $incoming
    ): array {
        if ($incoming === []) {
            return $previous;
        }

        if ($previous === []) {
            return $incoming;
        }

        if (
            array_is_list($previous)
            && array_is_list($incoming)
        ) {
            return $this->mergeTextLists(
                $previous,
                $incoming
            );
        }

        if (
            !array_is_list($previous)
            && !array_is_list($incoming)
        ) {
            return array_replace(
                $previous,
                $incoming
            );
        }

        /*
         * If the research format changes,
         * retain the latest non-empty findings.
         */
        return $incoming;
    }

    private function mergeTextLists(
        array $previous,
        array $incoming
    ): array {
        $result = [];

        foreach (
            array_merge($previous, $incoming)
            as $value
        ) {
            if (!is_string($value)) {
                continue;
            }

            $value = trim($value);

            if ($value !== '') {
                $result[] = $value;
            }
        }

        return array_values(
            array_unique($result)
        );
    }
}
