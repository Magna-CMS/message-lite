<?php

declare(strict_types=1);

namespace Magna\MessageLite\Support;

use InvalidArgumentException;

/**
 * Validation for the host-owned `kind` and `metadata` of a message.
 */
final class MessageMeta
{
    public const MAX_METADATA_BYTES = 8192;

    public static function kind(?string $kind): ?string
    {
        if ($kind === null) {
            return null;
        }

        if (preg_match('/\A[a-z0-9_]{1,32}\z/', $kind) !== 1) {
            throw new InvalidArgumentException('A message kind is 1-32 characters of a-z, 0-9 and underscore.');
        }

        return $kind;
    }

    /**
     * @param  array<string, mixed>|null  $metadata
     * @return array<string, mixed>|null
     */
    public static function metadata(?array $metadata): ?array
    {
        if ($metadata === null) {
            return null;
        }

        $json = json_encode($metadata);

        if ($json === false) {
            throw new InvalidArgumentException('Message metadata must be JSON-encodable.');
        }

        if (strlen($json) > self::MAX_METADATA_BYTES) {
            throw new InvalidArgumentException('Message metadata is limited to '.self::MAX_METADATA_BYTES.' bytes of JSON.');
        }

        return $metadata;
    }
}
