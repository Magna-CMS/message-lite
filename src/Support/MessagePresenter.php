<?php

declare(strict_types=1);

namespace Magna\MessageLite\Support;

use Magna\MessageLite\Models\Attachment;
use Magna\MessageLite\Models\Message;

/**
 * One message as the API and the broadcast channel both show it, so the two
 * can never drift apart.
 */
final class MessagePresenter
{
    /** What a sender-less message is called; the host overrides `message-lite.system_sender_name`. */
    public static function systemName(): string
    {
        $name = config('message-lite.system_sender_name', 'System');

        return is_string($name) && $name !== '' ? $name : 'System';
    }

    /**
     * @param  list<Attachment>|null  $attachments  already loaded, to avoid an N+1
     * @return array<string, mixed>
     */
    public static function present(Message $message, ?array $attachments = null): array
    {
        $files = $attachments ?? $message->attachments->all();

        return [
            'id' => $message->id,
            'conversation_id' => $message->conversation_id,
            'body' => $message->body,
            'sender_id' => $message->sender_user_id,
            'sender_name' => $message->isSystem() ? self::systemName() : $message->sender?->name,
            'is_system' => $message->isSystem(),
            // Presented without a viewer, so only a system message can say for
            // certain; a client compares `sender_id` with its own user for the rest.
            ...($message->isSystem() ? ['mine' => false] : []),
            'kind' => $message->kind ?? 'text',
            'metadata' => $message->metadata,
            'reply_to_id' => $message->reply_to_id,
            'thread_root_id' => $message->thread_root_id,
            'reply_count' => $message->reply_count,
            'last_reply_at' => $message->last_reply_at?->toIso8601String(),
            'client_id' => $message->client_id,
            'mentions' => $message->mentions->pluck('user_id')->values()->all(),
            'sent_at' => $message->sent_at->toIso8601String(),
            'edited_at' => $message->edited_at?->toIso8601String(),
            // No URL and no path: the disk has neither. What a client gets is
            // an id to ask the download endpoint for, which re-checks who is
            // asking every time.
            'attachments' => array_map(fn (Attachment $file): array => [
                'id' => $file->id,
                'name' => $file->original_name,
                'mime_type' => $file->mime_type,
                'size_bytes' => $file->size_bytes,
                'is_image' => $file->isImage(),
            ], $files),
        ];
    }
}
