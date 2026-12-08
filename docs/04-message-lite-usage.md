# Using Message Lite

This page explains how conversations behave, so that you know what your users
will see and what your front end needs to handle. Message Lite has no screens of
its own; everything below happens through a host plugin and the
[API](/docs/message-lite-api-reference).

## Threads

A thread (conversation) has:

- an optional **subject**;
- an optional **context** — the thing the thread is about, such as an order or a
  support request, recorded as a type and an id belonging to the host plugin;
- a **status**, `open` or `closed`;
- the time of its last message, which is how thread lists are sorted (newest
  activity first).

Threads are only ever opened by a host plugin, in response to something that
happened on your site. There is no way for a visitor or an API client to start a
conversation with somebody, and no endpoint to add people to a thread. This is
deliberate: an endpoint that let anyone open a thread with anyone would let
anyone write to anyone.

When a host opens a thread about a context for a set of people, and a thread
about that same context with exactly those people already exists, the existing
thread is reused. Two different sets of people about the same context get two
separate threads. A thread with no context is always new.

A host can close a thread. With the default rules, a closed thread can still be
read by its participants, but nobody can post, edit or withdraw messages in it.

## Participants

Each person in a thread is a participant with an optional role — a word the host
chooses, such as `client`, `provider` or `observer`. A person is in a thread at
most once. Adding someone who is already there leaves their read state as it
was.

## Who can read and write

By default:

| Action | Allowed when |
|---|---|
| Read a thread, its messages and attachments | You are a participant. |
| Post, edit or withdraw a message | You are a participant and the thread is `open`. |

A host plugin can replace these rules with its own — for example, letting an
overseer read without writing. When a person is not allowed, the API answers
**403** rather than an empty result.

## Messages

- A message is plain text, up to 5,000 characters. A message that carries at
  least one attachment may have no text.
- A message can be a reply to another message **in the same thread**. A reply
  target from a different thread is ignored: the message is still sent, just not
  as a reply.
- **Editing**: only the author can edit their own message, and only while they
  may write to the thread. An edited message carries an `edited_at` time, so
  readers can see it was changed.
- **Withdrawing**: only the author can withdraw their own message. A withdrawn
  message no longer appears in the thread, its attachments can no longer be
  downloaded, and it no longer counts as unread. Replies to it stay in place;
  their `reply_to_id` still holds the withdrawn message's id, so your front end
  should handle a reply whose target is not in the list.
- Nobody — including administrators — can edit or withdraw another person's
  message through Message Lite.

## Read state and unread counts

Each participant has a "last read" time.

- **Reading the messages of a thread marks it read.** Every call to list a
  thread's messages sets your last read time to now. There is also an explicit
  "mark read" call.
- The **unread count** is the number of messages, across all threads you are in,
  that were sent by somebody else after your last read time in that thread (or
  all of them, if you have never read the thread). Your own messages and
  withdrawn messages never count.

## Muting

A participant can mute and unmute a thread. Muting is recorded on the
participant and returned with the thread as `muted: true`. It does not remove
you from the thread and it does not change the unread count — what "muted" means
in your interface (for example, hiding the badge for that thread or not sending
notifications) is for the host and front end to decide.

## Attachments

- Up to 5 files per message, up to 10 MB each, of the allowed types, by
  default. See [Configuration](/docs/message-lite-configuration) to change these.
- A message is saved first and its files second. If a file is refused (too
  large, wrong type, too many), the API answers with an error explaining why,
  but **the message text has already been posted**. Your front end should
  refresh the thread rather than resend the whole message.
- Files are always downloaded, never displayed inline by the server. Each
  attachment in the API includes `is_image`, which your front end can use to
  decide how to present it.
- Only people who may read the thread can download its attachments.

## Getting new messages

Message Lite does not push messages. A front end polls: it loads the thread once,
then periodically asks for messages after the last one it has. See
"Polling for new messages" in the [API reference](/docs/message-lite-api-reference).
