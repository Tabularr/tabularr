<?php

declare(strict_types=1);

namespace App\Library\Access;

use App\Core\Background\BackgroundDuty;
use App\Core\Models\Result;
use App\Core\Utils\MonotonicClock;

/**
 * Asks, when the background runner starts and every RECHECK_SECONDS after, whether each
 * configured library root exists.
 *
 * A missing root becomes a Status item through MissingLibraryRootHealthCheck, and the item
 * clears within one pass of the folder appearing, with no scan and no save. The question is a
 * stat, so the pass writes nothing into any library.
 * {@see LibraryRootWriteVerifier::recheckPresence()} does the work.
 */
final class LibraryRootPresenceDuty implements BackgroundDuty
{
    /** How often the roots are asked again. */
    public const int RECHECK_SECONDS = 60;

    /** The monotonic time of the last pass, and null before the first. */
    private ?float $lastTickAt = null;

    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        private readonly LibraryRootWriteVerifier $libraryRootWriteVerifier,
    ) {}

    public function name(): string
    {
        return 'library-root-presence';
    }

    public function secondsUntilNextTick(): int
    {
        if ($this->lastTickAt === null) {
            return 0;
        }

        return (int) ceil(max(0, self::RECHECK_SECONDS - ($this->monotonicClock->now() - $this->lastTickAt)));
    }

    /** @return Result<null> */
    public function tick(): Result
    {
        if ($this->secondsUntilNextTick() > 0) {
            return Result::success();
        }
        $this->lastTickAt = $this->monotonicClock->now();

        $this->libraryRootWriteVerifier->recheckPresence();

        return Result::success();
    }

    public function shutdown(): void
    {
        // Nothing is held between passes.
    }
}
