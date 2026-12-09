<?php

declare(strict_types=1);

namespace Stand;

/**
 * Bia's Markdown as Telegram's classic HTML: bold, italic, strikethrough,
 * code, code blocks, links and quotes as they are; a heading in bold, a
 * list item after a bullet, a table in a code block with its columns lined
 * up. A block left open, as in a reply still streaming, is closed.
 */
final class Html
{
    public static function from(string $markdown): string
    {
        $lines = explode("\n", str_replace("\r\n", "\n", $markdown));
        $out = [];
        $count = count($lines);
        for ($i = 0; $i < $count; $i++) {
            $line = $lines[$i];
            // A code block, to its fence or the end.
            if (preg_match('/^\s*(`{3,}|~{3,})\s*([\w+#.-]*)/', $line, $fence) === 1) {
                $code = [];
                $close = '/^\s*' . preg_quote($fence[1][0], '/') . '{' . strlen($fence[1]) . ',}\s*$/';
                for ($i++; $i < $count && preg_match($close, $lines[$i]) !== 1; $i++) {
                    $code[] = $lines[$i];
                }
                $class = $fence[2] !== '' ? ' class="language-' . self::escape($fence[2]) . '"' : '';
                $out[] = "<pre><code{$class}>" . self::escape(implode("\n", $code)) . '</code></pre>';
                continue;
            }
            // A table: its rows, lined up in a code block.
            if (preg_match('/^\s*\|.*\|\s*$/', $line) === 1) {
                $rows = [];
                for (; $i < $count && preg_match('/^\s*\|.*\|\s*$/', $lines[$i]) === 1; $i++) {
                    $rows[] = $lines[$i];
                }
                $i--;
                $out[] = '<pre>' . self::escape(self::table($rows)) . '</pre>';
                continue;
            }
            // A quote: its lines together.
            if (preg_match('/^\s*>/', $line) === 1) {
                $quoted = [];
                for (; $i < $count && preg_match('/^\s*>\s?(.*)$/', $lines[$i], $match) === 1; $i++) {
                    $quoted[] = self::inline($match[1]);
                }
                $i--;
                $out[] = '<blockquote>' . implode("\n", $quoted) . '</blockquote>';
                continue;
            }
            if (preg_match('/^\s{0,3}#{1,6}\s+(.*?)\s*#*\s*$/', $line, $match) === 1) {
                $out[] = '<b>' . self::inline($match[1]) . '</b>';
            } elseif (preg_match('/^(\s*)[-*+]\s+\[([ xX])\]\s+(.*)$/', $line, $match) === 1) {
                $out[] = $match[1] . ($match[2] === ' ' ? '☐ ' : '☑ ') . self::inline($match[3]);
            } elseif (preg_match('/^(\s*)[-*+]\s+(.*)$/', $line, $match) === 1) {
                $out[] = $match[1] . '• ' . self::inline($match[2]);
            } elseif (preg_match('/^\s*([-*_])(\s*\1){2,}\s*$/', $line) === 1) {
                $out[] = '──────────';
            } else {
                $out[] = self::inline($line);
            }
        }
        return implode("\n", $out);
    }

    /** The text Telegram shows of some HTML: for measuring a message against its limit. */
    public static function length(string $html): int
    {
        return mb_strlen(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    private static function inline(string $text): string
    {
        // Code spans keep what they hold; the rest is formatted.
        $pieces = preg_split('/(`+)(.+?)\1/', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];
        $out = '';
        for ($i = 0, $n = count($pieces); $i < $n; $i++) {
            if ($i % 3 === 0) {
                $out .= self::format(self::escape($pieces[$i]));
            } elseif ($i % 3 === 2) {
                $out .= '<code>' . self::escape($pieces[$i]) . '</code>';
            }
        }
        return $out;
    }

    private static function format(string $text): string
    {
        $links = [];
        $text = (string) preg_replace_callback('/\[([^\]]+)\]\((https?:\/\/[^\s)"]+)\)/', static function (array $m) use (&$links): string {
            $token = "\x00LINK" . count($links) . "\x00";
            $links[$token] = '<a href="' . $m[2] . '">' . self::style($m[1]) . '</a>';
            return $token;
        }, $text);
        $text = self::style($text);
        return $links === [] ? $text : strtr($text, $links);
    }

    private static function style(string $text): string
    {
        $text = (string) preg_replace('/\*\*(?=\S)(.+?)(?<=\S)\*\*|__(?=\S)(.+?)(?<=\S)__/', '<b>$1$2</b>', $text);
        $text = (string) preg_replace('/(?<![\w*])\*(?=\S)([^*]+?)(?<=\S)\*(?![\w*])|(?<![\w_])_(?=\S)([^_]+?)(?<=\S)_(?![\w_])/', '<i>$1$2</i>', $text);
        $text = (string) preg_replace('/~~(?=\S)(.+?)(?<=\S)~~/', '<s>$1</s>', $text);
        return (string) preg_replace('/\|\|(?=\S)(.+?)(?<=\S)\|\|/', '<tg-spoiler>$1</tg-spoiler>', $text);
    }

    /**
     * @param list<string> $rows
     */
    private static function table(array $rows): string
    {
        $cells = [];
        foreach ($rows as $row) {
            $row = trim(trim($row), '|');
            if (preg_match('/^[\s|:-]+$/', $row) === 1) {
                continue; // the line under the header
            }
            $cells[] = array_map(static fn (string $cell): string => trim(str_replace('**', '', $cell)), explode('|', $row));
        }
        $widths = [];
        foreach ($cells as $row) {
            foreach ($row as $index => $cell) {
                $widths[$index] = max($widths[$index] ?? 0, mb_strwidth($cell));
            }
        }
        $lines = [];
        foreach ($cells as $row) {
            $line = '';
            foreach ($row as $index => $cell) {
                $line .= $cell . str_repeat(' ', $widths[$index] - mb_strwidth($cell) + 2);
            }
            $lines[] = rtrim($line);
        }
        return implode("\n", $lines);
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
