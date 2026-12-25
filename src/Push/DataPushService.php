<?php

declare(strict_types=1);

namespace Magna\MessageLite\Push;

use Magna\MessageLite\Contracts\DeviceTokenSource;
use Magna\MessageLite\Contracts\SendsDataMessages;

/**
 * Silent, high-priority data pushes to people's devices.
 *
 * Shares the token registry and the retirement rules with message pushes:
 * outcomes are recorded through the same DeviceTokenSource, so a gone token is
 * retired here exactly as it is there. Runs inline; dispatch it from a queued
 * job if the caller is a request.
 */
final class DataPushService
{
    public function __construct(
        private readonly SendsDataMessages $channel,
        private readonly DeviceTokenSource $tokens,
    ) {}

    /**
     * @param  list<string>  $userIds
     * @param  array<string, scalar|null>  $data
     * @return int devices the push service accepted the message for
     */
    public function sendToUsers(array $userIds, array $data, ?string $collapseKey = null, ?int $ttlSeconds = null): int
    {
        $delivered = 0;

        foreach ($this->tokens->tokensFor($userIds) as $deviceTokens) {
            foreach ($deviceTokens as $deviceToken) {
                $outcome = $this->channel->sendData($deviceToken, $data, $collapseKey, $ttlSeconds);
                $this->tokens->recordOutcome($deviceToken, $outcome);

                if ($outcome === PushOutcome::Delivered) {
                    $delivered++;
                }
            }
        }

        return $delivered;
    }
}
