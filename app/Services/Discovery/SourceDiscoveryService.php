<?php

namespace App\Services\Discovery;

use App\Models\Source;
use Carbon\CarbonInterface;
use Carbon\CarbonImmutable;
use DOMDocument;
use DOMXPath;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use SimpleXMLElement;
use Throwable;

class SourceDiscoveryService
{
    private const WORK_SECONDS = 1680;
    private const CACHE_TTL = 2592000;
    private const REQUEST_TIMEOUT = 10;
    private const MAX_CONSECUTIVE_FAILURES = 25;
    private const HTTP_429_INITIAL_COOLDOWN = 60;
    private const HTTP_429_COOLDOWN_STEP = 30;
    private const HTTP_429_MAX_COOLDOWN = 300;
    private const MIN_REQUEST_INTERVAL_US = 2_000_000;
    private const MAX_REQUEST_INTERVAL_US = 15_000_000;
    private const MAX_PENDING_URLS = 50000;
    private const MAX_HTML_SECTION_DEPTH = 1;
    private const MAX_VISITED_URLS = 8000;
    private const MAX_REQUESTS_PER_RUN = 250;
    private const MAX_LINKS_PER_PAGE = 500;
    private const MIN_SECTION_ARTICLE_LINKS = 11;
    private const MAX_REDIRECTS = 4;
    private const REVISIT_SECONDS = 7200;
    private const MAX_DEPTH = 5;
    private const MAX_BODY_BYTES = 5_000_000;

    private string $sourceLanguage = '';
    private array $languageRejectedUrls = [];

    private CarbonImmutable $windowFrom;
    private CarbonImmutable $windowTo;

    public function __construct(
        private readonly SourceCrawledUrlService $crawledUrls,
    ) {
    }

    /** Read-only entry point probe. No crawl checkpoint or article writes. */
    public function probeEntryPoint(Source $source, string $url, ?string $type = null): array
    {
        $this->initializeLanguage($source);
        $domain = SourceUrlScope::domain((string) $source->domain);
        if (in_array($type, ['rss', 'atom'], true)) {
            $domain = SourceUrlScope::feedDomain($domain, $url) ?? $domain;
        }
        if (!$this->allowedUrl($url, $domain)) {
            return ['status' => 0, 'reason' => 'invalid_url', 'url' => $url, 'redirects' => 0];
        }

        $state = ['robots' => [], 'probe' => true];
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $this->loadRobots($host, $domain, $state);
        return $this->fetch($url, $domain, $state);
    }

    public function discover(
        Source $source,
        CarbonInterface $from,
        CarbonInterface $to,
        ?callable $onArticle = null,
        array $strategies = [],
        ?string $crawlIdentity = null,
        bool $universal = true,
        ?callable $shouldContinue = null,
    ): array {
        if ($from->greaterThanOrEqualTo($to)) {
            throw new RuntimeException('Invalid discovery time window.');
        }
        $this->initializeLanguage($source);
        $this->windowFrom = CarbonImmutable::instance($from);
        $this->windowTo = CarbonImmutable::instance($to);

        $domain = strtolower(trim((string) $source->domain));
        $domain = preg_replace('~^https?://~i', '', $domain);
        $domain = preg_replace('/^www\./', '', explode('/', $domain)[0]);
        if (!preg_match('/^(?=.{4,253}$)[a-z0-9-]+(?:\.[a-z0-9-]+)+$/', $domain)) {
            throw new RuntimeException('Invalid source domain.');
        }

        $key = 'discovery:crawl:v16-url-language:' . ($crawlIdentity ?? 'legacy') . ':' . $source->id
            . ':' . $this->windowFrom->getTimestamp()
            . ':' . $this->windowTo->getTimestamp();
        $state = Cache::store('file')->get($key);
        $isNewCrawl = !is_array($state) || !isset($state['queue'], $state['visited']) || ($state['crawl_complete'] ?? false);

        if ($isNewCrawl) {
            $state = ['queue' => [], 'visited' => [], 'robots' => [], 'retry' => []];
        }

        $state['robots'] ??= [];
        $state['terminal_urls'] ??= [];
        $state['source_id'] = $source->id;
        $state['negative_checks'] = [];
        $state['listings'] ??= [];
        $state['strategy_roots'] ??= [];
        $state['external_feed_roots'] ??= [];
        $state['strategy_results'] ??= [];
        $state['listing_roots'] ??= [];
        $state['listing_fingerprints'] ??= [];
        $state['listing_diagnostics'] ??= [];
        $state['attempts'] ??= [];
        $state['retry'] ??= [];
        $state['cooldown_until'] ??= 0;
        $state['request_interval_us'] ??= self::MIN_REQUEST_INTERVAL_US;
        $state['success_streak'] ??= 0;
        $state['http_429_streak'] ??= 0;
        $now = time();
        $state['visited'] = array_filter(
            $state['visited'],
            static fn ($v) => is_numeric($v) && (int) $v > $now - self::CACHE_TTL
        );
        $state['visited'] = array_slice($state['visited'], -self::MAX_VISITED_URLS, null, true);
        // Retry timestamps must be preserved for URLs still in the queue.
        $state['retry'] = array_filter(
            $state['retry'],
            static fn ($v) => is_numeric($v) && (int) $v > $now
        );

        $oldQueue = $state['queue'];
        $state['queue'] = [];
        $state['queued_index'] = [];
        foreach ($oldQueue as $item) {
            if (is_string($item)) {
                $this->enqueue($state, $item, $domain, 2);
            } elseif (is_array($item) && isset($item['url'])) {
                $this->enqueue(
                    $state,
                    (string) $item['url'],
                    $domain,
                    (int) ($item['depth'] ?? 2),
                    (int) ($item['priority'] ?? 2)
                );
            }
        }

        // Start from the configured edition, not guessed host aliases or feeds.
        if ($isNewCrawl) {
            $state['source_root'] = $universal ? $this->normalizeUrl((string) $source->base_url) : null;
            $state['source_root_readable'] = false;
            $state['fallback_seeded'] = !$universal;
            if ($universal && $state['source_root']) {
                $this->enqueue($state, $state['source_root'], $domain, 0, -20, true);
            } elseif (!$universal) {
                $this->seedStrategies($state, $domain, $strategies);
            }
        }
        $articles = [];
        $found = 0;
        $requests = 0;
        $failed = 0;
        $stats = ['rss' => 0, 'sitemap' => 0, 'html' => 0, 'redirects' => 0,
            'blocked_robots' => 0, 'http_403' => 0, 'http_404' => 0, 'http_429' => 0,
            'other_errors' => 0, 'enqueued' => 0, 'skipped_duplicate' => 0];
        foreach (['article_candidates', 'article_saved', 'article_missing_date', 'article_invalid_date', 'article_missing_title', 'article_missing_content', 'article_outside_window', 'article_explicit_outside_window', 'article_invalid_url', 'article_rejected', 'listing_pages'] as $counter) $stats[$counter] = 0;
        $seenThisRun = [];
        $emitted = [];
        $started = microtime(true);
        $consecutiveFailures = 0;

        $deferredInRow = 0;
        while (
            $state['queue'] !== []
            && $requests < self::MAX_REQUESTS_PER_RUN
            && microtime(true) - $started < self::WORK_SECONDS
        ) {
            if ($shouldContinue && !$shouldContinue()) break;
            // A 429 applies to the source, not just the rejected URL.
            if ((int) $state['cooldown_until'] > time()) {
                break;
            }
            usort($state['queue'], static fn ($a, $b) => $a['priority'] <=> $b['priority']);
            $item = array_shift($state['queue']);
            unset($state['queued_index'][$item['url']]);
            $url = $item['url'];
            $depth = $item['depth'];

            $entryDomain = $this->entryDomain($state, $url, $domain);
            if (isset($state['terminal_urls'][$url])) {
                $stats['skipped_duplicate']++;
                continue;
            }
            if (
                isset($seenThisRun[$url])
                || !$this->allowedUrl($url, $entryDomain)
                || $this->isExpiredDatedSitemap($url) || $this->isNonContentUrl($url)
            ) {
                $stats['skipped_duplicate']++;
                $deferredInRow = 0;
                continue;
            }

            $host = strtolower((string) parse_url($url, PHP_URL_HOST));
            if (!$this->robotsAllowed($url, $state['robots'][$host]['rules'] ?? [])) {
                $stats['blocked_robots']++;
                $state['terminal_urls'][$url] = true;
                foreach ($state['strategy_roots'][$url] ?? [] as $id) $state['strategy_results'][$id] = false;
                $deferredInRow = 0;
                continue;
            }

            // Keep delayed URLs in the queue. If every remaining URL is
            // delayed, end this batch without claiming crawl completion.
            if (($state['retry'][$url] ?? 0) > time()) {
                $state['queue'][] = $item;
                $state['queued_index'][$url] = true;
                $deferredInRow++;
                if ($deferredInRow >= count($state['queue'])) {
                    break;
                }
                continue;
            }

            $deferredInRow = 0;
            if (
                isset($state['visited'][$url])
                && time() - (int) $state['visited'][$url] < $this->revisitInterval($url)
            ) {
                continue;
            }

            // Only previously processed article pages can be skipped permanently.
            // Indexes, pagination, RSS and sitemaps must remain refreshable.
            if (
                $url !== ($state['source_root'] ?? null)
                && $this->isPermanentArticleUrl($url)
                && !isset($state['listings'][$url])
                && $this->crawledUrls->isProcessed((int) $source->id, $url)
            ) {
                $state['terminal_urls'][$url] = true;
                $stats['skipped_duplicate']++;
                unset($state['retry'][$url]);
                continue;
            }

            $seenThisRun[$url] = true;
            if ($entryDomain !== $domain && !isset($state['robots'][$host])) {
                $probe = $state['probe'] ?? false;
                $state['probe'] = true;
                $this->loadRobots($host, $entryDomain, $state);
                $state['probe'] = $probe;
            }
            $isSourceRoot = $url === ($state['source_root'] ?? null);
            if ($isSourceRoot) {
                // Robots rules apply, but its sitemap hints are fallback seeds.
                $state['suppress_robots_sitemaps'] = true;
            }
            $result = $this->fetch($url, $entryDomain, $state);
            unset($state['suppress_robots_sitemaps']);
            $requests++;

            if (($result['reason'] ?? '') === 'language_mismatch') {
                $state['terminal_urls'][$url] = true;
                unset($state['retry'][$url]);
                foreach ($state['strategy_roots'][$url] ?? [] as $id) $state['strategy_results'][$id] = false;
                continue;
            }
            if (!isset($result['body'])) {
                $failed++;
                $status = (int) ($result['status'] ?? 0);
                $bucket = match ($status) {
                    403 => 'http_403',
                    404, 410 => 'http_404',
                    429 => 'http_429',
                    default => 'other_errors',
                };
                $stats[$bucket]++;
                $state['attempts'][$url] = ($state['attempts'][$url] ?? 0)+1;
                if (in_array($status,[403,404,410,413],true)) foreach ($state['strategy_roots'][$url] ?? [] as $id) $state['strategy_results'][$id] = false;

                // Permanent responses are skipped; temporary failures
                // remain queued until their retry timestamp is reached.
                if (in_array($status, [403, 404, 410, 413], true) || ($status !== 429 && $state['attempts'][$url] >= 3)) {
                    unset($state['retry'][$url]);
                    $state['terminal_urls'][$url] = true;
                    if (in_array($status, [404, 410], true)) {
                        Cache::store('file')->put($this->negativeKey($state, $url), true, 604800);
                    }
                } else {
                    if ($status === 429) {
                        $state['http_429_streak'] = (int) $state['http_429_streak'] + 1;
                        $delay = min(
                            self::HTTP_429_MAX_COOLDOWN,
                            self::HTTP_429_INITIAL_COOLDOWN
                            + ($state['http_429_streak'] - 1) * self::HTTP_429_COOLDOWN_STEP
                        );
                    } else {
                        $delay = 1800;
                    }
                    $state['retry'][$url] = time() + $delay;
                    $state['queue'][] = $item;
                    $state['queued_index'][$url] = true;
                }

                if ($status === 429) {
                    $state['cooldown_until'] = max(
                        (int) $state['cooldown_until'],
                        (int) $state['retry'][$url]
                    );
                    $state['request_interval_us'] = min(
                        self::MAX_REQUEST_INTERVAL_US,
                        max(self::MIN_REQUEST_INTERVAL_US, (int) $state['request_interval_us'] * 2)
                    );
                    $state['success_streak'] = 0;
                    Cache::store('file')->put($key, $state, self::CACHE_TTL);
                    break;
                }

                $consecutiveFailures++;
                $state['success_streak'] = 0;
                Cache::store('file')->put($key, $state, self::CACHE_TTL);
                if ($consecutiveFailures >= self::MAX_CONSECUTIVE_FAILURES) {
                    break;
                }
                usleep((int)$state['request_interval_us']);
                continue;
            }

            $consecutiveFailures = 0;
            // A successful response resets the consecutive 429 backoff.
            $state['http_429_streak'] = 0;
            $state['success_streak']++;
            if ($state['success_streak'] >= 20) {
                $state['request_interval_us'] = max(
                    self::MIN_REQUEST_INTERVAL_US,
                    (int) floor($state['request_interval_us'] * 0.9)
                );
                $state['success_streak'] = 0;
            }
            unset($state['retry'][$url]);
            $stats['redirects'] += (int) ($result['redirects'] ?? 0);
            $discovered = [];
            $body = $result['body'];
            $effectiveUrl = $result['url'];
            if ($entryDomain !== $domain && !$this->isXml($result['type'], $body)) {
                foreach ($state['strategy_roots'][$url] ?? [] as $id) $state['strategy_results'][$id] = false;
            } elseif ($this->isXml($result['type'], $body)) {
                $kind = $this->processXml($body, $domain, $state, $discovered, $effectiveUrl, $depth);
                if ($isSourceRoot && $kind !== null) $state['source_root_readable'] = true;
                if ($kind !== null) {
                    $stats[$kind]++;
                    foreach ($state['strategy_roots'][$url] ?? [] as $id) $state['strategy_results'][$id] = true;
                }
            } elseif (
                str_contains($result['type'], 'html')
                || preg_match('~^\s*(?:<!doctype\s+html|<html\b)~i', $body)
            ) {
                $stats['html']++;
                if (isset($state['listings'][$url])) {
                    $this->processListing($body, $effectiveUrl, $domain, $state, $state['listings'][$url], $url);
                } else {
                    $readable = $this->processHtml($body, $effectiveUrl, $domain, $state, $discovered, $depth, $isSourceRoot, $stats);
                    if ($isSourceRoot) $state['source_root_readable'] = $readable;
                }
            }

            $isHtmlResponse = !$this->isXml($result['type'], $body)
                && (
                    str_contains($result['type'], 'html')
                    || preg_match('~^\s*(?:<!doctype\s+html|<html\b)~i', $body)
                );
            $processedArticlePage = false;

            foreach ($discovered as $article) {
                if (isset($emitted[$article['url']]) && ($emitted[$article['url']] || empty($article['content']))) {
                    continue;
                }
                $emitted[$article['url']] = !empty($article['content']);
                if ($onArticle !== null) {
                    $accepted = $onArticle($article);
                    if ($isHtmlResponse) $stats[$accepted !== false ? 'article_saved' : 'article_rejected']++;
                } else {
                    $articles[] = $article;
                    $accepted = true;
                }
                $found++;

                // Do not mark RSS/sitemap metadata as a fetched article page.
                // A callback returning false means the article was rejected.
                if ($isHtmlResponse && $accepted !== false && !empty($article['content'])) {
                    $processedArticlePage = true;
                }
            }

            // Save only successfully handled HTML article pages, never indexes,
            // pagination or failed HTTP requests. A DB failure prevents marking
            // the file-cache visit, so the URL can be retried.
            if ($processedArticlePage && !isset($state['listings'][$url]) && $this->isPermanentArticleUrl($url)
                && $this->isPermanentArticleUrl($effectiveUrl)) {
                $this->crawledUrls->markProcessedBatch((int) $source->id, [$url, $effectiveUrl]);
            }

            $state['terminal_urls'][$url] = true;
            $state['terminal_urls'][$effectiveUrl] = true;
            $state['visited'][$url] = time();
            $state['visited'][$effectiveUrl] = time();
            $state['visited'] = array_slice($state['visited'], -self::MAX_VISITED_URLS, null, true);
            $stats['enqueued'] = count($state['queue']);
            Cache::store('file')->put($key, $state, self::CACHE_TTL);
            // Pace requests to the source; 429 will increase this interval.
            if ($state['queue'] !== []) {
                usleep((int) $state['request_interval_us']);
            }
        }

        if ($universal && $state['queue'] === [] && !$state['source_root_readable'] && !$state['fallback_seeded']) {
            $state['fallback_seeded'] = true;
            foreach ([$domain, 'www.' . $domain] as $host) {
                $this->loadRobots($host, $domain, $state);
                foreach (['/rss', '/feed', '/rss.xml', '/feed.xml', '/sitemap.xml', '/sitemap_index.xml'] as $path) {
                    $this->enqueue($state, 'https://' . $host . $path, $domain, 0, 0, true);
                }
            }
            foreach ($state['robots'] as $robots) {
                foreach ($robots['sitemaps'] ?? [] as $sitemap) $this->enqueue($state, $sitemap, $domain, 0, 0);
            }
            $this->seedStrategies($state, $domain, $strategies);
        }
        unset($state['queued_index']);
        $state['crawl_complete'] = $state['queue'] === [];
        $nextAttemptAt = null;
        if (!$state['crawl_complete']) {
            $nextAttemptAt = max(time(), (int) $state['cooldown_until']);
            if ($nextAttemptAt <= time()) {
                $ready = false;
                $earliest = null;
                foreach ($state['queue'] as $pending) {
                    $retryAt = (int) ($state['retry'][$pending['url']] ?? 0);
                    if ($retryAt <= time()) {
                        $ready = true;
                        break;
                    }
                    $earliest = $earliest === null ? $retryAt : min($earliest, $retryAt);
                }
                $nextAttemptAt = $ready ? time() : ($earliest ?? time());
            }
        }
        Cache::store('file')->put($key, $state, self::CACHE_TTL);
        // Discovery never invokes Gemini.
        $http200 = ['html' => $stats['html'] > 0, 'rss' => $stats['rss'] > 0, 'sitemap' => $stats['sitemap'] > 0];
        $stats['language_mismatch'] = count($this->languageRejectedUrls);
        $raw = array_merge($stats, [
            'requests' => $requests, 'articles' => $found, 'failed_requests' => $failed,
            'remaining_urls' => count($state['queue']), 'crawl_complete' => $state['queue'] === [],
            'next_attempt_at' => $nextAttemptAt, 'cooldown_until' => (int) $state['cooldown_until'],
            'http_200' => $http200, 'http_429_streak' => (int) $state['http_429_streak'],
            'gemini_fallback' => !$universal,
            'source_root_readable' => $state['source_root_readable'],
            'source_root_links' => $state['source_root_links'] ?? null,
            'source_root_main_links' => $state['source_root_main_links'] ?? null,
            'fallback_seeded' => $state['fallback_seeded'],
            'strategy_results' => $state['strategy_results'],
            'listing_diagnostics' => $state['listing_diagnostics'],
            'window_from' => $this->windowFrom->toIso8601String(),
            'window_to' => $this->windowTo->toIso8601String(),
        ]);
        Log::info('Discovery crawl finished', ['source_id' => $source->id] + $raw);
        return ['articles' => $articles, 'usage' => ['google_search_count' => 0], 'raw_response' => $raw];
    }

    private function seedStrategies(array &$state, string $domain, array $strategies): void
    {
        foreach ($strategies as $strategy) {
            $entryDomain = in_array($strategy['type'], ['rss', 'atom'], true)
                ? SourceUrlScope::feedDomain($domain, $strategy['url']) : $domain;
            if (!$entryDomain || !$this->allowedUrl($strategy['url'], $entryDomain)) continue;
            $url = $this->normalizeUrl($strategy['url']);
            if (!$url || !$this->allowedUrl($url, $entryDomain)) continue;
            if ($entryDomain !== $domain) $state['external_feed_roots'][$url] = $entryDomain;
            $state['strategy_roots'][$url][] = $strategy['id'];
            if (!in_array($strategy['type'], ['rss','atom','sitemap','news_sitemap'],true)) {
                $state['listings'][$url] = $strategy['configuration'] ?? [];
                $state['listing_roots'][$url] = $url;
            }
            $this->enqueue($state,$url,$domain,0,-10,true);
        }
    }

    private function processListing(
        string $body, string $url, string $domain, array &$state,
        array $config, string $requestedUrl
    ): void {
        $root = $state['listing_roots'][$requestedUrl] ?? $requestedUrl;
        $ids = $state['strategy_roots'][$root] ?? [];
        $diagnostics = &$state['listing_diagnostics'][$root];
        $diagnostics ??= ['distinct_pages' => 0, 'repeated_pages' => 0,
            'empty_pages' => 0, 'pagination_verified' => false];
        $dom = new DOMDocument();
        if (!app(HtmlDocumentService::class)->load($dom, $body)) {
            $diagnostics['empty_pages']++;
            if ($requestedUrl === $root) foreach ($ids as $id) $state['strategy_results'][$id] = false;
            return;
        }
        $xpath = new DOMXPath($dom);
        $links = $this->listingArticleLinks($xpath, $url, $domain, $config, $state['listings']);
        if ($links === []) {
            $diagnostics['empty_pages']++;
            if ($requestedUrl === $root) foreach ($ids as $id) $state['strategy_results'][$id] = false;
            return;
        }
        $urls = array_keys($links);
        sort($urls, SORT_STRING);
        $fingerprint = hash('sha256', implode("\n", $urls));
        if (isset($state['listing_fingerprints'][$root][$fingerprint])) {
            $diagnostics['repeated_pages']++;
            return;
        }
        $state['listing_fingerprints'][$root][$fingerprint] = true;
        $diagnostics['distinct_pages']++;
        if ($requestedUrl !== $root && $diagnostics['distinct_pages'] >= 2) {
            $diagnostics['pagination_verified'] = true;
        }
        $pagination = $config['pagination'] ?? [];
        // A distinct set of links is evidence of navigation, not proof of date coverage.
        if ($urls !== []) {
            foreach ($ids as $id) $state['strategy_results'][$id] = true;
        }
        foreach ($urls as $articleUrl) {
            $this->enqueue($state, $articleUrl, $domain, 1, 1);
        }
        foreach (app(PaginationService::class)->next($xpath, $pagination, $url) as $href) {
            $next = $this->absoluteUrl($url, $href);
            $next = $next && $this->allowedUrl($next, $domain) ? $this->normalizeUrl($next) : null;
            if (!$next || !$this->allowedUrl($next, $domain) || isset($state['listings'][$next])
                || $next === $url || $next === $requestedUrl) continue;
            if ($this->enqueue($state, $next, $domain, 0, 2)) {
                $state['listings'][$next] = $config;
                $state['listing_roots'][$next] = $root;
            }
        }
    }

    private function listingArticleLinks(
        DOMXPath $xpath, string $url, string $domain, array $config, array $knownListings
    ): array {
        $selector = $config['article_link_selector'] ?? null;
        $links = [];
        foreach (app(ListingParserService::class)->links($xpath, $selector) as $href) {
            $absolute = $this->absoluteUrl($url, $href);
            if (!$absolute || !$this->allowedUrl($absolute, $domain)
                || (!$selector && !$this->likelyArticle($absolute))) continue;
            $normalized = $this->normalizeUrl($absolute);
            if (!$normalized || !$this->allowedUrl($normalized, $domain)
                || $this->isNonContentUrl($normalized) || isset($knownListings[$normalized])) continue;
            $links[$normalized] = true;
        }
        return $links;
    }

    public function inspectListing(Source $source, string $body, string $url, array $config = []): array
    {
        $result = ['parsed' => false, 'article_candidates_count' => 0,
            'sample_urls' => [], 'listing_fingerprint' => null,
            'next_page_urls' => [], 'pagination_detected' => false, 'warnings' => []];
        $this->initializeLanguage($source);
        $domain = $source->domain;
        if (!$this->allowedUrl($url, $domain) || trim($body) === '') {
            $result['warnings'][] = 'invalid_listing_input';
            return $result;
        }
        $dom = new DOMDocument();
        if (!app(HtmlDocumentService::class)->load($dom, $body)) {
            $result['warnings'][] = 'html_parse_failed';
            return $result;
        }
        $result['parsed'] = true;
        $xpath = new DOMXPath($dom);
        $normalized = $this->normalizeUrl($url);
        $known = [$url => true];
        if ($normalized !== null) $known[$normalized] = true;
        $urls = array_keys($this->listingArticleLinks($xpath, $url, $domain, $config, $known));
        sort($urls, SORT_STRING);
        $result['article_candidates_count'] = count($urls);
        $result['sample_urls'] = array_slice($urls, 0, 5);
        if ($urls !== []) $result['listing_fingerprint'] = hash('sha256', implode("\n", $urls));
        else $result['warnings'][] = 'no_article_candidates';
        $nextUrls = [];
        foreach (app(PaginationService::class)->next($xpath, $config['pagination'] ?? [], $url) as $href) {
            $next = $this->absoluteUrl($url, $href);
            $next = $next && $this->allowedUrl($next, $domain) ? $this->normalizeUrl($next) : null;
            if (!$next || !$this->allowedUrl($next, $domain) || isset($known[$next])) continue;
            $nextUrls[$next] = true;
        }
        $result['next_page_urls'] = array_keys($nextUrls);
        $result['pagination_detected'] = $nextUrls !== [];
        return $result;
    }

    private function revisitInterval(string $url): int
    {
        $path = strtolower((string) parse_url($url, PHP_URL_PATH));
        if ($path === '/' || preg_match('~/(rss|feed)(\.xml)?/?$~', $path)) {
            return 900;
        }
        if (str_contains($path, 'sitemap')) {
            return 3600;
        }
        return $this->likelyArticle($url) ? 604800 : self::REVISIT_SECONDS;
    }

    private function loadRobots(string $host, string $domain, array &$state): void
    {
        if (isset($state['robots'][$host]['checked']) && time() - $state['robots'][$host]['checked'] < 86400) {
            return;
        }
        $url = 'https://' . $host . '/robots.txt';
        $response = $this->fetch($url, $domain, $state);
        if (!isset($response['body'])) {
            // A missing robots.txt (404/410) imposes no rules; access errors fail closed.
            $missing = in_array((int) ($response['status'] ?? 0), [404, 410], true);
            $state['robots'][$host] = ['checked' => time(), 'rules' => $missing ? [] : [['allow' => false, 'path' => '/']]];
            return;
        }
        $state['robots'][$host] = ['checked' => time(), 'rules' => $this->parseRobots($response['body'])];
        if ($state['probe'] ?? false) {
            return;
        }
        foreach (preg_split('/\R/', $response['body']) as $line) {
            if (preg_match('~^\s*Sitemap:\s*(\S+)~i', $line, $m)) {
                $state['robots'][$host]['sitemaps'][] = $m[1];
                if (!($state['suppress_robots_sitemaps'] ?? false)) $this->enqueue($state, $m[1], $domain, 0, 0);
            }
        }
    }

    private function fetch(string $url, string $domain, array &$state): array
    {
        $redirects = 0;
        $seen = [];
        while ($redirects <= self::MAX_REDIRECTS) {
            if (!$this->allowedUrl($url, $domain) || isset($seen[$url])) {
                return ['status' => 0, 'reason' => 'invalid_url_or_redirect_loop', 'url' => $url, 'redirects' => $redirects];
            }
            $seen[$url] = true;
            $host = strtolower((string) parse_url($url, PHP_URL_HOST));
            if ((parse_url($url, PHP_URL_PATH) ?: '/') !== '/robots.txt'
                && !isset($state['robots'][$host])) {
                $this->loadRobots($host, $domain, $state);
            }
            if ((parse_url($url, PHP_URL_PATH) ?: '/') !== '/robots.txt' &&
                !$this->robotsAllowed($url, $state['robots'][$host]['rules'] ?? [])) {
                return ['status' => 403, 'reason' => 'robots_denied_or_unavailable', 'url' => $url, 'redirects' => $redirects];
            }
            if ($state['probe'] ?? false) {
                if (isset($state['probe_last_request'])) {
                    $remaining = self::MIN_REQUEST_INTERVAL_US - (int) ((microtime(true) - $state['probe_last_request']) * 1000000);
                    if ($remaining > 0) usleep($remaining);
                }
                $state['probe_last_request'] = microtime(true);
            }
            try {
                $response = Http::withoutRedirecting()->timeout(self::REQUEST_TIMEOUT)->connectTimeout(5)
                    ->withHeaders(['User-Agent' => 'PredictionContentBot/1.0',
                        'Accept' => 'text/html,application/rss+xml,application/atom+xml,application/xml,text/xml'])
                    ->get($url);
                $status = $response->status();
                if (in_array($status, [301, 302, 303, 307, 308], true)) {
                    $location = $response->header('Location');
                    $next = $location ? $this->absoluteUrl($url, $location) : null;
                    if ($next !== null && !$this->languageAllowed($next)) {
                        return ['status' => 0, 'reason' => 'language_mismatch', 'url' => $next, 'redirects' => $redirects + 1];
                    }
                    if ($next === null || !$this->allowedUrl($next, $domain)) {
                        return ['status' => $status, 'reason' => 'redirect_not_allowed', 'url' => $url, 'redirects' => $redirects];
                    }
                    $url = $next;
                    $redirects++;
                    continue;
                }
                if ($status !== 200) {
                    Log::debug('Discovery HTTP rejected', ['url' => $url, 'status' => $status]);
                    return ['status' => $status, 'retry_after' => 60,
                        'reason' => 'http_' . $status, 'url' => $url,
                        'type' => strtolower($response->header('Content-Type', '')),
                        'redirects' => $redirects,
                        'challenge' => strtolower((string) $response->header('cf-mitigated')) === 'challenge'];
                }
                $body = $response->body();
                if (strlen($body) > self::MAX_BODY_BYTES) {
                    return ['status' => 413, 'reason' => 'body_limit_or_invalid_compression', 'url' => $url, 'redirects' => $redirects];
                }
                if (str_ends_with(strtolower((string) parse_url($url, PHP_URL_PATH)), '.gz')) {
                    $decoded = @gzdecode($body);
                    if ($decoded === false || strlen($decoded) > 10_000_000) {
                        return ['status' => 413, 'reason' => 'body_limit_or_invalid_compression', 'url' => $url, 'redirects' => $redirects];
                    }
                    $body = $decoded;
                }
                $contentType = strtolower($response->header('Content-Type', ''));
                if (!$this->isXml($contentType, $body) && (str_contains($contentType, 'html')
                        || preg_match('~^\s*(?:<!doctype\s+html|<html\b)~i', $body))) {
                    $body = app(HtmlDocumentService::class)->normalize($body, $contentType);
                }
                return ['body' => $body, 'type' => $contentType,
                    'url' => $url, 'status' => 200, 'redirects' => $redirects];
            } catch (Throwable $e) {
                Log::warning('Discovery HTTP error', ['url' => $url, 'error' => $e->getMessage()]);
                return ['status' => 0, 'reason' => 'request_exception', 'url' => $url, 'redirects' => $redirects];
            }
        }
        return ['status' => 310, 'reason' => 'redirect_limit', 'url' => $url, 'redirects' => $redirects];
    }

    private function isXml(string $type, string $body): bool
    {
        return str_contains($type, 'xml') ||
            (bool) preg_match('~^(?:\xEF\xBB\xBF)?\s*(?:<\?xml|<(?:rss|feed|urlset|sitemapindex)\b)~i', $body);
    }

    private function processXml(string $body, string $domain, array &$state, array &$articles, string $baseUrl, int $depth): ?string
    {
        $previous = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string($body, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
            if ($xml === false) {
                return null;
            }
            $root = strtolower($xml->getName());
            if ($root === 'sitemapindex' || $root === 'urlset') {
                foreach ($xml->children() as $item) {
                    $loc = $this->absoluteUrl($baseUrl, trim((string) $item->loc));
                    if ($loc === null) {
                        continue;
                    }
                    if ($root === 'sitemapindex') {
                        $lastmod = trim((string) $item->lastmod);
                        if ($lastmod !== '' && $this->isDefinitelyOldDate($lastmod)) {
                            continue;
                        }
                        $this->enqueue($state, $loc, $domain, $depth + 1, 0);
                    } else {
                        $news = $item->children('http://www.google.com/schemas/sitemap-news/0.9');
                        $newsItem = $news->news;
                        $newsTitle = trim((string) ($newsItem->title ?? ''));
                        $newsDate = trim((string) ($newsItem->publication_date ?? ''));
                        if ($newsDate !== '' && !$this->isRecentDate($newsDate)) {
                            continue;
                        }
                        $lastmod = trim((string) $item->lastmod);
                        if ($newsDate === '' && $lastmod !== '' && $this->isDefinitelyOldDate($lastmod)) {
                            continue;
                        }
                        if ($newsTitle !== '' && $newsDate !== '') {
                            $this->addArticle($articles, $loc, $newsTitle, $newsDate, '', $domain);
                        }
                        if ($this->likelyArticle($loc)) {
                            $this->enqueue($state, $loc, $domain, $depth + 1, 1);
                        }
                    }
                }
                return 'sitemap';
            }
            if ($root === 'rss') {
                foreach ($xml->channel->item as $item) {
                    $url = $this->absoluteUrl($baseUrl, trim((string) $item->link));
                    if ($url === null) {
                        continue;
                    }
                    $publishedAt = trim((string) $item->pubDate);
                    if (!$this->isRecentDate($publishedAt)) {
                        continue;
                    }
                    $this->addArticle($articles, $url, (string) $item->title, $publishedAt,
                        (string) $item->description, $domain);
                    $this->enqueue($state, $url, $domain, $depth + 1, 1);
                }
                return 'rss';
            }
            if ($root === 'feed') {
                foreach ($xml->entry as $entry) {
                    $url = null;
                    foreach ($entry->link as $link) {
                        $attrs = $link->attributes();
                        if (!isset($attrs['rel']) || (string) $attrs['rel'] === 'alternate') {
                            $url = $this->absoluteUrl($baseUrl, (string) $attrs['href']);
                            break;
                        }
                    }
                    if ($url === null) {
                        continue;
                    }
                    $publishedAt = trim((string) ($entry->published ?: $entry->updated));
                    if (!$this->isRecentDate($publishedAt)) {
                        continue;
                    }
                    $this->addArticle($articles, $url, (string) $entry->title,
                        $publishedAt, (string) $entry->summary, $domain);
                    $this->enqueue($state, $url, $domain, $depth + 1, 1);
                }
                return 'rss';
            }
            return null;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private function processHtml(
        string $body,
        string $url,
        string $domain,
        array &$state,
        array &$articles,
        int $depth,
        bool $isSourceRoot,
        array &$stats
    ): bool {
        $dom = new DOMDocument();
        $previous = libxml_use_internal_errors(true);

        try {
            if (!app(HtmlDocumentService::class)->load($dom, $body)) {
                return false;
            }

            $xpath = new DOMXPath($dom);
            $canonical = trim((string) $xpath->evaluate('string(//link[@rel="canonical"]/@href)'));
            $articleUrl = $canonical !== '' ? $this->absoluteUrl($url, $canonical) : $url;
            $date = $this->meta($xpath, ['article:published_time', 'datePublished', 'pubdate']);
            $structuredBody = null;

            // JSON-LD is common on news sites that do not expose article:published_time.
            foreach ($xpath->query('//script[@type="application/ld+json"]') as $script) {
                $data = json_decode($script->textContent, true);
                if (!is_array($data)) {
                    continue;
                }
                $stack = [$data];
                while ($stack !== []) {
                    $item = array_pop($stack);
                    if (!is_array($item)) {
                        continue;
                    }
                    $type = $item['@type'] ?? null;
                    $types = is_array($type) ? $type : [$type];
                    if (array_intersect($types, ['Article', 'NewsArticle', 'BlogPosting', 'ReportageNewsArticle', 'AnalysisNewsArticle']) !== []) {
                        if (is_string($item['articleBody'] ?? null) && trim($item['articleBody']) !== '') {
                            $structuredBody = trim($item['articleBody']);
                        }
                    }
                    // A publication date can belong to a Quiz or another page type.
                    // Match its page identity before trusting non-article metadata.
                    $entity = $item['mainEntityOfPage'] ?? $item['url'] ?? $item['@id'] ?? null;
                    if (is_array($entity)) $entity = $entity['@id'] ?? $entity['url'] ?? null;
                    $samePage = is_string($entity) && $this->normalizeUrl($entity) !== null
                        && $this->normalizeUrl($entity) === $this->normalizeUrl($articleUrl ?? $url);
                    if ($date === '' && is_string($item['datePublished'] ?? null)
                        && ($samePage || ($entity === null && array_intersect($types, ['Article', 'NewsArticle', 'BlogPosting', 'ReportageNewsArticle', 'AnalysisNewsArticle']) !== []))) {
                        $date = $item['datePublished'];
                    }
                    foreach (['@graph', 'mainEntity'] as $key) {
                        if (isset($item[$key]) && is_array($item[$key])) {
                            $stack[] = $item[$key];
                        }
                    }
                    if (array_is_list($item)) {
                        foreach ($item as $child) {
                            if (is_array($child)) {
                                $stack[] = $child;
                            }
                        }
                    }
                }
            }

            $candidates = [];
            foreach ($xpath->query('//a[@href] | //link[@href and (@type="application/rss+xml" or @type="application/atom+xml")]') as $link) {
                $absolute = $this->absoluteUrl($url, $link->getAttribute('href'));
                $absolute = $absolute ? $this->normalizeUrl($absolute) : null;
                if (!$absolute || !$this->allowedUrl($absolute, $domain)
                    || $this->isNonContentUrl($absolute) || $this->isExpiredDatedSitemap($absolute)
                    || $absolute === $this->normalizeUrl($url)) continue;
                $candidates[$absolute] = $this->likelyArticle($absolute) ? 1 : 2;
            }
            $readable = $candidates !== [] || trim((string) $xpath->evaluate('string(//body)')) !== '';
            if ($isSourceRoot && $candidates === [] && !$xpath->query('//main | //article | //h1 | //p')->length) return false;
            if (!$readable) return false;
            $mainLinks = [];
            $mainQuery = app(HtmlDocumentService::class)->mainLinkQuery($xpath);
            foreach ($xpath->query($mainQuery) ?: [] as $link) {
                $absolute = $this->absoluteUrl($url, $link->getAttribute('href'));
                $absolute = $absolute ? $this->normalizeUrl($absolute) : null;
                if ($absolute !== null && isset($candidates[$absolute])) $mainLinks[$absolute] = true;
            }
            // Navigation links are useful for discovery, not classification.
            if ($isSourceRoot) {
                $state['source_root_links'] = count($candidates);
                $state['source_root_main_links'] = count($mainLinks);
            }
            foreach ($candidates as $candidate => $priority) {
                $this->enqueue($state, $candidate, $domain, $depth + 1, $priority);
            }
            if ($isSourceRoot || count($mainLinks) > 10) {
                $stats['listing_pages']++;
                return true;
            }
            $stats['article_candidates']++;
            if ($date === '') {
                $date = trim((string) $xpath->evaluate('string((//*[@itemprop="datePublished"]/@datetime | //*[@itemprop="datePublished"]/@content)[1])'));
            }
            $dateResult = $this->findDocumentDate($body, $xpath, $date);
            $date = $dateResult['date'];
            $title = $this->meta($xpath, ['og:title', 'twitter:title']);
            $title = $title ?: trim((string) $xpath->evaluate('string(//h1[1])'));
            $content = $structuredBody ?? app(HtmlDocumentService::class)->articleBody($xpath);
            $valid = true;
            if ($articleUrl === null || !$this->allowedUrl($articleUrl, $domain) || $this->isNonContentUrl($articleUrl)) {
                $stats['article_invalid_url']++;
                $valid = false;
            }
            if (trim($title) === '') { $stats['article_missing_title']++; $valid = false; }
            if ($content === null || trim($content) === '') { $stats['article_missing_content']++; $valid = false; }
            if ($date === null) {
                $stats[$dateResult['reason']]++;
                $valid = false;
            }
            if ($valid) {
                $this->addArticle($articles, $articleUrl, $title, $date,
                    $this->meta($xpath, ['og:description', 'description']), $domain, $content);
            }
            return true;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /** Search the entire document, retaining explicit publication dates as preferred candidates. */
    private function findDocumentDate(string $body, DOMXPath $xpath, string $preferred): array
    {
        $timezone = $this->windowFrom->getTimezone();
        $dates = [];
        $matched = false;
        $add = static function (string $value) use (&$dates, $timezone): ?CarbonImmutable {
            try {
                $parsed = CarbonImmutable::parse($value, $timezone);
                $dates[$parsed->getTimestamp()] = $parsed;
                return $parsed;
            } catch (Throwable) {
                return null;
            }
        };
        $preferredDate = null;
        if (trim($preferred) !== '') {
            $matched = true;
            $preferredDate = $add($preferred);
        }
        if ($preferredDate !== null) {
            return $preferredDate->betweenIncluded($this->windowFrom, $this->windowTo)
                ? ['date' => $preferredDate->toIso8601String(), 'reason' => null]
                : ['date' => null, 'reason' => 'article_explicit_outside_window'];
        }

        $text = html_entity_decode($body, ENT_QUOTES | ENT_HTML5, 'UTF-8')
            . "\n" . $xpath->document->textContent;
        $pattern = '~(?<![0-9])(?:(?<y>19[0-9]{2}|20[0-9]{2})[-./](?<m>[0-9]{1,2})[-./](?<d>[0-9]{1,2})|(?<dd>[0-9]{1,2})[-./](?<mm>[0-9]{1,2})[-./](?<yy>19[0-9]{2}|20[0-9]{2}))(?:[T\s]+(?<h>[0-9]{1,2}):(?<i>[0-9]{2})(?::(?<s>[0-9]{2})(?:\.[0-9]+)?)?(?<tz>Z|[+-][0-9]{2}:?[0-9]{2})?)?(?![0-9])~u';
        preg_match_all($pattern, $text, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        foreach ($matches as $match) {
            $matched = true;
            $year = (int) ($match['y'] ?? $match['yy']);
            $month = (int) ($match['m'] ?? $match['mm']);
            $day = (int) ($match['d'] ?? $match['dd']);
            $hour = (int) ($match['h'] ?? 0);
            $minute = (int) ($match['i'] ?? 0);
            $second = (int) ($match['s'] ?? 0);
            if (!checkdate($month, $day, $year) || $hour > 23 || $minute > 59 || $second > 59) continue;
            $add(sprintf('%04d-%02d-%02d %02d:%02d:%02d%s', $year, $month, $day, $hour, $minute, $second, $match['tz'] ?? ''));
        }
        if ($preferredDate !== null && $preferredDate->betweenIncluded($this->windowFrom, $this->windowTo)) {
            return ['date' => $preferredDate->toIso8601String(), 'reason' => null];
        }
        ksort($dates, SORT_NUMERIC);
        foreach ($dates as $candidate) {
            if ($candidate->betweenIncluded($this->windowFrom, $this->windowTo)) {
                return ['date' => $candidate->toIso8601String(), 'reason' => null];
            }
        }
        return ['date' => null, 'reason' => $dates !== [] ? 'article_outside_window' : ($matched ? 'article_invalid_date' : 'article_missing_date')];
    }

    private function isNonContentUrl(string $url): bool
    {
        $path = strtolower((string) parse_url($url, PHP_URL_PATH));
        return (bool) preg_match(
            '~(?:^|/)(?:stiri-despre|tag|tags|topic|topics|author|authors|search|login|register|account|privacy|terms|contact|user|wp-admin|about|about-us|o-nas|kontakt|impressum)(?:/|$)~i',
            $path
        );
    }

    private function addArticle(
        array &$articles,
        string $url,
        string $title,
        string $date,
        string $summary,
        string $domain,
        ?string $content = null
    ): void {
        if (
            !$this->allowedUrl($url, $domain)
            || trim($title) === ''
            || !$this->isRecentDate($date)
        ) {
            return;
        }

        $content = $content !== null
            ? trim($content)
            : null;

        $articles[$url] = [
            'url' => $url,
            'title' => trim(strip_tags($title)),
            'published_at' => date(DATE_ATOM, strtotime($date)),
            'summary' => trim(strip_tags($summary)) ?: null,
            'content' => $content !== '' ? $content : null,
        ];
    }


    private function meta(DOMXPath $xpath, array $names): string
    {
        foreach ($xpath->query('//meta[@content]') as $node) {
            $key = strtolower($node->getAttribute('property') ?: $node->getAttribute('name'));
            if (in_array($key, array_map('strtolower', $names), true)) {
                return trim($node->getAttribute('content'));
            }
        }
        return '';
    }

    private function enqueue(array &$state, string $url, string $domain, int $depth = 0, int $priority = 2, bool $force = false): bool
    {
        if (!$this->allowedUrl($url, $this->entryDomain($state, $url, $domain))) return false;
        $url = $this->normalizeUrl($url);
        if ($url === null || $depth > self::MAX_DEPTH || !$this->allowedUrl($url, $this->entryDomain($state, $url, $domain)) || $this->isExpiredDatedSitemap($url) || $this->isNonContentUrl($url)) {
            return false;
        }
        if (isset($state['terminal_urls'][$url])) return false;
        if (isset($state['source_id']) && $url !== ($state['source_root'] ?? null)) {
            $state['negative_checks'][$url] ??= Cache::store('file')->has($this->negativeKey($state, $url));
            if ($state['negative_checks'][$url]) return false;
        }
        if (!$force && isset($state['visited'][$url]) && time() - (int) $state['visited'][$url] < $this->revisitInterval($url)) {
            return false;
        }
        if (isset($state['queued_index'][$url])) {
            foreach ($state['queue'] as &$item) {
                if ($item['url'] !== $url) {
                    continue;
                }
                $item['priority'] = min($item['priority'], $priority);
                $item['depth'] = min($item['depth'], $depth);
                return false;
            }
            unset($item);
        }
        // No silent truncation: discarding pending URLs would make
        // crawl_complete unreliable. A high cap is a safety limit only.
        if (count($state['queue']) >= self::MAX_PENDING_URLS) {
            throw new RuntimeException('Discovery queue capacity exceeded; pending URLs were not discarded.');
        }
        $state['queue'][] = ['url' => $url, 'depth' => $depth, 'priority' => $priority];
        $state['queued_index'][$url] = true;
        return true;
    }

    /**
     * Restrict permanent deduplication to article-like URLs.
     * A .html extension alone is not enough: news sites use it for pagination.
     */
    private function negativeKey(array $state, string $url): string
    {
        return 'discovery:http-missing:' . $state['source_id'] . ':' . hash('sha256', $url);
    }

    private function isPermanentArticleUrl(string $url): bool
    {
        $path = strtolower((string) parse_url($url, PHP_URL_PATH));

        if ($path === '/' || $this->isNonContentUrl($url)
            || str_contains($path, 'sitemap')
            || preg_match('~/(?:rss|feed)(?:\.xml)?/?$~i', $path)
            || preg_match('~(?:^|/)(?:pagina|page|pagination|paginare)[-_/]?\d+(?:\.html?)?/?$~i', $path)
            || preg_match('~/(?:ultimele-stiri|latest-news)/?$~i', $path)) {
            return false;
        }

        return $this->likelyArticle($url);
    }

    private function likelyArticle(string $url): bool
    {
        $path = strtolower((string) parse_url($url, PHP_URL_PATH));
        if ($this->isNonContentUrl($url)) {
            return false;
        }
        return (bool) preg_match('~\.(?:html?|php)$~i', $path)
            || (bool) preg_match('~/(?:20\d{2}/\d{1,2}/|\d{6,}|[^/]{40,})(?:/|$)~', $path);
    }

    private function normalizeUrl(string $url): ?string
    {
        $url = trim(html_entity_decode($url, ENT_QUOTES | ENT_HTML5));
        if ($url === '') {
            return null;
        }
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            return null;
        }
        $path = $parts['path'] ?? '/';
        $path = preg_replace('~/+~', '/', $path);
        $segments = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '..') {
                array_pop($segments);
            } elseif ($segment !== '' && $segment !== '.') {
                $segments[] = $segment;
            }
        }
        $path = '/' . implode('/', $segments);
        $query = [];
        parse_str($parts['query'] ?? '', $query);
        foreach (array_keys($query) as $key) {
            if (preg_match('/^(utm_|fbclid$|gclid$|mc_)/i', $key)) {
                unset($query[$key]);
            }
        }
        ksort($query);
        return strtolower($parts['scheme']) . '://' . strtolower($parts['host']) . $path .
            ($query !== [] ? '?' . http_build_query($query) : '');
    }

    private function isRecentDate(string $date): bool
    {
        if (trim($date) === '') {
            return false;
        }
        try {
            $published = CarbonImmutable::parse($date);
            return $published->betweenIncluded($this->windowFrom, $this->windowTo);
        } catch (Throwable) {
            return false;
        }
    }

    private function isDefinitelyOldDate(string $date): bool
    {
        try {
            return CarbonImmutable::parse($date)->lt($this->windowFrom);
        } catch (Throwable) {
            return false;
        }
    }

    private function isExpiredDatedSitemap(string $url): bool
    {
        $path = strtolower((string) parse_url($url, PHP_URL_PATH));
        if (!str_contains($path, 'sitemap')) {
            return false;
        }
        $cutoff = $this->windowFrom;
        // Monthly sitemap: skip only if the whole month precedes the cutoff.
        if (preg_match('~(?<!\d)(20\d{2})[./_-](0?[1-9]|1[0-2])(?!\d)~', $path, $m)) {
            return CarbonImmutable::create((int) $m[1], (int) $m[2], 1)
                ->endOfMonth()->lt($cutoff);
        }
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        if (isset($query['yyyy'], $query['mm'], $query['dd'])
            && ctype_digit((string) $query['yyyy'])
            && ctype_digit((string) $query['mm'])
            && ctype_digit((string) $query['dd'])
            && checkdate((int) $query['mm'], (int) $query['dd'], (int) $query['yyyy'])) {
            return CarbonImmutable::create(
                (int) $query['yyyy'], (int) $query['mm'], (int) $query['dd']
            )->endOfDay()->lt($cutoff);
        }
        return false;
    }

    private function absoluteUrl(string $base, string $href): ?string
    {
        $href = trim(html_entity_decode($href, ENT_QUOTES | ENT_HTML5));
        if ($href === '' || str_starts_with($href, '#') ||
            preg_match('~^(mailto:|tel:|javascript:|data:)~i', $href)) {
            return null;
        }
        if (str_starts_with($href, '//')) {
            return 'https:' . $href;
        }
        if (preg_match('~^https?://~i', $href)) {
            return $href;
        }
        $parts = parse_url($base);
        if (!isset($parts['host'])) {
            return null;
        }
        $origin = 'https://' . $parts['host'];
        if (str_starts_with($href, '/')) {
            return $origin . $href;
        }
        if (str_starts_with($href, '?')) {
            return $origin . ($parts['path'] ?? '/') . $href;
        }
        $path = $parts['path'] ?? '/';
        $directory = substr($path, 0, strrpos($path, '/') + 1);
        $segments = [];
        foreach (explode('/', $directory . $href) as $segment) {
            if ($segment === '..') {
                array_pop($segments);
            } elseif ($segment !== '' && $segment !== '.') {
                $segments[] = $segment;
            }
        }
        return $origin . '/' . implode('/', $segments);
    }

    private function entryDomain(array $state, string $url, string $domain): string
    {
        if (isset($state['external_feed_roots'][$url])) {
            return SourceUrlScope::feedDomain($domain, $url) ?? $domain;
        }
        return $domain;
    }

    private function initializeLanguage(Source $source): void
    {
        $this->sourceLanguage = UrlLanguageService::normalize((string) $source->language?->code) ?? '';
        $this->languageRejectedUrls = [];
    }

    private function languageAllowed(string $url): bool
    {
        if (UrlLanguageService::allows($url, $this->sourceLanguage)) return true;
        $this->languageRejectedUrls[$url] = true;
        return false;
    }

    private function allowedUrl(string $url, string $domain): bool
    {
        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $parts = parse_url($url);
        if (strtolower($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) ||
            isset($parts['pass']) || (isset($parts['port']) && (int) $parts['port'] !== 443)) {
            return false;
        }
        $host = strtolower($parts['host'] ?? '');
        if (!in_array($host, [$domain, 'www.' . $domain], true)) {
            return false;
        }
        if (!$this->languageAllowed($url)) return false;
        return !preg_match('~\.(jpg|jpeg|png|gif|webp|svg|pdf|zip|mp4|mp3|css|js|woff2?)$~i',
            $parts['path'] ?? '');
    }

    private function parseRobots(string $body): array
    {
        $groups = [];
        $agents = [];
        $rules = [];
        foreach (preg_split('/\R/', $body) as $line) {
            $line = trim(explode('#', $line, 2)[0]);
            if ($line === '') {
                continue;
            }
            if (preg_match('/^User-agent:\s*(.+)$/i', $line, $m)) {
                if ($agents !== [] && $rules !== []) {
                    $groups[] = ['agents' => $agents, 'rules' => $rules];
                    $agents = [];
                    $rules = [];
                }
                $agents[] = strtolower(trim($m[1]));
            } elseif (preg_match('/^(Allow|Disallow):\s*(.*)$/i', $line, $m)) {
                $rules[] = ['allow' => strtolower($m[1]) === 'allow', 'path' => trim($m[2])];
            }
        }
        if ($agents !== []) {
            $groups[] = ['agents' => $agents, 'rules' => $rules];
        }
        $specific = [];
        $general = [];
        foreach ($groups as $group) {
            if (in_array('predictioncontentbot', $group['agents'], true)) {
                $specific = array_merge($specific, $group['rules']);
            } elseif (in_array('*', $group['agents'], true)) {
                $general = array_merge($general, $group['rules']);
            }
        }
        return $specific !== [] ? $specific : $general;
    }

    private function robotsAllowed(string $url, array $rules): bool
    {
        $path = (parse_url($url, PHP_URL_PATH) ?: '/') .
            (($query = parse_url($url, PHP_URL_QUERY)) ? '?' . $query : '');
        $bestLength = -1;
        $allowed = true;
        foreach ($rules as $rule) {
            $pattern = (string) $rule['path'];
            if ($pattern === '') {
                continue;
            }
            $regex = '~^' . str_replace('\\*', '.*', preg_quote(rtrim($pattern, '$'), '~')) .
                (str_ends_with($pattern, '$') ? '$' : '') . '~';
            if (preg_match($regex, $path) && strlen($pattern) >= $bestLength) {
                $bestLength = strlen($pattern);
                $allowed = (bool) $rule['allow'];
            }
        }
        return $allowed;
    }
}
