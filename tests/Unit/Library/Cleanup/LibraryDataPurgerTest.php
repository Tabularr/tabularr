<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Cleanup;

use App\Config\Config;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\BulkDeletionGuard;
use App\Library\Cleanup\LibraryDataPurger;
use App\Library\Cleanup\PurgeWorkTables;
use App\Library\Cleanup\RegenerableFileDataCleaner;
use App\Library\Cleanup\SearchIndexCompactor;
use App\Library\Cleanup\TaskFileHistoryPurge;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Files\MediaFileEventRepository;
use App\Library\Files\MediaFileRemovalRepository;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Identity\MediaIdentityPurgeRepository;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Identity\PeopleRepository;
use App\Library\Libraries\LibraryFirstScans;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaServer\Repositories\MediaServerFileRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\ProbeGuardFactory;
use Tests\Support\MigrationStates;
use Tests\Support\RuntimeAttachment;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Proves LibraryDataPurger's hard-delete purge behind Settings / Libraries "Purge Scanned Data".
 *
 * purgeByPath() and purgeByLibrary() are the one path allowed to delete media_items, entries,
 * volumes and titles. Gated by the confirm modal. purgeOrphanedFiles() is the non-destructive
 * contrast. See docs/MEDIA_IDENTITY.md.
 */
final class LibraryDataPurgerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir;
    private string $now = '2026-07-03T10:00:00Z';

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('ldp-test');
    }


    // Path scope: ref-counted identity cleanup + scope isolation


    public function testPurgeByPathHardDeletesScopedFilesAndOrphansOnly(): void
    {
        $purgedPath = $this->tempDir . '/purged';
        $keptPath = $this->tempDir . '/kept';
        mkdir($purgedPath, 0777, true);
        mkdir($keptPath, 0777, true);

        $titlePath = $this->tempDir . '/SharedTitle';
        mkdir($titlePath, 0777, true);

        $purgedFile = $purgedPath . '/S01E01.mkv';
        $keptFile = $keptPath . '/S01E02.mkv';

        $db = $this->createDatabaseConnection();
        $this->runMigration($db);

        [$titleId, $ep1Id, $item1Id, $file1Id] = $this->seedEpisodeWithFile($db, $titlePath, $purgedFile, 1, 1);
        [$titleId2, $ep2Id, $item2Id, $file2Id] = $this->seedEpisodeWithFile($db, $titlePath, $keptFile, 1, 2, $titleId);
        self::assertSame($titleId, $titleId2);

        $this->seedMediaInfoGeneral($db, $file1Id);
        $this->seedServarrFile($db, $file1Id, 100);
        $this->seedMediaFileEvent($db, $file1Id);
        $this->seedMediaInfoGeneral($db, $file2Id);
        $this->seedServarrFile($db, $file2Id, 200);
        $this->seedMediaFileEvent($db, $file2Id);
        // A snapshot points at its version, so the purge must delete it before the version.
        foreach ([$file1Id, $file2Id] as $snapshotId) {
            self::assertTrue($db->exec("INSERT INTO media_file_snapshots (media_file_id, captured_at, snapshot_json) VALUES ($snapshotId, '2026-10-01 00:00:00', '{}')"));
        }

        $purger = $this->createPurger($db, [$file1Id]);
        $result = $purger->purgeByPath($purgedPath);

        self::assertTrue($result->isSuccess(), 'Purge should succeed.');

        /** @var array{files_deleted:int, mediainfo:int, mediamanager:int, events:int, last_run:int, job_files:int, items_deleted:int, entries_deleted:int, volumes_deleted:int, titles_deleted:int} $counts */
        $counts = $result->getValue();
        self::assertSame(1, $counts['files_deleted']);
        self::assertSame(1, $counts['mediainfo']);
        self::assertSame(1, $counts['mediamanager']);
        self::assertSame(1, $counts['events']);
        self::assertSame(1, $counts['items_deleted']);
        self::assertSame(1, $counts['entries_deleted']);
        self::assertSame(0, $counts['volumes_deleted'], 'Volume still referenced by the kept episode entry.');
        self::assertSame(0, $counts['titles_deleted'], 'Title still referenced by the kept episode.');

        self::assertNotNull($ep1Id);
        self::assertNotNull($ep2Id);

        // Purged file: gone entirely (hard delete), not just soft-deleted.
        self::assertSame(0, $this->countRows($db, 'media_files', 'id', $file1Id));
        self::assertSame(0, $this->countRows($db, 'mediainfo_general_tracks', 'media_file_id', $file1Id));
        self::assertSame(0, $this->countRows($db, 'mediamanager_files', 'media_file_id', $file1Id));
        self::assertSame(0, $this->countRows($db, 'media_file_events', 'media_file_id', $file1Id));
        self::assertSame(0, $this->countRows($db, 'media_file_snapshots', 'media_file_id', $file1Id));
        self::assertSame(0, $this->countRows($db, 'media_items', 'id', $item1Id));
        self::assertSame(0, $this->countRows($db, 'media_entries', 'id', $ep1Id));

        // Kept file + its identity chain: untouched.
        self::assertSame(1, $this->countRows($db, 'media_files', 'id', $file2Id));
        self::assertSame(1, $this->countRows($db, 'mediainfo_general_tracks', 'media_file_id', $file2Id));
        self::assertSame(1, $this->countRows($db, 'mediamanager_files', 'media_file_id', $file2Id));
        self::assertSame(1, $this->countRows($db, 'media_file_events', 'media_file_id', $file2Id));
        self::assertSame(1, $this->countRows($db, 'media_file_snapshots', 'media_file_id', $file2Id));
        self::assertSame(1, $this->countRows($db, 'media_items', 'id', $item2Id));
        self::assertSame(1, $this->countRows($db, 'media_entries', 'id', $ep2Id));
        self::assertSame(1, $this->countRows($db, 'media_titles', 'id', $titleId), 'Shared title must survive.');
    }

    // Titles a move left holding nothing

    /**
     * A shape the lab measured, end to end. Sonarr tidies ten loose episodes into one folder, the
     * scan records ten moves, and ten titles are left holding nothing but the rows that left.
     *
     * The action removes exactly those ten, and the title that received the files keeps
     * everything, because it has live files and the guards in the purger's ref-counted
     * deletes are what say so.
     */
    public function testTheTenTitlesAMoveEmptiedGoAndTheOneThatReceivedTheFilesStays(): void
    {
        $db = $this->createDatabaseConnection();
        $this->runMigration($db);

        $emptiedTitleIds = [];
        $movedFileIds = [];
        for ($episode = 1; $episode <= 10; $episode++) {
            $loosePath = $this->tempDir . '/56 Days - S01E' . sprintf('%02d', $episode) . '.mkv';
            [$titleId, , , $fileId] = $this->seedEpisodeWithFile($db, $loosePath, $loosePath, 1, $episode);
            $emptiedTitleIds[] = $titleId;
            $movedFileIds[] = $fileId;
            // What the scan did: the row was matched at the new path and soft-deleted as moved.
            $db->exec("UPDATE media_files SET deleted_at = '{$this->now}', deleted_reason = 'moved' WHERE id = {$fileId}");
        }

        $keptTitlePath = $this->tempDir . '/56 Days';
        $keptFile = $keptTitlePath . '/56 Days - S01E01.mkv';
        [$keptTitleId, , , $keptFileId] = $this->seedEpisodeWithFile($db, $keptTitlePath, $keptFile, 1, 1);

        $purger = $this->createPurger($db, $movedFileIds);

        $preview = $purger->previewTitlesEmptiedByMoves();
        self::assertTrue($preview->isSuccess(), $preview->getMessage());
        /** @var array{titles:int, files:int, refusal:string} $previewData */
        $previewData = $preview->getValue();
        self::assertSame(10, $previewData['titles'], 'the dialog states what the action takes');
        self::assertSame(10, $previewData['files']);
        self::assertSame('', $previewData['refusal']);

        $result = $purger->purgeTitlesEmptiedByMoves();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        /** @var array{files_deleted:int, titles_deleted:int, items_deleted:int, entries_deleted:int, volumes_deleted:int} $counts */
        $counts = $result->getValue();
        self::assertSame(10, $counts['titles_deleted']);
        self::assertSame(10, $counts['files_deleted'], 'the soft-deleted rows go with their titles');
        self::assertSame(10, $counts['items_deleted']);
        self::assertSame(10, $counts['entries_deleted']);
        self::assertSame(10, $counts['volumes_deleted']);

        foreach ($emptiedTitleIds as $titleId) {
            self::assertSame(0, $this->countRows($db, 'media_titles', 'id', $titleId));
        }
        self::assertSame(1, $this->countRows($db, 'media_titles', 'id', $keptTitleId), 'the title that received the files');
        self::assertSame(1, $this->countRows($db, 'media_files', 'id', $keptFileId));

        // The set is empty afterwards, so a second run has nothing to do and says so.
        $second = $purger->previewTitlesEmptiedByMoves();
        self::assertSame(0, $second->getValue()['titles']);
        self::assertNotSame('', $second->getValue()['refusal'], 'a zero and a failure must not read the same');
    }

    /**
     * A title whose files are merely gone is not a candidate. A tombstone is history, and only
     * a move says the content is still in the library somewhere else.
     */
    public function testATitleWhoseFilesWentMissingIsLeftAlone(): void
    {
        $db = $this->createDatabaseConnection();
        $this->runMigration($db);

        $titlePath = $this->tempDir . '/Gone';
        $file = $titlePath . '/S01E01.mkv';
        [$titleId, , , $fileId] = $this->seedEpisodeWithFile($db, $titlePath, $file, 1, 1);
        $db->exec("UPDATE media_files SET deleted_at = '{$this->now}', deleted_reason = 'missing' WHERE id = {$fileId}");

        $purger = $this->createPurger($db, []);

        self::assertSame(0, $purger->previewTitlesEmptiedByMoves()->getValue()['titles']);

        $result = $purger->purgeTitlesEmptiedByMoves();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(0, $result->getValue()['titles_deleted']);
        self::assertSame(1, $this->countRows($db, 'media_titles', 'id', $titleId));
        self::assertSame(1, $this->countRows($db, 'media_files', 'id', $fileId));
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function aPersonsWork(): iterable
    {
        $now = "'2026-01-01 00:00:00'";
        yield 'a manual tag' => ['tags', [
            "INSERT INTO tags (id, tag_key, label, label_normalized, created_at, updated_at) VALUES (9, 'kept', 'Kept', 'kept', $now, $now)",
            "INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at) VALUES (:title, 9, 'person', '', $now)",
        ]];
        // A fold and a handover carry a person's tag to the title kept as Tabularr's own change.
        yield 'a tag a fold carried for a person' => ['tags', [
            "INSERT INTO tags (id, tag_key, label, label_normalized, created_at, updated_at) VALUES (9, 'kept', 'Kept', 'kept', $now, $now)",
            "INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at) VALUES (:title, 9, 'tabularr', '', $now)",
        ]];
        yield 'a hidden tag link' => ['hidden_links', [
            "INSERT INTO connections (id, config_key, name, type) VALUES (4, 'plex-4', 'Plex', 'plex')",
            "INSERT INTO tags (id, tag_key, label, label_normalized, created_at, updated_at) VALUES (9, 'kept', 'Kept', 'kept', $now, $now)",
            "INSERT INTO tag_mappings (id, connection_id, remote_key, direction, tag_id, created_at, updated_at) VALUES (3, 4, 'kept', 'inbound', 9, $now, $now)",
            "INSERT INTO tag_mapping_exclusions (mapping_id, media_title_id, created_at) VALUES (3, :title, $now)",
        ]];
        yield 'a kept folder name' => ['folder_name', ["INSERT INTO media_title_folder_choices (media_title_id, folder_name, manager_id, kept_at) VALUES (:title, 'Kept', 'sonarr-1', $now)"]];
        yield 'metadata choices' => ['metadata_choices', ["INSERT INTO media_title_metadata_choices (media_title_id, first_source, chosen_at) VALUES (:title, 'tmdb', $now)"]];
        yield 'a provider choice' => ['provider_choices', ["INSERT INTO metadataprovider_title_choices (media_title_id, service, provider_id, confirmed_at) VALUES (:title, 'tmdb', '42', $now)"]];
        yield 'an episode match' => ['episode_matches', ["INSERT INTO metadataprovider_entry_matches (media_entry_id, service, state, provider_id, created_at, updated_at) VALUES (:entry, 'tmdb', 'person', '7', $now, $now)"]];
        yield 'an episode answer set aside for a file Sonarr manages' => ['episode_matches', ["INSERT INTO metadataprovider_entry_matches (media_entry_id, service, state, provider_id, set_aside_answer_json, created_at, updated_at) VALUES (:entry, 'thetvdb', 'sure', '3', '[\"7\"]', $now, $now)"]];
    }

    /**
     * A title emptied by moves that holds something a person made is named in the preview with what it
     * holds, and kept by the removal unless the person checks it.
     *
     * @param list<string> $statements
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('aPersonsWork')]
    public function testATitleHoldingAPersonsWorkIsNamedAndKeptUnlessChecked(string $kind, array $statements): void
    {
        $db = $this->createDatabaseConnection();
        $this->runMigration($db);
        [$plainId, , , $plainFileId] = $this->seedEpisodeWithFile($db, $this->tempDir . '/Plain', $this->tempDir . '/Plain/S01E01.mkv', 1, 1);
        [$heldId, $heldEntryId, , $heldFileId] = $this->seedEpisodeWithFile($db, $this->tempDir . '/Held', $this->tempDir . '/Held/S01E01.mkv', 1, 1);
        $db->exec("UPDATE media_files SET deleted_at = '{$this->now}', deleted_reason = 'moved' WHERE id IN ({$plainFileId}, {$heldFileId})");
        foreach ($statements as $statement) {
            self::assertTrue($db->exec(str_replace([':title', ':entry'], [(string) $heldId, (string) $heldEntryId], $statement)), $db->lastErrorMsg());
        }
        $purger = $this->createPurger($db, [$plainFileId]);

        $preview = $purger->previewTitlesEmptiedByMoves();
        self::assertTrue($preview->isSuccess(), $preview->getMessage());
        self::assertSame(1, $preview->getValue()['titles'], 'The count leaves the held title out.');
        self::assertSame(1, $preview->getValue()['files']);
        self::assertSame([['id' => $heldId, 'title' => 'Test Title', 'title_path' => $this->tempDir . '/Held', 'holds' => [$kind]]], $preview->getValue()['held']);

        $kept = $purger->purgeTitlesEmptiedByMoves();
        self::assertTrue($kept->isSuccess(), $kept->getMessage());
        self::assertSame(1, $kept->getValue()['titles_deleted']);
        self::assertSame(0, $this->countRows($db, 'media_titles', 'id', $plainId));
        self::assertSame(1, $this->countRows($db, 'media_titles', 'id', $heldId), 'A title holding a person\'s work stays unless checked.');

        $checked = $this->createPurger($db, [$heldFileId])->purgeTitlesEmptiedByMoves([$heldId]);
        self::assertTrue($checked->isSuccess(), $checked->getMessage());
        self::assertSame(1, $checked->getValue()['titles_deleted']);
        self::assertSame(0, $this->countRows($db, 'media_titles', 'id', $heldId));
    }

    /**
     * A title that holds no file row at all, as a relink leaves one when a scan places its file in
     * another title, is listed and removed with its item, while such a title holding a person's
     * tags or choices is neither listed nor removed, and the pathless title is left to Purge
     * Orphaned Files.
     */
    public function testATitleWithNoFileRowAndNothingOfAPersonsIsRemoved(): void
    {
        $db = $this->createDatabaseConnection();
        $this->runMigration($db);
        [$filmId, , $filmItemId, $filmFileId] = $this->seedEpisodeWithFile($db, $this->tempDir . '/Alien (1979).mkv', $this->tempDir . '/Alien (1979).mkv');
        [$emptyId, , , $subtitleId] = $this->seedEpisodeWithFile($db, $this->tempDir . '/Alien (1979).en.srt', $this->tempDir . '/Alien (1979).en.srt');
        [$heldId, , , $heldFileId] = $this->seedEpisodeWithFile($db, $this->tempDir . '/Aliens (1986).en.srt', $this->tempDir . '/Aliens (1986).en.srt');
        // What the scan did: the subtitles joined the film's item, and their titles hold no file row.
        $db->exec("UPDATE media_files SET media_item_id = {$filmItemId} WHERE id IN ({$subtitleId}, {$heldFileId})");
        $db->exec("INSERT INTO media_title_metadata_choices (media_title_id, first_source, chosen_at) VALUES ({$heldId}, 'tmdb', '{$this->now}')");
        $db->exec("INSERT INTO media_titles (title, title_path, created_at, updated_at) VALUES ('', '', '{$this->now}', '{$this->now}')");
        $pathlessId = (int) $db->lastInsertRowID();
        // The title owns no file, so the purge passes an empty list of files to its collaborators once.
        $purger = $this->createPurger($db, [], expectedCalls: 1);

        $preview = $purger->previewTitlesEmptiedByMoves();
        self::assertTrue($preview->isSuccess(), $preview->getMessage());
        self::assertSame(1, $preview->getValue()['titles']);
        self::assertSame(0, $preview->getValue()['files']);
        self::assertSame([], $preview->getValue()['held'], 'A title with no file row that holds a person\'s work is not offered.');
        self::assertSame('', $preview->getValue()['refusal']);

        $result = $purger->purgeTitlesEmptiedByMoves([$heldId]);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(1, $result->getValue()['titles_deleted']);
        self::assertSame(1, $result->getValue()['items_deleted']);
        self::assertSame(0, $this->countRows($db, 'media_titles', 'id', $emptyId));
        self::assertSame(1, $this->countRows($db, 'media_titles', 'id', $heldId), 'Checking cannot take a title the dialog never offered.');
        self::assertSame(1, $this->countRows($db, 'media_titles', 'id', $pathlessId));
        self::assertSame(1, $this->countRows($db, 'media_titles', 'id', $filmId));
        self::assertSame(3, $this->countRows($db, 'media_files', 'media_item_id', $filmItemId), 'The files stay on the film.');
        self::assertSame(1, $this->countRows($db, 'media_files', 'id', $filmFileId));
    }

    /**
     * A tag rule that a person took off a title is that person's choice, as a manual tag is, so an
     * empty title that holds only such an exclusion is held: one with no file row is neither offered
     * nor removed, and one whose files moved is offered as held and kept unless it is checked.
     * Removing it would drop the exclusion, and a title made again at the same folder would take
     * the rule's tag and push it to Sonarr or Radarr.
     */
    public function testAnEmptyTitleHoldingARuleAPersonTookOffIsHeld(): void
    {
        $db = $this->createDatabaseConnection();
        $this->runMigration($db);
        [, , $filmItemId] = $this->seedEpisodeWithFile($db, $this->tempDir . '/Alien (1979).mkv', $this->tempDir . '/Alien (1979).mkv');
        [$bareId, , , $subtitleId] = $this->seedEpisodeWithFile($db, $this->tempDir . '/Alien (1979).en.srt', $this->tempDir . '/Alien (1979).en.srt');
        [$movedId, , , $movedFileId] = $this->seedEpisodeWithFile($db, $this->tempDir . '/Moved', $this->tempDir . '/Moved/S01E01.mkv', 1, 1);
        $db->exec("UPDATE media_files SET media_item_id = {$filmItemId} WHERE id = {$subtitleId}");
        $db->exec("UPDATE media_files SET deleted_at = '{$this->now}', deleted_reason = 'moved' WHERE id = {$movedFileId}");
        $db->exec("INSERT INTO tag_definitions (id, kind, name, name_normalized, created_at, updated_at) VALUES (7, 'rule', 'Anime', 'anime', '{$this->now}', '{$this->now}')");
        foreach ([$bareId, $movedId] as $titleId) {
            $db->exec("INSERT INTO tag_definition_titles (definition_id, media_title_id, kind, dedupe_key, reason, created_at)
                VALUES (7, {$titleId}, 'exclusion', 'excl:7:{$titleId}', 'Removed on the title page', '{$this->now}')");
        }
        // Nothing is removed, so the purge passes no file to its collaborators.
        $purger = $this->createPurger($db, [], expectedCalls: 0);

        $preview = $purger->previewTitlesEmptiedByMoves();
        self::assertTrue($preview->isSuccess(), $preview->getMessage());
        self::assertSame(0, $preview->getValue()['titles'], 'Neither title is removed without a check.');
        self::assertSame([$movedId], array_column($preview->getValue()['held'], 'id'), 'Only the title whose files moved is offered, as held.');
        self::assertSame(['rule_exclusions'], $preview->getValue()['held'][0]['holds'] ?? null);

        $result = $purger->purgeTitlesEmptiedByMoves();
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(1, $this->countRows($db, 'media_titles', 'id', $bareId));
        self::assertSame(1, $this->countRows($db, 'media_titles', 'id', $movedId));
        self::assertSame(2, $this->countRows($db, 'tag_definition_titles', 'definition_id', 7), 'Both exclusions stay.');
    }

    /** A removal that keeps every empty title, because each holds a person's work, says so. */
    public function testARemovalThatKeptEveryTitleSaysWhy(): void
    {
        $db = $this->createDatabaseConnection();
        $this->runMigration($db);
        [$heldId, , , $heldFileId] = $this->seedEpisodeWithFile($db, $this->tempDir . '/Held', $this->tempDir . '/Held/S01E01.mkv', 1, 1);
        $db->exec("UPDATE media_files SET deleted_at = '{$this->now}', deleted_reason = 'moved' WHERE id = {$heldFileId}");
        $db->exec("INSERT INTO media_title_metadata_choices (media_title_id, first_source, chosen_at) VALUES ({$heldId}, 'tmdb', '{$this->now}')");

        $result = $this->createPurger($db, [])->purgeTitlesEmptiedByMoves();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(0, $result->getValue()['titles_deleted']);
        self::assertStringContainsString('none was checked', $result->getMessage());
    }


    // Enforced FKs. Every table hanging off the purged rows must be cleared

    // Enforced FKs. Every table hanging off the purged rows must be cleared


    /**
     * The whole dependent graph, on a title that ends up fully orphaned.
     *
     * Foreign keys are enforced and nothing cascades, so a table left out of the
     * purge does not leak rows. `deleteFilesByIds` (or one of the identity
     * deletes) fails with "FOREIGN KEY constraint failed" and the transaction
     * rolls back after doing all its work, which is exactly what a real purge did
     * for every library that had media-server data. Each row seeded here sits on
     * a different FK edge, so a table dropped from any of the three lists
     * (RegenerableFileDataCleaner's, deleteFilesByIds', deleteOrphaned*()'s)
     * fails this test rather than production.
     *
     * Wired to the REAL RegenerableFileDataCleaner. Mocking it is what let the
     * missing `mediaserver_files` delete pass the suite in the first place.
     */
    public function testPurgeClearsEveryDependentTableUnderEnforcedForeignKeys(): void
    {
        $path = $this->tempDir . '/fk';
        mkdir($path, 0777, true);
        $titlePath = $this->tempDir . '/FkTitle';
        mkdir($titlePath, 0777, true);
        $file = $path . '/S01E01.mkv';

        $db = $this->createDatabaseConnection();
        $this->runMigration($db);

        self::assertSame(1, (int) $db->querySingle('PRAGMA foreign_keys'), 'This test is meaningless without FK enforcement.');

        [$titleId, $entryId, $itemId, $fileId] = $this->seedEpisodeWithFile($db, $titlePath, $file, 1, 1);
        self::assertNotNull($entryId);
        $volumeId = (int) $db->querySingle("SELECT media_volume_id FROM media_entries WHERE id = {$entryId}");
        $connectionId = $this->seedConnection($db);

        // Per-file dependents (block the media_files hard delete).
        $this->seedMediaInfoGeneral($db, $fileId);
        $this->seedServarrFile($db, $fileId, 100);
        $this->seedMediaFileEvent($db, $fileId);
        $db->exec(
            "INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at)
             VALUES ({$fileId}, {$connectionId}, 'plex', 'part-1', '{$this->now}', '{$this->now}')",
        );
        $db->exec("INSERT INTO media_file_trash_entries (media_file_id, trashed_path) VALUES ({$fileId}, '/trash/S01E01.mkv')");

        // Per-identity dependents (block the orphaned title/volume/entry deletes).
        $entryPersonId = $this->seedPerson($db, 'Entry Guest');
        $titlePersonId = $this->seedPerson($db, 'Title Lead');
        $db->exec(
            "INSERT INTO media_entry_people (media_entry_id, person_id, role_kind, created_at, updated_at)
             VALUES ({$entryId}, {$entryPersonId}, 'guest', '{$this->now}', '{$this->now}')",
        );
        $db->exec(
            "INSERT INTO media_title_people (media_title_id, person_id, role_kind, created_at, updated_at)
             VALUES ({$titleId}, {$titlePersonId}, 'actor', '{$this->now}', '{$this->now}')",
        );
        $db->exec(
            "INSERT INTO mediamanager_titles (media_title_id, connection_id, remote_id, created_at, updated_at, service)
             VALUES ({$titleId}, {$connectionId}, 55, '{$this->now}', '{$this->now}', 'sonarr')",
        );
        // A leftover probe row is not just clutter: it says "Servarr was already asked
        // about this title and has nothing", so if the title is ever re-created the
        // probe answers its owed read and its columns stay blank. The exact silent gap
        // mediamanager_title_absences exists to close (V58ServarrTitleProbes).
        $db->exec(
            "INSERT INTO mediamanager_title_absences (media_title_id, probed_at)
             VALUES ({$titleId}, '{$this->now}')",
        );
        $db->exec(
            "INSERT INTO mediamanager_entries (media_entry_id, connection_id, remote_id, created_at, updated_at, service)
             VALUES ({$entryId}, {$connectionId}, 66, '{$this->now}', '{$this->now}', 'sonarr')",
        );
        $db->exec(
            "INSERT INTO mediamanager_volumes (media_volume_id, connection_id, created_at, updated_at, service)
             VALUES ({$volumeId}, {$connectionId}, '{$this->now}', '{$this->now}', 'sonarr')",
        );
        $db->exec(
            "INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, created_at, updated_at)
             VALUES ({$titleId}, {$connectionId}, 'plex', 'rk-t', '{$this->now}', '{$this->now}')",
        );
        $db->exec(
            "INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_id, created_at, updated_at)
             VALUES ({$entryId}, {$connectionId}, 'plex', 'rk-e', '{$this->now}', '{$this->now}')",
        );
        $db->exec(
            "INSERT INTO mediaserver_volumes (media_volume_id, connection_id, service, remote_id, created_at, updated_at)
             VALUES ({$volumeId}, {$connectionId}, 'plex', 'rk-v', '{$this->now}', '{$this->now}')",
        );

        $seeded = [
            ['mediainfo_general_tracks', 'media_file_id', $fileId],
            ['mediamanager_files', 'media_file_id', $fileId],
            ['mediaserver_files', 'media_file_id', $fileId],
            ['media_files', 'id', $fileId],
            ['media_items', 'id', $itemId],
            ['media_entry_people', 'media_entry_id', $entryId],
            ['mediamanager_entries', 'media_entry_id', $entryId],
            ['mediaserver_entries', 'media_entry_id', $entryId],
            ['media_entries', 'id', $entryId],
            ['mediamanager_volumes', 'media_volume_id', $volumeId],
            ['mediaserver_volumes', 'media_volume_id', $volumeId],
            ['media_volumes', 'id', $volumeId],
            ['media_title_people', 'media_title_id', $titleId],
            ['mediamanager_titles', 'media_title_id', $titleId],
            ['mediamanager_title_absences', 'media_title_id', $titleId],
            ['mediaserver_titles', 'media_title_id', $titleId],
            ['media_titles', 'id', $titleId],
        ];

        // SQLite3::exec() fails silently, so an INSERT that never landed. A renamed
        // column, a table the migrator no longer creates. Would leave every
        // "0 rows afterwards" assertion below trivially true. Prove the row is there
        // first, or this test passes by testing nothing.
        foreach ($seeded as [$table, $column, $id]) {
            self::assertSame(1, $this->countRows($db, $table, $column, $id), 'Fixture row missing from ' . $table . '.');
        }

        $result = $this->createPurger($db, [$fileId], true)->purgeByPath($path);

        self::assertTrue($result->isSuccess(), 'Purge failed: ' . $result->getMessage());

        /** @var array{files_deleted:int, mediainfo:int, mediamanager:int, mediaserver:int, titles_deleted:int} $counts */
        $counts = $result->getValue();
        self::assertSame(1, $counts['files_deleted']);
        self::assertSame(1, $counts['mediaserver'], 'mediaserver_files is Tier-1 regenerable data and must be reported.');
        self::assertSame(1, $counts['titles_deleted'], 'Nothing references the title any more — it must go.');

        self::assertSame(1, $this->countRows($db, 'media_file_trash_entries', 'media_file_id', $fileId), 'A purge leaves the trash entry, so its copy stays listed.');
        foreach ($seeded as [$table, $column, $id]) {
            self::assertSame(0, $this->countRows($db, $table, $column, $id), $table . ' still holds rows for the purged scope.');
        }

        self::assertEmpty(
            $this->foreignKeyViolations($db),
            'The purge left the database with dangling foreign keys.',
        );
    }


    // The scope is emptied, not merely unlinked


    /**
     * Purging a scope must leave nothing of that scope behind, including the
     * rows no file ever matched.
     *
     * Walking outwards from the purged files reaches only identity rows some file
     * pointed at. The metadata sources create plenty that no file does: an episode
     * with no release, a season holding only those, an item left file-less by an
     * earlier hard delete. Each survives that walk, and each then holds the title
     * alive on its own ref-count guard, which is how a real library purged down
     * to zero files still kept 3 523 titles, 4 921 volumes, 54 505 entries and
     * every `servarr_*` / `mediaserver_*` row hanging off them.
     *
     * The leftovers are not inert. A plain rescan re-links the surviving entries,
     * but Servarr's `findTitlesNeedingSync()` skips any title whose leftover
     * `mediamanager_titles` row still carries a `servarr_updated_at`. So the
     * re-discovered files never get their `mediamanager_files` back, and the user is
     * left with permanently blank Servarr columns until a forced pass. Hence the
     * `servarr_updated_at` in the fixture below: it is the field that makes a
     * leftover title poisonous rather than merely untidy.
     */
    public function testPurgeEmptiesTheScopeIncludingRowsNoFileEverMatched(): void
    {
        $path = $this->tempDir . '/sweep';
        mkdir($path, 0777, true);
        $titlePath = $this->tempDir . '/SweepTitle';
        mkdir($titlePath, 0777, true);

        $db = $this->createDatabaseConnection();
        $this->runMigration($db);

        [$titleId, $entryId, $itemId, $fileId] = $this->seedEpisodeWithFile($db, $titlePath, $path . '/S01E01.mkv', 1, 1);
        self::assertNotNull($entryId);
        $volumeId = (int) $db->querySingle("SELECT media_volume_id FROM media_entries WHERE id = {$entryId}");
        $connectionId = $this->seedConnection($db);

        // The episode Sonarr knows about but no file ever matched.
        $db->exec(
            "INSERT INTO media_entries (media_volume_id, media_title_id, number, created_at, updated_at)
             VALUES ({$volumeId}, {$titleId}, 2, '{$this->now}', '{$this->now}')",
        );
        $filelessEntryId = (int) $db->lastInsertRowID();
        $db->exec(
            "INSERT INTO mediamanager_entries (media_entry_id, connection_id, remote_id, created_at, updated_at, service)
             VALUES ({$filelessEntryId}, {$connectionId}, 77, '{$this->now}', '{$this->now}', 'sonarr')",
        );

        // A season with no entry left to name it.
        $db->exec(
            "INSERT INTO media_volumes (media_title_id, number, created_at, updated_at)
             VALUES ({$titleId}, 2, '{$this->now}', '{$this->now}')",
        );
        $emptyVolumeId = (int) $db->lastInsertRowID();

        // An item left file-less by an earlier hard delete: no surviving file names
        // it, so the walk from the purged files never reaches it.
        $db->exec(
            "INSERT INTO media_items (media_title_id, created_at, updated_at)
             VALUES ({$titleId}, '{$this->now}', '{$this->now}')",
        );
        $strayItemId = (int) $db->lastInsertRowID();

        $db->exec(
            "INSERT INTO mediamanager_titles (media_title_id, connection_id, remote_id, remote_updated_at, created_at, updated_at, service)
             VALUES ({$titleId}, {$connectionId}, 55, '{$this->now}', '{$this->now}', '{$this->now}', 'sonarr')",
        );
        $db->exec(
            "INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, created_at, updated_at)
             VALUES ({$titleId}, {$connectionId}, 'plex', 'rk-t', '{$this->now}', '{$this->now}')",
        );
        $personId = $this->seedPerson($db, 'Swept Actor');
        $db->exec(
            "INSERT INTO media_title_people (media_title_id, person_id, role_kind, created_at, updated_at)
             VALUES ({$titleId}, {$personId}, 'actor', '{$this->now}', '{$this->now}')",
        );

        $seeded = [
            ['media_files', 'id', $fileId],
            ['media_items', 'id', $itemId],
            ['media_items', 'id', $strayItemId],
            ['media_entries', 'id', $entryId],
            ['media_entries', 'id', $filelessEntryId],
            ['mediamanager_entries', 'media_entry_id', $filelessEntryId],
            ['media_volumes', 'id', $volumeId],
            ['media_volumes', 'id', $emptyVolumeId],
            ['mediamanager_titles', 'media_title_id', $titleId],
            ['mediaserver_titles', 'media_title_id', $titleId],
            ['media_title_people', 'media_title_id', $titleId],
            ['people', 'id', $personId],
            ['media_titles', 'id', $titleId],
        ];
        foreach ($seeded as [$table, $column, $id]) {
            self::assertSame(1, $this->countRows($db, $table, $column, $id), 'Fixture row missing from ' . $table . '.');
        }

        $result = $this->createPurger($db, [$fileId], true)->purgeByPath($path);
        self::assertTrue($result->isSuccess(), 'Purge failed: ' . $result->getMessage());

        foreach ($seeded as [$table, $column, $id]) {
            self::assertSame(
                0,
                $this->countRows($db, $table, $column, $id),
                $table . ' survived a purge of the only scope that used it.',
            );
        }

        /** @var array{items_deleted: int, entries_deleted: int, volumes_deleted: int, titles_deleted: int, people_deleted: int} $counts */
        $counts = $result->getValue();
        self::assertSame(2, $counts['items_deleted'], 'The already-file-less stray item is purged too.');
        self::assertSame(2, $counts['entries_deleted'], 'The entry no file matched is purged too.');
        self::assertSame(2, $counts['volumes_deleted'], 'The season no entry names is purged too.');
        self::assertSame(1, $counts['titles_deleted']);
        self::assertSame(1, $counts['people_deleted'], 'A person whose every credit went with the purge is scanned data.');

        self::assertEmpty(
            $this->foreignKeyViolations($db),
            'The purge left the database with dangling foreign keys.',
        );
    }

    /**
     * The counterweight: widening the sweep must not reach into a library nobody
     * purged.
     *
     * The safety property is "the title kept an item". An item survives only while
     * a live media_files row points at it, so a title still holding one is a title
     * another library is still using, and its skeleton, file-less entries
     * included, is left completely alone. Without this the widening would be a
     * data-loss bug rather than a fix, and it is not observable from the
     * single-library test above.
     */
    public function testATitleSharedWithAnUnpurgedLibraryKeepsItsWholeSkeleton(): void
    {
        $purgedPath = $this->tempDir . '/lib-a';
        $keptPath = $this->tempDir . '/lib-b';
        mkdir($purgedPath, 0777, true);
        mkdir($keptPath, 0777, true);
        $titlePath = $this->tempDir . '/SharedTitle';
        mkdir($titlePath, 0777, true);

        $db = $this->createDatabaseConnection();
        $this->runMigration($db);

        [$titleId, $purgedEntryId, $purgedItemId, $purgedFileId]
            = $this->seedEpisodeWithFile($db, $titlePath, $purgedPath . '/S01E01.mkv', 1, 1);
        [, $keptEntryId, $keptItemId, $keptFileId]
            = $this->seedEpisodeWithFile($db, $titlePath, $keptPath . '/S01E02.mkv', 1, 2, $titleId);
        self::assertNotNull($purgedEntryId);
        self::assertNotNull($keptEntryId);

        $volumeId = (int) $db->querySingle("SELECT media_volume_id FROM media_entries WHERE id = {$keptEntryId}");
        $connectionId = $this->seedConnection($db);

        // A file-less episode of the SHARED title. The single-library case purges
        // exactly this row; here it must survive untouched.
        $db->exec(
            "INSERT INTO media_entries (media_volume_id, media_title_id, number, created_at, updated_at)
             VALUES ({$volumeId}, {$titleId}, 3, '{$this->now}', '{$this->now}')",
        );
        $filelessEntryId = (int) $db->lastInsertRowID();
        $db->exec(
            "INSERT INTO mediamanager_titles (media_title_id, connection_id, remote_id, created_at, updated_at, service)
             VALUES ({$titleId}, {$connectionId}, 55, '{$this->now}', '{$this->now}', 'sonarr')",
        );
        $personId = $this->seedPerson($db, 'Shared Actor');
        $db->exec(
            "INSERT INTO media_title_people (media_title_id, person_id, role_kind, created_at, updated_at)
             VALUES ({$titleId}, {$personId}, 'actor', '{$this->now}', '{$this->now}')",
        );

        $result = $this->createPurger($db, [$purgedFileId], true)->purgeByPath($purgedPath);
        self::assertTrue($result->isSuccess(), 'Purge failed: ' . $result->getMessage());

        // Gone: everything the purged path owned.
        self::assertSame(0, $this->countRows($db, 'media_files', 'id', $purgedFileId));
        self::assertSame(0, $this->countRows($db, 'media_items', 'id', $purgedItemId));
        self::assertSame(0, $this->countRows($db, 'media_entries', 'id', $purgedEntryId));

        // Kept: everything the other library still uses, and the shared title's
        // file-less entry along with it.
        self::assertSame(1, $this->countRows($db, 'media_files', 'id', $keptFileId), 'The other library lost a file.');
        self::assertSame(1, $this->countRows($db, 'media_items', 'id', $keptItemId));
        self::assertSame(1, $this->countRows($db, 'media_entries', 'id', $keptEntryId));
        self::assertSame(
            1,
            $this->countRows($db, 'media_entries', 'id', $filelessEntryId),
            'A file-less entry of a title another library still uses must not be swept.',
        );
        self::assertSame(1, $this->countRows($db, 'media_volumes', 'id', $volumeId));
        self::assertSame(1, $this->countRows($db, 'media_titles', 'id', $titleId));
        self::assertSame(1, $this->countRows($db, 'mediamanager_titles', 'media_title_id', $titleId));
        self::assertSame(
            1,
            $this->countRows($db, 'people', 'id', $personId),
            'The person still holds a credit on the surviving title.',
        );

        /** @var array{titles_deleted: int, people_deleted: int} $counts */
        $counts = $result->getValue();
        self::assertSame(0, $counts['titles_deleted']);
        self::assertSame(0, $counts['people_deleted']);

        self::assertEmpty($this->foreignKeyViolations($db), 'The purge left dangling foreign keys.');
    }

    /**
     * A re-run must be able to finish a scope whose files an earlier purge
     * already removed.
     *
     * This is the state the under-deleting purge left on the reference library:
     * zero `media_files`, but 3 523 titles, 4 921 volumes, 54 505 entries and
     * every satellite still present. Collecting identity candidates only through
     * the files being deleted made that state unreachable. Re-running the purge
     * found no file ids, returned all-zero counts and cleaned nothing, so there
     * was no way to finish the job from the UI at all. Scope titles are therefore
     * collected by `title_path`, independently of which files survive.
     */
    public function testAReRunFinishesAScopeWhoseFilesAnEarlierPurgeAlreadyRemoved(): void
    {
        $path = $this->tempDir . '/rerun';
        $titlePath = $path . '/Leftover Show (2019)';
        mkdir($titlePath, 0777, true);

        $db = $this->createDatabaseConnection();
        $this->runMigration($db);

        $db->exec(
            "INSERT INTO media_titles (title, title_path, kind, created_at, updated_at)
             VALUES ('Leftover Show', '{$titlePath}', 'series', '{$this->now}', '{$this->now}')",
        );
        $titleId = (int) $db->lastInsertRowID();
        $db->exec(
            "INSERT INTO media_volumes (media_title_id, number, created_at, updated_at)
             VALUES ({$titleId}, 1, '{$this->now}', '{$this->now}')",
        );
        $volumeId = (int) $db->lastInsertRowID();
        $db->exec(
            "INSERT INTO media_entries (media_volume_id, media_title_id, number, created_at, updated_at)
             VALUES ({$volumeId}, {$titleId}, 1, '{$this->now}', '{$this->now}')",
        );
        $entryId = (int) $db->lastInsertRowID();

        $connectionId = $this->seedConnection($db);
        $db->exec(
            "INSERT INTO mediamanager_titles (media_title_id, connection_id, remote_id, remote_updated_at, created_at, updated_at, service)
             VALUES ({$titleId}, {$connectionId}, 55, '{$this->now}', '{$this->now}', '{$this->now}', 'sonarr')",
        );
        $db->exec(
            "INSERT INTO mediamanager_entries (media_entry_id, connection_id, remote_id, created_at, updated_at, service)
             VALUES ({$entryId}, {$connectionId}, 66, '{$this->now}', '{$this->now}', 'sonarr')",
        );
        $personId = $this->seedPerson($db, 'Leftover Actor');
        $db->exec(
            "INSERT INTO media_title_people (media_title_id, person_id, role_kind, created_at, updated_at)
             VALUES ({$titleId}, {$personId}, 'actor', '{$this->now}', '{$this->now}')",
        );

        self::assertSame(
            0,
            (int) $db->querySingle('SELECT COUNT(*) FROM media_files'),
            'The point of this fixture is that no file remains to walk from.',
        );

        $seeded = [
            ['media_titles', 'id', $titleId],
            ['media_volumes', 'id', $volumeId],
            ['media_entries', 'id', $entryId],
            ['mediamanager_titles', 'media_title_id', $titleId],
            ['mediamanager_entries', 'media_entry_id', $entryId],
            ['media_title_people', 'media_title_id', $titleId],
            ['people', 'id', $personId],
        ];
        foreach ($seeded as [$table, $column, $id]) {
            self::assertSame(1, $this->countRows($db, $table, $column, $id), 'Fixture row missing from ' . $table . '.');
        }

        $result = $this->createPurger($db, [], true)->purgeByPath($path);
        self::assertTrue($result->isSuccess(), 'Purge failed: ' . $result->getMessage());

        foreach ($seeded as [$table, $column, $id]) {
            self::assertSame(
                0,
                $this->countRows($db, $table, $column, $id),
                $table . ' survived a re-run of the purge that owns it.',
            );
        }

        /** @var array{files_deleted: int, titles_deleted: int, entries_deleted: int, volumes_deleted: int, people_deleted: int} $counts */
        $counts = $result->getValue();
        self::assertSame(0, $counts['files_deleted'], 'There were no files left to delete.');
        self::assertSame(1, $counts['titles_deleted']);
        self::assertSame(1, $counts['entries_deleted']);
        self::assertSame(1, $counts['volumes_deleted']);
        self::assertSame(1, $counts['people_deleted']);

        self::assertEmpty($this->foreignKeyViolations($db), 'The purge left dangling foreign keys.');
    }

    /**
     * The scope-title collector must not reach outside its own scope.
     *
     * `title_path` is matched as a subtree range, so a title parked beside the
     * purged path, sharing a prefix but not a directory boundary, must not be
     * swept. Cheap to get wrong (`LIKE 'dir%'` instead of `'dir/%'`), and
     * invisible in every other test here because they all purge the only title
     * present.
     */
    public function testTheScopeTitleSweepStopsAtTheDirectoryBoundary(): void
    {
        $path = $this->tempDir . '/lib';
        $siblingTitlePath = $this->tempDir . '/lib-extra/Neighbor Show (2020)';
        mkdir($path, 0777, true);
        mkdir($siblingTitlePath, 0777, true);

        $db = $this->createDatabaseConnection();
        $this->runMigration($db);

        $db->exec(
            "INSERT INTO media_titles (title, title_path, kind, created_at, updated_at)
             VALUES ('Neighbor Show', '{$siblingTitlePath}', 'series', '{$this->now}', '{$this->now}')",
        );
        $siblingTitleId = (int) $db->lastInsertRowID();

        $result = $this->createPurger($db, [], true)->purgeByPath($path);
        self::assertTrue($result->isSuccess(), 'Purge failed: ' . $result->getMessage());

        self::assertSame(
            1,
            $this->countRows($db, 'media_titles', 'id', $siblingTitleId),
            '"/lib" must not sweep a title under "/lib-extra".',
        );
    }


    /**
     * Two libraries may name folders one inside the other, as `/Series` and `/Series/Anime` do.
     * A person who purges the outer path confirmed that path's library, so the inner library
     * keeps its files, its titles, a tag the person put on one, and its first scan.
     */
    public function testPurgeByPathLeavesAnotherLibraryPathInsideIt(): void
    {
        $db = $this->createDatabaseConnection();
        $this->runMigration($db);

        $outerLibrary = $this->seedLibrary($db, 'Series');
        $innerLibrary = $this->seedLibrary($db, 'Anime');
        $outerPath = $this->tempDir . '/Series';
        $innerPath = $outerPath . '/Anime';
        $outerPathId = $this->seedLibraryPath($db, $outerLibrary, $outerPath);
        $innerPathId = $this->seedLibraryPath($db, $innerLibrary, $innerPath);
        $this->stamp($db, $outerPathId, $innerPathId);
        mkdir($outerPath . '/Outer Show', 0777, true);
        mkdir($innerPath . '/Inner Show', 0777, true);

        [$outerTitleId, , , $outerFileId] = $this->seedEpisodeWithFile($db, $outerPath . '/Outer Show', $outerPath . '/Outer Show/S01E01.mkv', 1, 1, null, $outerLibrary);
        [$innerTitleId, , $innerItemId, $innerFileId] = $this->seedEpisodeWithFile($db, $innerPath . '/Inner Show', $innerPath . '/Inner Show/S01E01.mkv', 1, 1, null, $innerLibrary);
        [, , , $innerGoneFileId] = $this->seedEpisodeWithFile($db, $innerPath . '/Inner Show', $innerPath . '/Inner Show/S01E02.mkv', 1, 2, $innerTitleId, $innerLibrary);
        $db->exec("UPDATE media_files SET deleted_at = '{$this->now}', deleted_reason = 'missing' WHERE id = {$innerGoneFileId}");
        $db->exec("INSERT INTO tags (tag_key, label, label_normalized, created_at, updated_at) VALUES ('mine', 'Mine', 'mine', '{$this->now}', '{$this->now}')");
        $tagId = (int) $db->lastInsertRowID();
        $db->exec("INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at)
                   VALUES ({$innerTitleId}, {$tagId}, 'person', '', '{$this->now}')");

        $result = $this->createPurger($db, [$outerFileId])->purgeByPath($outerPath);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(0, $this->countRows($db, 'media_files', 'id', $outerFileId), 'The file of the purged path goes.');
        self::assertSame(0, $this->countRows($db, 'media_titles', 'id', $outerTitleId), 'The title of the purged path goes.');
        self::assertSame(1, $this->countRows($db, 'media_files', 'id', $innerFileId), 'A file of the library path inside it stays.');
        self::assertSame(1, $this->countRows($db, 'media_files', 'id', $innerGoneFileId), 'So does the record of a file that went missing there.');
        self::assertSame(1, $this->countRows($db, 'media_items', 'id', $innerItemId));
        self::assertSame(1, $this->countRows($db, 'media_titles', 'id', $innerTitleId), 'The title of the library path inside it stays.');
        self::assertSame(1, $this->countRows($db, 'media_title_tags', 'media_title_id', $innerTitleId), 'So does the tag a person put on it.');
        self::assertNull($this->firstScannedAt($db, $outerPathId), 'The purged path is before its first scan again.');
        self::assertSame('2026-08-13 00:00:00', $this->firstScannedAt($db, $innerPathId), 'The path inside it lost nothing, so its first scan stands.');
    }

    /** A title with no file left, under the library path inside the purged one, is that library's too. */
    public function testPurgeByPathLeavesAFilelessTitleOfTheLibraryPathInsideIt(): void
    {
        $db = $this->createDatabaseConnection();
        $this->runMigration($db);

        $outerPath = $this->tempDir . '/Series';
        $innerPath = $outerPath . '/Anime';
        $this->seedLibraryPath($db, $this->seedLibrary($db, 'Series'), $outerPath);
        $this->seedLibraryPath($db, $this->seedLibrary($db, 'Anime'), $innerPath);
        $db->exec(
            "INSERT INTO media_titles (title, title_path, kind, created_at, updated_at)
             VALUES ('Announced Show', '{$innerPath}/Announced Show', 'series', '{$this->now}', '{$this->now}')",
        );
        $innerTitleId = (int) $db->lastInsertRowID();
        $db->exec(
            "INSERT INTO media_titles (title, title_path, kind, created_at, updated_at)
             VALUES ('Left Behind', '{$outerPath}/Left Behind', 'series', '{$this->now}', '{$this->now}')",
        );
        $outerTitleId = (int) $db->lastInsertRowID();

        $result = $this->createPurger($db, [], true)->purgeByPath($outerPath);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(0, $this->countRows($db, 'media_titles', 'id', $outerTitleId), 'A title with no file under the purged path goes.');
        self::assertSame(1, $this->countRows($db, 'media_titles', 'id', $innerTitleId), 'One under the library path inside it stays.');
    }

    // "All means all". Already soft-deleted rows under scope are purged too


    public function testPurgeByPathIncludesAlreadySoftDeletedRows(): void
    {
        $path = $this->tempDir . '/stale';
        mkdir($path, 0777, true);
        $titlePath = $this->tempDir . '/StaleTitle';
        mkdir($titlePath, 0777, true);
        $file = $path . '/Movie.mkv';

        $db = $this->createDatabaseConnection();
        $this->runMigration($db);

        [, , $itemId, $fileId] = $this->seedEpisodeWithFile($db, $titlePath, $file, null, null);
        $db->exec("UPDATE media_files SET deleted_at = '{$this->now}', deleted_reason = 'missing' WHERE id = {$fileId}");

        self::assertSame(1, $this->countRows($db, 'media_files', 'id', $fileId), 'Row exists but is soft-deleted.');

        $purger = $this->createPurger($db, [$fileId]);
        $result = $purger->purgeByPath($path);

        self::assertTrue($result->isSuccess());
        /** @var array{files_deleted:int} $counts */
        $counts = $result->getValue();
        self::assertSame(1, $counts['files_deleted'], 'Soft-deleted row under scope must also be purged.');
        self::assertSame(0, $this->countRows($db, 'media_files', 'id', $fileId));
        self::assertSame(0, $this->countRows($db, 'media_items', 'id', $itemId));
    }


    // Library scope: isolation between libraries


    /** Removing a work folder purges its rows through the same routine, scoped by its path. */
    public function testPurgeByLibraryReachesAWorkFoldersFiles(): void
    {
        $db = $this->createDatabaseConnection();
        $this->runMigration($db);

        $libraryId = $this->seedLibrary($db, 'Library A');
        $workFolderId = $this->seedLibrary($db, 'Downloads');
        $db->exec("UPDATE libraries SET kind = 'work_folder' WHERE id = {$workFolderId}");
        $this->seedLibraryPath($db, $libraryId, $this->tempDir . '/a');
        $this->seedLibraryPath($db, $workFolderId, $this->tempDir . '/downloads');

        $titlePathA = $this->tempDir . '/a/TitleA';
        $titlePathW = $this->tempDir . '/downloads/TitleW';
        mkdir($titlePathA, 0777, true);
        mkdir($titlePathW, 0777, true);

        [, , $itemAId, $fileAId] = $this->seedEpisodeWithFile($db, $titlePathA, $titlePathA . '/Movie.mkv', null, null, null, $libraryId);
        [, , $itemWId, $fileWId] = $this->seedEpisodeWithFile($db, $titlePathW, $titlePathW . '/Movie.mkv', null, null, null, null);

        $result = $this->createPurger($db, [$fileWId])->purgeByLibrary($workFolderId);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(0, $this->countRows($db, 'media_files', 'id', $fileWId), 'The work folder file is purged.');
        self::assertSame(0, $this->countRows($db, 'media_items', 'id', $itemWId));
        self::assertSame(1, $this->countRows($db, 'media_files', 'id', $fileAId), 'The library file is untouched.');
        self::assertSame(1, $this->countRows($db, 'media_items', 'id', $itemAId));
    }

    public function testPurgeByLibraryClearsOnlyThatLibrarysFiles(): void
    {
        $db = $this->createDatabaseConnection();
        $this->runMigration($db);

        $libAId = $this->seedLibrary($db, 'Library A');
        $libBId = $this->seedLibrary($db, 'Library B');
        $this->seedLibraryPath($db, $libAId, $this->tempDir . '/a');
        $this->seedLibraryPath($db, $libBId, $this->tempDir . '/b');

        $titlePathA = $this->tempDir . '/TitleA';
        $titlePathB = $this->tempDir . '/TitleB';
        mkdir($titlePathA, 0777, true);
        mkdir($titlePathB, 0777, true);

        [, , $itemAId, $fileAId] = $this->seedEpisodeWithFile($db, $titlePathA, $this->tempDir . '/a/Movie.mkv', null, null, null, $libAId);
        [, , $itemBId, $fileBId] = $this->seedEpisodeWithFile($db, $titlePathB, $this->tempDir . '/b/Movie.mkv', null, null, null, $libBId);

        $purger = $this->createPurger($db, [$fileAId]);
        $result = $purger->purgeByLibrary($libAId);

        self::assertTrue($result->isSuccess());
        /** @var array{files_deleted:int} $counts */
        $counts = $result->getValue();
        self::assertSame(1, $counts['files_deleted']);

        self::assertSame(0, $this->countRows($db, 'media_files', 'id', $fileAId), 'Library A file purged.');
        self::assertSame(0, $this->countRows($db, 'media_items', 'id', $itemAId));
        self::assertSame(1, $this->countRows($db, 'media_files', 'id', $fileBId), 'Library B file untouched.');
        self::assertSame(1, $this->countRows($db, 'media_items', 'id', $itemBId));
    }

    public function testPurgeByLibraryForgetsTheFirstScanOfEveryPathOfThatLibraryOnly(): void
    {
        $db = $this->createDatabaseConnection();
        $this->runMigration($db);

        $libAId = $this->seedLibrary($db, 'Library A');
        $libBId = $this->seedLibrary($db, 'Library B');
        $pathA = $this->seedLibraryPath($db, $libAId, $this->tempDir . '/a');
        $secondPathA = $this->seedLibraryPath($db, $libAId, $this->tempDir . '/a2');
        $pathB = $this->seedLibraryPath($db, $libBId, $this->tempDir . '/b');
        $this->stamp($db, $pathA, $secondPathA, $pathB);
        $titlePathA = $this->tempDir . '/TitleA';
        mkdir($titlePathA, 0777, true);
        [, , , $fileAId] = $this->seedEpisodeWithFile($db, $titlePathA, $this->tempDir . '/a/Movie.mkv', null, null, null, $libAId);

        $result = $this->createPurger($db, [$fileAId])->purgeByLibrary($libAId);

        self::assertTrue($result->isSuccess());
        self::assertNull($this->firstScannedAt($db, $pathA), 'The scan after the purge reads every file anew, so it is a first scan.');
        self::assertNull($this->firstScannedAt($db, $secondPathA), 'A path that held no file is part of the purged library too.');
        self::assertSame('2026-08-13 00:00:00', $this->firstScannedAt($db, $pathB), 'Another library keeps its stamp.');
    }

    public function testPurgeByLibraryWithNothingToPurgeStillForgetsTheFirstScan(): void
    {
        $db = $this->createDatabaseConnection();
        $this->runMigration($db);

        $libraryId = $this->seedLibrary($db, 'Library A');
        $pathId = $this->seedLibraryPath($db, $libraryId, $this->tempDir . '/a');
        $this->stamp($db, $pathId);

        $result = $this->createPurger($db, [])->purgeByLibrary($libraryId);

        self::assertTrue($result->isSuccess());
        self::assertNull($this->firstScannedAt($db, $pathId), 'A rerun after an earlier purge still leaves the library before its first scan.');
    }

    public function testPurgeByPathForgetsTheFirstScanOfEveryPathItOverlapsOnly(): void
    {
        $db = $this->createDatabaseConnection();
        $this->runMigration($db);

        $libraryId = $this->seedLibrary($db, 'Library A');
        $otherId = $this->seedLibrary($db, 'Library B');
        $root = $this->seedLibraryPath($db, $libraryId, $this->tempDir . '/media');
        $sibling = $this->seedLibraryPath($db, $otherId, $this->tempDir . '/media-extra');
        $this->stamp($db, $root, $sibling);
        $titlePath = $this->tempDir . '/media/Show';
        mkdir($titlePath, 0777, true);
        [, , , $fileId] = $this->seedEpisodeWithFile($db, $titlePath, $titlePath . '/S01E01.mkv', 1, 1, null, $libraryId);

        $result = $this->createPurger($db, [$fileId])->purgeByPath($titlePath);

        self::assertTrue($result->isSuccess());
        self::assertNull($this->firstScannedAt($db, $root), 'The library path above the purged folder holds files no scan has read since.');
        self::assertSame('2026-08-13 00:00:00', $this->firstScannedAt($db, $sibling), 'A path that only shares a name prefix keeps its stamp.');
    }

    /**
     * Reproduces the real-world bug: media_files.library_id is only ever
     * (re)computed for LIVE rows (recomputeMediaFileLibraryAffinity filters
     * deleted_at IS NULL), so a soft-deleted row sitting under an active
     * library's path can carry a stale or NULL library_id. Scoping
     * purgeByLibrary() by that column would silently skip it forever. No
     * amount of re-running "Purge Scanned Data" for that library would ever
     * reach it. collectFileIdsForLibrary() must resolve by path affinity,
     * not by the column, so this soft-deleted row IS reached while a
     * soft-deleted row under a DIFFERENT library's path is left alone.
     */
    public function testPurgeByLibraryReachesSoftDeletedRowsWithStaleLibraryId(): void
    {
        $db = $this->createDatabaseConnection();
        $this->runMigration($db);

        $libAId = $this->seedLibrary($db, 'Library A');
        $libBId = $this->seedLibrary($db, 'Library B');
        $this->seedLibraryPath($db, $libAId, $this->tempDir . '/a');
        $this->seedLibraryPath($db, $libBId, $this->tempDir . '/b');

        $titlePathA = $this->tempDir . '/TitleA';
        $titlePathB = $this->tempDir . '/TitleB';
        mkdir($titlePathA, 0777, true);
        mkdir($titlePathB, 0777, true);

        // Soft-deleted row under library A's path, but with library_id
        // already NULL (never repopulated, since only live rows get it).
        // The exact leftover shape found in the real database.
        [, , $itemAId, $fileAId] = $this->seedEpisodeWithFile($db, $titlePathA, $this->tempDir . '/a/Movie.mkv', null, null, null, null);
        $db->exec("UPDATE media_files SET deleted_at = '{$this->now}', deleted_reason = 'missing' WHERE id = {$fileAId}");

        // Soft-deleted row under library B's path, also library_id NULL.
        // Must NOT be touched by purging library A.
        [, , $itemBId, $fileBId] = $this->seedEpisodeWithFile($db, $titlePathB, $this->tempDir . '/b/Movie.mkv', null, null, null, null);
        $db->exec("UPDATE media_files SET deleted_at = '{$this->now}', deleted_reason = 'missing' WHERE id = {$fileBId}");

        $purger = $this->createPurger($db, [$fileAId]);
        $result = $purger->purgeByLibrary($libAId);

        self::assertTrue($result->isSuccess());
        /** @var array{files_deleted:int} $counts */
        $counts = $result->getValue();
        self::assertSame(1, $counts['files_deleted']);

        self::assertSame(0, $this->countRows($db, 'media_files', 'id', $fileAId), 'Soft-deleted row under library A must be purged despite stale/NULL library_id.');
        self::assertSame(0, $this->countRows($db, 'media_items', 'id', $itemAId));
        self::assertSame(1, $this->countRows($db, 'media_files', 'id', $fileBId), 'Soft-deleted row under library B must survive a library-A purge.');
        self::assertSame(1, $this->countRows($db, 'media_items', 'id', $itemBId));
    }


    // Orphaned files: leftovers a per-library purge can never reach


    /**
     * Reproduces the reported bug: purging every currently-visible library
     * leaves rows behind whose file_path doesn't match any active library
     * path. Either because the owning library was itself soft-deleted
     * (retired) or because library_id was never populated for a stale
     * pre-existing soft-deleted row. Neither purgeByLibrary() nor
     * purgeByPath() can ever reach these, since both scope by a currently
     * active library/path. purgeOrphanedFiles() is the only path scoped to
     * "not under any active library path" instead.
     */
    public function testPurgeOrphanedFilesRemovesFilesOutsideAnyActiveLibraryPath(): void
    {
        $db = $this->createDatabaseConnection();
        $this->runMigration($db);

        $activeLibId = $this->seedLibrary($db, 'Active Library');
        $this->seedLibraryPath($db, $activeLibId, $this->tempDir . '/active');

        $retiredLibId = $this->seedLibrary($db, 'Retired Library');
        $db->exec("UPDATE libraries SET deleted_at = CURRENT_TIMESTAMP WHERE id = {$retiredLibId}");

        $titlePathActive = $this->tempDir . '/TitleActive';
        $titlePathRetired = $this->tempDir . '/TitleRetired';
        $titlePathStale = $this->tempDir . '/TitleStale';
        mkdir($titlePathActive, 0777, true);
        mkdir($titlePathRetired, 0777, true);
        mkdir($titlePathStale, 0777, true);

        // Live file under the still-active library path. Must survive.
        [, , $activeItemId, $activeFileId] = $this->seedEpisodeWithFile(
            $db,
            $titlePathActive,
            $this->tempDir . '/active/Movie.mkv',
            null,
            null,
            null,
            $activeLibId,
        );

        // File whose library_id points at a now-retired (soft-deleted) library
        //. Its path is no longer reachable via any currently-active library.
        [, , $retiredItemId, $retiredFileId] = $this->seedEpisodeWithFile(
            $db,
            $titlePathRetired,
            $this->tempDir . '/retired/Show.mkv',
            null,
            null,
            null,
            $retiredLibId,
        );
        $db->exec("UPDATE media_files SET deleted_at = '{$this->now}', deleted_reason = 'missing' WHERE id = {$retiredFileId}");

        // Pre-existing stale soft-deleted row with no library_id at all,
        // under a path that was never configured. The exact leftover shape
        // found in the real database after purging every visible library.
        [, , $staleItemId, $staleFileId] = $this->seedEpisodeWithFile(
            $db,
            $titlePathStale,
            $this->tempDir . '/never-configured/File.mkv',
            null,
            null,
            null,
            null,
        );
        $db->exec("UPDATE media_files SET deleted_at = '{$this->now}', deleted_reason = 'missing' WHERE id = {$staleFileId}");

        $purger = $this->createPurger($db, [$retiredFileId, $staleFileId]);
        $result = $purger->purgeOrphanedFiles();

        self::assertTrue($result->isSuccess(), 'Orphan purge should succeed.');
        /** @var array{files_deleted:int} $counts */
        $counts = $result->getValue();
        self::assertSame(2, $counts['files_deleted']);

        self::assertSame(1, $this->countRows($db, 'media_files', 'id', $activeFileId), 'Active library file must survive.');
        self::assertSame(1, $this->countRows($db, 'media_items', 'id', $activeItemId));

        // Orphaned files are hard-deleted, but their identity rows are durable:
        // a file leaving every configured library does not forget its title/episode.
        self::assertSame(0, $this->countRows($db, 'media_files', 'id', $retiredFileId), 'Retired-library file must be purged.');
        self::assertSame(1, $this->countRows($db, 'media_items', 'id', $retiredItemId), 'Identity must survive orphaned-file purge.');

        self::assertSame(0, $this->countRows($db, 'media_files', 'id', $staleFileId), 'Stale unconfigured-path file must be purged.');
        self::assertSame(1, $this->countRows($db, 'media_items', 'id', $staleItemId), 'Identity must survive orphaned-file purge.');
    }

    /**
     * The remaining member of the family 2354dede and 3fa8e998 closed.
     *
     * "Orphaned" is a subtraction, so an empty `library_paths` makes every row in the
     * table orphaned by the same arithmetic that makes a genuine leftover orphaned. The
     * user who has that table is the one whose config.json just failed to name this
     * database, and the confirmation they are shown is a checkbox that reads identically
     * either way. So the purge does not offer it: nothing is collected, nothing is
     * deleted, and the result carries the reason.
     */
    public function testPurgeOrphanedFilesRefusesWhenNoLibraryPathIsConfigured(): void
    {
        $db = $this->createDatabaseConnection();
        $this->runMigration($db);

        $titlePath = $this->tempDir . '/TitleOrphan';
        mkdir($titlePath, 0777, true);
        [, , $itemId, $fileId] = $this->seedEpisodeWithFile(
            $db,
            $titlePath,
            $this->tempDir . '/never-configured/File.mkv',
            null,
            null,
            null,
            null,
        );

        $purger = $this->createPurger($db, []);
        $result = $purger->purgeOrphanedFiles();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        /** @var array{files_deleted:int} $counts */
        $counts = $result->getValue();
        self::assertSame(0, $counts['files_deleted']);
        self::assertSame(MediaFileRemovalRepository::NO_ORPHAN_SCOPE, $result->getMessage());
        self::assertSame(1, $this->countRows($db, 'media_files', 'id', $fileId), 'The row must survive.');
        self::assertSame(1, $this->countRows($db, 'media_items', 'id', $itemId));
    }


    // The misfiled title: an empty title_path, removed with its identity


    /**
     * A title with an empty `title_path` is where files registered outside every library
     * landed. The orphan purge removes it with its identity and every file on it, the file
     * a library now claims included, while an ordinary orphan keeps its identity and a
     * library file on a real title is untouched.
     */
    public function testPurgeOrphanedFilesRemovesTheMisfiledTitleWithItsIdentityAndEveryFile(): void
    {
        $db = $this->createDatabaseConnection();
        $this->runMigration($db);

        $libraryId = $this->seedLibrary($db, 'Active Library');
        $this->seedLibraryPath($db, $libraryId, $this->tempDir . '/active');

        [$misfiledTitleId, $entryId, $outsideItemId, $outsideFileId] = $this->seedEpisodeWithFile(
            $db,
            '',
            $this->tempDir . '/lectures/Course/S01E01.mkv',
            1,
            1,
        );
        self::assertNotNull($entryId);
        $volumeId = (int) $db->querySingle("SELECT media_volume_id FROM media_entries WHERE id = {$entryId}");
        [, , $libraryItemId, $libraryFileId] = $this->seedEpisodeWithFile(
            $db,
            '',
            $this->tempDir . '/active/Show/Show.mkv',
            null,
            null,
            $misfiledTitleId,
            $libraryId,
        );
        $personId = $this->seedPerson($db, 'Lecturer');
        $db->exec(
            "INSERT INTO media_title_people (media_title_id, person_id, role_kind, created_at, updated_at)
             VALUES ({$misfiledTitleId}, {$personId}, 'actor', '{$this->now}', '{$this->now}')",
        );
        $db->exec(
            "INSERT INTO tags (id, tag_key, label, label_normalized, created_at, updated_at)
             VALUES (1, 'misfiled', 'Misfiled', 'misfiled', '{$this->now}', '{$this->now}')",
        );
        $db->exec(
            "INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at)
             VALUES ({$misfiledTitleId}, 1, 'person', '', '{$this->now}')",
        );

        [$orphanTitleId, , $orphanItemId, $orphanFileId] = $this->seedEpisodeWithFile(
            $db,
            $this->tempDir . '/old/Title',
            $this->tempDir . '/old/Title/Title.mkv',
        );
        [$keptTitleId, , $keptItemId, $keptFileId] = $this->seedEpisodeWithFile(
            $db,
            $this->tempDir . '/active/Kept',
            $this->tempDir . '/active/Kept/Kept.mkv',
            null,
            null,
            null,
            $libraryId,
        );

        $seeded = [
            ['media_title_people', 'media_title_id', $misfiledTitleId],
            ['media_title_tags', 'media_title_id', $misfiledTitleId],
            ['media_entries', 'id', $entryId],
            ['media_volumes', 'id', $volumeId],
        ];
        foreach ($seeded as [$table, $column, $id]) {
            self::assertSame(1, $this->countRows($db, $table, $column, $id), 'Fixture row missing from ' . $table . '.');
        }

        $result = $this->createPurger($db, [$outsideFileId, $libraryFileId, $orphanFileId])->purgeOrphanedFiles();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        /** @var array{files_deleted:int, titles_deleted:int} $counts */
        $counts = $result->getValue();
        self::assertSame(3, $counts['files_deleted']);
        self::assertSame(1, $counts['titles_deleted']);

        self::assertSame(0, $this->countRows($db, 'media_titles', 'id', $misfiledTitleId), 'The misfiled title must go.');
        self::assertSame(0, $this->countRows($db, 'media_files', 'id', $outsideFileId));
        self::assertSame(0, $this->countRows($db, 'media_files', 'id', $libraryFileId), 'A library file on the misfiled title goes too.');
        self::assertSame(0, $this->countRows($db, 'media_items', 'id', $outsideItemId));
        self::assertSame(0, $this->countRows($db, 'media_items', 'id', $libraryItemId));
        foreach ($seeded as [$table, $column, $id]) {
            self::assertSame(0, $this->countRows($db, $table, $column, $id), $table . ' still holds rows of the misfiled title.');
        }

        self::assertSame(0, $this->countRows($db, 'media_files', 'id', $orphanFileId), 'The ordinary orphan is purged.');
        self::assertSame(1, $this->countRows($db, 'media_items', 'id', $orphanItemId), 'An ordinary orphan keeps its identity.');
        self::assertSame(1, $this->countRows($db, 'media_titles', 'id', $orphanTitleId));

        self::assertSame(1, $this->countRows($db, 'media_files', 'id', $keptFileId), 'A library file on its own title is untouched.');
        self::assertSame(1, $this->countRows($db, 'media_items', 'id', $keptItemId));
        self::assertSame(1, $this->countRows($db, 'media_titles', 'id', $keptTitleId));

        self::assertEmpty($this->foreignKeyViolations($db), 'The purge left the database with dangling foreign keys.');
    }

    /** The refusal holds for the misfiled title too, because an empty library_paths is a config mishap. */
    public function testPurgeOrphanedFilesLeavesTheMisfiledTitleWhenNoLibraryPathIsConfigured(): void
    {
        $db = $this->createDatabaseConnection();
        $this->runMigration($db);

        [$titleId, , , $fileId] = $this->seedEpisodeWithFile($db, '', $this->tempDir . '/lectures/A.mkv');

        $result = $this->createPurger($db, [])->purgeOrphanedFiles();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(MediaFileRemovalRepository::NO_ORPHAN_SCOPE, $result->getMessage());
        self::assertSame(1, $this->countRows($db, 'media_titles', 'id', $titleId));
        self::assertSame(1, $this->countRows($db, 'media_files', 'id', $fileId));
    }


    // The preview the confirmation dialog is built from


    public function testPreviewStatesHowMuchOfTheLibraryTheOrphanPurgeWouldRemove(): void
    {
        $db = $this->createDatabaseConnection();
        $this->runMigration($db);

        $libraryId = $this->seedLibrary($db, 'Active Library');
        $this->seedLibraryPath($db, $libraryId, $this->tempDir . '/active');

        $keptPath = $this->tempDir . '/TitleKept';
        $orphanPath = $this->tempDir . '/TitleOrphan';
        mkdir($keptPath, 0777, true);
        mkdir($orphanPath, 0777, true);
        $this->seedEpisodeWithFile($db, $keptPath, $this->tempDir . '/active/Kept.mkv', null, null, null, $libraryId);
        $this->seedEpisodeWithFile($db, $orphanPath, $this->tempDir . '/gone/Orphan.mkv', null, null, null, null);

        $preview = $this->createPurger($db, [], false, 0, 25)->previewOrphanedFiles();

        self::assertTrue($preview->isSuccess(), $preview->getMessage());
        self::assertSame(
            [
                'orphaned'               => 1,
                'misfiled_titles'        => 0,
                'misfiled_library_files' => 0,
                'misfiled_deleted_files' => 0,
                'live_total'             => 2,
                'percent'                => 50.0,
                'threshold_percent'      => 25,
                'mass'                   => true,
                'refusal'                => '',
            ],
            $preview->getValue(),
        );
    }

    /**
     * The rows on a misfiled title that a library claims are not orphans, and the preview
     * counts them apart, while the share covers everything the purge removes.
     */
    public function testPreviewCountsTheMisfiledTitleAndItsLibraryFilesApart(): void
    {
        $db = $this->createDatabaseConnection();
        $this->runMigration($db);

        $libraryId = $this->seedLibrary($db, 'Active Library');
        $this->seedLibraryPath($db, $libraryId, $this->tempDir . '/active');
        [$misfiledTitleId] = $this->seedEpisodeWithFile($db, '', $this->tempDir . '/lectures/A.mkv');
        $this->seedEpisodeWithFile($db, '', $this->tempDir . '/active/Show/Show.mkv', null, null, $misfiledTitleId);
        [, , , $deletedId] = $this->seedEpisodeWithFile($db, '', $this->tempDir . '/active/Show/Old.mkv', null, null, $misfiledTitleId);
        $db->exec("UPDATE media_files SET deleted_at = '{$this->now}', deleted_reason = 'missing' WHERE id = {$deletedId}");
        $this->seedEpisodeWithFile($db, $this->tempDir . '/active/Kept', $this->tempDir . '/active/Kept/Kept.mkv', null, null, null, $libraryId);

        $preview = $this->createPurger($db, [], false, 0, 90)->previewOrphanedFiles();

        self::assertTrue($preview->isSuccess(), $preview->getMessage());
        /** @var array<string, mixed> $value */
        $value = $preview->getValue();
        self::assertSame(1, $value['orphaned']);
        self::assertSame(1, $value['misfiled_titles']);
        self::assertSame(1, $value['misfiled_library_files']);
        self::assertSame(1, $value['misfiled_deleted_files']);
        self::assertSame(3, $value['live_total']);
        self::assertSame(100.0, $value['percent']);
    }

    /** The same refusal the run reports, in time for the dialog to show it instead. */
    public function testPreviewRefusesWhenNoLibraryPathIsConfigured(): void
    {
        $db = $this->createDatabaseConnection();
        $this->runMigration($db);

        $titlePath = $this->tempDir . '/TitleOrphan';
        mkdir($titlePath, 0777, true);
        $this->seedEpisodeWithFile($db, $titlePath, $this->tempDir . '/gone/Orphan.mkv', null, null, null, null);

        $preview = $this->createPurger($db, [], false, 0)->previewOrphanedFiles();

        self::assertTrue($preview->isSuccess(), $preview->getMessage());
        /** @var array{orphaned:int, refusal:string} $value */
        $value = $preview->getValue();
        self::assertSame(0, $value['orphaned']);
        self::assertSame(MediaFileRemovalRepository::NO_ORPHAN_SCOPE, $value['refusal']);
    }


    // Empty scope: success no-op

    public function testTheMovePreviewLeavesMissingAndMovedIdentityUntouched(): void
    {
        $db = $this->createDatabaseConnection();
        $this->runMigration($db);
        [, , , $moved] = $this->seedEpisodeWithFile($db, $this->tempDir . '/Moved', $this->tempDir . '/Moved/S01E01.mkv', 1, 1);
        [, , , $missing] = $this->seedEpisodeWithFile($db, $this->tempDir . '/Missing', $this->tempDir . '/Missing/S01E01.mkv', 1, 1);
        $db->exec("UPDATE media_files SET deleted_at = '{$this->now}', deleted_reason = 'moved' WHERE id = {$moved}");
        $db->exec("UPDATE media_files SET deleted_at = '{$this->now}', deleted_reason = 'missing' WHERE id = {$missing}");
        $tables = ['media_files', 'media_items', 'media_entry_items', 'media_entries', 'media_volumes', 'media_titles'];
        $before = $this->purgeSnapshot($db, $tables);

        $result = $this->createPurger($db, [], guardPercent: 40)->previewTitlesEmptiedByMoves();

        self::assertSame(
            [true, ['titles' => 1, 'files' => 1, 'held' => [], 'live_total' => 2, 'percent' => 50.0,
                'threshold_percent' => 40, 'mass' => true, 'refusal' => ''], $before],
            [$result->isSuccess(), $result->getValue(), $this->purgeSnapshot($db, $tables)],
        );
    }

    /** The preview of a title that holds no file row offers it and changes nothing. */
    public function testThePreviewOfAFilelessTitleOffersItAndChangesNothing(): void
    {
        $db = $this->createDatabaseConnection();
        $this->runMigration($db);
        [, , , $file] = $this->seedEpisodeWithFile($db, $this->tempDir . '/Absent', $this->tempDir . '/Absent/S01E01.mkv', 1, 1);
        $db->exec('DELETE FROM media_files WHERE id = ' . $file);
        $tables = ['media_items', 'media_entry_items', 'media_entries', 'media_volumes', 'media_titles'];
        $before = $this->purgeSnapshot($db, $tables);

        $result = $this->createPurger($db, [])->previewTitlesEmptiedByMoves();

        self::assertSame(
            [true, ['titles' => 1, 'files' => 0, 'held' => [], 'live_total' => 1, 'percent' => 100.0,
                'threshold_percent' => 50, 'mass' => true, 'refusal' => ''], $before],
            [$result->isSuccess(), $result->getValue(), $this->purgeSnapshot($db, $tables)],
        );
    }

    /** A library where every title holds a file has nothing to remove, and the preview says so. */
    public function testAPreviewWithNothingEmptyExplainsTheRefusal(): void
    {
        $db = $this->createDatabaseConnection();
        $this->runMigration($db);
        $this->seedEpisodeWithFile($db, $this->tempDir . '/Present', $this->tempDir . '/Present/S01E01.mkv', 1, 1);

        $result = $this->createPurger($db, [])->previewTitlesEmptiedByMoves();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([0, 'There is no empty title to remove.'], [$result->getValue()['titles'], $result->getValue()['refusal']]);
    }

    public function testAnOrdinaryOrphanPurgePreservesEveryLayerOfEpisodeIdentity(): void
    {
        $db = $this->createDatabaseConnection();
        $this->runMigration($db);
        $library = $this->seedLibrary($db, 'Active');
        $this->seedLibraryPath($db, $library, $this->tempDir . '/active');
        [, , , $orphan] = $this->seedEpisodeWithFile($db, $this->tempDir . '/Old/Show', $this->tempDir . '/Old/Show/S01E01.mkv', 1, 1);
        $this->seedEpisodeWithFile($db, $this->tempDir . '/active/Show', $this->tempDir . '/active/Show/S01E02.mkv', 1, 2);
        $tables = ['media_items', 'media_entry_items', 'media_entries', 'media_volumes', 'media_titles'];
        $before = $this->purgeSnapshot($db, $tables);

        $result = $this->createPurger($db, [$orphan])->purgeOrphanedFiles();

        self::assertSame([true, 1, [0, 0, 0, 0], $before], [$result->isSuccess(),
            $result->getValue()['files_deleted'], array_values(array_intersect_key(
                $result->getValue(),
                array_flip(['items_deleted', 'entries_deleted', 'volumes_deleted', 'titles_deleted']),
            )),
            $this->purgeSnapshot($db, $tables)]);
    }


    public function testPurgeEmptyScopeIsNoOpSuccess(): void
    {
        $db = $this->createDatabaseConnection();
        $this->runMigration($db);

        $purger = $this->createPurger($db, []);
        $result = $purger->purgeByPath($this->tempDir . '/nothing-here');

        self::assertTrue($result->isSuccess());
        /** @var array{files_deleted:int, mediainfo:int, mediamanager:int, events:int, last_run:int, job_files:int, items_deleted:int, entries_deleted:int, volumes_deleted:int, titles_deleted:int} $counts */
        $counts = $result->getValue();
        foreach ($counts as $count) {
            self::assertSame(0, $count);
        }
    }


    public function testAConfirmedScopeKeepsUnrelatedLiveAndFilelessIdentity(): void
    {
        $db = $this->createDatabaseConnection();
        $this->runMigration($db);
        $scope = $this->tempDir . '/confirmed';
        [$title, $entry, $item, $file] = $this->seedEpisodeWithFile($db, $scope . '/Show', $scope . '/Show/S01E01.mkv', 1, 1);
        $this->seedEpisodeWithFile($db, $this->tempDir . '/kept/Show', $this->tempDir . '/kept/Show/S01E02.mkv', 1, 2);
        [, , , $absentFile] = $this->seedEpisodeWithFile($db, $this->tempDir . '/absent/Show', $this->tempDir . '/absent/Show/S01E03.mkv', 1, 3);
        $db->exec('DELETE FROM media_files WHERE id = ' . $absentFile);
        $volume = (int) $db->querySingle('SELECT id FROM media_volumes WHERE media_title_id = ' . $title);
        $ids = ['media_files' => $file, 'media_items' => $item, 'media_entries' => $entry,
            'media_volumes' => $volume, 'media_titles' => $title];
        $expected = $this->purgeSnapshot($db, array_keys($ids));
        foreach ($ids as $table => $id) {
            $expected[$table] = array_values(array_filter($expected[$table], static fn(array $row): bool => $row['id'] !== $id));
        }

        $result = $this->createPurger($db, [$file])->purgeByPath($scope);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame($expected, $this->purgeSnapshot($db, array_keys($ids)));
    }

    /**
     * A purge deletes the files a batch at a time and then the titles a batch at a time, each
     * batch in a transaction of its own. A failed identity delete rolls back its batch of titles
     * whole, so every title keeps its volumes, entries, items, and links, and a second purge of
     * the same scope finishes it.
     */
    #[DataProvider('identityDeleteFailures')]
    public function testAnIdentityDeleteFailureRollsBackItsBatchAndARerunFinishes(string $table): void
    {
        $db = $this->createDatabaseConnection();
        $this->runMigration($db);
        $scope = $this->tempDir . '/purged';
        [$titleId, , , $fileId] = $this->seedEpisodeWithFile($db, $scope . '/Show', $scope . '/Show/S01E01.mkv', 1, 1);
        $this->seedEpisodeWithFile($db, $this->tempDir . '/kept/Show', $this->tempDir . '/kept/Show/S01E02.mkv', 1, 2);
        $this->seedMediaInfoGeneral($db, $fileId);
        $this->seedServarrFile($db, $fileId, 100);
        $this->seedMediaFileEvent($db, $fileId);
        $identity = ['media_entry_items', 'media_items', 'media_entries', 'media_volumes', 'media_titles'];
        $before = $this->purgeSnapshot($db, $identity);
        $filesAtFailure = [];
        $db->createFunction('observe_purge_failure', static function () use ($db, $fileId, &$filesAtFailure): int {
            $filesAtFailure[] = (int) $db->querySingle('SELECT COUNT(*) FROM media_files WHERE id = ' . $fileId);
            return 0;
        }, 0);
        $db->exec("CREATE TEMP TRIGGER refuse_identity_delete BEFORE DELETE ON {$table}
                   BEGIN SELECT observe_purge_failure(); SELECT RAISE(ABORT, 'identity delete refused'); END");

        $result = $this->createPurger($db, [$fileId])->purgeByPath($scope);

        self::assertSame([true, [0]], [$result->isFailure(), $filesAtFailure], 'The files went in their own batch before the titles.');
        self::assertStringContainsString('identity delete refused', $result->getMessage());
        self::assertSame($before, $this->purgeSnapshot($db, $identity), 'The failed batch left a title without part of its identity.');
        foreach (['media_files' => 'id', 'mediainfo_general_tracks' => 'media_file_id', 'mediamanager_files' => 'media_file_id', 'media_file_events' => 'media_file_id'] as $fileTable => $column) {
            self::assertSame(0, $this->countRows($db, $fileTable, $column, $fileId), $fileTable . ' kept a row of a file its batch deleted.');
        }
        self::assertEmpty($this->foreignKeyViolations($db));

        $db->exec('DROP TRIGGER temp.refuse_identity_delete');
        $rerun = $this->createPurger($db, [])->purgeByPath($scope);

        self::assertTrue($rerun->isSuccess(), $rerun->getMessage());
        self::assertSame(0, $this->countRows($db, 'media_titles', 'id', $titleId), 'A second purge did not finish the scope.');
        self::assertSame(1, (int) $db->querySingle('SELECT COUNT(*) FROM media_titles'), 'The title outside the scope went.');
    }

    /**
     * A purge stopped between two batches of titles leaves each title whole or gone: none keeps
     * an item without its links, an entry without its volume, or a volume without its title.
     */
    public function testAPurgeStoppedBetweenTitleBatchesLeavesEachTitleWholeOrGone(): void
    {
        $db = $this->createDatabaseConnection();
        $this->runMigration($db);
        $scope = $this->tempDir . '/purged';
        $titleIds = [];
        $fileIds = [];
        foreach (['Alpha', 'Beta', 'Gamma'] as $name) {
            [$titleId, , , $first] = $this->seedEpisodeWithFile($db, $scope . '/' . $name, $scope . '/' . $name . '/S01E01.mkv', 1, 1);
            [, , , $second] = $this->seedEpisodeWithFile($db, $scope . '/' . $name, $scope . '/' . $name . '/S01E02.mkv', 1, 2, $titleId);
            $titleIds[] = $titleId;
            array_push($fileIds, $first, $second);
        }
        $heard = [];

        $result = $this->createPurger($db, $fileIds, fileBatch: 2, titleBatch: 1, expectedCalls: 3)->purgeByPath(
            $scope,
            static function (string $step, int $done, int $total) use (&$heard): bool {
                $heard[] = $step . ' ' . $done . '/' . $total;

                return $step !== 'titles';
            },
        );

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['files 2/6', 'files 4/6', 'files 6/6', 'titles 1/3'], $heard);
        self::assertSame(0, (int) $db->querySingle('SELECT COUNT(*) FROM media_files'), 'Every file went before the titles.');
        self::assertSame(0, $this->countRows($db, 'media_titles', 'id', $titleIds[0]), 'The first batch of titles went.');
        foreach ([$titleIds[1], $titleIds[2]] as $kept) {
            self::assertSame(
                [1, 1, 2, 2, 2],
                [
                    $this->countRows($db, 'media_titles', 'id', $kept),
                    $this->countRows($db, 'media_volumes', 'media_title_id', $kept),
                    $this->countRows($db, 'media_entries', 'media_title_id', $kept),
                    $this->countRows($db, 'media_items', 'media_title_id', $kept),
                    $this->countRows($db, 'media_entry_items', 'media_title_id', $kept),
                ],
                'A title the stopped purge had not reached lost part of its identity.',
            );
        }
        self::assertEmpty($this->foreignKeyViolations($db));
    }

    /**
     * Each batch's count is written inside the batch's own transaction, so a worker that Cancel
     * Task stops right after a commit, before it says another word, leaves a line that counts that
     * batch, and a batch that rolls back leaves no count. The line a canceled purge keeps then
     * counts every batch it finished.
     */
    public function testEachBatchCountIsWrittenInsideTheBatchTransaction(): void
    {
        $db = $this->createDatabaseConnection();
        $this->runMigration($db);
        $scope = $this->tempDir . '/purged';
        $fileIds = [];
        foreach (['Alpha', 'Beta'] as $name) {
            [$titleId, , , $first] = $this->seedEpisodeWithFile($db, $scope . '/' . $name, $scope . '/' . $name . '/S01E01.mkv', 1, 1);
            [, , , $second] = $this->seedEpisodeWithFile($db, $scope . '/' . $name, $scope . '/' . $name . '/S01E02.mkv', 1, 2, $titleId);
            array_push($fileIds, $first, $second);
        }
        $written = [];

        $result = $this->createPurger($db, $fileIds, fileBatch: 3, titleBatch: 1, expectedCalls: 2)->purgeByPath(
            $scope,
            static fn(string $step, int $done, int $total): bool => true,
            static function (string $step, int $done, int $total) use ($db, &$written): void {
                $written[] = $step . ' ' . $done . '/' . $total . ($db->inTransaction() ? ' in its transaction' : ' after it');
            },
        );

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([
            'files 3/4 in its transaction',
            'files 4/4 in its transaction',
            'titles 1/2 in its transaction',
            'titles 2/2 in its transaction',
        ], $written);
    }

    /** @return array<string, array{string}> */
    public static function identityDeleteFailures(): array
    {
        return ['junction' => ['media_entry_items'], 'item' => ['media_items'], 'entry' => ['media_entries'],
            'volume' => ['media_volumes'], 'title' => ['media_titles']];
    }

    // Helpers

    /**
     * Reads every seeded row to compare a purge's committed or rolled-back state.
     * @param list<string> $tables
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function purgeSnapshot(SqliteConnection $db, array $tables): array
    {
        $snapshot = [];
        foreach ($tables as $table) {
            $rows = $db->query("SELECT * FROM {$table} ORDER BY rowid");
            if ($rows === false) {
                self::fail('Cannot read the purge fixture: ' . $db->lastErrorMsg());
            }
            $values = $rows->fetchAll(SQLITE3_ASSOC);
            if ($values === false) {
                self::fail('Cannot fetch the purge fixture: ' . $db->lastErrorMsg());
            }
            // A title's added date is not part of its identity: triggers work it out again
            // from the files the title keeps, so a purge of a file may move it.
            $snapshot[$table] = $table === 'media_titles'
                ? array_map(static fn(array $row): array => array_diff_key($row, ['added_at' => true]), $values)
                : $values;
            $rows->finalize();
        }
        return $snapshot;
    }

    /**
     * Seeds a media_title + optional media_group (+ member) + media_item + media_file.
     *
     * @return array{int, ?int, int, int}  [titleId, memberId|null, itemId, fileId]
     */
    private function seedEpisodeWithFile(
        SqliteConnection $db,
        string  $titlePath,
        string  $filePath,
        ?int    $season = null,
        ?int    $episodeNum = null,
        ?int    $reuseTitleId = null,
        ?int    $libraryId = null,
    ): array {
        if ($reuseTitleId !== null) {
            $titleId = $reuseTitleId;
        } else {
            $db->exec(
                "INSERT INTO media_titles (title, title_path, created_at, updated_at)
                 VALUES ('Test Title', '{$titlePath}', '{$this->now}', '{$this->now}')",
            );
            $titleId = (int) $db->lastInsertRowID();
        }

        $memberId = null;
        if ($season !== null && $episodeNum !== null) {
            // Find-or-create the season group (two episodes of one title share it).
            $db->exec(
                "INSERT OR IGNORE INTO media_volumes (media_title_id, number, created_at, updated_at)
                 VALUES ({$titleId}, {$season}, '{$this->now}', '{$this->now}')",
            );
            $groupResult = $db->query(
                "SELECT id FROM media_volumes WHERE media_title_id = {$titleId} AND number = {$season}",
            );
            self::assertNotFalse($groupResult);
            $groupRow = $groupResult->fetchArray(SQLITE3_ASSOC);
            self::assertIsArray($groupRow);
            $groupId = \App\Core\Utils\Cast::toInt($groupRow['id']);

            $db->exec(
                "INSERT INTO media_entries (media_volume_id, media_title_id, number, created_at, updated_at)
                 VALUES ({$groupId}, {$titleId}, {$episodeNum}, '{$this->now}', '{$this->now}')",
            );
            $memberId = (int) $db->lastInsertRowID();
        }

        // v23: media_items no longer carries media_entry_id; the item-to-entry link
        // lives in the media_entry_items junction (created below when episodic).
        $db->exec(
            "INSERT INTO media_items (media_title_id, created_at, updated_at)
             VALUES ({$titleId}, '{$this->now}', '{$this->now}')",
        );
        $itemId = (int) $db->lastInsertRowID();

        if ($memberId !== null) {
            $db->exec(
                "INSERT INTO media_entry_items
                    (media_entry_id, media_item_id, media_title_id, position, created_at)
                 VALUES ({$memberId}, {$itemId}, {$titleId}, 1, '{$this->now}')",
            );
        }

        $libIdSql = $libraryId === null ? 'NULL' : (string) $libraryId;
        $filename = basename($filePath);
        $ext = pathinfo($filename, PATHINFO_EXTENSION);
        $db->exec(
            "INSERT INTO media_files
                (media_item_id, library_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
             VALUES ({$itemId}, {$libIdSql}, '{$filePath}', '{$filename}', '{$ext}', 100000, 1748000000, '{$this->now}')",
        );
        $fileId = (int) $db->lastInsertRowID();

        return [$titleId, $memberId, $itemId, $fileId];
    }

    private function seedLibrary(SqliteConnection $db, string $name): int
    {
        $stmt = $db->prepare('INSERT INTO libraries (name) VALUES (:name)');
        self::assertNotFalse($stmt);
        $stmt->bindValue(':name', $name, SQLITE3_TEXT);
        $stmt->execute();

        return (int) $db->lastInsertRowID();
    }

    private function seedLibraryPath(SqliteConnection $db, int $libraryId, string $path): int
    {
        $stmt = $db->prepare('INSERT INTO library_paths (library_id, path) VALUES (:library_id, :path)');
        self::assertNotFalse($stmt);
        $stmt->bindValue(':library_id', $libraryId, SQLITE3_INTEGER);
        $stmt->bindValue(':path', $path, SQLITE3_TEXT);
        $stmt->execute();

        return (int) $db->lastInsertRowID();
    }

    private function stamp(SqliteConnection $db, int ...$pathIds): void
    {
        foreach ($pathIds as $pathId) {
            self::assertTrue($db->exec("UPDATE library_paths SET first_scanned_at = '2026-08-13 00:00:00' WHERE id = " . $pathId));
        }
    }

    private function firstScannedAt(SqliteConnection $db, int $pathId): ?string
    {
        $value = $db->querySingle('SELECT first_scanned_at FROM library_paths WHERE id = ' . $pathId);

        return is_string($value) ? $value : null;
    }

    private function seedMediaInfoGeneral(SqliteConnection $db, int $mediaFileId): void
    {
        $db->exec(
            "INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size, file_size, created_at, updated_at)
             VALUES ({$mediaFileId}, 1748000000, 100000, 100000, '{$this->now}', '{$this->now}')",
        );
    }

    private function seedServarrFile(SqliteConnection $db, int $mediaFileId, int $servarrFileId): void
    {
        $db->exec("INSERT OR IGNORE INTO connections (id, config_key, name, type) VALUES (1, 'sonarr-1', 'Sonarr', 'sonarr')");
        $db->exec(
            "INSERT INTO mediamanager_files (media_file_id, remote_file_id, created_at, updated_at, connection_id, service)
             VALUES ({$mediaFileId}, {$servarrFileId}, '{$this->now}', '{$this->now}', 1, 'sonarr')",
        );
    }

    private function seedMediaFileEvent(SqliteConnection $db, int $mediaFileId): void
    {
        $db->exec(
            "INSERT INTO media_file_events (media_file_id, kind, created_at)
             VALUES ({$mediaFileId}, 'success', '{$this->now}')",
        );
    }

    private function countRows(SqliteConnection $db, string $table, string $column, int $id): int
    {
        $row = $db->querySingle(
            "SELECT COUNT(*) FROM {$table} WHERE {$column} = {$id}",
        );
        return $row !== null ? (int) $row : 0;
    }

    private function seedConnection(SqliteConnection $db, string $key = 'plex-1'): int
    {
        $db->exec(
            "INSERT INTO connections (config_key, type, name, created_at, updated_at)
             VALUES ('{$key}', 'plex', '{$key}', '{$this->now}', '{$this->now}')",
        );

        return (int) $db->lastInsertRowID();
    }

    private function seedPerson(SqliteConnection $db, string $name): int
    {
        $db->exec("INSERT INTO people (name, created_at, updated_at) VALUES ('{$name}', '{$this->now}', '{$this->now}')");

        return (int) $db->lastInsertRowID();
    }

    /**
     * Rows `PRAGMA foreign_key_check` objects to. Empty means the purge left no
     * dangling references. Enforcement only catches violations a statement
     * creates; this catches ones seeded around it too.
     *
     * @return list<array<int, mixed>>
     */
    private function foreignKeyViolations(SqliteConnection $db): array
    {
        $violations = [];
        $rows = $db->query('PRAGMA foreign_key_check');
        if ($rows === false) {
            return [];
        }
        while (($row = $rows->fetchArray(SQLITE3_NUM)) !== false) {
            $violations[] = $row;
        }

        return $violations;
    }

    /**
     * Builds a LibraryDataPurger wired to real media file repositories +
     * MediaFileEventRepository (both operate on the main schema, which this
     * test's $db connection has), a RegenerableFileDataCleaner whose
     * purgeForDeletedRows performs real Tier-1 deletes so post-conditions can
     * be asserted, and a TaskFileHistoryPurge double that only records which file
     * ids it was asked to clean up (task.job_files / task_processed_files live
     * in an attached "task" schema this unit test does not set up).
     *
     * @param int[] $expectedFileIds ids the TaskFileHistoryPurge calls should receive
     * @param bool  $realTier1 Use the real RegenerableFileDataCleaner instead of the
     *              double, so its actual table list is exercised. The double is a
     *              re-implementation of that list and cannot notice a table missing
     *              from the real one.
     * @param ?int  $expectedCalls Overrides how many times the per-file collaborators
     *              should run. Only a removal of chosen titles with no file needs it. See below.
     * @param int   $guardPercent The `library.bulk_delete_guard_percent` the purge preview
     *              measures its share against.
     */
    private function createPurger(
        SqliteConnection $db,
        array   $expectedFileIds,
        bool    $realTier1 = false,
        ?int    $expectedCalls = null,
        int     $guardPercent = 50,
        int     $fileBatch = 2_000,
        int     $titleBatch = 200,
    ): LibraryDataPurger {
        $libraryDb = self::createStub(MainDatabase::class);
        $libraryDb->method('getDb')->willReturn($db);

        $logger = self::createStub(LoggerInterface::class);

        $runnerFactory = new SqliteRunnerFactory();
        $mediaIdentityRepository = new MediaIdentityRepository($libraryDb, $logger, $runnerFactory);
        $mediaIdentityPurgeRepository = new MediaIdentityPurgeRepository($libraryDb, $logger, $runnerFactory);
        $cache = self::createStub(VersionedCache::class);
        $cache->method('bump')->willReturn(Result::success());
        $mediaWriteTransaction = new MediaWriteTransaction($libraryDb, $logger, $runnerFactory);
        $mediaFileScopeRepository = new MediaFileScopeRepository($libraryDb, $logger, $runnerFactory);
        $mediaFileRemovalRepository = new MediaFileRemovalRepository($libraryDb, $logger, $runnerFactory);
        $mediaFileEventRepository = new MediaFileEventRepository($libraryDb, new SqliteRunnerFactory(), $logger);

        if ($realTier1) {
            $resultHandler = new ResultHandler($logger);
            $regenerableCleaner = new RegenerableFileDataCleaner(
                new MediaInfoRepository($libraryDb, $logger, $resultHandler, $runnerFactory, self::createStub(ScanExclusionPolicyFactory::class)),
                new MediaManagerSatelliteRepository($libraryDb, $logger, $runnerFactory, $cache, $mediaIdentityRepository, resultHandler: new \App\Core\Utils\ResultHandler($logger), ),
                new MediaServerFileRepository($libraryDb, $runnerFactory, $logger),
                $resultHandler,
                $logger,
            );
        } else {
            $regenerableCleaner = self::createStub(RegenerableFileDataCleaner::class);
            $regenerableCleaner->method('purgeForDeletedRows')
                ->willReturnCallback(function (array $ids) use ($db): Result {
                    $miCount = 0;
                    $svCount = 0;
                    $msCount = 0;
                    foreach ($ids as $id) {
                        $intId = Cast::toInt($id);
                        foreach (['mediainfo_general_tracks', 'mediainfo_video_tracks', 'mediainfo_audio_tracks', 'mediainfo_text_tracks'] as $table) {
                            $db->exec("DELETE FROM {$table} WHERE media_file_id = {$intId}");
                            $miCount += $db->changes();
                        }
                        $db->exec("DELETE FROM mediamanager_files WHERE media_file_id = {$intId}");
                        $svCount += $db->changes();
                        $db->exec("DELETE FROM mediaserver_files WHERE media_file_id = {$intId}");
                        $msCount += $db->changes();
                    }

                    return Result::successWithArray(['mediainfo' => $miCount, 'mediamanager' => $svCount, 'mediaserver' => $msCount]);
                });
        }

        // A scope purge calls the per-file collaborators once for each batch of
        // files, so a scope with no file left calls them never and the tests' few
        // files take one batch. A removal of chosen titles runs one transaction,
        // which passes an empty id list down when the titles hold no file, so
        // those tests pass $expectedCalls explicitly. Each expects() call needs
        // its own matcher instance. A shared one accumulates the invocation
        // count across both mocked methods instead of tracking each independently.
        $expectedCalls ??= $expectedFileIds === [] ? 0 : 1;
        $sortedExpected = $expectedFileIds;
        sort($sortedExpected);

        // Order-independent: collectFileIds*/collectOrphanedFileIds don't
        // guarantee row order, only set membership.
        // One batch takes every expected id. Several batches each take some of them.
        $matchesExpectedIds = self::callback(function (array $ids) use ($sortedExpected, $expectedCalls): bool {
            $sortedActual = array_map(Cast::toInt(...), $ids);
            sort($sortedActual);
            return $expectedCalls > 1
                ? $sortedActual !== [] && array_diff($sortedActual, $sortedExpected) === []
                : $sortedActual === $sortedExpected;
        });

        $taskRunHistory = $this->createMock(TaskFileHistoryPurge::class);
        $taskRunHistory->expects(self::exactly($expectedCalls))
            ->method('deleteLastRunByMediaFileIds')
            ->with($matchesExpectedIds)
            ->willReturn(Result::successWithInt(count($expectedFileIds)));
        $taskRunHistory->expects(self::exactly($expectedCalls))
            ->method('deleteJobFilesByMediaFileIds')
            ->with($matchesExpectedIds)
            ->willReturn(Result::successWithInt(0));

        return new LibraryDataPurger(
            $mediaFileScopeRepository,
            $mediaFileRemovalRepository,
            $mediaIdentityPurgeRepository,
            new PeopleRepository($libraryDb, $runnerFactory, $logger),
            $mediaWriteTransaction,
            $regenerableCleaner,
            $mediaFileEventRepository,
            $taskRunHistory,
            new \App\MediaInfo\History\MediaInfoSnapshotRepository($libraryDb, $runnerFactory, $logger),
            // Real, not mocked: it runs against the same migrated database, so the
            // purge tests also prove the compaction step is wired to a live index and
            // does not disturb the rows the purge just wrote.
            new SearchIndexCompactor($libraryDb, $runnerFactory, new ResultHandler($logger), $logger),
            new BulkDeletionGuard($this->configWithGuardPercent($guardPercent)),
            new LibraryFirstScans($libraryDb, $runnerFactory, $logger, ProbeGuardFactory::probesEverything()),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            self::createStub(LoggerInterface::class),
            new PurgeWorkTables($libraryDb, $runnerFactory, $logger),
            $fileBatch,
            $titleBatch,
        );
    }

    /**
     * A Config that answers only the bulk-deletion threshold, the single setting the
     * purger reads. 50 is the registry default, so a test that does not care about the
     * share gets the behavior the shipped install has.
     */
    private function configWithGuardPercent(int $percent): Config
    {
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturn($percent);

        return $config;
    }


    // After the transaction: compaction


    // Compaction runs OUTSIDE the purge transaction, and measured 2026-09-02 it could
    // be deleted, and the success gate in front of it negated, with all 12,795 tests
    // green. The tests above build a real SearchIndexCompactor against a real index,
    // which proves compaction does not disturb the purge; nothing proved it is CALLED,
    // or that it is called only when the purge actually succeeded.

    // The omission has no visible symptom. Deleting identity fires the FTS triggers,
    // and an external-content FTS5 index records every removal as an APPENDED delete
    // marker: the index reports zero rows while the file grows, and VACUUM cannot
    // reclaim the pages because they never reach the freelist. Purging every library
    // once left 65.3 MB of a 68.6 MB database behind three empty indexes
    // (docs/MEDIA_IDENTITY.md).

    // The failure direction matters too: compacting after a rolled-back purge would
    // rebuild indexes against rows that are all still there, spending the cost of the
    // maintenance without any of its reason.

    /** The purge hands the compactor the rows each index held before it, so a small purge merges rather than rebuilds. */
    public function testASuccessfulPurgeCompactsTheSearchIndexFromTheCountsBeforeIt(): void
    {
        $compactor = $this->createMock(SearchIndexCompactor::class);
        $compactor->expects(self::once())->method('rowCounts')->willReturn(Result::successWithArray(['fts5_search_entries' => 9]));
        $compactor->expects(self::never())->method('compact');
        $compactor->expects(self::once())->method('compactAfterRemoving')
            ->with(['fts5_search_entries' => 9])
            ->willReturn(Result::successWithArray([]));

        $purger = $this->purgerWithPostTransactionDoubles(
            $compactor,
            Result::successWithArray(['files_deleted' => 1]),
        );

        self::assertTrue($purger->purgeByPath('/lib/scope')->isSuccess());
    }

    /**
     * Keep as One Title removes one title, whose few delete markers a merge of every index
     * would cost about 1.3 s to reclaim on production's library, inside the click and holding
     * the write lock. The weekly database optimize reclaims them instead.
     */
    public function testAFoldedTitleDoesNotRebuildTheSearchIndex(): void
    {
        $compactor = $this->createMock(SearchIndexCompactor::class);
        $compactor->method('rowCounts')->willReturn(Result::successWithArray([]));
        $compactor->expects(self::never())->method('compact');
        $compactor->expects(self::never())->method('compactAfterRemoving');

        $purger = $this->purgerWithPostTransactionDoubles(
            $compactor,
            Result::successWithArray(['titles_deleted' => 1]),
        );

        self::assertTrue($purger->purgeFoldedTitle(5, static fn(): Result => Result::successWithInt(1), static fn(): Result => Result::successWithInt(1))->isSuccess());
    }

    public function testAPurgeWhoseTransactionFailedDoesNotCompact(): void
    {
        $compactor = $this->createMock(SearchIndexCompactor::class);
        $compactor->method('rowCounts')->willReturn(Result::successWithArray([]));
        $compactor->expects(self::never())->method('compact');
        $compactor->expects(self::never())->method('compactAfterRemoving');

        $purger = $this->purgerWithPostTransactionDoubles(
            $compactor,
            Result::databaseFailure('purge rolled back'),
        );

        self::assertTrue($purger->purgeByPath('/lib/scope')->isFailure());
    }

    /**
     *  And the rollback case the `!== null` half of the gate is actually for:
     * {@see MediaWriteTransaction::run()} returns NULL, not a Result, when the
     * transaction itself could not be completed.
     */
    public function testAPurgeWhoseTransactionReturnedNothingDoesNotCompact(): void
    {
        $compactor = $this->createMock(SearchIndexCompactor::class);
        $compactor->method('rowCounts')->willReturn(Result::successWithArray([]));
        $compactor->expects(self::never())->method('compact');
        $compactor->expects(self::never())->method('compactAfterRemoving');

        $purger = $this->purgerWithPostTransactionDoubles($compactor, null);

        self::assertTrue($purger->purgeByPath('/lib/scope')->isFailure());
    }

    /**
     * A purger whose whole transaction is a canned answer, so the post-transaction
     * compaction is the only behavior under test.
     *
     * @param Result<mixed>|null $transactionResult what the write transaction hands back
     */
    private function purgerWithPostTransactionDoubles(
        SearchIndexCompactor $compactor,
        ?Result $transactionResult,
    ): LibraryDataPurger {
        $logger = self::createStub(LoggerInterface::class);

        $mediaFileRemovalRepository = self::createStub(MediaFileRemovalRepository::class);
        $mediaFileRemovalRepository->method('configuredPathsInside')->willReturn(Result::successWithArray([]));
        $mediaFileRemovalRepository->method('stageFilesUnderPath')->willReturn(Result::successWithInt(1));

        $mediaIdentityPurgeRepository = self::createStub(MediaIdentityPurgeRepository::class);
        $mediaIdentityPurgeRepository->method('stageTitlesUnderPath')->willReturn(Result::successWithInt(0));

        $workTables = self::createStub(PurgeWorkTables::class);
        $workTables->method('reset')->willReturn(Result::success());
        $workTables->method('clear')->willReturn(Result::success());
        $workTables->method('stageItemsOfStagedFiles')->willReturn(Result::successWithInt(0));
        $workTables->method('remaining')->willReturn(Result::successWithArray(['files' => 1, 'titles' => 0]));
        $workTables->method('nextFiles')->willReturnOnConsecutiveCalls(Result::successWithArray([1]), Result::successWithArray([]));

        $writeTransaction = self::createStub(MediaWriteTransaction::class);
        $writeTransaction->method('run')->willReturn($transactionResult);

        return new LibraryDataPurger(
            self::createStub(MediaFileScopeRepository::class),
            $mediaFileRemovalRepository,
            $mediaIdentityPurgeRepository,
            self::createStub(PeopleRepository::class),
            $writeTransaction,
            self::createStub(RegenerableFileDataCleaner::class),
            self::createStub(MediaFileEventRepository::class),
            self::createStub(TaskFileHistoryPurge::class),
            self::createStub(\App\MediaInfo\History\MediaInfoSnapshotRepository::class),
            $compactor,
            new BulkDeletionGuard($this->configWithGuardPercent(50)),
            self::createStub(LibraryFirstScans::class),
            new ResultHandler($logger),
            $logger,
            $workTables,
        );
    }

    // DB infra (mirrors LibraryPathDeletionCleanerTest)

    private function createDatabaseConnection(): SqliteConnection
    {
        return $this->createMainDatabase()->getDb();
    }

    private function createMainDatabase(): MainDatabase
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->tempDir);


        return new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
    }

    private function runMigration(SqliteConnection $db): void
    {
        $taskDb = self::createStub(RuntimeDatabase::class);
        $taskDb->method('ensureAttached')->willReturn(Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase'));

        $cacheDb = self::createStub(CacheSchema::class);
        $cacheDb->method('ensure')->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));

        $libraryDb = self::createStub(MainDatabase::class);
        $libraryDb->method('getDb')->willReturn($db);

        $migrator = new SchemaMigrator(new \App\Core\Utils\SystemMonotonicClock(), $libraryDb, self::createStub(LoggerInterface::class), $taskDb, $cacheDb, MigrationStates::temporary(), MigrationStates::temporaryLock());
        $migrator->migrate();
        // A purge deletes the title's tag history from the runtime database, which the stub does not attach.
        RuntimeAttachment::ensure($db);
    }
}
