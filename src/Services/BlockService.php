<?php

declare(strict_types=1);

namespace Magna\MessageLite\Services;

use Illuminate\Database\Eloquent\Collection;
use Magna\MessageLite\Models\Block;
use Magna\MessageLite\Models\Conversation;
use Magna\MessageLite\Support\ModelId;
use Magna\Users\User;

/**
 * Who has refused whom.
 *
 * A block is recorded in one direction but enforced in both: the person who
 * blocked cannot write to the one they blocked, and the one blocked cannot
 * write back. Reading history is left alone — a block stops new words, it does
 * not unsend old ones.
 */
final class BlockService
{
    public function block(User $blocker, string $blockedUserId): Block
    {
        $blockerId = ModelId::require($blocker);

        abort_if($blockerId === $blockedUserId, 422, 'You cannot block yourself.');
        abort_unless(User::query()->whereKey($blockedUserId)->exists(), 404, 'That person was not found.');

        return Block::query()->firstOrCreate([
            'blocker_user_id' => $blockerId,
            'blocked_user_id' => $blockedUserId,
        ]);
    }

    public function unblock(User $blocker, string $blockedUserId): void
    {
        Block::query()
            ->where('blocker_user_id', ModelId::require($blocker))
            ->where('blocked_user_id', $blockedUserId)
            ->delete();
    }

    /**
     * @return Collection<int, Block>
     */
    public function listFor(User $blocker): Collection
    {
        return Block::query()
            ->where('blocker_user_id', ModelId::require($blocker))
            ->with('blocked:id,name')
            ->orderByDesc('created_at')
            ->get();
    }

    /** Either direction. */
    public function existsBetween(string $userA, string $userB): bool
    {
        return Block::query()
            ->where(function ($query) use ($userA, $userB): void {
                $query->where('blocker_user_id', $userA)->where('blocked_user_id', $userB);
            })
            ->orWhere(function ($query) use ($userA, $userB): void {
                $query->where('blocker_user_id', $userB)->where('blocked_user_id', $userA);
            })
            ->exists();
    }

    /**
     * Whether this person is cut off from anyone else in the thread.
     *
     * One query for the whole thread, not one per participant.
     */
    public function isBlockedInThread(User $user, Conversation $conversation): bool
    {
        $self = ModelId::require($user);

        $others = $conversation->participants
            ->pluck('user_id')
            ->reject(fn (string $id): bool => $id === $self)
            ->values()
            ->all();

        if ($others === []) {
            return false;
        }

        return Block::query()
            ->where(function ($query) use ($self, $others): void {
                $query->where('blocker_user_id', $self)->whereIn('blocked_user_id', $others);
            })
            ->orWhere(function ($query) use ($self, $others): void {
                $query->where('blocked_user_id', $self)->whereIn('blocker_user_id', $others);
            })
            ->exists();
    }
}
