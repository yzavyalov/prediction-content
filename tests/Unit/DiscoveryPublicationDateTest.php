<?php

namespace Tests\Unit;

use App\Services\Discovery\SourceDiscoveryService;
use Carbon\CarbonImmutable;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class DiscoveryPublicationDateTest extends TestCase
{
    public function test_explicit_date_is_not_replaced_by_recent_unrelated_date(): void
    {
        $this->assertSame('article_explicit_outside_window', $this->resolve('2024-07-14T07:30:01+02:00')['reason']);
    }

    public function test_recent_explicit_date_is_preserved(): void
    {
        $this->assertSame('2026-12-13T10:00:00+00:00', $this->resolve('2026-12-13T10:00:00Z')['date']);
    }

    public function test_missing_explicit_date_uses_document_fallback(): void
    {
        $this->assertSame('2026-12-14T00:00:00+00:00', $this->resolve('')['date']);
    }

    private function resolve(string $preferred): array
    {
        $reflection = new ReflectionClass(SourceDiscoveryService::class);
        $service = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('windowFrom')->setValue($service, CarbonImmutable::parse('2026-12-07T15:14:30Z'));
        $reflection->getProperty('windowTo')->setValue($service, CarbonImmutable::parse('2026-12-14T15:14:30Z'));
        $html = '<html><body><p>14.07.2024</p><footer>14.12.2026</footer></body></html>';
        $dom = new DOMDocument();
        $dom->loadHTML($html);
        return $reflection->getMethod('findDocumentDate')->invoke($service, $html, new DOMXPath($dom), $preferred);
    }
}
