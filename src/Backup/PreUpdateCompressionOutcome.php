<?php

declare(strict_types=1);

namespace App\Backup;

/** What one pass of {@see PreUpdateBackupCompression::compressWaiting()} did with the copies it found. */
final readonly class PreUpdateCompressionOutcome
{
    public function __construct(
        /** The copies that are archives now. */
        public int $compressed,
        /** The copies that stay uncompressed, because their compression failed and the log says why. */
        public int $failed,
        /** The copies a stop left for the next run. */
        public int $notReached,
        /** The bytes of the plain copies that were compressed. */
        public int $bytesBefore,
        /** The bytes of the archives they became. */
        public int $bytesAfter,
    ) {}
}
