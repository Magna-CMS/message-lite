<?php

declare(strict_types=1);

namespace Magna\MessageLite\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One handset's push address, owned by whoever last registered it.
 *
 * @property string $id
 * @property string $user_id
 * @property string $platform
 * @property string $token
 * @property Carbon|null $last_seen_at
 * @property int $failure_count
 * @property Carbon|null $stale_at
 */
#[Fillable(['token'])]
class DeviceToken extends Model
{
    use HasUlids;

    public const PLATFORMS = ['android', 'ios', 'web'];

    protected $table = 'message_lite_device_tokens';

    public function isStale(): bool
    {
        return $this->stale_at !== null;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'last_seen_at' => 'datetime',
            'stale_at' => 'datetime',
            'failure_count' => 'integer',
        ];
    }
}
