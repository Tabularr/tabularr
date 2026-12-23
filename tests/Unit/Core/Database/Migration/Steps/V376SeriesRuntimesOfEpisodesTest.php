<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\Steps\V376SeriesRuntimesOfEpisodes;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Utils\RowCast;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V376SeriesRuntimesOfEpisodes.php
 *
 * A series an earlier version stored with its last episode's length gets the usual length of its
 * stored episodes, and a series whose episodes were never fetched keeps no length nobody can know.
 */
final class V376SeriesRuntimesOfEpisodesTest extends LibraryMutationDatabaseTest
{
    private const string NOW = '2026-12-22 12:00:00';

    public function testEachSeriesTakesTheUsualLengthOfItsStoredEpisodes(): void
    {
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (3, 'tmdb-3', 'TMDB', 'themoviedb'), (4, 'tvdb-4', 'TheTVDB', 'thetvdb')");
        $this->title(1, 'series', 'themoviedb', 3060.0, [[0, 300.0], [0, 300.0], [0, 300.0], [1, 1320.0], [1, 1320.0], [1, 1380.0], [2, null], [2, 1320.0], [2, 3060.0]]);
        $this->title(2, 'series', 'thetvdb', 1500.0, [[1, 720.0], [1, 1440.0]]);
        $this->title(3, 'series', 'themoviedb', 2700.0, [[1, null]]);
        $this->title(4, 'series', 'themoviedb', 2700.0, [], fetched: false);
        $this->title(5, 'series', 'thetvdb', 2700.0, [], fetched: false);
        $this->title(6, 'movie', 'themoviedb', 6000.0, [], fetched: false);
        $this->title(7, 'series', 'themoviedb', 1320.0, [[1, 1320.0]]);
        $expected = [1 => 1320.0, 2 => 1440.0, 3 => 2700.0, 4 => null, 5 => 2700.0, 6 => 6000.0, 7 => 1320.0];

        $step = new V376SeriesRuntimesOfEpisodes();
        self::assertSame(376, $step->targetVersion());
        foreach (['first', 'second'] as $run) {
            self::assertTrue($step->apply($this->main->getDb(), new SchemaDdlOperations($this->main, $this->logger), $this->logger)->isSuccess(), $run);
            self::assertSame($expected, $this->durations(), $run);
        }
    }

    /** @param list<array{int, float|null}> $episodes The season and the length of each. */
    private function title(int $id, string $kind, string $service, float $duration, array $episodes, bool $fetched = true): void
    {
        $connection = $service === 'themoviedb' ? 3 : 4;
        $at = $fetched ? "'" . self::NOW . "'" : 'NULL';
        $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES ({$id}, '/library/{$id}', '{$kind}', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, duration, fetched_at, episodes_fetched_at, created_at, updated_at)
            VALUES ({$id}, {$connection}, '{$service}', '{$id}', 'source_id', {$duration}, '" . self::NOW . "', {$at}, '" . self::NOW . "', '" . self::NOW . "')");
        foreach ($episodes as $index => [$season, $length]) {
            $this->exec("INSERT INTO metadataprovider_entries (media_title_id, connection_id, service, season_number, episode_number, provider_id, duration, fetched_at, created_at, updated_at)
                VALUES ({$id}, {$connection}, '{$service}', {$season}, " . ($index + 1) . ", '{$index}', " . ($length ?? 'NULL') . ", '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        }
    }

    /** @return array<int, float|null> */
    private function durations(): array
    {
        $found = $this->main->getDb()->query('SELECT media_title_id, duration FROM metadataprovider_titles ORDER BY media_title_id');
        self::assertNotFalse($found);
        $durations = [];
        while (($row = $found->fetchArray(SQLITE3_ASSOC)) !== false) {
            $durations[RowCast::int($row['media_title_id'] ?? null)] = RowCast::nullableFloat($row['duration'] ?? null);
        }

        return $durations;
    }
}
