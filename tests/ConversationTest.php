<?php

declare(strict_types=1);

namespace Stand\Tests;

use Stand\Conversation;
use Stand\Settings;
use Stand\State;
use PHPUnit\Framework\TestCase;

final class ConversationTest extends TestCase
{
    private string $home;

    protected function setUp(): void
    {
        $this->home = sys_get_temp_dir() . '/stand-' . bin2hex(random_bytes(4));
        mkdir($this->home . '/workspace', 0700, true);
    }

    public function testAMessageIsStreamedThenSentAndItsSessionKept(): void
    {
        $fake = new FakeTelegram();
        $state = new State($this->home . '/state.sqlite');
        Run::loop(function () use ($fake, $state): void {
            $conversation = new Conversation(42, $fake->telegram(), $state, $this->settings());
            $conversation->say('hello');
            Run::until(static fn (): bool => $fake->said() !== []);
            $conversation->close();
        });

        self::assertSame(['Echo: hello'], $fake->said());
        $first = $fake->calls[0];
        self::assertSame(['sendChatAction', ['chat_id' => 42, 'action' => 'typing']], [$first[0], $first[1]], '"typing…" shows at once.');
        self::assertSame([], $fake->sent('sendMessageDraft'), 'No drafts: Telegram would move the owner\'s message to the top for each.');
        self::assertStringStartsWith('session-', (string) $state->session(42));
    }

    public function testEachStepOfWorkIsItsOwnMessageAndPricesStayPrices(): void
    {
        $fake = new FakeTelegram();
        Run::loop(function () use ($fake): void {
            $conversation = new Conversation(42, $fake->telegram(), new State($this->home . '/state.sqlite'), $this->settings());
            $conversation->say('tools');
            Run::until(static fn (): bool => count($fake->said()) === 2);
            $conversation->close();
        });

        self::assertSame(['Looking', 'Found it, it costs $5'], $fake->said());
        self::assertSame(['HTML'], array_values(array_unique(array_column($fake->sent('sendMessage'), 'parse_mode'))));
    }

    public function testAClassicReplyIsOneMessageEditedAsBiaWrites(): void
    {
        $fake = new FakeTelegram();
        Run::loop(function () use ($fake): void {
            $conversation = new Conversation(42, $fake->telegram(), new State($this->home . '/state.sqlite'), $this->settings());
            $conversation->say('slow');
            Run::until(static fn (): bool => $fake->sent('editMessageText') !== [], 8.0);
            Run::until(static fn (): bool => str_ends_with($fake->said()[0] ?? '', 'world'), 8.0);
            $conversation->close();
        });

        self::assertCount(1, $fake->sent('sendMessage'), 'Sent once, with the first words.');
        self::assertSame('Echo: slow hello', $fake->sent('sendMessage')[0]['text']);
        self::assertSame(['Echo: slow hello world'], $fake->said(), 'Then edited to the whole reply.');
    }

    public function testRichMessagesWhenTheConfigAsksForThem(): void
    {
        $fake = new FakeTelegram();
        Run::loop(function () use ($fake): void {
            $settings = new Settings('123:token', $this->home, $this->home . '/workspace', [PHP_BINARY, __DIR__ . '/Fixtures/bia.php'], rich: true);
            $conversation = new Conversation(42, $fake->telegram(), new State($this->home . '/state.sqlite'), $settings);
            $conversation->say('tools');
            Run::until(static fn (): bool => count($fake->said()) === 2);
            $conversation->close();
        });

        self::assertSame(['Looking', 'Found it, it costs \\$5'], $fake->said(), 'A price is not math.');
    }

    public function testAQuestionIsButtonsAndThePickedOneAnswersIt(): void
    {
        $fake = new FakeTelegram();
        Run::loop(function () use ($fake): void {
            $conversation = new Conversation(42, $fake->telegram(), new State($this->home . '/state.sqlite'), $this->settings());
            $conversation->say('ask');
            Run::until(static fn (): bool => $fake->sent('sendMessage') !== []);
            self::assertSame('Coffee', $conversation->choose(1, 1));
            Run::until(static fn (): bool => count($fake->said()) === 2);
            $conversation->close();
        });

        $question = $fake->sent('sendMessage')[0];
        self::assertSame('Tea or coffee?', $question['text']);
        self::assertSame('q:1:1', $question['reply_markup']['inline_keyboard'][1][0]['callback_data']);
        self::assertSame("Tea or coffee?\n\n→ Coffee", $fake->sent('editMessageText')[0]['text']);
        self::assertSame(["Tea or coffee?\n\n→ Coffee", 'You chose Coffee'], $fake->said());
    }

    public function testTheNextBiaResumesTheChatsSessionInTheWorkspace(): void
    {
        $fake = new FakeTelegram();
        $state = new State($this->home . '/state.sqlite');
        $state->keepSession(42, 'abc123');
        Run::loop(function () use ($fake, $state): void {
            $conversation = new Conversation(42, $fake->telegram(), $state, $this->settings());
            $conversation->say('again');
            Run::until(static fn (): bool => count($fake->said()) === 1);
            $conversation->say('cwd');
            Run::until(static fn (): bool => count($fake->said()) === 2);
            $conversation->close();
        });

        self::assertSame(['Echo: again (resumed abc123)', $this->home . '/workspace'], $fake->said());
    }

    public function testBiaGetsTheRemindersToolForItsChat(): void
    {
        $fake = new FakeTelegram();
        Run::loop(function () use ($fake): void {
            $conversation = new Conversation(42, $fake->telegram(), new State($this->home . '/state.sqlite'), $this->settings());
            $conversation->say('args');
            Run::until(static fn (): bool => $fake->said() !== []);
            $conversation->close();
        });

        self::assertSame(json_encode([...array_slice(Settings::self(), 1), 'mcp', '--chat', '42']), $fake->said()[0]);
    }

    private function settings(): Settings
    {
        return new Settings('123:token', $this->home, $this->home . '/workspace', [PHP_BINARY, __DIR__ . '/Fixtures/bia.php']);
    }
}
