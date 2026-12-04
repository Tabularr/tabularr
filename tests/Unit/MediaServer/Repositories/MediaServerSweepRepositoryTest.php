<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Repositories;

use App\Core\Utils\Cast;
use PHPUnit\Framework\TestCase;
use Tests\Support\MediaServerSatelliteDatabase;

final class MediaServerSweepRepositoryTest extends TestCase
{
    use MediaServerSatelliteDatabase;

    protected function setUp(): void
    {
        $this->setUpSatelliteDatabase();
    }

    public function testSweepStaleOnlyTouchesWalkedSections(): void
    {
        $db = $this->db();
        $old = '2000-01-01 00:00:00';
        $run = '2026-07-10 12:00:00';
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (7, 'plex-7', 'Plex', 'plex')");
        $this->openPass(7, $run);
        $db->exec("INSERT INTO media_titles (id, title_path, created_at, updated_at) VALUES (10, '/lib/A', '{$old}', '{$old}')");
        $db->exec("INSERT INTO media_titles (id, title_path, created_at, updated_at) VALUES (11, '/lib/B', '{$old}', '{$old}')");
        // Both rows are stale (updated_at = $old, i.e. not re-stamped this run), but in
        // different sections.
        $db->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES (10, 7, 'plex', 1, 500, 'movie', '{$old}', '{$old}')");
        $db->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES (11, 7, 'plex', 2, 501, 'movie', '{$old}', '{$old}')");

        // Empty walked-set → nothing swept (a run that walked zero sections).
        self::assertSame(0, $this->sweeps()->sweepStale(7, $run, [])->getValue());
        self::assertSame(2, $this->rowCount('SELECT COUNT(*) FROM mediaserver_titles'));

        // Walking only section 1 sweeps its stale row; section 2's still-valid row stays.
        $deleted = $this->sweeps()->sweepStale(7, $run, ['1'])->getValue();
        self::assertSame(1, $deleted);
        self::assertSame(0, $this->rowCount('SELECT COUNT(*) FROM mediaserver_titles WHERE remote_library_id = 1'));
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM mediaserver_titles WHERE remote_library_id = 2'));
    }

    public function testSweepStaleForTitleLibrariesDeletesOnlyTargetedTitlesSatellites(): void
    {
        $db = $this->db();
        $old = '2000-01-01 00:00:00';
        $run = '2026-07-10 12:00:00';
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (7, 'plex-7', 'Plex', 'plex')");
        $this->openPass(7, $run);
        // Two titles, each with a full canonical chain + satellite rows, all stale.
        $this->seedTitleChain(10, '/lib/A', '/lib/A/e01.mkv');
        $this->seedTitleChain(11, '/lib/B', '/lib/B/e01.mkv');
        $this->seedTitleSatellites(7, 10, $old);
        $this->seedTitleSatellites(7, 11, $old);

        // Sweep only title 10. Its 4 satellites vanish; title 11's all survive.
        $deleted = $this->sweeps()->sweepStaleForTitleLibraries(7, $run, [['media_title_id' => 10, 'remote_library_id' => '1']])->getValue();
        self::assertSame(4, $deleted);
        $this->assertTitleSatellitesGone(10);
        $this->assertTitleSatellitesSurvive(11);

        // Empty list sweeps nothing (guard).
        self::assertSame(0, $this->sweeps()->sweepStaleForTitleLibraries(7, $run, [])->getValue());
    }

    public function testSweepStaleForTitleLibrariesKeepsRestampedRowsAndIgnoresOtherConnections(): void
    {
        $db = $this->db();
        $run = '2026-07-10 12:00:00';
        $old = '2000-01-01 00:00:00';
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (7, 'plex-7', 'Plex', 'plex')");
        $this->openPass(7, $run);
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (8, 'plex-8', 'Plex2', 'plex')");
        $this->seedTitleChain(10, '/lib/A', '/lib/A/e01.mkv');
        $this->seedTitleChain(11, '/lib/B', '/lib/B/e01.mkv');

        // Title 10 connection 7. Re-stamped this run (updated_at = $run) → survives.
        $this->seedTitleSatellites(7, 10, $run);
        // Title 11 connection 8 (different connection). Stale, but untouched.
        $this->seedTitleSatellites(8, 11, $old);

        $deleted = $this->sweeps()->sweepStaleForTitleLibraries(7, $run, [
            ['media_title_id' => 10, 'remote_library_id' => '1'],
            ['media_title_id' => 11, 'remote_library_id' => '1'],
        ])->getValue();
        // Title 10 conn 7 was restamped → survives. Title 11 conn 8 belongs to another
        // connection → never matched. Nothing deleted.
        self::assertSame(0, $deleted);
        $this->assertTitleSatellitesSurvive(10);
        $this->assertTitleSatellitesSurvive(11);
    }

    /**
     * The title row whose id the server answered it no longer holds is removed, and nothing
     * else: the title's row of the same server in another library, the same id on another
     * connection, and the title's volume, entry, and file rows all stay.
     */
    public function testRemoveGoneTitleRowsDeletesOnlyTheRowOfTheGoneId(): void
    {
        $db = $this->db();
        $old = '2000-01-01 00:00:00';
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (7, 'plex-7', 'Plex', 'plex')");
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (8, 'plex-8', 'Plex2', 'plex')");
        $this->seedTitleChain(10, '/lib/A', '/lib/A/e01.mkv');
        $this->seedTitleSatellites(7, 10, $old);
        $db->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES (10, 7, 'plex', '2', '146', 'movie', '{$old}', '{$old}')");
        $db->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES (10, 7, 'plex', '3', '6126', 'movie', '{$old}', '{$old}')");
        $db->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES (10, 8, 'plex', '2', '146', 'movie', '{$old}', '{$old}')");
        $before = $this->rowCount('SELECT COUNT(*) FROM mediaserver_titles');

        $deleted = $this->sweeps()->removeGoneTitleRows(7, [10 => ['146'], 11 => ['6126']]);

        self::assertTrue($deleted->isSuccess(), $deleted->getMessage());
        self::assertSame(1, $deleted->getValue(), 'the row of 6126 belongs to title 10, not 11, so it stays');
        self::assertSame($before - 1, $this->rowCount('SELECT COUNT(*) FROM mediaserver_titles'));
        self::assertSame(0, $this->rowCount("SELECT COUNT(*) FROM mediaserver_titles WHERE connection_id = 7 AND remote_id = '146'"));
        self::assertSame(1, $this->rowCount("SELECT COUNT(*) FROM mediaserver_titles WHERE connection_id = 8 AND remote_id = '146'"));
        self::assertSame(1, $this->rowCount("SELECT COUNT(*) FROM mediaserver_titles WHERE connection_id = 7 AND remote_id = '6126'"));
        self::assertSame(1, $this->rowCount("SELECT COUNT(*) FROM mediaserver_titles WHERE connection_id = 7 AND remote_id = '1000'"));
        foreach (['mediaserver_volumes', 'mediaserver_entries', 'mediaserver_files'] as $table) {
            self::assertSame(1, $this->rowCount("SELECT COUNT(*) FROM {$table} WHERE connection_id = 7"), $table);
        }
        self::assertSame(0, $this->sweeps()->removeGoneTitleRows(7, [])->getValue());
    }

    // The sweep's scope arithmetic
    //
    // `sweepStale()` and `sweepStaleForTitleLibraries()` are the only two methods in the tree
    // that DELETE satellite rows in bulk, and everything that decides how far they reach
    // runs before the SQL: `distinctLibraryIds()` for the library sweep, the `$id > 0` and
    // library filters for the title sweep. Both were unheld. The existing tests hand them clean
    // input, which every mutant of a cleaner also survives.

    /**
     * A blank, whitespace or `'0'` library id is not a library, and a run that walked
     * nothing must sweep nothing.
     *
     * Kills the `UnwrapArrayFilter`, both `UnwrapTrim` and the `LogicalAnd` mutants of
     * `MediaServerLibraryRepository::distinctLibraryIds()`. This is not a hypothetical shape: the
     * Jellyfin-family targeted path writes `library_id = ''` for a legacy satellite row
     * that has no library recorded, so those empty strings really are in the table, and
     * a walked-id list that reached the DELETE carrying one would take every one of them
     * with it, across every title on the connection.
     */
    public function testABlankOrZeroWalkedLibraryIdSweepsNothingAtAll(): void
    {
        $db = $this->db();
        $old = '2000-01-01 00:00:00';
        $run = '2026-07-10 12:00:00';
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (7, 'plex-7', 'Plex', 'plex')");
        $this->openPass(7, $run);
        // `' 0 '` is not decoration: it is the only input that tells the two trims apart.
        foreach ([[20, ''], [21, '0'], [22, '  '], [23, ' 0 ']] as [$titleId, $libraryId]) {
            $db->exec("INSERT INTO media_titles (id, title_path, created_at, updated_at) VALUES ({$titleId}, '/lib/T{$titleId}', '{$old}', '{$old}')");
            $db->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES ({$titleId}, 7, 'plex', '{$libraryId}', {$titleId}0, 'movie', '{$old}', '{$old}')");
        }

        $result = $this->sweeps()->sweepStale(7, $run, ['', '0', '  ', ' 0 ']);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(0, $result->getValue());
        self::assertStringContainsString(
            'no libraries walked',
            $result->getMessage(),
            'the guard returned, rather than falling through to build an empty IN-list',
        );
        self::assertSame(
            4,
            $this->rowCount('SELECT COUNT(*) FROM mediaserver_titles'),
            'every stale row survives — none of those four strings names a library',
        );
        self::assertSame([], $this->sweeps()->titleIdsWithStaleRows(7, $run, ['', '0', '  ', ' 0 ']));
    }

    /**
     * The same guard on the title sweep: a list of non-positive ids is no list at all.
     *
     * Pins the id filter in `sweepStaleForTitleLibraries()` and its refusal message.
     */
    public function testANonPositiveTitleIdSweepsNothingAtAll(): void
    {
        $db = $this->db();
        $old = '2000-01-01 00:00:00';
        $run = '2026-07-10 12:00:00';
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (7, 'plex-7', 'Plex', 'plex')");
        $this->openPass(7, $run);
        $this->seedTitleChain(10, '/lib/A', '/lib/A/e01.mkv');
        $this->seedTitleSatellites(7, 10, $old);

        $result = $this->sweeps()->sweepStaleForTitleLibraries(7, $run, [
            ['media_title_id' => 0, 'remote_library_id' => '1'],
            ['media_title_id' => -1, 'remote_library_id' => '1'],
        ]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(0, $result->getValue());
        self::assertStringContainsString('no titles', $result->getMessage());
        $this->assertTitleSatellitesSurvive(10);
    }

    /**
     * A title in two libraries fetched from one of them loses only that library's stale
     * rows. The other library's rows are all unstamped, and a title-only sweep deletes them.
     */
    public function testATitleSweepReachesOnlyTheLibraryItWasFetchedFrom(): void
    {
        $old = '2000-01-01 00:00:00';
        $run = '2026-07-10 12:00:00';
        $this->db()->exec("INSERT INTO connections (id, config_key, name, type) VALUES (7, 'plex-7', 'Plex', 'plex')");
        $this->openPass(7, $run);
        $this->seedTitleChain(10, '/lib/Documentary', '/lib/Documentary/e01.mkv');
        $this->seedTitleSatellites(7, 10, $old, '4');
        $this->seedTitleSatellites(7, 10, $old, '5');

        $deleted = $this->sweeps()->sweepStaleForTitleLibraries(7, $run, [['media_title_id' => 10, 'remote_library_id' => '4']])->getValue();

        self::assertSame(4, $deleted);
        self::assertSame(['5' => 4], $this->satelliteRowsByLibrary(10), 'every row of the library that was not fetched survives');
    }

    /** Two libraries fetched for one title sweep both, and each pair is counted once. */
    public function testATitleFetchedFromTwoLibrariesSweepsBoth(): void
    {
        $old = '2000-01-01 00:00:00';
        $run = '2026-07-10 12:00:00';
        $this->db()->exec("INSERT INTO connections (id, config_key, name, type) VALUES (7, 'plex-7', 'Plex', 'plex')");
        $this->openPass(7, $run);
        $this->seedTitleChain(10, '/lib/Documentary', '/lib/Documentary/e01.mkv');
        $this->seedTitleSatellites(7, 10, $old, '4');
        $this->seedTitleSatellites(7, 10, $old, '5');

        $result = $this->sweeps()->sweepStaleForTitleLibraries(7, $run, [
            ['media_title_id' => 10, 'remote_library_id' => '4'],
            ['media_title_id' => 10, 'remote_library_id' => '5'],
            ['media_title_id' => 10, 'remote_library_id' => '4'],
        ]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(8, $result->getValue());
        self::assertSame([], $this->satelliteRowsByLibrary(10));
        self::assertStringContainsString('across 2 title(s) in 2 library(ies)', $result->getMessage());
    }

    /**
     * A row with no library, a blank library and a `'0'` library are never swept, because
     * none of them names the library a fetch covered. Another title's rows in the fetched
     * library survive too.
     */
    public function testRowsWithoutTheFetchedLibraryOrTitleSurvive(): void
    {
        $db = $this->db();
        $old = '2000-01-01 00:00:00';
        $run = '2026-07-10 12:00:00';
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (7, 'plex-7', 'Plex', 'plex')");
        $this->openPass(7, $run);
        $this->seedTitleChain(10, '/lib/A', '/lib/A/e01.mkv');
        $this->seedTitleChain(11, '/lib/B', '/lib/B/e01.mkv');
        $db->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES (10, 7, 'plex', NULL, 901, 'series', '{$old}', '{$old}')");
        $this->seedTitleSatellites(7, 11, $old, '4');

        $result = $this->sweeps()->sweepStaleForTitleLibraries(7, $run, [
            ['media_title_id' => 10, 'remote_library_id' => '4'],
            ['media_title_id' => 11, 'remote_library_id' => ''],
            ['media_title_id' => 11, 'remote_library_id' => ' 0 '],
        ]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(0, $result->getValue());
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM mediaserver_titles WHERE media_title_id = 10 AND remote_library_id IS NULL'));
        self::assertSame(['4' => 4], $this->satelliteRowsByLibrary(11));
    }

    /**
     * `titleIdsWithStaleRows()` had no test of its own, and it is the half of the sweep
     * that decides what gets RE-MERGED: a title whose satellite rows are about to be
     * deleted has changed as surely as one that was decorated, and after the DELETEs there
     * is nothing left to identify it by. Miss it and the canonical columns keep showing
     * the values the deleted rows fed, indefinitely.
     *
     * All four UNION branches contribute here. The title row directly, and the volume,
     * entry and file rows through their own joins, because a title can be stale in any
     * one of them alone.
     */
    public function testTitleIdsWithStaleRowsFindsEveryBranchAndOnlyTheWalkedLibraries(): void
    {
        $db = $this->db();
        $old = '2000-01-01 00:00:00';
        $run = '2026-07-10 12:00:00';
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (7, 'plex-7', 'Plex', 'plex')");
        $this->openPass(7, $run);
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (8, 'plex-8', 'Plex2', 'plex')");

        // Four titles, each stale through exactly ONE of the four satellite tables.
        foreach ([30, 31, 32, 33] as $titleId) {
            $this->seedTitleChain($titleId, "/lib/T{$titleId}", "/lib/T{$titleId}/e01.mkv");
        }
        $volumeId = (int) $db->querySingle('SELECT id FROM media_volumes WHERE media_title_id = 31 LIMIT 1');
        $entryId = (int) $db->querySingle('SELECT id FROM media_entries WHERE media_title_id = 32 LIMIT 1');
        $fileId = (int) $db->querySingle('SELECT mf.id FROM media_files mf JOIN media_items mi ON mi.id = mf.media_item_id WHERE mi.media_title_id = 33 LIMIT 1');
        $db->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES (30, 7, 'plex', '1', 300, 'movie', '{$old}', '{$old}')");
        $db->exec("INSERT INTO mediaserver_volumes (media_volume_id, connection_id, service, remote_library_id, remote_id, created_at, updated_at) VALUES ({$volumeId}, 7, 'plex', '1', 310, '{$old}', '{$old}')");
        $db->exec("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_library_id, remote_id, created_at, updated_at) VALUES ({$entryId}, 7, 'plex', '1', 320, '{$old}', '{$old}')");
        $db->exec("INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_library_id, remote_id, remote_file_id, created_at, updated_at) VALUES ({$fileId}, 7, 'plex', '1', 330, 330, '{$old}', '{$old}')");

        // Three rows that must NOT contribute: a re-stamped one, one in a library this
        // run never walked, and one belonging to another connection.
        $this->seedTitleChain(34, '/lib/T34', '/lib/T34/e01.mkv');
        $db->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES (34, 7, 'plex', '1', 340, 'movie', '{$run}', '{$run}')");
        $this->seedTitleChain(35, '/lib/T35', '/lib/T35/e01.mkv');
        $db->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES (35, 7, 'plex', '2', 350, 'movie', '{$old}', '{$old}')");
        $this->seedTitleChain(36, '/lib/T36', '/lib/T36/e01.mkv');
        $db->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES (36, 8, 'plex', '1', 360, 'movie', '{$old}', '{$old}')");

        $ids = $this->sweeps()->titleIdsWithStaleRows(7, $run, ['1']);
        sort($ids);

        self::assertSame([30, 31, 32, 33], $ids);

        // And what it names is exactly what the sweep then deletes.
        self::assertSame(4, $this->sweeps()->sweepStale(7, $run, ['1'])->getValue());
        self::assertSame(
            1,
            $this->rowCount("SELECT COUNT(*) FROM mediaserver_titles WHERE media_title_id = 35"),
            'the unwalked library keeps its rows',
        );
        self::assertSame(
            1,
            $this->rowCount("SELECT COUNT(*) FROM mediaserver_titles WHERE media_title_id = 36"),
            'and so does the other connection',
        );
    }

    /**
     * Each of the four tables alone makes a library stale, and a re-stamped row, another
     * library's row or another connection's row does not.
     */
    public function testHasStaleRowsFindsAnUnstampedRowInAnyTableOfOneLibrary(): void
    {
        $old = '2000-01-01 00:00:00';
        $run = '2026-07-10 12:00:00';
        $this->db()->exec("INSERT INTO connections (id, config_key, name, type) VALUES (7, 'plex-7', 'Plex', 'plex')");
        $this->openPass(7, $run);
        $this->db()->exec("INSERT INTO connections (id, config_key, name, type) VALUES (8, 'plex-8', 'Plex2', 'plex')");
        $this->seedTitleChain(40, '/lib/T40', '/lib/T40/e01.mkv');

        $this->seedTitleSatellites(7, 40, $run);
        $this->seedTitleSatellites(7, 40, $old, '2');
        $this->db()->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES (40, 8, 'plex', '1', 990, 'series', '{$old}', '{$old}')");
        self::assertFalse($this->sweeps()->hasStaleRows(7, $run, '1'), 'every row of library 1 carries the run stamp');
        self::assertTrue($this->sweeps()->hasStaleRows(7, $run, '2'));

        foreach (['mediaserver_titles', 'mediaserver_volumes', 'mediaserver_entries', 'mediaserver_files'] as $table) {
            $this->db()->exec("UPDATE {$table} SET updated_at = '{$old}' WHERE connection_id = 7 AND remote_library_id = '1'");
            self::assertTrue($this->sweeps()->hasStaleRows(7, $run, '1'), $table . ' alone makes the library stale');
            $this->db()->exec("UPDATE {$table} SET updated_at = '{$run}' WHERE connection_id = 7 AND remote_library_id = '1'");
        }
    }

    /**
     * Two passes on one connection at the same time each write the rows of one title, and the
     * pass that writes last stamps the rows with its own marker. The pass that wrote first wrote
     * every row and left none unchanged, so its record of seen rows has to hold the rows it
     * wrote, or its removal of stale rows takes the rows that the server still lists for rows
     * the server dropped. Neither pass removes anything, and neither finds a stale row.
     */
    public function testARowAnotherPassWroteAgainIsStillSeenByThePassThatWroteItFirst(): void
    {
        $first = '2026-07-10 12:00:00';
        $second = '2026-07-10 12:00:05';
        $this->db()->exec("INSERT INTO connections (id, config_key, name, type) VALUES (7, 'plex-7', 'Plex', 'plex')");
        $this->openPass(7, $first);
        $this->openPass(7, $second);
        $this->seedTitleChain(50, '/lib/T50', '/lib/T50/e01.mkv');
        $volumeId = (int) $this->db()->querySingle('SELECT id FROM media_volumes WHERE media_title_id = 50');
        $entryId = (int) $this->db()->querySingle('SELECT id FROM media_entries WHERE media_title_id = 50');
        $fileId = (int) $this->db()->querySingle('SELECT mf.id FROM media_files mf JOIN media_items mi ON mi.id = mf.media_item_id WHERE mi.media_title_id = 50');
        $service = \App\MediaServer\MediaServerService::from('plex');

        foreach ([[$first, 'First'], [$second, 'Second']] as [$run, $title]) {
            foreach ([
                $this->titles()->upsertTitle(7, $service, 50, ['remote_id' => '5000', 'remote_library_id' => '1', 'library_type' => 'show', 'title' => $title], $run),
                $this->volumes()->upsertVolume(7, $service, $volumeId, ['remote_id' => '5001', 'remote_library_id' => '1', 'title' => $title], $run),
                $this->entries()->upsertEntry(7, $service, $entryId, ['remote_id' => '5002', 'remote_library_id' => '1', 'title' => $title], $run),
                $this->files()->upsertFile(7, $service, $fileId, ['remote_id' => '5002', 'remote_file_id' => '5003', 'remote_library_id' => '1', 'file_exists' => $title === 'First'], $run),
            ] as $written) {
                self::assertTrue($written->isSuccess(), $written->getMessage());
                self::assertSame(1, $written->getValue(), 'each pass writes the row, because a value differs');
            }
        }

        self::assertSame(4, $this->rowCount("SELECT (SELECT COUNT(*) FROM mediaserver_titles WHERE updated_at = '{$second}') + (SELECT COUNT(*) FROM mediaserver_volumes WHERE updated_at = '{$second}') + (SELECT COUNT(*) FROM mediaserver_entries WHERE updated_at = '{$second}') + (SELECT COUNT(*) FROM mediaserver_files WHERE updated_at = '{$second}')"), 'the second pass stamped every row');
        self::assertFalse($this->sweeps()->hasStaleRows(7, $first, '1'), 'the first pass finds no stale row');
        self::assertSame(0, $this->sweeps()->sweepStale(7, $first, ['1'])->getValue(), 'the first pass removes nothing');
        self::assertSame(0, $this->sweeps()->sweepStale(7, $second, ['1'])->getValue(), 'the second pass removes nothing');
        $this->assertTitleSatellitesSurvive(50);
    }

    /**
     * A pass that started after another on the same connection writes a row for an item the
     * server listed only after the earlier pass had read that part of the listing. The row was
     * written after the earlier pass began, so it is not a row the earlier pass found left over
     * from before, and the earlier pass's removal of stale rows keeps it, while an old row that
     * neither pass saw is still removed.
     */
    public function testARowALaterPassWroteIsNotStaleToAnEarlierPass(): void
    {
        $earlier = '2026-07-10 12:00:00';
        $later = '2026-07-10 12:03:00';
        $old = '2000-01-01 00:00:00';
        $this->db()->exec("INSERT INTO connections (id, config_key, name, type) VALUES (7, 'plex-7', 'Plex', 'plex')");
        $this->openPass(7, $earlier);
        $this->openPass(7, $later);
        $this->seedTitleChain(60, '/lib/T60', '/lib/T60/e01.mkv');
        $this->seedTitleChain(61, '/lib/T61', '/lib/T61/e01.mkv');
        $this->seedTitleSatellites(7, 60, $old);
        $written = $this->titles()->upsertTitle(7, \App\MediaServer\MediaServerService::from('plex'), 61, ['remote_id' => '6100', 'remote_library_id' => '1', 'library_type' => 'show', 'title' => 'New'], $later);
        self::assertTrue($written->isSuccess(), $written->getMessage());
        self::assertSame(1, $written->getValue());

        self::assertSame(4, $this->sweeps()->sweepStale(7, $earlier, ['1'])->getValue(), 'the four old rows go');
        self::assertSame(1, $this->rowCount("SELECT COUNT(*) FROM mediaserver_titles WHERE remote_id = '6100'"), 'the row the later pass wrote stays');
    }

    /** Opens the record of the rows the pass `$run` sees, as the sync pipeline does when a pass starts. */
    private function openPass(int $connectionId, string $run): void
    {
        $opened = $this->sweeps()->openSeenRows($connectionId, $run);
        self::assertTrue($opened->isSuccess(), $opened->getMessage());
    }

    /**
     * Seeds one stale/restamped satellite row of each kind for a title in one library. The
     * remote ids carry the library, so one title can hold rows in two libraries.
     */
    private function seedTitleSatellites(int $connectionId, int $titleId, string $stamp, string $libraryId = '1'): void
    {
        $db = $this->db();
        $volumeId = (int) $db->querySingle("SELECT id FROM media_volumes WHERE media_title_id = {$titleId} LIMIT 1");
        $entryId = (int) $db->querySingle("SELECT id FROM media_entries WHERE media_title_id = {$titleId} LIMIT 1");
        $fileId = (int) $db->querySingle("SELECT mf.id FROM media_files mf JOIN media_items mi ON mi.id = mf.media_item_id WHERE mi.media_title_id = {$titleId} LIMIT 1");
        $prefix = $libraryId === '1' ? (string) $titleId : $titleId . $libraryId;
        $db->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES ({$titleId}, {$connectionId}, 'plex', '{$libraryId}', {$prefix}00, 'series', '{$stamp}', '{$stamp}')");
        $db->exec("INSERT INTO mediaserver_volumes (media_volume_id, connection_id, service, remote_library_id, remote_id, created_at, updated_at) VALUES ({$volumeId}, {$connectionId}, 'plex', '{$libraryId}', {$prefix}01, '{$stamp}', '{$stamp}')");
        $db->exec("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_library_id, remote_id, created_at, updated_at) VALUES ({$entryId}, {$connectionId}, 'plex', '{$libraryId}', {$prefix}02, '{$stamp}', '{$stamp}')");
        $db->exec("INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_library_id, remote_id, remote_file_id, created_at, updated_at) VALUES ({$fileId}, {$connectionId}, 'plex', '{$libraryId}', {$prefix}03, {$prefix}03, '{$stamp}', '{$stamp}')");
    }

    /**
     * A title's satellite rows across the four tables, counted per library.
     *
     * @return array<string, int>
     */
    private function satelliteRowsByLibrary(int $titleId): array
    {
        $result = $this->db()->query(
            "SELECT remote_library_id AS library_id, COUNT(*) AS n FROM (
                SELECT remote_library_id FROM mediaserver_titles WHERE media_title_id = {$titleId}
                UNION ALL SELECT pv.remote_library_id FROM mediaserver_volumes pv JOIN media_volumes mv ON mv.id = pv.media_volume_id WHERE mv.media_title_id = {$titleId}
                UNION ALL SELECT pe.remote_library_id FROM mediaserver_entries pe JOIN media_entries me ON me.id = pe.media_entry_id WHERE me.media_title_id = {$titleId}
                UNION ALL SELECT pf.remote_library_id FROM mediaserver_files pf JOIN media_files mf ON mf.id = pf.media_file_id JOIN media_items mi ON mi.id = mf.media_item_id WHERE mi.media_title_id = {$titleId}
             ) GROUP BY remote_library_id ORDER BY remote_library_id",
        );
        self::assertNotFalse($result);
        $counts = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $counts[Cast::toString($row['library_id'])] = Cast::toInt($row['n']);
        }

        return $counts;
    }

    private function assertTitleSatellitesGone(int $titleId): void
    {
        self::assertSame(0, $this->rowCount("SELECT COUNT(*) FROM mediaserver_titles WHERE media_title_id = {$titleId}"));
        $volumeId = (int) $this->db()->querySingle("SELECT id FROM media_volumes WHERE media_title_id = {$titleId} LIMIT 1");
        $entryId = (int) $this->db()->querySingle("SELECT id FROM media_entries WHERE media_title_id = {$titleId} LIMIT 1");
        self::assertSame(0, $this->rowCount("SELECT COUNT(*) FROM mediaserver_volumes WHERE media_volume_id = {$volumeId}"));
        self::assertSame(0, $this->rowCount("SELECT COUNT(*) FROM mediaserver_entries WHERE media_entry_id = {$entryId}"));
    }

    private function assertTitleSatellitesSurvive(int $titleId): void
    {
        self::assertSame(1, $this->rowCount("SELECT COUNT(*) FROM mediaserver_titles WHERE media_title_id = {$titleId}"));
        $volumeId = (int) $this->db()->querySingle("SELECT id FROM media_volumes WHERE media_title_id = {$titleId} LIMIT 1");
        $entryId = (int) $this->db()->querySingle("SELECT id FROM media_entries WHERE media_title_id = {$titleId} LIMIT 1");
        self::assertSame(1, $this->rowCount("SELECT COUNT(*) FROM mediaserver_volumes WHERE media_volume_id = {$volumeId}"));
        self::assertSame(1, $this->rowCount("SELECT COUNT(*) FROM mediaserver_entries WHERE media_entry_id = {$entryId}"));
    }

    /** Invalid sweep pairs leave later valid pairs eligible without deleting canonical identity. */
    public function testTargetedSweepsTrimLibraryIdsAndSkipInvalidPairsBeforeValidPairs(): void
    {
        $this->db()->exec("INSERT INTO connections (id, config_key, name, type) VALUES (91, 'plex-trim', 'Plex', 'plex')");
        $this->seedTitleChain(1, '/media/Film', '/media/Film/file.mkv');
        $this->seedTitleSatellites(91, 1, '2000-01-01 00:00:00');
        $this->openPass(91, '2026-10-01 00:00:00');
        $swept = $this->sweeps()->sweepStaleForTitleLibraries(91, '2026-10-01 00:00:00', [
            ['media_title_id' => 0, 'remote_library_id' => '1'],
            ['media_title_id' => 1, 'remote_library_id' => ''],
            ['media_title_id' => 1, 'remote_library_id' => '0'],
            ['media_title_id' => 1, 'remote_library_id' => ' 1 '],
            ['media_title_id' => 1, 'remote_library_id' => '1'],
        ]);
        self::assertTrue($swept->isSuccess(), $swept->getMessage());
        self::assertSame(4, $swept->getValue());
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM media_titles'));
    }
}
