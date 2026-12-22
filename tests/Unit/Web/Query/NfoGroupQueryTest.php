<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\SharedStrings;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Utils\RowCast;
use App\MediaTable\Fields\FieldComparisonCatalog;
use App\MediaTable\Fields\FieldValueNames;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\MediaTableMetadata;
use App\Nfo\Source\NfoColumnGroups;
use App\Web\Query\FilterSetSourceBuilder;
use App\Web\Query\LinkedRowFilterConditions;
use App\Web\Query\MediaTableJoins;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * The NFO groups against the real schema: the file group reads a video's own NFO file, and the title
 * and episode groups the rows the merge reads. Every filter matches the rows a column shows.
 */
final class NfoGroupQueryTest extends LibraryMutationDatabaseTest
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("INSERT INTO media_titles (id, title_path, kind, release_year, created_at, updated_at) VALUES
            (1, '/tv/Show', 'series', 2010, 'n', 'n'), (2, '/m/Film (2001)', 'movie', 2001, 'n', 'n'), (3, '/m/Bare (2002)', 'movie', 2002, 'n', 'n')");
        $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (10, 1, 1, 'n', 'n')");
        foreach ([1, 2, 3, 4] as $number) {
            $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES ({$number}, 10, 1, {$number}, 'n', 'n')");
            $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES ({$number}, 1, 'media', 'n', 'n')");
            $this->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES ({$number}, {$number}, 1, 1, 'n')");
            $this->media($number, $number, "/tv/Show/S1/E{$number}.mkv");
        }
        $this->media(5, 1, '/tv/Show/S1/E1.srt');
        foreach ([20 => 2, 30 => 3] as $item => $title) {
            $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES ({$item}, {$title}, 'media', 'n', 'n')");
        }
        // Two versions of a film: one with a file of its own, one with a release's text file beside movie.nfo.
        $this->media(21, 20, '/m/Film (2001)/Film 1080p.mkv');
        $this->media(22, 20, '/m/Film (2001)/Film 4K.mkv');
        $this->media(31, 30, '/m/Bare (2002)/Bare.MKV', 'mkv');

        $this->nfo(1, 'episode', '/tv/Show/S1/E1.nfo', 1, "'read'", locked: 1);
        $this->nfo(2, 'episode', '/tv/Show/S1/E2.nfo', 1, "'read'", differ: 1);
        $this->nfo(3, 'episode', '/tv/Show/S1/E3.nfo', 1, "'unreadable'");
        $this->nfo(4, 'movie', '/m/Film (2001)/movie.nfo', 2, "'read'");
        $this->nfo(5, 'movie', '/m/Film (2001)/Film 1080p.nfo', 2, "'too_large'");
        $this->nfo(6, 'movie', '/m/Film (2001)/Film 4K.nfo', 2, "'not_nfo'");
        $this->nfo(7, 'series', '/tv/Show/tvshow.nfo', 1, "'read'");
        $this->nfo(8, 'episode', '/tv/Show/S1/E4.nfo', 1, "'read'", gone: true);
        $this->exec("INSERT INTO nfo_titles (nfo_file_id, media_title_id, is_winner, title, year, genres_json, collection_title, created_at, updated_at) VALUES
            (4, 2, 1, 'Film', 2000, '[\"Drama\",\"War\"]', 'Films', 'n', 'n'), (5, 2, 0, 'Other', 1990, NULL, NULL, 'n', 'n'), (7, 1, 1, 'Show', 2010, NULL, NULL, 'n', 'n')");
        $this->exec("INSERT INTO nfo_entries (nfo_file_id, position, media_title_id, media_entry_id, is_winner, numbers_fit, volume_number, entry_number, title, created_at, updated_at) VALUES
            (1, 1, 1, 1, 1, 1, 1, 1, 'Pilot', 'n', 'n'), (2, 1, 1, NULL, 0, 0, 1, 9, 'Ninth', 'n', 'n')");
    }

    public function testTheFileGroupReadsEachVideosOwnFile(): void
    {
        self::assertSame([
            1  => ['["read","locked"]', 'E1.nfo'],
            2  => ['["numbers_differ"]', 'E2.nfo'],
            3  => ['["unreadable"]', 'E3.nfo'],
            4  => [null, null],
            5  => [null, null],
            21 => ['["unreadable"]', 'Film 1080p.nfo'],
            22 => ['["read"]', 'movie.nfo'],
            31 => [null, null],
        ], $this->project(['nfo_file.state', 'nfo_file.file_name']));
    }

    public function testTheTitleAndEpisodeGroupsReadWhatSpeaks(): void
    {
        $rows = $this->project(['nfo_title.title', 'nfo_title.collection', 'nfo_entry.title', 'nfo_entry.episode_number']);

        self::assertSame(['Show', null, 'Pilot', 1], $rows[1]);
        self::assertSame(['Show', null, null, null], $rows[2], 'A block whose numbers differ is no episode\'s.');
        self::assertSame(['Film', 'Films', null, null], $rows[21]);
        self::assertSame([null, null, null, null], $rows[31]);
    }

    /** Every operator of the status matches the rows whose column it describes, on one page and over the library. */
    public function testEveryStatusRuleMatchesTheRowsItDescribes(): void
    {
        $all = [1, 2, 3, 4, 5, 21, 22, 31];
        $with = ['read' => [1, 22], 'locked' => [1], 'numbers_differ' => [2], 'unreadable' => [3, 21], 'not_nfo' => [], 'written' => []];
        foreach ($with as $status => $files) {
            $this->assertRule('state', 'eq', [$status], $files);
            $this->assertRule('state', 'neq', [$status], array_values(array_diff($all, $files)));
        }
        $this->assertRule('state', 'eq', ['read', 'unreadable'], [1, 3, 21, 22]);
        $this->assertRule('state', 'is_not_null', [], [1, 2, 3, 21, 22]);
        $this->assertRule('state', 'is_null', [], [4, 5, 31]);
        $this->assertRule('file_name', 'eq', ['movie.nfo'], [22]);
        $this->assertRule('file_name', 'contains', ['E'], [1, 2, 3, 22]);
    }

    public function testTheTitleAndEpisodeRulesReadWhatSpeaks(): void
    {
        $title = fn(string $field, string $operator, string ...$values): array => $this->matching(LinkedRowFilterConditions::buildMetadataProviderTitleCondition(NfoColumnGroups::TITLE, $field, $operator, $values, new SqlPlaceholderAllocator()));
        self::assertSame([21, 22], $title('genres', 'eq', 'War'));
        self::assertSame([21, 22], $title('collection', 'eq', 'Films'));
        self::assertSame([], $title('title', 'eq', 'Other'), 'A file that does not speak is not the title\'s.');
        self::assertSame([31], $title('title', 'is_null'));
        self::assertSame([21, 22], $this->matching(LinkedRowFilterConditions::buildMetadataProviderTitleCondition(NfoColumnGroups::TITLE, 'year', 'lt', ['2005'], new SqlPlaceholderAllocator(), true)));

        self::assertSame([1], array_values(array_diff($this->matching(LinkedRowFilterConditions::buildAnyLinkedEntryCondition(NfoColumnGroups::ENTRY, 'title', 'eq', ['Pilot'], new SqlPlaceholderAllocator())), [5])));
        $set = FilterSetSourceBuilder::filterSetSourceForRule('f', ['source' => NfoColumnGroups::TITLE, 'field' => 'genres', 'operator' => 'eq', 'values' => ['War']], false);
        self::assertNotNull($set);
        self::assertSame([2], array_map(RowCast::int(...), array_column($this->select($set->keySelectSql, $set->bindings), 'id')));
    }

    public function testAnIdConflictIsAColumnAndAFilterOfTheTitle(): void
    {
        $this->exec('INSERT INTO media_title_id_conflicts (media_title_id, connection_id) VALUES (2, 0)');

        self::assertSame([1 => [0], 2 => [0], 3 => [0], 4 => [0], 5 => [0], 21 => [1], 22 => [1], 31 => [null]], $this->project(['nfo_title.id_conflict']));
        foreach ([false, true] as $onePage) {
            $rule = fn(string $value): array => $this->matching(LinkedRowFilterConditions::buildMetadataProviderTitleCondition(NfoColumnGroups::TITLE, 'id_conflict', 'eq', [$value], new SqlPlaceholderAllocator(), $onePage));
            self::assertSame([21, 22], $rule('1'));
            self::assertSame([1, 2, 3, 4, 5], $rule('0'), 'A title with no NFO file agrees with nothing.');
        }
        self::assertSame('ID Conflict', MediaTableMetadata::filterFields()['nfo_title.id_conflict']['label'] ?? null);
    }

    /** The season group reads the one row of a season that holds what its files say together. */
    public function testTheSeasonGroupReadsWhatItsFilesSayTogether(): void
    {
        $this->exec("INSERT INTO shared_strings (id, kind, hash, value) VALUES (1, " . SharedStrings::KIND_OVERVIEW . ', ' . SharedStrings::hash('A plot.') . ", 'A plot.')");
        $this->exec("INSERT INTO nfo_volumes (nfo_file_id, media_title_id, role_kind, volume_number, is_winner, title, speaks, season_title, season_summary_id, created_at, updated_at) VALUES
            (7, 1, 'series', 1, 1, 'Book', 1, 'Book One', 1, 'n', 'n'), (1, 1, 'season', 1, 1, 'Season 1', 0, NULL, NULL, 'n', 'n'), (7, 1, 'series', 2, 1, 'Two', 1, 'Two', NULL, 'n', 'n')");

        $rows = $this->project(['nfo_volume.season_number', 'nfo_volume.title', 'nfo_volume.summary']);
        self::assertSame([1, 'Book One', 'A plot.'], $rows[1]);
        self::assertSame([null, null, null], $rows[21]);

        $matching = fn(string $field, string $operator, string ...$values): array => $this->matching(LinkedRowFilterConditions::buildAnyLinkedEntryCondition(NfoColumnGroups::VOLUME, $field, $operator, $values, new SqlPlaceholderAllocator()));
        self::assertSame([1, 2, 3, 4, 5], $matching('title', 'eq', 'Book One'));
        self::assertSame([], $matching('title', 'eq', 'Season 1'), 'What one of the files says alone is not the season\'s.');
        self::assertSame([1, 2, 3, 4, 5], $matching('summary', 'contains', 'plot'));
        self::assertSame([21, 22, 31], $matching('title', 'is_null'));
        self::assertSame([1, 2, 3, 4, 5], $matching('title', 'is_not_null'));
        $notEmpty = LinkedRowFilterConditions::buildAnyLinkedEntryCondition(NfoColumnGroups::VOLUME, 'title', 'is_not_null', [], new SqlPlaceholderAllocator());
        self::assertStringContainsString('media_entry_items mei_filter INDEXED BY sqlite_autoindex_media_entry_items_2 CROSS JOIN media_entries', preg_replace('/\s+/', ' ', $notEmpty->sql ?? '') ?? '', 'Most rows have a value, so the junction is read front to back.');
        self::assertNotNull(FilterSetSourceBuilder::filterSetSourceForRule('f', ['source' => NfoColumnGroups::VOLUME, 'field' => 'title', 'operator' => 'eq', 'values' => ['Book One']], false));
    }

    /** A track's file is its album's, and a cover beside it has none. */
    public function testTheFileGroupReadsATracksAlbum(): void
    {
        $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (4, '/music/Band/One', 'album', 'n', 'n'), (5, '/music/Band/Two', 'album', 'n', 'n')");
        foreach ([40 => 4, 50 => 5] as $item => $title) {
            $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES ({$item}, {$title}, 'media', 'n', 'n')");
        }
        $this->media(41, 40, '/music/Band/One/01.flac');
        $this->media(42, 40, '/music/Band/One/cover.jpg');
        $this->media(51, 50, '/music/Band/Two/01.flac');
        $this->nfo(9, 'album', '/music/Band/One/album.nfo', 4, "'read'");
        $this->nfo(10, 'artist', '/music/Band/artist.nfo', 0, "'unreadable'");
        $this->exec('UPDATE nfo_files SET media_title_id = NULL WHERE id = 10');
        $this->exec("INSERT INTO nfo_titles (nfo_file_id, media_title_id, is_winner, artist, styles_json, record_label, created_at, updated_at) VALUES (9, 4, 1, 'Band', '[\"Drone\",\"Noise\"]', 'Northlight', 'n', 'n')");

        $rows = $this->project(['nfo_file.state', 'nfo_file.file_name', 'nfo_title.artist', 'nfo_title.record_label']);
        self::assertSame(['["read"]', 'album.nfo', 'Band', 'Northlight'], $rows[41]);
        self::assertSame([null, null, 'Band', 'Northlight'], $rows[42]);
        self::assertSame([null, null, null, null], $rows[51]);
        $this->assertRule('state', 'eq', ['read'], [1, 22, 41]);
        $this->assertRule('state', 'eq', ['unreadable'], [3, 21]);
        $this->assertRule('state', 'is_null', [], [4, 5, 31, 42, 51]);
        $this->assertRule('file_name', 'eq', ['album.nfo'], [41]);
        self::assertSame([41, 42], $this->matching(LinkedRowFilterConditions::buildMetadataProviderTitleCondition(NfoColumnGroups::TITLE, 'styles', 'eq', ['Noise'], new SqlPlaceholderAllocator())));
    }

    public function testAComparisonReadsTheFileBesideTheCanonicalYear(): void
    {
        $left = FieldComparisonCatalog::expression('title', 'release_year');
        $right = FieldComparisonCatalog::expression(NfoColumnGroups::TITLE, 'year');
        self::assertNotNull($right);

        self::assertSame([['id' => 2]], $this->select("SELECT mt.id FROM media_titles mt WHERE {$left} <> {$right}", []), 'The canonical 2001 against the file\'s 2000.');
    }

    public function testTheGroupsAreInBothBuilders(): void
    {
        $filterGroups = array_column(MediaTableMetadata::filterBuilderCatalog(), 'label', 'group');
        foreach (NfoColumnGroups::groups() as $group) {
            self::assertSame(NfoColumnGroups::label($group), $filterGroups[$group] ?? null, $group);
            self::assertSame(NfoColumnGroups::columnsFor($group), MediaColumnReferenceCatalog::groupColumns()[$group] ?? null, $group);
        }
        self::assertSame('Written by Tabularr', FieldValueNames::nameOf('nfo_file.state', 'written'));
        self::assertFalse(NfoColumnGroups::isGroup('plex_title'));
    }

    /**
     * @param list<string> $values
     * @param list<int> $expected
     */
    private function assertRule(string $field, string $operator, array $values, array $expected): void
    {
        foreach ([false, true] as $onePage) {
            self::assertSame(
                $expected,
                $this->matching(LinkedRowFilterConditions::buildNfoFileCondition($field, $operator, $values, new SqlPlaceholderAllocator(), $onePage)),
                $field . ' ' . $operator . ' ' . implode(',', $values) . ($onePage ? ' on one page' : ''),
            );
        }
    }

    private function media(int $id, int $itemId, string $path, ?string $extension = null): void
    {
        $extension ??= pathinfo($path, PATHINFO_EXTENSION);
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
            VALUES ({$id}, {$itemId}, '{$path}', '" . basename($path) . "', '{$extension}', 1, 1, 'n')");
    }

    private function nfo(int $id, string $role, string $path, int $titleId, string $state, int $locked = 0, int $differ = 0, bool $gone = false): void
    {
        $this->exec("INSERT INTO nfo_files (id, file_path, role_kind, media_title_id, file_size, file_mtime, state_kind, locked, numbers_differ, deleted_at, created_at, updated_at)
            VALUES ({$id}, '{$path}', '{$role}', {$titleId}, 1, 1, {$state}, {$locked}, {$differ}, " . ($gone ? "'n'" : 'NULL') . ", 'n', 'n')");
    }

    /**
     * Each file's projected values for `$keys`, in key order, keyed by file id.
     *
     * @param list<string> $keys
     * @return array<int, list<mixed>>
     */
    private function project(array $keys): array
    {
        $dependencies = MediaTableJoins::composeDependencies(MediaColumnReferenceCatalog::requiredGroupsForKeys($keys), [], [], true);
        $sql = 'SELECT mf.id AS file_id, ' . implode(', ', MediaColumnReferenceCatalog::sqlSelectExpressionsForKeys($keys))
            . ' FROM media_files mf' . MediaTableJoins::buildJoinSql($dependencies) . ' ORDER BY mf.id';
        $columns = MediaColumnReferenceCatalog::columns();
        $out = [];
        foreach ($this->select($sql, []) as $row) {
            $out[RowCast::int($row['file_id'] ?? null)] = array_map(static fn(string $key): mixed => $row[RowCast::string($columns[$key]['row_key'] ?? '')] ?? null, $keys);
        }

        return $out;
    }

    /** @return list<int> the files a condition matches */
    private function matching(?SqlFragment $fragment): array
    {
        self::assertNotNull($fragment);

        return array_map(RowCast::int(...), array_column($this->select(
            'SELECT mf.id FROM media_files mf LEFT JOIN media_items mi ON mi.id = mf.media_item_id'
            . ' LEFT JOIN media_titles mt ON mt.id = mi.media_title_id WHERE ' . $fragment->sql . ' ORDER BY mf.id',
            $fragment->bindings,
        ), 'id'));
    }

    /**
     * @param array<string, array{0: mixed, 1: int}> $bindings
     * @return list<array<string, mixed>>
     */
    private function select(string $sql, array $bindings): array
    {
        $stmt = $this->db->prepare($sql);
        self::assertNotFalse($stmt, $this->db->lastErrorMsg() . "\n" . $sql);
        foreach ($bindings as $name => [$value, $type]) {
            $stmt->bindValue($name, $value, $type);
        }
        $result = $stmt->execute();
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = $row;
        }

        return $rows;
    }
}
