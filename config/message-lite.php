<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Attachments
    |--------------------------------------------------------------------------
    | These are the *limits*, not the switch. Whether a given product offers
    | attachments at all is the host's decision — EMBHAS, for example, has its
    | own `message_attachments_enabled` setting that an operator changes from
    | the admin screen, and this plugin never second-guesses it.
    |
    | What lives here is the infrastructure a host should not have to reinvent:
    | which disk, how big, and which types are allowed. The allowlist is matched
    | against the type sniffed from the file's own bytes, never the extension or
    | the browser-supplied Content-Type.
    |
    | The disk deliberately has no `url`. A message attachment is somebody's
    | private correspondence; it is served by an authorised controller that asks
    | the host whether this reader may see the thread, and it must never be
    | reachable by guessing a path.
    */
    'attachments' => [
        'disk' => 'message-lite',
        'root' => storage_path('app/message-lite'),
        'max_mb' => 10,
        'max_per_message' => 5,

        /*
        | Documents and images. Deliberately no SVG: it is a script container
        | that browsers execute, so serving one back to a reader is a stored
        | XSS with extra steps. Deliberately no archives either — nobody can
        | tell what is inside one before opening it.
        */
        'mime_allowlist' => [
            'application/pdf',
            'image/jpeg',
            'image/png',
            'image/webp',
            'image/heic',
            'text/plain',
            'application/msword',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/vnd.ms-excel',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | System sender name
    |--------------------------------------------------------------------------
    | Shown as `sender_name` on messages posted with no sender
    | (MessageService::postSystem()), in the API, push and offline email.
    */
    'system_sender_name' => 'System',

    /*
    |--------------------------------------------------------------------------
    | Cross-origin browser clients
    |--------------------------------------------------------------------------
    | Origins (scheme://host[:port], exact match) allowed to call this plugin's
    | API and /broadcasting/auth from a browser. Empty = no CORS headers at all.
    | Applies to this plugin's routes only.
    */
    'cors_origins' => [],

    /*
    |--------------------------------------------------------------------------
    | Presence
    |--------------------------------------------------------------------------
    | A person is "online" if they sent a heartbeat (POST /presence) within this
    | many seconds. Held in the cache only.
    */
    'presence' => [
        'ttl_seconds' => 90,
    ],

    /*
    |--------------------------------------------------------------------------
    | Real-time broadcast
    |--------------------------------------------------------------------------
    | Off by default: a site without a broadcaster (Reverb, Pusher) keeps
    | working on polling, and nothing here is dispatched. When on, message
    | created / edited / withdrawn, read-cursor and typing events go out on the
    | private channel `message-lite.conversation.{id}`, authorised through the
    | same mayRead path as the HTTP API.
    */
    'broadcast' => false,

    /*
    | Typing indicators are never stored. This is the minimum gap between two
    | broadcasts from the same person in the same conversation; a faster client
    | is answered 202 and nothing goes out.
    */
    'typing' => [
        'throttle_seconds' => 3,
    ],

    /*
    |--------------------------------------------------------------------------
    | Push
    |--------------------------------------------------------------------------
    | `enabled` turns delivery on; the transport is whatever PushChannel is
    | bound (FCM HTTP v1 by default, credentials in MessageLitePushSettings).
    | A token that fails `stale_after_failures` times in a row stops being
    | tried; a registration or a successful send resets the count.
    */
    'push' => [
        'enabled' => false,
        'stale_after_failures' => 5,
        'body_limit' => 120,
        'queue' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Offline email
    |--------------------------------------------------------------------------
    | One notice per conversation per person per `window_hours`, only for people
    | with no live device token and no read activity in `active_minutes`.
    | `action_url` may hold {conversation} and is optional.
    */
    'email' => [
        'enabled' => false,
        'window_hours' => 6,
        'active_minutes' => 15,
        'action_url' => null,
        'queue' => null,
    ],

];
