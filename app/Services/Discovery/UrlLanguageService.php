<?php

namespace App\Services\Discovery;

final class UrlLanguageService
{
    // ISO 639-1 plus the common URL alias ua (normalized to uk).
    private const CODES = 'aa ab ae af ak am an ar as av ay az ba be bg bh bi bm bn bo br bs ca ce ch co cr cs cu cv cy da de dv dz ee el en eo es et eu fa ff fi fj fo fr fy ga gd gl gn gu gv ha he hi ho hr ht hu hy hz ia id ie ig ii ik io is it iu ja jv ka kg ki kj kk kl km kn ko kr ks ku kv kw ky la lb lg li ln lo lt lu lv mg mh mi mk ml mn mr ms mt my na nb nd ne ng nl nn no nr nv ny oc oj om or os pa pi pl ps pt qu rm rn ro ru rw sa sc sd se sg si sk sl sm sn so sq sr ss st su sv sw ta te tg th ti tk tl tn to tr ts tt tw ty ug uk ur uz ve vi vo wa wo xh yi yo za zh zu';

    public static function normalize(string $value): ?string
    {
        $value = strtolower(trim($value));
        if (!preg_match('/^([a-z]{2})(?:[-_][a-z]{2,4})?(?:[-_][a-z]{2}|[-_][0-9]{3})?$/D', $value, $m)) return null;
        $code = match ($m[1]) { 'ua' => 'uk', 'iw' => 'he', 'in' => 'id', 'ji' => 'yi', default => $m[1] };
        return in_array($code, explode(' ', self::CODES), true) ? $code : null;
    }

    public static function allows(string $url, string $expected): bool
    {
        $expected = self::normalize($expected);
        if ($expected === null) return true;
        $parts = parse_url($url);
        if ($parts === false) return true;
        $markers = [];
        $segments = explode('/', trim($parts['path'] ?? '', '/'));
        // Only a leading locale segment; ordinary article slugs are not inspected.
        $markers[] = rawurldecode($segments[0] ?? '');
        $host = explode('.', strtolower($parts['host'] ?? ''));
        if (count($host) >= 3 && $host[0] !== 'www') $markers[] = $host[0];
        parse_str($parts['query'] ?? '', $query);
        foreach ($query as $key => $value) {
            if (in_array(strtolower((string) $key), ['lang', 'language', 'locale', 'hl'], true) && is_string($value)) $markers[] = $value;
        }
        foreach ($markers as $marker) {
            $language = self::normalize($marker);
            if ($language !== null && $language !== $expected) return false;
        }
        return true;
    }
}
