<?php

declare(strict_types=1);

namespace Magna\MessageLite\Events;

/** `message.created` — payload `{message: {...}}`, the same shape the API returns. */
final class MessageCreated extends ConversationEvent
{
    /**
     * @param  array<string, mixed>  $message
     */
    public function __construct(string $conversationId, public readonly string $messageId, public readonly array $message)
    {
        parent::__construct($conversationId);
    }

    public function broadcastAs(): string
    {
        return 'message.created';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return ['message' => $this->message];
    }
}
