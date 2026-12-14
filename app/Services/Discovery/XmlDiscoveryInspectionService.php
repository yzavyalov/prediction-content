<?php

namespace App\Services\Discovery;

use Carbon\CarbonImmutable;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Throwable;

class XmlDiscoveryInspectionService
{
    public function inspect(string $body): array
    {
        $result = [
            'parsed' => false,
            'document_type' => 'unknown',
            'entries_count' => 0,
            'valid_urls_count' => 0,
            'unique_urls_count' => 0,
            'duplicate_urls_count' => 0,
            'publication_dates_count' => 0,
            'modification_dates_count' => 0,
            'oldest_publication_date' => null,
            'newest_publication_date' => null,
            'oldest_modification_date' => null,
            'newest_modification_date' => null,
            'sort_order' => 'unknown',
            'sample_urls' => [],
            'errors' => [],
            'warnings' => [],
        ];

        if (
            trim($body) === ''
            || preg_match('/<!DOCTYPE\b|<!ENTITY\b/i', $body)
        ) {
            $result['errors'][] = 'invalid_or_unsafe_xml';

            return $result;
        }

        $previous = libxml_use_internal_errors(true);

        try {
            $document = new DOMDocument();

            $document->resolveExternals = false;
            $document->substituteEntities = false;
            $document->validateOnParse = false;

            if (!$document->loadXML(
                $body,
                LIBXML_NONET
                | LIBXML_NOERROR
                | LIBXML_NOWARNING
            )) {
                $result['errors'][] = 'xml_parse_failed';

                return $result;
            }

            $root = $document->documentElement;

            if (!$root instanceof DOMElement) {
                $result['errors'][] = 'missing_document_root';

                return $result;
            }

            $xpath = new DOMXPath($document);

            $type = $this->detectType(
                $root,
                $xpath
            );

            $result['parsed'] = true;
            $result['document_type'] = $type;

            $query = match ($type) {
                'rss' => '//*[local-name()="item"]',

                'atom' => '/*[local-name()="feed"]'
                    . '/*[local-name()="entry"]',

                'sitemap',
                'news_sitemap' => '/*[local-name()="urlset"]'
                    . '/*[local-name()="url"]',

                'sitemap_index' => '/*[local-name()="sitemapindex"]'
                    . '/*[local-name()="sitemap"]',

                default => null,
            };

            if ($query === null) {
                $result['errors'][] = 'unsupported_xml_document';

                return $result;
            }

            $entries = $xpath->query($query);

            if ($entries === false) {
                $result['errors'][] = 'entry_query_failed';

                return $result;
            }

            $urls = [];
            $publicationDates = [];
            $modificationDates = [];

            $result['entries_count'] = $entries->length;

            foreach ($entries as $entry) {
                if (!$entry instanceof DOMElement) {
                    continue;
                }

                $url = $this->extractUrl(
                    $xpath,
                    $entry,
                    $type
                );

                if ($this->validUrl($url)) {
                    $result['valid_urls_count']++;

                    $urls[$url] = true;
                }

                $publicationDate = $this->parseDate(
                    $this->extractPublicationDate(
                        $xpath,
                        $entry,
                        $type
                    )
                );

                if ($publicationDate !== null) {
                    $publicationDates[] = $publicationDate;
                }

                $modificationDate = $this->parseDate(
                    $this->extractModificationDate(
                        $xpath,
                        $entry,
                        $type
                    )
                );

                if ($modificationDate !== null) {
                    $modificationDates[] = $modificationDate;
                }
            }

            $result['unique_urls_count'] = count($urls);

            $result['duplicate_urls_count'] =
                $result['valid_urls_count']
                - $result['unique_urls_count'];

            $result['publication_dates_count'] =
                count($publicationDates);

            $result['modification_dates_count'] =
                count($modificationDates);

            $result['sample_urls'] = array_slice(
                array_keys($urls),
                0,
                5
            );

            $result['sort_order'] = $this->detectSortOrder(
                $publicationDates
            );

            $publicationRange = $this->dateRange(
                $publicationDates
            );

            $modificationRange = $this->dateRange(
                $modificationDates
            );

            $result['oldest_publication_date'] =
                $publicationRange['oldest'];

            $result['newest_publication_date'] =
                $publicationRange['newest'];

            $result['oldest_modification_date'] =
                $modificationRange['oldest'];

            $result['newest_modification_date'] =
                $modificationRange['newest'];

            if ($result['entries_count'] === 0) {
                $result['warnings'][] = 'empty_document';
            }

            if ($result['valid_urls_count'] === 0) {
                $result['warnings'][] = 'no_valid_urls';
            }

            if (
                $result['valid_urls_count']
                < $result['entries_count']
            ) {
                $result['warnings'][] =
                    'entries_without_valid_urls';
            }

            if (
                in_array(
                    $type,
                    ['rss', 'atom', 'news_sitemap'],
                    true
                )
                && $result['publication_dates_count']
                < $result['entries_count']
            ) {
                $result['warnings'][] =
                    'missing_or_invalid_publication_dates';
            }

            if (
                $result['publication_dates_count'] === 0
                && $result['modification_dates_count'] > 0
            ) {
                $result['warnings'][] =
                    'modification_dates_are_not_publication_dates';
            }

            return $result;

        } finally {
            libxml_clear_errors();

            libxml_use_internal_errors($previous);
        }
    }

    private function detectType(
        DOMElement $root,
        DOMXPath $xpath
    ): string {
        $name = strtolower($root->localName);

        if ($name === 'rss') {
            return 'rss';
        }

        if (
            $name === 'rdf'
            && $root->getElementsByTagNameNS(
                'http://purl.org/rss/1.0/',
                'channel'
            )->length > 0
        ) {
            return 'rss';
        }

        if (
            $name === 'feed'
            && $root->namespaceURI
            === 'http://www.w3.org/2005/Atom'
        ) {
            return 'atom';
        }

        if ($name === 'sitemapindex') {
            return 'sitemap_index';
        }

        if ($name === 'urlset') {
            $news = $xpath->query(
                '//*[local-name()="news"'
                . ' and namespace-uri()="'
                . 'http://www.google.com/schemas/sitemap-news/0.9'
                . '"]'
            );

            return $news !== false && $news->length > 0
                ? 'news_sitemap'
                : 'sitemap';
        }

        return 'unknown';
    }

    private function extractUrl(
        DOMXPath $xpath,
        DOMElement $entry,
        string $type
    ): ?string {
        return match ($type) {
            'rss' => $this->firstValue(
                $xpath,
                $entry,
                [
                    './*[local-name()="link"]',
                ]
            ),

            'atom' => $this->firstValue(
                $xpath,
                $entry,
                [
                    './*[local-name()="link"'
                    . ' and @rel="alternate"]/@href',

                    './*[local-name()="link"'
                    . ' and not(@rel)]/@href',
                ]
            ),

            'sitemap',
            'news_sitemap',
            'sitemap_index' => $this->firstValue(
                $xpath,
                $entry,
                [
                    './*[local-name()="loc"]',
                ]
            ),

            default => null,
        };
    }

    private function extractPublicationDate(
        DOMXPath $xpath,
        DOMElement $entry,
        string $type
    ): ?string {
        return match ($type) {
            'rss' => $this->firstValue(
                $xpath,
                $entry,
                [
                    './*[local-name()="pubDate"]',

                    './*[local-name()="date"'
                    . ' and namespace-uri()="'
                    . 'http://purl.org/dc/elements/1.1/'
                    . '"]',
                ]
            ),

            'atom' => $this->firstValue(
                $xpath,
                $entry,
                [
                    './*[local-name()="published"]',
                ]
            ),

            'news_sitemap' => $this->firstValue(
                $xpath,
                $entry,
                [
                    './*[local-name()="news"'
                    . ' and namespace-uri()="'
                    . 'http://www.google.com/schemas/sitemap-news/0.9'
                    . '"]/*[local-name()="publication_date"]',
                ]
            ),

            default => null,
        };
    }

    private function extractModificationDate(
        DOMXPath $xpath,
        DOMElement $entry,
        string $type
    ): ?string {
        return match ($type) {
            'atom' => $this->firstValue(
                $xpath,
                $entry,
                [
                    './*[local-name()="updated"]',
                ]
            ),

            'sitemap',
            'news_sitemap',
            'sitemap_index' => $this->firstValue(
                $xpath,
                $entry,
                [
                    './*[local-name()="lastmod"]',
                ]
            ),

            default => null,
        };
    }

    private function firstValue(
        DOMXPath $xpath,
        DOMElement $entry,
        array $queries
    ): ?string {
        foreach ($queries as $query) {
            $nodes = $xpath->query(
                $query,
                $entry
            );

            if ($nodes === false) {
                continue;
            }

            foreach ($nodes as $node) {
                $value = trim(
                    $node->nodeValue ?? ''
                );

                if ($value !== '') {
                    return $value;
                }
            }
        }

        return null;
    }

    private function validUrl(
        ?string $url
    ): bool {
        if (
            $url === null
            || strlen($url) > 2048
            || !filter_var($url, FILTER_VALIDATE_URL)
            || str_contains($url, '\\')
            || preg_match('/[\x00-\x20\x7f]/', $url)
        ) {
            return false;
        }

        $parts = parse_url($url);

        if ($parts === false) {
            return false;
        }

        return in_array(
                strtolower($parts['scheme'] ?? ''),
                ['http', 'https'],
                true
            )
            && !empty($parts['host'])
            && !isset($parts['user'])
            && !isset($parts['pass']);
    }

    private function parseDate(
        ?string $value
    ): ?CarbonImmutable {
        if ($value === null) {
            return null;
        }

        $value = trim($value);

        if (
            $value === ''
            || strlen($value) > 128
            || !preg_match('/\b\d{4}\b/', $value)
        ) {
            return null;
        }

        /*
         * Remove an optional weekday prefix used
         * by RFC 2822 and RFC 822 date formats.
         */
        $value = preg_replace(
            '/^(?:Mon|Tue|Wed|Thu|Fri|Sat|Sun),?\s+/i',
            '',
            $value
        ) ?? $value;

        $parsed = date_parse($value);

        if (
            $parsed['error_count'] > 0
            || $parsed['warning_count'] > 0
            || $parsed['year'] === false
            || $parsed['month'] === false
            || $parsed['day'] === false
            || isset($parsed['relative'])
        ) {
            return null;
        }

        if (!checkdate(
            $parsed['month'],
            $parsed['day'],
            $parsed['year']
        )) {
            return null;
        }

        try {
            return CarbonImmutable::parse(
                $value,
                'UTC'
            )->utc();

        } catch (Throwable) {
            return null;
        }
    }

    private function detectSortOrder(
        array $dates
    ): string {
        if (count($dates) < 2) {
            return 'unknown';
        }

        $ascending = true;
        $descending = true;
        $different = false;

        for ($i = 1; $i < count($dates); $i++) {
            $previous = $dates[$i - 1];
            $current = $dates[$i];

            if ($current->greaterThan($previous)) {
                $descending = false;
                $different = true;
            }

            if ($current->lessThan($previous)) {
                $ascending = false;
                $different = true;
            }
        }

        if (!$different) {
            return 'unknown';
        }

        if ($descending) {
            return 'newest_first';
        }

        if ($ascending) {
            return 'oldest_first';
        }

        return 'mixed';
    }

    private function dateRange(
        array $dates
    ): array {
        if ($dates === []) {
            return [
                'oldest' => null,
                'newest' => null,
            ];
        }

        $oldest = $dates[0];
        $newest = $dates[0];

        foreach ($dates as $date) {
            if ($date->lessThan($oldest)) {
                $oldest = $date;
            }

            if ($date->greaterThan($newest)) {
                $newest = $date;
            }
        }

        return [
            'oldest' => $oldest->toIso8601String(),
            'newest' => $newest->toIso8601String(),
        ];
    }
}
