<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Magna\MessageLite\Events\MessageEdited;
use Magna\MessageLite\Jobs\SendMessagePush;
use Magna\MessageLite\Models\Conversation;
use Magna\MessageLite\Models\Message;
use Magna\MessageLite\Push\FcmPushChannel;
use Magna\MessageLite\Services\ConversationService;
use Magna\MessageLite\Services\MessageService;
use Magna\MessageLite\Services\RecipientResolver;
use Magna\MessageLite\Support\MessagePresenter;
use Magna\Testing\PluginTestCase;

uses(PluginTestCase::class);

beforeEach(function (): void {
    $this->enablePlugin('magna-cms/message-lite');
});

it('stores kind and metadata and presents them', function (): void {
    [$conversation, $alice] = messageLiteThread();

    $message = app(MessageService::class)->post($conversation, $alice, 'Invite', kind: 'invite_card', metadata: ['state' => 'pending', 'n' => 2]);
    $presented = MessagePresenter::present($message->fresh()->load('sender:id,name', 'attachments', 'mentions'));

    expect($presented['kind'])->toBe('invite_card')
        ->and($presented['metadata'])->toBe(['state' => 'pending', 'n' => 2])
        ->and($presented['sender_id'])->toBe((string) $alice->getKey())
        ->and($presented['is_system'])->toBeFalse()
        ->and($presented)->not->toHaveKey('mine');
});

it('presents a plain message as text with null metadata', function (): void {
    [$conversation, $alice] = messageLiteThread();

    $message = app(MessageService::class)->post($conversation, $alice, 'hello');
    $presented = MessagePresenter::present($message->fresh()->load('sender:id,name', 'attachments', 'mentions'));

    expect($presented['kind'])->toBe('text')->and($presented['metadata'])->toBeNull();
});

it('rejects a malformed kind and oversized metadata', function (): void {
    [$conversation, $alice] = messageLiteThread();
    $service = app(MessageService::class);

    expect(fn () => $service->post($conversation, $alice, 'x', kind: 'Bad Kind'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $service->post($conversation, $alice, 'x', kind: str_repeat('a', 33)))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $service->postSystem($conversation, 'x', 'ok', ['blob' => str_repeat('a', 9000)]))->toThrow(InvalidArgumentException::class);

    expect(Message::query()->count())->toBe(0);
});

it('posts a system message with no sender', function (): void {
    [$conversation] = messageLiteThread();

    $message = app(MessageService::class)->postSystem($conversation, 'Joined', 'event', ['who' => 'x']);
    $presented = MessagePresenter::present($message->fresh()->load('sender:id,name', 'attachments', 'mentions'));

    expect($message->sender_user_id)->toBeNull()
        ->and($presented['sender_id'])->toBeNull()
        ->and($presented['sender_name'])->toBe('System')
        ->and($presented['mine'])->toBeFalse()
        ->and($presented['is_system'])->toBeTrue()
        ->and($presented['kind'])->toBe('event');

    config(['message-lite.system_sender_name' => 'Lekha']);
    expect(MessagePresenter::present($message->fresh()->load('sender:id,name', 'attachments', 'mentions'))['sender_name'])->toBe('Lekha');
});

it('counts system messages as unread and tracks the read cursor', function (): void {
    [$conversation, $alice, $bob] = messageLiteThread();
    $conversations = app(ConversationService::class);

    app(MessageService::class)->postSystem($conversation, 'Card', 'card');
    app(MessageService::class)->post($conversation, $alice, 'hi');

    expect($conversations->unreadCount($bob))->toBe(2)
        ->and($conversations->unreadPerThread($bob, [$conversation->id]))->toBe([$conversation->id => 2])
        ->and($conversations->unreadCount($alice))->toBe(1);
});

it('keeps idempotency, threads and previews working beside system messages', function (): void {
    [$conversation, $alice] = messageLiteThread();
    $service = app(MessageService::class);

    $root = $service->post($conversation, $alice, 'root', clientId: 'c1');
    $service->postSystem($conversation, 'sys');
    $reply = $service->post($conversation, $alice, 'reply', threadRootId: $root->id);

    expect($service->findByClientId($conversation, $alice, 'c1')?->id)->toBe($root->id)
        ->and($root->fresh()?->reply_count)->toBe(1)
        ->and($reply->thread_root_id)->toBe($root->id)
        ->and($service->latest($conversation))->toHaveCount(2);
});

it('does not let a user edit or withdraw a system message', function (): void {
    [$conversation, $alice] = messageLiteThread();
    $message = app(MessageService::class)->postSystem($conversation, 'Locked', 'card');
    $url = "/api/v1/message-lite/conversations/{$conversation->id}/messages/{$message->id}";

    $this->withHeaders(messageLiteBearer($alice))->patchJson($url, ['body' => 'hacked'])->assertForbidden();
    $this->withHeaders(messageLiteBearer($alice))->deleteJson($url)->assertForbidden();

    expect(Message::query()->whereKey($message->id)->value('body'))->toBe('Locked');
});

it('merges metadata and broadcasts an edit event', function (): void {
    [$conversation] = messageLiteThread();
    $service = app(MessageService::class);
    $message = $service->postSystem($conversation, 'Card', 'card', ['state' => 'pending', 'keep' => 1]);

    Event::fake([MessageEdited::class]);

    $service->updateMetadata($message, ['state' => 'accepted']);

    expect($message->fresh()?->metadata)->toBe(['state' => 'accepted', 'keep' => 1])
        ->and($message->fresh()?->edited_at)->toBeNull();

    Event::assertDispatched(MessageEdited::class, fn (MessageEdited $event): bool => $event->message['metadata']['state'] === 'accepted');

    $service->updateMetadata($message, ['only' => true], replace: true);
    expect($message->fresh()?->metadata)->toBe(['only' => true]);
});

it('resolves recipients for a system message and passes kind to push', function (): void {
    [$conversation, $alice, $bob] = messageLiteThread();
    $message = app(MessageService::class)->postSystem($conversation, 'Card', 'card');

    expect($message->fresh()?->isSystem())->toBeTrue()
        ->and(app(RecipientResolver::class)->for($message->fresh())->pluck('user_id')->sort()->values()->all())
        ->toBe(collect([(string) $alice->getKey(), (string) $bob->getKey()])->sort()->values()->all());

    $path = dataPushAccount();
    Http::fake([
        'oauth2.googleapis.com/*' => Http::response(['access_token' => 'tok'], 200),
        'fcm.googleapis.com/*' => Http::response(['name' => 'm'], 200),
    ]);

    app(FcmPushChannel::class)->send('dev-1', ['conversation_id' => 'c', 'message_id' => 'm', 'sender_name' => 'System', 'body' => 'b', 'kind' => 'card']);

    Http::assertSent(fn ($request): bool => str_contains((string) $request->url(), 'fcm.googleapis.com')
        && $request['message']['data']['kind'] === 'card'
        && $request['message']['data']['type'] === 'message');

    expect($path)->toBeString()->and(class_exists(SendMessagePush::class))->toBeTrue();
});

it('stores a context id longer than a ULID', function (): void {
    $alice = messageLiteUser('a-long@message-lite.test');
    $id = str_repeat('k', 64);

    $conversation = new Conversation;
    $conversation->context_type = 'chat_link';
    $conversation->context_id = $id;
    $conversation->save();

    expect(Conversation::query()->where('context_id', $id)->count())->toBe(1)
        ->and(Schema::hasColumn('message_lite_messages', 'metadata'))->toBeTrue()
        ->and($alice)->not->toBeNull();
});
