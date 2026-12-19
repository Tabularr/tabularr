<?php

declare(strict_types=1);

namespace App\MediaInfo\Models;

use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/**
 * The `mediainfo_music_tags` satellite row, one per tagged audio file; see
 * docs/METADATA_SOURCES.md "Music tags". It mirrors {@see MediaInfoGeneral} in shape, being a
 * readonly value object with {@see fromRow()} for hydration, and the parse-side factory is
 * {@see \App\MediaInfo\Parsing\MusicTagNormalizer}.
 *
 * Multi-value columns such as performer, composer, genre and isrc carry the raw joined
 * string for display fidelity. The split values feed the people and genre routing rather
 * than this table.
 */
final readonly class MediaInfoMusic
{
    public function __construct(
        public int     $mediaFileId = 0,
        public ?string $album = null,
        public ?string $albumPerformer = null,
        public ?string $albumPerformerSort = null,
        public ?string $trackTitle = null,
        public ?int    $trackPosition = null,
        public ?int    $trackPositionTotal = null,
        public ?int    $partPosition = null,
        public ?int    $partPositionTotal = null,
        public ?string $performer = null,
        public ?string $performerSort = null,
        public ?string $composer = null,
        public ?string $composerSort = null,
        public ?string $conductor = null,
        public ?string $lyricist = null,
        public ?string $arranger = null,
        public ?string $producer = null,
        public ?string $mixer = null,
        public ?string $remixer = null,
        public ?string $label = null,
        public ?string $genre = null,
        public ?string $recordedDate = null,
        public ?string $originalReleasedDate = null,
        public ?int    $originalYear = null,
        public ?string $work = null,
        public ?string $isrc = null,
        public ?string $barcode = null,
        public ?string $catalogNumber = null,
        public ?string $media = null,
        public ?string $script = null,
        public ?string $releaseStatus = null,
        public ?string $releaseCountry = null,
        public ?string $releaseType = null,
        public ?int    $cover = null,
        public ?string $coverType = null,
        public ?string $coverMime = null,
        public ?string $musicbrainzArtistId = null,
        public ?string $musicbrainzAlbumArtistId = null,
        public ?string $musicbrainzReleaseId = null,
        public ?string $musicbrainzReleaseGroupId = null,
        public ?string $musicbrainzRecordingId = null,
        public ?string $musicbrainzTrackId = null,
        public ?string $musicbrainzWorkId = null,
        public ?string $musicbrainzDiscId = null,
        public ?string $musicbrainzOriginalArtistId = null,
        public ?string $musicbrainzOriginalAlbumId = null,
        public ?string $discSubtitle = null,
        public ?string $acoustidId = null,
        public ?int    $id = null,
        public ?string $createdAt = null,
        public ?string $updatedAt = null,
        /**
         * The music tags MediaInfo gave, each lowercased tag name the rules read with its values,
         * from which {@see \App\MediaInfo\MediaInfoDerivation} works the columns out again when
         * a rule changes. Empty for a row stored before Tabularr kept them.
         *
         * @var array<string, list<string>>
         */
        public array $given = [],
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            mediaFileId                : RowCast::int($row['media_file_id'] ?? null),
            album                      : RowCast::nullableString($row['album'] ?? null),
            albumPerformer             : RowCast::nullableString($row['album_performer'] ?? null),
            albumPerformerSort         : RowCast::nullableString($row['album_performer_sort'] ?? null),
            trackTitle                 : RowCast::nullableString($row['track_title'] ?? null),
            trackPosition              : RowCast::nullableInt($row['track_position'] ?? null),
            trackPositionTotal         : RowCast::nullableInt($row['track_position_total'] ?? null),
            partPosition               : RowCast::nullableInt($row['part_position'] ?? null),
            partPositionTotal          : RowCast::nullableInt($row['part_position_total'] ?? null),
            performer                  : RowCast::nullableString($row['performer'] ?? null),
            performerSort              : RowCast::nullableString($row['performer_sort'] ?? null),
            composer                   : RowCast::nullableString($row['composer'] ?? null),
            composerSort               : RowCast::nullableString($row['composer_sort'] ?? null),
            conductor                  : RowCast::nullableString($row['conductor'] ?? null),
            lyricist                   : RowCast::nullableString($row['lyricist'] ?? null),
            arranger                   : RowCast::nullableString($row['arranger'] ?? null),
            producer                   : RowCast::nullableString($row['producer'] ?? null),
            mixer                      : RowCast::nullableString($row['mixer'] ?? null),
            remixer                    : RowCast::nullableString($row['remixer'] ?? null),
            label                      : RowCast::nullableString($row['label'] ?? null),
            genre                      : RowCast::nullableString($row['genre'] ?? null),
            recordedDate               : RowCast::nullableString($row['recorded_date'] ?? null),
            originalReleasedDate       : RowCast::nullableString($row['original_released_date'] ?? null),
            originalYear               : RowCast::nullableInt($row['original_year'] ?? null),
            work                       : RowCast::nullableString($row['work'] ?? null),
            isrc                       : RowCast::nullableString($row['isrc'] ?? null),
            barcode                    : RowCast::nullableString($row['barcode'] ?? null),
            catalogNumber              : RowCast::nullableString($row['catalog_number'] ?? null),
            media                      : RowCast::nullableString($row['media'] ?? null),
            script                     : RowCast::nullableString($row['script'] ?? null),
            releaseStatus              : RowCast::nullableString($row['release_status'] ?? null),
            releaseCountry             : RowCast::nullableString($row['release_country'] ?? null),
            releaseType                : RowCast::nullableString($row['release_type'] ?? null),
            cover                      : RowCast::nullableInt($row['cover'] ?? null),
            coverType                  : RowCast::nullableString($row['cover_type'] ?? null),
            coverMime                  : RowCast::nullableString($row['cover_mime'] ?? null),
            musicbrainzArtistId        : RowCast::nullableString($row['musicbrainz_artist_id'] ?? null),
            musicbrainzAlbumArtistId   : RowCast::nullableString($row['musicbrainz_album_artist_id'] ?? null),
            musicbrainzReleaseId       : RowCast::nullableString($row['musicbrainz_release_id'] ?? null),
            musicbrainzReleaseGroupId  : RowCast::nullableString($row['musicbrainz_release_group_id'] ?? null),
            musicbrainzRecordingId     : RowCast::nullableString($row['musicbrainz_recording_id'] ?? null),
            musicbrainzTrackId         : RowCast::nullableString($row['musicbrainz_track_id'] ?? null),
            musicbrainzWorkId          : RowCast::nullableString($row['musicbrainz_work_id'] ?? null),
            musicbrainzDiscId          : RowCast::nullableString($row['musicbrainz_disc_id'] ?? null),
            musicbrainzOriginalArtistId: RowCast::nullableString($row['musicbrainz_original_artist_id'] ?? null),
            musicbrainzOriginalAlbumId : RowCast::nullableString($row['musicbrainz_original_album_id'] ?? null),
            discSubtitle               : RowCast::nullableString($row['disc_subtitle'] ?? null),
            acoustidId                 : RowCast::nullableString($row['acoustid_id'] ?? null),
            id                         : RowCast::nullableInt($row['id'] ?? null),
            createdAt                  : RowCast::nullableString($row['created_at'] ?? null),
            updatedAt                  : RowCast::nullableString($row['updated_at'] ?? null),
            given                      : self::givenOf($row['given_json'] ?? null),
        );
    }

    /**
     * The music tags MediaInfo gave as the row keeps them, every name with its values as text.
     *
     * @return array<string, list<string>>
     */
    private static function givenOf(mixed $json): array
    {
        $decoded = Json::decodeStoredArrayOrEmpty(RowCast::nullableString($json) ?? '');
        $given = [];
        foreach ($decoded as $name => $values) {
            if (is_string($name) && is_array($values)) {
                $given[$name] = array_values(array_map(static fn(mixed $value): string => RowCast::string($value), $values));
            }
        }

        return $given;
    }
}
