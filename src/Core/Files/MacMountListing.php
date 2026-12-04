<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Core\Platform\HostPlatform;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;

/**
 * What `/sbin/mount` lists on a Mac, which has no `/proc/self/mounts`, for {@see MountTable}.
 *
 * `mount` with no arguments asks the kernel's list and none of the mounts, so a share that has
 * stopped answering is listed at once. Measured on macOS 27 on 2026-11-11, it answered while an
 * `ls` of a dropped SMB share blocked for ten minutes. Any other host answers an empty string,
 * and so does a run that fails, which the log records.
 */
final class MacMountListing
{
    private const string PROGRAM = '/sbin/mount';

    /** A listing is instant, so a run this long has hung and gives no table rather than a wait. */
    private const int TIMEOUT_SECONDS = 10;

    private readonly HostPlatform $platform;

    public function __construct(
        private readonly CommandRunner $runner,
        private readonly ResultHandler $resultHandler,
        ?HostPlatform $platform = null,
    ) {
        $this->platform = $platform ?? HostPlatform::current();
    }

    public function __invoke(): string
    {
        if ($this->platform !== HostPlatform::MacOs) {
            return '';
        }

        $result = $this->runner
            ->runWithTimeout(CommandLine::create(self::PROGRAM), self::TIMEOUT_SECONDS)
            ->log($this->resultHandler, __METHOD__);
        $listing = $result->isSuccess() ? $this->runner->stdout() : '';
        $this->runner->clearOutput();

        return $listing;
    }
}
