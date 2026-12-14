<?php

namespace App\Services\Discovery;

use App\Models\Source;
use App\Models\SourceDiscoveryStrategy;
use InvalidArgumentException;

class SourceStrategyValidationService
{
    public function __construct(
        private readonly ListingParserService $listingParser
    ) {
    }

    public function validate(
        Source $source,
        array $response
    ): array {
        $items = $response['strategies'] ?? null;

        if (!is_array($items) || !array_is_list($items)) {
            throw new InvalidArgumentException(
                'Invalid strategies response.'
            );
        }

        $strategies = [];
        $rejectedReasons = [];
        $researchEvidence = [];
        $seen = [];

        foreach ($items as $index => $item) {
            try {
                if (!is_array($item)) {
                    throw new InvalidArgumentException(
                        'Invalid strategy.'
                    );
                }

                if (count($item) !== 2 || !array_key_exists('type', $item) || !array_key_exists('url', $item)) {
                    throw new InvalidArgumentException('Expected only type and url.');
                }
                $strategy = $this->normalize(
                    $source,
                    $item
                );

                $key = $strategy['type'] . '|' . $strategy['url'];
                if (isset($seen[$key])) continue;
                $seen[$key] = true;
                $strategy['priority'] = max(1, 100000 - $index);
                $strategies[] = $strategy;

                $researchEvidence[] = array_merge(
                    [
                        'type' => $strategy['type'],
                        'url' => $strategy['url'],
                        'role' => $strategy['role'],
                    ],
                    $strategy['research_evidence']
                );

            } catch (InvalidArgumentException $exception) {
                $rejectedReasons[] = [
                    'index' => $index,
                    'reason' => $exception->getMessage(),
                ];
            }
        }

        return [
            'strategies' => $strategies,
            'rejected_count' => count($rejectedReasons),
            'rejected_reasons' => $rejectedReasons,
            'research_evidence' => $researchEvidence,
        ];
    }

    private function normalize(
        Source $source,
        array $item
    ): array {
        $type = $item['type'] ?? null;

        if (
            !is_string($type)
            || !in_array(
                $type,
                SourceDiscoveryStrategy::TYPES,
                true
            )
            || $type === 'public_api'
        ) {
            throw new InvalidArgumentException(
                'Unsupported strategy type.'
            );
        }

        $url = $this->normalizeUrl(
            $source,
            $item['url'] ?? null,
            $type
        );

        $configuration = $this->normalizeConfiguration(
            $type,
            $item['configuration'] ?? []
        );

        $role = $this->normalizeEnum(
            $item['role'] ?? null,
            SourceDiscoveryStrategy::ROLES,
            SourceDiscoveryStrategy::ROLE_UNKNOWN
        );

        return [
            'type' => $type,
            'url' => $url,
            'configuration' => $configuration,
            'role' => $role,
            'research_evidence' =>
                $this->normalizeResearchEvidence($item),
        ];
    }

    private function normalizeUrl(
        Source $source,
        mixed $value,
        string $type
    ): string {
        if (!is_string($value)) {
            throw new InvalidArgumentException(
                'Invalid strategy URL.'
            );
        }

        $url = trim($value);
        if (preg_match('~^\[[^\]\r\n]+\]\((https?://[^\s]+)\)$~D', $url, $match)) {
            $url = $match[1];
        }

        if (
            $url === ''
            || strlen($url) > 2048
            || str_contains($url, '\\')
            || preg_match('/[\x00-\x20\x7F]/', $url)
            || !filter_var($url, FILTER_VALIDATE_URL)
        ) {
            throw new InvalidArgumentException(
                'Invalid strategy URL.'
            );
        }

        $parts = parse_url($url);

        if (
            !is_array($parts)
            || strtolower($parts['scheme'] ?? '') !== 'https'
            || empty($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['fragment'])
            || (
                isset($parts['port'])
                && $parts['port'] !== 443
            )
        ) {
            throw new InvalidArgumentException(
                'Unsupported strategy URL.'
            );
        }

        $domain = SourceUrlScope::domain((string) $source->domain);
        $host = strtolower($parts['host']);
        if (!in_array($host, [$domain, 'www.' . $domain], true)
            && (!in_array($type, ['rss', 'atom'], true)
                || SourceUrlScope::feedDomain($domain, $url) === null)) {
            throw new InvalidArgumentException('Strategy URL belongs to another domain or unapproved external feed host.');
        }

        return $url;
    }

    private function normalizeConfiguration(
        string $type,
        mixed $configuration
    ): array {
        if (in_array(
            $type,
            ['rss', 'atom', 'sitemap', 'news_sitemap'],
            true
        )) {
            return [];
        }

        if (!is_array($configuration)) {
            throw new InvalidArgumentException(
                'Invalid strategy configuration.'
            );
        }

        $result = [];

        foreach ([
                     'article_link_selector',
                     'date_selector',
                     'content_selector',
                 ] as $field) {
            $value = $configuration[$field] ?? null;

            if ($value !== null) {
                $result[$field] =
                    $this->normalizeSelector($value);
            }
        }

        if (array_key_exists('pagination', $configuration)) {
            $result['pagination'] =
                $this->normalizePagination(
                    $configuration['pagination']
                );
        }

        return $result;
    }

    private function normalizePagination(
        mixed $pagination
    ): array {
        if ($pagination === null) {
            $pagination = [];
        }

        if (!is_array($pagination)) {
            throw new InvalidArgumentException(
                'Invalid pagination configuration.'
            );
        }

        $type = $pagination['type'] ?? null;

        if (!in_array(
            $type,
            [
                null,
                'none',
                'next_page_link',
                'query_parameter',
            ],
            true
        )) {
            throw new InvalidArgumentException(
                'Unsupported pagination type.'
            );
        }

        $selector = $pagination['selector'] ?? null;

        if ($selector !== null) {
            $selector = $this->normalizeSelector(
                $selector
            );
        }

        $parameter = $pagination['parameter'] ?? null;

        if (
            $parameter !== null
            && (
                !is_string($parameter)
                || !preg_match(
                    '/^[a-zA-Z0-9_-]{1,64}$/D',
                    $parameter
                )
            )
        ) {
            throw new InvalidArgumentException(
                'Invalid pagination parameter.'
            );
        }

        $startPage = $pagination['start_page'] ?? null;

        if (
            $startPage !== null
            && (
                !is_int($startPage)
                || $startPage < 0
                || $startPage > 1000000
            )
        ) {
            throw new InvalidArgumentException(
                'Invalid pagination start page.'
            );
        }

        $sort = $this->normalizeEnum(
            $pagination['sort'] ?? null,
            ['newest_first', 'unknown'],
            'unknown'
        );

        return [
            'type' => $type,
            'selector' => $selector,
            'parameter' => $parameter,
            'start_page' => $startPage,
            'sort' => $sort,
        ];
    }

    private function normalizeSelector(
        mixed $selector
    ): string {
        if (
            !is_string($selector)
            || trim($selector) === ''
            || $this->listingParser->compile(
                trim($selector)
            ) === null
        ) {
            throw new InvalidArgumentException(
                'Unsupported CSS selector.'
            );
        }

        return trim($selector);
    }

    private function normalizeResearchEvidence(
        array $item
    ): array {
        $evidence = $item['research_evidence'] ?? [];

        if (!is_array($evidence)) {
            $evidence = [];
        }

        return [
            'response_format' => $this->normalizeEnum(
                $evidence['response_format'] ?? null,
                SourceDiscoveryStrategy::RESPONSE_FORMATS,
                'unknown'
            ),

            'rendering' => $this->normalizeEnum(
                $evidence['rendering'] ?? null,
                SourceDiscoveryStrategy::RENDERING_TYPES,
                'unknown'
            ),

            'coverage' => $this->normalizeEnum(
                $evidence['coverage'] ?? null,
                SourceDiscoveryStrategy::COVERAGE_ASSESSMENTS,
                'unknown'
            ),

            'evidence_type' => $this->normalizeEnum(
                $evidence['evidence_type'] ?? null,
                SourceDiscoveryStrategy::EVIDENCE_TYPES,
                'unknown'
            ),

            'extraction' => $this->normalizeExtraction(
                $evidence['extraction'] ?? []
            ),

            'verified_facts' => $this->mergeStringLists(
                $item['verified_facts'] ?? [],
                $evidence['verified_facts'] ?? []
            ),

            'requires_verification' => $this->mergeStringLists(
                $item['requires_verification'] ?? [],
                $evidence['requires_verification'] ?? []
            ),
        ];
    }

    private function normalizeExtraction(
        mixed $extraction
    ): array {
        if (!is_array($extraction)) {
            return [];
        }

        if (array_is_list($extraction)) {
            return $this->normalizeStringList(
                $extraction
            );
        }

        $allowedFields = [
            'title',
            'summary',
            'description',
            'published_at',
            'modified_at',
            'content',
            'body',
            'canonical',
            'canonical_url',
            'language',
            'date_format',
            'timezone',
            'rendering',
            'limitations',
            'notes',
        ];

        $result = [];

        foreach ($allowedFields as $field) {
            $value = $extraction[$field] ?? null;

            if (is_string($value)) {
                $value = trim($value);

                if ($value !== '') {
                    $result[$field] = $value;
                }
            } elseif (is_array($value)) {
                $values = $this->normalizeStringList(
                    $value
                );

                if ($values !== []) {
                    $result[$field] = $values;
                }
            }
        }

        return $result;
    }

    private function normalizeEnum(
        mixed $value,
        array $allowed,
        string $default
    ): string {
        return is_string($value)
        && in_array($value, $allowed, true)
            ? $value
            : $default;
    }

    private function normalizeStringList(
        mixed $values
    ): array {
        if (!is_array($values)) {
            return [];
        }

        $result = [];

        foreach ($values as $value) {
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

    private function mergeStringLists(
        mixed $first,
        mixed $second
    ): array {
        return array_values(
            array_unique(
                array_merge(
                    $this->normalizeStringList($first),
                    $this->normalizeStringList($second)
                )
            )
        );
    }
}
