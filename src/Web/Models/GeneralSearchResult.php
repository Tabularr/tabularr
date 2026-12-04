<?php

declare(strict_types=1);

namespace App\Web\Models;

use App\Config\Model\MediaKind;
use App\Core\Utils\RowCast;
use App\MediaServer\MediaServerService;

/**
 * Typed read model for one cross-entity general-search hit.
 *
 * Every field here is a fact rather than a rendered line. `title` is the entity's own
 * name, `parentTitle` the show or album it belongs to, empty for a hit that is itself a
 * title, and `artist` the album artist. How those combine into the dropdown's two lines
 * is {@see \App\Web\Presenters\GeneralSearchResultPresenter}'s business.
 */
final readonly class GeneralSearchResult
{
    public function __construct(
        public string  $entityType,
        public int     $entityId,
        public ?int    $mediaTitleId,
        public string  $title,
        public string  $parentTitle,
        public string  $artist,
        public string  $titlePath,
        public ?int    $releaseYear,
        public ?string $tvdbId,
        public ?string $tmdbId,
        public ?string $imdbId,
        public ?int    $volumeNumber,
        public ?int    $entryNumber,
        public ?int    $servarrArtworkFlags = null,
        public bool    $servarrArtworkPresent = true,
        /**
         * Every media server as an artwork source, keyed by service value in catalog
         * order. An unlinked service reports absent with null flags. The map is empty when
         * the artwork lookup did not run, which leaves the media manager default to decide.
         *
         * @var array<string, array{present: bool, flags: int|null}>
         */
        public array   $mediaServerArtwork = [],
        /**
         * The library file this hit resolves to. It is set for a file, and for an entry,
         * meaning an episode or a track, which names a single file. Empty for every other
         * type, and for an entry whose file is not in the library.
         */
        public string  $libraryFilePath = '',
        /** The id of {@see self::$libraryFilePath}'s file, 0 when the hit names none. */
        public int     $libraryFileId = 0,
        /**
         * False when the hit has no live file behind it, such as a title whose files are
         * all gone, since media identity is durable and the row outlives them, or an
         * episode the library never got. Such a hit still navigates and still shows its
         * metadata panel, with an empty table under it, which is why the dropdown says so
         * up front. Unknown stays true, so a failed presence lookup cannot label the whole
         * library missing.
         */
        public bool    $inLibrary = true,
        /** The kind of the title a file hit belongs to, and null for every other hit. */
        public ?MediaKind $titleKind = null,
    ) {}

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            entityType : RowCast::string($row['entity_type'] ?? null),
            entityId   : RowCast::int($row['entity_id'] ?? null),
            mediaTitleId: RowCast::nullableInt($row['media_title_id'] ?? null),
            title      : RowCast::string($row['title'] ?? null),
            parentTitle: RowCast::string($row['parent_title'] ?? null),
            artist     : RowCast::string($row['artist'] ?? null),
            titlePath  : RowCast::string($row['title_path'] ?? null),
            releaseYear: RowCast::nullableInt($row['release_year'] ?? null),
            tvdbId     : RowCast::nullableString($row['tvdb_id'] ?? null),
            tmdbId     : RowCast::nullableString($row['tmdb_id'] ?? null),
            imdbId     : RowCast::nullableString($row['imdb_id'] ?? null),
            volumeNumber: RowCast::nullableInt($row['volume_number'] ?? null),
            entryNumber: RowCast::nullableInt($row['entry_number'] ?? null),
            servarrArtworkFlags: RowCast::nullableInt($row['servarr_artwork_flags'] ?? null),
            // The "unknown" fallback is spelled `1` rather than `true`. RowCast::bool
            // reads DB column values, so it accepts 1 and '1' and rejects anything
            // non-numeric, and a real PHP `true` lands in the reject branch as false.
            // Spelled `?? true` the default is dead, so a failed artwork lookup, which
            // GeneralSearchRepository swallows to keep search available, reports every
            // hit as having no artwork. That suppresses the proxy URL, and the dropdown
            // loses every poster instead of falling back to fetch-on-demand.
            servarrArtworkPresent: RowCast::bool($row['servarr_artwork_present'] ?? 1),
            mediaServerArtwork: self::mediaServerArtworkFromRow($row),
            libraryFilePath: RowCast::string($row['library_file_path'] ?? null),
            libraryFileId: RowCast::int($row['library_file_id'] ?? null),
            // Spelled `?? 1` rather than `?? true`, because RowCast::bool reads DB
            // column values and rejects a real PHP boolean, so `?? true` is a dead
            // default that reports every hit as absent.
            inLibrary: RowCast::bool($row['in_library'] ?? 1),
            titleKind: MediaKind::fromTitleKind(RowCast::string($row['title_kind'] ?? null)),
        );
    }

    /**
     * Reads the media server columns the artwork lookup adds. A row without them, because
     * the lookup failed or the hit has no title, yields an empty map.
     *
     * @param array<string, mixed> $row
     * @return array<string, array{present: bool, flags: int|null}>
     */
    private static function mediaServerArtworkFromRow(array $row): array
    {
        $artwork = [];
        foreach (MediaServerService::cases() as $service) {
            $presentKey = $service->value . '_artwork_present';
            if (!array_key_exists($presentKey, $row)) {
                continue;
            }
            $artwork[$service->value] = [
                'present' => RowCast::bool($row[$presentKey]),
                'flags' => RowCast::nullableInt($row[$service->value . '_artwork_flags'] ?? null),
            ];
        }

        return $artwork;
    }

    /**
     * Where the Media Table should navigate when this hit is opened.
     *
     * An entry and a file point at their own file. The browser retargets a file path to the
     * containing folder and auto-selects the row, so the user lands on the file and
     * its siblings. Everything else points at the title's folder. Expressing an entry as
     * a season and number filter would show the one file with the rest of the season
     * filtered away, which the user then has to dismantle by hand.
     */
    public function navigationPath(): string
    {
        return $this->libraryFilePath !== '' ? $this->libraryFilePath : $this->titlePath;
    }

    /**
     * Temporary media-table filters used when the user opens this hit.
     *
     * Only the two hit types that name no single folder are expressed as a filter, since
     * an artist spans albums and a person spans titles. Everything else, an episode or a
     * track included, navigates by path through {@see navigationPath()}, because a
     * filtered table hides the neighbors the user came to see.
     *
     * A non-empty list is also what tells the dropdown which action a row carries, so
     * this method is the single authority for "filter hit vs navigate hit".
     *
     * @return list<array{source: string, field: string, operator: string, values: list<string>}>
     */
    public function filterRules(): array
    {
        if ($this->entityType === 'artist') {
            return [[
                'source' => 'title',
                'field' => 'artist',
                'operator' => 'eq',
                'values' => [$this->title],
            ]];
        }

        if ($this->entityType === 'person') {
            return [[
                'source' => 'people',
                'field' => 'person',
                'operator' => 'eq',
                'values' => [$this->title],
            ]];
        }

        return [];
    }
}
