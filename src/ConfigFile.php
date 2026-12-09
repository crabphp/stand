<?php

declare(strict_types=1);

namespace Stand;

/**
 * Stand's part of Bia's config, `~/.bia/config.php`: its `stand` key,
 * written the first time with each setting at its default, then changed
 * one setting at a time, the rest of the file left as the user wrote it.
 *
 * The writing is Bia's ConfigFile's, kept here so Stand needs nothing of Bia.
 */
final class ConfigFile
{
    /** Stand's section, as it is first written: every setting shown. */
    public const SECTION = <<<'PHP'

            /*
            | stand: Bia on Telegram. `stand setup` writes this part; change any
            | of it by hand.
            */
            'stand' => [
                'telegram' => [
                    // The bot, from @BotFather.
                    'token' => '',
                    // Your Telegram user id: the bot answers you alone. Pairing sets it.
                    // 'owner' => 123456789,
                    // Replies as classic messages, or 'rich': Telegram's newest, with headings and tables.
                    'format' => 'classic',
                ],
                // Where Bia works for the bot: its files, and what you send it.
                'workspace' => '~/stand',
                // The bot's own model and how hard it thinks; Bia's own when left out.
                // 'model' => 'openai/gpt-5',
                // 'effort' => 'high',
                // Seconds a quiet chat keeps its Bia running.
                'idle' => 600,
                // The command that runs Bia.
                'bia' => 'bia',
            ],
        PHP;

    /**
     * Sets one of Stand's settings, by its path under `stand`, as
     * `['telegram', 'token']`; the section is written first when there is none.
     *
     * @param list<string> $keys
     */
    /**
     * @param list<string> $keys
     * @param string|int|float|bool|list<string> $value A list, as the command that runs Bia may be.
     */
    public static function set(string $file, array $keys, string|int|float|bool|array $value): void
    {
        self::ensure($file);
        $code = (string) file_get_contents($file);
        $literal = is_array($value) ? '[' . implode(', ', array_map(static fn (mixed $item): string => var_export((string) $item, true), $value)) . ']' : var_export($value, true);
        self::write($file, self::checked($file, self::with($code, ['stand', ...$keys], $literal)));
    }

    /** Writes Stand's section, at its defaults, when the config has none. */
    public static function ensure(string $file): void
    {
        $code = is_file($file) && trim((string) file_get_contents($file)) !== '' ? (string) file_get_contents($file) : "<?php\n\nreturn [\n];\n";
        if (self::has($code, 'stand')) {
            return;
        }
        $tokens = token_get_all($code);
        $at = 0;
        $return = false;
        foreach ($tokens as $token) {
            $text = is_array($token) ? $token[1] : $token;
            $at += strlen($text);
            if (is_array($token) && $token[0] === T_RETURN) {
                $return = true;
            } elseif ($return && $text === '[') {
                self::write($file, self::checked($file, substr($code, 0, $at) . "\n" . self::SECTION . "\n" . substr($code, $at)));
                return;
            }
        }
        throw new \RuntimeException("{$file} does not return an array: add Stand's part to it by hand.");
    }

    /** Kept for `stand init`: the bot's token. */
    public static function keepToken(string $file, string $token): void
    {
        self::set($file, ['telegram', 'token'], $token);
    }

    /** Whether the array the file returns has a key of its own. */
    private static function has(string $code, string $key): bool
    {
        $tokens = token_get_all($code);
        foreach ($tokens as $index => $token) {
            if (is_array($token) && $token[0] === T_RETURN) {
                $open = self::next($tokens, $index, '[');
                return $open !== null && self::find($tokens, $open, $key) !== null;
            }
        }
        return false;
    }

    private static function checked(string $file, string $code): string
    {
        try {
            token_get_all($code, TOKEN_PARSE);
        } catch (\ParseError) {
            throw new \RuntimeException("Could not keep the setting: {$file} would not parse after it.");
        }
        return $code;
    }

    private static function write(string $file, string $code): void
    {
        $directory = dirname($file);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException("Cannot create {$directory}.");
        }
        $temporary = $file . '.' . bin2hex(random_bytes(4));
        $previous = umask(0077); // it holds keys and the bot's token
        try {
            if (file_put_contents($temporary, $code) === false || !rename($temporary, $file)) {
                @unlink($temporary);
                throw new \RuntimeException("Could not write {$file}.");
            }
        } finally {
            umask($previous);
        }
        @chmod($file, 0600);
    }

    /**
     * The code with the value at the keys: replaced where the key is, added
     * to the deepest array of the path there is.
     *
     * @param list<string> $keys
     */
    public static function with(string $code, array $keys, string $value): string
    {
        $tokens = token_get_all($code);
        $offsets = [];
        $at = 0;
        foreach ($tokens as $index => $token) {
            $offsets[$index] = $at;
            $at += strlen(is_array($token) ? $token[1] : $token);
        }
        $offsets[count($tokens)] = $at;

        // The array the file returns: the first [ after `return`.
        $open = null;
        foreach ($tokens as $index => $token) {
            if (is_array($token) && $token[0] === T_RETURN) {
                $open = self::next($tokens, $index, '[');
                break;
            }
        }
        if ($open === null) {
            throw new \RuntimeException('The config file does not return an array.');
        }
        foreach ($keys as $depth => $key) {
            [$valueStart, $valueEnd] = self::find($tokens, $open, $key) ?? [null, null];
            $last = $depth === count($keys) - 1;
            if ($valueStart === null) {
                // Missing: added first in this array, with what is left of the path.
                $entry = var_export($key, true) . ' => ' . self::nested(array_slice($keys, $depth + 1), $value) . ',';
                $indent = str_repeat('    ', $depth + 1);
                $insert = $offsets[$open + 1];
                return substr($code, 0, $insert) . "\n" . $indent . $entry . substr($code, $insert);
            }
            if ($last) {
                return substr($code, 0, $offsets[$valueStart]) . $value . substr($code, $offsets[$valueEnd]);
            }
            if (!is_string($tokens[$valueStart]) || $tokens[$valueStart] !== '[') {
                // Set to something not an array here: the whole of it is replaced.
                return substr($code, 0, $offsets[$valueStart]) . self::nested(array_slice($keys, $depth + 1), $value) . substr($code, $offsets[$valueEnd]);
            }
            $open = $valueStart;
        }
        return $code;
    }

    /**
     * Where the key's value is in the array opened at $open, directly in it:
     * the first token of the value and the token after its last; null when
     * the key is not there.
     *
     * @param list<mixed> $tokens
     * @return array{0: int, 1: int}|null
     */
    private static function find(array $tokens, int $open, string $key): ?array
    {
        $depth = 0;
        $count = count($tokens);
        for ($index = $open + 1; $index < $count; $index++) {
            $token = $tokens[$index];
            if (is_string($token)) {
                if ($token === '[' || $token === '(' || $token === '{') {
                    $depth++;
                } elseif ($token === ']' || $token === ')' || $token === '}') {
                    if ($depth === 0) {
                        return null; // the array ended
                    }
                    $depth--;
                }
                continue;
            }
            if ($depth !== 0 || $token[0] !== T_CONSTANT_ENCAPSED_STRING || self::unquote($token[1]) !== $key) {
                continue;
            }
            $arrow = self::skip($tokens, $index + 1);
            if (!is_array($tokens[$arrow] ?? null) || $tokens[$arrow][0] !== T_DOUBLE_ARROW) {
                continue;
            }
            $start = self::skip($tokens, $arrow + 1);
            // The value runs to the comma or bracket that ends it, at its own depth.
            $inner = 0;
            for ($end = $start; $end < $count; $end++) {
                $part = $tokens[$end];
                if (is_string($part)) {
                    if ($part === '[' || $part === '(' || $part === '{') {
                        $inner++;
                    } elseif ($part === ']' || $part === ')' || $part === '}') {
                        if ($inner === 0) {
                            break;
                        }
                        $inner--;
                    } elseif ($part === ',' && $inner === 0) {
                        break;
                    }
                }
            }
            // Spaces and comments before the end are not the value's.
            while ($end > $start && is_array($tokens[$end - 1]) && in_array($tokens[$end - 1][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                $end--;
            }
            return [$start, $end];
        }
        return null;
    }

    /**
     * @param list<mixed> $tokens
     */
    private static function next(array $tokens, int $index, string $char): ?int
    {
        for ($count = count($tokens); $index < $count; $index++) {
            if ($tokens[$index] === $char) {
                return $index;
            }
        }
        return null;
    }

    /**
     * The first token from $index that is not space or a comment.
     *
     * @param list<mixed> $tokens
     */
    private static function skip(array $tokens, int $index): int
    {
        while (is_array($tokens[$index] ?? null) && in_array($tokens[$index][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            $index++;
        }
        return $index;
    }

    private static function unquote(string $literal): string
    {
        return stripcslashes(substr($literal, 1, -1));
    }

    /**
     * @param list<string> $keys
     */
    private static function nested(array $keys, string $value): string
    {
        foreach (array_reverse($keys) as $key) {
            $value = '[' . var_export($key, true) . ' => ' . $value . ']';
        }
        return $value;
    }
}
