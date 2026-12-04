<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Repositories;

use App\Config\Automatic\AutomaticSettings;
use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\DateFormatterFactory;
use App\Web\Repositories\FolderGrowthBasis;
use App\Web\Repositories\FolderGrowthRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\FolderGrowthClock;

/** A fixed clock holds the chart's lookback and snapshot boundaries. */
final class FolderGrowthRepositoryMutationTest extends TestCase
{
    /**
     * The clock reads 2024-10-04 00:00:00 UTC, a Friday.
     *
     * @return iterable<string, array{string, int, string}>
     */
    public static function intervals(): iterable
    {
        yield 'day' => [' DAY ', 30, '2024-09-05'];
        yield 'week' => [' WEEK ', 12, '2024-07-15'];
        yield 'month' => [' MONTH ', 12, '2023-11-01'];
    }

    #[DataProvider('intervals')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testLookbackBoundsAndNormalizedGranularity(string $granularity, int $periods, string $firstStart): void
    {
        require_once dirname(__DIR__, 3) . '/Support/Web/FolderGrowthClock.php';
        FolderGrowthClock::$now = 1728000000;
        $db = new SqliteConnection(':memory:');
        try {
            self::assertTrue($db->exec('CREATE TABLE media_files (media_item_id INTEGER, file_path TEXT, file_size INTEGER, created_at TEXT, deleted_at TEXT); CREATE TABLE media_items (id INTEGER PRIMARY KEY, media_title_id INTEGER)'));
            self::assertTrue($db->exec("INSERT INTO media_files (file_path, file_size, created_at, deleted_at) VALUES ('/library/a.mkv', 100, '2020-01-01 00:00:00', NULL)"));
            $main = self::createStub(MainDatabase::class);
            $main->method('getDb')->willReturn($db);
            $result = $this->repository($main)->fetchFolderGrowth('/library', $granularity, FolderGrowthBasis::DateFound);
            self::assertTrue($result->isSuccess(), $result->getMessage());
            $payload = $result->getValue();
            self::assertSame(strtolower(trim($granularity)), $payload['granularity']);
            self::assertCount($periods, $payload['buckets']);
            self::assertSame(strtotime($firstStart . ' 00:00:00 UTC'), $payload['buckets'][0]['start_at_ts']);
            self::assertSame(['file_count' => 1, 'total_size_bytes' => 100], $payload['baseline']);
            self::assertSame(1728000000, $payload['buckets'][array_key_last($payload['buckets'])]['end_at_ts']);
            foreach ($payload['buckets'] as $bucket) {
                self::assertSame([1, 100], [$bucket['file_count'], $bucket['total_size_bytes']]);
            }
        } finally {
            $db->close();
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testSameBucketRemovalAndNegativeSizesDoNotInflateSnapshots(): void
    {
        require_once dirname(__DIR__, 3) . '/Support/Web/FolderGrowthClock.php';
        FolderGrowthClock::$now = 1728000000;
        $db = new SqliteConnection(':memory:');
        try {
            self::assertTrue($db->exec('CREATE TABLE media_files (media_item_id INTEGER, file_path TEXT, file_size INTEGER, created_at TEXT, deleted_at TEXT); CREATE TABLE media_items (id INTEGER PRIMARY KEY, media_title_id INTEGER)'));
            self::assertTrue($db->exec("INSERT INTO media_files (file_path, file_size, created_at, deleted_at) VALUES
                ('/library/a.mkv', -10, '2024-10-02 00:00:00', NULL),
                ('/library/b.mkv', 500, '2024-10-03 01:00:00', '2024-10-03 02:00:00'),
                ('/library/c.mkv', 75, '2024-10-03 01:00:00', NULL)"));
            $main = self::createStub(MainDatabase::class);
            $main->method('getDb')->willReturn($db);
            $result = $this->repository($main)->fetchFolderGrowth('/library', 'day', FolderGrowthBasis::DateFound);
            self::assertTrue($result->isSuccess(), $result->getMessage());
            $buckets = $result->getValue()['buckets'];
            self::assertSame([1, 2, 2], array_column($buckets, 'file_count'));
            self::assertSame([0, 75, 75], array_column($buckets, 'total_size_bytes'));
        } finally {
            $db->close();
        }
    }

    private function repository(MainDatabase $main): FolderGrowthRepository
    {
        $config = self::createStub(Config::class);
        $config->method('settingString')->willReturnCallback(
            static fn(string $key): string => $key === 'general.timezone' ? 'UTC' : 'iso',
        );

        return new FolderGrowthRepository(
            new \App\Core\Utils\SystemMonotonicClock(),
            $main,
            self::createStub(LoggerInterface::class),
            new SqliteRunnerFactory(),
            new DateFormatterFactory($config, new AutomaticSettings()),
        );
    }
}
