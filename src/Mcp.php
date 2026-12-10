<?php

declare(strict_types=1);

namespace Stand;

/**
 * `stand mcp --chat <id>`: an MCP server, over standard input and output,
 * that gives Bia's model one tool, `reminders`, to manage the chat's
 * reminders and routines. Stand starts Bia with it (`--mcp-config`); the
 * running bot sees what changed and hands each reminder to Bia when due.
 */
final class Mcp
{
    private const VERSION = '2025-06-18';

    public function __construct(
        private readonly Reminders $reminders,
        private readonly int $chat,
        private readonly ?int $thread = null,
    ) {}

    /**
     * Answers requests, a JSON object a line, until the input ends.
     *
     * @param resource $input
     * @param resource $output
     */
    public function serve(mixed $input, mixed $output): void
    {
        while (($line = fgets($input)) !== false) {
            $request = json_decode($line, true);
            if (!is_array($request) || !isset($request['method'])) {
                continue;
            }
            try {
                $answer = $this->answer((string) $request['method'], is_array($request['params'] ?? null) ? $request['params'] : []);
            } catch (\Throwable $error) {
                $answer = $error;
            }
            if (!array_key_exists('id', $request)) {
                continue; // a notification: nothing to answer
            }
            $reply = ['jsonrpc' => '2.0', 'id' => $request['id']];
            $reply += $answer instanceof \Throwable
                ? ['error' => ['code' => $answer->getCode() ?: -32603, 'message' => $answer->getMessage()]]
                : ['result' => $answer];
            fwrite($output, json_encode($reply, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
            fflush($output);
        }
    }

    /**
     * @param array<string, mixed> $params
     */
    private function answer(string $method, array $params): mixed
    {
        return match ($method) {
            'initialize' => [
                'protocolVersion' => is_string($params['protocolVersion'] ?? null) ? $params['protocolVersion'] : self::VERSION,
                'capabilities' => ['tools' => new \stdClass()],
                'serverInfo' => ['name' => 'stand', 'version' => Application::VERSION],
            ],
            'ping' => new \stdClass(),
            'tools/list' => ['tools' => [self::tool()]],
            'tools/call' => $this->call((string) ($params['name'] ?? ''), is_array($params['arguments'] ?? null) ? $params['arguments'] : []),
            default => new \RuntimeException("No method {$method}.", -32601),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private static function tool(): array
    {
        return [
            'name' => 'reminders',
            'description' => 'The user\'s reminders and routines, kept by their Telegram bot: "remind me at 5 to call mom", "every morning at 7, tell me the weather", "every 30 minutes, remind me to drink water". When one is due you are given its task in this chat, and what you reply is sent to the user. Times are the user\'s local time, the machine\'s: no need to ask for a time zone. add: when, task, repeat. list: what is planned, and the time now. cancel, pause, resume: by id.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'action' => ['type' => 'string', 'enum' => ['add', 'list', 'cancel', 'pause', 'resume']],
                    'when' => ['type' => 'string', 'description' => 'For add: local time, as "2026-12-05 17:00", "tomorrow 07:00", "+30 minutes" or "next monday 9:00"; the first time, for a routine.'],
                    'task' => ['type' => 'string', 'description' => 'For add: what to do when it is due, written for yourself then, e.g. "Remind the user to call their mom."'],
                    'repeat' => ['type' => 'string', 'description' => 'For add: none (once, the default), hourly, daily, weekdays, weekly or monthly, at the time of day of when; or an interval, "every 15 minutes", "every 2 hours", "every 3 days", "every 2 weeks" (at least a minute).'],
                    'id' => ['type' => 'integer', 'description' => 'For cancel, pause and resume.'],
                ],
                'required' => ['action'],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array{content: list<array{type: string, text: string}>, isError: bool}
     */
    private function call(string $name, array $arguments): array
    {
        if ($name !== 'reminders') {
            return self::result("No tool {$name}.", false);
        }
        $id = (int) ($arguments['id'] ?? 0);
        return match ((string) ($arguments['action'] ?? '')) {
            'add' => $this->add($arguments),
            'list' => $this->list(),
            'cancel' => $this->reminders->cancel($this->chat, $id) ? self::result("Cancelled #{$id}.") : self::result("No reminder #{$id}.", false),
            'pause' => $this->reminders->pause($this->chat, $id) ? self::result("Paused #{$id}.") : self::result("No running reminder #{$id}.", false),
            'resume' => $this->reminders->resume($this->chat, $id) ? self::result("Resumed #{$id}.") : self::result("No paused reminder #{$id}.", false),
            default => self::result('action is add, list, cancel, pause or resume.', false),
        };
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array{content: list<array{type: string, text: string}>, isError: bool}
     */
    private function add(array $arguments): array
    {
        $task = trim((string) ($arguments['task'] ?? ''));
        $when = trim((string) ($arguments['when'] ?? ''));
        $repeat = (string) ($arguments['repeat'] ?? 'none');
        if ($task === '' || $when === '') {
            return self::result('add needs when and task.', false);
        }
        $at = strtotime($when);
        if ($at === false) {
            return self::result("Could not read the time \"{$when}\": give it as \"2026-12-05 17:00\", \"tomorrow 07:00\" or \"+30 minutes\". Now is " . self::now() . '.', false);
        }
        if ($at < time() - 60) {
            return self::result('That time has passed: now is ' . self::now() . '.', false);
        }
        $repeat = Reminders::repeat($repeat);
        if ($repeat === null) {
            return self::result('repeat is one of: ' . implode(', ', Reminders::REPEATS) . ', or an interval as "every 15 minutes", "every 2 hours", "every 3 days" or "every 2 weeks".', false);
        }
        $id = $this->reminders->add($this->chat, $task, max($at, time()), $repeat, $this->thread);
        return self::result("Planned #{$id}: " . Reminders::describe(['at' => $at, 'repeat' => $repeat, 'paused' => false, 'task' => $task]));
    }

    /**
     * @return array{content: list<array{type: string, text: string}>, isError: bool}
     */
    private function list(): array
    {
        $lines = ['Now is ' . self::now() . '.'];
        foreach ($this->reminders->list($this->chat, $this->thread) as $reminder) {
            $lines[] = "#{$reminder['id']} " . Reminders::describe($reminder);
        }
        if (count($lines) === 1) {
            $lines[] = 'Nothing is planned.';
        }
        return self::result(implode("\n", $lines));
    }

    private static function now(): string
    {
        return date('D j M Y H:i (T)');
    }

    /**
     * @return array{content: list<array{type: string, text: string}>, isError: bool}
     */
    private static function result(string $text, bool $ok = true): array
    {
        return ['content' => [['type' => 'text', 'text' => $text]], 'isError' => !$ok];
    }
}
