<?php

declare(strict_types=1);

namespace App\Core\Background;

use RuntimeException;

/**
 * A service a duty deferred, see {@see DeferredService}, could not be made when the duty first
 * needed it. {@see DeferredDuty} catches it, so only that duty fails, and it is made anew later.
 */
final class DutyServiceNotMade extends RuntimeException {}
