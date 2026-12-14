<?php

namespace App\Services\Discovery;

use App\Models\Source;
use App\Models\SourceDiscoveryStrategy;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DOMDocument;
use DOMElement;
use InvalidArgumentException;

class SourceStrategyVerificationService
{
    public const RESULT_VERIFIED = 'verified';

    public const RESULT_PARTIAL = 'partial';

    public const RESULT_INCONCLUSIVE = 'inconclusive';

    public const RESULT_FAILED = 'failed';

    public function __construct(
        private readonly SourceDiscoveryService $discovery,
        private readonly XmlDiscoveryInspectionService $xmlInspector,
        private readonly HtmlDiscoveryInspectionService $htmlInspector
    ) {
    }

    public function verify(
        Source $source,
        SourceDiscoveryStrategy $strategy,
        ?CarbonInterface $windowFrom = null,
        ?CarbonInterface $windowTo = null
    ): array {
        if (
            ($windowFrom === null) !== ($windowTo === null)
            || (
                $windowFrom !== null
                && $windowTo !== null
                && $windowFrom->greaterThanOrEqualTo($windowTo)
            )
        ) {
            throw new InvalidArgumentException(
                'Invalid verification date window.'
            );
        }

        $result = [
            'result' => self::RESULT_INCONCLUSIVE,
            'checked_at' => now()->toIso8601String(),

            'entry_point' => [
                'requested_url' => $strategy->url,
                'final_url' => null,
                'http_status' => null,
                'content_type' => null,
                'response_format' => 'unknown',
                'document_type' => 'unknown',
                'body_bytes' => 0,
                'redirects' => null,
                'challenge' => false,
                'retry_after' => null,
                'accessible' => false,
                'type_matches' => null,
            ],

            'content_inspection' => [
                'checked' => false,
            ],

            'pagination' => [
                'checked' => false,
            ],

            'article_extraction' => [
                'checked' => false,
            ],

            'coverage' => [
                'checked' => false,
                'assessment' => 'unknown',
                'window_from' => $windowFrom?->toIso8601String(),
                'window_to' => $windowTo?->toIso8601String(),
                'oldest_publication_date' => null,
                'newest_publication_date' => null,
                'observed_span_seconds' => null,
                'requested_span_seconds' => null,
                'overlap_seconds' => null,
                'overlap_percent' => null,
                'reaches_window_start' => null,
                'reaches_window_end' => null,
                'completeness_verified' => false,
            ],

            'errors' => [],
            'warnings' => [],
        ];

        if (
            $strategy->source_id !== null
            && (int) $strategy->source_id !== (int) $source->id
        ) {
            $result['result'] = self::RESULT_FAILED;

            $result['errors'][] = 'source_mismatch';

            return $result;
        }

        $response = $this->discovery->probeEntryPoint(
            $source,
            $strategy->url,
            $strategy->type
        );

        $status = $response['status'] ?? null;

        $body = $response['body'] ?? '';

        if (!is_string($body)) {
            $body = '';
        }

        $result['entry_point'] = array_replace(
            $result['entry_point'],
            [
                'final_url' => $response['url'] ?? null,
                'http_status' => $status,
                'content_type' => $response['type'] ?? null,
                'body_bytes' => strlen($body),
                'redirects' => $response['redirects'] ?? null,
                'challenge' => (bool) ($response['challenge'] ?? false),
                'retry_after' => $response['retry_after'] ?? null,
            ]
        );

        if ($status !== 200) {
            return $this->handleHttpFailure(
                $result,
                $response
            );
        }

        if ($result['entry_point']['challenge']) {
            $result['result'] = self::RESULT_FAILED;

            $result['errors'][] = 'access_challenge';

            return $result;
        }

        if ($body === '') {
            $result['errors'][] = 'empty_response';

            return $result;
        }

        $result['entry_point']['accessible'] = true;

        $document = $this->detectDocument($body);

        $result['entry_point']['response_format'] =
            $document['response_format'];

        $result['entry_point']['document_type'] =
            $document['document_type'];

        if ($document['response_format'] === 'unknown') {
            $result['warnings'][] = 'unknown_response_format';

            return $result;
        }

        $typeMatches = $this->matchesStrategy(
            $strategy->type,
            $document
        );

        $result['entry_point']['type_matches'] =
            $typeMatches;

        if (!$typeMatches) {
            $result['result'] = self::RESULT_FAILED;

            $result['errors'][] = 'unexpected_document_type';

            return $result;
        }

        $expectedFormat =
            $strategy->research_evidence['response_format']
            ?? 'unknown';

        if (
            $expectedFormat !== 'unknown'
            && $expectedFormat !== $document['response_format']
        ) {
            $result['warnings'][] =
                'research_response_format_mismatch';
        }

        $result['result'] = self::RESULT_PARTIAL;

        if ($document['response_format'] === 'xml') {
            return $this->inspectXml(
                $result,
                $body,
                $windowFrom,
                $windowTo
            );
        }

        if ($document['response_format'] === 'html') {
            return $this->inspectHtml(
                $result,
                $source,
                $strategy,
                $body
            );
        }

        return $result;
    }

    private function inspectHtml(
        array $result,
        Source $source,
        SourceDiscoveryStrategy $strategy,
        string $body
    ): array {
        $url = $result['entry_point']['final_url']
            ?? $strategy->url;

        $inspection = $this->htmlInspector->inspect(
            $source,
            $body,
            $url,
            $strategy->configuration ?? []
        );

        $listing = $inspection['listing'] ?? [];

        $result['content_inspection'] = array_merge(
            $listing,
            [
                'checked' => true,
                'document_type' => 'html',
            ]
        );

        $result['pagination'] =
            $inspection['pagination']
            ?? ['checked' => false];

        $result['errors'] = array_values(
            array_unique(
                array_merge(
                    $result['errors'],
                    $inspection['errors'] ?? []
                )
            )
        );

        $result['warnings'] = array_values(
            array_unique(
                array_merge(
                    $result['warnings'],
                    $inspection['warnings'] ?? []
                )
            )
        );

        if (!($inspection['parsed'] ?? false)) {
            $result['result'] = self::RESULT_FAILED;

            return $result;
        }

        if (!empty($inspection['errors'])) {
            $result['result'] = self::RESULT_FAILED;

            return $result;
        }

        if (($listing['article_candidates_count'] ?? 0) === 0) {
            $result['result'] = self::RESULT_INCONCLUSIVE;

            return $result;
        }

        /*
         * Article candidates have been discovered.
         *
         * Individual article extraction and historical
         * coverage have not been verified yet.
         */
        $result['result'] = self::RESULT_PARTIAL;

        return $result;
    }

    private function inspectXml(
        array $result,
        string $body,
        ?CarbonInterface $windowFrom,
        ?CarbonInterface $windowTo
    ): array {
        $inspection = $this->xmlInspector->inspect(
            $body
        );

        $result['content_inspection'] = array_merge(
            $inspection,
            [
                'checked' => true,
            ]
        );

        $result['errors'] = array_values(
            array_unique(
                array_merge(
                    $result['errors'],
                    $inspection['errors'] ?? []
                )
            )
        );

        $result['warnings'] = array_values(
            array_unique(
                array_merge(
                    $result['warnings'],
                    $inspection['warnings'] ?? []
                )
            )
        );

        if (!($inspection['parsed'] ?? false)) {
            $result['result'] = self::RESULT_FAILED;

            return $result;
        }

        if (!empty($inspection['errors'])) {
            $result['result'] = self::RESULT_FAILED;

            return $result;
        }

        if (($inspection['entries_count'] ?? 0) === 0) {
            $result['warnings'][] = 'empty_xml_entry_point';
            $result['result'] = self::RESULT_INCONCLUSIVE;

            return $result;
        }

        if (($inspection['unique_urls_count'] ?? 0) === 0) {
            $result['result'] = self::RESULT_FAILED;

            return $result;
        }

        $result['coverage'] = $this->assessCoverage(
            $result['coverage'],
            $inspection,
            $windowFrom,
            $windowTo
        );

        $type = $inspection['document_type'] ?? 'unknown';

        if (in_array($type, ['rss', 'atom'], true)) {
            $result['pagination'] = [
                'checked' => false,
                'applicable' => null,
                'reason' => 'feed_pagination_not_inspected',
            ];
        }

        if ($type === 'sitemap_index') {
            $result['warnings'][] =
                'nested_sitemaps_not_inspected';
        }

        /*
         * The XML entry point contains usable candidates.
         *
         * Individual article accessibility, source-domain
         * validation and extraction are not verified yet.
         */
        $result['result'] = self::RESULT_PARTIAL;

        return $result;
    }

    private function assessCoverage(
        array $coverage,
        array $inspection,
        ?CarbonInterface $windowFrom,
        ?CarbonInterface $windowTo
    ): array {
        $oldestValue =
            $inspection['oldest_publication_date'] ?? null;

        $newestValue =
            $inspection['newest_publication_date'] ?? null;

        if ($oldestValue === null || $newestValue === null) {
            return $coverage;
        }

        $oldest = CarbonImmutable::parse(
            $oldestValue
        )->utc();

        $newest = CarbonImmutable::parse(
            $newestValue
        )->utc();

        $oldestTimestamp = $oldest->getTimestamp();

        $newestTimestamp = $newest->getTimestamp();

        $coverage['oldest_publication_date'] =
            $oldest->toIso8601String();

        $coverage['newest_publication_date'] =
            $newest->toIso8601String();

        $coverage['observed_span_seconds'] = max(
            0,
            $newestTimestamp - $oldestTimestamp
        );

        if ($windowFrom === null || $windowTo === null) {
            return $coverage;
        }

        $fromTimestamp = $windowFrom->getTimestamp();

        $toTimestamp = $windowTo->getTimestamp();

        $requestedSpan =
            $toTimestamp - $fromTimestamp;

        if ($requestedSpan <= 0) {
            return $coverage;
        }

        $overlapStart = max(
            $oldestTimestamp,
            $fromTimestamp
        );

        $overlapEnd = min(
            $newestTimestamp,
            $toTimestamp
        );

        $overlap = max(
            0,
            $overlapEnd - $overlapStart
        );

        $coverage['checked'] = true;

        $coverage['requested_span_seconds'] =
            $requestedSpan;

        $coverage['overlap_seconds'] =
            $overlap;

        $coverage['overlap_percent'] = round(
            ($overlap / $requestedSpan) * 100,
            2
        );

        $coverage['reaches_window_start'] =
            $oldestTimestamp <= $fromTimestamp;

        $coverage['reaches_window_end'] =
            $newestTimestamp >= $toTimestamp;

        if (
            $newestTimestamp < $fromTimestamp
            || $oldestTimestamp > $toTimestamp
        ) {
            $coverage['assessment'] = 'none';

            return $coverage;
        }

        if (
            $coverage['reaches_window_start']
            && $coverage['reaches_window_end']
        ) {
            $coverage['assessment'] = 'potentially_full';

            return $coverage;
        }

        $coverage['assessment'] = 'partial';

        return $coverage;
    }

    private function handleHttpFailure(
        array $result,
        array $response
    ): array {
        $status = $response['status'] ?? null;

        $reason = $response['reason']
            ?? 'entry_point_request_failed';

        $result['errors'][] = $reason;

        if ($result['entry_point']['challenge']) {
            $result['errors'][] = 'access_challenge';
        }

        if (
            in_array($status, [408, 425, 429], true)
            || (
                is_int($status)
                && $status >= 500
            )
            || $status === null
            || $status === 0
            || in_array(
                $reason,
                [
                    'request_exception',
                    'robots_denied_or_unavailable',
                ],
                true
            )
        ) {
            $result['result'] =
                self::RESULT_INCONCLUSIVE;

            return $result;
        }

        $result['result'] = self::RESULT_FAILED;

        return $result;
    }

    private function detectDocument(
        string $body
    ): array {
        $body = preg_replace(
            '/^\xEF\xBB\xBF/',
            '',
            $body
        ) ?? $body;

        $body = ltrim($body);

        if ($body === '') {
            return $this->documentResult(
                'unknown',
                'unknown'
            );
        }

        if (
            str_starts_with($body, '{')
            || str_starts_with($body, '[')
        ) {
            json_decode($body, true);

            if (json_last_error() === JSON_ERROR_NONE) {
                return $this->documentResult(
                    'json',
                    'json'
                );
            }
        }

        $xml = $this->parseXml($body);

        if ($xml !== null) {
            return $xml;
        }

        if (
            preg_match(
                '/<!doctype\s+html\b|<html\b|<head\b|<body\b/i',
                $body
            )
        ) {
            return $this->documentResult(
                'html',
                'html'
            );
        }

        return $this->documentResult(
            'unknown',
            'unknown'
        );
    }

    private function parseXml(
        string $body
    ): ?array {
        if (!str_starts_with($body, '<')) {
            return null;
        }

        if (
            preg_match(
                '/<!DOCTYPE\b|<!ENTITY\b/i',
                $body
            )
        ) {
            return null;
        }

        $previous = libxml_use_internal_errors(true);

        try {
            $document = new DOMDocument();

            $document->resolveExternals = false;
            $document->substituteEntities = false;
            $document->validateOnParse = false;

            $loaded = $document->loadXML(
                $body,
                LIBXML_NONET
                | LIBXML_NOERROR
                | LIBXML_NOWARNING
            );

            if (!$loaded) {
                return null;
            }

            $root = $document->documentElement;

            if (!$root instanceof DOMElement) {
                return null;
            }

            $name = strtolower($root->localName);

            $namespace = $root->namespaceURI ?? '';

            if ($name === 'rss') {
                return $this->documentResult(
                    'xml',
                    'rss'
                );
            }

            if (
                $name === 'rdf'
                && $root->getElementsByTagNameNS(
                    'http://purl.org/rss/1.0/',
                    'channel'
                )->length > 0
            ) {
                return $this->documentResult(
                    'xml',
                    'rss'
                );
            }

            if (
                $name === 'feed'
                && $namespace === 'http://www.w3.org/2005/Atom'
            ) {
                return $this->documentResult(
                    'xml',
                    'atom'
                );
            }

            if ($name === 'sitemapindex') {
                return $this->documentResult(
                    'xml',
                    'sitemap_index'
                );
            }

            if ($name === 'urlset') {
                $newsElements =
                    $root->getElementsByTagNameNS(
                        'http://www.google.com/schemas/sitemap-news/0.9',
                        'news'
                    );

                return $this->documentResult(
                    'xml',
                    $newsElements->length > 0
                        ? 'news_sitemap'
                        : 'sitemap'
                );
            }

            if ($name === 'html') {
                return $this->documentResult(
                    'html',
                    'html'
                );
            }

            return $this->documentResult(
                'xml',
                'unknown_xml'
            );

        } finally {
            libxml_clear_errors();

            libxml_use_internal_errors($previous);
        }
    }

    private function documentResult(
        string $format,
        string $type
    ): array {
        return [
            'response_format' => $format,
            'document_type' => $type,
        ];
    }

    private function matchesStrategy(
        string $type,
        array $document
    ): bool {
        $documentType = $document['document_type'];

        return match ($type) {
            'rss' => $documentType === 'rss',

            'atom' => $documentType === 'atom',

            'sitemap' => in_array(
                $documentType,
                [
                    'sitemap',
                    'sitemap_index',
                    'news_sitemap',
                ],
                true
            ),

            'news_sitemap' => in_array(
                $documentType,
                [
                    'news_sitemap',
                    'sitemap_index',
                ],
                true
            ),

            'chronological_listing',
            'category_listing',
            'pagination',
            'date_archive',
            'search_listing' =>
                $documentType === 'html',

            default => false,
        };
    }
}
