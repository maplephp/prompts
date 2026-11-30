<?php

namespace MaplePHP\Prompts;

use InvalidArgumentException;

/** @internal */
final class SearchSelection
{
    /**
     * Copy the validated labels so a referenced value cannot change during prompting.
     *
     * @return non-empty-array<int|string, string>
     */
    public static function checkItems(array $items, string $path = 'items'): array
    {
        if ($items === []) {
            throw new InvalidArgumentException("The search items at $path require at least one choice.");
        }
        $choices = [];
        foreach ($items as $key => $label) {
            if (!is_string($label) || preg_match('/\A[[:print:]]+\z/u', $label) !== 1) {
                throw new InvalidArgumentException("Each search choice at $path must be a printable single-line UTF-8 string.");
            }
            $choices[$key] = $label;
        }
        return $choices;
    }

    /**
     * @param array<int|string, string> $items
     * @return array<int|string, string>
     */
    public static function filter(array $items, string $query): array
    {
        if ($query === '') {
            return $items;
        }
        if (preg_match('//u', $query) !== 1) {
            return [];
        }
        if (strlen($query) <= 4096) {
            $pattern = '~' . preg_quote($query, '~') . '~iu';
            return array_filter($items, static fn (string $label): bool => preg_match($pattern, $label) === 1);
        }

        // Match long queries in bounded pieces so PCRE's pattern size does not limit the input.
        preg_match_all('/.{1,1024}/su', $query, $pieces);
        if (!isset($pieces[0][0])) {
            return [];
        }
        $start = '~' . preg_quote($pieces[0][0], '~') . '~iu';
        $rest = array_map(
            static fn (string $part): string => '~\G' . preg_quote($part, '~') . '~iu',
            array_slice($pieces[0], 1)
        );
        return array_filter($items, static fn (string $label): bool => self::matchesPieces($label, $start, $rest));
    }

    /**
     * @param non-empty-string $start
     * @param list<non-empty-string> $rest
     */
    private static function matchesPieces(string $label, string $start, array $rest): bool
    {
        $offset = 0;
        while (preg_match($start, $label, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            [$text, $position] = $match[0];
            $end = $position + strlen($text);
            foreach ($rest as $pattern) {
                if (preg_match($pattern, $label, $next, 0, $end) !== 1) {
                    // Retry at the next code point because overlapping matches are possible.
                    $offset = self::characterBoundary($label, $position + 1);
                    continue 2;
                }
                $end += strlen($next[0]);
            }
            return true;
        }
        return false;
    }

    public static function clip(string $text, int $width): string
    {
        // A byte budget is a conservative column limit, including double-width glyphs.
        if (strlen($text) <= $width) {
            return $text;
        }
        $ellipsis = $width > 3 ? '...' : '';
        $end = max(0, $width - strlen($ellipsis));
        while ($end > 0 && (ord($text[$end]) & 0xc0) === 0x80) {
            $end--;
        }
        return substr($text, 0, $end) . $ellipsis;
    }

    public static function displayQuery(string $query, int $width): string
    {
        $prefix = 'Filter: ';
        $available = $width - strlen($prefix);
        if ($available <= 0 || strlen($query) <= $available) {
            return self::clip($prefix . $query, $width);
        }
        if ($available > 3) {
            $start = self::characterBoundary($query, strlen($query) - $available + 3);
            if ($start < strlen($query)) {
                return $prefix . '...' . substr($query, $start);
            }
        }
        $start = self::characterBoundary($query, strlen($query) - $available);
        return $prefix . substr($query, $start);
    }

    private static function characterBoundary(string $text, int $offset): int
    {
        while (isset($text[$offset]) && (ord($text[$offset]) & 0xc0) === 0x80) {
            $offset++;
        }
        return $offset;
    }
}
