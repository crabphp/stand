<?php

declare(strict_types=1);

namespace Stand;

use Crab\Engine\Async\Async;
use Crab\Engine\Async\Cancellation;
use Crab\Engine\EventLoop;
use Crab\HttpClient\Client;

/**
 * The Bot API, a method a call, on Crab's HTTP client: nothing waits while
 * a call does. The token is never in a message this class throws.
 */
final class Telegram
{
    private readonly Client $http;

    public function __construct(private readonly string $token, ?Client $http = null)
    {
        // Long polling holds a request up to 50 seconds.
        $this->http = $http ?? new Client(timeout: 70.0);
    }

    /**
     * @param array<string, mixed> $parameters
     * @throws TelegramError When Telegram refuses the call.
     */
    public function call(string $method, array $parameters = [], ?Cancellation $cancellation = null): mixed
    {
        try {
            $response = $this->http->request(
                'POST',
                "https://api.telegram.org/bot{$this->token}/{$method}",
                json: $parameters === [] ? new \stdClass() : $parameters,
                cancellation: $cancellation,
            );
        } catch (\Crab\Engine\Async\CancelledException $cancelled) {
            throw $cancelled;
        } catch (\Throwable $error) {
            throw new TelegramError($this->hide($error->getMessage()), 0);
        }
        try {
            $body = $response->json();
        } catch (\Throwable) {
            $body = null;
        }
        if (!is_array($body) || ($body['ok'] ?? false) !== true) {
            throw new TelegramError(
                $this->hide((string) (is_array($body) ? ($body['description'] ?? '') : '') ?: "HTTP {$response->getStatusCode()}"),
                (int) (is_array($body) ? ($body['error_code'] ?? $response->getStatusCode()) : $response->getStatusCode()),
                (float) (is_array($body) ? ($body['parameters']['retry_after'] ?? 0) : 0),
            );
        }
        return $body['result'] ?? null;
    }

    /**
     * A call that must arrive, as a reply: when Telegram asks to wait (429)
     * or cannot be reached, it is tried again, a few times.
     *
     * @param array<string, mixed> $parameters
     */
    public function deliver(string $method, array $parameters, ?Cancellation $cancellation = null): mixed
    {
        for ($try = 1; ; $try++) {
            try {
                return $this->call($method, $parameters, $cancellation);
            } catch (TelegramError $error) {
                $passing = $error->getCode() === 429 || $error->getCode() === 0 || $error->getCode() >= 500;
                if (!$passing || $try === 4) {
                    throw $error;
                }
                Async::sleep(EventLoop::current(), min(30.0, $error->retryAfter > 0 ? $error->retryAfter : $try * 1.5), $cancellation);
            }
        }
    }

    /**
     * Downloads a file the owner sent into a path: Telegram lets a bot have
     * files up to 20 MB.
     */
    public function download(string $fileId, string $path): void
    {
        $file = $this->call('getFile', ['file_id' => $fileId]);
        $remote = is_array($file) ? (string) ($file['file_path'] ?? '') : '';
        if ($remote === '') {
            throw new TelegramError('Telegram gave no file to download.', 400);
        }
        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException("Cannot create {$directory}.");
        }
        try {
            $response = $this->http->timeout(120.0)->request('GET', "https://api.telegram.org/file/bot{$this->token}/{$remote}", sink: $path, maxBytes: 25 << 20);
        } catch (\Throwable $error) {
            @unlink($path);
            throw new TelegramError($this->hide($error->getMessage()), 0);
        }
        if (!$response->ok()) {
            @unlink($path);
            throw new TelegramError("Could not download the file: HTTP {$response->getStatusCode()}", $response->getStatusCode());
        }
    }

    private function hide(string $message): string
    {
        return str_replace($this->token, 'bot…', $message);
    }
}
