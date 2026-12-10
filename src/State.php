<?php

declare(strict_types=1);

namespace Stand;

/**
 * Stand's own few rows, in SQLite: the owner, the pairing code, the last
 * update read, and each chat's Bia session and whether a reply was under
 * way. Bia keeps everything else.
 */
final class State
{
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
        @chmod($path, 0600);
        $this->pdo->exec('PRAGMA journal_mode = WAL');
        $this->pdo->exec('PRAGMA busy_timeout = 2500');
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS settings (key TEXT PRIMARY KEY, value TEXT NOT NULL)');
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS chats (chat INTEGER PRIMARY KEY, session TEXT, working INTEGER NOT NULL DEFAULT 0)');
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS topics (chat INTEGER NOT NULL, thread INTEGER NOT NULL, session TEXT, working INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (chat, thread))');
    }

    public static function key(int $chat, ?int $thread = null): string
    {
        return $thread === null ? (string) $chat : "{$chat}:{$thread}";
    }

    public function get(string $key): ?string
    {
        $statement = $this->pdo->prepare('SELECT value FROM settings WHERE key = ?');
        $statement->execute([$key]);
        $value = $statement->fetchColumn();
        return $value === false ? null : (string) $value;
    }

    public function set(string $key, ?string $value): void
    {
        if ($value === null) {
            $this->pdo->prepare('DELETE FROM settings WHERE key = ?')->execute([$key]);
            return;
        }
        $this->pdo->prepare('INSERT OR REPLACE INTO settings (key, value) VALUES (?, ?)')->execute([$key, $value]);
    }

    public function owner(): ?int
    {
        $owner = $this->get('owner');
        return $owner === null ? null : (int) $owner;
    }

    /**
     * An approved group's settings, or null when the group is not allowed.
     *
     * @return array{who: 'owner'|'everyone', trigger: 'mention'|'all'}|null
     */
    public function group(int $chat): ?array
    {
        $raw = $this->get("group:{$chat}");
        if ($raw === null) {
            return null;
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return ['who' => 'owner', 'trigger' => 'mention'];
        }
        return [
            'who' => ($data['who'] ?? 'owner') === 'everyone' ? 'everyone' : 'owner',
            'trigger' => ($data['trigger'] ?? 'mention') === 'all' ? 'all' : 'mention',
        ];
    }

    /**
     * @param 'owner'|'everyone' $who
     * @param 'mention'|'all' $trigger
     */
    public function approveGroup(int $chat, string $who = 'owner', string $trigger = 'mention'): void
    {
        $this->set("group:{$chat}", json_encode(['who' => $who, 'trigger' => $trigger], JSON_THROW_ON_ERROR));
    }

    public function revokeGroup(int $chat): void
    {
        $this->set("group:{$chat}", null);
    }

    /**
     * Moves a group's approval, session, and per-chat settings when Telegram
     * upgrades a group to a supergroup.
     */
    public function migrateChat(int $from, int $to): void
    {
        foreach (['group', 'model', 'effort', 'format'] as $prefix) {
            $value = $this->get("{$prefix}:{$from}");
            if ($value !== null) {
                $this->set("{$prefix}:{$to}", $value);
                $this->set("{$prefix}:{$from}", null);
            }
        }
        $session = $this->session($from);
        if ($session !== null) {
            $this->keepSession($to, $session);
            $this->pdo->prepare('DELETE FROM chats WHERE chat = ?')->execute([$from]);
        }
        $this->pdo->prepare('UPDATE topics SET chat = ? WHERE chat = ?')->execute([$to, $from]);
    }

    public function session(int $chat, ?int $thread = null): ?string
    {
        if ($thread !== null) {
            $statement = $this->pdo->prepare('SELECT session FROM topics WHERE chat = ? AND thread = ?');
            $statement->execute([$chat, $thread]);
        } else {
            $statement = $this->pdo->prepare('SELECT session FROM chats WHERE chat = ?');
            $statement->execute([$chat]);
        }
        $session = $statement->fetchColumn();
        return is_string($session) && $session !== '' ? $session : null;
    }

    public function keepSession(int $chat, ?string $session, ?int $thread = null): void
    {
        if ($thread !== null) {
            $this->pdo->prepare('INSERT INTO topics (chat, thread, session) VALUES (?, ?, ?) ON CONFLICT(chat, thread) DO UPDATE SET session = excluded.session')->execute([$chat, $thread, $session]);
            return;
        }
        $this->pdo->prepare('INSERT INTO chats (chat, session) VALUES (?, ?) ON CONFLICT(chat) DO UPDATE SET session = excluded.session')->execute([$chat, $session]);
    }

    public function working(int $chat, bool $working, ?int $thread = null): void
    {
        if ($thread !== null) {
            $this->pdo->prepare('INSERT INTO topics (chat, thread, working) VALUES (?, ?, ?) ON CONFLICT(chat, thread) DO UPDATE SET working = excluded.working')->execute([$chat, $thread, (int) $working]);
            return;
        }
        $this->pdo->prepare('INSERT INTO chats (chat, working) VALUES (?, ?) ON CONFLICT(chat) DO UPDATE SET working = excluded.working')->execute([$chat, (int) $working]);
    }

    /**
     * The chats whose reply was cut off, as by a restart; marked as no longer.
     *
     * @return list<int>
     */
    public function interrupted(): array
    {
        $chats = array_map(intval(...), $this->pdo->query('SELECT chat FROM chats WHERE working = 1')->fetchAll(\PDO::FETCH_COLUMN));
        $this->pdo->exec('UPDATE chats SET working = 0');
        return $chats;
    }

    /**
     * Forum topics whose reply was cut off, as by a restart; marked as no longer.
     *
     * @return list<array{chat: int, thread: int}>
     */
    public function interruptedTopics(): array
    {
        $rows = $this->pdo->query('SELECT chat, thread FROM topics WHERE working = 1')->fetchAll();
        $this->pdo->exec('UPDATE topics SET working = 0');
        return array_map(static fn (array $row): array => ['chat' => (int) $row['chat'], 'thread' => (int) $row['thread']], $rows);
    }
}
