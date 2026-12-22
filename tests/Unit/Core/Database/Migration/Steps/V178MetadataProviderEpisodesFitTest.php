<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\Steps\V178MetadataProviderEpisodesFit;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Utils\RowCast;
use Tests\Support\Database\EpisodeMapOnTheProviderRow;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * V178 fills `episodes_fit` for a row with episodes by the merge's rule: 1 when the stored order
 * holds every episode on disk outside season 0, 0 when it lacks one, by absolute number in
 * Absolute. A row with no episodes stays NULL, and applying it twice changes nothing.
 */
final class V178MetadataProviderEpisodesFitTest extends LibraryMutationDatabaseTest
{
    private const string NOW = '2026-11-14 12:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        EpisodeMapOnTheProviderRow::main($this->db);
    }

    public function testItTargetsOneHundredSeventyEight(): void
    {
        self::assertSame(178, (new V178MetadataProviderEpisodesFit())->targetVersion());
    }

    public function testEachRowWithEpisodesIsFilledByTheMergesRule(): void
    {
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (3, 'tmdb-3', 'TMDB', 'themoviedb')");
        foreach ([1 => 'aired', 2 => 'aired', 3 => 'absolute', 4 => null] as $title => $order) {
            $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES ({$title}, '/tv/{$title}', 'series', '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec('INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (' . ($title * 10) . ", {$title}, 1, '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec('INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (' . ($title * 10 + 1) . ", {$title}, 0, '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec('INSERT INTO media_entries (media_volume_id, media_title_id, number, absolute_number, created_at, updated_at) VALUES (' . ($title * 10) . ", {$title}, 1, 1, '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec('INSERT INTO media_entries (media_volume_id, media_title_id, number, absolute_number, created_at, updated_at) VALUES (' . ($title * 10) . ", {$title}, 2, 2, '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec('INSERT INTO media_entries (media_volume_id, media_title_id, number, created_at, updated_at) VALUES (' . ($title * 10 + 1) . ", {$title}, 1, '" . self::NOW . "', '" . self::NOW . "')");
            $episodes = $order === null ? 'NULL' : "'" . self::NOW . "'";
            $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, episode_order, episodes_fetched_at, created_at, updated_at)
                VALUES ({$title}, 3, 'themoviedb', '{$title}', 'source_id', " . ($order === null ? 'NULL' : "'{$order}'") . ", {$episodes}, '" . self::NOW . "', '" . self::NOW . "')");
        }
        // Title 1 holds both episodes, title 2 lacks S01E02, and title 3 holds both by absolute
        // number under another season. No title holds the special, which never counts.
        foreach ([[1, 1, 1, null], [1, 1, 2, null], [2, 1, 1, null], [3, 5, 1, 1], [3, 5, 2, 2]] as [$title, $season, $number, $absolute]) {
            $this->exec("INSERT INTO metadataprovider_entries (media_title_id, connection_id, service, season_number, episode_number, absolute_number, fetched_at, created_at, updated_at)
                VALUES ({$title}, 3, 'themoviedb', {$season}, {$number}, " . ($absolute ?? 'NULL') . ", '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        }
        $this->exec('UPDATE metadataprovider_titles SET episodes_fit = NULL');
        $step = new V178MetadataProviderEpisodesFit();
        $ddl = new SchemaDdlOperations($this->main, $this->logger);

        self::assertTrue($step->apply($this->db, $ddl, $this->logger)->isSuccess());
        self::assertTrue($step->apply($this->db, $ddl, $this->logger)->isSuccess());

        $fit = [];
        foreach ($this->rows('SELECT media_title_id, episodes_fit FROM metadataprovider_titles ORDER BY media_title_id') as $row) {
            $fit[RowCast::int($row['media_title_id'] ?? null)] = RowCast::nullableInt($row['episodes_fit'] ?? null);
        }
        self::assertSame([1 => 1, 2 => 0, 3 => 1, 4 => null], $fit);
    }
}
