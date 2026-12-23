<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Services;

use App\Core\Utils\PathNormalizer;

/**
 * The sources whose copies into a MOV were left without their Dolby Vision record.
 *
 * {@see Mp4DolbyVision} notes a source here when it leaves the copy to FFmpeg's MOV writer, which
 * writes no record, and {@see MovCopyFinisher} settles the note once it has written the record into the
 * copy itself and read it back. A source that is not settled, or that lost the record of one copy, such as
 * one part of a split, counts as lost, so a copy nobody finished is never taken for whole. The batch
 * processor takes the note once the file's work ends, so the file's row says that the record was lost
 * whichever task made the copy. A note is taken once, and {@see forgetAll()} drops the ones nobody
 * took, because one worker runs many batches.
 */
class LostDolbyVisionRecords
{
    private const string OWED = 'owed';

    private const string SETTLED = 'settled';

    private const string LOST = 'lost';

    /** @var array<string, self::*> */
    private array $sources = [];

    /** Says that a copy of the source is written without its record. */
    public function note(string $sourcePath): void
    {
        $this->set($sourcePath, self::OWED);
    }

    /** Whether a copy of the source was written without its record since the last note was taken. */
    public function owes(string $sourcePath): bool
    {
        return isset($this->sources[self::key($sourcePath)]);
    }

    /** Says that the copy noted last holds its record now. */
    public function settle(string $sourcePath): void
    {
        $this->set($sourcePath, self::SETTLED);
    }

    /** Says that a copy of the source is without its record for good. */
    public function lose(string $sourcePath): void
    {
        $this->set($sourcePath, self::LOST);
    }

    /** Whether a copy of the file at `$sourcePath` lost its record, which is then forgotten. */
    public function take(string $sourcePath): bool
    {
        $key = self::key($sourcePath);
        $lost = ($this->sources[$key] ?? self::SETTLED) !== self::SETTLED;
        unset($this->sources[$key]);

        return $lost;
    }

    public function forgetAll(): void
    {
        $this->sources = [];
    }

    /** @param self::* $state */
    private function set(string $sourcePath, string $state): void
    {
        $key = self::key($sourcePath);
        if (($this->sources[$key] ?? null) !== self::LOST) {
            $this->sources[$key] = $state;
        }
    }

    private static function key(string $path): string
    {
        return PathNormalizer::onDiskKey(PathNormalizer::normalize($path));
    }
}
