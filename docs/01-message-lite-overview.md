# Message Lite overview

Message Lite adds plain text conversations between the people on your Magna CMS
site. It is a building block for other plugins: it stores threads, the people in
them, their messages, attachments and read state, and it serves them through a
JSON API. It does not decide what a conversation is about or who should be
talking — the plugin that uses it (the "host") does.

> **Note:** Message Lite has no admin screens and no front end of its own. After
> you enable it, nothing new appears in the admin menu. The only place it shows
> up in the panel is the media library, where message attachments are counted
> (see [Configuration](/docs/message-lite-configuration)). Conversations are
> opened by a host plugin and read through the API by your front end.

## What it provides

| Feature | What it means |
|---|---|
| Threads | A conversation, optionally about something (an order, a ticket, a request) and optionally with a subject. Each thread is `open` or `closed`. |
| Participants | Any number of people per thread, each with a free-text role chosen by the host, such as `client` or `provider`. |
| Messages | Plain text, up to 5,000 characters. Messages can reply to another message in the same thread, be edited by their author, and be withdrawn by their author. |
| Read state | Each participant has a "last read" time. The API returns an unread count across all of a person's threads. |
| Muting | A participant can mute a thread without leaving it. |
| Attachments | Files on a message, kept on a private disk with no public URL and downloaded only through an authorised endpoint. |
| Channels and directs | Conversations can carry a `kind`, `name` and `topic`, so a host can offer named channels and one-to-one direct messages. |
| Threads and mentions | Replies can be grouped under a message (a thread), and a message can @-mention people in the conversation. |
| Blocks and reports | A person can block another (writing stops both ways) and report a message for an overseer. |
| Presence | A cache-held heartbeat tells clients who is online. |
| Delivery | Polling, always. Optionally real-time events over Reverb or Pusher, push notifications (FCM or your own transport) and a throttled offline email. |

Not included: reactions, starring, pinning, disappearing messages, and any
endpoint that starts a new conversation. Real-time events, push and email exist
but are all switched off until you enable them (see
[Configuration](/docs/message-lite-configuration)).

## How it fits together

1. A host plugin opens a thread in PHP when something happens in its own
   domain — for example, when a customer places an order — and names the people
   in it.
2. Each person's front end lists their threads, polls for new messages, posts
   replies and downloads attachments through the API at
   `/api/v1/message-lite`.
3. Who may read and who may write a thread is decided by a rule the host can
   replace. By default, only participants can read, and only participants of an
   open thread can write.

## Requirements

- Magna CMS 1.x
- PHP 8.3 or newer
- No other plugins

Current published version: see the plugin catalog in your admin panel.

## In this documentation

- [Installation](/docs/message-lite-installation) — install, enable, permissions and uninstalling
- [Configuration](/docs/message-lite-configuration) — attachment limits, storage disk and the media library entry
- [Usage](/docs/message-lite-usage) — how threads, messages, read state, muting and attachments behave
- [API reference](/docs/message-lite-api-reference) — every endpoint, its parameters and responses
- [Developer integration](/docs/message-lite-developer-integration) — opening threads from a host plugin and replacing the access rules
