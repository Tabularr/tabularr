<?php

declare(strict_types=1);

namespace App\Library\Rename;

/**
 * One file of a bulk rename batch, as {@see RenameRuleEngine::numberIndexes()} orders it.
 *
 * The season and episode come from the file's primary entry, and both are null for a file
 * that identity placed on no entry. The modified time is the file's `file_mtime`.
 */
final readonly class RenameNumberingFile
{
    public function __construct(
        public string $filename,
        public string $directory,
        public int    $modified,
        public ?int   $season,
        public ?int   $episode,
    ) {}

    /** Whether the file carries a season and an episode number to sort by. */
    public function hasEpisode(): bool
    {
        return $this->season !== null && $this->episode !== null;
    }
}
