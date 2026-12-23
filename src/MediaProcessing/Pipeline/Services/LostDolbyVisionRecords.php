<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Services;

use App\Core\Utils\PathNormalizer;

/**
 * The sources whose last copy into a MOV left their Dolby Vision record behind.
 *
 * {@see Mp4DolbyVision} notes a source here when it leaves the copy to FFmpeg's MOV writer, and the
 * batch processor takes the note once the file's work ends, so the file's row says that the record
 * was lost whichever task made the copy. A note is taken once, and {@see forgetAll()} drops the ones
 * nobody took, because one worker runs many batches.
 */
class LostDolbyVisionRecords
{
    /** @var array<string, true> */
    private array $sources = [];

    public function note(string $sourcePath): void
    {
        $this->sources[self::key($sourcePath)] = true;
    }

    /** Whether a copy of the file at `$sourcePath` lost its record, which is then forgotten. */
    public function take(string $sourcePath): bool
    {
        $key = self::key($sourcePath);
        $lost = isset($this->sources[$key]);
        unset($this->sources[$key]);

        return $lost;
    }

    public function forgetAll(): void
    {
        $this->sources = [];
    }

    private static function key(string $path): string
    {
        return PathNormalizer::onDiskKey(PathNormalizer::normalize($path));
    }
}
