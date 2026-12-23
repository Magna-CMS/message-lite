<?php

declare(strict_types=1);

namespace Magna\MessageLite\Push;

use Magna\Settings\Attributes\Secret;
use Magna\Settings\Settings;

/**
 * FCM credentials, held in the encrypted settings store — never in the repo.
 *
 * The path points at a Google service-account JSON on the server's disk; the
 * file itself is deployed by the operator and is not stored here.
 */
class MessageLitePushSettings extends Settings
{
    #[Secret]
    public ?string $service_account_path = null;
}
