<?php

declare(strict_types=1);

namespace Magna\MessageLite\Push;

enum PushOutcome: string
{
    /** Accepted by the push service. */
    case Delivered = 'delivered';

    /** A transient or unknown failure. Counts toward retiring the token. */
    case Failed = 'failed';

    /** The push service says this token is gone for good. Retired at once. */
    case InvalidToken = 'invalid_token';
}
