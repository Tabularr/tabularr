<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\BuiltQuery;
use App\Core\Database\SqlFragment;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Library\History\LibraryHistoryRepository;
use App\Library\Identity\SameIdentitySql;
use App\Web\Models\MediaQueryState;
use App\Web\Query\MediaTableQueryBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Tests\Support\Database\CountedByHand;
use Tests\Support\Database\MadeUpLibrary;
use Tests\Support\Database\ReadsEveryCount;

/**
 * Every count a rollup of `CalculatedFieldCatalog` fills, in each of the three forms a page can read
 * it in, the stored one, the one written into the statement, and the one for a page's own files,
 * against {@see CountedByHand} over libraries made up from a seed.
 *
 * `TABULARR_MADE_UP_SEEDS` runs more seeds than a landing does, for a person who changes a count.
 */
final class CountsOfMadeUpLibrariesTest extends TestCase
{
    use ReadsEveryCount;

    /** How many titles each library holds, each of which is a library of its own to a count of identities. */
    private const int TITLES = 60;

    private const int SEEDS = 4;

    private MadeUpLibrary $library;

    private CountedByHand $counted;

    /** @return iterable<string, array{int}> */
    public static function seeds(): iterable
    {
        $seeds = getenv('TABULARR_MADE_UP_SEEDS');
        for ($seed = 1; $seed <= (is_numeric($seeds) ? (int) $seeds : self::SEEDS); $seed++) {
            yield 'seed ' . $seed => [$seed];
        }
    }

    #[DataProvider('seeds')]
    public function testEveryFormOfEveryCountGivesWhatASlowCountGives(int $seed): void
    {
        $this->build($seed);
        self::assertGreaterThan(100, count($this->counted->liveFiles()));

        $this->assertEveryCountIsRight($this->library->db, 'seed ' . $seed);
    }

    /** {@see SameIdentitySql::key()}, {@see SameIdentitySql::itemIds()}, and {@see SameIdentitySql::condition()} join the same lines. */
    #[DataProvider('seeds')]
    public function testTheLinesOfAnIdentityAreTheOnesASlowComparisonFinds(int $seed): void
    {
        $this->build($seed);
        $expected = [];
        foreach ($this->counted->lines() as $line) {
            $expected[$line] = implode(',', $this->counted->linesOfItsIdentity($line));
        }
        $keyed = SameIdentitySql::keyedItems()->sql;

        self::assertSame($expected, $this->lists('SELECT i.id AS id, (SELECT group_concat(id) FROM (SELECT o.id AS id FROM media_items o WHERE o.id IN (' . SameIdentitySql::itemIds('i')->sql . ') ORDER BY o.id)) AS list FROM media_items i'), "itemIds(), seed {$seed}");
        self::assertSame($expected, $this->lists("SELECT k.id AS id, (SELECT group_concat(id) FROM (SELECT o.id AS id FROM ({$keyed}) o WHERE o.title_id = k.title_id AND o.identity_key = k.identity_key ORDER BY o.id)) AS list FROM ({$keyed}) k"), "key(), seed {$seed}");
        self::assertSame($expected, $this->lists('SELECT i.id AS id, (SELECT group_concat(id) FROM (SELECT o.id AS id FROM media_items o WHERE o.media_title_id = i.media_title_id AND ' . SameIdentitySql::condition('o', 'i')->sql . ' ORDER BY o.id)) AS list FROM media_items i'), "condition(), seed {$seed}");
    }

    /** Library History names the last version of each identity that has no file on the disk, and no other. */
    #[DataProvider('seeds')]
    public function testTheRemovedFilesAreTheOnesASlowComparisonFinds(int $seed): void
    {
        $this->build($seed);
        $removed = new ReflectionMethod(LibraryHistoryRepository::class, 'removedItemsCte')->invoke(null);
        self::assertInstanceOf(SqlFragment::class, $removed);
        $found = [];
        foreach ($this->rowsOf($this->library->db, new BuiltQuery('WITH ' . $removed->sql . ' SELECT r.*, f.deleted_at, f.deleted_reason FROM removed_items r JOIN media_files f ON f.id = r.last_media_file_id ORDER BY r.media_item_id', [])) as $row) {
            $missing = array_map(intval(...), array_values(array_filter(explode(',', RowCast::string($row['missing_entries'] ?? null)), static fn(string $entry): bool => $entry !== '')));
            sort($missing);
            $found[RowCast::int($row['media_item_id'] ?? null)] = ['last' => RowCast::int($row['last_media_file_id'] ?? null), 'own' => RowCast::int($row['is_last'] ?? null) === 1, 'missing' => $missing];
            self::assertSame([$row['deleted_at'], $row['deleted_reason']], [$row['removed_at'], $row['removed_reason']]);
        }

        self::assertGreaterThan(5, count($found));
        self::assertSame($this->counted->removed(), $found, "seed {$seed}");
    }

    /**
     * A rule on a count finds the files in the Folder view that it finds in the flat view, where one
     * statement reads the files of the folders of a page and one reads each folder alone.
     */
    public function testARuleOnACountFindsTheSameFilesInTheFolderView(): void
    {
        $this->build(1);
        $folders = [];
        foreach ($this->rowsOf($this->library->db, new BuiltQuery('SELECT DISTINCT directory FROM media_files WHERE deleted_at IS NULL ORDER BY directory', [])) as $row) {
            $folders[] = RowCast::string($row['directory'] ?? null);
        }
        if ($folders === []) {
            self::fail('The library holds no file.');
        }
        $builder = new MediaTableQueryBuilder();
        $found = 0;
        foreach (self::rollupFields() as $field) {
            [$source, $name] = explode('.', $field, 2);
            foreach ($source === 'calc_people' ? ['gt', 'eq', 'neq'] : ['gt'] as $operator) {
                $state = MediaQueryState::forFilterRules([['source' => $source, 'field' => $name, 'operator' => $operator, 'values' => ['1'], 'connector' => 'and']]);
                $state->perPage = null;
                $expected = self::ids($this->rowsOf($this->library->db, $builder->buildDataQuery($state, [$field])));
                $state->view = 'folder';
                $slices = [];
                $slice = $builder->buildFolderSliceQuery($state, ['file.filename']);
                foreach ($folders as $folder) {
                    array_push($slices, ...$this->rowsOf($this->library->db, $slice->forDirectory($folder, 0, 10_000)));
                }

                $found += count($expected);
                self::assertSame($expected, self::ids($this->rowsOf($this->library->db, $builder->buildFolderFilesQuery($state, [], null, $folders))), "{$field} {$operator} 1, the folders of a page");
                self::assertSame($expected, self::ids($slices), "{$field} {$operator} 1, each folder");
            }
        }
        self::assertGreaterThan(1000, $found);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<int>
     */
    private static function ids(array $rows): array
    {
        $ids = array_map(static fn(array $row): int => RowCast::int($row['id'] ?? null), $rows);
        sort($ids);

        return $ids;
    }

    private function build(int $seed): void
    {
        $this->library = MadeUpLibrary::of($seed, self::TITLES, self::createStub(LoggerInterface::class));
        $this->counted = new CountedByHand($this->library->db);
    }

    /** @return array<int, string> */
    private function lists(string $sql): array
    {
        $lists = [];
        foreach ($this->rowsOf($this->library->db, new BuiltQuery($sql, [])) as $row) {
            $lists[RowCast::int($row['id'] ?? null)] = RowCast::string($row['list'] ?? null);
        }
        ksort($lists);

        return $lists;
    }
}
