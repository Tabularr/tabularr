<?php

declare(strict_types=1);

namespace App\Core\Database;

/**
 * What became of the outgoing database just before a waiting restore lands over it.
 *
 * {@see SqliteFileSwap::applyPending()} gets it from its caller. A backup that was made is removed
 * again when the swap is then refused, because nothing was replaced.
 */
final readonly class OutgoingBackup
{
    /** What the report of a restore calls the backup of the database it replaced. */
    public const string REPORT_KEY = 'safety_backup_name';

    /**
     * @param string $path The backup file, or '' when none was made.
     * @param bool $keepsDatabase Whether the outgoing files are set aside beside the database
     *                            instead, because SQLite cannot copy them.
     */
    private function __construct(
        public string $path,
        public bool   $keepsDatabase,
    ) {}

    /** The backup as Settings → Backups names it, or '' when none was made. */
    public function name(): string
    {
        return $this->path === '' ? '' : (string) preg_replace('/\.db(\.gz)?$/', '', basename($this->path));
    }

    /** There is nothing to back up, or the user turned the backup off. */
    public static function notNeeded(): self
    {
        return new self('', false);
    }

    public static function at(string $path): self
    {
        return new self($path, false);
    }

    /** SQLite refuses the outgoing file, so the file itself is what is kept. */
    public static function keptAsFile(): self
    {
        return new self('', true);
    }
}
