<?php

declare(strict_types=1);

namespace Stand;

/**
 * Keeps Stand running: a systemd user service on Linux, a launchd agent
 * on macOS, started now, with the machine (or the login), and again
 * whenever it stops.
 */
final class Service
{
    private const LABEL = 'com.crabphp.stand';

    /** Whether this system has a service manager Stand knows. */
    public static function supported(): bool
    {
        return self::systemd() || PHP_OS_FAMILY === 'Darwin';
    }

    /**
     * Writes the service and starts it, in place of one running before.
     *
     * @return string Where its log is read.
     */
    public static function install(): string
    {
        $command = Settings::self();
        $path = self::path();
        $home = (string) getenv('HOME');
        if (self::systemd()) {
            $unit = $home . '/.config/systemd/user/stand.service';
            self::write($unit, implode("\n", [
                '[Unit]',
                'Description=Stand: Bia on Telegram',
                'Wants=network-online.target',
                'After=network-online.target',
                '',
                '[Service]',
                'Type=simple',
                'ExecStart=' . implode(' ', array_map(self::quote(...), $command)),
                'WorkingDirectory=' . self::escape($home),
                'Environment=' . self::quote("PATH={$path}"),
                ...(($bia = getenv('BIA_HOME')) !== false && $bia !== '' ? ['Environment=' . self::quote("BIA_HOME={$bia}")] : []),
                // A file, as on macOS: a user's own journal is not kept everywhere (Ubuntu keeps none).
                'StandardOutput=append:' . self::escape(self::log()),
                'StandardError=append:' . self::escape(self::log()),
                'Restart=always',
                'RestartSec=5',
                // Each Bia is told to stop, and given a moment.
                'TimeoutStopSec=20',
                '',
                '[Install]',
                'WantedBy=default.target',
                '',
            ]));
            self::run(['systemctl', '--user', 'daemon-reload']);
            self::run(['systemctl', '--user', 'enable', 'stand.service']);
            self::run(['systemctl', '--user', 'restart', 'stand.service']);
            return 'tail -f ' . self::log();
        }
        if (PHP_OS_FAMILY === 'Darwin') {
            $log = self::log();
            $plist = $home . '/Library/LaunchAgents/' . self::LABEL . '.plist';
            $environment = ['PATH' => $path];
            if (($bia = getenv('BIA_HOME')) !== false && $bia !== '') {
                $environment['BIA_HOME'] = $bia;
            }
            self::write($plist, self::plist([
                'Label' => self::LABEL,
                'ProgramArguments' => $command,
                'EnvironmentVariables' => $environment,
                'WorkingDirectory' => $home,
                'RunAtLoad' => true,
                'KeepAlive' => true,
                'StandardOutPath' => $log,
                'StandardErrorPath' => $log,
            ]));
            $domain = 'gui/' . posix_getuid();
            self::run(['launchctl', 'bootout', "{$domain}/" . self::LABEL], quiet: true);
            self::run(['launchctl', 'bootstrap', $domain, $plist]);
            return "tail -f {$log}";
        }
        throw new \RuntimeException('Stand service knows systemd (Linux) and launchd (macOS). Elsewhere, keep `stand` running yourself.');
    }

    /**
     * Whether systemd keeps the user's services running while they are
     * logged out, as on a server reached by SSH: asked for when it does
     * not, which most systems allow a user for themselves. Null where there
     * is no such thing (macOS: an agent runs while the user is logged in).
     */
    public static function linger(): ?bool
    {
        if (!self::systemd()) {
            return null;
        }
        $user = (string) (posix_getpwuid(posix_geteuid())['name'] ?? getenv('USER'));
        if (trim((string) shell_exec('loginctl show-user ' . escapeshellarg($user) . ' -p Linger --value 2>/dev/null')) === 'yes') {
            return true;
        }
        self::run(['loginctl', 'enable-linger', $user], quiet: true);
        return trim((string) shell_exec('loginctl show-user ' . escapeshellarg($user) . ' -p Linger --value 2>/dev/null')) === 'yes';
    }

    /** Stops the service, as while setup reads the bot's messages itself; null when there is none. */
    public static function stop(): ?bool
    {
        if (self::systemd() && is_file((string) getenv('HOME') . '/.config/systemd/user/stand.service')) {
            return self::run(['systemctl', '--user', 'stop', 'stand.service'], quiet: true);
        }
        if (PHP_OS_FAMILY === 'Darwin' && is_file((string) getenv('HOME') . '/Library/LaunchAgents/' . self::LABEL . '.plist')) {
            return self::run(['launchctl', 'bootout', 'gui/' . posix_getuid() . '/' . self::LABEL], quiet: true);
        }
        return null;
    }

    /** Where the service writes what it says: one file, on Linux and macOS. */
    public static function log(): string
    {
        $directory = Settings::home() . '/telegram';
        if (!is_dir($directory)) {
            @mkdir($directory, 0700, true);
        }
        return $directory . '/stand.log';
    }

    private static function systemd(): bool
    {
        return PHP_OS_FAMILY === 'Linux' && is_dir('/run/systemd/system');
    }

    /**
     * The PATH the service runs with: this one, and where Stand and Bia are,
     * so a service started without a login shell finds them.
     */
    private static function path(): string
    {
        $dirs = explode(':', (string) getenv('PATH'));
        array_unshift($dirs, dirname(Settings::self()[0]), (string) getenv('HOME') . '/.local/bin');
        return implode(':', array_values(array_unique(array_filter($dirs, static fn (string $dir): bool => $dir !== ''))));
    }

    private static function write(string $file, string $contents): void
    {
        $directory = dirname($file);
        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new \RuntimeException("Cannot create {$directory}.");
        }
        if (file_put_contents($file, $contents) === false) {
            throw new \RuntimeException("Cannot write {$file}.");
        }
    }

    /**
     * @param list<string> $command
     */
    private static function run(array $command, bool $quiet = false): bool
    {
        $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => $quiet ? ['file', '/dev/null', 'w'] : STDOUT, 2 => $quiet ? ['file', '/dev/null', 'w'] : STDERR], $pipes);
        if (!is_resource($process)) {
            throw new \RuntimeException('Could not run ' . implode(' ', $command) . '.');
        }
        $status = proc_close($process);
        if ($status !== 0 && !$quiet) {
            throw new \RuntimeException(implode(' ', $command) . " failed ({$status}).");
        }
        return $status === 0;
    }

    private static function quote(string $argument): string
    {
        $escaped = str_replace('%', '%%', $argument);
        return preg_match('/^[\w\/.:@+-]+$/', $escaped) === 1 ? $escaped : '"' . addcslashes($escaped, '"\\') . '"';
    }

    private static function escape(string $value): string
    {
        return str_replace('%', '%%', $value);
    }

    /**
     * @param array<string, mixed> $values
     */
    private static function plist(array $values): string
    {
        $xml = static function (mixed $value) use (&$xml): string {
            return match (true) {
                is_bool($value) => $value ? '<true/>' : '<false/>',
                is_array($value) && array_is_list($value) => '<array>' . implode('', array_map(static fn ($item): string => $xml($item), $value)) . '</array>',
                is_array($value) => '<dict>' . implode('', array_map(static fn ($key, $item): string => '<key>' . htmlspecialchars((string) $key) . '</key>' . $xml($item), array_keys($value), $value)) . '</dict>',
                default => '<string>' . htmlspecialchars((string) $value) . '</string>',
            };
        };
        return "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<!DOCTYPE plist PUBLIC \"-//Apple//DTD PLIST 1.0//EN\" \"http://www.apple.com/DTDs/PropertyList-1.0.dtd\">\n<plist version=\"1.0\">"
            . $xml($values) . "</plist>\n";
    }
}
