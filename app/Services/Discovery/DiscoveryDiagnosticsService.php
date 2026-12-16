<?php
namespace App\Services\Discovery;
use App\Models\DiscoveryRun;
class DiscoveryDiagnosticsService
{
    public function record(DiscoveryRun $run, string $stage, array $raw): void
    {
        $data = $run->crawl_diagnostics ?? [];
        $previous = $data[$stage] ?? [];
        foreach (['requests','articles','failed_requests','rss','sitemap','html','http_403','http_404','http_429','other_errors','blocked_robots','article_candidates','article_saved','article_missing_date','article_invalid_date','article_missing_title','article_missing_content','article_outside_window','article_explicit_outside_window','article_invalid_url','article_rejected','listing_pages','language_mismatch'] as $key) $previous[$key] = ($previous[$key] ?? 0) + ($raw[$key] ?? 0);
        $previous['last_cycle'] = $raw;
        $data[$stage] = $previous;
        $run->update(['crawl_diagnostics'=>$data]);
    }
}
