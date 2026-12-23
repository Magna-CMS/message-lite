<?php

declare(strict_types=1);

namespace Magna\MessageLite\Events;

/** `read.advanced` — payload `{conversation_id, user_id, last_read_at}`. */
final class ReadCursorAdvanced extends ConversationEvent
{
    public function __construct(string $conversationId, public readonly string $userId, public readonly string $lastReadAt)
    {
        parent::__construct($conversationId);
    }

    public function broadcastAs(): string
    {
        return 'read.advanced';
    }

    /**
     * @return array<string, string>
     */
    public function broadcastWith(): array
    {
        return [
            'conversation_id' => $this->conversationId,
            'user_id' => $this->userId,
            'last_read_at' => $this->lastReadAt,
        ];
    }
}
