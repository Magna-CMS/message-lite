<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Magna\MessageLite\Contracts\SendsDataMessages;
use Magna\MessageLite\Models\DeviceToken;
use Magna\MessageLite\Push\DataPushService;
use Magna\MessageLite\Push\DeviceTokenRegistry;
use Magna\MessageLite\Push\MessageLitePushSettings;
use Magna\MessageLite\Push\PushOutcome;
use Magna\Testing\PluginTestCase;

uses(PluginTestCase::class);

beforeEach(function (): void {
    $this->enablePlugin('magna-cms/message-lite');
    Cache::flush();
});

/** A real throwaway service account, so the JWT signing path runs. */
function dataPushAccount(): string
{
    // Windows PHP often has no default openssl.cnf; fall back to the one PHP ships.
    $options = ['private_key_bits' => 2048];
    $key = @openssl_pkey_new($options);

    if ($key === false) {
        $options['config'] = dirname(PHP_BINARY).'/extras/ssl/openssl.cnf';
        $key = @openssl_pkey_new($options);
    }

    if ($key === false) {
        test()->markTestSkipped('OpenSSL cannot generate a key here.');
    }

    openssl_pkey_export($key, $pem, null, $options);

    $path = tempnam(sys_get_temp_dir(), 'ml-sa');
    file_put_contents($path, json_encode([
        'project_id' => 'demo-project',
        'client_email' => 'svc@demo-project.iam.gserviceaccount.com',
        'private_key' => $pem,
    ]));

    $settings = MessageLitePushSettings::get();
    $settings->service_account_path = $path;
    $settings->save();

    return $path;
}

it('sends a data-only, high priority message with collapse key and ttl', function (): void {
    $path = dataPushAccount();
    Http::fake([
        'oauth2.googleapis.com/*' => Http::response(['access_token' => 'tok'], 200),
        'fcm.googleapis.com/*' => Http::response(['name' => 'm'], 200),
    ]);

    $outcome = app(SendsDataMessages::class)->sendData('dev-1', ['type' => 'crm.sync', 'server_seq' => 42], 'crm-sync', 60);

    expect($outcome)->toBe(PushOutcome::Delivered);

    Http::assertSent(function (Request $request): bool {
        if (! str_contains($request->url(), 'fcm.googleapis.com/v1/projects/demo-project/messages:send')) {
            return false;
        }

        $message = $request->data()['message'];

        return ! array_key_exists('notification', $message)
            && $message['token'] === 'dev-1'
            && $message['data'] === ['type' => 'crm.sync', 'server_seq' => '42']
            && $message['android'] === ['priority' => 'high', 'collapse_key' => 'crm-sync', 'ttl' => '60s']
            && $message['apns']['headers']['apns-collapse-id'] === 'crm-sync';
    });

    @unlink($path);
});

it('maps an unregistered token to InvalidToken', function (): void {
    $path = dataPushAccount();
    Http::fake([
        'oauth2.googleapis.com/*' => Http::response(['access_token' => 'tok'], 200),
        'fcm.googleapis.com/*' => Http::response(['error' => ['status' => 'NOT_FOUND']], 404),
    ]);

    expect(app(SendsDataMessages::class)->sendData('gone', ['a' => 'b']))->toBe(PushOutcome::InvalidToken);

    @unlink($path);
});

it('sends to users through the registry and retires gone tokens', function (): void {
    [, $alice, $bob] = messageLiteThread();
    $registry = app(DeviceTokenRegistry::class);
    $registry->register($alice, 'android', 'live');
    $registry->register($bob, 'android', 'gone');

    $channel = new class implements SendsDataMessages
    {
        /** @var list<array<string, mixed>> */
        public array $calls = [];

        public function sendData(string $deviceToken, array $data, ?string $collapseKey = null, ?int $ttlSeconds = null): PushOutcome
        {
            $this->calls[] = compact('deviceToken', 'data', 'collapseKey', 'ttlSeconds');

            return $deviceToken === 'gone' ? PushOutcome::InvalidToken : PushOutcome::Delivered;
        }
    };

    $service = new DataPushService($channel, $registry);
    $count = $service->sendToUsers([(string) $alice->getKey(), (string) $bob->getKey()], ['type' => 'x'], 'k', 30);

    expect($count)->toBe(1)
        ->and($channel->calls)->toHaveCount(2)
        ->and($channel->calls[0]['collapseKey'])->toBe('k')
        ->and(DeviceToken::query()->where('token', 'gone')->firstOrFail()->isStale())->toBeTrue()
        ->and(DeviceToken::query()->where('token', 'live')->firstOrFail()->isStale())->toBeFalse();
});
