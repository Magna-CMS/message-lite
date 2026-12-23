<?php

declare(strict_types=1);

namespace Magna\MessageLite\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Cache;
use Magna\MessageLite\Broadcasting\ConversationChannel;
use Magna\MessageLite\Events\ConversationEvent;
use Magna\MessageLite\Events\UserTyping;
use Magna\MessageLite\Models\Conversation;
use Magna\MessageLite\Services\ConversationService;
use Magna\MessageLite\Support\ModelId;
use Symfony\Component\HttpFoundation\Response;

/**
 * The two endpoints that only mean something when broadcasting is on: the
 * socket's authorisation, and the typing indicator.
 */
final class RealtimeController extends AuthenticatedController
{
    public function __construct(
        private readonly ConversationService $conversations,
        private readonly ConversationChannel $channel,
    ) {}

    /**
     * Echo's `authEndpoint`. Checked against the conversation before the
     * broadcaster is asked, so a non-participant gets a 403 whatever the
     * driver does, and the broadcaster only ever signs what this approved.
     */
    public function authorizeChannel(Request $request): mixed
    {
        abort_unless(config('message-lite.broadcast') === true, Response::HTTP_NOT_FOUND);

        $user = $this->user($request);
        $name = $request->string('channel_name')->toString();
        $name = preg_replace('/^private-/', '', $name) ?? $name;
        $prefix = ConversationEvent::channelName('');

        abort_unless(str_starts_with($name, $prefix), Response::HTTP_FORBIDDEN);
        abort_unless($this->channel->join($user, substr($name, strlen($prefix))), Response::HTTP_FORBIDDEN);

        return Broadcast::auth($request);
    }

    /**
     * Broadcast "this person is typing". Not stored, and throttled: a second
     * call inside the window is answered 202 and nothing goes out.
     */
    public function typing(Request $request, Conversation $conversation): JsonResponse
    {
        $user = $this->user($request);

        abort_unless(
            $this->conversations->mayWrite($user, $conversation),
            Response::HTTP_FORBIDDEN,
            'That conversation is not yours to write to.',
        );

        $seconds = config('message-lite.typing.throttle_seconds', 3);
        $key = 'message-lite:typing:'.$conversation->id.':'.ModelId::require($user);

        $send = config('message-lite.broadcast') === true
            && Cache::add($key, true, now()->addSeconds(is_int($seconds) ? $seconds : 3));

        if ($send) {
            event(new UserTyping($conversation->id, ModelId::require($user), $user->name));
        }

        return response()->json(['broadcast' => $send], Response::HTTP_ACCEPTED);
    }
}
