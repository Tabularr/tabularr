<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Files;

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
use App\Core\Utils\PathNormalizer;
use App\Library\Files\MediaFileRemovalRepository;
use App\Library\Files\MediaFileRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Regression tests for MediaFileRemovalRepository::dedupeDuplicateLivePathsInScope and
 * dedupeLiveRowsForPath.
 *
 * Historic regression: the scope was a LIKE prefix, and its ESCAPE clause had to
 * be a single backslash character. `ESCAPE '\\\\'` produced a 2-char SQLite
 * string, "ESCAPE expression must be a single character", execute() returning
 * false, and deduplication silently returning 0. The scope is now a half-open
 * path range ({@see \App\Core\Database\PathScopeCondition}), which is compared
 * byte-wise and has no wildcards, so that whole class of bug cannot recur. The
 * `#`, `{}` and `_` cases below are kept because they still have to come out
 * right, not because anything is being escaped.
 */
final class MediaFileRepositoryDedupeTest extends TestCase
{
    use \Tests\Support\AssertsResults;
    use CreatesTemporaryDirectories;

    private string $tempDir;
    private string $now = '2026-05-30T10:00:00Z';

    protected function setUp(): void
    {
        // Normalize to forward slashes so that paths stored in the DB and paths
        // derived from realpath() match on both Windows and Linux.
        $this->tempDir = $this->createTemporaryDirectory('repo-dedupe');
    }

    // Regression: ESCAPE clause with # and {braces} in directory path

    /**
     * This is the primary regression test.
     *
     * Before the fix, the LIKE ESCAPE clause was `ESCAPE '\\'` (two backslash
     * chars) in SQLite, which is invalid. SQLite3::execute() returned false and
     * deduplication silently skipped everything.
     *
     * The directory name intentionally contains `#` and `{...}` to match the
     * real-world path that triggered the bug.
     */
    public function testDedupeInDirectoryScopeWithHashAndBracesInPath(): void
    {
        // Create a real directory so realpath() resolves it.
        $seriesDir = $this->tempDir . '/#HORIZON2.0 ANIMATION PROJECT (2025) {tvdb-900715}';
        $seasonDir = $seriesDir . '/Season 01';
        mkdir($seasonDir, 0777, true);

        $filePath = $seasonDir . '/#HORIZON2.0 ANIMATION PROJECT (2025) - S01E01 - 001.mkv';

        $db = $this->createDatabaseConnection();
        $this->runMigration();
        $this->seedDuplicateRows($db, $filePath);

        $removalRepo = $this->createMediaFileRemovalRepository();

        $removed = self::assertSucceeded($removalRepo->dedupeDuplicateLivePathsInScope([$seasonDir], [], $this->now));

        self::assertSame(1, $removed['count'], 'One ghost row should have been soft-deleted.');
        $this->assertOneLiveRowRemains($db, $filePath);
        $this->assertGhostRowIsDeleted($db, $filePath);
    }

    // Regression: underscore in directory name must not act as LIKE wildcard

    /**
     * `_` is a single-character LIKE wildcard. If it is not escaped in the
     * LIKE pattern, a directory named `/path/my_dir/` would also match paths
     * like `/path/myXdir/`. The safePrefix escaping must handle this correctly.
     */
    public function testDedupeInDirectoryScopeWithUnderscoreInPath(): void
    {
        $seriesDir = $this->tempDir . '/Series_With_Underscores';
        mkdir($seriesDir, 0777, true);

        $filePath = $seriesDir . '/episode_01.mkv';

        // Also insert a row whose path would match an UNESCAPED underscore but
        // should NOT be considered part of the scoped directory.
        $decoyDir = $this->tempDir . '/SeriesXWithXUnderscores';   // X replaces _
        $decoyPath = $decoyDir . '/episode_01.mkv';
        mkdir($decoyDir, 0777, true);

        $db = $this->createDatabaseConnection();
        $this->runMigration();

        // Seed duplicates in the target dir.
        $this->seedDuplicateRows($db, $filePath);

        // Seed a SINGLE live row for the decoy path. It should stay untouched.
        $this->insertLiveRow($db, $decoyPath, episodeNumber: 10);

        $removalRepo = $this->createMediaFileRemovalRepository();

        $removed = self::assertSucceeded($removalRepo->dedupeDuplicateLivePathsInScope([$seriesDir], [], $this->now));

        self::assertSame(1, $removed['count'], 'Only the duplicate under the target dir should be removed.');

        // Target dir: one live row remains, ghost is deleted.
        $this->assertOneLiveRowRemains($db, $filePath);
        $this->assertGhostRowIsDeleted($db, $filePath);

        // Decoy: its single live row is untouched (not deleted).
        $liveDecoy = $db->query(
            "SELECT COUNT(*) FROM media_files WHERE file_path = '{$decoyPath}' AND deleted_at IS NULL",
        );
        self::assertNotFalse($liveDecoy);
        $row = $liveDecoy->fetchArray(SQLITE3_NUM);
        self::assertNotFalse($row);
        self::assertSame(1, \App\Core\Utils\Cast::toInt($row[0]));
    }

    // Keeper selection: episodic row is preferred

    /**
     * When both rows exist, the one linked to a media_episode (episodic linkage)
     * must be kept and the non-episodic ghost must be soft-deleted.
     */
    public function testDedupeKeepsEpisodicRowOverNonEpisodicRow(): void
    {
        $seriesDir = $this->tempDir . '/ShowTitle';
        mkdir($seriesDir, 0777, true);
        $filePath = $seriesDir . '/S01E01.mkv';

        $db = $this->createDatabaseConnection();
        $this->runMigration();

        // Insert episodic row first (lower id), ghost second (higher id).
        $episodicId = $this->insertLiveRow($db, $filePath, episodeNumber: 1);
        $ghostId = $this->insertLiveRow($db, $filePath, episodeNumber: null);

        $removalRepo = $this->createMediaFileRemovalRepository();
        $removed = self::assertSucceeded($removalRepo->dedupeLiveRowsForPath($filePath, $this->now));

        self::assertSame(1, $removed['count']);

        // Episodic row must still be live.
        $liveRow = $db->query(
            "SELECT id FROM media_files WHERE file_path = '{$filePath}' AND deleted_at IS NULL",
        );
        self::assertNotFalse($liveRow);
        $row = $liveRow->fetchArray(SQLITE3_ASSOC);
        self::assertIsArray($row);
        self::assertSame($episodicId, \App\Core\Utils\Cast::toInt($row['id']), 'The episodic row must be the one kept.');

        // Ghost must be deleted.
        $ghostRow = $db->query(
            "SELECT deleted_reason FROM media_files WHERE id = {$ghostId}",
        );
        self::assertNotFalse($ghostRow);
        $ghost = $ghostRow->fetchArray(SQLITE3_ASSOC);
        self::assertIsArray($ghost);
        self::assertSame('duplicate_live_path', $ghost['deleted_reason']);
    }

    /**
     * When both rows lack episode linkage, the one with the higher id is kept
     * (most-recently-inserted wins as a tiebreaker).
     */
    public function testDedupeWithNoEpisodicRowKeepsHighestId(): void
    {
        $seriesDir = $this->tempDir . '/ShowNoEpisode';
        mkdir($seriesDir, 0777, true);
        $filePath = $seriesDir . '/movie.mkv';

        $db = $this->createDatabaseConnection();
        $this->runMigration();

        $lowerId = $this->insertLiveRow($db, $filePath, episodeNumber: null);
        $higherId = $this->insertLiveRow($db, $filePath, episodeNumber: null);

        $removalRepo = $this->createMediaFileRemovalRepository();
        $removed = self::assertSucceeded($removalRepo->dedupeLiveRowsForPath($filePath, $this->now));

        self::assertSame(1, $removed['count']);

        $liveRow = $db->query(
            "SELECT id FROM media_files WHERE file_path = '{$filePath}' AND deleted_at IS NULL",
        );
        self::assertNotFalse($liveRow);
        $row = $liveRow->fetchArray(SQLITE3_ASSOC);
        self::assertIsArray($row);
        self::assertSame($higherId, \App\Core\Utils\Cast::toInt($row['id']), 'The highest-id row must be kept when neither has an episode.');
    }

    /**
     * The warning names the path and every file id, because a replace that landed while a
     * scan read the folder is the usual cause, and the ids are what the log is searched for.
     */
    public function testTheWarningNamesThePathAndEveryFileId(): void
    {
        $seriesDir = $this->tempDir . '/ShowWarned';
        mkdir($seriesDir, 0777, true);
        $filePath = $seriesDir . '/movie.mkv';

        $db = $this->createDatabaseConnection();
        $this->runMigration();
        $first = $this->insertLiveRow($db, $filePath, episodeNumber: null);
        $second = $this->insertLiveRow($db, $filePath, episodeNumber: null);
        $kept = $this->insertLiveRow($db, $filePath, episodeNumber: null);

        $logger = new SpyLogger();
        self::assertSucceeded($this->createMediaFileRemovalRepository($logger)->dedupeLiveRowsForPath($filePath, $this->now));

        self::assertSame(
            [sprintf('3 live rows held one path, %s. File ID %d stays and file IDs %d, %d removed.', PathNormalizer::forDisplay($filePath), $kept, $first, $second)],
            $logger->messagesAt(LogLevel::Warning),
        );
    }

    // Full-DB (no-scope) dedup

    /**
     * When no directories or files are provided, deduplication should run
     * across the entire database (no LIKE clause, so ESCAPE is not involved).
     */
    public function testDedupeWithNoScopeRemovesAllDuplicatesAcrossWholeDatabase(): void
    {
        $pathA = $this->tempDir . '/LibA/file_a.mkv';
        $pathB = $this->tempDir . '/LibB/file_b.mkv';

        $db = $this->createDatabaseConnection();
        $this->runMigration();

        $this->seedDuplicateRows($db, $pathA);
        $this->seedDuplicateRows($db, $pathB);

        $removalRepo = $this->createMediaFileRemovalRepository();
        $removed = self::assertSucceeded($removalRepo->dedupeDuplicateLivePathsInScope([], [], $this->now));

        self::assertSame(2, $removed['count'], 'One duplicate per path × 2 paths = 2 removed.');
        $this->assertOneLiveRowRemains($db, $pathA);
        $this->assertOneLiveRowRemains($db, $pathB);
    }

    // Out-of-scope paths are unaffected

    public function testDedupeDoesNotTouchDuplicatesOutsideScope(): void
    {
        $inScopeDir = $this->tempDir . '/InScope';
        $outScopeDir = $this->tempDir . '/OutScope';
        mkdir($inScopeDir, 0777, true);
        mkdir($outScopeDir, 0777, true);

        $inPath = $inScopeDir . '/in.mkv';
        $outPath = $outScopeDir . '/out.mkv';

        $db = $this->createDatabaseConnection();
        $this->runMigration();

        $this->seedDuplicateRows($db, $inPath);
        $this->seedDuplicateRows($db, $outPath);

        $removalRepo = $this->createMediaFileRemovalRepository();
        $removed = self::assertSucceeded($removalRepo->dedupeDuplicateLivePathsInScope([$inScopeDir], [], $this->now));

        self::assertSame(1, $removed['count'], 'Only the in-scope duplicate should be removed.');
        $this->assertOneLiveRowRemains($db, $inPath);

        // Out-of-scope path still has 2 live rows.
        $outLive = $db->query(
            "SELECT COUNT(*) FROM media_files WHERE file_path = '{$outPath}' AND deleted_at IS NULL",
        );
        self::assertNotFalse($outLive);
        $row = $outLive->fetchArray(SQLITE3_NUM);
        self::assertNotFalse($row);
        self::assertSame(2, \App\Core\Utils\Cast::toInt($row[0]));
    }

    // The scope is made comparable, never re-resolved

    /**
     *  This read used to send its scope back through `realpath()`, which undid both
     * halves of the spelling the scan had already settled.
     *
     * It re-CASED the scope on Windows. Stored rows carry the CONFIGURED casing and
     * {@see \App\Core\Database\PathScopeCondition}'s ranges are case-sensitive by
     * construction. So on exactly the installs whose config casing differs from the
     * filesystem's (any VirtualBox share) this scoped to zero rows and the start-of-scan
     * dedupe silently did nothing, on every scan, forever.
     */
    public function testDedupeScopeIsNotReCasedBackToTheFilesystemSpelling(): void
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            self::markTestSkipped('Only a case-insensitive filesystem can re-case a path that still exists.');
        }

        $scopeDir = $this->tempDir . '/Anime';
        mkdir($scopeDir, 0777, true);

        // The rows as the scan stored them: the scope's own spelling, not the disk's.
        $storedDir = strtolower(str_replace('\\', '/', $scopeDir));
        $filePath = $storedDir . '/ep.mkv';

        $db = $this->createDatabaseConnection();
        $this->runMigration();
        $this->seedDuplicateRows($db, $filePath);

        $removed = self::assertSucceeded($this->createMediaFileRemovalRepository()
            ->dedupeDuplicateLivePathsInScope([$storedDir], [], $this->now));

        self::assertSame(1, $removed['count'], 'The scope must match the rows as stored, not as the disk spells them.');
        $this->assertOneLiveRowRemains($db, $filePath);
    }

    /**
     *  …and it DROPPED any entry not on disk. For a scope whose share is offline that
     * emptied the list entirely, and an empty list here does not mean "no scope", it
     * means the UNSCOPED whole-library form. A scan of one unreachable directory would
     * dedupe the entire library.
     */
    public function testAnUnreachableScopeDoesNotSilentlyWidenToTheWholeLibrary(): void
    {
        $db = $this->createDatabaseConnection();
        $this->runMigration();

        $elsewhere = $this->tempDir . '/Elsewhere/ep.mkv';
        mkdir(dirname($elsewhere), 0777, true);
        $this->seedDuplicateRows($db, $elsewhere);

        $removed = self::assertSucceeded($this->createMediaFileRemovalRepository()
            ->dedupeDuplicateLivePathsInScope(['//offline-nas/media/Anime'], [], $this->now));

        self::assertSame(0, $removed['count'], 'An unresolvable scope must stay a scope, not become "everything".');
    }

    // Multi-chunk scopes

    /**
     * A scope is one OR-branch per entry and SQLite caps expression depth at
     * 1000, so {@see \App\Core\Database\PathScopeCondition} splits it at
     * {@see \App\Config\SettingsRegistry::PATH_SCOPE_CHUNK_MAX_ENTRIES}. This
     * read used to build the whole scope as one statement, which meant a wide
     * scan scope (the watcher can hand over a directory per changed folder)
     * failed `prepare()` and the start-of-scan dedupe silently did nothing.
     *
     * Duplicates are seeded in the first and last directory so a loop that drops
     * either end shows up, and a nested scope is included so the path-keyed
     * accumulation is exercised. Chunks are OR-branches of one predicate, so a
     * path under two of them is reported by both and must not be deduped twice.
     */
    public function testDedupeResolvesAScopeSpanningManyChunks(): void
    {
        $db = $this->createDatabaseConnection();
        $this->runMigration();

        $directories = [];
        $count = 250;
        for ($i = 0; $i < $count; $i++) {
            $dir = $this->tempDir . '/Scope' . $i;
            mkdir($dir, 0777, true);
            $directories[] = $dir;
        }
        // Nested inside the first scope entry, and itself a scope entry.
        $nested = $directories[0] . '/Season 01';
        mkdir($nested, 0777, true);
        $directories[] = $nested;

        $firstPath = $directories[0] . '/first.mkv';
        $lastPath = $this->tempDir . '/Scope' . ($count - 1) . '/last.mkv';
        $nestedPath = $nested . '/nested.mkv';
        $this->seedDuplicateRows($db, $firstPath);
        $this->seedDuplicateRows($db, $lastPath);
        $this->seedDuplicateRows($db, $nestedPath);

        $removed = self::assertSucceeded($this->createMediaFileRemovalRepository()->dedupeDuplicateLivePathsInScope($directories, [], $this->now));

        self::assertSame(3, $removed['count'], 'one duplicate per seeded path, counted once each');
        $this->assertOneLiveRowRemains($db, $firstPath);
        $this->assertOneLiveRowRemains($db, $lastPath);
        $this->assertOneLiveRowRemains($db, $nestedPath);
    }

    /**
     * A file with exactly ONE live row, sitting under two overlapping scope
     * entries, must not be mistaken for a duplicate.
     *
     * The end-to-end invariant, pinned at this level because it is the one a
     * reader cares about: overlapping scope entries must not cost a file its only
     * copy. It holds for two independent reasons. The statement counts DISTINCT
     * ids, and `dedupeLiveRowsForPath()` re-derives the row set from `file_path`
     * and soft-deletes only `id != keep_id`, and this test survives losing
     * either one, which is deliberate: it is the safety net, not the discriminator.
     *
     * The discriminating test for the DISTINCT is
     * {@see \Tests\Unit\Core\Database\MediaFilesScopeQueryPlanTest::testTheDedupeStatementCountsRowsNotJoinMatches()},
     * which executes the statement and looks at what it actually returns.
     */
    public function testASingleCopyUnderTwoOverlappingScopeEntriesIsNotDeduped(): void
    {
        $seriesDir = $this->tempDir . '/Overlapping Series';
        $seasonDir = $seriesDir . '/Season 01';
        mkdir($seasonDir, 0777, true);

        $solePath = $seasonDir . '/only-copy.mkv';

        $db = $this->createDatabaseConnection();
        $this->runMigration();
        $this->insertLiveRow($db, $solePath, episodeNumber: 42);

        // Both the parent and the child are scope entries, so the file matches
        // two of the scope's OR-branches.
        $removed = self::assertSucceeded($this->createMediaFileRemovalRepository()
            ->dedupeDuplicateLivePathsInScope([$seriesDir, $seasonDir], [], $this->now));

        self::assertSame(0, $removed['count'], 'a single live row is not a duplicate, however many scope entries cover it');
        self::assertSame([], $removed['purged_ids']);
        $this->assertOneLiveRowRemains($db, $solePath);
    }

    // media_entry_ids ordering (json_group_array)

    /**
     * Regression: media_entry_ids must be position-ordered. SQLite does not
     * honor ORDER BY placed directly inside json_group_array(), so the read
     * aggregates over an ordered inner subquery. Junction rows are inserted
     * out of position order here to prove the aggregate is not accidentally
     * ordered by rowid.
     */
    public function testFindLiveFileReturnsEntryIdsInPositionOrder(): void
    {
        $dir = $this->tempDir . '/Combined';
        mkdir($dir, 0777, true);
        $filePath = $dir . '/Show - S01E01-E03.mkv';

        $db = $this->createDatabaseConnection();
        $this->runMigration();

        $db->exec(
            "INSERT INTO media_titles (title, title_path, created_at, updated_at)
             VALUES ('Combined Show', '{$dir}', '{$this->now}', '{$this->now}')",
        );
        $titleId = (int) $db->lastInsertRowID();
        $db->exec(
            "INSERT INTO media_volumes (media_title_id, number, created_at, updated_at)
             VALUES ({$titleId}, 1, '{$this->now}', '{$this->now}')",
        );
        $volumeId = (int) $db->lastInsertRowID();

        // Three entries whose ascending ids (e1<e2<e3) correspond to episodes 1..3.
        $entryIds = [];
        foreach ([1, 2, 3] as $episodeNum) {
            $db->exec(
                "INSERT INTO media_entries (media_volume_id, media_title_id, number, created_at, updated_at)
                 VALUES ({$volumeId}, {$titleId}, {$episodeNum}, '{$this->now}', '{$this->now}')",
            );
            $entryIds[] = (int) $db->lastInsertRowID();
        }
        $db->exec(
            "INSERT INTO media_items (media_title_id, created_at, updated_at)
             VALUES ({$titleId}, '{$this->now}', '{$this->now}')",
        );
        $itemId = (int) $db->lastInsertRowID();

        // Insert junction rows OUT of position order (position 3 first, then 1, 2)
        // so an unordered aggregate would return [e3, e1, e2].
        foreach ([[$entryIds[2], 3], [$entryIds[0], 1], [$entryIds[1], 2]] as [$entryId, $position]) {
            $db->exec(
                "INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at)
                 VALUES ({$entryId}, {$itemId}, {$titleId}, {$position}, '{$this->now}')",
            );
        }
        $db->exec(
            "INSERT INTO media_files
                (media_item_id, library_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
             VALUES ({$itemId}, NULL, '{$filePath}', 'Show - S01E01-E03.mkv', 'mkv', 100000, 1748000000, '{$this->now}')",
        );

        $repo = $this->createMediaFileRepository();
        $live = $repo->findLiveFileByPath($filePath)->getValue();
        self::assertIsArray($live);
        self::assertSame(
            json_encode($entryIds),
            \App\Core\Utils\Cast::toString($live['media_entry_ids']),
            'media_entry_ids must be ordered by junction position, not insertion order.',
        );
        self::assertSame($entryIds[0], \App\Core\Utils\Cast::toInt($live['primary_media_entry_id']));
    }

    // Helpers

    /**
     * Seeds one episodic row and one ghost row for the same $filePath so there
     * is exactly one duplicate to dedup.
     */
    private function seedDuplicateRows(SqliteConnection $db, string $filePath): void
    {
        $this->insertLiveRow($db, $filePath, episodeNumber: 1);
        $this->insertLiveRow($db, $filePath, episodeNumber: null);
    }

    /**
     * Inserts one live media_file row, creating a media_title + optional
     * media_entry + media_item chain as needed.
     *
     * `$episodeNumber` is the entry's `number`, not its row id, and `null` means
     * "seed a title-level row with no entry at all", which is the distinction the
     * dedupe keep-select actually reads. It used to be passed as the entry's id
     * and inserted with `INSERT OR IGNORE`, so the second directory to ask for the
     * same number silently reused the first directory's entry: the insert was
     * ignored, the junction row then failed its composite foreign key, and the
     * episodic row it was supposed to create was quietly a title-level one.
     *
     * Returns the new media_files.id.
     */
    private function insertLiveRow(SqliteConnection $db, string $filePath, ?int $episodeNumber): int
    {
        $now = $this->now;

        // Derive a stable title_path from the file path directory so rows for
        // the same directory share a media_title (ON CONFLICT IGNORE).
        $titlePath = dirname($filePath);
        $db->exec(
            "INSERT OR IGNORE INTO media_titles (title, title_path, created_at, updated_at)
             VALUES ('Test Title', '{$titlePath}', '{$now}', '{$now}')",
        );

        $titleResult = $db->query(
            "SELECT id FROM media_titles WHERE title_path = '{$titlePath}'",
        );
        self::assertNotFalse($titleResult);
        $titleRow = $titleResult->fetchArray(SQLITE3_ASSOC);
        self::assertIsArray($titleRow);
        $mediaTitleId = \App\Core\Utils\Cast::toInt($titleRow['id']);

        // Create a group (season 1) + entry if requested (re-use the entry if it exists).
        $resolvedMemberId = null;
        if ($episodeNumber !== null) {
            $db->exec(
                "INSERT OR IGNORE INTO media_volumes
                    (media_title_id, number, created_at, updated_at)
                 VALUES ({$mediaTitleId}, 1, '{$now}', '{$now}')",
            );
            $groupResult = $db->query(
                "SELECT id FROM media_volumes WHERE media_title_id = {$mediaTitleId} AND number = 1",
            );
            self::assertNotFalse($groupResult);
            $groupRow = $groupResult->fetchArray(SQLITE3_ASSOC);
            self::assertIsArray($groupRow);
            $groupId = \App\Core\Utils\Cast::toInt($groupRow['id']);

            $db->exec(
                "INSERT OR IGNORE INTO media_entries
                    (media_volume_id, media_title_id, number, created_at, updated_at)
                 VALUES ({$groupId}, {$mediaTitleId}, {$episodeNumber}, '{$now}', '{$now}')",
            );
            $entryResult = $db->query(
                "SELECT id FROM media_entries WHERE media_volume_id = {$groupId} AND number = {$episodeNumber}",
            );
            self::assertNotFalse($entryResult);
            $entryRow = $entryResult->fetchArray(SQLITE3_ASSOC);
            self::assertIsArray($entryRow, 'the media_entries row must exist before the junction references it');
            $resolvedMemberId = \App\Core\Utils\Cast::toInt($entryRow['id']);
        }

        // Create the media_item (v23: no media_entry_id column. The item-to-entry
        // link lives in the media_entry_items junction).
        $db->exec(
            "INSERT INTO media_items
                (media_title_id, created_at, updated_at)
             VALUES ({$mediaTitleId}, '{$now}', '{$now}')",
        );
        $mediaItemId = \App\Core\Utils\Cast::toInt($db->lastInsertRowID());

        // Episodic rows link the item to their entry via the junction (position 1).
        // A non-episodic (title-level) item has no junction row, which is what the
        // dedupe keep-select uses to prefer the episodic row.
        if ($resolvedMemberId !== null) {
            $db->exec(
                "INSERT INTO media_entry_items
                    (media_entry_id, media_item_id, media_title_id, position, created_at)
                 VALUES ({$resolvedMemberId}, {$mediaItemId}, {$mediaTitleId}, 1, '{$now}')",
            );
        }

        // Create the media_file.
        $filename = basename($filePath);
        $ext = pathinfo($filename, PATHINFO_EXTENSION);
        $db->exec(
            "INSERT INTO media_files
                (media_item_id, library_id, file_path, filename, file_extension,
                 file_size, file_mtime, created_at)
             VALUES ({$mediaItemId}, NULL, '{$filePath}', '{$filename}', '{$ext}',
                     100000, 1748000000, '{$now}')",
        );

        return \App\Core\Utils\Cast::toInt($db->lastInsertRowID());
    }

    private function assertOneLiveRowRemains(SqliteConnection $db, string $filePath): void
    {
        $result = $db->query(
            "SELECT COUNT(*) FROM media_files WHERE file_path = '{$filePath}' AND deleted_at IS NULL",
        );
        self::assertNotFalse($result);
        $row = $result->fetchArray(SQLITE3_NUM);
        self::assertNotFalse($row);
        self::assertSame(
            1,
            \App\Core\Utils\Cast::toInt($row[0]),
            "Expected exactly 1 live row to remain for: {$filePath}",
        );
    }

    private function assertGhostRowIsDeleted(SqliteConnection $db, string $filePath): void
    {
        $result = $db->query(
            "SELECT COUNT(*) FROM media_files
             WHERE file_path = '{$filePath}'
               AND deleted_at IS NOT NULL
               AND deleted_reason = 'duplicate_live_path'",
        );
        self::assertNotFalse($result);
        $row = $result->fetchArray(SQLITE3_NUM);
        self::assertNotFalse($row);
        self::assertGreaterThanOrEqual(
            1,
            \App\Core\Utils\Cast::toInt($row[0]),
            "Expected at least one ghost row to be marked deleted for: {$filePath}",
        );
    }

    private function runMigration(): void
    {
        $taskDb = self::createStub(RuntimeDatabase::class);
        $taskDb->method('ensureAttached')->willReturn(Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase'));

        $cacheDb = self::createStub(CacheSchema::class);
        $cacheDb->method('ensure')->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));

        $migrator = new SchemaMigrator(
            new \App\Core\Utils\SystemMonotonicClock(),
            $this->createMainDatabase(),
            self::createStub(LoggerInterface::class),
            $taskDb,
            $cacheDb,
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        );
        $migrator->migrate();
    }

    private function createMediaFileRepository(): MediaFileRepository
    {
        $mainDatabase = $this->createMainDatabase();
        $logger = self::createStub(LoggerInterface::class);
        $runnerFactory = new SqliteRunnerFactory();

        return new MediaFileRepository(
            $mainDatabase,
            $logger,
            $runnerFactory,
        );
    }

    private function createMediaFileRemovalRepository(?LoggerInterface $logger = null): MediaFileRemovalRepository
    {
        $mainDatabase = $this->createMainDatabase();
        $logger ??= self::createStub(LoggerInterface::class);
        $runnerFactory = new SqliteRunnerFactory();

        return new MediaFileRemovalRepository(
            $mainDatabase,
            $logger,
            $runnerFactory,
        );
    }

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
}
