<?php

declare(strict_types=1);

namespace App\MediaServer\Plexmatch;

use App\Core\Utils\RowCast;

/** One series as the library and its metadata providers know it. */
final readonly class PlexmatchSeries
{
    public function __construct(
        public int $id,
        public string $title,
        public string $titlePath,
        public bool $ended,
        /** Whether the files fit TMDB's order the provider's rows hold, or null when that is not known. */
        public ?bool $tmdbFits,
        /** Whether that order is Aired. */
        public bool $tmdbAired,
        /** Whether the files fit TheTVDB's Aired order. */
        public bool $tvdbAiredFits,
        /**
         * How many of its files each media server showed as the wrong episode or as no episode at
         * its last sync, by the key of the server's connection.
         *
         * @var array<string, int>
         */
        public array $shownWrong = [],
        /**
         * How many of its other files each media server holds that Tabularr cannot tell, because no
         * match proves which episode the file holds, by the key of the server's connection.
         *
         * @var array<string, int>
         */
        public array $notKnown = [],
        /**
         * Whether no metadata provider holds a row for it, not even a failed one, so no library scan
         * has read it, as when Sonarr just imported it. See {@see \App\Library\Scanner\NewTitleReads}.
         */
        public bool $readByNoScan = false,
    ) {}

    /**
     * @param array<string, int> $shownWrong
     * @param array<string, int> $notKnown
     */
    public function withShownWrong(array $shownWrong, array $notKnown = []): self
    {
        return clone($this, ['shownWrong' => $shownWrong, 'notKnown' => $notKnown]);
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $fit = RowCast::nullableInt($row['tmdb_fit'] ?? null);

        return new self(
            RowCast::int($row['id'] ?? null),
            RowCast::string($row['title'] ?? null),
            RowCast::string($row['title_path'] ?? null),
            RowCast::string($row['status'] ?? null) === 'ended',
            $fit === null ? null : $fit === 1,
            RowCast::string($row['tmdb_order'] ?? null) === 'aired',
            RowCast::int($row['tvdb_fit'] ?? null) === 1 && RowCast::string($row['tvdb_order'] ?? null) === 'aired',
            readByNoScan: RowCast::int($row['read_by_no_scan'] ?? null) === 1,
        );
    }
}
