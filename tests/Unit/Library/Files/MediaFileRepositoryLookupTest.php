<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Files;

use App\Config\Config;
use App\Config\SettingsRegistry;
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
use App\Core\Models\ResultStatus;
use App\Core\Models\ResultSubtype;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;
use App\Library\Files\DeleteReason;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRemovalRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Files\MediaWriteTransaction;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\UnreadableMediaFiles;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Lookup + lifecycle coverage for {@see MediaFileRepository}. The finders and single-file
 * writes the existing dedupe/cleanup suites do not touch. Driven end-to-end against a real
 * SQLite database built by the production {@see SchemaMigrator}, because the behavior under
 * test lives in the SQL (join predicates, the title_path guard, the half-open path ranges
 * that scope the sibling and folder lookups, the restore guards), which mocks cannot exercise.
 *
 * Pinned: hasLiveExactPathSizeMtime()'s title_path guard; findSubtitleSiblings()'s
 * direct-sibling-only scoping; collectFileIdsUnderPath()'s empty-path refusal and
 * all-states reach; deleteFilesByIds()'s empty no-op vs hard delete; insertMediaFile()'s
 * library resolution; the move/rename candidate lookups' ordering and live-only scope;
 * findMediaFileById()'s id guard;
 * tryRestoreDeletedFile()'s restore plus its live-row and replaced-by-task guards;
 * and replaceProcessedFile()'s frozen-id lineage when a concurrent scan has already
 * marked the original missing (and possibly registered the installed path).
 */
final class MediaFileRepositoryLookupTest extends TestCase
{
    use \Tests\Support\Logging\AssertsNormalLogs;

    use \Tests\Support\AssertsResults;
    use CreatesTemporaryDirectories;
    use UnreadableMediaFiles;

    private string $tempDir;
    private string $now = '2026-06-01 10:00:00';

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('repo-lookup');
    }

    // hasLiveExactPathSizeMtime: the title_path drift guard

    public function testHasLiveExactMatchIsTrueOnlyWhenTitlePathAlsoMatches(): void
    {
        $db = $this->freshDb();
        $titlePath = $this->tempDir . '/Show';
        $itemId = $this->seedChain($db, $titlePath);
        $path = $titlePath . '/S01E01.mkv';
        $this->insertFile($db, $itemId, $path, size: 4200, mtime: 1_748_000_000);

        $repo = $this->repo();

        // Full match (path + size + mtime + title_path) is true.
        self::assertTrue($repo->hasLiveExactPathSizeMtime($path, 4200, 1_748_000_000, $titlePath));

        // The title_path guard: same file identity, but the expected title_path has drifted
        // (e.g. title_depth changed). The scanner must be told to reassign, so this is false.
        self::assertFalse($repo->hasLiveExactPathSizeMtime($path, 4200, 1_748_000_000, $titlePath . '-DRIFTED'));

        // A size mismatch is also a miss.
        self::assertFalse($repo->hasLiveExactPathSizeMtime($path, 9999, 1_748_000_000, $titlePath));
    }

    public function testHasLiveExactMatchIgnoresSoftDeletedRows(): void
    {
        $db = $this->freshDb();
        $titlePath = $this->tempDir . '/Gone';
        $itemId = $this->seedChain($db, $titlePath);
        $path = $titlePath . '/dead.mkv';
        $this->insertFile($db, $itemId, $path, size: 10, mtime: 1_748_000_100, deletedAt: $this->now, reason: 'missing');

        self::assertFalse($this->repo()->hasLiveExactPathSizeMtime($path, 10, 1_748_000_100, $titlePath));
    }

    // findRecordedFilePaths: which targets of a run are files

    public function testFindRecordedFilePathsNamesTheFilesInTheSpellingGiven(): void
    {
        $db = $this->freshDb();
        $dir = $this->tempDir . '/Show';
        $itemId = $this->seedChain($db, $dir);
        $this->insertFile($db, $itemId, $dir . '/live.mkv', size: 1, mtime: 1);
        $this->insertFile($db, $itemId, $dir . '/gone.mkv', size: 1, mtime: 1, deletedAt: $this->now, reason: 'missing');

        $found = $this->repo()->findRecordedFilePaths([$dir, $dir . '/live.mkv', $dir . '/gone.mkv/', $dir . '/never.mkv', '']);

        // A folder and a path the library never held are not files. A deleted file still is,
        // and a trailing slash keeps the caller's spelling.
        self::assertSame([$dir . '/live.mkv', $dir . '/gone.mkv/'], self::assertSucceeded($found));
    }

    // findLiveFileIdsByPaths: the ids of a run's files that are still live

    public function testFindLiveFileIdsByPathsNamesOnlyLiveFilesInTheSpellingGiven(): void
    {
        $db = $this->freshDb();
        $dir = $this->tempDir . '/Show';
        $itemId = $this->seedChain($db, $dir);
        $live = $this->insertFile($db, $itemId, $dir . '/live.mkv', size: 1, mtime: 1);
        $this->insertFile($db, $itemId, $dir . '/gone.mkv', size: 1, mtime: 1, deletedAt: $this->now, reason: 'missing');

        $found = $this->repo()->findLiveFileIdsByPaths([$dir, $dir . '/live.mkv', $dir . '/live.mkv/', $dir . '/gone.mkv', $dir . '/never.mkv', '']);

        // A folder, a deleted file, and a path the library never held have no id, and each
        // spelling of a live file keeps its own key.
        self::assertSame([$dir . '/live.mkv' => $live, $dir . '/live.mkv/' => $live], self::assertSucceeded($found));
    }

    // findSubtitleSiblings: direct siblings only

    public function testFindSubtitleSiblingsReturnsOnlyDirectSiblingSubtitles(): void
    {
        $db = $this->freshDb();
        $dir = $this->tempDir . '/Movie';
        $itemId = $this->seedChain($db, $dir);

        $videoPath = $dir . '/Movie.mkv';
        $this->insertFile($db, $itemId, $videoPath, size: 1, mtime: 1, ext: 'mkv');
        $this->insertFile($db, $itemId, $dir . '/Movie.en.srt', size: 1, mtime: 1, ext: 'SRT'); // upper-case ext
        $this->insertFile($db, $itemId, $dir . '/Movie.fr.vtt', size: 1, mtime: 1, ext: 'vtt');
        $this->insertFile($db, $itemId, $dir . '/Other.en.srt', size: 1, mtime: 1, ext: 'srt');
        $this->insertFile($db, $itemId, $dir . '/Movie Extra.en.srt', size: 1, mtime: 1, ext: 'srt');
        // A subtitle in a SUBDIRECTORY must be excluded (the path range catches it; the PHP
        // exact-parent filter is what drops it).
        mkdir($dir . '/Subs', 0777, true);
        $this->insertFile($db, $itemId, $dir . '/Subs/Movie.de.ass', size: 1, mtime: 1, ext: 'ass');
        // A soft-deleted sibling must be excluded.
        $this->insertFile($db, $itemId, $dir . '/Movie.es.srt', size: 1, mtime: 1, ext: 'srt', deletedAt: $this->now, reason: 'x');

        $siblings = $this->repo()->findSubtitleSiblings($videoPath);

        $paths = array_map(static fn(array $r): string => $r['file_path'], $siblings);
        self::assertContains($dir . '/Movie.en.srt', $paths);
        self::assertContains($dir . '/Movie.fr.vtt', $paths);
        self::assertNotContains($dir . '/Subs/Movie.de.ass', $paths, 'a subtitle in a subdirectory is not a direct sibling');
        self::assertNotContains($dir . '/Movie.es.srt', $paths, 'a soft-deleted subtitle is excluded');
        self::assertNotContains($dir . '/Other.en.srt', $paths);
        self::assertNotContains($dir . '/Movie Extra.en.srt', $paths);
        self::assertCount(2, $siblings);
        // Extension is lower-cased on the way out.
        $en = $siblings[array_search($dir . '/Movie.en.srt', $paths, true)];
        self::assertSame('srt', $en['file_extension']);
    }

    /**
     * The sibling scope is a half-open range over `file_path`, not
     * `LIKE 'dir%'`. So a neighboring folder whose name merely starts with the
     * same characters is outside it. The PHP exact-parent filter would drop such
     * a row anyway; this pins that the SQL never fetches it in the first place,
     * which is the whole point of the range.
     */
    public function testFindSubtitleSiblingsStopsAtTheFolderBoundary(): void
    {
        $db = $this->freshDb();
        $dir = $this->tempDir . '/Movie';
        $itemId = $this->seedChain($db, $dir);

        $videoPath = $dir . '/Movie.mkv';
        $this->insertFile($db, $itemId, $videoPath, size: 1, mtime: 1, ext: 'mkv');
        $this->insertFile($db, $itemId, $dir . '/Movie.en.srt', size: 1, mtime: 1, ext: 'srt');
        // 'Movie Extras' sorts after 'Movie/' but before 'Movie0'. The exact place a
        // sloppy bound would let it slip through.
        mkdir($this->tempDir . '/Movie Extras', 0777, true);
        $this->insertFile($db, $itemId, $this->tempDir . '/Movie Extras/Movie.de.srt', size: 1, mtime: 1, ext: 'srt');

        $paths = array_map(
            static fn(array $r): string => $r['file_path'],
            $this->repo()->findSubtitleSiblings($videoPath),
        );

        self::assertSame([$dir . '/Movie.en.srt'], $paths);
    }

    // streamLiveFilesByFolderPaths: one statement, index-visible

    public function testFolderLookupReturnsTheSubtreeOfEveryFolderDeduped(): void
    {
        $db = $this->freshDb();
        $showA = $this->tempDir . '/Show A';
        $showB = $this->tempDir . '/Show B';
        $itemId = $this->seedChain($db, $showA);
        $this->insertFile($db, $itemId, $showA . '/b.mkv', size: 1, mtime: 1);
        $this->insertFile($db, $itemId, $showA . '/Season 01/a.mkv', size: 1, mtime: 1);
        $this->insertFile($db, $itemId, $showB . '/c.mkv', size: 1, mtime: 1);
        // Excluded: soft-deleted, and a sibling folder that merely shares a name prefix
        // (the half-open range must stop at 'Show A/', not run on into 'Show A Extras').
        $this->insertFile($db, $itemId, $showA . '/gone.mkv', size: 1, mtime: 1, deletedAt: $this->now, reason: 'x');
        $this->insertFile($db, $itemId, $this->tempDir . '/Show A Extras/nope.mkv', size: 1, mtime: 1);

        $paths = $this->streamFolderPaths([$showA, $showB]);
        sort($paths);

        self::assertSame(
            [$showA . '/Season 01/a.mkv', $showA . '/b.mkv', $showB . '/c.mkv'],
            $paths,
            'Union of both subtrees. Delivery order is the scan\'s — callers that '
            . 'need file_path order sort what they keep.',
        );
    }

    public function testFolderLookupDeduplicatesAFileCoveredByTwoNestedFolders(): void
    {
        $db = $this->freshDb();
        $show = $this->tempDir . '/Show';
        $season = $show . '/Season 01';
        $itemId = $this->seedChain($db, $show);
        $this->insertFile($db, $itemId, $season . '/ep.mkv', size: 1, mtime: 1);

        // Nested scopes are OR-branches of one predicate, so this row matches twice.
        self::assertSame([$season . '/ep.mkv'], $this->streamFolderPaths([$show, $season]));
    }

    public function testFolderLookupMatchesTheFolderPathItselfAndTolerantlyNormalizes(): void
    {
        $db = $this->freshDb();
        $show = $this->tempDir . '/Show';
        $itemId = $this->seedChain($db, $show);
        // A scope entry that is really a file path still finds that row.
        $this->insertFile($db, $itemId, $show . '/ep.mkv', size: 1, mtime: 1);

        self::assertCount(1, $this->streamFolderPaths([$show . '/ep.mkv']));
        // A trailing slash and the system's own separator go through PathNormalizer, as the old rtrim did.
        self::assertCount(1, $this->streamFolderPaths([$show . '/']));
        self::assertCount(1, $this->streamFolderPaths([str_replace('/', DIRECTORY_SEPARATOR, $show)]));
        self::assertSame([], $this->streamFolderPaths([]));
        self::assertSame([], $this->streamFolderPaths(['   ']));
    }

    public function testFolderStreamStopsWhenTheCallbackReturnsFalse(): void
    {
        // The cheap ceiling a caller needs to refuse an oversized folder without
        // first materialising it. The shape the track editor's guard relies on.
        $db = $this->freshDb();
        $show = $this->tempDir . '/Show';
        $itemId = $this->seedChain($db, $show);
        for ($i = 1; $i <= 5; $i++) {
            $this->insertFile($db, $itemId, $show . '/ep' . $i . '.mkv', size: 1, mtime: 1);
        }

        $seen = 0;
        $ok = $this->scopeRepo()->streamLiveFilesByFolderPaths(
            [$show],
            static function (int $id, string $path) use (&$seen): bool {
                $seen++;

                return $seen < 2;
            },
        );

        self::assertTrue($ok);
        self::assertSame(2, $seen, 'Delivery stops at the row the callback refused.');
    }

    public function testFolderStreamReturnsIdsOnlyForTheIdVariant(): void
    {
        $db = $this->freshDb();
        $show = $this->tempDir . '/Show';
        $itemId = $this->seedChain($db, $show);
        $this->insertFile($db, $itemId, $show . '/a.mkv', size: 1, mtime: 1);
        $this->insertFile($db, $itemId, $show . '/b.mkv', size: 1, mtime: 1);
        $this->insertFile($db, $itemId, $show . '/gone.mkv', size: 1, mtime: 1, deletedAt: $this->now, reason: 'x');

        $ids = self::assertSucceeded($this->scopeRepo()->findLiveFileIdsByFolderPath($show));
        sort($ids);

        self::assertCount(2, $ids, 'Live rows only; every entry is a positive int id.');
        foreach ($ids as $id) {
            self::assertIsInt($id);
            self::assertGreaterThan(0, $id);
        }
    }

    // summarizeLiveFilesByFolderPaths: the dialog's answer, from the index

    public function testFolderSummaryCountsAndBoundsEachFolderSeparately(): void
    {
        $db = $this->freshDb();
        $showA = $this->tempDir . '/Show A';
        $showB = $this->tempDir . '/Show B';
        $itemId = $this->seedChain($db, $showA);
        $this->insertFile($db, $itemId, $showA . '/b.mkv', size: 1, mtime: 1);
        $this->insertFile($db, $itemId, $showA . '/Season 01/a.mkv', size: 1, mtime: 1);
        $this->insertFile($db, $itemId, $showB . '/c.mkv', size: 1, mtime: 1);
        // Neither a soft-deleted row nor a folder that merely shares a name prefix
        // may leak into a count the user is about to confirm.
        $this->insertFile($db, $itemId, $showA . '/gone.mkv', size: 1, mtime: 1, deletedAt: $this->now, reason: 'x');
        $this->insertFile($db, $itemId, $this->tempDir . '/Show A Extras/nope.mkv', size: 1, mtime: 1);

        $summary = self::assertSucceeded($this->scopeRepo()->summarizeLiveFilesByFolderPaths([$showA, $showB], 200));

        self::assertSame([$showA, $showB], array_keys($summary));
        self::assertSame(2, $summary[$showA]['count']);
        self::assertSame($showA . '/Season 01/a.mkv', $summary[$showA]['minPath']);
        self::assertSame($showA . '/b.mkv', $summary[$showA]['maxPath']);
        self::assertSame([$showA . '/Season 01/a.mkv', $showA . '/b.mkv'], $summary[$showA]['sample']);
        self::assertSame(1, $summary[$showB]['count']);
        self::assertSame($showB . '/c.mkv', $summary[$showB]['minPath']);
        self::assertSame($showB . '/c.mkv', $summary[$showB]['maxPath']);
    }

    /**
     * The count is what the user confirms before files move, so it must come
     * from `COUNT(*)` and never from the length of the capped sample.
     *
     * Mutation check: make `count` `count($summary[$root]['sample'])` and this
     * fails.
     */
    public function testFolderSummaryCapsTheSampleWithoutCappingTheCount(): void
    {
        $db = $this->freshDb();
        $show = $this->tempDir . '/Big';
        $itemId = $this->seedChain($db, $show);
        for ($i = 1; $i <= 25; $i++) {
            $this->insertFile($db, $itemId, sprintf('%s/ep%02d.mkv', $show, $i), size: 1, mtime: 1);
        }

        $summary = self::assertSucceeded($this->scopeRepo()->summarizeLiveFilesByFolderPaths([$show], 5));

        self::assertSame(25, $summary[$show]['count'], 'Exact, not the size of the listing.');
        self::assertCount(5, $summary[$show]['sample']);
        self::assertSame(
            [$show . '/ep01.mkv', $show . '/ep02.mkv', $show . '/ep03.mkv', $show . '/ep04.mkv', $show . '/ep05.mkv'],
            $summary[$show]['sample'],
            'The range scan delivers file_path order, so LIMIT keeps the first names.',
        );
        // The extremes still describe the whole folder, not the sample.
        self::assertSame($show . '/ep25.mkv', $summary[$show]['maxPath']);
    }

    public function testFolderSummaryReportsAnEmptyFolderRatherThanDroppingIt(): void
    {
        $db = $this->freshDb();
        $show = $this->tempDir . '/Show';
        $empty = $this->tempDir . '/Empty';
        $itemId = $this->seedChain($db, $show);
        $this->insertFile($db, $itemId, $show . '/ep.mkv', size: 1, mtime: 1);

        $summary = self::assertSucceeded($this->scopeRepo()->summarizeLiveFilesByFolderPaths([$show, $empty], 200));

        // The dialog previews every folder the user picked; a missing key would
        // silently drop one from the list instead of showing it as empty.
        self::assertSame(['count' => 0, 'minPath' => '', 'maxPath' => '', 'sample' => []], $summary[$empty]);
    }

    public function testFolderSummaryNormalizesItsKeysAndRefusesAnEmptyScope(): void
    {
        $db = $this->freshDb();
        $show = $this->tempDir . '/Show';
        $itemId = $this->seedChain($db, $show);
        $this->insertFile($db, $itemId, $show . '/ep.mkv', size: 1, mtime: 1);

        // Trailing slash, the system's own separator and a repeat all name one folder, and the
        // key is its normalized spelling, which is what the caller looks up by.
        $summary = self::assertSucceeded($this->scopeRepo()->summarizeLiveFilesByFolderPaths(
            [$show . '/', str_replace('/', DIRECTORY_SEPARATOR, $show), $show],
            200,
        ));
        self::assertSame([$show], array_keys($summary));
        self::assertSame(1, $summary[$show]['count']);

        self::assertSame([], self::assertSucceeded($this->scopeRepo()->summarizeLiveFilesByFolderPaths([], 200)));
        self::assertSame([], self::assertSucceeded($this->scopeRepo()->summarizeLiveFilesByFolderPaths(['   '], 200)));
    }

    /**
     * Collect the streamed subtree as a plain path list.
     *
     * @param array<array-key, string> $roots
     * @return list<string>
     */
    private function streamFolderPaths(array $roots): array
    {
        $paths = [];
        $this->scopeRepo()->streamLiveFilesByFolderPaths(
            $roots,
            static function (int $id, string $path) use (&$paths): bool {
                $paths[] = $path;

                return true;
            },
        );

        return $paths;
    }

    /**
     * The `$seen` de-duplication only ever matters ACROSS chunks, and until now no
     * fixture had two.
     *
     * `PathScopeCondition::chunks()` splits a scope at 200 entries, and nested scopes in
     * ONE chunk are OR-branches of a single predicate, so the row arrives once from
     * SQLite and the PHP-side `$seen` map never fires.
     * `testFolderLookupDeduplicatesAFileCoveredByTwoNestedFolders` above therefore proves
     * the SQL, not the map, which is why every mutation of the map escaped
     * (`:1888` LogicalOr, `:1891` TrueValue). Straddle the chunk boundary and the second
     * statement really does re-deliver the row.
     */
    public function testFolderStreamDeduplicatesARowThatTwoDIFFERENTChunksBothMatch(): void
    {
        $db = $this->freshDb();
        $show = $this->tempDir . '/Show';
        $season = $show . '/Season 01';
        $itemId = $this->seedChain($db, $show);
        $this->insertFile($db, $itemId, $season . '/ep.mkv', size: 1, mtime: 1);

        self::assertSame([$season . '/ep.mkv'], $this->streamFolderPaths($this->straddlingScope($show, $season)));
    }

    /**
     * A callback that refuses stops the whole stream, not just the chunk it is in.
     *
     * `if ($stopped) { break; }` (`:1910` IfNegation, `:1911` Break_) and the flag that
     * drives it (`:1880`/`:1894` FalseValue/TrueValue) are dead code inside a single
     * chunk, because `fetchUntil` has already stopped that statement. The caller's
     * contract, "return false to stop", is what the track editor's oversized-folder
     * guard relies on, and it is a per-stream promise, not a per-statement one.
     */
    public function testFolderStreamStopsEveryREMAININGChunkNotJustTheOneItRefusedIn(): void
    {
        $db = $this->freshDb();
        $show = $this->tempDir . '/Show';
        $season = $show . '/Season 01';
        $itemId = $this->seedChain($db, $show);
        $this->insertFile($db, $itemId, $season . '/ep.mkv', size: 1, mtime: 1);

        $seen = 0;
        $ok = $this->scopeRepo()->streamLiveFilesByFolderPaths(
            $this->straddlingScope($show, $season),
            static function (int $id, string $path) use (&$seen): bool {
                $seen++;

                return false;
            },
        );

        self::assertTrue($ok, 'A caller-requested stop is not a read failure.');
        self::assertSame(1, $seen, 'The refusal ends the stream, second chunk included.');
    }

    /** An empty scope is "nothing to stream", reported as success rather than a read failure. */
    public function testFolderStreamReportsSuccessForAnEmptyScopeWithoutCallingBack(): void
    {
        $this->freshDb();

        $called = false;
        $ok = $this->scopeRepo()->streamLiveFilesByFolderPaths(
            ['  '],
            static function (int $id, string $path) use (&$called): bool {
                $called = true;

                return true;
            },
        );

        self::assertTrue($ok);
        self::assertFalse($called, 'No scope, no rows — and no callback.');
    }

    /**
     * A scope list that spans two chunks, with `$season` in the first and its parent
     * `$show` in the last, so exactly one row matches both statements.
     *
     * @return list<string>
     */
    private function straddlingScope(string $show, string $season): array
    {
        $scope = [$season];
        for ($i = 0; $i < SettingsRegistry::PATH_SCOPE_CHUNK_MAX_ENTRIES; $i++) {
            $scope[] = $this->tempDir . sprintf('/Filler %03d', $i);
        }
        $scope[] = $show;

        return $scope;
    }

    // The query PLAN of this lookup. The half of the fix that a correct result
    // set cannot prove. Is pinned by MediaFilesScopeQueryPlanTest alongside the
    // other path-scoped statements.

    // collectFileIdsUnderPath: guard + all-states reach

    public function testCollectFileIdsUnderPathRefusesAnEmptyPath(): void
    {
        // Build the real schema and seed a row: without the guard the blank-path query would
        // run and succeed-empty, so only the guard itself can turn a blank path into a failure.
        // (A missing-table error would mask the guard. Hence a migrated DB, not a bare one.)
        $db = $this->freshDb();
        $itemId = $this->seedChain($db, $this->tempDir . '/Guard');
        $this->insertFile($db, $itemId, $this->tempDir . '/Guard/x.mkv', size: 1, mtime: 1);

        // A blank path must never be treated as "everything".
        $result = $this->removalRepo()->collectFileIdsUnderPath('   ');

        self::assertTrue($result->isFailure());
    }

    public function testCollectFileIdsUnderPathReturnsLiveAndDeletedRowsUnderThePath(): void
    {
        $db = $this->freshDb();
        $base = $this->tempDir . '/Lib';
        $itemId = $this->seedChain($db, $base);

        $under = $this->insertFile($db, $itemId, $base . '/a/one.mkv', size: 1, mtime: 1);
        $deletedUnder = $this->insertFile($db, $itemId, $base . '/b/two.mkv', size: 1, mtime: 1, deletedAt: $this->now, reason: 'x');
        $exact = $this->insertFile($db, $itemId, $base, size: 1, mtime: 1); // the path itself
        $outside = $this->insertFile($db, $itemId, $this->tempDir . '/Other/three.mkv', size: 1, mtime: 1);

        $result = $this->removalRepo()->collectFileIdsUnderPath($base);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        /** @var list<int> $ids */
        $ids = $result->getValue();
        sort($ids);
        $expected = [$under, $deletedUnder, $exact];
        sort($expected);
        self::assertSame($expected, $ids, 'all-states: soft-deleted rows under the path are included; outside rows are not');
        self::assertNotContains($outside, $ids);
    }

    // deleteFilesByIds: empty no-op vs hard delete

    public function testDeleteFilesByIdsIsANoOpSuccessForEmptyInput(): void
    {
        $result = $this->removalRepo()->deleteFilesByIds([]);

        self::assertTrue($result->isSuccess());
        self::assertSame(0, $result->getValue());
    }

    public function testDeleteFilesByIdsHardDeletesRows(): void
    {
        $db = $this->freshDb();
        $itemId = $this->seedChain($db, $this->tempDir . '/HD');
        $a = $this->insertFile($db, $itemId, $this->tempDir . '/HD/a.mkv', size: 1, mtime: 1);
        $b = $this->insertFile($db, $itemId, $this->tempDir . '/HD/b.mkv', size: 1, mtime: 1);

        $result = $this->removalRepo()->deleteFilesByIds([$a]);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(1, $result->getValue());

        // The row is gone for good (not merely soft-deleted): a COUNT sees only b.
        self::assertSame(0, $this->countWhere($db, "id = {$a}"));
        self::assertSame(1, $this->countWhere($db, "id = {$b}"));
    }

    /**
     * A hard delete takes each row's trash pointer with it, in the same chunk loop.
     *
     * `media_file_trash_entries.media_file_id` carries an enforced FK with no `ON DELETE
     * CASCADE`, so a pointer left behind does not leak a row. It aborts the whole purge
     * transaction. Every mutation of the pointer statement's binding loop escaped
     * (`:1353` Foreach_, `:1354` MethodCallRemoval/Plus/DecrementInteger): each leaves
     * the DELETE matching nothing, and the very next statement then fails on the FK. And
     * a purge takes in already soft-deleted rows, which is exactly the population that
     * has pointers at all.
     */
    public function testHardDeleteLeavesTheTrashEntryOfTheRow(): void
    {
        $db = $this->freshDb();
        self::assertSame(1, $this->intCell($db, 'SELECT * FROM pragma_foreign_keys'), 'The FK is what makes this a contract.');
        $itemId = $this->seedChain($db, $this->tempDir . '/HD');
        $purged = $this->insertFile($db, $itemId, $this->tempDir . '/HD/purged.mkv', size: 1, mtime: 1, deletedAt: $this->now, reason: 'trashed');
        $kept = $this->insertFile($db, $itemId, $this->tempDir . '/HD/kept.mkv', size: 1, mtime: 1, deletedAt: $this->now, reason: 'trashed');
        foreach ([$purged, $kept] as $id) {
            $db->exec(
                "INSERT INTO media_file_trash_entries (media_file_id, trashed_path)
                 VALUES ({$id}, '/trash/{$id}.mkv')",
            );
        }

        $result = $this->removalRepo()->deleteFilesByIds([$purged]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(1, $result->getValue());
        self::assertSame(1, $this->intCell($db, "SELECT COUNT(*) FROM media_file_trash_entries WHERE media_file_id = {$purged}"), 'The copy stays listed after its row goes.');
        self::assertSame(1, $this->intCell($db, "SELECT COUNT(*) FROM media_file_trash_entries WHERE media_file_id = {$kept}"), 'Another row\'s pointer is untouched.');
        self::assertSame(0, $this->countWhere($db, "id = {$purged}"));
        self::assertSame(1, $this->countWhere($db, "id = {$kept}"));
    }

    /**
     * The rows-affected count is summed across chunks rather than overwritten.
     *
     * `array_chunk($ids, 500)` with `$total += changes()` reports the truth only past
     * 500 ids; below it, `=` (`:1382` Assignment) is indistinguishable. A purge of a
     * whole library runs into six figures, and this number is what it reports.
     */
    public function testHardDeleteCountsEveryChunkPastTheFiveHundredIdCeiling(): void
    {
        $db = $this->freshDb();
        $itemId = $this->seedChain($db, $this->tempDir . '/Bulk');
        $ids = [];
        for ($i = 0; $i < 501; $i++) {
            $ids[] = $this->insertFile($db, $itemId, $this->tempDir . '/Bulk/' . $i . '.mkv', size: 1, mtime: 1);
        }

        $result = $this->removalRepo()->deleteFilesByIds($ids);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(501, $result->getValue(), 'Both chunks count.');
        self::assertSame(0, $this->intCell($db, 'SELECT COUNT(*) FROM media_files'));
    }

    // insertMediaFile: library resolution by path

    public function testInsertMediaFileResolvesLibraryIdFromLibraryPaths(): void
    {
        $db = $this->freshDb();
        $libRoot = $this->tempDir . '/Movies';
        $libraryId = $this->seedLibrary($db, 'Movies', $libRoot);
        $itemId = $this->seedChain($db, $libRoot);

        $insidePath = $libRoot . '/Film (2020)/Film.mkv';
        $insideId = self::assertSucceeded($this->lifecycleRepo()->insertMediaFile($itemId, $insidePath, 'Film.mkv', 'mkv', 100, null, 1_748_000_000, $this->now));
        self::assertGreaterThan(0, $insideId);
        self::assertSame($libraryId, $this->intCell($db, "SELECT library_id FROM media_files WHERE id = {$insideId}"));

        // A file outside every library path resolves to NULL library_id.
        $outsideId = self::assertSucceeded($this->lifecycleRepo()->insertMediaFile($itemId, $this->tempDir . '/Elsewhere/x.mkv', 'x.mkv', 'mkv', 100, null, 1_748_000_000, $this->now));
        self::assertGreaterThan(0, $outsideId);
        $rawLib = $db->querySingle("SELECT library_id FROM media_files WHERE id = {$outsideId}");
        self::assertNull($rawLib, 'a path under no library path stores a NULL library_id');
    }

    // Move/rename candidates: every match, oldest first

    /**
     * A content signature is not a key. Identical bytes live at several paths (every
     * zero-byte file in a library shares one edge hash and size). The lookup must hand the
     * caller the whole equivalence class, oldest id first, so it can pick the member that
     * actually vanished from disk rather than whichever row the index happened to yield.
     * Soft-deleted rows stay out of it: they are not a source anything can move from.
     */
    public function testEdgeHashCandidatesReturnEveryLiveMatchOldestFirstAndSkipDeletedRows(): void
    {
        $db = $this->freshDb();
        $dir = $this->tempDir . '/Edge';
        $itemId = $this->seedChain($db, $dir);
        $hash = str_repeat("\x01", 16);

        $second = $this->insertFile($db, $itemId, $dir . '/b.txt', size: 0, mtime: 10, edgeHash: $hash);
        $first = $this->insertFile($db, $itemId, $dir . '/a.txt', size: 0, mtime: 20, edgeHash: $hash);
        $this->insertFile($db, $itemId, $dir . '/gone.txt', size: 0, mtime: 30, edgeHash: $hash, deletedAt: $this->now, reason: 'missing');
        // Same hash, different size. A different signature, never a candidate.
        $this->insertFile($db, $itemId, $dir . '/big.txt', size: 9, mtime: 40, edgeHash: $hash);

        $rows = $this->repo()->findLiveFileCandidatesByEdgeHashAndSize($hash, 0)->getValue();

        self::assertSame(
            [$second, $first],
            array_map(static fn(array $row): int => Cast::toInt($row['media_file_id']), $rows),
            'every live row with the signature, in ascending id order',
        );

        self::assertSame([], $this->repo()->findLiveFileCandidatesByEdgeHashAndSize(str_repeat("\x02", 16), 0)->getValue());
    }

    // findMediaFileById: the id guard + typed read

    public function testFindMediaFileByIdGuardsNonPositiveIdsAndReadsTypedRow(): void
    {
        $db = $this->freshDb();
        $dir = $this->tempDir . '/ById';
        $itemId = $this->seedChain($db, $dir);
        $path = $dir . '/z.mkv';
        $fileId = $this->insertFile($db, $itemId, $path, size: 1, mtime: 1);

        // Guard: a non-positive id never hits the database.
        self::assertNull($this->repo()->findMediaFileById(0)->getValue());

        $row = $this->repo()->findMediaFileById($fileId)->getValue();
        self::assertIsArray($row);
        self::assertSame($fileId, $row['id']);
        self::assertSame($itemId, $row['media_item_id']);
        self::assertSame($path, $row['file_path']);
        self::assertNull($row['deleted_at']);
    }

    public function testFindLiveFilePathsByIdsBatchesIdsAndOmitsDeletedRows(): void
    {
        $db = $this->freshDb();
        $dir = $this->tempDir . '/BatchPaths';
        $itemId = $this->seedChain($db, $dir);
        $firstPath = $dir . '/first.mkv';
        $secondPath = $dir . '/second.mkv';
        $deletedPath = $dir . '/deleted.mkv';
        $firstId = $this->insertFile($db, $itemId, $firstPath, size: 1, mtime: 1);
        $secondId = $this->insertFile($db, $itemId, $secondPath, size: 2, mtime: 2);
        $deletedId = $this->insertFile(
            $db,
            $itemId,
            $deletedPath,
            size: 3,
            mtime: 3,
            deletedAt: $this->now,
            reason: 'missing',
        );

        self::assertSame(
            [$firstId => $firstPath, $secondId => $secondPath],
            self::assertSucceeded($this->repo()->findLiveFilePathsByIds([$firstId, $secondId, $deletedId, 999_999])),
        );
        self::assertSame([], self::assertSucceeded($this->repo()->findLiveFilePathsByIds([])));
    }

    /**
     * A read the database did not answer is a failure, never "no such file" or an empty map,
     * because each caller would then say the library no longer holds a file it holds.
     */
    public function testAFailedReadByIdIsADatabaseFailureAndNotAMissingFile(): void
    {
        $repo = $this->unreadableMediaFiles($this->tempDir);

        $one = $repo->findFileById(1);
        $paths = $repo->findLiveFilePathsByIds([1, 2]);

        self::assertSame(
            [[ResultStatus::Failure, ResultSubtype::DatabaseFailure], [ResultStatus::Failure, ResultSubtype::DatabaseFailure]],
            [[$one->getStatus(), $one->getSubtype()], [$paths->getStatus(), $paths->getSubtype()]],
        );
    }

    /**
     * A read by path the database did not answer is its failure, so no caller can take it for a
     * path that no row lists.
     */
    public function testAFailedReadByPathIsADatabaseFailureAndNotAMissingFile(): void
    {
        $repo = $this->unreadableMediaFiles($this->tempDir);

        $live = $repo->findLiveFileByPath($this->tempDir . '/Show/a.mkv');
        $identity = $repo->findMediaFileIdentityByPath($this->tempDir . '/Show/a.mkv');

        self::assertSame(
            [[ResultStatus::Failure, ResultSubtype::DatabaseFailure], [ResultStatus::Failure, ResultSubtype::DatabaseFailure]],
            [[$live->getStatus(), $live->getSubtype()], [$identity->getStatus(), $identity->getSubtype()]],
        );
    }

    public function testAPathNoRowListsIsASuccessWithNoRow(): void
    {
        $this->freshDb();

        self::assertSame(
            [null, null],
            [self::assertSucceeded($this->repo()->findLiveFileByPath('/nowhere.mkv')), self::assertSucceeded($this->repo()->findMediaFileIdentityByPath('/nowhere.mkv'))],
        );
    }

    /**
     * Another program that holds the database's write lock with a change it has not committed
     * does not make a read by path fail or wait, because a reader sees the committed rows, so a
     * busy database never stops a task through these reads.
     */
    public function testAReadByPathAnswersAtOnceWhileAnotherConnectionHoldsTheWriteLock(): void
    {
        $db = $this->freshDb();
        $itemId = $this->seedChain($db, $this->tempDir . '/Show');
        $path = $this->tempDir . '/Show/a.mkv';
        $fileId = $this->insertFile($db, $itemId, $path, 10, 100);
        $holder = new \SQLite3($this->tempDir . '/' . MainDatabase::DEFAULT_FILE_NAME);
        $holder->busyTimeout(0);
        self::assertTrue($holder->exec('BEGIN IMMEDIATE'));
        self::assertTrue($holder->exec("UPDATE media_files SET deleted_at = '2026-01-01 00:00:00' WHERE id = " . $fileId));

        try {
            $repo = $this->repo();
            $started = hrtime(true);
            $live = $repo->findLiveFileByPath($path);
            $identity = $repo->findMediaFileIdentityByPath($path);
            $seconds = (hrtime(true) - $started) / 1e9;
        } finally {
            $holder->exec('ROLLBACK');
            $holder->close();
        }

        $read = self::assertSucceeded($identity);
        self::assertSame(
            [$fileId, $fileId, $itemId, null, true],
            [Cast::toInt(self::assertSucceeded($live)['media_file_id'] ?? null), $read['id'] ?? null, $read['media_item_id'] ?? null, $read['deleted_at'] ?? null, $seconds < 1.0],
            sprintf('The reads took %.3f s.', $seconds),
        );
    }

    public function testAMissingFileIsASuccessWithNoRow(): void
    {
        $this->freshDb();

        self::assertNull(self::assertSucceeded($this->repo()->findFileById(999_999)));
    }

    public function testFindLiveFileIdsByTitleIdsReadsEveryChunkAndOmitsDeletedRows(): void
    {
        $db = $this->freshDb();
        $titleCount = SettingsRegistry::METADATA_MERGE_CHUNK + 5;
        $titleIds = [];
        $expected = [];
        $db->exec('BEGIN');
        for ($n = 0; $n < $titleCount; $n++) {
            $dir = $this->tempDir . '/Title' . $n;
            $itemId = $this->seedChain($db, $dir);
            $titleIds[] = $this->titleIdOfItem($db, $itemId);
            $expected[] = $this->insertFile($db, $itemId, $dir . '/live.mkv', size: 1, mtime: 1);
            $this->insertFile($db, $itemId, $dir . '/gone.mkv', size: 2, mtime: 2, deletedAt: $this->now, reason: 'missing');
        }
        $db->exec('COMMIT');

        // The last title sits in the second chunk, and a repeated id is read once.
        $requested = array_reverse($titleIds);
        $requested[] = $titleIds[0];
        self::assertSame($expected, $this->repo()->findLiveFileIdsByTitleIds($requested)->getValue());
        self::assertSame([], $this->repo()->findLiveFileIdsByTitleIds([])->getValue());
    }

    /**
     * A read that fails in its second chunk fails the whole answer, because a list without that
     * chunk's files reads as titles that hold no file, and the Delete dialog would leave them out.
     */
    public function testFindLiveFileIdsByTitleIdsFailsWhenAChunkFails(): void
    {
        $db = $this->freshDb();
        $titleIds = [];
        $db->exec('BEGIN');
        for ($n = 0; $n < SettingsRegistry::METADATA_MERGE_CHUNK + 1; $n++) {
            $dir = $this->tempDir . '/Title' . $n;
            $itemId = $this->seedChain($db, $dir);
            $titleIds[] = $this->titleIdOfItem($db, $itemId);
            $this->insertFile($db, $itemId, $dir . '/live.mkv', size: 1, mtime: 1);
        }
        $db->exec('COMMIT');
        $this->failDeletedAtForTitle($db, $titleIds[SettingsRegistry::METADATA_MERGE_CHUNK]);

        $read = $this->repo()->findLiveFileIdsByTitleIds($titleIds);

        self::assertTrue($read->isFailure(), $read->getMessage());
        self::assertCount(1, $this->repo()->findLiveFileIdsByTitleIds([$titleIds[0]])->getValue());
    }

    /** The episode and season reads a scan announces its changed rows through fail the same way. */
    public function testFindLiveFileIdsByEntryAndVolumeIdsFailRatherThanAnswerNoFile(): void
    {
        $db = $this->freshDb();
        $dir = $this->tempDir . '/Show';
        $item = $this->seedChain($db, $dir);
        $this->linkEntry($db, $item, 1, 1, 1);
        $this->insertFile($db, $item, $dir . '/s01e01.mkv', size: 1, mtime: 1);
        $season = Cast::toInt($db->querySingle('SELECT id FROM media_volumes WHERE number = 1'));
        $this->failDeletedAtForTitle($db, $this->titleIdOfItem($db, $item));

        self::assertTrue($this->repo()->findLiveFileIdsByEntryIds([1])->isFailure());
        self::assertTrue($this->repo()->findLiveFileIdsByVolumeIds([$season])->isFailure());
    }

    /**
     * Puts a view in place of media_files whose deleted_at raises an integer overflow on the rows
     * of one title, so a read that reaches them fails and every other read answers.
     */
    private function failDeletedAtForTitle(SqliteConnection $db, int $titleId): void
    {
        $columns = [];
        $info = $db->query('PRAGMA table_info(media_files)');
        self::assertNotFalse($info);
        while (is_array($row = $info->fetchArray(SQLITE3_ASSOC))) {
            $name = Cast::toString($row['name'] ?? '');
            $columns[] = $name === 'deleted_at'
                ? 'CASE WHEN media_item_id IN (SELECT id FROM media_items WHERE media_title_id = ' . $titleId . ') THEN abs(-9223372036854775807 - 1) ELSE deleted_at END AS deleted_at'
                : $name;
        }
        self::assertTrue($db->exec('PRAGMA foreign_keys = OFF'));
        self::assertTrue($db->exec('PRAGMA legacy_alter_table = ON'));
        self::assertTrue($db->exec('ALTER TABLE media_files RENAME TO media_files_real'));
        self::assertTrue($db->exec('CREATE VIEW media_files AS SELECT ' . implode(', ', $columns) . ' FROM media_files_real'));
    }

    /** A changed episode or season reaches the live files that show it, and no other file of its title. */
    public function testFindLiveFileIdsByEntryAndVolumeIdsFollowTheItemsThatSitThere(): void
    {
        $db = $this->freshDb();
        $dir = $this->tempDir . '/Show';
        $first = $this->seedChain($db, $dir);
        $titleId = $this->titleIdOfItem($db, $first);
        $db->exec("INSERT INTO media_items (media_title_id, created_at, updated_at) VALUES ({$titleId}, '{$this->now}', '{$this->now}')");
        $second = (int) $db->lastInsertRowID();
        // The first item holds episodes 1 and 2 of season 1, and the second one season 2's.
        $this->linkEntry($db, $first, 1, 1, 1);
        $this->linkEntry($db, $first, 1, 2, 2);
        $this->linkEntry($db, $second, 2, 1, 1);
        $live = $this->insertFile($db, $first, $dir . '/s01e01e02.mkv', size: 1, mtime: 1);
        $this->insertFile($db, $first, $dir . '/gone.mkv', size: 2, mtime: 2, deletedAt: $this->now, reason: 'missing');
        $other = $this->insertFile($db, $second, $dir . '/s02e01.mkv', size: 3, mtime: 3);
        $entries = [1, 2, 3];
        $seasons = [
            Cast::toInt($db->querySingle('SELECT id FROM media_volumes WHERE number = 1')),
            Cast::toInt($db->querySingle('SELECT id FROM media_volumes WHERE number = 2')),
        ];

        $repo = $this->repo();
        self::assertSame([$live], $repo->findLiveFileIdsByEntryIds([$entries[0], $entries[1]])->getValue());
        self::assertSame([$other], $repo->findLiveFileIdsByEntryIds([$entries[2]])->getValue());
        self::assertSame([$live], $repo->findLiveFileIdsByVolumeIds([$seasons[0]])->getValue());
        self::assertSame([$live, $other], $repo->findLiveFileIdsByVolumeIds([$seasons[1], $seasons[0]])->getValue());
        self::assertSame([], $repo->findLiveFileIdsByEntryIds([])->getValue());
        self::assertSame([], $repo->findLiveFileIdsByVolumeIds([])->getValue());
    }

    public function testFindFilePathsByIdsKeepsDeletedRowsAndDropsAnEmptyPath(): void
    {
        $db = $this->freshDb();
        $dir = $this->tempDir . '/AnyPaths';
        $itemId = $this->seedChain($db, $dir);
        $livePath = $dir . '/live.mkv';
        $deletedPath = $dir . '/deleted.mkv';
        $liveId = $this->insertFile($db, $itemId, $livePath, size: 1, mtime: 1);
        $deletedId = $this->insertFile($db, $itemId, $deletedPath, size: 2, mtime: 2, deletedAt: $this->now, reason: 'missing');
        // A row with no stored path is dropped rather than passed on as an empty string. A
        // task launch hands the list to per-path locking, and '' names the working directory.
        $emptyId = $this->insertFile($db, $itemId, '', size: 3, mtime: 3, ext: 'mkv');

        self::assertSame(
            [$liveId => $livePath, $deletedId => $deletedPath],
            $this->repo()->findFilePathsByIds([$liveId, 999_999, $deletedId, $emptyId])->getValue(),
        );
    }

    /** A failed read is a failure, because a task launch would otherwise read the files as gone. */
    public function testFindFilePathsByIdsFailsRatherThanAnswerNoFile(): void
    {
        $db = $this->freshDb();
        $itemId = $this->seedChain($db, $this->tempDir . '/Show');
        $fileId = $this->insertFile($db, $itemId, $this->tempDir . '/Show/e1.mkv', size: 1, mtime: 1);
        self::assertTrue($db->exec('ALTER TABLE media_files RENAME TO media_files_gone'));

        self::assertTrue($this->repo()->findFilePathsByIds([$fileId])->isFailure());
        self::assertTrue($this->repo()->findLiveFilePathsByIds([$fileId])->isFailure());
    }

    public function testFindFilePathsByIdsAnswersNoIdsWithAnEmptyMap(): void
    {
        self::assertSame([], $this->repo()->findFilePathsByIds([])->getValue());
    }

    // tryRestoreDeletedFile: restore + the two guards

    public function testTryRestoreDeletedFileRestoresA4WayMatch(): void
    {
        $db = $this->freshDb();
        $dir = $this->tempDir . '/Restore';
        $itemId = $this->seedChain($db, $dir);
        $path = $dir . '/come-back.mkv';
        $hash = 'EDGEHASH1';
        $deletedId = $this->insertFile($db, $itemId, $path, size: 700, mtime: 1_750_000_000, edgeHash: $hash, deletedAt: $this->now, reason: 'missing');

        $restoredId = $this->lifecycleRepo()->tryRestoreDeletedFile($path, 700, 1_750_000_000, $hash)->getValue();

        self::assertSame($deletedId, $restoredId);
        // The row is live again with the restore reason.
        self::assertNull($db->querySingle("SELECT deleted_at FROM media_files WHERE id = {$deletedId}"));
        self::assertSame('restored_from_missing', $db->querySingle("SELECT deleted_reason FROM media_files WHERE id = {$deletedId}"));
    }

    /**
     * The affinity recompute passes over deleted rows, so a row deleted before its library path
     * was added resolves its library on restore rather than coming back with none.
     */
    public function testTryRestoreDeletedFileResolvesTheLibraryOfItsPath(): void
    {
        $db = $this->freshDb();
        $dir = $this->tempDir . '/Restore';
        $itemId = $this->seedChain($db, $dir);
        $path = $dir . '/come-back.mkv';
        $deletedId = $this->insertFile($db, $itemId, $path, size: 700, mtime: 1_750_000_000, edgeHash: 'EDGEHASH1', deletedAt: $this->now, reason: 'missing');
        $libraryId = $this->seedLibrary($db, 'Restore', $dir);

        self::assertSame($deletedId, $this->lifecycleRepo()->tryRestoreDeletedFile($path, 700, 1_750_000_000, 'EDGEHASH1')->getValue());

        self::assertSame($libraryId, $this->intCell($db, "SELECT library_id FROM media_files WHERE id = {$deletedId}"));
    }

    public function testTryRestoreDeletedFileDoesNotRestoreWhenALiveRowAlreadyExists(): void
    {
        $db = $this->freshDb();
        $dir = $this->tempDir . '/Dup';
        $itemId = $this->seedChain($db, $dir);
        $path = $dir . '/dup.mkv';
        $hash = 'EDGEHASH2';
        // Both a deleted row AND a live row for the same path exist; restoring would create a
        // duplicate live file_path, so it must be refused.
        $this->insertFile($db, $itemId, $path, size: 800, mtime: 1_751_000_000, edgeHash: $hash, deletedAt: $this->now, reason: 'missing');
        $liveId = $this->insertFile($db, $itemId, $path, size: 800, mtime: 1_751_000_000, edgeHash: $hash);

        $result = $this->lifecycleRepo()->tryRestoreDeletedFile($path, 800, 1_751_000_000, $hash)->getValue();

        self::assertNull($result, 'restore is skipped when a live row already holds the path');
        // Exactly one live row remains (the pre-existing one), untouched.
        self::assertSame(1, $this->countWhere($db, "file_path = '{$path}' AND deleted_at IS NULL"));
    }

    public function testTryRestoreDeletedFileWillNotRestoreAFileReplacedByATaskRun(): void
    {
        $db = $this->freshDb();
        $dir = $this->tempDir . '/Replaced';
        $itemId = $this->seedChain($db, $dir);
        $path = $dir . '/old.mkv';
        $hash = 'EDGEHASH3';
        $deletedId = $this->insertFile($db, $itemId, $path, size: 900, mtime: 1_752_000_000, edgeHash: $hash, deletedAt: $this->now, reason: 'replaced');
        $replacementId = $this->insertFile($db, $itemId, $dir . '/new.mkv', size: 800, mtime: 1_752_000_100);
        // History says a task produced a replacement for this file. Restoring would resurrect
        // superseded content, so it is blocked.
        self::assertTrue($db->exec(
            "INSERT INTO media_file_events (media_file_id, new_media_file_id, kind, created_at)
             VALUES ({$deletedId}, {$replacementId}, 'replaced', '{$this->now}')",
        ), $db->lastErrorMsg());

        $result = $this->lifecycleRepo()->tryRestoreDeletedFile($path, 900, 1_752_000_000, $hash)->getValue();

        self::assertNull($result, 'a file replaced by a task run is never auto-restored');
        self::assertNotNull($db->querySingle("SELECT deleted_at FROM media_files WHERE id = {$deletedId}"), 'the row stays soft-deleted');
    }

    // findLiveFilesByPathPrefix + countLiveFilesByPathPrefix

    public function testPrefixIdentityMapScopesExactlyAndMatchesThePerFileLookupRow(): void
    {
        $db = $this->freshDb();
        $dir = $this->tempDir . '/Scope';
        $itemId = $this->seedChain($db, $dir);

        $inside = $dir . '/S01/one.mkv';
        $this->insertFile($db, $itemId, $inside, size: 11, mtime: 100);
        // Soft-deleted rows under the directory are not live and must not appear.
        $this->insertFile($db, $itemId, $dir . '/S01/gone.mkv', size: 12, mtime: 101, deletedAt: $this->now, reason: 'x');
        // '/Scope-Extended' shares the raw string prefix but is NOT under the
        // directory. The half-open range bound must exclude it.
        $this->insertFile($db, $itemId, $dir . '-Extended/two.mkv', size: 13, mtime: 102);
        $this->insertFile($db, $itemId, $this->tempDir . '/Other/three.mkv', size: 14, mtime: 103);

        $repo = $this->repo();
        $scopeRepo = $this->scopeRepo();

        $countResult = $scopeRepo->countLiveFilesByPathPrefix($dir);
        self::assertTrue($countResult->isSuccess(), $countResult->getMessage());
        self::assertSame(1, $countResult->getValue());

        $mapResult = $scopeRepo->findLiveFilesByPathPrefix($dir);
        self::assertTrue($mapResult->isSuccess(), $mapResult->getMessage());
        $map = $mapResult->getValue();
        self::assertSame([$inside], array_keys($map));
        // Shape equivalence: a map row must be identical to what the per-file
        // lookup returns, so the prefetch can never drift from findLiveFileByPath().
        self::assertSame($repo->findLiveFileByPath($inside)->getValue(), $map[$inside]);
    }

    public function testPrefixIdentityMapAcceptsATrailingSlashDirectory(): void
    {
        $db = $this->freshDb();
        $dir = $this->tempDir . '/Slash';
        $itemId = $this->seedChain($db, $dir);
        $inside = $dir . '/ep.mkv';
        $this->insertFile($db, $itemId, $inside, size: 1, mtime: 1);

        $scopeRepo = $this->scopeRepo();

        $countResult = $scopeRepo->countLiveFilesByPathPrefix($dir . '/');
        self::assertTrue($countResult->isSuccess());
        self::assertSame(1, $countResult->getValue());

        $mapResult = $scopeRepo->findLiveFilesByPathPrefix($dir . '/');
        self::assertTrue($mapResult->isSuccess());
        self::assertSame([$inside], array_keys($mapResult->getValue()));
    }

    // findLiveFileByPath: the spelling a task hands back

    /**
     * A Windows rename joins the new name with a backslash, and the insert stores the path
     * normalized. A lookup by the task's own spelling that missed the row made the registrar
     * insert a second live row for the same file.
     */
    public function testARowInsertedUnderABackslashedPathIsFoundByTheSameSpelling(): void
    {
        $db = $this->freshDb();
        $dir = $this->tempDir . '/Renamed';
        $itemId = $this->seedChain($db, $dir);
        $taskSpelling = $dir . '\\Film [renamed].mkv';

        $insertedId = self::assertSucceeded($this->lifecycleRepo()->insertMediaFile($itemId, $taskSpelling, 'Film [renamed].mkv', 'mkv', 3, null, 1_000, $this->now));
        $found = $this->repo()->findLiveFileByPath($taskSpelling)->getValue();

        self::assertNotNull($found);
        self::assertSame($insertedId, Cast::toInt($found['media_file_id']));
        self::assertSame(PathNormalizer::normalize($taskSpelling), $found['file_path']);
    }

    // replaceProcessedFile: frozen-id lineage vs a concurrent scan

    public function testRegisterProducedFileReplacesTrackedSidecarWithoutDuplicatingLivePath(): void
    {
        $db = $this->freshDb();
        $directory = $this->tempDir . '/Extracted';
        mkdir($directory, 0777, true);
        $itemId = $this->seedChain($db, $directory);
        $sourcePath = PathNormalizer::normalize($directory . '/Movie.mkv');
        $sidecarPath = PathNormalizer::normalize($directory . '/Movie.en.srt');
        $sourceId = $this->insertFile($db, $itemId, $sourcePath, size: 100, mtime: 1_000);
        $oldSidecarId = $this->insertFile($db, $itemId, $sidecarPath, size: 50, mtime: 1_000);
        file_put_contents($sidecarPath, 'new subtitle');

        $result = $this->lifecycleRepo()->registerProducedFile($sourceId, $sidecarPath, $this->now, null);

        self::assertTrue($result->isSuccess());
        $newId = $result->getValue()['new_media_file_id'];
        self::assertGreaterThan($oldSidecarId, $newId);
        self::assertSame(1, $this->countWhere($db, "file_path = '{$sidecarPath}' AND deleted_at IS NULL"));
        self::assertSame(1, $this->countWhere($db, "id = {$oldSidecarId} AND deleted_reason = 'processed'"));
        self::assertSame(1, $this->countWhere($db, "id = {$sourceId} AND deleted_at IS NULL"));
    }

    public function testReplaceProcessedFileStillRecordsLineageWhenTheFrozenIdWasSoftDeleted(): void
    {
        $db = $this->freshDb();
        $dir = $this->tempDir . '/Race';
        mkdir($dir, 0777, true);
        $itemId = $this->seedChain($db, $dir);

        $originalPath = PathNormalizer::normalize($dir . '/Episode.mkv');
        $newPath = PathNormalizer::normalize($dir . '/Episode [CMv1].mkv');
        $oldId = $this->insertFile($db, $itemId, $originalPath, size: 100, mtime: 1_000);
        // Scan raced the install swap: original left the folder, scan marked it Missing.
        $db->exec(
            "UPDATE media_files SET deleted_at = '{$this->now}', deleted_reason = 'missing' WHERE id = {$oldId}",
        );
        file_put_contents($newPath, 'installed');

        $result = $this->lifecycleRepo()->replaceProcessedFile(
            $originalPath,
            $newPath,
            'processed',
            $this->now,
            null,
            $oldId,
            $dir . '/trash/Episode.mkv',
        );

        self::assertIsArray($result);
        self::assertSame($oldId, $result['old_media_file_id']);
        $newId = Cast::toInt($result['new_media_file_id'] ?? null);
        self::assertGreaterThan($oldId, $newId);
        self::assertSame($newPath, $result['file_path']);
        self::assertSame(1, $this->countWhere($db, "id = {$oldId} AND deleted_at IS NOT NULL"));
        self::assertSame(1, $this->countWhere($db, "id = {$newId} AND deleted_at IS NULL"));
    }

    /**
     * The file a scan marked missing during the install was replaced, so its row says so, and a
     * title dated by its files keeps the original's date rather than the day of the rewrite.
     */
    public function testReplaceProcessedFileRelabelsTheOriginalAScanMarkedMissing(): void
    {
        $db = $this->freshDb();
        $dir = $this->tempDir . '/RaceDate';
        mkdir($dir, 0777, true);
        $itemId = $this->seedChain($db, $dir);
        $originalPath = PathNormalizer::normalize($dir . '/Episode.mkv');
        $newPath = PathNormalizer::normalize($dir . '/Episode [CMv1].mkv');
        $arrived = 1_600_000_000;
        $oldId = $this->insertFile($db, $itemId, $originalPath, size: 100, mtime: $arrived);
        $titleDate = "SELECT mt.added_at FROM media_titles mt JOIN media_items mi ON mi.media_title_id = mt.id WHERE mi.id = {$itemId}";
        self::assertSame($arrived, $db->querySingle($titleDate));
        $db->exec("UPDATE media_files SET deleted_at = 'earlier', deleted_reason = 'missing' WHERE id = {$oldId}");
        self::assertNull($db->querySingle($titleDate));
        file_put_contents($newPath, 'installed');

        $result = $this->lifecycleRepo()->replaceProcessedFile($originalPath, $newPath, DeleteReason::PROCESSED, $this->now, null, $oldId);

        self::assertIsArray($result);
        self::assertSame(1, $this->countWhere($db, "id = {$oldId} AND deleted_at = 'earlier' AND deleted_reason = 'processed'"));
        self::assertSame($arrived, $db->querySingle($titleDate));
    }

    public function testReplaceProcessedFileReusesALiveRowTheScanAlreadyRegisteredAtTheNewPath(): void
    {
        $db = $this->freshDb();
        $dir = $this->tempDir . '/Reuse';
        mkdir($dir, 0777, true);
        $itemId = $this->seedChain($db, $dir);

        $originalPath = PathNormalizer::normalize($dir . '/Episode.mkv');
        $newPath = PathNormalizer::normalize($dir . '/Episode [CMv1].mkv');
        $oldId = $this->insertFile($db, $itemId, $originalPath, size: 100, mtime: 1_000);
        $db->exec(
            "UPDATE media_files SET deleted_at = '{$this->now}', deleted_reason = 'missing' WHERE id = {$oldId}",
        );
        $scanNewId = $this->insertFile($db, $itemId, $newPath, size: 90, mtime: 2_000);
        file_put_contents($newPath, 'installed');

        $result = $this->lifecycleRepo()->replaceProcessedFile(
            $originalPath,
            $newPath,
            'processed',
            $this->now,
            null,
            $oldId,
        );

        self::assertIsArray($result);
        self::assertSame($oldId, $result['old_media_file_id']);
        self::assertSame($scanNewId, $result['new_media_file_id']);
        self::assertSame(1, $this->countWhere($db, "file_path = '{$newPath}' AND deleted_at IS NULL"));
        self::assertSame(1, $this->countWhere($db, "file_path = '{$newPath}'"));
    }

    /**
     * Keep as One Title can move the source to the kept title's item and remove the one it left
     * after the source is found and before the write lock is held.
     */
    public function testReplaceProcessedFileFollowsTheSourceToTheItemAFoldMovedItTo(): void
    {
        $db = $this->freshDb();
        $dir = $this->tempDir . '/Folded';
        mkdir($dir, 0777, true);
        $goneItem = $this->seedChain($db, $dir);
        $keptItem = $this->seedChain($db, $this->tempDir . '/Kept');
        $originalPath = PathNormalizer::normalize($dir . '/Episode.mkv');
        $newPath = PathNormalizer::normalize($dir . '/Episode [CMv1].mkv');
        $oldId = $this->insertFile($db, $goneItem, $originalPath, size: 100, mtime: 1_000);
        file_put_contents($newPath, 'installed');

        $result = $this->lifecycleRepoThatLosesTheRaceTo([
            "UPDATE media_files SET media_item_id = {$keptItem} WHERE id = {$oldId}",
            "DELETE FROM media_items WHERE id = {$goneItem}",
        ])->replaceProcessedFile($originalPath, $newPath, 'processed', $this->now, null, $oldId);

        self::assertIsArray($result);
        self::assertSame($keptItem, $result['media_item_id']);
        self::assertSame(1, $this->countWhere($db, "file_path = '{$newPath}' AND deleted_at IS NULL AND media_item_id = {$keptItem}"));
    }

    /** A purge that removes the source's row before the write lock is held leaves nothing to replace. */
    public function testReplaceProcessedFileRecordsNothingWhenAPurgeRemovedTheSource(): void
    {
        $db = $this->freshDb();
        $dir = $this->tempDir . '/Purged';
        mkdir($dir, 0777, true);
        $itemId = $this->seedChain($db, $dir);
        $originalPath = PathNormalizer::normalize($dir . '/Episode.mkv');
        $newPath = PathNormalizer::normalize($dir . '/Episode [CMv1].mkv');
        $oldId = $this->insertFile($db, $itemId, $originalPath, size: 100, mtime: 1_000);
        file_put_contents($newPath, 'installed');
        $logger = new \Tests\Support\Logging\SpyLogger();

        $result = $this->lifecycleRepoThatLosesTheRaceTo(["DELETE FROM media_files WHERE id = {$oldId}"], $logger)
            ->replaceProcessedFile($originalPath, $newPath, 'processed', $this->now, null, $oldId);

        self::assertNull($result);
        self::assertContains('The source file is not indexed, so no replacement is recorded.', $logger->messagesAt(\App\Core\Models\LogLevel::Info));
        self::assertSame([], $logger->messagesAt(\App\Core\Models\LogLevel::Error));
        self::assertSame(0, $this->countWhere($db, '1=1'));
    }

    public function testReplaceProcessedFileStillSkipsWhenTheFrozenIdNeverExistedAndThePathIsUntracked(): void
    {
        $db = $this->freshDb();
        $dir = $this->tempDir . '/Untracked';
        mkdir($dir, 0777, true);
        $this->seedChain($db, $dir);
        $originalPath = PathNormalizer::normalize($dir . '/gone.mkv');
        $newPath = PathNormalizer::normalize($dir . '/gone [CMv1].mkv');
        file_put_contents($newPath, 'installed');

        $logger = new \Tests\Support\Logging\SpyLogger();
        $result = $this->lifecycleRepo($logger)->replaceProcessedFile(
            $originalPath,
            $newPath,
            'processed',
            $this->now,
            null,
            999_999,
        );

        self::assertNull($result);
        self::assertContains('The source file is not indexed, so no replacement is recorded.', $logger->messagesAt(\App\Core\Models\LogLevel::Info));
        $routine = new \Tests\Support\Logging\SpyLogger();
        self::assertNull($this->lifecycleRepo($routine)->replaceProcessedFile($originalPath, $newPath, 'processed', $this->now, null));
        $this->assertNormalLog($routine, 'The source file is not indexed, so no replacement is recorded.');
        self::assertContains('Replacement source: ' . PathNormalizer::forDisplay($originalPath), $logger->messagesAt(\App\Core\Models\LogLevel::Debug));
        self::assertSame(0, $this->countWhere($db, '1=1'));
    }

    // findPrimaryEpisodeNumbersByIds: the bulk rename dialog's Episode Order

    public function testPrimaryEpisodeNumbersComeFromTheEntryAtPositionOneAndItsVolume(): void
    {
        $db = $this->freshDb();
        $showPath = $this->tempDir . '/Show';
        $single = $this->seedChain($db, $showPath);
        $double = $this->seedChain($db, $showPath . ' 2');
        $none = $this->seedChain($db, $this->tempDir . '/Movie');
        $this->linkEntry($db, $single, season: 2, episode: 5, position: 1);
        $this->linkEntry($db, $double, season: 1, episode: 3, position: 2);
        $this->linkEntry($db, $double, season: 1, episode: 4, position: 1);
        $singleFile = $this->insertFile($db, $single, $showPath . '/S02E05.mkv', size: 1, mtime: 1);
        $doubleFile = $this->insertFile($db, $double, $showPath . ' 2/S01E03E04.mkv', size: 1, mtime: 1);
        $movieFile = $this->insertFile($db, $none, $this->tempDir . '/Movie/Movie.mkv', size: 1, mtime: 1);

        $result = $this->repo()->findPrimaryEpisodeNumbersByIds([$singleFile, $doubleFile, $movieFile, 999_999]);

        self::assertTrue($result->isSuccess());
        self::assertSame([
            $singleFile => ['season' => 2, 'episode' => 5],
            $doubleFile => ['season' => 1, 'episode' => 4],
        ], $result->getValue());
    }

    public function testPrimaryEpisodeNumbersOfNoFilesIsEmpty(): void
    {
        $this->freshDb();

        $result = $this->repo()->findPrimaryEpisodeNumbersByIds([]);

        self::assertTrue($result->isSuccess());
        self::assertSame([], $result->getValue());
    }

    public function testAFailedEpisodeNumberReadNamesTheRepository(): void
    {
        $db = $this->freshDb();
        $db->exec('DROP TABLE media_entry_items');

        $result = $this->repo()->findPrimaryEpisodeNumbersByIds([1]);

        self::assertTrue($result->isFailure());
        self::assertSame('MediaFileRepository', $result->getCategory());
    }

    // Harness

    /** Links a media item to a new entry in a new volume of the item's title. */
    private function linkEntry(SqliteConnection $db, int $itemId, int $season, int $episode, int $position): void
    {
        $titleId = $this->titleIdOfItem($db, $itemId);
        $db->exec("INSERT INTO media_volumes (media_title_id, number, created_at, updated_at) VALUES ({$titleId}, {$season}, '{$this->now}', '{$this->now}')
                   ON CONFLICT DO NOTHING");
        $volumeId = Cast::toInt($db->querySingle("SELECT id FROM media_volumes WHERE media_title_id = {$titleId} AND number = {$season}"));
        $db->exec("INSERT INTO media_entries (media_volume_id, media_title_id, number, created_at, updated_at) VALUES ({$volumeId}, {$titleId}, {$episode}, '{$this->now}', '{$this->now}')");
        $entryId = (int) $db->lastInsertRowID();
        $db->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES ({$entryId}, {$itemId}, {$titleId}, {$position}, '{$this->now}')");
    }

    private function freshDb(): SqliteConnection
    {
        $db = $this->createMainDatabase()->getDb();
        $this->runMigration();
        return $db;
    }

    /** Creates a media_titles + media_items chain and returns the media_item id. */
    private function seedChain(SqliteConnection $db, string $titlePath): int
    {
        $stmt = $db->prepare(
            'INSERT INTO media_titles (title, title_path, created_at, updated_at)
             VALUES (:title, :title_path, :now, :now)',
        );
        self::assertNotFalse($stmt);
        $stmt->bindValue(':title', 'Title ' . basename($titlePath), SQLITE3_TEXT);
        $stmt->bindValue(':title_path', $titlePath, SQLITE3_TEXT);
        $stmt->bindValue(':now', $this->now, SQLITE3_TEXT);
        self::assertNotFalse($stmt->execute());
        $titleId = (int) $db->lastInsertRowID();

        $db->exec(
            "INSERT INTO media_items (media_title_id, created_at, updated_at)
             VALUES ({$titleId}, '{$this->now}', '{$this->now}')",
        );
        return (int) $db->lastInsertRowID();
    }

    private function titleIdOfItem(SqliteConnection $db, int $itemId): int
    {
        return Cast::toInt($db->querySingle('SELECT media_title_id FROM media_items WHERE id = ' . $itemId));
    }

    private function seedLibrary(SqliteConnection $db, string $name, string $path): int
    {
        $db->exec(
            "INSERT INTO libraries (name, deleted_at, created_at, updated_at)
             VALUES ('{$name}', NULL, '{$this->now}', '{$this->now}')",
        );
        $libraryId = (int) $db->lastInsertRowID();
        $stmt = $db->prepare(
            'INSERT INTO library_paths (library_id, path, deleted_at, created_at, updated_at)
             VALUES (:lib, :path, NULL, :now, :now)',
        );
        self::assertNotFalse($stmt);
        $stmt->bindValue(':lib', $libraryId, SQLITE3_INTEGER);
        $stmt->bindValue(':path', $path, SQLITE3_TEXT);
        $stmt->bindValue(':now', $this->now, SQLITE3_TEXT);
        self::assertNotFalse($stmt->execute());
        return $libraryId;
    }

    private function insertFile(
        SqliteConnection $db,
        int $itemId,
        string $path,
        int $size,
        int $mtime,
        ?string $edgeHash = null,
        ?string $deletedAt = null,
        ?string $reason = null,
        ?string $ext = null,
    ): int {
        $filename = basename($path);
        $ext ??= strtolower((string) pathinfo($filename, PATHINFO_EXTENSION));

        $stmt = $db->prepare(
            'INSERT INTO media_files
                (media_item_id, library_id, file_path, filename, file_extension, file_size,
                 edge_hash, file_mtime, created_at, deleted_at, deleted_reason)
             VALUES (:item, NULL, :path, :fn, :ext, :size, :hash, :mtime, :now, :del, :reason)',
        );
        self::assertNotFalse($stmt);
        $stmt->bindValue(':item', $itemId, SQLITE3_INTEGER);
        $stmt->bindValue(':path', $path, SQLITE3_TEXT);
        $stmt->bindValue(':fn', $filename, SQLITE3_TEXT);
        $stmt->bindValue(':ext', $ext, SQLITE3_TEXT);
        $stmt->bindValue(':size', $size, SQLITE3_INTEGER);
        if ($edgeHash === null) {
            $stmt->bindValue(':hash', null, SQLITE3_NULL);
        } else {
            $stmt->bindValue(':hash', $edgeHash, SQLITE3_BLOB);
        }
        $stmt->bindValue(':mtime', $mtime, SQLITE3_INTEGER);
        $stmt->bindValue(':now', $this->now, SQLITE3_TEXT);
        if ($deletedAt === null) {
            $stmt->bindValue(':del', null, SQLITE3_NULL);
            $stmt->bindValue(':reason', null, SQLITE3_NULL);
        } else {
            $stmt->bindValue(':del', $deletedAt, SQLITE3_TEXT);
            $stmt->bindValue(':reason', $reason, SQLITE3_TEXT);
        }
        self::assertNotFalse($stmt->execute());
        return (int) $db->lastInsertRowID();
    }

    private function countWhere(SqliteConnection $db, string $where): int
    {
        return $this->intCell($db, "SELECT COUNT(*) FROM media_files WHERE {$where}");
    }

    private function intCell(SqliteConnection $db, string $sql): int
    {
        $value = $db->querySingle($sql);
        return Cast::toInt($value);
    }

    private function repo(): MediaFileRepository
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

    /**
     * A repository whose write transaction starts right after another process committed these
     * statements.
     *
     * @param list<string> $statements
     */
    private function lifecycleRepoThatLosesTheRaceTo(array $statements, ?LoggerInterface $log = null): MediaFileLifecycleRepository
    {
        $mainDatabase = $this->createMainDatabase();
        $logger = $log ?? self::createStub(LoggerInterface::class);
        $runnerFactory = new SqliteRunnerFactory();
        $real = $this->createWriteTransaction($mainDatabase, $logger, $runnerFactory);
        $late = self::createStub(MediaWriteTransaction::class);
        $late->method('run')->willReturnCallback(static function (callable $operation) use ($real, $mainDatabase, $statements): mixed {
            foreach ($statements as $statement) {
                self::assertTrue($mainDatabase->getDb()->exec($statement));
            }

            return $real->run($operation);
        });

        return new MediaFileLifecycleRepository($mainDatabase, $logger, $runnerFactory, $late, new MediaFileRepository($mainDatabase, $logger, $runnerFactory));
    }

    private function lifecycleRepo(?LoggerInterface $log = null): MediaFileLifecycleRepository
    {
        $mainDatabase = $this->createMainDatabase();
        $logger = $log ?? self::createStub(LoggerInterface::class);
        $runnerFactory = new SqliteRunnerFactory();

        return new MediaFileLifecycleRepository(
            $mainDatabase,
            $logger,
            $runnerFactory,
            $this->createWriteTransaction($mainDatabase, $logger, $runnerFactory),
            new MediaFileRepository($mainDatabase, $logger, $runnerFactory),
        );
    }

    private function scopeRepo(): MediaFileScopeRepository
    {
        $mainDatabase = $this->createMainDatabase();
        $logger = self::createStub(LoggerInterface::class);
        $runnerFactory = new SqliteRunnerFactory();

        return new MediaFileScopeRepository(
            $mainDatabase,
            $logger,
            $runnerFactory,
        );
    }

    private function removalRepo(): MediaFileRemovalRepository
    {
        $mainDatabase = $this->createMainDatabase();
        $logger = self::createStub(LoggerInterface::class);
        $runnerFactory = new SqliteRunnerFactory();

        return new MediaFileRemovalRepository(
            $mainDatabase,
            $logger,
            $runnerFactory,
        );
    }

    /**
     * Every commit bumps FIELD_POPULATION; a mock whose bump() always succeeds is
     * enough here (the bump behavior is pinned by MediaWriteTransactionTest).
     */
    private function createWriteTransaction(MainDatabase $db, LoggerInterface $logger, SqliteRunnerFactory $factory): MediaWriteTransaction
    {
        $cache = self::createStub(VersionedCache::class);
        $cache->method('bump')->willReturn(Result::success());
        return new MediaWriteTransaction($db, $logger, $factory);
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

    private function createMainDatabase(): MainDatabase
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->tempDir);


        return new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
    }
}
