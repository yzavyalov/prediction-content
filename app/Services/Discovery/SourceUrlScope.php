<?php

namespace App\Services\Discovery;

final class SourceUrlScope
{
    public static function domain(string $value): string
    {
        $value = strtolower(trim($value));
        $host = parse_url(str_contains($value, '://') ? $value : 'https://' . $value, PHP_URL_HOST);
        return preg_replace('/^www\./', '', (string) $host);
    }

    public static function feedDomain(string $domain, string $url): ?string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if (in_array($host, [$domain, 'www.' . $domain], true)) return $domain;
        $allowed = config('discovery.external_feed_hosts', []);
        if (!is_array($allowed)) return null;
        $hosts = $allowed[$domain] ?? [];
        if (!is_array($hosts) || !in_array($host, $hosts, true)) return null;
        if (!preg_match('/^(?=.{4,253}$)[a-z0-9-]+(?:\.[a-z0-9-]+)+$/D', $host) || filter_var($host, FILTER_VALIDATE_IP)) return null;
        return $host;
    }
}
