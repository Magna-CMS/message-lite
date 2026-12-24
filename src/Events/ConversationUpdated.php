<?php

declare(strict_types=1);

namespace Magna\MessageLite\Events;

/** `conversation.updated` — payload `{conversation: {id, kind, name, topic}}`. */
final class ConversationUpdated extends ConversationEvent
{
    public function __construct(string $conversationId, public readonly ?string $kind, public readonly ?string $name, public readonly ?string $topic)
    {
        parent::__construct($conversationId);
    }

    public function broadcastAs(): string
    {
        return 'conversation.updated';
    }

    /**
     * @return array{conversation: array<string, string|null>}
     */
    public function broadcastWith(): array
    {
        return ['conversation' => [
            'id' => $this->conversationId,
            'kind' => $this->kind,
            'name' => $this->name,
            'topic' => $this->topic,
        ]];
    }
}
