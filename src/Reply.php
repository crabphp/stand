<?php

declare(strict_types=1);

namespace Stand;

/**
 * One chat's reply as Bia writes it, a message for each step of its work.
 *
 * Classic replies (the default) stream the old way: "typing…" while Bia
 * works, then a message that is edited as the text comes. Telegram's
 * drafts would stream more smoothly, but a client moves the owner's last
 * message to the top of the screen to make room for one, at every message.
 * Rich replies stream into drafts, which is the only way they stream, and
 * are sent once written. Neither has a Stop button: Telegram's takes the
 * send button's place; /stop stops Bia.
 */
final class Reply
{
    /** Seconds between two updates: an edit, or a draft. */
    private const EDIT_EVERY = 1.0;
    private const DRAFT_EVERY = 0.5;
    /** "typing…" lasts 5 seconds, a draft 30: each is shown again before then. */
    private const TYPING = 4.0;
    private const DRAFT = 20.0;
    /** Rich messages take 32768 characters; plain ones 4096. */
    private const RICH = 30000;
    private const PLAIN = 4000;
    /** Classic messages take 4096 characters as shown: Markdown is cut a little shorter. */
    private const CLASSIC = 3500;

    private bool $active = false;
    private string $text = '';
    private bool $changed = false;
    private float $shown = 0.0;
    /** Whether this step's words are on screen yet: the first are shown at once, the rest paced. */
    private bool $worded = false;
    /** The classic message being written, and what it shows. */
    private ?int $live = null;
    private string $liveText = '';
    /** The rich draft being written, and whether Telegram takes its Markdown. */
    private int $draft = 0;
    private bool $richDraft = true;

    /**
     * @param bool $richMessages Telegram's rich messages; classic HTML ones when false.
     */
    public function __construct(
        private readonly int $chat,
        private readonly Telegram $telegram,
        private bool $richMessages = false,
        private readonly ?int $thread = null,
    ) {}

    /** Rich messages from the next step on, or classic ones. */
    public function format(bool $rich): void
    {
        $this->richMessages = $rich;
    }

    /** A turn starts: "typing…" (or "Thinking…") until there is text. */
    public function begin(): void
    {
        $this->active = true;
        $this->fresh();
        $this->show();
    }

    public function delta(string $text): void
    {
        $this->text .= $text;
        $this->changed = true;
    }

    /** Bia works with a tool: "typing…" while nothing new is written. */
    public function working(): void
    {
        if ($this->active && trim($this->text) === '') {
            $this->changed = true;
        }
    }

    /** A step of Bia's work is written: what it wrote is sent, or its message finished. */
    public function step(): void
    {
        $text = trim($this->text);
        $live = $this->live;
        $this->fresh();
        if ($text === '') {
            return;
        }
        if ($live !== null && !$this->richMessages) {
            $this->finish($live, $text);
            return;
        }
        $this->send($text);
    }

    /** Bia waits on the owner, as for a question's answer: no "typing…" meanwhile. */
    public function pause(): void
    {
        $this->step();
        $this->active = false;
    }

    /** Bia goes on after a pause. */
    public function resume(): void
    {
        if (!$this->active) {
            $this->active = true;
            $this->changed = true;
        }
    }

    public function fail(string $message): void
    {
        $this->step();
        foreach (Markdown::split($message, self::PLAIN) as $piece) {
            $this->plain($piece);
        }
    }

    /** A note for the owner, as a plugin's: after what Bia wrote, as it is. */
    public function note(string $text): void
    {
        if (trim($text) === '') {
            return;
        }
        $this->step();
        foreach (Markdown::split($text, self::PLAIN) as $piece) {
            $this->plain($piece);
        }
    }

    /** The turn is over. */
    public function end(): void
    {
        $this->step();
        $this->active = false;
    }

    /**
     * Seconds until the reply is due to be shown again, or null when it is not.
     */
    public function due(): ?float
    {
        if (!$this->active) {
            return null;
        }
        if ($this->changed && !$this->worded && trim($this->text) !== '') {
            return 0.0; // the first words of a step: no wait behind the typing
        }
        if ($this->changed) {
            $wait = $this->richMessages ? self::DRAFT_EVERY : self::EDIT_EVERY;
        } elseif ($this->richMessages) {
            $wait = self::DRAFT;
        } elseif (trim($this->text) === '') {
            $wait = self::TYPING;
        } else {
            return null; // a message being written stays on its own
        }
        return max(0.0, $this->shown + $wait - microtime(true));
    }

    /** Shows the reply, when it is due. */
    public function flush(): void
    {
        if ($this->due() === 0.0) {
            $this->show();
        }
    }

    private function fresh(): void
    {
        $this->text = '';
        $this->changed = false;
        $this->worded = false;
        $this->live = null;
        $this->liveText = '';
        $this->draft = random_int(1, 2_147_483_647);
        $this->richDraft = true;
    }

    private function show(): void
    {
        $this->shown = microtime(true);
        $this->changed = false;
        $text = trim($this->text);
        $this->worded = $this->worded || $text !== '';
        try {
            if ($this->richMessages) {
                $this->showDraft($text);
            } elseif ($text === '') {
                $this->telegram->call('sendChatAction', $this->target(['action' => 'typing']));
            } else {
                $this->showLive($text);
            }
        } catch (TelegramError) {
            // Only a preview: the message itself comes at the step's end.
        }
    }

    /** The classic message, sent with the first words and edited as more come. */
    private function showLive(string $text): void
    {
        $shown = mb_strlen($text) > self::CLASSIC ? mb_substr($text, 0, self::CLASSIC) . "\n…" : $text;
        if ($shown === $this->liveText) {
            return;
        }
        if ($this->live === null) {
            $sent = $this->telegram->call('sendMessage', $this->target(['text' => Html::from($shown), 'parse_mode' => 'HTML']));
            $this->live = (int) ($sent['message_id'] ?? 0) ?: null;
        } else {
            $this->edit($this->live, $shown);
        }
        $this->liveText = $shown;
    }

    private function showDraft(string $text): void
    {
        if ($text !== '' && $this->richDraft) {
            try {
                $this->telegram->call('sendRichMessageDraft', $this->target([
                    'draft_id' => $this->draft,
                    'rich_message' => ['markdown' => Markdown::prepare(mb_substr($text, 0, self::RICH))],
                ]));
                return;
            } catch (TelegramError $error) {
                if ($error->getCode() !== 400) {
                    throw $error;
                }
                $this->richDraft = false;
            }
        }
        $this->telegram->call('sendMessageDraft', $this->target([
            'draft_id' => $this->draft,
            // The end of a long text: the newest is what is worth watching.
            'text' => mb_strlen($text) > self::PLAIN ? '…' . mb_substr($text, -self::PLAIN) : $text,
        ]));
    }

    /**
     * The classic message written so far, made whole: its first part in
     * place, the rest of a long text as messages after it.
     */
    private function finish(int $live, string $text): void
    {
        $parts = Markdown::split($text, self::CLASSIC);
        $first = (string) array_shift($parts);
        try {
            $this->edit($live, $first, final: true);
        } catch (TelegramError $error) {
            // The message would stay a preview: the whole of it is sent anew.
            fwrite(STDERR, "stand: a reply could not be finished in place ({$error->getMessage()}): sent anew\n");
            $this->classic($first);
        }
        foreach ($parts as $part) {
            $this->classic($part);
        }
    }

    /**
     * @throws TelegramError
     */
    private function edit(int $message, string $markdown, bool $final = false): void
    {
        $parameters = ['chat_id' => $this->chat, 'message_id' => $message, 'text' => Html::from($markdown), 'parse_mode' => 'HTML'];
        try {
            // A preview may be skipped; the last edit makes the reply whole, so it waits out a limit.
            $final ? $this->telegram->deliver('editMessageText', $parameters) : $this->telegram->call('editMessageText', $parameters);
        } catch (TelegramError $error) {
            if (str_contains($error->getMessage(), 'not modified')) {
                return; // it already says this
            }
            if ($error->getCode() !== 400) {
                throw $error;
            }
            // Markup Telegram would not take: the words matter more.
            $plain = ['chat_id' => $this->chat, 'message_id' => $message, 'text' => $markdown];
            $final ? $this->telegram->deliver('editMessageText', $plain) : $this->telegram->call('editMessageText', $plain);
        }
    }

    private function send(string $text): void
    {
        if (!$this->richMessages) {
            foreach (Markdown::split($text, self::CLASSIC) as $part) {
                $this->classic($part);
            }
            return;
        }
        foreach (Markdown::split($text, self::RICH) as $part) {
            try {
                $this->telegram->deliver('sendRichMessage', $this->target([
                    'rich_message' => ['markdown' => Markdown::prepare($part)],
                ]));
                continue;
            } catch (TelegramError $error) {
                if ($error->getCode() !== 400) {
                    fwrite(STDERR, "stand: a reply was not delivered: {$error->getMessage()}\n");
                    continue;
                }
                // Markup Telegram would not take: the words matter more.
            }
            foreach (Markdown::split($part, self::PLAIN) as $piece) {
                $this->plain($piece);
            }
        }
    }

    private function classic(string $markdown): void
    {
        try {
            $this->telegram->deliver('sendMessage', $this->target(['text' => Html::from($markdown), 'parse_mode' => 'HTML']));
        } catch (TelegramError $error) {
            if ($error->getCode() !== 400) {
                fwrite(STDERR, "stand: a reply was not delivered: {$error->getMessage()}\n");
                return;
            }
            $this->plain($markdown); // markup Telegram would not take: the words matter more
        }
    }

    private function plain(string $text): void
    {
        try {
            $this->telegram->deliver('sendMessage', $this->target(['text' => $text]));
        } catch (TelegramError $error) {
            fwrite(STDERR, "stand: a reply was not delivered: {$error->getMessage()}\n");
        }
    }

    /**
     * @param array<string, mixed> $parameters
     * @return array<string, mixed>
     */
    private function target(array $parameters): array
    {
        return ['chat_id' => $this->chat]
            + ($this->thread !== null ? ['message_thread_id' => $this->thread] : [])
            + $parameters;
    }
}
