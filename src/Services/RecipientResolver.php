<?php

declare(strict_types=1);

namespace Magna\MessageLite\Services;

use Illuminate\Support\Collection;
use Magna\MessageLite\Models\Message;
use Magna\MessageLite\Models\Participant;
use Magna\Users\User;

/**
 * Who a new message should reach out to, beyond the thread itself.
 *
 * Shared by push and email so the two can never disagree about it. Everyone
 * else in the thread, minus those who muted it, minus those who are blocked
 * from or by the sender, minus anyone the host's rules say may not read it —
 * a notification is a way of reading, so it has to pass the same check.
 */
final class RecipientResolver
{
    public function __construct(
        private readonly ConversationService $conversations,
        private readonly BlockService $blocks,
    ) {}

    /**
     * @return Collection<int, Participant> with `user` loaded
     */
    public function for(Message $message): Collection
    {
        $conversation = $message->conversation()->with('participants.user')->firstOrFail();

        // Being @-mentioned beats muting: that is what a mention is for.
        $mentioned = $message->mentions()->pluck('user_id')->all();

        return $conversation->participants
            ->reject(fn (Participant $participant): bool => $participant->user_id === $message->sender_user_id
                || ($participant->isMuted() && ! in_array($participant->user_id, $mentioned, true)))
            ->filter(function (Participant $participant) use ($message, $conversation): bool {
                $user = $participant->user;

                return $user instanceof User
                    && ($message->sender_user_id === null || ! $this->blocks->existsBetween($message->sender_user_id, $participant->user_id))
                    && $this->conversations->mayRead($user, $conversation);
            })
            ->values();
    }
}
