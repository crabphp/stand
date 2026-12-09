<?php

declare(strict_types=1);

namespace Stand\Tests;

use Stand\Reminders;
use PHPUnit\Framework\TestCase;

final class RemindersTest extends TestCase
{
    public function testARoutineKeepsItsTimeOfDayAndSkipsWhatItMissed(): void
    {
        $friday = (new \DateTimeImmutable('2026-12-04 07:00'))->getTimestamp();
        self::assertSame('2026-12-07 07:00', date('Y-m-d H:i', (int) Reminders::after($friday, 'weekdays', $friday)));
        self::assertSame('2026-12-10 07:00', date('Y-m-d H:i', (int) Reminders::after($friday, 'daily', $friday + 5 * 86400)), 'Days missed are not caught up.');
        $january = (new \DateTimeImmutable('2027-01-31 09:00'))->getTimestamp();
        self::assertSame('2027-02-28 09:00', date('Y-m-d H:i', (int) Reminders::after($january, 'monthly', $january)));
        self::assertNull(Reminders::after($january, 'none', $january));
    }

    public function testAMonthlyOneKeepsItsDayPastTheShortMonths(): void
    {
        $reminders = new Reminders(sys_get_temp_dir() . '/stand-reminders-' . bin2hex(random_bytes(4)) . '.sqlite');
        $january = (new \DateTimeImmutable('2027-01-31 09:00'))->getTimestamp();
        $id = $reminders->add(5, 'Pay rent.', $january, 'monthly');
        $reminders->ran($id, $january);
        self::assertSame('2027-02-28 09:00', date('Y-m-d H:i', $reminders->list(5)[0]['at']));
        $reminders->ran($id, $reminders->list(5)[0]['at']);
        self::assertSame('2027-03-31 09:00', date('Y-m-d H:i', $reminders->list(5)[0]['at']), 'Back to the 31st, not the 28th again.');
    }

    public function testResumingAMonthlyReminderKeepsItsOriginalDay(): void
    {
        $path = sys_get_temp_dir() . '/stand-reminders-' . bin2hex(random_bytes(4)) . '.sqlite';
        $reminders = new Reminders($path);
        $january = (new \DateTimeImmutable('2020-01-31 09:00'))->getTimestamp();
        $id = $reminders->add(5, 'Pay rent.', $january, 'monthly');
        $reminders->ran($id, $january);
        self::assertSame('2020-02-29 09:00', date('Y-m-d H:i', $reminders->list(5)[0]['at']));
        self::assertTrue($reminders->pause(5, $id));
        self::assertTrue($reminders->resume(5, $id));
        $resumed = $reminders->list(5)[0]['at'];
        self::assertSame(
            min(31, (int) date('t', $resumed)),
            (int) date('j', $resumed),
            'Resuming preserves the 31st day-of-month rather than locking onto Feb 29.',
        );
    }

    public function testOneBiaFailedIsTriedAgainWithoutMovingItsTime(): void
    {
        $reminders = new Reminders(sys_get_temp_dir() . '/stand-reminders-' . bin2hex(random_bytes(4)) . '.sqlite');
        $seven = (new \DateTimeImmutable('2026-12-05 07:00'))->getTimestamp();
        $id = $reminders->add(5, 'Weather.', $seven, 'daily');

        self::assertFalse($reminders->failed($id, $seven));
        self::assertSame([], $reminders->due($seven + 30), 'Not again at once.');
        self::assertSame([$id], array_column($reminders->due($seven + 61), 'id'), 'Again a minute later.');
        $reminders->ran($id, $seven + 61);
        self::assertSame('2026-12-06 07:00', date('Y-m-d H:i', $reminders->list(5)[0]['at']), 'Done late, the routine keeps 07:00.');

        self::assertFalse($reminders->failed($id, $seven + 86_400));
        self::assertFalse($reminders->failed($id, $seven + 86_400 + 61));
        self::assertTrue($reminders->failed($id, $seven + 86_400 + 122), 'Given up after three tries…');
        self::assertSame('2026-12-07 07:00', date('Y-m-d H:i', $reminders->list(5)[0]['at']), '…and on to its next time.');
    }

    public function testAnIntervalOfItsOwn(): void
    {
        $noon = (new \DateTimeImmutable('2026-12-05 12:00'))->getTimestamp();
        self::assertSame('every 15 minutes', Reminders::repeat('Every  15 minutes'));
        self::assertSame('every 1 minute', Reminders::repeat('every 1 minutes'));
        self::assertNull(Reminders::repeat('every 0 minutes'));
        self::assertNull(Reminders::repeat('every 10 seconds'));
        self::assertSame('12:01', date('H:i', (int) Reminders::after($noon, 'every 1 minute', $noon)));
        self::assertSame('12:45', date('H:i', (int) Reminders::after($noon, 'every 15 minutes', $noon + 40 * 60)), 'Past the ones it missed, on its own beat.');
        self::assertSame('2026-12-08 12:00', date('Y-m-d H:i', (int) Reminders::after($noon, 'every 3 days', $noon)));
        self::assertSame('2026-12-19 12:00', date('Y-m-d H:i', (int) Reminders::after($noon, 'every 2 weeks', $noon)));
    }

    public function testPausedOnesWaitAndResumeAtTheirNextTime(): void
    {
        $reminders = new Reminders(sys_get_temp_dir() . '/stand-reminders-' . bin2hex(random_bytes(4)) . '.sqlite');
        $daily = $reminders->add(5, 'Weather.', time() - 3 * 86400 - 60, 'daily');
        $once = $reminders->add(5, 'Call mom.', time() - 10);
        $reminders->add(7, 'Another chat.', time() + 600);

        self::assertSame([$daily, $once], array_column($reminders->due(), 'id'));
        self::assertTrue($reminders->pause(5, $daily));
        self::assertFalse($reminders->pause(7, $daily), 'Only in its own chat.');
        self::assertSame([$once], array_column($reminders->due(), 'id'), 'A paused one waits.');

        self::assertTrue($reminders->resume(5, $daily));
        $resumed = $reminders->list(5)[array_search($daily, array_column($reminders->list(5), 'id'), true)];
        self::assertGreaterThan(time(), $resumed['at'], 'Back from its next time to come, not the three it missed.');

        $reminders->ran($once);
        self::assertSame([$daily], array_column($reminders->list(5), 'id'), 'Done once it ran.');
        self::assertTrue($reminders->cancel(5, $daily));
        self::assertSame([], $reminders->list(5));
        self::assertGreaterThan(time(), (int) $reminders->next(), "Chat 7's is next.");
    }

    public function testBiasToolIsAnMcpServer(): void
    {
        $home = sys_get_temp_dir() . '/stand-mcp-' . bin2hex(random_bytes(4));
        mkdir($home . '/telegram', 0700, true);
        $process = proc_open([PHP_BINARY, dirname(__DIR__) . '/bin/stand', 'mcp', '--chat', '5'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, null, [...getenv(), 'BIA_HOME' => $home]);
        $ask = static function (array $request) use ($pipes): ?array {
            fwrite($pipes[0], json_encode(['jsonrpc' => '2.0', ...$request]) . "\n");
            fflush($pipes[0]);
            return isset($request['id']) ? json_decode((string) fgets($pipes[1]), true) : null;
        };
        $call = static fn (array $arguments): array => $ask(['id' => 9, 'method' => 'tools/call', 'params' => ['name' => 'reminders', 'arguments' => $arguments]])['result'];

        $init = $ask(['id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass()]]);
        self::assertSame('stand', $init['result']['serverInfo']['name']);
        $ask(['method' => 'notifications/initialized']);
        self::assertSame('reminders', $ask(['id' => 2, 'method' => 'tools/list'])['result']['tools'][0]['name']);

        $added = $call(['action' => 'add', 'when' => '+1 hour', 'task' => 'Stretch.', 'repeat' => 'daily']);
        self::assertFalse($added['isError']);
        self::assertStringStartsWith('Planned #1: ', $added['content'][0]['text']);
        self::assertStringContainsString('daily · Stretch.', $added['content'][0]['text']);
        self::assertStringContainsString('every 2 minutes · Drink.', $call(['action' => 'add', 'when' => '+2 minutes', 'task' => 'Drink.', 'repeat' => 'every 2 minutes'])['content'][0]['text']);
        self::assertTrue($call(['action' => 'add', 'when' => '+2 minutes', 'task' => 'Too often.', 'repeat' => 'every 5 seconds'])['isError']);
        self::assertFalse($call(['action' => 'cancel', 'id' => 2])['isError']);
        self::assertTrue($call(['action' => 'add', 'when' => 'yesterday 9:00', 'task' => 'Late.'])['isError']);
        self::assertTrue($call(['action' => 'add', 'when' => 'whenever', 'task' => 'Unclear.'])['isError']);
        self::assertFalse($call(['action' => 'pause', 'id' => 1])['isError']);
        self::assertStringContainsString('paused · Stretch.', $call(['action' => 'list'])['content'][0]['text']);
        self::assertFalse($call(['action' => 'cancel', 'id' => 1])['isError']);
        self::assertStringContainsString('Nothing is planned.', $call(['action' => 'list'])['content'][0]['text']);
        self::assertSame(-32601, $ask(['id' => 3, 'method' => 'nope'])['error']['code']);
        fclose($pipes[0]);
        self::assertSame(0, proc_close($process));
    }
}
