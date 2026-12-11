<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V319EpisodeGroupsJudgeTabularrOnly;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V319EpisodeGroupsJudgeTabularrOnly.php
 *
 * V319 marks every series as owed a new Episode Matching group, because the rules no longer read
 * what a media server shows, keeps each stored group until the background runner stores the new
 * one, adds a row for a series that has none, leaves a movie alone, and a second run does the same
 * again.
 */
final class V319EpisodeGroupsJudgeTabularrOnlyTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string NOW = '2026-12-11 12:00:00';

    private MainDatabase $main;

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('episode-groups-judge-tabularr');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);
        $logger = self::createStub(LoggerInterface::class);
        $this->main = new MainDatabase(new SystemMonotonicClock(), $config, $logger);
        $this->db = $this->main->getDb();
        (new CurrentSchema($this->main, new SchemaDdlOperations($this->main, $logger)))->create();
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testEverySeriesIsOwedANewGroupingAndAMovieIsLeftAlone(): void
    {
        foreach ([[1, 'series'], [2, 'series'], [3, 'movie']] as [$id, $kind]) {
            $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES ({$id}, 'Title {$id}', '/media/Title {$id}', '{$kind}', '" . self::NOW . "', '" . self::NOW . "')");
        }
        $this->exec('DELETE FROM cache_episode_order_groups WHERE media_title_id = 2');
        $this->exec("UPDATE cache_episode_order_groups SET review_group = 'switch', owed = 0");
        $step = new V319EpisodeGroupsJudgeTabularrOnly();
        self::assertSame(319, $step->targetVersion());

        self::assertTrue($this->apply($step));
        self::assertSame([[1, 'switch', 1], [2, null, 1]], $this->storedRows(), 'Every series is owed a new grouping, its stored group kept until then, and a movie has no row.');

        $this->exec('UPDATE cache_episode_order_groups SET owed = 0');
        self::assertTrue($this->apply($step), 'A second run succeeds.');
        self::assertSame([[1, 'switch', 1], [2, null, 1]], $this->storedRows());
    }

    /** @return list<array{0: int, 1: string|null, 2: int}> Each stored row as its series, group, and whether it is owed. */
    private function storedRows(): array
    {
        $result = $this->db->query('SELECT media_title_id, review_group, owed FROM cache_episode_order_groups ORDER BY media_title_id');
        self::assertNotFalse($result);
        $out = [];
        while (is_array($row = $result->fetchArray(SQLITE3_ASSOC))) {
            $out[] = [RowCast::int($row['media_title_id'] ?? null), RowCast::nullableString($row['review_group'] ?? null), RowCast::int($row['owed'] ?? null)];
        }

        return $out;
    }

    private function apply(V319EpisodeGroupsJudgeTabularrOnly $step): bool
    {
        $logger = self::createStub(LoggerInterface::class);

        return $step->apply($this->db, new SchemaDdlOperations($this->main, $logger), $logger)->isSuccess();
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
    }
}
