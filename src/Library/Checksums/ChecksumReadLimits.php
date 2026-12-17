<?php

declare(strict_types=1);

namespace App\Library\Checksums;

/**
 * How one read of a file may go: the most bytes it reads in a second, 0 for no limit, and the
 * questions it asks between two pieces of the file, whether to stop and where it has got to.
 */
final readonly class ChecksumReadLimits
{
    /**
     * @param \Closure(): bool $stop answers true when the read should end before the file does,
     *                               as when a person stopped the run or its time limit passed
     * @param \Closure(int, int): void $progress takes the bytes read so far and the file's size
     */
    public function __construct(
        public int      $bytesPerSecond,
        public \Closure $stop,
        public \Closure $progress,
    ) {}

    /** No limit, no stop, and nobody listening, as a test reads a file. */
    public static function none(): self
    {
        return new self(0, static fn(): bool => false, static function (int $done, int $total): void {});
    }
}
