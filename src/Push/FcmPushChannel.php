<?php

declare(strict_types=1);

namespace Magna\MessageLite\Push;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Magna\MessageLite\Contracts\PushChannel;
use Magna\MessageLite\Contracts\SendsDataMessages;
use Throwable;

/**
 * Firebase Cloud Messaging, HTTP v1.
 *
 * Authenticates the way Google documents for service accounts: sign a JWT with
 * the account's private key, trade it for a short-lived access token, cache
 * that. No SDK — it is one signature and two HTTP calls, and a plugin should
 * not add a dependency for them.
 */
final class FcmPushChannel implements PushChannel, SendsDataMessages
{
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    public function send(string $deviceToken, array $payload): PushOutcome
    {
        return $this->dispatch($this->message($deviceToken, $payload));
    }

    public function sendData(string $deviceToken, array $data, ?string $collapseKey = null, ?int $ttlSeconds = null): PushOutcome
    {
        $android = ['priority' => 'high'];

        if ($collapseKey !== null) {
            $android['collapse_key'] = $collapseKey;
        }

        if ($ttlSeconds !== null) {
            $android['ttl'] = max(0, $ttlSeconds).'s';
        }

        // Data values must all be strings in FCM v1. The apns block makes it a
        // background wake-up on iOS (priority 5 is what Apple requires for it).
        $apns = ['headers' => ['apns-priority' => '5', 'apns-push-type' => 'background'], 'payload' => ['aps' => ['content-available' => 1]]];

        if ($collapseKey !== null) {
            $apns['headers']['apns-collapse-id'] = $collapseKey;
        }

        return $this->dispatch([
            'token' => $deviceToken,
            'data' => array_map(fn ($value): string => (string) $value, $data),
            'android' => $android,
            'apns' => $apns,
        ]);
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private function dispatch(array $message): PushOutcome
    {
        try {
            $account = $this->serviceAccount();
            $access = $account === null ? null : $this->accessToken($account);

            if ($account === null || $access === null) {
                return PushOutcome::Failed;
            }

            $response = Http::withToken($access)->timeout(10)->post(
                'https://fcm.googleapis.com/v1/projects/'.$account['project_id'].'/messages:send',
                ['message' => $message],
            );
        } catch (Throwable) {
            return PushOutcome::Failed;
        }

        return $this->outcome($response);
    }

    /**
     * @param  array<string, string>  $payload  `kind` is optional
     * @return array<string, mixed>
     */
    private function message(string $deviceToken, array $payload): array
    {
        return [
            'token' => $deviceToken,
            'notification' => ['title' => $payload['sender_name'], 'body' => $payload['body']],
            // Data values must all be strings in FCM v1.
            'data' => [
                'type' => 'message',
                'kind' => $payload['kind'] ?? 'text',
                'conversation_id' => $payload['conversation_id'],
                'message_id' => $payload['message_id'],
                'sender_name' => $payload['sender_name'],
            ],
            'android' => ['priority' => 'high'],
        ];
    }

    private function outcome(Response $response): PushOutcome
    {
        if ($response->successful()) {
            return PushOutcome::Delivered;
        }

        $status = $response->json('error.status');

        // The two answers that mean this token will never work again.
        return in_array($status, ['NOT_FOUND', 'UNREGISTERED'], true) || $response->status() === 404
            ? PushOutcome::InvalidToken
            : PushOutcome::Failed;
    }

    /**
     * @return array{project_id: string, client_email: string, private_key: string}|null
     */
    private function serviceAccount(): ?array
    {
        $path = MessageLitePushSettings::get()->service_account_path;

        if ($path === null || $path === '' || ! is_file($path)) {
            return null;
        }

        $json = json_decode((string) file_get_contents($path), true);

        if (! is_array($json)
            || ! is_string($json['project_id'] ?? null)
            || ! is_string($json['client_email'] ?? null)
            || ! is_string($json['private_key'] ?? null)) {
            return null;
        }

        return [
            'project_id' => $json['project_id'],
            'client_email' => $json['client_email'],
            'private_key' => $json['private_key'],
        ];
    }

    /**
     * @param  array{project_id: string, client_email: string, private_key: string}  $account
     */
    private function accessToken(array $account): ?string
    {
        $key = 'message-lite:fcm:'.sha1($account['client_email']);

        $cached = Cache::get($key);

        if (is_string($cached)) {
            return $cached;
        }

        $jwt = $this->signedAssertion($account);

        if ($jwt === null) {
            return null;
        }

        $response = Http::asForm()->timeout(10)->post(self::TOKEN_URL, [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $jwt,
        ]);

        $token = $response->json('access_token');

        if (! $response->successful() || ! is_string($token)) {
            return null;
        }

        // Google issues one hour; keep five minutes of margin.
        Cache::put($key, $token, now()->addMinutes(55));

        return $token;
    }

    /**
     * @param  array{project_id: string, client_email: string, private_key: string}  $account
     */
    private function signedAssertion(array $account): ?string
    {
        $now = time();

        $segments = [
            $this->base64Url((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT'])),
            $this->base64Url((string) json_encode([
                'iss' => $account['client_email'],
                'scope' => self::SCOPE,
                'aud' => self::TOKEN_URL,
                'iat' => $now,
                'exp' => $now + 3600,
            ])),
        ];

        $signature = '';

        if (! openssl_sign(implode('.', $segments), $signature, $account['private_key'], OPENSSL_ALGO_SHA256)) {
            return null;
        }

        $segments[] = $this->base64Url($signature);

        return implode('.', $segments);
    }

    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
