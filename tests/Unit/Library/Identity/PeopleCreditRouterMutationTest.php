<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Identity;

use App\Library\Identity\PeopleCreditRouter;
use App\Library\Identity\PeopleRepository;
use Tests\Support\LibraryMutationDatabaseTest;

/** Pins credit order, artist identity, sweep progress, and transaction rollback. */
final class PeopleCreditRouterMutationTest extends LibraryMutationDatabaseTest
{
    public function testEveryRoleRetainsItsOrderAndOnlyTheAlbumPerformerTakesItsArtistId(): void
    {
        $this->seedTrack();
        $this->exec("INSERT INTO mediainfo_music_tags
            (media_file_id, album_performer, musicbrainz_album_artist_id, performer, composer, conductor,
             lyricist, arranger, producer, mixer, remixer, created_at, updated_at)
            VALUES (1, 'BJÖRK', 'artist-id', 'Björk;Guest', 'Björk', 'Conductor',
                    'Lyricist', 'Arranger', 'Producer', 'Mixer', 'Remixer', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");

        self::assertSame(1, self::assertSucceeded($this->router()->routeForFiles([1])));
        self::assertSame([
            ['name' => 'BJÖRK', 'role_kind' => 'performer', 'sort_order' => 0],
            ['name' => 'Guest', 'role_kind' => 'performer', 'sort_order' => 1],
            ['name' => 'Björk', 'role_kind' => 'composer', 'sort_order' => 2],
            ['name' => 'Conductor', 'role_kind' => 'conductor', 'sort_order' => 3],
            ['name' => 'Lyricist', 'role_kind' => 'lyricist', 'sort_order' => 4],
            ['name' => 'Arranger', 'role_kind' => 'arranger', 'sort_order' => 5],
            ['name' => 'Producer', 'role_kind' => 'producer', 'sort_order' => 6],
            ['name' => 'Mixer', 'role_kind' => 'mixer', 'sort_order' => 7],
            ['name' => 'Remixer', 'role_kind' => 'remixer', 'sort_order' => 8],
        ], $this->rows('SELECT p.name, c.role_kind, c.sort_order FROM media_entry_people c
            JOIN people p ON p.id = c.person_id ORDER BY c.sort_order'));
        self::assertSame([['name' => 'BJÖRK']], $this->rows("SELECT name FROM people WHERE musicbrainz_artist_id = 'artist-id'"));
        self::assertSame([['name' => 'BJÖRK']], $this->rows('SELECT p.name FROM media_title_people c JOIN people p ON p.id = c.person_id'));
    }

    public function testSweepReportsCumulativeProgressAndHonorsTheInlineScope(): void
    {
        foreach ([1, 2, 3] as $id) {
            $this->seedTrack($id);
            $this->exec("INSERT INTO mediainfo_music_tags (media_file_id, performer, created_at, updated_at)
                VALUES ({$id}, 'Artist {$id}', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        }
        self::assertSame(2, self::assertSucceeded($this->router()->routeForFiles([1, 3])));
        self::assertSame([['media_entry_id' => 1], ['media_entry_id' => 3]], $this->rows('SELECT media_entry_id FROM media_entry_people ORDER BY media_entry_id'));
        $this->exec('DELETE FROM media_entry_people');
        $progress = [];
        self::assertSame(3, self::assertSucceeded($this->router(1)->sweepAll(static function (int $count) use (&$progress): void {
            $progress[] = $count;
        })));
        self::assertSame([1, 2, 3], $progress);
    }

    public function testFailedCreditWriteRollsBackPeopleAndTitleCreditsAndContinuesTheSweep(): void
    {
        foreach ([1, 2] as $id) {
            $this->seedTrack($id);
            $this->exec("INSERT INTO mediainfo_music_tags (media_file_id, album_performer, performer, created_at, updated_at)
                VALUES ({$id}, 'Artist {$id}', 'Artist {$id}', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        }
        $this->exec("CREATE TRIGGER refuse_credit BEFORE INSERT ON media_entry_people WHEN NEW.media_entry_id = 1
            BEGIN SELECT RAISE(ABORT, 'credit refused'); END");
        $progress = [];
        self::assertSame(1, self::assertSucceeded($this->router(1)->sweepAll(static function (int $count) use (&$progress): void {
            $progress[] = $count;
        })));
        self::assertSame([1, 2], $progress);
        self::assertSame([['name' => 'Artist 2']], $this->rows('SELECT name FROM people'));
        self::assertSame([['media_title_id' => 2]], $this->rows('SELECT media_title_id FROM media_title_people'));
        self::assertSame([['media_entry_id' => 2]], $this->rows('SELECT media_entry_id FROM media_entry_people'));
    }

    /**
     * 966 5: a rebuild compares the credits of a batch of titles before and after without holding
     * them, and reads the songs a page at a time, so what it holds does not grow with an album.
     */
    public function testARebuildHoldsNeitherEveryCreditNorEverySongOfItsTitles(): void
    {
        $songs = 3_000;
        $now = "'2026-01-01 00:00:00'";
        $numbers = "WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < {$songs})";
        $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (1, '/music/Box', 'album', {$now}, {$now})");
        $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (1, 1, 1, {$now}, {$now})");
        $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) {$numbers} SELECT i, 1, 1, i, {$now}, {$now} FROM n");
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) {$numbers} SELECT i, 1, 'media', {$now}, {$now} FROM n");
        $this->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) {$numbers} SELECT i, i, 1, 1, {$now} FROM n");
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) {$numbers} SELECT i, i, '/music/Box/' || i || '.flac', i || '.flac', 'flac', 1, 1, {$now} FROM n");
        $this->exec("INSERT INTO mediainfo_music_tags (media_file_id, album_performer, performer, composer, producer, created_at, updated_at) {$numbers} SELECT i, 'Band', 'Singer', 'Writer', 'Producer', {$now}, {$now} FROM n");
        $router = $this->router(500);
        self::assertSame(['titles' => 1, 'files' => $songs, 'before' => 0, 'after' => 3 * $songs + 1], self::assertSucceeded($router->rebuildTitles([1])));
        $credits = $this->rows('SELECT media_entry_id, person_id, role_kind, sort_order FROM media_entry_people ORDER BY id');
        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();

        $again = self::assertSucceeded($router->rebuildTitles([1]));

        $held = (memory_get_peak_usage() - $before) / 1_048_576;
        self::assertSame(['titles' => 1, 'files' => $songs, 'before' => 3 * $songs + 1, 'after' => 3 * $songs + 1], $again);
        self::assertLessThan(1.5, $held, sprintf('It held %.1f MB.', $held));
        self::assertSame($credits, $this->rows('SELECT media_entry_id, person_id, role_kind, sort_order FROM media_entry_people ORDER BY id'), 'Credits that did not change keep their rows.');
    }

    private function router(int $batchSize = 2): PeopleCreditRouter
    {
        return new PeopleCreditRouter(
            $this->main,
            $this->factory,
            $this->transaction,
            new PeopleRepository($this->main, $this->factory, $this->logger),
            $this->logger,
            $batchSize,
        );
    }
}
