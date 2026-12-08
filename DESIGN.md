# Stand — design

Bia on Telegram. The user talks to Bia itself: the same config, models,
memory and sessions as Bia in the terminal. Stand is a thin gateway: it
carries messages between Telegram and Bia and does nothing else. One small
PHP program, no plugin marketplace, no web UI. Each person runs their own
bot.

## What the user sees

A Telegram contact that talks, does things and remembers.

- Just chat. The reply streams in as it is written; "Thinking…" shows while
  Bia works. Keep writing meanwhile: nothing waits on Bia.
- A long text Telegram cuts into several messages is one request, and a
  message sent while Bia works reaches it at once, as in the terminal.
- A photo goes to Bia as an image; a file is saved in the workspace's
  `inbox/<day>/`, and Bia is told where. A reply to a message carries the
  message it replies to (or the part quoted). Voice notes, stickers and the
  like get "I can read text, photos and files for now".
- When Bia asks a question with choices, they are buttons.
- `/new` starts fresh, `/stop` stops what Bia does, `/format` switches
  between classic and rich messages, `/status` tells the model, session,
  workspace, Bia's process and the last error, `/reminders` lists the
  reminders with buttons to pause, resume or cancel each, `/model` picks the
  model and its thinking effort (from `bia models --json`), the chat's
  choice over `telegram.model`. Nothing else to learn.

## The one change in Bia: a headless conversation

Running `bia --json "<message>"` once per message is not quite Bia: that path
loads no plugins, names no sessions, cannot ask the user anything,
cannot be steered, and starts the MCP servers again for every message.

So Bia gets `bia --stdio`: the same conversation as the terminal, plugins,
skills, MCP, memory, compaction, naming, steering, without the screen.
JSON lines in, the existing JSON events out.

```
in:   {"type":"message","text":"..."}      a turn, or steering if one runs
      {"type":"cancel"}                     stop the running turn
      {"type":"answer","text":"..."}        reply to a question
out:  session, text_delta, tool_call, tool_result, notice, usage, result
      {"type":"question","text":"...","choices":[...]}
      {"type":"error","message":"..."}
```

Closing stdin ends it. It is useful beyond Telegram: editors and any future
gateway drive Bia the same way.

Bia also gets a session lease: one process runs a session at a time. With
Telegram and the terminal on the same sessions, two runs at once would
interleave their entries and break tool calls from their results; the
second is told the session is in use.

## Stand

```
Telegram ⇄ stand (PHP 8.4, one process on Crab's event loop)
             ├─ Poller    long-polls getUpdates: no webhook, no public URL
             ├─ Guard     only the owner, only private chat
             ├─ Runner    one `bia --stdio` per chat, started in the workspace
             ├─ Renderer  Bia's events → Telegram
             └─ Store     update offset, chat → session id, turn in progress
```

A message comes in: Guard checks it is the owner; Runner starts
`bia --stdio --resume <id>` if none runs for the chat (no `--resume` the first
time; the id comes from the `session` event) and writes the message; the
messages of one batch of updates go as one. While a turn runs, new messages
are written straight away and Bia takes them as steering.

Renderer, classic (the default) streaming the old way: Telegram's drafts
stream more smoothly, but a client moves the owner's last message to the top
of the screen to make room for one, at every message.

| Bia | Telegram |
|---|---|
| turn starts, tool calls | `sendChatAction` typing, again every 4 seconds while there is no text |
| `text_delta` | the first words `sendMessage`, then `editMessageText` at most once a second, in classic HTML |
| `completed` | the message edited to the step's whole text; past 4096 characters, the rest as more messages |
| `question` | a message with an inline button per choice; the pressed one goes back as `answer` |
| `error` | a short plain message |

Classic HTML keeps bold, italic, code, links and quotes; a heading is bold,
a list item comes after a bullet, a table is a code block. With `format`
`rich` (or `/format`), replies stream into drafts (`sendRichMessageDraft`)
and are sent with `sendRichMessage`, its Markdown as Bia wrote it. Neither
has a Stop button (`can_stop`): Telegram puts it in the send button's place;
`/stop` sends `cancel`.

The `bia --stdio` process stays while the chat is active and is closed after
ten idle minutes, which frees the session and the MCP servers. Kept warm, a
message pays no PHP start, no MCP start and no new connection to the model.

## Reminders and routines

Stand keeps them: it is the process that is always up, and the one the
owner manages them through. Bia stays the agent.

- **Kept** in Stand's `state.sqlite`, by chat: the task, its time, how it
  repeats, and whether it
  is paused. A repeat is hourly, daily, weekdays, weekly or monthly at the
  time of day, or an interval of its own, "every 15 minutes" (a minute at
  least), hours, days or weeks.
- **Made** by Bia's model, through a tool Stand gives it: `stand mcp
  --chat <id>`, a small MCP server with one tool, `reminders` (add, list,
  cancel, pause, resume). Stand starts each chat's Bia with
  `--mcp-config`, so the tool is there for that run alone, not in Bia's
  own config or in a terminal.
- **Run** by Stand's scheduler, at the next one's time and every half
  minute: when one is due and Bia is not busy in its chat, Stand writes it
  to Bia as a message ("[Reminder #3 the user set: … They are not writing
  now: what you reply is sent to them.]"), and Bia's reply goes out like
  any other. A routine then moves to its next time, past any it missed.
- **Managed** in the chat: in words, through the tool, or with
  `/reminders`, the list with Pause, Resume and Cancel buttons.

## On disk

```
~/.bia/                Bia's folder: settings and state, never worked in
  config.php           Bia's settings, the model, its providers and keys;
                       and under stand, Stand's: telegram (token, owner,
                       format), workspace, model, effort, idle, bia
  bia.sqlite           Bia's sessions: Telegram chats among them
  telegram/
    state.sqlite       owner, pairing code, update offset; by chat: session,
                       turn in progress; the reminders
    mcp-<chat>.json    the reminders tool, for that chat's Bia (--mcp-config)
    stand.log         what the service says
~/stand/              the workspace: where Bia works for the bot
  AGENTS.md            Telegram manners: short replies, plain words
  inbox/<day>/         files and photos sent to the bot
```

One memory, one session list with the terminal. A Telegram chat continues
at the desk with `bia resume <id>`. Bia reads nothing of the `stand`
part: Stand's settings sit in Bia's file, and nothing more.

## Setup and running

The `stand` part of `~/.bia/config.php` takes `telegram.token`, and optionally
`telegram.owner`, `telegram.format`, `workspace` (`~/stand`), `model`,
`effort`, `bia`, the command that runs Bia (`bia`), and `idle`, the seconds
a quiet chat keeps its Bia (600).

- Bia is set up first (`bia doctor` passes); Stand has no model settings.
- `stand setup` (or `stand init <token>`) keeps the bot token in the
  `stand` part of `~/.bia/config.php`, written the first time with each
  setting shown.
- `stand` runs in the foreground. `stand service` writes and starts a
  systemd user unit that keeps it running on Linux (with
  `loginctl enable-linger`, so it runs logged out); a launchd agent on macOS.
- After a restart, polling resumes from the saved offset. A turn cut off by
  the restart is reported in the chat ("I was restarted mid-reply; send it
  again"); Bia's tool journal keeps the session itself safe.

## Safety

Bia runs tools with full permission, so the bot is a shell on the machine.

- Owner only, private chat only; edits to sent messages are ignored.
- Token and config readable only by the user.
- Bia starts in the workspace, not in the owner's code.

## Build order

1. Bia: session lease, `bia --stdio` (images too), `telegram.token` as a secret, with tests.
2. Stand, on top of it.

## Not in v1

Voice notes (the owner's phone transcribes better), Bia sending files back,
group chats, more than one owner, other messengers.

## Open questions

- Bia's built-in guidance talks about "the user's project". The workspace
  `AGENTS.md` may be enough to make it a general assistant, or Bia needs a
  softer default.
