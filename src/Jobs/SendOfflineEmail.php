<?php

declare(strict_types=1);

namespace Magna\MessageLite\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Magna\MessageLite\Contracts\DeviceTokenSource;
use Magna\MessageLite\Mail\NewMessageNotice;
use Magna\MessageLite\Models\Message;
use Magna\MessageLite\Models\Participant;
use Magna\MessageLite\Services\RecipientResolver;
use Magna\MessageLite\Support\MessagePresenter;

/**
 * One email per conversation per person per window, for people a push cannot
 * reach and who are not already looking.
 *
 * The throttle is `Cache::add`, which is atomic: two messages in the same
 * second cannot both win it.
 */
final class SendOfflineEmail implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function __construct(public readonly string $messageId)
    {
        $queue = config('message-lite.email.queue');

        if (is_string($queue) && $queue !== '') {
            $this->onQueue($queue);
        }
    }

    public function handle(RecipientResolver $recipients, DeviceTokenSource $tokens): void
    {
        $message = Message::query()->with(['sender:id,name', 'conversation'])->find($this->messageId);

        if (! $message instanceof Message) {
            return;
        }

        $candidates = $recipients->for($message)
            ->filter(fn (Participant $participant): bool => ! $this->recentlyActive($participant));

        $withDevices = $tokens->tokensFor(array_values($candidates->map(fn (Participant $p): string => $p->user_id)->all()));

        foreach ($candidates as $participant) {
            $email = $participant->user->email ?? null;

            if (isset($withDevices[$participant->user_id]) || ! is_string($email) || $email === '') {
                continue;
            }

            if (! Cache::add($this->throttleKey($message->conversation_id, $participant->user_id), true, $this->window())) {
                continue;
            }

            Mail::to($email)->send(new NewMessageNotice(
                $message->isSystem() ? MessagePresenter::systemName() : ($message->sender->name ?? 'Someone'),
                $message->conversation->subject ?? null,
                $this->actionUrl($message->conversation_id),
            ));
        }
    }

    public static function throttleKey(string $conversationId, string $userId): string
    {
        return 'message-lite:email:'.$conversationId.':'.$userId;
    }

    private function recentlyActive(Participant $participant): bool
    {
        $minutes = config('message-lite.email.active_minutes', 15);

        return $participant->last_read_at !== null
            && $participant->last_read_at->greaterThan(now()->subMinutes(is_int($minutes) ? $minutes : 15));
    }

    private function window(): \DateTimeInterface
    {
        $hours = config('message-lite.email.window_hours', 6);

        return now()->addHours(is_int($hours) ? $hours : 6);
    }

    private function actionUrl(string $conversationId): ?string
    {
        $template = config('message-lite.email.action_url');

        return is_string($template) && $template !== '' ? str_replace('{conversation}', $conversationId, $template) : null;
    }
}
