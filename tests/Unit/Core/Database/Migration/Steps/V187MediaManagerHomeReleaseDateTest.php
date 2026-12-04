<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\Steps\V187MediaManagerHomeReleaseDate;
use App\Core\Database\Schema\SchemaDdlOperations;
use Tests\Support\Database\ChangeCountsBeforeV279;
use Tests\Support\LibraryMutationDatabaseTest;

/** V187 adds the home release date to a media manager title, keeps every title, and a second run changes nothing. */
final class V187MediaManagerHomeReleaseDateTest extends LibraryMutationDatabaseTest
{
    private const string NOW = '2026-11-17 12:00:00';

    public function testItTargetsOneHundredEightySeven(): void
    {
        self::assertSame(187, (new V187MediaManagerHomeReleaseDate())->targetVersion());
    }

    public function testTheColumnIsAddedOnceAndATitleKeepsItsReleaseDate(): void
    {
        ChangeCountsBeforeV279::main($this->db);
        $this->exec('ALTER TABLE mediamanager_titles DROP COLUMN home_release_date');
        $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (1, '/movies/Movie (2007)', 'movie', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'radarr', 'Radarr', 'radarr')");
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, release_date, created_at, updated_at) VALUES (1, 1, 'radarr', '2009-02-28', '" . self::NOW . "', '" . self::NOW . "')");
        $step = new V187MediaManagerHomeReleaseDate();
        $ddl = new SchemaDdlOperations($this->main, $this->logger);

        self::assertTrue($step->apply($this->db, $ddl, $this->logger)->isSuccess());
        self::assertTrue($step->apply($this->db, $ddl, $this->logger)->isSuccess());

        self::assertSame(
            [['release_date' => '2009-02-28', 'home_release_date' => null]],
            $this->rows('SELECT release_date, home_release_date FROM mediamanager_titles'),
        );
    }
}
