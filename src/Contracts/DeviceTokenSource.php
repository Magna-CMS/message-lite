<?php

declare(strict_types=1);

namespace Magna\MessageLite\Contracts;

use Magna\MessageLite\Push\PushOutcome;

/**
 * Where push finds the devices to notify.
 *
 * The default reads this plugin's own registry (`message_lite_device_tokens`,
 * filled by `POST /device-tokens`). A host that already keeps device
 * registrations — a CRM app, say — binds its own implementation so one
 * registration serves both, without Message Lite knowing the host exists.
 */
interface DeviceTokenSource
{
    /**
     * Live (not stale) tokens for these users.
     *
     * @param  list<string>  $userIds
     * @return array<string, list<string>> user id => tokens; users with none are absent
     */
    public function tokensFor(array $userIds): array;

    /** Called after every send so the source can count failures and retire dead tokens. */
    public function recordOutcome(string $deviceToken, PushOutcome $outcome): void;
}
