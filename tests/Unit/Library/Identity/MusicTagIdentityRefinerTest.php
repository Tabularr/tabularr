<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Identity;

use App\Config\Config;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Identity\MusicTagIdentityRefiner;
use PHPUnit\Framework\TestCase;
use Tests\Support\Database\LiveLibraryStatistics;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Locks Phase C.2: mediainfo tags are authoritative over the provisional scan-time parse.
 */
final class MusicTagIdentityRefinerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir;
    private MainDatabase $libraryDb;
    private string $now = '2026-07-23 00:00:00';

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('music-refiner');
        $this->libraryDb = $this->createMainDatabase();
        $this->runMigration();

        $db = $this->libraryDb->getDb();
        $db->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'Album', '/lib/Artist/Album', 'album', '{$this->now}', '{$this->now}')");
        $db->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (5, 1, 1, '{$this->now}', '{$this->now}')");
    }

    public function testRelinksFileToTagImpliedEntryAndEnriches(): void
    {
        $db = $this->libraryDb->getDb();
        // Scan guessed track 1; the item is linked to that (wrong) entry.
        $db->exec("INSERT INTO media_items (id, media_title_id, part_number, created_at, updated_at) VALUES (1, 1, 1, '{$this->now}', '{$this->now}')");
        $db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (100, 5, 1, 1, '{$this->now}', '{$this->now}')");
        $this->linkItemEntry(100, 1, 1);
        $this->seedFile(10, 1, '/lib/Artist/Album/01 - Everything.flac', 'flac');
        // Tags say it is really track 5 with a title and a recording id.
        $this->seedMusic(10, disc: 1, track: 5, title: 'Everything', mbRecording: 'rec-5', discSubtitle: 'Bonus Disc');

        $result = $this->refiner()->refineFiles([10]);
        self::assertTrue($result->isSuccess());
        self::assertSame(1, $result->getValue());

        $entry5 = $this->tagEntryId(5);
        self::assertGreaterThan(0, $entry5, 'A track-5 entry was created.');
        self::assertSame((string) $entry5, $this->scalar('SELECT group_concat(media_entry_id) FROM media_entry_items WHERE media_item_id = 1'), 'The item is relinked to the tag entry.');
        self::assertSame('Everything', $this->scalar("SELECT name FROM media_entries WHERE id = {$entry5}"));
        self::assertSame('rec-5', $this->scalar("SELECT musicbrainz_recording_id FROM media_entries WHERE id = {$entry5}"));
        self::assertSame('Bonus Disc', $this->scalar('SELECT name FROM media_volumes WHERE id = 5'), 'disc_subtitle fills the volume name.');
    }

    /**
     * The album's links of items to tracks are read through the index of the album's entry items,
     * on the statistics of a large library, see {@see LiveLibraryStatistics}, so removing
     * `idx_media_entry_items_title` fails here. Each statement the refinement ran is planned with
     * EXPLAIN QUERY PLAN.
     */
    public function testTheAlbumsTrackLinksAreReadThroughTheIndexOfItsEntryItems(): void
    {
        $db = $this->libraryDb->getDb();
        $db->exec("INSERT INTO media_items (id, media_title_id, part_number, created_at, updated_at) VALUES (1, 1, 1, '{$this->now}', '{$this->now}')");
        $db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (100, 5, 1, 1, '{$this->now}', '{$this->now}')");
        $this->linkItemEntry(100, 1, 1);
        $this->seedFile(10, 1, '/lib/Artist/Album/01 - Everything.flac', 'flac');
        $this->seedMusic(10, disc: 1, track: 5, title: 'Everything');
        LiveLibraryStatistics::installOn($db);

        [$refined, $texts] = $db->recordingStatements(fn(): bool => $this->refiner()->refineFiles([10])->isSuccess());
        self::assertTrue($refined);
        $plans = [];
        foreach ($texts as $sql) {
            if (!str_contains($sql, 'FROM media_entry_items WHERE media_title_id')) {
                continue;
            }
            $rows = $db->query('EXPLAIN QUERY PLAN ' . $sql);
            self::assertNotFalse($rows, $db->lastErrorMsg());
            while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
                $plans[] = Cast::toString($row['detail'] ?? null);
            }
        }

        self::assertNotSame([], $plans, 'The refinement read no album links.');
        self::assertStringContainsString('USING INDEX idx_media_entry_items_title (media_title_id=?)', implode("\n", $plans));
    }

    /**
     * A tag reconcile leaves the item marked as the entry item it now is.
     *
     * This is the twenty-row shape the lab measured on a 165-file scan: the refiner attached an
     * entry and left `kind` reading `dedicated`, so a fresh install disagreed with
     * `V74MediaItemKind`'s own rule from the first refinement onward.
     */
    public function testARelinkedItemIsMarkedAnEntryItem(): void
    {
        $db = $this->libraryDb->getDb();
        // A track whose number the scan could not read has a line with no links yet.
        $db->exec("INSERT INTO media_items (id, media_title_id, part_number, kind, created_at, updated_at) VALUES (1, 1, 1, 'media', '{$this->now}', '{$this->now}')");
        $this->seedFile(10, 1, '/lib/Artist/Album/Everything.flac', 'flac');
        $this->seedMusic(10, disc: 1, track: 5, title: 'Everything', mbRecording: 'rec-5');

        self::assertSame(1, $this->refiner()->refineFiles([10])->getValue());

        self::assertSame((string) $this->tagEntryId(5), $this->scalar('SELECT group_concat(media_entry_id) FROM media_entry_items WHERE media_item_id = 1'));
        self::assertSame('media', $this->scalar('SELECT kind FROM media_items WHERE id = 1'), 'A song\'s line stays a line of media once it holds its track.');
    }

    /**
     * A song on a line with no links, as a library once read as movies leaves it, takes its track
     * alone. The cover, on a line of its own that names no video, stays with the title, and
     * nothing is deleted.
     */
    public function testACoverDoesNotFollowASongOntoItsTrack(): void
    {
        $db = $this->libraryDb->getDb();
        $db->exec("INSERT INTO media_items (id, media_title_id, part_number, kind, created_at, updated_at) VALUES (1, 1, 1, 'media', '{$this->now}', '{$this->now}')");
        $db->exec("INSERT INTO media_items (id, media_title_id, part_number, kind, created_at, updated_at) VALUES (2, 1, 1, 'companion', '{$this->now}', '{$this->now}')");
        $this->seedFile(10, 1, '/lib/Artist/Album/01 - A.flac', 'flac');
        $this->seedFile(11, 2, '/lib/Artist/Album/cover.jpg', 'jpg');
        $this->seedMusic(10, disc: 1, track: 1, title: 'A');

        self::assertSame(1, $this->refiner()->refineFiles([10])->getValue());

        self::assertSame('1', $this->scalar('SELECT media_item_id FROM media_files WHERE id = 10'), 'The song keeps its item.');
        self::assertSame('2', $this->scalar('SELECT media_item_id FROM media_files WHERE id = 11'), 'The cover keeps its own line.');
        self::assertSame('0', $this->scalar('SELECT COUNT(*) FROM media_files mf JOIN media_entry_items mei ON mei.media_item_id = mf.media_item_id WHERE mf.id = 11'));
        self::assertSame('2', $this->scalar('SELECT COUNT(*) FROM media_files WHERE deleted_at IS NULL'));
        self::assertSame('2', $this->scalar('SELECT COUNT(*) FROM media_items'));
    }

    /** A cover an earlier version linked to a track that is right stays where it is. */
    public function testACoverLinkedBeforeToATrackThatIsRightIsLeftAlone(): void
    {
        $db = $this->libraryDb->getDb();
        $db->exec("INSERT INTO media_items (id, media_title_id, part_number, kind, created_at, updated_at) VALUES (1, 1, 1, 'media', '{$this->now}', '{$this->now}')");
        $db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (101, 5, 1, 1, '{$this->now}', '{$this->now}')");
        $this->linkItemEntry(101, 1, 1);
        $this->seedFile(10, 1, '/lib/Artist/Album/01 - A.flac', 'flac');
        $this->seedFile(11, 1, '/lib/Artist/Album/cover.jpg', 'jpg');
        $this->seedMusic(10, disc: 1, track: 1, title: 'A');

        self::assertTrue($this->refiner()->refineFiles([10])->isSuccess());

        self::assertSame('1', $this->scalar('SELECT media_item_id FROM media_files WHERE id = 11'));
        self::assertSame('1', $this->scalar('SELECT COUNT(*) FROM media_items'));
    }

    public function testTitleIdsForFilesReturnsOnlyMusicTaggedLiveFiles(): void
    {
        // Feeds the scan-enrichment merge trigger: only files that actually carry a
        // mediainfo_music_tags row surface their title id (a tags-only album has no
        // Servarr/Plex sync to trigger its canonical merge).
        $db = $this->libraryDb->getDb();
        $db->exec("INSERT INTO media_items (id, media_title_id, part_number, created_at, updated_at) VALUES (1, 1, 1, '{$this->now}', '{$this->now}')");
        $this->seedFile(10, 1, '/lib/Artist/Album/01 - A.flac', 'flac');
        $this->seedFile(11, 1, '/lib/Artist/Album/cover.jpg', 'jpg');
        $this->seedMusic(10, disc: 1, track: 1, title: 'A');

        self::assertSame([1], $this->refiner()->titleIdsForFiles([10, 11, 999]));
        self::assertSame([], $this->refiner()->titleIdsForFiles([11]), 'untagged file yields no title');
        self::assertSame([], $this->refiner()->titleIdsForFiles([]));
    }

    public function testEnrichesCorrectlyLinkedEntryWithoutRelinking(): void
    {
        $db = $this->libraryDb->getDb();
        $db->exec("INSERT INTO media_items (id, media_title_id, part_number, created_at, updated_at) VALUES (1, 1, 1, '{$this->now}', '{$this->now}')");
        // Already linked to the right entry (track 5) but its name/MB id are empty.
        $db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, name, created_at, updated_at) VALUES (105, 5, 1, 5, NULL, '{$this->now}', '{$this->now}')");
        $this->linkItemEntry(105, 1, 1);
        $this->seedFile(11, 1, '/lib/Artist/Album/05 - Everything.flac', 'flac');
        $this->seedMusic(11, disc: 1, track: 5, title: 'Everything', mbRecording: 'rec-5');

        self::assertSame(1, $this->refiner()->refineFiles([11])->getValue());

        self::assertSame('105', $this->scalar('SELECT group_concat(media_entry_id) FROM media_entry_items WHERE media_item_id = 1'), 'Link unchanged.');
        self::assertSame('Everything', $this->scalar('SELECT name FROM media_entries WHERE id = 105'));
        self::assertSame('rec-5', $this->scalar('SELECT musicbrainz_recording_id FROM media_entries WHERE id = 105'));
    }

    public function testDoesNotClobberAnExistingEntryName(): void
    {
        $db = $this->libraryDb->getDb();
        $db->exec("INSERT INTO media_items (id, media_title_id, part_number, created_at, updated_at) VALUES (1, 1, 1, '{$this->now}', '{$this->now}')");
        // A higher-precedence source already set the name. Fill-when-null must keep it.
        $db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, name, created_at, updated_at) VALUES (105, 5, 1, 5, 'Everything (Lidarr)', '{$this->now}', '{$this->now}')");
        $this->linkItemEntry(105, 1, 1);
        $this->seedFile(11, 1, '/lib/Artist/Album/05 - Everything.flac', 'flac');
        $this->seedMusic(11, disc: 1, track: 5, title: 'Everything (tag)', mbRecording: 'rec-5');

        self::assertSame(1, $this->refiner()->refineFiles([11])->getValue());

        self::assertSame('Everything (Lidarr)', $this->scalar('SELECT name FROM media_entries WHERE id = 105'), 'A pre-set name is never clobbered.');
        self::assertSame('rec-5', $this->scalar('SELECT musicbrainz_recording_id FROM media_entries WHERE id = 105'), 'A NULL MB id is still filled.');
    }

    public function testRefillsMissingDurationOnAnAlreadyReconciledEntry(): void
    {
        $db = $this->libraryDb->getDb();
        $db->exec("INSERT INTO media_items (id, media_title_id, part_number, created_at, updated_at) VALUES (1, 1, 1, '{$this->now}', '{$this->now}')");
        // Fully reconciled entry except duration (the shape the pre-fix member merge left
        // behind when Plex matched but Lidarr did not). Must be a candidate again.
        $db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, name, musicbrainz_recording_id, created_at, updated_at) VALUES (105, 5, 1, 5, 'Everything', 'rec-5', '{$this->now}', '{$this->now}')");
        $this->linkItemEntry(105, 1, 1);
        $this->seedFile(11, 1, '/lib/Artist/Album/05 - Everything.flac', 'flac');
        $this->seedMusic(11, disc: 1, track: 5, title: 'Everything', mbRecording: 'rec-5');
        $db->exec("INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size, duration, created_at, updated_at) VALUES (11, 1748000000, 100, 210.685, '{$this->now}', '{$this->now}')");

        self::assertSame(1, $this->refiner()->refineFiles([11])->getValue());
        self::assertSame('210.685', $this->scalar('SELECT duration FROM media_entries WHERE id = 105'), 'duration refilled from mediainfo, to the exact second.');
        self::assertSame(0, $this->refiner()->refineFiles([11])->getValue(), 'No-op once the duration gap is closed.');
    }

    public function testCollapsedItemWithMultipleTracksIsLeftUntouched(): void
    {
        $db = $this->libraryDb->getDb();
        $db->exec("INSERT INTO media_items (id, media_title_id, part_number, created_at, updated_at) VALUES (1, 1, 1, '{$this->now}', '{$this->now}')");
        $db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (100, 5, 1, 1, '{$this->now}', '{$this->now}')");
        $this->linkItemEntry(100, 1, 1);
        // Two live flac tracks share the item, a collapsed shape the refiner never relinks.
        $this->seedFile(10, 1, '/lib/Artist/Album/01 - A.flac', 'flac');
        $this->seedFile(11, 1, '/lib/Artist/Album/02 - B.flac', 'flac');
        $this->seedMusic(10, disc: 1, track: 5, title: 'A');

        self::assertSame(0, $this->refiner()->refineFiles([10])->getValue(), 'A collapsed item is never guessed at.');
        self::assertSame('100', $this->scalar('SELECT group_concat(media_entry_id) FROM media_entry_items WHERE media_item_id = 1'), 'Link untouched.');
    }

    public function testIsIdempotent(): void
    {
        $db = $this->libraryDb->getDb();
        $db->exec("INSERT INTO media_items (id, media_title_id, part_number, created_at, updated_at) VALUES (1, 1, 1, '{$this->now}', '{$this->now}')");
        $db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (100, 5, 1, 1, '{$this->now}', '{$this->now}')");
        $this->linkItemEntry(100, 1, 1);
        $this->seedFile(10, 1, '/lib/Artist/Album/01 - Everything.flac', 'flac');
        $this->seedMusic(10, disc: 1, track: 5, title: 'Everything', mbRecording: 'rec-5');

        self::assertSame(1, $this->refiner()->refineFiles([10])->getValue());
        self::assertSame(0, $this->refiner()->refineFiles([10])->getValue(), 'A reconciled file is a no-op on re-run.');
        self::assertSame(0, $this->refiner()->sweepAll()->getValue(), 'The whole-library sweep is a no-op once reconciled.');
    }

    public function testWholeLibrarySweepReconcilesEveryCandidateAcrossBatches(): void
    {
        // Five unlinked single-track items. Every one is a NOT-EXISTS candidate. With a
        // batch size of 2 the keyset sweep spans three fetches; all five must reconcile,
        // proving pagination covers the whole set (not just the first batch) and the
        // cursor advances correctly across batch boundaries.
        for ($i = 1; $i <= 5; $i++) {
            $this->seedUnlinkedCandidate(itemId: $i, fileId: 10 + $i, track: $i, title: "T{$i}");
        }

        $result = $this->refinerWithBatchSize(2)->sweepAll();
        self::assertTrue($result->isSuccess());
        self::assertSame(5, $result->getValue(), 'Every candidate across all batches is reconciled.');

        for ($i = 1; $i <= 5; $i++) {
            $entryId = $this->tagEntryId($i);
            self::assertGreaterThan(0, $entryId, "A track-{$i} entry was created.");
            self::assertSame(
                (string) $entryId,
                $this->scalar("SELECT group_concat(media_entry_id) FROM media_entry_items WHERE media_item_id = {$i}"),
                "Item {$i} is linked to its tag entry.",
            );
            self::assertSame("T{$i}", $this->scalar("SELECT name FROM media_entries WHERE id = {$entryId}"));
        }

        // A second sweep is a no-op, because every candidate is reconciled.
        self::assertSame(0, $this->refinerWithBatchSize(2)->sweepAll()->getValue());
    }

    public function testSweepTerminatesWhenACandidateIsSkippedMidBatch(): void
    {
        // A collapsed item (two live tracks) stays a NOT-EXISTS candidate but is always
        // skipped by never-guess. The cursor must advance past it rather than re-fetch it
        // forever. Interleave it with reconcilable items so it lands inside, not after, the
        // paginated range.
        $this->seedUnlinkedCandidate(itemId: 1, fileId: 11, track: 1, title: 'A');

        // Collapsed item 2: two flac files sharing it, one carrying a music row.
        $db = $this->libraryDb->getDb();
        $db->exec("INSERT INTO media_items (id, media_title_id, part_number, created_at, updated_at) VALUES (2, 1, 2, '{$this->now}', '{$this->now}')");
        $this->seedFile(12, 2, '/lib/Artist/Album/collapsed-a.flac', 'flac');
        $this->seedFile(13, 2, '/lib/Artist/Album/collapsed-b.flac', 'flac');
        $this->seedMusic(12, disc: 1, track: 2, title: 'Collapsed');

        $this->seedUnlinkedCandidate(itemId: 3, fileId: 14, track: 3, title: 'C');

        $result = $this->refinerWithBatchSize(2)->sweepAll();
        self::assertTrue($result->isSuccess(), 'The sweep completes instead of looping on the skipped row.');
        self::assertSame(2, $result->getValue(), 'The two reconcilable items are reconciled; the collapsed one is skipped.');
        self::assertSame(
            '',
            $this->scalar('SELECT group_concat(media_entry_id) FROM media_entry_items WHERE media_item_id = 2'),
            'The collapsed item is left untouched.',
        );
    }

    /**
     *  The sweep must prove it is alive, and it must do so on a signal SEPARATE from
     * "something changed".
     *
     * A force pass walks the whole library under a single progress line. The fixture's
     * collapsed item is a never-guess SKIP, so a sweep reporting only reconciled files would
     * go quiet across exactly the rows that take the longest to decide. `$onProgress` counts
     * everything it EXAMINED.
     */
    public function testTheSweepReportsItsPositionEvenAcrossRowsItChangesNothingFor(): void
    {
        $this->seedUnlinkedCandidate(itemId: 1, fileId: 11, track: 1, title: 'A');

        $db = $this->libraryDb->getDb();
        $db->exec("INSERT INTO media_items (id, media_title_id, part_number, created_at, updated_at) VALUES (2, 1, 2, '{$this->now}', '{$this->now}')");
        $this->seedFile(12, 2, '/lib/Artist/Album/collapsed-a.flac', 'flac');
        $this->seedFile(13, 2, '/lib/Artist/Album/collapsed-b.flac', 'flac');
        $this->seedMusic(12, disc: 1, track: 2, title: 'Collapsed');

        // A second album, because the first album is decided whole at its first candidate.
        $db->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (2, 'Other', '/lib/Artist/Other', 'album', '{$this->now}', '{$this->now}')");
        $this->seedUnlinkedCandidate(itemId: 3, fileId: 14, track: 3, title: 'C', titleId: 2);

        /** @var list<int> $examined */
        $examined = [];
        $result = $this->refinerWithBatchSize(2)->sweepAll(
            static function (int $count) use (&$examined): void {
                $examined[] = $count;
            },
        );

        self::assertTrue($result->isSuccess());
        // A batch size of 2 over 3 candidates is two batches, and the count is CUMULATIVE
        //. A per-batch count would sit still at "2" and read as stuck.
        self::assertSame([2, 3], $examined, 'the sweep names a rising position, once per batch');
    }

    /**
     * Ben-Tou's shape: a collection built from singles, where every song's tag says track 1 and
     * the file names number them apart. Each song gets its own track, named by its own tag.
     */
    public function testCollidingTagsPutEachSongOnTheTrackItsFileNameNames(): void
    {
        $this->seedSong(1, 11, '01 - ED01.mp3', track: 1, title: 'ED01');
        $this->seedSong(2, 12, '02 - OP EP04.mp3', track: 1, title: 'OP EP04');
        $this->seedSong(3, 13, '03 - OP01.mp3', track: 1, title: 'OP01');

        self::assertSame(3, $this->refiner()->refineFiles([11, 12, 13])->getValue());

        self::assertSame('1:1:ED01,2:2:OP EP04,3:3:OP01', $this->trackLayout());
        self::assertSame(0, $this->refiner()->refineFiles([11, 12, 13])->getValue(), 'A decided album is a no-op on re-run.');
    }

    /**
     * The mediainfo step tags an album in chunks. A song tagged first takes its tag's track, and
     * when a colliding song arrives the first one moves on, its track renumbered with it, so the
     * track it leaves carries no stale name and no empty track is left.
     */
    public function testACollisionFoundInALaterChunkMovesTheEarlierSongWithItsTrack(): void
    {
        $this->seedSong(2, 12, '02 - OP EP04.mp3', track: 1, title: 'OP EP04');
        self::assertSame(1, $this->refiner()->refineFiles([12])->getValue());
        self::assertSame('2:1:OP EP04', $this->trackLayout());
        $firstEntry = $this->tagEntryId(1);

        $this->seedSong(1, 11, '01 - ED01.mp3', track: 1, title: 'ED01');
        self::assertSame(2, $this->refiner()->refineFiles([11])->getValue());

        self::assertSame('1:1:ED01,2:2:OP EP04', $this->trackLayout());
        self::assertSame($firstEntry, $this->tagEntryId(2), 'The earlier song kept its entry, renumbered.');
        self::assertSame('2', $this->scalar('SELECT COUNT(*) FROM media_entries WHERE media_title_id = 1'), 'No empty track is left.');
    }

    /**
     * Two songs an earlier scan put on one shared track, whose names number them apart. The
     * first to leave gets a new track, and the last takes the shared track along, renumbered,
     * so no track is left without a song and none is deleted.
     */
    public function testTheLastSongToLeaveASharedTrackTakesItAlong(): void
    {
        $this->seedConnections();
        $db = $this->libraryDb->getDb();
        $db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, name, created_at, updated_at) VALUES (105, 5, 1, 5, 'Shared', '{$this->now}', '{$this->now}')");
        $this->seedSong(1, 11, '06 - OP.mp3', track: 5, title: 'OP');
        $this->seedSong(2, 12, '07 - ED.mp3', track: 5, title: 'ED');
        $this->linkItemEntry(105, 1, 1);
        $this->linkItemEntry(105, 2, 1);
        $this->seedServerTrack(11, connectionId: 1, remoteId: 'p1', disc: 1, track: 6);
        $this->seedServerTrack(12, connectionId: 1, remoteId: 'p2', disc: 1, track: 7);

        self::assertSame(2, $this->refiner()->refineFiles([11, 12])->getValue());

        self::assertSame('1:6:OP,2:7:ED', $this->trackLayout());
        self::assertSame('2', $this->scalar('SELECT COUNT(*) FROM media_entries WHERE media_title_id = 1'), 'No track is left without a song.');
        self::assertSame('105', $this->scalar('SELECT media_entry_id FROM media_entry_items WHERE media_item_id = 2'), 'The last song kept the shared track, renumbered.');
        self::assertSame((string) $this->tagEntryId(6), $this->scalar("SELECT media_entry_id FROM mediaserver_entries WHERE remote_id = 'p1'"));
        self::assertSame('105', $this->scalar("SELECT media_entry_id FROM mediaserver_entries WHERE remote_id = 'p2'"));
        self::assertSame(0, $this->refiner()->refineFiles([11, 12])->getValue(), 'A decided album is a no-op on re-run.');
    }

    /**
     * Three songs share a track beside a song alone on its own, and all three belong on numbers
     * no track holds. Every track still holds a song afterward, and none was deleted.
     */
    public function testEverySongLeavingASharedTrackLeavesNoEmptyTrack(): void
    {
        $db = $this->libraryDb->getDb();
        $db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, name, created_at, updated_at) VALUES (101, 5, 1, 1, 'A', '{$this->now}', '{$this->now}')");
        $db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, name, created_at, updated_at) VALUES (104, 5, 1, 4, 'Shared', '{$this->now}', '{$this->now}')");
        $this->seedSong(1, 11, '01 - A.mp3', track: 1, title: 'A');
        $this->seedSong(2, 12, '05 - B.mp3', track: 4, title: 'B');
        $this->seedSong(3, 13, '06 - C.mp3', track: 4, title: 'C');
        $this->seedSong(4, 14, '07 - D.mp3', track: 4, title: 'D');
        $this->linkItemEntry(101, 1, 1);
        foreach ([2, 3, 4] as $itemId) {
            $this->linkItemEntry(104, $itemId, 1);
        }

        self::assertTrue($this->refiner()->refineFiles([11, 12, 13, 14])->isSuccess());

        self::assertSame('1:1:A,2:5:B,3:6:C,4:7:D', $this->trackLayout());
        self::assertSame('0', $this->scalar('SELECT COUNT(*) FROM media_entries me WHERE me.media_title_id = 1 AND NOT EXISTS (SELECT 1 FROM media_entry_items mei WHERE mei.media_entry_id = me.id)'), 'No track is left without a song.');
        self::assertSame('4', $this->scalar('SELECT COUNT(*) FROM media_entries WHERE media_title_id = 1'));
        self::assertSame('101,104', $this->scalar('SELECT group_concat(id) FROM (SELECT id FROM media_entries WHERE id IN (101, 104) ORDER BY id)'), 'No track was deleted.');
    }

    /**
     * Two songs share a track and their names both give one number no track holds, as two
     * copies of one song in a folder of singles do. They move together on the shared track,
     * renumbered, so no track is left without a song and none is deleted.
     */
    public function testSongsLeavingASharedTrackForOneNumberTakeItTogether(): void
    {
        $db = $this->libraryDb->getDb();
        $db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, name, created_at, updated_at) VALUES (101, 5, 1, 1, 'A', '{$this->now}', '{$this->now}')");
        $db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, name, created_at, updated_at) VALUES (104, 5, 1, 4, 'Shared', '{$this->now}', '{$this->now}')");
        $this->seedSong(1, 11, '01 - A.mp3', track: 1, title: 'A');
        $this->seedSong(2, 12, '06 - B.mp3', track: 4, title: 'B');
        $this->seedSong(3, 13, '06 - B (Live).mp3', track: 4, title: 'B (Live)');
        $this->linkItemEntry(101, 1, 1);
        $this->linkItemEntry(104, 2, 1);
        $this->linkItemEntry(104, 3, 1);

        self::assertTrue($this->refiner()->refineFiles([11, 12, 13])->isSuccess());

        self::assertSame('0', $this->scalar('SELECT COUNT(*) FROM media_entries me WHERE me.media_title_id = 1 AND NOT EXISTS (SELECT 1 FROM media_entry_items mei WHERE mei.media_entry_id = me.id)'), 'No track is left without a song.');
        self::assertSame('104,104', $this->scalar('SELECT group_concat(media_entry_id) FROM (SELECT media_entry_id FROM media_entry_items WHERE media_item_id IN (2, 3) ORDER BY media_item_id)'), 'Both songs kept the shared track.');
        self::assertSame('6', $this->scalar('SELECT number FROM media_entries WHERE id = 104'));
        self::assertSame('2', $this->scalar('SELECT COUNT(*) FROM media_entries WHERE media_title_id = 1'));
        self::assertSame(0, $this->refiner()->refineFiles([11, 12, 13])->getValue(), 'A decided album is a no-op on re-run.');
    }

    public function testADifferingNameWinsOnlyWhenEveryServerAgrees(): void
    {
        $this->seedConnections();
        $this->seedSong(1, 11, '02 - Instrumental.flac', track: 1, title: 'Instrumental');
        self::assertTrue($this->refiner()->refineFiles([11])->isSuccess());
        $this->seedServerTrack(11, connectionId: 1, remoteId: 'p1', disc: 1, track: 2);
        $this->seedServerTrack(11, connectionId: 2, remoteId: 'j1', disc: 1, track: 1);

        self::assertSame(0, $this->refiner()->refineTitles([1])->getValue());
        self::assertSame('1:1:Instrumental', $this->trackLayout(), 'One server disagrees, so the tag wins.');

        $this->libraryDb->getDb()->exec("UPDATE mediaserver_entries SET entry_number = 2 WHERE remote_id = 'j1'");
        self::assertSame(1, $this->refiner()->refineTitles([1])->getValue());

        self::assertSame('1:2:Instrumental', $this->trackLayout(), 'Every server agrees with the name, so the name wins.');
        self::assertSame('1', $this->scalar('SELECT COUNT(*) FROM media_entries WHERE media_title_id = 1'), 'The track moved with its song.');
        self::assertSame((string) $this->tagEntryId(2), $this->scalar('SELECT group_concat(DISTINCT media_entry_id) FROM mediaserver_entries'), 'The server rows stay on the song.');
    }

    public function testANameStatingADiscMovesTheSongToThatDisc(): void
    {
        $this->seedConnections();
        $this->seedSong(1, 11, "207 - Kara's Coordinates.mp3", track: 27, title: 'Coordinates');
        self::assertTrue($this->refiner()->refineFiles([11])->isSuccess());
        $this->seedServerTrack(11, connectionId: 1, remoteId: 'p1', disc: 2, track: 7);

        self::assertSame(1, $this->refiner()->refineTitles([1])->getValue());

        self::assertSame('2.7', $this->scalar('SELECT mv.number || \'.\' || me.number FROM media_entry_items mei JOIN media_entries me ON me.id = mei.media_entry_id JOIN media_volumes mv ON mv.id = me.media_volume_id WHERE mei.media_item_id = 1'));
    }

    /** Two songs whose names swap their tags: each relinks, takes its own server rows and its own name. */
    public function testSwappedSongsEachTakeTheirServerRowsAndName(): void
    {
        $this->seedConnections();
        $this->seedSong(1, 11, '02 - A.mp3', track: 1, title: 'A');
        $this->seedSong(2, 12, '01 - B.mp3', track: 2, title: 'B');
        self::assertTrue($this->refiner()->refineFiles([11, 12])->isSuccess());
        self::assertSame('1:1:A,2:2:B', $this->trackLayout(), 'No server yet, so the tags win.');

        $this->seedServerTrack(11, connectionId: 1, remoteId: 'p1', disc: 1, track: 2);
        $this->seedServerTrack(12, connectionId: 1, remoteId: 'p2', disc: 1, track: 1);
        self::assertSame(2, $this->refiner()->refineTitles([1, 999])->getValue());

        self::assertSame('1:2:A,2:1:B', $this->trackLayout());
        self::assertSame((string) $this->tagEntryId(2), $this->scalar("SELECT media_entry_id FROM mediaserver_entries WHERE remote_id = 'p1'"));
        self::assertSame((string) $this->tagEntryId(1), $this->scalar("SELECT media_entry_id FROM mediaserver_entries WHERE remote_id = 'p2'"));
    }

    // Helpers

    /** An item with one flac file and a music row, linked to no entry (a NOT-EXISTS candidate). */
    /** @return iterable<string, array{string, string, ?string, ?string}> */
    public static function artistIdentities(): iterable
    {
        yield 'same name with different ids' => ['Same Artist', 'Same Artist', 'artist-a', 'artist-b'];
        yield 'same name without ids' => ['Same Artist', 'Same Artist', null, null];
        yield 'case variants without ids' => ['SAME ARTIST', 'same artist', null, null];
    }

    /** Track refinement stays within album identity when artist names collide or ids are missing. */
    #[\PHPUnit\Framework\Attributes\DataProvider('artistIdentities')]
    public function testArtistNamesDoNotCombineAlbumTracks(string $firstArtist, string $secondArtist, ?string $firstId, ?string $secondId): void
    {
        $db = $this->libraryDb->getDb();
        $firstName = $db->escapeString($firstArtist);
        $secondName = $db->escapeString($secondArtist);
        $firstMb = $firstId === null ? 'NULL' : "'" . $db->escapeString($firstId) . "'";
        $secondMb = $secondId === null ? 'NULL' : "'" . $db->escapeString($secondId) . "'";
        $db->exec("UPDATE media_titles SET artist = '{$firstName}', musicbrainz_artist_id = {$firstMb} WHERE id = 1");
        $db->exec("INSERT INTO media_titles (id, title, title_path, kind, artist, musicbrainz_artist_id, created_at, updated_at)
            VALUES (2, 'Album', '/lib/Other/Album', 'album', '{$secondName}', {$secondMb}, '2026-01-01', '2026-01-01')");
        foreach ([1, 2] as $id) {
            $db->exec("INSERT INTO media_items (id, media_title_id, part_number, created_at, updated_at) VALUES ({$id}, {$id}, 1, '2026-01-01', '2026-01-01')");
            $this->seedFile(10 + $id, $id, "/lib/{$id}/Album/Track.flac", 'flac');
            $this->seedMusic(10 + $id, disc: 1, track: 1, title: 'Track ' . $id, mbRecording: $id === 1 ? 'recording-a' : null);
        }

        $result = $this->refiner()->refineFiles([11, 12]);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(2, $result->getValue());
        self::assertSame('1:Track 1:recording-a,2:Track 2:missing', $this->scalar(
            "SELECT GROUP_CONCAT(identity) FROM (SELECT mei.media_item_id || ':' || me.name || ':' || COALESCE(me.musicbrainz_recording_id, 'missing') AS identity
                FROM media_entry_items mei JOIN media_entries me ON me.id = mei.media_entry_id
                JOIN media_volumes mv ON mv.id = me.media_volume_id
                WHERE mei.media_title_id = me.media_title_id AND mv.media_title_id = mei.media_title_id ORDER BY mei.media_item_id)",
        ));
    }

    /**
     * A song of another release of the album at the disc and number of a song of the album's own
     * release gets a track of its own on its release's edition, and the track both shared takes back
     * the title the other song gave it, as the update that split the tracks already shared does.
     */
    public function testASongOfAnotherReleaseAtTheSamePlaceGetsATrackOfItsOwnEdition(): void
    {
        $db = $this->libraryDb->getDb();
        $db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, name, created_at, updated_at) VALUES (100, 5, 1, 1, 'Opening (Demo)', '{$this->now}', '{$this->now}')");
        foreach ([[1, 10, '01 - Opening.flac', 'Opening'], [2, 11, '02 - Second.flac', 'Second'], [3, 12, '01 - Opening (Demo).flac', 'Opening (Demo)']] as [$item, $file, $name, $title]) {
            $this->seedSong($item, $file, $name, $file === 11 ? 2 : 1, $title);
        }
        $this->linkItemEntry(100, 1, 1);
        $this->linkItemEntry(100, 3, 1);
        // The demo's lyrics name its line, so they hold its track too.
        $db->exec("INSERT INTO media_items (id, media_title_id, part_number, kind, video_item_id, created_at, updated_at) VALUES (4, 1, 1, 'companion', 3, '{$this->now}', '{$this->now}')");
        $this->seedFile(13, 4, '/lib/Artist/Album/01 - Opening (Demo).lrc', 'lrc');
        $this->linkItemEntry(100, 4, 1);
        $this->seedRelease(10, 'release-standard', 'Album');
        $this->seedRelease(11, 'release-standard', 'Album');
        $this->seedRelease(12, 'release-deluxe', 'Album (Deluxe)');

        self::assertTrue($this->refiner()->refineFiles([10, 11, 12])->isSuccess());

        self::assertSame('', $this->scalar('SELECT group_concat(media_item_id) FROM media_entry_item_spans'), 'the link the demo and its lyrics left was a wrong merge, so History keeps none');
        self::assertSame($this->scalar('SELECT media_entry_id FROM media_entry_items WHERE media_item_id = 3'), $this->scalar('SELECT media_entry_id FROM media_entry_items WHERE media_item_id = 4'), 'the lyrics follow the demo');

        self::assertSame('100', $this->scalar('SELECT group_concat(media_entry_id) FROM media_entry_items WHERE media_item_id = 1'), 'the standard song keeps the track');
        self::assertSame('Opening', $this->scalar('SELECT name FROM media_entries WHERE id = 100'), 'the track takes back its own title');
        self::assertSame(
            'release-deluxe|1|1|Opening (Demo)',
            $this->scalar("SELECT mv.edition || '|' || mv.number || '|' || me.number || '|' || me.name FROM media_entry_items mei
                JOIN media_entries me ON me.id = mei.media_entry_id JOIN media_volumes mv ON mv.id = me.media_volume_id WHERE mei.media_item_id = 3"),
            'the demo has disc 1 track 1 of its release',
        );
        $layout = $this->scalar("SELECT group_concat(media_item_id || ':' || media_entry_id) FROM media_entry_items ORDER BY media_item_id");
        self::assertTrue($this->refiner()->refineFiles([10, 11, 12])->isSuccess());
        self::assertSame($layout, $this->scalar("SELECT group_concat(media_item_id || ':' || media_entry_id) FROM media_entry_items ORDER BY media_item_id"), 'a second run changes nothing');
    }

    /**
     * A song of the album's own release that shared a track with another song of that release and
     * that its tags put at another track keeps the link it left in its History, as every move but
     * one to a release's own track does.
     */
    public function testASongMovedOnItsOwnReleaseKeepsTheLinkItLeft(): void
    {
        $db = $this->libraryDb->getDb();
        $db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, name, created_at, updated_at) VALUES (100, 5, 1, 1, 'Opening', '{$this->now}', '{$this->now}')");
        $this->seedSong(1, 10, '01 - Opening.flac', 1, 'Opening');
        $this->seedSong(2, 11, '02 - Second.flac', 2, 'Second');
        $this->linkItemEntry(100, 1, 1);
        $this->linkItemEntry(100, 2, 1);
        $this->seedRelease(10, 'release-standard', 'Album');
        $this->seedRelease(11, 'release-standard', 'Album');

        self::assertTrue($this->refiner()->refineFiles([10, 11])->isSuccess());

        self::assertSame('100', $this->scalar('SELECT group_concat(media_entry_id) FROM media_entry_items WHERE media_item_id = 1'));
        self::assertSame('2', $this->scalar('SELECT me.number FROM media_entry_items mei JOIN media_entries me ON me.id = mei.media_entry_id WHERE mei.media_item_id = 2'));
        self::assertSame('100:2', $this->scalar("SELECT group_concat(media_entry_id || ':' || media_item_id) FROM media_entry_item_spans"), 'the track it left stays in its History');
    }

    private function seedUnlinkedCandidate(int $itemId, int $fileId, int $track, string $title, int $titleId = 1): void
    {
        $this->libraryDb->getDb()->exec(
            "INSERT INTO media_items (id, media_title_id, part_number, created_at, updated_at)
             VALUES ({$itemId}, {$titleId}, {$itemId}, '{$this->now}', '{$this->now}')",
        );
        $this->seedFile($fileId, $itemId, "/lib/Artist/Album/{$track} - {$title}.flac", 'flac');
        $this->seedMusic($fileId, disc: 1, track: $track, title: $title);
    }

    private function seedSong(int $itemId, int $fileId, string $fileName, int $track, string $title): void
    {
        $this->libraryDb->getDb()->exec(
            "INSERT INTO media_items (id, media_title_id, part_number, created_at, updated_at)
             VALUES ({$itemId}, 1, 1, '{$this->now}', '{$this->now}')",
        );
        $db = $this->libraryDb->getDb();
        $path = $db->escapeString('/lib/Artist/Album/' . $fileName);
        $name = $db->escapeString($fileName);
        $extension = pathinfo($fileName, PATHINFO_EXTENSION);
        $db->exec(
            "INSERT INTO media_files (id, media_item_id, library_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
             VALUES ({$fileId}, {$itemId}, NULL, '{$path}', '{$name}', '{$extension}', 100, 1748000000, '{$this->now}')",
        );
        $this->seedMusic($fileId, disc: 1, track: $track, title: $title);
    }

    private function seedConnections(): void
    {
        $this->libraryDb->getDb()->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'plex_main', 'Plex', 'plex'), (2, 'jf_main', 'Jellyfin', 'jellyfin')");
    }

    /** A server's file row and its track row, attached to the song's current entry as the writer's fallback does. */
    private function seedServerTrack(int $fileId, int $connectionId, string $remoteId, int $disc, int $track): void
    {
        $db = $this->libraryDb->getDb();
        $service = $connectionId === 1 ? 'plex' : 'jellyfin';
        $entryId = Cast::toInt($db->querySingle("SELECT mei.media_entry_id FROM media_files mf JOIN media_entry_items mei ON mei.media_item_id = mf.media_item_id WHERE mf.id = {$fileId}"));
        $db->exec("INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_id, remote_file_id, created_at, updated_at)
            VALUES ({$fileId}, {$connectionId}, '{$service}', '{$remoteId}', 'part-{$remoteId}', '{$this->now}', '{$this->now}')");
        $db->exec("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_id, volume_number, entry_number, created_at, updated_at)
            VALUES ({$entryId}, {$connectionId}, '{$service}', '{$remoteId}', {$disc}, {$track}, '{$this->now}', '{$this->now}')");
    }

    /** Each item's track number and name, in item order, as `item:track:name`. */
    private function trackLayout(): string
    {
        return $this->scalar(
            "SELECT group_concat(row, ',') FROM (SELECT mei.media_item_id || ':' || me.number || ':' || COALESCE(me.name, '') AS row
               FROM media_entry_items mei JOIN media_entries me ON me.id = mei.media_entry_id
              WHERE mei.media_title_id = 1 ORDER BY mei.media_item_id)",
        );
    }

    private function refiner(): MusicTagIdentityRefiner
    {
        // No batch-size argument: exercises the production default.
        return $this->buildRefiner(null);
    }

    private function refinerWithBatchSize(int $batchSize): MusicTagIdentityRefiner
    {
        return $this->buildRefiner($batchSize);
    }

    private function buildRefiner(?int $batchSize): MusicTagIdentityRefiner
    {
        $logger = self::createStub(LoggerInterface::class);
        $factory = new SqliteRunnerFactory();
        $cache = self::createStub(VersionedCache::class);
        $cache->method('bump')->willReturn(Result::success());

        $deps = [
            $this->libraryDb,
            $factory,
            new MediaIdentityRepository($this->libraryDb, $logger, $factory),
            new MediaWriteTransaction($this->libraryDb, $logger, $factory),
            $logger,
        ];

        return $batchSize === null
            ? new MusicTagIdentityRefiner(...$deps)
            : new MusicTagIdentityRefiner(...$deps, sweepBatchSize: $batchSize);
    }

    private function tagEntryId(int $track): int
    {
        return Cast::toInt($this->libraryDb->getDb()->querySingle(
            "SELECT me.id FROM media_entries me JOIN media_volumes mv ON mv.id = me.media_volume_id
             WHERE me.media_title_id = 1 AND mv.number = 1 AND me.number = {$track}",
        ));
    }

    private function linkItemEntry(int $entryId, int $itemId, int $titleId): void
    {
        $this->libraryDb->getDb()->exec(
            "INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at)
             VALUES ({$entryId}, {$itemId}, {$titleId}, 1, '{$this->now}')",
        );
    }

    private function seedFile(int $id, int $itemId, string $path, string $ext): void
    {
        $name = basename($path);
        $this->libraryDb->getDb()->exec(
            "INSERT INTO media_files (id, media_item_id, library_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
             VALUES ({$id}, {$itemId}, NULL, '{$path}', '{$name}', '{$ext}', 100, 1748000000, '{$this->now}')",
        );
    }

    private function seedMusic(int $fileId, int $disc, int $track, ?string $title = null, ?string $mbRecording = null, ?string $discSubtitle = null): void
    {
        $db = $this->libraryDb->getDb();
        $titleSql = $title === null ? 'NULL' : "'" . $db->escapeString($title) . "'";
        $mbSql = $mbRecording === null ? 'NULL' : "'" . $db->escapeString($mbRecording) . "'";
        $subSql = $discSubtitle === null ? 'NULL' : "'" . $db->escapeString($discSubtitle) . "'";
        $db->exec(
            "INSERT INTO mediainfo_music_tags (media_file_id, part_position, track_position, track_title, musicbrainz_recording_id, disc_subtitle, created_at, updated_at)
             VALUES ({$fileId}, {$disc}, {$track}, {$titleSql}, {$mbSql}, {$subSql}, '{$this->now}', '{$this->now}')",
        );
    }

    private function seedRelease(int $fileId, string $release, string $album): void
    {
        $this->libraryDb->getDb()->exec("UPDATE mediainfo_music_tags SET musicbrainz_release_id = '{$release}', album = '{$album}' WHERE media_file_id = {$fileId}");
    }

    private function scalar(string $sql): string
    {
        return Cast::toString($this->libraryDb->getDb()->querySingle($sql));
    }

    private function runMigration(): void
    {
        $taskDb = self::createStub(RuntimeDatabase::class);
        $taskDb->method('ensureAttached')->willReturn(Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase'));
        $cacheDb = self::createStub(CacheSchema::class);
        $cacheDb->method('ensure')->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));

        (new SchemaMigrator(new \App\Core\Utils\SystemMonotonicClock(), $this->libraryDb, self::createStub(LoggerInterface::class), $taskDb, $cacheDb, MigrationStates::temporary(), MigrationStates::temporaryLock()))->migrate();
    }

    private function createMainDatabase(): MainDatabase
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->tempDir);


        return new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
    }
}
