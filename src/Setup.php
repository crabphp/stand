<?php

declare(strict_types=1);

namespace Stand;

use Crab\Engine\Async\Cancellation;

/**
 * `stand setup`: from nothing to a bot to talk to, in four steps. Bia's
 * model (`bia setup`, Bia's own), the bot's token from @BotFather, the
 * owner's account paired by a link or a QR code, and the service that
 * keeps it running. A step already done is kept, unless asked otherwise;
 * it is safe to run again.
 */
final class Setup
{
    /**
     * @param resource $in
     * @param resource $out
     */
    public function __construct(
        private readonly mixed $in = STDIN,
        private readonly mixed $out = STDOUT,
    ) {}

    public function run(Cancellation $cancellation): int
    {
        $this->say("\e[1mstand setup\e[0m · Bia on Telegram");

        $this->step('1. AI model');
        $bia = self::bia();
        if ($bia === null) {
            $this->fail('Bia is not installed: curl -fsSL https://raw.githubusercontent.com/crabphp/stand/main/install.sh | sh');
            return 1;
        }
        if (self::interactive([...$bia, 'setup']) !== 0) {
            $this->fail('Bia has no model that answers yet: run stand setup again once it has.');
            return 1;
        }

        $this->step('2. Telegram bot');
        $bot = $this->token($cancellation);
        if ($bot === null) {
            return 1;
        }
        [$telegram, $name] = $bot;

        $this->step('3. Your Telegram account');
        if (!$this->pair($telegram, $name, $cancellation)) {
            return 1;
        }

        $this->step('4. Always on');
        if (Service::supported()) {
            $log = Service::install();
            $linger = Service::linger();
            $this->ok('Running, and starts again ' . ($linger === false ? 'when you log in' : 'with the machine') . ". Its log: {$log}");
            if ($linger === false) {
                $user = (string) (posix_getpwuid(posix_geteuid())['name'] ?? 'you');
                $this->fail("It stops when you log out. To keep it running, have an admin run: sudo loginctl enable-linger {$user}");
            }
        } else {
            $this->say('Run Stand, and keep it running, to keep the bot up.');
        }
        $this->say('');
        $this->ok("Done. Say hi to @{$name} in Telegram.");
        return 0;
    }

    /**
     * The bot's token: the one kept, or one pasted from @BotFather, checked
     * with Telegram and kept in the `stand` part of Bia's config.
     *
     * @return array{Telegram, string}|null The bot, and its name.
     */
    private function token(Cancellation $cancellation): ?array
    {
        Settings::migrate();
        $kept = trim((string) (self::telegram()['token'] ?? ''));
        if ($kept !== '') {
            $name = $this->name(new Telegram($kept), $cancellation);
            if ($name !== null) {
                $this->ok("Your bot is @{$name}");
                if (!$this->yes('Use another bot?', false)) {
                    return [new Telegram($kept), $name];
                }
            }
        }
        $this->say('In Telegram, open @BotFather, send /newbot, pick a name and a username,');
        $this->say('and copy the token it gives you, like 123456789:AAH…');
        while (true) {
            $token = $this->secret('Paste the token (it is not shown): ');
            if ($token === null) {
                return null;
            }
            if (preg_match('/^\d+:[\w-]{30,}$/', $token) !== 1) {
                $this->fail('That is not a bot token: it looks like 123456789:AAH…');
                continue;
            }
            $telegram = new Telegram($token);
            $name = $this->name($telegram, $cancellation);
            if ($name === null) {
                $this->fail('Telegram does not know that token.');
                continue;
            }
            ConfigFile::set(Settings::file(), ['telegram', 'token'], $token);
            $this->ok("Your bot is @{$name}");
            return [$telegram, $name];
        }
    }

    /**
     * The owner: kept, or paired now, by the first to open the link or send
     * the code. The service is stopped meanwhile: one program at a time
     * reads a bot's messages.
     */
    private function pair(Telegram $telegram, string $name, Cancellation $cancellation): bool
    {
        $state = new State(Settings::statePath());
        $configured = self::telegram()['owner'] ?? null;
        if (is_numeric($configured)) {
            $this->ok("Owner set in the config: {$configured}");
            return true;
        }
        if ($state->owner() !== null) {
            $this->ok("Paired with {$state->owner()}");
            if (!$this->yes('Pair another account?', false)) {
                return true;
            }
        }
        Service::stop();
        $code = self::code();
        $link = "https://t.me/{$name}?start={$code}";
        $this->say("On your phone, open {$link}");
        $this->say("and press Start; or send @{$name} the code {$code}.");
        self::qr($link);
        $this->say('Waiting…');
        $offset = (int) ($state->get('offset') ?? 0);
        while (true) {
            try {
                $updates = $telegram->call('getUpdates', ['offset' => $offset, 'timeout' => 25, 'allowed_updates' => ['message']], $cancellation);
            } catch (TelegramError $error) {
                if ($error->getCode() === 409) {
                    $this->fail('Another program reads this bot\'s messages: stop it (another Stand?), then run setup again.');
                    return false;
                }
                \Crab\Engine\Async\Async::sleep(\Crab\Engine\EventLoop::current(), min(30.0, $error->retryAfter > 0 ? $error->retryAfter : 2.0), $cancellation);
                continue;
            }
            foreach (is_array($updates) ? $updates : [] as $update) {
                $offset = max($offset, (int) $update['update_id'] + 1);
                $message = $update['message'] ?? null;
                $text = trim((string) preg_replace('/^\/start(?:@\w+)?\s*/i', '', trim((string) ($message['text'] ?? ''))));
                if (!is_array($message) || ($message['chat']['type'] ?? '') !== 'private' || !hash_equals($code, $text)) {
                    continue;
                }
                $owner = (int) $message['from']['id'];
                $first = (string) ($message['from']['first_name'] ?? '');
                $state->set('owner', (string) $owner);
                $state->set('pairing', null);
                $state->set('offset', (string) $offset);
                try {
                    $telegram->deliver('sendMessage', ['chat_id' => (int) $message['chat']['id'], 'text' => "Hi {$first}, I'm Bia. Just write to me."]);
                } catch (TelegramError) {
                    // The greeting only: the pairing is kept.
                }
                $this->ok("Paired with {$first}");
                return true;
            }
            $state->set('offset', (string) $offset);
        }
    }

    private function name(Telegram $telegram, Cancellation $cancellation): ?string
    {
        try {
            $me = $telegram->call('getMe', cancellation: $cancellation);
            return is_array($me) && is_string($me['username'] ?? null) ? $me['username'] : null;
        } catch (TelegramError) {
            return null;
        }
    }

    /**
     * The command that runs Bia: the one the config names, or bia on PATH.
     *
     * @return list<string>|null
     */
    private static function bia(): ?array
    {
        $bia = Settings::values()['bia'] ?? 'bia';
        $command = is_array($bia) ? array_values(array_map(strval(...), $bia)) : [(string) $bia];
        $program = $command[0] ?? '';
        if (str_starts_with($program, '~/')) {
            $program = (string) getenv('HOME') . substr($program, 1);
            $command[0] = $program;
        }
        if (str_contains($program, '/')) {
            return is_executable($program) ? $command : null;
        }
        foreach (explode(':', (string) getenv('PATH')) as $dir) {
            if ($dir !== '' && is_executable("{$dir}/{$program}")) {
                return ["{$dir}/{$program}", ...array_slice($command, 1)];
            }
        }
        return null;
    }

    /**
     * The Telegram part of Stand's settings, as they are now.
     *
     * @return array<string, mixed>
     */
    private static function telegram(): array
    {
        return Settings::values()['telegram'];
    }

    /**
     * Runs a command on this terminal, its questions answered here.
     *
     * @param list<string> $command
     */
    private static function interactive(array $command): int
    {
        $process = proc_open($command, [STDIN, STDOUT, STDERR], $pipes);
        return is_resource($process) ? proc_close($process) : 1;
    }

    /** The link as a QR code, when qrencode is there to draw one. */
    private static function qr(string $link): void
    {
        foreach (explode(':', (string) getenv('PATH')) as $dir) {
            if ($dir !== '' && is_executable("{$dir}/qrencode")) {
                self::interactive(["{$dir}/qrencode", '-t', 'ANSIUTF8', '-m', '2', $link]);
                return;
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

    private function ask(string $label): ?string
    {
        fwrite($this->out, $label);
        $line = fgets($this->in);
        return $line === false ? null : trim($line);
    }

    /** A line typed without being shown, as a token: whoever has it reads the bot's messages. */
    private function secret(string $label): ?string
    {
        $tty = function_exists('stream_isatty') && @stream_isatty($this->in);
        $saved = $tty ? trim((string) shell_exec('stty -g < /dev/tty 2>/dev/null')) : '';
        if ($saved !== '') {
            shell_exec('stty -echo < /dev/tty 2>/dev/null');
        }
        try {
            return $this->ask($label);
        } finally {
            if ($saved !== '') {
                shell_exec('stty ' . escapeshellarg($saved) . ' < /dev/tty 2>/dev/null');
                fwrite($this->out, PHP_EOL);
            }
        }
    }

    private function yes(string $question, bool $default): bool
    {
        $answer = strtolower((string) $this->ask($question . ($default ? ' [Y/n] ' : ' [y/N] ')));
        return $answer === '' ? $default : str_starts_with($answer, 'y');
    }

    private function step(string $title): void
    {
        $this->say('');
        $this->say("\e[1m{$title}\e[0m");
    }

    private function ok(string $text): void
    {
        $this->say("\e[32m✓\e[0m {$text}");
    }

    private function fail(string $text): void
    {
        $this->say("\e[31m✗\e[0m {$text}");
    }

    private function say(string $line): void
    {
        fwrite($this->out, $line . PHP_EOL);
    }
}
