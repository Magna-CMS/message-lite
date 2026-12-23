<?php

declare(strict_types=1);

namespace Magna\MessageLite\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Magna\Users\User;

/**
 * One person refusing another. One direction only; see BlockService for how
 * the two directions are read together.
 *
 * @property string $id
 * @property string $blocker_user_id
 * @property string $blocked_user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User|null $blocked
 */
#[Fillable(['blocker_user_id', 'blocked_user_id'])]
class Block extends Model
{
    use HasUlids;

    protected $table = 'message_lite_blocks';

    /**
     * @return BelongsTo<User, $this>
     */
    public function blocked(): BelongsTo
    {
        return $this->belongsTo(User::class, 'blocked_user_id');
    }
}
