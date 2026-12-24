<?php

declare(strict_types=1);

use Magna\MessageLite\Models\Message;
use Magna\MessageLite\Push\DeviceTokenRegistry;
use Magna\MessageLite\Services\ConversationService;
use Magna\MessageLite\Services\MessageService;
use Magna\Testing\PluginTestCase;

uses(PluginTestCase::class);

beforeEach(function (): void {
    $this->enablePlugin('magna-cms/message-lite');
});

const TEAM_API = '/api/v1/message-lite';

/** A channel with three members. */
function teamChannel(): array
{
    $alice = messageLiteUser('alice@team.test');
    $bob = messageLiteUser('bob@team.test');
    $carol = messageLiteUser('carol@team.test');

    $channel = app(ConversationService::class)->openChannel(null, 'gst-desk', [
        (string) $alice->getKey() => 'member',
        (string) $bob->getKey() => 'member',
        (string) $carol->getKey() => 'member',
    ], 'GST filings');

    return [$channel, $alice, $bob, $carol];
}

it('opens a named channel once and lists its metadata', function (): void {
    [$channel, $alice] = teamChannel();

    $again = app(ConversationService::class)->openChannel(null, 'gst-desk', [(string) $alice->getKey() => null]);

    expect($again->id)->toBe($channel->id)
        ->and($again->participants)->toHaveCount(3);

    $this->getJson(TEAM_API.'/conversations', messageLiteBearer($alice))
        ->assertOk()
        ->assertJsonPath('data.0.kind', 'channel')
        ->assertJsonPath('data.0.name', 'gst-desk')
        ->assertJsonPath('data.0.topic', 'GST filings')
        ->assertJsonPath('data.0.unread', 0)
        ->assertJsonPath('data.0.unread_mentions', 0);
});

it('finds the same direct conversation whichever way round', function (): void {
    [, $alice, $bob, $carol] = teamChannel();
    $service = app(ConversationService::class);

    $first = $service->openDirect($alice, $bob);

    expect($service->openDirect($bob, $alice)->id)->toBe($first->id)
        ->and($service->openDirect($alice, $carol)->id)->not->toBe($first->id)
        ->and($first->kind)->toBe('direct');
});

it('renames a channel for a writer and refuses an outsider', function (): void {
    [$channel, $alice] = teamChannel();
    $outsider = messageLiteUser('out@team.test');

    $this->patchJson(TEAM_API."/conversations/{$channel->id}", ['topic' => 'March returns'], messageLiteBearer($alice))
        ->assertOk()
        ->assertJsonPath('data.topic', 'March returns')
        ->assertJsonPath('data.name', 'gst-desk');

    $this->patchJson(TEAM_API."/conversations/{$channel->id}", ['name' => 'nope'], messageLiteBearer($outsider))
        ->assertForbidden();
});

it('keeps thread replies out of the main list and counts them', function (): void {
    [$channel, $alice, $bob] = teamChannel();
    $service = app(MessageService::class);
    $root = $service->post($channel, $alice, 'Who is filing GSTR-1?');

    $reply = $this->postJson(TEAM_API."/conversations/{$channel->id}/messages", [
        'body' => 'I am', 'thread_root_id' => $root->id,
    ], messageLiteBearer($bob))->assertCreated()->assertJsonPath('data.thread_root_id', $root->id);

    // Replying to a reply lands in the same flat thread.
    $this->postJson(TEAM_API."/conversations/{$channel->id}/messages", [
        'body' => 'thanks', 'thread_root_id' => $reply->json('data.id'),
    ], messageLiteBearer($alice))->assertCreated()->assertJsonPath('data.thread_root_id', $root->id);

    $main = $this->getJson(TEAM_API."/conversations/{$channel->id}/messages", messageLiteBearer($alice))->assertOk();
    expect(collect($main->json('data'))->pluck('id')->all())->toBe([$root->id])
        ->and($main->json('data.0.reply_count'))->toBe(2);

    $this->getJson(TEAM_API."/conversations/{$channel->id}/messages?thread={$root->id}", messageLiteBearer($alice))
        ->assertJsonCount(2, 'data');
    $this->getJson(TEAM_API."/conversations/{$channel->id}/messages?include_replies=1", messageLiteBearer($alice))
        ->assertJsonCount(3, 'data');

    $service->withdraw(Message::query()->findOrFail($reply->json('data.id')));
    expect(Message::query()->findOrFail($root->id)->reply_count)->toBe(1);
});

it('drops a thread root from another conversation', function (): void {
    [$channel, $alice] = teamChannel();
    [$other, $x] = messageLiteThread();
    $foreign = app(MessageService::class)->post($other, $x, 'elsewhere');

    $message = app(MessageService::class)->post($channel, $alice, 'hello', null, $foreign->id);

    expect($message->thread_root_id)->toBeNull();
});

it('stores mentions of thread members only and surfaces unread mentions', function (): void {
    [$channel, $alice, $bob, $carol] = teamChannel();
    $outsider = messageLiteUser('out@team.test');

    $response = $this->postJson(TEAM_API."/conversations/{$channel->id}/messages", [
        'body' => '@bob please check',
        'mentions' => [(string) $bob->getKey(), (string) $outsider->getKey(), (string) $alice->getKey()],
    ], messageLiteBearer($alice))->assertCreated();

    // Not the outsider, not yourself.
    expect($response->json('data.mentions'))->toBe([(string) $bob->getKey()]);

    $find = fn ($user) => collect($this->getJson(TEAM_API.'/conversations', messageLiteBearer($user))->json('data'))
        ->firstWhere('id', $channel->id);

    expect($find($bob)['unread_mentions'])->toBe(1)
        ->and($find($bob)['unread'])->toBe(1)
        ->and($find($carol)['unread_mentions'])->toBe(0);
});

it('pushes to a mentioned person even when they muted the channel', function (): void {
    $fake = realtimePush();
    [$channel, $alice, $bob, $carol] = teamChannel();
    $registry = app(DeviceTokenRegistry::class);
    $registry->register($bob, 'android', 'bob-phone');
    $registry->register($carol, 'android', 'carol-phone');
    app(ConversationService::class)->setMuted($channel, $bob, true);
    app(ConversationService::class)->setMuted($channel, $carol, true);

    $this->postJson(TEAM_API."/conversations/{$channel->id}/messages", [
        'body' => 'urgent', 'mentions' => [(string) $bob->getKey()],
    ], messageLiteBearer($alice))->assertCreated();

    expect(collect($fake->sent)->pluck(0)->all())->toBe(['bob-phone']);
});

it('returns the original for a retried post with the same client id', function (): void {
    [$channel, $alice] = teamChannel();
    $url = TEAM_API."/conversations/{$channel->id}/messages";
    $body = ['body' => 'once only', 'client_id' => 'c-1'];

    $first = $this->postJson($url, $body, messageLiteBearer($alice))->assertCreated();
    $second = $this->postJson($url, $body, messageLiteBearer($alice))->assertOk();

    expect($second->json('data.id'))->toBe($first->json('data.id'))
        ->and(Message::query()->where('conversation_id', $channel->id)->count())->toBe(1);
});

it('reports who is online among a conversation, readers only', function (): void {
    [$channel, $alice, $bob] = teamChannel();
    $outsider = messageLiteUser('out@team.test');

    $this->postJson(TEAM_API.'/presence', [], messageLiteBearer($bob))->assertOk()->assertJsonPath('ttl_seconds', 90);

    $this->getJson(TEAM_API."/conversations/{$channel->id}/presence", messageLiteBearer($alice))
        ->assertOk()
        ->assertJsonPath('online', [(string) $bob->getKey()]);

    $this->getJson(TEAM_API."/conversations/{$channel->id}/presence", messageLiteBearer($outsider))->assertForbidden();

    $this->travel(2)->minutes();
    $this->getJson(TEAM_API."/conversations/{$channel->id}/presence", messageLiteBearer($alice))
        ->assertJsonPath('online', []);
});

it('drops access when a participant is removed', function (): void {
    [$channel, , $bob] = teamChannel();
    $service = app(ConversationService::class);

    $service->removeParticipant($channel, (string) $bob->getKey());

    expect($service->mayRead($bob, $channel->fresh()))->toBeFalse();
});
