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

    public function testOwnerApprovesGroupAndControlsTriggerAndMembers(): void
    {
        $fake = new FakeTelegram();
        $state = new State($this->home . '/telegram/state.sqlite');
        $state->set('owner', '5');
        $groupMsg = static fn (int $chat, int $from, string $text, string $type = 'group', string $name = 'Alice'): array => [
            'message' => [
                'message_id' => random_int(1, 9999),
                'chat' => ['id' => $chat, 'type' => $type],
                'from' => ['id' => $from, 'first_name' => $name],
                'text' => $text,
            ],
        ];

        $fake->batches = [
            // Unapproved group and non-owner /approve are ignored.
            [$groupMsg(-100, 9, '/approve', 'group', 'Bob'), $groupMsg(-100, 5, '@test_bot before', 'group', 'Owner')],
            // Owner approves with defaults (owner only, @mention).
            [$groupMsg(-100, 5, '/approve', 'group', 'Owner')],
            // Unmentioned owner message and non-owner mention are ignored; owner @mention is answered.
            [$groupMsg(-100, 5, 'plain ignored', 'group', 'Owner'), $groupMsg(-100, 9, '@test_bot bob ignored', 'group', 'Bob'), $groupMsg(-100, 5, '@test_bot hello', 'group', 'Owner')],
        ];

        Run::loop(function (Cancellation $cancellation) use ($fake, $state, $groupMsg): void {
            $gateway = new Gateway($this->settings(), $fake->telegram(), $state, static function (): void {});
            \Crab\Engine\Async\Task::spawn(\Crab\Engine\EventLoop::current(), static function () use ($fake, $cancellation, $groupMsg): void {
                Run::until(static fn (): bool => in_array('Echo: [Owner]: hello', $fake->said(), true));
                // Owner opens to all messages & everyone, and non-owner sends a plain message.
                $fake->batches[] = [$groupMsg(-100, 5, '/approve all everyone', 'group', 'Owner')];
                $fake->batches[] = [$groupMsg(-100, 9, 'hey all', 'group', 'Bob')];
                Run::until(static fn (): bool => in_array('Echo: [Bob]: hey all', $fake->said(), true));
                // Group migrates to supergroup -10012345 and inherits approval + session.
                $fake->batches[] = [['message' => ['message_id' => 999, 'chat' => ['id' => -100, 'type' => 'group'], 'from' => ['id' => 5], 'migrate_to_chat_id' => -10012345]]];
                $fake->batches[] = [$groupMsg(-10012345, 9, 'after migrate', 'supergroup', 'Bob')];
                Run::until(static fn (): bool => array_filter($fake->said(), static fn (string $t): bool => str_contains($t, 'Echo: [Bob]: after migrate')) !== []);
                // Owner unapproves the supergroup.
                $fake->batches[] = [$groupMsg(-10012345, 5, '/unapprove', 'supergroup', 'Owner')];
                Run::until(static fn (): bool => count(array_filter($fake->said(), static fn (string $t): bool => str_contains($t, 'Removed this group'))) === 1);
                $cancellation->cancel();
            });
            try {
                $gateway->run($cancellation);
            } catch (\Crab\Engine\Async\CancelledException) {
            }
        });

        $said = $fake->said();
        self::assertStringContainsString('Approved this group (owner only · @mention or reply)', $said[0]);
        self::assertContains('Echo: [Owner]: hello', $said);
        self::assertContains('Echo: [Bob]: hey all', $said);
        $migrated = array_values(array_filter($said, static fn (string $t): bool => str_contains($t, 'Echo: [Bob]: after migrate')));
        self::assertCount(1, $migrated);
        self::assertStringContainsString('(resumed ', $migrated[0], 'Supergroup migration keeps the Bia session.');
        self::assertNotContains('Echo: [Owner]: plain ignored', $said);
        self::assertNotContains('Echo: [Bob]: bob ignored', $said);
        self::assertNull($state->group(-100));
        self::assertNull($state->group(-10012345));
    }

    public function testForumTopicsHaveIsolatedSessionsRepliesAndReminders(): void
    {
        $fake = new FakeTelegram();
        $state = new State($this->home . '/telegram/state.sqlite');
        $state->set('owner', '5');
        $state->approveGroup(-100999, 'owner', 'all');
        $reminders = new \Stand\Reminders($this->home . '/telegram/state.sqlite');
        $reminders->add(-100999, 'Topic 10 ping', time() + 3600, 'none', 10);

        $topicMsg = static fn (int $thread, string $text): array => [
            'message' => [
                'message_id' => random_int(1, 9999),
                'chat' => ['id' => -100999, 'type' => 'supergroup'],
                'from' => ['id' => 5, 'first_name' => 'Owner'],
                'is_topic_message' => true,
                'message_thread_id' => $thread,
                'text' => $text,
            ],
        ];

        $fake->batches = [
            [$topicMsg(10, 'from ten'), $topicMsg(20, 'from twenty')],
        ];

        Run::loop(function (Cancellation $cancellation) use ($fake, $state, $topicMsg): void {
            $gateway = new Gateway($this->settings(), $fake->telegram(), $state, static function (): void {});
            \Crab\Engine\Async\Task::spawn(\Crab\Engine\EventLoop::current(), static function () use ($fake, $cancellation, $topicMsg): void {
                Run::until(static fn (): bool => in_array('Echo: [Owner]: from ten', $fake->said(), true) && in_array('Echo: [Owner]: from twenty', $fake->said(), true));
                $fake->batches[] = [$topicMsg(10, '/reminders'), $topicMsg(20, '/reminders'), $topicMsg(10, '/new')];
                Run::until(static fn (): bool => in_array('Started a new conversation.', $fake->said(), true));
                $cancellation->cancel();
            });
            try {
                $gateway->run($cancellation);
            } catch (\Crab\Engine\Async\CancelledException) {
            }
        });

        $sent = $fake->sent('sendMessage');
        $forTopic = static fn (int $thread): array => array_values(array_map(
            static fn (array $m): string => (string) $m['text'],
            array_filter($sent, static fn (array $m): bool => ($m['message_thread_id'] ?? null) === $thread),
        ));

        self::assertContains('Echo: [Owner]: from ten', $forTopic(10));
        self::assertContains('Echo: [Owner]: from twenty', $forTopic(20));
        self::assertStringContainsString('Topic 10 ping', implode("\n", $forTopic(10)));
        self::assertStringContainsString('No reminders.', implode("\n", $forTopic(20)));
        self::assertNull($state->session(-100999, 10), '/new in topic 10 cleared only topic 10.');
        self::assertNotNull($state->session(-100999, 20), 'Topic 20 kept its own session.');
    }

    private function settings(): Settings
    {
        return new Settings('123:token', $this->home, $this->home . '/workspace', [PHP_BINARY, __DIR__ . '/Fixtures/bia.php']);
    }
}
