<?php

declare(strict_types=1);

namespace Capell\Search\Support;

/**
 * Wraps query matches in <mark> inside already-escaped text without ever cutting an HTML entity
 * (a search for "amp" must not turn &amp; into &<mark>amp</mark>;). A result may hold the words of a
 * query apart from each other, so each word is marked where a word starts with it.
 */
final class HighlightsEscapedText
{
    public static function apply(string $escapedText, string $query): string
    {
        $needle = htmlspecialchars(trim($query), ENT_QUOTES, 'UTF-8');

        if ($needle === '') {
            return $escapedText;
        }

        $segments = preg_split('/(&(?:#\d+|#x[0-9a-f]+|[a-z][a-z0-9]*);)/i', $escapedText, -1, PREG_SPLIT_DELIM_CAPTURE);

        if ($segments === false) {
            return $escapedText;
        }

        $pattern = '/(' . implode('|', [preg_quote($needle, '/'), ...self::wordPatterns($needle)]) . ')/iu';

        foreach ($segments as $index => $segment) {
            if ($index % 2 === 0) {
                $segments[$index] = preg_replace($pattern, '<mark>$1</mark>', $segment) ?? $segment;
            }
        }

        return implode('', $segments);
    }

    /**
     * @return list<string>
     */
    private static function wordPatterns(string $needle): array
    {
        $words = preg_split('/\s+/u', $needle);

        if ($words === false || count($words) < 2) {
            return [];
        }

        $words = array_filter($words, static fn (string $word): bool => mb_strlen($word) > 1);
        usort($words, static fn (string $first, string $second): int => mb_strlen($second) <=> mb_strlen($first));

        return array_map(static fn (string $word): string => '(?<![\pL\pN])' . preg_quote($word, '/'), $words);
    }
}
