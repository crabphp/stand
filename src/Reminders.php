<?php

declare(strict_types=1);

namespace Stand;

/**
 * The owner's reminders and routines, by chat: what to tell Bia to do,
 * when, and how often. Stand keeps them, in its state database, and hands
 * each to Bia when it is due; Bia's model manages them through `stand
 * mcp`, the owner with /reminders. Times are Unix seconds; a repeat keeps
 * the time of day in the machine's zone.
 */
final class Reminders
{
    public const REPEATS = ['none', 'hourly', 'daily', 'weekdays', 'weekly', 'monthly'];
    /** Or an interval of its own: "every 15 minutes", "every 2 hours", "every 3 days", "every 2 weeks". */
    public const EVERY = '/^every (\d+) (minute|hour|day|week)s?$/';

    /**
     * A repeat as kept: one of REPEATS, or "every N units" with N at least 1;
     * null when it is neither.
     */
    public static function repeat(string $repeat): ?string
    {
        $repeat = strtolower(trim((string) preg_replace('/\s+/', ' ', $repeat)));
        if (in_array($repeat, self::REPEATS, true)) {
            return $repeat;
        }
        if (preg_match(self::EVERY, $repeat, $match) === 1 && (int) $match[1] >= 1) {
            return "every {$match[1]} {$match[2]}" . ((int) $match[1] === 1 ? '' : 's');
        }
        return null;
    }

    private readonly \PDO $pdo;

    public function __construct(string $path)
    {
        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException("Cannot create {$directory}.");
        }
        $this->pdo = new \PDO('sqlite:' . $path, options: [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
        ]);
        if ($path !== ':memory:') {
            @chmod($path, 0600);
        }
        $this->pdo->exec('PRAGMA journal_mode = WAL');
        $this->pdo->exec('PRAGMA busy_timeout = 2500');
        $this->pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS reminders (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                chat INTEGER NOT NULL,
                task TEXT NOT NULL,
                at INTEGER NOT NULL,
                repeat TEXT NOT NULL DEFAULT 'none',
                paused INTEGER NOT NULL DEFAULT 0,
                done INTEGER NOT NULL DEFAULT 0,
                created_at INTEGER NOT NULL
            )
            SQL);
        $columns = array_column($this->pdo->query('PRAGMA table_info(reminders)')->fetchAll(), 'name');
        if (!in_array('day', $columns, true)) {
            // The day of the month a monthly one keeps, past the short months; and tries that failed.
            $this->pdo->exec('ALTER TABLE reminders ADD COLUMN day INTEGER');
            $this->pdo->exec('ALTER TABLE reminders ADD COLUMN failures INTEGER NOT NULL DEFAULT 0');
            // When one Bia failed is tried again: its own time stays, for a routine's next.
            $this->pdo->exec('ALTER TABLE reminders ADD COLUMN retry_at INTEGER');
        }
        if (!in_array('thread', $columns, true)) {
            $this->pdo->exec('ALTER TABLE reminders ADD COLUMN thread INTEGER');
        }
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS reminders_pending ON reminders (done, paused, at)');
    }

    /** Tries a reminder gets, a minute apart, when Bia fails to do it. */
    public const TRIES = 3;

    public function add(int $chat, string $task, int $at, string $repeat = 'none', ?int $thread = null): int
    {
        $repeat = self::repeat($repeat) ?? throw new \InvalidArgumentException('repeat is one of: ' . implode(', ', self::REPEATS) . ', or "every N minutes", hours, days or weeks.');
        $this->pdo->prepare('INSERT INTO reminders (chat, thread, task, at, repeat, created_at, day) VALUES (?, ?, ?, ?, ?, ?, ?)')->execute([$chat, $thread, $task, $at, $repeat, time(), (int) date('j', $at)]);
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * A chat's (or topic's) reminders, soonest first.
     *
     * @return list<array{id: int, chat: int, thread: ?int, task: string, at: int, repeat: string, paused: bool}>
     */
    public function list(int $chat, ?int $thread = null): array
    {
        if ($thread === null) {
            $statement = $this->pdo->prepare('SELECT * FROM reminders WHERE chat = ? AND thread IS NULL AND done = 0 ORDER BY at, id');
            $statement->execute([$chat]);
        } else {
            $statement = $this->pdo->prepare('SELECT * FROM reminders WHERE chat = ? AND thread = ? AND done = 0 ORDER BY at, id');
            $statement->execute([$chat, $thread]);
        }
        return array_map(self::row(...), $statement->fetchAll());
    }

    /**
     * What is due now, in every chat, soonest first; paused ones wait.
     *
     * @return list<array{id: int, chat: int, thread: ?int, task: string, at: int, repeat: string, paused: bool}>
     */
    public function due(?int $now = null): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM reminders WHERE done = 0 AND paused = 0 AND COALESCE(retry_at, at) <= ? ORDER BY at, id');
        // An integer: COALESCE has no column type, so a string here would be greater than every time.
        $statement->bindValue(1, $now ?? time(), \PDO::PARAM_INT);
        $statement->execute();
        return array_map(self::row(...), $statement->fetchAll());
    }

    /** When the next reminder is due, in any chat, or null when none waits. */
    public function next(): ?int
    {
        $at = $this->pdo->query('SELECT MIN(COALESCE(retry_at, at)) FROM reminders WHERE done = 0 AND paused = 0')->fetchColumn();
        return $at === null || $at === false ? null : (int) $at;
    }

    public function cancel(int $chat, int $id): bool
    {
        return $this->change('UPDATE reminders SET done = 1 WHERE chat = ? AND id = ? AND done = 0', $chat, $id);
    }

    public function migrateChat(int $from, int $to): void
    {
        $this->pdo->prepare('UPDATE reminders SET chat = ? WHERE chat = ?')->execute([$to, $from]);
    }

    public function pause(int $chat, int $id): bool
    {
        return $this->change('UPDATE reminders SET paused = 1 WHERE chat = ? AND id = ? AND done = 0 AND paused = 0', $chat, $id);
    }

    /**
     * Goes on with a paused reminder: a routine from its next time to come,
     * not the ones it missed; a reminder whose time passed, now.
     */
    public function resume(int $chat, int $id): bool
    {
        $statement = $this->pdo->prepare('SELECT * FROM reminders WHERE chat = ? AND id = ? AND done = 0 AND paused = 1');
        $statement->execute([$chat, $id]);
        $row = $statement->fetch();
        if (!is_array($row)) {
            return false;
        }
        $reminder = self::row($row);
        $day = $row['day'] === null ? null : (int) $row['day'];
        $at = $reminder['at'] < time() ? (self::after($reminder['at'], $reminder['repeat'], time(), $day) ?? $reminder['at']) : $reminder['at'];
        $this->pdo->prepare('UPDATE reminders SET paused = 0, at = ?, retry_at = NULL, failures = 0 WHERE id = ?')->execute([$at, $id]);
        return true;
    }

    /**
     * A reminder Bia did: a routine moves to its next time after now,
     * however many it missed; one that does not repeat is done.
     */
    public function ran(int $id, ?int $now = null): void
    {
        $statement = $this->pdo->prepare('SELECT at, repeat, day FROM reminders WHERE id = ?');
        $statement->execute([$id]);
        $row = $statement->fetch();
        if (!is_array($row)) {
            return;
        }
        $next = self::after((int) $row['at'], (string) $row['repeat'], $now ?? time(), $row['day'] === null ? null : (int) $row['day']);
        $next === null
            ? $this->pdo->prepare('UPDATE reminders SET done = 1, failures = 0, retry_at = NULL WHERE id = ?')->execute([$id])
            : $this->pdo->prepare('UPDATE reminders SET at = ?, failures = 0, retry_at = NULL WHERE id = ?')->execute([$next, $id]);
    }

    /**
     * Bia failed to do a reminder (its session busy, its model down): it is
     * tried again a minute later, up to TRIES times, then given up as done.
     *
     * @return bool Whether it was given up.
     */
    public function failed(int $id, ?int $now = null): bool
    {
        $statement = $this->pdo->prepare('SELECT failures FROM reminders WHERE id = ?');
        $statement->execute([$id]);
        $failures = (int) $statement->fetchColumn() + 1;
        if ($failures >= self::TRIES) {
            $this->ran($id, $now);
            return true;
        }
        $this->pdo->prepare('UPDATE reminders SET failures = ?, retry_at = ? WHERE id = ?')->execute([$failures, ($now ?? time()) + 60, $id]);
        return false;
    }

    /**
     * The first time after $at a repeat comes to past $now; null for one that does not repeat.
     */
    public static function after(int $at, string $repeat, int $now, ?int $day = null): ?int
    {
        $repeat = self::repeat($repeat);
        if ($repeat === null || $repeat === 'none') {
            return null;
        }
        if (preg_match(self::EVERY, $repeat, $match) === 1) {
            // An interval: straight to its first time past now, however many it missed.
            $step = (int) $match[1] * ['minute' => 60, 'hour' => 3600, 'day' => 86_400, 'week' => 604_800][$match[2]];
            if ($match[2] === 'minute' || $match[2] === 'hour') {
                return $at + (intdiv(max(0, $now - $at), $step) + 1) * $step;
            }
            $repeat = "+{$match[1]} {$match[2]}"; // days and weeks keep the time of day, across a clock change
        }
        $time = (new \DateTimeImmutable())->setTimestamp($at);
        $day ??= (int) $time->format('j');
        do {
            $time = match ($repeat) {
                'hourly' => $time->modify('+1 hour'),
                'daily' => $time->modify('+1 day'),
                'weekdays' => $time->modify((int) $time->format('N') >= 5 ? 'next monday ' . $time->format('H:i:s') : '+1 day'),
                'weekly' => $time->modify('+1 week'),
                'monthly' => self::month($time, $day), // the 31st on a shorter month is its last day, and the 31st again after
                default => $time->modify($repeat),
            };
        } while ($time->getTimestamp() <= $now);
        return $time->getTimestamp();
    }

    /**
     * A reminder in a line: "Sat 5 Dec 17:00 · daily · Tell the user the weather".
     *
     * @param array{at: int, repeat: string, paused: bool, task: string} $reminder
     */
    public static function describe(array $reminder): string
    {
        return date('D j M H:i', $reminder['at'])
            . ($reminder['repeat'] !== 'none' ? " · {$reminder['repeat']}" : '')
            . ($reminder['paused'] ? ' · paused' : '')
            . ' · ' . $reminder['task'];
    }

    private function change(string $sql, int $chat, int $id): bool
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute([$chat, $id]);
        return $statement->rowCount() > 0;
    }

    private static function month(\DateTimeImmutable $time, int $day): \DateTimeImmutable
    {
        $first = $time->modify('first day of next month');
        return $first->setDate((int) $first->format('Y'), (int) $first->format('n'), min($day, (int) $first->format('t')));
    }

    /**
     * @param array<string, mixed> $row
     * @return array{id: int, chat: int, thread: ?int, task: string, at: int, repeat: string, paused: bool}
     */
    private static function row(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'chat' => (int) $row['chat'],
            'thread' => isset($row['thread']) && $row['thread'] !== null ? (int) $row['thread'] : null,
            'task' => (string) $row['task'],
            'at' => (int) $row['at'],
            'repeat' => (string) $row['repeat'],
            'paused' => (bool) $row['paused'],
        ];
    }
}
