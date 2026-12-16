<?php

namespace App\Services\Discovery;

use DOMDocument;
use DOMXPath;

class HtmlDocumentService
{
    public function normalize(string $body, string $contentType): string
    {
        $encoding = null;
        foreach (["\xEF\xBB\xBF" => 'UTF-8', "\xFF\xFE" => 'UTF-16LE', "\xFE\xFF" => 'UTF-16BE'] as $bom => $name) {
            if (str_starts_with($body, $bom)) {
                $encoding = $name;
                $body = substr($body, strlen($bom));
                break;
            }
        }
        if ($encoding === null && preg_match('/charset\s*=\s*["\']?([a-z0-9_-]+)/i', $contentType, $m)) {
            $encoding = $m[1];
        }
        if ($encoding === null && preg_match('/<meta\b[^>]*charset\s*=\s*["\']?([a-z0-9_-]+)/i', substr($body, 0, 8192), $m)) {
            $encoding = $m[1];
        }
        $encoding ??= mb_check_encoding($body, 'UTF-8') ? 'UTF-8' : 'Windows-1252';
        try {
            return mb_convert_encoding($body, 'UTF-8', $encoding);
        } catch (\ValueError $e) {
            return mb_check_encoding($body, 'UTF-8') ? $body : mb_convert_encoding($body, 'UTF-8', 'Windows-1252');
        }
    }

    public function load(DOMDocument $dom, string $body): bool
    {
        // libxml's HTML parser otherwise defaults to a legacy encoding.
        $loaded = @$dom->loadHTML('<?xml encoding="UTF-8">' . $body, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        if ($loaded) {
            foreach (iterator_to_array($dom->childNodes) as $node) {
                if ($node->nodeType === XML_PI_NODE && $node->nodeName === 'xml') $dom->removeChild($node);
            }
            $dom->encoding = 'UTF-8';
        }
        return $loaded;
    }

    public function mainLinkQuery(DOMXPath $xpath): string
    {
        $excluded = 'ancestor::nav or ancestor::header or ancestor::footer or ancestor::aside or ancestor::form'
            . ' or ancestor::*[@role="navigation" or @role="banner" or @role="contentinfo" or @role="complementary" or @role="menu"]';
        $links = '//a[@href and not(' . $excluded . ')]';
        // Prefer main over article: a listing can contain many article cards.
        foreach (['//main | //*[@role="main"]', '//*[@itemprop="articleBody"]', '//article'] as $query) {
            if ($xpath->query($query)->length > 0) {
                $parts = explode(' | ', $query);
                return implode(' | ', array_map(static fn ($part) => $part . $links, $parts));
            }
        }
        return '//body' . $links;
    }

    public function articleBody(DOMXPath $xpath): ?string
    {
        // Prefer explicit article body containers, then semantic article/main paragraphs.
        foreach (['//*[@itemprop="articleBody"]', '//article', '//main | //*[@role="main"]'] as $query) {
            $best = '';
            foreach ($xpath->query($query) ?: [] as $container) {
                $parts = [];
                foreach ($xpath->query('.//p[not(ancestor::nav or ancestor::aside or ancestor::footer or ancestor::header or ancestor::form or ancestor::script or ancestor::style or ancestor::*[@hidden or @aria-hidden="true" or @role="navigation" or @role="complementary" or @role="contentinfo" or @role="banner"])]', $container) ?: [] as $p) {
                    $text = trim(preg_replace('/\s+/u', ' ', $p->textContent) ?? '');
                    if ($text !== '') $parts[] = $text;
                }
                $text = implode("\n\n", array_unique($parts));
                if (mb_strlen($text) > mb_strlen($best)) $best = $text;
            }
            if ($best !== '') return $best;
        }
        return null;
    }
}
