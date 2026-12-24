<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Repositories;

use App\Config\SettingsRegistry;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\RowCast;
use App\Web\Config\GeneralSearchTypeCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Sqlite\RowCountingSqliteConnection;
use Tests\Support\Sqlite\StatementCount;
use Tests\Support\Temp\TemporaryDirectory;
use Tests\Support\Web\SearchDatabaseTest;

/**
 * Pins how much one search reads of a large library, counted in rows and with a clock that never
 * moves, so no deadline does the work.
 *
 * A statement the search runs either has a LIMIT and neither filters nor sorts what it walks, or
 * reads rows by id. The rows it hands back are then the rows it read. The exceptions are the
 * passes over a whole name index, the titles' in one statement and the other names' in one for
 * each first letter.
 */
final class GeneralSearchBoundTest extends SearchDatabaseTest
{
    /** Far more names of each kind than any limit here. */
    private const int NAMES = 30_000;

    /** The folder of the library every test searches, which the first test of a process fills. */
    private static ?string $library = null;

    /** The library takes longer to fill than a search does, so the tests share one, and what a test writes is taken back. */
    protected function setUp(): void
    {
        $filled = self::$library !== null;
        self::$library ??= TemporaryDirectory::create('search-bound');
        $this->openDatabase(self::$library);
        if (!$filled) {
            $this->fill();
        }
        self::assertSame(self::NAMES, $this->db->querySingle('SELECT COUNT(*) FROM media_titles'), 'a test before this one left something behind');
        self::assertTrue($this->db->exec('BEGIN'));
        $this->db->forget();
    }

    protected function tearDown(): void
    {
        $this->db->exec('ROLLBACK');
        $this->db->close();
    }

    public static function tearDownAfterClass(): void
    {
        gc_collect_cycles();
        TemporaryDirectory::remove((string) self::$library);
        self::$library = null;
    }

    private function fill(): void
    {
        $names = self::NAMES;
        $n = "WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < {$names})";
        foreach ([
            "INSERT INTO media_titles (id, title, title_normalized, title_path, kind, artist, created_at, updated_at)
             {$n} SELECT i, 'Brave Story ' || i, 'brave story ' || i, '/l/' || i, CASE i % 3 WHEN 0 THEN 'album' WHEN 1 THEN 'movie' ELSE 'series' END,
                         CASE i % 3 WHEN 0 THEN 'Brave Artist ' || i END, '2026', '2026' FROM n",
            "INSERT INTO media_title_names (media_title_id, kind, name, name_normalized)
             {$n} SELECT i, 'alternate', 'The Brave ' || i, 'the brave ' || i FROM n",
            "INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) {$n} SELECT i, i, 1, '2026', '2026' FROM n",
            "INSERT INTO media_entries (id, media_title_id, media_volume_id, number, name, created_at, updated_at)
             {$n} SELECT i, i, i, 1, 'Brave Entry ' || i, '2026', '2026' FROM n",
            "INSERT INTO people (id, name, created_at, updated_at) {$n} SELECT i, 'Brave Person ' || i, '2026', '2026' FROM n",
            "INSERT INTO media_title_people (media_title_id, person_id, role_kind, created_at, updated_at) {$n} SELECT i, i, 'actor', '2026', '2026' FROM n",
            "INSERT INTO media_items (id, media_title_id, created_at, updated_at) {$n} SELECT i, i, '2026', '2026' FROM n",
            "INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
             {$n} SELECT i, i, '/l/' || i || '/Brave ' || i || '.mkv', 'Brave ' || i || '.mkv', 'mkv', 1, 1, '2026' FROM n",
        ] as $sql) {
            self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
        }
    }

    #[DataProvider('queries')]
    public function testASearchReadsTheSameFewRowsWhateverIsTyped(string $query): void
    {
        $this->db->forget();
        $found = $this->searchRepository(self::stoppedClock())->search($query, GeneralSearchTypeCatalog::all(), 50);
        self::assertTrue($found->isSuccess(), $found->getMessage());

        self::assertLessThan(15_000, $this->rowsOutsidePasses(), $this->report());
        self::assertLessThanOrEqual(2 + 28, count($this->passes()), $this->report());
        $this->assertEveryStatementIsBounded();
    }

    /** @return iterable<string, array{string}> */
    public static function queries(): iterable
    {
        foreach (['b', 'br', 'brave', 'the', 'story', 'a b', 'the a', 'brave story', 'brave 2012', 'story 2012', 'zzqqx', '2160p', 'S01E05',
            '1', '12', 'tvdb:5 brave', 'tt0000001', 'person', 'entry', 'artist', 'é', '東', '%', 'brave person entry'] as $query) {
            yield $query => [$query];
        }
    }

    /** @param list<string> $types */
    #[DataProvider('kinds')]
    public function testASearchOfOneKindIsAsBounded(array $types): void
    {
        foreach (['b', 'brave', 'story', 'entry', 'person', 'artist', '1'] as $query) {
            $this->db->forget();
            $found = $this->searchRepository(self::stoppedClock())->search($query, $types, 50);
            self::assertTrue($found->isSuccess(), $found->getMessage());

            self::assertLessThan(15_000, $this->rowsOutsidePasses(), $query . "\n" . $this->report());
            $this->assertEveryStatementIsBounded();
        }
    }

    /** @return iterable<string, array{list<string>}> */
    public static function kinds(): iterable
    {
        yield 'titles' => [['movie', 'series', 'album']];
        yield 'albums' => [['album']];
        yield 'artists' => [['artist']];
        yield 'people' => [['person']];
        yield 'tracks' => [['track']];
        yield 'files' => [['file']];
    }

    /** Of 30,000 titles whose other name matches, the one that is an album is found without reading the rest's rows. */
    public function testAKindFewTitlesHaveIsFoundAmongTheOtherNames(): void
    {
        self::assertTrue($this->db->exec("UPDATE media_titles SET kind = 'movie'"));
        $this->title(90_001, 'Quiet', ['kind' => 'album']);
        self::assertTrue($this->db->exec("INSERT INTO media_title_names (media_title_id, kind, name, name_normalized) VALUES (90001, 'alternate', 'The Aardvark', 'the aardvark')"));

        foreach ([self::stoppedClock(), self::passingClock()] as $clock) {
            $this->db->forget();
            $found = $this->searchRepository($clock)->search('the', ['album'], 50)->getValue();

            self::assertSame(['album:90001'], self::keys($found['items']));
            self::assertLessThan(5_000, $this->rowsOutsidePasses(), $this->report());
            $this->assertEveryStatementIsBounded();
        }
    }

    /** A close match reads a bounded number of names, under two letters or three and never one. */
    #[DataProvider('misspelled')]
    public function testACloseMatchIsBoundedAndLooksUpNoSingleLetter(string $query): void
    {
        $this->db->forget();
        $found = $this->searchRepository(self::stoppedClock())->searchClose($query, GeneralSearchTypeCatalog::all(), 50, []);
        self::assertTrue($found->isSuccess(), $found->getMessage());

        // Four kinds, each with six beginnings, 104 of three letters, and eight words read by id.
        $bound = 4 * (6 * SettingsRegistry::GENERAL_SEARCH_CLOSE_NAMES + (104 + 16) * SettingsRegistry::GENERAL_SEARCH_CLOSE_MATCH_CANDIDATE_LIMIT);
        self::assertLessThan($bound / 4, $this->db->rows(), $this->report());
        $this->assertEveryStatementIsBounded();
        self::assertNotSame([], $this->db->counts);
        foreach ($this->db->counts as $count) {
            $asked = $count->bound[':from'] ?? $count->bound[':match'] ?? null;
            if (is_string($asked)) {
                self::assertMatchesRegularExpression('/[\p{L}\p{N}]{2}/u', preg_replace('/^\w+ : /', '', $asked) ?? '', 'A lookup of one letter: ' . $asked);
            }
        }
    }

    /** @return iterable<string, array{string}> */
    public static function misspelled(): iterable
    {
        foreach (['brvae', 'zzqqx', 'braev stroy', 'artits', 'aeiouy', 'person brave entry stroy'] as $query) {
            yield $query => [$query];
        }
    }

    /** With every deadline past, the titles are still found, the exact one first, on a short page. */
    public function testTitlesAreFoundWhenNoTimeIsLeft(): void
    {
        $this->title(90_001, 'Brave');
        $this->title(90_002, 'Story of the Brave Ones');
        $this->title(90_003, 'Quiet');
        $this->title(90_004, 'All Quiet Here');
        $repository = fn(): \App\Web\Repositories\GeneralSearchRepository => $this->searchRepository(self::passingClock());

        $short = $repository()->search('brave', GeneralSearchTypeCatalog::all(), 50)->getValue();
        self::assertSame('movie:90001', self::keys($short['items'])[0]);
        self::assertTrue($short['has_more']);
        self::assertCount(SettingsRegistry::GENERAL_SEARCH_SLOW_PAGE_ROWS, $short['items']);

        $few = $repository()->search('quiet', GeneralSearchTypeCatalog::all(), 50)->getValue();
        self::assertSame(['movie:90003', 'movie:90004'], self::keys($few['items']));
        self::assertTrue($few['stopped'], 'The other kinds were not looked at.');
    }

    /** The main titles that hold a common word are all ranked, from one pass of their names. */
    #[DataProvider('clocks')]
    public function testTitlesThatHoldACommonWordAreFoundInOnePass(MonotonicClock $clock): void
    {
        $this->title(90_001, 'A Story');
        $this->db->forget();
        $found = $this->searchRepository($clock)->search('story', ['movie', 'series', 'album'], 50)->getValue();

        self::assertSame('movie:90001', self::keys($found['items'])[0]);
        self::assertNotSame([], $this->passes());
        self::assertLessThan(6_000, $this->rowsOutsidePasses(), $this->report());
    }

    /** @return iterable<string, array{MonotonicClock}> */
    public static function clocks(): iterable
    {
        yield 'with time left' => [self::stoppedClock()];
        yield 'with none left' => [self::passingClock()];
    }

    /** With no time left, no name that holds the word is read by its id. */
    public function testAWordOfSomeTitlesIsReadInOnePassOnceNoTimeIsLeft(): void
    {
        for ($id = 90_001; $id <= 90_060; $id++) {
            $this->title($id, 'Some Quiet ' . $id);
        }
        $this->db->forget();
        $found = $this->searchRepository(self::passingClock())->search('quiet', ['movie', 'series', 'album'], 50)->getValue();

        self::assertGreaterThanOrEqual(SettingsRegistry::GENERAL_SEARCH_SLOW_PAGE_ROWS, count($found['items']));
        self::assertSame([], array_filter($this->db->counts, static fn(StatementCount $count): bool => str_contains($count->sql, 'FROM media_titles WHERE id IN')));
    }

    /** A pass of the other names ends at the deadline, and the list says that it stopped. */
    public function testAPassOfTheOtherNamesEndsAtTheDeadline(): void
    {
        // The deadline passes after the first statements of the pass.
        $clock = new class ($this->db) implements MonotonicClock {
            public function __construct(private readonly RowCountingSqliteConnection $db) {}

            public function now(): float
            {
                $passed = count(array_filter(
                    $this->db->counts,
                    static fn(StatementCount $count): bool => str_contains($count->sql, 'name_normalized < :to AND'),
                ));

                return $passed >= 3 ? SettingsRegistry::GENERAL_SEARCH_LIST_SECONDS + 1.0 : 0.0;
            }
        };
        $this->db->forget();
        $found = $this->searchRepository($clock)->search('brave', ['movie', 'series', 'album', 'person'], 50)->getValue();
        self::assertCount(0, $this->passes(), 'Names that start with the word fill the page.');
        self::assertFalse($found['stopped']);

        $this->db->forget();
        self::assertTrue($this->db->exec("UPDATE media_title_names SET name_normalized = 'z ' || name_normalized"));
        self::assertTrue($this->db->exec("UPDATE media_titles SET title_normalized = 'x ' || id"));
        self::assertTrue($this->db->exec("INSERT INTO fts5_search_title_names(fts5_search_title_names) VALUES ('rebuild')"));
        self::assertTrue($this->db->exec("INSERT INTO fts5_search_titles(fts5_search_titles) VALUES ('rebuild')"));
        $found = $this->searchRepository($clock)->search('brave', ['movie', 'series', 'album'], 50)->getValue();
        self::assertCount(3, $this->passes(), $this->report());
        self::assertTrue($found['stopped'] || $found['has_more']);
    }

    private function assertEveryStatementIsBounded(): void
    {
        foreach ($this->db->counts as $count) {
            if (in_array($count, $this->passes(), true)) {
                continue;
            }
            $limit = preg_match('/ LIMIT (\d+)$/', $count->sql, $matches) === 1 ? (int) $matches[1] : null;
            $byId = preg_match('/ IN \(:/', $count->sql) === 1 && count($count->bound) <= SettingsRegistry::GENERAL_SEARCH_FAST_SLICE + 20;
            self::assertTrue($byId || ($limit !== null && $limit <= 3_000), 'A statement with no bound: ' . $count->sql);
            if ($byId) {
                continue;
            }
            foreach ($this->plan($count) as $line) {
                self::assertStringNotContainsString('TEMP B-TREE', $line, 'A statement that sorts what it walks: ' . $count->sql);
                self::assertMatchesRegularExpression('/^(SEARCH|COMPOUND|LEFT|UNION|MERGE|RIGHT|LIST SUBQUERY|MULTI-INDEX|INDEX|SCAN \S+ VIRTUAL TABLE INDEX)/', $line, 'A statement that walks: ' . $count->sql);
            }
        }
    }

    /** @return list<string> */
    private function plan(StatementCount $count): array
    {
        // A statement the id operators build sorts one title's files, which the exception is for.
        if (str_contains($count->sql, 'FROM media_titles mt') || str_contains($count->sql, 'UNION')) {
            return [];
        }
        $statement = $this->db->prepare('EXPLAIN QUERY PLAN ' . $count->sql);
        self::assertNotFalse($statement);
        $result = $statement->execute();
        self::assertNotFalse($result);
        $lines = array_column($result->fetchAll(SQLITE3_ASSOC) ?: [], 'detail');
        $result->finalize();
        $statement->close();

        return array_map(RowCast::string(...), $lines);
    }

    /** @return list<StatementCount> the reads of a whole name index */
    private function passes(): array
    {
        return array_values(array_filter($this->db->counts, static fn(StatementCount $count): bool => preg_match(
            '/INDEXED BY idx_media_title\w*_search_name\s+WHERE ((?:mt\.)?title_normalized LIKE|\((?:mt\.)?kind IN |name_normalized >= :from AND name_normalized < :to AND )/',
            $count->sql,
        ) === 1));
    }

    private function rowsOutsidePasses(): int
    {
        $passes = $this->passes();

        return array_sum(array_map(
            static fn(StatementCount $count): int => in_array($count, $passes, true) ? 0 : $count->read(),
            $this->db->counts,
        ));
    }

    private function report(): string
    {
        $counts = $this->db->counts;
        usort($counts, static fn(StatementCount $left, StatementCount $right): int => $right->read() <=> $left->read());

        return implode("\n", array_map(
            static fn(StatementCount $count): string => $count->read() . ' ' . (preg_replace('/\s+/', ' ', $count->sql) ?? ''),
            array_slice($counts, 0, 8),
        ));
    }

    private static function stoppedClock(): MonotonicClock
    {
        return new class implements MonotonicClock {
            public function now(): float
            {
                return 0.0;
            }
        };
    }

    private static function passingClock(): MonotonicClock
    {
        return new class implements MonotonicClock {
            private float $now = 0.0;

            public function now(): float
            {
                return $this->now += SettingsRegistry::GENERAL_SEARCH_LIST_SECONDS + 1.0;
            }
        };
    }
}
