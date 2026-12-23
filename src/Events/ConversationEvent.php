<?php

declare(strict_types=1);

namespace Magna\MessageLite\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Base for everything sent on a conversation's private channel.
 *
 * Dispatching is always safe: `broadcastWhen()` keeps the event off the wire
 * unless `message-lite.broadcast` is on, so callers never check the switch.
 * Names are dotted (`message.created`) and, for Echo, listened for with a
 * leading dot: `.listen('.message.created', …)`.
 */
abstract class ConversationEvent implements ShouldBroadcast
{
    use Dispatchable;

    public function __construct(public readonly string $conversationId) {}

    public static function channelName(string $conversationId): string
    {
        return 'message-lite.conversation.'.$conversationId;
    }

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel(self::channelName($this->conversationId));
    }

    public function broadcastWhen(): bool
    {
        return config('message-lite.broadcast') === true;
    }
}
