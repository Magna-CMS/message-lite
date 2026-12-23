<?php

declare(strict_types=1);

namespace Magna\MessageLite\Events;

use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

/**
 * `typing` — payload `{conversation_id, user_id, user_name}`.
 *
 * Sent immediately rather than queued: a typing indicator that arrives after
 * the message it announced is worse than none.
 */
final class UserTyping extends ConversationEvent implements ShouldBroadcastNow
{
    public function __construct(string $conversationId, public readonly string $userId, public readonly ?string $userName)
    {
        parent::__construct($conversationId);
    }

    public function broadcastAs(): string
    {
        return 'typing';
    }

    /**
     * @return array<string, string|null>
     */
    public function broadcastWith(): array
    {
        return [
            'conversation_id' => $this->conversationId,
            'user_id' => $this->userId,
            'user_name' => $this->userName,
        ];
    }
}
