<?php

declare(strict_types=1);

namespace Stand\Tests;

use Stand\Gateway;
use Stand\Settings;
use Stand\State;
use Crab\Engine\Async\Cancellation;
use PHPUnit\Framework\TestCase;

final class GatewayTest extends TestCase
{
    private string $home;

    protected function setUp(): void
    {
        $this->home = sys_get_temp_dir() . '/stand-' . bin2hex(random_bytes(4));
        mkdir($this->home, 0700, true);
    }

    public function testThePairingCodeMakesItsSenderTheOwnerAndNoOneElseGetsThrough(): void
    {
        $fake = new FakeTelegram();
        $state = new State($this->home . '/state.sqlite');
        $state->set('pairing', 'abcdefghjk');
        $fake->batches = [
            [FakeTelegram::message(7, 'hello?')],                   // a stranger, before pairing
            [FakeTelegram::message(5, '/start abcdefghjk')],        // the owner, with the code
            [FakeTelegram::message(7, '/start abcdefghjk')],        // too late: the code is used
            [FakeTelegram::message(7, 'let me in')],
            [FakeTelegram::message(5, 'first'), FakeTelegram::message(5, 'second')],
        ];
        $said = [];
        Run::loop(function (Cancellation $cancellation) use ($fake, $state, &$said): void {
            $gateway = new Gateway($this->settings(), $fake->telegram(), $state, static function (string $text) use (&$said): void {
                $said[] = $text;
            });
            \Crab\Engine\Async\Task::spawn(\Crab\Engine\EventLoop::current(), static function () use ($fake, $cancellation): void {
                Run::until(static fn (): bool => count($fake->said()) === 2);
                $cancellation->cancel();
            });
            try {
                $gateway->run($cancellation);
            } catch (\Crab\Engine\Async\CancelledException) {
            }
        });

        self::assertSame(5, $state->owner());
        self::assertNull($state->get('pairing'));
        self::assertSame(["Hi Ada, I'm Bia. Just write to me.", "Echo: first\n\nsecond"], $fake->said(), 'Two messages in one batch are one to Bia; strangers get nothing.');
        self::assertSame(['5'], array_values(array_unique(array_map(static fn (array $sent): string => (string) $sent['chat_id'], $fake->sent('sendMessage')))));
        self::assertStringContainsString('Paired with Ada (5)', implode("\n", $said));
        self::assertFileExists($this->home . '/workspace/AGENTS.md', 'The workspace is made, with its Telegram manners.');
    }

    public function testNewStartsAFreshSession(): void
    {
        $fake = new FakeTelegram();
        $state = new State($this->home . '/state.sqlite');
        $state->set('owner', '5');
        $state->keepSession(5, 'old-session');
        $fake->batches = [[FakeTelegram::message(5, '/new')], [FakeTelegram::message(5, 'hi')]];
        Run::loop(function (Cancellation $cancellation) use ($fake, $state): void {
            $gateway = new Gateway($this->settings(), $fake->telegram(), $state, static function (): void {});
            \Crab\Engine\Async\Task::spawn(\Crab\Engine\EventLoop::current(), static function () use ($fake, $cancellation): void {
                Run::until(static fn (): bool => count($fake->said()) === 2);
                $cancellation->cancel();
            });
            try {
                $gateway->run($cancellation);
            } catch (\Crab\Engine\Async\CancelledException) {
            }
        });

        self::assertSame(['Started a new conversation.', 'Echo: hi'], $fake->said(), 'Not resumed: a new session.');
        self::assertNotSame('old-session', $state->session(5));
    }

    public function testFormatSwitchesTheChatsRepliesAndKeepsTheChoice(): void
    {
        $fake = new FakeTelegram();
        $state = new State($this->home . '/state.sqlite');
        $state->set('owner', '5');
        $fake->batches = [[FakeTelegram::message(5, '/format')], [FakeTelegram::message(5, 'hi')]];
        Run::loop(function (Cancellation $cancellation) use ($fake, $state): void {
            $gateway = new Gateway($this->settings(), $fake->telegram(), $state, static function (): void {});
            \Crab\Engine\Async\Task::spawn(\Crab\Engine\EventLoop::current(), static function () use ($fake, $cancellation): void {
                Run::until(static fn (): bool => count($fake->said()) === 2);
                $cancellation->cancel();
            });
            try {
                $gateway->run($cancellation);
            } catch (\Crab\Engine\Async\CancelledException) {
            }
        });

        self::assertStringStartsWith('Replies are rich messages now', $fake->said()[0]);
        self::assertSame('Echo: hi', $fake->sent('sendRichMessage')[0]['rich_message']['markdown']);
        self::assertSame('rich', $state->get('format:5'));
    }

    public function testStatusSaysWhereTheChatStands(): void
    {
        $fake = new FakeTelegram();
        $state = new State($this->home . '/state.sqlite');
        $state->set('owner', '5');
        $fake->batches = [[FakeTelegram::message(5, '/status')], [FakeTelegram::message(5, 'hi')]];
        Run::loop(function (Cancellation $cancellation) use ($fake, $state): void {
            $gateway = new Gateway($this->settings(), $fake->telegram(), $state, static function (): void {});
            \Crab\Engine\Async\Task::spawn(\Crab\Engine\EventLoop::current(), static function () use ($fake, $cancellation): void {
                Run::until(static fn (): bool => count($fake->said()) === 2);
                $fake->batches[] = [FakeTelegram::message(5, '/status')];
                Run::until(static fn (): bool => count($fake->said()) === 3);
                $cancellation->cancel();
            });
            try {
                $gateway->run($cancellation);
            } catch (\Crab\Engine\Async\CancelledException) {
            }
        });

        [$before, , $after] = $fake->said();
        self::assertStringContainsString('Session: new', $before);
        self::assertStringContainsString('Bia: not running', $before);
        self::assertStringContainsString('Replies: classic', $before);
        self::assertStringContainsString('Model: fake/model', $after);
        self::assertStringContainsString('Bia: idle, ready (pid ', $after);
        self::assertMatchesRegularExpression('/Session: session-\d+/', $after);
        self::assertStringContainsString('Workspace: ', $after);
        self::assertMatchesRegularExpression('/At your desk: bia resume session-\d+/', $after);
    }

    public function testPhotosFilesAndRepliesReachBia(): void
    {
        $fake = new FakeTelegram();
        $state = new State($this->home . '/state.sqlite');
        $state->set('owner', '5');
        $photo = FakeTelegram::message(5, '');
        unset($photo['message']['text']);
        $photo['message']['caption'] = 'what is this?';
        $photo['message']['photo'] = [['file_id' => 'small', 'file_size' => 100], ['file_id' => 'large', 'file_size' => 900]];
        $photo['message']['reply_to_message'] = ['message_id' => 9, 'from' => ['id' => 1, 'is_bot' => true], 'text' => "Tea or coffee?\nPick one."];
        $document = FakeTelegram::message(5, '');
        unset($document['message']['text']);
        $document['message']['document'] = ['file_id' => 'doc', 'file_name' => '../report final.pdf', 'mime_type' => 'application/pdf', 'file_size' => 2000];
        $voice = FakeTelegram::message(5, '');
        unset($voice['message']['text']);
        $voice['message']['voice'] = ['file_id' => 'v', 'duration' => 3];
        $fake->batches = [[$photo], [$voice], [$document]];
        Run::loop(function (Cancellation $cancellation) use ($fake, $state): void {
            $gateway = new Gateway($this->settings(), $fake->telegram(), $state, static function (): void {});
            \Crab\Engine\Async\Task::spawn(\Crab\Engine\EventLoop::current(), static function () use ($fake, $cancellation): void {
                Run::until(static fn (): bool => count($fake->said()) === 3);
                $cancellation->cancel();
            });
            try {
                $gateway->run($cancellation);
            } catch (\Crab\Engine\Async\CancelledException) {
            }
        });

        $day = date('Y-m-d');
        $said = $fake->said();
        sort($said); // the notice comes at once; Bia's answers when it has them
        [$first, $third, $second] = $said;
        self::assertSame(
            "Echo: Replying to your message:\n<blockquote>Tea or coffee?\nPick one.</blockquote>\n\nwhat is this?\n\n[Photo saved at inbox/{$day}/photo.jpg] [images: photo.jpg]",
            $first,
            'The quote, the caption, the photo as an image, and where it was kept.',
        );
        self::assertSame('large', $fake->sent('getFile')[0]['file_id'], 'The largest size of a photo.');
        self::assertFileExists($this->home . "/workspace/inbox/{$day}/photo.jpg");
        self::assertSame('I can read text, photos and files for now.', $second);
        self::assertSame("Echo: [File saved at inbox/{$day}/report final.pdf]", $third, 'A file is kept under its own name, inside the inbox.');
    }

    public function testADueReminderGoesToBiaAndRemindersHaveButtons(): void
    {
        $fake = new FakeTelegram();
        $state = new State($this->home . '/telegram/state.sqlite');
        $state->set('owner', '5');
        $reminders = new \Stand\Reminders($this->home . '/telegram/state.sqlite');
        $due = $reminders->add(5, 'Remind the user to call mom.', time() - 1);
        $routine = $reminders->add(5, 'Tell the user the weather.', time() + 3600, 'daily');
        $fake->batches = [[], [], [FakeTelegram::message(5, '/reminders')]];
        Run::loop(function (Cancellation $cancellation) use ($fake, $state, $routine): void {
            $gateway = new Gateway($this->settings(), $fake->telegram(), $state, static function (): void {});
            \Crab\Engine\Async\Task::spawn(\Crab\Engine\EventLoop::current(), static function () use ($fake, $cancellation, $routine): void {
                Run::until(static fn (): bool => count($fake->said()) === 2);
                $list = array_values(array_filter($fake->calls, static fn (array $call): bool => $call[0] === 'sendMessage' && str_starts_with($call[1]['text'], 'Your reminders')))[0][2];
                $fake->batches[] = [['callback_query' => ['id' => 'cb', 'from' => ['id' => 5], 'data' => "r:p:{$routine}", 'message' => ['message_id' => $list, 'chat' => ['id' => 5, 'type' => 'private']]]]];
                Run::until(static fn (): bool => $fake->sent('answerCallbackQuery') !== []);
                $cancellation->cancel();
            });
            try {
                $gateway->run($cancellation);
            } catch (\Crab\Engine\Async\CancelledException) {
            }
        });

        $said = $fake->said();
        sort($said);
        [$echo, $list] = $said;
        self::assertStringStartsWith("Echo: [Reminder #{$due} the user set: ", $echo);
        self::assertStringEndsWith('Remind the user to call mom.', $echo, 'Handed to Bia, whose answer was sent.');
        self::assertStringContainsString("#{$routine} ", $list);
        $sent = array_values(array_filter($fake->sent('sendMessage'), static fn (array $message): bool => str_starts_with($message['text'], 'Your reminders')))[0];
        self::assertSame(["Pause #{$routine}", "Cancel #{$routine}"], array_column(end($sent['reply_markup']['inline_keyboard']), 'text'));
        self::assertSame("Paused #{$routine}", $fake->sent('answerCallbackQuery')[0]['text']);
        self::assertTrue($reminders->list(5)[0]['paused']);
        self::assertSame([$routine], array_column($reminders->list(5), 'id'), 'The one that ran is done.');
        self::assertStringContainsString('⏸', $fake->sent('editMessageText')[0]['text'], 'The list shown again, paused.');
    }

    public function testModelAndThinkingArePickedWithButtons(): void
    {
        $fake = new FakeTelegram();
        $state = new State($this->home . '/state.sqlite');
        $state->set('owner', '5');
        $fake->batches = [[FakeTelegram::message(5, '/model')]];
        Run::loop(function (Cancellation $cancellation) use ($fake, $state): void {
            $gateway = new Gateway($this->settings(), $fake->telegram(), $state, static function (): void {});
            \Crab\Engine\Async\Task::spawn(\Crab\Engine\EventLoop::current(), static function () use ($fake, $cancellation): void {
                Run::until(static fn (): bool => $fake->sent('sendMessage') !== []);
                $picker = $fake->calls[array_key_last(array_filter($fake->calls, static fn (array $call): bool => $call[0] === 'sendMessage'))][2];
                $press = static fn (string $data): array => ['callback_query' => ['id' => $data, 'from' => ['id' => 5], 'data' => $data, 'message' => ['message_id' => $picker, 'chat' => ['id' => 5, 'type' => 'private']]]];
                $fake->batches[] = [$press('mv:0'), $press('ms:1'), $press('me:low')];
                Run::until(static fn (): bool => count($fake->sent('answerCallbackQuery')) === 3);
                $fake->batches[] = [FakeTelegram::message(5, 'model')];
                Run::until(static fn (): bool => count($fake->said()) === 2);
                $fake->batches[] = [FakeTelegram::message(5, '/model three')];
                Run::until(static fn (): bool => count($fake->said()) === 3);
                $cancellation->cancel();
            });
            try {
                $gateway->run($cancellation);
            } catch (\Crab\Engine\Async\CancelledException) {
            }
        });

        $picker = $fake->sent('sendMessage')[0];
        self::assertStringStartsWith("Model: fake/one\nThinking: default (high)", $picker['text']);
        self::assertSame([['✓ fake · 2 models'], ['other · 1 model'], ['✓ Default (high)', 'low', 'high']], array_map(static fn (array $row): array => array_column($row, 'text'), $picker['reply_markup']['inline_keyboard']), 'The providers first.');
        $opened = $fake->sent('editMessageText')[0];
        self::assertSame([['✓ one'], ['two'], ['⬅ Providers']], array_map(static fn (array $row): array => array_column($row, 'text'), array_slice($opened['reply_markup']['inline_keyboard'], 0, 3)), "A provider's models, a row each, without its name.");
        self::assertSame(['fake', 'Model: fake/two', 'Thinking: low'], array_column($fake->sent('answerCallbackQuery'), 'text'));
        self::assertSame('fake/two low', $fake->said()[1], 'Bia started with them, the conversation the same.');
        $found = array_values(array_filter($fake->sent('sendMessage'), static fn (array $message): bool => str_starts_with($message['text'], 'Model: fake/two')));
        self::assertSame(['three · other'], array_column($found[0]['reply_markup']['inline_keyboard'][0], 'text'), 'Words find the models whose names hold them, each saying its provider.');
    }

    public function testAReminderBiaFailedStaysToBeTriedAgain(): void
    {
        $fake = new FakeTelegram();
        $state = new State($this->home . '/telegram/state.sqlite');
        $state->set('owner', '5');
        $reminders = new \Stand\Reminders($this->home . '/telegram/state.sqlite');
        $id = $reminders->add(5, 'FAILME', time() - 1);
        Run::loop(function (Cancellation $cancellation) use ($fake, $state): void {
            $gateway = new Gateway($this->settings(), $fake->telegram(), $state, static function (): void {});
            \Crab\Engine\Async\Task::spawn(\Crab\Engine\EventLoop::current(), static function () use ($fake, $cancellation): void {
                Run::until(static fn (): bool => $fake->said() !== []);
                \Crab\Engine\Async\Async::sleep(\Crab\Engine\EventLoop::current(), 0.3);
                $cancellation->cancel();
            });
            try {
                $gateway->run($cancellation);
            } catch (\Crab\Engine\Async\CancelledException) {
            }
        });

        self::assertStringContainsString('503', $fake->said()[0]);
        self::assertSame([$id], array_column($reminders->list(5), 'id'), 'Not lost: Bia failed it.');
        self::assertSame([], $reminders->due(), 'And not hammered: tried again a minute later.');
        self::assertSame([$id], array_column($reminders->due(time() + 61), 'id'));
    }

    public function testAnOlderPickerPicksFromWhatItShows(): void
    {
        $fake = new FakeTelegram();
        $state = new State($this->home . '/state.sqlite');
        $state->set('owner', '5');
        $fake->batches = [[FakeTelegram::message(5, '/model fake')], [FakeTelegram::message(5, '/model three')]];
        Run::loop(function (Cancellation $cancellation) use ($fake, $state): void {
            $gateway = new Gateway($this->settings(), $fake->telegram(), $state, static function (): void {});
            \Crab\Engine\Async\Task::spawn(\Crab\Engine\EventLoop::current(), static function () use ($fake, $cancellation): void {
                Run::until(static fn (): bool => count($fake->sent('sendMessage')) === 2);
                $first = array_values(array_filter($fake->calls, static fn (array $call): bool => $call[0] === 'sendMessage'))[0][2];
                $fake->batches[] = [['callback_query' => ['id' => 'old', 'from' => ['id' => 5], 'data' => 'ms:1', 'message' => ['message_id' => $first, 'chat' => ['id' => 5, 'type' => 'private']]]]];
                Run::until(static fn (): bool => $fake->sent('answerCallbackQuery') !== []);
                $cancellation->cancel();
            });
            try {
                $gateway->run($cancellation);
            } catch (\Crab\Engine\Async\CancelledException) {
            }
        });

        self::assertSame('Model: fake/two', $fake->sent('answerCallbackQuery')[0]['text'], "The second of the first picker's list, not of the newer one's.");
        self::assertSame('fake/two', $state->get('model:5'));
    }

    public function testAPluginsNoteIsShownAndTheChatIsFreeAfter(): void
    {
        $fake = new FakeTelegram();
        $state = new State($this->home . '/state.sqlite');
        $state->set('owner', '5');
        $fake->batches = [[FakeTelegram::message(5, '/standup')], [], [FakeTelegram::message(5, 'hi')]];
        Run::loop(function (Cancellation $cancellation) use ($fake, $state): void {
            $gateway = new Gateway($this->settings(), $fake->telegram(), $state, static function (): void {});
            \Crab\Engine\Async\Task::spawn(\Crab\Engine\EventLoop::current(), static function () use ($fake, $cancellation): void {
                Run::until(static fn (): bool => count($fake->said()) === 2);
                $cancellation->cancel();
            });
            try {
                $gateway->run($cancellation);
            } catch (\Crab\Engine\Async\CancelledException) {
            }
        });

        self::assertSame(['Nothing new today', 'Echo: hi'], $fake->said());
    }

    private function settings(): Settings
    {
        return new Settings('123:token', $this->home, $this->home . '/workspace', [PHP_BINARY, __DIR__ . '/Fixtures/bia.php']);
    }
}
