<?php

declare(strict_types=1);

namespace Magna\MessageLite\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Magna\MessageLite\Events\MessageCreated;
use Magna\MessageLite\Events\MessageEdited;
use Magna\MessageLite\Events\MessageWithdrawn;
use Magna\MessageLite\Models\Conversation;
use Magna\MessageLite\Models\Mention;
use Magna\MessageLite\Models\Message;
use Magna\MessageLite\Support\MessageMeta;
use Magna\MessageLite\Support\MessagePresenter;
use Magna\MessageLite\Support\ModelId;
use Magna\Users\User;

/**
 * Posting and reading messages.
 *
 * Reads are cursor-based — everything after a message id — rather than paged.
 * The portal polls, and a poll that asks "what is new" is one indexed query,
 * where "page one again" is the whole thread every few seconds.
 *
 * Nothing here decides who may read or write. That is the host's, through
 * DecidesParticipation, and the controllers ask before they call these.
 */
final class MessageService
{
    /** A thread's opening read, and the cap on any one poll. */
    private const DEFAULT_LIMIT = 50;

    private const MAX_LIMIT = 200;

    /** Pass as `$thread` to read top-level messages and thread replies together. */
    public const ALL_THREADS = '*';

    /**
     * @param  string|null  $threadRootId  post as a reply inside that message's thread
     * @param  list<string>  $mentions  user ids; anyone not in the thread is dropped
     * @param  string|null  $clientId  the caller's own key; see `findByClientId()`
     * @param  string|null  $kind  the host's word for what this is ("card", "invite"); null is plain text
     * @param  array<string, mixed>|null  $metadata  the host's JSON for it, at most 8 KB
     */
    public function post(
        Conversation $conversation,
        User $sender,
        string $body,
        ?string $replyToId = null,
        ?string $threadRootId = null,
        array $mentions = [],
        ?string $clientId = null,
        ?string $kind = null,
        ?array $metadata = null,
    ): Message {
        return $this->store($conversation, ModelId::require($sender), $body, $replyToId, $threadRootId, $mentions, $clientId, $kind, $metadata);
    }

    /**
     * Post as the system: a message with no sender.
     *
     * For host-authored events and cards. Not reachable from the user-facing
     * endpoints, which only ever edit or withdraw a message its sender wrote.
     * Call `publish()` afterwards, as with `post()`.
     *
     * @param  array<string, mixed>|null  $metadata
     */
    public function postSystem(Conversation $conversation, string $body, ?string $kind = null, ?array $metadata = null): Message
    {
        return $this->store($conversation, null, $body, null, null, [], null, $kind, $metadata);
    }

    /**
     * Change a message's metadata and tell open clients to re-render it.
     *
     * Merged by default (top-level keys, new values win); pass `$replace` to
     * swap the whole document. Reuses the `MessageEdited` event, but does not
     * stamp `edited_at`: a card changing state is not somebody editing words.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function updateMetadata(Message $message, array $metadata, bool $replace = false): Message
    {
        $next = $replace ? $metadata : array_merge($message->metadata ?? [], $metadata);

        $message->metadata = MessageMeta::metadata($next);
        $message->save();

        $message->loadMissing('sender:id,name', 'attachments', 'mentions');
        event(new MessageEdited($message->conversation_id, MessagePresenter::present($message)));

        return $message;
    }

    /**
     * @param  list<string>  $mentions
     * @param  array<string, mixed>|null  $metadata
     */
    private function store(
        Conversation $conversation,
        ?string $senderId,
        string $body,
        ?string $replyToId,
        ?string $threadRootId,
        array $mentions,
        ?string $clientId,
        ?string $kind,
        ?array $metadata,
    ): Message {
        $kind = MessageMeta::kind($kind);
        $metadata = MessageMeta::metadata($metadata);

        return DB::transaction(function () use ($conversation, $senderId, $body, $replyToId, $threadRootId, $mentions, $clientId, $kind, $metadata): Message {
            $message = new Message;
            $message->conversation_id = $conversation->id;
            $message->sender_user_id = $senderId;
            $message->kind = $kind;
            $message->metadata = $metadata;
            // Only within this thread. A reply pointing at another
            // conversation's message would quote something the readers here
            // cannot see.
            $message->reply_to_id = $this->replyTargetIn($conversation, $replyToId);
            $message->body = $body;
            $message->sent_at = now();
            $message->client_id = $clientId;
            $message->thread_root_id = $this->threadRootIn($conversation, $threadRootId);
            $message->save();

            $this->recordMentions($conversation, $message, $mentions);
            $this->countThreadReply($message->thread_root_id, $message->sent_at);

            // Denormalised so the thread list can sort without touching the
            // messages table — the list is read far more often than it changes.
            $conversation->last_message_at = $message->sent_at;
            $conversation->save();

            return $message;
        });
    }

    /**
     * The message this sender already posted under this client key, if any.
     *
     * Makes a retried POST safe: a client that lost the response sends the same
     * key again and gets the original back instead of a duplicate.
     */
    public function findByClientId(Conversation $conversation, User $sender, string $clientId): ?Message
    {
        return Message::query()
            ->where('conversation_id', $conversation->id)
            ->where('sender_user_id', ModelId::require($sender))
            ->where('client_id', $clientId)
            ->first();
    }

    /**
     * Announce a message that is complete — attachments and all.
     *
     * Separate from `post()` because a message with files is not finished when
     * its row is: the controller attaches first, then publishes, so the
     * broadcast payload and the push both see the whole message. A host posting
     * programmatically calls this after `post()` to give its message the same
     * real-time, push and email treatment as one sent through the API.
     */
    public function publish(Message $message): void
    {
        $message->loadMissing('sender:id,name', 'attachments', 'mentions');

        event(new MessageCreated($message->conversation_id, $message->id, MessagePresenter::present($message)));
    }

    /**
     * Everything after one message.
     *
     * @return Collection<int, Message>
     */
    public function since(Conversation $conversation, ?string $afterId, int $limit = self::DEFAULT_LIMIT, ?string $thread = null): Collection
    {
        $query = $this->inThread(Message::query()->where('conversation_id', $conversation->id), $thread)
            ->with('sender:id,name', 'mentions')
            ->orderBy('sent_at')
            ->orderBy('id')
            ->limit($this->cap($limit));

        if ($afterId !== null) {
            $after = Message::query()->whereKey($afterId)->first();

            if ($after instanceof Message) {
                // Tie-broken on the id: two messages can share a second, and
                // "greater than sent_at" alone would drop one of them for ever.
                $query->where(function ($inner) use ($after): void {
                    $inner->where('sent_at', '>', $after->sent_at)
                        ->orWhere(function ($tie) use ($after): void {
                            $tie->where('sent_at', $after->sent_at)->where('id', '>', $after->id);
                        });
                });
            }
        }

        return $query->get();
    }

    /**
     * The tail of a thread, oldest first once it arrives.
     *
     * @return Collection<int, Message>
     */
    public function latest(Conversation $conversation, int $limit = self::DEFAULT_LIMIT, ?string $thread = null): Collection
    {
        return $this->inThread(Message::query()->where('conversation_id', $conversation->id), $thread)
            ->with('sender:id,name', 'mentions')
            ->orderByDesc('sent_at')
            ->orderByDesc('id')
            ->limit($this->cap($limit))
            ->get()
            ->reverse()
            ->values();
    }

    /**
     * The last thing said in each of these threads.
     *
     * For a thread list, which is unreadable without it — a column of names and
     * timestamps tells you somebody wrote, not what about. One query for the
     * whole page rather than one per row.
     *
     * `MAX(id)` picks the latest because message ids are ULIDs, which sort in
     * the order they were minted. `MAX(sent_at)` would tie whenever two
     * messages share a second, and a tie here returns two rows for one thread.
     *
     * @param  list<string>  $conversationIds
     * @return array<string, Message>
     */
    public function previewsFor(array $conversationIds): array
    {
        if ($conversationIds === []) {
            return [];
        }

        $latestIds = DB::table('message_lite_messages')
            ->selectRaw('MAX(id) as id')
            ->whereIn('conversation_id', $conversationIds)
            ->whereNull('deleted_at')
            ->groupBy('conversation_id');

        /** @var array<string, Message> $previews */
        $previews = Message::query()
            ->whereIn('id', $latestIds->pluck('id')->all())
            ->with('sender:id,name')
            ->get()
            ->keyBy('conversation_id')
            ->all();

        return $previews;
    }

    /**
     * Change what was said.
     *
     * Stamped rather than silent: a message that can be rewritten with no trace
     * is a message nobody can rely on having read.
     */
    public function edit(Message $message, string $body): Message
    {
        $message->body = $body;
        $message->edited_at = now();
        $message->save();

        $message->loadMissing('sender:id,name', 'attachments', 'mentions');
        event(new MessageEdited($message->conversation_id, MessagePresenter::present($message)));

        return $message;
    }

    /**
     * Take a message back.
     *
     * Soft-deleted, so the thread reads around the gap rather than closing over
     * it — replies to it keep their place, and their authors keep their words.
     */
    public function withdraw(Message $message): void
    {
        $message->delete();

        if ($message->thread_root_id !== null) {
            Message::query()->whereKey($message->thread_root_id)->where('reply_count', '>', 0)->decrement('reply_count');
        }

        event(new MessageWithdrawn($message->conversation_id, $message->id));
    }

    /**
     * The message being replied to, if it is in this thread.
     *
     * A target from another conversation is dropped rather than refused: the
     * reply is still worth sending, and quoting something its readers cannot
     * see would be worse than quoting nothing.
     */
    private function replyTargetIn(Conversation $conversation, ?string $replyToId): ?string
    {
        if ($replyToId === null) {
            return null;
        }

        $exists = Message::query()
            ->whereKey($replyToId)
            ->where('conversation_id', $conversation->id)
            ->exists();

        return $exists ? $replyToId : null;
    }

    /**
     * Top-level messages by default; one thread's replies; or everything.
     *
     * @param  Builder<Message>  $query
     * @return Builder<Message>
     */
    private function inThread(Builder $query, ?string $thread): Builder
    {
        return match ($thread) {
            self::ALL_THREADS => $query,
            null => $query->whereNull('thread_root_id'),
            default => $query->where('thread_root_id', $thread),
        };
    }

    /**
     * A thread is flat: replying to a reply joins the same root, and a root
     * from another conversation is dropped.
     */
    private function threadRootIn(Conversation $conversation, ?string $threadRootId): ?string
    {
        if ($threadRootId === null) {
            return null;
        }

        $root = Message::query()->whereKey($threadRootId)->where('conversation_id', $conversation->id)->first();

        return $root instanceof Message ? ($root->thread_root_id ?? $root->id) : null;
    }

    private function countThreadReply(?string $rootId, Carbon $at): void
    {
        if ($rootId === null) {
            return;
        }

        Message::query()->whereKey($rootId)->update([
            'reply_count' => DB::raw('reply_count + 1'),
            'last_reply_at' => $at,
        ]);
    }

    /**
     * @param  list<string>  $mentions
     */
    private function recordMentions(Conversation $conversation, Message $message, array $mentions): void
    {
        /** @var list<string> $inThread */
        $inThread = $conversation->participants()->pluck('user_id')->all();

        foreach (array_unique(array_intersect($mentions, $inThread)) as $userId) {
            if ($userId !== $message->sender_user_id) {
                Mention::query()->create(['message_id' => $message->id, 'user_id' => $userId]);
            }
        }
    }

    private function cap(int $limit): int
    {
        return max(1, min(self::MAX_LIMIT, $limit));
    }
}
