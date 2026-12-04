<?php

declare(strict_types=1);

namespace App\Nfo\Storage;

use App\Core\Database\MainDatabase;
use App\Core\Database\SharedStrings;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Nfo\Reading\NfoBlock;
use App\Nfo\Reading\NfoCertification;
use App\Nfo\Reading\NfoDocument;
use App\Nfo\Reading\NfoIds;
use App\Nfo\Reading\NfoMusic;
use App\Nfo\Reading\NfoPerson;
use App\Nfo\Reading\NfoRoot;
use App\Nfo\Scan\NfoRole;

/**
 * Writes what one NFO file says into `nfo_titles`, `nfo_volumes`, `nfo_entries`, and `nfo_people`, in
 * place of what it said before. {@see NfoJoin} then says which title and episodes they belong to. Writes
 * run inside the caller's transaction.
 */
class NfoValueWriter
{
    private const float SECONDS_PER_MINUTE = 60.0;

    /** The columns of each table that say nothing of the file itself. */
    private const array NOT_VALUES = [
        'id', 'nfo_file_id', 'media_title_id', 'media_entry_id', 'is_winner', 'numbers_fit', 'id_conflict', 'speaks', 'season_title', 'season_summary_id',
        'created_at', 'updated_at',
    ];

    /**
     * The columns whose value a merge keeps once no source gives it, unless it knows that the source's
     * data went. An id that only an address comes to name is one that went.
     */
    private const array KEPT_COLUMNS = [
        'nfo_titles'  => [
            'title', 'year', 'tvdb_id', 'tmdb_id', 'imdb_id', 'tvmaze_id',
            'artist', 'album_type', 'musicbrainz_artist_id', 'musicbrainz_release_group_id', 'musicbrainz_release_id',
        ],
        'nfo_volumes' => ['title'],
        'nfo_entries' => ['volume_number', 'entry_number', 'title', 'release_date', 'duration'],
    ];

    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Makes the file's values the document's, and none for a document that holds none.
     *
     * @return Result<null>
     */
    public function replace(int $fileId, NfoRoot $expected, ?NfoDocument $document, string $now): Result
    {
        foreach (['nfo_titles', 'nfo_volumes', 'nfo_entries', 'nfo_people'] as $table) {
            $deleted = $this->runner->execute(
                'DELETE FROM ' . $table . ' WHERE nfo_file_id = :file',
                [':file' => [$fileId, SQLITE3_INTEGER]],
                'deleteNfoFileValues',
                LogCategory::forClass(self::class),
            );
            if ($deleted->isFailure()) {
                return $deleted;
            }
        }
        if ($document === null) {
            return Result::success('', LogLevel::Debug);
        }

        return match ($expected) {
            NfoRoot::Movie, NfoRoot::Show => $this->insertTitle($fileId, $document, $now),
            NfoRoot::Season => $this->insertSeason($fileId, $document->blocks[0] ?? null, $now),
            NfoRoot::Episode => $this->insertEpisodes($fileId, $document->blocks, $now),
            NfoRoot::Album => $this->insertAlbum($fileId, $document->blocks[0] ?? null, $now),
            NfoRoot::Artist => $this->insertArtist($fileId, $document->blocks[0] ?? null, $now),
        };
    }

    /**
     * What the file says as it is stored.
     *
     * @return Result<NfoHeldValues>
     */
    public function held(int $fileId): Result
    {
        $values = [];
        $kept = [];
        foreach (self::KEPT_COLUMNS as $table => $columns) {
            /* sql-identifier: a constant of this class */
            $rows = $this->runner->fetchAll('SELECT * FROM ' . $table . ' WHERE nfo_file_id = :file', [':file' => [$fileId, SQLITE3_INTEGER]], 'heldNfoValues', LogCategory::forClass(self::class));
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $addresses = Json::decodeArrayOrEmpty(RowCast::string($row['address_ids_json'] ?? null));
                $place = $table . ':' . RowCast::string($row['position'] ?? $row['volume_number'] ?? null) . ':';
                foreach (array_diff_key($row, array_flip(self::NOT_VALUES)) as $column => $value) {
                    $values[$place . $column] = is_scalar($value) ? $value : null;
                    if (is_scalar($value) && in_array($column, $columns, true) && !in_array(substr($column, 0, -strlen('_id')), $addresses, true)) {
                        $kept[$place . $column] = $value;
                    }
                }
            }
        }
        ksort($values);

        return Result::successWithObject(new NfoHeldValues($values, $kept), '', LogLevel::Debug);
    }

    /** @return Result<null> */
    private function insertTitle(int $fileId, NfoDocument $document, string $now): Result
    {
        $block = $document->blocks[0] ?? null;
        $shared = $this->sharedValues($block, ($block->ids ?? new NfoIds())->combinedWith($document->addressIds));
        if ($shared->isFailure()) {
            return $shared;
        }
        $inserted = $this->insert('nfo_titles', [
            'nfo_file_id'         => $fileId,
            ...$shared->getValue(),
            'local_title'         => $block?->localTitle,
            'status'              => $block?->status,
            'studio'              => $block?->studios[0] ?? null,
            'studios_json'        => self::json($block->studios ?? []),
            'countries_json'      => self::json($block->countries ?? []),
            'genres_json'         => self::json($block->genres ?? []),
            'tags_json'           => self::json($block->tags ?? []),
            'languages_json'      => self::json($block->languages ?? []),
            'certifications_json' => self::json(array_map(
                static fn(NfoCertification $certification): array => ['country' => $certification->country, 'rating' => $certification->rating],
                $block->certifications ?? [],
            )),
            'collection_title'    => $block?->setName,
            'episode_order'       => $block?->episodeOrder,
            'episode_group'       => $block?->episodeGroup,
            'episode_group_name'  => $block?->episodeGroupName,
            'address_ids_json'    => self::json(self::addressIds($block->ids ?? new NfoIds(), $document->addressIds)),
        ], $now);
        if ($inserted->isFailure() || $block === null) {
            return $inserted;
        }

        $numbers = array_unique([...array_keys($block->seasonNames), ...array_keys($block->seasonPlots)]);
        foreach ($numbers as $number) {
            $season = $this->insertVolume($fileId, NfoRole::Series, $number, $block->seasonNames[$number] ?? null, $block->seasonPlots[$number] ?? null, $now);
            if ($season->isFailure()) {
                return $season;
            }
        }

        return Result::success('', LogLevel::Debug);
    }

    /** @return Result<null> */
    private function insertAlbum(int $fileId, ?NfoBlock $block, string $now): Result
    {
        if ($block === null) {
            return Result::success('', LogLevel::Debug);
        }
        $shared = $this->sharedValues($block, new NfoIds());
        $music = $block->music ?? new NfoMusic();

        return $shared->isFailure() ? $shared : $this->insert('nfo_titles', [
            'nfo_file_id'                  => $fileId,
            ...$shared->getValue(),
            'studio'                       => $block->studios[0] ?? null,
            'studios_json'                 => self::json($block->studios),
            'genres_json'                  => self::json($block->genres),
            'tags_json'                    => self::json($block->tags),
            'styles_json'                  => self::json($music->styles),
            'artist'                       => $music->artist(),
            'album_type'                   => $music->albumType,
            'record_label'                 => $music->recordLabel(),
            'musicbrainz_artist_id'        => $music->artistId,
            'musicbrainz_release_group_id' => $music->releaseGroupId,
            'musicbrainz_release_id'       => $music->releaseId,
        ], $now);
    }

    /**
     * Writes an artist. {@see NfoArtistJoin} says who they are.
     *
     * @return Result<null>
     */
    private function insertArtist(int $fileId, ?NfoBlock $block, string $now): Result
    {
        if ($block === null) {
            return Result::success('', LogLevel::Debug);
        }
        $summary = SharedStrings::intern($this->runner, SharedStrings::KIND_OVERVIEW, $block->plot);
        if ($summary->isFailure()) {
            return $summary;
        }
        $music = $block->music ?? new NfoMusic();

        return $this->insert('nfo_people', [
            'nfo_file_id'           => $fileId,
            'name'                  => $block->title,
            'name_sort'             => $block->sortTitle,
            'summary_id'            => $summary->getValue(),
            'genres_json'           => self::json($block->genres),
            'styles_json'           => self::json($music->styles),
            'born_on'               => $music->born,
            'formed_on'             => $music->formed,
            'died_on'               => $music->died,
            'disbanded_on'          => $music->disbanded,
            'musicbrainz_artist_id' => $music->artistId,
        ], $now);
    }

    /**
     * The kinds of id only an address names, which are no title's identity.
     *
     * @return list<string>
     */
    private static function addressIds(NfoIds $named, NfoIds $addresses): array
    {
        return array_values(array_filter(
            ['tmdb', 'tvdb', 'imdb', 'tvmaze'],
            static fn(string $kind): bool => $named->{$kind} === null && $addresses->{$kind} !== null,
        ));
    }

    /** @return Result<null> */
    private function insertSeason(int $fileId, ?NfoBlock $block, string $now): Result
    {
        return $block === null || $block->seasonNumber === null
            ? Result::success('', LogLevel::Debug)
            : $this->insertVolume($fileId, NfoRole::Season, $block->seasonNumber, $block->title, $block->plot, $now);
    }

    /** @return Result<null> */
    private function insertVolume(int $fileId, NfoRole $role, int $number, ?string $title, ?string $plot, string $now): Result
    {
        $summary = SharedStrings::intern($this->runner, SharedStrings::KIND_OVERVIEW, $plot);
        if ($summary->isFailure()) {
            return $summary;
        }

        return $this->insert('nfo_volumes', [
            'nfo_file_id'   => $fileId,
            'role_kind'     => $role->value,
            'volume_number' => $number,
            'title'         => $title,
            'summary_id'    => $summary->getValue(),
        ], $now);
    }

    /**
     * @param list<NfoBlock> $blocks
     * @return Result<null>
     */
    private function insertEpisodes(int $fileId, array $blocks, string $now): Result
    {
        foreach ($blocks as $index => $block) {
            $shared = $this->sharedValues($block, $block->ids);
            if ($shared->isFailure()) {
                return $shared;
            }
            $inserted = $this->insert('nfo_entries', [
                'nfo_file_id'                 => $fileId,
                'position'                    => $index + 1,
                'volume_number'               => $block->seasonNumber,
                'entry_number'                => $block->episodeNumber,
                'last_entry_number'           => $block->lastEpisodeNumber,
                'display_volume_number'       => $block->displaySeason,
                'display_entry_number'        => $block->displayEpisode,
                'display_after_volume_number' => $block->displayAfterSeason,
                ...$shared->getValue(),
            ], $now);
            if ($inserted->isFailure()) {
                return $inserted;
            }
        }

        return Result::success('', LogLevel::Debug);
    }

    /**
     * The columns `nfo_titles` and `nfo_entries` share.
     *
     * @return Result<array<string, string|int|float|null>>
     */
    private function sharedValues(?NfoBlock $block, NfoIds $ids): Result
    {
        $summary = SharedStrings::intern($this->runner, SharedStrings::KIND_OVERVIEW, $block?->plot);
        if ($summary->isFailure()) {
            return $summary;
        }
        $ratings = $block === null ? [] : $block->ratings;

        return Result::successWithArray([
            'title'              => $block?->title,
            'title_sort'         => $block?->sortTitle,
            'original_title'     => $block?->originalTitle,
            'english_title'      => $block?->englishTitle,
            'summary_id'         => $summary->getValue(),
            'tagline'            => $block?->tagline,
            'year'               => $block?->year,
            'release_date'       => $block?->releaseDate,
            'duration'           => $block?->runtimeMinutes === null ? null : $block->runtimeMinutes * self::SECONDS_PER_MINUTE,
            'rating_imdb'        => $ratings['imdb'] ?? null,
            'rating_tmdb'        => $ratings['tmdb'] ?? null,
            'rating_metacritic'  => isset($ratings['metacritic']) ? (int) round($ratings['metacritic']) : null,
            'rating_rt_critic'   => isset($ratings['rt_critic']) ? (int) round($ratings['rt_critic']) : null,
            'rating_rt_audience' => isset($ratings['rt_audience']) ? (int) round($ratings['rt_audience']) : null,
            'tvdb_id'            => $ids->tvdb,
            'tmdb_id'            => $ids->tmdb,
            'imdb_id'            => $ids->imdb,
            'tvmaze_id'          => $ids->tvmaze,
            'edition'            => $block?->edition,
            'release_source'     => $block?->source,
            'user_note'          => $block?->userNote,
            'original_file_name' => $block?->originalFileName,
            'people_json'        => $block === null ? null : self::people($block),
        ], '', LogLevel::Debug);
    }

    /** The credits by kind, with the kinds nobody has left out, or null without any. */
    private static function people(NfoBlock $block): ?string
    {
        $kinds = [];
        foreach ([
            'actor'    => $block->actors,
            'director' => $block->directors,
            'writer'   => $block->writers,
            'producer' => $block->producers,
            'crew'     => $block->crew,
        ] as $kind => $people) {
            if ($people !== []) {
                $kinds[$kind] = array_map(
                    static fn(NfoPerson $person): array => array_filter(
                        ['name' => $person->name, 'role' => $person->role, 'guest' => $person->guest],
                        static fn(string|bool|null $value): bool => $value !== null && $value !== false,
                    ),
                    $people,
                );
            }
        }

        return $kinds === [] ? null : Json::encodeValue($kinds);
    }

    /** @param list<mixed> $list */
    private static function json(array $list): ?string
    {
        return $list === [] ? null : Json::encodeValue($list);
    }

    /**
     * @param array<string, string|int|float|null> $values
     * @return Result<null>
     */
    private function insert(string $table, array $values, string $now): Result
    {
        $values += ['created_at' => $now, 'updated_at' => $now];
        $bindings = [];
        foreach ($values as $column => $value) {
            $bindings[':' . $column] = [$value, match (true) {
                $value === null => SQLITE3_NULL,
                is_int($value) => SQLITE3_INTEGER,
                is_float($value) => SQLITE3_FLOAT,
                default => SQLITE3_TEXT,
            }];
        }
        /* sql-identifier: the table and the columns are literals of this class */
        $inserted = $this->runner->execute(
            'INSERT INTO ' . $table . ' (' . implode(', ', array_keys($values)) . ') VALUES (' . implode(', ', array_keys($bindings)) . ')',
            $bindings,
            'insertNfoValues',
            LogCategory::forClass(self::class),
        );

        return $inserted->isFailure() ? $inserted : Result::success('', LogLevel::Debug);
    }
}
