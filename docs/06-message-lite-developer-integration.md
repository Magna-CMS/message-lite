# Integrating Message Lite into your plugin

This page is for developers writing a plugin (the "host") that uses Message
Lite for conversations. The host decides when a thread exists, who is in it and
who may read or write it. Message Lite stores the conversation and serves it
through the [API](/docs/message-lite-api-reference).

All classes are in the `Magna\MessageLite` namespace.

## Declare the dependency

In your plugin's `magna.json`:

```json
{
    "requires": {
        "magna-cms/message-lite": "^1.0"
    }
}
```

Magna then boots Message Lite before your plugin and refuses to disable it while
your plugin is enabled.

## Open a thread

Open a thread in response to something that happens in your plugin — never
because a client asked for one. Resolve `ConversationService` from the
container (it is registered as a singleton) or inject it.

```php
use Magna\MessageLite\Services\ConversationService;

public function __construct(private readonly ConversationService $conversations) {}

public function onOrderPlaced(Order $order): void
{
    $conversation = $this->conversations->open(
        $order,                                  // context: any Eloquent model, or null
        [
            $order->customer_id => 'customer',  // user id => role (role may be null)
            $order->vendor_id => 'vendor',
        ],
        'Order '.$order->number,                 // subject, optional
    );
}
```

`open(?Model $context, array $participants, ?string $subject = null): Conversation`

- With a context, `open()` returns the existing thread about that context whose
  participants are **exactly** the given set, if there is one, and otherwise
  creates a new one. A different set of people about the same context gets a
  separate thread.
- Without a context, it always creates a new thread.
- The context is stored as the model's morph class and key. The key column is
  sized for ULIDs (26 characters).
- New threads start with status `open`.

## Managing threads

`ConversationService` methods:

| Method | Purpose |
|---|---|
| `addParticipant(Conversation $conversation, string $userId, ?string $role = null): Participant` | Add a person. If they are already in the thread, their existing record is returned unchanged, read state included. |
| `close(Conversation $conversation): Conversation` | Set status to `closed`. Under the default rules nobody can write to it any more; participants can still read it. |
| `forContext(Model $context): Builder` | Query builder for every thread about one context, whoever is in them. |
| `visibleTo(User $user): Builder` | Query builder for the threads a user participates in, newest activity first. |
| `mayRead(User $user, Conversation $conversation): bool` | Ask the active participation rules. |
| `mayWrite(User $user, Conversation $conversation): bool` | Ask the active participation rules. |
| `unreadCount(User $user): int` | Total unread messages across the user's threads, in one query. |
| `unreadPerThread(User $user, array $conversationIds): array` | Unread count per thread id for a page of threads, in one query. Threads with nothing unread are absent from the result. |
| `markRead(Conversation $conversation, User $user): void` | Set the user's last read time to now. |
| `setMuted(Conversation $conversation, User $user, bool $muted): void` | Mute or unmute for that user. |

| `removeParticipant(Conversation $conversation, string $userId): void` | Take a person out of a thread. History stays; their access goes. |
| `openChannel(?Model $context, string $name, array $participants, ?string $topic = null, string $kind = 'channel'): Conversation` | Find or open a named channel about a context (idempotent on context and name), adding any participants not yet in it. |
| `openDirect(User $first, User $second, ?Model $context = null): Conversation` | Find or open the one direct conversation between two people, in either order. |
| `updateDetails(Conversation $conversation, ?string $name, ?string $topic, bool $setName, bool $setTopic): Conversation` | Rename or retopic and broadcast `conversation.updated`. |
| `unreadMentionsPerThread(User $user, array $conversationIds): array` | Unread @-mentions per thread id, in one query. |

`mayWrite()` also applies blocks: whatever your `DecidesParticipation` answers, a
person blocked by (or blocking) another participant cannot write.

There is no method to reopen a closed thread. To reopen one, set `status` to
`Conversation::STATUS_OPEN` on the model and save it.

## Posting and reading messages from PHP

`MessageService` methods:

| Method | Purpose |
|---|---|
| `post(Conversation $conversation, User $sender, string $body, ?string $replyToId = null, ?string $threadRootId = null, array $mentions = [], ?string $clientId = null, ?string $kind = null, ?array $metadata = null): Message` | Post a message and update the thread's last message time. A reply target or thread root outside this conversation is dropped; mentions of non-members are dropped. Does **not** check the participation rules — check `mayWrite()` first. |
| `publish(Message $message): void` | Announce a finished message: fires the `MessageCreated` event that drives broadcast, push and email. The API calls it after attachments are saved; call it yourself after `post()` for messages you create in PHP. |
| `findByClientId(Conversation $conversation, User $sender, string $clientId): ?Message` | The message already posted under a client key, if any. |
| `latest(Conversation $conversation, int $limit = 50, ?string $thread = null): Collection` | The most recent messages, oldest first. `$thread` null means top-level only; a message id means that thread's replies; `MessageService::ALL_THREADS` means everything. |
| `since(Conversation $conversation, ?string $afterId, int $limit = 50, ?string $thread = null): Collection` | Messages after a given message id, oldest first, with the same `$thread` choice. |
| `previewsFor(array $conversationIds): array` | The latest non-withdrawn message of each thread, keyed by conversation id, in one query. Useful for a thread list. |
| `postSystem(Conversation $conversation, string $body, ?string $kind = null, ?array $metadata = null): Message` | Post with no sender (`sender_user_id` null). Call `publish()` afterwards. |
| `updateMetadata(Message $message, array $metadata, bool $replace = false): Message` | Merge (or replace) the metadata and fire `MessageEdited` so open clients re-render. Does not stamp `edited_at`. |
| `edit(Message $message, string $body): Message` | Change the body and stamp `edited_at`. |
| `withdraw(Message $message): void` | Soft-delete the message. |

Limits passed to `latest()` and `since()` are clamped between 1 and 200.

### Message kinds, metadata and system messages

A message may carry a host-defined `kind` (`[a-z0-9_]{1,32}`; absent is
presented as `text`) and `metadata` (any JSON object, at most 8 KB). Message
Lite stores and relays both and never interprets them, so a host can build
interactive cards (an invite with Accept/Decline) and keep their state live:

```php
$card = $messages->postSystem($conversation, 'Invitation sent', 'invite', ['state' => 'pending']);
$messages->publish($card);
// later, when the invite is answered:
$messages->updateMetadata($card, ['state' => 'accepted']);
```

`postSystem()` has no sender. In the API such a message shows `sender_id: null`,
`sender_name` from `message-lite.system_sender_name` (default `System`),
`is_system: true` and `mine: false`; unread counts include it, push and offline
email treat it like any other message (mute, blocks and participation still
apply), and the user-facing edit and withdraw endpoints refuse it with 403 � only
host code can change it. Push data carries `kind` alongside `type: message`.

Presented shape of a message with kind and metadata:

```json
{ "id": "...", "conversation_id": "...", "body": "Invitation sent",
  "sender_id": null, "sender_name": "System", "is_system": true, "mine": false,
  "kind": "invite", "metadata": { "state": "pending" },
  "reply_to_id": null, "thread_root_id": null, "reply_count": 0, "last_reply_at": null,
  "client_id": null, "mentions": [], "sent_at": "...", "edited_at": null, "attachments": [] }
```

`mine` appears only on system messages (always `false`); otherwise compare
`sender_id` with your own user. `conversations.context_id` is a 64-character
string, so a host's own keys fit.

## Attachments from PHP

`AttachmentService` methods:

| Method | Purpose |
|---|---|
| `attach(Message $message, array $files): array` | Store a list of `UploadedFile`s against a message. All files are checked before any is stored; a refusal throws `Magna\MessageLite\Exceptions\AttachmentException`, which renders as a JSON error. |
| `forMessages(array $messageIds): array` | Attachments for a page of messages, grouped by message id, in one query. |
| `absolutePath(Attachment $attachment): ?string` | The file's path on disk, or `null` if it is missing. For streaming only; never give it to a client. |
| `delete(Attachment $attachment): void` | Delete the file and its row. |

`Magna\MessageLite\Support\UploadList::from(Request $request, string $key = 'attachments')`
returns the uploaded files under a request key as a flat list, however the client
nested them. Use it if your plugin accepts uploads for messages itself.

Whether your product offers attachments at all is your decision; Message Lite's
config only sets the limits.

## Replace the access rules

Who may read and write a thread is decided by an implementation of
`Magna\MessageLite\Contracts\DecidesParticipation`:

```php
interface DecidesParticipation
{
    public function mayRead(User $user, Conversation $conversation): bool;

    public function mayWrite(User $user, Conversation $conversation): bool;
}
```

`User` is `Magna\Users\User`. The default, `Magna\MessageLite\Support\ParticipationOnly`,
allows reading to participants and writing to participants of an open thread.
Message Lite binds it only if nothing else is bound, so you can bind your own in
your plugin's `register()`:

```php
use Magna\MessageLite\Contracts\DecidesParticipation;

public function register(): void
{
    $this->app->bind(DecidesParticipation::class, OrderThreadRules::class);
}
```

An example that lets users with a permission read any thread without writing:

```php
use Magna\MessageLite\Contracts\DecidesParticipation;
use Magna\MessageLite\Models\Conversation;
use Magna\Users\User;

final class OrderThreadRules implements DecidesParticipation
{
    public function mayRead(User $user, Conversation $conversation): bool
    {
        return $conversation->hasParticipant($user)
            || $user->can('shop.orders.oversee');
    }

    public function mayWrite(User $user, Conversation $conversation): bool
    {
        return $conversation->isOpen() && $conversation->hasParticipant($user);
    }
}
```

The rules apply to every API endpoint. The participants relation is loaded
before your methods are called. Keep in mind that the thread list
(`GET /conversations`) always lists only threads the user participates in;
an overseer who is not a participant reaches a thread by its id.

> **Note:** There is one binding for the whole site. If more than one plugin on
> a site binds `DecidesParticipation`, the last one wins. A host that shares a
> site with others should branch on `context_type` and fall back to the default
> behaviour for threads it does not own.

## Models and tables

| Model | Table | Notes |
|---|---|---|
| `Models\Conversation` | `message_lite_conversations` | `context()` morph relation, `participants()`, `messages()`, `isOpen()`, `hasParticipant(User)`, `participantFor(User)`. Constants `STATUS_OPEN`, `STATUS_CLOSED`. |
| `Models\Participant` | `message_lite_participants` | `conversation()`, `user()`, `isMuted()`. Unique per conversation and user. |
| `Models\Message` | `message_lite_messages` | Soft-deletes. `conversation()`, `sender()`, `replyTo()`, `attachments()`, `wasEdited()`. |
| `Models\Attachment` | `message_lite_attachments` | `message()`, `isImage()`. Every column is set by the server. |

All primary keys are ULIDs. Participants and messages reference core's `users`
table; the database removes them if the user row itself is deleted.

## Events and notifications

Message Lite fires Laravel events in the `Magna\MessageLite\Events` namespace:
`MessageCreated`, `MessageEdited`, `MessageWithdrawn`, `ReadCursorAdvanced`,
`ConversationUpdated` and `UserTyping`. They are broadcast on the conversation's
private channel when `message-lite.broadcast` is on (see the
[API reference](/docs/message-lite-api-reference)), and you can listen to them
in PHP like any event. `MessageCreated` carries `conversationId`, `messageId` and
the presented `message` array.

`MessageCreated` also drives push and email through a queued listener, when
`push.enabled` and `email.enabled` are on.

### Push

Bind your own transport and device-token source in your plugin's `register()`:

```php
$this->app->bind(\Magna\MessageLite\Contracts\PushChannel::class, YourPushChannel::class);
$this->app->bind(\Magna\MessageLite\Contracts\DeviceTokenSource::class, YourTokens::class);
```

`PushChannel::send(string $deviceToken, array $payload): PushOutcome` delivers
one notification; `$payload` is `conversation_id`, `message_id`, `sender_name`
and `body`. Return `PushOutcome::Delivered`, `Failed` (counts toward retiring the
token) or `InvalidToken` (retired at once); do not throw for ordinary delivery
failures. The default is `FcmPushChannel` (FCM HTTP v1).

`DeviceTokenSource` supplies the devices: `tokensFor(array $userIds): array`
returns `user id => list of tokens`, and `recordOutcome(string $token,
PushOutcome $outcome)` is called after each send. The default reads this plugin's
own registry, filled by `POST /device-tokens`. A host that already keeps device
registrations (for example a practice-management app) binds its own source so a
single registration serves both.

### Offline email

With `email.enabled`, people with no live device token and no recent read
activity receive one notice per conversation per `email.window_hours`. It names
the sender and subject but never quotes the message.

## Front-end checklist

- Each user needs their own management-scope user API token; see
  [API reference](/docs/message-lite-api-reference).
- Use `may_write` from `GET /conversations/{id}` to show or hide the reply box.
- Poll with `after`, and reload without it to pick up edits and withdrawals; or subscribe to the channel events and keep polling as the fallback.
- Send a `client_id` with every post so a retry cannot duplicate it.
- Download attachments with the token attached; there are no public URLs.
- After a 422 on posting with attachments, reload the thread — the text was
  already posted.
