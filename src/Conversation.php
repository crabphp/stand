<?php

declare(strict_types=1);

namespace Stand;

use Crab\Engine\Async\Async;
use Crab\Engine\Async\Task;
use Crab\Engine\EventLoop;
use Crab\Engine\Process\Process;

/**
 * One chat with Bia: a `bia --stdio` started in the workspace when the
 * chat writes, kept while it talks, and let go after a quiet while. What
 * Bia says is handled in order, in a task of the conversation's own, so a
 * slow call to Telegram holds no other chat.
 */
final class Conversation
{
    private ?Process $process = null;
    private string $output = '';
    private string $errors = '';
    /** @var list<array<string, mixed>> Bia's events, and the conversation's own, waiting to be handled. */
    private array $queue = [];
    /** @var (\Closure(mixed=): void)|null */
    private ?\Closure $wake = null;
    private ?Task $task = null;
    private bool $working = false;
    private int $generation = 0;
    private ?string $quiet = null;
    /** The model or effort changed while Bia worked: it is let go once done, to start again with them. */
    private bool $restart = false;
    /** The reminder this turn does, and whether Bia failed it: it is tried again then. */
    private ?int $reminder = null;
    private bool $failedTurn = false;
    /** @var array<int, array{message: int, text: string, labels: list<string>, chosen: ?string}> The questions Bia waits on, by id. */
    private array $questions = [];
    private readonly Reply $reply;
    /** What the last Bia said of itself, how big the conversation was at its last request, and what last failed. */
    private ?string $model = null;
    private ?string $effort = null;
    private ?string $version = null;
    private ?int $tokens = null;
    private ?string $failure = null;
    private ?float $failedAt = null;

    private readonly string $key;

    /**
     * @param (\Closure(): void)|null $changed Told when Bia may have changed the reminders, or has gone quiet.
     * @param (\Closure(int, bool): void)|null $reminded Told, once its turn is over, whether Bia did a reminder.
     */
    public function __construct(
        private readonly int $chat,
        private readonly Telegram $telegram,
        private readonly State $state,
        private readonly Settings $settings,
        private readonly ?\Closure $changed = null,
        private readonly ?\Closure $reminded = null,
        private readonly ?int $thread = null,
    ) {
        $this->key = State::key($chat, $thread);
        $format = $state->get("format:{$this->key}");
        $this->reply = new Reply($chat, $telegram, $format === null ? $settings->rich : $format === 'rich', $thread);
    }

    /**
     * Where the chat stands, for /status.
     *
     * @return array{working: bool, pid: ?int, session: ?string, model: ?string, effort: ?string, version: ?string, tokens: ?int, rich: bool, failure: ?string, failedAt: ?float}
     */
    public function status(): array
    {
        $format = $this->state->get("format:{$this->key}");
        return [
            'working' => $this->working,
            'pid' => $this->process?->pid(),
            'session' => $this->state->session($this->chat, $this->thread),
            'model' => $this->model ?? $this->state->get("model:{$this->key}"),
            'effort' => $this->effort ?? $this->state->get("effort:{$this->key}"),
            'version' => $this->version,
            'tokens' => $this->tokens,
            'rich' => $format === null ? $this->settings->rich : $format === 'rich',
            'failure' => $this->failure,
            'failedAt' => $this->failedAt,
        ];
    }

    private function failed(string $message): void
    {
        $this->failure = $message;
        $this->failedAt = microtime(true);
    }

    /**
     * Switches the chat's replies between rich and classic messages, and keeps the choice.
     *
     * @return bool Whether replies are rich now.
     */
    public function toggleFormat(): bool
    {
        $format = $this->state->get("format:{$this->key}");
        $rich = !($format === null ? $this->settings->rich : $format === 'rich');
        $this->state->set("format:{$this->key}", $rich ? 'rich' : 'classic');
        $this->reply->format($rich);
        return $rich;
    }

    /**
     * The owner wrote: a turn, or, while one runs, a word that steers it.
     *
     * @param list<string> $images Paths of the photos sent with it.
     * @param int|null $reminder The reminder it hands Bia, told done or failed once the turn is over.
     */
    public function say(string $text, array $images = [], ?int $reminder = null): void
    {
        if ($reminder !== null) {
            $this->reminder = $reminder;
            $this->failedTurn = false;
        }
        $this->stayAwake();
        $this->start();
        if (!$this->working) {
            $this->generation++;
            $this->working = true;
            $this->state->working($this->chat, true, $this->thread);
            $this->push(['type' => '.begin']);
        }
        $this->write($images === [] ? ['type' => 'message', 'text' => $text] : ['type' => 'message', 'text' => $text, 'images' => $images]);
    }

    /**
     * The owner pressed one of a question's buttons.
     *
     * @return string|null The answer given, or null when that question no longer waits.
     */
    public function choose(int $question, int $index): ?string
    {
        $label = $this->questions[$question]['labels'][$index] ?? null;
        if ($label === null || $this->process === null) {
            return null;
        }
        $this->questions[$question]['chosen'] = $label;
        $this->write(['type' => 'answer', 'text' => $label]);
        return $label;
    }

    /** The owner pressed Stop. */
    public function stop(): void
    {
        if ($this->working) {
            $this->write(['type' => 'cancel']);
        }
    }

    /**
     * Lets Bia go: what runs is stopped, and its input closed, so it ends.
     * The chat's session stays, for the next message, unless it is forgotten.
     */
    public function close(bool $forget = false): ?Process
    {
        $this->stayAwake();
        if ($forget) {
            $this->state->keepSession($this->chat, null, $this->thread);
        }
        $process = $this->process;
        if ($process === null) {
            return null;
        }
        $this->stop();
        // What it says from here on is no longer this chat's.
        $this->process = null;
        $this->model = null;
        $this->effort = null;
        $closedGeneration = ++$this->generation;
        if ($this->working) {
            $this->working = false;
            $this->state->working($this->chat, false, $this->thread);
            $this->push(['type' => '.closed', 'generation' => $closedGeneration]);
        }
        $process->stop(5.0);
        return $process;
    }

    private function start(): void
    {
        if ($this->process !== null) {
            return;
        }
        $command = [...$this->settings->bia, '--stdio', '--mcp-config', $this->tools()];
        // The chat's own choice (/model), else Stand's, else Bia's.
        $model = $this->state->get("model:{$this->key}") ?? $this->settings->model;
        $effort = $this->state->get("effort:{$this->key}") ?? $this->settings->effort;
        if ($model !== null) {
            array_push($command, '--model', $model);
        }
        if ($effort !== null) {
            array_push($command, '--effort', $effort);
        }
        $session = $this->state->session($this->chat, $this->thread);
        if ($session !== null) {
            array_push($command, '--resume', $session);
        }
        $this->output = '';
        $this->errors = '';
        $process = Process::start($command, $this->settings->workspace);
        $process->onOutput(function (string $chunk) use (&$process): void {
            if ($this->process !== $process) {
                return;
            }
            $this->output .= $chunk;
            while (($end = strpos($this->output, "\n")) !== false) {
                $line = substr($this->output, 0, $end);
                $this->output = substr($this->output, $end + 1);
                $event = json_decode($line, true);
                if (is_array($event) && is_string($event['type'] ?? null)) {
                    $this->push($event);
                }
            }
            if (strlen($this->output) > 4_194_304) {
                $this->output = '';
            }
        });
        $process->onError(function (string $chunk) use (&$process): void {
            if ($this->process === $process) {
                $this->errors = substr($this->errors . $chunk, -4000);
            }
        });
        $process->onExit(function (?int $code) use (&$process): void {
            if ($this->process !== $process) {
                return; // let go on purpose
            }
            $this->process = null;
            $this->push(['type' => '.exit', 'code' => $code, 'errors' => trim($this->errors)]);
        });
        $this->process = $process;
        $this->task ??= Task::spawn(EventLoop::current(), $this->handleAll(...));
    }

    /**
     * The chat's model or effort changed: Bia starts again with them, now if
     * it is quiet, else once it is done. The conversation goes on.
     */
    public function reconfigure(): void
    {
        if ($this->working) {
            $this->restart = true;
            return;
        }
        $this->close();
    }

    /** Whether a turn runs, or Bia waits on an answer: a reminder waits for its end. */
    public function busy(): bool
    {
        return $this->working;
    }

    /**
     * Stand's own tools for this chat's Bia, in mcp.json's format: the
     * reminders, through `stand mcp`.
     */
    private function tools(): string
    {
        $self = Settings::self();
        $suffix = $this->thread === null ? (string) $this->chat : "{$this->chat}-{$this->thread}";
        $file = dirname($this->settings->state()) . "/mcp-{$suffix}.json";
        $args = [...array_slice($self, 1), 'mcp', '--chat', (string) $this->chat];
        if ($this->thread !== null) {
            array_push($args, '--thread', (string) $this->thread);
        }
        $config = json_encode(['mcpServers' => ['stand' => [
            'command' => $self[0],
            'args' => $args,
            'env' => ['BIA_HOME' => $this->settings->home],
        ]]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0700, true);
        }
        if (!is_file($file) || file_get_contents($file) !== $config) {
            file_put_contents($file, $config);
        }
        return $file;
    }

    /**
     * @param array<string, mixed> $line
     */
    private function write(array $line): void
    {
        $this->process?->write(json_encode($line, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
    }

    /**
     * @param array<string, mixed> $event
     */
    private function push(array $event): void
    {
        $this->queue[] = $event;
        $wake = $this->wake;
        $this->wake = null;
        $wake?->__invoke();
    }

    /**
     * Handles what Bia says, in order, and keeps the draft fresh between.
     */
    private function handleAll(): void
    {
        $loop = EventLoop::current();
        while (true) {
            if ($this->queue === []) {
                $due = $this->reply->due();
                Async::await($loop, function (\Closure $resume) use ($loop, $due): ?\Closure {
                    $this->wake = $resume;
                    if ($due === null) {
                        return null;
                    }
                    $timer = $loop->delay(max(0.01, $due), static fn () => $resume());
                    return static fn () => $loop->cancel($timer);
                });
                $this->wake = null;
            }
            $events = $this->queue;
            $this->queue = [];
            foreach ($events as $event) {
                try {
                    $this->handle($event);
                } catch (\Throwable $error) {
                    fwrite(STDERR, "stand: {$error->getMessage()}\n");
                }
            }
            $this->reply->flush();
        }
    }

    /**
     * @param array<string, mixed> $event
     */
    private function handle(array $event): void
    {
        switch ($event['type']) {
            case '.begin':
                $this->reply->begin();
                break;
            case 'usage':
                $usage = is_array($event['data'] ?? null) ? $event['data'] : [];
                $this->tokens = (int) ($usage['input'] ?? 0) + (int) ($usage['output'] ?? 0);
                break;
            case 'ready':
                $this->model = is_string($event['model'] ?? null) ? $event['model'] : $this->model;
                $this->effort = is_string($event['effort'] ?? null) ? $event['effort'] : null;
                $this->version = is_string($event['version'] ?? null) ? $event['version'] : null;
                // no break: a resumed session is named here
            case 'session':
                $session = $event['session'] ?? $event['id'] ?? null;
                if (is_string($session) && $session !== '') {
                    $this->state->keepSession($this->chat, $session, $this->thread);
                }
                break;
            case 'text_delta':
                $this->reply->delta((string) ($event['text'] ?? ''));
                break;
            case 'turn':
                // A turn Bia started on its own, as a plugin may have it: its reply goes out as any other.
                if (!$this->working) {
                    $this->working = true;
                    $this->state->working($this->chat, true, $this->thread);
                    $this->reply->begin();
                }
                break;
            case 'tool_result':
                if (str_starts_with((string) ($event['name'] ?? ''), 'mcp__stand__')) {
                    ($this->changed)?->__invoke(); // a reminder planned, paused or cancelled
                }
                break;
            case 'tool_call':
            case 'web_search':
                $this->reply->working();
                break;
            case 'completed':
                $this->reply->step();
                if (($event['data']['finish_reason'] ?? '') === 'tool_calls') {
                    $this->reply->working(); // more work follows the text: "Thinking…" meanwhile
                }
                break;
            case 'result':
                $this->reply->step();
                break;
            case 'question':
                $this->ask($event);
                break;
            case 'answered':
                $this->answered((int) ($event['id'] ?? 0));
                break;
            case 'stopped':
                $this->reply->step();
                break;
            case 'note':
                $this->reply->note((string) ($event['text'] ?? ''));
                break;
            case 'error':
                $this->failedTurn = true;
                $this->failed((string) ($event['message'] ?? 'Something went wrong.'));
                $this->reply->fail(self::error((string) ($event['message'] ?? 'Something went wrong.')));
                break;
            case 'idle':
                $this->idle();
                break;
            case '.closed':
                if (($event['generation'] ?? null) === $this->generation) {
                    $this->idle();
                } else {
                    $this->reply->end();
                }
                break;
            case '.exit':
                if ($event['code'] !== 0) {
                    $errors = (string) $event['errors'];
                    $this->failed('Bia exited with code ' . ($event['code'] ?? '?') . ($errors === '' ? '' : ': ' . array_slice(explode("\n", $errors), -1)[0]));
                }
                if ($this->working) {
                    $this->failedTurn = true;
                    $errors = (string) $event['errors'];
                    $line = $errors === '' ? 'exit code ' . ($event['code'] ?? '?') : (string) array_slice(explode("\n", $errors), -1)[0];
                    $this->reply->fail('Bia stopped: ' . $line);
                    $this->idle();
                }
                break;
        }
    }

    private function idle(): void
    {
        $this->reply->end();
        $this->working = false;
        if ($this->reminder !== null) {
            $reminder = $this->reminder;
            $this->reminder = null;
            ($this->reminded)?->__invoke($reminder, !$this->failedTurn);
        }
        if ($this->restart) {
            $this->restart = false;
            $this->close(); // the next message starts it with the model chosen
        }
        ($this->changed)?->__invoke(); // a reminder that waited for this turn goes now
        $this->state->working($this->chat, false, $this->thread);
        $this->questions = [];
        $this->stayAwake();
        if ($this->process !== null) {
            // A quiet chat lets its Bia go; the next message starts another on the same session.
            $this->quiet = EventLoop::current()->delay($this->settings->idle, function (): void {
                $this->quiet = null;
                if (!$this->working) {
                    $this->close();
                }
            });
        }
    }

    private function stayAwake(): void
    {
        if ($this->quiet !== null) {
            EventLoop::current()->cancel($this->quiet);
            $this->quiet = null;
        }
    }

    /**
     * @param array<string, mixed> $event
     */
    private function ask(array $event): void
    {
        $this->reply->pause(); // what Bia wrote before it asked comes first; then it waits
        $labels = [];
        $keyboard = [];
        foreach (is_array($event['choices'] ?? null) ? $event['choices'] : [] as $index => $choice) {
            $label = (string) ($choice['label'] ?? '');
            $labels[] = $label;
            $keyboard[] = [['text' => mb_strimwidth($label, 0, 60, '…'), 'callback_data' => 'q:' . (int) $event['id'] . ':' . $index]];
        }
        $text = (string) ($event['text'] ?? '');
        $sent = $this->telegram->deliver('sendMessage', array_filter([
            'chat_id' => $this->chat,
            'message_thread_id' => $this->thread,
            'text' => $text,
            'reply_markup' => $keyboard === [] ? null : ['inline_keyboard' => $keyboard],
        ]));
        $this->questions[(int) $event['id']] = ['message' => (int) ($sent['message_id'] ?? 0), 'text' => $text, 'labels' => $labels, 'chosen' => null];
    }

    private function answered(int $id): void
    {
        $question = $this->questions[$id] ?? null;
        unset($this->questions[$id]);
        if ($this->working) {
            $this->reply->resume();
        }
        if ($question === null || $question['message'] === 0) {
            return;
        }
        try {
            // The buttons go; the answer picked stays under the question.
            $this->telegram->call('editMessageText', [
                'chat_id' => $this->chat,
                'message_id' => $question['message'],
                'text' => $question['chosen'] === null ? $question['text'] : $question['text'] . "\n\n→ " . $question['chosen'],
            ]);
        } catch (TelegramError) {
            // Already as it should be, or gone.
        }
    }

    /** Bia's own words for what failed, told as the owner needs them. */
    private static function error(string $message): string
    {
        if (str_contains($message, 'in use by another Bia')) {
            return 'This conversation is open in another Bia right now. Close it there, or send /new to start a new one here.';
        }
        return 'Something went wrong: ' . $message;
    }
}
