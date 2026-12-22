<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Utils\RowCast;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\ProviderEpisodeMapFields;
use App\Web\Query\FilterSetSourceBuilder;
use App\Web\Query\LinkedRowFilterConditions;
use App\Web\Query\MediaTableJoins;
use Tests\Support\Database\EpisodeMapRows;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * The fields of a provider's Title group that read the episode map's row, such as Files to Review,
 * against the real schema: a cell, a filter, a sort, and the key set a saved filter reads read the
 * map's row of the provider's winning row, of each provider apart, and a provider row the map has not
 * counted reads empty, as the fields read when they were the provider row's own.
 */
final class ProviderEpisodeMapFieldsQueryTest extends LibraryMutationDatabaseTest
{
    private const string NOW = '2026-12-21 12:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (3, 'tmdb-3', 'TMDB', 'themoviedb'), (4, 'tvdb-4', 'TheTVDB', 'thetvdb')");
        // Three series of one file each. Series 1 and 2 have a TMDB and a TheTVDB row, and series 3 a TMDB row the map has not counted.
        foreach ([1, 2, 3] as $id) {
            $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES ({$id}, '/tv/Show {$id}', 'series', '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES ({$id}, {$id}, 'media', '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
                VALUES ({$id}0, {$id}, '/tv/Show {$id}/a.mkv', 'a.mkv', 'mkv', 1, 1, '" . self::NOW . "')");
            foreach (['themoviedb' => 3, 'thetvdb' => 4] as $service => $connection) {
                if ($id === 3 && $service === 'thetvdb') {
                    continue;
                }
                $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, fetched_at, episode_order, episodes_fetched_at, created_at, updated_at)
                    VALUES ({$id}, {$connection}, '{$service}', '{$id}{$connection}', 'source_id', '" . self::NOW . "', 'aired', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
            }
        }
        $this->exec(EpisodeMapRows::set(['episodes_fit' => 0, 'episodes_at_number' => 4, 'episodes_at_another' => 2, 'episodes_without_match' => 1, 'episodes_to_review' => 3, 'newest_episode_fits' => 0], "media_title_id = 1 AND service = 'themoviedb'"));
        $this->exec(EpisodeMapRows::set(['episodes_fit' => 1, 'episodes_at_number' => 7, 'episodes_at_another' => 0, 'episodes_without_match' => 0, 'episodes_to_review' => 0, 'newest_episode_fits' => 1], "media_title_id = 2 AND service = 'themoviedb'"));
        $this->exec(EpisodeMapRows::set(['episodes_fit' => 1, 'episodes_to_review' => 9], "service = 'thetvdb'"));
    }

    public function testTheSixFieldsAreTheOnesTheMapsRowHolds(): void
    {
        self::assertSame(['episodes_fit', 'episodes_at_number', 'episodes_at_another', 'episodes_without_match', 'episodes_to_review', 'newest_episode_fits'], ProviderEpisodeMapFields::fields());
        foreach (ProviderEpisodeMapFields::fields() as $field) {
            self::assertSame('metadataprovider_episode_map_titles', MediaColumnReferenceCatalog::fieldTable('themoviedb_title', $field), $field);
            self::assertSame('metadataprovider_episode_map_titles', MediaColumnReferenceCatalog::fieldTable('thetvdb_title', $field), $field);
        }
        self::assertSame('metadataprovider_titles', MediaColumnReferenceCatalog::fieldTable('themoviedb_title', 'episode_order'), 'The order the episodes were fetched in stays the provider row\'s.');
    }

    public function testACellReadsTheMapsRowOfItsOwnProviderAndAnUncountedRowReadsEmpty(): void
    {
        $rows = $this->project(['themoviedb_title.episodes_to_review', 'themoviedb_title.episodes_fit', 'themoviedb_title.episodes_at_number', 'themoviedb_title.newest_episode_fits', 'thetvdb_title.episodes_to_review']);

        self::assertSame([3, 0, 4, 0, 9], $rows[10]);
        self::assertSame([0, 1, 7, 1, 9], $rows[20]);
        self::assertSame([null, null, null, null, null], $rows[30]);
    }

    public function testAFilterOnFilesToReviewFindsTheFilesOfTheSeriesThatHaveSome(): void
    {
        $files = fn(string $source, string $field, string $operator, string ...$values): array => $this->matching(
            LinkedRowFilterConditions::buildMetadataProviderTitleCondition($source, $field, $operator, $values, new SqlPlaceholderAllocator()),
        );

        self::assertSame([10], $files('themoviedb_title', 'episodes_to_review', 'gt', '0'));
        self::assertSame([10, 20], $files('thetvdb_title', 'episodes_to_review', 'gt', '0'), 'Each provider reads its own row.');
        self::assertSame([20], $files('themoviedb_title', 'episodes_fit', 'eq', '1'));
        self::assertSame([30], $files('themoviedb_title', 'episodes_to_review', 'is_null'));
    }

    public function testTheKeySetASavedFilterReadsNamesTheTitle(): void
    {
        $source = FilterSetSourceBuilder::filterSetSourceForRule('f', ['source' => 'themoviedb_title', 'field' => 'episodes_to_review', 'operator' => 'gt', 'values' => ['0']], false);

        self::assertNotNull($source);
        self::assertSame('media_title_id', $source->keyColumn);
        self::assertSame([1], array_map(RowCast::int(...), array_column($this->select($source->keySelectSql, $source->bindings), 'id')));
    }

    public function testASortByFilesToReviewOrdersTheFilesByTheMapsCount(): void
    {
        $expression = MediaColumnReferenceCatalog::sqlSelectExpressionsForKeys(['themoviedb_title.episodes_to_review'])[0];
        $value = substr($expression, 0, (int) strrpos($expression, ' AS '));
        $dependencies = MediaTableJoins::composeDependencies(MediaColumnReferenceCatalog::requiredGroupsForKeys(['themoviedb_title.episodes_to_review']), [], [], true);
        $sorted = $this->select('SELECT mf.id FROM media_files mf' . MediaTableJoins::buildJoinSql($dependencies) . ' ORDER BY ' . $value . ' DESC NULLS LAST, mf.id', []);

        self::assertSame([10, 20, 30], array_map(RowCast::int(...), array_column($sorted, 'id')));
    }

    public function testDeletingAProviderRowTakesItsMapsRow(): void
    {
        // The app opens its database with foreign keys on, which the harness leaves off.
        $this->exec('PRAGMA foreign_keys = ON');
        $this->exec("DELETE FROM metadataprovider_titles WHERE media_title_id = 1 AND service = 'themoviedb'");

        self::assertSame([['n' => 3]], $this->select('SELECT COUNT(*) AS n FROM metadataprovider_episode_map_titles', []));
        self::assertSame([null], $this->project(['themoviedb_title.episodes_to_review'])[10]);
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
