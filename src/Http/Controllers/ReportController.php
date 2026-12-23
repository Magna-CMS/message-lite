<?php

declare(strict_types=1);

namespace Magna\MessageLite\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Magna\MessageLite\Models\Conversation;
use Magna\MessageLite\Models\Message;
use Magna\MessageLite\Services\ConversationService;
use Magna\MessageLite\Support\ModelId;
use Symfony\Component\HttpFoundation\Response;

/**
 * Flagging a message for a human, and the queue those flags land in.
 *
 * Reporting needs only the right to read the thread. Reading the queue is the
 * one place this plugin uses a permission of its own — oversight is exactly
 * what `message-lite.threads.oversee` is for.
 */
final class ReportController extends AuthenticatedController
{
    public function __construct(private readonly ConversationService $conversations) {}

    public function store(Request $request, Conversation $conversation, Message $message): JsonResponse
    {
        $user = $this->user($request);

        abort_unless($this->conversations->mayRead($user, $conversation), Response::HTTP_FORBIDDEN, 'That conversation is not yours to read.');
        abort_unless($message->conversation_id === $conversation->id, Response::HTTP_NOT_FOUND);
        abort_if($message->sender_user_id === ModelId::require($user), Response::HTTP_UNPROCESSABLE_ENTITY, 'You cannot report your own message.');

        $data = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);

        // First report wins: a second would only overwrite who raised it.
        if ($message->reported_at === null) {
            $message->reported_at = now();
            $message->reported_by_user_id = ModelId::require($user);
            $message->report_reason = $data['reason'] ?? null;
            $message->save();
        }

        return response()->json(['message' => 'Reported.'], Response::HTTP_ACCEPTED);
    }

    public function index(Request $request): JsonResponse
    {
        abort_unless(
            Gate::forUser($this->user($request))->allows('message-lite.threads.oversee'),
            Response::HTTP_FORBIDDEN,
        );

        $reports = Message::query()
            ->whereNotNull('reported_at')
            ->with('sender:id,name')
            ->orderByDesc('reported_at')
            ->paginate(25);

        $reports->getCollection()->transform(fn (Message $message): array => [
            'message_id' => $message->id,
            'conversation_id' => $message->conversation_id,
            'body' => $message->body,
            'sender_id' => $message->sender_user_id,
            'sender_name' => $message->sender?->name,
            'reported_at' => $message->reported_at?->toIso8601String(),
            'reported_by_user_id' => $message->reported_by_user_id,
            'reason' => $message->report_reason,
            'withdrawn' => $message->trashed(),
        ]);

        return response()->json($reports);
    }
}
