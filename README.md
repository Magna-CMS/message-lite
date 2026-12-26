# Message Lite

**[Website](https://magna.jrstudios.dev) · [Documentation](https://magna.jrstudios.dev/docs)**

Message Lite is a [Magna CMS](https://github.com/Magna-CMS/Magna) plugin that
provides plain text conversations between people, for any Magna plugin that needs
them.

Standalone: no `requires` in the manifest, and no dependency on any other
plugin. It ships no admin screens or front end of its own (attachments are only
counted in the media library's storage figures) — it is a building block: a PHP
service API for host plugins, plus a JSON API for your front end.

## The one idea

**Message Lite does not know what a conversation is about.** A thread carries an
opaque `context_type` / `context_id`, so one host points it at a service request
and the next points it at an order, a ticket, or nothing at all — without either
of them teaching this schema what those words mean.

Everything else follows from that:

- **Who may read or write is the host's decision.** Message Lite's own rule is
  participation — you are in the thread or you are not. A host with richer rules
  binds `DecidesParticipation`.
- **There is no endpoint that opens a conversation.** Threads are opened by the
  host in response to something happening. An endpoint taking two user ids and
  returning a thread would be a way for anybody to write to anybody.

## What it does

| | |
|---|---|
| Threads | opened by the host, optionally about a context, optionally with a subject |
| Participants | many per thread, each with the host's own word for their role |
| Messages | plain text, with replies, edits and withdrawal |
| Read state | `last_read_at` per participant, one query for the unread badge and one for the per-thread breakdown |
| Thread lists | `previewsFor()` — the last message in each of a page of threads, in one query |
| Attachments | files on a message, on a private disk with no public URL, streamed by an authorised endpoint |
| Muting | silence a thread without leaving it |
| Delivery | polling, cursor-based |

| Blocks | one person refusing another; enforced both ways on writing |
| Reports | flag a message for an overseer |
| Real time | optional broadcast of message, read-cursor and typing events |
| Push | FCM (or any `PushChannel`) to participants' registered devices, queued |
| Offline email | one notice per conversation per ~6 h, for people no push can reach |

Not included, deliberately: reactions, starring, pinning, disappearing
messages. This is the *lite* one.

## Requirements

- [Magna CMS](https://github.com/Magna-CMS/Magna) 1.x (the manifest declares `^1.0`)
- PHP 8.3+
- `magna-cms/plugin-sdk` ^1.0 (installed with Magna CMS)

## Installation

From the root of your Magna CMS installation:

```bash
composer require magna-cms/message-lite
php artisan magna:plugin:enable magna-cms/message-lite
```

You can also enable it from the admin panel's **Plugins** screen instead of the
second command. Enabling runs the plugin's migrations, which create the
`message_lite_conversations`, `message_lite_participants`,
`message_lite_messages` and `message_lite_attachments` tables.

Attachment limits (disk, size cap, files per message, allowed types) come from
the plugin's [`config/message-lite.php`](config/message-lite.php); a
`config/message-lite.php` in your Magna app overrides them.

## Using it from a host plugin

Require it in your manifest:

```json
{ "requires": { "magna-cms/message-lite": "^1.0" } }
```

Open a thread when something happens — never on request:

```php
use Magna\MessageLite\Services\ConversationService;

$conversation = app(ConversationService::class)->open(
    $serviceRequest,                    // the context, in your own terms
    [$clientUserId => 'client', $providerUserId => 'provider'],
    'Rewiring the community library',
);
```

For a thread with a context, opening is idempotent on the context *and* the exact
set of people, so a second
offer on the same requirement continues the same conversation. Two different
providers answering the same requirement get two threads — folding them together
would put a client's reply to one in front of the other.

### Richer rules

Bind your own participation rules in your plugin's `register()`:

```php
$this->app->bind(DecidesParticipation::class, YourRules::class);
```

`mayRead` and `mayWrite` are asked separately because they genuinely come apart:
an overseer reads without writing, and a finished thread is readable by everyone
in it and writable by nobody.

Nothing is bound by default beyond `ParticipationOnly`, which is the strict
answer rather than the convenient one — a permissive default would make "we
forgot to configure it" and "we meant everyone to read this" look identical from
the outside.

## API

Served at `/api/v1/message-lite`, authenticated with a Magna API key sent as a
bearer token (`Authorization: Bearer …`). The routes require a
**management**-scope key; a delivery key is refused. Each request acts as the
user who owns the key.

```
GET    /conversations[?context_type=&context_id=]      your threads
GET    /conversations/unread                           the badge count
GET    /conversations/{id}                             one thread's state
POST   /conversations/{id}/read                        mark read
POST   /conversations/{id}/muted                       mute or unmute
GET    /conversations/{id}/messages?after={messageId}  poll
POST   /conversations/{id}/messages                    say something
                                                       (multipart: attachments[];
                                                       throttled to 30/min)
GET    /conversations/{id}/messages/{m}/attachments/{a}  the bytes
PATCH  /conversations/{id}/messages/{message}          edit your own
DELETE /conversations/{id}/messages/{message}          withdraw your own
```

Reads are cursor-based: `after` asks "what has happened since I last looked",
which is one indexed query, where "page one again" is the whole thread every few
seconds.

### Team chat: channels, threads, mentions, presence

All additive; existing clients see only new fields.

**Channels and directs** are conversations with `kind`, `name` and `topic`
(all nullable, the host's own words). A host opens them in PHP, never over HTTP:

```php
$svc = app(ConversationService::class);
$svc->openChannel($context, 'gst-desk', [$userId => 'member'], 'GST filings'); // idempotent on (context, name)
$svc->openDirect($userA, $userB, $context);   // one direct per pair, either order
$svc->addParticipant($conversation, $userId); $svc->removeParticipant($conversation, $userId);
```

`GET /conversations` and `GET /conversations/{id}` now include `kind`, `name`,
`topic`; the list adds `unread` and `unread_mentions` per thread.
`PATCH /conversations/{id}` `{name?, topic?}` renames (write access needed) and
broadcasts `.conversation.updated` `{conversation: {id, kind, name, topic}}`.

**Threads.** `POST .../messages` accepts `thread_root_id`. Threads are flat:
replying to a reply joins the same root; a root from another conversation is
ignored. Messages now carry `thread_root_id`, `reply_count`, `last_reply_at`.
`GET .../messages` returns top-level messages only; `?thread={rootId}` returns
one thread's replies; `?include_replies=1` returns everything flat. Replies
still arrive as `.message.created` with `thread_root_id` set. (`reply_to_id`
remains the quote-reply, unrelated to threads.)

**Mentions.** `POST .../messages` accepts `mentions: [userId, ...]`. Only other
members of the conversation are kept. Messages carry `mentions` (user ids), so
`.message.created` tells every client who was mentioned. A mentioned person is
pushed (and emailed) even if they muted the conversation.

**Idempotent post.** `POST .../messages` accepts `client_id` (max 64 chars).
Repeating it for the same sender and conversation returns the original message
with 200 instead of creating a duplicate; the first post is 201.

**Presence.** `POST /presence` is a heartbeat (`{ttl_seconds}`); send one every
~45 s while the app is open. `GET /conversations/{id}/presence` returns
`{online: [userId, ...]}` for that conversation's members, readers only. Held in
the cache for `message-lite.presence.ttl_seconds` (90); there is no history and
no broadcast, so clients poll it.

### Context filter and CORS

`GET /conversations?context_type=...&context_id=...` narrows the list to threads
about one thing, so a client can resolve "the conversation for this record"
without paging. Both parameters or neither (422 otherwise). It stays
participant-scoped: only threads the caller is in, whatever the context.

Browser clients on another origin need `message-lite.cors_origins` (array of
exact origins such as `https://portal.example.com`; default empty = no change).
For a listed origin the plugin's routes, `/broadcasting/auth` included, answer
preflight with 204 and send `Access-Control-Allow-Origin` echoing that origin
(never `*`), `Allow-Credentials: true`, `Vary: Origin`, and allow the
`Authorization`, `Content-Type`, `Accept`, `X-Requested-With` and `X-Socket-ID`
headers. Other origins get no CORS headers. Only this plugin's routes are
touched.

### Blocks, reports

```
GET    /blocks                       your block list
POST   /blocks                       {user_id}          -> 201 (idempotent)
DELETE /blocks/{userId}                                  -> 200 (idempotent)
POST   /conversations/{id}/messages/{m}/report  {reason?}  -> 202
GET    /reports                      moderation queue; needs message-lite.threads.oversee
```

A block is stored one way and enforced both ways: **neither person can write in
any conversation that contains the other** (their `mayWrite` is false and the
API answers 403). Reading history, unread counts and the thread list are
untouched, and no push or email goes between the pair. Blocks narrow whatever
the host's `DecidesParticipation` says: they can take writing away, never
grant it. Reporting needs only the right to read the thread; you cannot report
your own message. The first report on a message sticks.

### Real time (Reverb / Echo)

Set `message-lite.broadcast` to `true` and have a broadcaster configured.
Channel: **`message-lite.conversation.{conversationId}`**, private, authorised
by the same `mayRead` as the API. Point Echo's `authEndpoint` at
`/api/v1/message-lite/broadcasting/auth` and send the bearer token as a header.
Listen with a leading dot (names are custom):

| Echo event | Payload |
|---|---|
| `.message.created` | `{message: {id, conversation_id, body, sender_id, sender_name, reply_to_id, sent_at, edited_at, attachments[]}}`, the same shape as the API |
| `.message.edited` | `{message: {...}}` |
| `.message.withdrawn` | `{conversation_id, message_id}` |
| `.read.advanced` | `{conversation_id, user_id, last_read_at}` |
| `.typing` | `{conversation_id, user_id, user_name}` |

```js
Echo.private(`message-lite.conversation.${id}`)
    .listen('.message.created', (e) => add(e.message))
    .listen('.typing', (e) => showTyping(e.user_name));
```

Typing: `POST /conversations/{id}/typing` (needs write access). Answers `202
{broadcast: bool}`; `false` means throttled (default 3 s per person per
conversation, `message-lite.typing.throttle_seconds`) or broadcasting is off.
Nothing is stored. `.read.advanced` fires whenever a read cursor moves,
including through polling.

A host that posts through `MessageService::post()` calls
`MessageService::publish($message)` afterwards to give the message the same
broadcast, push and email treatment as one sent through the API.

### Push

```
POST   /device-tokens   {token, platform: android|ios|web}  -> 201 (upsert on token)
DELETE /device-tokens   {token}                              -> 200 (own tokens only)
```

Enable with `message-lite.push.enabled`. On each new message a queued job sends
to every **other** participant's live tokens, skipping muted participants,
blocked pairs, and anyone the host's rules say may not read the thread.

`Magna\MessageLite\Contracts\PushChannel`:

```php
public function send(string $deviceToken, array $payload): PushOutcome;
// $payload = ['conversation_id', 'message_id', 'sender_name', 'body' (trimmed to push.body_limit)]
// PushOutcome::Delivered | Failed | InvalidToken
```

Default binding is `FcmPushChannel` (FCM HTTP v1; the app deep-links on the
`conversation_id` data key). Its credentials live in `MessageLitePushSettings`
(`service_account_path`, a `#[Secret]` setting pointing at the service-account
JSON on the server; the file is deployed by the operator, never committed).
Bind your own `PushChannel` for APNs or a gateway.

A token that fails `push.stale_after_failures` times in a row (default 5) is
retired, as is one the push service calls invalid, immediately; a successful
send resets the count and re-registering revives it.

**Silent data pushes.** For wake-up pings (a sync nudge) with no visible
notification, call `Push\DataPushService::sendToUsers($userIds, $data,
$collapseKey = null, $ttlSeconds = null): int` (returns devices accepted). `$data`
is a flat map delivered as strings; `$collapseKey` lets a newer message replace
an undelivered older one; `$ttlSeconds` bounds how long an offline device is
held. FCM sends it high priority (Android) and as a background wake-up (iOS). It
uses the same token source and retires gone tokens exactly like message pushes.
The transport contract is `Contracts\SendsDataMessages::sendData()`, implemented
by `FcmPushChannel` and bound by default; message pushes are unchanged.

**Feeding tokens from another plugin.** Bind `Contracts\DeviceTokenSource`
(`tokensFor(list<string> $userIds)` returns `user id => list<token>`, and
`recordOutcome($token, $outcome)`) to read the registrations a host already
keeps; the CRM does this so one device registration serves both. The default is
this plugin's own registry.

### Offline email

`message-lite.email.enabled`. At most one notice per conversation per person per
`email.window_hours` (6), to participants with no live device token and no read
activity in the last `email.active_minutes` (15). The email names the sender
and subject but never quotes the message. `email.action_url` may hold
`{conversation}`. Queued.

## Kinds, metadata and system messages (1.4)

Messages carry an optional host-defined `kind` and JSON `metadata` (8 KB max), and
`MessageService::postSystem()` posts with no sender. `updateMetadata()` changes a
message's metadata and re-broadcasts it, so a card's state updates live. See
`docs/06-message-lite-developer-integration.md` for the presented shape and rules.

## Decisions worth knowing about

- **Withdrawal is a soft delete.** The thread reads around the gap rather than
  closing over it, so replies keep their place and their authors keep their
  words. A cascade would delete somebody else's message because of a decision
  they had no part in.
- **An edit is stamped.** A message that can be rewritten with no trace is one
  nobody can rely on having read.
- **A reply pointing at another thread is dropped, not refused.** The message
  still sends; quoting something its readers cannot see would be worse than
  quoting nothing.
- **The unread cursor is tie-broken on the id.** Two messages can share a
  second, and ordering on the timestamp alone would drop one of them for ever.
- **A thread list costs three queries, not three per row.** `unreadPerThread()`
  and `previewsFor()` both take a page of ids and answer for all of them at
  once — a thread list is the screen most likely to grow an N+1, because the
  per-row version is the one that reads naturally. `previewsFor()` picks the
  latest message with `MAX(id)` rather than `MAX(sent_at)`: ids are ULIDs and
  sort in the order they were minted, where a timestamp ties whenever two
  messages share a second and returns two rows for one thread.
- **Only your own words.** Editing or withdrawing somebody else's message is not
  a permission this plugin can grant, because there is no reading of it that is
  not putting words in their mouth.
- **Polling first, sockets optional.** Everything works on the poll; broadcast
  is an accelerator behind `message-lite.broadcast` (off by default) and needs a
  broadcaster the host has set up (Reverb, Pusher). Clients should still poll
  on reconnect: a socket drops events, the cursor does not.
- **An attachment is authorised on its thread, and never has a URL.** Whether
  you may see a file is entirely a question of whether you may read the
  conversation it was sent in — the host's answer, through the same contract.
  So the disk has no public URL and the bytes are streamed by a controller that
  asks again on every read. `Content-Disposition: attachment` is forced: an HTML
  or SVG served inline from this origin is a stored XSS against everybody in the
  thread, which is also why SVG is not on the allowlist.
- **The stored name is generated and the type is sniffed.** A file called
  `../../.env` must not get to decide where anything lands, and renaming a
  script to `.pdf` must not get it past the allowlist. `config/message-lite.php`
  holds the disk, the size cap and the allowed types.
- **Whether attachments are offered is the host's call, not this plugin's.**
  The config here is the *limits*. EMBHAS, for example, has its own operator
  setting, and this plugin never second-guesses it.

## Checks

```bash
# from the CMS root
vendor/bin/pint --test plugins-dev/magna-cms/message-lite
vendor/bin/phpstan analyse -c plugins-dev/magna-cms/message-lite/phpstan.neon.dist
vendor/bin/pest plugins-dev/magna-cms/message-lite/tests
```

The checks run from a Magna CMS checkout with this plugin at
`plugins-dev/magna-cms/message-lite`.

Feature tests cover the things that would be expensive to get wrong: thread
identity, the unread count, the polling cursor including the shared-second case,
participation refusals, a closed thread staying readable, withdrawal leaving
replies intact, cross-thread replies, and the absence of a create-conversation
endpoint.

## License

Message Lite is open-source software released under the MIT License, as declared
in `composer.json` and `magna.json`.
