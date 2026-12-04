<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Config\Model\MediaKind;
use App\Library\ValueObjects\EntryNumbers;

/**
 * The {@see MediaKindEntryParser} for each media kind, and the one place that says which kinds
 * read entries from a file name.
 *
 * A series name carries its season and episodes. A movie has no entries. Music identity comes
 * from the file's tags, which {@see \App\Library\Identity\MusicTagIdentityRefiner} reads,
 * because a name carries no album and cannot tell two albums' tracks apart in one folder. A path
 * with no kind reads nothing.
 */
class MediaKindEntryParsers
{
    public function __construct(
        private readonly SeriesEntryParser $seriesEntryParser,
    ) {}

    /** @param bool $quiet Whether a refused episode range goes unsaid, as {@see EpisodeParser::parse()} says. */
    public function parse(?MediaKind $kind, string $filePath, bool $quiet = false): EntryNumbers
    {
        $parser = match ($kind) {
            MediaKind::Series => $this->seriesEntryParser,
            MediaKind::Movie, MediaKind::Music, null => null,
        };

        return $parser?->parse($filePath, $quiet) ?? EntryNumbers::none();
    }
}
