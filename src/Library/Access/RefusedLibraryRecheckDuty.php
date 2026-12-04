<?php

declare(strict_types=1);

namespace App\Library\Access;

use App\Core\Background\BackgroundDuty;
use App\Core\Models\Result;
use App\Core\Utils\MonotonicClock;

/**
 * Probes again, when the background runner starts and every RECHECK_SECONDS after, each
 * library root the app last found it could not write.
 *
 * The fix for such a root is to give the service the folder's group and restart it, and a
 * restart starts this duty, so the Status row clears without a save of an unchanged path.
 * A root that still refuses writes takes no file, which is what makes a periodic probe of it
 * harmless. One that refuses only deletes takes a file a pass until its first is an hour old,
 * and none after. {@see LibraryRootWriteVerifier::recheckRefused()} does the work.
 */
final class RefusedLibraryRecheckDuty implements BackgroundDuty
{
    /** How often a refused root is tried again, for a fix that needs no restart. */
    private const int RECHECK_SECONDS = 600;

    /** The monotonic time of the last pass, and null before the first. */
    private ?float $lastTickAt = null;

    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        private readonly LibraryRootWriteVerifier $libraryRootWriteVerifier,
    ) {}

    public function name(): string
    {
        return 'library-write-recheck';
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

        $this->libraryRootWriteVerifier->recheckRefused();

        return Result::success();
    }

    public function shutdown(): void
    {
        // Nothing is held between passes.
    }
}
