<?php

declare(strict_types=1);

namespace App\MediaManager\Models;

/**
 * What a rename run does to one file of a title its media manager holds.
 *
 * A rename carries the media manager's file id and the path the file moves to. A skip carries the reason the
 * suggestion cannot be trusted for this file. Both paths are the app's own. A rename the app writes itself, as a
 * name that keeps the file's part ending, which the media manager leaves out, carries `$writtenByApp`, and so does
 * a file the media manager does not manage, whose file id is 0.
 */
final readonly class MediaManagerFileRename
{
    private function __construct(
        public int     $fileId,
        public string  $oldPath,
        public string  $newPath,
        public ?string $skipReason,
        public bool    $leavesTitleFolder = false,
        public bool    $writtenByApp = false,
    ) {}

    public static function rename(int $fileId, string $oldPath, string $newPath): self
    {
        return new self($fileId, $oldPath, $newPath, null);
    }

    /** A rename to a name the media manager does not give, which the app writes, as a name with a part ending. */
    public static function byApp(int $fileId, string $oldPath, string $newPath): self
    {
        return new self($fileId, $oldPath, $newPath, null, false, true);
    }

    public static function skip(int $fileId, string $oldPath, string $reason): self
    {
        return new self($fileId, $oldPath, $oldPath, $reason);
    }

    /** A skip for a suggestion that names a path outside the title folder. */
    public static function leavesTitleFolder(int $fileId, string $oldPath, string $reason): self
    {
        return new self($fileId, $oldPath, $oldPath, $reason, true);
    }
}
