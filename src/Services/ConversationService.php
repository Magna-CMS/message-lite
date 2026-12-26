<?php

declare(strict_types=1);

namespace Magna\MessageLite\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Magna\MessageLite\Contracts\DecidesParticipation;
use Magna\MessageLite\Events\ConversationUpdated;
use Magna\MessageLite\Events\ReadCursorAdvanced;
use Magna\MessageLite\Models\Conversation;
use Magna\MessageLite\Models\Participant;
use Magna\MessageLite\Support\ModelId;
use Magna\Users\User;

/**
 * Opening threads, and keeping track of who is in them.
 *
 * A conversation is opened by a *host*, in response to something happening —
 * somebody answering a requirement, an order being placed. It is never opened
 * by a person browsing to a screen and asking for one. That is what keeps "who
 * may talk to whom" a decision the application made rather than one the client
 * requested, and it is why there is no "create conversation" endpoint in this
 * plugin at all.
 */
final class ConversationService
{
    public function __construct(
        private readonly DecidesParticipation $rules,
        private readonly BlockService $blocks,
    ) {}

    /**
     * Find or open the thread about one thing, between these people.
     *
     * Idempotent on the context: a second offer on the same requirement
     * continues the same conversation rather than starting a parallel one
     * nobody reads. A thread with no context is always new, because there is
     * nothing to match it on.
     *
     * @param  array<string, string|null>  $participants  user id => role
     */
    public function open(?Model $context, array $participants, ?string $subject = null): Conversation
    {
        return DB::transaction(function () use ($context, $participants, $subject): Conversation {
            $conversation = $context === null
                ? null
                : $this->existingFor($context, array_keys($participants));

            if ($conversation === null) {
                $conversation = new Conversation;
                $conversation->context_type = $context?->getMorphClass();
                $conversation->context_id = $context === null ? null : ModelId::require($context);
                $conversation->subject = $subject;
                $conversation->status = Conversation::STATUS_OPEN;
                $conversation->save();
            }

            foreach ($participants as $userId => $role) {
                $this->addParticipant($conversation, $userId, $role);
            }

            return $conversation->fresh(['participants']) ?? $conversation;
        });
    }

    /**
     * Find or open a named, channel-style conversation about one context.
     *
     * Idempotent on (context, name): calling it again returns the same channel
     * and adds any participants not yet in it, so a host can re-run it as its
     * membership changes. `kind` is the host's own word and only stored.
     *
     * @param  array<string, string|null>  $participants  user id => role
     */
    public function openChannel(?Model $context, string $name, array $participants, ?string $topic = null, string $kind = 'channel'): Conversation
    {
        return DB::transaction(function () use ($context, $name, $participants, $topic, $kind): Conversation {
            $query = Conversation::query()->where('name', $name)->where('kind', $kind);

            $context === null
                ? $query->whereNull('context_type')
                : $query->where('context_type', $context->getMorphClass())->where('context_id', ModelId::require($context));

            $conversation = $query->first();

            if (! $conversation instanceof Conversation) {
                $conversation = new Conversation;
                $conversation->context_type = $context?->getMorphClass();
                $conversation->context_id = $context === null ? null : ModelId::require($context);
                $conversation->kind = $kind;
                $conversation->name = $name;
                $conversation->topic = $topic;
                $conversation->status = Conversation::STATUS_OPEN;
                $conversation->save();
            }

            foreach ($participants as $userId => $role) {
                $this->addParticipant($conversation, (string) $userId, $role);
            }

            return $conversation->fresh(['participants']) ?? $conversation;
        });
    }

    /**
     * Find or open the one direct conversation between two people (about the
     * same context, if any). Order does not matter.
     */
    public function openDirect(User $first, User $second, ?Model $context = null): Conversation
    {
        $ids = [ModelId::require($first), ModelId::require($second)];

        return DB::transaction(function () use ($ids, $context): Conversation {
            $candidates = Conversation::query()
                ->where('kind', 'direct')
                ->whereHas('participants', fn (Builder $q) => $q->where('user_id', $ids[0]))
                ->whereHas('participants', fn (Builder $q) => $q->where('user_id', $ids[1]))
                ->with('participants')
                ->get();

            foreach ($candidates as $candidate) {
                $sameContext = $context === null
                    ? $candidate->context_type === null
                    : $candidate->context_type === $context->getMorphClass() && $candidate->context_id === ModelId::require($context);

                if ($sameContext && $candidate->participants->count() === 2) {
                    return $candidate;
                }
            }

            $conversation = new Conversation;
            $conversation->context_type = $context?->getMorphClass();
            $conversation->context_id = $context === null ? null : ModelId::require($context);
            $conversation->kind = 'direct';
            $conversation->status = Conversation::STATUS_OPEN;
            $conversation->save();

            foreach ($ids as $id) {
                $this->addParticipant($conversation, $id);
            }

            return $conversation->fresh(['participants']) ?? $conversation;
        });
    }

    /** Take somebody out of a thread. History stays; their access goes. */
    public function removeParticipant(Conversation $conversation, string $userId): void
    {
        Participant::query()
            ->where('conversation_id', $conversation->id)
            ->where('user_id', $userId)
            ->delete();
    }

    /** Rename or retopic a conversation. Only the given fields change. */
    public function updateDetails(Conversation $conversation, ?string $name, ?string $topic, bool $setName, bool $setTopic): Conversation
    {
        if ($setName) {
            $conversation->name = $name;
        }

        if ($setTopic) {
            $conversation->topic = $topic;
        }

        $conversation->save();

        event(new ConversationUpdated($conversation->id, $conversation->kind, $conversation->name, $conversation->topic));

        return $conversation;
    }

    /**
     * Unread @-mentions of this person, per thread. Absent means none.
     *
     * @param  list<string>  $conversationIds
     * @return array<string, int>
     */
    public function unreadMentionsPerThread(User $user, array $conversationIds): array
    {
        if ($conversationIds === []) {
            return [];
        }

        $rows = DB::table('message_lite_mentions as mn')
            ->join('message_lite_messages as m', 'm.id', '=', 'mn.message_id')
            ->join('message_lite_participants as p', function ($join): void {
                $join->on('p.conversation_id', '=', 'm.conversation_id')->on('p.user_id', '=', 'mn.user_id');
            })
            ->where('mn.user_id', $user->getKey())
            ->whereIn('m.conversation_id', $conversationIds)
            ->whereNull('m.deleted_at')
            ->where(function ($query): void {
                $query->whereNull('p.last_read_at')->orWhereColumn('m.sent_at', '>', 'p.last_read_at');
            })
            ->groupBy('m.conversation_id')
            ->selectRaw('m.conversation_id as conversation_id, COUNT(*) as total')
            ->get();

        $counts = [];

        foreach ($rows as $row) {
            if (is_string($row->conversation_id) && is_numeric($row->total)) {
                $counts[$row->conversation_id] = (int) $row->total;
            }
        }

        return $counts;
    }

    /**
     * Add somebody to a thread, or leave them where they are.
     *
     * Never re-inserted: the unique index would refuse it, and an existing
     * participant's read state is not something joining again should reset.
     */
    public function addParticipant(Conversation $conversation, string $userId, ?string $role = null): Participant
    {
        $participant = Participant::query()
            ->where('conversation_id', $conversation->id)
            ->where('user_id', $userId)
            ->first();

        if ($participant instanceof Participant) {
            return $participant;
        }

        $participant = new Participant;
        $participant->conversation_id = $conversation->id;
        $participant->user_id = $userId;
        $participant->role = $role;
        $participant->save();

        return $participant;
    }

    /**
     * The threads one person is in, newest activity first.
     *
     * @return Builder<Conversation>
     */
    public function visibleTo(User $user): Builder
    {
        return Conversation::query()
            ->whereHas('participants', fn (Builder $query) => $query->where('user_id', $user->getKey()))
            ->orderByDesc('last_message_at')
            ->orderByDesc('created_at');
    }

    /**
     * Every thread about one thing, whoever is in them. For the host.
     *
     * @return Builder<Conversation>
     */
    public function forContext(Model $context): Builder
    {
        return Conversation::query()
            ->where('context_type', $context->getMorphClass())
            ->where('context_id', ModelId::require($context));
    }

    public function mayRead(User $user, Conversation $conversation): bool
    {
        return $this->rules->mayRead($user, $conversation->loadMissing('participants'));
    }

    /**
     * The host's answer, narrowed by blocks.
     *
     * Blocks are applied here rather than inside a DecidesParticipation
     * implementation so a host that binds its own rules cannot lose them by
     * accident: its answer is asked first, and a block can only take writing
     * away, never grant it.
     */
    public function mayWrite(User $user, Conversation $conversation): bool
    {
        $conversation->loadMissing('participants');

        return $this->rules->mayWrite($user, $conversation)
            && ! $this->blocks->isBlockedInThread($user, $conversation);
    }

    /**
     * How many messages this person has not read, across every thread.
     *
     * Counted in one query rather than per thread: this is a badge the header
     * asks for on a timer, so it has to cost one round trip whatever somebody's
     * correspondence looks like.
     *
     * Own messages never count. Nobody has unread mail from themselves.
     */
    public function unreadCount(User $user): int
    {
        return (int) DB::table('message_lite_participants as p')
            ->join('message_lite_messages as m', 'm.conversation_id', '=', 'p.conversation_id')
            ->where('p.user_id', $user->getKey())
            ->whereNull('m.deleted_at')
            ->where(function ($sender) use ($user): void {
                $sender->whereNull('m.sender_user_id')->orWhere('m.sender_user_id', '!=', $user->getKey());
            })
            ->where(function ($query): void {
                $query->whereNull('p.last_read_at')
                    ->orWhereColumn('m.sent_at', '>', 'p.last_read_at');
            })
            ->count();
    }

    /**
     * The same count, broken down by thread.
     *
     * For the list screen, where a single total says somebody wrote but not
     * which correspondence to open. Still one query for the whole page: a
     * per-row count is how a thread list turns into twenty-six round trips.
     *
     * Threads with nothing unread are simply absent from the result rather
     * than present as zero — the caller is reading it as a lookup.
     *
     * @param  list<string>  $conversationIds
     * @return array<string, int>
     */
    public function unreadPerThread(User $user, array $conversationIds): array
    {
        if ($conversationIds === []) {
            return [];
        }

        $rows = DB::table('message_lite_participants as p')
            ->join('message_lite_messages as m', 'm.conversation_id', '=', 'p.conversation_id')
            ->where('p.user_id', $user->getKey())
            ->whereIn('p.conversation_id', $conversationIds)
            ->whereNull('m.deleted_at')
            ->where(function ($sender) use ($user): void {
                $sender->whereNull('m.sender_user_id')->orWhere('m.sender_user_id', '!=', $user->getKey());
            })
            ->where(function ($query): void {
                $query->whereNull('p.last_read_at')
                    ->orWhereColumn('m.sent_at', '>', 'p.last_read_at');
            })
            ->groupBy('p.conversation_id')
            ->selectRaw('p.conversation_id as conversation_id, COUNT(*) as total')
            ->get();

        $counts = [];

        foreach ($rows as $row) {
            // Aggregate columns come back as whatever the driver felt like —
            // int on one, numeric string on another — so they are narrowed here
            // rather than cast blind.
            $id = $row->conversation_id;
            $total = $row->total;

            if (is_string($id) && is_numeric($total)) {
                $counts[$id] = (int) $total;
            }
        }

        return $counts;
    }

    public function markRead(Conversation $conversation, User $user): void
    {
        Participant::query()
            ->where('conversation_id', $conversation->id)
            ->where('user_id', $user->getKey())
            ->update(['last_read_at' => now(), 'updated_at' => now()]);

        event(new ReadCursorAdvanced($conversation->id, ModelId::require($user), now()->toIso8601String()));
    }

    /** Silence a thread without leaving it. */
    public function setMuted(Conversation $conversation, User $user, bool $muted): void
    {
        Participant::query()
            ->where('conversation_id', $conversation->id)
            ->where('user_id', $user->getKey())
            ->update(['muted_at' => $muted ? now() : null, 'updated_at' => now()]);
    }

    public function close(Conversation $conversation): Conversation
    {
        $conversation->status = Conversation::STATUS_CLOSED;
        $conversation->save();

        return $conversation;
    }

    /**
     * The thread about this context that already has exactly these people.
     *
     * Matched on the set, not on any one of them: two providers answering the
     * same requirement are two conversations, and folding them together would
     * put a client's reply to one in front of the other.
     *
     * @param  list<string>  $userIds
     */
    private function existingFor(Model $context, array $userIds): ?Conversation
    {
        $candidates = Conversation::query()
            ->where('context_type', $context->getMorphClass())
            ->where('context_id', ModelId::require($context))
            ->with('participants')
            ->get();

        sort($userIds);

        foreach ($candidates as $candidate) {
            $existing = $candidate->participants->pluck('user_id')->all();
            sort($existing);

            if ($existing === $userIds) {
                return $candidate;
            }
        }

        return null;
    }
}
