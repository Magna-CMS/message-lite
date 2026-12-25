<?php

declare(strict_types=1);

namespace Magna\MessageLite\Contracts;

use Magna\MessageLite\Push\PushOutcome;

/**
 * A push transport that can also send silent, data-only messages.
 *
 * Separate from PushChannel so existing implementations keep working: a host
 * that wants wake-up pings (a sync nudge, say) binds this too, or relies on the
 * FCM implementation that ships by default. No visible notification is shown;
 * the app receives `$data` and decides what to do.
 */
interface SendsDataMessages
{
    /**
     * @param  array<string, scalar|null>  $data  delivered as string values
     * @param  string|null  $collapseKey  newer messages with the same key replace undelivered older ones
     * @param  int|null  $ttlSeconds  how long the push service may hold it for an offline device
     */
    public function sendData(string $deviceToken, array $data, ?string $collapseKey = null, ?int $ttlSeconds = null): PushOutcome;
}
