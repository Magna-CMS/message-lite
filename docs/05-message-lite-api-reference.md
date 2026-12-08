# Message Lite API reference

Message Lite serves a JSON API for the front end that shows conversations to
your users. Every request acts as one user — the owner of the token — and only
returns what that user may see.

## Base path

All endpoints are under:

```
/api/v1/message-lite
```

For example, `https://example.com/api/v1/message-lite/conversations`.

## Authentication

Send a Magna user API token as a bearer token:

```
Authorization: Bearer <token>
Accept: application/json
```

- The token must have **management** scope. A delivery-scope token is refused
  with **403**.
- The token acts as the user it belongs to. Each person who reads their own
  messages needs a token of their own.
- These are user API tokens, issued by core through `POST /api/v1/tokens` (which
  itself requires a management token) and expiring after 30 days by default for
  management scope. The key-and-secret pairs created on the admin panel's
  **API Keys** screen are a different credential and are not accepted here.
- Requests are rate limited per token by core. Posting a message has an extra
  limit of 30 requests per minute.

> **Note:** A management-scope token is not limited to Message Lite. Issue
> tokens only to the people and applications that need them, and how your users
> obtain theirs is a decision for the host application.

Authentication errors:

| Status | When |
|---|---|
| 401 | No token, an unknown or expired token, or the token's user is suspended or deleted |
| 403 | The token is not management scope |
| 429 | The token's rate limit, or the 30-per-minute posting limit, was exceeded |

## Errors

Errors are returned as JSON with a `message` field when the request sends
`Accept: application/json`.

| Status | Meaning in Message Lite |
|---|---|
| 403 | `That conversation is not yours to read.` / `That conversation is not yours to write to.` / `Only the person who wrote a message can change it.` |
| 404 | The conversation, message or attachment does not exist, or the message or attachment does not belong to the conversation in the URL |
| 410 | The attachment's message was withdrawn (`That message was withdrawn.`) |
| 422 | Validation failed, or an attachment was refused (the message explains why) |

## Endpoints

| Method | Path | Purpose |
|---|---|---|
| GET | `/conversations` | Your threads, newest activity first |
| GET | `/conversations/unread` | Your total unread count |
| GET | `/conversations/{conversation}` | One thread's state |
| POST | `/conversations/{conversation}/read` | Mark a thread read |
| POST | `/conversations/{conversation}/muted` | Mute or unmute a thread |
| GET | `/conversations/{conversation}/messages` | A thread's messages, or those after a cursor |
| POST | `/conversations/{conversation}/messages` | Post a message, with optional attachments |
| GET | `/conversations/{conversation}/messages/{message}/attachments/{attachment}` | Download one attachment |
| PATCH | `/conversations/{conversation}/messages/{message}` | Edit your own message |
| DELETE | `/conversations/{conversation}/messages/{message}` | Withdraw your own message |

All ids are ULIDs (26-character strings). There is no endpoint to create a
conversation, close one, or add participants; those are done by the host plugin
in PHP.

### GET /conversations

The threads you are a participant in, 25 per page, ordered by the time of the
last message (newest first). Use `?page=2` and so on for further pages.

The response is a standard paginated object (`data`, `current_page`,
`last_page`, `per_page`, `total`, `next_page_url`, `prev_page_url` and related
fields). Each item in `data`:

```json
{
    "id": "01JABCDEF0123456789XYZABCD",
    "subject": "Order 1042",
    "status": "open",
    "context_type": "shop_order",
    "context_id": "01JABCDEF0123456789XYZABCE",
    "last_message_at": "2026-05-04T10:15:00+00:00",
    "muted": false,
    "participants": [
        { "id": "01JABCDEF0123456789XYZABCF", "name": "Asha Rao", "role": "provider" }
    ]
}
```

`participants` lists everybody in the thread **except you**. `context_type` and
`context_id` are whatever the host plugin recorded, and may be `null`.
`last_message_at` is `null` for a thread with no messages yet.

### GET /conversations/unread

```json
{ "unread": 3 }
```

The number of messages, across all your threads, sent by somebody else after
you last read that thread. Withdrawn messages are not counted. Suitable for a
header badge polled on a timer.

### GET /conversations/{conversation}

Requires read access.

```json
{
    "data": {
        "id": "01JABCDEF0123456789XYZABCD",
        "subject": "Order 1042",
        "status": "open",
        "context_type": "shop_order",
        "context_id": "01JABCDEF0123456789XYZABCE",
        "may_write": true,
        "muted": false
    }
}
```

Use `may_write` to decide whether to show the reply box. It is `false` for a
closed thread under the default rules, or whenever the host's rules say so.

### POST /conversations/{conversation}/read

Requires read access. Sets your last read time for this thread to now and
returns your new total unread count:

```json
{ "unread": 0 }
```

Listing a thread's messages also marks it read, so you only need this call when
you want to clear the badge without loading messages.

### POST /conversations/{conversation}/muted

Requires read access.

| Field | Type | Notes |
|---|---|---|
| `muted` | boolean | `true` to mute, `false` to unmute. Omitting it unmutes. |

```json
{ "muted": true }
```

### GET /conversations/{conversation}/messages

Requires read access. Marks the thread read for you.

| Query parameter | Notes |
|---|---|
| `after` | Optional. A message id. Returns messages sent after that message, oldest first. |

- Without `after`: the most recent 50 messages, oldest first.
- With `after`: up to 50 messages that come after it, oldest first. Messages
  sent in the same second are ordered by id, so none are skipped.
- If `after` is not the id of an existing message, it is ignored and the first
  50 messages of the thread are returned.
- Withdrawn messages are never included.

```json
{
    "data": [
        {
            "id": "01JABCDEF0123456789XYZABCG",
            "body": "The invoice is attached.",
            "sender_id": "01JABCDEF0123456789XYZABCF",
            "sender_name": "Asha Rao",
            "reply_to_id": null,
            "sent_at": "2026-05-04T10:15:00+00:00",
            "edited_at": null,
            "attachments": [
                {
                    "id": "01JABCDEF0123456789XYZABCH",
                    "name": "invoice-1042.pdf",
                    "mime_type": "application/pdf",
                    "size_bytes": 48211,
                    "is_image": false
                }
            ]
        }
    ]
}
```

Attachments carry no URL. Download one with the attachment endpoint below.

#### Polling for new messages

1. Open the thread with `GET …/messages` (no `after`) and remember the id of the
   last message.
2. Every few seconds, call `GET …/messages?after={lastId}`. Append what comes
   back and update `lastId` to the last returned id.
3. If a poll returns 50 messages, call again straight away — there may be more.

Edits and withdrawals of messages you already have are not reported by a poll
with `after`. Reload the thread without `after` when you need to pick those up.

### POST /conversations/{conversation}/messages

Requires write access. Limited to 30 requests per minute. Send as JSON, or as
`multipart/form-data` when attaching files.

| Field | Type | Notes |
|---|---|---|
| `body` | string | Up to 5,000 characters. Required unless at least one file is attached. |
| `reply_to_id` | string | Optional. The id of a message in the same thread. A message from another thread is ignored and the message is sent without a reply target. |
| `attachments[]` | file(s) | Optional. Up to the configured number and size, of an allowed type. |

Returns **201** with the new message, in the same shape as an item from the
message list:

```json
{ "data": { "id": "…", "body": "…", "attachments": [ … ] } }
```

> **Note:** The message is saved before its files are checked. If a file is
> refused you receive **422** with a message such as
> `Attachments must be 10 MB or smaller.`, but the message itself has been
> posted — possibly with no text if you sent only files. Reload the thread
> rather than resending.

Attachment refusals:

| Message | Status |
|---|---|
| `That file is empty.` | 422 |
| `Attachments must be {n} MB or smaller.` | 422 |
| `Files of type {type} cannot be attached. Allowed: {list}.` | 422 |
| `A message can carry at most {n} attachments.` | 422 |
| `That file could not be saved. Try again.` | 500 |

### GET /conversations/{conversation}/messages/{message}/attachments/{attachment}

Requires read access. Streams the file with:

- `Content-Type` set to the type detected when the file was uploaded;
- `Content-Disposition: attachment` with the original file name — files are
  always downloaded, never shown inline;
- `X-Content-Type-Options: nosniff`.

Returns **404** if the message is not in this conversation, the attachment is
not on this message, or the file is missing from storage, and **410** if the
message was withdrawn.

Because the endpoint needs the bearer token, a plain `<a href>` or `<img src>`
will not work; fetch the file with the token and hand the result to the browser.

### PATCH /conversations/{conversation}/messages/{message}

Requires write access, and you must be the author.

| Field | Type | Notes |
|---|---|---|
| `body` | string | Required. Up to 5,000 characters. |

Returns the updated message (`{ "data": { … } }`) with `edited_at` set.
Attachments cannot be changed.

### DELETE /conversations/{conversation}/messages/{message}

Requires write access, and you must be the author. Withdraws the message:

```json
{ "message": "Message withdrawn." }
```

The message disappears from the thread and its attachments stop being served.
Replies to it remain.
