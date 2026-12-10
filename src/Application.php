<?php

declare(strict_types=1);

namespace Stand;

use Crab\Engine\Async\Cancellation;
use Crab\Engine\Async\CancelledException;
use Crab\Engine\Async\Task;
use Crab\Engine\EventLoop;
use Crab\Engine\EventLoop\StreamSelectEventLoop;

/**
 * `stand`: runs the gateway. `stand init`: keeps the bot's token in Bia's
 * config.
 */
final class Application
{
    public const VERSION = '0.3.2';

    /**
     * @param list<string> $arguments
     */
    public static function run(array $arguments): int
    {
        self::localTime();
        try {
            return match ($arguments[0] ?? '') {
                '', 'run' => self::serve(),
                'setup' => self::loop(static fn (Cancellation $cancellation): int => (new Setup())->run($cancellation)),
                'init' => self::init($arguments[1] ?? null),
                'service' => self::service(),
                'mcp' => self::mcp($arguments),
                '--version', 'version' => self::print(self::VERSION),
                '--help', '-h', 'help' => self::print(self::help()),
                default => throw new \InvalidArgumentException("Unknown command {$arguments[0]}; stand --help lists them."),
            };
        } catch (\Throwable $error) {
            fwrite(STDERR, 'stand: ' . $error->getMessage() . PHP_EOL);
            return 1;
        }
    }

    private static function serve(): int
    {
        $settings = Settings::load();
        $state = new State($settings->state());
        $telegram = new Telegram($settings->token);
        $say = static fn (string $text) => fwrite(STDERR, $text . PHP_EOL);
        $gateway = new Gateway($settings, $telegram, $state, $say);
        return self::loop(static function (Cancellation $cancellation) use ($gateway, $say): int {
            try {
                $gateway->run($cancellation);
            } catch (CancelledException) {
                $say('Stopped.');
            }
            return 0;
        });
    }

    /**
     * `stand mcp --chat <id>`: the reminders tool for the Bia Stand starts.
     *
     * @param list<string> $arguments
     */
    private static function mcp(array $arguments): int
    {
        $at = array_search('--chat', $arguments, true);
        $chat = $at === false ? '' : (string) ($arguments[$at + 1] ?? '');
        if (preg_match('/^-?\d+$/', $chat) !== 1) {
            throw new \InvalidArgumentException('Usage: stand mcp --chat <chat id> [--thread <thread id>]');
        }
        $threadAt = array_search('--thread', $arguments, true);
        $threadRaw = $threadAt === false ? '' : (string) ($arguments[$threadAt + 1] ?? '');
        $thread = preg_match('/^\d+$/', $threadRaw) === 1 ? (int) $threadRaw : null;
        (new Mcp(new Reminders(Settings::statePath()), (int) $chat, $thread))->serve(STDIN, STDOUT);
        return 0;
    }

    /**
     * Times are the machine's: its zone, which PHP's own setting may not be.
     */
    private static function localTime(): void
    {
        $zone = ltrim((string) getenv('TZ'), ':');
        if ($zone === '' && ($link = @readlink('/etc/localtime')) !== false && preg_match('#zoneinfo/(.+)$#', $link, $match) === 1) {
            $zone = $match[1];
        }
        if ($zone !== '') {
            @date_default_timezone_set($zone); // a zone PHP does not know leaves its own
        }
    }

    private static function init(?string $token): int
    {
        if ($token === null) {
            fwrite(STDOUT, 'Bot token from @BotFather: ');
            $token = trim((string) fgets(STDIN));
        }
        $token = trim($token);
        if (preg_match('/^\d+:[\w-]{30,}$/', $token) !== 1) {
            throw new \InvalidArgumentException('That does not look like a bot token: @BotFather gives one as 123456789:ABC…');
        }
        $name = self::loop(static fn (): string => (string) ((new Telegram($token))->call('getMe')['username'] ?? ''));
        $file = Settings::file();
        Settings::migrate();
        ConfigFile::keepToken($file, $token);
        fwrite(STDOUT, "Kept the token for @{$name} in {$file}.\nRun Stand, then pair your Telegram account with the code it shows.\n");
        return 0;
    }

    /**
     * Keeps Stand running: a systemd user service on Linux, a launchd
     * agent on macOS, started now and with the machine.
     */
    private static function service(): int
    {
        Settings::load(); // a missing token is told now, not in the log
        $log = Service::install();
        fwrite(STDOUT, "Stand runs as a service now, and again whenever it stops.\nIts log: {$log}\n");
        return 0;
    }

    /**
     * Runs work on Crab's event loop until it is done; Ctrl-C or a TERM
     * signal cancels it.
     *
     * @template T
     * @param \Closure(Cancellation): T $work
     * @return T
     */
    private static function loop(\Closure $work): mixed
    {
        $loop = EventLoop::install(new StreamSelectEventLoop());
        $cancellation = new Cancellation();
        $signals = [];
        if (function_exists('pcntl_signal')) {
            foreach ([SIGINT, SIGTERM] as $signal) {
                $signals[] = $loop->onSignal($signal, static function () use ($cancellation): void {
                    if ($cancellation->isCancelled()) {
                        exit(130);
                    }
                    $cancellation->cancel();
                });
            }
        }
        $task = Task::spawn($loop, static fn () => $work($cancellation));
        $task->onComplete(static fn () => $loop->stop());
        try {
            $loop->run();
            return $task->result();
        } finally {
            foreach ($signals as $signal) {
                $loop->cancel($signal);
            }
        }
    }

    private static function print(string $text): int
    {
        fwrite(STDOUT, $text . PHP_EOL);
        return 0;
    }

    private static function help(): string
    {
        return <<<'TEXT'
            stand - Bia on Telegram

            Usage:
              stand setup        Set it all up: the model, the bot, your account, the service
              stand              Run the bot: Telegram in, Bia out
              stand init [token] Keep a bot token from @BotFather in Bia's config
              stand service      Keep it running: systemd on Linux, launchd on macOS
              stand --version

            Its settings are the stand part of ~/.bia/config.php, beside Bia's
            own (the model and its keys). The bot works in ~/stand.
            TEXT;
    }
}
