<?php

declare(strict_types=1);

namespace Magna\MessageLite\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Magna\MessageLite\Contracts\DeviceTokenSource;
use Magna\MessageLite\Contracts\PushChannel;
use Magna\MessageLite\Models\Message;
use Magna\MessageLite\Models\Participant;
use Magna\MessageLite\Services\RecipientResolver;
use Magna\MessageLite\Support\MessagePresenter;

/**
 * Pushes one message to every other participant's devices.
 *
 * Queued, never run inside the request that sent the message: a slow push
 * service must not make sending slow.
 */
final class SendMessagePush implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function __construct(public readonly string $messageId)
    {
        $queue = config('message-lite.push.queue');

        if (is_string($queue) && $queue !== '') {
            $this->onQueue($queue);
        }
    }

    public function handle(RecipientResolver $recipients, DeviceTokenSource $tokens, PushChannel $channel): void
    {
        $message = Message::query()->with('sender:id,name')->find($this->messageId);

        if (! $message instanceof Message) {
            return;
        }

        $userIds = array_values($recipients->for($message)
            ->map(fn (Participant $participant): string => $participant->user_id)
            ->all());

        $limit = config('message-lite.push.body_limit', 120);

        $payload = [
            'conversation_id' => $message->conversation_id,
            'message_id' => $message->id,
            'sender_name' => $message->isSystem() ? MessagePresenter::systemName() : ($message->sender->name ?? ''),
            'kind' => $message->kind ?? 'text',
            'body' => mb_strimwidth($message->body, 0, is_int($limit) ? $limit : 120, "\u{2026}"),
        ];

        foreach ($tokens->tokensFor($userIds) as $deviceTokens) {
            foreach ($deviceTokens as $deviceToken) {
                $tokens->recordOutcome($deviceToken, $channel->send($deviceToken, $payload));
            }
        }
    }
}
