<?php

namespace App\Services\Discovery;

class DiscoveryCapabilitiesService
{
    public const SUPPORTED = 'supported';

    public const PARTIAL = 'partial';

    public const UNSUPPORTED = 'unsupported';

    public function getCapabilities(): array
    {
        return [
            'discovery' => $this->discovery(),
            'pagination' => $this->pagination(),
            'extraction' => $this->extraction(),
            'verification' => $this->verification(),
        ];
    }

    private function discovery(): array
    {
        return [
            'rss' => self::SUPPORTED,
            'atom' => self::SUPPORTED,
            'sitemap' => self::SUPPORTED,
            'sitemap_index' => self::SUPPORTED,
            'news_sitemap' => self::SUPPORTED,

            'chronological_listing' => self::SUPPORTED,
            'category_listing' => self::SUPPORTED,

            'date_archive' => self::PARTIAL,
            'search_listing' => self::PARTIAL,

            'server_rendered_html' => self::SUPPORTED,
            'hybrid_rendered_html' => self::PARTIAL,

            'client_rendered_html' => self::UNSUPPORTED,
            'public_json_api' => self::UNSUPPORTED,
            'ajax_requests' => self::UNSUPPORTED,
            'javascript_execution' => self::UNSUPPORTED,

            'cross_domain_discovery' => self::UNSUPPORTED,
            'regional_subdomains' => self::UNSUPPORTED,
        ];
    }

    private function pagination(): array
    {
        return [
            'next_page_link' => self::SUPPORTED,
            'numbered_page_links' => self::SUPPORTED,
            'query_parameter' => self::SUPPORTED,

            'path_pagination' => self::PARTIAL,
            'automatic_pagination_detection' => self::PARTIAL,

            'offset_pagination' => self::UNSUPPORTED,
            'cursor_pagination' => self::UNSUPPORTED,
            'load_more' => self::UNSUPPORTED,
            'infinite_scroll' => self::UNSUPPORTED,

            'year_archive_navigation' => self::UNSUPPORTED,
            'month_archive_navigation' => self::UNSUPPORTED,
            'day_archive_navigation' => self::UNSUPPORTED,
            'date_range_navigation' => self::UNSUPPORTED,
        ];
    }

    private function extraction(): array
    {
        return [
            'article_title' => self::SUPPORTED,
            'article_summary' => self::SUPPORTED,
            'article_publication_date' => self::SUPPORTED,
            'article_content' => self::PARTIAL,
            'article_canonical_url' => self::SUPPORTED,

            'article_modification_date' => self::UNSUPPORTED,
            'article_language_detection' => self::UNSUPPORTED,

            'rss_metadata' => self::SUPPORTED,
            'atom_metadata' => self::SUPPORTED,

            'html_meta_tags' => self::SUPPORTED,
            'open_graph' => self::PARTIAL,
            'json_ld' => self::PARTIAL,
            'html_article_element' => self::SUPPORTED,

            'listing_css_selectors' => self::PARTIAL,
            'configurable_article_selectors' => self::UNSUPPORTED,
            'configurable_xpath' => self::UNSUPPORTED,
            'configurable_json_paths' => self::UNSUPPORTED,

            'timezone_detection' => self::PARTIAL,
            'character_encoding_detection' => self::PARTIAL,
        ];
    }

    private function verification(): array
    {
        return [
            'http_status_check' => self::SUPPORTED,
            'redirect_handling' => self::SUPPORTED,
            'robots_txt' => self::SUPPORTED,

            'response_format_detection' => self::PARTIAL,
            'listing_page_detection' => self::PARTIAL,
            'individual_article_detection' => self::PARTIAL,

            'article_date_validation' => self::SUPPORTED,
            'requested_date_range_filtering' => self::SUPPORTED,

            'canonical_url_deduplication' => self::SUPPORTED,
            'repeated_listing_detection' => self::SUPPORTED,
            'pagination_verification' => self::PARTIAL,

            'chronological_order_verification' => self::UNSUPPORTED,
            'historical_depth_verification' => self::UNSUPPORTED,
            'date_range_coverage_assessment' => self::UNSUPPORTED,
            'coverage_gap_detection' => self::UNSUPPORTED,

            'strategy_reliability_tracking' => self::PARTIAL,
            'strategy_reuse' => self::SUPPORTED,
            'strategy_failure_diagnostics' => self::PARTIAL,
        ];
    }
}
