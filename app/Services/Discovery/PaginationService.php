<?php

namespace App\Services\Discovery;

use DOMXPath;

class PaginationService
{
    private const MAX_PAGE_NUMBER = 1000000;

    public function next(
        DOMXPath $xpath,
        array $config,
        ?string $currentUrl = null
    ): array {
        $type = $config['type'] ?? null;

        if ($type === 'none') {
            return [];
        }

        /*
         * Prefer explicitly configured pagination links.
         */
        if (!empty($config['selector'])) {
            $links = app(ListingParserService::class)
                ->links($xpath, $config['selector']);

            if ($links !== []) {
                return $this->uniqueLinks($links);
            }
        }

        /*
         * Prefer navigation links actually present
         * in the publisher's HTML.
         */
        $links = $this->findNextLinks($xpath);

        if ($links !== []) {
            return $this->uniqueLinks($links);
        }

        /*
         * Try numbered pagination links.
         */
        $links = $this->findNumberedLinks($xpath);

        if ($links !== []) {
            return $this->uniqueLinks($links);
        }

        /*
         * Query-parameter pagination is a candidate
         * that must be verified by the crawler.
         */
        if (
            $currentUrl !== null
            && in_array(
                $type,
                ['query_parameter', null],
                true
            )
            && !empty($config['parameter'])
        ) {
            $nextUrl = $this->buildNextUrl(
                $currentUrl,
                $config
            );

            return $nextUrl !== null
                ? [$nextUrl]
                : [];
        }

        return [];
    }

    private function findNextLinks(
        DOMXPath $xpath
    ): array {
        $result = [];

        $nodes = $xpath->query(
            '//a[@href] | //link[@href]'
        );

        foreach ($nodes ?: [] as $node) {
            $rel = strtolower(
                $node->getAttribute('rel')
            );

            if (preg_match(
                '/(?:^|\s)next(?:\s|$)/',
                $rel
            )) {
                $result[] = $node->getAttribute('href');

                continue;
            }

            $labels = [
                $node->textContent,
                $node->getAttribute('aria-label'),
                $node->getAttribute('title'),
            ];

            foreach ($labels as $label) {
                $label = mb_strtolower(
                    trim($label)
                );

                if (preg_match(
                    '/^(?:next|next page|'
                    . 'următoarea|urmatoarea|'
                    . 'pagina următoare|pagina urmatoare|'
                    . 'следующая|следующая страница|'
                    . 'wczytaj więcej|załaduj więcej|pokaż więcej|następna|następna strona|load more|show more|more articles|voir plus|mehr laden|cargar más|carica altro|'
                    . '›|»|→)$/u',
                    $label
                )) {
                    $result[] =
                        $node->getAttribute('href');

                    break;
                }
            }
        }

        return $result;
    }

    private function findNumberedLinks(
        DOMXPath $xpath
    ): array {
        $result = [];

        $nodes = $xpath->query(
            '//*[contains('
            . 'concat(" ",normalize-space(@class)," "),'
            . '" pagination "'
            . ')]//a[@href]'
        );

        foreach ($nodes ?: [] as $node) {
            $label = trim($node->textContent);

            if (!ctype_digit($label)) {
                continue;
            }

            $result[] = $node->getAttribute('href');
        }

        return $result;
    }

    public function buildNextUrl(
        string $currentUrl,
        array $config
    ): ?string {
        $parameter = $config['parameter'] ?? null;

        if (
            !is_string($parameter)
            || !preg_match(
                '/^[a-zA-Z0-9_-]{1,64}$/D',
                $parameter
            )
        ) {
            return null;
        }

        if (
            !filter_var(
                $currentUrl,
                FILTER_VALIDATE_URL
            )
            || preg_match(
                '/[\\\\\x00-\x20]/',
                $currentUrl
            )
        ) {
            return null;
        }

        $parts = parse_url($currentUrl);

        if (
            $parts === false
            || strtolower($parts['scheme'] ?? '') !== 'https'
            || empty($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['fragment'])
            || ($parts['port'] ?? 443) !== 443
        ) {
            return null;
        }

        $queryParts = [];

        if (!empty($parts['query'])) {
            $queryParts = explode(
                '&',
                $parts['query']
            );
        }

        $parameterIndex = null;
        $currentPage = null;

        /*
         * Preserve unrelated query parameters,
         * including repeated parameter names.
         */
        foreach ($queryParts as $index => $pair) {
            [$key, $value] = array_pad(
                explode('=', $pair, 2),
                2,
                ''
            );

            if (urldecode($key) !== $parameter) {
                continue;
            }

            /*
             * Ambiguous repeated pagination parameters
             * must not be modified automatically.
             */
            if ($parameterIndex !== null) {
                return null;
            }

            $value = urldecode($value);

            if (
                !ctype_digit($value)
                || strlen($value) > 7
            ) {
                return null;
            }

            $parameterIndex = $index;
            $currentPage = (int) $value;
        }

        /*
         * When the initial URL has no page parameter,
         * assume page 1 unless another start page
         * was explicitly supplied.
         *
         * This assumption requires verification.
         */
        if ($currentPage === null) {
            $currentPage = $config['start_page'] ?? 1;
        }

        if (
            !is_int($currentPage)
            || $currentPage < 0
            || $currentPage >= self::MAX_PAGE_NUMBER
        ) {
            return null;
        }

        $nextPage = $currentPage + 1;

        $newPair = rawurlencode($parameter)
            . '='
            . $nextPage;

        if ($parameterIndex !== null) {
            $queryParts[$parameterIndex] = $newPair;
        } else {
            $queryParts[] = $newPair;
        }

        $nextUrl = 'https://'
            . $parts['host'];

        if (isset($parts['port'])) {
            $nextUrl .= ':' . $parts['port'];
        }

        $nextUrl .= $parts['path'] ?? '/';

        $nextUrl .= '?'
            . implode('&', $queryParts);

        if (
            $nextUrl === $currentUrl
            || strlen($nextUrl) > 2048
        ) {
            return null;
        }

        return $nextUrl;
    }

    private function uniqueLinks(
        array $links
    ): array {
        $result = [];

        foreach ($links as $link) {
            if (!is_string($link)) {
                continue;
            }

            $link = trim($link);

            if (
                $link === ''
                || strlen($link) > 2048
                || str_starts_with($link, '#')
                || preg_match(
                    '/[\\\\\x00-\x20]/',
                    $link
                )
                || preg_match(
                    '/^(?:javascript|data|mailto|tel):/i',
                    $link
                )
            ) {
                continue;
            }

            $result[] = $link;
        }

        return array_values(
            array_unique($result)
        );
    }
}
