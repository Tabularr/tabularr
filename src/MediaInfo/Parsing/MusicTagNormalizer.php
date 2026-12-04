<?php

declare(strict_types=1);

namespace App\MediaInfo\Parsing;

use App\Core\Utils\Cast;
use App\MediaInfo\Models\MediaInfoMusic;

/**
 * Folds three MusicBrainz tag dialects onto one logical shape; see
 * docs/METADATA_SOURCES.md "Music tags". The dialects are Vorbis in upper case, such as
 * `MUSICBRAINZ_ALBUMID`, ID3, such as `MusicBrainz_Album_Id`, and Picard's down-converted
 * lower case, such as `musicbrainz_albumid`. Case-folding alone does not unify them, because
 * the Vorbis and ID3 spellings differ in their underscores, so every logical field lists
 * both lowercased spellings and they are matched case-insensitively.
 *
 * The same logical tag lives at the General track top level, as Album, Performer,
 * Track_Position and so on, and inside `general.extra`. This consumes both maps, and where a
 * value appears in both it merges and de-duplicates the values rather than letting one
 * shadow the other.
 *
 * The Picard tag-mapping appendix is the tag-name reference:
 * https://picard-docs.musicbrainz.org/en/appendices/tag_mapping.html.
 *
 * `musicbrainz_recording_id` stays NULL for a Picard-tagged MP3 library, and no spelling
 * added here changes that. Picard writes the recording MBID into ID3's UFID frame, owner
 * `http://musicbrainz.org`, rather than a TXXX frame, and mediainfo does not surface UFID.
 * Measured 2026-08-12 by writing a UFID frame with mutagen and diffing the JSON: the value
 * appears under no key, top-level or `extra`. The TXXX spelling this class accepts covers
 * the taggers that emit one, and reaching a Picard MP3's recording id needs a different
 * reader rather than a different tag name. Vorbis and FLAC are unaffected, because their
 * `MUSICBRAINZ_TRACKID` is a plain comment field.
 */
final class MusicTagNormalizer
{
    /**
     * Single-value string columns, mapping a logical column to a list of lowercased source
     * spellings. `MUSICBRAINZ_TRACKID` is the recording id by Picard's convention rather
     * than the track id, which is `MUSICBRAINZ_RELEASETRACKID`.
     *
     * Every MusicBrainz field lists both dialect spellings, and
     * {@see \Tests\Unit\MediaInfo\Parsing\MusicTagDialectCoverageTest} fails the build when
     * one does not. A field listing one spelling makes its column unreachable, and the miss
     * is invisible to a passing test that feeds the spelling the code already knows, so the
     * pairs were checked against the MediaInfo CLI v23.11 on 2026-08-12:
     *
     *   ID3 (`extra`)              Vorbis (`extra`)
     *   MusicBrainz_Track_Id       MUSICBRAINZ_TRACKID              the recording id
     *   MusicBrainz_Disc_Id        MUSICBRAINZ_DISCID
     *   MusicBrainz_Album_Status   MUSICBRAINZ_ALBUMSTATUS
     *
     * @var array<string, list<string>>
     */
    private const array SINGLE_FIELDS = [
        'album'                          => ['album'],
        // General.Title and General.Track both carry the track name. Title wins when present,
        // and Track is the fallback for taggers that emit only one of the pair.
        'track_title'                    => ['title', 'track'],
        'work'                           => ['work'],
        'media'                          => ['media', 'media_type'],
        'script'                         => ['script'],
        'barcode'                        => ['barcode'],
        'catalog_number'                 => ['catalog_number', 'catalognumber', 'catalognum'],
        'disc_subtitle'                  => ['discsubtitle'],
        'acoustid_id'                    => ['acoustid_id'],
        'recorded_date'                  => ['recorded_date', 'date'],
        'original_released_date'         => ['original_released_date', 'originaldate'],
        'release_status'                 => ['releasestatus', 'musicbrainz_albumstatus', 'musicbrainz_album_status'],
        'release_country'                => ['releasecountry', 'musicbrainz_albumreleasecountry', 'musicbrainz_album_release_country'],
        'release_type'                   => ['releasetype', 'musicbrainz_albumtype', 'musicbrainz_album_type'],
        'cover_type'                     => ['cover_type', 'covertype'],
        'cover_mime'                     => ['cover_mime', 'covermime'],
        'musicbrainz_artist_id'          => ['musicbrainz_artistid', 'musicbrainz_artist_id'],
        'musicbrainz_album_artist_id'    => ['musicbrainz_albumartistid', 'musicbrainz_album_artist_id'],
        'musicbrainz_release_id'         => ['musicbrainz_albumid', 'musicbrainz_album_id'],
        'musicbrainz_release_group_id'   => ['musicbrainz_releasegroupid', 'musicbrainz_release_group_id'],
        // `musicbrainz_track_id` here is not this table's own `musicbrainz_track_id` column.
        // It is the ID3 spelling of Picard's MUSICBRAINZ_TRACKID, which carries the recording
        // id. One dialect's tag name collides with another column's name.
        'musicbrainz_recording_id'       => ['musicbrainz_trackid', 'musicbrainz_track_id'],
        'musicbrainz_track_id'           => ['musicbrainz_releasetrackid', 'musicbrainz_release_track_id'],
        'musicbrainz_work_id'            => ['musicbrainz_workid', 'musicbrainz_work_id'],
        'musicbrainz_disc_id'            => ['musicbrainz_discid', 'musicbrainz_disc_id'],
        'musicbrainz_original_artist_id' => ['musicbrainz_originalartistid', 'musicbrainz_original_artist_id'],
        'musicbrainz_original_album_id'  => ['musicbrainz_originalalbumid', 'musicbrainz_original_album_id'],
    ];

    /**
     * Multi-value string columns, split, merged and de-duplicated across every spelling and
     * both maps, then stored as the raw joined string for display fidelity. The people
     * pipeline re-splits them for routing.
     *
     * @var array<string, list<string>>
     */
    private const array MULTI_FIELDS = [
        'album_performer'      => ['album_performer', 'albumartist', 'album_artist'],
        'album_performer_sort' => ['album_performer_sort', 'albumartistsort', 'album_artist_sort'],
        'performer'            => ['performer', 'artist'],
        'performer_sort'       => ['performer_sort', 'artistsort', 'artist_sort'],
        'composer'             => ['composer'],
        'composer_sort'        => ['composer_sort', 'composersort'],
        'conductor'            => ['conductor'],
        'lyricist'             => ['lyricist'],
        'arranger'             => ['arranger'],
        'producer'             => ['producer'],
        'mixer'                => ['mixer'],
        'remixer'              => ['remixer', 'remixedby'],
        'label'                => ['label', 'publisher'],
        'genre'                => ['genre'],
        'isrc'                 => ['isrc'],
    ];

    /**
     * Any one of these logical fields marks a file as music-tagged, so a video's
     * General.Title alone never spawns a mediainfo_music_tags row.
     *
     * @var list<string>
     */
    private const array MUSIC_SIGNAL_FIELDS = [
        'album', 'album_performer', 'performer', 'isrc', 'work', 'barcode', 'catalog_number',
        'musicbrainz_artist_id', 'musicbrainz_release_id', 'musicbrainz_recording_id',
        'musicbrainz_track_id', 'musicbrainz_release_group_id',
    ];

    /**
     * Top-level General field names routed to `mediainfo_music_tags` columns. They are excluded
     * from `misc` because they land elsewhere rather than because they are ignored; see the
     * popularity-radar contract in section 1.1. mediainfo General exposes several hundred
     * fields with no column, and these route to the music satellite. `misc` still catches any
     * music field this list misses, which is the radar behavior.
     *
     * @var list<string>
     */
    public const array ROUTED_TO_MUSIC_FIELDS = [
        'Album', 'Album_Performer', 'Album_Performer_Sort', 'Performer_Sort',
        'Track', 'Track_Position', 'Track_Position_Total',
        'Part', 'Part_Position', 'Part_Position_Total',
        'Recorded_Date', 'Original_Released_Date', 'Original_Released_Year',
        'Composer_Sort',
        'Genre', 'ISRC', 'BarCode', 'Barcode', 'CatalogNumber', 'Catalog_Number',
        'Label', 'Publisher', 'Work', 'Media', 'Script',
        'ReleaseStatus', 'ReleaseCountry', 'ReleaseType',
        'Cover', 'Cover_Type', 'Cover_Mime', 'Cover_Description',
        'DiscSubtitle', 'Acoustid_Id', 'ACOUSTID_ID',
    ];

    /**
     * Top-level General people field names routed to the people pipeline. They are excluded
     * from `misc`, and only for files that produced a mediainfo_music_tags row, because they land
     * in mediainfo_music_tags columns and then in the `media_*_people` tables rather than because
     * they are ignored.
     *
     * Only the roles the pipeline persists belong here, which are the normalizer's
     * MULTI_FIELDS capture plus PeopleCreditRouter::ENTRY_ROLE_COLUMNS. The other credit
     * roles, such as Actor, Director, MasteredBy and MusicBy, are not listed,
     * because nothing routes those and excluding them would drop data, which the radar
     * contract forbids. They stay in `misc`, whose popularity counts say whether routing them
     * is worthwhile.
     *
     * @var list<string>
     */
    public const array ROUTED_TO_PEOPLE_FIELDS = [
        'Performer', 'Composer', 'Conductor', 'Lyricist', 'Arranger', 'Producer',
        'Mixer', 'Remixer', 'RemixedBy',
    ];

    /**
     * Ignored fields, kept out of `misc` because they are unnecessary rather than because
     * they route elsewhere. They are the acoustic fingerprints, about 3 KB across 300k files,
     * so about 1 GB of unqueryable blob. This is the one category exempt from the popularity
     * radar. The fingerprint usually lives in `extra`, and {@see MediaInfoJsonParser} strips
     * it there too.
     *
     * @var list<string>
     */
    public const array TRULY_IGNORED_FIELDS = [
        'Acoustid_Fingerprint', 'ACOUSTID_FINGERPRINT',
    ];

    /**
     * Extra-map keys that carry an acoustic fingerprint, matched case-insensitively and
     * stripped from the stored `extra` JSON. It is the one field dropped rather than routed.
     *
     * @var list<string>
     */
    public const array FINGERPRINT_EXTRA_KEYS = [
        'acoustid_fingerprint', 'fingerprint',
    ];

    /**
     * Builds the music satellite row from the General track's top-level array and its extra
     * map, or null when the file carries no music tags.
     *
     * @param array<string, mixed> $topLevel
     * @param array<string, mixed> $extra
     */
    public function normalize(array $topLevel, array $extra, int $mediaFileId): ?MediaInfoMusic
    {
        $index = $this->buildIndex($topLevel, $extra);

        // Positions arrive as "5" or as a combined "5/12" in the Vorbis TRACKNUMBER style.
        // The "/total" tail folds into the total column when the totals are not tagged
        // separately.
        [$trackPos, $trackTotal] = $this->position($index, ['track_position', 'tracknumber'], ['track_position_total', 'totaltracks']);
        [$partPos, $partTotal] = $this->position($index, ['part_position', 'part', 'discnumber'], ['part_position_total', 'totaldiscs']);
        $originalReleasedDate = $this->single($index, 'original_released_date');

        $music = new MediaInfoMusic(
            mediaFileId                : $mediaFileId,
            album                      : $this->single($index, 'album'),
            albumPerformer             : $this->multi($index, 'album_performer'),
            albumPerformerSort         : $this->multi($index, 'album_performer_sort'),
            trackTitle                 : $this->single($index, 'track_title'),
            trackPosition              : $trackPos,
            trackPositionTotal         : $trackTotal,
            partPosition               : $partPos,
            partPositionTotal          : $partTotal,
            performer                  : $this->multi($index, 'performer'),
            performerSort              : $this->multi($index, 'performer_sort'),
            composer                   : $this->multi($index, 'composer'),
            composerSort               : $this->multi($index, 'composer_sort'),
            conductor                  : $this->multi($index, 'conductor'),
            lyricist                   : $this->multi($index, 'lyricist'),
            arranger                   : $this->multi($index, 'arranger'),
            producer                   : $this->multi($index, 'producer'),
            mixer                      : $this->multi($index, 'mixer'),
            remixer                    : $this->multi($index, 'remixer'),
            label                      : $this->multi($index, 'label'),
            genre                      : $this->multi($index, 'genre'),
            recordedDate               : $this->single($index, 'recorded_date'),
            originalReleasedDate       : $originalReleasedDate,
            originalYear               : $this->originalYear($index, $originalReleasedDate),
            work                       : $this->single($index, 'work'),
            isrc                       : $this->multi($index, 'isrc'),
            barcode                    : $this->single($index, 'barcode'),
            catalogNumber              : $this->single($index, 'catalog_number'),
            media                      : $this->single($index, 'media'),
            script                     : $this->single($index, 'script'),
            releaseStatus              : $this->single($index, 'release_status'),
            releaseCountry             : $this->single($index, 'release_country'),
            releaseType                : $this->releaseType($index),
            cover                      : $this->cover($index),
            coverType                  : $this->single($index, 'cover_type'),
            coverMime                  : $this->single($index, 'cover_mime'),
            musicbrainzArtistId        : $this->single($index, 'musicbrainz_artist_id'),
            musicbrainzAlbumArtistId   : $this->single($index, 'musicbrainz_album_artist_id'),
            musicbrainzReleaseId       : $this->single($index, 'musicbrainz_release_id'),
            musicbrainzReleaseGroupId  : $this->single($index, 'musicbrainz_release_group_id'),
            musicbrainzRecordingId     : $this->single($index, 'musicbrainz_recording_id'),
            musicbrainzTrackId         : $this->single($index, 'musicbrainz_track_id'),
            musicbrainzWorkId          : $this->single($index, 'musicbrainz_work_id'),
            musicbrainzDiscId          : $this->single($index, 'musicbrainz_disc_id'),
            musicbrainzOriginalArtistId: $this->single($index, 'musicbrainz_original_artist_id'),
            musicbrainzOriginalAlbumId : $this->single($index, 'musicbrainz_original_album_id'),
            discSubtitle               : $this->single($index, 'disc_subtitle'),
            acoustidId                 : $this->single($index, 'acoustid_id'),
        );

        return $this->hasMusicSignal($music) ? $music : null;
    }

    /**
     * The release type in the closed vocabulary of {@see ReleaseKindVocabulary}. Tag dialects
     * write `album` or `ep` where Lidarr reports `Album` or `EP`, and a joined value such as
     * `album / compilation` keeps its primary type. Both sources merge into
     * `media_title_details.release_kind`, so one value never splits the filter into two buckets.
     *
     * @param array<string, list<string>> $index
     */
    private function releaseType(array $index): ?string
    {
        return ReleaseKindVocabulary::canonical($this->single($index, 'release_type'));
    }

    private function hasMusicSignal(MediaInfoMusic $music): bool
    {
        $map = [
            'album' => $music->album,
            'album_performer' => $music->albumPerformer,
            'performer' => $music->performer,
            'isrc' => $music->isrc,
            'work' => $music->work,
            'barcode' => $music->barcode,
            'catalog_number' => $music->catalogNumber,
            'musicbrainz_artist_id' => $music->musicbrainzArtistId,
            'musicbrainz_release_id' => $music->musicbrainzReleaseId,
            'musicbrainz_recording_id' => $music->musicbrainzRecordingId,
            'musicbrainz_track_id' => $music->musicbrainzTrackId,
            'musicbrainz_release_group_id' => $music->musicbrainzReleaseGroupId,
        ];
        foreach (self::MUSIC_SIGNAL_FIELDS as $field) {
            if (($map[$field] ?? null) !== null) {
                return true;
            }
        }
        // A bare track position on its own is also a music signal.
        return $music->trackPosition !== null;
    }

    /**
     * A case-insensitive multimap from a lowercased key to the list of raw string values
     * collected from the top-level track and the extra map, so a field present in both is
     * merged rather than shadowed.
     *
     * @param array<string, mixed> $topLevel
     * @param array<string, mixed> $extra
     * @return array<string, list<string>>
     */
    private function buildIndex(array $topLevel, array $extra): array
    {
        $index = [];
        foreach ([$topLevel, $extra] as $map) {
            foreach ($map as $key => $value) {
                if (!is_string($key) || $key === '' || is_array($value)) {
                    // The nested `extra` sub-array and any other structured value are
                    // skipped, because only scalar tag values are indexable.
                    continue;
                }
                $string = trim(Cast::toString($value));
                if ($string === '') {
                    continue;
                }
                $index[strtolower($key)][] = $string;
            }
        }

        return $index;
    }

    /**
     * Resolves a single-value column by its logical name, looked up in SINGLE_FIELDS.
     *
     * @param array<string, list<string>> $index
     */
    private function single(array $index, string $column): ?string
    {
        return $this->resolveSingle($index, self::SINGLE_FIELDS[$column] ?? []);
    }

    /**
     * Resolves a multi-value column by its logical name, looked up in MULTI_FIELDS.
     *
     * @param array<string, list<string>> $index
     */
    private function multi(array $index, string $column): ?string
    {
        return $this->resolveMulti($index, self::MULTI_FIELDS[$column] ?? []);
    }

    /**
     * @param array<string, list<string>> $index
     * @param list<string> $spellings
     */
    private function resolveSingle(array $index, array $spellings): ?string
    {
        foreach ($spellings as $spelling) {
            foreach ($index[$spelling] ?? [] as $value) {
                if ($value !== '') {
                    return $value;
                }
            }
        }

        return null;
    }

    /**
     * Collects every raw value across all spellings and both maps. One distinct value is
     * stored verbatim for fidelity, and several are split, merged, de-duplicated and
     * re-joined with "; ".
     *
     * @param array<string, list<string>> $index
     * @param list<string> $spellings
     */
    private function resolveMulti(array $index, array $spellings): ?string
    {
        $raws = [];
        foreach ($spellings as $spelling) {
            foreach ($index[$spelling] ?? [] as $value) {
                if ($value !== '' && !in_array($value, $raws, true)) {
                    $raws[] = $value;
                }
            }
        }
        if ($raws === []) {
            return null;
        }
        if (count($raws) === 1) {
            return $raws[0];
        }

        $parts = [];
        foreach ($raws as $raw) {
            foreach (MultiValueSplitter::split($raw) as $part) {
                if (!in_array($part, $parts, true)) {
                    $parts[] = $part;
                }
            }
        }

        return $parts === [] ? null : implode('; ', $parts);
    }

    /**
     * Resolves a position column and its total, folding a combined "N/M" value into the
     * total when no dedicated total tag is present.
     *
     * @param array<string, list<string>> $index
     * @param list<string> $positionSpellings
     * @param list<string> $totalSpellings
     * @return array{0: int|null, 1: int|null}
     */
    private function position(array $index, array $positionSpellings, array $totalSpellings): array
    {
        $rawPosition = $this->resolveSingle($index, $positionSpellings);
        $rawTotal = $this->resolveSingle($index, $totalSpellings);

        $position = $this->leadingInt($rawPosition);
        $total = $this->leadingInt($rawTotal);

        if ($total === null && $rawPosition !== null && str_contains($rawPosition, '/')) {
            $tail = substr($rawPosition, strpos($rawPosition, '/') + 1);
            $total = $this->leadingInt($tail);
        }

        return [$position, $total];
    }

    private function leadingInt(?string $value): ?int
    {
        if ($value === null) {
            return null;
        }
        if (preg_match('/\d+/', $value, $m) === 1) {
            return (int) $m[0];
        }

        return null;
    }

    /**
     * @param array<string, list<string>> $index
     */
    private function originalYear(array $index, ?string $originalReleasedDate): ?int
    {
        $rawYear = $this->resolveSingle($index, ['original_year', 'originalyear', 'original_released_year']);
        $year = $this->leadingInt($rawYear);
        if ($year !== null) {
            return $year;
        }
        // Falls back to the leading year of the original release date, such as "1997-05-06".
        return $this->leadingInt($originalReleasedDate);
    }

    /**
     * @param array<string, list<string>> $index
     */
    private function cover(array $index): ?int
    {
        $raw = $this->resolveSingle($index, ['cover']);
        if ($raw === null) {
            return null;
        }
        $normalized = strtolower($raw);

        return in_array($normalized, ['yes', '1', 'true'], true) ? 1 : 0;
    }
}
