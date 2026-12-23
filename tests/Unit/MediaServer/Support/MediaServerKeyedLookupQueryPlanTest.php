<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Support;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Merge\MetadataMergeService;
use App\MediaServer\MediaServerService;
use App\MediaServer\Support\MediaServerWinningRow;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Pins that a media server's row of one title, season, episode, or file is read by the index of
 * that title, season, episode, or file, and never by an index that leads with the service.
 *
 * A media server's tables hold every service's rows, so a service matches about a third of a
 * table, and the indexes of the date added lead with it. SQLite has no statistics for an index
 * until an ANALYZE reads it, and a database a new user starts has none at all, so the planner
 * then guesses that the service narrows the rows as well as the episode does, and chose the index
 * of the date added: each episode's lookup read every row of its service, and a series episode's
 * detail took 62 s on a library of more than 500,000 files. {@see MediaServerWinningRow::servicePredicate()}
 * writes the service as `+p.service`, which no index can serve.
 *
 * A just-migrated schema has no statistics, as a new user's database has, and the planner's choice
 * shows at prepare time at any data size, so this runs against an empty migrated schema.
 */
final class MediaServerKeyedLookupQueryPlanTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tmpDir;

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->tmpDir = $this->createTemporaryDirectory('keyed-lookup-plan');
        $mainDatabase = new MainDatabase(new SystemMonotonicClock(), $this->config(), $this->silentLogger());
        (new SchemaMigrator(
            new SystemMonotonicClock(),
            $mainDatabase,
            $this->silentLogger(),
            new RuntimeDatabase($this->silentLogger(), $this->tmpDir),
            new CacheSchema($this->silentLogger()),
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        ))->migrate();
        $this->db = $mainDatabase->getDb();
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testTheSchemaHasNoStatisticsAsANewUsersDatabaseHasNone(): void
    {
        $stats = $this->db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name = 'sqlite_stat1'");

        self::assertTrue($stats === 0 || $this->db->querySingle('SELECT COUNT(*) FROM sqlite_stat1') === 0);
    }

    /** @return array<string, array{'mediaserver_volumes'|'mediaserver_entries'|'mediaserver_files', string}> */
    public static function subRowTables(): array
    {
        return [
            'season' => ['mediaserver_volumes', 'media_volume_id'],
            'episode' => ['mediaserver_entries', 'media_entry_id'],
            'file' => ['mediaserver_files', 'media_file_id'],
        ];
    }

    /** @param 'mediaserver_volumes'|'mediaserver_entries'|'mediaserver_files' $table */
    #[DataProvider('subRowTables')]
    public function testTheWinningRowOfOneRowIsReadByItsOwnIndex(string $table, string $key): void
    {
        foreach (MediaServerService::cases() as $service) {
            $plan = $this->plan('SELECT ' . MediaServerWinningRow::subRowWinningIdSubquery(
                $table,
                'p.' . $key . ' = 1' . MediaServerWinningRow::servicePredicate('p', $service),
            ));

            self::assertStringNotContainsString('(service=?)', $plan, $table . ' is read by its service: ' . $plan);
            self::assertMatchesRegularExpression('/SEARCH p USING (COVERING )?INDEX \S+ \(' . $key . '=\?/', $plan, $table . ' is not read by its own row: ' . $plan);
        }
    }

    public function testTheWinningTitleRowIsReadByTheTitlesIndex(): void
    {
        foreach (MediaServerService::cases() as $service) {
            $plan = $this->plan('SELECT ' . MediaServerWinningRow::titleLibrariesSubquery('1', $service));

            self::assertStringNotContainsString('(service=?)', $plan, 'The title row is read by its service: ' . $plan);
            self::assertStringContainsString('(media_title_id=?)', $plan, 'Plan: ' . $plan);
        }
    }

    /**
     * The read a series episode's detail runs, through {@see MetadataMergeService::fromOwnFiles()},
     * and the read of its seasons, each exactly as the merge builds it.
     */
    public function testTheMergeReadsOfATitlesEpisodesAndSeasonsNeverReadAServiceWhole(): void
    {
        $bindings = (new \ReflectionMethod(MetadataMergeService::class, 'titleBindings'))->invoke(null, [1]);
        foreach (['memberSelect', 'groupSelect'] as $method) {
            $flags = $method === 'memberSelect' ? [true, true, true] : [true, true];
            $built = (new \ReflectionMethod(MetadataMergeService::class, $method))->invoke(null, $bindings, ...$flags);
            self::assertIsArray($built);
            self::assertIsArray($built[1]);
            $plan = $this->plan(Cast::toString($built[0]), self::bindings($built[1]));

            self::assertStringNotContainsString('(service=?)', $plan, $method . ' reads a media server row by its service: ' . $plan);
        }
    }

    /**
     * @param array<array-key, mixed> $bindings
     * @return array<string, int|string>
     */
    private static function bindings(array $bindings): array
    {
        $values = [];
        foreach ($bindings as $name => $binding) {
            $value = is_array($binding) ? ($binding[0] ?? null) : null;
            $values[(string) $name] = is_int($value) ? $value : Cast::toString($value);
        }

        return $values;
    }

    /** @param array<string, int|string> $bindings */
    private function plan(string $sql, array $bindings = []): string
    {
        $stmt = $this->db->prepare('EXPLAIN QUERY PLAN ' . $sql);
        self::assertNotFalse($stmt, 'EXPLAIN prepare failed: ' . $this->db->lastErrorMsg());
        foreach ($bindings as $name => $value) {
            $stmt->bindValue($name, $value, is_int($value) ? SQLITE3_INTEGER : SQLITE3_TEXT);
        }
        $result = $stmt->execute();
        self::assertNotFalse($result);
        $details = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $details[] = Cast::toString($row['detail'] ?? '');
        }
        $result->finalize();

        return implode(' | ', $details);
    }

    private function config(): Config
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->tmpDir);

        return $config;
    }

    private function silentLogger(): LoggerInterface
    {
        return self::createStub(LoggerInterface::class);
    }
}
