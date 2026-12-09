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
        /** @var array{char: string, len: int}|null $fence */
        $fence = null;
        foreach (explode("\n", $text) as $line) {
            if ($fence === null && preg_match('/^\s*(`{3,}|~{3,})/', $line, $match) === 1) {
                $fence = ['char' => $match[1][0], 'len' => strlen($match[1])];
                $out[] = $line;
                continue;
            }
            if ($fence !== null && preg_match('/^\s*' . preg_quote($fence['char'], '/') . '{' . $fence['len'] . ',}\s*$/', $line) === 1) {
                $fence = null;
                $out[] = $line;
                continue;
            }
            $out[] = $fence !== null ? $line : self::inline($line);
        }
        return implode("\n", $out);
    }

    /**
     * Cuts text into parts of at most $limit characters, at a blank line
     * where it can, else at a line's end, else where it must. When a cut
     * falls inside a fenced code block, the fence is closed and reopened.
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
            $chunk = rtrim(mb_substr($text, 0, $cut));
            $rest = ltrim(mb_substr($text, $cut), "\r\n");
            $open = self::openFence($chunk);
            if ($open !== null && $rest !== '' && $limit > mb_strlen($open['header']) + mb_strlen($open['close']) + 4) {
                $close = "\n" . $open['close'];
                if (mb_strlen($chunk) + mb_strlen($close) > $limit) {
                    $allowed = $limit - mb_strlen($close);
                    $shorter = mb_substr($chunk, 0, $allowed);
                    $nl = mb_strrpos($shorter, "\n");
                    $cut = ($nl !== false && $nl >= $allowed / 2) ? $nl : $allowed;
                    $chunk = rtrim(mb_substr($text, 0, $cut));
                    $rest = ltrim(mb_substr($text, $cut), "\r\n");
                }
                $chunk .= $close;
                $rest = $open['header'] . "\n" . $rest;
            }
            $parts[] = $chunk;
            $text = ltrim($rest);
        }
        if ($text !== '') {
            $parts[] = $text;
        }
        return $parts;
    }

    /**
     * If $text ends inside an unclosed fenced code block, returns its opening
     * header line and matching closing fence; otherwise null.
     *
     * @return array{header: string, close: string}|null
     */
    private static function openFence(string $text): ?array
    {
        /** @var array{char: string, len: int, header: string}|null $fence */
        $fence = null;
        foreach (explode("\n", $text) as $line) {
            if ($fence === null && preg_match('/^\s*(`{3,}|~{3,})/', $line, $match) === 1) {
                $fence = ['char' => $match[1][0], 'len' => strlen($match[1]), 'header' => trim($line)];
            } elseif ($fence !== null && preg_match('/^\s*' . preg_quote($fence['char'], '/') . '{' . $fence['len'] . ',}\s*$/', $line) === 1) {
                $fence = null;
            }
        }
        return $fence === null ? null : ['header' => $fence['header'], 'close' => str_repeat($fence['char'], $fence['len'])];
    }

    private static function inline(string $line): string
    {
        // Code spans keep what they hold; the rest is escaped.
        $pieces = preg_split('/(`+)(.+?)\1/', $line, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$line];
        $out = '';
        for ($i = 0, $n = count($pieces); $i < $n; $i++) {
            if ($i % 3 === 0) {
                $out .= (string) preg_replace('/(?<!\\\\)([$<])/', '\\\\$1', $pieces[$i]);
            } elseif ($i % 3 === 1) {
                $out .= $pieces[$i] . ($pieces[$i + 1] ?? '') . $pieces[$i];
            }
        }
        return $out;
    }
}
