<?php

declare(strict_types=1);

namespace Magna\MessageLite\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * Somebody @-mentioned in a message.
 *
 * @property string $id
 * @property string $message_id
 * @property string $user_id
 */
#[Fillable(['message_id', 'user_id'])]
class Mention extends Model
{
    use HasUlids;

    protected $table = 'message_lite_mentions';
}
