<?php

declare(strict_types=1);

namespace Stand\Tests;

use Crab\Engine\Async\Async;
use Crab\Engine\Async\Cancellation;
use Crab\Engine\Async\Task;
use Crab\Engine\EventLoop;
use Crab\Engine\EventLoop\StreamSelectEventLoop;

/**
 * Runs a test's work on a fresh event loop, and waits for what it expects.
 */
final class Run
{
    /**
     * @template T
     * @param \Closure(Cancellation): T $work
     * @return T
     */
    public static function loop(\Closure $work): mixed
    {
        $loop = EventLoop::install(new StreamSelectEventLoop());
        $cancellation = new Cancellation();
        $task = Task::spawn($loop, static fn () => $work($cancellation));
        $task->onComplete(static fn () => $loop->stop());
        $guard = $loop->delay(20.0, static fn () => $loop->stop());
        $loop->run();
        $loop->cancel($guard);
        return $task->result();
    }

    /** Waits, up to a few seconds, until the condition holds. */
    public static function until(\Closure $condition, float $seconds = 5.0): void
    {
        $end = microtime(true) + $seconds;
        while (!$condition()) {
            if (microtime(true) > $end) {
                throw new \RuntimeException('Waited in vain.');
            }
            Async::sleep(EventLoop::current(), 0.02);
        }
    }
}
