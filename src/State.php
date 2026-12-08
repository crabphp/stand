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

    public function session(int $chat): ?string
    {
        $statement = $this->pdo->prepare('SELECT session FROM chats WHERE chat = ?');
        $statement->execute([$chat]);
        $session = $statement->fetchColumn();
        return is_string($session) && $session !== '' ? $session : null;
    }

    public function keepSession(int $chat, ?string $session): void
    {
        $this->pdo->prepare('INSERT INTO chats (chat, session) VALUES (?, ?) ON CONFLICT(chat) DO UPDATE SET session = excluded.session')->execute([$chat, $session]);
    }

    public function working(int $chat, bool $working): void
    {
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
}
