<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Models;

use App\Tasks\Batch\Results\FileReport;

/** Where a file of a run is now, when it moved before the run reached it, or why the run leaves it out. */
final readonly class FollowedFile
{
    private function __construct(
        /** The path the run knew the file by. */
        public string $from,
        /** Where the file is now, or '' for one the run leaves out. */
        public string $path,
        /** The library ID of the file at its new place, or 0 for one the run leaves out. */
        public int $mediaFileId,
        /** Why the run leaves the file out, or null when it works on the file at {@see $path}. */
        public ?FileReport $leftOut,
    ) {}

    public static function at(string $from, string $path, int $mediaFileId): self
    {
        return new self($from, $path, $mediaFileId, null);
    }

    public static function leftOut(string $from, FileReport $why): self
    {
        return new self($from, '', 0, $why);
    }
}
