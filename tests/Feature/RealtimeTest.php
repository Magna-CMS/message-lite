<?php

declare(strict_types=1);

use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Magna\Auth\Role;
use Magna\MessageLite\Broadcasting\ConversationChannel;
use Magna\MessageLite\Contracts\PushChannel;
use Magna\MessageLite\Events\MessageCreated;
use Magna\MessageLite\Events\UserTyping;
use Magna\MessageLite\Jobs\SendMessagePush;
use Magna\MessageLite\Mail\NewMessageNotice;
use Magna\MessageLite\Models\DeviceToken;
use Magna\MessageLite\Models\Message;
use Magna\MessageLite\Push\DeviceTokenRegistry;
use Magna\MessageLite\Push\PushOutcome;
use Magna\MessageLite\Services\BlockService;
use Magna\MessageLite\Services\ConversationService;
use Magna\MessageLite\Services\MessageService;
use Magna\MessageLite\Support\MessagePresenter;
use Magna\Testing\PluginTestCase;
use Magna\Users\User;

uses(PluginTestCase::class);

beforeEach(function (): void {
    $this->enablePlugin('magna-cms/message-lite');
    Cache::flush();
});

/**
 * A recording PushChannel, built lazily: the plugin autoloads only once enabled.
 *
 * @return object{sent: list<array{0: string, 1: array<string, string>}>, answer: PushOutcome}
 */
function realtimePush(): object
{
    $fake = new class implements PushChannel
    {
        /** @var list<array{0: string, 1: array<string, string>}> */
        public array $sent = [];

        public PushOutcome $answer = PushOutcome::Delivered;

        public function send(string $deviceToken, array $payload): PushOutcome
        {
            $this->sent[] = [$deviceToken, $payload];

            return $this->answer;
        }
    };

    app()->instance(PushChannel::class, $fake);
    config(['message-lite.push.enabled' => true]);

    return $fake;
}

// ---------------------------------------------------------------- blocks

it('stops a blocked pair writing to each other, in both directions', function (): void {
    [$conversation, $alice, $bob] = messageLiteThread();
    $conversations = app(ConversationService::class);

    expect($conversations->mayWrite($alice, $conversation))->toBeTrue();

    app(BlockService::class)->block($alice, (string) $bob->getKey());

    expect($conversations->mayWrite($alice, $conversation->fresh()))->toBeFalse()
        ->and($conversations->mayWrite($bob, $conversation->fresh()))->toBeFalse()
        // Reading history is untouched.
        ->and($conversations->mayRead($bob, $conversation->fresh()))->toBeTrue();

    $this->postJson("/api/v1/message-lite/conversations/{$conversation->id}/messages", ['body' => 'hi'], messageLiteBearer($bob))
        ->assertForbidden();
});

it('lets a block be lifted, and refuses a self-block', function (): void {
    [$conversation, $alice, $bob] = messageLiteThread();
    $headers = messageLiteBearer($alice);

    $this->postJson('/api/v1/message-lite/blocks', ['user_id' => (string) $bob->getKey()], $headers)->assertCreated();
    // Twice is still one block.
    $this->postJson('/api/v1/message-lite/blocks', ['user_id' => (string) $bob->getKey()], $headers)->assertCreated();
    $this->getJson('/api/v1/message-lite/blocks', $headers)->assertJsonCount(1, 'data');

    $this->postJson('/api/v1/message-lite/blocks', ['user_id' => (string) $alice->getKey()], $headers)->assertStatus(422);

    $this->deleteJson('/api/v1/message-lite/blocks/'.$bob->getKey(), [], $headers)->assertOk();
    $this->getJson('/api/v1/message-lite/blocks', $headers)->assertJsonCount(0, 'data');
    expect(app(ConversationService::class)->mayWrite($bob, $conversation->fresh()))->toBeTrue();
});

it('leaves unread counts alone when a block exists', function (): void {
    [$conversation, $alice, $bob] = messageLiteThread();

    app(MessageService::class)->post($conversation, $alice, 'Before the block');
    app(BlockService::class)->block($bob, (string) $alice->getKey());

    expect(app(ConversationService::class)->unreadCount($bob))->toBe(1);
});

it('lets a participant report a message and shows it to an overseer only', function (): void {
    [$conversation, $alice, $bob] = messageLiteThread();
    $message = app(MessageService::class)->post($conversation, $alice, 'Something rude');

    $url = "/api/v1/message-lite/conversations/{$conversation->id}/messages/{$message->id}/report";

    // Not your own, and not from outside the thread.
    $this->postJson($url, [], messageLiteBearer($alice))->assertStatus(422);
    $this->postJson($url, [], messageLiteBearer(messageLiteUser('x@message-lite.test')))->assertForbidden();

    $this->postJson($url, ['reason' => 'abuse'], messageLiteBearer($bob))->assertAccepted();

    $fresh = Message::query()->findOrFail($message->id);
    expect($fresh->reported_at)->not->toBeNull()
        ->and($fresh->reported_by_user_id)->toBe((string) $bob->getKey());

    $this->getJson('/api/v1/message-lite/reports', messageLiteBearer($bob))->assertForbidden();

    $role = Role::create(['handle' => 'overseer-'.uniqid(), 'name' => 'Overseer']);
    $role->grant('message-lite.threads.oversee');
    $overseer = messageLiteUser('overseer@message-lite.test');
    $overseer->assignRole($role);

    $this->getJson('/api/v1/message-lite/reports', messageLiteBearer($overseer))
        ->assertOk()
        ->assertJsonPath('data.0.message_id', $message->id)
        ->assertJsonPath('data.0.reason', 'abuse');
});

// ------------------------------------------------------------- broadcast

it('sends nothing to the socket unless broadcasting is switched on', function (): void {
    Queue::fake();
    [$conversation, $alice] = messageLiteThread();
    $messages = app(MessageService::class);

    $messages->publish($messages->post($conversation, $alice, 'quiet'));
    Queue::assertNotPushed(BroadcastEvent::class);

    config(['message-lite.broadcast' => true]);
    $messages->publish($messages->post($conversation, $alice, 'loud'));
    Queue::assertPushed(BroadcastEvent::class);
});

it('names the private channel and the event the way the docs promise', function (): void {
    [$conversation, $alice] = messageLiteThread();
    $message = app(MessageService::class)->post($conversation, $alice, 'hello')->load('sender:id,name');

    $event = new MessageCreated($conversation->id, $message->id, MessagePresenter::present($message));

    expect($event->broadcastOn()->name)->toBe('private-message-lite.conversation.'.$conversation->id)
        ->and($event->broadcastAs())->toBe('message.created')
        ->and($event->broadcastWith()['message']['body'])->toBe('hello')
        ->and($event->broadcastWith()['message']['sender_name'])->toBe($alice->name);
});

it('lets only readers of a conversation onto its channel', function (): void {
    [$conversation, $alice] = messageLiteThread();
    $outsider = messageLiteUser('outsider@message-lite.test');
    $channel = app(ConversationChannel::class);

    expect($channel->join($alice, $conversation->id))->toBeTrue()
        ->and($channel->join($outsider, $conversation->id))->toBeFalse()
        ->and($channel->join($alice, 'does-not-exist'))->toBeFalse();

    config(['message-lite.broadcast' => true]);
    $auth = fn (User $user) => $this->postJson(
        '/api/v1/message-lite/broadcasting/auth',
        ['channel_name' => 'private-message-lite.conversation.'.$conversation->id, 'socket_id' => '1.1'],
        messageLiteBearer($user),
    );

    $auth($outsider)->assertForbidden();

    config(['message-lite.broadcast' => false]);
    $auth($alice)->assertNotFound();
});

// ---------------------------------------------------------------- typing

it('broadcasts typing at most once per window and never stores it', function (): void {
    Event::fake([UserTyping::class]);
    config(['message-lite.broadcast' => true]);
    [$conversation, $alice] = messageLiteThread();
    $url = "/api/v1/message-lite/conversations/{$conversation->id}/typing";
    $headers = messageLiteBearer($alice);

    $this->postJson($url, [], $headers)->assertAccepted()->assertJsonPath('broadcast', true);
    $this->postJson($url, [], $headers)->assertAccepted()->assertJsonPath('broadcast', false);

    Event::assertDispatchedTimes(UserTyping::class, 1);
    expect(Message::query()->count())->toBe(0);

    $this->travel(4)->seconds();
    $this->postJson($url, [], $headers)->assertJsonPath('broadcast', true);
    Event::assertDispatchedTimes(UserTyping::class, 2);
});

it('refuses typing from somebody who cannot write', function (): void {
    [$conversation] = messageLiteThread();

    $this->postJson("/api/v1/message-lite/conversations/{$conversation->id}/typing", [], messageLiteBearer(messageLiteUser('o@message-lite.test')))
        ->assertForbidden();
});

// ---------------------------------------------------------- device tokens

it('registers, moves, and revokes device tokens', function (): void {
    [, $alice, $bob] = messageLiteThread();

    $this->postJson('/api/v1/message-lite/device-tokens', ['token' => 'tok-1', 'platform' => 'android'], messageLiteBearer($alice))
        ->assertCreated();
    $this->postJson('/api/v1/message-lite/device-tokens', ['token' => 'tok-2', 'platform' => 'plan9'], messageLiteBearer($alice))
        ->assertStatus(422);

    // The same handset signing in as somebody else moves the row.
    $this->postJson('/api/v1/message-lite/device-tokens', ['token' => 'tok-1', 'platform' => 'android'], messageLiteBearer($bob))
        ->assertCreated();
    expect(DeviceToken::query()->count())->toBe(1)
        ->and(DeviceToken::query()->firstOrFail()->user_id)->toBe((string) $bob->getKey());

    // Not yours to revoke.
    $this->deleteJson('/api/v1/message-lite/device-tokens', ['token' => 'tok-1'], messageLiteBearer($alice))->assertOk();
    expect(DeviceToken::query()->count())->toBe(1);

    $this->deleteJson('/api/v1/message-lite/device-tokens', ['token' => 'tok-1'], messageLiteBearer($bob))->assertOk();
    expect(DeviceToken::query()->count())->toBe(0);
});

it('retires a token after consecutive failures, and at once when it is invalid', function (): void {
    [, $alice] = messageLiteThread();
    $registry = app(DeviceTokenRegistry::class);
    config(['message-lite.push.stale_after_failures' => 3]);

    $registry->register($alice, 'ios', 'flaky');
    $registry->recordOutcome('flaky', PushOutcome::Failed);
    $registry->recordOutcome('flaky', PushOutcome::Failed);
    $registry->recordOutcome('flaky', PushOutcome::Delivered);
    $registry->recordOutcome('flaky', PushOutcome::Failed);
    $registry->recordOutcome('flaky', PushOutcome::Failed);

    // A success in the middle reset the run.
    expect($registry->tokensFor([(string) $alice->getKey()]))->not->toBe([]);

    $registry->recordOutcome('flaky', PushOutcome::Failed);
    expect($registry->tokensFor([(string) $alice->getKey()]))->toBe([]);

    $registry->register($alice, 'ios', 'flaky');
    expect($registry->tokensFor([(string) $alice->getKey()]))->not->toBe([]);

    $registry->recordOutcome('flaky', PushOutcome::InvalidToken);
    expect($registry->tokensFor([(string) $alice->getKey()]))->toBe([]);
});

// ------------------------------------------------------------------ push

it('pushes to everyone else with the documented payload', function (): void {
    $fake = realtimePush();
    [$conversation, $alice, $bob] = messageLiteThread();
    app(DeviceTokenRegistry::class)->register($alice, 'android', 'alice-phone');
    app(DeviceTokenRegistry::class)->register($bob, 'android', 'bob-phone');

    $messages = app(MessageService::class);
    $messages->publish($messages->post($conversation, $alice, str_repeat('long ', 60)));

    // Never back to the sender, and queued work ran (sync in the suite).
    expect($fake->sent)->toHaveCount(1)
        ->and($fake->sent[0][0])->toBe('bob-phone')
        ->and(array_keys($fake->sent[0][1]))->toBe(['conversation_id', 'message_id', 'sender_name', 'kind', 'body'])
        ->and($fake->sent[0][1]['kind'])->toBe('text')
        ->and($fake->sent[0][1]['conversation_id'])->toBe($conversation->id)
        ->and($fake->sent[0][1]['sender_name'])->toBe($alice->name)
        ->and(mb_strlen($fake->sent[0][1]['body']))->toBeLessThanOrEqual(120);
});

it('queues push rather than sending it in the request', function (): void {
    Queue::fake();
    realtimePush();
    [$conversation, $alice] = messageLiteThread();
    $messages = app(MessageService::class);

    $messages->publish($messages->post($conversation, $alice, 'hi'));

    Queue::assertPushed(SendMessagePush::class);
});

it('does not push to non-participants, muted threads, or blocked pairs', function (): void {
    $fake = realtimePush();
    [$conversation, $alice, $bob] = messageLiteThread();
    $outsider = messageLiteUser('outsider@message-lite.test');
    $registry = app(DeviceTokenRegistry::class);
    $registry->register($outsider, 'android', 'outsider-phone');
    $registry->register($bob, 'android', 'bob-phone');

    $messages = app(MessageService::class);

    app(ConversationService::class)->setMuted($conversation, $bob, true);
    $messages->publish($messages->post($conversation, $alice, 'muted'));
    expect($fake->sent)->toBe([]);

    app(ConversationService::class)->setMuted($conversation, $bob, false);
    app(BlockService::class)->block($bob, (string) $alice->getKey());
    $messages->publish($messages->post($conversation, $alice, 'blocked'));
    expect($fake->sent)->toBe([]);

    app(BlockService::class)->unblock($bob, (string) $alice->getKey());
    $messages->publish($messages->post($conversation, $alice, 'open'));
    expect($fake->sent)->toHaveCount(1)->and($fake->sent[0][0])->toBe('bob-phone');
});

it('marks a token stale from real push outcomes', function (): void {
    $fake = realtimePush();
    $fake->answer = PushOutcome::InvalidToken;
    [$conversation, $alice, $bob] = messageLiteThread();
    app(DeviceTokenRegistry::class)->register($bob, 'android', 'dead-phone');

    $messages = app(MessageService::class);
    $messages->publish($messages->post($conversation, $alice, 'one'));
    $messages->publish($messages->post($conversation, $alice, 'two'));

    // Retired by the first, so the second never tried it.
    expect($fake->sent)->toHaveCount(1)
        ->and(DeviceToken::query()->firstOrFail()->isStale())->toBeTrue();
});

// ----------------------------------------------------------------- email

it('emails an offline participant once per window', function (): void {
    Mail::fake();
    config(['message-lite.email.enabled' => true]);
    [$conversation, $alice, $bob] = messageLiteThread();
    $messages = app(MessageService::class);

    $messages->publish($messages->post($conversation, $alice, 'one'));
    $messages->publish($messages->post($conversation, $alice, 'two'));

    Mail::assertSent(NewMessageNotice::class, 1);
    Mail::assertSent(NewMessageNotice::class, fn (NewMessageNotice $mail): bool => $mail->hasTo($bob->email));

    $this->travel(7)->hours();
    $messages->publish($messages->post($conversation, $alice, 'three'));

    Mail::assertSent(NewMessageNotice::class, 2);
});

it('skips the email for devices, recent readers, muted threads and when off', function (): void {
    Mail::fake();
    [$conversation, $alice, $bob] = messageLiteThread();
    $messages = app(MessageService::class);

    // Off by default.
    $messages->publish($messages->post($conversation, $alice, 'off'));
    Mail::assertNothingSent();

    config(['message-lite.email.enabled' => true]);

    app(DeviceTokenRegistry::class)->register($bob, 'android', 'bob-phone');
    $messages->publish($messages->post($conversation, $alice, 'device'));
    Mail::assertNothingSent();

    DeviceToken::query()->delete();
    app(ConversationService::class)->markRead($conversation, $bob);
    $messages->publish($messages->post($conversation, $alice, 'reading'));
    Mail::assertNothingSent();

    $this->travel(30)->minutes();
    app(ConversationService::class)->setMuted($conversation, $bob, true);
    $messages->publish($messages->post($conversation, $alice, 'muted'));
    Mail::assertNothingSent();
});

// ------------------------------------------------- context filter and CORS

it('filters the thread list by context, still scoped to the caller', function (): void {
    $alice = messageLiteUser('a@message-lite.test');
    $bob = messageLiteUser('b@message-lite.test');
    $carol = messageLiteUser('c@message-lite.test');
    $context = messageLiteUser('context@message-lite.test');
    $other = messageLiteUser('other-context@message-lite.test');
    $service = app(ConversationService::class);

    $mine = $service->open($context, [(string) $alice->getKey() => null, (string) $bob->getKey() => null]);
    $service->open($context, [(string) $carol->getKey() => null, (string) $bob->getKey() => null]);
    $service->open($other, [(string) $alice->getKey() => null, (string) $bob->getKey() => null]);

    $query = http_build_query(['context_type' => $context->getMorphClass(), 'context_id' => (string) $context->getKey()]);

    $this->getJson('/api/v1/message-lite/conversations?'.$query, messageLiteBearer($alice))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $mine->id);

    // Half a context is a mistake, not a wildcard.
    $this->getJson('/api/v1/message-lite/conversations?context_type=x', messageLiteBearer($alice))->assertStatus(422);
    $this->getJson('/api/v1/message-lite/conversations?context_id=x', messageLiteBearer($alice))->assertStatus(422);
});

it('adds CORS headers only for listed origins and answers preflight', function (): void {
    [, $alice] = messageLiteThread();
    $origin = 'https://portal.example.com';

    // Off by default: no behaviour change.
    $this->getJson('/api/v1/message-lite/conversations/unread', messageLiteBearer($alice) + ['Origin' => $origin])
        ->assertHeaderMissing('Access-Control-Allow-Origin');

    config(['message-lite.cors_origins' => [$origin]]);

    $this->getJson('/api/v1/message-lite/conversations/unread', messageLiteBearer($alice) + ['Origin' => $origin])
        ->assertOk()
        ->assertHeader('Access-Control-Allow-Origin', $origin)
        ->assertHeader('Access-Control-Allow-Credentials', 'true');

    $this->getJson('/api/v1/message-lite/conversations/unread', messageLiteBearer($alice) + ['Origin' => 'https://evil.example'])
        ->assertHeaderMissing('Access-Control-Allow-Origin');

    $this->call('OPTIONS', '/api/v1/message-lite/broadcasting/auth', server: [
        'HTTP_ORIGIN' => $origin,
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
    ])
        ->assertNoContent()
        ->assertHeader('Access-Control-Allow-Origin', $origin)
        ->assertHeader('Access-Control-Allow-Headers');
});
