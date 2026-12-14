<?php

namespace App\Services\Discovery;

use App\Models\Source;

class HtmlDiscoveryInspectionService
{
    public function __construct(
        private readonly SourceDiscoveryService $discovery
    ) {
    }

    public function inspect(
        Source $source,
        string $body,
        string $url,
        array $configuration = []
    ): array {
        $listing = $this->discovery->inspectListing(
            $source,
            $body,
            $url,
            $configuration
        );

        $result = [
            'parsed' => $listing['parsed'] ?? false,
            'listing' => $listing,

            'pagination' => [
                'checked' => false,
                'detected' => false,
                'verified' => false,
                'status' => 'unknown',
                'requested_url' => null,
                'final_url' => null,
                'http_status' => null,
                'challenge' => false,
                'retry_after' => null,
                'article_candidates_count' => null,
                'listing_fingerprint' => null,
                'repeated_listing' => null,
                'sample_urls' => [],
            ],

            'errors' => [],
            'warnings' => $listing['warnings'] ?? [],
        ];

        if (!$result['parsed']) {
            $result['errors'][] = 'html_parse_failed';

            return $result;
        }

        if (($listing['article_candidates_count'] ?? 0) === 0) {
            $result['warnings'][] = 'no_article_candidates';
        }

        $pagination = $configuration['pagination'] ?? [];

        if (!is_array($pagination)) {
            $pagination = [];
        }

        if (($pagination['type'] ?? null) === 'none') {
            $result['pagination']['status'] =
                'not_configured';

            return $result;
        }

        $nextUrls = $listing['next_page_urls'] ?? [];

        $result['pagination']['detected'] =
            $nextUrls !== [];

        if ($nextUrls === []) {
            $result['pagination']['status'] =
                'not_detected';

            $result['warnings'][] =
                'pagination_not_detected';

            return $result;
        }

        if (($listing['article_candidates_count'] ?? 0) === 0) {
            $result['pagination']['status'] =
                'inconclusive';

            return $result;
        }

        $nextUrl = $nextUrls[0];

        $result['pagination']['checked'] = true;

        $result['pagination']['requested_url'] =
            $nextUrl;

        /*
         * Verify one pagination transition.
         * This is a diagnostic probe, not a full crawl.
         */
        sleep(2);

        $response = $this->discovery->probeEntryPoint(
            $source,
            $nextUrl
        );

        $status = $response['status'] ?? null;

        $result['pagination']['http_status'] =
            $status;

        $result['pagination']['final_url'] =
            $response['url'] ?? null;

        $result['pagination']['challenge'] =
            (bool) ($response['challenge'] ?? false);

        $result['pagination']['retry_after'] =
            $response['retry_after'] ?? null;

        if (
            $status !== 200
            || $result['pagination']['challenge']
        ) {
            $result['pagination']['status'] =
                'request_failed';

            $result['warnings'][] =
                'pagination_request_failed';

            if (!empty($response['reason'])) {
                $result['warnings'][] =
                    'pagination_' . $response['reason'];
            }

            if ($result['pagination']['challenge']) {
                $result['warnings'][] =
                    'pagination_access_challenge';
            }

            return $result;
        }

        $nextBody = $response['body'] ?? '';

        if (!is_string($nextBody) || trim($nextBody) === '') {
            $result['pagination']['status'] =
                'empty_response';

            $result['warnings'][] =
                'pagination_empty_response';

            return $result;
        }

        if (!preg_match(
            '/<!doctype\s+html\b|<html\b|<head\b|<body\b/i',
            $nextBody
        )) {
            $result['pagination']['status'] =
                'unexpected_document_type';

            $result['warnings'][] =
                'pagination_unexpected_document_type';

            return $result;
        }

        $finalUrl = $response['url'] ?? $nextUrl;

        $nextListing = $this->discovery->inspectListing(
            $source,
            $nextBody,
            $finalUrl,
            $configuration
        );

        $result['pagination']['article_candidates_count'] =
            $nextListing['article_candidates_count'] ?? 0;

        $result['pagination']['listing_fingerprint'] =
            $nextListing['listing_fingerprint'] ?? null;

        $result['pagination']['sample_urls'] =
            $nextListing['sample_urls'] ?? [];

        if (!($nextListing['parsed'] ?? false)) {
            $result['pagination']['status'] =
                'parse_failed';

            $result['warnings'][] =
                'pagination_html_parse_failed';

            return $result;
        }

        if (
            $result['pagination']['article_candidates_count']
            === 0
        ) {
            $result['pagination']['status'] =
                'empty_listing';

            $result['warnings'][] =
                'pagination_no_article_candidates';

            return $result;
        }

        $firstFingerprint =
            $listing['listing_fingerprint'] ?? null;

        $nextFingerprint =
            $nextListing['listing_fingerprint'] ?? null;

        if (
            empty($firstFingerprint)
            || empty($nextFingerprint)
        ) {
            $result['pagination']['status'] =
                'inconclusive';

            $result['warnings'][] =
                'pagination_missing_fingerprint';

            return $result;
        }

        $repeated = hash_equals(
            $firstFingerprint,
            $nextFingerprint
        );

        $result['pagination']['repeated_listing'] =
            $repeated;

        if ($repeated) {
            $result['pagination']['status'] =
                'repeated_listing';

            $result['warnings'][] =
                'pagination_repeated_listing';

            return $result;
        }

        $result['pagination']['verified'] = true;

        $result['pagination']['status'] = 'verified';

        return $result;
    }
}
