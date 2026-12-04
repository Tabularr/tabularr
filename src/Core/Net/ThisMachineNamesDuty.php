<?php

declare(strict_types=1);

namespace App\Core\Net;

use App\Core\Background\BackgroundDuty;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\MonotonicClock;
use Override;

/**
 * Asks the system's resolver for this computer's fully qualified name every five minutes, in the
 * background runner, and writes the answer to {@see ThisMachineNamesFile}, which every request reads.
 *
 * The two lookups wait for as long as the resolver does. Inside a request they held the web worker
 * that served it, and every page that worker would serve, once every five minutes in each worker, for
 * 10 s with a resolver that answered after 5 s and 8 s with one that never answered within its 8 s,
 * on a lab guest whose host name was missing from `/etc/hosts`. Here they hold only the runner, as a connection check
 * does. The first pass runs as the runner starts. A pass the resolver did not answer leaves the file
 * as it was, so a name found once stays in use while the resolver is away.
 */
final class ThisMachineNamesDuty implements BackgroundDuty
{
    /** How long one answer of the resolver is used before it is asked again. */
    private const float REFRESH_SECONDS = 300.0;

    private ?float $lastPass = null;

    /**
     * @param \Closure(): (list<string>|null) $resolve the names only the resolver gives, or null when it
     *        did not answer, {@see ThisMachineNames::readResolved()} outside tests
     */
    public function __construct(
        private readonly ThisMachineNamesFile $file,
        private readonly MonotonicClock $clock,
        private readonly \Closure $resolve,
    ) {}

    #[Override]
    public function name(): string
    {
        return 'this-machine-names';
    }

    #[Override]
    public function secondsUntilNextTick(): int
    {
        return $this->lastPass === null ? 0
            : max(0, (int) ceil(self::REFRESH_SECONDS - ($this->clock->now() - $this->lastPass)));
    }

    /** @return Result<null> */
    #[Override]
    public function tick(): Result
    {
        $now = $this->clock->now();
        if ($this->lastPass !== null && $now - $this->lastPass < self::REFRESH_SECONDS && $now >= $this->lastPass) {
            return Result::noOp();
        }
        $this->lastPass = $now;
        $names = ($this->resolve)();
        if ($names === null) {
            return Result::noOp();
        }

        return $this->file->write($names)
            ? Result::success('', LogLevel::Debug)
            : Result::fileSystemFailure('The names of this computer could not be written to ' . ThisMachineNamesFile::FILE_NAME . '.');
    }

    /** Nothing is held between passes. */
    #[Override]
    public function shutdown(): void {}
}
