# Changelog

## 0.3.2 (2026-12-10)

- Groups and supergroups: add the bot to a group and run `/approve`
  (owner-only) to add its chat ID to the allowlist. Defaults to owner
  only and replying on `@mention`, reply to the bot, or `/command`.
  Use `/approve all` or `/approve mention` to switch trigger mode,
  `/approve everyone` or `/approve owner` to control who can talk to
  Bia, and `/unapprove` to remove the group. Static `telegram.groups`
  allowlist is also supported in `config.php`.
- Automatic supergroup migration (`migrate_to_chat_id`): carries the
  group's approval, Bia session, model/effort/format settings and
  reminders to the new supergroup ID.
- Forum Topics (`message_thread_id`): each topic gets its own isolated
  Bia process, session, `/new`, `/model`, `/format`, `/status`, inline
  buttons, MCP tools and reminders, with replies routed back into the
  same topic.

## 0.3.1 (2026-12-09)

Fixes from a code review:

- Fixed a `Conversation::close()` / `say()` race where a queued close
  event could reset a newly started turn, cleared stale `$wake`
  closures after timer wakeups, capped the stdout line buffer, and
  aligned `Gateway::close()`'s shutdown wait with `bia`'s 5s stop
  timeout.
- `Html::format()` protects link URLs from inline formatting regexes
  (fixing URLs containing `_` or `*`), `Html` and `Markdown` match
  exact opening code-fence lengths, `Markdown::split()` closes and
  reopens fenced code blocks across chunks, and `Reply::fail()` /
  `note()` split messages over 4,096 characters.
- Authenticated `stopped_message_generation` updates against the owner,
  allowed clicking `Default` effort in `/model`, capped stored picker
  state and inbox filenames, respected `retry_after` on `getUpdates`
  429s, and caught `bia` spawn failures so they cannot kill the
  reminder scheduler.
- `Reminders::resume()` preserves monthly day-of-month across short
  months and enables SQLite WAL + `0600` permissions; `Mcp::serve()`
  catches exceptions as JSON-RPC `-32603`; `Setup` backs off on
  Telegram errors and expands `~` in `bia` paths; `Service` quotes and
  `%`-escapes systemd unit values; `ConfigFile` tracks `{}` brace
  depth.

## 0.3.0 (2026-12-08)

biabot is now Stand: the repo is crabphp/stand, the command `stand`, its
settings the `stand` part of `~/.bia/config.php`, its workspace `~/stand`,
its service `stand.service` (`com.crabphp.stand` on macOS) and its log
`~/.bia/telegram/stand.log`. To move an install of biabot: stop and remove
its service, rename the `biabot` key to `stand` and `~/biabot` to `~/stand`,
then run `stand setup`.

## 0.2.1 (2026-12-05)

Fixes from a review:

- A reminder is done once Bia did it. One Bia failed (its session busy,
  its model down) is tried again a minute later, three times, without
  moving a routine's own time; it was marked done before Bia started.
- A monthly reminder keeps its day: the 31st after a short month's 28th.
- An older `/model` picker picks from the list it shows, not the newest.
- The first words of a reply show at once; the rest are paced as before.
- The last edit of a reply waits out Telegram's limits, and is sent anew
  if it still fails, rather than leaving the preview.
- A plugin's notes reach the chat, and its command no longer leaves the
  chat working (with Bia 0.1.13).
- Buttons work only in the owner's own private chat.
- Moving 0.1's settings keeps a Bia command given as a list.
- Needs Bia 0.1.13, which install.sh now fetches.

## 0.2.0 (2026-12-05)

- biabot's settings are the `biabot` part of Bia's config, the Telegram
  ones under `biabot.telegram`, written the first time with each setting
  shown. What 0.1 kept under `telegram` is read, and moved by the next
  `biabot setup`.
- The bot works in `~/biabot`, a folder of yours, not inside `~/.bia`:
  what you send it lands in its `inbox`.
- The service writes its log to `~/.bia/telegram/biabot.log` on Linux
  too, as on macOS: Ubuntu keeps no journal of a user's own services.
- Setup does not show the bot's token as it is pasted.
- `install.sh` with no terminal to ask on (a script, ssh without -t) ends
  saying to run `biabot setup`, rather than failing.

## 0.1.1 (2026-12-05)

- The binary finds itself: its service and the reminders tool Bia starts
  ran an empty command, as PHP names no binary inside one. Run
  `biabot setup` again to write the service anew.
- Setup keeps the service running after you log out of a server
  (`loginctl enable-linger`).

## 0.1.0 (2026-12-05)

The first release: Bia on Telegram.

- One command installs it, Bia with it, and sets it all up:
  `curl -fsSL https://raw.githubusercontent.com/crabphp/biabot/main/install.sh | sh`.
  `biabot setup` asks for the AI model (`bia setup`), the bot's token from
  @BotFather, and your Telegram account, paired by a link or a QR code,
  then runs it as a service: systemd on Linux, launchd on macOS.
- Chat with Bia: replies stream in, as a message edited as Bia writes;
  write more while it works, and it takes it in. Photos go to Bia as
  images, files into its workspace; a reply carries the message it answers.
- Reminders and routines, once or again and again, kept by biabot and
  handed to Bia when due; `/reminders` pauses, resumes or cancels them.
- `/new`, `/stop`, `/model` (the model and how hard it thinks), `/format`
  (classic or rich messages), `/status`.
