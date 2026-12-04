<?php

declare(strict_types=1);

namespace App\Core\Lifecycle;

use App\Core\Process\ProcessBootLatch;

/**
 * Lets one process of a launch claim a key, so a condition that every process of one start
 * meets is reported by one of them.
 *
 * Every process of a launch inherits the same {@see LaunchId}: the web workers, the
 * background runner and every task worker. A claim records that id in a marker named for the
 * key, through {@see ProcessBootLatch::claimAs()}, and a later claim that finds the same id
 * has lost. A run with no launch id, such as `php -S` in development, claims every time,
 * because nothing says two of its processes belong to one start. A marker that cannot be
 * read or written claims too.
 */
final class LaunchLatch
{
    /** @param string $directory Where the markers live, under the data root's runtime directory. */
    public function __construct(
        private readonly string $directory,
    ) {}

    /** Whether this process is the first of the current launch to claim `$key`. */
    public function claim(string $key): bool
    {
        $launch = LaunchId::current();
        if ($launch === '') {
            return true;
        }

        return (new ProcessBootLatch($this->directory . '/' . sha1($key)))->claimAs($launch);
    }
}
