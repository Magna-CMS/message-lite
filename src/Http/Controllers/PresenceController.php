<?php

declare(strict_types=1);

namespace Magna\MessageLite\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Magna\MessageLite\Models\Conversation;
use Magna\MessageLite\Models\Participant;
use Magna\MessageLite\Services\ConversationService;
use Magna\MessageLite\Services\PresenceService;
use Symfony\Component\HttpFoundation\Response;

/**
 * "I am here" and "who else is".
 */
final class PresenceController extends AuthenticatedController
{
    public function __construct(
        private readonly PresenceService $presence,
        private readonly ConversationService $conversations,
    ) {}

    /** Heartbeat. Call every `ttl_seconds / 2` or so while the app is open. */
    public function heartbeat(Request $request): JsonResponse
    {
        return response()->json(['ttl_seconds' => $this->presence->touch($this->user($request))]);
    }

    public function show(Request $request, Conversation $conversation): JsonResponse
    {
        abort_unless(
            $this->conversations->mayRead($this->user($request), $conversation),
            Response::HTTP_FORBIDDEN,
            'That conversation is not yours to read.',
        );

        $ids = array_values($conversation->participants->map(fn (Participant $p): string => $p->user_id)->all());

        return response()->json(['online' => $this->presence->onlineAmong($ids)]);
    }
}
