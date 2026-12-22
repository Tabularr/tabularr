<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Utils\RowCast;
use App\MediaTable\Fields\FieldComparisonCatalog;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MetadataProvider\Repositories\MetadataProviderTitleChoiceRepository;
use App\Web\Query\FilterSetSourceBuilder;
use App\Web\Query\LinkedRowFilterConditions;
use App\Web\Query\MediaTableJoins;
use Tests\Support\Database\EpisodeMapRows;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * The metadata provider groups against the real schema: the projection reads the winning title
 * row and the season and episode the episode map joins, and the map's own row; the filters, the
 * presence field and a field comparison read the same rows.
 */
final class MetadataProviderGroupQueryTest extends LibraryMutationDatabaseTest
{
    private const string NOW = '2026-11-14 12:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (3, 'tmdb-3', 'TMDB', 'themoviedb')");
        // A series of four episodes on disk, S00E01, S01E01, S01E02 and S02E01, absolute 1 to 3
        // outside the special, and a movie no provider holds.
        $this->title(1, '/tv/Show', 'series', 2010);
        $this->title(2, '/movies/Film (2001)', 'movie', 2001);
        foreach ([0, 1, 2] as $season) {
            $this->exec('INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (' . (10 + $season) . ", 1, {$season}, '" . self::NOW . "', '" . self::NOW . "')");
        }
        foreach ([[0, 1, null], [1, 1, 1], [1, 2, 2], [2, 1, 3]] as [$season, $number, $absolute]) {
            $id = 100 + $season * 10 + $number;
            $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, absolute_number, created_at, updated_at) VALUES ({$id}, " . (10 + $season) . ", 1, {$number}, " . ($absolute ?? 'NULL') . ", '" . self::NOW . "', '" . self::NOW . "')");
            $this->file($id, 1, $id);
        }
        $this->file(200, 2, null);

        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, title, year, original_language, genres_json,
                fetched_at, episode_order, episode_order_request, episodes_fetched_at, created_at, updated_at)
            VALUES (1, 3, 'themoviedb', '77', 'source_id', 'Show', 2011, 'Tagalog', '[\"Drama\",\"Comedy\"]',
                '" . self::NOW . "', 'aired', 'aired', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec(EpisodeMapRows::set(['episodes_fit' => 1], 'media_title_id = 1 AND connection_id = 3'));
        $this->exec('INSERT INTO media_title_id_conflicts (media_title_id, connection_id) VALUES (1, 3)');
        foreach ([0, 1, 2] as $season) {
            $this->exec("INSERT INTO metadataprovider_volumes (media_title_id, connection_id, service, season_number, name, joined, fetched_at, created_at, updated_at)
                VALUES (1, 3, 'themoviedb', {$season}, 'Book {$season}', 1, '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        }
        foreach ([[0, 1, null, 'Special'], [1, 1, 1, 'Pilot'], [1, 2, 2, 'Second'], [2, 1, 3, 'Return'], [2, 2, 4, 'Not on disk']] as [$season, $number, $absolute, $name]) {
            $this->exec("INSERT INTO metadataprovider_entries (media_title_id, connection_id, service, season_number, episode_number, absolute_number, provider_id, name, fetched_at, created_at, updated_at)
                VALUES (1, 3, 'themoviedb', {$season}, {$number}, " . ($absolute ?? 'NULL') . ", '{$season}x{$number}', '{$name}', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        }
        foreach ([101 => '0x1', 111 => '1x1', 112 => '1x2', 121 => '2x1'] as $entryId => $providerId) {
            $this->exec("INSERT INTO metadataprovider_entry_matches (media_entry_id, service, state, provider_id, proofs_json, joined, created_at, updated_at)
                VALUES ({$entryId}, 'themoviedb', 'sure', '{$providerId}', '[\"Name\",\"Date\"]', 1, '" . self::NOW . "', '" . self::NOW . "')");
        }
    }

    public function testTheProjectionReadsTheMapsRowBesideTheEpisodeItJoins(): void
    {
        $this->exec("UPDATE metadataprovider_entry_matches SET state = 'review', joined = 0, proofs_json = '[\"Date\",\"Conflict\"]', provider_id = '2x2' WHERE media_entry_id = 121");

        $rows = $this->project(['themoviedb_match.state', 'themoviedb_match.proofs', 'themoviedb_match.provider_id', 'themoviedb_entry.season_number', 'themoviedb_entry.episode_number']);

        self::assertSame(['sure', '["Name","Date"]', '1x1', 1, 1], $rows[111]);
        self::assertSame(['review', '["Date","Conflict"]', '2x2', null, null], $rows[121], 'A candidate is shown and joins nothing.');
        self::assertSame([null, null, null, null, null], $rows[200]);
    }

    public function testAnEpisodeAtAnotherNumberIsTheOneTheMapNames(): void
    {
        $this->exec("UPDATE metadataprovider_entry_matches SET provider_id = '2x2' WHERE media_entry_id = 121");

        self::assertSame(['Not on disk', 2, 2], $this->project(['themoviedb_entry.name', 'themoviedb_entry.season_number', 'themoviedb_entry.episode_number'])[121]);
    }

    public function testTheMapsStateAndProofsFilterTheirFiles(): void
    {
        $this->exec("UPDATE metadataprovider_entry_matches SET state = 'review', proofs_json = '[\"Date\"]' WHERE media_entry_id = 121");
        $files = fn(string $field, string $operator, string ...$values): array => $this->matching(LinkedRowFilterConditions::buildAnyLinkedEntryCondition('themoviedb_match', $field, $operator, $values, new SqlPlaceholderAllocator()));

        self::assertSame([121], $files('state', 'eq', 'review'));
        self::assertSame([101, 111, 112], $files('proofs', 'eq', 'Name'));
        self::assertSame([101, 111, 112, 121], $files('proofs', 'eq', 'Date'));

        $source = FilterSetSourceBuilder::filterSetSourceForRule('f', ['source' => 'themoviedb_match', 'field' => 'state', 'operator' => 'eq', 'values' => ['review']], false);
        self::assertNotNull($source);
        self::assertSame([121], array_map(RowCast::int(...), array_column($this->select($source->keySelectSql, $source->bindings), 'id')));
    }

    public function testTheProjectionReadsTheTitleAndTheSeasonAndEpisodeEachFileNames(): void
    {
        $rows = $this->project(['themoviedb_title.original_language', 'themoviedb_volume.name', 'themoviedb_entry.name']);

        self::assertSame([
            100 + 1 => ['Tagalog', 'Book 0', 'Special'],
            110 + 1 => ['Tagalog', 'Book 1', 'Pilot'],
            110 + 2 => ['Tagalog', 'Book 1', 'Second'],
            120 + 1 => ['Tagalog', 'Book 2', 'Return'],
            200 => [null, null, null],
        ], $rows);
    }

    public function testTheTmdbIdColumnShowsTheIdTheProviderStandsOnOnceTheManagersIdsConfirmIt(): void
    {
        $this->exec("UPDATE media_titles SET tmdb_id = 70, tvdb_id = 500 WHERE id = 1");
        $this->exec("UPDATE media_titles SET tmdb_id = 2001 WHERE id = 2");
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'sonarr-1', 'Sonarr', 'sonarr')");
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, tvdb_id, tmdb_id, created_at, updated_at) VALUES (1, 1, 'sonarr', 500, 70, '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec('UPDATE metadataprovider_titles SET tmdb_id = 77, tvdb_id = 499 WHERE media_title_id = 1');
        self::assertSame([70, 70, 70, 70, 2001], array_values(array_column($this->project(['title.tmdb_id']), 0)), 'A record the manager\'s ids do not confirm leaves the stored id.');

        $this->exec('UPDATE metadataprovider_titles SET tvdb_id = 500 WHERE media_title_id = 1');
        self::assertSame([77, 77, 77, 77, 2001], array_values(array_column($this->project(['title.tmdb_id']), 0)));
        self::assertSame([500, 500, 500, 500, null], array_values(array_column($this->project(['title.tvdb_id']), 0)));
    }

    public function testASeasonAndAnEpisodeTheMapDoesNotJoinAreNotRead(): void
    {
        $this->exec('UPDATE metadataprovider_entry_matches SET joined = 0');
        $this->exec('UPDATE metadataprovider_volumes SET joined = 0');

        $rows = $this->project(['themoviedb_title.original_language', 'themoviedb_volume.name', 'themoviedb_entry.name']);

        self::assertSame(['Tagalog', null, null], $rows[121]);
    }

    public function testATitleRuleReadsTheWinningRowAndIsNullTakesTitlesWithNone(): void
    {
        self::assertSame([101, 111, 112, 121], $this->matching(LinkedRowFilterConditions::buildMetadataProviderTitleCondition('themoviedb_title', 'original_language', 'eq', ['Tagalog'], new SqlPlaceholderAllocator())));
        self::assertSame([101, 111, 112, 121], $this->matching(LinkedRowFilterConditions::buildMetadataProviderTitleCondition('themoviedb_title', 'genres', 'eq', ['Comedy'], new SqlPlaceholderAllocator())));
        self::assertSame([101, 111, 112, 121], $this->matching(LinkedRowFilterConditions::buildMetadataProviderTitleCondition('themoviedb_title', 'id_conflict', 'eq', ['1'], new SqlPlaceholderAllocator())));
        self::assertSame([101, 111, 112, 121], $this->matching(LinkedRowFilterConditions::buildMetadataProviderTitleCondition('themoviedb_title', 'match_method', 'eq', ['source_id'], new SqlPlaceholderAllocator())));
        self::assertSame([200], $this->matching(LinkedRowFilterConditions::buildMetadataProviderTitleCondition('themoviedb_title', 'original_language', 'is_null', [], new SqlPlaceholderAllocator())));
        self::assertSame([200], $this->matching(LinkedRowFilterConditions::buildPresenceCondition('themoviedb_title', 'eq', ['missing'])));
    }

    /**
     * Match State reads the fetched row, the matcher's last attempt for a title with no row,
     * and a person's decision, and `neq` takes every title in none of the values.
     */
    public function testMatchStateReadsTheRowTheLastAttemptAndTheDecision(): void
    {
        $this->exec("ATTACH DATABASE ':memory:' AS runtime");
        foreach (RuntimeSchema::metadataProviderMatchStatements() as $sql) {
            $this->exec($sql);
        }
        $state = fn(string $operator, string ...$values): array => $this->matching(LinkedRowFilterConditions::buildMatchStateCondition('themoviedb_title', $operator, $values));

        self::assertSame([101, 111, 112, 121], $state('eq', 'matched'));
        self::assertSame([], $state('eq', 'review'));

        $this->exec("INSERT INTO runtime.metadataprovider_match_attempts (connection_id, media_title_id, inputs_hash, state, provider_id, score, attempted_at) VALUES (3, 2, 'h', 'review', '', NULL, '" . self::NOW . "')");
        self::assertSame([200], $state('eq', 'review'));
        self::assertSame([200], $state('eq', 'Review', 'not_found'));
        self::assertSame([101, 111, 112, 121], $state('neq', 'review'));

        $this->exec("UPDATE runtime.metadataprovider_match_attempts SET state = 'not_found'");
        self::assertSame([200], $state('eq', 'not_found'));

        $marked = (new MetadataProviderTitleChoiceRepository($this->main, $this->logger, $this->factory))->markNotOnProvider(2, 'themoviedb', 'Film (2001)');
        self::assertTrue($marked->isSuccess(), $marked->getMessage());
        self::assertSame([200], $state('eq', 'not_on_provider'));

        // A mark made under a folder name the title no longer has ends for the pass, which fetches
        // the record again, so a title that holds a fetched row is Matched and not Not on Provider.
        $stale = (new MetadataProviderTitleChoiceRepository($this->main, $this->logger, $this->factory))->markNotOnProvider(1, 'themoviedb', 'An Older Folder Name');
        self::assertTrue($stale->isSuccess(), $stale->getMessage());
        self::assertSame([200], $state('eq', 'not_on_provider'));
        self::assertSame([101, 111, 112, 121], $state('eq', 'matched'));

        self::assertSame([], $state('eq', 'unknown'));
        self::assertSame([101, 111, 112, 121, 200], $state('neq', 'unknown'));
    }

    public function testTheKeySetOfATitleRuleNamesTheTitle(): void
    {
        $source = FilterSetSourceBuilder::filterSetSourceForRule('f', ['source' => 'themoviedb_title', 'field' => 'year', 'operator' => 'gte', 'values' => ['2011']], false);

        self::assertNotNull($source);
        self::assertSame('media_title_id', $source->keyColumn);
        self::assertSame([1], array_map(RowCast::int(...), array_column($this->select($source->keySelectSql, $source->bindings), 'id')));
    }

    public function testAnEpisodeRuleMatchesTheFileOfTheJoinedEpisode(): void
    {
        $fragment = LinkedRowFilterConditions::buildAnyLinkedEntryCondition('themoviedb_entry', 'name', 'eq', ['Return'], new SqlPlaceholderAllocator());

        self::assertSame([121], $this->matching($fragment));

        $this->exec('UPDATE metadataprovider_entry_matches SET joined = 0');
        self::assertSame([], $this->matching($fragment));
    }

    /** The plot of each grain, the episode's crew, and what the title was asked with. */
    public function testThePlotsTheCrewAndWhatTheTitleWasAskedWithAreRead(): void
    {
        foreach ([1 => 'A show.', 2 => 'A season.', 3 => 'An episode.'] as $id => $text) {
            $this->exec("INSERT INTO shared_strings (id, kind, hash, value) VALUES ({$id}, 2, {$id}, '{$text}')");
        }
        $this->exec("UPDATE metadataprovider_titles SET summary_id = 1, tagline = 'Watch it.', asked_language = 'en-US', asked_country = 'US', own_key = 0");
        $this->exec('UPDATE metadataprovider_volumes SET summary_id = 2 WHERE season_number = 2');
        $this->exec("UPDATE metadataprovider_entries SET summary_id = 3, directors_json = '[\"Ann Lee\"]', writers_json = '[\"Ben Cho\",\"Cam Roe\"]' WHERE season_number = 2");

        $rows = $this->project(['themoviedb_title.summary', 'themoviedb_title.tagline', 'themoviedb_title.asked_language', 'themoviedb_title.asked_country', 'themoviedb_title.own_key', 'themoviedb_volume.summary', 'themoviedb_entry.summary', 'themoviedb_entry.directors', 'themoviedb_entry.writers']);
        self::assertSame(['A show.', 'Watch it.', 'en-US', 'US', 0, 'A season.', 'An episode.', '["Ann Lee"]', '["Ben Cho","Cam Roe"]'], $rows[121]);
        self::assertSame(['A show.', 'Watch it.', 'en-US', 'US', 0, null, null, null, null], $rows[111]);

        $title = fn(string $field, string $value): array => $this->matching(LinkedRowFilterConditions::buildMetadataProviderTitleCondition('themoviedb_title', $field, 'eq', [$value], new SqlPlaceholderAllocator()));
        $entry = fn(string $field, string $value): array => $this->matching(LinkedRowFilterConditions::buildAnyLinkedEntryCondition('themoviedb_entry', $field, 'eq', [$value], new SqlPlaceholderAllocator()));
        self::assertSame([101, 111, 112, 121], $title('summary', 'A show.'));
        self::assertSame([101, 111, 112, 121], $title('own_key', '0'));
        self::assertSame([], $title('own_key', '1'));
        self::assertSame([121], $entry('summary', 'An episode.'));
        self::assertSame([121], $entry('writers', 'Cam Roe'));
        self::assertSame([], $entry('directors', 'Cam Roe'));
    }

    public function testAComparisonReadsTheProviderBesideTheCanonicalYear(): void
    {
        $left = FieldComparisonCatalog::expression('title', 'release_year');
        $right = FieldComparisonCatalog::expression('themoviedb_title', 'year');
        self::assertNotNull($left);
        self::assertNotNull($right);
        self::assertSame(FieldComparisonCatalog::field('title', 'release_year')['domain'] ?? null, FieldComparisonCatalog::field('themoviedb_title', 'year')['domain'] ?? null);

        $differ = $this->select("SELECT mt.id FROM media_titles mt WHERE {$left} IS NOT NULL AND {$right} IS NOT NULL AND {$left} <> {$right}", []);

        self::assertSame([1], array_map(RowCast::int(...), array_column($differ, 'id')), 'The canonical 2010 against the 2011 TMDB holds.');
    }

    private function title(int $id, string $path, string $kind, int $year): void
    {
        $this->exec("INSERT INTO media_titles (id, title_path, kind, release_year, created_at, updated_at) VALUES ({$id}, '{$path}', '{$kind}', {$year}, '" . self::NOW . "', '" . self::NOW . "')");
    }

    private function file(int $id, int $titleId, ?int $entryId): void
    {
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES ({$id}, {$titleId}, '" . ($entryId === null ? 'media' : 'media') . "', '" . self::NOW . "', '" . self::NOW . "')");
        if ($entryId !== null) {
            $this->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES ({$entryId}, {$id}, {$titleId}, 1, '" . self::NOW . "')");
        }
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
            VALUES ({$id}, {$id}, '/f/{$id}.mkv', '{$id}.mkv', 'mkv', 1, 1, '" . self::NOW . "')");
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
