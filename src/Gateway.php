<?php

declare(strict_types=1);

namespace Stand;

use Crab\Engine\Async\Async;
use Crab\Engine\Async\Cancellation;
use Crab\Engine\Async\CancelledException;
use Crab\Engine\Async\Task;
use Crab\Engine\EventLoop;
use Crab\Engine\Process\Subprocess;

/**
 * Reads the bot's updates by long polling, lets the owner alone through,
 * and hands each chat's messages to its conversation with Bia. Until there
 * is an owner, the first person to send the pairing code becomes it.
 */
final class Gateway
{
    public const AGENTS = <<<'MD'
        # Talking on Telegram

        The user writes to you from Telegram, often on their phone.

        - Keep replies short and conversational. Lead with the answer.
        - Use light Markdown: bold, lists, links, short code blocks. No wide tables.
        - When something is long, give the gist and offer the rest.
        - Answer in the user's language.
        - This folder is yours for this chat: keep notes and files here unless the user names another place.
        MD;

    /** @var array<string, Conversation> By chat (or chat:thread for forum topics). */
    private array $conversations = [];
    private float $started;
    private readonly Reminders $reminders;
    /** @var (\Closure(mixed=): void)|null Wakes the scheduler to look again. */
    private ?\Closure $nudge = null;
    /** @var array{at: float, current: string, effort: string, models: list<string>, efforts: list<string>}|null Bia's models, as `bia models` listed them. */
    private ?array $catalog = null;
    /** @var array<string, array<int, array{provider: ?string, models: list<string>, page: int}>> Each model picker shown, by chat[:thread] and its message: its providers when models is empty. */
    private array $pickers = [];
    private const PAGE = 8;
    private string $username = '';

    /**
     * @param \Closure(string): void $say Tells the person who runs Stand.
     */
    public function __construct(
        private readonly Settings $settings,
        private readonly Telegram $telegram,
        private readonly State $state,
        private readonly \Closure $say,
    ) {
        $this->reminders = new Reminders($settings->state());
    }

    public function run(Cancellation $cancellation): void
    {
        $this->started = microtime(true);
        $this->username = $this->connect($cancellation);
        $this->workspace();
        try {
            $this->telegram->call('setMyCommands', ['commands' => [
                ['command' => 'new', 'description' => 'Start a new conversation'],
                ['command' => 'stop', 'description' => 'Stop what Bia is doing'],
                ['command' => 'format', 'description' => 'Switch replies between classic and rich'],
                ['command' => 'status', 'description' => 'Model, conversation and what Bia is doing'],
                ['command' => 'reminders', 'description' => 'Your reminders: pause, resume or cancel them'],
                ['command' => 'model', 'description' => 'Pick the model and how hard it thinks'],
            ]]);
        } catch (TelegramError) {
            // Only the command menu: chatting works without it.
        }
        if ($this->owner() === null) {
            $code = $this->state->get('pairing') ?? self::code();
            $this->state->set('pairing', $code);
            ($this->say)("Pair your Telegram account: open https://t.me/{$this->username}?start={$code}\nor send @{$this->username} this code: {$code}");
        } else {
            ($this->say)("@{$this->username} is running · workspace {$this->settings->workspace}");
        }
        foreach ($this->state->interrupted() as $chat) {
            $this->notify($chat, 'I was restarted in the middle of a reply. Send your message again if you still need it.');
        }
        foreach ($this->state->interruptedTopics() as $topic) {
            $this->notify($topic['chat'], 'I was restarted in the middle of a reply. Send your message again if you still need it.', $topic['thread']);
        }
        $scheduler = Task::spawn(EventLoop::current(), fn () => $this->schedule($cancellation));
        $offset = (int) ($this->state->get('offset') ?? 0);
        try {
            while (true) {
                try {
                    $updates = $this->telegram->call('getUpdates', [
                        'offset' => $offset,
                        'timeout' => 50,
                        'allowed_updates' => ['message', 'callback_query', 'stopped_message_generation'],
                    ], $cancellation);
                } catch (TelegramError $error) {
                    if (in_array($error->getCode(), [401, 404], true)) {
                        throw new \RuntimeException('Telegram does not know this bot token: check telegram.token.');
                    }
                    if ($error->getCode() === 409) {
                        throw new \RuntimeException('Another program reads this bot\'s updates (another Stand, or a webhook): ' . $error->getMessage());
                    }
                    ($this->say)("Telegram: {$error->getMessage()} · trying again");
                    Async::sleep(EventLoop::current(), min(30.0, $error->retryAfter > 0 ? $error->retryAfter : 3.0), $cancellation);
                    continue;
                }
                if (!is_array($updates) || $updates === []) {
                    continue;
                }
                $offset = max(array_column($updates, 'update_id')) + 1;
                // Kept before they are handled: after a crash an update is lost, never done twice.
                $this->state->set('offset', (string) $offset);
                $this->handle($updates);
            }
        } finally {
            $scheduler->cancel();
            $this->close();
        }
    }

    /**
     * Hands each reminder to Bia when it is due, in its chat, once Bia is
     * done with what it does there; then a routine waits for its next time.
     * It looks again at the next one's time, when Bia may have changed
     * them, and every half minute besides.
     */
    private function schedule(Cancellation $cancellation): void
    {
        $loop = EventLoop::current();
        while (true) {
            $owner = $this->owner();
            foreach ($this->reminders->due() as $reminder) {
                if ($owner === null || ($reminder['chat'] !== $owner && $this->groupAccess($reminder['chat']) === null)) {
                    continue;
                }
                $conversation = $this->conversation($reminder['chat'], $reminder['thread']);
                if ($conversation->busy()) {
                    continue; // after this turn: its end looks again
                }
                // Done once Bia did it: a turn that fails tries it again, a minute later.
                try {
                    $conversation->say("[Reminder #{$reminder['id']} the user set: " . Reminders::describe($reminder)
                        . ". They are not writing now: what you reply is sent to them.]\n\n" . $reminder['task'], reminder: $reminder['id']);
                } catch (\Throwable $error) {
                    ($this->say)("Reminder #{$reminder['id']}: could not start Bia: {$error->getMessage()}");
                    $this->reminded($reminder['id'], false);
                }
            }
            $next = $this->reminders->next();
            $wait = min(30.0, max(0.2, $next === null ? 30.0 : $next - microtime(true) + 0.05));
            Async::await($loop, function (\Closure $resume) use ($loop, $wait): \Closure {
                $this->nudge = $resume;
                $timer = $loop->delay($wait, static fn () => $resume());
                return static fn () => $loop->cancel($timer);
            }, $cancellation);
            $this->nudge = null;
        }
    }

    /** A reminder's turn is over: done, or tried again later when Bia failed it. */
    private function reminded(int $id, bool $done): void
    {
        if ($done) {
            $this->reminders->ran($id);
        } elseif ($this->reminders->failed($id)) {
            ($this->say)("Reminder #{$id}: Bia failed it " . Reminders::TRIES . ' times; given up.');
        }
        $this->remindersChanged();
    }

    /** Bia changed a reminder, or a turn ended: the scheduler looks again. */
    private function remindersChanged(): void
    {
        $nudge = $this->nudge;
        $this->nudge = null;
        $nudge?->__invoke();
    }

    /**
     * The bot's name, once Telegram answers: a network that drops the first
     * calls is waited out; a token Telegram does not know is not.
     */
    private function connect(Cancellation $cancellation): string
    {
        for ($try = 1; ; $try++) {
            try {
                return (string) ($this->telegram->call('getMe', cancellation: $cancellation)['username'] ?? '');
            } catch (TelegramError $error) {
                if (in_array($error->getCode(), [401, 404], true)) {
                    throw new \RuntimeException('Telegram does not know this bot token: check telegram.token.');
                }
                ($this->say)("Telegram: {$error->getMessage()} · trying again");
                Async::sleep(EventLoop::current(), min(30.0, 2.0 * $try), $cancellation);
            }
        }
    }

    /**
     * @param list<array<string, mixed>> $updates
     */
    private function handle(array $updates): void
    {
        // What one batch brings a chat goes to Bia as one message: a long
        // text Telegram cut in parts, or an album of photos.
        $parts = [];
        $flush = function () use (&$parts): void {
            foreach ($parts as $part) {
                try {
                    $this->conversation($part['chat'], $part['thread'])->say(implode("\n\n", array_filter($part['texts'], static fn (string $text): bool => $text !== '')), $part['images']);
                } catch (\Throwable $error) {
                    ($this->say)("Could not start Bia: {$error->getMessage()}");
                    $this->notify($part['chat'], "Could not start Bia: {$error->getMessage()}", $part['thread']);
                }
            }
            $parts = [];
        };
        foreach ($updates as $update) {
            if (is_array($update['message'] ?? null)) {
                $message = $update['message'];
                $chat = (int) ($message['chat']['id'] ?? 0);
                $from = (int) ($message['from']['id'] ?? 0);
                $chatType = (string) ($message['chat']['type'] ?? '');
                $thread = self::thread($message);
                if (isset($message['migrate_to_chat_id']) && $chat !== 0) {
                    $to = (int) $message['migrate_to_chat_id'];
                    if ($to !== 0 && $this->state->group($chat) !== null) {
                        $this->closeChat($chat);
                        $this->state->migrateChat($chat, $to);
                        $this->reminders->migrateChat($chat, $to);
                        ($this->say)("Migrated group {$chat} to supergroup {$to}.");
                    }
                    continue;
                }
                $isGroup = in_array($chatType, ['group', 'supergroup'], true);
                if ($chat === 0 || ($chatType !== 'private' && !$isGroup)) {
                    ($this->say)('Ignored a message from a ' . ($chatType !== '' ? $chatType : 'unknown') . ' chat.');
                    continue;
                }
                $owner = $this->owner();
                $group = null;
                if ($isGroup) {
                    if ($owner === null) {
                        continue;
                    }
                    $text = (string) ($message['text'] ?? $message['caption'] ?? '');
                    if (preg_match('/^\/(approve|unapprove)(?:@(\w+))?(?:\s+(.*))?$/is', trim($text), $approval) === 1) {
                        $target = $approval[2] ?? '';
                        if ($target !== '' && $this->username !== '' && strcasecmp($target, $this->username) !== 0) {
                            continue;
                        }
                        if ($from !== $owner) {
                            ($this->say)("Ignored /{$approval[1]} in group {$chat} from {$from}: not the owner.");
                            continue;
                        }
                        $flush();
                        $this->approval($chat, strtolower($approval[1]), trim($approval[3] ?? ''), $thread);
                        continue;
                    }
                    $group = $this->groupAccess($chat);
                    if ($group === null) {
                        continue;
                    }
                    if ($from !== $owner && $group['who'] !== 'everyone') {
                        continue;
                    }
                } else {
                    if ($owner === null) {
                        $this->pair($chat, $from, (string) ($message['text'] ?? ''), (string) ($message['from']['first_name'] ?? ''));
                        continue;
                    }
                    if ($from !== $owner) {
                        ($this->say)("Ignored a message from {$from}: not the owner.");
                        continue;
                    }
                }
                $text = (string) ($message['text'] ?? $message['caption'] ?? '');
                if (preg_match('/^\/(start|new|stop|format|status|reminders|model)(?:@(\w+))?(?:\s+(.*))?$/is', trim($text), $command) === 1) {
                    $target = $command[2] ?? '';
                    if ($target !== '' && $this->username !== '' && strcasecmp($target, $this->username) !== 0) {
                        continue;
                    }
                    $flush();
                    $this->command($chat, strtolower($command[1]), trim($command[3] ?? ''), $thread);
                    continue;
                }
                if ($isGroup && $group['trigger'] === 'mention' && !$this->addressed($message)) {
                    continue;
                }
                $read = $this->read($chat, $message, $isGroup, $thread);
                if ($read === null) {
                    continue;
                }
                $key = State::key($chat, $thread);
                $parts[$key] ??= ['chat' => $chat, 'thread' => $thread, 'texts' => [], 'images' => []];
                $parts[$key]['texts'][] = $read['text'];
                array_push($parts[$key]['images'], ...$read['images']);
            } elseif (is_array($update['callback_query'] ?? null)) {
                $flush();
                $this->pressed($update['callback_query']);
            } elseif (is_array($update['stopped_message_generation'] ?? null)) {
                $flush();
                $stopped = $update['stopped_message_generation'];
                $chat = (int) ($stopped['chat']['id'] ?? 0);
                $stoppedType = (string) ($stopped['chat']['type'] ?? 'private');
                $stoppedThread = self::thread($stopped);
                $owner = $this->owner();
                $allowed = $owner !== null && (
                    ($stoppedType === 'private' && $chat === $owner)
                    || (in_array($stoppedType, ['group', 'supergroup'], true) && $this->groupAccess($chat) !== null)
                );
                if ($allowed) {
                    ($this->conversations[State::key($chat, $stoppedThread)] ?? null)?->stop();
                }
            }
        }
        $flush();
    }

    /**
     * What a message says to Bia: its words, after the message it replies
     * to; a photo as an image; a file saved in the workspace, its path told.
     * Null for what Bia cannot take yet, which the owner is told.
     *
     * @param array<string, mixed> $message
     * @return array{text: string, images: list<string>}|null
     */
    private function read(int $chat, array $message, bool $group = false, ?int $thread = null): ?array
    {
        $text = trim((string) ($message['text'] ?? $message['caption'] ?? ''));
        if ($group && $this->username !== '' && $text !== '') {
            $text = trim((string) preg_replace('/@' . preg_quote($this->username, '/') . '\b/i', '', $text));
        }
        $images = [];
        $file = null;
        if (is_array($message['photo'] ?? null) && $message['photo'] !== []) {
            $largest = $message['photo'][array_key_last($message['photo'])];
            $file = ['id' => (string) $largest['file_id'], 'name' => 'photo.jpg', 'size' => (int) ($largest['file_size'] ?? 0), 'image' => true];
        } elseif (is_array($message['document'] ?? null)) {
            $document = $message['document'];
            $mime = (string) ($document['mime_type'] ?? '');
            $file = [
                'id' => (string) $document['file_id'],
                'name' => (string) ($document['file_name'] ?? 'file'),
                'size' => (int) ($document['file_size'] ?? 0),
                'image' => in_array($mime, ['image/png', 'image/jpeg', 'image/gif', 'image/webp'], true),
            ];
        } elseif ($text === '') {
            if (!$group) {
                $this->notify($chat, 'I can read text, photos and files for now.', $thread);
            }
            return null;
        }
        if ($file !== null) {
            if ($file['size'] > 20 << 20) {
                $this->notify($chat, 'That file is over 20 MB: Telegram does not let a bot download it.', $thread);
                return null;
            }
            $path = $this->inbox($file['name']);
            try {
                $this->telegram->download($file['id'], $path);
            } catch (TelegramError $error) {
                $this->notify($chat, "I could not download that: {$error->getMessage()}", $thread);
                return null;
            }
            $relative = substr($path, strlen($this->settings->workspace) + 1);
            if ($file['image']) {
                $images[] = $path;
                $text = trim($text . "\n\n[Photo saved at {$relative}]");
            } else {
                $text = trim($text . "\n\n[File saved at {$relative}]");
            }
        }
        $reply = $message['reply_to_message'] ?? null;
        if (is_array($reply)) {
            $quoted = trim((string) ($message['quote']['text'] ?? $reply['text'] ?? $reply['caption'] ?? ''));
            if ($quoted !== '') {
                $whose = ($reply['from']['is_bot'] ?? false) === true ? 'your' : 'my';
                $text = "Replying to {$whose} message:\n> " . str_replace("\n", "\n> ", mb_strimwidth($quoted, 0, 1500, '…')) . "\n\n" . $text;
            }
        }
        if ($group && $text !== '') {
            $sender = trim((string) ($message['from']['first_name'] ?? $message['from']['username'] ?? 'User'));
            $text = "[{$sender}]: {$text}";
        }
        return ['text' => $text, 'images' => $images];
    }

    /** Where a file sent to the bot is kept: the workspace's inbox, by day, under its own name. */
    private function inbox(string $name): string
    {
        $name = trim((string) preg_replace('/[^\w.\- ]+/u', '_', basename($name)), ' .') ?: 'file';
        $directory = $this->settings->workspace . '/inbox/' . date('Y-m-d');
        $dot = strrpos($name, '.');
        [$stem, $extension] = $dot === false || $dot === 0 ? [$name, ''] : [substr($name, 0, $dot), substr($name, $dot)];
        $extension = mb_strcut($extension, 0, 32, 'UTF-8');
        $stem = mb_strcut($stem, 0, 180, 'UTF-8') ?: 'file';
        $path = "{$directory}/{$stem}{$extension}";
        for ($n = 2; file_exists($path); $n++) {
            $path = "{$directory}/{$stem}-{$n}{$extension}";
        }
        return $path;
    }

    private function command(int $chat, string $command, string $argument = '', ?int $thread = null): void
    {
        $key = State::key($chat, $thread);
        if ($command === 'model') {
            $this->model($chat, $argument, $thread);
            return;
        }
        if ($command === 'reminders') {
            $this->showReminders($chat, thread: $thread);
            return;
        }
        if ($command === 'status') {
            $this->notify($chat, $this->status($this->conversation($chat, $thread)->status(), $this->reminders->list($chat, $thread), $this->groupAccess($chat)), $thread);
            return;
        }
        if ($command === 'format') {
            $rich = $this->conversation($chat, $thread)->toggleFormat();
            $this->notify($chat, $rich
                ? 'Replies are rich messages now: real headings, tables and lists. /format switches back.'
                : 'Replies are classic messages now. /format switches back.', $thread);
            return;
        }
        if ($command === 'stop') {
            ($this->conversations[$key] ?? null)?->stop();
            return;
        }
        if ($command === 'new') {
            ($this->conversations[$key] ?? null)?->close(forget: true);
            $this->state->keepSession($chat, null, $thread);
            $this->notify($chat, 'Started a new conversation.', $thread);
            return;
        }
        $this->notify($chat, "Hi, I'm Bia. Just write to me.", $thread);
    }

    /**
     * @param array<string, mixed> $query
     */
    private function pressed(array $query): void
    {
        $owner = $this->owner();
        $message = is_array($query['message'] ?? null) ? $query['message'] : [];
        $chat = (int) ($message['chat']['id'] ?? 0);
        $chatType = (string) ($message['chat']['type'] ?? '');
        $thread = self::thread($message);
        $from = (int) ($query['from']['id'] ?? 0);
        $data = (string) ($query['data'] ?? '');
        $allowed = $owner !== null && (
            ($chatType === 'private' && $from === $owner && $chat === $owner)
            || (in_array($chatType, ['group', 'supergroup'], true)
                && ($group = $this->groupAccess($chat)) !== null
                && ($from === $owner || $group['who'] === 'everyone'))
        );
        $answer = null;
        if (!$allowed) {
            $answer = null; // only the owner, or allowed members in an approved group
        } elseif (preg_match('/^m([vbpse]):(.+)$/', $data, $match) === 1) {
            $answer = $this->picked($chat, $match[1], $match[2], (int) ($message['message_id'] ?? 0), $thread);
        } elseif (preg_match('/^r:([prc]):(\d+)$/', $data, $match) === 1) {
            $answer = $this->changeReminder($chat, $match[1], (int) $match[2], (int) ($message['message_id'] ?? 0), $thread);
        } elseif (preg_match('/^q:(\d+):(\d+)$/', $data, $match) === 1) {
            $answer = ($this->conversations[State::key($chat, $thread)] ?? null)?->choose((int) $match[1], (int) $match[2]);
        }
        try {
            $this->telegram->call('answerCallbackQuery', array_filter([
                'callback_query_id' => (string) ($query['id'] ?? ''),
                'text' => match (true) {
                    $answer === null && str_starts_with($data, 'r:') => 'That reminder is no longer there.',
                    $answer === null && str_starts_with($data, 'm') => 'That list is old: send /model again.',
                    str_starts_with($data, 'm') => $answer,
                    $answer === null => 'That question is no longer waiting.',
                    str_starts_with($data, 'r:') => $answer,
                    default => null,
                },
            ]));
        } catch (TelegramError) {
            // The button's spinner stops by itself.
        }
    }

    private function pair(int $chat, int $from, string $text, string $name): void
    {
        $code = $this->state->get('pairing');
        $given = trim((string) preg_replace('/^\/start(?:@\w+)?\s*/i', '', trim($text)));
        if ($code === null || $from === 0 || !hash_equals($code, $given)) {
            ($this->say)("Not paired yet: {$name} ({$from}) wrote something other than the pairing code.");
            return;
        }
        $this->state->set('owner', (string) $from);
        $this->state->set('pairing', null);
        ($this->say)("Paired with {$name} ({$from}).");
        $this->notify($chat, "Hi {$name}, I'm Bia. Just write to me.");
    }

    /**
     * Where the chat stands, for the owner and for whoever debugs it.
     *
     * @param array{working: bool, pid: ?int, session: ?string, model: ?string, effort: ?string, version: ?string, tokens: ?int, rich: bool, failure: ?string, failedAt: ?float} $status
     * @param list<array{id: int, chat: int, task: string, at: int, repeat: string, paused: bool}> $reminders
     * @param array{who: 'owner'|'everyone', trigger: 'mention'|'all'}|null $group
     */
    private function status(array $status, array $reminders = [], ?array $group = null): string
    {
        $model = $status['model'] ?? $this->settings->model ?? "Bia's own (not started yet)";
        $effort = $status['effort'] ?? $this->settings->effort;
        $bia = match (true) {
            $status['working'] => "working on a reply (pid {$status['pid']})",
            $status['pid'] !== null => "idle, ready (pid {$status['pid']}); let go after " . self::duration($this->settings->idle) . ' quiet',
            default => 'not running; starts with your next message',
        };
        $lines = [
            "Bia: {$bia}" . ($status['version'] !== null ? " · v{$status['version']}" : ''),
            "Model: {$model}" . ($effort !== null ? " · effort {$effort}" : ''),
            $status['session'] === null
                ? 'Session: new, starts with your next message'
                : "Session: {$status['session']}" . ($status['tokens'] !== null ? ' · ' . self::thousands($status['tokens']) . ' tokens' : ''),
            'Workspace: ' . self::home($this->settings->workspace),
            'Replies: ' . ($status['rich'] ? 'rich' : 'classic') . ' (/format)',
            ...($group !== null ? ['Group: ' . ($group['who'] === 'everyone' ? 'everyone' : 'owner only') . ' · ' . ($group['trigger'] === 'all' ? 'all messages' : '@mention or reply') . ' (/approve)'] : []),
            'Reminders: ' . (($running = array_values(array_filter($reminders, static fn (array $reminder): bool => !$reminder['paused']))) === []
                ? count($reminders) . (count($reminders) > 0 ? ' paused' : '')
                : count($reminders) . ' · next ' . date('D j M H:i', $running[0]['at'])) . ' (/reminders)',
            'Stand: v' . Application::VERSION . ' · up ' . self::duration(microtime(true) - $this->started) . ' · runs ' . implode(' ', array_map(self::home(...), $this->settings->bia)),
        ];
        if ($status['failure'] !== null) {
            $lines[] = 'Last error, ' . self::duration(microtime(true) - (float) $status['failedAt']) . ' ago: ' . mb_strimwidth($status['failure'], 0, 300, '…');
        }
        if ($status['session'] !== null) {
            $lines[] = '';
            $lines[] = "At your desk: bia resume {$status['session']}";
        }
        return implode("\n", $lines);
    }

    private static function duration(float $seconds): string
    {
        $seconds = (int) round($seconds);
        return match (true) {
            $seconds < 60 => "{$seconds}s",
            $seconds < 3600 => intdiv($seconds, 60) . ' min',
            $seconds < 86_400 => intdiv($seconds, 3600) . 'h ' . intdiv($seconds % 3600, 60) . 'm',
            default => intdiv($seconds, 86_400) . 'd ' . intdiv($seconds % 86_400, 3600) . 'h',
        };
    }

    private static function home(string $path): string
    {
        $home = (string) getenv('HOME');
        return $home !== '' && str_starts_with($path, $home . '/') ? '~' . substr($path, strlen($home)) : $path;
    }

    private static function thousands(int $tokens): string
    {
        return $tokens >= 1000 ? round($tokens / 1000, $tokens < 10_000 ? 1 : 0) . 'k' : (string) $tokens;
    }

    /** The one person the bot serves: set in the config, or paired. */
    private function owner(): ?int
    {
        return $this->settings->owner ?? $this->state->owner();
    }

    /**
     * Settings for an approved group/supergroup, or null if the group is not allowed.
     *
     * @return array{who: 'owner'|'everyone', trigger: 'mention'|'all'}|null
     */
    private function groupAccess(int $chat): ?array
    {
        $stored = $this->state->group($chat);
        if ($stored !== null) {
            return $stored;
        }
        if (in_array($chat, $this->settings->groups, true)) {
            return ['who' => 'owner', 'trigger' => 'mention'];
        }
        return null;
    }

    /**
     * Owner-only /approve and /unapprove commands inside a group or supergroup.
     */
    private function approval(int $chat, string $action, string $argument, ?int $thread = null): void
    {
        if ($action === 'unapprove') {
            $this->closeChat($chat);
            $this->state->revokeGroup($chat);
            ($this->say)("Removed group {$chat} from the allowlist.");
            $this->notify($chat, 'Removed this group from the allowlist.', $thread);
            return;
        }
        $existing = $this->groupAccess($chat) ?? ['who' => 'owner', 'trigger' => 'mention'];
        $who = $existing['who'];
        $trigger = $existing['trigger'];
        $tokens = $argument === '' ? [] : (preg_split('/\s+/', strtolower($argument)) ?: []);
        foreach ($tokens as $token) {
            if ($token === 'all') {
                $trigger = 'all';
            } elseif ($token === 'mention') {
                $trigger = 'mention';
            } elseif (in_array($token, ['everyone', 'members', 'open'], true)) {
                $who = 'everyone';
            } elseif ($token === 'owner') {
                $who = 'owner';
            } else {
                $this->notify($chat, "Usage: /approve [mention|all] [owner|everyone]\nDefaults: mention (reply on @mention, reply, or /command) and owner (only you can talk to me).", $thread);
                return;
            }
        }
        $this->state->approveGroup($chat, $who, $trigger);
        ($this->say)("Approved group {$chat} (who={$who}, trigger={$trigger}).");
        $whoLabel = $who === 'everyone' ? 'everyone' : 'owner only';
        $triggerLabel = $trigger === 'all' ? 'all messages' : '@mention or reply';
        $note = $trigger === 'all' ? "\nNote: disable Group Privacy in @BotFather if you want me to see messages without @mention." : '';
        $this->notify($chat, "Approved this group ({$whoLabel} · {$triggerLabel}).\nUse /approve all, /approve mention, /approve everyone, /approve owner, or /unapprove.{$note}", $thread);
    }

    /** Closes every conversation (main chat + forum topics) belonging to $chat. */
    private function closeChat(int $chat): void
    {
        $prefix = $chat . ':';
        foreach (array_keys($this->conversations) as $key) {
            $id = (string) $key;
            if ($id === (string) $chat || str_starts_with($id, $prefix)) {
                $this->conversations[$key]->close();
                unset($this->conversations[$key]);
            }
        }
    }

    /**
     * The forum topic's thread ID when a message belongs to a named topic, else null.
     *
     * @param array<string, mixed> $message
     */
    private static function thread(array $message): ?int
    {
        if (($message['is_topic_message'] ?? false) !== true) {
            return null;
        }
        $thread = (int) ($message['message_thread_id'] ?? 0);
        return $thread > 0 ? $thread : null;
    }

    /**
     * Whether a group message explicitly addresses this bot via @mention or reply.
     *
     * @param array<string, mixed> $message
     */
    private function addressed(array $message): bool
    {
        $reply = $message['reply_to_message'] ?? null;
        if (is_array($reply) && ($reply['from']['is_bot'] ?? false) === true) {
            $replyUser = (string) ($reply['from']['username'] ?? '');
            if ($this->username === '' || $replyUser === '' || strcasecmp($replyUser, $this->username) === 0) {
                return true;
            }
        }
        if ($this->username === '') {
            return false;
        }
        $text = (string) ($message['text'] ?? $message['caption'] ?? '');
        return preg_match('/(^|[^\w])@' . preg_quote($this->username, '/') . '\b/i', $text) === 1;
    }

    private function conversation(int $chat, ?int $thread = null): Conversation
    {
        $key = State::key($chat, $thread);
        return $this->conversations[$key] ??= new Conversation($chat, $this->telegram, $this->state, $this->settings, $this->remindersChanged(...), $this->reminded(...), $thread);
    }

    /**
     * /model: the chat's model and effort, with its providers to open and
     * the efforts to pick from. With words: the model of that name, or the
     * models whose names hold them.
     */
    private function model(int $chat, string $argument, ?int $thread = null): void
    {
        $catalog = $this->catalog();
        if ($catalog === null) {
            $this->notify($chat, 'Could not list the models: `bia models` failed. /status may say why.', $thread);
            return;
        }
        $key = State::key($chat, $thread);
        $models = $catalog['models'];
        if ($argument !== '') {
            if (in_array($argument, $models, true) || (str_contains($argument, '/') && !str_contains($argument, ' '))) {
                $this->state->set("model:{$key}", $argument);
                $this->conversation($chat, $thread)->reconfigure();
                $this->notify($chat, "Model: {$argument}. From your next message on.", $thread);
                return;
            }
            $models = array_values(array_filter($models, static fn (string $model): bool => stripos($model, $argument) !== false));
            if ($models === []) {
                $this->notify($chat, "No model's name holds \"{$argument}\". /model lists them all.", $thread);
                return;
            }
            $this->showPicker($chat, ['provider' => null, 'models' => $models, 'page' => 0], thread: $thread);
        } else {
            $this->showPicker($chat, ['provider' => null, 'models' => [], 'page' => 0], thread: $thread);
        }
    }

    /**
     * The providers, each opened to its models; or a page of models, one a
     * row so its whole name shows, a provider's without its prefix.
     */
    /**
     * Shows a picker, new or in its own message; each message keeps its own,
     * so an older one's buttons pick from what it shows.
     *
     * @param array{provider: ?string, models: list<string>, page: int} $picker
     */
    private function showPicker(int $chat, array $picker, int $message = 0, ?int $thread = null): void
    {
        $catalog = $this->catalog;
        if ($catalog === null) {
            return;
        }
        $key = State::key($chat, $thread);
        $current = $this->state->get("model:{$key}") ?? $this->settings->model ?? $catalog['current'];
        $chosen = $this->state->get("effort:{$key}");
        $default = $this->settings->effort ?? $catalog['effort'];
        $keyboard = [];
        if ($picker['models'] === []) {
            foreach (self::providers($catalog['models']) as $index => [$provider, $count]) {
                $mark = str_starts_with($current, $provider . '/') ? '✓ ' : '';
                $keyboard[] = [['text' => "{$mark}{$provider} · {$count} " . ($count === 1 ? 'model' : 'models'), 'callback_data' => "mv:{$index}"]];
            }
        } else {
            $pages = max(1, (int) ceil(count($picker['models']) / self::PAGE));
            $page = min($picker['page'], $pages - 1);
            foreach (array_slice($picker['models'], $page * self::PAGE, self::PAGE, true) as $index => $model) {
                [$provider, $name] = str_contains($model, '/') ? explode('/', $model, 2) : ['', $model];
                $label = $picker['provider'] !== null ? $name : $name . ($provider !== '' ? " · {$provider}" : '');
                $keyboard[] = [['text' => ($model === $current ? '✓ ' : '') . $label, 'callback_data' => "ms:{$index}"]];
            }
            $navigation = [['text' => '⬅ Providers', 'callback_data' => 'mb:0']];
            if ($pages > 1) {
                $navigation[] = ['text' => '◀', 'callback_data' => 'mp:' . max(0, $page - 1)];
                $navigation[] = ['text' => ($page + 1) . " / {$pages}", 'callback_data' => "mp:{$page}"];
                $navigation[] = ['text' => '▶', 'callback_data' => 'mp:' . min($pages - 1, $page + 1)];
            }
            $keyboard[] = $navigation;
        }
        $efforts = [];
        foreach (['default', ...array_values(array_diff($catalog['efforts'], ['default']))] as $effort) {
            $on = $effort === 'default' ? $chosen === null : $chosen === $effort;
            $efforts[] = ['text' => ($on ? '✓ ' : '') . ($effort === 'default' ? "Default ({$default})" : $effort), 'callback_data' => "me:{$effort}"];
        }
        array_push($keyboard, ...array_chunk($efforts, 4));
        $text = "Model: {$current}\nThinking: " . ($chosen ?? "default ({$default})") . "\n\n"
            . ($picker['models'] === []
                ? 'Open a provider to pick one of its models, or send /model and part of a name.'
                : ($picker['provider'] !== null ? "{$picker['provider']}'s models:" : 'Models found:'));
        $parameters = ['chat_id' => $chat, 'text' => $text, 'reply_markup' => ['inline_keyboard' => $keyboard]];
        try {
            if ($message === 0) {
                $sent = $this->telegram->deliver('sendMessage', ($thread !== null ? ['message_thread_id' => $thread] : []) + $parameters);
                $message = (int) ($sent['message_id'] ?? 0);
            } else {
                $this->telegram->call('editMessageText', ['message_id' => $message, ...$parameters]);
            }
        } catch (TelegramError $error) {
            if (!str_contains($error->getMessage(), 'not modified')) {
                ($this->say)("Telegram: {$error->getMessage()}");
            }
        }
        if ($message !== 0) {
            $this->pickers[$key][$message] = $picker;
            if (count($this->pickers[$key]) > 10) {
                $this->pickers[$key] = array_slice($this->pickers[$key], -10, null, true);
            }
        }
    }

    /**
     * The providers of a list of models, in its order, with how many each has.
     *
     * @param list<string> $models
     * @return list<array{string, int}>
     */
    private static function providers(array $models): array
    {
        $counts = [];
        foreach ($models as $model) {
            $provider = str_contains($model, '/') ? explode('/', $model, 2)[0] : '';
            $counts[$provider] = ($counts[$provider] ?? 0) + 1;
        }
        $providers = [];
        foreach ($counts as $provider => $count) {
            $providers[] = [(string) $provider, $count];
        }
        return $providers;
    }

    /**
     * A model picker's button: a provider opened, back to the providers, a
     * page, a model, or an effort.
     *
     * @return string|null What was done, or null when the picker is no longer known.
     */
    private function picked(int $chat, string $kind, string $value, int $message, ?int $thread = null): ?string
    {
        $key = State::key($chat, $thread);
        $picker = $this->pickers[$key][$message] ?? null;
        $catalog = $this->catalog;
        if ($picker === null || $catalog === null) {
            return null;
        }
        $done = null;
        if ($kind === 'v') {
            [$provider] = self::providers($catalog['models'])[(int) $value] ?? [null];
            if ($provider === null) {
                return null;
            }
            $models = array_values(array_filter($catalog['models'], static fn (string $model): bool => str_starts_with($model, $provider . '/') || ($provider === '' && !str_contains($model, '/'))));
            $picker = ['provider' => $provider, 'models' => $models, 'page' => 0];
            $done = $provider;
        } elseif ($kind === 'b') {
            $picker = ['provider' => null, 'models' => [], 'page' => 0];
            $done = 'Providers';
        } elseif ($kind === 'p') {
            $picker['page'] = max(0, (int) $value);
            $done = 'Page ' . ((int) $value + 1);
        } elseif ($kind === 's') {
            $model = $picker['models'][(int) $value] ?? null;
            if ($model === null) {
                return null;
            }
            $this->state->set("model:{$key}", $model);
            $this->conversation($chat, $thread)->reconfigure();
            $done = "Model: {$model}";
        } elseif ($kind === 'e' && ($value === 'default' || in_array($value, $catalog['efforts'], true))) {
            $this->state->set("effort:{$key}", $value === 'default' ? null : $value);
            $this->conversation($chat, $thread)->reconfigure();
            $done = 'Thinking: ' . $value;
        }
        $this->showPicker($chat, $picker, $message, $thread);
        return $done;
    }

    /**
     * Bia's models, from `bia models --json`, kept ten minutes.
     *
     * @return array{at: float, current: string, effort: string, models: list<string>, efforts: list<string>}|null
     */
    private function catalog(): ?array
    {
        if ($this->catalog !== null && microtime(true) - $this->catalog['at'] < 600) {
            return $this->catalog;
        }
        try {
            $result = Subprocess::run([...$this->settings->bia, 'models', '--json'], $this->settings->workspace, timeout: 30.0);
            $found = json_decode($result->stdout, true);
        } catch (\Throwable) {
            $found = null;
        }
        if (!is_array($found) || !is_array($found['models'] ?? null)) {
            return $this->catalog; // the last list, if any
        }
        return $this->catalog = [
            'at' => microtime(true),
            'current' => (string) ($found['current'] ?? ''),
            'effort' => (string) ($found['effort'] ?? 'default'),
            'models' => array_values(array_map(strval(...), $found['models'])),
            'efforts' => array_values(array_map(strval(...), $found['efforts'] ?? ['default', 'low', 'medium', 'high', 'xhigh'])),
        ];
    }

    /**
     * /reminders: each with its buttons, to pause, resume or cancel it.
     */
    private function showReminders(int $chat, int $message = 0, ?int $thread = null): void
    {
        [$text, $keyboard] = $this->remindersMessage($chat, $thread);
        $parameters = ['chat_id' => $chat, 'text' => $text, 'reply_markup' => ['inline_keyboard' => $keyboard]];
        try {
            $message === 0
                ? $this->telegram->deliver('sendMessage', ($thread !== null ? ['message_thread_id' => $thread] : []) + $parameters)
                : $this->telegram->call('editMessageText', ['message_id' => $message, ...$parameters]);
        } catch (TelegramError $error) {
            if (!str_contains($error->getMessage(), 'not modified')) {
                ($this->say)("Telegram: {$error->getMessage()}");
            }
        }
    }

    /**
     * @return array{string, list<list<array{text: string, callback_data: string}>>}
     */
    private function remindersMessage(int $chat, ?int $thread = null): array
    {
        $reminders = $this->reminders->list($chat, $thread);
        if ($reminders === []) {
            return ['No reminders. Ask me for one, like: remind me at 5 to call mom, or every morning at 7, tell me the weather.', []];
        }
        $lines = ['Your reminders:', ''];
        $keyboard = [];
        foreach ($reminders as $reminder) {
            $lines[] = ($reminder['paused'] ? '⏸ ' : '⏰ ') . "#{$reminder['id']} " . Reminders::describe($reminder);
            $keyboard[] = [
                $reminder['paused']
                    ? ['text' => "Resume #{$reminder['id']}", 'callback_data' => "r:r:{$reminder['id']}"]
                    : ['text' => "Pause #{$reminder['id']}", 'callback_data' => "r:p:{$reminder['id']}"],
                ['text' => "Cancel #{$reminder['id']}", 'callback_data' => "r:c:{$reminder['id']}"],
            ];
        }
        return [implode("\n", $lines), $keyboard];
    }

    /**
     * A /reminders button pressed: the reminder changed, and the list shown again.
     *
     * @return string|null What was done, or null when that reminder is no longer there.
     */
    private function changeReminder(int $chat, string $action, int $id, int $message, ?int $thread = null): ?string
    {
        $done = match ($action) {
            'p' => $this->reminders->pause($chat, $id) ? "Paused #{$id}" : null,
            'r' => $this->reminders->resume($chat, $id) ? "Resumed #{$id}" : null,
            default => $this->reminders->cancel($chat, $id) ? "Cancelled #{$id}" : null,
        };
        $this->remindersChanged();
        $this->showReminders($chat, $message, $thread);
        return $done;
    }

    private function notify(int $chat, string $text, ?int $thread = null): void
    {
        try {
            $this->telegram->deliver('sendMessage', ['chat_id' => $chat, 'text' => $text] + ($thread !== null ? ['message_thread_id' => $thread] : []));
        } catch (TelegramError $error) {
            ($this->say)("Telegram: {$error->getMessage()}");
        }
    }

    /** The workspace Bia starts in, with its Telegram manners the first time. */
    private function workspace(): void
    {
        $workspace = $this->settings->workspace;
        if (!is_dir($workspace) && !mkdir($workspace, 0700, true) && !is_dir($workspace)) {
            throw new \RuntimeException("Cannot create the workspace {$workspace}.");
        }
        if (!is_file($workspace . '/AGENTS.md')) {
            file_put_contents($workspace . '/AGENTS.md', self::AGENTS . "\n");
        }
    }

    /**
     * Ends every conversation: what runs is stopped, and each Bia is given a
     * moment to end on its own.
     */
    private function close(): void
    {
        $ending = array_filter(array_map(static fn (Conversation $conversation) => $conversation->close(), $this->conversations));
        for ($waited = 0.0; $waited < 5.5 && array_filter($ending, static fn ($process): bool => $process->running()) !== []; $waited += 0.1) {
            try {
                Async::sleep(EventLoop::current(), 0.1);
            } catch (CancelledException) {
                break;
            }
        }
    }

    private static function code(): string
    {
        $alphabet = 'abcdefghjkmnpqrstuvwxyz23456789';
        $code = '';
        for ($i = 0; $i < 10; $i++) {
            $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        return $code;
    }
}
