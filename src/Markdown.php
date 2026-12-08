<?php

declare(strict_types=1);

namespace Stand;

/**
 * Bia's Markdown, ready for Telegram's rich Markdown, which reads `$…$` as
 * math and `<…>` as HTML: both are escaped outside code, so a price or an
 * angle bracket shows as written.
 */
final class Markdown
{
    public static function prepare(string $text): string
    {
        $out = [];
        $fence = null;
        foreach (explode("\n", $text) as $line) {
            if (preg_match('/^\s*(`{3,}|~{3,})/', $line, $match) === 1) {
                $mark = $match[1][0];
                if ($fence === null) {
                    $fence = $mark;
                } elseif ($fence === $mark) {
                    $fence = null;
                }
                $out[] = $line;
                continue;
            }
            $out[] = $fence !== null ? $line : self::inline($line);
        }
        return implode("\n", $out);
    }

    /**
     * Cuts text into parts of at most $limit characters, at a blank line
     * where it can, else at a line's end, else where it must.
     *
     * @return list<string>
     */
    public static function split(string $text, int $limit): array
    {
        $parts = [];
        $text = trim($text);
        while (mb_strlen($text) > $limit) {
            $head = mb_substr($text, 0, $limit);
            $cut = mb_strrpos($head, "\n\n");
            if ($cut === false || $cut < $limit / 2) {
                $cut = mb_strrpos($head, "\n");
            }
            if ($cut === false || $cut < $limit / 2) {
                $cut = $limit;
            }
            $parts[] = rtrim(mb_substr($text, 0, $cut));
            $text = ltrim(mb_substr($text, $cut));
        }
        if ($text !== '') {
            $parts[] = $text;
        }
        return $parts;
    }

    private static function inline(string $line): string
    {
        // Code spans keep what they hold; the rest is escaped.
        $pieces = preg_split('/(`+[^`]*`+)/', $line, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$line];
        foreach ($pieces as $index => $piece) {
            if ($index % 2 === 0) {
                $pieces[$index] = (string) preg_replace('/(?<!\\\\)([$<])/', '\\\\$1', $piece);
            }
        }
        return implode('', $pieces);
    }
}
