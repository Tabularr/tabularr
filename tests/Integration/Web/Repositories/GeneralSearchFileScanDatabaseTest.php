<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Repositories;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\RowCast;
use App\Web\Repositories\GeneralSearchFileScan;
use Closure;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Web\SearchDatabaseTest;

/** Pins that the walk reads every name once across its slices, and that it stops at its time limit. */
final class GeneralSearchFileScanDatabaseTest extends SearchDatabaseTest
{
    /** Three slices, the middle of which is one name that thousands of files share. */
    protected function setUp(): void
    {
        parent::setUp();
        $slice = SettingsRegistry::GENERAL_SEARCH_FILE_SLICE_ROWS;
        self::assertTrue($this->db->exec(
            "WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < {$slice} * 2 + 500)
             INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at)
             SELECT i, '/l/' || i || '/f', CASE
                        WHEN i <= 100 THEN printf('a%05d needle.mkv', i)
                        WHEN i <= {$slice} + 400 THEN 'Cover needle.jpg'
                        WHEN i = {$slice} * 2 + 500 THEN 'z last needle.mkv'
                        ELSE printf('m%05d.mkv', i)
                    END, 'mkv', 1, 1, '2026-01-01 00:00:00'
               FROM n",
        ));
    }

    public function testEveryNameIsReadOnceAcrossTheSlices(): void
    {
        $slice = SettingsRegistry::GENERAL_SEARCH_FILE_SLICE_ROWS;
        $found = $this->find(['needle'], $slice * 3, [], 0.0);

        self::assertTrue($found['complete']);
        self::assertCount($slice + 401, $found['ids']);
        self::assertSame($found['ids'], array_values(array_unique($found['ids'])));
        self::assertSame(1, $found['ids'][0]);
        self::assertSame($slice * 2 + 500, $found['ids'][$slice + 400]);
    }

    public function testItStopsAtTheTimeLimitWithWhatItHas(): void
    {
        $step = SettingsRegistry::GENERAL_SEARCH_FILE_SECONDS * 0.6;

        self::assertSame(['ids' => [], 'complete' => false], $this->find(['last needle'], 10, [], $step));
        self::assertSame(
            ['ids' => [1, 2], 'complete' => true],
            $this->find(['needle'], 2, [], 99.0),
            'A page that is full in time is complete.',
        );
        self::assertSame(['ids' => [5], 'complete' => false], $this->find(['a00005'], 10, [], 99.0), 'One slice is always read.');
    }

    public function testItReadsToTheEndWithinTheTimeLimit(): void
    {
        self::assertSame(
            ['ids' => [SettingsRegistry::GENERAL_SEARCH_FILE_SLICE_ROWS * 2 + 500], 'complete' => true],
            $this->find(['last needle'], 10, [], SettingsRegistry::GENERAL_SEARCH_FILE_SECONDS * 0.1),
        );
    }

    public function testTheFilesTheListShowsAreLeftOut(): void
    {
        self::assertSame(['ids' => [2, 4], 'complete' => true], $this->find(['needle'], 2, [1, 3], 0.0));
    }

    /**
     * A writer renames files after the first slice: one not yet read to a name the walk has
     * passed, and one already read to a name it has still to reach.
     */
    public function testAWriterBetweenTheSlicesMakesTheWalkLoseOrRepeatNoFile(): void
    {
        $slice = SettingsRegistry::GENERAL_SEARCH_FILE_SLICE_ROWS;
        $this->db->exec('PRAGMA journal_mode=WAL');
        $path = RowCast::string($this->db->querySingle("SELECT file FROM pragma_database_list WHERE name = 'main'"));
        $writer = new SqliteConnection($path);
        $writes = static function () use ($writer, $slice): void {
            $writer->exec("UPDATE media_files SET filename = 'a00000 needle.mkv' WHERE id = " . ($slice * 2 + 500));
            $writer->exec("UPDATE media_files SET filename = 'zz needle.mkv' WHERE id = 1");
        };

        $found = $this->scan(0.0, [2 => $writes])->find(['needle'], $slice * 3, []);
        $writer->close();

        self::assertTrue($found->isSuccess(), $found->getMessage());
        $ids = $found->getValue()['ids'];
        self::assertSame($ids, array_values(array_unique($ids)), 'No file is read twice.');
        self::assertContains($slice * 2 + 500, $ids, 'The file renamed behind the walk is still found.');
        self::assertTrue($found->getValue()['complete']);
        self::assertCount($slice + 401, $ids);
    }

    /**
     * A disk that a scan keeps busy makes a slice take seconds, so the walk starts with a short
     * one and reads shorter ones after a slow one, and looks at the clock between them.
     */
    public function testSlicesStartShortGrowWhileFastAndShrinkWhenSlow(): void
    {
        $this->db->forget();
        $this->find(['last needle'], 10, [], 0.0);
        $fast = $this->sliceRows();
        $this->db->forget();
        $this->find(['last needle'], 10, [], SettingsRegistry::GENERAL_SEARCH_FILE_SLOW_SLICE_SECONDS * 1.5);
        $slow = $this->sliceRows();

        self::assertSame(SettingsRegistry::GENERAL_SEARCH_FILE_FIRST_SLICE_ROWS, $fast[0]);
        self::assertSame(SettingsRegistry::GENERAL_SEARCH_FILE_SLICE_ROWS, max($fast), 'Fast slices grow to the longest.');
        self::assertSame(SettingsRegistry::GENERAL_SEARCH_FILE_FIRST_SLICE_ROWS, $slow[0]);
        self::assertLessThan($slow[0], $slow[1], 'A slow slice makes the next one shorter.');
        self::assertLessThanOrEqual(SettingsRegistry::GENERAL_SEARCH_FILE_FIRST_SLICE_ROWS * 2, array_sum($slow));
    }

    public function testTheWalkLeavesNoTransactionOpen(): void
    {
        $this->find(['needle'], 10, [], 0.0);
        $this->find(['last needle'], 10, [], SettingsRegistry::GENERAL_SEARCH_FILE_SECONDS * 0.6);

        self::assertTrue($this->db->exec('BEGIN'), 'The connection is back in autocommit.');
        $this->db->exec('ROLLBACK');
    }

    public function testAReadThatFailsIsAFailure(): void
    {
        $this->db->enableExceptions(false);
        $this->db->exec('DROP INDEX idx_media_files_sort_filename');

        self::assertTrue($this->scan(0.0)->find(['needle'], 2, [])->isFailure());
    }

    /**
     * @param non-empty-list<string> $terms
     * @param list<int> $except
     * @return array{ids: list<int>, complete: bool}
     */
    private function find(array $terms, int $limit, array $except, float $secondsPerLook): array
    {
        $found = $this->scan($secondsPerLook)->find($terms, $limit, $except);
        self::assertTrue($found->isSuccess(), $found->getMessage());

        return $found->getValue();
    }

    /**
     * The names each slice of the last walk spanned, read off its statements' OFFSET.
     *
     * @return list<int>
     */
    private function sliceRows(): array
    {
        $rows = [];
        foreach ($this->db->counts as $count) {
            if (preg_match('/ OFFSET (\d+)/', $count->sql, $match) === 1) {
                $rows[] = (int) $match[1] + 1;
            }
        }

        return $rows;
    }

    /** @param array<int, Closure(): void> $atLook what runs when the clock is read for that time */
    private function scan(float $secondsPerLook, array $atLook = []): GeneralSearchFileScan
    {
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $clock = new class ($secondsPerLook, $atLook) implements MonotonicClock {
            private float $now = 0.0;

            private int $looks = 0;

            /** @param array<int, Closure(): void> $atLook */
            public function __construct(private readonly float $step, private readonly array $atLook) {}

            public function now(): float
            {
                ($this->atLook[++$this->looks] ?? null)?->__invoke();

                return $this->now += $this->step;
            }
        };

        return new GeneralSearchFileScan($clock, $main, new SpyLogger(), new SqliteRunnerFactory());
    }
}
