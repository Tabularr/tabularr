<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\BuiltQuery;
use App\Core\Database\SqlFragment;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Library\History\LibraryHistoryRepository;
use App\Library\Identity\SameIdentitySql;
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
            $found[RowCast::int($row['media_item_id'] ?? null)] = RowCast::int($row['last_media_file_id'] ?? null);
            self::assertSame([$row['deleted_at'], $row['deleted_reason']], [$row['removed_at'], $row['removed_reason']]);
        }

        self::assertGreaterThan(5, count($found));
        self::assertSame($this->counted->removed(), $found, "seed {$seed}");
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
