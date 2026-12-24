<?php

declare(strict_types=1);

namespace Tests\Integration\Core\Database;

use App\Core\Database\MainDatabase;
use App\Core\Database\ProviderYears;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\MetadataProvider\Support\ShownTitleIdentity;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/Core/Database/ProviderYears.php
 *
 * The stored year of each title is the one its providers give after every kind of write that can change
 * it, and what the triggers leave is what working out every title again gives.
 */
final class ProviderYearsTest extends TestCase
{
    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        (new CurrentSchema($main, new SchemaDdlOperations($main, self::createStub(LoggerInterface::class))))->create();
        // TheTVDB twice, so one provider has a lowest connection, and TMDB.
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'a', 'TVDB', 'thetvdb'), (2, 'b', 'TVDB 2', 'thetvdb'), (3, 'c', 'TMDB', 'themoviedb')");
        foreach ([1 => 'NULL', 2 => '1999', 3 => 'NULL'] as $id => $year) {
            $this->exec("INSERT INTO media_titles (id, title, title_path, release_year, kind, created_at, updated_at) VALUES ({$id}, 'T{$id}', '/tv/T{$id}', {$year}, 'series', 'now', 'now')");
        }
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testEveryWriteThatCanChangeAYearLeavesTheYearItsProvidersGive(): void
    {
        $row = static fn(int $id, int $title, int $connection, string $year): string => "INSERT INTO metadataprovider_titles (id, media_title_id, connection_id, service, provider_id, match_kind, year, created_at, updated_at)
            VALUES ({$id}, {$title}, {$connection}, '" . ($connection === 3 ? 'themoviedb' : 'thetvdb') . "', '{$id}', 'search', {$year}, 'now', 'now')";
        $order = static fn(string $value): string => "INSERT INTO app_settings (setting_key, setting_value) VALUES ('metadata.field_precedence', '{$value}')";
        $writes = [
            'TMDB finds the title' => [$row(1, 1, 3, '2005'), [1 => 2005]],
            'TheTVDB, which comes first, finds it too' => [$row(2, 1, 1, '2004'), [1 => 2004]],
            'a second connection of TheTVDB gives nothing while the first does' => [$row(3, 1, 2, '1990'), [1 => 2004]],
            'a title with a year of its own keeps the year of its provider apart' => [$row(4, 2, 3, '2010'), [1 => 2004, 2 => 2010]],
            'TheTVDB answers another year' => ['UPDATE metadataprovider_titles SET year = 2006 WHERE id = 2', [1 => 2006, 2 => 2010]],
            'the row that counts holds no year, so TMDB answers' => ['UPDATE metadataprovider_titles SET year = NULL WHERE id = 2', [1 => 2005, 2 => 2010]],
            'the first connection of TheTVDB is turned off' => ['UPDATE connections SET enabled = 0 WHERE id = 1', [1 => 1990, 2 => 2010]],
            'and TMDB is deleted' => ["UPDATE connections SET deleted_at = 'now' WHERE id = 3", [1 => 1990]],
            'TMDB is brought back' => ['UPDATE connections SET deleted_at = NULL WHERE id = 3', [1 => 1990, 2 => 2010]],
            'the Year field puts TMDB first' => [$order('{"release_year":["themoviedb","thetvdb"]}'), [1 => 2005, 2 => 2010]],
            'the Year field uses TheTVDB alone' => ["UPDATE app_settings SET setting_value = '{\"release_year\":[\"thetvdb\",\"-\",\"themoviedb\"]}' WHERE setting_key = 'metadata.field_precedence'", [1 => 1990]],
            'the Year field has no order of its own' => ["DELETE FROM app_settings WHERE setting_key = 'metadata.field_precedence'", [1 => 1990, 2 => 2010]],
            'the main order puts TMDB first' => ["UPDATE app_settings SET setting_value = '[\"themoviedb\",\"thetvdb\"]' WHERE setting_key = 'metadata.source_precedence'", [1 => 2005, 2 => 2010]],
            'the setting is deleted' => ["UPDATE app_settings SET deleted_at = 'now' WHERE setting_key = 'metadata.source_precedence'", [1 => 1990, 2 => 2010]],
            'a row moves to another title, as a merge moves it' => ['UPDATE metadataprovider_titles SET media_title_id = 3 WHERE id = 3', [1 => 2005, 2 => 2010, 3 => 1990]],
            'a row goes' => ['DELETE FROM metadataprovider_titles WHERE id = 1', [2 => 2010, 3 => 1990]],
            'the last row of a title goes, and the title with it' => ['DELETE FROM metadataprovider_titles WHERE id = 4; DELETE FROM media_titles WHERE id = 2', [3 => 1990]],
            'another setting is saved' => ["INSERT INTO app_settings (setting_key, setting_value) VALUES ('task.x', '[\"themoviedb\"]')", [3 => 1990]],
        ];
        foreach ($writes as $write => [$sql, $years]) {
            $this->exec($sql);
            self::assertSame($years, $this->years(), $write);
            $this->exec('BEGIN; DELETE FROM media_title_provider_years; ' . ProviderYears::writeSql('IN (SELECT id FROM media_titles)'));
            self::assertSame($years, $this->years(), $write . ', worked out again');
            $this->exec('ROLLBACK');
        }
    }

    /** A write that gives the row the values it holds, as every fetch does, writes no year. */
    public function testAFetchThatFindsNothingNewWritesNoYear(): void
    {
        $this->exec("INSERT INTO metadataprovider_titles (id, media_title_id, connection_id, service, provider_id, match_kind, year, created_at, updated_at) VALUES (1, 1, 3, 'themoviedb', '1', 'search', 2005, 'now', 'now')");
        $before = $this->db->querySingle("SELECT changes FROM app_table_changes WHERE name = 'media_title_provider_years'");
        $this->exec("UPDATE metadataprovider_titles SET media_title_id = 1, connection_id = 3, service = 'themoviedb', year = 2005, updated_at = 'later'");
        $this->exec("UPDATE app_settings SET setting_value = setting_value, updated_at = 'later' WHERE setting_key = 'metadata.source_precedence'");

        self::assertSame($before, $this->db->querySingle("SELECT changes FROM app_table_changes WHERE name = 'media_title_provider_years'"));
        self::assertSame(2005, $this->db->querySingle('SELECT ' . ShownTitleIdentity::titleYearSql() . ' FROM media_titles mt WHERE mt.id = 1'));
        self::assertSame(1999, $this->db->querySingle('SELECT ' . ShownTitleIdentity::titleYearSql() . ' FROM media_titles mt WHERE mt.id = 2'));
    }

    /** @return array<int, int> */
    private function years(): array
    {
        $years = [];
        $read = $this->db->query('SELECT media_title_id, year FROM media_title_provider_years ORDER BY media_title_id');
        self::assertNotFalse($read);
        while (($row = $read->fetchArray(SQLITE3_NUM)) !== false) {
            $years[RowCast::int($row[0])] = RowCast::int($row[1]);
        }

        return $years;
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg() . "\n" . $sql);
    }
}
