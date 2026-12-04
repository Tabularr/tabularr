<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * What one pass of {@see FileTransfer}'s copy loop observed while the bytes went past.
 *
 * Everything here is computed during the copy rather than by re-reading the source, which
 * costs nothing because the loop had every byte in hand anyway. Only the destination is
 * re-read, and the windows bound that re-read to a few megabytes for a file of any size.
 *
 * @internal to {@see FileTransfer}.
 */
final readonly class StreamedCopyReadout
{
    /**
     * @param int                     $bytes            Bytes the writer reported it wrote.
     * @param int                     $sourceSizeBefore The source's size when the copy started.
     * @param list<array{int, int}>   $windows          `[offset, length]` of each sampled window.
     * @param list<string>            $windowHashes     The source's hash of each window, same order.
     * @param string|null             $fullHash         The source's hash of every byte, or null when
     *                                                  full-hash verification was not asked for.
     * @param FileStamp|null          $sourceBefore     The source as it was when the copy opened it,
     *                                                  or null when the system gave nothing to compare.
     */
    public function __construct(
        public int $bytes,
        public int $sourceSizeBefore,
        public array $windows,
        public array $windowHashes,
        public ?string $fullHash,
        public ?FileStamp $sourceBefore = null,
    ) {}
}
