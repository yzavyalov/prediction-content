<?php

namespace App\Services\Discovery;

use App\Models\DiscoverySourceAnalysis;

class SourceAnalysisPromptBuilder
{
    public function build(DiscoverySourceAnalysis $analysis): string
    {
        $run = $analysis->discoveryRun;
        $url = $run->source->base_url;
        $from = $run->window_from->toDateString();
        $to = $run->window_to->toDateString();

        return <<<PROMPT
Find real entry points for collecting news articles published by {$url} between {$from} and {$to}.

Use the supplied URL as the starting point for discovery.
Preserve the website edition represented by that URL.
Do not switch to another language edition or add language-specific URL prefixes on your own.
Discover entry points linked to or serving the supplied website edition.

Use Google Search to discover the site's RSS/Atom feeds (including publisher-hosted feeds on other domains), XML sitemaps, chronological news listings, category listings and date archives. Search for direct feed URLs, not articles about RSS. Look for archives or paginated listings that can cover the entire requested period, even when a feed covers only recent news.

Return the best available complementary entry points, not just one strategy. Include useful candidates found in search even if their availability or coverage cannot be confirmed; PHP will verify them. Do not invent URLs or return individual articles. Prefer direct URLs over redirect aliases when known.

Allowed types: rss, atom, sitemap, news_sitemap, chronological_listing, category_listing, pagination, date_archive, search_listing.
Return only a JSON array of objects with exactly two fields: "type" and "url". Use absolute HTTPS URLs without Markdown. Order by usefulness for the requested period. Do not repeat URLs. Return [] only if no relevant entry point can be found after searching.
PROMPT;
    }
}
