<?php

declare(strict_types=1);

namespace App\Library\Checksums;

use App\Core\Models\WorkStop;

/**
 * How one read of a file may go: the most bytes it reads in a second, 0 for no limit, and the
 * questions it asks between two pieces of the file, whether to stop and where it has got to.
 */
final readonly class ChecksumReadLimits
{
    /**
     * @param \Closure(): ?WorkStop $stop answers what ends the read before the file does, such as
     *                                    a Stop or a time limit, or null while the read may go on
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
        return new self(0, static fn(): ?WorkStop => null, static function (int $done, int $total): void {});
    }
}
