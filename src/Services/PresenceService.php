<?php

declare(strict_types=1);

namespace Magna\MessageLite\Services;

use Illuminate\Support\Facades\Cache;
use Magna\MessageLite\Support\ModelId;
use Magna\Users\User;

/**
 * Who is around right now. A heartbeat, held in the cache for a short TTL:
 * "online" is whoever pinged within `message-lite.presence.ttl_seconds`.
 * Nothing is stored in the database, so there is no history to leak.
 */
final class PresenceService
{
    public function touch(User $user): int
    {
        $ttl = $this->ttl();
        Cache::put($this->key(ModelId::require($user)), now()->toIso8601String(), now()->addSeconds($ttl));

        return $ttl;
    }

    /**
     * @param  list<string>  $userIds
     * @return list<string> those currently online
     */
    public function onlineAmong(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        $seen = Cache::many(array_map(fn (string $id): string => $this->key($id), $userIds));

        return array_values(array_filter(
            $userIds,
            fn (string $id): bool => ($seen[$this->key($id)] ?? null) !== null,
        ));
    }

    private function key(string $userId): string
    {
        return 'message-lite:presence:'.$userId;
    }

    private function ttl(): int
    {
        $ttl = config('message-lite.presence.ttl_seconds', 90);

        return is_int($ttl) && $ttl > 0 ? $ttl : 90;
    }
}
