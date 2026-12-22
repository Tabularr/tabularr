<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Utils\RowCast;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\Web\Query\FilterSetSourceBuilder;
use App\Web\Query\LinkedRowFilterConditions;
use App\Web\Query\MediaTableJoins;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * The ID Conflict fields of a provider's Title group and of the NFO file's group against the real
 * schema: a cell, a filter, a sort, and the key set a saved filter reads read
 * `media_title_id_conflicts` for the group's own source, a source with no row reads 0, and a title
 * the group holds no row of reads empty, as the fields read when they were the rows' own columns.
 */
final class IdConflictFieldsQueryTest extends LibraryMutationDatabaseTest
{
    private const string NOW = '2026-12-22 12:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (3, 'tmdb-3', 'TMDB', 'themoviedb'), (4, 'tvdb-4', 'TheTVDB', 'thetvdb')");
        // Three movies of one file each. Movies 1 and 2 have a TMDB row, movie 1 a TheTVDB row too, and
        // movies 1 and 2 an NFO file each. TMDB names other IDs for movie 1, and the NFO file for movie 2.
        foreach ([1, 2, 3] as $id) {
            $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES ({$id}, '/m/Film {$id}', 'movie', '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES ({$id}, {$id}, 'media', '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
                VALUES ({$id}0, {$id}, '/m/Film {$id}/a.mkv', 'a.mkv', 'mkv', 1, 1, '" . self::NOW . "')");
        }
        foreach ([[1, 3, 'themoviedb'], [1, 4, 'thetvdb'], [2, 3, 'themoviedb']] as [$title, $connection, $service]) {
            $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, fetched_at, created_at, updated_at)
                VALUES ({$title}, {$connection}, '{$service}', '{$title}{$connection}', 'source_id', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        }
        foreach ([1, 2] as $id) {
            $this->exec("INSERT INTO nfo_files (id, file_path, role_kind, media_title_id, file_size, file_mtime, state_kind, created_at, updated_at)
                VALUES ({$id}, '/m/Film {$id}/movie.nfo', 'movie', {$id}, 1, 1, 'read', 'n', 'n')");
            $this->exec("INSERT INTO nfo_titles (nfo_file_id, media_title_id, is_winner, title, created_at, updated_at) VALUES ({$id}, {$id}, 1, 'Film', 'n', 'n')");
        }
        $this->exec('INSERT INTO media_title_id_conflicts (media_title_id, connection_id) VALUES (1, 3), (2, 0)');
    }

    public function testACellReadsTheConflictOfItsOwnSourceAndATitleWithoutTheSourceReadsEmpty(): void
    {
        $rows = $this->project(['themoviedb_title.id_conflict', 'thetvdb_title.id_conflict', 'nfo_title.id_conflict']);

        self::assertSame([1, 0, 0], $rows[10]);
        self::assertSame([0, null, 1], $rows[20]);
        self::assertSame([null, null, null], $rows[30]);
    }

    public function testAFilterOnIdConflictFindsTheFilesOfTheTitlesWhoseSourceConflicts(): void
    {
        $files = fn(string $source, string $value): array => $this->matching(
            LinkedRowFilterConditions::buildMetadataProviderTitleCondition($source, 'id_conflict', 'eq', [$value], new SqlPlaceholderAllocator()),
        );

        self::assertSame([10], $files('themoviedb_title', '1'));
        self::assertSame([20], $files('themoviedb_title', '0'));
        self::assertSame([], $files('thetvdb_title', '1'), 'Each provider reads its own conflict.');
        self::assertSame([20], $files('nfo_title', '1'));
        self::assertSame([10], $files('nfo_title', '0'));
    }

    public function testTheKeySetASavedFilterReadsNamesTheTitle(): void
    {
        $source = FilterSetSourceBuilder::filterSetSourceForRule('f', ['source' => 'themoviedb_title', 'field' => 'id_conflict', 'operator' => 'eq', 'values' => ['1']], false);

        self::assertNotNull($source);
        self::assertSame([1], array_map(RowCast::int(...), array_column($this->select($source->keySelectSql, $source->bindings), 'id')));
    }

    public function testASortByIdConflictPutsTheConflictsFirst(): void
    {
        $expression = MediaColumnReferenceCatalog::sqlSelectExpressionsForKeys(['nfo_title.id_conflict'])[0];
        $value = substr($expression, 0, (int) strrpos($expression, ' AS '));
        $dependencies = MediaTableJoins::composeDependencies(MediaColumnReferenceCatalog::requiredGroupsForKeys(['nfo_title.id_conflict']), [], [], true);
        $sorted = $this->select('SELECT mf.id FROM media_files mf' . MediaTableJoins::buildJoinSql($dependencies) . ' ORDER BY ' . $value . ' DESC NULLS LAST, mf.id', []);

        self::assertSame([20, 10, 30], array_map(RowCast::int(...), array_column($sorted, 'id')));
    }

    public function testDeletingAProviderRowOrATitleTakesItsConflicts(): void
    {
        $this->exec("DELETE FROM metadataprovider_titles WHERE media_title_id = 1 AND service = 'themoviedb'");

        self::assertSame([['media_title_id' => 2, 'connection_id' => 0]], $this->select('SELECT media_title_id, connection_id FROM media_title_id_conflicts', []));

        // The app opens its database with foreign keys on, which the harness leaves off.
        $this->exec('PRAGMA foreign_keys = ON');
        $this->exec('DELETE FROM nfo_titles WHERE media_title_id = 2');
        $this->exec('DELETE FROM nfo_files WHERE media_title_id = 2');
        $this->exec('DELETE FROM metadataprovider_titles WHERE media_title_id = 2');
        $this->exec('DELETE FROM media_files WHERE id = 20');
        $this->exec('DELETE FROM media_items WHERE media_title_id = 2');
        $this->exec('DELETE FROM media_titles WHERE id = 2');

        self::assertSame([], $this->select('SELECT media_title_id FROM media_title_id_conflicts', []));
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
