<?php

declare(strict_types=1);

namespace Stand\Tests;

use Stand\Telegram;
use Crab\Engine\Async\Async;
use Crab\Engine\EventLoop;
use Crab\HttpClient\FakeClient;
use Psr\Http\Message\RequestInterface;

/**
 * Telegram for tests: each call kept, as [method, parameters], and
 * answered as Telegram would; updates handed out once each, in batches.
 */
final class FakeTelegram
{
    /** @var list<array{string, array<string, mixed>, ?int}> Each call: its method, parameters, and the message it made. */
    public array $calls = [];
    /** @var list<list<array<string, mixed>>> Batches of updates still to give. */
    public array $batches = [];
    private int $messages = 100;
    private int $updates = 1;

    public function telegram(): Telegram
    {
        $http = new FakeClient([
            'GET https://api.telegram.org/file/*' => "\x89PNG\r\n\x1a\n" . str_repeat("\0", 32),
            'POST https://api.telegram.org/*' => function (RequestInterface $request): mixed {
                $method = basename($request->getUri()->getPath());
                $parameters = json_decode((string) $request->getBody(), true) ?: [];
                if ($method === 'getUpdates') {
                    $batch = array_shift($this->batches);
                    if ($batch === null) {
                        Async::sleep(EventLoop::current(), 0.05);
                        return ['ok' => true, 'result' => []];
                    }
                    return ['ok' => true, 'result' => array_map(fn (array $update): array => ['update_id' => $this->updates++, ...$update], $batch)];
                }
                $id = in_array($method, ['sendMessage', 'sendRichMessage'], true) ? $this->messages++ : null;
                $this->calls[] = [$method, $parameters, $id];
                return match ($method) {
                    'getMe' => ['ok' => true, 'result' => ['id' => 1, 'username' => 'test_bot']],
                    'getFile' => ['ok' => true, 'result' => ['file_id' => $parameters['file_id'], 'file_path' => 'photos/file_1.jpg']],
                    'sendMessage', 'sendRichMessage' => ['ok' => true, 'result' => ['message_id' => $id]],
                    default => ['ok' => true, 'result' => true],
                };
            },
        ]);
        return new Telegram('123:token', $http);
    }

    /**
     * @return list<array<string, mixed>> The parameters of each call to a method.
     */
    public function sent(string $method): array
    {
        return array_values(array_map(static fn (array $call): array => $call[1], array_filter($this->calls, static fn (array $call): bool => $call[0] === $method)));
    }

    /**
     * The words the chat shows, in order: each message, rich or plain, as
     * its last edit left it.
     *
     * @return list<string>
     */
    public function said(): array
    {
        $said = [];
        foreach ($this->calls as [$method, $parameters, $id]) {
            if ($method === 'sendRichMessage') {
                $said[$id] = $parameters['rich_message']['markdown'];
            } elseif ($method === 'sendMessage') {
                $said[$id] = $parameters['text'];
            } elseif ($method === 'editMessageText' && isset($said[$parameters['message_id']])) {
                $said[$parameters['message_id']] = $parameters['text'];
            }
        }
        return array_values($said);
    }

    /**
     * @return array<string, mixed>
     */
    public static function message(int $from, string $text, int $chat = 0): array
    {
        return ['message' => ['message_id' => 1, 'chat' => ['id' => $chat ?: $from, 'type' => 'private'], 'from' => ['id' => $from, 'first_name' => 'Ada'], 'text' => $text]];
    }
}
