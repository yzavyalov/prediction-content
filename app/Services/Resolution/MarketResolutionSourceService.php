<?php

namespace App\Services\Resolution;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class MarketResolutionSourceService
{
    private const MAX_SOURCES = 2;

    private const GOOGLE_REDIRECT_HOST =
        'vertexaisearch.cloud.google.com';

    private const GOOGLE_REDIRECT_PATH =
        '/grounding-api-redirect/';

    public function resolveSources(array $sources): array
    {
        if (!array_is_list($sources)) {
            throw new RuntimeException(
                'Resolution sources must be a list.'
            );
        }

        if (count($sources) > self::MAX_SOURCES) {
            throw new RuntimeException(
                'Maximum number of resolution sources is two.'
            );
        }

        $resolved = [];
        $seen = [];

        foreach ($sources as $source) {
            $url = $this->extractSourceUrl($source);

            $directUrl = $this->resolveUrl($url);

            $normalizedUrl = $this->normalizeUrl(
                $directUrl
            );

            if (isset($seen[$normalizedUrl])) {
                continue;
            }

            $resolved[] = $directUrl;

            $seen[$normalizedUrl] = true;
        }

        return $resolved;
    }

    public function extractSourceUrl(mixed $source): string
    {
        // Current format: URL string.
        if (is_string($source)) {
            $url = $source;
        }
        // Compatibility with previously stored responses.
        elseif (is_array($source)) {
            $url = $source['url'] ?? null;
        } else {
            $url = null;
        }

        if (!is_string($url) || trim($url) === '') {
            throw new RuntimeException(
                'Resolution source URL is missing or invalid.'
            );
        }

        $url = trim($url);

        $this->normalizeUrl($url);

        return $url;
    }

    public function resolveUrl(string $url): string
    {
        $url = trim($url);

        $this->normalizeUrl($url);

        if ($this->isGoogleGroundingRedirect($url)) {
            return $this->resolveGoogleRedirect($url);
        }

        $host = strtolower(
            (string) parse_url($url, PHP_URL_HOST)
        );

        if ($host === self::GOOGLE_REDIRECT_HOST) {
            throw new RuntimeException(
                'Invalid Google grounding redirect URL.'
            );
        }

        return $url;
    }

    public function isGoogleGroundingRedirect(
        string $url
    ): bool {
        $parts = parse_url($url);

        if ($parts === false) {
            return false;
        }

        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower($parts['host'] ?? '');
        $path = $parts['path'] ?? '';

        if (
            $scheme !== 'https'
            || $host !== self::GOOGLE_REDIRECT_HOST
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['port'])
            || isset($parts['query'])
            || isset($parts['fragment'])
            || !str_starts_with(
                $path,
                self::GOOGLE_REDIRECT_PATH
            )
        ) {
            return false;
        }

        $token = substr(
            $path,
            strlen(self::GOOGLE_REDIRECT_PATH)
        );

        return preg_match(
                '/\A[A-Za-z0-9_-]+={0,2}\z/',
                $token
            ) === 1;
    }

    private function resolveGoogleRedirect(
        string $url
    ): string {
        if (!$this->isGoogleGroundingRedirect($url)) {
            throw new RuntimeException(
                'Invalid Google grounding redirect URL.'
            );
        }

        $response = Http::withoutRedirecting()
            ->connectTimeout(5)
            ->timeout(15)
            ->get($url);

        if (!in_array(
            $response->status(),
            [301, 302, 303, 307, 308],
            true
        )) {
            throw new RuntimeException(
                'Google grounding redirect returned HTTP '
                . $response->status()
                . '.'
            );
        }

        $location = trim(
            (string) $response->header('Location')
        );

        if ($location === '') {
            throw new RuntimeException(
                'Google grounding redirect has no Location header.'
            );
        }

        $this->normalizeUrl($location);

        $targetHost = strtolower(
            (string) parse_url($location, PHP_URL_HOST)
        );

        if ($targetHost === self::GOOGLE_REDIRECT_HOST) {
            throw new RuntimeException(
                'Google grounding redirect did not return a direct URL.'
            );
        }

        return $location;
    }

    public function normalizeUrl(string $url): string
    {
        $url = trim($url);

        if (
            $url === ''
            || preg_match('/[\x00-\x20\x7F]/', $url)
            || str_contains($url, '\\')
            || !filter_var($url, FILTER_VALIDATE_URL)
        ) {
            throw new RuntimeException(
                'Invalid resolution source URL.'
            );
        }

        $parts = parse_url($url);

        if ($parts === false) {
            throw new RuntimeException(
                'Unable to parse resolution source URL.'
            );
        }

        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower($parts['host'] ?? '');

        if (
            !in_array($scheme, ['http', 'https'], true)
            || $host === ''
            || isset($parts['user'])
            || isset($parts['pass'])
        ) {
            throw new RuntimeException(
                'Unsupported resolution source URL.'
            );
        }

        $path = $parts['path'] ?? '/';

        if ($path === '' || $path === '/') {
            throw new RuntimeException(
                'Generic website homepages are not allowed.'
            );
        }

        if ($this->isSearchResultPage($host, $path)) {
            throw new RuntimeException(
                'Search engine result pages are not allowed.'
            );
        }

        $port = isset($parts['port'])
            ? ':' . $parts['port']
            : '';

        $query = isset($parts['query'])
            ? '?' . $parts['query']
            : '';

        return "{$scheme}://{$host}{$port}{$path}{$query}";
    }

    private function isSearchResultPage(
        string $host,
        string $path
    ): bool {
        $path = strtolower(rtrim($path, '/'));

        if (
            preg_match('/(^|\.)google\.[a-z.]+$/i', $host)
            && in_array($path, ['/search', '/url'], true)
        ) {
            return true;
        }

        if (
            preg_match('/(^|\.)bing\.com$/i', $host)
            && $path === '/search'
        ) {
            return true;
        }

        if (
            preg_match('/(^|\.)yahoo\.com$/i', $host)
            && $path === '/search'
        ) {
            return true;
        }

        if (
            preg_match('/(^|\.)duckduckgo\.com$/i', $host)
            && in_array($path, ['/html', '/lite'], true)
        ) {
            return true;
        }

        return false;
    }
}
