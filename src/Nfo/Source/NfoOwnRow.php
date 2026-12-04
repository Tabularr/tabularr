<?php

declare(strict_types=1);

namespace App\Nfo\Source;

use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionRole;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Nfo\Writing\NfoTarget;

/**
 * What a file Tabularr wrote gives the merge, which is the last word and never an id: a value that no
 * source answers for any more. See docs/NFO_FILES.md "The loop".
 *
 * A file that is gone, or that somebody changed, gives nothing. A value gives way to the source it came
 * from once that source holds a row again, and one of a metadata provider is never given, because its
 * data may be kept only as long as it is fetched again.
 */
final class NfoOwnRow
{
    /** The source a merge explains such a value with. It ranks nowhere, so no order lists it. */
    public const string SOURCE = 'nfo_written';

    /** A file under `f` that is there as Tabularr wrote it, or one Tabularr filled tags into. */
    private const string THERE = 'f.deleted_at IS NULL AND ((f.written_hash IS NOT NULL AND f.content_hash = f.written_hash) OR f.filled_json IS NOT NULL)';

    /**
     * The canonical title fields, the column of the file's row, and the tag that held the value. No id
     * is among them.
     */
    public const array TITLE = [
        'title'              => ['title', 'title'],
        'release_date'       => ['release_date', 'premiered'],
        'release_year'       => ['year', 'year'],
        'status'             => ['status', 'status'],
        'duration'           => ['duration', 'runtime'],
        'certification'      => ['certifications_json', 'mpaa'],
        'genres_json'        => ['genres_json', 'genre'],
        'studio'             => ['studio', 'studio'],
        'rating_imdb'        => ['rating_imdb', 'rating:imdb'],
        'rating_tmdb'        => ['rating_tmdb', 'rating:themoviedb'],
        'rating_rt_critic'   => ['rating_rt_critic', 'rating:tomatometerallcritics'],
        'rating_rt_audience' => ['rating_rt_audience', 'rating:tomatometerallaudience'],
        'rating_metacritic'  => ['rating_metacritic', 'rating:metacritic'],
        'summary_id'         => ['summary_id', 'plot'],
        'tagline'            => ['tagline', 'tagline'],
        'original_title'     => ['original_title', 'originaltitle'],
        'countries_json'     => ['countries_json', 'country'],
        'collection'         => ['collection_title', 'set'],
        'artist'             => ['artist', 'albumArtistCredits'],
        'release_kind'       => ['album_type', 'type'],
    ];

    /** The tags of an `album.nfo` that are named otherwise than a movie's or a series'. */
    private const array ALBUM_TAGS = ['release_date' => 'releasedate', 'summary_id' => 'review', 'studio' => 'label'];

    public const array ENTRY = [
        'name'         => ['title', 'title'],
        'release_date' => ['release_date', 'aired'],
        'duration'     => ['duration', 'runtime'],
        'summary_id'   => ['summary_id', 'plot'],
    ];

    /** The tag of a season's field is followed by the season's number. */
    public const array VOLUME = [
        'name'       => ['title', 'namedseason:'],
        'summary_id' => ['summary_id', 'seasonplot:'],
    ];

    /**
     * The title fields with the tag each holds in a file of the title's kind.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function titleFields(?string $titleKind): array
    {
        if ($titleKind !== MediaKind::Music->titleKind()) {
            return self::TITLE;
        }
        $fields = self::TITLE;
        foreach (self::ALBUM_TAGS as $field => $tag) {
            $fields[$field][1] = $tag;
        }

        return $fields;
    }

    /**
     * The select columns and joins of the file of a title, an episode, or a season.
     *
     * @param 'nfo_titles'|'nfo_entries'|'nfo_volumes' $table
     * @param array<string, array{0: string, 1: string}> $fields one of the maps above
     * @param string $owns A code-built condition on the row, as `o`.
     * @return array{select: list<string>, join: string}
     */
    public static function sql(string $table, array $fields, string $owns): array
    {
        $select = ['own.id AS own_row_id', 'ownf.written_sources_json AS own_sources_json', 'ownf.filled_json AS own_filled_json', 'ownf.written_hash IS NOT NULL AS own_written'];
        if ($table !== 'nfo_titles') {
            $select[] = 'own.volume_number AS own_volume_number';
        }
        if ($table === 'nfo_entries') {
            $select[] = 'own.entry_number AS own_entry_number';
        }
        foreach ($fields as $field => [$column]) {
            $select[] = 'own.' . $column . ' AS own_' . $field;
        }
        $order = "f.written_hash IS NULL, substr(f.file_path, -10) = '/movie.nfo', f.file_path" . ($table === 'nfo_entries' ? ', o.position' : '');

        return [
            'select' => $select,
            'join'   => "\n                LEFT JOIN " . $table . ' own ON own.id = (SELECT o.id FROM ' . $table . ' o JOIN nfo_files f ON f.id = o.nfo_file_id'
                . ' WHERE ' . $owns . ' AND ' . self::THERE . ' ORDER BY ' . $order . ' LIMIT 1)'
                . "\n                LEFT JOIN nfo_files ownf ON ownf.id = own.nfo_file_id",
        ];
    }

    /**
     * A merge row whose `own_` fields hold only what the file may give.
     *
     * @param array<string, mixed> $row
     * @param array<string, array{0: string, 1: string}> $fields one of the maps above
     * @param list<string> $answering The sources that hold a row of it.
     * @return array<string, mixed>
     */
    public static function prepared(array $row, array $fields, array $answering): array
    {
        if (($row['own_row_id'] ?? null) === null) {
            return $row;
        }
        if ($fields === self::TITLE) {
            $fields = self::titleFields(self::text($row['title_kind'] ?? null));
        }
        $season = self::number($row['own_volume_number'] ?? null);
        $key = isset($fields['tagline']) || $fields === self::VOLUME ? '' : NfoTarget::keyOf($season, self::number($row['own_entry_number'] ?? null));
        $filled = array_key_exists('own_written', $row) && RowCast::int($row['own_written']) === 0;
        $recorded = is_string($row['own_sources_json'] ?? null) ? Json::decodeStored($row['own_sources_json'], $problem) : null;
        $sources = $filled
            ? NfoFilledMask::tags(['filled_json' => $row['own_filled_json'] ?? null, 'filled_key' => $key])
            : (is_array($recorded) && is_array($recorded[$key] ?? null) ? $recorded[$key] : []);
        foreach ($fields as $field => [, $tag]) {
            $name = $fields === self::VOLUME ? $tag . $season : $tag;
            $source = $sources[$name] ?? '';
            // A filled file gives its filled tags alone, and its other tags are the file's own.
            if (($filled && !isset($sources[$name])) || !self::mayGive(is_string($source) ? $source : '', $answering)) {
                $row['own_' . $field] = null;
            }
        }
        if (isset($row['own_status'])) {
            $row['own_status'] = NfoTitleValues::status(self::text($row['own_status']), self::text($row['title_kind'] ?? null) ?? '');
        }
        if (isset($row['own_release_kind'])) {
            $row['own_release_kind'] = NfoTitleValues::albumType(self::text($row['own_release_kind']));
        }
        if (isset($row['own_countries_json'])) {
            $row['own_countries_json'] = NfoTitleValues::countries(self::text($row['own_countries_json']));
        }
        if (isset($row['own_certification'])) {
            $row['own_certification'] = NfoTitleValues::certification(self::text($row['own_certification']), '');
        }

        return $row;
    }

    /** @param list<string> $answering */
    private static function mayGive(string $source, array $answering): bool
    {
        return !in_array($source, $answering, true) && !in_array($source, ConnectionRole::MetadataProvider->types(), true);
    }

    private static function text(mixed $value): ?string
    {
        return is_scalar($value) ? (string) $value : null;
    }

    private static function number(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
