<?php

declare(strict_types=1);

namespace App\Backup;

/**
 * What {@see WaitingCopy::make()} did: made the copy, found the database damaged, was refused by
 * SQLite, or could not make it for a reason a person can act on.
 */
final readonly class WaitingCopyOutcome
{
    private function __construct(
        /** The whole copy waiting beside the database, or '' when none was made. */
        public string $path,
        /** The backup folder the copy moves to. */
        public string $backupFolder,
        /** SQLite's finding when the copy failed its integrity check, or ''. */
        public string $damage,
        /** Why no copy was made, as a clause that follows "because", or ''. */
        public string $notTakenBecause,
        /** True when SQLite refused the copy, so the caller reads the connection's last error. */
        public bool   $refusedBySqlite,
    ) {}

    public static function madeAt(string $path, string $backupFolder): self
    {
        return new self($path, $backupFolder, '', '', false);
    }

    /** A copy already in the backup folder, so nothing moves it. */
    public static function placedAt(string $path): self
    {
        return new self($path, dirname($path), '', '', false);
    }

    public static function damaged(string $finding): self
    {
        return new self('', '', $finding, '', false);
    }

    public static function notTaken(string $because): self
    {
        return new self('', '', '', $because, false);
    }

    public static function refusedBySqlite(): self
    {
        return new self('', '', '', '', true);
    }
}
