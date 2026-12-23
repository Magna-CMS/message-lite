<?php

declare(strict_types=1);

namespace Magna\MessageLite\Contracts;

use Magna\MessageLite\Push\PushOutcome;

/**
 * Delivers one notification to one device.
 *
 * The transport behind it is the host's choice — Message Lite ships an FCM
 * HTTP v1 implementation and binds it by default; bind your own to use APNs
 * directly, a gateway, or a recorder in tests. Implementations must not throw
 * for an ordinary delivery failure: say which kind it was through the outcome,
 * because the caller uses it to decide whether a token is worth keeping.
 */
interface PushChannel
{
    /**
     * @param  array{conversation_id: string, message_id: string, sender_name: string, body: string}  $payload
     */
    public function send(string $deviceToken, array $payload): PushOutcome;
}
