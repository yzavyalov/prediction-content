<?php

namespace App\Services\Resolution;

use App\Models\MarketResolutionRun;
use RuntimeException;

class MarketResolutionValidationService
{
    private const MAX_SOURCES = 2;

    private const ALLOWED_STATUSES = [
        'resolved',
        'unresolved',
        'no_matching_outcome',
    ];

    public function __construct(
        private readonly MarketResolutionSourceService $sourceService
    ) {
    }

    public function validate(
        MarketResolutionRun $run,
        array $result,
        array $geminiResponse
    ): array {
        $status = $result['status'] ?? null;

        if (!in_array(
            $status,
            self::ALLOWED_STATUSES,
            true
        )) {
            throw new RuntimeException(
                'Invalid resolution status.'
            );
        }

        if (!array_key_exists(
            'winning_outcome_id',
            $result
        )) {
            throw new RuntimeException(
                'Winning outcome ID field is missing.'
            );
        }

        $winningOutcomeId = $result['winning_outcome_id'];

        $this->validateOutcome(
            $run,
            $status,
            $winningOutcomeId
        );

        $sources = $result['sources'] ?? null;

        if (!is_array($sources) || !array_is_list($sources)) {
            throw new RuntimeException(
                'Resolution sources must be a list.'
            );
        }

        if (count($sources) > self::MAX_SOURCES) {
            throw new RuntimeException(
                'Resolution contains more than two sources.'
            );
        }

        $requiresSources = in_array(
            $status,
            ['resolved', 'no_matching_outcome'],
            true
        );

        if ($requiresSources && $sources === []) {
            throw new RuntimeException(
                'Confirmed resolution requires at least one source.'
            );
        }

        $hasGoogleSearch = $this->hasGoogleSearch(
            $geminiResponse
        );

        // Google Search is required for confirmed resolutions
        // and for any response containing source URLs.
        // Unresolved responses without sources may skip search.
        if (
            !$hasGoogleSearch
            && ($requiresSources || $sources !== [])
        ) {
            throw new RuntimeException(
                'Google Search usage was not confirmed.'
            );
        }

        $groundedSources = $this->extractGroundedSources(
            $geminiResponse
        );

        $validatedSources = $this->validateSources(
            $sources,
            $groundedSources,
            $hasGoogleSearch
        );

        if ($requiresSources && $validatedSources === []) {
            throw new RuntimeException(
                'Confirmed resolution has no validated sources.'
            );
        }

        return [
            'status' => $status,
            'winning_outcome_id' => $winningOutcomeId,
            'sources' => $validatedSources,
        ];
    }

    private function validateOutcome(
        MarketResolutionRun $run,
        string $status,
        mixed $winningOutcomeId
    ): void {
        if ($status !== 'resolved') {
            if ($winningOutcomeId !== null) {
                throw new RuntimeException(
                    'Only resolved markets may have a winning outcome.'
                );
            }

            return;
        }

        if (
            !is_int($winningOutcomeId)
            || $winningOutcomeId <= 0
        ) {
            throw new RuntimeException(
                'Winning outcome ID must be a positive integer.'
            );
        }

        if (!$run->hasOutcome($winningOutcomeId)) {
            throw new RuntimeException(
                'Winning outcome ID does not exist in market data.'
            );
        }
    }

    private function hasGoogleSearch(
        array $response
    ): bool {
        $hasSearchResult = false;

        foreach (($response['steps'] ?? []) as $step) {
            if (!is_array($step)) {
                continue;
            }

            if (
                ($step['type'] ?? null)
                !== 'google_search_result'
            ) {
                continue;
            }

            $hasSearchResult = true;

            if (
                ($step['is_error'] ?? null) === false
                && !empty($step['result'])
            ) {
                return true;
            }
        }

        // If search results exist but all failed,
        // usage counters alone are not sufficient.
        if ($hasSearchResult) {
            return false;
        }

        // Compatibility with older API responses.
        foreach (
        ($response['usage']['grounding_tool_count'] ?? [])
            as $tool
        ) {
            if (!is_array($tool)) {
                continue;
            }

            if (
                ($tool['type'] ?? null) === 'google_search'
                && (int) ($tool['count'] ?? 0) > 0
            ) {
                return true;
            }
        }

        return false;
    }

    private function extractGroundedSources(
        array $response
    ): array {
        $sources = [];

        // Response-level grounding metadata.
        $this->collectGroundingMetadata(
            $response,
            $sources
        );

        // Legacy Interactions API.
        foreach (($response['outputs'] ?? []) as $output) {
            if (!is_array($output)) {
                continue;
            }

            $this->collectAnnotations(
                $output,
                $sources
            );

            $this->collectGroundingMetadata(
                $output,
                $sources
            );
        }

        // Current Interactions API.
        foreach (($response['steps'] ?? []) as $step) {
            if (!is_array($step)) {
                continue;
            }

            if (
                ($step['type'] ?? null) !== 'model_output'
                && ($step['type'] ?? null) !== 'google_search_result'
            ) {
                continue;
            }

            if (
                ($step['type'] ?? null) === 'google_search_result'
                && ($step['is_error'] ?? false)
            ) {
                continue;
            }

            $this->collectAnnotations(
                $step,
                $sources
            );

            $this->collectGroundingMetadata(
                $step,
                $sources
            );

            foreach (($step['content'] ?? []) as $content) {
                if (!is_array($content)) {
                    continue;
                }

                $this->collectAnnotations(
                    $content,
                    $sources
                );

                $this->collectGroundingMetadata(
                    $content,
                    $sources
                );
            }

            foreach (($step['result'] ?? []) as $item) {
                if (!is_array($item)) {
                    continue;
                }

                $this->collectAnnotations(
                    $item,
                    $sources
                );

                $this->collectGroundingMetadata(
                    $item,
                    $sources
                );
            }
        }

        return $sources;
    }

    private function collectAnnotations(
        array $node,
        array &$sources
    ): void {
        foreach (($node['annotations'] ?? []) as $annotation) {
            if (!is_array($annotation)) {
                continue;
            }

            if (
                ($annotation['type'] ?? null)
                !== 'url_citation'
            ) {
                continue;
            }

            $this->addGroundedSource(
                $sources,
                $annotation['url'] ?? null
            );
        }
    }

    private function collectGroundingMetadata(
        array $node,
        array &$sources
    ): void {
        $metadata = $node['groundingMetadata']
            ?? $node['grounding_metadata']
            ?? [];

        if (!is_array($metadata)) {
            return;
        }

        $chunks = $metadata['groundingChunks']
            ?? $metadata['grounding_chunks']
            ?? [];

        foreach ($chunks as $chunk) {
            if (!is_array($chunk)) {
                continue;
            }

            $web = $chunk['web'] ?? null;

            if (!is_array($web)) {
                continue;
            }

            $this->addGroundedSource(
                $sources,
                $web['uri'] ?? $web['url'] ?? null
            );
        }
    }

    private function addGroundedSource(
        array &$sources,
        mixed $url
    ): void {
        if (!is_string($url)) {
            return;
        }

        try {
            $normalized = $this->sourceService
                ->normalizeUrl($url);
        } catch (RuntimeException) {
            return;
        }

        $sources[$normalized] = trim($url);
    }

    private function validateSources(
        array $sources,
        array $groundedSources,
        bool $hasGoogleSearch
    ): array {
        // Unresolved responses may contain no sources
        // and may be generated without Google Search.
        if ($sources === []) {
            return [];
        }

        // Any supplied source URLs require confirmed search usage.
        if (!$hasGoogleSearch) {
            throw new RuntimeException(
                'Google Search usage was not confirmed.'
            );
        }

        $validated = [];

        foreach ($sources as $source) {
            $url = $this->sourceService
                ->extractSourceUrl($source);

            $normalized = $this->sourceService
                ->normalizeUrl($url);

            // Prefer explicitly confirmed grounding metadata.
            if (isset($groundedSources[$normalized])) {
                $validated[] = $groundedSources[$normalized];

                continue;
            }

            // Accept valid source URLs returned by Gemini
            // when separate grounding metadata is unavailable.
            if ($groundedSources === []) {
                $validated[] = $url;

                continue;
            }

            throw new RuntimeException(
                'Source URL is not confirmed by Gemini grounding metadata.'
            );
        }

        // Convert Google redirects to direct URLs,
        // validate final URLs and remove duplicates.
        return $this->sourceService->resolveSources(
            $validated
        );
    }
}
