<?php

declare(strict_types=1);

namespace Magna\MessageLite\Events;

/** `message.edited` — payload `{message: {...}}`. */
final class MessageEdited extends ConversationEvent
{
    /**
     * @param  array<string, mixed>  $message
     */
    public function __construct(string $conversationId, public readonly array $message)
    {
        parent::__construct($conversationId);
    }

    public function broadcastAs(): string
    {
        return 'message.edited';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return ['message' => $this->message];
    }
}
