<?php

declare(strict_types=1);

namespace Magna\MessageLite\Listeners;

use Magna\MessageLite\Events\MessageCreated;
use Magna\MessageLite\Jobs\SendMessagePush;
use Magna\MessageLite\Jobs\SendOfflineEmail;

/**
 * Turns "a message was created" into queued push and email work, if each is
 * switched on. Does nothing itself, so the request that posted the message
 * pays for two queue pushes at most.
 */
final class QueueMessageDeliveries
{
    public function handle(MessageCreated $event): void
    {
        if (config('message-lite.push.enabled') === true) {
            SendMessagePush::dispatch($event->messageId);
        }

        if (config('message-lite.email.enabled') === true) {
            SendOfflineEmail::dispatch($event->messageId);
        }
    }
}
