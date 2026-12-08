<?php

declare(strict_types=1);

namespace Stand;

/**
 * Telegram refused a call: its description, code, and the seconds to wait
 * when it asked for that (429).
 */
final class TelegramError extends \RuntimeException
{
    public function __construct(string $description, int $code, public readonly float $retryAfter = 0.0)
    {
        parent::__construct($description, $code);
    }
}
