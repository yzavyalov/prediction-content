<?php

return [
    // Explicitly trusted external RSS/Atom hosts, keyed by source domain.
    'external_feed_hosts' => json_decode((string) env('DISCOVERY_EXTERNAL_FEED_HOSTS', '{}'), true) ?: [],
    // Activation is deferred until the adaptive crawler is integrated.
    'adaptive_enabled' => env('DISCOVERY_ADAPTIVE_ENABLED', false),
    'analysis_refresh_hours' => (int) env('DISCOVERY_ANALYSIS_REFRESH_HOURS', 168),
    'analysis_concurrency' => (int) env('DISCOVERY_ANALYSIS_CONCURRENCY', 1),
];
