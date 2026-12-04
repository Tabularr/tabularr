<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\Steps\V273SourceNumbers;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\NamesBeforeTableFamilies;

/**
 * V273 adds the season and episode numbers each source shows and Sonarr's figures of a season, makes
 * the next read of a Jellyfin or Emby library of series a full one, and moves a saved preset's Not
 * Sent to Plex columns to the Plex groups. Applying it twice changes nothing more.
 */
final class V273SourceNumbersTest extends LibraryMutationDatabaseTest
{
    protected function setUp(): void
    {
        parent::setUp();
        NamesBeforeTableFamilies::main($this->db);
        foreach (['mediaserver_volumes' => ['volume_number'], 'mediamanager_volumes' => ['volume_number', 'episode_file_count', 'total_episode_count', 'size_on_disk'], 'mediamanager_entries' => ['volume_number', 'entry_number']] as $table => $columns) {
            foreach ($columns as $column) {
                $this->exec("ALTER TABLE {$table} DROP COLUMN {$column}");
            }
        }
    }

    public function testItTargetsTwoHundredSeventyTwoAndOwesAScanAndUpdate(): void
    {
        $step = new V273SourceNumbers();

        self::assertSame(273, $step->targetVersion());
        self::assertNotSame('', $step->describe());
        self::assertSame(['scan-and-update'], array_map(static fn($refresh): string => $refresh->preset, $step->owedRefreshes()));
    }

    public function testTheColumnsArriveEmptyAndTwiceIsOnce(): void
    {
        $this->apply();
        $this->apply();

        foreach (['mediaserver_volumes' => 'volume_number', 'mediamanager_volumes' => 'size_on_disk', 'mediamanager_entries' => 'entry_number'] as $table => $column) {
            self::assertContains($column, array_column($this->rows("PRAGMA table_info({$table})"), 'name'));
        }
    }

    public function testAJellyfinOrEmbyLibraryOfSeriesIsReadInFullNext(): void
    {
        $this->exec('DELETE FROM mediaserver_libraries');
        $this->exec("INSERT INTO connections (id, config_key, type, name, created_at, updated_at) VALUES (1, 'lab-jellyfin', 'jellyfin', 'J', '2026-12-01', '2026-12-01')");
        foreach ([[1, 'jellyfin', 'tvshows'], [2, 'emby', null], [3, 'jellyfin', 'movies'], [4, 'emby', 'music'], [5, 'plex', 'show']] as [$id, $service, $type]) {
            $this->exec(sprintf(
                "INSERT INTO mediaserver_libraries (connection_id, service, remote_library_id, library_type, remote_saved_watermark, last_walked_at, created_at, updated_at) VALUES (1, '%s', '%d', %s, 5, '2026-12-01', '2026-12-01', '2026-12-01')",
                $service,
                $id,
                $type === null ? 'NULL' : "'" . $type . "'",
            ));
        }

        $this->apply();

        self::assertSame(
            [1 => null, 2 => null, 3 => 5, 4 => 5, 5 => 5],
            array_column($this->rows('SELECT CAST(remote_library_id AS INTEGER) AS id, remote_saved_watermark FROM mediaserver_libraries ORDER BY 1'), 'remote_saved_watermark', 'id'),
        );
    }

    /** A saved column keeps its width and its name at the new key, and a preset without one is left as it is. */
    public function testASavedNotSentColumnMovesToThePlexGroupWithItsSettings(): void
    {
        $saved = '[{"key":"file.filename","enabled":true},{"key":"title.plex_not_sent","label":"Left Out","width":"200px","enabled":true},{"key":"entry.plex_not_sent","enabled":false}]';
        $this->exec("INSERT INTO ui_presets (id, kind, name, config_json) VALUES (1, 'column', 'Mine', '" . $saved . "')");
        $this->exec("INSERT INTO ui_presets (id, kind, name, config_json) VALUES (2, 'column', 'Other', '[{\"key\":\"file.filename\"}]')");
        $this->exec("INSERT INTO ui_presets (id, kind, name, config_json) VALUES (3, 'column', 'Broken', 'plex_not_sent but not json')");

        $this->apply();
        $this->apply();

        $rows = array_column($this->rows('SELECT id, config_json FROM ui_presets ORDER BY id'), 'config_json', 'id');
        self::assertSame(
            '[{"key":"file.filename","enabled":true},{"key":"plex_title.not_sent","label":"Left Out","width":"200px","enabled":true},{"key":"plex_entry.not_sent","enabled":false}]',
            $rows[1],
        );
        self::assertSame('[{"key":"file.filename"}]', $rows[2]);
        self::assertSame('plex_not_sent but not json', $rows[3]);
    }

    /** Every key a preset is moved to is a column the catalog has. */
    public function testEveryNewKeyIsAColumn(): void
    {
        foreach (V273SourceNumbers::MOVED_KEYS as $old => $new) {
            self::assertArrayHasKey($new, MediaColumnReferenceCatalog::columns(), $old . ' moves to a column that exists.');
            self::assertArrayNotHasKey($old, MediaColumnReferenceCatalog::columns(), $old . ' is no column any more.');
        }
    }

    private function apply(): void
    {
        self::assertTrue((new V273SourceNumbers())->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger)->isSuccess());
    }
}
