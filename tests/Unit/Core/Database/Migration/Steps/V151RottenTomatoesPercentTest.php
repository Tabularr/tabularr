<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V151RottenTomatoesPercent;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationFailureConnection;

/** Pins the Rotten Tomatoes rescale, its rerun guard and atomic failure, on the real schema. */
final class V151RottenTomatoesPercentTest extends TestCase
{
    private MigrationFailureConnection $db;
    private SchemaDdlOperations $ddl;
    private LoggerInterface $logger;

    protected function setUp(): void
    {
        $this->db = new MigrationFailureConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $this->logger = self::createStub(LoggerInterface::class);
        $this->ddl = new SchemaDdlOperations($main, $this->logger);
        (new CurrentSchema($main, $this->ddl))->create();
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES
            (1, 'radarr', 'Radarr', 'radarr'), (2, 'radarr-4k', 'Radarr 4K', 'radarr'), (3, 'plex', 'Plex', 'plex')");
        $this->exec("INSERT INTO media_titles (id, title_path, created_at, updated_at) VALUES
            (1, '/m/Zulu', 'now', 'now'), (2, '/m/B', 'now', 'now'), (3, '/m/C', 'now', 'now'),
            (4, '/m/D', 'now', 'now'), (5, '/m/E', 'now', 'now')");
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /**
     * Zulu has two Radarr rows, 97% and 96%, and its merged value is the first connection's.
     * Title 2 scored 5%, below the 100 that marks the scaling, and title 3 scored zero.
     * Titles 4 and 5 merged Plex's percent, which already reads as a percent.
     */
    public function testDividesEveryMediaManagerScoreAndTheMergedValuesTheyGave(): void
    {
        $this->seedScaled();

        $step = new V151RottenTomatoesPercent();
        self::assertSame(151, $step->targetVersion());
        foreach ([1, 2] as $run) {
            $result = $step->apply($this->db, $this->ddl, $this->logger)->log(new ResultHandler($this->logger));
            self::assertTrue($result->isSuccess(), "Run {$run}: " . $result->getMessage());
            self::assertSame([1 => 97, 2 => 96, 3 => 5, 4 => 0, 5 => null], $this->mediaManagerScores(), "Run {$run}");
            self::assertSame([1 => 97, 2 => 5, 3 => 0, 4 => 88, 5 => 90], $this->mergedScores(), "Run {$run}");
            self::assertSame([1 => 95, 2 => 88, 3 => 90], $this->mediaServerScores(), "Run {$run}");
        }
    }

    public function testScoresAlreadyStoredAsAPercentAreLeftAlone(): void
    {
        $this->exec("INSERT INTO mediamanager_titles (id, media_title_id, connection_id, service, rating_rt_critic, created_at, updated_at) VALUES
            (1, 1, 1, 'radarr', 97, 'now', 'now'), (2, 2, 1, 'radarr', 50, 'now', 'now')");
        $this->exec('INSERT INTO media_title_details (media_title_id, rating_rt_critic) VALUES (1, 97), (2, 50)');

        $result = (new V151RottenTomatoesPercent())->apply($this->db, $this->ddl, $this->logger)->log(new ResultHandler($this->logger));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([1 => 97, 2 => 50], $this->mediaManagerScores());
        self::assertSame([1 => 97, 2 => 50], $this->mergedScores());
    }

    #[DataProvider('failures')]
    public function testFailureRollsBackEveryScore(string $operation, string $needle): void
    {
        $this->seedScaled();
        $this->db->failNext($operation, $needle);

        $result = (new V151RottenTomatoesPercent())->apply($this->db, $this->ddl, $this->logger)->log(new ResultHandler($this->logger));

        self::assertTrue($result->isFailure());
        self::assertSame([1 => 970, 2 => 960, 3 => 50, 4 => 0, 5 => null], $this->mediaManagerScores());
        self::assertSame([1 => 970, 2 => 50, 3 => 0, 4 => 88, 5 => 90], $this->mergedScores());
    }

    /** @return array<string, array{string, string}> */
    public static function failures(): array
    {
        return [
            'begin'   => ['exec', 'BEGIN IMMEDIATE'],
            'probe'   => ['prepare', 'WHERE rating_rt_critic > 100'],
            'details' => ['prepare', 'UPDATE media_title_details'],
            'titles'  => ['prepare', 'UPDATE mediamanager_titles'],
            'commit'  => ['exec', 'COMMIT'],
        ];
    }

    /** Stores the scores as the times-ten sync and the merge left them. */
    private function seedScaled(): void
    {
        $this->exec("INSERT INTO mediamanager_titles (id, media_title_id, connection_id, service, rating_rt_critic, created_at, updated_at) VALUES
            (1, 1, 1, 'radarr', 970, 'now', 'now'),
            (2, 1, 2, 'radarr', 960, 'now', 'now'),
            (3, 2, 1, 'radarr', 50, 'now', 'now'),
            (4, 3, 1, 'radarr', 0, 'now', 'now'),
            (5, 4, 1, 'radarr', NULL, 'now', 'now')");
        $this->exec("INSERT INTO mediaserver_titles (id, media_title_id, connection_id, service, remote_id, rating_rt_critic, created_at, updated_at) VALUES
            (1, 1, 3, 'plex', 't1', 95, 'now', 'now'),
            (2, 4, 3, 'plex', 't4', 88, 'now', 'now'),
            (3, 5, 3, 'plex', 't5', 90, 'now', 'now')");
        $this->exec('INSERT INTO media_title_details (media_title_id, rating_rt_critic) VALUES
            (1, 970), (2, 50), (3, 0), (4, 88), (5, 90)');
    }

    /** @return array<int, int|null> */
    private function mediaManagerScores(): array
    {
        return $this->pairs('SELECT id, rating_rt_critic FROM mediamanager_titles ORDER BY id');
    }

    /** @return array<int, int|null> */
    private function mergedScores(): array
    {
        return $this->pairs('SELECT media_title_id, rating_rt_critic FROM media_title_details ORDER BY media_title_id');
    }

    /** @return array<int, int|null> */
    private function mediaServerScores(): array
    {
        return $this->pairs('SELECT id, rating_rt_critic FROM mediaserver_titles ORDER BY id');
    }

    /** @return array<int, int|null> */
    private function pairs(string $sql): array
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result);
        $pairs = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $pairs[RowCast::int($row[0] ?? null)] = RowCast::nullableInt($row[1] ?? null);
        }

        return $pairs;
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
    }
}
