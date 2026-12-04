<?php

declare(strict_types=1);

namespace App\Web\Services;

/** What {@see DatabaseRecoveryCodes::verifyCode()} made of a typed recovery code. */
enum RecoveryCodeVerdict
{
    case Accepted;

    /** Wrong, and counted toward the cap. */
    case Wrong;

    /** Wrong, and the cap was reached, so the code in the file is a new one. */
    case Replaced;
}
