<?php
namespace App\Services\Discovery;

use DOMXPath;

/** Restricted CSS subset; never evaluates model-provided XPath or code. */
class ListingParserService
{
    public function links(DOMXPath $xpath, ?string $selector): array
    {
        $query = $selector ? $this->compile($selector) : '//a[@href]';
        if ($query === null) return [];
        $result = [];
        foreach ($xpath->query($query) ?: [] as $node) {
            if ($node instanceof \DOMElement && $node->hasAttribute('href')) $result[] = $node->getAttribute('href');
            else foreach ($xpath->query('.//a[@href]', $node) ?: [] as $link) $result[] = $link->getAttribute('href');
        }
        return array_values(array_unique($result));
    }

    public function compile(string $selector): ?string
    {
        $parts = preg_split('/\s+/', trim($selector));
        $query = '';
        foreach ($parts as $part) {
            if (!preg_match('/^([a-z][a-z0-9-]*|\*)?((?:[.#][a-zA-Z0-9_-]+)*)(\[href\])?$/i', $part, $m) || $part === '') return null;
            $query .= '//'.($m[1] ?: '*');
            preg_match_all('/([.#])([a-zA-Z0-9_-]+)/', $m[2], $tokens, PREG_SET_ORDER);
            foreach ($tokens as $token) $query .= $token[1] === '#' ? "[@id='{$token[2]}']" : "[contains(concat(' ',normalize-space(@class),' '),' {$token[2]} ')]";
            if (!empty($m[3])) $query .= '[@href]';
        }
        return $query ?: null;
    }
}
