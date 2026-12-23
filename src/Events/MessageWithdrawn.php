<?php

declare(strict_types=1);

namespace Magna\MessageLite\Events;

/** `message.withdrawn` — payload `{conversation_id, message_id}`. */
final class MessageWithdrawn extends ConversationEvent
{
    public function __construct(string $conversationId, public readonly string $messageId)
    {
        parent::__construct($conversationId);
    }

    public function broadcastAs(): string
    {
        return 'message.withdrawn';
    }

    /**
     * @return array<string, string>
     */
    public function broadcastWith(): array
    {
        return ['conversation_id' => $this->conversationId, 'message_id' => $this->messageId];
    }
}
