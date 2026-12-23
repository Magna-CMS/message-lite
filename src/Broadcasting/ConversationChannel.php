<?php

declare(strict_types=1);

namespace Magna\MessageLite\Broadcasting;

use Magna\MessageLite\Models\Conversation;
use Magna\MessageLite\Services\ConversationService;
use Magna\Users\User;

/**
 * Who may listen on `message-lite.conversation.{id}`: whoever may read it.
 *
 * The same question the HTTP API asks, through the same rules — a host's
 * DecidesParticipation governs the socket exactly as it governs the poll.
 */
final class ConversationChannel
{
    public function __construct(private readonly ConversationService $conversations) {}

    public function join(User $user, string $conversationId): bool
    {
        $conversation = Conversation::query()->find($conversationId);

        return $conversation instanceof Conversation && $this->conversations->mayRead($user, $conversation);
    }
}
