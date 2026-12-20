<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Identity;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Library\Identity\FilePlace;
use App\Library\Identity\MediaIdentityPurgeRepository;
use App\Library\Identity\MediaIdentityRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\RuntimeAttachment;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The runtime half of AGENTS.md's "media identity is durable" invariant
 * (docs/MEDIA_IDENTITY.md). `IdentityDeleteMustUsePurgerRule` holds the static half.
 * No DELETE against the chain outside these methods, and this file holds the other:
 * that when the purger IS called, it removes exactly the rows that nothing points at,
 * and that a row still carrying a reference survives being offered to it.
 *
 * Deleting identity that should have lived is the most serious defect class this
 * application has: the chain is not rebuildable from a scan, so a title, volume, entry
 * or item deleted in error takes its Servarr/media-server links, its tags and its
 * credits with it and the user's only recovery is a backup.
 *
 * Run against the real migrated schema with `PRAGMA foreign_keys = ON`. The same
 * connection production uses, because half of what these methods do exists to keep an
 * enforced foreign key from aborting the whole purge transaction.
 */
final class MediaIdentityRepositoryPurgeTest extends TestCase
{
    use \Tests\Support\AssertsResults;
    use CreatesTemporaryDirectories;

    private string $tempDir;
    private string $now = '2026-08-30 00:00:00';
    private MainDatabase $mainDatabase;
    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('identity-purge');
        $this->mainDatabase = $this->createMainDatabase();
        $this->runMigration();
        $this->db = $this->mainDatabase->getDb();
        RuntimeAttachment::ensure($this->db);
        self::assertSame(1, (int) $this->db->querySingle('PRAGMA foreign_keys'), 'The purge contract only means anything with FKs enforced.');
    }

    protected function tearDown(): void
    {
        $this->mainDatabase->close();
    }

    /**
     * Every table the title purge lists is cleared, and the list is exhaustive.
     *
     * `deleteDependentRows()`'s own docblock says it: a table left out of these lists
     * "does not merely leak rows: it aborts the whole purge transaction with FOREIGN KEY
     * constraint failed". The only assertion covering that was
     * `MediaIdentityRepositoryTest::testExplicitOrphanTitlePurgeRemovesTagAssignments…`,
     * which seeds `media_title_tags` alone. So dropping `tag_definition_titles` from
     * the list (`:1328` ArrayItemRemoval) left the suite green while turning a real
     * library's purge into a hard failure, because a tag rule's exclusion row points at
     * the title with an enforced FK.
     */
    public function testTheTitlePurgeClearsEveryDependentTableAnEnforcedForeignKeyWouldBlockOn(): void
    {
        $purge = $this->purgeRepository();
        $titleId = $this->seedTitle('/lib/Purge Me');
        $this->seedEveryTitleDependent($titleId);

        $purged = $purge->deleteOrphanedMediaTitles([$titleId]);

        self::assertTrue($purged->isSuccess(), $purged->getMessage());
        self::assertSame(1, $purged->getValue());
        self::assertSame(0, $this->countRows('media_titles', 'id = ' . $titleId));
        foreach (self::TITLE_DEPENDENTS as $table) {
            self::assertSame(0, $this->countRows($table, 'media_title_id = ' . $titleId), $table . ' must be cleared with its title.');
        }
    }

    /**
     * A title merged into one the purge deletes is a plain title again, and the Title History row
     * that tells of the split names the purge's run, as the purge's other rows do, so it leads to
     * that run's log.
     */
    public function testTheSplitOfATitleMergedIntoAPurgedOneNamesThePurgesRun(): void
    {
        $purge = $this->purgeRepository();
        $keptId = $this->seedTitle('/lib/Purge Me');
        $mergedId = $this->seedTitle('/lib/Merged');
        $this->exec("INSERT INTO jobs (id, task_key, status) VALUES (71, 'purge', 'running')");
        $this->exec("UPDATE media_titles SET merged_into_id = {$keptId} WHERE id = {$mergedId}");
        $this->exec('DELETE FROM media_title_events');

        putenv('TASK_JOB_ID=71');
        try {
            self::assertSame(1, $purge->deleteOrphanedMediaTitles([$keptId])->getValue());
        } finally {
            putenv('TASK_JOB_ID');
        }

        self::assertNull($this->db->querySingle("SELECT merged_into_id FROM media_titles WHERE id = {$mergedId}"));
        $rows = [];
        $read = $this->db->query("SELECT action, actor, job_id FROM media_title_events WHERE media_title_id = {$mergedId}");
        while ($read !== false && is_array($row = $read->fetchArray(SQLITE3_NUM))) {
            $rows[] = $row;
        }
        self::assertSame([[5, 0, 71]], $rows);
    }

    /** A `.plexmatch` the app wrote is still in its folder, so its row outlives the title. */
    public function testTheRowOfAPlexmatchOutlivesItsTitle(): void
    {
        $purge = $this->purgeRepository();
        $titleId = $this->seedTitle('/lib/Purge Me');
        self::assertTrue($this->db->exec("INSERT INTO plexmatch_files (folder_path, media_title_id, state_kind, content_hash, lines_json, episode_order, written_at) VALUES ('/lib/Purge Me', {$titleId}, 'written', 'h', '[]', '', 'n')"));

        self::assertSame(1, $purge->deleteOrphanedMediaTitles([$titleId])->getValue());
        self::assertSame(1, $this->countRows('plexmatch_files', "folder_path = '/lib/Purge Me' AND media_title_id IS NULL"));
    }

    /**
     * The same tables, on a title that is NOT orphaned, are left completely alone.
     *
     * `deleteDependentRows()` scopes its DELETE to the orphaned-parent subquery rather
     * than to the whole candidate chunk. Losing that scoping would strip the tags,
     * credits and satellite rows off a title the purge then correctly refuses to
     * delete. Identity that survives with everything that described it gone.
     */
    public function testAReferencedTitleKeepsEveryDependentRowWhenItIsOfferedToThePurge(): void
    {
        $repo = $this->repository();
        $purge = $this->purgeRepository();
        $orphanId = $this->seedTitle('/lib/Purge Me');
        $keptId = $this->seedTitle('/lib/Keep Me');
        $this->seedEveryTitleDependent($orphanId);
        $this->seedEveryTitleDependent($keptId);
        $item = $repo->lineOf(FilePlace::unidentified($keptId), $this->now);
        self::assertTrue($item->isSuccess());

        $purged = $purge->deleteOrphanedMediaTitles([$orphanId, $keptId]);

        self::assertTrue($purged->isSuccess(), $purged->getMessage());
        self::assertSame(1, $purged->getValue(), 'Only the unreferenced title goes.');
        self::assertSame(1, $this->countRows('media_titles', 'id = ' . $keptId));
        foreach (self::TITLE_DEPENDENTS as $table) {
            self::assertSame(1, $this->countRows($table, 'media_title_id = ' . $keptId), $table . ' must survive on a referenced title.');
            self::assertSame(0, $this->countRows($table, 'media_title_id = ' . $orphanId));
        }
    }

    /**
     * An item purge takes the entry links of the items it deletes, and only those.
     *
     * `deleteOrphanedMediaItems()` runs a second statement first, unlinking
     * `media_entry_items` for the same orphaned candidates, and every mutation of its
     * binding loop escaped: the loop emptied (`:1115` Foreach_), the `bindValue` call
     * removed (`:1116` MethodCallRemoval), or the 1-based parameter index turned into
     * `$i` or `$i - 1` (`:1116` Plus/DecrementInteger). All four leave the unlink
     * matching nothing, so the M2M row outlives the item it names. A dangling
     * reference in the middle of the identity chain.
     */
    public function testAnItemPurgeUnlinksTheEntryRowsOfTheItemsItDeletesAndKeepsTheRest(): void
    {
        $repo = $this->repository();
        $purge = $this->purgeRepository();
        $titleId = $this->seedTitle('/lib/Show');
        $volumeId = $repo->findOrCreateMediaVolume($titleId, 1, $this->now);
        $orphanEntry = $repo->findOrCreateMediaEntry($titleId, $volumeId, 1, $this->now);
        $keptEntry = $repo->findOrCreateMediaEntry($titleId, $volumeId, 2, $this->now);
        self::assertNotNull($orphanEntry);
        self::assertNotNull($keptEntry);

        $orphanItem = $repo->lineOf(FilePlace::entries($titleId, [$orphanEntry]), $this->now);
        $keptItem = $repo->lineOf(FilePlace::entries($titleId, [$keptEntry]), $this->now);
        self::assertTrue($orphanItem->isSuccess());
        self::assertTrue($keptItem->isSuccess());
        $this->seedFile($keptItem->getValue(), '/lib/Show/S01E02.mkv');

        self::assertSame(2, $this->countRows('media_entry_items', '1 = 1'));

        $purged = $purge->deleteOrphanedMediaItems([$orphanItem->getValue(), $keptItem->getValue()]);

        self::assertTrue($purged->isSuccess(), $purged->getMessage());
        self::assertSame(1, $purged->getValue(), 'Only the item with no files goes.');
        self::assertSame(0, $this->countRows('media_items', 'id = ' . $orphanItem->getValue()));
        self::assertSame(1, $this->countRows('media_items', 'id = ' . $keptItem->getValue()));
        self::assertSame(
            0,
            $this->countRows('media_entry_items', 'media_item_id = ' . $orphanItem->getValue()),
            'The deleted item must not leave its entry link behind.',
        );
        self::assertSame(
            1,
            $this->countRows('media_entry_items', 'media_item_id = ' . $keptItem->getValue()),
            'The surviving item keeps its entry link.',
        );
        self::assertSame([], $this->rows('PRAGMA foreign_key_check'));
    }

    /**
     * A film's extra goes with the last line the purge deletes, as an episode goes with its last
     * file, and an extra a line of which still holds a file stays.
     */
    public function testAnItemPurgeDeletesAnExtraWithItsLastLineAndKeepsOneStillHeld(): void
    {
        $repo = $this->repository();
        $titleId = $this->seedTitle('/lib/Film (2001)');
        $gone = $repo->lineOf(FilePlace::extra($titleId, 'trailers/teaser'), $this->now)->getValue();
        $held = $repo->lineOf(FilePlace::extra($titleId, 'trailers/other'), $this->now)->getValue();
        $heldCopy = $repo->lineOf(FilePlace::extra($titleId, 'trailers/other'), $this->now, startsLine: true)->getValue();
        self::assertIsInt($gone);
        self::assertIsInt($held);
        self::assertIsInt($heldCopy);
        $this->seedFile($heldCopy, '/lib/Film (2001)/Trailers/Other.mkv');

        $purged = $this->purgeRepository()->deleteOrphanedMediaItems([$gone, $held, $heldCopy]);

        self::assertTrue($purged->isSuccess(), $purged->getMessage());
        self::assertSame(2, $purged->getValue());
        self::assertSame(['trailers/other'], array_map(static fn(array $row): string => \App\Core\Utils\RowCast::string($row['extra_key'] ?? null), $this->rows("SELECT extra_key FROM media_title_extras WHERE media_title_id = {$titleId}")));
        self::assertSame([], $this->rows('PRAGMA foreign_key_check'));
    }

    /**
     * The rows-affected count is summed across chunks, not overwritten by the last one.
     *
     * All four purge methods walk `array_chunk($ids, 500)` and accumulate with `+=`.
     * Turning that into `=` (`:1139`, `:1361` Assignment) is invisible below 501
     * candidates, and the number is what the purge task reports to the user. "deleted
     * 1 item" for 501 deleted items is a report nobody can act on.
     */
    public function testThePurgeCountsEveryChunkPastTheFiveHundredCandidateCeiling(): void
    {
        $repo = $this->repository();
        $purge = $this->purgeRepository();
        $titleId = $this->seedTitle('/lib/Big');
        $itemIds = [];
        for ($i = 0; $i < 501; $i++) {
            $created = self::assertSucceeded($repo->lineOf(FilePlace::unidentified($titleId), $this->now));
            self::assertGreaterThan(0, $created);
            $itemIds[] = $created;
        }

        $purged = $purge->deleteOrphanedMediaItems($itemIds);

        self::assertTrue($purged->isSuccess(), $purged->getMessage());
        self::assertSame(501, $purged->getValue(), 'Both chunks count.');
        self::assertSame(0, $this->countRows('media_items', 'media_title_id = ' . $titleId));
    }

    /**
     * The empty-list guard on each purge method is a no-op success, not a statement.
     *
     * A bare `IN ()` is a syntax error in SQLite, so losing this guard turns "nothing to
     * purge" into a databaseFailure that aborts the surrounding cleanup transaction.
     */
    public function testEachPurgeMethodTreatsAnEmptyCandidateListAsANoOpSuccess(): void
    {
        $repo = $this->repository();
        $purge = $this->purgeRepository();
        $titleId = $this->seedTitle('/lib/Untouched');
        $item = $repo->lineOf(FilePlace::unidentified($titleId), $this->now);
        self::assertTrue($item->isSuccess());

        foreach ([
            'items'   => $purge->deleteOrphanedMediaItems([]),
            'entries' => $purge->deleteOrphanedMediaEntries([]),
            'volumes' => $purge->deleteOrphanedMediaVolumes([]),
            'titles'  => $purge->deleteOrphanedMediaTitles([]),
        ] as $label => $result) {
            self::assertTrue($result->isSuccess(), $label . ': ' . $result->getMessage());
            self::assertSame(0, $result->getValue(), $label . ' must report nothing deleted.');
        }

        self::assertSame(1, $this->countRows('media_titles', 'id = ' . $titleId));
        self::assertSame(1, $this->countRows('media_items', 'media_title_id = ' . $titleId));
    }

    /**
     * The whole chain, offered to the purge while a single file still names it, is
     * untouched. Top to bottom.
     *
     * This is the invariant stated as one run: `media_titles → media_volumes →
     * media_entries → media_entry_items → media_items`, every level handed to its own
     * purge method, with one live `media_files` row at the bottom. Every level's
     * ref-count guard has to hold for the chain to survive, and a scan's cleanup sweep
     * calls exactly these four methods with exactly these ids.
     */
    public function testTheWholeChainSurvivesBeingOfferedToEveryPurgeMethodWhileAFileStillNamesIt(): void
    {
        $repo = $this->repository();
        $purge = $this->purgeRepository();
        $titleId = $this->seedTitle('/lib/Durable');
        $volumeId = $repo->findOrCreateMediaVolume($titleId, 1, $this->now);
        $entryId = $repo->findOrCreateMediaEntry($titleId, $volumeId, 1, $this->now);
        self::assertNotNull($entryId);
        $item = $repo->lineOf(FilePlace::entries($titleId, [$entryId]), $this->now);
        self::assertTrue($item->isSuccess());
        $this->seedFile($item->getValue(), '/lib/Durable/S01E01.mkv');
        $this->seedEveryTitleDependent($titleId);

        // The order a cleanup sweep uses: leaves first, then up the chain.
        self::assertSame(0, $purge->deleteOrphanedMediaItems([$item->getValue()])->getValue());
        self::assertSame(0, $purge->deleteOrphanedMediaEntries([$entryId])->getValue());
        self::assertSame(0, $purge->deleteOrphanedMediaVolumes([$volumeId])->getValue());
        self::assertSame(0, $purge->deleteOrphanedMediaTitles([$titleId])->getValue());

        self::assertSame(1, $this->countRows('media_titles', 'id = ' . $titleId));
        self::assertSame(1, $this->countRows('media_volumes', 'id = ' . $volumeId));
        self::assertSame(1, $this->countRows('media_entries', 'id = ' . $entryId));
        self::assertSame(1, $this->countRows('media_entry_items', 'media_item_id = ' . $item->getValue()));
        self::assertSame(1, $this->countRows('media_items', 'id = ' . $item->getValue()));
        foreach (self::TITLE_DEPENDENTS as $table) {
            self::assertSame(1, $this->countRows($table, 'media_title_id = ' . $titleId), $table . ' survives with its title.');
        }
    }

    /**
     * A NULL volume number is one shared volume per title, not a new one per call.
     *
     * `findOrCreateMediaVolume()` binds `:number` as `SQLITE3_NULL` when the ordinal is
     * unknown and matches it with an explicit `number IS NULL AND :number IS NULL`
     * branch, because SQLite treats NULLs in a UNIQUE index as distinct. The
     * constraint cannot deduplicate this for you. Flipping that ternary (`:197`) binds
     * the NULL as an integer 0, which matches nothing and mints a fresh volume on every
     * scan of the same title; nothing held it.
     */
    public function testAVolumeWithNoNumberIsSharedRatherThanRecreatedOnEveryCall(): void
    {
        $repo = $this->repository();
        $titleId = $this->seedTitle('/lib/Unnumbered');

        $first = $repo->findOrCreateMediaVolume($titleId, null, $this->now);
        $second = $repo->findOrCreateMediaVolume($titleId, null, $this->now);
        $zero = $repo->findOrCreateMediaVolume($titleId, 0, $this->now);

        self::assertGreaterThan(0, $first);
        self::assertSame($first, $second, 'A NULL ordinal resolves to one shared volume per title.');
        self::assertNotSame($first, $zero, 'Volume 0 is a different volume from "no volume".');
        self::assertSame(2, $this->countRows('media_volumes', 'media_title_id = ' . $titleId));
        self::assertNull($this->db->querySingle('SELECT number FROM media_volumes WHERE id = ' . $first));
    }

    /**
     * An entry needs both a real volume and a real ordinal; either missing is a null,
     * not a row.
     *
     * `if ($number === null || $mediaVolumeId < 1)` (`:258`) is the gate that keeps a
     * file whose episode could not be parsed from being handed a shared entry. The
     * regression that merged hundreds of unrelated episodes onto one identity. Turning
     * the `||` into `&&` lets either half through alone.
     */
    public function testAnEntryIsRefusedWhenEitherItsVolumeOrItsOrdinalIsMissing(): void
    {
        $repo = $this->repository();
        $titleId = $this->seedTitle('/lib/Partial');
        $volumeId = $repo->findOrCreateMediaVolume($titleId, 1, $this->now);

        self::assertNull($repo->findOrCreateMediaEntry($titleId, $volumeId, null, $this->now), 'No ordinal, no entry.');
        self::assertNull($repo->findOrCreateMediaEntry($titleId, 0, 1, $this->now), 'No volume, no entry.');
        self::assertSame(0, $this->countRows('media_entries', 'media_title_id = ' . $titleId));

        self::assertNotNull($repo->findOrCreateMediaEntry($titleId, $volumeId, 1, $this->now), 'Both present creates one.');
        self::assertSame(1, $this->countRows('media_entries', 'media_title_id = ' . $titleId));
    }

    /**
     * Every argument of an entry↔item link must be positive, one at a time.
     *
     * `$mediaEntryId < 1 || $mediaItemId < 1 || $mediaTitleId < 1 || $position < 1`
     * (`:313`) is four refusals sharing a line; three of the connectives could be
     * flipped to `&&` without any test noticing, and a link written with a zeroed
     * column is a dangling row in the M2M that joins the chain's two halves.
     */
    public function testEachEntryItemLinkArgumentIsRefusedOnItsOwn(): void
    {
        $repo = $this->repository();
        $titleId = $this->seedTitle('/lib/Linked');
        $volumeId = $repo->findOrCreateMediaVolume($titleId, 1, $this->now);
        $entryId = $repo->findOrCreateMediaEntry($titleId, $volumeId, 1, $this->now);
        self::assertNotNull($entryId);
        $itemId = self::assertSucceeded($repo->lineOf(FilePlace::unidentified($titleId), $this->now));

        foreach ([
            'entry'    => [0, $itemId, $titleId, 1],
            'item'     => [$entryId, 0, $titleId, 1],
            'title'    => [$entryId, $itemId, 0, 1],
            'position' => [$entryId, $itemId, $titleId, 0],
        ] as $label => [$entry, $item, $title, $position]) {
            $result = $repo->linkEntryToItem($entry, $item, $title, $position, $this->now);
            self::assertTrue($result->isFailure(), $label . ' must be refused.');
            self::assertSame('Entry/item link values must be positive.', $result->getMessage(), $label);
        }

        self::assertSame(0, $this->countRows('media_entry_items', '1 = 1'));
        self::assertTrue($repo->linkEntryToItem($entryId, $itemId, $titleId, 1, $this->now)->isSuccess());
        self::assertSame(1, $this->countRows('media_entry_items', '1 = 1'));
    }

    /** The tables the title purge must clear, in the order the production list names them. */
    private const array TITLE_DEPENDENTS = [
        'tag_definition_titles',
        'media_title_tags',
        'title_tag_removals',
        'tag_mapping_titles',
        'tag_connection_items',
        'runtime.title_tag_changes',
        'media_title_extras',
        'media_title_people',
        'mediamanager_titles',
        'mediamanager_title_absences',
        'mediaserver_titles',
        'media_title_metadata_choices',
    ];

    /** One row in every table that points at a media_title with an enforced foreign key. */
    private function seedEveryTitleDependent(int $titleId): void
    {
        $this->exec("INSERT OR IGNORE INTO connections (id, config_key, name, type) VALUES (1, 'plex-1', 'Plex', 'plex')");
        $this->exec("INSERT OR IGNORE INTO tags (id, tag_key, label, label_normalized, created_at, updated_at) VALUES (1, 'purge-test', 'Purge Test', 'purge test', '{$this->now}', '{$this->now}')");
        $this->exec("INSERT OR IGNORE INTO tag_definitions (id, kind, name, name_normalized, created_at, updated_at) VALUES (1, 'rule', 'Rule', 'rule', '{$this->now}', '{$this->now}')");

        $this->exec("INSERT INTO tag_definition_titles (definition_id, media_title_id, kind, dedupe_key, created_at) VALUES (1, {$titleId}, 'exclusion', 'excl-{$titleId}', '{$this->now}')");
        $this->exec("INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at) VALUES ({$titleId}, 1, 'person', '', '{$this->now}')");
        $personId = $this->seedPerson('Credited ' . $titleId);
        $this->exec("INSERT INTO media_title_people (media_title_id, person_id, role_kind, created_at, updated_at) VALUES ({$titleId}, {$personId}, 'actor', '{$this->now}', '{$this->now}')");
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, remote_id, created_at, updated_at, service) VALUES ({$titleId}, 1, {$titleId}, '{$this->now}', '{$this->now}', 'sonarr')");
        $this->exec("INSERT INTO mediamanager_title_absences (media_title_id, probed_at) VALUES ({$titleId}, '{$this->now}')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, created_at, updated_at) VALUES ({$titleId}, 1, 'plex', 'rk-{$titleId}', '{$this->now}', '{$this->now}')");
        $this->exec("INSERT INTO media_title_metadata_choices (media_title_id, first_source, chosen_at) VALUES ({$titleId}, 'plex', '{$this->now}')");
        // A title with a tag send still owed, an off state, the item a connection answered, and
        // its tag history. The send and the off state reference media_titles, so a confirmed
        // purge aborts on them unless the purger deletes them with the other dependents.
        $this->exec("INSERT OR IGNORE INTO tag_mappings (id, direction, connection_id, remote_key, remote_name, tag_id, enabled, created_at, updated_at) VALUES (1, 'outbound', 1, 'Purge Test', 'Purge Test', 1, 1, '{$this->now}', '{$this->now}')");
        $this->exec("INSERT INTO tag_mapping_titles (mapping_id, media_title_id, confirmed, send_operation, send_state, available_at) VALUES (1, {$titleId}, 0, 'add', 'waiting', '{$this->now}')");
        $this->exec("INSERT OR IGNORE INTO tags (id, tag_key, label, label_normalized, created_at, updated_at) VALUES (2, 'purge-off', 'Purge Off', 'purge off', '{$this->now}', '{$this->now}')");
        $this->exec("INSERT INTO title_tag_removals (media_title_id, tag_id, source_kind, source_key, changed_at) VALUES ({$titleId}, 2, 'person', '', '{$this->now}')");
        $this->exec("INSERT INTO tag_connection_items (connection_id, media_title_id, remote_item_id, tags_read_at) VALUES (1, {$titleId}, 'rk-{$titleId}', '{$this->now}')");
        $this->exec("INSERT INTO runtime.title_tag_changes (media_title_id, tag_id, change_kind, source_kind, source_key, at) VALUES ({$titleId}, 1, 'added', 'person', '', '{$this->now}')");
        // A film's extra whose lines a purge of the title's items deleted already.
        $this->exec("INSERT INTO media_title_extras (media_title_id, extra_key, created_at, updated_at) VALUES ({$titleId}, 'trailers/teaser', '{$this->now}', '{$this->now}')");
    }

    // Titles a move left holding nothing

    /**
     * The candidate set, against the real schema. Five titles, one of each shape the predicate
     * has to tell apart, and only the one whose every row moved away is a candidate.
     */
    public function testOnlyATitleWhoseEveryFileMovedAwayIsACandidate(): void
    {
        $purge = $this->purgeRepository();

        $moved = $this->titleHoldingFiles('Moved away', [
            ['/lib/Moved/a.mkv', 'moved'],
            ['/lib/Moved/b.mkv', 'renamed'],
        ]);
        $live = $this->titleHoldingFiles('Still here', [['/lib/Live/a.mkv', null]]);
        $mixed = $this->titleHoldingFiles('One file left, one live', [
            ['/lib/Mixed/a.mkv', 'moved'],
            ['/lib/Mixed/b.mkv', null],
        ]);
        // Gone rather than relocated. A tombstone is history, not consent to purge.
        $missing = $this->titleHoldingFiles('Files are gone', [['/lib/Missing/a.mkv', 'missing']]);
        // A title that never held a file at all, such as one a media server minted.
        $empty = $this->seedTitle('/lib/Never had a file');

        $candidates = $purge->collectTitleIdsEmptiedByMoves();

        self::assertTrue($candidates->isSuccess(), $candidates->getMessage());
        self::assertSame([$moved], $candidates->getValue());
        self::assertNotContains($live, $candidates->getValue());
        self::assertNotContains($mixed, $candidates->getValue());
        self::assertNotContains($missing, $candidates->getValue());
        self::assertNotContains($empty, $candidates->getValue());
    }

    /** The count is the same predicate, so a dialog and the action agree on the number. */
    public function testTheCountMatchesTheCollectedSetAndNarrowsToTheTitlesAsked(): void
    {
        $purge = $this->purgeRepository();

        $first = $this->titleHoldingFiles('First', [['/lib/First/a.mkv', 'moved']]);
        $second = $this->titleHoldingFiles('Second', [['/lib/Second/a.mkv', 'moved']]);
        $this->titleHoldingFiles('Live', [['/lib/Live/a.mkv', null]]);

        $all = $purge->countTitlesEmptiedByMoves();
        self::assertTrue($all->isSuccess(), $all->getMessage());
        self::assertSame(2, $all->getValue());
        self::assertSame($all->getValue(), count($purge->collectTitleIdsEmptiedByMoves()->getValue()));

        // A scan asks only about the titles its own moves touched.
        $narrowed = $purge->countTitlesEmptiedByMoves([$first]);
        self::assertTrue($narrowed->isSuccess(), $narrowed->getMessage());
        self::assertSame(1, $narrowed->getValue());

        self::assertSame(0, $purge->countTitlesEmptiedByMoves([$second + 1000])->getValue());
    }

    /**
     * Seeds one title holding one file per entry, each with the given deleted reason, or live
     * when the reason is null.
     *
     * @param list<array{0: string, 1: string|null}> $files
     */
    private function titleHoldingFiles(string $name, array $files): int
    {
        $titleId = $this->seedTitle('/lib/' . $name);
        $this->exec(
            "INSERT INTO media_items (media_title_id, part_number, kind, created_at, updated_at)
             VALUES ({$titleId}, 1, 'media', '{$this->now}', '{$this->now}')",
        );
        $itemId = (int) $this->db->lastInsertRowID();

        foreach ($files as [$path, $reason]) {
            $this->seedFile($itemId, $path);
            if ($reason !== null) {
                $fileId = (int) $this->db->lastInsertRowID();
                $this->exec(
                    "UPDATE media_files SET deleted_at = '{$this->now}', deleted_reason = '{$reason}'
                      WHERE id = {$fileId}",
                );
            }
        }

        return $titleId;
    }

    private function seedTitle(string $path): int
    {
        $name = basename($path);
        $this->exec(
            "INSERT INTO media_titles (title, title_normalized, title_path, created_at, updated_at)
             VALUES ('{$name}', '" . strtolower($name) . "', '{$path}', '{$this->now}', '{$this->now}')",
        );

        return (int) $this->db->lastInsertRowID();
    }

    private function seedPerson(string $name): int
    {
        $this->exec("INSERT INTO people (name, created_at, updated_at) VALUES ('{$name}', '{$this->now}', '{$this->now}')");

        return (int) $this->db->lastInsertRowID();
    }

    private function seedFile(int $itemId, string $path): void
    {
        $this->exec(
            "INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
             VALUES ({$itemId}, '{$path}', '" . basename($path) . "', 'mkv', 1, 1, '{$this->now}')",
        );
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), 'Fixture write failed: ' . $this->db->lastErrorMsg());
    }

    private function countRows(string $table, string $where): int
    {
        return (int) $this->db->querySingle("SELECT COUNT(*) FROM {$table} WHERE {$where}");
    }

    /** @return array<int, array<string, mixed>> */
    private function rows(string $sql): array
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result);
        $rows = $result->fetchAll(SQLITE3_ASSOC);
        $result->finalize();
        self::assertIsArray($rows);

        return $rows;
    }

    private function repository(): MediaIdentityRepository
    {
        return new MediaIdentityRepository(
            $this->mainDatabase,
            self::createStub(LoggerInterface::class),
            new SqliteRunnerFactory(),
        );
    }

    private function purgeRepository(): MediaIdentityPurgeRepository
    {
        return new MediaIdentityPurgeRepository(
            $this->mainDatabase,
            self::createStub(LoggerInterface::class),
            new SqliteRunnerFactory(),
        );
    }

    private function runMigration(): void
    {
        $runtimeDb = self::createStub(RuntimeDatabase::class);
        $runtimeDb->method('ensureAttached')->willReturn(Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase'));
        $cacheDb = self::createStub(CacheSchema::class);
        $cacheDb->method('ensure')->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));

        (new SchemaMigrator(
            new \App\Core\Utils\SystemMonotonicClock(),
            $this->mainDatabase,
            self::createStub(LoggerInterface::class),
            $runtimeDb,
            $cacheDb,
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        ))->migrate();
    }

    private function createMainDatabase(): MainDatabase
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->tempDir);


        return new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
    }
}
