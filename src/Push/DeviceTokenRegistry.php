<?php

declare(strict_types=1);

namespace Magna\MessageLite\Push;

use Magna\MessageLite\Contracts\DeviceTokenSource;
use Magna\MessageLite\Models\DeviceToken;
use Magna\MessageLite\Support\ModelId;
use Magna\Users\User;

/**
 * The default token source: this plugin's own registry.
 */
final class DeviceTokenRegistry implements DeviceTokenSource
{
    /**
     * Register or refresh a token.
     *
     * Upserts on the token alone. A handset that signs into another account
     * moves the row to its new owner, and a re-registration revives a token
     * that had been retired.
     */
    public function register(User $user, string $platform, string $token): DeviceToken
    {
        $row = DeviceToken::query()->firstOrNew(['token' => $token]);
        $row->user_id = ModelId::require($user);
        $row->platform = $platform;
        $row->last_seen_at = now();
        $row->failure_count = 0;
        $row->stale_at = null;
        $row->save();

        return $row;
    }

    /** Only the owner can revoke. Returns whether anything was removed. */
    public function revoke(User $user, string $token): bool
    {
        return DeviceToken::query()
            ->where('token', $token)
            ->where('user_id', ModelId::require($user))
            ->delete() > 0;
    }

    public function tokensFor(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        $map = [];

        foreach (DeviceToken::query()->whereIn('user_id', $userIds)->whereNull('stale_at')->get() as $row) {
            $map[$row->user_id][] = $row->token;
        }

        return $map;
    }

    public function recordOutcome(string $deviceToken, PushOutcome $outcome): void
    {
        $row = DeviceToken::query()->where('token', $deviceToken)->first();

        if (! $row instanceof DeviceToken) {
            return;
        }

        if ($outcome === PushOutcome::Delivered) {
            $row->failure_count = 0;
            $row->save();

            return;
        }

        $row->failure_count++;

        $limit = config('message-lite.push.stale_after_failures', 5);

        if ($outcome === PushOutcome::InvalidToken || $row->failure_count >= (is_int($limit) ? $limit : 5)) {
            $row->stale_at ??= now();
        }

        $row->save();
    }
}
