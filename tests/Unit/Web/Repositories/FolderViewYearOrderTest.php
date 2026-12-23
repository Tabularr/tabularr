<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Repositories;

use App\Core\Database\Changes\ConnectionChangeProbe;
use App\Core\Database\Changes\RunningWriters;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Libraries\FolderGroupCountCacheRepository;
use App\Web\Models\MediaQueryState;
use App\Web\Models\MediaTableRow;
use App\Web\Query\FolderCountLock;
use App\Web\Query\FolderGroupQueryBuilder;
use App\Web\Query\FolderSetMaterializer;
use App\Web\Query\FolderStructureKeeper;
use App\Web\Query\KeptFolderViews;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Query\TransientCountMemo;
use App\Web\Repositories\FolderInterleavedPaginator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\PrepareRecordingSqliteConnection;
use Tests\Support\Web\RowHydratorFactory;
use Tests\Support\Web\SeedsMediaTableRows;

/**
 * Folder View shows each title's Year and Release Date in the order Metadata Priority has now.
 *
 * The year the providers give is stored, and a saved order writes it again. The statement that reads each
 * folder's files holds only that order for the date, which the page reads before it builds the
 * statement, because SQLite prepares the statement again for every folder. The counts of a
 * filtered view keep reading the order in their own statement, so a kept count is dropped when a
 * person changes the order.
 */
final class FolderViewYearOrderTest extends LibraryMutationDatabaseTest
{
    use SeedsMediaTableRows;

    private const string TVDB_FIRST = '{"release_year":["servarr","thetvdb","themoviedb"]}';
    private const string TMDB_FIRST = '{"release_year":["servarr","themoviedb","thetvdb"]}';

    private PrepareRecordingSqliteConnection $recording;

    protected function setUp(): void
    {
        parent::setUp();
        self::assertSucceeded((new CacheSchema($this->logger))->ensure($this->db));
        $this->exec("ATTACH DATABASE ':memory:' AS runtime");
        foreach ([...RuntimeSchema::keptFolderViewStatements(), ...RuntimeSchema::keptFolderViewReadStatements(), ...RuntimeSchema::keptFlatOrderStatements()] as $sql) {
            $this->exec($sql);
        }
        $this->insert('connections', ['id' => 1, 'config_key' => 'tmdb', 'name' => 'TMDB', 'type' => 'themoviedb', 'enabled' => 1]);
        $this->insert('connections', ['id' => 2, 'config_key' => 'tvdb', 'name' => 'TheTVDB', 'type' => 'thetvdb', 'enabled' => 1]);
        $this->seedTitle(1, 'Alpha', '/media/Alpha', ['kind' => 'movie', 'status' => 'released']);
        $this->seedTitle(2, 'Beta', '/media/Beta', ['kind' => 'movie', 'status' => 'released']);
        $this->seedFile(100, 1, '/media/Alpha/a.mkv');
        $this->seedFile(200, 2, '/media/Beta/b.mkv');
        foreach ([1 => [2023, 2022], 2 => [2022, 2021]] as $titleId => [$tmdb, $tvdb]) {
            $this->provider($titleId, 1, 'themoviedb', $tmdb);
            $this->provider($titleId, 2, 'thetvdb', $tvdb);
        }
        $this->order(self::TVDB_FIRST);
        $this->exec('DELETE FROM media_changes');
    }

    /** Records each statement, so a test reads the one the folders' files came from. */
    protected function openDatabase(string $path): PrepareRecordingSqliteConnection
    {
        return $this->recording = new PrepareRecordingSqliteConnection($path);
    }

    /**
     * A saved change of the order shows on the next page of a worker that already showed the old one,
     * with the date beside the year.
     */
    public function testTheNextPageShowsASavedChangeOfTheOrder(): void
    {
        $paginator = $this->paginator();
        self::assertSame(['a.mkv' => [2022, '2022-03-01'], 'b.mkv' => [2021, '2021-03-01']], $this->shown($paginator));

        $this->order(self::TMDB_FIRST);
        self::assertSame(['a.mkv' => [2023, '2023-03-01'], 'b.mkv' => [2022, '2022-03-01']], $this->shown($paginator));

        $this->order('{"release_year":["servarr","-","themoviedb","thetvdb"]}');
        self::assertSame(['a.mkv' => [null, null], 'b.mkv' => [null, null]], $this->shown($paginator));
    }

    /**
     * Whatever order a person saves, the Folder view, the Flat view, a filter, a sort, and a kept count
     * give the same year, which is the one a plain reading of the order gives, in a worker that showed
     * every order before it.
     */
    public function testEveryReaderFollowsEachOrderAfterAChangeOfTheSetting(): void
    {
        $this->seedTitle(3, 'Gamma', '/media/Gamma', ['kind' => 'movie', 'status' => 'released']);
        $this->seedFile(300, 3, '/media/Gamma/c.mkv');
        $this->provider(3, 2, 'thetvdb', 2024);
        $years = ['a.mkv' => ['themoviedb' => 2023, 'thetvdb' => 2022], 'b.mkv' => ['themoviedb' => 2022, 'thetvdb' => 2021], 'c.mkv' => ['thetvdb' => 2024]];
        $orders = [
            [self::TVDB_FIRST, ['thetvdb', 'themoviedb']],
            [self::TMDB_FIRST, ['themoviedb', 'thetvdb']],
            ['{"release_year":["servarr","thetvdb","-","themoviedb"]}', ['thetvdb']],
            ['{"release_year":["servarr","themoviedb","-","thetvdb"]}', ['themoviedb']],
            ['{"release_year":["servarr","-","themoviedb","thetvdb"]}', []],
            ['{"title":["servarr"]}', ['thetvdb', 'themoviedb']],
            [self::TMDB_FIRST, ['themoviedb', 'thetvdb']],
        ];
        foreach ([false, true] as $keepsViews) {
            $paginator = $this->paginator($keepsViews);
            foreach ($orders as [$setting, $order]) {
                $this->order($setting);
                $expected = array_map(static function (array $byProvider) use ($order): ?int {
                    foreach ($order as $provider) {
                        if (isset($byProvider[$provider])) {
                            return $byProvider[$provider];
                        }
                    }

                    return null;
                }, $years);
                $message = $setting . ($keepsViews ? ' with kept views' : '');
                self::assertSame(array_map(static fn(?int $year): array => [$year, $year === null ? null : $year . '-03-01'], $expected), $this->shown($paginator), $message);

                foreach ([2021, 2022, 2023, 2024] as $year) {
                    $rule = [['source' => 'title', 'field' => 'release_year', 'operator' => 'gte', 'values' => [(string) $year], 'enabled' => true], ['source' => 'title', 'field' => 'release_year', 'operator' => 'lte', 'values' => [(string) $year], 'enabled' => true]];
                    $found = array_keys($expected, $year, true);
                    self::assertSame($found, array_keys($this->shown($paginator, $rule, count($found))), $message . ' filtered by ' . $year);
                    self::assertSame($found, $this->flat($rule, 'file.filename'), $message . ' filtered by ' . $year . ' in the Flat view');
                }
                foreach (['title.release_year', 'title.release_date'] as $sort) {
                    $sorted = $expected;
                    // A file with no year comes last, as in every sort of the table.
                    uasort($sorted, static fn(?int $a, ?int $b): int => ($a ?? PHP_INT_MAX) <=> ($b ?? PHP_INT_MAX));
                    self::assertSame(array_values($sorted), array_map(static fn(string $file): ?int => $expected[$file], $this->flat([], $sort)), $message . ' sorted by ' . $sort);
                }
            }
        }
    }

    /** The statement run once for each folder holds the order in use and neither the others nor the settings. */
    public function testTheStatementOfAFoldersFilesHoldsOneOrder(): void
    {
        $this->shown($this->paginator());

        $slices = array_values(array_filter($this->recording->prepared, static fn(string $sql): bool => str_contains($sql, 'AS basepath')));
        self::assertCount(1, $slices, 'Every folder of the page shares one statement.');
        self::assertStringNotContainsString('app_settings', $slices[0]);
        // The year is the stored one, and the date reads one provider and then the other, once.
        self::assertSame(1, substr_count($slices[0], '(SELECT _sty.year FROM media_title_provider_years'));
        self::assertSame(2, substr_count($slices[0], 'THEN COALESCE(_std.release_date'));
    }

    /** A page that does not show the date does not read the order. */
    public function testAPageWithNoYearReadsNoOrder(): void
    {
        self::assertTrue($this->paginator()->fetch($this->state([]), ['file.filename'])->isSuccess());

        self::assertSame([], array_filter($this->recording->prepared, static fn(string $sql): bool => str_contains($sql, 'AS year_order')));
    }

    /**
     * A filter by Year counts the files whose title shows that year, and a count kept of it, by this
     * worker, for every worker, or across a scan's writes, is dropped when the order changes. The
     * page's rows agree with the count each time.
     */
    #[DataProvider('counts')]
    public function testAKeptCountOfAYearFilterIsDroppedWhenTheOrderChanges(bool $kept, bool $sameWorker): void
    {
        $rules = [['source' => 'title', 'field' => 'release_year', 'operator' => 'gte', 'values' => ['2022'], 'enabled' => true]];
        $paginator = $this->paginator($kept);
        self::assertSame(['a.mkv'], array_keys($this->shown($paginator, $rules, 1)));
        self::assertSame(['a.mkv'], array_keys($this->shown($paginator, $rules, 1)), 'The kept count.');

        $this->order(self::TMDB_FIRST);

        self::assertSame(['a.mkv', 'b.mkv'], array_keys($this->shown($sameWorker ? $paginator : $this->paginator($kept), $rules, 2)));
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function counts(): iterable
    {
        yield 'in this worker' => [false, true];
        yield 'in another worker' => [false, false];
        yield 'kept across a scan\'s writes' => [true, true];
        yield 'kept across a scan\'s writes, in another worker' => [true, false];
    }

    /**
     * The year and the date each file of the page shows, by its file name.
     *
     * @param list<array<string, mixed>> $rules
     * @return array<string, array{mixed, mixed}>
     */
    private function shown(FolderInterleavedPaginator $paginator, array $rules = [], ?int $files = null): array
    {
        $page = $paginator->fetch($this->state($rules), ['file.filename', 'title.release_year', 'title.release_date']);
        self::assertTrue($page->isSuccess(), $page->getMessage());
        if ($files !== null) {
            self::assertSame($files, $page->getValue()['total_files']);
        }
        $shown = [];
        foreach ($page->getValue()['rows'] as $row) {
            self::assertInstanceOf(MediaTableRow::class, $row);
            $shown[$row->filename] = [$row->extra['col_title_release_year'] ?? null, $row->extra['col_title_release_date'] ?? null];
        }

        return $shown;
    }

    /**
     * The file names the Flat view shows, in its order.
     *
     * @param list<array<string, mixed>> $rules
     * @return list<string>
     */
    private function flat(array $rules, string $sort): array
    {
        $state = MediaQueryState::forFilterRules($rules);
        $state->sort = $sort;
        $state->dir = 'asc';
        $query = (new MediaTableQueryBuilder())->buildDataQuery($state, ['file.filename', 'title.release_year', 'title.release_date']);
        $rows = $this->factory->createStatementRunner($this->db, $this->logger)->fetchAll($query->sql, $query->bindings, 'flat view', 'test');
        self::assertTrue($rows->isSuccess(), $rows->getMessage());

        return array_map(static fn(array $row): string => basename(RowCast::string($row['file_path'] ?? $row['filename'] ?? null)), $rows->getValue());
    }

    /** @param list<array<string, mixed>> $rules */
    private function state(array $rules): MediaQueryState
    {
        $state = MediaQueryState::folderViewDefault();
        $state->filterRules = $rules;

        return $state;
    }

    private function order(string $fields): void
    {
        $this->exec("DELETE FROM app_settings WHERE setting_key = 'metadata.field_precedence'");
        $this->insert('app_settings', ['setting_key' => 'metadata.field_precedence', 'setting_value' => $fields, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']);
    }

    private function provider(int $titleId, int $connectionId, string $service, int $year): void
    {
        $this->insert('metadataprovider_titles', [
            'media_title_id' => $titleId,
            'connection_id' => $connectionId,
            'service' => $service,
            'provider_id' => (string) $titleId,
            'match_kind' => 'search',
            'year' => $year,
            'release_date' => $year . '-03-01',
            'created_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-01-01 00:00:00',
        ]);
    }

    /** A paginator of its own, as each FrankenPHP worker has one over the shared database. */
    private function paginator(bool $kept = false): FolderInterleavedPaginator
    {
        $results = new ResultHandler($this->logger);
        $probe = new ConnectionChangeProbe($this->main, $this->factory, $this->logger, $results);
        $writers = new class implements RunningWriters {
            public function anyRunning(): bool
            {
                return true;
            }
        };

        return new FolderInterleavedPaginator(
            new SystemMonotonicClock(),
            $this->main,
            $this->logger,
            new MediaTableQueryBuilder(),
            new FolderGroupQueryBuilder(),
            $this->factory,
            new FolderGroupCountCacheRepository($this->main, $this->logger, $this->factory),
            $results,
            RowHydratorFactory::withoutDiskCheck(),
            new TransientCountMemo($probe),
            self::createStub(FolderSetMaterializer::class),
            self::createStub(FolderStructureKeeper::class),
            new FolderCountLock(sys_get_temp_dir()),
            $kept
                ? new KeptFolderViews($this->main, $this->factory, $this->logger, $results, $probe, $writers, new SystemMonotonicClock(), new FolderCountLock(sys_get_temp_dir()))
                : self::createStub(KeptFolderViews::class),
        );
    }
}
