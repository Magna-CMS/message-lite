# Configuring Message Lite

Message Lite has no settings page in the admin panel. Its only configuration is
the set of attachment limits in a PHP config file, plus the storage disk the
attachments are written to.

## Attachment limits

The defaults ship in the plugin's `config/message-lite.php`. To change them,
create `config/message-lite.php` in your Magna application; your file takes
precedence over the plugin's.

> **Important:** The merge is shallow. If your file defines `attachments`, it
> replaces the plugin's whole `attachments` block, so copy every key you want
> to keep. In particular, if you leave out `mime_allowlist`, the list is empty
> and **any file type is accepted**.

| Key | Default | Meaning |
|---|---|---|
| `attachments.disk` | `message-lite` | Name of the Laravel filesystem disk attachments are stored on. |
| `attachments.root` | `storage/app/message-lite` | Folder used when Message Lite creates the disk itself (see below). |
| `attachments.max_mb` | `10` | Largest file accepted, in megabytes. |
| `attachments.max_per_message` | `5` | Most files accepted on one message. |
| `attachments.mime_allowlist` | see below | File types accepted. An empty list accepts any type. |

Default allowed types:

| Type | Files |
|---|---|
| `application/pdf` | PDF |
| `image/jpeg`, `image/png`, `image/webp`, `image/heic` | Images |
| `text/plain` | Plain text |
| `application/msword`, `application/vnd.openxmlformats-officedocument.wordprocessingml.document` | Word documents |
| `application/vnd.ms-excel`, `application/vnd.openxmlformats-officedocument.spreadsheetml.sheet` | Excel spreadsheets |

SVG files and archives are deliberately not on the list. SVG can carry script,
and the contents of an archive cannot be checked before it is opened.

The type is detected from the file's contents, not from its extension or the
type the browser reports. Renaming a file to `.pdf` does not get it past the
list.

Example override that allows only PDFs and images up to 5 MB (every key is
restated because of the shallow merge):

```php
<?php

return [
    'attachments' => [
        'disk' => 'message-lite',
        'root' => storage_path('app/message-lite'),
        'max_mb' => 5,
        'max_per_message' => 5,
        'mime_allowlist' => [
            'application/pdf',
            'image/jpeg',
            'image/png',
        ],
    ],
];
```

> **Note:** These are limits, not an on/off switch. Whether people can attach
> files at all is up to the host plugin and the front end that uses Message
> Lite. If your site's config is cached, run `php artisan config:clear` (or
> `config:cache` again) after editing the file.

## The storage disk

When the plugin starts, it checks whether a filesystem disk with the configured
name (by default `message-lite`) already exists in your site's
`config/filesystems.php`.

- **If it does not exist**, Message Lite registers a private local disk rooted
  at `attachments.root`. The disk has no public URL.
- **If it already exists**, Message Lite uses your definition unchanged. This is
  how you store attachments somewhere else, for example on S3: define a disk
  named `message-lite` (or the name you set in `attachments.disk`) in
  `config/filesystems.php`.

> **Note:** Downloads are streamed from a local path on the server. Before you
> point attachments at a non-local disk, check that downloads work in your
> setup.

Never point attachments at the `public` disk or at a disk with a public URL.
Attachments are private correspondence; the API only ever serves them after
checking that the person asking may read the conversation.

Each file is stored under `attachments/{conversation id}/` with a generated
name. The original file name is kept only as the download name.

## The media library entry

When Message Lite is enabled, the admin panel's media library (**Content** →
**Media library**) shows an extra source called **Message attachments** to users
whose role has the `message-lite.threads.oversee` permission.

It is a storage inventory, not a viewer:

- It shows the number of attachments and, for each, the file name, type, size
  and upload date. You can search by file name.
- The owner of every file is shown as "Private conversation". The sender and the
  thread are not shown.
- There are no thumbnails, no links and no delete action. Files can only be
  downloaded through the API by people who may read the conversation they were
  sent in.

## Real-time, push, email, CORS and presence

These settings live in the same `config/message-lite.php` and are all off or
empty by default, so a site that sets nothing behaves exactly as before.

| Key | Default | Meaning |
|---|---|---|
| `broadcast` | `false` | Broadcast message, read-cursor, typing and conversation events on the private channel `message-lite.conversation.{id}`. Needs a broadcaster (Reverb, Pusher) configured in the host. |
| `typing.throttle_seconds` | `3` | Minimum gap between two typing broadcasts from one person in one conversation. |
| `presence.ttl_seconds` | `90` | A person counts as online if they sent a heartbeat within this many seconds. |
| `cors_origins` | `[]` | Exact origins (for example `https://portal.example.com`) allowed to call the API from a browser. Empty means no CORS headers at all. |
| `push.enabled` | `false` | Queue a push to the other participants' registered devices on each new message. |
| `push.stale_after_failures` | `5` | Consecutive failures after which a device token is retired. |
| `push.body_limit` | `120` | Maximum characters of the message body in a push. |
| `push.queue` | `null` | Queue name for push jobs. |
| `email.enabled` | `false` | Send an offline notification email. |
| `email.window_hours` | `6` | At most one email per conversation per person in this window. |
| `email.active_minutes` | `15` | People who read the conversation this recently are not emailed. |
| `email.action_url` | `null` | Optional link in the email; `{conversation}` is replaced by the conversation id. |
| `email.queue` | `null` | Queue name for email jobs. |

### CORS

For a listed origin the plugin's routes (including the broadcasting auth
endpoint) answer preflight requests with 204 and send
`Access-Control-Allow-Origin` echoing that origin (never `*`),
`Access-Control-Allow-Credentials: true` and `Vary: Origin`. The allowed request
headers are `Authorization`, `Content-Type`, `Accept`, `X-Requested-With` and
`X-Socket-ID`. Other origins get no CORS headers, and only this plugin's routes
are affected.

### Push credentials

The default push transport is Firebase Cloud Messaging (HTTP v1). Its
credentials are held in the encrypted settings store as `MessageLitePushSettings`:
`service_account_path` is the path, on the server, of a Google service-account
JSON file. The file itself is deployed by the operator and is never stored in
the database or the repository.
